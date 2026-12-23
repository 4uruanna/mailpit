# Étape 5.4 — Connexion, inscription et mots de passe

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.2 — Sessions, CSRF et flash](005-02-sessions-csrf-et-flash.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), [3.7 — Commandes de release](003-07-commandes-de-release.md), essai E5 de [001-02](001-02-essais-de-faisabilite.md) · **Taille** : L

## Objectif

Les pages publiques et « Mon compte » se comportent comme en V1 : mêmes codes, mêmes textes, même anti-force brute, mêmes journaux. Les mots de passe des comptes repris restent valables ([D17](001-01-decisions-architecture.md)). Les seuls textes qui changent sont ceux qui citaient un outil V1, fixés en [3.7](003-07-commandes-de-release.md), et l'accroche périmée de l'inscription. L'étape se livre en deux demandes de fusion : connexion et anti-force brute, puis inscription et « Mon compte ».

## Existant V1

- **Connexion** ([`SignInController.php`](../../../api/src/Action/Dashboard/SignInController.php), [`signin.php`](../../../api/templates/signin.php)) :
  - `GET /signin` : `303` vers `/v1/app` si une session est ouverte. Le formulaire a `username` (`maxlength` 255) et `password`, la note « 5 échecs en 24 heures bloquent un identifiant 72 heures depuis votre adresse ; 30 échecs bannissent l'adresse. » et le lien « Créer un compte » ;
  - identifiant ou mot de passe vide, identifiant de plus de 255 caractères, mot de passe de plus de 4096 octets → `422` « Saisissez votre identifiant et votre mot de passe. » (SIGNIN-VALID) ;
  - un échec est rendu sur la page avec son code et l'identifiant saisi, dans un flash `role="alert"`.
- **Messages** (SIGNIN-MESSAGES, SIGNIN-NOADMIN, SIGNIN-PENDING) :
  - `401` « Identifiant ou mot de passe incorrect. Encore %d essai(s) avant blocage de 72 heures. », ou « … Encore %d essai(s) depuis votre adresse avant son bannissement. » quand l'adresse est la limite la plus proche ;
  - à 0 essai restant : « … Identifiant bloqué pour 72 heures depuis votre adresse. », ou le texte du bannissement ;
  - `429` + `Retry-After` (secondes) : « Trop de tentatives pour cet identifiant depuis votre adresse. Réessayez dans %s. », en heures au-delà de 3600 s, sinon en minutes, arrondi au-dessus ;
  - `403` « Trop de tentatives depuis votre adresse : elle est bannie. Contactez un super administrateur pour lever le bannissement. » ;
  - sans super administrateur actif, le `401` ajoute « Aucun administrateur n'existe encore : … « php bin/create-admin.php » … Les identifiants de l'interface de Mailpit ne fonctionnent pas ici. » ;
  - compte en attente avec le bon mot de passe : `403` « Votre inscription n'a pas encore été validée par un administrateur : vous pourrez vous connecter dès qu'elle le sera. ».
- **Anti-force brute** ([`LoginThrottle.php`](../../../api/src/Auth/LoginThrottle.php), [`LoginAttemptRepository.php`](../../../api/src/Persistence/LoginAttemptRepository.php), SIGNIN-THROTTLE, DAT-LOGIN-01 à 04) :
  - clé : identifiant en `mb_strtolower(trim)`, même inexistant, et `ip_key` (IPv4 exacte, IPv4 mappée ramenée, IPv6 ramenée à son `/64`, autre valeur tronquée à 45 caractères) ;
  - 5 échecs par couple en 24 h → blocage de 72 h de cet identifiant depuis cette adresse, jamais prolongé ; 30 échecs de l'adresse → bannissement permanent (ligne `username = ''`), prioritaire ;
  - ordre : purge des tentatives de plus de 24 h, contrôle du blocage (aucune vérification, rien de compté), **enregistrement de la tentative avant la vérification**, comptage en une requête ; si une course a dépassé la limite, la tentative est retirée et le blocage posé ;
  - vérification contre un haché factice `$2y$12$…` si le compte n'existe pas, et appel de `hasAdmin` à chaque échec : même temps de réponse ;
  - succès : tentative supprimée, couple remis à zéro (`cleared`), compteur de l'adresse gardé, haché recalculé si `password_needs_rehash` ;
  - journal (SIGNIN-LOG) : `[signin] échec pour « x » depuis ip (n/5 pour cet identifiant, n/30 pour l'adresse) : raison`, lignes de blocage et de bannissement. La ligne du bannissement contient la requête `DELETE FROM mailpit_login_blocks …`.
