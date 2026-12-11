<?php

declare(strict_types=1);

namespace App\Auth;

use App\Persistence\LoginAttemptRepository;
use App\Persistence\UserRepository;

/**
 * Connexion au Dashboard (super administrateurs et membres), limitée par deux compteurs d'échecs,
 * sur WINDOW secondes (24 heures) :
 *
 *  - MAX_ATTEMPTS échecs pour un identifiant depuis une même adresse : cet identifiant est bloqué
 *    depuis cette adresse pendant BLOCK secondes (72 heures). Une connexion réussie à ce compte
 *    depuis cette adresse remet ce compteur à zéro ;
 *  - MAX_ATTEMPTS_PER_IP échecs depuis une adresse, tous identifiants confondus : l'adresse est
 *    bannie, sans limite de durée et pour tous les identifiants. Ce compteur ne se remet jamais à
 *    zéro : un échec compte pendant WINDOW secondes, même après une connexion réussie. Seule la
 *    suppression de sa ligne dans mailpit_login_blocks lève un bannissement.
 *
 * Le blocage d'un identifiant ne vaut que pour l'adresse qui a échoué : depuis une autre adresse,
 * personne ne peut garder un compte bloqué. Une IPv6 est comptée par préfixe /64 (un attaquant
 * dispose en général de tout son /64) ; une IPv4, à l'adresse exacte.
 *
 * La tentative est enregistrée AVANT de vérifier le mot de passe : des requêtes envoyées en
 * même temps ne peuvent donc pas dépasser une limite. Pendant un blocage ou un bannissement, le mot
 * de passe n'est même pas vérifié, et la tentative n'est pas comptée.
 *
 * Le blocage vaut aussi pour un identifiant qui n'existe pas : la réponse ne permet pas de
 * savoir si un compte existe. Seule exception, « no_admin » : la table mailpit_users n'a aucun
 * administrateur actif, et la page de connexion peut dire d'en créer un.
 *
 * Le bon mot de passe d'un compte pas encore validé (« pending ») donne aussi « ok » : c'est à
 * l'appelant de refuser la connexion, en le disant (le mot de passe prouve que c'est son compte).
 * La cause exacte d'un échec (identifiant inconnu, mot de passe incorrect, mot de passe
 * enregistré qui n'est pas un haché password_hash()) n'est écrite que dans le log.
 */
