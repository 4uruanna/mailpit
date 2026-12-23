# Étape 5.2 — Sessions, CSRF et flash

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.1 — Gabarit, design system et sécurité](005-01-gabarit-design-system-et-securite.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.6 — Rétention et maintenance](003-06-retention-et-maintenance.md) · **Taille** : M

## Objectif

Le Dashboard Phoenix ouvre, prolonge, revalide et ferme les sessions comme la V1, mais avec l'identité gardée côté serveur ([D22](001-01-decisions-architecture.md)) : une copie du cookie ne vaut plus rien après la déconnexion. Tout `POST` sans jeton CSRF valide est refusé par un flash et une `303`, sans être traité. Les requêtes automatiques `?auto=1` ne prolongent pas la session et ne consomment pas le flash. Les flashs qui portent un secret ne s'affichent qu'une fois. Toutes les redirections répondent `303`.

## Existant V1

- **Cookie** ([`Session.php`](../../../api/src/Dashboard/Session.php), SES-COOKIE) : `mailpit_admin`, chemin `base_path + /v1/app`, cookie de session du navigateur, `HttpOnly`, `SameSite=Strict`, `Secure` si la requête est en HTTPS, y compris par `X-Forwarded-Proto` d'un proxy de confiance. Session PHP en fichiers, `use_strict_mode`, `cache_limiter = nocache`.
- **Expiration** (SES-EXPIRY) : inactivité de plus de `app.session_lifetime` (43 200 s par défaut, 60 au moins) → session vidée et flash « Session expirée : reconnectez-vous. ». Seules les requêtes non automatiques mettent `last_activity` à jour.
- **Connexion** (SES-LOGIN) : `session_regenerate_id(true)`, nouveau jeton CSRF. La session garde l'identifiant, le rôle et `credentials` = SHA-256 du haché du mot de passe.
- **Revalidation** (SES-REVALIDATE, AUTH-REQUIRE) : à chaque requête, [`RequireUserMiddleware`](../../../api/src/Middleware/RequireUserMiddleware.php) relit le compte. S'il est supprimé, inactif, ou si l'empreinte du mot de passe a changé, la session est fermée ; si le compte existe encore, flash « Session fermée : reconnectez-vous. ». Sans compte : `303` vers `/v1/app/signin`. Avec `must_change_password`, hors des routes provisoires : flash « Mot de passe provisoire : choisissez un nouveau mot de passe pour continuer. » et `303` vers `/v1/app/account` (AUTH-PROVISIONAL). La page d'erreur revalide aussi.
- **Flash** (SES-FLASH) : `{type: success|error, message}`, rendu `<div class="flash …" role="status">`. Deux flashs portent des données : `provisional_password` (lié à l'ID du compte) et `new_token` (`list_id`, jeton). `takeFlash` rend `null` pour une requête automatique. Une page d'erreur ne le prend pas.
- **CSRF** ([`DashboardMiddleware.php`](../../../api/src/Middleware/DashboardMiddleware.php), CSRF-CHECK, CSRF-TOKEN) : 32 octets aléatoires en hexadécimal, créés à la demande, régénérés à la connexion. Champ caché `_csrf` dans chaque formulaire, déconnexion comprise. `POST` sans `_csrf` valide (`hash_equals`) : flash « Formulaire expiré : recommencez. », `303` vers `/v1/app/signin` (aucun compte en session) ou `/v1/app`. Pour `POST /signin`, aucune tentative n'est comptée.
- **Requête automatique** (AUTO-REQ) : `GET` avec `auto=1` : pas de prolongation, pas de flash pris.
- **Redirections** : `View::redirect` répond toujours `303`.
- **Tests** : dans [`DashboardTest`](../../../api/tests/Http/DashboardTest.php), `testFormWithoutCsrfIsRefused`, les trois `testSessionCookieIs…`, `testDeletedAdminIsSignedOut`, `testUnknownDashboardUrlShowsTheMenuWhenTheSessionCookieIsSent`, `testDatabaseErrorShowsAnInternalErrorPageWithoutDetails`, `testDatabaseErrorWithoutSessionAndInDebug`, `testStatusAutoRefreshDoesNotExtendTheSession` ; dans [`NavigationTest`](../../../api/tests/Http/NavigationTest.php), `testASessionClosedByAnErrorPageIsExplainedOnTheSignInPage`.

## Travail à réaliser

1. **Stockage.** Deux niveaux :
   - cookie `amnesic_session` (`Plug.Session`, magasin `:cookie`), **signé et chiffré** (`signing_salt` et `encryption_salt` dérivés de `SECRET_KEY_BASE`). Il porte `sid` (jeton aléatoire de 32 octets en base64url), `uid`, le flash ordinaire et le jeton CSRF de Plug ;
   - ligne `dashboard_sessions` ([3.4](003-04-schema-postgresql.md)) : `token_hash` = SHA-256 de `sid`, `user_id`, `credentials_hash`, `created_at`, `last_seen_at`. Elle seule fait foi pour l'identité.

   Migration de cette étape : la seule colonne `one_time jsonb` (flash porteur de secret, point 7), dont 5.2 est propriétaire ; [3.4](003-04-schema-postgresql.md) crée l'index sur `user_id`. Un magasin de session Plug entièrement en base est écarté : il écrirait une ligne par visiteur anonyme et par flash.
2. **Plug `AmnesicWeb.Plugs.DashboardSession`** :
   - options du cookie : chemin `base_path + /v1/app`, `http_only: true`, `same_site: "Strict"`, pas de `max_age` ;
   - `secure` vaut `AmnesicWeb.Https.https?/1` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)) pour la requête. `Plug.Session` fige ses options à l'initialisation : on prépare deux configurations (avec et sans `secure`), calculées au démarrage, car `base_path` n'est connu qu'à l'exécution ;
   - le cookie V1 `mailpit_admin` est ignoré.
