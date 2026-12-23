# Étape 5.3 — Droits et périmètre

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.2 — Sessions, CSRF et flash](005-02-sessions-csrf-et-flash.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [4.6 — Jetons et portée](004-06-jetons-et-portee.md), [4.8 — Routes développeurs](004-08-routes-developpeurs.md) · **Taille** : M

## Objectif

Le modèle de droits de la V1 est porté avant toute page métier : quatre rôles, rôles relus à chaque requête, périmètre des mails d'un compte, `404` pour une ressource invisible et `403` pour un rôle insuffisant, interdictions sur soi-même. Les pages des étapes 5.5 à 5.11 n'ont plus qu'à appeler ces fonctions. La barre latérale affiche les organisations et les équipes du compte, et la section Administration aux super administrateurs.

## Existant V1

- **Rôles** ([`Access.php`](../../../api/src/Auth/Access.php), ACL-SUPER, ACL-ORG, ACL-TEAM) :
  - super administrateur = `users.role = admin` : voit tout, gère tout ;
  - `canViewOrganization` = super administrateur ou membre de l'organisation ; `canManageOrganization` = super administrateur ou administrateur de l'organisation ;
  - `canManageTeam` = `canManageOrganization` ou manager de l'équipe ; `canViewTeam` = membre de l'équipe ou `canManageOrganization`.
- **Rôles relus** (ACL-LIVE) : chaque appel interroge la base. Une rétrogradation vaut à la requête suivante, sans reconnexion.
- **Section Administration** ([`RequireAdminMiddleware.php`](../../../api/src/Middleware/RequireAdminMiddleware.php), AUTH-ADMIN) : `403` « Page réservée aux administrateurs. ». Pour un super administrateur, [`RequireUserMiddleware.php`](../../../api/src/Middleware/RequireUserMiddleware.php) compte les inscriptions en attente à chaque requête (SES-PENDING).
- **Périmètre des mails** ([`ScopeResolver.php`](../../../api/src/Auth/ScopeResolver.php), [`MailScope.php`](../../../api/src/Auth/MailScope.php), ACL-SCOPE, DAT-VIS-13) :
  - super administrateur → `MailScope::all()` ;
  - sinon, union (`UNION ALL`, une requête) de `*@domaine` pour chaque domaine d'une organisation qu'il administre, de `préfixe*@domaine` pour chaque équipe qu'il manage et chaque domaine de son organisation, et des adresses ou motifs des listes auxquelles il est abonné **tant qu'il est membre de l'équipe de la liste** ;
  - `MailScope` sépare adresses et motifs (`all`, `of`, `isAll`, `isEmpty`, `allows`). Un compte sans rien ne voit aucun mail, sans requête sur les mails.
- **Périmètre d'une page** ([`Context.php`](../../../api/src/Dashboard/Context.php), MAILBOX-ADDR, DAT-VIS-02) : `within` d'une organisation = `*@domaine` de ses domaines, d'une équipe = `préfixe*@domaine`, d'une liste = ses entrées. Il s'ajoute au périmètre du compte par un **ET**.
- **`404` contre `403`** (ACL-404-403) :
  - ID d'URL accepté si `ctype_digit` et 10 chiffres au plus, sinon traité comme inconnu ;
  - ressource inconnue ou invisible → `404` : « Organisation inconnue. », « Équipe inconnue. », « Liste inconnue. », « Mail inconnu. », « Compte inconnu. », « Jeton inconnu. » ;
  - visible mais rôle insuffisant → `403` : « Page réservée aux administrateurs de l'organisation. », « Action réservée aux super administrateurs. », « Action réservée aux managers de l'équipe. », et les textes propres à chaque action ([`OrganizationsController.php`](../../../api/src/Action/Dashboard/OrganizationsController.php), [`TeamsController.php`](../../../api/src/Action/Dashboard/TeamsController.php), [`ListsController.php`](../../../api/src/Action/Dashboard/ListsController.php)).
- **Interdictions sur soi-même** (ACL-SELF) : un administrateur d'organisation ne change pas son propre rôle et ne se retire pas de l'organisation ; un super administrateur le peut. Dans Utilisateurs, un super administrateur ne se supprime pas, ne change pas son rôle global et ne réinitialise pas son propre mot de passe.
- **Navigation** ([`Navigation.php`](../../../api/src/Dashboard/Navigation.php), LAYOUT, NAV-ERR) :
  - une section par organisation **dont le compte est membre**, super administrateur compris, triée par nom ;
  - équipes : toutes si le compte gère l'organisation, sinon les siennes, triées par nom puis ID ; entrée « Paramètres » si le compte gère ;
  - une erreur de calcul écrit `[dashboard] barre latérale indisponible : …`, et la page s'affiche sans organisation.
- **Tests** : [`ScopeResolverTest`](../../../api/tests/Integration/ScopeResolverTest.php) (7), [`MailScopeTest`](../../../api/tests/Unit/Auth/MailScopeTest.php) (3) ; dans [`NavigationTest`](../../../api/tests/Http/NavigationTest.php), `testSidebarShowsTheAccountsOrganizationsAndTeams`, `testSidebarFollowsTheAccountsTeams`, `testErrorPagesRecheckTheSessionBeforeShowingOrganizations` ; dans [`MembersTest`](../../../api/tests/Http/MembersTest.php), `testMemberCannotOpenAdministratorPages`, `testDemotedAdministratorLosesAccessImmediately`.

## Travail à réaliser

1. **Périmètre partagé.** Réutiliser le module de périmètre créé en [4.6](004-06-jetons-et-portee.md) pour les jetons (`Amnesic.MailScope`, nom confirmé par 4.6) : `all/0`, `of/1`, `all?/1`, `empty?/1`, `allows?/2`. Les motifs y sont reconnus par `Amnesic.Mail.AddressPattern.pattern?/1` ([3.3](003-03-objets-valeur-et-parseurs.md)). Ne pas en créer un second : le Dashboard et l'API doivent voir les mêmes mails pour une même liste.
2. **`Amnesic.Scope.Resolver.for_user/1`** : la requête `UNION ALL` V1 en Ecto ou SQL brut, sur les tables renommées. Elle concatène `préfixe || '*@' || domaine`, sans collation `ci_ai` en jeu ([D6](001-01-decisions-architecture.md)). Le super administrateur court-circuite la requête. Le résultat passe par `MailScope.of/1`, qui dédoublonne.
3. **`Amnesic.Scope.within/1`** pour `{:organization, id}`, `{:team, id}` et `{:list, id}`. Il rend une liste d'entrées que les requêtes de mails de [4.8](004-08-routes-developpeurs.md) reçoivent en option `within:`. Cette option est ajoutée ici à `Amnesic.Messages.list/2` et `find/2` : une condition **ET** de plus, sans changer le comportement des routes développeurs.
4. **`Amnesic.Access`** :
   - `super_admin?/1` ; `can_view_organization?/2`, `can_manage_organization?/2`, `can_view_team?/2`, `can_manage_team?/2` ;
   - chaque fonction relit la base, sans mémoïsation entre requêtes ni dans le cookie. Une requête peut garder ses résultats dans `conn.assigns`, jamais au-delà ;
   - règles ACL-SELF en fonctions nommées (`may_change_own_org_role?/2`, `may_leave_organization?/2`, `may_act_on_account?/2`), appelées par [5.6](005-06-organisations-domaines-et-membres.md) et [5.11](005-11-utilisateurs-et-bannissements.md).
5. **Chargement des ressources** (`AmnesicWeb.Dashboard.Load`) : `organization(conn, id, :view | :manage | :super)`, `team(conn, id, :view | :manage)`, `list(conn, id, :view | :manage)`, `user(conn, id)`.
   - Un ID qui ne respecte pas `\A[0-9]{1,10}\z` est traité comme inconnu. Les clés sont des `bigint` ([3.4](003-04-schema-postgresql.md)) : 10 chiffres tiennent toujours.
   - L'ordre V1 est gardé : `404` d'abord (inconnu ou invisible), puis `403`, avec les textes exacts de l'inventaire.
   - Les erreurs sont levées sous forme d'exceptions (`AmnesicWeb.Dashboard.NotFound`, `Forbidden`) portant le message. [5.1](005-01-gabarit-design-system-et-securite.md) les rend.
6. **Pipeline `:require_admin`** (`AmnesicWeb.Plugs.RequireAdmin`) après `:require_user` : `403` « Page réservée aux administrateurs. ». Il porte sur `/organizations` (liste et création), `/users`, `/users/{id}` et ses actions, `/status`, comme le groupe admin de [`Kernel.php`](../../../api/src/Kernel.php). Le routeur reprend ainsi les quatre groupes V1 : public, compte avec mot de passe provisoire (`:require_user_provisional`), compte connecté (`:require_user`, [5.2](005-02-sessions-csrf-et-flash.md)) et super administrateur.
7. **Navigation** (`AmnesicWeb.Dashboard.Navigation.sections/1`) :
   - organisations dont le compte est membre, `ORDER BY name, id` ; équipes visibles, `ORDER BY name, id` ;
   - `manage` = super administrateur ou administrateur de l'organisation ;
   - compteur `pending_users` pour un super administrateur, compté à chaque requête non automatique ;
   - en cas d'exception, ligne `[dashboard] barre latérale indisponible : …` (texte V1 au catalogue `Amnesic.Log`) et sections vides, sans faire échouer la page.
8. **Pages d'erreur.** Pour une `4xx` avec un compte revalidé ([5.2](005-02-sessions-csrf-et-flash.md)), la barre latérale est calculée avec les rôles **du moment**. Une `5xx` n'en calcule pas ([5.1](005-01-gabarit-design-system-et-securite.md)).
9. **Mails hors contexte** (MSG-CTX-GAP) : `/messages/{id}/html` et `/messages/{id}/parts/{partId}` vérifient le périmètre global du compte, pas le contexte de la page qui les affiche. C'est équivalent en sécurité, puisque le périmètre est le même. Le choix est gardé ; il n'y a pas d'écart (comportement identique à la V1).

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Quatre rôles et leurs droits (ACL-SUPER, ACL-ORG, ACL-TEAM) | Identique | — |
| Rôles relus à chaque requête (ACL-LIVE) | Identique | — |
| Périmètre = union des domaines, préfixes et abonnements valides (ACL-SCOPE) | Identique, même module que les jetons | — |
| Adresse d'une liste comparée sans accents (`cafe` = `café`) | Comparaison exacte | EC-05 ([D6](001-01-decisions-architecture.md)) |
| `within` ajouté par ET (DAT-VIS-02) | Identique | — |
| `404` avant `403`, textes exacts (ACL-404-403) | Identique | — |
| ID d'URL : chiffres, 10 au plus | Identique | — |
| Interdictions sur soi-même (ACL-SELF) | Identique ; un super administrateur peut changer son propre rôle dans une organisation | — |
| `403` « Page réservée aux administrateurs. » (AUTH-ADMIN) | Identique | — |
| Barre latérale : organisations du compte, tri par nom, « Paramètres », compteur d'attente (LAYOUT, SES-PENDING) | Identique ; tri ICU de niveau 1 | EC-25 (ordre ICU de deux noms proches, paires relevées par E6) |
| Barre sans organisation en cas d'erreur (NAV-ERR) | Identique | — |
| `/html` et `/parts` sur le périmètre global (MSG-CTX-GAP) | Identique, choix confirmé | — |

## Tests

- **Portés** (ExUnit ; `ScopeResolverTest` sur base réelle `:db_reel`, [001-06](001-06-socle-elixir-et-ci.md)) :
  - les 7 cas de `ScopeResolverTest`, dont « un abonnement ne compte que tant que l'on est dans l'équipe » et « des rôles dans plusieurs organisations s'additionnent » ;
  - les 3 cas de `MailScopeTest`, partagés avec [4.6](004-06-jetons-et-portee.md) ;
  - `testSidebarShowsTheAccountsOrganizationsAndTeams`, `testSidebarFollowsTheAccountsTeams`, ici sur la page `/v1/app` de [5.2](005-02-sessions-csrf-et-flash.md). Le premier visite aussi des pages d'organisation, d'équipe, de liste, de mail et d'utilisateurs : il est vert en entier à partir de [5.11](005-11-utilisateurs-et-bannissements.md), 5.5 à 5.7 livrées ;
  - `testErrorPagesRecheckTheSessionBeforeShowingOrganizations` : un compte retiré d'une organisation ne la voit plus dans la barre d'une page `404`. Ses contrôles sur `/lists/{id}/tokens` et `/users` sont verts à partir de [5.8](005-08-jetons-de-liste.md) et [5.11](005-11-utilisateurs-et-bannissements.md) ;
  - `testMemberCannotOpenAdministratorPages` : `403` sur `/organizations`, `/users`, `/status`. Ici, `:require_admin` est testé sur une route de test, déclarée dans un routeur de `test/support/`. Le test V1 est vert à partir de [5.11](005-11-utilisateurs-et-bannissements.md), [5.6](005-06-organisations-domaines-et-membres.md) et [5.9](005-09-page-statut.md) livrées ;
  - `testDemotedAdministratorLosesAccessImmediately`, ici sur la même route de test, rôle changé en base ; vert sur les vraies pages à partir de [5.11](005-11-utilisateurs-et-bannissements.md) ;
  - `testWithinRestrictsTheMailsOfAPageToItsAddressesAndPatterns` de `MessageRepositoryTest`, sur `Messages.list/2` et `find/2` avec l'option `within:` (`DataCase`).
- **Nouveaux** :
  - matrice rôle × ressource × action (voir, gérer, super) : pour chaque case, `200`, `403` ou `404` attendu, avec le texte. Elle est jouée ici sur `Amnesic.Access` et sur `Load`, par des routes de test ;
  - organisation demandée avec un ID absent, l'ID d'une organisation dont le compte n'est pas membre, `00000000001` et `99999999999` : même `404` « Organisation inconnue. », ici par `Load` ; avec `abc` : `404` générique du routeur ([5.1](005-01-gabarit-design-system-et-securite.md)). Vert sur la page d'une organisation à partir de [5.6](005-06-organisations-domaines-et-membres.md) ;
  - pour un jeton de liste ([4.6](004-06-jetons-et-portee.md)) et pour un membre abonné à cette liste, le même jeu de mails est visible (test croisé API / Dashboard) ;
  - adresse de liste `café@…` : un mail à `cafe@…` n'est pas visible ;
  - barre latérale avec une base qui lève une exception pendant `sections/1` : page servie, ligne de journal présente ;
  - compteur d'attente absent pour un compte non super administrateur.

## Critères d'acceptation

- [ ] Les tests portés et la matrice passent en CI.
- [ ] Le test croisé API / Dashboard passe : un seul module de périmètre est utilisé.
- [ ] En préproduction, un administrateur d'organisation rétrogradé par un super administrateur perd l'accès aux Paramètres à sa requête suivante (vérifiable à partir de [5.6](005-06-organisations-domaines-et-membres.md)).
- [ ] Au registre de [001-03](001-03-specification-du-contrat-v1.md), EC-05 cite le test de la liste `café@…` et EC-25 l'ordre de la barre latérale.

## Points d'attention

- L'ordre `ORDER BY name` sur une colonne `ci_ai` suit ICU niveau 1 ; MySQL suivait `utf8mb4_0900_ai_ci`. Les deux appliquent l'UCA, mais l'ordre de deux noms qui ne diffèrent que par la casse ou les accents peut changer (à vérifier) : le second critère `id` rend l'ordre stable.
- La relecture des rôles coûte quelques requêtes par page. Elles restent courtes (index sur `user_id` des tables de membres) et sont mesurées avec les pages de [5.5](005-05-accueil-et-mails.md).
- La V1 contrôle qu'un compte est membre de l'organisation avant de l'ajouter à une équipe ([`TeamsController.php`](../../../api/src/Action/Dashboard/TeamsController.php)), mais sans verrou : un retrait simultané peut laisser un membre d'équipe hors de l'organisation. [5.7](005-07-equipes-listes-et-abonnements.md) ferme cette course (EC-28). Le périmètre ne le contrôle pas : la reprise ([6.2](006-02-reprise-des-donnees.md)) compte ces cas.
- La V1 confondait `cafe` et `café` dans les adresses des listes. Les contrôles d'avant import de la reprise signalent les listes qui comptaient sur cette confusion ([006-02](006-02-reprise-des-donnees.md)), et la liste est remise à la communication.
