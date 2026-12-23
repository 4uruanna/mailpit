# Étape 1.4 — Suite de contrat exécutable

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : [1.3 — Spécification du contrat V1](001-03-specification-du-contrat-v1.md) ; [1.6 — Socle Elixir et CI](001-06-socle-elixir-et-ci.md) pour le job CI · **Taille** : L

## Objectif

Une suite boîte noire en TypeScript et Vitest, dans `v2/contract/suite/`, prend une URL et un adaptateur d'amorçage, et passe à 100 % contre l'API PHP dans un job CI. La même suite servira contre l'API Phoenix (dès [004-01](004-01-authentification-du-relais.md), à 100 % en [004-11](004-11-compatibilite-sdk-et-parite.md)), contre la préproduction de la machine (`api-preprod.mondomaine.fr`) et contre la production à travers le proxy (critère de sortie du [jalon 6](006-bascule-de-l-api.md), contrôle de [9.3](009-03-bascule-de-production.md)).

## Existant V1

- Tests PHPUnit en mémoire, sans réseau ([AppTestCase.php](../../../api/tests/Support/AppTestCase.php)) : HTTPS par défaut, hôte `api.test`, `RELAY_IP = 203.0.113.10`, `OTHER_IP = 198.51.100.7`, jeton du relais de test, `MAX_BODY_SIZE` 64 Kio, `MAX_PART_SIZE` 1024 ; base MySQL par `TEST_DB_*` ([DatabaseTestCase.php](../../../api/tests/Support/DatabaseTestCase.php)) ; horloge simulée pour `wait` ([FakeWaitClock.php](../../../api/tests/Support/FakeWaitClock.php)).
- Le relais lance déjà un `php -S` avec une fausse API ([PhpServer.php](../../../relay/tests/Support/PhpServer.php), [api-router.php](../../../relay/tests/Fixtures/api-router.php)) : modèle à reprendre.
- SDK : Vitest sur Node 22 et 24, fausse API incomplète ([fake-api.ts](../../../sdk/tests/support/fake-api.ts) : pas de `429`, pas de `400` sur un motif, analyseurs simplifiés).
- CI ([tests.yml](../../../.github/workflows/tests.yml)) : jobs `api` (PHP 8.5, service `mysql:8.4`, `phpunit --fail-on-skipped`), `relay`, `sdk` ; à chaque push et pull request ; `permissions: contents: read`. Aucun job ne lance l'API en HTTP.
- Comptes, listes et jetons ne se créent que par le Dashboard (champ CSRF `_csrf`) ou en SQL. [schema.sql](../../../api/sql/schema.sql) contient déjà toutes les migrations.
- `php -S` ne lit pas les `.htaccess` ; le README conseille `force_https => false` en local ([api/README.md](../../../api/README.md)) : ici, on garde `true` derrière le proxy simulé.

## Travail à réaliser