3. **Contexte** (`Amnesic.Accounts`, horloge `Amnesic.Clock`) :
   - `open_session/1` : crée le jeton et la ligne ;
   - `get_dashboard_session/1` : ligne et compte par `token_hash` ;
   - `touch_session/2` ;
   - `close_session/1` ;
   - `close_other_sessions/2` : toutes les sessions du compte sauf la courante ;
   - `close_all_sessions/1` : toutes les sessions d'un compte (réinitialisation de son mot de passe par un super administrateur) ;
   - `refresh_credentials/2` ;
   - `put_one_time/2` (`session`, valeur) et `take_one_time/2` (`session`, `kind`).

   Ces fonctions sont utilisées par [5.4](005-04-connexion-inscription-et-mots-de-passe.md) (connexion, « Mon compte ») et [5.11](005-11-utilisateurs-et-bannissements.md) (réinitialisation, suppression).
4. **Plug `AmnesicWeb.Plugs.CurrentUser`**, à chaque requête du Dashboard, dans cet ordre :
   - sans `sid` : visiteur anonyme ;
   - ligne trouvée et `now - last_seen_at > API_SESSION_LIFETIME` → ligne supprimée, session vidée, flash « Session expirée : reconnectez-vous. » ;
   - ligne absente, ou compte supprimé, ou compte non actif, ou `credentials_hash` ≠ SHA-256 du haché actuel → ligne supprimée, session vidée. Flash « Session fermée : reconnectez-vous. » si le compte de `uid` existe encore ;
   - sinon, `assigns.current_user` reçoit le compte relu, sans le haché. Le rôle n'est jamais pris dans le cookie ([5.3](005-03-droits-et-perimetre.md)) ;
   - `last_seen_at` n'est écrit que pour une requête non automatique, et seulement si `now - last_seen_at ≥ min(60 s, API_SESSION_LIFETIME / 10)`.
