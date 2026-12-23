# Étape 5.8 — Jetons de liste

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.7](005-07-equipes-listes-et-abonnements.md), [5.2](005-02-sessions-csrf-et-flash.md), [4.6](004-06-jetons-et-portee.md), [4.8](004-08-routes-developpeurs.md), [3.2](003-02-https-en-tetes-et-ip-cliente.md) · **Taille** : M

## Objectif

L'onglet « Jetons » d'une liste crée et supprime les jetons d'API `mpt_` comme en V1 :
- le jeton en clair s'affiche **une seule fois**, sur la page suivante, avec un exemple `curl` en `https://` à l'adresse de l'instance ;
- seuls son créateur et les managers de l'équipe le suppriment ;
- un jeton suit son créateur : il disparaît dès que celui-ci ne voit plus l'équipe.

Les jetons créés par Phoenix et ceux repris de la V1 sont indiscernables pour l'API ([D3](001-01-decisions-architecture.md)). Le secret n'apparaît ni dans le cookie, ni dans le journal. La course entre la création d'un jeton et la perte d'accès de son créateur est fermée.

## Existant V1

- **Code** :
  - `createToken` et `deleteToken` de [`ListsController.php`](../../../api/src/Action/Dashboard/ListsController.php) ;
  - [`TokenRepository.php`](../../../api/src/Persistence/TokenRepository.php) (`create`, `forList`, `find`, `delete`, `deleteWhereCreatorLostAccess`) ;
  - onglet `tokens` de [`mailing-list.php`](../../../api/templates/mailing-list.php) ;
  - table `mailpit_tokens` de [`schema.sql`](../../../api/sql/schema.sql).
- **Routes** :
  - `POST /v1/app/lists/{id}/tokens` : tout compte qui voit l'équipe (membre de l'équipe, administrateur de l'organisation, super administrateur hors de l'équipe compris) ;
  - `POST /v1/app/lists/{id}/tokens/{tokenId}/delete`.
- **Création** (LIST-TOKENS, AUTH-12, DAT-TOK-01) :
  - nom passé par `trim` (seulement), 1 à 255 caractères (`mb_strlen`). Sinon : « Donnez un nom au jeton (255 caractères au maximum). » ;
  - jeton = `mpt_` + `bin2hex(random_bytes(24))`, soit 48 chiffres hexadécimaux. On garde `hash('sha256')` en hexadécimal et l'indice `substr(jeton, 0, 12)`. `rate_remaining` est NULL (seau plein) ;
  - journal `[organizations] équipe « T » : jeton « N » créé pour la liste « L » par « u »` ;
  - flash `new_token` `{list_id, token}`, succès « Jeton « N » créé : il voit les mails des adresses de cette liste. », `303` vers `/v1/app/lists/{id}?tab=tokens`.
