# Étape 6.2 — Reprise des données

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.1](006-01-preparation-de-la-v1.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.7 — Commandes de release](003-07-commandes-de-release.md), [3.8 — Serveur PostgreSQL et sauvegardes](003-08-serveur-postgresql-et-sauvegardes.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), [4.6](004-06-jetons-et-portee.md), [5.4](005-04-connexion-inscription-et-mots-de-passe.md), essais E5 et E6 de [1.2](001-02-essais-de-faisabilite.md) · **Taille** : L

## Objectif

Trois commandes de release transforment un export de [6.1](006-01-preparation-de-la-v1.md) en base PostgreSQL prête à servir ([D5](001-01-decisions-architecture.md)) :
- `check-v1` contrôle l'export et produit un rapport ;
- `import-v1` importe ;
- `verify-v1` compare.

Les identifiants sont conservés. Les jetons `mpt_…` et les mots de passe restent valides. Les mails et leurs pièces sont identiques, après la rétention. La reprise est répétable. Sa durée, mesurée en préproduction sur un export réel, est plus courte que le gel annoncé. Le mode de reprise des mails est choisi et écrit ici.

## Existant V1

- **Base** : MySQL 8.4 en `utf8mb4_0900_ai_ci`, 17 tables `mailpit_*` ([`schema.sql`](../../../api/sql/schema.sql)). Les 8 migrations ont été appliquées à la main : le manifeste de 6.1 en donne la signature.
- **Mails** :
  - `mailpit_messages` : `mailpit_id`, `created_at` (le `Created` de Mailpit), `received_at`, `completed_at`, `truncated`, `payload`, `headers`, `source_ip`, `mailpit_label` ;
  - `mailpit_parts` : `pending`, `stored` ou `too_large`, avec `storage_path`, `size` et `sha256` ;
  - destinataires normalisés.
  - Les fichiers sont dans `var/messages/<mailpit_id>/part-<PartID>`.
- **Comptes** : bcrypt `$2y$`, coût 12, réhaché à la connexion si besoin (DAT-USR-04, DAT-USR-05).
- **Sessions** : fichiers PHP (DAT-USR-07), donc non exportables.
- **Organisations** : 20 domaines au plus (DAT-ORG-02). Recouvrement des préfixes d'équipe contrôlé en PHP seulement (DAT-TEAM-01). Adresses de liste en clé primaire `ai_ci` (DAT-LIST-02).
- **Jetons** : SHA-256 en hexadécimal, indice de 12 caractères, `rate_remaining` (DAT-TOK-01 à DAT-TOK-04).
- **Blocages** : `mailpit_login_blocks`. `blocked_until` NULL veut dire adresse bannie sans limite de durée.
- **Rétention** :
  - par âge sur `created_at` (DAT-RET-01) ;
  - par nombre sur l'ordre des `id` (DAT-RET-02) ;
  - 7 jours et 4096 mails par défaut ([README](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus)).
- **Pièges connus** :
  - les octets NUL sont acceptés par MySQL et refusés par PostgreSQL ([3.4](003-04-schema-postgresql.md)) ;
  - les classes d'équivalence `ai_ci` et ICU diffèrent (E6) ;
  - d'anciens motifs à plusieurs jokers existent encore (PAT-07) ;
  - les adresses sont comparées sans accents (DAT-VIS-04).
- **Cible** :
  - tables renommées et table de correspondance publiée dans `v2/api` ([3.4](003-04-schema-postgresql.md)) ;
  - `fix-sequences.sql` et rôles `*_owner` et `*_app` ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
  - volume `amnesic-api-parts` et unité `amnesic-api` arrêtée jusqu'ici ([3.9](003-09-release-proxy-tls-et-preproduction.md)).

## Travail à réaliser

