# Étape 7.1 — Application, configuration et déploiement

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [1.6 — Socle Elixir et CI](001-06-socle-elixir-et-ci.md) ; [1.2](001-02-essais-de-faisabilite.md) (E2, montage de la socket) ; [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md) pour l'installation sur le serveur · **Taille** : M

## Objectif

L'application OTP `amnesic_relay` démarre sous un arbre de supervision fixe. Elle lit et valide ses variables `RELAY_*`, journalise au format V1 et refuse une seconde instance sur le même spool. Sa release tourne dans une image Debian 13 sous Podman Quadlet, avec :
- un réseau dédié, dont la seule sortie est HTTPS ;
- un volume pour le spool et le dossier de la socket LMTP montés ;
- une sonde de santé qui reflète l'état réel.

Pour le vérifier sur le serveur : `systemctl start amnesic-relay-preprod` écrit la ligne de démarrage attendue et `podman healthcheck run amnesic-relay-preprod` répond sain. Avec une URL `http://` ou un jeton trop court, le relais s'arrête avec le code 1 et écrit `configuration invalide : …`.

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
   1. `AmnesicRelay.Spool`, propriétaire unique du spool ([7.3](007-03-spool-durable.md)) ;
   2. `AmnesicRelay.Delivery.Supervisor` en `one_for_one`. Il porte deux pools Finch séparés (API et ping), `AmnesicRelay.Worker` ([7.6](007-06-worker-et-client-api.md)), la purge de l'archive ([7.8](007-08-refus-archive-et-commandes.md)), `AmnesicRelay.Heartbeat` si l'intervalle est > 0 ([7.9](007-09-ping-de-sante.md)) et `AmnesicRelay.Health` (point 9). [8.6](008-06-domaines-synchronises.md) y ajoute `AmnesicRelay.Domains.Sync` ;
   3. `AmnesicRelay.Lmtp` ([7.2](007-02-serveur-lmtp.md)), démarré en dernier et donc arrêté en premier : aucune session n'arrive avant que le spool soit prêt, et aucune ne reste ouverte quand il s'arrête.

   Un enfant qui redémarre en boucle épuise `max_restarts` : l'application s'arrête, la VM sort avec un code non nul, et systemd relance l'unité. L'application doit donc être `:permanent` dans la release (défaut de `mix release`, à vérifier). Ce mécanisme remplace la surveillance des enfants de la V1.
