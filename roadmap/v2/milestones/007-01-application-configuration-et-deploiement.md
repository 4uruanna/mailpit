# Étape 7.1 — Application, configuration et déploiement

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [1.6 — Socle Elixir et CI](001-06-socle-elixir-et-ci.md) ; [1.2](001-02-essais-de-faisabilite.md) (E2, montage de la socket) ; [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) (bases et rôles du relais) ; [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md) et [8.1](008-01-installation-et-socle-sans-envoi.md) (groupe `postfix`, `/var/spool/postfix`) pour l'installation sur la machine · **Taille** : M

## Objectif

L'application OTP `amnesic_relay` démarre sous un arbre de supervision fixe. Elle lit et valide ses variables `RELAY_*`, joint sa base PostgreSQL par la socket Unix de l'hôte ([D21](001-01-decisions-architecture.md)), journalise au format V1 et refuse une seconde instance sur la même base. Sa release tourne dans une image Debian 13 sous Podman Quadlet, avec :
- un réseau dédié, sans sortie vers Internet ;
- le dossier de la socket LMTP et `/run/postgresql` montés, aucun volume de données ;
- une sonde de santé qui reflète l'état réel.

Pour le vérifier sur la machine : `systemctl start amnesic-relay-preprod` écrit la ligne de démarrage attendue et `podman healthcheck run amnesic-relay-preprod` répond sain. Avec une URL `http://` ou un jeton trop court, le relais s'arrête avec le code 1 et écrit `configuration invalide : …`.

## Existant V1

- **Démarrage** ([`bin/relay.php`](../../../relay/bin/relay.php)) : le processus est PID 1 (R-PROC-01). Il lit la configuration une seule fois ([`Config.php`](../../../relay/src/Config.php)). En cas d'erreur, il écrit `[relay] ERROR configuration invalide : <message>` et sort avec le code 1 (R-PROC-02).
- **Instance unique** : socket abstraite `\0mailpit-relay.lock`. Une seconde instance écrit `un autre relais tourne déjà dans ce conteneur : arrêt` et sort avec le code 1 (R-PROC-03).
- **Processus** : un récepteur `php -S` et un ping de santé séparé ; si l'un s'arrête, `<nom> s'est arrêté`, puis code 1 (R-PROC-04 à 06). `SIGTERM` donne `arrêt demandé` et le code 0 (R-PROC-07).
- **Ligne de démarrage** (R-PROC-10), citée par l'étape 3.2 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) : `[relay] INFO  démarrage : écoute sur 0.0.0.0:8080, Mailpit=http://mailpit:8025 (auth oui), API=https://api.mondomaine.fr (jeton 3f9a…), recherche « … » toutes les 30 s, ping de santé toutes les 30 s`. Le jeton n'y paraît que par ses 4 premiers caractères.
- **Règles de lecture** : valeur trimée, vide = absente (R-CFG-01) ; entiers en chiffres seuls, `>= 1` ou `>= 0` (R-CFG-03) ; booléens `1/true/on/yes`, `0/false/off/no` (R-CFG-04). Messages exacts :
  - `RELAY_API_URL manquante ou invalide (ex. https://api.mondomaine.fr)` ;
  - `RELAY_API_URL ne doit pas contenir de « ?… » : le jeton va dans RELAY_API_TOKEN`, aussi pour un fragment `#…` ; le `/` final est retiré ;
  - `RELAY_API_URL doit commencer par https:// : …` (`http://` seulement vers `localhost`, `127.0.0.1` ou `::1`, R-SEC-01) ;
  - `RELAY_API_TOKEN manquant ou trop court (32 caractères minimum, sans espace) : même valeur que webhook.token de l'API` (R-SEC-03) ;
  - `<NOM> doit être un entier positif` (ou `positif ou nul`), `<NOM> doit valoir true ou false`.
