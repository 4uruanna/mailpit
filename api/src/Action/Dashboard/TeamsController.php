<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\Access;
use App\Dashboard\Context;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Équipes d'une organisation : chacune a un préfixe d'adresses réservé, des membres et des listes.
 *
 * GET  /v1/app/teams/{id}                    page de l'équipe, en onglets (?tab=) : ses mails     [membre de l'équipe]
 *                                            (mails, par défaut), ses listes (lists), ses membres (members),
 *                                            ses paramètres (settings : administrateur de l'organisation)
 * GET  /v1/app/teams/{id}/messages/{messageId}  un de ses mails, dans son contexte               [membre de l'équipe]
 * POST /v1/app/teams/{id}/rename             renomme l'équipe (name)                              [administrateur de l'organisation]
 * POST /v1/app/teams/{id}/delete             supprime l'équipe                                    [administrateur de l'organisation]
 * POST /v1/app/teams/{id}/members            ajoute un membre de l'organisation (user_id, role)   [manager]
 * POST /v1/app/teams/{id}/members/role       change le rôle d'un membre (user_id, role)           [administrateur de l'organisation]
 * POST /v1/app/teams/{id}/members/delete     retire un membre (user_id)                           [manager]
 * POST /v1/app/teams/{id}/lists              crée une liste de mails (name)                       [manager]
 *
 * Chaque rôle vaut aussi pour ceux au-dessus de lui (voir Access). Une équipe que le compte ne peut
 * pas voir n'existe pas pour lui (404) ; un membre sans le rôle demandé reçoit la page 403.
 *
 * Seul un administrateur de l'organisation nomme ou retire un manager : un manager n'ajoute et ne
 * retire que de simples membres.
 */
