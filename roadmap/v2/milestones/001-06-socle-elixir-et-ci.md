# Étape 1.6 — Socle Elixir et CI

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) (versions cibles, D5, D7, D13, D19, D21, D24) · **Taille** : M

## Objectif

À la fin de l'étape, `v2/` a l'arborescence de [D19](001-01-decisions-architecture.md) et contient deux projets `mix` qui compilent : l'API Phoenix, sans Tailwind, esbuild ni LiveView ([D13](001-01-decisions-architecture.md)), et le relais OTP. Tous deux s'appuient sur PostgreSQL ([D5](001-01-decisions-architecture.md)) : l'API pour ses données et ses pièces jointes, le relais pour sa file ([D7](001-01-decisions-architecture.md)). Les versions des outils sont fixées en un seul endroit. Les tests couvrent aussi ce que le bac à sable Ecto ne sait pas faire (seconde connexion, verrous, `TRUNCATE`). Un workflow CI V2 tourne à chaque push, à côté des jobs V1 inchangés : chaque projet y a son service PostgreSQL, et le workflow va jusqu'à construire les releases et les images Debian 13. Pour le vérifier : une PR montre tous les jobs V1 et V2 verts, et chaque contrôle de qualité échoue sur un défaut volontaire.

## Existant V1

- **CI** ([`tests.yml`](../../../.github/workflows/tests.yml)). Le workflow `Tests` tourne à chaque `push` et `pull_request`, avec `permissions: contents: read`. Il a trois jobs :
  - `api` : PHP 8.5, service `mysql:8.4` avec contrôle de santé, variables `TEST_DB_HOST/PORT/NAME/USER/PASSWORD`, puis `vendor/bin/phpunit --fail-on-skipped` (un test sauté fait échouer le job) ;
  - `relay` : PHP 8.5 avec `curl`, `pcntl` et `posix`, sans base de données ;
  - `sdk` : Node 22 et 24, puis `typecheck`, `test`, `build` et `npm pack --dry-run`.

  Rien ne couvre l'analyse statique, Mailpit réel ni la construction de l'image du relais (T-4).
- **Rigueur des tests** ([`phpunit.xml.dist`](../../../api/phpunit.xml.dist)) : `failOnRisky`, `failOnWarning`, `failOnDeprecation` et `failOnNotice` ; suites `unit`, `integration` et `http`.
- **Base de test** ([`TestDatabase.php`](../../../api/tests/Support/TestDatabase.php)) :
  - au premier besoin, toutes les tables sont supprimées puis `schema.sql` est chargé ;
  - avant chaque test, les tables sont vidées et les compteurs d'identifiants remis à 1 ;
  - une base dont le nom ne contient pas « test » est refusée ;
  - une base injoignable marque les tests « skipped », ce qui fait échouer la CI.

  Les tests s'appuient sur des ID qui commencent à 1 et sur des dates injectées (`FakeWaitClock`, `take($at)`).
- **Non couvert en V1, à rendre possible en V2** (inventaires 01 et 04) : concurrence réelle (deux envois de la même pièce, suppression pendant `markPartStored`, préfixes d'équipe qui se recouvrent), disque plein, rejeu des migrations sur une base ancienne.
- **Tests du relais** : vrais processus (`php -S` pour le faux Mailpit et la fausse API, `PhpServer`, `FakeState`). `RelayProcessTest` exige `pcntl`, `posix` et `/proc`.
- **Image du relais** ([`relay/Containerfile`](../../../relay/Containerfile)) : PHP 8.5 Alpine, utilisateur `www-data`, `STOPSIGNAL SIGTERM`, lecture seule sans volume. Elle est construite sur le serveur (`podman build --pull`), jamais en CI.
- Il n'y a ni code Elixir ni fichier de versions.

## Travail à réaliser

1. **Versions dans un seul fichier.** `v2/.tool-versions` contient `erlang`, `elixir` et `nodejs` (Node sert à la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md)), avec les valeurs exactes fixées en [1.1](001-01-decisions-architecture.md). Ce fichier est lu :
   - en local par `mise` ou `asdf` ;
   - en CI par `erlef/setup-beam` (`version-file: v2/.tool-versions`, `version-type: strict`) ;
   - par les Containerfiles, à travers `v2/bin/build-image`, qui passe les versions en `--build-arg`.

   Un contrôle CI échoue si une version écrite ailleurs diverge.