- **Déconnexion** (SIGNOUT) : `POST /signout`, flash « Vous êtes déconnecté. », `303` vers signin.
- **Inscription** ([`SignUpController.php`](../../../api/src/Action/Dashboard/SignUpController.php), SIGNUP), dans cet ordre :
  - identifiant `mb_strtolower(trim)` contre `^[a-z0-9][a-z0-9._@-]{2,63}$` → `422` avec le texte « Identifiant invalide : 3 à 64 caractères… » ;
  - politique de mot de passe → `422` ; confirmation `password_confirm` différente → `422` « Les deux mots de passe sont différents. » ;
  - 5 inscriptions par heure et par `ip_key` → `429` + `Retry-After: 3600` ; 100 comptes en attente → `429` + `Retry-After: 3600` ;
  - identifiant pris, sans casse ni accents → `409` « Cet identifiant est déjà pris : choisissez-en un autre. » ;
  - succès : compte `member`/`pending`, `signup_ip` = `ip_key`, flash « Compte créé. Un administrateur doit maintenant le valider… », lignes `[signup]`.
- **Politique** ([`PasswordPolicy.php`](../../../api/src/Auth/PasswordPolicy.php), PWD-POLICY, PWD-PROVISIONAL) : moins de 12 caractères (`mb_strlen`) → « trop court » ; plus de 72 octets → « trop long » ; UTF-8 invalide ou `[\x00-\x1F\x7F]` → « caractère non autorisé », testés dans cet ordre. Mot de passe provisoire : 20 caractères dans un alphabet de 55 signes. Hachage bcrypt `$2y$`, coût 12.
- **Mon compte** ([`AccountController.php`](../../../api/src/Action/Dashboard/AccountController.php), [`account.php`](../../../api/templates/account.php), ACCOUNT) :
  - champs `current_password`, `password`, `password_confirm` ;
  - contrôles dans cet ordre : « Mot de passe actuel incorrect. » (4096 octets au plus, ligne `[account]`), politique, « Les deux nouveaux mots de passe sont différents. », « Choisissez un mot de passe différent de l'actuel. » ;
  - succès : « Mot de passe changé. », `must_change_password = 0`, session courante gardée, autres sessions fermées. `303` vers `/v1/app` si le mot de passe était provisoire, sinon vers `/v1/app/account`.
- **Tests** :
  - dans [`DashboardTest`](../../../api/tests/Http/DashboardTest.php) : `testPagesRedirectToSignInWhenNotSignedIn`, `testSignInPage`, `testWrongPassword`, `testSignInWithoutAnyAdminSaysSo`, `testBlockedSignInMessages`, et le volet « aucune tentative comptée » de `testFormWithoutCsrfIsRefused` ;
  - [`LoginThrottleTest`](../../../api/tests/Integration/LoginThrottleTest.php) (17), [`LoginThrottleIpKeyTest`](../../../api/tests/Unit/Auth/LoginThrottleIpKeyTest.php) (8 cas), [`PasswordPolicyTest`](../../../api/tests/Unit/Auth/PasswordPolicyTest.php) (4, avec tables de cas) ;
  - dans [`MembersTest`](../../../api/tests/Http/MembersTest.php) : `testSignUpValidation`, `testSignUpIsLimitedPerAddressAndByPendingAccounts`, `testSignUpWaitsForAnAdministrator` (partagé avec [5.11](005-11-utilisateurs-et-bannissements.md)) et `testChangingYourPasswordClosesYourOtherSessions` ;
  - dans [`UserRepositoryTest`](../../../api/tests/Integration/UserRepositoryTest.php) : `testRegisterCreatesAPendingMember`, `testHasAdminNeedsAnActiveAdministrator`, `testRecentSignupsArePerAddressAndWindow`, `testChangePassword`. Les autres cas de ce fichier sont portés en [5.11](005-11-utilisateurs-et-bannissements.md).

## Travail à réaliser

