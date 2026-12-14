<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Dashboard\SecurityHeaders;
use App\Dashboard\Session;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\TokenRepository;
use App\Tests\Support\AppTestCase;
use App\Tests\Support\TempDir;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Dashboard (/v1/app/…) : session PHP (session_start), un processus par test pour que chaque
 * test parte d'une session vide et que les en-têtes de session puissent être envoyés.
 */
#[RunTestsInSeparateProcesses]
final class DashboardTest extends AppTestCase
{
    private const string PASSWORD = 'mot-de-passe-solide';

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('session.save_path', $this->storageDir);
    }

    private function createAdmin(): void
    {
        $this->pdo->prepare("INSERT INTO mailpit_users (username, password, role, status) VALUES (?, ?, 'admin', 'active')")
            ->execute(['admin', password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])]);
    }

    /** Jeton anti-CSRF du premier formulaire de la page. */
    private static function csrf(ResponseInterface $response): string
    {
        self::assertSame(1, preg_match('/name="_csrf" value="([0-9a-f]{64})"/', (string) $response->getBody(), $match));

        return $match[1];
    }

    private function signIn(): void
    {
        $this->createAdmin();
        $csrf = self::csrf($this->request('GET', '/v1/app/signin', ip: self::OTHER_IP));

        $response = $this->request('POST', '/v1/app/signin', ip: self::OTHER_IP, form: [
            '_csrf'    => $csrf,
            'username' => 'admin',
            'password' => self::PASSWORD,
        ]);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/v1/app', $response->getHeaderLine('Location'));
    }

    public function testPagesRedirectToSignInWhenNotSignedIn(): void
    {
        foreach (['/v1/app', '/v1/app/messages', '/v1/app/organizations', '/v1/app/status', '/v1/app/messages/m1'] as $path) {
            $response = $this->request('GET', $path, ip: self::OTHER_IP);

            self::assertSame(303, $response->getStatusCode(), $path);
            self::assertSame('/v1/app/signin', $response->getHeaderLine('Location'), $path);
            self::assertSame('no-store', $response->getHeaderLine('Cache-Control'), $path);
            self::assertSame('DENY', $response->getHeaderLine('X-Frame-Options'), $path);
        }
    }

    public function testSignInPage(): void
    {
        $response = $this->request('GET', '/v1/app/signin', ip: self::OTHER_IP);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith('text/html', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString("script-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString('name="password"', (string) $response->getBody());
        self::csrf($response);
    }

    public function testStaticAssetsAreVersionedAndOpenNoSession(): void
    {
        $page = (string) $this->request('GET', '/v1/app/signin', ip: self::OTHER_IP)->getBody();
        self::assertSame(1, preg_match('#<link rel="stylesheet" href="(/v1/app/assets/dashboard\.css)\?v=([0-9a-f]{10})">#', $page, $css));
        self::assertMatchesRegularExpression('#<script src="/v1/app/assets/dashboard\.js\?v=[0-9a-f]{10}"></script>#', $page);
        self::assertMatchesRegularExpression('#<link rel="preload" href="/v1/app/assets/inter-latin\.woff2\?v=[0-9a-f]{10}" as="font"#', $page);
        session_write_close();

        // Version courante : en cache un an. Les polices de la feuille de style ont aussi leur version.
        $response = $this->request('GET', $css[1] . '?v=' . $css[2], ip: self::OTHER_IP);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/css; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $response->getHeaderLine('Cache-Control'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('', $response->getHeaderLine('Set-Cookie'));
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status(), 'un fichier statique n\'ouvre pas de session');
        self::assertSame(1, preg_match('#url\("(/v1/app/assets/inter-latin\.woff2\?v=[0-9a-f]{10})"\)#', (string) $response->getBody(), $font));

        $response = $this->request('GET', $font[1], ip: self::OTHER_IP);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('font/woff2', $response->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=31536000, immutable', $response->getHeaderLine('Cache-Control'));

        // Sans version, ou une ancienne : quelques minutes seulement.
        foreach (['/v1/app/assets/dashboard.js', '/v1/app/assets/dashboard.js?v=0000000000'] as $path) {
            $response = $this->request('GET', $path, ip: self::OTHER_IP);
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertSame('text/javascript; charset=utf-8', $response->getHeaderLine('Content-Type'), $path);
            self::assertSame('private, max-age=300', $response->getHeaderLine('Cache-Control'), $path);
        }

        // Fichier inconnu, type non servi (la licence de la police), chemin hors du dossier : page 404.
        foreach (['/v1/app/assets/inconnu.css', '/v1/app/assets/inter-LICENSE.txt', '/v1/app/assets/..%2Fsignin.php'] as $path) {
            self::assertErrorPage(404, $this->request('GET', $path, ip: self::OTHER_IP), $path);
        }
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
    }

    public function testFormWithoutCsrfIsRefused(): void
    {
        $this->createAdmin();

        $response = $this->request('POST', '/v1/app/signin', ip: self::OTHER_IP, form: ['username' => 'admin', 'password' => self::PASSWORD]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/v1/app/signin', $response->getHeaderLine('Location'));

        $response = $this->request('POST', '/v1/app/signin', ip: self::OTHER_IP, form: ['_csrf' => str_repeat('0', 64), 'username' => 'admin', 'password' => self::PASSWORD]);
        self::assertSame(303, $response->getStatusCode());

        // Le formulaire n'a pas été traité : ni tentative comptée, ni connexion.
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_login_attempts'));
        self::assertStringContainsString('Formulaire expiré', (string) $this->request('GET', '/v1/app/signin', ip: self::OTHER_IP)->getBody());
        self::assertSame(303, $this->request('GET', '/v1/app/messages', ip: self::OTHER_IP)->getStatusCode());
    }

    public function testWrongPassword(): void
    {
        $this->createAdmin();
        $csrf = self::csrf($this->request('GET', '/v1/app/signin', ip: self::OTHER_IP));

        $response = $this->request('POST', '/v1/app/signin', ip: self::OTHER_IP, form: ['_csrf' => $csrf, 'username' => 'admin', 'password' => 'faux']);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('Encore 4 essai(s) avant blocage de 72 heures.', (string) $response->getBody());
        self::assertStringNotContainsString('Aucun administrateur', (string) $response->getBody());
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_login_attempts'));
    }

    public function testSignInWithoutAnyAdminSaysSo(): void
    {
        // Aucun compte créé (bin/create-admin.php jamais lancé) : par ex. les identifiants de Mailpit.
        $csrf = self::csrf($this->request('GET', '/v1/app/signin', ip: self::OTHER_IP));

        $response = $this->request('POST', '/v1/app/signin', ip: self::OTHER_IP, form: ['_csrf' => $csrf, 'username' => 'admin', 'password' => 'MotDePasseSolide']);

        self::assertSame(401, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('Identifiant ou mot de passe incorrect. Encore 4 essai(s) avant blocage de 72 heures.', $body);
        self::assertStringContainsString('Aucun administrateur n&#039;existe encore : créez le premier compte avec « php bin/create-admin.php »', $body);
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_login_attempts'));
    }

    public function testBlockedSignInMessages(): void
    {
        $this->createAdmin();
        $csrf = self::csrf($this->request('GET', '/v1/app/signin', ip: self::OTHER_IP));
        $insert = $this->pdo->prepare('INSERT INTO mailpit_login_attempts (username, ip, ip_key) VALUES (?, ?, ?)');
        $signIn = fn (string $ip, string $password): ResponseInterface => $this->request('POST', '/v1/app/signin', ip: $ip, form: ['_csrf' => $csrf, 'username' => 'admin', 'password' => $password]);

        // 5e échec pour admin depuis cette adresse : identifiant bloqué 72 heures, pour elle seule.
        for ($i = 0; $i < 4; $i++) {
            $insert->execute(['admin', self::OTHER_IP, self::OTHER_IP]);
        }
        $response = $signIn(self::OTHER_IP, 'faux');
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('Identifiant ou mot de passe incorrect. Identifiant bloqué pour 72 heures depuis votre adresse.', (string) $response->getBody());

        $response = $signIn(self::OTHER_IP, self::PASSWORD);
        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('Trop de tentatives pour cet identifiant depuis votre adresse. Réessayez dans 72 heure(s).', (string) $response->getBody());
        self::assertGreaterThan(72 * 3600 - 60, (int) $response->getHeaderLine('Retry-After'));
        self::assertLessThanOrEqual(72 * 3600, (int) $response->getHeaderLine('Retry-After'));

        // Dernière heure du blocage : le délai est donné en minutes.
        $this->pdo->exec('UPDATE mailpit_login_blocks SET blocked_until = NOW(6) + INTERVAL 10 MINUTE');
        self::assertStringContainsString('Réessayez dans 10 minute(s).', (string) $signIn(self::OTHER_IP, self::PASSWORD)->getBody());

        // 30e échec depuis une autre adresse, sur des identifiants différents : adresse bannie.
        for ($i = 0; $i < 29; $i++) {
            $insert->execute(['inconnu' . $i, '192.0.2.50', '192.0.2.50']);
        }
        $response = $signIn('192.0.2.50', 'faux');
        self::assertSame(401, $response->getStatusCode());
        self::assertStringContainsString('Identifiant ou mot de passe incorrect. Trop de tentatives depuis votre adresse : elle est bannie.', (string) $response->getBody());

        $response = $signIn('192.0.2.50', self::PASSWORD);
        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Trop de tentatives depuis votre adresse : elle est bannie. Contactez un super administrateur', (string) $response->getBody());
        self::assertSame('', $response->getHeaderLine('Retry-After'), 'pas de date de fin');

        // Depuis une troisième adresse, l'administrateur se connecte.
        $response = $signIn('192.0.2.51', self::PASSWORD);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/v1/app', $response->getHeaderLine('Location'));
    }

    public function testSignedInAdminSeesMessagesAndNeedsCsrf(): void
    {
        $this->postMessage(self::payload('m1'));
        $this->signIn();

        $response = $this->request('GET', '/v1/app/messages', ip: self::OTHER_IP);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Sujet m1', (string) $response->getBody());
        // Cases à cocher de la suppression : jamais recochées par le navigateur au retour sur la liste.
        self::assertMatchesRegularExpression('#<form [^>]*data-selection autocomplete="off"#', (string) $response->getBody());
        $csrf = self::csrf($response);

        // Connecté, mais formulaire sans jeton anti-CSRF : refusé, retour à la liste.
        $form = ['name' => 'Acme', 'domain' => 'acme.test.fr'];
        $response = $this->request('POST', '/v1/app/organizations', ip: self::OTHER_IP, form: $form);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/v1/app', $response->getHeaderLine('Location'));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_organizations'));

        $response = $this->request('POST', '/v1/app/organizations', ip: self::OTHER_IP, form: ['_csrf' => $csrf] + $form);
        self::assertSame(303, $response->getStatusCode());
        self::assertMatchesRegularExpression('#^/v1/app/organizations/\d+/settings\?tab=members$#', $response->getHeaderLine('Location'));
        self::assertSame('Acme', $this->scalar('SELECT name FROM mailpit_organizations'));
    }

    public function testTruncatedMessageHasABadge(): void
    {
        $this->postMessage(['Truncated' => true] + self::payload('m1'));
        $this->postMessage(self::payload('m2'));
        $this->signIn();

        // Liste : badge sur le mail tronqué seulement.
        $body = (string) $this->request('GET', '/v1/app/messages', ip: self::OTHER_IP)->getBody();
        self::assertSame(1, substr_count($body, '>tronqué</span>'));
        self::assertMatchesRegularExpression('#Sujet m1</a>(?:(?!</tr>).)*<span class="tag warn"[^>]*>tronqué</span>#s', $body);

        // Page du mail : badge et explication.
        $body = (string) $this->request('GET', '/v1/app/messages/m1', ip: self::OTHER_IP)->getBody();
        self::assertStringContainsString('<span class="tag warn">tronqué</span>', $body);
        self::assertStringContainsString('Ce mail dépassait la taille maximale acceptée par l\'API', $body);
        $body = (string) $this->request('GET', '/v1/app/messages/m2', ip: self::OTHER_IP)->getBody();
        self::assertStringNotContainsString('tronqué', $body);
    }

    public function testMessageShowsItsHtmlVersionByDefault(): void
    {
        $this->postMessage(self::payload('m1'));
        $this->postMessage(['HTML' => ''] + self::payload('m2'));
        $this->postMessage(['Text' => ''] + self::payload('m3'));
        $this->signIn();

        // Texte et HTML : le HTML par défaut, dans son cadre isolé ; le bouton Texte mène à ?view=text.
        $body = (string) $this->request('GET', '/v1/app/messages/m1', ip: self::OTHER_IP)->getBody();
        self::assertStringContainsString('<iframe class="mail-html" src="/v1/app/messages/m1/html"', $body);
        self::assertStringNotContainsString('class="mail-text"', $body);
        self::assertStringContainsString('<a href="/v1/app/messages/m1" class="active" aria-current="true">HTML</a>', $body);
        self::assertMatchesRegularExpression('#<a href="/v1/app/messages/m1\?view=text"\s*>Texte</a>#', $body);
        self::assertStringContainsString('href="/v1/app/messages/m1?images=1"', $body, 'images distantes : toujours la version HTML');

        $body = (string) $this->request('GET', '/v1/app/messages/m1?view=text', ip: self::OTHER_IP)->getBody();
        self::assertStringContainsString('<pre class="mail-text">Texte de m1</pre>', $body);
        self::assertStringNotContainsString('<iframe', $body);
        self::assertStringContainsString('<a href="/v1/app/messages/m1?view=text" class="active" aria-current="true">Texte</a>', $body);

        // Une seule version : celle-là, sans bouton pour changer, quel que soit ?view=.
        $body = (string) $this->request('GET', '/v1/app/messages/m2', ip: self::OTHER_IP)->getBody();
        self::assertStringContainsString('<pre class="mail-text">Texte de m2</pre>', $body);
        self::assertStringNotContainsString('aria-label="Version du contenu"', $body);
        $body = (string) $this->request('GET', '/v1/app/messages/m3?view=text', ip: self::OTHER_IP)->getBody();
        self::assertStringContainsString('<iframe class="mail-html" src="/v1/app/messages/m3/html"', $body);
        self::assertStringNotContainsString('aria-label="Version du contenu"', $body);
    }

    public function testMailListHasAnAddressSearchAndRefreshesItself(): void
    {
        $this->postMessage(self::payload('m1', ['alice@test.fr']));
        $this->postMessage(self::payload('m2', ['bob@test.fr']));
        $this->signIn();

        $response = $this->request('GET', '/v1/app/messages?address[]=alice@test.fr&sort=asc', ip: self::OTHER_IP);
        $body = (string) $response->getBody();
        // Recherche parmi les adresses du filtre : affichée par dashboard.js, jamais envoyée (pas de « name »).
        self::assertSame(1, preg_match('#<div class="menu-search" hidden>\s*<svg[^>]*>.*?</svg>\s*(<input type="search" data-option-search [^>]*>)#s', $body, $search));
        self::assertStringNotContainsString('name=', $search[1]);
        self::assertStringContainsString('<label class="option" data-option="alice@test.fr">', $body);
        self::assertStringContainsString('<label class="option" data-option="bob@test.fr">', $body);
        self::assertStringContainsString('<p class="muted" data-option-none hidden>Aucune adresse ne correspond.</p>', $body);

        // Actualisation : la même liste (mêmes filtres) relue avec ?auto=1, que la CSP laisse lire au script.
        self::assertStringContainsString('<div class="mailbox" data-auto-refresh="/v1/app/messages?address%5B0%5D=alice%40test.fr&amp;sort=asc&amp;auto=1">', $body);
        self::assertStringContainsString('data-refresh-region="filters" data-refresh-when-idle>', $body);
        self::assertStringContainsString('<div data-refresh-region="results">', $body);
        self::assertStringContainsString("connect-src 'self'", $response->getHeaderLine('Content-Security-Policy'));

        // Relue en arrière-plan : ni activité (la session expire quand même), ni message flash pris.
        $lastActivity = time() - 600;
        $_SESSION['last_activity'] = $lastActivity;
        $_SESSION['flash']['message'] = ['type' => 'success', 'message' => '2 mails supprimés.'];
        $response = $this->browserRequest('/v1/app/messages?auto=1');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Sujet m2', (string) $response->getBody());
        self::assertStringNotContainsString('2 mails supprimés.', (string) $response->getBody());
        self::assertSame($lastActivity, $_SESSION['last_activity']);
        // Le message attend la page que verra la personne.
        self::assertStringContainsString('2 mails supprimés.', (string) $this->browserRequest('/v1/app/messages')->getBody());

        // Les derniers mails de l'Accueil s'actualisent aussi ; la page d'un mail, non.
        $body = (string) $this->browserRequest('/v1/app')->getBody();
        self::assertStringContainsString('<div class="section" data-auto-refresh="/v1/app?auto=1">', $body);
        self::assertStringContainsString('<div data-refresh-region="latest">', $body);
        self::assertStringNotContainsString('data-auto-refresh', (string) $this->browserRequest('/v1/app/messages/m1')->getBody());
    }

    public function testSessionCookieIsSecureInHttps(): void
    {
        self::assertSame(200, $this->request('GET', '/v1/app/signin', ip: self::OTHER_IP)->getStatusCode());

        self::assertTrue(session_get_cookie_params()['secure']);
    }

    public function testSessionCookieIsSecureBehindATrustedProxy(): void
    {
        // Le proxy parle en http:// à l'hébergement, le client est en HTTPS : même détection que force_https.
        $config = $this->config();
        $config['proxy'] = ['trusted_proxies' => ['10.0.0.1']];
        $this->useConfig($config);

        $response = $this->request('GET', '/v1/app/signin', ['X-Forwarded-Proto' => 'https'], ip: '10.0.0.1', https: false);

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue(session_get_cookie_params()['secure']);
    }

    public function testSessionCookieIsNotSecureInClearWhenHttpsIsNotForced(): void
    {
        // Développement local (force_https = false) : le cookie doit rester utilisable en http://.
        $this->useConfig(['force_https' => false] + $this->config());

        self::assertSame(200, $this->request('GET', '/v1/app/signin', ip: self::OTHER_IP, https: false)->getStatusCode());
        self::assertFalse(session_get_cookie_params()['secure']);
    }

    public function testTokenExampleIsInHttpsBehindTheOvhFrontEnd(): void
    {
        $this->signIn();
        // Une liste d'Acme : le super administrateur voit toutes les équipes, et peut créer un jeton pour elle.
        $teams = new TeamRepository($this->database);
        $team = (int) $teams->create((int) new OrganizationRepository($this->database)->create('Acme', 'acme.test.fr'), 'QA', 'qa-');
        $list = (int) $teams->createList($team, 'Inscriptions');
        $teams->addListAddress($list, 'qa-*@acme.test.fr');
        $path = '/v1/app/lists/' . $list;
        $csrf = self::csrf($this->request('GET', $path, ip: self::OTHER_IP));
        $location = $this->request('POST', $path . '/tokens', ip: self::OTHER_IP, form: ['_csrf' => $csrf, 'name' => 'Projet A'])
            ->getHeaderLine('Location');
        self::assertSame($path . '?tab=tokens', $location);

        // Frontal OVH : port 443 sans HTTPS=on, l'URL vue par PHP est donc « http://api.test:443 ».
        $request = new ServerRequestFactory()->createServerRequest('GET', 'http://api.test:443' . $location, [
            'REMOTE_ADDR' => self::OTHER_IP,
            'SERVER_PORT' => '443',
        ]);
        $response = $this->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertMatchesRegularExpression('#Bearer mpt_[0-9a-f]{48}\' \'https://api\.test/v1/messages\?address=qa-essai@acme\.test\.fr&amp;limit=5\'#', $body);
        self::assertStringNotContainsString('http://api.test', $body);
    }

    public function testTokensPagesNoLongerExist(): void
    {
        // Plus de page Tokens : un jeton se crée sur la page de sa liste (voir OrganizationsTest).
        $token = $this->createListToken(['alice@test.fr']);
        $this->signIn();
        $csrf = self::csrf($this->request('GET', '/v1/app/messages', ip: self::OTHER_IP));
        $offset = self::logSize();

        foreach (['/v1/app/tokens', '/v1/app/tokens/' . $token['id']] as $path) {
            $body = self::assertErrorPage(404, $this->request('GET', $path, ip: self::OTHER_IP), $path);
            self::assertStringContainsString('<h1>Page introuvable</h1>', $body, $path);
        }
        foreach (['', '/' . $token['id'] . '/delete', '/' . $token['id'] . '/addresses', '/' . $token['id'] . '/addresses/delete'] as $suffix) {
            $path = '/v1/app/tokens' . $suffix;
            self::assertErrorPage(404, $this->request('POST', $path, ip: self::OTHER_IP, form: ['_csrf' => $csrf, 'name' => 'Projet B', 'address' => 'bob@test.fr']), $path);
        }

        // Rien de créé ni de supprimé, et le jeton voit toujours la seule adresse de sa liste.
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_tokens'));
        self::assertSame(['alice@test.fr'], new TokenRepository($this->database)->scope($token['id']));
        self::assertSame('', self::logSince($offset));
    }

    public function testStatusPage(): void
    {
        $this->signIn();

        // Aucun ping : la page l'explique.
        $response = $this->request('GET', '/v1/app/status', ip: self::OTHER_IP);
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<span class="badge none">Aucun ping reçu</span>', $body);
        self::assertStringContainsString('Aucune coupure sur les dernières 24 heures.', $body);

        // Le relais envoie des pings toutes les 30 secondes depuis 10 minutes, après 5 minutes de coupure.
        $insert = $this->pdo->prepare("INSERT INTO mailpit_health_pings (received_at, latency_ms, pending, failed, source_ip, label) VALUES (UTC_TIMESTAMP(6) - INTERVAL ? SECOND, ?, ?, ?, '203.0.113.10', 'mailpit-<prod>')");
        $insert->execute([1200, 70, 0, 0]);
        for ($ago = 900; $ago >= 0; $ago -= 30) {
            $insert->execute([$ago, $ago === 900 ? null : 85 + $ago % 60, 3, 1]);
        }
        self::assertSame(200, $this->ping()->getStatusCode(), 'le ping du relais passe par la même application');

        $response = $this->request('GET', '/v1/app/status', ip: self::OTHER_IP);
        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString("script-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
        self::assertStringContainsString('<meta http-equiv="refresh" content="60; url=/v1/app/status?auto=1">', $body);
        self::assertMatchesRegularExpression('#class="nav-item active" aria-current="page"><svg[^>]*>(?:(?!</a>).)*</svg><span class="nav-text">Statut</span></a>#s', $body);
        self::assertStringContainsString('<span class="badge ok">Connecté</span>', $body);
        self::assertStringContainsString('instance « mailpit-&lt;prod&gt; »', $body, 'libellé échappé');
        self::assertStringContainsString("<dt>Dernière latence</dt>\n        <dd>85 ms</dd>", $body);
        self::assertStringContainsString("<dt>Mails en attente</dt>\n        <dd>3</dd>", $body);
        self::assertStringContainsString("<dt>Mails refusés</dt>\n        <dd>1 <span class=\"muted\">", $body);
        self::assertStringContainsString('depuis le premier ping, le ', $body);
        self::assertStringContainsString('<svg class="chart"', $body);
        self::assertStringContainsString('<desc id="latency-desc">', $body);
        self::assertStringContainsString('1 coupure(s) de plus de 90 secondes sans ping, 5 min au total sur 24 heures.', $body);
        self::assertStringNotContainsString('<script>', $body, 'aucun script en ligne');

        // Les autres pages n'ont pas de rechargement automatique.
        self::assertStringNotContainsString('http-equiv="refresh"', (string) $this->request('GET', '/v1/app/users', ip: self::OTHER_IP)->getBody());
    }

    public function testStatusAutoRefreshDoesNotExtendTheSession(): void
    {
        $this->signIn();
        $lastActivity = time() - 600;
        $_SESSION['last_activity'] = $lastActivity;

        // Rechargement automatique (?auto=1) : page servie, mais ce n'est pas une activité.
        self::assertSame(200, $this->browserRequest('/v1/app/status?auto=1')->getStatusCode());
        self::assertSame($lastActivity, $_SESSION['last_activity']);

        // Une vraie visite, elle, prolonge la session.
        self::assertSame(200, $this->browserRequest('/v1/app/status')->getStatusCode());
        self::assertGreaterThanOrEqual(time() - 5, $_SESSION['last_activity']);

        // Rechargement automatique après la durée d'inactivité : session expirée, comme pour une visite.
        $_SESSION['last_activity'] = time() - 365 * 86400;
        $response = $this->browserRequest('/v1/app/status?auto=1');
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/v1/app/signin', $response->getHeaderLine('Location'));
        // La page de connexion dit pourquoi (message laissé par la session expirée, pas effacé en route).
        self::assertStringContainsString('Session expirée : reconnectez-vous.', (string) $this->browserRequest('/v1/app/signin')->getBody());
    }

    /** Nouvelle requête du navigateur : la session est fermée, puis reprise grâce à son cookie. */
    private function browserRequest(string $path): ResponseInterface
    {
        $id = (string) session_id();
        session_write_close();
        session_id($id);

        return $this->request('GET', $path, ip: self::OTHER_IP);
    }

    /** Ping de santé du relais (POST /v1/health). */
    private function ping(): ResponseInterface
    {
        return $this->request('POST', '/v1/health', [
            'Authorization' => 'Bearer ' . self::RELAY_TOKEN,
            'Content-Type'  => 'application/json',
            'Mailpit-Label' => 'mailpit-<prod>',
        ], '{"latency_ms":85,"pending":3,"failed":1}');
    }

    /** Taille actuelle du log des tests : ce qui est écrit ensuite se lit avec logSince(). */
    private static function logSize(): int
    {
        clearstatcache();

        return is_file(TempDir::logFile()) ? (int) filesize(TempDir::logFile()) : 0;
    }

    private static function logSince(int $offset): string
    {
        clearstatcache();

        return is_file(TempDir::logFile()) ? (string) file_get_contents(TempDir::logFile(), offset: $offset) : '';
    }

    /** Page HTML d'erreur du Dashboard : bon code, HTML, mêmes en-têtes de sécurité que les autres pages. */
    private static function assertErrorPage(int $status, ResponseInterface $response, string $path): string
    {
        self::assertSame($status, $response->getStatusCode(), $path);
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'), $path);
        foreach (SecurityHeaders::HEADERS as $name => $value) {
            self::assertSame($value, $response->getHeaderLine($name), $path . ' : ' . $name);
        }

        $body = (string) $response->getBody();
        self::assertStringStartsWith('<!doctype html>', ltrim($body), $path);
        self::assertStringContainsString('<a class="button" href="/v1/app">Retour à l\'accueil</a>', $body, $path);
        self::assertStringNotContainsString('{"message"', $body, $path);

        return $body;
    }

    public function testUnknownMessageShowsAnHtmlErrorPage(): void
    {
        $this->signIn();
        $offset = self::logSize();

        foreach (['/v1/app/messages/inconnu' => 'Mail inconnu.', '/v1/app/lists/999' => 'Liste inconnue.'] as $path => $message) {
            $body = self::assertErrorPage(404, $this->request('GET', $path, ip: self::OTHER_IP), $path);

            self::assertStringContainsString('<title>Page introuvable · Amnesic Mail</title>', $body, $path);
            self::assertStringContainsString('<p>' . $message . '</p>', $body, $path);
            // Administrateur connecté : le menu est là.
            self::assertStringContainsString('Déconnexion', $body, $path);
        }

        // Une 404 n'est pas une erreur du serveur : rien dans le log.
        self::assertSame('', self::logSince($offset));
    }

    public function testUnknownDashboardUrlWithoutSession(): void
    {
        $offset = self::logSize();

        foreach (['/v1/app/inconnue', '/v1/app/messages/m1/autre', '/v1/app/'] as $path) {
            $body = self::assertErrorPage(404, $this->request('GET', $path, ip: self::OTHER_IP), $path);

            self::assertStringContainsString('<h1>Page introuvable</h1>', $body, $path);
            self::assertStringContainsString('Cette page n&#039;existe pas', $body, $path);
            // Personne n'est connecté : ni menu, ni formulaire.
            self::assertStringNotContainsString('Déconnexion', $body, $path);
            self::assertStringNotContainsString('_csrf', $body, $path);
        }

        // Aucune session créée pour une URL inconnue sans cookie (robots, scans), et rien dans le log.
        self::assertNotSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame('', self::logSince($offset));
    }

    public function testUnknownDashboardUrlShowsTheMenuWhenTheSessionCookieIsSent(): void
    {
        $this->signIn();
        // Une nouvelle requête du navigateur : session fermée, seul le cookie la désigne.
        $id = (string) session_id();
        session_write_close();
        session_id($id);

        $request = new ServerRequestFactory()->createServerRequest('GET', 'https://api.test/v1/app/inconnue', [
            'REMOTE_ADDR' => self::OTHER_IP,
            'HTTPS'       => 'on',
            'SERVER_PORT' => '443',
        ])->withCookieParams([Session::COOKIE => $id]);
        $body = self::assertErrorPage(404, $this->handle($request), '/v1/app/inconnue');

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertStringContainsString('Déconnexion', $body);
        self::assertStringContainsString('<span class="name">admin</span>', $body);
    }

    public function testWrongMethodShowsAnHtmlErrorPage(): void
    {
        $offset = self::logSize();

        $response = $this->request('DELETE', '/v1/app/messages', ip: self::OTHER_IP);

        $body = self::assertErrorPage(405, $response, 'DELETE /v1/app/messages');
        self::assertSame('GET', $response->getHeaderLine('Allow'));
        self::assertStringContainsString('<h1>Méthode non autorisée</h1>', $body);
        self::assertStringContainsString('Cette page n&#039;accepte pas la méthode DELETE (seulement GET).', $body);

        // OPTIONS : Slim répondrait 200 (pré-vérification CORS) ; la page garde le vrai code.
        $response = $this->request('OPTIONS', '/v1/app/messages', ip: self::OTHER_IP);
        $body = self::assertErrorPage(405, $response, 'OPTIONS /v1/app/messages');
        self::assertSame('GET', $response->getHeaderLine('Allow'));
        self::assertStringContainsString('<p class="error-code"><span class="visually-hidden">Erreur </span>405</p>', $body);
        $body = self::assertErrorPage(404, $this->request('OPTIONS', '/v1/app/inconnue', ip: self::OTHER_IP), 'OPTIONS /v1/app/inconnue');
        self::assertStringContainsString('<h1>Page introuvable</h1>', $body);

        self::assertSame('', self::logSince($offset));
    }

    /**
     * Configuration avec une base injoignable (aucun serveur MySQL sur le port 1).
     *
     * @return array<string, mixed>
     */
    private function configWithoutDatabase(bool $debug = false): array
    {
        $config = $this->config();
        $config['db']['port'] = 1;
        $config['debug'] = $debug;

        return $config;
    }

    public function testDatabaseErrorShowsAnInternalErrorPageWithoutDetails(): void
    {
        $this->signIn();
        $this->useConfig($this->configWithoutDatabase());
        $offset = self::logSize();

        $body = self::assertErrorPage(500, $this->request('GET', '/v1/app/messages', ip: self::OTHER_IP), '/v1/app/messages');

        self::assertStringContainsString('<h1>Erreur interne</h1>', $body);
        self::assertStringContainsString('var/log/api.log', $body);
        self::assertStringNotContainsString('PDOException', $body);
        self::assertStringNotContainsString('SQLSTATE', $body);
        self::assertStringNotContainsString("Détail de l'erreur", $body);
        // L'erreur, elle, est dans le log ; la page s'est affichée sans seconde erreur.
        $log = self::logSince($offset);
        self::assertStringContainsString('PDOException', $log);
        self::assertStringNotContainsString('[dashboard]', $log);
    }

    public function testDatabaseErrorWithoutSessionAndInDebug(): void
    {
        // Connexion avec une base injoignable : 500 avant toute connexion, et détail en mode debug.
        $this->useConfig($this->configWithoutDatabase(debug: true));
        $csrf = self::csrf($this->request('GET', '/v1/app/signin', ip: self::OTHER_IP));

        $response = $this->request('POST', '/v1/app/signin', ip: self::OTHER_IP, form: ['_csrf' => $csrf, 'username' => 'admin', 'password' => 'x']);

        $body = self::assertErrorPage(500, $response, 'POST /v1/app/signin');
        self::assertStringContainsString('<h1>Erreur interne</h1>', $body);
        self::assertStringContainsString("Détail de l'erreur (debug)", $body);
        self::assertStringContainsString('PDOException', $body);
        self::assertStringContainsString('SQLSTATE', $body);
        self::assertStringNotContainsString('Déconnexion', $body);
    }

    public function testDeletedAdminIsSignedOut(): void
    {
        $this->signIn();
        $this->pdo->exec('DELETE FROM mailpit_users');

        $response = $this->request('GET', '/v1/app/messages', ip: self::OTHER_IP);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/v1/app/signin', $response->getHeaderLine('Location'));
    }
}
