<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Persistence\OrganizationRepository;
use App\Persistence\UserRepository;
use App\Tests\Support\DatabaseTestCase;

final class UserRepositoryTest extends DatabaseTestCase
{
    private UserRepository $users;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new UserRepository($this->database);
    }

    private function admin(string $username = 'admin'): int
    {
        $this->pdo->prepare("INSERT INTO mailpit_users (username, password, role, status) VALUES (?, 'haché', 'admin', 'active')")
            ->execute([$username]);

        return (int) $this->pdo->lastInsertId();
    }

    public function testRegisterCreatesAPendingMember(): void
    {
        $id = $this->users->register('alice', 'haché', '203.0.113.10');

        self::assertNotNull($id);
        $user = $this->users->find($id);
        self::assertNotNull($user);
        self::assertSame('alice', $user['username']);
        self::assertSame('haché', $user['password']);
        self::assertSame('member', $user['role']);
        self::assertSame('pending', $user['status']);
        self::assertFalse($user['must_change_password']);
        self::assertNull($user['approved_at']);
        self::assertSame('203.0.113.10', $user['signup_ip']);
        self::assertSame('UTC', $user['created_at']->getTimezone()->getName());
        self::assertEquals($user, $this->users->findByUsername('alice'));

        // Identifiant déjà pris, quelle que soit la casse (collation insensible à la casse).
        self::assertNull($this->users->register('alice', 'autre', '203.0.113.10'));
        self::assertNull($this->users->register('ALICE', 'autre', '203.0.113.10'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_users'));
    }

    public function testApproveOnlyPendingAccounts(): void
    {
        $id = (int) $this->users->register('alice', 'haché', '203.0.113.10');
        self::assertSame(1, $this->users->countPending());

        self::assertTrue($this->users->approve($id));
        self::assertFalse($this->users->approve($id), 'déjà validé');
        self::assertFalse($this->users->approve(999));

        $user = $this->users->find($id);
        self::assertSame('active', $user['status']);
        self::assertNotNull($user['approved_at']);
        self::assertSame(0, $this->users->countPending());
    }

    public function testHasAdminNeedsAnActiveAdministrator(): void
    {
        self::assertFalse($this->users->hasAdmin());

        $member = (int) $this->users->register('alice', 'haché', '203.0.113.10');
        $this->users->approve($member);
        self::assertFalse($this->users->hasAdmin(), 'un membre actif n\'est pas un administrateur');

        $this->users->setRole($member, UserRepository::ROLE_ADMIN);
        self::assertTrue($this->users->hasAdmin());
    }

    public function testRecentSignupsArePerAddressAndWindow(): void
    {
        $this->users->register('a1', 'h', '203.0.113.10');
        $this->users->register('a2', 'h', '203.0.113.10');
        $this->users->register('b1', 'h', '2001:db8:1:2::/64');
        $this->admin();
        // Inscription ancienne : hors de la fenêtre.
        $this->pdo->exec("UPDATE mailpit_users SET created_at = NOW(6) - INTERVAL 2 HOUR WHERE username = 'a1'");

        self::assertSame(1, $this->users->recentSignups('203.0.113.10', 3600));
        self::assertSame(2, $this->users->recentSignups('203.0.113.10', 3 * 3600));
        self::assertSame(1, $this->users->recentSignups('2001:db8:1:2::/64', 3600));
        self::assertSame(0, $this->users->recentSignups('198.51.100.7', 3600));
    }

    public function testAllListsPendingAccountsFirstWithoutPasswords(): void
    {
        $admin = $this->admin('zoe');
        $member = (int) $this->users->register('bob', 'h', '203.0.113.10');
        $this->users->approve($member);
        $this->users->register('yann', 'h', '203.0.113.10');
        $this->pdo->exec("UPDATE mailpit_users SET created_at = NOW(6) - INTERVAL 1 HOUR WHERE username = 'yann'");
        $this->users->register('alice', 'h', '203.0.113.10');
        $organizations = new OrganizationRepository($this->database);
        $organizations->addMember((int) $organizations->create('Acme', 'acme.test.fr'), $member, 'member');
        $organizations->addMember((int) $organizations->create('Globex', 'globex.test.fr'), $member, 'admin');

        $all = $this->users->all();

        // Inscriptions en attente, de la plus ancienne à la plus récente, puis les autres par identifiant.
        self::assertSame(['yann', 'alice', 'bob', 'zoe'], array_column($all, 'username'));
        self::assertSame([0, 0, 2, 0], array_column($all, 'organizations'));
        self::assertSame($admin, $all[3]['id']);
        foreach ($all as $user) {
            self::assertArrayNotHasKey('password', $user);
        }
    }

    public function testChangePassword(): void
    {
        $id = $this->admin();

        self::assertTrue($this->users->changePassword($id, 'provisoire', provisional: true));
        $user = $this->users->find($id);
        self::assertSame('provisoire', $user['password']);
        self::assertTrue($user['must_change_password']);

        // Mise à niveau du haché à la connexion : le mot de passe reste provisoire.
        $this->users->updatePassword($id, 'provisoire-rehaché');
        self::assertTrue($this->users->find($id)['must_change_password']);

        self::assertTrue($this->users->changePassword($id, 'choisi', provisional: false));
        self::assertFalse($this->users->find($id)['must_change_password']);
    }

    public function testDeleteLeavesItsOrganizations(): void
    {
        $alice = (int) $this->users->register('alice', 'h', '203.0.113.10');
        $organizations = new OrganizationRepository($this->database);
        $acme = (int) $organizations->create('Acme', 'acme.test.fr');
        $organizations->addMember($acme, $alice, 'admin');

        self::assertTrue($this->users->delete($alice));
        self::assertFalse($this->users->delete($alice));
        self::assertNull($this->users->find($alice));
        self::assertSame([], $organizations->members($acme));
        self::assertNotNull($organizations->find($acme), 'l\'organisation reste');
    }

    public function testDeleteRemovesItsTokensEvenWithoutTheForeignKey(): void
    {
        $token = $this->createListToken(['dev-1@test.fr']);
        $other = $this->admin();
        $this->pdo->prepare("INSERT INTO mailpit_tokens (name, token_hash, token_hint, list_id, created_by) VALUES ('Autre', SHA2('autre', 256), 'mpt_autre', ?, ?)")
            ->execute([$token['list_id'], $other]);

        // Base dont la migration se serait arrêtée sans recréer fk_tokens_created_by (ON DELETE CASCADE).
        $this->pdo->exec('ALTER TABLE mailpit_tokens DROP FOREIGN KEY fk_tokens_created_by');
        try {
            self::assertTrue($this->users->delete($token['user_id']));
            self::assertSame(['Autre'], $this->pdo->query('SELECT name FROM mailpit_tokens')->fetchAll(\PDO::FETCH_COLUMN), 'les jetons des autres comptes restent');
        } finally {
            $this->pdo->exec('ALTER TABLE mailpit_tokens ADD CONSTRAINT fk_tokens_created_by FOREIGN KEY (created_by) REFERENCES mailpit_users (id) ON DELETE CASCADE');
        }
    }

    public function testSetRole(): void
    {
        $alice = (int) $this->users->register('alice', 'h', '203.0.113.10');

        self::assertTrue($this->users->setRole($alice, UserRepository::ROLE_ADMIN));
        self::assertSame('admin', $this->users->find($alice)['role']);
        self::assertFalse($this->users->setRole($alice, UserRepository::ROLE_ADMIN), 'déjà administrateur');
        self::assertTrue($this->users->setRole($alice, UserRepository::ROLE_MEMBER));
        self::assertSame('member', $this->users->find($alice)['role']);
    }
}
