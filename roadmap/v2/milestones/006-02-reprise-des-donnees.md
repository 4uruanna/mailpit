# Étape 6.2 — Reprise des données

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.1](006-01-preparation-de-la-v1.md), [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.5 — Pièces jointes en PostgreSQL](003-05-pieces-jointes-en-postgresql.md), [3.7 — Commandes de release](003-07-commandes-de-release.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), [3.10](003-10-deploiement-et-instance-de-production.md), [4.6](004-06-jetons-et-portee.md), [5.4](005-04-connexion-inscription-et-mots-de-passe.md), essais E3, E5 et E6 de [1.2](001-02-essais-de-faisabilite.md) · **Taille** : L

## Objectif

Trois commandes de release transforment un export de [6.1](006-01-preparation-de-la-v1.md) en base PostgreSQL prête à servir ([D5](001-01-decisions-architecture.md)) : `check-v1` contrôle l'export et produit un rapport ; `import-v1` importe, contenu des pièces compris, rangé en `bytea` ([D24](001-01-decisions-architecture.md)) ; `verify-v1` compare.

Les identifiants sont conservés. Les jetons `mpt_…` et les mots de passe restent valides. Les mails et leurs pièces sont identiques, au SHA-256 près, après la rétention. La reprise est répétable. Sa durée et la place qu'elle prend sur la machine, mesurées en préproduction sur un export réel, tiennent dans le gel annoncé et sur le disque. Le mode de reprise des mails est choisi et écrit ici.

## Existant V1

- **Base** : MySQL 8.4 en `utf8mb4_0900_ai_ci`, 17 tables `mailpit_*` ([`schema.sql`](../../../api/sql/schema.sql)). Les 8 migrations ont été appliquées à la main : le manifeste de 6.1 en donne la signature.
- **Mails** : `mailpit_messages` (`mailpit_id`, `created_at` = le `Created` de Mailpit, `received_at`, `completed_at`, `truncated`, `payload`, `headers`, `source_ip`, `mailpit_label`) ; `mailpit_parts` (`pending`, `stored` ou `too_large`, avec `storage_path`, `size` et `sha256`) ; destinataires normalisés. Les fichiers sont dans `var/messages/<mailpit_id>/part-<PartID>` chez OVH.
- **Comptes** : bcrypt `$2y$`, coût 12, réhaché à la connexion si besoin (DAT-USR-04, DAT-USR-05). **Sessions** : fichiers PHP (DAT-USR-07), non exportables.
- **Organisations** : 20 domaines au plus (DAT-ORG-02). Recouvrement des préfixes d'équipe contrôlé en PHP seulement (DAT-TEAM-01). Adresses de liste en clé primaire `ai_ci` (DAT-LIST-02).
- **Jetons** : SHA-256 en hexadécimal, indice de 12 caractères, `rate_remaining` (DAT-TOK-01 à DAT-TOK-04). **Blocages** : `mailpit_login_blocks` ; `blocked_until` NULL veut dire adresse bannie sans limite de durée.
- **Rétention** : par âge sur `created_at` (DAT-RET-01), par nombre sur l'ordre des `id` (DAT-RET-02) ; 7 jours et 4096 mails par défaut ([README](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus)).
- **Pièges connus** : octets NUL acceptés par MySQL et refusés par PostgreSQL ([3.4](003-04-schema-postgresql.md)) ; classes d'équivalence `ai_ci` et ICU différentes (E6) ; anciens motifs à plusieurs jokers (PAT-07) ; adresses comparées sans accents (DAT-VIS-04).
- **Cible** (déjà en place) :
  - tables renommées et table de correspondance publiée dans `v2/api` ([3.4](003-04-schema-postgresql.md)), où `storage_path` est remplacé par le contenu de `part_contents` ;
  - contenu des pièces en `bytea` dans `part_contents`, écrit et lu par le seul module `Amnesic.PartStore` ([3.5](003-05-pieces-jointes-en-postgresql.md)), sous la forme retenue par E3 (une ligne par pièce, ou blocs de 1 Mio) ;
  - `fix-sequences.sql` ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ; rôles `amnesic_owner`, `amnesic_app` et leurs équivalents `amnesic_preprod_*` ([2.4](002-04-serveur-postgresql.md)) ;
  - instance `amnesic-api` installée, base `amnesic` migrée, unité arrêtée ([3.10](003-10-deploiement-et-instance-de-production.md)).

