# Étape 3.1 — Projet, configuration et journal

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [001-06](001-06-socle-elixir-et-ci.md) (squelette `v2/api`, CI), [001-03](001-03-specification-du-contrat-v1.md) (registre des écarts) · **Taille** : M

## Objectif

L'application Phoenix de `v2/api` ne démarre qu'avec une configuration valide. Toute requête, même sans route, reçoit la forme d'erreur V1 : JSON hors du Dashboard, HTML sous `base_path + /v1/app`. Le journal reprend les préfixes V1 et ne contient jamais de secret, même au niveau debug.

## Existant V1

- **Configuration** : tableau PHP [`api/config.example.php`](../../../api/config.example.php), validé à chaque requête par [`api/src/Settings.php`](../../../api/src/Settings.php) (SOC-02). Les messages d'erreur sont précis, par exemple « « webhook.token » est obligatoire et doit faire au moins 32 caractères (openssl rand -hex 32) ». Une configuration invalide donne `500 {"error":"Erreur de configuration du serveur"}` sur toute requête ([`api/public/index.php`](../../../api/public/index.php), SOC-01). La ligne `[api] Configuration invalide : <message>` part dans le journal par défaut de l'hébergement, pas dans `var/log/api.log` : c'est l'écart SOC-05.
- **Défauts** :
  - `debug` false, `base_path` `''`, `force_https` true ;
  - `log_max_size` 10 Mio : 1 Mio minimum, 0 = jamais ;
  - `webhook.max_body_size` et `max_attachment_size` 8 Mio ;
  - `max_messages` 4096 (0 = sans limite) ;
  - `max_age_days` 7 (de 0 à 36500) ;
  - `storage_dir` `var/messages`, `/` final retiré ;
  - `tokens.rate_limit` 120 (0 = sans limite) ;
  - `app.session_lifetime` 43200 (60 minimum) ;
  - `app.timezone` `Europe/Paris` (fuseau inconnu refusé) ;
  - `proxy.trusted_proxies` `[]`, `proxy.header` `X-Forwarded-For` ;
  - `webhook.allowed_ips` : liste, vide par défaut.
- **`base_path`** : `rtrim('/')`, `/` ajouté devant, `/` seul devient `''`. Toutes les routes sont sous `base_path + /v1` (R-PREFIX).
- **JSON** : [`api/src/Http/Json.php`](../../../api/src/Http/Json.php) envoie `Content-Type: application/json` sans charset. Les accents et `/` ne sont pas échappés (ERR-01).
- **Erreurs** : [`api/src/Http/ErrorHandler.php`](../../../api/src/Http/ErrorHandler.php) et [`api/src/Dashboard/ErrorPage.php`](../../../api/src/Dashboard/ErrorPage.php).
  - Erreurs prévues : `{"error":"…"}`.
  - Erreurs Slim : `{"message":"404 Not Found"}`, `{"message":"405 Method Not Allowed"}` + `Allow`, `{"message":"500 Internal Server Error"}` (ERR-03).
  - HTML si le chemin décodé vaut `base_path + /v1/app` ou commence par ce préfixe suivi de `/`, donc `/v1/%61pp` compte aussi (R-ERR-HTML-JSON).
  - Les 404 et 405 ne sont pas journalisés (LOG-03).
  - Le détail de l'exception n'est affiché qu'avec `debug`.
  - `OPTIONS` reçoit `200` sur l'API, à cause d'un héritage de Slim, et le vrai code sur le Dashboard (ERR-04, R-405).
  - La page 500 cite `var/log/api.log`.
- **Routes** ([`api/src/Kernel.php`](../../../api/src/Kernel.php)) :
  - relais : `POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}`, `POST /v1/health` ;
  - développeurs : `GET /v1/messages`, `GET|DELETE /v1/messages/{id}`, `GET|DELETE /v1/addresses` ;
  - `GET /v1/messages/{id}` n'a pas de contrainte de route, pour donner `404` et jamais `405` (SHOW-03). Une barre oblique finale donne `404`.
