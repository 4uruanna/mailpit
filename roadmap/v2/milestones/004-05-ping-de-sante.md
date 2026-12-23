# Étape 4.5 — Ping de santé

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1 — Authentification du relais](004-01-authentification-du-relais.md), [4.2 — Validation et limites de taille](004-02-validation-et-limites-de-taille.md) (lecture bornée et profondeur) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour les essais en préproduction · **Taille** : S

## Objectif

`POST /v1/health` enregistre le ping du relais avec son libellé, puis répond `{"status":"ok","time":…}` avec l'heure de l'API, exacte à la milliseconde. Ce champ fait partie du contrat ; le relais Elixir ne s'en sert pas. La page Statut ([5.9](005-09-page-statut.md)) regroupe les pings par relais : le libellé, sinon l'IP source.

La route lit aussi trois champs facultatifs que le relais Elixir envoie : `postfix_pending`, `oldest_pending_s` et `queue_free_bytes` ([7.9](007-09-ping-de-sante.md), [8.8](008-08-supervision-de-la-file.md)). Elle les stocke quand ils sont valides. Aucune réponse ne change : pour l'API PHP comme pour Phoenix, ce sont des champs inconnus, et un champ inconnu n'a jamais d'effet sur la réponse ([D2](001-01-decisions-architecture.md), contrat sans extension).

## Existant V1

[`HealthAction.php`](../../../api/src/Action/HealthAction.php), derrière le filtre IP et le jeton du relais :
1. Content-Type différent de `application/json` : `415 {"error":"Content-Type application/json attendu"}`.
2. `Content-Length` non vide et supérieur à 4096 : `413 {"error":"corps de requête trop volumineux"}`, **sans** `max_body_size`. La lecture est bornée à 4097 octets, avec le même `413` au-delà.
3. `json_decode(…, true, 8)` échoue : `400 {"error":"JSON invalide"}`. Une profondeur de 8 accepte au plus 7 objets ou listes imbriqués (mesuré avec PHP 8.3).
4. Le corps doit être un objet. `{}` et `[]` sont acceptés. `null`, un nombre, un texte ou une liste non vide donnent `422 {"error":"objet JSON attendu : {\"latency_ms\": …, \"pending\": …, \"failed\": …}"}`.
5. Champs connus (`LIMITS`) :
   - bornes : `latency_ms` de 0 à 3 600 000, `pending` et `failed` de 0 à 1 000 000 000 ;
   - chaque valeur est absente, `null`, ou un entier strict (`is_int`, flottant refusé). Sinon : `422 {"error":"« latency_ms » doit être un entier de 0 à 3600000, ou null"}` ;
   - les autres champs sont ignorés (« relais plus récent que l'API »).
6. `$now` = horloge PHP en UTC. [`HealthRepository::record`](../../../api/src/Persistence/HealthRepository.php) enregistre `received_at`, les trois valeurs, `source_ip` (coupée à 45), et le libellé `Mailpit-Label` (vide → `NULL`, coupé à 255).
7. `purgeBefore(now − 48 h)`, puis `200 {"status":"ok","time":"2026-11-08T21:15:01.123Z"}` (format `Y-m-d\TH:i:s.v\Z`, millisecondes tronquées).

`GET /v1/health` donne `405`. Le ping déclenche aussi la maintenance (`MaintenanceMiddleware`).

Tests : [`HealthRoutesTest`](../../../api/tests/Http/HealthRoutesTest.php) et [`HealthRepositoryTest`](../../../api/tests/Integration/HealthRepositoryTest.php) (`testRecordAndRead`, `testLastBeforeAndPurge`, `testLongLabelIsTruncated`).

## Travail à réaliser

1. **Route** `post "/health"` dans le pipeline `:relay` ([4.1](004-01-authentification-du-relais.md)), vers `AmnesicWeb.Relay.HealthController.create/2`. `GET /v1/health` reste en `405` + `Allow: POST` ([3.1](003-01-projet-configuration-et-journal.md)).
2. **Ordre** :
   1. `415` ;
   2. `Content-Length` supérieur à 4096, puis `413` sans `max_body_size` ;
   3. `AmnesicWeb.BoundedBody.read(conn, 4096)` ([4.2](004-02-validation-et-limites-de-taille.md)), puis `413` ;
   4. `Amnesic.Json.depth_ok?(corps, 7)` et `Jason.decode/1`, puis `400` ;
   5. objet, puis `422` ;
   6. champs V1, puis `422`.

   `%{}` et `[]` sont acceptés comme en PHP. Tout autre type donne le texte V1.
3. **`Amnesic.Health.PingPayload.parse(map)`**, fonction pure :
   - les trois champs V1, avec leurs bornes et leurs textes, dans l'ordre V1 : seule cette validation peut rendre `422` ;
   - puis les champs de supervision, lus seulement s'ils sont des entiers stricts dans leurs bornes. Sinon ils valent `nil`, et la ligne nouvelle `[health] champ « %s » ignoré : entier de 0 à %d attendu` est écrite, au plus une fois par minute et par champ ;

   | Champ | Sens | Borne proposée |
   |---|---|---|
   | `postfix_pending` | mails dans la file de Postfix pour le transport du relais | 1 000 000 000 |
   | `oldest_pending_s` | âge du plus ancien mail en attente, file du relais et file de Postfix confondues, en secondes | 31 536 000 (un an) |
   | `queue_free_bytes` | place restante sous le plafond de la file du relais en PostgreSQL (`RELAY_QUEUE_MAX_BYTES` moins les octets en file, [7.3](007-03-file-d-attente-postgresql.md)) ; nom proposé | 9 223 372 036 854 775 807 (`bigint`) |

   Les noms et les bornes sont fixés ici et repris par [7.9](007-09-ping-de-sante.md). Un entier strict est exigé, ce qui écarte `1.0`, que Jason décode en flottant. Les autres champs sont ignorés, sans ligne de journal.
4. **Migration** réversible qui ajoute à `health_pings` trois colonnes acceptant `NULL` : `postfix_pending bigint`, `oldest_pending_s integer` et `queue_free_bytes bigint`, si [3.4](003-04-schema-postgresql.md) ne les a pas déjà créées.
5. **`Amnesic.Health.record/1`** :
   - `received_at = Amnesic.Clock.now()`, la même valeur que celle qui sert à la réponse ;
   - `source_ip` vient de `conn.assigns.client_ip` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), coupée à 45 : c'est l'adresse du relais sur son réseau Podman ([4.1](004-01-authentification-du-relais.md)) ;
   - le libellé vient de `AmnesicWeb.RelayLabel.from_conn/1` ([4.3](004-03-enregistrement-idempotent.md)) : `Relay-Label`, sinon `Mailpit-Label`, nettoyé, coupé à 255, vide → `nil`.
