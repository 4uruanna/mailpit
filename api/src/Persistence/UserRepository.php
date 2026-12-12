<?php

declare(strict_types=1);

namespace App\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * Accès à la table mailpit_users (comptes du Dashboard).
 *
 * Deux rôles d'instance :
 *  - « admin »  : super administrateur, voit tous les mails, gère les comptes et les organisations ;
 *  - « member » : membre, voit les mails que lui ouvrent ses rôles dans ses organisations (voir ScopeResolver).
 *
 * Un compte « pending » (inscription pas encore validée par un administrateur) ne peut pas se connecter.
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
     * les autres par identifiant. Sans le haché du mot de passe ; avec le nombre de ses organisations.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->database->pdo()->query(<<<'SQL'
            SELECT u.id, u.username, u.role, u.status, u.must_change_password, u.created_at, u.approved_at, u.signup_ip,
                   (SELECT COUNT(*) FROM mailpit_organization_members m WHERE m.user_id = u.id) AS organizations
            FROM mailpit_users u
            ORDER BY u.status = 'pending' DESC, IF(u.status = 'pending', u.created_at, NULL), u.username
            SQL)->fetchAll();

        return array_map(static function (array $row): array {
            $user = self::row($row + ['password' => '']) + ['organizations' => (int) $row['organizations']];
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

    /**
     * Change le rôle d'un compte. Un super administrateur redevenu membre perd ses jetons des listes
     * des équipes qu'il ne voit plus (ni membre de l'équipe, ni administrateur de son organisation :
     * voir TokenRepository::deleteWhereCreatorLostAccess). false s'il n'existe pas ou avait déjà ce rôle.
     */
    public function setRole(int $id, string $role): bool
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('UPDATE mailpit_users SET role = ? WHERE id = ?');
            $statement->execute([$role, $id]);
            new TokenRepository($this->database)->deleteWhereCreatorLostAccess($id);
            $pdo->commit();

            return $statement->rowCount() > 0;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Supprime le compte : il quitte ses organisations, ses équipes et ses listes, et ses jetons sont
     * supprimés (les mails restent). false s'il n'existait pas.
     *
     * Les jetons sont supprimés explicitement, dans la même transaction, en plus de la clé étrangère
     * fk_tokens_created_by (ON DELETE CASCADE) : un jeton ne doit jamais survivre à son créateur, même
     * sur une base où cette clé manquerait (migration interrompue).
     */
    public function delete(int $id): bool
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM mailpit_tokens WHERE created_by = ?')->execute([$id]);
            $statement = $pdo->prepare('DELETE FROM mailpit_users WHERE id = ?');
            $statement->execute([$id]);
            $pdo->commit();

            return $statement->rowCount() > 0;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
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
