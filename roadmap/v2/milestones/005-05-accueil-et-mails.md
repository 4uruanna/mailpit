# Étape 5.5 — Accueil et mails

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.3 — Droits et périmètre](005-03-droits-et-perimetre.md), [5.4 — Connexion, inscription et mots de passe](005-04-connexion-inscription-et-mots-de-passe.md), [3.5 — Pièces jointes en PostgreSQL](003-05-pieces-jointes-en-postgresql.md), [4.8 — Routes développeurs](004-08-routes-developpeurs.md) · **Taille** : L

## Objectif

Un compte connecté retrouve l'Accueil et la lecture des mails de la V1 : liste filtrée et actualisée toutes les 5 s, page d'un mail en onglets, HTML isolé, pièces jointes téléchargées et jamais rendues, suppression sans redirection ouverte. Les URL et les filtres restent identiques, et les textes ne citent plus Mailpit ([D18](001-01-decisions-architecture.md)). Le contenu des pièces est lu dans PostgreSQL par `Amnesic.PartStore` ([3.5](003-05-pieces-jointes-en-postgresql.md), [D24](001-01-decisions-architecture.md)) : plus aucun fichier n'est lu ni effacé. Le composant de liste de mails est prêt pour les pages d'organisation, d'équipe et de liste de [5.6](005-06-organisations-domaines-et-membres.md) et [5.7](005-07-equipes-listes-et-abonnements.md). L'étape se livre en deux demandes de fusion : Accueil et listes, puis page d'un mail, pièces et suppression.

## Existant V1

- **Accueil** ([`HomeController.php`](../../../api/src/Action/Dashboard/HomeController.php), [`home.php`](../../../api/templates/home.php), HOME) : « Bonjour x », cartes des organisations (données de la barre latérale), abonnements (bloc masqué pour un super administrateur sans abonnement ; seules les listes des équipes dont le compte est encore membre, triées par organisation, équipe, liste puis id, DAT-LIST-01), 8 derniers mails du périmètre dans la région `latest` (`data-auto-refresh="/v1/app?auto=1"`), lien « Tous les mails (N) ». États vides : « Aucun mail pour l'instant. », « Vous n'êtes abonné à aucune liste. », « Vous n'êtes membre d'aucune organisation. » (super administrateur, avec un lien vers « Administration › Organisations ») ou « Vous n'êtes dans aucune organisation. » (autre compte, avec son identifiant à transmettre).
- **Mails** ([`MessagesController.php`](../../../api/src/Action/Dashboard/MessagesController.php), [`messages.php`](../../../api/templates/messages.php), MAILS) : tous les mails du périmètre. La description dépend du périmètre (tout, vide, adresses, motifs) ; pour tout : « Tous les mails reçus par Mailpit et transmis par le relais. ».
- **Liste partagée** ([`mailbox.php`](../../../api/templates/mailbox.php), MAILBOX, MAILBOX-ADDR) :
  - utilisée par Mails, organisation, équipe et liste ;
  - régions `filters` (`data-refresh-when-idle`) et `results`, actualisées par `dashboard.js` (JS-AUTOREFRESH) avec l'URL de la page et `auto=1` ;
  - filtre d'adresses (`details.dropdown`, recherche locale sans `name`), tri par l'en-tête « Reçu le », 50 par page ;
  - étiquettes « incomplet » et « tronqué » ; sélection `data-selection autocomplete=off` avec `data-confirm` et `{n}` ;
  - adresses proposées : toutes pour un super administrateur sur « Mails », sinon les adresses exactes du périmètre et les adresses reçues couvertes par ses motifs. Une adresse choisie sans mail reste proposée avec 0. Tri alphabétique ;
  - état vide « … quelques secondes après leur arrivée dans Mailpit. ».
