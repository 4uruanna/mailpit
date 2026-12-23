# Étape 5.1 — Gabarit, design system et sécurité

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [3.1 — Projet, configuration et journal](003-01-projet-configuration-et-journal.md), [3.2 — HTTPS, en-têtes et IP cliente](003-02-https-en-tetes-et-ip-cliente.md) · **Taille** : M

## Objectif

Toute réponse sous `base_path + /v1/app` (pages, assets, erreurs) porte les en-têtes de sécurité de la V1. Les assets V1 sont servis à la même URL, avec les mêmes règles de cache et sans session. Un gabarit HEEx reproduit le HTML de la V1 : en-tête de page, barre latérale, fil d'Ariane, flash, icônes, avatar. Les pages d'erreur `4xx`/`5xx` sont rendues dans ce gabarit. Un test parcourt toutes les pages du Dashboard et échoue sur un script ou un style en ligne ([D13](001-01-decisions-architecture.md)).

Le design system est repris **sans refonte** : mêmes fichiers, mêmes classes, même HTML. La revue de l'interface et du parcours est le [Jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md). Cette étape ouvre la liste où chaque étape du jalon 5 note ce qu'elle repère, pour [11.1](011-01-audit-des-parcours.md).

Cette étape ne crée ni session ni droit. Le gabarit reçoit le compte, les sections de navigation et le flash par ses assigns : [5.2](005-02-sessions-csrf-et-flash.md) et [5.3](005-03-droits-et-perimetre.md) les remplissent.

## Existant V1

- **En-têtes** ([`SecurityHeaders.php`](../../../api/src/Dashboard/SecurityHeaders.php), SEC-HEADERS) : `Cache-Control: no-store`, `Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self' data:; connect-src 'self'; frame-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: same-origin`. [`DashboardMiddleware`](../../../api/src/Middleware/DashboardMiddleware.php) les pose sur toute réponse du groupe `/app`, **sauf un en-tête déjà posé par la page** : c'est ainsi que `/html` et `/parts` gardent leur propre CSP ([5.5](005-05-accueil-et-mails.md)). Aucun script ni style en ligne : le JS lit des attributs `data-*` (SEC-NO-INLINE).
- **Assets** (route `GET /v1/app/assets/{name}` dans [`Kernel.php`](../../../api/src/Kernel.php), [`View.php`](../../../api/src/Dashboard/View.php), AS-ROUTE à AS-TYPES) :
  - la route est hors du groupe `/app` : elle n'ouvre pas de session et ne pose aucun cookie ;
  - nom accepté par `^[a-z0-9-]+\.(?:css|js|woff2)$` et fichier présent, sinon `404` HTML. `inter-LICENSE.txt` n'est donc pas servi ;
  - version = 10 premiers caractères hexadécimaux de `xxh3(contenu)`. Avec `?v=` égal à la version courante : `Cache-Control: public, max-age=31536000, immutable`. Sinon : `private, max-age=300` ;
  - dans la CSS, `url(inter-latin.woff2)` devient l'URL versionnée de la police ;
  - types : `text/css; charset=utf-8`, `text/javascript; charset=utf-8`, `font/woff2`. Les en-têtes de sécurité s'appliquent aussi ;
  - fichiers de [`templates/assets/`](../../../api/templates/assets/dashboard.css) : `dashboard.css` (61 Ko), [`dashboard.js`](../../../api/templates/assets/dashboard.js), `inter-latin.woff2`, `inter-latin-ext.woff2`, `inter-LICENSE.txt`.
- **Gabarit** ([`layout.php`](../../../api/templates/layout.php), LAYOUT) :
  - en-tête : `robots noindex, nofollow`, `color-scheme`, deux `theme-color` (`#f6f6f7` clair, `#08080b` sombre), titre « X · Amnesic Mail », favicon SVG en URI `data:`, `preload` de `inter-latin.woff2`, feuille de style ;
  - `<script src>` dans `<head>` **sans `defer`** (JS-NODEFER) : le thème est appliqué avant le premier rendu ;
  - sur la page Statut seulement, `<meta http-equiv="refresh" content="60; url=…/v1/app/status?auto=1">` ;
  - corps : lien « Aller au contenu », barre latérale (Accueil, une section par organisation, Documentation et ses chapitres, Administration : Organisations, Utilisateurs avec compteur, Statut), carte « Mon compte », bascule de thème `data-theme-toggle`, formulaire `POST` « Déconnexion », bouton de menu mobile, fil d'Ariane `nav.breadcrumb`, flash `<div class="flash …" role="status">` sauf sur signin/signup ;
  - version invité sans menu (`body.is-guest`) : connexion, inscription, erreurs hors session.
