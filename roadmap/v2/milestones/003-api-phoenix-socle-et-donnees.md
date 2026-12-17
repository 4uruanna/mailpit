# Jalon 3 — API Phoenix : socle, données et hébergement

> **Statut** : à faire · **Dépend de** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) (étapes [001-01](001-01-decisions-architecture.md), [001-02](001-02-essais-de-faisabilite.md), [001-03](001-03-specification-du-contrat-v1.md), [001-06](001-06-socle-elixir-et-ci.md)) ; l'étape 3.9 seule attend aussi [002-06 — Chaîne de préproduction](002-06-chaine-de-preproduction.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, l'application Phoenix de `v2/api` ([D19](001-01-decisions-architecture.md)) tourne en préproduction sur `api-preprod.mondomaine.fr`, derrière son proxy inverse et avec un certificat valide. Elle est alimentée par la chaîne de `preprod.test.mondomaine.fr` ([D28](001-01-decisions-architecture.md)). Elle a sa base PostgreSQL migrée et sauvegardée. Elle applique déjà les règles transverses du contrat `/v1` : HTTPS obligatoire, IP cliente, erreurs JSON ou HTML, `404`/`405`, en-têtes de sécurité, journal. Les routes métier ne sont pas encore servies : elles répondent toutes `501` jusqu'au [Jalon 4](004-api-phoenix-routes.md). L'instance de production est installée et migrée, mais reste arrêtée et vide jusqu'au [Jalon 6](006-bascule-de-l-api.md).

## Contexte

Ce jalon peut avancer en parallèle du jalon 2, qui met Postfix devant Mailpit : seule l'étape 3.9 attend la chaîne de préproduction de [002-06](002-06-chaine-de-preproduction.md). La production reste entièrement en V1 : Mailpit, relais PHP, API PHP/Slim/MySQL sur OVH Perso. Ce jalon pose tout ce dont les routes ont besoin : configuration, sécurité HTTP, objets valeur, schéma, stockage des pièces, tâches de fond, commandes d'exploitation, serveur et déploiement. Ainsi, les jalons 4 et 5 ne portent plus que du métier, et la suite de contrat de [001-04](001-04-suite-de-contrat-executable.md) peut viser l'instance Phoenix dès sa première route.

Le contrat `/v1` est gelé ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)). Les écarts introduits ici sont cités par leur numéro du registre de [001-03](001-03-specification-du-contrat-v1.md) : OPTIONS (EC-01), ordre des clés (EC-02), accents des adresses (EC-05), casse de l'ID (EC-06), horloge de `received_at` (EC-11), configuration invalide (EC-18), collation ICU des noms (EC-25, paires relevées par E6). Les changements d'exploitation (variables, journald, commandes, déploiement, sauvegardes) n'y entrent pas : le README de `v2/api` les décrit ([006-06](006-06-documentation-de-l-api-phoenix.md)). Aucune donnée de production n'est reprise ici : la reprise MySQL → PostgreSQL ([D5](001-01-decisions-architecture.md)) est préparée en [006-01](006-01-preparation-de-la-v1.md) et faite en [006-02](006-02-reprise-des-donnees.md).

## Périmètre

**Inclus** :
- squelette Phoenix et configuration lue dans l'environnement ;
- journal vers journald et catalogue des préfixes V1 ;
- plugs HTTPS, IP cliente, filtre d'IP et en-têtes de sécurité de l'API ;
- objets valeur et parseurs partagés (Address, AddressPattern, Domain, Prefix, ID, PartID, `since`, entiers) ;
- schéma PostgreSQL complet (D6, [D18](001-01-decisions-architecture.md), [D22](001-01-decisions-architecture.md), [D23](001-01-decisions-architecture.md)), horloge et formateur de dates ;
- stockage des pièces sur disque ;
- rétention et maintenance ([D16](001-01-decisions-architecture.md)) ;
- commandes de release ;
- serveur PostgreSQL et sauvegardes ([D26](001-01-decisions-architecture.md)) ;
- release, Quadlet, proxy, TLS et préproduction ([D4](001-01-decisions-architecture.md)).

