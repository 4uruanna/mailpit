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

    public function testTeamIsRenamedWithoutTouchingItsPrefixMembersOrLists(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $dev = (int) $this->teams->create($this->acme, 'Dév', 'dev-');
        $alice = $this->user('alice');
        $this->teams->addMember($qa, $alice, TeamRepository::ROLE_MANAGER);
        $list = (int) $this->teams->createList($qa, 'Inscriptions');

        self::assertSame('renamed', $this->teams->rename($qa, 'Qualité'));
        $team = $this->teams->find($qa);
        self::assertNotNull($team);
        self::assertSame('Qualité', $team['name']);
        self::assertSame('qa-', $team['prefix'], 'le préfixe ne change pas');
        self::assertSame(TeamRepository::ROLE_MANAGER, $this->teams->role($qa, $alice));
        self::assertSame($qa, $this->teams->findList($list)['team_id'] ?? null);

        self::assertSame('unchanged', $this->teams->rename($qa, 'Qualité'));
        self::assertSame('renamed', $this->teams->rename($qa, 'qualité'), 'sa propre casse peut changer');
        self::assertSame('name', $this->teams->rename($qa, 'DÉV'), 'nom d\'une autre équipe, quelle que soit la casse');
        self::assertSame('name', $this->teams->rename($qa, 'dev'), 'ni les accents : clé unique de la base');
        self::assertSame('qualité', $this->teams->find($qa)['name'] ?? null);
        self::assertSame('Dév', $this->teams->find($dev)['name'] ?? null);

        // Le nom d'une équipe d'une autre organisation est libre.
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $this->teams->create($globex, 'Support', 'support-');
        self::assertSame('renamed', $this->teams->rename($qa, 'Support'));

        $this->teams->delete($qa);
        self::assertSame('unknown', $this->teams->rename($qa, 'Autre'));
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
        $this->teams->addMember($qa, $alice, 'member');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $other = (int) $this->teams->createList($qa, 'Factures');
        $this->teams->addListAddress($list, 'qa-inscription-*@acme.mail.test.fr');
        $this->teams->addListAddress($other, 'qa-facture@acme.mail.test.fr');

        $listToken = $this->tokens->create('Tests de bout en bout', $list, $alice);
        $otherToken = $this->tokens->create('Factures', $other, $alice);

        $found = $this->tokens->find($listToken['id']);
        self::assertSame($list, $found['list_id'] ?? null);
        self::assertSame($alice, $found['created_by'] ?? null);
        self::assertSame($listToken['id'], $this->tokens->authenticate($listToken['token'])['id'] ?? null);

        // Le périmètre d'un jeton de liste suit la liste, à chaque appel.
        self::assertSame(['qa-inscription-*@acme.mail.test.fr'], $this->tokens->scope($listToken['id']));
        $this->teams->addListAddress($list, 'qa-accueil@acme.mail.test.fr');
        self::assertSame(['qa-accueil@acme.mail.test.fr', 'qa-inscription-*@acme.mail.test.fr'], $this->tokens->scope($listToken['id']));
        self::assertSame(['qa-facture@acme.mail.test.fr'], $this->tokens->scope($otherToken['id']));

        // Les jetons d'une liste sont sur sa page, avec leur créateur.
        $tokens = $this->tokens->forList($list);
        self::assertSame(['Tests de bout en bout'], array_column($tokens, 'name'));
        self::assertSame('alice', $tokens[0]['creator']);

        // La liste supprimée, son jeton disparaît ; celui de l'autre liste reste.
        self::assertTrue($this->teams->deleteList($list));
        self::assertNull($this->tokens->authenticate($listToken['token']));
        self::assertNotNull($this->tokens->authenticate($otherToken['token']));

        // Un jeton suit son créateur : son compte supprimé, il disparaît.
        $this->pdo->prepare('DELETE FROM mailpit_users WHERE id = ?')->execute([$alice]);
        self::assertNull($this->tokens->authenticate($otherToken['token']));
        self::assertSame([], $this->tokens->forList($other));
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

    public function testTeamsVisibleInTheSidebar(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $dev = (int) $this->teams->create($this->acme, 'Dev', 'dev-');
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $ops = (int) $this->teams->create($globex, 'Ops', 'ops-');
        $alice = $this->user('alice');
        $bob = $this->user('bob');
        $zoe = $this->user('zoe');
        $this->organizations->addMember($this->acme, $alice, 'admin');
        $this->organizations->addMember($this->acme, $bob, 'member');
        $this->organizations->addMember($globex, $bob, 'member');
        $this->teams->addMember($qa, $bob, 'manager');
        $this->teams->addMember($ops, $bob, 'member');
        $this->teams->addMember($qa, $alice, 'member');

        $visible = fn (int $user, bool $super = false): array => array_map(
            static fn (array $team): array => [$team['name'], $team['role']],
            $this->teams->visibleInOrganizations($user, $super),
        );

        // Administratrice d'Acme : toutes ses équipes, avec son rôle dans chacune (null : pas membre).
        self::assertSame([['Dev', null], ['QA', 'member']], $visible($alice));
        // Membre : ses seules équipes, dans chacune de ses organisations.
        self::assertSame([['Ops', 'member'], ['QA', 'manager']], $visible($bob));
        self::assertSame($ops, $this->teams->visibleInOrganizations($bob, false)[0]['id']);
        self::assertSame($globex, $this->teams->visibleInOrganizations($bob, false)[0]['organization_id']);
        // Hors de toute organisation : rien, même super administrateur (la barre latérale ne montre que ses organisations).
        self::assertSame([], $visible($zoe));
        self::assertSame([], $visible($zoe, true));
        // Super administrateur membre d'une organisation : toutes ses équipes.
        $this->organizations->addMember($globex, $zoe, 'member');
        self::assertSame([['Ops', null]], $visible($zoe, true));
        self::assertSame([], $visible($zoe));

        // Une équipe que l'on quitte disparaît ; une organisation aussi.
        $this->teams->removeMember($ops, $bob);
        self::assertSame([['QA', 'manager']], $visible($bob));
        $this->organizations->removeMember($this->acme, $bob);
        self::assertSame([], $visible($bob));
        self::assertSame($dev, $this->teams->visibleInOrganizations($alice, false)[0]['id']);
    }

    public function testSubscriptionsOfAnAccount(): void
    {
        $qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $ops = (int) $this->teams->create($globex, 'Ops', 'ops-');
        $bob = $this->user('bob');
        $this->organizations->addMember($this->acme, $bob, 'member');
        $this->organizations->addMember($globex, $bob, 'member');
        $this->teams->addMember($qa, $bob, 'member');
        $this->teams->addMember($ops, $bob, 'member');
        $factures = (int) $this->teams->createList($qa, 'Factures');
        $inscriptions = (int) $this->teams->createList($qa, 'Inscriptions');
        $alertes = (int) $this->teams->createList($ops, 'Alertes');
        $this->teams->createList($qa, 'Pas abonné');
        $this->teams->addListAddress($inscriptions, 'qa-inscription@acme.mail.test.fr');
        $this->teams->addListAddress($inscriptions, 'qa-inscription-*@acme.mail.test.fr');
        foreach ([$inscriptions, $alertes, $factures] as $list) {
            $this->teams->subscribe($list, $bob);
        }

        // Par organisation, équipe, puis liste.
        self::assertSame([
            ['id' => $factures, 'name' => 'Factures', 'addresses' => 0, 'team_id' => $qa, 'team' => 'QA', 'organization_id' => $this->acme, 'organization' => 'Acme'],
            ['id' => $inscriptions, 'name' => 'Inscriptions', 'addresses' => 2, 'team_id' => $qa, 'team' => 'QA', 'organization_id' => $this->acme, 'organization' => 'Acme'],
            ['id' => $alertes, 'name' => 'Alertes', 'addresses' => 0, 'team_id' => $ops, 'team' => 'Ops', 'organization_id' => $globex, 'organization' => 'Globex'],
        ], $this->teams->subscriptions($bob));

        $this->teams->unsubscribe($factures, $bob);
        $this->teams->removeMember($ops, $bob);
        self::assertSame(['Inscriptions'], array_column($this->teams->subscriptions($bob), 'name'));
        self::assertSame([], $this->teams->subscriptions($this->user('zoe')));
    }
}
