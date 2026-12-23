# Étape 7.3 — File d'attente en PostgreSQL

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.2](007-02-serveur-lmtp.md) ; [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) (E3) ; [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) (bases `amnesic_relay` et `amnesic_relay_preprod`, rôles `*_owner` et `*_app`) · **Taille** : L

## Objectif

Chaque mail accepté est écrit dans la base du relais (`amnesic_relay`, ou `amnesic_relay_preprod` pour la préproduction) en une seule transaction validée, avant que la session LMTP réponde `250` ([D7](001-01-decisions-architecture.md)). La transaction écrit le brut, l'enveloppe, l'ID ([D9](001-01-decisions-architecture.md)), `Created` ([D10](001-01-decisions-architecture.md)) et l'état. Un mail relivré par Postfix ne crée pas de doublon. Une seule instance du relais écrit dans une base. La file refuse proprement quand elle est pleine (`452 4.3.1`) ou que PostgreSQL est indisponible (`451 4.3.0`). Pour le vérifier : après un `kill -9` de la BEAM, puis un arrêt brutal de PostgreSQL, pendant 1000 écritures, chaque mail acquitté est présent et complet (SHA-256 juste), et aucune ligne partielle n'existe.

## Existant V1

- **Mailpit est la file** : base SQLite `/data/mailpit.db` dans le volume `mailpit-data` ; sans lui, les mails disparaissent au redémarrage (Q-01). Rétention `MP_MAX_MESSAGES=4096` et `MP_MAX_AGE=7d`, alignée sur l'API (Q-02).
- **État d'un mail = tags Mailpit** : `relayed` après livraison, `relay-failed` après un refus définitif ; un mail sans ces tags est en attente (Q-03, R-TAG-01). Les compteurs du ping et de [`status.php`](../../../relay/bin/status.php) sont des recherches sur ces tags (Q-09, R-HB-05).
- **Nouveaux essais en mémoire seulement** : le tableau `retries` de [`Worker.php`](../../../relay/src/Worker.php) est perdu au redémarrage, et tous les mails en attente sont retentés aussitôt (R-RETRY-03).
- **ID** : celui de Mailpit, 22 caractères base62 aléatoires. Le relais et l'API exigent `^[A-Za-z0-9_-]{1,64}$` (R-WRK-09, `ID_PATTERN` de [`Message.php`](../../../api/src/Mailpit/Message.php)), car l'ID sert aussi de nom de dossier côté API.
- **`Created`** : instant de réception par Mailpit, en nanosecondes et dans le fuseau du conteneur. L'API le convertit en UTC à la microseconde. Elle s'en sert pour trier, pour `since` et `wait`, et pour la purge à 7 jours ([`MessageRepository.php`](../../../api/src/Persistence/MessageRepository.php)).
- **Ordre** : du plus ancien au plus récent (Q-04).

## Travail à réaliser

1. **Tables** (migrations Ecto de `v2/relay`, jouées par `amnesic-relay migrate` avec le rôle `*_owner`, [7.1](007-01-application-configuration-et-deploiement.md) ; noms proposés) :

   | Table | Colonnes |
   |---|---|
   | `relay_messages` | `id` (clé, contrôle du motif `^[A-Za-z0-9_-]{1,64}$`), `created_ms` (`bigint`, ms depuis l'époque Unix), `state` (`pending`, `relayed` ou `failed`, contrôle), `mail_from` et `rcpt_to` (`bytea` et `bytea[]`, octets exacts, ordre de réception), `xforward` (`jsonb` ou `NULL`), `raw_size`, `raw_sha256` (32 octets), `attempts`, `next_attempt_at`, `last_error`, `last_error_kind` (`api_indisponible` pour un échec `injoignable` ou `5xx`, sinon `autre`, noms proposés), `analysis_attempts` (lancements de l'analyse, [7.5](007-05-arbre-mime-pieces-et-apercu.md)), `api_seen`, `reason`, `failed_at`, `relayed_at`, `truncated` ([7.7](007-07-troncature.md)), analyse figée ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) |
   | `relay_raws` | `id` (clé, référence `relay_messages`, suppression en cascade), `raw` (`bytea`, le brut tel que reçu en LMTP après dé-bourrage) |
   | `relay_state` | une seule ligne : `last_created_ms`, dernier `Created` attribué |

   - le brut est dans une table à part, comme le contenu des pièces de l'API ([D24](001-01-decisions-architecture.md)) : compteurs, listes et `status` ne le lisent jamais ;
   - l'enveloppe est en `bytea` : une adresse mal encodée ne doit pas faire échouer l'insertion, donc bloquer le mail ;
   - index partiel `(created_ms, id)` des mails `pending`, index `(state, created_ms)` pour les compteurs, l'archive et la purge, index sur `raw_sha256` pour reconnaître une relivraison ;
   - stockage du brut : compression TOAST `lz4` ou `STORAGE EXTERNAL`, tranché par E3 (à vérifier) ; repli de E3 si la mémoire dépasse le budget : brut en blocs de 1 Mio dans une table `relay_raw_chunks`, même transaction.
