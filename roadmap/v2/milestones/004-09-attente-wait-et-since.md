# Étape 4.9 — Attente `wait` et `since`

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.8 — Routes développeurs](004-08-routes-developpeurs.md), [4.3 — Enregistrement idempotent](004-03-enregistrement-idempotent.md), [4.4 — Réception des pièces](004-04-reception-des-pieces.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), essai E7 de [1.2](001-02-essais-de-faisabilite.md) · **Taille** : L

## Objectif

`GET /v1/messages` reçoit ses deux derniers paramètres :
- `since` : ne garde que les mails reçus strictement après la date donnée, à la milliseconde ;
- `wait` : garde la requête ouverte de 1 à 60 s jusqu'à ce qu'un mail **complet** corresponde aux filtres. La réponse donne `waited_ms`.

L'attente suit [D14](001-01-decisions-architecture.md) :
- abonnement PubSub avant la première vérification ;
- relecture à chaque notification utile, et revérification de secours toutes les 5 s ;
- aucune connexion Ecto tenue pendant l'attente.

Le temps et les notifications passent par une horloge injectable, comme `WaitClock` en V1 : les tests restent déterministes. Le contrat d'arrêt propre de [3.9](003-09-release-proxy-tls-et-preproduction.md) est implémenté ici. Après cette étape, plus aucune route ne répond `501`.

## Existant V1

- **Attente** (`waitForMessage()` de [`ListMessagesAction.php`](../../../api/src/Action/Api/ListMessagesAction.php), WAIT-01 à WAIT-08) :
  - `wait` est un entier de 1 à 60. Il est validé avant toute pause : une erreur, `400` ou `403`, part tout de suite ;
  - la boucle fait `exists()` (`SELECT 1 … LIMIT 1` hors transaction, sur la même connexion MySQL), puis une pause de `min(1 s, temps restant)`. La dernière vérification tombe à l'échéance ;
  - elle s'arrête quand un mail complet correspond, à l'échéance, ou quand `clientGone()` le signale (rarement en PHP). Une seule requête de liste suit ;
  - avec `wait`, `total` et `messages` ne comptent que les mails complets (LIST-11) ;
  - `waited_ms` est arrondi et ≥ 0. Il vaut `0` si un mail correspondait déjà, ou si le jeton n'a ni adresse ni motif (aucune attente, WAIT-04) ;
  - l'attente porte sur les filtres et pas sur la page (WAIT-08) ;
  - `set_time_limit(wait + 30)` (WAIT-06) est propre à PHP.
- **Horloge** : [`WaitClock.php`](../../../api/src/Http/WaitClock.php) (`now()` monotone, `sleep()`, `clientGone()`), [`SystemWaitClock.php`](../../../api/src/Http/SystemWaitClock.php) et [`FakeWaitClock.php`](../../../api/tests/Support/FakeWaitClock.php). Ce dernier joue des arrivées pendant les pauses.
- **`since`** (`MessageRepository::filter()` dans [`MessageRepository.php`](../../../api/src/Persistence/MessageRepository.php), SINCE-04) : la date est tronquée à la ms, puis augmentée de 1 ms, et la requête garde `created_at >= ?`. Un mail affiché `…:00.123Z` mais stocké `.123456` n'est donc pas « après » `…:00.123Z`. Le SDK enchaîne ainsi `since: message.createdAt` et `checkpoint()` (dernier `created_at`, SDK-16).
- **Tests** :
  - [`WaitForMessageTest.php`](../../../api/tests/Http/WaitForMessageTest.php) (14 tests) ;
  - [`SystemWaitClockTest.php`](../../../api/tests/Unit/Http/SystemWaitClockTest.php) ;
  - dans [`MessageRepositoryTest.php`](../../../api/tests/Integration/MessageRepositoryTest.php) : `testListAndExistsWithSinceAndCompleteOnly`, `testExistsSeesMessagesSavedByAnotherConnection` et le volet `exists` de `testListExistsFindAndDeleteWithPatterns` ;
  - `testTimeLimit` de [`ListMessagesActionTest.php`](../../../api/tests/Unit/Action/Api/ListMessagesActionTest.php), obsolète.
