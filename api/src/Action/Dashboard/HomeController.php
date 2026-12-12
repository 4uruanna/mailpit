<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Dashboard\Context;
use App\Dashboard\Navigation;
use App\Dashboard\View;
use App\Http\HttpsDetector;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\TeamRepository;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET /v1/app        Accueil : vue d'ensemble du compte (ses organisations et leurs équipes, ses
 *                    abonnements, ses derniers mails) ; racine « / » du fil d'Ariane
 * GET /v1/app/docs   Documentation : voir ses mails dans le Dashboard, les lire par l'API avec un
 *                    jeton de liste (routes, paramètres, exemples curl)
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

    public function docs(ServerRequestInterface $request): ResponseInterface
    {
        return $this->view->render('docs', [
            'origin' => $this->https->origin($request),
        ], title: 'Documentation', breadcrumb: [Context::crumb('Documentation', '/v1/app/docs')]);
    }

    /** @return array{id: int, username: string, role: string} */
    private function user(ServerRequestInterface $request): array
    {
        return $request->getAttribute(RequireUserMiddleware::USER);
    }
}