1. **Mots de passe** : compléter `Amnesic.Accounts.Password`, créé en [3.7](003-07-commandes-de-release.md) avec `hash/1`.
   - `verify/2` : un haché `$2y$` est réécrit en `$2b$` avant `Bcrypt.verify_pass/2`, les deux variantes étant équivalentes ([D17](001-01-decisions-architecture.md)).
   - `needs_rehash?/1` : vrai si le préfixe n'est pas `$2b$` ou si le coût diffère du coût configuré.
   - `bcrypt?/1` : forme `$2[aby]$NN$` + 53 caractères, pour la raison du journal.
   - `dummy_verify/1` : vérifie le haché factice V1, réécrit en `$2b$` et de même coût que les vrais. `Bcrypt.no_user_verify/1` est l'autre choix (à vérifier) ; il doit coûter le même temps.
   - Coût bcrypt : 12 en production, 4 en test (configuration de `bcrypt_elixir`).
2. **Politique** : `Amnesic.Accounts.PasswordPolicy.check/1` avec les trois messages V1 et l'ordre V1. La longueur est mesurée en points de code par `Amnesic.Text.length/1` ([3.3](003-03-objets-valeur-et-parseurs.md)), et les octets par `byte_size/1`. `provisional/0` reprend le tirage de [3.7](003-07-commandes-de-release.md) ; le déplacer ici s'il a été écrit ailleurs, sans le dupliquer.
3. **Anti-force brute** : `Amnesic.Accounts.LoginThrottle.attempt/3`. Il rend `{:ok, user}`, `{:invalid, remaining, limit, no_admin?}` ou `{:blocked, retry_after | nil, limit}`.
   - Constantes V1 : 5, 30, 24 h, 72 h.
   - `ip_key` par `Amnesic.Accounts.IpKey.from_ip/1` ([3.7](003-07-commandes-de-release.md)), sur `assigns.client_ip` ([3.2](003-02-https-en-tetes-et-ip-cliente.md)).
   - **Clé d'identifiant** : `Amnesic.Text.normalize/1` de la saisie, remplacé par l'identifiant du compte trouvé (égalité `ci_ai`) s'il existe. En V1, `login_attempts.username` était comparé sans accents ; en V2 cette colonne est en `C` ([D6](001-01-decisions-architecture.md)). Sans ce remplacement, `alicé` et `alice` seraient comptés à part, et la limite de 5 serait contournée. La commande `unblock` de [3.7](003-07-commandes-de-release.md) utilise la même fonction.
   - Une requête SQL par opération V1, **chacune validée seule, jamais dans une transaction commune** : la tentative doit être visible des requêtes concurrentes avant la vérification bcrypt.
     - `purge` ;
     - `blocked` : bannissement d'abord ;
     - `record` : `INSERT … RETURNING id` ;
     - `recent` : deux comptages `FILTER` en une requête ;
     - `delete` et `clear` ;
     - `block` : `INSERT … ON CONFLICT (ip_key, username) DO UPDATE … WHERE login_blocks.blocked_until <= $now`, donc jamais prolongé ;
     - `ban` : `INSERT … ON CONFLICT DO NOTHING`. Le bannissement n'est nouveau, et journalisé, que si une ligne a été insérée.
   - Toutes les dates viennent de `Amnesic.Clock` ([3.4](003-04-schema-postgresql.md)).
   - Succès : réhachage si `needs_rehash?/1`, sans toucher `must_change_password`.
4. **Journal** : lignes `[signin]` V1 au catalogue `Amnesic.Log`, avec les textes de [3.7](003-07-commandes-de-release.md) :
   - raison « aucun administrateur actif dans users, créez-en un (amnesic-api create-admin) » ;
   - raison « mot de passe incorrect, et celui enregistré n'est pas un haché bcrypt : recréez-le (amnesic-api create-admin) » ;
   - bannissement « … ; pour la débannir : amnesic-api unban <ip_key> ».

   Le mot de passe n'apparaît jamais ; le paramètre est filtré par `filter_parameters` ([3.1](003-01-projet-configuration-et-journal.md)).
5. **Connexion** : `AmnesicWeb.Dashboard.SignInController`, routes publiques du pipeline `:dashboard` ([5.2](005-02-sessions-csrf-et-flash.md)).
   - Validation `422` V1 : 255 caractères mesurés par `Amnesic.Text.length/1`, 4096 octets.
   - Codes, textes et `Retry-After` V1. `delay/1` est porté avec l'arrondi au-dessus.
   - Texte SIGNIN-NOADMIN remplacé par : « Aucun administrateur n'existe encore : créez le premier compte avec « amnesic-api create-admin <identifiant> » sur le serveur (README de l'API). Les identifiants d'autres outils ne fonctionnent pas ici. » Le début de la phrase est celui de [3.7](003-07-commandes-de-release.md) ; la seconde phrase ne cite plus Mailpit ([D18](001-01-decisions-architecture.md)). C'est l'écart EC-19 du registre de [001-03](001-03-specification-du-contrat-v1.md). Ce texte ne sert qu'à une installation neuve (préproduction, tutoriel) : la production reprend les comptes de la V1 ([6.2](006-02-reprise-des-donnees.md)).
   - Compte actif : `open_session/1` ([5.2](005-02-sessions-csrf-et-flash.md)), puis `303` vers `/v1/app`, ou vers `/v1/app/account` avec le flash du mot de passe provisoire.
   - Compte en attente : `403` et ligne `[signin] « x » : inscription pas encore validée…`.
   - `sign_in/1` de l'aide de test ([5.2](005-02-sessions-csrf-et-flash.md)) passe par ce formulaire à partir d'ici.
