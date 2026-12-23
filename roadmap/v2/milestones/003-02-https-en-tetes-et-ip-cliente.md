# Étape 3.2 — HTTPS, en-têtes et IP cliente

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.1 — Projet, configuration et journal](003-01-projet-configuration-et-journal.md) · **Taille** : M

## Objectif

Avant tout routage et toute lecture du corps, l'API Phoenix refuse ou redirige les requêtes en clair comme la V1. Elle détermine l'IP cliente et le schéma d'origine en ne croyant que les proxys de confiance. Elle filtre les routes du relais par IP et pose sur ses réponses JSON les en-têtes de sécurité que la V1 confiait à Apache.

## Existant V1

- **Redirection et refus** ([`api/src/Middleware/ForceHttpsMiddleware.php`](../../../api/src/Middleware/ForceHttpsMiddleware.php)) : middleware global, exécuté avant le routage et la gestion d'erreurs (SOC-07).
  - `GET`/`HEAD` en clair avec un hôte → `301`. `Location` = même URL en `https://`, port retiré, chemin + `base_path` + query gardés, sans HSTS (HTTPS-01).
  - Ligne de journal seulement si `Authorization` est présent : `[https] GET /… en http:// depuis « IP », redirigé ; en-tête Authorization envoyé en clair : changez ce jeton`.
  - Autre méthode, ou `GET` sans hôte → `403 {"error":"HTTPS obligatoire : renvoyez la requête en https://"}`, sans lire le corps. Journal : `[https] requête en clair refusée depuis « IP » : POST /…`, suivi de « ; en-tête Authorization envoyé en clair : changez ce jeton » si `Authorization` est présent (HTTPS-02).
- **HSTS** : `Strict-Transport-Security: max-age=31536000` sur toute réponse HTTPS, sans `includeSubDomains` ni `preload`. Il n'est pas remplacé si la réponse le porte déjà (HTTPS-03). `force_https = false` coupe 301, 403 et HSTS (HTTPS-06).
- **Détection** ([`api/src/Http/HttpsDetector.php`](../../../api/src/Http/HttpsDetector.php), HTTPS-04) :
  - si `REMOTE_ADDR` est un proxy de confiance et que `X-Forwarded-Proto` est présent, on prend la dernière valeur de la liste, nettoyée et en minuscules, qui doit valoir `https` ;
  - sinon `HTTPS` non vide et ≠ `off`, ou `SERVER_PORT` 443 (frontal OVH), ou URL en `https`.
  - `origin()` donne l'origine vue par le client, pour les exemples `curl` du Dashboard (HTTPS-05).
- **IP cliente** ([`api/src/Http/ClientIpResolver.php`](../../../api/src/Http/ClientIpResolver.php), IP-01) :
  - par défaut, `REMOTE_ADDR` ;
  - l'en-tête `proxy.header` (`X-Forwarded-For` par défaut, `X-Real-IP` possible) n'est lu que si `REMOTE_ADDR` est un proxy de confiance ;
  - la chaîne est parcourue de droite à gauche, chaque valeur nettoyée : la première IP qui n'est pas un proxy de confiance est le client ;
  - une valeur illisible, ou une chaîne entièrement fiable, ramène à `REMOTE_ADDR`.
- **Correspondance d'IP** ([`api/src/Http/IpMatcher.php`](../../../api/src/Http/IpMatcher.php), IP-02) :
  - IPv4 et IPv6, adresse seule ou CIDR ; préfixe en chiffres seulement, de 0 à 32 ou 128 ;
  - `::ffff:a.b.c.d` ramené à l'IPv4, dans les entrées comme dans l'IP testée ; IPv4 et IPv6 ne se recouvrent jamais ;
  - erreurs « adresse IP invalide : « … » » et « plage CIDR invalide : « … » » ;
  - une IP testée illisible, ou qui contient une plage (`1.2.3.0/24`), ne correspond à rien ;
  - liste vide = tout refusé.