2. **Configuration** (`AmnesicRelay.Config`). Elle est lue dans `Application.start/2`, pas dans `config/runtime.exs`, pour garder la maîtrise du message et du code de sortie. Le résultat est rangé dans `:persistent_term`. Mêmes règles V1 : trim, vide = absente, entiers en chiffres seuls.

   | Variable | Statut | Défaut | Règle |
   |---|---|---|---|
   | `RELAY_API_URL` | reprise | obligatoire | messages V1 identiques ; ni `?`, ni `#`, ni `http://` hors boucle locale ; `/` final retiré |
   | `RELAY_API_TOKEN` | reprise | obligatoire | ≥ 32 caractères, sans espace ; fin du message adaptée : `… : un des jetons de relais de l'API` ([D23](001-01-decisions-architecture.md)) |
   | `RELAY_LABEL` | reprise | vide | CR et LF retirés (R-SEC-05) ; envoyé en `Mailpit-Label` ([D18](001-01-decisions-architecture.md)) |
   | `RELAY_TIMEOUT` | reprise | `60` | entier ≥ 1, délai total d'une requête ([7.6](007-06-worker-et-client-api.md)) |
   | `RELAY_HEARTBEAT_INTERVAL` | reprise | `30` | entier ≥ 0 ; `0` désactive le ping ([7.9](007-09-ping-de-sante.md)) |
   | `RELAY_SPOOL_DIR` | nouvelle | `/var/lib/amnesic-relay/spool` | chemin absolu d'un dossier inscriptible ([7.3](007-03-spool-durable.md)) |
   | `RELAY_SPOOL_MIN_FREE` | nouvelle | `2147483648` (2 Gio) | entier ≥ 0, en octets ([7.3](007-03-spool-durable.md)) |
   | `RELAY_LMTP_SOCKET` | nouvelle | `/var/spool/postfix/private/amnesic-relay/lmtp` | chemin absolu, dossier parent existant ([7.2](007-02-serveur-lmtp.md)) ; `…/amnesic-relay-preprod/lmtp` en préproduction |
   | `RELAY_UNIT_NAME` | nouvelle | `amnesic-relay` | nom de l'unité, égal à `ContainerName=` (point 10) ; cité par `status` et les messages des commandes ([7.8](007-08-refus-archive-et-commandes.md)), jamais écrit en dur |
   | `RELAY_LMTP_TCP`, `RELAY_LMTP_PASSWORD` | nouvelles (repli) | vides | adresse d'écoute dans le conteneur, publiée sur `127.0.0.1` seulement ; mot de passe ≥ 32 caractères ; exclusives de la socket ([7.2](007-02-serveur-lmtp.md)) |
   | `RELAY_LMTP_MAX_SIZE` | nouvelle | `53477376` (50 Mo + 1 Mio) | entier ≥ 1 ; WARN au démarrage s'il est sous `52428800` ([D29](001-01-decisions-architecture.md)) |
   | `RELAY_LMTP_MAX_RECIPIENTS` | nouvelle | `1000` | entier ≥ 1 ; WARN s'il est sous `1000` (`smtpd_recipient_limit` de [2.5](002-05-limites-et-protections.md)) |
   | file Postfix, archive | nouvelles | — | nommées et validées dans [7.8](007-08-refus-archive-et-commandes.md) et [7.9](007-09-ping-de-sante.md), mêmes règles |
   | `RELAY_DOMAINS_INTERVAL`, `RELAY_BASE_DOMAINS` | ajoutées en [8.6](008-06-domaines-synchronises.md) | — | absentes ici ; 8.6 les ajoute à ce module et aux deux Quadlet, avec le montage du candidat de domaines |
   | `RELAY_MAILPIT_URL`, `RELAY_MAILPIT_AUTH`, `RELAY_POLL_INTERVAL`, `RELAY_BATCH_SIZE`, `RELAY_QUERY`, `RELAY_TAG_DONE`, `RELAY_TAG_FAILED`, `RELAY_KEEP_UNREAD`, `RELAY_LISTEN` | obsolètes | — | ignorées ; `WARN variable obsolète ignorée : <NOM> (liée à Mailpit)` |

   La première erreur arrête tout : `[relay] ERROR configuration invalide : <message>`, écrit directement sur stderr, puis `System.halt(1)`.
