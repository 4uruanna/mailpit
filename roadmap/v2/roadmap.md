# Roadmap V2 — Postfix, API Phoenix et relais Elixir

> **Statut** : à faire · Ce document est le sommaire de la V2. Chaque jalon a son fichier dans [`milestones/`](milestones/), et chaque étape le sien (`NNN-SS-….md`).

La V2 remplace les trois briques de la chaîne de réception, sans changer ce que voient les utilisateurs du Dashboard et du SDK [`amnesic-mail-sdk`](../../sdk/README.md) :

| Brique V1 | Remplacée par | Achevé au |
|---|---|---|
| [Mailpit](../../docs/mailpit.md) (réception SMTP, stockage, file d'attente du relais) | **Postfix** (réception SMTP) et le **spool** du relais (file d'attente, copie brute) | [Jalon 2](milestones/002-postfix-en-frontal-de-mailpit.md) (Postfix en frontal), [jalon 8](milestones/008-postfix-vers-le-relais-elixir.md) (Mailpit retiré) |
| [API PHP / Slim / MySQL](../../api/README.md) sur OVH Perso, et son Dashboard | **API Elixir + Phoenix**, PostgreSQL, sur un serveur Debian 13 | [Jalon 6](milestones/006-bascule-de-l-api.md) |
| [Relais PHP](../../relay/README.md) (Mailpit → API) | **Relais Elixir** (Postfix → LMTP → spool → API) | [Jalon 8](milestones/008-postfix-vers-le-relais-elixir.md) |

## Principe : une bascule par brique, toujours réversible

Le contrat HTTP `/v1` de la V1 est **gelé** : celui entre le relais et l'API, et celui des routes développeurs qu'utilise le SDK. C'est la couture qui permet de remplacer les briques une par une, sans « grand soir ». Chaque jalon de bascule a sa préproduction, ses critères chiffrés et un retour arrière répété avant d'être utilisé.

```
Aujourd'hui   Internet ─25─► Mailpit ─webhook─► relais PHP ─HTTPS /v1─► API PHP (OVH Perso, MySQL)
Jalon 2       Internet ─25─► Postfix ─smtp─► Mailpit (127.0.0.1:1025) ─► relais PHP ─► API PHP
Jalon 6       Internet ─25─► Postfix ─► Mailpit ─► relais PHP ─HTTPS /v1─► API Phoenix (PostgreSQL)
Jalon 8       Internet ─25─► Postfix ─LMTP─► relais Elixir (spool) ─HTTPS /v1─► API Phoenix   (Mailpit retiré)
```

- **L'ordre suit la demande** : Postfix d'abord, en frontal de Mailpit ; puis l'API ; puis le relais, qui achève le retrait de Mailpit. Mailpit reste en service jusqu'au jalon 8 : c'est le filet qui permet de rejouer les mails pendant la bascule de l'API. La variante « relais avant l'API » est décrite et écartée dans [001-01](milestones/001-01-decisions-architecture.md).
- **Le relais Elixir se développe en parallèle** des jalons 3 à 6 : le contrat étant gelé, il se teste contre une fausse API, l'API PHP et l'API Phoenix. Sa clôture attend l'API Phoenix de préproduction ; sa mise en production (jalon 8), la clôture du jalon 6.
- **Postfix permet de basculer domaine par domaine** et d'isoler une chaîne de préproduction sur `preprod.test.mondomaine.fr` dès le jalon 2.
- **Aucun mail perdu, aucun rebond** : à chaque étage, un mail n'est acquitté qu'une fois écrit durablement à l'étage suivant ; aucun étage interne ne répond `5xx` après acceptation par Postfix ; le serveur n'envoie jamais de mail vers Internet.

## Décisions d'architecture