- **Filtre** ([`api/src/Middleware/IpFilterMiddleware.php`](../../../api/src/Middleware/IpFilterMiddleware.php), IP-03, IP-04) : seulement sur les trois routes `POST` du relais. IP hors `allowed_ips` → `403 {"error":"Forbidden"}` et `[ip-filter] requête refusée depuis « IP » : POST /v1/messages`. Cette ligne sert à remplir `allowed_ips`.
- **En-têtes Apache** ([`api/public/.htaccess`](../../../api/public/.htaccess), HOST-03) : `Header always set` pour `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, et `X-Powered-By` retiré. `always` les pose aussi sur les `301` et `403`. Il y a aussi une seconde redirection 301 côté Apache (HTTPS-07).
- **Tests** :
  - [`ForceHttpsMiddlewareTest`](../../../api/tests/Unit/Middleware/ForceHttpsMiddlewareTest.php) et [`ForceHttpsTest`](../../../api/tests/Http/ForceHttpsTest.php) (relais en clair : rien n'est enregistré ; `base_path` gardé ; interrupteur) ;
  - [`HttpsDetectorTest`](../../../api/tests/Unit/Http/HttpsDetectorTest.php) (19 cas), [`ClientIpResolverTest`](../../../api/tests/Unit/Http/ClientIpResolverTest.php) (11 cas + en-tête personnalisé), [`IpMatcherTest`](../../../api/tests/Unit/Http/IpMatcherTest.php) (24 correspondances + 9 entrées invalides).

## Travail à réaliser

1. **`Amnesic.IpMatcher`** (module pur) : `new!/1` valide les entrées et lève avec les textes V1 ; `match?/2` travaille sur des tuples `:inet`. Lecture par `:inet.parse_strict_address/1` :
   - formes abrégées `127.1` et zéros en tête à vérifier contre `FILTER_VALIDATE_IP` ;
   - zone `%eth0` refusée.

   Préfixe : chiffres seulement. `::ffff:0:0/96` est ramené à l'IPv4 des deux côtés. `match?/2` rend `false`, sans lever, pour une IP testée illisible ou contenant `/`.
2. **`AmnesicWeb.Plugs.ClientIp`** : lit `conn.remote_ip` (tuple, converti par `:inet.ntoa/1`) et, si c'est un proxy de confiance, l'en-tête `API_PROXY_HEADER`. Il applique la règle de droite à gauche de la V1 et pose `conn.assigns.client_ip` (chaîne telle que reçue, nettoyée) et `conn.assigns.from_trusted_proxy`. Ne pas utiliser `Plug.RewriteOn` ni le `remote_ip` de Phoenix, qui ne connaissent pas la liste de proxys.
3. **`AmnesicWeb.Https`** : `https?/1` applique la règle du proxy de confiance (dernière valeur de `X-Forwarded-Proto`), sinon `conn.scheme == :https`. `origin/1` donne `https://hôte` sans port, pour les exemples `curl` ([005-08](005-08-jetons-de-liste.md)). La règle « `SERVER_PORT` 443 sans `HTTPS` » ne sert qu'à l'hébergement OVH Perso et devient obsolète.
4. **`AmnesicWeb.Plugs.ForceHttps`**, branché dans l'Endpoint après `ClientIp` et avant `BasePath`, le routeur et tout parseur :
   - en clair, `GET`/`HEAD` avec `Host` → `301`. `Location` = `https://` + hôte sans port + `request_path` complet (`base_path` compris) + `?query` si présente. Pas de HSTS. Ligne `[https] … redirigé ; …` seulement si `Authorization` est présent, sans sa valeur ;
   - autre méthode, ou `Host` absent → `403` JSON avec le texte V1 et `halt`, sans lire le corps. La ligne `[https] requête en clair refusée …` est toujours écrite, avec le suffixe V1 si `Authorization` est présent. Il s'applique aussi sous `/v1/app` : la V1 répondait déjà en JSON avant le routage ;
   - en HTTPS : `register_before_send` qui ajoute HSTS sauf s'il est déjà présent. Doit couvrir aussi les `404`/`500` rendus par `render_errors` (à vérifier) ;
   - `API_FORCE_HTTPS=false` coupe tout, pour le développement local.
