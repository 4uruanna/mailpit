# Étape 3.8 — Serveur PostgreSQL et sauvegardes

> **Jalon** : [Jalon 3 — API Phoenix : socle, données et hébergement](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [001-01 — Décisions d'architecture](001-01-decisions-architecture.md) (D4 écrite), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md) · **Taille** : M

## Objectif

PostgreSQL de Debian 13 tourne sur l'hôte de l'API choisi par [D4](001-01-decisions-architecture.md). Il porte deux bases, production et préproduction, en `C.UTF-8` et en UTC, et n'est joignable qu'en local. Les sauvegardes de l'API et de PostgreSQL suivent [D26](001-01-decisions-architecture.md) :
- deux jeux, « configuration » et « secrets », sont faits chaque jour, chiffrés à part et envoyés hors du serveur ;
- les mails et les pièces jointes ne sont **pas** sauvegardés, pas plus que le spool du relais et la file de Postfix ;
- aucun fichier de Postfix ni du relais n'y entre : ils relèvent de la sauvegarde du serveur de mails de [002-12](002-12-bascule-documentation-et-observation.md), distincte même sur un seul VPS ;
- la restauration est écrite, testée en CI et chronométrée en préproduction.

Une procédure protège les index `ci_ai` des montées de version d'ICU, et une sonde horaire signale dans journald ce qui dérive.

## Existant V1

- **Base** : MySQL d'OVH Perso, administrée dans phpMyAdmin ([README](../../../api/README.md#2-créer-les-tables)). [`Database.php`](../../../api/src/Persistence/Database.php) force UTC à chaque connexion (`SET time_zone = '+00:00'`). L'unicité sans casse ni accents vient de `utf8mb4_0900_ai_ci` ([`schema.sql`](../../../api/sql/schema.sql)).
- **Sauvegardes de l'API** : aucune procédure écrite. Le README ne parle ni d'export ni de restauration.
- **Sauvegardes du serveur de mails** ([Partie 5](../../../docs/mailpit/05-maintenance.md), « Données et sauvegardes ») : elles sont « facultatives : ce sont des mails de test ». On y trouve `podman volume export mailpit-data` (les mails) et une archive `tar` de `/etc/mailpit`, du Quadlet, du script de déploiement du certificat, de `/etc/letsencrypt` et de `/root/.secrets/ovh.ini`, à garder hors du serveur.
- **Promesse « amnesic »** : 7 jours et 4096 mails dans Mailpit comme dans l'API ([README](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus), [3.6](003-06-retention-et-maintenance.md)).
- **Système** : `unattended-upgrades` est activé ([Partie 5](../../../docs/mailpit/05-maintenance.md), « Système Debian »). Les correctifs de PostgreSQL et d'ICU s'installeront donc seuls.

## Travail à réaliser

Les fichiers vont dans `v2/api/deploy/postgresql/` et `v2/api/deploy/backup/` ([D19](001-01-decisions-architecture.md)). La procédure est écrite dans le README de `v2/api`.

1. **Installation** : `apt install postgresql`, soit PostgreSQL 17 sur Debian 13 (à vérifier), cluster `17/main`. Fichier `conf.d/amnesic.conf` :
   - `listen_addresses = ''` : socket Unix seulement ; l'API y accède par `/run/postgresql` monté dans son conteneur ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
   - `timezone = 'UTC'`, `log_timezone = 'UTC'`, `password_encryption = 'scram-sha-256'` ;
   - `idle_in_transaction_session_timeout = '5min'` ;
   - `log_min_duration_statement = '2s'`, avec `log_parameter_max_length = 0` et `log_parameter_max_length_on_error = 0`, pour qu'aucun haché ni aucune empreinte de jeton n'entre dans le journal (à vérifier) ;
   - mémoire laissée aux défauts, sauf mesure en préproduction.
2. **Bases et rôles** (`init.sql`, joué par `postgres` avec la variable `instance` = `amnesic` ou `amnesic_preprod`) :
   - `CREATE DATABASE :instance OWNER :instance_owner TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER builtin BUILTIN_LOCALE 'C.UTF-8'` (fournisseur `builtin` de PostgreSQL 17, à vérifier ; repli : `LOCALE 'C.UTF-8'` de la libc) ;
   - `ALTER DATABASE :instance SET timezone TO 'UTC'`, garde-fou demandé par [3.4](003-04-schema-postgresql.md) ;
   - rôle `*_owner` (`LOGIN`), propriétaire de la base et du schéma `public`, qui seul joue les migrations ([3.7](003-07-commandes-de-release.md)) et, en préproduction seulement, par `psql`, le SQL produit par `mix contract.seed --sql` de [004-11](004-11-compatibilite-sdk-et-parite.md) (la release ne contient pas Mix) ;
   - rôle `*_app` (`LOGIN`) : `CONNECT`, `USAGE` sur `public`, puis `ALTER DEFAULT PRIVILEGES FOR ROLE *_owner` donnant `SELECT, INSERT, UPDATE, DELETE` sur les tables et `USAGE, SELECT` sur les séquences. Il n'a ni `CREATE` ni `TRUNCATE` ;
   - `REVOKE ALL ON DATABASE … FROM PUBLIC`, et `REVOKE CREATE ON SCHEMA public FROM PUBLIC` ;
   - mots de passe générés à la création et rangés dans des secrets Podman ([3.9](003-09-release-proxy-tls-et-preproduction.md)), jamais dans un fichier du dépôt.
3. **`pg_hba.conf`** : une ligne `local <base> <rôles de la base> scram-sha-256` par instance, avant les lignes Debian. Aucune ligne `host` pour ces rôles, et `postgres` reste en `peer`. La base de préproduction n'est donc pas lisible par les rôles de production, ni l'inverse.
4. **Alignement avec la CI** : le service PostgreSQL de [001-06](001-06-socle-elixir-et-ci.md) crée sa base en `C.UTF-8` de la libc. On l'aligne sur le serveur (`--locale-provider=builtin --builtin-locale=C.UTF-8` dans `POSTGRES_INITDB_ARGS`, à vérifier), ou l'on garde la libc des deux côtés si l'essai E6 de [001-02](001-02-essais-de-faisabilite.md) le préfère.
5. **Jeu « configuration »** ([D26](001-01-decisions-architecture.md)), par le script `amnesic-api-backup` et un minuteur quotidien (`Persistent=true`, `RandomizedDelaySec=30min`) :
   - `runuser -u postgres -- pg_dump -Fc` avec `--exclude-table-data` sur `public.messages`, `public.parts`, `public.message_recipients`, `public.health_pings` et `public.login_attempts` (liste D26), plus `public.dashboard_sessions` : une restauration ne doit pas ranimer une session fermée depuis ;
   - les bannissements (`login_blocks`), les comptes, les organisations, les jetons (empreintes), `relay_tokens` et `schema_migrations` sont gardés ;
   - contrôle de l'archive par `pg_restore --list`, puis ajout d'un fichier de comptages par table ;
   - fichiers non secrets de l'API, et d'elle seule : Quadlets `/etc/containers/systemd/amnesic-api*` (les deux instances, motif exclu de l'archive de [002-12](002-12-bascule-documentation-et-observation.md)), `/etc/amnesic/api*.env`, configuration nginx de l'API, `/usr/local/bin/amnesic-api`, `amnesic-api-backup`, `amnesic-api-cert-deploy.sh` (crochet de [3.9](003-09-release-proxy-tls-et-preproduction.md)) et `amnesic-db-check`, chacun nommé sans motif, unités `amnesic-api-backup.*` et `amnesic-db-check.*`, `conf.d/amnesic.conf` et `pg_hba.conf` de PostgreSQL. Jamais `/etc/postfix`, `/etc/amnesic/relay*.env`, `amnesic-relay*` ni `amnesic-domains*` : ils sont dans les archives de 2.12 ;
   - chiffrement sur le serveur vers une clé **publique** (`age`, ou `gpg` au choix de l'exploitant, noté au README) : la clé privée n'est jamais sur le serveur ;
   - envoi hors du serveur (`rclone` vers un stockage tiers, ou `rsync` vers une autre machine), avec si possible un compte qui ne peut ni effacer ni réécrire (à vérifier selon le fournisseur) ;
   - rétention de 30 archives quotidiennes et 12 mensuelles, élaguée à la destination par le script ;
   - un fichier témoin `/var/lib/amnesic-api-backup/last-success` est écrit à la fin, et chaque échec écrit `[backup] ERROR …` dans journald.
6. **Mails : aucune sauvegarde** ([D26](001-01-decisions-architecture.md)). Les tables `messages`, `parts` et `message_recipients` et le volume des pièces ([3.5](003-05-stockage-des-pieces-jointes.md)) ne sont copiés nulle part. Le spool du relais ([007-03](007-03-spool-durable.md)) et la file de Postfix relèvent de [002-12](002-12-bascule-documentation-et-observation.md), qui ne les copie pas non plus.
   - **Pourquoi** : une copie hors du serveur survivrait aux suppressions faites dans le Dashboard et à la rétention de 7 jours, et il faudrait la purger au même rythme. Ce sont des mails de test, déjà jugés ainsi par la V1.
   - **Filets restants** : le rejeu depuis Mailpit, qui garde 7 jours, jusqu'au [Jalon 8](008-postfix-vers-le-relais-elixir.md), puis l'archive des mails livrés du relais ([007-08](007-08-refus-archive-et-commandes.md)). Si le serveur est perdu, ces filets le sont aussi quand ils y tournent ([D4](001-01-decisions-architecture.md)) : le spool se reconstruit ([008-03](008-03-recette-de-bout-en-bout.md)) et les mails perdus le restent. Le README et la communication de [001-07](001-07-strategie-de-bascule-et-communication.md) l'annoncent.
7. **Jeu « secrets »**, archive chiffrée à part, faite par le même script avec la même clé publique :
   - export des secrets Podman des deux instances (`DATABASE_URL` des rôles `*_app` et `*_owner`, donc leurs mots de passe, `SECRET_KEY_BASE`, `API_RELAY_TOKENS`, `RELEASE_COOKIE`), par `podman secret inspect --showsecret` (version de Podman à vérifier ; repli : fichiers source rangés en `0600` sous `/root`) ;
   - `/root/.secrets/ovh.ini` en cas B seulement. En cas A, le jeton OVH et `/etc/letsencrypt` sont dans l'archive des secrets du serveur de mails ([002-12](002-12-bascule-documentation-et-observation.md)) ;
   - le fichier en clair est effacé dès l'archive chiffrée.

   La clé privée `age` (ou `gpg`) et les accès à la destination ne sont dans aucune archive : l'exploitant les garde hors du serveur. L'inventaire du README dit où vit chaque secret et qui y accède. Les certificats de l'API ne sont pas sauvegardés : on les redemande par DNS-01 ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
8. **Restauration** (section « Restaurer » du README, script `restore-config`) :
   1. arrêter l'API (`systemctl stop amnesic-api`) ;
   2. déchiffrer les archives (`age -d`) sur une machine qui détient la clé, puis les copier sur le serveur. Sur un serveur neuf, reposer d'abord les fichiers de configuration et recréer les secrets Podman depuis l'archive des secrets (`podman secret create … -`) ;
   3. recréer une base vide par `init.sql`, mot de passe des rôles inchangé ;
   4. `pg_restore --exit-on-error --single-transaction -d amnesic`, joué par `postgres` ;
   5. jouer `fix-sequences.sql`, qui fait `setval(…, coalesce(max(id), 0) + 1, false)` pour chaque colonne d'identité. Les séquences sont ainsi justes même si l'archive ne les a pas gardées pour les tables exclues (à vérifier). Ce script sert aussi à la reprise de [006-02](006-02-reprise-des-donnees.md) ;
   6. lancer `amnesic-api migrate` si l'archive est plus ancienne que la release. Une archive plus récente que la release est refusée ;
   7. démarrer l'API et comparer les comptages à ceux de l'archive. Les fichiers de pièces restés sur le disque deviennent orphelins et partent au bout d'une heure ([3.6](003-06-retention-et-maintenance.md)) ;
   8. tant que Mailpit tourne, rejouer les mails voulus depuis Mailpit en retirant le tag `relayed`.
9. **Montée de version d'ICU** (`collations-check.sql`, section « Mettre à jour le système » du README) :
   - le contrôle compare `collversion` à `pg_collation_actual_version(oid)` pour `ci_ai`, et `datcollversion` à `pg_database_collation_actual_version(oid)` ;
   - en cas d'écart :
     1. lister les index qui utilisent `ci_ai` (`pg_index.indcollation`, casté en `oid[]`, à vérifier) ;
     2. chercher les doublons sous les nouvelles règles ;
     3. `REINDEX INDEX CONCURRENTLY` sur chacun de ces index ;
     4. `ALTER COLLATION ci_ai REFRESH VERSION` ;
     5. rejouer le contrôle ;
   - montée majeure de PostgreSQL (Debian 14) : `pg_upgradecluster`, puis la procédure ci-dessus, puis `vacuumdb --all --analyze-in-stages`. On la joue d'abord en préproduction.
10. **Sonde `amnesic-db-check`** (minuteur horaire de l'hôte, sur le modèle de [002-08](002-08-supervision-de-la-file.md)). Elle écrit `[db] WARN …` dans journald si :
    - `pg_isready` échoue ;
    - le témoin de sauvegarde a plus de 26 h ;
    - une collation est en écart ;
    - il reste moins de 20 % de place pour les données PostgreSQL ou pour le volume des pièces. Quand le VPS le permet, ce volume est sur un autre système de fichiers que PostgreSQL, comme le spool du relais le sera ([D29](001-01-decisions-architecture.md)) : un disque plein de pièces ne bloque pas la base.

## Comportements à préserver

| V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Aucun mail gardé plus de 7 jours (Mailpit, API) | Aucun mail dans une sauvegarde | — (renforcé) |
| Dates en UTC (connexion forcée) | Serveur, base et connexion en UTC ([3.4](003-04-schema-postgresql.md)) | — |
| Unicité des noms sans casse ni accents | `ci_ai` et procédure ICU | EC-25 ([D6](001-01-decisions-architecture.md), [3.4](003-04-schema-postgresql.md)) |
| Base administrée dans phpMyAdmin | `psql` local seulement, aucun accès réseau | Exploitation (README) |
| Pas de sauvegarde de l'API | Configuration et secrets chiffrés chaque jour, en deux archives ; restauration testée | Exploitation (README) : nouveau |
| Sauvegarde facultative des mails de Mailpit | Aucune pour les mails de la V2 | Exploitation (README) |

## Tests

- **CI** (job `v2-api`, [001-06](001-06-socle-elixir-et-ci.md)), sur une base vide :
  - migrer, puis remplir chaque table par les fonctions d'aide aux tests de [3.4](003-04-schema-postgresql.md) et les données de test de la rétention ([3.6](003-06-retention-et-maintenance.md)). La tâche `mix contract.seed` de [001-04](001-04-suite-de-contrat-executable.md) n'existe qu'en [004-11](004-11-compatibilite-sdk-et-parite.md) ; elle pourra remplacer ce remplissage ensuite ;
  - lancer `amnesic-api-backup` en mode local (sans envoi, clé `age` de test), puis `restore-config` dans une seconde base ;
  - attendus : comptages identiques hors tables exclues, les six tables exclues vides, bannissement présent, une insertion par table sans conflit de clé ;
  - listes des deux archives (`tar -t`) comparées à une liste attendue : aucun fichier de Postfix ni du relais dans la configuration, aucune valeur de secret hors de l'archive des secrets.
- **Collations** : `collations-check.sql` ne rend rien sur une base neuve. Il rend `ci_ai` après un `UPDATE pg_collation SET collversion = '0'` joué en superutilisateur dans la CI (à vérifier), puis plus rien après la procédure.
- **Scripts** : `shellcheck` sur les scripts de `deploy/`.
- **Préproduction** : sauvegarde réelle envoyée hors du serveur, restauration dans `amnesic_restore_test` à partir de l'archive téléchargée, durée notée au journal de bascule de [001-07](001-07-strategie-de-bascule-et-communication.md).

## Critères d'acceptation

- [ ] `SELECT datlocprovider, datlocale FROM pg_database` (colonnes de PostgreSQL 17, à vérifier) montre `C.UTF-8` pour les deux bases, et `SHOW timezone` vaut `UTC` pour `*_app`.
- [ ] `ss -ltnp` ne montre PostgreSQL sur aucun port TCP. Un rôle de production ne peut pas se connecter à la base de préproduction.
- [ ] Deux jours successifs de sauvegarde sont hors du serveur, chacun en deux archives chiffrées (configuration, secrets). Une fois déchiffrée, aucune ne contient de ligne de `messages` ni de fichier du relais.
- [ ] Les deux jeux ont été restaurés complètement en préproduction sur une base vide, avec des comptages identiques ; l'archive des secrets, déchiffrée, contient chaque secret de l'inventaire (critère du jalon).
- [ ] Un échec de sauvegarde simulé donne une ligne `[db] WARN` dans l'heure.
- [ ] La procédure ICU a été jouée une fois en préproduction, même sans index à reconstruire.
- [ ] L'inventaire des secrets est écrit, et la clé privée (`age` ou `gpg`) n'est pas sur le serveur.

## Points d'attention

- `unattended-upgrades` peut redémarrer PostgreSQL pour un correctif. Les requêtes en cours échouent alors en `500` : le relais les rejoue et le SDK réessaie ([`sdk/README.md`](../../../sdk/README.md)). On le garde, plutôt que de retarder des correctifs de sécurité.
- L'archive de configuration contient des hachés bcrypt et des empreintes de jetons. Elle doit rester chiffrée de bout en bout, et le fichier en clair de la restauration est supprimé aussitôt.
- Si un essai montre que le fournisseur `builtin` n'existe pas dans le paquet Debian, le repli libc `C.UTF-8` dépend de la glibc : le contrôle de `datcollversion` couvre alors aussi les montées de Debian.
- Le choix « pas de sauvegarde des mails » peut être revu en V2.x, à condition d'avoir une purge à 7 jours prouvée à la destination.
- Aucune alerte ne sort du serveur : tout reste dans journald. Une sonde extérieure reste à choisir ([001-07](001-07-strategie-de-bascule-et-communication.md)).
