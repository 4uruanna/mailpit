# Étape 7.11 — Installation et mise en service

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md) (configuration, migrations, image), [7.2](007-02-serveur-lmtp.md), [7.3](007-03-file-d-attente-postgresql.md), [7.6](007-06-worker-et-client-api.md), [7.7](007-07-troncature.md), [7.8](007-08-refus-archive-et-commandes.md), [7.9](007-09-ping-de-sante.md) ; [1.2](001-02-essais-de-faisabilite.md) (E2, montage de la socket) ; [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) (bases et rôles du relais) ; [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md) et [8.1](008-01-installation-et-socle-sans-envoi.md) (groupe `postfix`, `/var/spool/postfix`) ; [4.11](004-11-compatibilite-sdk-et-parite.md) pour les critères de livraison à l'API ; [5.9](005-09-page-statut.md) pour le contrôle de la page Statut · **Taille** : M

## Objectif

La release du relais tourne sur la machine sous Podman Quadlet, avec :
- un réseau dédié, sans sortie vers Internet ;
- le dossier de la socket LMTP et `/run/postgresql` montés, aucun volume de données ;
- une sonde de santé qui reflète l'état réel.

L'instance de préproduction est démarrée et joint l'API de préproduction. Celle de production est installée, base migrée, sans avoir démarré. Le jalon 8 a besoin de la première pour [8.3](008-03-transport-lmtp-et-file.md), [8.6](008-06-chaine-de-preproduction.md) et [8.7](008-07-corpus-a-travers-postfix.md) : cette étape n'attend donc pas [7.10](007-10-tests-et-ci.md).

Pour le vérifier sur la machine : `systemctl start amnesic-relay-preprod` écrit la ligne de démarrage attendue et `podman healthcheck run amnesic-relay-preprod` répond sain.

## Existant V1

- **Quadlet** `mailpit-relay.container` ([Partie 7](../../../docs/mailpit/07-relay.md)) : `EnvironmentFile=/etc/mailpit/relay.env` en 0600 (R-SEC-08), réseau `mailpit` en `10.89.25.0/24`, `Restart=always` (R-CTR-02). Avec ufw, il faut `ufw route allow from 10.89.25.0/24` et le DNS interne vers `10.89.25.1` port 53, sinon `Resolving timed out` (R-CTR-03, SYS-02, NET-01).
- **Santé** : `GET /health` répond `200` sans regarder le worker ni l'API (R-RCV-02).

## Travail à réaliser

