# Étape 4.8 — Routes développeurs

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.6 — Jetons et portée](004-06-jetons-et-portee.md), [4.7 — Limite de requêtes](004-07-limite-de-requetes.md), [4.3](004-03-enregistrement-idempotent.md), [4.4](004-04-reception-des-pieces.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), [3.5 — Pièces jointes en PostgreSQL](003-05-pieces-jointes-en-postgresql.md) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour les essais en préproduction · **Taille** : L

## Objectif

Les cinq routes des développeurs ([D3](001-01-decisions-architecture.md)) répondent comme la V1, au champ près :
- `GET /v1/messages` : résumés paginés, filtrés par adresse ou motif ;
- `GET /v1/messages/{id}` : un mail complet ;
- `DELETE /v1/messages/{id}` ;
- `GET /v1/addresses` : adresses et motifs du jeton, avec leurs comptes ;
- `DELETE /v1/addresses?address=` : suppression par adresse ou par motif.

Les paramètres sont validés dans l'ordre de la V1, avec les textes exacts de `errors.json` ([1.3](001-03-specification-du-contrat-v1.md)). La validation de `since` et `wait` est faite ici, puisque l'ordre des erreurs est observable. Leur effet (filtre strict et attente) vient en [4.9](004-09-attente-wait-et-since.md). Les requêtes de mails écrites ici sont celles du Dashboard ([5.3](005-03-droits-et-perimetre.md), [5.5](005-05-accueil-et-mails.md), [5.7](005-07-equipes-listes-et-abonnements.md)).

## Existant V1

- **Routes** ([`Kernel.php`](../../../api/src/Kernel.php)) : `{id}` sans contrainte, pour qu'un ID invalide donne `404` et jamais `405`.
- **[`ListMessagesAction.php`](../../../api/src/Action/Api/ListMessagesAction.php)** (LIST-01 à LIST-12) :
  - `limit` vaut 5 par défaut, de 1 à 25. `offset` vaut 0 par défaut ; `page` (≥ 1) le remplace ;
  - un paramètre vide vaut absent. Le parseur d'entiers n'accepte que des chiffres ASCII, 9 au plus (`05` vaut 5 ; `+5`, `1.5` et `limit[]=5` sont refusés) ;
  - ordre des contrôles : `limit` → `offset` et `page` ensemble → valeur de `page` ou `offset` → `address` (`400`, puis `403`) → `since` → `wait` ;
  - `address` est normalisée par `AddressPattern::normalize`. Présente mais vide, ou en tableau : `400 « address » est vide`. Un motif doit être identique à un motif de la liste ; s'il n'y figure pas et qu'il est invalide, la réponse est `400` avec la règle ;
  - la réponse est `{total, count, limit, offset, page, [waited_ms], messages}`, avec `page = offset div limit + 1`.
- **[`MessageRepository.php`](../../../api/src/Persistence/MessageRepository.php)** :
  - `list()` court-circuite une portée vide (aucune requête). Sinon il fait un `COUNT(*)`, puis un `SELECT` trié par `created_at DESC, id DESC`, puis lit les pièces `ORDER BY id` ;
  - `recipientCondition()` : `id IN (SELECT message_id FROM mailpit_message_recipients WHERE address IN (…) OR address COLLATE utf8mb4_bin LIKE ? ESCAPE '!')`. Les Bcc sont compris et chaque mail n'est compté qu'une fois ;
  - `present()` fixe les champs et leur ordre : `id`, `message_id`, `from` (`null` si nom et adresse sont vides), `to`, `cc`, `bcc`, `reply_to`, `subject`, `snippet`, `return_path`, `tags`, `size`, `attachments`, `username`, `label`, `date`, `created_at`, `received_at`, `complete`, `truncated`, `parts` ;
  - les dates sont au format `Y-m-d\TH:i:s.v\Z`, et `storage_path` n'est jamais exposé (LIST-01, SHOW-01).
- **[`ShowMessageAction.php`](../../../api/src/Action/Api/ShowMessageAction.php)** (SHOW-01 à SHOW-04) :
  - l'ID est contrôlé par `/^[A-Za-z0-9_-]{1,64}$/` ;
  - un ID invalide, inconnu ou hors portée donne le même `404 {"error":"mail inconnu"}` ;
  - le résumé reçoit en plus `text`, `html` et `headers`. `headers` est forcé en objet (`{}` et jamais `[]`).