- **Journal** ([`Log.php`](../../../relay/src/Log.php)) : une ligne par événement sur stderr, `[relay] %-5s %s`, donc `[relay] INFO  …`, `[relay] WARN  …`, `[relay] ERROR …`, sans horodatage (journald date) (R-LOG-01). Le dépannage de la [Partie 7](../../../docs/mailpit/07-relay.md) cite ces lignes.
- **Conteneur** ([`Containerfile`](../../../relay/Containerfile)) : PHP 8.5 Alpine, `www-data`, `STOPSIGNAL SIGTERM`, lecture seule, sans volume ni port publié (R-CTR-01, R-SEC-10). L'image est construite sur le serveur.
- **Quadlet** `mailpit-relay.container` ([Partie 7](../../../docs/mailpit/07-relay.md)) : `EnvironmentFile=/etc/mailpit/relay.env` en 0600 (R-SEC-08), réseau `mailpit` en `10.89.25.0/24`, `Restart=always` (R-CTR-02). Avec ufw, il faut `ufw route allow from 10.89.25.0/24` et le DNS interne vers `10.89.25.1` port 53, sinon `Resolving timed out` (R-CTR-03, SYS-02, NET-01).
- **Santé** : `GET /health` répond `200` sans regarder le worker ni l'API (R-RCV-02).
- **Variables** ([`relay.env.example`](../../../relay/relay.env.example)) : `RELAY_API_URL`, `RELAY_API_TOKEN`, `RELAY_LABEL`, `RELAY_TIMEOUT` (60), `RELAY_HEARTBEAT_INTERVAL` (30, 0 = désactivé) ; plus celles de Mailpit (tableau ci-dessous).

## Travail à réaliser

1. **Arbre de supervision** (`lib/amnesic_relay/application.ex`). `AmnesicRelay.Supervisor` est en `rest_for_one`, dans cet ordre :
   1. `AmnesicRelay.Repo` (pool Ecto de 10 connexions, constante à revoir après E3) et `AmnesicRelay.Queue.Lock`, connexion à part qui tient le verrou d'instance ([7.3](007-03-file-d-attente-postgresql.md)) ;
   2. `AmnesicRelay.Delivery.Supervisor` en `one_for_one`. Il porte deux pools Finch séparés (API et ping), `AmnesicRelay.Worker` ([7.6](007-06-worker-et-client-api.md)), la purge de l'archive ([7.8](007-08-refus-archive-et-commandes.md)), `AmnesicRelay.Heartbeat` si l'intervalle est > 0 ([7.9](007-09-ping-de-sante.md)) et `AmnesicRelay.Health` (point 9) ;
   3. `AmnesicRelay.Lmtp` ([7.2](007-02-serveur-lmtp.md)), démarré en dernier et donc arrêté en premier.

   Un enfant qui redémarre en boucle épuise `max_restarts` : l'application s'arrête, la VM sort avec un code non nul, et systemd relance l'unité. L'application doit donc être `:permanent` dans la release (défaut de `mix release`, à vérifier).
