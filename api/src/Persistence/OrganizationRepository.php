<?php

declare(strict_types=1);

namespace App\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

/**
 * Accès aux tables mailpit_organizations, mailpit_organization_domains et mailpit_organization_members.
 *
 * Une organisation reçoit ses mails sur ses domaines (« acme.mail.amnesic.dev », « fly.gutilabcloud.com ») :
 * un domaine n'appartient qu'à une organisation. Ses comptes ont un rôle :
 *  - « admin »  : administrateur de l'organisation, voit tous les mails de ses domaines, gère ses
 *                 membres et ses équipes ;
 *  - « member » : peut être ajouté à ses équipes.
 *
 * Les organisations et leurs domaines sont créés par un super administrateur. Un compte retiré de
 * l'organisation, ou qui n'en est plus administrateur, perd ses jetons des listes des équipes qu'il ne
 * voit plus (voir TokenRepository::deleteWhereCreatorLostAccess).
 *
 * @phpstan-type Organization array{id: int, name: string, created_at: DateTimeImmutable}
 */
final readonly class OrganizationRepository
{
    public const string ROLE_ADMIN = 'admin';
    public const string ROLE_MEMBER = 'member';
    public const array ROLES = [self::ROLE_ADMIN, self::ROLE_MEMBER];

    public const int NAME_MAX_LENGTH = 100;

    /** Domaines au plus par organisation. */
    public const int MAX_DOMAINS = 20;

    public function __construct(private Database $database)
    {
    }

    /**
     * Crée une organisation avec son premier domaine.
     *
     * @param string $domain domaine déjà normalisé (Domain::parse)
     * @return int|'name'|'domain' ID de l'organisation ; « name » : nom déjà pris ; « domain » :
     *         domaine déjà attribué à une organisation
     */
    public function create(string $name, string $domain): int|string
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            try {
                $pdo->prepare('INSERT INTO mailpit_organizations (name) VALUES (?)')->execute([$name]);
            } catch (PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
                $pdo->rollBack();

                return 'name';
            }
            $id = (int) $pdo->lastInsertId();

            if (!$this->insertDomain($pdo, $id, $domain)) {
                $pdo->rollBack();

                return 'domain';
            }
            $pdo->commit();

            return $id;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return Organization|null */
    public function find(int $id): ?array
    {
        $statement = $this->database->pdo()->prepare('SELECT id, name, created_at FROM mailpit_organizations WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : self::row($row);
    }

    /**
     * Toutes les organisations, par nom, avec leurs domaines et leurs nombres de membres et d'équipes.
     *
     * @return list<array{id: int, name: string, created_at: DateTimeImmutable, domains: list<string>, members: int, teams: int}>
     */
    public function all(): array
    {
        $rows = $this->database->pdo()->query(<<<'SQL'
            SELECT o.id, o.name, o.created_at,
                   (SELECT COUNT(*) FROM mailpit_organization_members m WHERE m.organization_id = o.id) AS members,
                   (SELECT COUNT(*) FROM mailpit_teams t WHERE t.organization_id = o.id) AS teams
            FROM mailpit_organizations o
            ORDER BY o.name
            SQL)->fetchAll();

        return $this->withDomains(array_map(
            static fn (array $row): array => self::row($row) + ['members' => (int) $row['members'], 'teams' => (int) $row['teams']],
            $rows,
        ));
    }

    /**
     * Organisations d'un compte, par nom, avec son rôle dans chacune et leurs domaines.
     *
     * @return list<array{id: int, name: string, created_at: DateTimeImmutable, role: string, domains: list<string>}>
     */
    public function forUser(int $userId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT o.id, o.name, o.created_at, m.role
            FROM mailpit_organization_members m
            JOIN mailpit_organizations o ON o.id = m.organization_id
            WHERE m.user_id = ?
            ORDER BY o.name
            SQL);
        $statement->execute([$userId]);

        return $this->withDomains(array_map(
            static fn (array $row): array => self::row($row) + ['role' => (string) $row['role']],
            $statement->fetchAll(),
        ));
    }

    /** Supprime l'organisation : ses domaines, ses membres, ses équipes, leurs listes et leurs jetons (les mails restent). */
    public function delete(int $id): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_organizations WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    // ── Domaines ─────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> domaines de l'organisation, par ordre alphabétique */
    public function domains(int $organizationId): array
    {
        $statement = $this->database->pdo()->prepare('SELECT domain FROM mailpit_organization_domains WHERE organization_id = ? ORDER BY domain');
        $statement->execute([$organizationId]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** ID de l'organisation qui possède ce domaine (normalisé), ou null. */
    public function domainOwner(string $domain): ?int
    {
        $statement = $this->database->pdo()->prepare('SELECT organization_id FROM mailpit_organization_domains WHERE domain = ?');
        $statement->execute([$domain]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Donne un domaine (normalisé) à l'organisation : ses administrateurs voient dès lors tous les
     * mails de ce domaine, y compris ceux déjà reçus.
     *
     * @return 'added'|'mine'|'taken'|'limit' « mine » : déjà à cette organisation ; « taken » : à une
     *         autre ; « limit » : MAX_DOMAINS domaines déjà
     */
    public function addDomain(int $organizationId, string $domain): string
    {
        $owner = $this->domainOwner($domain);
        if ($owner !== null) {
            return $owner === $organizationId ? 'mine' : 'taken';
        }
        if (count($this->domains($organizationId)) >= self::MAX_DOMAINS) {
            return 'limit';
        }
        if (!$this->insertDomain($this->database->pdo(), $organizationId, $domain)) {
            // Attribué entre-temps (clé primaire domain).
            return $this->domainOwner($domain) === $organizationId ? 'mine' : 'taken';
        }

        return 'added';
    }

    /**
     * Retire un domaine à l'organisation. Les adresses de ce domaine quittent les listes de ses
     * équipes. false s'il n'était pas à elle.
     */
    public function removeDomain(int $organizationId, string $domain): bool
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('DELETE FROM mailpit_organization_domains WHERE organization_id = ? AND domain = ?');
            $statement->execute([$organizationId, $domain]);
            $removed = $statement->rowCount() > 0;
            if ($removed) {
                $pdo->prepare(<<<'SQL'
                    DELETE a FROM mailpit_list_addresses a
                    JOIN mailpit_lists l ON l.id = a.list_id
                    JOIN mailpit_teams t ON t.id = l.team_id
                    WHERE t.organization_id = ? AND SUBSTRING_INDEX(a.address, '@', -1) = ?
                    SQL)->execute([$organizationId, $domain]);
            }
            $pdo->commit();

            return $removed;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    // ── Membres ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Comptes de l'organisation : ses administrateurs d'abord, puis par identifiant.
     *
     * @return list<array{id: int, username: string, role: string, created_at: DateTimeImmutable, teams: int}>
     */
    public function members(int $organizationId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT u.id, u.username, m.role, m.created_at,
                   (SELECT COUNT(*) FROM mailpit_team_members tm
                    JOIN mailpit_teams t ON t.id = tm.team_id
                    WHERE tm.user_id = u.id AND t.organization_id = m.organization_id) AS teams
            FROM mailpit_organization_members m
            JOIN mailpit_users u ON u.id = m.user_id
            WHERE m.organization_id = ?
            ORDER BY m.role = 'admin' DESC, u.username
            SQL);
        $statement->execute([$organizationId]);
        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $row): array => [
            'id'         => (int) $row['id'],
            'username'   => (string) $row['username'],
            'role'       => (string) $row['role'],
            'created_at' => new DateTimeImmutable((string) $row['created_at'], $utc),
            'teams'      => (int) $row['teams'],
        ], $statement->fetchAll());
    }

    /** Rôle du compte dans l'organisation (« admin », « member »), ou null s'il n'en est pas membre. */
    public function role(int $organizationId, int $userId): ?string
    {
        $statement = $this->database->pdo()->prepare('SELECT role FROM mailpit_organization_members WHERE organization_id = ? AND user_id = ?');
        $statement->execute([$organizationId, $userId]);
        $role = $statement->fetchColumn();

        return $role === false ? null : (string) $role;
    }

    /** Ajoute un compte à l'organisation. false s'il en était déjà membre. */
    public function addMember(int $organizationId, int $userId, string $role): bool
    {
        try {
            $this->database->pdo()->prepare('INSERT INTO mailpit_organization_members (organization_id, user_id, role) VALUES (?, ?, ?)')
                ->execute([$organizationId, $userId, $role]);
        } catch (PDOException $e) {
            // 23000 : doublon (clé primaire organization_id + user_id).
            if ($e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * Change le rôle d'un membre. Un administrateur redevenu simple membre perd ses jetons des listes
     * des équipes dont il n'est pas membre (sauf super administrateur : voir
     * TokenRepository::deleteWhereCreatorLostAccess). false s'il n'est pas membre ou avait déjà ce rôle.
     */
    public function setRole(int $organizationId, int $userId, string $role): bool
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $statement = $pdo->prepare('UPDATE mailpit_organization_members SET role = ? WHERE organization_id = ? AND user_id = ?');
            $statement->execute([$role, $organizationId, $userId]);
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

    /**
     * Retire un compte de l'organisation, de ses équipes et de leurs listes. Ses jetons des listes de
     * l'organisation sont supprimés (sauf super administrateur, qui les voit toujours : voir
     * TokenRepository::deleteWhereCreatorLostAccess). false s'il n'en était pas membre.
     */
    public function removeMember(int $organizationId, int $userId): bool
    {
        $pdo = $this->database->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(<<<'SQL'
                DELETE s FROM mailpit_list_subscribers s
                JOIN mailpit_lists l ON l.id = s.list_id
                JOIN mailpit_teams t ON t.id = l.team_id
                WHERE t.organization_id = ? AND s.user_id = ?
                SQL)->execute([$organizationId, $userId]);
            $pdo->prepare(<<<'SQL'
                DELETE tm FROM mailpit_team_members tm
                JOIN mailpit_teams t ON t.id = tm.team_id
                WHERE t.organization_id = ? AND tm.user_id = ?
                SQL)->execute([$organizationId, $userId]);
            $statement = $pdo->prepare('DELETE FROM mailpit_organization_members WHERE organization_id = ? AND user_id = ?');
            $statement->execute([$organizationId, $userId]);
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

    /** false si le domaine est déjà attribué (clé primaire). */
    private function insertDomain(PDO $pdo, int $organizationId, string $domain): bool
    {
        try {
            $pdo->prepare('INSERT INTO mailpit_organization_domains (domain, organization_id) VALUES (?, ?)')->execute([$domain, $organizationId]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * @template T of array{id: int}
     * @param list<T> $organizations
     * @return list<T&array{domains: list<string>}>
     */
    private function withDomains(array $organizations): array
    {
        $domains = [];
        foreach ($this->database->pdo()->query('SELECT organization_id, domain FROM mailpit_organization_domains ORDER BY domain')->fetchAll() as $row) {
            $domains[(int) $row['organization_id']][] = (string) $row['domain'];
        }

        return array_map(static fn (array $organization): array => $organization + ['domains' => $domains[$organization['id']] ?? []], $organizations);
    }

    /** @return Organization */
    private static function row(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'created_at' => new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
        ];
    }
}
