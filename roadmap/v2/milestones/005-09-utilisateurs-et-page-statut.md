# Étape 5.9 — Utilisateurs et page Statut

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.4](005-04-connexion-inscription-et-mots-de-passe.md), [5.3](005-03-droits-et-perimetre.md), [5.2](005-02-sessions-csrf-et-flash.md), [4.5](004-05-ping-de-sante.md), [3.6](003-06-retention-et-maintenance.md), [3.7](003-07-commandes-de-release.md) · **Taille** : L

## Objectif

Deux pages réservées au super administrateur :
- **Utilisateurs** valide ou refuse les inscriptions, change les rôles, réinitialise les mots de passe et supprime les comptes, comme en V1. Elle gagne un bouton « Lever le bannissement », qui évite la commande `unban` pour une adresse bannie à tort.
- **Statut** devient une page **par relais**. Deux relais pingent la même API à deux moments : en préproduction, le relais PHP de préproduction ([2.6](002-06-preproduction-sur-la-machine.md), démarré en [3.9](003-09-release-proxy-tls-et-preproduction.md)) et le relais Elixir de préproduction ([7.1](007-01-application-configuration-et-deploiement.md)) dès le jalon 7 ; en production, le relais PHP et le relais Elixir pendant la recette de [9.1](009-01-recette-de-bout-en-bout.md) et la vidange de [9.4](009-04-observation-et-vidange.md) (EC-27). Chacun a son état, sa latence, sa disponibilité, ses coupures et ses compteurs. Un relais muet depuis plus de 90 s est « Déconnecté » sans masquer l'autre. Les champs facultatifs de [4.5](004-05-ping-de-sante.md) sont affichés.

La clôture du [jalon 7](007-relais-elixir.md), dont un critère lit `elixir-preprod` sur cette page ([7.9](007-09-ping-de-sante.md)), et le [jalon 9](009-bascule-de-la-reception.md) dépendent de cette étape.

## Existant V1

- **Routes** ([`Kernel.php`](../../../api/src/Kernel.php), groupe `RequireAdmin`, `403` « Page réservée aux administrateurs. ») :
  - `GET /v1/app/users`, `GET /v1/app/users/{id}` ;
  - `POST /v1/app/users/{id}/approve|delete|role|password` ;
  - `GET /v1/app/status`.
- **Comptes** ([`UsersController.php`](../../../api/src/Action/Dashboard/UsersController.php), [`users.php`](../../../api/templates/users.php), [`user.php`](../../../api/templates/user.php), [`UserRepository.php`](../../../api/src/Persistence/UserRepository.php)) :
  - `id` absent, de plus de 10 chiffres ou inconnu → `404` « Compte inconnu. ». Journal `[users] <action> par « u »` ;
  - liste : comptes en attente d'abord, du plus ancien au plus récent, puis tous les autres par identifiant (`ORDER BY u.status = 'pending' DESC, IF(u.status = 'pending', u.created_at, NULL), u.username`). Deux sections :
    - « Inscriptions à valider (N) » : Identifiant, Inscrit le, Depuis (`signup_ip`), boutons Valider et Refuser. Confirmation « Refuser l'inscription de « x » ? Le compte est supprimé. » ;
    - « Comptes » : Identifiant (+ « vous », + « mot de passe provisoire »), Rôle (« Super administrateur » ou « Membre »), Organisations, Créé le, Validé le ;
  - validation : « Inscription de « x » validée : ce compte peut maintenant se connecter. », ou « Le compte « x » n'attendait pas de validation. » (erreur), `303` vers `/v1/app/users` ;
  - suppression :
    - « Vous ne pouvez pas supprimer votre propre compte. » ;
    - « Inscription de « x » refusée. » ou « Compte « x » supprimé : il quitte ses organisations, ses équipes et ses listes, et ses jetons sont supprimés (les mails restent). » ;
    - jetons supprimés explicitement, en plus de la cascade ;
  - rôle : « Rôle inconnu. », « Vous ne pouvez pas changer votre propre rôle. », « Rôle inchangé. », « « x » est maintenant administrateur. », ou « « x » est maintenant membre. Les jetons qu'il avait créés pour les listes qu'il ne voit plus sont supprimés. ». La purge se fait dans la transaction de `setRole` ;
  - mot de passe :
    - « Pour votre propre compte, changez votre mot de passe dans « Mon compte ». » ;
    - mot de passe provisoire de `PasswordPolicy::provisional()`, `must_change_password` ;
    - flash `provisional_password` `{id, password}`, « Mot de passe de « x » réinitialisé : ses sessions ouvertes sont fermées. » ;
    - carte « Mot de passe provisoire : transmettez-le à « x ». Il ne sera plus jamais affiché. » ;
  - fiche : Rôle, État, Créé le, Validé le, Mot de passe. « Inscrit depuis » vaut `— (compte créé avec bin/create-admin.php)` sans `signup_ip`. Suivent les organisations du compte et la note « Votre propre rôle et votre compte ne se changent pas ici… ».