3. **Secrets** : le jeton est lu par une fonction de `AmnesicRelay.Config`, jamais copié dans l'état d'un processus. Les processus qui touchent la configuration implémentent `format_status/1` pour masquer tout champ sensible. Les erreurs de Req et de Finch sont journalisées par leur message seul, jamais par `inspect/1` de la requête, qui contient l'en-tête `Authorization`.
4. **Journal** : un formateur `AmnesicRelay.LogFormatter` pour le handler `:logger_std_h`, sur stderr. Il écrit `[relay] INFO  `, `[relay] WARN  ` et `[relay] ERROR ` (largeur 5 + espace, comme `%-5s`), sans horodatage ni métadonnées, une ligne par événement (retours à la ligne remplacés par des espaces). Les rapports de plantage OTP passent par le même formateur, coupés à une ligne. Les textes des lignes reprises de la V1 restent identiques, sauf écart écrit dans l'étape qui les porte.
5. **Ligne de démarrage**, écrite quand `AmnesicRelay.Lmtp` écoute : `démarrage : écoute sur <socket>, spool <dossier> (<n> en attente, <m> refusé(s), <x> Gio libres), API=<url> (jeton 3f9a…), libellé « <label> », ping de santé toutes les <n> s` (ou `ping de santé désactivé`). Avec le repli TCP, `<socket>` devient `<adresse>:<port> (mot de passe exigé)`.
6. **Instance unique** : la socket LMTP fait office de verrou ([7.2](007-02-serveur-lmtp.md)). Si elle répond déjà, le relais écrit `un autre relais utilise déjà ce spool : arrêt` et sort avec le code 1. Le spool porte en plus un verrou exclusif `state/lock`, posé par `flock` : par la NIF de E3 si elle est retenue, sinon par un port `flock(1)` tenu ouvert (à vérifier).
7. **Arrêt propre** : `SIGTERM` donne `arrêt demandé`, puis l'arrêt ordonné de l'arbre (LMTP d'abord, [7.2](007-02-serveur-lmtp.md)), puis le code 0. Les délais d'arrêt des enfants restent sous `StopTimeout=` (point 10).
8. **Release et image** :
   - `rel/env.sh.eex` : `RELEASE_DISTRIBUTION=name`, `RELEASE_NODE=amnesic_relay@127.0.0.1`, `ERL_EPMD_ADDRESS=127.0.0.1`, `-kernel inet_dist_use_interface {127,0,0,1}`, cookie lu dans `RELEASE_COOKIE`, comme pour l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Les commandes de [7.8](007-08-refus-archive-et-commandes.md) passent par `rpc` dans le nœud qui possède le spool ;
   - `v2/relay/Containerfile` de [1.6](001-06-socle-elixir-et-ci.md), avec en plus : utilisateur `amnesic-relay` à UID et GID fixes, `/app/bin/healthcheck` (point 9), dossiers `/var/lib/amnesic-relay` et `/var/spool/postfix/private/amnesic-relay` créés vides, magasin de CA `ca-certificates` ([7.6](007-06-worker-et-client-api.md)) ;
   - aucun `EXPOSE`.
9. **Sonde de santé** : `AmnesicRelay.Health` vérifie toutes les 10 s que :
   - la session LMTP répond à `LHLO` sur sa propre socket ;
   - le spool est inscriptible (fichier témoin écrit, synchronisé puis supprimé dans `tmp/`) ;
   - le worker a bouclé depuis moins de 2 min.

   Il réécrit `/tmp/amnesic-relay.health` (`ok` ou `ko : <raison>`, avec l'heure). `/app/bin/healthcheck` est un script shell, qui ne démarre pas de VM. Il sort avec 0 si le fichier date de moins de 30 s et contient `ok`. L'accessibilité de l'API n'entre pas dans la sonde : une API en panne ne doit pas faire redémarrer le relais. C'est le rôle du ping et de la page Statut ([7.9](007-09-ping-de-sante.md)).
10. **Quadlet** (`v2/relay/deploy/`), mêmes clés que l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)) :
    - `amnesic-relay.network` : `NetworkName=amnesic-relay` (sans cette clé, Quadlet nomme le réseau `systemd-amnesic-relay`), `Subnet=10.89.31.0/24` (plage libre à vérifier par `podman network ls`), aucun autre conteneur ;
    - `amnesic-relay.container` :
      - `ContainerName=amnesic-relay`, identique au nom d'unité (sans cette clé, `podman exec` de la commande hôte échoue), et `Environment=RELAY_UNIT_NAME=amnesic-relay` ; `Image=localhost/amnesic-relay:current`, `Network=amnesic-relay.network`, `LogDriver=journald` ;
      - `ReadOnly=true`, `Tmpfs=/tmp`, `Environment=RELEASE_TMP=/tmp`, `DropCapability=ALL`, `NoNewPrivileges=true` ;
      - `Environment=ERL_CRASH_DUMP_SECONDS=0` : la VM n'écrit pas de `erl_crash.dump`, qui pourrait contenir le jeton (table des `persistent_term`, à vérifier) ;
      - `EnvironmentFile=/etc/amnesic/relay.env` (0600) ; `Secret=…,type=env,target=RELAY_API_TOKEN` et `RELEASE_COOKIE` ;
      - `Volume=amnesic-relay-spool:/var/lib/amnesic-relay`, sur un système de fichiers distinct de PostgreSQL ([D29](001-01-decisions-architecture.md)) et, si possible, de `/var/spool/postfix` ; sinon la règle d'espace de [7.3](007-03-spool-durable.md) s'applique. Un volume nommé ordinaire vit sous `/var/lib/containers/storage` : il faut donc un `amnesic-relay-spool.volume` avec `Device=` et `Type=`, ou un montage lié d'un dossier de ce système de fichiers (à vérifier) ;
      - `Volume=/var/spool/postfix/private/amnesic-relay:/var/spool/postfix/private/amnesic-relay` et `GroupAdd=` du GID `postfix` de l'hôte (à vérifier, E2) ;
      - `HealthCmd=/app/bin/healthcheck`, `HealthInterval=30s`, `HealthRetries=3`, `HealthStartPeriod=30s`, `HealthOnFailure=kill` (clé et version de Podman à vérifier) ;
      - délais d'arrêt, sur le principe de 3.9 (arrêt propre le plus long, plus une marge), mais avec des valeurs propres au relais (les marges chiffrées de 3.9 ne valent que pour l'API) : `StopTimeout=60`, au-dessus des 30 s laissées à un `DATA` pour finir ([7.2](007-02-serveur-lmtp.md)) ; `TimeoutStopSec=90`, au-dessus de `StopTimeout=`. Sans `StopTimeout=`, `podman stop` tue le conteneur après 10 s ;
      - `[Unit] After=network-online.target postfix.service`, `[Service] Restart=always`.

      [8.1](008-01-transport-lmtp-et-file.md) ajoute le montage de `/run/amnesic` en lecture seule (file Postfix, [2.8](002-08-supervision-de-la-file.md)) et l'`ExecStartPost=` de vidage de la file ; [8.6](008-06-domaines-synchronises.md), le montage du candidat de domaines (`/var/lib/amnesic-domains/<unité>/` de l'hôte sur `/var/lib/amnesic-domains`, chemins proposés par 8.6).
    - ufw, en suivant la leçon de la V1 : `ufw route allow proto tcp from 10.89.31.0/24 to any port 443`, plus le DNS interne vers `10.89.31.1` port 53 en UDP et TCP. Aucune autre sortie : ni 25, ni 80.
