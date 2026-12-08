<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\LoginThrottle;
use App\Auth\PasswordPolicy;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Http\ClientIpResolver;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET  /v1/app/signup   formulaire d'inscription, ouvert à tous
 * POST /v1/app/signup   crée un compte membre EN ATTENTE : il ne peut se connecter qu'une fois validé
 *                       par un administrateur (page Utilisateurs).
 *
 * Contre les inscriptions en masse : au plus MAX_PER_IP comptes par adresse (IPv4, ou préfixe /64
 * d'une IPv6) sur WINDOW secondes, et plus aucune inscription tant que MAX_PENDING comptes attendent
 * déjà leur validation.
 */
final readonly class SignUpController
{
    public const int MAX_PER_IP = 5;
    public const int WINDOW = 3600;
    public const int MAX_PENDING = 100;

    /** Identifiant : 3 à 64 caractères, en minuscules. */
    public const string USERNAME_PATTERN = '/^[a-z0-9][a-z0-9._@-]{2,63}$/';

    public function __construct(
        private UserRepository $users,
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

        return $this->view->render('signup', ['username' => ''], title: 'Inscription');
    }

    public function submit(ServerRequestInterface $request): ResponseInterface
    {
        if ($this->session->userId() !== null) {
            return $this->view->redirect('/v1/app/messages');
        }

        $body = (array) $request->getParsedBody();
        $username = is_string($body['username'] ?? null) ? mb_strtolower(trim($body['username'])) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';
        $confirm = is_string($body['password_confirm'] ?? null) ? $body['password_confirm'] : '';

        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            return $this->failure(
                mb_substr($username, 0, 64),
                'Identifiant invalide : 3 à 64 caractères parmi les lettres minuscules sans accent, les chiffres et « . _ @ - », en commençant par une lettre ou un chiffre.',
                422,
            );
        }
        $error = PasswordPolicy::check($password);
        if ($error !== null) {
            return $this->failure($username, $error, 422);
        }
        if (!hash_equals($password, $confirm)) {
            return $this->failure($username, 'Les deux mots de passe sont différents.', 422);
        }

        $ip = $this->ipResolver->resolve($request);
        $ipKey = LoginThrottle::ipKey($ip);
        if ($this->users->recentSignups($ipKey, self::WINDOW) >= self::MAX_PER_IP) {
            error_log(sprintf('[signup] inscription de « %s » refusée depuis %s : trop d\'inscriptions depuis cette adresse', $username, $ip));

            return $this->failure($username, 'Trop d\'inscriptions depuis votre adresse : réessayez dans une heure.', 429)
                ->withHeader('Retry-After', (string) self::WINDOW);
        }
        if ($this->users->countPending() >= self::MAX_PENDING) {
            error_log(sprintf('[signup] inscription de « %s » refusée depuis %s : %d inscriptions attendent déjà leur validation', $username, $ip, self::MAX_PENDING));

            return $this->failure($username, 'Trop d\'inscriptions attendent leur validation : réessayez plus tard.', 429)
                ->withHeader('Retry-After', (string) self::WINDOW);
        }

        if ($this->users->register($username, PasswordPolicy::hash($password), $ipKey) === null) {
            return $this->failure($username, 'Cet identifiant est déjà pris : choisissez-en un autre.', 409);
        }
        error_log(sprintf('[signup] nouveau compte « %s » depuis %s, en attente de validation', $username, $ip));

        $this->session->flash('message', [
            'type'    => 'success',
            'message' => 'Compte créé. Un administrateur doit maintenant le valider : vous pourrez vous connecter dès que ce sera fait.',
        ]);

        return $this->view->redirect('/v1/app/signin');
    }

    private function failure(string $username, string $message, int $status): ResponseInterface
    {
        return $this->view->render(
            'signup',
            ['username' => $username, 'flash' => ['type' => 'error', 'message' => $message]],
            $status,
            'Inscription',
        );
    }
}