1. **Sonde de santé** : `AmnesicRelay.Health` (enfant de `Delivery.Supervisor`, [7.1](007-01-application-configuration-et-deploiement.md)) vérifie toutes les 10 s que la session LMTP répond à `LHLO` sur sa propre socket et que l'heure publiée par le worker ([7.6](007-06-worker-et-client-api.md)) a 30 s au plus. Le worker la publie toutes les 10 s, envoi en cours ou non : un envoi long ne rend donc jamais la sonde `ko`. Il réécrit le fichier `amnesic-relay.health` du `tmpfs` monté sur `/tmp` (`ok` ou `ko : <raison>`, avec l'heure). `/app/bin/healthcheck`, script shell sans VM ajouté à l'image de [7.1](007-01-application-configuration-et-deploiement.md), sort avec 0 si le fichier date de moins de 30 s et contient `ok`. Ni l'API ni PostgreSQL n'entrent dans la sonde : un redémarrage du relais ne les réparerait pas. Le ping, `status` et `amnesic-db-check` ([2.4](002-04-serveur-postgresql.md)) les surveillent.
2. **Accès à l'API** ([D4](001-01-decisions-architecture.md)) : relais et API sont sur la même machine, sans hairpin NAT ([2.3](002-03-box-dns-et-resolution-locale.md)). Résolution locale : `AddHost=api-preprod.mondomaine.fr:host-gateway` (`api.mondomaine.fr` en production ; version de Podman à vérifier ; repli : `AddHost=<nom>:IP_LOCALE`, l'IP locale fixe de 2.3, jamais `IP_DU_SERVEUR` ni `127.0.0.1`). HTTPS et le certificat du nom restent valides. Premier ping, puis lecture de l'adresse vue par l'API dans la ligne `[ip-filter]` : c'est elle qui entre dans `API_RELAY_ALLOWED_IPS` (préproduction ici, `10.89.32.0/24` attendu ; production : `10.89.31.0/24`, plage du réseau `amnesic-relay`, ajoutée d'avance avec le jeton `elixir-prod` en [9.1](009-01-recette-de-bout-en-bout.md), point 2, sur la foi de l'adresse relevée en préproduction ; un `403` au premier ping se corrige avec la ligne `[ip-filter]`). Contrôle : `amnesic-relay rpc` appelle `AmnesicRelay.Http` ([7.6](007-06-worker-et-client-api.md)) vers `/v1/inconnue`, qui doit répondre `404` en HTTPS vérifié.
3. **Quadlet** (`v2/relay/deploy/`), mêmes clés que l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)) :
   - `amnesic-relay.network` : `NetworkName=amnesic-relay`, `Subnet=10.89.31.0/24` (plage libre à vérifier par `podman network ls`), aucun autre conteneur ;
   - `amnesic-relay.container` : `ContainerName=amnesic-relay` et `Environment=RELAY_UNIT_NAME=amnesic-relay` (sans cette clé, `podman exec` échoue) ; `Image=localhost/amnesic-relay:current`, `Network=amnesic-relay.network`, `LogDriver=journald` ; `ReadOnly=true`, `Tmpfs=/tmp`, `Environment=RELEASE_TMP=/tmp`, `DropCapability=ALL`, `NoNewPrivileges=true` ; `Environment=ERL_CRASH_DUMP_SECONDS=0` (un vidage pourrait contenir les secrets, à vérifier) ;
   - `EnvironmentFile=/etc/amnesic/relay.env` (0600, sans secret) ; `Secret=…,type=env,target=…` pour `RELAY_API_TOKEN` et `RELEASE_COOKIE`, créés ici ; `Secret=amnesic_relay_app_url,type=env,target=RELAY_DATABASE_URL` (`amnesic_relay_preprod_app_url` en préproduction), secret créé par `init-db` de [2.4](002-04-serveur-postgresql.md), jamais recréé ici ;
   - `Volume=/run/postgresql:/run/postgresql` (lecture seule si la connexion à la socket le permet, à vérifier) ; `Volume=/var/spool/postfix/private/amnesic-relay:/var/spool/postfix/private/amnesic-relay` et `GroupAdd=` du GID `postfix` de l'hôte (E2) ;
   - `HealthCmd=/app/bin/healthcheck`, `HealthInterval=30s`, `HealthRetries=3`, `HealthStartPeriod=30s`, `HealthOnFailure=kill` (version de Podman à vérifier) ; `StopTimeout=60`, au-dessus des 30 s laissées à un `DATA` ([7.2](007-02-serveur-lmtp.md)) ; `TimeoutStopSec=90` ;
   - `[Service] MemoryMax=2G` sur `amnesic-relay` (valeur de départ, à caler sur les mesures de E3 et E4) : sans borne, un pic de mémoire du relais pourrait faire tuer PostgreSQL par le noyau ;
   - `[Unit] After=network-online.target time-sync.target postgresql.service postfix.service` (horloge juste pour `Created`, [2.7](002-07-supervision-et-coupures.md)), `[Service] Restart=always` ; pour `amnesic-relay`, drop-in `OnFailure=amnesic-alert@%n.service` ([2.7](002-07-supervision-et-coupures.md)). [8.3](008-03-transport-lmtp-et-file.md) ajoute l'`ExecStartPost=` qui vide la file de Postfix ; [8.8](008-08-supervision-de-la-file.md), le montage de `/run/amnesic` en lecture seule ([7.9](007-09-ping-de-sante.md)) ;
   - ufw : le relais ne sort pas vers Internet. Il ne joint que nginx de l'hôte sur 443, déjà ouvert ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; `ufw allow proto tcp from 10.89.31.0/24 to any port 443` le dit explicitement. Aucune règle `route`, aucun DNS externe (`AddHost=`, à vérifier).
