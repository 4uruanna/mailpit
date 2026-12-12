<?php

declare(strict_types=1);

namespace App\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Accès à la table mailpit_tokens (jetons des développeurs).
 *
 * Un jeton ressemble à « mpt_3f9c…» (52 caractères). Seule son empreinte SHA-256 est en base :
 * il n'est visible qu'au moment de sa création.
 *
 * Chaque jeton est celui d'une liste de mails : créé par un compte qui voit l'équipe de la liste
 * (voir App\Auth\Access::canViewTeam), il voit les adresses et les motifs de la liste
 * (mailpit_list_addresses), tels qu'ils sont au moment de l'appel.
 *
 * Un jeton suit son créateur : il n'existe que tant que ce compte voit l'équipe de sa liste. Quand il
 * perd cet accès (retiré de l'équipe ou de l'organisation, rétrogradé), ses jetons de cette équipe
 * sont supprimés (deleteWhereCreatorLostAccess) ; son compte supprimé, tous ses jetons le sont (clé
 * étrangère fk_tokens_created_by).
 *
 * Chaque jeton a sa limite de requêtes (take) : un seau de $rateLimit requêtes (tokens.rate_limit
 * dans config.php, 120 par défaut), qui se remplit de $rateLimit par minute. Une requête en prend
 * une ; seau vide, elle est refusée.
 *
 * @phpstan-type Token array{id: int, name: string, hint: string, created_at: DateTimeImmutable,
 *     last_used_at: ?DateTimeImmutable, list_id: int, created_by: int}
 */
