# Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit

> **Statut** : à faire · **Dépend de** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md), [Jalon 7 — Relais Elixir](007-relais-elixir.md), [5.9](005-09-utilisateurs-et-page-statut.md) ; [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) clos (fenêtre d'observation close) pour les paliers de production et pour [8.6](008-06-domaines-synchronises.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, la chaîne de production est : Internet → Postfix → relais Elixir (LMTP sur socket Unix) → API Phoenix. Chaque mail accepté par Postfix est écrit dans le spool du relais avant le `250`, puis enregistré dans l'API avec un ID de 26 caractères ([D9](001-01-decisions-architecture.md)) et un `Created` posé à la remise au relais ([D10](001-01-decisions-architecture.md)). Mailpit et le relais PHP sont retirés du serveur, et le jeton `php-prod` est révoqué. Les domaines d'organisation acceptés par Postfix suivent ceux de l'API. La documentation d'exploitation du relais remplace les Parties 7 et 8 du tutoriel V1.

## Contexte

Après le [jalon 6](006-bascule-de-l-api.md), la production est : Postfix → Mailpit (`127.0.0.1:1025`) → relais PHP (libellé et jeton `php-prod`) → API Phoenix. Le [jalon 7](007-relais-elixir.md) a construit le relais Elixir. Il l'a testé en CI contre un vrai Postfix en conteneur ([7.10](007-10-tests-et-ci.md)), mais sans trafic réel. Ce jalon le met en service, domaine par domaine (R5 de [1.7](001-07-strategie-de-bascule-et-communication.md)), puis retire ce qu'il remplace.

La garde durable du mail passe de Mailpit au spool du relais ([D7](001-01-decisions-architecture.md), [D29](001-01-decisions-architecture.md)). Quand le relais ne répond pas, la file Postfix sert de simple tampon : `soft_bounce` par service, jamais de rebond ([D8](001-01-decisions-architecture.md)). Mailpit reste épinglé ([D27](001-01-decisions-architecture.md)) et en service jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md). La procédure de retour arrière de [2.11](002-11-procedure-de-retour-arriere.md) reste donc applicable jusque-là.

Les règles R1 à R11 de [1.7](001-07-strategie-de-bascule-et-communication.md) s'appliquent : préproduction d'abord, retour arrière répété, go/no-go chiffré, journal de bascule, point de non-retour annoncé à J-7. Les critères de go, de sortie et de retour arrière du jalon 8 sont dans la grille de 1.7. Ce jalon ne décrit que leur application.

Le contrat `/v1` ne change pas. Pour les domaines basculés, des écarts déjà inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md) deviennent visibles : le format de l'ID (EC-09), l'origine de `Created` (EC-10), le mail de plus de 1000 pièces déclaré au lieu d'être refusé (EC-14) et le `Received` de Mailpit absent de `headers`, avec un `size` plus petit d'autant (EC-20, mesuré en [8.3](008-03-recette-de-bout-en-bout.md)). Une coupure de la session LMTP entre les réponses à deux destinataires fait relivrer l'un d'eux : un mail de plus, avec un autre ID (EC-30, [D9](001-01-decisions-architecture.md), testé en [7.10](007-10-tests-et-ci.md)). S'y ajoutent les écarts de `snippet` ou d'en-têtes mesurés par la parité (8.3), les nouveaux sous le numéro libre suivant du registre (EC-31 et au-delà), le sous-domaine à deux niveaux accepté s'il est déclaré (EC-22, [8.6](008-06-domaines-synchronises.md)) et un écart temporaire de coexistence : un mail adressé à deux domaines devient deux mails, chacun avec un `Bcc` partiel (EC-21, clos au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md)). EC-23, ouvert au jalon 2 (mail retenu par Postfix absent de `pending`), est clos quand le relais Elixir compte la file Postfix ([7.9](007-09-ping-de-sante.md)).

## Périmètre

**Inclus** :
- services LMTP `amnesic` et `amnesic_preprod`, sockets, réglages de file, vidage de la file au démarrage du relais, configuration du relais ajoutée à la sauvegarde de [2.12](002-12-bascule-documentation-et-observation.md), `preprod.test.mondomaine.fr` en LMTP ([8.1](008-01-transport-lmtp-et-file.md)) ;
- bascule par paliers (domaine de test dédié, domaines d'organisation, base), libellés et jetons par relais, parité et retour arrière par domaine ([8.2](008-02-bascule-progressive-par-domaine.md)) ;
- Partie 8 rejouée sur la chaîne réelle, cas propres à la V2, parité du corpus sur le serveur ([8.3](008-03-recette-de-bout-en-bout.md)) ;
- reprise dans le spool des mails relayés ou refusés que Mailpit garde encore, critères de vidange ([8.4](008-04-import-depuis-mailpit.md)) ;
- retrait de Mailpit, du relais PHP et de leurs restes ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)) ;
- domaines d'organisation synchronisés depuis l'API ([8.6](008-06-domaines-synchronises.md)) ;
- documentation du relais, textes du Dashboard, communication ([8.7](008-07-documentation-du-relais-et-textes.md)).

