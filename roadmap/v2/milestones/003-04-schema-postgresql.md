# Étape 3.4 — Schéma PostgreSQL

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.1](003-01-projet-configuration-et-journal.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), essai E6 de [1.2](001-02-essais-de-faisabilite.md) · **Taille** : L

## Objectif

`mix ecto.migrate` crée sur une base vide en `C.UTF-8` le schéma complet de la V2 : tables de la V1 renommées ([D18](001-01-decisions-architecture.md)), table `part_contents` du contenu des pièces ([D24](001-01-decisions-architecture.md)), `dashboard_sessions` ([D22](001-01-decisions-architecture.md)) et registre des jetons du relais ([D23](001-01-decisions-architecture.md)). Les collations suivent [D6](001-01-decisions-architecture.md). Aucune date n'est fournie par la base. L'API n'expose qu'un seul format de date, `YYYY-MM-DDTHH:MM:SS.mmmZ`. Les schémas Ecto et les contextes sont prêts pour les jalons 4 et 5.

## Existant V1

- **Schéma** : [`api/sql/schema.sql`](../../../api/sql/schema.sql) (MySQL 8.4, `utf8mb4_0900_ai_ci`) et 8 migrations rejouables dans [`api/sql/migrations/`](../../../api/sql/migrations/) ; 17 tables `mailpit_*`.
- **Types** :
  - `DATETIME(6)` en UTC (`SET time_zone = '+00:00'` à chaque connexion, DAT-CNX-03) ;
  - `ENUM` (`kind`, `status`, `role`), `TINYINT(1)`, `JSON`, `MEDIUMTEXT` (16 777 215 octets) ;
  - `VARCHAR` de 998, 320, 255, 100, 64, 45 et 32.
- **Pièces** : `mailpit_parts` porte les métadonnées (`part_id`, `kind`, `file_name`, `content_type`, `content_id`, `size`, `status`, `sha256`, `stored_at`) et `storage_path`, chemin du fichier relatif au dossier de stockage. Le contenu est sur le disque ([3.5](003-05-pieces-jointes-en-postgresql.md)).
- **Contraintes** : clés étrangères toutes en `ON DELETE CASCADE`, sans aucun lien entre mails et comptes. Supprimer un compte, une organisation, une équipe ou une liste ne supprime jamais de mail. Le nom de contrainte `uq_organization_prefix` est lu par le code (DAT-CNX-04).
- **Comparaisons** (collation `ai_ci`, sans casse ni accents) :
  - `mailpit_id` unique sans casse (MSG-21, DAT-PART-01) ;
  - destinataires : `café@x` et `cafe@x` d'un même mail forment un doublon ignoré, et un jeton de `cafe@x` voit `café@x` (DAT-VIS-04) ;
  - noms d'équipe uniques sans casse ni accents (`dev` contre `Dév`, testé) ; implicitement aussi les organisations, les listes et `username` ;
  - motifs comparés en binaire (`COLLATE utf8mb4_bin`).
- **Horloges** : la base date `received_at`, `completed_at`, `stored_at`, `last_used_at`, la recharge des seaux, les tentatives et les blocages, les `created_at` (`CURRENT_TIMESTAMP(6)`). PHP date les pings, `since`, la rétention et `.maintenance` (inventaire 04, section 5).
- **Formats exposés** : dates `…T…:…:….mmmZ`, exactement trois décimales, exigées par le SDK ([`api/README.md`](../../../api/README.md)). `headers` vaut `NULL` si absent et `{}` si vide (DAT-MSG-07). `payload` garde le JSON reçu sans `Text`, `HTML` ni `Headers` (DAT-MSG-08).
- **Tests** : 9 fichiers de [`api/tests/Integration/`](../../../api/tests/Integration/), sur une vraie base MySQL ([`DatabaseTestCase`](../../../api/tests/Support/DatabaseTestCase.php), `TRUNCATE` entre les tests).

## Travail à réaliser