5. **Garde des routes** (`AmnesicWeb.Plugs.RequireUser`, deux modes) :
   - `:require_user` : sans compte, `303` vers `/v1/app/signin` ; avec un mot de passe provisoire, flash AUTH-PROVISIONAL et `303` vers `/v1/app/account` ;
   - `:require_user_provisional` (`/signout`, `/account`, `/account/password`) : seulement le premier contrôle.

   Le parcours du mot de passe provisoire est testé en [5.4](005-04-connexion-inscription-et-mots-de-passe.md).
6. **Flash.** Module `AmnesicWeb.Flash` :
   - `put/3` (`:success` ou `:error`) écrit dans la session ;
   - `take/1` rend `nil` et ne touche à rien pour une requête automatique ;
   - le gabarit connecté le prend ; signin et signup rendent le leur en `role="alert"` ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) ; les pages d'erreur ne le prennent jamais ;
   - `fetch_flash`, `put_flash` et `:fetch_live_flash` sont retirés. Un test échoue si `lib/` les appelle.
7. **Flash porteur de secret** (mot de passe provisoire, nouveau jeton `mpt_`) :
   - écrit dans `dashboard_sessions.one_time`, jamais dans le cookie : une copie du cookie rejouée ne le ferait pas réapparaître ;
   - la valeur porte son type : `{"kind": "new_token" | "provisional_password", …}`. La colonne n'en garde qu'une : un nouveau secret remplace celui qui attend ;
   - `take_one_time(session, kind)` lit et efface en une seule requête, seulement si le type est celui demandé : `UPDATE … SET one_time = NULL FROM (SELECT … WHERE … AND one_time->>'kind' = $2 FOR UPDATE) old … RETURNING old.one_time`. Un secret d'un autre type reste en place, et la fonction rend `nil` ;
   - la première page non automatique qui demande son type le consomme. Il n'est affiché que si l'ID du compte ou de la liste correspond à la page, comme en V1 ([5.8](005-08-jetons-de-liste.md), [5.11](005-11-utilisateurs-et-bannissements.md)).
8. **CSRF.** Plug `AmnesicWeb.Plugs.Csrf` :
   - il s'appuie sur `Plug.CSRFProtection` : `valid_state_and_csrf_token?/2` si cette fonction est publique, sinon `rescue` de `InvalidCSRFTokenError` (à vérifier) ;
   - jeton invalide sur un `POST` → `halt`, flash « Formulaire expiré : recommencez. », `303` vers `/v1/app/signin` si la session n'a pas de `uid`, sinon `/v1/app`. Aucune action n'est appelée, donc aucune tentative de connexion n'est comptée ;
   - champ caché `_csrf_token` (`Plug.CSRFProtection.get_csrf_token/0`), posé par `<.post_form>` ([5.1](005-01-gabarit-design-system-et-securite.md)). Il est masqué autrement à chaque réponse : il reste hors des zones `data-refresh-region`, sinon `dashboard.js` les remplace à chaque actualisation ([5.5](005-05-accueil-et-mails.md)) ;
   - à la connexion et à la déconnexion : `configure_session(renew: true)` et `delete_csrf_token/0`.
