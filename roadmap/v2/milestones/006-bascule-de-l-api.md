# Jalon 6 — Bascule de l'API vers Phoenix

> **Statut** : à faire · **Dépend de** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md), [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md), [3.8](003-08-serveur-postgresql-et-sauvegardes.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), [2.6](002-06-chaine-de-preproduction.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, `api.mondomaine.fr` pointe vers l'API Phoenix et sa base PostgreSQL. Les données de la V1 y ont été reprises avec des comptages identiques. Les jetons `mpt_…` et les mots de passe existants restent valides. Le relais PHP alimente Phoenix avec son propre jeton. La suite de contrat, profil `production`, est 100 % verte contre la production à travers le proxy. Après 7 jours d'observation sans `5xx` applicatif, l'hébergement OVH est supprimé.

## Contexte

Après le jalon 2, la chaîne de production est : Postfix → Mailpit → relais PHP → API PHP/Slim sur OVH Perso (MySQL 8.4). Les jalons 3 à 5 ont construit l'API et le Dashboard Phoenix en préproduction, sur la chaîne de `preprod.test.mondomaine.fr` ([D28](001-01-decisions-architecture.md)). Ce jalon ne change que l'extrémité de la chaîne. Le relais PHP continue de tourner : seuls son URL, son jeton et la liste d'IP autorisées changent ([D23](001-01-decisions-architecture.md)). Mailpit garde la copie des mails pendant 7 jours et sert de tampon pendant le gel. Il reste en place jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md).

Les règles communes R1 à R11 de [1.7](001-07-strategie-de-bascule-et-communication.md) s'appliquent : préproduction d'abord, retour arrière chronométré avant le go, go/no-go chiffré, journal de bascule, fenêtre d'observation, point de non-retour annoncé à J-7. Ce jalon n'en décrit que l'application.

Le contrat `/v1` est gelé ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)). Les écarts du registre de [1.3](001-03-specification-du-contrat-v1.md) qui deviennent visibles ici (EC-01 à EC-08, EC-11, EC-13, EC-18, EC-19 et EC-24 à EC-29) sont annoncés avec les autres changements de 1.7 : sessions perdues ([D22](001-01-decisions-architecture.md)), `cafe` ≠ `café` ([D6](001-01-decisions-architecture.md)), noms triés sous ICU, `OPTIONS` → `405`, `wait` qui répond dès l'arrivée du mail, textes sans « Mailpit », page Statut par relais, limites tenues sous concurrence, release qui refuse de démarrer sur une configuration invalide, nouvelle IP, mails jamais sauvegardés ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)).

## Périmètre

**Inclus** :
- petit changement de la V1 : modes de service `read-only` et `closed`, export des tables, miroir des pièces, outil de rejeu du relais ([6.1](006-01-preparation-de-la-v1.md)) ;
- reprise MySQL → PostgreSQL ([D5](001-01-decisions-architecture.md)) : contrôles bloquants, import, comptages, durée mesurée ([6.2](006-02-reprise-des-donnees.md)) ;
- retour arrière vers OVH, écrit et chronométré avant le go ([6.3](006-03-procedure-de-retour-arriere.md)) ;
- recette de préproduction et répétitions générales ([6.4](006-04-recette-de-preproduction.md)) ;
- bascule de production, observation, communication ([6.5](006-05-bascule-de-production.md)) ;
- documentation d'exploitation de `v2/api` ([6.6](006-06-documentation-de-l-api-phoenix.md)) ;
- retrait d'OVH, point de non-retour ([6.7](006-07-retrait-d-ovh.md)).

