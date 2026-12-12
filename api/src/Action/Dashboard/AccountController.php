<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\PasswordPolicy;
use App\Dashboard\Context;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * GET  /v1/app/account            « Mon compte » : identifiant, rôle, changement du mot de passe
 * POST /v1/app/account/password   change son mot de passe (l'actuel est demandé)
 *
 * Après une réinitialisation par un administrateur, le compte arrive ici avec un mot de passe
 * provisoire : les autres pages le renvoient ici tant qu'il ne l'a pas changé (RequireUserMiddleware).
 * Un changement ferme les autres sessions du compte, pas celle-ci.
 */
final readonly class AccountController
{
    public function __construct(
        private UserRepository $users,
        private Session $session,
        private View $view,
    ) {
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed> $user */
        $user = $request->getAttribute(RequireUserMiddleware::USER);

        return $this->view->render('account', ['account' => $user], title: 'Mon compte', breadcrumb: [Context::crumb('Mon compte', '/v1/app/account')]);
    }

    public function changePassword(ServerRequestInterface $request): ResponseInterface
    {
        /** @var array{id: int} $current */
        $current = $request->getAttribute(RequireUserMiddleware::USER);
        $user = $this->users->find($current['id']);
        if ($user === null) {
            $this->session->logout();

            return $this->view->redirect('/v1/app/signin');
        }

        $body = (array) $request->getParsedBody();
        $old = is_string($body['current_password'] ?? null) ? $body['current_password'] : '';
        $new = is_string($body['password'] ?? null) ? $body['password'] : '';
        $confirm = is_string($body['password_confirm'] ?? null) ? $body['password_confirm'] : '';

        if (strlen($old) > 4096 || !password_verify($old, $user['password'])) {
            error_log(sprintf('[account] « %s » : mot de passe actuel incorrect, mot de passe inchangé', $user['username']));

            return $this->back('error', 'Mot de passe actuel incorrect.');
        }
        $error = PasswordPolicy::check($new);
        if ($error !== null) {
            return $this->back('error', $error);
        }
        if (!hash_equals($new, $confirm)) {
            return $this->back('error', 'Les deux nouveaux mots de passe sont différents.');
        }
        if (hash_equals($old, $new)) {
            return $this->back('error', 'Choisissez un mot de passe différent de l\'actuel.');
        }

        $hash = PasswordPolicy::hash($new);
        $this->users->changePassword($user['id'], $hash, provisional: false);
        // Cette session reste ouverte ; les autres sessions du compte seront fermées.
        $this->session->refresh(['password' => $hash] + $user);
        error_log(sprintf('[account] « %s » a changé son mot de passe', $user['username']));

        $this->session->flash('message', ['type' => 'success', 'message' => 'Mot de passe changé.']);

        return $this->view->redirect($user['must_change_password'] ? '/v1/app' : '/v1/app/account');
    }

    private function back(string $type, string $message): ResponseInterface
    {
        $this->session->flash('message', ['type' => $type, 'message' => $message]);

        return $this->view->redirect('/v1/app/account');
    }
}
