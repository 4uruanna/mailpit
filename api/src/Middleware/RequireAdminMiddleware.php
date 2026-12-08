<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Exception\HttpForbiddenException;

/**
 * Pages réservées aux administrateurs (jetons, comptes, page Statut). Placé après
 * RequireUserMiddleware, qui a vérifié la session : un membre reçoit la page d'erreur 403
 * « Accès refusé ».
 */
final readonly class RequireAdminMiddleware implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $user = $request->getAttribute(RequireUserMiddleware::USER);
        if (!is_array($user) || $user['role'] !== UserRepository::ROLE_ADMIN) {
            throw new HttpForbiddenException($request, 'Page réservée aux administrateurs.');
        }

        return $handler->handle($request);
    }
}
