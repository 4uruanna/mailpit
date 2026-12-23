# Étape 5.11 — Utilisateurs et bannissements

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.4](005-04-connexion-inscription-et-mots-de-passe.md), [5.3](005-03-droits-et-perimetre.md), [5.2](005-02-sessions-csrf-et-flash.md), [3.7](003-07-commandes-de-release.md) · **Taille** : M

## Objectif

La page **Utilisateurs**, réservée au super administrateur, valide ou refuse les inscriptions, change les rôles, réinitialise les mots de passe et supprime les comptes, comme en V1. Elle gagne un bouton « Lever le bannissement », qui évite la commande `unban` pour une adresse bannie à tort.

## Existant V1

- **Routes** ([`Kernel.php`](../../../api/src/Kernel.php), groupe `RequireAdmin`, `403` « Page réservée aux administrateurs. ») :
  - `GET /v1/app/users`, `GET /v1/app/users/{id}` ;
  - `POST /v1/app/users/{id}/approve|delete|role|password`.
- **Comptes** ([`UsersController.php`](../../../api/src/Action/Dashboard/UsersController.php), [`users.php`](../../../api/templates/users.php), [`user.php`](../../../api/templates/user.php), [`UserRepository.php`](../../../api/src/Persistence/UserRepository.php)) :
  - `id` absent, de plus de 10 chiffres ou inconnu → `404` « Compte inconnu. ». Journal `[users] <action> par « u »` ;
  - liste : comptes en attente d'abord, du plus ancien au plus récent, puis tous les autres par identifiant (`ORDER BY u.status = 'pending' DESC, IF(u.status = 'pending', u.created_at, NULL), u.username`). Deux sections :
    - « Inscriptions à valider (N) » : Identifiant, Inscrit le, Depuis (`signup_ip`), boutons Valider et Refuser. Confirmation « Refuser l'inscription de « x » ? Le compte est supprimé. » ;
    - « Comptes » : Identifiant (+ « vous », + « mot de passe provisoire »), Rôle (« Super administrateur » ou « Membre »), Organisations, Créé le, Validé le ;
  - validation : « Inscription de « x » validée : ce compte peut maintenant se connecter. », ou « Le compte « x » n'attendait pas de validation. » (erreur), `303` vers `/v1/app/users` ;
  - suppression :
    - « Vous ne pouvez pas supprimer votre propre compte. » ;
    - « Inscription de « x » refusée. » ou « Compte « x » supprimé : il quitte ses organisations, ses équipes et ses listes, et ses jetons sont supprimés (les mails restent). » ;
    - jetons supprimés explicitement, en plus de la cascade ;
  - rôle : « Rôle inconnu. », « Vous ne pouvez pas changer votre propre rôle. », « Rôle inchangé. », « « x » est maintenant administrateur. », ou « « x » est maintenant membre. Les jetons qu'il avait créés pour les listes qu'il ne voit plus sont supprimés. ». La purge se fait dans la transaction de `setRole` ;
  - mot de passe :
    - « Pour votre propre compte, changez votre mot de passe dans « Mon compte ». » ;
    - mot de passe provisoire de `PasswordPolicy::provisional()`, `must_change_password` ;
    - flash `provisional_password` `{id, password}`, « Mot de passe de « x » réinitialisé : ses sessions ouvertes sont fermées. » ;
    - carte « Mot de passe provisoire : transmettez-le à « x ». Il ne sera plus jamais affiché. » ;
  - fiche : Rôle, État, Créé le, Validé le, Mot de passe. « Inscrit depuis » vaut `— (compte créé avec bin/create-admin.php)` sans `signup_ip`. Suivent les organisations du compte et la note « Votre propre rôle et votre compte ne se changent pas ici… ».