4. **Livraison et instances** :
   - `podman save`, copie, `deploy/bin/deploy-relay <instance> <archive>` : SHA-256 vérifié, image chargée, arrêt du script si `getent passwd <uid>` ou `getent group <gid>` trouve sur l'hôte l'UID ou le GID de l'image ([1.6](001-06-socle-elixir-et-ci.md), point 10), `migrate` joué ([7.1](007-01-application-configuration-et-deploiement.md), point 7), `:current` glissé en `:previous` (`:preprod-current` en `:preprod-previous`), redémarrage ; le tag `:test` est refusé ([7.10](007-10-tests-et-ci.md)). Avec `--sans-demarrage`, sur le modèle de `deploy-api` ([3.10](003-10-deploiement-et-instance-de-production.md), point 3) : même séquence, du SHA-256 aux étiquettes, sans redémarrage (un `systemctl restart` démarrerait une unité arrêtée) ; option refusée si l'unité est active ; contrôle : `systemctl is-active <instance>` → `inactive` ;
   - `/usr/local/bin/amnesic-relay` lance `podman exec -i amnesic-relay /app/bin/<commande>` et recopie stderr dans journald (`systemd-cat -t amnesic-relay`) ; `AMNESIC_RELAY_INSTANCE=preprod` vise `amnesic-relay-preprod`. Relais arrêté, `status` et `show` passent par un conteneur ponctuel de la même image, qui lit la base en lecture seule ([7.8](007-08-refus-archive-et-commandes.md)) ;
   - **préproduction** `amnesic-relay-preprod` (nom de l'unité, de `ContainerName=` et de `RELAY_UNIT_NAME`), installée et démarrée ici, sans transport Postfix ([8.6](008-06-chaine-de-preproduction.md) la branche) : réseau `amnesic-relay-preprod` en `10.89.32.0/24`, `Options=isolate=true` comme en [2.6](002-06-preproduction-sur-la-machine.md) et [3.9](003-09-release-proxy-tls-et-preproduction.md) ; base `amnesic_relay_preprod` ; dossier de socket `/var/spool/postfix/private/amnesic-relay-preprod/`, créé ici à la main avec les droits de [7.2](007-02-serveur-lmtp.md), puis par `tmpfiles.d` en [8.3](008-03-transport-lmtp-et-file.md) ; `[Service] Slice=amnesic-preprod.slice` et `MemoryMax=` borné ([2.6](002-06-preproduction-sur-la-machine.md), [D28](001-01-decisions-architecture.md), valeur à vérifier) ; `/etc/amnesic/relay-preprod.env` : `RELAY_LABEL=elixir-preprod`, `RELAY_API_URL=https://api-preprod.mondomaine.fr`, `RELAY_QUEUE_MAX_BYTES=1073741824` et `RELAY_ARCHIVE_MAX_BYTES=1073741824` (1 Gio chacun, plafonds de [2.4](002-04-serveur-postgresql.md)), `RELAY_POSTFIX_QUEUE_FILE` vide jusqu'à [8.8](008-08-supervision-de-la-file.md) ; jeton `elixir-preprod` dans `API_RELAY_TOKENS` de l'API de préproduction ([D23](001-01-decisions-architecture.md)) ;
   - **production** `amnesic-relay` : fichiers installés, dont le service et la minuterie `amnesic-relay-check` ([7.8](007-08-refus-archive-et-commandes.md), point 12), non activée, base `amnesic_relay` migrée, unité jamais démarrée ici (Quadlet sans section `[Install]`, à vérifier). Elle est installée, puis mise à jour (images du jalon 8, candidate `v2-jalon-9-rcN` de [9.1](009-01-recette-de-bout-en-bout.md)), par `deploy-relay --sans-demarrage amnesic-relay <archive>` seulement, jusqu'au point 2 de 9.1 ; contrôle : `systemctl is-active amnesic-relay` → `inactive`. Le jeton `elixir-prod` et la première mise en marche viennent avec la recette de [9.1](009-01-recette-de-bout-en-bout.md) ; la mise en production, en [9.3](009-03-bascule-de-production.md).
5. **Sauvegarde** ([D26](001-01-decisions-architecture.md)) : fragment `/etc/amnesic/backup.d/relay.conf` (nom proposé, format de [2.5](002-05-sauvegardes-hors-de-la-maison.md)) :
   - jeu « configuration » : Quadlets `amnesic-relay*`, `/etc/amnesic/relay*.env`, `deploy-relay`, `/usr/local/bin/amnesic-relay`. Les unités `amnesic-relay-check` sont déjà dans `machine.conf` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ;
   - jeu « secrets » : secrets Podman du relais, par directives `podman-secret` : jetons et `RELEASE_COOKIE` des deux instances, mot de passe du repli TCP (si E2 échoue), et les secrets d'URL de [2.4](002-04-serveur-postgresql.md) sous leur nom (`amnesic_relay_app_url`, `amnesic_relay_owner_url`, `amnesic_relay_preprod_app_url`, `amnesic_relay_preprod_owner_url`), exportés par `podman secret inspect --showsecret` (version de Podman à vérifier) ;
   - jamais les données des bases `amnesic_relay*` (file et archive) : après une perte, `init-db --recreate amnesic_relay` (ou `amnesic_relay_preprod`, [2.4](002-04-serveur-postgresql.md)), puis `amnesic-relay migrate` recrée leur schéma vide.
6. **Contrôles sur la machine**, contre l'instance de préproduction : ceux que les étapes précédentes ne peuvent pas faire en CI (section Tests).

## Comportements à préserver

| V1 | V2 | |
|---|---|---|
| Lecture seule, sans volume, aucun port publié | lecture seule, aucun volume de données, aucun port publié ; socket LMTP et socket de PostgreSQL montées | adapté ([D21](001-01-decisions-architecture.md)) |
| Sortie du réseau Podman vers Internet (ufw `route`) | aucune sortie : API sur la même machine | changement volontaire ([D4](001-01-decisions-architecture.md)) |
| `/health` sans état réel | sonde qui teste LMTP et worker | changement volontaire |

Ces écarts d'exploitation vont eux aussi au README de `v2/relay` ([9.6](009-06-documentation-de-la-reception.md)).

## Tests

- **Nouveaux** (ExUnit, job `v2-relay`) :
  - sonde : socket supprimée, `ko` en moins de 30 s ; worker bloqué, `ko` en moins de 45 s (seuil de 30 s, puis un tour de sonde) ; PostgreSQL arrêté, sonde à `ok` ;
  - un envoi simulé de 5 min (horloge injectée) laisse la sonde à `ok`.
- **Image** (job `v2-images`) : `healthcheck` sain dans l'image de [7.1](007-01-application-configuration-et-deploiement.md) démarrée en `--read-only`.
- **Machine** (manuel, consigné) :
  - l'instance de préproduction démarre, la sonde est saine, le relais joint `api-preprod.mondomaine.fr`, et une connexion vers Internet (ports 25 et 443) est refusée ; depuis le conteneur, une connexion à PostgreSQL en tant que `postgres` est refusée ;
  - `deploy-relay --sans-demarrage amnesic-relay` met à jour et migre la production en la laissant `inactive`, et l'option est refusée sur `amnesic-relay-preprod` démarrée ;
  - `swaks --protocol LMTP --socket …` et `--pipeline` contre l'instance de préproduction ([7.2](007-02-serveur-lmtp.md)) ;
  - recette 4.3 bis de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) rejouée avec le relais Elixir ([7.7](007-07-troncature.md)).