- **Bannissements** : aucune page ne les montre. On les lève en SQL ([`LoginThrottle.php`](../../../api/src/Auth/LoginThrottle.php)), ou en V2 avec `amnesic-api unban` ([3.7](003-07-commandes-de-release.md)). Un bannissement est une ligne `login_blocks` avec `username = ''` et `blocked_until IS NULL`.
- **Statut** ([`StatusController.php`](../../../api/src/Action/Dashboard/StatusController.php), [`HealthReport.php`](../../../api/src/Dashboard/HealthReport.php), [`LatencyChart.php`](../../../api/src/Dashboard/LatencyChart.php), [`status.php`](../../../api/templates/status.php), [`HealthRepository.php`](../../../api/src/Persistence/HealthRepository.php)) :
  - **un seul rapport pour tous les pings**, quels que soient `source_ip` et `label`. Deux relais qui pinguent ensemble se masquent l'un l'autre ;
  - fenêtre de 24 h alignée sur des créneaux de 5 min (288). On lit les pings depuis le début de la fenêtre, plus le dernier ping d'avant (`lastBefore`) ;
  - état `connected` (dernier ping ≤ 90 s), `disconnected`, `unknown` (aucun ping en 48 h) ;
  - créneaux `up`, `down`, `none` (avant le premier ping), `current`. Disponibilité = `up / (up + down)`, arrondie à 0,1, « depuis le premier ping, le … » si `monitoredSince` ;
  - coupures : écarts de plus de 90 s, la plus récente d'abord, « en cours » ; médiane et maximum de latence ; formats `duration` (« 45 s », « 3 min 20 s », « 2 h 05 min », « 1 j 3 h ») et `ms` (« 85 ms », « 1,2 s ») ;
  - textes : « Connecté » (« dernier ping il y a … »), « Déconnecté depuis … » (« dernier ping le … »), « Aucun ping reçu » ;
  - « instance « label » » ; « Dernière latence », « Latence sur 24 h », « Disponibilité », « Mails en attente », « Mails refusés », « Pings reçus » ;
  - « Aucune coupure sur les dernières 24 heures. », « N coupure(s) de plus de 90 secondes sans ping, X au total sur 24 heures. » ;
  - textes qui citent Mailpit ou le relais PHP : « inconnu (Mailpit injoignable) », conseil `journalctl -u mailpit-relay` et `RELAY_HEARTBEAT_INTERVAL`, « (liste : `bin/status.php` du relais) » ;
  - SVG 960 × 240, `<title id="latency-title">` et `<desc id="latency-desc">` (ids fixes), graduations toutes les 3 h, légende ;
  - échelle des latences `HealthReport::scale()` : 1, 2 ou 5 × 10ⁿ ms juste au-dessus du plus grand maximum des créneaux, 100 ms au moins ; classes SVG `grid`, `axis`, `down`, `peak`, `bar`, `unknown`, `baseline` ;
  - `<meta http-equiv="refresh" content="60; url=/v1/app/status?auto=1">` sur cette page seulement.
