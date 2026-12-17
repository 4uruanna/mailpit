# Étape 7.10 — Tests et CI

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md) à [7.9](007-09-ping-de-sante.md) ; [1.6](001-06-socle-elixir-et-ci.md) (workflow `v2.yml`, étiquettes), [1.5](001-05-corpus-mime-de-reference.md) et [8.7](008-07-corpus-a-travers-postfix.md) (corpus et oracle ; 8.7 pour la parité seulement), [1.4](001-04-suite-de-contrat-executable.md) (suite de contrat), [4.11](004-11-compatibilite-sdk-et-parite.md) (job `contract-phoenix`, pour le point 9) · **Taille** : L

## Objectif

Le relais Elixir est couvert au moins aussi bien que le relais PHP, plus sur ce que Mailpit assurait seul : analyse MIME, durabilité, dialogue avec Postfix. Chacun des 56 tests V1 est porté ou déclaré obsolète, avec sa raison. Les tests tournent avec un vrai PostgreSQL. La parité du corpus est mesurée à travers toute la chaîne (LMTP, file en base, worker, HTTP), sur les octets que Postfix livre ([8.7](008-07-corpus-a-travers-postfix.md)). Les pannes sont provoquées, et un vrai Postfix livre au relais en CI. C'est vérifiable : les jobs du relais sont requis et verts trois fois de suite sur la branche principale, et le rapport de parité ne montre aucun écart hors registre.

## Existant V1

- **Job `relay`** de [tests.yml](../../../.github/workflows/tests.yml) : PHP 8.5 avec `curl`, `pcntl` et `posix`, PHPUnit. Il reste requis jusqu'à [10.4](010-04-retrait-du-code-v1.md) ([1.6](001-06-socle-elixir-et-ci.md)).
- **56 tests** en 7 fichiers, sur de vrais processus :
  - [`ConfigTest`](../../../relay/tests/ConfigTest.php) (8), [`HttpTest`](../../../relay/tests/HttpTest.php) (11), [`WorkerTest`](../../../relay/tests/WorkerTest.php) (19) ;
  - [`MessageTruncatorTest`](../../../relay/tests/MessageTruncatorTest.php) (8), [`HeartbeatTest`](../../../relay/tests/HeartbeatTest.php) (5) ;
  - [`ReceiverTest`](../../../relay/tests/ReceiverTest.php) (2), [`RelayProcessTest`](../../../relay/tests/RelayProcessTest.php) (3).
- **Outillage** :
  - [`PhpServer`](../../../relay/tests/Support/PhpServer.php) et [`FakeState`](../../../relay/tests/Support/FakeState.php) ;
  - la fausse API [`api-router.php`](../../../relay/tests/Fixtures/api-router.php). Elle a des options (`token`, `max_part_size`, `max_body_size`, `hide_max_body_size`, `message_status`, `part_status`, `failing`, `health_failures`) et journalise méthode, chemin, taille, `Content-Type`, `X-Content-SHA256`, `Mailpit-Label` et `User-Agent` ;
  - le faux Mailpit [`mailpit-router.php`](../../../relay/tests/Fixtures/mailpit-router.php) ;
  - les lanceurs [`run-worker.php`](../../../relay/tests/Fixtures/run-worker.php) et [`run-heartbeat.php`](../../../relay/tests/Fixtures/run-heartbeat.php), ce dernier avec une horloge accélérée (`HEARTBEAT_CLOCK_STEP`).
