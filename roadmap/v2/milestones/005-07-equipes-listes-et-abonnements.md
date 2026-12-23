# Étape 5.7 — Équipes, listes et abonnements

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.6 — Organisations, domaines et membres](005-06-organisations-domaines-et-membres.md), [5.5](005-05-accueil-et-mails.md), [3.3](003-03-objets-valeur-et-parseurs.md), [4.6](004-06-jetons-et-portee.md), [4.8](004-08-routes-developpeurs.md) · **Taille** : L

## Objectif

Le Dashboard Phoenix porte les équipes et leurs listes avec leurs règles V1 :
- équipes : création avec un préfixe réservé et définitif, renommage, suppression, membres et managers ;
- listes : création, suppression, adresses et motifs pris dans l'espace de l'équipe, abonnements.

URL, codes, redirections `303`, textes et journaux restent ceux de la V1. Les courses que la V1 laissait ouvertes sont fermées : deux préfixes qui se recouvrent (verrou sur l'organisation), plus de 255 adresses dans une liste (verrou sur la liste), une adresse ou un membre d'équipe ajouté pendant le retrait de son domaine ou de son appartenance à l'organisation (verrou partagé sur l'organisation). L'invariant « une adresse appartient à une seule équipe » tient donc sous la concurrence de la BEAM. L'onglet Jetons d'une liste est traité en [5.8](005-08-jetons-de-liste.md).

## Existant V1

- **Code** :
  - contrôleurs [`TeamsController.php`](../../../api/src/Action/Dashboard/TeamsController.php), [`ListsController.php`](../../../api/src/Action/Dashboard/ListsController.php), et `createTeam` dans [`OrganizationsController.php`](../../../api/src/Action/Dashboard/OrganizationsController.php) ;
  - dépôt [`TeamRepository.php`](../../../api/src/Persistence/TeamRepository.php) ;
  - règles [`Prefix.php`](../../../api/src/Mailpit/Prefix.php) et [`AddressPattern.php`](../../../api/src/Mailpit/AddressPattern.php) ;
  - gabarits [`team.php`](../../../api/templates/team.php) et [`mailing-list.php`](../../../api/templates/mailing-list.php).
- **Routes et droits** (ACL-TEAM). « Voir » l'équipe : en être membre, ou gérer l'organisation. Sinon `404` « Équipe inconnue. » ou « Liste inconnue. » (id au-delà de 10 chiffres compris).

  | Route | Réservée à | Refus |
  |---|---|---|
  | `POST /v1/app/organizations/{id}/teams` | administrateur de l'organisation | `403` « Page réservée aux administrateurs de l'organisation. » |
  | `GET /teams/{id}` (`?tab=mails\|lists\|members\|settings`), `GET /teams/{id}/messages/{messageId}` | qui voit l'équipe | `404` |
  | `POST /teams/{id}/rename`, `/delete`, `/members/role` | administrateur de l'organisation | `403` « Seul un administrateur de l'organisation renomme une équipe. », « … supprime une équipe. », « … nomme ou retire un manager. » |
  | `POST /teams/{id}/members`, `/members/delete`, `/lists` | manager de l'équipe ou au-dessus | `403` « Action réservée aux managers de l'équipe. » |
  | `GET /lists/{id}` (`?tab=mails\|addresses\|tokens`), `GET /lists/{id}/messages/{messageId}`, `POST /lists/{id}/subscribe`, `/unsubscribe` | qui voit l'équipe | `404` |
  | `POST /lists/{id}/delete`, `/addresses`, `/addresses/delete` | manager de l'équipe ou au-dessus | `403` « Action réservée aux managers de l'équipe. » |

