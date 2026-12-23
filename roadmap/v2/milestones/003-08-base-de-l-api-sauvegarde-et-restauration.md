# Étape 3.8 — Base de l'API : sauvegarde et restauration

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md), [2.5 — Sauvegardes hors de la maison](002-05-sauvegardes-hors-de-la-maison.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.7 — Commandes de release](003-07-commandes-de-release.md) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour les essais en préproduction · **Taille** : M

## Objectif

Les bases de l'API, `amnesic` et `amnesic_preprod`, créées en [2.4](002-04-serveur-postgresql.md), ont leurs contrôles écrits ; celle de préproduction est migrée depuis [3.7](003-07-commandes-de-release.md), celle de production l'est en [3.10](003-10-deploiement-et-instance-de-production.md). La partie de l'API entre dans le mécanisme unique de sauvegarde de la machine ([2.5](002-05-sauvegardes-hors-de-la-maison.md), [D26](001-01-decisions-architecture.md)) par un fragment :
- jeu « configuration » : la base `amnesic` sans aucune donnée de mail, et les fichiers non secrets de l'API ;
- jeu « secrets » : les secrets Podman des deux instances de l'API ;
- les mails, les pièces et leurs contenus ne sont **jamais** sauvegardés.

La restauration de la base de l'API est écrite, testée en CI, chronométrée en préproduction, et sert aussi à rafraîchir la préproduction. Le serveur PostgreSQL lui-même (installation, rôles, `pg_hba.conf`, ICU, sonde) relève de [2.4](002-04-serveur-postgresql.md) ; le chiffrement, l'envoi hors de la maison et la rétention des archives, de [2.5](002-05-sauvegardes-hors-de-la-maison.md).

## Existant V1

- **Base** : MySQL d'OVH Perso, administrée dans phpMyAdmin ([README](../../../api/README.md#2-créer-les-tables)). [`Database.php`](../../../api/src/Persistence/Database.php) force UTC à chaque connexion (`SET time_zone = '+00:00'`). L'unicité sans casse ni accents vient de `utf8mb4_0900_ai_ci` ([`schema.sql`](../../../api/sql/schema.sql)).
- **Sauvegardes de l'API** : aucune procédure écrite. Le README ne parle ni d'export ni de restauration.
- **Sauvegardes de la réception** ([Partie 5](../../../docs/mailpit/05-maintenance.md), « Données et sauvegardes ») : « facultatives : ce sont des mails de test ». `podman volume export mailpit-data` (les mails) et une archive `tar` de `/etc/mailpit`, du Quadlet, du script de déploiement du certificat, de `/etc/letsencrypt` et de `/root/.secrets/ovh.ini`, à garder hors du serveur. Cette partie de la machine est reprise en [2.5](002-05-sauvegardes-hors-de-la-maison.md).
- **Promesse « amnesic »** : 7 jours et 4096 mails dans Mailpit comme dans l'API ([README](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus), [3.6](003-06-retention-et-maintenance.md)).
- **Rejeu** : le seul filet de la V1 est Mailpit, qui garde 7 jours ; on rejoue un mail en retirant son tag `relayed` ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md)).

## Travail à réaliser

Les fichiers propres à l'API vont dans `v2/api/deploy/backup/` ([D19](001-01-decisions-architecture.md)) ; la procédure est écrite dans le README de `v2/api`, section « Sauvegarder et restaurer ».

1. **Bases de l'API.** `amnesic` et `amnesic_preprod`, leurs rôles `amnesic_owner`, `amnesic_app`, `amnesic_preprod_owner` et `amnesic_preprod_app`, la locale `C.UTF-8`, `timezone` à `UTC` et les privilèges par défaut sont posés en [2.4](002-04-serveur-postgresql.md). Ici :
   - première `amnesic-api migrate` ([3.7](003-07-commandes-de-release.md)) par le rôle `*_owner`, qui seul crée les tables : `amnesic_preprod` dès 3.7, `amnesic` en [3.10](003-10-deploiement-et-instance-de-production.md), avec les réglages et les secrets de l'instance de production ;
   - contrôles écrits dans `deploy/backup/check-api-db.sql` : `datlocale` (ou `datcollate`) vaut `C.UTF-8`, `SHOW timezone` vaut `UTC` pour `*_app`, chaque table appartient au `*_owner` de sa base, `*_app` y a `SELECT`, `INSERT`, `UPDATE` et `DELETE` mais ni `CREATE` ni `TRUNCATE`, un rôle de production ne se connecte pas à `amnesic_preprod` ni l'inverse ;
   - en préproduction seulement, `*_owner` joue aussi par `psql` le SQL produit par `mix contract.seed --sql` à partir de [004-11](004-11-compatibilite-sdk-et-parite.md) (la release ne contient pas Mix).