1. **Base.** Exiger `C.UTF-8` : les bases `amnesic` et `amnesic_preprod` sont créées ainsi en [2.4](002-04-serveur-postgresql.md), avec `ALTER DATABASE … SET timezone TO 'UTC'` en garde-fou. Le Repo passe en plus `parameters: [timezone: "UTC"]` à chaque connexion.
2. **Collations ([D6](001-01-decisions-architecture.md)).** Première migration : `CREATE COLLATION ci_ai (provider = icu, locale = 'und-u-ks-level1', deterministic = false)`. Elle ne s'applique qu'à quatre colonnes : `users.username`, `organizations.name`, `teams.name` et `lists.name`. Toutes les autres colonnes de texte comparées ou indexées sont déclarées `COLLATE "C"` explicitement, pour ne pas dépendre de la locale de la base : ID public, adresses, motifs, préfixes, domaines, empreintes, `ip_key`. Si l'essai E6 retient l'alternative, on ne crée pas `ci_ai` : on ajoute à ces quatre tables une colonne `name_key text COLLATE "C"`, calculée par `Amnesic.Text.name_key/1` (NFD sans diacritiques, puis `:string.casefold/1`), avec un index unique ordinaire.
3. **Tables** (une migration par groupe, réversible) :

   | V1 | V2 | Changements |
   |---|---|---|
   | `mailpit_messages` | `messages` | `mailpit_id` → `public_id` ; `mailpit_label` → `relay_label` ; `received_at` daté par l'application ; `payload` et `source_ip` gardés ([D12](001-01-decisions-architecture.md)) |
   | `mailpit_parts` | `parts` | `kind` et `status` en `text` + `CHECK` ; colonne `storage_path` supprimée : le contenu est dans `part_contents` |
   | (nouveau) | `part_contents` | `id bigint` clé primaire **et** clé étrangère vers `parts (id)` en `ON DELETE CASCADE` (une ligne par pièce `stored`) ; `data bytea NOT NULL`. Table séparée de `parts` pour que les listes et le détail d'un mail ne lisent jamais le contenu. `ALTER TABLE part_contents ALTER COLUMN data SET STORAGE …` selon E3 ([3.5](003-05-pieces-jointes-en-postgresql.md), point 5). Nom proposé |
   | `mailpit_message_recipients` | `message_recipients` | `address` en `C` |
   | `mailpit_users` | `users` | `username` en `ci_ai` |
   | `mailpit_organizations`, `_organization_domains`, `_organization_members` | `organizations`, `organization_domains`, `organization_members` | `name` en `ci_ai` |
   | `mailpit_teams`, `_team_members`, `_lists`, `_list_addresses`, `_list_subscribers` | `teams`, `team_members`, `lists`, `list_addresses`, `list_subscribers` | `teams.name` et `lists.name` en `ci_ai` ; `prefix` et `address` en `C` |
   | `mailpit_login_attempts`, `_login_blocks` | `login_attempts`, `login_blocks` | — |
   | `mailpit_tokens`, `_token_refill` | `tokens`, `token_refill` | seaux en base ([D15](001-01-decisions-architecture.md)) |
   | `mailpit_health_pings` | `health_pings` | — |
   | (nouveau) | `dashboard_sessions` | `token_hash` (SHA-256 du jeton du cookie, unique), `user_id` → `users` en cascade et indexé, `credentials_hash`, `created_at`, `last_seen_at` ([D22](001-01-decisions-architecture.md)). La colonne `one_time` (`jsonb`) n'est pas créée ici : la migration de [005-02](005-02-sessions-csrf-et-flash.md), qui en est propriétaire, l'ajoute |
   | (nouveau) | `relay_tokens` | registre des jetons configurés ([D23](001-01-decisions-architecture.md)), alimenté au démarrage depuis `API_RELAY_TOKENS` ([3.1](003-01-projet-configuration-et-journal.md), [004-01](004-01-authentification-du-relais.md)) : `label` unique ; `token_hash`, SHA-256 du jeton tel qu'accepté par 3.1 (espaces retirés), en hexadécimal minuscule, soit la sortie de `printf %s "$JETON" \| sha256sum` ; `token_hint`, ses 4 premiers caractères, comme la ligne de démarrage du relais ([007-01](007-01-application-configuration-et-deploiement.md)) ; `configured_at` ; `last_used_at` (au plus une écriture par minute) ; `removed_at`, nul tant que le libellé est configuré : les jetons actifs sont ceux de `removed_at IS NULL`. Jamais le jeton entier. La comparaison se fait en mémoire ([004-01](004-01-authentification-du-relais.md)) |

   Les noms `public_id`, `relay_label` et `part_contents` sont proposés ici. La correspondance complète V1 → V2 est la donnée d'entrée de [006-02](006-02-reprise-des-donnees.md). La vue `postfix_accepted_domains`, lue par Postfix, n'est pas créée ici : c'est la migration de [004-10](004-10-vue-des-domaines-acceptes.md).