11. **Accès à l'API** ([D4](001-01-decisions-architecture.md)). Cas A, API sur le même hôte, sans NAT en boucle : `AddHost=api.mondomaine.fr:host-gateway` (`api-preprod.mondomaine.fr` pour la préproduction ; version de Podman à vérifier ; repli `IP_DU_SERVEUR`), plus `ufw allow proto tcp from <sous-réseau de l'instance> to any port 443`. HTTPS et le certificat du nom restent valides. Cas B : résolution publique. Dans les deux cas, on lance un premier ping et on lit l'adresse vue par l'API dans la ligne `[ip-filter]` ; c'est elle qui entre dans `API_RELAY_ALLOWED_IPS`. Ici, seulement pour l'API de préproduction (cas A : `10.89.32.0/24`) ; celle de production reçoit `10.89.31.0/24` en [8.2](008-02-bascule-progressive-par-domaine.md). Contrôle depuis le conteneur : `amnesic-relay rpc` appelle `AmnesicRelay.Http` ([7.6](007-06-worker-et-client-api.md)) dans le nœud en marche, donc avec sa configuration TLS, vers `/v1/inconnue`, qui doit répondre `404` en HTTPS vérifié.
12. **Livraison et préproduction** :
    - même mode que l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)) : `podman save`, copie, `deploy/bin/deploy-relay <instance> <archive>`, qui vérifie le SHA-256, charge l'image, fait glisser `:current` en `:previous` (`:preprod-current` en `:preprod-previous` pour la préproduction, comme l'API) et redémarre ;
    - `/usr/local/bin/amnesic-relay` lance `podman exec -i amnesic-relay /app/bin/<commande>` et recopie stderr dans journald (`systemd-cat -t amnesic-relay`). `AMNESIC_RELAY_INSTANCE=preprod` vise le conteneur `amnesic-relay-preprod`. Relais arrêté, `status` et `show` passent par un conteneur ponctuel de la même image, volume du spool monté en lecture seule ([7.8](007-08-refus-archive-et-commandes.md)) ;
    - l'instance de préproduction `amnesic-relay-preprod` (nom de l'unité, de `ContainerName=` et de `RELAY_UNIT_NAME`) a ses propres fichiers `amnesic-relay-preprod.*`. Elle est installée et vérifiée ici, sans transport Postfix : le branchement est en [8.1](008-01-transport-lmtp-et-file.md). Elle a :
      - le réseau `NetworkName=amnesic-relay-preprod` en `10.89.32.0/24`, avec `Options=isolate=true` comme en [2.6](002-06-chaine-de-preproduction.md) et [3.9](003-09-release-proxy-tls-et-preproduction.md) (plage et clé à vérifier), et les mêmes règles ufw pour ce sous-réseau ;
      - le volume `amnesic-relay-preprod-spool` et le dossier de socket `/var/spool/postfix/private/amnesic-relay-preprod/`, créé ici à la main avec les droits de [7.2](007-02-serveur-lmtp.md), puis par `tmpfiles.d` en 8.1 ;
      - `EnvironmentFile=/etc/amnesic/relay-preprod.env` : `RELAY_LABEL=elixir-preprod`, `RELAY_API_URL=https://api-preprod.mondomaine.fr`, `RELAY_POSTFIX_QUEUE_FILE` vide jusqu'à 8.1 ([7.9](007-09-ping-de-sante.md)) ; jeton `elixir-preprod` dans `API_RELAY_TOKENS` de l'API de préproduction ([D23](001-01-decisions-architecture.md)).