- **[`DeleteMessageAction.php`](../../../api/src/Action/Api/DeleteMessageAction.php)** (DEL-01 à DEL-05) :
  - transaction `SELECT … FOR UPDATE` limitée à la portée, puis effacement des fichiers. Un échec de cet effacement est seulement journalisé : `[delete] fichiers de %s pas tous effacés` ;
  - la réponse est `{"id":…,"deleted":true}`. Le mail disparaît pour toutes les adresses.
- **[`ListAddressesAction.php`](../../../api/src/Action/Api/ListAddressesAction.php)** (ADDR-01 à ADDR-05) :
  - `{"count":N,"addresses":[{"address","messages","pattern"}]}`, trié octet par octet ;
  - un motif compte chaque mail une fois.
- **[`DeleteAddressMessagesAction.php`](../../../api/src/Action/Api/DeleteAddressMessagesAction.php)** (DADDR-01 à DADDR-05) :
  - sans adresse : `400 paramètre « address » obligatoire` ;
  - les motifs suivent les règles de la liste. Les suppressions se font par paquets de 500 ;
  - la réponse est `{"address":…,"deleted":N}`, et l'entrée reste dans la liste.
- **Tests** :
  - [`DeveloperRoutesTest.php`](../../../api/tests/Http/DeveloperRoutesTest.php) (20 tests) ;
  - [`MessageRepositoryTest.php`](../../../api/tests/Integration/MessageRepositoryTest.php) ;
  - [`ListMessagesActionTest.php`](../../../api/tests/Unit/Action/Api/ListMessagesActionTest.php).