## Travail à réaliser

1. **Modules et commandes.**
   - `Amnesic.V1.Mapping` (la table de 3.4, sous forme de code) ; `Amnesic.V1.Reader` (lecture des `.jsonl` en flux, vérification des comptages et SHA-256 du manifeste, arrêt au premier écart) ; `Amnesic.V1.Check`, `Amnesic.V1.Import`, `Amnesic.V1.Verify`.
   - `check-v1 <dossier>`, `import-v1 <dossier> [--mails=copie|rejeu|aucun] [--reset]` et `verify-v1 <dossier>` s'ajoutent à `Amnesic.Release` ([3.7](003-07-commandes-de-release.md)).
   - Lancement par la commande `podman run` complète de [3.10](003-10-deploiement-et-instance-de-production.md) (point 3), telle quelle : fichier d'environnement et tous les secrets de l'instance visée, `DATABASE_URL` du rôle `*_owner`, `/run/postgresql` monté. S'y ajoute le dossier d'export, monté en lecture seule ; la commande voulue remplace `/app/bin/migrate`. L'unité de l'instance visée est arrêtée.
   - `import-v1` rejoue d'abord les contrôles **B** du point 3 sur l'export reçu (sauf les hachés, coûteux) et s'arrête au premier. Il refuse une base qui contient déjà un mail ou un compte. `--reset` vide les tables et suit la liste blanche de `mix contract.seed` ([4.1](004-01-authentification-du-relais.md)) : `amnesic_contract` (CI et poste) et `amnesic_preprod`, jamais `amnesic`.