6. **Déconnexion** : action livrée en [5.2](005-02-sessions-csrf-et-flash.md) ; son flash s'affiche ici, sur la page de connexion.
7. **Inscription** : `SignUpController`, mêmes contrôles et même ordre.
   - `register/3` : `INSERT … ON CONFLICT DO NOTHING` sur l'unicité `ci_ai` de `users.username`. Aucune ligne insérée → `409`.
   - `recent_signups/2` et `count_pending/0` sur l'horloge de l'application.
   - Le texte d'accroche V1 « Réservez vos adresses de test et lisez leurs mails. » est périmé : on ne réserve plus d'adresses, on lit les mails des listes de ses équipes (inventaire 03, SIGNUP). Il devient « Lisez les mails de test des listes de vos équipes. », proposé ici, relu et figé en [9.6](009-06-documentation-de-la-reception.md). Aucun test V1 ne l'affirme.
8. **Mon compte** : `AccountController`, routes du pipeline `:require_user_provisional`.
   - Compte disparu → `close_session/1` et `303` vers signin.
   - Succès, en une transaction : nouveau haché, `must_change_password = false`, `close_other_sessions/2`, `refresh_credentials/2` de la session courante.
   - Ensuite seulement : flash, ligne `[account]`, `303`.
9. **Gabarits** : `signin`, `signup` et `account` repris de la V1, en gabarit invité pour les deux premiers. Formulaires `<.post_form>` avec `_csrf_token`, champ `username` caché dans « Mon compte » pour les gestionnaires de mots de passe.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Codes `401`/`403`/`422`/`429`, `Retry-After`, textes de connexion (SIGNIN-*) | Identiques | — |
| Texte SIGNIN-NOADMIN citant `php bin/create-admin.php` et Mailpit | Commande `amnesic-api create-admin`, « autres outils » | EC-19 |
| 5 / 30 / 24 h / 72 h, ordre purge → blocage → enregistrement → vérification | Identique | — |
| Identifiant comparé sans casse ni accents dans les tentatives | Clé = identifiant du compte trouvé | Même effet pour les comptes existants |
| `ip_key` et ses 8 cas (SIGNIN-IPKEY) | Identique | — |
| Haché factice, `hasAdmin` à chaque échec | Identique | — |
| Horloge MySQL `NOW(6)` | Horloge de l'application | Non visible |
| Journal de bannissement avec `DELETE FROM mailpit_login_blocks …` | `amnesic-api unban …` ([3.7](003-07-commandes-de-release.md)) | Exploitation (README) |
| Hachés `$2y$`, réhachage si besoin | `$2y$` acceptés, nouveaux hachés `$2b$` ([D17](001-01-decisions-architecture.md)) | Exploitation (README) : format stocké ([D17](001-01-decisions-architecture.md)) |
| Inscription : ordre, `422`/`409`/`429`, 5 par heure, 100 en attente (SIGNUP) | Identique | — |
| Accroche « Réservez vos adresses de test et lisez leurs mails. » | « Lisez les mails de test des listes de vos équipes. » | EC-26 (texte) |
| Politique : 12 points de code, 72 octets, messages et ordre (PWD-POLICY) | Identique | — |
| Provisoire : 20 signes, alphabet de 55 (PWD-PROVISIONAL) | Identique | — |
| Mon compte : ordre des contrôles, autres sessions fermées, redirection (ACCOUNT) | Identique | — |

## Tests