- **Journal** : `error_log()` vers `log_file`, avec rotation à chaque requête (LOG-01, LOG-02). Préfixes relevés : `[account]`, `[api-auth]`, `[api]`, `[auth]`, `[dashboard]`, `[delete]`, `[https]`, `[ip-filter]`, `[log]`, `[maintenance]`, `[messages]`, `[organizations]`, `[parts]`, `[prune]`, `[signin]`, `[signup]`, `[users]`. Aucune valeur de jeton n'est écrite (LOG-04).
- **Tests** : [`SettingsTest`](../../../api/tests/Unit/SettingsTest.php) (28 configurations invalides, défauts, `base_path`, `config.example.php` valide par `testExampleConfigIsValid`), [`ErrorResponsesTest`](../../../api/tests/Http/ErrorResponsesTest.php), [`LogRotatorTest`](../../../api/tests/Unit/Log/LogRotatorTest.php).

## Travail à réaliser

1. **Projet.** Partir du squelette de [001-06](001-06-socle-elixir-et-ci.md) : application `:amnesic`, modules `Amnesic` et `AmnesicWeb` (noms confirmés en 001-06). Retirer de l'Endpoint `Plug.Parsers`, `Plug.MethodOverride` et `Plug.Session` : les parseurs vont dans le pipeline `:dashboard` du Jalon 5 ([5.2](005-02-sessions-csrf-et-flash.md)), et la lecture bornée du corps des routes JSON en [004-02](004-02-validation-et-limites-de-taille.md). Garder `Plug.Head`. Retirer `Plug.RequestId`, qui ajoute un en-tête hors contrat, et `Plug.Static` : les assets du Dashboard sont servis par un contrôleur dédié, sur une table fixe ([005-01](005-01-gabarit-design-system-et-securite.md)).
2. **Configuration.** Écrire `Amnesic.Config.load!/1`, fonction pure appelée depuis `config/runtime.exs`. Elle lit l'environnement, applique les défauts V1 et lève une erreur au premier problème, avec le texte V1 adapté au nom de la variable.

   | `config.php` | Variable V2 (proposée, figée ici) | Règle |
   |---|---|---|
   | `debug` | `API_DEBUG` | `true`/`false`, défaut `false` |
   | `base_path` | `API_BASE_PATH` | normalisation V1 |
   | `force_https` | `API_FORCE_HTTPS` | défaut `true` |
   | `db.*` | `DATABASE_URL` | obligatoire |
   | `webhook.token` | `API_RELAY_TOKENS` | `libellé:jeton` séparés par des virgules, D23 ; chaque jeton nettoyé des espaces et ≥ 32 caractères ; libellés uniques |
   | `webhook.allowed_ips` | `API_RELAY_ALLOWED_IPS` | liste vide = tout refusé ; chaque entrée validée par `IpMatcher` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)) |
   | `webhook.max_body_size`, `max_attachment_size` | `API_MAX_BODY_SIZE`, `API_MAX_ATTACHMENT_SIZE` | octets > 0 |
   | `webhook.max_messages`, `max_age_days` | `API_MAX_MESSAGES`, `API_MAX_AGE_DAYS` | règles V1 |
   | `webhook.storage_dir` | aucune | obsolète : contenu des pièces en base ([D24](001-01-decisions-architecture.md), [3.5](003-05-pieces-jointes-en-postgresql.md)) ; l'API n'écrit aucun fichier |
   | `tokens.rate_limit` | `API_TOKEN_RATE_LIMIT` | entier ≥ 0 |
   | `app.session_lifetime`, `app.timezone` | `API_SESSION_LIFETIME`, `API_TIMEZONE` | 60 minimum ; fuseau connu de la base de fuseaux retenue en [3.4](003-04-schema-postgresql.md) |
   | `proxy.trusted_proxies`, `proxy.header` | `API_TRUSTED_PROXIES`, `API_PROXY_HEADER` | voir [3.2](003-02-https-en-tetes-et-ip-cliente.md) |
   | `log_file`, `log_max_size` | aucune | obsolètes : journald fait la rotation |
   | (nouveau) | `SECRET_KEY_BASE`, `PHX_HOST`, `PORT` | exigés par Phoenix en production |
   | (nouveau) | `API_POOL_SIZE` | entier > 0, défaut 10 : connexions du Repo à PostgreSQL ; réduit en préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)), dans le budget de connexions de [2.4](002-04-serveur-postgresql.md) |
   | (nouveau) | `API_UNIT_NAME` | nom de l'unité systemd de l'instance, cité par la page 500 (point 7) et par `cleanup` ([3.7](003-07-commandes-de-release.md)), et, par son suffixe (ce qui suit `amnesic-api`), par la page Statut de [5.9](005-09-page-statut.md), qui nomme les unités des relais `mailpit-relay<s>` et `amnesic-relay<s>` ; défaut `amnesic-api`, `amnesic-api-preprod` en préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)) |
   | (nouveau) | `API_DASHBOARD_BANNER` | facultative, absente par défaut ; texte brut de 300 caractères au plus, sinon configuration invalide ; bannière de chaque page du Dashboard, définie en [5.1](005-01-gabarit-design-system-et-securite.md) |

   En cas d'échec, la release écrit sur stderr une ligne `[api] configuration invalide : <message>`, sans la valeur fautive si c'est un secret, et s'arrête avec un code non nul. Cela corrige SOC-05. C'est l'écart EC-18 du registre de [001-03](001-03-specification-du-contrat-v1.md). La V1 écrit « Configuration invalide » avec une majuscule : la minuscule, citée aussi par [3.10](003-10-deploiement-et-instance-de-production.md) et le jalon 6, est retenue.

   Les variables d'environnement sont toujours du texte. Une règle V1 « entier, pas texte » devient donc « chiffres seuls » : `API_MAX_MESSAGES=1000` est valide, alors que la V1 refusait `'1000'` ; `5M`, `7d` et `1.5` restent refusés. Les secrets (`API_RELAY_TOKENS`, `DATABASE_URL`, `SECRET_KEY_BASE`) arrivent par des secrets Podman ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