**Exclu** (et où c'est traité) :
- code du relais (LMTP, spool, analyse MIME, worker, commandes) : [Jalon 7](007-relais-elixir.md) ;
- nouveau tutoriel d'installation complet : [9.1](009-01-tutoriel-d-installation-v2.md) ;
- suppression de `relay/` et `api/` du dépôt, conteneurs Mailpit du banc `v2/postfix/banc/` (capture du corpus), abandon de `Mailpit-Label` ([D18](001-01-decisions-architecture.md)) : [9.4](009-04-retrait-du-code-v1.md) ;
- filtrage anti-spam : aucun ([D30](001-01-decisions-architecture.md)).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [8.1 — Transport LMTP et file](008-01-transport-lmtp-et-file.md) | Services `amnesic` et `amnesic_preprod` (`lmtp`, socket, `soft_bounce=yes`), limite de destinataires, vidage au démarrage du relais, sauvegarde complétée, scénarios CI, préproduction en LMTP | [Jalon 7](007-relais-elixir.md), [2.3](002-03-transport-vers-mailpit-et-file.md), [2.6](002-06-chaine-de-preproduction.md), [2.8](002-08-supervision-de-la-file.md), [2.9](002-09-ci-de-la-configuration-postfix.md) |
| [8.2 — Bascule progressive par domaine](008-02-bascule-progressive-par-domaine.md) | Jeton et libellé `elixir-prod`, paliers 1 à 3, contrôles de parité par palier, retour arrière d'un domaine chronométré, durée bornée | 8.1, 8.3 (préproduction), [Jalon 6](006-bascule-de-l-api.md), [5.9](005-09-utilisateurs-et-page-statut.md) |
| [8.3 — Recette de bout en bout](008-03-recette-de-bout-en-bout.md) | Phases 3 à 5 de la Partie 8 rejouées, Bcc, spool plein, perte du spool (non sauvegardé, [3.8](003-08-serveur-postgresql-et-sauvegardes.md)), rapport `rapport-jalon-8.md` | 8.1, [2.7](002-07-corpus-a-travers-postfix.md), [7.10](007-10-tests-et-ci.md) |
| [8.4 — Import depuis Mailpit](008-04-import-depuis-mailpit.md) | Commande `import-mailpit` (extraction, ingestion, vérification), relais PHP arrêté, critères de vidange vérifiés | 8.2 (palier 3), [7.3](007-03-spool-durable.md), [7.8](007-08-refus-archive-et-commandes.md) |
| [8.5 — Retrait de Mailpit et du relais PHP](008-05-retrait-de-mailpit-et-du-relais-php.md) | Point de non-retour annoncé, unités, volumes, image, réseau et règles ufw retirés, hook Certbot simplifié, jeton `php-prod` révoqué | 8.4, 8.3 (rapport), 8.7 (PR relue), au plus tôt 7 jours après le palier 3 |
| [8.6 — Domaines synchronisés](008-06-domaines-synchronises.md) | Fichier candidat écrit par le relais, unité `.path` de l'hôte qui valide, `postmap`, `postfix reload`, diff journalisé | [Jalon 6](006-bascule-de-l-api.md), [4.10](004-10-route-des-domaines-acceptes.md), [2.2](002-02-domaines-acceptes.md), 8.1 ; 8.2 (instance de production) pour la production |
| [8.7 — Documentation du relais et textes](008-07-documentation-du-relais-et-textes.md) | README de `v2/relay`, Parties 7 et 8 réécrites, textes relus, message du jalon 8 | 8.3, [7.8](007-08-refus-archive-et-commandes.md) ; textes de 8.4 et 8.6 à leur sortie ; terminée avec 8.5 |

**Ordre** :
1. 8.1, qui met la préproduction en LMTP (palier 0).
2. 8.3 en préproduction. L'API de préproduction est déjà Phoenix ([3.9](003-09-release-proxy-tls-et-preproduction.md)) : 8.1 et cette recette peuvent commencer dès la fin du jalon 7.
3. 8.2, palier 1 (domaine de test dédié), avec le sous-ensemble de production de 8.3.
4. 8.2, paliers 2 et 3.
5. 8.4, au moins 24 h après le palier 3 et tôt dans la fenêtre de 7 jours, tant que Mailpit garde les mails ; puis 8.5, au plus tôt 7 jours après le palier 3.

Les paliers de production attendent la clôture du jalon 6, fenêtre d'observation close (R4 de [1.7](001-07-strategie-de-bascule-et-communication.md)) : une seule brique change à la fois. Les jetons multiples ([4.1](004-01-authentification-du-relais.md)) et la page Statut par relais n'existent d'ailleurs qu'avec Phoenix. La préproduction (étapes 1 et 2 ci-dessus) peut commencer avant. La variante Elixir → PHP n'est pas prévue en production ([1.7](001-07-strategie-de-bascule-et-communication.md)). 8.6 avance en parallèle dès que le jalon 6 et 4.10 sont en production.

## Critères de sortie

- [ ] `postconf -n` et `postconf -M` du serveur sont égaux au gabarit `v2/postfix/`. `relay_transport` vise le service `amnesic`, et `transport_maps` ne contient plus que la ligne de préproduction. Le job `v2-postfix` est vert avec les scénarios LMTP de [8.1](008-01-transport-lmtp-et-file.md).
- [ ] Le rapport de parité du corpus sur le serveur réel (`v2/contract/corpus/rapport-jalon-8.md`, [8.3](008-03-recette-de-bout-en-bout.md)) ne contient aucun écart inexpliqué. Chaque écart expliqué renvoie au registre de [1.3](001-03-specification-du-contrat-v1.md).
- [ ] Pendant les 7 jours qui suivent le palier 3 :
  - aucune ligne `status=bounced` hors `relay=none` dans le journal de Postfix (grille de 1.7) ;
  - aucun mail accepté par Postfix absent de l'API après 15 minutes (contrôle de [8.2](008-02-bascule-progressive-par-domaine.md)) ;
  - aucune série de `452` ;
  - file Postfix vide pour le transport interne (grille de 1.7) : `transports.amnesic.pending` vaut 0 hors rafale dans `/run/amnesic/postfix-queue.json`, et les transports `mailpit` et `mailpit-preprod` ont disparu du fichier après [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md).
- [ ] `failed/` du relais est vide, ou chaque entrée est expliquée dans le journal de bascule, y compris les refus repris en [8.4](008-04-import-depuis-mailpit.md).
- [ ] Le nombre de mails importés en 8.4 est égal aux comptes `tag:relayed` et `tag:relay-failed` de Mailpit au moment de l'import, introuvables listés à part.
- [ ] Mailpit est resté 7 jours en lecture seule après le palier 3, puis a été retiré en [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), annoncé à J-7 (R9). Le jeton `php-prod` est absent de `API_RELAY_TOKENS`.
- [ ] La page Statut de production montre un seul relais « Connecté », `elixir-prod`. Au registre de [1.3](001-03-specification-du-contrat-v1.md), EC-21 et EC-23 sont marqués clos.
- [ ] Les deux archives de sauvegarde de [2.12](002-12-bascule-documentation-et-observation.md) couvrent le relais ([8.1](008-01-transport-lmtp-et-file.md)) et `amnesic-domains*` ([8.6](008-06-domaines-synchronises.md)), n'ont plus rien de Mailpit ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)), et leur restauration est essayée. Aucun mail n'y est ([D26](001-01-decisions-architecture.md)).
- [ ] [8.6](008-06-domaines-synchronises.md) est en service : un domaine ajouté dans le Dashboard est accepté par Postfix sans geste manuel.
- [ ] [8.7](008-07-documentation-du-relais-et-textes.md) est publiée. Le message du jalon 8 de [1.7](001-07-strategie-de-bascule-et-communication.md) est parti avant le palier 1 et a été rappelé avant le palier 2, avec la consigne A1.
- [ ] L'étiquette `v2-jalon-8` porte les notes de version (R6). Le journal de bascule (R11) est archivé.

## Risques et parades

| Risque | Parade |
|---|---|
| Socket injoignable depuis Postfix (chemin, droits, espace de noms d'utilisateurs de Podman) | Essai E2 de [1.2](001-02-essais-de-faisabilite.md), test de droits et préproduction d'abord ([8.1](008-01-transport-lmtp-et-file.md)) |
| Mail découpé en plusieurs livraisons LMTP (50 destinataires par défaut) : Bcc partiel, doublons | `amnesic_destination_recipient_limit = $smtpd_recipient_limit` dans `main.cf`, test à 60 destinataires ([8.1](008-01-transport-lmtp-et-file.md)) |
| `5xx` du relais (bogue) changé en rebond | `soft_bounce=yes` sur les services `amnesic*`, contrôlé en CI ; relais forcé à répondre `550` en test ([D8](001-01-decisions-architecture.md)) |
| Mail perdu entre l'écriture et le `250`, ou doublon après une coupure | Spool synchronisé avant le `250` ([7.3](007-03-spool-durable.md)), ID dérivé du brut et des destinataires ([D9](001-01-decisions-architecture.md)) ; `kill -9` rejoué en [8.3](008-03-recette-de-bout-en-bout.md) ; coupure entre deux réponses de destinataires : un mail de plus, jamais de perte (EC-30, [7.10](007-10-tests-et-ci.md)) |
| Spool plein | `RELAY_SPOOL_MIN_FREE` → `452`, donc mail gardé par Postfix ; supervision de [2.8](002-08-supervision-de-la-file.md) ; test en 8.3 |
| Écart d'analyse MIME découvert après la bascule d'une organisation | Parité du corpus avant le palier 1 ; organisations les moins actives d'abord ; retour arrière par domaine en quelques minutes ([8.2](008-02-bascule-progressive-par-domaine.md)) |
| Retour arrière qui arrête le relais Elixir avec des mails dans son spool | Ordre imposé : retirer l'entrée, `postfix reload`, attendre `pending = 0`, puis seulement arrêter ([8.2](008-02-bascule-progressive-par-domaine.md)) |
| Mail adressé à deux domaines pendant la coexistence : deux mails, Bcc partiel (EC-21) | Groupes de domaines qui s'écrivent basculés ensemble ; cas testé exprès et annoncé ; coexistence bornée ([8.2](008-02-bascule-progressive-par-domaine.md)) |
| Copie brute des mails du relais PHP perdue au retrait de Mailpit | Import dans l'archive et `failed/` avant 8.5 ([8.4](008-04-import-depuis-mailpit.md)) |
| Horloge du relais en retard : `Created` faux ou ordre cassé | [D10](001-01-decisions-architecture.md) : `Created` strictement croissant, WARN au-delà d'1 s d'écart avec l'API ; rafale contrôlée en 8.3 |
| Coexistence qui s'éternise, mêlée à d'autres changements | Durée bornée et gel des autres changements de production pendant la progression ([8.2](008-02-bascule-progressive-par-domaine.md), R4) |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D7](001-01-decisions-architecture.md), [D8](001-01-decisions-architecture.md) et [D21](001-01-decisions-architecture.md) : LMTP sur socket, spool durable, jamais de `5xx` ;
- [D9](001-01-decisions-architecture.md), [D10](001-01-decisions-architecture.md), [D11](001-01-decisions-architecture.md) et [D12](001-01-decisions-architecture.md) : ID, `Created`, Bcc, analyse figée ;
- [D18](001-01-decisions-architecture.md) : `Mailpit-Label` envoyé par le relais Elixir ;
- [D20](001-01-decisions-architecture.md) : domaines acceptés ;
- [D23](001-01-decisions-architecture.md) : un jeton par relais ;
- [D26](001-01-decisions-architecture.md) : sauvegardes de configuration et de secrets, sans mail ni spool ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
- [D27](001-01-decisions-architecture.md), [D28](001-01-decisions-architecture.md) et [D29](001-01-decisions-architecture.md) : Mailpit épinglé, préproduction, taille ;
- règles R1 à R11 de [1.7](001-07-strategie-de-bascule-et-communication.md).

**Prises dans ce jalon** :
- un service LMTP et un sous-dossier de `private/` par instance du relais, pour ne pas monter tout `private/` ([8.1](008-01-transport-lmtp-et-file.md)) ;
- exceptions par `transport_maps` pendant la coexistence ; `relay_transport` changé seulement au palier 3 ; coexistence bornée à 14 jours, borne inscrite dans la grille de 1.7 ([8.2](008-02-bascule-progressive-par-domaine.md)) ;
- les domaines qui s'écrivent entre eux basculent ensemble ([8.2](008-02-bascule-progressive-par-domaine.md)) ;
- au palier 3, le banc de [2.9](002-09-ci-de-la-configuration-postfix.md) suit le gabarit : scénarios Mailpit portés sur le relais du banc, S10b retiré, `expected/postfix/` figé ; les conteneurs Mailpit du banc restent jusqu'à [9.4](009-04-retrait-du-code-v1.md) ([8.2](008-02-bascule-progressive-par-domaine.md)) ;
- import par le relais lui-même, sans renvoi à l'API, avec l'ID Mailpit et le `Created` d'origine ([8.4](008-04-import-depuis-mailpit.md)) ;
- relais PHP arrêté dès l'import, mais redémarrable jusqu'à 8.5 ([8.4](008-04-import-depuis-mailpit.md)).

**Encore ouvertes** :
- forme du nexthop LMTP (chemin relatif au dossier de file, avec ou sans chroot) et droits de la socket : essai E2, appliqué en [8.1](008-01-transport-lmtp-et-file.md). Le chemin `private/amnesic-relay/lmtp` est fixé en [7.1](007-01-application-configuration-et-deploiement.md) ;
- concurrence LMTP retenue : mesures de [7.2](007-02-serveur-lmtp.md) et de 8.3 ;
- route `/raw` de la version épinglée de Mailpit ([8.4](008-04-import-depuis-mailpit.md)).