6. **`Amnesic.Health.since/1`** rend les pings avec les champs de supervision, pour la page Statut ([5.9](005-09-page-statut.md)). Chaque ping porte sa clé de relais, `coalesce(label, source_ip)` : un relais sans libellé est regroupé par son IP, comme dans `last_before_by_relay/1` de 5.9.
7. **Réponse** : `200 {"status":"ok","time": Amnesic.Time.api(received_at)}`. Les microsecondes sont tronquées, jamais arrondies ([3.4](003-04-schema-postgresql.md)).
8. **Pas de purge ni de maintenance dans la requête**. La purge des pings de plus de 48 h revient au GenServer de [3.6](003-06-retention-et-maintenance.md). Un ping ne peut donc plus échouer à cause d'elle.
9. **Spécification** : `relay.md` de [1.3](001-03-specification-du-contrat-v1.md) garde le ping de la V1 tel quel. Les trois champs, leur sens et leurs bornes sont décrits dans le README de `v2/api`, comme une donnée d'exploitation lue par la page Statut, et dans celui de `v2/relay` ([7.9](007-09-ping-de-sante.md)).

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `415`, `413` (sans `max_body_size`), `400`, `422` avec les textes V1 | Identiques | — |
| 7 niveaux imbriqués au plus (profondeur 8 de PHP) | Identique | — |
| `{}` et `[]` acceptés ; `null`, nombre et texte refusés | Identique | — |
| Entiers stricts et bornés, ou `null`, pour les trois champs V1 | Identique | — |
| Champs inconnus ignorés, sans effet sur la réponse | Identique ; les trois champs de supervision sont stockés s'ils sont valides, ignorés sinon | — (aucune réponse ne change) |
| `time` en UTC, `.mmmZ`, à l'heure de l'API | Identique (`Amnesic.Time.api/1`) | — |
| Libellé `Mailpit-Label` | `Relay-Label` ou `Mailpit-Label` | Oui (EC-08, [D18](001-01-decisions-architecture.md)) |
| `source_ip` coupée à 45, libellé coupé à 255 | Identique | — |
| Purge de 48 h et maintenance à chaque ping | Faites par la maintenance de [3.6](003-06-retention-et-maintenance.md) | Exploitation (README) ([D16](001-01-decisions-architecture.md)) |
| `GET /v1/health` → `405` | Identique | — |

