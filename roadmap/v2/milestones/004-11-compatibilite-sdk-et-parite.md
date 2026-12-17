# Étape 4.11 — Compatibilité SDK et parité

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1](004-01-authentification-du-relais.md) à [4.10](004-10-route-des-domaines-acceptes.md), [1.4 — Suite de contrat exécutable](001-04-suite-de-contrat-executable.md), [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md), [2.6 — Chaîne de préproduction](002-06-chaine-de-preproduction.md) · **Taille** : M

## Objectif

Prouver, avant le Dashboard et la bascule, que l'API Phoenix remplace l'API PHP pour tous ses clients :
- la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md) passe à 100 % contre Phoenix dans un job CI **bloquant**, `contract-phoenix` ;
- les tests de bout en bout du SDK `amnesic-mail-sdk` passent contre Phoenix, avec le code du dépôt **et** avec la version 0.1.0 publiée sur npm, sans changer une ligne du SDK ([D3](001-01-decisions-architecture.md)) ;
- un rapport de parité compare les échanges enregistrés contre PHP et contre Phoenix. Tout écart doit figurer au registre de [1.3](001-03-specification-du-contrat-v1.md), sinon le job échoue ;
- un rejeu en préproduction, à travers nginx et la chaîne Postfix, Mailpit et relais PHP, vérifie ce que la CI ne voit pas : gros corps, `wait=60`, HTTP en clair, arrêt, corpus MIME.

## Existant V1

- **Suite de contrat** (`v2/contract/suite/`, [1.4](001-04-suite-de-contrat-executable.md)) :
  - verte contre PHP dans `contract-v1` ;
  - projets `rapide`, `lent` et `production` ;
  - adaptateurs `php`, `phoenix` et `aucun`. L'adaptateur `phoenix` échoue tant que `mix contract.seed` n'existe pas ;
  - `sdk/sdk-e2e.test.ts` installe le SDK depuis `../../../sdk` par `npm pack`.
- **SDK** ([`sdk/README.md`](../../../sdk/README.md), 0.1.0, publié sur npm) :
  - ses tests unitaires ([`client.test.ts`](../../../sdk/tests/client.test.ts), [`wait.test.ts`](../../../sdk/tests/wait.test.ts), [`retry.test.ts`](../../../sdk/tests/retry.test.ts), [`extract.test.ts`](../../../sdk/tests/extract.test.ts)) tournent contre [`fake-api.ts`](../../../sdk/tests/support/fake-api.ts). Cette fausse API n'a ni `429`, ni `400` sur un motif, et ses analyseurs sont simplifiés : elle ne prouve rien sur une vraie API ;
  - le job V1 `sdk` de [`tests.yml`](../../../.github/workflows/tests.yml) reste requis jusqu'à [9.4](009-04-retrait-du-code-v1.md).
- **Recette manuelle V1** : [Partie 8](../../../docs/mailpit/08-tests-relay-api.md), étape 4.1 bis : `wait` avec `curl --max-time 70`, `waited_ms` entre 5 000 et 8 000.
- **Préproduction** ([3.9](003-09-release-proxy-tls-et-preproduction.md)) :
  - `amnesic-api-preprod` derrière nginx (`api-preprod.mondomaine.fr`), avec des délais de 90 s et `client_max_body_size 64m` ;
  - relais PHP de préproduction, jeton `php-preprod` ;
  - le point 12 (arrêt propre) et « `wait=60` et la suite à travers le proxy » sont renvoyés ici.

## Travail à réaliser

1. **`mix contract.seed`** (`v2/api/lib/mix/tasks/contract.seed.ex`). Elle n'existe qu'à partir de cette étape et lit `v2/contract/suite/fixtures/dataset.json` ([1.4](001-04-suite-de-contrat-executable.md)) :
   - garde par liste blanche : seuls les noms de base `amnesic_contract` (CI et poste) et `amnesic_preprod` (point 7) sont acceptés. Tout autre nom est refusé, en particulier `amnesic` (production). La tâche s'exécute avec le rôle `*_owner` de [3.8](003-08-serveur-postgresql-et-sauvegardes.md) : le rôle `*_app` n'a pas `TRUNCATE` ;
   - `TRUNCATE` de toutes les tables, sauf `schema_migrations` et `relay_tokens`, avec `RESTART IDENTITY CASCADE`. `relay_tokens` est rempli au démarrage depuis `API_RELAY_TOKENS` ([4.1](004-01-authentification-du-relais.md)). La tâche vide aussi le dossier des pièces ([3.5](003-05-stockage-des-pieces-jointes.md)) ;
   - insertion par les contextes (`Amnesic.Organizations`, `Amnesic.Tokens`…), jamais en SQL brut : utilisateurs, organisation et domaines (dont ceux de [4.10](004-10-route-des-domaines-acceptes.md)), équipe, listes, adresses et motifs, jetons `mpt_` de valeur fixe (seul leur SHA-256 est écrit). Aucun mail : ils passent par les routes du relais ([1.4](001-04-suite-de-contrat-executable.md)).
