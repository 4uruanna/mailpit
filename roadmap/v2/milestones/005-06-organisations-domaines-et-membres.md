# Étape 5.6 — Organisations, domaines et membres

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.3 — Droits et périmètre](005-03-droits-et-perimetre.md), [5.5 — Accueil et mails](005-05-accueil-et-mails.md), [3.3](003-03-objets-valeur-et-parseurs.md), [3.4](003-04-schema-postgresql.md), [4.6](004-06-jetons-et-portee.md) · **Taille** : M

## Objectif

Sous `/v1/app/organizations…`, le Dashboard Phoenix fait tout ce que fait la V1 pour les organisations. Les super administrateurs les créent, les listent, les suppriment et leur donnent des domaines. Les administrateurs d'organisation gèrent les membres et leurs rôles. URL, codes, redirections `303`, textes des flashs et lignes de journal restent ceux de la V1. Deux changements volontaires : les courses sur les domaines sont fermées par un verrou sur la ligne de l'organisation, et les textes d'aide ne citent plus Mailpit. Les aides sur les domaines disent vrai des deux côtés de la bascule de la réception : avant le jalon 9, Mailpit n'accepte un domaine que si sa regex, tenue à la main, le couvre ; à partir du jalon 9, Postfix lit les domaines saisis ici dans PostgreSQL dès leur ajout ([D20](001-01-decisions-architecture.md)). Pour le vérifier : les tests portés de `OrganizationsTest` et `OrganizationRepositoryTest` sont verts, ainsi que les tests concurrents ajoutés ici.

## Existant V1

