# Étape 7.1 — Application, configuration et release

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [1.6 — Socle Elixir et CI](001-06-socle-elixir-et-ci.md) · **Taille** : M

## Objectif

L'application OTP `amnesic_relay` démarre sous un arbre de supervision fixe. Elle lit et valide ses variables `RELAY_*`, joint sa base PostgreSQL par la socket Unix de l'hôte ([D21](001-01-decisions-architecture.md)) et journalise au format V1. Sa release est construite en CI dans une image Debian 13, en lecture seule, sans port publié. Cette étape pose le squelette du relais : chaque étape suivante y ajoute son module, et [7.11](007-11-installation-et-mise-en-service.md) l'installe sur la machine.

Pour le vérifier : l'image démarre en CI contre le PostgreSQL de [1.6](001-06-socle-elixir-et-ci.md), puis s'arrête sur `SIGTERM` avec le code 0. Avec une URL `http://` ou un jeton trop court, le relais s'arrête avec le code 1 et écrit `configuration invalide : …`.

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
- **Variables** ([`relay.env.example`](../../../relay/relay.env.example)) : `RELAY_API_URL`, `RELAY_API_TOKEN`, `RELAY_LABEL`, `RELAY_TIMEOUT` (60), `RELAY_HEARTBEAT_INTERVAL` (30, 0 = désactivé) ; plus celles de Mailpit (tableau ci-dessous).

## Travail à réaliser

1. **Arbre de supervision** (`lib/amnesic_relay/application.ex`). `AmnesicRelay.Supervisor` est en `rest_for_one`, dans l'ordre ci-dessous. Cette étape écrit les superviseurs et le `Repo` ; chaque autre enfant est ajouté à sa place par l'étape qui écrit son module :
   1. `AmnesicRelay.Repo` (pool Ecto de 10 connexions, constante à revoir après E3) et `AmnesicRelay.Queue.Lock`, connexion à part qui tient le verrou d'instance ([7.3](007-03-file-d-attente-postgresql.md)) ;
   2. `AmnesicRelay.Delivery.Supervisor` en `one_for_one`. Il porte deux pools Finch séparés (API et ping), `AmnesicRelay.Worker` ([7.6](007-06-worker-et-client-api.md)), la purge de l'archive ([7.8](007-08-refus-archive-et-commandes.md)), `AmnesicRelay.Heartbeat` si l'intervalle est > 0 ([7.9](007-09-ping-de-sante.md)) et `AmnesicRelay.Health` ([7.11](007-11-installation-et-mise-en-service.md)) ;
   3. `AmnesicRelay.Lmtp` ([7.2](007-02-serveur-lmtp.md)), démarré en dernier et donc arrêté en premier.

   Un enfant qui redémarre en boucle épuise `max_restarts` : l'application s'arrête, la VM sort avec un code non nul, et systemd relance l'unité. L'application doit donc être `:permanent` dans la release (défaut de `mix release`, à vérifier).
