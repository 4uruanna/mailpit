<?php

declare(strict_types=1);

namespace App\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * Accès aux tables mailpit_users (comptes du Dashboard) et mailpit_user_addresses (adresses réservées).
 *
 * Deux rôles :
 *  - « admin »  : administrateur, voit tous les mails, gère les jetons et les comptes ;
 *  - « member » : membre, voit les mails des adresses qu'il a réservées.
 *
 * Un compte « pending » (inscription pas encore validée par un administrateur) ne peut pas se connecter.
 * Une adresse n'est réservée que par un seul compte.
 *
 * @phpstan-type User array{id: int, username: string, password: string, role: string, status: string,
 *     must_change_password: bool, created_at: DateTimeImmutable, approved_at: ?DateTimeImmutable, signup_ip: ?string}
 */
final readonly class UserRepository
{
    public const string ROLE_ADMIN = 'admin';
    public const string ROLE_MEMBER = 'member';
    public const array ROLES = [self::ROLE_ADMIN, self::ROLE_MEMBER];

    public const string STATUS_PENDING = 'pending';
    public const string STATUS_ACTIVE = 'active';

    /** Adresses réservées au plus par compte. */
    public const int MAX_ADDRESSES = 50;

    private const string COLUMNS = 'id, username, password, role, status, must_change_password, created_at, approved_at, signup_ip';

    public function __construct(private Database $database)
    {
    }

    /** @return User|null */
    public function findByUsername(string $username): ?array
    {
        $statement = $this->database->pdo()->prepare(sprintf('SELECT %s FROM mailpit_users WHERE username = ?', self::COLUMNS));
        $statement->execute([$username]);
        $row = $statement->fetch();

        return $row === false ? null : self::row($row);
    }

    /** @return User|null */
    public function find(int $id): ?array
    {
        $statement = $this->database->pdo()->prepare(sprintf('SELECT %s FROM mailpit_users WHERE id = ?', self::COLUMNS));
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : self::row($row);
    }

    /**
     * Tous les comptes : ceux en attente de validation d'abord (du plus ancien au plus récent), puis
     * les autres par identifiant. Sans le haché du mot de passe ; avec le nombre d'adresses réservées.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->database->pdo()->query(<<<'SQL'
            SELECT u.id, u.username, u.role, u.status, u.must_change_password, u.created_at, u.approved_at, u.signup_ip,
                   COUNT(a.address) AS addresses
            FROM mailpit_users u
            LEFT JOIN mailpit_user_addresses a ON a.user_id = u.id
            GROUP BY u.id
            ORDER BY u.status = 'pending' DESC, IF(u.status = 'pending', u.created_at, NULL), u.username
            SQL)->fetchAll();

        return array_map(static function (array $row): array {
            $user = self::row($row + ['password' => '']) + ['addresses' => (int) $row['addresses']];
            unset($user['password']);

            return $user;
        }, $rows);
    }

    /**
     * Au moins un administrateur actif ? (non : personne ne peut gérer le Dashboard, il faut en créer
     * un avec bin/create-admin.php)
     */
    public function hasAdmin(): bool
    {
        $statement = $this->database->pdo()->prepare('SELECT 1 FROM mailpit_users WHERE role = ? AND status = ? LIMIT 1');
        $statement->execute([self::ROLE_ADMIN, self::STATUS_ACTIVE]);

        return $statement->fetchColumn() !== false;
    }

    /** Nombre d'inscriptions en attente de validation. */
    public function countPending(): int
    {
        $statement = $this->database->pdo()->prepare('SELECT COUNT(*) FROM mailpit_users WHERE status = ?');
        $statement->execute([self::STATUS_PENDING]);

        return (int) $statement->fetchColumn();
    }

    /** Comptes créés par inscription depuis cette adresse (LoginThrottle::ipKey) depuis $seconds secondes. */
    public function recentSignups(string $ipKey, int $seconds): int
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT COUNT(*) FROM mailpit_users WHERE signup_ip = ? AND created_at > NOW(6) - INTERVAL ? SECOND',
        );
        $statement->bindValue(1, $ipKey);
        $statement->bindValue(2, $seconds, PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /**
     * Inscription : un membre en attente de validation.
     *
     * @param string $username identifiant déjà normalisé (minuscules)
     * @param string $hash mot de passe haché (password_hash)
     * @param string $signupIp adresse comptée (LoginThrottle::ipKey)
     * @return int|null ID du compte, ou null si l'identifiant est déjà pris
     */
    public function register(string $username, string $hash, string $signupIp): ?int
    {
        $pdo = $this->database->pdo();
        try {
            $pdo->prepare('INSERT INTO mailpit_users (username, password, role, status, signup_ip) VALUES (?, ?, ?, ?, ?)')
                ->execute([$username, $hash, self::ROLE_MEMBER, self::STATUS_PENDING, mb_substr($signupIp, 0, 45)]);
        } catch (PDOException $e) {
            // 23000 : doublon (clé unique uq_username).
            if ($e->getCode() === '23000') {
                return null;
            }
            throw $e;
        }

        return (int) $pdo->lastInsertId();
    }

    /** Valide une inscription. false si le compte n'existe pas ou n'était pas en attente. */
    public function approve(int $id): bool
    {
        $statement = $this->database->pdo()->prepare('UPDATE mailpit_users SET status = ?, approved_at = NOW(6) WHERE id = ? AND status = ?');
        $statement->execute([self::STATUS_ACTIVE, $id, self::STATUS_PENDING]);

        return $statement->rowCount() > 0;
    }

    /** Change le rôle d'un compte. false s'il n'existe pas ou avait déjà ce rôle. */
    public function setRole(int $id, string $role): bool
    {
        $statement = $this->database->pdo()->prepare('UPDATE mailpit_users SET role = ? WHERE id = ?');
        $statement->execute([$role, $id]);

        return $statement->rowCount() > 0;
    }

    /** Supprime le compte et ses adresses réservées (les mails restent). false s'il n'existait pas. */
    public function delete(int $id): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_users WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    /** Remplace le haché (mise à niveau à la connexion, même mot de passe) : rien d'autre ne change. */
    public function updatePassword(int $id, string $hash): void
    {
        $this->database->pdo()->prepare('UPDATE mailpit_users SET password = ? WHERE id = ?')->execute([$hash, $id]);
    }

    /**
     * Nouveau mot de passe.
     *
     * @param bool $provisional true : mot de passe provisoire (réinitialisé par un administrateur),
     *                          que le compte devra changer à sa prochaine connexion
     */
    public function changePassword(int $id, string $hash, bool $provisional): bool
    {
        $statement = $this->database->pdo()->prepare('UPDATE mailpit_users SET password = ?, must_change_password = ? WHERE id = ?');
        $statement->execute([$hash, $provisional ? 1 : 0, $id]);

        return $statement->rowCount() > 0;
    }

    /** @return list<string> adresses réservées par le compte, par ordre alphabétique */
    public function addresses(int $userId): array
    {
        $statement = $this->database->pdo()->prepare('SELECT address FROM mailpit_user_addresses WHERE user_id = ? ORDER BY address');
        $statement->execute([$userId]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Réserve une adresse (déjà normalisée) pour ce compte.
     *
     * @return 'reserved'|'mine'|'taken'|'limit' « mine » : déjà réservée par ce compte ; « taken » : par
     *         un autre ; « limit » : le compte a déjà MAX_ADDRESSES adresses
     */
    public function reserve(int $userId, string $address): string
    {
        $owner = $this->owner($address);
        if ($owner !== null) {
            return $owner === $userId ? 'mine' : 'taken';
        }
        if (count($this->addresses($userId)) >= self::MAX_ADDRESSES) {
            return 'limit';
        }

        try {
            $this->database->pdo()->prepare('INSERT INTO mailpit_user_addresses (address, user_id) VALUES (?, ?)')
                ->execute([$address, $userId]);
        } catch (PDOException $e) {
            // 23000 : réservée entre-temps (clé primaire address).
            if ($e->getCode() === '23000') {
                return $this->owner($address) === $userId ? 'mine' : 'taken';
            }
            throw $e;
        }

        return 'reserved';
    }

    /** Libère une adresse réservée par ce compte. false si elle ne l'était pas. */
    public function release(int $userId, string $address): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_user_addresses WHERE user_id = ? AND address = ?');
        $statement->execute([$userId, $address]);

        return $statement->rowCount() > 0;
    }

    /** ID du compte qui a réservé cette adresse, ou null. */
    public function owner(string $address): ?int
    {
        $statement = $this->database->pdo()->prepare('SELECT user_id FROM mailpit_user_addresses WHERE address = ?');
        $statement->execute([$address]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return User */
    private static function row(array $row): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'id'                   => (int) $row['id'],
            'username'             => (string) $row['username'],
            'password'             => (string) $row['password'],
            'role'                 => (string) $row['role'],
            'status'               => (string) $row['status'],
            'must_change_password' => (bool) $row['must_change_password'],
            'created_at'           => new DateTimeImmutable((string) $row['created_at'], $utc),
            'approved_at'          => $row['approved_at'] === null ? null : new DateTimeImmutable((string) $row['approved_at'], $utc),
            'signup_ip'            => $row['signup_ip'] === null ? null : (string) $row['signup_ip'],
        ];
    }
}