- **Portés** (ExUnit ; `LoginThrottleTest` sur base réelle `:db_reel`) :
  - les 17 cas de `LoginThrottleTest`, horloge injectée au lieu de dates SQL ;
  - les 8 cas de `LoginThrottleIpKeyTest` ;
  - les tables de `PasswordPolicyTest` ;
  - les 4 cas de `UserRepositoryTest` cités plus haut, sur le contexte `Amnesic.Accounts` ;
  - les tests de `DashboardTest` et `MembersTest` cités plus haut, textes compris ;
  - les tests de [5.2](005-02-sessions-csrf-et-flash.md) marqués « vert à partir de 5.4 ».
- **Nouveaux** :
  - haché `$2y$` de coût 12 d'un mot de passe de test, produit une fois avec PHP et versionné (ce n'est pas un haché de production, contrairement à E5) : connexion acceptée, haché devenu `$2b$`, deuxième connexion sans réhachage ;
  - mot de passe de 100 octets vérifié contre un haché V1 des 72 premiers octets : même résultat qu'en PHP (troncature de `bcrypt_elixir` à vérifier) ;
  - concurrence : 20 connexions simultanées et fausses pour un couple à 4 essais restants. Au plus 5 échecs comptés, aucun blocage prolongé ;
  - `Alicé` et `ALICE` comptent sur le même couple que `alice` ;
  - identifiant inconnu : le module de hachage injecté est appelé une fois, comme pour un compte connu ;
  - lignes de journal exactes (`capture_log`), aucun mot de passe en clair, y compris au niveau debug ;
  - « Mon compte » : la session courante survit, une seconde session du même compte reçoit « Session fermée : reconnectez-vous. » ;
  - parcours `amnesic-api create-admin` → connexion → `/v1/app/account` forcé → changement → `/v1/app`.

## Critères d'acceptation

- [ ] Les tests portés et nouveaux passent en CI.
- [ ] L'essai E5 de [001-02](001-02-essais-de-faisabilite.md) est conclu et confirme [D17](001-01-decisions-architecture.md).
- [ ] En préproduction, le 6e échec d'un même identifiant depuis une adresse donne `429` + `Retry-After` ; une adresse bannie l'est encore après redémarrage de l'API, puis débannie par `amnesic-api unban`.
- [ ] Les gabarits et contrôleurs de connexion, d'inscription et de « Mon compte », ainsi que `LoginThrottle`, ne contiennent ni `create-admin.php`, ni `mailpit_login_blocks`, ni « Mailpit » (recherche en CI).
- [ ] L'outil de comparaison de [5.1](005-01-gabarit-design-system-et-securite.md) a été passé sur les pages de l'étape : chaque différence avec la V1 est couverte par le registre de [1.3](001-03-specification-du-contrat-v1.md), ou corrigée.
- [ ] EC-19 est vérifié contre le texte rendu, et l'accroche d'inscription est à jour sous EC-26, au registre de [001-03](001-03-specification-du-contrat-v1.md). La ligne de journal du bannissement va dans le README de l'API ([6.6](006-06-documentation-de-l-api-phoenix.md)), pas au registre.

## Points d'attention

- Retour arrière vers la V1 : `export-v1` de [6.3](006-03-procedure-de-retour-arriere.md) réécrit les hachés `$2b$` de Phoenix en `$2y$`, même algorithme pour un mot de passe de 72 octets au plus. Le retour ne dépend donc pas de l'essai E5.
- `Plug.Parsers` refuse probablement un formulaire en UTF-8 invalide avant le contrôleur, avec une `400` (à vérifier). La branche « UTF-8 invalide » de la politique reste testée en unitaire ; le test HTTP attend alors la page « Requête invalide ».
- `Amnesic.Text.length/1` doit compter un octet invalide comme `mb_strlen`, sinon l'ordre des messages change pour une entrée invalide (à vérifier contre les cas de `PasswordPolicyTest`).
- Les blocages repris de la V1 sous une variante accentuée d'un identifiant ne s'appliquent plus. L'effet est borné à 72 h.
- Les limites de l'inscription (5 par heure, 100 en attente) se lisent avant l'écriture, sans verrou : deux requêtes simultanées peuvent les dépasser d'une unité, comme en V1.
- Le coût bcrypt de 12 prend environ 250 ms par vérification (à mesurer sur la machine de [D4](001-01-decisions-architecture.md)). Bandit sert chaque requête dans son processus, mais les NIF de `bcrypt_elixir` tournent sur les ordonnanceurs « dirty CPU », un par cœur (à vérifier) : au-delà, les vérifications attendent leur tour. Un afflux de connexions ralentit donc toutes les connexions sans bloquer le reste du Dashboard ; la limite de 30 par adresse le borne en partie.
