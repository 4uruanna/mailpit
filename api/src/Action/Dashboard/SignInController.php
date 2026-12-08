<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\LoginThrottle;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Http\ClientIpResolver;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET  /v1/app/signin   formulaire de connexion
 * POST /v1/app/signin   connexion (sur 30 minutes, 3 échecs au plus par identifiant depuis une même
 *                        adresse, et 10 par adresse tous identifiants confondus : voir LoginThrottle).
 *                        Si aucun administrateur n'existe encore, l'échec le dit. Un compte pas encore
 *                        validé par un administrateur est refusé (403), en le disant ; un compte au mot
 *                        de passe provisoire est connecté, puis envoyé sur « Mon compte » pour le changer.
 * POST /v1/app/signout  déconnexion
 */
final readonly class SignInController
{
    /**
     * Ajouté au message d'échec quand mailpit_users n'a aucun administrateur actif : personne ne peut gérer
     * le Dashboard. Les identifiants de Mailpit (MP_UI_AUTH) ne valent pas ici.
     */
    private const string NO_ADMIN = 'Aucun administrateur n\'existe encore : créez le premier compte avec « php bin/create-admin.php » (README de l\'API, étape 2 bis). Les identifiants de l\'interface de Mailpit ne fonctionnent pas ici.';

    public function __construct(
        private LoginThrottle $throttle,
        private Session $session,
        private View $view,
        private ClientIpResolver $ipResolver,
    ) {
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->session->userId() !== null) {
            return $this->view->redirect('/v1/app/messages');
        }

        return $this->view->render('signin', ['username' => ''], title: 'Connexion');
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $username = is_string($body['username'] ?? null) ? trim($body['username']) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($username === '' || $password === '' || mb_strlen($username) > 255 || strlen($password) > 4096) {
            return $this->failure($username, 'Saisissez votre identifiant et votre mot de passe.', 422);
        }

        $result = $this->throttle->attempt($username, $password, $this->ipResolver->resolve($request));

        return match ($result['status']) {
            'ok'      => $this->success($result['user']),
            'blocked' => $this->failure(
                $username,
                sprintf(
                    '%s Réessayez dans %d minute(s).',
                    $result['limit'] === 'ip'
                        ? 'Trop de tentatives depuis votre adresse.'
                        : 'Trop de tentatives pour cet identifiant depuis votre adresse.',
                    (int) ceil($result['retry_after'] / 60),
                ),
                429,
            )->withHeader('Retry-After', (string) $result['retry_after']),
            default   => $this->failure(
                $username,
                self::invalidMessage($result['remaining'], $result['limit']) . ($result['no_admin'] ? ' ' . self::NO_ADMIN : ''),
                401,
            ),
        };
    }

    public function signOut(ServerRequestInterface $request): ResponseInterface
    {
        $this->session->logout();
        $this->session->flash('message', ['type' => 'success', 'message' => 'Vous êtes déconnecté.']);

        return $this->view->redirect('/v1/app/signin');
    }

    /** @param array{id: int, username: string, password: string, role: string, status: string, must_change_password: bool} $user */
    private function success(array $user): ResponseInterface
    {
        if ($user['status'] !== UserRepository::STATUS_ACTIVE) {
            error_log(sprintf('[signin] « %s » : inscription pas encore validée par un administrateur', $user['username']));

            return $this->failure(
                $user['username'],
                'Votre inscription n\'a pas encore été validée par un administrateur : vous pourrez vous connecter dès qu\'elle le sera.',
                403,
            );
        }

        $this->session->login($user);
        if ($user['must_change_password']) {
            $this->session->flash('message', ['type' => 'error', 'message' => 'Mot de passe provisoire : choisissez un nouveau mot de passe pour continuer.']);

            return $this->view->redirect('/v1/app/account');
        }

        return $this->view->redirect('/v1/app/messages');
    }

    /** @param 'username'|'ip' $limit limite la plus proche */
    private static function invalidMessage(int $remaining, string $limit): string
    {
        if ($remaining > 0) {
            return $limit === 'ip'
                ? sprintf('Identifiant ou mot de passe incorrect. Encore %d essai(s) depuis votre adresse avant blocage de 30 minutes.', $remaining)
                : sprintf('Identifiant ou mot de passe incorrect. Encore %d essai(s) avant blocage de 30 minutes.', $remaining);
        }

        return $limit === 'ip'
            ? 'Identifiant ou mot de passe incorrect. Votre adresse est bloquée pour 30 minutes.'
            : 'Identifiant ou mot de passe incorrect. Identifiant bloqué pour 30 minutes depuis votre adresse.';
    }

    private function failure(string $username, string $message, int $status): ResponseInterface
    {
        return $this->view->render(
            'signin',
            ['username' => $username, 'flash' => ['type' => 'error', 'message' => $message]],
            $status,
            'Connexion',
        );
    }
}