9. **Parseur** dans le pipeline : `Plug.Parsers` avec `parsers: [:urlencoded]`, `pass: ["*/*"]` et `length: 1_048_576` (proposition, assez pour 255 adresses ou 500 ID). Un corps JSON ou `multipart` n'est pas lu : faute de jeton, le CSRF le refuse.
10. **Requête automatique.** Plug `AmnesicWeb.Plugs.AutoRequest`, en tête du pipeline : `GET` avec `auto=1` exactement → `assigns.auto_request = true`. L'expiration et la revalidation s'appliquent quand même : une session expirée renvoie une `303`, que `dashboard.js` traite en rechargeant la page (JS-AUTOREFRESH).
11. **Redirection.** `AmnesicWeb.Redirect.see_other/2` : `Location` = chemin préfixé par `base_path`, statut `303`, corps vide, sans passer par `redirect/2` (qui répond `302`). Une recherche en CI refuse `redirect(` dans `lib/amnesic_web` hors de ce module.
12. **Pipelines du routeur.** `:dashboard` = `AutoRequest` → `DashboardSession` → `Parsers` → `Csrf` → `CurrentUser`. La route attrape-tout et les pages d'erreur de [5.1](005-01-gabarit-design-system-et-securite.md) lisent la session et revalident, sans CSRF et sans prendre le flash. Une `5xx` reste en gabarit invité.
13. **Aide de test** `test/support/dashboard_browser.ex`, portée de [`DashboardBrowser.php`](../../../api/tests/Support/DashboardBrowser.php) et utilisée par les étapes 5.3 à 5.11 :
    - `create_user/3` en base, bcrypt de coût 4 ;
    - navigateurs nommés, chacun avec ses cookies (`Phoenix.ConnTest.recycle/1`), IP `192.0.2.20` ;
    - `sign_in/1`, qui ouvre la session par `open_session/1` et pose le cookie ; [5.4](005-04-connexion-inscription-et-mots-de-passe.md) le fait passer par le vrai formulaire ; `get/2` ; `page/2` (exige `200`) ;
    - `post/4` avec le `_csrf_token` lu sur la page d'origine ;
    - `flash/1`, qui suit la `303` et lit le flash avec la regex V1.
14. **Page `/v1/app` minimale et déconnexion.**
    - `GET /v1/app`, derrière `:require_user` : le titre et le flash dans le gabarit connecté, rien d'autre. [5.5](005-05-accueil-et-mails.md) la remplace par l'Accueil ;
    - `POST /v1/app/signout`, derrière `:require_user_provisional` : `close_session/1`, flash « Vous êtes déconnecté. », `303` vers `/v1/app/signin` (SIGNOUT). La page de connexion arrive en [5.4](005-04-connexion-inscription-et-mots-de-passe.md).

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Cookie `mailpit_admin` | `amnesic_session` ; sessions V1 non reprises | EC-24 (reconnexion annoncée, [001-07](001-07-strategie-de-bascule-et-communication.md)) |
| Chemin, `HttpOnly`, `SameSite=Strict`, `Secure` selon HTTPS ou proxy de confiance, cookie de session (SES-COOKIE) | Identique | — |
| Déconnexion : copie du cookie invalide (régénération PHP) | Identique : ligne supprimée | — |
| 12 h d'inactivité, « Session expirée » (SES-EXPIRY) | Identique ; `last_seen_at` peut retarder d'au plus `min(60 s, durée / 10)` | EC-29 (précision) |
| Revalidation à chaque requête, « Session fermée » (SES-REVALIDATE) | Identique | — |
| Changement de mot de passe : autres sessions fermées | Identique, par suppression des lignes et par empreinte | — |
| CSRF invalide → flash + `303`, aucune tentative comptée (CSRF-CHECK) | Identique | — |
| Champ `_csrf`, jeton hexadécimal fixe (CSRF-TOKEN) | `_csrf_token`, jeton masqué par requête, champ placé hors des zones actualisées ([5.5](005-05-accueil-et-mails.md)) | EC-24 (clients scriptés) |
| `?auto=1` : ni prolongation ni flash consommé (AUTO-REQ) | Identique | — |
| Flash typé, secret affiché une fois et lié à un ID (SES-FLASH) | Identique ; secret gardé côté serveur | — |
| Toutes les redirections en `303` | Identique | — |

## Tests

Les pages de connexion et de mails n'existent pas encore. Les tests ouvrent leurs sessions par `open_session/1` et visitent la page `/v1/app` du point 14 ; un flash destiné à la page de connexion est lu dans la session. Ce qui demande une page à venir est marqué « vert à partir de ».

