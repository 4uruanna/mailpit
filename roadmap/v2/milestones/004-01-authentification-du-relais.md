# Étape 4.1 — Authentification du relais

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [3.1](003-01-projet-configuration-et-journal.md), [3.2 — HTTPS, en-têtes et IP cliente](003-02-https-en-tetes-et-ip-cliente.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md) · **Taille** : M

## Objectif

Les trois routes du relais (`POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}` et `POST /v1/health`) ne traitent une requête qu'après trois contrôles, dans cet ordre :
1. HTTPS ([3.2](003-02-https-en-tetes-et-ip-cliente.md)) ;
2. IP autorisée ([3.2](003-02-https-en-tetes-et-ip-cliente.md)) ;
3. jeton du relais.

Aucun octet du corps n'est lu avant. Plusieurs jetons sont acceptés, chacun avec un libellé, et comparés en temps constant ([D23](001-01-decisions-architecture.md)). Changer le jeton d'un relais ne crée plus de fenêtre de `401` [01 AUTH-06 ; 05 R-SEC-03]. Les adresses autorisées sont celles des relais de la machine à la maison, vues à travers le nginx de l'hôte ([D4](001-01-decisions-architecture.md)).

## Existant V1

- **Routage** ([`api/src/Kernel.php`](../../../api/src/Kernel.php), lignes 179 à 181) : `->add($maintenance)->add($relayAuth)->add($ipFilter)`. Le dernier middleware ajouté s'exécute en premier : filtre IP, puis jeton, puis maintenance. `ForceHttpsMiddleware` passe avant tous les autres.
- **[`TokenAuthMiddleware.php`](../../../api/src/Middleware/TokenAuthMiddleware.php)** :
  - un seul jeton, `webhook.token`, d'au moins 32 caractères (SOC-03) ; côté relais, c'est `RELAY_API_TOKEN` ;
  - `bearer()` lit l'en-tête avec la regex `/^Bearer\s+(\S+)\s*$/i`, avec un repli sur `HTTP_AUTHORIZATION` puis `REDIRECT_HTTP_AUTHORIZATION` (Apache et PHP-FPM chez OVH). Si l'en-tête `Authorization` est présent deux fois, `getHeaderLine` joint les valeurs par `, ` et la regex échoue : le jeton est traité comme absent ;
  - la comparaison se fait par `hash_equals` ;
  - si le jeton est absent ou faux, le journal reçoit `[auth] jeton absent : POST /v1/messages` (ou `jeton invalide`). La réponse est `401 {"error":"Unauthorized"}` avec `WWW-Authenticate: Bearer` ;
  - `warnAboutQueryToken` s'exécute avant le contrôle, dès que la clé `token` existe dans la query :
    - texte : `[auth] %s dans l'URL (?token=…), ignoré : seul l'en-tête « Authorization: Bearer … » est accepté : %s %s%s` ;
    - le premier `%s` vaut `jeton du relais` si la valeur est un texte égal au vrai jeton (`hash_equals`), sinon `jeton` ;
    - dans le cas du vrai jeton, le suffixe est `. Il figure maintenant dans les logs d'accès de l'hébergement : changez-le` ;
    - `?token[]=…` n'est jamais pris pour le vrai jeton ;
    - la valeur n'est jamais écrite ;
  - le contrôle a lieu avant toute lecture du corps.
- **Adresses autorisées** : `webhook.allowed_ips` contient « l'IPv4 du serveur Mailpit » ([README, configuration](../../../api/README.md)) : l'API est chez OVH et voit le relais par l'IP publique de la box. La même liste ouvre aussi la lecture de tous les mails au jeton du relais, « pratique pour les tests depuis le serveur Mailpit » ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md)).
- **Maintenance** : [`MaintenanceMiddleware`](../../../api/src/Middleware/MaintenanceMiddleware.php) lance le nettoyage après les requêtes du relais. En V2, cette tâche revient au GenServer de [3.6](003-06-retention-et-maintenance.md) ([D16](001-01-decisions-architecture.md)).
- **Rotation** : changer le jeton ouvre une fenêtre de `401` jusqu'à ce que le relais soit mis à jour (AUTH-06). Le relais ([`relay/src/ApiClient.php`](../../../relay/src/ApiClient.php)) traite `401` et `403` comme passagers et réessaie.
- **Tests V1** :
  - [`TokenAuthMiddlewareTest`](../../../api/tests/Unit/Middleware/TokenAuthMiddlewareTest.php) : 11 cas d'extraction du Bearer et 10 cas pour `?token=` ;
  - [`RelayRoutesTest`](../../../api/tests/Http/RelayRoutesTest.php) : IP refusée (`403`) avant le jeton, IPv4 mappée, `401`, `?token=` ignoré.

