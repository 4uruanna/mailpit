# Étape 6.1 — Préparation de la V1

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [1.4 — Suite de contrat exécutable](001-04-suite-de-contrat-executable.md), [1.7 — Stratégie de bascule et communication](001-07-strategie-de-bascule-et-communication.md), [2.2 — Réception V1 sur la machine](002-02-reception-v1-sur-la-machine.md) ; [3.10](003-10-deploiement-et-instance-de-production.md) pour le point 7 · **Taille** : M

## Objectif

Ce petit changement de la V1 est la seule exception prévue à « V1 inchangée, correctifs seulement » ([D19](001-01-decisions-architecture.md)) : aucune migration SQL, aucune réponse modifiée en mode normal. Une fois livré, la V1 sait :
- passer en lecture seule, puis se fermer (`503` + `Retry-After`), et afficher une bannière, en changeant une ligne de `config.php` ;
- fournir un export complet et cohérent de ses tables, sans accès direct à MySQL ;
- laisser rapatrier ses fichiers de pièces par delta.

Le relais PHP sait remettre en attente des mails déjà relayés. La voie d'extraction a été essayée de bout en bout contre OVH avant [6.2](006-02-reprise-des-donnees.md). Sur la machine, ce qui enverra le relais PHP de production vers Phoenix au J0 de [6.5](006-05-bascule-de-production.md) est prêt, sans être actif : jeton `php-prod`, `relay.env` de l'après-bascule, résolution locale de `api.mondomaine.fr`.

## Existant V1

- **Hébergement de l'API** : OVH Perso, déploiement par FTP, migrations à la main dans phpMyAdmin. Pas de SSH (à vérifier selon l'offre). La base `xxxxxx.mysql.db` n'est joignable que depuis l'hébergement (à vérifier, [`config.example.php`](../../../api/config.example.php)).
- **Configuration** : `config.php` est relu à chaque requête et validé par [`Settings.php`](../../../api/src/Settings.php), avec des messages en français (`« force_https » doit valoir true ou false`). Sections : `db`, `webhook`, `tokens`, `app`, `proxy`.
- **Pile de middlewares** ([`Kernel.php`](../../../api/src/Kernel.php)) : `ForceHttpsMiddleware`, ajouté en dernier, s'exécute en premier ; les trois routes du relais passent le filtre d'IP, le jeton, puis le nettoyage ; `GET` développeurs avec le jeton de liste, `DELETE` avec le jeton ; `/v1/app/assets/{name}`, puis le groupe `/v1/app` derrière `DashboardMiddleware`.
- **Pas de mode maintenance.** [`MaintenanceMiddleware.php`](../../../api/src/Middleware/MaintenanceMiddleware.php) lance `Maintenance::runIfDue()` après une requête acceptée du relais, au plus toutes les 15 minutes, avec la date notée dans `<storage_dir>/.maintenance` (MNT-01, MNT-02). Aucune bannière n'existe dans le Dashboard ([1.7](001-07-strategie-de-bascule-et-communication.md)).
- **Erreurs** : JSON sous `/v1` ; page HTML sous `/v1/app` ([`ErrorPage.php`](../../../api/src/Dashboard/ErrorPage.php)), où un code ≥ 500 donne « Erreur interne », dont le texte cite `var/log/api.log` (ERROR-PAGE) ; gabarits [`layout.php`](../../../api/templates/layout.php) et [`signin.php`](../../../api/templates/signin.php), qui a son propre bandeau.
- **Pas d'outil d'export.** `api/bin/` contient [`cleanup.php`](../../../api/bin/cleanup.php) et [`create-admin.php`](../../../api/bin/create-admin.php), outils CLI seulement : 404 depuis le web (MNT-06).
- **Schéma** : 17 tables `mailpit_*` ([`schema.sql`](../../../api/sql/schema.sql)) et 8 migrations datées dans `api/sql/migrations/`. Aucune table ne garde la trace des migrations appliquées.
- **Pièces** : fichiers `var/messages/<mailpit_id>/part-<PartID>` chez OVH, fichiers temporaires `.upload-<16 hex>` (DAT-PART-02), chemin contrôlé par une expression régulière (DAT-PART-07).
- **Relais PHP** : sur la machine depuis [2.2](002-02-reception-v1-sur-la-machine.md), Quadlet `mailpit-relay.container`, réseau `mailpit` (`10.89.25.0/24`), `/etc/mailpit/relay.env` en `0600` ([Partie 7](../../../docs/mailpit/07-relay.md)). Il joint `api.mondomaine.fr` par le DNS public, donc OVH ; ses requêtes sortent avec l'IP de la box, inscrite dans `webhook.allowed_ips`.
  - [`retry-failed.php`](../../../relay/bin/retry-failed.php) cherche `tag:relay-failed` par paquets de 100, retire ce seul tag, envoie `SIGUSR1` au processus 1 et affiche « %d mail(s) remis en attente. » ;
  - [`Worker.php`](../../../relay/src/Worker.php) pose `relayed` et garde les autres tags (Q-03) ; `PUT /api/v1/tags` de Mailpit remplace la liste entière ; Mailpit garde une copie 7 jours (Q-05).