2. **Configuration** (`AmnesicRelay.Config`), lue dans `Application.start/2`, pas dans `config/runtime.exs`, pour garder la maîtrise du message et du code de sortie. Résultat rangé dans `:persistent_term`. Mêmes règles V1 : trim, vide = absente, entiers en chiffres seuls.

   | Variable | Statut | Défaut | Règle |
   |---|---|---|---|
   | `RELAY_API_URL` | reprise | obligatoire | messages V1 identiques ; ni `?`, ni `#`, ni `http://` hors boucle locale ; `/` final retiré |
   | `RELAY_API_TOKEN` | reprise | obligatoire | ≥ 32 caractères, sans espace ; fin du message adaptée : `… : un des jetons de relais de l'API` ([D23](001-01-decisions-architecture.md)) |
   | `RELAY_LABEL` | reprise | vide | CR et LF retirés (R-SEC-05) ; envoyé en `Mailpit-Label` ([D18](001-01-decisions-architecture.md)) |
   | `RELAY_TIMEOUT` | reprise | `60` | entier ≥ 1, délai total d'une requête ([7.6](007-06-worker-et-client-api.md)) |
   | `RELAY_HEARTBEAT_INTERVAL` | reprise | `30` | entier ≥ 0 ; `0` désactive le ping ([7.9](007-09-ping-de-sante.md)) |
   | `RELAY_DATABASE_URL` | nouvelle (secret Podman de [2.4](002-04-serveur-postgresql.md), point 11) | obligatoire | URL Ecto du rôle `*_app`, socket `/run/postgresql` (option `socket_dir`, syntaxe à vérifier) ; `RELAY_DATABASE_URL manquante ou invalide` ; jamais journalisée, sauf le nom de la base et du rôle |
   | `RELAY_QUEUE_MAX_BYTES` | nouvelle | `5368709120` (5 Gio) | entier ≥ 1, plafond de la file ([7.3](007-03-file-d-attente-postgresql.md), [D29](001-01-decisions-architecture.md)) |
   | `RELAY_LMTP_SOCKET` | nouvelle | `/var/spool/postfix/private/amnesic-relay/lmtp` | chemin absolu, dossier parent existant ([7.2](007-02-serveur-lmtp.md)) ; `…/amnesic-relay-preprod/lmtp` en préproduction |
   | `RELAY_UNIT_NAME` | nouvelle | `amnesic-relay` | égal à `ContainerName=` (point 11) ; cité par `status` et les messages des commandes ([7.8](007-08-refus-archive-et-commandes.md)), jamais écrit en dur |
   | `RELAY_LMTP_TCP`, `RELAY_LMTP_PASSWORD` | nouvelles (repli) | vides | adresse d'écoute dans le conteneur, publiée sur `127.0.0.1` seulement ; mot de passe ≥ 32 caractères ; exclusives de la socket ([7.2](007-02-serveur-lmtp.md)) |
   | `RELAY_LMTP_MAX_SIZE` | nouvelle | `53477376` (50 Mo + 1 Mio) | entier ≥ 1 ; WARN au démarrage s'il est sous `52428800` ([D29](001-01-decisions-architecture.md)) |
   | `RELAY_LMTP_MAX_RECIPIENTS` | nouvelle | `1000` | entier ≥ 1 ; WARN s'il est sous `1000` (`smtpd_recipient_limit` de [8.5](008-05-limites-et-protections.md)) |
   | file de Postfix, archive | nouvelles | — | nommées et validées dans [7.8](007-08-refus-archive-et-commandes.md) et [7.9](007-09-ping-de-sante.md), mêmes règles |
   | `RELAY_MAILPIT_URL`, `RELAY_MAILPIT_AUTH`, `RELAY_POLL_INTERVAL`, `RELAY_BATCH_SIZE`, `RELAY_QUERY`, `RELAY_TAG_DONE`, `RELAY_TAG_FAILED`, `RELAY_KEEP_UNREAD`, `RELAY_LISTEN` | obsolètes | — | ignorées ; `WARN variable obsolète ignorée : <NOM> (liée à Mailpit)` |

   La première erreur arrête tout : `[relay] ERROR configuration invalide : <message>`, écrit directement sur stderr, puis `System.halt(1)`.