- **Création d'équipe** (ORG-TEAMS, DAT-TEAM-01) :
  - le nom passe par `name()`, 100 caractères au plus. Sinon : « Donnez un nom à l'équipe (100 caractères au maximum). » ;
  - le préfixe passe par `Prefix::parse` (`Dev-*` devient `dev-` ; 32 caractères au plus). Sinon : « Préfixe invalide (règle). » ;
  - le dépôt parcourt les équipes de l'organisation (triées par nom) : nom égal en `mb_strtolower`, puis clé unique `ai_ci` → « Une équipe de cette organisation s'appelle déjà « x ». ». Préfixe qui recouvre un autre (`qa-` contre `qa-mobile-` ou `q` ; `qa.` et `qa-` cohabitent) → « Le préfixe « p » recouvre celui d'une autre équipe : une adresse ne peut appartenir qu'à une seule équipe. » ;
  - le contrôle se fait **sans verrou**. Seule l'égalité exacte est garantie, par `uq_organization_prefix` ;
  - succès : `303` vers `/v1/app/teams/{id}`, « Équipe « x » créée : les adresses p*@… lui sont réservées. ».
- **Page d'équipe** (TEAM) :
  - les mails sont restreints à `p*@d` sur chaque domaine ;
  - les candidats à l'ajout sont les membres de l'organisation absents de l'équipe ;
  - l'onglet `settings` n'est ouvert qu'aux administrateurs de l'organisation : pour les autres, `?tab=settings` mène à `mails`.
- **Renommage** (TEAM-RENAME, DAT-TEAM-02) : « Nom inchangé. » si le nom est strictement identique. On peut changer sa propre casse. Autre équipe du même nom sans casse ni accents (`dev` contre `Dév`) : refus. Succès : « Équipe « a » renommée « b ». », `303` vers `?tab=settings`. Le préfixe ne change jamais.
- **Suppression** (TEAM-DELETE) : `303` vers `/organizations/{id}?tab=teams`, « Équipe « x » supprimée, avec ses listes et leurs jetons (les mails restent). Son préfixe « p » est libre. ».
- **Membres d'équipe** (TEAM-MEMBERS, DAT-TEAM-03) :
  - « Rôle inconnu. » ; « Seul un administrateur de l'organisation nomme un manager. » ; « Ce compte n'est pas dans l'organisation : un administrateur de l'organisation doit d'abord l'y ajouter. » ; « « x » est déjà dans l'équipe. » ;
  - succès : « « x » est maintenant manager de l'équipe. » ou « « x » ajouté à l'équipe : il peut s'abonner à ses listes. » ;
  - rôle : « Ce compte n'est pas dans l'équipe. », « Rôle inchangé. », « « x » est maintenant simple membre de l'équipe. ». Les jetons ne sont pas touchés (DAT-TOK-06) ;
  - retrait : « Seul un administrateur de l'organisation retire un manager. ». Puis, en transaction, désabonnement des listes de l'équipe, retrait, purge des jetons. Message : « « x » retiré de l'équipe et de ses listes. Les jetons qu'il avait créés pour les listes qu'il ne voit plus sont supprimés. ».
- **Listes** (TEAM-LISTS, LIST-DELETE, DAT-LIST-01) :
  - « Donnez un nom à la liste (100 caractères au maximum). » ; « Une liste de cette équipe s'appelle déjà « x ». » (sans casse ni accents, garanti par la base seule) ;
  - création : `303` vers `/lists/{id}?tab=addresses`, « Liste « x » créée. Ajoutez-lui maintenant des adresses. » ;
  - suppression : `303` vers `/teams/{id}?tab=lists`, « Liste « x » supprimée, avec ses jetons (les mails restent). ».
- **Adresses et motifs** (LIST-ADDR, DAT-LIST-02, PAT-03, PAT-06, PAT-07) :
  - lecture par `AddressPattern::parse`. Valeur avec `*` invalide : « Motif invalide (un seul joker « * », avant le @). ». Sinon : « Adresse e-mail invalide. » ;
  - hors de l'espace (`Prefix::covers`) : « L'adresse x est hors de l'espace de l'équipe : attendu sous la forme qa-*@d1 ou qa-*@d2. » (« Le motif x … »), ou « …: l'organisation n'a aucun domaine. » ;
  - `exists` passe avant `limit`. Messages : « L'adresse x est déjà dans la liste. », « 255 adresses au maximum par liste : utilisez un motif, ou retirez-en une d'abord. », « Adresse x ajoutée à la liste. » ou « Motif x ajouté à la liste. ». La limite est contrôlée sans verrou ;
  - retrait : valeur normalisée seulement, « Adresse x retirée de la liste. » ou « L'adresse x n'est pas dans la liste. » (et les formes « motif ») ;
  - les anciens motifs à plusieurs jokers restent affichés, comptés et retirables.