- **Tests** :
  - [`MembersTest`](../../../api/tests/Http/MembersTest.php) : `testSignUpWaitsForAnAdministrator`, `testAdministratorResetsThePasswordOfAMemberOrAnAdministrator`, `testAdministratorManagesRolesAndAccounts` ;
  - [`DashboardTest`](../../../api/tests/Http/DashboardTest.php) : `testStatusPage` ;
  - [`HealthReportTest`](../../../api/tests/Unit/Dashboard/HealthReportTest.php) (11), [`LatencyChartTest`](../../../api/tests/Unit/Dashboard/LatencyChartTest.php) (3), [`HealthRepositoryTest`](../../../api/tests/Integration/HealthRepositoryTest.php) (partie `lastBefore` de `testLastBeforeAndPurge`), [`UserRepositoryTest`](../../../api/tests/Integration/UserRepositoryTest.php) (part comptes : `testApproveOnlyPendingAccounts`, `testAllListsPendingAccountsFirstWithoutPasswords`, `testSetRole`, `testDeleteLeavesItsOrganizations`, `testDeleteRemovesItsTokensEvenWithoutTheForeignKey` ; le reste en [5.4](005-04-connexion-inscription-et-mots-de-passe.md)).

## Travail à réaliser

1. **Contexte `Amnesic.Accounts`** :
   - `list_all/0` : `ORDER BY status = 'pending' DESC, CASE WHEN status = 'pending' THEN created_at END, username`, avec le nombre d'organisations ;
   - `approve/1` : `UPDATE … SET status = 'active', approved_at = $now WHERE id = $1 AND status = 'pending'`. Zéro ligne → `:not_pending` ;
   - `set_role/2` (`Ecto.Multi`) : mise à jour puis `Amnesic.Tokens.delete_where_creator_lost_access/1` ([4.6](004-06-jetons-et-portee.md)) ;
   - `reset_password/1` (`Ecto.Multi`) :
     - mot de passe tiré par le générateur de `create-admin` ([3.7](003-07-commandes-de-release.md)), haché par `Amnesic.Accounts.Password.hash/1` ;
     - `must_change_password = true` ;
     - suppression de **toutes** les `dashboard_sessions` du compte ([D22](001-01-decisions-architecture.md)) ;
   - `delete/1` (`Ecto.Multi`) : suppression explicite des jetons du compte, puis du compte. Sessions, adhésions et abonnements partent en cascade.
2. **Bannissements** :
   - la fonction métier `unban/1` de [3.7](003-07-commandes-de-release.md) est rangée dans `Amnesic.Accounts.LoginThrottle` ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) ; `amnesic-api unban` et le Dashboard l'appellent tous deux ;
   - `list_bans/0` : lignes `username = ''` et `blocked_until IS NULL`, les plus récentes d'abord ;
   - route `POST /v1/app/users/unban`, champ `ip_key`. Sans `{id}`, elle n'entre pas en conflit avec `/users/:id/…`.
   - Textes de [3.7](003-07-commandes-de-release.md) : « Adresse 203.0.113.10 débannie. » (succès), « Aucun bannissement pour 203.0.113.10. » (erreur). Valeur vide ou de plus de 45 caractères : « Aucun bannissement pour … ». Journal `[users] adresse 203.0.113.10 débannie par « u »`. Un blocage temporaire n'est jamais levé ici. `303` vers `/v1/app/users`.
3. **Contrôleur `AmnesicWeb.Dashboard.UserController`** : `index`, `show`, `approve`, `delete`, `change_role`, `reset_password`, `unban`, derrière `:require_admin` ([5.3](005-03-droits-et-perimetre.md)).
   - Les contrôles se font dans l'ordre V1 : rôle connu, puis soi-même, puis inchangé.
   - Le mot de passe provisoire va dans `dashboard_sessions.one_time` (`{"kind": "provisional_password", "user_id": id, "password": …}`) de la session de l'administrateur.
   - `show` le prend (type `provisional_password` seulement) et l'affiche si `user_id` correspond ([5.2](005-02-sessions-csrf-et-flash.md), même règle que [5.8](005-08-jetons-de-liste.md)).
   - Les requêtes qui lisent ou écrivent `one_time` passent `log: false`.
