# Étape 6.6 — Documentation de l'API Phoenix

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.4](006-04-recette-de-preproduction.md) (valeurs vérifiées en recette), [3.7](003-07-commandes-de-release.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), [3.10](003-10-deploiement-et-instance-de-production.md) ; PR relue au go/no-go et fusionnée au J0 de [6.5](006-05-bascule-de-production.md) · **Taille** : M

## Objectif

Dès le J0, `v2/api/README.md` est la référence d'exploitation de l'API en production : installation sur la machine à la maison, configuration, commandes, journal, dépannage et requêtes SQL pour PostgreSQL. Un exploitant qui ne connaît pas la V1 peut s'en servir seul. `api/README.md` porte un bandeau « version 1, plus en service », garde ses titres et ses ancres, que cite le README npm du SDK 0.1.0, et reste juste sur le contrat `/v1` jusqu'à [10.4](010-04-retrait-du-code-v1.md), où le README de `v2/api`, réécrit en [10.2](010-02-readme-et-documentation-de-reference.md), prend sa place. Les passages du tutoriel qui donneraient une consigne fausse entre les jalons 6 et 9 (API sur OVH, `config.php`, `var/log/api.log`) renvoient au nouveau README ; la réception, elle, ne change pas avant le jalon 9.

## Existant V1

