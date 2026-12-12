<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Dashboard\Context;
use App\Dashboard\Documentation;
use App\Dashboard\Navigation;
use App\Dashboard\View;
use App\Http\HttpsDetector;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\TeamRepository;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;

/**
 * GET /v1/app                  Accueil : vue d'ensemble du compte (ses organisations et leurs équipes,
 *                              ses abonnements, ses derniers mails) ; racine « / » du fil d'Ariane
 * GET /v1/app/docs             Documentation : sommaire de ses chapitres (App\Dashboard\Documentation)
 * GET /v1/app/docs/{chapitre}  un chapitre : voir ses mails dans le Dashboard, rôles, organisations et
 *                              équipes, jetons, routes de l'API (exemples curl), attente d'un mail, SDK
 *
 * Pour tout compte connecté.
 */
final readonly class HomeController
{
    /** Derniers mails affichés sur l'Accueil. */
    public const int LATEST = 8;

    public function __construct(
        private Navigation $navigation,
        private TeamRepository $teams,
        private MessagesController $messagesPage,
        private View $view,
        private HttpsDetector $https,
        /** Requêtes par jeton toutes les 2 minutes (tokens.rate_limit), 0 = sans limite : chapitre « Jetons d'API ». */
        private int $tokenRateLimit,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $super = $user['role'] === UserRepository::ROLE_ADMIN;
        $latest = $this->messagesPage->latest($request, self::LATEST);

        return $this->view->render('home', [
            'organizations' => $this->navigation->sections($user['id'], $super),
            'subscriptions' => $this->teams->subscriptions($user['id']),
            'latest'        => $latest['messages'],
            'total'         => $latest['total'],
            'mails'         => Context::mails(),
        ], title: 'Accueil', breadcrumb: []);
    }

    /** Sommaire de la Documentation : ses chapitres, par partie, avec leurs sections. */
    public function docs(ServerRequestInterface $request): ResponseInterface
    {
        return $this->view->render('docs', [], title: 'Documentation', breadcrumb: [Context::crumb('Documentation', Documentation::PATH)]);
    }

    /**
     * Un chapitre de la Documentation. Ses exemples utilisent l'URL de l'instance, en https://.
     *
     * @param array{chapter: string} $args
     */
    public function chapter(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $chapter = Documentation::chapter($args['chapter']);
        if ($chapter === null) {
            throw new HttpNotFoundException($request, 'Chapitre inconnu.');
        }
        [$previous, $next] = Documentation::neighbours($args['chapter']);

        return $this->view->render('docs-chapter', [
            'slug'     => $args['chapter'],
            'chapter'  => $chapter,
            'number'   => Documentation::number($args['chapter']),
            'previous' => $previous,
            'next'     => $next,
            'origin'   => $this->https->origin($request),
            'rateLimit' => $this->tokenRateLimit,
        ], title: $chapter['title'] . ' · Documentation', breadcrumb: [
            Context::crumb('Documentation', Documentation::PATH),
            Context::crumb($chapter['title'], Documentation::path($args['chapter'])),
        ]);
    }

    /** @return array{id: int, username: string, role: string} */
    private function user(ServerRequestInterface $request): array
    {
        return $request->getAttribute(RequireUserMiddleware::USER);
    }
}
