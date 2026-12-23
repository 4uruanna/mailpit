# Étape 4.7 — Limite de requêtes

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.6 — Jetons et portée](004-06-jetons-et-portee.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.1 — Projet, configuration et journal](003-01-projet-configuration-et-journal.md) · **Taille** : M

## Objectif

Chaque jeton de liste `mpt_…` a, comme en V1, un seau de `API_TOKEN_RATE_LIMIT` requêtes (120 par défaut). Les seaux de tous les jetons sont remplis ensemble toutes les 120 s. Seau vide : `429`, `Retry-After` de 1 à 120 et le texte V1 exact. Seaux et heure de la dernière recharge sont en PostgreSQL ([D15](001-01-decisions-architecture.md)), mis à jour de façon atomique, avec l'heure de l'application passée en paramètre. Les tests V1 du seau passent avec les mêmes valeurs, et des requêtes simultanées ne prennent jamais la même unité.

## Existant V1

- **Ordre des contrôles** ([`ApiTokenMiddleware.php`](../../../api/src/Middleware/ApiTokenMiddleware.php), AUTH-10) : lecture du Bearer → jeton du relais (IP) → `authenticate` (`401`) → `take` (`429`) → portée → action. Le `401` passe avant le `429`, et le `429` avant toute validation : une requête qui finira en `400`, `403` ou `404` prend quand même une unité.
- **Seau** ([`TokenRepository::take()`](../../../api/src/Persistence/TokenRepository.php), RATE-01 à RATE-10, DAT-TOK-03) :
  - colonne `rate_remaining`, `NULL` = seau plein ;
  - prise en un seul `UPDATE … SET rate_remaining = LEAST(L, COALESCE(rate_remaining, L)) - 1 WHERE id = ? AND LEAST(…) >= 1`. Grâce à `LEAST`, une limite abaissée vaut tout de suite pour un seau entamé ;
  - refus : rien n'est pris. `Retry-After` = secondes jusqu'à la prochaine recharge, arrondi au-dessus, borné à [1, 120] ;
  - jeton inconnu, ou supprimé entre `authenticate` et `take` : requête permise (le `401` viendra à la suivante) ;
  - `rate_limit = 0` : tout est permis et **rien n'est écrit**, ni seau ni ligne de recharge.
- **Recharge** (`refillIfDue()`, RATE-02, RATE-03, RATE-06, RATE-07, DAT-TOK-04) :
  - une ligne unique, `mailpit_token_refill` (`id = 1`) ;
  - si `|maintenant − refilled_at| ≥ 120 s`, y compris une recharge « dans le futur », la première requête de **n'importe quel** jeton avance `refilled_at`, sous transaction, et remet tous les seaux à `NULL` ;
  - la condition est revérifiée sous verrou (`INSERT … ON DUPLICATE KEY UPDATE refilled_at = IF(dû, …)`) : une seule recharge par période ;
  - rien ne se reporte : 120, pas 190 ;
  - la période repart de la première requête qui suit une pause ;
  - aucune tâche planifiée. L'heure est `NOW(6)` de MySQL ; les tests la fixent (`take($id, $at)`).