- **Abonnements** (LIST-SUB, DAT-LIST-03) :
  - « Seuls les membres de l'équipe s'abonnent à ses listes. » est un flash d'erreur et une `303`, pas un `403`. Un administrateur d'organisation hors de l'équipe ne s'abonne donc pas ;
  - « Vous êtes abonné à « x » : ses mails sont ci-dessous, et sur la page de l'équipe. », « Vous êtes déjà abonné à « x ». », « Vous n'êtes plus abonné à « x ». », « Vous n'étiez pas abonné à « x ». » ;
  - un abonnement ne compte que tant que l'on est membre de l'équipe ([5.3](005-03-droits-et-perimetre.md)).
- **Page de liste** (LIST) :
  - la phrase d'en-tête dépend du cas : abonné, gère et membre, gère seulement, membre, autre ;
  - le tableau donne les adresses et motifs avec leur nombre de mails (`countByAddressAndPattern`, triés octet par octet) ;
  - les abonnés, triés par identifiant, ne sont visibles que des managers.
- **Textes qui citent Mailpit** : boîtes vides de [`team.php`](../../../api/templates/team.php) l.77 et [`mailing-list.php`](../../../api/templates/mailing-list.php) l.109.
- **Journal** : `[organizations] équipe « x » renommée « y » par « u »`, `[organizations] équipe « x » : liste « l » créée par « u »`, etc.
- **Tests** :
  - [`OrganizationsTest`](../../../api/tests/Http/OrganizationsTest.php) : partie « équipes » de `testOrganizationAdministratorManagesMembersAndTeams`, `testOrganizationAdministratorsRenameTeams`, `testTeamManagerManagesMembersAndLists`, `testEachRoleSeesItsOwnShareOfTheMails`, `testOnlyTeamMembersSubscribe`, partie « équipes et listes » de `testOrganizationPagesAreClosedToOtherAccounts` ;
  - [`TeamRepositoryTest`](../../../api/tests/Integration/TeamRepositoryTest.php) (10 tests).

## Travail à réaliser