**Exclu**, et où c'est traité :
- routes du relais et des développeurs, validation des mails, upsert, `wait` et limite de requêtes : [Jalon 4](004-api-phoenix-routes.md) ;
- pages, sessions et en-têtes du Dashboard : [Jalon 5](005-dashboard-phoenix.md) ;
- reprise des données et bascule de production : [Jalon 6](006-bascule-de-l-api.md) ;
- relais Elixir : [Jalon 7](007-relais-elixir.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [3.1 — Projet, configuration et journal](003-01-projet-configuration-et-journal.md) | `runtime.exs` validé au démarrage, `base_path`, erreurs JSON/HTML, `404`/`405` + `Allow`, journal sans secret | 001-03, 001-06 |
| [3.2 — HTTPS, en-têtes et IP cliente](003-02-https-en-tetes-et-ip-cliente.md) | Plugs `ForceHttps`, `ClientIp`, `IpFilter`, en-têtes de sécurité JSON | 3.1 |
| [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md) | Modules purs portés avec les tables de cas PHP, tests de propriété sur PostgreSQL | 3.1 |
| [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md) | Migrations Ecto, collations D6, horloge, formateur `.mmmZ`, schémas et contextes | 3.1, 3.3, 001-02 |
| [3.5 — Stockage des pièces jointes](003-05-stockage-des-pieces-jointes.md) | `Amnesic.FileStore` : écriture atomique, garde-fous de chemin, dossier jamais servi | 3.1, 3.3 |
| [3.6 — Rétention et maintenance](003-06-retention-et-maintenance.md) | GenServer + verrou consultatif : 7 jours / 4096, orphelins, pings, sessions | 3.4, 3.5 |
| [3.7 — Commandes de release](003-07-commandes-de-release.md) | `migrate`, `create_admin`, `cleanup`, `unban`, `unblock` | 3.4, 3.6 |
| [3.8 — Serveur PostgreSQL et sauvegardes](003-08-serveur-postgresql-et-sauvegardes.md) | PostgreSQL de Debian 13, rôles, deux jeux de sauvegarde, restauration testée | 001-01, 3.4 |
| [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md) | Image, Quadlet, proxy conforme au contrat, certificat DNS-01, préproduction alimentée | 3.1, 3.2, 3.7, 3.8, [002-06](002-06-chaine-de-preproduction.md) |

Les étapes 3.2 et 3.3 peuvent avancer en parallèle, puis 3.4 et 3.5. L'installation de PostgreSQL en 3.8 peut commencer dès que le choix d'hébergement D4 est écrit ; ses sauvegardes et sa restauration attendent le schéma de 3.4.

## Critères de sortie

- [ ] La CI de `v2/api` est verte : tests portés des étapes 3.1 à 3.7, test de restauration de 3.8, banc proxy de 3.9, `mix format --check-formatted`, Credo, Dialyzer, Sobelow ([001-06](001-06-socle-elixir-et-ci.md)).
- [ ] La release refuse de démarrer, avec un message `[api] configuration invalide : …` dans journald, si un jeton du relais fait moins de 32 caractères ou si `API_TIMEZONE` est inconnu (EC-18 ; test CI sur la release construite).
- [ ] `mix ecto.migrate` puis `mix ecto.rollback --all` passent sur PostgreSQL 17 d'une base créée en `C.UTF-8`.
- [ ] Ces tests sont verts : « aucun `LIKE` ni regex sur une colonne `ci_ai` », « aucun `DEFAULT` d'horodatage dans le schéma », « aucune cascade ne supprime de mail ».
- [ ] En préproduction, à travers le proxy :
  - `GET http://…/v1/messages` → `301` vers `https://` sans port ;
  - `POST http://…/v1/messages` → `403` JSON ;
  - HSTS présent une seule fois ;
  - `OPTIONS /v1/messages` → `405` + `Allow` ;
  - `/v1/inconnue` → `404` `{"message":"404 Not Found"}` ;
  - `/v1/messages/` → `404`.
- [ ] Une restauration complète des deux jeux, « configuration » et « secrets », est faite et vérifiée sur une base vide ; aucune archive ne contient de mail ni de fichier du relais ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)).
- [ ] En préproduction, `amnesic-api create-admin` crée un super administrateur dont le mot de passe provisoire n'apparaît pas dans journald, et `amnesic-api cleanup` affiche son résumé sans arrêter l'API ([3.7](003-07-commandes-de-release.md)). La connexion avec ce compte est vérifiée en [005-04](005-04-connexion-inscription-et-mots-de-passe.md).
- [ ] Un déploiement puis un retour arrière sont répétés en préproduction, avec leur durée d'indisponibilité notée ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
- [ ] L'instance de production est migrée, vérifiée puis arrêtée, sans aucun compte ni mail ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
- [ ] Le relais PHP de préproduction ([002-06](002-06-chaine-de-preproduction.md)) atteint l'API de préproduction. Son IP source réelle figure dans `API_RELAY_ALLOWED_IPS`, et un `POST /v1/health` de sa part reçoit `501` et non `403`.
- [ ] Les journaux de la préproduction, niveau debug compris, ne contiennent aucune valeur `mpt_…` ni aucun jeton du relais (recherche `journalctl | grep` après la recette).

