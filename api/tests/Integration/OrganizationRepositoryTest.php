<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\UserRepository;
use App\Tests\Support\DatabaseTestCase;

final class OrganizationRepositoryTest extends DatabaseTestCase
{
    private OrganizationRepository $organizations;
    private TeamRepository $teams;
    private UserRepository $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->organizations = new OrganizationRepository($this->database);
        $this->teams = new TeamRepository($this->database);
        $this->users = new UserRepository($this->database);
    }

    private function user(string $username): int
    {
        $this->pdo->prepare("INSERT INTO mailpit_users (username, password, role, status) VALUES (?, 'haché', 'member', 'active')")
            ->execute([$username]);

        return (int) $this->pdo->lastInsertId();
    }

    public function testCreateWithItsFirstDomain(): void
    {
        $acme = $this->organizations->create('Acme', 'acme.mail.test.fr');

        self::assertIsInt($acme);
        $organization = $this->organizations->find($acme);
        self::assertNotNull($organization);
        self::assertSame('Acme', $organization['name']);
        self::assertSame('UTC', $organization['created_at']->getTimezone()->getName());
        self::assertSame(['acme.mail.test.fr'], $this->organizations->domains($acme));
        self::assertSame($acme, $this->organizations->domainOwner('acme.mail.test.fr'));
        self::assertNull($this->organizations->domainOwner('mail.test.fr'), 'le domaine parent n\'est à personne');

        // Nom ou domaine déjà pris : rien n'est créé, pas même l'organisation sans son domaine.
        self::assertSame('name', $this->organizations->create('acme', 'autre.mail.test.fr'), 'quelle que soit la casse');
        self::assertSame('domain', $this->organizations->create('Globex', 'acme.mail.test.fr'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_organizations'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_organization_domains'));
        self::assertNull($this->organizations->find(999));
    }

    public function testAnOrganizationHasSeveralDomainsEachOwnedOnce(): void
    {
        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');

        self::assertSame(['released' => 0], $this->organizations->addDomain($acme, 'fly.autredomaine.com'));
        self::assertSame('mine', $this->organizations->addDomain($acme, 'fly.autredomaine.com'));
        self::assertSame('taken', $this->organizations->addDomain($globex, 'fly.autredomaine.com'));
        self::assertSame(['acme.mail.test.fr', 'fly.autredomaine.com'], $this->organizations->domains($acme));

        $all = $this->organizations->all();
        self::assertSame(['Acme', 'Globex'], array_column($all, 'name'));
        self::assertSame(['acme.mail.test.fr', 'fly.autredomaine.com'], $all[0]['domains']);
        self::assertSame(['globex.mail.test.fr'], $all[1]['domains']);

        self::assertFalse($this->organizations->removeDomain($globex, 'fly.autredomaine.com'), 'pas le sien');
        self::assertTrue($this->organizations->removeDomain($acme, 'fly.autredomaine.com'));
        self::assertNull($this->organizations->domainOwner('fly.autredomaine.com'));
        self::assertSame(['released' => 0], $this->organizations->addDomain($globex, 'fly.autredomaine.com'), 'de nouveau libre');
    }

    public function testDomainLimit(): void
    {
        $acme = (int) $this->organizations->create('Acme', 'd0.test.fr');
        for ($i = 1; $i < OrganizationRepository::MAX_DOMAINS; $i++) {
            self::assertIsArray($this->organizations->addDomain($acme, sprintf('d%d.test.fr', $i)));
        }

        self::assertSame('limit', $this->organizations->addDomain($acme, 'de-trop.test.fr'));
        self::assertSame('mine', $this->organizations->addDomain($acme, 'd0.test.fr'), 'déjà le sien : pas une question de limite');
    }

    public function testAddingADomainReleasesPersonalReservationsOnIt(): void
    {
        $alice = $this->user('alice');
        self::assertSame('reserved', $this->users->reserve($alice, 'alice@fly.test.fr'));
        self::assertSame('reserved', $this->users->reserve($alice, 'alice@mail.test.fr'));
        self::assertSame('reserved', $this->users->reserve($alice, 'alice@sous.fly.test.fr'));
        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');

        self::assertSame(['released' => 1], $this->organizations->addDomain($acme, 'fly.test.fr'));
        self::assertSame(['alice@mail.test.fr', 'alice@sous.fly.test.fr'], $this->users->addresses($alice), 'seulement le domaine exact');
    }

    public function testRemovingADomainEmptiesItsAddressesFromTheLists(): void
    {
        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $this->organizations->addDomain($acme, 'fly.test.fr');
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $list = (int) $this->teams->createList((int) $this->teams->create($acme, 'QA', 'qa-'), 'Inscriptions');
        $other = (int) $this->teams->createList((int) $this->teams->create($globex, 'QA', 'qa-'), 'Inscriptions');
        $this->teams->addListAddress($list, 'qa-1@acme.mail.test.fr');
        $this->teams->addListAddress($list, 'qa-1@fly.test.fr');
        $this->teams->addListAddress($list, 'qa-*@fly.test.fr');
        $this->teams->addListAddress($other, 'qa-1@globex.mail.test.fr');

        self::assertTrue($this->organizations->removeDomain($acme, 'fly.test.fr'));

        self::assertSame(['qa-1@acme.mail.test.fr'], $this->teams->listAddresses($list));
        self::assertSame(['qa-1@globex.mail.test.fr'], $this->teams->listAddresses($other));
    }

    public function testMembersAndRoles(): void
    {
        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $alice = $this->user('alice');
        $bob = $this->user('bob');

        self::assertTrue($this->organizations->addMember($acme, $bob, 'member'));
        self::assertTrue($this->organizations->addMember($acme, $alice, 'admin'));
        self::assertFalse($this->organizations->addMember($acme, $alice, 'member'), 'déjà membre');
        // Un compte peut appartenir à plusieurs organisations, avec un rôle dans chacune.
        self::assertTrue($this->organizations->addMember($globex, $alice, 'member'));

        self::assertSame('admin', $this->organizations->role($acme, $alice));
        self::assertSame('member', $this->organizations->role($globex, $alice));
        self::assertNull($this->organizations->role($globex, $bob));

        $members = $this->organizations->members($acme);
        self::assertSame(['alice', 'bob'], array_column($members, 'username'), 'administrateurs d\'abord');
        self::assertSame(['admin', 'member'], array_column($members, 'role'));

        $mine = $this->organizations->forUser($alice);
        self::assertSame(['Acme', 'Globex'], array_column($mine, 'name'));
        self::assertSame(['admin', 'member'], array_column($mine, 'role'));
        self::assertSame(['acme.mail.test.fr'], $mine[0]['domains']);
        self::assertSame([], $this->organizations->forUser(999));

        self::assertTrue($this->organizations->setRole($acme, $bob, 'admin'));
        self::assertFalse($this->organizations->setRole($acme, $bob, 'admin'), 'rôle inchangé');
        self::assertFalse($this->organizations->setRole($globex, $bob, 'admin'), 'pas membre');
        self::assertSame('admin', $this->organizations->role($acme, $bob));

        $all = $this->organizations->all();
        self::assertSame([2, 1], array_column($all, 'members'));
    }

    public function testRemovingAMemberAlsoLeavesItsTeamsAndLists(): void
    {
        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $alice = $this->user('alice');
        $this->organizations->addMember($acme, $alice, 'member');
        $this->organizations->addMember($globex, $alice, 'member');
        $qa = (int) $this->teams->create($acme, 'QA', 'qa-');
        $other = (int) $this->teams->create($globex, 'QA', 'qa-');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $otherList = (int) $this->teams->createList($other, 'Inscriptions');
        foreach ([[$qa, $list], [$other, $otherList]] as [$team, $teamList]) {
            $this->teams->addMember($team, $alice, 'manager');
            $this->teams->subscribe($teamList, $alice);
        }
        self::assertSame(1, $this->organizations->members($acme)[0]['teams']);

        self::assertTrue($this->organizations->removeMember($acme, $alice));
        self::assertFalse($this->organizations->removeMember($acme, $alice), 'déjà retiré');

        self::assertNull($this->organizations->role($acme, $alice));
        self::assertNull($this->teams->role($qa, $alice));
        self::assertFalse($this->teams->isSubscribed($list, $alice));
        // L'autre organisation n'est pas touchée.
        self::assertSame('member', $this->organizations->role($globex, $alice));
        self::assertSame('manager', $this->teams->role($other, $alice));
        self::assertTrue($this->teams->isSubscribed($otherList, $alice));
    }

    public function testDeleteRemovesEverythingButTheAccountsAndTheMails(): void
    {
        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $alice = $this->user('alice');
        $this->organizations->addMember($acme, $alice, 'admin');
        $qa = (int) $this->teams->create($acme, 'QA', 'qa-');
        $this->teams->addMember($qa, $alice, 'member');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $this->teams->addListAddress($list, 'qa-1@acme.mail.test.fr');
        $this->teams->subscribe($list, $alice);

        self::assertTrue($this->organizations->delete($acme));
        self::assertFalse($this->organizations->delete($acme));

        foreach (['mailpit_organization_domains', 'mailpit_organization_members', 'mailpit_teams', 'mailpit_team_members', 'mailpit_lists', 'mailpit_list_addresses', 'mailpit_list_subscribers'] as $table) {
            self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM $table"), $table);
        }
        self::assertNotNull($this->users->find($alice));
        self::assertIsInt($this->organizations->create('Autre', 'acme.mail.test.fr'), 'le domaine est de nouveau libre');
    }

    public function testDeletingAnAccountRemovesItsMemberships(): void
    {
        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $alice = $this->user('alice');
        $this->organizations->addMember($acme, $alice, 'admin');
        $qa = (int) $this->teams->create($acme, 'QA', 'qa-');
        $this->teams->addMember($qa, $alice, 'manager');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $this->teams->subscribe($list, $alice);

        $this->users->delete($alice);

        self::assertSame([], $this->organizations->members($acme));
        self::assertSame([], $this->teams->members($qa));
        self::assertSame([], $this->teams->subscribers($list));
        self::assertNotNull($this->teams->findList($list), 'la liste reste');
    }
}
