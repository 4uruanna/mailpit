# Jalon 1 — Cadrage et fondations

> **Statut** : à faire · **Dépend de** : aucun · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, la V2 peut démarrer sans pari : les décisions D1 à D30 sont validées ou amendées, par des essais pour les plus risquées et par l'utilisateur pour les autres, le contrat HTTP `/v1` est écrit et vérifié par une suite qui passe à 100 % contre l'API PHP, un corpus de mails fixe ce que produit la chaîne V1, le socle Elixir compile en CI à côté des jobs V1, et les règles de bascule sont chiffrées. Aucun code V1 n'est modifié ni redéployé en production : le seul changement y est l'épinglage de l'image de Mailpit ([D27](001-01-decisions-architecture.md)), fait en [1.5](001-05-corpus-mime-de-reference.md) avec sa documentation.

## Contexte

La V2 remplace trois briques : Mailpit par Postfix, l'API PHP/Slim/MySQL et son Dashboard par Phoenix, le relais PHP par un relais Elixir. Le contrat `/v1` gelé ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)) permet de les remplacer une par une, sans « grand soir » :

```
Aujourd'hui   Internet ─25─► Mailpit ─webhook─► relais PHP ─HTTPS /v1─► API PHP (OVH Perso, MySQL)
Jalon 2       Internet ─25─► Postfix ─smtp─► Mailpit (127.0.0.1:1025) ─► relais PHP ─► API PHP
Jalon 6       Internet ─25─► Postfix ─► Mailpit ─► relais PHP ─HTTPS /v1─► API Phoenix (PostgreSQL)
Jalon 8       Internet ─25─► Postfix ─LMTP─► relais Elixir (spool) ─HTTPS /v1─► API Phoenix   (Mailpit retiré)
```

Ce jalon fixe ce dont les suivants dépendent. Le [jalon 2](002-postfix-en-frontal-de-mailpit.md) attend 1.1, 1.2 et 1.7 (1.5 pour 2.7) ; le [jalon 3](003-api-phoenix-socle-et-donnees.md) attend 1.1, 1.2, 1.3 et 1.6 ; le [jalon 4](004-api-phoenix-routes.md) attend 1.3 et 1.4 ; le [jalon 7](007-relais-elixir.md) attend 1.2 à 1.6. Pendant ce temps, toute la V1 reste en service, sans autre changement que cet épinglage : Mailpit ([Partie 1](../../../docs/mailpit/01-podman.md)), relais PHP ([relay/README.md](../../../relay/README.md)), API sur OVH ([api/README.md](../../../api/README.md)), SDK 0.1.0 ([sdk/README.md](../../../sdk/README.md)).

## Périmètre

**Inclus** :

- les décisions, les versions cibles, les variantes d'ordre et la grille d'hébergement ;
- les essais jetables sur Debian 13 ;
- la spécification du contrat, le registre des écarts, la suite boîte noire et son job CI contre l'API PHP ;
- le corpus MIME capturé avec Mailpit épinglé ;
- l'arborescence `v2/`, les squelettes `mix`, le workflow CI V2 et les images ;
- les règles de bascule, la matrice de compatibilité et le plan de communication.

**Exclu** (et où c'est traité) :

- toute installation en production : Postfix au [jalon 2](002-postfix-en-frontal-de-mailpit.md), serveur et PostgreSQL en [003-08](003-08-serveur-postgresql-et-sauvegardes.md) ;
- le code applicatif de l'API ([jalons 3](003-api-phoenix-socle-et-donnees.md) à [5](005-dashboard-phoenix.md)) et du relais ([jalon 7](007-relais-elixir.md)) ;
- la capture du corpus à travers Postfix ([002-07](002-07-corpus-a-travers-postfix.md)) ;
- l'adaptateur d'amorçage Phoenix de la suite ([004-11](004-11-compatibilite-sdk-et-parite.md)).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) | D1 à D30 en ADR courtes avec statut ; versions cibles ; variantes A et B ; grille d'hébergement ; accord écrit sur D1 et D4 | aucune |
| [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) | essais E1 à E7 joués sur Debian 13, mesures consignées, D6, D7, D8, D12, D14, D17, D21 validées ou amendées | 1.1 ; 1.5 (lot de 20 cas) pour E4 |
| [1.3 — Spécification du contrat V1](001-03-specification-du-contrat-v1.md) | `v2/contract/` : routes du relais et développeurs, `errors.json`, extension `GET /v1/relay/domains`, registre des écarts EC-01 à EC-30 (EC-15 à EC-30 réservés) | 1.1 |
| [1.4 — Suite de contrat exécutable](001-04-suite-de-contrat-executable.md) | `v2/contract/suite/` (TypeScript, Vitest), adaptateur PHP, tests du SDK branchés, job `contract-v1` vert | 1.3 ; 1.6 pour le job CI |
| [1.5 — Corpus MIME de référence](001-05-corpus-mime-de-reference.md) | `v2/contract/corpus/` : au moins 60 cas et leur sortie V1, Mailpit épinglé ([D27](001-01-decisions-architecture.md)) | 1.1 |
| [1.6 — Socle Elixir et CI](001-06-socle-elixir-et-ci.md) | `v2/.tool-versions`, squelettes `v2/api` et `v2/relay`, workflow `Tests V2`, images Debian 13 | 1.1 |
| [1.7 — Stratégie de bascule et communication](001-07-strategie-de-bascule-et-communication.md) | règles communes, go/no-go chiffrés, matrice V1/V2 par jalon, plan de communication | 1.1 ; 1.3 (registre) pour le contrôle final de cohérence |