- **Non couvert en V1** : analyse MIME, perte de mail, comportement de Postfix (Mailpit assurait les deux premiers ; il n'y a pas de Postfix en V1). La recette manuelle de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) comble une partie : 4.3 bis (troncature), 4.4 (rafale de 10 mails), 5.1 (relais arrêté), 5.2 (mauvais jeton, puis redémarrage), 5.3 (renvoi idempotent).

## Travail à réaliser

1. **Table de portage** `v2/relay/test/tracabilite.md`. Elle donne, pour chaque test V1, le test ExUnit qui le porte, ou la raison de son abandon. Elle donne aussi, pour chaque règle R-* « à préserver » ou « à adapter » de l'inventaire du relais, le test qui la couvre. Bilan attendu, 46 tests portés ou adaptés et 10 obsolètes :

   | Fichier V1 | Porté ou adapté | Obsolète (raison) |
   |---|---|---|
   | `ConfigTest` (8) | 7 en [7.1](007-01-application-configuration-et-deploiement.md) ; `testWithTimeoutKeepsTheRest` devient le délai du ping de [7.9](007-09-ping-de-sante.md) | — |
   | `HttpTest` (11) | 8 en [7.6](007-06-worker-et-client-api.md) | `testGet`, `testPut`, `testBasicAuth` (servaient Mailpit) |
   | `WorkerTest` (19) | 11 en [7.6](007-06-worker-et-client-api.md), 3 en [7.7](007-07-troncature.md) | non lu (2), mail supprimé de Mailpit, Mailpit injoignable, mauvais identifiants Mailpit |
   | `MessageTruncatorTest` (8) | 8 en [7.7](007-07-troncature.md) | — |
   | `HeartbeatTest` (5) | 5 en [7.9](007-09-ping-de-sante.md) | — |
   | `RelayProcessTest` (3) | 3 en [7.9](007-09-ping-de-sante.md) ; principe du vrai processus repris en [7.1](007-01-application-configuration-et-deploiement.md) | — |
   | `ReceiverTest` (2) | — | webhook et `SIGUSR1` (remplacés par le réveil LMTP de [7.6](007-06-worker-et-client-api.md)) |

2. **Base de test** :
   - les tests unitaires tournent dans le bac à sable d'Ecto (`Ecto.Adapters.SQL.Sandbox`), une transaction par test, sur la base `amnesic_relay_test` (nom proposé), migrée par les migrations du relais ([7.3](007-03-file-d-attente-postgresql.md)) ;
   - les tests de concurrence, de verrou et de durabilité (`async: false`) valident de vraies transactions : 8 sessions LMTP en même temps, deux nœuds sur une base, `kill -9`. Chacun vide la base à la fin ;
   - en CI, un service PostgreSQL de la même version majeure que la machine (17, à vérifier en [2.4](002-04-serveur-postgresql.md)), avec les rôles `*_owner` et `*_app` créés comme en production : les droits de [7.1](007-01-application-configuration-et-deploiement.md) sont donc testés ;
   - garde : la tâche de remise à zéro refuse tout nom de base sans le suffixe `_test`.
3. **Outillage partagé** `v2/relay/test/support/`. Chaque outil est créé par la première étape qui en a besoin, et seulement complété ici : `LogCapture` en [7.1](007-01-application-configuration-et-deploiement.md), le client LMTP en [7.2](007-02-serveur-lmtp.md), `TestClock` et `QueueFixtures` en [7.3](007-03-file-d-attente-postgresql.md), `FakeApi` en [7.6](007-06-worker-et-client-api.md). Cette étape ajoute le service autonome de `FakeApi`, `ReleaseHarness`, les failpoints (point 7) et l'adaptateur de fidélité (point 4) :
   - `AmnesicRelay.FakeApi` : un Plug servi par l'aide Bandit de [1.6](001-06-socle-elixir-et-ci.md), port d'`api-router.php` avec les mêmes options et le même journal. Il ajoute :
     - réponse lente (un octet par seconde), redirection `302`, réponse de 2 Mio, connexion coupée en pleine réponse ;
     - `missing` qui ne se vide jamais, `time` décalé dans la réponse du ping ;
     - HTTPS avec une CA de test générée au lancement de la suite ;
     - compteur de requêtes simultanées sur `/v1/messages*`.
   - Il existe aussi en service autonome (`mix relay.fake_api --port <n>`) pour les conteneurs ;
   - `ReleaseHarness` (`:lent`) : lance la vraie release avec des variables d'environnement, lui envoie `SIGTERM` ou `SIGKILL`, et lit son stderr.
4. **Fidélité de la fausse API** : le sous-ensemble `relay/*.test.ts` de la suite de [1.4](001-04-suite-de-contrat-executable.md) tourne aussi contre `FakeApi`, par un adaptateur `fake`. Les cas qu'elle ne modélise pas (textes de `422` détaillés, filtre d'IP, base) sont listés dans `v2/contract/suite/adapters/fake/exclusions.json`, revu à chaque ajout. C'est la « suite de contrat côté client » du critère du [jalon](007-relais-elixir.md).
5. **Propriétés** (StreamData), réunies dans `test/proprietes/` :
   - générateur d'arbres MIME : imbrications, encodages, jeux de caractères, frontières cassées, octets aléatoires ;
   - propriétés : l'analyse ne lève jamais d'exception hors du chemin « analyse impossible » ; le JSON respecte les règles de [1.3](001-03-specification-du-contrat-v1.md) (motif d'ID, `PartID`, `Kind`, 1000 pièces au plus) ; la même entrée donne les mêmes octets ; les tailles et SHA-256 calculés en flux sont justes ;
   - s'y ajoutent les propriétés de [7.2](007-02-serveur-lmtp.md) (jamais de `5xx`), de [7.3](007-03-file-d-attente-postgresql.md) (ID indépendant de l'ordre des destinataires) et de [7.7](007-07-troncature.md) ;
   - 300 essais par propriété dans `v2-relay`, graine affichée, puis 10 000 chaque nuit.
