# Étape 2.4 — Serveur PostgreSQL

> **Jalon** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Dépend de** : [2.1 — État des lieux et socle du serveur](002-01-etat-des-lieux-et-socle-du-serveur.md) ; E3 et E6 de [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) pour les valeurs · **Taille** : L

## Objectif

Le serveur PostgreSQL de Debian 13 (17, à vérifier) tourne sur la machine, joignable par sa socket Unix seulement. Il porte les quatre bases de la V2 ([D5](001-01-decisions-architecture.md)), vides, en `C.UTF-8` et en UTC : `amnesic` et `amnesic_preprod` pour l'API, `amnesic_relay` et `amnesic_relay_preprod` pour la file du relais. Chacune a son rôle `*_owner` (migrations) et son rôle `*_app` (exécution) ; le rôle `postfix` existe pour [D20](001-01-decisions-architecture.md). Les réglages tiennent les gros `bytea` (mails et pièces jusqu'à 50 Mo, [D24](001-01-decisions-architecture.md)), le budget disque est chiffré, les procédures de montée d'ICU et de PostgreSQL sont écrites, et la sonde `amnesic-db-check` signale chaque heure ce qui menace les données. Les migrations de chaque application créent ses tables ([3.7](003-07-commandes-de-release.md), [3.10](003-10-deploiement-et-instance-de-production.md), [7.11](007-11-installation-et-mise-en-service.md)).

## Existant V1