2. **Adaptateur `phoenix`** (`v2/contract/suite/adapters/phoenix/`) :
   - `env` traduit `config/test-config.json` en variables `API_*` : `API_RELAY_TOKENS=contrat:<jeton de test public>`, `API_RELAY_ALLOWED_IPS=203.0.113.10`, `API_TRUSTED_PROXIES=127.0.0.1`, `API_FORCE_HTTPS=true`, `API_MAX_BODY_SIZE=65536`, `API_MAX_ATTACHMENT_SIZE=1024`, `API_TOKEN_RATE_LIMIT=5`, `API_RELAY_BASE_DOMAINS=test.mondomaine.fr`, et `API_MAX_MESSAGES` ;
   - `reset()` et `seed()` lancent `mix contract.seed`.
3. **Job `contract-phoenix`** dans `.github/workflows/v2.yml` ([1.6](001-06-socle-elixir-et-ci.md)) :
   - mêmes déclencheurs que `contract-v1`, sans filtre de chemins ;
   - service PostgreSQL de la version de Debian 13 en `C.UTF-8` ; Elixir, OTP et Node de `v2/.tool-versions` ;
   - `MIX_ENV=prod mix release`, puis `bin/migrate`, puis `mix contract.seed`, puis la release démarrée en arrière-plan avec les variables de l'adaptateur. On attend `200` sur une route du relais ;
   - `npx vitest run --project rapide`, avec `CONTRACT_IMPL=phoenix` et `CONTRACT_SEED=phoenix` ;
   - artefacts : JUnit, sortie de la release, enregistrement de parité (point 5).

   `contract-phoenix-lent` est le même job avec le projet `lent`, lancé chaque nuit et à la main. `contract-phoenix` est ajouté aux vérifications requises de la branche principale (réglage GitHub, noté au journal de [1.7](001-07-strategie-de-bascule-et-communication.md)).
4. **Tests du SDK** (`sdk/sdk-e2e.test.ts`) :
   - deux exécutions : le paquet du dépôt (`npm pack`) et `amnesic-mail-sdk@0.1.0` installé depuis le registre npm ;
   - scénarios ajoutés à ceux de 1.4, pour couvrir ce que `fake-api.ts` ne couvre pas :
     - `iterateMessages()` sur 30 mails (deux pages de 25) ;
     - `waitForMessage()` avec plus de 25 mails, qui relit depuis la fin (SDK-16) ;
     - `deleteAddressMessages()` sur un motif ;
     - `BadRequestError` sur un motif invalide, avec le texte exact ;
     - `extractCode()` sur le HTML d'un mail relayé ;
     - dans le projet `lent`, relance automatique sur `429` avec le jeton limité à 5.

   Le SDK et `fake-api.ts` ne changent pas. [9.3](009-03-sdk-et-utilisateurs.md) ne touche qu'à l'en-tête de `fake-api.ts` ; son alignement sur le contrat passe en dette ([9.5](009-05-bilan-et-suites.md)).
5. **Rapport de parité** (`v2/contract/parity/`) :
   - un enregistreur dans `support/` écrit chaque échange : méthode, chemin, code, en-têtes du contrat, corps JSON décodé. Il normalise les valeurs propres à une exécution : ID, dates, `generated_at`, `waited_ms`, `Retry-After`. Il produit `parite-php.json` dans `contract-v1` et `parite-phoenix.json` dans `contract-phoenix` ;
   - le job `parite` (après les deux autres) compare les échanges cas par cas. Chaque différence doit correspondre à une règle de `ecarts-attendus.json`, qui donne l'identifiant EC, le cas et le champ ou le code. Les clés sans règle et les règles jamais utilisées font échouer le job ;
   - le rapport est publié en Markdown dans les artefacts. Une copie figée, `v2/contract/parity/rapport-jalon-4.md`, est versionnée à la sortie du jalon pour le dossier de go de [6.4](006-04-recette-de-preproduction.md).