4. **Gabarits** `users/index` et `users/show`, repris de la V1 :
   - nouvelle section « Adresses bannies » à la fin de `index` : tableau Adresse (`<code>`), Bannie le, bouton « Lever le bannissement ». Confirmation « Lever le bannissement de 203.0.113.10 ? Elle pourra de nouveau tenter de se connecter. » Sans ligne : `card empty` « Aucune adresse bannie. » ;
   - « Inscrit depuis » : `— (compte créé avec amnesic-api create-admin)` ([3.7](003-07-commandes-de-release.md)) ;
   - carte du mot de passe provisoire avec le composant `<.copy_field>` de [5.8](005-08-jetons-de-liste.md).
5. **Lecture des pings** (`Amnesic.Health`) :
   - `Amnesic.Health.since/1` de [4.5](004-05-ping-de-sante.md), depuis le début de la fenêtre ;
   - `last_before_by_relay/1` : `SELECT DISTINCT ON (coalesce(label, source_ip)) … WHERE received_at < $from ORDER BY coalesce(label, source_ip), received_at DESC` (les expressions de `DISTINCT ON` doivent ouvrir l'`ORDER BY`) ;
   - clé de relais = `label` s'il est présent, sinon `source_ip`. `label` vient de `Mailpit-Label` ou de `Relay-Label` ([D18](001-01-decisions-architecture.md), [4.5](004-05-ping-de-sante.md)) ;
   - les colonnes facultatives `postfix_pending`, `oldest_pending_s` et `queue_free_bytes` (nom proposé, le même qu'en [4.5](004-05-ping-de-sante.md) et [7.9](007-09-ping-de-sante.md)) sont lues telles que 4.5 les stocke. Seul le relais Elixir les envoie.
6. **`Amnesic.Health.Report`** : module pur, port de `HealthReport`. Mêmes constantes (86 400, 300, 288, 90), mêmes arrondis, `now` passé en argument (`Amnesic.Clock`). On construit un rapport par clé de relais. Sans aucun ping en 48 h, un seul rapport `unknown`, comme en V1.
7. **`Amnesic.Health.Chart`** : port pur de `LatencyChart`. Il sort de l'iodata sûre (libellés échappés) avec des ids **uniques par relais** (`latency-title-1`, `latency-desc-1`…), référencés par `aria-labelledby` et `aria-describedby`. Mêmes classes CSS : `dashboard.css` ne change pas.
8. **Contrôleur et gabarit `status`** :
   - `meta_refresh` de [5.1](005-01-gabarit-design-system-et-securite.md) avec `?auto=1` ;
   - texte d'en-tête « Chaque relais envoie un ping à l'API toutes les 30 secondes… » ;
   - une `section` par relais, déconnectés d'abord, puis par clé (ordre octet). Titre `<h2>` « Relais « label » », ou « Relais sans libellé (203.0.113.10) ». Dans chaque section : état, statistiques, graphe et coupures de la V1 ;
   - lignes nouvelles, seulement si la valeur n'est pas `null` (jamais pour le relais PHP) :
     - « File Postfix » (`postfix_pending`) ;
     - « Plus ancien en attente » (`oldest_pending_s` en `duration`, `badge down` au-delà de 900 s, seuil de [8.8](008-08-supervision-de-la-file.md)) ;
     - « Place libre de la file » (`queue_free_bytes`, par `AmnesicWeb.Format.bytes/1`) : place restante sous le plafond de la file du relais en PostgreSQL ([7.3](007-03-file-d-attente-postgresql.md)) ;
   - textes neutres (relus et figés en [9.6](009-06-documentation-de-la-reception.md)) :

     | V1 | V2 |
     |---|---|
     | « inconnu (Mailpit injoignable) » | « inconnu (compteurs du relais indisponibles) » |
     | « (`journalctl -u mailpit-relay`) » | « (journal du service du relais : `journalctl -u mailpit-relay<s>` pour le relais PHP, `journalctl -u amnesic-relay<s>` pour le relais Elixir) » |
     | « (liste : `bin/status.php` du relais) » | « (liste : `bin/status.php` pour le relais PHP, `amnesic-relay status` pour le relais Elixir, [7.8](007-08-refus-archive-et-commandes.md)) » |
     | « Le relais envoie… » | « Chaque relais envoie… » |

     Les noms d'unités sont tirés de la configuration, jamais écrits en dur : `<s>` est le suffixe d'instance de `API_UNIT_NAME` ([3.1](003-01-projet-configuration-et-journal.md)), ce qui suit `amnesic-api`. Il est vide en production et vaut `-preprod` en préproduction, d'où `mailpit-relay-preprod` ([2.6](002-06-preproduction-sur-la-machine.md)) et `amnesic-relay-preprod` ([7.1](007-01-application-configuration-et-deploiement.md)). Si `API_UNIT_NAME` ne commence pas par `amnesic-api`, le suffixe est vide. En préproduction, la commande d'état est précédée de `AMNESIC_RELAY_INSTANCE=preprod` ([7.1](007-01-application-configuration-et-deploiement.md)). Une fois le relais PHP retiré ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)), 9.6 enlève de ces textes ce qui le nomme.

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Routes, textes, confirmations, ordres de contrôle et journaux des comptes | Identiques | — |
| Réinitialisation : sessions fermées à leur requête suivante (empreinte changée) | Lignes `dashboard_sessions` supprimées tout de suite | — ([D22](001-01-decisions-architecture.md)) |
| Rôle → membre : purge des jetons dans la même transaction | Identique | — |
| Débannir en SQL ou en ligne de commande | Aussi par la page Utilisateurs | EC-26 (ajout) |
| « compte créé avec bin/create-admin.php » | « … avec amnesic-api create-admin » | EC-26 (texte, [3.7](003-07-commandes-de-release.md)) |
| Un seul rapport pour tous les pings | Un rapport par relais (libellé, sinon IP) ; identique avec un seul relais | EC-27 |
| Constantes 24 h / 5 min / 90 s / 48 h, formats, SVG | Identiques ; ids SVG suffixés | EC-27 (ids) |
| Textes citant Mailpit ou le relais PHP | Textes neutres | EC-26 ([D18](001-01-decisions-architecture.md)) |
| Rechargement 60 s avec `?auto=1`, sans prolonger la session | Identique | — |