1. **Modules et commandes.**
   - Modules :
     - `Amnesic.V1.Mapping` : la table de 3.4, sous forme de code ;
     - `Amnesic.V1.Reader` : lecture des `.jsonl` en flux, vérification des comptages et SHA-256 du manifeste, arrêt au premier écart ;
     - `Amnesic.V1.Check`, `Amnesic.V1.Import`, `Amnesic.V1.Verify`.
   - Les commandes `check-v1 <dossier>`, `import-v1 <dossier> [--mails=copie|rejeu|aucun] [--reset]` et `verify-v1 <dossier>` s'ajoutent à `Amnesic.Release` ([3.7](003-07-commandes-de-release.md)).
   - Lancement par `podman run --rm` de l'image, comme `migrate`, avec le rôle `*_owner`, le dossier d'export monté en lecture seule et le volume des pièces.
   - L'unité de l'instance visée est arrêtée.
   - `import-v1` rejoue d'abord les contrôles **B** du point 3 sur l'export reçu (sauf les hachés, coûteux), et s'arrête au premier. Il refuse une base qui contient déjà un mail ou un compte. `--reset` vide les tables ; il suit la liste blanche de `mix contract.seed` ([4.11](004-11-compatibilite-sdk-et-parite.md)) : `amnesic_contract` (CI et poste) et `amnesic_preprod`, jamais `amnesic`.
2. **Zone de transit.** Chargement brut des `.jsonl` dans un schéma `v1_staging`, par `COPY … FROM STDIN` (à vérifier avec Postgrex dans une commande de release ; sinon `INSERT` par paquets de 1000). Les contrôles deviennent des requêtes SQL. Le schéma est supprimé en fin d'import.
3. **Contrôles (`check-v1`).** Rapport `rapport-check.md`. Code de sortie 1 s'il y a au moins un bloquant (**B**). Les points signalés (**S**) doivent être acceptés nommément au go/no-go de [6.4](006-04-recette-de-preproduction.md).

   | Contrôle | Gravité | Traitement |
   |---|---|---|
   | Signature : les 8 migrations V1 appliquées | B | Appliquer la migration manquante dans phpMyAdmin |
   | Manifeste : comptages, SHA-256 ; `gel: true` pour l'import final | B | Refaire l'export, en `read-only` ou `closed` pour le final |
   | UTF-8 invalide (`:b64`), JSON invalide, date hors plage | B | Correction en V1 |
   | Octets NUL dans un texte ou un JSON | S | `Amnesic.Text.strip_nul/1` ([3.3](003-03-objets-valeur-et-parseurs.md)), compté |
   | Orphelins de clé étrangère | B en import final, S en répétition | En répétition, les enfants d'un mail absent sont écartés |
   | Doublons selon la règle d'unicité retenue par E6 (collation `ci_ai`, ou `Amnesic.Text.name_key/1` en repli, [3.4](003-04-schema-postgresql.md)) : `users.username`, `organizations.name`, `teams.name` par organisation, `lists.name` par équipe ([D6](001-01-decisions-architecture.md)) | B | Renommage en V1 par le propriétaire, prévenu |
   | Adresse de liste ou motif refusé par `Amnesic.Mail.Address` ou `AddressPattern` | B | Correction en V1 |
   | Adresses égales en `ai_ci` mais distinctes en V2 (`cafe` / `café`), listes qui comptaient sur cette confusion ([5.3](005-03-droits-et-perimetre.md)) | S | Liste remise à la communication |
   | Motifs à plusieurs jokers (PAT-07) | S | Importés tels quels, compris par 3.3 |
   | Préfixes qui se recouvrent ([5.7](005-07-equipes-listes-et-abonnements.md)), plus de 20 domaines, plus de 255 adresses par liste | S | Importés, signalés aux administrateurs |
   | Membre d'équipe hors de l'organisation ([5.3](005-03-droits-et-perimetre.md)) | S | Compté |
   | Mail sans corps (ni texte ni HTML) | S | Importé |
   | Haché différent de `^\$2y\$\d{2}\$[./A-Za-z0-9]{53}$` | S | Compte importé, connexion impossible : mot de passe provisoire donné après la bascule par un super administrateur ([5.9](005-09-utilisateurs-et-page-statut.md)), ou `create-admin` s'il s'agit d'un super administrateur ([3.7](003-07-commandes-de-release.md)) ; propriétaire prévenu |
   | Coût différent de 12 | S | Réhaché à la connexion |
   | Hachés réels ([D17](001-01-decisions-architecture.md)) : chaque haché conforme, réécrit en `$2b$`, passe `Amnesic.Accounts.Password.verify/2` avec un mot de passe faux (`false`, sans exception) ; sur l'export de la répétition de [6.4](006-04-recette-de-preproduction.md), le compte témoin créé en V1 avant l'export, comme pour E5, passe avec son vrai mot de passe, lu sur l'entrée standard | B | D17 à reprendre avant tout go : c'est le critère « hachés `$2y$` réels vérifiés » de [1.7](001-07-strategie-de-bascule-et-communication.md) |
   | Formats : ID Mailpit, PartID, `token_hash` (64 hexadécimaux), indice | B | Correction en V1 |
   | Longueur au-delà d'un `varchar(n)` V2, en points de code | B | Correction en V1 |
   | Pièce `stored` sans fichier, ou taille ou SHA-256 différents | S | Pièce remise en `pending`, mail incomplet, ID listé pour un rejeu ciblé |
   | `completed_at` incohérent avec l'état des pièces | S | Recalculé |

