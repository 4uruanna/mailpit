# Étape 4.11 — Compatibilité SDK et parité

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1](004-01-authentification-du-relais.md) à [4.10](004-10-vue-des-domaines-acceptes.md), [1.4 — Suite de contrat exécutable](001-04-suite-de-contrat-executable.md), [1.5 — Corpus MIME de référence](001-05-corpus-mime-de-reference.md), [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md), [2.6 — Préproduction sur la machine](002-06-preproduction-sur-la-machine.md) · **Taille** : M

## Objectif

Prouver, avant le Dashboard et la bascule, que l'API Phoenix remplace l'API PHP pour tous ses clients :
- la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md) passe à 100 % contre Phoenix dans un job CI **bloquant**, `contract-phoenix` ;
- les tests de bout en bout du SDK `amnesic-mail-sdk` passent contre Phoenix, avec le code du dépôt **et** avec la version 0.1.0 publiée sur npm, sans changer une ligne du SDK ([D3](001-01-decisions-architecture.md)) ;
- un rapport de parité compare les échanges enregistrés contre PHP et contre Phoenix. Tout écart doit figurer au registre de [1.3](001-03-specification-du-contrat-v1.md), sinon le job échoue ;
- un rejeu en préproduction, sur la machine, à travers nginx et la chaîne V1 de préproduction (Mailpit et relais PHP de préproduction, [2.6](002-06-preproduction-sur-la-machine.md)), vérifie ce que la CI ne voit pas : gros corps, `wait=60`, HTTP en clair, arrêt, corpus MIME.

Le relais Elixir n'entre pas dans ce rejeu : il est développé contre une fausse API, puis contre l'API Phoenix de préproduction ([jalon 7](007-relais-elixir.md)), jamais contre l'API PHP ([D1](001-01-decisions-architecture.md)).

## Existant V1

- **Suite de contrat** (`v2/contract/suite/`, [1.4](001-04-suite-de-contrat-executable.md)) :
  - verte contre PHP dans `contract-v1` ;
  - projets `rapide`, `lent` et `production` ;
  - adaptateurs `php`, `phoenix` et `aucun` ;
  - contre Phoenix depuis [4.1](004-01-authentification-du-relais.md) : `mix contract.seed`, et job `contract-phoenix` non bloquant, limité aux fichiers ajoutés par les étapes 4.1 à 4.9 ;
  - `sdk/sdk-e2e.test.ts` installe le SDK depuis `../../../sdk` par `npm pack`.
- **SDK** ([`sdk/README.md`](../../../sdk/README.md), 0.1.0, publié sur npm) :
  - ses tests unitaires ([`client.test.ts`](../../../sdk/tests/client.test.ts), [`wait.test.ts`](../../../sdk/tests/wait.test.ts), [`retry.test.ts`](../../../sdk/tests/retry.test.ts), [`extract.test.ts`](../../../sdk/tests/extract.test.ts)) tournent contre [`fake-api.ts`](../../../sdk/tests/support/fake-api.ts). Cette fausse API n'a ni `429`, ni `400` sur un motif, et ses analyseurs sont simplifiés : elle ne prouve rien sur une vraie API ;
  - le job V1 `sdk` de [`tests.yml`](../../../.github/workflows/tests.yml) reste requis jusqu'à [10.4](010-04-retrait-du-code-v1.md).
- **Recette manuelle V1** : [Partie 8](../../../docs/mailpit/08-tests-relay-api.md), étape 4.1 bis : `wait` avec `curl --max-time 70`, `waited_ms` entre 5 000 et 8 000.
- **Préproduction** ([3.9](003-09-release-proxy-tls-et-preproduction.md)), sur la machine :
  - `amnesic-api-preprod` (`127.0.0.1:4100`, base `amnesic_preprod`) derrière nginx (`api-preprod.mondomaine.fr`), avec des délais de 90 s et `client_max_body_size 64m` ;
  - chaîne V1 de préproduction de [2.6](002-06-preproduction-sur-la-machine.md), démarrée en 3.9 : Mailpit de préproduction en SMTP sur `127.0.0.1:1026` seulement, alimenté par injection locale, et relais PHP de préproduction, jeton `php-preprod` ;
  - pas de hairpin NAT : depuis la machine, `api-preprod.mondomaine.fr` se résout localement ([2.3](002-03-box-dns-et-resolution-locale.md)) ;
  - le point 10 (arrêt propre) et « `wait=60` et la suite à travers le proxy » sont renvoyés ici.

## Travail à réaliser

