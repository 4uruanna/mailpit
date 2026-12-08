<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Action\Dashboard\SignUpController;
use App\Tests\Support\AppTestCase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;

/**
 * Comptes du Dashboard : inscription validée par un administrateur, membres limités aux mails de leurs
 * adresses réservées, rôles, réinitialisation du mot de passe par un administrateur, « Mon compte ».
 *
 * Plusieurs navigateurs dans un même test : chacun est une session PHP, reprise par son identifiant
 * (browser()). Un processus par test, comme DashboardTest.
 */
#[RunTestsInSeparateProcesses]
final class MembersTest extends AppTestCase
{
    private const string PASSWORD = 'mot-de-passe-solide';
    private const string MEMBER_IP = '192.0.2.20';

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('session.save_path', $this->storageDir);
    }

    /** Compte créé directement en base (coût bcrypt minimal : tests rapides). */
    private function createUser(string $username, string $role = 'member', string $status = 'active'): int
    {
        $this->pdo->prepare('INSERT INTO mailpit_users (username, password, role, status) VALUES (?, ?, ?, ?)')
            ->execute([$username, password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), $role, $status]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Passe à un autre navigateur : la session en cours est fermée, puis celle de $id sera reprise à la
     * requête suivante (comme avec son cookie). '' : nouveau navigateur, sans session.
     */
    private function browser(string $id = ''): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_id($id);
        $_SESSION = [];
    }

    /** Ouvre un nouveau navigateur et s'y connecte ; renvoie l'identifiant de sa session. */
    private function signIn(string $username, string $password = self::PASSWORD, string $expected = '/v1/app/messages'): string
    {
        $this->browser();
        $response = $this->post('/v1/app/signin', ['username' => $username, 'password' => $password], '/v1/app/signin');

        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame($expected, $response->getHeaderLine('Location'));

        return (string) session_id();
    }

    private function get(string $path): ResponseInterface
    {
        return $this->request('GET', $path, ip: self::MEMBER_IP);
    }

    /**
     * Envoie un formulaire, avec le jeton anti-CSRF lu sur la page $from (ou sur la page d'accueil
     * des comptes connectés).
     *
     * @param array<string, mixed> $form
     */
    private function post(string $path, array $form = [], ?string $from = null, string $ip = self::MEMBER_IP): ResponseInterface
    {
        $page = $this->request('GET', $from ?? '/v1/app/account', ip: $ip);
        self::assertSame(1, preg_match('/name="_csrf" value="([0-9a-f]{64})"/', (string) $page->getBody(), $match), 'jeton anti-CSRF sur ' . ($from ?? '/v1/app/account'));

        return $this->request('POST', $path, ip: $ip, form: ['_csrf' => $match[1]] + $form);
    }

    /** Message flash affiché par la page suivante (suivie de la redirection). */
    private function flash(ResponseInterface $redirect): string
    {
        self::assertSame(303, $redirect->getStatusCode());
        $body = (string) $this->get($redirect->getHeaderLine('Location'))->getBody();
        self::assertSame(1, preg_match('#<div class="flash (?:success|error)" role="(?:status|alert)">(.*?)</div>#s', $body, $match), 'message flash attendu');

        return html_entity_decode($match[1], ENT_QUOTES);
    }

    private function row(string $username): array
    {
        $statement = $this->pdo->prepare('SELECT * FROM mailpit_users WHERE username = ?');
        $statement->execute([$username]);
        $row = $statement->fetch();

        return $row === false ? [] : $row;
    }

    // ── Inscription ──────────────────────────────────────────────────────────────────────────────

    public function testSignUpWaitsForAnAdministrator(): void
    {
        $adminId = $this->createUser('admin', 'admin');

        // Page publique, accessible depuis la connexion.
        $this->browser();
        self::assertStringContainsString('href="/v1/app/signup"', (string) $this->get('/v1/app/signin')->getBody());
        $page = $this->get('/v1/app/signup');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<h1>Créer un compte</h1>', (string) $page->getBody());
        self::assertStringNotContainsString('Déconnexion', (string) $page->getBody());

        $response = $this->post('/v1/app/signup', ['username' => ' Alice.Dupont ', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD], '/v1/app/signup');
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/v1/app/signin', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Compte créé. Un administrateur doit maintenant le valider', $this->flash($response));

        $row = $this->row('alice.dupont');
        self::assertSame('member', $row['role']);
        self::assertSame('pending', $row['status']);
        self::assertSame(self::MEMBER_IP, $row['signup_ip']);
        self::assertTrue(password_verify(self::PASSWORD, $row['password']));

        // Pas de connexion avant la validation, même avec le bon mot de passe…
        $response = $this->post('/v1/app/signin', ['username' => 'alice.dupont', 'password' => self::PASSWORD], '/v1/app/signin');
        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Votre inscription n&#039;a pas encore été validée par un administrateur', (string) $response->getBody());
        self::assertSame(303, $this->get('/v1/app/messages')->getStatusCode());
        // … et un mauvais mot de passe ne dit rien de l'état du compte.
        $response = $this->post('/v1/app/signin', ['username' => 'alice.dupont', 'password' => 'faux-mot-de-passe'], '/v1/app/signin');
        self::assertSame(401, $response->getStatusCode());
        self::assertStringNotContainsString('validée', (string) $response->getBody());

        // L'administrateur voit l'inscription en attente (pastille du menu) et la valide.
        $this->signIn('admin');
        $body = (string) $this->get('/v1/app/messages')->getBody();
        self::assertStringContainsString('Utilisateurs <span class="count" title="1 inscription(s) à valider">1</span>', $body);
        $body = (string) $this->get('/v1/app/users')->getBody();
        self::assertStringContainsString('<h2>Inscriptions à valider (1)</h2>', $body);
        self::assertStringContainsString('alice.dupont', $body);
        self::assertStringContainsString('<code>' . self::MEMBER_IP . '</code>', $body);

        $response = $this->post(sprintf('/v1/app/users/%d/approve', $row['id']));
        self::assertSame('/v1/app/users', $response->getHeaderLine('Location'));
        self::assertSame('Inscription de « alice.dupont » validée : ce compte peut maintenant se connecter.', $this->flash($response));
        self::assertSame('active', $this->row('alice.dupont')['status']);
        self::assertNotNull($this->row('alice.dupont')['approved_at']);
        self::assertStringNotContainsString('class="count"', (string) $this->get('/v1/app/messages')->getBody());

        // Le membre se connecte : menu sans Tokens, Utilisateurs ni Statut.
        $this->signIn('alice.dupont');
        $body = (string) $this->get('/v1/app/messages')->getBody();
        self::assertStringContainsString('>Adresses</a>', $body);
        self::assertStringContainsString('<span class="name">alice.dupont</span>', $body);
        self::assertStringNotContainsString('>Tokens</a>', $body);
        self::assertStringNotContainsString('>Utilisateurs', $body);
        self::assertStringNotContainsString('>Statut</a>', $body);
        self::assertStringContainsString("Vous n'avez réservé aucune adresse", $body);
        self::assertNotSame($adminId, (int) $row['id']);
    }

    public function testSignUpValidation(): void
    {
        $this->createUser('pris');
        $this->browser();
        $cases = [
            [['username' => 'ab', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD], 422, 'Identifiant invalide'],
            [['username' => 'avec espace', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD], 422, 'Identifiant invalide'],
            [['username' => '.point', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD], 422, 'Identifiant invalide'],
            [['username' => 'élodie', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD], 422, 'Identifiant invalide'],
            [['username' => 'alice', 'password' => 'court', 'password_confirm' => 'court'], 422, 'Mot de passe trop court'],
            [['username' => 'alice', 'password' => str_repeat('a', 73), 'password_confirm' => str_repeat('a', 73)], 422, 'Mot de passe trop long'],
            [['username' => 'alice', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD . 'x'], 422, 'Les deux mots de passe sont différents.'],
            [['username' => 'PRIS', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD], 409, 'Cet identifiant est déjà pris'],
        ];
        foreach ($cases as [$form, $status, $message]) {
            $response = $this->post('/v1/app/signup', $form, '/v1/app/signup');

            self::assertSame($status, $response->getStatusCode(), $message);
            $body = (string) $response->getBody();
            self::assertStringContainsString($message, html_entity_decode($body, ENT_QUOTES));
            // Le mot de passe n'est jamais réaffiché.
            self::assertStringNotContainsString(self::PASSWORD, $body);
        }

        // Sans jeton anti-CSRF : rien n'est créé.
        $response = $this->request('POST', '/v1/app/signup', ip: self::MEMBER_IP, form: ['username' => 'alice', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_users'));
    }

    public function testSignUpIsLimitedPerAddressAndByPendingAccounts(): void
    {
        $insert = $this->pdo->prepare("INSERT INTO mailpit_users (username, password, signup_ip) VALUES (?, 'h', ?)");
        for ($i = 0; $i < SignUpController::MAX_PER_IP; $i++) {
            $insert->execute(['deja' . $i, self::MEMBER_IP]);
        }
        $form = ['username' => 'alice', 'password' => self::PASSWORD, 'password_confirm' => self::PASSWORD];

        $this->browser();
        $response = $this->post('/v1/app/signup', $form, '/v1/app/signup');
        self::assertSame(429, $response->getStatusCode());
        self::assertSame('3600', $response->getHeaderLine('Retry-After'));
        self::assertStringContainsString('Trop d&#039;inscriptions depuis votre adresse', (string) $response->getBody());

        // Depuis une autre adresse : accepté.
        $response = $this->post('/v1/app/signup', $form, '/v1/app/signup', ip: '198.51.100.50');
        self::assertSame(303, $response->getStatusCode());

        // Trop d'inscriptions en attente : plus aucune, d'où qu'elle vienne.
        for ($i = 0; $i < SignUpController::MAX_PENDING; $i++) {
            $insert->execute(['attente' . $i, null]);
        }
        $response = $this->post('/v1/app/signup', ['username' => 'bob'] + $form, '/v1/app/signup', ip: '198.51.100.60');
        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('Trop d&#039;inscriptions attendent leur validation', (string) $response->getBody());
        self::assertSame([], $this->row('bob'));
    }

    // ── Membres : adresses réservées et mails ───────────────────────────────────────────────────

    public function testMemberOnlySeesAndDeletesMailsOfReservedAddresses(): void
    {
        $this->postMessage(self::payload('m1', ['alice@test.fr']));
        $this->postMessage(self::payload('m2', ['bob@test.fr'], [['2', 5]]));
        $this->postPart('m2', '2', 'hello');
        $this->postMessage(self::payload('m3', ['alice@test.fr', 'bob@test.fr']));
        $this->createUser('alice');
        $this->createUser('bob');

        $alice = $this->signIn('alice');
        $response = $this->post('/v1/app/addresses', ['address' => ' Alice@Test.fr ']);
        self::assertSame('/v1/app/addresses', $response->getHeaderLine('Location'));
        self::assertSame('Adresse alice@test.fr réservée : ses mails sont dans Messages.', $this->flash($response));
        self::assertSame('Vous avez déjà réservé l\'adresse alice@test.fr.', $this->flash($this->post('/v1/app/addresses', ['address' => 'alice@test.fr'])));
        self::assertSame('Adresse e-mail invalide.', $this->flash($this->post('/v1/app/addresses', ['address' => 'pas-une-adresse'])));
        $body = (string) $this->get('/v1/app/addresses')->getBody();
        self::assertMatchesRegularExpression('#<code>alice@test\.fr</code></a></td>\s*<td>2</td>#', $body);

        // Liste : seulement les mails de ses adresses, et seulement ses adresses dans le filtre.
        $body = (string) $this->get('/v1/app/messages')->getBody();
        self::assertStringContainsString('Sujet m1', $body);
        self::assertStringContainsString('Sujet m3', $body);
        self::assertStringNotContainsString('Sujet m2', $body);
        self::assertStringContainsString('value="alice@test.fr"', $body);
        self::assertStringNotContainsString('value="bob@test.fr"', $body);
        self::assertStringContainsString('Les mails reçus par vos adresses', $body);
        // Filtrer sur une adresse qui n'est pas la sienne ne montre rien d'autre.
        $body = (string) $this->get('/v1/app/messages?address[]=bob@test.fr')->getBody();
        self::assertStringContainsString('Aucun mail pour ces adresses.', $body);
        self::assertStringNotContainsString('Sujet m', $body);

        // Un mail d'une autre adresse : « Mail inconnu », comme s'il n'existait pas.
        foreach (['/v1/app/messages/m2', '/v1/app/messages/m2/html', '/v1/app/messages/m2/parts/2'] as $path) {
            $response = $this->get($path);
            self::assertSame(404, $response->getStatusCode(), $path);
            self::assertStringContainsString('<p>Mail inconnu.</p>', (string) $response->getBody(), $path);
        }
        self::assertSame(200, $this->get('/v1/app/messages/m3')->getStatusCode(), 'reçu aussi par alice');

        // Suppressions : sans effet hors de ses adresses.
        self::assertSame('Ce mail n\'existe plus.', $this->flash($this->post('/v1/app/messages/m2/delete', [], '/v1/app/messages')));
        self::assertSame('1 mail supprimé.', $this->flash($this->post('/v1/app/messages/delete', ['ids' => ['m1', 'm2']], '/v1/app/messages')));
        self::assertSame(['m2', 'm3'], $this->mailpitIds());

        // Une adresse réservée par un autre compte.
        $this->signIn('bob');
        self::assertSame('L\'adresse alice@test.fr est déjà réservée par un autre compte.', $this->flash($this->post('/v1/app/addresses', ['address' => 'alice@test.fr'])));
        self::assertSame('L\'adresse alice@test.fr n\'est pas dans vos adresses.', $this->flash($this->post('/v1/app/addresses/messages/delete', ['address' => 'alice@test.fr'])));
        self::assertSame(['m2', 'm3'], $this->mailpitIds());

        // Supprimer tous les mails d'une de ses adresses (m3 l'est aussi pour bob@test.fr).
        $this->browser($alice);
        self::assertSame('1 mail de alice@test.fr supprimé.', $this->flash($this->post('/v1/app/addresses/messages/delete', ['address' => 'alice@test.fr'])));
        self::assertSame(['m2'], $this->mailpitIds());
        self::assertDirectoryExists($this->storageDir . '/m2');

        // Libérer l'adresse : ses mails ne sont plus visibles, et elle est réservable par un autre.
        self::assertSame('Adresse alice@test.fr libérée.', $this->flash($this->post('/v1/app/addresses/delete', ['address' => 'alice@test.fr'])));
        self::assertStringContainsString("Vous n'avez réservé aucune adresse", (string) $this->get('/v1/app/messages')->getBody());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_user_addresses'));
    }

    /** @return list<string> */
    private function mailpitIds(): array
    {
        return array_map('strval', $this->pdo->query('SELECT mailpit_id FROM mailpit_messages ORDER BY mailpit_id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testAdministratorStillSeesEveryMail(): void
    {
        $this->postMessage(self::payload('m1', ['alice@test.fr']));
        $this->postMessage(self::payload('m2', ['bob@test.fr']));
        $this->createUser('admin', 'admin');

        $this->signIn('admin');
        $this->post('/v1/app/addresses', ['address' => 'alice@test.fr']);

        $body = (string) $this->get('/v1/app/messages')->getBody();
        self::assertStringContainsString('Sujet m1', $body);
        self::assertStringContainsString('Sujet m2', $body);
        self::assertStringContainsString('value="bob@test.fr"', $body);
        self::assertStringNotContainsString('Les mails reçus par vos adresses', $body);
        self::assertSame(200, $this->get('/v1/app/messages/m2')->getStatusCode());
    }

    public function testMemberCannotOpenAdministratorPages(): void
    {
        $adminId = $this->createUser('admin', 'admin');
        $this->createUser('alice');
        $this->signIn('alice');

        foreach (['/v1/app/tokens', '/v1/app/users', '/v1/app/status', '/v1/app/users/' . $adminId] as $path) {
            $response = $this->get($path);
            self::assertSame(403, $response->getStatusCode(), $path);
            $body = (string) $response->getBody();
            self::assertStringContainsString('<h1>Accès refusé</h1>', $body, $path);
            self::assertStringContainsString('<p>Page réservée aux administrateurs.</p>', $body, $path);
            self::assertStringContainsString('Déconnexion', $body, $path);
        }

        foreach (['/v1/app/tokens' => ['name' => 'Projet'], '/v1/app/users/' . $adminId . '/password' => [], '/v1/app/users/' . $adminId . '/role' => ['role' => 'member']] as $path => $form) {
            self::assertSame(403, $this->post($path, $form)->getStatusCode(), $path);
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_tokens'));
        self::assertSame('admin', $this->row('admin')['role']);
        self::assertTrue(password_verify(self::PASSWORD, $this->row('admin')['password']));
    }

    // ── Administrateurs : comptes ────────────────────────────────────────────────────────────────

    public function testAdministratorResetsThePasswordOfAMemberOrAnAdministrator(): void
    {
        $this->createUser('admin', 'admin');
        $aliceId = $this->createUser('alice');
        $otherAdminId = $this->createUser('chef', 'admin');

        $alice = $this->signIn('alice');
        $admin = $this->signIn('admin');

        $response = $this->post(sprintf('/v1/app/users/%d/password', $aliceId), [], sprintf('/v1/app/users/%d', $aliceId));
        self::assertSame(sprintf('/v1/app/users/%d', $aliceId), $response->getHeaderLine('Location'));

        // Le mot de passe provisoire est affiché une seule fois.
        $body = (string) $this->get(sprintf('/v1/app/users/%d', $aliceId))->getBody();
        self::assertStringContainsString('Mot de passe de « alice » réinitialisé : ses sessions ouvertes sont fermées.', html_entity_decode($body, ENT_QUOTES));
        self::assertSame(1, preg_match('#<code class="code secret" data-copy-source>([A-Za-z0-9]{20})</code>#', $body, $match));
        $provisional = $match[1];
        self::assertStringNotContainsString($provisional, (string) $this->get(sprintf('/v1/app/users/%d', $aliceId))->getBody());
        self::assertStringContainsString('mot de passe provisoire</span>', (string) $this->get('/v1/app/users')->getBody());
        $row = $this->row('alice');
        self::assertSame(1, (int) $row['must_change_password']);
        self::assertTrue(password_verify($provisional, $row['password']));

        // La session ouverte d'alice est fermée.
        $this->browser($alice);
        $response = $this->get('/v1/app/messages');
        self::assertSame('/v1/app/signin', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Session fermée : reconnectez-vous.', (string) $this->get('/v1/app/signin')->getBody());

        // L'ancien mot de passe ne fonctionne plus ; le provisoire mène à « Mon compte », seule page ouverte.
        $this->browser();
        self::assertSame(401, $this->post('/v1/app/signin', ['username' => 'alice', 'password' => self::PASSWORD], '/v1/app/signin')->getStatusCode());
        $this->signIn('alice', $provisional, '/v1/app/account');
        foreach (['/v1/app/messages', '/v1/app/addresses', '/v1/app'] as $path) {
            self::assertSame('/v1/app/account', $this->get($path)->getHeaderLine('Location'), $path);
        }
        $body = (string) $this->get('/v1/app/account')->getBody();
        self::assertStringContainsString('Votre mot de passe est provisoire', $body);

        // Changement : mot de passe actuel exigé, règles du mot de passe, confirmation.
        $new = 'nouveau-mot-de-passe';
        $change = fn (array $form): string => $this->flash($this->post('/v1/app/account/password', $form));
        self::assertSame('Mot de passe actuel incorrect.', $change(['current_password' => 'faux', 'password' => $new, 'password_confirm' => $new]));
        self::assertSame('Mot de passe trop court : 12 caractères minimum.', $change(['current_password' => $provisional, 'password' => 'court', 'password_confirm' => 'court']));
        self::assertSame('Les deux nouveaux mots de passe sont différents.', $change(['current_password' => $provisional, 'password' => $new, 'password_confirm' => $new . 'x']));
        self::assertSame('Choisissez un mot de passe différent de l\'actuel.', $change(['current_password' => $provisional, 'password' => $provisional, 'password_confirm' => $provisional]));
        $response = $this->post('/v1/app/account/password', ['current_password' => $provisional, 'password' => $new, 'password_confirm' => $new]);
        self::assertSame('/v1/app/messages', $response->getHeaderLine('Location'));
        self::assertSame('Mot de passe changé.', $this->flash($response));
        self::assertSame(0, (int) $this->row('alice')['must_change_password']);
        self::assertSame(200, $this->get('/v1/app/addresses')->getStatusCode(), 'session gardée après le changement');

        // Un autre administrateur aussi ; mais pas son propre compte.
        $this->browser($admin);
        $this->post(sprintf('/v1/app/users/%d/password', $otherAdminId));
        self::assertSame(1, (int) $this->row('chef')['must_change_password']);
        $hash = $this->row('admin')['password'];
        $response = $this->post(sprintf('/v1/app/users/%d/password', (int) $this->row('admin')['id']));
        self::assertSame('Pour votre propre compte, changez votre mot de passe dans « Mon compte ».', $this->flash($response));
        self::assertSame($hash, $this->row('admin')['password']);
    }

    public function testChangingYourPasswordClosesYourOtherSessions(): void
    {
        $this->createUser('alice');
        $first = $this->signIn('alice');
        $second = $this->signIn('alice');

        $new = 'nouveau-mot-de-passe';
        $response = $this->post('/v1/app/account/password', ['current_password' => self::PASSWORD, 'password' => $new, 'password_confirm' => $new]);
        self::assertSame('/v1/app/account', $response->getHeaderLine('Location'));
        self::assertSame(200, $this->get('/v1/app/messages')->getStatusCode());

        $this->browser($first);
        self::assertSame('/v1/app/signin', $this->get('/v1/app/messages')->getHeaderLine('Location'));
        $this->signIn('alice', $new);
        self::assertNotSame($first, $second);
    }

    public function testAdministratorManagesRolesAndAccounts(): void
    {
        $adminId = $this->createUser('admin', 'admin');
        $aliceId = $this->createUser('alice');
        $pendingId = $this->createUser('nouveau', status: 'pending');
        $this->pdo->prepare('INSERT INTO mailpit_user_addresses (address, user_id) VALUES (?, ?), (?, ?)')
            ->execute(['alice@test.fr', $aliceId, 'alice2@test.fr', $aliceId]);

        $alice = $this->signIn('alice');
        $admin = $this->signIn('admin');

        // Détail : adresses réservées ; l'administrateur en libère une.
        $body = (string) $this->get(sprintf('/v1/app/users/%d', $aliceId))->getBody();
        self::assertStringContainsString('<code>alice2@test.fr</code>', $body);
        self::assertSame('Adresse alice2@test.fr libérée.', $this->flash($this->post(sprintf('/v1/app/users/%d/addresses/delete', $aliceId), ['address' => 'alice2@test.fr'])));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_user_addresses'));

        // Promotion : alice voit les pages d'administration dès sa requête suivante.
        self::assertSame('« alice » est maintenant administrateur.', $this->flash($this->post(sprintf('/v1/app/users/%d/role', $aliceId), ['role' => 'admin'])));
        self::assertSame('Rôle inconnu.', $this->flash($this->post(sprintf('/v1/app/users/%d/role', $aliceId), ['role' => 'root'])));
        $this->browser($alice);
        self::assertSame(200, $this->get('/v1/app/tokens')->getStatusCode());
        self::assertStringContainsString('>Tokens</a>', (string) $this->get('/v1/app/messages')->getBody());

        // Ni son propre rôle, ni son propre compte.
        $this->browser($admin);
        self::assertSame('Vous ne pouvez pas changer votre propre rôle.', $this->flash($this->post(sprintf('/v1/app/users/%d/role', $adminId), ['role' => 'member'])));
        self::assertSame('Vous ne pouvez pas supprimer votre propre compte.', $this->flash($this->post(sprintf('/v1/app/users/%d/delete', $adminId))));
        self::assertSame('admin', $this->row('admin')['role']);

        // Refus d'une inscription, suppression d'un compte (ses adresses sont libérées, sa session fermée).
        self::assertSame('Inscription de « nouveau » refusée.', $this->flash($this->post(sprintf('/v1/app/users/%d/delete', $pendingId))));
        self::assertSame(
            'Compte « alice » supprimé, et ses adresses libérées (leurs mails restent).',
            $this->flash($this->post(sprintf('/v1/app/users/%d/delete', $aliceId))),
        );
        self::assertSame(['admin'], array_map('strval', $this->pdo->query('SELECT username FROM mailpit_users')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_user_addresses'));
        $this->browser($alice);
        self::assertSame('/v1/app/signin', $this->get('/v1/app/messages')->getHeaderLine('Location'));

        // Compte inconnu : page 404.
        $this->browser($admin);
        $response = $this->get('/v1/app/users/999');
        self::assertSame(404, $response->getStatusCode());
        self::assertStringContainsString('<p>Compte inconnu.</p>', (string) $response->getBody());
    }

    public function testDemotedAdministratorLosesAccessImmediately(): void
    {
        $this->createUser('admin', 'admin');
        $this->createUser('chef', 'admin');
        $chef = $this->signIn('chef');
        self::assertSame(200, $this->get('/v1/app/users')->getStatusCode());

        $this->signIn('admin');
        $this->post(sprintf('/v1/app/users/%d/role', (int) $this->row('chef')['id']), ['role' => 'member']);

        $this->browser($chef);
        self::assertSame(403, $this->get('/v1/app/users')->getStatusCode());
        self::assertStringNotContainsString('>Utilisateurs', (string) $this->get('/v1/app/messages')->getBody());
    }
}
