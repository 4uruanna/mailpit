<?php

declare(strict_types=1);

namespace App\Dashboard;

/**
 * Session PHP du Dashboard (cookie « mailpit_admin », limité au chemin /v1/app).
 *
 * Contient le compte connecté (administrateur ou membre), le jeton anti-CSRF des formulaires et les
 * messages « flash » affichés une seule fois après une redirection. La connexion expire après
 * $lifetime secondes d'inactivité.
 *
 * L'empreinte du haché du mot de passe y est gardée : quand le mot de passe change (réinitialisé
 * par un administrateur, ou changé depuis une autre session), les autres sessions du compte ne
 * correspondent plus et sont fermées à leur requête suivante (RequireUserMiddleware).
 */
final class Session
{
    public const string COOKIE = 'mailpit_admin';

    public function __construct(
        private readonly string $cookiePath,
        private readonly int $lifetime,
    ) {
    }

    /**
     * @param bool $touch false : requête automatique (rechargement de la page Statut), qui ne compte
     *                    pas comme une activité : un onglet resté ouvert n'empêche pas la déconnexion.
     */
    public function start(bool $secure, bool $touch = true): void
    {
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

    public function takeFlash(string $key): mixed
    {
        $value = $_SESSION['flash'][$key] ?? null;
        unset($_SESSION['flash'][$key]);

        return $value;
    }

    private static function fingerprint(string $hash): string
    {
        return hash('sha256', $hash);
    }
}
