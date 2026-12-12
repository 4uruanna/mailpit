<?php

declare(strict_types=1);

namespace App;

use App\Action\Api\DeleteAddressMessagesAction;
use App\Action\Api\DeleteMessageAction;
use App\Action\Api\ListAddressesAction;
use App\Action\Api\ListMessagesAction;
use App\Action\Api\ShowMessageAction;
use App\Action\CreateMessageAction;
use App\Action\Dashboard\AccountController;
use App\Action\Dashboard\HomeController;
use App\Action\Dashboard\ListsController;
use App\Action\Dashboard\MessagesController;
use App\Action\Dashboard\OrganizationsController;
use App\Action\Dashboard\SignInController;
use App\Action\Dashboard\SignUpController;
use App\Action\Dashboard\StatusController;
use App\Action\Dashboard\TeamsController;
use App\Action\Dashboard\UsersController;
use App\Action\HealthAction;
use App\Action\UploadPartAction;
use App\Auth\Access;
use App\Auth\LoginThrottle;
use App\Auth\ScopeResolver;
use App\Dashboard\ErrorPage;
use App\Dashboard\LatencyChart;
use App\Dashboard\Navigation;
use App\Dashboard\SecurityHeaders;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Http\ClientIpResolver;
use App\Http\ErrorHandler;
use App\Http\HttpsDetector;
use App\Http\IpMatcher;
use App\Http\SystemWaitClock;
use App\Http\WaitClock;
use App\Log\LogRotator;
use App\Middleware\ApiTokenMiddleware;
use App\Middleware\DashboardMiddleware;
use App\Middleware\ForceHttpsMiddleware;
use App\Middleware\IpFilterMiddleware;
use App\Middleware\MaintenanceMiddleware;
use App\Middleware\RequireAdminMiddleware;
use App\Middleware\RequireUserMiddleware;
use App\Middleware\TokenAuthMiddleware;
use App\Persistence\Database;
use App\Persistence\FileStore;
use App\Persistence\HealthRepository;
use App\Persistence\LoginAttemptRepository;
use App\Persistence\Maintenance;
use App\Persistence\MessageRepository;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\TokenRepository;
use App\Persistence\UserRepository;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Factory\AppFactory;
use Slim\Routing\RouteCollectorProxy;

/**
 * Construit l'application Slim à partir de la configuration.
 */
