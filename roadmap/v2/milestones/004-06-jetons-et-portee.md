# Étape 4.6 — Jetons et portée

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [3.2](003-02-https-en-tetes-et-ip-cliente.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [4.1 — Authentification du relais](004-01-authentification-du-relais.md) · **Taille** : M

## Objectif

Les routes des développeurs authentifient le jeton de liste (`Authorization: Bearer mpt_…`). Chaque requête reçoit le périmètre de ce jeton : les adresses et les motifs de sa liste, relus à chaque appel, qui couvrent aussi les Bcc.

Le jeton du relais garde son accès en lecture à tous les mails, sur les deux routes `GET` seulement et depuis ses IP autorisées. Il n'est jamais limité. Les codes restent ceux de la V1 : `401` pour un jeton absent, inconnu ou mal employé, `403` pour le jeton du relais hors de ses IP. Les jetons existants restent valides après la reprise ([D3](001-01-decisions-architecture.md)).

Cette étape fournit aussi au Dashboard le module de périmètre partagé `Amnesic.MailScope` ([005-03](005-03-droits-et-perimetre.md)) et les fonctions de jetons de [005-06](005-06-organisations-domaines-et-membres.md) à [005-08](005-08-jetons-de-liste.md) et de [005-11](005-11-utilisateurs-et-bannissements.md).

## Existant V1

- **Routage** ([`Kernel.php`](../../../api/src/Kernel.php), lignes 183 à 189) :
  - `GET /v1/messages` et `GET /v1/messages/{id}` passent par `$listAuth`, qui accepte aussi le jeton du relais ;
  - `DELETE /v1/messages/{id}`, `GET /v1/addresses` et `DELETE /v1/addresses` passent par `$tokenAuth`, qui accepte les jetons de liste seulement ;
  - aucune de ces routes ne passe par le filtre IP.
- **[`ApiTokenMiddleware.php`](../../../api/src/Middleware/ApiTokenMiddleware.php)** :
  - Bearer égal au jeton du relais (`hash_equals`) :
    - IP hors de `webhook.allowed_ips` : le journal reçoit `[api-auth] jeton du relais refusé depuis « %s » : %s %s`, et la réponse est `403 {"error":"Forbidden"}` ;
    - sinon `ApiScope::relay()`, qui voit tout, sans limite de requêtes ;
  - sinon `TokenRepository::authenticate`. Sur `null`, le journal reçoit `[api-auth] jeton absent : …` (ou `jeton invalide`), et la réponse est `401 {"error":"Unauthorized"}` avec `WWW-Authenticate: Bearer` ;
  - puis `take` (`429`, [4.7](004-07-limite-de-requetes.md)), puis `ApiScope::token(id, scope(id))` ;
  - sur une route `$tokenAuth`, le jeton du relais n'a pas le préfixe `mpt_` et donne donc `401 jeton invalide` (AUTH-09).
- **[`TokenRepository.php`](../../../api/src/Persistence/TokenRepository.php)** :
  - `create` : `mpt_` + `bin2hex(random_bytes(24))` (52 caractères). On stocke `hash('sha256')` en hexadécimal, un indice `substr(0, 12)` et le nom coupé à 255 ;
  - `authenticate` : refus sans requête SQL si le préfixe `mpt_` manque ou si la longueur dépasse 128 octets. Ensuite `SELECT id, name WHERE token_hash = ?`, et `last_used_at = NOW(6)` au plus une fois par minute ;
  - `scope(id)` : les entrées de `list_addresses` de la liste du jeton, au moment de l'appel, triées (`SORT_STRING`) ;
  - `deleteWhereCreatorLostAccess(userId)` supprime les jetons d'un créateur qui n'est plus super administrateur (`role <> 'admin'`), ni membre de l'équipe de la liste, ni administrateur de son organisation : « le jeton suit son créateur ».
- **[`ApiScope.php`](../../../api/src/Auth/ApiScope.php)** et **[`MailScope.php`](../../../api/src/Auth/MailScope.php)** :
  - les entrées se répartissent en adresses exactes et motifs (`AddressPattern::isPattern`, par exemple `*@test.mondomaine.fr`) ;
  - `allows(adresse)` : tout est permis, ou l'adresse figure dans la liste (`in_array` strict), ou un motif correspond ;
  - `allowsPattern(motif)` : tout est permis, ou le motif figure tel quel dans la liste ;
  - `isEmpty()` : ni adresse ni motif.
- **Tests V1** :
  - [`ApiScopeTest`](../../../api/tests/Unit/Auth/ApiScopeTest.php) (5) et [`MailScopeTest`](../../../api/tests/Unit/Auth/MailScopeTest.php) (3) ;
  - [`TokenRepositoryTest`](../../../api/tests/Integration/TokenRepositoryTest.php) : 21 tests, dont 8 de seaux. Leur partage entre étapes est donné au § Tests ;
  - [`DeveloperRoutesTest`](../../../api/tests/Http/DeveloperRoutesTest.php) : `testMissingOrUnknownToken`, `testRelayTokenListsEverythingFromAllowedIpsOnly`, `testTokenWithoutAddressSeesNothing`, `testListOnlyShowsTheTokenAddresses`.

## Travail à réaliser

1. **Pipelines** `:developer_read` (deux routes `GET /v1/messages…`) et `:developer` (les trois autres), chacun avec `AmnesicWeb.Plugs.ApiAuth`, réglé respectivement par `relay: :read` et `relay: :deny`. Aucun filtre IP : ces routes sont ouvertes à Internet, en HTTPS seulement ([3.2](003-02-https-en-tetes-et-ip-cliente.md)).
2. **Plug `ApiAuth`** :
   1. `AmnesicWeb.Bearer.from_conn/1` ([4.1](004-01-authentification-du-relais.md)).
   2. Avec `relay: :read`, si `Amnesic.Relay.match/1` reconnaît un jeton du relais (temps constant, [D23](001-01-decisions-architecture.md)) :
      - `Amnesic.IpMatcher` est appliqué à `conn.assigns.client_ip` contre `API_RELAY_ALLOWED_IPS`, la liste des sous-réseaux Podman des relais de la machine ([4.1](004-01-authentification-du-relais.md)) : depuis Internet, le jeton du relais ne lit rien ;
      - en cas de refus : ligne `[api-auth]` V1 et `403 {"error":"Forbidden"}` ;
      - sinon : `assign(:api_scope, %Amnesic.ApiScope{kind: :relay, relay_label: libellé, mail_scope: MailScope.all()})`, sans limite de requêtes.
   3. Sinon, `Amnesic.Tokens.authenticate/1`. Sur `nil` : ligne `[api-auth] jeton absent|invalide : M /chemin`, puis `401` + `www-authenticate: Bearer`. Avec `relay: :deny`, le jeton du relais arrive ici, n'a pas le préfixe `mpt_`, et reçoit `401` sans requête SQL (AUTH-09).
   4. Point d'insertion de la limite de requêtes (`Amnesic.Tokens.take/2`, [4.7](004-07-limite-de-requetes.md)), entre l'authentification et le périmètre : l'ordre est `401`, puis `429`, puis validation des paramètres. Jusqu'à 4.7, c'est une fonction qui laisse tout passer.
   5. `assign(:api_scope, %Amnesic.ApiScope{kind: :token, token_id: id, mail_scope: MailScope.of(Tokens.scope(id))})`.
3. **`Amnesic.Tokens`** (contexte de [3.4](003-04-schema-postgresql.md)) :
   - `create(list, creator, name)` → `{:ok, jeton_en_clair, token}`, où `token` est la ligne enregistrée. C'est la signature finale :
     - le jeton est `"mpt_" <> Base.encode16(:crypto.strong_rand_bytes(24), case: :lower)` ;
     - `token_hash` est le SHA-256 en hexadécimal minuscule, le même que la V1 : les empreintes reprises restent valides ;
     - `token_hint` contient les 12 premiers caractères, et le nom est coupé à 255 points de code ;
     - `created_at` vient de `Amnesic.Clock`.

     Le jeton en clair n'est rendu qu'ici ([005-08](005-08-jetons-de-liste.md) l'affiche une fois). Cette fonction sert ici aux tests de 4.6 ; 5.8 y ajoute, sans changer sa signature, le contrôle d'accès en transaction, donc l'issue `{:error, :not_found}`, et porte ses tests.
   - `authenticate(jeton)` → `%{id, name}` ou `nil` :
     - refus sans requête SQL si `String.starts_with?(jeton, "mpt_")` est faux ou si `byte_size(jeton) > 128` ;
     - recherche par `token_hash` (`text COLLATE "C"`, comparaison exacte) ;
     - `UPDATE tokens SET last_used_at = $now WHERE id = $1 AND (last_used_at IS NULL OR last_used_at < $now - interval '1 minute')`, avec `$now` venant de `Amnesic.Clock`.
   - `scope(token_id)` : `SELECT l.address FROM tokens t JOIN list_addresses l ON l.list_id = t.list_id WHERE t.id = $1 ORDER BY l.address`. L'ordre est celui des octets (`COLLATE "C"`), comme `SORT_STRING`. Il n'y a aucun cache : une adresse ajoutée à la liste vaut dès la requête suivante.
   - `get_for_list/2` (`id` et `list_id`), `for_list/1` et `delete/1` pour [005-08](005-08-jetons-de-liste.md).
   - `delete_where_creator_lost_access(user_id)` : même règle que la V1, en `DELETE … USING`. Elle rend le nombre de jetons supprimés et elle est appelée par [005-06](005-06-organisations-domaines-et-membres.md), [005-07](005-07-equipes-listes-et-abonnements.md) et [005-11](005-11-utilisateurs-et-bannissements.md) (rétrogradation d'un super administrateur). Un compte supprimé emporte ses jetons par la cascade de `created_by` ([3.4](003-04-schema-postgresql.md)).
4. **`Amnesic.MailScope`**, module pur partagé avec [005-03](005-03-droits-et-perimetre.md) :
   - structure `%MailScope{addresses: nil | [String.t()], patterns: [String.t()]}` ;
   - fonctions `all/0`, `of/1` (dédoublonnage, puis répartition par `Amnesic.Mail.AddressPattern.pattern?/1`), `all?/1`, `empty?/1`, `allows?/2` et `allows_pattern?/2`. Cette dernière n'existait que dans `ApiScope` ; elle sert à `DELETE /v1/addresses?address=<motif>` en [4.8](004-08-routes-developpeurs.md) ;
   - adresses comparées exactement, après normalisation en minuscules ([D6](001-01-decisions-architecture.md), EC-05) ;
   - motifs comparés par `AddressPattern.matches?/2` ([3.3](003-03-objets-valeur-et-parseurs.md)).

   La traduction en SQL (jointure sur `message_recipients`, qui contient les Bcc, et `AddressPattern.to_like/1`) est faite en [4.8](004-08-routes-developpeurs.md).
5. **`Amnesic.ApiScope`** : structure `%{kind: :relay | :token, token_id, relay_label, mail_scope}` et fonction `relay?/1`. Les actions de [4.8](004-08-routes-developpeurs.md) ne lisent que `conn.assigns.api_scope`.
6. **Journal** : les lignes `[api-auth]` sont ajoutées à `Amnesic.Log` avec leurs textes V1. On n'y écrit ni le jeton, ni son indice, ni son empreinte. Le numéro du jeton n'apparaît que dans la ligne `429` de [4.7](004-07-limite-de-requetes.md).

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `mpt_` + 48 hexadécimaux, SHA-256 hexadécimal stocké (D3) | Identique, empreintes reprises | — |
| Refus sans SQL hors préfixe ou au-delà de 128 octets | Identique | — |
| `last_used_at` au plus une fois par minute | Identique, heure de l'application | Horloge (EC-11) |
| Périmètre relu à chaque requête, adresses et motifs, Bcc compris | Identique | — |
| Liste sans adresse : rien de visible (`total: 0`) | Identique | — |
| Jeton du relais : lecture de tout, `GET` seulement, depuis ses IP, sans limite | Identique, pour chacun des jetons du relais ([D23](001-01-decisions-architecture.md)) | Compatible |
| Jeton du relais hors IP → `403 {"error":"Forbidden"}` | Identique | — |
| Jeton du relais sur `DELETE` ou `/v1/addresses` → `401` (AUTH-09) | Identique | — |
| `401 {"error":"Unauthorized"}` + `WWW-Authenticate: Bearer` | Identique | — |
| Le jeton suit son créateur | Identique (`delete_where_creator_lost_access/1`) | — |
| Accents ignorés dans les adresses (collation) | Comparaison exacte | Oui (EC-05) |

## Tests

Portés de la V1 (CI de `v2/api`) :
- **`ApiScopeTest`** (5 tests, `testDeveloperToken` à `testRelayAllowsEverything`) et **`MailScopeTest`** (3 tests) : tables ExUnit `async`. Les cas de `MailScopeTest` sont partagés avec [005-03](005-03-droits-et-perimetre.md) (un seul fichier de test).
- **`TokenRepositoryTest`** : chacun des 21 tests est porté une seule fois, là où vit le code qu'il exerce :

  | Tests V1 | Étape | Portage |
  |---|---|---|
  | `testAuthenticate`, `testLastUsedIsUpdatedAtMostOncePerMinute`, `testScopeIsTheListAsItIsNow`, `testDelete`, `testListAndCreatorAreMandatory`, `testDeleteWhereCreatorLostAccess`, `testDeletedAccountTakesItsTokens` | 4.6 | `DataCase`, horloge figée. Adresses de liste écrites par les aides de test de [3.4](003-04-schema-postgresql.md) ; compte supprimé par `Repo.delete/1` (cascade de `created_by`) |
  | Les 8 tests de seaux, de `testEachTokenHas120RequestsUntilTheNextRefill` à `testUnknownTokenIsNotLimited` | [4.7](004-07-limite-de-requetes.md) | `RealDbCase` |
  | `testCreateStoresOnlyTheHash`, `testFindAndForList` | [5.8](005-08-jetons-de-liste.md) | Sur `create/3` dans sa forme finale ; `testFindAndForList` porté sur `get_for_list/2` et `for_list/1` (le `find($id)` de la V1 devient `get_for_list/2`) |
  | `testRemovedFromAnOrganizationLosesItsTokensForItsLists`, `testDemotedOrganizationAdministratorKeepsOnlyTheTokensOfItsTeams` | [5.6](005-06-organisations-domaines-et-membres.md) | Par les actions de l'organisation |
  | `testRemovedFromATeamLosesItsTokensForTheTeamLists`, `testDemotedSuperAdministratorKeepsOnlyTheTokensOfTeamsItStillSees` | [5.8](005-08-jetons-de-liste.md) | Par les actions de [5.7](005-07-equipes-listes-et-abonnements.md) et [5.11](005-11-utilisateurs-et-bannissements.md), comme `testATokenFollowsItsCreator` |
- **`DeveloperRoutesTest`** :
  - `testMissingOrUnknownToken` (les cinq routes) ;
  - `testRelayTokenListsEverythingFromAllowedIpsOnly` (avec deux jetons du relais configurés) ;
  - `testTokenWithoutAddressSeesNothing` ;
  - `testListOnlyShowsTheTokenAddresses` (Bcc compris).

Nouveaux :
- **Reprise** : une empreinte calculée par PHP (`hash('sha256', 'mpt_…')`, fixture versionnée) authentifie le même jeton en Elixir.
- **Refus sans SQL** : un jeton de 129 octets, `MPT_…` ou le jeton du relais sur une route `:developer` ne font aucune requête (compteur de télémétrie Ecto).
- **Périmètre vivant** : une adresse ajoutée à la liste entre deux requêtes rend le mail visible à la seconde ; un motif retiré le cache.
- **Jeton du relais jamais limité** : le crochet de 4.7 n'est pas appelé (fonction injectée qui échoue si elle est appelée).
- **Journal** : aucun jeton ni indice dans les lignes `[api-auth]` capturées.
- **Test croisé** jeton de liste / membre abonné à la même liste : il est écrit en [005-03](005-03-droits-et-perimetre.md) et s'appuie sur `Tokens.scope/1`.

## Critères d'acceptation

- [ ] Les cinq routes des développeurs passent par `ApiAuth`, avec `relay: :read` sur les deux `GET /v1/messages…` seulement.
- [ ] Les tests portés et nouveaux ci-dessus sont verts en CI.
- [ ] `Amnesic.MailScope` est le seul module de périmètre : [005-03](005-03-droits-et-perimetre.md) l'utilise sans le dupliquer (contrôle `grep` de `allows?` hors de ce module).
- [ ] Un jeton dont l'empreinte est calculée par PHP est accepté tel quel (test « Reprise »). Un jeton réel de la V1 est essayé en préproduction après la reprise, en [006-02](006-02-reprise-des-donnees.md).

## Points d'attention

- **`401` ou `403`** : `403` est réservé au jeton du relais hors de ses IP. Un jeton de liste supprimé, ou celui d'un créateur qui a perdu l'accès, donne `401` et non `403` : le SDK et les clients en dépendent ([D3](001-01-decisions-architecture.md)).
- Le critère du [jalon 6](006-bascule-de-l-api.md) compte les `401` inattendus sur un jeton `mpt_`. Il faut une métrique ou une ligne de journal qui distingue « jeton inconnu » de « jeton absent », sans écrire le jeton. Les lignes `[api-auth] jeton absent` et `jeton invalide` y suffisent.
- Les routes des développeurs arrivent d'Internet par la box (port 443, [2.3](002-03-box-dns-et-resolution-locale.md)). Une coupure de courant, de box ou d'accès donne aux clients du SDK des erreurs de connexion, jamais un `401` ni un `403` ([D4](001-01-decisions-architecture.md), [2.7](002-07-supervision-et-coupures.md)).
- `last_used_at` est écrit hors de toute transaction de la requête. Un échec d'écriture est journalisé sans bloquer la requête, comme pour `relay_tokens` ([4.1](004-01-authentification-du-relais.md)).
- La règle « le jeton suit son créateur » s'applique au moment du changement de droits ([005-06](005-06-organisations-domaines-et-membres.md), [005-07](005-07-equipes-listes-et-abonnements.md), [005-11](005-11-utilisateurs-et-bannissements.md)), pas à chaque requête. Un jeton dont le créateur a perdu l'accès par une autre voie, une reprise de données par exemple, reste valide jusqu'au prochain appel de `delete_where_creator_lost_access/1`. [006-02](006-02-reprise-des-donnees.md) doit le lancer après l'import.