- **Documentation** : [README, « Attendre un mail »](../../../api/README.md#attendre-un-mail--wait-et-since) et [`docs-attendre.php`](../../../api/templates/docs-attendre.php). Les deux annoncent « une vérification par seconde ».

## Travail à réaliser

1. **`since`** dans `Amnesic.Messages.list/2` et dans le nouveau `exists?/2` :
   - la borne vaut `since |> DateTime.truncate(:millisecond) |> DateTime.add(1, :millisecond)`, et la condition est `created_at >= $borne` ;
   - l'option `:complete_only` ajoute `completed_at IS NOT NULL` ;
   - `exists?(mail_scope, opts)` fait `SELECT 1 … LIMIT 1` avec la condition de portée de [4.8](004-08-routes-developpeurs.md). Chaque appel emprunte une connexion du pool et la rend aussitôt ;
   - le bouchon `501` posé en 4.8 pour `since` est retiré.
2. **Sujet PubSub** : `"messages:complete"`, message `{:message_complete, %{id: public_id, recipients: adresses}}`. Ce sont la forme et le sujet fixés en [4.3](004-03-enregistrement-idempotent.md) et diffusés aussi par [4.4](004-04-reception-des-pieces.md), toujours après le commit. Ils sont repris tels quels ici ; un test de contrat entre les trois étapes vérifie la forme.
3. **Horloge** : comportement `Amnesic.Messages.Wait.Clock` à deux fonctions :
   - `now_ms/0`, monotone ;
   - `await(timeout_ms)` → `{:notified, recipients}`, `:shutdown` ou `:timeout`.

   `SystemClock` lit `System.monotonic_time(:millisecond)` et fait un `receive … after timeout_ms`. `Amnesic.Test.FakeWaitClock` tient un temps fictif (Agent) et une liste d'arrivées programmées, comme `FakeWaitClock.php` ; chaque arrivée insère un mail, avec ou sans diffusion. Le contrôleur prend l'horloge dans `conn.private[:wait_clock]` (posée par les tests), sinon `SystemClock`.
4. **`Amnesic.Messages.Wait.run(filtre, since, wait_s, clock)`** → `{:ok, waited_ms}` ou `:shutdown` :
   1. Si `MailScope.empty?(filtre)`, rendre `{:ok, 0}` sans s'abonner (WAIT-04).
   2. `start = clock.now_ms()`, `deadline = start + wait_s * 1000`.
   3. `Phoenix.PubSub.subscribe(Amnesic.PubSub, "messages:complete")`, puis `subscribe(…, "wait:control")`, **avant** la première vérification.
   4. Boucle :
      - `exists?(filtre, since: since, complete_only: true)`. Si un mail correspond, fin ;
      - si `now ≥ deadline`, fin ;
      - sinon `await(min(prochaine_verification, deadline) − now)`, où `prochaine_verification` vaut la dernière vérification + 5 000 ms.
   5. Sur `{:notified, recipients}` :
      - si aucune adresse ne passe `MailScope.allows?(filtre, a)`, on attend encore, sans relire. Le jeton du relais sans filtre relit toujours ;
      - sinon, les autres notifications déjà reçues sont vidées (`receive … after 0`), puis on revérifie. Une rafale donne une seule relecture.
   6. Sur `:timeout` : revérification de secours. Elle rattrape une notification perdue.
   7. En sortie, dans un `after` : `unsubscribe` des deux sujets, puis vidage des messages restants. Avec HTTP/1.1, le même processus Bandit peut servir la requête suivante de la connexion (à vérifier).
   8. Résultat : `waited_ms = max(0, now − start)`, en entier.
5. **Contrôleur** :
   - le bouchon `501` de `wait` est retiré ;
   - `Wait.run/4`, puis **une** liste `list(filtre, limit:, offset:, since:, complete_only: true)` ;
   - la réponse V1 reçoit `waited_ms` entre `page` et `messages`. Sans `wait`, ni attente ni `waited_ms`.
6. **Arrêt propre** (point 10 de [3.9](003-09-release-proxy-tls-et-preproduction.md)) : `AmnesicWeb.WaitDrain`, GenServer placé **après** l'Endpoint dans l'arbre de supervision, s'arrête donc **avant** lui. Il capte la sortie (`trap_exit`). Dans `terminate/2`, il :
   - pose `:persistent_term.put({Amnesic, :draining}, true)` ;
   - diffuse `:shutdown` sur `"wait:control"`.

   Une attente qui reçoit `:shutdown` répond `503 {"message":"503 Service Unavailable"}` avec `Retry-After: 5`, le même corps que nginx. Une requête `wait` qui arrive pendant l'arrêt répond `503` tout de suite. Les requêtes sans `wait` ne changent pas.
7. **Délais** : la durée maximale d'un `wait` et la valeur de `read_timeout` de Bandit viennent du compte rendu d'E7. Cette étape les reprend telles que [3.9](003-09-release-proxy-tls-et-preproduction.md) les pose (points 4 et 10), sans les redéfinir :
   - `thousand_island_options: [read_timeout: …]` prend la valeur d'E7 ;
   - les délais d'arrêt, `shutdown_timeout` (Bandit), `StopTimeout=` (Quadlet) et `TimeoutStopSec=` (systemd), ne sont fixés qu'en 3.9 (point 3). Un `wait` en cours n'y compte pas : il reçoit `503` aussitôt (point 6) ;
   - les délais de nginx sont aussi écrits en 3.9, à la valeur de `proxy_read_timeout` fixée par E7.
8. **Client parti** (WAIT-05) : E7 dit si Bandit prévient le processus d'une connexion fermée. Sinon, l'attente va jusqu'à l'échéance : elle ne coûte qu'un processus et un abonnement, sans connexion à la base. Aucun écart observable.
9. **Registre** de [1.3](001-03-specification-du-contrat-v1.md) : EC-13 (réveil de `wait`) existe déjà. Cette étape met à jour cette entrée, sous le même numéro, sans en créer une autre :
   - V1 : une vérification par seconde ; V2 : réveil dès la notification, et revérification de secours toutes les 5 s ([D14](001-01-decisions-architecture.md)) ;
   - `waited_ms` n'est plus proche d'un multiple de 1 000 ;
   - compatible avec le SDK ;
   - les textes qui promettent « une vérification par seconde » décrivent ce réveil immédiat avec son repli périodique : documentation intégrée ([5.10](005-10-documentation-integree.md)), documentation de l'API ([6.6](006-06-documentation-de-l-api-phoenix.md)) et en-tête de `fake-api.ts` du SDK ([10.3](010-03-sdk-et-utilisateurs.md)). Seule cette promesse du serveur change : le conseil au client (pas plus d'une vérification par seconde, `pollInterval` de 1000 ms du SDK) reste.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `wait` de 1 à 60, validé avant toute pause (WAIT-01) | Identique | — |