1. **Routes** du tableau, dans le pipeline « compte connecté » de [5.3](005-03-droits-et-perimetre.md). Les `id` sont validés comme en [5.6](005-06-organisations-domaines-et-membres.md) : `404` « Équipe inconnue. » ou « Liste inconnue. ». Chargement par `AmnesicWeb.Dashboard.Load.team/3` et `list/3` (`:view` ou `:manage`) ; aucun contrôle de droit hors de `Amnesic.Access`. `user_id` vaut `\A[0-9]{1,10}\z`, sinon le message « pas dans l'équipe » ou « pas dans l'organisation » de la V1.
2. **Contexte** (`Amnesic.Organizations`, ou sous-modules `Teams` et `Lists`) :
   - `create_team/3`, en transaction :
     1. `SELECT … FROM organizations WHERE id = $1 FOR UPDATE` ;
     2. lecture des équipes de l'organisation ;
     3. nom égal (égalité `ci_ai`, [D6](001-01-decisions-architecture.md)) → `:name`, puis `Amnesic.Mail.Prefix.overlaps?/2` en Elixir → `:prefix` ;
     4. insertion. Les index uniques (nom, préfixe) restent un filet : leur violation est convertie en `:name` ou `:prefix` par `unique_constraint/3`, et la transaction s'arrête là ;
   - `rename_team/2` : `:unchanged` si `nouveau == ancien` (comparaison Elixir, stricte) ; violation d'unicité → `:name` ; `:renamed`. Ni préfixe, ni membres, ni listes, ni jetons ne changent ;
   - `delete_team/1` : cascades de [3.4](003-04-schema-postgresql.md) ;
   - `add_team_member/3`, en transaction :
     1. `SELECT … FROM organizations WHERE id = $1 FOR SHARE` ;
     2. ligne `organization_members` du compte relue sous ce verrou : absente → `:not_member`, rendu par le message « pas dans l'organisation » de la V1 ;
     3. `INSERT … ON CONFLICT DO NOTHING` ;
   - `set_team_role/3`, sans purge de jetons, comme `add_team_member/3` ;
   - `remove_team_member/2` (`Ecto.Multi`) : désabonnements des listes de l'équipe, retrait, puis `Amnesic.Tokens.delete_where_creator_lost_access/1` ([4.6](004-06-jetons-et-portee.md)) dans la même transaction ;
   - `create_list/2` (unicité `(team_id, name)` en `ci_ai`) et `delete_list/1` ;
   - `add_list_address/2`, en transaction :
     1. `SELECT … FROM organizations WHERE id = $1 FOR SHARE`, puis `SELECT … FROM lists WHERE id = $2 FOR UPDATE` ;
     2. domaines de l'organisation relus sous ce verrou, puis `Amnesic.Mail.Prefix.covers?/3` : hors de l'espace de l'équipe → `:outside`, rendu par le refus de la V1 ;
     3. entrée déjà présente (égalité exacte, colonne en `C`) → `:exists` ;
     4. 255 entrées ou plus → `:limit` ;
     5. `INSERT … ON CONFLICT (list_id, address) DO NOTHING` ;
   - `remove_list_address/2` ;
   - `subscribe/2` et `unsubscribe/2`, qui renvoient un booléen comme la V1 ;
   - lectures : `team_members/1` (managers d'abord, puis identifiant), `lists_for_team/2` (nombres d'adresses et d'abonnés, `subscribed`, tri par nom), `subscribers/1`, `list_entries/1`.

   Le verrou se prend toujours dans l'ordre organisation, équipe, liste ([5.6](005-06-organisations-domaines-et-membres.md)).
3. **Comptes par adresse et motif** : on réutilise la requête de `GET /v1/addresses` de [4.8](004-08-routes-developpeurs.md) (`count_by_address_and_pattern/2`, fusion triée octet par octet). La page de liste ne doit pas avoir sa propre version.
4. **Contrôleurs** :
   - `AmnesicWeb.Dashboard.TeamController` (`show`, `message`, `rename`, `delete`, `add_member`, `change_member_role`, `remove_member`, `create_list`) ;
   - `AmnesicWeb.Dashboard.ListController` (`show`, `message`, `delete`, `add_address`, `remove_address`, `subscribe`, `unsubscribe`) ;
   - action `create_team` dans `OrganizationController`.

   L'ordre des contrôles est celui de la V1 : rôle demandé, puis manager, puis appartenance, puis doublon. Toutes les issues passent par `AmnesicWeb.Flash.put/3` et `AmnesicWeb.Redirect.see_other/2` ([5.2](005-02-sessions-csrf-et-flash.md)). Les adresses sont lues par `Amnesic.Mail.AddressPattern.parse/1` et `normalize/1`, l'espace par `Amnesic.Mail.Prefix.covers?/3` et `pattern/2` ([3.3](003-03-objets-valeur-et-parseurs.md)). Les textes de règle viennent de `rule/0`.
5. **Gabarits HEEx** `team/show`, `list/show`, et formulaire de création dans l'onglet `teams` des paramètres d'organisation :
   - onglets et compteurs, `data-confirm` repris mot pour mot : « Supprimer l'équipe « x » ? Ses listes et leurs jetons sont supprimés. Les mails restent. », « Supprimer la liste « x » ? Ses jetons sont supprimés, ses abonnés ne verront plus ses mails. Les mails restent. », « Retirer « x » de l'équipe ? Il est désabonné de ses listes, et les jetons qu'il a créés pour elles sont supprimés (sauf s'il administre l'organisation). » ;
   - indices (« Dans l'espace de l'équipe seulement : … 255 adresses et motifs au plus. »), étiquette `motif` ;
   - boutons S'abonner et Se désabonner en vrais `POST`.

   L'onglet `mails` et `…/messages/{messageId}` reprennent la boîte et la page de [5.5](005-05-accueil-et-mails.md). Le contexte est `within` = `p*@d` pour une équipe, les entrées de la liste pour une liste. Chaque page s'actualise depuis sa propre URL avec `?auto=1`. L'onglet `tokens` est rempli par [5.8](005-08-jetons-de-liste.md).
6. **Textes neutres** (relus et figés en [9.6](009-06-documentation-de-la-reception.md)) :
   - V1 : « … quelques secondes après leur arrivée dans Mailpit. » ;
   - V2 : « … quelques secondes après leur arrivée sur le serveur de réception. » (équipe et liste).
7. **Journal** : lignes `[organizations] …` identiques à la V1.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| URL, onglets, codes, cibles `303`, textes | Identiques | — |
| Préfixe définitif, normalisé, 32 caractères, sans recouvrement dans l'organisation | Identique, et garanti sous concurrence (verrou sur l'organisation) | EC-28 (course fermée) |
| Nom ou préfixe en conflit : le premier trouvé en parcourant les équipes | Nom d'abord, puis préfixe, sur toutes les équipes | EC-29 (seulement si deux équipes différentes sont en conflit) |
| Noms d'équipe et de liste uniques sans casse ni accents (`dev` = `Dév`) | `ci_ai` | EC-25 ([D6](001-01-decisions-architecture.md)) |
| « Nom inchangé. » seulement si le nom est strictement identique | `==` en Elixir | — |
| 255 entrées par liste, dépassables par des ajouts simultanés ; `exists` avant `limit` | 255 garanti sous verrou ; même ordre | EC-28 (course fermée) |
| `café@x` et `cafe@x` : même entrée (`ai_ci`) | Deux entrées distinctes (colonne en `C`) | EC-05 ([D6](001-01-decisions-architecture.md)) |
| Adresse prise dans un domaine de l'organisation, membre d'équipe pris parmi ses membres : contrôle hors transaction, dépassable par un retrait simultané | Contrôle refait sous le verrou de l'organisation | EC-28 (course fermée) |
| Motifs à plusieurs jokers anciens : lisibles, retirables, plus ajoutables | Identique | — |
| Abonnement réservé aux membres de l'équipe, refus par flash | Identique | — |
| Retrait d'un membre : désabonnements et purge des jetons dans la même transaction | Identique | — |
| Rôle d'équipe changé : jetons intacts | Identique | — |
| Suppression d'une équipe ou d'une liste : les mails restent | Identique | — |
| Boîtes vides citant Mailpit | Texte neutre | EC-26 ([D18](001-01-decisions-architecture.md)) |