2. **Fragment de l'API** pour `amnesic-backup` : `/etc/amnesic/backup.d/api.conf` (nom proposé ; format défini en [2.5](002-05-sauvegardes-hors-de-la-maison.md)). Il déclare :
   - le dump de la base `amnesic` : `pg_dump -Fc` joué par `postgres`, avec `--exclude-table-data` sur `public.messages`, `public.parts`, `public.part_contents`, `public.message_recipients`, `public.health_pings`, `public.login_attempts` et `public.dashboard_sessions` (une restauration ne doit pas ranimer une session fermée depuis) ;
   - ce qui est donc gardé : schéma complet, `schema_migrations`, comptes, organisations, domaines, équipes, listes, jetons (empreintes), `token_refill`, bannissements (`login_blocks`), `relay_tokens` ;
   - le contrôle de l'archive par `pg_restore --list`, puis un fichier de comptages par table joint à l'archive ;
   - les fichiers non secrets de l'API, et d'elle seule : Quadlets `amnesic-api*` (les deux instances), `/etc/amnesic/api*.env`, configuration nginx de l'API, `/usr/local/bin/amnesic-api`, `deploy-api` ([3.10](003-10-deploiement-et-instance-de-production.md)), `amnesic-api-cert-deploy.sh` (crochet de [3.9](003-09-release-proxy-tls-et-preproduction.md)). Ni PostgreSQL, ni nginx en général, ni Certbot : ils sont dans le fragment de la machine ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ;
   - pour le jeu « secrets » : la liste des secrets Podman de l'API (point 4). Ce qui n'arrive qu'en [3.10](003-10-deploiement-et-instance-de-production.md) (`deploy-api`, secrets créés pour la production) est déclaré facultatif (`?`) jusque-là.

   `amnesic_preprod` n'est pas sauvegardée : elle se reconstruit par les migrations, `create-admin` ou un rafraîchissement (point 7).
3. **Mails : aucune sauvegarde** ([D26](001-01-decisions-architecture.md)). Les données de `messages`, `parts`, `part_contents` et `message_recipients` ne sont copiées nulle part.
   - **Pourquoi** : une copie hors de la maison survivrait aux suppressions faites dans le Dashboard et à la rétention de 7 jours, et il faudrait la purger au même rythme. Ce sont des mails de test, déjà jugés ainsi par la V1.
   - **Filets restants** : Mailpit (7 jours) pour les mails reçus avant le J0 de [9.3](009-03-bascule-de-production.md), jusqu'à son retrait en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) ; l'archive des mails relayés du relais Elixir ([007-08](007-08-refus-archive-et-commandes.md)) pour les mails reçus depuis. Les deux sont sur la même machine ([D4](001-01-decisions-architecture.md)) : si elle est perdue, les mails perdus le restent. Le README et la communication de [001-07](001-07-strategie-de-bascule-et-communication.md) l'annoncent.
4. **Jeu « secrets » de l'API**, archive chiffrée à part par le même mécanisme ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) :
   - secrets Podman des deux instances : les URL de base créées par `init-db` de [2.4](002-04-serveur-postgresql.md), sous leur nom (`amnesic_app_url`, `amnesic_owner_url`, `amnesic_preprod_app_url`, `amnesic_preprod_owner_url`, donc les mots de passe des rôles), injectées par `Secret=…,type=env,target=DATABASE_URL` ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; `SECRET_KEY_BASE`, `API_RELAY_TOKENS`, `RELEASE_COOKIE` ;
   - export par `podman secret inspect --showsecret` (version de Podman à vérifier ; repli : fichiers source rangés en `0600` sous `/root`), fait par `amnesic-backup` ; le fichier en clair est effacé dès l'archive chiffrée.

   Le jeton OVH, `/etc/letsencrypt` et la clé de chiffrement relèvent de [2.5](002-05-sauvegardes-hors-de-la-maison.md). Les certificats de l'API ne sont pas sauvegardés à part : on peut les redemander par DNS-01 ([3.9](003-09-release-proxy-tls-et-preproduction.md)). L'inventaire des secrets de l'API (nom, usage, qui y accède) est écrit dans le README.