2. **Arborescence** ([D19](001-01-decisions-architecture.md)) :

   ```
   v2/
     .tool-versions   versions d'Erlang/OTP, Elixir, Node
     README.md        installation locale, commandes, conventions
     bin/             build-image, versions
     api/             application Phoenix (Amnesic, AmnesicWeb)
     relay/           application OTP du relais (AmnesicRelay)
     postfix/         gabarits main.cf/master.cf et tests de configuration (jalon 8)
     server/          ce qui appartient à la machine : initialisation de PostgreSQL, sauvegardes, supervision, pare-feu (jalon 2)
     contract/        spécification, registre des écarts, suite de contrat, corpus (1.3 à 1.5)
   ```

   Il n'y a pas de projet parapluie : l'API et le relais ont leurs propres dépendances, base, release et image, et se déploient séparément ([D4](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md)). Il n'y a pas non plus de code commun : ce qu'ils partagent, c'est le JSON spécifié dans `v2/contract`. `v2/server` ne contient que des scripts et des fichiers de configuration, sans projet `mix` ; cette étape ne crée que le dossier et son README.
3. **Squelette de l'API.**
   - Commande : `mix phx.new v2/api --app amnesic --module Amnesic --database postgres --no-assets --no-live --no-mailer --no-dashboard --no-gettext` (options à vérifier sur Phoenix 1.8). Le README de `v2/` note la commande et la version exactes.
   - Nettoyage :
     - retirer le script de thème en ligne, Tailwind et daisyUI des gabarits générés ;
     - retirer `dns_cluster`, car il n'y a qu'un seul nœud ([D24](001-01-decisions-architecture.md)) ;
     - garder la dépendance `phoenix_live_view`, nécessaire à HEEx, mais sans socket LiveView dans l'Endpoint ;
     - garder Bandit comme serveur et supprimer la page d'accueil générée.
   - Bibliothèque JSON : **Jason**, déclaré explicitement dans `v2/api` et `v2/relay`, même si Phoenix 1.8 propose le module `JSON` d'Elixir (à vérifier), et noté dans le README de `v2/`. Exigences V1 ([`Json.php`](../../../api/src/Http/Json.php), ERR-01) : ni les accents ni `/` échappés (défaut de Jason, à vérifier) ; `Content-Type: application/json` sans charset, alors que Phoenix ajoute `; charset=utf-8` (à vérifier). [3.1](003-01-projet-configuration-et-journal.md) les tient pour les réponses de l'API ; le relais envoie lui aussi `application/json` sans charset, comme [`ApiClient.php`](../../../relay/src/ApiClient.php) ([7.6](007-06-worker-et-client-api.md)).
   - Le squelette ne sert que des `404`. Les routes, les erreurs JSON et `runtime.exs` arrivent avec [3.1](003-01-projet-configuration-et-journal.md).
   - `config/test.exs` lit les mêmes variables que la V1 : `TEST_DB_HOST`, `TEST_DB_PORT`, `TEST_DB_NAME`, `TEST_DB_USER` et `TEST_DB_PASSWORD`.
4. **Squelette du relais** : `mix new v2/relay --sup --app amnesic_relay --module AmnesicRelay`, avec un arbre de supervision vide, la configuration `releases` dans `mix.exs` et un dépôt Ecto `AmnesicRelay.Repo` (Ecto SQL et Postgrex) sur la base du relais ([D7](001-01-decisions-architecture.md)). Les migrations de la file viennent avec [7.3](007-03-file-d-attente-postgresql.md), le reste du contenu avec [7.1](007-01-application-configuration-et-deploiement.md). `config/test.exs` lit les mêmes variables `TEST_DB_*`, avec une base propre au relais (`amnesic_relay_test`, nom proposé).
5. **Qualité**, regroupée dans un alias `mix ci` identique en local et en CI :
   - `mix format --check-formatted` ;
   - `mix compile --warnings-as-errors` ;
   - `mix credo --strict` (`.credo.exs` versionné) ;
   - `mix dialyzer` (dialyxir, PLT dans `priv/plts`) ;
   - `mix sobelow --config` pour l'API seulement : chaque exclusion de `.sobelow-conf` est justifiée en commentaire ;
   - `mix deps.unlock --check-unused`, `mix hex.audit` et `mix deps.audit` (mix_audit).
