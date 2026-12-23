# Jalon 1 — Cadrage et fondations

> **Statut** : à faire · **Dépend de** : aucun · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, la V2 peut démarrer sans pari : les décisions D1 à D30 sont écrites, avec l'accord de l'utilisateur consigné pour l'ordre des bascules, l'hébergement à la maison et le stockage de tout en PostgreSQL, et confirmées par huit essais pour les plus risquées ; le contrat HTTP `/v1` est écrit et vérifié par une suite qui passe à 100 % contre l'API PHP ; un corpus de mails fixe ce que produit la chaîne V1 ; le socle Elixir compile et se teste contre PostgreSQL en CI, à côté des jobs V1 ; les règles de bascule sont chiffrées. Aucun code V1 n'est modifié ni redéployé en production : le seul changement y est l'épinglage de l'image de Mailpit ([D27](001-01-decisions-architecture.md)), fait en [1.5](001-05-corpus-mime-de-reference.md) avec sa documentation.

## Contexte

La V2 remplace trois briques : Mailpit par Postfix, l'API PHP/Slim/MySQL et son Dashboard par Phoenix, le relais PHP par un relais Elixir. Trois choix de l'utilisateur la cadrent :

- **l'API d'abord, puis la réception** ([D1](001-01-decisions-architecture.md)) : Postfix ne se place jamais devant Mailpit ; Postfix et le relais Elixir remplacent ensemble Mailpit et le relais PHP, en une seule bascule ;
- **tout en PostgreSQL** ([D5](001-01-decisions-architecture.md)) : données de l'API, mails et pièces jointes ([D24](001-01-decisions-architecture.md)), file du relais ([D7](001-01-decisions-architecture.md)), domaines lus par Postfix ([D20](001-01-decisions-architecture.md)) ;
- **une machine à la maison** ([D4](001-01-decisions-architecture.md)) : une seule machine Debian 13, derrière la box, porte toute la V2 et sa préproduction ; OVH Perso n'héberge plus rien à la fin, la zone DNS reste chez OVH.

Le contrat `/v1` gelé ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)) permet ces deux bascules sans « grand soir » :

```
Aujourd'hui  Internet ─25─► Mailpit ─webhook─► relais PHP ─HTTPS /v1─► API PHP (OVH Perso, MySQL)
Jalon 6      Internet ─25─► Mailpit ─webhook─► relais PHP ─HTTPS /v1─► API Phoenix (maison, PostgreSQL)
Jalon 9      Internet ─25─► Postfix ─LMTP─► relais Elixir (file PostgreSQL) ─HTTPS /v1─► API Phoenix   (Mailpit retiré)
```

Ce jalon fixe ce dont les suivants dépendent. Le [jalon 2](002-machine-a-la-maison.md) (la machine) attend 1.1 et 1.7, ainsi que 1.2 pour 2.4, 1.5 pour 2.6 et 1.6 pour sa CI ; le [jalon 3](003-api-phoenix-socle-et-donnees.md) attend 1.1, 1.2, 1.3 et 1.6 ; le [jalon 4](004-api-phoenix-routes.md) attend 1.2 à 1.6 ; le [jalon 7](007-relais-elixir.md) attend 1.2 à 1.6 ; le [jalon 8](008-postfix-reception-et-livraison-au-relais.md) attend 1.2 et 1.5. Pendant ce temps, toute la V1 reste en service, sans autre changement que l'épinglage de Mailpit : Mailpit ([Partie 1](../../../docs/mailpit/01-podman.md)), relais PHP ([relay/README.md](../../../relay/README.md)), API sur OVH ([api/README.md](../../../api/README.md)), SDK 0.1.0 ([sdk/README.md](../../../sdk/README.md)).

## Périmètre

**Inclus** :

- les décisions, les versions cibles, les options d'ordre et l'hébergement retenu ;
- les essais jetables sur Debian 13, dont l'écriture d'un mail en PostgreSQL (E3) et la lecture des domaines par Postfix (E8) ;
- la spécification du contrat, le registre des écarts, la suite boîte noire et son job CI contre l'API PHP ;
- le corpus MIME capturé avec Mailpit épinglé ;
- l'arborescence `v2/` (dont `v2/server`), les squelettes `mix`, le workflow CI V2 avec ses services PostgreSQL, et les images ;
- les règles de bascule, la matrice de compatibilité et le plan de communication.