final readonly class TokenRepository
{
    public const string PREFIX = 'mpt_';
    /**
     * Requêtes par minute et par jeton, et rafale permise (capacité du seau), par défaut : le double
     * d'une vérification par seconde, rythme maximal du SDK quand l'API ne peut pas attendre.
     */
    public const int DEFAULT_RATE_LIMIT = 120;

    /**
     * @param int $rateLimit requêtes par minute et par jeton, rafale comprise (tokens.rate_limit),
     *                       0 = sans limite
     */
    public function __construct(
        private Database $database,
        public int $rateLimit = self::DEFAULT_RATE_LIMIT,
    ) {
    }

    /**
     * Crée un jeton pour une liste.
     *
     * @param int $listId    liste du jeton
     * @param int $createdBy compte qui le crée : il doit voir l'équipe de la liste (Access::canViewTeam)
     * @return array{id: int, token: string} le jeton en clair, à afficher une seule fois
     */
    public function create(string $name, int $listId, int $createdBy): array
    {
        $token = self::PREFIX . bin2hex(random_bytes(24));

        $pdo = $this->database->pdo();
        $pdo->prepare('INSERT INTO mailpit_tokens (name, token_hash, token_hint, list_id, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([mb_substr($name, 0, 255), hash('sha256', $token), substr($token, 0, 12), $listId, $createdBy]);

        return ['id' => (int) $pdo->lastInsertId(), 'token' => $token];
    }

    /**
     * Jeton correspondant à la valeur présentée, ou null. Met à jour sa date de dernière utilisation
     * (au plus une fois par minute, pour ne pas écrire en base à chaque requête).
     *
     * @return array{id: int, name: string}|null
     */
    public function authenticate(string $token): ?array
    {
        if (!str_starts_with($token, self::PREFIX) || strlen($token) > 128) {
            return null;
        }

        $pdo = $this->database->pdo();
        $statement = $pdo->prepare('SELECT id, name FROM mailpit_tokens WHERE token_hash = ?');
        $statement->execute([hash('sha256', $token)]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        $pdo->prepare(<<<'SQL'
            UPDATE mailpit_tokens SET last_used_at = NOW(6)
            WHERE id = ? AND (last_used_at IS NULL OR last_used_at < NOW(6) - INTERVAL 1 MINUTE)
            SQL)->execute([(int) $row['id']]);

        return ['id' => (int) $row['id'], 'name' => (string) $row['name']];
    }

    /**
     * Prend une requête dans le seau du jeton $id (sa limite de requêtes).
     *
     * Le seau contient au plus $rateLimit requêtes et en regagne $rateLimit par minute, au prorata du
     * temps écoulé. Une requête en prend une ; s'il en reste moins d'une, elle est refusée, sans rien
     * prendre. Un jeton neuf (rate_remaining à NULL) a son seau plein. Tout se fait en une seule
     * requête UPDATE : deux appels simultanés ne prennent jamais la même requête. Avec $rateLimit à
     * 0, toute requête est permise, sans rien écrire en base.
     *
     * @param DateTimeImmutable|null $at heure de l'appel (les tests la fixent) ; par défaut celle de
     *                                   MySQL, commune à tous les processus PHP
     * @return int 0 si la requête est permise, sinon le nombre de secondes (1 au moins) avant la
     *             prochaine requête permise (en-tête Retry-After)
     */
    public function take(int $id, ?DateTimeImmutable $at = null): int
    {
        if ($this->rateLimit === 0) {
            return 0;
        }

        // Avec une heure fixée, chaque occurrence de « now » est un paramètre.
        $now = $at === null ? 'NOW(6)' : 'CAST(? AS DATETIME(6))';
        $time = $at === null ? [] : [$at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')];
        // Requêtes disponibles à « now » : le reste du seau, plus ce qu'il a regagné depuis, sans
        // dépasser la capacité. GREATEST(0, …) : une horloge qui recule ne vide pas le seau.
        $available = sprintf(
            'IF(rate_remaining IS NULL, %1$d, LEAST(%1$d, rate_remaining'
            . ' + GREATEST(0, TIMESTAMPDIFF(MICROSECOND, rate_updated_at, %2$s)) * %1$d / 60E6))',
            $this->rateLimit,
            $now,
        );

        $pdo = $this->database->pdo();
        $statement = $pdo->prepare(sprintf(
            'UPDATE mailpit_tokens SET rate_remaining = %1$s - 1, rate_updated_at = %2$s WHERE id = ? AND %1$s >= 1',
            $available,
            $now,
        ));
        $statement->execute([...$time, ...$time, $id, ...$time]);
        if ($statement->rowCount() > 0) {
            return 0;
        }

        $statement = $pdo->prepare(sprintf('SELECT %s FROM mailpit_tokens WHERE id = ?', $available));
        $statement->execute([...$time, $id]);
        $remaining = $statement->fetchColumn();
        if ($remaining === false) {
            return 0; // jeton supprimé entre-temps : sa prochaine requête recevra 401
        }

        // Temps pour regagner ce qui manque jusqu'à une requête entière.
        return max(1, (int) ceil((1 - (float) $remaining) * 60 / $this->rateLimit));
    }

    /**
     * Jetons d'une liste, du plus récent au plus ancien, avec l'identifiant de leur créateur.
     *
     * @return list<array{id: int, name: string, hint: string, created_at: DateTimeImmutable, last_used_at: ?DateTimeImmutable, list_id: int, created_by: int, creator: string}>
     */
    public function forList(int $listId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT t.id, t.name, t.token_hint, t.created_at, t.last_used_at, t.list_id, t.created_by, u.username AS creator
            FROM mailpit_tokens t
            JOIN mailpit_users u ON u.id = t.created_by
            WHERE t.list_id = ?
            ORDER BY t.id DESC
            SQL);
        $statement->execute([$listId]);

        return array_map(
            static fn (array $row): array => self::row($row) + ['creator' => (string) $row['creator']],
            $statement->fetchAll(),
        );
    }

    /** @return Token|null */
    public function find(int $id): ?array
    {
        $statement = $this->database->pdo()->prepare('SELECT id, name, token_hint, created_at, last_used_at, list_id, created_by FROM mailpit_tokens WHERE id = ?');
        $statement->execute([$id]);
        $row = $statement->fetch();

        return $row === false ? null : self::row($row);
    }

    /** Supprime le jeton. false s'il n'existait pas. */
    public function delete(int $id): bool
    {
        $statement = $this->database->pdo()->prepare('DELETE FROM mailpit_tokens WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() > 0;
    }

    /**
     * Supprime les jetons que le compte a créés sur des listes dont il ne voit plus l'équipe : il n'est
     * ni membre de l'équipe, ni administrateur de son organisation, ni super administrateur (la règle
     * d'App\Auth\Access::canViewTeam, écrite en SQL). Ses autres jetons ne sont pas touchés.
     *
     * À appeler après chaque changement qui peut lui retirer cet accès, dans la même transaction :
     * retrait d'une équipe ou d'une organisation, fin d'un rôle d'administrateur d'organisation ou de
     * super administrateur. Sans effet si le compte voit toujours toutes ses équipes (par exemple
     * après une promotion).
     *
     * @return int nombre de jetons supprimés
     */
    public function deleteWhereCreatorLostAccess(int $userId): int
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            DELETE t FROM mailpit_tokens t
            JOIN mailpit_users u ON u.id = t.created_by
            JOIN mailpit_lists l ON l.id = t.list_id
            JOIN mailpit_teams team ON team.id = l.team_id
            WHERE t.created_by = ?
              AND u.role <> 'admin'
              AND NOT EXISTS (
                  SELECT 1 FROM mailpit_team_members tm
                  WHERE tm.team_id = team.id AND tm.user_id = t.created_by
              )
              AND NOT EXISTS (
                  SELECT 1 FROM mailpit_organization_members om
                  WHERE om.organization_id = team.organization_id AND om.user_id = t.created_by AND om.role = 'admin'
              )
            SQL);
        $statement->execute([$userId]);

        return $statement->rowCount();
    }

    /**
     * Ce que le jeton a le droit de voir : les adresses et les motifs de sa liste, au moment de
     * l'appel, par ordre alphabétique.
     *
     * @return list<string>
     */
    public function scope(int $tokenId): array
    {
        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT l.address FROM mailpit_tokens t
            JOIN mailpit_list_addresses l ON l.list_id = t.list_id
            WHERE t.id = ?
            SQL);
        $statement->execute([$tokenId]);
        $entries = array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
        sort($entries, SORT_STRING);

        return $entries;
    }

    /** @return Token */
    private static function row(array $row): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'id'           => (int) $row['id'],
            'name'         => (string) $row['name'],
            'hint'         => (string) $row['token_hint'],
            'created_at'   => new DateTimeImmutable((string) $row['created_at'], $utc),
            'last_used_at' => $row['last_used_at'] === null ? null : new DateTimeImmutable((string) $row['last_used_at'], $utc),
            'list_id'      => (int) $row['list_id'],
            'created_by'   => (int) $row['created_by'],
        ];
    }
}