- **Bannissements** : aucune page ne les montre. On les lève en SQL ([`LoginThrottle.php`](../../../api/src/Auth/LoginThrottle.php)), ou en V2 avec `amnesic-api unban` ([3.7](003-07-commandes-de-release.md)). Un bannissement est une ligne `login_blocks` avec `username = ''` et `blocked_until IS NULL`.
- **Tests** :
  - [`MembersTest`](../../../api/tests/Http/MembersTest.php) : `testSignUpWaitsForAnAdministrator`, `testAdministratorResetsThePasswordOfAMemberOrAnAdministrator`, `testAdministratorManagesRolesAndAccounts` ;
  - [`UserRepositoryTest`](../../../api/tests/Integration/UserRepositoryTest.php) (part comptes : `testApproveOnlyPendingAccounts`, `testAllListsPendingAccountsFirstWithoutPasswords`, `testSetRole`, `testDeleteLeavesItsOrganizations`, `testDeleteRemovesItsTokensEvenWithoutTheForeignKey` ; le reste en [5.4](005-04-connexion-inscription-et-mots-de-passe.md)).

## Travail à réaliser

1. **Contexte `Amnesic.Accounts`** :
   - `list_all/0` : `ORDER BY status = 'pending' DESC, CASE WHEN status = 'pending' THEN created_at END, username`, avec le nombre d'organisations ;
   - `approve/1` : `UPDATE … SET status = 'active', approved_at = $now WHERE id = $1 AND status = 'pending'`. Zéro ligne → `:not_pending` ;
   - `set_role/2` (`Ecto.Multi`) : mise à jour puis `Amnesic.Tokens.delete_where_creator_lost_access/1` ([4.6](004-06-jetons-et-portee.md)) ;
   - `reset_password/1` (`Ecto.Multi`) :
     - mot de passe tiré par le générateur de `create-admin` ([3.7](003-07-commandes-de-release.md)), haché par `Amnesic.Accounts.Password.hash/1` ;
     - `must_change_password = true` ;
     - suppression de **toutes** les `dashboard_sessions` du compte ([D22](001-01-decisions-architecture.md)) ;
   - `delete/1` (`Ecto.Multi`) : suppression explicite des jetons du compte, puis du compte. Sessions, adhésions et abonnements partent en cascade.
2. **Bannissements** :
   - la fonction métier `unban/1` de [3.7](003-07-commandes-de-release.md) est rangée dans `Amnesic.Accounts.LoginThrottle` ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) ; `amnesic-api unban` et le Dashboard l'appellent tous deux ;
   - `list_bans/0` : lignes `username = ''` et `blocked_until IS NULL`, les plus récentes d'abord ;
   - route `POST /v1/app/users/unban`, champ `ip_key`. Sans `{id}`, elle n'entre pas en conflit avec `/users/:id/…`.
   - Textes de [3.7](003-07-commandes-de-release.md) : « Adresse 203.0.113.10 débannie. » (succès), « Aucun bannissement pour 203.0.113.10. » (erreur). Valeur vide ou de plus de 45 caractères : « Aucun bannissement pour … ». Journal `[users] adresse 203.0.113.10 débannie par « u »`. Un blocage temporaire n'est jamais levé ici. `303` vers `/v1/app/users`.
3. **Contrôleur `AmnesicWeb.Dashboard.UserController`** : `index`, `show`, `approve`, `delete`, `change_role`, `reset_password`, `unban`, derrière `:require_admin` ([5.3](005-03-droits-et-perimetre.md)).
   - Les contrôles se font dans l'ordre V1 : rôle connu, puis soi-même, puis inchangé.
   - Le mot de passe provisoire est posé par `put_one_time/2` ([5.2](005-02-sessions-csrf-et-flash.md)) dans la session de l'administrateur : `{"kind": "provisional_password", "user_id": id, "password": …}`.
   - `show` le prend par `take_one_time(session, "provisional_password")` et l'affiche si `user_id` correspond, même règle que [5.8](005-08-jetons-de-liste.md).
   - Les requêtes qui lisent ou écrivent `one_time` passent `log: false`.