final class Kernel
{
    /**
     * @param WaitClock|null $clock horloge de GET /v1/messages?wait=… (les tests en passent une fausse)
     */
    public static function create(array $config, ?WaitClock $clock = null): App
    {
        $settings = Settings::fromArray($config);

        ini_set('display_errors', $settings->debug ? '1' : '0');
        ini_set('log_errors', '1');
        // Rotation du log (log_max_size, 10 Mo par défaut) avant toute écriture, puis error_log()
        // vers log_file. Un simple stat tant que le fichier est sous la limite, et une rotation
        // impossible n'empêche jamais la requête.
        new LogRotator($settings->logFile, $settings->logMaxSize)->start();

        $app = AppFactory::create();
        $app->setBasePath($settings->basePath);
        $responseFactory = $app->getResponseFactory();

        $database = new Database($settings->db);
        $messages = new MessageRepository($database);
        $tokens = new TokenRepository($database, $settings->tokenRateLimit);
        $users = new UserRepository($database);
        $organizations = new OrganizationRepository($database);
        $teams = new TeamRepository($database);
        $files = new FileStore($settings->storageDir);

        $ipResolver = new ClientIpResolver(new IpMatcher($settings->trustedProxies), $settings->proxyHeader);
        $relayIps = new IpMatcher($settings->allowedIps);
        $https = new HttpsDetector($ipResolver);

        // ── Relais : seul autorisé à envoyer des mails ───────────────────────────────────────
        // Filtre IP (403) puis jeton du relais (401), avant toute lecture du corps.
        $ipFilter = new IpFilterMiddleware($ipResolver, $relayIps, $responseFactory);
        $relayAuth = new TokenAuthMiddleware($settings->token, $responseFactory);

        $create = new CreateMessageAction(
            $messages,
            $files,
            $responseFactory,
            $settings->maxBodySize,
            $settings->maxPartSize,
            $settings->maxMessages,
            CreateMessageAction::postMaxSize(),
        );
        $upload = new UploadPartAction($messages, $files, $responseFactory, $settings->maxPartSize);
        $healthPings = new HealthRepository($database);
        $health = new HealthAction($healthPings, $responseFactory);
        // Nettoyage (mails trop anciens, au-delà de max_messages, fichiers orphelins) après les
        // requêtes acceptées du relais, au plus toutes les 15 minutes : aucune tâche planifiée.
        // Le ping de santé (toutes les 30 s) le déclenche aussi, même quand aucun mail n'arrive.
        $maintenance = new MaintenanceMiddleware(new Maintenance($messages, $files, $settings->maxAgeDays, $settings->maxMessages));

        // ── Développeurs : jetons créés dans le Dashboard ────────────────────────────────────
        $tokenAuth = new ApiTokenMiddleware($tokens, $responseFactory);
        // La lecture des mails (GET /v1/messages et /v1/messages/{id}) accepte aussi le jeton du relais
        // (tous les mails, depuis les IP autorisées).
        $listAuth = new ApiTokenMiddleware($tokens, $responseFactory, $settings->token, $ipResolver, $relayIps);

        $list = new ListMessagesAction($messages, $responseFactory, $clock ?? new SystemWaitClock());
        $show = new ShowMessageAction($messages, $responseFactory);
        $deleteMessage = new DeleteMessageAction($messages, $files, $responseFactory);
        $listAddresses = new ListAddressesAction($messages, $responseFactory);
        $deleteAddress = new DeleteAddressMessagesAction($messages, $files, $responseFactory);

        // ── Dashboard : super administrateurs, organisations, équipes et membres ─────────────
        $session = new Session($settings->basePath . '/v1/app', $settings->sessionLifetime);
        $timezone = new DateTimeZone($settings->timezone);
        // Barre latérale : les organisations du compte connecté et leurs équipes, relues à chaque page.
        $navigation = new Navigation($organizations, $teams);
        $view = new View(dirname(__DIR__) . '/templates', $settings->basePath, $timezone, $session, $responseFactory, $navigation);
        $signIn = new SignInController(new LoginThrottle($users, new LoginAttemptRepository($database)), $session, $view, $ipResolver);
        $signUp = new SignUpController($users, $session, $view, $ipResolver);
        $accountPage = new AccountController($users, $session, $view);
        $messagesPage = new MessagesController($messages, $files, new ScopeResolver($database), $session, $view);
        // Organisations (domaines), équipes (préfixes réservés) et listes de mails : chaque page vérifie
        // elle-même le rôle du compte dans l'organisation ou l'équipe concernée (voir Access).
        // Leurs pages montrent aussi leurs mails (MessagesController::mailbox()), et un mail ouvert depuis
        // elles garde leur chemin dans son fil d'Ariane (voir Context).
        $access = new Access($organizations, $teams);
        $organizationsPage = new OrganizationsController($organizations, $teams, $users, $access, $session, $view, $messagesPage);
        $teamsPage = new TeamsController($teams, $organizations, $access, $session, $view, $messagesPage);
        $listsPage = new ListsController($teams, $organizations, $tokens, $messages, $access, $session, $view, $https, $messagesPage);
        $homePage = new HomeController($navigation, $teams, $messagesPage, $view, $https, $settings->tokenRateLimit);
        $usersPage = new UsersController($users, $organizations, $session, $view);
        $statusPage = new StatusController($healthPings, $view, new LatencyChart($timezone));
        // Compte connecté et actif ; avec mot de passe provisoire, seulement « Mon compte » et la déconnexion.
        $requireUser = new RequireUserMiddleware($session, $users, $view);
        $requireUserProvisional = new RequireUserMiddleware($session, $users, $view, allowProvisionalPassword: true);

        //   POST   /v1/messages                     relais : le mail (JSON), puis nettoyage si c'est le moment
        //   POST   /v1/messages/{id}/part/{partId}  relais : le contenu d'une pièce jointe, puis nettoyage
        //   POST   /v1/health                       relais : ping de santé (toutes les 30 s), puis nettoyage
        //   GET    /v1/messages                     jeton : résumés des mails de ses adresses (?address, limit, offset, page,
        //                                           since ; wait : attend un mail complet, 60 s au plus)
        //   GET    /v1/messages/{id}                jeton : un mail complet (corps, en-têtes) de ses adresses
        //   DELETE /v1/messages/{id}                jeton : supprime un mail de ses adresses
        //   GET    /v1/addresses                    jeton : ses adresses
        //   DELETE /v1/addresses?address=…          jeton : supprime les mails d'une de ses adresses
        //   /v1/app/…                               Dashboard (session) ; erreurs en page HTML
        $app->group('/v1', function (RouteCollectorProxy $v1) use (
            $create, $upload, $health, $ipFilter, $relayAuth, $maintenance,
            $list, $show, $deleteMessage, $listAddresses, $deleteAddress, $tokenAuth, $listAuth,
            $session, $view, $signIn, $signUp, $accountPage, $messagesPage, $usersPage, $statusPage,
            $organizationsPage, $teamsPage, $listsPage, $homePage, $requireUser, $requireUserProvisional, $https,
        ): void {
            // Middlewares de route : le dernier ajouté s'exécute en premier (filtre IP, jeton, puis
            // la route ; le nettoyage a lieu une fois la réponse calculée).
            $v1->post('/messages', $create)->add($maintenance)->add($relayAuth)->add($ipFilter);
            $v1->post('/messages/{id}/part/{partId}', $upload)->add($maintenance)->add($relayAuth)->add($ipFilter);
            $v1->post('/health', $health)->add($maintenance)->add($relayAuth)->add($ipFilter);

            $v1->get('/messages', $list)->add($listAuth);
            // Sans contrainte sur {id}, comme DELETE : l'action vérifie l'ID (404 « mail inconnu »).
            // Une contrainte ferait répondre 405 au lieu de 404 pour un ID invalide (DELETE correspond).
            $v1->get('/messages/{id}', $show)->add($listAuth);
            $v1->delete('/messages/{id}', $deleteMessage)->add($tokenAuth);
            $v1->get('/addresses', $listAddresses)->add($tokenAuth);
            $v1->delete('/addresses', $deleteAddress)->add($tokenAuth);

            // Fichiers statiques du Dashboard (feuille de style, script, polices) : hors du groupe /app,
            // ils n'ouvrent ni ne prolongent de session. Seul dashboard.js est autorisé comme script par la CSP.
            $v1->get('/app/assets/{name}', static function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($view): ResponseInterface {
                if (!$view->hasAsset($args['name'])) {
                    throw new HttpNotFoundException($request);
                }
                $version = $request->getQueryParams()['v'] ?? null;

                return SecurityHeaders::apply($view->asset($args['name'], is_string($version) ? $version : null));
            });

            $v1->group('/app', function (RouteCollectorProxy $dashboard) use (
                $signIn, $signUp, $accountPage, $messagesPage, $usersPage, $statusPage,
                $organizationsPage, $teamsPage, $listsPage, $homePage, $requireUser, $requireUserProvisional,
            ): void {
                // Pages publiques : connexion et inscription (un compte inscrit attend la validation d'un administrateur).
                $dashboard->get('/signin', [$signIn, 'show']);
                $dashboard->post('/signin', [$signIn, 'submit']);
                $dashboard->get('/signup', [$signUp, 'show']);
                $dashboard->post('/signup', [$signUp, 'submit']);

                // Tout compte connecté, même avec un mot de passe provisoire (à changer dans « Mon compte »).
                $dashboard->group('', function (RouteCollectorProxy $account) use ($signIn, $accountPage): void {
                    $account->post('/signout', [$signIn, 'signOut']);
                    $account->get('/account', [$accountPage, 'show']);
                    $account->post('/account/password', [$accountPage, 'changePassword']);
                })->add($requireUserProvisional);

                // Tout compte connecté : hors super administrateurs, un compte ne voit que les mails que lui
                // donnent ses organisations, ses équipes et ses abonnements.
                $dashboard->group('', function (RouteCollectorProxy $user) use ($messagesPage, $organizationsPage, $teamsPage, $listsPage, $homePage): void {
                    $user->get('', [$homePage, 'index']);
                    $user->get('/docs', [$homePage, 'docs']);
                    $user->get('/docs/{chapter:[a-z-]+}', [$homePage, 'chapter']);
                    $user->get('/messages', [$messagesPage, 'index']);
                    $user->get('/messages/{id:[A-Za-z0-9_-]+}', [$messagesPage, 'show']);
                    $user->get('/messages/{id:[A-Za-z0-9_-]+}/html', [$messagesPage, 'html']);
                    $user->get('/messages/{id:[A-Za-z0-9_-]+}/parts/{partId:[0-9.]+}', [$messagesPage, 'download']);
                    $user->post('/messages/delete', [$messagesPage, 'deleteSelected']);
                    $user->post('/messages/{id:[A-Za-z0-9_-]+}/delete', [$messagesPage, 'deleteOne']);

                    // Organisations, équipes et listes : le rôle demandé par chaque action est vérifié par sa page.
                    // …/messages/{messageId} : un de leurs mails, ouvert depuis leur page.
                    $user->get('/organizations/{id:[0-9]+}', [$organizationsPage, 'show']);
                    $user->get('/organizations/{id:[0-9]+}/messages/{messageId:[A-Za-z0-9_-]+}', [$organizationsPage, 'message']);
                    $user->get('/organizations/{id:[0-9]+}/settings', [$organizationsPage, 'settings']);
                    $user->post('/organizations/{id:[0-9]+}/delete', [$organizationsPage, 'delete']);
                    $user->post('/organizations/{id:[0-9]+}/domains', [$organizationsPage, 'addDomain']);
                    $user->post('/organizations/{id:[0-9]+}/domains/delete', [$organizationsPage, 'removeDomain']);
                    $user->post('/organizations/{id:[0-9]+}/members', [$organizationsPage, 'addMember']);
                    $user->post('/organizations/{id:[0-9]+}/members/role', [$organizationsPage, 'changeMemberRole']);
                    $user->post('/organizations/{id:[0-9]+}/members/delete', [$organizationsPage, 'removeMember']);
                    $user->post('/organizations/{id:[0-9]+}/teams', [$organizationsPage, 'createTeam']);
                    $user->get('/teams/{id:[0-9]+}', [$teamsPage, 'show']);
                    $user->get('/teams/{id:[0-9]+}/messages/{messageId:[A-Za-z0-9_-]+}', [$teamsPage, 'message']);
                    $user->post('/teams/{id:[0-9]+}/rename', [$teamsPage, 'rename']);
                    $user->post('/teams/{id:[0-9]+}/delete', [$teamsPage, 'delete']);
                    $user->post('/teams/{id:[0-9]+}/members', [$teamsPage, 'addMember']);
                    $user->post('/teams/{id:[0-9]+}/members/role', [$teamsPage, 'changeMemberRole']);
                    $user->post('/teams/{id:[0-9]+}/members/delete', [$teamsPage, 'removeMember']);
                    $user->post('/teams/{id:[0-9]+}/lists', [$teamsPage, 'createList']);
                    $user->get('/lists/{id:[0-9]+}', [$listsPage, 'show']);
                    $user->get('/lists/{id:[0-9]+}/messages/{messageId:[A-Za-z0-9_-]+}', [$listsPage, 'message']);
                    $user->post('/lists/{id:[0-9]+}/delete', [$listsPage, 'delete']);
                    $user->post('/lists/{id:[0-9]+}/addresses', [$listsPage, 'addAddress']);
                    $user->post('/lists/{id:[0-9]+}/addresses/delete', [$listsPage, 'removeAddress']);
                    $user->post('/lists/{id:[0-9]+}/subscribe', [$listsPage, 'subscribe']);
                    $user->post('/lists/{id:[0-9]+}/unsubscribe', [$listsPage, 'unsubscribe']);
                    $user->post('/lists/{id:[0-9]+}/tokens', [$listsPage, 'createToken']);
                    $user->post('/lists/{id:[0-9]+}/tokens/{tokenId:[0-9]+}/delete', [$listsPage, 'deleteToken']);
                })->add($requireUser);

                // Super administrateurs seulement : un autre compte reçoit une page 403.
                $dashboard->group('', function (RouteCollectorProxy $admin) use ($organizationsPage, $usersPage, $statusPage): void {
                    // Administration › Organisations : toutes les organisations, et leur création.
                    $admin->get('/organizations', [$organizationsPage, 'index']);
                    $admin->post('/organizations', [$organizationsPage, 'create']);
                    $admin->get('/users', [$usersPage, 'index']);
                    $admin->get('/users/{id:[0-9]+}', [$usersPage, 'show']);
                    $admin->post('/users/{id:[0-9]+}/approve', [$usersPage, 'approve']);
                    $admin->post('/users/{id:[0-9]+}/delete', [$usersPage, 'delete']);
                    $admin->post('/users/{id:[0-9]+}/role', [$usersPage, 'changeRole']);
                    $admin->post('/users/{id:[0-9]+}/password', [$usersPage, 'resetPassword']);
                    $admin->get('/status', [$statusPage, 'index']);
                })->add(new RequireAdminMiddleware())->add($requireUser);
            })->add(new DashboardMiddleware($session, $view, $https));
        });

        // Attrape toutes les erreurs des routes et des middlewares ajoutés avant lui. Réponses JSON,
        // sauf sous /v1/app : page HTML d'erreur du Dashboard, avec ses en-têtes de sécurité.
        $errorPage = new ErrorPage($view, $session, $https, $responseFactory, $settings->basePath, $users);
        $errorHandler = new ErrorHandler($app->getCallableResolver(), $responseFactory, $errorPage);
        $errorHandler->forceContentType('application/json');
        $errorMiddleware = $app->addErrorMiddleware($settings->debug, true, true);
        $errorMiddleware->setDefaultErrorHandler($errorHandler);

        // HTTPS obligatoire. Ajouté après la gestion des erreurs, donc exécuté avant elle et avant le
        // routage : une URL inconnue est aussi redirigée, et les pages d'erreur reçoivent l'en-tête HSTS.
        if ($settings->forceHttps) {
            $app->add(new ForceHttpsMiddleware($https, $ipResolver, $responseFactory));
        }

        return $app;
    }
}