4. **Import (`import-v1`)**, en une transaction pour les lignes :
   - ordre : `users`, `organizations`, `organization_domains`, `organization_members`, `teams`, `team_members`, `lists`, `list_addresses`, `list_subscribers`, `tokens`, `login_blocks`, `messages`, `message_recipients`, `parts` ;
   - identifiants conservés : `OVERRIDING SYSTEM VALUE` si les colonnes sont `GENERATED ALWAYS` (à vérifier sur les migrations de 3.4) ;
   - rétention appliquée avec les valeurs du manifeste (0 = sans limite, comme en V1), qui doivent être égales à `API_MAX_AGE_DAYS` et `API_MAX_MESSAGES` de l'instance visée, sinon arrêt. On garde les mails dont `created_at` ≥ maintenant − `max_age_days`, puis les `max_messages` plus récents par `id`, avec leurs enfants. Le premier passage de maintenance n'a alors presque rien à supprimer (MNT-09 évité) ;
   - conversions de [3.4](003-04-schema-postgresql.md) : `DATETIME(6)` → `timestamptz` UTC, `JSON` → `jsonb` après `strip_nul`, `TINYINT(1)` → `boolean` ;
   - hachés copiés tels quels en `$2y$`. `Amnesic.Accounts.Password.verify/2` les réécrit avant vérification et les réhache en `$2b$` à la connexion ([5.4](005-04-connexion-inscription-et-mots-de-passe.md), [D17](001-01-decisions-architecture.md)). Le retour arrière en est plus simple ;
   - jetons : `token_hash`, indice, nom, créateur et `last_used_at` copiés ; `rate_remaining` à NULL ; `token_refill` vide, donc seaux pleins ([4.7](004-07-limite-de-requetes.md)) ;
   - **non repris** :
     - sessions ([D22](001-01-decisions-architecture.md)) : tout le monde se reconnecte ;
     - `login_attempts`, `health_pings`, `token_refill` ;
     - blocages échus ; les bannissements (`blocked_until` NULL) et les blocages en cours sont gardés ;
   - destinataires copiés tels quels, puis comparés à ceux que [4.3](004-03-enregistrement-idempotent.md) calcule depuis le JSON du mail (normalisation de [3.3](003-03-objets-valeur-et-parseurs.md)). Chaque différence est comptée (S) ;
   - après la transaction :
     - `fix-sequences.sql` ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
     - `Amnesic.Tokens.delete_where_creator_lost_access/1` pour chaque compte ([4.6](004-06-jetons-et-portee.md)), nombre rapporté (0 attendu) ;
     - `ANALYZE`.
5. **Fichiers** (`--mails=copie`) :
   - copie de `<dossier>/messages/<mailpit_id>/part-<PartID>` vers `API_STORAGE_DIR`, selon la disposition de [3.5](003-05-stockage-des-pieces-jointes.md) : fichier temporaire puis `rename`, dossiers en `0700` ;
   - seules les pièces contrôlées et les mails gardés par la rétention sont copiés ;
   - taille et SHA-256 relus après la copie.