6. **Parité du corpus à travers la chaîne** : tâche `mix relay.parity`, job `v2-relay-corpus`.
   - Pour chaque cas, `expected/postfix/delivered.eml` et `delivered-envelope.json` ([8.7](008-07-corpus-a-travers-postfix.md)) sont injectés par `AmnesicRelay.Test.LmtpClient`. Le worker livre à `FakeApi`, réglée sur la valeur de production de `max_attachment_size` relevée en [1.5](001-05-corpus-mime-de-reference.md) (manifeste du corpus), jamais sur le défaut de 8 Mio. Puis le JSON reçu et les pièces sont normalisés par `tools/normalize` ([1.5](001-05-corpus-mime-de-reference.md)) ;
   - comparaison avec la référence Mailpit, `expected/v1/normalized.json` et `parts.json` ([1.5](001-05-corpus-mime-de-reference.md)), hors `ID` (EC-09) et `Created` (EC-10), par le comparateur de 1.5 avec les options de [7.4](007-04-en-tetes-adresses-et-encodages.md) : `<RECEIVED-MAILPIT>` retiré des en-têtes attendus (EC-20), `Received` de Postfix attendu en plus (EC-12), `Size` attendu = taille de `delivered.eml`. Les autres écarts admis viennent de `test/parite/ecarts.exs` (EC-14, EC-15, EC-17…) ; toute autre différence fait échouer ;
   - les `truncated-N.json` sont rejoués avec la limite de chaque cas ([7.7](007-07-troncature.md)) ;
   - rapport `parite-relais.md` en artefact : cas identiques, écarts par numéro du registre, durée, mémoire maximale ;
   - différence avec `ParityTest` ([7.4](007-04-en-tetes-adresses-et-encodages.md)) : ce dernier appelle l'analyse directement. Ici, le dé-bourrage LMTP, l'écriture en base, l'ID, le Bcc tiré de l'enveloppe et l'encodage HTTP sont aussi traversés ;
   - tant que [8.7](008-07-corpus-a-travers-postfix.md) n'a pas produit `expected/postfix/`, le job tourne sur `message.eml` et `envelope.json`, avec l'option de 1.5 pour un cas reçu directement en LMTP : `<RECEIVED-MAILPIT>` retiré (EC-20), `Size` attendu = taille de `message.eml`, aucun `Received` de Postfix attendu. Le jalon ne se clôt qu'avec la parité sur `expected/postfix/`.
7. **Injection de pannes** :
   - `AmnesicRelay.Failpoints` n'est compilé que pour `MIX_ENV=test` et pour l'image `amnesic-relay:test`, jamais déployée. Ses points sont activés par `RELAY_TEST_FAILPOINTS` ;
   - l'image de production ignore cette variable : un test de `v2-images` le vérifie (`550` demandé, `250` obtenu) ;
   - les points : pause après le `COMMIT` et avant `250` ; coupure entre deux réponses de destinataires ; réponse forcée `550` à tous les `RCPT` (mode repris par les scénarios anti-rebond de [8.9](008-09-ci-de-la-configuration-postfix.md)) ; erreur de la file (`:indisponible`, `:disque`).
