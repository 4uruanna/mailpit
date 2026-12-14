# API webhook Mailpit

Petite API **PHP 8.5 / Slim 4 / MySQL 8.4** pour un hébergement **OVH Perso**. Elle reçoit chaque mail arrivé dans Mailpit et l'enregistre : le message en base MySQL, les pièces jointes en fichiers.

Elle comprend aussi :

- un **Dashboard** (`/v1/app/…`) : les **super administrateurs** y voient tous les mails, gèrent les comptes et les organisations, et suivent la connexion du relais (page **Statut**) ; les **membres**, inscrits depuis `/v1/app/signup` puis validés par un super administrateur, y voient les mails que leur ouvrent leurs organisations et leurs équipes ;
- des **organisations**, **équipes** et **listes de mails** : une organisation possède un ou plusieurs domaines (`acme.mail.amnesic.dev`, `fly.gutilabcloud.com`…), chaque équipe y réserve un préfixe (`qa-*@…`), et ses membres s'abonnent aux listes créées par ses managers. Voir [Organisations, équipes et listes](#organisations-équipes-et-listes) ;
- des **jetons développeurs** : chacun est créé pour une liste, sur sa page, par un compte qui voit son équipe, et lit (et supprime) par l'API les mails des adresses de la liste, ou que couvrent ses **motifs** (`monapp-*@acme.mail.amnesic.dev` : toutes les adresses qui commencent par `monapp-`).

```
relais (serveur Mailpit) ── 1. POST /v1/messages                     mail en JSON ──► table mailpit_messages
        Authorization:  ◄── réponse : pièces attendues ("missing")
        Bearer <jeton>  ── 2. POST /v1/messages/{id}/part/{partId}   une requête par pièce ──► var/messages/{id}/…
                        ◄── réponse : "complete": true quand tout est enregistré  + table mailpit_parts
                        ── POST /v1/health toutes les 30 s   ping de santé ──► table mailpit_health_pings (page Statut)

développeurs ── GET /v1/messages, GET /v1/messages/{id}…  jeton « mpt_… » créé sur la page d'une liste
super administrateurs ── https://api.amnesic.dev/v1/app/signin  Dashboard (identifiant + mot de passe)
membres ──────────────── https://api.amnesic.dev/v1/app/signup  inscription, puis validation par un super administrateur
```

Quatre sortes d'accès :

