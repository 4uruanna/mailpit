<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\LoginThrottle;
use App\Persistence\LoginAttemptRepository;
use App\Persistence\UserRepository;
use App\Tests\Support\DatabaseTestCase;
use App\Tests\Support\TempDir;

final class LoginThrottleTest extends DatabaseTestCase
{
    private const string PASSWORD = 'mot-de-passe-solide';

    private LoginThrottle $throttle;
    private int $adminId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->throttle = new LoginThrottle(new UserRepository($this->database), new LoginAttemptRepository($this->database));

        // Coût bcrypt minimal : tests rapides (le haché est mis à niveau à la première connexion).
        $this->pdo->prepare("INSERT INTO mailpit_users (username, password, role, status) VALUES (?, ?, 'admin', 'active')")
            ->execute(['admin', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->adminId = (int) $this->pdo->lastInsertId();
    }

    private function attempts(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM mailpit_login_attempts');
    }

    private function blocks(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM mailpit_login_blocks');
    }

    /** $count échecs pour cet identifiant depuis cette adresse. */
    private function failures(string $username, string $ip, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            self::assertSame('invalid', $this->throttle->attempt($username, 'faux', $ip)['status']);
        }
    }

    public function testSuccessfulLogin(): void
    {
        $result = $this->throttle->attempt(' Admin ', self::PASSWORD, '203.0.113.10');

        self::assertSame('ok', $result['status']);
        $user = $result['user'];
        // Haché renvoyé à jour (mis à niveau : coût minimal des tests), celui de la base.
        self::assertSame((string) $this->scalar('SELECT password FROM mailpit_users'), $user['password']);
        unset($user['password']);
        self::assertSame(['id' => $this->adminId, 'username' => 'admin', 'role' => 'admin', 'status' => 'active', 'must_change_password' => false], $user);
        self::assertSame(0, $this->attempts(), 'compteur remis à zéro');
    }

