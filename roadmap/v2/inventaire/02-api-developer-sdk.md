# Inventaire V1 — API : routes développeurs, jetons de liste, et SDK Node.js `amnesic-mail-sdk`

> Document de travail pour la roadmap V2 (Postfix à la place de Mailpit, API et Dashboard en Elixir + Phoenix,
> relais en Elixir). Établi en lisant le code. Le dépôt n'a pas été modifié.
> Sources principales : `api/src/Action/Api/*`, `api/src/Middleware/ApiTokenMiddleware.php`,
> `api/src/Middleware/TokenAuthMiddleware.php`, `api/src/Auth/{ApiScope,MailScope,ScopeResolver}.php`,
> `api/src/Mailpit/{AddressPattern,Address,Message}.php`, `api/src/Http/{WaitClock,SystemWaitClock,Json,ErrorHandler}.php`,
> `api/src/Persistence/{TokenRepository,MessageRepository}.php`, `api/src/Kernel.php`, `api/sql/schema.sql`,
> `api/README.md`, les tests PHPUnit cités, puis tout `sdk/` (`README.md`, `package.json`, `src/*`, `tests/*`).

---

## Résumé

Les **routes développeurs** sont la seule interface programmatique publique de l'instance : 5 routes JSON sous `/v1`
(`GET /v1/messages`, `GET /v1/messages/{id}`, `DELETE /v1/messages/{id}`, `GET /v1/addresses`,
`DELETE /v1/addresses?address=…`), authentifiées par un **jeton de liste** `mpt_…` dans `Authorization: Bearer`,
utilisables depuis n'importe quelle IP, limitées à **120 requêtes par jeton entre deux recharges globales toutes les
2 minutes** (`429` + `Retry-After`). Un jeton voit les mails dont un destinataire (`To`, `Cc`, `Bcc`) est une adresse de sa
liste **ou correspond à un de ses motifs** (`monapp-*@domaine`, un seul joker, avant le `@`), la liste étant relue à chaque
appel. La liste des mails ne renvoie que des **résumés** (jamais le corps) ; le mail complet (texte, HTML, en-têtes) se lit
un par un. `GET /v1/messages` accepte un **long polling** (`wait` 1–60 s, une vérification légère par seconde) combiné à
`since` (strictement après, à la milliseconde), qui ne considère que les mails **complets** (toutes les pièces reçues).
Le **jeton du relais** est aussi accepté en lecture (`GET` seulement), depuis les IP autorisées, et voit tout.

Le **SDK Node.js** `amnesic-mail-sdk` (v0.1.0, **publié sur npm**, ESM, Node ≥ 22, zéro dépendance) consomme exactement
ces 5 routes : conversion snake_case → camelCase et dates → `Date`, hiérarchie d'erreurs par code HTTP, relances
(réseau, 408, 429, 500/502/503/504, `Retry-After` plafonné à 120 s), délai par requête (+ durée du `wait`), annulation,
`waitForMessage()` (enchaîne des `wait=60`, renvoie le **plus ancien** mail complet après `since`, filtre, polling
≥ 1 s), `checkpoint()`, `iterateMessages()`, et des extracteurs purs (`extractCode`, `extractLinks`). Comme le paquet est
publié, **le contrat JSON consommé par le SDK est figé** pour toute V2 qui veut rester compatible avec la 0.1.0 : noms de
champs, types, nullabilité, format des dates (`YYYY-MM-DDTHH:MM:SS.mmmZ`), sémantique de `total`/`count`/`page`,
`waited_ms`, codes 400/401/403/404/429, clés `error`/`message` des corps d'erreur.