| Fin dès qu'un mail **complet** correspond, sinon à l'échéance (WAIT-02) | Identique, réveil par notification | Oui (EC-13, délai de réaction) |
| `waited_ms` arrondi, `0` si un mail correspondait déjà ou si la portée est vide (WAIT-03, WAIT-04) | Identique | — |
| Avec `wait`, `total` et `messages` limités aux mails complets (LIST-11) | Identique | — |
| L'attente porte sur les filtres, pas sur la page (WAIT-08) | Identique | — |
| `since` strictement après, à la ms (SINCE-04) | Identique | — |
| `since` comparé à la réception par Mailpit (SINCE-05) | `created_at` = `Created` du relais | EC-10 au jalon 9 |
| Client parti parfois détecté (WAIT-05) | Selon E7 | Non observable |
| `set_time_limit` (WAIT-06) | Délais de Bandit et de nginx fixés par E7, posés en [3.9](003-09-release-proxy-tls-et-preproduction.md) | Obsolète |
| Attente coupée par l'hébergeur | `503` + `Retry-After: 5` à l'arrêt | Déjà dans [3.9](003-09-release-proxy-tls-et-preproduction.md) |

## Tests

- **Portés de `WaitForMessageTest`** (`ConnCase`, `FakeWaitClock`), avec les mêmes scénarios. Les suites de pauses sont adaptées au repli de 5 s :
  - délai écoulé sans mail : `waited_ms: 3000`, une seule attente de 3 000 ms au lieu de `[1, 1, 1]`. Pour `wait=12` : `[5000, 5000, 2000]` ;
  - mail arrivé à 2 s et diffusé : fin à 2 000 ms ;
  - mail d'une autre adresse : pas de fin, et aucune relecture ;
  - mail incomplet ignoré jusqu'à sa dernière pièce ;
  - mail incomplet absent du résultat avec `wait` seulement ;
  - mail déjà présent : `waited_ms: 0` ;
  - jeton du relais sur n'importe quelle adresse ; périmètre du jeton gardé (`403` sans pause) ;
  - jeton sans adresse : pas d'attente ;
  - `since` strict à la ms ; paramètres invalides sans pause ;
  - nouvelle adresse couverte par un motif ;
  - vraie horloge, `wait=1` : `waited_ms` dans [1000, 1500) ;
  - `testWaitStopsWhenTheClientIsGone` : réécrit selon le résultat d'E7 (fin immédiate, ou fin à l'échéance sans connexion tenue).