6. **Choix des mails, écrit** :

   | Voie | Ce qui est gardé | Coût | Usage |
   |---|---|---|---|
   | **A — copie** (retenue) | Suppressions faites en V1 (DAT-DEL), `received_at`, `completed_at`, `truncated`, `relay_label`, `source_ip` | Miroir de 6.1 ; disque deux fois la taille des pièces pendant la reprise | Voie normale |
   | **B — rejeu** depuis Mailpit | ID et `Created` (Mailpit). Les mails supprimés réapparaissent ; `received_at` = heure du rejeu | Le relais traite les plus anciens d'abord : les nouveaux mails attendent derrière jusqu'à 4096 mails | `--mails=rejeu` : lignes sans mails, puis `replay.php --since <maintenant − 7 j>` ([6.1](006-01-preparation-de-la-v1.md)) une fois le relais repointé |
   | **C — aucun** | Rien des 7 derniers jours | Annonce spécifique | Dernier recours, décidé au go/no-go |

7. **Vérification (`verify-v1`)** :
   - par table, comptage V2 = comptage de l'export, moins les filtres documentés (rétention, enfants écartés, blocages échus) ;
   - sommes `md5(string_agg(… ORDER BY id))` sur les colonnes clés (`id`, `public_id`, `created_at` à la ms, `token_hash`, `password_hash`), calculées côté transit et côté tables finales ;
   - `verify-v1 --http`, joué une fois l'unité démarrée (point 5 du J0 de [6.5](006-05-bascule-de-production.md)) : 20 mails tirés au hasard, la réponse de `GET /v1/messages/{id}` (jeton du relais, depuis une IP autorisée) comparée aux colonnes de l'export.
   - Rapport `rapport-reprise.md` : durée de chaque phase, comptages, liste des points S. Il est joint au journal de bascule (R11).
8. **Mesure en préproduction**, sur un export réel de production (R1 : accès restreint, purge après [6.4](006-04-recette-de-preproduction.md)) :
   - l'unité `amnesic-api-preprod` reçoit, le temps de la mesure, `API_MAX_AGE_DAYS` et `API_MAX_MESSAGES` égaux à `max_age_days` et `max_messages` du manifeste, sinon `import-v1` s'arrête (point 4) ; elle revient ensuite à `API_MAX_MESSAGES=512` ([3.9](003-09-release-proxy-tls-et-preproduction.md)). La base `amnesic_preprod` est amorcée : l'import s'y fait avec `--reset` (point 1) ;
   - on chronomètre le delta `lftp`, puis `check-v1`, `import-v1`, `verify-v1` et le premier passage de maintenance ([3.6](003-06-retention-et-maintenance.md)) ;
   - le gel annoncé vaut au moins 1,5 fois le total ;
   - on mesure aussi le disque utilisé.
9. **Contrôle hebdomadaire**, dès que `check-v1` existe et jusqu'au go : `check-v1` sur un export frais, route d'export ouverte le temps de l'extraction ([6.1](006-01-preparation-de-la-v1.md)), export effacé après le contrôle (R1). Les points B sont corrigés en V1 par leurs propriétaires bien avant le go.

## Comportements à préserver

| V1 | V2 après reprise | Écart ([1.3](001-03-specification-du-contrat-v1.md)) |
|---|---|---|
| `mailpit_id` et `Created` | `public_id` et `created_at` identiques | — |
| Identifiants internes, ordre de `prune` (DAT-RET-02) | Conservés, séquences recalées | — |
| Jeton `mpt_` valide, indice affiché (DAT-TOK-01) | Identique ([4.6](004-06-jetons-et-portee.md), [5.8](005-08-jetons-de-liste.md)) | — |
| Mot de passe valide, réhachage à la connexion (DAT-USR-05) | `$2y$` accepté, `$2b$` après la connexion | Exploitation (README) : format stocké ([D17](001-01-decisions-architecture.md)) |
| Sessions du Dashboard | Non reprises | EC-24 ([D22](001-01-decisions-architecture.md)) ; annoncé |
| Mails supprimés restent supprimés (DAT-DEL) | Identique en voie A | Réapparition en voie B |
| Rétention 7 jours / 4096 mails | Appliquée à l'import | — |
| Bannissements et blocages en cours (DAT-LOGIN-03) | Gardés jusqu'à leur échéance | — |
| Tentatives de connexion, pings des 48 h | Remis à zéro ; page Statut vide jusqu'au premier ping (30 s) | Mineur, annoncé |
| Adresses comparées sans accents (DAT-VIS-04) | Comparées exactement ([D6](001-01-decisions-architecture.md)) | EC-05 ; listes concernées signalées |
| Octets NUL conservés | Retirés | EC-07 ; compté dans le rapport |