Les 30 décisions (D1 à D30) sont détaillées, avec leurs alternatives écartées, dans [001-01 — Décisions d'architecture](milestones/001-01-decisions-architecture.md). Elles restent « proposées » jusqu'aux [essais de faisabilité](milestones/001-02-essais-de-faisabilite.md) et à leur relecture avec l'utilisateur. Les principales :

| Sujet | Décision |
|---|---|
| Contrat | `/v1` gelé ; écarts inévitables tenus dans un registre ([001-03](milestones/001-03-specification-du-contrat-v1.md)) ; SDK 0.1.0 et jetons `mpt_` existants inchangés |
| Base | PostgreSQL, reprise des données MySQL ; collation insensible à la casse et aux accents pour les seuls identifiants et noms uniques |
| Relais ↔ Postfix | LMTP sur socket Unix ; spool durable dans le relais (file d'attente, copie brute, compteurs) ; jamais de `5xx` |
| Identité d'un mail | ID déterministe (empreinte du brut et des destinataires), `Created` strictement croissant à la milliseconde |
| Dashboard | Rendu serveur Phoenix sans LiveView, CSP stricte, fonctionne sans JavaScript ; sessions côté serveur |
| Hébergement | Serveur Debian 13, un seul nœud, Podman Quadlet comme en V1 ; choix VPS ou serveur de mails selon des critères écrits |
| Domaines acceptés | Domaine de test et un niveau de sous-domaine (deux s'il est déclaré par une organisation), plus les domaines externes des organisations, synchronisés depuis l'API au jalon 8 |

## Jalons

| Jalon | Livrable | Dépend de |
|---|---|---|
| [1 — Cadrage et fondations](milestones/001-cadrage-et-fondations.md) | Décisions D1 à D30 validées, essais de faisabilité, contrat `/v1` écrit et vérifié par une suite 100 % verte contre l'API PHP, corpus MIME de référence, socle Elixir en CI, règles de bascule chiffrées | — |
| [2 — Postfix en frontal de Mailpit](milestones/002-postfix-en-frontal-de-mailpit.md) | Postfix tient le port 25 et livre à Mailpit ; aucun mail ne sort du serveur ; chaîne de préproduction sur `preprod.test.mondomaine.fr` ; 7 jours d'observation | 1.1, 1.2, 1.7 (1.5 pour 2.7) |
| [3 — API Phoenix : socle, données et hébergement](milestones/003-api-phoenix-socle-et-donnees.md) | Application Phoenix en préproduction : PostgreSQL migré et sauvegardé, règles transverses du contrat, rétention, release, proxy et TLS ; routes métier en `501` | 1.1, 1.2, 1.3, 1.6 (2.6 pour 3.9) |
| [4 — API Phoenix : routes du relais et des développeurs](milestones/004-api-phoenix-routes.md) | Toutes les routes `/v1` du relais et des développeurs, plus `GET /v1/relay/domains` ; suite de contrat et tests du SDK verts contre Phoenix | 3.1 à 3.6 (3.9 pour 4.11), 1.3, 1.4, 1.6 |
| [5 — Dashboard Phoenix](milestones/005-dashboard-phoenix.md) | Dashboard complet sous `/v1/app`, rendu serveur sans LiveView, sessions côté serveur, chaque test V1 porté en ExUnit | Jalon 3 ; 4.5, 4.6, 4.8 |
| [6 — Bascule de l'API vers Phoenix](milestones/006-bascule-de-l-api.md) | `api.mondomaine.fr` servi par Phoenix ; données reprises, jetons `mpt_` et mots de passe valides ; OVH supprimé après 7 jours d'observation | Jalons 4 et 5 ; 3.8, 3.9, 2.6 |
| [7 — Relais Elixir](milestones/007-relais-elixir.md) | Release OTP du relais : serveur LMTP, spool durable, worker vers `/v1`, parité du corpus, tests de pannes ; développé en parallèle des jalons 3 à 6 | 1.2 à 1.6 ; 2.7, 2.8, 4.5 ; clos après 3.9, 4.11 et 5.9 |
| [8 — Postfix livre au relais Elixir, retrait de Mailpit](milestones/008-postfix-vers-le-relais-elixir.md) | Chaîne Postfix → LMTP → relais Elixir → API Phoenix, basculée domaine par domaine ; Mailpit et relais PHP retirés ; domaines acceptés synchronisés avec l'API | Jalons 2 et 7 ; 5.9 ; clôture du jalon 6 pour les paliers de production et 8.6 |
| [9 — Documentation, retrait de la V1 et clôture](milestones/009-documentation-retrait-v1-et-cloture.md) | V2 rangée à la racine du dépôt, code PHP sous l'étiquette `v1-final`, tutoriel d'installation vérifié à blanc, SDK 0.1.1, étiquette `v2.0.0`, bilan | Jalons 6 et 8 |

Les dépendances fines (par étape) sont dans l'en-tête de chaque jalon. En résumé :

```
J1 ─┬─► J2 ─────────────────────────────────┐
    ├─► J3 ─► J4 ─► J5 ─► J6 ───────────────┼─► J8 ─► J9
    └─► J7  (en parallèle des jalons 3 à 6) ┘
```

Le jalon 6 attend aussi la chaîne de préproduction du jalon 2 ([2.6](milestones/002-06-chaine-de-preproduction.md)). Le relais Elixir (jalon 7) se développe en parallèle des jalons 3 à 6, contre une fausse API puis l'API PHP. Il ne se clôt qu'une fois l'API Phoenix de préproduction ([3.9](milestones/003-09-release-proxy-tls-et-preproduction.md)), le job de contrat contre Phoenix ([4.11](milestones/004-11-compatibilite-sdk-et-parite.md)) et la page Statut par relais ([5.9](milestones/005-09-utilisateurs-et-page-statut.md)) disponibles. Sa mise en production (paliers du jalon 8) attend la clôture du jalon 6 : une seule brique change à la fois ([1.7](milestones/001-07-strategie-de-bascule-et-communication.md)).

## Étapes par jalon

### [Jalon 1 — Cadrage et fondations](milestones/001-cadrage-et-fondations.md)

| Étape | Taille |
|---|---|
| [1.1 — Décisions d'architecture](milestones/001-01-decisions-architecture.md) | M |
| [1.2 — Essais de faisabilité](milestones/001-02-essais-de-faisabilite.md) | M |
| [1.3 — Spécification du contrat V1](milestones/001-03-specification-du-contrat-v1.md) | L |
| [1.4 — Suite de contrat exécutable](milestones/001-04-suite-de-contrat-executable.md) | L |
| [1.5 — Corpus MIME de référence](milestones/001-05-corpus-mime-de-reference.md) | L |
| [1.6 — Socle Elixir et CI](milestones/001-06-socle-elixir-et-ci.md) | M |
| [1.7 — Stratégie de bascule et communication](milestones/001-07-strategie-de-bascule-et-communication.md) | M |

### [Jalon 2 — Postfix en frontal de Mailpit](milestones/002-postfix-en-frontal-de-mailpit.md)

| Étape | Taille |
|---|---|
| [2.1 — Installation et socle sans envoi](milestones/002-01-installation-et-socle-sans-envoi.md) | M |
| [2.2 — Domaines acceptés](milestones/002-02-domaines-acceptes.md) | M |
| [2.3 — Transport vers Mailpit et file](milestones/002-03-transport-vers-mailpit-et-file.md) | M |
| [2.4 — TLS et Certbot](milestones/002-04-tls-et-certbot.md) | S |
| [2.5 — Limites et protections](milestones/002-05-limites-et-protections.md) | M |
| [2.6 — Chaîne de préproduction](milestones/002-06-chaine-de-preproduction.md) | M |
| [2.7 — Corpus à travers Postfix](milestones/002-07-corpus-a-travers-postfix.md) | M |
| [2.8 — Supervision de la file](milestones/002-08-supervision-de-la-file.md) | S |
| [2.9 — CI de la configuration Postfix](milestones/002-09-ci-de-la-configuration-postfix.md) | M |
| [2.10 — Recette sur port d'essai](milestones/002-10-recette-sur-port-d-essai.md) | L |
| [2.11 — Procédure de retour arrière](milestones/002-11-procedure-de-retour-arriere.md) | S |
| [2.12 — Bascule, documentation et observation](milestones/002-12-bascule-documentation-et-observation.md) | L |

### [Jalon 3 — API Phoenix : socle, données et hébergement](milestones/003-api-phoenix-socle-et-donnees.md)

| Étape | Taille |
|---|---|
| [3.1 — Projet, configuration et journal](milestones/003-01-projet-configuration-et-journal.md) | M |
| [3.2 — HTTPS, en-têtes et IP cliente](milestones/003-02-https-en-tetes-et-ip-cliente.md) | M |
| [3.3 — Objets valeur et parseurs](milestones/003-03-objets-valeur-et-parseurs.md) | M |
| [3.4 — Schéma PostgreSQL](milestones/003-04-schema-postgresql.md) | L |
| [3.5 — Stockage des pièces jointes](milestones/003-05-stockage-des-pieces-jointes.md) | S |
| [3.6 — Rétention et maintenance](milestones/003-06-retention-et-maintenance.md) | M |
| [3.7 — Commandes de release](milestones/003-07-commandes-de-release.md) | M |
| [3.8 — Serveur PostgreSQL et sauvegardes](milestones/003-08-serveur-postgresql-et-sauvegardes.md) | M |
| [3.9 — Release, proxy, TLS et préproduction](milestones/003-09-release-proxy-tls-et-preproduction.md) | L |

### [Jalon 4 — API Phoenix : routes du relais et des développeurs](milestones/004-api-phoenix-routes.md)

| Étape | Taille |
|---|---|
| [4.1 — Authentification du relais](milestones/004-01-authentification-du-relais.md) | M |
| [4.2 — Validation et limites de taille](milestones/004-02-validation-et-limites-de-taille.md) | L |
| [4.3 — Enregistrement idempotent](milestones/004-03-enregistrement-idempotent.md) | L |
| [4.4 — Réception des pièces](milestones/004-04-reception-des-pieces.md) | M |
| [4.5 — Ping de santé](milestones/004-05-ping-de-sante.md) | S |
| [4.6 — Jetons et portée](milestones/004-06-jetons-et-portee.md) | M |
| [4.7 — Limite de requêtes](milestones/004-07-limite-de-requetes.md) | M |
| [4.8 — Routes développeurs](milestones/004-08-routes-developpeurs.md) | L |
| [4.9 — Attente `wait` et `since`](milestones/004-09-attente-wait-et-since.md) | L |
| [4.10 — Route des domaines acceptés](milestones/004-10-route-des-domaines-acceptes.md) | S |
| [4.11 — Compatibilité SDK et parité](milestones/004-11-compatibilite-sdk-et-parite.md) | M |

### [Jalon 5 — Dashboard Phoenix](milestones/005-dashboard-phoenix.md)

| Étape | Taille |
|---|---|
| [5.1 — Gabarit, design system et sécurité](milestones/005-01-gabarit-design-system-et-securite.md) | M |
| [5.2 — Sessions, CSRF et flash](milestones/005-02-sessions-csrf-et-flash.md) | M |
| [5.3 — Droits et périmètre](milestones/005-03-droits-et-perimetre.md) | M |
| [5.4 — Connexion, inscription et mots de passe](milestones/005-04-connexion-inscription-et-mots-de-passe.md) | L |
| [5.5 — Accueil et mails](milestones/005-05-accueil-et-mails.md) | L |
| [5.6 — Organisations, domaines et membres](milestones/005-06-organisations-domaines-et-membres.md) | M |
| [5.7 — Équipes, listes et abonnements](milestones/005-07-equipes-listes-et-abonnements.md) | L |
| [5.8 — Jetons de liste](milestones/005-08-jetons-de-liste.md) | M |
| [5.9 — Utilisateurs et page Statut](milestones/005-09-utilisateurs-et-page-statut.md) | L |
| [5.10 — Documentation intégrée](milestones/005-10-documentation-integree.md) | M |

### [Jalon 6 — Bascule de l'API vers Phoenix](milestones/006-bascule-de-l-api.md)

| Étape | Taille |
|---|---|
| [6.1 — Préparation de la V1](milestones/006-01-preparation-de-la-v1.md) | M |
| [6.2 — Reprise des données](milestones/006-02-reprise-des-donnees.md) | L |
| [6.3 — Procédure de retour arrière](milestones/006-03-procedure-de-retour-arriere.md) | M |
| [6.4 — Recette de préproduction](milestones/006-04-recette-de-preproduction.md) | L |
| [6.5 — Bascule de production](milestones/006-05-bascule-de-production.md) | L |
| [6.6 — Documentation de l'API Phoenix](milestones/006-06-documentation-de-l-api-phoenix.md) | M |
| [6.7 — Retrait d'OVH](milestones/006-07-retrait-d-ovh.md) | S |

### [Jalon 7 — Relais Elixir](milestones/007-relais-elixir.md)

| Étape | Taille |
|---|---|
| [7.1 — Application, configuration et déploiement](milestones/007-01-application-configuration-et-deploiement.md) | M |
| [7.2 — Serveur LMTP](milestones/007-02-serveur-lmtp.md) | M |
| [7.3 — Spool durable](milestones/007-03-spool-durable.md) | L |
| [7.4 — En-têtes, adresses et encodages](milestones/007-04-en-tetes-adresses-et-encodages.md) | L |
| [7.5 — Arbre MIME, pièces et aperçu](milestones/007-05-arbre-mime-pieces-et-apercu.md) | L |
| [7.6 — Worker et client de l'API](milestones/007-06-worker-et-client-api.md) | L |
| [7.7 — Troncature](milestones/007-07-troncature.md) | M |
| [7.8 — Refus, archive et commandes](milestones/007-08-refus-archive-et-commandes.md) | M |
| [7.9 — Ping de santé](milestones/007-09-ping-de-sante.md) | M |
| [7.10 — Tests et CI](milestones/007-10-tests-et-ci.md) | L |

### [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](milestones/008-postfix-vers-le-relais-elixir.md)

| Étape | Taille |
|---|---|
| [8.1 — Transport LMTP et file](milestones/008-01-transport-lmtp-et-file.md) | M |
| [8.2 — Bascule progressive par domaine](milestones/008-02-bascule-progressive-par-domaine.md) | L |
| [8.3 — Recette de bout en bout](milestones/008-03-recette-de-bout-en-bout.md) | M |
| [8.4 — Import depuis Mailpit](milestones/008-04-import-depuis-mailpit.md) | M |
| [8.5 — Retrait de Mailpit et du relais PHP](milestones/008-05-retrait-de-mailpit-et-du-relais-php.md) | M |
| [8.6 — Domaines synchronisés](milestones/008-06-domaines-synchronises.md) | M |
| [8.7 — Documentation du relais et textes](milestones/008-07-documentation-du-relais-et-textes.md) | M |

### [Jalon 9 — Documentation, retrait de la V1 et clôture](milestones/009-documentation-retrait-v1-et-cloture.md)

| Étape | Taille |
|---|---|
| [9.1 — Tutoriel d'installation V2](milestones/009-01-tutoriel-d-installation-v2.md) | L |
| [9.2 — README et documentation de référence](milestones/009-02-readme-et-documentation-de-reference.md) | M |
| [9.3 — SDK et utilisateurs](milestones/009-03-sdk-et-utilisateurs.md) | S |
| [9.4 — Retrait du code V1](milestones/009-04-retrait-du-code-v1.md) | M |
| [9.5 — Bilan et suites](milestones/009-05-bilan-et-suites.md) | S |

## Fin de la V2

La V2 est terminée quand toutes ces conditions sont réunies :

- la production tourne sur Internet → Postfix → relais Elixir → API Phoenix ; Mailpit, le relais PHP, l'API PHP et l'hébergement OVH sont retirés ;
- la suite de contrat ([1.4](milestones/001-04-suite-de-contrat-executable.md)) est 100 % verte contre la production ; le SDK 0.1.0 fonctionne sans changement ; les jetons `mpt_` et les mots de passe de la V1 restent valides ;
- les trois fenêtres d'observation (jalons 2, 6 et 8) sont closes sans mail perdu ni rebond, mesures à l'appui ;
- chaque différence visible avec la V1 est inscrite au registre des écarts ([1.3](milestones/001-03-specification-du-contrat-v1.md)) et a été annoncée selon le plan de communication ([1.7](milestones/001-07-strategie-de-bascule-et-communication.md)) ;
- le dépôt ne contient plus que la V2, le tutoriel d'installation a été suivi à blanc sur un Debian 13 neuf, et l'étiquette `v2.0.0` est posée ([jalon 9](milestones/009-documentation-retrait-v1-et-cloture.md)).

## Ce qui attend une décision

Rien n'est encore tranché : toutes les décisions sont « proposées ». Avant de lancer le jalon 2 :

- **D1, ordre des bascules** : la variante A (Postfix → API → relais) est proposée, et la variante B (Postfix et relais Elixir d'abord, API ensuite) écartée. Les deux sont comparées dans [1.1](milestones/001-01-decisions-architecture.md). L'accord de l'utilisateur est attendu.
- **D4, hébergement de l'API** : OVH Perso n'exécute pas Elixir. L'API va sur le même VPS que Postfix si le serveur de mails est un VPS, sinon sur un VPS séparé. La grille est à remplir avec la situation réelle du serveur ([1.1](milestones/001-01-decisions-architecture.md)).
- **Décisions suspendues à un essai** (D6, D7, D8, D12, D14, D17, D21) : elles sont confirmées ou amendées par les essais E1 à E7 sur Debian 13 ([1.2](milestones/001-02-essais-de-faisabilite.md)).
- **Faits marqués « (à vérifier) »** dans les étapes : versions des paquets de Debian 13, options exactes de Postfix, de Mailpit et des bibliothèques Elixir. Chacun est rattaché à l'essai, au banc ou à la recette qui le confirme.

## Lire la roadmap

- **Numérotation** : `NNN-….md` est un jalon, `NNN-SS-….md` une étape. Dans le texte, « 2.7 » désigne l'étape `002-07`.
- **Gabarits** : un jalon donne son objectif, son contexte, son périmètre, ses étapes, ses critères de sortie, ses risques et ses décisions. Une étape donne son objectif, l'existant V1, le travail, les comportements à préserver, les tests, les critères d'acceptation et les points d'attention.
- **Statut** : `à faire`, `en cours` ou `fait`, dans l'en-tête du sommaire et de chaque jalon. L'en-tête d'une étape donne son jalon, ses dépendances et sa taille. **Taille** : S, M ou L, une taille relative et non une durée. La roadmap ne donne pas de dates : l'ordre et les dépendances suffisent.
- **Renvois** : `D7` renvoie aux décisions de [1.1](milestones/001-01-decisions-architecture.md), `E3` aux essais de [1.2](milestones/001-02-essais-de-faisabilite.md), `EC-08` au registre des écarts de [1.3](milestones/001-03-specification-du-contrat-v1.md). Les identifiants comme `MSG-14`, `DAT-CNX-01` ou « inventaire 04 » renvoient à l'[inventaire de la V1](inventaire/README.md).
- **Valeurs d'exemple** : `mondomaine.fr`, `test.mondomaine.fr`, `IP_DU_SERVEUR`, comme dans le [tutoriel V1](../../docs/mailpit.md). Aucun secret n'apparaît dans la roadmap.
- **« (à vérifier) »** signale un fait technique qui n'a pas pu être confirmé en rédigeant. Il faut le confirmer avant de s'en servir.