## Tests

- **HTTP portés** :
  - `testSignUpWaitsForAnAdministrator` (avec [5.4](005-04-connexion-inscription-et-mots-de-passe.md)), `testAdministratorResetsThePasswordOfAMemberOrAnAdministrator`, `testAdministratorManagesRolesAndAccounts` ;
  - `testStatusPage` avec un seul relais (`mailpit-<prod>` échappé, « 85 ms », compteurs, CSP sans script en ligne). Les blancs sont normalisés : les assertions V1 dépendent de l'indentation PHP ;
  - `testStatusAutoRefreshDoesNotExtendTheSession`, version de la page Statut ([5.2](005-02-sessions-csrf-et-flash.md) l'écrit sur l'Accueil) : `/v1/app/status?auto=1` répond `200` sans toucher `dashboard_sessions.last_seen_at`, une visite sans `auto` le met à jour (horloge avancée de plus d'une minute, [5.2](005-02-sessions-csrf-et-flash.md)), et après 12 h d'inactivité `?auto=1` reçoit `303` vers `/v1/app/signin`, qui affiche « Session expirée : reconnectez-vous. ».
- **Unitaires portés** : les 11 cas de `HealthReportTest` et les 3 de `LatencyChartTest`, sur `Report` et `Chart`, horloge fixe.
- **Contexte** : partie `lastBefore` de `testLastBeforeAndPurge` (`HealthRepositoryTest`), sur `last_before_by_relay/1` ; `since/1` est porté en [4.5](004-05-ping-de-sante.md) (`testRecordAndRead`), la purge en [3.6](003-06-retention-et-maintenance.md). Les 5 cas « comptes » de `UserRepositoryTest` sont aussi portés (liste sans hachés, validation, rôle, suppression avec ses jetons).
- **Nouveaux** :
  - deux relais, `relais-php` à jour et `relais-elixir` muet depuis 2 min → deux sections, « Connecté » et « Déconnecté depuis 2 min », la déconnectée en premier ;
  - ping sans libellé → section « Relais sans libellé (IP) » ; ids SVG distincts dans la page ;
  - champs facultatifs `null` (relais PHP) → lignes absentes ; `oldest_pending_s = 1260` → « 21 min », badge ; `queue_free_bytes` formaté par `bytes/1` ; aucun « Mailpit » dans la page ;
  - `API_UNIT_NAME=amnesic-api-preprod` → `journalctl -u amnesic-relay-preprod` et `mailpit-relay-preprod` ; défaut → `amnesic-relay` et `mailpit-relay` ;
  - réinitialisation → plus aucune ligne `dashboard_sessions` pour ce compte. Le mot de passe provisoire n'est ni dans le cookie ni dans le journal. Il n'est pas consommé par une page de liste ;
  - bannissement inséré par une aide de test (`test/support/`, [3.4](003-04-schema-postgresql.md)) → section, bouton, flash, ligne supprimée ; blocage temporaire du même `ip_key` gardé ; `ip_key` inconnu → flash d'erreur ; membre → `403` ;
  - `testATokenFollowsItsCreator` ([5.8](005-08-jetons-de-liste.md)) vert pour ses deux derniers temps (rôle d'instance, suppression).

## Critères d'acceptation

- [ ] Tests portés et nouveaux verts ; textes V1 identiques, sauf ceux du tableau des textes neutres.
- [ ] En préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)), deux émetteurs de pings sous deux libellés : le relais PHP de préproduction, et le relais Elixir de préproduction ou, s'il n'est pas encore déployé, un script de ping muni d'un jeton du relais de préproduction ([D23](001-01-decisions-architecture.md)). Arrêter l'un le fait passer « Déconnecté » en moins de 2 min, l'autre reste « Connecté ».
- [ ] Une adresse bannie est levée depuis la page Utilisateurs, et peut de nouveau se connecter.
- [ ] Écarts EC-26 et EC-27 à jour au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Points d'attention