final readonly class TeamsController
{
    /**
     * Onglets de la page d'une équipe (?tab=…). Le premier est celui par défaut. « settings » n'est
     * ouvert qu'aux comptes qui gèrent l'organisation : pour les autres, il mène à l'onglet par défaut.
     */
    public const array TABS = ['mails', 'lists', 'members', 'settings'];

    public function __construct(
        private TeamRepository $teams,
        private OrganizationRepository $organizations,
        private Access $access,
        private Session $session,
        private View $view,
        private MessagesController $messagesPage,
    ) {
    }

    /**
     * Page de l'équipe : ses mails (ceux de son préfixe que le compte voit : tous pour un manager,
     * ceux de ses listes pour un membre abonné), ses listes, ses membres.
     *
     * @param array{id: string} $args
     */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $team = $this->team($request, $args);
        $manageOrganization = $this->access->canManageOrganization($user, $team['organization_id']);
        $manage = $manageOrganization || $this->access->canManageTeam($user, $team);
        $query = $request->getQueryParams();
        $tab = in_array($query['tab'] ?? null, self::TABS, true) ? $query['tab'] : self::TABS[0];
        if ($tab === 'settings' && !$manageOrganization) {
            $tab = self::TABS[0];
        }

        $members = $this->teams->members($team['id']);
        $inTeam = array_column($members, 'id');
        // Comptes de l'organisation qui ne sont pas encore dans l'équipe (formulaire d'ajout).
        $candidates = $manage
            ? array_values(array_filter($this->organizations->members($team['organization_id']), static fn (array $m): bool => !in_array($m['id'], $inTeam, true)))
            : [];

        $context = $this->context($user, $team);

        return $this->view->render('team', [
            'team'               => $team,
            'organization'       => $this->organizations->find($team['organization_id']),
            'patterns'           => $context->within ?? [],
            'lists'              => $this->teams->lists($team['id'], $user['id']),
            'members'            => $members,
            'candidates'         => $candidates,
            'manage'             => $manage,
            'manageOrganization' => $manageOrganization,
            'member'             => in_array($user['id'], $inTeam, true),
            'me'                 => $user['id'],
            'tab'                => $tab,
            'mailbox'            => $tab === 'mails' ? $this->messagesPage->mailbox($request, $context) : null,
            'nameMaxLength'      => TeamRepository::NAME_MAX_LENGTH,
        ], title: $team['name'], breadcrumb: $context->crumbs);
    }

    /**
     * Renomme l'équipe. Son préfixe ne change pas : ses adresses, ses listes, leurs abonnés et leurs
     * jetons restent les mêmes.
     *
     * @param array{id: string} $args
     */
    public function rename(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $team = $this->team($request, $args);
        if (!$this->access->canManageOrganization($user, $team['organization_id'])) {
            throw new HttpForbiddenException($request, 'Seul un administrateur de l\'organisation renomme une équipe.');
        }
        $path = sprintf('/v1/app/teams/%d?tab=settings', $team['id']);

        $name = OrganizationsController::name(((array) $request->getParsedBody())['name'] ?? null, TeamRepository::NAME_MAX_LENGTH);
        if ($name === null) {
            return $this->back($path, 'error', sprintf('Donnez un nom à l\'équipe (%d caractères au maximum).', TeamRepository::NAME_MAX_LENGTH));
        }

        $result = $this->teams->rename($team['id'], $name);
        if ($result === 'unknown') {
            throw new HttpNotFoundException($request, 'Équipe inconnue.');
        }
        if ($result === 'unchanged') {
            return $this->back($path, 'success', 'Nom inchangé.');
        }
        if ($result === 'name') {
            return $this->back($path, 'error', sprintf('Une équipe de cette organisation s\'appelle déjà « %s ».', $name));
        }
        $this->log($user, sprintf('équipe « %s » renommée « %s »', $team['name'], $name));

        return $this->back($path, 'success', sprintf('Équipe « %s » renommée « %s ».', $team['name'], $name));
    }

    /**
     * Un mail de l'équipe, ouvert depuis sa page.
     *
     * @param array{id: string, messageId: string} $args
     */
    public function message(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $team = $this->team($request, $args);

        return $this->messagesPage->page($request, $args['messageId'], $this->context($this->user($request), $team));
    }

    /** @param array{id: string} $args */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $team = $this->team($request, $args);
        if (!$this->access->canManageOrganization($user, $team['organization_id'])) {
            throw new HttpForbiddenException($request, 'Seul un administrateur de l\'organisation supprime une équipe.');
        }

        $this->teams->delete($team['id']);
        $this->log($user, sprintf('équipe « %s » supprimée', $team['name']));

        return $this->back(sprintf('/v1/app/organizations/%d?tab=teams', $team['organization_id']), 'success', sprintf(
            'Équipe « %s » supprimée, avec ses listes et leurs jetons (les mails restent). Son préfixe « %s » est libre.',
            $team['name'],
            $team['prefix'],
        ));
    }

    /** @param array{id: string} $args */
    public function addMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $team = $this->managed($request, $args);
        $path = self::path($team);

        $body = (array) $request->getParsedBody();
        $role = $body['role'] ?? TeamRepository::ROLE_MEMBER;
        if (!in_array($role, TeamRepository::ROLES, true)) {
            return $this->back($path, 'error', 'Rôle inconnu.');
        }
        if ($role === TeamRepository::ROLE_MANAGER && !$this->access->canManageOrganization($user, $team['organization_id'])) {
            return $this->back($path, 'error', 'Seul un administrateur de l\'organisation nomme un manager.');
        }
        $account = $this->organizationMember($team['organization_id'], $body['user_id'] ?? null);
        if ($account === null) {
            return $this->back($path, 'error', 'Ce compte n\'est pas dans l\'organisation : un administrateur de l\'organisation doit d\'abord l\'y ajouter.');
        }
        if (!$this->teams->addMember($team['id'], $account['id'], $role)) {
            return $this->back($path, 'error', sprintf('« %s » est déjà dans l\'équipe.', $account['username']));
        }
        $this->log($user, sprintf('équipe « %s » : « %s » ajouté (%s)', $team['name'], $account['username'], $role));

        return $this->back($path, 'success', sprintf(
            $role === TeamRepository::ROLE_MANAGER ? '« %s » est maintenant manager de l\'équipe.' : '« %s » ajouté à l\'équipe : il peut s\'abonner à ses listes.',
            $account['username'],
        ));
    }

    /** @param array{id: string} $args */
    public function changeMemberRole(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $team = $this->team($request, $args);
        if (!$this->access->canManageOrganization($user, $team['organization_id'])) {
            throw new HttpForbiddenException($request, 'Seul un administrateur de l\'organisation nomme ou retire un manager.');
        }
        $path = self::path($team);

        $body = (array) $request->getParsedBody();
        $role = $body['role'] ?? null;
        if (!in_array($role, TeamRepository::ROLES, true)) {
            return $this->back($path, 'error', 'Rôle inconnu.');
        }
        $member = $this->member($team['id'], $body['user_id'] ?? null);
        if ($member === null) {
            return $this->back($path, 'error', 'Ce compte n\'est pas dans l\'équipe.');
        }
        if ($member['role'] === $role) {
            return $this->back($path, 'success', 'Rôle inchangé.');
        }

        $this->teams->setRole($team['id'], $member['id'], $role);
        $this->log($user, sprintf('équipe « %s » : « %s » devient %s', $team['name'], $member['username'], $role));

        return $this->back($path, 'success', sprintf(
            $role === TeamRepository::ROLE_MANAGER ? '« %s » est maintenant manager de l\'équipe.' : '« %s » est maintenant simple membre de l\'équipe.',
            $member['username'],
        ));
    }

    /** @param array{id: string} $args */
    public function removeMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $team = $this->managed($request, $args);
        $path = self::path($team);

        $member = $this->member($team['id'], ((array) $request->getParsedBody())['user_id'] ?? null);
        if ($member === null) {
            return $this->back($path, 'error', 'Ce compte n\'est pas dans l\'équipe.');
        }
        if ($member['role'] === TeamRepository::ROLE_MANAGER && !$this->access->canManageOrganization($user, $team['organization_id'])) {
            return $this->back($path, 'error', 'Seul un administrateur de l\'organisation retire un manager.');
        }

        $this->teams->removeMember($team['id'], $member['id']);
        $this->log($user, sprintf('équipe « %s » : « %s » retiré', $team['name'], $member['username']));

        return $this->back($path, 'success', sprintf('« %s » retiré de l\'équipe et de ses listes. Les jetons qu\'il avait créés pour les listes qu\'il ne voit plus sont supprimés.', $member['username']));
    }

    /** @param array{id: string} $args */
    public function createList(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $team = $this->managed($request, $args);
        $path = sprintf('/v1/app/teams/%d?tab=lists', $team['id']);

        $name = OrganizationsController::name(((array) $request->getParsedBody())['name'] ?? null, TeamRepository::NAME_MAX_LENGTH);
        if ($name === null) {
            return $this->back($path, 'error', sprintf('Donnez un nom à la liste (%d caractères au maximum).', TeamRepository::NAME_MAX_LENGTH));
        }
        $id = $this->teams->createList($team['id'], $name);
        if ($id === null) {
            return $this->back($path, 'error', sprintf('Une liste de cette équipe s\'appelle déjà « %s ».', $name));
        }
        $this->log($user, sprintf('équipe « %s » : liste « %s » créée', $team['name'], $name));

        return $this->back(sprintf('/v1/app/lists/%d?tab=addresses', $id), 'success', sprintf('Liste « %s » créée. Ajoutez-lui maintenant des adresses.', $name));
    }

    /**
     * L'équipe de l'URL, si le compte peut la voir.
     *
     * @param array{id: string} $args
     * @return array{id: int, organization_id: int, name: string, prefix: string, created_at: \DateTimeImmutable}
     */
    private function team(ServerRequestInterface $request, array $args): array
    {
        $team = ctype_digit($args['id']) && strlen($args['id']) <= 10 ? $this->teams->find((int) $args['id']) : null;
        if ($team === null || !$this->access->canViewTeam($this->user($request), $team)) {
            throw new HttpNotFoundException($request, 'Équipe inconnue.');
        }

        return $team;
    }

    /**
     * L'équipe de l'URL, si le compte peut la gérer (manager, ou au-dessus).
     *
     * @param array{id: string} $args
     * @return array{id: int, organization_id: int, name: string, prefix: string, created_at: \DateTimeImmutable}
     */
    private function managed(ServerRequestInterface $request, array $args): array
    {
        $team = $this->team($request, $args);
        if (!$this->access->canManageTeam($this->user($request), $team)) {
            throw new HttpForbiddenException($request, 'Action réservée aux managers de l\'équipe.');
        }

        return $team;
    }

    /** @return array{id: int, username: string, role: string}|null membre de l'équipe désigné par le champ user_id */
    private function member(int $teamId, mixed $userId): ?array
    {
        if (!is_string($userId) || !ctype_digit($userId) || strlen($userId) > 10) {
            return null;
        }
        foreach ($this->teams->members($teamId) as $member) {
            if ($member['id'] === (int) $userId) {
                return ['id' => $member['id'], 'username' => $member['username'], 'role' => $member['role']];
            }
        }

        return null;
    }

    /** @return array{id: int, username: string}|null membre de l'organisation désigné par le champ user_id */
    private function organizationMember(int $organizationId, mixed $userId): ?array
    {
        if (!is_string($userId) || !ctype_digit($userId) || strlen($userId) > 10) {
            return null;
        }
        foreach ($this->organizations->members($organizationId) as $member) {
            if ($member['id'] === (int) $userId) {
                return ['id' => $member['id'], 'username' => $member['username']];
            }
        }

        return null;
    }

    /** @return array{id: int, username: string, role: string} */
    private function user(ServerRequestInterface $request): array
    {
        return $request->getAttribute(RequireUserMiddleware::USER);
    }

    /**
     * Contexte de l'équipe : fil d'Ariane (son organisation, ou « Administration › Organisations »
     * pour un super administrateur qui n'en est pas membre) et ses mails (son préfixe, sur chaque
     * domaine de l'organisation).
     *
     * @param array{id: int, role: string} $user
     * @param array{id: int, organization_id: int, name: string, prefix: string} $team
     */
    private function context(array $user, array $team): Context
    {
        $organization = $this->organizations->find($team['organization_id']) ?? ['id' => $team['organization_id'], 'name' => 'Organisation'];

        return Context::team(
            $organization,
            $this->organizations->domains($team['organization_id']),
            $this->organizations->role($team['organization_id'], $user['id']) !== null,
            $team,
        );
    }

    /**
     * Onglet Membres de l'équipe : là où ramènent ses formulaires de membres.
     *
     * @param array{id: int} $team
     */
    private static function path(array $team): string
    {
        return sprintf('/v1/app/teams/%d?tab=members', $team['id']);
    }

    /** @param array{username: string} $user */
    private function log(array $user, string $action): void
    {
        error_log(sprintf('[organizations] %s par « %s »', $action, $user['username']));
    }

    private function back(string $path, string $type, string $message): ResponseInterface
    {
        $this->session->flash('message', ['type' => $type, 'message' => $message]);

        return $this->view->redirect($path);
    }
}