| Qui | Comment | Peut |
|---|---|---|
| **Relais** | IP dans `webhook.allowed_ips` (sinon `403`) **et** jeton `webhook.token` (sinon `401`). Ce jeton est configuré des deux côtés : dans `config.php` ici, et dans `RELAY_API_TOKEN` côté relais | **Seul** à pouvoir envoyer des mails et des pings de santé (`POST`). Peut aussi lire tous les mails (`GET /v1/messages` et `GET /v1/messages/{id}`) |
| **Développeurs** | Jeton `mpt_…` créé sur la page d'une liste du Dashboard, par un compte qui voit son équipe, depuis n'importe quelle IP | Lire et supprimer les mails des adresses de la liste du jeton, ou couvertes par ses motifs (`monapp-*@…`). Le jeton suit son créateur : il est supprimé quand celui-ci ne voit plus l'équipe |
| **Super administrateurs** | Identifiant et mot de passe (table `mailpit_users`, rôle `admin`), depuis n'importe quelle IP. Sur 24 heures : 5 échecs pour un identifiant depuis une même adresse le bloquent 72 heures depuis cette adresse, 30 échecs depuis une adresse la bannissent | Voir et supprimer tous les mails ; créer et supprimer les organisations, leur attribuer des domaines ; tout ce que peuvent les administrateurs d'organisation, dans toutes (jetons de liste compris) ; valider les inscriptions, changer le rôle d'un compte, réinitialiser son mot de passe, le supprimer |
| **Membres** | Identifiant et mot de passe (table `mailpit_users`, rôle `member`), comme les super administrateurs, mais seulement une fois leur inscription validée | Rien tant qu'ils n'appartiennent à aucune organisation. Dans une organisation, selon leur rôle (**administrateur d'organisation**, **manager d'équipe**, **membre d'équipe**) : voir les mails de ses domaines, du préfixe de leur équipe ou des listes auxquelles ils sont abonnés, et créer un jeton pour une liste |

Le mail complet est envoyé par le [relais](../relay/README.md), installé sur le serveur Mailpit ([Partie 7 du tutoriel](../docs/mailpit/07-relay.md)) : en-têtes, texte, HTML, pièces jointes et images intégrées. Le relais ne garde rien de son côté : il ne considère un mail comme livré que lorsque l'API répond `"complete": true`.

> ⚠️ Le relais est le **seul** moyen d'alimenter l'API. Le webhook **direct** de Mailpit (sans relais) est refusé (`401`) : Mailpit ne sait pas ajouter d'en-tête, et l'API n'accepte le jeton que dans l'en-tête `Authorization`, jamais dans l'URL, où il apparaîtrait dans les logs d'accès de l'hébergement. Voir l'[étape 5](#5-configurer-mailpit).

> 🔒 Tout passe en **HTTPS** : une page demandée en `http://` est redirigée vers `https://`, et toute autre requête en clair (`POST`, `DELETE`…) est refusée (`403`). Voir [HTTPS obligatoire](#https-obligatoire).

## Arborescence

```
api/
├── .htaccess            # redirige vers HTTPS, puis tout vers public/, et bloque les fichiers sensibles
├── .ovhconfig           # version de PHP sur l'hébergement OVH
├── config.example.php   # modèle de configuration → à copier en config.php
├── composer.json / composer.lock
├── phpunit.xml.dist     # configuration des tests automatisés (PHPUnit)
├── bin/
│   ├── create-admin.php # prépare la requête SQL qui crée un administrateur
│   └── cleanup.php      # lance le nettoyage à la main (facultatif, voir « Rétention »)
├── public/
│   ├── .htaccess        # HTTPS (redirection, HSTS) et contrôleur frontal Slim
│   └── index.php
├── sql/
│   ├── schema.sql       # tables MySQL, à importer une fois
│   └── migrations/      # mises à jour d'une base créée avec une version précédente
├── src/                 # code de l'API
├── templates/           # pages HTML du Dashboard (dont error.php : pages d'erreur, status.php : page Statut)
│   └── assets/          # feuille de style (design system), script et police Inter du Dashboard
├── tests/               # tests automatisés (voir « Tests automatisés »), inutiles sur l'hébergement
├── var/log/             # logs (accessible en écriture) : api.log, son archive api.log.1
│                        # (rotation à 10 Mo) et api.log.lock (verrou de la rotation)
├── var/messages/        # pièces jointes et images intégrées, un dossier par mail (accessible en écriture),
│                        # et .maintenance : date du dernier nettoyage
└── vendor/              # généré par composer install, à envoyer en FTP
```

## Routes

### Relais

Elles exigent le jeton du relais, dans l'en-tête `Authorization: Bearer <jeton>` **uniquement**. Un `?token=<jeton>` dans l'URL est ignoré : sans en-tête valide, la réponse est `401`, et un avertissement est écrit dans `var/log/api.log` (sans la valeur du jeton). Et l'appel doit venir d'une IP de `webhook.allowed_ips`.

| Méthode | URL | Réponse |
|---|---|---|
| `POST` | `/v1/messages` | Corps : le mail en JSON (voir ci-dessous).<br>`201 {"status":"created", "id":"…", "complete":false, "missing":["2","1.3"], "too_large":["4"]}` : message enregistré<br>`200 {"status":"updated"\|"duplicate", …}` : déjà reçu (même ID Mailpit), complété si besoin<br>`413 {"error":"…", "max_body_size":8388608}` : plus gros que la limite (en octets), le relais renvoie une version **tronquée** (voir [Mails trop volumineux](#mails-trop-volumineux--tronqués-par-le-relais))<br>`400` JSON invalide · `415` pas du JSON · `422` champ invalide |
| `POST` | `/v1/messages/{id}/part/{partId}` | Corps : le contenu brut de la pièce (`Content-Type: application/octet-stream`), avec l'en-tête `X-Content-SHA256` (empreinte SHA-256 en hexadécimal).<br>`201 {"status":"stored", "complete":true, "missing":[], …}` : pièce enregistrée<br>`200 {"status":"already-stored", …}` : déjà reçue<br>`404` message ou pièce inconnus (ou mail supprimé pendant l'envoi : la pièce reçue est effacée) · `409` pièce `too_large`, ou déjà reçue avec un autre contenu · `413` au-delà de la limite · `415` mauvais Content-Type · `422` empreinte absente ou différente |
| `POST` | `/v1/health` | Ping de santé, envoyé par le relais toutes les 30 secondes (voir [Page Statut](#page-statut)). Corps JSON, chaque champ entier ou `null` : `{"latency_ms":85, "pending":0, "failed":2}` (latence du ping précédent en ms, mails en attente et refusés dans Mailpit), 4 Ko au plus. En-tête `Mailpit-Label` facultatif.<br>`200 {"status":"ok", "time":"2026-11-09T08:31:20.474Z"}` : ping enregistré (heure de l'API, UTC)<br>`400` JSON invalide · `413` trop volumineux · `415` pas du JSON · `422` champ invalide (nombre négatif, décimal, texte…) |

Pour les trois : `403` IP non autorisée (vérifiée en premier) · `401` jeton absent ou faux · `500` erreur serveur (base injoignable…).

Après une requête acceptée du relais (un mail, une pièce ou un ping de santé), l'API fait son [nettoyage](#rétention--7-jours-et-4096-mails-au-plus) si le dernier date de plus de 15 minutes. La réponse n'en dépend pas : une erreur de nettoyage est seulement écrite dans le log.

Pour toutes les routes (relais, développeurs, Dashboard) : en `http://`, `301` vers la même URL en `https://` pour `GET` et `HEAD`, `403 {"error":"HTTPS obligatoire : renvoyez la requête en https://"}` pour les autres méthodes, avant toute autre vérification. Voir [HTTPS obligatoire](#https-obligatoire).

### Développeurs

Elles exigent un jeton développeur, créé sur la page d'une liste du Dashboard : en-tête `Authorization: Bearer mpt_…` (jamais dans l'URL). Le jeton ne voit que les mails dont l'un des destinataires (`To`, `Cc` ou `Bcc`) est une des adresses de sa liste, ou correspond à l'un de ses [motifs](#motifs--monapp-mailamnesicdev) (`monapp-*@…`). Détail et exemples : [Jetons développeurs](#jetons-développeurs).

| Méthode | URL | Réponse |
|---|---|---|
| `GET` | `/v1/messages` | Les mails de ses adresses, du plus récent au plus ancien, en **résumé** (adresses, sujet, extrait, dates, pièces jointes), **sans leur corps**. 5 par défaut.<br>Paramètres : `address`, `limit` (25 au maximum), `offset` ou `page`, `since` (reçus après cette date), `wait` (attendre un mail complet, 60 s au plus : voir [Attendre un mail](#attendre-un-mail--wait-et-since)).<br>`200 {"total":…, "count":…, "limit":5, "offset":0, "page":1, "messages":[…]}` (avec `wait` : plus `"waited_ms"`)<br>`400` paramètre invalide · `403` adresse (ou motif) qui n'est pas dans la liste du jeton |
| `GET` | `/v1/messages/{id}` | Un mail **complet** : les champs de la liste, plus son corps (`text`, `html`) et ses en-têtes (`headers`).<br>`200 {"id":"…", …, "text":"…", "html":"…", "headers":{…}}` · `404` mail inconnu, ou reçu par aucune de ses adresses |
| `DELETE` | `/v1/messages/{id}` | Supprime ce mail.<br>`200 {"id":"…", "deleted":true}` · `404` mail inconnu, ou reçu par aucune de ses adresses |
| `GET` | `/v1/addresses` | Les adresses et les motifs de sa liste, avec leur nombre de mails.<br>`200 {"count":2, "addresses":[{"address":"alice@test.mondomaine.fr", "messages":3, "pattern":false}, …]}` |
| `DELETE` | `/v1/addresses?address=…` | Supprime tous les mails reçus par cette adresse (elle reste dans la liste), ou par les adresses que couvre ce motif de la liste.<br>`200 {"address":"…", "deleted":3}` · `400` `address` absent, ou motif invalide · `403` adresse (ou motif) qui n'est pas dans la liste du jeton |

Pour toutes : `401` jeton absent, inconnu ou supprimé (par un manager de la liste, par son créateur, ou parce que son créateur ne voit plus l'équipe) · `429` plus de **120 requêtes** pour ce jeton depuis la dernière recharge, **toutes les 2 minutes** (par défaut, réglable avec `tokens.rate_limit` dans `config.php`), avec l'en-tête `Retry-After` (en secondes, jusqu'à la recharge) : voir [Limite de requêtes](#limite-de-requêtes--120-par-jeton-toutes-les-2-minutes).

`GET /v1/messages` et `GET /v1/messages/{id}` acceptent aussi le **jeton du relais**, depuis les IP de `webhook.allowed_ips` uniquement (sinon `403`) : il voit alors tous les mails. Pratique pour les tests depuis le serveur Mailpit ([Partie 8](../docs/mailpit/08-tests-relay-api.md)).

### Dashboard

Pages HTML pour les super administrateurs et les membres, dans un navigateur. Voir [Dashboard](#dashboard-1). La colonne **Accès** dit qui peut ouvrir la page : **tous** (sans compte), **connecté** (super administrateur ou membre), **admin** (super administrateurs seulement ; `403` « Accès refusé » pour un membre), **organisation**, **équipe** (comptes de cette organisation ou de cette équipe, et super administrateurs ; `404` pour les autres : voir [Organisations, équipes et listes](#organisations-équipes-et-listes)).

| URL | Accès | Page |
|---|---|---|
| `/v1/app/signin` | tous | Connexion |
| `/v1/app/signup` | tous | Inscription : crée un compte membre **en attente**, qui ne peut se connecter qu'une fois validé par un administrateur |
| `/v1/app` | connecté | **Accueil** : vue d'ensemble du compte (ses organisations et leurs équipes, ses abonnements, ses derniers mails, avec un lien vers tous). Page d'arrivée après la connexion |
| `/v1/app/docs` | connecté | **Documentation**, sommaire : trois parcours (« Je découvre le Dashboard », « J'écris des tests automatisés », « J'administre une organisation »), puis les chapitres par partie (**Le Dashboard**, **L'API et les tests automatisés**), chacun avec ses sections |
| `/v1/app/docs/{chapitre}` | connecté | Un chapitre de la documentation, sur sa propre page : `prise-en-main`, `roles`, `organisations`, `jetons`, `api` (routes, avec des exemples `curl` à l'URL de l'instance, et erreurs), `attendre`, `sdk`. Sommaire de la page (« Sur cette page »), chapitres précédent et suivant. `404` pour un chapitre inconnu. Chaque chapitre a son entrée sous **Documentation**, dans la barre latérale |
| `/v1/app/account` | connecté | **Mon compte** (clic sur votre identifiant, dans le header) : rôle, changement de mot de passe (`POST /v1/app/account/password`). Seule page ouverte avec un mot de passe provisoire |
| `/v1/app/messages` | connecté | **Mails** (lien **Tous les mails** de l'Accueil), 50 par page : tous pour un super administrateur ; pour un membre, ceux des listes auxquelles il est abonné, du préfixe des équipes dont il est manager et des domaines des organisations dont il est administrateur. Filtres : adresses destinataires (`?address[]=…`, plusieurs possibles), ordre (`?sort=asc` : du plus ancien au plus récent), page (`?page=2`). La liste s'actualise toute seule toutes les 5 secondes (`?auto=1`, voir [Dashboard](#dashboard-1)) |
| `/v1/app/messages/{id}` | connecté | Un mail, en onglets : **Mail** (par défaut ; version HTML, `?view=text` pour le texte), **Pièces jointes** (`?tab=attachments`), **En-têtes** (`?tab=headers`) |
| `/v1/app/messages/{id}/html` | connecté | Corps HTML du mail seul, isolé (affiché dans la page précédente) |
| `/v1/app/messages/{id}/parts/{partId}` | connecté | Téléchargement d'une pièce jointe ou d'une image intégrée |
| `/v1/app/messages/delete` (`POST`) | connecté | Supprime les mails cochés dans la liste, puis ramène à la page d'où l'on vient (champ `back` : **Mails**, une organisation, une équipe ou une liste, avec ses filtres ; tout autre chemin ramène à **Mails**) |
| `/v1/app/messages/{id}/delete` (`POST`) | connecté | Supprime un mail, puis ramène à la page d'où il a été ouvert (champ `back`, comme ci-dessus) |
| `/v1/app/assets/{fichier}` | tous | Fichiers statiques du Dashboard, servis depuis `templates/assets/` : `dashboard.css` (design system), `dashboard.js` (confirmations, sélection, thème clair / sombre, menu sur mobile, copie, recherche dans le filtre des adresses, actualisation des listes de mails), police Inter (`.woff2`). Les pages les demandent avec leur version (`?v=…`, empreinte du contenu) : mis en cache un an, rechargés dès qu'ils changent. N'ouvrent pas de session |
| `/v1/app/organizations` | admin | **Administration › Organisations** : toutes les organisations de l'instance, avec votre rôle dans chacune ; création (`POST`). Les organisations dont vous êtes membre sont aussi dans la barre latérale |
| `/v1/app/organizations/{id}` | organisation | Page d'une organisation, en onglets : **Mails** (par défaut : ceux de ses domaines que le compte voit, avec les filtres de **Mails**), **Équipes** (`?tab=teams` : toutes pour ses administrateurs, sinon celles du compte) |
| `/v1/app/organizations/{id}/settings` | organisation (ses administrateurs) | **Paramètres** de l'organisation, en onglets : **Domaines** (par défaut ; `POST …/domains`, `POST …/domains/delete`, super administrateur), **Membres** (`?tab=members` : membres et rôles, `POST …/members`, `…/members/role`, `…/members/delete`), **Équipes** (`?tab=teams` : création, `POST …/teams`, et lien **Renommer** vers les paramètres de chaque équipe). Suppression (`POST …/delete`, super administrateur), au-dessus des onglets. `403` pour un membre de l'organisation qui n'en est pas administrateur. Chaque formulaire ramène à son onglet (une organisation créée ouvre l'onglet **Membres**, pour y ajouter son premier administrateur) ; la création d'une équipe mène à sa page, la suppression de l'organisation à **Administration › Organisations** |
| `/v1/app/teams/{id}` | équipe (ses membres, et les administrateurs de l'organisation) | Page d'une équipe, en onglets : **Mails** (par défaut : ceux de son préfixe que le compte voit), **Listes** (`?tab=lists` ; création : `POST …/lists`, manager), **Membres** (`?tab=members` : `POST …/members`, `…/members/delete`, manager ; `…/members/role`, administrateur de l'organisation), **Paramètres** (`?tab=settings`, administrateurs de l'organisation : nom, `POST …/rename`, et préfixe, qui ne change pas). Suppression (`POST …/delete`, administrateur de l'organisation) |
| `/v1/app/lists/{id}` | équipe | Page d'une liste, en onglets : **Mails** (par défaut : ceux de ses adresses et motifs que le compte voit), **Adresses** (`?tab=addresses`), **Jetons** (`?tab=tokens`). Adresses et motifs (`POST …/addresses`, `…/addresses/delete`, manager), abonnement (`POST …/subscribe`, `…/unsubscribe`, membres de l'équipe), jetons de la liste, les seuls jetons développeurs (`POST …/tokens`, tout compte qui voit l'équipe ; `POST …/tokens/{tokenId}/delete`, son créateur ou un manager ; un jeton est aussi supprimé quand son créateur ne voit plus l'équipe), suppression (`POST …/delete`, manager) |
| `/v1/app/organizations/{id}/messages/{messageId}`, `/v1/app/teams/{id}/messages/{messageId}`, `/v1/app/lists/{id}/messages/{messageId}` | organisation, équipe | Un mail ouvert depuis la page d'une organisation, d'une équipe ou d'une liste : la même page que `/v1/app/messages/{id}`, dont le fil d'Ariane garde ce chemin (« Acme › QA › Inscriptions › Sujet »). `404` pour un mail hors de cette page, même si le compte le voit ailleurs |
| `/v1/app/users` | admin | **Utilisateurs** : comptes, inscriptions en attente en tête de liste |
| `/v1/app/users/{id}` | admin | Détail d'un compte : valider (`POST …/approve`), refuser ou supprimer (`POST …/delete`), changer le rôle (`POST …/role`), réinitialiser le mot de passe (`POST …/password`) |
| `/v1/app/status` | admin | **Statut** : connexion du relais sur les dernières 24 heures (voir [Page Statut](#page-statut)) |

Toute autre URL renvoie `404`. Les erreurs (`404`, `405`, `500`…) ont deux formes, selon l'URL :

| URL | Réponse d'erreur |
|---|---|
| `/v1/app` et tout ce qui est en dessous, même une URL inconnue | Page HTML du Dashboard (`templates/error.php`), avec le bon code : « Page introuvable » ou le message précis (« Mail inconnu. », « Jeton inconnu. », « Compte inconnu. », « Organisation inconnue. », « Équipe inconnue. », « Liste inconnue. »), « Accès refusé » (`403`, page réservée aux super administrateurs, aux administrateurs de l'organisation ou aux managers de l'équipe), « Méthode non autorisée », « Erreur interne ». Lien **Retour à l'accueil**. Voir [Dashboard](#dashboard-1) |
| Toutes les autres (`/v1/messages`, `/v1/addresses`, URL inconnues…) | JSON, comme avant : `{"error":"…"}` pour les erreurs prévues par une route, sinon `{"message":"404 Not Found"}` (ou `405 Method Not Allowed`, `500 Internal Server Error`) |

**Champs envoyés par le relais**, en plus du résumé de Mailpit (`ID`, `MessageID`, `From`, `To`, `Cc`, `Bcc`, `ReplyTo`, `Subject`, `Created`, `Size`, `Attachments`, `Tags`, `Snippet`…) :

| Champ | Enregistré dans |
|---|---|
| `Text`, `HTML` | colonnes `text_body`, `html_body` |
| `Headers` (`{"Nom": ["valeur", …]}`) | colonne `headers` |
| `ReturnPath`, `Date` | colonnes `return_path`, `message_date` |
| `Truncated` (`true`, facultatif) | colonne `truncated` (`1`) : version raccourcie par le relais, le mail complet dépassait `webhook.max_body_size`. Autre chose qu'un booléen : `422` |
| `Parts` : `[{"PartID":"2", "Kind":"attachment", "FileName":"devis.pdf", "ContentType":"application/pdf", "ContentID":"", "Size":123456}, …]` | table `mailpit_parts` (une ligne par pièce). `Kind` vaut `attachment` (pièce jointe) ou `inline` (image intégrée au HTML, `cid:…`) |

La colonne `payload` garde le JSON reçu **sans** `Text`, `HTML` ni `Headers`, pour ne pas les stocker deux fois.

**Pièces jointes.** Le JSON ne contient que leur description. L'API répond avec la liste `missing` des pièces dont elle attend le contenu, que le relais envoie ensuite une par une (`POST /v1/messages/{id}/part/{partId}`). Chaque fichier est vérifié (SHA-256), écrit sur le disque, puis la ligne de `mailpit_parts` passe à l'état `stored`. Le message est **complet** (colonne `completed_at` remplie, `"complete": true`) quand plus aucune pièce n'est attendue.

Une pièce plus grosse que `webhook.max_attachment_size` (**8 Mo** par défaut) n'est pas attendue : sa ligne est enregistrée avec l'état `too_large` (nom, type, taille), sans contenu, et elle est listée dans `too_large`.

### Mails trop volumineux : tronqués par le relais

Le JSON d'un mail (texte + HTML + en-têtes, **sans** les pièces jointes, envoyées à part) ne doit pas dépasser `webhook.max_body_size` (**8 Mo** par défaut). Au-delà, l'API répond `413` avec sa limite :

```json
{"error": "corps de requête trop volumineux", "max_body_size": 8388608}
```

Le mail n'est plus perdu : le relais renvoie aussitôt une **version tronquée** qui tient dans cette limite (moins 1 Ko de marge). Il raccourcit d'abord le HTML, puis le texte, puis si besoin les valeurs d'en-têtes les plus longues, sans jamais couper un caractère UTF-8. Il ajoute à la fin du texte (et du HTML) la note `[… contenu tronqué par le relais : mail trop volumineux pour l'API]`, et le champ `"Truncated": true`. Au plus 3 versions tronquées : si l'API répond encore `413`, c'est un refus définitif (tag `relay-failed`). Détail : [relais](../relay/README.md#mails-trop-volumineux).

| Où | Ce qu'on voit |
|---|---|
| Base | colonne `mailpit_messages.truncated` à `1` |
| API (`GET /v1/messages`, `GET /v1/messages/{id}`) | `"truncated": true` |
| Dashboard | badge **tronqué** dans la liste et sur la page du mail, avec une phrase d'explication |
| Logs du relais | `mail … trop volumineux pour l'API (… octets, limite … octets) : envoi d'une version tronquée de … octets (essai 1/3)` |

**Même mail reçu deux fois** (ex. `max_body_size` augmenté, puis mail relancé depuis Mailpit) : la version complète l'emporte toujours. Elle remplace le corps d'une version tronquée et remet `truncated` à `0` ; une version tronquée arrivée après la version complète est ignorée. Un résumé seul, sans corps (ancien webhook direct de Mailpit), ne change pas `truncated`.

> 💡 Le mail complet reste dans Mailpit (jusqu'à `MP_MAX_AGE`). Pour éviter de tronquer, augmentez `webhook.max_body_size` dans `config.php`, jusqu'à 16 Mo : c'est ce que MySQL accepte par corps (colonnes `MEDIUMTEXT`).

**Hébergement qui vide les gros corps.** Selon la configuration de PHP, une requête plus grosse que `post_max_size` peut arriver vide. L'API répondait alors `400 JSON invalide`, un refus définitif. Elle le détecte maintenant (en-tête `Content-Length` annoncé, mais corps vide) et répond `413` avec la limite effective, la plus petite de `max_body_size` et `post_max_size` : le relais renvoie une version tronquée, et une ligne `[messages] corps vide alors que Content-Length annonce … octets` est écrite dans `var/log/api.log`. Avec PHP-FPM (cas des hébergements OVH), le corps est en général quand même lu (vérifié en PHP 8.3) : PHP écrit seulement un avertissement dans le log (voir [Dépannage](#dépannage)).

Fichiers sur le disque (dossier `webhook.storage_dir`, par défaut `var/messages/`) :

```
var/messages/<ID Mailpit>/part-<PartID>    une pièce jointe ou image intégrée (le nom d'origine est en base)
```

---

## Installation

### 1. Préparer les fichiers (sur votre ordinateur)

```bash
cd api
composer install --no-dev --optimize-autoloader
cp config.example.php config.php
```

`composer.json` fixe la plateforme sur PHP 8.5 : les dépendances installées sont celles qui conviennent à l'hébergement, même si votre PHP local est différent. `--no-dev` laisse de côté PHPUnit, qui ne sert qu'aux [tests automatisés](#tests-automatisés).

Éditez `config.php` :

| Clé | Valeur |
|---|---|
| `db.host`, `db.name`, `db.user`, `db.password` | Espace client OVH → **Hébergements** → votre hébergement → onglet **Bases de données** |
| `webhook.allowed_ips` | l'IPv4 du serveur Mailpit, et son IPv6 seulement si elle est stable (voir ci-dessous) |
| `webhook.token` | **obligatoire** : le secret partagé avec le relais, généré avec `openssl rand -hex 32` (32 caractères minimum). La même valeur va dans `RELAY_API_TOKEN` côté relais |
| `webhook.max_body_size` | taille maximale du JSON d'un mail (texte, HTML, en-têtes), 8 Mo par défaut ; au-delà, le relais envoie une version tronquée |
| `webhook.max_attachment_size` | taille maximale d'une pièce jointe, 8 Mo par défaut |
| `webhook.max_messages` | nombre de mails gardés, 4096 par défaut (comme `MP_MAX_MESSAGES` côté Mailpit). `0` = sans limite |
| `webhook.max_age_days` | les mails sont supprimés (base **et** pièces jointes) ce nombre de jours après leur réception par Mailpit, 7 par défaut (comme `MP_MAX_AGE=7d` côté Mailpit). `0` = jamais. Voir [Rétention](#rétention--7-jours-et-4096-mails-au-plus) |
| `tokens.rate_limit` | jetons développeurs : requêtes par jeton toutes les 2 minutes (tous les seaux sont remplis ensemble), 120 par défaut (une vérification par seconde). `0` = sans limite. Voir [Limite de requêtes](#limite-de-requêtes--120-par-jeton-toutes-les-2-minutes) |
| `app.session_lifetime` | Dashboard : déconnexion après ce nombre de secondes d'inactivité (12 h par défaut) |
| `app.timezone` | Dashboard : fuseau horaire d'affichage des dates (`Europe/Paris` par défaut) |
| `force_https` | `true` (défaut) : HTTPS obligatoire. `false` **uniquement** pour un essai en local sans HTTPS. Voir [HTTPS obligatoire](#https-obligatoire) |
| `log_file` | fichier de log de l'API, `var/log/api.log` par défaut. `null` = log par défaut de l'hébergement |
| `log_max_size` | taille, en octets, à laquelle le log est archivé en `api.log.1` : 10 Mo par défaut (`10 * 1024 * 1024`), 1 Mo minimum, `0` = jamais. Voir [Logs](#logs--rotation-à-10-mo) |
| `debug` | `false` en production. `true` affiche le détail des erreurs (exception, fichier, ligne) dans les réponses JSON et dans les pages d'erreur du Dashboard |

Générez le jeton une seule fois, puis copiez-le aux deux endroits :

```bash
openssl rand -hex 32
```

Pour trouver les IP du serveur Mailpit, lancez **sur ce serveur** :

```bash
curl -4 -s https://ifconfig.me; echo
```

```bash
curl -6 -s https://ifconfig.me; echo
```

> ⚠️ **IPv4 ou IPv6 ?** L'hébergement OVH répond aussi en IPv6. Le relais appelle l'API depuis son conteneur, et le réseau Podman n'utilise que l'**IPv4** : c'est donc l'IPv4 du serveur que l'API verra. Elle suffit dans `allowed_ips`.
>
> N'y mettez **pas** l'IPv6 affichée par `curl -6`. C'est souvent une **adresse temporaire**, que Linux renouvelle régulièrement (« privacy extensions ») : elle ne serait plus valable le lendemain. Si vous voulez autoriser l'IPv6, mettez la plage `/64` du réseau, par exemple `2001:db8:1:2::/64`.
>
> Conséquence pour les tests manuels depuis le serveur : forcez l'IPv4 avec **`curl -4`**, sinon `curl` passe par l'IPv6 et reçoit un `403`.

### 2. Créer les tables

Espace client OVH → **Bases de données** → **…** → **Aller sur phpMyAdmin**. Sélectionnez la base dans la colonne de gauche, puis onglet **Importer** → fichier `sql/schema.sql`. Il crée les tables `mailpit_messages`, `mailpit_parts` et `mailpit_message_recipients` (mails), `mailpit_users`, `mailpit_login_attempts` et `mailpit_login_blocks` (Dashboard : comptes, échecs de connexion, blocages et bannissements), `mailpit_tokens` (jetons développeurs, chacun lié à une liste), `mailpit_organizations`, `mailpit_organization_domains`, `mailpit_organization_members`, `mailpit_teams`, `mailpit_team_members`, `mailpit_lists`, `mailpit_list_addresses` et `mailpit_list_subscribers` (organisations, équipes et listes de mails), `mailpit_health_pings` (pings de santé du relais, page **Statut**).

> **Mise à jour d'une installation existante** : importez plutôt les fichiers de `sql/migrations/`, dans l'ordre, en sautant ceux déjà importés. Chacun peut être importé plusieurs fois sans risque.
>
> | Fichier | Pour une base créée… | Ce qu'il fait |
> |---------|----------------------|---------------|
> | `2026-11-dashboard-tokens.sql` | avant l'arrivée du Dashboard | Crée les nouvelles tables et y range les destinataires des mails déjà enregistrés |
> | `2026-11-login-throttle-ip.sql` | avant la limitation des connexions par adresse | Ajoute la colonne `ip_key` et ses index à `mailpit_login_attempts` |
> | `2026-11-health-pings.sql` | avant la page **Statut** | Crée la table `mailpit_health_pings` (pings de santé du relais) |
> | `2026-11-message-truncated.sql` | avant les mails tronqués | Ajoute la colonne `truncated` à `mailpit_messages` (`0` pour les mails déjà enregistrés) |
> | `2026-12-members.sql` | avant les membres | Renomme `mailpit_admins` en `mailpit_users` et lui ajoute le rôle, l'état de l'inscription, le mot de passe provisoire… (les comptes existants restent des administrateurs actifs, avec le même mot de passe), puis crée `mailpit_user_addresses` (adresses réservées, supprimées depuis par `2026-12-organizations.sql`) |
> | `2026-12-organizations.sql` | avant les organisations | Crée les huit tables des organisations, équipes et listes ; ajoute à `mailpit_tokens` les colonnes `list_id` (jeton d'une liste) et `created_by` (compte qui l'a créé), vides pour les jetons existants ; ajoute la colonne `cleared` à `mailpit_login_attempts` et crée `mailpit_login_blocks` (blocages de connexion) ; **supprime** `mailpit_user_addresses` (adresses réservées par compte) |
> | `2026-12-list-tokens.sql` | avant les jetons de liste seuls | **Supprime** les jetons d'instance (créés sur l'ancienne page **Tokens**) et la table de leurs adresses, `mailpit_token_addresses` ; supprime les jetons de liste dont le créateur a été supprimé ou ne voit plus l'équipe ; rend `list_id` et `created_by` obligatoires dans `mailpit_tokens`, un compte supprimé emportant ses jetons |
> | `2026-12-token-rate-limit.sql` | avant la limite de requêtes par jeton | Ajoute à `mailpit_tokens` la colonne `rate_remaining` (le seau de chaque jeton ; vide : seau plein) et crée la table `mailpit_token_refill` (heure de la dernière recharge des seaux). Rien d'autre ne change |
>
> ⚠️ `2026-12-members.sql` et les fichiers de l'API vont ensemble : l'ancienne version cherche `mailpit_admins`, la nouvelle `mailpit_users`. Importez la migration juste avant ou juste après l'envoi FTP : entre les deux, le Dashboard répond `500` (le relais et les jetons développeurs ne sont pas concernés).
>
> ⚠️ `2026-12-organizations.sql` et les fichiers de l'API vont ensemble, comme pour `2026-12-members.sql` : importez la migration juste avant ou juste après l'envoi FTP. Entre les deux, le Dashboard et les jetons développeurs répondent `500` par endroits (l'ancienne version cherche `mailpit_user_addresses`, la nouvelle `mailpit_lists` et `mailpit_login_blocks`) ; le relais n'est pas concerné, aucun mail n'est perdu.
>
> ⚠️ Cette migration **supprime les adresses réservées** par les comptes (table `mailpit_user_addresses`) : c'est définitif. Les mails ne sont pas touchés, mais un membre ne les voit plus tant qu'il n'est pas dans une équipe, abonné à une liste qui contient ses adresses. Pour préparer les listes, exportez d'abord les réservations : `SELECT a.address, u.username FROM mailpit_user_addresses a JOIN mailpit_users u ON u.id = a.user_id ORDER BY u.username, a.address;`
>
> ⚠️ `2026-12-list-tokens.sql` s'importe **après** l'envoi FTP, jamais avant : l'ancienne version lit `mailpit_token_addresses`, que la migration supprime (elle répondrait `500` aux jetons). Entre l'envoi et l'import, les jetons d'instance sont encore acceptés mais ne voient plus aucun mail ; le relais et les jetons de liste ne sont pas concernés.
>
> ⚠️ Cette migration **supprime les jetons d'instance**, avec leurs adresses et leurs motifs : c'est définitif. Les scripts et les tests qui les utilisent reçoivent `401` dès l'import. Remplacez-les par des [jetons de liste](#jetons-développeurs) : un manager met les adresses (ou les motifs) dans une liste de son équipe, puis un membre de l'équipe crée le jeton sur la page de la liste. Pour garder la trace des anciens jetons, exportez-les d'abord : `SELECT t.name, t.token_hint, t.last_used_at, a.address FROM mailpit_tokens t LEFT JOIN mailpit_token_addresses a ON a.token_id = t.id WHERE t.list_id IS NULL ORDER BY t.name, a.address;`
>
> ⚠️ `2026-12-token-rate-limit.sql` s'importe **avant** l'envoi FTP : la nouvelle version lit la colonne et la table du seau, que l'ancienne ignore. Entre l'envoi et l'import, les jetons développeurs recevraient `500`. Le relais et le Dashboard ne sont pas concernés.
>
> ⚠️ Les nouvelles limites par défaut (4096 mails, 8 Mo par corps, 8 Mo par pièce jointe) ne s'appliquent que si votre `config.php` ne fixe pas ces clés. S'il vient de `config.example.php`, il contient les anciennes valeurs (`max_messages` à 1000, `max_body_size` à 16 Mo, `max_attachment_size` à 5 Mo) : modifiez-les à la main.
>
> ⚠️ La suppression des mails au bout de 7 jours ne demande aucune migration, mais elle s'applique **dès la mise à jour** : sans clé `max_age_days` dans votre `config.php`, les mails reçus il y a plus de 7 jours sont supprimés (base et pièces jointes) après la première requête du relais. Pour les garder, ajoutez `'max_age_days' => 0` (ou une autre durée) dans la section `webhook` **avant** d'envoyer les nouveaux fichiers. Voir [Rétention](#rétention--7-jours-et-4096-mails-au-plus).

### 2 bis. Créer un administrateur du Dashboard

Sur votre ordinateur, dans le dossier `api/` :

```bash
php bin/create-admin.php
```

Le script demande un identifiant et un mot de passe (12 caractères minimum, 72 octets maximum), puis affiche une requête SQL `INSERT INTO mailpit_users …`, avec le mot de passe **haché**. Copiez-la dans phpMyAdmin, onglet **SQL**, puis **Exécuter**. Relancé avec un identifiant existant, le script produit une requête qui **change son mot de passe** et en fait un administrateur actif (pratique si le dernier administrateur a perdu le sien).

> ⚠️ **Étape obligatoire** : `schema.sql` crée la table `mailpit_users` **vide**, et les identifiants de l'interface de Mailpit (`MP_UI_AUTH`) ne valent pas pour le Dashboard. Sans ce compte, personne ne peut se connecter ni valider d'inscription : la page de connexion répond « Identifiant ou mot de passe incorrect… Aucun administrateur n'existe encore ».

Ce premier compte, **super administrateur**, suffit : les autres s'inscrivent depuis `/v1/app/signup`, et un super administrateur les valide, les promeut super administrateurs, réinitialise leur mot de passe ou les supprime depuis la page **Utilisateurs** du Dashboard ([Administrateurs et membres](#administrateurs-et-membres)). Un compte supprimé, ou dont le mot de passe a changé, est déconnecté à sa requête suivante.

### 3. Envoyer en FTP

Créez par exemple un dossier `api` à la racine FTP de l'hébergement (à côté de `www/`), puis envoyez-y **tout le contenu** de `api/`, **y compris** `vendor/`, `config.php`, `.htaccess`, `public/.htaccess`, `var/.htaccess` et `.ovhconfig`.

> 💡 Les fichiers qui commencent par un point sont souvent masqués dans les clients FTP. Dans FileZilla : menu **Serveur** → **Forcer l'affichage des fichiers cachés**.

Envoyez aussi `templates/` (pages du Dashboard, et dans `templates/assets/` sa feuille de style, son script et sa police). Inutile d'envoyer `README.md`, `bin/`, `sql/`, `tests/`, `phpunit.xml.dist` et `config.example.php` (ils sont de toute façon bloqués par le `.htaccess`). Seule exception, facultative : `bin/cleanup.php`, si vous voulez lancer le nettoyage depuis une tâche planifiée (voir [Rétention](#rétention--7-jours-et-4096-mails-au-plus)).

Les dossiers `var/log/` et `var/messages/` doivent être accessibles en écriture par PHP (droits `755` ou `705`, ce qui est le cas par défaut chez OVH). `var/log/` reste petit : le log est archivé à 10 Mo, et une seule archive est gardée ([Logs](#logs--rotation-à-10-mo)). `var/messages/` contiendra toutes les pièces jointes des 7 derniers jours (4096 mails au plus, jusqu'à 8 Mo par pièce) : surveillez l'espace disque de l'hébergement.

### 4. Brancher le domaine `api.amnesic.dev`

Espace client OVH → **Hébergements** → onglet **Multisite** → **Ajouter un domaine ou sous-domaine** → `api.amnesic.dev`, puis :

- **Dossier racine** : `api/public` (recommandé : seul `public/` est alors visible depuis le web).
  `api` fonctionne aussi : le `.htaccess` racine redirige vers `public/` et bloque le reste.
- Cochez **SSL** et attendez que le certificat soit généré. Le relais appellera l'API en HTTPS.

> ⚠️ L'API **impose HTTPS** : toute page demandée en `http://` est redirigée vers `https://`. Activez donc le certificat SSL **avant** les premiers essais : sans lui, le navigateur et `curl` affichent une erreur de certificat après la redirection. Vérifiez dans l'onglet **Multisite** que la colonne **SSL** indique **Activé** pour `api.amnesic.dev` (sinon : **…** → **Modifier le domaine** → cochez **SSL**, puis onglet **Informations générales** → **Certificat SSL** → **Regénérer le certificat SSL**). Comptez jusqu'à quelques heures.

**Version de PHP** : le fichier `.ovhconfig` demande PHP 8.5. OVH le lit à la racine de l'hébergement ou à la racine du dossier du multisite. Si vous choisissez `api/public` comme dossier racine, **déplacez `.ovhconfig` dans `public/`**. Si OVH ne propose pas encore la 8.5, mettez `8.4` (le minimum de l'API). Vérifiez la version active dans l'onglet **Informations générales** de l'hébergement.

### 5. Configurer Mailpit

Installez le relais sur le serveur Mailpit : suivez la [Partie 7 du tuto](../docs/mailpit/07-relay.md). `https://api.amnesic.dev` va dans `RELAY_API_URL`, le jeton dans `RELAY_API_TOKEN`, et Mailpit appelle le relais. Le relais envoie le mail complet (pièces jointes comprises) et réessaie tant que l'API ne l'a pas entièrement enregistré.

> ⚠️ Mailpit ne doit **pas** appeler l'API directement : il ne sait pas ajouter d'en-tête, et l'API refuse un jeton passé dans l'URL (`401`). Une ancienne configuration avec `MP_WEBHOOK_URL=https://api.amnesic.dev/v1/messages?token=…` dans `/etc/mailpit/mailpit.env` ne fonctionne donc plus : remplacez-la par l'URL du relais ([Partie 7, étape 7](../docs/mailpit/07-relay.md#étape-7--envoyer-le-webhook-de-mailpit-au-relais)), puis **changez le jeton** (voir [Changer le jeton](#dépannage)) : il figure dans les logs d'accès de l'hébergement.

---

## Tester

**Depuis le serveur Mailpit** (le seul autorisé), un appel manuel. Pour une recette complète, pas à pas, voir la [Partie 8 du tutoriel](../docs/mailpit/08-tests-relay-api.md) :

```bash
curl -4 -i -X POST 'https://api.amnesic.dev/v1/messages' \
  -H 'Authorization: Bearer LE_JETON_DE_CONFIG_PHP' \
  -H 'Content-Type: application/json' \
  -d '{"ID":"test-manuel-1","Created":"'"$(date -u +%FT%TZ)"'","Subject":"Test manuel","From":{"Name":"","Address":"moi@exemple.fr"},"To":[],"Parts":[{"PartID":"2","Kind":"attachment","FileName":"test.txt","ContentType":"text/plain","ContentID":"","Size":5}]}'
```

Réponse attendue : `HTTP/2 201` puis `{"id":"test-manuel-1","status":"created","complete":false,"missing":["2"],"too_large":[]}`. La date de réception (`Created`) est l'heure actuelle (`date -u`) : un mail reçu par Mailpit il y a plus de 7 jours serait supprimé par le [nettoyage](#rétention--7-jours-et-4096-mails-au-plus) dès cette requête. Envoyez ensuite la pièce annoncée :

```bash
printf 'hello' > /tmp/test.txt
```

```bash
curl -4 -i -X POST 'https://api.amnesic.dev/v1/messages/test-manuel-1/part/2' \
  -H 'Authorization: Bearer LE_JETON_DE_CONFIG_PHP' \
  -H 'Content-Type: application/octet-stream' \
  -H "X-Content-SHA256: $(sha256sum /tmp/test.txt | cut -d' ' -f1)" \
  --data-binary @/tmp/test.txt
```

Réponse attendue : `HTTP/2 201` et `"complete":true`. Le fichier est dans `var/messages/test-manuel-1/part-2`.

Puis la liste (résumés, sans le corps), et le mail complet (corps, en-têtes) :

```bash
curl -4 -s 'https://api.amnesic.dev/v1/messages' -H 'Authorization: Bearer LE_JETON_DE_CONFIG_PHP'
curl -4 -s 'https://api.amnesic.dev/v1/messages/test-manuel-1' -H 'Authorization: Bearer LE_JETON_DE_CONFIG_PHP'
```

Supprimez ensuite la ligne de test dans phpMyAdmin (sa pièce est supprimée avec elle) et le dossier `var/messages/test-manuel-1/` par FTP.

**Pièce jointe de 8 Mo** : l'hébergement doit accepter des requêtes `POST` de cette taille (réglage PHP `post_max_size`). Pour vérifier, recommencez le test ci-dessus avec un fichier de 8 Mo (`head -c 8388608 /dev/urandom > /tmp/test.txt`) et `"Size":8388608` dans le `POST`. Si la pièce est refusée ou arrive vide, baissez `webhook.max_attachment_size` sous le `post_max_size` de l'hébergement.

**De bout en bout** : envoyez un mail comme en [Partie 1, étape 5](../docs/mailpit/01-podman.md#étape-5--démarrer-le-service) :

```bash
swaks --server 127.0.0.1 --port 25 --to essai@test.mondomaine.fr
```

Le message doit apparaître dans la table `mailpit_messages`.

**Depuis votre ordinateur**, le `POST` ci-dessus doit renvoyer `403` : le filtre IP fonctionne. Depuis le serveur Mailpit, sans l'en-tête `Authorization` ou avec un mauvais jeton, il doit renvoyer `401`.

**Dashboard** : ouvrez `https://api.amnesic.dev/v1/app/signin` et connectez-vous avec le compte créé à l'étape 2 bis. Créez une organisation (domaine `test.mondomaine.fr`), une équipe (préfixe `essai`), puis une liste qui contient `essai@test.mondomaine.fr` (voir [Organisations, équipes et listes](#organisations-équipes-et-listes)). Sur la page de la liste, créez un jeton, puis, depuis n'importe quelle machine :

```bash
curl -s 'https://api.amnesic.dev/v1/messages?address=essai@test.mondomaine.fr' -H 'Authorization: Bearer mpt_LE_JETON_AFFICHÉ'
```

**Ping de santé** : le relais en envoie un toutes les 30 secondes. Pour en envoyer un à la main, depuis le serveur Mailpit :

```bash
curl -4 -s -X POST 'https://api.amnesic.dev/v1/health' \
  -H 'Authorization: Bearer LE_JETON_DE_CONFIG_PHP' \
  -H 'Content-Type: application/json' \
  -d '{"latency_ms":null,"pending":0,"failed":0}'
```

Réponse attendue : `{"status":"ok","time":"…"}`. Dans le Dashboard, la page **Statut** indique **Connecté** (voir [Page Statut](#page-statut)).

**Fichiers protégés** : `https://api.amnesic.dev/config.php`, `/vendor/autoload.php`, `/.ovhconfig`… doivent tous renvoyer `403` ou `404`.

**HTTPS obligatoire** :

```bash
# Page en http:// : 301 vers https://
curl -4 -s -o /dev/null -w '%{http_code} %{redirect_url}\n' 'http://api.amnesic.dev/v1/app/signin'
# Requête POST en http:// : 403
curl -4 -s -w '\n%{http_code}\n' -X POST 'http://api.amnesic.dev/v1/messages'
# En HTTPS : en-tête Strict-Transport-Security
curl -4 -s -D - -o /dev/null 'https://api.amnesic.dev/v1/app/signin' | grep -i strict-transport
```

Attendu : `301 https://api.amnesic.dev/v1/app/signin`, puis `{"error":"HTTPS obligatoire : renvoyez la requête en https://"}` et `403`, puis `Strict-Transport-Security: max-age=31536000`.

---

## Tests automatisés

Les tests **PHPUnit** vérifient le code sur votre ordinateur, sans rien déployer. Ils ne remplacent pas les essais ci-dessus, qui vérifient l'installation réelle (hébergement, DNS, `.htaccess`…).

| Suite | Dossier | Ce qui est testé | Base MySQL |
|---|---|---|---|
| `unit` | `tests/Unit/` | classes sans base : filtre IP (`IpMatcher`, `ClientIpResolver`), adresses et motifs d'adresses (`AddressPattern` : un seul joker `*` par motif, avant le `@`, correspondance, échappement pour `LIKE`), validation du JSON des mails et des pièces (chaque erreur `422`, champ `Truncated`), configuration (`Settings`), HTTPS (`HttpsDetector` : `HTTPS`, port 443, `X-Forwarded-Proto` d'un proxy de confiance ; `ForceHttpsMiddleware` : `301`, `403`, HSTS), filtres du Dashboard, pages d'erreur du Dashboard (`ErrorPage` : URL concernées, titres et messages selon le code, page minimale si le gabarit ne peut pas être rendu), jetons (`ApiScope`, `Authorization: Bearer`, jeton du relais refusé dans l'URL et avertissement sans sa valeur), page Statut (`HealthReport` : état connecté / déconnecté, créneaux de 5 minutes, disponibilité depuis le premier ping, coupures de plus de 90 s ; `LatencyChart` : graphique SVG, axes à l'heure du Dashboard, résumé accessible), adresse comptée par la limite de connexion (`LoginThrottle::ipKey`), règles des mots de passe (`PasswordPolicy` : 12 caractères, 72 octets, caractères de contrôle, mot de passe provisoire), rotation du log (`LogRotator` : seuil, archive remplacée, fichier absent, `log_file` à `null`, verrou pris, échec sans exception, requêtes simultanées dans plusieurs processus), paramètres `since` (dates ISO 8601 acceptées et refusées) et `wait` (limite de durée de PHP), horloge de l'attente (`SystemWaitClock`), domaines (`Domain` : forme acceptée, minuscules, domaine d'une adresse), préfixes d'équipe (`Prefix` : caractères permis, chevauchement, adresses couvertes), périmètre d'un compte (`MailScope`), endroits du Dashboard d'où l'on consulte des mails (`Context` : fil d'Ariane, avec « Administration › Organisations » pour un super administrateur hors de l'organisation, URL d'un mail sous sa page, mails regroupés par une organisation, une équipe ou une liste, chemins où ramène une suppression), catalogue de la documentation (`Documentation` : identifiants des chapitres et des sections, numéros, chemins, chapitres précédent et suivant, parties) | non |
| `integration` | `tests/Integration/` | accès à la base : mails, pièces, version tronquée puis complète (et l'inverse), purge, suppression par âge (`created_at`), pièce d'un mail supprimé, nettoyage (`Maintenance` : mails trop anciens ou en trop, fichiers temporaires vieux ou récents, dossiers et fichiers sans ligne en base, au plus toutes les 15 minutes, verrou, erreur seulement écrite dans le log), liste par adresse (sans corps) et par motif (`LIKE` exact : `_` et `%` littéraux, accents distingués), comptage et suppression par motif, filtres `since` (strictement après, à la milliseconde) et « mails complets seulement », vérification légère `exists()`, mail complet limité aux adresses d'un jeton, suppression, jetons de liste (`TokenRepository` : empreinte seule en base, liste et créateur obligatoires, adresses de la liste suivies en direct, jetons supprimés quand leur créateur ne voit plus l'équipe, ceux des autres comptes intacts ; limite de requêtes à heure fixée : 120 requêtes puis `Retry-After` jusqu'à la recharge, refus qui ne prennent rien, tous les seaux remplis ensemble toutes les 2 minutes et en une requête, sans report, horloge qui recule, heure de MySQL par défaut, limite réglée à 10 ou à `0`), limite de connexion au Dashboard (5 échecs en 24 heures : identifiant bloqué 72 heures depuis l'adresse ; 30 échecs : adresse bannie sans fin ; compteur de l'identifiant remis à zéro par une connexion réussie, pas celui de l'adresse ; IPv6 par `/64`, inscription en attente, aucun administrateur actif), comptes du Dashboard (`UserRepository` : inscription, identifiant déjà pris, validation, rôles, mot de passe provisoire, suppression qui fait quitter ses organisations et supprime ses jetons, même sans la clé étrangère, nombre d'organisations par compte), pings de santé (`HealthRepository` : heures en UTC, ping précédent, purge), organisations (`OrganizationRepository` : nom et domaine déjà pris, un domaine pour une seule organisation, limite de 20 domaines, retrait d'un membre qui le sort de ses équipes et de ses listes), équipes et listes (`TeamRepository` : préfixes qui se chevauchent refusés, équipe renommée sans toucher à son préfixe, ses membres ni ses listes, nom déjà pris dans l'organisation (sans tenir compte de la casse), abonnements, limite de 255 adresses, jetons de liste, équipes de la barre latérale selon le rôle, abonnements d'un compte), mails d'une page du Dashboard (`within` : domaines, préfixe ou liste, croisés avec la portée du compte), périmètre de chaque rôle (`ScopeResolver`) | oui |
| `http` | `tests/Http/` | l'application complète (`Kernel::create`) avec de fausses requêtes : routes du relais (`403`, `401`, `401` avec `?token=…`, `415`, `400`, `413` avec `max_body_size`, corps vidé par PHP (`413` avec la limite effective), `422`, `201`, `200`, mail tronqué enregistré et exposé : `"truncated": true`), ping de santé (`POST /v1/health` : `403`, `401`, `415`, `413`, `400`, `422`, `200` et ligne enregistrée, pings de plus de 48 h supprimés, nettoyage lancé sans jamais faire échouer le ping), envoi des pièces jusqu'à `"complete": true`, routes des développeurs (liste sans corps, mail complet par son ID, `404` hors des adresses du jeton, jeton du relais selon l'IP, `429` et `Retry-After` sur toutes les routes quand le seau du jeton est vide, sans rien supprimer ni prendre, les autres jetons et celui du relais non limités, recharge au bout de 2 minutes, limite réglée dans `config.php`, motifs : adresses couvertes, filtre et suppression par motif, `403` pour un motif plus étroit ou plus large, `400` pour un motif à plusieurs jokers, ancien motif à plusieurs jokers toujours utilisable), attente d'un mail (`?wait=` avec une fausse horloge : retour au bout du délai avec `"count": 0`, retour anticipé quand un mail arrive, adresse neuve couverte par un motif, mail incomplet ignoré jusqu'à sa dernière pièce, client parti, `since`, paramètres invalides, et une attente réelle d'une seconde), Dashboard (redirection vers la connexion, fichiers statiques (URL versionnées, cache d'un an, aucune session ouverte, `404` pour un fichier inconnu), refus sans jeton anti-CSRF, cases de la suppression non restaurées par le navigateur (`autocomplete="off"`), messages de blocage (72 heures) et de bannissement (`403`), badge « tronqué », page d'un mail en HTML par défaut (`?view=text` pour le texte, une seule version sans bouton), recherche du filtre des adresses (jamais envoyée) et actualisation des listes de mails et de l'Accueil (`?auto=1`, mêmes filtres, `connect-src 'self'`, ni activité ni message flash pris), cookie de session `Secure`, exemples `curl` de la page d'une liste en `https://` derrière le frontal OVH, anciennes pages **Tokens** (`/v1/app/tokens…`) en `404`, pages d'erreur HTML `404` / `405` / `500` avec les en-têtes de sécurité, menu seulement si connecté, base injoignable, détail seulement avec `debug`, page **Statut** : « Aucun ping reçu », puis « Connecté », compteurs, graphique, coupure, rechargement automatique qui ne prolonge pas la session), membres (inscription puis connexion refusée jusqu'à la validation, erreurs du formulaire, limite d'inscriptions par adresse, mails limités aux listes auxquelles le membre est abonné, `403` sur les pages d'administration, mot de passe réinitialisé puis changement obligatoire, autres sessions fermées après un changement de mot de passe, rôles et suppression de comptes), navigation (barre latérale : Accueil, organisations du compte et leurs équipes visibles, **Paramètres** pour leurs administrateurs, **Administration** pour les super administrateurs, entrée active ; fil d'Ariane de l'Accueil au mail ouvert depuis une liste ; mails de chaque page limités à ceux que voit le compte, `404` pour un mail hors de la page ; retour à la page d'origine après une suppression, chemins étrangers refusés ; lien du fil d'Ariane qui garde les filtres de la liste ; actualisation de chaque liste de mails depuis sa propre page (organisation, équipe, liste), avec ses filtres, et seulement sur l'onglet Mails ; pages `404` / `405` qui relisent le compte avant de montrer ses organisations ; Accueil et Documentation : sommaire, une page par chapitre (titre, fil d'Ariane, entrée active, sections dans l'ordre du catalogue, liens internes valides, chapitres précédent et suivant, `404` pour un chapitre inconnu)), organisations (création et domaines réservés aux super administrateurs, membres et équipes gérés par l'administrateur d'organisation, paramètres en onglets (Domaines, Membres, Équipes) et formulaires qui ramènent à leur onglet, équipe renommée par un administrateur de l'organisation ou un super administrateur (`403` pour un manager ou un membre, nom vide, trop long ou déjà pris refusé), listes et membres gérés par le manager, pages fermées aux autres comptes (`404`) et aux rôles insuffisants (`403`), mails visibles selon le rôle, abonnement réservé aux membres de l'équipe, aucun mail pour un compte sans organisation, jeton de liste créé dans le Dashboard puis utilisé par l'API, et supprimé quand son créateur ne voit plus l'équipe : retrait de l'équipe ou de l'organisation, rétrogradation, compte supprimé), erreurs de l'API toujours en JSON (`404`, `405`, `500`, `base_path`), requêtes en clair (`301`, `403` sans rien enregistrer, proxy de confiance, `force_https` désactivé), nettoyage après les requêtes acceptées du relais (et pas après les autres), pièce d'un mail supprimé pendant l'envoi (`404`, fichier effacé), rotation du log au démarrage d'une requête (et requête servie quand l'archivage échoue) | oui |

**Prérequis** : PHP 8.4 minimum avec `pdo_mysql` et `mbstring`, Composer, et une base MySQL **de test** (8.4 comme l'hébergement ; 8.0.19 minimum).

> ⚠️ Les tests **suppriment toutes les tables** de la base de test, puis importent `sql/schema.sql` : n'utilisez jamais une vraie base. Par sécurité, son nom doit contenir `test`.

Créez la base une fois (en `root`) :

```sql
CREATE DATABASE mailpit_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
CREATE USER 'mailpit'@'localhost' IDENTIFIED BY 'mailpit';
GRANT ALL PRIVILEGES ON mailpit_test.* TO 'mailpit'@'localhost';
```

Puis, dans le dossier `api/` :

```bash
composer install
vendor/bin/phpunit
```

> ⚠️ Sans `--no-dev`, `composer install` ajoute PHPUnit dans `vendor/`. Avant un envoi FTP, relancez `composer install --no-dev --optimize-autoloader` (voir [Préparer les fichiers](#1-préparer-les-fichiers-sur-votre-ordinateur)).

Pour une seule suite : `vendor/bin/phpunit --testsuite unit` (aucune base nécessaire). Pour un seul fichier : `vendor/bin/phpunit tests/Http/RelayRoutesTest.php`.

La base est lue dans ces variables d'environnement (valeurs par défaut dans `phpunit.xml.dist`) :

| Variable | Défaut |
|---|---|
| `TEST_DB_HOST` | `127.0.0.1` |
| `TEST_DB_PORT` | `3306` |
| `TEST_DB_NAME` | `mailpit_test` |
| `TEST_DB_USER` | `mailpit` |
| `TEST_DB_PASSWORD` | `mailpit` |

```bash
TEST_DB_HOST=192.168.1.20 TEST_DB_PASSWORD=autre vendor/bin/phpunit
```

> 💡 Base injoignable : les tests `integration` et `http` sont marqués « skipped » (S), les tests `unit` passent quand même.

Les pièces jointes des tests sont écrites dans un dossier temporaire, supprimé après chaque test. Les messages que le code écrit dans le log (`error_log`) vont dans `mailpit-api-tests.log`, dans le dossier temporaire du système (`/tmp` en général).

**CI** : à chaque `push` et `pull request`, GitHub Actions lance ces tests en PHP 8.5 avec un service MySQL 8.4 (`.github/workflows/tests.yml`, job `api`), ainsi que ceux du [relais](../relay/README.md#tests). En CI, un test « skipped » fait échouer le job (`--fail-on-skipped`).

---

## Dépannage

| Symptôme | Cause probable / solution |
|---|---|
| `403` depuis le serveur Mailpit | L'IP vue par l'API n'est pas dans `allowed_ips`. Elle est écrite dans `var/log/api.log` (`[ip-filter] requête refusée depuis « … »`) : ajoutez-la. C'est souvent l'IPv6 : un `curl` lancé sans `-4` |
| `401` | Jeton absent ou différent de `webhook.token` (`[auth] jeton absent` ou `[auth] jeton invalide` dans `var/log/api.log`). Vérifiez `RELAY_API_TOKEN` (relais) |
| `401` avec `[auth] jeton dans l'URL (?token=…), ignoré` dans le log | Le jeton a été passé dans l'URL : il n'est accepté que dans l'en-tête `Authorization`. Souvent une ancienne configuration de Mailpit (`MP_WEBHOOK_URL=…/v1/messages?token=…`) : envoyez le webhook au relais ([étape 5](#5-configurer-mailpit)). Si le log dit `jeton du relais dans l'URL`, c'était le vrai jeton : changez-le |
| `401` avec `jeton absent` alors que le relais envoie bien le jeton | L'en-tête `Authorization` n'arrive pas jusqu'à PHP : vérifiez que les `.htaccess` (racine et `public/`) ont bien été envoyés, à jour |
| `403` avec `{"error":"HTTPS obligatoire : renvoyez la requête en https://"}` | La requête est partie en `http://` (`[https] requête en clair refusée …` dans `var/log/api.log`) : mettez `https://` dans l'URL (`RELAY_API_URL` pour le relais). Si le log ajoute `en-tête Authorization envoyé en clair`, le jeton a circulé sans chiffrement : changez-le |
| Erreur de certificat après la redirection vers `https://` | Certificat SSL pas encore généré ou pas activé pour ce domaine : voir l'[étape 4](#4-brancher-le-domaine-apiamnesicdev) |
| « Trop de redirections » (`ERR_TOO_MANY_REDIRECTS`) | Un proxy ou un CDN joint l'hébergement en `http://` sans être listé dans `proxy.trusted_proxies` : voir [Derrière un proxy ou un CDN](#derrière-un-proxy-ou-un-cdn) |
| `500` avec `{"error":"Erreur de configuration du serveur"}` | `vendor/` ou `config.php` absent, ou `config.php` invalide (détail dans `var/log/api.log`). Souvent : `webhook.token` vide ou trop court (**obligatoire**, 32 caractères minimum) |
| `500` avec `Slim Application Error` | Souvent la base : identifiants faux ou table absente. Détail dans `var/log/api.log` |
| `[log] archivage de « …/api.log » en « …/api.log.1 » impossible` dans le log | PHP ne peut pas renommer le log : rendez `var/log/` accessible en écriture (droits `755` ou `705`). Les requêtes sont servies normalement, mais le log grossit tant que ce n'est pas corrigé |
| `404` sur `/v1/messages` | `.htaccess` non envoyés (fichiers cachés), ou mauvais dossier racine du multisite. Si l'API est dans un sous-dossier de l'URL, renseignez `base_path` |
| Certains mails manquent en base | Le relais ne les a pas encore livrés (API en panne, jeton ou IP refusés : il réessaie), ou les a refusés définitivement (tag `relay-failed` dans Mailpit). Voir ses logs : `sudo journalctl -u mailpit-relay -n 50` |
| `413` sur `POST /v1/messages` | Le JSON du mail (texte + HTML + en-têtes) dépasse `webhook.max_body_size` (8 Mo par défaut). Normal : le relais renvoie une version tronquée (badge **tronqué** dans le Dashboard). Pour garder ces mails entiers, augmentez la limite ([Mails trop volumineux](#mails-trop-volumineux--tronqués-par-le-relais)) |
| Mail avec le badge **tronqué** (`"truncated": true`) | Trop volumineux pour `webhook.max_body_size` : texte, HTML ou en-têtes raccourcis par le relais. Le mail complet est encore dans Mailpit. Pour le recevoir en entier : augmentez `max_body_size`, puis retirez le tag `relayed` du mail dans Mailpit (le relais le renvoie, la version complète remplace la version tronquée) |
| Relais : `refusé par l'API (API (message tronqué) refus définitif : HTTP 413 …)` | Même tronqué 3 fois, le mail ne passe pas : un proxy devant l'API limite les requêtes plus bas que `max_body_size`, ou le mail a d'énormes listes de destinataires. Voir les logs du relais |
| `[messages] corps vide alors que Content-Length annonce … octets` dans le log | PHP a vidé un corps plus gros que `post_max_size` : l'API a répondu `413` avec la limite effective et le relais a renvoyé une version tronquée. Pour que le premier envoi tronqué passe, mettez `webhook.max_body_size` sous `post_max_size` |
| `413` sur `POST /v1/messages/…/part/…` | La pièce dépasse la limite, alors que sa taille annoncée était plus petite : cas anormal, voir les logs du relais |
| Log PHP `POST Content-Length of … exceeds the limit` | Un mail au texte ou HTML très lourd, ou une pièce jointe, dépasse `post_max_size` de l'hébergement. Le JSON est quand même lu et enregistré (PHP-FPM, vérifié en PHP 8.3) : l'avertissement est sans effet tant que `display_errors` est désactivé (`environment=production` dans `.ovhconfig`). Si votre PHP vide ces corps, l'API répond `413` (ligne `[messages] corps vide …` plus haut) |
| Pièce jointe en `too_large` | Elle dépasse `webhook.max_attachment_size` (8 Mo par défaut). Seule sa description est enregistrée |
| Des mails anciens ont disparu | Normal : les mails sont supprimés 7 jours après leur réception par Mailpit (`webhook.max_age_days`), et seuls les `webhook.max_messages` derniers (4096 par défaut) sont gardés. Chaque nettoyage est résumé dans `var/log/api.log` (`[maintenance] …`), les échecs de purge aussi (`[prune] …`) |
| Des mails de plus de 7 jours sont encore là | Le nettoyage n'a lieu qu'après une requête du relais (mail, pièce jointe ou ping de santé, toutes les 30 s) : relais arrêté, ou ping de santé désactivé et aucun mail reçu depuis. Lancez-le à la main (`php bin/cleanup.php`), ou planifiez-le ([Rétention](#rétention--7-jours-et-4096-mails-au-plus)) |
| `[maintenance] nettoyage impossible : …` dans le log | Base injoignable, ou `var/messages/` (`webhook.storage_dir`) pas accessible en écriture. Les mails du relais sont quand même enregistrés ; le nettoyage est retenté 15 minutes plus tard |
| `text_body` vide | Mail reçu par l'ancien webhook direct de Mailpit (résumé seulement), avant le passage au relais, ou `sql/schema.sql` n'a pas été importé (erreur `Table … doesn't exist` dans le log) |
| Mail avec `completed_at` vide | Des pièces sont encore attendues (`status = 'pending'` dans `mailpit_parts`). Le relais les renvoie tout seul : voir ses logs |
| Page blanche / erreur PHP | Version de PHP trop ancienne : vérifiez `.ovhconfig` (8.4 minimum) |
| Dashboard : « Identifiant ou mot de passe incorrect… Aucun administrateur n'existe encore » | La table `mailpit_users` n'a aucun administrateur actif (vide, ou seulement des membres) : créez le premier compte ([étape 2 bis](#2-bis-créer-un-administrateur-du-dashboard)), dans la base de `config.php`. Les identifiants de Mailpit (`MP_UI_AUTH`) ne fonctionnent pas ici |
| Dashboard : « Identifiant ou mot de passe incorrect » (sans autre phrase) | La cause est écrite dans `var/log/api.log`, à la fin de la ligne `[signin] échec pour « … »` : `identifiant inconnu` ; `mot de passe incorrect` ; ou `… n'est pas un haché password_hash()` (mot de passe saisi en clair dans phpMyAdmin, haché coupé au copier-coller…). Dans tous les cas, relancez `php bin/create-admin.php` avec le bon identifiant et exécutez sa requête : elle remplace le mot de passe |
| Dashboard : « Votre inscription n'a pas encore été validée par un administrateur » | Normal après une inscription : un administrateur doit valider le compte (page **Utilisateurs**, bouton **Valider**). Le mot de passe saisi était le bon |
| Inscription : « Trop d'inscriptions depuis votre adresse » | 5 inscriptions en moins d'une heure depuis cette adresse (IPv6 : tout le `/64`) : attendez une heure, ou créez le compte vous-même (`php bin/create-admin.php`, puis changez son rôle en membre). Les inscriptions sont dans `var/log/api.log` (`[signup] …`) |
| Inscription : « Trop d'inscriptions attendent leur validation » | 100 comptes attendent leur validation : validez ou refusez-en dans la page **Utilisateurs** (inscriptions en attente en tête de liste) |
| Dashboard : « Mot de passe provisoire : choisissez un nouveau mot de passe pour continuer » | Un administrateur a réinitialisé votre mot de passe : saisissez le mot de passe provisoire qu'il vous a transmis comme mot de passe actuel, puis le nouveau. Le reste du Dashboard est inaccessible d'ici là |
| Dashboard : « Session fermée : reconnectez-vous » | Votre mot de passe a changé (dans une autre session, ou réinitialisé par un administrateur), ou votre compte n'est plus actif. Un compte supprimé est renvoyé à la page de connexion sans message |
| Membre : la page **Mails** est vide | Le compte n'est dans aucune équipe, n'est abonné à aucune liste (bouton **S'abonner**, sur la page de l'équipe), ou les adresses de ses listes n'ont reçu aucun mail (`To`, `Cc` ou `Bcc`). Un membre ne voit jamais les mails des autres adresses |
| Membre d'équipe : les mails d'une liste n'apparaissent pas (page de la liste, de l'équipe, ou **Mails**) | Vous n'êtes pas abonné à la liste (bouton **S'abonner**, sur la page de l'équipe), ou l'adresse du mail n'est pas dans la liste (ni couverte par un de ses motifs) |
| Aucun mail n'arrive sur le domaine d'une organisation | Le domaine n'a pas d'enregistrement MX vers le serveur Mailpit, ou Mailpit le refuse (`MP_SMTP_ALLOWED_RECIPIENTS`) : voir [Brancher un domaine](#brancher-un-domaine). L'attribuer à une organisation dans le Dashboard ne suffit pas |
| Dashboard ou jetons développeurs : erreur `500` avec `Table '…mailpit_lists' doesn't exist`, `Table '…mailpit_login_blocks' doesn't exist`, `Unknown column '…list_id'` ou `Unknown column 'cleared'` dans le log | La migration `sql/migrations/2026-12-organizations.sql` n'a pas été importée |
| Jetons développeurs : erreur `500` avec `Table '…mailpit_token_addresses' doesn't exist` dans le log | La migration `2026-12-list-tokens.sql` a été importée, mais les fichiers de l'API n'ont pas encore été mis à jour : envoyez la nouvelle version en FTP (au moins `src/` et `templates/`) |
| `403` sur `/v1/app/organizations` | Normal pour un membre : c'est la page d'administration de toutes les organisations. Les vôtres sont dans la barre latérale, et sur l'Accueil |
| Un mail ouvert depuis une liste répond `404` alors qu'il est dans **Mails** | Normal : sous une liste (`/v1/app/lists/{id}/messages/{id}`), une équipe ou une organisation, seuls ses mails s'ouvrent. Ouvrez-le depuis **Mails** ou depuis la page qui le contient |
| Import de `2026-12-list-tokens.sql` : `#1832 - Cannot change column 'list_id': used in a foreign key constraint` | Import d'une version antérieure de ce fichier, sous le mode SQL de phpMyAdmin (non strict). Importez de nouveau le fichier actuel : il passe en mode strict pour sa session, supprime les jetons des comptes supprimés entre-temps, reprend là où l'import s'est arrêté et recrée la clé étrangère du créateur |
| `404` sur `/v1/app/tokens` | Normal : la page **Tokens** et les jetons d'instance n'existent plus. Les jetons se créent sur la page d'une liste ([Jetons développeurs](#jetons-développeurs)) |
| `404` sur `/v1/app/addresses` | Normal : les adresses réservées par compte n'existent plus. Les mails se lisent par les listes des équipes ([Organisations, équipes et listes](#organisations-équipes-et-listes)) |
| Dashboard : « Trop de tentatives pour cet identifiant depuis votre adresse » | 5 échecs en moins de 24 heures pour cet identifiant depuis votre adresse : il est bloqué **72 heures** depuis cette adresse. Attendez la fin du délai affiché, ou connectez-vous depuis une autre adresse. Pour débloquer tout de suite : `DELETE FROM mailpit_login_blocks WHERE username = 'identifiant';` dans phpMyAdmin. Les échecs sont dans `var/log/api.log` (`[signin] …`) |
| Dashboard : « Trop de tentatives depuis votre adresse : elle est bannie » (`403`) | 30 échecs en moins de 24 heures depuis cette adresse, tous identifiants confondus (IPv6 : tout le `/64`) : elle est bannie **sans limite de durée**, pour tous les comptes. Seul moyen de la débannir : `DELETE FROM mailpit_login_blocks WHERE ip_key = 'adresse';` dans phpMyAdmin (adresse IPv4, ou préfixe comme `2001:db8:1:2::/64`). La requête exacte est écrite dans `var/log/api.log` au moment du bannissement (`[signin] adresse … bannie`). Les adresses bannies : [Requêtes utiles](#requêtes-utiles) |
| Dashboard : « Formulaire expiré : recommencez » | La page est restée ouverte trop longtemps (session expirée), ou les cookies sont bloqués pour le domaine |
| Dashboard : page « Erreur interne » (`500`) | Le détail est dans `var/log/api.log`. Souvent la base : identifiants de `config.php`, base arrêtée, migration manquante (lignes suivantes) |
| Dashboard : `{"message":"404 Not Found"}` (JSON) au lieu d'une page d'erreur | L'API en ligne est une version précédente : renvoyez `src/` et `templates/` en FTP (`templates/error.php` est nouveau) |
| Dashboard : erreur `500` avec `Table … doesn't exist` dans le log | La migration `sql/migrations/2026-11-dashboard-tokens.sql` n'a pas été importée |
| Dashboard : erreur `500` avec `Table '…mailpit_users' doesn't exist` dans le log | La migration `sql/migrations/2026-12-members.sql` n'a pas été importée |
| Dashboard : erreur `500` avec `Table '…mailpit_admins' doesn't exist` dans le log | La migration `2026-12-members.sql` a été importée, mais les fichiers de l'API n'ont pas encore été mis à jour : envoyez la nouvelle version en FTP (au moins `src/` et `templates/`) |
| Dashboard : erreur `500` à la connexion, avec `Field 'ip_key' doesn't have a default value` dans le log | La migration `2026-11-login-throttle-ip.sql` a été importée, mais les fichiers de l'API n'ont pas encore été mis à jour : envoyez la nouvelle version en FTP (au moins `src/` et `templates/`) |
| Dashboard : erreur `500` à la connexion, avec `Unknown column 'ip_key'` dans le log | La migration `sql/migrations/2026-11-login-throttle-ip.sql` n'a pas été importée |
| Page **Statut** : erreur `500` avec `Table '…mailpit_health_pings' doesn't exist` dans le log | La migration `sql/migrations/2026-11-health-pings.sql` n'a pas été importée. Le relais reçoit aussi des `500` sur ses pings (ses mails, eux, sont bien enregistrés) |
| Dashboard : erreur `500` avec `Unknown column 'truncated'` dans le log (le relais reçoit des `500` sur ses mails) | La migration `sql/migrations/2026-11-message-truncated.sql` n'a pas été importée. Les mails attendent dans Mailpit et seront relayés dès qu'elle l'est |
| Page **Statut** : « Aucun ping reçu » | Le relais n'envoie pas de ping : version précédente (sans `bin/heartbeat.php` : reconstruisez l'image, [Partie 7](../docs/mailpit/07-relay.md)), `RELAY_HEARTBEAT_INTERVAL=0`, ou pings refusés (`401`, `403` : voir `sudo journalctl -u mailpit-relay -n 50`, lignes `ping de santé …`) |
| Page **Statut** : « Déconnecté depuis … » | Aucun ping depuis plus de 90 secondes : relais arrêté (`sudo systemctl status mailpit-relay`), serveur Mailpit éteint, réseau coupé, ou API en panne (`500` : voir `var/log/api.log`). Les mails attendent dans Mailpit et seront relayés au retour |
| Relais : `ping de santé non enregistré : API : HTTP 404` dans son journal | L'API en ligne est une version précédente, sans `POST /v1/health` : renvoyez `src/` et `templates/` en FTP et importez la migration `2026-11-health-pings.sql`. Les mails sont relayés normalement en attendant |
| Jeton développeur : `401` | Jeton faux, supprimé, ou envoyé ailleurs que dans l'en-tête `Authorization: Bearer …` (`[api-auth] …` dans `var/log/api.log`). Un jeton est aussi supprimé avec sa liste, quand son créateur ne voit plus l'équipe (retiré de l'équipe ou de l'organisation, rétrogradé, compte supprimé), et, pour un ancien jeton d'instance, par la migration `2026-12-list-tokens.sql` : créez-en un nouveau sur la page de la liste |
| `?wait=…` : `"count": 0` au bout du délai alors que le mail est dans Mailpit | Mail encore incomplet (pièces jointes en cours d'envoi par le relais : il apparaît sans `wait`, avec `"complete": false`), `since` après son `created_at` (horloges décalées : voir [Attendre un mail](#attendre-un-mail--wait-et-since)), autre adresse, ou relais en retard ou arrêté (page **Statut**) |
| `?wait=…` : réponse immédiate, sans `waited_ms` | L'API en ligne est une version précédente, qui ignore `wait` et `since` : renvoyez `src/` en FTP |
| `?wait=…` : coupure ou `504` avant la fin du délai | Délai trop court ailleurs : `--max-time` de `curl` (ou délai du client HTTP) inférieur à `wait`, ou proxy / CDN qui coupe avant 60 s. Réduisez `wait`, ou allongez ces délais |
| Jeton développeur : `429` | Plus de 120 requêtes (ou de `tokens.rate_limit`) avec ce jeton depuis la dernière recharge, toutes les 2 minutes (`[api-auth] jeton n° … limité` dans `var/log/api.log`) : boucle sans pause, ou trop de tests en parallèle avec le même jeton. Attendez `Retry-After` secondes, jusqu'à la recharge, avant de relancer (le [SDK](../sdk/README.md) le fait seul), espacez les vérifications d'une seconde, utilisez `wait`, donnez un jeton à chaque projet, ou relevez `tokens.rate_limit` dans `config.php` |
| Jetons développeurs : erreur `500` avec `Unknown column 'rate_remaining'` dans le log | Les fichiers de l'API ont été envoyés sans la migration `2026-12-token-rate-limit.sql` : importez-la (voir [Créer les tables](#2-créer-les-tables)) |
| Jeton développeur : `"total": 0` alors que des mails existent | La liste du jeton n'a aucune adresse, ou l'adresse ne correspond à aucun destinataire `To` / `Cc` / `Bcc` |
| Jeton développeur : `403` | `?address=` désigne une adresse qui n'est pas dans la liste du jeton (ni couverte par l'un de ses motifs) |
| Jeton développeur : `404` sur `/v1/messages/{id}` | Mail reçu par aucune des adresses du jeton, déjà supprimé (rétention, `DELETE`), ou ID mal copié : c'est le champ `id` de la liste, pas `message_id` |
| `405` sur `GET /v1/messages/{id}` | L'API en ligne est une version précédente, sans cette route (seul `DELETE` existe à cette adresse) : renvoyez `src/` en FTP |
| `GET /v1/messages` : plus de `text` ni de `html` | Normal : la liste ne donne que des résumés. Le corps et les en-têtes se lisent avec `GET /v1/messages/{id}` ([Lire un mail](#lire-un-mail--get-v1messagesid)) |

Le fichier `var/log/api.log` n'a pas besoin d'être vidé : il est archivé tout seul à 10 Mo (voir [Logs](#logs--rotation-à-10-mo)).

> ℹ️ Le jeton voyage uniquement dans un en-tête : il n'apparaît pas dans les logs d'accès de l'hébergement. Un jeton passé dans l'URL (`?token=…`) est refusé, mais il figure quand même dans ces logs (visibles depuis votre espace client OVH). Si `var/log/api.log` signale `[auth] jeton du relais dans l'URL`, changez le jeton.

**Changer le jeton** : générez-en un nouveau (`openssl rand -hex 32`), mettez-le dans `config.php` (envoi FTP) **et** dans `RELAY_API_TOKEN` (`/etc/mailpit/relay.env`, puis `sudo systemctl restart mailpit-relay`). Entre les deux, le relais reçoit des `401` et réessaie : aucun mail n'est perdu.

## Requêtes utiles

```sql
-- Derniers mails reçus
SELECT created_at, from_address, subject FROM mailpit_messages ORDER BY created_at DESC LIMIT 20;

-- Mails reçus par une adresse donnée (To, Cc ou Bcc)
SELECT m.created_at, m.subject FROM mailpit_messages m
JOIN mailpit_message_recipients r ON r.message_id = m.id
WHERE r.address = 'essai@test.mondomaine.fr'
ORDER BY m.created_at DESC;

-- Pièces jointes d'un mail, avec le fichier correspondant dans var/messages/
SELECT p.file_name, p.content_type, p.size, p.status, p.storage_path
FROM mailpit_parts p JOIN mailpit_messages m ON m.id = p.message_id
WHERE m.mailpit_id = 'Wdyx4jVvBWELmoNePrh8Ff';

-- Mails incomplets (pièces encore attendues)
SELECT mailpit_id, received_at, subject FROM mailpit_messages WHERE completed_at IS NULL;

-- Valeur d'un en-tête
SELECT subject, headers->>'$."X-Mailer"[0]' AS mailer FROM mailpit_messages ORDER BY id DESC LIMIT 10;

-- Comptes du Dashboard : inscriptions en attente d'abord (heures en UTC)
SELECT id, username, role, status, must_change_password, created_at, approved_at, signup_ip
FROM mailpit_users ORDER BY status = 'active', created_at;

-- Connexions bloquées : identifiants bloqués 72 heures depuis une adresse, et adresses bannies
-- (username vide, blocked_until NULL). Heures en UTC. Pour lever un blocage : supprimez sa ligne.
SELECT id, ip_key, username, blocked_at, blocked_until FROM mailpit_login_blocks ORDER BY blocked_at DESC;

-- Organisations, leurs domaines et leurs équipes (préfixe réservé)
SELECT o.name AS organisation, d.domain, t.name AS equipe, CONCAT(t.prefix, '*@', d.domain) AS espace
FROM mailpit_organizations o
JOIN mailpit_organization_domains d ON d.organization_id = o.id
LEFT JOIN mailpit_teams t ON t.organization_id = o.id ORDER BY o.name, d.domain, t.prefix;

-- Listes d'une équipe, leurs adresses et leurs abonnés
SELECT l.name AS liste, a.address, u.username AS abonne FROM mailpit_lists l
LEFT JOIN mailpit_list_addresses a ON a.list_id = l.id
LEFT JOIN mailpit_list_subscribers s ON s.list_id = l.id
LEFT JOIN mailpit_users u ON u.id = s.user_id
WHERE l.team_id = 1 ORDER BY l.name, a.address, u.username;

-- Jetons développeurs (tous des jetons de liste), le compte qui les a créés, et les adresses
-- (et motifs « …*@… ») qu'ils voient
SELECT t.id, t.name, l.name AS liste, u.username AS cree_par, t.last_used_at, a.address FROM mailpit_tokens t
JOIN mailpit_lists l ON l.id = t.list_id JOIN mailpit_users u ON u.id = t.created_by
LEFT JOIN mailpit_list_addresses a ON a.list_id = t.list_id ORDER BY t.id, a.address;

-- Derniers pings de santé du relais (heures en UTC)
SELECT received_at, latency_ms, pending, failed, source_ip, label FROM mailpit_health_pings ORDER BY id DESC LIMIT 20;
```

## Dashboard

`https://api.amnesic.dev/v1/app/signin`, avec un compte de la table `mailpit_users` : le premier administrateur est créé à l'[étape 2 bis](#2-bis-créer-un-administrateur-du-dashboard), les autres comptes s'inscrivent depuis `/v1/app/signup` (voir [Administrateurs et membres](#administrateurs-et-membres)). Après la connexion, on arrive sur l'**Accueil**.

**Barre latérale.** Elle suit l'arborescence du compte :

```
Accueil
Acme                  ← une section par organisation dont vous êtes membre (par ordre alphabétique)
  QA                  ← ses équipes : toutes pour ses administrateurs, sinon les vôtres
  Dev
  Paramètres          ← pour ses administrateurs (et les super administrateurs)
Globex
  …
Documentation         ← le sommaire, puis un lien par chapitre
  Prise en main
  Rôles et droits
  Organisations et équipes
  Jetons d'API
  Routes de l'API
  Attendre un mail
  SDK Node.js
Administration        ← super administrateurs seulement
  Organisations
  Utilisateurs (N)    ← N : inscriptions en attente
  Statut
```

L'entrée de la page affichée est en surbrillance, et le reste sous elle : sur une liste ou l'un de ses mails, son équipe. Un super administrateur ne voit en section que les organisations dont il est membre ; les autres sont dans **Administration › Organisations**. Il n'y a plus de page **Tokens** : les jetons développeurs se créent sur la page d'une liste. En bas de la barre : votre compte, le thème clair / sombre et **Déconnexion**. Sur un écran étroit (téléphone), la barre latérale se replie : le bouton ☰ du bandeau l'ouvre.

**Fil d'Ariane.** En haut de chaque page (sauf l'Accueil), le chemin depuis l'Accueil (icône maison), chaque étape cliquable : « ⌂ › Acme › QA › Inscriptions › Sujet du mail ». Un mail ouvert depuis une organisation, une équipe ou une liste garde ce chemin (son URL est sous la page : `/v1/app/lists/3/messages/{id}`), et sa suppression ramène à cette page, mêmes filtres. Un super administrateur qui ouvre une organisation dont il n'est pas membre y arrive par « Administration › Organisations ».

- **Accueil** : vos organisations (avec vos équipes et votre rôle dans chacune, leurs mails et leurs paramètres), les listes auxquelles vous êtes abonné, et vos 8 derniers mails (actualisés toutes les 5 secondes, comme les listes de mails), avec un lien **Tous les mails (N)** vers la page **Mails**.
- **Organisation, équipe, liste** : la page de chacune a un onglet **Mails** (par défaut), qui montre ses mails **parmi ceux que vous voyez** : ceux de ses domaines (organisation), de son préfixe (équipe) ou de ses adresses et motifs (liste), avec les mêmes filtres, la même pagination et la même suppression que **Mails**. Un manager voit donc tout son préfixe sur la page de son équipe, mais seulement son équipe sur la page de l'organisation ; un abonné ne voit, partout, que ses listes. Les autres onglets : **Équipes** (organisation), **Listes**, **Membres** et, pour les administrateurs de l'organisation, **Paramètres** (équipe : son nom, qu'ils peuvent changer, et son préfixe), **Adresses** et **Jetons** (liste). Les domaines, membres et équipes d'une organisation sont dans ses **Paramètres**, un onglet pour chacun.

- **Mails** (`/v1/app/messages`, lien **Tous les mails** de l'Accueil) : tous les mails enregistrés pour un super administrateur ; pour un membre, ceux reçus par les adresses de ses organisations que son rôle lui ouvre ([périmètre de chaque rôle](#organisations-équipes-et-listes)) ; 50 par page : date de réception, expéditeur, destinataires (`To`, `Cc`, `Bcc`), sujet et début du texte, nombre de pièces jointes. Un mail dont des pièces sont encore attendues est marqué « incomplet », un mail raccourci par le relais parce qu'il était trop volumineux est marqué « tronqué » ([Mails trop volumineux](#mails-trop-volumineux--tronqués-par-le-relais)). Deux filtres :
  - **Adresses** : liste déroulante de toutes les adresses ayant reçu un mail (`To`, `Cc` ou `Bcc`), avec leur nombre de mails (pour un membre : celles des listes auxquelles il est abonné, et celles de ses espaces qui ont déjà reçu un mail). Cochez-en une ou plusieurs puis **Filtrer** : seuls les mails reçus par l'une d'elles restent. Le champ **Rechercher une adresse**, en haut de la liste déroulante, ne garde que les adresses qui contiennent les mots tapés (sans tenir compte des majuscules ni des accents : « acme test » trouve `test@acme.dev`) ; une adresse cochée puis masquée par la recherche reste cochée. Entrée n'envoie pas le filtre, Échap ferme la liste ;
  - **Ordre** : du plus récent au plus ancien (par défaut) ou l'inverse. Un clic sur l'en-tête de colonne « Reçu le » inverse aussi l'ordre.

  Les filtres sont dans l'URL : la pagination et le retour depuis un mail (le lien de la liste, dans son fil d'Ariane) les conservent, et une liste filtrée peut être mise en favori.
  **Actualisation automatique** : toutes les 5 secondes, tant que l'onglet est visible, `dashboard.js` relit la page (mêmes filtres, même page, avec `?auto=1`) et y remplace la liste si elle a changé : les nouveaux mails apparaissent sans recharger. Les mails cochés le restent (un mail supprimé entre-temps disparaît de la sélection). Les filtres (adresses proposées, nombres de mails) ne sont mis à jour que si on ne s'en sert pas : liste déroulante fermée, et ni case ni ordre changés sans avoir cliqué sur **Filtrer**. Ces relectures ne comptent pas comme une activité (un onglet laissé ouvert est déconnecté après `app.session_lifetime`, comme la page **Statut**) et ne prennent pas le message affiché après une action (« 2 mails supprimés. »), qui reste pour la page suivante. Session expirée : la page est rechargée et mène à la connexion. Page disparue ou plus accessible (`4xx`) : l'actualisation s'arrête ; erreur du serveur ou du réseau : nouvel essai 5 secondes plus tard.
  **Suppression** : cochez des mails (la case de l'en-tête coche ou décoche toute la page), puis **Supprimer la sélection (N)**. Le navigateur demande confirmation. On revient ensuite sur la même liste, mêmes filtres. La sélection n'est pas gardée quand on quitte la page : au retour (bouton **Précédent**, rechargement), aucune case n'est cochée, pour ne jamais supprimer d'autres mails que ceux choisis si la liste a changé entre-temps.
- **Un mail** (clic sur sa date ou son sujet), en trois onglets :
  - **Mail** : expéditeur, destinataires (`To`, `Cc`, `Bcc`), `Répondre à`, dates (en-tête `Date`, réception par Mailpit et par l'API), taille, tags, identifiants, puis le contenu en **version HTML**. Le bouton **Texte** affiche la version texte à la place (seule version affichée si le mail n'a pas de HTML) ;
  - **Pièces jointes (N)** : pièces jointes et images intégrées, avec un lien **Télécharger** (nom de fichier d'origine). Une pièce trop volumineuse (`too_large`) ou pas encore reçue est listée, sans lien ;
  - **En-têtes (N)** : tous les en-têtes du mail, dans l'ordre.

  Chaque onglet a sa propre URL. Le bouton **Supprimer ce mail**, au-dessus des onglets, le supprime après confirmation et ramène à la page d'où il a été ouvert. Un mail tronqué porte le badge « tronqué » au-dessus des onglets, avec une phrase qui l'explique ; la note `[… contenu tronqué par le relais …]` termine son texte et son HTML.

Une suppression efface le mail de la base (pièces jointes et destinataires compris) et ses fichiers dans `var/messages/`, comme `DELETE /v1/messages/{id}` côté jetons. Le mail reste dans **Mailpit**. Si le relais l'y renvoyait (mail pas encore complet au moment de la suppression), il réapparaîtrait.
- **Une liste** : ses mails, ses adresses et ses [motifs](#motifs--monapp-mailamnesicdev), ses abonnés (pour les managers) et ses **jetons développeurs** (onglet **Jetons**) : création (un nom suffit) et suppression (après confirmation). Un jeton supprimé est refusé (`401`) dès l'appel suivant. Voir [Organisations, équipes et listes](#organisations-équipes-et-listes).
- **Documentation** (tous les comptes) : un sommaire, avec trois parcours selon ce que l'on vient faire, puis **une page par chapitre**, chacune listée sous **Documentation** dans la barre latérale : prise en main (voir ses mails), rôles et droits (avec un tableau « qui fait quoi »), organisations et équipes, jetons d'API, routes de l'API avec des exemples `curl` à l'URL de l'instance (toujours en `https://`) et les erreurs, attendre un mail, SDK Node.js. Chaque chapitre a son sommaire (« Sur cette page ») et des liens vers le précédent et le suivant ; le catalogue des chapitres et de leurs sections est dans `App\Dashboard\Documentation`.
- **Organisations** (super administrateurs, sous **Administration**) : toutes les organisations de l'instance, leur création, et un lien vers les paramètres de chacune.
- **Utilisateurs** (super administrateurs) : les comptes, inscriptions à valider en tête. Le nombre d'inscriptions en attente est affiché dans le menu, à côté de **Utilisateurs**. Voir [Administrateurs et membres](#administrateurs-et-membres).
- **Statut** (super administrateurs) : connexion du relais sur les dernières 24 heures, d'après ses pings de santé : voir [Page Statut](#page-statut).
- **Mon compte** (clic sur votre identifiant, en bas de la barre latérale) : votre rôle, et le changement de votre mot de passe.

**Thème clair / sombre.** Par défaut, le Dashboard suit le thème du système. Le bouton lune / soleil, en bas de la barre latérale, passe en mode sombre ou clair. Le choix est gardé par le navigateur (`localStorage`), pour toutes les pages, la page de connexion comprise, et pour les autres onglets.

**Pages d'erreur.** Une adresse inconnue, un mail ou un jeton qui n'existe plus, une erreur du serveur : le Dashboard affiche une page d'erreur, dans sa mise en page, avec le bon code HTTP et un lien **Retour à l'accueil** (jamais de JSON brut). Le menu n'y apparaît que si vous êtes connecté : le compte y est relu en base comme sur les autres pages (une session fermée par un changement de mot de passe l'est aussi ici, et un rôle changé est pris en compte). Une erreur `500` (base injoignable, par ex.) dit seulement « Erreur interne » : le détail est dans `var/log/api.log`, ou sur la page avec `'debug' => true`. Les `404` et `405` ne sont pas écrites dans le log. Si la page elle-même ne peut pas être affichée, une page HTML minimale la remplace (et `[dashboard] page d'erreur … impossible à afficher` est écrit dans le log).

**Affichage du HTML d'un mail.** Le HTML vient de l'expéditeur : il est affiché dans un cadre isolé (`iframe` + CSP `sandbox`), où aucun script ni formulaire ne fonctionne, et sans accès à la session du Dashboard. Les images intégrées (`cid:…`) y sont incluses directement. Les **images distantes sont bloquées** par défaut : elles diraient à l'expéditeur que le mail a été ouvert (pixel de suivi). Le lien **Afficher les images distantes** les autorise pour ce mail. Les liens s'ouvrent dans un nouvel onglet.

> ⚠️ **Le jeton n'est affiché qu'une fois**, juste après sa création. Seule son empreinte SHA-256 est gardée en base : s'il est perdu, supprimez-le et créez-en un autre.

**Design.** Fond `#08080b` (thème sombre), accent or `#f2c041`, police Inter (licence SIL Open Font License, `templates/assets/inter-LICENSE.txt`) servie par l'API : aucune ressource externe. Couleurs, espacements, rayons, ombres et composants (boutons, champs, tableaux, cartes, onglets, badges…) sont définis une seule fois dans `templates/assets/dashboard.css`, avec leurs deux valeurs (clair, sombre). Les icônes sont des SVG en ligne (`App\Dashboard\Icons`).

**Sécurité.** Les pages n'exécutent qu'un seul script, `dashboard.js`, et une seule feuille de style, `dashboard.css`, servis par l'API (CSP `script-src 'self'; style-src 'self'; font-src 'self'` : ni script ni style en ligne) : le script affiche les confirmations, gère les cases à cocher, le thème clair / sombre, le menu sur mobile, les boutons **Copier** (jeton, mot de passe provisoire, commandes `curl`), la recherche dans le filtre des adresses et l'actualisation des listes de mails (il ne peut relire que les pages du Dashboard : `connect-src 'self'`). Connexion limitée par deux compteurs d'échecs, sur 24 heures : voir [Connexion : blocage et bannissement](#connexion--blocage-et-bannissement). Un identifiant inexistant est traité de la même façon, pour ne pas révéler quels comptes existent : la cause exacte d'un échec n'est écrite que dans `var/log/api.log`. Seule exception, quand `mailpit_users` n'a aucun administrateur actif (personne pour valider les inscriptions), l'échec dit qu'aucun administrateur n'existe encore. Derrière un proxy, l'adresse est celle du client, déterminée comme pour le filtre IP (`proxy.trusted_proxies`). Les autres protections : mots de passe hachés (`password_hash`), HTTPS obligatoire ([voir plus bas](#https-obligatoire)), cookie de session `HttpOnly`, `SameSite=Strict` et `Secure`, limité au chemin `/v1/app`, jeton anti-CSRF dans chaque formulaire, déconnexion après 12 h d'inactivité (`app.session_lifetime`), pages (pages d'erreur comprises) jamais mises en cache ni affichables dans une iframe.

Le Dashboard est accessible depuis **n'importe quelle IP** : `webhook.allowed_ips` ne concerne que le relais.

### Administrateurs et membres

Les comptes du Dashboard sont dans la table `mailpit_users`, avec un **rôle** d'instance (colonne `role`) :

| Rôle | Voit | Pages |
|---|---|---|
| **Super administrateur** (`admin`) | Tous les mails | Accueil, Mails, Documentation, toutes les organisations, équipes et listes, Administration (Organisations, Utilisateurs, Statut), Mon compte |
| **Membre** (`member`) | Les mails que lui ouvrent ses rôles dans ses organisations (aucun tant qu'il n'est dans aucune) | Accueil, Mails, Documentation, les pages de ses organisations, équipes et listes (barre latérale), Mon compte. Les pages d'administration répondent `403` « Accès refusé » ; une organisation, une équipe ou une liste qu'il ne voit pas répond `404` |

> ℹ️ Le super administrateur s'appelait « administrateur » avant l'arrivée des organisations : seul le libellé a changé (la valeur en base reste `admin`), pour le distinguer de l'**administrateur d'organisation**. Dans la suite de cette section, « administrateur » désigne le super administrateur. Les rôles d'organisation et d'équipe (administrateur d'organisation, manager, membre d'équipe) s'ajoutent au rôle d'instance : voir [Organisations, équipes et listes](#organisations-équipes-et-listes).

**Inscription.** N'importe qui peut créer un compte depuis `https://api.amnesic.dev/v1/app/signup` (lien **Créer un compte** sous le formulaire de connexion) : identifiant de 3 à 64 caractères (lettres minuscules sans accent, chiffres, `.` `_` `@` `-`, majuscules converties en minuscules), mot de passe de 12 caractères minimum, saisi deux fois. Le compte est créé **membre** et **en attente** (`status = 'pending'`) : la connexion répond « Votre inscription n'a pas encore été validée par un administrateur » (`403`) tant qu'un administrateur ne l'a pas validé. Pour éviter qu'un robot remplisse la table, une même adresse (IPv4, ou `/64` d'une IPv6) ne peut créer que **5 comptes par heure**, et plus aucune inscription n'est acceptée tant que **100** attendent leur validation (`429`, en-tête `Retry-After`). Chaque inscription est écrite dans `var/log/api.log` (`[signup] …`).

**Validation.** Les inscriptions en attente sont en tête de la page **Utilisateurs**, avec leur date et l'adresse d'où elles viennent, et leur nombre s'affiche dans le menu. **Valider** ouvre le compte ; **Refuser** le supprime (l'identifiant redevient libre).

> ℹ️ Les **adresses réservées** par compte (page **Adresses**) n'existent plus : la migration `2026-12-organizations.sql` supprime leur table. Un membre lit désormais ses mails par les listes de ses équipes, et lit ses mails par l'API avec un jeton de liste ([Organisations, équipes et listes](#organisations-équipes-et-listes)). Un compte qui n'est dans aucune organisation ne voit aucun mail.

**Gestion des comptes** (page **Utilisateurs**, puis clic sur un identifiant). Le détail d'un compte liste ses organisations, avec son rôle dans chacune. Un administrateur peut, pour un **autre** compte que le sien :

- **changer son rôle** : promouvoir un membre administrateur, ou l'inverse. L'effet est immédiat, sans reconnexion. Un administrateur redevenu membre perd les jetons qu'il avait créés pour les listes des équipes qu'il ne voit plus ([Jetons de liste](#organisations-équipes-et-listes)) ;
- **réinitialiser son mot de passe** : un mot de passe provisoire de 20 caractères est généré et affiché **une seule fois**, à transmettre à la personne. Ses sessions ouvertes sont fermées. À sa connexion suivante, seule la page **Mon compte** lui est ouverte, jusqu'à ce qu'elle choisisse un nouveau mot de passe (le provisoire étant le mot de passe actuel) ;
- **supprimer le compte** : il est déconnecté à sa requête suivante, il quitte ses organisations, ses équipes et ses listes, ses jetons sont supprimés, les mails restent.

Pour son propre compte, un administrateur change son mot de passe dans **Mon compte**. Il ne peut ni se supprimer ni changer son propre rôle, pour ne pas perdre son accès par erreur. Si le dernier administrateur perd son mot de passe, relancez `php bin/create-admin.php` avec son identifiant ([étape 2 bis](#2-bis-créer-un-administrateur-du-dashboard)).

**Mots de passe.** 12 caractères minimum et **72 octets** maximum (limite de `password_hash()`, qui ignorerait la suite sans rien dire ; un caractère accentué compte pour 2 octets). Changer son mot de passe dans **Mon compte** demande le mot de passe actuel, et ferme les **autres** sessions ouvertes du compte (autre navigateur, autre ordinateur) ; une réinitialisation par un administrateur les ferme toutes. Les actions des administrateurs sur les comptes sont écrites dans `var/log/api.log` (`[users] … par « identifiant »`), les changements de mot de passe aussi (`[account] …`).

### Connexion : blocage et bannissement

Chaque échec de connexion (mauvais mot de passe, identifiant inconnu) est compté pendant **24 heures**, de deux façons :

| Compteur | Seuil | Effet | Remise à zéro |
|---|---|---|---|
| Par **identifiant**, depuis une même adresse | **5 échecs** en 24 heures | Cet identifiant est **bloqué 72 heures** depuis cette adresse (`429`, en-tête `Retry-After`), même avec le bon mot de passe | Une connexion réussie à ce compte depuis cette adresse, avant le 5ᵉ échec |
| Par **adresse**, tous identifiants confondus | **30 échecs** en 24 heures | L'adresse est **bannie**, sans limite de durée et pour tous les comptes (`403`) | Jamais : une connexion réussie n'efface pas les échecs comptés pour l'adresse. Ils cessent seulement de compter au bout de 24 heures |

- Le blocage d'un identifiant ne vaut que pour l'adresse qui a échoué : quelqu'un d'autre ne peut pas bloquer votre compte, et vous pouvez vous connecter depuis une autre adresse.
- Une IPv4 est comptée à l'adresse exacte, une IPv6 par préfixe `/64` (sinon il suffirait de changer d'adresse dans son `/64`). Derrière un proxy, l'adresse est celle du client, déterminée comme pour le filtre IP (`proxy.trusted_proxies`).
- Pendant un blocage ou un bannissement, le mot de passe n'est même pas vérifié, et la tentative n'est pas comptée : insister ne prolonge pas un blocage, et ne rapproche pas du bannissement.
- Le bannissement ne ferme que la **connexion** au Dashboard (`POST /v1/app/signin`) : les sessions déjà ouvertes depuis cette adresse, les jetons développeurs et le relais ne sont pas concernés.
- Un bannissement ne se lève qu'en base, dans phpMyAdmin : `DELETE FROM mailpit_login_blocks WHERE ip_key = '203.0.113.10';`. Il n'y a pas de page du Dashboard pour cela. La requête exacte est écrite dans `var/log/api.log` au moment du bannissement.

> ⚠️ Toutes les personnes qui sortent par la **même adresse** (bureau, VPN, box) partagent le compteur de 30 échecs : quelques mots de passe oubliés le même jour, ou un script de test mal configuré, peuvent bannir tout un bureau, super administrateurs compris. Gardez l'accès à phpMyAdmin pour débannir.

Les blocages sont dans la table `mailpit_login_blocks` ([Requêtes utiles](#requêtes-utiles)), les échecs dans `mailpit_login_attempts` (gardés 24 heures).

### Organisations, équipes et listes

Pour partager des adresses de test entre plusieurs personnes, sans que chacun voie les mails des autres :

```
organisation « Acme »          domaines : acme.mail.amnesic.dev, fly.gutilabcloud.com
 ├─ équipe « QA »              préfixe qa-   →  qa-*@acme.mail.amnesic.dev, qa-*@fly.gutilabcloud.com
 │   ├─ liste « Inscriptions »   qa-inscription@acme.mail.amnesic.dev, qa-inscription-*@fly.gutilabcloud.com
 │   └─ liste « Factures »       qa-facture@acme.mail.amnesic.dev
 └─ équipe « Développement »   préfixe dev-  →  dev-*@…
```

| Objet | Ce que c'est | Règles |
|---|---|---|
| **Organisation** | Un nom, et un ou plusieurs **domaines** : un sous-domaine du domaine de test (`acme.mail.amnesic.dev`) ou un tout autre domaine (`fly.gutilabcloud.com`) | Un domaine n'appartient qu'à **une** organisation. 20 domaines au plus, toujours au moins un. Le domaine doit aussi arriver jusqu'à Mailpit : [Brancher un domaine](#brancher-un-domaine) |
| **Équipe** | Un nom, et un **préfixe** réservé sur **tous** les domaines de son organisation : `qa-` réserve `qa-*@acme.mail.amnesic.dev` et `qa-*@fly.gutilabcloud.com` | Préfixe de 32 caractères au plus (lettres minuscules, chiffres, `.` `_` `+` `-`, commençant par une lettre ou un chiffre), **définitif**. Deux équipes d'une organisation n'ont jamais de préfixes qui se chevauchent : `qa-` interdit `qa`, `q` et `qa-web-` aux autres |
| **Liste de mails** | Un nom, et des adresses ou des [motifs](#motifs--monapp-mailamnesicdev) pris dans l'espace de l'équipe. Une liste peut donc contenir un **sous-motif** de celui de l'équipe : dans l'équipe `qa-*@…`, la liste « Inscriptions » contient `qa-inscription@…` et `qa-inscription-*@…` | 255 adresses et motifs au plus par liste. Une adresse hors du préfixe ou des domaines de l'équipe est refusée. Une adresse peut figurer dans plusieurs listes de l'équipe |

Un compte peut appartenir à **plusieurs organisations**, et à plusieurs équipes, avec un rôle différent dans chacune. Quatre rôles :

| Rôle | Attribué par | Voit (page **Mails**, et pages de ses organisations, équipes et listes) | Peut |
|---|---|---|---|
| **Super administrateur** (rôle d'instance `admin`) | `bin/create-admin.php`, ou un autre super administrateur (page **Utilisateurs**) | Tous les mails | Créer et supprimer les organisations, leur attribuer et leur retirer des domaines, et tout ce que peuvent les rôles suivants, dans toutes les organisations |
| **Administrateur d'organisation** | Un super administrateur, ou un administrateur de l'organisation | Tous les mails des domaines de l'organisation (`*@domaine`) | Ajouter et retirer des membres de l'organisation, changer leur rôle ; créer, renommer et supprimer les équipes ; nommer et retirer leurs managers |
| **Manager d'équipe** | Un administrateur de l'organisation | Tous les mails de l'espace de l'équipe (`préfixe*@domaine`) | Ajouter des membres à l'équipe (parmi ceux de l'organisation) et retirer les simples membres ; créer et supprimer les listes, leurs adresses et leurs jetons |
| **Membre d'équipe** | Un manager de l'équipe | Les mails des adresses des listes auxquelles il est **abonné** | S'abonner aux listes de l'équipe et s'en désabonner ; créer un jeton pour une liste, supprimer ceux qu'il a créés |

Un compte ne voit rien d'autre : hors d'une organisation, d'une équipe ou d'une liste, aucun mail ne lui est ouvert.

**Mise en place**, dans l'ordre :

1. un **super administrateur** crée l'organisation avec son premier domaine (**Administration › Organisations**), puis, dans ses **Paramètres**, lui ajoute ses autres domaines et un premier administrateur ;
2. un **administrateur de l'organisation**, dans ses **Paramètres**, y ajoute les comptes (par leur identifiant exact : le compte doit déjà exister et être validé), crée les équipes avec leur préfixe (définitif ; le nom, lui, se change dans l'onglet **Paramètres** de l'équipe), et nomme leurs managers ;
3. un **manager** ajoute les membres de son équipe, crée les listes et leurs adresses ;
4. chaque **membre** ouvre l'équipe, s'abonne aux listes qui le concernent (leurs mails apparaissent alors sur la page de la liste, de l'équipe et de l'organisation, et dans **Mails**, y compris ceux déjà reçus), et crée au besoin un jeton pour une liste.

**Jetons de liste.** Sur la page d'une liste, tout compte qui voit l'équipe (ses membres, les administrateurs de l'organisation, les super administrateurs) crée un jeton `mpt_…` (un nom suffit). C'est la seule sorte de [jeton développeur](#jetons-développeurs) : il lit par l'API les mails des adresses et des motifs de la liste **telle qu'elle est au moment de l'appel** : une adresse ajoutée à la liste lui est ouverte aussitôt, une adresse retirée lui est fermée. Il n'est affiché qu'une fois. Son créateur, les managers de l'équipe et les administrateurs de l'organisation peuvent le supprimer. Il est supprimé avec sa liste, et il **suit son créateur** : il n'existe que tant que celui-ci voit l'équipe. Quand son créateur est retiré de l'équipe ou de l'organisation, cesse d'être administrateur de l'organisation ou super administrateur, ou que son compte est supprimé, ses jetons des listes des équipes qu'il ne voit plus sont supprimés aussitôt (`401` dès l'appel suivant). Ceux des autres comptes restent.

**Ce qui se passe quand…**

| Action | Effet |
|---|---|
| Un domaine est attribué à une organisation | Les mails déjà reçus sur ce domaine deviennent visibles par les administrateurs de l'organisation |
| Un domaine est retiré d'une organisation | Les adresses de ce domaine sont retirées des listes. Ses mails restent en base, visibles des seuls super administrateurs |
| Un membre est retiré d'une organisation | Il quitte aussi ses équipes et ses listes, et les jetons qu'il a créés pour leurs listes sont supprimés. Son compte reste |
| Un membre est retiré d'une équipe | Il est désabonné de ses listes : leurs mails disparaissent de ses pages, et l'équipe de sa barre latérale. Les jetons qu'il a créés pour ces listes sont supprimés, sauf s'il administre l'organisation (il voit toujours l'équipe) |
| Un administrateur d'organisation redevient simple membre | Les jetons qu'il a créés pour les listes des équipes dont il n'est pas membre sont supprimés |
| Un super administrateur redevient membre (page **Utilisateurs**) | Les jetons qu'il a créés pour les listes des équipes qu'il ne voit plus (ni membre de l'équipe, ni administrateur de l'organisation) sont supprimés |
| Un compte est supprimé | Il quitte ses organisations, ses équipes et ses listes, et tous ses jetons sont supprimés. Les mails restent |
| Une liste, une équipe ou une organisation est supprimée | Tout ce qu'elle contient l'est aussi (équipes, listes, abonnements, jetons de liste). Les **mails restent** en base, jusqu'à la [rétention](#rétention--7-jours-et-4096-mails-au-plus) |

Un mail visible par plusieurs personnes (liste partagée, manager, administrateur) est le même pour tous : sa suppression par l'une d'elles, ou par un jeton de liste, l'efface pour tout le monde. La rétention (7 jours, 4096 mails) reste commune à toute l'instance.

**Pages fermées.** Une organisation, une équipe ou une liste dont vous n'êtes pas membre répond `404`, comme si elle n'existait pas ; une action au-dessus de votre rôle répond `403`. Un administrateur d'organisation ne peut pas se retirer lui-même ni changer son propre rôle. Chaque action est écrite dans `var/log/api.log` (`[organizations] … par « identifiant »`).

#### Brancher un domaine

Attribuer un domaine à une organisation dans le Dashboard ne fait que **répartir** les mails déjà reçus par l'API. Pour que les mails de ce domaine arrivent, il faut aussi, côté serveur Mailpit :

1. un enregistrement **MX** pour ce domaine, vers le serveur Mailpit ([Partie 2 du tutoriel](../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations)) : un par sous-domaine d'organisation, ou un MX joker ; et, pour un domaine d'une autre zone (`fly.gutilabcloud.com`), un MX dans **sa** zone ;
2. que Mailpit accepte ses destinataires : `MP_SMTP_ALLOWED_RECIPIENTS` ([Partie 1](../docs/mailpit/01-podman.md#plusieurs-domaines)).

Le relais et l'API n'ont rien à configurer : ils transmettent et enregistrent tous les mails que Mailpit accepte.

## Page Statut

`https://api.amnesic.dev/v1/app/status` (menu **Statut** du Dashboard) : la connexion entre le [relais](../relay/README.md#ping-de-santé) et l'API sur les **dernières 24 heures**.

Le relais envoie un **ping de santé** (`POST /v1/health`) toutes les 30 secondes, depuis un processus à part : un gros mail en cours d'envoi ne le retarde pas. Chaque ping donne la latence du ping précédent (aller-retour HTTP mesuré par le relais) et le nombre de mails en attente et refusés dans Mailpit. L'API l'enregistre dans `mailpit_health_pings`, et supprime à cette occasion les pings de plus de **48 heures** : la table garde au plus 5 760 lignes.

| Bloc | Contenu |
|---|---|
| **État** | **Connecté** si le dernier ping date de 90 secondes au plus (3 pings manqués), sinon **Déconnecté depuis …** avec l'heure du dernier ping. **Aucun ping reçu** si la table est vide (relais d'une version précédente, ping désactivé, ou refusé) |
| Dernier ping | Heure (fuseau du Dashboard, `app.timezone`) et instance (`RELAY_LABEL`, en-tête `Mailpit-Label`) |
| Latence | Dernière latence, médiane et maximum sur 24 heures |
| Mails en attente / refusés | D'après le dernier ping. « inconnu » si le relais n'a pas pu joindre Mailpit |
| Disponibilité | Part des **créneaux de 5 minutes** qui ont reçu au moins un ping, sur 24 heures, ou depuis le premier ping si l'historique est plus court. Le créneau en cours ne compte pas tant que le relais est connecté |
| Graphique | Latence par créneau de 5 minutes : barre pleine jusqu'à la médiane, barre claire jusqu'au maximum, **bande rouge** quand aucun ping n'est arrivé (déconnexion). Survolez une barre pour le détail |
| Coupures | Chaque intervalle de **plus de 90 secondes** sans ping, du plus récent au plus ancien : début (dernier ping reçu), fin (ping suivant, ou « en cours »), durée |

La page se recharge toute seule chaque minute, sans prolonger la session : laissée ouverte, elle renvoie vers la connexion après `app.session_lifetime` d'inactivité (12 h), comme les autres pages. Le graphique est un SVG calculé par l'API : aucun script, aucune librairie externe (la CSP du Dashboard n'autorise que `dashboard.js`). Ses couleurs viennent de `dashboard.css`. Il suit le thème du Dashboard (clair ou sombre). Il est décrit en texte pour les lecteurs d'écran.

Les heures sont celles de l'horloge de PHP, en UTC dans la base. Le ping enregistre aussi l'IP du relais (`source_ip`).

> 💡 Une coupure n'est pas forcément une panne de l'API : relais arrêté ou redémarré, serveur Mailpit éteint, réseau coupé. Les mails ne sont pas perdus pour autant : ils attendent dans Mailpit et sont relayés au retour.

## Jetons développeurs

Un jeton développeur `mpt_…` est toujours un **jeton de liste** : un compte qui voit l'équipe (membre de l'équipe, administrateur de l'organisation ou super administrateur) le crée sur la page d'une liste ([Organisations, équipes et listes](#organisations-équipes-et-listes)), et le développeur l'envoie dans l'en-tête `Authorization: Bearer …`, depuis n'importe quelle IP.

Le jeton voit les mails dont l'un des destinataires (`To`, `Cc` ou `Bcc`) est une des adresses de sa liste, ou correspond à l'un de ses [motifs](#motifs--monapp-mailamnesicdev). La liste est lue à chaque appel : une adresse qu'un manager y ajoute est ouverte au jeton aussitôt, une adresse retirée lui est fermée. Les adresses sont comparées sans tenir compte des majuscules. Une adresse peut figurer dans plusieurs listes de l'équipe, donc être vue par plusieurs jetons.

Le jeton **suit son créateur** : il est supprimé dès que celui-ci ne voit plus l'équipe de la liste (retiré de l'équipe ou de l'organisation, rétrogradé, compte supprimé), et l'API répond alors `401`. Pour un jeton utilisé par une intégration continue, choisissez un créateur qui restera dans l'équipe.

> ℹ️ Les **jetons d'instance**, créés par un super administrateur sur l'ancienne page **Tokens** avec leurs propres adresses, n'existent plus : la migration `2026-12-list-tokens.sql` les supprime (voir [Créer les tables](#2-créer-les-tables)).

### Limite de requêtes : 120 par jeton toutes les 2 minutes

Chaque jeton a un **seau** de 120 requêtes. Chaque requête en prend une. Le seau ne se remplit pas au fil de l'eau : **toutes les 2 minutes, les seaux de tous les jetons repartent pleins, ensemble**, et ce qui n'a pas servi ne se reporte pas. Un script peut donc faire 120 requêtes entre deux recharges, d'affilée ou non. À son rythme habituel, une attente (`wait=60`) à la fois, comme le [SDK](../sdk/README.md), il en fait 2 ou 3. Une vérification par seconde, le rythme du SDK quand l'API ne peut pas attendre, peut atteindre la limite.

120 est la valeur par défaut : `tokens.rate_limit` dans `config.php` fixe la taille du seau, et `0` supprime la limite. La période de 2 minutes est fixe (`TokenRepository::REFILL_PERIOD`). Le chapitre **Jetons** de la documentation du Dashboard affiche la valeur de l'instance.

Seau vide, l'API répond `429`, sans rien faire, avec l'en-tête `Retry-After` : le nombre de secondes jusqu'à la prochaine recharge (de `1` à `120`).

```json
{"error": "trop de requêtes : 120 toutes les 2 minutes au plus pour un jeton, réessayez dans 37 s"}
```

- Une requête refusée ne prend rien dans le seau : réessayer après `Retry-After` suffit.
- Une attente (`wait=60`) ne compte qu'une requête, quelle que soit sa durée.
- Chaque jeton a son propre seau : deux jetons de la même liste ne se gênent pas. Le jeton du relais n'est pas limité.
- Le seau est en base (colonne `rate_remaining` de `mailpit_tokens`), à l'heure de MySQL : la limite vaut pour tous les processus PHP de l'hébergement. Chaque refus est écrit dans `var/log/api.log` (`[api-auth] jeton n° … limité`).
- La recharge n'a pas besoin de tâche planifiée : la première requête d'un jeton arrivée 2 minutes ou plus après la précédente recharge (`mailpit_token_refill`, une seule ligne) remplit les seaux de tous les jetons, en **une seule requête `UPDATE`**. Les requêtes simultanées attendent la fin de cette recharge, puis la trouvent faite.

### Motifs : `monapp-*@mail.amnesic.dev`

Pour qu'un jeton voie des adresses créées à la volée (une par test, par exemple `monapp-7f3a9c@mail.amnesic.dev`), mettez dans sa liste un **motif** plutôt que chaque adresse : sur la page de la liste, un manager de l'équipe saisit `monapp-*@mail.amnesic.dev` dans **Ajouter une adresse ou un motif** (ici dans une équipe au préfixe `monapp-`, d'une organisation qui possède le domaine `mail.amnesic.dev`). Le jeton voit alors les mails de toutes les adresses de `mail.amnesic.dev` qui commencent par `monapp-`, y compris celles qui n'existaient pas encore, et ceux reçus **avant** l'ajout du motif.

| Motif | Couvre | Ne couvre pas |
|---|---|---|
| `monapp-*@mail.amnesic.dev` | `monapp-1@…`, `monapp-inscription-42@…`, `monapp-@…` | `monapp@…` (sans tiret), `autre-monapp-1@…`, `monapp-1@sous.mail.amnesic.dev` |
| `*-monapp@mail.amnesic.dev` | `alice-monapp@…`, `test-42-monapp@…` | `monapp@…` |
| `monapp-*-test@mail.amnesic.dev` | `monapp-42-test@…`, `monapp-inscription-42-test@…` | `monapp-42@…`, `monapp-test@…` (il faut les deux tirets) |
| `*@mail.amnesic.dev` | toutes les adresses du domaine | les autres domaines |

Les règles :

- `*` remplace **n'importe quelle suite de caractères**, même vide ; c'est le seul joker (`?`, `%` et `_` sont des caractères ordinaires) ;
- `*` n'est permis **qu'avant le `@`** : le domaine est toujours exact (`monapp@*.amnesic.dev` est refusé) ;
- **un seul `*` par motif** : `monapp-*-*@…` est refusé (`**` équivaut à `*`, et compte pour un seul). Un motif à plusieurs `*` ajouté à une liste avant cette règle continue de fonctionner, mais ne peut plus être ajouté ;
- un motif reste dans l'**espace de l'équipe** de la liste (`préfixe*@domaine`) : le texte avant le `*` commence par le préfixe. Avec le préfixe `monapp-`, `monapp-*-test@…` est accepté, `*-monapp@…` et `*@mail.amnesic.dev` sont refusés ;
- comme les adresses, les motifs sont enregistrés et comparés en minuscules. Une lettre accentuée n'y vaut pas la lettre sans accent : `monapp-*@…` ne couvre pas `mönapp-1@…` ;
- une liste peut avoir des adresses et des motifs à la fois, et une adresse couverte par un motif peut aussi y figurer telle quelle.

Côté API, une adresse couverte par un motif s'utilise comme une adresse de la liste : `?address=monapp-7f3a9c@mail.amnesic.dev` (dans `GET /v1/messages`, `wait` compris, et `DELETE /v1/addresses`). Le motif lui-même s'utilise aussi, **tel qu'il figure dans la liste du jeton** : `?address=monapp-*@mail.amnesic.dev` filtre sur toutes les adresses qu'il couvre (un motif plus étroit, comme `monapp-42*@…`, répond `403`). `GET /v1/addresses` liste les motifs avec `"pattern": true`.

```bash
# Le dernier mail d'une adresse créée par un test, sans l'ajouter à la liste
curl -s 'https://api.amnesic.dev/v1/messages?address=monapp-7f3a9c@mail.amnesic.dev&limit=1' -H 'Authorization: Bearer mpt_…'

# Tous les mails des adresses du motif
curl -s 'https://api.amnesic.dev/v1/messages?address=monapp-*@mail.amnesic.dev' -H 'Authorization: Bearer mpt_…'
```

> ⚠️ Un motif large donne accès à beaucoup de mails : un motif égal à l'espace de l'équipe (`monapp-*@mail.amnesic.dev` dans l'exemple) montre au jeton **tous** les mails de l'équipe sur ce domaine, y compris ceux de ses autres listes. Si l'équipe a plusieurs projets, préférez un sous-motif propre à chacun (`monapp-inscription-*@…`).

> 💡 En Node.js / TypeScript, le SDK [`@gutilab/amnesic-mail`](../sdk/README.md) appelle ces routes pour vous : `waitForMessage()` attend le prochain mail (au-delà de 60 s si besoin) et le renvoie en entier, `extractCode()` et `extractLinks()` y lisent un code ou un lien.

### Lister les mails : `GET /v1/messages`

La liste ne donne que des **résumés** : adresses, sujet, extrait (`snippet`), dates, tags et description des pièces jointes. Le corps d'un mail (texte et HTML, jusqu'à 16 Mo chacun) et ses en-têtes se lisent un mail à la fois, avec [`GET /v1/messages/{id}`](#lire-un-mail--get-v1messagesid) : une page de 25 mails complets pourrait dépasser la mémoire allouée à PHP sur l'hébergement.

> ⚠️ Les versions précédentes renvoyaient `text` et `html` dans la liste. Un script qui les y lisait doit maintenant appeler `GET /v1/messages/{id}` avec l'`id` de chaque mail.

| Paramètre | Défaut | Rôle |
|---|---|---|
| `address` | toutes les adresses et motifs du jeton | une seule adresse : l'une des siennes, ou une adresse couverte par l'un de ses motifs ; ou l'un de ses motifs, tel quel (voir [Motifs](#motifs--monapp-mailamnesicdev)). `403` sinon, `400` pour un motif invalide |
| `limit` | `5` | nombre de mails renvoyés (1 à 25) |
| `offset` | `0` | nombre de mails à sauter |
| `page` | `1` | numéro de page, à la place d'`offset` : `offset = (page - 1) × limit`. Les deux ensemble : `400` |
| `since` | aucun | date ISO 8601 **avec fuseau** (`2026-11-09T14:03:00Z`, `2026-11-09T15:03:00.250+01:00`) : seulement les mails reçus par Mailpit **strictement après** (`created_at`, à la milliseconde près). Date invalide ou sans fuseau : `400` |
| `wait` | aucun | 1 à 60 secondes : attendre qu'un mail **complet** arrive (voir [Attendre un mail](#attendre-un-mail--wait-et-since)). Hors de ces bornes : `400` |

```bash
# Le dernier mail reçu par une adresse : son résumé, et son « id » pour lire le mail complet
curl -s 'https://api.amnesic.dev/v1/messages?address=essai@test.mondomaine.fr&limit=1' -H 'Authorization: Bearer mpt_…'

# Les mails 26 à 50 de toutes les adresses du jeton
curl -s 'https://api.amnesic.dev/v1/messages?limit=25&page=2' -H 'Authorization: Bearer mpt_…'
```

```json
{
  "total": 12,
  "count": 1,
  "limit": 1,
  "offset": 0,
  "page": 1,
  "messages": [
    {
      "id": "2qGgGUqCw5N3mAOHzyFGoJ",
      "message_id": "2CJGY3JTeKc0YxSLai06kR@mailpit",
      "from": { "name": "Alice", "address": "alice@exemple.fr" },
      "to": [ { "name": "", "address": "essai@test.mondomaine.fr" } ],
      "cc": [], "bcc": [], "reply_to": [],
      "subject": "Votre code",
      "snippet": "Votre code de confirmation : 482913",
      "return_path": "alice@exemple.fr",
      "tags": [],
      "size": 1053210,
      "attachments": 1,
      "username": null,
      "label": null,
      "date": "2026-11-09T08:31:20.000Z",
      "created_at": "2026-11-09T08:31:20.474Z",
      "received_at": "2026-11-09T08:31:21.205Z",
      "complete": true,
      "truncated": false,
      "parts": [
        { "part_id": "2", "kind": "attachment", "file_name": "devis.pdf", "content_type": "application/pdf",
          "content_id": "", "size": 1048576, "status": "stored" }
      ]
    }
  ]
}
```

| Champ | Contenu |
|---|---|
| `total` | nombre de mails correspondants (toutes pages confondues) · `count` : nombre de mails dans cette réponse |
| `id` | ID du mail dans Mailpit : c'est lui qu'attendent `GET /v1/messages/{id}` et `DELETE /v1/messages/{id}` |
| `snippet` | début du texte du mail (résumé calculé par Mailpit) : suffit parfois pour lire un code court |
| `date` | en-tête `Date` du mail · `created_at` : réception par Mailpit · `received_at` : réception par l'API (UTC, ISO 8601) |
| `complete` | `true` quand toutes les pièces attendues sont enregistrées |
| `truncated` | `true` si le relais a raccourci le mail, trop volumineux pour l'API (texte, HTML, voire en-têtes : voir [Mails trop volumineux](#mails-trop-volumineux--tronqués-par-le-relais)). Le mail complet n'est alors que dans Mailpit |
| `parts[].status` | `stored` (enregistrée), `pending` (pas encore reçue) ou `too_large` (au-delà de la limite, non enregistrée). Le contenu des pièces n'est pas téléchargeable par l'API |
| `label`, `username` | en-tête `Mailpit-Label` (`RELAY_LABEL`) et utilisateur SMTP authentifié, ou `null` |
| `waited_ms` | seulement avec `wait` : durée de l'attente, en millisecondes (`0` : un mail correspondait déjà) |

### Attendre un mail : `wait` et `since`

Pour tester un envoi (inscription, mot de passe oublié…), le script n'a pas à interroger l'API en boucle : avec `wait`, **la réponse attend** qu'au moins un mail corresponde aux filtres (`address`, `since`), au plus `wait` secondes (60 au maximum). Avec `since`, seuls les mails arrivés **après** l'heure notée comptent : c'est ce qui permet d'attendre un **nouveau** mail.

Le scénario type : noter l'heure, déclencher l'envoi, attendre.

```bash
JETON='mpt_…'
ADRESSE='essai@test.mondomaine.fr'

# 1. Noter l'heure (UTC), juste avant l'envoi
DEPUIS=$(date -u +%Y-%m-%dT%H:%M:%SZ)

# 2. Déclencher l'envoi (formulaire, appel à votre application…)

# 3. Attendre le mail, 60 s au plus (--max-time : un peu plus que wait)
curl -s --max-time 70 -H "Authorization: Bearer $JETON" \
  "https://api.amnesic.dev/v1/messages?address=$ADRESSE&since=$DEPUIS&wait=60&limit=1"
```

La réponse a le format habituel, avec en plus `waited_ms` :

| Cas | Réponse |
|---|---|
| Un mail est déjà là, ou arrive pendant l'attente | `200` dès la vérification suivante (une par seconde) : `"count": 1`, le mail dans `messages`. Lisez-le ensuite avec `GET /v1/messages/{id}` |
| Rien n'arrive à temps | `200` au bout de `wait` secondes, avec `"total": 0`, `"count": 0` et `"messages": []` |
| Paramètre invalide, adresse d'un autre jeton | `400`, `403` tout de suite, sans attendre |

Règles :

- **Seuls les mails complets comptent** (`"complete": true` : toutes les pièces jointes reçues par l'API). Le relais envoie un mail puis ses pièces, une par une : sans cette règle, la réponse pourrait arriver avant la pièce jointe attendue. Avec `wait`, la réponse elle-même ne contient que des mails complets (`total` compris). Sans `wait`, la liste montre aussi les mails incomplets, avec `"complete": false`.
- `since` compare la date de **réception par Mailpit** (`created_at`), à la milliseconde près, comme les dates renvoyées par l'API : un mail n'est pas « après » son propre `created_at`. Pour attendre le mail suivant, `since` peut donc être le `created_at` du dernier mail lu.
- L'attente porte sur les filtres (`address`, `since`), pas sur la page : avec `offset` ou `page`, la page renvoyée peut être vide.
- Le jeton du relais peut aussi attendre (tous les mails, depuis les IP de `webhook.allowed_ips`).
- Une attente ne compte qu'une requête dans la [limite du jeton](#limite-de-requêtes--120-par-jeton-toutes-les-2-minutes). Si l'API répond sans attendre (jeton sans adresse, mails déjà là mais pas ceux que vous cherchez), ne relancez pas plus d'une fois par seconde.

> ⚠️ `since` est comparé à l'horloge du **serveur Mailpit**. Si l'horloge de la machine qui lance le test avance, le mail peut sembler arrivé « avant » `since` et ne jamais être pris en compte. Dans le doute, prenez comme repère le `created_at` du mail le plus récent de l'adresse (`GET /v1/messages?address=…&limit=1`), avant l'envoi.

> 💡 Dans une URL, un `+` devient une espace : écrivez le fuseau `%2B01:00`, ou utilisez `Z` (UTC). Un fuseau dont le `+` a été perdu en route (`2026-11-09T15:03:00 01:00`) est quand même accepté.

> ⚠️ **Durée des requêtes.** Une requête avec `wait=60` dure jusqu'à 60 secondes. Si la limite de durée de PHP (`max_execution_time`) est plus courte, l'API la relève à `wait` + 30 secondes (`set_time_limit`). Sur l'hébergement mutualisé OVH, cette limite est déjà largement supérieure à 60 s. Derrière un proxy ou un CDN ([plus bas](#derrière-un-proxy-ou-un-cdn)), son délai d'attente doit aussi dépasser 60 s. Côté client, donnez à `curl` un `--max-time` supérieur à `wait` (70 pour 60).

> ⚠️ Chaque attente occupe un processus PHP et une connexion MySQL (une seule, gardée pendant l'attente : une petite requête `SELECT 1 … LIMIT 1` par seconde, puis la liste à la fin). L'hébergement limite le nombre de processus PHP simultanés : évitez de lancer des dizaines d'attentes en parallèle. Si le client abandonne (`Ctrl+C`, `--max-time` trop court), PHP ne s'en aperçoit en général qu'en écrivant la réponse : l'attente continue alors jusqu'à l'arrivée d'un mail ou la fin du délai.

### Lire un mail : `GET /v1/messages/{id}`

Le mail complet, s'il a été reçu par l'une des adresses du jeton (`To`, `Cc` ou `Bcc`) : les mêmes champs que dans la liste, plus `text`, `html` et `headers`. Sinon `404`, comme pour un mail inconnu : l'API ne dit pas si un mail existe pour d'autres adresses.

```bash
# Ex. pour y lire un code de confirmation (l'« id » vient de la liste)
curl -s 'https://api.amnesic.dev/v1/messages/2qGgGUqCw5N3mAOHzyFGoJ' -H 'Authorization: Bearer mpt_…'
```

```json
{
  "id": "2qGgGUqCw5N3mAOHzyFGoJ",
  "message_id": "2CJGY3JTeKc0YxSLai06kR@mailpit",
  "from": { "name": "Alice", "address": "alice@exemple.fr" },
  "subject": "Votre code",
  "snippet": "Votre code de confirmation : 482913",
  "complete": true,
  "truncated": false,
  "parts": [ { "part_id": "2", "kind": "attachment", "file_name": "devis.pdf", "…": "…" } ],
  "…": "… (tous les champs de la liste)",
  "text": "Votre code de confirmation : 482913\n",
  "html": "<p>Votre code de confirmation : <b>482913</b></p>",
  "headers": { "Subject": [ "Votre code" ], "Content-Type": [ "multipart/mixed; boundary=…" ] }
}
```

| Champ | Contenu |
|---|---|
| `text`, `html` | corps du mail, ou `null` pour un mail reçu par l'ancien webhook direct de Mailpit (résumé seulement) |
| `headers` | en-têtes du mail : nom => liste de valeurs (`{}` si inconnus) |
| `parts` | description des pièces, comme dans la liste : leur contenu n'est pas téléchargeable par l'API |

> 💡 Dans un script : `ID=$(curl -s '…/v1/messages?address=…&limit=1' -H 'Authorization: Bearer mpt_…' | jq -r '.messages[0].id')`, puis `curl -s "…/v1/messages/$ID" …`.

### Ses adresses : `GET /v1/addresses`

```bash
curl -s 'https://api.amnesic.dev/v1/addresses' -H 'Authorization: Bearer mpt_…'
```

```json
{ "count": 2, "addresses": [ { "address": "alice@test.mondomaine.fr", "messages": 3, "pattern": false }, { "address": "monapp-*@test.mondomaine.fr", "messages": 12, "pattern": true } ] }
```

Adresses et motifs, par ordre alphabétique. Pour un motif (`"pattern": true`), `messages` compte les mails dont au moins un destinataire correspond au motif, chacun une seule fois.

### Supprimer des mails

```bash
# Un mail
curl -s -X DELETE 'https://api.amnesic.dev/v1/messages/2qGgGUqCw5N3mAOHzyFGoJ' -H 'Authorization: Bearer mpt_…'

# Tous les mails d'une adresse (par exemple avant de lancer un test)
curl -s -X DELETE 'https://api.amnesic.dev/v1/addresses?address=essai@test.mondomaine.fr' -H 'Authorization: Bearer mpt_…'

# Tous les mails des adresses d'un motif du jeton
curl -s -X DELETE 'https://api.amnesic.dev/v1/addresses?address=monapp-*@test.mondomaine.fr' -H 'Authorization: Bearer mpt_…'
```

La suppression efface le mail de la base et ses pièces jointes de `var/messages/`. Bon à savoir :

- un mail envoyé à **plusieurs** adresses est supprimé pour toutes, y compris pour les autres jetons qui le voyaient ;
- le mail reste dans **Mailpit** : seule la copie de l'API est supprimée ;
- `DELETE /v1/addresses` ne retire pas l'adresse (ni le motif) de la liste du jeton : seul un manager le fait, sur la page de la liste.

## Rétention : 7 jours et 4096 mails au plus

L'API supprime les mails toute seule, base **et** fichiers (leur ligne dans `mailpit_messages`, leurs pièces dans `mailpit_parts`, leur dossier `var/messages/<mailpit_id>/`) :

| Règle | Réglage | Quand |
|---|---|---|
| Mails reçus par Mailpit il y a plus de 7 jours (colonne `created_at`) | `webhook.max_age_days` (`7`, `0` = jamais) | au nettoyage |
| Au-delà des 4096 mails les plus récents (ordre d'arrivée dans l'API) | `webhook.max_messages` (`4096`, `0` = sans limite) | à chaque **nouveau** mail, et au nettoyage |

**Nettoyage automatique, sans tâche planifiée** : après une requête acceptée du relais (un mail, une pièce jointe, ou son ping de santé toutes les 30 secondes : le nettoyage a donc lieu même quand aucun mail n'arrive), l'API nettoie si le dernier nettoyage date de plus de **15 minutes**. Sa date est dans `var/messages/.maintenance`, verrouillé pendant le nettoyage : deux requêtes simultanées ne nettoient pas en même temps. Une erreur de nettoyage ne fait jamais échouer la requête du relais : elle est écrite dans `var/log/api.log` (`[maintenance] …`), et le nettoyage est retenté 15 minutes plus tard. Chaque nettoyage qui supprime quelque chose y écrit un résumé.

Les suppressions se font par paquets de 200 mails, 1000 au plus par nettoyage automatique. Une grosse purge (après avoir baissé une limite, ou à la mise à jour) continue dès la requête suivante du relais.

Le nettoyage retire aussi ce que personne n'efface, une fois **sans modification depuis 1 heure** (jamais un envoi en cours) :

- les fichiers temporaires `var/messages/.upload-…` d'une pièce jointe dont l'envoi a été interrompu (PHP arrêté, délai dépassé) ;
- les dossiers `var/messages/<ID>/` d'un mail qui n'est plus en base (effacement raté après une suppression) ;
- les fichiers d'un dossier qu'aucune pièce de `mailpit_parts` ne référence.

Un mail supprimé (purge, Dashboard, `DELETE`) **pendant** l'envoi d'une de ses pièces ne laisse pas de fichier : l'API efface la pièce reçue et répond `404`.

Gardez les mêmes valeurs côté Mailpit ([Partie 1, étape 3](../docs/mailpit/01-podman.md#étape-3--créer-le-fichier-de-configuration-de-mailpit)) : `MP_MAX_MESSAGES=4096` et `MP_MAX_AGE=7d`. Mailpit et l'API conservent alors les mêmes mails. Ce n'est pas obligatoire : l'API garde sa propre copie de chaque mail, et la limite de Mailpit ne joue que pendant une panne de l'API (les mails pas encore relayés que Mailpit supprimerait).

> 💡 Le relais déclenche le nettoyage, ne serait-ce que par son ping de santé toutes les 30 secondes : s'il est arrêté, rien n'est supprimé. Pour nettoyer quand même, lancez **`php bin/cleanup.php`** dans le dossier `api/` de l'hébergement (SSH, s'il est inclus dans votre offre). Il fait tout le nettoyage tout de suite, jusqu'au bout, et affiche un résumé :
>
> ```
> Nettoyage terminé :
>   Mails de plus de 7 jours supprimés  : 12
>   Mails au-delà des 4096 plus récents : 0
>   Fichiers temporaires effacés        : 1
>   Dossiers sans mail en base effacés  : 0
>   Fichiers sans pièce en base effacés : 0
> ```
>
> Pour l'automatiser (facultatif) : envoyez `bin/cleanup.php` en FTP, puis Espace client OVH → **Hébergements** → onglet **Tâches planifiées - Cron** (parfois sous **Plus**) → **Ajouter une planification** : commande `api/bin/cleanup.php` (chemin depuis la racine FTP), langage PHP 8.4 ou plus, une fois par jour. Le script refuse d'être appelé depuis le web (`404`, et `bin/` est bloqué par le `.htaccess`).

Pour supprimer un mail à la main, supprimez sa ligne dans `mailpit_messages` (ses lignes de `mailpit_parts` et `mailpit_message_recipients` partent avec elle) : son dossier `var/messages/<mailpit_id>/` est effacé par un nettoyage suivant, une fois resté 1 heure sans modification. Plus simple : un jeton développeur dont la liste contient son adresse peut le supprimer, base et fichiers (`DELETE /v1/messages/{id}`).

## Logs : rotation à 10 Mo

Les erreurs PHP et les requêtes refusées (`[auth]`, `[ip-filter]`, `[https]`, `[signin]`…) sont écrites dans `log_file`, `var/log/api.log` par défaut. Les robots qui scannent Internet le remplissent vite : l'API l'archive toute seule.

**Rotation** : quand `api.log` atteint **10 Mo** (`log_max_size`), il est renommé en `api.log.1`, et un nouveau `api.log` repart de zéro. L'archive précédente est remplacée. `var/log/` ne contient donc jamais plus de deux logs d'environ 10 Mo. Rien à vider à la main, rien à planifier.

| Fichier | Contenu |
|---|---|
| `var/log/api.log` | le log en cours |
| `var/log/api.log.1` | l'archive : le log d'avant la dernière rotation |
| `var/log/api.log.lock` | fichier vide : verrou de la rotation |

- **Quand ?** Au début de chaque requête, avant toute écriture dans le log : un simple `stat` du fichier, sans coût notable. `bin/cleanup.php` fait la même vérification.
- **Requêtes simultanées.** Une seule archive le fichier (verrou sur `api.log.lock`, sans attente), puis vérifie de nouveau sa taille une fois le verrou obtenu. Les autres voient le nouveau fichier : l'archive n'est jamais remplacée par un log presque vide.
- **Erreur.** Si le renommage est impossible (droits de `var/log/`), la requête est servie normalement et le log continue dans le même fichier, avec une ligne `[log] archivage de « … » en « … » impossible` à chaque requête.
- **Protection.** Les trois fichiers sont inaccessibles depuis le web : le dossier `var/` est interdit, et le `.htaccess` refuse aussi les noms en `.log`, `.log.1` et `.lock`.

> 💡 Pour garder plus d'historique, augmentez `log_max_size` (ex. `50 * 1024 * 1024` : deux fichiers d'environ 50 Mo). `0` désactive la rotation : déconseillé, le log grossit alors sans limite.

## HTTPS obligatoire

Le jeton du relais, les jetons développeurs, le mot de passe et le cookie du Dashboard ne circulent jamais en clair. Deux protections, l'une derrière l'autre :

| Où | Requête en `http://` | Réponse en HTTPS |
|---|---|---|
| `.htaccess` (racine **et** `public/`, pour les deux dossiers racines possibles) | `GET` / `HEAD` : `301` vers la même URL en `https://`. Les autres méthodes passent à PHP | `Strict-Transport-Security: max-age=31536000` (`mod_headers`) |
| PHP (`ForceHttpsMiddleware`), même si `mod_rewrite` est absent | `GET` / `HEAD` : `301`. Autres méthodes : `403` JSON, **sans lire le corps** (rediriger un `POST` le ferait renvoyer en clair, ou changer en `GET`) | Même en-tête HSTS |

- **Détection.** Une requête est en HTTPS si Apache indique `HTTPS=on` ou le port `443`. Chez OVH, le port est le signe fiable (méthode recommandée par OVH : `%{SERVER_PORT}` dans le `.htaccess`), `HTTPS` n'étant pas toujours fixé derrière leur frontal. Derrière un [proxy de confiance](#derrière-un-proxy-ou-un-cdn), c'est l'en-tête `X-Forwarded-Proto` qui décide.
- **HSTS.** Après une première visite en HTTPS, le navigateur n'essaie plus `http://` pendant un an, même si on tape l'adresse sans `https://`. Pas de `preload` : l'inscription dans les navigateurs serait difficile à annuler.
- **Journal.** Une requête refusée est écrite dans `var/log/api.log` (`[https] requête en clair refusée depuis « IP » : POST /v1/messages`). Si elle portait un en-tête `Authorization` (`GET` redirigé compris), le log l'indique, sans la valeur : ce jeton a circulé sans chiffrement, changez-le.
- **Cookie de session.** Le cookie du Dashboard est marqué `Secure` d'après la même détection : il n'est jamais envoyé en clair. Les exemples `curl` de la page d'une liste suivent la même détection : ils sont en `https://`, même derrière le frontal OVH.
- **Relais.** `RELAY_API_URL` doit commencer par `https://` : le relais refuse de démarrer sinon (`http://` n'est accepté que vers `localhost`, pour des tests).

> ⚠️ Activez le certificat SSL de l'hébergement **avant** : voir l'[étape 4](#4-brancher-le-domaine-apiamnesicdev).

> 💡 **Développement local** (`php -S`, `http://localhost:8080`) : mettez `'force_https' => false` dans `config.php`. Plus de redirection, de `403` ni d'en-tête HSTS côté PHP, et le cookie du Dashboard n'est plus `Secure` en `http://`. Les `.htaccess`, eux, redirigent toujours (`php -S` ne les lit pas). Ne le faites jamais sur l'hébergement.

## Derrière un proxy ou un CDN

Sur un hébergement OVH sans option CDN, l'IP du client est dans `REMOTE_ADDR` : laissez `proxy.trusted_proxies` vide. Cette IP sert au filtre du relais et à la limitation des connexions au Dashboard (par adresse), et apparaît dans leur journal. Si vous activez un CDN devant l'API, listez ses adresses dans `proxy.trusted_proxies`. L'IP réelle sera alors lue dans `X-Forwarded-For`, mais **uniquement** pour les requêtes qui viennent de ces adresses. Sans cette précaution, n'importe qui pourrait envoyer un faux en-tête pour se faire passer pour le serveur Mailpit.

Il en va de même pour le protocole : l'en-tête `X-Forwarded-Proto` (`https` ou `http`, la dernière valeur s'il y en a plusieurs) n'est lu que pour ces adresses. Un CDN qui joint l'hébergement en `http://` **doit** donc être listé, sinon chaque page est redirigée vers `https://` à l'infini (« Trop de redirections »). Le `.htaccess` laisse passer à PHP une requête qui annonce `X-Forwarded-Proto: https` : c'est PHP qui vérifie qu'elle vient bien d'un proxy de confiance.

Le délai d'attente du proxy ou du CDN (temps maximal avant la réponse) doit dépasser 60 secondes : sinon, une requête `GET /v1/messages?wait=60` est coupée avant la fin de l'attente ([Attendre un mail](#attendre-un-mail--wait-et-since)).
