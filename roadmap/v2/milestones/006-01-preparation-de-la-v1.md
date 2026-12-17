# Étape 6.1 — Préparation de la V1

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [1.4 — Suite de contrat exécutable](001-04-suite-de-contrat-executable.md), [1.7 — Stratégie de bascule et communication](001-07-strategie-de-bascule-et-communication.md) · **Taille** : M

## Objectif

Ce petit changement de la V1 est la seule exception prévue à « V1 inchangée, correctifs seulement » ([D19](001-01-decisions-architecture.md)) : aucune migration SQL, aucune réponse modifiée en mode normal. Une fois livré, la V1 sait :
- passer en lecture seule, puis se fermer (`503` + `Retry-After`), en changeant une ligne de `config.php` ;
- fournir un export complet et cohérent de ses tables, sans accès direct à MySQL ;
- laisser rapatrier ses fichiers de pièces par delta.

Le relais PHP sait remettre en attente des mails déjà relayés. La voie d'extraction a été essayée de bout en bout contre OVH avant [6.2](006-02-reprise-des-donnees.md).

## Existant V1

- **Hébergement** : OVH Perso, déploiement par FTP, migrations à la main dans phpMyAdmin.
  - Pas de SSH (à vérifier selon l'offre).
  - La base `xxxxxx.mysql.db` n'est joignable que depuis l'hébergement (à vérifier). Voir [`config.example.php`](../../../api/config.example.php).
- **Configuration** : `config.php` est relu à chaque requête et validé par [`Settings.php`](../../../api/src/Settings.php), avec des messages en français (`« force_https » doit valoir true ou false`). Sections : `db`, `webhook`, `tokens`, `app`, `proxy`.
- **Pile de middlewares** ([`Kernel.php`](../../../api/src/Kernel.php)) :
  - `ForceHttpsMiddleware`, ajouté en dernier, s'exécute en premier ;
  - les trois routes du relais : filtre d'IP, jeton, puis nettoyage ;
  - `GET` développeurs avec le jeton de liste, `DELETE` avec le jeton ;
  - `/v1/app/assets/{name}`, puis le groupe `/v1/app` derrière `DashboardMiddleware`.
- **Pas de mode maintenance.** [`MaintenanceMiddleware.php`](../../../api/src/Middleware/MaintenanceMiddleware.php) n'en est pas un :
  - il lance `Maintenance::runIfDue()` après une requête acceptée du relais, au plus toutes les 15 minutes, avec la date notée dans `<storage_dir>/.maintenance` (MNT-01, MNT-02) ;
  - aucune bannière n'existe dans le Dashboard ([1.7](001-07-strategie-de-bascule-et-communication.md)).
- **Erreurs** :
  - JSON sous `/v1` ;
  - page HTML sous `/v1/app` ([`ErrorPage.php`](../../../api/src/Dashboard/ErrorPage.php)) : un code ≥ 500 donne « Erreur interne », dont le texte cite `var/log/api.log` (ERROR-PAGE) ;
  - gabarits [`layout.php`](../../../api/templates/layout.php) et [`signin.php`](../../../api/templates/signin.php) (ce dernier a son propre bandeau).
- **Pas d'outil d'export.** `api/bin/` contient [`cleanup.php`](../../../api/bin/cleanup.php) et [`create-admin.php`](../../../api/bin/create-admin.php). Ce sont des outils CLI seulement : 404 depuis le web (MNT-06).
- **Schéma** : 17 tables `mailpit_*` ([`schema.sql`](../../../api/sql/schema.sql)) et 8 migrations datées dans `api/sql/migrations/`. Aucune table ne garde la trace des migrations appliquées.
- **Pièces** :
  - stockées dans `var/messages/<mailpit_id>/part-<PartID>` ;
  - fichiers temporaires `.upload-<16 hex>` (DAT-PART-02) ;
  - chemin contrôlé par une expression régulière (DAT-PART-07).
- **Relais** :
  - [`retry-failed.php`](../../../relay/bin/retry-failed.php) cherche `tag:relay-failed` par paquets de 100, retire ce seul tag, envoie `SIGUSR1` au processus 1 et affiche « %d mail(s) remis en attente. » ;
  - [`Worker.php`](../../../relay/src/Worker.php) pose `relayed` et garde les autres tags (Q-03) ;
  - `PUT /api/v1/tags` de Mailpit remplace la liste entière ;
  - Mailpit garde une copie 7 jours (Q-05).
- **SDK** : 2 relances, `Retry-After` suivi jusqu'à 2 minutes. Il relance sur `503` ([sdk/README.md](../../../sdk/README.md#relances-délais-et-annulation)).

## Travail à réaliser

1. **Modes de service.** Ajouter une section à `config.example.php`. Si elle est absente, le mode vaut `normal`, sans effet de bord à la mise à jour (contrairement à MNT-09).

   ```php
   'service' => [
       'mode'        => 'normal',  // 'normal', 'read-only' ou 'closed'
       'retry_after' => 120,       // secondes, de 1 à 3600
       'message'     => '',        // bannière du Dashboard, 300 caractères au plus
   ],
   ```

   - Validation dans `Settings.php`, au style V1 : `« service.mode » doit valoir normal, read-only ou closed`.
   - Nouveau `App\Middleware\ServiceModeMiddleware`, ajouté juste avant `ForceHttpsMiddleware` pour s'exécuter juste après lui. Il ne lit ni le corps de la requête ni la base : la connexion PDO paresseuse (DAT-CNX-01) n'est pas ouverte.
   - **`read-only`** :
     - `GET` et `HEAD` sont servis ; les sessions déjà ouvertes continuent de lire ;
     - `POST /v1/app/signout` est permis ;
     - toute autre requête reçoit `503` + `Retry-After`, y compris la connexion et les routes du relais (code passager : le mail reste dans Mailpit) ;
     - aucune écriture dans les données exportées : l'authentification des jetons `mpt_` ([`TokenRepository.php`](../../../api/src/Persistence/TokenRepository.php)) ne met plus à jour `last_used_at`. Le seau de requêtes continue de fonctionner : il n'écrit que la colonne `rate_remaining` et la table `mailpit_token_refill`, toutes deux hors de l'export.
   - **`closed`** : tout reçoit `503` + `Retry-After`, sauf la route d'export (point 2) et `/v1/app/assets/…`.
   - **Corps des réponses** :
     - sous `/v1` : `{"message":"503 Service Unavailable"}`, le même corps que nginx quand Phoenix est arrêté ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
     - sous `/v1/app` : page d'`ErrorPage` avec un nouveau titre « Maintenance en cours » et le texte de `service.message`, échappé.
   - **Bannière** : si `service.message` n'est pas vide, elle s'affiche en tête de `layout.php` et de `signin.php`, dans tous les modes. Elle sert donc dès l'annonce de J-7.
   - **Journal** : une ligne `[service] 503 <méthode> <chemin>` par refus, sans la chaîne de requête.
2. **Export des tables.** Une classe partagée `App\Export\TableExporter`.
   - **Tables exportées** : les 14 tables de données, sans la colonne `rate_remaining` (remise à NULL par 6.2). Ne sont pas exportées : `login_attempts`, `token_refill`, `health_pings`.
   - **Format** : un dossier avec `manifest.json` et `<table>.jsonl`, une ligne JSON par rang, avec les noms de colonnes MySQL inchangés (la correspondance est l'affaire de 6.2).
     - `DATETIME(6)` : chaîne UTC `AAAA-MM-JJ HH:MM:SS.ffffff` (connexion en `+00:00`, DAT-CNX-03).
     - Colonnes `JSON` : texte brut.
     - `NUL` : écrit `\u0000`.
     - UTF-8 invalide : valeur en base64 sous `<colonne>:b64`, et position listée dans le manifeste.
   - **Manifeste** :
     - date, mode de service, drapeau `gel` (vrai en `read-only` et en `closed`), version de MySQL ;
     - signature du schéma, lue dans `information_schema` : une colonne ou une table témoin par migration (par exemple `mailpit_messages.truncated` pour `2026-11-message-truncated.sql` ; aussi `rate_remaining`, `cleared`, `ip_key`, les tables `mailpit_users`, `mailpit_login_blocks`, `mailpit_token_refill` et `mailpit_health_pings`), l'absence des tables disparues (`mailpit_admins`, `mailpit_user_addresses`, `mailpit_token_addresses`), `mailpit_tokens.list_id` et `created_by` en `NOT NULL`, `fk_tokens_created_by` en `CASCADE` (inventaire 04, §8) ;
     - par table : `rows`, `max_id` et SHA-256 du fichier ;
     - `max_age_days`, `max_messages`, `rate_limit` ;
     - nombre et somme des tailles des pièces `stored`.
     - Il ne contient ni `db`, ni `webhook.token`.
   - **Cohérence** : `START TRANSACTION WITH CONSISTENT SNAPSHOT` pour le CLI. La route, paginée, ne garde pas d'instantané. Seul un export pris en `read-only` ou en `closed`, quand plus rien n'écrit dans les tables exportées, porte `gel: true`.
   - **CLI** `php bin/export.php <dossier> [--tables=config|all]` :
     - 404 depuis le web, comme `cleanup.php` ;
     - fichiers en `0600` sous `var/export/`, protégé par [`var/.htaccess`](../../../api/var/.htaccess) ;
     - lancé par une tâche planifiée OVH (fréquence, durée maximale et version de PHP en CLI à vérifier), ou en local contre un MySQL 8.4 chargé depuis une sauvegarde OVH (voie de secours).
   - **Route** `GET /v1/export` (le manifeste) et `GET /v1/export/{table}?after=<clé>&limit=<n>` :
     - réponse en `application/x-ndjson` avec les en-têtes `X-Export-Last-Id` et `X-Export-More: 0|1` ;
     - bornée par un budget d'octets et par `max_execution_time` (à vérifier sur OVH) ;
     - pagination sur `id`, ou sur `message_id` pour `mailpit_message_recipients` : tous les destinataires d'un mail tiennent dans la même page ;
     - les petites tables à clé composée partent en une réponse ;
     - nouvelle section `export` de `config.php`, validée par `Settings.php` : `enabled` (défaut `false`) et `allowed_ips` (liste vide = tout refusé, comme `webhook.allowed_ips`) ;
     - déclarée seulement si `export.enabled` vaut `true` : sinon `404`, comme une route inconnue ;
     - filtre `export.allowed_ips` (`IP_DU_SERVEUR` de la V2), puis jeton `webhook.token` dans `Authorization` ; `?token=` est ignoré (AUTH-03).
3. **Rapatriement**, script `v2/api/deploy/reprise/pull-v1`, lancé sur le serveur V2 :
   - `pull-v1 tables <dossier>` : `curl --fail` sur la route ; boucle tant que `X-Export-More` vaut 1 ; vérifie les comptages et SHA-256 du manifeste ;
   - `pull-v1 fichiers <dossier>` :
     - `lftp -e "mirror --only-newer --delete --parallel=4 --exclude-glob .upload-* --exclude-glob .maintenance var/messages <dossier>/messages"` (motifs d'exclusion dans les sous-dossiers à vérifier ; un fichier `.upload-` copié par erreur est de toute façon ignoré par 6.2) ;
     - en SFTP si OVH le permet, sinon en FTPS forcé (à vérifier) ;
     - une copie complète d'abord, puis un delta pendant le gel ;
   - utilisateur FTP dédié, limité à `api/var/messages` si l'offre le permet (à vérifier), sinon le compte principal ; il est supprimé en [6.7](006-07-retrait-d-ovh.md) ;
   - identifiants FTP dans un fichier `0600` hors du dépôt ; dossiers en `0700` (R1).
4. **Rejeu du relais**, `relay/bin/replay.php`, calqué sur `retry-failed.php` :
   - `--since <AAAA-MM-JJTHH:MM:SSZ>` : recherche Mailpit `tag:relayed after:<AAAA-MM-JJ>` (granularité au jour, à vérifier), puis filtre sur `Created` ≥ la date ;
   - `--ids-from-stdin` : un ID Mailpit par ligne ;
   - `--dry-run` : compte sans rien changer ;
   - retire le seul tag `relayed` en renvoyant la liste des autres tags, puis envoie `SIGUSR1` ;
   - affiche « %d mail(s) remis en attente, %d introuvable(s). » (copie expirée, Q-05).
5. **Essai sur OVH**, au créneau de R10, noté dans un journal au format R11 :
   - `nc -z -w 5 xxxxxx.mysql.db 3306` depuis le serveur V2 : on attend un refus. S'il est ouvert, le noter, sans changer de voie ;
   - extraction complète (route puis `lftp`), comptages du manifeste comparés à `SELECT COUNT(*)` dans phpMyAdmin ;
   - durées mesurées : export, copie complète, delta après une heure ;
   - modes : 2 minutes en `read-only`, puis en `closed`, puis retour à `normal`. On vérifie de l'extérieur que le `503` et `Retry-After` traversent le frontal d'OVH (à vérifier). On mesure le délai entre l'envoi FTP de `config.php` et son effet (cache OPcache, à vérifier) ;
   - voie de secours : téléchargement d'une sauvegarde de la base depuis l'espace client (à vérifier), puis `bin/export.php` contre un `mysql:8.4` local.
6. **Livraison** :
   - V1 par FTP ([README](../../../api/README.md)) ; image du relais reconstruite ;
   - V1 déployée depuis un commit étiqueté `v2-jalon-6-rcN`, numéro suivant de la série des candidates (R6 de [1.7](001-07-strategie-de-bascule-et-communication.md)), noté au journal (R11). `v1-final` n'est posée qu'en [9.4](009-04-retrait-du-code-v1.md), sur le commit de `v2-jalon-8`. [6.3](006-03-procedure-de-retour-arriere.md) compare cette étiquette au code de sa répétition ;
   - `config.php` de production : `service.mode = normal`, `export.enabled = false` hors des extractions (voir l'encadré 🔒 des Points d'attention).

## Comportements à préserver

| V1 | Après 6.1 | Écart (registre [1.3](001-03-specification-du-contrat-v1.md)) |
|---|---|---|
| Toutes les réponses en mode normal | Identiques : `contract-v1` vert | — |
| Mise à jour sans section `service` | Mode `normal`, aucun effet de bord | — |
| `MaintenanceMiddleware` = nettoyage déclenché par le relais | Inchangé ; le nouveau middleware a un autre nom | — |
| `503` passager pour le relais, relancé par le SDK | Mail gardé dans Mailpit ; SDK relancé selon `Retry-After` | — |
| Erreurs JSON sous `/v1`, HTML sous `/v1/app` | `503` JSON au corps de nginx ; page « Maintenance en cours » | Nouveau comportement, visible pendant le gel seulement |
| Outils CLI : `404` depuis le web | `bin/export.php` aussi | — |
| Jeton seulement dans `Authorization` (AUTH-03) | Route d'export aussi | — |
| Tags Mailpit autres que `relayed` gardés (Q-03) | `replay.php` les garde | — |

## Tests

- **PHPUnit, job `api` de [tests.yml](../../../.github/workflows/tests.yml)** :
  - `tests/Http/ServiceModeTest.php`, sur le modèle de [`ForceHttpsTest.php`](../../../api/tests/Http/ForceHttpsTest.php).
    - `read-only` : `GET /v1/messages` avec un `mpt_` → 200, sans changement de `last_used_at` ; `DELETE` → `503` + `Retry-After: 120` ; `POST /v1/messages` du relais → `503` ; déconnexion permise ; connexion et formulaire du Dashboard → page « Maintenance en cours » ; bannière présente.
    - Deux exports pris en `read-only`, avec des `GET` développeurs (seau de requêtes entamé) entre les deux, ont des fichiers `.jsonl` identiques octet pour octet ; seule la date du manifeste change.
    - `closed` : tout répond `503`. Export → 200 avec jeton et IP, 401 sans jeton, 403 hors liste. Aucune connexion PDO ouverte.
  - [`SettingsTest.php`](../../../api/tests/Unit/SettingsTest.php) : mode, `retry_after` et message invalides donnent leurs messages en français.
  - `tests/Integration/ExportTest.php`, sur la base MySQL de CI :
    - comptages, `max_id` et SHA-256 ;
    - `\u0000` conservé ; dates UTC à 6 décimales ; valeur `:b64` ;
    - signature du schéma ;
    - pagination de la route identique, octet pour octet, à la sortie du CLI.
- **Job `relay`** : `tests/ReplayTest.php` avec [`mailpit-router.php`](../../../relay/tests/Fixtures/mailpit-router.php) : `--since`, `--ids-from-stdin`, `--dry-run`, autres tags gardés, ID introuvable compté.
- **Suite de contrat** : `contract-v1` reste verte ([1.4](001-04-suite-de-contrat-executable.md)).
- **Manuel** : essai du point 5 sur OVH.

## Critères d'acceptation

- [ ] Les jobs `api` et `relay` et `contract-v1` sont verts, avec les nouveaux tests.
- [ ] Sur OVH, de l'extérieur, `curl -si -X DELETE 'https://api.mondomaine.fr/v1/addresses?address=x'` en mode `closed` renvoie `503` et `Retry-After: 120`. Le délai d'effet après l'envoi FTP est mesuré et noté.
- [ ] Une extraction complète de la production a été faite :
  - comptages du manifeste égaux à ceux de phpMyAdmin ;
  - nombre de fichiers égal au nombre de pièces `stored` ;
  - SHA-256 de 20 pièces tirées au hasard égaux aux valeurs en base.
- [ ] Les durées d'export, de copie complète et de delta sont notées pour [6.2](006-02-reprise-des-donnees.md). La voie de secours a été essayée une fois.
- [ ] Sur la préproduction, `replay.php --dry-run --since` donne le nombre attendu. Un vrai rejeu renvoie les mails, et l'API répond `duplicate`.
- [ ] La production tourne en `normal` avec `export.enabled = false`.

## Points d'attention

- Inconnues d'OVH à lever par l'essai du point 5 (à vérifier) :
  - SSH et SFTP ;
  - tâches planifiées ;
  - `max_execution_time` et `memory_limit` ;
  - revalidation d'OPcache ;
  - `503` réécrit par le frontal ;
  - téléchargement des sauvegardes.
- > 🔒 La route d'export est une nouvelle surface d'attaque. Elle est désactivée par défaut et ouverte seulement le temps d'une extraction : contrôle hebdomadaire de [6.2](006-02-reprise-des-donnees.md), répétitions, gel et export de clôture de [6.5](006-05-bascule-de-production.md). Chaque export rapatrié est effacé après usage (R1). Elle disparaît avec OVH en [6.7](006-07-retrait-d-ovh.md). `users.jsonl` (hachés bcrypt) et `tokens.jsonl` (empreintes) sont des données de production (R1).
- En `read-only`, seules les données non exportées changent encore (`rate_remaining`, `mailpit_token_refill`). L'export de clôture de 6.5 doit donc être identique à celui de T0. La connexion est refusée pendant le gel : elle écrirait des tentatives et des blocages.
- Ne pas appeler le nouveau mode « maintenance » dans le code : le nom est déjà pris par le nettoyage.