## Travail à réaliser

1. **Pipeline `:relay`** du routeur ([3.1](003-01-projet-configuration-et-journal.md)) :
   - ordre : `ForceHttps` (Endpoint), `ClientIp`, `IpFilter`, puis `AmnesicWeb.Plugs.RelayAuth`, ajouté ici après `IpFilter` ;
   - aucun `Plug.Parsers` dans l'Endpoint (retiré en 3.1) ni dans ce pipeline : chaque action lit elle-même son corps ([4.2](004-02-validation-et-limites-de-taille.md), [4.4](004-04-reception-des-pieces.md), [4.5](004-05-ping-de-sante.md)) ;
   - le middleware de maintenance n'est pas porté.
2. **Adresses des relais, vues depuis la machine.** Les relais (PHP de préproduction dès [3.9](003-09-release-proxy-tls-et-preproduction.md), PHP de production après [6.5](006-05-bascule-de-production.md), Elixir au [jalon 7](007-relais-elixir.md)) tournent en conteneurs sur la machine de l'API. Ils joignent le nginx de l'hôte par résolution locale (`AddHost=`, [2.3](002-03-box-dns-et-resolution-locale.md)), jamais par la box.
   - `conn.assigns.client_ip` est l'adresse que nginx transmet dans `X-Forwarded-For`, lue par [3.2](003-02-https-en-tetes-et-ip-cliente.md) derrière `API_TRUSTED_PROXIES` ;
   - `API_RELAY_ALLOWED_IPS` contient le sous-réseau Podman de chaque relais, relevé dans la ligne `[ip-filter]` du premier ping ([3.9](003-09-release-proxy-tls-et-preproduction.md), [7.1](007-01-application-configuration-et-deploiement.md)) ;
   - jamais `IP_DU_SERVEUR` ni le réseau local de la box : une requête qui arrive par Internet reste refusée en `403`, même avec un bon jeton.
3. **Registre des jetons.** Au démarrage, `Amnesic.Relay.load_tokens/1` reçoit de `Amnesic.Config` ([3.1](003-01-projet-configuration-et-journal.md)) la liste `[{libellé, jeton}]` lue dans `API_RELAY_TOKENS`, puis :
   - calcule `:crypto.hash(:sha256, jeton)` pour chaque jeton ;
   - garde en mémoire (`:persistent_term`) la liste `{libellé, empreinte}`, sans le jeton ;
   - fait un upsert de `relay_tokens`, dans la forme fixée par [3.4](003-04-schema-postgresql.md) : `label`, `token_hash` (`Base.encode16(empreinte, case: :lower)`), `token_hint` (4 premiers caractères du jeton), `configured_at`. Il renseigne `removed_at` pour les libellés disparus et le remet à `NULL` pour un libellé revenu ;
   - écrit une ligne `[auth] jetons du relais acceptés : php-preprod, contrat` qui ne contient que les libellés.

   Les libellés suivent [D23](001-01-decisions-architecture.md) : `php-prod`, `php-preprod`, `elixir-prod`, `elixir-preprod`, `contrat`. Deux libellés qui portent le même jeton rendent la configuration invalide. Ce contrôle est ajouté à `Amnesic.Config.load!/1`.
4. **Extraction du jeton**, dans `AmnesicWeb.Bearer.from_conn/1`, partagée avec [4.6](004-06-jetons-et-portee.md) :
   - il faut exactement un en-tête `authorization` (`get_req_header/2`) ;
   - regex `~r/\ABearer\s+(\S+)\s*\z/i` ; sinon `nil` ;
   - pas de repli `HTTP_AUTHORIZATION` : c'est un artefact d'Apache.