**Exclu** (et où c'est traité) :

- toute installation sur la machine : socle, PostgreSQL, sauvegardes et préproduction au [jalon 2](002-machine-a-la-maison.md), Postfix au [jalon 8](008-postfix-reception-et-livraison-au-relais.md) ;
- le code applicatif de l'API ([jalons 3](003-api-phoenix-socle-et-donnees.md) à [5](005-dashboard-phoenix.md)) et du relais ([jalon 7](007-relais-elixir.md)) ;
- la capture du corpus à travers Postfix ([8.7](008-07-corpus-a-travers-postfix.md)) ;
- l'adaptateur d'amorçage Phoenix de la suite ([4.1](004-01-authentification-du-relais.md)).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) | D1 à D30 en ADR courtes avec statut ; versions cibles (dont `postfix-pgsql`) ; options d'ordre ; hébergement retenu ; accès à Internet, matériel et lieu de Mailpit contrôlés avant toute autre étape ; accord de l'utilisateur consigné sur D1, D4 et le stockage en base | aucune |
| [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) | essais E1 à E8 joués sur Debian 13, mesures consignées ; D6, D8, D12, D14, D17, D21 validées ou amendées, modalités de D5, D7, D20, D24 confirmées ou amendées | 1.1 ; 1.5 (lot de 20 cas) pour E4 |
| [1.3 — Spécification du contrat V1](001-03-specification-du-contrat-v1.md) | `v2/contract/` : routes du relais et développeurs, `errors.json`, registre des écarts EC-01 à EC-37 | 1.1 |
| [1.4 — Suite de contrat exécutable](001-04-suite-de-contrat-executable.md) | `v2/contract/suite/` (TypeScript, Vitest), adaptateur PHP, tests du SDK branchés, job `contract-v1` vert | 1.3 ; 1.6 pour le job CI |
| [1.5 — Corpus MIME de référence](001-05-corpus-mime-de-reference.md) | `v2/contract/corpus/` : au moins 60 cas et leur sortie V1, Mailpit épinglé ([D27](001-01-decisions-architecture.md)) | 1.1 |
| [1.6 — Socle Elixir et CI](001-06-socle-elixir-et-ci.md) | `v2/.tool-versions`, arborescence avec `v2/server`, squelettes `v2/api` et `v2/relay`, workflow `Tests V2` avec services PostgreSQL, images Debian 13 | 1.1 |
| [1.7 — Stratégie de bascule et communication](001-07-strategie-de-bascule-et-communication.md) | règles R1 à R12, go/no-go chiffrés des jalons 6 et 9, matrice V1/V2 par jalon, plan de communication | 1.1 ; 1.3 (registre) pour le contrôle final de cohérence |

Ordre conseillé : 1.1, qui commence par le contrôle bloquant de l'accès à Internet (point 2) ; puis 1.2 (sauf E4), 1.3, 1.5, 1.6 et 1.7 en parallèle ; enfin E4, dès le lot de 20 cas de 1.5, et 1.4, dès que 1.3 et 1.6 sont faits.

## Critères de sortie