2. **Module unique** `AmnesicRelay.Queue`, sur `AmnesicRelay.Repo` ([7.1](007-01-application-configuration-et-deploiement.md)). Lui seul écrit dans ces tables. Le worker et les commandes passent par son API :
   - `accepting?/0`, `commit/2` ([7.2](007-02-serveur-lmtp.md)) ;
   - `next_due/1`, `get/1`, `load_raw/1`, `start_analysis/1`, `freeze_analysis/2`, `mark_api_seen/1`, `record_attempt/3`, `reschedule_api_failures/0`, `mark_relayed/2`, `mark_failed/2`, `requeue/1` ([7.5](007-05-arbre-mime-pieces-et-apercu.md), [7.6](007-06-worker-et-client-api.md), [7.8](007-08-refus-archive-et-commandes.md)) ;
   - `counts/0`, `delete/1`.

   Après chaque `commit/2` réussi, le module réveille le worker ([7.6](007-06-worker-et-client-api.md)).
3. **Écriture d'un mail** :
   1. la session a reçu le corps en morceaux ; taille et `raw_sha256` sont calculés au fil de l'eau ([7.2](007-02-serveur-lmtp.md)) ;
   2. elle calcule l'empreinte D9 sur ces morceaux, sans les recopier : SHA-256 de longueur‖brut‖longueur‖rcpt1‖…, longueurs sur 8 octets gros-boutistes, destinataires triés par octets, casse gardée. L'ID vaut `Base.encode32(16 premiers octets, case: :lower, padding: false)`, soit 26 caractères dans `[a-z2-7]`, conformes au motif de l'API. Ces précisions de D9 sont à reporter dans 001-01 ;
   3. `commit/2` ouvre une transaction et force `SET LOCAL synchronous_commit = on`, quel que soit le réglage du rôle ;
   4. `UPDATE relay_state SET last_created_ms = greatest($horloge, last_created_ms + 1) RETURNING last_created_ms`. Le verrou de cette ligne ordonne les validations : deux mails validés en même temps ont des `Created` distincts et croissants ;
   5. si l'ID existe déjà, ou si une ligne a le même `raw_sha256` et un `rcpt_to` qui contient tous les destinataires reçus (`rcpt_to @> …`), quel que soit son état : `ROLLBACK` et `{:ok, <ID de cette ligne>, :doublon}`, sans rien écrire. Le second cas est une relivraison au seul destinataire resté sans réponse après une coupure : le brut est le même octet pour octet, `Received` de Postfix compris ([D9](001-01-decisions-architecture.md)) ;
   6. si les octets des mails `pending` et `failed`, plus ce mail, dépassent `RELAY_QUEUE_MAX_BYTES` : `ROLLBACK` et `{:error, :plein}` ;
   7. `INSERT` dans `relay_messages` (état `pending`, `attempts` à 0, prochain essai immédiat), puis dans `relay_raws`. Le brut n'est assemblé en un seul binaire qu'ici, sous le verrou de l'étape 4 : une seule copie à la fois ;
   8. `COMMIT`. Seul le retour du `COMMIT` donne `{:ok, id, :nouveau}`. La session répond alors `250`.

   `commit/2` et `load_raw/1` ont un `timeout:` explicite de 280 s, sous la garde de 300 s de [7.2](007-02-serveur-lmtp.md). Il couvre toute la transaction, attente du verrou de `relay_state` comprise. Le défaut d'Ecto, 15 s, couperait l'écriture d'un gros mail sur un disque chargé, et Postfix le relivrerait en boucle.

   Une BEAM tuée avant ce retour laisse soit une transaction annulée (rien n'est acquitté, Postfix relivre le même ID), soit une transaction validée (Postfix relivre, à tous les destinataires ou à une partie, et le doublon est reconnu). Un PostgreSQL arrêté brutalement garde tout `COMMIT` revenu (`synchronous_commit = on`) et perd entière toute transaction non revenue. Les deux tables sont écrites dans la même transaction : jamais de ligne partielle.
4. **Erreurs**, traduites par [7.2](007-02-serveur-lmtp.md) :
   - plafond atteint : `{:error, :plein}`, puis `452 4.3.1` ;
   - PostgreSQL sans place (SQLSTATE `53100`) : `{:error, :disque}`, puis `452 4.3.1`, avec `WARN base du relais : espace disque insuffisant` ;
   - connexion impossible ou perdue, verrou d'instance non tenu (point 7) : `{:error, :indisponible}`, puis `451 4.3.0` ;
   - toute autre erreur : `{:error, raison}`, puis `451 4.3.0`, avec un ERROR qui cite le code SQLSTATE.
5. **Transitions d'état**, chacune en une transaction :

   | Transition | Déclencheur |
   |---|---|
   | `pending` → `relayed` | API `complete: true` ([7.6](007-06-worker-et-client-api.md)) ; le mail reste en base : c'est l'archive ([7.8](007-08-refus-archive-et-commandes.md)) |
   | `pending` → `failed` | refus définitif, analyse impossible, brut corrompu ([7.5](007-05-arbre-mime-pieces-et-apercu.md), [7.6](007-06-worker-et-client-api.md)) |
   | `failed` → `pending` | `retry-failed` ([7.8](007-08-refus-archive-et-commandes.md)) |
   | `relayed` → `pending` | `resend <ID>` ([7.8](007-08-refus-archive-et-commandes.md)) |
   | `relayed` → supprimé | purge de l'archive ([7.8](007-08-refus-archive-et-commandes.md)) |
   | tout état → supprimé | `purge --force` ([7.8](007-08-refus-archive-et-commandes.md)) |

   Un arrêt brutal ramène au pire l'état précédent : un mail livré revient en attente, il est renvoyé et l'API répond doublon ; un mail refusé revient en attente et il est refusé de nouveau. Jamais de perte.
6. **Lecture** : `next_due/1` rend le mail `pending` au `(created_ms, id)` le plus petit dont le prochain essai est échu, par l'index partiel. Le démarrage ne lit aucun brut et ne reconstruit aucun index en mémoire. `raw_sha256` est vérifié avant chaque analyse ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) : un écart passe le mail en `failed` avec la raison `brut corrompu`.
7. **Une instance par base** : `AmnesicRelay.Queue.Lock` tient `pg_try_advisory_lock(<clé fixe du relais>)` sur une connexion à part, tant que le nœud vit ([D16](001-01-decisions-architecture.md)). Verrou déjà pris par un autre : `un autre relais utilise déjà cette base : arrêt`, code 1 ([7.1](007-01-application-configuration-et-deploiement.md)). Connexion perdue (PostgreSQL relancé) : plus aucune validation (`{:error, :indisponible}`) jusqu'à la reprise du verrou, essayée toutes les 5 s ; s'il est pris entre-temps, arrêt avec le même message.
8. **`Created`** ([D10](001-01-decisions-architecture.md)) : l'horloge vient de `System.os_time(:millisecond)`, injectable pour les tests, et non de `now()`, qui vaut le début de la transaction ([D5](001-01-decisions-architecture.md)). Si l'horloge recule, `Created` continue depuis le dernier, avec `WARN horloge en arrière de <n> ms : Created continue depuis le dernier`, au plus une fois par minute. `relay_state` survit à la purge de tous les mails. L'horloge de la machine est surveillée par `chrony` ([2.7](002-07-supervision-et-coupures.md)).
9. **Plafond en octets** ([D29](001-01-decisions-architecture.md)) :
   - `RELAY_QUEUE_MAX_BYTES` (nom proposé, défaut `5368709120`, 5 Gio, à dimensionner avec le budget disque de [2.4](002-04-serveur-postgresql.md)) compte `raw_size` des mails `pending` et `failed`. L'archive a son propre plafond ([7.8](007-08-refus-archive-et-commandes.md)) ;
   - `accepting?/0` lit la somme au plus toutes les 5 s, et aussitôt après chaque `commit/2` et chaque purge. Elle rend `:ok`, `:plein` ou `:indisponible` ;
   - la place restante sous le plafond est exposée par `counts/0` à `status` ([7.8](007-08-refus-archive-et-commandes.md)) et au ping ([7.9](007-09-ping-de-sante.md)).

## Comportements à préserver

| V1 | V2 | |
|---|---|---|
| Mails durables dans le volume `mailpit-data` (Q-01) | mails durables dans la base `amnesic_relay` | préservé |
| États par tags : en attente, `relayed`, `relay-failed` (Q-03) | colonne `state` : `pending`, `relayed`, `failed` | adapté |
| Plus ancien d'abord (Q-04) | `(created_ms, id)` croissant | préservé |
| Compteurs « en attente » et « refusés » (Q-09) | `counts/0` | préservé |
| Nouveaux essais en mémoire, retentés aussitôt au redémarrage (R-RETRY-03) | `attempts` et `next_attempt_at` en base ; l'usage au redémarrage est décidé en [7.6](007-06-worker-et-client-api.md) | adapté |
| ID Mailpit, base62 sur 22 caractères | base32 minuscule sur 26 caractères, motif de l'API respecté | écart EC-09 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| `Created` = réception par Mailpit | remise au relais, strictement croissant | écart EC-10 du registre |
| Arrêt sans perte, au pire un doublon (R-PROC-07) | `250` après le `COMMIT` ; doublon reconnu par l'ID, ou par l'empreinte du brut et les destinataires | préservé |
| Mailpit supprime les plus anciens, même en attente (Q-02) | file pleine : `452 4.3.1`, le mail attend dans la file de Postfix | changement volontaire, plus sûr |

## Tests

- **Portés de E3** ([1.2](001-02-essais-de-faisabilite.md)), étiquette `:systeme`, sur un PostgreSQL que le test peut arrêter :
  - `kill -9` de la BEAM pendant 1000 écritures, puis redémarrage : chaque mail acquitté est présent, SHA-256 du brut juste, aucune ligne de `relay_messages` sans son brut ;
  - `pg_ctl stop -m immediate` pendant 1000 écritures, puis relance : même contrôle ;
  - un mail de 50 Mo, puis 8 en même temps : durée de l'insertion, pic de mémoire de la BEAM et de PostgreSQL, lecture d'une plage de 8 Mio.
- **Outillage créé ici** dans `v2/relay/test/support/`, repris par [7.6](007-06-worker-et-client-api.md) à [7.10](007-10-tests-et-ci.md) : `TestClock` (horloge injectée du point 8) et `QueueFixtures` (mails prêts, dans chaque état).
- **Nouveaux** (ExUnit, base de test de [1.6](001-06-socle-elixir-et-ci.md), point 7) :
  - vecteurs de test de l'ID : brut et destinataires fixés, ID attendu écrit dans le test ; destinataires dans un autre ordre, même ID ; un destinataire de plus, autre ID ;
  - doublon : second `commit/2`, aucune ligne écrite, `Created` inchangé ; même brut pour une partie des destinataires, puis réponse avec l'ID existant ; même brut avec un destinataire de plus, nouveau mail ;
  - `Created` : horloge figée ou qui recule, valeurs strictement croissantes ; survie à un redémarrage et à la purge de tous les mails ;
  - 8 sessions qui valident en même temps (le maximum de [7.2](007-02-serveur-lmtp.md)) : aucun mail perdu, `Created` distincts ;
  - verrou de `relay_state` tenu 20 s par une autre connexion : `commit/2` attend, puis réussit ;
  - `synchronous_commit` à `off` pour le rôle : la transaction le remet à `on` (`SHOW` dans la transaction) ;
  - plafond : `{:error, :plein}`, puis écriture normale après une purge ;
  - PostgreSQL arrêté : `{:error, :indisponible}` en moins de 5 s, puis écriture normale à son retour ;
  - PostgreSQL sans place (données sur un petit tmpfs, `:systeme`) : `{:error, :disque}`, puis écriture normale une fois la place rendue ;
  - base indisponible au démarrage : la session LMTP répond `451 4.3.0`, puis accepte les mails au retour de la base ;
  - deux nœuds sur la même base, dont une vraie release (`:lent`) : le second s'arrête avec le message du point 7 et le code 1 ;
  - transitions, puis redémarrage : chaque état retrouvé ; enveloppe avec des octets non UTF-8 : insérée telle quelle.
- **Injection de pannes de bout en bout** (`kill -9` entre le `COMMIT` et `250`, PostgreSQL arrêté vu de Postfix) : [7.10](007-10-tests-et-ci.md).

## Critères d'acceptation

- [ ] Résultat de E3 consigné dans 001-01 (D7) : brut en un seul `bytea` ou en blocs, mode de stockage TOAST, mesures de durée et de mémoire.
- [ ] Les tests `kill -9` et arrêt brutal de PostgreSQL passent en local ; en CI, ils tournent dans le job `v2-relay-systeme`, créé en [7.10](007-10-tests-et-ci.md).
- [ ] Les vecteurs de test de l'ID sont versionnés et la règle complète de D9 est écrite dans 001-01.
- [ ] `commit/2` répond en moins de 50 ms (médiane) pour un mail de 100 Ko sur la machine.
- [ ] `next_due/1` passe par l'index partiel (`EXPLAIN`) et répond en moins de 10 ms avec 4096 mails archivés et 1000 en attente.
- [ ] Aucune fonction hors de `AmnesicRelay.Queue` n'écrit dans les tables de la file (revue et test d'architecture).

