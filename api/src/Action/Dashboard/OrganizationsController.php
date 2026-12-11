<?php

declare(strict_types=1);

namespace App\Action\Dashboard;

use App\Auth\Access;
use App\Dashboard\Session;
use App\Dashboard\View;
use App\Mailpit\Domain;
use App\Mailpit\Prefix;
use App\Middleware\RequireUserMiddleware;
use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\UserRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpForbiddenException;
use Slim\Exception\HttpNotFoundException;

/**
 * Organisations : chacune reçoit ses mails sur ses domaines, et répartit ses adresses entre ses équipes.
 *
 * GET  /v1/app/organizations                          les organisations du compte et ses équipes
 *                                                     (toutes, pour un super administrateur)
 * POST /v1/app/organizations                          crée une organisation et son premier domaine      [super administrateur]
 * GET  /v1/app/organizations/{id}                     domaines, membres et équipes de l'organisation    [administrateur de l'organisation]
 * POST /v1/app/organizations/{id}/delete              supprime l'organisation                           [super administrateur]
 * POST /v1/app/organizations/{id}/domains             lui donne un domaine                              [super administrateur]
 * POST /v1/app/organizations/{id}/domains/delete      lui retire un domaine                             [super administrateur]
 * POST /v1/app/organizations/{id}/members             ajoute un compte (champs username, role)          [administrateur de l'organisation]
 * POST /v1/app/organizations/{id}/members/role        change le rôle d'un membre (user_id, role)        [administrateur de l'organisation]
 * POST /v1/app/organizations/{id}/members/delete      retire un membre (user_id)                        [administrateur de l'organisation]
 * POST /v1/app/organizations/{id}/teams               crée une équipe (name, prefix)                    [administrateur de l'organisation]
 *
 * « Administrateur de l'organisation » vaut aussi pour un super administrateur (voir Access). Une
 * organisation dont le compte n'est pas membre n'existe pas pour lui (404) ; un membre sans le rôle
 * demandé reçoit la page 403.
 *
 * Un administrateur d'organisation ne peut ni se retirer, ni changer son propre rôle : il reste
 * toujours quelqu'un pour gérer l'organisation.
 */
