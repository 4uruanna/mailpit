# Jalon 3 — API Phoenix : socle et données

> **Statut** : à faire · **Dépend de** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) (étapes [1.1](001-01-decisions-architecture.md), [1.2](001-02-essais-de-faisabilite.md), [1.3](001-03-specification-du-contrat-v1.md), [1.6](001-06-socle-elixir-et-ci.md)) ; les étapes 3.8, 3.9 et 3.10 attendent aussi [2.3](002-03-box-dns-et-resolution-locale.md) à [2.6](002-06-preproduction-sur-la-machine.md) du [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, l'application Phoenix de `v2/api` ([D19](001-01-decisions-architecture.md)) tourne en préproduction sur la machine à la maison ([D4](001-01-decisions-architecture.md)), sur `api-preprod.mondomaine.fr`, derrière le nginx de l'hôte et avec un certificat valide. Elle est alimentée par la chaîne V1 de préproduction de [2.6](002-06-preproduction-sur-la-machine.md) : Mailpit de préproduction et relais PHP de préproduction ([D28](001-01-decisions-architecture.md)). Elle a sa base PostgreSQL migrée, avec le contenu des pièces jointes en base ([D24](001-01-decisions-architecture.md)), et sauvegardée par le mécanisme de la machine. Elle applique déjà les règles transverses du contrat `/v1` : HTTPS obligatoire, IP cliente, erreurs JSON ou HTML, `404`/`405`, en-têtes de sécurité, journal. Les routes métier ne sont pas encore servies : elles répondent toutes `501` jusqu'au [Jalon 4](004-api-phoenix-routes.md). L'instance de production est installée et migrée, mais reste arrêtée et vide jusqu'au [Jalon 6](006-bascule-de-l-api.md) ; `api.mondomaine.fr` reste sur OVH Perso jusque-là.

## Contexte

C'est le premier pas de la première bascule ([D1](001-01-decisions-architecture.md)) : l'API change seule, au jalon 6, pendant que la réception reste en V1. La production est entièrement en V1 pendant tout le jalon : Mailpit et le relais PHP sur la machine ([2.2](002-02-reception-v1-sur-la-machine.md)), API PHP/Slim/MySQL sur OVH Perso. Les étapes 3.1 à 3.7 ne demandent que le jalon 1 pour leur code et avancent en parallèle du jalon 2. 3.9, qui met l'application en préproduction, se fait juste après 3.2, dès que la box, le DNS, PostgreSQL et la préproduction de la machine sont prêts ([2.3](002-03-box-dns-et-resolution-locale.md), [2.4](002-04-serveur-postgresql.md), [2.6](002-06-preproduction-sur-la-machine.md)) ; si le jalon 2 prend du retard, 3.3 à 3.7 avancent sans l'attendre. 3.8 attend PostgreSQL et le mécanisme de sauvegarde de la machine ([2.4](002-04-serveur-postgresql.md), [2.5](002-05-sauvegardes-hors-de-la-maison.md)), et 3.10 ferme le jalon.

Ce jalon pose tout ce dont les routes ont besoin : configuration, sécurité HTTP, objets valeur, schéma, pièces jointes en PostgreSQL, tâches de fond, commandes d'exploitation, sauvegarde de la base de l'API et déploiement. Ainsi, les jalons 4 et 5 ne portent plus que du métier, et la suite de contrat de [001-04](001-04-suite-de-contrat-executable.md) peut viser l'instance Phoenix dès sa première route.

Le contrat `/v1` est gelé ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)). Les écarts introduits ici sont cités par leur numéro du registre de [001-03](001-03-specification-du-contrat-v1.md) : OPTIONS (EC-01), ordre des clés (EC-02), accents des adresses (EC-05), casse de l'ID (EC-06), horloge de `received_at` (EC-11), configuration invalide (EC-18), collation ICU des noms (EC-25, paires relevées par E6), port 80 fermé sur la box (EC-31, visible au jalon 6). Le stockage des pièces en base ne change rien de visible : les octets servis sont ceux reçus. Les changements d'exploitation (variables, journald, commandes, déploiement, sauvegardes) n'entrent pas au registre : le README de `v2/api` les décrit ([006-06](006-06-documentation-de-l-api-phoenix.md)). Aucune donnée de production n'est reprise ici : la reprise MySQL → PostgreSQL ([D5](001-01-decisions-architecture.md)) est préparée en [006-01](006-01-preparation-de-la-v1.md) et faite en [006-02](006-02-reprise-des-donnees.md).

