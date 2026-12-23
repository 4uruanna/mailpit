# Étape 3.7 — Commandes de release

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.6 — Rétention et maintenance](003-06-retention-et-maintenance.md) ; [2.4](002-04-serveur-postgresql.md) pour le test des rôles réels et [3.9](003-09-release-proxy-tls-et-preproduction.md) pour les essais en préproduction · **Taille** : M

## Objectif

La release `amnesic` fournit les gestes d'exploitation que la V1 confiait à des scripts PHP ou à du SQL collé dans phpMyAdmin : `migrate`, `create-admin`, `cleanup`, `unban` et `unblock`. Sur la machine, on les lance par une seule commande, `amnesic-api <commande>`. Chacune écrit son résultat en français, sort avec un code non nul en cas d'échec et n'affiche aucun secret, sauf le mot de passe provisoire, une seule fois. Les textes V1 qui renvoient à `bin/create-admin.php` ou à une requête SQL sont réécrits.

## Existant V1

- **Schéma** : [`schema.sql`](../../../api/sql/schema.sql) puis les fichiers de [`api/sql/migrations/`](../../../api/sql/migrations/), importés à la main dans phpMyAdmin ([README](../../../api/README.md#2-créer-les-tables)). Aucune table ne dit quelles migrations sont passées.
- **[`bin/create-admin.php`](../../../api/bin/create-admin.php)** ([README, étape 2 bis](../../../api/README.md#2-bis-créer-un-administrateur-du-dashboard)) :
  - il demande l'identifiant, ramené à `mb_strtolower(trim(…))`, de 1 à 255 caractères sans espace : sinon « Identifiant invalide (1 à 255 caractères, sans espace). » ;
  - il demande un mot de passe de 12 caractères au moins, sinon « Mot de passe trop court : 12 caractères minimum. » ;
  - le mot de passe fait 72 octets au plus et n'a aucun caractère de contrôle, sinon « Mot de passe invalide : 72 octets maximum, sans caractère de contrôle. » ;
  - la confirmation doit être identique, sinon « Les deux mots de passe sont différents. » ;
  - il affiche une requête `INSERT INTO mailpit_users … VALUES (…, 'admin', 'active', NOW(6)) AS new ON DUPLICATE KEY UPDATE password = new.password, role = new.role, status = new.status, must_change_password = 0, approved_at = COALESCE(…)`, à coller dans phpMyAdmin. Un identifiant existant est donc promu et son mot de passe remplacé ;
  - c'est aussi le recours si le dernier administrateur perd son mot de passe.
- **[`bin/cleanup.php`](../../../api/bin/cleanup.php)** (`Maintenance::run()`, verrou bloquant, [3.6](003-06-retention-et-maintenance.md)) :
  - sortie `Nettoyage terminé :`, puis des lignes `  <libellé> : <valeur>` dont les libellés sont alignés sur le plus long : `Mails de plus de %d jours supprimés` (ou `Mails trop anciens : désactivé (max_age_days = 0)`), `Mails au-delà des %d plus récents` (ou `Mails au-delà de max_messages : désactivé (max_messages = 0)`), `Fichiers temporaires effacés`, `Dossiers sans mail en base effacés`, `Fichiers sans pièce en base effacés` ;
  - erreurs sur stderr, code 1 : `Nettoyage impossible : …` et `%d fichiers ou dossiers n'ont pas pu être effacés : détail dans %s.` ;
  - `404` s'il est appelé depuis le web.
- **Bannissements et blocages** ([README](../../../api/README.md#connexion--blocage-et-bannissement)) :
  - débannir se fait en SQL, `DELETE FROM mailpit_login_blocks WHERE ip_key = '…';`, et la requête exacte est écrite au moment du bannissement : `[signin] adresse %s bannie (%d échecs en %d heures) ; pour la débannir : DELETE FROM mailpit_login_blocks WHERE ip_key = '%s';` ([`LoginThrottle.php`](../../../api/src/Auth/LoginThrottle.php)) ;
  - débloquer un identifiant : `DELETE FROM mailpit_login_blocks WHERE username = 'identifiant';` ([Dépannage](../../../api/README.md#dépannage)).
- **Textes qui citent ces gestes** :
  - message `NO_ADMIN` de [`SignInController.php`](../../../api/src/Action/Dashboard/SignInController.php) : « Aucun administrateur n'existe encore : créez le premier compte avec « php bin/create-admin.php » (README de l'API, étape 2 bis). Les identifiants de l'interface de Mailpit ne fonctionnent pas ici. » ;
  - raisons du journal `[signin]` : `aucun administrateur actif dans mailpit_users, créez-en un (php bin/create-admin.php)` et `… recréez-le (php bin/create-admin.php)` ;
  - [`templates/user.php`](../../../api/templates/user.php) : « (compte créé avec bin/create-admin.php) », affiché quand `signup_ip` est nul ([`schema.sql`](../../../api/sql/schema.sql)).
- **Hachage** : `password_hash(…, PASSWORD_DEFAULT)`, soit bcrypt `$2y$` de coût 12 avec PHP 8.4 et plus.

## Travail à réaliser

1. **Module `Amnesic.Release`** (`lib/amnesic/release.ex`, partant du gabarit de `mix phx.gen.release`, à vérifier sur Phoenix 1.8) :
   - `migrate/0` : `Ecto.Migrator.with_repo(Amnesic.Repo, &Ecto.Migrator.run(&1, :up, all: true))`, avec la ligne `[release] migrations appliquées : <versions>` ou `[release] aucune migration en attente` ;
   - `rollback/1` (version cible), réservé à la préproduction et aux répétitions. En production, le retour arrière ne défait pas les migrations ([3.10](003-10-deploiement-et-instance-de-production.md)) ;
   - `create_admin/1`, `cleanup/0`, `unban/1` et `unblock/1`, décrites ci-dessous.

   Les fonctions rendent `:ok` ou `{:error, message}`. Seuls les points d'entrée `*_cli` lisent les arguments, écrivent la sortie et fixent le code de sortie.
2. **Contrôle au démarrage** : si une migration connue de la release n'est pas appliquée, l'application écrit `[release] migrations en attente : lancez « amnesic-api migrate »` et refuse de démarrer. Une base en avance sur la release, après un retour arrière, est acceptée. Le contrôle appelle `Ecto.Migrator.migrations(Amnesic.Repo, [chemin], skip_table_creation: true)` : sans cette option, Ecto joue d'abord un `CREATE TABLE IF NOT EXISTS schema_migrations`, refusé au rôle `*_app`, qui n'a pas `CREATE` ([2.4](002-04-serveur-postgresql.md)), même si la table existe. Une table `schema_migrations` absente compte comme « migrations en attente ».
3. **`create-admin <identifiant>`** (`eval`) :
   - il normalise et valide l'identifiant avec le texte V1 ([3.3](003-03-objets-valeur-et-parseurs.md)) ;
   - il cherche le compte par égalité `ci_ai` ([D6](001-01-decisions-architecture.md)), ou par `name_key` si l'essai E6 de [001-02](001-02-essais-de-faisabilite.md) retient l'alternative ([3.3](003-03-objets-valeur-et-parseurs.md)) : `Alice` ou `alicé` désignent alors le compte `alice` existant, dont le nom réel est affiché ;
   - il génère un mot de passe provisoire de 20 caractères dans l'alphabet `abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789`, par `:crypto.strong_rand_bytes/1` avec tirage sans biais. Il est donc conforme à la politique (12 caractères au moins, 72 octets au plus) ;
   - il hache avec `Amnesic.Accounts.Password.hash/1`, module créé ici et repris par [005-04](005-04-connexion-inscription-et-mots-de-passe.md) : bcrypt `$2b$`, coût 12 comme la V1 ;
   - dans une transaction, il crée ou promeut le compte : `role = admin`, `status = active`, `must_change_password = true`, `approved_at` gardé s'il existe. À la création, `signup_ip` reste nul : c'est ce qui fait afficher « (compte créé avec amnesic-api create-admin) » en [005-11](005-11-utilisateurs-et-bannissements.md). Il supprime toutes les `dashboard_sessions` du compte ([D22](001-01-decisions-architecture.md)) ;
   - il affiche « Super administrateur « alice » créé. » ou « Compte « alice » promu super administrateur. », puis « Mot de passe provisoire (affiché une seule fois) : … » et « À changer à la première connexion. » ;
   - il écrit `[release] super administrateur « alice » créé` (ou `promu`) sur stderr, sans le mot de passe. Le script hôte recopie cette ligne dans journald (point 7).
4. **`cleanup`** (`rpc`, dans le nœud qui tourne) :
   - il appelle `Amnesic.Maintenance.run(max_batches: :infinity)` sous `Lock.with_lock/1` ([3.6](003-06-retention-et-maintenance.md)), donc il attend la fin d'un passage automatique ;
   - il garde les deux lignes V1 sur les mails, avec les mêmes libellés et le même alignement. Les mentions `max_age_days = 0` et `max_messages = 0` deviennent `API_MAX_AGE_DAYS = 0` et `API_MAX_MESSAGES = 0` ;
   - les trois lignes V1 sur les fichiers disparaissent : l'API n'a plus de fichiers ([3.5](003-05-pieces-jointes-en-postgresql.md)) ;
   - il ajoute quatre lignes : `Pings de plus de 48 heures supprimés`, `Tentatives de connexion de plus de 24 heures supprimées`, `Blocages expirés supprimés`, `Sessions expirées supprimées`. La sortie compte donc six lignes, alignées sur le plus long libellé ;
   - erreur : `Nettoyage impossible : …` sur stderr, code de sortie non nul ; le détail est dans `journalctl -u <unité>`, où l'unité est `API_UNIT_NAME` ([3.1](003-01-projet-configuration-et-journal.md)) : `amnesic-api` ou `amnesic-api-preprod`. La ligne V1 « fichiers ou dossiers n'ont pas pu être effacés » n'a plus d'objet ;
   - il n'appelle jamais `System.halt/1`, qui arrêterait l'API. L'échec est signalé en levant une erreur dans l'expression `rpc`. Le code de sortie et le renvoi de la sortie vers le terminal restent à prouver (à vérifier). Si `rpc` ne les donne pas, repli sur `eval`, qui prend le même verrou en base dans une VM à part.
5. **`unban <adresse>`** (`eval`) :
   - il calcule `ip_key` par `Amnesic.Accounts.IpKey.from_ip/1`, portage de `LoginThrottle::ipKey` : IPv4 exacte, IPv4 mappée (`::ffff:a.b.c.d`) ramenée à l'IPv4, IPv6 ramenée à son `/64`, valeur qui n'est pas une IP gardée telle quelle et coupée à 45 points de code (DAT-LOGIN-04). Ce module est créé ici et repris par [005-04](005-04-connexion-inscription-et-mots-de-passe.md). Une valeur `…::/64` déjà calculée est acceptée telle quelle ;
   - il ne supprime que la ligne de bannissement (`blocked_until IS NULL`) ;
   - il affiche « Adresse 203.0.113.10 débannie. », ou « Aucun bannissement pour 203.0.113.10. » avec un code 0 ;
   - il écrit `[release] adresse … débannie` sur stderr, recopiée dans journald comme ci-dessus.
6. **`unblock <identifiant>`** (`eval`) : il supprime les blocages temporaires de cet identifiant pour toutes les adresses, comme la requête V1, normalisé comme à la connexion. Il ne touche jamais un bannissement, et affiche le nombre de blocages levés.
7. **Scripts** :
   - `rel/overlays/bin/migrate`, `create-admin`, `cleanup`, `unban` et `unblock` appellent `bin/amnesic eval` ou `rpc` ;
   - les arguments passent par des variables d'environnement (`AMNESIC_ARG_USERNAME`, `AMNESIC_ARG_ADDRESS`), jamais interpolés dans le code évalué ;
   - sur l'hôte, `/usr/local/bin/amnesic-api`, installé ici sur la machine, lance `podman exec -i amnesic-api /app/bin/<commande>`. Avec `AMNESIC_API_INSTANCE=preprod`, il vise `amnesic-api-preprod`. Ces noms supposent `ContainerName=` dans les Quadlets de [3.9](003-09-release-proxy-tls-et-preproduction.md) : sans cette clé, Quadlet nomme le conteneur `systemd-amnesic-api` ;
   - il recopie dans journald les lignes `[release] …` de stderr (`systemd-cat -t` suivi du nom d'unité de l'instance visée, `amnesic-api` ou `amnesic-api-preprod`) : une `eval` tourne hors du nœud, et son journal n'irait sinon que dans le terminal ;
   - `migrate` est la seule commande qui tourne dans un conteneur à part, avec l'image à déployer et le rôle `*_owner` : la commande `podman run` complète est écrite en [3.10](003-10-deploiement-et-instance-de-production.md) (point 3) ;
   - `amnesic-api` sans argument liste les commandes.
8. **Textes réécrits.** Les nouveaux textes sont fixés ici et posés par les étapes qui portent chaque écran :

   | V1 | V2 | Posé en |
   |---|---|---|
   | « … créez le premier compte avec « php bin/create-admin.php » (README de l'API, étape 2 bis). Les identifiants de l'interface de Mailpit ne fonctionnent pas ici. » | « … avec « amnesic-api create-admin <identifiant> » sur le serveur (README de l'API). » ; la seconde phrase devient neutre ([D18](001-01-decisions-architecture.md)), texte fixé en 005-04 : « Les identifiants d'autres outils ne fonctionnent pas ici. » (EC-19) | [005-04](005-04-connexion-inscription-et-mots-de-passe.md) |
   | Raisons `[signin]` citant `php bin/create-admin.php` et `mailpit_users` | `amnesic-api create-admin` et `users` | [005-04](005-04-connexion-inscription-et-mots-de-passe.md) |
   | `… pour la débannir : DELETE FROM mailpit_login_blocks WHERE ip_key = '%s';` | `… pour la débannir : amnesic-api unban %s` | [005-04](005-04-connexion-inscription-et-mots-de-passe.md) |
   | « (compte créé avec bin/create-admin.php) » | « (compte créé avec amnesic-api create-admin) » | [005-11](005-11-utilisateurs-et-bannissements.md) |
   | README : `php bin/cleanup.php`, `DELETE FROM …` | Commandes ci-dessus | [006-06](006-06-documentation-de-l-api-phoenix.md) |

## Comportements à préserver

| V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Créer ou promouvoir un super administrateur, même identifiant normalisé, mêmes refus | Identique | — |
| Mot de passe choisi, haché, requête SQL à coller, `must_change_password = 0` | Écriture directe en base, mot de passe provisoire généré, `must_change_password = true`, sessions du compte fermées | Exploitation (README) |
| `cleanup` complet, verrou bloquant, sortie alignée, code 1 si échec | Identique pour les mails ; lignes des fichiers retirées, quatre lignes de purge ajoutées ; détail dans journald | Exploitation (README) : texte |
| Débannir ou débloquer en SQL | `unban`, `unblock` ; bannissement et blocage gardent leur sens | Exploitation (README) |
| Schéma importé à la main | `migrate` avant chaque démarrage, et refus de démarrer si une migration manque | Exploitation (README) |
| Jamais depuis le web (`404`) | Commandes hors de tout routeur Phoenix | — |

## Tests

Les tests tournent en CI sur une base réelle. Les fonctions sont appelées directement et les scripts sur la release construite (job `v2-images`, [001-06](001-06-socle-elixir-et-ci.md)) :
- `create_admin` : refus V1 (vide, espace, 256 caractères) ; création avec `signup_ip` nul, puis promotion d'un membre `pending` ; `Alicé` promeut `alice` ; le haché est en `$2b$` de coût 12 ; le haché vérifie le mot de passe affiché ; `must_change_password` est vrai ; les sessions du compte sont supprimées ; le mot de passe n'est ni dans le journal capturé ni dans `users` en clair.
- Mot de passe provisoire : sur 10 000 tirages, longueur 20, alphabet respecté, aucun doublon.
- `cleanup` : sortie comparée au texte attendu, alignement compris ; une limite à 0 donne la ligne « désactivé » ; un échec injecté (base coupée) donne `Nettoyage impossible : …` et un code non nul ; lancé pendant un passage automatique, il l'attend puis passe.
- `unban` : IPv4, IPv4 mappée, IPv6 ramenée à son `/64`, préfixe déjà calculé, valeur qui n'est pas une IP, adresse inconnue ; un blocage temporaire est gardé. `IpKey.from_ip/1` rejoue les 8 cas de [`LoginThrottleIpKeyTest`](../../../api/tests/Unit/Auth/LoginThrottleIpKeyTest.php).
- `unblock` : lève les blocages de l'identifiant sur deux adresses et laisse un bannissement.
- `migrate` sur une base vide, puis une seconde fois sans rien faire. Une release avec une migration de plus refuse de démarrer tant que `migrate` n'est pas passé.
- **Rôles réels** (job `v2-images`) : base, rôles `*_owner` et `*_app` et rôle `postfix` créés par `init-db amnesic` de [2.4](002-04-serveur-postgresql.md), comme en production. La release démarrée avec le rôle `*_app` sur la base neuve, sans `schema_migrations`, s'arrête sur `[release] migrations en attente`, jamais sur une erreur de droits ; `bin/migrate` passe avec le rôle `*_owner` ; la release démarre ensuite avec le rôle `*_app`.
- Scripts : `bin/create-admin` reçoit un identifiant qui contient `"); System.halt(` : il est refusé comme identifiant invalide et aucun code n'est exécuté.

## Critères d'acceptation

- [ ] En préproduction, `amnesic-api migrate` migre `amnesic_preprod` pour la première fois, puis `amnesic-api create-admin` crée le premier super administrateur. Le mot de passe s'affiche une fois et n'apparaît pas dans `journalctl -u amnesic-api-preprod`.
- [ ] `amnesic-api cleanup` en préproduction affiche les six lignes et sort avec 0. L'API reste joignable pendant et après.
- [ ] En préproduction, `amnesic-api unban 203.0.113.10` lève un bannissement inséré par `psql` : la page de connexion n'arrive qu'en [005-04](005-04-connexion-inscription-et-mots-de-passe.md) et la tâche `mix contract.seed` qu'en [004-01](004-01-authentification-du-relais.md).
- [ ] `grep -rn "create-admin.php\|mailpit_login_blocks" v2/api/lib` ne trouve rien.
- [ ] Le texte SIGNIN-NOADMIN est l'entrée EC-19 du registre de [001-03](001-03-specification-du-contrat-v1.md) ; les autres textes du tableau sont posés par les étapes de la colonne « Posé en » et listés dans le README de `v2/api`.

## Points d'attention

- `rpc` exige la distribution Erlang, limitée à la boucle locale, et un `RELEASE_COOKIE` secret, jamais celui de l'image ([3.9](003-09-release-proxy-tls-et-preproduction.md)). `eval` démarre une seconde VM dans le conteneur : il faut assez de mémoire, y compris sous la borne de mémoire de la préproduction.
- `eval` doit lire `runtime.exs` pour trouver `DATABASE_URL` (à vérifier). La validation de [3.1](003-01-projet-configuration-et-journal.md) s'applique donc aussi aux commandes.
- La sortie de `podman exec` ne doit pas partir dans journald : c'est pourquoi `create-admin` passe par `exec` et non par un `podman run` journalisé (à vérifier).
- Le changement de mot de passe à la première connexion est servi par [005-04](005-04-connexion-inscription-et-mots-de-passe.md). Avant le jalon 5, le compte existe mais aucune page ne l'utilise.
- Les jetons du relais sont dans `API_RELAY_TOKENS` ([3.1](003-01-projet-configuration-et-journal.md), [D23](001-01-decisions-architecture.md)) : aucune commande ne les gère.
- Les autres requêtes SQL du README ([Requêtes utiles](../../../api/README.md#requêtes-utiles)) sont réécrites pour PostgreSQL en [006-06](006-06-documentation-de-l-api-phoenix.md) et [010-02](010-02-readme-et-documentation-de-reference.md), sans commande dédiée.