1. **Mode `--sql` de `mix contract.seed`** ([4.1](004-01-authentification-du-relais.md), point 10) : la tâche écrit le SQL au lieu de le jouer, pour la base de préproduction. Options et usage au point 7.
2. **Liste retirée** : l'adaptateur `phoenix` et le job `contract-phoenix` existent depuis 4.1 (points 11 et 12). Le fichier `attendus.txt` disparaît, le job lance tout le projet `rapide`, et chaque cas encore rouge est corrigé ou inscrit au registre de [1.3](001-03-specification-du-contrat-v1.md).
3. **Job `contract-phoenix` bloquant** : il garde aussi en artefact l'enregistrement de parité (point 5).

   `contract-phoenix-lent` est le même job avec le projet `lent`, lancé chaque nuit et à la main. `contract-phoenix` est ajouté aux vérifications requises de la branche principale (réglage GitHub, noté au journal de [1.7](001-07-strategie-de-bascule-et-communication.md)).
4. **Tests du SDK** (`sdk/sdk-e2e.test.ts`) :
   - deux exécutions : le paquet du dépôt (`npm pack`) et `amnesic-mail-sdk@0.1.0` installé depuis le registre npm ;
   - scénarios ajoutés à ceux de 1.4, pour couvrir ce que `fake-api.ts` ne couvre pas :
     - `iterateMessages()` sur 30 mails (deux pages de 25) ;
     - `waitForMessage()` avec plus de 25 mails, qui relit depuis la fin (SDK-16) ;
     - `deleteAddressMessages()` sur un motif ;
     - `BadRequestError` sur un motif invalide, avec le texte exact ;
     - `extractCode()` sur le HTML d'un mail relayé ;
     - dans le projet `lent`, relance automatique sur `429` avec le jeton dédié aux limites, dont le seau vient d'être vidé.

   Le SDK et `fake-api.ts` ne changent pas. [10.3](010-03-sdk-et-utilisateurs.md) ne touche qu'à l'en-tête de `fake-api.ts` ; son alignement sur le contrat passe en dette ([10.5](010-05-bilan-et-suites.md)).
5. **Rapport de parité** (`v2/contract/parity/`) :
   - un enregistreur dans `support/` écrit chaque échange : méthode, chemin, code, en-têtes du contrat, corps JSON décodé. Il normalise les valeurs propres à une exécution : ID, dates, `generated_at`, `waited_ms`, `Retry-After`. Il produit `parite-php.json` dans `contract-v1` et `parite-phoenix.json` dans `contract-phoenix` ;
   - le job `parite` (après les deux autres) compare les échanges cas par cas. Chaque différence doit correspondre à une règle de `ecarts-attendus.json`, qui donne l'identifiant EC, le cas et le champ ou le code. Les clés sans règle et les règles jamais utilisées font échouer le job ;
   - le rapport est publié en Markdown dans les artefacts. Une copie figée, `v2/contract/parity/rapport-jalon-4.md`, est versionnée à la sortie du jalon pour le dossier de go de [6.4](006-04-recette-de-preproduction.md).