2. **Zone de transit.** Chargement brut des `.jsonl` dans un schéma `v1_staging`, par `COPY … FROM STDIN` (à vérifier avec Postgrex dans une commande de release ; sinon `INSERT` par paquets de 1000). Les contrôles deviennent des requêtes SQL. Le schéma est recréé à chaque lancement. Chaque commande qui le charge le supprime à la fin, même en cas d'erreur : `check-v1`, lancé sans import, ne laisse donc aucune donnée de production dans la base (R1).
3. **Contrôles (`check-v1`).** Rapport `rapport-check.md`. Code de sortie 1 s'il y a au moins un bloquant (**B**). Les points signalés (**S**) sont acceptés nommément au go/no-go de [6.4](006-04-recette-de-preproduction.md).

   | Contrôle | Gravité | Traitement |
   |---|---|---|
   | Signature : les 8 migrations V1 appliquées | B | Appliquer la migration manquante dans phpMyAdmin |
   | Manifeste : comptages, SHA-256 ; `gel: true` pour l'import final | B | Refaire l'export, en `read-only` ou `closed` pour le final |
   | UTF-8 invalide (`:b64`), JSON invalide, date hors plage | B | Correction en V1 |
   | Octets NUL dans un texte ou un JSON | S | `Amnesic.Text.strip_nul/1` ([3.3](003-03-objets-valeur-et-parseurs.md)), compté |
   | Orphelins de clé étrangère | B en import final, S en répétition | En répétition, les enfants d'un mail absent sont écartés |
   | Doublons selon la règle d'unicité retenue par E6 (collation `ci_ai`, ou `Amnesic.Text.name_key/1` en repli) : `users.username`, `organizations.name`, `teams.name` par organisation, `lists.name` par équipe ([D6](001-01-decisions-architecture.md)) | B | Renommage en V1 par le propriétaire, prévenu |
   | Adresse de liste ou motif refusé par `Amnesic.Mail.Address` ou `AddressPattern` | B | Correction en V1 |
   | Domaine d'organisation refusé par `Amnesic.Mail.Domain.parse/1` ([3.3](003-03-objets-valeur-et-parseurs.md)) ou par la contrainte `organization_domains_domain_form` de [4.10](004-10-vue-des-domaines-acceptes.md) (regex de `Domain.php`, 253 octets au plus, ASCII en minuscules) | B | Correction en V1 : sinon l'import échoue sur la contrainte |
   | Adresses égales en `ai_ci` mais distinctes en V2 (`cafe` / `café`), listes qui comptaient sur cette confusion ([5.3](005-03-droits-et-perimetre.md)) | S | Liste remise à la communication |
   | Motifs à plusieurs jokers (PAT-07) | S | Importés tels quels, compris par 3.3 |
   | Préfixes qui se recouvrent ([5.7](005-07-equipes-listes-et-abonnements.md)), plus de 20 domaines, plus de 255 adresses par liste | S | Importés, signalés aux administrateurs |
   | Membre d'équipe hors de l'organisation ([5.3](005-03-droits-et-perimetre.md)) ; mail sans corps (ni texte ni HTML) | S | Compté ; importé |
   | Haché différent de `^\$2y\$\d{2}\$[./A-Za-z0-9]{53}$` | S | Compte importé, connexion impossible : mot de passe provisoire donné après la bascule par un super administrateur ([5.11](005-11-utilisateurs-et-bannissements.md)), ou `create-admin` pour un super administrateur ([3.7](003-07-commandes-de-release.md)) ; propriétaire prévenu |
   | Coût différent de 12 | S | Réhaché à la connexion |
   | Hachés réels ([D17](001-01-decisions-architecture.md)) : chaque haché conforme, réécrit en `$2b$`, passe `Amnesic.Accounts.Password.verify/2` avec un mot de passe faux (`false`, sans exception) ; sur l'export de la répétition de [6.4](006-04-recette-de-preproduction.md), le compte témoin créé en V1 avant l'export, comme pour E5, passe avec son vrai mot de passe, lu sur l'entrée standard | B | D17 à reprendre avant tout go : critère « hachés `$2y$` réels vérifiés » de [1.7](001-07-strategie-de-bascule-et-communication.md) |
   | Formats : ID Mailpit, PartID, `token_hash` (64 hexadécimaux), indice ; longueur au-delà d'un `varchar(n)` V2, en points de code | B | Correction en V1 |
   | Pièce `stored` sans fichier dans le miroir, ou taille ou SHA-256 différents | S | Pièce importée en `pending`, mail incomplet, ID listé pour le rejeu ciblé (point 6 du J0 de [6.5](006-05-bascule-de-production.md)) |
   | `completed_at` incohérent avec l'état des pièces | S | Recalculé |

