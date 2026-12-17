# Étape 6.3 — Procédure de retour arrière

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.1](006-01-preparation-de-la-v1.md), [6.2](006-02-reprise-des-donnees.md), [3.9](003-09-release-proxy-tls-et-preproduction.md) · **Taille** : M

## Objectif

Une procédure écrite et outillée ramène la production sur OVH à tout moment de la fenêtre d'observation (R2 de [1.7](001-07-strategie-de-bascule-et-communication.md)) :
- la configuration créée dans Phoenix n'est pas perdue (comptes, organisations, équipes, listes, jetons) ;
- les mails de la fenêtre reviennent depuis Mailpit ;
- les critères de déclenchement sont chiffrés, et un seul décideur tranche ;
- la procédure est chronométrée en préproduction **avant** [6.5](006-05-bascule-de-production.md).

Son coût est annoncé d'avance : reconnexion obligatoire, `received_at` des mails rejoués, et noms renommés en cas de collision.

## Existant V1

- **Modèle** : le retour arrière du jalon 2 ([2.11](002-11-procedure-de-retour-arriere.md)), écrit et chronométré de la même façon.
- **OVH reste intact jusqu'à [6.7](006-07-retrait-d-ovh.md)** :
  - fichiers, base MySQL et FTP sont conservés ;
  - `config.php` est en mode `closed` ([6.1](006-01-preparation-de-la-v1.md)) ;
  - la base est figée dans l'état de l'export final.