- **Documentation** :
  - README, [« Lire un mail »](../../../api/README.md#lire-un-mail--get-v1messagesid) et [motifs](../../../api/README.md#motifs--monapp-mailamnesicdev) ;
  - chapitre [`docs-api.php`](../../../api/templates/docs-api.php) du Dashboard.

## Travail à réaliser

1. **Contrôleurs** dans les pipelines de [4.6](004-06-jetons-et-portee.md) :
   - `AmnesicWeb.Developer.MessageController`, avec `index` (`:developer_read`), `show` (`:developer_read`) et `delete` (`:developer`) ;
   - `AmnesicWeb.Developer.AddressController`, avec `index` et `delete` (`:developer`).

   Ils ne lisent que `conn.assigns.api_scope` et les paramètres de la chaîne de requête. Ils ne lisent jamais `conn.body_params`. Les réponses passent par `AmnesicWeb.Json.send/3`.
2. **`AmnesicWeb.Developer.ListParams.parse(query, api_scope)`**, module pur qui rend `{:ok, %{limit, offset, filter, since, wait}}` ou `{:error, status, texte}` :
   - ordre LIST-05, textes lus dans le même catalogue que `errors.json` ;
   - entiers par `Amnesic.Params.integer/2`, dates par `Amnesic.Params.since/1` ([3.3](003-03-objets-valeur-et-parseurs.md)) ;
   - une valeur non textuelle donne l'erreur du paramètre : `limit[]=5` → `400 « limit »…`, `address[]=x` → `400 « address » est vide`. `Plug.Conn.Query` rend une liste ou une map pour ces clés. Si une clé est répétée, la dernière valeur l'emporte, comme en PHP (à vérifier par un test) ;
   - résolution de `address` (`Amnesic.Mail.AddressPattern.normalize/1`) :
     - motif : `400` s'il est absent de `mail_scope.patterns` **et** refusé par `AddressPattern.parse/1` ; sinon `403` si `MailScope.allows_pattern?/2` est faux ; le filtre devient alors `MailScope.of([motif])` ;
     - adresse : `403` si `MailScope.allows?/2` est faux ; le filtre devient alors `MailScope.of([adresse])`. Avec le jeton du relais, toute adresse et tout motif valide sont acceptés (LIST-10).
3. **`since` et `wait` en attendant 4.9** : une fois validés, ils donnent `501 {"error":"Non implémenté"}` (bouchon de [3.1](003-01-projet-configuration-et-journal.md)), jamais un résultat faux. Le test « aucune route en `501` » du jalon ne passe qu'après 4.9.
4. **`Amnesic.Messages`**, contexte de [3.4](003-04-schema-postgresql.md). Les fonctions ci-dessous servent aussi au Dashboard, qui y ajoute l'option `within:` en [5.3](005-03-droits-et-perimetre.md) :
   - `list(mail_scope, opts)`, avec `:limit`, `:offset`, `:since` et `:complete_only`. Elle rend `%{total: n, messages: [résumé]}` et fait trois requêtes : comptage, page (`ORDER BY created_at DESC, id DESC LIMIT … OFFSET …`, sans `text_body`, `html_body`, `headers` ni `payload`), puis pièces (`WHERE message_id = ANY($1) ORDER BY id`). Une portée vide ne fait aucune requête ;
   - `find(public_id, opts)`, avec `:scope`. Elle rend le mail complet et ses pièces, ou `nil`. Chaque pièce garde son `id` interne, que le Dashboard passe à `Amnesic.PartStore.read/1` pour le téléchargement ([3.5](003-05-pieces-jointes-en-postgresql.md), [5.5](005-05-accueil-et-mails.md)) ; le contenu n'est jamais lu ici ;
   - condition de portée, commune à toutes les fonctions : `m.id IN (SELECT message_id FROM message_recipients WHERE address = ANY($adresses) OR address LIKE $motif_1 ESCAPE '!' OR …)`. Les motifs passent par `AddressPattern.to_like/1`, et la colonne est en `COLLATE "C"` : la comparaison est exacte ([D6](001-01-decisions-architecture.md)). `MailScope.all/0` n'ajoute aucune condition ;
   - `delete(public_id, opts)` (`:scope`). En une transaction : `SELECT id FROM messages WHERE public_id = $1 AND <portée> FOR UPDATE`, puis `DELETE`. Pièces, contenus (`part_contents`) et destinataires partent en cascade dans la même transaction ([3.4](003-04-schema-postgresql.md)) : rien n'est à effacer après le commit, et la ligne V1 `[delete]` sur les fichiers n'a plus d'objet. Le verrou sérialise la suppression avec l'écriture d'une pièce en cours ([4.4](004-04-reception-des-pieces.md)), qui finit alors en `404` sans rien écrire ;
   - `delete_matching(mail_scope)`, réservée à `DELETE /v1/addresses` : elle supprime tous les mails de la portée reçue. La transaction fait `SELECT id, public_id … FOR UPDATE`, puis `DELETE … WHERE id = ANY($1)` par paquets de 500, avec les mêmes cascades. Elle rend le nombre de mails supprimés ;
   - `delete_many(public_ids, mail_scope)`, pour les mails cochés du Dashboard ([5.5](005-05-accueil-et-mails.md)). En une transaction : `SELECT id FROM messages WHERE public_id = ANY($1) AND <portée> FOR UPDATE`, puis `DELETE`, avec les mêmes cascades. Les deux conditions sont toujours présentes : avec `MailScope.all/0`, seule la portée disparaît, jamais le filtre sur les ID. Une liste vide ne supprime rien. Elle rend le nombre de mails supprimés ;
   - `count_by_address_and_pattern(entrées, opts)` : `count(*)` groupé par adresse, et un `count(DISTINCT message_id)` par motif. Elle rend `[%{address, messages, pattern}]`, trié octet par octet (`Enum.sort/1` sur des binaires) et réutilisé par [5.7](005-07-equipes-listes-et-abonnements.md).
5. **`AmnesicWeb.Developer.MessageJSON`**, présentation champ par champ dans l'ordre V1 (l'ordre des clés reste hors contrat, EC-02) :
   - `id` reçoit `public_id`, `label` reçoit `relay_label`, et `username` reçoit `smtp_username`, rendus tels que stockés (`NULL` → `null`) ;
   - `from` vaut `null` si le nom et l'adresse sont vides ;
   - `to`, `cc`, `bcc`, `reply_to`, `tags` et `parts` valent `[]` s'ils sont vides, et aussi si la colonne est `NULL` ou illisible (DAT-VIS-10) ;
   - `date`, `created_at` et `received_at` passent par `Amnesic.Time.api/1`, seul formateur (`.mmmZ`, troncature) ; `date` peut valoir `null` ;
   - chaque pièce donne `part_id`, `kind`, `file_name`, `content_type`, `content_id`, `size` et `status`, jamais son `id` interne ni son `sha256` ;
   - pour `show`, s'y ajoutent `text` et `html` (`null` possibles) et `headers` (`%{}` → `{}`, `NULL` → `{}`).
6. **`show` et `delete`** :
   - l'ID est contrôlé par `Amnesic.Mail.MessageId` ([3.3](003-03-objets-valeur-et-parseurs.md)) ;
   - tout refus donne `404 {"error":"mail inconnu"}`, sans requête SQL si l'ID est invalide ;
   - une portée vide donne `404` sans requête.