4. **Import des lignes (`import-v1`)**, dans une seule transaction avec le contenu des pièces (point 5) :
   - ordre : `users`, `organizations`, `organization_domains`, `organization_members`, `teams`, `team_members`, `lists`, `list_addresses`, `list_subscribers`, `tokens`, `login_blocks`, `messages`, `message_recipients`, `parts`, puis `part_contents` ;
   - identifiants conservés : `OVERRIDING SYSTEM VALUE` si les colonnes sont `GENERATED ALWAYS` (à vérifier sur les migrations de 3.4) ;
   - rétention appliquée avec les valeurs du manifeste (0 = sans limite, comme en V1), qui doivent être égales à `API_MAX_AGE_DAYS` et `API_MAX_MESSAGES` de l'instance visée, sinon arrêt. Une seule **date de coupure** sert à `import-v1` et à `verify-v1` : la date de l'export, lue dans le manifeste, jamais l'heure du lancement. On garde les mails dont `created_at` ≥ date de coupure − `max_age_days`, puis les `max_messages` plus récents par `id`, avec leurs enfants. Un mail qui atteint 7 jours entre l'export et la vérification ne crée ainsi aucun écart ; la maintenance le supprimera. Le premier passage de maintenance n'a alors presque rien à supprimer (MNT-09 évité) ;
   - conversions de [3.4](003-04-schema-postgresql.md) : `DATETIME(6)` → `timestamptz` UTC, `JSON` → `jsonb` après `strip_nul`, `TINYINT(1)` → `boolean` ; colonne V1 `storage_path` abandonnée ;
   - hachés copiés tels quels en `$2y$`. `Amnesic.Accounts.Password.verify/2` les réécrit avant vérification et les réhache en `$2b$` à la connexion ([5.4](005-04-connexion-inscription-et-mots-de-passe.md), [D17](001-01-decisions-architecture.md)). Le retour arrière en est plus simple ;
   - jetons : `token_hash`, indice, nom, créateur et `last_used_at` copiés ; `rate_remaining` à NULL ; `token_refill` vide, donc seaux pleins ([4.7](004-07-limite-de-requetes.md)) ;
   - **non repris** : sessions ([D22](001-01-decisions-architecture.md)), donc tout le monde se reconnecte ; `login_attempts`, `health_pings`, `token_refill` ; blocages échus à la date de coupure (les bannissements et les blocages en cours sont gardés) ;
   - destinataires copiés tels quels, puis comparés à ceux que [4.3](004-03-enregistrement-idempotent.md) calcule depuis le JSON du mail (normalisation de [3.3](003-03-objets-valeur-et-parseurs.md)) ; chaque différence est comptée (S) ;
   - après la transaction : `fix-sequences.sql` ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ; `Amnesic.Tokens.delete_where_creator_lost_access/1` pour chaque compte ([4.6](004-06-jetons-et-portee.md)), nombre rapporté (0 attendu) ; `ANALYZE`.
5. **Pièces en base** (`--mails=copie`), dans la transaction du point 4 :
   - pour chaque pièce `stored` d'un mail gardé, le fichier `<dossier>/messages/<mailpit_id>/part-<PartID>` du miroir de 6.1 est passé en flux (`File.stream!/2`) à `Amnesic.PartStore.import_content/4` (nom proposé, point 9 de [3.5](003-05-pieces-jointes-en-postgresql.md)), avec les colonnes `size` et `sha256` exportées. La fonction calcule taille et SHA-256 au passage et, s'ils sont égaux, écrit `part_contents` et passe la pièce à `stored` dans la transaction d'`import-v1`, sans en ouvrir une ; `stored_at` vient de l'export. Une pièce à la fois en mémoire. `put/5` n'est pas utilisé : il ouvre sa propre transaction et date `stored_at` par l'horloge ;
   - fichier absent, taille ou SHA-256 différents : la pièce est importée en `pending`, sans contenu (point S du tableau) ;
   - un fichier du miroir qu'aucune pièce gardée ne cite (`.upload-…`, mail écarté par la rétention) est ignoré et compté ;
   - une seule transaction pour tout : un import interrompu n'écrit rien, et la base `amnesic`, restée vide, accepte un nouvel essai sans `--reset`. Durée, pic de mémoire de la BEAM et de PostgreSQL et volume de WAL sont mesurés au point 8 (mêmes grandeurs que l'essai E3).
6. **Choix des mails, écrit** :

   | Voie | Ce qui est gardé | Coût | Usage |
   |---|---|---|---|
   | **A — copie** (retenue) | Suppressions faites en V1 (DAT-DEL), `received_at`, `completed_at`, `truncated`, `relay_label`, `source_ip`, contenu des pièces au SHA-256 près | Miroir de 6.1 ; pendant la reprise, la machine porte le miroir, les pièces en base et le WAL de la transaction | Voie normale |
   | **B — rejeu** depuis Mailpit | ID et `Created` (Mailpit). Les mails supprimés réapparaissent ; `received_at` = heure du rejeu | Le relais traite les plus anciens d'abord : les nouveaux mails attendent derrière jusqu'à 4096 mails | `--mails=rejeu` : lignes sans mails, puis `replay.php --since <maintenant − 7 j>` ([6.1](006-01-preparation-de-la-v1.md)) une fois le relais passé sur Phoenix |
   | **C — aucun** | Rien des 7 derniers jours | Annonce spécifique | Dernier recours, décidé au go/no-go |

