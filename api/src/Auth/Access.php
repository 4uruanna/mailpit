<?php

declare(strict_types=1);

namespace App\Auth;

use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;
use App\Persistence\UserRepository;

/**
 * Droits d'un compte du Dashboard sur les organisations, les équipes et leurs listes. Quatre rôles,
 * du plus large au plus étroit :
 *
 *  - super administrateur (mailpit_users.role = 'admin') : tout, sur toute l'instance. Seul à créer
 *    et supprimer les organisations, et à leur donner des domaines ;
 *  - administrateur d'une organisation : ses membres, ses équipes, et tout ce que peut un manager
 *    dans chacune d'elles ;
 *  - manager d'une équipe : ses membres et ses listes (adresses, suppression, jetons de tous) ;
 *  - membre d'une équipe : s'abonne aux listes, crée des jetons pour elles, supprime les siens.
 *
 * Les rôles sont relus en base à chaque appel : un changement vaut dès la requête suivante.
 *
 * @phpstan-type User array{id: int, role: string}
 */
final readonly class Access
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TeamRepository $teams,
    ) {
    }

    /** @param User $user */
    public function isSuperAdmin(array $user): bool
    {
        return $user['role'] === UserRepository::ROLE_ADMIN;
    }

    /**
     * Page de l'organisation (ses mails, ses équipes) : super administrateur, ou membre de l'organisation.
     *
     * @param User $user
     */
    public function canViewOrganization(array $user, int $organizationId): bool
    {
        return $this->isSuperAdmin($user) || $this->organizations->role($organizationId, $user['id']) !== null;
    }

    /**
     * Membres et équipes de l'organisation : super administrateur, ou administrateur de l'organisation.
     *
     * @param User $user
     */
    public function canManageOrganization(array $user, int $organizationId): bool
    {
        return $this->isSuperAdmin($user)
            || $this->organizations->role($organizationId, $user['id']) === OrganizationRepository::ROLE_ADMIN;
    }

    /**
     * Membres et listes de l'équipe : qui gère son organisation, ou manager de l'équipe.
     *
     * @param User $user
     * @param array{id: int, organization_id: int} $team
     */
    public function canManageTeam(array $user, array $team): bool
    {
        return $this->canManageOrganization($user, $team['organization_id'])
            || $this->teams->role($team['id'], $user['id']) === TeamRepository::ROLE_MANAGER;
    }

    /**
     * Pages de l'équipe et de ses listes : qui la gère, ou membre de l'équipe.
     *
     * @param User $user
     * @param array{id: int, organization_id: int} $team
     */
    public function canViewTeam(array $user, array $team): bool
    {
        return $this->teams->role($team['id'], $user['id']) !== null
            || $this->canManageOrganization($user, $team['organization_id']);
    }
}
