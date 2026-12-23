# Inventaire V1 : API, partie INGESTION et socle technique

> Document de travail pour la roadmap V2 (Postfix à la place de Mailpit, API Elixir/Phoenix, relais Elixir).
> Périmètre : ce que l'API PHP 8.5 / Slim 4.15.3 / MySQL 8.4 fait pour **recevoir** les mails du relais
> (`POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}`, `POST /v1/health`), et tout le **socle**
> partagé (démarrage, configuration, HTTPS, IP client et proxys, authentification du relais, erreurs,
> stockage des fichiers, rétention et nettoyage, logs, hébergement OVH, `bin/cleanup.php`).
> Hors périmètre (autres inventaires) : routes développeurs (sauf l'accès du jeton du relais en lecture),
> Dashboard, organisations/équipes/listes, jetons développeurs, limite de requêtes.
>
> Sources lues : `api/README.md` (sections demandées), `api/config.example.php`, `api/composer.json`,
> `api/phpunit.xml.dist`, `api/.htaccess`, `api/public/.htaccess`, `api/var/.htaccess`, `api/.ovhconfig`,
> `api/public/index.php`, `api/bin/cleanup.php`, `api/src/Kernel.php`, `api/src/Settings.php`,
> `api/src/Action/{CreateMessageAction,UploadPartAction,HealthAction}.php`, `api/src/Middleware/*`
> (hors `DashboardMiddleware`), `api/src/Http/*`, `api/src/Mailpit/*`, `api/src/Persistence/{FileStore,
> Maintenance,MaintenanceReport,HealthRepository,Database}.php`, la partie ingestion de
> `api/src/Persistence/MessageRepository.php` (`save`, `findPart`, `markPartStored`, `prune`,
> `deleteReceivedBefore`, `storedPaths`, `completion`, `refreshCompletion`, `saveRecipients`),
> `api/src/Log/*`, `api/sql/schema.sql` (tables `mailpit_messages`, `mailpit_parts`,
> `mailpit_message_recipients`, `mailpit_health_pings`), les tests correspondants, et pour recouper le
> contrat : `relay/src/ApiClient.php`, `relay/src/MessageTruncator.php` (constantes), `.github/workflows/tests.yml`.

---

## Résumé

L'API V1 est le **seul stockage durable** des mails capturés : le relais lit chaque mail dans Mailpit et le
pousse en deux temps, (1) un JSON du mail (résumé Mailpit + corps texte/HTML + en-têtes + description des
pièces), puis (2) une requête binaire par pièce jointe ou image intégrée, vérifiée par SHA-256. L'API répond
à chaque étape avec l'état d'avancement (`complete`, `missing`, `too_large`) ; le relais ne considère un mail
livré qu'à `"complete": true`. L'enregistrement est **idempotent** (clé : l'ID Mailpit) avec des règles fines
de fusion (un résumé seul ne remplace rien, une version tronquée ne remplace jamais une version complète,
une version complète remplace toujours une tronquée). Un protocole de **troncature** est négocié par `413`
+ `max_body_size`. Le relais envoie aussi un **ping de santé** toutes les 30 s (`POST /v1/health`) qui
alimente la page Statut et sert de **déclencheur au nettoyage** (pas de cron sur l'hébergement mutualisé).

Le socle est fortement marqué par l'hébergement **OVH Perso** (Apache + PHP-FPM mutualisé, FTP, pas de
cron fiable, pas de logrotate) : double garde HTTPS (`.htaccess` + middleware), détection HTTPS par le port
443, recopie de l'en-tête `Authorization`, détection d'un corps vidé par `post_max_size`, rotation maison du
log, nettoyage piggy-back sur les requêtes du relais, verrous par `flock`. La sécurité repose sur : HTTPS
obligatoire (301 GET/HEAD, 403 sinon, sans lire le corps, HSTS 1 an), filtre IP (403) **avant** le jeton
(401), jeton uniquement dans `Authorization: Bearer` (jamais `?token=`, avec avertissement sans la valeur),
comparaisons en temps constant, proxys de confiance explicites, ID et PartID validés par regex (ils servent
de noms de fichiers).

En V2, l'essentiel du **contrat HTTP d'ingestion** et des **règles métier** (idempotence, fusion tronqué/
complet, complétude, rétention 7 j / 4096 mails, orphelins 1 h, pings 48 h) est à préserver ; tout ce qui
compense les limites d'OVH devient obsolète ou se simplifie (Logger avec rotation, GenServer de
maintenance, streaming natif). Les points délicats : l'ordre « auth avant lecture du corps » face à
`Plug.Parsers`, la sémantique exacte de l'upsert MySQL (`affected rows` 1/2/0, affectations ordonnées), le
remplacement des champs calculés par Mailpit (ID, `Created`, `Snippet`, `Size`, `Tags`, `Username`,
compteurs `pending`/`failed`) et la question de l'hébergement (OVH Perso ne peut pas exécuter la BEAM, et sa
base MySQL n'est joignable que depuis l'hébergement).

---

## Fonctionnalités et comportements

Légende du verdict : **P** = à préserver tel quel (contrat ou règle métier) ; **A** = à adapter (l'intention
reste, la mise en œuvre change) ; **O** = obsolète en V2 (avec la raison).