13. **Configuration à sauvegarder** ([D26](001-01-decisions-architecture.md)). Cette étape en écrit la liste au README ; [8.1](008-01-transport-lmtp-et-file.md) l'ajoute aux archives du serveur de mails de [2.12](002-12-bascule-documentation-et-observation.md), dont la sauvegarde couvre le relais à partir du jalon 8 :
    - `amnesic-config.tar.gz` couvre déjà les Quadlet `amnesic-relay*` (`/etc/containers/systemd`). 8.1 ajoute à sa commande `/etc/amnesic/relay*.env` (sans secret : le jeton est un secret Podman), `deploy-relay` et `/usr/local/bin/amnesic-relay` ;
    - les secrets Podman du relais (jeton, `RELEASE_COOKIE`, mot de passe du repli TCP) vont dans `amnesic-secrets.tar.gz`, chiffrée (`age` ou `gpg`) avant de quitter le serveur. Leur export (`podman secret inspect --showsecret`, version de Podman à vérifier) est écrit au README ;
    - le spool n'est pas sauvegardé : [3.8](003-08-serveur-postgresql-et-sauvegardes.md) a choisi « rien » pour le jeu « mails » (point 6). Après une perte, il se reconstruit ([8.3](008-03-recette-de-bout-en-bout.md)).

## Comportements à préserver

| V1 | V2 | |
|---|---|---|
| `configuration invalide : <message>`, code 1 | identique | préservé |
| Messages de `RELAY_API_URL`, entiers, booléens | identiques | préservé |
| Message du jeton : `… : même valeur que webhook.token de l'API` | `… : un des jetons de relais de l'API` | écart de texte volontaire ; plus de `webhook.token` en V2 |
| `[relay] %-5s %s` sur stderr, sans horodatage | identique | préservé (R-LOG-01) |
| Ligne de démarrage, jeton réduit à 4 caractères | même principe, nouveaux éléments (socket, spool) | adapté |
| Second relais : `… tourne déjà dans ce conteneur : arrêt` | `un autre relais utilise déjà ce spool : arrêt` | adapté ; le verrou porte sur le spool |
| `SIGTERM` : `arrêt demandé`, code 0 | identique | préservé |
| Lecture seule, sans volume, aucun port publié | lecture seule, volume du spool, aucun port publié | adapté ([D7](001-01-decisions-architecture.md)) |
| `/health` sans état réel | sonde qui teste LMTP, spool et worker | changement volontaire |
| Variables Mailpit | ignorées avec WARN | obsolètes |