final readonly class LoginThrottle
{
    /** Échecs par identifiant depuis une même adresse, avant son blocage. */
    public const int MAX_ATTEMPTS = 5;
    /** Échecs par adresse, tous identifiants confondus, avant son bannissement. */
    public const int MAX_ATTEMPTS_PER_IP = 30;
    /** Durée pendant laquelle un échec est compté (secondes). */
    public const int WINDOW = 24 * 3600;
    /** Durée du blocage d'un identifiant depuis une adresse (secondes). */
    public const int BLOCK = 72 * 3600;

    /** Haché quelconque : vérifié quand l'identifiant n'existe pas, pour un temps de réponse identique. */
    private const string DUMMY_HASH = '$2y$12$AIQ8IZrSAt1kAkAo.3bA0Oh7exb4adJ5a3r7pnt616AuaTGW9DERG';

    public function __construct(
        private UserRepository $users,
        private LoginAttemptRepository $attempts,
    ) {
    }

    /**
     * « limit » dit quelle limite est atteinte (blocked) ou la plus proche (invalid) :
     * « username » pour cet identifiant depuis cette adresse, « ip » pour l'adresse.
     * « retry_after » (blocked) : secondes avant la fin du blocage, null pour une adresse bannie.
     * « remaining » (invalid) : essais restants avant cette limite ; 0 : cet échec vient de l'atteindre.
     * « no_admin » (invalid) : aucun administrateur actif n'existe encore dans mailpit_users.
     * « user » (ok) : le compte, avec son haché à jour (mis à niveau si besoin).
     *
     * @return array{status: 'ok', user: array{id: int, username: string, password: string, role: string, status: string, must_change_password: bool}}
     *       | array{status: 'invalid', remaining: int, limit: 'username'|'ip', no_admin: bool}
     *       | array{status: 'blocked', retry_after: ?int, limit: 'username'|'ip'}
     */
    public function attempt(string $username, string $password, string $ip): array
    {
        $key = mb_strtolower(trim($username));
        $ipKey = self::ipKey($ip);
        // Pour le journal : l'adresse exacte, suivie de l'adresse comptée si elle diffère (IPv6).
        $from = $ipKey === $ip ? $ip : sprintf('%s (%s)', $ip, $ipKey);
        $this->attempts->purge(self::WINDOW);

        $blocked = $this->attempts->blocked($key, $ipKey);
        if ($blocked !== null) {
            return $this->refuse($blocked, $key, $from);
        }

        $attemptId = $this->attempts->record($key, $ip, $ipKey);
        $recent = $this->attempts->recent($key, $ipKey, self::WINDOW);
        if ($recent['pair'] > self::MAX_ATTEMPTS || $recent['ip'] > self::MAX_ATTEMPTS_PER_IP) {
            // Requêtes envoyées en même temps : celle-ci arrive après le dernier essai permis.
            $this->attempts->delete($attemptId);
            if ($recent['ip'] > self::MAX_ATTEMPTS_PER_IP) {
                $this->attempts->ban($ipKey);
            } else {
                $this->attempts->block($key, $ipKey, self::BLOCK);
            }

            return $this->refuse($this->attempts->blocked($key, $ipKey) ?? ['banned' => false, 'retry_after' => self::BLOCK], $key, $from);
        }

        $user = $key === '' ? null : $this->users->findByUsername($key);
        $valid = password_verify($password, $user['password'] ?? self::DUMMY_HASH) && $user !== null;

        if (!$valid) {
            $pairRemaining = self::MAX_ATTEMPTS - $recent['pair'];
            $ipRemaining = self::MAX_ATTEMPTS_PER_IP - $recent['ip'];
            // Requête faite à chaque échec, compte trouvé ou non : même temps de réponse dans les deux cas.
            $noAdmin = !$this->users->hasAdmin();
            if ($noAdmin) {
                $reason = 'aucun administrateur actif dans mailpit_users, créez-en un (php bin/create-admin.php)';
            } elseif ($user === null) {
                $reason = 'identifiant inconnu';
            } elseif (password_get_info($user['password'])['algo'] === null) {
                // Mot de passe saisi en clair dans phpMyAdmin, haché tronqué ou coupé par un retour à la ligne…
                $reason = 'mot de passe incorrect, et celui enregistré n\'est pas un haché password_hash() : recréez-le (php bin/create-admin.php)';
            } else {
                $reason = 'mot de passe incorrect';
            }
            error_log(sprintf(
                '[signin] échec pour « %s » depuis %s (%d/%d pour cet identifiant, %d/%d pour l\'adresse) : %s',
                $key,
                $from,
                $recent['pair'],
                self::MAX_ATTEMPTS,
                $recent['ip'],
                self::MAX_ATTEMPTS_PER_IP,
                $reason,
            ));
            if ($pairRemaining <= 0) {
                $this->attempts->block($key, $ipKey, self::BLOCK);
                error_log(sprintf('[signin] identifiant « %s » bloqué depuis %s pour %d heures (%d échecs en %d heures)', $key, $from, intdiv(self::BLOCK, 3600), self::MAX_ATTEMPTS, intdiv(self::WINDOW, 3600)));
            }
            if ($ipRemaining <= 0 && $this->attempts->ban($ipKey)) {
                error_log(sprintf(
                    '[signin] adresse %s bannie (%d échecs en %d heures) ; pour la débannir : DELETE FROM mailpit_login_blocks WHERE ip_key = \'%s\';',
                    $from,
                    self::MAX_ATTEMPTS_PER_IP,
                    intdiv(self::WINDOW, 3600),
                    $ipKey,
                ));
            }

            return $ipRemaining < $pairRemaining
                ? ['status' => 'invalid', 'remaining' => $ipRemaining, 'limit' => 'ip', 'no_admin' => $noAdmin]
                : ['status' => 'invalid', 'remaining' => $pairRemaining, 'limit' => 'username', 'no_admin' => $noAdmin];
        }

        // Connexion réussie : cette tentative n'est pas un échec, et le compteur de l'identifiant
        // depuis cette adresse repart de zéro (celui de l'adresse garde ses échecs).
        $this->attempts->delete($attemptId);
        $this->attempts->clear($key, $ipKey);
        if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
            $user['password'] = password_hash($password, PASSWORD_DEFAULT);
            $this->users->updatePassword($user['id'], $user['password']);
        }

        return ['status' => 'ok', 'user' => [
            'id'                   => $user['id'],
            'username'             => $user['username'],
            'password'             => $user['password'],
            'role'                 => $user['role'],
            'status'               => $user['status'],
            'must_change_password' => $user['must_change_password'],
        ]];
    }

    /**
     * @param array{banned: true}|array{banned: false, retry_after: int} $blocked
     * @return array{status: 'blocked', retry_after: ?int, limit: 'username'|'ip'}
     */
    private function refuse(array $blocked, string $key, string $from): array
    {
        if ($blocked['banned']) {
            error_log(sprintf('[signin] adresse %s bannie : tentative refusée (identifiant « %s »)', $from, $key));

            return ['status' => 'blocked', 'retry_after' => null, 'limit' => 'ip'];
        }
        error_log(sprintf('[signin] identifiant « %s » bloqué depuis %s (trop de tentatives)', $key, $from));

        return ['status' => 'blocked', 'retry_after' => $blocked['retry_after'], 'limit' => 'username'];
    }

    /**
     * Adresse comptée : l'IPv4 exacte, ou le préfixe /64 d'une IPv6 (ex. « 2001:db8:1:2::/64 »).
     * Une IPv4 « mappée » en IPv6 (::ffff:1.2.3.4) est ramenée à l'IPv4. Une valeur qui n'est
     * pas une IP (REMOTE_ADDR vide…) est gardée telle quelle.
     */
    public static function ipKey(string $ip): string
    {
        $bytes = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);
        if ($bytes === false) {
            return mb_substr($ip, 0, 45);
        }
        if (strlen($bytes) === 16 && str_starts_with($bytes, str_repeat("\0", 10) . "\xFF\xFF")) {
            $bytes = substr($bytes, 12);
        }
        if (strlen($bytes) === 4) {
            return (string) inet_ntop($bytes);
        }

        return inet_ntop(substr($bytes, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}
