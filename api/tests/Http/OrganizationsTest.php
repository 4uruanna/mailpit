<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Tests\Support\AppTestCase;
use App\Tests\Support\DashboardBrowser;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Organisations (domaines), équipes (préfixes réservés), listes de mails et jetons de liste, avec les
 * quatre rôles : super administrateur, administrateur d'organisation, manager d'équipe, membre d'équipe.
 *
 * Un processus par test, comme MembersTest (plusieurs sessions PHP).
 */
#[RunTestsInSeparateProcesses]
final class OrganizationsTest extends AppTestCase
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
     * Acme (acme.mail.test.fr), son équipe QA (qa-), sa liste Inscriptions (qa-inscription@…,
     * qa-inscription-*@…), et les comptes : root (super administrateur), alice (administratrice d'Acme),
     * marc (manager de QA), bob et carol (membres de QA), zoe (hors d'Acme).
     *
     * @return array{acme: int, qa: int, list: int, users: array<string, int>}
     */
    private function acme(): array
    {
        $users = ['root' => $this->createUser('root', 'admin')];
        foreach (['alice', 'marc', 'bob', 'carol', 'zoe'] as $username) {
            $users[$username] = $this->createUser($username);
        }

        $acme = (int) $this->organizations->create('Acme', 'acme.mail.test.fr');
        $this->organizations->addMember($acme, $users['alice'], 'admin');
        foreach (['marc', 'bob', 'carol'] as $username) {
            $this->organizations->addMember($acme, $users[$username], 'member');
        }
        $qa = (int) $this->teams->create($acme, 'QA', 'qa-');
        $this->teams->addMember($qa, $users['marc'], 'manager');
        $this->teams->addMember($qa, $users['bob'], 'member');
        $this->teams->addMember($qa, $users['carol'], 'member');
        $list = (int) $this->teams->createList($qa, 'Inscriptions');
        $this->teams->addListAddress($list, 'qa-inscription@acme.mail.test.fr');
        $this->teams->addListAddress($list, 'qa-inscription-*@acme.mail.test.fr');

        return ['acme' => $acme, 'qa' => $qa, 'list' => $list, 'users' => $users];
    }

    /**
     * Sujets des mails d'une page qui en liste (« Mails » par défaut), dont chaque lien ouvre le mail
     * sous cette page.
     *
     * @return list<string>
     */
    private function subjects(string $query = '', string $page = '/v1/app/messages'): array
    {
        $messages = $page === '/v1/app/messages' ? $page : $page . '/messages';
        preg_match_all('#<a class="subject" href="' . preg_quote($messages, '#') . '/[A-Za-z0-9_-]+(?:\?[^"]*)?">(Sujet [^<]+)</a>#', $this->page($page . $query), $matches);
        sort($matches[1]);

        return $matches[1];
    }

    // ── Super administrateur : organisations et domaines ─────────────────────────────────────────

    public function testSuperAdministratorCreatesOrganizationsAndGivesThemDomains(): void
    {
        $this->createUser('root', 'admin');

        $this->signIn('root');
        $body = $this->page('/v1/app/organizations');
        self::assertStringContainsString('<a href="/v1/app/organizations" class="nav-item active" aria-current="page">', $body);
        self::assertStringContainsString('Super administrateur · Mon compte', $body);
        self::assertStringContainsString("Aucune organisation pour l'instant.", $body);
        self::assertStringContainsString('<label for="name">Nouvelle organisation</label>', $body);

        $form = '/v1/app/organizations';
        self::assertStringContainsString('Donnez un nom', $this->flash($this->post($form, ['name' => '  ', 'domain' => 'acme.mail.test.fr'], $form)));
        self::assertStringContainsString('Nom de domaine invalide', $this->flash($this->post($form, ['name' => 'Acme', 'domain' => 'acme'], $form)));
        self::assertStringContainsString('Nom de domaine invalide', $this->flash($this->post($form, ['name' => 'Acme', 'domain' => '*.mail.test.fr'], $form)));

        $response = $this->post($form, ['name' => ' Acme ', 'domain' => ' @Acme.Mail.Test.fr '], $form);
        self::assertSame('/v1/app/organizations/1/settings?tab=members', $response->getHeaderLine('Location'), 'onglet Membres de ses paramètres, pour lui nommer un administrateur');
        self::assertSame('Organisation « Acme » créée : elle reçoit les mails de *@acme.mail.test.fr. Ajoutez-lui maintenant un administrateur.', $this->flash($response));
        self::assertSame('Une organisation s\'appelle déjà « Acme ».', $this->flash($this->post($form, ['name' => 'Acme', 'domain' => 'autre.mail.test.fr'], $form)));
        self::assertSame('Le domaine acme.mail.test.fr appartient déjà à une organisation.', $this->flash($this->post($form, ['name' => 'Globex', 'domain' => 'acme.mail.test.fr'], $form)));

        // Un autre domaine, hors du domaine de test.
        $page = '/v1/app/organizations/1';
        $settings = $page . '/settings';
        $flash = $this->flash($this->post($page . '/domains', ['domain' => 'fly.autredomaine.com'], $page));
        self::assertSame('Domaine fly.autredomaine.com ajouté : l\'organisation reçoit les mails de *@fly.autredomaine.com.', $flash);
        self::assertSame('Le domaine fly.autredomaine.com est déjà à cette organisation.', $this->flash($this->post($page . '/domains', ['domain' => 'fly.autredomaine.com'], $page)));

        // Sa page (ses mails, ses équipes), même sans en être membre ; ses paramètres à part.
        $body = $this->page($page);
        self::assertStringContainsString('<h1>Acme</h1>', $body);
        self::assertStringContainsString('<code>*@acme.mail.test.fr</code>, <code>*@fly.autredomaine.com</code>', $body);
        self::assertStringContainsString('href="' . $settings . '"', $body);
        self::assertStringNotContainsString("Supprimer l'organisation</button>", $body);
        self::assertStringNotContainsString('nav-section-head', $body, 'pas membre : pas de section dans la barre latérale');
        $body = $this->page($settings);
        self::assertStringContainsString('<h1>Paramètres</h1>', $body);
        self::assertStringContainsString('<code>*@fly.autredomaine.com</code>', $body);
        self::assertStringContainsString("Supprimer l'organisation</button>", $body);

        // Retrait : jamais le dernier domaine.
        self::assertStringContainsString('Domaine fly.autredomaine.com retiré', $this->flash($this->post($page . '/domains/delete', ['domain' => 'fly.autredomaine.com'], $page)));
        self::assertSame('Une organisation garde au moins un domaine : ajoutez-en un autre avant de retirer celui-ci.', $this->flash($this->post($page . '/domains/delete', ['domain' => 'acme.mail.test.fr'], $page)));
        self::assertSame('Ce domaine n\'est pas à cette organisation.', $this->flash($this->post($page . '/domains/delete', ['domain' => 'inconnu.test.fr'], $page)));

        // Administration › Organisations : toutes les organisations, même sans en être membre.
        $body = $this->page('/v1/app/organizations');
        self::assertStringContainsString('<a class="subject" href="/v1/app/organizations/1">Acme</a>', $body);
        self::assertStringContainsString('href="' . $settings . '"', $body);

        $response = $this->post($page . '/delete', [], $page);
        self::assertSame('/v1/app/organizations', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Organisation « Acme » supprimée', $this->flash($response));
        self::assertSame(404, $this->get($page)->getStatusCode());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_organization_domains'));
    }

    public function testOnlyASuperAdministratorCreatesDeletesAndGivesDomains(): void
    {
        $setup = $this->acme();
        $page = '/v1/app/organizations/' . $setup['acme'];

        // Administratrice de l'organisation : elle la gère, sans toucher à ses domaines ni la supprimer.
        $this->signIn('alice');
        $body = $this->page($page . '/settings');
        self::assertStringContainsString('<h2>Domaines</h2>', $body);
        self::assertStringNotContainsString('Ajouter un domaine', $body);
        self::assertStringNotContainsString("Supprimer l'organisation</button>", $body);
        self::assertSame(403, $this->get('/v1/app/organizations')->getStatusCode(), 'Administration › Organisations');
        foreach ([
            ['/v1/app/organizations', ['name' => 'Globex', 'domain' => 'globex.mail.test.fr']],
            [$page . '/domains', ['domain' => 'fly.autredomaine.com']],
            [$page . '/domains/delete', ['domain' => 'acme.mail.test.fr']],
            [$page . '/delete', []],
        ] as [$path, $form]) {
            self::assertSame(403, $this->post($path, $form)->getStatusCode(), $path);
        }
        self::assertSame(['acme.mail.test.fr'], $this->organizations->domains($setup['acme']));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_organizations'));
    }

    // ── Administrateur d'organisation : membres et équipes ───────────────────────────────────────

    public function testOrganizationAdministratorManagesMembersAndTeams(): void
    {
        $setup = $this->acme();
        $this->createUser('dan');
        $this->createUser('eve', status: 'pending');
        $page = '/v1/app/organizations/' . $setup['acme'];

        $settings = $page . '/settings';

        $this->signIn('alice');
        $body = $this->page($page);
        self::assertStringContainsString('<h1>Acme <span class="tag accent">administrateur</span></h1>', $body);
        self::assertStringContainsString('href="' . $settings . '"', $body);
        self::assertStringContainsString('Membre · Mon compte', $body, 'pas super administratrice');
        self::assertStringContainsString('<a class="subject" href="/v1/app/teams/' . $setup['qa'] . '">QA</a>', $this->page($page . '?tab=teams'));

        // Membres : par identifiant, parmi les comptes validés.
        self::assertStringContainsString('Aucun compte actif « inconnu »', $this->flash($this->post($page . '/members', ['username' => 'inconnu'], $page)));
        self::assertStringContainsString('Aucun compte actif « eve »', $this->flash($this->post($page . '/members', ['username' => 'eve'], $page)), 'inscription pas encore validée');
        self::assertSame('« dan » ajouté à l\'organisation : il peut rejoindre ses équipes.', $this->flash($this->post($page . '/members', ['username' => ' Dan ', 'role' => 'member'], $page)));
        self::assertSame('« dan » est déjà dans l\'organisation.', $this->flash($this->post($page . '/members', ['username' => 'dan'], $page)));
        self::assertSame('Rôle inconnu.', $this->flash($this->post($page . '/members', ['username' => 'zoe', 'role' => 'super'], $page)));
        $dan = (string) $this->scalar("SELECT id FROM mailpit_users WHERE username = 'dan'");

        self::assertSame('« dan » est maintenant administrateur de l\'organisation.', $this->flash($this->post($page . '/members/role', ['user_id' => $dan, 'role' => 'admin'], $page)));
        self::assertSame('Rôle inchangé.', $this->flash($this->post($page . '/members/role', ['user_id' => $dan, 'role' => 'admin'], $page)));
        self::assertSame('« dan » est maintenant simple membre de l\'organisation. Les jetons qu\'il avait créés pour les listes qu\'il ne voit plus sont supprimés.', $this->flash($this->post($page . '/members/role', ['user_id' => $dan, 'role' => 'member'], $page)));
        self::assertSame('Ce compte n\'est pas dans l\'organisation.', $this->flash($this->post($page . '/members/role', ['user_id' => (string) $setup['users']['zoe'], 'role' => 'admin'], $page)));
        // Jamais soi-même : il reste toujours quelqu'un pour gérer l'organisation.
        $alice = (string) $setup['users']['alice'];
        self::assertSame('Vous ne pouvez pas changer votre propre rôle.', $this->flash($this->post($page . '/members/role', ['user_id' => $alice, 'role' => 'member'], $page)));
        self::assertSame('Vous ne pouvez pas vous retirer vous-même de l\'organisation.', $this->flash($this->post($page . '/members/delete', ['user_id' => $alice], $page)));

        // Retirer un membre le retire de ses équipes et de leurs listes.
        $this->teams->subscribe($setup['list'], $setup['users']['bob']);
        self::assertSame('« bob » retiré de l\'organisation, de ses équipes et de leurs listes. Les jetons qu\'il avait créés pour les listes qu\'il ne voit plus sont supprimés.', $this->flash($this->post($page . '/members/delete', ['user_id' => (string) $setup['users']['bob']], $page)));
        self::assertNull($this->teams->role($setup['qa'], $setup['users']['bob']));
        self::assertFalse($this->teams->isSubscribed($setup['list'], $setup['users']['bob']));

        // Équipes : un nom, et un préfixe qui ne recouvre celui d'aucune autre.
        self::assertStringContainsString('Préfixe invalide', $this->flash($this->post($page . '/teams', ['name' => 'Dev', 'prefix' => '.dev'], $page)));
        self::assertStringContainsString('Donnez un nom à l\'équipe', $this->flash($this->post($page . '/teams', ['name' => '', 'prefix' => 'dev-'], $page)));
        self::assertSame('Une équipe de cette organisation s\'appelle déjà « QA ».', $this->flash($this->post($page . '/teams', ['name' => 'QA', 'prefix' => 'autre-'], $page)));
        self::assertStringContainsString('Le préfixe « qa-mobile- » recouvre celui d\'une autre équipe', $this->flash($this->post($page . '/teams', ['name' => 'Mobile', 'prefix' => 'QA-Mobile-'], $page)));
        $response = $this->post($page . '/teams', ['name' => 'Dev', 'prefix' => 'Dev-*'], $page);
        self::assertMatchesRegularExpression('#^/v1/app/teams/\d+$#', $response->getHeaderLine('Location'));
        self::assertSame('Équipe « Dev » créée : les adresses dev-*@… lui sont réservées.', $this->flash($response));
        $dev = (int) $this->scalar("SELECT id FROM mailpit_teams WHERE name = 'Dev'");

        // Elle nomme les managers, et gère chaque équipe sans en être membre.
        $team = '/v1/app/teams/' . $dev;
        self::assertStringContainsString('<code>dev-*@acme.mail.test.fr</code>', $this->page($team));
        self::assertStringContainsString('<option value="manager">Manager</option>', $this->page($team . '?tab=members'));
        self::assertSame('« dan » est maintenant manager de l\'équipe.', $this->flash($this->post($team . '/members', ['user_id' => $dan, 'role' => 'manager'], $team)));
        self::assertSame('« dan » est maintenant simple membre de l\'équipe.', $this->flash($this->post($team . '/members/role', ['user_id' => $dan, 'role' => 'member'], $team)));
        self::assertStringContainsString('Ce compte n\'est pas dans l\'organisation', $this->flash($this->post($team . '/members', ['user_id' => (string) $setup['users']['zoe']], $team)));

        $response = $this->post($team . '/delete', [], $team);
        self::assertSame($page . '?tab=teams', $response->getHeaderLine('Location'));
        self::assertStringContainsString('Équipe « Dev » supprimée', $this->flash($response));
    }

    public function testOrganizationSettingsAreSplitIntoTabs(): void
    {
        $setup = $this->acme();
        $page = '/v1/app/organizations/' . $setup['acme'];
        $settings = $page . '/settings';
        $qa = '/v1/app/teams/' . $setup['qa'];

        $this->signIn('alice');
        // Domaines, l'onglet par défaut : ni les membres, ni les équipes.
        $body = $this->page($settings);
        self::assertStringContainsString('<nav class="tabs" aria-label="Sections des paramètres">', $body);
        foreach ([[$settings, 'Domaines', 1, true], [$settings . '?tab=members', 'Membres', 4, false], [$settings . '?tab=teams', 'Équipes', 1, false]] as [$href, $label, $count, $active]) {
            self::assertMatchesRegularExpression('#' . preg_quote(sprintf('<a href="%s" %s>', $href, $active ? 'class="active" aria-current="page"' : ''), '#') . '<svg[^>]*>.*?</svg>' . preg_quote(sprintf('%s <span class="count">%d</span></a>', $label, $count), '#') . '#', $body, $label);
        }
        self::assertStringContainsString('<h2>Domaines</h2>', $body);
        self::assertStringContainsString('<code>acme.mail.test.fr</code>', $body);
        self::assertStringNotContainsString('<h2>Membres</h2>', $body);
        self::assertStringNotContainsString('<h2>Équipes</h2>', $body);
        self::assertStringContainsString('<a href="' . $settings . '" class="nav-item nav-secondary active" aria-current="page">', $body);

        // Membres : le formulaire d'ajout et les comptes, rien d'autre.
        $body = $this->page($settings . '?tab=members');
        self::assertStringContainsString('<h2>Membres</h2>', $body);
        self::assertStringContainsString('<label for="username">Ajouter un compte</label>', $body);
        self::assertStringContainsString('<span>carol </span>', $body);
        self::assertStringNotContainsString('<h2>Domaines</h2>', $body);
        self::assertStringNotContainsString('<h2>Équipes</h2>', $body);
        self::assertStringContainsString('<a href="' . $settings . '" class="nav-item nav-secondary active" aria-current="page">', $body, 'la barre latérale ignore l\'onglet');

        // Équipes : la création, et le lien « Renommer » de chacune vers ses paramètres.
        $body = $this->page($settings . '?tab=teams');
        self::assertStringContainsString('<h2>Équipes</h2>', $body);
        self::assertStringContainsString('<label for="team-name">Nouvelle équipe</label>', $body);
        self::assertStringContainsString('<a class="subject" href="' . $qa . '">QA</a>', $body);
        self::assertMatchesRegularExpression('#<a class="button secondary small" href="' . preg_quote($qa, '#') . '\?tab=settings" aria-label="Renommer l&\#039;équipe « QA »"><svg[^>]*>.*?</svg>Renommer</a>#', $body);
        self::assertStringNotContainsString('<h2>Membres</h2>', $body);

        // Un onglet inconnu : les domaines.
        self::assertStringContainsString('<h2>Domaines</h2>', $this->page($settings . '?tab=inconnu'));

        // Chaque formulaire ramène à son onglet.
        $zoe = (string) $setup['users']['zoe'];
        self::assertSame($settings . '?tab=members', $this->post($page . '/members', ['username' => 'zoe'], $settings)->getHeaderLine('Location'));
        self::assertSame($settings . '?tab=members', $this->post($page . '/members/role', ['user_id' => $zoe, 'role' => 'admin'], $settings)->getHeaderLine('Location'));
        self::assertSame($settings . '?tab=members', $this->post($page . '/members/delete', ['user_id' => $zoe], $settings)->getHeaderLine('Location'));
        $response = $this->post($page . '/teams', ['name' => 'QA', 'prefix' => 'autre-'], $settings);
        self::assertSame($settings . '?tab=teams', $response->getHeaderLine('Location'));
        self::assertSame('Une équipe de cette organisation s\'appelle déjà « QA ».', $this->flash($response));

        $this->signIn('root');
        self::assertSame($settings, $this->post($page . '/domains', ['domain' => 'fly.autredomaine.com'], $settings)->getHeaderLine('Location'));
        self::assertSame($settings, $this->post($page . '/domains/delete', ['domain' => 'fly.autredomaine.com'], $settings)->getHeaderLine('Location'));
    }

    public function testOrganizationAdministratorsRenameTeams(): void
    {
        $setup = $this->acme();
        $page = '/v1/app/organizations/' . $setup['acme'];
        $team = '/v1/app/teams/' . $setup['qa'];
        $settings = $team . '?tab=settings';

        // Administratrice de l'organisation : un onglet Paramètres sur la page de l'équipe.
        $this->signIn('alice');
        self::assertStringContainsString('<a href="' . $settings . '" >', $this->page($team));
        $body = $this->page($settings);
        self::assertStringContainsString('<a href="' . $settings . '" class="active" aria-current="page">', $body);
        self::assertStringContainsString('<form method="post" action="' . $team . '/rename" class="row">', $body);
        self::assertStringContainsString('<input type="text" id="team-name" name="name" maxlength="100" value="QA" required', $body);
        self::assertStringContainsString('<dt>Préfixe</dt><dd><code>qa-</code></dd>', $body);

        $response = $this->post($team . '/rename', ['name' => "  Qualité\tlogicielle "], $team);
        self::assertSame($settings, $response->getHeaderLine('Location'));
        self::assertSame('Équipe « QA » renommée « Qualité logicielle ».', $this->flash($response));
        self::assertSame('Qualité logicielle', $this->teams->find($setup['qa'])['name'] ?? null);
        self::assertSame('qa-', $this->teams->find($setup['qa'])['prefix'] ?? null, 'le préfixe ne change pas');

        // Le nouveau nom partout : titre, barre latérale, fil d'Ariane, page et paramètres de l'organisation.
        $body = $this->page($team);
        self::assertStringContainsString('<h1>Qualité logicielle</h1>', $body);
        self::assertStringContainsString('<a href="' . $team . '" class="nav-item active" aria-current="page"><svg', $body);
        self::assertStringContainsString('<span class="nav-text">Qualité logicielle</span>', $body);
        self::assertStringContainsString('<span class="crumb-current" aria-current="page">Qualité logicielle</span>', $body);
        self::assertStringContainsString('<a class="subject" href="' . $team . '">Qualité logicielle</a>', $this->page($page . '?tab=teams'));
        self::assertStringContainsString('<a class="subject" href="' . $team . '">Qualité logicielle</a>', $this->page($page . '/settings?tab=teams'));
        self::assertSame(['marc', 'bob', 'carol'], array_column($this->teams->members($setup['qa']), 'username'), 'ses membres restent');
        self::assertSame(['Inscriptions'], array_column($this->teams->lists($setup['qa'], $setup['users']['alice']), 'name'), 'ses listes aussi');

        // Erreurs : nom vide ou trop long, nom d'une autre équipe (casse et accents ignorés), nom inchangé.
        $this->teams->create($setup['acme'], 'Dév', 'dev-');
        self::assertSame('Donnez un nom à l\'équipe (100 caractères au maximum).', $this->flash($this->post($team . '/rename', ['name' => '   '], $team)));
        self::assertSame('Donnez un nom à l\'équipe (100 caractères au maximum).', $this->flash($this->post($team . '/rename', ['name' => str_repeat('a', 101)], $team)));
        self::assertSame('Donnez un nom à l\'équipe (100 caractères au maximum).', $this->flash($this->post($team . '/rename', [], $team)));
        self::assertSame('Une équipe de cette organisation s\'appelle déjà « dév ».', $this->flash($this->post($team . '/rename', ['name' => 'dév'], $team)));
        self::assertSame('Une équipe de cette organisation s\'appelle déjà « DEV ».', $this->flash($this->post($team . '/rename', ['name' => 'DEV'], $team)));
        self::assertSame('Nom inchangé.', $this->flash($this->post($team . '/rename', ['name' => 'Qualité logicielle'], $team)));
        self::assertSame('Équipe « Qualité logicielle » renommée « qualité logicielle ».', $this->flash($this->post($team . '/rename', ['name' => 'qualité logicielle'], $team)));

        // Super administrateur, même sans être membre de l'organisation.
        $this->signIn('root');
        self::assertStringContainsString('<a href="' . $settings . '" class="active" aria-current="page">', $this->page($settings));
        self::assertSame('Équipe « qualité logicielle » renommée « QA ».', $this->flash($this->post($team . '/rename', ['name' => 'QA'], $team)));

        // Manager et membre de l'équipe : ni onglet, ni renommage (l'onglet demandé mène aux mails).
        foreach (['marc', 'bob'] as $username) {
            $this->signIn($username);
            $body = $this->page($settings);
            self::assertStringNotContainsString('?tab=settings', $body, $username);
            self::assertStringNotContainsString('/rename', $body, $username);
            self::assertStringContainsString('<a href="' . $team . '" class="active" aria-current="page">', $body, $username . ' : onglet Mails');
            self::assertSame(403, $this->post($team . '/rename', ['name' => 'Piratée'], $team)->getStatusCode(), $username);
        }

        // Hors de l'organisation : l'équipe n'existe pas.
        $this->signIn('zoe');
        self::assertSame(404, $this->post($team . '/rename', ['name' => 'Piratée'])->getStatusCode());
        self::assertSame(404, $this->post('/v1/app/teams/999/rename', ['name' => 'Piratée'])->getStatusCode());
        self::assertSame('QA', $this->teams->find($setup['qa'])['name'] ?? null);
    }

    public function testOrganizationPagesAreClosedToOtherAccounts(): void
    {
        $setup = $this->acme();
        $page = '/v1/app/organizations/' . $setup['acme'];

        // Simple membre de l'organisation : il voit sa page, mais ses paramètres sont réservés à ses administrateurs.
        $this->signIn('bob');
        $response = $this->get($page . '/settings');
        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('Page réservée aux administrateurs de l&#039;organisation.', (string) $response->getBody());
        self::assertSame(403, $this->post($page . '/members', ['username' => 'zoe'])->getStatusCode());
        self::assertSame(403, $this->post($page . '/teams', ['name' => 'Dev', 'prefix' => 'dev-'])->getStatusCode());
        self::assertSame(403, $this->get('/v1/app/organizations')->getStatusCode(), 'Administration › Organisations');
        // Il ne voit que ses équipes : sur la page de l'organisation, comme dans la barre latérale.
        $dev = (int) $this->teams->create($setup['acme'], 'Dev', 'dev-');
        $body = $this->page($page . '?tab=teams');
        self::assertStringContainsString('<h1>Acme</h1>', $body);
        self::assertStringNotContainsString('href="' . $page . '/settings"', $body);
        self::assertStringContainsString('<a class="subject" href="/v1/app/teams/' . $setup['qa'] . '">QA</a>', $body);
        self::assertStringContainsString('<a href="/v1/app/teams/' . $setup['qa'] . '" class="nav-item">', $body);
        self::assertStringNotContainsString('/v1/app/teams/' . $dev . '"', $body);
        self::assertSame(404, $this->get('/v1/app/teams/' . $dev)->getStatusCode());

        // Hors de l'organisation : elle n'existe pas, ni ses équipes, ni leurs listes.
        $this->signIn('zoe');
        self::assertStringContainsString("Vous n'êtes dans aucune organisation.", $this->page('/v1/app'));
        self::assertSame(403, $this->get('/v1/app/organizations')->getStatusCode());
        foreach ([$page, $page . '/settings', $page . '/messages/m1', '/v1/app/teams/' . $setup['qa'], '/v1/app/teams/' . $setup['qa'] . '/messages/m1', '/v1/app/lists/' . $setup['list'], '/v1/app/lists/' . $setup['list'] . '/messages/m1', '/v1/app/organizations/999', '/v1/app/teams/999', '/v1/app/lists/999'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
        self::assertSame(404, $this->post($page . '/members', ['username' => 'zoe'])->getStatusCode());
        self::assertSame(404, $this->post('/v1/app/lists/' . $setup['list'] . '/subscribe')->getStatusCode());
        self::assertSame(404, $this->post('/v1/app/lists/' . $setup['list'] . '/tokens', ['name' => 'Jeton'])->getStatusCode());
        self::assertNull($this->organizations->role($setup['acme'], $setup['users']['zoe']));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_tokens'));

        // Sans session : la connexion.
        $this->browser();
        self::assertSame('/v1/app/signin', $this->get('/v1/app/organizations')->getHeaderLine('Location'));
    }

    // ── Manager d'équipe : membres et listes ─────────────────────────────────────────────────────

    public function testTeamManagerManagesMembersAndLists(): void
    {
        $setup = $this->acme();
        $dan = (string) $this->createUser('dan');
        $this->organizations->addMember($setup['acme'], (int) $dan, 'member');
        $team = '/v1/app/teams/' . $setup['qa'];

        $this->signIn('marc');
        $body = $this->page($team);
        self::assertStringContainsString('<h1>QA</h1>', $body);
        self::assertStringContainsString('<code>qa-*@acme.mail.test.fr</code>', $body);
        self::assertStringNotContainsString("Supprimer l'équipe</button>", $body);
        $body = $this->page($team . '?tab=members');
        self::assertStringContainsString('<option value="' . $dan . '">dan</option>', $body, 'comptes de l\'organisation hors de l\'équipe');
        self::assertStringContainsString('>alice</option>', $body, 'l\'administratrice de l\'organisation en est aussi membre');
        self::assertStringNotContainsString('<option value="manager">', $body, 'seul un administrateur de l\'organisation nomme un manager');

        // Membres : de simples membres seulement.
        self::assertSame('« dan » ajouté à l\'équipe : il peut s\'abonner à ses listes.', $this->flash($this->post($team . '/members', ['user_id' => $dan], $team)));
        self::assertSame('« dan » est déjà dans l\'équipe.', $this->flash($this->post($team . '/members', ['user_id' => $dan], $team)));
        self::assertSame('Seul un administrateur de l\'organisation nomme un manager.', $this->flash($this->post($team . '/members', ['user_id' => (string) $setup['users']['alice'], 'role' => 'manager'], $team)));
        self::assertSame(403, $this->post($team . '/members/role', ['user_id' => $dan, 'role' => 'manager'], $team)->getStatusCode());
        self::assertSame('Seul un administrateur de l\'organisation retire un manager.', $this->flash($this->post($team . '/members/delete', ['user_id' => (string) $setup['users']['marc']], $team)));
        self::assertSame(403, $this->post($team . '/delete', [], $team)->getStatusCode());
        self::assertSame('« dan » retiré de l\'équipe et de ses listes. Les jetons qu\'il avait créés pour les listes qu\'il ne voit plus sont supprimés.', $this->flash($this->post($team . '/members/delete', ['user_id' => $dan], $team)));
        self::assertSame('Ce compte n\'est pas dans l\'équipe.', $this->flash($this->post($team . '/members/delete', ['user_id' => $dan], $team)));

        // Listes : un nom, puis des adresses et des motifs dans l'espace de l'équipe seulement.
        self::assertSame('Une liste de cette équipe s\'appelle déjà « Inscriptions ».', $this->flash($this->post($team . '/lists', ['name' => 'Inscriptions'], $team)));
        $response = $this->post($team . '/lists', ['name' => ' Factures '], $team);
        self::assertMatchesRegularExpression('#^/v1/app/lists/\d+\?tab=addresses$#', $response->getHeaderLine('Location'), 'onglet Adresses : son formulaire');
        self::assertSame('Liste « Factures » créée. Ajoutez-lui maintenant des adresses.', $this->flash($response));
        $list = strtok($response->getHeaderLine('Location'), '?');
        self::assertStringContainsString('Ajouter une adresse ou un motif', $this->page($list . '?tab=addresses'));

        self::assertSame('Adresse qa-facture@acme.mail.test.fr ajoutée à la liste.', $this->flash($this->post($list . '/addresses', ['address' => ' QA-Facture@Acme.Mail.Test.fr '], $list)));
        self::assertSame('L\'adresse qa-facture@acme.mail.test.fr est déjà dans la liste.', $this->flash($this->post($list . '/addresses', ['address' => 'qa-facture@acme.mail.test.fr'], $list)));
        self::assertSame('Motif qa-facture-*@acme.mail.test.fr ajouté à la liste.', $this->flash($this->post($list . '/addresses', ['address' => 'qa-facture-**@acme.mail.test.fr'], $list)));
        self::assertSame('Adresse e-mail invalide.', $this->flash($this->post($list . '/addresses', ['address' => 'pas-une-adresse'], $list)));
        self::assertStringContainsString('Motif invalide', $this->flash($this->post($list . '/addresses', ['address' => 'qa-x@*.test.fr'], $list)));
        self::assertSame('Motif invalide (un seul joker « * », avant le @).', $this->flash($this->post($list . '/addresses', ['address' => 'qa-*-facture-*@acme.mail.test.fr'], $list)));
        foreach ([
            'dev-1@acme.mail.test.fr'  => 'L\'adresse dev-1@acme.mail.test.fr est hors de l\'espace de l\'équipe : attendu sous la forme qa-*@acme.mail.test.fr.',
            'qa-1@mail.test.fr'        => 'L\'adresse qa-1@mail.test.fr est hors de l\'espace de l\'équipe : attendu sous la forme qa-*@acme.mail.test.fr.',
            '*@acme.mail.test.fr'      => 'Le motif *@acme.mail.test.fr est hors de l\'espace de l\'équipe : attendu sous la forme qa-*@acme.mail.test.fr.',
            'q*@acme.mail.test.fr'     => 'Le motif q*@acme.mail.test.fr est hors de l\'espace de l\'équipe : attendu sous la forme qa-*@acme.mail.test.fr.',
        ] as $address => $message) {
            self::assertSame($message, $this->flash($this->post($list . '/addresses', ['address' => $address], $list)));
        }

        $body = $this->page($list . '?tab=addresses');
        self::assertStringContainsString('<h1>', $body);
        self::assertStringContainsString('<code>qa-facture-*@acme.mail.test.fr</code>', $body);
        self::assertStringContainsString('<span class="tag accent" title="Toutes les adresses qui correspondent à ce motif">motif</span>', $body);
        self::assertSame('Motif qa-facture-*@acme.mail.test.fr retiré de la liste.', $this->flash($this->post($list . '/addresses/delete', ['address' => 'qa-facture-*@acme.mail.test.fr'], $list)));
        self::assertSame('L\'adresse qa-inconnue@acme.mail.test.fr n\'est pas dans la liste.', $this->flash($this->post($list . '/addresses/delete', ['address' => 'qa-inconnue@acme.mail.test.fr'], $list)));

        $response = $this->post($list . '/delete', [], $list);
        self::assertSame($team . '?tab=lists', $response->getHeaderLine('Location'));
        self::assertSame('Liste « Factures » supprimée, avec ses jetons (les mails restent).', $this->flash($response));

        // Un simple membre voit l'équipe et ses listes, sans rien y gérer.
        $this->signIn('bob');
        self::assertStringNotContainsString('Nouvelle liste', $this->page($team . '?tab=lists'));
        $body = $this->page($team . '?tab=members');
        self::assertStringNotContainsString('Ajouter un membre', $body);
        self::assertStringNotContainsString('>Retirer</button>', $body);
        $inscriptions = '/v1/app/lists/' . $setup['list'];
        self::assertStringNotContainsString('Ajouter une adresse ou un motif', $this->page($inscriptions . '?tab=addresses'));
        foreach ([
            [$team . '/lists', ['name' => 'Autre']],
            [$team . '/members', ['user_id' => $dan]],
            [$team . '/members/delete', ['user_id' => (string) $setup['users']['carol']]],
            [$inscriptions . '/addresses', ['address' => 'qa-1@acme.mail.test.fr']],
            [$inscriptions . '/addresses/delete', ['address' => 'qa-inscription@acme.mail.test.fr']],
            [$inscriptions . '/delete', []],
        ] as [$path, $form]) {
            self::assertSame(403, $this->post($path, $form)->getStatusCode(), $path);
        }
        self::assertCount(2, $this->teams->listAddresses($setup['list']));
    }

    // ── Qui voit quels mails ─────────────────────────────────────────────────────────────────────

    public function testEachRoleSeesItsOwnShareOfTheMails(): void
    {
        $setup = $this->acme();
        $this->teams->create($setup['acme'], 'Dev', 'dev-');
        $this->organizations->create('Globex', 'globex.mail.test.fr');
        $this->postMessage(self::payload('m1', ['qa-inscription@acme.mail.test.fr']));
        $this->postMessage(self::payload('m2', ['qa-inscription-42@acme.mail.test.fr'], [['2', 5]]));
        $this->postPart('m2', '2', 'hello');
        $this->postMessage(self::payload('m3', ['qa-facture@acme.mail.test.fr']));
        $this->postMessage(self::payload('m4', ['dev-1@acme.mail.test.fr']));
        $this->postMessage(self::payload('m5', ['qa-inscription@globex.mail.test.fr']));
        $this->postMessage(self::payload('m6', ['qa-inscription@mail.test.fr']));

        // Super administrateur : tout.
        $this->signIn('root');
        self::assertSame(['Sujet m1', 'Sujet m2', 'Sujet m3', 'Sujet m4', 'Sujet m5', 'Sujet m6'], $this->subjects());

        // Administratrice de l'organisation : tous les mails de ses domaines.
        $this->signIn('alice');
        self::assertSame(['Sujet m1', 'Sujet m2', 'Sujet m3', 'Sujet m4'], $this->subjects());
        $body = $this->page('/v1/app/messages');
        self::assertStringContainsString('tous ceux que couvrent ces motifs', $body);
        self::assertStringContainsString('<code>*@acme.mail.test.fr</code>', $body);
        self::assertStringContainsString('value="dev-1@acme.mail.test.fr"', $body, 'filtre : les adresses de ses domaines');
        self::assertStringNotContainsString('value="qa-inscription@globex.mail.test.fr"', $body);
        self::assertSame(['Sujet m4'], $this->subjects('?address[]=dev-1@acme.mail.test.fr'));
        self::assertSame([], $this->subjects('?address[]=qa-inscription@globex.mail.test.fr'));
        self::assertSame(404, $this->get('/v1/app/messages/m5')->getStatusCode());

        // Manager : tout le préfixe de son équipe, abonné ou non.
        $this->signIn('marc');
        self::assertSame(['Sujet m1', 'Sujet m2', 'Sujet m3'], $this->subjects());
        self::assertSame(200, $this->get('/v1/app/messages/m3')->getStatusCode());
        self::assertSame(404, $this->get('/v1/app/messages/m4')->getStatusCode(), 'autre équipe');
        self::assertSame(404, $this->get('/v1/app/messages/m6')->getStatusCode(), 'même adresse, hors du domaine de l\'organisation');

        // Membre : rien avant de s'abonner, puis les mails de la liste (adresse et motif).
        $bob = $this->signIn('bob');
        self::assertSame([], $this->subjects());
        self::assertStringContainsString('abonnez-vous à une liste', $this->page('/v1/app/messages'));
        $list = '/v1/app/lists/' . $setup['list'];
        self::assertStringContainsString("S'abonner</button>", $this->page($list));
        self::assertSame('Vous êtes abonné à « Inscriptions » : ses mails sont ci-dessous, et sur la page de l\'équipe.', $this->flash($this->post($list . '/subscribe', [], $list)));
        self::assertSame('Vous êtes déjà abonné à « Inscriptions ».', $this->flash($this->post($list . '/subscribe', [], $list)));
        self::assertStringContainsString('<span class="tag ok">abonné</span>', $this->page($list));
        self::assertStringContainsString('<span class="tag ok">abonné</span>', $this->page('/v1/app/teams/' . $setup['qa'] . '?tab=lists'));

        self::assertSame(['Sujet m1', 'Sujet m2'], $this->subjects());
        $body = $this->page('/v1/app/messages');
        self::assertStringContainsString('value="qa-inscription-42@acme.mail.test.fr"', $body, 'adresse couverte par le motif de la liste');
        self::assertStringNotContainsString('value="qa-facture@acme.mail.test.fr"', $body);
        self::assertSame(['Sujet m2'], $this->subjects('?address[]=qa-inscription-42@acme.mail.test.fr'));
        self::assertSame([], $this->subjects('?address[]=qa-facture@acme.mail.test.fr'));
        self::assertSame(200, $this->get('/v1/app/messages/m2')->getStatusCode());
        self::assertSame('hello', (string) $this->get('/v1/app/messages/m2/parts/2')->getBody());
        self::assertSame(404, $this->get('/v1/app/messages/m3')->getStatusCode(), 'même équipe, autre liste');
        // Suppression : seulement ce qu'il voit.
        self::assertSame('1 mail supprimé.', $this->flash($this->post('/v1/app/messages/delete', ['ids' => ['m1', 'm3', 'm4']], '/v1/app/messages')));
        self::assertSame(5, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_messages'));

        // Carol, membre de la même équipe, n'est pas abonnée.
        $this->signIn('carol');
        self::assertSame([], $this->subjects());

        // Désabonné, ou retiré de l'équipe : plus rien.
        $this->browser($bob);
        self::assertSame('Vous n\'êtes plus abonné à « Inscriptions ».', $this->flash($this->post($list . '/unsubscribe', [], $list)));
        self::assertSame('Vous n\'étiez pas abonné à « Inscriptions ».', $this->flash($this->post($list . '/unsubscribe', [], $list)));
        self::assertSame([], $this->subjects());
        $this->post($list . '/subscribe', [], $list);
        self::assertSame(['Sujet m2'], $this->subjects());
        $this->teams->removeMember($setup['qa'], $setup['users']['bob']);
        self::assertSame([], $this->subjects());
        self::assertSame(404, $this->get($list)->getStatusCode());
    }

    public function testOnlyTeamMembersSubscribe(): void
    {
        $setup = $this->acme();
        $list = '/v1/app/lists/' . $setup['list'];

        // L'administratrice de l'organisation gère la liste sans être membre de l'équipe.
        $this->signIn('alice');
        $body = $this->page($list);
        self::assertStringContainsString("Seuls les membres de l'équipe s'y abonnent.", $body);
        self::assertStringNotContainsString("S'abonner</button>", $body);
        self::assertStringContainsString('Ajouter une adresse ou un motif', $this->page($list . '?tab=addresses'));
        self::assertSame('Seuls les membres de l\'équipe s\'abonnent à ses listes.', $this->flash($this->post($list . '/subscribe', [], $list)));
        self::assertSame([], $this->teams->subscribers($setup['list']));
    }

    public function testAccountOutsideEveryOrganizationSeesNoMail(): void
    {
        $this->acme();
        $this->postMessage(self::payload('m1', ['qa-inscription@acme.mail.test.fr']));
        $this->postMessage(self::payload('m2', ['zoe@mail.test.fr']));

        // Les adresses ne se réservent plus : sans organisation, aucun mail, pas même « le sien ».
        $this->signIn('zoe');
        self::assertSame([], $this->subjects());
        $body = $this->page('/v1/app/messages');
        self::assertStringContainsString("Aucun mail à afficher pour l'instant", $body);
        self::assertStringNotContainsString('>Adresses</a>', $body);
        self::assertSame(404, $this->get('/v1/app/messages/m2')->getStatusCode());
        self::assertSame(404, $this->get('/v1/app/addresses')->getStatusCode());
        self::assertStringContainsString("Vous n'êtes dans aucune organisation.", $this->page('/v1/app'));
    }

    // ── Jetons de liste ──────────────────────────────────────────────────────────────────────────

    public function testTeamMemberCreatesATokenForAList(): void
    {
        $setup = $this->acme();
        $this->postMessage(self::payload('m1', ['qa-inscription@acme.mail.test.fr']));
        $this->postMessage(self::payload('m2', ['qa-inscription-42@acme.mail.test.fr']));
        $this->postMessage(self::payload('m3', ['qa-facture@acme.mail.test.fr']));
        $list = '/v1/app/lists/' . $setup['list'];

        $bob = $this->signIn('bob');
        self::assertStringContainsString('Donnez un nom au jeton', $this->flash($this->post($list . '/tokens', ['name' => ' '], $list)));
        $tokens = $list . '?tab=tokens';
        $response = $this->post($list . '/tokens', ['name' => 'Tests de bout en bout'], $list);
        self::assertSame($tokens, $response->getHeaderLine('Location'));

        // Le jeton est affiché une seule fois, avec un exemple en https://.
        $body = $this->page($tokens);
        self::assertStringContainsString('Jeton « Tests de bout en bout » créé : il voit les mails des adresses de cette liste.', html_entity_decode($body, ENT_QUOTES));
        self::assertSame(1, preg_match('#<code class="code secret" data-copy-source>(mpt_[0-9a-f]{48})</code>#', $body, $match));
        $token = $match[1];
        self::assertStringContainsString("curl -s -H 'Authorization: Bearer $token' 'https://api.test/v1/messages?address=qa-inscription-essai@acme.mail.test.fr&amp;limit=5'", $body);
        $body = $this->page($tokens);
        self::assertStringNotContainsString($token, $body);
        self::assertStringContainsString('<code>' . substr($token, 0, 12) . '…</code>', $body);
        self::assertMatchesRegularExpression('#<td>bob\s*<span class="tag">vous</span></td>#', $body);
        self::assertSame([$setup['list'], $setup['users']['bob']], [
            (int) $this->scalar('SELECT list_id FROM mailpit_tokens'),
            (int) $this->scalar('SELECT created_by FROM mailpit_tokens'),
        ]);

        // Par l'API : les mails des adresses de la liste, rien d'autre.
        $api = fn (string $method, string $path) => $this->request($method, $path, ['Authorization' => 'Bearer ' . $token], ip: self::OTHER_IP);
        $data = self::json($api('GET', '/v1/messages'));
        self::assertEqualsCanonicalizing(['m1', 'm2'], array_column($data['messages'], 'id'));
        self::assertSame(['m2'], array_column(self::json($api('GET', '/v1/messages?address=qa-inscription-42@acme.mail.test.fr'))['messages'], 'id'));
        self::assertSame(403, $api('GET', '/v1/messages?address=qa-facture@acme.mail.test.fr')->getStatusCode());
        self::assertSame(404, $api('GET', '/v1/messages/m3')->getStatusCode());
        self::assertSame(200, $api('GET', '/v1/messages/m2')->getStatusCode());
        self::assertSame(
            [['address' => 'qa-inscription-*@acme.mail.test.fr', 'messages' => 1, 'pattern' => true], ['address' => 'qa-inscription@acme.mail.test.fr', 'messages' => 1, 'pattern' => false]],
            self::json($api('GET', '/v1/addresses'))['addresses'],
        );
        // Le jeton suit la liste : une adresse ajoutée par le manager vaut dès l'appel suivant.
        $this->teams->addListAddress($setup['list'], 'qa-facture@acme.mail.test.fr');
        self::assertSame(200, $api('GET', '/v1/messages/m3')->getStatusCode());
        $this->teams->removeListAddress($setup['list'], 'qa-facture@acme.mail.test.fr');
        self::assertSame(404, $api('GET', '/v1/messages/m3')->getStatusCode());
        self::assertSame(200, $api('DELETE', '/v1/messages/m1')->getStatusCode());
        self::assertSame(404, $api('DELETE', '/v1/messages/m3')->getStatusCode(), 'hors de la liste');

        $tokenId = (int) $this->scalar('SELECT id FROM mailpit_tokens');
        $delete = sprintf('%s/tokens/%d/delete', $list, $tokenId);

        // Une autre membre le voit dans la liste, sans pouvoir le supprimer.
        $this->signIn('carol');
        $body = $this->page($tokens);
        self::assertStringContainsString('Tests de bout en bout', $body);
        self::assertStringNotContainsString('action="' . $delete . '"', $body);
        self::assertSame(403, $this->post($delete, [], $list)->getStatusCode());

        // Le super administrateur le voit sur la page de sa liste : il n'y a pas d'autre page des jetons,
        // ni moyen de lui donner une adresse hors de la liste.
        $this->signIn('root');
        self::assertStringContainsString('Tests de bout en bout', $this->page($tokens));
        self::assertSame(404, $this->get('/v1/app/tokens')->getStatusCode());
        self::assertSame(404, $this->get('/v1/app/tokens/' . $tokenId)->getStatusCode());
        self::assertSame(404, $this->post(sprintf('/v1/app/tokens/%d/addresses', $tokenId), ['address' => '*@acme.mail.test.fr'])->getStatusCode(), 'pas d\'adresse hors de la liste');
        self::assertSame(404, $this->post(sprintf('/v1/app/lists/%d/tokens/999/delete', $setup['list']))->getStatusCode());
        self::assertSame(200, $api('GET', '/v1/messages')->getStatusCode());

        // Son créateur le supprime (le manager le pourrait aussi) : l'API le refuse aussitôt.
        $this->browser($bob);
        self::assertSame('Jeton « Tests de bout en bout » supprimé.', $this->flash($this->post($delete, [], $list)));
        self::assertSame(401, $api('GET', '/v1/messages')->getStatusCode());

        $this->post($list . '/tokens', ['name' => 'Autre'], $list);
        $this->signIn('marc');
        $delete = sprintf('%s/tokens/%d/delete', $list, (int) $this->scalar('SELECT id FROM mailpit_tokens'));
        self::assertStringContainsString('action="' . $delete . '"', $this->page($tokens));
        self::assertSame('Jeton « Autre » supprimé.', $this->flash($this->post($delete, [], $list)));
    }

    public function testATokenFollowsItsCreator(): void
    {
        $setup = $this->acme();
        $this->createUser('chef', 'admin');
        $this->teams->addMember($setup['qa'], $setup['users']['alice'], 'member');
        $list = '/v1/app/lists/' . $setup['list'];
        $team = '/v1/app/teams/' . $setup['qa'];
        $organization = '/v1/app/organizations/' . $setup['acme'];

        // bob et carol (membres de QA), alice (administratrice d'Acme, membre de QA) et root (super
        // administrateur, hors de l'équipe) créent chacun un jeton pour la liste.
        $tokens = [];
        foreach (['bob', 'carol', 'alice', 'root'] as $username) {
            $this->signIn($username);
            $this->post($list . '/tokens', ['name' => 'Jeton de ' . $username], $list);
            self::assertSame(1, preg_match('#data-copy-source>(mpt_[0-9a-f]{48})</code>#', $this->page($list), $match), $username);
            $tokens[$username] = $match[1];
        }
        // Comptes dont le jeton est encore accepté par l'API ; les autres reçoivent 401.
        $alive = function () use ($tokens): array {
            $alive = [];
            foreach ($tokens as $username => $token) {
                $status = $this->request('GET', '/v1/messages', ['Authorization' => 'Bearer ' . $token], ip: self::OTHER_IP)->getStatusCode();
                if ($status === 200) {
                    $alive[] = $username;
                } else {
                    self::assertSame(401, $status, $username);
                }
            }

            return $alive;
        };
        self::assertSame(['bob', 'carol', 'alice', 'root'], $alive());

        // Retiré de l'équipe par son manager : le jeton de bob est supprimé, l'API le refuse aussitôt.
        $this->signIn('marc');
        self::assertSame(
            '« bob » retiré de l\'équipe et de ses listes. Les jetons qu\'il avait créés pour les listes qu\'il ne voit plus sont supprimés.',
            $this->flash($this->post($team . '/members/delete', ['user_id' => (string) $setup['users']['bob']], $team)),
        );
        self::assertSame(['carol', 'alice', 'root'], $alive());
        self::assertStringNotContainsString('Jeton de bob', $this->page($list . '?tab=tokens'));

        // Retirée de l'équipe, alice la voit encore comme administratrice d'Acme : son jeton reste.
        $this->post($team . '/members/delete', ['user_id' => (string) $setup['users']['alice']], $team);
        self::assertNull($this->teams->role($setup['qa'], $setup['users']['alice']));
        self::assertSame(['carol', 'alice', 'root'], $alive());

        // Redevenue simple membre d'Acme, elle ne voit plus l'équipe : son jeton est supprimé.
        $this->signIn('root');
        $this->post($organization . '/members/role', ['user_id' => (string) $setup['users']['alice'], 'role' => 'member'], $organization);
        self::assertSame(['carol', 'root'], $alive());

        // Super administrateur redevenu membre, dans aucune équipe : son jeton est supprimé.
        $this->signIn('chef');
        $this->post(sprintf('/v1/app/users/%d/role', $setup['users']['root']), ['role' => 'member']);
        self::assertSame(['carol'], $alive());

        // Compte supprimé : ses jetons avec lui.
        $this->post(sprintf('/v1/app/users/%d/delete', $setup['users']['carol']));
        self::assertSame([], $alive());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM mailpit_tokens'));
    }
}
