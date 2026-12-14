<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Dashboard\Documentation;
use App\Dashboard\Session;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Tests\Support\AppTestCase;
use App\Tests\Support\DashboardBrowser;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Navigation du Dashboard : barre latérale (Accueil, une section par organisation du compte,
 * Documentation et ses chapitres, Administration), fil d'Ariane, mails de chaque page (organisation,
 * équipe, liste) limités à ceux que voit le compte, retour après une suppression, Accueil et
 * Documentation (sommaire, une page par chapitre).
 *
 * Un processus par test, comme OrganizationsTest (plusieurs sessions PHP).
 */
#[RunTestsInSeparateProcesses]
final class NavigationTest extends AppTestCase
{
    use DashboardBrowser;

    private OrganizationRepository $organizations;
    private TeamRepository $teams;

    protected function setUp(): void
    {
        parent::setUp();
        ini_set('session.save_path', $this->storageDir);
        $this->organizations = new OrganizationRepository($this->database);
        $this->teams = new TeamRepository($this->database);
    }

    /**
     * Acme (acme.mail.test.fr) et ses équipes QA (qa-, liste Inscriptions : qa-inscription@…) et Dev
     * (dev-) ; Globex (globex.mail.test.fr). root : super administrateur, membre d'aucune organisation ;
     * alice : administratrice d'Acme, simple membre de Globex ; marc : manager de QA ; bob : membre de
     * QA, abonné à Inscriptions ; zoe : hors de toute organisation.
     *
     * Mails : m1 (qa-inscription@acme), m2 (qa-facture@acme : QA, hors de la liste), m3 (dev-1@acme),
     * m4 (contact@globex), m5 (hors de toute organisation).
     *
     * @return array{acme: int, globex: int, qa: int, dev: int, list: int}
     */
    private function acme(): array
    {
        $users = ['root' => $this->createUser('root', 'admin')];
        foreach (['alice', 'marc', 'bob', 'zoe'] as $username) {
            $users[$username] = $this->createUser($username);
        }

        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $globex = (int) $this->organizations->create('Globex', 'globex.mail.test.fr');
        $this->organizations->addMember($acme, $users['alice'], 'admin');
        $this->organizations->addMember($globex, $users['alice'], 'member');
        $this->organizations->addMember($acme, $users['marc'], 'member');
        $this->organizations->addMember($acme, $users['bob'], 'member');
        $qa = (int) $this->teams->create($acme, 'QA', 'qa-');
        $dev = (int) $this->teams->create($acme, 'Dev', 'dev-');
        $this->teams->addMember($qa, $users['marc'], 'manager');
        $this->teams->addMember($qa, $users['bob'], 'member');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $this->teams->addListAddress($list, 'qa-inscription@acme.mail.test.fr');
        $this->teams->subscribe($list, $users['bob']);

        foreach ([
            'm1' => 'qa-inscription@acme.mail.test.fr',
            'm2' => 'qa-facture@acme.mail.test.fr',
            'm3' => 'dev-1@acme.mail.test.fr',
            'm4' => 'contact@globex.mail.test.fr',
            'm5' => 'perdu@mail.test.fr',
        ] as $id => $address) {
            $this->postMessage(self::payload($id, [$address]));
        }

        return ['acme' => $acme, 'globex' => $globex, 'qa' => $qa, 'dev' => $dev, 'list' => $list];
    }

    /**
     * Fil d'Ariane de la page : [libellé, lien], de la racine (« Accueil ») à la page (lien null).
     *
     * @return list<array{0: string, 1: ?string}>
     */
    private static function crumbs(string $body): array
    {
        if (preg_match('#<nav class="breadcrumb" aria-label="Fil d\'Ariane">(.*?)</nav>#s', $body, $nav) !== 1) {
            return [];
        }
        preg_match_all('#<li>(.*?)</li>#s', $nav[1], $items);

        return array_map(static function (string $item): array {
            $href = preg_match('#<a href="([^"]*)"#', $item, $match) === 1 ? $match[1] : null;
            $label = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(preg_replace('#<svg.*?</svg>#s', '', $item) ?? ''), ENT_QUOTES)));

