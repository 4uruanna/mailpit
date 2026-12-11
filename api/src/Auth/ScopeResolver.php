<?php

declare(strict_types=1);

namespace App\Auth;

use App\Persistence\Database;
use App\Persistence\UserRepository;
use PDO;

/**
 * Calcule les mails qu'un compte du Dashboard a le droit de voir (MailScope), d'après son rôle, ses
 * organisations, ses équipes et ses abonnements, relus en base à chaque requête :
 *
 *  - super administrateur                : tous les mails ;
 *  - administrateur d'une organisation   : toutes les adresses de ses domaines (« *@domaine ») ;
 *  - manager d'une équipe                : toutes les adresses du préfixe de l'équipe (« qa-*@domaine »),
 *                                          sur chaque domaine de l'organisation ;
 *  - membre d'une équipe                 : les adresses des listes de l'équipe auxquelles il est abonné ;
 *  - tout compte                         : les adresses qu'il a réservées (page « Adresses »).
 *
 * Un abonnement ne compte que tant que le compte est membre de l'équipe de la liste.
 */
final readonly class ScopeResolver
{
    public function __construct(private Database $database)
    {
    }

    /** @param array{id: int, role: string} $user compte connecté (RequireUserMiddleware::USER) */
    public function forUser(array $user): MailScope
    {
        if ($user['role'] === UserRepository::ROLE_ADMIN) {
            return MailScope::all();
        }

        $statement = $this->database->pdo()->prepare(<<<'SQL'
            SELECT CONCAT('*@', d.domain) AS entry
            FROM mailpit_organization_members m
            JOIN mailpit_organization_domains d ON d.organization_id = m.organization_id
            WHERE m.user_id = ? AND m.role = 'admin'
            UNION ALL
            SELECT CONCAT(t.prefix, '*@', d.domain)
            FROM mailpit_team_members tm
            JOIN mailpit_teams t ON t.id = tm.team_id
            JOIN mailpit_organization_domains d ON d.organization_id = t.organization_id
            WHERE tm.user_id = ? AND tm.role = 'manager'
            UNION ALL
            SELECT a.address
            FROM mailpit_list_subscribers s
            JOIN mailpit_lists l ON l.id = s.list_id
            JOIN mailpit_team_members tm ON tm.team_id = l.team_id AND tm.user_id = s.user_id
            JOIN mailpit_list_addresses a ON a.list_id = l.id
            WHERE s.user_id = ?
            UNION ALL
            SELECT address FROM mailpit_user_addresses WHERE user_id = ?
            SQL);
        $statement->execute([$user['id'], $user['id'], $user['id'], $user['id']]);

        return MailScope::of(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }
}
