# Inventaire 03 : Dashboard de l'API (pages HTML /v1/app/...)

Document de travail pour préparer la V2 : Postfix à la place de Mailpit, Elixir/Phoenix à la place de l'API PHP (Slim 4) et donc du Dashboard, relais réécrit en Elixir.
Source : code de la V1 de ce dépôt, lu sans aucune modification.

Fichiers principaux couverts :

- Routage : `api/src/Kernel.php`
- Session, vues, navigation : `api/src/Dashboard/` (Session.php, View.php, Navigation.php, Context.php, MessageFilter.php, ErrorPage.php, SecurityHeaders.php, Documentation.php, HealthReport.php, LatencyChart.php, Icons.php)
- Contrôleurs : `api/src/Action/Dashboard/` (SignInController, SignUpController, AccountController, UsersController, OrganizationsController, TeamsController, ListsController, MessagesController, StatusController, DocsController, HomeController, AssetController)
- Middlewares : `api/src/Middleware/` (DashboardMiddleware.php, RequireUserMiddleware.php, RequireAdminMiddleware.php, ForceHttpsMiddleware.php)
- Droits et sécurité : `api/src/Auth/` (Access.php, LoginThrottle.php, PasswordPolicy.php, ScopeResolver.php, MailScope.php)
- Domaine : `api/src/Mailpit/` (Prefix.php, AddressPattern.php, Domain.php, Address.php, Message.php)
- Persistance : `api/src/Persistence/` (UserRepository.php, LoginAttemptRepository.php, etc.)
- Gabarits : `api/templates/*.php`
- Front : `api/templates/assets/` (dashboard.js, dashboard.css, inter-latin.woff2, inter-latin-ext.woff2, inter-LICENSE.txt)
- Erreurs : `api/src/Http/ErrorHandler.php`

---

## Résumé

Le Dashboard est l'interface web de l'API, en français, rendue côté serveur par des gabarits PHP (pas de framework front). Il est servi sous `base_path + /v1/app`. Il repose sur des sessions PHP (cookie `mailpit_admin`, SameSite=Strict, HttpOnly, Secure en HTTPS), un CSRF maison (`_csrf`), des redirections 303 avec messages flash, et un en-tête CSP très strict (`default-src 'none'`, scripts et styles uniquement `'self'`). Le front tient en un fichier `dashboard.js` (vanilla, sans `defer`) et un fichier `dashboard.css` (design system qui utilise `light-dark()`), avec la police Inter servie localement et des assets versionnés par empreinte xxh3.

Fonctions couvertes :