6. **Tests de l'API.**
   - `test/support/data_case.ex` : bac à sable Ecto, tests `async`, pour la majorité des cas.
   - `test/support/real_db_case.ex` : `async: false`, étiquette `:db_reel`, sans bac à sable. Avant chaque test, il fait `TRUNCATE … RESTART IDENTITY CASCADE` sur toutes les tables sauf `schema_migrations` : les ID repartent de 1, comme en V1. Il refuse une base dont le nom ne contient pas « test ».
   - Lancement séparé : `TEST_DB_SANDBOX=false mix test --only db_reel`. Dans ce cas, `config/test.exs` choisit `DBConnection.ConnectionPool` au lieu de `Ecto.Adapters.SQL.Sandbox`.
   - Ce mode permet : une seconde connexion qui voit les écritures validées, de vrais verrous entre deux `Task`, les processus lancés par `wait` et les ordres DDL.
   - Une aide `concurrently/2` lance N tâches derrière une barrière. Elle sert aux tests de course : upsert de [4.3](004-03-enregistrement-idempotent.md), préfixes, domaines et adresses de liste au jalon 5.
7. **Tests du relais** :
   - des modules `DataCase` et `RealDbCase` équivalents à ceux de l'API (écrits dans le projet, sans code commun), sur la base de test du relais : même garde du nom, même `TRUNCATE`, même étiquette `:db_reel`. `RealDbCase` sert aux transactions réelles de la file : écriture vue d'une seconde connexion, verrous, reprise après `kill -9` ([7.10](007-10-tests-et-ci.md)) ;
   - une aide qui démarre un `Plug` sur un port libre (Bandit, `port: 0`) pour servir de fausse API ;
   - l'arrêt propre de l'application, testé.
8. **Étiquettes communes** :
   - `:lent` : exclu par défaut en local, inclus en CI ;
   - `:db_reel` : exclu de la passe normale, lancé à part (point 6) ;
   - `:conteneur` : il faut un Postfix en conteneur ([7.10](007-10-tests-et-ci.md), [8.9](008-09-ci-de-la-configuration-postfix.md)) ;
   - `:systeme` : il faut des privilèges, par exemple `kill -9` de la BEAM ou arrêt brutal de PostgreSQL ([7.10](007-10-tests-et-ci.md)).

   Équivalent de `--fail-on-skipped` : une étape CI refuse tout `@tag :skip` ou `@moduletag :skip`, car ExUnit n'a pas d'option native équivalente (à vérifier). Une base injoignable fait déjà échouer les tests.
