<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\ScopeResolver;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\UserRepository;
use App\Tests\Support\DatabaseTestCase;

/**
 * Ce que chaque rôle voit : super administrateur, administrateur d'organisation, manager d'équipe,
 * membre abonné à des listes.
 */
final class ScopeResolverTest extends DatabaseTestCase
{
    private ScopeResolver $scopes;
    private OrganizationRepository $organizations;
    private TeamRepository $teams;
    private UserRepository $users;
    private int $acme;
    private int $qa;
    private int $list;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scopes = new ScopeResolver($this->database);
        $this->organizations = new OrganizationRepository($this->database);
        $this->teams = new TeamRepository($this->database);
        $this->users = new UserRepository($this->database);

        $this->acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $this->organizations->addDomain($this->acme, 'fly.autredomaine.com');
        $this->qa = (int) $this->teams->create($this->acme, 'QA', 'qa-');
        $this->list = (int) $this->teams->createList($this->qa, 'Inscriptions');
        $this->teams->addListAddress($this->list, 'qa-inscription@acme.mail.test.fr');
        $this->teams->addListAddress($this->list, 'qa-inscription-*@fly.autredomaine.com');
    }

    /** @return array{id: int, role: string} */
    private function user(string $username, string $role = 'member'): array
    {
        $this->pdo->prepare("INSERT INTO mailpit_users (username, password, role, status) VALUES (?, 'haché', ?, 'active')")
            ->execute([$username, $role]);

        return ['id' => (int) $this->pdo->lastInsertId(), 'role' => $role];
    }

    public function testSuperAdministratorSeesEverything(): void
    {
        self::assertTrue($this->scopes->forUser($this->user('root', 'admin'))->isAll());
    }

    public function testAccountWithoutAnythingSeesNothing(): void
    {
        $alice = $this->user('alice');
        self::assertTrue($this->scopes->forUser($alice)->isEmpty());

        // Membre de l'organisation, et même de l'équipe : toujours rien sans abonnement.
        $this->organizations->addMember($this->acme, $alice['id'], 'member');
        $this->teams->addMember($this->qa, $alice['id'], 'member');
        self::assertTrue($this->scopes->forUser($alice)->isEmpty());
    }

    public function testOrganizationAdministratorSeesEveryDomainOfItsOrganization(): void
    {
        $alice = $this->user('alice');
        $this->organizations->addMember($this->acme, $alice['id'], 'admin');
        // Simple membre d'une autre organisation : ses domaines ne s'ajoutent pas.
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $this->organizations->addMember($globex, $alice['id'], 'member');

        $scope = $this->scopes->forUser($alice);

        self::assertSame([], $scope->addresses);
        self::assertEqualsCanonicalizing(['*@acme.mail.test.fr', '*@fly.autredomaine.com'], $scope->patterns);
        self::assertTrue($scope->allows('nimporte@acme.mail.test.fr'));
        self::assertFalse($scope->allows('nimporte@globex.mail.test.fr'));
        self::assertFalse($scope->allows('nimporte@mail.test.fr'));
    }

    public function testTeamManagerSeesThePrefixOfItsTeamOnEveryDomain(): void
    {
        $alice = $this->user('alice');
        $this->organizations->addMember($this->acme, $alice['id'], 'member');
        $this->teams->addMember($this->qa, $alice['id'], 'manager');
        $dev = (int) $this->teams->create($this->acme, 'Dev', 'dev-');
        $this->teams->addMember($dev, $alice['id'], 'member');

        $scope = $this->scopes->forUser($alice);

        self::assertSame([], $scope->addresses);
        self::assertEqualsCanonicalizing(['qa-*@acme.mail.test.fr', 'qa-*@fly.autredomaine.com'], $scope->patterns);
        self::assertTrue($scope->allows('qa-autre-liste@fly.autredomaine.com'));
        self::assertFalse($scope->allows('dev-1@acme.mail.test.fr'), 'simple membre de l\'équipe Dev');
    }

    public function testTeamMemberSeesTheListsItSubscribedTo(): void
    {
        $alice = $this->user('alice');
        $this->organizations->addMember($this->acme, $alice['id'], 'member');
        $this->teams->addMember($this->qa, $alice['id'], 'member');
        $other = (int) $this->teams->createList($this->qa, 'Factures');
        $this->teams->addListAddress($other, 'qa-facture@acme.mail.test.fr');
        $this->teams->subscribe($this->list, $alice['id']);

        $scope = $this->scopes->forUser($alice);

        self::assertSame(['qa-inscription@acme.mail.test.fr'], $scope->addresses);
        self::assertSame(['qa-inscription-*@fly.autredomaine.com'], $scope->patterns);
        self::assertFalse($scope->allows('qa-facture@acme.mail.test.fr'), 'liste sans abonnement');

        // Une adresse ajoutée à la liste vaut aussitôt pour ses abonnés.
        $this->teams->addListAddress($this->list, 'qa-accueil@acme.mail.test.fr');
        self::assertTrue($this->scopes->forUser($alice)->allows('qa-accueil@acme.mail.test.fr'));
    }

    public function testASubscriptionOnlyCountsWhileInTheTeam(): void
    {
        $alice = $this->user('alice');
        $this->organizations->addMember($this->acme, $alice['id'], 'member');
        $this->teams->addMember($this->qa, $alice['id'], 'member');
        $this->teams->subscribe($this->list, $alice['id']);
        self::assertFalse($this->scopes->forUser($alice)->isEmpty());

        // Retirée de l'équipe en gardant, par erreur, la ligne d'abonnement : elle ne voit plus rien.
        $this->pdo->prepare('DELETE FROM mailpit_team_members WHERE user_id = ?')->execute([$alice['id']]);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_list_subscribers'));

        self::assertTrue($this->scopes->forUser($alice)->isEmpty());
    }

    public function testRolesInSeveralOrganizationsAddUp(): void
    {
        // Membre abonnée chez Acme, administratrice de Globex : les deux périmètres s'ajoutent.
        $alice = $this->user('alice');
        $this->organizations->addMember($this->acme, $alice['id'], 'member');
        $this->teams->addMember($this->qa, $alice['id'], 'member');
        $this->teams->subscribe($this->list, $alice['id']);
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $this->organizations->addMember($globex, $alice['id'], 'admin');

        $scope = $this->scopes->forUser($alice);

        self::assertSame(['qa-inscription@acme.mail.test.fr'], $scope->addresses);
        self::assertEqualsCanonicalizing(['qa-inscription-*@fly.autredomaine.com', '*@globex.mail.test.fr'], $scope->patterns);
        self::assertTrue($scope->allows('qui-que-ce-soit@globex.mail.test.fr'));
        self::assertFalse($scope->allows('qa-facture@acme.mail.test.fr'));
    }
}