## Tests

- **CI de `v2/api`** (ExUnit, PostgreSQL 17) :
  - `Amnesic.V1.MappingTest` lit [`schema.sql`](../../../api/sql/schema.sql) : chaque colonne V1 est reprise ou ignorée explicitement. Toute dérive de la V1 casse le test ;
  - export miniature dans `test/fixtures/v1-export/`, avec un cas par contrôle (`Dev` / `dév`, NUL, JSON invalide, haché `$2x$`, orphelin, préfixes qui se recouvrent, `cafe` / `café`, fichier manquant, SHA-256 faux) : gravité attendue ;
  - import :
    - mail âgé de 7 jours et 1 seconde écarté ;
    - prochain `id` = maximum + 1 ;
    - `rate_remaining` NULL ;
    - haché `$2y$` de la fixture de 5.4 : connexion acceptée, puis `$2b$` en base ;
  - `--reset` refusé sur `amnesic` et sur tout nom hors de la liste blanche.
- **Job `reprise`** du workflow `v2.yml` :
  1. service MySQL 8.4 avec le `schema.sql` V1 ;
  2. jeu de données de `CONTRACT_SEED=php` ([1.4](001-04-suite-de-contrat-executable.md)) ;
  3. `bin/export.php`, `check-v1`, `import-v1` dans `amnesic_contract`, puis un second `import-v1 --reset` : mêmes sommes (idempotence) ;
  4. suite de contrat, projet `rapide`, contre Phoenix avec `CONTRACT_SEED=aucun` (cas qui remettent le jeu de données à zéro entre deux tests : à exclure ou à rejouer après un nouvel import, à vérifier avec [1.4](001-04-suite-de-contrat-executable.md)).
- **Préproduction** : mesure du point 8, puis reprise complète rejouée en [6.4](006-04-recette-de-preproduction.md).

## Critères d'acceptation

- [ ] `check-v1` sur le dernier export réel : aucun B ; chaque S figure dans le dossier de go, avec le nom de qui l'accepte.
- [ ] `verify-v1` : comptages et sommes identiques, rapport produit.
- [ ] Le job `reprise` est vert : 100 % des cas `rapide` après l'aller-retour.
- [ ] En préproduction, un jeton `mpt_` réel de la V1 lit ses mails par le SDK. Un compte de test temporaire, créé en V1 avant l'export comme pour E5, se connecte, et son haché devient `$2b$`.
- [ ] La durée totale mesurée et l'espace disque sont notés. Le gel annoncé vaut au moins 1,5 fois cette durée.
- [ ] Deux imports du même export donnent les mêmes sommes.
- [ ] Le choix A / B / C est écrit dans le rapport et repris dans le dossier de go.
- [ ] Les données de production chargées en préproduction sont purgées après la répétition. La purge est notée (R1).

## Points d'attention

- `jsonb` réordonne les clés et ne garde que la dernière clé en double. C'est sans effet sur le contrat ([D3](001-01-decisions-architecture.md)), mais à vérifier sur le corpus de [1.5](001-05-corpus-mime-de-reference.md) pour `headers` et `payload`.
- Accès de `podman run --rm` aux secrets Podman de l'unité (à vérifier, [3.9](003-09-release-proxy-tls-et-preproduction.md)).
- > ⚠️ Pendant l'import, l'export et le miroir restent sur le disque : prévoir deux fois la taille des pièces. Les deux sont supprimés après la fenêtre, avec l'archive de [6.7](006-07-retrait-d-ovh.md).
- Le premier passage de maintenance n'a rien à supprimer, mais il parcourt tout le dossier des pièces pour trouver les orphelins : sa durée est mesurée en [6.4](006-04-recette-de-preproduction.md).
- Les doublons de noms se corrigent en V1, avant le gel. Les paires que E6 laisse en désaccord entre ICU et `ai_ci` suivent [3.4](003-04-schema-postgresql.md) : écart EC-25 du registre de [1.3](001-03-specification-du-contrat-v1.md), avec la liste des paires relevées. Pendant le gel, plus aucun renommage n'est possible.
