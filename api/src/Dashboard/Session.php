<?php

declare(strict_types=1);

namespace App\Dashboard;

use App\Persistence\UserRepository;

/**
 * Session PHP du Dashboard (cookie « mailpit_admin », limité au chemin /v1/app).
 *
 * Contient le compte connecté (administrateur ou membre), le jeton anti-CSRF des formulaires et les
 * messages « flash » affichés une seule fois après une redirection. La connexion expire après
 * $lifetime secondes d'inactivité.
 *
 * L'empreinte du haché du mot de passe y est gardée : quand le mot de passe change (réinitialisé
 * par un administrateur, ou changé depuis une autre session), les autres sessions du compte ne
 * correspondent plus et sont fermées à leur requête suivante (revalidate()).
 */
final class Session
{
    public const string COOKIE = 'mailpit_admin';

    /** Requête automatique (start() avec $touch à false) : elle ne prend pas les messages flash. */
    private bool $automatic = false;

    public function __construct(
        private readonly string $cookiePath,
        private readonly int $lifetime,
    ) {
    }

    /**
     * @param bool $touch false : requête automatique (rechargement de la page Statut, actualisation
     *                    d'une liste de mails), qui ne compte pas comme une activité : un onglet resté
     *                    ouvert n'empêche pas la déconnexion. Elle laisse aussi le message flash en
     *                    attente à la page suivante (takeFlash()).
     */
    public function start(bool $secure, bool $touch = true): void
    {
        $this->automatic = !$touch;
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        session_start([
            'name'             => self::COOKIE,
            'cookie_path'      => $this->cookiePath,
            'cookie_lifetime'  => 0,
            'cookie_httponly'  => true,
            'cookie_secure'    => $secure,
            'cookie_samesite'  => 'Strict',
            'use_strict_mode'  => true,
            'use_only_cookies' => true,
            'use_trans_sid'    => false,
            'gc_maxlifetime'   => max($this->lifetime, 1440),
            'cache_limiter'    => 'nocache',
        ]);

        $now = time();
        if (isset($_SESSION['user_id']) && ($now - (int) ($_SESSION['last_activity'] ?? 0)) > $this->lifetime) {
            $_SESSION = [];
            $this->flash('message', ['type' => 'error', 'message' => 'Session expirée : reconnectez-vous.']);
        }
        if ($touch || !isset($_SESSION['last_activity'])) {
            $_SESSION['last_activity'] = $now;
        }
    }

    /** Session démarrée pour cette requête (faux pour une URL inconnue sans cookie de session, par ex.). */
    public function isActive(): bool
    {
        return session_status() === PHP_SESSION_ACTIVE;
    }

    /**
     * Cookie de session envoyé par le navigateur : un compte est peut-être connecté.
     *
     * @param array<string, mixed> $cookies cookies de la requête (getCookieParams())
     */
    public static function hasCookie(array $cookies): bool
    {
        return is_string($cookies[self::COOKIE] ?? null) && $cookies[self::COOKIE] !== '';
    }

    public function userId(): ?int
    {
        return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
    }

    public function username(): ?string
    {
        return isset($_SESSION['username']) ? (string) $_SESSION['username'] : null;
    }

    /** Un administrateur est connecté (d'après la session : RequireUserMiddleware la met à jour à chaque page). */
    public function isAdmin(): bool
    {
        return $this->userId() !== null && ($_SESSION['role'] ?? null) === 'admin';
    }

    /**
     * Connecte le compte. Nouvel identifiant de session : protège contre la fixation de session.
     *
     * @param array{id: int, username: string, role: string, password: string} $user password : le haché
     */
    public function login(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $this->refresh($user);
    }

    /**
     * Reprend l'identifiant, le rôle et l'empreinte du mot de passe du compte (lus en base).
     *
     * @param array{username: string, role: string, password: string} $user
     */
    public function refresh(array $user): void
    {
        $_SESSION['username'] = $user['username'];
        $_SESSION['role'] = $user['role'];
        $_SESSION['credentials'] = self::fingerprint($user['password']);
    }

    /**
     * Garde la session du compte connecté, relu en base à chaque requête, ou la ferme : compte supprimé
     * ($user null), qui n'est plus actif, ou dont le mot de passe a changé depuis la connexion
     * (réinitialisé par un administrateur, changé depuis une autre session). Gardée, elle reprend le
     * nom et le rôle relus (refresh()). Fermée alors que le compte existe encore, elle laisse le
     * message « Session fermée » à la page de connexion.
     *
     * Sans compte connecté, la session n'est pas touchée : un message déjà posé (« Session expirée »,
     * par start()) reste pour la page de connexion.
     *
     * Seule règle du Dashboard : RequireUserMiddleware l'applique aux pages réservées, ErrorPage aux
     * pages d'erreur (404 et 405 surtout, qui ne passent par aucun middleware).
     *
     * @param array{username: string, role: string, status: string, password: string}|null $user compte
     *        de userId() relu en base (null : supprimé, ou aucun compte connecté)
     * @return bool true : la session est gardée, et $user n'est pas null
     * @phpstan-assert-if-true !null $user
     */
    public function revalidate(?array $user): bool
    {
        if ($this->userId() === null) {
            return false;
        }
        if ($user === null || $user['status'] !== UserRepository::STATUS_ACTIVE || !$this->matchesPassword($user['password'])) {
            $this->logout();
            if ($user !== null) {
                $this->flash('message', ['type' => 'error', 'message' => 'Session fermée : reconnectez-vous.']);
            }

            return false;
        }
        $this->refresh($user);

        return true;
    }

    /** La session a été ouverte avec ce mot de passe (haché actuel du compte) ? */
    public function matchesPassword(string $hash): bool
    {
        return is_string($_SESSION['credentials'] ?? null) && hash_equals($_SESSION['credentials'], self::fingerprint($hash));
    }

    /** Inscriptions en attente, affichées dans le menu des administrateurs. */
    public function setPendingUsers(int $count): void
    {
        $_SESSION['pending_users'] = $count;
    }

    public function pendingUsers(): int
    {
        return $this->isAdmin() ? (int) ($_SESSION['pending_users'] ?? 0) : 0;
    }

    public function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    public function checkCsrf(mixed $given): bool
    {
        return is_string($given) && isset($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $given);
    }

    public function flash(string $key, mixed $value): void
    {
        $_SESSION['flash'][$key] = $value;
    }

    /**
     * Message flash à afficher, retiré de la session. Lors d'une requête automatique, null : le
     * message reste pour la page que verra la personne (une actualisation en arrière-plan, dont la
     * page n'est pas affichée, ne doit pas le faire disparaître).
     */
    public function takeFlash(string $key): mixed
    {
        if ($this->automatic) {
            return null;
        }
        $value = $_SESSION['flash'][$key] ?? null;
        unset($_SESSION['flash'][$key]);

        return $value;
    }

    private static function fingerprint(string $hash): string
    {
        return hash('sha256', $hash);
    }
}
