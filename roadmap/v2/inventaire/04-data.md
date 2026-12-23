# Inventaire V1 — sous-système DONNÉES (base MySQL, fichiers, nettoyage)

Document de travail pour la roadmap V2 (Postfix + API Elixir/Phoenix + relais Elixir). Rien n'a été
modifié dans le dépôt. Sources lues (code, pas seulement les README) :

- `api/sql/schema.sql`, les 8 fichiers `api/sql/migrations/*.sql` ;
- `api/src/Persistence/` : `Database.php`, `FileStore.php`, `Maintenance.php`, `MaintenanceReport.php`,
  `MessageRepository.php`, `TokenRepository.php`, `UserRepository.php`, `OrganizationRepository.php`,
  `TeamRepository.php`, `LoginAttemptRepository.php`, `HealthRepository.php` ;
- `api/bin/create-admin.php`, `api/bin/cleanup.php` ;
- pour le contexte des requêtes : `Settings.php`, `Kernel.php`, `Auth/ScopeResolver.php`, `Auth/MailScope.php`,
  `Auth/ApiScope.php`, `Auth/LoginThrottle.php`, `Auth/PasswordPolicy.php`, `Mailpit/*.php`,
  `Action/CreateMessageAction.php`, `Action/UploadPartAction.php`, `Action/HealthAction.php`,
  `Action/Api/DeleteAddressMessagesAction.php`, `Action/Dashboard/MessagesController.php` (téléchargement, `cid:`),
  `Middleware/MaintenanceMiddleware.php`, `Dashboard/Session.php` ;
- tests : `api/tests/Integration/*.php` (9 fichiers), `api/tests/Support/TestDatabase.php`,
  `DatabaseTestCase.php`, `phpunit.xml.dist`, `.github/workflows/tests.yml` ;
- `api/README.md` (sections Rétention, Requêtes utiles, Dépannage, Mise à jour).

Conventions de ce document : « V1 » = code actuel ; « à préserver tel quel » = contrat ou comportement
observable à reproduire à l'identique ; « à adapter » = l'intention reste, la forme change ;
« obsolète en V2 » = disparaît avec Mailpit, OVH Perso ou PHP.

---

## Résumé

La couche de données V1 est une base **MySQL 8.4** (InnoDB, `utf8mb4`, collation
`utf8mb4_0900_ai_ci` sur **toutes** les tables), accédée en **PDO brut** (aucun ORM), plus un
**dossier de fichiers** (`var/messages/`) pour le contenu des pièces jointes et images intégrées.
Elle compte **17 tables** (préfixe `mailpit_`), toutes en `CREATE TABLE IF NOT EXISTS` dans
`schema.sql`, et 8 migrations idempotentes « à importer via phpMyAdmin » (OVH Perso : pas de shell,
pas de tâche planifiée obligatoire).

Trois familles de données :

1. **Mails** (`mailpit_messages`, `mailpit_parts`, `mailpit_message_recipients` + fichiers) : écrits
   par le relais (upsert idempotent par ID Mailpit, règles fines « version tronquée vs complète »,
   complétude calculée d'après l'état des pièces), lus par l'API développeurs et le Dashboard avec un
   filtrage de visibilité par **adresses exactes** et **motifs** (`qa-*@domaine`, traduits en
   `LIKE … ESCAPE '!'` comparés octet par octet), supprimés par la **rétention** (7 jours sur
   `created_at`, 4096 mails sur l'ordre d'arrivée `id`) et par les suppressions explicites.
2. **Comptes et droits** (`mailpit_users`, organisations, domaines, membres, équipes, membres
   d'équipe, listes, adresses de liste, abonnés, **jetons** `mailpit_tokens`) : relations en
   cascade (`ON DELETE CASCADE` partout), règle métier « un jeton suit son créateur » appliquée en
   SQL dans la même transaction que chaque retrait de droit.
3. **Données techniques** : tentatives et blocages de connexion (24 h / 72 h / bannissement
   permanent), seau de limite de requêtes des jetons (une ligne de recharge commune, 120 requêtes /
   2 min), pings de santé du relais (48 h).

Points durs pour la V2 :

- l'upsert des mails repose sur une **particularité MySQL** (affectations de
  `ON DUPLICATE KEY UPDATE` évaluées de gauche à droite, les suivantes voyant la nouvelle valeur de
  `truncated`) et sur le **nombre de lignes affectées** (1 / 2 / 0 → `created` / `updated` /
  `duplicate`) : non transposable tel quel en PostgreSQL ;
- la collation `utf8mb4_0900_ai_ci` rend **insensibles à la casse et aux accents** les unicités
  (identifiants, noms d'organisation, d'équipe, de liste, `mailpit_id`) **et la comparaison des
  adresses exactes** des destinataires (alors que les motifs sont comparés en binaire) : comportement
  partiellement voulu (testé), partiellement accidentel ;
- deux horloges coexistent (horloge MySQL `NOW(6)` pour les jetons, connexions, comptes, complétude ;
  horloge PHP pour les pings de santé, la rétention et `since`) ;
- le nettoyage est déclenché « à la traîne » des requêtes du relais, verrouillé par `flock` sur un
  fichier `.maintenance` : à remplacer par un vrai planificateur en Elixir ;
- reprise des données : les **mots de passe** sont des hachés **bcrypt `$2y$` coût 12**
  (`password_hash(PASSWORD_DEFAULT)` de PHP ≥ 8.4) avec mise à niveau à la connexion ; les **jetons**
  sont stockés en **SHA-256 hexadécimal non salé** du jeton complet `mpt_…` : tous deux portables en
  Elixir sans réinitialisation si l'on respecte les formats. Les mails sont éphémères (7 jours,
  4096 max) : leur reprise est optionnelle, celle des comptes / organisations / listes / jetons /
  bannissements est indispensable.

---

## Fonctionnalités et comportements

Légende verdict : **P** = à préserver tel quel ; **A** = à adapter ; **O** = obsolète en V2.

### 1. Connexion à la base

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-CNX-01 | Connexion PDO MySQL **paresseuse** : ouverte à la première requête (`pdo()` mémoïsé). Une requête refusée par le filtre IP ne touche jamais la base. | `Persistence/Database.php` | **A** — Ecto ouvre un pool au démarrage ; l'intention (ne pas solliciter la base pour une requête rejetée) se retrouve en plaçant les plugs de filtrage avant tout accès `Repo`. |
| DAT-CNX-02 | DSN `mysql:host=…;port=…;dbname=…;charset=utf8mb4`, `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES=false` (vraies requêtes préparées, `LIMIT ?` lié en entier). | `Database.php` | **A** — équivalents natifs Ecto. |
| DAT-CNX-03 | **`SET time_zone = '+00:00'`** à chaque connexion : `NOW(6)`, `CURRENT_TIMESTAMP(6)` et les colonnes `DATETIME(6)` sont en **UTC**. Les tests font de même. | `Database.php`, `TestDatabase.php` | **P** — en MyXQL : `after_connect`/option équivalente ; en PostgreSQL : `timestamptz` ou `timezone('UTC', now())`, sinon `now()` sur `timestamp without time zone` suit le fuseau du serveur. |
| DAT-CNX-04 | Codes `SQLSTATE 23000` interceptés pour traduire les doublons en valeurs métier (`null`, `false`, `'name'`, `'domain'`, `'prefix'`, `'exists'`). Pour les équipes, la contrainte violée est identifiée par **son nom dans le message d'erreur** (`uq_organization_prefix` → `'prefix'`, sinon `'name'`). | `UserRepository::register`, `OrganizationRepository::create/addMember/insertDomain`, `TeamRepository::create/rename/addMember/createList/addListAddress` | **P** (comportement) / **A** (forme : `unique_constraint(:prefix, name: :uq_organization_prefix)` dans les changesets ; garder les **noms** de contraintes). |

### 2. Mails : enregistrement (relais → `POST /v1/messages`)

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-MSG-01 | **Un mail = une ligne par ID Mailpit** (`UNIQUE uq_mailpit_id`). Upsert `INSERT … AS new ON DUPLICATE KEY UPDATE` dans une **transaction**. | `MessageRepository::save` (UPSERT_MESSAGE) | **P** — idempotence indispensable (le relais renvoie après redémarrage). |
| DAT-MSG-02 | Statut renvoyé d'après `rowCount()` MySQL : **1 → `created`**, **2 → `updated`**, **0 → `duplicate`** (rien n'a changé). `created` → HTTP 201, sinon 200. Le relais n'exploite que `complete/missing/too_large`, mais les tests vérifient le statut. | `save`, `CreateMessageAction` | **P** (contrat JSON) — à réimplémenter sans dépendre du « affected rows » MySQL (voir Impacts). |
| DAT-MSG-03 | Sur doublon, **seuls** `truncated`, `text_body`, `html_body`, `headers`, `return_path`, `message_date` peuvent changer. Tout le reste (sujet, expéditeur, destinataires JSON, `tags`, `size`, `attachments`, `snippet`, `smtp_username`, `mailpit_label`, `created_at`, `source_ip`, `payload`) garde **la première valeur reçue**. | UPSERT_MESSAGE | **P** (première écriture gagne) — attention : un tag ajouté dans Mailpit après coup n'est jamais propagé. |
| DAT-MSG-04 | Règle **tronqué / complet** (calcul de `truncated` EN PREMIER, puis les corps lisent la **nouvelle** valeur — ordre d'évaluation MySQL) : (a) nouvel envoi **sans aucun corps** (`text`, `html`, `headers` tous NULL = résumé) → drapeau inchangé ; (b) nouvel envoi **tronqué** alors que la ligne est **complète et a un corps** → drapeau reste 0 et les corps existants sont **gardés** (`COALESCE(ancien, nouveau)` : un corps manquant de l'ancienne version peut être comblé par le tronqué) ; (c) sinon drapeau = celui du nouvel envoi et les corps **nouveaux priment** (`COALESCE(nouveau, ancien)`) : une version complète remplace toujours une tronquée, une tronquée remplace une tronquée, un résumé n'efface rien. | UPSERT_MESSAGE, tests `testTruncated*`, `testSummary*` | **P** — table de décision à recoder explicitement (CASE sur l'ancienne ligne) ; ne pas compter sur l'ordre d'évaluation. |
| DAT-MSG-05 | `return_path` : remplacé seulement si le nouveau est non vide ; `message_date` : `COALESCE(nouveau, ancien)`. | UPSERT_MESSAGE | **P** |
| DAT-MSG-06 | Troncatures **en caractères (points de code)** avant écriture : `message_id` 998, `subject` 998, `snippet` 1000, `from_name` 255, `from_address` 320, `return_path` 320, `smtp_username` 255, `mailpit_label` 255 ; `text_body`/`html_body` coupés à **16 777 215 octets** sans couper un caractère UTF-8 (`mb_strcut`) ; `smtp_username` vide → NULL ; label vide → NULL. | `save`, `cut`, `cutBytes` | **P** — en Elixir, couper par **points de code** (pas `String.slice`, qui compte des graphèmes) sinon `value too long`. |
| DAT-MSG-07 | `headers` : NULL si absent du JSON, `'{}'` si objet vide, sinon JSON. Listes d'adresses stockées en JSON `[{"name":…,"address":…}]` (casse d'origine), encodage `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`. | `save`, `json()` | **P** (forme JSON exposée). MySQL trie déjà les clés d'objet JSON : l'ordre des en-têtes n'est **pas** conservé en V1 (seul l'ordre des valeurs d'un même en-tête l'est). |
| DAT-MSG-08 | `payload` = corps JSON brut reçu **moins** `Text`, `HTML`, `Headers` (réencodé seulement si l'une de ces clés existait, sinon chaîne reçue telle quelle). Jamais relu par l'application. | `CreateMessageAction` | **A/O** — format Mailpit ; en V2, remplacer par les métadonnées d'enveloppe Postfix (MAIL FROM, RCPT TO, IP client, queue ID) ou supprimer. |
| DAT-MSG-09 | Après l'upsert : `SELECT id … WHERE mailpit_id = ? FOR UPDATE` (verrou ligne pour la suite de la transaction), puis **destinataires** To+Cc+Bcc normalisés (`mb_strtolower(trim())`), vides ignorés, coupés à 320 caractères, dédoublonnés, insérés en `INSERT IGNORE` (un renvoi n'en ajoute pas, ne les retire pas). | `save`, `saveRecipients` | **P** |
| DAT-MSG-10 | **Pièces annoncées** : upsert par `(message_id, part_id)`. `status` = `too_large` si `Size > max_attachment_size`, sinon `pending`. Sur doublon : `kind`, `file_name`, `content_type`, `content_id` écrasés ; une pièce **`stored` garde sa taille réelle et son état** ; une pièce non stockée prend la nouvelle taille et le nouvel état (une limite relevée fait passer `too_large` → `pending`, abaissée `pending` → `too_large`). | UPSERT_PART, `testResendKeepsStoredParts` | **P** |
| DAT-MSG-11 | **Complétude** (`completed_at`) recalculée dans la transaction : complet si aucune pièce `pending` (`too_large` ne bloque pas) → `completed_at = COALESCE(completed_at, NOW(6))` (date de la première complétude gardée) ; sinon `NULL`. Une nouvelle pièce annoncée sur un mail complet le rend **incomplet**. Retour `{complete, missing[], too_large[]}` triés par `mailpit_parts.id`. | `refreshCompletion`, `completion` | **P** |
| DAT-MSG-12 | Après un mail **créé** (pas mis à jour), purge immédiate `prune(max_messages)` (1 paquet de 200 au plus), fichiers des mails supprimés effacés ; une erreur de purge est seulement journalisée (`[prune] …`), jamais renvoyée. | `CreateMessageAction::prune` | **A** — garder « au plus N mails » ; le déclenchement peut passer dans un job. |