9. **Workflow CI V2** `.github/workflows/v2.yml` (`Tests V2`) : mêmes déclencheurs et mêmes permissions que la V1, plus `concurrency` par référence.
   - **`v2-api`** :
     - service PostgreSQL sur image Debian 13 (`postgres:<version de Debian 13>-trixie`, tag à vérifier), `POSTGRES_INITDB_ARGS=--encoding=UTF8 --locale=C.UTF-8` ([D6](001-01-decisions-architecture.md)), contrôle `pg_isready`, puis rôle `postfix` créé en `NOLOGIN` avant toute migration (`psql -c 'CREATE ROLE postfix NOLOGIN'`) : la migration de la vue des domaines acceptés de [4.10](004-10-vue-des-domaines-acceptes.md) lui donne `SELECT` sans condition et échoue s'il manque ;
     - `setup-beam` ; cache de `deps` et `_build`, clé = système + `.tool-versions` + `mix.lock` ;
     - `mix deps.get`, `mix ci`, `mix test --include lent`, puis `TEST_DB_SANDBOX=false mix test --only db_reel` ;
     - PLT de Dialyzer en cache.
   - **`v2-relay`** : idem, avec son propre service PostgreSQL et la base de test du relais, en excluant `:conteneur` et `:systeme`.
   - **`v2-images`** : construit les deux images avec `v2/bin/build-image`, puis lance des contrôles rapides :
     - `podman run --rm --read-only <image du relais> bin/amnesic_relay eval 'IO.puts(:ok)'` ;
     - démarrage du relais en `--read-only`, puis `podman stop` (`SIGTERM`) : code de sortie 0 ;
     - pour l'API, un `eval` qui charge `:crypto` (lien avec OpenSSL de Debian 13) ;
     - `id -u` et `id -g` : 20001 pour l'API, 20002 pour le relais.
   - **Pas de filtre de chemins** (`paths:`, `paths-ignore:`, ni condition `if:` sur les fichiers modifiés) sur `v2-api`, `v2-relay`, `v2-images`, ni sur aucun job requis ajouté ensuite : un workflow sauté par filtre peut laisser un contrôle requis « en attente » (à vérifier). Un job qui veut éviter un travail long le saute par une étape interne, comme le job `corpus` de [1.5](001-05-corpus-mime-de-reference.md). [10.4](010-04-retrait-du-code-v1.md) compte sur cette règle pour fusionner les workflows.
   - **Jobs V1** : `api`, `relay` et `sdk` restent inchangés et requis jusqu'à [10.4](010-04-retrait-du-code-v1.md). Les jobs V2 deviennent requis dès qu'ils sont verts sur la branche principale (protection de branche).
   - **Jobs suivants** ajoutés dans ce workflow : contrat ([1.4](001-04-suite-de-contrat-executable.md), puis `contract-phoenix` en [4.1](004-01-authentification-du-relais.md), bloquant en [4.11](004-11-compatibilite-sdk-et-parite.md)), corpus ([1.5](001-05-corpus-mime-de-reference.md)), scripts de la machine (`v2/server`, [jalon 2](002-machine-a-la-maison.md)), tests du Dashboard dans un navigateur ([5.5](005-05-accueil-et-mails.md)), reprise des données ([6.2](006-02-reprise-des-donnees.md)), bout en bout du relais ([7.10](007-10-tests-et-ci.md)) et configuration Postfix ([8.9](008-09-ci-de-la-configuration-postfix.md)).