- **Clé de relais.** Renommer `RELAY_LABEL` coupe la série : l'ancien libellé reste « Déconnecté » jusqu'à la purge des pings de plus de 48 h ([3.6](003-06-retention-et-maintenance.md)). Deux relais sans libellé derrière la même IP se confondent. Regrouper par jeton du relais ([D23](001-01-decisions-architecture.md)) est écarté : `health_pings` ne stocke pas le libellé du jeton ([4.5](004-05-ping-de-sante.md)). La clé reste `coalesce(label, source_ip)`.
- **Relais attendu jamais vu.** Un relais configuré qui n'a jamais pingué n'apparaît pas. Le registre `relay_tokens` de [3.4](003-04-schema-postgresql.md) permettrait de l'afficher « Aucun ping reçu » : amélioration possible, hors contrat, notée dans la liste de [5.1](005-01-gabarit-design-system-et-securite.md) pour le jalon 11.
- **Latences non comparables.** Le relais PHP mesure avec curl, le relais Elixir avec Finch et une connexion réutilisée ([7.9](007-09-ping-de-sante.md)). Leurs médianes ne se comparent pas d'un relais à l'autre.
- **Sens de « Mails en attente ».** Pour le relais Elixir, il compte sa file en PostgreSQL plus la file de Postfix ([7.9](007-09-ping-de-sante.md), EC-23). Pour le relais PHP, il compte les mails de Mailpit à relayer : aucune file de Postfix n'existe devant Mailpit. Pendant la vidange de [9.4](009-04-observation-et-vidange.md), les deux sections se lisent donc séparément. La documentation de la réception le précise ([9.6](009-06-documentation-de-la-reception.md)).
- **Format des octets.** `bytes/1` s'arrête au Mo en V1 : « 51 200,0 Mo » pour 50 Go. Une unité Go éventuelle est à aligner avec [5.1](005-01-gabarit-design-system-et-securite.md) sans changer les seuils V1.
- **Tri des identifiants.** L'ordre ICU de `ci_ai` peut différer de `utf8mb4_0900_ai_ci` (à vérifier) : les tests comparent des identifiants ASCII.
- **Dernier administrateur.** On ne peut ni se supprimer ni se rétrograder, donc un administrateur reste toujours. Deux administrateurs peuvent toutefois se rétrograder l'un l'autre en même temps. Comme en V1, `amnesic-api create-admin` répare.