2. **Configuration** (`AmnesicRelay.Config`), lue dans `Application.start/2`, pas dans `config/runtime.exs`, pour garder la maîtrise du message et du code de sortie. Résultat rangé dans `:persistent_term`. Mêmes règles V1 : trim, vide = absente, entiers en chiffres seuls.

   | Variable | Statut | Défaut | Règle |
   |---|---|---|---|
   | `RELAY_API_URL` | reprise | obligatoire | messages V1 identiques ; ni `?`, ni `#`, ni `http://` hors boucle locale ; `/` final retiré |
   | `RELAY_API_TOKEN` | reprise | obligatoire | ≥ 32 caractères, sans espace ; fin du message adaptée : `… : un des jetons de relais de l'API` ([D23](001-01-decisions-architecture.md)) |
   | `RELAY_LABEL` | reprise | vide | CR et LF retirés (R-SEC-05) ; envoyé en `Relay-Label` ([D18](001-01-decisions-architecture.md)) |
   | `RELAY_TIMEOUT` | reprise | `60` | entier ≥ 1, délai total d'une requête ([7.6](007-06-worker-et-client-api.md)) |
   | `RELAY_HEARTBEAT_INTERVAL` | reprise | `30` | entier ≥ 0 ; `0` désactive le ping ([7.9](007-09-ping-de-sante.md)) |
   | `RELAY_DATABASE_URL` | nouvelle (secret Podman de [2.4](002-04-serveur-postgresql.md), point 3, exposé par le Quadlet de [7.11](007-11-installation-et-mise-en-service.md), point 3) | obligatoire | URL Ecto du rôle `*_app`, socket `/run/postgresql` (option `socket_dir`, syntaxe à vérifier) ; `RELAY_DATABASE_URL manquante ou invalide` ; jamais journalisée, sauf le nom de la base et du rôle |
   | `RELAY_QUEUE_MAX_BYTES` | nouvelle | `5368709120` (5 Gio) | entier ≥ 1, plafond de la file ([7.3](007-03-file-d-attente-postgresql.md), [D29](001-01-decisions-architecture.md)) |
   | `RELAY_LMTP_SOCKET` | nouvelle | `/var/spool/postfix/private/amnesic-relay/lmtp` | chemin absolu, dossier parent existant ([7.2](007-02-serveur-lmtp.md)) ; `…/amnesic-relay-preprod/lmtp` en préproduction |
   | `RELAY_UNIT_NAME` | nouvelle | `amnesic-relay` | égal à `ContainerName=` ([7.11](007-11-installation-et-mise-en-service.md)) ; cité par `status` et les messages des commandes ([7.8](007-08-refus-archive-et-commandes.md)), jamais écrit en dur |
   | `RELAY_LMTP_TCP`, `RELAY_LMTP_PASSWORD` | nouvelles, seulement si E2 échoue ([D21](001-01-decisions-architecture.md)) | vides | adresse d'écoute dans le conteneur, publiée sur `127.0.0.1` seulement ; mot de passe ≥ 32 caractères ; exclusives de la socket ([7.2](007-02-serveur-lmtp.md)) |
   | `RELAY_LMTP_MAX_SIZE` | nouvelle | `53477376` (50 Mo + 1 Mio) | entier ≥ 1 ; WARN au démarrage s'il est sous `52428800` ([D29](001-01-decisions-architecture.md)) |
   | `RELAY_LMTP_MAX_RECIPIENTS` | nouvelle | `1000` | entier ≥ 1 ; WARN s'il est sous `1000` (`smtpd_recipient_limit` de [8.5](008-05-limites-et-protections.md)) |
   | file de Postfix, archive | nouvelles | — | nommées et validées dans [7.8](007-08-refus-archive-et-commandes.md) et [7.9](007-09-ping-de-sante.md), mêmes règles |
   | `RELAY_MAILPIT_URL`, `RELAY_MAILPIT_AUTH`, `RELAY_POLL_INTERVAL`, `RELAY_BATCH_SIZE`, `RELAY_QUERY`, `RELAY_TAG_DONE`, `RELAY_TAG_FAILED`, `RELAY_KEEP_UNREAD`, `RELAY_LISTEN` | obsolètes | — | ignorées ; `WARN variable obsolète ignorée : <NOM> (liée à Mailpit)` |

   La première erreur arrête tout : `[relay] ERROR configuration invalide : <message>`, écrit directement sur stderr, puis `System.halt(1)`.
3. **Secrets** : le jeton et l'URL de la base sont lus par une fonction de `AmnesicRelay.Config`, jamais copiés dans l'état d'un processus. Les processus qui touchent la configuration implémentent `format_status/1`. Les erreurs de Req et de Finch sont journalisées par leur message seul, jamais par `inspect/1` de la requête (en-tête `Authorization`) ; celles de Postgrex par leur message et leur code SQLSTATE, jamais par les options de connexion.
4. **Journal** : un formateur `AmnesicRelay.LogFormatter` pour le handler `:logger_std_h`, sur stderr. Il écrit `[relay] INFO  `, `[relay] WARN  ` et `[relay] ERROR ` (largeur 5 + espace, comme `%-5s`), sans horodatage ni métadonnées, une ligne par événement. Les rapports de plantage OTP passent par le même formateur, coupés à une ligne. Les textes repris de la V1 restent identiques, sauf écart écrit dans l'étape qui les porte.
5. **Ligne de démarrage**, composée par une fonction écrite ici, que [7.2](007-02-serveur-lmtp.md) appelle quand `AmnesicRelay.Lmtp` écoute : `démarrage : écoute sur <socket>, base <base> (<n> en attente, <m> refusé(s), plafond <x> Gio), API=<url> (jeton 3f9a…), libellé « <label> », ping de santé toutes les <n> s` (ou `ping de santé désactivé`). Base pas encore jointe : `base <base> (indisponible)`. Avec le repli TCP (si E2 échoue), `<socket>` devient `<adresse>:<port> (mot de passe exigé)`.
6. **Instance unique** : la socket LMTP ([7.2](007-02-serveur-lmtp.md)) et le verrou consultatif de la base ([7.3](007-03-file-d-attente-postgresql.md)) font office de verrous, chacun écrit et testé dans son étape. Dans les deux cas : `un autre relais utilise déjà cette base : arrêt`, code 1.
7. **Base et migrations** :
   - authentification `scram-sha-256` sur la socket (`pg_hba.conf` de [2.4](002-04-serveur-postgresql.md)), rôle `amnesic_relay_app` (`amnesic_relay_preprod_app`), sans `CREATE` ni `TRUNCATE` ;
   - migrations Ecto dans `v2/relay/priv/repo/migrations/`, seulement additives, jouées par `amnesic-relay migrate` dans un conteneur ponctuel de la nouvelle image, avec `RELAY_DATABASE_OWNER_URL` (rôle `*_owner`, nom proposé), lue dans le secret `amnesic_relay_owner_url` (`amnesic_relay_preprod_owner_url`) créé par `init-db` de [2.4](002-04-serveur-postgresql.md), comme l'API ([3.7](003-07-commandes-de-release.md), [3.10](003-10-deploiement-et-instance-de-production.md)) ;
   - dès que la base répond, contrôle en lecture seule, comme l'API ([3.7](003-07-commandes-de-release.md), point 2 : `skip_table_creation: true`, car le rôle `*_app` n'a pas `CREATE`) : migration de la release absente, ou table `schema_migrations` absente, `[relay] ERROR migrations en attente : lancez « amnesic-relay migrate »` et code 1 ; base en avance (retour à `:previous`) acceptée ;
   - base indisponible au démarrage : le relais démarre quand même, réessaie toutes les 5 s, journalise sans inondation ([7.9](007-09-ping-de-sante.md)) et la session LMTP répond `451 4.3.0` ([7.2](007-02-serveur-lmtp.md)). Postfix garde les mails.

   Écarté : migrations jouées au démarrage par le relais lui-même, qui donneraient `CREATE` au rôle d'exécution.