4. **Gabarits** `users/index` et `users/show`, repris de la V1 :
   - nouvelle section « Adresses bannies » à la fin de `index` : tableau Adresse (`<code>`), Bannie le, bouton « Lever le bannissement ». Confirmation « Lever le bannissement de 203.0.113.10 ? Elle pourra de nouveau tenter de se connecter. » Sans ligne : `card empty` « Aucune adresse bannie. » ;
   - « Inscrit depuis » : `— (compte créé avec amnesic-api create-admin)` ([3.7](003-07-commandes-de-release.md)) ;
   - carte du mot de passe provisoire avec le composant `<.copy_field>` de [5.8](005-08-jetons-de-liste.md), écrit ici si cette étape passe avant 5.8.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Routes, textes, confirmations, ordres de contrôle et journaux des comptes | Identiques | — |
| Réinitialisation : sessions fermées à leur requête suivante (empreinte changée) | Lignes `dashboard_sessions` supprimées tout de suite | — ([D22](001-01-decisions-architecture.md)) |
| Rôle → membre : purge des jetons dans la même transaction | Identique | — |
| Débannir en SQL ou en ligne de commande | Aussi par la page Utilisateurs | EC-26 (ajout) |
| « compte créé avec bin/create-admin.php » | « … avec amnesic-api create-admin » | EC-26 (texte, [3.7](003-07-commandes-de-release.md)) |

## Tests

- **HTTP portés** :
  - `testSignUpWaitsForAnAdministrator` (avec [5.4](005-04-connexion-inscription-et-mots-de-passe.md)), `testAdministratorResetsThePasswordOfAMemberOrAnAdministrator`, `testAdministratorManagesRolesAndAccounts`.
- **Contexte** : les 5 cas « comptes » de `UserRepositoryTest` (liste sans hachés, validation, rôle, suppression avec ses jetons).
- **Nouveaux** :
  - réinitialisation → plus aucune ligne `dashboard_sessions` pour ce compte. Le mot de passe provisoire n'est ni dans le cookie ni dans le journal. Il n'est pas consommé par une page de liste. Il est affiché une fois, absent après rechargement et si le cookie d'avant est rejoué ([5.2](005-02-sessions-csrf-et-flash.md)) ;
  - bannissement inséré par une aide de test (`test/support/`, [3.4](003-04-schema-postgresql.md)) → section, bouton, flash, ligne supprimée ; blocage temporaire du même `ip_key` gardé ; `ip_key` inconnu → flash d'erreur ; membre → `403` ;
  - `testATokenFollowsItsCreator` ([5.8](005-08-jetons-de-liste.md)) vert pour ses deux derniers temps (rôle d'instance, suppression) ;
  - tests de [5.3](005-03-droits-et-perimetre.md) marqués « vert à partir de 5.11 ».

## Critères d'acceptation

- [ ] Tests portés et nouveaux verts ; textes V1 identiques, sauf ceux marqués EC-26 dans le tableau des comportements.
- [ ] Une adresse bannie est levée depuis la page Utilisateurs, et peut de nouveau se connecter.
- [ ] L'outil de comparaison de [5.1](005-01-gabarit-design-system-et-securite.md) a été passé sur les pages de l'étape : chaque différence avec la V1 est couverte par le registre de [1.3](001-03-specification-du-contrat-v1.md), ou corrigée.
- [ ] Écart EC-26 à jour au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Points d'attention

- **Tri des identifiants.** L'ordre ICU de `ci_ai` peut différer de `utf8mb4_0900_ai_ci` (à vérifier) : les tests comparent des identifiants ASCII.
- **Dernier administrateur.** On ne peut ni se supprimer ni se rétrograder, donc un administrateur reste toujours. Deux administrateurs peuvent toutefois se rétrograder l'un l'autre en même temps. Comme en V1, `amnesic-api create-admin` répare.