## Points d'attention

- **Mémoire** : Postgrex envoie le brut en un seul paramètre. Un mail de 50 Mo occupe donc la BEAM, puis PostgreSQL (TOAST, WAL), le temps de l'insertion. E3 mesure ce pic ; les sessions sont bornées en [7.2](007-02-serveur-lmtp.md). Le repli en blocs de 1 Mio change le schéma : il se décide avant la première release déployée.
- **Place disque** : un `DELETE` ne rend pas la place au système. Elle est réutilisée après le passage d'autovacuum ([2.4](002-04-serveur-postgresql.md)). Le budget disque de PostgreSQL couvre les plafonds de la file et de l'archive, plus cette marge.
- **Sauvegarde** ([D26](001-01-decisions-architecture.md)) : les bases `amnesic_relay*` n'entrent dans aucune sauvegarde de données. Seul leur schéma est recréé, par `amnesic-relay migrate`. Après une perte de la machine, les mails en attente sont perdus ; la documentation le dit ([9.6](009-06-documentation-de-la-reception.md)). Après une base recréée, le dernier `Created` repart de l'horloge : l'ordre reste juste si l'horloge l'est (`chrony`, [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) ; contrôle de [2.7](002-07-supervision-et-coupures.md)).
- 🔒 La base contient des mails complets, donc des données personnelles : seuls les rôles du relais y accèdent (`pg_hba.conf`, [2.4](002-04-serveur-postgresql.md)), aucune copie hors de la base, purge de [7.8](007-08-refus-archive-et-commandes.md).
- Écartés ([D7](001-01-decisions-architecture.md)) : un dossier de mails sur disque (l'utilisateur veut tout en base) ; l'écriture directe dans la base de l'API (le contrat `/v1` ne serait plus la couture entre relais et API).