- **Base de l'API** : MySQL d'OVH Perso, administrée dans phpMyAdmin ([README](../../../api/README.md#2-créer-les-tables)). [`Database.php`](../../../api/src/Persistence/Database.php) force UTC à chaque connexion. L'unicité des noms sans casse ni accents vient de `utf8mb4_0900_ai_ci` ([`schema.sql`](../../../api/sql/schema.sql)).
- **Réception** : Mailpit garde ses mails dans SQLite, dans son volume ; le relais PHP n'a aucune base ([relay/README.md](../../../relay/README.md)).
- **Aucun** serveur de base sur la machine, aucune sonde, aucun budget disque écrit. Seule limite : 7 jours et 4096 mails, dans Mailpit comme dans l'API.

## Travail à réaliser

Fichiers dans `v2/server/postgresql/` ; procédures dans la section « PostgreSQL » du README de `v2/server`.

1. **Installation** : `apt install -y postgresql` ; cluster `main` de Debian, données dans `/var/lib/postgresql/<version>/main`, sur le système de fichiers prévu en [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md). Écarté : PostgreSQL en conteneur. Le paquet suit les mises à jour de sécurité de Debian, et Postfix lit la socket de l'hôte en `peer`.
2. **`conf.d/amnesic.conf`** (inclus par le `postgresql.conf` de Debian, à vérifier) :
   - `listen_addresses = ''` : socket seulement, aucun TCP, même local ;
   - `timezone = 'UTC'`, `log_timezone = 'UTC'`, `password_encryption = 'scram-sha-256'` ;
   - `idle_in_transaction_session_timeout = '5min'`, `log_min_duration_statement = '2s'` ;
   - `log_parameter_max_length = 0`, `log_parameter_max_length_on_error = 0` et `log_error_verbosity = 'terse'` : ni contenu de mail ni secret dans le journal (essai du point 11). Sans `terse`, une insertion refusée par une contrainte recopie le début de la ligne dans `DETAIL` ;
   - journal du cluster dans `/var/log/postgresql/`, hors de journald : `/etc/logrotate.d/postgresql-common` de Debian (rotation hebdomadaire, 10 fichiers) est remplacé par une rotation quotidienne de 14 fichiers, versionnée dans `v2/server`, soit la durée de journald ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) ;
   - durabilité : réglages par défaut gardés, jamais abaissés (`synchronous_commit = on`, `full_page_writes = on`). [3.5](003-05-pieces-jointes-en-postgresql.md) et [7.3](007-03-file-d-attente-postgresql.md) en dépendent ;
   - gros `bytea` : `max_wal_size = '4GB'` (proposé, contre 1 Go par défaut, pour espacer les points de contrôle pendant une rafale de gros mails ; à mesurer par E3). `default_toast_compression = 'lz4'` seulement si E3 montre un gain et si le paquet a `lz4` (à vérifier). Le mode de stockage des colonnes (`STORAGE EXTERNAL` ou compression) est posé par les migrations de l'API ([3.4](003-04-schema-postgresql.md), [3.5](003-05-pieces-jointes-en-postgresql.md)) et du relais ([7.3](007-03-file-d-attente-postgresql.md)) ;
   - mémoire (valeurs proposées, revues avec E3 et la mémoire relevée en 2.1) : `shared_buffers` à 25 % de la mémoire, 2 Go au plus ; `effective_cache_size` à 50 % ; `work_mem` et `maintenance_work_mem` par défaut. Budget d'E3 : un processus serveur monte d'au plus trois fois la taille du mail écrit. Le README tient la somme : pics de la BEAM de l'API et du relais, PostgreSQL, Mailpit, nginx, marge ;
   - `max_connections` par défaut (100), si la somme des pools le permet (point 5).
3. **Script `init-db <base>`** (lancé par root, `psql` joué par `postgres`, idempotent) pour chacune des quatre bases :
   - rôles `<base>_owner` et `<base>_app` en `LOGIN`, créés s'ils manquent ; mot de passe aléatoire tiré à la création seulement, passé à `psql` par l'entrée standard, jamais en argument, avec `log_min_error_statement = panic` pour la session (à vérifier) ;
   - `CREATE DATABASE <base> OWNER <base>_owner TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER builtin BUILTIN_LOCALE 'C.UTF-8'` (PG 17, à vérifier ; repli `LOCALE 'C.UTF-8'` en `libc` si E6 le retient) ; `ALTER DATABASE <base> SET timezone TO 'UTC'` ;
   - `REVOKE ALL ON DATABASE <base> FROM PUBLIC` ; `CONNECT` aux deux rôles de la base seulement ;
   - schéma `public` à `<base>_owner`, `REVOKE CREATE ON SCHEMA public FROM PUBLIC`, `USAGE` à `<base>_app` ;
   - `ALTER DEFAULT PRIVILEGES FOR ROLE <base>_owner IN SCHEMA public` : `SELECT, INSERT, UPDATE, DELETE` sur les tables et `USAGE, SELECT` sur les séquences pour `<base>_app` ; ni `CREATE` ni `TRUNCATE` ;
   - secrets Podman `<base>_app_url` et `<base>_owner_url` (noms proposés, repris par les `Secret=` de [3.9](003-09-release-proxy-tls-et-preproduction.md), [3.10](003-10-deploiement-et-instance-de-production.md) et [7.11](007-11-installation-et-mise-en-service.md)), qui portent l'URL complète par la socket `/run/postgresql` (syntaxe à vérifier). Aucun mot de passe dans le dépôt ni dans un fichier en clair ;
   - `init-db --recreate <base>` : après confirmation tapée, supprime la base par `DROP DATABASE <base> WITH (FORCE)` (PostgreSQL 13 et plus), qui coupe les connexions restantes, dont celles que `proxymap` de Postfix garde sur `amnesic` après le [jalon 9](009-bascule-de-la-reception.md) ; jusqu'à la fin de la restauration, Postfix répond `451` aux domaines déclarés (E8), sans perte de mail ([D20](001-01-decisions-architecture.md)). Il recrée ensuite la base vide et rejoue sur la base neuve tout ce qui est propre à une base : `timezone`, `CONNECT`, schéma `public` à `<base>_owner` (qui peut donc y poser des `GRANT`), privilèges par défaut vers `<base>_app` et, pour `amnesic`, les droits de `postfix` (point 4). Rôles, mots de passe et secrets inchangés. Il sert à la restauration de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), au rafraîchissement de la préproduction ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), point 7, qui garde ces privilèges par défaut et non ceux de l'archive) et à la perte d'une base du relais ([7.11](007-11-installation-et-mise-en-service.md)).