7. **Vérification (`verify-v1`)** :
   - par table, comptage V2 = comptage de l'export, moins les filtres documentés (rétention et blocages échus à la date de coupure du point 4, enfants écartés) ;
   - sommes `md5(string_agg(… ORDER BY id))` sur les colonnes clés (`id`, `public_id`, `created_at` à la ms, `token_hash`, `password_hash`), calculées côté transit et côté tables finales ;
   - pour chaque pièce `stored`, SHA-256 recalculé dans PostgreSQL (`encode(sha256(…), 'hex')` sur le contenu de `part_contents`, réassemblé dans l'ordre si E3 a retenu les blocs) égal à `parts.sha256` ;
   - `verify-v1 --http`, joué une fois l'unité démarrée (point 5 du J0 de [6.5](006-05-bascule-de-production.md)) : 20 mails tirés au hasard parmi ceux de moins de 6 jours, que la maintenance de Phoenix, déjà en marche, ne supprime pas, et sans pièce importée en `pending` ; la réponse de `GET /v1/messages/{id}` comparée aux colonnes de l'export, `parts` comprises (`part_id`, `kind`, `file_name`, `content_type`, `content_id`, `size`, `status`). Aucune route `/v1` ne sert le contenu d'une pièce ([3.5](003-05-pieces-jointes-en-postgresql.md), [4.8](004-08-routes-developpeurs.md)) : il est prouvé par la puce précédente, et une pièce est téléchargée depuis le Dashboard en [6.4](006-04-recette-de-preproduction.md) et au point 5 du J0 de 6.5 ;
   - il est lancé comme au point 1, dossier d'export monté, mais par `podman run --rm --network mailpit --add-host api.mondomaine.fr:host-gateway` (repli : IP locale fixe de la machine, comme à J-1 en 6.5). Sur le réseau Podman par défaut, absent de `API_RELAY_ALLOWED_IPS` (`10.89.25.0/24`), le jeton recevrait `403` ([4.6](004-06-jetons-et-portee.md)) ; sans `--add-host`, `api.mondomaine.fr` mène encore à OVH, qui sert les `GET` en `read-only`. Jeton : `contrat`, passé par `--env CONTRACT_RELAY_TOKEN` (nom seul, valeur prise dans l'environnement). Le rapport note l'empreinte SHA-256 du certificat présenté, qui doit être celle de `/etc/letsencrypt/live/api.mondomaine.fr/cert.pem` ([3.9](003-09-release-proxy-tls-et-preproduction.md)) : sinon, le contrôle est nul ;
   - rapport `rapport-reprise.md` : date de coupure, durée de chaque phase, comptages, place prise, liste des points S. Il est joint au journal de bascule (R11).
8. **Mesure en préproduction**, sur un export réel de production (R1 : accès restreint, purge après [6.4](006-04-recette-de-preproduction.md)) :
   - l'unité `amnesic-api-preprod` reçoit, le temps de la mesure, `API_MAX_AGE_DAYS` et `API_MAX_MESSAGES` égaux au manifeste, sinon `import-v1` s'arrête ; elle revient ensuite à `API_MAX_MESSAGES=512` ([3.9](003-09-release-proxy-tls-et-preproduction.md)). La base `amnesic_preprod` est amorcée : l'import s'y fait avec `--reset` ;
   - on chronomètre le delta `lftp`, puis `check-v1`, `import-v1`, `verify-v1` et le premier passage de maintenance ([3.6](003-06-retention-et-maintenance.md)) ; ces durées ne sont qu'une partie du gel, défini en [6.5](006-05-bascule-de-production.md) (point 4) et mesuré en entier en [6.4](006-04-recette-de-preproduction.md) ;
   - on mesure la place : export et miroir (`du -sh`), `pg_database_size('amnesic_preprod')` avant et après, WAL écrit (`pg_wal_lsn_diff` entre deux `pg_current_wal_lsn()`), et l'espace libre qui reste sur la machine ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)).
