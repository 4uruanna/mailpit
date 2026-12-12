<?php

declare(strict_types=1);

namespace App\Persistence;

use App\Mailpit\Prefix;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * Accès aux tables des équipes (mailpit_teams, mailpit_team_members) et de leurs listes de mails
 * (mailpit_lists, mailpit_list_addresses, mailpit_list_subscribers).
 *
 * Une équipe appartient à une organisation et y réserve un préfixe d'adresses (App\Mailpit\Prefix) :
 * deux équipes d'une même organisation n'ont jamais de préfixes qui se recouvrent. Ses comptes,
 * pris parmi ceux de l'organisation, ont un rôle :
 *  - « manager » : voit tous les mails du préfixe, gère les membres et les listes de l'équipe ;
 *  - « member »  : s'abonne aux listes de l'équipe, et crée des jetons pour elles.
 *
 * Retiré de l'équipe, un compte perd ses jetons de ses listes, s'il ne voit plus l'équipe autrement
 * (voir TokenRepository::deleteWhereCreatorLostAccess).
 *
 * Une liste a un nom et des adresses (ou des motifs), toutes sous le préfixe de l'équipe. Un membre
 * abonné voit ses mails dans Messages.
 *
 * @phpstan-type Team array{id: int, organization_id: int, name: string, prefix: string, created_at: DateTimeImmutable}
 * @phpstan-type MailingList array{id: int, team_id: int, name: string, created_at: DateTimeImmutable}
 */
