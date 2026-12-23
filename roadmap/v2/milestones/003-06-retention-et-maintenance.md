# Étape 3.6 — Rétention et maintenance

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.5 — Pièces jointes en PostgreSQL](003-05-pieces-jointes-en-postgresql.md) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour les essais en préproduction · **Taille** : M

## Objectif

Un processus de l'application nettoie la base sans attendre de requête du relais :
- il garde 7 jours et 4096 mails au plus ; supprimer un mail supprime ses pièces, leurs contenus et ses destinataires, par cascade ;
- il purge les pings, les tentatives de connexion, les blocages expirés et les sessions.

Il passe au plus toutes les 15 minutes et repasse aussitôt s'il reste un paquet. Il ne fait jamais échouer une requête. Un verrou consultatif PostgreSQL ([D16](001-01-decisions-architecture.md)) garantit qu'un seul nettoyage tourne à la fois, y compris la commande manuelle de [3.7](003-07-commandes-de-release.md). Il n'y a plus de fichier à effacer ni d'orphelin à chercher ([3.5](003-05-pieces-jointes-en-postgresql.md)) ; la place libérée dans PostgreSQL est reprise par l'autovacuum.

## Existant V1

[`Maintenance.php`](../../../api/src/Persistence/Maintenance.php) tourne après chaque requête acceptée du relais ([`MaintenanceMiddleware.php`](../../../api/src/Middleware/MaintenanceMiddleware.php)), faute de tâche planifiée sur OVH Perso. La réponse au relais ne part qu'une fois le nettoyage fini.
- **Cadence** :
  - un passage au plus toutes les 15 min (`INTERVAL = 900`) ;
  - la date du dernier passage est écrite dans `<storage_dir>/.maintenance` **avant** le nettoyage, pour qu'un échec ne soit pas relancé à chaque requête ;
  - elle est remise à 0 s'il reste des mails : le passage suivant a lieu dès la requête suivante ;
  - une date dans le futur est ignorée.
- **Verrou** : `flock` non bloquant pour le passage automatique (une requête qui le trouve pris passe son tour), bloquant pour `run()` ([`bin/cleanup.php`](../../../api/bin/cleanup.php)).
- **Ordre** (mails supprimés en base puis sur le disque) :
  1. mails dont `created_at` (réception par Mailpit) est antérieur à maintenant − `max_age_days` jours, borne exclue, `ORDER BY created_at, id … FOR UPDATE` ;
  2. mails au-delà des `max_messages` plus récents, dans l'ordre de `id` ;
  3. fichiers `.upload-*` de plus de 1 h (`ORPHAN_AGE = 3600`) ;
  4. orphelins, dossier d'ID par dossier d'ID : fichiers rattachés à aucune pièce, puis dossier inconnu en base devenu vide ; ID comparés en minuscules (`strtolower`).