6. **Table de routage** : `AmnesicWeb.RouterContractTest` parcourt `AmnesicWeb.Router.__routes__/0`. Chaque route `/v1` appelée avec un accès valide ne doit pas répondre `501`. Les routes sont exactement les huit de [1.3](001-03-specification-du-contrat-v1.md), sans extension ([D2](001-01-decisions-architecture.md)). La route des domaines de la première version, abandonnée, répond `404` JSON comme toute route inconnue ([4.10](004-10-vue-des-domaines-acceptes.md)).
7. **Amorçage de la préproduction**. Sur la base `amnesic_preprod` seulement : une organisation de test, sa liste `rejeu-*@preprod.test.mondomaine.fr` et un jeton `mpt_` tiré au hasard sur la machine. La release ne contient pas Mix et PostgreSQL n'écoute que sur sa socket : la tâche ne tourne pas contre la base de préproduction. Le chargement se fait donc en trois temps ([1.4](001-04-suite-de-contrat-executable.md)) :
   - sur la machine, l'exploitant tire le jeton au format de [4.6](004-06-jetons-et-portee.md) (`mpt_` + 48 hexadécimaux), puis calcule son empreinte en hexadécimal minuscule (`printf %s "$CONTRACT_LIST_TOKEN" | sha256sum`) ;
   - depuis le dépôt (poste de l'exploitant ou CI), `mix contract.seed --sql --database amnesic_preprod --token-hash <empreinte> --token-hint <12 premiers caractères>` produit du SQL sans `TRUNCATE`, où ne figurent que l'empreinte et l'indice (`token_hint`, comme `Amnesic.Tokens.create/3`) ;
   - le SQL est copié sur la machine et chargé par `psql --dbname amnesic_preprod` avec le rôle `amnesic_preprod_owner` ([2.4](002-04-serveur-postgresql.md)). La base nommée par `--database` passe par la même liste blanche que la tâche ([4.1](004-01-authentification-du-relais.md), point 10).

   Le jeton en clair ne quitte jamais la machine.
8. **Rejeu en préproduction**, à travers `https://api-preprod.mondomaine.fr`. Résultats et durées sont notés au journal de bascule ([1.7](001-07-strategie-de-bascule-et-communication.md)) :
   1. projet `production` de la suite (`CONTRACT_SEED=aucun`), lancé depuis la machine, dans un conteneur Node attaché au réseau Podman de la chaîne de préproduction ([2.6](002-06-preproduction-sur-la-machine.md)). Son adresse est donc déjà dans `API_RELAY_ALLOWED_IPS` de la préproduction ([4.1](004-01-authentification-du-relais.md), à vérifier) : on n'y ajoute ni l'hôte ni une autre adresse. Il utilise le jeton `contrat`, ajouté pour ce rejeu puis retiré (R7 de [1.7](001-07-strategie-de-bascule-et-communication.md)), jamais `php-preprod` ;
   2. sonde de taille par `swaks`, sans contenu imposé, vers `rejeu-1@preprod.test.mondomaine.fr`, déposée au Mailpit de préproduction (`--server 127.0.0.1 --port 1026`), corps de 10 Mo : premier `POST` du relais PHP en `413` JSON avec `max_body_size` (rendu par Phoenix et pas par nginx), puis version tronquée enregistrée (`truncated: true`) ;
   3. mail envoyé par `bench/inject` ([1.5](001-05-corpus-mime-de-reference.md)) avec une pièce juste sous `API_MAX_ATTACHMENT_SIZE` de la préproduction, lu dans son fichier d'environnement (valeur de production relevée en 1.5, jamais le défaut de 8 388 608, [3.9](003-09-release-proxy-tls-et-preproduction.md)) : pièce `stored`, et `sha256(data)` de sa ligne de `part_contents` égal au `sha256sum` de l'original ([4.4](004-04-reception-des-pieces.md)) ;
   4. `curl --max-time 70 … "/v1/messages?address=rejeu-2@preprod.test.mondomaine.fr&wait=60"` : `200` après 60 s, `waited_ms` ≥ 59 000, sans `502` ni `504`. Le même appel avec un mail envoyé à t ≈ 10 s répond dès que le relais a posté le mail complet. L'appel est fait depuis la machine (résolution locale) et depuis l'extérieur, par la box (réseau mobile) ;
   5. depuis la machine, `curl --resolve api-preprod.mondomaine.fr:80:127.0.0.1 -X POST http://api-preprod.mondomaine.fr/v1/messages` → `403` JSON ; `GET` en clair → `301`. Depuis l'extérieur, le port 80 n'est pas ouvert sur la box : une URL en `http://` n'aboutit pas (EC-31, [D4](001-01-decisions-architecture.md), [3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
   6. `systemctl restart amnesic-api-preprod` pendant un `wait=60` : `503`, `Retry-After: 5` et JSON, puis `503` de nginx pendant le redémarrage. Un `waitForMessage()` du SDK lancé avant le redémarrage aboutit ensuite ;
   7. jeton au seau vidé : le `429` et son `Retry-After` traversent nginx intacts ;
   8. corpus de [1.5](001-05-corpus-mime-de-reference.md) envoyé dans la chaîne V1 de préproduction par `bench/inject`, jamais par `swaks --data` : tous les mails `complete`, chaque pièce `stored` avec son SHA-256, aucune réponse `5xx` dans journald ;
   9. `journalctl -u amnesic-api-preprod` (niveau debug compris) ne contient ni `mpt_` suivi d'hexadécimal, ni aucun jeton du relais (`php-preprod`, `contrat`). La recherche se fait avec `grep -F -f` sur un fichier lisible par root, jamais avec le jeton en argument ;
   10. mesures notées : p95 des routes développeurs (coût des seaux de [4.7](004-07-limite-de-requetes.md), comptes de [4.8](004-08-routes-developpeurs.md)), nombre de relectures par minute avec 20 attentes ouvertes ([4.9](004-09-attente-wait-et-since.md)), mémoire de `amnesic-api-preprod` pendant le point 3 (pièces lues en mémoire, E3).

## Comportements à préserver

| Contrat V1 | Vérification en V2 | Écart |
|---|---|---|
| Routes, codes, champs, textes d'erreur ([D3](001-01-decisions-architecture.md)) | Suite de contrat à 100 % contre Phoenix | Écarts de l'API au registre : EC-01 à EC-08, EC-11, EC-13, EC-18 ; tout écart nouveau au numéro libre suivant (EC-38 et au-delà) |
| Ordre des clés JSON | Non comparé | EC-02 |
| SDK 0.1.0 publié | Vert contre Phoenix, sans modification | — |
| Recette `wait` avec `--max-time 70` (Partie 8) | Rejouée à travers nginx | Réveil plus rapide (EC-13, mis à jour en [4.9](004-09-attente-wait-et-since.md)) |
| Corps trop gros : `413` JSON avec `max_body_size` | Vérifié à travers nginx | — |
| Jobs V1 `api`, `relay`, `sdk` | Inchangés et requis | — |

## Tests

- **CI** : `contract-v1`, `contract-phoenix` et `parite` à chaque changement ; `contract-v1-lent` et `contract-phoenix-lent` chaque nuit. Les cas `onlyFor('php')` sautés contre Phoenix sont comptés, et ce compte doit égaler celui des cas « V1 seulement » du registre.
- **Tests du mode `--sql`** (`v2/api`) : la sortie ne contient ni `TRUNCATE` ni jeton complet (`mpt_` suivi de 48 hexadécimaux ; seul l'indice de 12 caractères y figure) ; `--token-hash` refuse toute valeur qui n'est pas 64 caractères hexadécimaux (un jeton collé par erreur à la place de son empreinte).
- **Test du comparateur** : deux enregistrements fabriqués qui diffèrent sur un code sans règle font échouer `parite` ; une règle jamais utilisée aussi.
- **Préproduction** : la liste du point 8, jouée à la main, avec le script `v2/contract/rejeu-preprod.sh` qui enchaîne les étapes sans jamais afficher un jeton.

## Critères d'acceptation

- [ ] `contract-phoenix` est vert à 100 % sur `rapide`, et `contract-phoenix-lent` sur `lent`. `contract-phoenix` est requis sur la branche principale.
- [ ] `sdk-e2e` est vert contre Phoenix, avec le SDK du dépôt et avec `amnesic-mail-sdk@0.1.0` venu de npm.
- [ ] Le job `parite` est vert : chaque différence correspond à une entrée du registre. Le rapport figé est versionné.
- [ ] `AmnesicWeb.RouterContractTest` est vert : exactement les huit routes de [1.3](001-03-specification-du-contrat-v1.md), aucune en `501`, toute autre en `404`.
- [ ] Les dix points du rejeu passent en préproduction et sont notés au journal de bascule, mesures comprises.
- [ ] Le corpus de [1.5](001-05-corpus-mime-de-reference.md) passe dans la chaîne de préproduction sans `5xx`.

## Points d'attention

- **Base de CI** : la release tourne avec `MIX_ENV=prod` et la base `amnesic_contract`. La liste blanche est la seule barrière contre un `TRUNCATE` ailleurs : elle est testée dès [4.1](004-01-authentification-du-relais.md).
- **Jeton public** : le jeton `mpt_` du jeu de données est public et ne doit jamais exister en préproduction ni en production. Le point 7 en tire un autre au hasard.
- **Durée** : le projet `lent` dure plusieurs minutes (`wait=60`, recharge de 120 s). Il reste hors du chemin des pull requests, comme `contract-v1-lent`.
- **npm** : l'installation de 0.1.0 depuis le registre rend le job dépendant du réseau. En cas d'indisponibilité, le job échoue en le disant ; il ne bascule pas en silence sur le paquet local.
- **Préproduction partagée** : la machine porte aussi la réception de production (Mailpit et relais PHP, [2.2](002-02-reception-v1-sur-la-machine.md)) ; PostgreSQL et le processeur sont communs ([D28](001-01-decisions-architecture.md)). Les ressources de la préproduction sont bornées ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; le corpus et les mesures du point 8 se font hors des fenêtres de [1.7](001-07-strategie-de-bascule-et-communication.md), et on surveille que la réception de production ne ralentit pas.
- **Réseau du conteneur de la suite** (point 8.1) : s'il ne peut pas joindre l'API par la résolution locale ([2.3](002-03-box-dns-et-resolution-locale.md)), on lui donne la même ligne `AddHost=` qu'au relais de préproduction, jamais une adresse de plus dans `API_RELAY_ALLOWED_IPS`.
- **Après le jalon** : la même suite, le même `sdk-e2e` et le même rapport servent à la recette [6.4](006-04-recette-de-preproduction.md) et au go de [6.5](006-05-bascule-de-production.md), sans nouvel outil.