10. **Containerfiles multi-étapes sur Debian 13** (`v2/api/Containerfile`, `v2/relay/Containerfile`) :
    - **Étape de construction** : `docker.io/hexpm/elixir:<elixir>-erlang-<otp>-debian-trixie-<date>-slim` épinglée par empreinte (forme du tag à vérifier), `MIX_ENV=prod`, `mix deps.get --only prod` et `mix deps.compile` dans une couche à part, puis `mix compile` et `mix release`. Les NIF (bcrypt pour [D17](001-01-decisions-architecture.md)) sont ainsi compilées sur la même glibc et le même OpenSSL que la production.
    - **Étape d'exécution** : `docker.io/library/debian:trixie-slim` épinglée par empreinte ; `apt-get install --no-install-recommends` de `libstdc++6`, `openssl`, `libncurses6` et `ca-certificates` (noms à vérifier) ; `LANG=C.UTF-8` ; utilisateur non root, UID et GID 20001 pour l'API, 20002 pour le relais (valeurs proposées) : l'hôte voit ces UID tels quels, et PostgreSQL s'y fie en `peer` ([2.4](002-04-serveur-postgresql.md)), donc jamais un UID de la plage du système ; `STOPSIGNAL SIGTERM` ; `CMD ["/app/bin/<release>", "start"]`.
    - L'image du relais ne publie aucun port, car LMTP passe par une socket Unix ([D21](001-01-decisions-architecture.md)), et n'a aucun volume de données, car sa file est en PostgreSQL ([D7](001-01-decisions-architecture.md)) : au déploiement, seuls le sous-dossier de la socket et `/run/postgresql` de l'hôte y sont montés ([7.11](007-11-installation-et-mise-en-service.md), à vérifier). Le port de l'API est fixé en [3.9](003-09-release-proxy-tls-et-preproduction.md).
    - La CI prouve que la construction fonctionne. Le mode de livraison sur la machine (construction sur place comme en V1, ou archive d'image) est tranché en [3.9](003-09-release-proxy-tls-et-preproduction.md) et [7.11](007-11-installation-et-mise-en-service.md).
11. **`v2/README.md`** :
    - prérequis et `mise install` ;
    - PostgreSQL local (paquet Debian 13 ou conteneur), avec une base de test pour l'API et une pour le relais, et le rôle `postfix` créé en `NOLOGIN` avant les migrations de l'API, comme en CI ;
    - `mix setup`, `mix ci`, `mix test` et les étiquettes ;
    - conventions : textes, commentaires et commits en français, identifiants de code en anglais, comme en V1.

## Comportements à préserver

| V1 | V2 |
|---|---|
| CI à chaque push et PR, `permissions: contents: read` | identique pour `Tests V2` |
| Un test sauté fait échouer la CI (`--fail-on-skipped`) | `:skip` interdit par une étape CI ; base injoignable = échec |
| Avertissements et dépréciations font échouer les tests | `--warnings-as-errors` à la compilation et pour `mix test` |
| Base de test : nom contenant « test », vidée avant chaque test, ID à partir de 1 | `RealDbCase` de l'API et du relais : même garde, `TRUNCATE … RESTART IDENTITY` |
| Variables `TEST_DB_*` | mêmes noms, pour l'API et le relais |
| Jobs `api`, `relay` et `sdk` (Node 22 et 24) | inchangés et requis jusqu'à [10.4](010-04-retrait-du-code-v1.md) |
| Image : utilisateur non root, `SIGTERM`, lecture seule, sans volume | identique, pour l'API comme pour le relais, dont la file est en base ([D7](001-01-decisions-architecture.md)) |
| Changements voulus | base Debian 13 au lieu d'Alpine ; images construites en CI ; analyse statique (Credo, Dialyzer, Sobelow) ; tests du relais contre une vraie base PostgreSQL |

## Tests

- **Squelette de l'API** :
  - l'Endpoint démarre en test et `GET /inexistant` répond `404` ;
  - un test `DataCase` s'exécute dans le bac à sable ;
  - un test `RealDbCase` prouve deux connexions réelles : `pg_try_advisory_lock(1)` réussit pour l'une et échoue pour l'autre ; une écriture validée est vue par une autre connexion, sur une table créée par une migration réservée aux tests et retirée quand [3.4](003-04-schema-postgresql.md) apporte le vrai schéma ;
  - un test vérifie le refus d'un nom de base sans « test ».
- **Squelette du relais** : l'application démarre et s'arrête proprement ; un test `RealDbCase` prouve, sur la base de test du relais, qu'une écriture validée est vue d'une seconde connexion (table de test retirée quand [7.3](007-03-file-d-attente-postgresql.md) apporte la file) ; refus d'un nom de base sans « test ».
- **Preuve des contrôles** : sur une branche, un commit volontairement fautif par contrôle (format, avertissement, Credo, Sobelow, `@tag :skip`, version divergente). Chacun fait échouer le job attendu ; les liens sont notés dans la PR.
- **Images** : contrôles rapides du job `v2-images`, lancés en CI à chaque push.
- **En local** : `mix ci` et `mix test`. Le README donne les commandes.

## Critères d'acceptation

- [ ] `v2/.tool-versions` est la seule source des versions (local, CI, Containerfiles) ; le contrôle de divergence est actif.
- [ ] `v2/` contient `api`, `relay`, `postfix`, `server` et `contract`, comme le veut [D19](001-01-decisions-architecture.md).
- [ ] `v2/api` ne contient ni Tailwind, ni esbuild, ni socket LiveView, ni mailer, ni tableau de bord, ni `dns_cluster`. Une recherche en CI ne trouve aucun `<script>` sans `src`, ni attribut `style=`, dans les gabarits.
- [ ] `v2/relay` démarre et s'arrête : `start`, puis `SIGTERM`, puis code de sortie 0, dans le conteneur en `--read-only`.
- [ ] Workflow `Tests V2` vert sur la branche principale ; jobs V1 inchangés et verts ; les deux ensembles sont requis pour fusionner ; `v2.yml` ne contient aucun filtre de chemins.
- [ ] `v2-api` et `v2-relay` tournent chacun contre un service PostgreSQL ; leurs tests `:db_reel` passent en CI (deux connexions, `TRUNCATE`, garde du nom de base).
- [ ] Chaque contrôle de qualité a échoué au moins une fois sur un défaut volontaire (preuve dans la PR).
- [ ] Images de l'API et du relais construites en CI sur Debian 13, utilisateur non root.
- [ ] Sur un clone neuf, dans un environnement vierge (conteneur ou VM), `mix ci` et les tests passent en suivant seulement `v2/README.md` ([R12](001-07-strategie-de-bascule-et-communication.md)).

## Points d'attention

- Les options de `mix phx.new` changent d'une version à l'autre : contrôler la sortie du générateur, pas seulement la commande.
- `Plug.Parsers`, placé dans l'Endpoint par le générateur, lit le corps avant toute authentification. Rien ne doit en dépendre : [3.1](003-01-projet-configuration-et-journal.md) le retire de l'Endpoint, et [4.1](004-01-authentification-du-relais.md) vérifie qu'il ne revient pas.
- Les tests tournent sur le runner Ubuntu, mais les releases sont construites sur Debian 13 : glibc et OpenSSL diffèrent. Le contrôle rapide des images détecte une NIF ou un `:crypto` cassé. Lancer aussi les tests dans un conteneur Debian 13 reste une option, à trancher si un écart apparaît.
- L'image PostgreSQL de la CI n'est pas le paquet Debian 13 de la machine. La version d'ICU peut différer (à vérifier) ; les essais E3, E6 et E8 se font donc sur le paquet Debian, en [1.2](001-02-essais-de-faisabilite.md). Le fournisseur de locale de la base de CI (`libc` ou `builtin`) est aligné sur celui que [2.4](002-04-serveur-postgresql.md) retient d'après E6 (`--locale-provider=builtin --builtin-locale=C.UTF-8` dans `POSTGRES_INITDB_ARGS`, à vérifier).
- `bin/<release> rpc`, utilisé par les commandes de [3.7](003-07-commandes-de-release.md), exige la distribution Erlang. Il faut la limiter à la boucle locale et garder le cookie secret (décision en [3.9](003-09-release-proxy-tls-et-preproduction.md) et [7.1](007-01-application-configuration-et-deploiement.md)).
- En `--read-only`, `bin/<release> start` écrit ses fichiers générés dans `RELEASE_TMP`, par défaut dans la release. Il faut fixer `RELEASE_TMP=/tmp`, monté en tmpfs par Podman en lecture seule (à vérifier). Le contrôle de démarrage du job `v2-images` le prouve.
- Images de base épinglées par empreinte : leurs mises à jour de sécurité sont manuelles. Le calendrier de maintenance de [10.1](010-01-tutoriel-d-installation-v2.md) doit les citer.
- La première construction du PLT de Dialyzer est longue : la clé de cache inclut les versions d'OTP et d'Elixir.
- Rôle `postfix` : tout job qui migre une base de l'API le crée d'abord. `v2-api`, `contract-phoenix` de [4.1](004-01-authentification-du-relais.md) et les autres jobs, dont `v2-relay-api` de [7.10](007-10-tests-et-ci.md), le créent en `NOLOGIN`. Seuls `v2-images`, pour les rôles réels de [3.7](003-07-commandes-de-release.md), et le banc de [8.9](008-09-ci-de-la-configuration-postfix.md), où Postfix s'y connecte (authentification `peer`), le reçoivent en `LOGIN` du script d'initialisation de [2.4](002-04-serveur-postgresql.md), comme la machine. La migration de 4.10 n'a pas de bloc conditionnel.