- [ ] D1 à D30 écrites dans 1.1, chacune avec son statut ; accord de l'utilisateur consigné : D1 et D4 « validée », principe de D5, D7, D20 et D24 validé ; les autres « validée » ou « amendée » par leur essai ou à la relecture commune.
- [ ] IP publique fixe, absence de NAT partagé et port 25 entrant ouvert contrôlés en 1.1, avec date et résultat, ou D4 revue avec l'utilisateur.
- [ ] E1 à E8 joués, tableau des résultats rempli ; modalités de D5, D7, D20 et D24 confirmées ou amendées ; aucun code d'essai dans `main`.
- [ ] Les huit routes `/v1` spécifiées ; 100 % des textes de `errors.json` retrouvés dans `api/src`.
- [ ] Registre des écarts : EC-01 à EC-37 présents (EC-30 marqué « supprimé »), chacun des autres avec sa décision et le jalon où il devient visible.
- [ ] Job `contract-v1` vert : 100 % des cas rapides « V1 et V2 » et « V1 seulement » contre l'API PHP ; `sdk-e2e` vert.
- [ ] Corpus d'au moins 60 cas ; une nouvelle capture redonne les fichiers versionnés après normalisation.
- [ ] Workflow `Tests V2` vert sur la branche principale, `v2-api` et `v2-relay` contre PostgreSQL ; jobs V1 `api`, `relay`, `sdk` inchangés et verts.
- [ ] Critères go/no-go des jalons 6 et 9 écrits en 1.7 avec leurs valeurs (7 jours d'observation, aucun `status=bounced` ni `status=expired` hors courrier local `relay=none` expliqué, suite à 100 %, comptages de reprise identiques, aucun mail en état `failed` dans la file du relais sans explication).
- [ ] Production V1 : aucun code V1 déployé pendant le jalon ; seuls changements, l'image de Mailpit épinglée ([D27](001-01-decisions-architecture.md)) avec la documentation des Parties 1 et 5, et le compte d'essai de E5, supprimé aussitôt.

## Risques et parades

| Risque | Parade |
|---|---|
| Un essai invalide une décision tardivement (LMTP de `gen_smtp`, collation ICU, `$2y$`, mail de 50 Mo en `bytea`, `proxy:pgsql:` dans Postfix) | Essais avant tout code applicatif (1.2) ; repli écrit pour chaque essai (morceaux de 1 Mio pour E3, `pgsql:` sans `proxy:` pour E8) |
| La machine à la maison ne convient pas : IP publique non fixe ou partagée, port 25 entrant bloqué par le fournisseur d'accès (à vérifier) | Contrôle bloquant de [1.1](001-01-decisions-architecture.md), avant toute autre étape, rejoué en [2.3](002-03-box-dns-et-resolution-locale.md) ; sinon D4 revue avec l'utilisateur |
| Spécification fausse parce que recopiée du README | Textes tirés du code ; script de contrôle de `errors.json` ; lecture à froid ([R12](001-07-strategie-de-bascule-et-communication.md)) |
| Suite verte contre PHP mais dépendante de détails PHP (ordre des clés, `php -S`) | JSON décodé comparé ; cas « V1 seulement » marqués ; cas `apache` exclus de `php -S` |
| Mise à jour automatique de Mailpit pendant la capture du corpus | Image épinglée dès 1.5 ([D27](001-01-decisions-architecture.md)) |
| Données personnelles dans le corpus ou dans les essais | Mails synthétiques ou anonymisés par un script relu ; compte d'essai temporaire pour E5 |
| Jalon de cadrage qui s'étire sans livrable | Chaque étape livre un fichier ou un job vérifiable ; 1.3, 1.5, 1.6 et 1.7 en parallèle |
| Socle V2 qui casse la CI V1 | Workflow V2 séparé ; jobs V1 inchangés et requis jusqu'à [10.4](010-04-retrait-du-code-v1.md) |

## Décisions

Toutes les décisions sont définies dans [1.1](001-01-decisions-architecture.md) et seulement là ; les autres étapes les citent sans les redéfinir. L'accord de l'utilisateur est acquis : D1 (l'API d'abord, puis la réception) et D4 (une machine à la maison) sont validées ; le principe de D5, D7, D20 et D24 (mails, pièces jointes, file du relais et domaines en PostgreSQL) est validé, leurs modalités attendent E1, E3 et E8. D6, D8, D12, D14, D17 et D21 attendent leur essai de [1.2](001-02-essais-de-faisabilite.md). Les autres passent à « validée » ou « amendée » à la relecture commune de 1.1 avec l'utilisateur.

Écartées en 1.1 : Postfix en frontal de Mailpit, la réception d'abord vers l'API PHP, tout en une bascule ; l'hébergement sur OVH Perso ou sur un VPS ; la file sur disque et les pièces jointes en fichiers.

Décisions encore ouvertes à la fin du jalon, avec l'étape qui les tranche :

- redirections de la box et résolution locale : [2.3](002-03-box-dns-et-resolution-locale.md) ;
- déménagement éventuel de Mailpit et du relais PHP : [2.2](002-02-reception-v1-sur-la-machine.md) ;
- budget disque et mémoire de PostgreSQL : [2.4](002-04-serveur-postgresql.md).

Déjà réglés par l'étape qui les porte : la vue `postfix_accepted_domains` rend tous les domaines déclarés, sans filtre, en une seule colonne `domain` ([4.10](004-10-vue-des-domaines-acceptes.md)) ; le code de rejet hors domaine est `550`, comme la V1 ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) ; `message_drop_headers` retire `content-length` et `resent-bcc` ([8.3](008-03-transport-lmtp-et-file.md), [D11](001-01-decisions-architecture.md)).