5. **Restauration** (script `deploy/backup/restore-config`, section « Restaurer » du README) :
   1. arrêter l'instance (`systemctl stop amnesic-api`) ;
   2. déchiffrer les archives (`age -d`) sur une machine qui détient la clé, puis les copier sur la machine. Sur une machine neuve, la restauration de [2.5](002-05-sauvegardes-hors-de-la-maison.md) a déjà reposé les fichiers et recréé les secrets Podman ;
   3. recréer une base vide par `init-db --recreate amnesic` de [2.4](002-04-serveur-postgresql.md), rôles, mots de passe et secrets inchangés ;
   4. `pg_restore --exit-on-error --single-transaction -d amnesic`, joué par `postgres` : propriétaire `amnesic_owner` et droits de `amnesic_app` repris de l'archive (préproduction : point 7) ;
   5. jouer `fix-sequences.sql` (point 6) ;
   6. lancer `amnesic-api migrate` si l'archive est plus ancienne que la release. Une archive plus récente que la release est refusée ;
   7. démarrer l'instance et comparer les comptages à ceux de l'archive ;
   8. rejouer les mails voulus selon leur date de réception : reçus avant le J0 de [9.3](009-03-bascule-de-production.md), depuis Mailpit en retirant le tag `relayed` (relais PHP arrêté : procédure de [9.4](009-04-observation-et-vidange.md) ; possible jusqu'à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) ; reçus depuis, ils ne sont jamais passés par Mailpit : `amnesic-relay resend --since <date>` (ou `resend <ID>`) depuis l'archive du relais ([007-08](007-08-refus-archive-et-commandes.md)).

   Le fichier en clair est supprimé dès la fin.
6. **`fix-sequences.sql`** : `setval(…, coalesce(max(id), 0) + 1, false)` pour chaque colonne d'identité, ainsi justes même si l'archive ne garde pas les lignes des tables exclues (à vérifier). Ce script sert aussi à la reprise de [006-02](006-02-reprise-des-donnees.md).
7. **Rafraîchir la préproduction** : `restore-config --instance preprod <archive>` restaure une archive « configuration » de la production dans `amnesic_preprod`, recréée par `init-db --recreate amnesic_preprod`. Sans précaution, les objets restaurés appartiendraient à `amnesic_owner` et donneraient leurs droits à `amnesic_app` : `amnesic_preprod_owner` ne pourrait plus migrer et `amnesic_preprod_app` n'aurait aucun droit, car les privilèges par défaut de 2.4 ne valent que pour les objets créés par `amnesic_preprod_owner`. D'où `pg_restore --no-owner --role=amnesic_preprod_owner` : les objets sont créés par ce rôle et `amnesic_preprod_app` reçoit ses droits. Les entrées `DEFAULT ACL` de l'archive, propres à `amnesic_owner`, sont retirées de la liste (`pg_restore -l`, puis `-L`) : `amnesic_preprod_owner` ne peut pas les poser, et `amnesic_preprod` garde celles d'`init-db` (à vérifier par le test CI). Les ACL de l'archive sont gardées : le `GRANT` à `postfix` de [004-10](004-10-vue-des-domaines-acceptes.md) survit, et ceux à `amnesic_app` restent sans effet faute de `CONNECT`. Ensuite `amnesic-api migrate`, puis `check-api-db.sql` (point 1), qui vérifie les droits de `amnesic_preprod_app`. Ce rafraîchissement répète la restauration réelle à chaque usage. Avant le [Jalon 6](006-bascule-de-l-api.md), la production est vide : on rafraîchit à partir d'une archive faite sur la préproduction. Après, la préproduction reçoit les comptes et les empreintes de jetons de la production : le README le dit, et l'accès à la préproduction reste réservé aux mêmes personnes. `relay_tokens` est recalé au démarrage depuis `API_RELAY_TOKENS` de la préproduction ([004-01](004-01-authentification-du-relais.md)).

## Comportements à préserver

| V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Aucun mail gardé plus de 7 jours (Mailpit, API) | Aucun mail, aucune pièce dans une sauvegarde | — (renforcé) |
| Dates en UTC (connexion forcée) | Base et connexion en UTC ([3.4](003-04-schema-postgresql.md), [2.4](002-04-serveur-postgresql.md)) | — |
| Unicité des noms sans casse ni accents | `ci_ai` ; procédure ICU de [2.4](002-04-serveur-postgresql.md) | EC-25 ([D6](001-01-decisions-architecture.md), [3.4](003-04-schema-postgresql.md)) |
| Base administrée dans phpMyAdmin | `psql` local seulement, aucun accès réseau | Exploitation (README) |
| Pas de sauvegarde de l'API | Configuration et secrets chiffrés chaque jour, hors de la maison ; restauration testée | Exploitation (README) : nouveau |
| Sauvegarde facultative des mails de Mailpit | Aucune pour les mails de la V2 | Exploitation (README) |

## Tests

- **CI** (job `v2-api`, [001-06](001-06-socle-elixir-et-ci.md)), sur une base vide :
  - migrer, puis remplir chaque table par les fonctions d'aide aux tests de [3.4](003-04-schema-postgresql.md) et de [3.5](003-05-pieces-jointes-en-postgresql.md), et les données de test de la rétention ([3.6](003-06-retention-et-maintenance.md)). La tâche `mix contract.seed` de [001-04](001-04-suite-de-contrat-executable.md) n'existe qu'en [004-01](004-01-authentification-du-relais.md) ; elle pourra remplacer ce remplissage ensuite ;
  - lancer `amnesic-backup` de [2.5](002-05-sauvegardes-hors-de-la-maison.md) en mode local (sans envoi, clé `age` de test) avec le seul fragment de l'API, puis `restore-config` dans une seconde base ;
  - attendus : comptages identiques hors tables exclues, les sept tables exclues vides, bannissement présent, une insertion par table sans conflit de clé (séquences justes) ;
  - `restore-config --instance preprod` dans une troisième base, avec des rôles de préproduction d'essai : `migrate` passe par le rôle `*_owner` et `check-api-db.sql` passe, droits de `*_app` compris ;
  - listes des deux archives (`tar -t`) comparées à une liste attendue : aucun fichier hors de l'API, aucune valeur de secret hors de l'archive des secrets ; `pg_restore --list` ne montre aucune donnée (`TABLE DATA`) pour les sept tables exclues.
- **Scripts** : `shellcheck` sur `restore-config` et les scripts de `deploy/backup/`.
- **Préproduction**, après la migration d'`amnesic` en [3.10](003-10-deploiement-et-instance-de-production.md) (avant, l'archive ne contient aucune table) : sauvegarde réelle envoyée hors de la maison, téléchargée, puis restaurée par un rafraîchissement de `amnesic_preprod` ; durée notée au journal de bascule de [001-07](001-07-strategie-de-bascule-et-communication.md).