Ordre conseillé : 1.1 ; puis 1.2 (sauf E4), 1.3, 1.5, 1.6 et 1.7 en parallèle ; enfin E4, dès le lot de 20 cas de 1.5, et 1.4, dès que 1.3 et 1.6 sont faits.

## Critères de sortie

- [ ] D1 à D30 écrites dans 1.1, chacune « validée » ou « amendée » (par l'essai qui la concerne, par l'accord de l'utilisateur, ou à la relecture commune pour les autres) ; accord écrit de l'utilisateur sur D1 (variante A ou B) et D4.
- [ ] E1 à E7 joués, tableau des résultats rempli ; aucun code d'essai dans `main`.
- [ ] Les huit routes `/v1` spécifiées ; 100 % des textes de `errors.json` retrouvés dans `api/src`.
- [ ] Registre des écarts : EC-01 à EC-30 présents, chacun avec sa décision et le jalon où il devient visible.
- [ ] Job `contract-v1` vert : 100 % des cas rapides « V1 et V2 » et « V1 seulement » contre l'API PHP ; `sdk-e2e` vert.
- [ ] Corpus d'au moins 60 cas ; une nouvelle capture redonne les fichiers versionnés après normalisation.
- [ ] Workflow `Tests V2` vert sur la branche principale ; jobs V1 `api`, `relay`, `sdk` inchangés et verts.
- [ ] Critères go/no-go des jalons 2, 6 et 8 écrits en 1.7 avec leurs valeurs (7 jours d'observation, aucun `status=bounced` hors courrier local `relay=none` expliqué, suite à 100 %, comptages de reprise identiques, `failed/` vide ou expliqué, coexistence du jalon 8 bornée à 14 jours).
- [ ] Production V1 : aucun code V1 déployé pendant le jalon ; seuls changements, l'image de Mailpit épinglée ([D27](001-01-decisions-architecture.md)) avec la documentation des Parties 1 et 5, et le compte d'essai de E5, supprimé aussitôt.

## Risques et parades

| Risque | Parade |
|---|---|
| Un essai invalide une décision tardivement (LMTP de `gen_smtp`, collation ICU, `$2y$`) | Essais avant tout code applicatif (1.2) ; repli écrit pour chaque essai |
| Spécification fausse parce que recopiée du README | Textes tirés du code ; script de contrôle de `errors.json` ; relecture croisée |
| Suite verte contre PHP mais dépendante de détails PHP (ordre des clés, `php -S`) | JSON décodé comparé ; cas « V1 seulement » marqués ; cas `apache` exclus de `php -S` |
| Mise à jour automatique de Mailpit pendant la capture du corpus | Image épinglée dès 1.5 ([D27](001-01-decisions-architecture.md)) |
| Données personnelles dans le corpus ou dans les essais | Mails synthétiques ou anonymisés par un script relu ; compte d'essai temporaire pour E5 |
| Jalon de cadrage qui s'étire sans livrable | Chaque étape livre un fichier ou un job vérifiable ; 1.3, 1.5, 1.6 et 1.7 en parallèle |
| Socle V2 qui casse la CI V1 | Workflow V2 séparé ; jobs V1 inchangés et requis jusqu'à [009-04](009-04-retrait-du-code-v1.md) |

## Décisions

Toutes les décisions sont définies dans [1.1](001-01-decisions-architecture.md) et seulement là ; les autres étapes les citent sans les redéfinir. Elles sont « proposées » jusqu'à l'accord de l'utilisateur (D1, D4) ou jusqu'à l'essai de [1.2](001-02-essais-de-faisabilite.md) qui les concerne (D6, D7, D8, D12, D14, D17, D21). Les autres passent à « validée » ou « amendée » à la relecture commune de 1.1 avec l'utilisateur.

Décisions encore ouvertes à la fin du jalon, avec l'étape qui les tranche :

- port 80 pour l'API : [003-09](003-09-release-proxy-tls-et-preproduction.md) ;
- code de rejet hors domaine (550 ou 554) : [002-02](002-02-domaines-acceptes.md) ;
- `message_drop_headers` : [002-03](002-03-transport-vers-mailpit-et-file.md) ;
- liste exacte des domaines rendus par `GET /v1/relay/domains` : [004-10](004-10-route-des-domaines-acceptes.md) ;
- acceptation d'un sous-domaine à deux niveaux déclaré par une organisation (amendement de D20, EC-22) : [008-06](008-06-domaines-synchronises.md).