4. **Rôle `postfix`** ([D20](001-01-decisions-architecture.md)) :
   - `CREATE ROLE postfix LOGIN`, sans mot de passe, par `init-db amnesic` ; `CONNECT` sur `amnesic` seulement, `USAGE` sur son schéma `public`, aucun autre droit ;
   - **droit de lecture** : la migration de [4.10](004-10-vue-des-domaines-acceptes.md) qui crée ou recrée la vue `postfix_accepted_domains` fait `REVOKE ALL … FROM PUBLIC` puis `GRANT SELECT ON postfix_accepted_domains TO postfix`, sans condition. Si le rôle manque, elle échoue avec un message qui renvoie ici : sur la machine, `init-db amnesic` passe donc avant toute migration de l'API. En CI et sur le poste, `postfix` est créé en `NOLOGIN` dans le service PostgreSQL avant les migrations ([1.6](001-06-socle-elixir-et-ci.md), [4.1](004-01-authentification-du-relais.md)) ; seuls le job `v2-images`, pour le test des rôles réels de [3.7](003-07-commandes-de-release.md), et le banc de [8.9](008-09-ci-de-la-configuration-postfix.md), où Postfix doit se connecter en `peer`, le créent en `LOGIN` par `init-db`. Le droit vit ainsi avec la vue : une vue supprimée puis recréée le perd, et la migration le redonne ;
   - écartés : un script de 2.4 joué après chaque migration (deux endroits à tenir) ; des privilèges par défaut pour `postfix` (ils donneraient toutes les tables futures) ; un `GRANT` conditionnel dans un bloc `DO` (un rôle absent en production passerait inaperçu, et Postfix répondrait `451` à tous les domaines déclarés) ;
   - `check-db.sql` vérifie, une fois la vue créée, `has_table_privilege('postfix', 'public.postfix_accepted_domains', 'SELECT')` et l'absence de tout autre droit de `postfix`. Sur `amnesic_preprod`, l'octroi est sans effet : le rôle n'y a ni `CONNECT` ni ligne `pg_hba.conf`.