7. **`AddressController`** :
   - `index` rend `count` et `addresses` à partir des entrées brutes de `Tokens.scope/1` ;
   - `delete` rend `400 paramètre « address » obligatoire` si `address` est absent, vide ou en tableau. Les règles de motif et d'adresse sont celles du point 2, puis la fonction `delete_matching/1` est appelée. La réponse est `{"address": normalisée, "deleted": n}`.
8. **Index** : vérifier que [3.4](003-04-schema-postgresql.md) fournit `messages (created_at DESC, id DESC)` et `message_recipients (address, message_id)`. Lire le plan d'exécution (`EXPLAIN`) d'une liste filtrée par motif sur 10 000 mails de préproduction.
9. **Contrat** : faire passer `developer/*.test.ts` hors `wait` et `since`, limite de [4.7](004-07-limite-de-requetes.md) et relecture des mails enregistrés en [4.3](004-03-enregistrement-idempotent.md) et [4.4](004-04-reception-des-pieces.md) comprises ([1.4](001-04-suite-de-contrat-executable.md)), et ajouter ces fichiers à la liste de `contract-phoenix` ([4.1](004-01-authentification-du-relais.md), point 12).

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| Résumés sans corps, en-têtes ni chemin (LIST-01) | Identique | — |
| Tri `created_at DESC, id DESC` (LIST-02) | Identique | — |
| `limit`, `offset` et `page`, paramètre vide = absent, entiers stricts (LIST-03, LIST-04) | Identique | — |
| Ordre des erreurs et textes (LIST-05) | Identique | — |
| `page = offset div limit + 1` (LIST-06) | Identique | — |
| Motif identique exigé, ancien motif multi-jokers accepté (LIST-09, DADDR-03) | Identique | — |
| Bcc compris, mail compté une fois (LIST-12, SHOW-04) | Identique | — |
| Même `404` pour un ID invalide, inconnu ou hors portée (SHOW-03, DEL-02) | Identique | — |
| `headers` toujours un objet (SHOW-02) | Identique | Ordre des en-têtes : `jsonb` (EC-02) |
| Mail supprimé pour toutes les adresses, fichiers effacés après (DEL-01, DEL-03) | Identique ; pièces et contenus supprimés dans la même transaction | — |
| Tri octet par octet de `GET /v1/addresses` (ADDR-01) | Identique | — |
| Adresses comparées sans accents (collation) | Comparaison exacte | EC-05 |
| Format d'ID Mailpit | Même contrôle `{1,64}` | EC-09 au jalon 9 |
| « Le mail reste dans Mailpit » (DEL-04) | Seule la copie de l'API est supprimée ; le brut reste au plus 7 jours dans Mailpit jusqu'à la bascule de la réception ([9.3](009-03-bascule-de-production.md)), puis dans l'archive du relais ([7.8](007-08-refus-archive-et-commandes.md)) ; texte neutre (point Documentation, confirmé en [9.6](009-06-documentation-de-la-reception.md)) | EC-26 |

## Tests

- **Portés** (CI de `v2/api`, `ConnCase`) :
  - `DeveloperRoutesTest`, hors les tests déjà portés en [4.6](004-06-jetons-et-portee.md) et [4.7](004-07-limite-de-requetes.md) : `testShowMessage`, `testShowMessageWithoutHeaders`, `testShowMessageOutsideTheTokenAddresses`, `testListPagination`, `testListOneAddress`, `testListInvalidParameters` (table complète, textes exacts), `testAddresses`, `testPatternListsEveryAddressItCovers`, `testPatternShowsAndDeletesTheMessagesItCovers`, `testLegacyPatternWithSeveralWildcardsStillWorks`, `testPatternInAddresses`, `testDeleteAddressMessagesWithAPattern`, `testDeleteMessage` et `testDeleteAddressMessages` ;
  - `MessageRepositoryTest` (`DataCase`) : `testListWithAddressFilter`, le volet comptes de `testRecipientsAndCountByAddress`, `testDeleteWithScope`, `testDeleteByAddress`, `testDeleteByPattern`, `testListExistsFindAndDeleteWithPatterns` (hors son volet `exists`, porté en [4.9](004-09-attente-wait-et-since.md)), `testPatternsAreExact`, `testCountByPattern`, `testFindIncludesStoragePath` (devenu : `find/2` rend l'`id` interne de chaque pièce, jamais son contenu ; il n'y a plus de chemin, [3.5](003-05-pieces-jointes-en-postgresql.md)) et `testFindWithScope`. Les autres tests de ce fichier sont portés en [3.6](003-06-retention-et-maintenance.md), [4.3](004-03-enregistrement-idempotent.md), [4.4](004-04-reception-des-pieces.md), [4.9](004-09-attente-wait-et-since.md) et [5.3](005-03-droits-et-perimetre.md) (`within`).