            return [$label, $href];
        }, $items[1]);
    }

    /**
     * Requête d'un navigateur dont la session n'est désignée que par son cookie, comme en production :
     * une URL inconnue (404) ou une méthode refusée (405) n'ouvre la session que si le cookie est là.
     */
    private function withCookie(string $sessionId, string $method, string $path): ResponseInterface
    {
        $this->browser($sessionId);
        $request = new ServerRequestFactory()->createServerRequest($method, 'https://api.test' . $path, [
            'REMOTE_ADDR' => self::BROWSER_IP,
            'HTTPS'       => 'on',
            'SERVER_PORT' => '443',
        ])->withCookieParams([Session::COOKIE => $sessionId]);

        return $this->handle($request);
    }

    /** @return string barre latérale de la page */
    private static function sidebar(string $body): string
    {
        self::assertSame(1, preg_match('#<nav class="nav" aria-label="Navigation principale">(.*?)</nav>#s', $body, $match), 'barre latérale');

        return $match[1];
    }

    /** @return list<string> ID des mails listés sur la page, dont chaque lien ouvre le mail sous la page */
    private function mails(string $page): array
    {
        $messages = $page === '/v1/app/messages' ? $page : $page . '/messages';
        preg_match_all('#<a class="subject" href="' . preg_quote($messages, '#') . '/([A-Za-z0-9_-]+)(?:\?[^"]*)?">#', $this->page($page), $matches);
        sort($matches[1]);

        return $matches[1];
    }

    // ── Barre latérale ───────────────────────────────────────────────────────────────────────────

    public function testSidebarShowsTheAccountsOrganizationsAndTeams(): void
    {
        $setup = $this->acme();
        $acme = '/v1/app/organizations/' . $setup['acme'];
        $globex = '/v1/app/organizations/' . $setup['globex'];
        $qa = '/v1/app/teams/' . $setup['qa'];
        $dev = '/v1/app/teams/' . $setup['dev'];

        // Membre d'une équipe : son organisation, sa seule équipe, ni paramètres ni administration.
        $this->signIn('bob');
        $nav = self::sidebar($this->page('/v1/app'));
        self::assertStringContainsString('<a href="/v1/app" class="nav-item active" aria-current="page">', $nav);
        self::assertStringContainsString('<div class="nav-group nav-section" role="group" aria-label="Organisation Acme">', $nav);
        self::assertStringContainsString('<a href="' . $acme . '" class="nav-item nav-section-head">', $nav);
        self::assertStringContainsString('<a href="' . $qa . '" class="nav-item">', $nav);
        self::assertStringContainsString('<span class="nav-text">Documentation</span>', $nav);
        foreach ([$globex, $dev, $acme . '/settings', '/v1/app/organizations"', '/v1/app/users', '/v1/app/status', '/v1/app/tokens', 'Administration'] as $absent) {
            self::assertStringNotContainsString($absent, $nav, $absent);
        }
        self::assertSame(1, substr_count($nav, 'nav-section-head'));

        // Sous une équipe, son entrée reste active ; aria-current seulement sur sa propre page.
        self::assertStringContainsString('<a href="' . $qa . '" class="nav-item active">', self::sidebar($this->page('/v1/app/lists/' . $setup['list'])));
        self::assertStringContainsString('<a href="' . $qa . '" class="nav-item active" aria-current="page">', self::sidebar($this->page($qa)));
        self::assertStringContainsString('<a href="' . $acme . '" class="nav-item nav-section-head active" aria-current="page">', self::sidebar($this->page($acme)));
        // Un mail ouvert depuis « Mails » : l'Accueil reste actif.
        self::assertStringContainsString('<a href="/v1/app" class="nav-item active">', self::sidebar($this->page('/v1/app/messages/m1')));

        // Administratrice d'Acme : toutes ses équipes et ses paramètres ; Globex, dont elle est simple membre, sans équipe.
        $this->signIn('alice');
        $nav = self::sidebar($this->page($acme . '/settings'));
        self::assertStringContainsString('<a href="' . $qa . '" class="nav-item">', $nav);
        self::assertStringContainsString('<a href="' . $dev . '" class="nav-item">', $nav);
        self::assertStringContainsString('<a href="' . $acme . '/settings" class="nav-item nav-secondary active" aria-current="page">', $nav);
        self::assertStringContainsString('<a href="' . $globex . '" class="nav-item nav-section-head">', $nav);
        self::assertStringNotContainsString($globex . '/settings', $nav);
        self::assertStringNotContainsString('Administration', $nav);
        self::assertLessThan(strpos($nav, 'Organisation Globex'), strpos($nav, 'Organisation Acme'), 'par ordre alphabétique');

        // Super administrateur : aucune section (il n'est membre de rien), et l'administration.
        $this->signIn('root');
        $nav = self::sidebar($this->page('/v1/app/users'));
        self::assertStringNotContainsString('nav-section', $nav);
        self::assertStringContainsString('<p class="nav-label" id="nav-admin">Administration</p>', $nav);
        self::assertStringContainsString('<a href="/v1/app/organizations" class="nav-item">', $nav);
        self::assertStringContainsString('<a href="/v1/app/users" class="nav-item active" aria-current="page">', $nav);
        self::assertStringContainsString('<span class="nav-text">Statut</span>', $nav);
        self::assertStringNotContainsString('/v1/app/tokens', $nav);
        // Sur une organisation dont il n'est pas membre, il y est passé par Administration › Organisations.
        self::assertStringContainsString('<a href="/v1/app/organizations" class="nav-item active">', self::sidebar($this->page($acme)));

        // Membre d'aucune organisation : Accueil, et la Documentation avec ses chapitres.
        $this->signIn('zoe');
        $nav = self::sidebar($this->page('/v1/app'));
        self::assertSame(
            ['/v1/app', '/v1/app/docs', ...array_map(static fn (string $slug): string => '/v1/app/docs/' . $slug, array_keys(Documentation::CHAPTERS))],
            preg_match_all('#<a href="([^"]+)" class="nav-item#', $nav, $links) > 0 ? $links[1] : [],
        );
    }

    public function testSidebarFollowsTheAccountsTeams(): void
    {
        $setup = $this->acme();
        $dev = '/v1/app/teams/' . $setup['dev'];

        $marc = $this->signIn('marc');
        self::assertStringNotContainsString($dev, self::sidebar($this->page('/v1/app')));

        // Ajouté à une équipe, retiré de l'organisation : la barre latérale suit dès la requête suivante.
        $this->teams->addMember($setup['dev'], (int) $this->scalar("SELECT id FROM mailpit_users WHERE username = 'marc'"), 'member');
        self::assertStringContainsString('<a href="' . $dev . '" class="nav-item">', self::sidebar($this->page('/v1/app')));
        $this->organizations->removeMember($setup['acme'], (int) $this->scalar("SELECT id FROM mailpit_users WHERE username = 'marc'"));
        $this->browser($marc);
        self::assertStringNotContainsString('nav-section', self::sidebar($this->page('/v1/app')));
    }

    // ── Fil d'Ariane ─────────────────────────────────────────────────────────────────────────────

    public function testBreadcrumbLeadsFromHomeToTheOpenedMail(): void
    {
        $setup = $this->acme();
        $acme = '/v1/app/organizations/' . $setup['acme'];
        $qa = '/v1/app/teams/' . $setup['qa'];
        $list = '/v1/app/lists/' . $setup['list'];

        $this->signIn('bob');
        self::assertSame([], self::crumbs($this->page('/v1/app')), 'pas de fil sur l\'Accueil');
        self::assertSame(
            [['Accueil', '/v1/app'], ['Acme', $acme], ['QA', $qa], ['Inscriptions', $list], ['Sujet m1', null]],
            self::crumbs($this->page($list . '/messages/m1')),
        );
        self::assertStringContainsString('<span class="crumb-current" aria-current="page">Sujet m1</span>', $this->page($list . '/messages/m1'));
        self::assertSame([['Accueil', '/v1/app'], ['Acme', $acme], ['QA', $qa], ['Inscriptions', null]], self::crumbs($this->page($list . '?tab=addresses')));
        self::assertSame([['Accueil', '/v1/app'], ['Acme', $acme], ['QA', $qa], ['Sujet m1', null]], self::crumbs($this->page($qa . '/messages/m1')));
        self::assertSame([['Accueil', '/v1/app'], ['Acme', $acme], ['Sujet m1', null]], self::crumbs($this->page($acme . '/messages/m1')));
        self::assertSame([['Accueil', '/v1/app'], ['Mails', '/v1/app/messages'], ['Sujet m1', null]], self::crumbs($this->page('/v1/app/messages/m1')));
        self::assertSame([['Accueil', '/v1/app'], ['Mails', null]], self::crumbs($this->page('/v1/app/messages')));
        self::assertSame([['Accueil', '/v1/app'], ['Documentation', null]], self::crumbs($this->page('/v1/app/docs')));
        self::assertSame([['Accueil', '/v1/app'], ['Documentation', '/v1/app/docs'], ['Jetons d\'API', null]], self::crumbs($this->page('/v1/app/docs/jetons')));
        self::assertSame([['Accueil', '/v1/app'], ['Mon compte', null]], self::crumbs($this->page('/v1/app/account')));

        // Les onglets d'un mail gardent son chemin.
        $body = $this->page($list . '/messages/m1?tab=headers');
        self::assertStringContainsString('href="' . $list . '/messages/m1"', $body);
        self::assertSame('Sujet m1', self::crumbs($body)[4][0]);

        $this->signIn('alice');
        self::assertSame([['Accueil', '/v1/app'], ['Acme', $acme], ['Paramètres', null]], self::crumbs($this->page($acme . '/settings')));

        // Super administrateur hors de l'organisation : par Administration › Organisations.
        $this->signIn('root');
        self::assertSame(
            [['Accueil', '/v1/app'], ['Administration', null], ['Organisations', '/v1/app/organizations'], ['Acme', $acme], ['QA', $qa], ['Inscriptions', null]],
            self::crumbs($this->page($list)),
        );
        self::assertSame([['Accueil', '/v1/app'], ['Administration', null], ['Utilisateurs', null]], self::crumbs($this->page('/v1/app/users')));
        $bob = (int) $this->scalar("SELECT id FROM mailpit_users WHERE username = 'bob'");
        self::assertSame(
            [['Accueil', '/v1/app'], ['Administration', null], ['Utilisateurs', '/v1/app/users'], ['bob', null]],
            self::crumbs($this->page('/v1/app/users/' . $bob)),
        );
        self::assertSame([['Accueil', '/v1/app'], ['Administration', null], ['Statut', null]], self::crumbs($this->page('/v1/app/status')));
    }

    public function testBreadcrumbLeadsBackToTheFilteredList(): void
    {
        $setup = $this->acme();
        $qa = '/v1/app/teams/' . $setup['qa'];

        $this->signIn('marc');
        $filtered = $qa . '?address%5B0%5D=qa-facture%40acme.mail.test.fr&sort=asc';
        self::assertStringContainsString('<a class="subject" href="' . $qa . '/messages/m2?address%5B0%5D=qa-facture%40acme.mail.test.fr&amp;sort=asc">', $this->page($filtered));

        // Le lien de l'équipe, dans le fil d'Ariane du mail, ramène à la même liste ; son entrée de la barre latérale reste active.
        $body = $this->page($qa . '/messages/m2?address%5B0%5D=qa-facture%40acme.mail.test.fr&sort=asc');
        self::assertSame(
            [['Accueil', '/v1/app'], ['Acme', '/v1/app/organizations/' . $setup['acme']], ['QA', htmlspecialchars($filtered)], ['Sujet m2', null]],
            self::crumbs($body),
        );
        self::assertStringContainsString('<a href="' . $qa . '" class="nav-item active">', self::sidebar($body));

        // Sans filtre : le lien nu.
        self::assertSame(['QA', $qa], self::crumbs($this->page($qa . '/messages/m2'))[2]);
        self::assertSame(['Mails', '/v1/app/messages?sort=asc'], self::crumbs($this->page('/v1/app/messages/m2?sort=asc'))[1]);
    }

    public function testErrorPagesRecheckTheSessionBeforeShowingOrganizations(): void
    {
        $setup = $this->acme();
        $lists = '/v1/app/lists/' . $setup['list'] . '/tokens';

        // Compte valide : la page 404 garde sa barre latérale, avec ses organisations.
        $bob = $this->signIn('bob');
        $response = $this->withCookie($bob, 'GET', '/v1/app/nimporte-quoi');
        self::assertSame(404, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('aria-label="Organisation Acme"', $body);
        self::assertStringContainsString('<span class="nav-text">QA</span>', $body);

        // Mot de passe changé depuis une autre session : celle-ci est fermée, même par une page d'erreur.
        $this->pdo->exec("UPDATE mailpit_users SET password = 'autre haché' WHERE username = 'bob'");
        foreach ([['GET', '/v1/app/nimporte-quoi', 404], ['GET', $lists, 405]] as [$method, $path, $status]) {
            $response = $this->withCookie($bob, $method, $path);
            self::assertSame($status, $response->getStatusCode(), $path);
            $body = (string) $response->getBody();
            self::assertStringNotContainsString('Acme', $body, $path);
            self::assertStringNotContainsString('Déconnexion', $body, $path);
        }

        // Super administrateur rétrogradé, simple membre d'Acme : ni Administration ni les équipes d'Acme.
        $this->organizations->addMember($setup['acme'], (int) $this->scalar("SELECT id FROM mailpit_users WHERE username = 'root'"), 'member');
        $root = $this->signIn('root');
        $body = (string) $this->withCookie($root, 'GET', '/v1/app/nimporte-quoi')->getBody();
        self::assertStringContainsString('<span class="nav-text">QA</span>', $body);
        self::assertStringContainsString('Administration', $body);
        $this->pdo->exec("UPDATE mailpit_users SET role = 'member' WHERE username = 'root'");
        $body = (string) $this->withCookie($root, 'GET', '/v1/app/nimporte-quoi')->getBody();
        self::assertStringContainsString('aria-label="Organisation Acme"', $body);
        self::assertStringContainsString('Déconnexion', $body, 'session toujours valide');
        self::assertStringNotContainsString('<span class="nav-text">QA</span>', $body);
        self::assertStringNotContainsString('Administration', $body);
        // Son rôle est relu pour la suite de la session.
        self::assertSame(403, $this->get('/v1/app/users')->getStatusCode());
    }

    /** Session fermée par une page d'erreur (vieux favori) : la page de connexion dit pourquoi, comme après une page réservée. */
    public function testASessionClosedByAnErrorPageIsExplainedOnTheSignInPage(): void
    {
        $this->acme();
        $bob = $this->signIn('bob');
        $this->pdo->exec("UPDATE mailpit_users SET password = 'autre haché' WHERE username = 'bob'");

        self::assertSame(404, $this->withCookie($bob, 'GET', '/v1/app/vieux-favori')->getStatusCode());
        // Le navigateur reçoit le nouvel identifiant de session (session_regenerate_id) avec la page 404.
        $this->browser((string) session_id());
        self::assertSame('/v1/app/signin', $this->get('/v1/app')->getHeaderLine('Location'));
        self::assertStringContainsString('Session fermée : reconnectez-vous.', (string) $this->get('/v1/app/signin')->getBody());
    }

    // ── Mails de chaque page ─────────────────────────────────────────────────────────────────────

    public function testEachPageShowsItsMailsAmongThoseTheAccountSees(): void
    {
        $setup = $this->acme();
        $acme = '/v1/app/organizations/' . $setup['acme'];
        $globex = '/v1/app/organizations/' . $setup['globex'];
        $qa = '/v1/app/teams/' . $setup['qa'];
        $dev = '/v1/app/teams/' . $setup['dev'];
        $list = '/v1/app/lists/' . $setup['list'];

        // Manager de QA : tout QA, nulle part ailleurs, même sur la page de l'organisation.
        $this->signIn('marc');
        self::assertSame(['m1', 'm2'], $this->mails('/v1/app/messages'));
        self::assertSame(['m1', 'm2'], $this->mails($acme));
        self::assertSame(['m1', 'm2'], $this->mails($qa));
        self::assertSame(['m1'], $this->mails($list));
        $body = $this->page($list);
        self::assertStringContainsString('value="qa-inscription@acme.mail.test.fr"', $body, 'filtre : les adresses de la liste');
        self::assertStringNotContainsString('value="qa-facture@acme.mail.test.fr"', $body);
        self::assertSame(200, $this->get($qa . '/messages/m2')->getStatusCode());
        self::assertSame(404, $this->get($list . '/messages/m2')->getStatusCode(), 'il voit ce mail, mais pas dans cette liste');
        self::assertSame(404, $this->get($acme . '/messages/m3')->getStatusCode(), 'dans l\'organisation, mais pas à lui');
        self::assertSame(404, $this->get($dev)->getStatusCode());
        self::assertSame(404, $this->get($dev . '/messages/m3')->getStatusCode());
        self::assertSame(404, $this->get($acme . '/messages/m4')->getStatusCode());

        // Abonné : sa liste, partout.
        $this->signIn('bob');
        self::assertSame(['m1'], $this->mails($acme));
        self::assertSame(['m1'], $this->mails($qa));
        self::assertSame(['m1'], $this->mails($list));
        self::assertSame(404, $this->get($qa . '/messages/m2')->getStatusCode());
        self::assertSame([], $this->mails($list . '?address[]=qa-facture@acme.mail.test.fr'), 'filtre sur une adresse hors de la liste');

        // Administratrice d'Acme : ses domaines ; dans Globex, simple membre sans équipe : rien.
        $this->signIn('alice');
        self::assertSame(['m1', 'm2', 'm3'], $this->mails($acme));
        self::assertSame(['m3'], $this->mails($dev));
        self::assertSame(['m1'], $this->mails($list));
        self::assertSame([], $this->mails($globex));
        self::assertSame(404, $this->get($globex . '/messages/m4')->getStatusCode());

        // Super administrateur : chaque organisation, même sans en être membre.
        $this->signIn('root');
        self::assertSame(['m4'], $this->mails($globex));
        self::assertSame(['m1', 'm2', 'm3', 'm4', 'm5'], $this->mails('/v1/app/messages'));
        self::assertSame(200, $this->get($globex . '/messages/m4')->getStatusCode());
        self::assertSame(404, $this->get($globex . '/messages/m5')->getStatusCode());
    }

    public function testEachMailListRefreshesItselfFromItsOwnPage(): void
    {
        $setup = $this->acme();
        $qa = '/v1/app/teams/' . $setup['qa'];
        $list = '/v1/app/lists/' . $setup['list'];

        $this->signIn('marc');
        foreach (['/v1/app/messages', '/v1/app/organizations/' . $setup['acme'], $qa, $list] as $path) {
            self::assertStringContainsString('<div class="mailbox" data-auto-refresh="' . $path . '?auto=1">', $this->page($path), $path);
            self::assertStringContainsString('data-auto-refresh="' . $path . '?sort=asc&amp;page=2&amp;auto=1"', $this->page($path . '?sort=asc&page=2'), $path);
        }
        // Relue avec ?auto=1 : l'onglet Mails, avec les mails de cette page seulement.
        $body = $this->page($list . '?auto=1');
        self::assertStringContainsString('<a class="subject" href="' . $list . '/messages/m1">', $body);
        self::assertStringNotContainsString('/messages/m2"', $body);
        // Les autres onglets ne s'actualisent pas.
        self::assertStringNotContainsString('data-auto-refresh', $this->page($qa . '?tab=lists'));
    }

    public function testADeletedMailLeadsBackToItsPage(): void
    {
        $setup = $this->acme();
        $qa = '/v1/app/teams/' . $setup['qa'];
        $list = '/v1/app/lists/' . $setup['list'];

        $this->signIn('marc');
        // La page d'un mail ouvert depuis une liste y ramène.
        self::assertStringContainsString('<input type="hidden" name="back" value="' . $list . '">', $this->page($list . '/messages/m1'));
        self::assertStringContainsString('<input type="hidden" name="back" value="' . $qa . '?sort=asc">', $this->page($qa . '?sort=asc'));

        $response = $this->post('/v1/app/messages/m2/delete', ['back' => $qa . '?sort=asc&page=2&evil=1'], $qa);
        self::assertSame($qa . '?sort=asc&page=2', $response->getHeaderLine('Location'), 'filtres relus et réécrits');
        self::assertSame('1 mail supprimé.', $this->flash($response));

        $response = $this->post('/v1/app/messages/delete', ['ids' => ['m1'], 'back' => $list], $list);
        self::assertSame($list, $response->getHeaderLine('Location'));

        // Tout autre chemin ramène à « Mails ».
        foreach (['//evil.example/v1/app/messages', 'https://evil.example', '/v1/app/users', '/v1/app/teams/1/settings', "/v1/app/messages\r\nX: y", '/v1/app/lists/1/messages/m1'] as $back) {
            self::assertSame('/v1/app/messages', $this->post('/v1/app/messages/m9/delete', ['back' => $back], $qa)->getHeaderLine('Location'), $back);
        }
    }

    // ── Accueil et Documentation ─────────────────────────────────────────────────────────────────

    public function testHomeGivesAnOverviewOfTheAccount(): void
    {
        $setup = $this->acme();

        $this->signIn('bob');
        $body = $this->page('/v1/app');
        self::assertStringContainsString('<h1>Bonjour bob</h1>', $body);
        self::assertStringContainsString('<h3><a href="/v1/app/organizations/' . $setup['acme'] . '">Acme</a></h3>', $body);
        self::assertStringContainsString('<a href="/v1/app/teams/' . $setup['qa'] . '">', $body);
        self::assertStringNotContainsString('<a href="/v1/app/teams/' . $setup['dev'] . '">', $body);
        self::assertStringNotContainsString('/settings', $body);
        self::assertStringContainsString('<a class="subject" href="/v1/app/lists/' . $setup['list'] . '">Inscriptions</a>', $body, 'ses abonnements');
        self::assertStringContainsString('<a class="subject" href="/v1/app/messages/m1">Sujet m1</a>', $body, 'derniers mails');
        self::assertStringNotContainsString('Sujet m2', $body);
        self::assertStringContainsString('Tous les mails (1)', $body);

        // Retiré de l'équipe : plus d'abonnement, plus de mail.
        $this->teams->removeMember($setup['qa'], (int) $this->scalar("SELECT id FROM mailpit_users WHERE username = 'bob'"));
        $body = $this->page('/v1/app');
        self::assertStringContainsString("Vous n'êtes abonné à aucune liste.", $body);
        self::assertStringContainsString("Vous n'êtes dans aucune de ses équipes.", $body);
        self::assertStringContainsString("Aucun mail pour l'instant.", $body);

        $this->signIn('alice');
        $body = $this->page('/v1/app');
        self::assertStringContainsString('href="/v1/app/organizations/' . $setup['acme'] . '/settings"', $body);
        self::assertStringNotContainsString('href="/v1/app/organizations/' . $setup['globex'] . '/settings"', $body);
        self::assertStringContainsString('Tous les mails (3)', $body);

        // Super administrateur : pas d'abonnement à montrer, tous les mails.
        $this->signIn('root');
        $body = $this->page('/v1/app');
        self::assertStringContainsString("Vous n'êtes membre d'aucune organisation.", $body);
        self::assertStringNotContainsString('Vos abonnements', $body);
        self::assertStringContainsString('Tous les mails (5)', $body);

        $this->signIn('zoe');
        $body = $this->page('/v1/app');
        self::assertStringContainsString("Vous n'êtes dans aucune organisation.", $body);
        self::assertStringNotContainsString('Tous les mails', $body);
    }

    public function testDocumentationShowsTheConfiguredRateLimit(): void
    {
        $this->createUser('zoe');
        $this->signIn('zoe');

        $tokens = $this->page('/v1/app/docs/jetons');
        self::assertStringContainsString('Chaque jeton a droit à <strong>120 requêtes toutes les 2 minutes</strong>', $tokens);
        self::assertStringContainsString('les seaux de tous les jetons repartent pleins, en même temps', $tokens);
        self::assertStringContainsString('peut l\'atteindre', $tokens, 'une vérification par seconde : 120 en 2 minutes');
        self::assertStringContainsString('120 toutes les 2 minutes au plus pour un jeton', $tokens);
        self::assertStringContainsString('<tr><td><code>429</code></td><td>Plus de 120 requêtes avec ce jeton depuis la dernière recharge', $this->page('/v1/app/docs/api'));

        $this->useConfig(['tokens' => ['rate_limit' => 300]] + $this->config());
        $tokens = $this->page('/v1/app/docs/jetons');
        self::assertStringContainsString('<strong>300 requêtes toutes les 2 minutes</strong>', $tokens);
        self::assertStringContainsString('reste sous cette limite', $tokens, 'une vérification par seconde reste sous 300 en 2 minutes');
        self::assertStringContainsString('300 toutes les 2 minutes au plus pour un jeton', $tokens);

        $this->useConfig(['tokens' => ['rate_limit' => 0]] + $this->config());
        $tokens = $this->page('/v1/app/docs/jetons');
        self::assertStringContainsString('Cette instance ne limite pas le nombre de requêtes d\'un jeton.', $tokens);
        self::assertStringNotContainsString('<code>429</code>', $tokens);
        self::assertStringNotContainsString('<code>429</code>', $this->page('/v1/app/docs/api'));
    }

    public function testDocumentationIsOpenToEveryAccount(): void
    {
        $this->createUser('zoe');

        $this->signIn('zoe');
        $body = $this->page('/v1/app/docs');
        self::assertStringContainsString('<h1>Documentation</h1>', $body);
        self::assertStringContainsString('<a href="/v1/app/docs" class="nav-item nav-docs-head active" aria-current="page">', $body);

        // Sommaire : chaque chapitre, et chacune de ses sections, par un lien direct.
        foreach (Documentation::CHAPTERS as $slug => $chapter) {
            self::assertStringContainsString('<h3><a href="/v1/app/docs/' . $slug . '">' . htmlspecialchars($chapter['title'], ENT_QUOTES) . '</a></h3>', $body, $slug);
            foreach (array_keys($chapter['sections']) as $section) {
                self::assertStringContainsString('<a href="/v1/app/docs/' . $slug . '#' . $section . '">', $body, $slug . '#' . $section);
            }
        }
        foreach (Documentation::PARTS as $part => [$title]) {
            self::assertStringContainsString('<h2 id="partie-' . $part . '">' . htmlspecialchars($title, ENT_QUOTES) . '</h2>', $body, $part);
        }
        self::assertStringContainsString('<p class="doc-path-title">', $body, 'parcours de lecture');
        self::assertStringNotContainsString("jeton d'instance", $body);

        $this->browser();
        self::assertSame('/v1/app/signin', $this->get('/v1/app/docs')->getHeaderLine('Location'));
        self::assertSame('/v1/app/signin', $this->get('/v1/app/docs/jetons')->getHeaderLine('Location'));
        self::assertSame('/v1/app/signin', $this->get('/v1/app')->getHeaderLine('Location'));
    }

    public function testEachDocumentationChapterHasItsOwnPage(): void
    {
        $this->createUser('zoe');
        $this->signIn('zoe');
        $slugs = array_keys(Documentation::CHAPTERS);

        foreach (Documentation::CHAPTERS as $slug => $chapter) {
            $path = '/v1/app/docs/' . $slug;
            $body = $this->page($path);
            $title = htmlspecialchars($chapter['title'], ENT_QUOTES);
            self::assertStringContainsString('<h1>' . $title . '</h1>', $body, $slug);
            self::assertStringContainsString('<title>' . $title . ' · Documentation · Amnesic Mail</title>', $body, $slug);
            self::assertSame([['Accueil', '/v1/app'], ['Documentation', '/v1/app/docs'], [$chapter['title'], null]], self::crumbs($body), $slug);

            // Barre latérale : son chapitre est l'entrée active ; le sommaire reste un lien.
            $nav = self::sidebar($body);
            self::assertStringContainsString('<a href="' . $path . '" class="nav-item active" aria-current="page">', $nav, $slug);
            self::assertStringContainsString('<a href="/v1/app/docs" class="nav-item nav-docs-head">', $nav, $slug);

            // « Sur cette page » : une ancre par section, chacune présente une seule fois.
            preg_match_all('#<section class="section prose" id="([a-z-]+)" aria-labelledby="\1-titre">\s*<h2 id="\1-titre">#', $body, $sections);
            self::assertSame(array_keys($chapter['sections']), $sections[1], $slug . ' : sections dans l\'ordre du sommaire');
            foreach ($chapter['sections'] as $id => $sectionTitle) {
                self::assertStringContainsString('<li><a href="#' . $id . '">' . htmlspecialchars($sectionTitle, ENT_QUOTES) . '</a></li>', $body, $slug . '#' . $id);
            }

            // Chapitres précédent et suivant, dans l'ordre du sommaire.
            $index = array_search($slug, $slugs, true);
            $previous = $slugs[$index - 1] ?? null;
            $next = $slugs[$index + 1] ?? null;
            if ($previous === null) {
                self::assertStringNotContainsString('rel="prev"', $body, $slug);
            } else {
                self::assertStringContainsString('<a class="doc-pager-link" href="/v1/app/docs/' . $previous . '" rel="prev">', $body, $slug);
            }
            if ($next === null) {
                self::assertStringNotContainsString('rel="next"', $body, $slug);
            } else {
                self::assertStringContainsString('<a class="doc-pager-link next" href="/v1/app/docs/' . $next . '" rel="next">', $body, $slug);
            }

            // Les liens entre chapitres mènent à des chapitres et des sections qui existent.
            preg_match_all('#href="/v1/app/docs/([a-z-]+)(?:\#([a-z-]+))?"#', $body, $links, PREG_SET_ORDER);
            foreach ($links as $link) {
                self::assertArrayHasKey($link[1], Documentation::CHAPTERS, $slug . ' → ' . $link[0]);
                if (isset($link[2])) {
                    self::assertArrayHasKey($link[2], Documentation::CHAPTERS[$link[1]]['sections'], $slug . ' → ' . $link[0]);
                }
            }
        }

        // Exemples avec l'URL de l'API, en https://.
        self::assertStringContainsString("'https://api.test/v1/messages?address=qa-inscription@acme.mail.mondomaine.fr&amp;limit=1'", $this->page('/v1/app/docs/api'));
        self::assertStringContainsString('https://api.test/v1/messages?address=$ADRESSE&amp;since=$DEPUIS&amp;wait=60&amp;limit=1', $this->page('/v1/app/docs/attendre'));
        self::assertStringContainsString("baseUrl: 'https://api.test', // sans /v1", $this->page('/v1/app/docs/sdk'));
        // Le renommage d'une équipe, documenté pour ses administrateurs.
        self::assertStringContainsString('<h2 id="renommer-titre">Renommer ou supprimer une équipe</h2>', $this->page('/v1/app/docs/organisations'));

        // Chapitre inconnu : page 404 du Dashboard.
        foreach (['/v1/app/docs/inconnu', '/v1/app/docs/API', '/v1/app/docs/jetons/creer'] as $path) {
            $response = $this->get($path);
            self::assertSame(404, $response->getStatusCode(), $path);
            self::assertStringContainsString('<h1>', (string) $response->getBody(), $path);
        }
        self::assertStringContainsString('Chapitre inconnu.', (string) $this->get('/v1/app/docs/inconnu')->getBody());
    }
}