3. **`base_path`.** Plug `AmnesicWeb.Plugs.BasePath` dans l'Endpoint, juste après `ClientIp` et `ForceHttps` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)) : comme en V1, une requête en clair est redirigée ou refusée avant tout routage, même hors préfixe. Il déplace le préfixe de `path_info` vers `script_name` pour que le routeur ne voie que `/v1/…` et que les URL générées le reprennent (à vérifier sur les helpers `~p` de Phoenix 1.8). Hors préfixe, il répond `404` JSON.
4. **JSON.** Helper `AmnesicWeb.Json.send/3` : `put_resp_content_type("application/json", nil)` (sans charset), encodage sans échappement des accents ni de `/`. C'est le défaut de Jason, bibliothèque retenue en [001-06](001-06-socle-elixir-et-ci.md) (à vérifier). Toutes les réponses JSON de l'API passent par lui.
5. **Table des routes.** Déclarer dès maintenant toutes les routes `/v1` de l'API. Leurs actions répondent `501 {"error":"Non implémenté"}` jusqu'au [Jalon 4](004-api-phoenix-routes.md). Pas de contrainte sur `{id}` : la validation est faite dans l'action (SHOW-03). Brancher les pipelines `:relay` (filtre d'IP, [3.2](003-02-https-en-tetes-et-ip-cliente.md)) et `:developer` (vide pour l'instant).
6. **404, 405 et barre finale.** Route attrape-tout en dernier : `Phoenix.Router.route_info/4` est essayé pour chaque méthode. Si une méthode correspond, réponse `405 {"message":"405 Method Not Allowed"}` + `Allow` ; sinon `404 {"message":"404 Not Found"}`. Plug `TrailingSlash` : `request_path` terminé par `/`, ou contenant `//`, → `404`, car Plug ignore ces segments vides. `OPTIONS` sur l'API → `405` + `Allow`, sans aucun en-tête `Access-Control-*` ([D25](001-01-decisions-architecture.md)).
7. **Erreurs.** `AmnesicWeb.ErrorJSON` produit le format Slim (`{"message":"<code> <texte>"}`), et non le format Phoenix `{"errors":{"detail":…}}`. Un plug de format choisit HTML ou JSON selon le chemin décodé (`URI.decode/1` de `request_path`, règle R-ERR-HTML-JSON), avant `render_errors` (comportement de `render_errors` avec un format posé par un plug à vérifier). `AmnesicWeb.ErrorHTML` reste minimal ici, avec un lien « Retour à l'accueil » vers `base_path + /v1/app` ; la mise en page vient en [005-01](005-01-gabarit-design-system-et-securite.md). La page 500 renvoie à `journalctl -u <unité>`, où l'unité est la valeur de `API_UNIT_NAME`, jamais un nom écrit en dur : `amnesic-api` en production, `amnesic-api-preprod` en préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Le détail de l'exception n'est montré qu'avec `API_DEBUG=true`, et jamais de requête SQL ni de `SQLSTATE` (ERR-03 ; base injoignable : ERR-05).
8. **Journal.**
   - Logger sur la sortie standard, captée par journald via Podman ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; format `[$level] $message`, sans horodatage, car journald l'ajoute.
   - Module `Amnesic.Log` : une fonction par préfixe du catalogue ci-dessus, avec le texte V1 de chaque ligne. Il est complété par les étapes qui portent chaque ligne.
   - Niveau `info` en production. Journal d'accès de Phoenix (`Plug.Telemetry`) au niveau `debug`.
   - Ne pas journaliser les `404`/`405` (LOG-03).
   - `config :phoenix, :filter_parameters, ["password", "token", "_csrf_token"]`, filtrage par sous-chaîne (à vérifier).
   - Repo : `log: false` en production, ou requêtes au niveau debug (décision à écrire ici).
   - Rapports de plantage : retirer l'en-tête `authorization` et les paramètres avant qu'un `conn` soit journalisé (`Plug.Conn` dans les métadonnées de Bandit, à vérifier).
9. Compléter au registre de [001-03](001-03-specification-du-contrat-v1.md) les entrées EC-01, EC-02 et EC-18 (tests de cette étape). Les changements d'exploitation du tableau vont au README de `v2/api`.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre |
|---|---|---|
| Jeton du relais ≥ 32 caractères, sinon pas de service (SOC-03) | Idem, pour chaque jeton de `API_RELAY_TOKENS` | — |
| Configuration invalide → `500 {"error":"Erreur de configuration du serveur"}` sur toute requête (ERR-03 de l'inventaire 02) | La release ne démarre pas ; message dans journald | EC-18 |
| Fichier `config.php` | Variables d'environnement | Exploitation (README) |
| `api.log` + rotation à 10 Mio (LOG-01, LOG-02) | journald ; LOG-02 obsolète, car journald fait la rotation | Exploitation (README) |
| `application/json` sans charset, accents et `/` non échappés (ERR-01) | Identique, octet pour octet | — |
| `{"message":"404 Not Found"}`, `405` + `Allow` (ERR-03) | Identique | — |
| `OPTIONS` API → `200` (ERR-04) | `405` + `Allow` ([D25](001-01-decisions-architecture.md)) | EC-01 |
| Erreur HTML sous `/v1/app`, chemin décodé ; JSON ailleurs | Identique | — |
| Barre finale → `404` | Identique | — |
| Ordre des clés JSON | Hors contrat ([D3](001-01-decisions-architecture.md)) | EC-02 |
| Préfixes `[auth]`, `[https]`, `[ip-filter]`… et textes des lignes | Identiques ; horodatage donné par journald | Exploitation (README) : format de ligne |
| Page 500 : « … log de l'API (var/log/api.log) » | Renvoi à `journalctl -u <API_UNIT_NAME>` | Exploitation (README) ; texte posé en [005-01](005-01-gabarit-design-system-et-securite.md) |

## Tests

- **Portés** (ExUnit, CI de `v2/api`) :
  - `SettingsTest` → `Amnesic.ConfigTest` : défauts, toutes les valeurs, normalisation de `base_path`. Chacun des 28 cas invalides est porté avec son message, adapté au type texte des variables (`'1000'`, `'7200'`, `'120'` et `'false'` deviennent valides), ou déclaré obsolète avec sa raison : les 4 cas `db.*` deviennent « `DATABASE_URL` absente ou illisible », les 3 cas `log_max_size` et les assertions sur `storage_dir` (défaut, `/` final retiré) disparaissent avec leurs réglages, et les cas « pas un texte » ou « pas une liste » n'ont plus de sens ;
  - `testExampleConfigIsValid` → le fichier d'exemple des variables publié dans le README de `v2/api` se charge sans erreur et donne les défauts ;
  - `ErrorResponsesTest` : `/v1/inconnue`, `/v1/messages/inconnu/autre`, `/v1/application`, `/v1/apps/messages` et `/` → `404` JSON sans CSP ; `PUT /v1/messages` → `405` avec `Allow` contenant `GET` ; base injoignable → `500` JSON sans `SQLSTATE` ; avec `API_BASE_PATH=/api`, `/api/v1/app/inconnue` → `404` `text/html; charset=utf-8` avec le lien `href="/api/v1/app"` ; `/v1/app/inconnue` hors préfixe → JSON.
- **Nouveaux** :
  - octets exacts d'une réponse JSON contenant `é` et `/` ;
  - `Content-Type` exact ;
  - `/v1/messages/` et `/v1//messages` → `404` ;
  - `OPTIONS /v1/messages` → `405`, `Allow: GET, POST` (ordre à fixer) et aucun `Access-Control-*` ;
  - `/v1/%61pp/inconnue` → HTML ;
  - avec `API_UNIT_NAME=amnesic-api-preprod`, la page 500 cite `journalctl -u amnesic-api-preprod` ;
  - `Plug.Parsers` et `Plug.Static` absents de l'Endpoint (test d'introspection).
- **Journal** : test `capture_log` au niveau debug. Une requête avec `Authorization: Bearer mpt_…`, `?token=…` et un jeton du relais, sur une route qui lève une exception, ne laisse aucune de ces valeurs dans le journal.
- **Démarrage** : job CI qui lance la release construite avec un jeton de 31 caractères, puis un fuseau inconnu. On attend un code non nul et le message attendu sur stderr.

## Critères d'acceptation

- [ ] Les tests ci-dessus passent en CI.
- [ ] Les 28 cas de `SettingsTest` sont chacun portés, adaptés ou déclarés obsolètes avec leur raison, dans une table du README de `v2/api`.
- [ ] `curl -i https://…/v1/inconnue` renvoie exactement `{"message":"404 Not Found"}` avec `Content-Type: application/json`.
- [ ] La correspondance `config.php` → variables est publiée dans le README de `v2/api`, avec les défauts.
- [ ] Les entrées EC-01, EC-02 et EC-18 du registre de [001-03](001-03-specification-du-contrat-v1.md) renvoient aux tests de cette étape ; les changements d'exploitation du tableau sont dans le README de `v2/api`.

## Points d'attention

- `Plug.Parsers` dans l'Endpoint lirait le corps avant les contrôles HTTPS, IP et jeton ([004-01](004-01-authentification-du-relais.md)). Sa limite par défaut de 8 000 000 octets (à vérifier) et son `RequestTooLargeError` ne correspondent pas au `413` du contrat.
- `Phoenix.Router` ne fait pas de `405` natif et ignore la barre finale. Sans les plugs 6, `/v1/messages/` serait servi comme la liste.
- Ecto journalise les paramètres de ses requêtes au niveau debug. Les empreintes `token_hash` n'y sont pas des secrets, mais un futur `INSERT` contenant un haché de mot de passe en serait un : à couvrir par le test du journal. Le contenu d'une pièce, écrit en `bytea` ([3.5](003-05-pieces-jointes-en-postgresql.md)), y serait aussi recopié : plusieurs Mio de mail dans journald. Le test du journal inclut donc l'écriture d'une pièce.
- La configuration est lue une seule fois au démarrage, et non à chaque requête comme en V1. Changer une variable demande un redémarrage, à documenter en [3.9](003-09-release-proxy-tls-et-preproduction.md).