- **Routes** ([`api/src/Kernel.php`](../../../api/src/Kernel.php), contrôleur [`OrganizationsController.php`](../../../api/src/Action/Dashboard/OrganizationsController.php), dépôt [`OrganizationRepository.php`](../../../api/src/Persistence/OrganizationRepository.php)) :

  | Route | Réservée à | Refus |
  |---|---|---|
  | `GET`, `POST /v1/app/organizations` (liste, création) | super administrateur (groupe `RequireAdmin`) | `403` « Page réservée aux administrateurs. » |
  | `GET /organizations/{id}` (`?tab=mails\|teams`), `GET /organizations/{id}/messages/{messageId}` | membre de l'organisation ou super administrateur | `404` « Organisation inconnue. » |
  | `GET /organizations/{id}/settings` (`?tab=domains\|members\|teams`), `POST …/members`, `…/members/role`, `…/members/delete` | administrateur de l'organisation ou super administrateur | `403` « Page réservée aux administrateurs de l'organisation. » |
  | `POST …/delete`, `…/domains`, `…/domains/delete` | super administrateur | `403` « Action réservée aux super administrateurs. » |

  `{id}` suit `[0-9]+` dans la route : sinon, pas de route (`404` « Page introuvable »). Au-delà de 10 chiffres, le contrôleur répond `404` « Organisation inconnue. ». Le `404` passe toujours avant le `403` (ACL-404-403). `POST …/teams` (création d'équipe) est traité en [5.7](005-07-equipes-listes-et-abonnements.md).
- **Création** (ORG-CREATE, DAT-ORG-01) :
  - le nom est normalisé par `name()` : `preg_replace('/[\p{C}\s]+/u', ' ')`, puis `trim`, 100 caractères au plus (`mb_strlen`). Sinon : « Donnez un nom à l'organisation (100 caractères au maximum). » ;
  - le domaine est lu par [`Domain::parse`](../../../api/src/Mailpit/Domain.php) (` @Acme.Mail.Test.fr ` devient `acme.mail.test.fr`). Sinon : « Nom de domaine invalide : attendu sous la forme acme.mail.mondomaine.fr. » ;
  - organisation et premier domaine sont créés dans une transaction. Nom pris, sans casse ni accents : « Une organisation s'appelle déjà « x ». ». Domaine pris : « Le domaine d appartient déjà à une organisation. » ;
  - succès : `303` vers `/v1/app/organizations/{id}/settings?tab=members`, « Organisation « x » créée : elle reçoit les mails de *@d. Ajoutez-lui maintenant un administrateur. ».
- **Pages** :
  - *Administration › Organisations* liste toutes les organisations, triées par nom, avec leurs nombres de membres et d'équipes et le rôle du compte ;
  - la page d'une organisation a deux onglets. `mails` (défaut) montre la boîte de [5.5](005-05-accueil-et-mails.md), restreinte à `*@d` pour chacun de ses domaines. `teams` montre toutes les équipes pour qui gère l'organisation, ses seules équipes pour un simple membre. Un onglet inconnu ramène à l'onglet par défaut ;
  - les paramètres ([`organization-settings.php`](../../../api/templates/organization-settings.php)) ont trois onglets avec leurs nombres : `domains` (défaut), `members` (administrateurs d'abord, puis par identifiant), `teams`. Chaque formulaire ramène à son onglet ;
  - un super administrateur qui n'est pas membre voit le fil d'Ariane « Administration › Organisations › … ». Il n'a pas de section de l'organisation dans la barre latérale (NavigationTest).
- **Domaines** (ORG-DOMAINS, DAT-ORG-02, DAT-ORG-03) :
  - ajout : `'mine'` passe avant la limite. Messages : « Le domaine d est déjà à cette organisation. », « … appartient déjà à une autre organisation. », « 20 domaines au maximum par organisation. », « Domaine d ajouté : l'organisation reçoit les mails de *@d. » ;
  - le contrôle puis l'insertion se font **hors transaction**. La limite de 20 peut donc être dépassée par deux ajouts simultanés. L'unicité, elle, est garantie par la clé primaire `domain` ;
  - retrait : si l'organisation n'a que ce domaine, « Une organisation garde au moins un domaine : ajoutez-en un autre avant de retirer celui-ci. ». Ce contrôle est fait dans le contrôleur, hors transaction : deux retraits simultanés peuvent vider l'organisation. Domaine absent : « Ce domaine n'est pas à cette organisation. ». Sinon, dans une transaction, le domaine part avec les adresses et motifs des listes de ses équipes dont la partie après le **dernier** `@` est ce domaine (`SUBSTRING_INDEX`) : « Domaine d retiré : ses adresses quittent les listes des équipes (les mails restent). » ;
  - les administrateurs voient aussitôt les mails déjà reçus du domaine : le périmètre est relu à chaque requête.
- **Membres** (ORG-MEMBERS, DAT-ORG-04, ACL-SELF) :
  - ajout : le rôle est contrôlé **avant** le compte (« Rôle inconnu. »). L'identifiant est lu par `mb_strtolower(trim())`, et le compte doit être actif : « Aucun compte actif « x » : la personne doit d'abord créer son compte, et un super administrateur le valider. ». Déjà membre : « « x » est déjà dans l'organisation. ». Succès : « « x » est maintenant administrateur de l'organisation. » ou « « x » ajouté à l'organisation : il peut rejoindre ses équipes. » ;
  - rôle : « Rôle inconnu. », « Ce compte n'est pas dans l'organisation. », « Vous ne pouvez pas changer votre propre rôle. » (sauf pour un super administrateur), « Rôle inchangé. » (flash de succès), puis « … administrateur de l'organisation. » ou « « x » est maintenant simple membre de l'organisation. Les jetons qu'il avait créés pour les listes qu'il ne voit plus sont supprimés. » ;
  - retrait : « Vous ne pouvez pas vous retirer vous-même de l'organisation. » (sauf super administrateur). Dans une transaction : désabonnement des listes de l'organisation, retrait de ses équipes, retrait de l'organisation, purge des jetons. Message : « « x » retiré de l'organisation, de ses équipes et de leurs listes. Les jetons qu'il avait créés pour les listes qu'il ne voit plus sont supprimés. ».
- **Suppression** (ORG-DELETE, DAT-ORG-05) : une seule requête ; les cascades emportent domaines, membres, équipes, listes, adresses, abonnés et jetons. `303` vers `/v1/app/organizations`, « Organisation « x » supprimée, avec ses équipes, leurs listes et leurs jetons (les mails restent). ».
- **Journal** : `[organizations] organisation « x » créée, domaine d par « u »`, `… : domaine d ajouté`, `… : « y » devient admin`, etc.
- **Acceptation SMTP** (DOM-02, DOM-03 de l'inventaire 06, [Brancher un domaine](../../../api/README.md#brancher-un-domaine)) : attribuer un domaine à une organisation ne fait que **répartir** les mails déjà reçus. Pour que ses mails arrivent, il faut un enregistrement MX vers le serveur ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations)) et que la regex `MP_SMTP_ALLOWED_RECIPIENTS` de Mailpit l'accepte, modifiée à la main puis `systemctl restart mailpit` ([Partie 1](../../../docs/mailpit/01-podman.md#plusieurs-domaines)). La regex du tutoriel accepte tous les sous-domaines du domaine de test ; celle retenue en production, un seul niveau (à vérifier sur la machine). Un domaine retiré du Dashboard reste accepté par Mailpit (EC-21).
- **Textes qui citent Mailpit** : aide de création ([`organizations.php`](../../../api/templates/organizations.php) l.40, avec `MP_SMTP_ALLOWED_RECIPIENTS`) ; aide des domaines ([`organization-settings.php`](../../../api/templates/organization-settings.php) l.80) ; boîte vide ([`organization.php`](../../../api/templates/organization.php) l.62). La V1 les garde jusqu'à son retrait : sa réception ne change pas avant le jalon 9.
- **Tests** :
  - [`OrganizationsTest`](../../../api/tests/Http/OrganizationsTest.php) : `testSuperAdministratorCreatesOrganizationsAndGivesThemDomains`, `testOnlyASuperAdministratorCreatesDeletesAndGivesDomains`, partie « membres » de `testOrganizationAdministratorManagesMembersAndTeams`, `testOrganizationSettingsAreSplitIntoTabs`, partie « organisations » de `testOrganizationPagesAreClosedToOtherAccounts` ;
  - [`OrganizationRepositoryTest`](../../../api/tests/Integration/OrganizationRepositoryTest.php) (8 tests).

## Travail à réaliser

1. **Routes** dans le `scope "/v1/app"` de [5.1](005-01-gabarit-design-system-et-securite.md) :
   - liste et création derrière le pipeline super administrateur de [5.3](005-03-droits-et-perimetre.md) ;
   - le reste derrière le pipeline « compte connecté » ;
   - un plug commun valide `id` par `\A[0-9]{1,10}\z`. S'il échoue, `404` « Organisation inconnue. ». Un segment non numérique ne correspond à aucune route (`404` « Page introuvable »), comme en V1.
2. **`Amnesic.Text.trim/1` et `Amnesic.Text.clean_name/2`** (complètent [3.3](003-03-objets-valeur-et-parseurs.md), dont `normalize/1` met aussi en minuscules) :
   - `trim/1` retire en tête et en fin les six caractères de `trim` PHP (espace, `\t`, `\n`, `\r`, `\0`, `\x0B`), sans rien changer d'autre ; [5.8](005-08-jetons-de-liste.md) la réutilise pour les noms de jetons ;
   - `clean_name/2` : `Regex.replace(~r/[\p{C}\s]+/u, valeur, " ")`, puis `trim/1` ;
   - longueur comptée par `Amnesic.Text.length/1` (points de code) ;
   - renvoie `{:ok, nom}` ou `:error`. Réutilisée par [5.7](005-07-equipes-listes-et-abonnements.md) pour les équipes et les listes.
3. **Contexte `Amnesic.Organizations`** (schémas de [3.4](003-04-schema-postgresql.md)) :
   - `create/2` (`Ecto.Multi`) : insertion de l'organisation (unicité `ci_ai`, [D6](001-01-decisions-architecture.md)), puis du domaine (clé primaire). Renvoie `{:error, :name}` ou `{:error, :domain}` après retour arrière ;
   - `list_all/0`, `list_for_user/1` et `members/1`, avec les tris V1 (voir Points d'attention) ;
   - `add_domain/2`, en transaction :
     1. `SELECT id FROM organizations WHERE id = $1 FOR UPDATE` ;
     2. propriétaire actuel → `:mine` ou `:taken` ;
     3. 20 domaines ou plus déjà → `:limit` (V1 : `count >= MAX_DOMAINS`) ;
     4. `INSERT … ON CONFLICT (domain) DO NOTHING RETURNING domain`. Sans ligne renvoyée, on relit le propriétaire → `:mine` ou `:taken`, sans exception qui annulerait la transaction ;
   - `remove_domain/2`, même verrou, dans la même transaction : `:last` si ce domaine est le seul, `:not_found` s'il n'est pas à elle. Sinon, suppression du domaine et des `list_addresses` des équipes de l'organisation dont `substring(address from '[^@]*$')` vaut le domaine. Colonne en `C` : une expression régulière y est permise ;
   - `add_member/3` : `INSERT … ON CONFLICT DO NOTHING`, `false` si déjà membre ;
   - `set_member_role/3` et `remove_member/2` : un `Ecto.Multi` qui se termine par la purge « le jeton suit son créateur » (`Amnesic.Tokens.delete_where_creator_lost_access/1`, [4.6](004-06-jetons-et-portee.md)) dans la même transaction ;
   - `delete/1` : une seule requête, cascades de [3.4](003-04-schema-postgresql.md).

   Ordre des verrous, commun à [5.7](005-07-equipes-listes-et-abonnements.md) : organisation, puis équipe, puis liste.
4. **Contrôleur `AmnesicWeb.Dashboard.OrganizationController`** : `index`, `create`, `show`, `message`, `settings`, `delete`, `add_domain`, `remove_domain`, `add_member`, `change_member_role`, `remove_member`.
   - L'organisation est chargée par `AmnesicWeb.Dashboard.Load.organization/3` (`:view`, `:manage` ou `:super`) de [5.3](005-03-droits-et-perimetre.md), qui lève le `404` ou le `403` avec le texte V1.
   - Les contrôles se font dans l'ordre V1 : rôle avant compte, soi-même avant « inchangé ».
   - Chaque issue métier passe par le flash et la redirection `AmnesicWeb.Redirect.see_other/2` de [5.2](005-02-sessions-csrf-et-flash.md).
   - L'identifiant d'un membre est normalisé par `Amnesic.Text.normalize/1`. On cherche le compte par égalité sur `users.username` (`ci_ai`) ; il doit être `active`. `user_id` vaut `\A[0-9]{1,10}\z`, sinon « Ce compte n'est pas dans l'organisation. ».
5. **Gabarits HEEx** `index`, `show`, `settings`, repris de la V1 balise pour balise :
   - titres `<h1>Acme <span class="tag accent">administrateur</span></h1>` et `<h1>Paramètres</h1>` ;
   - onglets avec `aria-current`, compteurs et `data-confirm` de suppression ;
   - vrais formulaires `POST` avec jeton CSRF, aucun script ni style en ligne ([D13](001-01-decisions-architecture.md)).

   L'onglet `mails` et `…/messages/{messageId}` utilisent la boîte et la page de mail de [5.5](005-05-accueil-et-mails.md), avec le contexte construit ici : `within`, fil d'Ariane, membre ou non. L'onglet `teams` des paramètres liste les équipes ; son formulaire de création vient avec [5.7](005-07-equipes-listes-et-abonnements.md).
6. **Textes neutres**, relus et figés en [9.6](009-06-documentation-de-la-reception.md). Les aides sur les domaines et les confirmations de retrait ont deux versions, car l'acceptation SMTP change au jalon 9 :

   | Où | V1 | V2 jusqu'au jalon 9 (Mailpit reçoit) | V2 à partir du jalon 9 (posée par 9.6) |
   |---|---|---|---|
   | Aide de création | « … ses mails doivent déjà arriver dans Mailpit (enregistrement MX, et `MP_SMTP_ALLOWED_RECIPIENTS`). » | « Un sous-domaine du domaine de test, ou tout autre domaine : ses mails doivent déjà arriver sur le serveur de réception (enregistrement MX vers le serveur, domaine accepté par le serveur). » | « Un sous-domaine du domaine de test, ou tout autre domaine : le serveur de réception accepte ses mails dès la création ; il lui faut seulement un enregistrement MX vers le serveur. » |
   | Aide des domaines | « Ses mails doivent déjà arriver dans Mailpit : … `MP_SMTP_ALLOWED_RECIPIENTS`. 20 domaines au plus. » | « Ses mails doivent déjà arriver sur le serveur de réception : enregistrement MX vers le serveur, et domaine accepté par le serveur (à demander à son administrateur). 20 domaines au plus. » | « Le serveur de réception accepte les mails d'un domaine dès son ajout ici : il lui faut seulement un enregistrement MX vers le serveur. Dès son retrait, ils sont refusés (erreur 550 à l'expéditeur), sauf pour un sous-domaine direct du domaine de test. 20 domaines au plus. » |
   | Confirmation de retrait d'un domaine | « Retirer le domaine d ? Ses adresses quittent les listes des équipes. Les mails restent. » | identique | « … Les mails restent. Ses nouveaux mails seront refusés (550), sauf pour un sous-domaine direct du domaine de test. » |
   | Confirmation de suppression d'une organisation | « Supprimer l'organisation « x » ? Ses équipes, leurs listes et leurs jetons sont supprimés. Les mails restent. » | identique | « … Les mails restent. Les nouveaux mails vers ses domaines seront refusés (550), sauf pour un sous-domaine direct du domaine de test. » |
   | Boîte vide | « … après leur arrivée dans Mailpit. » | « … après leur arrivée sur le serveur de réception. » | identique |

   La première version reste vraie entre la bascule ([9.3](009-03-bascule-de-production.md)) et 9.6 : le domaine est alors accepté sans rien demander, la démarche devient seulement inutile ; les confirmations ne préviennent pas encore du refus, sans rien dire de faux. Les deux versions sont dans le code dès cette étape. Un seul réglage de l'application choisit celle qui est rendue : `config :amnesic, :reception_postfix` dans `config/config.exs` (booléen, nom à fixer), lu au rendu, `false` jusqu'à 9.6, qui le passe à `true`. [5.10](005-10-documentation-integree.md) s'en sert aussi.
7. **Journal** : mêmes lignes `[organizations] … par « u »` par `Logger.info`, préfixe du catalogue de [3.1](003-01-projet-configuration-et-journal.md).

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| URL, onglets, `303` et cibles de redirection, textes des flashs | Identiques | — |
| `404` « Organisation inconnue. » avant tout `403`, id de plus de 10 chiffres | Identique | — |
| Nom unique sans casse ni accents (`Acme` = `acmé`) | `ci_ai` ([D6](001-01-decisions-architecture.md)) ; les classes d'équivalence ICU peuvent différer de MySQL | EC-25 ([D6](001-01-decisions-architecture.md)) |
| Domaine unique, en minuscules, `mine` avant `limit` | Identique (clé primaire en `C`) | — |
| 20 domaines, dépassables par deux ajouts simultanés | 20 au plus, garanti par le verrou sur l'organisation | EC-28 (course fermée) |
| Au moins un domaine, sauf course entre deux retraits | Garanti sous verrou | EC-28 (course fermée) |
| Retrait d'un domaine : adresses des listes après le dernier `@` | Identique | — |
| Pas de changement de rôle ni de retrait de soi (sauf super administrateur) | Identique | — |
| Retrait ou rétrogradation : purge des jetons dans la même transaction | Identique (`Ecto.Multi`) | — |
| Suppression : les mails restent | Identique | — |
| Aides citant Mailpit et `MP_SMTP_ALLOWED_RECIPIENTS` | Textes neutres (« serveur de réception »), en deux versions (point 6) | EC-26 ([D18](001-01-decisions-architecture.md)) |
| Confirmations de retrait d'un domaine et de suppression d'une organisation | Identiques jusqu'au jalon 9 ; ensuite, elles préviennent du refus en `550` (point 6) | EC-26, suite d'EC-21 |
| Domaine ajouté ou retiré : aucun effet sur l'acceptation SMTP (DOM-03) | Identique jusqu'au jalon 9 ; ensuite, accepté ou refusé par Postfix dès la requête suivante, lu dans la vue de [4.10](004-10-vue-des-domaines-acceptes.md) | EC-21, EC-22 (vérifiés en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et [9.1](009-01-recette-de-bout-en-bout.md)) |
| Journal `[organizations]` | Identique, dans journald | — |

## Tests

Les tests tournent en CI dans le job `v2-api` ([001-06](001-06-socle-elixir-et-ci.md)), et en local par `mix test`.

- **HTTP portés** (`test/amnesic_web/dashboard/organization_controller_test.exs`, sur l'aide de navigation portée de `DashboardBrowser` en [5.2](005-02-sessions-csrf-et-flash.md)) : les tests V1 cités plus haut, assertions mot pour mot. Comme Phoenix échappe `'` en `&#39;` et PHP en `&#039;` (`htmlspecialchars` avec `ENT_QUOTES`, sans `ENT_HTML5`), les flashs se comparent après décodage des entités.
- **Contexte porté** (`test/amnesic/organizations_test.exs`) : les 8 tests de `OrganizationRepositoryTest` (création et premier domaine, domaine parent libre, `mine`/`taken`, limite de 20, retrait qui vide les listes, membres et rôles, retrait d'un membre, suppression qui garde comptes et mails).
- **Jetons** : `testRemovedFromAnOrganizationLosesItsTokensForItsLists` et `testDemotedOrganizationAdministratorKeepsOnlyTheTokensOfItsTeams` de [`TokenRepositoryTest`](../../../api/tests/Integration/TokenRepositoryTest.php), appelés par les actions de cette étape. Le scénario complet est en [5.8](005-08-jetons-de-liste.md).
- **Nouveaux**, `RealDbCase`, étiquette `:db_reel` :
  - organisation à 1 domaine, 25 ajouts simultanés (`Task.async_stream`) → exactement 20 domaines, les autres `:limit` ;
  - deux organisations ajoutent le même domaine en même temps → `:added` et `:taken`, jamais de `500` ;
  - deux retraits simultanés des deux derniers domaines → il en reste un ;
  - domaine ajouté, retiré, organisation supprimée par les actions de l'étape : la vue `postfix_accepted_domains` de [4.10](004-10-vue-des-domaines-acceptes.md) le rend, puis ne le rend plus, dès le commit (test ajouté dès que 4.10 est livrée).
- **Nouveaux**, unitaires et HTTP :
  - `clean_name/2` : espace insécable, `U+200B`, tabulation, 100 et 101 points de code avec accents combinés ; `trim/1` : les six caractères retirés en tête et en fin, l'espace insécable gardé, la casse gardée ;
  - `Acme` existe, `ACMÉ` est refusé avec le nom saisi dans le message ;
  - retrait d'un domaine quand une liste contient un motif à plusieurs `@` (cas non couvert en V1) ;
  - `/v1/app/organizations/12345678901` → `404` « Organisation inconnue. », `/v1/app/organizations/abc` → `404` « Page introuvable » ;
  - aucune page de l'étape ne contient « Mailpit » ; chaque aide et chaque confirmation de retrait du point 6 est rendue dans ses deux versions, réglage `:reception_postfix` à `false` puis à `true` (`Application.put_env/3`) ;
  - le contrôle de [5.1](005-01-gabarit-design-system-et-securite.md) (aucun script ni style en ligne) passe sur chaque page.
- **Journal** : `ExUnit.CaptureLog` vérifie `[organizations] organisation « Acme » créée, domaine acme.mail.test.fr par « root »`.

## Critères d'acceptation

- [ ] Toutes les routes du tableau répondent comme en V1 (codes, cibles `303`, textes) dans les tests portés, verts en CI.
- [ ] Les trois tests concurrents passent dix fois de suite en CI (`--repeat-until-failure 10`, option de `mix test` à vérifier sur la version d'Elixir retenue).
- [ ] Retirer un membre ou le rétrograder supprime, dans la même transaction, les jetons qu'il a créés pour des listes qu'il ne voit plus ; l'API répond `401` à l'appel suivant.
- [ ] Les textes d'aide ne citent ni Mailpit ni `MP_SMTP_ALLOWED_RECIPIENTS` ; leurs deux versions et la liste des textes à relire sont transmises à [9.6](009-06-documentation-de-la-reception.md).
- [ ] Les écarts EC-25, EC-26 et EC-28 sont à jour au registre de [1.3](001-03-specification-du-contrat-v1.md) ; EC-26 y cite les deux versions des aides et des confirmations de retrait.

## Points d'attention

- **Domaine déclaré, mail refusé, jusqu'au jalon 9.** La production reçoit par Mailpit : un domaine externe saisi ici n'est accepté qu'une fois ajouté à la main à la regex de Mailpit, et un sous-domaine du domaine de test seulement si la regex de production le couvre (un niveau, DOM-02). L'aide le dit sans nommer d'outil ; la procédure est celle de la section « Brancher un domaine » du README V1, que le README de l'API reprend ([6.6](006-06-documentation-de-l-api-phoenix.md)).
- **À partir du jalon 9.** Postfix lit les domaines saisis ici dans la vue `postfix_accepted_domains` ([4.10](004-10-vue-des-domaines-acceptes.md), lue en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) : accepté dès la requête SMTP qui suit son ajout, refusé dès celle qui suit son retrait ou la suppression de l'organisation (EC-21), sous-domaine à deux niveaux accepté s'il est déclaré (EC-22). Le domaine de test et un niveau de sous-domaine restent acceptés par la base statique de Postfix, même sans organisation (mails « non attribués », [D20](001-01-decisions-architecture.md)). Le Dashboard n'a rien d'autre à faire : il écrit en base, Postfix lit.
- **Retrait prévenu à partir du jalon 9.** Retirer un domaine ou supprimer son organisation fait refuser ses mails en `550` dès la requête suivante, et l'expéditeur ne réessaie pas ([4.10](004-10-vue-des-domaines-acceptes.md), [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)). La seconde version de l'aide des domaines et des deux confirmations le dit (point 6), rendue seulement avec `:reception_postfix` à `true` ; jusque-là, les textes V1 restent mot pour mot. Les confirmations passent par `dashboard.js` (JS-CONFIRM) : sans JavaScript, seule l'aide des domaines prévient. Toute autre amélioration de ces écrans va dans la liste de [5.1](005-01-gabarit-design-system-et-securite.md) pour le jalon 11.
- **Exceptions dans une transaction.** Dans PostgreSQL, une violation d'unicité annule la transaction en cours. On utilise donc `ON CONFLICT DO NOTHING` ou un contrôle sous verrou, et jamais un `rescue` suivi d'autres requêtes dans la même transaction.
- **`ci_ai`** : l'égalité (`=`) y est permise, mais pas `LIKE` ni les expressions régulières ([3.4](003-04-schema-postgresql.md)).
- **Tris par nom** : l'ordre ICU de `ORDER BY name` peut différer de `utf8mb4_0900_ai_ci` sur des noms accentués (à vérifier). Les tests de tri de la barre latérale (NavigationTest) le diront.
- **Super administrateur.** Il peut changer son propre rôle d'organisation et se retirer d'une organisation : c'est le comportement V1, gardé (question ouverte 11 de l'inventaire 03, tranchée ici : on garde).