## Tests

Tous en CI (`v2-api`, [001-06](001-06-socle-elixir-et-ci.md)).

- **HTTP portés** (`team_controller_test.exs`, `list_controller_test.exs`) : les tests d'`OrganizationsTest` cités plus haut, textes comparés mot pour mot après décodage des entités. `testEachRoleSeesItsOwnShareOfTheMails` dépend de la boîte de [5.5](005-05-accueil-et-mails.md) et du périmètre de [5.3](005-03-droits-et-perimetre.md).
- **Contexte porté** : les 10 tests de `TeamRepositoryTest` :
  - renommage sans toucher au reste, nom d'une autre équipe quelle que soit la casse ou l'accent ;
  - préfixes (même, sous-préfixe, sur-préfixe, `qa.` et `qa-`, autre organisation) ;
  - membres et rôles ; listes, adresses, abonnés, nombres, `subscribed` ; limite de 255 ;
  - retrait qui désabonne ; jetons qui voient leur liste ;
  - suppression qui libère le préfixe ; équipes de la barre latérale ; abonnements d'un compte.
- **Nouveaux**, `RealDbCase`, `:db_reel` :
  - deux créations simultanées de `qa-` et `qa-web-` dans la même organisation → une seule équipe, l'autre `:prefix` ;
  - liste à 250 entrées, 10 ajouts simultanés d'adresses différentes → exactement 255, cinq `:limit` ;
  - 50 fois de suite, ajout d'une adresse pendant le retrait de son domaine ([5.6](005-06-organisations-domaines-et-membres.md)) : pas d'interblocage ; à la fin, aucune adresse de liste hors des domaines de son organisation ;
  - 50 fois de suite, ajout d'un compte à une équipe pendant son retrait de l'organisation ([5.6](005-06-organisations-domaines-et-membres.md)) : pas d'interblocage ; à la fin, aucun membre d'équipe hors de son organisation.