6. **Table de routage** : `AmnesicWeb.RouterContractTest` parcourt `AmnesicWeb.Router.__routes__/0`. Chaque route `/v1` appelée avec un accès valide ne doit pas répondre `501`. Aucune route ne doit manquer à la liste de [1.3](001-03-specification-du-contrat-v1.md) ; seule `/v1/relay/domains` peut s'y ajouter.
7. **Amorçage de la préproduction**. Sur la base `amnesic_preprod` seulement : une organisation de test, sa liste `rejeu-*@preprod.test.mondomaine.fr` et un jeton `mpt_` tiré au hasard sur le serveur. La release ne contient pas Mix : la tâche ne tourne pas sur le serveur. Le chargement se fait donc en trois temps :
   - sur le serveur, l'exploitant tire le jeton au format de [4.6](004-06-jetons-et-portee.md) (`mpt_` + 48 hexadécimaux), puis calcule son empreinte en hexadécimal minuscule (`printf %s "$CONTRACT_LIST_TOKEN" | sha256sum`) ;
   - depuis le dépôt (poste de l'exploitant ou CI), `mix contract.seed --sql --database amnesic_preprod --token-hash <empreinte> --token-hint <12 premiers caractères>` produit du SQL sans `TRUNCATE`, où ne figurent que l'empreinte et l'indice (`token_hint`, comme `Amnesic.Tokens.create/3`) ;
   - le SQL est copié sur le serveur et chargé par `psql --dbname amnesic_preprod` avec le rôle `*_owner` de la préproduction. La base nommée par `--database` passe par la même liste blanche qu'au point 1.

   Le jeton en clair ne quitte jamais le serveur.
8. **Rejeu en préproduction**, à travers `https://api-preprod.mondomaine.fr`. Résultats et durées sont notés au journal de bascule ([1.7](001-07-strategie-de-bascule-et-communication.md)) :
   1. projet `production` de la suite (`CONTRACT_SEED=aucun`), lancé depuis le serveur avec une adresse observée présente dans `API_RELAY_ALLOWED_IPS` de la préproduction (à vérifier : celle de l'hôte ou celle du conteneur du relais). Il utilise le jeton dédié `contrat` de [4.1](004-01-authentification-du-relais.md), jamais `php-preprod` ;
   2. sonde de taille par `swaks`, sans contenu imposé, vers `rejeu-1@preprod.test.mondomaine.fr` (port 25, ou port d'essai 2525 avant [2.12](002-12-bascule-documentation-et-observation.md)), corps de 10 Mo : premier `POST` en `413` JSON avec `max_body_size` (rendu par Phoenix et pas par nginx), puis version tronquée enregistrée (`truncated: true`) ;
   3. mail envoyé par `bench/inject` ([1.5](001-05-corpus-mime-de-reference.md)) avec une pièce juste sous `API_MAX_ATTACHMENT_SIZE` de la préproduction, lu dans son fichier d'environnement (valeur de production relevée en 1.5, jamais le défaut de 8 388 608, [3.9](003-09-release-proxy-tls-et-preproduction.md)) : pièce `stored`, et `sha256sum` du fichier stocké égal à celui de l'original ;
   4. `curl --max-time 70 … "/v1/messages?address=rejeu-2@preprod.test.mondomaine.fr&wait=60"` : `200` après 60 s, `waited_ms` ≥ 59 000, sans `502` ni `504`. Le même appel avec un mail envoyé à t ≈ 10 s répond dès que le relais a posté le mail complet ;
   5. `curl -X POST http://api-preprod.mondomaine.fr/v1/messages` → `403` JSON ; `GET` en clair → `301` ;
   6. `systemctl restart amnesic-api-preprod` pendant un `wait=60` : `503`, `Retry-After: 5` et JSON, puis `503` de nginx pendant le redémarrage. Un `waitForMessage()` du SDK lancé avant le redémarrage aboutit ensuite ;
   7. jeton limité : le `429` et son `Retry-After` traversent nginx intacts ;
   8. corpus de [1.5](001-05-corpus-mime-de-reference.md) envoyé dans la chaîne par `bench/inject`, jamais par `swaks --data` : tous les mails `complete`, chaque pièce `stored` avec son SHA-256, aucune réponse `5xx` dans journald ;
   9. `journalctl -u amnesic-api-preprod` (niveau debug compris) ne contient ni `mpt_` suivi d'hexadécimal, ni aucun jeton du relais (`php-preprod`, `contrat`). La recherche se fait avec `grep -F -f` sur un fichier lisible par root, jamais avec le jeton en argument ;
   10. mesures notées : p95 des routes développeurs (coût des seaux de [4.7](004-07-limite-de-requetes.md), comptes de [4.8](004-08-routes-developpeurs.md)), et nombre de relectures par minute avec 20 attentes ouvertes ([4.9](004-09-attente-wait-et-since.md)).

## Comportements à préserver

| Contrat V1 | Vérification en V2 | Écart |
|---|---|---|
| Routes, codes, champs, textes d'erreur ([D3](001-01-decisions-architecture.md)) | Suite de contrat à 100 % contre Phoenix | Écarts de l'API au registre : EC-01 à EC-08, EC-11, EC-13, EC-18 ; tout écart nouveau au numéro libre suivant (EC-31 et au-delà) |
| Ordre des clés JSON | Non comparé | EC-02 |
| SDK 0.1.0 publié | Vert contre Phoenix, sans modification | — |
| Recette `wait` avec `--max-time 70` (Partie 8) | Rejouée à travers nginx | Réveil plus rapide (EC-13, mis à jour en [4.9](004-09-attente-wait-et-since.md)) |
| Corps trop gros : `413` JSON avec `max_body_size` | Vérifié à travers nginx | — |
| Jobs V1 `api`, `relay`, `sdk` | Inchangés et requis | — |

## Tests

- **CI** : `contract-v1`, `contract-phoenix` et `parite` à chaque changement ; `contract-v1-lent` et `contract-phoenix-lent` chaque nuit. Les cas `onlyFor('php')` sautés contre Phoenix sont comptés, et ce compte doit égaler celui des cas « V1 seulement » du registre.
- **Tests de la tâche** (`v2/api`) : `mix contract.seed` refuse `amnesic`, `amnesic_test` et `amnesic_contract_old`, et accepte les deux noms de la liste blanche ; deux lancements de suite donnent la même base (même empreinte des tables, `RESTART IDENTITY`) ; `--sql` ne contient ni `TRUNCATE` ni jeton complet (`mpt_` suivi de 48 hexadécimaux ; seul l'indice de 12 caractères y figure) ; `--token-hash` refuse toute valeur qui n'est pas 64 caractères hexadécimaux (un jeton collé par erreur à la place de son empreinte).
- **Test du comparateur** : deux enregistrements fabriqués qui diffèrent sur un code sans règle font échouer `parite` ; une règle jamais utilisée aussi.
- **Préproduction** : la liste du point 8, jouée à la main, avec le script `v2/contract/rejeu-preprod.sh` qui enchaîne les étapes sans jamais afficher un jeton.

## Critères d'acceptation

- [ ] `contract-phoenix` est vert à 100 % sur `rapide`, et `contract-phoenix-lent` sur `lent`. `contract-phoenix` est requis sur la branche principale.
- [ ] `sdk-e2e` est vert contre Phoenix, avec le SDK du dépôt et avec `amnesic-mail-sdk@0.1.0` venu de npm.
- [ ] Le job `parite` est vert : chaque différence correspond à une entrée du registre. Le rapport figé est versionné.
- [ ] `AmnesicWeb.RouterContractTest` est vert : aucune route en `501`.
- [ ] Les dix points du rejeu passent en préproduction et sont notés au journal de bascule, mesures comprises.
- [ ] Le corpus de [1.5](001-05-corpus-mime-de-reference.md) passe dans la chaîne de préproduction sans `5xx`.

## Points d'attention

- **Base de CI** : la release tourne avec `MIX_ENV=prod` et la base `amnesic_contract`. La liste blanche est la seule barrière contre un `TRUNCATE` ailleurs : elle est testée, et aucune étape antérieure ne se sert de la tâche.
- **Jeton public** : le jeton `mpt_` du jeu de données est public et ne doit jamais exister en préproduction ni en production. Le point 7 en tire un autre au hasard.
- **Durée** : le projet `lent` dure plusieurs minutes (`wait=60`, recharge de 120 s). Il reste hors du chemin des pull requests, comme `contract-v1-lent`.
- **npm** : l'installation de 0.1.0 depuis le registre rend le job dépendant du réseau. En cas d'indisponibilité, le job échoue en le disant ; il ne bascule pas en silence sur le paquet local.
- **Préproduction partagée** : PostgreSQL et le processeur sont communs avec la production ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Les mesures du point 8.10 se font hors des fenêtres de [1.7](001-07-strategie-de-bascule-et-communication.md).
- **Après le jalon** : la même suite, le même `sdk-e2e` et le même rapport servent à la recette [6.4](006-04-recette-de-preproduction.md) et au go de [6.5](006-05-bascule-de-production.md), sans nouvel outil.