- **SDK** : 2 relances, `Retry-After` suivi jusqu'à 2 minutes ; il relance sur `503` ([sdk/README.md](../../../sdk/README.md#relances-délais-et-annulation)).

## Travail à réaliser

1. **Modes de service.** Nouvelle section de `config.example.php`. Absente, le mode vaut `normal`, sans effet de bord à la mise à jour (contrairement à MNT-09).

   ```php
   'service' => [
       'mode'        => 'normal',  // 'normal', 'read-only' ou 'closed'
       'retry_after' => 120,       // secondes, de 1 à 3600
       'message'     => '',        // bannière du Dashboard, 300 caractères au plus
   ],
   ```

   - Validation dans `Settings.php`, au style V1 : `« service.mode » doit valoir normal, read-only ou closed`.
   - Nouveau `App\Middleware\ServiceModeMiddleware`, ajouté juste avant `ForceHttpsMiddleware` pour s'exécuter juste après lui. Il ne lit ni le corps ni la base : la connexion PDO paresseuse (DAT-CNX-01) n'est pas ouverte.
   - **`read-only`** : `GET` et `HEAD` servis, les sessions ouvertes continuent de lire ; `POST /v1/app/signout` permis ; toute autre requête reçoit `503` + `Retry-After`, y compris la connexion et les routes du relais (code passager : le mail reste dans Mailpit). Aucune écriture dans les données exportées : l'authentification des jetons `mpt_` ([`TokenRepository.php`](../../../api/src/Persistence/TokenRepository.php)) ne met plus à jour `last_used_at`. Le seau de requêtes n'écrit que `rate_remaining` et `mailpit_token_refill`, hors de l'export. `bin/cleanup.php`, en ligne de commande, échappe à ce mode : sa tâche planifiée, si elle existe, est désactivée à J-2 de [6.5](006-05-bascule-de-production.md).
   - **`closed`** : tout reçoit `503` + `Retry-After`, sauf la route d'export (point 2) et `/v1/app/assets/…`.
   - **Corps** : sous `/v1`, `{"message":"503 Service Unavailable"}`, le corps de nginx quand Phoenix est arrêté ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; sous `/v1/app`, page d'`ErrorPage` titrée « Maintenance en cours », avec `service.message` échappé.
   - **Bannière** : si `service.message` n'est pas vide, elle s'affiche en tête de `layout.php` et de `signin.php`, dans tous les modes, donc dès l'annonce de J-7.
   - **Journal** : une ligne `[service] 503 <méthode> <chemin>` par refus, sans la chaîne de requête.
