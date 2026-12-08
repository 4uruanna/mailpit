<?php

declare(strict_types=1);

namespace App\Tests\Integration;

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
        $this->users->reserve($member, 'bob@test.fr');
        $this->users->reserve($member, 'bob2@test.fr');

        $all = $this->users->all();

        // Inscriptions en attente, de la plus ancienne à la plus récente, puis les autres par identifiant.
        self::assertSame(['yann', 'alice', 'bob', 'zoe'], array_column($all, 'username'));
        self::assertSame([0, 0, 2, 0], array_column($all, 'addresses'));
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

    public function testReserveAndReleaseAddresses(): void
    {
        $alice = (int) $this->users->register('alice', 'h', '203.0.113.10');
        $bob = (int) $this->users->register('bob', 'h', '203.0.113.10');

        self::assertSame('reserved', $this->users->reserve($alice, 'b@test.fr'));
        self::assertSame('reserved', $this->users->reserve($alice, 'a@test.fr'));
        self::assertSame('mine', $this->users->reserve($alice, 'a@test.fr'));
        // Une adresse n'est réservée que par un seul compte.
        self::assertSame('taken', $this->users->reserve($bob, 'a@test.fr'));
        self::assertSame(['a@test.fr', 'b@test.fr'], $this->users->addresses($alice));
        self::assertSame([], $this->users->addresses($bob));
        self::assertSame($alice, $this->users->owner('a@test.fr'));
        self::assertNull($this->users->owner('c@test.fr'));

        self::assertFalse($this->users->release($bob, 'a@test.fr'), 'pas réservée par bob');
        self::assertTrue($this->users->release($alice, 'a@test.fr'));
        self::assertFalse($this->users->release($alice, 'a@test.fr'));
        self::assertSame('reserved', $this->users->reserve($bob, 'a@test.fr'), 'libérée : réservable par un autre');
    }

    public function testReservationLimit(): void
    {
        $alice = (int) $this->users->register('alice', 'h', '203.0.113.10');
        for ($i = 0; $i < UserRepository::MAX_ADDRESSES; $i++) {
            self::assertSame('reserved', $this->users->reserve($alice, sprintf('a%d@test.fr', $i)));
        }

        self::assertSame('limit', $this->users->reserve($alice, 'encore@test.fr'));
        self::assertSame('mine', $this->users->reserve($alice, 'a0@test.fr'));
    }

    public function testDeleteReleasesAddresses(): void
    {
        $alice = (int) $this->users->register('alice', 'h', '203.0.113.10');
        $this->users->reserve($alice, 'a@test.fr');

        self::assertTrue($this->users->delete($alice));
        self::assertFalse($this->users->delete($alice));
        self::assertNull($this->users->find($alice));
        self::assertNull($this->users->owner('a@test.fr'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_user_addresses'));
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