## Risques et parades

| Risque | Parade |
|---|---|
| `Plug.Parsers` laissé dans l'Endpoint : le corps est lu avant le contrôle HTTPS, IP et jeton, et la limite par défaut de 8 000 000 octets (à vérifier) lève `RequestTooLargeError` | Le retirer de l'Endpoint dès [3.1](003-01-projet-configuration-et-journal.md), avec un test qui échoue s'il revient ; la lecture bornée vient en [004-02](004-02-validation-et-limites-de-taille.md) |
| `Plug.SSL` redirige les POST en `307` (à vérifier) et croit `X-Forwarded-Proto` sans liste de proxys | Plug HTTPS maison en [3.2](003-02-https-en-tetes-et-ip-cliente.md), porté des tests V1 |
| `LIKE` sur une colonne ICU non déterministe : refusé par PostgreSQL 17 | Collation `ci_ai` limitée à quatre colonnes, test statique sur les requêtes en [3.4](003-04-schema-postgresql.md) |
| Octets NUL : `\u0000` refusé par `jsonb`, `0x00` refusé par `text` → `500`, que le relais rejoue sans fin | Fonctions de nettoyage en [3.3](003-03-objets-valeur-et-parseurs.md), appliquées en [004-02](004-02-validation-et-limites-de-taille.md) |
| Coupe par graphèmes (`String.slice`) : la longueur dépasse la limite en points de code | Coupe par points de code en [3.3](003-03-objets-valeur-et-parseurs.md), testée sur des emoji composés |
| Secret écrit dans un journal : paramètres de Phoenix, requêtes Ecto en debug, rapport de plantage contenant le `conn` | `filter_parameters`, Ecto hors debug en production, test « aucun secret » en [3.1](003-01-projet-configuration-et-journal.md) |
| Deux horloges (base et application) qui se contredisent | Aucun `DEFAULT now()`, horloge applicative injectable, base en UTC ([3.4](003-04-schema-postgresql.md)) |
| Réglages par défaut du proxy (1 Mo, 60 s, mise en tampon, redirection 80 → 443) qui cassent le contrat | Exigences chiffrées et banc proxy en CI en [3.9](003-09-release-proxy-tls-et-preproduction.md) ; `wait=60` et suite de contrat rejoués à travers le proxy en [004-11](004-11-compatibilite-sdk-et-parite.md) |
| Montée de version d'ICU : index d'unicité silencieusement faux | `ALTER COLLATION … REFRESH VERSION` + `REINDEX` dans la procédure de mise à jour de l'OS ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) |
| Sauvegardes qui gardent des mails au-delà de 7 jours (promesse « amnesic ») | Mails et pièces exclus de toute sauvegarde ; configuration et secrets en deux archives chiffrées ([D26](001-01-decisions-architecture.md), [3.8](003-08-serveur-postgresql-et-sauvegardes.md)) |
| Jeton de liste ou du relais écrit en clair par le proxy (`?token=`) | Journal d'accès sans chaîne de requête, journal d'erreurs au niveau `crit` ([3.9](003-09-release-proxy-tls-et-preproduction.md)) |
| Jalon long sans valeur visible pour les utilisateurs | Préproduction joignable dès [3.9](003-09-release-proxy-tls-et-preproduction.md), suite de contrat branchée route par route au jalon 4 |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) : contrat gelé, ordre des clés hors contrat ;
- [D4](001-01-decisions-architecture.md) et [D24](001-01-decisions-architecture.md) : hébergement, un seul nœud ;
- [D5](001-01-decisions-architecture.md) et [D6](001-01-decisions-architecture.md) : PostgreSQL et collations ;
- [D16](001-01-decisions-architecture.md) : tâches de fond ;
- [D18](001-01-decisions-architecture.md) et [D19](001-01-decisions-architecture.md) : nommage et arborescence ;
- [D22](001-01-decisions-architecture.md) et [D23](001-01-decisions-architecture.md) : sessions et jetons du relais ;
- [D25](001-01-decisions-architecture.md) : OPTIONS et CORS ;
- [D26](001-01-decisions-architecture.md) : sauvegardes ;
- [D28](001-01-decisions-architecture.md) : préproduction.