final readonly class OrganizationsController
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TeamRepository $teams,
        private UserRepository $users,
        private Access $access,
        private Session $session,
        private View $view,
    ) {
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $super = $this->access->isSuperAdmin($user);

        $mine = [];
        foreach ($this->organizations->forUser($user['id']) as $organization) {
            $mine[$organization['id']] = $organization['role'];
        }
        $myTeams = [];
        foreach ($this->teams->forUser($user['id']) as $team) {
            $myTeams[$team['organization_id']][$team['id']] = $team['role'];
        }

        $organizations = [];
        foreach ($super ? $this->organizations->all() : $this->organizations->forUser($user['id']) as $organization) {
            $id = $organization['id'];
            $manage = $super || ($mine[$id] ?? null) === OrganizationRepository::ROLE_ADMIN;
            $teams = [];
            foreach ($this->teams->forOrganization($id) as $team) {
                $role = $myTeams[$id][$team['id']] ?? null;
                // Sans gérer l'organisation, un compte n'y voit que ses propres équipes.
                if ($manage || $role !== null) {
                    $teams[] = $team + ['role' => $role];
                }
            }
            $organizations[] = [
                'id'      => $id,
                'name'    => $organization['name'],
                'domains' => $organization['domains'],
                'role'    => $mine[$id] ?? null,
                'manage'  => $manage,
                'teams'   => $teams,
            ];
        }

        return $this->view->render('organizations', [
            'organizations' => $organizations,
            'super'         => $super,
        ], title: 'Organisations');
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        if (!$this->access->isSuperAdmin($user)) {
            throw new HttpForbiddenException($request, 'Seul un super administrateur crée les organisations.');
        }

        $body = (array) $request->getParsedBody();
        $name = self::name($body['name'] ?? null, OrganizationRepository::NAME_MAX_LENGTH);
        if ($name === null) {
            return $this->back('/v1/app/organizations', 'error', sprintf('Donnez un nom à l\'organisation (%d caractères au maximum).', OrganizationRepository::NAME_MAX_LENGTH));
        }
        $domain = Domain::parse($body['domain'] ?? null);
        if ($domain === null) {
            return $this->back('/v1/app/organizations', 'error', 'Nom de domaine invalide : attendu sous la forme acme.mail.mondomaine.fr.');
        }

        $created = $this->organizations->create($name, $domain);
        if ($created === 'name') {
            return $this->back('/v1/app/organizations', 'error', sprintf('Une organisation s\'appelle déjà « %s ».', $name));
        }
        if ($created === 'domain') {
            return $this->back('/v1/app/organizations', 'error', sprintf('Le domaine %s appartient déjà à une organisation.', $domain));
        }
        $this->log($user, sprintf('organisation « %s » créée, domaine %s', $name, $domain));

        return $this->back(sprintf('/v1/app/organizations/%d', $created), 'success', sprintf(
            'Organisation « %s » créée : elle reçoit les mails de *@%s. Ajoutez-lui maintenant un administrateur.',
            $name,
            $domain,
        ));
    }

    /** @param array{id: string} $args */
    public function show(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args);

        return $this->view->render('organization', [
            'organization' => $organization,
            'domains'      => $this->organizations->domains($organization['id']),
            'members'      => $this->organizations->members($organization['id']),
            'teams'        => $this->teams->forOrganization($organization['id']),
            'super'        => $this->access->isSuperAdmin($user),
            'me'           => $user['id'],
            'maxDomains'   => OrganizationRepository::MAX_DOMAINS,
        ], title: $organization['name']);
    }

    /** @param array{id: string} $args */
    public function delete(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args, superOnly: true);

        $this->organizations->delete($organization['id']);
        $this->log($user, sprintf('organisation « %s » supprimée', $organization['name']));

        return $this->back('/v1/app/organizations', 'success', sprintf(
            'Organisation « %s » supprimée, avec ses équipes, leurs listes et leurs jetons (les mails restent).',
            $organization['name'],
        ));
    }

    /** @param array{id: string} $args */
    public function addDomain(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args, superOnly: true);
        $path = self::path($organization);

        $domain = Domain::parse(((array) $request->getParsedBody())['domain'] ?? null);
        if ($domain === null) {
            return $this->back($path, 'error', 'Nom de domaine invalide : attendu sous la forme acme.mail.mondomaine.fr.');
        }

        $result = $this->organizations->addDomain($organization['id'], $domain);
        if (!is_array($result)) {
            return $this->back($path, 'error', match ($result) {
                'mine'  => sprintf('Le domaine %s est déjà à cette organisation.', $domain),
                'taken' => sprintf('Le domaine %s appartient déjà à une autre organisation.', $domain),
                default => sprintf('%d domaines au maximum par organisation.', OrganizationRepository::MAX_DOMAINS),
            });
        }
        $this->log($user, sprintf('organisation « %s » : domaine %s ajouté (%d réservation(s) libérée(s))', $organization['name'], $domain, $result['released']));

        return $this->back($path, 'success', sprintf('Domaine %s ajouté : l\'organisation reçoit les mails de *@%s.', $domain, $domain) . match ($result['released']) {
            0       => '',
            1       => ' 1 adresse de ce domaine, réservée par un compte, a été libérée.',
            default => sprintf(' %d adresses de ce domaine, réservées par des comptes, ont été libérées.', $result['released']),
        });
    }

    /** @param array{id: string} $args */
    public function removeDomain(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args, superOnly: true);
        $path = self::path($organization);

        $domain = Domain::parse(((array) $request->getParsedBody())['domain'] ?? null) ?? '';
        $domains = $this->organizations->domains($organization['id']);
        if ($domains === [$domain]) {
            return $this->back($path, 'error', 'Une organisation garde au moins un domaine : ajoutez-en un autre avant de retirer celui-ci.');
        }
        if (!$this->organizations->removeDomain($organization['id'], $domain)) {
            return $this->back($path, 'error', 'Ce domaine n\'est pas à cette organisation.');
        }
        $this->log($user, sprintf('organisation « %s » : domaine %s retiré', $organization['name'], $domain));

        return $this->back($path, 'success', sprintf('Domaine %s retiré : ses adresses quittent les listes des équipes (les mails restent).', $domain));
    }

    /** @param array{id: string} $args */
    public function addMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args);
        $path = self::path($organization);

        $body = (array) $request->getParsedBody();
        $role = $body['role'] ?? OrganizationRepository::ROLE_MEMBER;
        if (!in_array($role, OrganizationRepository::ROLES, true)) {
            return $this->back($path, 'error', 'Rôle inconnu.');
        }
        $username = mb_strtolower(trim((string) ($body['username'] ?? '')));
        $account = $username === '' ? null : $this->users->findByUsername($username);
        if ($account === null || $account['status'] !== UserRepository::STATUS_ACTIVE) {
            return $this->back($path, 'error', sprintf('Aucun compte actif « %s » : la personne doit d\'abord créer son compte, et un super administrateur le valider.', $username));
        }
        if (!$this->organizations->addMember($organization['id'], $account['id'], $role)) {
            return $this->back($path, 'error', sprintf('« %s » est déjà dans l\'organisation.', $account['username']));
        }
        $this->log($user, sprintf('organisation « %s » : « %s » ajouté (%s)', $organization['name'], $account['username'], $role));

        return $this->back($path, 'success', sprintf(
            $role === OrganizationRepository::ROLE_ADMIN ? '« %s » est maintenant administrateur de l\'organisation.' : '« %s » ajouté à l\'organisation : il peut rejoindre ses équipes.',
            $account['username'],
        ));
    }

    /** @param array{id: string} $args */
    public function changeMemberRole(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args);
        $path = self::path($organization);

        $body = (array) $request->getParsedBody();
        $role = $body['role'] ?? null;
        if (!in_array($role, OrganizationRepository::ROLES, true)) {
            return $this->back($path, 'error', 'Rôle inconnu.');
        }
        $member = $this->member($organization['id'], $body['user_id'] ?? null);
        if ($member === null) {
            return $this->back($path, 'error', 'Ce compte n\'est pas dans l\'organisation.');
        }
        if ($member['id'] === $user['id'] && !$this->access->isSuperAdmin($user)) {
            return $this->back($path, 'error', 'Vous ne pouvez pas changer votre propre rôle.');
        }
        if ($member['role'] === $role) {
            return $this->back($path, 'success', 'Rôle inchangé.');
        }

        $this->organizations->setRole($organization['id'], $member['id'], $role);
        $this->log($user, sprintf('organisation « %s » : « %s » devient %s', $organization['name'], $member['username'], $role));

        return $this->back($path, 'success', sprintf(
            $role === OrganizationRepository::ROLE_ADMIN ? '« %s » est maintenant administrateur de l\'organisation.' : '« %s » est maintenant simple membre de l\'organisation.',
            $member['username'],
        ));
    }

    /** @param array{id: string} $args */
    public function removeMember(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args);
        $path = self::path($organization);

        $member = $this->member($organization['id'], ((array) $request->getParsedBody())['user_id'] ?? null);
        if ($member === null) {
            return $this->back($path, 'error', 'Ce compte n\'est pas dans l\'organisation.');
        }
        if ($member['id'] === $user['id'] && !$this->access->isSuperAdmin($user)) {
            return $this->back($path, 'error', 'Vous ne pouvez pas vous retirer vous-même de l\'organisation.');
        }

        $this->organizations->removeMember($organization['id'], $member['id']);
        $this->log($user, sprintf('organisation « %s » : « %s » retiré', $organization['name'], $member['username']));

        return $this->back($path, 'success', sprintf('« %s » retiré de l\'organisation, de ses équipes et de leurs listes.', $member['username']));
    }

    /** @param array{id: string} $args */
    public function createTeam(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    {
        $user = $this->user($request);
        $organization = $this->managed($request, $args);
        $path = self::path($organization);

        $body = (array) $request->getParsedBody();
        $name = self::name($body['name'] ?? null, TeamRepository::NAME_MAX_LENGTH);
        if ($name === null) {
            return $this->back($path, 'error', sprintf('Donnez un nom à l\'équipe (%d caractères au maximum).', TeamRepository::NAME_MAX_LENGTH));
        }
        $prefix = Prefix::parse($body['prefix'] ?? null);
        if ($prefix === null) {
            return $this->back($path, 'error', sprintf('Préfixe invalide (%s).', Prefix::RULE));
        }

        $created = $this->teams->create($organization['id'], $name, $prefix);
        if ($created === 'name') {
            return $this->back($path, 'error', sprintf('Une équipe de cette organisation s\'appelle déjà « %s ».', $name));
        }
        if ($created === 'prefix') {
            return $this->back($path, 'error', sprintf('Le préfixe « %s » recouvre celui d\'une autre équipe : une adresse ne peut appartenir qu\'à une seule équipe.', $prefix));
        }
        $this->log($user, sprintf('organisation « %s » : équipe « %s » créée, préfixe %s', $organization['name'], $name, $prefix));

        return $this->back(sprintf('/v1/app/teams/%d', $created), 'success', sprintf('Équipe « %s » créée : les adresses %s*@… lui sont réservées.', $name, $prefix));
    }

    /**
     * L'organisation de l'URL, si le compte peut la gérer.
     *
     * @param array{id: string} $args
     * @param bool $superOnly action réservée aux super administrateurs
     * @return array{id: int, name: string, created_at: \DateTimeImmutable}
     */
    private function managed(ServerRequestInterface $request, array $args, bool $superOnly = false): array
    {
        $user = $this->user($request);
        $organization = ctype_digit($args['id']) && strlen($args['id']) <= 10 ? $this->organizations->find((int) $args['id']) : null;
        $super = $this->access->isSuperAdmin($user);
        $role = $organization === null ? null : $this->organizations->role($organization['id'], $user['id']);
        if ($organization === null || (!$super && $role === null)) {
            throw new HttpNotFoundException($request, 'Organisation inconnue.');
        }
        if ($superOnly && !$super) {
            throw new HttpForbiddenException($request, 'Action réservée aux super administrateurs.');
        }
        if (!$super && $role !== OrganizationRepository::ROLE_ADMIN) {
            throw new HttpForbiddenException($request, 'Page réservée aux administrateurs de l\'organisation.');
        }

        return $organization;
    }

    /** @return array{id: int, username: string, role: string}|null membre de l'organisation désigné par le champ user_id */
    private function member(int $organizationId, mixed $userId): ?array
    {
        if (!is_string($userId) || !ctype_digit($userId) || strlen($userId) > 10) {
            return null;
        }
        $account = $this->users->find((int) $userId);
        $role = $account === null ? null : $this->organizations->role($organizationId, $account['id']);

        return $account === null || $role === null ? null : ['id' => $account['id'], 'username' => $account['username'], 'role' => $role];
    }

    /** Nom sans espaces autour ni caractères de contrôle, ou null s'il est vide ou trop long. */
    public static function name(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $name = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $value));

        return $name === '' || mb_strlen($name) > $maxLength ? null : $name;
    }

    /** @return array{id: int, username: string, role: string} */
    private function user(ServerRequestInterface $request): array
    {
        return $request->getAttribute(RequireUserMiddleware::USER);
    }

    /** @param array{id: int} $organization */
    private static function path(array $organization): string
    {
        return sprintf('/v1/app/organizations/%d', $organization['id']);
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