- **Portés** (ExUnit, CI) :
  - `testFormWithoutCsrfIsRefused`, ici sur `POST /v1/app/signout` : `303` vers `/v1/app/signin` avec le flash. Sur le formulaire de connexion, il est vert à partir de [5.4](005-04-connexion-inscription-et-mots-de-passe.md). Le volet « aucune tentative comptée » est rejoué en [5.4](005-04-connexion-inscription-et-mots-de-passe.md) ;
  - les trois tests `Secure` : HTTPS direct, proxy de confiance avec `X-Forwarded-Proto: https`, clair avec `API_FORCE_HTTPS=false` ;
  - `testDeletedAdminIsSignedOut` ;
  - `testUnknownDashboardUrlShowsTheMenuWhenTheSessionCookieIsSent` ;
  - les deux tests « base injoignable » : `500` en gabarit invité, sans détail, puis avec détail en debug. Le second passe par le formulaire de connexion en V1 : cette forme est verte à partir de [5.4](005-04-connexion-inscription-et-mots-de-passe.md) ;
  - `testASessionClosedByAnErrorPageIsExplainedOnTheSignInPage` : texte affiché vert à partir de [5.4](005-04-connexion-inscription-et-mots-de-passe.md) ;
  - `testStatusAutoRefreshDoesNotExtendTheSession`, écrit ici sur la page `/v1/app` ; la version sur la page Statut vient en [5.9](005-09-page-statut.md).
- **Nouveaux** :
  - cookie rejoué après « Déconnexion » → `303` vers signin ;
  - le cookie décodé en base64 ne contient ni `uid` lisible ni jeton ;
  - horloge avancée de 12 h + 1 s → « Session expirée » ; 12 h − 1 s avec des requêtes `?auto=1` seulement → expirée aussi ;
  - au plus une écriture de `last_seen_at` par minute sur 100 requêtes (compteur de requêtes Ecto) ;
  - `?auto=1` ne prend ni le flash ni le secret, et ne réécrit pas le cookie ;
  - secret, sur `put_one_time/2` et `take_one_time/2` : rendu une fois, `nil` ensuite ; un autre type demandé ne l'efface pas ; absent du journal ;
  - secret affiché une fois, absent après rechargement, absent si le cookie d'avant est rejoué : vert à partir de [5.8](005-08-jetons-de-liste.md) (jeton) et [5.11](005-11-utilisateurs-et-bannissements.md) (mot de passe provisoire) ;
  - aucun `302` sous `/v1/app` : chaque action `POST` des étapes 5.4 à 5.11 est ajoutée à un test commun ;
  - `POST` en JSON → `303` CSRF ; corps de plus de 1 Mio → page d'erreur `413` ;
  - recherche en CI de `put_flash`, `fetch_flash` et `redirect(`.

## Critères d'acceptation

- [ ] Les tests ci-dessus passent en CI.
- [ ] En préproduction, les attributs du cookie relevés dans le navigateur sont `HttpOnly`, `Secure`, `SameSite=Strict`, chemin `/v1/app`, sans date d'expiration (vérifiable à partir de [5.4](005-04-connexion-inscription-et-mots-de-passe.md)).
- [ ] EC-24 et EC-29 sont à jour au registre de [001-03](001-03-specification-du-contrat-v1.md).

## Points d'attention

- `Plug.Session` en magasin `:cookie` signe le contenu et peut lui appliquer une durée de validité par défaut (à vérifier) : elle doit être nulle ou supérieure à `API_SESSION_LIFETIME`, sinon la session tombe sans flash.
- Une ligne purgée par [3.6](003-06-retention-et-maintenance.md) après `API_SESSION_LIFETIME` + 24 h donne « Session fermée » au lieu de « Session expirée ». Seul un cookie de navigateur restauré au-delà de ce délai est concerné.
- Le réhachage à la connexion ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) change l'empreinte et ferme les autres sessions du compte, comme en V1. La session courante est mise à jour dans la même transaction.
- Le cookie chiffré reste borné à 4 Ko : le flash ordinaire y tient, aucune autre donnée ne doit y être ajoutée.
- `SameSite=Strict` : un lien vers le Dashboard ouvert depuis une autre application arrive sans cookie, et la première page paraît déconnectée. C'est le comportement V1, à garder.