Principaux points d'attention V2 : (1) plusieurs champs viennent **directement de Mailpit** (`id`, `message_id`,
`snippet`, `tags`, `size`, `attachments`, `username`, `label`, `created_at`, `return_path`) et devront être produits
autrement avec Postfix ; (2) beaucoup de validations reposent sur des primitives PHP difficiles à reproduire à
l'identique (`FILTER_VALIDATE_EMAIL`, regex ISO 8601 maison + `checkdate`, `ctype_digit`, `mb_strtolower`) ; (3) les
comportements par défaut de Phoenix/Plug diffèrent (barre oblique finale ignorée, pas de `405`, format d'erreur JSON,
délais d'inactivité de Cowboy/Bandit et du proxy inverse à 60 s face à `wait=60`) ; (4) la limite de requêtes est en
base MySQL (partagée entre processus PHP) avec une sémantique précise de recharge globale ; (5) les empreintes SHA-256 des
jetons doivent être migrées telles quelles pour ne pas casser les CI des utilisateurs ; (6) une particularité non
documentée : les **adresses exactes** sont comparées avec la collation MySQL `utf8mb4_0900_ai_ci` (insensible aux
accents), alors que les **motifs** le sont octet par octet.

---

## Fonctionnalités et comportements

Légende du verdict : **PRÉSERVER** (à garder tel quel, contrat public ou garantie de sécurité), **ADAPTER** (même intention,
réalisation à revoir en V2), **OBSOLÈTE** (n'a plus de raison d'être en V2, avec la raison).

### A. Authentification des routes développeurs

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| AUTH-01 | Le jeton n'est lu **que** dans l'en-tête `Authorization`, regex `/^Bearer\s+(\S+)\s*$/i` : schéma `Bearer` insensible à la casse, espaces multiples tolérés entre `Bearer` et le jeton, espaces finaux tolérés, jeton sans espace interne. `Basic …`, `Bearer ` vide, `Bearer abc def`, jeton sans `Bearer` → considéré absent. | `TokenAuthMiddleware::bearer()` (l. 173-188) | PRÉSERVER (contrat ; le SDK envoie `Bearer <jeton>`) |
| AUTH-02 | Repli sur `$_SERVER['HTTP_AUTHORIZATION']` puis `REDIRECT_HTTP_AUTHORIZATION` si l'en-tête n'arrive pas (Apache + PHP-FPM chez OVH ; le `.htaccess` recopie l'en-tête). L'en-tête réel est prioritaire. | `TokenAuthMiddleware::bearer()`, `api/public/.htaccess` | OBSOLÈTE (spécifique Apache/PHP-FPM ; Plug lit l'en-tête directement) |
| AUTH-03 | Un `?token=…` dans l'URL n'est **jamais** accepté sur les routes développeurs (→ `401` « jeton absent »). Contrairement aux routes du relais, `ApiTokenMiddleware` n'écrit **pas** d'avertissement spécifique « jeton dans l'URL ». | `ApiTokenMiddleware::process()` | PRÉSERVER (refus) ; ADAPTER (on pourrait ajouter l'avertissement) |
| AUTH-04 | Jeton développeur : préfixe `mpt_` + 48 caractères hexadécimaux minuscules (24 octets aléatoires `random_bytes`) = 52 caractères. Seule l'empreinte `hash('sha256', jeton)` (hex, 64 car.) est stockée (`token_hash`, unique), plus un indice `token_hint` = 12 premiers caractères (`mpt_` + 8 hex). Affiché une seule fois (flash de session) à la création. | `TokenRepository::create()`, `ListsController::createToken()` | PRÉSERVER (format et hachage : condition de migration des jetons existants) |
| AUTH-05 | `authenticate()` refuse sans requête SQL tout jeton qui ne commence pas par `mpt_` ou de plus de 128 caractères ; sinon recherche par empreinte. | `TokenRepository::authenticate()` | PRÉSERVER |
| AUTH-06 | `last_used_at` mis à jour à `NOW(6)` **au plus une fois par minute** (condition dans l'`UPDATE`), pour ne pas écrire en base à chaque requête. Affiché dans le Dashboard (onglet Jetons d'une liste). | `TokenRepository::authenticate()` | PRÉSERVER (intention) ; ADAPTER (implémentation) |
| AUTH-07 | Jeton absent ou inconnu → `401` `{"error":"Unauthorized"}` + en-tête `WWW-Authenticate: Bearer`. Log : `[api-auth] jeton absent|invalide : METHOD /chemin` (jamais la valeur). | `ApiTokenMiddleware::process()` | PRÉSERVER |
| AUTH-08 | **Jeton du relais** (`webhook.token`) accepté sur `GET /v1/messages` et `GET /v1/messages/{id}` uniquement (middleware `$listAuth`), comparé en temps constant (`hash_equals`), **seulement depuis les IP de `webhook.allowed_ips`** (IP résolue par `ClientIpResolver`, proxys de confiance) ; sinon `403` `{"error":"Forbidden"}` + log `[api-auth] jeton du relais refusé depuis « IP » : …`. Portée : **tous les mails**, **pas de limite de requêtes**. | `ApiTokenMiddleware`, `Kernel.php` l. 125-128, 183-186 | ADAPTER (utile pour les recettes depuis le serveur ; à reconsidérer si le relais Elixir n'a plus besoin de lire) |
| AUTH-09 | Le jeton du relais présenté sur `DELETE /v1/messages/{id}`, `GET /v1/addresses`, `DELETE /v1/addresses` → `401` (le middleware `$tokenAuth` n'a pas de jeton de relais ; il ne commence pas par `mpt_`). | `Kernel.php` l. 187-189, test `testRelayTokenListsEverythingFromAllowedIpsOnly` | PRÉSERVER (le relais ne supprime jamais) |
| AUTH-10 | Ordre dans le middleware : lecture du Bearer → test « jeton du relais » (IP) → `authenticate` (401) → **limite de requêtes** (429) → calcul de la portée (`scope`) → action. Donc un `429` est renvoyé avant toute validation de paramètres, et une requête invalide (400/403/404) **consomme** une unité du seau. | `ApiTokenMiddleware::process()` | PRÉSERVER (ordre observable : 401 avant 429 avant 400) |
| AUTH-11 | Le jeton **suit son créateur** : supprimé quand le créateur ne voit plus l'équipe de la liste (retrait de l'équipe ou de l'organisation, rétrogradation d'administrateur d'organisation ou de super administrateur), via `deleteWhereCreatorLostAccess()` appelé dans la même transaction ; supprimé avec sa liste (FK `ON DELETE CASCADE`) et avec le compte créateur (FK `fk_tokens_created_by` CASCADE). Un super administrateur (`role='admin'`) n'en perd jamais. Résultat côté API : `401` dès l'appel suivant. | `TokenRepository::deleteWhereCreatorLostAccess()`, `schema.sql` | PRÉSERVER (règle métier ; concerne surtout le Dashboard) |
| AUTH-12 | Création d'un jeton (Dashboard) : nom obligatoire, `trim`, 1 à 255 caractères (`mb_strlen`), sinon message « Donnez un nom au jeton (255 caractères au maximum). » ; coupé à 255 (`mb_substr`) en base. Créé par tout compte qui voit l'équipe. Plusieurs jetons possibles par liste, listés du plus récent au plus ancien avec leur créateur. | `ListsController::createToken()`, `TokenRepository::forList()` | PRÉSERVER |

### B. Limite de requêtes (seau par jeton, recharge globale)

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| RATE-01 | Chaque jeton de liste a un seau de `tokens.rate_limit` requêtes (défaut **120**). Chaque requête authentifiée en prend une, **y compris** une requête qui finira en 400/403/404, et une requête `wait=60` ne compte **qu'une fois** quelle que soit sa durée. | `TokenRepository::take()`, `ApiTokenMiddleware` | PRÉSERVER (le SDK et la doc sont calibrés sur 1 req/s) |
| RATE-02 | Le seau **ne se remplit pas au fil de l'eau** : toutes les `REFILL_PERIOD` = **120 s** (constante non réglable), **tous les seaux de tous les jetons** repartent pleins ensemble (`UPDATE mailpit_tokens SET rate_remaining = NULL WHERE rate_remaining IS NOT NULL`) ; rien ne se reporte (pas de 190 après 50 non utilisées). | `refillIfDue()`, test `testAllBucketsAreRefilledTogether` | PRÉSERVER (ou changer consciemment et documenter) |
| RATE-03 | La période n'est pas calée sur l'horloge murale : la recharge a lieu à la **première requête d'un jeton arrivée ≥ 120 s après la recharge précédente** (ligne unique `mailpit_token_refill` id=1), et la nouvelle période démarre à cet instant. Ligne créée à la première requête de l'instance. | `refillIfDue()`, `testPeriodRestartsAtTheFirstRequestAfterAPause` | PRÉSERVER (sémantique observable via `Retry-After`) |
| RATE-04 | Seau vide → `429` **sans rien faire** (aucune suppression, rien de pris : un refus ne consomme pas), corps `{"error":"trop de requêtes : 120 toutes les 2 minutes au plus pour un jeton, réessayez dans 45 s"}`, en-tête `Retry-After: <secondes jusqu'à la prochaine recharge>`, arrondi **au-dessus**, borné à **[1, 120]**. Log `[api-auth] jeton n° <id> limité (120 requêtes toutes les 2 minutes) : METHOD /chemin`. | `ApiTokenMiddleware`, `take()`, tests HTTP et intégration | PRÉSERVER (le SDK relance après `Retry-After`) |
| RATE-05 | Un jeton neuf a `rate_remaining = NULL` = seau plein. Prise atomique en un seul `UPDATE … SET rate_remaining = LEAST(limit, COALESCE(rate_remaining, limit)) - 1 WHERE id = ? AND … >= 1` : deux requêtes simultanées ne prennent jamais la même unité. `LEAST` : une limite abaissée dans la config s'applique tout de suite à un seau entamé. | `take()`, `testConfiguredLimit` | PRÉSERVER (garanties) ; ADAPTER (stockage) |
| RATE-06 | Recharge sous transaction + `INSERT … ON DUPLICATE KEY UPDATE refilled_at = IF(due, now, refilled_at)` : une seule requête recharge, les autres attendent le verrou puis trouvent la recharge faite (aucune ne reçoit un `Retry-After` de 2 min alors que le seau va être rempli). | `refillIfDue()` | PRÉSERVER (garantie) ; ADAPTER (mécanisme) |
| RATE-07 | Horloge qui recule : recharge si `|now - refilled_at| ≥ 120 s` (aussi « dans le futur »), et `Retry-After` jamais > 120. Heure de référence = **horloge MySQL** (`NOW(6)`) par défaut, commune à tous les processus PHP ; les tests fixent l'heure (`$at`). | `take()`, `testClockGoingBackwardsDoesNotBlockTheRefills`, `testTakeUsesTheMysqlClockByDefault` | ADAPTER (horloge du nœud Elixir / de la base) |
| RATE-08 | `tokens.rate_limit = 0` : aucune limite, **rien n'est écrit** en base (ni seau ni ligne de recharge). Valeur entière ≥ 0 sinon la configuration est refusée au démarrage (`500` « Erreur de configuration du serveur »). | `Settings::tokenRateLimit()`, `testZeroDisablesTheLimit` | PRÉSERVER |
| RATE-09 | Jeton supprimé entre `authenticate` et `take` → `take` renvoie 0 (permis) ; la requête suivante aura `401`. Jeton inconnu (id 999) non limité. | `take()`, `testUnknownTokenIsNotLimited` | PRÉSERVER (cas limite inoffensif) |
| RATE-10 | Le jeton du relais n'est jamais limité. Chaque jeton a son propre seau (deux jetons de la même liste ne se gênent pas). | `ApiTokenMiddleware`, `testEachListTokenIsLimitedTo120RequestsEvery2Minutes` | PRÉSERVER |
| RATE-11 | La valeur de la limite est affichée dans la documentation du Dashboard (chapitres Jetons et API, message d'exemple du 429 calculé avec la valeur de l'instance ; texte différent si `0`). | `templates/docs-jetons.php`, `templates/docs-api.php`, `HomeController` | ADAPTER (à porter dans les templates Phoenix) |

### C. `GET /v1/messages` — liste des résumés

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| LIST-01 | Renvoie des **résumés** seulement : jamais `text`, `html`, `headers`, ni le chemin des fichiers (`storage_path`). Raison V1 : mémoire PHP de l'hébergement (corps jusqu'à 16 Mo chacun). | `ListMessagesAction`, `MessageRepository::list()` (colonnes `COLUMNS`) | PRÉSERVER (contrat SDK : `MessageSummary` sans corps ; le SDK appelle ensuite `GET /{id}`) |
| LIST-02 | Tri : `created_at DESC, id DESC` (date de réception par Mailpit, puis ordre d'arrivée dans l'API comme départage), **pas** l'ordre d'arrivée dans l'API. | `MessageRepository::list()` | PRÉSERVER (le SDK s'appuie dessus pour retrouver le plus ancien) |
| LIST-03 | `limit` : défaut **5**, entier 1 à **25** ; `offset` : défaut 0 ; `page` (≥ 1) à la place d'`offset`, `offset = (page-1) × limit`. `offset` et `page` non vides ensemble → 400. Un paramètre **vide** (`limit=`, `page=`, `offset=`, `since=`, `wait=`) vaut absent. | `ListMessagesAction::__invoke()` | PRÉSERVER |
| LIST-04 | Parseur d'entier : chaîne de chiffres ASCII uniquement (`ctype_digit`), **9 caractères au plus** ; `+5`, `-1`, `1.5`, `abc`, tableau (`limit[]=5`), 10 chiffres → invalide (400). `05` vaut 5. | `ListMessagesAction::integer()` | PRÉSERVER (attention aux parseurs Elixir plus permissifs) |
| LIST-05 | Ordre des validations (donc du message d'erreur renvoyé) : `limit` → conflit `offset`/`page` → valeur de `page` ou `offset` → `address` (400 puis 403) → `since` → `wait`. | `ListMessagesAction::__invoke()` | PRÉSERVER (observable) |
| LIST-06 | Réponse `200` : `{"total","count","limit","offset","page",["waited_ms"],"messages"}` dans cet ordre. `total` = nombre total de mails correspondant aux filtres (toutes pages) ; `count` = taille de `messages` ; `page = intdiv(offset, limit) + 1` (même si `offset` n'est pas multiple de `limit` : `limit=1&offset=1` → `page: 2`). | `ListMessagesAction`, `testListPagination` | PRÉSERVER |
| LIST-07 | Sans `address` : toutes les adresses **et** motifs de la liste du jeton. Jeton dont la liste est vide → `200` avec `total: 0`, `messages: []` (aucune requête SQL). | `MessageRepository::list()` (court-circuit), `testTokenWithoutAddressSeesNothing` | PRÉSERVER |
| LIST-08 | `address` = **une seule** valeur, normalisée (`trim` + minuscules Unicode + `**`→`*`). Présente mais vide ou tableau → 400 `« address » est vide`. Adresse ordinaire : doit être dans la liste ou couverte par un motif (`ApiScope::allows`), sinon **403** `l'adresse « x » n'est pas associée à ce jeton`. Aucune validation de forme pour une adresse ordinaire (seulement l'appartenance). | `ListMessagesAction`, `ApiScope::allows()` | PRÉSERVER |
| LIST-09 | `address` = motif (contient `*`) : accepté **seulement s'il est identique** à l'un des motifs de la liste du jeton (après normalisation : `MonApp-**@Test.fr` = `monapp-*@test.fr`). Motif syntaxiquement invalide et absent de la liste → **400** `« address » : motif « x » invalide (un seul joker « * », avant le @)` ; motif valide mais pas dans la liste (même plus **étroit**, ex. `monapp-1*@…`, ou plus large) → **403** `le motif « x » n'est pas associé à ce jeton`. Un **ancien motif à plusieurs jokers** présent dans la liste reste utilisable tel quel. | `ListMessagesAction` l. 102-111, `ApiScope::allowsPattern()`, `testPatternListsEveryAddressItCovers`, `testLegacyPatternWithSeveralWildcardsStillWorks` | PRÉSERVER |
| LIST-10 | Jeton du relais : `address` peut être n'importe quelle adresse ou n'importe quel motif **valide** (400 sinon) ; sans `address`, tous les mails. | `ApiScope::relay()`, `testRelayTokenListsEverythingFromAllowedIpsOnly` | ADAPTER (selon AUTH-08) |
| LIST-11 | Sans `wait`, les mails **incomplets** sont listés (`"complete": false`, pièces `pending`). Avec `wait`, seuls les mails complets sont comptés **et** listés (`total` compris). | `ListMessagesAction` l. 139, `testIncompleteMessageIsLeftOutOfTheResultWithWaitOnly` | PRÉSERVER (le SDK en dépend) |
| LIST-12 | Correspondance d'un mail : au moins un destinataire `To`/`Cc`/`Bcc` (table `mailpit_message_recipients`, adresses en minuscules, dédoublonnées par mail) est une adresse de la portée (`address IN (…)`, **collation `utf8mb4_0900_ai_ci` de la colonne**) **ou** correspond à un motif (`address COLLATE utf8mb4_bin LIKE ? ESCAPE '!'`). Un mail reçu par plusieurs adresses couvertes n'est compté qu'une fois (sous-requête `id IN (SELECT message_id …)`). | `MessageRepository::recipientCondition()` | PRÉSERVER (sémantique) ; voir RISQUE sur la collation |

### D. Attendre un mail : `wait` et `since`

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| WAIT-01 | `wait` : entier **1 à 60** secondes (parseur LIST-04), sinon 400 `« wait » doit être un nombre de secondes entre 1 et 60` (`0`, `61`, `-1`, `1.5`, `abc`, `wait[]=5`). Validé **avant** toute attente (aucune pause en cas d'erreur, 403 aussi rendu tout de suite). | `ListMessagesAction`, `testInvalidParameters`, `testWaitKeepsTheTokenScope` | PRÉSERVER |
| WAIT-02 | Boucle : vérification `exists()` (requête `SELECT 1 FROM mailpit_messages WHERE … LIMIT 1`, hors transaction pour voir les écritures du relais), puis pause de `min(1 s, temps restant)` ; arrêt dès qu'un mail **complet** correspond (`address`/motifs, `since`), ou à l'échéance (dernière vérification exactement à l'échéance), ou si le client est parti. Ensuite **une seule** requête de liste (avec `completeOnly`). | `ListMessagesAction::waitForMessage()`, `MessageRepository::exists()` | ADAPTER (en Elixir : PubSub « mail complété » + revérification, ou polling sans garder de connexion au pool) |
| WAIT-03 | `waited_ms` = durée réelle de l'attente en ms, arrondie, ≥ 0 ; `0` si un mail correspondait déjà ; présent **seulement** si `wait` est fourni (clé insérée entre `page` et `messages`). Rien à temps → `200` avec `total: 0`, `count: 0`, `messages: []`, `waited_ms ≈ wait×1000`. | `ListMessagesAction`, `testWaitWithoutNewMessageReturnsAfterTheDelay` | PRÉSERVER |
| WAIT-04 | Jeton sans adresse ni motif + `wait` : **pas d'attente**, `waited_ms: 0`, `count: 0` (aucun mail ne peut arriver). | `ListMessagesAction` l. 140-144, `testTokenWithoutAddressDoesNotWait` | PRÉSERVER (le SDK gère ce cas par son propre polling) |
| WAIT-05 | Client parti : arrêt anticipé si `connection_aborted()` le signale (rarement détectable en PHP : rien n'est écrit pendant l'attente ; l'attente continue sinon jusqu'à un mail ou l'échéance). | `SystemWaitClock::clientGone()`, `testWaitStopsWhenTheClientIsGone` | ADAPTER (Cowboy/Bandit ne préviennent pas non plus le processus ; à décider) |
| WAIT-06 | Limite de durée PHP : si `max_execution_time` > 0, relevée à `max(actuelle, wait + 30)` via `set_time_limit` (si la fonction existe) ; jamais réduite ; rien si 0 (CLI). | `ListMessagesAction::timeLimit()`, `ListMessagesActionTest::testTimeLimit` | OBSOLÈTE (propre à PHP) ; remplacé par les délais du serveur HTTP/proxy (voir Impacts) |
| WAIT-07 | Horloge injectable (`WaitClock` : `now()` monotone `hrtime`, `sleep()` `usleep`, `clientGone()`), fausse horloge dans les tests pour simuler des arrivées pendant les pauses. | `WaitClock.php`, `SystemWaitClock.php`, `tests/Support/FakeWaitClock.php` | ADAPTER (injecter une horloge/un notifieur dans l'implémentation Elixir pour garder des tests déterministes) |
| WAIT-08 | L'attente porte sur les **filtres** (`address`, `since`), pas sur la page : avec `offset`/`page`, la page renvoyée peut être vide alors que l'attente a réussi. | README « Attendre un mail » | PRÉSERVER |
| SINCE-01 | `since` : date ISO 8601 **avec fuseau obligatoire**. Regex : `AAAA-MM-JJ` `T` (ou `t`) `HH:MM` [`:SS` [`.` 1 à 9 chiffres]] puis `Z`/`z` ou `±HH:MM` / `±HHMM` ; heures 00-23 (pas `24:00`) ; date réelle (`checkdate` : pas de 30 février, pas de mois 13) ; **pas d'espaces autour** ; pas de timestamp Unix ; pas de date seule ni d'heure sans fuseau. | `ListMessagesAction::date()` + `ISO_DATE`, `ListMessagesActionTest` | PRÉSERVER (contrat ; un parseur Elixir standard ne l'accepte pas à l'identique) |
| SINCE-02 | Tolérance « `+` devenu espace » : une espace juste avant un décalage final `HH:MM`/`HHMM` est remplacée par `+` (`2026-11-09T15:03:00 01:00` = `+01:00`), car un `+` non encodé dans une URL devient une espace. | `ListMessagesAction::date()` l. 212 | PRÉSERVER |
| SINCE-03 | Date ramenée en UTC ; année UTC hors **[1000, 9998]** → invalide (bornes du `DATETIME` MySQL). Fractions > µs tronquées (nanosecondes acceptées). Message 400 : `« since » doit être une date ISO 8601 avec fuseau, par exemple 2026-11-09T14:03:00Z`. | `ListMessagesAction::date()` | ADAPTER (bornes selon la base V2 ; garder un 400 hors bornes) |
| SINCE-04 | Comparaison **strictement après, à la milliseconde** sur `created_at` (réception par Mailpit, stockée en µs) : `since` tronqué à la ms, + 1 ms, puis `created_at >= ?`. Ainsi un mail affiché `…:00.123Z` (stocké `.123456`) n'est **pas** « après » `…:00.123Z` : on peut passer le `created_at` du dernier mail lu comme `since` du suivant. | `MessageRepository::filter()`, `testSinceIsStrictlyAfterToTheMillisecond`, `testListAndExistsWithSinceAndCompleteOnly` | PRÉSERVER (le SDK s'en sert : `since: first.createdAt`) |
| SINCE-05 | `since` est comparé à l'horloge du **serveur Mailpit** (date de réception Mailpit), pas à celle de l'API ni du client ; d'où `checkpoint()` dans le SDK. | README, SDK `checkpoint()` | ADAPTER (devient l'horloge Postfix/relais) |

### E. `GET /v1/messages/{id}` — un mail complet

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| SHOW-01 | Renvoie les **mêmes champs que le résumé** (identiques, même ordre) **plus** `text`, `html`, `headers`. Les pièces sont décrites (`parts`) sans `storage_path` ni contenu (aucun chemin `part-N` dans le corps). | `ShowMessageAction`, `MessageRepository::find(withPath:false)`, `testShowMessage` | PRÉSERVER |
| SHOW-02 | `headers` : toujours un **objet** JSON `{ "Nom": ["valeur", …] }`, `{}` si inconnus (jamais `[]`). `text`/`html` : chaîne ou `null` (mail reçu par l'ancien webhook direct de Mailpit ; `html` null si le mail n'a pas de HTML). Ordre des clés d'en-têtes : celui de la colonne JSON MySQL (MySQL **réordonne** les clés d'un objet JSON), donc pas l'ordre d'origine. | `ShowMessageAction` l. 50-51, `testShowMessageWithoutHeaders` | PRÉSERVER (objet, nullabilité) ; ADAPTER (ordre : à décider, aucun client ne s'y fie) |
| SHOW-03 | `{id}` validé par `/^[A-Za-z0-9_-]{1,64}$/` (ID Mailpit) **dans l'action** (pas de contrainte de route, pour que `GET` invalide donne 404 et non 405, `DELETE` partageant le chemin). Invalide, inconnu, ou hors portée du jeton → **le même** `404 {"error":"mail inconnu"}` : l'existence d'un mail d'autres adresses n'est pas révélée. Jeton sans adresse → 404. `GET /v1/messages/` (barre finale) → 404. | `ShowMessageAction`, `Message::ID_PATTERN`, `Kernel.php` l. 184-186, `testShowMessageOutsideTheTokenAddresses` | PRÉSERVER (non-divulgation) ; ADAPTER (format d'ID si Postfix) |
| SHOW-04 | Visible si un destinataire `To`, `Cc` **ou `Bcc`** (Bcc seul suffit) est dans la portée. | `testShowMessageOutsideTheTokenAddresses`, `testFindWithScope` | PRÉSERVER |

### F. `DELETE /v1/messages/{id}`

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| DEL-01 | Supprime le mail **en base** (pièces et destinataires par `ON DELETE CASCADE`), dans une transaction avec `SELECT … FOR UPDATE` limité à la portée, puis ses fichiers (`var/messages/<id>/`). Échec d'effacement des fichiers → seulement logué `[delete] fichiers de <id> pas tous effacés`, la réponse reste 200. | `DeleteMessageAction`, `MessageRepository::delete()`, `FileStore::deleteMessage()` | PRÉSERVER (intention) ; ADAPTER (stockage des pièces en V2) |
| DEL-02 | `200 {"id":"<id>","deleted":true}` ; ID invalide, inconnu, hors portée, déjà supprimé, jeton sans adresse → `404 {"error":"mail inconnu"}`. | `DeleteMessageAction`, `testDeleteMessage` | PRÉSERVER |
| DEL-03 | Un mail reçu par plusieurs adresses est supprimé **pour tous** (autres jetons, Dashboard) dès qu'il est dans la portée par l'une d'elles. | `testDeleteMessage` (mail `ab`) | PRÉSERVER |
| DEL-04 | « Le mail reste dans **Mailpit** » : seule la copie de l'API est supprimée ; s'il était encore incomplet, le relais pourrait le renvoyer et il réapparaîtrait. | README « Supprimer des mails » | ADAPTER/OBSOLÈTE (plus de Mailpit : la copie de l'API devient probablement la seule ; doc et SDK README à revoir) |
| DEL-05 | Route réservée aux jetons de liste (jeton du relais → 401). Compte dans la limite de requêtes ; refusée par 429 sans rien supprimer. | `Kernel.php`, `testEachListTokenIsLimitedTo120RequestsEvery2Minutes` | PRÉSERVER |

### G. `GET /v1/addresses`

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| ADDR-01 | `200 {"count":N,"addresses":[{"address":"…","messages":K,"pattern":bool}, …]}` : adresses **et** motifs de la liste du jeton, mêlés, triés par ordre **octet par octet** (`ksort SORT_STRING` ; `*` (0x2A) et `-` (0x2D) passent avant chiffres et lettres). Liste vide → `{"count":0,"addresses":[]}`. | `ListAddressesAction`, `countByAddressAndPattern()`, `testAddresses`, `testPatternInAddresses` | PRÉSERVER |
| ADDR-02 | Adresse : `messages` = nombre de mails dont un destinataire est cette adresse (`0` si aucun). Requête `address IN (…) GROUP BY address` (collation ai_ci), clés renormalisées en minuscules. | `countByAddress()` | PRÉSERVER |
| ADDR-03 | Motif (`pattern: true`) : `messages` = nombre de mails dont **au moins un** destinataire correspond, chaque mail **une seule fois** (une requête `COUNT(*)` par motif). | `countByPattern()`, `testCountByPattern` | PRÉSERVER |
| ADDR-04 | La liste du jeton est relue à chaque appel (adresse ajoutée par un manager = visible aussitôt ; retirée = fermée aussitôt). | `TokenRepository::scope()`, `testScopeIsTheListAsItIsNow` | PRÉSERVER |
| ADDR-05 | Le champ `pattern` est récent : le SDK tolère son absence (API plus ancienne) → `isPattern: false`. | `sdk/src/mappers.ts` `toAddressList` | PRÉSERVER (garder le champ) |

### H. `DELETE /v1/addresses?address=…`

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| DADDR-01 | `address` obligatoire (absent, vide, tableau) → `400 {"error":"paramètre « address » obligatoire"}`. Normalisé comme LIST-08. | `DeleteAddressMessagesAction` | PRÉSERVER |
| DADDR-02 | Adresse ordinaire de la portée (dans la liste **ou couverte par un motif**) → supprime tous les mails dont un destinataire est cette adresse ; hors portée → 403 `l'adresse « x » n'est pas associée à ce jeton`. | `DeleteAddressMessagesAction`, `deleteByAddress()` | PRÉSERVER |
| DADDR-03 | Motif : mêmes règles que LIST-09 (identique à un motif de la liste, sinon 403 ; invalide et absent → 400 ; ancien motif multi-jokers accepté) → supprime tous les mails dont un destinataire correspond au motif, chacun une fois. | `DeleteAddressMessagesAction`, `deleteByPattern()`, `testDeleteAddressMessagesWithAPattern` | PRÉSERVER |
| DADDR-04 | `200 {"address":"<valeur normalisée>","deleted":N}` (N peut être 0). L'adresse/le motif **reste** dans la liste du jeton (seul un manager la retire, dans le Dashboard). Suppression transactionnelle : `SELECT id, mailpit_id … FOR UPDATE`, `DELETE … WHERE id IN (…)` par paquets de 500, puis effacement des fichiers de chaque mail (échecs logués). | `deleteByRecipients()`, `testDeleteAddressMessages` | PRÉSERVER |
| DADDR-05 | Réservé aux jetons de liste (relais → 401) ; soumis à la limite de requêtes. | `Kernel.php` | PRÉSERVER |

### I. Motifs d'adresses (`AddressPattern`)

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| PAT-01 | Une valeur contenant `*` est un motif ; sinon une adresse comparée par égalité exacte. | `AddressPattern::isPattern()` | PRÉSERVER |
| PAT-02 | Normalisation : `trim` (espaces ASCII PHP : ` \t\n\r\0\x0B`) + `mb_strtolower` (minuscules Unicode) + fusion des jokers consécutifs (`***` → `*`). | `Address::normalize()`, `AddressPattern::normalize()` | PRÉSERVER (attention aux différences `String.trim`/`String.downcase`) |
| PAT-03 | Validation d'un **nouveau** motif : forme d'adresse e-mail selon `filter_var(FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)` (`*` est un caractère permis dans la partie locale), longueur ≤ 320 octets, **un seul** `*` après fusion (`MAX_WILDCARDS = 1`), placé **avant le dernier `@`** (domaine exact). Refusés : `monapp-*-*@…`, `*-monapp-*@…`, `monapp@*.fr`, `*@*`, `*`, `monapp-*@`, `.*@test.fr` (point en tête), `''`, non-texte. | `AddressPattern::parse()`, `AddressPatternTest::parseCases` | PRÉSERVER (la table de tests est la spécification) |
| PAT-04 | Correspondance : `*` = n'importe quelle suite, **même vide** ; préfixe exact, segments du milieu dans l'ordre au plus tôt, dernier segment en fin d'adresse sans chevauchement (`ab*ba` ne couvre pas `aba`) ; comparaison **octet par octet** (accent ≠ sans accent : `monapp-*` ne couvre pas `mönapp-1`) ; `?`, `%`, `_`, `!` sont des caractères ordinaires ; sous-domaine non couvert (`monapp-*@test.fr` ne couvre ni `…@sous.test.fr` ni `…@test.fr.evil.com`). Gère plusieurs jokers (motifs anciens). | `AddressPattern::matches()`, `matchCases` | PRÉSERVER |
| PAT-05 | Traduction SQL : `*` → `%`, échappement `!` de `%`, `_`, `!` ; `LIKE ? ESCAPE '!'` sur `address COLLATE utf8mb4_bin`. | `AddressPattern::toLike()`, `testPatternsAreExact` | ADAPTER (dialecte SQL V2) |
| PAT-06 | Un motif de liste reste dans l'espace de l'équipe (`préfixe*@domaine`) : contrôlé à l'ajout dans le Dashboard, pas par l'API. Un motif égal à l'espace de l'équipe donne au jeton **tous** les mails de l'équipe sur ce domaine. | README « Motifs », `ListsController`, `TeamRepository` | PRÉSERVER (règle Dashboard) |
| PAT-07 | Motifs à plusieurs jokers enregistrés avant la règle « un seul joker » : plus ajoutables, mais toujours compris par `matches()`/`toLike()` et utilisables tels quels en `?address=`. | `testLegacyPatternWithSeveralWildcardsStillWorks` | ADAPTER (migrer ou garder la compatibilité ; vérifier s'il en reste en base) |

### J. Portée : `ApiScope`, `MailScope`, `ScopeResolver`

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| SCOPE-01 | `ApiScope::token(id, entries)` sépare les entrées de la liste en adresses et motifs ; `allows(adresse normalisée)` = adresse listée ou couverte par un motif (comparaison stricte : l'appelant normalise avant) ; `allowsPattern(m)` = `m` est **exactement** l'un des motifs. | `ApiScope.php`, `ApiScopeTest` | PRÉSERVER |
| SCOPE-02 | `ApiScope::relay()` : `addresses = null` (= tout), `patterns = []`, `allows` et `allowsPattern` toujours vrais, `isRelay()`. | `ApiScope.php` | ADAPTER (selon AUTH-08) |
| SCOPE-03 | `TokenRepository::scope(tokenId)` : adresses et motifs de `mailpit_list_addresses` de la liste du jeton, triés (`sort SORT_STRING`), relus à **chaque** requête ; jeton inconnu → `[]`. | `TokenRepository::scope()` | PRÉSERVER |
| SCOPE-04 | `MailScope` (Dashboard, pas l'API) : même logique `allows`, `all()` pour super administrateur, `of()` dédoublonne ; `isEmpty()`. | `MailScope.php`, `MailScopeTest` | PRÉSERVER (partager le module de portée entre API et Dashboard en Elixir) |
| SCOPE-05 | `ScopeResolver::forUser` (Dashboard) : super admin → tout ; administrateur d'organisation → `*@domaine` pour chaque domaine de ses organisations ; manager → `préfixe*@domaine` sur chaque domaine ; membre → adresses/motifs des listes auxquelles il est abonné **et** seulement s'il est encore membre de l'équipe (jointure `team_members`) ; rôles cumulés entre organisations ; compte sans organisation → rien. | `ScopeResolver.php`, `ScopeResolverTest` | PRÉSERVER (concerne le Dashboard ; même moteur de correspondance que l'API) |

### K. Comportements transverses (erreurs, HTTPS, JSON)

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| ERR-01 | Toutes les réponses des actions : `Content-Type: application/json` (sans charset), `json_encode` avec `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` (accents et `/` non échappés). | `Http/Json.php` | PRÉSERVER (Jason fait de même par défaut) |
| ERR-02 | Erreurs prévues par une route : `{"error":"<message en français>"}`. Erreurs Slim (URL inconnue, méthode, exception) hors `/v1/app` : `{"message":"404 Not Found"}`, `{"message":"405 Method Not Allowed"}` + en-tête `Allow`, `{"message":"500 Internal Server Error"}` (détail seulement avec `debug`) ; 404/405 non logués. Le SDK lit `error`, sinon `message`. | `Http/ErrorHandler.php`, `ErrorResponsesTest` | PRÉSERVER (clés `error`/`message`) ; ADAPTER (Phoenix n'a pas de 405 natif, format par défaut `{"errors":{"detail":…}}` à remplacer) |
| ERR-03 | Configuration invalide (ex. `webhook.token` < 32 car., `tokens.rate_limit` négatif) : `500 {"error":"Erreur de configuration du serveur"}` pour toute requête. | `public/index.php`, `Settings` | ADAPTER (en Elixir : échec au démarrage de la release) |
| ERR-04 | HTTPS obligatoire avant tout routage : `GET`/`HEAD` en `http://` → `301` vers `https://` ; autres méthodes (`DELETE`) → `403 {"error":"HTTPS obligatoire : renvoyez la requête en https://"}` sans lire le corps ; HSTS `max-age=31536000`. Le SDK refuse `http://` sauf vers `localhost` et ne suit pas les redirections. | `ForceHttpsMiddleware`, `.htaccess`, `sdk/src/client.ts` | PRÉSERVER |
| ERR-05 | Pas de CORS : aucune en-tête `Access-Control-*` ; Slim répond 200 aux `OPTIONS` (pré-vérification) mais le navigateur bloquera faute d'en-têtes. L'API n'est donc pas appelable depuis un navigateur d'une autre origine. | `ErrorHandler` (commentaire), absence de middleware CORS | PRÉSERVER (ou décider explicitement d'ouvrir le CORS) |
| ERR-06 | Messages d'erreur exacts, en français (voir « Contrats externes ») : affichés tels quels par le SDK (`apiMessage`, message de l'exception) et vérifiés mot pour mot par les tests. | Actions, tests | PRÉSERVER |

### L. SDK Node.js `amnesic-mail-sdk`

| ID | Comportement précis | Sources | Verdict V2 |
|---|---|---|---|
| SDK-01 | Construction : `baseUrl` (chaîne ou `URL`, **sans** `/v1`, avec éventuel `base_path`) normalisée en `origin + pathname` sans `/` final ; `https:` obligatoire, `http:` seulement vers `localhost`, `127.0.0.1`, `[::1]` ou `*.localhost` ; refus des identifiants (`user:pass@`), des paramètres et de l'ancre → `TypeError`. `token` : `trim`, non vide, sans espace (refuse `Bearer …`) → `TypeError`. Options numériques invalides → `RangeError` (`timeout` ≥ 1, `retryDelay` ≥ 0, `maxRetries` entier ≥ 0). | `client.ts` `normalizeBaseUrl`, `normalizeToken`, `numberOption`, `integerOption` | PRÉSERVER |
| SDK-02 | Le jeton est dans un champ privé `#http` : absent de `console.log`/`util.inspect`/`JSON.stringify` et de tous les messages d'erreur. `fetch` lu à chaque requête (`globalThis.fetch` par défaut, compatible MSW). | `client.ts`, `http.ts`, test « n'affiche jamais le jeton » | PRÉSERVER |
| SDK-03 | Chaque requête : en-têtes `Accept: application/json`, `Authorization: Bearer <jeton>`, `User-Agent: amnesic-mail-sdk/<VERSION>` ; `redirect: 'manual'` (une 3xx devient `ApiError` « redirection non suivie : vérifiez baseUrl (https://, sans /v1) ») ; paramètres via `URLSearchParams` (valeurs `undefined` omises ; `+` encodé `%2B`, `@` → `%40`). Méthodes utilisées : `GET` et `DELETE` uniquement. | `http.ts` | PRÉSERVER |
| SDK-04 | Corps : `''` → `null`, JSON invalide → texte brut ; une réponse 2xx dont le corps n'est pas un objet JSON → `AmnesicMailError` « réponse inattendue de l'API (HTTP n, pas du JSON) » (pas un `ApiError`). | `http.ts` `parseBody`, `request()` | PRÉSERVER |
| SDK-05 | Délai par **essai** : `AbortSignal.timeout(timeout + extraTimeout)`, `timeout` défaut **30 000 ms**, `extraTimeout = wait × 1000` quand `wait > 0` ; couvre la lecture du corps. Dépassement → `RequestTimeoutError` « METHOD /chemin : pas de réponse de l'API en N ms », **sans relance**. | `http.ts` `#attempt`, `client.ts` `listMessages` | PRÉSERVER |
| SDK-06 | Relances : erreurs réseau (exception de `fetch` qui n'est pas une `AmnesicMailError`) et statuts **408, 429, 500, 502, 503, 504** (pas 501/505, jamais les autres 4xx), jusqu'à `maxRetries` (défaut **2** → 3 essais). Délai : en-tête `Retry-After` (secondes entières ou date HTTP) si présent, **plafonné à 120 000 ms** ; sinon backoff exponentiel `min(8000, retryDelay × 2^(essai-1))` avec gigue (`d/2 + rand × d/2`), `retryDelay` défaut **500 ms**. Épuisement : `ConnectionError` « METHOD /chemin : API injoignable (CODE : message) » (cause conservée) pour le réseau, sinon la dernière `ApiError` (avec `attempts`). | `http.ts`, `retry.test.ts` | PRÉSERVER (calé sur le 429 + `Retry-After` ≤ 120 de l'API) |
| SDK-07 | Annulation : `signal` (AbortSignal) vérifié avant chaque essai, combiné au délai (`AbortSignal.any`), aussi pendant les pauses ; rejet avec **la raison du signal**, sans relance. Signal déjà annulé → aucune requête. | `http.ts`, `sleep()` | PRÉSERVER |
| SDK-08 | Erreurs : `AmnesicMailError` ⊃ `ApiError` (`status`, `method`, `path` avec query, `body`, `attempts`, `apiMessage` = `error` sinon `message` du JSON) ⊃ `BadRequestError` (400), `AuthenticationError` (401), `PermissionDeniedError` (403), `NotFoundError` (404) ; plus `ConnectionError`, `RequestTimeoutError` (`timeout`), `WaitTimeoutError` (`timeout`). **Pas de classe dédiée au 429** (un 429 final est un `ApiError` de status 429). `name` fixé sur le prototype. | `errors.ts` | PRÉSERVER |
| SDK-09 | Message d'`ApiError` : `"<METHOD> <path> : HTTP <status>"` + explication : 401 → ` – jeton absent, inconnu ou supprimé` (message de l'API ignoré) ; 3xx → ` – redirection non suivie : vérifiez baseUrl (https://, sans /v1)` ; 403 avec message absent ou `Forbidden` → ` – accès refusé (jeton du relais hors des IP autorisées ?)` ; sinon ` – <apiMessage>` s'il existe. Tiret demi-cadratin `–`. | `errors.ts` | PRÉSERVER (le texte `Forbidden` du 403 relais est reconnu par le SDK) |
| SDK-10 | `listMessages({address, limit, offset, page, since, wait, signal})` → `GET /v1/messages` ; aucune validation locale des bornes (laissée à l'API → `BadRequestError`) ; `since` `Date` → `toISOString()` (UTC, ms), chaîne transmise telle quelle ; `Date` invalide → `TypeError` « since : date invalide ». Renvoie `MessageList` avec `waitedMs` (`null` sans `wait`). | `client.ts` | PRÉSERVER |
| SDK-11 | `iterateMessages({address, since, pageSize (défaut 25), signal})` : pagination par `offset` (pas `page`), arrêt quand une page a moins de `pageSize` éléments ou `offset + pageSize >= total` ; dédoublonnage par `id` (un mail arrivé pendant le parcours décale les pages sans doublon ; un mail supprimé peut en faire sauter un). | `client.ts` | PRÉSERVER |
| SDK-12 | `getMessage(id)` → `GET /v1/messages/{encodeURIComponent(id)}` ; `id` vide ou non-texte → `TypeError`. `deleteMessage(id)` → `DELETE` ; renvoie `{ id: <id de la réponse>, deleted: true }` ; **un 404 obtenu après au moins une relance** (`attempts > 1`) est traduit en succès `{ id, deleted: true }` (réponse précédente perdue) ; 404 du premier coup → `NotFoundError`. | `client.ts` | PRÉSERVER |
| SDK-13 | `listAddresses()` → `AddressInfo[]` `{ address, messageCount, isPattern }`. `deleteAddressMessages(address)` : `TypeError` si vide/blanc (aucune requête), sinon `DELETE /v1/addresses?address=…` → `{ address: <valeur normalisée renvoyée par l'API>, deletedCount }`. | `client.ts` | PRÉSERVER |
| SDK-14 | `checkpoint({address})` = `listMessages({address, limit: 1})` → `createdAt` du plus récent (complet **ou non**), ou `null`. À appeler **avant** l'envoi ; préférable à `new Date()` (horloge du serveur de réception). | `client.ts`, `wait.test.ts` | PRÉSERVER |
| SDK-15 | `waitForMessage({address, since, timeout=60 000 ms (≥ 0), filter, pollInterval=1000 (≥ 1000 = MIN_POLL_INTERVAL), signal})` : validation des options (y compris `since`) **avant** la première requête. Boucle : `wait = min(60, max(1, ceil(restant/1000)))` secondes (absent pour la **dernière** vérification ou si `restant ≤ 0`) ; si l'API répond sans mail retenu, pause jusqu'à `début de la vérification + pollInterval` (protégée contre un minuteur qui sonne tôt) ; si cette prochaine vérification tombe à l'échéance ou après, elle est la **dernière** (sans `wait`) ; `timeout: 0` → une seule vérification sans `wait`. `WaitTimeoutError` peut donc arriver jusqu'à ~1 s après `timeout`. Au-delà de 60 s : enchaîne des `wait=60` sans pause. | `client.ts` `waitForMessage`, `wait.test.ts` | PRÉSERVER (comportement réseau calibré sur l'API) |
| SDK-16 | Choix du mail : le **plus ancien** mail **complet** après `since` qui passe `filter` (appelé sur le **résumé**, sync ou async) ; mails écartés mémorisés (plus proposés) ; résumé → `getMessage` ; `NotFoundError` à la lecture (supprimé entre-temps) → mail écarté, on passe au suivant. Lecture « du plus ancien » : 1re requête `limit=25` (+ `wait`) ; si `total > count`, relecture des pages **depuis la fin** (`offset = max(0, end-25)`, `limit = end-offset`) avec `wait=1` si la requête initiale avait `wait` (pour garder le filtre « complets seulement » de l'API, réponse immédiate). | `client.ts` `#findNext`, `#oldestFirst` | PRÉSERVER (dépend de LIST-02, LIST-06, LIST-11, SINCE-04) |
| SDK-17 | Message de `WaitTimeoutError` : `aucun mail complet[ pour <address>][ après <ISO>] en <timeout> ms[ (<n> mail(s) écarté(s) par le filtre)]`. | `client.ts` `describeWait` | PRÉSERVER |
| SDK-18 | Mappers : snake_case → camelCase, dates ISO → `Date` (`date` nullable, `createdAt`, `receivedAt`), tolérance : `to/cc/bcc/reply_to` absents ou `null` → `[]`, `tags` → `[]`, `parts` → `[]`, `headers` → `{}`, `waited_ms` absent → `null`, `pattern !== true` → `false`, `name`/`address` manquants → `''`. Aucun autre contrôle de type à l'exécution. | `mappers.ts` | PRÉSERVER |
| SDK-19 | Extracteurs purs : `extractCode` (par défaut 6 chiffres isolés `(?<!\d)\d{6}(?!\d)` ; `length` nombre ou `{min,max}` ; `pattern` → 1er groupe sinon correspondance entière, drapeaux `g`/`y` retirés ; ordre : `text`, HTML→texte, `snippet`, `subject` ; texte brut ou HTML direct accepté ; `RangeError` pour longueur invalide). `extractLinks` (`href` des `<a>` décodés, puis URL `http(s)` du texte et du HTML→texte, ponctuation finale `.,;:!?*` et parenthèses/crochets non équilibrés retirés, sans doublon, filtre texte/RegExp/fonction). `extractLink` = premier ou `null`. `htmlToText` (commentaires, `head/script/style/title` retirés, `<br>` et fins de blocs → saut de ligne, entités `amp lt gt quot apos nbsp` + numériques). | `extract.ts`, `extract.test.ts` | PRÉSERVER (indépendant de l'API ; dépend toutefois de la qualité de `snippet`) |
| SDK-20 | Paquet npm : `amnesic-mail-sdk` **0.1.0** publié, `type: module` (ESM seul ; `require` possible dès Node 22.12), `engines.node >= 22`, Apache-2.0, `exports` `./dist/index.js` + `.d.ts`, `files: [dist, src]`, `sideEffects: false`, **aucune dépendance** ; `VERSION` dans `src/version.ts` doit égaler `package.json` (test) ; `prepublishOnly` = typecheck + tests + build ; CI Node 22 et 24 (`npm ci`, typecheck, test, build, `npm pack --dry-run`). | `package.json`, `version.ts`, `.github/workflows/tests.yml` | PRÉSERVER |
| SDK-21 | Exports publics : `AmnesicMailClient`, `MAX_PAGE_SIZE` (25), `MAX_WAIT_SECONDS` (60), `MIN_POLL_INTERVAL` (1000), les 9 classes d'erreur, `extractCode`, `extractLink`, `extractLinks`, `VERSION`, et les types (`AddressInfo`, `AmnesicMailClientOptions`, `CheckpointOptions`, `DateInput`, `DeleteAddressMessagesResult`, `DeleteMessageResult`, `EmailAddress`, `IterateMessagesOptions`, `ListMessagesOptions`, `Message`, `MessageList`, `MessagePart`, `MessageSummary`, `PartKind`, `PartStatus`, `RequestOptions`, `WaitForMessageOptions`, `ApiErrorDetails`, `ExtractCodeOptions`, `ExtractLinksOptions`, `ExtractSource`, `MessageContent`). `htmlToText` et `parseRetryAfter` sont exportés par leurs modules mais **pas** par l'index. | `index.ts` | PRÉSERVER (API publique semver) |
| SDK-22 | Texte du paquet : description « SDK Node.js typé pour l'API Mailpit », README qui parle de Mailpit, de PHP (« chaque attente occupe un processus PHP et une connexion MySQL »), liens GitHub `4uruanna/mailpit`. | `package.json`, `sdk/README.md` | ADAPTER (rédaction à mettre à jour en V2, nouvelle version mineure) |

---

## Contrats externes

### 1. Routes développeurs (sous le `base_path` éventuel)

| Méthode | Chemin | Auth acceptée | Limite | Réponses |
|---|---|---|---|---|
| `GET` | `/v1/messages` | jeton de liste ; jeton du relais (IP autorisées) | oui (pas le relais) | `200` liste · `400` paramètre · `401` · `403` adresse/motif hors liste, ou relais hors IP (`{"error":"Forbidden"}`) · `429` · `500` |
| `GET` | `/v1/messages/{id}` | jeton de liste ; jeton du relais (IP autorisées) | oui | `200` mail complet · `401` · `403` (relais hors IP) · `404 {"error":"mail inconnu"}` · `429` |
| `DELETE` | `/v1/messages/{id}` | jeton de liste | oui | `200 {"id","deleted":true}` · `401` · `404` · `429` |
| `GET` | `/v1/addresses` | jeton de liste | oui | `200 {"count","addresses"}` · `401` · `429` |
| `DELETE` | `/v1/addresses?address=…` | jeton de liste | oui | `200 {"address","deleted"}` · `400` · `401` · `403` · `429` |

Transverse : `http://` → `301` (GET/HEAD) ou `403 {"error":"HTTPS obligatoire : renvoyez la requête en https://"}` ;
méthode non prévue (ex. `PUT /v1/messages`) → `405 {"message":"405 Method Not Allowed"}` + `Allow` ; URL inconnue
(`/v1/messages/x/y`, `/v1/inconnue`) → `404 {"message":"404 Not Found"}` ; base injoignable → `500 {"message":"500 Internal Server Error"}`
sans détail SQL.

### 2. En-têtes

| Sens | En-tête | Valeur / règle |
|---|---|---|
| requête | `Authorization` | `Bearer <jeton>` (schéma insensible à la casse) — seul emplacement du jeton |
| requête (SDK) | `Accept` | `application/json` |
| requête (SDK) | `User-Agent` | `amnesic-mail-sdk/0.1.0` |
| réponse 401 | `WWW-Authenticate` | `Bearer` |
| réponse 429 | `Retry-After` | entier de secondes, 1 à 120 (jusqu'à la prochaine recharge globale) |
| réponse 405 | `Allow` | méthodes permises (ex. `GET`) |
| réponses | `Content-Type` | `application/json` |
| réponses HTTPS | `Strict-Transport-Security` | `max-age=31536000` |

### 3. Paramètres de `GET /v1/messages`

| Paramètre | Type | Défaut | Règles | Erreur |
|---|---|---|---|---|
| `address` | texte | toutes les entrées de la liste | normalisé ; adresse de la liste ou couverte par un motif, ou motif identique à un motif de la liste | `400 « address » est vide` · `400 « address » : motif « x » invalide (un seul joker « * », avant le @)` · `403 l'adresse « x » n'est pas associée à ce jeton` · `403 le motif « x » n'est pas associé à ce jeton` |
| `limit` | entier | 5 | 1..25, chiffres seuls, ≤ 9 car. | `400 « limit » doit être compris entre 1 et 25` |
| `offset` | entier | 0 | ≥ 0, chiffres seuls | `400 « offset » doit être un entier positif` |
| `page` | entier | 1 | ≥ 1 ; exclusif avec `offset` | `400 « page » doit être un entier à partir de 1` · `400 utilisez « offset » ou « page », pas les deux` |
| `since` | date ISO 8601 avec fuseau | aucun | voir SINCE-01..04 | `400 « since » doit être une date ISO 8601 avec fuseau, par exemple 2026-11-09T14:03:00Z` |
| `wait` | entier (secondes) | aucun | 1..60 | `400 « wait » doit être un nombre de secondes entre 1 et 60` |

### 4. Formats JSON, champ par champ

#### 4.1 Liste (`GET /v1/messages`, `200`)

| Champ JSON | Type | Contenu | SDK (`MessageList`) |
|---|---|---|---|
| `total` | entier | mails correspondant aux filtres, toutes pages (avec `wait` : complets seulement) | `total: number` |
| `count` | entier | nombre d'éléments de `messages` | `count: number` |
| `limit` | entier | limite appliquée | `limit: number` |
| `offset` | entier | décalage appliqué (calculé si `page`) | `offset: number` |
| `page` | entier | `intdiv(offset, limit) + 1` | `page: number` |
| `waited_ms` | entier | **seulement avec `wait`** : durée de l'attente en ms (0 si un mail correspondait déjà) | `waitedMs: number \| null` |
| `messages` | tableau de résumés | du plus récent au plus ancien | `messages: MessageSummary[]` |

#### 4.2 Résumé d'un mail (élément de `messages`, et base de `GET /v1/messages/{id}`)

Ordre des clés de la V1 : celui du tableau ci-dessous (`MessageRepository::present()`).

| Champ JSON | Type JSON | Null ? | Origine V1 (colonne / source Mailpit) | SDK (`MessageSummary`) | Remarque V2 (Postfix) |
|---|---|---|---|---|---|
| `id` | string | non | `mailpit_id` = ID Mailpit (ex. `2qGgGUqCw5N3mAOHzyFGoJ`), `[A-Za-z0-9_-]{1,64}` | `id: string` | à générer autrement (même alphabet, ≤ 64) |
| `message_id` | string | non (`''`) | en-tête `Message-ID` vu par Mailpit (`MessageID`), coupé à 998 car. | `messageId: string` | à extraire du MIME |
| `from` | `{name, address}` | **oui** si nom et adresse vides | `from_name` (≤ 255), `from_address` (≤ 320) ; casse d'origine | `from: EmailAddress \| null` | à extraire |
| `to`, `cc`, `bcc`, `reply_to` | tableau de `{name, address}` | non (`[]`) | colonnes JSON, casse d'origine conservée (la table des destinataires, elle, est en minuscules) | `to`, `cc`, `bcc`, `replyTo: EmailAddress[]` | `bcc` : connu de Mailpit via l'enveloppe ; avec Postfix, les Bcc ne sont que dans l'enveloppe (`RCPT TO`) — à reconstituer |
| `subject` | string | non | `subject` (≤ 998) | `subject: string` | à décoder (RFC 2047) |
| `snippet` | string | non | calculé par **Mailpit** (200 octets du début du texte, puis `...`) ; colonne ≤ 1000 | `snippet: string` | **à calculer** (utilisé par `extractCode` en repli) |
| `return_path` | string | non (`''`) | `ReturnPath` de Mailpit | `returnPath: string` | enveloppe `MAIL FROM` / `Return-Path` |
| `tags` | tableau de string | non (`[]`) | tags Mailpit | `tags: string[]` | source à définir (sinon toujours `[]`) |
| `size` | entier | non | taille Mailpit en octets | `size: number` | taille du message brut |
| `attachments` | entier | non | nombre de pièces jointes (Mailpit) | `attachments: number` | à compter (règle Mailpit : pièces jointes, hors images intégrées ?) |
| `username` | string | **oui** | utilisateur SMTP authentifié (`smtp_username`, `''` → `null`) | `username: string \| null` | SASL Postfix, sans doute toujours `null` |
| `label` | string | **oui** | en-tête `Mailpit-Label` (`MP_LABEL` / `RELAY_LABEL`), `''` → `null` | `label: string \| null` | libellé du relais Elixir |
| `date` | string ISO | **oui** | en-tête `Date` (UTC) | `date: Date \| null` | à parser |
| `created_at` | string ISO | non | réception par **Mailpit** (UTC, µs en base, ms à l'affichage) — référence de `since` et du tri | `createdAt: Date` | réception par Postfix/relais : à définir précisément |
| `received_at` | string ISO | non | réception par l'API (`DEFAULT CURRENT_TIMESTAMP(6)`) | `receivedAt: Date` | idem |
| `complete` | bool | non | `completed_at IS NOT NULL` | `complete: boolean` | garder (le SDK ignore les `false`) |
| `truncated` | bool | non | colonne `truncated` (relais a raccourci le mail) | `truncated: boolean` | garder (sans doute toujours `false`) |
| `parts` | tableau | non (`[]`) | `mailpit_parts`, ordre d'insertion (`ORDER BY id`) | `parts: MessagePart[]` | voir 4.3 |

Format des dates : toujours `YYYY-MM-DDTHH:MM:SS.mmmZ` (UTC, **exactement 3 décimales**, suffixe `Z`), produit par
`DateTimeImmutable::format('Y-m-d\TH:i:s.v\Z')`. Le SDK fait `new Date(texte)` : la milliseconde est conservée, et
`createdAt.toISOString()` redonne exactement la valeur de l'API (indispensable pour `since: message.createdAt`).

#### 4.3 Pièce (`parts[]`)

| Champ JSON | Type | Valeurs | SDK (`MessagePart`) |
|---|---|---|---|
| `part_id` | string | PartID Mailpit (`"2"`, `"1.3"`), ≤ 50 | `partId` |
| `kind` | string | `attachment` \| `inline` (image `cid:`) | `kind: PartKind` |
| `file_name` | string | nom d'origine (≤ 255), `''` possible | `fileName` |
| `content_type` | string | type MIME (≤ 255) | `contentType` |
| `content_id` | string | Content-ID, `''` sinon | `contentId` |
| `size` | entier | octets | `size` |
| `status` | string | `stored` \| `pending` \| `too_large` | `status: PartStatus` |

`storage_path` n'est **jamais** exposé par l'API (seulement au Dashboard). Le contenu des pièces n'est pas téléchargeable par l'API.

#### 4.4 Mail complet (`GET /v1/messages/{id}`, `200`) = résumé + :

| Champ | Type | Null ? | SDK (`Message`) |
|---|---|---|---|
| `text` | string | oui | `text: string \| null` |
| `html` | string | oui | `html: string \| null` |
| `headers` | objet `{ nom: [valeurs…] }` | non, `{}` si inconnus | `headers: Record<string, string[]>` |

#### 4.5 Autres réponses

| Route | Corps `200` | SDK |
|---|---|---|
| `DELETE /v1/messages/{id}` | `{"id":"<id>","deleted":true}` | `DeleteMessageResult { id, deleted: true }` |
| `GET /v1/addresses` | `{"count":N,"addresses":[{"address":"…","messages":K,"pattern":false\|true}]}` | `AddressInfo[] { address, messageCount, isPattern }` |
| `DELETE /v1/addresses` | `{"address":"<normalisée>","deleted":N}` | `DeleteAddressMessagesResult { address, deletedCount }` |

#### 4.6 Corps d'erreur (texte exact)

| Code | Corps |
|---|---|
| 400 | `{"error":"« limit » doit être compris entre 1 et 25"}` (la borne vient de `MAX_LIMIT`) |
| 400 | `{"error":"utilisez « offset » ou « page », pas les deux"}` |
| 400 | `{"error":"« page » doit être un entier à partir de 1"}` |
| 400 | `{"error":"« offset » doit être un entier positif"}` |
| 400 | `{"error":"« address » est vide"}` |
| 400 | `{"error":"« address » : motif « <m> » invalide (un seul joker « * », avant le @)"}` |
| 400 | `{"error":"« since » doit être une date ISO 8601 avec fuseau, par exemple 2026-11-09T14:03:00Z"}` |
| 400 | `{"error":"« wait » doit être un nombre de secondes entre 1 et 60"}` |
| 400 | `{"error":"paramètre « address » obligatoire"}` (DELETE /v1/addresses) |
| 401 | `{"error":"Unauthorized"}` + `WWW-Authenticate: Bearer` |
| 403 | `{"error":"l'adresse « <a> » n'est pas associée à ce jeton"}` |
| 403 | `{"error":"le motif « <m> » n'est pas associé à ce jeton"}` |
| 403 | `{"error":"Forbidden"}` (jeton du relais hors IP autorisées) |
| 403 | `{"error":"HTTPS obligatoire : renvoyez la requête en https://"}` |
| 404 | `{"error":"mail inconnu"}` |
| 404/405/500 | `{"message":"404 Not Found"}` / `{"message":"405 Method Not Allowed"}` / `{"message":"500 Internal Server Error"}` |
| 429 | `{"error":"trop de requêtes : <limite> toutes les 2 minutes au plus pour un jeton, réessayez dans <n> s"}` |
| 500 | `{"error":"Erreur de configuration du serveur"}` (config invalide) |

### 5. Journal (`var/log/api.log`)

- `[api-auth] jeton absent : GET /v1/messages`, `[api-auth] jeton invalide : …`
- `[api-auth] jeton du relais refusé depuis « IP » : GET /v1/messages`
- `[api-auth] jeton n° 12 limité (120 requêtes toutes les 2 minutes) : GET /v1/messages`
- `[delete] fichiers de <id> pas tous effacés`
- Jamais la valeur d'un jeton.

### 6. Tables et colonnes utilisées

| Table | Colonnes utilisées par ce sous-système |
|---|---|
| `mailpit_tokens` | `id`, `name` (≤ 255), `token_hash` (CHAR 64, unique), `token_hint` (≤ 16, 12 utilisés), `created_at`, `last_used_at`, `rate_remaining` (INT NULL : NULL = seau plein), `list_id` (NOT NULL, FK CASCADE), `created_by` (NOT NULL, FK CASCADE) |
| `mailpit_token_refill` | ligne unique `id=1`, `refilled_at` DATETIME(6) (heure MySQL, UTC) |
| `mailpit_list_addresses` | `list_id`, `address` (≤ 320, adresse ou motif en minuscules), PK (`list_id`, `address`) ; 255 entrées max par liste (Dashboard) |
| `mailpit_messages` | `id` (PK, ordre d'arrivée), `mailpit_id` (unique), `message_id`, `from_name`, `from_address`, `to_addresses`, `cc_addresses`, `bcc_addresses`, `reply_to` (JSON), `subject`, `snippet`, `text_body`, `html_body` (MEDIUMTEXT), `headers` (JSON), `return_path`, `message_date`, `tags` (JSON), `size`, `attachments`, `smtp_username`, `mailpit_label`, `created_at` (index), `received_at`, `completed_at` (index), `truncated` |
| `mailpit_message_recipients` | `message_id`, `address` (minuscules, ≤ 320), PK (`message_id`, `address`), index (`address`, `message_id`), collation `utf8mb4_0900_ai_ci` |
| `mailpit_parts` | `message_id`, `part_id`, `kind`, `file_name`, `content_type`, `content_id`, `size`, `status`, `storage_path` (non exposé) |
| (Dashboard) `mailpit_lists`, `mailpit_teams`, `mailpit_team_members`, `mailpit_organization_members`, `mailpit_users` | pour `deleteWhereCreatorLostAccess` et `ScopeResolver` |

Fichiers : `var/messages/<id>/part-<PartID>` effacés par les suppressions.

### 7. Contrat public du SDK (API TypeScript)

| Méthode | Route(s) | Renvoie | Erreurs typiques |
|---|---|---|---|
| `new AmnesicMailClient({ baseUrl, token, timeout?, maxRetries?, retryDelay?, fetch? })` | — | client (`baseUrl` normalisée en lecture seule) | `TypeError`, `RangeError` |
| `listMessages(opts?)` | `GET /v1/messages` | `MessageList` | `BadRequestError`, `PermissionDeniedError`, `AuthenticationError`, `ApiError(429)` |
| `iterateMessages(opts?)` | `GET /v1/messages` × n | `AsyncGenerator<MessageSummary>` | idem |
| `getMessage(id, {signal}?)` | `GET /v1/messages/{id}` | `Message` | `NotFoundError` |
| `deleteMessage(id, {signal}?)` | `DELETE /v1/messages/{id}` | `{ id, deleted: true }` | `NotFoundError` (premier essai) |
| `listAddresses({signal}?)` | `GET /v1/addresses` | `AddressInfo[]` | — |
| `deleteAddressMessages(address, {signal}?)` | `DELETE /v1/addresses?address=` | `{ address, deletedCount }` | `TypeError`, `PermissionDeniedError`, `BadRequestError` |
| `checkpoint({address?, signal?})` | `GET /v1/messages?limit=1` | `Date \| null` | — |
| `waitForMessage(opts?)` | `GET /v1/messages?wait=…` (+ pages), puis `GET /v1/messages/{id}` | `Message` | `WaitTimeoutError`, `RangeError`, `TypeError` |

---

## Configuration et valeurs par défaut

### API (PHP)

| Clé / constante | Défaut | Rôle | Source |
|---|---|---|---|
| `tokens.rate_limit` | `120` | taille du seau par jeton ; `0` = sans limite ; entier ≥ 0 obligatoire | `config.example.php`, `Settings::tokenRateLimit()` |
| `TokenRepository::REFILL_PERIOD` | `120` s | période de recharge globale (non réglable) | `TokenRepository` |
| `TokenRepository::PREFIX` | `mpt_` | préfixe des jetons | `TokenRepository` |
| longueur aléatoire | 24 octets → 48 hex | jeton de 52 caractères | `TokenRepository::create()` |
| indice | 12 caractères | `token_hint` | idem |
| longueur max présentée | 128 | refus sans requête au-delà | `authenticate()` |
| `last_used_at` | 1 écriture / minute au plus | | `authenticate()` |
| `ListMessagesAction::DEFAULT_LIMIT` | 5 | | |
| `ListMessagesAction::MAX_LIMIT` | 25 | | |
| `ListMessagesAction::MAX_WAIT` | 60 s | | |
| `ListMessagesAction::POLL_INTERVAL` | 1,0 s | vérification pendant `wait` | |
| `ListMessagesAction::TIME_LIMIT_MARGIN` | 30 s | marge `set_time_limit` | |
| bornes de `since` | années UTC 1000..9998 | | `ListMessagesAction::date()` |
| `Message::ID_PATTERN` | `/^[A-Za-z0-9_-]{1,64}$/` | IDs acceptés | `Message.php` |
| `Address::MAX_LENGTH` | 320 octets | | `Address.php` |
| `AddressPattern::MAX_WILDCARDS` | 1 | | |
| `AddressPattern::LIKE_ESCAPE` | `!` | | |
| paquets de suppression | 500 ids par `DELETE` | `deleteByRecipients()` | |
| `webhook.token` | obligatoire, ≥ 32 car. | jeton du relais (aussi lecture) | `Settings` |
| `webhook.allowed_ips` | — | IP du relais (lecture avec son jeton) | `Settings` |
| `proxy.trusted_proxies`, `proxy.header` | `[]`, `X-Forwarded-For` | IP client et protocole derrière un proxy | `Settings` |
| `force_https` | `true` | 301/403/HSTS | `Settings` |
| `base_path` | `''` | préfixe d'URL (le SDK l'accepte dans `baseUrl`) | `Settings` |
| `debug` | `false` | détail des erreurs 500 | `Settings` |
| `TeamRepository::MAX_LIST_ADDRESSES` | 255 | entrées par liste (Dashboard) | `TeamRepository` |

### SDK

| Constante / option | Défaut | Bornes |
|---|---|---|
| `timeout` (client) | 30 000 ms | nombre fini ≥ 1 |
| `maxRetries` | 2 | entier ≥ 0 |
| `retryDelay` | 500 ms | nombre fini ≥ 0 |
| `MAX_BACKOFF` | 8 000 ms | interne |
| `MAX_RETRY_AFTER` | 120 000 ms | interne (plafond de `Retry-After`) |
| `RETRYABLE_STATUSES` | 408, 429, 500, 502, 503, 504 | interne |
| `MAX_PAGE_SIZE` (exporté) | 25 | |
| `MAX_WAIT_SECONDS` (exporté) | 60 | |
| `MIN_POLL_INTERVAL` (exporté) | 1 000 ms | |
| `waitForMessage.timeout` | 60 000 ms | ≥ 0 |
| `waitForMessage.pollInterval` | 1 000 ms | ≥ 1 000 (`RangeError` « pollInterval doit être un nombre supérieur ou égal à 1000 (millisecondes) ») |
| `iterateMessages.pageSize` | 25 | non validé localement |
| `VERSION` | `0.1.0` | = `package.json` |
| Node | ≥ 22 | `fetch`, `AbortSignal.any`, `Array.prototype.toReversed` |

---

## Tests existants

Ils forment la base naturelle des tests de non-régression V2 (à traduire en ExUnit pour l'API ; ceux du SDK peuvent
tourner **contre la vraie API V2** si l'on remplace la fausse API par un serveur de test).

### API — PHPUnit (`api/tests`, MySQL de test, CI PHP 8.5 + MySQL 8.4 avec `--fail-on-skipped`)

| Fichier | Nb | Ce qui est couvert |
|---|---|---|
| `tests/Http/DeveloperRoutesTest.php` | 20 | Liste limitée à la portée (3 mails sur 4, ordre `a2, ab, a1`, `limit` 5 par défaut, `offset`/`page`), résumés sans `text`/`html`/`headers`/`storage_path` ; mail complet = résumé + corps + en-têtes (égalité stricte des champs communs), aucun chemin de fichier ; `headers` `{}` et `html` `null` ; 404 identique pour hors portée, inconnu, ID invalide (`id.invalide`, 65 car.), jeton vide, `/v1/messages/` ; Bcc seul visible ; pagination (`limit=2&page=2`, `limit=1&offset=1` → `page 2`) ; filtre `address` normalisé (` ALICE@test.fr`), adresse de la liste sans mail (total 0), 403 avec message exact ; paramètres invalides (`limit=0/26/abc`, `page=0`, `offset=-1`, `offset=1&page=2`, `address=`) ; jeton vide ; 401 + `WWW-Authenticate` sur les 5 routes ; **429** sur les 5 routes + `wait` (`Retry-After: 45`, message exact, rien supprimé, rien pris), autres jetons et relais non limités, 401 prioritaire, recharge à 120 s de tous les seaux ; limite réglée à 6 puis 0 ; jeton du relais (tout, filtre, mail complet, 404, 403 `Forbidden` hors IP, 401 sur `/v1/addresses` et `DELETE`) ; motifs (liste, adresse couverte, motif tel quel, `**`, 403 plus étroit/plus large/absent, 400 motif invalide et multi-jokers, relais sur motif quelconque) ; lecture/suppression par motif et fichiers effacés ; ancien motif multi-jokers ; `GET /v1/addresses` avec motif ; `DELETE /v1/addresses` par adresse couverte, par motif (normalisé), 403, 400 `*@*` ; `DELETE /v1/messages` (404, 200, fichiers, double suppression, mail partagé) ; `DELETE /v1/addresses` (3 supprimés, adresse gardée dans la liste, 0, 403, 400 message exact). |
| `tests/Http/WaitForMessageTest.php` | 14 | `wait` avec fausse horloge : retour à l'échéance (`waited_ms 3000`, pauses `[1,1,1]`, réponse exacte), retour anticipé à la vérification suivante, mail d'une autre adresse ignoré, mail incomplet ignoré jusqu'à sa dernière pièce, mails incomplets exclus de la réponse avec `wait` seulement, retour immédiat si déjà présent, client parti, relais qui attend n'importe quelle adresse, 403 sans attente, jeton vide sans attente, `since` strict à la ms (nanosecondes, fuseau, `+` non encodé), 13 cas de paramètres invalides avec messages exacts, paramètres vides = absents, adresse neuve couverte par un motif, **vraie horloge** (attente réelle d'1 s, `waited_ms` ∈ [1000, 1500)). |
| `tests/Unit/Action/Api/ListMessagesActionTest.php` | 3 (dont 2 à jeux de données : 7 dates valides, 11 invalides) | Parseur `since` (UTC, minuscules, sans secondes, ms, ns + fuseau, fuseau sans `:`, `+` devenu espace ; refus : texte, date seule, sans fuseau, 30 février, mois 13, `24:00`, timestamp, espaces autour, < an 1000, > 9998 en UTC, tableau) ; `timeLimit()`. |
| `tests/Unit/Auth/ApiScopeTest.php` | 5 | Jeton (adresses, comparaison stricte, `Alice@` refusé car non normalisé), jeton vide, motifs (`allows`, domaine piégé `…evil.com`, `allowsPattern` exact), relais. |
| `tests/Unit/Auth/MailScopeTest.php` | 3 | `all`, séparation adresses/motifs avec dédoublonnage, portée vide. |
| `tests/Unit/Mailpit/AddressPatternTest.php` | 5 (17 cas `parse`, 17 cas `matches`) | `isPattern`, `normalize`, `parse`, `matches`, `toLike` (échappements). |
| `tests/Unit/Http/SystemWaitClockTest.php` | 3 | pause réelle, pause nulle/négative, `clientGone` faux en CLI. |
| `tests/Unit/Middleware/TokenAuthMiddlewareTest.php` | 3 (11 + 10 cas) | Lecture du Bearer (casse, espaces, `HTTP_AUTHORIZATION`, `REDIRECT_…`, priorité, `Basic`, vide, espace interne), jeton du relais refusé dans l'URL et log sans valeur. |
| `tests/Integration/TokenRepositoryTest.php` | 21 | Format `mpt_[0-9a-f]{48}`, empreinte seule, indice ; `authenticate` (suffixe, inconnu, sans préfixe, trop long) ; `last_used_at` ≤ 1/min ; `find`/`forList` (ordre, nom coupé à 255, créateur) ; `scope` (tri, suit la liste) ; `delete` ; colonnes et FK obligatoires, table `mailpit_token_addresses` absente ; **jeton qui suit son créateur** (retrait d'équipe, d'organisation, rétrogradation admin d'organisation, super admin rétrogradé, compte supprimé, `deleteWhereCreatorLostAccess` ciblé) ; **seau** : 120 puis refus, `Retry-After` 120/30/1 (arrondi au-dessus), refus qui ne prennent rien, recharge à 10:02 ; recharge commune, une par période, pas de report ; période qui redémarre après une pause ; horloge qui recule ; horloge MySQL par défaut (115–120) ; limite 10 et limite abaissée sur seau entamé ; 0 = rien écrit ; jeton inconnu non limité. |
| `tests/Integration/ScopeResolverTest.php` | 7 | Portée de chaque rôle (super admin, compte vide, admin d'organisation, manager, membre abonné, abonnement hors équipe, cumul d'organisations). |
| `tests/Integration/MessageRepositoryTest.php` | 29 (≈ 12 pour ce sous-système) | `list` (tri par `created_at`, résumés, filtre d'adresse, `oldestFirst`, vide), `since`/`completeOnly`/`exists` (strict à la ms, autre fuseau), `exists` sur une **autre connexion** (pas d'instantané transactionnel), `countByAddress`, `delete` avec portée, `deleteByAddress`, motifs (`list`/`exists`/`find`/`delete`, mail compté une fois), `within`, **motifs exacts** (`_`, `%`, `!` littéraux, `ö` ≠ `o`), `countByPattern`, `deleteByPattern`, `find` avec portée et Bcc. |
| `tests/Http/ErrorResponsesTest.php` (partiel) | 2 utiles | Erreurs API toujours JSON (`mail inconnu`, 404 Slim avec `message`, 405 + `Allow`), 500 JSON sans détail SQL. |

Outils de test notables : `FakeWaitClock` (pauses instantanées + rappel `onSleep(n)` pour injecter un mail pendant
l'attente), `AppTestCase::request()` (HTTPS simulé, IP `RELAY_IP` / `OTHER_IP`), `createListToken()` (organisation +
équipe + liste + jeton de test).

### SDK — Vitest (`sdk/tests`, CI Node 22 et 24)

| Fichier | Nb | Ce qui est couvert |
|---|---|---|
| `tests/client.test.ts` | 34 | Construction (normalisation `baseUrl` avec `base_path`, `URL`, http refusé sauf localhost/127.0.0.1/[::1]/*.localhost, identifiants, paramètres, jeton manquant/avec espace, `trim`, options numériques, jeton invisible, `globalThis.fetch` relu) ; en-têtes et `redirect: manual` ; filtres et `Date` → ISO UTC ; encodage du `+` ; `Date` invalide ; conversion complète d'une réponse (tous les champs, dates, ms conservée) ; `from`/`date` null ; `waited_ms` ; `getMessage` (chemin, ID encodé `..%2Faddresses`, ID vide, `NotFoundError` détaillée) ; erreurs 401 (message fixe, sans jeton), 403 (message API), 403 `Forbidden` (explication relais), 400, 405 Slim (`message`), page HTML de proxy, 301 non suivie, 200 non JSON ; suppressions, `listAddresses` (avec et sans `pattern`), `deleteAddressMessages` (+ adresse obligatoire) ; `VERSION` = `package.json`. |
| `tests/wait.test.ts` | 25 | `checkpoint` (null, plus récent, compte un incomplet) ; `waitForMessage` (mail arrivant après `since`, `wait=60` + `since` + `address` transmis, adresse neuve sous motif, sans `since`, plus ancien puis suivant via `createdAt`, incomplet ignoré, filtre 1 vérif/s avec horodatages exacts `[0,1000,2000,3000]`, `pollInterval` 2 s, filtre async, > 25 mails lus depuis la fin, mail supprimé entre liste et lecture, `WaitTimeoutError` + message exact, message avec mails écartés, `timeout: 0` sans `wait`, > 60 s enchaîné `['60','60']`, `wait` arrondi au-dessus (`3` pour 2,5 s), jeton sans adresse `['4','3','2','1',null]`, minuteur qui sonne tôt, annulation, validation des options) ; `iterateMessages` (3 pages `0/25/50`, filtres + `pageSize`, pas de doublon si arrivée pendant le parcours, une seule requête si vide). |
| `tests/retry.test.ts` | 16 | Relance réseau, 429/500/502/503/504, `ConnectionError` + cause + message, dernière erreur HTTP (`attempts`), `maxRetries: 0`, jamais les autres 4xx (400, 401, 403, 404, 405, 413, 422), `Retry-After: 0`, **`Retry-After` 90 s respecté puis 600 s ramené à 120 s**, `deleteMessage` 404 après relance = succès, `getMessage` 404 après relance = erreur ; `RequestTimeoutError` sans relance, délai + attente `wait`, annulation (pendant la requête, déjà annulé, pendant la pause) ; `parseRetryAfter`. **408 n'est pas testé.** |
| `tests/extract.test.ts` | 16 | `extractCode`, `extractLinks`, `extractLink`, `htmlToText`. |
| `tests/support/fake-api.ts` | — | Fausse API en mémoire qui « reproduit » les routes : portée, motifs (`*` → `.*`), tri `created_at` puis ordre d'arrivée, `limit` 1..25, `offset`/`page`, `since` strict, `wait` sur mails complets avec `waited_ms`, 401/403/404/400. **Écarts avec la vraie API** : pas de 429 ni de `Retry-After`, pas de validation de motif (400), `since` validé par une regex simplifiée + `Date.parse`, entiers parsés par `Number()`, pas de normalisation `**`, `DELETE /v1/addresses` sur motif accepté via `covers`, pas de 404 sur ID invalide, comparaison en minuscules ASCII/Unicode JS. |

### Recettes manuelles

`docs/mailpit/08-tests-relay-api.md` : appels `curl` avec le jeton du relais (`GET /v1/messages`, `GET /v1/messages/{id}`,
`wait`/`since` avec `--max-time 70`, IPv4 vs IPv6 → 403). À réécrire pour Postfix.

---

## Impacts V2 (Postfix / Elixir / Phoenix)

### Ce qui change

1. **Champs issus de Mailpit** (tableau 4.2) : `id` (ID Mailpit aléatoire 22 car.), `message_id`, `snippet`, `tags`,
   `size`, `attachments`, `username`, `label`, `return_path`, `created_at` sont aujourd'hui fournis par Mailpit au relais.
   Avec Postfix, le relais Elixir (ou l'API) devra **parser le MIME** et **produire ces valeurs** : générer un ID
   compatible `[A-Za-z0-9_-]{1,64}` (le Queue-ID Postfix n'est pas unique dans la durée), calculer un `snippet`
   (règle Mailpit : 200 octets du début du texte, puis `...`), décider de `tags` (`[]` ? en-tête `X-Tags` ?), reconstituer les
   **Bcc** depuis l'enveloppe (`RCPT TO`, non présents dans les en-têtes) — essentiel : un jeton voit un mail reçu en Bcc
   seul (SHOW-04), et définir `created_at` (heure d'arrivée dans Postfix ? dans le relais ?) qui est la référence de
   `since` et du tri.
2. **`complete` et `parts.status`** : si le relais Elixir envoie le mail et ses pièces d'un seul tenant (ou écrit
   directement), l'état « incomplet » devient transitoire ou disparaît. Le champ doit rester (le SDK ignore
   `complete: false`) et `wait` doit continuer à n'attendre que des mails complets.
3. **`truncated`** : la troncature par le relais existe à cause des limites d'OVH (`post_max_size`, 16 Mo MySQL). Sans
   ces limites, le champ restera probablement toujours `false`, mais doit rester dans le JSON.
4. **Suppression** : « le mail reste dans Mailpit » n'est plus vrai. La copie de l'API devient la seule (sauf si Postfix
   garde une Maildir) : la documentation (API, Dashboard, SDK README) doit le dire.
5. **Hébergement** : Phoenix ne tourne pas sur OVH Perso. HTTPS, proxy inverse, IP client, `trusted_proxies` et filtre IP
   du relais sont à revoir (voir « Difficile »). Le `base_path` et l'URL publique (`https://api.amnesic.dev`) doivent rester
   stables si l'on veut que les `baseUrl` des utilisateurs du SDK continuent de fonctionner.
6. **Stockage** : si la V2 passe à PostgreSQL, collations (`utf8mb4_bin` pour les motifs, `ai_ci` pour les adresses),
   `LIKE … ESCAPE`, `DATETIME(6)`, colonnes JSON (ordre des clés), `INSERT … ON DUPLICATE KEY` sont à transposer.

### Ce qui devient plus simple

- **Attente (`wait`)** : un processus Elixir par requête est peu coûteux ; plus de `set_time_limit`, plus de limite de
  processus PHP OVH, plus de connexion MySQL monopolisée. On peut remplacer le polling par seconde par une notification
  (Phoenix.PubSub « mail X complété ») suivie d'une revérification des filtres, avec un repli périodique. Le SDK ne
  dépend pas de la granularité d'une seconde (il lit seulement `waited_ms` facultativement).
- **Limite de requêtes** : sur un seul nœud, un état en ETS/GenServer remplace les transactions MySQL et la ligne
  `mailpit_token_refill` (en gardant la sémantique RATE-01..10). Perdre l'état au redémarrage = seaux pleins : acceptable.
- **En-tête `Authorization`** : plus de recopie par `.htaccess` (AUTH-02 obsolète).
- **Configuration** : validation au démarrage (release) plutôt que `500` à chaque requête.
- **Relais et API dans le même langage** : partage possible des modules de parsing, de normalisation d'adresse et de
  motifs (`AddressPattern`) entre relais, API et Dashboard.

### Ce qui devient difficile

- **Reproduire les validations PHP à l'identique** :
  - `FILTER_VALIDATE_EMAIL` + `FILTER_FLAG_EMAIL_UNICODE` pour valider les motifs (PAT-03) : pas d'équivalent Elixir ;
    il faut une regex équivalente et reprendre la table `AddressPatternTest::parseCases`.
  - Le parseur `since` (SINCE-01..03) : `DateTime.from_iso8601/1` d'Elixir refuse ou accepte d'autres formes (heure sans
    secondes, `t`/`z` minuscules, décalage `+0100` sans deux-points, espace à la place du `+`, nanosecondes, bornes
    1000..9998). Écrire un parseur dédié, testé avec la table de `ListMessagesActionTest`.
  - `ctype_digit` ≤ 9 caractères (LIST-04) : `Integer.parse/1` accepte `+5`, `-1`, `5abc` (avec reste) → à encadrer.
  - `mb_strtolower`/`trim` (PAT-02) : `String.downcase/1` et `String.trim/1` (espaces Unicode) diffèrent sur des cas rares.
- **Comportements par défaut de Phoenix/Plug** :
  - Barre oblique finale : Plug ignore les segments vides, donc `GET /v1/messages/` correspondrait à la **liste** au lieu
    d'un `404` (test V1 « sans ID »).
  - Pas de `405 Method Not Allowed` natif (Phoenix renvoie 404 via `NoRouteError`) ; il faut un plug ou des routes
    attrape-tout pour garder `405` + `Allow`.
  - Format d'erreur par défaut `{"errors":{"detail":"Not Found"}}` : `ErrorJSON` à personnaliser pour garder
    `{"message":"404 Not Found"}` et surtout `{"error":"…"}` (le SDK lit `error` puis `message`).
  - Ordre des clés JSON : PHP garde l'ordre d'insertion, Jason non (sauf `Jason.OrderedObject`). Sans effet sur le SDK, mais
    les tests V1 comparent des tableaux ordonnés ; décider si l'ordre fait partie du contrat.
  - `headers` vide doit rester `{}` (map vide en Elixir : OK) ; `from` `null` si nom et adresse vides.
- **Long polling et délais d'inactivité** : Cowboy (`idle_timeout` 60 s par défaut), Bandit (`read_timeout`) et le proxy
  inverse (nginx `proxy_read_timeout` 60 s par défaut) couperaient un `wait=60` (plus le temps de la requête finale).
  Configurer au moins ~90 s partout. Le SDK donne lui-même `timeout + wait` à chaque requête (30 s + 60 s).
- **Pool Ecto** : ne pas garder une connexion pendant 60 s par attente (pool de 10 par défaut) ; chaque vérification doit
  emprunter et rendre la connexion, ou passer par PubSub.
- **Détection du client parti** (WAIT-05) : pas plus simple qu'en PHP avec Cowboy/Bandit ; décider si l'on s'en passe.
- **Limite de requêtes multi-nœuds** : si plusieurs nœuds Phoenix servent l'API, un état ETS local ne suffit plus ;
  retour à une table SQL atomique ou à un registre distribué, en gardant la recharge globale et `Retry-After` ≤ 120.
- **Migration des données** : empreintes SHA-256 des jetons (sinon toutes les CI des utilisateurs reçoivent `401`),
  listes et motifs (y compris anciens motifs multi-jokers), mails existants et leurs IDs Mailpit (le SDK et les
  scripts conservent parfois des `id`).
- **Compatibilité du SDK publié** : tout renommage de champ, changement de type (`size` en chaîne, dates sans ms, `null`
  au lieu de `[]`…), de code HTTP ou de clé d'erreur casse la 0.1.0. Si un changement est nécessaire, publier une 0.2.0 /
  1.0.0 et garder l'ancien contrat sur `/v1` (ou introduire `/v2`).
- **Documentation embarquée du Dashboard** : `templates/docs-api.php`, `docs-attendre.php`, `docs-jetons.php`,
  `docs-sdk.php` redisent le contrat (codes, exemples `curl` à l'URL de l'instance en `https://`, limite de requêtes de
  l'instance) : à porter en templates Phoenix (HEEx) et à garder synchronisés.

---

## Risques et questions ouvertes

1. **Collation des adresses exactes (comportement non documenté)** : `address IN (…)` sur
   `mailpit_message_recipients.address` utilise `utf8mb4_0900_ai_ci`, donc **insensible aux accents** (et `ß` = `ss`) ;
   un jeton dont la liste contient `alice@test.fr` voit sans doute aussi les mails reçus par `alicé@test.fr`, alors que
   `ApiScope::allows('alicé@test.fr')` est faux (403 si on le demande explicitement) et que les motifs, eux, sont
   comparés octet par octet. Aucun test ne couvre ce cas. Faut-il reproduire (risque de fuite entre adresses voisines)
   ou corriger en V2 (comparaison binaire partout) ? Même question pour `countByAddress` (regroupement `GROUP BY` sous
   cette collation).
2. **ID des mails sans Mailpit** : quel format (aléatoire base62 de 22 caractères comme Mailpit, ULID, UUID sans tirets) ?
   Doit respecter `[A-Za-z0-9_-]{1,64}`. Que deviennent les IDs des mails migrés ?
3. **`created_at` avec Postfix** : heure d'acceptation par Postfix (horodatage du `Received:` ajouté par Postfix ?), ou
   heure de lecture par le relais ? Elle conditionne `since`, le tri, `checkpoint()` et la rétention (7 jours).
4. **`snippet`** : quel algorithme (longueur, espaces, texte seul ou HTML converti) ? Le SDK s'en sert en repli pour
   `extractCode` sur un résumé, et la doc dit qu'il « suffit parfois pour lire un code court ».
5. **`tags`, `username`, `label`, `attachments`, `size`** : sources V2 à définir ; valeurs par défaut acceptables
   (`[]`, `null`) sans casser le SDK.
6. **Bcc** : comment le relais Elixir obtient-il les destinataires d'enveloppe depuis Postfix (pipe `transport` avec
   `${recipient}`, milter, LMTP, lecture de Maildir avec `X-Original-To`/`Delivered-To`) ? Sans eux, un mail envoyé en
   Bcc à une adresse de test devient invisible pour le jeton.
7. **Jeton du relais en lecture** (AUTH-08) : à garder ? Le relais Elixir en a-t-il encore besoin, ou seulement les
   recettes manuelles ? Sinon, le retirer simplifie l'authentification (mais c'est un changement de contrat documenté).
8. **Granularité de `wait`** : garder « une vérification par seconde » (comportement documenté : « dès la vérification
   suivante ») ou passer à un retour immédiat par notification ? Les deux sont compatibles avec le SDK ; la doc et les
   tests (`waited_ms` multiples de 1000 avec fausse horloge) seront à ajuster.
9. **Limite de requêtes** : garder la recharge globale « tous les seaux ensemble, toutes les 2 min, période relancée par
   la première requête après expiration » (simple mais en rafales) ou passer à un vrai seau à jetons par jeton ? Le SDK
   tolère les deux tant que `429` + `Retry-After` ≤ 120 s sont respectés. Où stocker l'état si plusieurs nœuds ?
10. **Ordre « 429 avant 400 »** et consommation du seau par les requêtes invalides : à conserver ?
11. **Barre oblique finale / 405 / HEAD / OPTIONS** sous Phoenix : quels comportements garder exactement ? (V1 : `/v1/messages/`
    → 404, `PUT` → 405 + `Allow`, `OPTIONS` → 200 sans CORS.)
12. **CORS** : la V1 n'en a pas (pas d'appel depuis un navigateur d'une autre origine). Faut-il l'ouvrir en V2 (tests
    Playwright exécutés côté navigateur) ? Si oui, attention à ne jamais exposer le jeton.
13. **Contrat JSON figé** : faut-il garder l'ordre des clés et les textes d'erreur exacts en français ? Le SDK affiche
    `apiMessage` à l'utilisateur ; les tests V1 les comparent mot pour mot.
14. **Évolutions possibles du SDK en V2** (nouvelle version) : classe `RateLimitError` pour le 429 final, téléchargement
    des pièces jointes si l'API V2 l'offre, description sans « Mailpit », lien de dépôt. Toute rupture → version majeure.
15. **Fausse API du SDK** (`tests/support/fake-api.ts`) : ses écarts (pas de 429, pas de 400 sur motif, parseurs
    simplifiés) laissent des trous ; envisager un jeu de tests de contrat commun (mêmes cas joués contre l'API Phoenix
    et contre la fausse API), ou des tests d'intégration du SDK contre l'API V2 en CI.
16. **Relance du `deleteMessage` sur 404** : le SDK suppose qu'un 404 après relance signifie « déjà supprimé ». Si la V2
    change la sémantique (par ex. 404 sur un mail encore incomplet), cette hypothèse doit rester vraie.
17. **`iterateMessages`/`#oldestFirst` et la limite** : avec un `filter` et plus de 25 mails après `since`, chaque
    vérification coûte 1 + ⌈total/25⌉ requêtes, ce qui peut épuiser 120 requêtes en 2 min ; une route ou un paramètre
    d'ordre croissant (`sort=asc`, qui existe déjà dans le Dashboard) éviterait la lecture « depuis la fin » — nouvelle
    fonctionnalité optionnelle à étudier (ne pas casser le comportement actuel).
18. **Courses dans `#oldestFirst`** : entre la 1re requête et les pages lues depuis la fin, un nouveau mail décale les
    `offset` ; le risque (un mail sauté ou relu) est faible mais réel. À garder en tête si l'API V2 change le tri.
19. **Données héritées** : vérifier en base la présence de motifs multi-jokers (PAT-07), de mails sans corps (`text`/`html`
    `null`, ancien webhook direct), de jetons dont `rate_remaining` est renseigné (sans importance), avant de décider ce
    que la migration conserve.
20. **Horloge de référence** : la V1 utilise l'horloge MySQL pour la limite et celle du serveur Mailpit pour `since`. En V2,
    s'assurer que l'hôte Postfix, le relais et l'API sont synchronisés (NTP), sinon `since` peut faire manquer un mail
    (cas déjà documenté côté client).