**Prises dans ce jalon** :
- noms des variables d'environnement ([3.1](003-01-projet-configuration-et-journal.md)) ;
- format du journal ; nom d'unité lu dans `API_UNIT_NAME` (`amnesic-api`, `amnesic-api-preprod`, égal à `ContainerName=`) pour la page 500 et `cleanup`, et dont le suffixe nomme les unités des relais sur la page Statut de [5.9](005-09-utilisateurs-et-page-statut.md) ([3.1](003-01-projet-configuration-et-journal.md), [3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
- ID public comparé exactement ([3.4](003-04-schema-postgresql.md), [3.5](003-05-stockage-des-pieces-jointes.md)) ;
- jetons du relais en `API_RELAY_TOKENS` (`libellé:jeton`) et forme de `relay_tokens` ([3.1](003-01-projet-configuration-et-journal.md), [3.4](003-04-schema-postgresql.md)) ;
- deux jeux de sauvegarde, configuration et secrets ; mails et pièces jamais sauvegardés ; aucun fichier du relais, qui relève de [002-12](002-12-bascule-documentation-et-observation.md) ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
- proxy nginx, port 80 transmis à Phoenix, aucune redirection par le proxy, journal d'accès au format nommé `amnesic` sans chaîne de requête ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
- `StopTimeout=` et `TimeoutStopSec=`, écrits une seule fois en [3.9](003-09-release-proxy-tls-et-preproduction.md), à partir de la durée de l'arrêt mesurée par E7 pendant un envoi lent (un `wait` reçoit `503` aussitôt) ;
- livraison de l'image par archive `podman save`, sans registre ([3.9](003-09-release-proxy-tls-et-preproduction.md)).

**Encore ouvertes** :
- collation ICU `ci_ai` ou colonne `name_key` calculée en Elixir : tranché par l'essai de [001-02](001-02-essais-de-faisabilite.md), appliqué en [3.4](003-04-schema-postgresql.md) ;
- `tz` ou `tzdata` sans mise à jour automatique ([3.4](003-04-schema-postgresql.md)) ;
- durée maximale d'un `wait`, `read_timeout` de Bandit, délais de nginx et durée de l'arrêt pendant un envoi lent : fixés par l'essai E7 de [001-02](001-02-essais-de-faisabilite.md), repris sans être redéfinis en [3.9](003-09-release-proxy-tls-et-preproduction.md) et [004-09](004-09-attente-wait-et-since.md) ;
- journaux d'Ecto en production : `log: false` ou niveau debug filtré ([3.1](003-01-projet-configuration-et-journal.md)).