## Critères d'acceptation

- [ ] `check-api-db.sql` passe sur `amnesic_preprod` migrée (sur `amnesic`, en [3.10](003-10-deploiement-et-instance-de-production.md)).
- [ ] Deux jours successifs de sauvegarde sont hors de la maison avec la partie de l'API dans les deux jeux. Une fois déchiffrée, aucune archive ne contient de ligne de `messages`, `parts`, `part_contents` ni `message_recipients`.
- [ ] Le test de restauration est vert en CI.
- [ ] Après 3.10, une restauration complète de la base de l'API (configuration et secrets) a été faite en préproduction sur une base vide, avec des comptages identiques ; l'archive des secrets, déchiffrée, contient chaque secret de l'inventaire.
- [ ] Après 3.10, un rafraîchissement de la préproduction a été joué une fois, avec sa durée notée ; ensuite `amnesic-api migrate` et `check-api-db.sql` passent sur `amnesic_preprod`.
- [ ] L'inventaire des secrets de l'API est écrit dans le README de `v2/api`.

## Points d'attention

- L'archive de configuration contient des hachés bcrypt et des empreintes de jetons. Elle reste chiffrée de bout en bout, et le fichier en clair de la restauration est supprimé aussitôt.
- Après le jalon 6, restaurer la production arrête l'API : le relais PHP, puis le relais Elixir, réessaient et les mails attendent en amont, sans perte ; les clients du SDK reçoivent `503` du proxy et relancent ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
- Une table ajoutée plus tard par une migration de l'API est sauvegardée par défaut : si elle contient des mails ou des données personnelles de courte durée, l'étape qui la crée l'ajoute aux exclusions du fragment, et le test CI de la liste attendue échoue tant qu'elle n'y est pas.
- Le choix « pas de sauvegarde des mails » peut être revu en V2.x, à condition d'avoir une purge à 7 jours prouvée à la destination.
- Option écartée : une sauvegarde de l'API séparée de celle de la machine. Un seul mécanisme, des fragments par composant ([D26](001-01-decisions-architecture.md)).
