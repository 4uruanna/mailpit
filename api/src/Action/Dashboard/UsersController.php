<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\PasswordPolicy;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Mailpit\Address;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\MessageRepository;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * Comptes du Dashboard, pour les administrateurs :
 *
 * GET  /v1/app/users                           tous les comptes, inscriptions en attente d'abord
 * GET  /v1/app/users/{id}                      détail : rôle, adresses réservées, actions
 * POST /v1/app/users/{id}/approve              valide une inscription : le membre peut se connecter
 * POST /v1/app/users/{id}/delete               refuse une inscription, ou supprime un compte
 * POST /v1/app/users/{id}/role                 change le rôle (champ role : admin ou member)
 * POST /v1/app/users/{id}/password             réinitialise le mot de passe : un mot de passe provisoire,
 *                                              affiché une seule fois, à changer à la connexion
 * POST /v1/app/users/{id}/addresses/delete     libère une adresse réservée par ce compte
 *
 * Un administrateur ne peut ni supprimer son propre compte, ni changer son propre rôle, ni réinitialiser
 * son propre mot de passe (« Mon compte » sert à le changer) : il reste donc toujours un administrateur.
 */
final readonly class UsersController
{
    public function __construct(
        private UserRepository $users,
        private MessageRepository $messages,
        private Session $session,
        private View $view,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->view->render('users', [
            'users' => $this->users->all(),
            'me'    => $this->me($request),
        ], title: 'Utilisateurs');
    }

    /** @param array{id: string} $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request, $args);
        unset($user['password']);
        $provisional = $this->session->takeFlash('provisional_password');

        return $this->view->render('user', [
            'account'     => $user,
            'addresses'   => $this->messages->countByAddress($this->users->addresses($user['id'])),
            'me'          => $this->me($request),
            'provisional' => is_array($provisional) && ($provisional['id'] ?? null) === $user['id'] ? (string) $provisional['password'] : null,
        ], title: $user['username']);
    }

    /** @param array{id: string} $args */
    public function approve(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request, $args);
        if (!$this->users->approve($user['id'])) {
            return $this->back('/v1/app/users', 'error', sprintf('Le compte « %s » n\'attendait pas de validation.', $user['username']));
        }
        $this->log($request, sprintf('inscription de « %s » validée', $user['username']));

        return $this->back('/v1/app/users', 'success', sprintf('Inscription de « %s » validée : ce compte peut maintenant se connecter.', $user['username']));
    }

    /** @param array{id: string} $args */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request, $args);
        if ($user['id'] === $this->me($request)) {
            return $this->back($this->path($user), 'error', 'Vous ne pouvez pas supprimer votre propre compte.');
        }

        $this->users->delete($user['id']);
        $pending = $user['status'] === UserRepository::STATUS_PENDING;
        $this->log($request, sprintf($pending ? 'inscription de « %s » refusée' : 'compte « %s » supprimé', $user['username']));

        return $this->back('/v1/app/users', 'success', sprintf(
            $pending ? 'Inscription de « %s » refusée.' : 'Compte « %s » supprimé, et ses adresses libérées (leurs mails restent).',
            $user['username'],
        ));
    }

    /** @param array{id: string} $args */
    public function changeRole(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request, $args);
        $role = ((array) $request->getParsedBody())['role'] ?? null;
        if (!in_array($role, UserRepository::ROLES, true)) {
            return $this->back($this->path($user), 'error', 'Rôle inconnu.');
        }
        if ($user['id'] === $this->me($request)) {
            return $this->back($this->path($user), 'error', 'Vous ne pouvez pas changer votre propre rôle.');
        }
        if ($role === $user['role']) {
            return $this->back($this->path($user), 'success', 'Rôle inchangé.');
        }

        $this->users->setRole($user['id'], $role);
        $this->log($request, sprintf('compte « %s » : rôle %s', $user['username'], $role));

        return $this->back($this->path($user), 'success', sprintf(
            $role === UserRepository::ROLE_ADMIN ? '« %s » est maintenant administrateur.' : '« %s » est maintenant membre.',
            $user['username'],
        ));
    }

    /** @param array{id: string} $args */
    public function resetPassword(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request, $args);
        if ($user['id'] === $this->me($request)) {
            return $this->back($this->path($user), 'error', 'Pour votre propre compte, changez votre mot de passe dans « Mon compte ».');
        }

        $password = PasswordPolicy::provisional();
        $this->users->changePassword($user['id'], PasswordPolicy::hash($password), provisional: true);
        $this->log($request, sprintf('mot de passe de « %s » réinitialisé', $user['username']));
        // Jamais gardé : affiché une seule fois, sur la page suivante.
        $this->session->flash('provisional_password', ['id' => $user['id'], 'password' => $password]);

        return $this->back($this->path($user), 'success', sprintf(
            'Mot de passe de « %s » réinitialisé : ses sessions ouvertes sont fermées.',
            $user['username'],
        ));
    }

    /** @param array{id: string} $args */
    public function releaseAddress(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request, $args);
        $address = Address::normalize((string) (((array) $request->getParsedBody())['address'] ?? ''));

        return $this->users->release($user['id'], $address)
            ? $this->back($this->path($user), 'success', sprintf('Adresse %s libérée.', $address))
            : $this->back($this->path($user), 'error', sprintf('L\'adresse %s n\'est pas réservée par ce compte.', $address));
    }

    /**
     * @param array{id: string} $args
     * @return array<string, mixed>
     */
    private function user(ServerRequestInterface $request, array $args): array
    {
        $user = ctype_digit($args['id']) && strlen($args['id']) <= 10 ? $this->users->find((int) $args['id']) : null;
        if ($user === null) {
            throw new HttpNotFoundException($request, 'Compte inconnu.');
        }

        return $user;
    }

    /** ID de l'administrateur connecté. */
    private function me(ServerRequestInterface $request): int
    {
        return (int) $request->getAttribute(RequireUserMiddleware::USER)['id'];
    }

    /** @param array{id: int} $user */
    private function path(array $user): string
    {
        return sprintf('/v1/app/users/%d', $user['id']);
    }

    private function log(ServerRequestInterface $request, string $action): void
    {
        error_log(sprintf('[users] %s par « %s »', $action, (string) $request->getAttribute(RequireUserMiddleware::USER)['username']));
    }

    private function back(string $path, string $type, string $message): ResponseInterface
    {
        $this->session->flash('message', ['type' => $type, 'message' => $message]);

        return $this->view->redirect($path);
    }
}