- **Nouveaux**, unitaires et HTTP :
  - renommer `Dev` en `dev` → `:renamed` ; en `Dév` alors qu'une autre équipe s'appelle `dev` → refus ;
  - `café@acme…` puis `cafe@acme…` → deux entrées (EC-05) ;
  - motif ancien `qa-*-*@d` écrit en base par une aide de test (`test/support/`, [3.4](003-04-schema-postgresql.md)), sans la validation → affiché, compté, retiré par le bouton ;
  - `?tab=settings` pour un manager → onglet `mails` ;
  - abonnement refusé à un administrateur d'organisation hors de l'équipe ;
  - aucune page ne contient « Mailpit ».

## Critères d'acceptation

- [ ] Création, renommage, suppression d'équipe ; membres et rôles ; listes, adresses, motifs, abonnements : tests portés verts, textes V1 identiques.
- [ ] Les tests concurrents sur les préfixes, la limite de 255 et les ajouts pendant un retrait passent dix fois de suite en CI.
- [ ] La page de liste utilise la même fonction de comptage que `GET /v1/addresses` (un seul module, vérifié en revue).
- [ ] Un membre retiré de l'équipe perd ses abonnements et, dans la même transaction, les jetons des listes qu'il ne voit plus.
- [ ] L'outil de comparaison de [5.1](005-01-gabarit-design-system-et-securite.md) a été passé sur les pages de l'étape : chaque différence avec la V1 est couverte par le registre de [1.3](001-03-specification-du-contrat-v1.md), ou corrigée.
- [ ] Écarts à jour au registre de [001-03](001-03-specification-du-contrat-v1.md) : EC-25 (collation des noms), EC-26 (texte neutre), EC-28 (courses fermées), EC-29 (ordre nom puis préfixe) ; adresses exactes sous EC-05.

## Points d'attention

- **Verrou de création d'équipe.** Il couvre aussi les retraits de domaine et de membre de [5.6](005-06-organisations-domaines-et-membres.md) (même ligne). Les ajouts d'adresse et de membre d'équipe prennent cette ligne en `FOR SHARE` : ils attendent un retrait en cours, mais ne s'attendent pas entre eux. Une action qui verrouillerait une liste avant son organisation risquerait un interblocage : la règle d'ordre est écrite dans le module.
- **Contrôle des recouvrements.** `Prefix.overlaps?/2` compare en Elixir. Aucune contrainte SQL ne l'exprime : une insertion par une autre voie (`mix contract.seed` de [4.1](004-01-authentification-du-relais.md), qui écrit par les contextes) doit passer par `create_team/3` : la tâche, écrite avant cette fonction, est modifiée ici pour l'appeler. La reprise de [006-02](006-02-reprise-des-donnees.md) fait exception : elle importe tels quels les recouvrements hérités de la V1 et les signale aux administrateurs. Une équipe créée ensuite est contrôlée contre toutes les autres, recouvrements hérités compris.
- **Adresses exactes.** Une liste V1 qui contenait `cafe@x` voyait `café@x`. Avec D6, elle ne le voit plus : changement visible à annoncer (plan de communication de [001-07](001-07-strategie-de-bascule-et-communication.md)).
- **Couverture et domaines.** `Prefix.covers?/3` dépend des domaines de l'organisation au moment de l'ajout. Un domaine retiré vide les listes ([5.6](005-06-organisations-domaines-et-membres.md)) ; un domaine ajouté n'y ajoute rien.
- **Actualisation automatique.** La page de liste est rechargée avec `?auto=1` sur l'onglet `mails` : ce rechargement ne doit pas consommer le jeton affiché une seule fois ([5.8](005-08-jetons-de-liste.md), règle de [5.2](005-02-sessions-csrf-et-flash.md)).
