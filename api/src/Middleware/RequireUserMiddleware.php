<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Dashboard\Session;
use App\Dashboard\View;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Pages réservées aux comptes connectés (administrateurs et membres) : sinon, redirection vers
 * /v1/app/signin. Le compte est relu en base à chaque requête, et la session fermée s'il a été
 * supprimé, s'il n'est plus actif, ou si son mot de passe a changé depuis la connexion
 * (réinitialisé par un administrateur, changé depuis une autre session).
 *
 * Le compte est transmis aux pages (attribut USER, sans le haché du mot de passe). Son rôle est relu
 * à chaque requête : un membre promu administrateur (ou l'inverse) l'est dès sa page suivante.
 *
 * Mot de passe provisoire (réinitialisé par un administrateur) : toutes les pages renvoient vers
 * « Mon compte » tant qu'il n'a pas été changé, sauf avec $allowProvisionalPassword (la page
 * « Mon compte » elle-même, et la déconnexion).
 */
final readonly class RequireUserMiddleware implements MiddlewareInterface
{
    public const string USER = 'dashboard_user';

    public function __construct(
        private Session $session,
        private UserRepository $users,
        private View $view,
        private bool $allowProvisionalPassword = false,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $id = $this->session->userId();
        $user = $id === null ? null : $this->users->find($id);
        if ($user === null || $user['status'] !== UserRepository::STATUS_ACTIVE || !$this->session->matchesPassword($user['password'])) {
            $this->session->logout();
            if ($user !== null) {
                $this->session->flash('message', ['type' => 'error', 'message' => 'Session fermée : reconnectez-vous.']);
            }

            return $this->view->redirect('/v1/app/signin');
        }

        $this->session->refresh($user);
        if ($user['role'] === UserRepository::ROLE_ADMIN) {
            $this->session->setPendingUsers($this->users->countPending());
        }

        if ($user['must_change_password'] && !$this->allowProvisionalPassword) {
            $this->session->flash('message', ['type' => 'error', 'message' => 'Mot de passe provisoire : choisissez un nouveau mot de passe pour continuer.']);

            return $this->view->redirect('/v1/app/account');
        }

        unset($user['password']);

        return $handler->handle($request->withAttribute(self::USER, $user));
    }
}
