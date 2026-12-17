# Étape 3.9 — Release, proxy, TLS et préproduction

> **Jalon** : [Jalon 3 — API Phoenix : socle, données et hébergement](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.1](003-01-projet-configuration-et-journal.md), [3.2](003-02-https-en-tetes-et-ip-cliente.md), [3.7 — Commandes de release](003-07-commandes-de-release.md), [3.8 — Serveur PostgreSQL et sauvegardes](003-08-serveur-postgresql-et-sauvegardes.md), [002-06 — Chaîne de préproduction](002-06-chaine-de-preproduction.md) · **Taille** : L

## Objectif

L'image de l'API tourne en préproduction sous Podman Quadlet, derrière nginx, avec un certificat DNS-01 valide. Le proxy respecte le contrat `/v1` : taille des corps, délais, aucune redirection, aucun fichier servi. Le relais PHP de la chaîne de `preprod.test.mondomaine.fr` ([D28](001-01-decisions-architecture.md)) atteint l'API de préproduction, `api-preprod.mondomaine.fr` (nom choisi ici). Une nouvelle version se déploie, et se retire, par une procédure écrite et répétée. Les fichiers de production sont prêts, mais `api.mondomaine.fr` reste sur OVH jusqu'à [006-05](006-05-bascule-de-production.md).

## Existant V1