3. **Secrets** : le jeton et l'URL de la base sont lus par une fonction de `AmnesicRelay.Config`, jamais copiés dans l'état d'un processus. Les processus qui touchent la configuration implémentent `format_status/1`. Les erreurs de Req et de Finch sont journalisées par leur message seul, jamais par `inspect/1` de la requête (en-tête `Authorization`) ; celles de Postgrex par leur message et leur code SQLSTATE, jamais par les options de connexion.
4. **Journal** : un formateur `AmnesicRelay.LogFormatter` pour le handler `:logger_std_h`, sur stderr. Il écrit `[relay] INFO  `, `[relay] WARN  ` et `[relay] ERROR ` (largeur 5 + espace, comme `%-5s`), sans horodatage ni métadonnées, une ligne par événement. Les rapports de plantage OTP passent par le même formateur, coupés à une ligne. Les textes repris de la V1 restent identiques, sauf écart écrit dans l'étape qui les porte.
5. **Ligne de démarrage**, écrite quand `AmnesicRelay.Lmtp` écoute : `démarrage : écoute sur <socket>, base <base> (<n> en attente, <m> refusé(s), plafond <x> Gio), API=<url> (jeton 3f9a…), libellé « <label> », ping de santé toutes les <n> s` (ou `ping de santé désactivé`). Base pas encore jointe : `base <base> (indisponible)`. Avec le repli TCP, `<socket>` devient `<adresse>:<port> (mot de passe exigé)`.
6. **Instance unique** : la socket LMTP ([7.2](007-02-serveur-lmtp.md)) et le verrou consultatif de la base ([7.3](007-03-file-d-attente-postgresql.md)) font office de verrous. Dans les deux cas : `un autre relais utilise déjà cette base : arrêt`, code 1.
7. **Base et migrations** :
   - authentification `scram-sha-256` sur la socket (`pg_hba.conf` de [2.4](002-04-serveur-postgresql.md)), rôle `amnesic_relay_app` (`amnesic_relay_preprod_app`), sans `CREATE` ni `TRUNCATE` ;
   - migrations Ecto dans `v2/relay/priv/repo/migrations/`, seulement additives, jouées par `amnesic-relay migrate` dans un conteneur ponctuel de la nouvelle image, avec `RELAY_DATABASE_OWNER_URL` (rôle `*_owner`, nom proposé), lue dans le secret `amnesic_relay_owner_url` (`amnesic_relay_preprod_owner_url`) créé par `init-db` de [2.4](002-04-serveur-postgresql.md), comme l'API ([3.7](003-07-commandes-de-release.md), [3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
   - dès que la base répond : migration de la release absente, `[relay] ERROR migrations en attente : lancez « amnesic-relay migrate »` et code 1 ; base en avance (retour à `:previous`) acceptée ;
   - base indisponible au démarrage : le relais démarre quand même, réessaie toutes les 5 s, journalise sans inondation ([7.9](007-09-ping-de-sante.md)) et la session LMTP répond `451 4.3.0` ([7.2](007-02-serveur-lmtp.md)). Postfix garde les mails.

   Écarté : migrations jouées au démarrage par le relais lui-même, qui donneraient `CREATE` au rôle d'exécution.