2. **Export des tables**, classe partagée `App\Export\TableExporter` :
   - **tables** : les 14 tables de données, sans la colonne `rate_remaining` (remise à NULL par 6.2) ; ni `login_attempts`, ni `token_refill`, ni `health_pings` ;
   - **format** : un dossier avec `manifest.json` et `<table>.jsonl`, une ligne JSON par rang, noms de colonnes MySQL inchangés (la correspondance est l'affaire de 6.2). `DATETIME(6)` en chaîne UTC `AAAA-MM-JJ HH:MM:SS.ffffff` (connexion en `+00:00`, DAT-CNX-03) ; colonnes `JSON` en texte brut ; `NUL` écrit `\u0000` ; UTF-8 invalide en base64 sous `<colonne>:b64`, position listée dans le manifeste ;
   - **manifeste** : date de l'export en UTC (la date de coupure de la rétention en 6.2), mode de service, drapeau `gel` (vrai en `read-only` et en `closed`), version de MySQL ; signature du schéma lue dans `information_schema`, une colonne ou une table témoin par migration (par exemple `mailpit_messages.truncated` pour `2026-11-message-truncated.sql` ; aussi `rate_remaining`, `cleared`, `ip_key`, les tables `mailpit_users`, `mailpit_login_blocks`, `mailpit_token_refill` et `mailpit_health_pings`), l'absence des tables disparues (`mailpit_admins`, `mailpit_user_addresses`, `mailpit_token_addresses`), `mailpit_tokens.list_id` et `created_by` en `NOT NULL`, `fk_tokens_created_by` en `CASCADE` (inventaire 04, §8) ; par table, `rows`, `max_id` et SHA-256 du fichier ; `max_age_days`, `max_messages`, `rate_limit` ; nombre et somme des tailles des pièces `stored`. Ni `db`, ni `webhook.token` ;
   - **cohérence** : `START TRANSACTION WITH CONSISTENT SNAPSHOT` pour le CLI ; la route, paginée, n'a pas d'instantané. Seul un export pris en `read-only` ou en `closed`, quand plus rien n'écrit dans les tables exportées, porte `gel: true` ;
   - **CLI** `php bin/export.php <dossier> [--tables=config|all]` : 404 depuis le web ; fichiers en `0600` sous `var/export/`, protégé par [`var/.htaccess`](../../../api/var/.htaccess) ; lancé par une tâche planifiée OVH (fréquence, durée maximale et PHP en CLI à vérifier), ou en local contre un MySQL 8.4 chargé d'une sauvegarde OVH (voie de secours) ;
   - **route** `GET /v1/export` (le manifeste) et `GET /v1/export/{table}?after=<clé>&limit=<n>` : `application/x-ndjson`, en-têtes `X-Export-Last-Id` et `X-Export-More: 0|1` ; bornée par un budget d'octets et par `max_execution_time` (à vérifier sur OVH) ; pagination sur `id`, ou sur `message_id` pour `mailpit_message_recipients`, afin que tous les destinataires d'un mail tiennent dans la même page ; petites tables à clé composée en une réponse ;
   - nouvelle section `export` de `config.php`, validée par `Settings.php` : `enabled` (défaut `false`) et `allowed_ips` (liste vide = tout refusé, comme `webhook.allowed_ips`). Route déclarée seulement si `export.enabled` vaut `true`, sinon `404` comme une route inconnue ; filtre `export.allowed_ips` (`IP_DU_SERVEUR`, l'IP de la box), puis jeton `webhook.token` dans `Authorization` ; `?token=` est ignoré (AUTH-03).
3. **Rapatriement**, script `v2/api/deploy/reprise/pull-v1`, lancé sur la machine :
   - `pull-v1 tables <dossier> [--tables=config|all] [--ip <IP>]` : `curl --fail` sur la route, boucle tant que `X-Export-More` vaut 1, vérifie comptages et SHA-256 du manifeste pour les tables copiées (`--tables` a le même sens que pour le CLI). `--ip` passe `--resolve api.mondomaine.fr:443:<IP>` à `curl` : après le J0 de [6.5](006-05-bascule-de-production.md), la machine résout `api.mondomaine.fr` vers elle-même, et l'export de clôture vise `IP_OVH` ;
   - `pull-v1 fichiers <dossier>` : `lftp -e "mirror --only-newer --delete --parallel=4 --exclude-glob .upload-* --exclude-glob .maintenance <dossier des pièces V1> <dossier>/messages"` (motifs d'exclusion dans les sous-dossiers à vérifier ; un fichier `.upload-` copié par erreur est ignoré par 6.2), en SFTP si OVH le permet, sinon en FTPS forcé (à vérifier) ; copie complète d'abord, puis delta pendant le gel ;
   - utilisateur FTP dédié, limité au dossier des pièces si l'offre le permet (à vérifier), sinon le compte principal ; supprimé en [6.7](006-07-retrait-d-ovh.md). Identifiants dans un fichier `0600` hors du dépôt ; dossiers de travail en `0700` (R1).
4. **Rejeu du relais**, `relay/bin/replay.php`, calqué sur `retry-failed.php` :
   - `--since <AAAA-MM-JJTHH:MM:SSZ>` : recherche Mailpit `tag:relayed after:<AAAA-MM-JJ>` (granularité au jour, à vérifier), puis filtre sur `Created` ≥ la date ;
   - `--ids-from-stdin` : un ID Mailpit par ligne ; `--dry-run` : compte sans rien changer ;
   - retire le seul tag `relayed` en renvoyant la liste des autres tags, puis envoie `SIGUSR1` ; affiche « %d mail(s) remis en attente, %d introuvable(s). » (copie expirée, Q-05).
5. **Essai sur OVH**, au créneau de R10, noté dans un journal au format R11 :
   - `nc -z -w 5 xxxxxx.mysql.db 3306` depuis la machine : on attend un refus ; s'il est ouvert, on le note, sans changer de voie ;
   - extraction complète (route puis `lftp`), comptages du manifeste comparés à `SELECT COUNT(*)` dans phpMyAdmin ; durées de l'export, de la copie complète et du delta après une heure ;
   - modes : 2 minutes en `read-only`, puis en `closed`, puis retour à `normal`. On vérifie de l'extérieur que `503` et `Retry-After` traversent la couche web d'OVH (à vérifier), et on mesure le délai entre l'envoi FTP de `config.php` et son effet (OPcache, à vérifier) ;
   - voie de secours : sauvegarde de la base téléchargée depuis l'espace client (à vérifier), puis `bin/export.php` contre un `mysql:8.4` local.
6. **Livraison de la V1** : par FTP ([README](../../../api/README.md)), image du relais reconstruite ; depuis un commit étiqueté `v2-jalon-6-rcN`, numéro suivant de la série des candidates (R6), noté au journal (R11). `v1-final` n'est posée qu'en [10.4](010-04-retrait-du-code-v1.md) : [6.3](006-03-procedure-de-retour-arriere.md) compare donc son code de répétition à cette étiquette. `config.php` de production : `service.mode = normal`, `export.enabled = false` hors des extractions.
7. **Préparation sur la machine**, après [3.10](003-10-deploiement-et-instance-de-production.md). Rien n'est activé avant le J0 de 6.5 :
   - **jeton `php-prod`** ([D23](001-01-decisions-architecture.md)) : tiré par `openssl rand -hex 32`, ajouté sous ce libellé au secret `API_RELAY_TOKENS` de l'instance `amnesic-api`, migrée et arrêtée depuis 3.10 ;
   - **`/root/bascule-jalon-6/relay.env.phoenix`** (`0600`, dossier en `0700`) : copie de `relay.env` avec ce jeton dans `RELAY_API_TOKEN` et `RELAY_LABEL=php-prod`, qui nomme le relais sur la page Statut et devient le champ `label` des mails relayés après le J0 (EC-32 du registre de [1.3](001-03-specification-du-contrat-v1.md)) ; `RELAY_API_URL` reste `https://api.mondomaine.fr` ;
   - **résolution locale** (pas de hairpin NAT, [2.3](002-03-box-dns-et-resolution-locale.md)) : drop-in `api-phoenix.conf` pour `mailpit-relay.container.d/`, avec `[Container]` et `AddHost=api.mondomaine.fr:host-gateway` (version de Podman à vérifier ; repli : IP locale fixe de la machine, jamais `IP_DU_SERVEUR`, comme la préproduction en 3.9), et ligne `/etc/hosts` de l'hôte vers la même IP locale. Les drop-ins `.container.d` sont à vérifier sur le Podman de Debian 13 ; repli : copie complète du `.container`, l'original rangé dans le kit de [6.3](006-03-procedure-de-retour-arriere.md). Les deux attendent dans `/root/bascule-jalon-6/` : posés trop tôt, un `daemon-reload` enverrait le relais vers une instance arrêtée ;
   - **adresse du relais vue par Phoenix** : le réseau `mailpit` (`10.89.25.0/24`), prévu pour `API_RELAY_ALLOWED_IPS`, à confirmer à J-1 par la ligne `[ip-filter]` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)).

## Comportements à préserver

| V1 | Après 6.1 | Écart (registre [1.3](001-03-specification-du-contrat-v1.md)) |
|---|---|---|
| Toutes les réponses en mode normal | Identiques : `contract-v1` vert | — |
| Mise à jour sans section `service` | Mode `normal`, aucun effet de bord | — |
| `MaintenanceMiddleware` = nettoyage déclenché par le relais | Inchangé ; le nouveau middleware a un autre nom | — |
| `503` passager pour le relais, relancé par le SDK | Mail gardé dans Mailpit ; SDK relancé selon `Retry-After` | — |
| Erreurs JSON sous `/v1`, HTML sous `/v1/app` | `503` JSON au corps de nginx ; page « Maintenance en cours » | Nouveau, visible pendant le gel seulement |
| Outils CLI : `404` depuis le web | `bin/export.php` aussi | — |
| Jeton seulement dans `Authorization` (AUTH-03) | Route d'export aussi | — |
| Tags Mailpit autres que `relayed` gardés (Q-03) | `replay.php` les garde | — |
| Relais PHP : `relay.env` et Quadlet de la V1 | Inchangés jusqu'au J0 de 6.5 ; fichiers de l'après-bascule en attente | — |

## Tests

- **PHPUnit, job `api` de [tests.yml](../../../.github/workflows/tests.yml)** :
  - `tests/Http/ServiceModeTest.php`, sur le modèle de [`ForceHttpsTest.php`](../../../api/tests/Http/ForceHttpsTest.php). `read-only` : `GET /v1/messages` avec un `mpt_` → 200 sans changement de `last_used_at` ; `DELETE` → `503` + `Retry-After: 120` ; `POST /v1/messages` du relais → `503` ; déconnexion permise ; connexion et formulaires → page « Maintenance en cours » ; bannière présente. `closed` : tout répond `503` ; export → 200 avec jeton et IP, 401 sans jeton, 403 hors liste ; aucune connexion PDO ouverte ;
  - deux exports pris en `read-only`, avec des `GET` développeurs entre les deux (seau entamé), ont des `.jsonl` identiques octet pour octet ; seule la date du manifeste change ;
  - [`SettingsTest.php`](../../../api/tests/Unit/SettingsTest.php) : mode, `retry_after` et message invalides donnent leurs messages en français ;
  - `tests/Integration/ExportTest.php`, sur la base MySQL de CI : comptages, `max_id` et SHA-256 ; `\u0000` conservé ; dates UTC à 6 décimales ; valeur `:b64` ; signature du schéma ; pagination de la route identique, octet pour octet, à la sortie du CLI.
- **Job `relay`** : `tests/ReplayTest.php` avec [`mailpit-router.php`](../../../relay/tests/Fixtures/mailpit-router.php) : `--since`, `--ids-from-stdin`, `--dry-run`, autres tags gardés, ID introuvable compté.
- **Suite de contrat** : `contract-v1` reste verte ([1.4](001-04-suite-de-contrat-executable.md)).
- **Manuel** : essai du point 5 sur OVH ; sur la machine, `podman secret ls` montre le secret de `amnesic-api` sans sa valeur, et `stat` les modes du point 7. Le drop-in est essayé en préproduction en [6.4](006-04-recette-de-preproduction.md).

## Critères d'acceptation

- [ ] Les jobs `api` et `relay` et `contract-v1` sont verts, avec les nouveaux tests.
- [ ] Sur OVH, de l'extérieur, `curl -si -X DELETE 'https://api.mondomaine.fr/v1/addresses?address=x'` en mode `closed` renvoie `503` et `Retry-After: 120`. Le délai d'effet après l'envoi FTP est noté.
- [ ] Une extraction complète de la production a été faite : comptages du manifeste égaux à ceux de phpMyAdmin ; nombre de fichiers égal au nombre de pièces `stored` ; SHA-256 de 20 pièces tirées au hasard égaux aux valeurs en base.
- [ ] Les durées d'export, de copie complète et de delta sont notées pour [6.2](006-02-reprise-des-donnees.md). La voie de secours a été essayée une fois.
- [ ] Sur la préproduction, `replay.php --dry-run --since` donne le nombre attendu ; un vrai rejeu renvoie les mails, et l'API répond `duplicate`.
- [ ] La production tourne en `normal` avec `export.enabled = false`.
- [ ] Sur la machine, `php-prod` est dans le secret de `amnesic-api` ; `relay.env.phoenix`, le drop-in et la ligne `/etc/hosts` attendent dans `/root/bascule-jalon-6/` ; `relay.env` et le Quadlet du relais sont encore ceux de la V1.

## Points d'attention

- Inconnues d'OVH à lever par l'essai du point 5 (à vérifier) : SSH et SFTP, tâches planifiées, `max_execution_time` et `memory_limit`, revalidation d'OPcache, `503` réécrit par la couche web d'OVH, téléchargement des sauvegardes.
- > 🔒 La route d'export est une nouvelle surface d'attaque. Elle est désactivée par défaut et ouverte seulement le temps d'une extraction : passages de `check-v1` de [6.2](006-02-reprise-des-donnees.md) (point 9), répétitions, gel et export de clôture de [6.5](006-05-bascule-de-production.md). Chaque export rapatrié est effacé après usage (R1). Elle disparaît avec OVH en [6.7](006-07-retrait-d-ovh.md). `users.jsonl` (hachés bcrypt) et `tokens.jsonl` (empreintes) sont des données de production (R1).
- En `read-only`, seules les données non exportées changent encore (`rate_remaining`, `mailpit_token_refill`) : l'export de clôture de 6.5 doit être identique à celui de T0, une fois la tâche planifiée de `cleanup.php` désactivée. La connexion est refusée pendant le gel : elle écrirait des tentatives et des blocages.
- Ne pas appeler le nouveau mode « maintenance » dans le code : le nom est déjà pris par le nettoyage.
- Podman peut recopier le `/etc/hosts` de l'hôte dans les conteneurs (`base_hosts_file`, à vérifier) : la ligne de l'hôte vise donc l'IP locale fixe, jamais `127.0.0.1`, qui mènerait le conteneur à lui-même ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
- La valeur du jeton `php-prod` n'existe qu'à deux endroits : le secret Podman et `relay.env.phoenix`. Elle n'apparaît dans aucune commande, aucun journal, aucun ticket.