5. **`AmnesicWeb.Plugs.ApiSecurityHeaders`** : `x-content-type-options: nosniff`, `x-frame-options: DENY`, `referrer-policy: no-referrer` sur toute réponse hors `base_path + /v1/app`, réponses d'erreur comprises. Il est branché dans l'Endpoint **avant** `ForceHttps` (`register_before_send`), pour que les `301` et `403` les portent, comme avec `Header always set`. Retirer tout en-tête qui annonce le serveur, si Bandit en pose un (à vérifier). Le Dashboard pose ses propres en-têtes en [005-01](005-01-gabarit-design-system-et-securite.md).
6. **`AmnesicWeb.Plugs.IpFilter`** : `assigns.client_ip` ∉ `API_RELAY_ALLOWED_IPS` → `403 {"error":"Forbidden"}` et ligne `[ip-filter]` V1. Il est branché dès maintenant dans le pipeline `:relay` de [3.1](003-01-projet-configuration-et-journal.md), donc sur les trois `POST` du relais seulement. [004-01](004-01-authentification-du-relais.md) ajoute le jeton après lui.
7. Lignes `[https]` et `[ip-filter]` ajoutées au catalogue `Amnesic.Log`, avec leurs textes V1 exacts.
8. Documenter dans le README de `v2/api` : `API_TRUSTED_PROXIES` doit contenir l'adresse du proxy inverse vue par Bandit ([3.9](003-09-release-proxy-tls-et-preproduction.md)), sinon toute requête paraît venir du proxy et en clair.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `301` GET/HEAD en clair, port retiré, `base_path` et query gardés (HTTPS-01) | Identique | — |
| `403` JSON pour toute autre méthode, corps jamais lu (HTTPS-02) | Identique ; le plug arrête la requête avant tout parseur | — |
| HSTS `max-age=31536000`, gardé s'il existe (HTTPS-03) | Identique, posé par Phoenix seulement (pas par le proxy) | — |
| `force_https = false` (HTTPS-06) | `API_FORCE_HTTPS=false` | Exploitation (README) : nom seulement |
| Détection par `HTTPS`/`SERVER_PORT` (hébergement OVH Perso) | `conn.scheme` ou proxy de confiance | Obsolète : plus d'OVH Perso ([D4](001-01-decisions-architecture.md)) |
| Double redirection Apache (HTTPS-07) | Aucune ; le proxy ne redirige pas ([3.9](003-09-release-proxy-tls-et-preproduction.md)) | Obsolète |
| IP cliente de droite à gauche, proxys de confiance seulement (IP-01) | Identique | — |
| `IpMatcher` : CIDR, IPv4 mappée, familles distinctes, liste vide = refus (IP-02) | Identique, mêmes messages | — |
| `403 {"error":"Forbidden"}` + `[ip-filter]` sur les routes du relais seulement (IP-03, IP-04) | Identique | — |
| nosniff, DENY, no-referrer, pas de `X-Powered-By` (HOST-03) | Identique, posé par Phoenix | — |
| Requête refusée par HTTPS ou IP : aucune requête en base (SOC-06) | Identique ; vérifié par un test qui compte les requêtes Ecto (télémétrie) | Le pool de connexions s'ouvre au démarrage |

## Tests

- **Portés** (ExUnit avec `Plug.Test`, CI) :
  - les 8 tests de `ForceHttpsMiddlewareTest`, avec leurs jeux de données, dont « jeton envoyé en clair journalisé sans sa valeur » et « HSTS existant gardé » ;
  - les 6 tests de `ForceHttpsTest`. Le test « relais en clair : rien n'est enregistré » est écrit ici avec une route du relais en `501`, puis renforcé en [004-03](004-03-enregistrement-idempotent.md) ;
  - `HttpsDetectorTest` : les cas fondés sur `HTTPS`/`SERVER_PORT` deviennent des cas sur `conn.scheme`, le cas V1 du port 443 sans `HTTPS` (propre à OVH Perso) est supprimé avec sa raison, les cas de proxy sont gardés tels quels ;
  - `ClientIpResolverTest` (11 cas, en-tête `X-Real-IP`, `from_trusted_proxy`) ;
  - `IpMatcherTest` (24 + 9 cas, messages compris).