4. **Types.**
   - Entiers `UNSIGNED` → `bigint` ou `integer` ; clés en `bigint` identité.
   - `DATETIME(6)` → `timestamptz`, `:utc_datetime_usec` côté Ecto.
   - `ENUM` → `text` + `CHECK` + `Ecto.Enum`.
   - `TINYINT(1)` → `boolean`.
   - `JSON` → `jsonb`. Dans les migrations, écrire `:jsonb` explicitement : `{:array, :map}` créerait `jsonb[]`.
   - `VARCHAR(n)` → `varchar(n)`, compté en points de code comme `mb_substr` ([3.3](003-03-objets-valeur-et-parseurs.md)).
   - `MEDIUMTEXT` → `text` ; la coupe à 16 777 215 octets reste applicative ([004-02](004-02-validation-et-limites-de-taille.md)).
   - `CHAR(64)` → `text COLLATE "C"` + `CHECK (… ~ '^[0-9a-f]{64}$')`.
   - Pas d'`updated_at` : `timestamps(inserted_at: :created_at, updated_at: false, type: :utc_datetime_usec, autogenerate: {Amnesic.Clock, :now, []})` dans les schémas là où la V1 a `created_at`. Sans `autogenerate`, Ecto daterait l'insertion par `DateTime.utc_now/0`, hors de l'horloge injectable du point 6.
5. **Index et contraintes.** Recréer tous les index et contraintes d'unicité de [`schema.sql`](../../../api/sql/schema.sql), avec des noms explicites sans `mailpit`, et reprendre ceux que le code lit (`uq_organization_prefix`…) pour `unique_constraint/3`. Toutes les clés étrangères sont en `ON DELETE CASCADE` selon le graphe V1, plus `dashboard_sessions.user_id` et `part_contents.id`. Aucune ne part de `messages`, `parts`, `part_contents` ou `message_recipients` vers les comptes.
6. **Horloge.** Module `Amnesic.Clock` (`now/0`, UTC, tronqué à la µs) injectable : implémentation système en production, horloge figée ou avancée à la main dans les tests, sur le modèle de [`FakeWaitClock`](../../../api/tests/Support/FakeWaitClock.php). Aucune colonne n'a de `DEFAULT now()` ni de `CURRENT_TIMESTAMP` : en PostgreSQL, `now()` donne le début de la transaction, et une colonne `timestamp` avec un tel défaut stocke l'heure locale de la session. Toute date écrite vient de `Amnesic.Clock`.
7. **Formats de date.**
   - `Amnesic.Time.api/1` : seul formateur des réponses JSON, `YYYY-MM-DDTHH:MM:SS.mmmZ`, qui **tronque** les µs à la ms sans jamais arrondir. `DateTime.to_iso8601/1` n'écrit pas toujours trois décimales et ne doit pas être utilisé.
   - `Amnesic.Time.local/2` pour l'affichage dans `API_TIMEZONE`, avec la base de fuseaux `tz` (ou `tzdata` sans mise à jour automatique, décision à écrire ici) déclarée comme `time_zone_database`.
8. **Octets NUL.** PostgreSQL refuse `0x00` dans `text` et `\u0000` dans `jsonb` (`bytea` les accepte). Le schéma n'ajoute rien, mais un test fixe l'erreur obtenue, pour que [004-02](004-02-validation-et-limites-de-taille.md) nettoie avant l'écriture, et que `check-v1` de [006-02](006-02-reprise-des-donnees.md) contrôle avant l'import.
9. **Schémas Ecto et contextes.**
   - `Amnesic.Messages` : messages, pièces (métadonnées seulement), destinataires. Le schéma `Amnesic.Messages.Part` n'a aucun champ de contenu ; `Amnesic.Messages.PartContent` n'est utilisé que par `Amnesic.PartStore` ([3.5](003-05-pieces-jointes-en-postgresql.md)).
   - `Amnesic.Accounts` : comptes, sessions, tentatives, blocages.
   - `Amnesic.Organizations` : organisations, domaines, membres, équipes, listes, adresses, abonnés.
   - `Amnesic.Tokens` : jetons, recharge.
   - `Amnesic.Health` : pings.
   - `Amnesic.Relay` : registre des jetons du relais.

   Ici, seulement les schémas, les changesets (longueurs, `Ecto.Enum`, `unique_constraint`) et les fonctions d'écriture élémentaires. Elles servent aux aides de test (`test/support/`) des étapes 3.5, 3.6 et 3.8, puis à la tâche `mix contract.seed` de l'adaptateur Phoenix de [001-04](001-04-suite-de-contrat-executable.md), écrite en [004-11](004-11-compatibilite-sdk-et-parite.md). Les requêtes métier (upsert, périmètre, seaux) viennent avec leurs routes aux jalons 4 et 5.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre |
|---|---|---|
| Unicité des noms d'équipe sans casse ni accents (`dev` = `Dév`), aussi pour organisations, listes, identifiants | `ci_ai` ou `name_key` | Les classes d'équivalence ICU niveau 1 et `utf8mb4_0900_ai_ci` ne sont pas identiques : doublons détectés par `check-v1` de [006-02](006-02-reprise-des-donnees.md), avec la règle retenue par E6 ; paires en désaccord après E6 : EC-25 |
| Renommage « inchangé » si le nom est strictement identique | Comparaison faite en Elixir (`==`), car `=` SQL sur `ci_ai` est insensible | — |
| ID public unique sans casse (MSG-21) | Comparé exactement | EC-06 ([D6](001-01-decisions-architecture.md)) |
| Destinataires `café`/`cafe` confondus (DAT-VIS-04) | Adresses en minuscules, comparées exactement | EC-05 ([D6](001-01-decisions-architecture.md)) |
| Motifs comparés en binaire | Colonnes en `C` | — |
| Tri alphabétique `ai_ci` dans le Dashboard | `ORDER BY … COLLATE` ICU explicite (`und-x-icu`, à vérifier contre les ordres testés en V1) | Si un ordre diffère : EC-25 |
| Toutes les cascades ; aucune ne supprime de mail | Identique ; le contenu suit sa pièce | — |
| `storage_path` et fichier par pièce | Contenu en `bytea` dans `part_contents` ([D24](001-01-decisions-architecture.md)) | Exploitation (README) ; aucun écart de contrat |
| `headers` `NULL` contre `{}` | Colonne nullable, `{}` conservé | — |
| Dates à trois décimales, `Z` | `Amnesic.Time.api/1` | — |
| `received_at` et autres dates par l'horloge MySQL | Horloge de l'application | EC-11 |
| Ordre physique des colonnes | Hors contrat | — |

## Tests

- **Infrastructure** ([001-06](001-06-socle-elixir-et-ci.md)) : la plupart des tests passent par le bac à sable Ecto. Les tests de contraintes, de cascades et de concurrence sont en `async: false`, avec `TRUNCATE … RESTART IDENTITY CASCADE` entre les tests, comme `DatabaseTestCase`.
- **Migrations** : `ecto.migrate`, `ecto.rollback --all`, puis `ecto.migrate` sur une base neuve en CI (PostgreSQL 17, `C.UTF-8`).
- **Schéma par introspection** (`information_schema`, `pg_constraint`, `pg_attribute`) :
  - aucune colonne de type `timestamp%` n'a de défaut ;
  - exactement quatre colonnes utilisent `ci_ai`, ou aucune si `name_key` est retenu ;
  - toutes les clés étrangères sont en `CASCADE` ;
  - aucune clé étrangère ne relie les tables de mails aux comptes ;
  - aucune table `mailpit_*` n'existe, ni les tables disparues de la V1 (`admins`, `user_addresses`, `token_addresses`) ; `parts` n'a pas de colonne `storage_path` ;
  - `part_contents` a exactement `id` et `data`, `id` est à la fois clé primaire et clé étrangère vers `parts`, et `attstorage` de `data` est celui retenu par E3 ;
  - `relay_tokens` a exactement les colonnes du point 3, et un `token_hash` en majuscules est refusé par le `CHECK`.
