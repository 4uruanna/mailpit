<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\TokenRepository;
use App\Tests\Support\DatabaseTestCase;

final class TeamRepositoryTest extends DatabaseTestCase
{
    private OrganizationRepository $organizations;
    private TeamRepository $teams;
    private TokenRepository $tokens;
    private int $acme;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizations = new OrganizationRepository($this->database);
        $this->teams = new TeamRepository($this->database);
        $this->tokens = new TokenRepository($this->database);
        $this->acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
    }

    private function user(string $username): int
    {
        $this->pdo->prepare("INSERT INTO mailpit_users (username, password, role, status) VALUES (?, 'haché', 'member', 'active')")
            ->execute([$username]);

        return (int) $this->pdo->lastInsertId();
    }

    public function testTeamsReservePrefixesThatNeverOverlap(): void
    {
        $qa = $this->teams->create($this->acme, 'QA', 'qa-');

        self::assertIsInt($qa);
        $team = $this->teams->find($qa);
        self::assertNotNull($team);
        self::assertSame($this->acme, $team['organization_id']);
        self::assertSame('QA', $team['name']);
        self::assertSame('qa-', $team['prefix']);
        self::assertSame('UTC', $team['created_at']->getTimezone()->getName());

        self::assertSame('name', $this->teams->create($this->acme, 'qa', 'autre-'), 'nom déjà pris, quelle que soit la casse');
        self::assertSame('prefix', $this->teams->create($this->acme, 'Mobile', 'qa-'), 'même préfixe');
        self::assertSame('prefix', $this->teams->create($this->acme, 'Mobile', 'qa-mobile-'), 'sous le préfixe d\'une autre équipe');
        self::assertSame('prefix', $this->teams->create($this->acme, 'Mobile', 'q'), 'au-dessus du préfixe d\'une autre équipe');
        self::assertIsInt($this->teams->create($this->acme, 'Dev', 'dev-'));
        self::assertIsInt($this->teams->create($this->acme, 'QA point', 'qa.'), '« qa. » et « qa- » ne se recouvrent pas');

        // Dans une autre organisation, le même nom et le même préfixe sont libres.
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        self::assertIsInt($this->teams->create($globex, 'QA', 'qa-'));

        self::assertSame(['Dev', 'QA', 'QA point'], array_column($this->teams->forOrganization($this->acme), 'name'));
        self::assertSame(3, $this->organizations->all()[0]['teams']);
        self::assertNull($this->teams->find(999));
    }

    public function testMembersAndRoles(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $dev = (int) $this->teams->create($this->acme, 'Dev', 'dev-');
        $alice = $this->user('alice');
        $bob = $this->user('bob');

        self::assertTrue($this->teams->addMember($qa, $bob, 'member'));
        self::assertTrue($this->teams->addMember($qa, $alice, 'manager'));
        self::assertFalse($this->teams->addMember($qa, $alice, 'member'), 'déjà membre');
        self::assertTrue($this->teams->addMember($dev, $alice, 'member'));

        self::assertSame('manager', $this->teams->role($qa, $alice));
        self::assertSame('member', $this->teams->role($dev, $alice));
        self::assertNull($this->teams->role($dev, $bob));

        $members = $this->teams->members($qa);
        self::assertSame(['alice', 'bob'], array_column($members, 'username'), 'managers d\'abord');
        self::assertSame(['manager', 'member'], array_column($members, 'role'));

        $mine = $this->teams->forUser($alice);
        self::assertSame(['Dev', 'QA'], array_column($mine, 'name'));
        self::assertSame(['member', 'manager'], array_column($mine, 'role'));

        self::assertTrue($this->teams->setRole($qa, $bob, 'manager'));
        self::assertFalse($this->teams->setRole($qa, $bob, 'manager'), 'rôle inchangé');
        self::assertFalse($this->teams->setRole($dev, $bob, 'manager'), 'pas membre');

        $teams = $this->teams->forOrganization($this->acme);
        self::assertSame([1, 2], array_column($teams, 'members'), 'Dev, QA');
    }

    public function testListsAddressesAndSubscribers(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $this->teams->addMember($qa, $alice, 'member');
        $this->teams->addMember($qa, $bob, 'member');

        $list = $this->teams->createList($qa, 'Inscriptions');
        self::assertIsInt($list);
        self::assertNull($this->teams->createList($qa, 'inscriptions'), 'nom déjà pris dans l\'équipe');
        $other = (int) $this->teams->createList($qa, 'Factures');
        self::assertSame($qa, $this->teams->findList($list)['team_id'] ?? null);
        self::assertNull($this->teams->findList(999));

        self::assertSame('added', $this->teams->addListAddress($list, 'qa-inscription@acme.mail.test.fr'));
        self::assertSame('added', $this->teams->addListAddress($list, 'qa-inscription-*@acme.mail.test.fr'));
        self::assertSame('exists', $this->teams->addListAddress($list, 'qa-inscription@acme.mail.test.fr'));
        // Une même adresse peut être dans plusieurs listes.
        self::assertSame('added', $this->teams->addListAddress($other, 'qa-inscription@acme.mail.test.fr'));
        self::assertSame(['qa-inscription-*@acme.mail.test.fr', 'qa-inscription@acme.mail.test.fr'], $this->teams->listAddresses($list));

        self::assertTrue($this->teams->subscribe($list, $alice));
        self::assertFalse($this->teams->subscribe($list, $alice), 'déjà abonnée');
        self::assertTrue($this->teams->subscribe($list, $bob));
        self::assertTrue($this->teams->isSubscribed($list, $alice));
        self::assertFalse($this->teams->isSubscribed($other, $alice));
        self::assertSame(['alice', 'bob'], array_column($this->teams->subscribers($list), 'username'));

        $lists = $this->teams->lists($qa, $alice);
        self::assertSame(['Factures', 'Inscriptions'], array_column($lists, 'name'));
        self::assertSame([1, 2], array_column($lists, 'addresses'));
        self::assertSame([0, 2], array_column($lists, 'subscribers'));
        self::assertSame([false, true], array_column($lists, 'subscribed'));
        self::assertSame(2, $this->teams->forOrganization($this->acme)[0]['lists']);

        self::assertTrue($this->teams->unsubscribe($list, $bob));
        self::assertFalse($this->teams->unsubscribe($list, $bob));
        self::assertTrue($this->teams->removeListAddress($list, 'qa-inscription@acme.mail.test.fr'));
        self::assertFalse($this->teams->removeListAddress($list, 'qa-inscription@acme.mail.test.fr'));
        self::assertSame(['qa-inscription-*@acme.mail.test.fr'], $this->teams->listAddresses($list));
    }

    public function testListAddressLimit(): void
    {
        $list = (int) $this->teams->createList((int) $this->teams->create($this->acme, 'QA', 'qa-'), 'Inscriptions');
        for ($i = 0; $i < TeamRepository::MAX_LIST_ADDRESSES; $i++) {
            self::assertSame('added', $this->teams->addListAddress($list, sprintf('qa-%d@acme.mail.test.fr', $i)));
        }

        self::assertSame('limit', $this->teams->addListAddress($list, 'qa-de-trop@acme.mail.test.fr'));
        self::assertSame('exists', $this->teams->addListAddress($list, 'qa-0@acme.mail.test.fr'));
    }

    public function testRemovingAMemberUnsubscribesItFromTheTeamLists(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $dev = (int) $this->teams->create($this->acme, 'Dev', 'dev-');
        $alice = $this->user('alice');
        $qaList = (int) $this->teams->createList($qa, 'Inscriptions');
        $devList = (int) $this->teams->createList($dev, 'Inscriptions');
        foreach ([[$qa, $qaList], [$dev, $devList]] as [$team, $list]) {
            $this->teams->addMember($team, $alice, 'member');
            $this->teams->subscribe($list, $alice);
        }

        self::assertTrue($this->teams->removeMember($qa, $alice));
        self::assertFalse($this->teams->removeMember($qa, $alice), 'déjà retirée');

        self::assertFalse($this->teams->isSubscribed($qaList, $alice));
        self::assertTrue($this->teams->isSubscribed($devList, $alice), 'l\'autre équipe n\'est pas touchée');
    }

    public function testListTokensSeeTheAddressesOfTheirList(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $alice = $this->user('alice');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $this->teams->addListAddress($list, 'qa-inscription-*@acme.mail.test.fr');

        $listToken = $this->tokens->create('Tests de bout en bout', $list, $alice);
        $instanceToken = $this->tokens->create('Instance');
        $this->tokens->addAddress($instanceToken['id'], 'alice@test.fr');

        $found = $this->tokens->find($listToken['id']);
        self::assertSame($list, $found['list_id'] ?? null);
        self::assertSame($alice, $found['created_by'] ?? null);
        self::assertNull($this->tokens->find($instanceToken['id'])['list_id'] ?? null);
        self::assertSame($listToken['id'], $this->tokens->authenticate($listToken['token'])['id'] ?? null);

        // Le périmètre d'un jeton de liste suit la liste, à chaque appel.
        self::assertSame(['qa-inscription-*@acme.mail.test.fr'], $this->tokens->scope($listToken['id']));
        $this->teams->addListAddress($list, 'qa-accueil@acme.mail.test.fr');
        self::assertSame(['qa-accueil@acme.mail.test.fr', 'qa-inscription-*@acme.mail.test.fr'], $this->tokens->scope($listToken['id']));
        self::assertSame(['alice@test.fr'], $this->tokens->scope($instanceToken['id']));

        // La page Tokens ne liste que les jetons d'instance ; ceux d'une liste sont sur sa page.
        self::assertSame(['Instance'], array_column($this->tokens->all(), 'name'));
        $tokens = $this->tokens->forList($list);
        self::assertSame(['Tests de bout en bout'], array_column($tokens, 'name'));
        self::assertSame('alice', $tokens[0]['creator']);

        // Le compte du créateur supprimé, le jeton reste ; la liste supprimée, il disparaît.
        $this->pdo->prepare('DELETE FROM mailpit_users WHERE id = ?')->execute([$alice]);
        $tokens = $this->tokens->forList($list);
        self::assertNull($tokens[0]['creator']);
        self::assertNull($tokens[0]['created_by']);
        self::assertNotNull($this->tokens->authenticate($listToken['token']));

        self::assertTrue($this->teams->deleteList($list));
        self::assertNull($this->tokens->authenticate($listToken['token']));
        self::assertNotNull($this->tokens->authenticate($instanceToken['token']));
    }

    public function testDeletingATeamRemovesItsListsAndFreesItsPrefix(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $alice = $this->user('alice');
        $this->teams->addMember($qa, $alice, 'manager');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $this->teams->addListAddress($list, 'qa-1@acme.mail.test.fr');
        $this->teams->subscribe($list, $alice);
        $token = $this->tokens->create('Jeton', $list, $alice);

        self::assertTrue($this->teams->delete($qa));
        self::assertFalse($this->teams->delete($qa));

        foreach (['mailpit_team_members', 'mailpit_lists', 'mailpit_list_addresses', 'mailpit_list_subscribers', 'mailpit_tokens'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM $table"), $table);
        }
        self::assertNull($this->tokens->authenticate($token['token']));
        self::assertIsInt($this->teams->create($this->acme, 'QA', 'qa-'));
    }
}