8. **Banc de bout en bout** `v2/relay/test/banc/` (job `v2-relay-e2e`, étiquette `:conteneur`), sous Compose :
   - `exterieur` : `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md), `swaks` et `tcpdump` ;
   - `postfix` : Postfix de Debian 13 minimal (LMTP vers la socket partagée, `soft_bounce = yes`), remplacé par le gabarit de [8.3](008-03-transport-lmtp-et-file.md) dès qu'il existe. [8.9](008-09-ci-de-la-configuration-postfix.md) reprend de ce banc l'image `amnesic-relay:test`, `FakeApi` et les failpoints, dans le banc Postfix de [8.1](008-01-installation-et-socle-sans-envoi.md) (`v2/postfix/banc/`) ;
   - `relais` : `amnesic-relay:test`, avec un dossier de socket partagé au GID `postfix` du conteneur Postfix, au chemin de [7.1](007-01-application-configuration-et-deploiement.md) ;
   - `postgres` : données sur un tmpfs de 256 Mio, que les scénarios remplissent ou arrêtent ;
   - `FakeApi` en service autonome.

   Scénarios, envoyés depuis `exterieur` par `bench/inject` dès que le contenu est imposé (50 Mo, `To: A`, envois identiques), jamais par `swaks --data` ; `swaks` reste pour les sondes sans contenu imposé :

   | Panne ou cas | Attendu |
   |---|---|
   | `kill -9` du relais entre le `COMMIT` et `250` | `deferred` puis `sent` ; un seul mail dans l'API, une seule ligne dans la file |
   | Arrêt brutal de PostgreSQL pendant `DATA` | `451 4.3.0`, `deferred` ; PostgreSQL relancé, `postqueue -f`, mail livré une fois |
   | File pleine (`RELAY_QUEUE_MAX_BYTES` bas) | `452 4.3.1`, `deferred` ; place rendue, `postqueue -f`, mail livré |
   | Disque de PostgreSQL plein (tmpfs rempli) | `452 4.3.1`, `deferred`, WARN de [7.3](007-03-file-d-attente-postgresql.md) ; place rendue, mail livré |
   | Coupure après la réponse du premier de deux destinataires | aucun destinataire perdu ; au plus un mail de plus, pour le seul destinataire relivré (cas résiduel, EC-30 : ID différent par [D9](001-01-decisions-architecture.md)) |
   | Relais forcé à répondre `550` | `deferred` (`soft_bounce`), aucun `bounced`, aucune connexion sortante (`tcpdump`) |
   | Mail de 50 Mo avec une pièce de 9 Mio | livré, pièce `too_large` ; BEAM sous 1 Gio (`memory.peak` du conteneur, à vérifier) |
   | Deux envois identiques | deux mails : les `Received` de Postfix diffèrent, donc les ID aussi |
   | Expiration courte (`ci-lent`, 5 min), relais arrêté | expiration journalisée, aucun avis remis, aucune connexion sortante |
   | Relais arrêté, puis relancé et `postqueue -f` | livré en moins de 30 s |
   | `SIGTERM` pendant l'envoi d'une pièce | arrêt propre ; au redémarrage, `duplicate` puis pièce envoyée, `complete` |
   | Rafale de 10 mails dans la même seconde (recette 4.4) | 10 mails, `Created` strictement croissants, une requête « mail » à la fois |
   | `To: A`, `RCPT TO: B` | un mail, B en Bcc ([D11](001-01-decisions-architecture.md)) |

9. **Relais contre l'API Phoenix** (job `v2-relay-api`) :
   - l'API est montée comme dans `contract-phoenix` ([4.11](004-11-compatibilite-sdk-et-parite.md)), rôle `postfix` créé en `NOLOGIN` avant ses migrations (vue de [4.10](004-10-vue-des-domaines-acceptes.md)), jeu de données posé par `mix contract.seed` sur la base `amnesic_contract`, seul nom permis en CI ;
   - le lot 1 du corpus, un mail tronqué, des pièces et des pings passent par le relais. Le destinataire d'enveloppe est une adresse de la liste du jeu de données, que [D11](001-01-decisions-architecture.md) ajoute en Bcc. Les mails sont relus par `GET /v1/messages/{id}`, avec le jeton de liste ;
   - le JSON stocké doit être identique, octet pour octet, au JSON figé dans la file ([D12](001-01-decisions-architecture.md)) ;
   - volet API PHP écarté : la paire relais Elixir → API PHP n'existe jamais ([D1](001-01-decisions-architecture.md)). Le gel du contrat ([D2](001-01-decisions-architecture.md)) est prouvé par la suite de [1.4](001-04-suite-de-contrat-executable.md), qui passe contre les deux API.
10. **Workflow** `v2.yml` ([1.6](001-06-socle-elixir-et-ci.md)), jobs requis, sans filtre de chemins :
    - `v2-relay` : `mix ci`, base de test comprise, sans `:conteneur` ni `:systeme` ;
    - `v2-relay-systeme` : `:systeme` (`kill -9`, arrêt brutal de PostgreSQL par `pg_ctl stop -m immediate`, disque plein sur un tmpfs monté par `sudo`) ;
    - `v2-relay-corpus`, `v2-relay-api`, `v2-relay-e2e`, et `v2-images` (image de production, scripts de [7.8](007-08-refus-archive-et-commandes.md)).

    Chaque nuit, et à la main : propriétés longues, gros cas du corpus (`tools/generate`), scénarios lents. Les journaux du relais, de Postfix, de PostgreSQL et de `FakeApi` sont gardés en artefacts en cas d'échec. Aucune relance automatique d'un job : un test instable est corrigé, pas relancé.

## Comportements à préserver

| Garantie de la suite V1 | V2 |
|---|---|
| Vrais processus, vrai HTTP, journal vérifié ligne à ligne | même principe : Bandit, release lancée, `LogCapture`, vrai PostgreSQL |
| Fausse API configurable par options | `FakeApi`, options reprises, fidélité vérifiée par la suite de [1.4](001-04-suite-de-contrat-executable.md) |
| Horloge accélérée pour le ping | `TestClock` partout (essais, archive, ping, `Created`) |
| Job `relay` requis | inchangé jusqu'à [10.4](010-04-retrait-du-code-v1.md) ; les jobs V2 s'ajoutent |
| Recette manuelle de la Partie 8 | gardée, réécrite en [9.1](009-01-recette-de-bout-en-bout.md) ; ses étapes 4.3 bis, 4.4, 5.1, 5.2 et 5.3 ont un équivalent automatique (table de portage) |

## Tests

Cette étape est faite de tests. Les tests portés sont décrits dans les étapes [7.1](007-01-application-configuration-et-deploiement.md) à [7.9](007-09-ping-de-sante.md) ; elle ajoute la base de test, l'outillage, la parité de bout en bout, les pannes et la CI. On contrôle aussi la suite elle-même, une fois, par des régressions volontaires dans une branche jetable :
- répondre `550` sans failpoint fait échouer le scénario « zéro rebond » ;
- un `250` avant le `COMMIT` fait échouer le `kill -9` ;
- retirer le `SET LOCAL synchronous_commit = on` de `commit/2` fait échouer le test de [7.3](007-03-file-d-attente-postgresql.md) ;
- `&#39;` au lieu de `&apos;` fait échouer l'oracle de [7.7](007-07-troncature.md) ;
- deux requêtes « mail » en parallèle font échouer le compteur de `FakeApi`.