## Périmètre

**Inclus** :
- squelette Phoenix et configuration lue dans l'environnement ;
- journal vers journald et catalogue des préfixes V1 ;
- plugs HTTPS, IP cliente, filtre d'IP et en-têtes de sécurité de l'API ;
- objets valeur et parseurs partagés (Address, AddressPattern, Domain, Prefix, ID, PartID, `since`, entiers) ;
- schéma PostgreSQL complet (D6, [D18](001-01-decisions-architecture.md), [D22](001-01-decisions-architecture.md), [D23](001-01-decisions-architecture.md), [D24](001-01-decisions-architecture.md)), horloge et formateur de dates ;
- contenu des pièces jointes en `bytea` (`part_contents`) ;
- rétention et maintenance ([D16](001-01-decisions-architecture.md)) ;
- commandes de release ;
- contrôles de la base de l'API, fragment de sauvegarde et restauration ([D26](001-01-decisions-architecture.md)) ;
- release, Quadlet, nginx, TLS et préproduction sur la machine ;
- script de déploiement, retour arrière et instance de production arrêtée.

**Exclu**, et où c'est traité :
- serveur PostgreSQL, rôles, `pg_hba.conf`, montée de version d'ICU, sonde `amnesic-db-check` : [2.4](002-04-serveur-postgresql.md) ;
- mécanisme `amnesic-backup`, chiffrement, envoi hors de la maison, restauration de la machine : [2.5](002-05-sauvegardes-hors-de-la-maison.md) ;
- box, DNS, résolution locale, chaîne V1 de préproduction : [2.3](002-03-box-dns-et-resolution-locale.md), [2.6](002-06-preproduction-sur-la-machine.md) ;
- routes du relais et des développeurs, validation des mails, upsert, `wait`, limite de requêtes, vue des domaines acceptés : [Jalon 4](004-api-phoenix-routes.md) ;
- pages, sessions et en-têtes du Dashboard : [Jalon 5](005-dashboard-phoenix.md) ;
- reprise des données et bascule de production : [Jalon 6](006-bascule-de-l-api.md) ;
- relais Elixir : [Jalon 7](007-relais-elixir.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [3.1 — Projet, configuration et journal](003-01-projet-configuration-et-journal.md) | `runtime.exs` validé au démarrage, `base_path`, erreurs JSON/HTML, `404`/`405` + `Allow`, journal sans secret | 1.3, 1.6 |
| [3.2 — HTTPS, en-têtes et IP cliente](003-02-https-en-tetes-et-ip-cliente.md) | Plugs `ForceHttps`, `ClientIp`, `IpFilter`, en-têtes de sécurité JSON | 3.1 |
| [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md) | Modules purs portés avec les tables de cas PHP, tests de propriété sur PostgreSQL | 3.1 |
| [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md) | Migrations Ecto, `part_contents`, collations D6, horloge, formateur `.mmmZ`, schémas et contextes | 3.1, 3.3, 1.2 (E6) |
| [3.5 — Pièces jointes en PostgreSQL](003-05-pieces-jointes-en-postgresql.md) | `Amnesic.PartStore` : lecture par blocs, SHA-256, écriture et complétude en une transaction, lecture pour le Dashboard | 3.3, 3.4, 1.2 (E3) |
| [3.6 — Rétention et maintenance](003-06-retention-et-maintenance.md) | GenServer + verrou consultatif : 7 jours / 4096, pings, sessions ; autovacuum surveillé | 3.4, 3.5 ; 3.9 pour les essais en préproduction |
| [3.7 — Commandes de release](003-07-commandes-de-release.md) | `migrate`, `create-admin`, `cleanup`, `unban`, `unblock` | 3.4, 3.6 ; 2.4 pour le test des rôles, 3.9 pour les essais en préproduction |
| [3.8 — Base de l'API : sauvegarde et restauration](003-08-base-de-l-api-sauvegarde-et-restauration.md) | Contrôles des bases, fragment `api.conf`, jeu secrets, `restore-config`, test CI, rafraîchissement de la préproduction | 2.4, 2.5, 3.4, 3.7 ; 3.9 pour les essais en préproduction |
| [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md) | Image, Quadlet de préproduction, nginx conforme au contrat, certificat DNS-01, port 443, relais PHP de préproduction branché | 3.1, 3.2, 2.3, 2.4, 2.6 |
| [3.10 — Déploiement et instance de production](003-10-deploiement-et-instance-de-production.md) | `deploy-api` (sauvegarde, migration, contrôles), retour arrière répété, production prête et arrêtée | 3.7, 3.8, 3.9, 2.5 |

**Ordre** : 3.1, 3.2, puis 3.9, pour voir tôt les surprises de la machine ; ensuite 3.4 à 3.8 ; 3.10 en dernier. L'étape 3.3 ne demande que 3.1 et peut avancer en parallèle de 3.2 et de 3.9 ; 3.5 et 3.6 suivent 3.4. Le résultat d'E3 fixe le mode d'écriture des pièces avant la fin de 3.5.

## Critères de sortie

- [ ] La CI de `v2/api` est verte : tests portés des étapes 3.1 à 3.7, test de restauration de 3.8, banc proxy de 3.9, `mix format --check-formatted`, Credo, Dialyzer, Sobelow ([001-06](001-06-socle-elixir-et-ci.md)).
- [ ] La release refuse de démarrer, avec un message `[api] configuration invalide : …` dans journald, si un jeton du relais fait moins de 32 caractères ou si `API_TIMEZONE` est inconnu (EC-18 ; test CI sur la release construite).
- [ ] `mix ecto.migrate` puis `mix ecto.rollback --all` passent sur PostgreSQL 17 d'une base créée en `C.UTF-8`.
- [ ] Ces tests sont verts : « aucun `LIKE` ni regex sur une colonne `ci_ai` », « aucun `DEFAULT` d'horodatage dans le schéma », « aucune cascade ne supprime de mail », « aucun accès à `part_contents` hors de `Amnesic.PartStore` ».
- [ ] Une pièce de 8 Mio est écrite puis relue à l'identique (SHA-256), et la mémoire mesurée reste dans le budget fixé par E3 ([3.5](003-05-pieces-jointes-en-postgresql.md)).
- [ ] En préproduction, sur la machine, à travers nginx :
  - `GET http://…/v1/messages` → `301` vers `https://` sans port ;
  - `POST http://…/v1/messages` → `403` JSON ;
  - HSTS présent une seule fois ;
  - `OPTIONS /v1/messages` → `405` + `Allow` ;
  - `/v1/inconnue` → `404` `{"message":"404 Not Found"}` ;
  - `/v1/messages/` → `404`.
- [ ] Depuis Internet, `https://api-preprod.mondomaine.fr/v1/inconnue` répond `404` ; un balayage extérieur ne montre que les ports 25 et 443.
- [ ] La partie de l'API des deux jeux de sauvegarde, « configuration » et « secrets », est restaurée et vérifiée sur une base vide ; aucune archive ne contient de ligne de `messages`, `parts` ou `part_contents` ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)).
- [ ] En préproduction, `amnesic-api create-admin` crée un super administrateur dont le mot de passe provisoire n'apparaît pas dans journald, et `amnesic-api cleanup` affiche son résumé sans arrêter l'API ([3.7](003-07-commandes-de-release.md)). La connexion avec ce compte est vérifiée en [005-04](005-04-connexion-inscription-et-mots-de-passe.md).
- [ ] Un déploiement puis un retour arrière sont répétés en préproduction, avec leur durée d'indisponibilité notée ([3.10](003-10-deploiement-et-instance-de-production.md)).
- [ ] L'instance de production est migrée, vérifiée puis arrêtée, sans aucun compte ni mail, et sans section `[Install]` : un redémarrage de la machine la laisse arrêtée ; `api.mondomaine.fr` résout toujours vers OVH Perso, y compris depuis la machine ([3.10](003-10-deploiement-et-instance-de-production.md)).
- [ ] Le relais PHP de préproduction ([2.6](002-06-preproduction-sur-la-machine.md)) atteint l'API de préproduction par résolution locale. Son adresse observée figure dans `API_RELAY_ALLOWED_IPS`, et un `POST /v1/health` de sa part reçoit `501` et non `403`.
- [ ] Les journaux de la préproduction, niveau debug compris, ne contiennent aucune valeur `mpt_…` ni aucun jeton du relais (recherche `journalctl | grep` après la recette).

## Risques et parades

| Risque | Parade |
|---|---|
| `Plug.Parsers` laissé dans l'Endpoint : le corps est lu avant le contrôle HTTPS, IP et jeton, et la limite par défaut de 8 000 000 octets (à vérifier) lève `RequestTooLargeError` | Le retirer de l'Endpoint dès [3.1](003-01-projet-configuration-et-journal.md), avec un test qui échoue s'il revient ; la lecture bornée vient en [004-02](004-02-validation-et-limites-de-taille.md) |
| `Plug.SSL` redirige les POST en `307` (à vérifier) et croit `X-Forwarded-Proto` sans liste de proxys | Plug HTTPS maison en [3.2](003-02-https-en-tetes-et-ip-cliente.md), porté des tests V1 |
| `LIKE` sur une colonne ICU non déterministe : refusé par PostgreSQL 17 | Collation `ci_ai` limitée à quatre colonnes, test statique sur les requêtes en [3.4](003-04-schema-postgresql.md) |
| Octets NUL : `\u0000` refusé par `jsonb`, `0x00` refusé par `text` → `500`, que le relais rejoue sans fin | Fonctions de nettoyage en [3.3](003-03-objets-valeur-et-parseurs.md), appliquées en [004-02](004-02-validation-et-limites-de-taille.md) |
| Coupe par graphèmes (`String.slice`) : la longueur dépasse la limite en points de code | Coupe par points de code en [3.3](003-03-objets-valeur-et-parseurs.md), testée sur des emoji composés |
| Secret ou contenu de mail écrit dans un journal : paramètres de Phoenix, requêtes Ecto en debug (`bytea` des pièces), rapport de plantage contenant le `conn` | `filter_parameters`, Ecto hors debug en production, test « aucun secret » en [3.1](003-01-projet-configuration-et-journal.md) |
| Deux horloges (base et application) qui se contredisent | Aucun `DEFAULT now()`, horloge applicative injectable, base en UTC ([3.4](003-04-schema-postgresql.md)), `chrony` ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) |
| Pièces en `bytea` : pics de mémoire de la BEAM et de PostgreSQL, WAL abondant | Mesure par E3, pièce bornée par `API_MAX_ATTACHMENT_SIZE`, repli en blocs de 1 Mio ([3.5](003-05-pieces-jointes-en-postgresql.md)) ; WAL réglé en [2.4](002-04-serveur-postgresql.md) |
| Place disque non rendue après la rétention | Autovacuum, budget et alerte en [2.4](002-04-serveur-postgresql.md), mesure de `part_contents` en [3.6](003-06-retention-et-maintenance.md) |
| Réglages par défaut du proxy (1 Mo, 60 s, mise en tampon, redirection 80 → 443) qui cassent le contrat | Exigences chiffrées et banc proxy en CI en [3.9](003-09-release-proxy-tls-et-preproduction.md) ; `wait=60` et suite de contrat rejoués à travers le proxy en [004-11](004-11-compatibilite-sdk-et-parite.md) |
| Pas de hairpin NAT : un relais qui vise l'IP publique de la box n'atteint pas l'API | Résolution locale (`AddHost=`, `/etc/hosts`) vers l'IP locale de la machine ([2.3](002-03-box-dns-et-resolution-locale.md), [3.9](003-09-release-proxy-tls-et-preproduction.md)) |
| `api.mondomaine.fr` résolu localement trop tôt : le relais PHP de production viserait une API Phoenix vide | Seul `api-preprod` est résolu localement au jalon 3 ; `api` l'est en [006-05](006-05-bascule-de-production.md) |
| La préproduction affame la réception V1 de production sur la même machine | Tranche `amnesic-preprod.slice` et `MemoryMax=`, pool de connexions réduit, essais de charge hors des fenêtres ([3.9](003-09-release-proxy-tls-et-preproduction.md), [2.6](002-06-preproduction-sur-la-machine.md)) |
| Sauvegardes qui gardent des mails au-delà de 7 jours (promesse « amnesic ») | Données de `messages`, `parts`, `part_contents` et destinataires exclues ; configuration et secrets en deux archives chiffrées ([D26](001-01-decisions-architecture.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) |
| Jeton de liste ou du relais écrit en clair par le proxy (`?token=`) | Journal d'accès sans chaîne de requête, journal d'erreurs au niveau `crit` ([3.9](003-09-release-proxy-tls-et-preproduction.md)) |
| Jalon long sans valeur visible pour les utilisateurs | Préproduction joignable dès [3.9](003-09-release-proxy-tls-et-preproduction.md), juste après 3.2 ; suite de contrat branchée route par route au jalon 4 |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D1](001-01-decisions-architecture.md) : l'API bascule d'abord, la réception V1 reste en place ;
- [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) : contrat gelé, ordre des clés hors contrat ;
- [D4](001-01-decisions-architecture.md) : une machine à la maison, port 80 fermé sur la box ; nginx ne l'écoute que pour les essais sur la machine, et une URL `http://` venue d'Internet n'aboutit plus : écart EC-31 du registre de [1.3](001-03-specification-du-contrat-v1.md), annoncé au jalon 6 ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
- [D24](001-01-decisions-architecture.md) : un seul nœud, pièces en PostgreSQL ;
- [D5](001-01-decisions-architecture.md) et [D6](001-01-decisions-architecture.md) : PostgreSQL et collations ;
- [D16](001-01-decisions-architecture.md) : tâches de fond ;
- [D18](001-01-decisions-architecture.md) et [D19](001-01-decisions-architecture.md) : nommage et arborescence ;
- [D22](001-01-decisions-architecture.md) et [D23](001-01-decisions-architecture.md) : sessions et jetons du relais ;
- [D25](001-01-decisions-architecture.md) : OPTIONS et CORS ;
- [D26](001-01-decisions-architecture.md) : sauvegardes ; [D28](001-01-decisions-architecture.md) : préproduction.

**Prises dans ce jalon** :
- noms des variables d'environnement, dont `API_POOL_SIZE` ([3.1](003-01-projet-configuration-et-journal.md)) ;
- format du journal ; nom d'unité lu dans `API_UNIT_NAME` (`amnesic-api`, `amnesic-api-preprod`, égal à `ContainerName=`) pour la page 500 et `cleanup`, et dont le suffixe nomme les unités des relais sur la page Statut de [5.9](005-09-page-statut.md) ([3.1](003-01-projet-configuration-et-journal.md), [3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
- ID public comparé exactement ([3.4](003-04-schema-postgresql.md)) ;
- jetons du relais en `API_RELAY_TOKENS` (`libellé:jeton`) et forme de `relay_tokens` ([3.1](003-01-projet-configuration-et-journal.md), [3.4](003-04-schema-postgresql.md)) ;
- contenu des pièces dans `part_contents`, séparé de `parts`, écrit par le seul `Amnesic.PartStore` en une transaction ([3.4](003-04-schema-postgresql.md), [3.5](003-05-pieces-jointes-en-postgresql.md)) ;
- fragment de sauvegarde de l'API et tables exclues ; base de préproduction non sauvegardée, rafraîchie depuis la production ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ;
- nginx de l'hôte, port 80 transmis à Phoenix pour les essais sur la machine, aucune redirection par le proxy, journal d'accès au format nommé `amnesic` sans chaîne de requête ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
- délais d'arrêt fixés une seule fois, en [3.9](003-09-release-proxy-tls-et-preproduction.md) : `shutdown_timeout` de Bandit, `StopTimeout=` et `TimeoutStopSec=` au-dessus ; un envoi lent est coupé à la fin du premier, un `wait` reçoit `503` aussitôt ;
- livraison de l'image par archive `podman save`, sans registre ([3.9](003-09-release-proxy-tls-et-preproduction.md), [3.10](003-10-deploiement-et-instance-de-production.md)).

**Encore ouvertes** :
- collation ICU `ci_ai` ou colonne `name_key` calculée en Elixir : tranché par E6 de [001-02](001-02-essais-de-faisabilite.md), appliqué en [3.4](003-04-schema-postgresql.md) ;
- un `bytea` par pièce ou blocs de 1 Mio, `STORAGE EXTERNAL` ou compression : tranché par E3, appliqué en [3.5](003-05-pieces-jointes-en-postgresql.md) ;
- `tz` ou `tzdata` sans mise à jour automatique ([3.4](003-04-schema-postgresql.md)) ;
- durée maximale d'un `wait`, `read_timeout` de Bandit et délais de nginx : fixés par E7, repris sans être redéfinis en [3.9](003-09-release-proxy-tls-et-preproduction.md) et [004-09](004-09-attente-wait-et-since.md) ;
- journaux d'Ecto en production : `log: false` ou niveau debug filtré ([3.1](003-01-projet-configuration-et-journal.md)).