- **Unicités MySQL en `utf8mb4_0900_ai_ci`** ([`schema.sql`](../../../api/sql/schema.sql)) : identifiant, nom d'organisation, nom d'équipe par organisation, nom de liste par équipe, adresse de liste en clé primaire (DAT-LIST-02). Phoenix compare en ICU ([D6](001-01-decisions-architecture.md)). Deux noms distincts en PostgreSQL peuvent donc entrer en collision en MySQL (essai E6 de [1.2](001-02-essais-de-faisabilite.md)).
- **Écriture dans la base OVH** : seulement par phpMyAdmin (taille d'import et délai à vérifier) ou par du PHP exécuté sur OVH.
- **Relais** :
  - `relay.env` porte `RELAY_API_URL` et `RELAY_API_TOKEN` ([`relay.env.example`](../../../relay/relay.env.example)) ;
  - le tag `relayed` marque les mails envoyés, et Mailpit garde la copie 7 jours (Q-05) ;
  - `relay/bin/replay.php` vient de 6.1, sur le modèle de [`retry-failed.php`](../../../relay/bin/retry-failed.php).
- **Mots de passe** : `password_verify` de PHP sur un haché `$2b$` n'est pas garanti (à vérifier, E5). `password_needs_rehash` réhache à la connexion (DAT-USR-05).
- **DNS** : zone gérée chez OVH ([02-ovh-dns-zone.md](../../../docs/mailpit/02-ovh-dns-zone.md)). TTL de `api` à 300 s dès J-2 et pendant toute la fenêtre ([6.5](006-05-bascule-de-production.md)).

## Travail à réaliser

1. **Déclenchement.** Les critères sont ceux de [1.7](001-07-strategie-de-bascule-et-communication.md) :
   - un mail relayé absent de l'API ;
   - un jeton `mpt_` antérieur à la bascule refusé ;
   - la suite de contrat rouge ;
   - des comptages différents ;
   - un `5xx` applicatif sans cause comprise.

   Le décideur, nommé dans le journal de 6.5, écrit sa décision dans le journal (R11) avant toute action. Après 6.7, aucun retour n'est possible (R9).
2. **Commande `export-v1`** (`Amnesic.V1.Export`, l'inverse de `Amnesic.V1.Mapping` de [6.2](006-02-reprise-des-donnees.md)). Elle produit un fichier SQL pour MySQL 8.4 :
   - en-tête `SET NAMES utf8mb4; SET time_zone = '+00:00'; START TRANSACTION;`, et `COMMIT;` en dernière ligne : un import interrompu n'applique rien ;
   - tables couvertes : `mailpit_users`, `_organizations`, `_organization_domains`, `_organization_members`, `_teams`, `_team_members`, `_lists`, `_list_addresses`, `_list_subscribers`, `_tokens`, ainsi que `_login_blocks` en cours ;
   - `DELETE` des enfants vers les parents, puis `INSERT` des parents vers les enfants, identifiants conservés. Les cascades ne sont pas utilisées, et `FOREIGN_KEY_CHECKS` reste à 1 ;
   - hachés `$2b$` réécrits en `$2y$` : même algorithme pour un mot de passe de 72 octets au plus (PWD-POLICY). Le retour ne dépend donc pas de E5 ;
   - `rate_remaining` à NULL ; `dashboard_sessions` et `relay_tokens` ignorées ;
   - `--base <export final>` ajoute `DELETE FROM mailpit_messages WHERE mailpit_id IN (…)` pour les mails de l'export final supprimés depuis dans Phoenix par un utilisateur, hors rétention ;
   - **collisions `ai_ci`** :
     - noms d'organisation, d'équipe ou de liste suffixés « ` (2)` » et listés dans le rapport ;
     - collision d'identifiant : bloquante, décision manuelle ;
     - adresses de liste en `INSERT IGNORE`, puisque la V1 les confond de toute façon.
3. **Essai à blanc.** Le SQL est d'abord appliqué à un `mysql:8.4` local chargé de l'export final. Pendant la fenêtre, le minuteur `amnesic-retour-check.timer` lance chaque jour `export-v1` et cet essai, puis écrit `[rollback-check] ok` ou `[rollback-check] échec : <raison>` dans journald. Une collision est ainsi connue avant le jour du retour.
4. **Instance V1 de répétition**, en préproduction (R1) :
   - Quadlet `amnesic-v1-repetition` : conteneur dérivé de `php:8.5-apache` (étiquette à vérifier) avec `pdo_mysql`, `mod_rewrite` et `mod_headers`, nécessaires aux `.htaccess` V1 (HOST-02, HOST-03) ; conteneur `mysql:8.4` ; écoute sur `127.0.0.1:4200` ;
   - code : `api/` à l'étiquette de la version candidate `v2-jalon-6-rcN` de [6.4](006-04-recette-de-preproduction.md). `git diff --stat <étiquette de 6.1> v2-jalon-6-rcN -- api/` doit être vide, avec l'étiquette `v2-jalon-6-rc…` du déploiement V1 de [6.1](006-01-preparation-de-la-v1.md) : la répétition joue ainsi le code d'OVH (`v1-final` n'existe qu'à partir de [9.4](009-04-retrait-du-code-v1.md)) ;
   - réglages : `proxy.trusted_proxies` vers nginx ; `webhook.allowed_ips` vers le relais de préproduction ;
   - l'amont nginx de `api-preprod.mondomaine.fr` bascule entre `127.0.0.1:4100` (Phoenix) et `127.0.0.1:4200`, ce qui simule le DNS ;
   - elle sert aux répétitions de [6.4](006-04-recette-de-preproduction.md).
5. **Kit de retour**, dans `/root/retour-jalon-6/` (`0700`) sur le serveur du relais. Il est rempli en 6.5, avant que la bascule ne modifie quoi que ce soit :
   - `relay.env` et Quadlet V1 (ancien jeton, URL d'OVH, sans `AddHost=`) ;
   - enregistrements DNS d'`api` vers OVH, tels qu'ils étaient ;
   - `config.php` en mode `normal` avec `export.enabled = false` ;
   - cette procédure et le modèle de journal.
6. **Procédure.** Chaque ligne est horodatée dans le journal R11.
   1. Décision écrite ; message « retour arrière en cours » ([1.7](001-07-strategie-de-bascule-et-communication.md)).
   2. Arrêt du relais PHP, puis `systemctl stop amnesic-api`. nginx répond alors `503` + `Retry-After: 5` ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Heure notée T.
   3. `export-v1 --base <export final> > retour.sql`, dans un conteneur jetable.
   4. Essai à blanc (point 3). Une collision bloquante renvoie à la décision.
   5. Import de `retour.sql` dans phpMyAdmin, puis comptages `SELECT COUNT(*)` comparés au rapport d'`export-v1`.
   6. `config.php` en mode `normal`, envoyé par FTP. Le code d'OVH n'est pas redéployé : c'est toujours celui de 6.1.
   7. DNS d'`api` remis vers OVH. Le certificat d'OVH est toujours valide (à vérifier : renouvellement sans DNS pendant la fenêtre).
   8. `relay.env` et Quadlet V1 remis, `systemctl daemon-reload`, relais démarré. Il envoie à OVH les mails gardés par Mailpit depuis T.
   9. **Rejeu ciblé** : `psql` en lecture sur la base Phoenix, `SELECT public_id FROM messages WHERE received_at >= <début du gel> OR completed_at >= <début du gel>` (la seconde condition couvre les mails importés incomplets et complétés dans Phoenix), puis `… | sudo podman exec -i mailpit-relay php /app/bin/replay.php --ids-from-stdin`. Seuls les mails encore présents dans Phoenix reviennent : les suppressions faites pendant la fenêtre sont respectées.
      - Si PostgreSQL est illisible, `replay.php --since <début du gel>` sert de secours. Les mails supprimés réapparaissent alors : écart annoncé.
   10. Contrôles :
       - suite de contrat, profil `production`, contre OVH depuis le serveur du relais, avec `webhook.token` passé par `CONTRACT_RELAY_TOKEN` comme au jalon 1 ([1.4](001-04-suite-de-contrat-executable.md)) : la V1 ne connaît pas le jeton `contrat` ;
       - `sdk/sdk-e2e.test.ts` ;
       - `bin/status.php` à 0/0 ;
       - comptages des comptes, jetons et listes égaux entre OVH et Phoenix ;
       - connexion d'un compte de test ;
       - un jeton créé dans Phoenix pendant la fenêtre accepté par la V1.
   11. Message de fin : reconnexion, IP revenue à OVH. Phoenix et sa base restent arrêtés, sans suppression, jusqu'à ce que la cause soit comprise. L'étiquette `v2-jalon-6` n'est pas posée.
7. **Écarté** : un Dashboard Phoenix en lecture seule pendant toute l'observation, évoqué au [Jalon 5](005-dashboard-phoenix.md). Ce serait un second gel de 7 jours (plus de `DELETE`, plus d'administration), alors que l'export inverse couvre la configuration.
8. **Chronométrage** en [6.4](006-04-recette-de-preproduction.md), avec l'instance V1 de répétition dans le rôle d'OVH et le relais de préproduction. L'import phpMyAdmin est chronométré sur OVH avec un fichier inoffensif de même taille, qui crée puis supprime une table `amnesic_retour_essai`.

## Comportements à préserver

| Pendant la fenêtre, dans Phoenix | Après le retour, en V1 | Écart ([1.3](001-03-specification-du-contrat-v1.md)) |
|---|---|---|
| Comptes, organisations, équipes, listes, abonnements créés ou modifiés | Présents, identifiants conservés | — |
| Jeton `mpt_` créé | Valide : même SHA-256, même indice | — |
| Mot de passe changé (`$2b$`) | Valide (`$2y$`) | — |
| Mail reçu | Relayé de nouveau, même ID et `Created` | `received_at` = heure du rejeu |
| Mail supprimé | Non rejoué ; supprimé d'OVH par `--base` | Réapparaît en voie de secours seulement |
| Session du Dashboard | Perdue | Annoncé ([D22](001-01-decisions-architecture.md)) |
| Noms distincts en ICU, égaux en `ai_ci` | Suffixés « ` (2)` » | Signalé aux propriétaires |
| Adresses `cafe` / `café` distinctes | Confondues, comme en V1 | Retour au comportement V1 |
| Tentatives de connexion, pings, seaux | Remis à zéro | Mineur |

## Tests

- **CI de `v2/api`, job `reprise`** ([6.2](006-02-reprise-des-donnees.md)), aller-retour complet :
  1. MySQL → `import-v1` ;
  2. dans Phoenix : nouveau compte, nouveau jeton, équipe renommée, mot de passe changé, mail supprimé ;
  3. `export-v1 --base` → service MySQL 8.4 ;
  4. API V1 lancée par `php -S` sur cette base ;
  5. suite de contrat `rapide` avec `CONTRACT_SEED=aucun`, et contrôles ciblés :
     - le jeton créé dans Phoenix lit `GET /v1/messages` → 200 ;
     - le nouveau mot de passe est accepté ;
     - le mail supprimé est absent.
- **Collisions** : fixtures tirées des paires d'E6 qui diffèrent entre ICU et `ai_ci`. On attend un suffixe « ` (2)` » pour une équipe, un arrêt pour un identifiant, et `INSERT IGNORE` pour une adresse.
- **`ExportTest`** : ordre des `DELETE` et `INSERT`, réécriture `$2b$` → `$2y$`, échappement des chaînes MySQL (apostrophe, antislash, emoji).
- **Préproduction** : minuteur `[rollback-check]` en marche pendant [6.4](006-04-recette-de-preproduction.md) ; répétition complète chronométrée.

## Critères d'acceptation

- [ ] Le job `reprise` est vert, aller-retour compris. Les collisions sont traitées comme prévu.
- [ ] La procédure a été répétée de bout en bout en préproduction, avec une durée par ligne. Le total, phpMyAdmin d'OVH compris, figure dans le dossier de go.
- [ ] Après la répétition, sur l'instance V1 :
  - suite de contrat verte ;
  - jeton créé dans Phoenix accepté ;
  - mot de passe changé accepté ;
  - mails rejoués présents, mail supprimé absent.
- [ ] Le kit de retour est complet avant le changement de DNS de 6.5 (case du journal).
- [ ] `[rollback-check] ok` chaque jour de la fenêtre.

## Points d'attention

- Limites de phpMyAdmin d'OVH (taille du fichier, délai d'exécution, `.sql.gz` accepté) : à vérifier en 6.4. Les tables de configuration restent petites, mais il faut le mesurer.
- Mailpit ne garde que 7 jours (Q-05). Un retour décidé en fin de fenêtre peut trouver des mails expirés : `replay.php` les compte « introuvables », et le journal les note.
- Un retour change de nouveau l'IP de l'API pour les développeurs qui filtrent les IP.
- > ⚠️ Au premier `password_verify` réussi, la V1 peut réhacher un `$2y$` issu d'un `$2b$` réécrit. C'est sans effet visible.