- **[`api/README.md`](../../../api/README.md)** (1111 lignes) :
  - **toujours justes après la bascule** (contrat) : Routes, Mails trop volumineux, Dashboard, Page Statut, Jetons développeurs et leurs sous-sections, règles de [Rétention](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus), comportement décrit dans [HTTPS obligatoire](../../../api/README.md#https-obligatoire) ;
  - **faux après la bascule** : Installation, étapes 1 à 5 (`config.php`, phpMyAdmin, migrations SQL à importer, FTP, multisite, `.ovhconfig`) ; [Tests automatisés](../../../api/README.md#tests-automatisés) (PHPUnit et MySQL) ; [Requêtes utiles](../../../api/README.md#requêtes-utiles) (syntaxe MySQL, tables `mailpit_*`) ; [Logs](../../../api/README.md#logs--rotation-à-10-mo) (`var/log/api.log`, rotation à 10 Mo) ; nettoyage déclenché par le relais, `php bin/cleanup.php`, tâche planifiée OVH ; [Derrière un proxy ou un CDN](../../../api/README.md#derrière-un-proxy-ou-un-cdn) (CDN d'OVH) ; « Changer le jeton », avec sa fenêtre de `401` ;
  - **[Dépannage](../../../api/README.md#dépannage)** : une soixantaine de lignes, dont beaucoup renvoient à `var/log/api.log`, au FTP, à phpMyAdmin, à une migration précise ou à `post_max_size`.
- **Ancres citées par le README npm 0.1.0** (figé) : `#jetons-développeurs`, `#motifs--monapp-mailamnesicdev` et `#attendre-un-mail--wait-et-since` ([`sdk/README.md`](../../../sdk/README.md), SDK-22).
- **Textes du tutoriel et du relais liés à l'API PHP** :
  - [`docs/mailpit.md`](../../../docs/mailpit.md) l.26 : « API PHP/Slim + MySQL sur un hébergement OVH » ;
  - [Partie 5](../../../docs/mailpit/05-maintenance.md) l.160-164 : `php bin/cleanup.php`, `var/log/api.log` ;
  - [Partie 6](../../../docs/mailpit/06-webhook.md) l.15 : « base MySQL sur un hébergement OVH » ;
  - [Partie 7](../../../docs/mailpit/07-relay.md) l.32, 39, 151, 292, 318, 322 et 342-346 : `webhook.token` dans `config.php`, `var/log/api.log`, « Changer le jeton », `webhook.max_messages` ;
  - [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) : phases 1 et 2 et contrôles ☁️ OVH ;
  - [`relay/README.md`](../../../relay/README.md) l.24, 53, 104, 119 et 138 : `webhook.token`, `webhook.max_body_size`, `mailpit_health_pings`.
- **Préfixes du journal** cités par la documentation : catalogue de [3.1](003-01-projet-configuration-et-journal.md) (LOG-01). **Requêtes d'exploitation** : inventaire 04, section F.
- **Fragments du README de `v2/api` déjà écrits** : commandes ([3.7](003-07-commandes-de-release.md)) ; sauvegarde et restauration de la base ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ; « Héberger » ([3.9](003-09-release-proxy-tls-et-preproduction.md)) et « Déployer » ([3.10](003-10-deploiement-et-instance-de-production.md)). Ce qui appartient à la machine (système, PostgreSQL, sauvegardes hors de la maison, supervision, box) est décrit dans `v2/server` ([D19](001-01-decisions-architecture.md), jalon 2).

## Travail à réaliser

1. **Plan de `v2/api/README.md`**, en français, dans le style de `api/README.md` (tableaux, `code`, encadrés `⚠️`, `💡` et `🔒`). Les fragments de 3.7 à 3.10 y sont rangés :

   | Section | Contenu | Source |
   |---|---|---|
   | Présentation | Schéma relais → API → Dashboard, état de transition (relais PHP et Mailpit jusqu'au jalon 9), quatre sortes d'accès | V1, intro ; [D23](001-01-decisions-architecture.md) |
   | Arborescence | `lib/`, `config/`, `priv/`, `rel/`, `deploy/`, `test/` | [1.6](001-06-socle-elixir-et-ci.md) |
   | Routes, Mails trop volumineux, Jetons développeurs, Dashboard, Page Statut | Repris de la V1. Seuls les écarts du registre de [1.3](001-03-specification-du-contrat-v1.md) changent, avec renvoi à `v2/contract`, qui fait foi. Dans « Attendre un mail », seule la promesse du serveur change : « dès la vérification suivante (une par seconde) » devient une réponse dès l'arrivée du mail (notification), avec une revérification de secours toutes les 5 s (EC-13, [D14](001-01-decisions-architecture.md), constante de [4.9](004-09-attente-wait-et-since.md)). Les conseils au client (pas plus d'une vérification par seconde, `pollInterval` de 1000 ms du SDK) restent | V1 |
   | Héberger et installer | La machine à la maison ([D4](001-01-decisions-architecture.md)) : renvoi à `v2/server` pour la machine et PostgreSQL, puis secrets, Quadlet, nginx, certificat, résolution locale de `api.mondomaine.fr` (`AddHost=` du relais, `/etc/hosts`, pas de hairpin NAT). Premier super administrateur (`create-admin`) pour une installation neuve seulement, comme la préproduction : la production a repris les comptes de la V1 par `import-v1` ([6.2](006-02-reprise-des-donnees.md)) et n'en a créé aucun | 3.9, 3.10 ; [2.3](002-03-box-dns-et-resolution-locale.md) |
   | Configuration | Tableau `API_*` : défaut, règle, et clé `config.php` équivalente | [3.1](003-01-projet-configuration-et-journal.md) |
   | Tester | `curl` : `301` et `403` en clair (depuis la machine), HSTS, `401` + `WWW-Authenticate`, `wait=60` ; ping avec le jeton du relais lancé depuis un conteneur du réseau du relais (`podman run --rm --network mailpit --add-host api.mondomaine.fr:host-gateway …`, comme à J-1 de [6.5](006-05-bascule-de-production.md)) : depuis l'hôte, `API_RELAY_ALLOWED_IPS` répond `403` | V1, Tester |
   | Exploiter | `amnesic-api migrate`, `create-admin`, `cleanup`, `unban`, `unblock` ; déployer et revenir en arrière ; sauvegarder et restaurer la base (fragment de 3.8 pour `amnesic-backup` de [2.5](002-05-sauvegardes-hors-de-la-maison.md) ; mails et pièces jamais sauvegardés) ; ICU ; faire tourner un jeton du relais | 3.7, 3.8, 3.10 |
   | Journal | `journalctl -u amnesic-api`, `-t amnesic-api` pour les lignes `[release]` ; catalogue des préfixes ; journal de nginx | 3.1, 3.9 |
   | Rétention | Règles V1, ordonnanceur de [3.6](003-06-retention-et-maintenance.md), indépendant du relais | V1, 3.6 |
   | HTTPS et proxy | Port 80 transmis à Phoenix et non redirigé par la box (EC-31), tailles, délais, aucun fichier servi | [3.2](003-02-https-en-tetes-et-ip-cliente.md), 3.9 |
   | Pièces jointes | Contenu en base (`part_contents`), lu et écrit par `Amnesic.PartStore` ; place occupée | [3.5](003-05-pieces-jointes-en-postgresql.md) |
   | Tests automatisés | `mix test`, base de test, jobs `v2-api`, `v2-images`, `contract-v1`, `contract-phoenix`, `dashboard-a11y` et `reprise`, tests du SDK | 1.4, 1.6, [4.11](004-11-compatibilite-sdk-et-parite.md), [5.5](005-05-accueil-et-mails.md), 6.2 |
   | Dépannage | Point 4 | V1, Dépannage |
   | Requêtes utiles | Point 5 | V1, Requêtes utiles |
   | Pour les habitués de la V1 | Correspondance des noms : clés, commandes, fichiers, tables, journal | point 6 |

   Les titres « Jetons développeurs », « Motifs : `monapp-*@mail.amnesic.dev` » et « Attendre un mail : `wait` et `since` » sont repris **à l'identique**, pour que leurs ancres survivent à la réécriture de [10.2](010-02-readme-et-documentation-de-reference.md) et au déplacement de [10.4](010-04-retrait-du-code-v1.md). Les textes restent neutres ([D18](001-01-decisions-architecture.md)) : « serveur de réception », « relais ». Ils sont vrais avec et sans Mailpit, et seront relus en [9.6](009-06-documentation-de-la-reception.md). Dans « Dashboard » et « Supprimer des mails », « Le mail reste dans Mailpit » (DEL-04) devient « Une copie brute reste au plus 7 jours sur le serveur de réception », le texte du Dashboard ([4.8](004-08-routes-developpeurs.md), EC-26).
2. **Faire tourner un jeton du relais**, qui remplace « Changer le jeton » ([D23](001-01-decisions-architecture.md), [4.1](004-01-authentification-du-relais.md)) :
   1. ajouter `libellé:nouveau` à `API_RELAY_TOKENS`, puis redémarrer l'API ; les attentes `wait` reçoivent `503` + `Retry-After` et le SDK relance ;
   2. mettre le nouveau jeton dans `RELAY_API_TOKEN` et redémarrer le relais ;
   3. vérifier que `relay_tokens.last_used_at` avance pour le nouveau libellé ;
   4. retirer l'ancien libellé et redémarrer l'API.

   À aucun moment le relais ne reçoit de `401`.
3. **Catalogue du journal** : un tableau `Préfixe | Émis par | Exemple de ligne | Que faire`. Il couvre les préfixes V1 gardés (`[account]`, `[api-auth]`, `[api]`, `[auth]`, `[dashboard]`, `[delete]`, `[https]`, `[ip-filter]`, `[maintenance]`, `[messages]`, `[organizations]`, `[parts]`, `[prune]`, `[signin]`, `[signup]`, `[users]`) et ajoute les préfixes nouveaux `[release]` ([3.7](003-07-commandes-de-release.md)) et `[health]` (champ de supervision ignoré, [4.5](004-05-ping-de-sante.md)), ainsi que les lignes nouvelles sous un préfixe gardé, comme `[parts] … lecture interrompue : <raison>` ([4.4](004-04-reception-des-pieces.md)), avec leurs champs tels qu'`Amnesic.Log` les émet. `[log]` est marqué obsolète : journald fait la rotation. Le tableau est la copie exacte des fonctions de `Amnesic.Log` ([3.1](003-01-projet-configuration-et-journal.md)), vérifiée par un test (point 8). Les lignes des outils de la machine (`amnesic-backup`, `amnesic-db-check`, [2.5](002-05-sauvegardes-hors-de-la-maison.md)) ne sont pas recopiées : le README renvoie à `v2/server`.
4. **Dépannage réécrit.** Chaque ligne V1 est classée dans la PR :
   - **gardée** : même symptôme, même cause, par exemple `403` hors des adresses du jeton ou `429` ;
   - **adaptée** : `var/log/api.log` devient `journalctl -u amnesic-api`, FTP devient déploiement, `config.php` devient variable, SQL de déblocage devient `amnesic-api unban` ;
   - **obsolète, avec sa raison** : migrations SQL une par une, `.htaccess`, `post_max_size`, `.ovhconfig`, version de PHP, `Slim Application Error`, `#1832` de phpMyAdmin, réponse JSON au lieu d'une page d'erreur, fichiers de pièces à effacer.

   Lignes nouvelles : `[api] configuration invalide` (la release ne démarre pas, EC-18) ; `[release] migrations en attente` ; `502` ou `503` de nginx ; `413` en HTML, signe d'une limite du proxy ; `wait` coupé, signe de délais du proxy trop courts ; `[ip-filter]` avec le sous-réseau Podman ; échec du renouvellement DNS-01 (jeton OVH) ; alerte de `amnesic-db-check` sur une collation ou une sauvegarde (renvoi à `v2/server`) ; bannissements en masse (`API_TRUSTED_PROXIES` faux) ; connexion refusée avec un haché `$2y$` ; API injoignable depuis la machine par son nom (résolution locale absente, [2.3](002-03-box-dns-et-resolution-locale.md)) ; API injoignable de l'extérieur après une coupure de courant ou de box ([2.7](002-07-supervision-et-coupures.md)).
5. **Requêtes utiles pour PostgreSQL** : mêmes questions que la V1, plus le trafic par heure (R10 de [1.7](001-07-strategie-de-bascule-et-communication.md)) et la place prise par les pièces. Connexion en lecture seule : `sudo -u postgres env PGOPTIONS='-c default_transaction_read_only=on' psql -d amnesic`. Règles de traduction :
   - noms de [3.4](003-04-schema-postgresql.md) : plus de préfixe `mailpit_`, `mailpit_id` devient `public_id`, `mailpit_label` devient `relay_label` ;
   - chemin JSON : `headers->>'$."X-Mailer"[0]'` devient `headers->'X-Mailer'->>0` (`jsonb`) ;
   - `CONCAT(t.prefix, '*@', d.domain)` devient `t.prefix || '*@' || d.domain` : `concat()` de PostgreSQL ignore `NULL`, alors que `CONCAT` de MySQL rend `NULL` ; `||` garde le résultat V1 pour une organisation sans équipe ;
   - `ORDER BY status = 'active', created_at` reste tel quel : `false` passe avant `true`, comme `0` avant `1` ;
   - les `DELETE FROM mailpit_login_blocks …` deviennent `amnesic-api unban` ou `unblock` ;
   - heures en UTC ; pour un affichage local, `AT TIME ZONE 'Europe/Paris'`.

   ```sql
   -- Mails reçus par une adresse (To, Cc ou Bcc)
   SELECT m.created_at, m.subject FROM messages m
   JOIN message_recipients r ON r.message_id = m.id
   WHERE r.address = 'essai@test.mondomaine.fr' ORDER BY m.created_at DESC;
   -- Valeur d'un en-tête
   SELECT subject, headers->'X-Mailer'->>0 AS mailer FROM messages ORDER BY id DESC LIMIT 10;
   -- Trafic par heure (UTC), pour choisir un créneau
   SELECT extract(hour FROM created_at) AS heure, count(*) FROM messages GROUP BY 1 ORDER BY 1;
   -- Place occupée par les pièces jointes
   SELECT pg_size_pretty(pg_total_relation_size('part_contents'));
   ```
6. **« Pour les habitués de la V1 »** : un aide-mémoire, seul endroit du README où apparaissent `config.php`, phpMyAdmin, FTP et `var/log/api.log`. Exemples : `webhook.token` → `API_RELAY_TOKENS` ; `php bin/create-admin.php` → `amnesic-api create-admin` ; `mailpit_messages` → `messages` ; `var/log/api.log` → `journalctl -u amnesic-api` ; dossier des pièces → table `part_contents`.
7. **Bandeau et notes dans la V1** (aucun titre ni aucune ancre modifiés) :
   - en tête de `api/README.md` : « > ⚠️ **Version 1 (PHP, OVH), plus en service.** L'API de production est l'application Phoenix de `v2/api` (lien relatif `../v2/api/README.md`) : installation, exploitation et dépannage y sont décrits. Le contrat (routes, jetons, motifs, `wait` et `since`) décrit ici reste juste ; les consignes OVH, phpMyAdmin, FTP et `config.php` ne s'appliquent plus. » ;
   - sous les titres Installation, Tests automatisés, Dépannage, Requêtes utiles, Rétention, Logs et Derrière un proxy : une ligne `> ℹ️ V1 seulement : voir …`, vers la section du README de `v2/api` ;
   - tutoriel et relais : une ligne de renvoi par passage de l'Existant V1, sans réécriture. La réécriture vient en [9.6](009-06-documentation-de-la-reception.md) et [10.1](010-01-tutoriel-d-installation-v2.md). Contenu des renvois : `docs/mailpit.md` l.26 et l'encadré de la Partie 6 V1 (webhook) l.15, où l'API devient Phoenix avec PostgreSQL sur la machine ; Partie 5 (rétention et journal de l'API) ; Partie 7 (jeton dans `API_RELAY_TOKENS`, journal par `journalctl -u amnesic-api`, rotation du point 2, `API_MAX_MESSAGES`) ; Partie 8 (bandeau sur les phases 1 et 2 et les contrôles ☁️) ; `relay/README.md` (`API_RELAY_TOKENS`, `API_MAX_BODY_SIZE`, table `health_pings`). Les consignes sur Mailpit et le relais PHP restent justes jusqu'au jalon 9 et ne sont pas touchées.
8. **Contrôles en CI** (job `v2-api`, ou `contract-v1` pour la comparaison avec la V1) :
   - extraire les blocs `sql` du README et les exécuter chacun dans une transaction en lecture seule, sur la base `amnesic_contract` amorcée par `mix contract.seed` ([4.1](004-01-authentification-du-relais.md)) ;
   - comparer chaque requête à son équivalent V1, joué sur MySQL avec les fixtures du même jeu de données : mêmes ensembles de lignes, dates normalisées. L'ordre n'est comparé que si la clé de tri est un nombre ou une date : les collations diffèrent ([D6](001-01-decisions-architecture.md)). La requête de place, sans équivalent V1, est seulement exécutée ;
   - comparer les préfixes de `Amnesic.Log` au catalogue du README ;
   - vérifier les liens relatifs et les ancres de `v2/api/README.md`, `api/README.md`, `relay/README.md` et `docs/` (vérificateur hors ligne, choisi ici) ;
   - comparer la liste des ancres de `api/README.md` avant et après la PR : elle doit être identique.
9. **Lecture à froid** ([R12](001-07-strategie-de-bascule-et-communication.md)) en préproduction : au moins 7 jours après l'écriture du README, l'exploitant fait tourner un jeton du relais, déploie et revient en arrière, restaure la base depuis une sauvegarde et lève un bannissement, en suivant **seulement** le README (et `v2/server` quand il y renvoie). Chaque manque trouvé est corrigé avant la fusion.

## Comportements à préserver

| Contrat documentaire V1 | V2 | Écart |
|---|---|---|
| Ancres de `api/README.md` citées par le README npm 0.1.0 | Gardées jusqu'à 10.4 ; mêmes titres dans `v2/api/README.md` | — |
| Préfixes et textes des lignes de journal cités par la doc | Identiques ([3.1](003-01-projet-configuration-et-journal.md)) ; seule la source change (journald) | Exploitation (README) |
| Requêtes utiles | Mêmes questions, mêmes résultats sur le même jeu de données | — |
| Exemples `curl` du contrat | Identiques | — |
| Dépannage par symptôme | Chaque symptôme V1 encore possible garde une ligne | — |
| `bin/cleanup.php`, `bin/create-admin.php`, SQL de déblocage | Commandes `amnesic-api` ([3.7](003-07-commandes-de-release.md)) | Exploitation (README) |
| Changer le jeton du relais : fenêtre de `401` | Rotation sans `401` ([D23](001-01-decisions-architecture.md)) | Exploitation (README) |

## Tests

- **Portés** : les exemples `curl` de la section Tester de la V1, rejoués contre la préproduction à travers le proxy. CI V1 (`api`, `relay`, `sdk`) verte sur la PR, qui touche des fichiers de la V1.
- **Nouveaux** : les contrôles du point 8 en CI ; la lecture à froid du point 9, notée au journal de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Critères d'acceptation

- [ ] `v2/api/README.md` contient toutes les sections du point 1, sans « à compléter ».
- [ ] Chaque ligne du Dépannage V1 est classée (gardée, adaptée ou obsolète avec sa raison) dans la description de la PR.
- [ ] Les blocs `sql` passent en CI, et la comparaison avec la V1 est verte.
- [ ] Le catalogue du journal est égal aux préfixes de `Amnesic.Log` (test vert).
- [ ] Le bandeau et les notes sont dans `api/README.md`, la liste des ancres est inchangée et le vérificateur de liens est vert.
- [ ] Les renvois du tutoriel et de `relay/README.md` sont fusionnés au J0 de [6.5](006-05-bascule-de-production.md), avec la CI V1 verte.
- [ ] Lecture à froid faite, et ses manques corrigés.
- [ ] `grep -nE "phpMyAdmin|config\.php|var/log/api\.log|FTP" v2/api/README.md` ne trouve que l'aide-mémoire du point 6.
- [ ] Aucun jeton réel (`mpt_[0-9a-f]{48}`), aucun secret, aucune IP ni adresse e-mail réelles : seulement les valeurs d'exemple.

## Points d'attention

- `v2/contract` ([1.3](001-03-specification-du-contrat-v1.md)) fait foi pour les codes et les textes. Le README résume et y renvoie. Une section de contrat recopiée de la V1 est relue par différence, pour ne pas laisser diverger deux textes.
- Le README est réécrit en [10.2](010-02-readme-et-documentation-de-reference.md), puis déplacé à la racine en [10.4](010-04-retrait-du-code-v1.md) : ses liens relatifs perdent alors un `../`. Il faut en garder peu, tous vérifiés par le point 8.
- Le README décrit la seule installation retenue, la machine à la maison ([D4](001-01-decisions-architecture.md)). Ce qui appartient à la machine renvoie à `v2/server` sans être recopié.
- La procédure de retour vers OVH ([6.3](006-03-procedure-de-retour-arriere.md)) n'entre pas dans le README : elle meurt en [6.7](006-07-retrait-d-ovh.md). Le README dit seulement qu'elle existe pendant la fenêtre.
- Le bandeau ne doit pas inquiéter les utilisateurs du SDK, qui arrivent par le lien npm : il dit, dès ses deux premières phrases, que le contrat décrit reste juste.
- Les numéros de ligne cités ci-dessus datent de l'inventaire. On les relit au moment de la PR.