### 3. Pièces : contenu et fichiers (`POST /v1/messages/{id}/part/{partId}`)

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-PART-01 | `findPart(mailpitId, partId)` : jointure messages/parts, renvoie `message_pk`, `kind`, `status`, `sha256`. `mailpit_id` comparé **sans la casse** (collation). | `MessageRepository::findPart` | **P** (sémantique) — casse : voir Risques. |
| DAT-PART-02 | Écriture en deux temps : `receive()` copie le flux par blocs de **1 Mio** dans `<storage>/.upload-<16 hex>` (ouverture exclusive `xb`), calcule taille et SHA-256, abandonne (fichier effacé, `null` → 413) dès que la taille dépasse la limite, **`fflush` + `fsync`** avant de répondre ; `commit()` fait un **`rename` atomique** vers `<storage>/<mailpitId>/part-<partId>` (remplace un fichier existant). Dossiers créés en **0700**. | `FileStore::receive/commit/ensureDir` | **P** (atomicité, fsync, empreinte) / **A** (implémentation Elixir : `File.open` + `:crypto.hash_init`, `File.rename`). |
| DAT-PART-03 | L'empreinte reçue (`X-Content-SHA256`) est comparée en temps constant (`hash_equals`) ; si différente : fichier temporaire jeté, 422. | `UploadPartAction` | **P** |
| DAT-PART-04 | `markPartStored` (transaction) : **verrouille la ligne du mail** (`SELECT … FOR UPDATE`) — deux envois simultanés ne calculent pas la complétude en même temps et une suppression attend ; `UPDATE` de la pièce (`status='stored'`, `size`, `sha256`, `storage_path`, `stored_at=NOW(6)`) ; 0 ligne → `null` (mail ou pièce disparus) → le fichier déjà posé est effacé (`deletePart`) et l'API répond 404. | `MessageRepository::markPartStored`, `UploadPartAction` | **P** |
| DAT-PART-05 | Pièce déjà `stored` : même empreinte → 200 `already-stored` (complétude recalculée) ; empreinte différente → 409. Pièce `too_large` → 409. | `UploadPartAction` | **P** |
| DAT-PART-06 | Le fichier est sur le disque **avant** la mise à jour en base : un plantage entre les deux laisse un fichier non référencé (nettoyé après 1 h, DAT-RET-06) et une pièce `pending` (renvoyée par le relais, le `rename` écrase). | `UploadPartAction` | **P** (propriété de reprise sur incident). |
| DAT-PART-07 | Lecture : `open(storage_path)` n'accepte **que** des chemins `^[A-Za-z0-9_-]{1,64}/part-[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` (jamais de `..`), renvoie handle + taille. Téléchargement Dashboard : `Content-Disposition` avec repli ASCII et `filename*=UTF-8''…`, type MIME validé sinon `application/octet-stream`, `CSP: sandbox`, `nosniff` ; nom par défaut `piece-<partId>`. | `FileStore::open/isPartPath`, `MessagesController::download` | **P** (sécurité) |
| DAT-PART-08 | Images intégrées : pour l'affichage HTML du Dashboard, chaque pièce `stored` de type `image/*` avec `content_id` (débarrassé de `<>`) est inlinée en `data:` base64 à la place de `cid:…` (comparaison aussi après `rawurldecode`). | `MessagesController::embedInlineImages` | **P** |

