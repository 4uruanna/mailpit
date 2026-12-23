# Jalon 6 — Bascule de l'API vers Phoenix

> **Statut** : à faire · **Dépend de** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md), [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md), [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), [3.10](003-10-deploiement-et-instance-de-production.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, `api.mondomaine.fr` pointe vers l'IP de la box (`IP_DU_SERVEUR`) : l'API Phoenix et sa base PostgreSQL tournent sur la machine à la maison ([D4](001-01-decisions-architecture.md)). Les données de la V1 y ont été reprises de MySQL avec des comptages identiques, pièces jointes comprises, rangées en base ([D24](001-01-decisions-architecture.md)). Les jetons `mpt_…` et les mots de passe existants restent valides. Mailpit et le relais PHP, inchangés, alimentent Phoenix ; le relais utilise son propre jeton, `php-prod`. La suite de contrat, profil `production`, est 100 % verte contre la production à travers le proxy. Après 7 jours d'observation sans `5xx` applicatif, OVH Perso n'héberge plus rien ; la zone DNS reste chez OVH.

## Contexte

Avant ce jalon, la chaîne de production est celle de la V1 : Internet → Mailpit (port 25) → relais PHP → API PHP/Slim sur OVH Perso (MySQL 8.4). Mailpit et le relais tournent sur la machine depuis [2.2](002-02-reception-v1-sur-la-machine.md). Les jalons 2 à 5 ont préparé la machine (PostgreSQL, sauvegardes hors de la maison, supervision), puis construit l'API et le Dashboard Phoenix en préproduction, alimentés par la chaîne V1 de préproduction ([2.6](002-06-preproduction-sur-la-machine.md), [D28](001-01-decisions-architecture.md)).

C'est la première des deux bascules de [D1](001-01-decisions-architecture.md). Elle ne change que l'extrémité de la chaîne (R5) : le relais PHP continue de tourner, seuls son jeton et la résolution de `api.mondomaine.fr` changent ([D23](001-01-decisions-architecture.md)). Postfix n'intervient pas : il n'arrive en production qu'au [Jalon 9](009-bascule-de-la-reception.md), avec le relais Elixir. Mailpit garde la copie des mails pendant 7 jours : il sert de tampon pendant le gel et de source de rejeu en cas de retour arrière. Il reste la réception de production jusqu'à [9.3](009-03-bascule-de-production.md).

Les règles R1 à R12 de [1.7](001-07-strategie-de-bascule-et-communication.md) s'appliquent : préproduction d'abord, retour arrière chronométré avant le go, go/no-go chiffré, journal de bascule, une seule fenêtre d'observation à la fois (le jalon 9 attend la clôture de celui-ci, R4), point de non-retour annoncé à J-7. Ce jalon n'en décrit que l'application.

Le contrat `/v1` est gelé ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)). Les écarts du registre de [1.3](001-03-specification-du-contrat-v1.md) visibles ici (EC-01 à EC-08, EC-11, EC-13, EC-18, EC-19, EC-24 à EC-29, EC-31 et EC-32) sont annoncés avec les autres changements du jalon 6 décrits en 1.7 : sessions perdues ([D22](001-01-decisions-architecture.md)), `cafe` ≠ `café` ([D6](001-01-decisions-architecture.md)), noms triés sous ICU, `OPTIONS` → `405`, `wait` qui répond dès l'arrivée du mail, textes sans « Mailpit », page Statut par relais, limites tenues sous concurrence, release qui refuse de démarrer sur une configuration invalide, mails jamais sauvegardés ([D26](001-01-decisions-architecture.md)), plus aucune réponse en `http://` depuis Internet (port 80 non redirigé par la box, [D4](001-01-decisions-architecture.md), EC-31), champ `label` des mails relayés après le J0 à `php-prod` (EC-32). S'y ajoute l'hébergement à la maison : nouvelle IP, celle de la box, et disponibilité liée à la box ([2.7](002-07-supervision-et-coupures.md)).

## Périmètre