- **Filtre** ([`MessageFilter.php`](../../../api/src/Dashboard/MessageFilter.php), FILTER) : `address` en tableau ou en chaîne, normalisée, 320 octets au plus, dédoublonnée, 200 au plus ; `sort=asc` (défaut : plus récent d'abord) ; `page` de 6 chiffres au plus, sinon 1. `query()` écrit une query string RFC 3986 (`address%5B0%5D=alice%40test.fr`) sans `sort=desc` ni `page=1`.
- **Contexte** ([`Context.php`](../../../api/src/Dashboard/Context.php), CRUMBS, MESSAGE) : fil d'Ariane (« Administration › Organisations › … » pour un super administrateur non membre), filtres gardés dans le lien de retour, sujet coupé à 60 caractères avec « … », « (sans sujet) ». Mail ouvert depuis `/v1/app/messages/{id}` ou `/v1/app/(organizations|teams|lists)/{id}/messages/{messageId}`.
- **Page d'un mail** ([`message.php`](../../../api/templates/message.php), MESSAGE) :
  - onglets `?tab=mail|attachments|headers` avec compteurs ;
  - De, À, Cc, Bcc, Répondre à, Return-Path, « Date du mail », « Reçu par Mailpit », « Reçu par l'API », taille, tags, « ID Mailpit », Message-ID ;
  - HTML par défaut s'il existe, sinon texte (`?view=text`) ; images distantes avec `?images=1` ; « Ouvrir dans un onglet » ;
  - bannière « tronqué » citant `webhook.max_body_size` et Mailpit ;
  - textes pour les mails reçus en résumé seulement, citant « l'ancien webhook direct de Mailpit » ;
  - `404` « Mail inconnu. » pour un ID hors de `[A-Za-z0-9_-]+`, inconnu ou hors périmètre.
- **HTML isolé** (MSG-HTML) :
  - `/messages/{id}/html`, `404` « Ce mail n'a pas de version HTML. » ;
  - `cid:` remplacés par des URI `data:` en base64 (pièces stockées de type `image/…`) ; `<base target="_blank">` injecté ;
  - CSP `sandbox allow-popups allow-popups-to-escape-sandbox; default-src 'none'; img-src data:` (`data: https: http:` avec `images=1`), `style-src 'unsafe-inline'` (+ `https:`), `font-src data:` (+ `https:`), `base-uri 'none'; form-action 'none'; frame-ancestors 'self'` ;
  - `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: no-referrer` ; l'iframe a `sandbox="allow-popups allow-popups-to-escape-sandbox"`.
- **Pièces** (MSG-PART) : l'onglet `attachments` marque une pièce `pending` « pas encore reçue » et une pièce `too_large` « trop volumineuse, non enregistrée ». `/messages/{id}/parts/{partId}` (`[0-9.]+`) sert la pièce `stored` seulement, sinon `404` « Pièce jointe indisponible. ». `Content-Disposition: attachment; filename="<repli ASCII>"; filename*=UTF-8''<rawurlencode>`, type validé par regex sinon `application/octet-stream`, `CSP: sandbox; default-src 'none'`, `nosniff`, nom par défaut `piece-<partId>`.
- **Suppression** (MSG-DELETE, MSG-BACK) :
  - `POST /messages/delete` : `ids[]` validés et dédoublonnés ; « Aucun mail sélectionné. », « 500 mails au maximum par suppression. », « Aucun mail supprimé : ils l'avaient déjà été. », « 1 mail supprimé. », « %d mails supprimés. » ;
  - `POST /messages/{id}/delete` : « Ce mail n'existe plus. » ou « 1 mail supprimé. » ;
  - seuls les mails du périmètre sont supprimés, en base et sur disque, avec `[delete] fichiers de %s pas tous effacés` si besoin ;
  - champ `back` (8192 caractères au plus) : chemin accepté par `#^/v1/app/(?:messages|(?:organizations|teams|lists)/[0-9]{1,10})$#D`, filtres relus puis réécrits, sinon retour à `/v1/app/messages` ;
  - confirmation « … (Ils restent dans Mailpit.) ».
- **Tests** :
  - dans [`DashboardTest`](../../../api/tests/Http/DashboardTest.php) : `testSignedInAdminSeesMessagesAndNeedsCsrf`, `testTruncatedMessageHasABadge`, `testMessageShowsItsHtmlVersionByDefault`, `testMailListHasAnAddressSearchAndRefreshesItself`, `testUnknownMessageShowsAnHtmlErrorPage` ;
  - dans [`NavigationTest`](../../../api/tests/Http/NavigationTest.php) : `testBreadcrumbLeadsFromHomeToTheOpenedMail`, `testBreadcrumbLeadsBackToTheFilteredList`, `testEachPageShowsItsMailsAmongThoseTheAccountSees`, `testEachMailListRefreshesItselfFromItsOwnPage`, `testADeletedMailLeadsBackToItsPage`, `testHomeGivesAnOverviewOfTheAccount` ;
  - dans [`MembersTest`](../../../api/tests/Http/MembersTest.php) : `testMemberOnlySeesAndDeletesMailsOfHisLists`, `testAdministratorStillSeesEveryMail` ;
  - dans [`OrganizationsTest`](../../../api/tests/Http/OrganizationsTest.php) : `testAccountOutsideEveryOrganizationSeesNoMail` (aucun mail, « Aucun mail à afficher pour l'instant », pas de lien « Adresses », `404` sur `/v1/app/messages/m2` et `/v1/app/addresses`, « Vous n'êtes dans aucune organisation. » sur l'Accueil) ;
  - [`ContextTest`](../../../api/tests/Unit/Dashboard/ContextTest.php) (8), [`MessageFilterTest`](../../../api/tests/Unit/Dashboard/MessageFilterTest.php) (9).

## Travail à réaliser

1. **Requêtes** : compléter `Amnesic.Messages` ([4.8](004-08-routes-developpeurs.md)), avec l'option `within:` de [5.3](005-03-droits-et-perimetre.md).
   - `list/2` : `count` + page, colonnes de résumé seulement (DAT-VIS-01), tri `created_at, id` dans les deux sens.
   - `find/2` de [4.8](004-08-routes-developpeurs.md) : le mail et ses pièces, chacune avec son `id` interne, jamais son contenu.
   - `recipients/1`, `recipients_matching/1` et `count_by_address/2`, tri octet par octet ([D6](001-01-decisions-architecture.md)).
   - `delete_many/2` de [4.8](004-08-routes-developpeurs.md) : les ID cochés, et parmi eux ceux du périmètre du compte. `delete_matching/1` ne sert jamais ici : elle supprime toute une portée. Les contenus des pièces partent par cascade dans la même transaction ([3.5](003-05-pieces-jointes-en-postgresql.md)) : rien à effacer après le commit.
2. **`AmnesicWeb.Dashboard.MessageFilter`** :
   - `from_query/1` accepte une liste (`address[]=`), une table (`address[0]=`, clés triées comme des entiers) ou une chaîne ;
   - normalisation par `Amnesic.Mail.Address` ([3.3](003-03-objets-valeur-et-parseurs.md)), 320 octets au plus, 200 adresses au plus, ordre de première apparition ;
   - `query/2` reproduit `http_build_query(…, PHP_QUERY_RFC3986)` : `address%5B0%5D=…`, `%40`, `%20`, et paramètres supplémentaires (`nil` = absent). `URI.encode_query(paires, :rfc3986)` (Elixir 1.12 et plus) suffit si les clés sont déjà numérotées (`"address[0]"`) et les `nil` retirés avant : son jeu non réservé (`A-Za-z0-9-._~`) est celui de `rawurlencode` (à vérifier contre les cas de `MessageFilterTest`). `Plug.Conn.Query.encode/1`, lui, ne convient pas : il écrit `address[]=` et encode en `www-form`.
3. **`AmnesicWeb.Dashboard.Context`** : constructeurs `mails/0`, `organization/3`, `team/4`, `list/6`, avec leurs entrées `within` ([5.3](005-03-droits-et-perimetre.md)) ; les trois derniers sont appelés par [5.6](005-06-organisations-domaines-et-membres.md) et [5.7](005-07-equipes-listes-et-abonnements.md). Fonctions `message_path/2`, `crumbs_with/3` et `@path_pattern` (le motif V1 ancré par `\A…\z`). Sujet coupé par `Amnesic.Text.cut/2`, en points de code.
4. **Composant `AmnesicWeb.Dashboard.Mailbox`** (fonction HEEx + `mailbox_assigns/3`) : HTML de `mailbox.php` repris, régions, attributs `data-*`, pagination, étiquettes, adresses proposées selon MAILBOX-ADDR. L'URL d'actualisation est celle de la page + `auto=1`. La réponse automatique est la page entière, comme en V1 : `dashboard.js` n'en garde que les régions, et ne remplace une région que si son HTML a changé. Le champ `_csrf_token` est masqué autrement à chaque réponse ([5.2](005-02-sessions-csrf-et-flash.md)) : il sort de la région `results`. Le formulaire de suppression porte un `id`, et `<.csrf_field form="<id>" />` ([5.1](005-01-gabarit-design-system-et-securite.md)) est posé juste avant la région, même quand la liste est vide, car le formulaire peut arriver avec une actualisation.
5. **Accueil** (`HomeController.index`, route `GET /v1/app` du pipeline `:require_user`) : sections de [5.3](005-03-droits-et-perimetre.md), abonnements, `list/2` limité à 8, total pour « Tous les mails (N) ». Il remplace la page `/v1/app` minimale de [5.2](005-02-sessions-csrf-et-flash.md).
6. **Mails et page d'un mail** (`MessagesController`) : `index` et `show` pour `/v1/app/messages…`. La page d'un mail est rendue par une fonction partagée, `render_message(conn, context, id)` : mail lu avec le `within` du contexte, onglets, vue, images, lien de retour. Les actions `message` de [5.6](005-06-organisations-domaines-et-membres.md) et [5.7](005-07-equipes-listes-et-abonnements.md) (`/organizations|teams|lists/{id}/messages/{messageId}`) chargent leur ressource par `Load` ([5.3](005-03-droits-et-perimetre.md)), construisent le contexte et l'appellent.
7. **`/html`** :
   - `cid:` remplacés comme en V1 (regex `cid:([^"'\s)>]+)` sans casse, option `i`, valeur décodée puis brute) ; le contenu de chaque image vient de `Amnesic.PartStore.read/1` ([3.5](003-05-pieces-jointes-en-postgresql.md)) ;
   - type d'image validé, sinon `image/png` ;
   - `<base target="_blank">` après la balise `<head>`, sinon en tête ;
   - les trois en-têtes de la V1 posés par le contrôleur. Le plug de [5.1](005-01-gabarit-design-system-et-securite.md) n'ajoute que `Cache-Control` et `nosniff`.
8. **`/parts/{partId}`** :
   - pièce trouvée dans le mail rendu par `find/2`, puis `Amnesic.PartStore.read/1` : `{:ok, binaire, taille}` → `send_resp/3` avec `Content-Length`, comme la V1 ; `:error` (pièce `pending`, `too_large` ou sans contenu) → `404` « Pièce jointe indisponible. » ;
   - si E3 impose la lecture par blocs ([1.2](001-02-essais-de-faisabilite.md), [3.5](003-05-pieces-jointes-en-postgresql.md)), `read_chunks/2` alimente `Plug.Conn.chunk/2`, en-têtes inchangés (voir Points d'attention pour `Content-Length`) ;
   - repli ASCII par `[^A-Za-z0-9._ -]` → `_` ;
   - `filename*` encodé comme `rawurlencode` (tout sauf `A-Za-z0-9-_.~`) ;
   - type validé et mis en minuscules, en-têtes V1.
9. **Suppression** : `delete_selected` et `delete_one`, textes V1, `back_to/1` (8192 octets, motif, filtres relus par `MessageFilter`), `303` par `see_other/2` ([5.2](005-02-sessions-csrf-et-flash.md)). La ligne V1 `[delete] fichiers de %s pas tous effacés` n'a plus d'objet : il n'y a plus de fichier.
10. **Textes neutres**, relus et figés en [9.6](009-06-documentation-de-la-reception.md) :

    | V1 | V2 |
    |---|---|
    | « Tous les mails reçus par Mailpit et transmis par le relais. » | « Tous les mails reçus par le serveur de réception et transmis par le relais. » |
    | « … après leur arrivée dans Mailpit. » | « … après leur arrivée sur le serveur de réception. » |
    | « (Ils restent dans Mailpit.) », « (Il reste dans Mailpit.) » | « (Une copie brute reste au plus 7 jours sur le serveur de réception.) » |
    | Bannière : `webhook.max_body_size` ; « Le mail complet reste lisible dans Mailpit tant qu'il n'y est pas supprimé. » | `API_MAX_BODY_SIZE` ; « Une copie brute reste au plus 7 jours sur le serveur de réception. » |
    | « Reçu par Mailpit » ; « ID Mailpit » | « Reçu par le serveur de réception » ; « ID du mail » |
    | « … arrivé par l'ancien webhook direct de Mailpit (résumé seulement). » et texte des en-têtes | « Corps non disponible : ce mail n'a été transmis qu'en résumé. » ; « En-têtes non disponibles : ce mail n'a été transmis qu'en résumé. » |

    « 7 jours au plus » est vrai avec Mailpit (`MP_MAX_AGE=7d`, [Partie 1](../../../docs/mailpit/01-podman.md)), qui reçoit jusqu'au jalon 9, comme avec l'archive du relais Elixir qui le remplace ([7.8](007-08-refus-archive-et-commandes.md), confirmé en 9.6). Aucune sauvegarde ne prolonge cette copie : ni les mails ni la file du relais ne sont sauvegardés ([D26](001-01-decisions-architecture.md)).
11. **Mesure** : script de semis (4096 mails, 1000 adresses, 200 motifs, une pièce de 8 Mio ; SQL joué par `psql` sur `amnesic_preprod`, comme en [3.6](003-06-retention-et-maintenance.md) : `mix contract.seed` n'écrit aucun mail) et mesure du 95e centile de `/v1/app`, `/v1/app/messages` (avec et sans filtre, `?auto=1` compris) et d'une page de mail. Seuil proposé : 500 ms en préproduction. `EXPLAIN ANALYZE` des requêtes de comptage relu ; un index ajouté par migration si besoin. Pic de mémoire de la BEAM relevé pendant dix téléchargements simultanés de la pièce de 8 Mio.
12. **Tests dans un navigateur.** Job CI bloquant `dashboard-a11y` (nom proposé), ajouté à `v2.yml` ([1.6](001-06-socle-elixir-et-ci.md)) : Playwright (à vérifier ici) pilote Chromium contre une instance de test démarrée dans le job, avec la table de pages et le jeu de données du test de parcours de [5.1](005-01-gabarit-design-system-et-securite.md). Playwright ne sert qu'en CI et n'entre jamais dans les pages servies. [11.1](011-01-audit-des-parcours.md) réutilise ce job et y ajoute le contrôle d'accessibilité, d'où son nom.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [1.3](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Accueil : sections, 8 derniers mails, « Tous les mails (N) » (HOME) | Identique | — |
| URL et filtres : `address[]` ≤ 200, `sort=asc`, `page`, query RFC 3986 exacte (FILTER) | Identique | — |
| 50 par page, tri `created_at, id`, actualisation 5 s par `?auto=1` (MAILBOX, AUTO-REQ) | Identique | — |
| Adresses proposées et comptées sans accents (`cafe` = `café`) (MAILBOX-ADDR) | Comparaison et tri exacts | EC-05 ([D6](001-01-decisions-architecture.md)) |
| Onglets, `?view=text`, `?images=1`, métadonnées (MESSAGE) | Identique, libellés neutres | EC-26 (textes) |
| CSP, `X-Frame-Options` et `Referrer-Policy` propres à `/html` ; `cid:` → `data:` (MSG-HTML) | Identique, images lues dans PostgreSQL | — |
| Pièces en `attachment`, type validé, CSP `sandbox`, `Content-Length` (MSG-PART) | Identique, contenu lu dans PostgreSQL | — (sauf lecture par blocs, Points d'attention) |
| `/html` et `/parts` sur le périmètre global (MSG-CTX-GAP) | Identique ([5.3](005-03-droits-et-perimetre.md)) | — |
| Suppression : 500 au plus, textes, périmètre, `back` contre la redirection ouverte (MSG-DELETE, MSG-BACK) | Identique ; contenus des pièces supprimés dans la même transaction | — |
| Fil d'Ariane, sujet coupé à 60 (CRUMBS) | Identique | — |
| Textes citant Mailpit ou `webhook.max_body_size` | Textes neutres du point 10 | EC-26 |

## Tests

- **Portés** (ExUnit, CI, avec l'aide `DashboardBrowser` de [5.2](005-02-sessions-csrf-et-flash.md)) : tous les tests cités plus haut. Pour `testEachPageShowsItsMailsAmongThoseTheAccountSees`, `testEachMailListRefreshesItselfFromItsOwnPage` et `testADeletedMailLeadsBackToItsPage`, les cas de la page « Mails » sont écrits ici. Les cas des pages d'organisation, d'équipe et de liste, et des mails ouverts depuis elles, s'ajoutent en [5.6](005-06-organisations-domaines-et-membres.md) et [5.7](005-07-equipes-listes-et-abonnements.md). URL d'actualisation attendue au caractère près : `/v1/app/messages?address%5B0%5D=alice%40test.fr&amp;sort=asc&amp;auto=1`.
- **Nouveaux** :
  - en-têtes exacts de `/html`, avec et sans `images=1`, plus `no-store` et `nosniff` ;
  - `cid:` encodé en `%40`, `<head>` absent ; `CID:` en majuscules remplacé comme `cid:` ;
  - `/parts` : octets et SHA-256 identiques à ceux reçus par [4.4](004-04-reception-des-pieces.md) ; nom accentué avec guillemet, type invalide ; pièce `pending` ou `too_large`, ou ligne de contenu absente → `404` « Pièce jointe indisponible. » ;
  - suppression d'un mail à pièces : plus aucune ligne de `part_contents` pour lui (contrôle par `Amnesic.PartStore`, [3.5](003-05-pieces-jointes-en-postgresql.md)) ;
  - `back` : `//mondomaine.fr`, `https://mondomaine.fr/v1/app/messages`, `/v1/app/users`, 8193 caractères, filtres injectés (`address[0]=x&evil=1`) → seuls les filtres connus reviennent ;
  - 501 ID → refus, ID d'un mail hors périmètre ignoré ;
  - un super administrateur coche 1 mail sur 3 : il en reste 2 ;
  - deux requêtes `?auto=1` de suite, sans changement en base : chaque zone `[data-refresh-region]` est identique octet pour octet, sur l'Accueil et sur « Mails », liste vide comprise ; les pages de [5.6](005-06-organisations-domaines-et-membres.md) et [5.7](005-07-equipes-listes-et-abonnements.md) s'ajoutent à ce test ;
  - `café@…` filtré ne montre pas `cafe@…` ;
  - aucun texte de ces pages ne contient « Mailpit » (aussi vérifié par le test de parcours de [5.1](005-01-gabarit-design-system-et-securite.md)) ;
  - mesure du point 11, lancée à la main en préproduction et sur la CI avec le tag `lent`.
- **Navigateur** (job `dashboard-a11y`, bloquant) :
  - aucune erreur CSP dans la console sur les pages du test de parcours, sauf celles du HTML d'un mail, dont la CSP bloque exprès les images distantes ;
  - actualisation (JS-AUTOREFRESH) : la région `results` n'est pas remplacée tant qu'aucun mail n'arrive ; elle l'est après un nouveau mail, et les cases cochées le restent ;
  - filtre d'adresses ouvert pendant une actualisation : il est épargné ;
  - sélection et compteur (JS-SELECTION), puis confirmation avec `{n}` remplacé par le nombre coché (JS-CONFIRM) et suppression ;
  - bouton Copier (JS-COPY) : ajouté en [5.8](005-08-jetons-de-liste.md), où il arrive.
- **Recette manuelle** de `dashboard.js` en préproduction, pour ce que ce job ne joue pas : recherche sans accents (JS-SEARCH), retour arrière du navigateur (JS-PAGESHOW), tiroir sous 960 px (JS-DRAWER). Ce qui y paraît incommode va dans la liste de [5.1](005-01-gabarit-design-system-et-securite.md), sans changer `dashboard.js`.

## Critères d'acceptation

- [ ] Les tests portés et nouveaux passent en CI, avec celui de [5.1](005-01-gabarit-design-system-et-securite.md) marqué « vert à partir de 5.5 » ; le job `dashboard-a11y` est vert.
- [ ] En préproduction, un mail injecté dans la chaîne de préproduction ([2.6](002-06-preproduction-sur-la-machine.md), [D28](001-01-decisions-architecture.md)) apparaît dans la liste ouverte en moins de 10 s, sans recharger la page.
- [ ] Le même parcours (filtrer, ouvrir, voir le HTML, télécharger une pièce, supprimer, revenir à la liste filtrée) passe avec le JavaScript coupé, l'actualisation automatique en moins. La pièce téléchargée a le SHA-256 de l'original.
- [ ] Le seuil de performance est atteint, ou un seuil révisé est écrit avec sa mesure dans [le fichier du jalon](005-dashboard-phoenix.md) ; le pic de mémoire des téléchargements simultanés tient dans le budget de [3.5](003-05-pieces-jointes-en-postgresql.md).
- [ ] L'outil de comparaison de [5.1](005-01-gabarit-design-system-et-securite.md) a été passé sur les pages de l'étape : chaque différence avec la V1 est couverte par le registre de [1.3](001-03-specification-du-contrat-v1.md), ou corrigée.
- [ ] Les écarts du tableau (EC-05, EC-26) sont à jour au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Points d'attention

- Chaque onglet ouvert relit sa page entière toutes les 5 s, comptages d'adresses compris : c'est le principal coût en base du Dashboard. PubSub ([D14](001-01-decisions-architecture.md)) n'est pas utilisé ici, par choix : une liste rendue côté serveur ne gagne rien à une notification.
- **Pièces en mémoire.** Un téléchargement lu entier copie la pièce dans la BEAM et dans le processus PostgreSQL ([3.5](003-05-pieces-jointes-en-postgresql.md)) ; plusieurs téléchargements simultanés s'additionnent. L'intégration des images `cid:` charge aussi leurs octets, comme en V1 : une page HTML avec beaucoup d'images intégrées peut peser plusieurs fois `API_MAX_ATTACHMENT_SIZE` (à mesurer sur le corpus de [1.5](001-05-corpus-mime-de-reference.md)).
- **`Content-Length` et lecture par blocs.** Une réponse en `chunked` n'a pas de `Content-Length` : le navigateur n'affiche plus la taille du téléchargement. Si E3 impose les blocs, poser `Content-Length` à la taille connue sans `chunked` (Bandit, à vérifier) ; à défaut, l'écart est proposé au registre de [1.3](001-03-specification-du-contrat-v1.md).
- `Plug.Conn.Query` décode `address[0]=…` en table : l'ordre des adresses doit être reconstruit, faute de quoi les URL réécrites diffèrent de celles de la V1.
- Le tri des adresses proposées passe de `ksort` PHP à l'ordre des octets : identique pour des adresses ASCII en minuscules, différent seulement pour les adresses accentuées.
- Les mails reçus en résumé ne viennent que d'un ancien mode V1. Ils auront disparu par la rétention de 7 jours avant la bascule ; la branche est gardée par prudence, avec un texte neutre.