- **Portés de `MessageRepositoryTest`** (`RealDbCase`, `:db_reel`) : `testListAndExistsWithSinceAndCompleteOnly` (`since` et `complete_only` sur `list/2` et `exists?/2`), `testExistsSeesMessagesSavedByAnotherConnection` (un mail enregistré par une autre connexion vu aussitôt) et le volet `exists` de `testListExistsFindAndDeleteWithPatterns` (motifs, avec et sans `since`), le reste de ce test étant porté en [4.8](004-08-routes-developpeurs.md).
- **Nouveaux** :
  - course : un mail est inséré et diffusé entre l'abonnement et la première vérification (crochet de test). L'attente finit tout de suite, pas au bout de 5 s ;
  - notification perdue : un mail inséré sans diffusion est trouvé par le repli (`waited_ms: 5000` avec la fausse horloge) ;
  - rafale : 100 notifications, au plus 2 relectures (compteur de télémétrie Ecto) ;
  - bout en bout (`RealDbCase`) : un `POST /v1/messages` sans pièce réveille une attente en moins de 100 ms. La dernière pièce d'un mail fait de même ([4.4](004-04-reception-des-pieces.md)) ;
  - après la réponse, le processus n'est plus abonné (`Registry.keys/2` de PubSub) et sa boîte aux lettres est vide ;
  - arrêt : une attente en cours reçoit `503` avec `Retry-After: 5` à l'arrêt de `WaitDrain`. Une nouvelle attente pendant l'arrêt reçoit `503` ;
  - propriété `since` : pour tout `created_at` à la µs et tout `since` affiché à la ms, « après » vaut `trunc_ms(created_at) > trunc_ms(since)`.
- **Portage d'E7** (`:lent`, serveur Bandit réel sur un port libre, vrai client HTTP) :
  - `wait=60` sans mail → `200` en 60 s ± 1 s ;
  - diffusion à t = 5 s → réponse en moins de 100 ms ;
  - 50 attentes avec `pool_size: 5` → d'autres requêtes servies en moins de 100 ms ;
  - client qui ferme la connexion → processus terminé (au plus tard à l'échéance).

  Le passage par nginx est rejoué en [4.11](004-11-compatibilite-sdk-et-parite.md).
- **Contrat** ([1.4](001-04-suite-de-contrat-executable.md)) : `developer/wait.test.ts` entre dans la liste de `contract-phoenix` ([4.1](004-01-authentification-du-relais.md), point 12) ; `developer/wait.slow.test.ts` tourne en [4.11](004-11-compatibilite-sdk-et-parite.md).

## Critères d'acceptation

- [ ] Les 13 tests portés de `WaitForMessageTest` sont verts, et le quatorzième est réécrit selon E7.
- [ ] Les tests « course », « notification perdue », « mail sans pièce » et « arrêt » sont verts en CI.
- [ ] Le portage d'E7 est vert dans le job `:lent` : 50 attentes ne bloquent pas un pool de 5 connexions.
- [ ] Aucun appel à `Process.sleep/1` ni boucle SQL dans `Amnesic.Messages.Wait` (revue).
- [ ] Plus aucune action ne renvoie le bouchon `501` (contrôle `grep` de « Non implémenté » dans `lib/amnesic_web`). Le test de la table de routage est écrit en [4.11](004-11-compatibilite-sdk-et-parite.md).
- [ ] L'entrée EC-13 du registre de 1.3 est mise à jour (repli de 5 s, `waited_ms`, textes à revoir en 5.10, 6.6 et 10.3).

## Points d'attention

- **Ordre abonnement puis vérification** : dans l'autre sens, un mail validé entre la vérification et l'abonnement ne réveille personne avant le repli de 5 s. Le test « course » le garde.
- **Diffusion hors transaction** : une diffusion faite avant le commit réveille une attente qui relit trop tôt et se rendort. Le repli corrige l'effet, au prix de 5 s. Les tests de [4.3](004-03-enregistrement-idempotent.md) et [4.4](004-04-reception-des-pieces.md) vérifient le « après commit ».
- **Mails supprimés ou purgés** : aucune diffusion n'est nécessaire, car l'attente ne cherche que des arrivées.
- **Un seul nœud** ([D24](001-01-decisions-architecture.md)) : PubSub reste local. Avec deux instances, une diffusion n'atteindrait pas l'autre et seul le repli fonctionnerait. Ce cas sort du périmètre.
- **Charge** : chaque notification utile coûte une requête par attente concernée. Avec beaucoup d'attentes du jeton du relais sans filtre, c'est une relecture par attente et par mail. À mesurer en préproduction ([4.11](004-11-compatibilite-sdk-et-parite.md)) avant de grouper les relectures.
- **SDK** : `waitForMessage` enchaîne des `wait` jusqu'à son propre `timeout`, et relit depuis la fin avec `wait=1` (SDK-16). Ces relectures finissent vite, puisque les mails complets existent déjà.