    public function testPendingMemberWithTheRightPasswordIsReturnedAsPending(): void
    {
        // Le bon mot de passe d'une inscription pas encore validée : « ok », l'appelant refuse la connexion.
        $this->pdo->prepare('INSERT INTO mailpit_users (username, password) VALUES (?, ?)')
            ->execute(['membre', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])]);

        $result = $this->throttle->attempt('membre', self::PASSWORD, '203.0.113.10');

        self::assertSame('ok', $result['status']);
        self::assertSame('member', $result['user']['role']);
        self::assertSame('pending', $result['user']['status']);
        // Un mauvais mot de passe reste un échec ordinaire, qui ne dit rien de l'état du compte.
        self::assertSame(['status' => 'invalid', 'remaining' => 4, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('membre', 'faux', '203.0.113.10'));
    }

    public function testOnlyMembersMeansNoAdmin(): void
    {
        // Des membres, mais aucun administrateur actif : personne ne peut valider les inscriptions.
        $this->pdo->exec("UPDATE mailpit_users SET role = 'member'");
        self::assertTrue($this->throttle->attempt('admin', 'faux', '203.0.113.10')['no_admin']);

        $this->pdo->exec("UPDATE mailpit_users SET role = 'admin', status = 'pending'");
        self::assertTrue($this->throttle->attempt('admin', 'faux', '203.0.113.10')['no_admin']);

        $this->pdo->exec("UPDATE mailpit_users SET status = 'active'");
        self::assertFalse($this->throttle->attempt('admin', 'faux', '203.0.113.11')['no_admin']);
    }

    public function testFiveFailuresBlockThisUsernameFromThisAddressFor72Hours(): void
    {
        for ($remaining = LoginThrottle::MAX_ATTEMPTS - 1; $remaining >= 0; $remaining--) {
            self::assertSame(
                ['status' => 'invalid', 'remaining' => $remaining, 'limit' => 'username', 'no_admin' => false],
                $this->throttle->attempt('admin', 'faux', '203.0.113.10'),
            );
        }
        self::assertSame(5, LoginThrottle::MAX_ATTEMPTS);
        self::assertSame(72 * 3600, LoginThrottle::BLOCK);

        // Même le bon mot de passe est refusé pendant le blocage.
        $blocked = $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10');
        self::assertSame('blocked', $blocked['status']);
        self::assertSame('username', $blocked['limit']);
        self::assertGreaterThan(LoginThrottle::BLOCK - 60, $blocked['retry_after']);
        self::assertLessThanOrEqual(LoginThrottle::BLOCK, $blocked['retry_after']);

        // Une tentative bloquée n'est pas comptée : elle ne prolonge pas le blocage, et ne rapproche
        // pas l'adresse de son bannissement.
        self::assertSame(LoginThrottle::MAX_ATTEMPTS, $this->attempts());
        self::assertSame(
            ['203.0.113.10', 'admin'],
            $this->pdo->query('SELECT ip_key, username FROM mailpit_login_blocks')->fetch(\PDO::FETCH_NUM),
        );
        $until = (string) $this->scalar('SELECT blocked_until FROM mailpit_login_blocks');
        $this->throttle->attempt('admin', 'faux', '203.0.113.10');
        self::assertSame($until, (string) $this->scalar('SELECT blocked_until FROM mailpit_login_blocks'));
    }

    public function testOtherAddressIsNotBlockedForTheSameUsername(): void
    {
        for ($i = 0; $i < LoginThrottle::MAX_ATTEMPTS; $i++) {
            $this->throttle->attempt('admin', 'faux', '203.0.113.10');
        }
        self::assertSame('blocked', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status']);

        // Les échecs d'une autre adresse ne bloquent pas l'administrateur.
        self::assertSame(['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS - 1, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('Admin', 'faux', '198.51.100.1'));
        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '198.51.100.1')['status']);

        // Une IPv4 compte à l'adresse exacte : sa voisine n'est pas bloquée non plus.
        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.11')['status']);

        // La connexion réussie ailleurs ne débloque pas l'adresse qui a échoué.
        self::assertSame('blocked', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status']);
    }

    public function testThirtyFailuresBanTheAddressForEveryUsername(): void
    {
        self::assertSame(30, LoginThrottle::MAX_ATTEMPTS_PER_IP);
        for ($i = 1; $i <= LoginThrottle::MAX_ATTEMPTS_PER_IP; $i++) {
            $result = $this->throttle->attempt('inconnu' . $i, 'faux', '203.0.113.10');
            // Un seul échec par identifiant : c'est le plafond de l'adresse qui se rapproche.
            $expected = LoginThrottle::MAX_ATTEMPTS_PER_IP - $i < LoginThrottle::MAX_ATTEMPTS - 1
                ? ['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS_PER_IP - $i, 'limit' => 'ip', 'no_admin' => false]
                : ['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS - 1, 'limit' => 'username', 'no_admin' => false];
            self::assertSame($expected, $result, 'tentative ' . $i);
        }

        // L'adresse est bannie pour tous les identifiants, même avec le bon mot de passe, sans date de fin.
        self::assertSame(['status' => 'blocked', 'retry_after' => null, 'limit' => 'ip'], $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10'));
        self::assertSame(LoginThrottle::MAX_ATTEMPTS_PER_IP, $this->attempts());
        self::assertSame(
            ['203.0.113.10', '', null],
            $this->pdo->query('SELECT ip_key, username, blocked_until FROM mailpit_login_blocks')->fetch(\PDO::FETCH_NUM),
        );

        // Le bannissement ne s'éteint pas : il reste quand tous les échecs sont sortis de la fenêtre.
        $this->pdo->exec('UPDATE mailpit_login_attempts SET attempted_at = NOW(6) - INTERVAL 30 DAY');
        $this->pdo->exec('UPDATE mailpit_login_blocks SET blocked_at = NOW(6) - INTERVAL 30 DAY');
        self::assertSame(['status' => 'blocked', 'retry_after' => null, 'limit' => 'ip'], $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10'));
        self::assertSame(0, $this->attempts());

        // Les autres adresses ne sont pas touchées.
        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '198.51.100.1')['status']);

        // Seule la suppression de sa ligne lève le bannissement.
        $this->pdo->exec("DELETE FROM mailpit_login_blocks WHERE ip_key = '203.0.113.10'");
        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status']);
    }

    public function testBanTakesPrecedenceOverTheBlockOfAUsername(): void
    {
        // admin est bloqué depuis cette adresse, puis d'autres identifiants la font bannir.
        $this->failures('admin', '203.0.113.10', LoginThrottle::MAX_ATTEMPTS);
        self::assertSame('username', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['limit']);
        for ($i = 0; $i < LoginThrottle::MAX_ATTEMPTS_PER_IP - LoginThrottle::MAX_ATTEMPTS; $i++) {
            $this->failures('inconnu' . $i, '203.0.113.10', 1);
        }
        self::assertSame(2, $this->blocks());

        self::assertSame(['status' => 'blocked', 'retry_after' => null, 'limit' => 'ip'], $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10'));
        self::assertSame(['status' => 'blocked', 'retry_after' => null, 'limit' => 'ip'], $this->throttle->attempt('autre', 'faux', '203.0.113.10'));
        self::assertSame(LoginThrottle::MAX_ATTEMPTS_PER_IP, $this->attempts());
    }

    public function testSuccessDoesNotResetTheCounterOfTheAddress(): void
    {
        // 4 échecs puis une connexion réussie, 7 fois : admin n'est jamais bloqué, mais l'adresse
        // accumule 28 échecs.
        for ($round = 0; $round < 7; $round++) {
            $this->failures('admin', '203.0.113.10', LoginThrottle::MAX_ATTEMPTS - 1);
            self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status'], 'tour ' . $round);
        }
        self::assertSame(28, $this->attempts());
        self::assertSame(0, $this->blocks());

        self::assertSame(['status' => 'invalid', 'remaining' => 1, 'limit' => 'ip', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '203.0.113.10'));
        self::assertSame(['status' => 'invalid', 'remaining' => 0, 'limit' => 'ip', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '203.0.113.10'));
        self::assertSame(['status' => 'blocked', 'retry_after' => null, 'limit' => 'ip'], $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10'));
    }

    public function testIpv6IsCountedPerSlash64(): void
    {
        // Des adresses différentes du même /64 : un seul compteur.
        $this->throttle->attempt('admin', 'faux', '2001:db8:1:2::1');
        $this->throttle->attempt('admin', 'faux', '2001:DB8:1:2::abcd');
        $this->throttle->attempt('admin', 'faux', '2001:db8:1:2:0:1::');
        $this->throttle->attempt('admin', 'faux', '2001:db8:1:2:aaaa::7');
        self::assertSame(['status' => 'invalid', 'remaining' => 0, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '2001:db8:1:2:ffff:ffff:ffff:ffff'));

        self::assertSame('blocked', $this->throttle->attempt('admin', self::PASSWORD, '2001:db8:1:2:1234::9')['status']);
        // Le /64 voisin n'est pas bloqué.
        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '2001:db8:1:3::1')['status']);

        // L'adresse exacte est gardée, la clé comptée (et bloquée) est le préfixe.
        self::assertSame(['2001:db8:1:2::/64'], $this->pdo->query('SELECT DISTINCT ip_key FROM mailpit_login_attempts')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame('2001:db8:1:2::1', $this->scalar('SELECT ip FROM mailpit_login_attempts ORDER BY id LIMIT 1'));
        self::assertSame('2001:db8:1:2::/64', $this->scalar('SELECT ip_key FROM mailpit_login_blocks'));
    }

    public function testSuccessResetsOnlyThisUsernameFromThisAddress(): void
    {
        $this->failures('admin', '203.0.113.10', LoginThrottle::MAX_ATTEMPTS - 1);
        $this->throttle->attempt('admin', 'faux', '198.51.100.1');
        $this->throttle->attempt('autre', 'faux', '203.0.113.10');

        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status']);

        // Compteur de admin depuis 203.0.113.10 remis à zéro ; les autres compteurs ne bougent pas.
        self::assertSame(['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS - 1, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '203.0.113.10'));
        self::assertSame(['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS - 2, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '198.51.100.1'));
        self::assertSame(['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS - 2, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('autre', 'faux', '203.0.113.10'));

        // Les échecs remis à zéro restent en base : ils comptent toujours pour l'adresse (la connexion
        // réussie, elle, n'a laissé aucune ligne).
        self::assertSame(LoginThrottle::MAX_ATTEMPTS - 1, (int) $this->scalar("SELECT COUNT(*) FROM mailpit_login_attempts WHERE ip_key = '203.0.113.10' AND cleared = 1"));
        self::assertSame(LoginThrottle::MAX_ATTEMPTS + 2, (int) $this->scalar("SELECT COUNT(*) FROM mailpit_login_attempts WHERE ip_key = '203.0.113.10'"));
    }

    public function testBlockLastsLongerThanTheWindowThenEnds(): void
    {
        $this->failures('admin', '203.0.113.10', LoginThrottle::MAX_ATTEMPTS);

        // 25 heures après : les échecs ne comptent plus, mais le blocage de 72 heures court toujours.
        $this->pdo->exec('UPDATE mailpit_login_attempts SET attempted_at = NOW(6) - INTERVAL 25 HOUR');
        $this->pdo->exec('UPDATE mailpit_login_blocks SET blocked_at = blocked_at - INTERVAL 25 HOUR, blocked_until = blocked_until - INTERVAL 25 HOUR');
        $blocked = $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10');
        self::assertSame('blocked', $blocked['status']);
        self::assertGreaterThan(47 * 3600 - 60, $blocked['retry_after']);
        self::assertLessThanOrEqual(47 * 3600, $blocked['retry_after']);

        // 72 heures après le cinquième échec : le blocage est levé, et effacé.
        $this->pdo->exec('UPDATE mailpit_login_blocks SET blocked_until = blocked_until - INTERVAL 47 HOUR');
        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status']);
        self::assertSame(0, $this->blocks());
    }

    public function testFailuresOlderThan24HoursAreNotCounted(): void
    {
        self::assertSame(24 * 3600, LoginThrottle::WINDOW);
        $this->failures('admin', '203.0.113.10', LoginThrottle::MAX_ATTEMPTS - 1);
        $this->pdo->exec('UPDATE mailpit_login_attempts SET attempted_at = NOW(6) - INTERVAL 23 HOUR');
        self::assertSame(['status' => 'invalid', 'remaining' => 0, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '203.0.113.10'));

        // Depuis une autre adresse, les 4 mêmes échecs ont plus de 24 heures : le compteur repart de zéro.
        $this->failures('admin', '198.51.100.1', LoginThrottle::MAX_ATTEMPTS - 1);
        $this->pdo->exec("UPDATE mailpit_login_attempts SET attempted_at = NOW(6) - INTERVAL 25 HOUR WHERE ip_key = '198.51.100.1'");
        self::assertSame(['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS - 1, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '198.51.100.1'));
    }

    public function testOldAttemptsArePurged(): void
    {
        $this->pdo->exec("INSERT INTO mailpit_login_attempts (username, ip, ip_key, attempted_at) VALUES ('autre', '192.0.2.1', '192.0.2.1', NOW(6) - INTERVAL 25 HOUR)");

        $this->throttle->attempt('admin', 'faux', '203.0.113.10');

        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM mailpit_login_attempts WHERE username = 'autre'"));
    }

    public function testUnknownUserIsThrottledToo(): void
    {
        self::assertSame(['status' => 'invalid', 'remaining' => LoginThrottle::MAX_ATTEMPTS - 1, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('inconnu', self::PASSWORD, '203.0.113.10'));
        $this->failures('inconnu', '203.0.113.10', LoginThrottle::MAX_ATTEMPTS - 1);

        self::assertSame('blocked', $this->throttle->attempt('inconnu', 'x', '203.0.113.10')['status']);
        // Le blocage d'un identifiant ne touche pas les autres.
        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status']);
    }

    public function testNoAdminAtAllIsReported(): void
    {
        $this->pdo->exec('DELETE FROM mailpit_users');
        $offset = self::logSize();

        // Table vide : aucun identifiant ne peut fonctionner, l'échec le dit (et reste compté).
        self::assertSame(['status' => 'invalid', 'remaining' => 4, 'limit' => 'username', 'no_admin' => true], $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10'));
        self::assertSame(1, $this->attempts());
        self::assertStringContainsString(
            '[signin] échec pour « admin » depuis 203.0.113.10 (1/5 pour cet identifiant, 1/30 pour l\'adresse) : aucun administrateur actif dans mailpit_users, créez-en un (php bin/create-admin.php)',
            self::logSince($offset),
        );
    }

    public function testFailureReasonIsLoggedButNotReturned(): void
    {
        $offset = self::logSize();
        // Un compte existe : un identifiant inconnu ne se distingue pas d'un mauvais mot de passe.
        self::assertSame(['status' => 'invalid', 'remaining' => 4, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('inconnu', self::PASSWORD, '203.0.113.10'));
        self::assertSame(['status' => 'invalid', 'remaining' => 4, 'limit' => 'username', 'no_admin' => false], $this->throttle->attempt('admin', 'faux', '198.51.100.1'));

        // Mot de passe saisi en clair dans phpMyAdmin au lieu du haché de bin/create-admin.php.
        $this->pdo->prepare('UPDATE mailpit_users SET password = ? WHERE id = ?')->execute([self::PASSWORD, $this->adminId]);
        self::assertSame('invalid', $this->throttle->attempt('admin', self::PASSWORD, '192.0.2.1')['status']);

        $log = self::logSince($offset);
        self::assertStringContainsString('« inconnu » depuis 203.0.113.10 (1/5 pour cet identifiant, 1/30 pour l\'adresse) : identifiant inconnu', $log);
        self::assertStringContainsString('« admin » depuis 198.51.100.1 (1/5 pour cet identifiant, 1/30 pour l\'adresse) : mot de passe incorrect' . "\n", $log);
        self::assertStringContainsString('« admin » depuis 192.0.2.1 (1/5 pour cet identifiant, 1/30 pour l\'adresse) : mot de passe incorrect, et celui enregistré n\'est pas un haché password_hash()', $log);
    }

    private static function logSize(): int
    {
        clearstatcache();
        $log = TempDir::logFile();

        return is_file($log) ? (int) filesize($log) : 0;
    }

    /** Lignes écrites dans le log (error_log) depuis $offset. */
    private static function logSince(int $offset): string
    {
        clearstatcache();

        return (string) file_get_contents(TempDir::logFile(), offset: $offset);
    }

    public function testOutdatedHashIsUpgraded(): void
    {
        self::assertTrue(password_needs_rehash((string) $this->scalar('SELECT password FROM mailpit_users'), PASSWORD_DEFAULT));

        self::assertSame('ok', $this->throttle->attempt('admin', self::PASSWORD, '203.0.113.10')['status']);

        $hash = (string) $this->scalar('SELECT password FROM mailpit_users WHERE id = ?', [$this->adminId]);
        self::assertFalse(password_needs_rehash($hash, PASSWORD_DEFAULT));
        self::assertTrue(password_verify(self::PASSWORD, $hash));
    }
}