## Tests

Portés de la V1 (CI de `v2/api`) :
- `HealthRoutesTest` :
  - `testPingIsRecorded` ;
  - `testNullAndMissingFields` ;
  - `testOnlyTheRelay` (IP et jeton, [4.1](004-01-authentification-du-relais.md)) ;
  - `testInvalidPing`, dont la table comprend 9 niveaux → `400` ;
  - `testWrongContentTypeAndTooLarge`.

  `testPingsOlderThan48HoursAreDeleted` et `testPingRunsTheMaintenanceWithoutEverFailing` sont écrits en [3.6](003-06-retention-et-maintenance.md), adaptés au processus de fond : la purge a lieu à un passage de maintenance, et le ping n'appelle plus la maintenance.
- `HealthRepositoryTest` : `testRecordAndRead` (écriture et `since/1`), `testLongLabelIsTruncated`. `testLastBeforeAndPurge` est partagé : la purge en [3.6](003-06-retention-et-maintenance.md), `lastBefore` en [5.9](005-09-page-statut.md) (`last_before_by_relay/1`).

Nouveaux :
- **Profondeur** : 7 niveaux acceptés, 8 refusés (`400`).
- **Horloge** : avec l'horloge figée à `2026-01-02T03:04:05.678912Z`, la ligne stockée vaut cet instant et la réponse `"2026-01-02T03:04:05.678Z"`.
- **Champs de supervision** : stockés quand ils sont valides, `NULL` quand ils sont absents. Une borne dépassée, un flottant ou un texte donnent `200`, la colonne à `NULL` et une seule ligne `[health]` par minute.
- **Même réponse que la V1** : une table de corps avec des champs de supervision valides, invalides et inconnus reçoit exactement le code et le corps (au `time` près) que l'API PHP rend dans `contract-v1`.
- **Libellés** : `Relay-Label` seul, `Mailpit-Label` seul, les deux, aucun.
- **Corps de 4096 et 4097 octets**, sans `Content-Length` : accepté, puis `413`.
- **Suite de contrat** : les cas `health` de `relay.md` (`relay/health.test.ts`) passent contre Phoenix et entrent dans la liste de `contract-phoenix` ([4.1](004-01-authentification-du-relais.md), point 12) ; un cas « champs inconnus » y envoie les trois champs de supervision, avec la même attente contre PHP et contre Phoenix.

## Critères d'acceptation

- [ ] Les textes et codes de `POST /v1/health` sont identiques à la V1 (suite de contrat verte), champs de supervision compris.
- [ ] `time` est égal, à la milliseconde près, au `received_at` stocké.
- [ ] Les trois champs de supervision sont stockés et lus par `Amnesic.Health.since/1`, et leurs noms et bornes sont écrits dans les README de `v2/api` et de `v2/relay`.
- [ ] Le relais PHP de préproduction envoie ses pings toutes les 30 s sans aucun `4xx` ni `5xx` dans journald.

## Points d'attention

- Le ping arrive toutes les 30 s par relais. Pendant la vidange de [9.4](009-04-observation-et-vidange.md), le relais PHP et le relais Elixir pingent tous deux la même API : le libellé les distingue sur la page Statut (EC-27), d'où l'importance de le stocker.
- `time` est le `received_at` stocké, tronqué à la milliseconde : une seconde lecture de l'horloge, ou un arrondi, ferait échouer le critère ci-dessus.
- Un ping refusé (`422`) est traité comme passager par le relais PHP, qui réessaie au ping suivant ([`relay/src/ApiClient.php`](../../../relay/src/ApiClient.php)). Les champs de supervision ne peuvent pas faire refuser un ping : une valeur hors bornes ne coupe que l'affichage de ce champ, et la ligne `[health]` le signale.
- `queue_free_bytes` remplace la place libre d'un disque de la première version : la file du relais est en PostgreSQL ([D7](001-01-decisions-architecture.md)), bornée par son plafond en octets ([D29](001-01-decisions-architecture.md)). La place libre du disque de PostgreSQL est suivie par `amnesic-db-check` ([2.4](002-04-serveur-postgresql.md)), pas par le ping.
