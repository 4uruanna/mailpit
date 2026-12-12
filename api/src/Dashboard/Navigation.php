<?php

declare(strict_types=1);

namespace App\Dashboard;

use App\Persistence\OrganizationRepository;
use App\Persistence\TeamRepository;

/**
 * Sections de la barre latérale du Dashboard : une par organisation dont le compte est membre
 * (même un super administrateur : les autres sont dans « Administration › Organisations »), avec
 * les équipes qu'il peut ouvrir, et « Paramètres » s'il gère l'organisation.
 *
 * Relu en base à chaque page : un ajout à une équipe, un changement de rôle, une organisation
 * supprimée se voient dès la page suivante.
 *
 * @phpstan-type Section array{id: int, name: string, role: string, manage: bool, teams: list<array{id: int, name: string, role: ?string}>}
 */
final readonly class Navigation
{
    public function __construct(
        private OrganizationRepository $organizations,
        private TeamRepository $teams,
    ) {
    }

    /**
     * Organisations du compte, par nom. Chacune liste ses équipes visibles : toutes pour qui gère
     * l'organisation (son administrateur, ou un super administrateur), sinon celles du compte.
     *
     * @return list<Section>
     */
    public function sections(int $userId, bool $superAdmin): array
    {
        $teams = [];
        foreach ($this->teams->visibleInOrganizations($userId, $superAdmin) as $team) {
            $teams[$team['organization_id']][] = ['id' => $team['id'], 'name' => $team['name'], 'role' => $team['role']];
        }

        return array_map(static fn (array $organization): array => [
            'id'     => $organization['id'],
            'name'   => $organization['name'],
            'role'   => $organization['role'],
            'manage' => $superAdmin || $organization['role'] === OrganizationRepository::ROLE_ADMIN,
            'teams'  => $teams[$organization['id']] ?? [],
        ], $this->organizations->forUser($userId));
    }
}
