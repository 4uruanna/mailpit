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
 * POST /v1/app/signin   connexion (sur 24 heures, 5 échecs par identifiant depuis une même adresse le
 *                        bloquent 72 heures depuis cette adresse, et 30 échecs par adresse, tous
 *                        identifiants confondus, la bannissent : voir LoginThrottle).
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

    /** Adresse bannie : seul un super administrateur peut lever le bannissement (table mailpit_login_blocks). */
    private const string BANNED = 'Trop de tentatives depuis votre adresse : elle est bannie. Contactez un super administrateur pour lever le bannissement.';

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
            'blocked' => $result['retry_after'] === null
                ? $this->failure($username, self::BANNED, 403)
                : $this->failure(
                    $username,
                    sprintf('Trop de tentatives pour cet identifiant depuis votre adresse. Réessayez dans %s.', self::delay($result['retry_after'])),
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
        $hours = intdiv(LoginThrottle::BLOCK, 3600);
        if ($remaining > 0) {
            return $limit === 'ip'
                ? sprintf('Identifiant ou mot de passe incorrect. Encore %d essai(s) depuis votre adresse avant son bannissement.', $remaining)
                : sprintf('Identifiant ou mot de passe incorrect. Encore %d essai(s) avant blocage de %d heures.', $remaining, $hours);
        }

        return $limit === 'ip'
            ? 'Identifiant ou mot de passe incorrect. ' . self::BANNED
            : sprintf('Identifiant ou mot de passe incorrect. Identifiant bloqué pour %d heures depuis votre adresse.', $hours);
    }

    /** Durée arrondie au-dessus, en heures au-delà d'une heure, sinon en minutes. */
    private static function delay(int $seconds): string
    {
        return $seconds > 3600
            ? sprintf('%d heure(s)', (int) ceil($seconds / 3600))
            : sprintf('%d minute(s)', (int) ceil($seconds / 60));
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