- **Affichage unique** (LIST-TOKENS, SES-FLASH) :
  - chaque `GET` de la page de liste, quel que soit l'onglet, prend `new_token` ;
  - il est affiché seulement si `list_id` est celui de la page. Ouvrir une autre liste le perd ; `?auto=1` ne le prend pas ([`Session.php`](../../../api/src/Dashboard/Session.php)) ;
  - carte : « Copiez ce jeton maintenant : il ne sera plus jamais affiché. », « À envoyer dans l'en-tête `Authorization: Bearer …` des appels à l'API. Il voit les mails des adresses de cette liste. », `<code class="code secret" data-copy-source>mpt_…</code>` et bouton Copier (`data-copy`) ;
  - puis « Les 5 derniers mails d'une adresse de la liste : » et `curl -s -H 'Authorization: Bearer mpt_…' 'https://api.mondomaine.fr/v1/messages?address=qa-essai@acme.test.mondomaine.fr&amp;limit=5'` ;
  - origine = `HttpsDetector::origin` (avec la détection propre à l'hébergement OVH Perso), chemin préfixé par `base_path` ;
  - adresse d'exemple : la première entrée affichée de la liste, sinon le premier motif d'équipe `p*@d`, sinon `adresse@exemple.fr`, avec `*` remplacé par `essai`.
- **Onglet** :
  - texte « Un jeton lit et supprime, par l'API, les mails des adresses de cette liste. Chaque membre de l'équipe peut en créer ; seuls son créateur et les managers le suppriment. Un jeton suit son créateur : il est supprimé dès que celui-ci ne voit plus l'équipe (retiré de l'équipe ou de l'organisation, compte supprimé…). » ;
  - formulaire « Nouveau jeton » (`maxlength="255"`, `required`) ;
  - tableau Nom, Jeton (`<code>mpt_1a2b3c4d…</code>`), Créé par (+ `<span class="tag">vous</span>`), Créé le, Dernière utilisation (`d/m/Y H:i:s` dans `API_TIMEZONE`, `—` si jamais), du plus récent au plus ancien (`ORDER BY id DESC`) ;
  - bouton Supprimer seulement pour le créateur et les managers, confirmation « Supprimer le jeton « N » ? Les appels qui l'utilisent seront refusés. ».
- **Suppression** (LIST-TOKENS, DAT-TOK-07) :
  - `tokenId` non numérique, de plus de 10 chiffres ou d'une autre liste → `404` « Jeton inconnu. » ;
  - ni créateur ni manager (ni au-dessus) → `403` « Seuls son créateur et les managers de l'équipe suppriment ce jeton. » ;
  - succès « Jeton « N » supprimé. », journal `[organizations] équipe « T » : jeton « N » de la liste « L » supprimé par « u »`. L'API répond `401` dès l'appel suivant.
- **Le jeton suit son créateur** (DAT-TOK-05, AUTH-11) : `deleteWhereCreatorLostAccess` est appelé, dans la même transaction, au retrait d'une équipe ou d'une organisation, à une rétrogradation dans l'organisation ou l'instance. À la suppression du compte, ses jetons sont supprimés explicitement dans la transaction, en plus de la cascade `fk_tokens_created_by`. Un changement de rôle dans l'équipe ne touche à rien (DAT-TOK-06). La création ne verrouille rien : un jeton créé pendant le retrait de son créateur peut survivre.
- **Pages retirées** : `/v1/app/tokens` et ses sous-chemins (GET et POST) → `404` « Page introuvable », rien créé, rien journalisé.
- **Tests** :
  - [`OrganizationsTest`](../../../api/tests/Http/OrganizationsTest.php) : `testTeamMemberCreatesATokenForAList`, `testATokenFollowsItsCreator` ;
  - [`DashboardTest`](../../../api/tests/Http/DashboardTest.php) : `testTokenExampleIsInHttpsBehindTheOvhFrontEnd`, `testTokensPagesNoLongerExist` ;
  - 4 tests de [`TokenRepositoryTest`](../../../api/tests/Integration/TokenRepositoryTest.php), selon la table de partage de [4.6](004-06-jetons-et-portee.md) : `testCreateStoresOnlyTheHash`, `testFindAndForList`, `testRemovedFromATeamLosesItsTokensForTheTeamLists` et `testDemotedSuperAdministratorKeepsOnlyTheTokensOfTeamsItStillSees`. Les autres sont portés en [4.6](004-06-jetons-et-portee.md), [4.7](004-07-limite-de-requetes.md) et [5.6](005-06-organisations-domaines-et-membres.md).

## Travail à réaliser

1. **`Amnesic.Tokens.create/3`** (`list`, `creator`, `name`), écrite en [4.6](004-06-jetons-et-portee.md) avec cette signature. Cette étape y ajoute la transaction et le contrôle d'accès, et vérifie le reste :
   - Jeton : `"mpt_" <> Base.encode16(:crypto.strong_rand_bytes(24), case: :lower)`.
   - Empreinte : `:crypto.hash(:sha256, jeton) |> Base.encode16(case: :lower)`.
   - Indice : `binary_part(jeton, 0, 12)`. `created_at` vient de `Amnesic.Clock`.
   - Nom coupé à 255 points de code par `Amnesic.Text.cut/2`, comme le `mb_substr` de la V1 : un filet sous la validation du point 2.
   - Transaction :
     1. trois lectures `FOR SHARE` : la ligne `users` du créateur, sa ligne `organization_members` et sa ligne `team_members` (absentes possibles) ;
     2. réévaluation de `Amnesic.Access.can_view_team?/2` sur ces lignes ;
     3. insertion.

     Un retrait ou une rétrogradation simultanés attendent la fin de la création, puis leur purge voit le nouveau jeton. Une création qui arrive après eux trouve l'accès perdu → `{:error, :not_found}`, rendu en `404` « Liste inconnue. », comme pour une liste qu'on ne voit plus.
   - Renvoie `{:ok, jeton_en_clair, token}`. Le clair n'est rendu qu'à l'appelant.
2. **Nom** : `Amnesic.Text.trim/1` de [5.6](005-06-organisations-domaines-et-membres.md) (les six caractères de `trim` PHP, sans mise en minuscules), longueur en points de code (`Amnesic.Text.length/1`), 1 à 255. `Amnesic.Text.strip_nul/1` retire les NUL internes, que PostgreSQL refuse. Une valeur qui n'est pas de l'UTF-8 valide (`String.valid?/1`) reçoit le même refus que le nom vide. Aucun autre nettoyage : un nom de jeton n'est pas un nom d'équipe.
3. **Lectures** : `Amnesic.Tokens.for_list/1` (jointure sur `users.username`, `ORDER BY id DESC`), `get_for_list/2` (`id` et `list_id`), `delete/1`.
4. **Contrôleur** `AmnesicWeb.Dashboard.ListController` :
   - action `create_token` : liste chargée en `:view` ([5.3](005-03-droits-et-perimetre.md)), nom validé, création, journal, secret posé par `put_one_time/2` ([5.2](005-02-sessions-csrf-et-flash.md)) sous la forme `{"kind": "new_token", "list_id": id, "token": "mpt_…"}`, flash de succès, `303` vers `?tab=tokens` ;
   - action `delete_token` : `tokenId` par `\A[0-9]{1,10}\z`, puis `get_for_list/2`, puis `creator == user or Amnesic.Access.can_manage_team?/2`.
5. **Affichage unique** dans `show` :
   - toute requête non automatique appelle `take_one_time(session, "new_token")` ([5.2](005-02-sessions-csrf-et-flash.md)), qui ne touche pas à un mot de passe provisoire en attente ([5.11](005-11-utilisateurs-et-bannissements.md)) ;
   - l'affichage se fait seulement si `list_id` correspond. Le reste est perdu, comme en V1 ;
   - les requêtes Ecto qui écrivent ou lisent `one_time` passent `log: false`. Le module des journaux de [3.1](003-01-projet-configuration-et-journal.md) ne reçoit jamais le clair.
6. **Exemple `curl`** :
   - `AmnesicWeb.Https.origin/1` de [3.2](003-02-https-en-tetes-et-ip-cliente.md) + `base_path` + `/v1/messages?address=…&limit=5` ;
   - adresse d'exemple calculée dans le contrôleur, depuis les entrées triées octet par octet de [5.7](005-07-equipes-listes-et-abonnements.md) ;
   - rendu dans un composant `<.copy_field>` créé ici, au HTML de la V1 (`.copy-field`, `data-copy-source`, bouton `data-copy` et icônes `copy` / `check` de [5.1](005-01-gabarit-design-system-et-securite.md)), réutilisé par [5.11](005-11-utilisateurs-et-bannissements.md). `dashboard.js` copie le `textContent`, donc le texte décodé.
7. **Gabarit HEEx** de l'onglet `tokens` et de la carte : textes, colonnes, étiquette « vous », confirmation et indice `…` repris mot pour mot. Dates par `AmnesicWeb.Format.date/1` de [5.1](005-01-gabarit-design-system-et-securite.md) (fuseau `API_TIMEZONE`, `—` si `nil`).
8. **Pages retirées** : aucune route `/v1/app/tokens*`. La route attrape-tout de [5.1](005-01-gabarit-design-system-et-securite.md) rend le `404` sans journal.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| `mpt_` + 48 hexadécimaux, SHA-256 hexadécimal, indice de 12 caractères | Identique ; jetons V1 valides | — ([D3](001-01-decisions-architecture.md)) |
| Création par tout compte qui voit l'équipe ; nom de 1 à 255 caractères après `trim` | Identique | — |
| NUL interne gardé ; UTF-8 invalide : erreur d'insertion (à vérifier) | NUL retiré ; UTF-8 invalide refusé par flash | EC-29 |
| Jeton affiché une fois, sur la page de sa liste ; perdu si on ouvre une autre liste ; `?auto=1` ne le prend pas | Identique ; secret gardé côté serveur ([D22](001-01-decisions-architecture.md)) | — |
| Exemple `curl` en `https://`, détection propre à OVH Perso | `origin/1` par le proxy de confiance (nginx de la machine) | — (cas OVH Perso obsolète : l'API quitte OVH Perso, [3.2](003-02-https-en-tetes-et-ip-cliente.md), [D4](001-01-decisions-architecture.md)) |
| Suppression : `404` / `403` / succès, textes et journal | Identique | — |
| Jeton créé pendant la perte d'accès de son créateur : peut survivre | Impossible (verrous `FOR SHARE`) | EC-28 (course fermée) |
| `/v1/app/tokens*` → `404`, rien journalisé | Identique | — |

## Tests

- **HTTP portés** :
  - `testTeamMemberCreatesATokenForAList` : formats `mpt_[0-9a-f]{48}`, indice, étiquette « vous », portée par l'API ([4.6](004-06-jetons-et-portee.md)), refus `403` à une autre membre, suppression par le créateur puis par le manager. L'hôte `api.test` est gardé ; textes et `curl` comparés après décodage des entités ;
  - `testATokenFollowsItsCreator` : test transversal. Il passe par les actions de [5.6](005-06-organisations-domaines-et-membres.md), [5.7](005-07-equipes-listes-et-abonnements.md) et [5.11](005-11-utilisateurs-et-bannissements.md) ; il n'est vert qu'une fois ces trois étapes livrées ;
  - `testTokenExampleIsInHttpsBehindTheOvhFrontEnd` devient `test exemple en https derrière le proxy de confiance` : connexion en clair depuis une IP de `API_TRUSTED_PROXIES` avec `X-Forwarded-Proto: https` → `https://api.test/v1/messages?address=qa-essai@acme.test.fr&amp;limit=5`, aucun `http://api.test`. Variante avec `API_BASE_PATH=/mail` → `https://api.test/mail/v1/messages…` ;
  - `testTokensPagesNoLongerExist`.
- **Contexte porté** de `TokenRepositoryTest`, selon la table de [4.6](004-06-jetons-et-portee.md) (`DataCase`, horloge figée) :
  - `testCreateStoresOnlyTheHash` et `testFindAndForList`, sur `create/3` avec son contrôle d'accès : format, empreinte, indice, horloge ; `for_list/1` (ordre, créateur, nom de 300 `é` coupé à 255) ; `get_for_list/2` d'une autre liste → `nil` ;
  - `testRemovedFromATeamLosesItsTokensForTheTeamLists` (par `remove_team_member/2` de [5.7](005-07-equipes-listes-et-abonnements.md)) et `testDemotedSuperAdministratorKeepsOnlyTheTokensOfTeamsItStillSees` (par `set_role/2` de [5.11](005-11-utilisateurs-et-bannissements.md)). Ils ne sont verts qu'une fois 5.7 et 5.11 livrées.
- **Nouveaux** :
  - rechargement de `?tab=tokens` → plus de jeton ; requête `?auto=1` avant la première page → le jeton s'affiche ensuite ; jeton de la liste A, page de la liste B → absent puis perdu ;
  - le cookie déchiffré ne contient pas `mpt_` ; `capture_log` de tout le parcours ne contient pas le clair ; `one_time` est vide après l'affichage ;
  - un mot de passe provisoire en attente n'est pas consommé par la page de liste ;
  - secret absent si le cookie d'avant est rejoué ([5.2](005-02-sessions-csrf-et-flash.md)) ;
  - bouton Copier (JS-COPY) dans un navigateur : le jeton et l'exemple `curl` arrivent dans le presse-papiers, scénario ajouté au job `dashboard-a11y` de [5.5](005-05-accueil-et-mails.md) ;
  - contrôle de [5.3](005-03-droits-et-perimetre.md) sur `/lists/{id}/tokens`, marqué « vert à partir de 5.8 » ;
  - noms : `"  Projet  "` → `Projet` ; 255 `é` acceptés, 256 refusés ; NUL interne retiré ; octet `0xFF` refusé ;
  - `tokenId` `12345678901` → `404` ; jeton d'une autre liste → `404` ;
  - `RealDbCase`, `:db_reel` : 50 fois de suite, création d'un jeton pendant le retrait de son créateur de l'équipe → à la fin, aucun jeton dont le créateur ne voit plus l'équipe.

## Critères d'acceptation

- [ ] Création et suppression conformes aux textes, codes, redirections et journaux V1 ; tests portés verts.
- [ ] Un jeton créé par Phoenix est accepté par l'API Phoenix. Un jeton V1 repris par [6.2](006-02-reprise-des-donnees.md) l'est aussi, et son indice s'affiche à l'identique.
- [ ] Le clair n'apparaît qu'une fois, jamais dans le cookie ni dans le journal (tests).
- [ ] Le test de course passe 50 fois de suite en CI.
- [ ] L'outil de comparaison de [5.1](005-01-gabarit-design-system-et-securite.md) a été passé sur les pages de l'étape : chaque différence avec la V1 est couverte par le registre de [1.3](001-03-specification-du-contrat-v1.md), ou corrigée.
- [ ] Écarts inscrits au registre de [001-03](001-03-specification-du-contrat-v1.md) : EC-29 (nom : NUL, UTF-8), EC-28 (course fermée).

## Points d'attention

> 🔒 Le clair reste dans `dashboard_sessions.one_time` jusqu'à la page suivante. Il est effacé à l'affichage, à la déconnexion et à la purge des sessions ([3.6](003-06-retention-et-maintenance.md)). Il n'entre pas dans les sauvegardes hors de la maison ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) : le fragment de l'API ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) exclut les données de `dashboard_sessions`, en plus des tables de [D26](001-01-decisions-architecture.md), et aucun fragment ne copie le dossier de données de PostgreSQL. Il peut en revanche rester quelque temps dans les fichiers de PostgreSQL de la machine (journaux WAL, lignes mortes avant `VACUUM`, à vérifier) : risque accepté, ces fichiers ne quittent pas la machine.

- **Ordre des verrous.** `FOR SHARE` sur `users`, `organization_members` et `team_members` est compatible avec l'ordre organisation → équipe → liste de [5.6](005-06-organisations-domaines-et-membres.md) et [5.7](005-07-equipes-listes-et-abonnements.md) : la création ne verrouille ni l'organisation ni la liste.
- **Seau de requêtes.** Un nouveau jeton part avec un seau plein ([4.7](004-07-limite-de-requetes.md)). Recréer des jetons contourne donc la limite, comme en V1.
- **« Dernière utilisation »** n'est écrite qu'une fois par minute au plus ([4.6](004-06-jetons-et-portee.md)) : la colonne peut retarder d'une minute.
- **Super administrateur hors de l'équipe.** Son jeton vit tant qu'il reste super administrateur ; rétrogradé, il le perd ([5.11](005-11-utilisateurs-et-bannissements.md)).
- **Échappement.** HEEx écrit `'` en `&#39;` (à vérifier), la V1 le laissait tel quel dans l'exemple. Les tests comparent après décodage. Le texte copié est identique.