9. **Trois passages de `check-v1` avant le go**, chacun sur un export frais, route d'export ouverte le temps de l'extraction ([6.1](006-01-preparation-de-la-v1.md)), export effacé après le contrôle (R1) :
   - dès que `check-v1` existe, puis à J-14 : les seules tables de configuration (`pull-v1 tables --tables=config`), qui portent les doublons de noms à faire corriger. `check-v1` ne joue alors que les contrôles de ces tables ; `import-v1` refuse un tel export ;
   - à J-2 : l'export complet.

   Les points B sont corrigés en V1 par leurs propriétaires avant le go.

## Comportements à préserver

| V1 | V2 après reprise | Écart ([1.3](001-03-specification-du-contrat-v1.md)) |
|---|---|---|
| `mailpit_id` et `Created` | `public_id` et `created_at` identiques | — |
| Identifiants internes, ordre de `prune` (DAT-RET-02) | Conservés, séquences recalées | — |
| Pièce téléchargée telle qu'enregistrée | Même contenu, même SHA-256, lu en base ([3.5](003-05-pieces-jointes-en-postgresql.md)) | — |
| Jeton `mpt_` valide, indice affiché (DAT-TOK-01) | Identique ([4.6](004-06-jetons-et-portee.md), [5.8](005-08-jetons-de-liste.md)) | — |
| Mot de passe valide, réhachage à la connexion (DAT-USR-05) | `$2y$` accepté, `$2b$` après la connexion | Exploitation (README) : format stocké ([D17](001-01-decisions-architecture.md)) |
| Sessions du Dashboard | Non reprises | EC-24 ([D22](001-01-decisions-architecture.md)) ; annoncé |
| Mails supprimés restent supprimés (DAT-DEL) | Identique en voie A | Réapparition en voie B |
| Rétention 7 jours / 4096 mails | Appliquée à l'import, à la date de l'export | — |
| Bannissements et blocages en cours (DAT-LOGIN-03) | Gardés jusqu'à leur échéance | — |
| Tentatives de connexion, pings des 48 h | Remis à zéro ; page Statut vide jusqu'au premier ping (30 s) | Mineur, annoncé |
| Adresses comparées sans accents (DAT-VIS-04) | Comparées exactement ([D6](001-01-decisions-architecture.md)) | EC-05 ; listes concernées signalées |
| Octets NUL conservés | Retirés | EC-07 ; compté dans le rapport |

## Tests

- **CI de `v2/api`** (ExUnit, PostgreSQL 17) :
  - `Amnesic.V1.MappingTest` lit [`schema.sql`](../../../api/sql/schema.sql) : chaque colonne V1 est reprise ou ignorée explicitement ; toute dérive de la V1 casse le test ;
  - export miniature dans `test/fixtures/v1-export/`, miroir de pièces compris, avec un cas par contrôle (`Dev` / `dév`, NUL, JSON invalide, haché `$2x$`, orphelin, domaine `a_b.fr`, préfixes qui se recouvrent, `cafe` / `café`, fichier manquant, SHA-256 faux) : gravité attendue ;
  - rétention à la limite d'âge, avec une horloge injectée : à la date du manifeste, un mail de 7 jours exactement est gardé, un mail de 7 jours et 1 seconde est écarté ; horloge avancée d'un jour entre `import-v1` et `verify-v1`, comptages et sommes restent identiques ;
  - `check-v1` : schéma `v1_staging` absent après un passage réussi et après un passage interrompu par une erreur injectée ; export des seules tables de configuration contrôlé, mais refusé par `import-v1` ;
  - import : prochain `id` = maximum + 1 ; `rate_remaining` NULL ; haché `$2y$` de la fixture de 5.4 accepté à la connexion, puis `$2b$` en base ; contenu lu par `Amnesic.PartStore` identique, octet pour octet, au fichier de la fixture ; pièce au SHA-256 faux importée en `pending` ; import interrompu (erreur injectée sur la dernière pièce) : base vide ;
  - `--reset` refusé sur `amnesic` et sur tout nom hors de la liste blanche.