8. **Arrêt propre** et **release** :
   - `SIGTERM` donne `arrêt demandé`, l'arrêt ordonné de l'arbre (LMTP d'abord), puis le code 0, sous `StopTimeout=` (point 11) ;
   - `rel/env.sh.eex` : `RELEASE_DISTRIBUTION=name`, `RELEASE_NODE=amnesic_relay@127.0.0.1`, `ERL_EPMD_ADDRESS=127.0.0.1`, `-kernel inet_dist_use_interface {127,0,0,1}`, cookie lu dans `RELEASE_COOKIE`, comme l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
   - `v2/relay/Containerfile` de [1.6](001-06-socle-elixir-et-ci.md), plus : utilisateur `amnesic-relay` à UID et GID fixes, `/app/bin/healthcheck` (point 9), points de montage `/run/postgresql` et `/var/spool/postfix/private/amnesic-relay` créés vides, `ca-certificates` ([7.6](007-06-worker-et-client-api.md)), aucun `EXPOSE`.
9. **Sonde de santé** : `AmnesicRelay.Health` vérifie toutes les 10 s que la session LMTP répond à `LHLO` sur sa propre socket et que le worker a bouclé depuis moins de 2 min. Il réécrit le fichier `amnesic-relay.health` du `tmpfs` monté sur `/tmp` (`ok` ou `ko : <raison>`, avec l'heure). `/app/bin/healthcheck`, script shell sans VM, sort avec 0 si le fichier date de moins de 30 s et contient `ok`. Ni l'API ni PostgreSQL n'entrent dans la sonde : un redémarrage du relais ne les réparerait pas. Le ping, `status` et `amnesic-db-check` ([2.4](002-04-serveur-postgresql.md)) les surveillent.
10. **Accès à l'API** ([D4](001-01-decisions-architecture.md)) : relais et API sont sur la même machine, sans hairpin NAT ([2.3](002-03-box-dns-et-resolution-locale.md)). Résolution locale : `AddHost=api-preprod.mondomaine.fr:host-gateway` (`api.mondomaine.fr` en production ; version de Podman à vérifier ; repli : `AddHost=<nom>:IP_LOCALE`, l'IP locale fixe de 2.3, jamais `IP_DU_SERVEUR` ni `127.0.0.1`). HTTPS et le certificat du nom restent valides. Premier ping, puis lecture de l'adresse vue par l'API dans la ligne `[ip-filter]` : c'est elle qui entre dans `API_RELAY_ALLOWED_IPS` (préproduction ici, `10.89.32.0/24` attendu ; production : `10.89.31.0/24`, plage du réseau `amnesic-relay`, ajoutée d'avance avec le jeton `elixir-prod` en [9.1](009-01-recette-de-bout-en-bout.md), point 2, sur la foi de l'adresse relevée en préproduction ; un `403` au premier ping se corrige avec la ligne `[ip-filter]`). Contrôle : `amnesic-relay rpc` appelle `AmnesicRelay.Http` ([7.6](007-06-worker-et-client-api.md)) vers `/v1/inconnue`, qui doit répondre `404` en HTTPS vérifié.
11. **Quadlet** (`v2/relay/deploy/`), mêmes clés que l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)) :
    - `amnesic-relay.network` : `NetworkName=amnesic-relay`, `Subnet=10.89.31.0/24` (plage libre à vérifier par `podman network ls`), aucun autre conteneur ;
    - `amnesic-relay.container` : `ContainerName=amnesic-relay` et `Environment=RELAY_UNIT_NAME=amnesic-relay` (sans cette clé, `podman exec` échoue) ; `Image=localhost/amnesic-relay:current`, `Network=amnesic-relay.network`, `LogDriver=journald` ; `ReadOnly=true`, `Tmpfs=/tmp`, `Environment=RELEASE_TMP=/tmp`, `DropCapability=ALL`, `NoNewPrivileges=true` ; `Environment=ERL_CRASH_DUMP_SECONDS=0` (un vidage pourrait contenir les secrets, à vérifier) ;
    - `EnvironmentFile=/etc/amnesic/relay.env` (0600, sans secret) ; `Secret=…,type=env,target=…` pour `RELAY_API_TOKEN` et `RELEASE_COOKIE`, créés ici ; `Secret=amnesic_relay_app_url,type=env,target=RELAY_DATABASE_URL` (`amnesic_relay_preprod_app_url` en préproduction), secret créé par `init-db` de [2.4](002-04-serveur-postgresql.md), jamais recréé ici ;
    - `Volume=/run/postgresql:/run/postgresql` (lecture seule si la connexion à la socket le permet, à vérifier) ; `Volume=/var/spool/postfix/private/amnesic-relay:/var/spool/postfix/private/amnesic-relay` et `GroupAdd=` du GID `postfix` de l'hôte (E2) ;
    - `HealthCmd=/app/bin/healthcheck`, `HealthInterval=30s`, `HealthRetries=3`, `HealthStartPeriod=30s`, `HealthOnFailure=kill` (version de Podman à vérifier) ; `StopTimeout=60`, au-dessus des 30 s laissées à un `DATA` ([7.2](007-02-serveur-lmtp.md)) ; `TimeoutStopSec=90` ;
    - `[Unit] After=network-online.target time-sync.target postgresql.service postfix.service` (horloge juste pour `Created`, [2.7](002-07-supervision-et-coupures.md)), `[Service] Restart=always` ; pour `amnesic-relay`, drop-in `OnFailure=amnesic-alert@%n.service` ([2.7](002-07-supervision-et-coupures.md)). [8.3](008-03-transport-lmtp-et-file.md) ajoute l'`ExecStartPost=` qui vide la file de Postfix ; [8.8](008-08-supervision-de-la-file.md), le montage de `/run/amnesic` en lecture seule ([7.9](007-09-ping-de-sante.md)) ;
    - ufw : le relais ne sort pas vers Internet. Il ne joint que nginx de l'hôte sur 443, déjà ouvert ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; `ufw allow proto tcp from 10.89.31.0/24 to any port 443` le dit explicitement. Aucune règle `route`, aucun DNS externe (`AddHost=`, à vérifier).
