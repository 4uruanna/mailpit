# Étape 4.5 — Ping de santé

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1 — Authentification du relais](004-01-authentification-du-relais.md), [4.2 — Validation et limites de taille](004-02-validation-et-limites-de-taille.md) (lecture bornée et profondeur) · **Taille** : S

## Objectif

`POST /v1/health` enregistre le ping du relais avec son libellé, puis répond `{"status":"ok","time":…}` avec l'heure de l'API, exacte à la milliseconde. Le relais Elixir s'en sert pour comparer son horloge ([D10](001-01-decisions-architecture.md)). La page Statut ([005-09](005-09-utilisateurs-et-page-statut.md)) regroupe les pings par relais : le libellé, sinon l'IP source.

La route accepte et stocke aussi trois champs facultatifs, que le relais Elixir envoie et que l'API PHP ignore : `postfix_pending`, `oldest_pending_s` et `spool_free_bytes` ([002-08](002-08-supervision-de-la-file.md)). C'est une extension compatible : un relais qui ne les envoie pas n'y voit aucune différence.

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
   6. champs, puis `422`.

   `%{}` et `[]` sont acceptés comme en PHP. Tout autre type donne le texte V1.
3. **`Amnesic.Health.PingPayload.parse(map)`**, fonction pure. Elle valide, dans cet ordre :
   - les trois champs V1, avec leurs bornes et leurs textes ;
   - puis les champs nouveaux, avec le même texte `« %s » doit être un entier de 0 à %d, ou null` :

   | Champ | Sens | Borne proposée |
   |---|---|---|
   | `postfix_pending` | mails dans la file de Postfix | 1 000 000 000 |
   | `oldest_pending_s` | âge du plus ancien mail en file, en secondes | 31 536 000 (un an) |
   | `spool_free_bytes` | place libre du spool du relais | 9 223 372 036 854 775 807 (`bigint`) |

   Les bornes sont fixées ici et reprises par [007-09](007-09-ping-de-sante.md). Un entier strict est exigé, ce qui refuse `1.0`, que Jason décode en flottant. Les autres champs sont ignorés.
4. **Migration** réversible qui ajoute à `health_pings` trois colonnes acceptant `NULL` : `postfix_pending bigint`, `oldest_pending_s integer` et `spool_free_bytes bigint`, si [3.4](003-04-schema-postgresql.md) ne les a pas déjà créées.
5. **`Amnesic.Health.record/1`** :
   - `received_at = Amnesic.Clock.now()`, la même valeur que celle qui sert à la réponse ;
   - `source_ip` vient de `conn.assigns.client_ip` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), coupée à 45 ;
   - le libellé vient de `AmnesicWeb.RelayLabel.from_conn/1` ([4.3](004-03-enregistrement-idempotent.md)) : `Relay-Label`, sinon `Mailpit-Label`, nettoyé, coupé à 255, vide → `nil`.
6. **`Amnesic.Health.since/1`** rend les pings avec les champs nouveaux, pour la page Statut ([005-09](005-09-utilisateurs-et-page-statut.md)). Chaque ping porte sa clé de relais, `coalesce(label, source_ip)` : un relais sans libellé est regroupé par son IP, comme dans `last_before_by_relay/1` de 5.9.
7. **Réponse** : `200 {"status":"ok","time": Amnesic.Time.api(received_at)}`. Les microsecondes sont tronquées, jamais arrondies ([3.4](003-04-schema-postgresql.md)).
8. **Pas de purge ni de maintenance dans la requête**. La purge des pings de plus de 48 h revient au GenServer de [3.6](003-06-retention-et-maintenance.md). Un ping ne peut donc plus échouer à cause d'elle.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `415`, `413` (sans `max_body_size`), `400`, `422` avec les textes V1 | Identiques | — |
| 7 niveaux imbriqués au plus (profondeur 8 de PHP) | Identique | — |
| `{}` et `[]` acceptés ; `null`, nombre et texte refusés | Identique | — |
| Entiers stricts et bornés, ou `null` | Identique | — |
| Champs inconnus ignorés | Identique, sauf les trois champs de supervision, validés et stockés | Extension compatible |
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
- `HealthRepositoryTest` : `testRecordAndRead` (écriture et `since/1`), `testLongLabelIsTruncated`. `testLastBeforeAndPurge` est partagé : la purge en [3.6](003-06-retention-et-maintenance.md), `lastBefore` en [5.9](005-09-utilisateurs-et-page-statut.md) (`last_before_by_relay/1`).

Nouveaux :
- **Profondeur** : 7 niveaux acceptés, 8 refusés (`400`).
- **Horloge** : avec l'horloge figée à `2026-01-02T03:04:05.678912Z`, la ligne stockée vaut cet instant et la réponse `"2026-01-02T03:04:05.678Z"`.
- **Champs nouveaux** : stockés quand ils sont présents, `NULL` quand ils sont absents. Une borne dépassée, un flottant ou un texte donnent `422` avec le texte attendu.
- **Libellés** : `Relay-Label` seul, `Mailpit-Label` seul, les deux, aucun.
- **Corps de 4096 et 4097 octets**, sans `Content-Length` : accepté, puis `413`.
- **Suite de contrat** : les cas `health` de `relay.md` passent contre Phoenix ([4.11](004-11-compatibilite-sdk-et-parite.md)), et un cas `extensions.md` couvre les champs nouveaux (Phoenix seulement).

## Critères d'acceptation

- [ ] Les textes et codes de `POST /v1/health` sont identiques à la V1 (suite de contrat verte).
- [ ] `time` est égal, à la milliseconde près, au `received_at` stocké.
- [ ] Les trois champs de supervision sont stockés et lus par `Amnesic.Health.since/1`, et leurs bornes sont écrites dans `v2/contract/extensions.md` ([001-03](001-03-specification-du-contrat-v1.md)).
- [ ] Le relais PHP de préproduction envoie ses pings toutes les 30 s sans aucun `4xx` ni `5xx` dans journald.

## Points d'attention

- Le ping arrive toutes les 30 s par relais. Pendant la bascule progressive ([008-02](008-02-bascule-progressive-par-domaine.md)), deux relais tournent en même temps : le libellé les distingue sur la page Statut, d'où l'importance de le stocker.
- Le relais Elixir avertit si son horloge s'écarte de plus d'une seconde de `time` ([D10](001-01-decisions-architecture.md)). Un `time` calculé avant l'écriture en base, ou arrondi, fausserait cette mesure de quelques millisecondes.
- Un ping refusé (`422`) est traité comme passager par le relais PHP, qui réessaie au ping suivant ([`relay/src/ApiClient.php`](../../../relay/src/ApiClient.php)). Une borne trop stricte sur un champ nouveau couperait la supervision sans bruit : les bornes doivent rester larges.