- **Job `reprise`** du workflow `v2.yml` :
  1. service MySQL 8.4 avec le `schema.sql` V1, jeu de données de `CONTRACT_SEED=php` ([1.4](001-04-suite-de-contrat-executable.md)) et ses pièces ;
  2. `bin/export.php`, `check-v1`, `import-v1` dans `amnesic_contract`, puis un second `import-v1 --reset` : mêmes sommes (idempotence) ;
  3. suite de contrat, projet `rapide`, contre Phoenix avec `CONTRACT_SEED=aucun` (cas qui remettent le jeu de données à zéro entre deux tests : à exclure ou à rejouer après un nouvel import, à vérifier avec [1.4](001-04-suite-de-contrat-executable.md)).
- **Préproduction** : mesure du point 8, puis reprise complète rejouée en [6.4](006-04-recette-de-preproduction.md).

## Critères d'acceptation

- [ ] `check-v1` sur le dernier export réel : aucun B ; chaque S figure dans le dossier de go, avec le nom de qui l'accepte.
- [ ] `verify-v1` : comptages, sommes et SHA-256 des pièces identiques, rapport produit.
- [ ] Le job `reprise` est vert : 100 % des cas `rapide` après l'aller-retour.
- [ ] En préproduction, un jeton `mpt_` réel de la V1 lit ses mails par le SDK (pièces décrites avec `status` `stored` et la `size` de l'export) ; une pièce d'un de ces mails est téléchargée depuis le Dashboard de préproduction (`/v1/app/messages/{id}/parts/{partId}`, [5.5](005-05-accueil-et-mails.md)) et a le SHA-256 du fichier du miroir. Un compte de test temporaire, créé en V1 avant l'export comme pour E5, se connecte, et son haché devient `$2b$`.
- [ ] La durée de la reprise, la place prise et le WAL écrit sont notés. La durée est reprise dans la mesure du gel de [6.4](006-04-recette-de-preproduction.md), et l'espace libre de la machine couvre la reprise de production avec une marge écrite.
- [ ] Deux imports du même export donnent les mêmes sommes, quelle que soit l'heure du second.
- [ ] Le choix A / B / C est écrit dans le rapport et repris dans le dossier de go.
- [ ] Les données de production chargées en préproduction sont purgées après la répétition. La purge est notée (R1).

## Points d'attention

- `jsonb` réordonne les clés et ne garde que la dernière clé en double. C'est sans effet sur le contrat ([D3](001-01-decisions-architecture.md)), mais à vérifier sur le corpus de [1.5](001-05-corpus-mime-de-reference.md) pour `headers` et `payload`.
- Accès de `podman run --rm` aux secrets Podman de l'unité (à vérifier, [3.10](003-10-deploiement-et-instance-de-production.md)).
- > ⚠️ Une seule transaction porte toutes les pièces : son WAL a à peu près leur taille, et PostgreSQL ne le recycle qu'après le point de reprise suivant. Si la mesure du point 8 montre une durée ou une place inacceptables, repli : pièces écrites par paquets après les lignes, chacune passant de `pending` à `stored` dans la transaction qui écrit son contenu, comme en 3.5 ; l'import de production doit alors être rejouable sans `--reset` (à concevoir ici avant le go).
- Les pièces en base ne sont jamais sauvegardées ([D26](001-01-decisions-architecture.md)) : le fragment de l'API ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) les exclut, et la sauvegarde lancée après l'import ne grossit pas.
- Le premier passage de maintenance n'a presque rien à supprimer et n'a plus de fichiers à parcourir ([3.6](003-06-retention-et-maintenance.md)) : sa durée est mesurée en 6.4.
- Les doublons de noms se corrigent en V1, avant le gel. Les paires que E6 laisse en désaccord entre ICU et `ai_ci` suivent [3.4](003-04-schema-postgresql.md) : écart EC-25 du registre de [1.3](001-03-specification-du-contrat-v1.md), avec la liste des paires relevées. Pendant le gel, plus aucun renommage n'est possible.
