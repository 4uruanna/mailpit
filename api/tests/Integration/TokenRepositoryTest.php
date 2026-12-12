<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\TokenRepository;
use App\Persistence\UserRepository;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;

final class TokenRepositoryTest extends DatabaseTestCase
{
    private TokenRepository $tokens;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tokens = new TokenRepository($this->database);
    }

    public function testCreateStoresOnlyTheHash(): void
    {
        $created = $this->createListToken(['alice@test.fr']);

        self::assertMatchesRegularExpression('/^mpt_[0-9a-f]{48}$/', $created['token']);
        $row = $this->pdo->query('SELECT * FROM mailpit_tokens')->fetch();
        self::assertSame($created['id'], (int) $row['id']);
        self::assertSame('Projet A', $row['name']);
        self::assertSame(hash('sha256', $created['token']), $row['token_hash']);
        self::assertSame(substr($created['token'], 0, 12), $row['token_hint']);
        self::assertNull($row['last_used_at']);
        self::assertSame([$created['list_id'], $created['user_id']], [(int) $row['list_id'], (int) $row['created_by']]);
    }

    public function testAuthenticate(): void
    {
        $created = $this->createListToken(['alice@test.fr']);

        self::assertSame(['id' => $created['id'], 'name' => 'Projet A'], $this->tokens->authenticate($created['token']));
        self::assertNotNull($this->scalar('SELECT last_used_at FROM mailpit_tokens'));

        self::assertNull($this->tokens->authenticate($created['token'] . 'x'));
        self::assertNull($this->tokens->authenticate('mpt_inconnu'));
        self::assertNull($this->tokens->authenticate(substr($created['token'], 4)), 'sans le préfixe mpt_');
        self::assertNull($this->tokens->authenticate('mpt_' . str_repeat('a', 200)), 'trop long');
    }

    public function testLastUsedIsUpdatedAtMostOncePerMinute(): void
    {
        $created = $this->createListToken(['alice@test.fr']);
        $this->pdo->exec("UPDATE mailpit_tokens SET last_used_at = '2026-01-01 00:00:00'");

        $this->tokens->authenticate($created['token']);
        $first = $this->scalar('SELECT last_used_at FROM mailpit_tokens');
        self::assertNotSame('2026-01-01 00:00:00.000000', $first);

        $this->tokens->authenticate($created['token']);
        self::assertSame($first, $this->scalar('SELECT last_used_at FROM mailpit_tokens'));
    }

    public function testFindAndForList(): void
    {
        $a = $this->createListToken(['alice@test.fr']);
        $b = $this->tokens->create(str_repeat('é', 300), $a['list_id'], $a['user_id']);
        $other = $this->createListToken(['bob@test.fr'], 'Autre liste');

        $found = $this->tokens->find($a['id']);
        self::assertNotNull($found);
        self::assertSame('Projet A', $found['name']);
        self::assertSame(substr($a['token'], 0, 12), $found['hint']);
        self::assertInstanceOf(\DateTimeImmutable::class, $found['created_at']);
        self::assertNull($found['last_used_at']);
        self::assertSame($a['list_id'], $found['list_id']);
        self::assertSame($a['user_id'], $found['created_by']);
        self::assertNull($this->tokens->find(999));

        $tokens = $this->tokens->forList($a['list_id']);
        self::assertSame([$b['id'], $a['id']], array_column($tokens, 'id'), 'du plus récent au plus ancien, ceux de la liste seulement');
        self::assertSame(str_repeat('é', 255), $tokens[0]['name'], 'nom coupé à 255 caractères');
        self::assertSame(['developpeur', 'developpeur'], array_column($tokens, 'creator'));
        self::assertSame([$other['id']], array_column($this->tokens->forList($other['list_id']), 'id'));
    }

    public function testScopeIsTheListAsItIsNow(): void
    {
        $created = $this->createListToken(['monapp-*@test.fr', 'alice@test.fr']);
        $empty = $this->createListToken([], 'Vide');

        self::assertSame(['alice@test.fr', 'monapp-*@test.fr'], $this->tokens->scope($created['id']), 'par ordre alphabétique');
        self::assertSame([], $this->tokens->scope($empty['id']));
        self::assertSame([], $this->tokens->scope(999));

        // Le périmètre suit la liste, à chaque appel.
        $teams = new TeamRepository($this->database);
        $teams->addListAddress($created['list_id'], 'bob@test.fr');
        $teams->removeListAddress($created['list_id'], 'alice@test.fr');
        self::assertSame(['bob@test.fr', 'monapp-*@test.fr'], $this->tokens->scope($created['id']));
    }

    public function testDelete(): void
    {
        $a = $this->createListToken(['alice@test.fr']);

        self::assertTrue($this->tokens->delete($a['id']));
        self::assertFalse($this->tokens->delete($a['id']));
        self::assertNull($this->tokens->authenticate($a['token']));
        self::assertSame(['alice@test.fr'], new TeamRepository($this->database)->listAddresses($a['list_id']), 'la liste ne bouge pas');
    }

    public function testListAndCreatorAreMandatory(): void
    {
        // Chaque jeton a une liste et un créateur, et part avec eux : la base refuse un jeton sans liste.
        $columns = $this->pdo->query(<<<'SQL'
            SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME IN ('list_id', 'created_by')
            ORDER BY COLUMN_NAME
            SQL)->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['created_by' => 'NO', 'list_id' => 'NO'], $columns);

        $rules = $this->pdo->query(<<<'SQL'
            SELECT CONSTRAINT_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens'
            ORDER BY CONSTRAINT_NAME
            SQL)->fetchAll(\PDO::FETCH_KEY_PAIR);
        self::assertSame(['fk_tokens_created_by' => 'CASCADE', 'fk_tokens_list' => 'CASCADE'], $rules);

        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_token_addresses'"));

        $this->expectException(PDOException::class);
        $this->pdo->exec("INSERT INTO mailpit_tokens (name, token_hash, token_hint) VALUES ('Sans liste', REPEAT('a', 64), 'mpt_aaaaaaaa')");
    }

    // ── Un jeton suit son créateur ───────────────────────────────────────────────────────────────

    /**
     * Acme (acme.test.fr) et ses équipes QA et Dev, une liste par équipe ; Globex et son équipe Ops,
     * avec une liste. Comptes : root (super administrateur, membre d'aucune équipe), alice
     * (administratrice d'Acme, membre de QA), bob (membre de QA et de Dev, et d'Ops chez Globex),
     * carol (membre de QA).
     *
     * @return array{acme: int, globex: int, teams: array<string, int>, lists: array<string, int>, users: array<string, int>}
     */
    private function organizations(): array
    {
        $organizations = new OrganizationRepository($this->database);
        $teams = new TeamRepository($this->database);

        $users = [];
        foreach (['root' => 'admin', 'alice' => 'member', 'bob' => 'member', 'carol' => 'member'] as $username => $role) {
            $this->pdo->prepare("INSERT INTO mailpit_users (username, password, role, status) VALUES (?, 'haché', ?, 'active')")->execute([$username, $role]);
            $users[$username] = (int) $this->pdo->lastInsertId();
        }

        $acme = (int) $organizations->create('Acme', 'acme.test.fr');
        $globex = (int) $organizations->create('Globex', 'globex.test.fr');
        $organizations->addMember($acme, $users['alice'], 'admin');
        $organizations->addMember($acme, $users['bob'], 'member');
        $organizations->addMember($acme, $users['carol'], 'member');
        $organizations->addMember($globex, $users['bob'], 'member');

        $ids = ['qa' => (int) $teams->create($acme, 'QA', 'qa-'), 'dev' => (int) $teams->create($acme, 'Dev', 'dev-'), 'ops' => (int) $teams->create($globex, 'Ops', 'ops-')];
        $teams->addMember($ids['qa'], $users['alice'], 'member');
        $teams->addMember($ids['qa'], $users['bob'], 'member');
        $teams->addMember($ids['qa'], $users['carol'], 'member');
        $teams->addMember($ids['dev'], $users['bob'], 'member');
        $teams->addMember($ids['ops'], $users['bob'], 'member');

        $lists = [];
        foreach ($ids as $team => $id) {
            $lists[$team] = (int) $teams->createList($id, 'Liste ' . $team);
        }

        return ['acme' => $acme, 'globex' => $globex, 'teams' => $ids, 'lists' => $lists, 'users' => $users];
    }

    /** Jeton « {compte} {équipe} » créé par ce compte pour la liste de cette équipe. */
    private function token(array $setup, string $username, string $team): int
    {
        return $this->tokens->create($username . ' ' . $team, $setup['lists'][$team], $setup['users'][$username])['id'];
    }

    /** @return list<string> noms des jetons restants, par ordre alphabétique */
    private function remaining(): array
    {
        return array_map('strval', $this->pdo->query('SELECT name FROM mailpit_tokens ORDER BY name')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testRemovedFromATeamLosesItsTokensForTheTeamLists(): void
    {
        $setup = $this->organizations();
        $this->token($setup, 'bob', 'qa');
        $this->token($setup, 'bob', 'dev');
        $this->token($setup, 'carol', 'qa');
        $this->token($setup, 'alice', 'qa');
        $teams = new TeamRepository($this->database);

        self::assertTrue($teams->removeMember($setup['teams']['qa'], $setup['users']['bob']));
        self::assertSame(['alice qa', 'bob dev', 'carol qa'], $this->remaining(), 'son jeton de Dev et celui de carol restent');

        // Administratrice d'Acme, alice voit toujours l'équipe : son jeton reste.
        self::assertTrue($teams->removeMember($setup['teams']['qa'], $setup['users']['alice']));
        self::assertSame(['alice qa', 'bob dev', 'carol qa'], $this->remaining());

        self::assertFalse($teams->removeMember($setup['teams']['qa'], $setup['users']['bob']), 'déjà retiré');
    }

    public function testRemovedFromAnOrganizationLosesItsTokensForItsLists(): void
    {
        $setup = $this->organizations();
        $organizations = new OrganizationRepository($this->database);
        $this->token($setup, 'bob', 'qa');
        $this->token($setup, 'bob', 'dev');
        $this->token($setup, 'bob', 'ops');
        $this->token($setup, 'carol', 'qa');
        // Un super administrateur voit toutes les équipes : retiré d'Acme, il garde son jeton.
        $organizations->addMember($setup['acme'], $setup['users']['root'], 'member');
        $this->token($setup, 'root', 'dev');

        self::assertTrue($organizations->removeMember($setup['acme'], $setup['users']['bob']));
        self::assertSame(['bob ops', 'carol qa', 'root dev'], $this->remaining(), 'son jeton chez Globex reste');

        self::assertTrue($organizations->removeMember($setup['acme'], $setup['users']['root']));
        self::assertSame(['bob ops', 'carol qa', 'root dev'], $this->remaining());
    }

    public function testDemotedOrganizationAdministratorKeepsOnlyTheTokensOfItsTeams(): void
    {
        $setup = $this->organizations();
        $organizations = new OrganizationRepository($this->database);
        // alice, administratrice d'Acme, a créé un jeton pour QA (son équipe) et un pour Dev (qu'elle gère sans en être).
        $this->token($setup, 'alice', 'qa');
        $this->token($setup, 'alice', 'dev');
        $this->token($setup, 'bob', 'dev');

        self::assertFalse($organizations->setRole($setup['acme'], $setup['users']['alice'], 'admin'), 'rôle inchangé');
        self::assertSame(['alice dev', 'alice qa', 'bob dev'], $this->remaining());

        self::assertTrue($organizations->setRole($setup['acme'], $setup['users']['alice'], 'member'));
        self::assertSame(['alice qa', 'bob dev'], $this->remaining());

        // Promue de nouveau : rien ne revient, rien d'autre ne part.
        self::assertTrue($organizations->setRole($setup['acme'], $setup['users']['alice'], 'admin'));
        self::assertSame(['alice qa', 'bob dev'], $this->remaining());
    }

    public function testDemotedSuperAdministratorKeepsOnlyTheTokensOfTeamsItStillSees(): void
    {
        $setup = $this->organizations();
        $teams = new TeamRepository($this->database);
        $organizations = new OrganizationRepository($this->database);
        $users = new UserRepository($this->database);
        // root : membre de QA, administrateur de Globex, rien dans Dev.
        $organizations->addMember($setup['acme'], $setup['users']['root'], 'member');
        $teams->addMember($setup['teams']['qa'], $setup['users']['root'], 'member');
        $organizations->addMember($setup['globex'], $setup['users']['root'], 'admin');
        foreach (['qa', 'dev', 'ops'] as $team) {
            $this->token($setup, 'root', $team);
        }
        $this->token($setup, 'bob', 'dev');

        self::assertTrue($users->setRole($setup['users']['root'], 'member'));
        self::assertSame(['bob dev', 'root ops', 'root qa'], $this->remaining());

        // Membres promus super administrateurs : ils ne perdent rien.
        self::assertTrue($users->setRole($setup['users']['bob'], 'admin'));
        self::assertSame(['bob dev', 'root ops', 'root qa'], $this->remaining());
    }

    public function testDeletedAccountTakesItsTokens(): void
    {
        $setup = $this->organizations();
        $this->token($setup, 'bob', 'qa');
        $this->token($setup, 'bob', 'ops');
        $this->token($setup, 'carol', 'qa');

        self::assertTrue(new UserRepository($this->database)->delete($setup['users']['bob']));
        self::assertSame(['carol qa'], $this->remaining());
    }

    public function testDeleteWhereCreatorLostAccess(): void
    {
        $setup = $this->organizations();
        $this->token($setup, 'bob', 'qa');
        $this->token($setup, 'carol', 'qa');

        // Rien à supprimer tant que les droits n'ont pas changé.
        self::assertSame(0, $this->tokens->deleteWhereCreatorLostAccess($setup['users']['bob']));

        // Droits retirés hors du dépôt (à la main, en base) : la règle ne touche que ce compte.
        $this->pdo->exec('DELETE FROM mailpit_team_members');
        self::assertSame(1, $this->tokens->deleteWhereCreatorLostAccess($setup['users']['bob']));
        self::assertSame(['carol qa'], $this->remaining());
    }

    public function testEachTokenTakes120RequestsAtOnceThenOneEveryHalfSecond(): void
    {
        $a = $this->createListToken(['alice@test.fr']);
        $b = $this->createListToken(['bob@test.fr'], 'Autre liste');
        $t = self::at('10:00:00');

        self::assertSame(TokenRepository::DEFAULT_RATE_LIMIT, $this->allowed($a['id'], $t, 200), 'seau plein au départ : 120 de suite');
        self::assertSame(1, $this->tokens->take($a['id'], $t), 'la 121e attend 1 s (Retry-After)');
        self::assertSame(0, $this->tokens->take($b['id'], $t), 'chaque jeton a son seau');

        self::assertSame(1, $this->tokens->take($a['id'], self::at('10:00:00.4')), '0,4 s : 0,8 requête regagnée');
        self::assertSame(0, $this->tokens->take($a['id'], self::at('10:00:00.5')), '0,5 s : une requête regagnée');
        self::assertSame(1, $this->tokens->take($a['id'], self::at('10:00:00.5')));
    }

    public function testBucketRefills120PerMinuteUpToItsCapacity(): void
    {
        $token = $this->createListToken(['alice@test.fr']);
        $this->allowed($token['id'], self::at('10:00:00'), TokenRepository::DEFAULT_RATE_LIMIT);

        self::assertSame(20, $this->allowed($token['id'], self::at('10:00:10'), 200), '10 s : 20 requêtes');
        self::assertSame(TokenRepository::DEFAULT_RATE_LIMIT, $this->allowed($token['id'], self::at('11:00:00'), 200), '1 h : le seau ne dépasse pas 120');
    }

    public function testRefusedRequestsTakeNothing(): void
    {
        $token = $this->createListToken(['alice@test.fr']);
        $this->allowed($token['id'], self::at('10:00:00'), TokenRepository::DEFAULT_RATE_LIMIT);

        self::assertSame(0, $this->allowed($token['id'], self::at('10:00:00.25'), 50));
        self::assertSame(1, $this->allowed($token['id'], self::at('10:00:00.5'), 50), 'les 50 refus n\'ont rien pris');
    }

    public function testClockGoingBackwardsDoesNotEmptyTheBucket(): void
    {
        $token = $this->createListToken(['alice@test.fr']);
        $this->allowed($token['id'], self::at('10:00:00'), 100);

        self::assertSame(20, $this->allowed($token['id'], self::at('09:59:50'), 50));
    }

    public function testTakeUsesTheMysqlClockByDefault(): void
    {
        $token = $this->createListToken(['alice@test.fr']);
        self::assertNull($this->scalar('SELECT rate_remaining FROM mailpit_tokens'), 'jeton neuf : seau plein');

        self::assertSame(0, $this->tokens->take($token['id']));
        self::assertEqualsWithDelta(119.0, (float) $this->scalar('SELECT rate_remaining FROM mailpit_tokens'), 0.01);
        self::assertNotNull($this->scalar('SELECT rate_updated_at FROM mailpit_tokens'));

        // Seau presque vide, figé (dernière requête « dans le futur » : rien n'est regagné d'ici là).
        $this->pdo->exec('UPDATE mailpit_tokens SET rate_remaining = 0.5, rate_updated_at = NOW(6) + INTERVAL 1 HOUR');
        self::assertSame(1, $this->tokens->take($token['id']));
        self::assertSame(0.5, (float) $this->scalar('SELECT rate_remaining FROM mailpit_tokens'), 'refusée : rien de pris');
    }

    public function testConfiguredLimit(): void
    {
        $token = $this->createListToken(['alice@test.fr']);
        $tokens = new TokenRepository($this->database, 10);

        self::assertSame(10, $this->allowedWith($tokens, $token['id'], self::at('10:00:00'), 50), '10 d\'affilée');
        self::assertSame(6, $tokens->take($token['id'], self::at('10:00:00')), 'puis une toutes les 6 s');
        self::assertSame(3, $tokens->take($token['id'], self::at('10:00:03')), 'à mi-chemin : 3 s encore');
        self::assertSame(1, $this->allowedWith($tokens, $token['id'], self::at('10:00:06'), 50));
        self::assertSame(10, $this->allowedWith($tokens, $token['id'], self::at('11:00:00'), 50), 'plafonné à 10');
    }

    public function testZeroDisablesTheLimit(): void
    {
        $token = $this->createListToken(['alice@test.fr']);
        $tokens = new TokenRepository($this->database, 0);

        self::assertSame(500, $this->allowedWith($tokens, $token['id'], self::at('10:00:00'), 500));
        self::assertNull($this->scalar('SELECT rate_updated_at FROM mailpit_tokens'), 'rien d\'écrit en base');
    }

    public function testUnknownTokenIsNotLimited(): void
    {
        self::assertSame(0, $this->tokens->take(999, self::at('10:00:00')));
    }

    /** Nombre de requêtes permises parmi $attempts, toutes à l'heure $at. */
    private function allowed(int $tokenId, DateTimeImmutable $at, int $attempts): int
    {
        return $this->allowedWith($this->tokens, $tokenId, $at, $attempts);
    }

    private function allowedWith(TokenRepository $tokens, int $tokenId, DateTimeImmutable $at, int $attempts): int
    {
        $allowed = 0;
        for ($i = 0; $i < $attempts; $i++) {
            $allowed += $tokens->take($tokenId, $at) === 0 ? 1 : 0;
        }

        return $allowed;
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-12 ' . $time, new DateTimeZone('UTC'));
    }
}