1. Authentification. Connexion avec anti-force brute (5 essais par couple identifiant/adresse, puis blocage de 72 h ; 30 essais par adresse, puis bannissement sans fin). Inscription libre soumise à validation, avec limite par adresse et nombre maximal d'inscriptions en attente. Mot de passe provisoire. Changement de mot de passe dans « Mon compte ». Expiration après 12 h d'inactivité. Revalidation du compte à chaque requête.
2. Modèle de droits à quatre niveaux. Super admin (role=admin). Admin d'organisation. Manager d'équipe. Membre (abonnements aux listes). Les droits sont relus en base à chaque requête.
3. Gestion des organisations (domaines, membres), des équipes (préfixe d'adresses réservé), des listes (adresses et motifs à un joker) et des jetons d'API par liste (`mpt_` + 48 hex).
4. Lecture des mails. Boîte filtrable par adresse, triable, paginée par 50. Lecture HTML dans une iframe sandboxée, avec sa CSP et les images distantes bloquées par défaut. Version texte. Pièces jointes et en-têtes. Suppression unitaire ou par lot (500 mails au plus).
5. Administration. Comptes (validation, rôle, réinitialisation du mot de passe, suppression) et page Statut (santé du relais sur 24 h, graphe de latence en SVG, recharge automatique toutes les 60 s).
6. Documentation intégrée. 7 chapitres, qui dépendent de l'origine réelle de l'instance et de `tokens.rate_limit`.
7. Actualisation automatique des listes de mails, toutes les 5 s en JS (`?auto=1`), qui ne compte pas comme une activité de session.

La V2 remplace tout cela par Phoenix. Une grande partie se réécrit à l'identique : contrats d'URL, droits, messages, règles de validation, en-têtes, comportements de session. Les références à Mailpit (libellés, docs, page Statut, notions de « tronqué », « incomplet » et « ancien webhook direct ») sont à adapter ou deviennent obsolètes avec Postfix.

---

## Fonctionnalités et comportements

Légende du statut :

- **Préserver** : à préserver tel quel (contrat visible par l'utilisateur, ou règle de sécurité).
- **Adapter** : à conserver dans l'esprit, mais à réécrire (spécificité de PHP, de Mailpit ou d'OVH).
- **Obsolète** : obsolète en V2.

### A. Routage, préfixes et transport

| ID | Description | Fichier(s) source | Statut V2 | Raison |
|---|---|---|---|---|
| R-PREFIX | Toutes les routes sont sous `base_path` + `/v1`. Le Dashboard est sous `/v1/app`. Les URL générées passent par `$url()`, qui préfixe `base_path`. | src/Kernel.php, src/Dashboard/View.php | Préserver | Les liens, favoris et tests E2E en dépendent. Phoenix : `scope "/v1/app"` et option de préfixe (le `base_path` équivaut à `script_name` / `:path` dans l'endpoint). |
| R-FORCE-HTTPS | ForceHttpsMiddleware s'exécute avant le routage (option `force_https`, vraie par défaut). Les requêtes en clair sont redirigées. | src/Middleware/ForceHttpsMiddleware.php | Adapter | Phoenix : `Plug.SSL` avec `rewrite_on: [:x_forwarded_proto]`, à aligner sur le modèle de proxy de confiance. |
| R-ROUTES-PUBLIC | `GET/POST /v1/app/signin`, `GET/POST /v1/app/signup` sans session ouverte requise. | src/Kernel.php | Préserver | Points d'entrée publics. |
| R-ROUTES-PROVISIONAL | `POST /signout`, `GET /account`, `POST /account/password` : accessibles avec un mot de passe provisoire (requireUserProvisional). | src/Kernel.php | Préserver | Sans cela, le parcours du mot de passe provisoire tourne en boucle. |
| R-ROUTES-USER | `GET ''` (accueil), `/docs`, `/docs/{chapter:[a-z-]+}`, `/messages`, `/messages/{id:[A-Za-z0-9_-]+}`, `/messages/{id}/html`, `/messages/{id}/parts/{partId:[0-9.]+}`, `POST /messages/delete`, `POST /messages/{id}/delete`, organisations, équipes et listes (détail en section Contrats externes). | src/Kernel.php | Préserver | Contrat d'URL. Les contraintes regex sont à reprendre telles quelles, sinon les 404 changent. |
| R-ROUTES-ADMIN | `GET/POST /organizations`, `GET /users`, `GET /users/{id}`, `POST /users/{id}/approve|delete|role|password`, `GET /status` derrière RequireAdmin + RequireUser. | src/Kernel.php | Préserver | Section « Administration ». |
| R-405 | Une méthode non routée renvoie 405 avec l'en-tête `Allow`. OPTIONS sur le Dashboard renvoie 405 (ou 404), jamais 200. | src/Kernel.php, src/Http/ErrorHandler.php, tests/Http/DashboardTest.php | Préserver | Testé. Phoenix renvoie 404 par défaut sur une méthode inconnue : il faut un plug ou un fallback pour produire 405 avec `Allow`. |
| R-ERR-HTML-JSON | Une erreur sous `/v1/app` (chemin décodé, donc `/v1/%61pp` compte aussi) produit une page HTML. Ailleurs, la réponse est en JSON. Les HttpException (404, 405...) ne sont pas écrites dans le log. | src/Http/ErrorHandler.php, src/Dashboard/ErrorPage.php | Préserver | Phoenix : `ErrorView` / `ErrorHTML` et `ErrorJSON`, choisis selon le chemin et non selon `Accept`. |

### B. Assets et design system

| ID | Description | Fichier(s) source | Statut V2 | Raison |
|---|---|---|---|---|
| AS-ROUTE | `GET /v1/app/assets/{name}` : hors du groupe /app, n'ouvre pas de session, ne pose pas de cookie. Nom accepté : regex `^[a-z0-9-]+\.(?:css|js|woff2)$`, sinon 404. `inter-LICENSE.txt` renvoie 404. | src/Kernel.php, AssetController | Adapter | Phoenix sert normalement `/assets` via `Plug.Static` et `phx.digest`. Garder le chemin `/v1/app/assets/` ou rediriger. Aucun appelant externe connu en dehors des pages elles-mêmes. |
| AS-VERSION | Version = 10 premiers caractères hexadécimaux de xxh3(contenu). Avec `?v=` égal à la version courante : `Cache-Control: public, max-age=31536000, immutable`. Sinon : `private, max-age=300`. | AssetController, View::$asset | Adapter | `phx.digest` produit des noms empreintés (`app-<hash>.css`) : même effet, URL différente. Les règles de cache sont à conserver. |
| AS-CSS-URL | Dans la CSS servie, `url(x.woff2)` est réécrit en URL versionnée. | AssetController | Adapter | `phx.digest` réécrit déjà les `url()` du CSS. |
| AS-TYPES | css `text/css; charset=utf-8`, js `text/javascript; charset=utf-8`, woff2 `font/woff2`. SecurityHeaders aussi sur les assets. | AssetController | Préserver | Indispensable avec `nosniff`. |
| DS-TOKENS | Jetons CSS : `--bg` light-dark(#f6f6f7, #08080b), accent #f2c041, police Inter woff2 (latin et latin-ext), échelles de texte, d'espacement et de rayon, `--sidebar-width` 252px, `--page-width` 1180px. | templates/assets/dashboard.css | Préserver | Identité visuelle. Le fichier peut être repris tel quel (61 Ko). |
| DS-BREAKPOINTS | Points de rupture 960, 760, 560 et 1240 px. `prefers-reduced-motion` et impression pris en compte. | dashboard.css | Préserver | Accessibilité et responsive. |
| DS-FONT | Inter auto-hébergée, `preload` dans le layout, licence OFL dans `inter-LICENSE.txt` (non servie). | templates/assets/, templates/layout.php | Préserver | La CSP interdit les polices externes (`font-src 'self'`). |
| DS-ICONS | Icônes SVG en ligne (Icons.php : `$icon('trash')`...), logo et favicon SVG. | src/Dashboard/Icons.php, tests/Unit/IconsTest.php | Adapter | À porter en composants HEEx (`<.icon name="trash"/>`). Le test vérifie que chaque nom d'icône utilisé existe. |
| DS-AVATAR | Avatar = initiale. Couleur `tone-0` à `tone-5` = crc32(lowercase(clé)) % 6. Classes `me` et `lg`. | src/Dashboard/View.php | Préserver | Un utilisateur garde la même couleur d'une version à l'autre. Elixir : `:erlang.crc32/1` donne le même CRC-32 que `crc32()` de PHP (à vérifier par un test). |

### C. En-têtes de sécurité, CSRF, middleware du Dashboard

| ID | Description | Fichier(s) source | Statut V2 | Raison |
|---|---|---|---|---|
| SEC-HEADERS | Sur toutes les réponses du Dashboard, sauf les en-têtes déjà posés par la page : `Cache-Control: no-store` ; `Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self' data:; connect-src 'self'; frame-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'` ; `X-Frame-Options: DENY` ; `X-Content-Type-Options: nosniff` ; `Referrer-Policy: same-origin`. | src/Dashboard/SecurityHeaders.php, src/Middleware/DashboardMiddleware.php | Préserver | Contrat de sécurité testé. Phoenix : `put_secure_browser_headers/2` avec une CSP explicite. Attention : LiveView exigerait `connect-src 'self' wss:` (ou l'hôte exact) et aucun style en ligne. |
| SEC-NO-INLINE | Aucun script ni style en ligne (CSP sans `unsafe-inline`). Le JS lit des attributs `data-*`. | templates/*.php, dashboard.js | Préserver | Les gabarits HEEx et les hooks LiveView doivent respecter la même CSP (pas d'attributs `style=`, pas de `phx-*` qui injecterait du style). |
| CSRF-CHECK | Tout POST sans `_csrf` valide (`hash_equals`) : le formulaire n'est pas traité ; flash « Formulaire expiré : recommencez. », puis 303 vers `/v1/app/signin` (sans session) ou `/v1/app` (connecté). Pour un POST /signin refusé, aucune tentative de connexion n'est comptée. | DashboardMiddleware, Session::checkCsrf | Adapter | Phoenix : `protect_from_forgery` (`_csrf_token`) lève `InvalidCSRFTokenError` (403 par défaut). Il faut un rescue pour garder le flash et la 303. Le nom du champ change : sans conséquence, sauf pour les clients scriptés. |
| CSRF-TOKEN | Jeton CSRF = 32 octets aléatoires en hexadécimal (64 caractères), créé paresseusement, régénéré au login. Champ caché `<input type="hidden" name="_csrf">` dans chaque formulaire, y compris la déconnexion. | src/Dashboard/Session.php, View::$csrf | Adapter | Natif dans Phoenix (masqué par requête). |
| AUTO-REQ | `?auto=1` sur un GET marque une requête automatique : elle ne compte pas comme une activité (`touch=false`, la session n'est pas prolongée) et ne consomme pas le flash (`takeFlash` renvoie null). | DashboardMiddleware, Session.php | Préserver | Règle centrale. Sans elle, un onglet ouvert garde la session ouverte indéfiniment, ou fait perdre les messages flash. Testé (DashboardTest, NavigationTest). |

### D. Session et authentification

| ID | Description | Fichier(s) source | Statut V2 | Raison |
|---|---|---|---|---|
| SES-COOKIE | Cookie `mailpit_admin`, path = basePath + `/v1/app`, durée 0 (cookie de session du navigateur), HttpOnly, Secure si HTTPS (y compris `X-Forwarded-Proto` venant d'un proxy de confiance), SameSite=Strict. PHP : use_strict_mode, only_cookies, `gc_maxlifetime = max(lifetime, 1440)`, `cache_limiter = nocache`. | src/Dashboard/Session.php | Adapter | Phoenix stocke la session dans un cookie signé (ou chiffré). Il faut choisir un nom (garder `mailpit_admin` ou le renommer, par exemple `amnesic_session`), garder le path, SameSite=Strict et Secure, et `max_age` nil. Le nom contient « mailpit », qui disparaît en V2. |
| SES-EXPIRY | Inactivité supérieure à `app.session_lifetime` (défaut 43200 s = 12 h, minimum 60) : session vidée, flash « Session expirée : reconnectez-vous. ». Seules les requêtes non automatiques prolongent la session. | Session.php, Settings.php | Préserver | Il faut stocker `last_seen` dans la session et le comparer à chaque requête : un cookie signé ne fait pas cela tout seul. |
| SES-LOGIN | Au login : `session_regenerate_id(true)` et nouveau CSRF. Stocke `username`, `role` et `credentials` = sha256 du haché du mot de passe. | Session.php | Adapter | Phoenix : `configure_session(renew: true)` et `clear_session`. L'empreinte `credentials` est le mécanisme qui ferme les autres sessions : à conserver. |
| SES-REVALIDATE | À chaque requête : si le compte a été supprimé, n'est plus actif, ou si son mot de passe a changé (empreinte différente), la session est fermée. Si le compte existe encore, flash « Session fermée : reconnectez-vous. ». La page d'erreur revalide aussi. | Session.php, RequireUserMiddleware, ErrorPage | Préserver | Seule manière de déconnecter à distance avec des sessions sans état côté serveur. Testé (admin supprimé déconnecté, fermeture des autres sessions). |
| SES-FLASH | Messages flash typés `success` ou `error`, rendus `<div class="flash (success|error)" role="(status|alert)">`. Un flash structuré peut porter des données (`provisional_password` lié à l'id du compte ; `new_token` {list_id, token}). Signin et signup affichent leur propre flash en `role=alert`. | Session.php, View.php, templates/layout.php | Préserver | Les tests lisent le flash avec cette regex. Les données sensibles (mot de passe provisoire, jeton) ne passent qu'une seule fois par le flash. En V2, `put_flash` de Phoenix ne prend que des chaînes : ces deux cas demandent une clé de session dédiée. |
| SES-PENDING | `pending_users` : nombre d'inscriptions en attente, mis à jour à chaque requête d'un admin, affiché en compteur dans le menu « Administration ». | RequireUserMiddleware, layout.php | Préserver | Visible. |
| AUTH-REQUIRE | RequireUserMiddleware relit le compte en base à chaque requête (sans le haché du mot de passe ; attribut `dashboard_user`). Sans compte : 303 vers signin. | src/Middleware/RequireUserMiddleware.php | Préserver | Phoenix : plug `:require_user` (`on_mount` pour LiveView). |
| AUTH-PROVISIONAL | `must_change_password = 1` en dehors des routes provisoires : flash « Mot de passe provisoire : choisissez un nouveau mot de passe pour continuer. », puis 303 vers `/v1/app/account`. | RequireUserMiddleware | Préserver | Parcours testé (MembersTest). |
| AUTH-ADMIN | RequireAdminMiddleware : 403 « Page réservée aux administrateurs. » (page HTML d'erreur). | src/Middleware/RequireAdminMiddleware.php | Préserver | Testé. |
| SIGNIN-VALID | Champ vide, identifiant de plus de 255 caractères ou mot de passe de plus de 4096 octets : 422 « Saisissez votre identifiant et votre mot de passe. ». | SignInController | Préserver | Protège bcrypt contre les entrées énormes. |
| SIGNIN-THROTTLE | LoginThrottle : MAX_ATTEMPTS = 5 par couple (identifiant en `mb_strtolower(trim)`, adresse), MAX_ATTEMPTS_PER_IP = 30, WINDOW = 24 h, BLOCK = 72 h. Purge des tentatives de plus de 24 h. Vérification du blocage. Enregistrement de la tentative AVANT la vérification du mot de passe. En cas de course, si le compteur dépasse la limite, la tentative est supprimée puis le blocage ou le ban est posé. Pendant un blocage ou un ban : le mot de passe n'est pas vérifié et la tentative n'est pas comptée. Haché factice (`DUMMY_HASH`) pour un temps de réponse constant. | src/Auth/LoginThrottle.php, LoginAttemptRepository | Préserver | Sécurité. 18 cas d'intégration à porter en ExUnit. |
| SIGNIN-IPKEY | `ipKey` : IPv4 exacte ; IPv4 mappée `::ffff:` ramenée à l'IPv4 ; IPv6 ramenée à son /64 (« 2001:db8:1:2::/64 ») ; une valeur non IP est gardée telle quelle, tronquée à 45 caractères. | LoginThrottle::ipKey, tests/Unit/LoginThrottleIpKeyTest.php | Préserver | Même clé pour les données migrées (`mailpit_login_blocks.ip_key`, `mailpit_users.signup_ip`). L'IP est celle du ClientIpResolver (proxys de confiance). |
| SIGNIN-MESSAGES | 403 BANNED : « Trop de tentatives depuis votre adresse : elle est bannie. Contactez un super administrateur pour lever le bannissement. ». 429 + `Retry-After` : « Trop de tentatives pour cet identifiant depuis votre adresse. Réessayez dans %s. » (en heures au-delà de 3600 s, sinon en minutes, arrondi au-dessus). 401 : « Identifiant ou mot de passe incorrect. Encore %d essai(s) avant blocage de 72 heures. » ou « ... Encore %d essai(s) depuis votre adresse avant son bannissement. » (on cite la limite la plus proche : l'adresse si ipRemaining < pairRemaining). À 0 essai restant : « ... Identifiant bloqué pour 72 heures depuis votre adresse. » ou « ... » + BANNED. | SignInController | Préserver | Textes testés (DashboardTest). Codes HTTP sur une page HTML : à conserver. |
| SIGNIN-NOADMIN | S'il n'existe aucun admin actif, le 401 ajoute : « Aucun administrateur n'existe encore : créez le premier compte avec « php bin/create-admin.php » (README de l'API, étape 2 bis). Les identifiants de l'interface de Mailpit ne fonctionnent pas ici. ». | SignInController, UserRepository::hasAdmin | Adapter | La commande (`php bin/create-admin.php` deviendra `mix`, release `eval` ou `bin/amnesic`) et la mention de Mailpit changent. |
| SIGNIN-PENDING | Compte en attente avec le bon mot de passe : LoginThrottle renvoie `ok`, et le contrôleur répond 403 « Votre inscription n'a pas encore été validée par un administrateur : vous pourrez vous connecter dès qu'elle le sera. ». | SignInController | Préserver | La séparation (throttle neutre, refus par l'appelant) est à garder. |
| SIGNIN-SUCCESS | Succès : la tentative est supprimée et le couple identifiant/adresse remis à zéro (colonne `cleared`). Le compteur de l'adresse garde ses échecs. Le haché est recalculé si `password_needs_rehash`. Puis 303 vers `/v1/app`, ou vers `/v1/app/account` avec un flash si le mot de passe est provisoire. `GET /signin` redirige vers `/v1/app` si déjà connecté. | SignInController, LoginThrottle | Préserver | Avec bcrypt_elixir, `Bcrypt.verify_pass` accepte les hachés `$2y$`. Le rehash éventuel est à porter. |
| SIGNIN-LOG | Log `[signin] échec pour « x » depuis ip (n/5 ..., n/30 ...) : raison` (identifiant inconnu, mot de passe incorrect, haché qui n'est pas un password_hash, aucun admin). Au bannissement, le log contient la requête de levée : `DELETE FROM mailpit_login_blocks WHERE ip_key = '...';`. | LoginThrottle | Adapter | La procédure de déban passe par le log et un client SQL : en V2, prévoir une tâche (`mix amnesic.unban`) ou un bouton admin. |
| SIGNOUT | `POST /signout` (CSRF) : flash « Vous êtes déconnecté. », puis 303 vers signin. | SignInController | Préserver | — |
| SIGNUP | Identifiant : lowercase + trim, regex `/^[a-z0-9][a-z0-9._@-]{2,63}$/`, sinon 422 « Identifiant invalide : 3 à 64 caractères parmi les lettres minuscules sans accent, les chiffres et « . _ @ - », en commençant par une lettre ou un chiffre. ». Mot de passe : PasswordPolicy (422). Confirmation différente : 422 « Les deux mots de passe sont différents. ». Plus de 5 inscriptions par heure et par ipKey : 429 + `Retry-After: 3600` « Trop d'inscriptions depuis votre adresse : réessayez dans une heure. ». Plus de 100 comptes en attente : 429 + `Retry-After: 3600` « Trop d'inscriptions attendent leur validation : réessayez plus tard. ». Identifiant pris : 409 « Cet identifiant est déjà pris : choisissez-en un autre. ». Succès : compte role=member, status=pending, `signup_ip` = ipKey ; flash « Compte créé. Un administrateur doit maintenant le valider : vous pourrez vous connecter dès que ce sera fait. », puis 303 vers signin. Le mot de passe n'est jamais réaffiché. Le pattern HTML du champ accepte les majuscules (conversion côté serveur). Logs `[signup]`. | SignUpController, templates/signup.php | Préserver (texte d'accroche à adapter) | Le gabarit contient le texte obsolète « Réservez vos adresses de test ». |
| PWD-POLICY | Minimum 12 caractères (mb_strlen), maximum 72 octets (limite de bcrypt). Messages : « Mot de passe trop court : 12 caractères minimum. », « Mot de passe trop long : 72 octets maximum (un caractère accentué en compte 2). », « Le mot de passe contient un caractère non autorisé. » (UTF-8 invalide ou `[\x00-\x1F\x7F]`). Hachage `password_hash(PASSWORD_DEFAULT)` = bcrypt `$2y$`, au coût par défaut de PHP (12 depuis PHP 8.4). | src/Auth/PasswordPolicy.php, tests/Unit/PasswordPolicyTest.php | Préserver | En Elixir : `String.length` compte les graphèmes, pas les points de code comme `mb_strlen`. Utiliser `length(String.codepoints(pwd))` pour un résultat identique. |
| PWD-PROVISIONAL | Mot de passe provisoire : 20 caractères tirés de `abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789` (environ 115 bits), avec `must_change_password = 1`. Affiché une seule fois à l'admin (flash lié à l'id du compte). | PasswordPolicy, UsersController, templates/user.php | Préserver | — |
| ACCOUNT | `GET /account`, `POST /account/password`. Mot de passe actuel requis (4096 octets au plus, `password_verify`), sinon « Mot de passe actuel incorrect. » (avec log). « Les deux nouveaux mots de passe sont différents. », « Choisissez un mot de passe différent de l'actuel. », succès « Mot de passe changé. ». Puis `refresh` de la session courante (nouvelle empreinte : les autres sessions sont fermées) et `must_change_password = 0`. Redirection vers `/v1/app` si le mot de passe était provisoire, sinon vers `/v1/app/account`. Log `[account]`. | AccountController, templates/account.php | Préserver | Testé (MembersTest). |

### E. Modèle de droits

| ID | Description | Fichier(s) source | Statut V2 | Raison |
|---|---|---|---|---|
| ACL-SUPER | `isSuperAdmin` : `role = admin` (mailpit_users). Voit tous les mails (`MailScope::all`), gère tout. | src/Auth/Access.php, ScopeResolver | Préserver | — |
| ACL-ORG | `canViewOrganization` = super admin ou membre de l'organisation. `canManageOrganization` = super admin ou admin de l'organisation. | Access.php | Préserver | — |
| ACL-TEAM | `canManageTeam` = canManageOrganization ou manager de l'équipe. `canViewTeam` = membre de l'équipe ou canManageOrganization. | Access.php | Préserver | — |
| ACL-LIVE | Les rôles sont relus à chaque appel : une rétrogradation prend effet immédiatement, sans reconnexion. | Access.php, RequireUserMiddleware | Préserver | Testé (« rétrogradation immédiate »). Ne pas mettre les rôles en cache dans le cookie de session Phoenix. |
| ACL-SCOPE | Périmètre de mails d'un non-super-admin = union de `*@domaine` (admin d'organisation), `prefix*@domaine` (manager d'équipe) et des adresses ou motifs des listes auxquelles il est abonné. Un abonnement ne compte que tant que le compte est membre de l'équipe de la liste. Un compte sans organisation ne voit aucun mail. | src/Auth/ScopeResolver.php, MailScope.php | Préserver | Le même périmètre sert à l'API par jeton (inventaire 02). |
| ACL-404-403 | Ressource non visible : 404 (« Organisation inconnue. », « Équipe inconnue. », « Liste inconnue. », « Mail inconnu. », « Compte inconnu. », « Jeton inconnu. »). Visible mais rôle insuffisant : 403 avec un message explicite. | contrôleurs | Préserver | Ne pas révéler l'existence d'une ressource. Testé (pages fermées). |
| ACL-SELF | Un admin d'organisation ne peut ni changer son propre rôle ni se retirer de l'organisation. Un super admin le peut. Un super admin ne peut pas se supprimer, changer son rôle global ou réinitialiser son mot de passe depuis Comptes. | OrganizationsController, UsersController | Préserver | Évite de se retrouver sans administrateur. |

### F. Pages et navigation

| ID | Description | Fichier(s) source | Statut V2 | Raison |
|---|---|---|---|---|
| LAYOUT | Barre latérale : Accueil ; une section par organisation dont le compte est membre, triée par nom (équipes : toutes si `manage`, sinon les siennes ; entrée « Paramètres » si `manage`) ; Documentation et ses chapitres ; Administration (Organisations, Comptes avec compteur d'attente, Statut) pour les super admins. Élément actif avec `aria-current`. Fil d'Ariane. Flash. Version invité sans menu (signin, signup, erreurs sans session). Bascule de thème. Déconnexion en POST avec CSRF. `meta robots noindex`, theme-color, favicon SVG, preload Inter, script sans `defer` (placé en fin de body). | templates/layout.php, src/Dashboard/Navigation.php | Préserver | Testé (NavigationTest). Un super admin n'a de section que pour SES organisations : il passe par « Administration › Organisations » pour les autres. |
| NAV-ERR | Une erreur au calcul de la navigation est écrite dans le log, et la barre s'affiche sans organisation (la page reste servie). | View.php | Préserver | Résilience. |
| CRUMBS | Fil d'Ariane construit par Context. Pour un super admin non membre : « Administration › Organisations › ... ». `crumbsWith` garde les filtres dans le lien de retour. Le sujet d'un mail est tronqué à 60 caractères avec « … », et un sujet vide s'affiche « (sans sujet) ». | src/Dashboard/Context.php, tests/Unit/ContextTest.php | Préserver | Testé pour toutes les pages. |
| HOME | « Bonjour x ». Cartes des organisations. Abonnements (bloc masqué pour un admin sans abonnement). Les 8 derniers mails du périmètre (région `latest`, `data-auto-refresh="/v1/app?auto=1"`). Lien « Tous les mails (N) ». | templates/home.php, HomeController | Préserver | Testé (vue d'ensemble de l'accueil). |
| MAILS | `/v1/app/messages` : tous les mails du périmètre. La description dépend du périmètre (tout / vide / adresses / motifs ; « Tous les mails reçus par Mailpit et transmis par le relais. »). | templates/messages.php, MessagesController | Adapter | Le libellé cite Mailpit et le relais. |
| MAILBOX | Composant partagé par Mails, organisation, équipe et liste. Filtre par adresses (`details.dropdown`, recherche locale sans attribut `name`, `data-option`, `data-option-none`). Tri (`sort=asc`, par défaut desc). Boutons Filtrer / Réinitialiser. Région `results` auto-actualisée. Formulaire de sélection (`data-selection autocomplete=off`, `data-confirm` avec `{n}`). Tags « incomplet » / « tronqué ». En-tête « Reçu le » cliquable pour inverser l'ordre. Pagination par 50. États vides (« Les mails apparaissent ici quelques secondes après leur arrivée dans Mailpit. »). | templates/mailbox.php, MessagesController::mailbox | Adapter | Comportement à préserver. Les textes citant Mailpit et les tags liés au relais sont à revoir. |
| MAILBOX-ADDR | Adresses proposées dans le filtre : toutes pour un super admin sur « Mails » ; sinon les adresses exactes du périmètre et les adresses reçues couvertes par les motifs. Une adresse sélectionnée sans mail reste proposée avec 0. Tri alphabétique (ksort). Les adresses du filtre sont limitées à celles qui sont visibles. Le périmètre est intersecté avec `within` du contexte (organisation `*@d`, équipe `prefix*@d`, liste : ses entrées). | MessagesController::mailbox, Context::within | Préserver | Testé (mails par page selon le rôle). |
| FILTER | MessageFilter : `address[]` (200 au plus, normalisées par Address::normalize, longueur max Address::MAX_LENGTH, dédoublonnées), `sort=asc`, `page` (chiffres uniquement, 6 au plus, sinon 1). `query()` produit une query string RFC 3986 qui omet `sort=desc` et `page=1`, et accepte des paramètres supplémentaires (null = absent). | src/Dashboard/MessageFilter.php, tests/Unit/MessageFilterTest.php | Préserver | URL partageables. Les tests comparent les URL exactes. |
| MESSAGE | Page d'un mail : `/v1/app/messages/{id}` ou en contexte `/v1/app/(organizations|teams|lists)/{id}/messages/{messageId}` (Context::messagePath). Onglets `mail`, `attachments`, `headers` (`?tab=`), avec compteurs. Méta-données : De, À, Cc, Bcc, Répondre à, Return-Path, dates (« Reçu par Mailpit »...), taille, tags, « ID Mailpit », Message-ID. Bascule HTML/Texte (`?view=text` ; texte par défaut si pas de HTML, sinon HTML, sinon aucun). Afficher/masquer les images (`?images=1`). Ouvrir dans un onglet. Bouton supprimer avec `back`. Bannière « tronqué ». Pièces jointes (statut pending « pas encore reçue », too_large « trop volumineuse, non enregistrée »). En-têtes. Corps absent : « ... ce mail est arrivé par l'ancien webhook direct de Mailpit (résumé seulement). ». | templates/message.php, MessagesController::page | Adapter | Structure à préserver. Libellés Mailpit, notions de webhook direct, de pièce « pending » et de troncature : à revoir selon l'ingestion V2. |
| MSG-HTML | `/messages/{id}/html`, servi seul pour l'iframe. Pas de HTML : 404 « Ce mail n'a pas de version HTML. ». Les `cid:` sont remplacés par des `data:` base64 (pièces stockées dont le type commence par image/). `<base target="_blank">` injecté. CSP : `sandbox allow-popups allow-popups-to-escape-sandbox; default-src 'none'; img-src data:` (+ `https: http:` avec `images=1`) `; style-src 'unsafe-inline'` (+ `https:`) `; font-src data:` (+ `https:`) `; base-uri 'none'; form-action 'none'; frame-ancestors 'self'`. `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy: no-referrer`. L'iframe a `sandbox="allow-popups allow-popups-to-escape-sandbox"`. | MessagesController::html, templates/message.php | Préserver | Isolation du HTML hostile. Ces en-têtes remplacent ceux de SecurityHeaders (« sauf en-têtes déjà posés »). |
| MSG-PART | `/messages/{id}/parts/{partId}` : seulement une pièce `stored`, sinon 404 « Pièce jointe indisponible. ». `Content-Disposition: attachment; filename="ascii"; filename*=UTF-8''...`. Type MIME validé par regex, sinon `application/octet-stream`. `CSP: sandbox; default-src 'none'` et nosniff. Nom par défaut `piece-<partId>`. | MessagesController::download | Préserver | Jamais de rendu en ligne d'une pièce jointe. |
| MSG-CTX-GAP | `/html` et `/parts` sont toujours sous `/v1/app/messages/{id}`. Ils vérifient le périmètre global du compte, pas le contexte (organisation, équipe ou liste) de la page. | MessagesController | Adapter | Équivalent en sécurité (même périmètre), mais à confirmer comme choix délibéré. |
| MSG-DELETE | `POST /messages/delete` : `ids[]` validés par Message::ID_PATTERN et dédoublonnés. « Aucun mail sélectionné. », « 500 mails au maximum par suppression. », « Aucun mail supprimé : ils l'avaient déjà été. », « 1 mail supprimé. », « %d mails supprimés. ». Seuls les mails du périmètre sont supprimés. `POST /messages/{id}/delete` : « Ce mail n'existe plus. » ou « 1 mail supprimé. ». La suppression porte sur la base et les fichiers (log `[delete]` si des fichiers restent). Confirmations JS : « ... (Ils restent dans Mailpit.) ». | MessagesController::deleteSelected/deleteOne, templates/mailbox.php, message.php | Adapter | Le comportement est à préserver. La phrase « reste dans Mailpit » devient fausse ou à reformuler avec Postfix (il ne garde rien : le mail n'existe que dans la base). |
| MSG-BACK | Champ `back` (8192 caractères au plus). Chemin validé par Context::PATH_PATTERN `#^/v1/app/(?:messages|(?:organizations|teams|lists)/[0-9]{1,10})$#D`. Les filtres sont relus puis réécrits. Tout autre chemin renvoie à `/v1/app/messages`. | MessagesController::backTo, Context.php | Préserver | Protection contre l'open redirect, testée. |
| ORGS-ADMIN | `GET /organizations` (super admin) : liste et formulaire de création (nom + premier domaine). Texte d'aide : « ses mails doivent déjà arriver dans Mailpit (enregistrement MX, et `MP_SMTP_ALLOWED_RECIPIENTS` ...) ». | templates/organizations.php, OrganizationsController | Adapter | Avec Postfix : MX + `relay_domains` / `virtual_mailbox_domains` (ou équivalent), à décrire. Idéalement, l'ajout d'un domaine configure Postfix (voir Impacts). |
| ORG-CREATE | Nom normalisé par `name()` : suites de `\p{C}` ou d'espaces remplacées par une espace, trim, 100 caractères au plus (NAME_MAX_LENGTH). Erreurs : « Donnez un nom à l'organisation (100 caractères au maximum). », « Nom de domaine invalide : attendu sous la forme acme.mail.mondomaine.fr. », « Une organisation s'appelle déjà « x ». », « Le domaine x appartient déjà à une organisation. ». Succès : 303 vers `settings?tab=members`, « Organisation « x » créée : elle reçoit les mails de *@d. Ajoutez-lui maintenant un administrateur. ». Domain::parse : normalisation, `@` et `.` de bord retirés, 253 caractères au plus, au moins deux labels `[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?`. | OrganizationsController::create, src/Mailpit/Domain.php | Préserver | Testé (OrganizationsTest). |
| ORG-SHOW | `/organizations/{id}` : onglets `mails` et `teams` (onglet inconnu : onglet par défaut). Un admin d'organisation voit toutes les équipes, un membre seulement les siennes. `/organizations/{id}/messages/{messageId}` : lecture en contexte. | templates/organization.php | Préserver | — |
| ORG-SETTINGS | `/organizations/{id}/settings` réservé aux admins de l'organisation (sinon 403 « Page réservée aux administrateurs de l'organisation. »). Onglets `domains`, `members`, `teams`. Les formulaires ramènent à leur onglet. | templates/organization-settings.php | Préserver | — |
| ORG-DELETE | `POST /organizations/{id}/delete` (super admin seulement, sinon 403 « Action réservée aux super administrateurs. ») : 303 vers `/v1/app/organizations`, « Organisation « x » supprimée, avec ses équipes, leurs listes et leurs jetons (les mails restent). ». | OrganizationsController | Préserver | — |
| ORG-DOMAINS | `POST /domains` (super admin) : 20 domaines au plus. « Le domaine x est déjà à cette organisation. », « ... appartient déjà à une autre organisation. », « 20 domaines au maximum par organisation. », « Domaine x ajouté : l'organisation reçoit les mails de *@x. ». `POST /domains/delete` : « Une organisation garde au moins un domaine : ajoutez-en un autre avant de retirer celui-ci. », « Ce domaine n'est pas à cette organisation. », « Domaine x retiré : ses adresses quittent les listes des équipes (les mails restent). ». Aide : « Ses mails doivent déjà arriver dans Mailpit : enregistrement MX vers le serveur, et domaine accepté par ... ». | OrganizationsController, templates/organization-settings.php | Adapter | Règles à préserver. Le lien avec la configuration de Postfix est à concevoir. |
| ORG-MEMBERS | `POST /members` : ajout par identifiant, compte actif obligatoire, rôle par défaut member. « Aucun compte actif « x » : la personne doit d'abord créer son compte, et un super administrateur le valider. », « « x » est déjà dans l'organisation. », « « x » est maintenant administrateur de l'organisation. », « « x » ajouté à l'organisation : il peut rejoindre ses équipes. ». `POST /members/role` et `/members/delete` : « Vous ne pouvez pas changer votre propre rôle. », « Vous ne pouvez pas vous retirer vous-même de l'organisation. », « Ce compte n'est pas dans l'organisation. », « Rôle inchangé. », « « x » est maintenant simple membre de l'organisation. Les jetons ... supprimés. », « « x » retiré de l'organisation, de ses équipes et de leurs listes. Les jetons ... ». | OrganizationsController | Préserver | Cascade : les jetons créés pour des listes que le compte ne voit plus sont supprimés. |
| ORG-TEAMS | `POST /organizations/{id}/teams` : nom (100 caractères au plus) et préfixe validé par `Prefix::parse` (« Dev-* » devient « dev- » ; règle : lettres minuscules, chiffres, « . », « - », « _ » ou « + », en commençant par une lettre ou un chiffre, 32 caractères au plus). « Préfixe invalide (RULE). », « Une équipe de cette organisation s'appelle déjà « x ». », « Le préfixe « p » recouvre celui d'une autre équipe : une adresse ne peut appartenir qu'à une seule équipe. » (`Prefix::overlaps`). Succès : 303 vers `/v1/app/teams/{id}`, « Équipe « x » créée : les adresses p*@... lui sont réservées. ». | OrganizationsController::createTeam, src/Mailpit/Prefix.php | Préserver | Invariant : une adresse appartient à une seule équipe. |
| TEAM | `/teams/{id}` : onglets `mails`, `lists`, `members`, `settings` (settings réservé à canManageOrganization ; pour les autres, l'onglet mène à mails). Candidats à l'ajout = membres de l'organisation qui ne sont pas encore dans l'équipe. `/teams/{id}/messages/{messageId}`. | templates/team.php, TeamsController | Préserver | — |
| TEAM-RENAME | `POST /rename` (admin d'organisation, sinon 403 « Seul un administrateur de l'organisation renomme une équipe. »). « Donnez un nom à l'équipe (100 caractères au maximum). », « Nom inchangé. », « Une équipe de cette organisation s'appelle déjà « x ». » (comparaison insensible à la casse et aux accents, par la collation MySQL), « Équipe « a » renommée « b ». ». 303 vers `?tab=settings`. Le préfixe ne change jamais. | TeamsController | Préserver | La comparaison dépend de la collation `utf8mb4_*_ci` de MySQL : à reproduire si la V2 change de base (voir Risques). |
| TEAM-DELETE | `POST /delete` (admin d'organisation) : 303 vers `org?tab=teams`, « Équipe « x » supprimée, avec ses listes et leurs jetons (les mails restent). Son préfixe « p » est libre. ». | TeamsController | Préserver | — |
| TEAM-MEMBERS | `POST /members` (manager ; nommer un manager exige d'être admin d'organisation : « Seul un administrateur de l'organisation nomme un manager. »). « Ce compte n'est pas dans l'organisation : un administrateur de l'organisation doit d'abord l'y ajouter. », « « x » est déjà dans l'équipe. », « « x » est maintenant manager de l'équipe. », « « x » ajouté à l'équipe : il peut s'abonner à ses listes. ». `POST /members/role` (admin d'organisation, 403 « Seul un administrateur de l'organisation nomme ou retire un manager. »). `POST /members/delete` (manager ; retirer un manager exige d'être admin d'organisation : « Seul un administrateur de l'organisation retire un manager. ») : « « x » retiré de l'équipe et de ses listes. Les jetons ... ». Autre refus : 403 « Action réservée aux managers de l'équipe. ». | TeamsController | Préserver | — |
| TEAM-LISTS | `POST /lists` (manager) : nom de 100 caractères au plus. « Une liste de cette équipe s'appelle déjà « x ». ». Succès : 303 vers `/v1/app/lists/{id}?tab=addresses`, « Liste « x » créée. Ajoutez-lui maintenant des adresses. ». | TeamsController::createList | Préserver | — |
| LIST | `/lists/{id}` : onglets `mails`, `addresses`, `tokens`. `/lists/{id}/messages/{messageId}`. | templates/mailing-list.php, ListsController | Préserver | — |
| LIST-ADDR | `POST /addresses` (manager) : AddressPattern (un seul `*`, avant le @). Normalisation : minuscules, `**` réduit à `*`. « Motif invalide (un seul joker « * », avant le @). », « Adresse e-mail invalide. ». Hors espace de l'équipe (`Prefix::covers`) : « L'adresse/Le motif x est hors de l'espace de l'équipe : attendu sous la forme qa-*@d (ou ...). ». 255 entrées au plus : « 255 adresses au maximum par liste : utilisez un motif, ou retirez-en une d'abord. ». « Adresse x ajoutée à la liste. » / « Motif x ajouté ... », « ... est déjà dans la liste. ». `POST /addresses/delete` : « ... retirée/retiré de la liste. » ou « ... n'est pas dans la liste. ». | ListsController, src/Mailpit/AddressPattern.php | Préserver | La correspondance des motifs (`matches`, `toLike` avec l'échappement `!`) doit être identique en SQL et en Elixir. |
| LIST-SUB | `POST /subscribe` : réservé aux membres de l'équipe (« Seuls les membres de l'équipe s'abonnent à ses listes. »). « Vous êtes abonné à « x » : ses mails sont ci-dessous, et sur la page de l'équipe. », « Vous êtes déjà abonné à « x ». ». `POST /unsubscribe` : « Vous n'êtes plus abonné à « x ». », « Vous n'étiez pas abonné à « x ». ». | ListsController | Préserver | Un admin d'organisation qui n'est pas dans l'équipe ne peut pas s'abonner. |
| LIST-TOKENS | `POST /tokens` : tout compte qui voit l'équipe. Nom de 1 à 255 caractères (« Donnez un nom au jeton (255 caractères au maximum). »). Jeton `mpt_` + 48 hex, affiché une seule fois (flash `new_token` {list_id, token}), « Jeton « x » créé : il voit les mails des adresses de cette liste. », 303 vers `?tab=tokens`. Indice affiché ensuite : 12 premiers caractères suivis de « … ». Exemple curl affiché : `curl -s -H 'Authorization: Bearer mpt_…' 'https://host/v1/messages?address=<ex>&limit=5'` (le `*` du motif remplacé par « essai » ; origine calculée par HttpsDetector : derrière le frontal OVH sur le port 443, `https://host` sans port). `POST /tokens/{tokenId}/delete` : jeton inconnu ou d'une autre liste → 404 « Jeton inconnu. » ; ni créateur ni manager → 403 « Seuls son créateur et les managers de l'équipe suppriment ce jeton. » ; « Jeton « x » supprimé. ». | ListsController, templates/mailing-list.php | Préserver (préfixe `mpt_` à trancher) | Les jetons existants doivent rester valides après la migration. Le préfixe `mpt_` (« mailpit token ») est un contrat client (SDK). Un jeton suit son créateur : il voit ce que voit la liste tant que le créateur garde l'accès. |
| LIST-DELETE | `POST /lists/{id}/delete` (manager) : 303 vers `team?tab=lists`, « Liste « x » supprimée, avec ses jetons (les mails restent). ». | ListsController | Préserver | — |
| USERS | `GET /users` : tous les comptes, inscriptions en attente en tête (de la plus ancienne à la plus récente), puis par identifiant, avec le nombre d'organisations. `GET /users/{id}` : détail, avec affichage unique du mot de passe provisoire. Id de plus de 10 chiffres ou inconnu : 404 « Compte inconnu. ». | UsersController, templates/users.php, user.php | Préserver | — |
| USERS-ACTIONS | `approve` : « Inscription de « x » validée : ce compte peut maintenant se connecter. » / « Le compte « x » n'attendait pas de validation. ». `delete` (pas soi-même : « Vous ne pouvez pas supprimer votre propre compte. ») : « Inscription de « x » refusée. » ou « Compte « x » supprimé : il quitte ses organisations, ses équipes et ses listes, et ses jetons sont supprimés (les mails restent). » (les jetons dont il est le créateur sont supprimés d'abord). `role` admin ou member (« Rôle inconnu. », pas soi-même, « Rôle inchangé. », « « x » est maintenant administrateur. » / « ... maintenant membre. Les jetons qu'il avait créés pour les listes qu'il ne voit plus sont supprimés. »). `password` (pas soi-même : « Pour votre propre compte, changez votre mot de passe dans « Mon compte ». ») : provisoire avec `must_change_password = 1` ; les sessions du compte sont fermées ; « Mot de passe de « x » réinitialisé : ses sessions ouvertes sont fermées. ». Logs `[users] ... par « u »`. | UsersController | Préserver | Testé (MembersTest). |
| STATUS | `GET /status` (super admin). HealthReport : 288 créneaux de 5 min sur 24 h ; TIMEOUT 90 s ; états up, down, none, current ; disponibilité = up / (up + down) arrondie à 0,1 ; coupures = intervalles sans ping de plus de 90 s ; durées « 45 s », « 3 min 20 s », « 2 h 05 min », « 1 j 3 h ». LatencyChart : SVG 960×240, échelle 1/2/5 × 10ⁿ (minimum 100), graduations toutes les 3 h, `title`/`desc`, classes `down`, `peak`, `bar`, `unknown` ; `ms` formaté « 85 ms », « 1,2 s », « 20 s ». Textes : « Aucun ping reçu », « Connecté » / « Déconnecté depuis ... », instance « label » (échappé), mails en attente / refusés (« inconnu (Mailpit injoignable) »), conseils `RELAY_HEARTBEAT_INTERVAL`, `journalctl -u mailpit-relay`, `bin/status.php`. Recharge : `<meta http-equiv="refresh" content="60; url=/v1/app/status?auto=1">`. | StatusController, src/Dashboard/HealthReport.php, LatencyChart.php, templates/status.php, mailpit_health_pings | Adapter | Le principe (santé de la chaîne d'ingestion) reste. Les sources de données changent : pings d'un relais Elixir, file Postfix (`mailq`, `postqueue -j`), erreurs de livraison. Les textes Mailpit et systemd sont à réécrire. Le rendu SVG côté serveur (sans JS, compatible avec la CSP) est à préserver. |
| ERROR-PAGE | Titres : 400 « Requête invalide », 403 « Accès refusé », 404 « Page introuvable », 405 « Méthode non autorisée », >= 500 « Erreur interne », autres « Requête refusée ». Messages par défaut : 404 « Cette page n'existe pas : vérifiez l'adresse. » ; 405 « Cette page n'accepte pas la méthode X (seulement GET, POST). » ; 500 « Une erreur est survenue sur le serveur. Elle a été écrite dans le log de l'API (var/log/api.log). ». Le message personnalisé d'une 4xx est affiché, jamais celui d'une 5xx ou d'une 405. Détails seulement si `debug`. La session n'est démarrée que si le cookie est présent ; le compte est revalidé ; pas d'organisations dans la barre pour une 5xx. Si le rendu échoue : page minimale (`<title>... · Amnesic Mail</title>`, lien « Retour à l'accueil ») et log `[dashboard] page d'erreur ... impossible à afficher`. `flash = null` : le message en attente reste pour la page suivante. | src/Dashboard/ErrorPage.php, templates/error.php, tests/Unit/ErrorPageTest.php | Adapter | Comportement à préserver. Le chemin du log (`var/log/api.log`) change (Logger Elixir / journald). |
| DOCS | `/docs` (sommaire avec trois parcours de lecture et la matrice « Qui fait quoi ») et `/docs/{chapter}` : 7 chapitres dans l'ordre, chacun avec son icône et ses sections (ancres) : prise-en-main (principe, navigation, abonnement, lire) ; roles (roles, actions, fermees) ; organisations (parametres, membres, equipes, renommer, listes) ; jetons (creer, utiliser, limite, duree) ; api (routes, lister, lire, supprimer, erreurs) ; attendre (wait, exemple, conseils) ; sdk (installation, attendre, extraire, methodes). Liens précédent/suivant. Chapitre inconnu : 404 « Chapitre inconnu. ». Les gabarits utilisent `$api` = origine + base + `/v1`, `$origin`, `$code`, `$doc`, `$rateLimit`. Le texte dépend de `tokens.rate_limit` (0 : « Cette instance ne limite pas... » ; au-dessus de 120 : « reste sous cette limite » ; sinon « peut l'atteindre »). La doc est ouverte à tout compte connecté. | src/Dashboard/Documentation.php, templates/docs*.php, tests/Unit/DocumentationTest.php | Adapter | Le contenu cite Mailpit (« il reste dans Mailpit », MX, `MP_SMTP_ALLOWED_RECIPIENTS`, « heure du serveur Mailpit » pour `since`), le SDK `amnesic-mail-sdk` (Node 22+) et les champs `complete` / `truncated`. Structure et ancres à préserver (liens profonds) ; texte à réécrire. |

### G. Comportements JavaScript (dashboard.js)

| ID | Description | Fichier(s) source | Statut V2 | Raison |
|---|---|---|---|---|
| JS-THEME | Thème clair, sombre ou système : clé localStorage `dashboard-theme`, `html[data-theme]`, synchronisation entre onglets (événement `storage`), suit `prefers-color-scheme`. | templates/assets/dashboard.js, dashboard.css | Préserver | La préférence de l'utilisateur est conservée si la clé reste la même. |
| JS-DRAWER | Tiroir de navigation sous 960 px (classe `nav-open`, fermeture avec Échap). | dashboard.js | Préserver | — |
| JS-COPY | Boutons de copie (API presse-papiers, ou repli `execCommand`) ; libellé « Copié » pendant 1,6 s. | dashboard.js | Préserver | Utilisé pour le jeton et l'exemple curl. |
| JS-CONFIRM | `data-confirm` : confirmation avant soumission ; `{n}` remplacé par le nombre de mails sélectionnés. | dashboard.js | Préserver | — |
| JS-SELECTION | Sélection de mails : tout cocher, état indéterminé, compteur, `data-needs-selection`, alerte « Sélectionnez au moins un mail. ». `autocomplete=off` pour que le navigateur ne recoche pas les cases au retour sur la page. | dashboard.js, mailbox.php | Préserver | — |
| JS-SEARCH | Recherche d'adresses dans le filtre : insensible à la casse et aux accents (NFD), plusieurs mots ; Entrée bloquée, Échap ferme ; focus automatique seulement avec un pointeur fin. | dashboard.js | Préserver | — |
| JS-AUTOREFRESH | Actualisation toutes les 5000 ms tant que l'onglet est visible. `fetch` de l'URL `data-auto-refresh` (avec `?auto=1`) et `redirect: 'manual'` : une redirection opaque (session expirée) recharge la page ; une 4xx arrête ; une 5xx ou une erreur réseau réessaie. Les régions (`data-region`) sont remplacées si leur HTML change ; cases cochées et focus préservés ; une région `when-idle` est épargnée tant qu'elle est en cours d'utilisation (formulaire modifié, menu ouvert, focus dans un champ). | dashboard.js, templates (home, mailbox) | Adapter | En Phoenix : soit garder ce JS (simple, compatible avec la CSP actuelle), soit passer à LiveView + PubSub (push dès l'arrivée d'un mail). Avec LiveView, il faut garder la règle « l'actualisation n'est pas une activité » et respecter la CSP (`connect-src` websocket). |
| JS-PAGESHOW | L'événement `pageshow` relance `init` (retour depuis le bfcache). | dashboard.js | Préserver | — |
| JS-NODEFER | Script chargé sans `defer`, en fin de document. | layout.php | Adapter | Détail d'implémentation. |

---

## Contrats externes

Ce qui est vu de l'extérieur et peut casser des utilisateurs, des favoris, des tests ou des outils.

### URL publiques du Dashboard (préfixe `base_path` + `/v1/app`)

- `GET  /v1/app/assets/{name}` : regex `^[a-z0-9-]+\.(?:css|js|woff2)$`, paramètre `?v=<10 hex>`.
- `GET|POST /v1/app/signin`, `GET|POST /v1/app/signup`, `POST /v1/app/signout`.
- `GET /v1/app/account`, `POST /v1/app/account/password`.
- `GET /v1/app` (accueil ; `?auto=1` pour la région `latest`).
- `GET /v1/app/docs`, `GET /v1/app/docs/{chapter}` : chapitres `prise-en-main`, `roles`, `organisations`, `jetons`, `api`, `attendre`, `sdk`, avec ancres de section (`#principe`, `#navigation`, ...).
- `GET /v1/app/messages` : paramètres `address[]`, `sort=asc`, `page=N`, `auto=1`.
- `GET /v1/app/messages/{id}` (`?tab=mail|attachments|headers`, `?view=text`, `?images=1`), `/html` (`?images=1`), `/parts/{partId}`.
- `POST /v1/app/messages/delete` (`ids[]`, `back`), `POST /v1/app/messages/{id}/delete` (`back`).
- Organisations :
  - `GET /v1/app/organizations` et `POST /v1/app/organizations` (super admin).
  - `GET /v1/app/organizations/{id}` (`?tab=mails|teams`), `/messages/{messageId}`, `/settings` (`?tab=domains|members|teams`).
  - `POST .../delete`, `/domains`, `/domains/delete`, `/members`, `/members/role`, `/members/delete`, `/teams`.
- Équipes :
  - `GET /v1/app/teams/{id}` (`?tab=mails|lists|members|settings`), `/messages/{messageId}`.
  - `POST .../rename`, `/delete`, `/members`, `/members/role`, `/members/delete`, `/lists`.
- Listes :
  - `GET /v1/app/lists/{id}` (`?tab=mails|addresses|tokens`), `/messages/{messageId}`.
  - `POST .../delete`, `/addresses`, `/addresses/delete`, `/subscribe`, `/unsubscribe`, `/tokens`, `/tokens/{tokenId}/delete`.
- Administration : `GET /v1/app/users`, `GET /v1/app/users/{id}`, `POST /v1/app/users/{id}/approve|delete|role|password`, `GET /v1/app/status` (`?auto=1`).

### Contraintes d'identifiants dans les URL

- `{id}` des organisations, équipes, listes et comptes : `[0-9]+`. Plus de 10 chiffres : 404.
- `{id}` d'un mail : `[A-Za-z0-9_-]+` (Message::ID_PATTERN, ID hérité de Mailpit).
- `{partId}` : `[0-9.]+`.
- `{tokenId}` : `[0-9]+`.
- `{chapter}` : `[a-z-]+`.

### Formulaires (noms de champs)

- `_csrf` sur tous les POST.
- Connexion : `username`, `password`.
- Inscription : `username`, `password` et le champ de confirmation.
- Mon compte : mot de passe actuel, nouveau mot de passe et confirmation.
- Mails : `ids[]`, `back`.
- Les autres formulaires utilisent des noms simples (`name`, `domain`, `prefix`, `username`, `role`, `address`, ...).

Ces noms ne servent à aucun client externe connu : seuls les tests HTTP les utilisent. Ils peuvent changer en V2 si les tests sont réécrits.

### Codes HTTP et redirections

- Toutes les actions réussies ou refusées « métier » font une redirection 303 avec un flash.
- Les erreurs de validation de connexion et d'inscription renvoient la page avec un code explicite : 401, 403, 409, 422 ou 429 (avec `Retry-After`).
- Ressource non visible : 404. Rôle insuffisant : 403. Méthode non routée : 405 avec `Allow`.

### En-têtes

- Contrat de sécurité : SecurityHeaders, la CSP de l'iframe HTML et celle des pièces jointes (détail en section F).
- Cache : `Cache-Control: no-store` partout ; `public, max-age=31536000, immutable` sur les assets versionnés.

### Cookies et stockage

- Cookie `mailpit_admin` : path `/v1/app`, SameSite=Strict, HttpOnly, Secure en HTTPS.
- localStorage `dashboard-theme`.

### Formats visibles

- Jeton `mpt_` + 48 hex, indice de 12 caractères suivi de « … ».
- Dates `d/m/Y H:i:s` dans le fuseau `app.timezone`, « — » si null.
- Tailles « o », « 12,4 Ko », « 3,1 Mo ».
- Durées et latences de la page Statut.

### Textes

- Tous les messages flash et d'erreur cités plus haut, testés mot pour mot par les tests HTTP.

### Logs

- Préfixes `[signin]`, `[signup]`, `[account]`, `[users]`, `[organizations]`, `[delete]`, `[dashboard]`, dans `var/log/api.log`.
- La ligne de bannissement contient la requête SQL de levée.

### Base de données lue et écrite par le Dashboard

- Comptes : `mailpit_users`, `mailpit_login_attempts`, `mailpit_login_blocks`.
- Organisations : `mailpit_organization_members`, `mailpit_organization_domains`.
- Équipes et listes : `mailpit_teams`, `mailpit_team_members`, `mailpit_lists`, `mailpit_list_addresses`, `mailpit_list_subscribers`.
- Jetons : `mailpit_tokens`.
- Statut : `mailpit_health_pings`.
- Mails : les tables des messages et des pièces jointes, ainsi que les fichiers stockés (FileStore).

### Outils en ligne de commande cités par l'interface

- `php bin/create-admin.php` (création du premier admin).
- `bin/status.php`.
- `journalctl -u mailpit-relay`.

---

## Configuration et valeurs par défaut

| Clé | Défaut | Contraintes | Effet sur le Dashboard |
|---|---|---|---|
| `base_path` | '' | chemin | Préfixe de toutes les URL et du path du cookie. |
| `debug` | false | bool | Détails des exceptions sur les pages d'erreur 5xx. |
| `force_https` | true | bool | Redirection vers HTTPS ; cookie Secure. Avec false, le cookie n'est pas Secure en clair (testé). |
| `app.session_lifetime` | 43200 (12 h) | entier, 60 minimum | Durée d'inactivité avant expiration ; `gc_maxlifetime = max(lifetime, 1440)`. |
| `app.timezone` | Europe/Paris | fuseau validé | Fuseau d'affichage des dates. |
| `proxy.trusted_proxies` / `proxy.header` | (voir inventaire API) | liste d'IP / CIDR | IP cliente (LoginThrottle, signup) et détection HTTPS derrière un proxy. |
| `tokens.rate_limit` | 120 | 0 = sans limite | Texte de la doc (chapitres jetons et api). |
| `webhook.max_body_size` | (voir inventaire ingestion) | octets | Cité dans la bannière « tronqué ». |

Constantes codées en dur (non configurables) :

- Connexion :
  - LoginThrottle : MAX_ATTEMPTS 5, MAX_ATTEMPTS_PER_IP 30, WINDOW 86400 s, BLOCK 259200 s.
  - Limites de saisie : identifiant de 255 caractères au plus, mot de passe de 4096 octets au plus.
- Inscription :
  - SignUpController : MAX_PER_IP 5, WINDOW 3600 s, MAX_PENDING 100.
  - Identifiant : 3 à 64 caractères.
  - PasswordPolicy : 12 caractères au moins, 72 octets au plus ; mot de passe provisoire de 20 caractères.
- Mails :
  - MessagesController : PER_PAGE 50, MAX_DELETE 500, 8 mails sur l'accueil.
  - `back` : 8192 caractères au plus.
  - MessageFilter : 200 adresses au plus ; `page` de 6 chiffres au plus.
- Organisations, équipes et listes :
  - Noms : 100 caractères au plus (organisation, équipe, liste) ; nom d'un jeton : 255 caractères au plus.
  - 20 domaines par organisation.
  - Préfixe : 32 caractères au plus. Domaine : 253 caractères au plus.
  - 255 adresses par liste.
- Interface et Statut :
  - Actualisation automatique : 5000 ms (JS).
  - Recharge de la page Statut : 60 s.
  - HealthReport : 288 créneaux de 300 s, TIMEOUT 90 s.
  - Copie : libellé « Copié » pendant 1,6 s.

---

## Tests existants

Tous dans `api/tests`. Ce sont les spécifications exécutables à porter (ExUnit + `Phoenix.ConnTest`, éventuellement `Phoenix.LiveViewTest`).

- **Http/DashboardTest.php**
  - Redirections vers signin, avec les en-têtes de sécurité.
  - Assets : version, cache, absence de session, 404.
  - CSRF refusé sans qu'une tentative de connexion soit comptée.
  - Messages d'échec, de blocage et de bannissement ; absence d'admin.
  - Badge « tronqué ». HTML affiché par défaut et bascule vers le texte.
  - Recherche. Actualisation automatique : `?auto=1` ne touche ni l'activité ni le flash.
  - Cookie Secure : en HTTPS, derrière un proxy de confiance, et en clair si `force_https=false`.
  - Exemple curl en https derrière le frontal OVH.
  - Anciennes pages de jetons en 404.
  - Page Statut. Le rechargement automatique ne prolonge pas la session.
  - Pages d'erreur HTML : 404 avec ou sans session, menu affiché quand le cookie est présent, 405 et OPTIONS, 500 sans détails, mode debug.
  - Admin supprimé déconnecté.
- **Http/NavigationTest.php**
  - Barre latérale selon le rôle, triée par ordre alphabétique.
  - Fil d'Ariane sur toutes les pages, y compris le lien qui garde les filtres.
  - Revalidation par la page d'erreur. Session fermée expliquée sur la page de connexion.
  - Mails par page selon le rôle. URL d'actualisation de chaque page.
  - Retour après suppression, avec la protection contre l'open redirect.
  - Vue d'ensemble de l'accueil.
  - Limite de requêtes dans la doc (120, 300, 0).
  - Doc ouverte à tous. Pages de chapitre : ancres, précédent/suivant, liens valides, exemples en https, 404.
- **Http/OrganizationsTest.php**
  - Création, domaines, droits du super admin.
  - Admin d'organisation : membres, équipes, onglets des paramètres, renommage.
  - Pages fermées (404/403).
  - Manager : membres, listes, adresses.
  - Visibilité selon le rôle, abonnement, compte hors organisation.
  - Jetons de liste utilisés via l'API ; un jeton suit son créateur.
- **Http/MembersTest.php**
  - Inscription, validation et limites.
  - Un membre restreint à ses listes ; un admin voit tout.
  - Un membre bloqué hors des pages d'administration (403 « Page réservée aux administrateurs. »).
  - Réinitialisation (mot de passe provisoire) et parcours « Mon compte » ; fermeture des autres sessions.
  - Rôles et suppression de comptes ; rétrogradation immédiate.
- **Integration/LoginThrottleTest.php** : 18 cas.
  - Seuils par couple et par adresse ; blocage et bannissement.
  - Pas de comptage pendant un blocage ; course concurrente.
  - Remise à zéro au succès ; rehash ; compte en attente ; absence d'admin.
- **Unit**
  - ContextTest, DocumentationTest, MessageFilterTest, IconsTest.
  - ErrorPageTest : fournisseurs de chemins (dont `/v1/%61pp`) et de messages ; page minimale.
  - HealthReportTest, LatencyChartTest.
  - PasswordPolicyTest, LoginThrottleIpKeyTest.
- **Support/DashboardBrowser**
  - `createUser` (bcrypt de coût 4), `browser(id)`, `signIn`.
  - `post` avec le CSRF lu sur une page.
  - Lecture du flash via la regex `<div class="flash (success|error)" role="(status|alert)">`.

Aucun test côté navigateur (JS) n'existe : les comportements de dashboard.js ne sont couverts que par la présence des attributs `data-*` dans le HTML.

---

## Impacts V2 (Postfix / Elixir / Phoenix)

### 1. Phoenix remplace Slim et les gabarits PHP

- **Routeur.** `scope "/v1/app"`, pipelines `:browser` (session, flash, CSRF, en-têtes), `:require_user`, `:require_user_provisional`, `:require_admin`. Les contraintes regex des paramètres ne sont pas natives : il faut valider dans les plugs ou contrôleurs, et renvoyer 404 sur un id hors format ou de plus de 10 chiffres.
- **405 avec Allow.** Phoenix ne le fait pas par défaut : prévoir une route fallback ou un plug qui connaît les méthodes de chaque chemin.
- **Gabarits.** Conversion en HEEx (composants pour le layout, mailbox, tabs, flash, avatar, icônes). L'échappement HEEx remplace `$e`. Les aides `$date`, `$bytes`, `$avatar` deviennent des fonctions de module.
- **Assets.**
  - Choisir entre `phx.digest` (noms empreintés, `Plug.Static` avec `cache_control_for_vsn_requests`) et la reproduction du schéma `?v=<xxh3>`.
  - Ne pas introduire esbuild/tailwind sans raison : le CSS et le JS actuels sont autonomes, sans build.
- **Session.**
  - Le cookie signé de Phoenix est sans état côté serveur. La fermeture à distance (mot de passe changé, compte supprimé, rétrogradé) repose donc sur l'empreinte `credentials` et la relecture du compte à chaque requête, déjà en place en V1 : à garder.
  - Alternative : table `user_sessions` (comme `phx.gen.auth`), qui permet de lister et révoquer les sessions.
  - Les sessions V1 ne seront pas migrées : tout le monde se reconnecte.
- **Flash.** `put_flash(:info / :error)` ne porte que des chaînes. Le mot de passe provisoire et le nouveau jeton passent par une clé de session dédiée, consommée une fois.
- **Requêtes automatiques.** `?auto=1` ne doit ni prolonger la session ni consommer le flash. Avec le flash Phoenix (lu au rendu), il faut éviter de rendre ou de vider le flash pour ces requêtes.
- **CSRF.** `Plug.CSRFProtection` (`_csrf_token`). Rattraper `Plug.CSRFProtection.InvalidCSRFTokenError` pour produire le flash « Formulaire expiré : recommencez. » et la redirection 303, au lieu du 403 par défaut.
- **Bcrypt.** `bcrypt_elixir` vérifie les hachés `$2y$` produits par PHP. Pour la réécriture des hachés à l'ancien coût, utiliser l'équivalent de `password_needs_rehash` (comparer le coût). Coût de 4 en test.
- **Unicode.** `mb_strlen` compte les points de code et `String.length` les graphèmes. `\p{C}` et `[\x00-\x1F\x7F]` existent dans les regex Elixir (PCRE, option `u`).
- **Collation.** Les doublons de noms insensibles à la casse et aux accents reposent sur la collation MySQL. Si la V2 passe à PostgreSQL (Ecto), il faut `citext` ou `unaccent` + `lower` (index fonctionnel), sinon le comportement change.
- **Requêtes.** `AddressPattern::toLike` (échappement `!`), `Prefix::covers` / `overlaps` et ScopeResolver (UNION) sont à réécrire en Ecto avec les mêmes résultats. Tests de propriété conseillés (StreamData).
- **LiveView (option).**
  - Pourrait remplacer JS-AUTOREFRESH (PubSub sur l'arrivée d'un mail, poussée par le relais Elixir).
  - La CSP doit alors autoriser le websocket (`connect-src 'self'` suffit sur la même origine dans les navigateurs récents ; à vérifier avec `wss:`).
  - Il faut garder `style-src 'self'` sans styles en ligne (attention aux transitions JS de LiveView).
  - Les montages LiveView doivent revalider la session (on_mount) et un process connecté ne doit pas prolonger la session.
  - Décision à prendre (voir Questions).
- **Logs.** Logger Elixir avec métadonnées, et les mêmes préfixes pour la continuité de l'exploitation. Le chemin `var/log/api.log` cité par la page 500 change.
- **CLI.**
  - `bin/create-admin.php` devient une tâche de release (`bin/amnesic eval "Amnesic.Release.create_admin(...)"`) ou une tâche mix.
  - Le déban (aujourd'hui un `DELETE` copié depuis le log) mérite une commande, voire un bouton dans « Comptes ».
  - `bin/status.php` doit aussi être porté.
- **Hébergement.** La V1 tourne sur OVH Perso (mutualisé PHP, frontal HTTPS sur le port 443, IP cliente via en-tête). Phoenix exige un VPS ou un conteneur : il faut revoir ForceHttps, HttpsDetector, ClientIpResolver et les proxys de confiance (`remote_ip`), qui déterminent ipKey, le cookie Secure et l'exemple curl.

### 2. Postfix remplace Mailpit

- **Libellés.** Textes à réécrire : « Reçu par Mailpit », « ID Mailpit », « (Il reste dans Mailpit.) », « Le mail complet reste lisible dans Mailpit... », « Les mails apparaissent ici quelques secondes après leur arrivée dans Mailpit. », « Tous les mails reçus par Mailpit et transmis par le relais. », « inconnu (Mailpit injoignable) », « Les identifiants de l'interface de Mailpit ne fonctionnent pas ici. ». Avec Postfix, il n'y a ni copie conservée ailleurs ni interface tierce : la suppression devient définitive.
- **ID des mails.** L'ID actuel vient de Mailpit (`[A-Za-z0-9_-]+`). Avec Postfix, il faut un ID généré (UUID, ULID ou queue-id Postfix + horodatage) qui respecte la même regex, ou bien garder les anciens ID pour les mails migrés.
- **Domaines.**
  - Aujourd'hui, l'ajout d'un domaine dans le Dashboard suppose que Mailpit accepte déjà ce domaine (MX + `MP_SMTP_ALLOWED_RECIPIENTS`).
  - Avec Postfix, l'acceptation se règle par `relay_domains`, `virtual_mailbox_domains` ou des tables (`pgsql:` / `mysql:` / `tcp_table` / `socketmap`). Le Dashboard peut devenir la source de vérité (Postfix lit les domaines en base) : gros gain fonctionnel, mais aussi nouveau contrat.
  - Le texte d'aide des pages Organisations et Paramètres est à réécrire.
- **Statut.**
  - « En attente / refusés » venait de Mailpit (ou du relais). En V2 : file Postfix (deferred, active), rejets SMTP, santé du relais Elixir.
  - `journalctl -u mailpit-relay` et `RELAY_HEARTBEAT_INTERVAL` sont à renommer.
  - HealthReport et LatencyChart sont réutilisables si le relais Elixir envoie toujours des pings (latence = délai réception → enregistrement).
- **Mails « incomplets » et « tronqués ».**
  - « Tronqué » vient de la limite `webhook.max_body_size` du transport HTTP relais → API. Si le relais Elixir écrit directement en base (ou si l'API reçoit en interne), cette notion peut disparaître ou changer de cause (`message_size_limit` de Postfix).
  - « Incomplet » (pièces jointes encore en cours d'envoi, statut `pending`) dépend du protocole d'upload en plusieurs étapes.
  - Le cas « ancien webhook direct de Mailpit » (corps et en-têtes absents) est obsolète, sauf pour les mails migrés.
- **Doc.** Chapitres prise-en-main, api, attendre, organisations et sdk à revoir : `since` comparé à « l'heure du serveur Mailpit », MX, destinataires acceptés.

### 3. Relais en Elixir

- Le Dashboard ne parle pas au relais, mais il affiche ses pings (`mailpit_health_pings`) et ses effets (complet ou incomplet, tronqué).
- Si le relais et l'application Phoenix vivent dans la même release ou le même cluster BEAM, l'ingestion peut publier un événement PubSub : actualisation en temps réel, et une page Statut qui interroge directement le processus du relais.
- Le préfixe des tables `mailpit_` et le nom du cookie `mailpit_admin` sont à renommer, ou à garder pour simplifier la migration (décision à prendre).

---

## Risques et questions ouvertes

### Risques

1. **Régressions de sécurité lors de la réécriture.**
   - La CSP stricte, `frame-ancestors 'none'`, la sandbox de l'iframe HTML, `Content-Disposition: attachment` et `CSP: sandbox` sur les pièces jointes sont faciles à perdre avec les valeurs par défaut de Phoenix (`put_secure_browser_headers` n'envoie pas de CSP).
   - LiveView ou des bibliothèques de composants peuvent exiger `unsafe-inline`.
2. **Rupture des sessions et déconnexion à distance.** Avec un cookie signé sans relecture du compte et de l'empreinte du mot de passe, un compte supprimé ou rétrogradé reste connecté jusqu'à la fin de sa session.
3. **Anti-force brute.** Le comportement exact (tentative comptée avant la vérification, pas de comptage pendant un blocage, course concurrente, ipKey /64, haché factice) est subtil. Une réécriture approximative ouvre une attaque par énumération ou par saturation.
4. **CSRF Phoenix et flash.** Le 403 par défaut d'`InvalidCSRFTokenError` casse le parcours « Formulaire expiré » et peut compter des tentatives de connexion.
5. **`?auto=1`.** Si l'actualisation (JS ou LiveView) prolonge la session ou vide le flash, les sessions n'expirent plus et les messages disparaissent.
6. **Collation et casse.** Doublons de noms d'équipes, d'organisations et de listes insensibles à la casse et aux accents (MySQL) : comportement différent sous PostgreSQL sans `citext` / `unaccent`.
7. **Comptage Unicode.** Écarts entre `mb_strlen` (points de code) et `String.length` (graphèmes) pour la longueur minimale du mot de passe et les noms limités à 100 caractères.
8. **Avatar.** Couleur calculée par crc32 : vérifier que `:erlang.crc32` donne le même résultat que PHP, sinon les couleurs changent (risque mineur).
9. **Hébergement.** La sortie d'OVH Perso change la détection HTTPS et de l'IP cliente. Une erreur de proxy de confiance fausse ipKey : bannissement collectif ou contournement des limites.
10. **Jetons existants.** Le préfixe `mpt_` et le hachage en base doivent rester compatibles, sinon les intégrations clientes (SDK) cassent.
11. **Textes testés mot pour mot.** De nombreux tests vérifient des messages exacts. Il faut décider si la V2 garde les textes ; sinon, réécrire les tests sans perdre l'intention.
12. **Perte de l'utilisabilité sans JS.** Toute l'interface fonctionne en POST + 303 sans JS (le JS ne fait qu'améliorer). Un passage à LiveView rendrait le JS obligatoire.
13. **Suppression définitive.** Avec Postfix, aucune copie ne reste ailleurs : les confirmations « Ils restent dans Mailpit » deviennent trompeuses, ce qui expose à une perte de données par erreur.
14. **Page Statut sans source de données.** Sans relais HTTP qui envoie des pings, la page Statut perd sa source. Il faut en définir une autre (relais Elixir, file Postfix).

### Questions ouvertes

1. Garde-t-on le rendu serveur + dashboard.js (actualisation par polling) ou passe-t-on à LiveView (PubSub) ? Si LiveView : quelle CSP, et accepte-t-on qu'il faille JS ?
2. Base de données V2 : MySQL (comme la V1, migration simple) ou PostgreSQL (standard Ecto) ? Cela conditionne la collation, `citext` et la migration des données.
3. Renomme-t-on les éléments « mailpit » (cookie `mailpit_admin`, tables `mailpit_*`, préfixe de jeton `mpt_`, namespace `App\Mailpit`) ? Si oui, avec quelle compatibilité pour les jetons existants ?
4. Les sessions V1 doivent-elles survivre à la bascule ? (Proposition : non, reconnexion forcée.)
5. Le Dashboard devient-il la source de vérité des domaines acceptés par Postfix (tables lues par Postfix), avec propagation automatique à l'ajout ou au retrait d'un domaine ?
6. Quel identifiant de mail en V2, et garde-t-on les ID Mailpit des mails migrés (la regex `[A-Za-z0-9_-]+` couvre UUID et ULID) ?
7. Les notions « incomplet » (pièces en attente) et « tronqué » existent-elles encore si le relais Elixir écrit directement, ou s'il appelle l'API dans la même release ?
8. Que montre la page Statut en V2 : pings du relais, file Postfix, rejets SMTP, taille de la base ? Qui collecte ces données ?
9. Qu'est-ce qui remplace `bin/create-admin.php`, `bin/status.php` et la levée de bannissement par SQL copiée depuis le log : tâche de release, commande mix, ou bouton dans « Comptes » ?
10. Le choix de servir `/html` et `/parts` uniquement sous `/v1/app/messages/{id}` (vérification du périmètre global, sans le contexte) est-il délibéré, et à conserver ?
11. Un super admin peut changer son propre rôle d'organisation ou se retirer d'une organisation : comportement voulu ?
12. Garde-t-on OPTIONS en 405 (et pas de CORS) sur le Dashboard ?
13. Où sont les logs en V2 (fichier, journald, agrégateur), et que dit la page 500 ?
14. Faut-il garder la doc intégrée en gabarits (HEEx) ou la générer à partir de Markdown ?
15. Le texte « Réservez vos adresses de test » de la page d'inscription doit être actualisé : quelle accroche en V2 ?
16. Garde-t-on la police Inter auto-hébergée et le CSS actuel tels quels (recommandé), ou introduit-on Tailwind (générateur par défaut de Phoenix), au risque de changer l'apparence ?