final readonly class TeamRepository
{
    public const string ROLE_MANAGER = 'manager';
    public const string ROLE_MEMBER = 'member';
    public const array ROLES = [self::ROLE_MANAGER, self::ROLE_MEMBER];

    public const int NAME_MAX_LENGTH = 100;

    /** Adresses et motifs au plus par liste. */
    public const int MAX_LIST_ADDRESSES = 255;

    public function __construct(private Database $database)
    {
    }

    // ── Équipes ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Crée une équipe.
     *
     * @param string $prefix préfixe déjà normalisé (Prefix::parse)
     * @return int|'name'|'prefix' ID de l'équipe ; « name » : nom déjà pris dans l'organisation ;
     *         « prefix » : le préfixe recouvre celui d'une autre équipe de l'organisation
     */
    public function create(int $organizationId, string $name, string $prefix): int|string
    {
        foreach ($this->forOrganization($organizationId) as $team) {
            if (mb_strtolower($team['name']) === mb_strtolower($name)) {
                return 'name';
            }
            if (Prefix::overlaps($team['prefix'], $prefix)) {
                return 'prefix';
            }
        }

        $pdo = $this->database->pdo();
        try {
            $pdo->prepare('INSERT INTO mailpit_teams (organization_id, name, prefix) VALUES (?, ?, ?)')->execute([$organizationId, $name, $prefix]);
        } catch (PDOException $e) {
            // 23000 : créée entre-temps (clés uniques nom et préfixe).
            if ($e->getCode() === '23000') {
                return str_contains($e->getMessage(), 'uq_organization_prefix') ? 'prefix' : 'name';
            }
            throw $e;
        }

        return (int) $pdo->lastInsertId();
    }

    /** @return Team|null */
    public function find(int $id): ?array
    {
        $statement = $this->database->pdo()->prepare('SELECT id, organization_id, name, prefix, created_at FROM mailpit_teams WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : self::team($row);
    }

    /**
     * Équipes d'une organisation, par nom, avec leurs nombres de membres et de listes.
     *
     * @return list<array{id: int, organization_id: int, name: string, prefix: string, created_at: DateTimeImmutable, members: int, lists: int}>
     */
    public function forOrganization(int $organizationId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT t.id, t.organization_id, t.name, t.prefix, t.created_at,
                   (SELECT COUNT(*) FROM mailpit_team_members m WHERE m.team_id = t.id) AS members,
                   (SELECT COUNT(*) FROM mailpit_lists l WHERE l.team_id = t.id) AS lists
            FROM mailpit_teams t
            WHERE t.organization_id = ?
            ORDER BY t.name
            SQL);
        $statement->execute([$organizationId]);

        return array_map(
            static fn (array $row): array => self::team($row) + ['members' => (int) $row['members'], 'lists' => (int) $row['lists']],
            $statement->fetchAll(),
        );
    }

    /**
     * Équipes d'un compte, par nom, avec son rôle dans chacune.
     *
     * @return list<array{id: int, organization_id: int, name: string, prefix: string, created_at: DateTimeImmutable, role: string}>
     */
    public function forUser(int $userId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT t.id, t.organization_id, t.name, t.prefix, t.created_at, m.role
            FROM mailpit_team_members m
            JOIN mailpit_teams t ON t.id = m.team_id
            WHERE m.user_id = ?
            ORDER BY t.name
            SQL);
        $statement->execute([$userId]);

        return array_map(static fn (array $row): array => self::team($row) + ['role' => (string) $row['role']], $statement->fetchAll());
    }

    /**
     * Équipes des organisations dont le compte est membre, qu'il peut ouvrir (barre latérale du
     * Dashboard) : toutes celles des organisations qu'il administre (toutes, s'il est super
     * administrateur), et ailleurs les siennes. Par nom, avec son rôle dans chacune (null s'il n'en
     * est pas membre).
     *
     * @return list<array{id: int, organization_id: int, name: string, prefix: string, created_at: DateTimeImmutable, role: ?string}>
     */
    public function visibleInOrganizations(int $userId, bool $superAdmin): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT t.id, t.organization_id, t.name, t.prefix, t.created_at, tm.role
            FROM mailpit_teams t
            JOIN mailpit_organization_members om ON om.organization_id = t.organization_id AND om.user_id = ?
            LEFT JOIN mailpit_team_members tm ON tm.team_id = t.id AND tm.user_id = om.user_id
            WHERE ? = 1 OR om.role = 'admin' OR tm.user_id IS NOT NULL
            ORDER BY t.name, t.id
            SQL);
        $statement->execute([$userId, $superAdmin ? 1 : 0]);

        return array_map(
            static fn (array $row): array => self::team($row) + ['role' => $row['role'] === null ? null : (string) $row['role']],
            $statement->fetchAll(),
        );
    }

    /**
     * Renomme une équipe. Son préfixe, ses membres, ses listes et leurs jetons ne changent pas.
     *
     * @param string $name nom déjà nettoyé (OrganizationsController::name)
     * @return 'renamed'|'unchanged'|'name'|'unknown' « unchanged » : l'équipe porte déjà exactement ce
     *         nom ; « name » : nom déjà pris par une autre équipe de l'organisation (sans tenir compte
     *         des majuscules ni des accents, comme la clé unique) ; « unknown » : équipe supprimée entre-temps
     */
    public function rename(int $id, string $name): string
    {
        $team = $this->find($id);
        if ($team === null) {
            return 'unknown';
        }
        if ($team['name'] === $name) {
            return 'unchanged';
        }
        foreach ($this->forOrganization($team['organization_id']) as $other) {
            if ($other['id'] !== $id && mb_strtolower($other['name']) === mb_strtolower($name)) {
                return 'name';
            }
        }

        try {
            $statement = $this->database->pdo()->prepare('UPDATE mailpit_teams SET name = ? WHERE id = ?');
            $statement->execute([$name, $id]);
        } catch (PDOException $e) {
            // 23000 : nom pris entre-temps, ou qui n'en diffère que par ses accents (clé unique
            // uq_organization_name, interclassement utf8mb4_0900_ai_ci).
            if ($e->getCode() === '23000') {
                return 'name';
            }
            throw $e;
        }

        return $statement->rowCount() > 0 ? 'renamed' : 'unknown';
    }

    /** Supprime l'équipe, ses membres, ses listes et leurs jetons (les mails restent). */
    public function delete(int $id): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_teams WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    // ── Membres d'une équipe ─────────────────────────────────────────────────────────────────────

    /**
     * Comptes de l'équipe : ses managers d'abord, puis par identifiant.
     *
     * @return list<array{id: int, username: string, role: string, created_at: DateTimeImmutable}>
     */
    public function members(int $teamId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT u.id, u.username, m.role, m.created_at
            FROM mailpit_team_members m
            JOIN mailpit_users u ON u.id = m.user_id
            WHERE m.team_id = ?
            ORDER BY m.role = 'manager' DESC, u.username
            SQL);
        $statement->execute([$teamId]);
        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'username'   => (string) $row['username'],
            'role'       => (string) $row['role'],
            'created_at' => new DateTimeImmutable((string) $row['created_at'], $utc),
        ], $statement->fetchAll());
    }

    /** Rôle du compte dans l'équipe (« manager », « member »), ou null s'il n'en est pas membre. */
    public function role(int $teamId, int $userId): ?string
    {
        $statement = $this->database->pdo()->prepare('SELECT role FROM mailpit_team_members WHERE team_id = ? AND user_id = ?');
        $statement->execute([$teamId, $userId]);
        $role = $statement->fetchColumn();

        return $role === false ? null : (string) $role;
    }

    /** Ajoute un compte à l'équipe. false s'il en était déjà membre. */
    public function addMember(int $teamId, int $userId, string $role): bool
    {
        try {
            $this->database->pdo()->prepare('INSERT INTO mailpit_team_members (team_id, user_id, role) VALUES (?, ?, ?)')->execute([$teamId, $userId, $role]);
        } catch (PDOException $e) {
            // 23000 : doublon (clé primaire team_id + user_id).
            if ($e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /** Change le rôle d'un membre de l'équipe. false s'il n'est pas membre ou avait déjà ce rôle. */
    public function setRole(int $teamId, int $userId, string $role): bool
    {
        $statement = $this->database->pdo()->prepare('UPDATE mailpit_team_members SET role = ? WHERE team_id = ? AND user_id = ?');
        $statement->execute([$role, $teamId, $userId]);

        return $statement->rowCount() > 0;
    }

    /**
     * Retire un compte de l'équipe et de ses listes. Ses jetons des listes de l'équipe sont supprimés,
     * sauf s'il voit toujours l'équipe (administrateur de l'organisation, ou super administrateur :
     * voir TokenRepository::deleteWhereCreatorLostAccess). false s'il n'en était pas membre.
     */
    public function removeMember(int $teamId, int $userId): bool
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(<<<'SQL'
                DELETE s FROM mailpit_list_subscribers s
                JOIN mailpit_lists l ON l.id = s.list_id
                WHERE l.team_id = ? AND s.user_id = ?
                SQL)->execute([$teamId, $userId]);
            $statement = $pdo->prepare('DELETE FROM mailpit_team_members WHERE team_id = ? AND user_id = ?');
            $statement->execute([$teamId, $userId]);
            new TokenRepository($this->database)->deleteWhereCreatorLostAccess($userId);
            $pdo->commit();

            return $statement->rowCount() > 0;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // ── Listes ───────────────────────────────────────────────────────────────────────────────────

    /** Crée une liste dans l'équipe. null si ce nom y est déjà pris. */
    public function createList(int $teamId, string $name): ?int
    {
        $pdo = $this->database->pdo();
        try {
            $pdo->prepare('INSERT INTO mailpit_lists (team_id, name) VALUES (?, ?)')->execute([$teamId, $name]);
        } catch (PDOException $e) {
            // 23000 : doublon (clé unique team_id + name).
            if ($e->getCode() === '23000') {
                return null;
            }
            throw $e;
        }

        return (int) $pdo->lastInsertId();
    }

    /** @return MailingList|null */
    public function findList(int $id): ?array
    {
        $statement = $this->database->pdo()->prepare('SELECT id, team_id, name, created_at FROM mailpit_lists WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : self::mailingList($row);
    }

    /**
     * Listes d'une équipe, par nom, avec leurs nombres d'adresses et d'abonnés, et si $userId y est abonné.
     *
     * @return list<array{id: int, team_id: int, name: string, created_at: DateTimeImmutable, addresses: int, subscribers: int, subscribed: bool}>
     */
    public function lists(int $teamId, int $userId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT l.id, l.team_id, l.name, l.created_at,
                   (SELECT COUNT(*) FROM mailpit_list_addresses a WHERE a.list_id = l.id) AS addresses,
                   (SELECT COUNT(*) FROM mailpit_list_subscribers s WHERE s.list_id = l.id) AS subscribers,
                   EXISTS (SELECT 1 FROM mailpit_list_subscribers s WHERE s.list_id = l.id AND s.user_id = ?) AS subscribed
            FROM mailpit_lists l
            WHERE l.team_id = ?
            ORDER BY l.name
            SQL);
        $statement->execute([$userId, $teamId]);

        return array_map(static fn (array $row): array => self::mailingList($row) + [
            'addresses'   => (int) $row['addresses'],
            'subscribers' => (int) $row['subscribers'],
            'subscribed'  => (bool) $row['subscribed'],
        ], $statement->fetchAll());
    }

    /**
     * Listes auxquelles le compte est abonné, dans les équipes dont il est encore membre (comme
     * ScopeResolver), avec leur équipe et leur organisation : page d'accueil du Dashboard. Par
     * organisation, équipe, puis liste.
     *
     * @return list<array{id: int, name: string, addresses: int, team_id: int, team: string, organization_id: int, organization: string}>
     */
    public function subscriptions(int $userId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT l.id, l.name, t.id AS team_id, t.name AS team, o.id AS organization_id, o.name AS organization,
                   (SELECT COUNT(*) FROM mailpit_list_addresses a WHERE a.list_id = l.id) AS addresses
            FROM mailpit_list_subscribers s
            JOIN mailpit_lists l ON l.id = s.list_id
            JOIN mailpit_teams t ON t.id = l.team_id
            JOIN mailpit_team_members tm ON tm.team_id = t.id AND tm.user_id = s.user_id
            JOIN mailpit_organizations o ON o.id = t.organization_id
            WHERE s.user_id = ?
            ORDER BY o.name, t.name, l.name, l.id
            SQL);
        $statement->execute([$userId]);

        return array_map(static fn (array $row): array => [
            'id'              => (int) $row['id'],
            'name'            => (string) $row['name'],
            'addresses'       => (int) $row['addresses'],
            'team_id'         => (int) $row['team_id'],
            'team'            => (string) $row['team'],
            'organization_id' => (int) $row['organization_id'],
            'organization'    => (string) $row['organization'],
        ], $statement->fetchAll());
    }

    /** Supprime la liste, ses adresses, ses abonnés et ses jetons (les mails restent). */
    public function deleteList(int $id): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_lists WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    /** @return list<string> adresses et motifs de la liste, par ordre alphabétique */
    public function listAddresses(int $listId): array
    {
        $statement = $this->database->pdo()->prepare('SELECT address FROM mailpit_list_addresses WHERE list_id = ? ORDER BY address');
        $statement->execute([$listId]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Ajoute une adresse ou un motif (déjà normalisé, et vérifié avec Prefix::covers) à la liste.
     *
     * @return 'added'|'exists'|'limit'
     */
    public function addListAddress(int $listId, string $address): string
    {
        $existing = $this->listAddresses($listId);
        if (in_array($address, $existing, true)) {
            return 'exists';
        }
        if (count($existing) >= self::MAX_LIST_ADDRESSES) {
            return 'limit';
        }

        try {
            $this->database->pdo()->prepare('INSERT INTO mailpit_list_addresses (list_id, address) VALUES (?, ?)')->execute([$listId, $address]);
        } catch (PDOException $e) {
            // 23000 : ajoutée entre-temps (clé primaire list_id + address).
            if ($e->getCode() === '23000') {
                return 'exists';
            }
            throw $e;
        }

        return 'added';
    }

    /** Retire une adresse ou un motif de la liste. false s'il n'y était pas. */
    public function removeListAddress(int $listId, string $address): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_list_addresses WHERE list_id = ? AND address = ?');
        $statement->execute([$listId, $address]);

        return $statement->rowCount() > 0;
    }

    // ── Abonnés ──────────────────────────────────────────────────────────────────────────────────

    /** @return list<array{id: int, username: string}> abonnés de la liste, par identifiant */
    public function subscribers(int $listId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT u.id, u.username
            FROM mailpit_list_subscribers s
            JOIN mailpit_users u ON u.id = s.user_id
            WHERE s.list_id = ?
            ORDER BY u.username
            SQL);
        $statement->execute([$listId]);

        return array_map(static fn (array $row): array => ['id' => (int) $row['id'], 'username' => (string) $row['username']], $statement->fetchAll());
    }

    public function isSubscribed(int $listId, int $userId): bool
    {
        $statement = $this->database->pdo()->prepare('SELECT 1 FROM mailpit_list_subscribers WHERE list_id = ? AND user_id = ?');
        $statement->execute([$listId, $userId]);

        return $statement->fetchColumn() !== false;
    }

    /** Abonne un compte à la liste. false s'il l'était déjà. */
    public function subscribe(int $listId, int $userId): bool
    {
        $statement = $this->database->pdo()->prepare('INSERT IGNORE INTO mailpit_list_subscribers (list_id, user_id) VALUES (?, ?)');
        $statement->execute([$listId, $userId]);

        return $statement->rowCount() > 0;
    }

    /** Désabonne un compte de la liste. false s'il n'y était pas abonné. */
    public function unsubscribe(int $listId, int $userId): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_list_subscribers WHERE list_id = ? AND user_id = ?');
        $statement->execute([$listId, $userId]);

        return $statement->rowCount() > 0;
    }

    /** @return Team */
    private static function team(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'organization_id' => (int) $row['organization_id'],
            'name'            => (string) $row['name'],
            'prefix'          => (string) $row['prefix'],
            'created_at'      => new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
        ];
    }

    /** @return MailingList */
    private static function mailingList(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'team_id'    => (int) $row['team_id'],
            'name'       => (string) $row['name'],
            'created_at' => new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
        ];
    }
}
