# Étape 3.9 — Release, proxy, TLS et préproduction

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.1](003-01-projet-configuration-et-journal.md), [3.2](003-02-https-en-tetes-et-ip-cliente.md), [3.7 — Commandes de release](003-07-commandes-de-release.md), [3.8 — Base de l'API](003-08-base-de-l-api-sauvegarde-et-restauration.md), [2.3 — Box, DNS et résolution locale](002-03-box-dns-et-resolution-locale.md), [2.6 — Préproduction sur la machine](002-06-preproduction-sur-la-machine.md) · **Taille** : L

## Objectif

L'image de l'API tourne sur la machine à la maison ([D4](001-01-decisions-architecture.md)) sous Podman Quadlet, derrière le nginx de l'hôte, avec un certificat DNS-01 valide. Le proxy respecte le contrat `/v1` : taille des corps, délais, aucune redirection, aucun fichier servi. `api-preprod.mondomaine.fr` pointe sur l'IP de la box, qui redirige le port 443 vers la machine. Le relais PHP de préproduction de [2.6](002-06-preproduction-sur-la-machine.md) est démarré et atteint l'API de préproduction par résolution locale ([D28](001-01-decisions-architecture.md)). Une nouvelle version se déploie, et se retire, par une procédure écrite et répétée. L'instance de production est prête, migrée et arrêtée ; `api.mondomaine.fr` reste sur OVH Perso jusqu'à [006-05](006-05-bascule-de-production.md).

## Existant V1

- **Hébergement de l'API** : OVH Perso, multisite `api.amnesic.dev` vers `api/public`, certificat SSL d'OVH, PHP choisi par [`.ovhconfig`](../../../api/.ovhconfig) ([README](../../../api/README.md#4-brancher-le-domaine-apiamnesicdev)). Déploiement par FTP, migrations dans phpMyAdmin.
- **Apache** ([`api/.htaccess`](../../../api/.htaccess), [`public/.htaccess`](../../../api/public/.htaccess), [`var/.htaccess`](../../../api/var/.htaccess)) : GET et HEAD en clair redirigés en `301`, le reste laissé à PHP (`POST` en clair → `403`, [README](../../../api/README.md#https-obligatoire)) ; `Authorization` transmis à PHP ; fichiers cachés, `config.php`, `vendor/`, `var/` refusés.
- **Proxy et IP** : `trusted_proxies` et `X-Forwarded-*` ([README](../../../api/README.md#derrière-un-proxy-ou-un-cdn)). Le README prévient qu'un proxy qui coupe avant 60 s casse `wait`.
- **Limites** : `max_body_size` et `max_attachment_size` valent 8 Mio par défaut ([`config.example.php`](../../../api/config.example.php)) ; la production règle `max_attachment_size` plus bas (valeur relevée en [1.5](001-05-corpus-mime-de-reference.md)). `wait` dure jusqu'à 60 s, et le relais attend 60 s par défaut (`RELAY_TIMEOUT`).
- **Relais** : `RELAY_API_URL` doit être en `https://` ([`relay.env.example`](../../../relay/relay.env.example)) ; réseau Podman `mailpit` en `10.89.25.0/24` et règles ufw ([Partie 7](../../../docs/mailpit/07-relay.md)) ; IP de sortie lue par `podman exec mailpit-relay php -r …` ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md)).
- **Machine** : Mailpit, son relais PHP et Certbot (plugin `dns-ovh`, `/root/.secrets/ovh.ini`, crochet `--deploy-hook`, [Partie 4](../../../docs/mailpit/04-tls.md)) y tournent après [2.2](002-02-reception-v1-sur-la-machine.md). Box, bail DHCP fixe et absence de hairpin NAT : [Partie 1](../../../docs/mailpit/01-podman.md#serveur-à-la-maison-derrière-une-box).
- **SDK** : il relance après une erreur réseau, `408`, `429`, `500`, `502`, `503` et `504`, et respecte `Retry-After` jusqu'à 2 min ([`sdk/README.md`](../../../sdk/README.md)).

## Travail à réaliser

Les fichiers vont dans `v2/api/deploy/` ([D19](001-01-decisions-architecture.md)), avec une section « Héberger » dans le README de `v2/api`. La machine, la box, le DNS, PostgreSQL et la préproduction V1 viennent du [Jalon 2](002-machine-a-la-maison.md).

1. **Image et livraison** (mode tranché ici, demandé par [001-06](001-06-socle-elixir-et-ci.md)) :
   - le job `v2-images` produit une archive `podman save` et son SHA-256 pour chaque étiquette. Elle est copiée par `scp`, vérifiée, puis chargée par `podman load` ; ni registre ni identifiants sur la machine ;
   - étiquettes locales : `localhost/amnesic-api:<version>`, `:current` et `:previous` (`:preprod-current` et `:preprod-previous` pour la préproduction) ;
   - aucune mise à jour automatique (R6 de [001-07](001-07-strategie-de-bascule-et-communication.md)).
2. **Distribution Erlang** pour `rpc` ([3.7](003-07-commandes-de-release.md)) : `rel/env.sh.eex` avec `RELEASE_DISTRIBUTION=name`, `RELEASE_NODE=amnesic@127.0.0.1`, `ERL_EPMD_ADDRESS=127.0.0.1` et `-kernel inet_dist_use_interface {127,0,0,1}`. La boucle locale est celle du conteneur, que `podman exec` partage ; rien n'est publié. `RELEASE_COOKIE` vient d'un secret Podman, jamais du fichier `COOKIE` de l'image.
3. **Quadlet** `amnesic-api.container` et `amnesic-api.network` (unité `amnesic-api`) ; la préproduction a `amnesic-api-preprod.*` (unité `amnesic-api-preprod`) :
   - `ContainerName=` identique au nom d'unité. Sans cette clé, le conteneur s'appelle `systemd-amnesic-api` et `podman exec` de [3.7](003-07-commandes-de-release.md) échoue. `Environment=API_UNIT_NAME=` reçoit le même nom ([3.1](003-01-projet-configuration-et-journal.md)) ;
   - réseau : `NetworkName=amnesic-api`, `Subnet=10.89.30.0/24` ; préproduction `NetworkName=amnesic-api-preprod` en `10.89.33.0/24` avec `Options=isolate=true` comme en [2.6](002-06-preproduction-sur-la-machine.md) (plages libres et clé à vérifier par `podman network ls`). Aucune règle `ufw route allow` : aucune sortie vers Internet ;
   - `PublishPort=127.0.0.1:4000:4000`, `PORT=4000` (préproduction : `127.0.0.1:4100`) ;
   - `Volume=/run/postgresql:/run/postgresql` : l'API joint PostgreSQL par la socket Unix de l'hôte ([2.4](002-04-serveur-postgresql.md)). Aucun autre volume : les pièces sont en base ([3.5](003-05-pieces-jointes-en-postgresql.md)) ;
   - `ReadOnly=true`, `Tmpfs=/tmp`, `Environment=RELEASE_TMP=/tmp`, `DropCapability=ALL`, `NoNewPrivileges=true` ;
   - `EnvironmentFile=/etc/amnesic/api.env` (`0600`) pour les réglages non secrets ;
   - `Secret=amnesic_app_url,type=env,target=DATABASE_URL` (préproduction : `amnesic_preprod_app_url`) : secret créé par `init-db` de [2.4](002-04-serveur-postgresql.md) (rôle `*_app`, socket `/run/postgresql`), jamais recréé ici ; `Secret=…,type=env,target=…` pour `SECRET_KEY_BASE`, `API_RELAY_TOKENS` et `RELEASE_COOKIE`, créés ici ;
   - délais d'arrêt, écrits ici et nulle part ailleurs : `StopTimeout=` = durée de l'arrêt mesurée par E7 de [1.2](001-02-essais-de-faisabilite.md) pendant un envoi lent (corps de 50 Mo lu au rythme de `read_timeout`) + 20 s ; `TimeoutStopSec=` = `StopTimeout=` + 10 s (marges proposées). Un `wait` en cours reçoit `503` aussitôt (point 12). Sans `StopTimeout=`, `podman stop` tue le conteneur après 10 s (clé à vérifier sur le Podman de Debian 13) ;
   - `LogDriver=journald` ; `[Unit] After=postgresql.service time-sync.target` (horloge juste avant toute date écrite, [2.7](002-07-supervision-et-coupures.md)), `[Service] Restart=always`, `[Install] WantedBy=multi-user.target` ; pour `amnesic-api`, drop-in `OnFailure=amnesic-alert@%n.service` ([2.7](002-07-supervision-et-coupures.md)).

   Un réglage changé demande `systemctl restart amnesic-api`, car la configuration n'est lue qu'au démarrage ([3.1](003-01-projet-configuration-et-journal.md)). Le README décrit la création des trois secrets propres à l'API (`podman secret create … -`, valeur lue au clavier, jamais en argument) ; les secrets d'URL de base viennent d'`init-db`. `/usr/local/bin/amnesic-api` est installé ici ([3.7](003-07-commandes-de-release.md)).
4. **Proxy nginx** (paquet Debian, sur l'hôte ; gabarit `deploy/nginx/amnesic-api.conf`, une section `server` par instance) :
   - `listen 443 ssl`, et `listen 80` transmis à Phoenix pour les essais sur la machine (point 7) ; HTTP/1.1 seulement ; `server_tokens off` ;
   - **aucune redirection** ni `return 301` : Phoenix rend `301` aux GET et HEAD en clair et `403` aux autres méthodes ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), comme la V1 ;
   - `proxy_set_header X-Forwarded-For $remote_addr`, qui écrase toute valeur du client, `X-Forwarded-Proto $scheme`, `Host $host` ; `Authorization` passe sans réglage ;
   - aucun `add_header` de sécurité : HSTS et les autres en-têtes viennent de Phoenix seul ; `proxy_intercept_errors off` ;
   - `client_max_body_size 1m` par défaut, et `64m` dans `location /v1/messages`, au-dessus du plus gros corps que le relais peut envoyer ([D29](001-01-decisions-architecture.md)) : c'est Phoenix qui répond `413` JSON avec `max_body_size`. Elle doit dépasser de 1 Mio au moins les limites de l'API, ce que le script de déploiement contrôle ;
   - dans `location /v1/messages`, `proxy_request_buffering off` et `proxy_buffering off` : aucun corps de mail n'est écrit dans `/var/lib/nginx/body` ;
   - `proxy_connect_timeout 5s` ; `proxy_send_timeout`, `proxy_read_timeout`, `client_body_timeout` et `send_timeout` à la valeur fixée par E7 : `90s` tant que `wait` dure 60 s au plus ;
   - aucun `root` ni `alias` : nginx ne sert aucun fichier ;
   - Phoenix injoignable (`502` et `504` de nginx) → `503` avec `Retry-After: 5`, corps `{"message":"503 Service Unavailable"}`, page HTML minimale sous `/v1/app` ;
   - serveur par défaut : `444`, et `ssl_reject_handshake on` en 443, pour tout nom inconnu ;
   - journal d'accès par instance (`/var/log/nginx/amnesic-api.access.log`, `amnesic-api-preprod.access.log`), au format `log_format amnesic '$remote_addr $host [$time_iso8601] $request_method $status $body_bytes_sent $request_time $upstream_status "$uri"'` : `$1` client, `$4` méthode, `$5` statut (`awk '$5 >= 500'` de [006-05](006-05-bascule-de-production.md)), `$8` statut de Phoenix (`502` ou `504` s'il n'a pas répondu, `-` sans appel) ; le chemin vient en dernier. `$uri` ne contient pas la chaîne de requête : ni `?token=` ni `?address=` ;
   - journal d'erreurs par instance au niveau `crit` : aux niveaux inférieurs, nginx recopie la ligne de requête, chaîne comprise. Aucun journal de nginx n'écrit donc un `?token=` en clair ([004-01](004-01-authentification-du-relais.md)). Rotation quotidienne, 7 fichiers gardés.
5. **`API_TRUSTED_PROXIES`**, par instance : démarrer avec une liste vide ; depuis la machine, `curl -X POST --resolve api-preprod.mondomaine.fr:80:127.0.0.1 http://api-preprod.mondomaine.fr/v1/messages` ; lire l'adresse du pair dans la ligne `[https]` du journal ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), probablement la passerelle du réseau Podman de l'instance (à vérifier) ; l'inscrire et redémarrer. Le sous-réseau fixe garde cette adresse stable.
6. **Certificat DNS-01** : le Certbot de la machine ([Partie 4](../../../docs/mailpit/04-tls.md)), avec un lignage séparé de celui des mails : `certbot certonly --dns-ovh --dns-ovh-credentials /root/.secrets/ovh.ini --cert-name api.mondomaine.fr -d api.mondomaine.fr -d api-preprod.mondomaine.fr --deploy-hook /usr/local/bin/amnesic-api-cert-deploy.sh`. Le crochet fait `nginx -t && systemctl reload nginx`. La validation DNS ne dépend pas de l'endroit où pointe `api.mondomaine.fr` : le certificat de production est prêt avant [006-05](006-05-bascule-de-production.md).
7. **Exposition** : la box et le DNS sont réglés en [2.3](002-03-box-dns-et-resolution-locale.md) ; ici, on les vérifie et on ouvre seulement le pare-feu :
   - vérifier l'enregistrement A `api-preprod` créé en 2.3 : `dig +short A api-preprod.mondomaine.fr @1.1.1.1` rend `IP_DU_SERVEUR`, `dig +short AAAA` ne rend rien ; `api` ne change qu'en [006-05](006-05-bascule-de-production.md) ;
   - `sudo ufw allow 443/tcp`, seule règle ajoutée ici ; la redirection TCP 443 de la box, posée en 2.3, est vérifiée depuis l'extérieur (réseau mobile) par `https://api-preprod.mondomaine.fr/v1/inconnue` → `404` ;
   - la sonde extérieure de [2.7](002-07-supervision-et-coupures.md) vérifie en plus `https://api-preprod.mondomaine.fr/v1/inconnue` → `404` toutes les 5 minutes ;
   - le port 80 n'est ni redirigé par la box ni ouvert par ufw ([D4](001-01-decisions-architecture.md)) : les `301` et `403` en clair restent servis par Phoenix, mais ne se vérifient que depuis la machine (`curl --resolve …:80:127.0.0.1`) et dans le banc. Depuis Internet, une URL `http://` n'aboutit plus : écart EC-31 du registre de [1.3](001-03-specification-du-contrat-v1.md), visible au jalon 6 ;
   - aucun port 4000, 4100 ou 5432 ouvert.
8. **Résolution locale** (pas de hairpin NAT, principe en [2.3](002-03-box-dns-et-resolution-locale.md)) : `/etc/hosts` de l'hôte associe `api-preprod.mondomaine.fr` à l'IP locale fixe de la machine. `api.mondomaine.fr` n'y entre qu'en [006-05](006-05-bascule-de-production.md) : avant, il doit encore mener à OVH Perso, y compris depuis le relais PHP de production.
9. **Préproduction** :
   - unité `amnesic-api-preprod` : port `127.0.0.1:4100`, réseau, secrets et base `amnesic_preprod` à elle, `API_MAX_MESSAGES=512`, `API_POOL_SIZE` réduit ([3.1](003-01-projet-configuration-et-journal.md)), `Slice=amnesic-preprod.slice` et `MemoryMax=` dans `[Service]` (à vérifier sur Quadlet) : la préproduction ne doit jamais affamer la production ([D28](001-01-decisions-architecture.md), tranche et bornes de [2.6](002-06-preproduction-sur-la-machine.md)). Vérification : `systemctl show amnesic-api-preprod -p Slice -p MemoryMax`, et `systemd-cgls` montre le conteneur sous la tranche, comme en 2.6 ;
   - pendant une reprise sur données réelles ([006-02](006-02-reprise-des-donnees.md), [006-04](006-04-recette-de-preproduction.md)), `API_MAX_MESSAGES` et `API_MAX_AGE_DAYS` prennent `max_messages` et `max_age_days` du manifeste, sinon `import-v1` s'arrête ; `API_MAX_MESSAGES` revient ensuite à 512. `API_MAX_BODY_SIZE` et `API_MAX_ATTACHMENT_SIZE` prennent les valeurs de production relevées en [1.5](001-05-corpus-mime-de-reference.md), jamais le défaut de 8 Mio : la recette de [006-04](006-04-recette-de-preproduction.md) et la parité des jalons 7 et 8 en dépendent ;
   - démarrage du relais PHP de préproduction de [2.6](002-06-preproduction-sur-la-machine.md) : `RELAY_API_URL=https://api-preprod.mondomaine.fr`, jeton libellé `php-preprod` dans `API_RELAY_TOKENS` ([D23](001-01-decisions-architecture.md)), `RELAY_QUERY=after:<date>` pour ne pas pousser les mails d'essai accumulés, webhook du Mailpit de préproduction vers ce relais (`MP_WEBHOOK_URL`, `MP_WEBHOOK_LIMIT=0`), section `[Install]` ajoutée ;
   - son Quadlet reçoit `AddHost=api-preprod.mondomaine.fr:host-gateway` (version de Podman à vérifier ; repli : l'IP locale fixe de la machine, jamais `IP_DU_SERVEUR`) ;
   - au premier ping, l'API répond `403` et écrit une ligne `[ip-filter]`. L'adresse observée, celle du conteneur sur le réseau de la chaîne de préproduction (à vérifier), entre dans `API_RELAY_ALLOWED_IPS` sous forme de sous-réseau. Le ping reçoit ensuite `501` jusqu'au [Jalon 4](004-api-phoenix-routes.md) ;
   - alimentation : injection locale dans le Mailpit de préproduction (`swaks --server 127.0.0.1 --port 1026`, injecteur du corpus de [1.5](001-05-corpus-mime-de-reference.md)).
10. **Instance de production** : fichiers posés, secrets créés, base `amnesic` migrée. Aucun compte : `import-v1` refuse une base qui contient déjà un mail ou un compte ([006-02](006-02-reprise-des-donnees.md)), et les comptes de production viennent de la V1. `create-admin` se répète en préproduction seulement. L'instance est vérifiée par `curl --resolve api.mondomaine.fr:443:127.0.0.1`, puis arrêtée jusqu'au J0 de [006-05](006-05-bascule-de-production.md) : la reprise de [006-02](006-02-reprise-des-donnees.md) se fait unité arrêtée, et 6.5 ne la démarre avant le J0 que le temps des contrôles de J-1.
11. **Déployer une version** (`deploy/bin/deploy-api <instance> <archive>`) : vérifier le SHA-256 et charger l'image ; lancer `amnesic-backup` ([2.5](002-05-sauvegardes-hors-de-la-maison.md), fragment de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ; jouer `bin/migrate` dans un `podman run --rm` de la **nouvelle** image, avec le rôle `*_owner` (secret `amnesic_owner_url`, ou `amnesic_preprod_owner_url`, créé par `init-db` de 2.4 et passé en `DATABASE_URL`) ; passer `:current` en `:previous` et la nouvelle image en `:current`, redémarrer ; contrôler : unité active, `/v1/inconnue` → `404`, HSTS une fois, pas de `configuration invalide` dans journald.

    **Migrations en deux temps** : une release ne fait qu'ajouter (colonnes nulles, tables, index `CONCURRENTLY`) ; ce qui retire attend la release suivante. **Retour arrière** : `:previous` redevient `:current`, puis redémarrage, sans défaire les migrations ; le contrôle de [3.7](003-07-commandes-de-release.md) accepte une base en avance.
12. **Arrêt propre** (contrat posé ici, implémenté en [004-09](004-09-attente-wait-et-since.md)) : au `SIGTERM`, Bandit n'accepte plus de connexion et laisse finir les requêtes courtes ; un `wait` en cours reçoit aussitôt `503` avec `Retry-After: 5`, et nginx répond de même pendant le redémarrage ; le délai d'arrêt de Bandit (`shutdown_timeout`, à vérifier) reste sous `StopTimeout=` ; le délai de lecture (`thousand_island_options: [read_timeout: …]`) prend la valeur d'E7, sans la redéfinir.
13. **Redémarrage et coupures** : après un redémarrage de la machine ou une coupure de courant ([2.7](002-07-supervision-et-coupures.md)), PostgreSQL, les deux instances et nginx repartent seuls ; `timedatectl` montre `NTPSynchronized=yes` (`chrony`, [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)).

## Comportements à préserver

| V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| GET/HEAD en clair → `301` sans port ; autre méthode → `403` JSON | Identique, rendu par Phoenix derrière le port 80 de nginx ; ce port n'est pas ouvert sur la box | EC-31 : une URL `http://` venue d'Internet n'aboutit plus (visible au jalon 6) |
| Une seule redirection, HSTS une fois | Identique : le proxy ne redirige pas et n'ajoute pas d'en-tête | — |
| `413` JSON avec `max_body_size` | Rendu par Phoenix : le proxy accepte 64 Mio sur `/v1/messages` | — |
| `wait=60` sans coupure | Délais fixés par E7 (90 s proposés) | — |
| Aucun fichier interne servi | nginx sans `root`, Phoenix sans `Plug.Static`, aucun fichier de pièce ([3.5](003-05-pieces-jointes-en-postgresql.md)) | — |
| `X-Forwarded-For` lu pour les seuls proxys de confiance | Le proxy écrase l'en-tête ; une seule adresse de confiance | — |
| Hôte indisponible : page d'OVH | Phoenix arrêté : `503` JSON + `Retry-After: 5` ; machine ou box coupée : connexion impossible ([2.7](002-07-supervision-et-coupures.md)) | Hors contrat : le SDK relance |
| Attente coupée par l'hébergeur, sans règle | `503` + `Retry-After: 5` à l'arrêt | Hors contrat, idem |
| Déploiement par FTP | Archive d'image, migration, redémarrage, retour par étiquette | Exploitation (README) |

## Tests

- **Banc proxy en CI** (job `v2-images`) : la release et le gabarit nginx dans deux conteneurs, certificat auto-signé. On vérifie :
  - `nginx -t` passe ; un `X-Forwarded-For` forgé est écrasé ; HSTS présent une seule fois ; `Server` sans version ;
  - `GET http://…/v1/messages` → `301` ; `POST http://…/v1/messages` → `403` JSON ;
  - `/.env` et `/etc/passwd` reçoivent un `404` JSON de Phoenix ;
  - un corps de 9 Mio + 1 octet sur `/v1/messages/x/part/1` est traité par Phoenix et non refusé par nginx, et `/var/lib/nginx/body` reste vide ;
  - Phoenix arrêté → `503`, `Retry-After: 5` et JSON (HTML sous `/v1/app`) ;
  - journaux : `awk '$5 >= 500'` ne rend que les `5xx`, `$8` distingue un `503` de nginx d'un `503` de Phoenix, et une requête `?token=<valeur>` faite Phoenix arrêté ne laisse cette valeur dans aucun fichier de `/var/log/nginx` ;
  - un `403` rendu par Phoenix **avant** la lecture d'un corps de 50 Mo arrive au client en `403`, et non en `502` (à vérifier).
- **Préproduction** : les vérifications `curl` des critères de sortie du jalon, sur la machine ; `https://api-preprod.mondomaine.fr/v1/inconnue` → `404` depuis l'extérieur (réseau mobile, [2.3](002-03-box-dns-et-resolution-locale.md)) ; le `POST /v1/health` du relais PHP de préproduction reçoit `501` ; `systemctl show amnesic-api-preprod -p Slice -p MemoryMax` et `systemd-cgls` montrent la tranche `amnesic-preprod.slice` ; `systemctl show amnesic-api -p OnFailure -p After` montre l'alerte et `time-sync.target` ; un déploiement puis un retour arrière, chronométrés (indisponibilité visée : 10 s au plus, à vérifier) ; un redémarrage de la machine ; un balayage de ports depuis l'extérieur.
- **Plus tard** : `wait=60` et la suite de contrat à travers le proxy sont rejoués en [004-11](004-11-compatibilite-sdk-et-parite.md).

## Critères d'acceptation

- [ ] Les vérifications « en préproduction, à travers le proxy » du jalon passent toutes.
- [ ] Le relais PHP de préproduction reçoit `501` à `POST /v1/health`, et son adresse observée est dans `API_RELAY_ALLOWED_IPS`.
- [ ] Le banc proxy est vert en CI.
- [ ] Le balayage extérieur ne montre que les ports 25 et 443 ; la sonde extérieure de [2.7](002-07-supervision-et-coupures.md) vérifie `https://api-preprod.mondomaine.fr/v1/inconnue`.
- [ ] `amnesic-api-preprod` tourne dans `amnesic-preprod.slice` avec son `MemoryMax=` ; `amnesic-api` porte `After=time-sync.target` et `OnFailure=amnesic-alert@%n.service`.
- [ ] Le certificat couvre `api.mondomaine.fr` et `api-preprod.mondomaine.fr`, et `certbot renew --dry-run` recharge nginx.
- [ ] Le déploiement et le retour arrière sont répétés en préproduction, avec leurs durées notées au journal de [001-07](001-07-strategie-de-bascule-et-communication.md).
- [ ] La décision « port 80 transmis à Phoenix, fermé sur la box » (EC-31) et le format `amnesic` du journal d'accès sont écrits dans le README de `v2/api`.
- [ ] `journalctl` et `/var/log/nginx` ne contiennent ni `mpt_` ni jeton du relais après la recette.

## Points d'attention

- **Port 80** : la V1 répond en clair (`301`, `403`). La box ne redirige pas le 80 ([D4](001-01-decisions-architecture.md)) : après [006-05](006-05-bascule-de-production.md), un navigateur qui tape `http://api.mondomaine.fr` n'obtient rien (le SDK et les relais exigent déjà `https://`). C'est l'écart EC-31 du registre de [1.3](001-03-specification-du-contrat-v1.md), annoncé au jalon 6 ([1.7](001-07-strategie-de-bascule-et-communication.md), J-7 de 6.5). Les `301` et `403` restent servis par Phoenix et vérifiés depuis la machine.
- Podman peut recopier le `/etc/hosts` de l'hôte dans les conteneurs (`base_hosts_file`, à vérifier) : une entrée vers `127.0.0.1` y mènerait au conteneur lui-même. D'où l'IP locale fixe de la machine dans `/etc/hosts` et `AddHost=`.
- Si le `403` ou le `413` anticipé devient `502` derrière `proxy_request_buffering off`, le relais rejouerait sans fin. Repli : remettre la mise en tampon avec `client_body_buffer_size 64m`, pour garder les corps en mémoire, jamais sur le disque.
- Le niveau `crit` cache aussi les erreurs TLS et de connexion à Phoenix. Pour un dépannage, on l'abaisse le temps de l'essai, puis on efface ce journal.
- `journalctl -u amnesic-api` doit montrer la sortie du conteneur ; l'effet de `LogDriver=journald` reste à vérifier sur le Podman de Debian 13.
- Jusqu'au [Jalon 4](004-api-phoenix-routes.md), le relais PHP de préproduction reçoit aussi `501` à `POST /v1/messages` : il le traite comme transitoire ([`ApiClient.php`](../../../relay/src/ApiClient.php) : seuls 400, 413, 415 et 422 sont définitifs). Les mails de préproduction restent dans le Mailpit de préproduction et sont réessayés : ce n'est pas une panne.
- La préproduction partage la machine et PostgreSQL avec la réception V1 de production : ses essais de charge se font hors des fenêtres de [001-07](001-07-strategie-de-bascule-et-communication.md), sous les bornes de mémoire.
- `podman exec` doit voir les secrets exposés en variables d'environnement (à vérifier), sinon `rpc` et `eval` n'ont ni cookie ni `DATABASE_URL`.