Tous ces écarts sont d'exploitation : ils vont au README de `v2/relay` ([8.7](008-07-documentation-du-relais-et-textes.md)), pas au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **Portés** de [`ConfigTest.php`](../../../relay/tests/ConfigTest.php), mêmes entrées et mêmes messages : URL absente, avec `?`, en `http://` vers un hôte distant ou vers `localhost`, `127.0.0.1` et `::1` ; jeton court ou avec espace ; `30s`, `-5`, `beaucoup` refusés ; `RELAY_HEARTBEAT_INTERVAL=0` accepté ; valeurs trimées.
- **Adaptés** de [`RelayProcessTest.php`](../../../relay/tests/RelayProcessTest.php), dont les 3 tests sont portés en [7.9](007-09-ping-de-sante.md) pour le volet ping. On en garde ici le principe, un vrai processus lancé : la release démarre, refuse une seconde instance, puis s'arrête sur `SIGTERM` avec le code 0 (étiquette `:lent`).
- **Outillage créé ici** : `LogCapture` dans `v2/relay/test/support/` (lignes exactes, passées par `AmnesicRelay.LogFormatter`), repris par toutes les étapes suivantes.
- **Nouveaux** (ExUnit, job `v2-relay`) :
  - variables nouvelles (bornes, chemins relatifs refusés) et WARN des variables obsolètes ;
  - formateur : largeur des niveaux, une ligne par événement ;
  - sécurité : plantage provoqué d'un processus qui touche le jeton : ni le rapport ni le journal ne contiennent le jeton ;
  - sonde : socket supprimée, spool en lecture seule ou worker bloqué donnent `ko` en moins de 30 s.
- **Image** (job `v2-images`) : `--read-only` avec un volume de spool, démarrage, `healthcheck` sain, `SIGTERM` puis code 0, `id -u` non nul.
- **Serveur** (manuel, consigné) : l'instance de préproduction démarre, la sonde est saine, le relais joint `api-preprod.mondomaine.fr` et `ufw` bloque une connexion sortante vers le port 25.

## Critères d'acceptation

- [ ] Arbre de supervision conforme au point 1 ; un enfant qui plante en boucle arrête la VM avec un code non nul.
- [ ] Tous les cas portés de `ConfigTest` passent avec les messages V1.
- [ ] Aucune trace du jeton dans les journaux, même après un plantage provoqué.
- [ ] Ligne de démarrage conforme au point 5, avec 4 caractères du jeton au plus.
- [ ] Image construite en CI, sans port publié, qui démarre et s'arrête proprement en `--read-only`.
- [ ] Instance `amnesic-relay-preprod` installée : sonde saine, ping reçu par l'API de préproduction. Liste des fichiers à sauvegarder et export des secrets écrits au README, prêts pour [8.1](008-01-transport-lmtp-et-file.md).

## Points d'attention

- `podman exec` doit voir les secrets exposés en variables, sinon `rpc` n'a pas le cookie (même question qu'en [3.9](003-09-release-proxy-tls-et-preproduction.md), à vérifier).
- `GroupAdd=` et les droits du dossier de la socket sont le point fragile du montage. Si E2 échoue, appliquer le repli TCP de [7.2](007-02-serveur-lmtp.md) sans changer le reste de l'unité.
- Avec `HealthOnFailure=kill`, une sonde trop stricte relancerait le relais en boucle. D'où la règle : n'y mettre que des pannes qu'un redémarrage peut corriger.
- Le nom des unités (`amnesic-relay`, `amnesic-relay-preprod`) est cité par [5.9](005-09-utilisateurs-et-page-statut.md) et par la documentation de [8.7](008-07-documentation-du-relais-et-textes.md) : ne plus le changer après cette étape.