- **Nouveaux** :
  - propriété : pour toute portée générée, `list/2` rend exactement les mails dont un destinataire passe `MailScope.allows?/2`. Cela relie le module en mémoire à la requête SQL ;
  - paramètres : `limit[]=5`, `address[]=x`, clé répétée, `limit=0000000005` (10 chiffres → `400`) ;
  - suppression concurrente (`RealDbCase`) : `DELETE /v1/messages/{id}` pendant l'envoi d'une pièce donne `404` sur la pièce, et aucune ligne de `part_contents` ne reste ;
  - `DELETE /v1/addresses` sur 1 200 mails : 3 paquets, `deleted: 1200`, pièces et contenus supprimés ;
  - cascade : après `DELETE /v1/messages/{id}` d'un mail à trois pièces, `messages`, `parts`, `part_contents` et `message_recipients` n'ont plus aucune ligne à son nom ;
  - `GET /v1/messages/` → `404` (plug `TrailingSlash` de [3.1](003-01-projet-configuration-et-journal.md), à garder devant ces routes), et `Accept: text/html` → JSON sans `406` (garde contre un `plug :accepts`, à vérifier) ;
  - sortie : chaque date de réponse respecte `^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$`.
- **Contrat** : les fichiers `developer/*.test.ts` de [1.4](001-04-suite-de-contrat-executable.md), hors `wait` et `since`, verts dans `contract-phoenix`.

## Critères d'acceptation

- [ ] Les 14 tests HTTP portés et les 10 tests de `MessageRepositoryTest` du § Tests sont verts.
- [ ] Les cas `developer/*` de la suite de contrat, hors `wait` et `since`, sont verts contre Phoenix, limite comprise.
- [ ] En préproduction, à travers le proxy, `GET /v1/messages/{id}` montre `stored`, avec sa taille, une pièce juste sous `API_MAX_ATTACHMENT_SIZE` (envoyée comme en [4.4](004-04-reception-des-pieces.md)).
- [ ] Aucune réponse de l'API ne contient de champ hors contrat : ni `id` interne, ni `sha256`, ni contenu de pièce (test sur toutes les routes).
- [ ] `Amnesic.Time.api/1` est le seul formateur de date des contrôleurs de l'API (contrôle `grep` de `DateTime.to_iso8601` dans `lib/amnesic_web`).
- [ ] Le test de propriété portée ↔ SQL passe 1 000 essais en CI.

## Points d'attention

- **Total et page** sont lus par deux requêtes sans transaction, comme en V1. Un mail qui arrive entre les deux peut décaler la page : le SDK le tolère (SDK-16).
- **Ne pas** charger `text_body` et `html_body` dans `list/2` : ils peuvent peser 16 Mio chacun. Les sélections sont explicites, sans `select: m`.
- **Jeton du relais** : `GET /v1/messages` sans `address` liste tous les mails. C'est la seule lecture globale ; elle est limitée aux IP du relais ([4.6](004-06-jetons-et-portee.md)).
- **`count_by_address_and_pattern/2`** fait une requête par motif, comme la V1. Une liste de 50 motifs coûte 50 requêtes ; c'est acceptable aux volumes actuels, à mesurer en [4.11](004-11-compatibilite-sdk-et-parite.md).
- **Documentation** : la phrase V1 « le mail reste dans Mailpit » (DEL-04) n'est pas reprise. Le Dashboard ([5.5](005-05-accueil-et-mails.md), [5.10](005-10-documentation-integree.md)) et le README de [6.6](006-06-documentation-de-l-api-phoenix.md) emploient le texte neutre « Une copie brute reste au plus 7 jours sur le serveur de réception » (EC-26), vrai avec Mailpit (`MP_MAX_AGE=7d`) comme avec l'archive du relais ([7.8](007-08-refus-archive-et-commandes.md)). [9.6](009-06-documentation-de-la-reception.md) le confirme.