### 4. Mails : lecture et visibilité

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-VIS-01 | `list(limit, offset, addresses, oldestFirst, since, completeOnly, patterns, within)` : `COUNT(*)` puis `SELECT` des colonnes de résumé (**jamais** `text_body`, `html_body`, `headers` : jusqu'à 16 Mo chacun), tri **`created_at DESC, id DESC`** (ou ASC), `LIMIT/OFFSET`, puis les pièces des mails de la page (`ORDER BY id`). | `MessageRepository::list/parts/present` | **P** |
| DAT-VIS-02 | Sémantique des filtres : `addresses = null` → tous les mails (et `patterns` ignorés) ; `addresses = []` **et** `patterns = []` → **aucun mail** (court-circuit, pas de requête) ; sinon « au moins un destinataire To/Cc/Bcc est l'une des adresses **OU** correspond à l'un des motifs ». `within` (pages organisation/équipe/liste du Dashboard) : adresses et motifs mêlés, condition **ET** supplémentaire, éventuellement satisfaite par un **autre** destinataire ; `within = []` → aucun mail ; `within = null` → pas de condition. | `list`, `filter`, `recipientCondition`, `withinCondition` ; test `testWithinRestrictsTheMailsOfAPageToItsAddressesAndPatterns` | **P** |
| DAT-VIS-03 | Condition destinataires en sous-requête `id IN (SELECT message_id FROM mailpit_message_recipients WHERE address IN (…) OR address COLLATE utf8mb4_bin LIKE ? ESCAPE '!' OR …)` : un mail reçu par plusieurs adresses d'un motif n'est compté qu'une fois. | `recipientCondition` | **P** |
| DAT-VIS-04 | **Adresses exactes** comparées avec la collation de la colonne (`utf8mb4_0900_ai_ci`, index `idx_address`) → **insensible aux accents** (`cafe@x` = `café@x`, `ß` ≈ `ss`) ; **motifs** comparés **octet par octet** (`utf8mb4_bin`), comme `AddressPattern::matches()` en PHP (`mönapp-*` ≠ `monapp-*`). | `recipientCondition`, test `testPatternsAreExact` | **A** — décider : l'insensibilité aux accents des adresses exactes est une fuite de périmètre potentielle (voir Risques) ; les motifs binaires sont **P**. |
| DAT-VIS-05 | Motif → LIKE : `!` doublé, `%` et `_` échappés par `!`, puis `*` → `%`. Un seul joker accepté à la saisie, mais les anciens motifs à plusieurs jokers restent compris. | `AddressPattern::toLike` | **P** |
| DAT-VIS-06 | `since` : `created_at >= tronque_ms(since) + 1 ms` (UTC) — « strictement après, à la milliseconde près » : un mail reçu à `…33.809512` n'est pas après `…33.809Z`, sa propre date affichée. | `filter`, test `testListAndExistsWithSinceAndCompleteOnly` | **P** (contrat SDK `since`). |
| DAT-VIS-07 | `completeOnly` → `completed_at IS NOT NULL` (utilisé avec `wait`). | `filter` | **P** |
| DAT-VIS-08 | `exists()` : `SELECT 1 … LIMIT 1` **hors transaction** (autocommit) pour voir, à chaque seconde de `wait`, les mails écrits par une autre connexion. | `exists`, test `testExistsSeesMessagesSavedByAnotherConnection` | **P** (sémantique) / **A** (peut devenir PubSub + requête de confirmation). |
| DAT-VIS-09 | `find(mailpitId, addresses, withPath, patterns, within)` : mail complet (`text`, `html`, `headers` décodé) avec mêmes conditions de visibilité ; `withPath=true` (Dashboard) ajoute `storage_path` aux pièces, `false` pour l'API. `null` si inconnu **ou hors périmètre** (indistinguable → 404). | `find` | **P** |
| DAT-VIS-10 | Présentation (`present`) : `id` = **mailpit_id** (pas la clé primaire) ; `from` = `null` si nom et adresse vides ; dates au format **`YYYY-MM-DDTHH:MM:SS.mmmZ`** (toujours 3 décimales, UTC) ; `username`/`label`/`date` nullables ; `complete` = `completed_at IS NOT NULL` ; `truncated` booléen ; JSON invalide ou NULL → `[]`. L'API force `headers` en objet (`{}`). | `present`, `isoDate`, `decode`, `ShowMessageAction` | **P** |
| DAT-VIS-11 | `recipients()` : toutes les adresses ayant reçu un mail avec leur nombre, `GROUP BY address ORDER BY address` (collation ai_ci : regroupement et tri insensibles casse/accents). `recipientsMatching(patterns)` : idem filtré par motifs (binaire). | `recipients`, `recipientsMatching` | **P** (filtre « Messages » du Dashboard). |
| DAT-VIS-12 | `countByAddress(addresses)` : compte par adresse, 0 pour les absentes ; le résultat SQL est renormalisé (`Address::normalize`) et n'est retenu que si la clé demandée existe (une ligne `café@x` ne remplit pas la clé `cafe@x`). `countByPattern` : un `COUNT(*)` de mails par motif (un mail compte une fois par motif). `countByAddressAndPattern` : fusion triée **octet par octet** (`ksort SORT_STRING`). | `countBy*` | **P** (`GET /v1/addresses`, page Liste). |
| DAT-VIS-13 | Périmètre d'un compte Dashboard (`ScopeResolver`), relu **à chaque requête** : super admin → tout ; admin d'organisation → `*@<domaine>` pour chaque domaine ; manager d'équipe → `<préfixe>*@<domaine>` sur chaque domaine de l'organisation ; membre d'équipe → adresses/motifs des listes **auxquelles il est abonné et dont il est encore membre de l'équipe**. Rôles cumulés (UNION ALL, dédoublonné en PHP). Aucune organisation → aucun mail. | `Auth/ScopeResolver.php`, `MailScope.php`, `ScopeResolverTest` | **P** |
| DAT-VIS-14 | Périmètre d'un jeton (`TokenRepository::scope`) : adresses/motifs de **sa liste au moment de l'appel**, triés octet par octet ; un ajout/retrait d'adresse vaut à la requête suivante. Jeton du relais : tout. | `TokenRepository::scope`, `ApiScope` | **P** |

### 5. Mails : suppression et rétention

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-DEL-01 | `delete(mailpitId, addresses, patterns)` : transaction, `SELECT id … [condition de périmètre] FOR UPDATE`, puis `DELETE` (pièces et destinataires par cascade). `false` si inconnu ou hors périmètre, ou si `addresses=[]` et `patterns=[]`. Le dossier du mail est effacé ensuite par l'appelant. | `MessageRepository::delete`, `DeleteMessageAction`, `MessagesController::deleteMessage` | **P** |
| DAT-DEL-02 | `deleteByAddress` / `deleteByPattern` : transaction, sélection `FOR UPDATE` de **tous** les mails dont un destinataire correspond (sans limite), suppression par paquets de **500** IDs ; un mail envoyé à plusieurs adresses est supprimé **pour toutes** (même hors périmètre du jeton pour les autres destinataires). Renvoie les ID Mailpit pour effacer les fichiers. | `deleteByRecipients`, `DeleteAddressMessagesAction` | **P** (contrat documenté) — attention à la taille de transaction. |
| DAT-RET-01 | **Rétention par âge** : `deleteReceivedBefore(now − max_age_days × 86400)` sur **`created_at`** (réception par Mailpit, colonne indexée), du plus ancien au plus récent (`ORDER BY created_at, id`), `SELECT … LIMIT batch FOR UPDATE` puis `DELETE`, paquets de **200**. Borne exclusive (`created_at < limite`). L'instant de référence vient de l'horloge **PHP** (`time()`). | `deleteReceivedBefore`, `Maintenance::clean` | **P** (7 jours) / **A** (source d'horloge à unifier). |
| DAT-RET-02 | **Rétention par nombre** : `prune(keep)` garde les `keep` mails les plus récents **par ordre d'arrivée dans l'API (`id`)**, pas par `created_at` : seuil = `SELECT id ORDER BY id DESC LIMIT 1 OFFSET keep`, puis suppression des `id <= seuil` par paquets (`ORDER BY id LIMIT batch FOR UPDATE`). `keep < 1` → rien. | `prune`, `testPruneKeepsTheMostRecent`, `testPruneByBatches` | **P** — dépend de la monotonie de l'auto-incrément (séquence à recaler après import). |
| DAT-RET-03 | `Maintenance::runIfDue()` : appelée **après** chaque requête **acceptée** du relais (mail, pièce, ping santé — donc au moins toutes les 30 s), jamais pour les autres routes ; au plus une fois par **15 min** ; date du dernier passage dans `<storage>/.maintenance` (timestamp Unix en texte) ; verrou **`flock` non bloquant** (une autre requête qui nettoie → on n'attend pas) ; si le verrou n'est pas supporté, on nettoie quand même ; date future ou illisible → nettoyage ; date écrite **avant** le nettoyage (un échec n'est pas relancé à chaque requête) ; si le passage n'a pas fini (limite de paquets), date remise à **0** pour repasser dès la requête suivante. Ne lève **jamais** d'exception (`[maintenance] nettoyage impossible : …` dans le log) et ne modifie pas la réponse. | `Maintenance.php`, `MaintenanceMiddleware.php`, `Kernel.php` | **A** — remplacer par un job planifié (Oban/Quantum/GenServer) ; garder intervalle, paquets, non-blocage de la requête, et l'idempotence. Le fichier `.maintenance` devient **O**. |
| DAT-RET-04 | Ordre d'un passage : (1) âge (si `max_age_days > 0`), (2) nombre (si `max_messages > 0`), (3) fichiers temporaires périmés, (4) orphelins. Étapes 1–2 : au plus **5 paquets de 200** (1000 mails) par passage automatique ; `run()` (CLI) sans limite et **bloquant** sur le verrou. `finished=false` si une des étapes 1–2 a atteint sa limite. | `Maintenance::clean/purge` | **P** |
| DAT-RET-05 | Après chaque paquet, dossiers des mails supprimés effacés (`deleteMessage` : fichiers puis `rmdir`) ; un échec compte une erreur et le dossier sera repris comme orphelin. | `Maintenance::purge`, `FileStore::deleteMessage` | **P** |
| DAT-RET-06 | **Orphelins** (seulement ce qui n'a pas bougé depuis **1 h**, `ORPHAN_AGE`, dates `lstat`, liens jamais suivis) : fichiers `.upload-*` ; dans chaque dossier au nom d'ID valide, fichiers non référencés par `mailpit_parts.storage_path` ; dossier d'un mail **inconnu en base** s'il est vide après coup. Correspondance dossier ↔ mail **insensible à la casse** (`strtolower`, pour imiter MySQL). Les autres entrées (`.gitkeep`, `.htaccess`, `pas.un.mail/`) ne sont **jamais** touchées. | `Maintenance::deleteOrphans`, `FileStore::deleteStaleUploads/messageDirectories/messageFiles/deleteFile/deleteDirectoryIfEmpty`, `MessageRepository::storedPaths` (paquets de 500) | **P** (sauf la règle de casse : **A**). |
| DAT-RET-07 | Bilan `MaintenanceReport` (expired, pruned, uploads, directories, files, errors, finished) ; ligne de log `[maintenance] mails supprimés : X trop anciens, Y au-delà de max_messages ; effacés : … ; N effacements impossibles ; la suite au prochain passage` seulement si non vide. | `MaintenanceReport.php` | **A** (format de log libre en V2 ; garder un résumé). |
| DAT-RET-08 | `bin/cleanup.php` : CLI uniquement (404 depuis le web), vérifie `vendor/` et `config.php`, même log et rotation que l'API, `Maintenance::run()`, résumé aligné en colonnes, **code de sortie 1** s'il y a des erreurs (détail dans le log) ou en cas d'échec (`Nettoyage impossible : …`). | `bin/cleanup.php` | **A** — tâche `mix`/commande de release (`bin/amnesic eval …`). |
| DAT-RET-09 | Pings de santé : à **chaque** ping, suppression des pings de plus de **48 h** (horloge PHP). | `HealthAction`, `HealthRepository::purgeBefore` | **P** (ou job planifié). |
| DAT-RET-10 | Tentatives de connexion : à **chaque** tentative, suppression de celles de plus de 24 h et des blocages expirés (`blocked_until <= NOW(6)`) ; les **bannissements** (`blocked_until NULL`) ne sont jamais purgés. | `LoginAttemptRepository::purge` | **P** |

### 6. Jetons développeurs

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-TOK-01 | Création : `mpt_` + `bin2hex(random_bytes(24))` = **52 caractères** (`^mpt_[0-9a-f]{48}$`) ; stockés : `token_hash = sha256(jeton complet)` en **hexadécimal minuscule, non salé** ; `token_hint` = **12 premiers caractères** (`mpt_` + 8 hex) ; `name` coupé à 255 caractères ; `list_id` et `created_by` obligatoires. Le jeton en clair n'est renvoyé qu'une fois. | `TokenRepository::create`, `testCreateStoresOnlyTheHash` | **P** — indispensable pour que les jetons existants (scripts CI, SDK) restent valides. |
| DAT-TOK-02 | Authentification : refus immédiat si pas de préfixe `mpt_` ou longueur > 128 ; recherche par `token_hash` (index unique) ; `last_used_at = NOW(6)` mis à jour **au plus une fois par minute** (condition SQL). | `authenticate`, `testAuthenticate`, `testLastUsedIsUpdatedAtMostOncePerMinute` | **P** |
| DAT-TOK-03 | **Limite de requêtes** : seau de `rate_limit` (120) par jeton ; `rate_remaining NULL` = seau plein ; prise atomique `UPDATE … SET rate_remaining = LEAST(L, COALESCE(rate_remaining, L)) - 1 WHERE id = ? AND LEAST(…) >= 1` (deux appels simultanés ne prennent jamais la même unité ; une limite abaissée vaut tout de suite). Refus → aucune unité prise, renvoie **Retry-After** = secondes jusqu'à la prochaine recharge, `ceil`, borné **[1, 120]**. `rate_limit = 0` → toujours permis, **aucune écriture**. Jeton inconnu → permis (401 ailleurs). Le jeton du relais n'est jamais limité. | `take`, tests `testEachTokenHas120RequestsUntilTheNextRefill`, `testConfiguredLimit`, `testZeroDisablesTheLimit`, `testUnknownTokenIsNotLimited` | **P** (contrat 429 + `Retry-After`). |
| DAT-TOK-04 | **Recharge commune** : table `mailpit_token_refill` (ligne `id = 1`). Si la dernière recharge date de ≥ 120 s (**ou** est ≥ 120 s « dans le futur », horloge reculée), la première requête de **n'importe quel** jeton, dans une transaction : `INSERT … ON DUPLICATE KEY UPDATE refilled_at = IF(dû, maintenant, refilled_at)` (revérifié sous verrou ; 1 ou 2 lignes = c'est à elle) puis `UPDATE mailpit_tokens SET rate_remaining = NULL WHERE rate_remaining IS NOT NULL` (tous les seaux pleins, rien ne se reporte). La période repart de la première requête après une pause. Cas courant : une seule lecture. Ligne créée si absente. Horloge : **MySQL `NOW(6)`** (commune à tous les processus) ; les tests injectent l'heure. | `refillIfDue`, tests `testAllBucketsAreRefilledTogether`, `testPeriodRestartsAtTheFirstRequestAfterAPause`, `testClockGoingBackwardsDoesNotBlockTheRefills`, `testTakeUsesTheMysqlClockByDefault` | **P** (sémantique) / **A** (mécanisme : base si plusieurs nœuds, ETS si un seul nœud). |
| DAT-TOK-05 | « **Un jeton suit son créateur** » : `deleteWhereCreatorLostAccess(userId)` supprime les jetons du compte sur les listes d'équipes qu'il ne voit plus (ni membre de l'équipe, ni admin de l'organisation, ni super admin), appelée **dans la transaction** de : retrait d'une équipe, retrait d'une organisation, changement de rôle d'organisation, changement de rôle d'instance. Sans effet après une promotion. Compte supprimé → tous ses jetons (suppression **explicite** dans la transaction + FK `ON DELETE CASCADE`). | `TokenRepository::deleteWhereCreatorLostAccess`, `UserRepository::setRole/delete`, `OrganizationRepository::setRole/removeMember`, `TeamRepository::removeMember` | **P** |
| DAT-TOK-06 | Jetons supprimés avec leur liste (FK `fk_tokens_list` CASCADE), donc avec l'équipe et l'organisation (cascades en chaîne). Changer le rôle **d'équipe** (manager ↔ member) ne touche pas aux jetons. | schéma, `TeamRepository::setRole` | **P** |
| DAT-TOK-07 | `forList(listId)` : jetons d'une liste du plus récent au plus ancien (`ORDER BY id DESC`) avec l'identifiant du créateur ; `find`, `delete` (false si absent). | `forList/find/delete` | **P** |

### 7. Comptes du Dashboard

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-USR-01 | Deux rôles d'instance `admin` (super admin) / `member` ; deux états `pending` / `active` ; `must_change_password` ; `signup_ip` = **ip_key** (IPv4 exacte ou `/64` d'IPv6), NULL pour un compte créé par `create-admin`. | `UserRepository`, schéma | **P** |
| DAT-USR-02 | `register` : membre `pending`, renvoie `null` si l'identifiant existe (**insensible à la casse et aux accents** via `uq_username`). `approve` : seulement si `pending` (`approved_at = NOW(6)`). `hasAdmin` : au moins un admin **actif**. `countPending`. `recentSignups(ipKey, secondes)` sur `created_at` (horloge MySQL) — limite 5 inscriptions / h / adresse, 100 en attente max (contrôleur). | `UserRepository`, `SignUpController` (constantes) | **P** |
| DAT-USR-03 | `all()` : comptes `pending` d'abord (du plus ancien au plus récent), puis les autres par identifiant ; **sans le haché** ; avec le nombre d'organisations. | `UserRepository::all` | **P** |
| DAT-USR-04 | Mot de passe : `password_hash(PASSWORD_DEFAULT)` = **bcrypt `$2y$`, coût 12** (PHP ≥ 8.4) ; politique : ≥ 12 caractères, ≤ **72 octets**, UTF-8 valide, aucun caractère de contrôle `\x00-\x1F\x7F`. Mot de passe provisoire : 20 caractères dans un alphabet sans ambiguïté (`abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789`). | `PasswordPolicy.php`, `create-admin.php` | **A** (algorithme possible Argon2 en V2) — **P** pour la vérification des hachés existants. |
| DAT-USR-05 | **Mise à niveau du haché à la connexion** : si `password_needs_rehash` (coût ≠ 12, ancien algo), nouveau haché enregistré (`updatePassword`) sans toucher `must_change_password`. Haché factice `$2y$12$…` vérifié quand l'identifiant n'existe pas (temps de réponse identique). Un « mot de passe » qui n'est pas un haché (`password_get_info` → algo null) est signalé dans le log. | `LoginThrottle::attempt`, `testOutdatedHashIsUpgraded`, `testFailureReasonIsLoggedButNotReturned` | **P** (pattern) / **A** (cible Argon2id possible). |
| DAT-USR-06 | `changePassword(hash, provisional)` fixe `must_change_password` ; `setRole` (transaction + nettoyage des jetons) ; `delete` (transaction : jetons puis compte ; ses appartenances partent par cascade, **les mails restent**). | `UserRepository` | **P** |
| DAT-USR-07 | Session Dashboard = **session PHP en fichiers** (pas de table) ; elle garde une empreinte du haché : un changement de mot de passe ferme les autres sessions. | `Dashboard/Session.php` | **A/O** — sessions Phoenix ; garder l'invalidation au changement de mot de passe (une mise à niveau de haché à la connexion change aussi l'empreinte). |
| DAT-USR-08 | `bin/create-admin.php` : invite (saisie masquée `stty -echo`), identifiant `mb_strtolower(trim)`, 1–255 caractères, sans espace ; mot de passe ≥ 12 caractères, ≤ 72 octets, sans contrôle, confirmé ; **n'écrit pas en base** : affiche une requête `INSERT INTO mailpit_users (…, 'admin', 'active', NOW(6)) AS new ON DUPLICATE KEY UPDATE password, role, status, must_change_password = 0, approved_at = COALESCE(ancien, nouveau)` (échappement `\`→`\\`, `'`→`''`). Un identifiant existant est promu admin actif et son mot de passe remplacé. | `bin/create-admin.php` | **A** — en V2 (hors OVH Perso), commande de release qui écrit directement ; garder la sémantique « crée ou réinitialise + promeut ». |

### 8. Organisations, domaines, équipes, listes

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-ORG-01 | `create(name, domain)` en transaction : organisation puis premier domaine ; `'name'` si nom pris (**casse et accents ignorés**), `'domain'` si domaine déjà attribué (rollback). | `OrganizationRepository::create` | **P** |
| DAT-ORG-02 | Domaine : clé primaire `domain` (un domaine = une organisation) ; `addDomain` → `'added'` / `'mine'` / `'taken'` / `'limit'` (**20** domaines max ; `'mine'` prioritaire sur la limite) ; contrôle puis insertion **hors transaction** (course possible sur la limite, pas sur l'unicité). Les admins voient aussitôt les mails **déjà reçus** du domaine. | `addDomain`, `testDomainLimit` | **P** |
| DAT-ORG-03 | `removeDomain` (transaction) : retire le domaine **et** les adresses de listes des équipes de l'organisation dont la partie après le **dernier `@`** est ce domaine (`SUBSTRING_INDEX(address,'@',-1)`), motifs compris. | `removeDomain`, `testRemovingADomainEmptiesItsAddressesFromTheLists` | **P** |
| DAT-ORG-04 | Membres (`admin`/`member`) : `addMember` (false si déjà membre), `setRole` (transaction + jetons), `removeMember` (transaction : désabonnements des listes de l'organisation, retraits des équipes de l'organisation, retrait de l'organisation, jetons). Listes triées : admins d'abord puis identifiant. | `OrganizationRepository` | **P** |
| DAT-ORG-05 | `delete(org)` : une seule requête ; cascades : domaines, membres, équipes → membres d'équipe, listes → adresses, abonnés, **jetons**. **Les mails restent.** | `delete`, `testDeleteRemovesEverythingButTheAccountsAndTheMails` | **P** |
| DAT-TEAM-01 | `create(org, name, prefix)` : refus `'name'` si un nom identique en `mb_strtolower` existe, `'prefix'` si **recouvrement** (`str_starts_with` dans un sens ou l'autre : `qa-` / `qa-mobile-` / `q` refusés, `qa.` et `qa-` acceptés) ; contrôle applicatif **sans verrou** (deux créations simultanées de préfixes qui se recouvrent passent ; seule l'égalité exacte est garantie par `uq_organization_prefix`). | `TeamRepository::create`, `Prefix::overlaps`, `testTeamsReservePrefixesThatNeverOverlap` | **P** — envisager un verrou/contrainte (voir Risques). |
| DAT-TEAM-02 | `rename` → `'renamed'` / `'unchanged'` (nom strictement identique) / `'name'` (autre équipe du même nom, casse **et accents** ignorés : `'dev'` refusé si `'Dév'` existe, garanti par la clé unique) / `'unknown'`. Sa propre casse peut changer. Préfixe, membres, listes, jetons inchangés. | `rename`, `testTeamIsRenamedWithoutTouchingItsPrefixMembersOrLists` | **P** |
| DAT-TEAM-03 | Membres d'équipe `manager`/`member` ; `removeMember` (transaction : désabonnements des listes de l'équipe, retrait, jetons). `visibleInOrganizations(user, superAdmin)` : équipes des organisations dont le compte est **membre** (toutes s'il en est admin ou super admin, sinon les siennes), triées `name, id`, avec son rôle ou `null` ; un super admin hors de toute organisation n'y voit rien. | `TeamRepository`, `testTeamsVisibleInTheSidebar` | **P** |
| DAT-LIST-01 | Listes : nom unique **par équipe** (casse/accents ignorés, **seulement** par la base) ; `lists(team, user)` avec nombres d'adresses, d'abonnés et `subscribed` ; `subscriptions(user)` : listes abonnées **dans des équipes dont il est encore membre**, triées organisation, équipe, liste, id. | `TeamRepository::createList/lists/subscriptions` | **P** |
| DAT-LIST-02 | Adresses de liste : PK `(list_id, address)` ; `addListAddress` → `'exists'` (comparaison PHP stricte puis clé primaire ai_ci), `'limit'` (**255** max, contrôle sans verrou), `'added'`. Le dépôt **ne vérifie pas** que l'adresse est sous le préfixe de l'équipe (c'est le contrôleur, `Prefix::covers`). | `addListAddress`, `testListAddressLimit` | **P** |
| DAT-LIST-03 | Abonnés : `INSERT IGNORE` (false si déjà abonné), désabonnement, `subscribers` triés par identifiant. | `subscribe/unsubscribe/subscribers` | **P** |

### 9. Connexion au Dashboard (données de limitation)

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-LOGIN-01 | Tentative **enregistrée avant** la vérification du mot de passe (requêtes simultanées ne dépassent pas la limite) ; si le comptage dépasse déjà la limite, la tentative est supprimée et le blocage posé. | `LoginThrottle::attempt`, `LoginAttemptRepository::record/delete` | **P** |
| DAT-LOGIN-02 | Comptage en **une requête** sur l'index de l'adresse : `pair` = échecs de cet identifiant depuis cette `ip_key` non `cleared`, `ip` = tous les échecs de l'adresse (y compris `cleared`), fenêtre `attempted_at > NOW(6) − 24 h`. | `recent` | **P** |
| DAT-LOGIN-03 | 5 échecs (identifiant, adresse) → blocage **72 h** de cet identifiant **depuis cette adresse** (un blocage en cours n'est pas prolongé) ; 30 échecs de l'adresse → **bannissement permanent** (ligne `username=''`, `blocked_until NULL`), pour tous les identifiants ; bannissement prioritaire sur le blocage ; `Retry-After` = secondes restantes (≥ 1). Succès : tentative supprimée et échecs de la paire marqués `cleared=1` (comptent encore pour l'adresse). Débannir = `DELETE FROM mailpit_login_blocks WHERE ip_key = '…'` (requête écrite dans le log). | `LoginAttemptRepository::blocked/block/ban/clear`, `LoginThrottleTest` | **P** |
| DAT-LOGIN-04 | `ip_key` : IPv4 exacte ; IPv4 mappée `::ffff:a.b.c.d` → IPv4 ; IPv6 → préfixe `/64` (`2001:db8:1:2::/64`) ; valeur non IP gardée telle quelle (45 caractères max). Identifiant comparé en `mb_strtolower(trim())`, même s'il n'existe pas. | `LoginThrottle::ipKey` | **P** |

### 10. Pings de santé

| ID | Description précise | Source(s) | Verdict |
|---|---|---|---|
| DAT-HEALTH-01 | `record(receivedAt, latency_ms, pending, failed, source_ip, label)` : **toutes les dates viennent de l'horloge PHP (UTC)**, jamais de `NOW()` (la base peut être sur un autre serveur et la page Statut compare à l'heure de PHP) ; microsecondes gardées ; `source_ip` ≤ 45, `label` ≤ 255 caractères. | `HealthRepository` | **P** (une seule horloge) |
| DAT-HEALTH-02 | `since(from)` (inclus, tri `received_at, id`), `lastBefore(before)` (« l'historique remonte-t-il plus loin ? »), `purgeBefore`. | `HealthRepository`, `HealthRepositoryTest` | **P** |
| DAT-HEALTH-03 | `pending` = mails en attente **dans Mailpit**, `failed` = mails tagués `relay-failed` dans Mailpit (NULL = Mailpit injoignable). | schéma, `HealthAction` | **A** — avec Postfix : file d'attente Postfix / spool du relais Elixir. |

---

## Contrats externes

### A. Tables (schéma final `schema.sql`, MySQL 8.4, InnoDB, `utf8mb4`, `utf8mb4_0900_ai_ci`)

Notation : `NN` = NOT NULL ; `D` = défaut ; « ai_ci » rappelle que la colonne compare sans casse ni accents.

#### A.1 `mailpit_messages` — un mail
| Colonne | Type | Contraintes / défaut | Remarques |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK, AUTO_INCREMENT | Interne. **Ordre d'arrivée** (sert à `prune`). Jamais exposé par l'API. |
| `mailpit_id` | VARCHAR(64) | NN, **UNIQUE `uq_mailpit_id`** (ai_ci) | ID public (`id` dans le JSON, URL, nom de dossier). Format `^[A-Za-z0-9_-]{1,64}$`. |
| `message_id` | VARCHAR(998) | NN D `''` | En-tête Message-ID. |
| `from_name` | VARCHAR(255) | NN D `''` | |
| `from_address` | VARCHAR(320) | NN D `''`, index `idx_from_address` | Index non utilisé par le code applicatif (requêtes manuelles). |
| `to_addresses`, `cc_addresses`, `bcc_addresses`, `reply_to` | JSON | NN | `[{"name":…,"address":…}]`, casse d'origine. |
| `subject` | VARCHAR(998) | NN D `''` | |
| `snippet` | TEXT | NN | Coupé à 1000 caractères (Mailpit donne 200 octets, puis `...`). |
| `text_body`, `html_body` | MEDIUMTEXT | NULL | ≤ 16 777 215 octets. NULL = résumé seul (ancien webhook direct). |
| `headers` | JSON | NULL | `{"Nom": ["valeur", …]}`. |
| `return_path` | VARCHAR(320) | NN D `''` | |
| `message_date` | DATETIME(6) | NULL | En-tête Date (UTC) ; la « date zéro » Go `0001-01-01…` est ignorée (NULL). |
| `tags` | JSON | NN | Tags Mailpit (liste de textes). |
| `size` | BIGINT UNSIGNED | NN D 0 | Taille totale (octets), fournie par Mailpit (entier ou flottant accepté). |
| `attachments` | INT UNSIGNED | NN D 0 | Nombre de pièces jointes (Mailpit). |
| `smtp_username` | VARCHAR(255) | NULL | |
| `mailpit_label` | VARCHAR(255) | NULL | En-tête HTTP `Mailpit-Label` (RELAY_LABEL). |
| `created_at` | DATETIME(6) | NN, index `idx_created_at` | Réception par **Mailpit** (UTC). Tri des listes, `since`, rétention par âge. |
| `received_at` | DATETIME(6) | NN D `CURRENT_TIMESTAMP(6)` | Réception par l'API (horloge MySQL). |
| `source_ip` | VARCHAR(45) | NN | IP du relais. |
| `payload` | JSON | NN | Corps brut sans Text/HTML/Headers. |
| `completed_at` | DATETIME(6) | NULL, index `idx_completed_at` | NULL = incomplet. Date de la première complétude. |
| `truncated` | TINYINT(1) | NN D 0 | Ajoutée par migration `AFTER completed_at`. |

#### A.2 `mailpit_parts` — pièces annoncées
| Colonne | Type | Contraintes / défaut | Remarques |
|---|---|---|---|
| `id` | BIGINT UNSIGNED | PK AI | Ordre des pièces (`ORDER BY id`) dans les réponses et `missing`. |
| `message_id` | BIGINT UNSIGNED | NN, **FK `fk_parts_message` → messages(id) ON DELETE CASCADE** | |
| `part_id` | VARCHAR(50) | NN, **UNIQUE `uq_message_part (message_id, part_id)`** | PartID Mailpit `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` ; sert de nom de fichier. |
| `kind` | ENUM('attachment','inline') | NN | `inline` = image `cid:`. |
| `file_name`, `content_type`, `content_id` | VARCHAR(255) | NN D `''` | Coupés à 255 caractères. |
| `size` | BIGINT UNSIGNED | NN D 0 | Taille annoncée, puis réelle une fois `stored`. |
| `status` | ENUM('pending','stored','too_large') | NN D `'pending'`, index `idx_status` | |
| `sha256` | CHAR(64) | NULL | Hex minuscule. |
| `storage_path` | VARCHAR(255) | NULL | `<mailpit_id>/part-<part_id>`, relatif à `storage_dir`. |
| `stored_at` | DATETIME(6) | NULL | `NOW(6)` à chaque enregistrement. |

#### A.3 `mailpit_message_recipients` — index des destinataires
| Colonne | Type | Contraintes |
|---|---|---|
| `message_id` | BIGINT UNSIGNED | NN, **FK `fk_recipients_message` CASCADE** |
| `address` | VARCHAR(320) | NN, minuscules ; PK `(message_id, address)` (ai_ci : `café@x` et `cafe@x` d'un même mail = doublon ignoré) ; index **`idx_address (address, message_id)`** |

Remplie par `saveRecipients` et, pour les mails antérieurs, par `JSON_TABLE` dans la migration `2026-11-dashboard-tokens.sql`.

#### A.4 `mailpit_users`
| Colonne | Type | Contraintes / défaut |
|---|---|---|
| `id` | INT UNSIGNED | PK AI (exposé dans les URL du Dashboard) |
| `username` | VARCHAR(255) | NN, **UNIQUE `uq_username`** (ai_ci) |
| `password` | VARCHAR(255) | NN — haché `password_hash` |
| `role` | ENUM('admin','member') | NN D `'member'` |
| `status` | ENUM('pending','active') | NN D `'pending'`, index `idx_status` |
| `must_change_password` | TINYINT(1) | NN D 0 |
| `created_at` | DATETIME(6) | NN D `CURRENT_TIMESTAMP(6)` |
| `approved_at` | DATETIME(6) | NULL |
| `signup_ip` | VARCHAR(45) | NULL ; index `idx_signup_ip_created_at (signup_ip, created_at)` |

Historique : ancienne `mailpit_admins (id, username, password)` renommée ; les comptes migrés sont devenus `admin`/`active` avec `created_at` = date de migration.

#### A.5 `mailpit_organizations`
`id` INT UNSIGNED PK AI ; `name` VARCHAR(100) NN **UNIQUE `uq_name`** (ai_ci) ; `created_at` DATETIME(6) D now.

#### A.6 `mailpit_organization_domains`
`domain` VARCHAR(253) **PK** (minuscules, ASCII par validation) ; `organization_id` INT UNSIGNED NN, index `idx_organization`, **FK `fk_organization_domains_organization` CASCADE** ; `created_at`.

#### A.7 `mailpit_organization_members`
PK `(organization_id, user_id)` ; `role` ENUM('admin','member') D `'member'` ; `created_at` ; index `idx_user (user_id)` ; FK vers organizations **CASCADE** et users **CASCADE**.

#### A.8 `mailpit_teams`
`id` INT UNSIGNED PK AI ; `organization_id` NN FK **CASCADE** ; `name` VARCHAR(100) ; `prefix` VARCHAR(32) (minuscules) ; `created_at` ; **UNIQUE `uq_organization_name (organization_id, name)`** et **UNIQUE `uq_organization_prefix (organization_id, prefix)`** (le nom de cette contrainte est lu par le code).

#### A.9 `mailpit_team_members`
PK `(team_id, user_id)` ; `role` ENUM('manager','member') D `'member'` ; `created_at` ; index `idx_user` ; FK teams **CASCADE**, users **CASCADE**.

#### A.10 `mailpit_lists`
`id` INT UNSIGNED PK AI ; `team_id` NN FK **CASCADE** ; `name` VARCHAR(100) ; `created_at` ; **UNIQUE `uq_team_name (team_id, name)`**.

#### A.11 `mailpit_list_addresses`
PK `(list_id, address)` ; `address` VARCHAR(320) (adresse ou motif, minuscules) ; `created_at` ; FK lists **CASCADE**. Pas d'index sur `address` seul.

#### A.12 `mailpit_list_subscribers`
PK `(list_id, user_id)` ; `created_at` ; index `idx_user` ; FK lists **CASCADE**, users **CASCADE**.

#### A.13 `mailpit_login_attempts`
`id` BIGINT UNSIGNED PK AI ; `username` VARCHAR(255) NN (minuscules, même inexistant) ; `ip` VARCHAR(45) ; `ip_key` VARCHAR(45) NN ; `attempted_at` DATETIME(6) D now ; `cleared` TINYINT(1) D 0 ; index `idx_ip_key_date (ip_key, attempted_at)`, `idx_username_ip_key_date (username, ip_key, attempted_at)`, `idx_attempted_at`.

#### A.14 `mailpit_login_blocks`
`id` BIGINT UNSIGNED PK AI ; `ip_key` VARCHAR(45) NN ; `username` VARCHAR(255) NN D `''` (vide = bannissement) ; `blocked_at` D now ; `blocked_until` DATETIME(6) NULL (NULL = permanent) ; **UNIQUE `uniq_ip_key_username (ip_key, username)`** ; index `idx_blocked_until`.

#### A.15 `mailpit_tokens`
`id` INT UNSIGNED PK AI (exposé dans l'URL de suppression du Dashboard) ; `name` VARCHAR(255) NN ; `token_hash` CHAR(64) NN **UNIQUE `uq_token_hash`** ; `token_hint` VARCHAR(16) NN ; `created_at` D now ; `last_used_at` NULL ; `rate_remaining` INT UNSIGNED NULL (NULL = seau plein) ; `list_id` INT UNSIGNED **NN** index `idx_list` **FK `fk_tokens_list` → lists CASCADE** ; `created_by` INT UNSIGNED **NN** index `idx_created_by` **FK `fk_tokens_created_by` → users CASCADE** (testé via `information_schema`).

#### A.16 `mailpit_token_refill`
`id` TINYINT UNSIGNED PK (toujours 1) ; `refilled_at` DATETIME(6) NN (heure MySQL).

#### A.17 `mailpit_health_pings`
`id` BIGINT UNSIGNED PK AI ; `received_at` DATETIME(6) NN D now (mais toujours fourni par PHP), index `idx_received_at` ; `latency_ms`, `pending`, `failed` INT UNSIGNED NULL ; `source_ip` VARCHAR(45) NN ; `label` VARCHAR(255) NULL.

#### A.18 Tables disparues (ne doivent plus exister)
`mailpit_admins` (→ `mailpit_users`), `mailpit_user_addresses` (supprimée par `2026-12-organizations.sql`), `mailpit_token_addresses` (supprimée par `2026-12-list-tokens.sql` ; un test vérifie son absence).

#### A.19 Graphe des cascades
```
users ──┬─< organization_members >── organizations ──┬─< organization_domains
        ├─< team_members >────── teams ──────────────┘ (teams.organization_id)
        ├─< list_subscribers >── lists ── (lists.team_id → teams)
        └─< tokens (created_by) ── tokens.list_id → lists
lists ──< list_addresses
messages ──< parts ; messages ──< message_recipients
```
Toutes les FK sont `ON DELETE CASCADE`. Aucune FK entre les mails et les comptes : supprimer un compte, une organisation, une équipe ou une liste **ne supprime jamais de mail**.

### B. Migrations V1 (ordre imposé, toutes rejouables)

1. `2026-11-dashboard-tokens.sql` — crée recipients, `mailpit_admins`, login_attempts (v1), tokens (v1), `mailpit_token_addresses` ; **remplit** les destinataires via `JSON_TABLE(JSON_MERGE_PRESERVE(to,cc,bcc))`.
2. `2026-11-login-throttle-ip.sql` — `ip_key` (reprise de `ip`), nouveaux index, suppression de `idx_username_date`.
3. `2026-11-health-pings.sql` — `mailpit_health_pings`.
4. `2026-11-message-truncated.sql` — colonne `truncated`.
5. `2026-12-members.sql` — `mailpit_admins` → `mailpit_users` + colonnes (comptes existants `admin/active`), défauts basculés à `member/pending`, `mailpit_user_addresses`.
6. `2026-12-organizations.sql` — 8 tables organisation/équipe/liste, `tokens.list_id`/`created_by` (NULL, `ON DELETE SET NULL`), `login_attempts.cleared`, `mailpit_login_blocks`, **suppression** de `mailpit_user_addresses`.
7. `2026-12-list-tokens.sql` — suppression des jetons d'instance, des jetons orphelins ou dont le créateur ne voit plus l'équipe, de `mailpit_token_addresses` ; `list_id`/`created_by` NOT NULL ; FK créateur → CASCADE ; force `STRICT_TRANS_TABLES` pour la session (phpMyAdmin) ; reprise après import interrompu.
8. `2026-12-token-rate-limit.sql` — `rate_remaining`, `mailpit_token_refill`.

Technique commune : `SET @sql = (SELECT IF(… information_schema …, 'ALTER …', 'DO 0')); PREPARE; EXECUTE` (MySQL n'a pas `ADD COLUMN IF NOT EXISTS`). Conséquence : sur une base migrée, l'**ordre physique des colonnes** diffère de `schema.sql` (`list_id`, `rate_remaining` placés `AFTER last_used_at`, `truncated` après `completed_at`) — sans effet sur le code (colonnes nommées) mais à savoir pour tout export positionnel (CSV, `SELECT *`).

### C. Fichiers sur disque (`webhook.storage_dir`, défaut `api/var/messages`)

| Chemin | Rôle | Règles |
|---|---|---|
| `<storage>/<mailpit_id>/part-<PartID>` | Contenu d'une pièce | Nom validé (`^[A-Za-z0-9_-]{1,64}$` / `^part-[0-9]{1,4}(\.[0-9]{1,4}){0,9}$`) ; le nom d'origine n'est qu'en base ; dossiers 0700. |
| `<storage>/.upload-<16 hex>` | Envoi en cours | Supprimé si dépassement / erreur ; périmé après 1 h. |
| `<storage>/.maintenance` | Date Unix du dernier nettoyage + verrou `flock` | 0 = « refaire dès la prochaine requête ». |
| `api/var/.htaccess` | `Require all denied` | Le dossier n'est jamais servi par le web. |
| `.gitkeep`, `.htaccess`, autres noms | — | Jamais touchés par le nettoyage. |

### D. Formes JSON produites par la couche données (exposées par l'API / le SDK)

Résumé (`list`) :
```json
{"id":"<mailpit_id>","message_id":"…","from":{"name":"…","address":"…"}|null,
 "to":[{"name":"…","address":"…"}],"cc":[],"bcc":[],"reply_to":[],
 "subject":"…","snippet":"…","return_path":"…","tags":["…"],"size":1234,"attachments":0,
 "username":null,"label":null,"date":"2026-11-08T20:15:01.000Z"|null,
 "created_at":"2026-11-08T21:15:03.000Z","received_at":"…Z","complete":true,"truncated":false,
 "parts":[{"part_id":"2","kind":"attachment","file_name":"…","content_type":"…","content_id":"…","size":123,"status":"pending|stored|too_large"}]}
```
Mail complet (`find`) : + `"text"`, `"html"` (null possibles), `"headers"` (objet ; `{}` si inconnus) ; + `"storage_path"` par pièce **pour le Dashboard seulement**.

Enregistrement : `{"status":"created|updated|duplicate","complete":bool,"missing":["2","1.3"],"too_large":["4"]}` (+ `"id"` ajouté par l'action). Pièce : `{"status":"stored|already-stored","id","part",…}`.

### E. Formats d'identifiants et de clés

| Donnée | Format | Où |
|---|---|---|
| ID de mail public | `^[A-Za-z0-9_-]{1,64}$` (Mailpit : ~22 caractères base62) | `Message::ID_PATTERN`, routes Dashboard `{id:[A-Za-z0-9_-]+}` |
| PartID | `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` | `Part::ID_PATTERN` |
| Jeton développeur | `mpt_` + 48 hex ; refus si > 128 caractères | `TokenRepository` |
| Empreinte jeton | SHA-256 hex minuscule du jeton complet | `token_hash` |
| Indice jeton | 12 premiers caractères | `token_hint` |
| Haché mot de passe | bcrypt `$2y$12$…` (60 caractères) ; tests : `$2y$04$` | `PasswordPolicy::hash` |
| `ip_key` | IPv4 exacte ou `xxxx:xxxx:xxxx:xxxx::/64` | `LoginThrottle::ipKey` |
| Préfixe d'équipe | `^[a-z0-9][a-z0-9._+-]*$`, ≤ 32, pas de `..`, `*` final retiré | `Prefix::parse` |
| Domaine | labels `[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?`, ≥ 2 labels, ≤ 253 | `Domain::parse` |
| Adresse | `mb_strtolower(trim())`, ≤ 320 octets, `FILTER_VALIDATE_EMAIL` + `FILTER_FLAG_EMAIL_UNICODE` | `Address::parse` |
| Motif | adresse avec **un** `*` avant le dernier `@`, `**` fusionné | `AddressPattern::parse` |

### F. Requêtes d'exploitation documentées (README « Requêtes utiles », « Dépannage »)

À reformuler pour la V2 (et le SGBD choisi) : derniers mails ; mails d'une adresse (jointure recipients) ;
pièces d'un mail avec `storage_path` ; mails incomplets (`completed_at IS NULL`) ; valeur d'un en-tête
(`headers->>'$."X-Mailer"[0]'`, syntaxe MySQL) ; comptes en attente ; blocages ; **débannir**
(`DELETE FROM mailpit_login_blocks WHERE ip_key = '…'`) ; **débloquer un identifiant**
(`… WHERE username = '…'`) ; organisations/domaines/équipes (`CONCAT(prefix,'*@',domain)`) ; listes,
adresses, abonnés. Supprimer un mail à la main = supprimer sa ligne (fichiers repris par le nettoyage
après 1 h).

### G. Scripts CLI

- `php bin/create-admin.php` → affiche une requête SQL MySQL (voir DAT-USR-08), code 1 si saisie invalide.
- `php bin/cleanup.php` → résumé sur 5 lignes alignées (`Mails de plus de 7 jours supprimés : N`,
  `Mails au-delà des 4096 plus récents : N` ou `désactivé (… = 0)`, fichiers temporaires, dossiers,
  fichiers), code 1 si erreurs.

### H. Variables d'environnement (tests)

`TEST_DB_HOST` (127.0.0.1), `TEST_DB_PORT` (3306), `TEST_DB_NAME` (`mailpit_test`, **doit contenir
« test »**), `TEST_DB_USER` (`mailpit`), `TEST_DB_PASSWORD` (`mailpit`). La configuration de
production est un fichier PHP (`config.php`), pas des variables d'environnement.

---

## Configuration et valeurs par défaut

### Clés de `config.php` touchant les données

| Clé | Défaut | Validation | Effet |
|---|---|---|---|
| `db.host`, `db.name`, `db.user` | — (obligatoires) | chaîne non vide | DSN. |
| `db.port` | 3306 | cast int | |
| `db.password` | `''` | cast string | |
| `webhook.max_body_size` | 8 Mio (8 388 608) | entier ≥ 1 | 413 + `max_body_size` → version tronquée du relais ; corps limités en base à 16 Mio de toute façon. |
| `webhook.max_attachment_size` | 8 Mio | entier ≥ 1 | Seuil `too_large` à l'annonce et limite d'upload. |
| `webhook.max_messages` | **4096** | entier ≥ 0 (0 = sans limite) | `prune` à chaque mail créé + au nettoyage. |
| `webhook.max_age_days` | **7** | entier 0..36500 (0 = jamais) | Rétention sur `created_at`. |
| `webhook.storage_dir` | `api/var/messages` | `rtrim('/')` | Dossier des pièces + `.maintenance`. |
| `tokens.rate_limit` | **120** | entier ≥ 0 (0 = sans limite) | Taille du seau par jeton et par période de 120 s. |
| `log_file`, `log_max_size` | `var/log/api.log`, 10 Mio (min 1 Mio, 0 = jamais) | | Log des erreurs de purge/maintenance. |

Pièges documentés : un ancien `config.php` copié de l'exemple garde `max_messages = 1000`,
`max_body_size = 16 Mo`, `max_attachment_size = 5 Mo` ; l'absence de `max_age_days` active la
suppression à 7 jours **dès la mise à jour**.

### Constantes codées en dur

| Constante | Valeur | Source |
|---|---|---|
| Intervalle de nettoyage | 15 min (900 s) | `Maintenance::INTERVAL` |
| Âge d'un orphelin | 1 h (3600 s) | `Maintenance::ORPHAN_AGE` |
| Taille de paquet (âge, nombre) | 200 mails | `Maintenance` / `prune` / `deleteReceivedBefore` |
| Paquets max par nettoyage auto | 5 (1000 mails) | `Maintenance::$maxBatches` |
| Paquets lors d'un mail créé | 1 (200) | `CreateMessageAction::prune` |
| Lots `IN (…)` | 500 | `storedPaths`, `deleteByRecipients` |
| Bloc de copie d'upload | 1 Mio | `FileStore::CHUNK` |
| Droits des dossiers | 0700 | `FileStore::ensureDir` |
| Pièces max par mail | 1000 | `Message::MAX_PARTS` |
| Profondeur JSON | 32 | `CreateMessageAction` |
| Corps max en base | 16 777 215 octets | `MessageRepository::cutBytes` |
| Recharge des seaux | 120 s | `TokenRepository::REFILL_PERIOD` |
| `last_used_at` | ≤ 1 écriture / min | `authenticate` |
| Longueur max d'un jeton présenté | 128 | `authenticate` |
| Pings conservés | 48 h | `HealthRepository::RETENTION` |
| Échecs de connexion | 5 / paire, 30 / adresse, fenêtre 24 h, blocage 72 h, bannissement permanent | `LoginThrottle` |
| Inscriptions | 5 / h / adresse ; 100 en attente max ; identifiant `^[a-z0-9][a-z0-9._@-]{2,63}$` | `SignUpController` |
| Mot de passe | 12 caractères min, 72 octets max | `PasswordPolicy` |
| Domaines / organisation | 20 | `OrganizationRepository::MAX_DOMAINS` |
| Noms d'organisation / équipe / liste | 100 caractères | `NAME_MAX_LENGTH`, schéma |
| Adresses / liste | 255 | `TeamRepository::MAX_LIST_ADDRESSES` |
| Préfixe | 32 caractères | `Prefix::MAX_LENGTH` |
| Pagination Dashboard / suppression groupée | 50 / 500 | `MessagesController` |
| API liste | 5 par défaut, 25 max ; `wait` 1..60 s | `ListMessagesAction` |

---

## Tests existants

Infrastructure (à reproduire) : `TestDatabase` **supprime toutes les tables** au premier besoin puis
charge `schema.sql` (découpé sur les `;` de fin de ligne), **vide toutes les tables** (`TRUNCATE`, FK
désactivées, AUTO_INCREMENT remis à 1) avant chaque test, refuse une base dont le nom ne contient pas
« test », marque les tests « skipped » si MySQL est injoignable — la CI (`mysql:8.4`, PHP 8.5) les
fait échouer avec `--fail-on-skipped`. `DatabaseTestCase::createListToken()` fabrique organisation
« Test » (`test.fr`), équipe « Développeurs » (`dev-`), compte `developpeur` et un jeton de liste ;
`payload()` produit un mail type relais. Les tests s'appuient sur des **ID auto-incrément commençant
à 1**, des dates injectées (`take($at)`, `record($date)`), des `touch()` de fichiers et des
modifications SQL directes (`UPDATE … NOW(6) - INTERVAL …`, `ALTER TABLE … DROP FOREIGN KEY`).

### `MessageRepositoryTest` (29 tests) — cœur de la non-régression « mails »
- création sans pièce : statut, colonnes, `created_at` à la µs, destinataires normalisés (`Alice@Test.fr ` → `alice@test.fr`) ;
- doublon exact → `duplicate`, aucune ligne en plus ;
- résumé puis complet → `updated` ; résumé après complet → `duplicate`, rien d'effacé ;
- tronqué puis complet → remplacement intégral, drapeau à 0 ; tronqué deux fois → `duplicate` ;
- complet puis tronqué → `duplicate`, corps complet gardé ; résumé puis tronqué → `updated`, drapeau 1 ; tronqué puis résumé → drapeau gardé ;
- pièces `pending`/`too_large` (seuil `> max`), ordre de `missing`, `findPart` (inconnu → null) ;
- `markPartStored` → complétude progressive, taille réelle, `completion()` ;
- renvoi : pièce `stored` conservée avec sa taille réelle ; nouvelle pièce annoncée → incomplet ;
- `prune` (garde les plus récents par `id`, cascades, 0 = rien) et `prune` par paquets ;
- `markPartStored` après suppression du mail ou pièce inconnue → null ;
- `deleteReceivedBefore` : ordre `created_at` ≠ ordre d'arrivée, fuseaux, borne exclusive, paquets ;
- `storedPaths` (inconnu : pas d'entrée ; sans fichier : liste vide) ;
- `list` : tri `created_at` DESC, résumés sans corps, filtre adresse, pagination, `oldestFirst`, format ISO `.000Z`, pas de `storage_path` ; `[]` → vide ;
- `since` à la milliseconde (`…122999Z` vrai, `…123Z` faux, autre fuseau), `completeOnly`, `exists` ;
- `exists` voit les écritures d'une **autre connexion** ;
- `recipients`, `countByAddress` (0 pour les absentes) ;
- `delete` avec périmètre (hors périmètre, `[]`, inconnu) ; `deleteByAddress` ;
- motifs : comptage unique, mélange adresses+motifs, `addresses=null` ignore les motifs, domaine exact (`test.fr.evil.com` exclu), `find`/`delete` par motif ;
- `within` croisé avec le périmètre (super admin, équipe, liste, filtre) ;
- **motifs exacts** : `_`, `%`, `!` littéraux, `ö` ≠ `o` ;
- `countByPattern`, `countByAddressAndPattern` (tri) ; `deleteByPattern` (chaque mail une fois) ;
- `find` avec `storage_path`, corps et en-têtes ; `find` avec périmètre (Bcc compte, pas de `storage_path` côté API).

### `MaintenanceTest` (11 tests)
Âge (base + fichiers, dossier effacé) ; `max_age_days = 0` ; `max_messages` ; fichiers `.upload-*`
périmés seulement (et `.gitkeep`/`.htaccess` intouchés) ; orphelins (dossier fantôme, dossier vide,
dossier récent gardé, fichier non référencé ancien/récent, nom non conforme intouché) ; **casse**
(dossier `CONNU` = mail `connu`) ; `runIfDue` au plus toutes les 15 min, date future/illisible,
`run()` sans attente ; verrou pris par un autre → rien ; passage inachevé → repasse aussitôt ; `run()`
va au bout ; `runIfDue` ne lève jamais (base injoignable, `.maintenance` qui est un dossier) ; texte
exact du résumé.

### `TokenRepositoryTest` (21 tests)
Format/haché/indice ; authentification (suffixe, sans préfixe, > 128) ; `last_used_at` ≤ 1/min ;
`find`/`forList` (ordre, nom coupé à 255 `é`, créateur) ; périmètre = liste à l'instant T ; `delete` ;
**contraintes de schéma** (`list_id`/`created_by` NOT NULL, deux FK CASCADE, absence de
`mailpit_token_addresses`) ; « un jeton suit son créateur » (retrait d'équipe, d'organisation,
rétrogradation d'admin d'organisation et de super admin, compte supprimé, règle isolée) ; limite
120/2 min, recharge commune, pas de report, période relancée après une pause, horloge qui recule,
horloge MySQL par défaut, limite configurée et abaissée, 0 = illimité sans écriture, jeton inconnu.

### `UserRepositoryTest` (9 tests)
Inscription `pending`, unicité **insensible à la casse** (`ALICE`) ; validation seulement des
`pending` ; `hasAdmin` exige un admin actif ; `recentSignups` par adresse et fenêtre (IPv6 /64) ; ordre
de `all()` sans mot de passe + nombre d'organisations ; `changePassword` / `updatePassword` et
`must_change_password` ; suppression (appartenances retirées, organisation gardée) ; suppression des
jetons **même sans la FK** ; `setRole`.

### `OrganizationRepositoryTest` (8 tests)
Création + premier domaine, nom pris quelle que soit la casse, domaine pris, domaine parent libre ;
plusieurs domaines, `mine`/`taken`, retrait, domaine libéré ; limite de 20 ; retrait d'un domaine vide
les adresses des listes ; membres et rôles (ordre, doublon, `setRole`) ; retrait d'un membre (équipes,
abonnements, autre organisation intacte) ; suppression d'organisation (7 tables vidées, compte gardé,
domaine libéré) ; suppression d'un compte (appartenances, liste gardée).

### `TeamRepositoryTest` (10 tests)
Renommage (casse propre, nom d'une autre équipe quelle que soit la casse **et les accents**) ;
préfixes sans recouvrement (même préfixe, sous-préfixe, sur-préfixe, `qa.` vs `qa-`, autre
organisation) ; membres/rôles ; listes, adresses (`exists`), abonnés, nombres, `subscribed` ; limite de
255 ; retrait d'un membre → désabonnements ; jetons d'une liste voient la liste ; suppression d'équipe
(listes, abonnés, jetons, préfixe libéré) ; équipes de la barre latérale ; abonnements d'un compte.

### `ScopeResolverTest` (7 tests)
Super admin = tout ; compte sans rien (ni même membre d'équipe non abonné) = rien ; admin
d'organisation = `*@` de chaque domaine (pas ceux d'une organisation où il est simple membre) ;
manager = préfixe sur chaque domaine ; membre = listes abonnées ; adresse ajoutée à la liste = visible
aussitôt ; abonnement orphelin (plus membre de l'équipe) ignoré ; rôles cumulés.

### `LoginThrottleTest` (17 tests)
Connexion ; `pending` avec bon mot de passe ; aucun admin ; 5 échecs → 72 h ; autre adresse non
bloquée ; 30 échecs → bannissement ; bannissement prioritaire ; succès sans remise à zéro de
l'adresse ; IPv6 par /64 ; remise à zéro de la seule paire ; blocage au-delà de la fenêtre puis levé ;
échecs > 24 h ignorés ; purge ; identifiant inconnu bloqué aussi ; raison d'échec seulement dans le log
(texte exact) ; **haché obsolète mis à niveau** (coût 4 → défaut).

### `HealthRepositoryTest` (3 tests)
Enregistrement en UTC avec µs, lecture `since` inclusive ; `lastBefore` et purge ; label coupé à 255.

### Tests HTTP et unitaires liés aux données
`Http/RelayRoutesTest` (flux complet d'upload, empreinte fausse, conflits 409, pièce d'un mail
supprimé pendant l'envoi, rétention avec fichiers), `Http/MaintenanceRoutesTest` (nettoyage déclenché
seulement par les requêtes acceptées du relais, au plus toutes les 15 min, erreur sans impact,
`max_age_days = 0`), `Unit/Mailpit/*Test` (normalisation et validation des adresses, motifs, `toLike`,
préfixes, domaines, `Message`/`Part`).

### Non couvert (à ajouter en V2)
Concurrence réelle (deux uploads simultanés, suppression pendant `markPartStored`, deux créations
d'équipes aux préfixes qui se recouvrent, dépassement de 255 adresses en parallèle) ; insensibilité
aux **accents** des adresses exactes (`cafe` vs `café`) ; `deleteByRecipients` sur un gros volume ;
`recipients()` et regroupement ai_ci ; `removeDomain` avec motifs à plusieurs `@` ; migrations SQL
elles-mêmes (aucun test ne rejoue les 8 migrations sur une base ancienne).

---

## Impacts V2 (Postfix / Elixir / Phoenix)

### 1. Postfix à la place de Mailpit : ce qui change dans le modèle

| Donnée V1 | Origine V1 (Mailpit) | V2 (Postfix + relais Elixir) |
|---|---|---|
| `mailpit_id` | ID Mailpit | Nouvel ID généré (ULID/UUID base62, queue ID Postfix + suffixe…) — **garder** le format `^[A-Za-z0-9_-]{1,64}$` (URL, SDK, noms de dossiers) et l'unicité ; renommer la colonne (`public_id`) est possible, pas le champ JSON `id`. Ne pas entrer en collision avec les ID Mailpit importés. |
| `created_at` | `Created` Mailpit | Heure de réception par Postfix (arrivée en file / en-tête `Received`) : définir précisément, c'est la date de `since` et de la rétention. |
| `snippet` | Calculé par Mailpit (200 octets, puis `...`) | À calculer (algorithme à spécifier : espaces normalisés, texte ou HTML dépouillé). |
| `size`, `attachments` | Mailpit | Taille du message brut, nombre de pièces jointes (définition « attachment » vs « inline » à figer). |
| `tags` | Tags Mailpit | Plus de source : dériver de `X-Tags` ? Garder le champ (SDK) en `[]` ? |
| `smtp_username` | AUTH SMTP Mailpit | SASL Postfix ou NULL. |
| `mailpit_label` / `Mailpit-Label` | Label du relais | Renommer (« relay label ») mais garder `label` dans le JSON. |
| `bcc_addresses` | Calcul Mailpit (à vérifier : destinataires d'enveloppe absents de To/Cc) | **Destinataires d'enveloppe (RCPT TO)** disponibles directement : c'est la donnée la plus fiable pour la capture de tests ; à indexer dans `message_recipients`. |
| PartID (`2`, `1.3`) | Numérotation MIME de Mailpit | À reproduire par le parseur MIME Elixir (le format est aussi le nom de fichier) ou nouveau format validé. |
| `payload` | JSON Mailpit | Métadonnées d'enveloppe (IP client, HELO, MAIL FROM, RCPT TO, queue ID) ou suppression. |
| `pending` / `failed` (santé) | Compteurs Mailpit | File Postfix (`mailq`/`postqueue -j`) et spool/échecs du relais Elixir. |
| Résumé seul (corps NULL) | Ancien webhook direct Mailpit | **O** — mais les règles d'upsert doivent rester correctes pour les lignes importées. |
| Mail tronqué | Relais PHP face au 413 | Si le relais Elixir parle encore HTTP à l'API : garder la règle ; s'il écrit directement en base (même application), la troncature ne sert plus qu'à la limite de colonne. |
| `.maintenance` + `flock` | Hébergement sans cron | **O** — planificateur Elixir. |

### 2. Ecto : PostgreSQL ou MySQL (MyXQL) ?

**Rester sur MySQL 8.4 (MyXQL)** : schéma, collations, `ON DUPLICATE KEY UPDATE`, `INSERT IGNORE`,
`DELETE … JOIN`, `SUBSTRING_INDEX`, `TIMESTAMPDIFF` gardent leur sens ; reprise = même base (ou
dump/restore). Mais : Ecto ne génère pas la syntaxe `INSERT … AS new` (requête brute nécessaire) ;
pas de `RETURNING` ; `references()` des migrations Ecto crée des clés **signées** par défaut alors que
les PK V1 sont `UNSIGNED` (erreur d'incompatibilité de FK si on adopte le schéma existant sans
préciser `type:`) ; le nombre de lignes affectées par un upsert (1/2/0) dépend du drapeau
`CLIENT_FOUND_ROWS` de la connexion (à vérifier avec MyXQL) ; `VALUES()` (utilisé par `block()`) est
déprécié en 8.x.

**Passer à PostgreSQL (Postgrex)** — recommandé si l'API quitte OVH Perso pour le serveur Debian 13 :
types plus stricts, `RETURNING`, `ON CONFLICT`, `FOR UPDATE SKIP LOCKED`, `LISTEN/NOTIFY` (attente
`wait`), advisory locks (nettoyage), `jsonb`. Coûts : réécrire toutes les requêtes spécifiques (table
ci-dessous) et **reprendre les sémantiques de collation** ; refuser les octets NUL (voir Risques).

Correspondance des types : BIGINT/INT UNSIGNED → `bigint`/`integer` (aucun débordement réaliste) ;
DATETIME(6) UTC → `timestamptz` ou `timestamp` + discipline UTC (`:utc_datetime_usec`) ;
ENUM → `Ecto.Enum` sur `text` + `CHECK` (ou type enum PG) ; TINYINT(1) → `boolean` ; JSON → `jsonb`
(attention : dans une migration Ecto PG, `{:array, :map}` crée `jsonb[]`, pas un tableau JSON) ;
MEDIUMTEXT/TEXT/VARCHAR(998) → `text` ; CHAR(64) → `text` + `CHECK` ou `char(64)`. Les tables n'ont
pas d'`updated_at` : `timestamps(inserted_at: :created_at, updated_at: false, type: :utc_datetime_usec)`.

### 3. Requêtes MySQL-spécifiques à traduire

| V1 (MySQL) | Où | Équivalent / piège |
|---|---|---|
| `INSERT … AS new ON DUPLICATE KEY UPDATE` avec affectations **évaluées dans l'ordre** (`truncated` puis corps) | UPSERT_MESSAGE | PG `ON CONFLICT (mailpit_id) DO UPDATE SET` : **toutes** les expressions voient l'ancienne ligne → recalculer la nouvelle valeur de `truncated` dans chaque `CASE` (ou faire `SELECT … FOR UPDATE` puis décider en Elixir). Statut created/updated/duplicate : `RETURNING (xmax = 0)` + clause `WHERE` « quelque chose change » sur le `DO UPDATE`, ou logique applicative. |
| `rowCount()` = lignes **modifiées** (0 si inchangée) | `save`, `markPartStored`, `take`, `refillIfDue`, `setRole`, `approve`… | PG compte les lignes **trouvées** : `setRole` « déjà ce rôle » doit ajouter `AND role <> ?` ; `markPartStored` devient plus simple. |
| UPSERT_PART (`size` lu avant `status`) | `save` | Transposable (les deux lisent l'ancienne ligne). |
| `INSERT IGNORE` | recipients, `ban`, `subscribe` | `ON CONFLICT DO NOTHING` (MySQL ignore aussi d'autres erreurs : plus strict en PG). |
| `DELETE t FROM … JOIN …` | jetons, adresses de liste, abonnés, membres | `DELETE … USING` / sous-requête ; `Repo.delete_all` avec `join`. |
| `SUBSTRING_INDEX(address,'@',-1)` | `removeDomain` | `split_part(address,'@',-1)` (PG ≥ 14) ou `substring(address from '[^@]*$')`. |
| `CONCAT('*@', domain)` | `ScopeResolver` | `'*@' || domain`. |
| `address COLLATE utf8mb4_bin LIKE ? ESCAPE '!'` | motifs | PG `LIKE … ESCAPE '!'` sur collation déterministe (ou `COLLATE "C"`). LIKE sur collation ICU non déterministe : non supporté avant PG 18. |
| `TIMESTAMPDIFF(MICROSECOND, a, b)`, `NOW(6) - INTERVAL ? SECOND`, `INTERVAL 1 MINUTE` | jetons, connexions, inscriptions | `extract(epoch from b - a) * 1e6`, `now() - make_interval(secs => ?)`. **`now()` PG = début de transaction** (MySQL : début d'instruction) — `clock_timestamp()` si besoin. |
| `IF(c, a, b)`, `LEAST`, `COALESCE` | partout | `CASE`, `LEAST`, `COALESCE`. |
| `ORDER BY status = 'pending' DESC, IF(…)` | `UserRepository::all` | booléens triables en PG ; `NULLS FIRST/LAST` diffèrent (sans effet ici). |
| `SELECT … FOR UPDATE` (verrous de ligne, *next-key locks* InnoDB sur `created_at`) | mails | `lock: "FOR UPDATE"` ; pas de verrous de plage en PG (comportement plus permissif, sans conséquence identifiée). |
| `lastInsertId()` | créations | `RETURNING id`. |
| `information_schema` + `PREPARE` | migrations | Migrations Ecto natives. |
| `JSON_TABLE`, `->>'$."X"[0]'` | migration 1, README | `jsonb_array_elements`, `headers->'X-Mailer'->>0`. |

### 4. Collations : décision à prendre explicitement

| Comparaison V1 (ai_ci) | Voulue ? | Proposition V2 |
|---|---|---|
| `username` unique et recherche sans casse | Oui (testé, `ALICE`) | Normaliser en minuscules à l'écriture (déjà fait) + unicité exacte ; ou `citext`. L'insensibilité aux **accents** ne concerne que les identifiants créés par `create-admin` (l'inscription impose `[a-z0-9._@-]`). |
| Noms d'organisation / équipe / liste uniques sans casse **ni accents** | Oui pour les équipes (testé : `dev` vs `Dév`) ; implicite pour organisations et listes | Colonne de clé normalisée (`lower(unaccent(name))` via fonction IMMUTABLE) avec index unique, ou collation ICU non déterministe `und-u-ks-level1` (unicité OK, LIKE non). |
| `mailpit_id` unique sans casse | Non voulu (effet de bord ; le nettoyage l'imite) | Comparaison exacte en V2 ; adapter `testKnownMessageMatchesWhateverTheCase`. |
| Destinataires : `address IN (…)` sans casse ni **accents**, `GROUP BY` regroupant `café`/`cafe` | Probablement **non voulu** (les motifs sont volontairement binaires ; un jeton dont la liste contient `cafe@x` voit les mails de `café@x`) | Comparaison exacte sur adresses normalisées (minuscules) ; documenter le changement. |
| Domaines, préfixes, `token_hash`, `ip_key` | ASCII : neutre | Comparaison exacte. |
| Tri alphabétique (`ORDER BY name/username/address/domain`) | Ordre « naturel » ai_ci affiché dans le Dashboard | En PG, la collation de la base (ex. `fr-FR-x-icu`) ou `COLLATE` explicite ; les tests qui vérifient des ordres (`Acme`, `Globex`, `QA point`…) le révéleront. |

### 5. Horloges

V1 mélange : **MySQL** (`received_at`, `completed_at`, `stored_at`, `last_used_at`, recharge des
seaux, tentatives/blocages, `created_at`/`approved_at` des comptes et des appartenances, inscriptions
récentes) et **PHP** (pings de santé, seuil de rétention par âge, `since`, dates de mails venant du
payload, `.maintenance`, mtime des fichiers). En V2, avec l'application et la base sur la même
machine ou non, choisir une règle unique (recommandé : horloge de l'application en UTC, `DateTime`
passé en paramètre, comme `take($at)` le fait déjà pour les tests) et garder la tolérance aux horloges
qui reculent (recharge « dans le futur » ≥ 120 s, `.maintenance` dans le futur).

### 6. Transactions et verrous à conserver

| Opération | Garantie V1 | Forme Elixir |
|---|---|---|
| `save` | upsert + verrou de la ligne + destinataires + pièces + complétude, atomique | `Repo.transaction` / `Ecto.Multi`, `lock: "FOR UPDATE"`. |
| `markPartStored` | verrou de la ligne du mail ; une suppression concurrente attend et efface ensuite le fichier | idem. |
| `delete`, `deleteByRecipients`, `prune`, `deleteReceivedBefore` | sélection `FOR UPDATE` puis `DELETE` ; paquets | idem ; pour la rétention, `FOR UPDATE SKIP LOCKED` possible en PG. |
| `refillIfDue` | « revérifié sous verrou », une seule recharge par période | `INSERT … ON CONFLICT DO UPDATE … WHERE dû RETURNING` en PG. |
| `take` | une seule instruction atomique | idem (ou ETS + `:ets.update_counter` si nœud unique). |
| Retraits de droits + jetons | même transaction | `Ecto.Multi`. |
| Nettoyage | `flock` non bloquant + intervalle | Job unique (Oban `unique`, advisory lock `pg_try_advisory_lock` / MySQL `GET_LOCK`). |
| Créations sans verrou (préfixe d'équipe, 20 domaines, 255 adresses) | aucune | Inchangé ou verrou sur la ligne parente (`SELECT … FOR UPDATE` sur l'organisation/la liste) pour fermer les courses. |

### 7. Stockage des pièces

Le schéma `<storage>/<id>/part-<PartID>` + écriture atomique + nettoyage des orphelins est
transposable tel quel (Elixir `File`, `:crypto`). Questions V2 : volume persistant si l'API tourne en
conteneur (Podman), sauvegarde, et éventuellement stockage en base (`bytea`) ou objet (S3/MinIO) pour
supprimer les orphelins disque. Ne jamais placer ce dossier sous `priv/static` (Plug.Static).

### 8. Reprise des données V1

**Pré-requis** : vérifier que la base V1 a toutes les migrations (`truncated`, `rate_remaining`,
`cleared`, `ip_key`, tables `mailpit_users`, `mailpit_login_blocks`, `mailpit_token_refill`,
`mailpit_health_pings` ; absence de `mailpit_admins`, `mailpit_user_addresses`,
`mailpit_token_addresses` ; `tokens.list_id`/`created_by` NOT NULL ; `fk_tokens_created_by` en
CASCADE).

**Volumétrie attendue** (instance de test) :
- `mailpit_messages` ≤ 4096 lignes (si `max_messages` n'est pas à 0), 7 jours ; corps jusqu'à 8 Mio
  chacun en théorie (pire cas ≈ 32 Gio de corps, réaliste : quelques dizaines à centaines de Mio) ;
- `mailpit_message_recipients` ≈ 1–3 lignes par mail ; `mailpit_parts` 0–quelques lignes par mail
  (1000 max) ; fichiers ≤ 8 Mio chacun (`var/messages/` = « toutes les pièces des 7 derniers jours ») ;
- comptes, organisations, équipes, listes, jetons : dizaines à centaines de lignes ;
- `mailpit_login_attempts` : 24 h d'échecs ; `mailpit_login_blocks` : quelques lignes, dont des
  **bannissements permanents** ; `mailpit_health_pings` ≈ 5 760 lignes (48 h × 2/min par relais) ;
  `mailpit_token_refill` : 1 ligne.

**Quoi reprendre** :
| Données | Reprise | Pourquoi |
|---|---|---|
| Comptes, organisations, domaines, membres, équipes, listes, adresses, abonnés | **Obligatoire** | Configuration humaine non reconstituable. |
| Jetons | **Obligatoire** | Scripts CI et SDK des développeurs ; `token_hash` portable tel quel. `rate_remaining` peut être remis à NULL. |
| Bannissements (`blocked_until IS NULL`) | Recommandée | Permanents. Blocages temporaires : optionnel. Tentatives : non. |
| Mails + destinataires + pièces + fichiers | Optionnelle | 7 jours de rétention : bascule à blanc acceptable, ou double run de 7 jours, ou import (copier aussi `var/messages/` en gardant `storage_path` relatif). |
| Pings de santé, recharge des seaux | Non | Données de 48 h / état technique. |

**Ordre d'import** (FK) : users → organizations → organization_domains → organization_members →
teams → team_members → lists → list_addresses → list_subscribers → tokens → login_blocks →
(messages → message_recipients → parts + fichiers). Désactiver/différer les contraintes ou suivre
l'ordre ; outils : `pgloader` (MySQL → PG, attention aux collations perdues) ou tâche `mix` lisant
via MyXQL et écrivant via Postgrex (contrôle fin des types, NUL, JSON).

**Identifiants** : **conserver les clés primaires** (les ID d'organisation, d'équipe, de liste, de
compte et de jeton apparaissent dans les URL du Dashboard ; `mailpit_messages.id` porte l'ordre
d'arrivée utilisé par `prune`) puis **recaler les séquences** (`setval(…, max(id))`). Les ID de mails
publics (`mailpit_id`) restent ceux de Mailpit pour les mails importés.

**Mots de passe** : hachés `$2y$` (bcrypt, coût 12 ; éventuellement 10 pour des hachés créés avant
PHP 8.4, ou 4 en test), 60 caractères. En Elixir, `bcrypt_elixir` (`Bcrypt.verify_pass/2`) : le
support du préfixe `$2y$` est **à vérifier par un test avec un haché réel** ; à défaut, réécrire
`$2y$` en `$2b$` avant vérification — équivalent pour tout mot de passe ≤ 72 octets sans octet nul,
ce que `PasswordPolicy` et `create-admin` garantissent. Pour passer à **Argon2id** (`argon2_elixir`) :
garder le schéma « vérifier avec l'algorithme du haché, puis réécrire avec l'algorithme courant à la
connexion réussie » (équivalent de `password_needs_rehash`), sans toucher `must_change_password` ; la
limite de 72 octets devient alors levable pour les nouveaux mots de passe. Garder un haché factice
(`Bcrypt.no_user_verify/0` ou `Argon2.no_user_verify/0`) pour l'identifiant inconnu. Prévoir que la
mise à niveau du haché invalide les autres sessions si l'empreinte du haché sert encore à cela.

**Jetons** : SHA-256 non salé du jeton complet (`:crypto.hash(:sha256, token) |> Base.encode16(case: :lower)`),
recherche par égalité sur l'index unique : aucune conversion. Génération V2 identique (`"mpt_" <>
Base.encode16(:crypto.strong_rand_bytes(24), case: :lower)`) pour garder `^mpt_[0-9a-f]{48}$` et
l'indice de 12 caractères.

**Contrôles avant import vers PostgreSQL** : octets NUL dans `text_body`/`html_body`/`snippet`/`subject`
(refusés par `text`) et `\u0000` dans les colonnes JSON (refusé par `jsonb`) ; JSON des colonnes NOT NULL
valide ; doublons qui apparaîtraient si l'on change la normalisation (ex. clé `lower(unaccent(name))`) ;
cohérence `storage_path` ↔ fichiers présents ; `completed_at` cohérent avec l'état des pièces.

### 9. Ce qui devient plus simple / plus difficile

**Plus simple** :
- nettoyage planifié (Oban cron, Quantum, `Process.send_after`) au lieu du déclenchement par le relais
  et du fichier `.maintenance` ; `bin/cleanup.php` et `create-admin` deviennent des commandes de
  release qui écrivent directement en base (fin du copier-coller phpMyAdmin) ;
- migrations Ecto versionnées (`schema_migrations`) au lieu des scripts idempotents à
  `information_schema` ;
- attente `wait` par notification (Phoenix.PubSub / `LISTEN/NOTIFY`) au lieu d'un `SELECT 1` par
  seconde et par client ;
- limite de requêtes en mémoire (ETS) si l'API tourne sur un seul nœud ;
- avec Postfix, les destinataires d'enveloppe sont connus sans heuristique ; si le relais Elixir et
  l'API partagent la base ou le même nœud BEAM, l'aller-retour HTTP (413/troncature, upload par pièce
  avec SHA-256) peut devenir un appel interne.

**Plus difficile** :
- reproduire **exactement** l'upsert tronqué/complet et le statut created/updated/duplicate hors
  MySQL ;
- reproduire (ou abandonner consciemment) les sémantiques ai_ci ;
- troncatures par points de code et tailles en octets (Elixir raisonne en graphèmes par défaut) ;
- `mb_strtolower`/`FILTER_VALIDATE_EMAIL` (avec `FILTER_FLAG_EMAIL_UNICODE`) n'ont pas d'équivalent
  direct : la normalisation des adresses doit rester **identique** sinon des destinataires importés
  ne correspondent plus aux adresses de liste ;
- les tests : le bac à sable Ecto (`Ecto.Adapters.SQL.Sandbox`, une transaction par test) ne convient
  pas aux tests qui exigent une **seconde connexion** (`exists` vu par une autre connexion), des
  verrous concurrents, ou du DDL (`ALTER TABLE … DROP FOREIGN KEY`) : prévoir des tests `async: false`
  en mode partagé ou un nettoyage par `TRUNCATE` comme en V1 ;
- hébergement : Phoenix ne tourne pas sur OVH Perso ; la base (MySQL mutualisée OVH, PostgreSQL local
  sur le serveur Debian 13, offre managée) et le stockage des pièces changent de place.

---

## Risques et questions ouvertes

### Risques

1. **Upsert dépendant de l'ordre d'évaluation MySQL** (DAT-MSG-04) : une traduction naïve en
   `ON CONFLICT DO UPDATE` laisse une version tronquée écraser un corps complet, ou l'inverse. Écrire
   la table de décision en tests de non-régression **avant** de porter (les 6 tests `testSummary*` /
   `testTruncated*` la couvrent).
2. **Accent-insensibilité des adresses exactes** (DAT-VIS-04) : en V1 un jeton/une liste contenant
   `cafe@x` voit `café@x` ; `countByAddress` affiche 0 pour la même adresse que `list` trouve. La V2
   doit choisir : corriger (exact) ou reproduire (incohérent). Changement visible à documenter.
3. **Collision de `mailpit_id` différents seulement par la casse** : traités comme le même mail en V1
   (upsert sur la mauvaise ligne). Probabilité faible avec Mailpit ; à éviter par construction en V2.
4. **NUL et UTF-8 en PostgreSQL** : un corps de mail contenant `\0` (MySQL l'accepte) fait échouer
   l'insertion `text`/`jsonb` → mail perdu ou relais en boucle. Nettoyer en entrée.
5. **Troncature par graphèmes** en Elixir (`String.slice`) : dépasse `varchar(n)` (compté en points de
   code) → erreur. Utiliser une coupe par points de code / octets.
6. **Ordre d'arrivée après import** : séquence non recalée → collisions de PK ou `prune` qui supprime
   les mauvais mails.
7. **Hachés `$2y$`** non reconnus par la bibliothèque bcrypt choisie → plus personne ne peut se
   connecter (y compris les super admins). Tester avec des hachés réels exportés de la V1 ; prévoir la
   commande de réinitialisation d'admin dès le jalon de bascule.
8. **Perte des bannissements permanents** si seules les tables « métier » sont migrées.
9. **Courses non verrouillées** (préfixes qui se recouvrent, 20 domaines, 255 adresses) : rares en V1
   (PHP séquentiel par requête sur mutualisé), plus probables avec un serveur BEAM concurrent.
10. **Transaction géante** de `deleteByAddress`/`deleteByPattern` (pas de limite de paquets, verrous
    sur tous les mails visés) : acceptable à 4096 mails, à surveiller si `max_messages = 0`.
11. **Deux horloges** : si la base et l'application divergent, la limite de requêtes (horloge base) et
    la page Statut (horloge application) se contredisent ; décider une source unique.
12. **Tri alphabétique** différent (collation) : régressions visibles dans le Dashboard et dans les
    tests qui comparent des ordres.
13. **Sessions** : la bascule déconnecte tout le monde (sessions PHP en fichiers) — acceptable, à
    annoncer.
14. **Fenêtre de bascule** : mails reçus par Postfix pendant la migration ; jetons créés/supprimés
    pendant l'export ; prévoir un gel du Dashboard et un ordre (export, import, bascule DNS/MX).

### Questions ouvertes

1. SGBD V2 : PostgreSQL (recommandé hors OVH Perso) ou MySQL 8.4 via MyXQL (moins de réécriture,
   collations conservées) ? Où sont hébergés l'API Phoenix, la base et `var/messages` ?
2. Garde-t-on le préfixe `mailpit_` et les noms de colonnes (`mailpit_id`, `mailpit_label`) ou les
   renomme-t-on (avec vues de compatibilité pendant la transition) ?
3. Quel format d'ID public pour les mails reçus par Postfix (doit respecter
   `^[A-Za-z0-9_-]{1,64}$`) ? Et quel format de PartID (le relais Elixir numérote-t-il les parties
   MIME comme Mailpit) ?
4. Reprend-on les mails V1 (7 jours) ou bascule-t-on à vide (double run de 7 jours) ?
5. Le relais Elixir reste-t-il un client HTTP de l'API (contrat d'ingestion, troncature 413, upload
   des pièces avec SHA-256) ou écrit-il directement en base / dans le même nœud ? Cela décide si
   `status`, `missing`, `too_large`, `payload` et la règle « tronqué » survivent.
6. Corrige-t-on l'insensibilité aux accents des adresses exactes et de `mailpit_id` ? Garde-t-on
   l'insensibilité aux accents des noms (organisations, équipes, listes) ?
7. Bcrypt conservé (compatibilité directe) ou Argon2id avec mise à niveau à la connexion ? Lève-t-on
   la limite de 72 octets ?
8. Limite de requêtes : en base (multi-nœud, sémantique V1 exacte) ou en mémoire (nœud unique) ?
9. Que deviennent `tags`, `snippet`, `size`, `attachments`, `smtp_username` sans Mailpit (calculés,
   vides, supprimés) — sachant que le SDK npm les expose ?
10. `pending`/`failed` de la page Statut : quelle source avec Postfix (file Postfix, spool du relais) ?
11. Stockage des pièces : disque (comme V1), base (`bytea`) ou objet ? Sauvegarde ?
12. Faut-il conserver `received_at` à l'horloge de la base, ou tout passer à l'horloge applicative ?
13. Bcc : la V1 dépend du calcul Mailpit (à vérifier) ; la V2 indexe-t-elle tous les destinataires
    d'enveloppe dans `message_recipients` (changement de visibilité possible pour les jetons) ?