12. **Livraison et instances** :
    - `podman save`, copie, `deploy/bin/deploy-relay <instance> <archive>` : SHA-256 vérifié, image chargée, `migrate` joué (point 7), `:current` glissé en `:previous` (`:preprod-current` en `:preprod-previous`), redémarrage ; le tag `:test` est refusé ([7.10](007-10-tests-et-ci.md)). Avec `--sans-demarrage`, sur le modèle de `deploy-api` ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 11) : même séquence, du SHA-256 aux étiquettes, sans redémarrage (un `systemctl restart` démarrerait une unité arrêtée) ; option refusée si l'unité est active ; contrôle : `systemctl is-active <instance>` → `inactive` ;
    - `/usr/local/bin/amnesic-relay` lance `podman exec -i amnesic-relay /app/bin/<commande>` et recopie stderr dans journald (`systemd-cat -t amnesic-relay`) ; `AMNESIC_RELAY_INSTANCE=preprod` vise `amnesic-relay-preprod`. Relais arrêté, `status` et `show` passent par un conteneur ponctuel de la même image, qui lit la base en lecture seule ([7.8](007-08-refus-archive-et-commandes.md)) ;
    - **préproduction** `amnesic-relay-preprod` (nom de l'unité, de `ContainerName=` et de `RELAY_UNIT_NAME`), installée et démarrée ici, sans transport Postfix ([8.6](008-06-chaine-de-preproduction.md) la branche) : réseau `amnesic-relay-preprod` en `10.89.32.0/24`, `Options=isolate=true` comme en [2.6](002-06-preproduction-sur-la-machine.md) et [3.9](003-09-release-proxy-tls-et-preproduction.md) ; base `amnesic_relay_preprod` ; dossier de socket `/var/spool/postfix/private/amnesic-relay-preprod/`, créé ici à la main avec les droits de [7.2](007-02-serveur-lmtp.md), puis par `tmpfiles.d` en [8.3](008-03-transport-lmtp-et-file.md) ; `[Service] Slice=amnesic-preprod.slice` et `MemoryMax=` borné ([2.6](002-06-preproduction-sur-la-machine.md), [D28](001-01-decisions-architecture.md), valeur à vérifier) ; `/etc/amnesic/relay-preprod.env` : `RELAY_LABEL=elixir-preprod`, `RELAY_API_URL=https://api-preprod.mondomaine.fr`, `RELAY_QUEUE_MAX_BYTES=1073741824` et `RELAY_ARCHIVE_MAX_BYTES=1073741824` (1 Gio chacun, plafonds de [2.4](002-04-serveur-postgresql.md)), `RELAY_POSTFIX_QUEUE_FILE` vide jusqu'à [8.8](008-08-supervision-de-la-file.md) ; jeton `elixir-preprod` dans `API_RELAY_TOKENS` de l'API de préproduction ([D23](001-01-decisions-architecture.md)) ;
    - **production** `amnesic-relay` : fichiers installés, base `amnesic_relay` migrée, unité jamais démarrée ici (Quadlet sans section `[Install]`, à vérifier). Elle est installée, puis mise à jour (images du jalon 8, candidate `v2-jalon-9-rcN` de [9.1](009-01-recette-de-bout-en-bout.md)), par `deploy-relay --sans-demarrage amnesic-relay <archive>` seulement, jusqu'au point 2 de 9.1 ; contrôle : `systemctl is-active amnesic-relay` → `inactive`. Le jeton `elixir-prod` et la première mise en marche viennent avec la recette de [9.1](009-01-recette-de-bout-en-bout.md) ; la mise en production, en [9.3](009-03-bascule-de-production.md).
13. **Sauvegarde** ([D26](001-01-decisions-architecture.md)) : fragment `/etc/amnesic/backup.d/relay.conf` (nom proposé, format de [2.5](002-05-sauvegardes-hors-de-la-maison.md)) :
    - jeu « configuration » : Quadlets `amnesic-relay*`, `/etc/amnesic/relay*.env`, `deploy-relay`, `/usr/local/bin/amnesic-relay` ;
    - jeu « secrets » : secrets Podman du relais, par directives `podman-secret` : jetons et `RELEASE_COOKIE` des deux instances, mot de passe du repli TCP, et les secrets d'URL de [2.4](002-04-serveur-postgresql.md) sous leur nom (`amnesic_relay_app_url`, `amnesic_relay_owner_url`, `amnesic_relay_preprod_app_url`, `amnesic_relay_preprod_owner_url`), exportés par `podman secret inspect --showsecret` (version de Podman à vérifier) ;
    - jamais les données des bases `amnesic_relay*` (file et archive) : après une perte, `init-db --recreate amnesic_relay` (ou `amnesic_relay_preprod`, [2.4](002-04-serveur-postgresql.md)), puis `amnesic-relay migrate` recrée leur schéma vide.

## Comportements à préserver

| V1 | V2 | |
|---|---|---|
| `configuration invalide : <message>`, code 1 | identique | préservé |
| Messages de `RELAY_API_URL`, entiers, booléens | identiques | préservé |
| Message du jeton : `… : même valeur que webhook.token de l'API` | `… : un des jetons de relais de l'API` | écart de texte volontaire ; plus de `webhook.token` en V2 |
| `[relay] %-5s %s` sur stderr, sans horodatage | identique | préservé (R-LOG-01) |
| Ligne de démarrage, jeton réduit à 4 caractères | même principe, nouveaux éléments (socket, base, plafond) | adapté |
| Second relais : `… tourne déjà dans ce conteneur : arrêt` | `un autre relais utilise déjà cette base : arrêt` | adapté ; le verrou porte sur la base |
| `SIGTERM` : `arrêt demandé`, code 0 | identique | préservé |
| Lecture seule, sans volume, aucun port publié | lecture seule, aucun volume de données, aucun port publié ; socket LMTP et socket de PostgreSQL montées | adapté ([D21](001-01-decisions-architecture.md)) |
| Sortie du réseau Podman vers Internet (ufw `route`) | aucune sortie : API sur la même machine | changement volontaire ([D4](001-01-decisions-architecture.md)) |
| `/health` sans état réel | sonde qui teste LMTP et worker | changement volontaire |
| Variables Mailpit | ignorées avec WARN | obsolètes |

Tous ces écarts sont d'exploitation : ils vont au README de `v2/relay` ([9.6](009-06-documentation-de-la-reception.md)), pas au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **Portés** de [`ConfigTest.php`](../../../relay/tests/ConfigTest.php), mêmes entrées et mêmes messages : URL absente, avec `?`, en `http://` vers un hôte distant ou vers `localhost`, `127.0.0.1` et `::1` ; jeton court ou avec espace ; `30s`, `-5`, `beaucoup` refusés ; `RELAY_HEARTBEAT_INTERVAL=0` accepté ; valeurs trimées.
- **Adaptés** de [`RelayProcessTest.php`](../../../relay/tests/RelayProcessTest.php), dont les 3 tests sont portés en [7.9](007-09-ping-de-sante.md) pour le volet ping. On en garde ici le principe, un vrai processus lancé : la release démarre, refuse une seconde instance sur la même base, puis s'arrête sur `SIGTERM` avec le code 0 (étiquette `:lent`).
- **Outillage créé ici** : `LogCapture` dans `v2/relay/test/support/` (lignes exactes, passées par `AmnesicRelay.LogFormatter`), repris par toutes les étapes suivantes.
- **Nouveaux** (ExUnit, job `v2-relay`, PostgreSQL de CI de [1.6](001-06-socle-elixir-et-ci.md)) :
  - variables nouvelles (bornes, chemins relatifs refusés, URL de base illisible) et WARN des variables obsolètes ;
  - migrations : base vide migrée, puis seconde passe sans effet ; migration manquante, arrêt avec le message attendu ; base indisponible au démarrage, `451` puis reprise ;
  - formateur : largeur des niveaux, une ligne par événement ;
  - sécurité : plantage provoqué d'un processus qui touche le jeton ou la base : ni le rapport ni le journal ne contiennent le jeton ou le mot de passe ;
  - sonde : socket supprimée ou worker bloqué donnent `ko` en moins de 30 s ; PostgreSQL arrêté laisse la sonde à `ok`.
- **Image** (job `v2-images`) : `--read-only`, socket du PostgreSQL de CI montée, démarrage, `healthcheck` sain, `SIGTERM` puis code 0, `id -u` non nul.
- **Machine** (manuel, consigné) : l'instance de préproduction démarre, la sonde est saine, le relais joint `api-preprod.mondomaine.fr`, et une connexion vers Internet (ports 25 et 443) est refusée ; `deploy-relay --sans-demarrage amnesic-relay` met à jour et migre la production en la laissant `inactive`, et l'option est refusée sur `amnesic-relay-preprod` démarrée.

## Critères d'acceptation

- [ ] Arbre de supervision conforme au point 1 ; un enfant qui plante en boucle arrête la VM avec un code non nul.
- [ ] Tous les cas portés de `ConfigTest` passent avec les messages V1.
- [ ] Aucune trace du jeton ni du mot de passe de la base dans les journaux, même après un plantage provoqué.
- [ ] Ligne de démarrage conforme au point 5, avec 4 caractères du jeton au plus.
- [ ] Image construite en CI, sans port publié, qui démarre et s'arrête proprement en `--read-only`.
- [ ] Instance `amnesic-relay-preprod` installée : base migrée, sonde saine, ping reçu par l'API de préproduction. Instance `amnesic-relay` installée, base migrée, non démarrée ; `deploy-relay --sans-demarrage` met à jour et migre la production sans la démarrer. Fragment de sauvegarde en place et repris par une sauvegarde de [2.5](002-05-sauvegardes-hors-de-la-maison.md).

## Points d'attention

- `podman exec` doit voir les secrets exposés en variables, sinon `rpc` n'a pas le cookie (même question qu'en [3.9](003-09-release-proxy-tls-et-preproduction.md), à vérifier).
- `GroupAdd=` et les droits du dossier de la socket sont le point fragile du montage. Si E2 échoue, appliquer le repli TCP de [7.2](007-02-serveur-lmtp.md) sans changer le reste de l'unité.
- Avec `HealthOnFailure=kill`, une sonde trop stricte relancerait le relais en boucle. D'où la règle : n'y mettre que des pannes qu'un redémarrage peut corriger.
- Le pool de 10 connexions par instance compte dans `max_connections` de PostgreSQL, à côté de l'API ([2.4](002-04-serveur-postgresql.md)).
- Le nom des unités (`amnesic-relay`, `amnesic-relay-preprod`) est cité par [5.9](005-09-utilisateurs-et-page-statut.md) et par la documentation de [9.6](009-06-documentation-de-la-reception.md) : ne plus le changer après cette étape.