## Critères d'acceptation

- [ ] `tracabilite.md` couvre les 56 tests V1 (46 portés ou adaptés, 10 obsolètes avec leur raison) et chaque règle R-* « à préserver » ou « à adapter ».
- [ ] `v2-relay`, `v2-relay-systeme`, `v2-relay-corpus`, `v2-relay-api` et `v2-relay-e2e` sont requis, et verts trois fois de suite sur la branche principale, sans relance.
- [ ] Rapport de parité sur `expected/postfix/` ([8.7](008-07-corpus-a-travers-postfix.md)) : 100 % des cas, aucun écart hors registre de [1.3](001-03-specification-du-contrat-v1.md).
- [ ] Chaque scénario du tableau du point 8 est vert ; l'image de production ne contient aucun failpoint actif.
- [ ] Les cinq régressions volontaires font chacune échouer au moins un test.
- [ ] Le sous-ensemble « relais » de la suite de [1.4](001-04-suite-de-contrat-executable.md) est vert contre `FakeApi`, avec des exclusions revues.
- [ ] Durées relevées dans la PR : `v2-relay-e2e` sous 20 min, budget à confirmer après mesure.

## Points d'attention

- **Docker ou Podman** : le banc tourne sous Docker Compose en CI. La reprise sous Podman sur la machine est à vérifier, comme pour [8.9](008-09-ci-de-la-configuration-postfix.md).
- **Socket partagée entre conteneurs** : GID `postfix` identique des deux côtés, sinon `Permission denied` (même piège que E2 en production).
- **`tcpdump`** demande `NET_RAW` dans le conteneur `exterieur`. On n'élargit pas les droits des autres conteneurs.
- **PostgreSQL sur tmpfs** : rapide, mais il ne teste pas la durabilité sur disque. Celle-ci est l'affaire de E3 et des tests `:systeme` de [7.3](007-03-file-d-attente-postgresql.md), sur un disque réel.
- **Instabilité** : délais d'attente généreux, mais bornés ; jamais de `sleep` fixe. On attend une ligne de journal ou un état (`postqueue -j`, journal de `FakeApi`, état d'une ligne de la file).
- **Coupure entre deux réponses de destinataires** : c'est le seul cas connu qui crée un mail de plus, visible des développeurs. C'est l'écart EC-30 du registre de [1.3](001-03-specification-du-contrat-v1.md), documenté en [9.6](009-06-documentation-de-la-reception.md).
- **Corpus** : il est anonymisé ([1.5](001-05-corpus-mime-de-reference.md)). Les artefacts de CI n'en contiennent que des extraits, jamais des mails réels de production.
- **Image de test** : `amnesic-relay:test` n'est jamais copiée sur la machine. `deploy-relay` refuse ce tag ([7.1](007-01-application-configuration-et-deploiement.md)).