## Critères d'acceptation

- [ ] Instance `amnesic-relay-preprod` installée : base migrée, sonde saine, ligne de démarrage de [7.1](007-01-application-configuration-et-deploiement.md) au journal, ping reçu par l'API de préproduction.
- [ ] Instance `amnesic-relay` installée, base migrée, non démarrée ; `deploy-relay --sans-demarrage` met à jour et migre la production sans la démarrer.
- [ ] Fragment de sauvegarde en place et repris par une sauvegarde de [2.5](002-05-sauvegardes-hors-de-la-maison.md).
- [ ] Le relais livre un mail réel à l'API Phoenix de préproduction ; le JSON stocké est le JSON figé ([D2](001-01-decisions-architecture.md)).
- [ ] Recette 4.3 bis : ligne `(essai 1/3)`, puis `"truncated": true` dans l'API de préproduction (badge **tronqué** du Dashboard une fois [5.5](005-05-accueil-et-mails.md) livrée). `resend` après une hausse de la limite remplace la version tronquée (`"truncated": false` ensuite).
- [ ] Les cinq commandes de [7.8](007-08-refus-archive-et-commandes.md) marchent depuis l'hôte (`amnesic-relay <commande>`). `resend` et `retry-failed` livrent dans l'API Phoenix de préproduction, avec `duplicate` ou `updated` selon le cas.
- [ ] Un mail refusé fait sortir `AMNESIC_RELAY_INSTANCE=preprod amnesic-relay status --check` en code 1. `amnesic-relay-check.service` ([7.8](007-08-refus-archive-et-commandes.md), point 12) porte `OnFailure=amnesic-alert@%n.service`, et sa minuterie reste inactive jusqu'à [9.1](009-01-recette-de-bout-en-bout.md).
- [ ] Après 8 jours, aucun mail `relayed` n'a plus de 7 jours.
- [ ] La page Statut de [5.9](005-09-page-statut.md) affiche `elixir-preprod` « Connecté », avec les compteurs de sa file. « File Postfix » et « Plus ancien en attente » ne sont vérifiables qu'après le montage de `/run/amnesic` : leur contrôle est un critère de [8.8](008-08-supervision-de-la-file.md).
- [ ] Un envoi simulé de 5 min laisse la sonde à `ok` ; un worker bloqué la fait passer à `ko` en moins de 45 s.

## Points d'attention

- `podman exec` doit voir les secrets exposés en variables, sinon `rpc` n'a pas le cookie (même question qu'en [3.9](003-09-release-proxy-tls-et-preproduction.md), à vérifier).
- `GroupAdd=` et les droits du dossier de la socket sont le point fragile du montage. Si E2 échoue, appliquer le repli TCP de [7.2](007-02-serveur-lmtp.md) sans changer le reste de l'unité.
- Avec `HealthOnFailure=kill`, une sonde trop stricte relancerait le relais en boucle. D'où la règle : n'y mettre que des pannes qu'un redémarrage peut corriger.
- Le nom des unités (`amnesic-relay`, `amnesic-relay-preprod`) est cité par [5.9](005-09-page-statut.md) et par la documentation de [9.6](009-06-documentation-de-la-reception.md) : ne plus le changer après cette étape.
