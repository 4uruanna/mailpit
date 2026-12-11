<?php

declare(strict_types=1);

namespace App\Persistence;

/**
 * Accès aux tables mailpit_login_attempts (tentatives de connexion au Dashboard, par identifiant et
 * par adresse) et mailpit_login_blocks (blocages qui en découlent). L'adresse comptée est ip_key :
 * IPv4 exacte, ou préfixe /64 d'une IPv6 (voir LoginThrottle::ipKey()).
 */
final readonly class LoginAttemptRepository
{
    /** mailpit_login_blocks.username d'un bannissement : il vaut pour tous les identifiants. */
    private const string ANY_USERNAME = '';

    public function __construct(private Database $database)
    {
    }

    /** Enregistre une tentative et renvoie son ID. */
    public function record(string $username, string $ip, string $ipKey): int
    {
        $pdo = $this->database->pdo();
        $pdo->prepare('INSERT INTO mailpit_login_attempts (username, ip, ip_key) VALUES (?, ?, ?)')
            ->execute([$username, mb_substr($ip, 0, 45), mb_substr($ipKey, 0, 45)]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Tentatives enregistrées depuis $seconds secondes depuis cette adresse : pour cet identifiant,
     * hors celles qu'une connexion réussie a remises à zéro (« pair »), et tous identifiants
     * confondus, remises à zéro comprises (« ip »). Une seule requête, sur l'index de l'adresse.
     *
     * @return array{pair: int, ip: int}
     */
    public function recent(string $username, string $ipKey, int $seconds): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT COUNT(*) AS total,
                   COALESCE(SUM(username = :username AND cleared = 0), 0) AS pair_total
            FROM mailpit_login_attempts
            WHERE ip_key = :ip_key AND attempted_at > NOW(6) - INTERVAL :seconds SECOND
            SQL);
        $statement->bindValue('username', $username);
        $statement->bindValue('ip_key', mb_substr($ipKey, 0, 45));
        $statement->bindValue('seconds', $seconds, \PDO::PARAM_INT);
        $statement->execute();
        $row = $statement->fetch();

        return ['pair' => (int) ($row['pair_total'] ?? 0), 'ip' => (int) ($row['total'] ?? 0)];
    }

    public function delete(int $id): void
    {
        $this->database->pdo()->prepare('DELETE FROM mailpit_login_attempts WHERE id = ?')->execute([$id]);
    }

    /**
     * Après une connexion réussie : les échecs de cet identifiant depuis cette adresse ne comptent
     * plus pour lui. Ils restent comptés pour l'adresse, dont le plafond ne se remet pas à zéro.
     */
    public function clear(string $username, string $ipKey): void
    {
        $this->database->pdo()
            ->prepare('UPDATE mailpit_login_attempts SET cleared = 1 WHERE username = ? AND ip_key = ? AND cleared = 0')
            ->execute([$username, mb_substr($ipKey, 0, 45)]);
    }

    /** Efface les tentatives plus vieilles que $seconds secondes, et les blocages arrivés à leur terme. */
    public function purge(int $seconds): void
    {
        $pdo = $this->database->pdo();
        $statement = $pdo->prepare('DELETE FROM mailpit_login_attempts WHERE attempted_at < NOW(6) - INTERVAL ? SECOND');
        $statement->bindValue(1, $seconds, \PDO::PARAM_INT);
        $statement->execute();
        $pdo->exec('DELETE FROM mailpit_login_blocks WHERE blocked_until IS NOT NULL AND blocked_until <= NOW(6)');
    }

    /**
     * Blocage en cours pour cet identifiant depuis cette adresse : le bannissement de l'adresse s'il
     * existe (« banned »), sinon le blocage de l'identifiant, avec les secondes qu'il lui reste.
     *
     * @return array{banned: true}|array{banned: false, retry_after: int}|null null : aucun blocage
     */
    public function blocked(string $username, string $ipKey): ?array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT blocked_until IS NULL AS banned,
                   TIMESTAMPDIFF(SECOND, NOW(6), blocked_until) AS remaining
            FROM mailpit_login_blocks
            WHERE ip_key = ? AND username IN (?, ?) AND (blocked_until IS NULL OR blocked_until > NOW(6))
            ORDER BY blocked_until IS NULL DESC
            LIMIT 1
            SQL);
        $statement->execute([mb_substr($ipKey, 0, 45), self::ANY_USERNAME, $username]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        return (int) $row['banned'] === 1
            ? ['banned' => true]
            : ['banned' => false, 'retry_after' => max(1, (int) $row['remaining'])];
    }

    /** Bloque cet identifiant depuis cette adresse pendant $seconds secondes (un blocage en cours est gardé). */
    public function block(string $username, string $ipKey, int $seconds): void
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            INSERT INTO mailpit_login_blocks (ip_key, username, blocked_at, blocked_until)
            VALUES (?, ?, NOW(6), NOW(6) + INTERVAL ? SECOND)
            ON DUPLICATE KEY UPDATE
                blocked_at = IF(blocked_until <= NOW(6), VALUES(blocked_at), blocked_at),
                blocked_until = IF(blocked_until <= NOW(6), VALUES(blocked_until), blocked_until)
            SQL);
        $statement->bindValue(1, mb_substr($ipKey, 0, 45));
        $statement->bindValue(2, $username);
        $statement->bindValue(3, $seconds, \PDO::PARAM_INT);
        $statement->execute();
    }

    /** Bannit l'adresse, pour tous les identifiants et sans limite de durée. false si elle l'était déjà. */
    public function ban(string $ipKey): bool
    {
        $statement = $this->database->pdo()->prepare('INSERT IGNORE INTO mailpit_login_blocks (ip_key, username, blocked_until) VALUES (?, ?, NULL)');
        $statement->execute([mb_substr($ipKey, 0, 45), self::ANY_USERNAME]);

        return $statement->rowCount() > 0;
    }
}