**Inclus** :
- petit changement de la V1 (modes de service `read-only` et `closed`, bannière, export des tables, miroir des pièces, outil de rejeu du relais) et préparation de l'après-bascule sur la machine : jeton `php-prod`, résolution locale de `api.mondomaine.fr` pour le relais ([6.1](006-01-preparation-de-la-v1.md)) ;
- reprise MySQL → PostgreSQL ([D5](001-01-decisions-architecture.md)) : contrôles bloquants, import, fichiers de pièces insérés en base, comptages, durée mesurée ([6.2](006-02-reprise-des-donnees.md)) ;
- retour arrière vers OVH Perso, écrit et chronométré avant le go ([6.3](006-03-procedure-de-retour-arriere.md)) ;
- recette de préproduction et répétitions générales sur la machine ([6.4](006-04-recette-de-preproduction.md)) ;
- bascule de production, observation, communication ([6.5](006-05-bascule-de-production.md)) ;
- documentation d'exploitation de `v2/api` et renvois du tutoriel ([6.6](006-06-documentation-de-l-api-phoenix.md)) ;
- retrait d'OVH Perso, point de non-retour ([6.7](006-07-retrait-d-ovh.md)).

**Exclu** (et où c'est traité) :
- relais Elixir : [Jalon 7](007-relais-elixir.md) ; Postfix : [Jalon 8](008-postfix-reception-et-livraison-au-relais.md) ;
- bascule de la réception, retrait de Mailpit et du relais PHP : [Jalon 9](009-bascule-de-la-reception.md) ;
- domaines acceptés : la regex de Mailpit reste en place ; la vue de [4.10](004-10-vue-des-domaines-acceptes.md) ne sert qu'à partir du jalon 9 ([D20](001-01-decisions-architecture.md)) ;
- toute nouvelle fonction du contrat : aucune ([D2](001-01-decisions-architecture.md)) ;
- suppression du code V1 du dépôt : [10.4](010-04-retrait-du-code-v1.md) ; revue de l'interface : [Jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [6.1 — Préparation de la V1](006-01-preparation-de-la-v1.md) | Modes `read-only` et `closed` (`503` + `Retry-After`), bannière, `bin/export.php` et route d'export, miroir `lftp`, `relay/bin/replay.php`, voie d'extraction essayée sur OVH ; jeton `php-prod`, `relay.env.phoenix` et résolution locale prêts sur la machine, inactifs | [1.4](001-04-suite-de-contrat-executable.md), [1.7](001-07-strategie-de-bascule-et-communication.md), [2.2](002-02-reception-v1-sur-la-machine.md) ; [3.10](003-10-deploiement-et-instance-de-production.md) pour la machine |
| [6.2 — Reprise des données](006-02-reprise-des-donnees.md) | Commandes `check-v1`, `import-v1`, `verify-v1` ; pièces insérées en `bytea`, SHA-256 vérifiés ; comptages identiques ; durée et place mesurées ; choix des mails écrit | 6.1, [2.4](002-04-serveur-postgresql.md), [3.4](003-04-schema-postgresql.md), [3.5](003-05-pieces-jointes-en-postgresql.md), [3.7](003-07-commandes-de-release.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), [3.10](003-10-deploiement-et-instance-de-production.md), [4.6](004-06-jetons-et-portee.md), [5.4](005-04-connexion-inscription-et-mots-de-passe.md), essais E3, E5 et E6 de [1.2](001-02-essais-de-faisabilite.md) |
| [6.3 — Procédure de retour arrière](006-03-procedure-de-retour-arriere.md) | Commande `export-v1` vers MySQL, instance V1 de répétition, kit de retour, procédure chronométrée | 6.1, 6.2, [2.6](002-06-preproduction-sur-la-machine.md), [3.10](003-10-deploiement-et-instance-de-production.md) |
| [6.4 — Recette de préproduction](006-04-recette-de-preproduction.md) | Partie 8 adaptée sur la chaîne V1 de préproduction, Dashboard, SDK, rejeu à travers le proxy, répétitions de 6.5 et de 6.3, dossier de go | 6.2, 6.3, [4.11](004-11-compatibilite-sdk-et-parite.md), [Jalon 5](005-dashboard-phoenix.md), [2.6](002-06-preproduction-sur-la-machine.md), [3.10](003-10-deploiement-et-instance-de-production.md) |
| [6.5 — Bascule de production](006-05-bascule-de-production.md) | TTL à J-2, gel, reprise finale, relais PHP vers Phoenix par résolution locale, V1 fermée, DNS vers la box, observation de 7 jours, `v2-jalon-6` | 6.1 à 6.4, 6.6 (PR relue au go/no-go, fusionnée au J0), [1.7](001-07-strategie-de-bascule-et-communication.md), [2.3](002-03-box-dns-et-resolution-locale.md), [2.7](002-07-supervision-et-coupures.md) |
| [6.6 — Documentation de l'API Phoenix](006-06-documentation-de-l-api-phoenix.md) | README de `v2/api`, requêtes SQL pour PostgreSQL, bandeau en tête de `api/README.md`, renvois du tutoriel | [3.7](003-07-commandes-de-release.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), [3.10](003-10-deploiement-et-instance-de-production.md), 6.4 (valeurs de recette) ; fusionnée au J0 de 6.5 |
| [6.7 — Retrait d'OVH](006-07-retrait-d-ovh.md) | Archive chiffrée hors de la maison ; hébergement, base, multisite et tâches OVH retirés ; accès révoqués ; ancien jeton du relais retiré | 6.5 et fin de la fenêtre, 6.6, [1.7](001-07-strategie-de-bascule-et-communication.md) (R9), [2.5](002-05-sauvegardes-hors-de-la-maison.md) |

Les points de 6.1 qui touchent la V1 avancent pendant les jalons 3 à 5. Dès que `check-v1` de 6.2 existe, il est lancé une première fois sur les tables de configuration d'un export réel, pour corriger tôt les données qui bloqueraient l'import ; il est rejoué à J-14, puis à J-2 sur l'export complet. 6.6 s'écrit pendant 6.4.

## Critères de sortie

- [ ] La suite de contrat, profil `production`, est 100 % verte contre `https://api.mondomaine.fr`, à travers le proxy, lancée depuis la machine sur le réseau `mailpit` du relais ([1.4](001-04-suite-de-contrat-executable.md)).
- [ ] `sdk/sdk-e2e.test.ts` est vert contre la production, depuis un poste hors du réseau de la maison.
- [ ] Le rapport `verify-v1` de la reprise finale montre, table par table, des comptages et des sommes de contrôle identiques à l'export final, après les filtres documentés en [6.2](006-02-reprise-des-donnees.md), et un SHA-256 juste pour chaque pièce enregistrée en base.
- [ ] Aucune écriture n'est acceptée par la V1 après le début de la reprise finale. L'export de clôture ([6.5](006-05-bascule-de-production.md)) a les mêmes comptages et empreintes que l'export final.
- [ ] Pendant les 7 jours d'observation :
  - aucun `5xx` applicatif dans journald (`amnesic-api`) ni dans le journal nginx de `api` ;
  - aucun `401` inattendu sur un jeton `mpt_` (mesure définie en [6.5](006-05-bascule-de-production.md)) ;
  - `bin/status.php` du relais PHP à 0/0 ;
  - chaque mail marqué `relayed` dans Mailpit depuis la bascule est présent dans l'API, sauf mail supprimé entre-temps (`DELETE` relevé dans le journal d'accès nginx, ou rétention) ;
  - sauvegarde quotidienne hors de la maison réussie (témoin `last-success` de `amnesic-backup`, [2.5](002-05-sauvegardes-hors-de-la-maison.md)), aucune alerte de `amnesic-db-check` ;
  - chaque coupure relevée par la supervision de [2.7](002-07-supervision-et-coupures.md) est notée au journal et expliquée.
- [ ] La procédure de [6.3](006-03-procedure-de-retour-arriere.md) a été répétée et chronométrée en [6.4](006-04-recette-de-preproduction.md). Sa durée figure dans le dossier de go.
- [ ] La durée du gel, définie en [6.5](006-05-bascule-de-production.md) et mesurée en entier en préproduction, est plus courte que le gel annoncé.
- [ ] [6.6](006-06-documentation-de-l-api-phoenix.md) est publiée : README de `v2/api`, bandeau en tête de [`api/README.md`](../../../api/README.md).
- [ ] [6.7](006-07-retrait-d-ovh.md) est faite, annoncée à J-7 (R9) : archive chiffrée hors de la maison avec sa date de destruction ; hébergement, base, multisite et tâches OVH retirés ; FTP et utilisateur MySQL révoqués ; ancien jeton du relais retiré ; zone DNS intacte.
- [ ] L'étiquette `v2-jalon-6` porte les notes de version (R6). Le journal de bascule (R11) est archivé.
- [ ] Les journaux de l'API et du proxy ne contiennent aucune valeur `mpt_…` ni aucun jeton du relais (recherche `grep` après la fenêtre).

## Risques et parades

| Risque | Parade |
|---|---|
| Écriture acceptée par la V1 après l'export final (Dashboard, `DELETE` d'un développeur), donc perdue | Mode `read-only` dès T0, puis `closed` avant le changement DNS. Un export pris en `normal` (`gel: false`) est refusé pour l'import final ([6.1](006-01-preparation-de-la-v1.md), [6.2](006-02-reprise-des-donnees.md)). Export de clôture identique à celui de T0. Tâche planifiée `cleanup.php`, qui échappe à ces modes, désactivée à J-2 |
| Gel plus long que les relances du SDK (2 relances, `Retry-After` suivi jusqu'à 2 min) : tests rouges chez les développeurs | Durée mesurée et annoncée ; `Retry-After: 120` ; consigne A1 de [1.7](001-07-strategie-de-bascule-et-communication.md) : pas de tests de bout en bout pendant le gel |
| Reprise plus longue que prévu | Heure limite écrite au journal, qui laisse le temps de finir ou d'abandonner, jugée avant que le relais change de cible : retour en mode `normal` sans toucher au DNS ([6.5](006-05-bascule-de-production.md)), geste répété en [6.4](006-04-recette-de-preproduction.md) |
| Doublons de noms selon la règle retenue par E6, absents en `utf8mb4_0900_ai_ci`, qui bloquent l'import | `check-v1` sur un export réel dès qu'il existe, à J-14 et à J-2 ; correction côté V1 par les propriétaires avant le go ([6.2](006-02-reprise-des-donnees.md)) |
| Hachés `$2y$` refusés par Phoenix | Essai E5 de [1.2](001-02-essais-de-faisabilite.md) ; hachés réels relus par `check-v1` ; connexion vérifiée en [6.4](006-04-recette-de-preproduction.md) ([D17](001-01-decisions-architecture.md)) |
| Base OVH injoignable de l'extérieur, pas de SSH | Export par PHP sur OVH (CLI ou route protégée) ; secours : sauvegarde OVH chargée dans un MySQL local ([6.1](006-01-preparation-de-la-v1.md)) |
| Miroir FTP incomplet ou fichier altéré | Taille et SHA-256 vérifiés pièce par pièce avant l'écriture en base ; pièce importée en attente, puis rejeu ciblé au J0 ([6.2](006-02-reprise-des-donnees.md), [6.5](006-05-bascule-de-production.md)) |
| Disque de la machine trop petit pendant la reprise (export, miroir, pièces en base, WAL) | Place mesurée en [6.4](006-04-recette-de-preproduction.md), vérifiée à J-2 ; export et miroir effacés en [6.7](006-07-retrait-d-ovh.md) |
| Caches DNS : des clients restent sur OVH (TTL par défaut 3600 s, à vérifier) | TTL de `api` à 300 s dès J-2 ; ancienne API en `closed` avant le changement DNS : elle ne sert plus rien ([6.5](006-05-bascule-de-production.md)) |
| Pas de hairpin NAT : le relais ou un outil de la machine vise l'IP publique et n'aboutit pas | Résolution locale préparée en [6.1](006-01-preparation-de-la-v1.md) (`AddHost=`, `/etc/hosts`, [2.3](002-03-box-dns-et-resolution-locale.md)), répétée en 6.4, contrôlée à J-1 |
| Coupure de courant, de box ou d'accès pendant le gel ou la fenêtre ([D4](001-01-decisions-architecture.md)) | Mailpit garde les mails, les expéditeurs réessaient ; services repartis seuls au redémarrage ([3.10](003-10-deploiement-et-instance-de-production.md)) ; coupure notée au journal, sans retour arrière si tout repart ([2.7](002-07-supervision-et-coupures.md)) |
| Retour arrière : données créées dans Phoenix perdues | Export inverse de la configuration et rejeu ciblé des mails ([6.3](006-03-procedure-de-retour-arriere.md)). Les mails supprimés pendant la fenêtre ne réapparaissent que si PostgreSQL est illisible : écart annoncé |
| Relais de production pointé vers la préproduction pendant une répétition | Chaîne V1 de préproduction séparée ([D28](001-01-decisions-architecture.md)) ; le relais de production ne change de cible qu'au J0 de 6.5, vers Phoenix de production |
| Préproduction qui affame la production (même machine) ou garde des données réelles | Ressources bornées (`MemoryMax=`, [D28](001-01-decisions-architecture.md)) ; R1 : accès restreint par nginx, purge vérifiée après chaque répétition ([6.4](006-04-recette-de-preproduction.md)) |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici : [D1](001-01-decisions-architecture.md) (l'API d'abord, alimentée par Mailpit et le relais PHP inchangés) ; [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) (contrat gelé) ; [D4](001-01-decisions-architecture.md) (une machine à la maison, IPv4 seulement, pas de port `80` sur la box : une URL `http://` venue d'Internet n'aboutit plus, EC-31, annoncé au J-7 de [6.5](006-05-bascule-de-production.md)) ; [D5](001-01-decisions-architecture.md) et [D6](001-01-decisions-architecture.md) (PostgreSQL, collations) ; [D14](001-01-decisions-architecture.md) et [D25](001-01-decisions-architecture.md) (`wait` par notification, `OPTIONS` → `405`) ; [D17](001-01-decisions-architecture.md) (mots de passe) ; [D18](001-01-decisions-architecture.md) (nommage) ; [D19](001-01-decisions-architecture.md) (V1 inchangée hors du petit changement de 6.1) ; [D22](001-01-decisions-architecture.md) (sessions non reprises) ; [D23](001-01-decisions-architecture.md) (un jeton par relais) ; [D24](001-01-decisions-architecture.md) (pièces en base) ; [D26](001-01-decisions-architecture.md) (sauvegardes hors de la maison) ; [D28](001-01-decisions-architecture.md) (préproduction) ; règles R1 à R12 de [1.7](001-07-strategie-de-bascule-et-communication.md).

**Prises dans ce jalon** :
- extraction par du PHP exécuté sur OVH, en JSON Lines avec un manifeste ([6.1](006-01-preparation-de-la-v1.md)) ;
- modes de service `read-only` et `closed`, distincts du nettoyage déclenché par le relais ([6.1](006-01-preparation-de-la-v1.md)) ;
- relais PHP envoyé vers Phoenix par résolution locale, avant le changement DNS, et gardé ainsi après (pas de hairpin NAT) ([6.1](006-01-preparation-de-la-v1.md), [6.5](006-05-bascule-de-production.md)) ;
- mails repris par copie des lignes et des fichiers, ces derniers insérés en `bytea` dans la transaction de l'import ; le rejeu depuis Mailpit reste la voie de secours ([6.2](006-02-reprise-des-donnees.md)) ;
- hachés importés tels quels en `$2y$` ([6.2](006-02-reprise-des-donnees.md)) ;
- retour arrière par export inverse de la configuration et rejeu ciblé. Le Dashboard Phoenix en lecture seule pendant l'observation est écarté ([6.3](006-03-procedure-de-retour-arriere.md)).

**Encore ouvertes** :
- possibilités d'OVH Perso, à vérifier en [6.1](006-01-preparation-de-la-v1.md) : MySQL joignable de l'extérieur, SFTP, tâches planifiées, limites PHP, taille d'import de phpMyAdmin, passage d'un `503` et de `Retry-After` par la couche web d'OVH ;
- `password_verify` de PHP sur un haché `$2b$` (essai E5), sans effet sur [6.3](006-03-procedure-de-retour-arriere.md), qui réécrit les hachés en `$2y$` ;
- durée du gel annoncé : fixée après la mesure de [6.4](006-04-recette-de-preproduction.md).