- **Paquets** de 200 mails, `FOR UPDATE` sans `SKIP LOCKED` : 5 paquets par passage automatique, sans limite pour `run()`.
- **Limites** : `webhook.max_age_days` = 7 et `webhook.max_messages` = 4096, 0 désactivant chacune ([`config.example.php`](../../../api/config.example.php), [README](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus)).
- **Journal**, sans jamais lever d'exception :
  - lignes d'erreur `[maintenance] nettoyage impossible : …`, `[maintenance] fichiers de %s pas tous effacés`, `[maintenance] impossible d'effacer %s` ;
  - résumé de [`MaintenanceReport.php`](../../../api/src/Persistence/MaintenanceReport.php), écrit seulement s'il n'est pas vide : `[maintenance] mails supprimés : %d trop anciens, %d au-delà de max_messages ; effacés : %d fichiers temporaires, %d dossiers et %d fichiers orphelins`, suivi au besoin de ` ; %d effacements impossibles` et ` ; la suite au prochain passage`.
- **Purges faites ailleurs** :
  - les pings de plus de 48 h sont purgés à chaque `POST /v1/health` ([`HealthAction.php`](../../../api/src/Action/HealthAction.php), `HealthRepository::RETENTION`). Une erreur de cette purge fait échouer le ping ;
  - les tentatives de plus de 24 h et les blocages expirés (`blocked_until <= NOW(6)`) sont purgés à chaque connexion ([`LoginThrottle.php`](../../../api/src/Auth/LoginThrottle.php), [`LoginAttemptRepository.php`](../../../api/src/Persistence/LoginAttemptRepository.php)). Les bannissements (`blocked_until` nul) ne sont jamais purgés ;
  - les sessions sont laissées au ramasse-miettes de PHP, `gc_maxlifetime = max(session_lifetime, 1440)` ([`Session.php`](../../../api/src/Dashboard/Session.php)) ;
  - `max_messages` est aussi appliqué après chaque mail enregistré, sous le préfixe `[prune]` ([`CreateMessageAction.php`](../../../api/src/Action/CreateMessageAction.php)). Ce cas est porté en [004-03](004-03-enregistrement-idempotent.md).
- **Limite connue** : sans requête du relais, rien n'est nettoyé ([Partie 5](../../../docs/mailpit/05-maintenance.md), encadré « Relais arrêté longtemps »).

## Travail à réaliser

1. **Requêtes de `Amnesic.Messages`** ([3.4](003-04-schema-postgresql.md)), une transaction par paquet :
   - `delete_received_before(before, batch)` fait `SELECT id, public_id … WHERE created_at < $1 ORDER BY created_at, id LIMIT $2 FOR UPDATE`, puis `DELETE`. Elle renvoie les `public_id` supprimés. Pièces, contenus et destinataires partent par cascade.
   - `prune(keep, batch)` prend comme seuil l'`id` du `keep`-ième mail le plus récent, puis supprime les `id` inférieurs, sous la même forme. Elle est réutilisée après chaque mail par [004-03](004-03-enregistrement-idempotent.md).

   Les fonctions V1 de parcours des fichiers (`messageDirectories`, `storedPaths`…) n'ont pas d'équivalent.
2. **Autres purges** (une fonction par contexte, bornée par `Amnesic.Clock.now/0`) :
   - `Amnesic.Health.purge_before/1` : pings de plus de 48 h ;
   - `Amnesic.Accounts.purge_login_attempts/1` : tentatives de plus de 24 h. Cette fenêtre de 24 h est une constante du contexte, reprise par [005-04](005-04-connexion-inscription-et-mots-de-passe.md) ;
   - `Amnesic.Accounts.purge_expired_blocks/1` : blocages dont `blocked_until IS NOT NULL AND blocked_until <= $1`, jamais les bannissements ;
   - `Amnesic.Accounts.purge_sessions/1` : `dashboard_sessions` dont `last_seen_at` a plus de `API_SESSION_LIFETIME` + 24 h ([D22](001-01-decisions-architecture.md)). Ce délai de 24 h laisse [005-02](005-02-sessions-csrf-et-flash.md) reconnaître une session expirée et afficher « Session expirée : reconnectez-vous. ».

   Ces nombres n'entrent pas dans le résumé. Ils sont journalisés au niveau debug et affichés par `cleanup` ([3.7](003-07-commandes-de-release.md)).
3. **`Amnesic.Maintenance.Lock`** :
   - `with_try_lock(fun)` : dans `Repo.checkout/2`, fait `SELECT pg_try_advisory_lock($1)`. S'il obtient `false`, il renvoie `:busy` ; sinon il appelle `fun`, puis `pg_advisory_unlock($1)` dans un `after` ;
   - `with_lock(fun)` : même chose avec `pg_advisory_lock($1)` et `timeout: :infinity`. Il attend donc la fin d'un passage en cours ;
   - la clé est une constante `bigint` écrite dans le module, documentée et partagée avec aucun autre verrou ;
   - c'est un verrou de session, et non `pg_advisory_xact_lock` : chaque paquet a sa transaction, et le verrou couvre tout le passage. `checkout` garantit que la prise et la libération passent par la même connexion.
4. **`Amnesic.Maintenance.run(opts)`** : il suit les étapes 1 et 2 de l'ordre V1, fait ensuite les purges du point 2 et rend un `%Amnesic.Maintenance.Report{}`. Les étapes 3 et 4 (fichiers temporaires, orphelins) disparaissent : l'API n'a plus de fichiers ([3.5](003-05-pieces-jointes-en-postgresql.md)).
   - Options `batch_size: 200`, et `max_batches: 5` en automatique ou `:infinity` à la main.
   - Il lit les limites dans la configuration de [3.1](003-01-projet-configuration-et-journal.md) : `API_MAX_AGE_DAYS`, `API_MAX_MESSAGES` (0 = sans limite), `API_SESSION_LIFETIME`.
   - Un paquet de 200 mails peut supprimer beaucoup de contenus de pièces, donc écrire beaucoup de WAL : la durée d'un paquet est mesurée en préproduction (critères) ; la taille des paquets reste 200 tant que la mesure le permet.
5. **`Amnesic.Maintenance.Report`** :
   - il porte les compteurs `expired`, `pruned` et `finished` ; ceux des fichiers (`uploads`, `directories`, `files`, `errors`) disparaissent ;
   - `summary/1` garde à l'octet près le début du texte V1 et sa fin : `[maintenance] mails supprimés : %d trop anciens, %d au-delà de max_messages`, suivi au besoin de ` ; la suite au prochain passage`. La partie « effacés : … fichiers … » et ` ; %d effacements impossibles` sont retirées (changement d'exploitation, au README) ;
   - un rapport vide ne donne aucune ligne ;
   - les lignes sont ajoutées à `Amnesic.Log` ([3.1](003-01-projet-configuration-et-journal.md)).
6. **`Amnesic.Maintenance.Scheduler`**, un GenServer supervisé par l'application ([D16](001-01-decisions-architecture.md)) :
   - premier passage 60 s après le démarrage, pour qu'une boucle de redémarrages ne nettoie pas en rafale ;
   - chaque passage tourne dans une tâche surveillée (`Task.Supervisor.async_nolink/2`), sans délai global : le Scheduler reçoit le résultat par message, jamais par `Task.await/2` et ses 5 s par défaut. Si la tâche lève une erreur ou plante, il écrit `[maintenance] nettoyage impossible : <raison>` et programme le passage suivant comme d'habitude ;
   - si le passage rend `finished: false`, il repasse tout de suite. Sinon, ou si le verrou est pris (`:busy`), il repasse dans 15 min ;
   - aucune requête n'appelle la maintenance ni ne l'attend ;
   - dans `config/test.exs`, `config :amnesic, Amnesic.Maintenance, enabled: false`. L'intervalle et le délai initial ne se règlent que par la configuration, sans variable d'environnement.
7. **Autovacuum et place disque.** Une ligne supprimée reste dans la table et dans sa table TOAST jusqu'au passage de l'autovacuum ; la place est alors réutilisée, mais pas rendue au système. En régime établi, `part_contents` occupe donc à peu près le plus gros volume de 7 jours ou de 4096 mails, plus une marge. Le budget disque, les réglages globaux de l'autovacuum et l'alerte de place sont en [2.4](002-04-serveur-postgresql.md). Ici :
   - aucun `VACUUM FULL` ni `TRUNCATE` dans la maintenance ni dans `cleanup` : verrou exclusif sur la table, et `amnesic_app` n'a pas ce droit ;
   - des réglages par table pour `part_contents` (`autovacuum_vacuum_scale_factor`, `autovacuum_vacuum_cost_limit`), seulement si la mesure en préproduction le demande, posés par une migration (à mesurer) ;
   - mesure : `pg_total_relation_size('part_contents')` relevé chaque jour pendant la recette de [006-04](006-04-recette-de-preproduction.md) ; il doit se stabiliser.
8. **`.maintenance` abandonné** : la V2 n'écrit plus de date sur le disque et n'a plus de dossier de stockage. L'intervalle est tenu par le Scheduler, le verrou par PostgreSQL. Le fichier V1 reste sur OVH Perso et part avec lui en [006-07](006-07-retrait-d-ovh.md).

## Comportements à préserver

| V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| 7 jours sur `created_at` (borne exclue), 4096 par `id`, 0 = sans limite | Identique | — |
| Paquets de 200, 5 par passage automatique, sans limite à la main | Identique | — |
| Au plus toutes les 15 min, repassage dès qu'il reste un paquet | Identique, sans attendre de requête du relais | Exploitation (README) : le nettoyage a lieu même relais arrêté |
| Réponse au relais envoyée après le nettoyage | Processus séparé : aucune requête ne l'attend | Exploitation (README) |
| Mail supprimé avec ses pièces (base puis disque) | Une transaction : pièces, contenus et destinataires par cascade | — |
| `.upload-*` et orphelins après 1 h ; ID des orphelins sans casse (MSG-21) | Obsolète : aucun fichier ([3.5](003-05-pieces-jointes-en-postgresql.md)) | EC-06 pour la casse ([3.4](003-04-schema-postgresql.md)) |
| Résumé `[maintenance]` | Partie « mails supprimés » identique ; partie « fichiers » retirée | Exploitation (README) |
| Pings purgés à chaque ping, `500` si la purge échoue | Purge par la maintenance, le ping n'en dépend plus | Exploitation (README) ([D16](001-01-decisions-architecture.md), [004-05](004-05-ping-de-sante.md)) |
| Pings 48 h, tentatives 24 h, blocages expirés purgés, bannissements gardés | Identique | — |
| Sessions PHP : ramasse-miettes de PHP | `dashboard_sessions` inactives depuis `session_lifetime` + 24 h | Moyen différent ([D22](001-01-decisions-architecture.md)) |
| `flock` sur `.maintenance` | Verrou consultatif PostgreSQL | Exploitation (README) |

## Tests

Tests portés de [`MaintenanceTest`](../../../api/tests/Integration/MaintenanceTest.php), sur une base réelle, avec `Amnesic.Clock` figée (CI) :
- `DeletesMessagesOlderThanMaxAge`, `MaxAgeZeroKeepsOldMessages` et `PrunesBeyondMaxMessages` gardent les mêmes données et les mêmes résultats ; les mails supprimés n'ont plus aucune ligne dans `parts`, `part_contents` ni `message_recipients`.
- `Summary` : texte V2 du point 5, comparé à l'octet près.
- `DeletesStaleUploadsOnly`, `DeletesOrphanDirectoriesAndFiles` et `KnownMessageMatchesWhateverTheCase` sont **obsolètes** : il n'y a plus de fichiers. La casse exacte de l'ID est testée en [3.4](003-04-schema-postgresql.md) (EC-06).
- `UnfinishedRunIsDueAgainAtOnce` : avec 1001 mails trop anciens, un passage de 5 paquets rend `finished: false`. Le Scheduler repasse sans attendre 15 min et finit.
- `RunIfDueRunsAtMostOncePerInterval` : avec un intervalle court, le Scheduler fait deux passages espacés de cet intervalle, pas plus.
- `RunIfDueSkipsWhileAnotherRunHoldsTheLock` : si une autre connexion tient le verrou, le passage rend `:busy` et ne supprime rien.
- `RunIfDueNeverThrows` : base coupée, ou purge injectée qui lève. La ligne `nettoyage impossible` est écrite, le Scheduler reste vivant et le passage suivant est programmé.

Portés de [`MessageRepositoryTest`](../../../api/tests/Integration/MessageRepositoryTest.php) (`DataCase`, horloge figée, CI), sur les requêtes du point 1 :
- `testDeleteReceivedBefore` : dates reçues avec des décalages horaires différents, plus anciens d'abord, paquets de 1, borne exclue ; pièces, contenus et destinataires partent par cascade ;
- `testPruneKeepsTheMostRecent` et `testPruneByBatches` : les `keep` plus récents par `id` restent, avec leurs pièces et destinataires ; paquets de 2 ; liste vide quand il n'y a rien à supprimer, et `keep` = 0 ne supprime rien ;
- `testStoredPaths` est **obsolète** : plus de chemin stocké.

Les cas de [`MaintenanceRoutesTest`](../../../api/tests/Http/MaintenanceRoutesTest.php) liés aux requêtes deviennent obsolètes. Leur intention est rejouée en [004-03](004-03-enregistrement-idempotent.md) sur la vraie route : une purge en échec ne fait pas échouer le relais ; Scheduler désactivé, une requête du relais ne supprime aucun mail trop ancien. Seule la purge `max_messages` après un mail `created` reste dans la requête (MSG-19).

Les deux tests de purge de [`HealthRoutesTest`](../../../api/tests/Http/HealthRoutesTest.php), annoncés ici par [004-05](004-05-ping-de-sante.md), sont adaptés :
- `testPingsOlderThan48HoursAreDeleted` : pings de 49 h et 47 h, un passage de maintenance, seul celui de 47 h reste ;
- `testPingRunsTheMaintenanceWithoutEverFailing` : un mail de 8 jours part au passage suivant sans requête du relais ; une purge qui lève donne `[maintenance] nettoyage impossible` dans le journal ; le ping n'appelle plus la maintenance et n'en dépend plus.

Les purges de [`HealthRepositoryTest`](../../../api/tests/Integration/HealthRepositoryTest.php) (`testLastBeforeAndPurge`) et de [`LoginThrottleTest`](../../../api/tests/Integration/LoginThrottleTest.php) (`testOldAttemptsArePurged`) sont portées : bornes de 48 h et 24 h, bannissement gardé, blocage expiré supprimé, blocage en cours gardé.

Nouveaux tests, hors bac à sable (`TEST_DB_SANDBOX=false mix test --only db_reel`, [001-06](001-06-socle-elixir-et-ci.md)) :
- deux `with_try_lock` simultanés (aide `concurrently/2`) : un seul passage ;
- `with_lock` attend la fin d'un passage automatique, puis passe ;
- un processus tué alors qu'il tient le verrou (`Process.exit(pid, :kill)`) le libère, et le passage suivant le prend : DBConnection devrait fermer la connexion d'un client mort (à vérifier) ;
- après un passage, `pg_locks` ne compte plus aucun verrou consultatif ;
- sessions : inactive depuis `lifetime` + 23 h, elle est gardée ; depuis `lifetime` + 25 h, elle est supprimée ;
- `API_MAX_MESSAGES=3` et 5 mails de même `created_at` : les deux plus petits `id` partent.

## Critères d'acceptation

- [ ] Les tests ci-dessus passent en CI, y compris ceux du verrou.
- [ ] En préproduction, une fois `amnesic_preprod` migrée ([3.7](003-07-commandes-de-release.md)), avec `API_MAX_AGE_DAYS=1`, des mails datés de deux jours, avec des pièces, disparaissent en moins de 16 min sans requête du relais, contenus compris. Ils sont créés par un script de recette joué par `psql` sur `amnesic_preprod` (contenus par `decode(…, 'hex')`) : la tâche `mix contract.seed` de [001-04](001-04-suite-de-contrat-executable.md) n'existe qu'en [004-01](004-01-authentification-du-relais.md). Une ligne `[maintenance] mails supprimés : …` est dans journald.
- [ ] La durée d'un paquet de 200 mails portant chacun une pièce de 8 Mio est mesurée en préproduction et notée au README.
- [ ] `grep` : `lib/amnesic_web/` n'appelle jamais `Amnesic.Maintenance`.
- [ ] Le README de `v2/api` décrit la rétention, ses variables, le nouveau résumé et la commande manuelle de [3.7](003-07-commandes-de-release.md).

## Points d'attention

- Pris hors de `Repo.checkout/2`, le verrou de session serait demandé sur une connexion et relâché sur une autre : il resterait tenu sans que personne le sache. Le test sur `pg_locks` le détecte.
- Un pooler en mode transaction (PgBouncer) casserait ce verrou. Aucun n'est prévu ([2.4](002-04-serveur-postgresql.md)).
- Les paquets restent courts, une transaction chacun, pour ne pas retarder l'upsert de [004-03](004-03-enregistrement-idempotent.md) ni l'écriture d'une pièce ([3.5](003-05-pieces-jointes-en-postgresql.md)), qui verrouillent la même ligne de mail.
- Les 7 jours sont comptés depuis `Amnesic.Clock` et non avec `now()` de PostgreSQL. Si l'heure de la machine dérive, les mails partent trop tôt ou trop tard : `chrony` est réglé en [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md).
- Un ping peut vivre jusqu'à 48 h et 15 min, sans effet sur la page Statut qui en montre 24 h ([005-09](005-09-page-statut.md)).
- Le résumé parle toujours de `max_messages`, alors que la variable s'appelle `API_MAX_MESSAGES`. Le texte est gardé tel quel, et le README fait le lien.
- Une base presque pleine ne se libère pas par la rétention seule : la place reste dans les fichiers de PostgreSQL. La sonde de [2.4](002-04-serveur-postgresql.md) alerte avant ; la parade est le budget, pas un `VACUUM FULL` pendant le service.