- **Aides** ([`View.php`](../../../api/src/Dashboard/View.php), [`Icons.php`](../../../api/src/Dashboard/Icons.php)) : `$url()` ajoute `base_path` ; dates `d/m/Y H:i:s` dans `app.timezone`, `—` si absente ; tailles « 512 o », « 12,4 Ko », « 3,1 Mo » ; icônes SVG décoratives, nom inconnu refusé (DS-ICONS) ; avatar = initiale, teinte `tone-0` à `tone-5` = `crc32(minuscules(clé)) % 6`, classes `me` et `lg` (DS-AVATAR).
- **Pages d'erreur** ([`ErrorPage.php`](../../../api/src/Dashboard/ErrorPage.php), [`error.php`](../../../api/templates/error.php), ERROR-PAGE, R-405) :
  - titres : 400 « Requête invalide », 403 « Accès refusé », 404 « Page introuvable », 405 « Méthode non autorisée », ≥ 500 « Erreur interne », autres « Requête refusée » ;
  - messages par défaut : 404 « Cette page n'existe pas : vérifiez l'adresse. », 405 « Cette page n'accepte pas la méthode X (seulement GET, POST). », 500 « … écrite dans le log de l'API (var/log/api.log). », autres « Cette requête ne peut pas être traitée. » ;
  - le message propre d'une `4xx` est affiché, jamais celui d'une `5xx` ni d'une `405` ; détail « Détail de l'erreur (debug) » seulement si `debug` ; le flash n'est jamais consommé ;
  - si le rendu échoue, une page minimale (« Retour à l'accueil ») est envoyée avec la ligne `[dashboard] page d'erreur %d impossible à afficher, page minimale envoyée : …` ;
  - `405` + `Allow` pour une méthode non routée, `OPTIONS` compris.
- **Tests** : dans [`DashboardTest`](../../../api/tests/Http/DashboardTest.php), `testStaticAssetsAreVersionedAndOpenNoSession`, `testUnknownDashboardUrlWithoutSession`, `testWrongMethodShowsAnHtmlErrorPage` ; [`ErrorPageTest`](../../../api/tests/Unit/Dashboard/ErrorPageTest.php) (4) ; [`IconsTest`](../../../api/tests/Unit/Dashboard/IconsTest.php) (4).

## Travail à réaliser

1. **Fichiers.** Copier les cinq fichiers de `api/templates/assets/` dans `v2/api/priv/dashboard/`, sans modification. La licence d'Inter est gardée dans le dépôt et n'est pas servie.
2. **`AmnesicWeb.Dashboard.Assets`**, calculé à la compilation (`@external_resource` sur chaque fichier) :
   - table `nom → {contenu, type, version}` limitée à `dashboard.css`, `dashboard.js` et aux deux polices ;
   - version = 10 premiers caractères hexadécimaux de SHA-256 du contenu servi. `xxh3` n'existe pas dans OTP : seule la valeur de `?v=` change ;
   - dans la CSS, `url(x.woff2)` devient `url("x.woff2?v=<version>")`, URL relative au dossier des assets : le résultat ne dépend pas de `API_BASE_PATH` ;
   - `fetch/1` vérifie d'abord le nom avec `\A[a-z0-9-]+\.(?:css|js|woff2)\z`.
3. **Route et contrôleur.** `get "/v1/app/assets/:name", AmnesicWeb.Dashboard.AssetController, :show`, dans un pipeline `:dashboard_assets` sans session ni parseur. Le contrôleur applique les deux `Cache-Control` V1, les types exacts, aucun `ETag` ni `Set-Cookie`. Un nom inconnu lève l'erreur `404` du Dashboard. `Plug.Static` n'est pas utilisé : il ne compare pas `?v=` à la version courante. Ce choix tient la règle de [3.1](003-01-projet-configuration-et-journal.md) et [3.5](003-05-pieces-jointes-en-postgresql.md) : aucun `Plug.Static`, aucun fichier servi hors de cette table.
4. **En-têtes.** Plug `AmnesicWeb.Plugs.DashboardSecurityHeaders` dans l'Endpoint, à côté de `ApiSecurityHeaders` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)) :
   - il vise le chemin décodé sous `base_path + /v1/app`, avec la même fonction que le choix HTML/JSON de [3.1](003-01-projet-configuration-et-journal.md) ;
   - `register_before_send` pose chacun des cinq en-têtes **seulement s'il est absent**, donc aussi sur les `404`, `405` et `500` ;
   - les valeurs sont dans un attribut du module, comparées octet pour octet par les tests ;
   - retirer `put_secure_browser_headers` du routeur généré : ses valeurs ne sont pas celles de la V1.
5. **Gabarits.** `AmnesicWeb.Layouts` : `root.html.heex` pour l'en-tête, `app` (connecté) et `guest` (invité) pour le corps.
   - Reprendre balise par balise le HTML de `layout.php`, classes et attributs `data-*` compris, puisque `dashboard.css` et `dashboard.js` sont inchangés.
   - Garder le `<script src>` dans `<head>`, sans `defer`.
   - Assigns attendus : `page_title`, `current_user`, `nav_sections`, `pending_users`, `crumbs`, `flash`, `meta_refresh`. Ils valent `nil` ou `[]` tant que [5.2](005-02-sessions-csrf-et-flash.md) et [5.3](005-03-droits-et-perimetre.md) ne sont pas faites.
   - Retirer du générateur le script de thème en ligne, les classes Tailwind et daisyUI, `<.link method="post">` et toute commande `Phoenix.LiveView.JS` ([1.6](001-06-socle-elixir-et-ci.md)).
6. **Composants** (`AmnesicWeb.DashboardComponents`) :
   - `<.icon name="trash" />` : une clause par icône, SVG repris de `Icons.php` ; un nom inconnu lève une erreur ;
   - `favicon_uri/0` ;
   - `<.avatar user={…} class="me" />` : teinte `rem(:erlang.crc32(String.downcase(clé)), 6)` ;
   - `<.post_form action={…} confirm={…}>` : vrai `<form method="post">` avec le champ CSRF de [5.2](005-02-sessions-csrf-et-flash.md) et `data-confirm` (JS-CONFIRM). Avec un `id` et `csrf={false}`, le champ est posé à part par `<.csrf_field form="<id>" />` (attribut HTML `form`), pour un formulaire placé dans une zone actualisée ([5.5](005-05-accueil-et-mails.md)) ;
   - `AmnesicWeb.Format` : `date/1` sur `Amnesic.Time.local/2` ([3.4](003-04-schema-postgresql.md)), `bytes/1` avec les seuils et la virgule V1 ;
   - `AmnesicWeb.Dashboard.url/1`, équivalent de `$url()`, sur le mécanisme `script_name` de [3.1](003-01-projet-configuration-et-journal.md).
7. **Bannière.** Variable facultative `API_DASHBOARD_BANNER` (texte brut, 300 caractères au plus, déjà au tableau de [3.1](003-01-projet-configuration-et-journal.md)). Si elle est posée, chaque page, invité compris, affiche `<div class="flash warn" role="status">` en tête du contenu, texte échappé. Elle sert aux annonces des bascules, jalons 6 et 9, et des changements d'interface du jalon 11 ([1.7](001-07-strategie-de-bascule-et-communication.md)). Poser, changer ou retirer le texte demande un redémarrage : [6.4](006-04-recette-de-preproduction.md) l'affiche puis la retire, [6.5](006-05-bascule-de-production.md) la pose pour la bascule de l'API et la retire à la clôture ; au jalon 9, elle annonce la bascule de la réception ([9.3](009-03-bascule-de-production.md)). Plus de 300 caractères : configuration invalide, la release ne démarre pas (EC-18).
8. **Pages d'erreur.** `AmnesicWeb.ErrorHTML` (minimal depuis [3.1](003-01-projet-configuration-et-journal.md)) passe au gabarit `guest` :
   - titres et messages V1 ; message propre affiché pour une `4xx` autre que `405` ;
   - texte 500 : « Une erreur est survenue sur le serveur. Elle a été écrite dans le journal de l'API (journalctl -u <unité>). ». L'unité est la valeur de `API_UNIT_NAME` ([3.1](003-01-projet-configuration-et-journal.md)) : `amnesic-api`, ou `amnesic-api-preprod` en préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)), jamais un nom écrit en dur ;
   - détail seulement avec `API_DEBUG=true`, jamais de requête SQL ;
   - rendu protégé par `try` : page minimale et ligne `[dashboard]` V1 ajoutée au catalogue `Amnesic.Log` ;
   - [5.2](005-02-sessions-csrf-et-flash.md) ajoute la lecture de la session et [5.3](005-03-droits-et-perimetre.md) les organisations dans la barre, pour les `4xx` seulement.
9. **`404` et `405`.** Route attrape-tout `match :*, "/*path"` en dernier dans le scope `/v1/app` :
   - méthodes possibles calculées par `Phoenix.Router.route_info/4`, comme en [3.1](003-01-projet-configuration-et-journal.md), en appliquant aussi la table des contraintes d'URL V1 ([`Kernel.php`](../../../api/src/Kernel.php) : `{id:[0-9]+}`, `{id:[A-Za-z0-9_-]+}`, `{partId:[0-9.]+}`, `{chapter:[a-z-]+}`) ;
   - au moins une méthode → `405`, `Allow` dans l'ordre `GET, POST`, message V1 ; sinon `404` ;
   - plug `AmnesicWeb.Plugs.DashboardParams` sur les routes : un paramètre hors contrainte → `404` générique, comme le routeur V1 ;
   - `OPTIONS` → `405` ([D25](001-01-decisions-architecture.md)).
10. **Test de parcours** `AmnesicWeb.DashboardCrawlTest` :
    - il énumère les routes `GET` de `/v1/app` dans `AmnesicWeb.Router.__routes__/0`, avec une table de substitution des paramètres vers un jeu de données semé (organisation, équipe, liste, jeton, mail HTML avec pièces, mail tronqué, compte en attente, ping). Une route `GET` sans entrée dans la table fait échouer le test ;
    - il charge chaque URL sous cinq profils (invité, super administrateur, administrateur d'organisation, manager, membre), avec et sans `?auto=1` pour les pages actualisées ;
    - il échoue sur : `<script>` sans `src`, `<style>`, attribut `style`, attribut `on*`, URL `javascript:`, attributs `phx-*`, `data-method` ou `data-csrf` (dépendance à `phoenix_html.js`), script ou feuille externe ;
    - il vérifie les cinq en-têtes exacts sur chaque réponse, sauf `/html` et `/parts`, vérifiés en [5.5](005-05-accueil-et-mails.md).

    Bibliothèque d'analyse HTML : `LazyHTML`, fournie avec les tests de Phoenix 1.8, ou `Floki` (à vérifier). Les étapes 5.2 à 5.11 complètent la table et le jeu de données au fil des pages ; les quatre profils connectés s'ajoutent avec les sessions de [5.2](005-02-sessions-csrf-et-flash.md) et les droits de [5.3](005-03-droits-et-perimetre.md).
11. **Liste des points d'interface.** Fichier `v2/api/docs/points-d-interface.md` (nom proposé), créé ici et complété par chaque étape du jalon 5. Une ligne par constat : page, ce qui gêne (parcours long, texte obscur, contraste, focus, libellé de formulaire, état vide peu clair), où on l'a vu (test, recette, relecture). Rien n'y est corrigé pendant le portage. Elle est remise à [11.1](011-01-audit-des-parcours.md) comme point de départ de l'audit.
12. **Outil de comparaison avec la V1.** Script `v2/contract/pages/compare-pages` (nom proposé), lancé à la main sur le poste. Il ne tourne pas en CI et ne bloque rien.
    - Il ouvre les mêmes URL sur l'API PHP et sur Phoenix : celles de la table du test de parcours, sous les cinq profils. Il se connecte de chaque côté par le formulaire de connexion, donc à partir de [5.4](005-04-connexion-inscription-et-mots-de-passe.md).
    - Les deux API ont le même jeu de données : celui de la suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)), chargé par ses adaptateurs `php` et `phoenix` et complété des comptes et des mails que demandent ces pages.
    - Il normalise les blancs, les entités, les ID, les dates, `?v=` et le jeton CSRF, puis affiche les différences page par page.
    - Elles sont relues à la fin de chaque étape de 5.4 à 5.11. Une différence voulue est couverte par le registre de [1.3](001-03-specification-du-contrat-v1.md) ; toute autre est corrigée.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [1.3](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Cinq en-têtes exacts, sauf s'ils sont déjà posés par la page (SEC-HEADERS) | Identique | — |
| Aucun script ni style en ligne (SEC-NO-INLINE) | Identique, garanti par le test de parcours | — |
| `/v1/app/assets/{name}`, regex, licence non servie, aucune session (AS-ROUTE) | Identique | — |
| Version `xxh3` sur 10 caractères (AS-VERSION) | SHA-256 sur 10 caractères ; mêmes règles `immutable` / `private, max-age=300` | EC-29 (valeur de `?v=`) |
| `url()` de la CSS réécrites en URL absolues versionnées (AS-CSS-URL) | URL relatives versionnées | Non visible |
| Types et `charset` (AS-TYPES) | Identiques | — |
| En-tête, barre latérale, fil d'Ariane, flash, version invité (LAYOUT) | Identique, HTML repris | — |
| Thème dans `localStorage` (`dashboard-theme`), script sans `defer` (JS-THEME, JS-NODEFER) | Identique : `dashboard.js` inchangé | — |
| Icônes, avatar `crc32 % 6` (DS-ICONS, DS-AVATAR) | Identique ; même teinte par compte | — |
| Titres, messages, détail en debug, flash gardé, page minimale (ERROR-PAGE) | Identique | — |
| Page 500 citant `var/log/api.log` | `journalctl -u <API_UNIT_NAME>` | Exploitation (README), comme en [3.1](003-01-projet-configuration-et-journal.md) |
| `5xx` avec session : menu sans organisations | `5xx` en gabarit invité | EC-29 |
| `405` + `Allow`, `OPTIONS` → `405` (R-405) | Identique | — |
| Aucune bannière | `API_DASHBOARD_BANNER`, absente par défaut | EC-26 |

## Tests

- **Portés** (ExUnit, CI) :
  - `testStaticAssetsAreVersionedAndOpenNoSession` : aucun `Set-Cookie`, `?v=0000000000` → `private, max-age=300`, `inconnu.css`, `inter-LICENSE.txt` et `..%2Fsignin.php` → `404`. Assertion adaptée : la V1 attend dans la CSS l'URL absolue `url("/v1/app/assets/inter-latin.woff2?v=…")`, la V2 l'URL relative `url("inter-latin.woff2?v=…")`, que le test résout depuis le dossier des assets avant de la suivre ;
  - `testUnknownDashboardUrlWithoutSession` : `/v1/app/inconnue`, `/v1/app/messages/m1/autre` et `/v1/app/` → `404` « Page introuvable » en gabarit invité, sans « Déconnexion » ni `_csrf` ; aucun `Set-Cookie` (pas de session pour un robot) et rien au journal ;
  - `testWrongMethodShowsAnHtmlErrorPage` : `DELETE /v1/app/messages` → `405`, `Allow: GET` ; `OPTIONS` → `405`. Ici sur `/v1/app/assets/dashboard.css`, vert sur `/v1/app/messages` à partir de [5.5](005-05-accueil-et-mails.md) ;
  - `ErrorPageTest` : chemins pris en charge (avec `base_path`), table titre/message, gabarit sans session, page minimale ;
  - `IconsTest` : SVG décoratif, icône inconnue refusée, favicon `data:`, avatar échappé à teinte stable.
- **Nouveaux** :
  - fichiers de `priv/dashboard` identiques à ceux de `api/templates/assets`, tant que la V1 existe ([10.4](010-04-retrait-du-code-v1.md)) ;
  - la CSS servie contient les URL versionnées des deux polices ; `HEAD` sur un asset ;
  - en-têtes exacts sur un `404`, un `405`, un `500` et un asset ;
  - teintes d'avatar comparées à une table de 10 identifiants, accentués compris, calculée une fois avec PHP ;
  - formats de date (fuseau `Europe/Paris`, heure d'été et d'hiver) et de taille ;
  - bannière échappée : `<b>` s'affiche tel quel ; 301 caractères → démarrage refusé ;
  - page 500 avec `API_UNIT_NAME=amnesic-api-preprod` → `journalctl -u amnesic-api-preprod` (test de [3.1](003-01-projet-configuration-et-journal.md) rejoué sur le gabarit final) ;
  - test du test de parcours : une page factice avec `style="…"` le fait échouer ;
  - test de parcours ci-dessus.

## Critères d'acceptation

- [ ] Les tests portés et nouveaux passent en CI.
- [ ] En préproduction, `curl -I "https://api-preprod.mondomaine.fr/v1/app/assets/dashboard.css?v=<version>"` donne `public, max-age=31536000, immutable`, `text/css; charset=utf-8`, les cinq en-têtes et aucun `Set-Cookie`.
- [ ] Le test de parcours passe et couvre toutes les routes `GET` déclarées.
- [ ] Les pages `404`, `405` et `500` de la préproduction ont le gabarit V1 et aucun détail avec `API_DEBUG=false`.
- [ ] Recette manuelle des pages d'erreur, les seules qui existent ici, dans Firefox et Chromium, thèmes clair et sombre, largeurs 1240, 960, 760 et 560 px : aucune violation CSP dans la console, rendu identique à celui de la V1. Les autres pages sont recettées de la même façon avant la sortie du [jalon](005-dashboard-phoenix.md).
- [ ] L'outil de comparaison existe et affiche les différences de la page `404` hors session.
- [ ] La liste des points d'interface existe dans le dépôt, avec ce que la recette manuelle a relevé.
- [ ] EC-26 (bannière) et EC-29 (empreinte des assets, `5xx` en gabarit invité) sont à jour au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Points d'attention

- **Parité d'abord.** Un défaut d'interface vu pendant le portage (contraste, texte, parcours) va dans la liste du point 11, pas dans le code : corriger en passant casserait la comparaison avec la V1 et mélangerait deux revues. Seules exceptions : un défaut de sécurité, ou un texte qui citerait un outil V1 retiré (traité par D18 dans l'étape concernée).
- HEEx et `Phoenix.Component` viennent de la dépendance `phoenix_live_view`, gardée sans socket ni LiveView ([1.6](001-06-socle-elixir-et-ci.md), [D13](001-01-decisions-architecture.md)). Un contrôle qui vise LiveView doit donc viser le socket (`Phoenix.LiveView.Socket` dans l'Endpoint), pas la dépendance.
- Le rendu de `render_errors` reçoit le `conn` tel qu'il était avant l'exception, sans garantie sur les assigns et la session (à vérifier). C'est la raison du gabarit invité pour les `5xx`.
- Les attributs `style` produits par une valeur dynamique n'apparaissent que si la page est visitée dans cet état : le jeu de données du test de parcours doit couvrir les états vides, le flash, la bannière et le mail tronqué.
- `String.downcase/1` et `mb_strtolower` peuvent différer sur quelques caractères (à vérifier par la table de teintes). Un écart ne change qu'une couleur.
- Bandit peut ajouter un en-tête `server` ou `date` (à vérifier) : seuls les en-têtes V1 sont exigés, et la règle « pas d'en-tête qui annonce le serveur » de [3.2](003-02-https-en-tetes-et-ip-cliente.md) vaut aussi ici.
- Sans `script_name` fiable ([3.1](003-01-projet-configuration-et-journal.md)), les liens du gabarit doivent passer par `AmnesicWeb.Dashboard.url/1`. Le test `API_BASE_PATH=/api` de 3.1 est rejoué sur une page connectée, à partir de [5.2](005-02-sessions-csrf-et-flash.md).