- **Hébergement** : OVH Perso, multisite `api.amnesic.dev` vers `api/public`, certificat SSL d'OVH, PHP choisi par [`.ovhconfig`](../../../api/.ovhconfig) ([README](../../../api/README.md#4-brancher-le-domaine-apiamnesicdev)). Le déploiement se fait par FTP et les migrations dans phpMyAdmin ([001-07](001-07-strategie-de-bascule-et-communication.md)).
- **Apache** ([`api/.htaccess`](../../../api/.htaccess), [`public/.htaccess`](../../../api/public/.htaccess), [`var/.htaccess`](../../../api/var/.htaccess)) :
  - GET et HEAD en clair sont redirigés en `301`, et le reste est laissé à PHP (`POST` en clair → `403`, [README](../../../api/README.md#https-obligatoire)) ;
  - `Authorization` est transmis à PHP ;
  - fichiers cachés, `config.php`, `vendor/`, `var/`… sont refusés ; pièces jamais servies.
- **Proxy et IP** : `trusted_proxies` et `X-Forwarded-*` ([README](../../../api/README.md#derrière-un-proxy-ou-un-cdn)). Le README prévient qu'un proxy qui coupe avant 60 s casse `wait`.
- **Limites** : `max_body_size` et `max_attachment_size` valent 8 Mio par défaut ([`config.example.php`](../../../api/config.example.php)) ; la production règle `max_attachment_size` plus bas (valeur relevée en [1.5](001-05-corpus-mime-de-reference.md)). `wait` dure jusqu'à 60 s, et le relais attend 60 s par défaut (`RELAY_TIMEOUT`).
- **Relais** :
  - `RELAY_API_URL` doit être en `https://` ([`relay.env.example`](../../../relay/relay.env.example)) ;
  - le relais est sur le réseau Podman `mailpit`, en `10.89.25.0/24`, avec ses règles ufw ([Partie 7](../../../docs/mailpit/07-relay.md)) ;
  - son IP de sortie se lit avec `podman exec mailpit-relay php -r …` ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md)).
- **Serveur de mails** :
  - Certbot dans `/opt/certbot` avec le plugin `dns-ovh` et `/root/.secrets/ovh.ini`, plus un script `--deploy-hook` ([Partie 4](../../../docs/mailpit/04-tls.md)) ;
  - ufw et box ([Partie 1](../../../docs/mailpit/01-podman.md)) ;
  - Quadlet ([Partie 1](../../../docs/mailpit/01-podman.md)).
- **SDK** : il relance après une erreur réseau, `408`, `429`, `500`, `502`, `503` et `504`, et respecte `Retry-After` jusqu'à 2 min ([`sdk/README.md`](../../../sdk/README.md)).

## Travail à réaliser

Les fichiers vont dans `v2/api/deploy/` ([D19](001-01-decisions-architecture.md)), avec une section « Héberger » dans le README de `v2/api`.

1. **D4 appliquée.** L'hôte est choisi avec l'utilisateur, selon la grille de [001-01](001-01-decisions-architecture.md), et le choix est noté dans le README.
   - **Cas A, VPS unique** : Postfix, relais, PostgreSQL et API sur le même hôte. Le relais joint l'API en local.
   - **Cas B, mails à la maison** : l'API et PostgreSQL sont sur un VPS séparé. Le relais passe par Internet, et `API_RELAY_ALLOWED_IPS` contient l'IP publique de la box, qui doit être fixe (à vérifier auprès du fournisseur d'accès).
2. **Image et livraison** (mode tranché ici, demandé par [001-06](001-06-socle-elixir-et-ci.md)) :
   - le job `v2-images` produit une archive `podman save` et son SHA-256 pour chaque étiquette. Elle est copiée par `scp`, vérifiée, puis chargée par `podman load` ;
   - le serveur n'a besoin ni de registre ni d'identifiants ;
   - étiquettes locales : `localhost/amnesic-api:<version>`, `:current` et `:previous` (`:preprod-current` et `:preprod-previous` pour la préproduction) ;
   - aucune mise à jour automatique (R6 de [001-07](001-07-strategie-de-bascule-et-communication.md)).
3. **Distribution Erlang** pour `rpc` ([3.7](003-07-commandes-de-release.md)) :
   - `rel/env.sh.eex` : `RELEASE_DISTRIBUTION=name`, `RELEASE_NODE=amnesic@127.0.0.1`, `ERL_EPMD_ADDRESS=127.0.0.1` et `-kernel inet_dist_use_interface {127,0,0,1}` ;
   - la boucle locale est celle du conteneur, que `podman exec` partage. Rien n'est publié ;
   - `RELEASE_COOKIE` vient d'un secret Podman. Le fichier `COOKIE` de l'image n'est jamais utilisé.
4. **Quadlet** `amnesic-api.container` et `amnesic-api.network`, qui donnent l'unité `amnesic-api` ; la préproduction a les siens, `amnesic-api-preprod.*`, et l'unité `amnesic-api-preprod` :
   - `ContainerName=` identique au nom d'unité : `amnesic-api`, `amnesic-api-preprod`. Sans cette clé, le conteneur s'appelle `systemd-amnesic-api` et `podman exec` de [3.7](003-07-commandes-de-release.md) échoue. `Environment=API_UNIT_NAME=` reçoit le même nom, cité par la page 500 et par `cleanup` ([3.1](003-01-projet-configuration-et-journal.md)) ;
   - réseau : `amnesic-api.network` porte `NetworkName=amnesic-api` (sans cette clé, Quadlet nomme le réseau `systemd-amnesic-api`) et `Subnet=10.89.30.0/24`, comme `mailpit` en [Partie 7](../../../docs/mailpit/07-relay.md) ; le `.container` s'y relie par `Network=amnesic-api.network`. La préproduction a son réseau, `NetworkName=amnesic-api-preprod` en `10.89.33.0/24`, avec `Options=isolate=true` comme en [2.6](002-06-chaine-de-preproduction.md) (plages libres et clé à vérifier par `podman network ls`). Aucune règle `ufw route allow`, donc aucune sortie vers Internet ;
   - `PublishPort=127.0.0.1:4000:4000`, `PORT=4000` ;
   - `Volume=amnesic-api-parts:/var/lib/amnesic/parts` (`Volume=amnesic-api-preprod-parts:…` en préproduction ; `API_STORAGE_DIR`, propriétaire l'UID fixe de l'image) et `Volume=/run/postgresql:/run/postgresql` ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
   - `ReadOnly=true`, `Tmpfs=/tmp`, `Environment=RELEASE_TMP=/tmp`, `DropCapability=ALL`, `NoNewPrivileges=true` ;
   - `EnvironmentFile=/etc/amnesic/api.env` (`0600`) pour les réglages non secrets ;
   - `Secret=…,type=env,target=…` pour `DATABASE_URL` (rôle `amnesic_app`, socket `/run/postgresql`, syntaxe à vérifier), `SECRET_KEY_BASE`, `API_RELAY_TOKENS` et `RELEASE_COOKIE` ;
   - délais d'arrêt, écrits ici et nulle part ailleurs : `StopTimeout=` (Quadlet) et `TimeoutStopSec=` (`[Service]`) dépassent la durée de l'arrêt mesurée par l'essai E7 de [1.2](001-02-essais-de-faisabilite.md) pendant un envoi lent (corps de 50 Mo lu au rythme de `read_timeout`), plus une marge. Un `wait` en cours ne compte pas : il reçoit `503` aussitôt (point 12). Les valeurs sont tirées de cette mesure, reportée depuis le compte rendu d'E7 : `StopTimeout=` = durée mesurée + 20 s, `TimeoutStopSec=` = `StopTimeout=` + 10 s (marges proposées). Sans `StopTimeout=`, `podman stop` tue le conteneur après 10 s, avant la fin de l'arrêt propre du point 12 (clé Quadlet à vérifier sur le Podman de Debian 13) ;
   - `LogDriver=journald` ;
   - `[Unit] After=postgresql.service`, `[Service] Restart=always`, `[Install] WantedBy=multi-user.target`.

   Un réglage changé demande `systemctl restart amnesic-api`, car la configuration n'est lue qu'au démarrage ([3.1](003-01-projet-configuration-et-journal.md)). Le README décrit la création des secrets (`podman secret create … -`, valeur lue au clavier, jamais en argument). `/usr/local/bin/amnesic-api` est installé ici ([3.7](003-07-commandes-de-release.md)).
5. **Proxy nginx** (paquet Debian, gabarit `deploy/nginx/amnesic-api.conf`, une section `server` par instance) :
   - `listen 80` et `listen 443 ssl`, HTTP/1.1 seulement ; `server_tokens off` ;
   - **aucune redirection** et aucun `return 301` : le port 80 est **transmis à Phoenix**. C'est la décision écrite du jalon : Phoenix rend `301` aux GET et HEAD en clair et `403` aux autres méthodes ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), comme la V1 ;
   - `proxy_set_header X-Forwarded-For $remote_addr`, qui écrase toute valeur envoyée par le client, `X-Forwarded-Proto $scheme`, `Host $host` ; `Authorization` passe sans réglage ;
   - aucun `add_header` de sécurité : HSTS et les autres en-têtes viennent de Phoenix seul ;
   - `proxy_intercept_errors off` : les `4xx` et `5xx` de Phoenix passent tels quels ;
   - `client_max_body_size 1m` par défaut, et `64m` dans `location /v1/messages`. Cette valeur couvre le plus gros corps que le relais peut envoyer ([D29](001-01-decisions-architecture.md)) : c'est donc Phoenix qui répond `413` JSON avec `max_body_size`. Elle doit toujours dépasser de 1 Mio au moins les limites de l'API, ce que le script de déploiement contrôle ;
   - dans `location /v1/messages`, `proxy_request_buffering off` et `proxy_buffering off` : aucun corps de mail n'est écrit dans `/var/lib/nginx/body` ;
   - `proxy_connect_timeout 5s` ; `proxy_send_timeout`, `proxy_read_timeout`, `client_body_timeout` et `send_timeout` à la valeur de `proxy_read_timeout` fixée par E7 : `90s` tant que `wait` dure 60 s au plus ;
   - aucun `root` ni `alias` : nginx ne sert aucun fichier ;
   - quand Phoenix est injoignable (`502` et `504` produits par nginx), il rend `503` avec `Retry-After: 5`, un corps `{"message":"503 Service Unavailable"}`, et une page HTML minimale sous `/v1/app` ;
   - un serveur par défaut répond `444` (`ssl_reject_handshake on` en 443) à tout nom inconnu ;
   - journal d'accès par instance (`/var/log/nginx/amnesic-api.access.log`, `amnesic-api-preprod.access.log`), au format nommé `log_format amnesic '$remote_addr $host [$time_iso8601] $request_method $status $body_bytes_sent $request_time $upstream_status "$uri"'`. Champs séparés par des espaces : `$1` adresse du client, `$4` méthode, `$5` statut (`awk '$5 >= 500'` de [006-05](006-05-bascule-de-production.md)), `$8` statut rendu par Phoenix (`502` ou `504` quand nginx n'a pas pu le joindre, `-` sans appel) ; le chemin, seul champ qui peut contenir une espace, vient en dernier. `$uri` ne contient pas la chaîne de requête : ni `?token=` ni `?address=` ;
   - journal d'erreurs par instance au niveau `crit` : aux niveaux inférieurs, nginx recopie la ligne de requête, chaîne comprise (`request: "GET /v1/messages?token=…"`). Un Phoenix injoignable se lit dans le journal d'accès (`$8`) et dans journald. Aucun journal de nginx n'écrit donc un `?token=` en clair (point d'attention de [004-01](004-01-authentification-du-relais.md)). Rotation quotidienne, 7 fichiers gardés.
6. **`API_TRUSTED_PROXIES`** :
   1. démarrer avec une liste vide ;
   2. envoyer `curl -X POST http://api-preprod.mondomaine.fr/v1/messages` ;
   3. lire l'adresse du pair dans la ligne `[https]` du journal ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), probablement la passerelle du réseau Podman (à vérifier) ;
   4. inscrire cette adresse et redémarrer.

   Le sous-réseau fixe garde cette adresse stable. Chaque instance a son réseau, donc sa propre adresse à relever.
7. **Certificat DNS-01** : `certbot certonly --dns-ovh --dns-ovh-credentials /root/.secrets/ovh.ini --cert-name api.mondomaine.fr -d api.mondomaine.fr -d api-preprod.mondomaine.fr --deploy-hook /usr/local/bin/amnesic-api-cert-deploy.sh`. Le hook fait `nginx -t && systemctl reload nginx`.
   - Cas A : le Certbot de [002-04](002-04-tls-et-certbot.md) est réutilisé, avec un lignage séparé de celui des mails.
   - Cas B : Certbot est installé sur le VPS de l'API comme en [Partie 4](../../../docs/mailpit/04-tls.md), avec un jeton OVH limité à la zone si possible (à vérifier).
8. **Exposition** :
   - enregistrement A `api-preprod` vers `IP_DU_SERVEUR` dès maintenant. `api` ne change qu'en [006-05](006-05-bascule-de-production.md) ;
   - aucun AAAA en V2.0 ;
   - `ufw allow 80/tcp` et `ufw allow 443/tcp` ;
   - aucun port 4000, 4100 ou 5432 ouvert ;
   - rien à ouvrir sur la box ([D4](001-01-decisions-architecture.md)).
9. **Préproduction** :
   - unité `amnesic-api-preprod` : port `127.0.0.1:4100`, réseau, volume des pièces `amnesic-api-preprod-parts`, secrets et base `amnesic_preprod` à elle, `API_MAX_MESSAGES=512`. Pendant une reprise sur données réelles (mesure du point 8 de [006-02](006-02-reprise-des-donnees.md), points 6 et 7 de [006-04](006-04-recette-de-preproduction.md)), `API_MAX_MESSAGES` et `API_MAX_AGE_DAYS` prennent `max_messages` et `max_age_days` du manifeste, sinon `import-v1` s'arrête ; `API_MAX_MESSAGES` revient ensuite à 512. `API_MAX_BODY_SIZE` et `API_MAX_ATTACHMENT_SIZE` prennent les valeurs de production relevées en [1.5](001-05-corpus-mime-de-reference.md), jamais le défaut de 8 Mio : la recette de [006-04](006-04-recette-de-preproduction.md) et la parité des jalons 7 et 8 en dépendent ;
   - le relais PHP de [002-06](002-06-chaine-de-preproduction.md) reçoit `RELAY_API_URL=https://api-preprod.mondomaine.fr` et son propre jeton, libellé `php-preprod` dans `API_RELAY_TOKENS` ([D23](001-01-decisions-architecture.md)) ;
   - cas A : son Quadlet reçoit `AddHost=api-preprod.mondomaine.fr:host-gateway` (version de Podman à vérifier ; repli : `IP_DU_SERVEUR`). On ajoute `ufw allow proto tcp from <sous-réseau du relais> to any port 443`, redondante tant que 443 est ouvert à tous ;
   - au premier ping, l'API répond `403` et écrit une ligne `[ip-filter]`. On inscrit l'adresse observée, sous-réseau du relais en cas A ou IP de la box en cas B, dans `API_RELAY_ALLOWED_IPS`, puis le ping reçoit `501` jusqu'au [Jalon 4](004-api-phoenix-routes.md).
10. **Instance de production** : fichiers posés, secrets créés, base `amnesic` migrée. Aucun compte n'y est créé : `import-v1` refuse une base qui contient déjà un mail ou un compte ([006-02](006-02-reprise-des-donnees.md)), et les comptes de production viennent de la V1. `create-admin` ([3.7](003-07-commandes-de-release.md)) se répète en préproduction seulement. L'instance est vérifiée par `curl --resolve api.mondomaine.fr:443:127.0.0.1`, puis arrêtée jusqu'à [006-02](006-02-reprise-des-donnees.md).
11. **Déployer une version** (`deploy/bin/deploy-api <instance> <archive>`) :
    1. vérifier le SHA-256 et charger l'image ;
    2. lancer une sauvegarde « configuration » ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
    3. jouer `bin/migrate` dans un `podman run --rm` de la **nouvelle** image, avec le rôle `*_owner` ;
    4. passer `:current` en `:previous` et la nouvelle image en `:current`, puis redémarrer ;
    5. contrôler : unité active, `/v1/inconnue` → `404`, HSTS une fois, pas de `configuration invalide` dans journald.

    **Migrations en deux temps** : une release ne fait qu'ajouter (colonnes nulles, tables, index `CONCURRENTLY`). Ce qui retire attend la release suivante, quand la précédente n'est plus une cible de retour. **Retour arrière** : `:previous` redevient `:current`, puis redémarrage, sans défaire les migrations. Le contrôle de [3.7](003-07-commandes-de-release.md) accepte une base en avance.
12. **Arrêt propre** (contrat posé ici, implémenté en [004-09](004-09-attente-wait-et-since.md)) :
    - au `SIGTERM`, Bandit n'accepte plus de connexion et laisse finir les requêtes courtes ;
    - une attente `wait` en cours reçoit aussitôt `503` avec `Retry-After: 5`. Le SDK relance, et nginx répond lui aussi `503` + `Retry-After` pendant le redémarrage ;
    - le délai d'arrêt de Bandit est réglé sous `StopTimeout=` et `TimeoutStopSec=` du point 4 (option `shutdown_timeout`, à vérifier) ;
    - le délai de lecture de Bandit (`thousand_island_options: [read_timeout: …]`) prend la valeur fixée par E7 ([1.2](001-02-essais-de-faisabilite.md)), sans la redéfinir, comme [004-09](004-09-attente-wait-et-since.md) : sinon une attente longue serait coupée côté Phoenix, comme le README V1 le craint pour un proxy.
13. **Système** : `timedatectl` doit afficher `NTPSynchronized=yes` ([3.6](003-06-retention-et-maintenance.md)). Après un redémarrage du serveur, PostgreSQL, les deux instances et nginx repartent seuls.

## Comportements à préserver

| V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| GET/HEAD en clair → `301` sans port ; autre méthode → `403` JSON | Identique, rendu par Phoenix derrière le port 80 transmis | — |
| Une seule redirection, HSTS une fois | Identique : le proxy ne redirige pas et n'ajoute pas d'en-tête | — |
| `413` JSON avec `max_body_size` | Rendu par Phoenix : le proxy accepte 64 Mio sur `/v1/messages` | — |
| `wait=60` sans coupure | Délais fixés par E7 (90 s proposés) | — |
| Aucun fichier interne servi | nginx sans `root`, Phoenix sans `Plug.Static` ([3.5](003-05-stockage-des-pieces-jointes.md)) | — |
| `X-Forwarded-For` lu pour les seuls proxys de confiance | Le proxy écrase l'en-tête ; une seule adresse de confiance | — |
| Hôte indisponible : page d'OVH | `503` JSON + `Retry-After: 5` | Hors contrat : comportement nouveau, que le SDK relance |
| Attente coupée par l'hébergeur, sans règle | `503` + `Retry-After: 5` à l'arrêt | Hors contrat, idem |
| Déploiement par FTP | Archive d'image, migration, redémarrage, retour par étiquette | Exploitation (README) |

## Tests

- **Banc proxy en CI** (job `v2-images`) : la release et le gabarit nginx dans deux conteneurs, avec un certificat auto-signé. On vérifie :
  - `nginx -t` passe ;
  - un `X-Forwarded-For` forgé est écrasé ;
  - HSTS est présent une seule fois, et `Server` ne donne pas de version ;
  - `/.env`, `/etc/passwd` et `/var/lib/amnesic/parts/x` reçoivent un `404` JSON de Phoenix ;
  - un corps de 9 Mio + 1 octet sur `/v1/messages/x/part/1` est traité par Phoenix et non refusé par nginx, et `/var/lib/nginx/body` reste vide ;
  - Phoenix arrêté → `503`, `Retry-After: 5` et JSON (HTML sous `/v1/app`) ;
  - journaux : `awk '$5 >= 500'` ne rend que les `5xx`, `$8` distingue un `503` de nginx d'un `503` de Phoenix, et une requête `?token=<valeur>` faite Phoenix arrêté ne laisse cette valeur dans aucun fichier de `/var/log/nginx` ;
  - un `403` rendu par Phoenix **avant** la lecture d'un corps de 50 Mio arrive au client en `403`, et non en `502` (à vérifier).
- **Préproduction** :
  - les vérifications `curl` des critères de sortie du jalon ;
  - le `POST /v1/health` du relais PHP de préproduction reçoit `501` ;
  - un déploiement puis un retour arrière, chronométrés, avec la durée d'indisponibilité mesurée (cible : 10 s au plus, à vérifier) ;
  - un redémarrage du serveur ;
  - un balayage de ports depuis l'extérieur.
- **Plus tard** : `wait=60` et la suite de contrat à travers le proxy sont rejoués en [004-11](004-11-compatibilite-sdk-et-parite.md).

## Critères d'acceptation

- [ ] D4 est validée par l'utilisateur et le cas retenu est écrit dans le README.
- [ ] Les vérifications « en préproduction, à travers le proxy » du jalon passent toutes.
- [ ] Le relais PHP de préproduction reçoit `501` à `POST /v1/health`, et son adresse observée est dans `API_RELAY_ALLOWED_IPS`.
- [ ] Le banc proxy est vert en CI.
- [ ] Le balayage extérieur ne montre que 22, 25 (cas A), 80 et 443.
- [ ] Le certificat couvre les deux noms, et `certbot renew --dry-run` recharge nginx.
- [ ] Le déploiement et le retour arrière sont répétés en préproduction, avec leurs durées notées au journal de [001-07](001-07-strategie-de-bascule-et-communication.md).
- [ ] La décision « port 80 transmis à Phoenix » et le format `amnesic` du journal d'accès sont écrits dans le README de `v2/api`.
- [ ] `journalctl` et `/var/log/nginx` ne contiennent ni `mpt_` ni jeton du relais après la recette.

## Points d'attention

- Si le `403` ou le `413` anticipé devient `502` derrière `proxy_request_buffering off`, le relais rejouerait sans fin. Repli : remettre la mise en tampon avec `client_body_buffer_size 64m`, pour garder les corps en mémoire, jamais sur le disque.
- Le niveau `crit` cache aussi les erreurs TLS et de connexion à Phoenix. Pour un dépannage, on l'abaisse le temps de l'essai, puis on efface ce journal. Les journaux de nginx restent inclus dans la recherche `mpt_`.
- `journalctl -u amnesic-api` (ou `-u amnesic-api-preprod`) doit montrer la sortie du conteneur. `LogDriver=journald` est posé explicitement ; son effet reste à vérifier sur la version de Podman de Debian 13.
- Jusqu'au [Jalon 4](004-api-phoenix-routes.md), le relais PHP de préproduction reçoit aussi `501` à `POST /v1/messages`. Il traite ce code comme transitoire ([`ApiClient.php`](../../../relay/src/ApiClient.php) : seuls 400, 413, 415 et 422 sont définitifs) : les mails de préproduction restent dans le Mailpit de préproduction et sont réessayés. Ce n'est pas une panne. Vider ce Mailpit avant la recette de [006-04](006-04-recette-de-preproduction.md) si besoin.
- La préproduction partage le processeur et PostgreSQL avec la production : ses essais de charge se font hors des fenêtres de [001-07](001-07-strategie-de-bascule-et-communication.md).
- `podman exec` doit voir les secrets exposés en variables d'environnement (à vérifier), sinon `rpc` et `eval` n'ont ni cookie ni `DATABASE_URL`.