### A. Démarrage, configuration, câblage

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| SOC-01 | Contrôleur frontal : si `vendor/autoload.php` ou `config.php` manque, ou si `config.php` ne retourne pas un tableau, ou si `Kernel::create` lève une exception, réponse **500** `{"error":"Erreur de configuration du serveur"}` (`Content-Type: application/json`) et `error_log('[api] …')` avec la cause (« vendor/autoload.php introuvable : lancez « composer install »… », « config.php introuvable : copiez config.example.php en config.php. », « config.php doit retourner un tableau. », « Configuration invalide : <message> »). | `public/index.php` | **A** : garder « config invalide = refus de démarrer + message clair ». En Elixir/Phoenix l'échec doit se produire au démarrage de la release (runtime.exs), pas à chaque requête. |
| SOC-02 | La configuration est un tableau PHP (`config.php`) validé par `Settings::fromArray` à **chaque requête** (pas de cache). Erreurs = `InvalidArgumentException` avec messages français précis (voir « Configuration »). | `src/Settings.php` | **A** : la validation stricte et les messages sont à reproduire (variables d'environnement / `runtime.exs`). |
| SOC-03 | `webhook.token` **obligatoire**, `trim()`, ≥ 32 caractères (`MIN_TOKEN_LENGTH`) après trim : sinon l'API ne démarre pas. | `Settings.php` | **P** |
| SOC-04 | `Kernel::create` : `display_errors` = `debug`, `log_errors=1`, rotation du log puis `error_log` redirigé vers `log_file` **avant** tout le reste ; base path Slim ; construction de tous les services (connexion MySQL paresseuse). | `src/Kernel.php` | **A** |
| SOC-05 | **Écart doc/code** : `Settings::fromArray` est appelé **avant** `LogRotator::start()`, donc une config invalide (jeton trop court…) est journalisée dans le log par défaut de l'hébergement, **pas** dans `var/log/api.log` comme l'annonce le README (Dépannage, ligne « 500 Erreur de configuration du serveur »). Une entrée IP invalide (`IpMatcher`, construit après) va bien dans `api.log`. | `Kernel.php` l.77-84, `public/index.php`, README l.462 | **A** : à corriger/clarifier en V2 (journaliser les erreurs de démarrage au bon endroit). |
| SOC-06 | Connexion MySQL **paresseuse** : ouverte au premier besoin, donc une requête refusée par HTTPS/IP/jeton ne touche jamais la base. PDO : `ERRMODE_EXCEPTION`, `FETCH_ASSOC`, `EMULATE_PREPARES=false`, `charset=utf8mb4`, `SET time_zone = '+00:00'` à l'ouverture (toutes les dates en UTC). | `src/Persistence/Database.php` | **A** : Ecto ouvre un pool au démarrage ; l'invariant à garder est « aucune requête SQL avant HTTPS + IP + jeton », et « tout en UTC ». |
| SOC-07 | Ordre des middlewares (Slim : dernier ajouté = premier exécuté) : `ForceHttpsMiddleware` (global, **avant** le routage et la gestion d'erreurs : une URL inconnue est aussi redirigée, les pages d'erreur reçoivent HSTS) → `ErrorMiddleware` → routage → `IpFilterMiddleware` → `TokenAuthMiddleware` → `MaintenanceMiddleware` (après le handler) → action. | `Kernel.php` l.179-181, 279-291 | **P** (l'ordre est un contrat de sécurité : 403 HTTPS, puis 403 IP, puis 401, puis validation). |
| SOC-08 | `composer.json` : PHP ≥ 8.4 (plateforme figée à 8.5.0), `ext-json`, `ext-mbstring`, `ext-pdo`, `ext-pdo_mysql`, `slim/slim ^4.15`, `slim/psr7 ^1.7`, dev : `phpunit ^13.4`. Nom de paquet `amnesic/mailpit-webhook-api`. | `composer.json` | **O** : remplacé par `mix.exs`. |

### B. HTTPS obligatoire

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| HTTPS-01 | Requête en clair **GET/HEAD** avec un hôte : **301**, `Location` = même URL en `https://`, **port retiré** (`withPort(null)`), chemin + query + base path gardés. Pas d'en-tête HSTS sur la redirection. Journalisée **seulement** si un en-tête `Authorization` était présent : `[https] GET /v1/messages en http:// depuis « IP », redirigé ; en-tête Authorization envoyé en clair : changez ce jeton`. | `Middleware/ForceHttpsMiddleware.php` | **P** |
| HTTPS-02 | Requête en clair **autre méthode** (POST, PUT, PATCH, DELETE, OPTIONS) **ou GET/HEAD sans hôte** : **403** `{"error":"HTTPS obligatoire : renvoyez la requête en https://"}`, **sans lire le corps** ni appeler la suite. Toujours journalisée : `[https] requête en clair refusée depuis « IP » : POST /v1/messages` + ` ; en-tête Authorization envoyé en clair : changez ce jeton` si `Authorization` présent. La valeur du jeton n'est **jamais** écrite. | idem | **P** (en Phoenix, `Plug.SSL`/`force_ssl` redirige les non-GET en 307 (à vérifier) : un plug maison est nécessaire). |
| HTTPS-03 | Réponse HTTPS : ajout de `Strict-Transport-Security: max-age=31536000` (un an, sans `includeSubDomains` ni `preload`), **sauf** si la réponse porte déjà cet en-tête (il est alors gardé tel quel). | idem, constante `HSTS` | **P** |
| HTTPS-04 | Détection HTTPS (`HttpsDetector::isHttps`) : si `REMOTE_ADDR` est un proxy de confiance **et** que `X-Forwarded-Proto` est présent, c'est la **dernière** valeur de la liste (séparateur `,`), `trim` + minuscules, qui décide (`https` = vrai ; `wss`, `http` = faux). Sinon : `HTTPS` non vide et ≠ `off` (insensible à la casse), **ou** `SERVER_PORT == '443'` (signe fiable chez OVH), **ou** URL en `https`. Un `X-Forwarded-Proto` envoyé par un client non fiable est ignoré. | `Http/HttpsDetector.php` | **A** : la logique « proxy de confiance seulement, dernière valeur » est à garder ; `SERVER_PORT=443` est spécifique au frontal OVH. |
| HTTPS-05 | `HttpsDetector::origin()` : origine vue par le client pour les exemples `curl` du Dashboard (`https://hôte` sans port quand le HTTPS est détecté mais que l'URL vue par PHP est en `http`). | idem | **A** (utilisé par le Dashboard, autre inventaire). |
| HTTPS-06 | `force_https = false` : plus de 301/403/HSTS côté PHP (développement local `php -S`) ; le cookie du Dashboard n'est plus `Secure`. Les `.htaccess` redirigent toujours. | `Kernel.php` l.289, `config.example.php` | **A** : garder un interrupteur de dev (en Phoenix, plutôt par environnement `dev`/`test`). |
| HTTPS-07 | Double garde Apache : `.htaccess` racine **et** `public/.htaccess` redirigent en 301 les GET/HEAD en clair (`SERVER_PORT = 80`, ou `HTTPS != on` et port ≠ 443), sauf si `X-Forwarded-Proto: https` (laissé à PHP qui vérifie le proxy). Les autres méthodes passent à PHP (qui répond 403). `public/.htaccess` ajoute HSTS si port 443 ou (`HTTPS=on` et port ≠ 80). | `.htaccess`, `public/.htaccess` | **O** si l'API quitte Apache/OVH (remplacé par le reverse proxy ou par Phoenix seul). |

### C. IP du client, proxys de confiance, filtre du relais

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| IP-01 | IP client = `REMOTE_ADDR`. L'en-tête de proxy (`proxy.header`, `X-Forwarded-For` par défaut, configurable, ex. `X-Real-IP`) n'est lu **que** si `REMOTE_ADDR` est dans `proxy.trusted_proxies` et que l'en-tête est présent. La chaîne est parcourue **de droite à gauche** : première IP **non** fiable = client ; une valeur illisible arrête le parcours et renvoie `REMOTE_ADDR` ; chaîne entièrement fiable → `REMOTE_ADDR` ; espaces autour des IP tolérés. Sans `REMOTE_ADDR` → `''`. | `Http/ClientIpResolver.php` | **P** (sémantique) / **A** (en Phoenix : `conn.remote_ip` + plug maison ou `remote_ip` configuré avec les proxys). |
| IP-02 | `IpMatcher` : IPv4 et IPv6, adresses seules ou CIDR ; préfixe 0 à 32/128, chiffres uniquement ; une IPv4 « mappée » `::ffff:a.b.c.d` est ramenée à l'IPv4, **dans les entrées comme dans l'IP testée** ; IPv4 et IPv6 ne se correspondent jamais (même `0.0.0.0/0`) ; écritures IPv6 différentes équivalentes ; liste vide = rien n'est autorisé ; une IP testée illisible ou avec `/` = refus. Entrée invalide → `InvalidArgumentException` (« adresse IP invalide : « … » », « plage CIDR invalide : « … » ») au démarrage → 500 config. | `Http/IpMatcher.php` | **P** (la normalisation `::ffff:` est critique : test `testIpv4MappedAddressIsAllowed`). |
| IP-03 | Filtre des routes du relais : IP ∉ `webhook.allowed_ips` → **403** `{"error":"Forbidden"}`, journal `[ip-filter] requête refusée depuis « IP » : POST /v1/messages` (sert à remplir `allowed_ips`). Vérifié **avant** le jeton et avant toute lecture du corps. L'IP acceptée est transmise à l'action (attribut `client_ip`) et enregistrée (`source_ip`). | `Middleware/IpFilterMiddleware.php` | **P** (à rediscuter si relais et API sont sur la même machine en V2, voir Risques). |
| IP-04 | Le filtre IP ne protège **que** les routes `POST` du relais ; les routes développeurs et le Dashboard sont ouverts à toutes les IP. | `Kernel.php`, `docs/mailpit/08-tests-relay-api.md` l.124 | **P** |

### D. Authentification du relais

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| AUTH-01 | Jeton lu **uniquement** dans `Authorization: Bearer <jeton>` (regex `^Bearer\s+(\S+)\s*$`, insensible à la casse de « Bearer », espaces en trop tolérés, un jeton contenant un espace est refusé, `Basic …` refusé). Repli sur `HTTP_AUTHORIZATION` puis `REDIRECT_HTTP_AUTHORIZATION` (variables serveur posées par le `.htaccess` : Apache + PHP-FPM retire l'en-tête) ; l'en-tête PSR-7 est prioritaire. | `Middleware/TokenAuthMiddleware.php::bearer` | **P** (format) / **O** (repli Apache/PHP-FPM). |
| AUTH-02 | Comparaison en **temps constant** (`hash_equals`) avec `webhook.token`. Absent ou faux → **401** `{"error":"Unauthorized"}` + `WWW-Authenticate: Bearer` ; journal `[auth] jeton absent : POST /v1/messages` ou `[auth] jeton invalide : …`. Contrôle **avant** toute lecture du corps. | idem | **P** (`Plug.Crypto.secure_compare/2`). |
| AUTH-03 | `?token=…` dans l'URL : **toujours ignoré** (401 sans en-tête valide ; accepté si l'en-tête est valide, quel que soit `?token`). Avertissement **sans la valeur** : `[auth] jeton du relais dans l'URL (?token=…), ignoré : seul l'en-tête « Authorization: Bearer … » est accepté : POST /v1/messages. Il figure maintenant dans les logs d'accès de l'hébergement : changez-le` si c'est le vrai jeton, sinon `[auth] jeton dans l'URL (?token=…), ignoré : …` sans conseil. `?token[]=…` (tableau) n'est pas considéré comme le vrai jeton. Objectif : bloquer l'ancien webhook direct de Mailpit (`MP_WEBHOOK_URL=…?token=`). | idem | **A** : la règle « jamais dans l'URL » est à garder ; l'avertissement spécifique au webhook Mailpit perd son objet avec Postfix, mais reste utile (jeton fuité dans les logs d'accès). |
| AUTH-04 | Le jeton du relais donne aussi accès **en lecture** à `GET /v1/messages` et `GET /v1/messages/{id}` (tous les mails, scope `relay`), **uniquement** depuis une IP de `allowed_ips` : sinon **403** `{"error":"Forbidden"}` + journal `[api-auth] jeton du relais refusé depuis « IP » : GET /v1/messages`. Jamais limité en débit. Pas accepté sur `DELETE` ni `/v1/addresses`. Utile aux tests manuels depuis le serveur Mailpit (Partie 8). | `Middleware/ApiTokenMiddleware.php`, `Kernel.php` l.128, 183-186 | **A** (à garder pour les tests depuis le serveur Postfix). |
| AUTH-05 | Un jeton développeur `mpt_…` ne permet **jamais** d'écrire (POST relais → 401). | `HealthRoutesTest::testOnlyTheRelay` | **P** |
| AUTH-06 | Un seul jeton relais partagé (pas de rotation à deux valeurs) : « Changer le jeton » = modifier `config.php` puis `RELAY_API_TOKEN` ; entre les deux, 401 et le relais réessaie, aucun mail perdu. | README Dépannage | **A** : en V2, envisager d'accepter deux jetons pendant une rotation. |

### E. `POST /v1/messages` : réception du JSON d'un mail

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| MSG-01 | Ordre des contrôles dans l'action : (1) `Content-Type` = `application/json` (partie avant `;`, `trim`, insensible à la casse ; `Application/JSON; charset=utf-8` accepté) sinon **415** `{"error":"Content-Type application/json attendu"}` ; (2) `Content-Length` annoncé > `max_body_size` → **413** sans lire le corps ; (3) lecture **bornée** à `max_body_size + 1` octets, dépassement → **413** ; (4) corps vide alors que `Content-Length` > 0 → **413** spécial ; (5) JSON (profondeur max **32**) invalide → **400** `{"error":"JSON invalide"}` ; (6) validation du schéma → **422** `{"error":"<message précis>"}` ; (7) enregistrement. | `Action/CreateMessageAction.php` | **P** (codes et ordre : le relais en dépend, voir Contrats). |
| MSG-02 | **413** standard : `{"error":"corps de requête trop volumineux","max_body_size":<limite en octets>}`. Le relais lit `max_body_size` pour fabriquer une version tronquée (cible = min(limite annoncée, taille envoyée / 2) − 1024 octets ; 3 essais au plus). | idem, `relay/src/MessageTruncator.php` | **P** (protocole de troncature, sauf si la V2 le supprime en stockant le brut : décision à prendre). |
| MSG-03 | **Corps vidé par PHP** (`Content-Length` annoncé > 0 et ≤ `max_body_size`, corps lu vide) : **413** `{"error":"corps de requête vide alors que Content-Length annonce N octets (limite post_max_size de PHP ?)","max_body_size":min(max_body_size, post_max_size)}` (si `post_max_size` = 0/absent : `max_body_size`), et journal `[messages] corps vide alors que Content-Length annonce N octets (post_max_size : X octets\|sans limite, max_body_size : Y) : 413`. Corps vide **sans** `Content-Length` → **400 JSON invalide** (inchangé). `post_max_size` est lu via `ini_parse_quantity` (« 8M » = 8388608). | idem `postMaxSize()` | **O** pour la détection `post_max_size` (spécifique PHP) ; **P** pour la règle générale « un refus de taille doit toujours être un 413 avec la limite, jamais un 400 définitif ». |
| MSG-04 | Validation `Message::fromArray` : le corps doit être un **objet** JSON (une liste, un texte, `null`, et aussi `{}` qui devient un tableau vide en PHP → « le corps doit être un objet JSON »). | `Mailpit/Message.php` | **P** (messages d'erreur : voir Contrats). |
| MSG-05 | `ID` obligatoire, texte, regex `^[A-Za-z0-9_-]{1,64}$` (format des ID Mailpit **et** garde-fou : sert de nom de dossier). `Created` obligatoire, texte non vide, date parsée par `new DateTimeImmutable()` puis convertie en UTC (précision µs ; les nanosecondes de Go sont tronquées). **Attention** : le parseur PHP accepte aussi des formats relatifs (`now`, `tomorrow`, `+1 day`…), seul un texte non reconnu (« hier ») est refusé. | idem | **A** (le format d'ID dépendra de la source V2 ; garder une regex stricte car il sert de nom de fichier/URL. Parser ISO 8601 strict en Elixir : changement de comportement assumé à documenter). |
| MSG-06 | Champs facultatifs et défauts : `MessageID`, `Subject`, `Username`, `Snippet`, `ReturnPath` (texte, défaut `''`) ; `From` (`null` ou absent → pas d'expéditeur ; objet `{Name, Address}` de textes, défaut `''`) ; `To`, `Cc`, `Bcc`, `ReplyTo` (liste d'objets adresse ; `null` → `[]`) ; `Tags` (liste de textes ; `null` → `[]`) ; `Size`, `Attachments` (entier **ou flottant** ≥ 0, converti en entier : `1234.0` accepté, `12.7` → 12) ; `Text`, `HTML` (texte ou `null` ; **absent/null = « ne rien écraser »**) ; `Date` (texte ; vide, `null` ou date zéro de Go `0001-01-01…` → pas de date) ; `Headers` (`null` → pas d'en-têtes ; objet `{"Nom":["valeur",…]}` ; `{}` accepté → stocké `{}`) ; `Parts` (liste ; `null` → `[]`) ; `Truncated` (booléen strict ; absent/`null` → `false` ; `"true"`, `1` → 422). Clés inconnues (`Read`…) ignorées mais conservées dans `payload`. | idem | **P** (règles « absent = ne rien écraser » fondamentales pour l'idempotence). |
| MSG-07 | `Parts` : au plus **1000** pièces (sinon 422) ; `PartID` unique dans le mail (doublon → 422). Chaque pièce : objet ; `PartID` texte regex `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` (numérotation MIME de Mailpit, sert de nom de fichier) ; `Kind` ∈ {`attachment`, `inline`} ; `Size` **entier** ≥ 0 (flottant refusé, contrairement au `Size` du mail) ; `FileName`, `ContentType`, `ContentID` textes facultatifs, **coupés** à 255 caractères (`mb_substr`), jamais refusés pour leur longueur. | `Mailpit/Part.php` | **P** (regex et limites) / **A** (la numérotation `PartID` vient de Mailpit : le relais Elixir devra la produire). |
| MSG-08 | `payload` : le JSON reçu est stocké tel quel dans la colonne JSON `payload`, **sauf** s'il contient `Text`, `HTML` ou `Headers` : ces clés sont retirées puis le JSON est ré-encodé (`JSON_UNESCAPED_UNICODE \| JSON_UNESCAPED_SLASHES`), pour ne pas stocker deux fois le corps. `payload` et `source_ip` ne sont **jamais relus** par l'application (trace de débogage). | `CreateMessageAction.php` l.113-119 | **A** (utile au débogage ; à garder ou supprimer consciemment). |
| MSG-09 | En-tête facultatif `Mailpit-Label` (option `MP_LABEL`/`RELAY_LABEL`) : vide → `NULL`, sinon coupé à 255 caractères → colonne `mailpit_label`. | idem, `MessageRepository::save` | **A** (nom spécifique à Mailpit). |
| MSG-10 | Enregistrement **dans une transaction** : upsert du mail (clé unique `mailpit_id`), verrou `SELECT … FOR UPDATE` de la ligne, insertion des destinataires, upsert des pièces, recalcul de la complétude. | `MessageRepository::save` | **P** |
| MSG-11 | Statut de l'upsert d'après le nombre de lignes affectées par `INSERT … ON DUPLICATE KEY UPDATE` (PDO MySQL sans `FOUND_ROWS`) : **1 = `created`**, **2 = `updated`** (quelque chose a changé), **0 = `duplicate`** (rien n'a changé). Réponse **201** pour `created`, **200** sinon. | idem | **P** (sémantique) / **A** (implémentation : voir Risques, MyXQL/Postgres). |
| MSG-12 | Règles de fusion d'un même ID (le contenu d'un mail ne change pas dans la source, on **complète** seulement) : `text_body`, `html_body`, `headers` : nouvelle valeur si non nulle, sinon ancienne (`COALESCE`), **sauf** si la nouvelle version est tronquée et l'ancienne ne l'est pas (alors l'ancienne est gardée) ; `return_path` remplacé seulement si non vide ; `message_date` = `COALESCE(new, old)`. Les autres colonnes (sujet, adresses, tags, taille, `created_at`, `payload`, `source_ip`, label…) **ne sont jamais mises à jour** après la création. | `UPSERT_MESSAGE` | **P** |
| MSG-13 | Drapeau `truncated` (calculé **en premier**, sur l'ancienne ligne, car MySQL applique les affectations dans l'ordre) : si la nouvelle version n'a ni texte, ni HTML, ni en-têtes (résumé seul) → drapeau inchangé ; si la nouvelle est tronquée, l'ancienne non tronquée **et** l'ancienne a un corps → reste `0` (une tronquée n'écrase jamais une complète) ; sinon → valeur de la nouvelle. Conséquences testées : tronquée puis complète → complète remplace tout et `truncated=0` (`updated`) ; complète puis tronquée → `duplicate`, rien ne change ; résumé puis tronquée → `updated`, `truncated=1` ; tronquée puis résumé → `duplicate`, drapeau gardé ; même tronquée deux fois → `duplicate`. | idem, `MessageRepositoryTest` | **P** (règle métier critique, testée). |
| MSG-14 | Coupes à l'écriture (jamais de refus) : `message_id` 998 car., `from_name` 255, `from_address` 320, `subject` 998, `snippet` 1000, `return_path` 320, `smtp_username` 255 (vide → `NULL`), label 255 ; `text_body`/`html_body` coupés à **16 777 215 octets** sans couper un caractère UTF-8 (`mb_strcut`, limite `MEDIUMTEXT`). Adresses `To/Cc/Bcc/ReplyTo` et `Tags` stockées en JSON (`[{"name":…,"address":…}]`, noms de clés en minuscules). `created_at` et `message_date` au format `Y-m-d H:i:s.u` UTC. | `MessageRepository::save`, `cut`, `cutBytes` | **P** (les limites viennent du schéma : à reprendre dans les migrations Ecto). |
| MSG-15 | Destinataires indexés (`mailpit_message_recipients`) : `To` + `Cc` + `Bcc` (pas `ReplyTo`), `trim` + `mb_strtolower`, vides ignorés, coupés à 320, dédoublonnés, `INSERT IGNORE` (un renvoi n'ajoute rien). **Pas de validation** de forme d'adresse à l'ingestion. C'est par cette table que les jetons développeurs trouvent leurs mails. | `MessageRepository::saveRecipients` | **P** |
| MSG-16 | Pièces déclarées : upsert sur (`message_id`, `part_id`) ; état initial `too_large` si `Size > max_attachment_size`, sinon `pending`. Un renvoi met à jour `kind`, `file_name`, `content_type`, `content_id` mais une pièce déjà `stored` **garde** sa taille réelle et son état. Une pièce déclarée lors d'un envoi précédent mais absente du nouvel envoi **n'est pas supprimée**. | `UPSERT_PART` | **P** |
| MSG-17 | Complétude (`refreshCompletion`) : `missing` = PartID `pending` (ordre d'insertion `id`), `too_large` = PartID `too_large` ; `complete = (missing == [])` ; `completed_at = COALESCE(completed_at, NOW(6))` si complet, **remis à `NULL`** si une nouvelle pièce `pending` apparaît (mail renvoyé avec une pièce en plus). `NOW(6)` = horloge MySQL (UTC). | idem | **P** |
| MSG-18 | Réponse : `{"id":"…","status":"created\|updated\|duplicate","complete":bool,"missing":[…],"too_large":[…]}` (ordre des clés tel quel ; PartID toujours en **chaînes**). | `CreateMessageAction` l.134-138 | **P** |
| MSG-19 | Après un **nouveau** mail (`created` seulement) et si `max_messages > 0` : purge synchrone des plus anciens au-delà de `max_messages` (un paquet de 200 au plus), base **puis** dossiers. Un échec n'affecte pas la réponse : `[prune] purge des anciens mails impossible : …` ou `[prune] fichiers de <id> pas tous effacés`. | `CreateMessageAction::prune`, `MessageRepository::prune` | **A** (peut passer dans un processus de fond en V2, mais garder « jamais d'échec de la requête »). |
| MSG-20 | `received_at` = horloge **MySQL** (`DEFAULT CURRENT_TIMESTAMP(6)`, session en UTC) à l'insertion ; `created_at` = `Created` envoyé (réception par Mailpit). La rétention par âge se base sur `created_at`, la purge par nombre sur l'ordre d'arrivée (`id`). | `schema.sql` | **P** (deux horloges distinctes à documenter). |
| MSG-21 | Unicité de `mailpit_id` **insensible à la casse** (collation `utf8mb4_0900_ai_ci`) alors que la regex et le disque sont sensibles à la casse : `m1` et `M1` seraient le même mail. `Maintenance` compare donc en minuscules (test `testKnownMessageMatchesWhateverTheCase`). | `schema.sql`, `Maintenance::deleteOrphans` | **A** (à trancher en V2 : collation ou `citext` si Postgres). |

### F. `POST /v1/messages/{id}/part/{partId}` : contenu d'une pièce

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| PART-01 | Ordre des contrôles : (1) `{id}` et `{partId}` validés par les regex de `Message`/`Part`, sinon **404** `{"error":"pièce inconnue"}` ; (2) `Content-Type` = `application/octet-stream` sinon **415** `{"error":"Content-Type application/octet-stream attendu"}` ; (3) `X-Content-SHA256` : `trim` + minuscules, exactement 64 hex, sinon **422** `{"error":"en-tête X-Content-SHA256 absent ou invalide"}` (une empreinte en **majuscules** est acceptée) ; (4) pièce introuvable → **404** `{"error":"pièce inconnue : envoyez d'abord le message (POST /v1/messages)"}` ; (5) pièce `too_large` → **409** `{"error":"pièce trop volumineuse : elle n'est pas enregistrée"}` ; (6) pièce déjà `stored` : même empreinte → **200** `already-stored` **sans lire le corps**, empreinte différente → **409** `{"error":"pièce déjà reçue avec un contenu différent"}` (le fichier existant n'est pas touché) ; (7) `Content-Length` annoncé > `max_attachment_size` → **413** `{"error":"contenu au-delà de la limite (N octets)"}` ; (8) lecture en flux, dépassement réel → **413** (même message), fichier temporaire supprimé ; (9) empreinte différente du contenu → **422** `{"error":"empreinte SHA-256 différente du contenu reçu"}`, fichier temporaire supprimé, journal `[parts] <id>/<partId> : empreinte différente (contenu abîmé en route ?)` ; (10) mise en place atomique puis marquage en base ; (11) **201** `stored`. | `Action/UploadPartAction.php` | **P** (codes, ordre, messages). |
| PART-02 | Réponses de succès : `{"status":"stored"\|"already-stored","id":"…","part":"…","complete":bool,"missing":[…],"too_large":[…]}`. | idem `ok()` | **P** |
| PART-03 | Mail supprimé **pendant** l'envoi (purge, Dashboard, `DELETE`) : `markPartStored` verrouille la ligne du mail (`FOR UPDATE`) ; si elle n'existe plus, ou si l'`UPDATE` de la pièce touche 0 ligne (`stored_at = NOW(6)` change à chaque fois, donc 0 = pièce disparue) → le fichier tout juste écrit est effacé (avec son dossier s'il est vide) et **404** `{"error":"pièce inconnue : le mail a été supprimé pendant l'envoi"}` ; journal `[parts] <id>/<partId> : mail supprimé pendant l'envoi de la pièce, fichier effacé` (ou `fichier pas effacé (le nettoyage le retirera)`). | `UploadPartAction` l.272-285, `MessageRepository::markPartStored`, `FileStore::deletePart` | **P** |
| PART-04 | Marquage : `status='stored'`, `size` = taille **réelle** reçue (pas la taille annoncée), `sha256`, `storage_path` (relatif), `stored_at = NOW(6)`, puis recalcul de la complétude dans la même transaction (deux pièces simultanées ne calculent pas l'état en même temps). | `markPartStored` | **P** |
| PART-05 | Le relais traite 404 comme **transitoire** (il renvoie le message entier plus tard), 409/413/415 comme **définitifs**, 422 (empreinte) comme transitoire. | `relay/src/ApiClient.php` l.21-27 | **P** (contrat croisé, à garder aligné entre relais et API V2). |

### G. Stockage des fichiers (`FileStore`)

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| FS-01 | Arborescence : `<storage_dir>/<ID>/part-<PartID>` (nom d'origine seulement en base) ; `<storage_dir>/.upload-<16 hex>` fichiers temporaires ; `<storage_dir>/.maintenance` date du dernier nettoyage. Défaut `var/messages` (protégé par `var/.htaccess`). | `Persistence/FileStore.php` | **P** (structure) / **A** (chemin et protection selon l'hébergement). |
| FS-02 | Écriture en deux temps : `receive()` copie le flux par blocs de **1 Mio** dans un fichier temporaire ouvert en mode exclusif (`xb`), calcule taille et SHA-256 au fil de l'eau, s'arrête et supprime le fichier dès que `maxSize` est dépassé (retour `null` → 413), `fflush` + **`fsync`** avant de répondre ; `commit()` = `rename` atomique (remplace un fichier existant). Un fichier n'est jamais visible à moitié écrit. Écriture incomplète → exception « écriture incomplète (disque plein ?) » → 500. Rembobine le flux s'il est rembobinable. | idem | **P** |
| FS-03 | Dossiers créés en **0700**, récursivement. | `ensureDir` | **P** |
| FS-04 | Garde-fous anti-traversée : nom de dossier = regex `^[A-Za-z0-9_-]{1,64}$`, fichier de pièce = `^part-[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` ; `open`, `deletePart`, `deleteMessage`, `messageFiles`, `deleteFile`, `deleteDirectoryIfEmpty` revalident les chemins ; `deleteFile` refuse `''`, `.`, `..` ; liens symboliques jamais suivis (`lstat`, `!is_link`). | idem | **P** |
| FS-05 | `deleteMessage(id)` : efface les fichiers du dossier puis le dossier (non récursif) ; renvoie `false` si un effacement échoue (journalisé par l'appelant). | idem | **P** |

### H. `POST /v1/health` : ping de santé

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| HLT-01 | Même protection que les autres routes du relais (HTTPS, IP 403, jeton 401). `GET /v1/health` → 405 (la route n'existe qu'en POST). | `Kernel.php` l.181 | **P** |
| HLT-02 | Contrôles : `Content-Type` JSON (même règle que MSG-01) sinon **415** ; `Content-Length` > **4096** → **413** `{"error":"corps de requête trop volumineux"}` (sans `max_body_size`) ; lecture bornée à 4097 octets → 413 ; JSON profondeur max **8**, invalide ou trop profond → **400** `{"error":"JSON invalide"}` ; corps qui n'est pas un objet (liste non vide, texte, nombre) → **422** `{"error":"objet JSON attendu : {\"latency_ms\": …, \"pending\": …, \"failed\": …}"}`. **`[]` et `{}` sont acceptés** (tous les champs `null`). | `Action/HealthAction.php` | **P** |
| HLT-03 | Champs connus, chacun absent, `null` ou **entier** (pas de flottant, booléen ni texte) dans les bornes : `latency_ms` 0..3 600 000, `pending` 0..1 000 000 000, `failed` 0..1 000 000 000 ; sinon **422** `{"error":"« latency_ms » doit être un entier de 0 à 3600000, ou null"}` (idem `pending`, `failed`). Champs inconnus **ignorés** (relais plus récent que l'API). | idem | **P** |
| HLT-04 | Enregistrement : `received_at` = horloge **PHP** en UTC (µs) — jamais `NOW()` de MySQL, car la page Statut compare à l'horloge PHP et la base peut être ailleurs ; `source_ip` (coupée à 45) ; `label` = `Mailpit-Label` (vide → `NULL`, coupé à 255). Puis purge des pings de plus de **48 h** (`RETENTION = 172800 s`) : la table garde ≈ 5 760 lignes. Purge non transactionnelle avec l'insertion : une erreur de purge → 500 alors que le ping est enregistré. | `HealthAction`, `Persistence/HealthRepository.php` | **P** (rétention, horloge applicative) / **A** (la purge peut passer dans la maintenance périodique). |
| HLT-05 | Réponse **200** `{"status":"ok","time":"2026-11-09T08:31:20.474Z"}` (heure de l'API, UTC, millisecondes, suffixe `Z`) ; même instant que la ligne enregistrée (à la ms). | idem | **P** |
| HLT-06 | Sémantique des champs (côté relais V1) : `latency_ms` = aller-retour HTTP du ping **précédent** ; `pending` = mails en attente dans Mailpit (`null` = Mailpit injoignable) ; `failed` = mails tagués `relay-failed` dans Mailpit. Le relais envoie les pings depuis un processus séparé (un gros mail ne les retarde pas) ; toute réponse non 2xx est transitoire. | `HealthAction` docblock, `relay/src/ApiClient.php::health` | **A** (`pending`/`failed` à redéfinir avec Postfix : file d'attente, refus définitifs). |
| HLT-07 | Le ping **déclenche le nettoyage** (via `MaintenanceMiddleware`) : la purge par âge a lieu même sans nouveau mail. | `Kernel.php` l.119-122 | **O** dans sa forme (un planificateur OTP le remplace) ; **P** l'objectif « purge même sans trafic ». |

### I. Rétention et nettoyage (`Maintenance`)

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| MNT-01 | `MaintenanceMiddleware` appelle `Maintenance::runIfDue()` **après** le calcul de la réponse, sur les 3 routes du relais, donc **uniquement** pour les requêtes ayant passé HTTPS + IP + jeton ; il tourne aussi quand l'action a répondu 4xx (413, 422, 409…) ; il ne tourne pas si l'action a levé une exception (500). La réponse n'est jamais modifiée. Les GET développeurs et le Dashboard ne déclenchent rien. | `Middleware/MaintenanceMiddleware.php`, `MaintenanceRoutesTest` | **A** (planificateur périodique en V2 ; garder « ne jamais faire échouer une requête »). |
| MNT-02 | Au plus un nettoyage toutes les **15 min** (`INTERVAL = 900`). Date du dernier passage (timestamp Unix) dans `<storage_dir>/.maintenance`, ouvert en `c+` et **verrouillé** (`flock` exclusif **non bloquant** pour `runIfDue` : une requête qui trouve le verrou pris ne fait rien ; bloquant pour `run()`). Système de fichiers sans verrou → nettoyage quand même. Date **future** ou illisible → nettoyage non bloqué. Date écrite **avant** le nettoyage (un nettoyage qui échoue n'est pas relancé à chaque requête). | `Persistence/Maintenance.php` | **A** (GenServer / verrou de base si plusieurs nœuds). |
| MNT-03 | Étapes : (1) si `max_age_days > 0`, suppression des mails dont `created_at` < maintenant − N jours, du plus ancien au plus récent ; (2) si `max_messages > 0`, suppression au-delà des N plus récents (ordre `id`) ; (3) fichiers `.upload-*` **à la racine** du stockage non modifiés depuis **1 h** (`ORPHAN_AGE = 3600`) ; (4) orphelins : dans chaque dossier dont le nom est un ID valide (pas un lien), fichiers de plus d'1 h non référencés par `mailpit_parts.storage_path` (quel que soit leur nom), puis dossier d'un mail **inconnu** en base, vieux de plus d'1 h, s'il est vide. Les autres fichiers cachés (`.gitkeep`, `.htaccess`) et les dossiers au nom invalide (`pas.un.mail`) ne sont jamais touchés. | idem | **P** |
| MNT-04 | Suppressions par paquets de **200** mails (`batchSize`), au plus **5 paquets** par étape pour `runIfDue` (1000 mails), illimité pour `run()`. Pièces et destinataires partent par `ON DELETE CASCADE`, puis les dossiers sont effacés (échec → compté en erreur, journal `[maintenance] fichiers de <id> pas tous effacés`). S'il reste des mails, la date est remise à `0` : le passage suivant a lieu **dès la requête suivante**. | idem | **P** |
| MNT-05 | `runIfDue()` ne lève jamais d'exception : `[maintenance] nettoyage impossible : <message>` (base injoignable, `.maintenance` impossible à ouvrir…). Chaque passage qui supprime quelque chose (ou a des erreurs) écrit un résumé : `[maintenance] mails supprimés : X trop anciens, Y au-delà de max_messages ; effacés : U fichiers temporaires, D dossiers et F fichiers orphelins[ ; E effacements impossibles][ ; la suite au prochain passage]`. | idem, `MaintenanceReport::summary` | **P** (format de log cité dans le README). |
| MNT-06 | `bin/cleanup.php` (CLI) : refuse le web (`PHP_SAPI !== 'cli'` → 404) ; lit `config.php` et `vendor/` ; même rotation de log ; `Maintenance::run()` (complet, attend un nettoyage en cours) ; affiche « Nettoyage terminé : » puis 5 lignes alignées (« Mails de plus de N jours supprimés », ou « Mails trop anciens : désactivé (max_age_days = 0) », « Mails au-delà des N plus récents », ou « … désactivé (max_messages = 0) », « Fichiers temporaires effacés », « Dossiers sans mail en base effacés », « Fichiers sans pièce en base effacés ») ; code de sortie **1** si erreur (« Nettoyage impossible : … » sur stderr) ou si des effacements ont échoué (« N fichiers ou dossiers n'ont pas pu être effacés : détail dans <log>. »). | `bin/cleanup.php` | **A** (tâche `mix`/commande de release `eval`). |
| MNT-07 | `prune(keep, batch)` : seuil = ID du mail qui suit les `keep` plus récents (`ORDER BY id DESC LIMIT 1 OFFSET keep`), suppression `id <= seuil` par ordre croissant, `FOR UPDATE`, en transaction ; `keep < 1` → rien. `deleteReceivedBefore` : `created_at < limite` ordonné `created_at, id`. Les deux renvoient les ID supprimés pour effacer les fichiers. | `MessageRepository` | **P** |
| MNT-08 | Recommandation d'aligner Mailpit (`MP_MAX_MESSAGES=4096`, `MP_MAX_AGE=7d`) sur l'API. | README Rétention | **O** (Postfix ne garde pas les mails délivrés ; l'API devient le seul stockage). |
| MNT-09 | Effet de bord de mise à jour documenté : sans clé `max_age_days`, les mails de plus de 7 jours sont supprimés dès la première requête du relais après la mise à jour. | README Installation | **A** (à reprendre dans le plan de bascule V2 : rétention appliquée dès le premier démarrage). |

### J. Logs

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| LOG-01 | Fichier `log_file` (défaut `var/log/api.log` ; `null` = log par défaut de l'hébergement, jamais touché) recevant `error_log()` : erreurs PHP et refus (`[auth]`, `[api-auth]`, `[ip-filter]`, `[https]`, `[messages]`, `[parts]`, `[prune]`, `[maintenance]`, `[log]`, `[signin]`, `[signup]`…). | `Kernel.php`, `Log/LogRotator.php` | **A** (Logger Elixir ; **garder les préfixes**, la doc et le support s'appuient dessus). |
| LOG-02 | Rotation **au démarrage de chaque requête** (et de `cleanup.php`) : un simple `stat` ; si taille ≥ `log_max_size` (10 Mio par défaut, 1 Mio minimum, `0` = jamais), `rename` en `<log>.1` (archive précédente remplacée), le nouveau fichier est créé par la prochaine écriture. Verrou **non bloquant** sur `<log>.lock` ; taille **revérifiée** sous le verrou (l'archive n'est jamais remplacée par un fichier presque vide) ; verrou pris → `Busy` ; verrou impossible (système de fichiers) → rotation quand même ; échec → `Failed` + ligne `[log] archivage de « … » en « ….1 » impossible : le dossier doit être accessible en écriture par PHP` à chaque requête ; jamais d'exception ; aucune ligne perdue (test multi-processus). | `Log/LogRotator.php`, `Log/LogRotation.php` | **O** dans sa forme (le handler `:logger_std_h` d'Erlang/OTP gère `max_no_bytes`/`max_no_files`, ou journald/logrotate) ; **P** l'objectif « deux fichiers ≈ 10 Mo, rien à vider ». |
| LOG-03 | Les 404/405 (`HttpException`) ne sont **pas** journalisés (robots/scans) ; les autres exceptions le sont avec détails (`logErrorDetails = true`). | `Http/ErrorHandler.php`, `Kernel.php` l.284 | **P** |
| LOG-04 | Les valeurs de jetons ne sont **jamais** écrites dans les logs (tests explicites). | `TokenAuthMiddleware`, `ForceHttpsMiddleware`, tests | **P** |

### K. Erreurs et format des réponses

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| ERR-01 | Toutes les réponses JSON de l'API : `Content-Type: application/json` (sans charset), encodage `JSON_UNESCAPED_UNICODE \| JSON_UNESCAPED_SLASHES` (accents et `/` non échappés). | `Http/Json.php` | **P** |
| ERR-02 | Erreurs prévues par une route : `{"error":"<message français>"}` (+ champs spécifiques : `max_body_size`). | actions, middlewares | **P** |
| ERR-03 | Erreurs non prévues (hors `/v1/app`) : format **Slim** `{"message":"404 Not Found"}`, `{"message":"405 Method Not Allowed"}` + en-tête `Allow`, `{"message":"500 Internal Server Error"}` ; détail de l'exception (type, fichier, ligne) **seulement** si `debug = true`, jamais de `SQLSTATE` sinon. Sous `/v1/app` (avec `base_path`) : page HTML du Dashboard. Les URL qui ressemblent au Dashboard (`/v1/application`, `/v1/apps/…`) restent en JSON. | `Http/ErrorHandler.php`, `ErrorResponsesTest` | **A** (Phoenix produit par défaut `{"errors":{"detail":"Not Found"}}` : décider si l'on garde le format Slim, ce que le SDK et les tests attendent peut-être). |
| ERR-04 | Hérité de Slim : une requête `OPTIONS` sur l'API reçoit un **200** (le gestionnaire d'erreurs de Slim force 200 pour OPTIONS) avec un corps d'erreur JSON. Le Dashboard, lui, garde le vrai code. | commentaire `ErrorHandler::respond`, Slim 4.15.3 | **O** (comportement accidentel, à ne pas reproduire sans décision ; à vérifier si un client en dépend). |
| ERR-05 | Base injoignable sur une route relais → exception → **500** JSON Slim ; le relais réessaie (transitoire). | `ErrorResponsesTest::testApiServerErrorStaysJson` | **P** |

### L. Hébergement OVH et fichiers de déploiement

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| HOST-01 | `.ovhconfig` : `app.engine=php`, `app.engine.version=8.5`, `http.firewall=none`, `environment=production` (désactive `display_errors`), `container.image=stable64`. À déplacer dans `public/` si la racine du multisite est `api/public`. | `.ovhconfig` | **O** |
| HOST-02 | `.htaccess` racine (cas racine du multisite = `api/`) : `Options -Indexes` ; fichiers cachés interdits ; `config(.example).php`, `composer.(json|lock)`, `*.sql`, `*.md`, `*.log`, `*.log.N`, `*.ini`, `*.env`, `*.lock`, `*.dist`, `*.bak`, `*.swp/swo`, `*~` interdits ; `RedirectMatch 404` pour `vendor|src|sql|var|bin|templates|tests` (même sans `mod_rewrite`) ; HTTPS (HTTPS-07) ; recopie `Authorization` → `HTTP_AUTHORIZATION` ; tout vers `public/`. Effet de bord : un chemin d'URL contenant un segment `src`, `var`, `bin`, `tests`… (ex. ID de mail `tests`) serait en 404 dans cette configuration. | `.htaccess` | **O** (remplacé par le reverse proxy / la conf du serveur), mais **P** l'exigence « aucun fichier sensible servi ». |
| HOST-03 | `public/.htaccess` : `Options -Indexes`, fichiers cachés interdits, en-têtes `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, suppression de `X-Powered-By`, HSTS conditionnel, HTTPS, recopie `Authorization`, contrôleur frontal (`index.php` pour tout ce qui n'est pas un fichier/dossier réel). Ces en-têtes s'appliquent **aussi aux réponses JSON** de l'API. | `public/.htaccess` | **A** (en-têtes de sécurité à reproduire par un plug pour toute l'API). |
| HOST-04 | `var/.htaccess` : `Require all denied` (logs et pièces jamais servis). | `var/.htaccess` | **O** / **P** l'exigence. |
| HOST-05 | Déploiement par FTP de tout `api/` y compris `vendor/` (`composer install --no-dev --optimize-autoloader`), `config.php`, fichiers cachés ; `var/log/` et `var/messages/` en écriture (755/705). Migrations SQL importées à la main dans phpMyAdmin, dans l'ordre, ré-importables, avec des contraintes d'ordre vis-à-vis de l'envoi FTP. | README Installation | **O** (release Elixir + migrations Ecto) ; **P** l'idée de migrations idempotentes et d'un ordre de bascule documenté. |
| HOST-06 | Délai d'attente du proxy/CDN devant l'API > 60 s (pour `?wait=60`). | README proxy | **P** (reverse proxy V2). |

### M. Objets valeur du dossier `src/Mailpit` (partagés avec les routes développeurs)

| ID | Comportement précis | Source(s) | Verdict |
|---|---|---|---|
| VO-01 | `Address::normalize` = `trim` + `mb_strtolower` ; `Address::parse` : texte non vide, ≤ 320 octets, `FILTER_VALIDATE_EMAIL` avec `FILTER_FLAG_EMAIL_UNICODE` (accents permis, « Alice <a@b> » refusé). Utilisé à l'ingestion seulement pour normaliser les destinataires (pas de validation). | `Mailpit/Address.php` | **P** (attention : la validation d'e-mail de PHP n'a pas d'équivalent exact en Elixir). |
| VO-02 | `AddressPattern` : un seul joker `*` (les `**` sont fusionnés), avant le dernier `@`, domaine exact, comparé octet par octet en minuscules ; `toLike` échappe `!`, `%`, `_` avec `!` pour `LIKE … ESCAPE '!'` ; anciens motifs à plusieurs jokers encore compris par `matches`/`toLike`. | `Mailpit/AddressPattern.php` | **P** (détail dans l'inventaire des routes développeurs). |
| VO-03 | `Domain::parse` (≥ 2 labels, labels `[a-z0-9]` avec tirets internes, ≤ 63 car., total ≤ 253, `@` initial et point final retirés) ; `Domain::of` = ce qui suit le dernier `@`. | `Mailpit/Domain.php` | **P** (autre inventaire). |
| VO-04 | `Prefix` : 1 à 32 car. `[a-z0-9][a-z0-9._+-]*`, sans `..`, joker final retiré, chevauchement = l'un commence par l'autre. | `Mailpit/Prefix.php` | **P** (autre inventaire). |
| VO-05 | Le nom d'espace `App\Mailpit`, les tables `mailpit_*`, les colonnes `mailpit_id`, `mailpit_label`, l'en-tête `Mailpit-Label`, le nom de paquet, le titre du README portent le nom de Mailpit. | partout | **A** (renommage V2 à planifier avec la migration des données). |

---

## Contrats externes

### 1. Routes d'ingestion (relais seulement)

Préalables communs, **dans cet ordre** : HTTPS (sinon 403 JSON pour POST ; 301 pour GET/HEAD) → IP dans
`webhook.allowed_ips` (sinon `403 {"error":"Forbidden"}`) → `Authorization: Bearer <webhook.token>` (sinon
`401 {"error":"Unauthorized"}` + `WWW-Authenticate: Bearer`) → action → nettoyage éventuel (sans effet sur la
réponse). `500` (format Slim) en cas d'erreur serveur. Toute réponse HTTPS porte
`Strict-Transport-Security: max-age=31536000`.

| Méthode, URL | Entrée | Réponses |
|---|---|---|
| `POST /v1/messages` | `Content-Type: application/json` (charset toléré) ; `Content-Length` (facultatif) ; `Mailpit-Label` (facultatif) ; corps ≤ `max_body_size` | `201 {"id","status":"created","complete","missing","too_large"}` · `200` idem avec `"updated"` ou `"duplicate"` · `413 {"error","max_body_size"}` · `400 {"error":"JSON invalide"}` · `415 {"error":"Content-Type application/json attendu"}` · `422 {"error":"…"}` |
| `POST /v1/messages/{id}/part/{partId}` | `Content-Type: application/octet-stream` ; `X-Content-SHA256: <64 hex>` (casse indifférente) ; `Content-Length` (facultatif) ; corps brut ≤ `max_attachment_size` | `201 {"status":"stored","id","part","complete","missing","too_large"}` · `200 {"status":"already-stored",…}` · `404 {"error":…}` (3 messages) · `409` (2 messages) · `413 {"error":"contenu au-delà de la limite (N octets)"}` · `415` · `422` (2 messages) |
| `POST /v1/health` | `Content-Type: application/json` ; `Mailpit-Label` (facultatif) ; corps ≤ 4096 octets | `200 {"status":"ok","time":"YYYY-MM-DDTHH:MM:SS.mmmZ"}` · `400` · `413 {"error":"corps de requête trop volumineux"}` · `415` · `422` |
| `GET /v1/messages`, `GET /v1/messages/{id}` | jeton du relais **depuis une IP autorisée** | comme pour un jeton développeur mais sur **tous** les mails ; `403 {"error":"Forbidden"}` depuis une autre IP (détail dans l'inventaire des routes développeurs) |

Codes interprétés par le relais V1 (`relay/src/ApiClient.php`) : message → définitifs `400, 413` (après 3
troncatures), `415, 422` ; pièce → définitifs `409, 413, 415` ; tout le reste (0/réseau, 401, 403, 404, 422
d'empreinte, 5xx, réponse 2xx sans `complete` booléen ni `missing` liste) → transitoire, nouvel essai. Ping :
tout non-2xx est transitoire. Le relais envoie `User-Agent: mailpit-relay/2.0` et désactive `Expect:`.

### 2. Schéma JSON d'entrée de `POST /v1/messages`

```json
{
  "ID": "VnV7f5bZqzoCs2LCh3yGNN",            // obligatoire, ^[A-Za-z0-9_-]{1,64}$
  "Created": "2026-11-08T21:15:03.123456789+01:00", // obligatoire, date (réception par la source)
  "MessageID": "abc@example.com",
  "From": {"Name": "Alice", "Address": "alice@example.com"},   // ou null
  "To": [{"Name": "", "Address": "test@test.mondomaine.fr"}], "Cc": [], "Bcc": [], "ReplyTo": [],
  "Subject": "Bonjour", "Username": "", "Tags": [], "Size": 1234, "Attachments": 0, "Snippet": "Texte…",
  "ReturnPath": "bounce@example.com", "Date": "2026-11-08T21:15:01+01:00",
  "Text": "corps texte", "HTML": "<p>corps HTML</p>",
  "Headers": {"Received": ["…", "…"], "X-Mailer": ["…"]},
  "Parts": [{"PartID": "2", "Kind": "attachment", "FileName": "devis.pdf",
             "ContentType": "application/pdf", "ContentID": "", "Size": 123456}],
  "Truncated": true
}
```

Messages **exacts** d'erreur 422 (utilisés tels quels par les tests ; le relais les journalise) :

- `le corps doit être un objet JSON`
- `champ « ID » manquant ou invalide`
- `champ « Created » manquant` · `champ « Created » : date invalide` · `champ « Date » : date invalide`
- `champ « <Clé> » : texte attendu` (MessageID, Subject, Username, Snippet, ReturnPath, Text, HTML)
- `champ « Size » : entier positif attendu` · `champ « Attachments » : entier positif attendu`
- `champ « From » : adresse invalide` · `champ « To » : liste attendue` · `champ « Cc » : adresse invalide` (idem Bcc, ReplyTo)
- `champ « Tags » : liste attendue` · `champ « Tags » : liste de textes attendue`
- `champ « Headers » : objet attendu` · `champ « Headers.<Nom> » : liste attendue` · `champ « Headers.<Nom> » : liste de textes attendue`
- `champ « Parts » : liste attendue` · `champ « Parts » : 1000 pièces au maximum` · `champ « Parts » : PartID « 2 » en double`
- `champ « Parts[i] » : objet attendu` · `champ « Parts[i] » : « PartID » manquant ou invalide` · `champ « Parts[i] » : « Kind » doit valoir attachment ou inline` · `champ « Parts[i] » : « Size » doit être un entier positif` · `champ « Parts[i] » : « FileName » doit être un texte` (idem ContentType, ContentID)
- `champ « Truncated » : booléen attendu`

### 3. En-têtes

| En-tête | Sens | Rôle |
|---|---|---|
| `Authorization: Bearer <jeton>` | requête | seul vecteur du jeton (relais et développeurs) |
| `Mailpit-Label` | requête | libellé de l'instance (`RELAY_LABEL`), stocké pour les mails et les pings |
| `X-Content-SHA256` | requête | empreinte hexadécimale de la pièce |
| `Content-Type`, `Content-Length` | requête | contrôlés (415, 413 anticipé, détection de corps vidé) |
| `X-Forwarded-For` (ou `proxy.header`), `X-Forwarded-Proto` | requête | lus **seulement** depuis un proxy de confiance |
| `WWW-Authenticate: Bearer` | réponse | sur tous les 401 |
| `Strict-Transport-Security: max-age=31536000` | réponse | toutes les réponses HTTPS |
| `Location` | réponse | 301 vers `https://` |
| `Allow` | réponse | 405 |
| `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` | réponse | posés par `public/.htaccess` (Apache) pour toutes les réponses |

### 4. Variables d'environnement et clés de configuration

Clés de `config.php` (voir section suivante). Côté relais, les valeurs partagées : `RELAY_API_URL`
(doit commencer par `https://`, `http://` accepté seulement vers `localhost`), `RELAY_API_TOKEN`
(= `webhook.token`), `RELAY_LABEL` (→ `Mailpit-Label`), `RELAY_HEARTBEAT_INTERVAL` (30 s, `0` = désactivé).
Tests : `TEST_DB_HOST` (`127.0.0.1`), `TEST_DB_PORT` (`3306`), `TEST_DB_NAME` (`mailpit_test`, doit contenir
`test`), `TEST_DB_USER` (`mailpit`), `TEST_DB_PASSWORD` (`mailpit`).

### 5. Tables écrites par l'ingestion (MySQL 8.4, InnoDB, `utf8mb4_0900_ai_ci`)

- `mailpit_messages` : `id` BIGINT auto ; `mailpit_id` VARCHAR(64) **UNIQUE** ; `message_id` VARCHAR(998) ;
  `from_name` VARCHAR(255) ; `from_address` VARCHAR(320) (index) ; `to_addresses`, `cc_addresses`,
  `bcc_addresses`, `reply_to`, `tags` JSON NOT NULL ; `subject` VARCHAR(998) ; `snippet` TEXT ;
  `text_body`, `html_body` MEDIUMTEXT NULL ; `headers` JSON NULL ; `return_path` VARCHAR(320) ;
  `message_date` DATETIME(6) NULL ; `size` BIGINT UNSIGNED ; `attachments` INT UNSIGNED ;
  `smtp_username`, `mailpit_label` VARCHAR(255) NULL ; `created_at` DATETIME(6) (index) ; `received_at`
  DATETIME(6) défaut `CURRENT_TIMESTAMP(6)` ; `source_ip` VARCHAR(45) ; `payload` JSON NOT NULL ;
  `completed_at` DATETIME(6) NULL (index) ; `truncated` TINYINT(1) défaut 0 (migration
  `2026-11-message-truncated.sql`).
- `mailpit_parts` : `id` ; `message_id` → `mailpit_messages.id` **ON DELETE CASCADE** ; `part_id`
  VARCHAR(50) ; UNIQUE (`message_id`, `part_id`) ; `kind` ENUM(`attachment`,`inline`) ; `file_name`,
  `content_type`, `content_id` VARCHAR(255) ; `size` BIGINT UNSIGNED ; `status`
  ENUM(`pending`,`stored`,`too_large`) (index) ; `sha256` CHAR(64) NULL ; `storage_path` VARCHAR(255) NULL ;
  `stored_at` DATETIME(6) NULL.
- `mailpit_message_recipients` : PK (`message_id`, `address`) ; `address` VARCHAR(320) en minuscules ;
  index (`address`, `message_id`) ; **ON DELETE CASCADE**.
- `mailpit_health_pings` : `id` ; `received_at` DATETIME(6) (index) ; `latency_ms`, `pending`, `failed`
  INT UNSIGNED NULL ; `source_ip` VARCHAR(45) ; `label` VARCHAR(255) NULL (migration
  `2026-11-health-pings.sql`).

Requêtes utiles documentées pour l'exploitation (README) : derniers mails, mails d'une adresse (jointure
`mailpit_message_recipients`), pièces d'un mail avec `storage_path`, mails incomplets (`completed_at IS
NULL`), valeur d'un en-tête (`headers->>'$."X-Mailer"[0]'`), derniers pings.

### 6. Fichiers

| Chemin | Contenu |
|---|---|
| `var/messages/<ID>/part-<PartID>` | contenu d'une pièce (nom d'origine en base) |
| `var/messages/.upload-<16 hex>` | envoi en cours (ou interrompu : effacé après 1 h) |
| `var/messages/.maintenance` | timestamp Unix du dernier nettoyage (`0` = à refaire tout de suite) ; verrou `flock` |
| `var/log/api.log`, `api.log.1`, `api.log.lock` | log courant, archive, verrou de rotation |

### 7. Lignes de log (contrat d'exploitation, citées dans README et tutoriels)

`[ip-filter] requête refusée depuis « IP » : M /chemin` · `[auth] jeton absent|invalide : M /chemin` ·
`[auth] jeton[ du relais] dans l'URL (?token=…), ignoré : …` · `[api-auth] jeton du relais refusé depuis
« IP » : …` · `[https] requête en clair refusée depuis « IP » : M /chemin[ ; en-tête Authorization envoyé en
clair : changez ce jeton]` · `[https] GET /chemin en http:// depuis « IP », redirigé ; en-tête
Authorization envoyé en clair : changez ce jeton` · `[messages] corps vide alors que Content-Length annonce N
octets (…) : 413` · `[parts] id/part : empreinte différente (contenu abîmé en route ?)` · `[parts] id/part :
mail supprimé pendant l'envoi de la pièce, fichier effacé|fichier pas effacé (le nettoyage le retirera)` ·
`[prune] purge des anciens mails impossible : …` · `[prune] fichiers de <id> pas tous effacés` ·
`[maintenance] nettoyage impossible : …` · `[maintenance] mails supprimés : …` · `[maintenance] fichiers de
<id> pas tous effacés` · `[maintenance] impossible d'effacer <chemin>` · `[log] archivage de « … » en « … »
impossible : le dossier doit être accessible en écriture par PHP` · `[api] Configuration invalide : …`.

### 8. CLI

`php bin/cleanup.php` : sortie décrite en MNT-06 ; codes de sortie `0` (succès) / `1` (échec ou effacements
impossibles) ; 404 si appelé depuis le web.

---

## Configuration et valeurs par défaut

| Clé `config.php` | Défaut (code) | Valeur de `config.example.php` | Validation (message d'erreur) |
|---|---|---|---|
| `debug` | `false` | `false` | converti en booléen ; `true` = détails d'erreur dans les réponses et pages |
| `base_path` | `''` | `''` | `rtrim('/')`, `/` ajouté devant si absent ; `'/'` → `''` |
| `force_https` | `true` | `true` | booléen strict (« « force_https » doit valoir true ou false ») |
| `log_file` | `null` (log de l'hébergement) | `__DIR__/var/log/api.log` | converti en texte |
| `log_max_size` | `10 * 1024 * 1024` | idem | entier, `0` ou ≥ 1 048 576 (« « log_max_size » doit être un nombre d'octets, 1048576 (1 Mo) minimum, ou 0 (jamais de rotation) ») |
| `db.host`, `db.name`, `db.user` | — (obligatoires) | `xxxxxx.mysql.db`, … | textes non vides (« « db.host » est manquant »…) ; section absente : « la section « db » est manquante » |
| `db.port` | `3306` | `3306` | converti en entier (`'3307'` accepté) |
| `db.password` | `''` | … | converti en texte |
| `webhook.allowed_ips` | `[]` (tout refusé) | `['203.0.113.10']` | liste (« « webhook.allowed_ips » doit être une liste ») ; chaque entrée `trim` puis validée par `IpMatcher` au démarrage |
| `webhook.token` | — (obligatoire) | `REMPLACEZ_PAR_…` (≥ 32 car.) | texte, `trim`, ≥ 32 car. (« « webhook.token » est obligatoire et doit faire au moins 32 caractères (openssl rand -hex 32) ») |
| `webhook.max_body_size` | `8 * 1024 * 1024` | idem | entier ≥ 1 (« « webhook.max_body_size » doit être un nombre d'octets positif ») ; ≤ 16 Mo conseillé (`MEDIUMTEXT`) |
| `webhook.max_attachment_size` | `8 * 1024 * 1024` | idem | entier ≥ 1 |
| `webhook.max_messages` | `4096` | `4096` | entier ≥ 0, `0` = sans limite (« … doit être un entier positif (0 = sans limite) ») |
| `webhook.max_age_days` | `7` | `7` | entier 0..36500, `0` = jamais |
| `webhook.storage_dir` | `<api>/var/messages` | `__DIR__/var/messages` | converti en texte, `/` final retiré |
| `tokens.rate_limit` | `120` | `120` | entier ≥ 0 (hors périmètre ingestion) |
| `app.session_lifetime` | `43200` | `12*60*60` | entier ≥ 60 (Dashboard) |
| `app.timezone` | `Europe/Paris` | idem | identifiant de fuseau connu (Dashboard, page Statut) |
| `proxy.trusted_proxies` | `[]` | `[]` | liste, entrées validées par `IpMatcher` |
| `proxy.header` | `X-Forwarded-For` | idem | texte |

Constantes du code (non configurables) :

| Constante | Valeur | Où |
|---|---|---|
| Longueur minimale du jeton relais | 32 | `Settings::MIN_TOKEN_LENGTH` |
| Taille minimale de log avant rotation | 1 Mio | `Settings::MIN_LOG_MAX_SIZE` |
| HSTS | `max-age=31536000` | `ForceHttpsMiddleware::HSTS` |
| Profondeur JSON mail / ping | 32 / 8 | `CreateMessageAction`, `HealthAction` |
| Taille max du ping | 4096 octets | `HealthAction::MAX_BODY_SIZE` |
| Bornes du ping | latence 3 600 000 ms ; pending/failed 1 000 000 000 | `HealthAction::LIMITS` |
| Pièces par mail | 1000 | `Message::MAX_PARTS` |
| Regex ID / PartID | `^[A-Za-z0-9_-]{1,64}$` / `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` | `Message`, `Part`, `FileStore` |
| Coupe des champs texte d'une pièce | 255 caractères | `Part::fromArray` |
| Coupe des corps | 16 777 215 octets | `MessageRepository::cutBytes` |
| Bloc de lecture d'une pièce | 1 Mio | `FileStore::CHUNK` |
| Droits des dossiers créés | 0700 | `FileStore::ensureDir` |
| Intervalle de nettoyage | 15 min | `Maintenance::INTERVAL` |
| Âge d'un orphelin | 1 h | `Maintenance::ORPHAN_AGE` |
| Paquet / paquets max par passage | 200 / 5 | `Maintenance` |
| Rétention des pings | 48 h | `HealthRepository::RETENTION` |
| Taille de log par défaut | 10 Mio | `LogRotator::DEFAULT_MAX_SIZE` |
| Seuils de la page Statut (lecture) | connecté si ping ≤ 90 s ; créneaux de 5 min | `Dashboard/HealthReport` (autre inventaire) |

Incohérences de documentation relevées :

- `config.example.php` (commentaire de `allowed_ips`) conseille d'ajouter l'IPv6 du serveur « que Mailpit
  utilisera en priorité », alors que le README dit de ne **pas** la mettre (adresse temporaire, Podman en
  IPv4 seulement).
- README Dépannage : « config invalide, détail dans `var/log/api.log` » est faux pour les erreurs de
  `Settings` (voir SOC-05).
- `SettingsTest::testDefaults` : message d'assertion « 120 requêtes par minute » alors que c'est toutes
  les 2 minutes (texte seulement).

---

## Tests existants

Infrastructure (`tests/Support`) : `AppTestCase` construit l'application complète (`Kernel::create`) et
fabrique des requêtes PSR-7 **HTTPS par défaut** (`HTTPS=on`, port 443, hôte `api.test`) ; constantes
`RELAY_IP = 203.0.113.10`, `OTHER_IP = 198.51.100.7`, `RELAY_TOKEN = jeton-du-relais-0123…`,
`MAX_BODY_SIZE = 64 Kio`, `MAX_PART_SIZE = 1024` ; config de test `max_messages = 0`, `max_age_days = 0`,
`log_max_size = 0`, log dans `sys_get_temp_dir()/mailpit-api-tests.log`, stockage dans un dossier temporaire
par test. `DatabaseTestCase` : base MySQL de test **vidée** avant chaque test (`schema.sql` réimporté,
nom contenant `test` obligatoire), test « skipped » si base injoignable (échec en CI grâce à
`--fail-on-skipped`) ; fabrique `payload($id, $to, $parts, $created)` (mail complet type relais) et
`createListToken()`. `TempDir` (dossiers, liste des fichiers en ignorant `.maintenance`),
`OnFirstReadStream` (déclenche une action à la première lecture du corps : simule une suppression
concurrente), `FakeWaitClock`. `phpunit.xml.dist` : `failOnRisky/Warning/Deprecation/Notice`,
`error_reporting=-1`, suites `unit`, `integration`, `http`. CI GitHub Actions : PHP 8.5 + service MySQL 8.4.

Ces tests sont la base des tests de non-régression V2 (à porter en ExUnit / `Phoenix.ConnTest`, avec une
base de test et un dossier temporaire).

### `tests/Http/RelayRoutesTest.php` (routes du relais)

- IP interdite → 403 `{"error":"Forbidden"}` **avant** le jeton, même avec le bon jeton ; rien en base ; idem pour une pièce.
- IPv4 mappée `::ffff:203.0.113.10` acceptée (201).
- Jeton absent → 401 + `WWW-Authenticate: Bearer` + `{"error":"Unauthorized"}` ; mauvais jeton → 401 ; rien en base.
- `?token=<vrai jeton>` sans en-tête → 401 (mail et pièce) ; `?token=autre` + en-tête valide → 201 ; `Mailpit-Label` stocké.
- `Content-Type: text/plain` → 415 avec message exact ; `Application/JSON; charset=utf-8` → 201.
- JSON tronqué → 400 `JSON invalide`.
- `Content-Length` > limite → 413 `{"error":"corps de requête trop volumineux","max_body_size":65536}` sans lire ; corps réel trop gros sans `Content-Length` → même 413 ; rien en base.
- Corps vide avec `Content-Length: 30000` → 413 avec message « corps de requête vide… » et limite ; ligne de log `[messages] …` ; avec `max_body_size` = 2 × `post_max_size` → limite renvoyée = `post_max_size` ; corps vide sans `Content-Length` → 400.
- `Truncated: true` → 201, colonne `truncated = 1`, exposé `"truncated": true` dans `GET /v1/messages` et `GET /v1/messages/{id}` (jeton du relais) ; `Truncated: "oui"` → 422 message exact.
- `ID` absent → 422 message exact ; corps liste → 422.
- Création puis renvoi identique : 201 `{"id":"m1","status":"created","complete":true,"missing":[],"too_large":[]}` puis 200 `duplicate` ; `payload` sans `Text`/`HTML`/`Headers` ; `source_ip` = IP du relais.
- Parcours complet : 3 pièces (`2`, `1.3`, une trop grosse `4`) → `missing ["2","1.3"]`, `too_large ["4"]` ; pièce 2 → 201 état partiel exact ; pièce 1.3 avec empreinte en **majuscules** → 201 `complete: true` ; fichiers `m1/part-1.3`, `m1/part-2` au bon contenu ; `completed_at` rempli ; renvoi de la pièce → 200 `already-stored` ; renvoi du mail → 200, `missing []`.
- Mauvaise empreinte → 422 message exact, **aucun fichier même temporaire**, pièce toujours `pending` ; en-tête absent → 422 message exact.
- Conflits : pièce `too_large` → 409 ; même pièce avec un autre contenu → 409, fichier inchangé.
- Mail ou pièce inconnus → 404 (message exact) ; PartID invalide (`abc`) → 404.
- Pièce : mauvais Content-Type → 415 ; contenu > limite (taille annoncée fausse) → 413, aucun fichier.
- Mail supprimé pendant l'envoi d'une pièce (`OnFirstReadStream`) → 404 message exact, aucun fichier, dossier supprimé, log `[parts] m1/2 : mail supprimé pendant l'envoi de la pièce, fichier effacé`.
- `max_messages = 2` : au 3e mail, le 1er est supprimé (base et dossier).
- URL inconnue → 404 JSON avec `message` ; `PUT /v1/messages` → 405.

### `tests/Http/HealthRoutesTest.php`

- Ping enregistré : 200, `status: ok`, `time` au format `…T…\.\d{3}Z`, proche de l'heure courante ; ligne avec latence, pending, failed, `source_ip`, label ; même instant (ms) que la réponse.
- Champs `null`, absents, `{}` avec charset, champ inconnu ignoré → lignes avec `NULL`.
- Seul le relais : IP → 403 avant tout ; mauvais jeton → 401 ; `?token=` → 401 + `WWW-Authenticate` ; jeton développeur → 401 ; `GET /v1/health` → 405 ; aucune ligne.
- Pings invalides (fournisseur de données) : JSON invalide 400 ; tableau `[1,2]` 422 ; texte 422 ; latence négative / décimale / trop grande 422 ; pending en texte 422 ; failed booléen 422 ; JSON trop profond (9 niveaux) 400 ; message attendu vérifié ; aucune ligne.
- Content-Type texte → 415 ; corps > 4096 → 413 message exact ; `Content-Length: 5000` → 413.
- Pings de plus de 48 h supprimés (49 h supprimé, 47 h gardé).
- Le ping déclenche le nettoyage (mail de 8 jours supprimé) ; nettoyage impossible (`.maintenance` remplacé par un dossier) → ping quand même 200 et ligne `[maintenance] nettoyage impossible`.

### `tests/Http/ForceHttpsTest.php`

- GET/HEAD en clair (`/v1/app/signin`, `/v1/app`, `/v1/messages?…`, URL inconnue) → 301 vers `https://api.test<chemin>`, sans HSTS.
- POST mail en clair avec bon jeton et bonne IP → 403 message exact, rien en base, log `[https] requête en clair refusée depuis « 203.0.113.10 » : POST /v1/messages ; en-tête Authorization envoyé en clair : changez ce jeton`, jeton absent du log ; pièce en clair → 403, pièce toujours `pending` ; `DELETE` et `POST /v1/app/signin` en clair → 403.
- Réponses HTTPS (POST relais, GET développeur 401, 404) → HSTS `max-age=31536000`.
- Proxy de confiance : `X-Forwarded-Proto: https` depuis le proxy (en http) → 201 + HSTS ; `X-Forwarded-Proto: http` depuis le proxy → 301 ; `X-Forwarded-Proto: https` d'un client quelconque → 301.
- `base_path = /api` gardé dans la redirection (`https://api.test/api/v1/app/signin?x=1`).
- `force_https = false` → 201 en clair, pas de HSTS.

### `tests/Http/ErrorResponsesTest.php`

- Erreurs d'API en JSON : mail inconnu `{"error":"mail inconnu"}` 404 ; URL inconnues (dont `/v1/application`, `/v1/apps/messages`, `/`) 404 JSON avec `message`, sans CSP ; `PUT /v1/messages` 405 avec `Allow` contenant `GET`.
- Base injoignable → 500 JSON sans `SQLSTATE`.
- Page d'erreur HTML du Dashboard sous `/api/v1/app/…` avec `base_path`, JSON hors de ce préfixe.

### `tests/Http/MaintenanceRoutesTest.php`

- Nettoyage au plus toutes les 15 min, déclenché par un mail : vieux mail (8 j) et ses pièces, fichier `.upload-…` et dossier orphelin de plus d'1 h supprimés ; réponse du relais inchangée ; `.maintenance` mis à l'heure ; moins de 15 min après, rien ; l'envoi d'une pièce le déclenche aussi.
- Requêtes refusées (401, 403) et GET développeur ne créent pas `.maintenance` ; un mail accepté le crée.
- Erreur de nettoyage → 201 quand même + log.
- `max_age_days = 0` garde un mail de 400 jours, le nettoyage a bien eu lieu.

### `tests/Http/LogRotationTest.php`

- Log plein → archivé en `.1` (archive précédente remplacée), la ligne `[auth] jeton invalide` va dans le nouveau fichier (< 1 Kio).
- Log sous la limite gardé, ligne ajoutée.
- Rotation impossible → requête servie (201) et ligne `[log] archivage … impossible`.

### `tests/Unit/Log/LogRotatorTest.php`

Sous la limite : rien (ni archive ni verrou) ; à la limite : archivé, fichier absent jusqu'à la prochaine écriture, pas de seconde rotation ; archive précédente remplacée (une seule) ; fichier ou dossier absent : rien ; `null` : rien, `error_log` inchangé ; `0` : jamais ; défaut 10 Mio ; verrou pris → `Busy` puis `Rotated` ; rename impossible → `Failed` sans exception ; verrou impossible → `Failed` ; `start()` archive puis écrit dans le nouveau fichier ; `start()` journalise l'échec ; **8 processus simultanés** (fixture `tests/Fixtures/rotate-log.php`) : une seule rotation, aucune ligne perdue, archive = ancien log.

### `tests/Unit/Middleware/ForceHttpsMiddlewareTest.php`

Redirections GET/HEAD (paramètres gardés, port non standard retiré, racine), sans HSTS, sans appel de la suite ; POST/PUT/PATCH/DELETE/OPTIONS → 403 corps exact, pas de `Location`, pas de HSTS, suite non appelée, log sans « changez ce jeton » ; jeton en clair journalisé sans sa valeur (POST et GET redirigé), GET sans jeton non journalisé ; GET sans hôte → 403 ; HTTPS=on, port 443, proxy de confiance → passe avec HSTS ; `X-Forwarded-Proto` d'un client ignoré ; proxy annonçant `http` → 301 ; HSTS existant conservé.

### `tests/Unit/Middleware/TokenAuthMiddlewareTest.php`

Extraction du Bearer (11 cas : casse, espaces, `HTTP_AUTHORIZATION`, `REDIRECT_HTTP_AUTHORIZATION`, priorité de l'en-tête, absent, Basic, vide, espace interne, sans « Bearer ») ; 10 cas d'autorisation dont tous les `?token=` (bon, faux, vide, tableau, avec en-tête bon/mauvais) ; journal de l'avertissement sans la valeur, avec/sans conseil de changer le jeton, aucun avertissement sans `?token`.

### `tests/Unit/Http/*`

- `ClientIpResolverTest` : 11 cas (sans proxy, en-tête ignoré, chaîne de droite à gauche, fausse IP à gauche ignorée, tout proxys, valeur illisible, IPv6, espaces), en-tête personnalisé (`X-Real-IP`), `fromTrustedProxy`, sans `REMOTE_ADDR`.
- `HttpsDetectorTest` : 19 cas (HTTPS=on/1/off/OFF/vide, port 443/80/8080, URL https, `X-Forwarded-Proto` client vs proxy, majuscules, dernière valeur, valeur inconnue), plages de proxys IPv4/IPv6/mappée.
- `IpMatcherTest` : 24 cas de correspondance (CIDR à bits partiels, /0, /32, IPv6 réécrite, /57, mappée dans les deux sens, familles différentes, vide, illisible, adresse avec plage) ; 9 entrées invalides avec message.
- `SystemWaitClockTest` : horloge de l'attente (routes développeurs).

### `tests/Unit/Mailpit/*`

- `MessageTest` : résumé Mailpit (conversion UTC, précision µs), mail complet, minimum (`ID` + `Created`), listes `null` → vides, `Headers` vide, date zéro de Go ignorée, drapeau `Truncated`, `Size` flottant accepté ; **30 cas invalides** avec message exact (voir Contrats).
- `PartTest` : pièce valide, champs texte facultatifs, coupe à 255 caractères (multi-octets), 16 cas invalides avec message.
- `AddressTest`, `AddressPatternTest`, `DomainTest`, `PrefixTest` : normalisation et validation (détaillés dans les autres inventaires ; `Address::normalize` sert à l'ingestion).

### `tests/Unit/SettingsTest.php`

Valeurs par défaut complètes ; toutes les valeurs (trim du jeton et des IP, `base_path`, port en texte, `/` final du stockage) ; rotation désactivable ; rate limit désactivable ; `base_path` avec `/` ; **28 configurations invalides** avec message ; `config.example.php` se charge et a les bonnes valeurs.

### Intégration (base réelle)

- `MaintenanceTest` : suppression par âge (base + dossiers, mails sans pièce compris) ; `max_age_days = 0` ; purge au-delà de `max_messages` ; seuls les `.upload-` de plus d'1 h (autres fichiers cachés intacts) ; orphelins (dossier fantôme, dossier vide, dossier récent gardé, fichier non référencé ancien/récent, dossier au nom invalide intact) ; dossier en majuscules d'un mail connu gardé ; intervalle de 15 min, date future ou illisible, `run()` sans intervalle ; verrou pris par un autre → rien ; passage inachevé (paquets) refait aussitôt ; `runIfDue` ne lève jamais (base injoignable, `.maintenance` en dossier) ; texte exact du résumé.
- `MessageRepositoryTest` (partie ingestion) : création sans pièce (destinataires normalisés `Alice@Test.fr ` → `alice@test.fr`, label, `source_ip`, `created_at`, `completed_at`) ; doublon ; résumé puis complet (`updated`), complet puis résumé (`duplicate`, rien effacé) ; les 5 combinaisons tronqué/complet/résumé ; pièces `pending`/`too_large`, `findPart` ; `markPartStored` jusqu'à complétude, taille réelle ; renvoi qui garde les pièces stockées ; complétude remise à zéro par une nouvelle pièce ; `prune` (garde les plus récents, cascade, par paquets, `0`) ; `markPartStored` après suppression → `null` ; `deleteReceivedBefore` (fuseaux, bornes strictes, paquets) ; `storedPaths`.
- `HealthRepositoryTest` : enregistrement en UTC avec µs, lecture `since` (bornes), `lastBefore`, `purgeBefore`, label coupé à 255 caractères.

### Non couverts (à ajouter en V2)

- Concurrence réelle de deux envois de la même pièce, ou d'un mail et de sa purge (couvert seulement par simulation).
- `fsync` / disque plein (`écriture incomplète`) : aucun test.
- Requête `OPTIONS` sur l'API (200 hérité de Slim).
- Erreur de démarrage journalisée au bon endroit (SOC-05).
- `bin/cleanup.php` (sortie et codes de retour) : aucun test automatisé.
- `.htaccess` : vérifiés seulement à la main (README « Tester »).

---

## Impacts V2 (Postfix / Elixir / Phoenix)

### Postfix à la place de Mailpit

**Ce qui change**

- Plus de base Mailpit ni d'API Mailpit : les champs aujourd'hui **calculés par Mailpit** doivent l'être par le
  relais Elixir (ou par l'API à partir du MIME brut) : `ID` (stable et unique, valide pour la regex
  `^[A-Za-z0-9_-]{1,64}$` : ID de file Postfix, ULID, UUID…), `Created` (heure de réception SMTP),
  `Snippet` (Mailpit : 200 octets du texte, puis `...`), `Size`, `Attachments`, `Tags` (concept Mailpit, sans
  équivalent), `Username` (SASL : `${sasl_username}` côté Postfix), `ReturnPath`, `MessageID`, `Date`,
  `Headers` (multivaleurs), `PartID` (numérotation MIME de Mailpit « 1.2 »).
- `Mailpit-Label` / `MP_LABEL` → libellé d'instance du relais (renommer l'en-tête, garder la colonne).
- Le ping `pending`/`failed` doit être redéfini : file Postfix (`postqueue -j`, `deferred`), messages refusés
  définitivement (file `hold`, dossier de rejets du relais…).
- Le tag `relay-failed` et `retry-failed.php` (Mailpit) disparaissent : il faut un nouvel emplacement pour
  les refus définitifs (et une commande pour les relancer).
- L'alignement de rétention `MP_MAX_MESSAGES`/`MP_MAX_AGE` n'a plus de sens : Postfix ne garde rien une fois
  livré, l'API est le **seul** stockage.

**Ce qui devient plus simple**

- La durabilité côté source est assurée par la file Postfix (transport `pipe`/LMTP vers le relais : code
  temporaire → Postfix réessaie) ; le protocole « complet seulement quand `complete: true` » reste la règle
  d'acquittement.
- Possibilité d'envoyer (ou d'archiver) le `.eml` brut et de supprimer la troncature.

**Ce qui devient difficile**

- Stabilité de l'ID entre deux tentatives Postfix (l'idempotence de l'API repose entièrement sur l'ID).
- Parsing MIME fidèle en Elixir (encodages, `multipart/related`, `cid:`, noms de fichiers RFC 2231/2047) pour
  produire les mêmes `Text`, `HTML`, `Headers`, `Parts` que Mailpit.

### Relais en Elixir

- Doit respecter le **contrat HTTP** d'ingestion (ou un contrat V2 versionné) et la même table
  « définitif vs transitoire » (MSG/PART, §Contrats 1).
- Le processus de ping indépendant (`heartbeat`) devient un processus OTP supervisé.
- Si relais et API tournent sur la même machine (ou le même cluster BEAM), le filtre IP (127.0.0.1),
  l'exigence HTTPS (exception `localhost` déjà prévue côté relais) et même le passage par HTTP sont à
  réexaminer.

### API en Elixir + Phoenix

**Ce qui change / devient obsolète**

- **Hébergement** : OVH Perso n'exécute pas la BEAM. `.ovhconfig`, les deux `.htaccess`, `var/.htaccess`,
  l'envoi FTP, le contournement `HTTP_AUTHORIZATION`, la détection du corps vidé par `post_max_size`, la
  détection HTTPS par `SERVER_PORT=443`, `display_errors`, `composer install --no-dev` deviennent
  obsolètes. Les exigences qu'ils portaient (rien de sensible servi, HTTPS, en-têtes de sécurité, jeton
  jamais perdu en route) passent dans le reverse proxy et/ou des plugs.
- `LogRotator` → handler de log OTP avec rotation (`max_no_bytes`, `max_no_files`) ou journald.
- `MaintenanceMiddleware` + `.maintenance` + `flock` → `GenServer` périodique (ou Oban/Quantum) ; verrou en
  base (`GET_LOCK` MySQL / `pg_advisory_lock`) si plusieurs nœuds.
- `bin/cleanup.php` → tâche `mix` ou `bin/<release> eval "Amnesic.Maintenance.run()"`.

**Ce qui devient plus simple**

- Lecture du corps en flux avec limite (`Plug.Conn.read_body/2` et `:length`/`:read_length`), écriture
  disque + SHA-256 incrémental (`:crypto.hash_init/update/final`), `File.rename/2`, `:file.sync/1`.
- Nettoyage et purge des pings dans un processus de fond, hors du chemin des requêtes.
- Comparaison en temps constant (`Plug.Crypto.secure_compare/2`).

**Ce qui devient difficile**

- **Ordre « HTTPS → IP → jeton → lecture du corps »** : par défaut `Plug.Parsers` est dans l'`Endpoint`, donc
  **avant** le routeur : le JSON serait lu et décodé avant l'authentification (et `Plug.Parsers` lève
  `RequestTooLargeError` au-delà de son `:length`, 8 000 000 octets par défaut, sans le `max_body_size`
  attendu par le relais). Il faut sortir les parseurs de l'endpoint (ou les contourner sur les routes du
  relais) et lire le corps à la main après les plugs d'auth.
- **`Plug.SSL`/`force_ssl`** : redirige aussi les POST (307, à vérifier) et croit `X-Forwarded-Proto` sans
  notion de proxy de confiance : un plug maison est nécessaire pour garder 301/403/HSTS et la logique proxy.
- **Upsert** : la distinction `created`/`updated`/`duplicate` repose sur les « affected rows » de MySQL
  **sans** `CLIENT_FOUND_ROWS` et sur l'ordre d'évaluation des affectations de `ON DUPLICATE KEY UPDATE`
  (calcul de `truncated` en premier). Avec MyXQL (option `found_rows`, activée par défaut selon nos
  souvenirs : à vérifier) un « rien n'a changé » compterait 1 comme une création. Sur PostgreSQL, il faudra
  `ON CONFLICT … DO UPDATE … WHERE … IS DISTINCT FROM …` + `RETURNING (xmax = 0)` ou une transaction
  explicite `SELECT … FOR UPDATE` puis `INSERT`/`UPDATE`.
- **Collation** : unicité de `mailpit_id` insensible à la casse (MySQL `ai_ci`) ; en PostgreSQL, sensible à la
  casse par défaut.
- **Validation JSON** : Jason n'a pas de limite de profondeur (V1 : 32 et 8) ; les entiers n'ont pas de
  borne en Elixir (risque de dépassement `BIGINT UNSIGNED`) ; distinguer entier/flottant (`Size` du mail
  accepte `1234.0`, `Size` d'une pièce non) ; parser les dates ISO 8601 avec nanosecondes (format Go de
  Mailpit) et décider du sort des formats relatifs que PHP acceptait.
- **Format des erreurs** : `{"error":"…"}` et `{"message":"404 Not Found"}` (Slim) à reproduire au lieu du
  format Phoenix par défaut, avec les **mêmes messages français**.
- **IP** : `conn.remote_ip` est un tuple Erlang ; l'IPv4 mappée `{0,0,0,0,0,65535,a,b}` doit être ramenée à
  l'IPv4 ; CIDR à implémenter ou bibliothèque ; chaîne `X-Forwarded-For` de droite à gauche.
- **Horloges** : V1 mélange horloge MySQL (`received_at`, `completed_at`, `stored_at`) et horloge PHP (pings,
  `created_at` venant de la source). Choisir une source unique en V2 (horloge applicative en UTC) et
  documenter l'écart pendant la transition.

---

## Risques et questions ouvertes

1. **Hébergement de l'API V2** : où tourne Phoenix (VPS Debian 13 + Podman comme le serveur de mails ?
   même machine que Postfix ?) Si l'API quitte OVH Perso, la base MySQL mutualisée d'OVH
   (`xxxxxx.mysql.db`) n'est en principe joignable que depuis l'hébergement OVH (à vérifier) : migration
   de base obligatoire (MySQL auto-hébergé ou PostgreSQL ?).
2. **Migration des données** : mails (rétention 7 jours : bascule avec perte acceptable ?), fichiers de
   `var/messages/`, pings, et surtout les données hors ingestion (comptes, organisations, jetons) ; renommage
   des tables `mailpit_*` et des colonnes `mailpit_id`/`mailpit_label`.
3. **Contrat d'ingestion** : garde-t-on le protocole JSON + pièces séparées + SHA-256, ou passe-t-on à l'envoi
   du MIME brut (parsing côté API) ? Garde-t-on la négociation de troncature (`413` + `max_body_size`) ?
   Faut-il versionner (`/v2/messages`) pour faire coexister ancien et nouveau relais pendant la bascule ?
4. **Identifiant du mail V2** : source (ID de file Postfix, ID généré par le relais), stabilité entre
   tentatives, unicité, compatibilité regex/longueur 64/sensibilité à la casse. Les URL du Dashboard et du SDK
   utilisent cet ID.
5. **`PartID`** : garder la numérotation MIME de Mailpit (URL `/parts/{partId:[0-9.]+}`, noms de fichiers,
   anciens mails) ou en définir une nouvelle compatible avec la regex ?
6. **Champs Mailpit sans équivalent** (`Tags`, `Snippet`, `Username`, `Size`) : calculés par le relais, par
   l'API, ou abandonnés ? Le SDK et les routes développeurs exposent `tags`, `snippet`, `username`, `label`,
   `size`, `attachments` (contrat public à vérifier dans l'inventaire SDK).
7. **Sémantique de `pending`/`failed`** dans le ping et la page Statut avec Postfix.
8. **Filtre IP et HTTPS** entre relais et API s'ils sont co-localisés : garder (défense en profondeur) ou
   remplacer (socket Unix, réseau interne, mTLS) ?
9. **Plusieurs nœuds Phoenix ?** Si oui : verrou distribué pour la maintenance, stockage des pièces partagé
   (disque local aujourd'hui).
10. **Comportements accidentels** à trancher : `OPTIONS` → 200 (Slim) ; `{}` sur `POST /v1/messages` →
    « le corps doit être un objet JSON » ; `[]` accepté sur `/v1/health` ; dates relatives acceptées par
    PHP ; `Size` flottant tronqué ; `From` donné en liste accepté silencieusement ; unicité insensible à la
    casse ; `payload` et `source_ip` jamais relus.
11. **Écarts doc/code** à corriger : SOC-05 (log des erreurs de configuration), commentaire IPv6 de
    `config.example.php`.
12. **Rotation du jeton relais** : un seul jeton aujourd'hui ; la V2 peut accepter deux jetons pendant un
    changement (sans perte, sans 401).
13. **Limites de taille** : `max_body_size` 8 Mo et `max_attachment_size` 8 Mo étaient dictées par OVH
    (`post_max_size`) et MySQL (`MEDIUMTEXT` 16 Mo) ; à revoir selon le nouveau stockage (corps en fichiers ?
    `LONGTEXT`/`TEXT` Postgres ?), ainsi que la limite de 1000 pièces et de profondeur JSON.
14. **Préfixes de log** (`[auth]`, `[ip-filter]`, `[https]`, `[maintenance]`…) cités dans la documentation et
    les tutoriels : les garder à l'identique ou mettre la documentation à jour en même temps.
15. **Tests de non-régression** : porter en priorité les cas listés ci-dessus (codes, messages exacts, ordre
    des contrôles, fusion tronqué/complet, suppression concurrente, orphelins, intervalle de 15 min) ; ajouter
    les cas non couverts (concurrence réelle, disque plein, CLI).