5. **Comparaison**, dans `Amnesic.Relay.match(jeton)` → `{:ok, libellé}` ou `:error` :
   - calcul de l'empreinte SHA-256 du jeton présenté ;
   - `Plug.Crypto.secure_compare/2` contre **chaque** empreinte de la liste, sans sortie anticipée (`Enum.reduce`) ;
   - comparer des empreintes de 32 octets évite que la durée dépende de la longueur du jeton : `secure_compare/2` répond `false` tout de suite si les longueurs diffèrent (à vérifier).
6. **Plug `RelayAuth`** :
   - il appelle d'abord l'avertissement `?token=` (point 7), puis `Bearer.from_conn/1` et `Relay.match/1` ;
   - en cas d'échec : `Amnesic.Log.auth_rejected(:absent | :invalid, method, path)` écrit la ligne `[auth]` de la V1, la réponse est `AmnesicWeb.Json.send(conn, 401, %{error: "Unauthorized"})` avec `www-authenticate: Bearer`, puis `halt/1` ;
   - en cas de succès : `assign(conn, :relay_token_label, libellé)`, distinct du libellé d'en-tête `Mailpit-Label` de [4.3](004-03-enregistrement-idempotent.md). Puis `Amnesic.Relay.touch(libellé)` écrit `relay_tokens.last_used_at` au plus une fois par minute, avec `Amnesic.Clock`. Un mémo en ETS évite une requête à chaque appel. Un échec d'écriture est journalisé et ne bloque jamais la requête.
7. **Avertissement `?token=`** :
   - la query est lue par `Plug.Conn.fetch_query_params/1`, qui ne touche pas au corps. Une query mal formée est traitée comme sans `token` (`Plug.Conn.InvalidQueryError` interceptée, à vérifier) ;
   - le texte est celui de la V1, sauf le suffixe du vrai jeton, qui devient `. Il a circulé dans une URL : changez-le` (voir les points d'attention). Le « vrai jeton » est l'un des jetons configurés, comparé comme au point 5 ;
   - nouveauté : le libellé du jeton exposé est ajouté en fin de ligne, `(libellé « php-prod »)`, pour savoir lequel changer. Le suffixe et le libellé sont des écarts de journal, pas de contrat : ils sont notés dans le README de `v2/api`.
8. **Rotation sans `401`**. La procédure est écrite dans le README de `v2/api` :
   1. ajouter `nouveau:<jeton>` à `API_RELAY_TOKENS` (secret Podman, [3.9](003-09-release-proxy-tls-et-preproduction.md)) et redémarrer ;
   2. configurer le relais avec le nouveau jeton ;
   3. vérifier `relay_tokens.last_used_at` du nouveau libellé ;
   4. retirer l'ancien jeton et redémarrer.

   Elle sert à [6.1](006-01-preparation-de-la-v1.md) et [6.5](006-05-bascule-de-production.md) (jeton `php-prod` créé dans Phoenix, puis donné au relais PHP de production), à [7.1](007-01-application-configuration-et-deploiement.md) (jeton `elixir-preprod`), avant la recette de [9.1](009-01-recette-de-bout-en-bout.md) (jeton `elixir-prod`) et à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) (révocation de `php-prod` et `php-preprod`).