- **Nouveaux** :
  - un `POST` en clair de 10 Mio est refusé sans que le corps soit lu (mesure : la requête se termine avant l'envoi complet, à vérifier avec le comportement de Bandit sur un corps non lu) ;
  - HSTS présent une seule fois sur un `404` et sur un `500` ;
  - les trois en-têtes de sécurité sont présents sur un `200`, un `404` JSON, le `301` et le `403` de `ForceHttps`, et le `403` de `IpFilter` ;
  - `X-Forwarded-Proto` d'un client non fiable ignoré ;
  - `X-Forwarded-For` avec IPv4 mappée ;
  - `Host` absent → `403`.

## Critères d'acceptation

- [ ] Tous les cas portés passent en CI, avec les textes de réponse et de journal identiques à la V1.
- [ ] Sur la machine, à travers nginx (`curl --resolve api-preprod.mondomaine.fr:80:127.0.0.1`), `curl -i http://api-preprod.mondomaine.fr/v1/messages` donne `301` et `Location: https://api-preprod.mondomaine.fr/v1/messages`, et `curl -i -X POST …` donne `403` avec le texte V1 ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
- [ ] Une requête du relais depuis une IP non autorisée laisse la ligne `[ip-filter] requête refusée depuis « IP » : POST /v1/messages` dans journald.
- [ ] Aucune réponse de l'API, sauf sous `/v1/app`, ne manque des trois en-têtes de sécurité (test sur toutes les routes déclarées).

## Points d'attention

- `Plug.SSL` redirige les `POST` en `307` (à vérifier, essai [001-02](001-02-essais-de-faisabilite.md)) et lit `X-Forwarded-Proto` sans liste de proxys : il ne doit pas être utilisé, ni par `force_ssl` dans la configuration de l'Endpoint.
- Si le proxy inverse réécrit ou ajoute `X-Forwarded-For`, seule sa dernière valeur est sûre. Il faut que `API_TRUSTED_PROXIES` corresponde exactement à l'adresse vue par Bandit (réseau Podman, [3.9](003-09-release-proxy-tls-et-preproduction.md)).
- Bandit peut répondre lui-même `400` à une requête HTTP/1.1 sans `Host`, avant tout plug (à vérifier). Le cas « `Host` absent → `403` » ne se teste alors qu'avec `Plug.Test` ou en HTTP/1.0 : l'écart, s'il existe, devient une nouvelle entrée du registre de [1.3](001-03-specification-du-contrat-v1.md), au numéro libre suivant (EC-38 et au-delà).
- `conn.remote_ip` d'un client IPv6 peut arriver en forme mappée : la sortie de `:inet.ntoa/1` sur `::ffff:a.b.c.d` est à vérifier, car elle alimente `source_ip` et la clé `ip_key` de l'anti-force brute ([005-04](005-04-connexion-inscription-et-mots-de-passe.md)).
- Les relais tournent sur la même machine que l'API et la joignent par résolution locale (`AddHost=`, [2.3](002-03-box-dns-et-resolution-locale.md)), sans passer par la box. L'IP réellement observée, celle du conteneur du relais sur son réseau Podman (à vérifier), relevée dans la ligne `[ip-filter]`, est celle à mettre dans `API_RELAY_ALLOWED_IPS` ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
- La box ne redirige pas le port 80 ([D4](001-01-decisions-architecture.md)) : le `301` et le `403` en clair restent servis par ce plug, mais ne sont joignables que depuis la machine et le banc. Une URL `http://` venue d'Internet n'aboutit donc plus : c'est l'écart EC-31 du registre de [1.3](001-03-specification-du-contrat-v1.md), visible au jalon 6 et traité en [3.9](003-09-release-proxy-tls-et-preproduction.md).