- **Collations** :
  - `ALICE` = `alice` ; `dev` = `Dév` (refus d'unicité) ;
  - `café@x` ≠ `cafe@x` dans `message_recipients` ;
  - `AbC` ≠ `abc` pour `public_id` ;
  - `LIKE` sur une colonne `ci_ai` → erreur PostgreSQL attendue, test qui documente le piège ;
  - les 40 paires d'E6 ([001-02](001-02-essais-de-faisabilite.md)) sont rejouées avec le verdict V2 attendu, et le tri `ORDER BY … COLLATE` est comparé aux ordres testés en V1 ; les paires et ordres en désaccord avec MySQL sont ceux d'EC-25 ;
  - le test de propriété de [3.3](003-03-objets-valeur-et-parseurs.md) est rejoué sur `list_addresses.address` et `message_recipients.address`.
- **Requêtes** : un contrôle CI (`grep` sur `like`, `ilike`, `~`, `similar to` dans `lib/`, avec une liste d'autorisations par colonne) refuse toute recherche par motif sur `username` ou `name`.
- **Cascades portées** : `fk_tokens_created_by` en cascade (test V1 par `information_schema`). Supprimer un compte, une organisation, une équipe ou une liste laisse le nombre de mails inchangé. Supprimer un mail supprime ses pièces et leurs contenus.
- **Dates** :
  - `Amnesic.Time.api/1` sur `.000`, `.999999` (→ `.999`) et une précision `{0, 0}` ;
  - une écriture avec `TimeZone=Europe/Paris` forcé sur la session relit le même instant UTC ;
  - fuseau inconnu refusé au démarrage ([3.1](003-01-projet-configuration-et-journal.md)).
- **NUL** : l'insertion de `"a\0b"` dans `text` et de `{"a":"\u0000"}` dans `jsonb` échoue avec l'erreur attendue ; `<<0>>` dans `part_contents.data` passe.

## Critères d'acceptation

- [ ] Migrations aller-retour vertes en CI sur PostgreSQL 17 en `C.UTF-8`.
- [ ] Tests d'introspection verts : aucun défaut d'horodatage, collations comme D6, cascades comme la V1, `part_contents` comme au point 3.
- [ ] Le contrôle « aucun `LIKE` ni regex sur `ci_ai` » tourne en CI.
- [ ] La table de correspondance des tables et colonnes V1 → V2 est publiée dans `v2/api` pour [006-02](006-02-reprise-des-donnees.md), avec `storage_path` marqué « remplacé par le contenu de `part_contents` ».
- [ ] Les entrées EC-05, EC-06, EC-11 et EC-25 du registre de [001-03](001-03-specification-du-contrat-v1.md) renvoient aux tests de cette étape.
- [ ] Un test d'introspection fixe la forme de `relay_tokens` (colonnes, `CHECK` de `token_hash`), sur laquelle s'appuient [004-01](004-01-authentification-du-relais.md), [004-11](004-11-compatibilite-sdk-et-parite.md), [006-05](006-05-bascule-de-production.md) et [006-07](006-07-retrait-d-ovh.md).

## Points d'attention

- PostgreSQL 17 (Debian 13) refuse `LIKE` sur une collation non déterministe ; PostgreSQL 18 l'accepte. Ne pas s'appuyer sur ce changement.
- Une montée de version d'ICU peut changer l'égalité de niveau 1 : la procédure `ALTER COLLATION ci_ai REFRESH VERSION` + `REINDEX` est écrite en [2.4](002-04-serveur-postgresql.md). Une base créée avec une locale ICU par défaut ferait hériter toutes les colonnes : on garde `C.UTF-8`.
- `ON CONFLICT DO UPDATE … WHERE` ne renvoie aucune ligne quand la condition est fausse, et `SELECT … FOR UPDATE` ne verrouille pas une ligne absente : l'algorithme d'enregistrement est l'affaire de [004-03](004-03-enregistrement-idempotent.md), pas du schéma.
- Les séquences d'identité devront être recalées (`setval`) après la reprise (`fix-sequences.sql` de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), [006-02](006-02-reprise-des-donnees.md)). Sinon `prune`, qui suit l'ordre d'arrivée `messages.id`, supprimerait les mauvais mails. `part_contents.id` n'a pas de séquence : il reprend `parts.id`.
- `jsonb` ne garde ni l'ordre des clés ni les clés en double de `headers` et `payload` : c'est hors contrat ([D3](001-01-decisions-architecture.md), EC-02).
- Aucune colonne d'enveloppe n'est créée ici : l'enveloppe SMTP reste dans la file du relais Elixir ([007-03](007-03-file-d-attente-postgresql.md)) et n'est jamais envoyée à l'API ([D12](001-01-decisions-architecture.md), [007-06](007-06-worker-et-client-api.md)).