5. **`pg_hba.conf`** (fichier complet versionné, qui remplace celui de Debian ; la première ligne qui correspond s'applique) :
   ```
   local  all                    postgres                                               peer
   local  amnesic                amnesic_owner,amnesic_app                              scram-sha-256
   local  amnesic                postfix                                                peer
   local  amnesic_preprod        amnesic_preprod_owner,amnesic_preprod_app              scram-sha-256
   local  amnesic_relay          amnesic_relay_owner,amnesic_relay_app                  scram-sha-256
   local  amnesic_relay_preprod  amnesic_relay_preprod_owner,amnesic_relay_preprod_app  scram-sha-256
   local  all                    all                                                    reject
   ```
   - aucune ligne `host` ; les conteneurs joignent la socket par `Volume=/run/postgresql:/run/postgresql` ([3.9](003-09-release-proxy-tls-et-preproduction.md), [7.11](007-11-installation-et-mise-en-service.md)). `peer` se fie à l'UID du client, vu tel quel par l'hôte : ceux des conteneurs sont fixés en [1.6](001-06-socle-elixir-et-ci.md) (point 10), hors de la plage du système, et les scripts de déploiement vérifient qu'aucun compte de l'hôte ne les porte ;
   - repli d'E8 si `peer` échoue pour `postfix` : `scram-sha-256` sur la socket, tranché en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) ;
   - connexions (valeurs proposées) : pools de l'API (10 en production, réduit en préproduction, [3.1](003-01-projet-configuration-et-journal.md)), du relais (10 plus le verrou, par instance, [7.1](007-01-application-configuration-et-deploiement.md)), `proxymap` de Postfix, commandes et migrations ; `CONNECTION LIMIT 15` pour `amnesic_preprod_app` et `amnesic_relay_preprod_app`, `10` pour `postfix`. Le `MemoryMax=` des conteneurs de préproduction ([2.6](002-06-preproduction-sur-la-machine.md)) ne borne pas les processus de PostgreSQL : seules ces limites le font.
6. **Budget disque** (tableau du README, valeurs de départ, revues à chaque fenêtre d'observation) :

   | Poste | Valeur de départ | Source |
   |---|---|---|
   | `amnesic` | volume V1 relevé en [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) (base MySQL, pièces, mails de 7 jours) × 1,5 | rétention de [3.6](003-06-retention-et-maintenance.md) |
   | `amnesic_preprod` | 512 mails au plus, même taille moyenne | `API_MAX_MESSAGES` de [3.9](003-09-release-proxy-tls-et-preproduction.md) |
   | `amnesic_relay` | plafond de file `RELAY_QUEUE_MAX_BYTES` (5 Gio) + plafond de l'archive | [7.3](007-03-file-d-attente-postgresql.md), [7.8](007-08-refus-archive-et-commandes.md) |
   | `amnesic_relay_preprod` | plafonds réduits (1 Gio chacun, proposé ici, posé en 7.11) | [7.11](007-11-installation-et-mise-en-service.md) |
   | WAL | `max_wal_size` + 1 Go | point 2 |
   | Marge | 20 % du système de fichiers libres, plus la taille de la plus grosse table | point 7 |

7. **Autovacuum et place non rendue** : réglages globaux par défaut. Une ligne supprimée laisse sa place, réutilisée après le passage de l'autovacuum, jamais rendue au système ([3.6](003-06-retention-et-maintenance.md)). Rendre la place demande `VACUUM FULL` (verrou exclusif) ou `pg_repack` (à vérifier dans Debian), qui écrivent une copie de la table : d'où la marge de la plus grosse table. Procédure écrite, jamais automatique, hors fenêtre d'observation. Le README donne la requête de suivi (`n_dead_tup`, `last_autovacuum` de `pg_stat_user_tables`).
8. **Montée d'ICU** (`collations-check.sql`, joué dans chaque base) :
   - contrôle : `collversion` de `ci_ai` contre `pg_collation_actual_version(oid)` ; `datcollversion` contre `pg_database_collation_actual_version(oid)` ;
   - en cas d'écart : lister les index qui utilisent `ci_ai` (`pg_index.indcollation` converti en `oid[]`, à vérifier) ; chercher les doublons sous la nouvelle collation et les régler à la main (EC-25 de [1.3](001-03-specification-du-contrat-v1.md)) ; `REINDEX INDEX CONCURRENTLY` de chaque index ; `ALTER COLLATION ci_ai REFRESH VERSION` ; `ALTER DATABASE … REFRESH COLLATION VERSION` si la base a dérivé ; nouveau contrôle ;
   - quand : après une montée de version majeure de Debian ou de PostgreSQL, et dès que la sonde le signale.
9. **Montée de version majeure de PostgreSQL** : `pg_upgradecluster` (méthode et durée à mesurer), puis la procédure ICU, puis `vacuumdb --all --analyze-in-stages`, puis contrôle de `conf.d/amnesic.conf` et de `pg_hba.conf` dans le nouveau cluster. Production et préproduction partagent le cluster : la répétition se fait sur une machine virtuelle restaurée par [2.5](002-05-sauvegardes-hors-de-la-maison.md), pas en préproduction. Jamais pendant une fenêtre d'observation ; annoncée comme une coupure ([2.7](002-07-supervision-et-coupures.md)).
10. **Sonde `amnesic-db-check`** (unité et minuterie horaires, lancée par root, `psql` joué par `postgres`). Le dossier `/run/amnesic`, vidé à chaque démarrage, est recréé par `/etc/tmpfiles.d/amnesic-run.conf` (`d /run/amnesic 0755 root root -`, nom proposé, distinct du `amnesic.conf` de Postfix en [8.3](008-03-transport-lmtp-et-file.md)), posé ici et sauvegardé par `machine.conf` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ; [2.7](002-07-supervision-et-coupures.md) et [8.8](008-08-supervision-de-la-file.md) s'en servent. La sonde écrit `[db] WARN <motif>` dans journald, l'état dans `/run/amnesic/db-check.json` (nom proposé), et sort en erreur, ce qui déclenche l'alerte de [2.7](002-07-supervision-et-coupures.md), si :
    - `pg_isready` échoue sur la socket ;
    - le témoin `/var/lib/amnesic-backup/last-success` de [2.5](002-05-sauvegardes-hors-de-la-maison.md) a plus de 26 h ;
    - une collation ou une base a dérivé (point 8) ;
    - le système de fichiers de PostgreSQL a moins de 20 % libres, ou une base dépasse son budget ;
    - les connexions dépassent 80 % de `max_connections`.
11. **CI** (job `v2-server` de [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)), contre le service PostgreSQL de [1.6](001-06-socle-elixir-et-ci.md) : `init-db` pour les quatre bases, deux fois (idempotence), avec les variables `PG*` vers le service et les URL écrites dans un dossier temporaire au lieu de Podman (`--secrets-dir`, nom proposé), puis `check-db.sql` ; dérive simulée par `UPDATE pg_collation SET collversion = '0'` sur une collation `ci_ai` d'essai (superutilisateur, à vérifier), que `collations-check.sql` signale puis que la procédure répare ; avec les réglages de journal du point 2, une insertion refusée par une contrainte, dont aucun extrait n'apparaît dans le journal du serveur ; `shellcheck`. Le fournisseur de locale de la CI (`--locale-provider=builtin --builtin-locale=C.UTF-8` dans `POSTGRES_INITDB_ARGS`, à vérifier, ou `libc`) suit le choix fait ici d'après E6.

## Comportements à préserver

| V1 | V2 | Écart au registre de [1.3](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Dates en UTC (connexion forcée) | Serveur, bases et rôles en UTC | — |
| Unicité sans casse ni accents (`utf8mb4_0900_ai_ci`) | `ci_ai` créée par [3.4](003-04-schema-postgresql.md) ; dérive surveillée ici | EC-25 ([D6](001-01-decisions-architecture.md)) |
| Base administrée dans phpMyAdmin, depuis Internet | `psql` sur la machine seulement, aucun port réseau | Exploitation (README) |
| Écriture validée avant la réponse | Durabilité par défaut gardée | — |

## Tests

Sur la machine, notés au README :

- `pg_lsclusters` : un cluster `online` ; `ss -ltn` ne montre aucun 5432 ; `ss -lx | grep PGSQL` montre la socket.
- `sudo -u postgres psql -f check-db.sql` sur les quatre bases : locale `C.UTF-8`, fuseau `UTC` pour chaque rôle, propriétaires, aucun `CREATE` sur `public` pour `*_app`, aucun `TRUNCATE` dans les privilèges par défaut.
- Connexions : `amnesic_app` vers `amnesic` acceptée avec son mot de passe ; vers `amnesic_preprod` refusée ; `amnesic_relay_preprod_app` vers `amnesic_relay` refusée ; un rôle sans ligne refusé par `reject`. Le `peer` de `postfix` s'essaie en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), le compte système `postfix` n'existant qu'après [8.1](008-01-installation-et-socle-sans-envoi.md).
- `init-db` rejoué : aucun changement, aucun mot de passe tiré de nouveau. `init-db --recreate amnesic_preprod`, une session `psql` restée ouverte sur la base : session coupée, base vide, secrets inchangés, connexion possible, `check-db.sql` repasse (privilèges par défaut et propriétaire de `public` reposés).
- Sonde : PostgreSQL arrêté, puis témoin vieilli (`touch -d '-27 hours'`) : chaque fois une ligne `[db] WARN` et une alerte reçue ; tout rétabli, la sonde repasse sans erreur. Après un redémarrage, `/run/amnesic` existe et `db-check.json` y est récrit.
- CI : job `v2-server` vert.

## Critères d'acceptation

- [ ] Quatre bases vides en `C.UTF-8` et UTC, huit rôles `*_owner` et `*_app`, rôle `postfix` ; `check-db.sql` passe.
- [ ] `conf.d/amnesic.conf`, `pg_hba.conf` et la règle `logrotate` versionnés et posés ; aucun port TCP ouvert par PostgreSQL.
- [ ] Les huit secrets Podman d'URL existent ; aucun mot de passe en clair hors de Podman.
- [ ] Règle d'octroi au rôle `postfix` (`GRANT` sans condition dans la migration, rôle créé avant toute migration) écrite ici et transmise à [4.10](004-10-vue-des-domaines-acceptes.md).
- [ ] Budget disque et budget mémoire écrits au README, avec leurs sources.
- [ ] Procédures ICU et de montée de version majeure écrites ; la procédure ICU jouée une fois en CI.
- [ ] `amnesic-db-check` tourne chaque heure ; deux pannes simulées ont alerté.

## Points d'attention

- Une mise à jour de sécurité de PostgreSQL par `unattended-upgrades` redémarre le cluster : l'API rend des erreurs quelques secondes, les relais réessaient, le SDK relance ([sdk/README.md](../../../sdk/README.md)). Pendant les fenêtres d'observation, le paquet est retenu ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)).
- Disque plein : PostgreSQL s'arrête, et avec lui l'API, le relais Elixir et, après [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), l'acceptation des domaines déclarés. D'où le système de fichiers à part et le seuil de 20 %.
- Si E6 retient `libc`, l'ordre de `C.UTF-8` dépend de glibc : la sonde surveille aussi `datcollversion`.
- Un seul cluster pour la production et la préproduction : une requête lourde en préproduction prend du processeur à la production. Les limites de connexions le bornent en partie ; la recette lourde se joue hors des heures de trafic ([R10](001-07-strategie-de-bascule-et-communication.md)).
- Valeurs mémoire et `max_wal_size` provisoires tant qu'E3 n'a pas été joué sur ce matériel.