**Exclu** (et où c'est traité) :
- relais Elixir : [Jalon 7](007-relais-elixir.md) ;
- Postfix vers le relais Elixir et retrait de Mailpit : [Jalon 8](008-postfix-vers-le-relais-elixir.md) ;
- domaines acceptés synchronisés depuis l'API : [8.6](008-06-domaines-synchronises.md) ;
- toute nouvelle fonction du contrat : aucune ([D2](001-01-decisions-architecture.md)) ;
- suppression du code V1 du dépôt : [9.4](009-04-retrait-du-code-v1.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [6.1 — Préparation de la V1](006-01-preparation-de-la-v1.md) | Modes `read-only` et `closed` (`503` + `Retry-After`), `bin/export.php` et route d'export, miroir `lftp`, `relay/bin/replay.php`, voie d'extraction essayée sur OVH | [1.4](001-04-suite-de-contrat-executable.md), [1.7](001-07-strategie-de-bascule-et-communication.md) |
| [6.2 — Reprise des données](006-02-reprise-des-donnees.md) | Commandes `check-v1`, `import-v1`, `verify-v1` ; rapport de contrôles ; comptages identiques ; durée mesurée ; choix des mails écrit | 6.1, [3.4](003-04-schema-postgresql.md), [3.7](003-07-commandes-de-release.md), [3.8](003-08-serveur-postgresql-et-sauvegardes.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), [4.6](004-06-jetons-et-portee.md), [5.4](005-04-connexion-inscription-et-mots-de-passe.md) |
| [6.3 — Procédure de retour arrière](006-03-procedure-de-retour-arriere.md) | Commande `export-v1` vers MySQL, instance V1 de répétition, kit de retour, procédure chronométrée | 6.1, 6.2, [3.9](003-09-release-proxy-tls-et-preproduction.md) |
| [6.4 — Recette de préproduction](006-04-recette-de-preproduction.md) | Partie 8 adaptée, Dashboard, SDK, rejeu à travers le proxy, répétitions de 6.5 et de 6.3, dossier de go | 6.2, 6.3, [4.11](004-11-compatibilite-sdk-et-parite.md), [Jalon 5](005-dashboard-phoenix.md), [2.6](002-06-chaine-de-preproduction.md) |
| [6.5 — Bascule de production](006-05-bascule-de-production.md) | TTL à J-2, gel, reprise finale, relais PHP repointé, V1 fermée, DNS, observation ≤ 7 jours | 6.4 ; PR de 6.6 relue au go/no-go |
| [6.6 — Documentation de l'API Phoenix](006-06-documentation-de-l-api-phoenix.md) | README de `v2/api`, requêtes SQL pour PostgreSQL, bandeau en tête de `api/README.md` | [3.7](003-07-commandes-de-release.md), [3.8](003-08-serveur-postgresql-et-sauvegardes.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), 6.4 (valeurs de recette) ; fusionnée au J0 de 6.5 |
| [6.7 — Retrait d'OVH](006-07-retrait-d-ovh.md) | Archive chiffrée datée, fichiers et base OVH supprimés, FTP et utilisateur MySQL révoqués, ancien jeton du relais retiré | 6.5 et fin de la fenêtre, 6.6 |

L'étape 6.1 peut avancer pendant les jalons 3 à 5. Dès que `check-v1` de 6.2 existe, il est lancé chaque semaine sur un export réel, pour corriger tôt les données qui bloqueraient l'import. 6.6 s'écrit pendant 6.4.

## Critères de sortie

- [ ] La suite de contrat, profil `production`, est 100 % verte contre `https://api.mondomaine.fr`, à travers le proxy, lancée depuis le serveur du relais ([1.4](001-04-suite-de-contrat-executable.md)).
- [ ] `sdk/sdk-e2e.test.ts` est vert contre la production.
- [ ] Le rapport `verify-v1` de la reprise finale montre, table par table, des comptages et des sommes de contrôle identiques à l'export final, après les filtres documentés en [6.2](006-02-reprise-des-donnees.md).
- [ ] Aucune écriture n'est acceptée par la V1 après le début de la reprise finale. L'export de clôture ([6.5](006-05-bascule-de-production.md)) a les mêmes comptages et empreintes que l'export final.
- [ ] Pendant les 7 jours d'observation :
  - aucun `5xx` applicatif dans journald (`amnesic-api`) ni dans le journal nginx de `api` ;
  - aucun `401` inattendu sur un jeton `mpt_` (mesure définie en [6.5](006-05-bascule-de-production.md) : la ligne de journal ne contient ni le jeton ni son indice) ;
  - `bin/status.php` du relais PHP à 0/0 ;
  - chaque mail marqué `relayed` dans Mailpit depuis la bascule est présent dans l'API, sauf mail supprimé entre-temps (`DELETE` relevé dans le journal d'accès nginx, ou rétention).
- [ ] La procédure de [6.3](006-03-procedure-de-retour-arriere.md) a été répétée et chronométrée en [6.4](006-04-recette-de-preproduction.md). Sa durée figure dans le dossier de go.
- [ ] La durée de la reprise mesurée en préproduction est plus courte que le gel annoncé.
- [ ] [6.6](006-06-documentation-de-l-api-phoenix.md) est publiée : README de `v2/api`, bandeau en tête de [`api/README.md`](../../../api/README.md).
- [ ] [6.7](006-07-retrait-d-ovh.md) est faite, annoncée à J-7 (R9) :
  - archive chiffrée avec sa date de destruction ;
  - fichiers et base OVH supprimés ;
  - FTP et utilisateur MySQL révoqués ;
  - ancien jeton du relais retiré.
- [ ] L'étiquette `v2-jalon-6` porte les notes de version (R6). Le journal de bascule (R11) est archivé.
- [ ] Les journaux de l'API et du proxy ne contiennent aucune valeur `mpt_…` ni aucun jeton du relais (recherche `grep` après la fenêtre).

## Risques et parades

| Risque | Parade |
|---|---|
| Écriture acceptée par la V1 après l'export final (Dashboard, `DELETE` d'un développeur), donc perdue | Mode `read-only` dès T0, sans aucune écriture dans les données exportées, puis `closed` avant le changement DNS. Un export pris en `normal` (`gel: false`) est refusé pour l'import final ([6.1](006-01-preparation-de-la-v1.md), [6.2](006-02-reprise-des-donnees.md)). Export de clôture identique à celui de T0 |
| Gel plus long que les relances du SDK (2 relances, `Retry-After` suivi jusqu'à 2 min) : tests rouges chez les développeurs | Durée mesurée et annoncée ; `Retry-After: 120` ; consigne A1 de [1.7](001-07-strategie-de-bascule-et-communication.md) : pas de tests de bout en bout pendant le gel |
| Reprise plus longue que prévu | Seuil d'abandon à 1,5 fois la durée mesurée, jugé avant que le relais soit repointé : retour en mode `normal` sans toucher au DNS ([6.5](006-05-bascule-de-production.md)), geste répété en [6.4](006-04-recette-de-preproduction.md) |
| Doublons de noms selon la règle retenue par E6 (`ci_ai`, ou `name_key` en repli), absents en `utf8mb4_0900_ai_ci`, qui bloquent l'import | `check-v1` lancé chaque semaine sur un export réel, contrôles rejoués par `import-v1` ; correction côté V1 par les propriétaires avant le go ([6.2](006-02-reprise-des-donnees.md)) |
| Hachés `$2y$` refusés par Phoenix | Essai E5 de [1.2](001-02-essais-de-faisabilite.md) ; tous les hachés réels exportés relus par `check-v1` ([6.2](006-02-reprise-des-donnees.md)) ; connexion vérifiée sur les hachés importés en [6.4](006-04-recette-de-preproduction.md) ([D17](001-01-decisions-architecture.md)) |
| Base OVH injoignable de l'extérieur, pas de SSH | Export par PHP sur OVH (CLI ou route protégée) ; secours : sauvegarde OVH chargée dans un MySQL local ([6.1](006-01-preparation-de-la-v1.md)) |
| Miroir FTP incomplet ou fichier altéré | Taille et SHA-256 vérifiés pièce par pièce par `check-v1` ; pièce remise en attente et rejeu ciblé ([6.2](006-02-reprise-des-donnees.md)) |
| Caches DNS : des clients restent sur OVH (TTL par défaut 3600 s, à vérifier) et y liraient des données figées | TTL de `api` à 300 s dès J-2 ; ancienne API en `closed` avant le changement DNS : elle ne sert plus rien, ni lecture ni écriture ([6.5](006-05-bascule-de-production.md)) |
| Retour arrière : données créées dans Phoenix perdues | Export inverse de la configuration et rejeu ciblé des mails ([6.3](006-03-procedure-de-retour-arriere.md)). Les mails supprimés pendant la fenêtre peuvent réapparaître : écart annoncé |
| Relais de production pointé vers la préproduction pendant une répétition | Chaîne de préproduction séparée ([D28](001-01-decisions-architecture.md)) ; le relais de production n'est jamais repointé vers la préproduction ; il ne change de cible qu'au J0 de 6.5, vers Phoenix de production |
| Données de production laissées en préproduction | R1 : accès restreint par nginx, purge vérifiée après chaque répétition ([6.4](006-04-recette-de-preproduction.md)) |
| Premier passage de maintenance très long après la reprise | Durée mesurée en [6.4](006-04-recette-de-preproduction.md) ([3.6](003-06-retention-et-maintenance.md)) |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) : contrat gelé ;
- [D4](001-01-decisions-architecture.md) : hébergement ;
- [D5](001-01-decisions-architecture.md) et [D6](001-01-decisions-architecture.md) : PostgreSQL et collations ;
- [D14](001-01-decisions-architecture.md) et [D25](001-01-decisions-architecture.md) : `wait` par notification et `OPTIONS` → `405`, visibles au J0 (EC-13, EC-01) ;
- [D17](001-01-decisions-architecture.md) : mots de passe ;
- [D18](001-01-decisions-architecture.md) : nommage ;
- [D19](001-01-decisions-architecture.md) : V1 inchangée hors du petit changement de [6.1](006-01-preparation-de-la-v1.md) ;
- [D22](001-01-decisions-architecture.md) : sessions côté serveur, non reprises ;
- [D23](001-01-decisions-architecture.md) : un jeton par relais ;
- [D26](001-01-decisions-architecture.md) : sauvegardes ;
- [D28](001-01-decisions-architecture.md) : préproduction ;
- règles R1 à R11 de [1.7](001-07-strategie-de-bascule-et-communication.md).

**Prises dans ce jalon** :
- extraction par du PHP exécuté sur OVH, en JSON Lines avec un manifeste ([6.1](006-01-preparation-de-la-v1.md)) ;
- modes de service `read-only` et `closed`, distincts du nettoyage déclenché par le relais ([6.1](006-01-preparation-de-la-v1.md)) ;
- mails repris par copie des lignes et des fichiers, et non par rejeu depuis Mailpit ; le rejeu reste la voie de secours ([6.2](006-02-reprise-des-donnees.md)) ;
- hachés importés tels quels en `$2y$` ([6.2](006-02-reprise-des-donnees.md)) ;
- retour arrière par export inverse de la configuration et rejeu ciblé. Le Dashboard Phoenix en lecture seule pendant l'observation est écarté ([6.3](006-03-procedure-de-retour-arriere.md)).

**Encore ouvertes** :
- possibilités d'OVH Perso (à vérifier en [6.1](006-01-preparation-de-la-v1.md)) :
  - MySQL joignable de l'extérieur ;
  - SFTP ;
  - fréquence et durée des tâches planifiées ;
  - limites PHP ;
  - taille d'import de phpMyAdmin ;
  - passage d'un `503` et de `Retry-After` par le frontal ;
- `password_verify` de PHP sur un haché `$2b$` (essai E5). Sans effet sur [6.3](006-03-procedure-de-retour-arriere.md), qui réécrit les hachés en `$2y$` ;
- durée du gel annoncé : fixée après la mesure de [6.4](006-04-recette-de-preproduction.md) ;
- nom du décideur unique (R2) : écrit dans le journal de [6.5](006-05-bascule-de-production.md).