8. **Arrêt propre** et **release** :
   - `SIGTERM` donne `arrêt demandé`, l'arrêt ordonné de l'arbre (LMTP d'abord), puis le code 0, sous `StopTimeout=` ([7.11](007-11-installation-et-mise-en-service.md)) ;
   - `rel/env.sh.eex` : `RELEASE_DISTRIBUTION=name`, `RELEASE_NODE=amnesic_relay@127.0.0.1`, `ERL_EPMD_ADDRESS=127.0.0.1`, `-kernel inet_dist_use_interface {127,0,0,1}`, cookie lu dans `RELEASE_COOKIE`, comme l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
   - `v2/relay/Containerfile` de [1.6](001-06-socle-elixir-et-ci.md), plus : utilisateur `amnesic-relay` (UID et GID 20002), points de montage `/run/postgresql` et `/var/spool/postfix/private/amnesic-relay` créés vides, `ca-certificates` ([7.6](007-06-worker-et-client-api.md)), aucun `EXPOSE`.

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
| Variables Mailpit | ignorées avec WARN | obsolètes |

Tous ces écarts sont d'exploitation : ils vont au README de `v2/relay` ([9.6](009-06-documentation-de-la-reception.md)), pas au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **Portés** de [`ConfigTest.php`](../../../relay/tests/ConfigTest.php), mêmes entrées et mêmes messages : URL absente, avec `?`, en `http://` vers un hôte distant ou vers `localhost`, `127.0.0.1` et `::1` ; jeton court ou avec espace ; `30s`, `-5`, `beaucoup` refusés ; `RELAY_HEARTBEAT_INTERVAL=0` accepté ; valeurs trimées.
- **Adaptés** de [`RelayProcessTest.php`](../../../relay/tests/RelayProcessTest.php), dont les 3 tests sont portés en [7.9](007-09-ping-de-sante.md) pour le volet ping. On en garde ici le principe, un vrai processus lancé : la release démarre, puis s'arrête sur `SIGTERM` avec le code 0 (étiquette `:lent`).
- **Outillage créé ici** : `LogCapture` dans `v2/relay/test/support/` (lignes exactes, passées par `AmnesicRelay.LogFormatter`), repris par toutes les étapes suivantes.
- **Nouveaux** (ExUnit, job `v2-relay`, PostgreSQL de CI de [1.6](001-06-socle-elixir-et-ci.md)) :
  - variables nouvelles (bornes, chemins relatifs refusés, URL de base illisible) et WARN des variables obsolètes ;
  - migrations : base vide migrée, puis seconde passe sans effet ; migration manquante, arrêt avec le message attendu ; base indisponible au démarrage : l'application démarre quand même, puis joint la base à son retour ;
  - formateur : largeur des niveaux, une ligne par événement ;
  - sécurité : plantage provoqué d'un processus qui touche le jeton ou la base : ni le rapport ni le journal ne contiennent le jeton ou le mot de passe.
- **Image** (job `v2-images`) : `--read-only`, socket du PostgreSQL de CI montée, démarrage, `SIGTERM` puis code 0, `id -u` non nul.

## Critères d'acceptation

- [ ] Arbre de supervision conforme au point 1 ; un enfant qui plante en boucle arrête la VM avec un code non nul.
- [ ] Tous les cas portés de `ConfigTest` passent avec les messages V1.
- [ ] Aucune trace du jeton ni du mot de passe de la base dans les journaux, même après un plantage provoqué.
- [ ] Ligne de démarrage composée comme au point 5, avec 4 caractères du jeton au plus.
- [ ] Image construite en CI, sans port publié, qui démarre et s'arrête proprement en `--read-only`.

## Points d'attention

- Le pool de 10 connexions par instance compte dans `max_connections` de PostgreSQL, à côté de l'API ([2.4](002-04-serveur-postgresql.md)).