- **Réponse** (RATE-04) : `429 {"error":"trop de requêtes : 120 toutes les 2 minutes au plus pour un jeton, réessayez dans 45 s"}` et `Retry-After: 45`. Le texte reprend la limite de l'instance ; « 2 minutes » vient de `REFILL_PERIOD / 60`.
- **Journal** : `[api-auth] jeton n° 12 limité (120 requêtes toutes les 2 minutes) : GET /v1/messages`. Le chemin n'a pas de chaîne de requête, et la valeur du jeton n'est jamais écrite.
- **Autres règles** (RATE-01, RATE-10) : le jeton du relais n'est jamais limité ; chaque jeton a son seau ; une attente `wait=60` ne compte qu'une requête.
- **Configuration** (RATE-08) : `tokens.rate_limit`, défaut 120, entier ≥ 0 ; sinon `500` de configuration. Période fixe : `REFILL_PERIOD = 120`.
- **Documentation** :
  - [README, « Limite de requêtes »](../../../api/README.md#limite-de-requêtes--120-par-jeton-toutes-les-2-minutes) ;
  - chapitres du Dashboard [`docs-jetons.php`](../../../api/templates/docs-jetons.php), [`docs-api.php`](../../../api/templates/docs-api.php) et [`docs-attendre.php`](../../../api/templates/docs-attendre.php). Ils affichent la valeur de l'instance, avec un texte à part quand elle vaut `0` (RATE-11).
- **SDK** ([`http.ts`](../../../sdk/src/http.ts), SDK-06) : il relance un `429` en respectant `Retry-After`, plafonné à 120 s. Il n'a pas de classe d'erreur dédiée au `429`.
- **Tests** :
  - 8 tests du seau dans [`TokenRepositoryTest.php`](../../../api/tests/Integration/TokenRepositoryTest.php), de `testEachTokenHas120RequestsUntilTheNextRefill` à `testUnknownTokenIsNotLimited`. Les 13 autres sont portés en [4.6](004-06-jetons-et-portee.md) (7), [5.6](005-06-organisations-domaines-et-membres.md) (2) et [5.8](005-08-jetons-de-liste.md) (4), selon la table de 4.6 ;
  - 2 tests HTTP dans [`DeveloperRoutesTest.php`](../../../api/tests/Http/DeveloperRoutesTest.php) : `testEachListTokenIsLimitedTo120RequestsEvery2Minutes` (5 routes et `wait`) et `testRateLimitIsConfigurable`.

## Travail à réaliser

1. **Schéma** : vérifier les tables de [3.4](003-04-schema-postgresql.md), sans valeur par défaut d'horodatage :
   - `tokens.rate_remaining integer NULL CHECK (rate_remaining >= 0)` ;
   - `token_refill (id smallint PRIMARY KEY CHECK (id = 1), refilled_at timestamptz NOT NULL)`.
2. **`Amnesic.Tokens.RateLimit`**, avec l'heure toujours en paramètre :
   - `take(token_id, limit, now)`, qui rend `:ok` ou `{:retry_after, n}` avec `n` entre 1 et 120. Avec `limit == 0`, elle rend `:ok` sans aucune requête ;
   - `refill_if_due(now)` :
     1. lire `SELECT refilled_at FROM token_refill WHERE id = 1`. Si `now − 120 s < refilled_at < now + 120 s`, la recharge n'est pas due : fin ;
     2. sinon, dans `Repo.transaction`, réserver la recharge :
        ```sql
        INSERT INTO token_refill (id, refilled_at) VALUES (1, $1)
        ON CONFLICT (id) DO UPDATE SET refilled_at = EXCLUDED.refilled_at
          WHERE token_refill.refilled_at <= EXCLUDED.refilled_at - interval '120 seconds'
             OR token_refill.refilled_at >= EXCLUDED.refilled_at + interval '120 seconds'
        RETURNING id
        ```
     3. si une ligne est rendue, c'est à cette requête de recharger : `UPDATE tokens SET rate_remaining = NULL WHERE rate_remaining IS NOT NULL`. Sinon, une autre requête l'a fait.

     En `READ COMMITTED`, une requête concurrente attend le verrou de la ligne, puis réévalue la condition `WHERE` sur la version validée (à vérifier par le test de concurrence). C'est l'équivalent du « revérifié sous verrou » de la V1 ;
   - prise :
     ```sql
     UPDATE tokens SET rate_remaining = LEAST($2, COALESCE(rate_remaining, $2)) - 1
     WHERE id = $1 AND LEAST($2, COALESCE(rate_remaining, $2)) >= 1
     ```
     Une ligne touchée → `:ok`. PostgreSQL compte les lignes trouvées et non les lignes changées ; ici, toute ligne trouvée est changée ;
   - refus :
     1. lire `SELECT r.refilled_at FROM tokens t LEFT JOIN token_refill r ON r.id = 1 WHERE t.id = $1` ;
     2. si aucune ligne n'est rendue, le jeton a été supprimé : `:ok` ;
     3. sinon, `reste_µs = 120 000 000 − DateTime.diff(now, refilled_at, :microsecond)`, puis `Retry-After = min(120, max(1, ⌈reste_µs / 10⁶⌉))`, en entiers et sans flottant.
   - Ces requêtes sont écrites en SQL brut (`Repo.query!/2`) : l'option `on_conflict` d'Ecto exprime mal une clause `WHERE` qui ne rend parfois aucune ligne (à vérifier). On n'utilise jamais `now()` ni `CURRENT_TIMESTAMP` : l'heure vient de `Amnesic.Clock.now/0` ([3.4](003-04-schema-postgresql.md)). Avec un seul nœud ([D24](001-01-decisions-architecture.md)), il n'y a qu'une horloge.
3. **Valeurs et texte**, dans ce module :
   - `period_seconds/0` vaut 120, sans réglage, comme `REFILL_PERIOD` ;
   - `limit/0` lit `API_TOKEN_RATE_LIMIT` ([3.1](003-01-projet-configuration-et-journal.md)) ;
   - `message(limit, retry_after)` produit le texte V1, avec « 2 minutes » calculé à partir de la période.

   C'est la seule source du texte : `errors.json` ([1.3](001-03-specification-du-contrat-v1.md)) le contrôle, et la documentation intégrée ([5.10](005-10-documentation-integree.md)) s'en sert pour son exemple de `429`, avec un texte à part quand la limite vaut `0`.
4. **Crochet de [4.6](004-06-jetons-et-portee.md)** : la fonction `Amnesic.Tokens.take/2`, qui laissait tout passer, appelle maintenant `RateLimit.take(id, limit(), Amnesic.Clock.now())`. Le plug `ApiAuth` l'appelle entre l'authentification et le calcul de `api_scope`. Le jeton du relais n'y passe jamais. En cas de `{:retry_after, n}`, `ApiAuth` :
   - pose `retry-after` (entier en texte) ;
   - répond `429` avec `{"error": message(limit, n)}`, par `AmnesicWeb.Json.send/3`, puis `halt` ;
   - écrit `[api-auth] jeton n° <id> limité (<limite> requêtes toutes les 2 minutes) : <MÉTHODE> <chemin>`, ligne ajoutée au catalogue `Amnesic.Log`. Le chemin est `request_path`, avec `base_path` mais sans la chaîne de requête (`?address=` contient des adresses).

   Le plug passe une seule fois par requête : un `wait=60` compte donc pour une, et un `400` ou un `403` rendu plus tard par l'action a déjà pris son unité.
5. **Base indisponible** : l'exception remonte et donne `500 {"message":"500 Internal Server Error"}`, comme en V1. On n'ouvre jamais la limite sur une erreur.
6. **Registre** de [1.3](001-03-specification-du-contrat-v1.md) : étendre EC-11 (horloge de l'application) aux seaux et à `token_refill`. Aucune valeur observable ne change : pas de nouvelle entrée.
7. **Documentation** ([6.6](006-06-documentation-de-l-api-phoenix.md)) : reprendre le paragraphe V1 dans le README de `v2/api`, sans `config.php` ni « processus PHP ». Il cite `API_TOKEN_RATE_LIMIT`, `tokens.rate_remaining` et `token_refill`, et donne la requête de déblocage d'urgence (`UPDATE tokens SET rate_remaining = NULL WHERE rate_remaining IS NOT NULL`).

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| Seau de 120 par jeton, réglable, `0` = sans limite et sans écriture (RATE-01, RATE-08) | Identique (`API_TOKEN_RATE_LIMIT`) | — |
| Recharge commune toutes les 120 s, sans report, période relancée après une pause (RATE-02, RATE-03) | Identique (`token_refill`) | — |
| Recharge « dans le futur » de 120 s ou plus : on recharge ; `Retry-After` ≤ 120 (RATE-07) | Identique | — |
| Prise atomique ; limite abaissée appliquée tout de suite (RATE-05) | Même `UPDATE … LEAST` | — |
| Une seule recharge par période, vérifiée sous verrou (RATE-06) | `ON CONFLICT … WHERE … RETURNING` | Mécanisme seulement |
| `429` sans effet, rien de pris, texte exact, `Retry-After` de 1 à 120 arrondi au-dessus (RATE-04) | Identique | — |
| Ordre `401` → `429` → validation ; une requête invalide consomme (AUTH-10) | Identique | — |
| Relais jamais limité, un seau par jeton, `wait` compté une fois (RATE-10) | Identique | — |
| Jeton inconnu ou supprimé entre-temps : permis (RATE-09) | Identique | — |
| Heure de MySQL (RATE-07) | Heure de l'application, en UTC | Non visible (EC-11 étendu) |
| Configuration invalide → `500` à chaque requête | La release ne démarre pas ([3.1](003-01-projet-configuration-et-journal.md)) | Oui (EC-18) |

## Tests

- **Portés de `TokenRepositoryTest`** : tests `RealDbCase` (`:db_reel`), avec l'heure passée en paramètre comme `self::at('10:00:00')`. Les 8 tests du seau gardent leurs valeurs :
  - `testEachTokenHas120RequestsUntilTheNextRefill` : 120 requêtes puis refus, `Retry-After` de 120, puis 30, puis 1 à 10:01:59.5 ; les refus ne prennent rien ; recharge à 10:02 ;
  - `testAllBucketsAreRefilledTogether` : recharge commune (`[nil, nil, 119]`), pas de report (120 et non 190), une seule recharge par période ;
  - `testPeriodRestartsAtTheFirstRequestAfterAPause` (11:00:00.5) et `testClockGoingBackwardsDoesNotBlockTheRefills` (09:59 → 120, 09:58 → recharge) ;
  - `testTakeUsesTheMysqlClockByDefault` devient « heure de l'application par défaut » : `Amnesic.Clock` système, `Retry-After` entre 115 et 120 ;
  - `testConfiguredLimit` : limite 10 (`Retry-After` 60) ; limite abaissée sur un seau entamé (100 restantes → 10) ;
  - `testZeroDisablesTheLimit` : 500 requêtes permises, rien d'écrit dans `tokens.rate_remaining` ni dans `token_refill` ;
  - `testUnknownTokenIsNotLimited` : jeton 999 permis.
- **Portés de `DeveloperRoutesTest`** (tests de contrôleur, `Amnesic.Clock` figée) :
  - `testEachListTokenIsLimitedTo120RequestsEvery2Minutes` : les 5 routes et `wait=5` reçoivent `429`, `Retry-After: 45` et le texte exact ; le mail `a1` n'est pas supprimé ; le seau reste à 0 ; l'autre jeton passe à 119 ; le relais reçoit `200` ; `mpt_inconnu` reçoit `401` ; la recharge remplit les deux seaux ;
  - `testRateLimitIsConfigurable` : limite 6, puis 0.
- **Nouveaux** :
  - concurrence (`:db_reel`) : 50 tâches simultanées sur un seau de 5 → exactement 5 `:ok`. 20 tâches au moment où la recharge est due → une seule ligne `RETURNING`, `refilled_at` écrit une fois, et aucune tâche ne reçoit un `Retry-After` de 120 alors que le seau est rempli ;
  - propriété (StreamData) : pour tout écart entre `now` et `refilled_at` (de −1 h à +1 h, à la µs), `Retry-After` est entre 1 et 120 et égal à la formule V1 ;
  - ordre : seau vide et jeton inconnu → `401` ; seau vide et paramètre invalide (`?limit=0`) → `429`, pas `400` ; seau à 1 et `?limit=0` → `400`, puis `429` à la requête suivante ;
  - `wait=1` avec un seau à 2 → seau à 1 après la réponse ;
  - journal : la ligne « limité » contient le numéro du jeton et le chemin, mais ni `mpt_` ni `?address=` (capture du Logger).
- **Suite de contrat** ([1.4](001-04-suite-de-contrat-executable.md)) : `developer/rate-limit.test.ts` (limite de 120 de `test-config.json`, seau du jeton dédié vidé par 121 requêtes, `Retry-After` dans [1, 120], jamais une valeur exacte) et `rate-limit.slow.test.ts` (vraie recharge de 120 s). Une requête permise ne répond `200` qu'avec les routes de [4.8](004-08-routes-developpeurs.md) : c'est 4.8 qui ajoute le premier à la liste de `contract-phoenix` ([4.1](004-01-authentification-du-relais.md), point 12). Le second tourne en [4.11](004-11-compatibilite-sdk-et-parite.md), où le SDK rejoue aussi un `429`.

## Critères d'acceptation

- [ ] Les 8 tests du seau et les 2 tests HTTP portés sont verts, avec les valeurs de la V1.
- [ ] Test de concurrence vert : jamais plus de `limit` requêtes permises entre deux recharges, une seule recharge par période.
- [ ] Contrôle CI (`grep`) : aucun `now()`, `CURRENT_TIMESTAMP` ni `clock_timestamp()` dans `lib/amnesic/tokens`.
- [ ] Avec `API_TOKEN_RATE_LIMIT=0`, aucune requête sur `tokens.rate_remaining` ni sur `token_refill` (compteur de requêtes Ecto en test).
- [ ] Texte du `429` identique au gabarit de `errors.json` (`developer/rate-limit.test.ts` vert contre Phoenix en [4.8](004-08-routes-developpeurs.md)).
- [ ] EC-11 du registre de 1.3 mentionne les seaux et `token_refill`.

## Points d'attention

- **Coût** : deux requêtes par appel développeur (lecture de `refilled_at`, puis prise). C'est le prix de [D15](001-01-decisions-architecture.md) : aucun compteur perdu au redémarrage. À mesurer en préproduction ([4.11](004-11-compatibilite-sdk-et-parite.md)). Garder `refilled_at` en mémoire (ETS) serait une optimisation, pas une exigence.
- **Recharge** : l'`UPDATE` de recharge verrouille un instant toutes les lignes de `tokens` entamées, au plus une fois toutes les 2 minutes. Une prise concurrente attend la fin de la recharge, puis trouve le seau plein.
- **Horloge** : PostgreSQL tourne sur la même machine que l'API ([D4](001-01-decisions-architecture.md)), mais seule l'heure de l'application compte, jamais `now()`. Une horloge juste reste exigée : `chrony`, en UTC ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)).
- **Reprise** ([6.2](006-02-reprise-des-donnees.md)) : la valeur importée de `rate_remaining` est sans importance. Avec `token_refill` vide, la première requête recharge tous les seaux.
- **Contournement** : recréer un jeton donne un seau plein, comme en V1 ([5.8](005-08-jetons-de-liste.md)).
- **Lecture depuis la fin** : avec un filtre et plus de 25 mails, une vérification de `waitForMessage` coûte 1 + ⌈total/25⌉ requêtes et peut atteindre la limite (inventaire 02, question 17). Le risque est inchangé : la V2.0 n'ajoute pas de `sort=asc` à l'API.