9. **Jeton de la suite de contrat** ([1.4](001-04-suite-de-contrat-executable.md), règle R7 de [1.7](001-07-strategie-de-bascule-et-communication.md)). Contre Phoenix, le projet `production` de la suite utilise un jeton de relais dédié, libellé `contrat`, jamais celui d'un vrai relais. Il est ajouté à `API_RELAY_TOKENS` par la procédure ci-dessus le temps d'une recette, puis retiré : en préproduction le temps du rejeu de [4.11](004-11-compatibilite-sdk-et-parite.md) et de la recette de [6.4](006-04-recette-de-preproduction.md) ; en production le temps de la recette de [6.5](006-05-bascule-de-production.md), puis de celle de [9.3](009-03-bascule-de-production.md), révoqué à la clôture de [9.4](009-04-observation-et-vidange.md). Chaque ajout tire une valeur neuve, propre à l'instance visée. Hors de ces fenêtres, il n'existe pas. Contre l'API PHP (jalon 1), la suite reçoit `webhook.token` par `CONTRACT_RELAY_TOKEN`, depuis l'environnement, sans jamais l'écrire.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| HTTPS, puis IP (`403`), puis jeton (`401`) | Identique | — |
| `allowed_ips` = IPv4 publique du serveur Mailpit (API chez OVH) | Sous-réseau Podman de chaque relais, vu à travers nginx sur la même machine | Exploitation (README) ([D4](001-01-decisions-architecture.md)) |
| Un seul jeton `webhook.token` | Plusieurs jetons libellés, chacun d'au moins 32 caractères | Exploitation (README) ([D23](001-01-decisions-architecture.md)) |
| `hash_equals` | `secure_compare/2` sur des empreintes, sur toute la liste | — |
| Mot `Bearer` sans casse imposée, espaces finaux tolérés | Identique | — |
| Repli `HTTP_AUTHORIZATION` et `REDIRECT_HTTP_AUTHORIZATION` | Obsolète (pas d'Apache) | Non visible |
| Deux en-têtes `Authorization` → jeton absent | Identique | — |
| `401 {"error":"Unauthorized"}` + `WWW-Authenticate: Bearer` | Identique | — |
| `?token=` ignoré, ligne `[auth]` sans la valeur | Identique ; suffixe « Il a circulé dans une URL : changez-le », libellé du jeton exposé | Exploitation (README) |
| Contrôle avant toute lecture du corps | Identique, vérifié en boîte noire | — |
| Maintenance déclenchée par les requêtes du relais | GenServer de [3.6](003-06-retention-et-maintenance.md) | Exploitation (README) ([D16](001-01-decisions-architecture.md)) |
| Rotation avec une fenêtre de `401` (AUTH-06) | Rotation sans `401` | Exploitation (README) ([D23](001-01-decisions-architecture.md)) |

## Tests

Portés de la V1, en CI de `v2/api` (`mix test`) :
- **`TokenAuthMiddlewareTest`** : les 11 cas d'extraction du Bearer deviennent une table ExUnit sur `Bearer.from_conn/1`. Les cas de repli `HTTP_AUTHORIZATION` sont retirés et notés obsolètes dans le test.
- **Les 10 cas `?token=`** : absent, vide, faux, vrai (suffixe « Il a circulé dans une URL : changez-le », puis libellé), `token[]=`, avec et sans en-tête valide. Les lignes sont capturées par `ExUnit.CaptureLog`, et aucune ne contient la valeur passée.
- **`RelayRoutesTest`**, sur les trois routes :
  - IP refusée avec un bon jeton : `403`, et aucune ligne `[auth]` (le jeton n'est pas examiné) ;
  - IPv4 mappée `::ffff:203.0.113.10` acceptée ;
  - `401` sans jeton et avec un jeton faux, avec `WWW-Authenticate` ;
  - `?token=<vrai jeton>` sans en-tête : `401`.

Nouveaux :
- **Plusieurs jetons** : deux libellés, chacun accepté, avec `conn.assigns.relay_token_label` correct. Après une rotation simulée (configuration injectée A, puis A+B, puis B), A reçoit `401` et B jamais.
- **Sous-réseau** : `API_RELAY_ALLOWED_IPS=10.89.32.0/24` (exemple de réseau Podman), proxy de confiance posé : une requête transmise pour `10.89.32.5` passe, une requête transmise pour `198.51.100.7` reçoit `403` avec un bon jeton.
- **Jeton de liste refusé** : un jeton `mpt_` valide (créé par `Amnesic.Tokens`, [4.6](004-06-jetons-et-portee.md)) présenté sur une route du relais reçoit `401`, avec la ligne `[auth] jeton invalide`. Seuls les jetons de `API_RELAY_TOKENS` ouvrent ces routes, comme en V1.
- **Temps constant** : `Relay.match/1` fait autant de comparaisons qu'il y a de jetons, même quand le premier correspond (compteur injecté). La revue de code vérifie l'absence de sortie anticipée.
- **Corps jamais lu**, en boîte noire avec un vrai serveur Bandit sur un port libre : la requête annonce `Content-Length: 52428800` sans envoyer de corps. La réponse `401` (jeton faux) ou `403` (IP refusée) arrive en moins d'une seconde.
- **Garde statique** : un test échoue si `Plug.Parsers` apparaît dans l'Endpoint ou dans le pipeline `:relay`.
- **`relay_tokens`** :
  - un démarrage avec deux libellés donne deux lignes, et aucune colonne ne contient le jeton en clair. `token_hash` égale la sortie de `printf %s "$JETON" | sha256sum`, et `token_hint` les 4 premiers caractères du jeton ;
  - un libellé retiré reçoit `removed_at` ;
  - `last_used_at` est écrit au plus une fois par minute (horloge figée puis avancée).
- **Journal** : aucun test de ce module ne laisse de jeton dans les journaux capturés.
- **Suite de contrat** : les cas d'authentification de `relay.md` passent dans `contract-phoenix` ([4.11](004-11-compatibilite-sdk-et-parite.md)).

## Critères d'acceptation

- [ ] Les trois routes du relais passent par `RelayAuth`, après `IpFilter`.
- [ ] Le test en boîte noire « corps jamais lu » est vert en CI.
- [ ] Deux jetons configurés sont acceptés en même temps, et un jeton retiré reçoit `401` au redémarrage.
- [ ] Les lignes `[auth]` reprennent mot pour mot les textes V1, au suffixe du vrai jeton et au libellé près dans l'avertissement `?token=`.
- [ ] `relay_tokens` ne contient aucun jeton en clair.
- [ ] En préproduction, `API_RELAY_ALLOWED_IPS` ne contient que le sous-réseau du relais PHP de préproduction, et un appel depuis l'extérieur de la maison (réseau mobile) avec le jeton `php-preprod` reçoit `403`.
- [ ] La procédure de rotation est écrite dans le README de `v2/api` et a été jouée une fois en préproduction sans aucun `401` dans journald.

## Points d'attention

- Le jeton ne doit jamais devenir une métadonnée de `Logger` et ne doit jamais apparaître dans un rapport de plantage qui contient le `conn`. `filter_parameters` ne filtre pas les en-têtes ([3.1](003-01-projet-configuration-et-journal.md)).
- [3.9](003-09-release-proxy-tls-et-preproduction.md) journalise `$uri`, sans chaîne de requête, et son journal d'erreurs reste au niveau `crit` : le jeton n'est plus dans les journaux d'accès. La fin de la ligne V1, « Il figure maintenant dans les logs d'accès de l'hébergement », devient donc « Il a circulé dans une URL : changez-le » (point 7, écart de journal noté dans le README).
- Sur une seule machine, le filtre IP ne sépare plus que les réseaux Podman : tout conteneur rattaché au réseau d'un relais passerait le filtre. Le jeton reste la vraie barrière ; aucun autre conteneur ne rejoint ces réseaux ([2.6](002-06-preproduction-sur-la-machine.md)).
- Les commandes de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) lancées sur l'hôte avec le jeton du relais reçoivent `403` : l'hôte n'est pas dans le sous-réseau d'un relais. Les lancer dans un conteneur rattaché au réseau du relais ; la documentation de [6.6](006-06-documentation-de-l-api-phoenix.md) le dit.
- Un redémarrage est nécessaire pour changer les jetons. Avec un seul nœud ([D24](001-01-decisions-architecture.md)), l'API est brièvement indisponible : le relais réessaie, car il traite cette erreur comme passagère.
- Le jeton du relais sur les routes de lecture (`GET /v1/messages`…) n'est pas traité ici mais en [4.6](004-06-jetons-et-portee.md). Les deux plugs partagent `Bearer.from_conn/1` et `Relay.match/1`.
- Quand le serveur répond `401` sans lire un gros corps, le relais, qui désactive `Expect:`, envoie quand même tout le corps. Bandit doit vider le reste ou fermer proprement (à vérifier, même essai qu'en [4.2](004-02-validation-et-limites-de-taille.md)). Une erreur réseau à la place du `401` reste traitée comme passagère par le relais.