1. Créer `v2/contract/suite/` : `package.json` (Vitest, TypeScript, aucune autre dépendance d'exécution), `tsconfig.json`, `vitest.config.ts` avec trois projets : `rapide` (tout sauf `*.slow.test.ts`), `lent` (`*.slow.test.ts` : `wait=60`, recharge de 120 s, 120 requêtes en 2 minutes) et `production` (cas marqués `prod-safe` : non destructifs, confinés à une organisation de test dédiée, sans cas `config-test`).
2. Paramètres par variables d'environnement : `CONTRACT_BASE_URL`, `CONTRACT_IMPL` (`php` ou `phoenix` ; `fake` à partir de [7.10](007-10-tests-et-ci.md)), `CONTRACT_RELAY_TOKEN`, `CONTRACT_SEED` (`php`, `phoenix` ou `aucun` en production). Aucune valeur secrète dans le dépôt.
3. Configuration de test commune `v2/contract/suite/config/test-config.json`, traduite par chaque adaptateur : jeton du relais de test (≥ 32 caractères, valeur publique), `allowed_ips = ["203.0.113.10"]`, `trusted_proxies = ["127.0.0.1"]`, `force_https = true`, `max_body_size = 65536`, `max_attachment_size = 1024`, `max_messages` réduit, `tokens.rate_limit = 120` (valeur V1). Cette limite vaut pour tous les jetons de l'instance : une valeur plus basse bloquerait aussi les jetons des autres cas.
4. Jeu de données nommé `v2/contract/suite/fixtures/dataset.json`, neutre vis-à-vis de l'implémentation : super administrateur, membre d'équipe, organisation avec le domaine `test.mondomaine.fr`, équipe, liste avec `alice@test.mondomaine.fr` et le motif `monapp-*@test.mondomaine.fr`, jeton de liste `mpt_…` de valeur fixe (et son SHA-256), seconde liste et second jeton pour les cas de portée (`403`), jeton dédié aux limites de requêtes. Le test des limites vide le seau de ce jeton par 121 `GET` rapides, lancés juste après `seed()`, qui remet tous les seaux à plein : la 121e requête reçoit `429`. Les mails sont créés par les routes du relais, jamais en SQL.
5. Adaptateurs d'amorçage (`adapters/<impl>/`), interface `reset()` puis `seed(dataset)` :
   - `php` : script qui génère `seed.sql` depuis `dataset.json` (tables `mailpit_*`, haché bcrypt d'un mot de passe de test), `TRUNCATE` de toutes les tables puis import par le client `mysql` ; écrit aussi `api/config.php` depuis `test-config.json`, avec la marque « généré par la suite » en tête. Deux gardes, vérifiées avant toute écriture :
     - il refuse une base dont le nom ne contient ni « test » ni « contract » ;
     - il refuse d'écraser un `api/config.php` qui ne porte pas cette marque. Ce fichier est ignoré par git, et sur le poste de l'exploitant c'est peut-être la vraie configuration de production ;
   - `phoenix` : appelle `mix contract.seed`, écrite seulement en [004-01](004-01-authentification-du-relais.md) (tables sans `mailpit_`, [D18](001-01-decisions-architecture.md) ; bases `amnesic_contract` et `amnesic_preprod` seules acceptées, jamais `amnesic`, avec le rôle propriétaire de la base, `amnesic_preprod_owner` de [2.4](002-04-serveur-postgresql.md) contre la préproduction ; contre `amnesic_preprod`, seulement en mode `--sql` ([004-11](004-11-compatibilite-sdk-et-parite.md)), joué par `psql` sur la machine, car la release n'a pas Mix et PostgreSQL n'écoute que sur sa socket) ; ici, l'adaptateur échoue avec un message clair tant qu'elle n'existe pas ;
   - `aucun` : production ; rien n'est créé ni remis à zéro. L'organisation de test, sa liste et son jeton existent déjà (créés par le Dashboard) ; seules leurs adresses reçoivent des mails ;
   - `fake` : ajouté en [7.10](007-10-tests-et-ci.md) pour contrôler la fidélité de la fausse API du relais (`FakeApi`, [7.6](007-06-worker-et-client-api.md)) sur le sous-ensemble `relay/*.test.ts`, avec ses exclusions dans `adapters/fake/exclusions.json`. La structure `adapters/<impl>/` et `onlyFor` doivent l'accueillir sans toucher aux cas.
6. Proxy de confiance simulé : chaque requête porte `X-Forwarded-Proto: https` et `X-Forwarded-For` (`203.0.113.10` pour le relais, `198.51.100.7` sinon). Cas HTTPS : `X-Forwarded-Proto: http` → `301` (GET, HEAD) ou `403`. Cas « client non fiable » : connexion depuis `127.0.0.2` (option `localAddress` d'Undici, à vérifier) → `X-Forwarded-For` ignoré.
7. Aides communes (`support/`) :
   - `expectJson(réponse, code, corps)` : `Content-Type` exactement `application/json`, JSON décodé comparé sans ordre des clés ([D3](001-01-decisions-architecture.md), EC-02), corps brut sans `\u00e9` ni `\/` (ERR-01) ;
   - `t(clé, paramètres)` : texte tiré de `../errors.json` (001-03) ;
   - `onlyFor('php' | 'phoenix')` pour les cas « V1 seulement » et « V2 seulement » du registre (pour `fake`, les cas qu'il ne modélise pas sont dans ses exclusions) ;
   - adresses uniques par test (`t-<n>@test.mondomaine.fr`) : pas de remise à zéro entre deux tests d'un même fichier.
8. Porter les cas, fichier par fichier (tableau ci-dessous), et les cas unitaires visibles en HTTP : validations de [MessageTest.php](../../../api/tests/Unit/Mailpit/MessageTest.php) et [PartTest.php](../../../api/tests/Unit/Mailpit/PartTest.php) en tables de `422`, motifs de [AddressPatternTest.php](../../../api/tests/Unit/Mailpit/AddressPatternTest.php) en `400`. Les attentes de [WaitForMessageTest.php](../../../api/tests/Http/WaitForMessageTest.php) passent en temps réel : `wait=2` dans `rapide`, `wait=60` dans `lent`. Contre Phoenix, les fichiers passent au vert route par route au jalon 4 : un fichier ne mêle donc pas des cas livrés par des étapes différentes. Ont leur propre fichier (noms proposés) : l'authentification du relais (`relay/auth.test.ts`), les refus de `POST /v1/messages` (`relay/validation.test.ts`) et la relecture d'un mail relayé par `GET /v1/messages/{id}` (`developer/stored-message.test.ts`) ; les cas `since` vont dans `developer/wait.test.ts`.
9. Brancher le SDK : `sdk/sdk-e2e.test.ts` installe `amnesic-mail-sdk` depuis `../../../sdk` (`npm pack`) et joue `checkpoint()`, `waitForMessage()`, liste, lecture, suppression et extraction d'un code avec le jeton `mpt_` du jeu de données. C'est le test « SDK vert contre la production » des jalons 6 et 9.
10. Ajouter le job `contract-v1` au workflow `v2.yml` de [001-06](001-06-socle-elixir-et-ci.md), sans toucher aux jobs V1 `api`, `relay` et `sdk` de [tests.yml](../../../.github/workflows/tests.yml), qui restent requis jusqu'à [010-04](010-04-retrait-du-code-v1.md) :
    - mêmes déclencheurs que les autres jobs V2, sans filtre de chemins (règle de 001-06 pour les jobs requis) ;
    - service `mysql:8.4`, PHP 8.5 (`pdo_mysql`, `mbstring`), `composer install` dans `api/`, import de `api/sql/schema.sql`, adaptateur `php` ;
    - `PHP_CLI_SERVER_WORKERS=4 php -S 127.0.0.1:8080 -t public public/index.php` en arrière-plan, attente d'une réponse HTTP ;
    - Node de `v2/.tool-versions`, `npm ci`, `npx vitest run --project rapide`, rapport JUnit ; `api/var/log/api.log` et la sortie de `php -S` gardés en artefacts si échec.
    Job `contract-v1-lent` identique, projet `lent`, lancé à la main (`workflow_dispatch`) et chaque nuit.
11. Documenter le lancement local dans `v2/contract/README.md` (MySQL en conteneur Podman, mêmes commandes que le job).

## Comportements à préserver

| Tests V1 (restent dans le job `api`) | Cas portés dans la suite |
|---|---|
| [RelayRoutesTest.php](../../../api/tests/Http/RelayRoutesTest.php) | `relay/auth.test.ts`, `relay/validation.test.ts`, `relay/messages.test.ts`, `relay/parts.test.ts`, `developer/stored-message.test.ts` |
| [HealthRoutesTest.php](../../../api/tests/Http/HealthRoutesTest.php) | `relay/health.test.ts` |
| [DeveloperRoutesTest.php](../../../api/tests/Http/DeveloperRoutesTest.php), [ListMessagesActionTest.php](../../../api/tests/Unit/Action/Api/ListMessagesActionTest.php) | `developer/*.test.ts` |
| [WaitForMessageTest.php](../../../api/tests/Http/WaitForMessageTest.php) | `developer/wait.test.ts`, `developer/wait.slow.test.ts` |
| [TokenRepositoryTest.php](../../../api/tests/Integration/TokenRepositoryTest.php) (limite) | `developer/rate-limit.test.ts`, `developer/rate-limit.slow.test.ts` |
| [ForceHttpsTest.php](../../../api/tests/Http/ForceHttpsTest.php), [ErrorResponsesTest.php](../../../api/tests/Http/ErrorResponsesTest.php) | `transverse/*.test.ts` |
| aucun | `sdk/sdk-e2e.test.ts` |

Les PHPUnit ne sont pas remplacés : la suite les complète en HTTP réel. Elle ne couvre que le contrat HTTP : la vue des domaines acceptés lue par Postfix ([4.10](004-10-vue-des-domaines-acceptes.md), [D20](001-01-decisions-architecture.md)) n'a pas de route et se teste en 4.10 et en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).

## Tests

- Local : `npm test` dans `v2/contract/suite/` contre un `php -S` et un MySQL en conteneur.
- CI : `contract-v1` à chaque push et pull request, sans filtre de chemins ; `contract-v1-lent` chaque nuit et à la main. `contract-phoenix` s'ajoute en 004-01, bloquant en 004-11.
- Contrôle de la suite elle-même, une fois : un texte d'erreur modifié dans une copie locale de l'API PHP fait échouer au moins un cas.

## Critères d'acceptation

- [ ] `contract-v1` vert : 100 % des cas rapides « V1 et V2 » et « V1 seulement », en moins de 5 minutes.
- [ ] `contract-v1-lent` vert sur un lancement manuel ; projet `production` joué une fois contre l'API PHP de production, sans laisser de donnée hors de l'organisation de test.
- [ ] Chaque cas de la spécification de 001-03 a au moins un test (nom du test ajouté à la table de traçabilité).
- [ ] `dataset.json` et `test-config.json` sont les seules sources du jeu de données et de la configuration ; l'interface de l'adaptateur `phoenix` est documentée.
- [ ] L'adaptateur `php` s'arrête sans rien écrire ni vider devant une base au nom sans « test » ni « contract », et devant un `api/config.php` sans la marque « généré par la suite ».
- [ ] `sdk-e2e.test.ts` vert contre l'API PHP.
- [ ] Jobs `api`, `relay` et `sdk` inchangés.

## Points d'attention

- `php -S` ne sert qu'une requête à la fois sans `PHP_CLI_SERVER_WORKERS` : une attente `wait` bloquerait l'envoi du mail attendu.
- Sans `.htaccess`, `php -S` ne pose ni `nosniff`, ni `X-Frame-Options`, ni `Referrer-Policy` (HOST-03) : ces cas sont marqués `apache` et ne tournent que contre la production et Phoenix.
- La recharge des seaux est commune à tous les jetons (toutes les 120 s) : vérifier `Retry-After` dans [1, 120], jamais une valeur exacte.
- Les cas `since` utilisent les `created_at` rendus par l'API, jamais l'horloge de la machine de test.
- Projet `production` : suite lancée depuis la machine qui porte le relais (seule IP autorisée pour un jeton du relais), jamais depuis la CI. Contre Phoenix, elle tourne dans un conteneur Node jetable attaché au réseau Podman du relais visé (chaîne de préproduction en 4.11 et 6.4, réseau `mailpit` en 6.5 et 9.3), avec `--add-host <nom de l'API>:host-gateway` : `API_RELAY_ALLOWED_IPS` ne contient que ces sous-réseaux, et la suite lancée depuis l'hôte reçoit `403`. Contre l'API PHP (jalon 1), le seul jeton du relais est `webhook.token` : la suite le reçoit par `CONTRACT_RELAY_TOKEN`, depuis l'environnement, sans jamais l'écrire. Contre Phoenix (rejeu de [4.11](004-11-compatibilite-sdk-et-parite.md) et après), elle utilise un jeton de relais dédié, libellé `contrat` ([D23](001-01-decisions-architecture.md)), ajouté à `API_RELAY_TOKENS` de l'instance visée le temps de chaque recette qui joue le projet `production`, puis retiré : préproduction (`api-preprod.mondomaine.fr`) en 4.11 et en [6.4](006-04-recette-de-preproduction.md) ; production en [6.5](006-05-bascule-de-production.md) et en [9.3](009-03-bascule-de-production.md) (révoqué à la clôture de [9.4](009-04-observation-et-vidange.md)). Hors de ces fenêtres il n'existe pas ; ce n'est jamais le jeton d'un relais de production. Les cas qui dépendent de la configuration réduite (`max_body_size`, purge) et ceux qui vident un seau (`rate_limit`) sont marqués `config-test` et exclus : le critère du jalon 6 porte sur les autres ([001-07](001-07-strategie-de-bascule-et-communication.md)).
- Les écarts de `fake-api.ts` restent dans le SDK ; la suite les couvre contre une vraie API.
- En production, chaque mail créé compte dans `max_messages` (4096 par défaut, [config.example.php](../../../api/config.example.php)) : arrivée à la limite, l'API purgerait les plus vieux mails réels (MSG-19). Le projet `production` crée donc peu de mails (une vingtaine au plus) et supprime à la fin ceux qu'il a créés, par `DELETE /v1/messages/{id}` avec le jeton de l'organisation de test.
- TypeScript et Vitest sont retenus parce que le SDK les utilise déjà : ses tests de bout en bout se branchent sur la même suite (point 9).
