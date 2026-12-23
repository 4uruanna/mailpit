# Inventaire 05 — Le relais PHP (`relay/`)

> Document de travail pour la roadmap V2 (Postfix + relais Elixir + API Elixir/Phoenix).
> Établi par lecture du code : `relay/README.md`, `docs/mailpit/07-relay.md`, `docs/mailpit/08-tests-relay-api.md`,
> `relay/Containerfile`, `relay/relay.env.example`, `relay/bin/*`, `relay/public/index.php`, `relay/src/*`,
> `relay/tests/**` (Fixtures et Support compris), et, côté API, les fichiers qui consomment ce que le relais envoie
> (`api/src/Mailpit/Message.php`, `Part.php`, `Action/CreateMessageAction.php`, `UploadPartAction.php`,
> `HealthAction.php`, `Middleware/TokenAuthMiddleware.php`, `ForceHttpsMiddleware.php`, `IpFilterMiddleware.php`,
> `Persistence/MessageRepository.php`, `Kernel.php`).
> Aucune modification du dépôt.

Légende de la colonne V2 :

- **Préserver** : comportement à garder à l'identique (contrat, sécurité, garantie).
- **Adapter** : l'intention reste, la mise en œuvre change (Postfix, Elixir).
- **Obsolète** : n'a plus de sens sans Mailpit (raison donnée).
- 🅼 : dépend directement de Mailpit.

---

## Résumé

Le relais est un service **PHP 8.5 sans dépendance d'exécution** (extension `curl` + `pcntl`, `posix`), dans un conteneur Podman en **lecture seule, sans volume, sans port publié**, sur le réseau Podman privé `mailpit` (10.89.25.0/24). Il comble deux manques de Mailpit : son webhook n'envoie qu'un résumé, et il ne sait pas ajouter l'en-tête `Authorization` exigé par l'API.

Il est composé de **trois processus** lancés par `bin/relay.php` (PID 1 du conteneur) :

1. le **Worker** (processus principal) : cherche dans Mailpit les mails sans tag `relayed` ni `relay-failed`, les traite **un par un, du plus ancien au plus récent**, par lots de `RELAY_BATCH_SIZE` (50), en lisant au plus 20 lots par passage ; pour chaque mail : lit le mail complet et ses en-têtes dans Mailpit, `POST /v1/messages` (JSON), puis une requête `POST /v1/messages/{id}/part/{partId}` par pièce réclamée (`missing`), avec `X-Content-SHA256`, puis pose le tag `relayed` **seulement** quand l'API répond `"complete": true`, et remet le mail en « non lu » ;
2. le **récepteur** (`php -S` sur `0.0.0.0:8080`, routeur `public/index.php`) : `POST /hook` (webhook Mailpit, contenu ignoré) envoie `SIGUSR1` au Worker ; `GET /health` répond `{"status":"ok"}` ;
3. le **ping de santé** (`bin/heartbeat.php`) : toutes les 30 s, compte les mails en attente / refusés dans Mailpit et envoie `POST /v1/health` `{"latency_ms","pending","failed"}` ; journal « sans inondation » (1re erreur, rappel toutes les 10 min, rétablissement).

**Garanties clés** : aucun mail perdu tant qu'il est dans Mailpit (Mailpit = file d'attente persistante, le tag n'est posé qu'après confirmation complète) ; idempotence côté API (doublon par ID Mailpit) ; réessais passagers **sans limite** avec backoff exponentiel 30 s → 1 h (mémoire seulement) ; refus définitifs isolés par le tag `relay-failed` et relançables (`bin/retry-failed.php`) ; mail trop gros (`413`) renvoyé **tronqué** (HTML, puis texte, puis en-têtes les plus longs ; 3 versions max) avec `"Truncated": true` ; **HTTPS obligatoire** vers l'API (sauf localhost), jeton ≥ 32 caractères dans `Authorization: Bearer`, en-tête `Mailpit-Label` facultatif ; un seul relais par conteneur (verrou socket Unix abstraite) ; jamais deux requêtes « mail » simultanées vers l'API.

**Pour la V2**, la moitié du relais est **liée à Mailpit** et disparaît (recherche/tags/non-lu/webhook/SIGUSR1/`RELAY_MAILPIT_*`/`RELAY_QUERY`/`RELAY_TAG_*`/`status.php`/`retry-failed.php` sous leur forme actuelle). L'autre moitié est **un contrat à préserver** : le protocole HTTP vers l'API (3 routes, codes, classification permanent/passager, idempotence, troncature, SHA-256, ping de santé, sécurité). Le point le plus lourd est nouveau : **sans Mailpit, le relais doit analyser lui-même le MIME brut** (RFC 5322 / 2045-2047 / 2231) et l'enveloppe SMTP/LMTP pour produire exactement les champs que Mailpit fournissait (ID, From/To/Cc/Bcc/ReplyTo, Subject, Snippet, Text, HTML, Headers, Parts avec `PartID` « 1.2 », `Kind`, `ContentID`, `Size`, `Created`, `MessageID`, `ReturnPath`, `Date`, `Username`, `Tags`, `Attachments`…), et **remplacer Mailpit comme file d'attente persistante** (file Postfix en LMTP synchrone, ou spool disque propre au relais : choix d'architecture à trancher, voir « Impacts V2 »).

---

## Fonctionnalités et comportements

### 1. Processus, cycle de vie, signaux (`bin/relay.php`, `Containerfile`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-PROC-01 | Point d'entrée unique `ENTRYPOINT ["php", "/app/bin/relay.php"]` ; le processus est donc **PID 1** du conteneur (hypothèse utilisée par `retry-failed.php` qui fait `posix_kill(1, SIGUSR1)`). | `Containerfile`, `bin/relay.php` | **Adapter** : release Elixir (`bin/relay start`), arbre de supervision OTP. Plus de dépendance au PID 1. |
| R-PROC-02 | Configuration lue **au démarrage** (`Config::fromEnv()`), erreur ⇒ `[relay] ERROR configuration invalide : <message>` et **exit 1** (systemd redémarre en boucle : `Restart=always`). | `bin/relay.php` l.29-34 | **Préserver** l'échec rapide et le message explicite (les docs de dépannage citent `configuration invalide : …`). En Elixir : validation dans `config/runtime.exs` ou au démarrage de l'application, avec arrêt propre et code ≠ 0. |
| R-PROC-03 | **Verrou d'instance unique** : `stream_socket_server("unix://\0mailpit-relay.lock")` = socket Unix **abstraite** (aucun fichier, compatible lecture seule), libérée automatiquement à la mort du processus. Échec ⇒ `ERROR un autre relais tourne déjà dans ce conteneur : arrêt`, exit 1. NB : les sockets abstraites sont propres à l'espace de noms réseau, donc le verrou vaut « par conteneur », pas « par serveur ». | `bin/relay.php` l.36-43 | **Adapter** : en Elixir, un nom enregistré (`Registry`/nom local) garantit l'unicité dans la VM ; l'unicité inter-instances (deux conteneurs) n'était déjà pas garantie en V1 (« Ne lancez qu'un seul conteneur relais par Mailpit » : consigne documentaire). Avec LMTP synchrone, la concurrence se règle côté Postfix (`lmtp_destination_concurrency_limit = 1`). |
| R-PROC-04 | Lance le **récepteur** : `proc_open([PHP_BINARY, '-q', '-S', $listen, public/index.php])`, stdin `/dev/null`, stdout/stderr hérités, environnement = celui du parent + `RELAY_WORKER_PID=<pid du worker>`. `PHP_CLI_SERVER_WORKERS=2` (2 requêtes simultanées). Échec ⇒ `ERROR impossible de lancer le récepteur de webhook`, exit 1. | `bin/relay.php` l.45-57, `Containerfile` | **Obsolète** 🅼 (le webhook Mailpit disparaît). Un éventuel endpoint `/health` local reste utile (voir R-RCV-02). |
| R-PROC-05 | Lance le **ping de santé** dans un processus séparé (`php bin/heartbeat.php`) **seulement si** `RELAY_HEARTBEAT_INTERVAL > 0`. Échec ⇒ `ERROR impossible de lancer le ping de santé`, termine le récepteur, exit 1. But : un gros mail en cours d'envoi ne retarde pas les pings. | `bin/relay.php` l.59-72 | **Adapter** : un `GenServer` supervisé suffit (processus BEAM préemptifs) ; utiliser un **pool HTTP séparé** (Finch) pour que le ping ne fasse pas la queue derrière un upload. |
| R-PROC-06 | **Surveillance des enfants** : avant chaque passage du Worker et pendant l'attente (à chaque réveil de `sleep`), si un enfant (récepteur ou ping) n'est plus `running` ⇒ `ERROR <nom> s'est arrêté` (« le récepteur de webhook » / « le ping de santé »), arrêt des autres enfants, **exit 1** (Podman/systemd redémarre tout). NB : pendant un passage du Worker (potentiellement long), la mort d'un enfant n'est détectée qu'à la fin du passage. | `bin/relay.php` l.74-92, 113-119, 133 | **Adapter** : stratégie de supervision OTP (`one_for_all` ou `rest_for_one`, `max_restarts`) plutôt que « exit 1 → systemd ». Garder l'observabilité (ligne de log à l'arrêt d'un composant). |
| R-PROC-07 | **Arrêt propre** : `SIGTERM` (envoyé par `podman stop`, `STOPSIGNAL SIGTERM`) et `SIGINT` ⇒ `INFO arrêt demandé`, `proc_terminate` des enfants en vie, **exit 0**. Signaux asynchrones (`pcntl_async_signals(true)`) : l'arrêt peut intervenir **au milieu d'un envoi** ; le mail n'a pas encore son tag et sera renvoyé au redémarrage (doublon ignoré par l'API). | `bin/relay.php` l.94-104 | **Préserver** la sémantique « arrêt à tout moment sans perte » (au pire un doublon). En Elixir : `trap_exit`, arrêt de l'application ; en LMTP synchrone, un arrêt avant la réponse 250 ⇒ Postfix redélivre (même garantie si l'ID est stable, voir R-V2-ID). |
| R-PROC-08 | **Réveil par `SIGUSR1`** : met `$wake = true`. La boucle remet `$wake = false` **avant** chaque `sync()`, donc un webhook reçu **pendant** un passage relance immédiatement un nouveau passage. `sleep()` est interrompu par le signal. | `bin/relay.php` l.105-107, 121-136 | **Obsolète** 🅼 (plus de webhook) en LMTP synchrone. Si spool asynchrone (option B), remplacer par un message Erlang « nouveau mail en spool » envoyé au worker. |
| R-PROC-09 | **Boucle principale** : `sync()` ; si `sync()` renvoie `true` (il reste du travail) ou si `$wake`, nouveau passage **immédiat** ; sinon attente de `RELAY_POLL_INTERVAL` s (30) par tranches `sleep(max(1, deadline - time()))`, interrompue par `SIGUSR1` ou par la mort d'un enfant. | `bin/relay.php` l.113-137 | **Obsolète** 🅼 en LMTP synchrone (Postfix pousse). **Adapter** si spool (option B) : passage à chaque nouvel arrivage + filet de sécurité périodique. |
| R-PROC-10 | Ligne de démarrage : `INFO démarrage : écoute sur <listen>, <describe()>` où `describe()` = `Mailpit=<url> (auth oui|non), API=<url> (jeton <4 premiers caractères>…), recherche « <pendingQuery> » toutes les <N> s, ping de santé toutes les <N> s` (ou `ping de santé désactivé`). **Jamais** le jeton complet ni le mot de passe Mailpit. | `bin/relay.php` l.109, `Config::describe()` | **Préserver** l'idée (résumé de config sans secret, 4 premiers caractères du jeton), **adapter** le contenu (LMTP, spool, etc.). Les docs (08, étape 3.2) montrent cette ligne. |

### 2. Worker : recherche, lots, ordre (`src/Worker.php::sync`, `processWindow`, `forgetUnseen`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-WRK-01 | **Requête de recherche** = `Config::pendingQuery()` = `trim("!tag:<RELAY_TAG_DONE> !tag:<RELAY_TAG_FAILED> <RELAY_QUERY>")`, par défaut `!tag:relayed !tag:relay-failed`. | `Config.php` l.113-116 | **Obsolète** 🅼 : l'état « à relayer » vient de la file Postfix ou du spool du relais. |
| R-WRK-02 | **Première recherche** : `search(query, limit=batch, start=0)` ⇒ les `batch` plus **récents** (Mailpit trie du plus récent au plus ancien) et surtout le **total** des résultats (`messages_count`, repli sur `total`). | `Worker.php` l.73-74, `MailpitClient.php` l.22-34 | **Obsolète** 🅼. |
| R-WRK-03 | **Cas courant** : si `total <= count(messages)`, tout tient dans un lot : traitement de ce lot (inversé ⇒ du plus ancien au plus récent), oubli des réessais des mails disparus (`forgetUnseen`), `return false`. | `Worker.php` l.76-82 | **Adapter** : l'ordre « plus ancien d'abord » doit être conservé si un spool existe (option B). En LMTP synchrone, l'ordre est celui de Postfix (non garanti). |
| R-WRK-04 | **Rattrapage d'un retard** (total > lot) : on lit des **fenêtres** en partant de la **fin** de la liste (les plus anciens, que `MP_MAX_MESSAGES`/`MP_MAX_AGE` suppriment en premier) : `end = total` ; tant que `end > 0` **et** `fenêtres < MAX_WINDOWS (20)` **et** `traités < batch` : `start = max(0, end - batch)`, `search(query, end - start, start)`, traitement de la fenêtre (du plus ancien au plus récent), `end = start`. | `Worker.php` l.84-103 | **Adapter** (option B) : rattrapage du plus ancien au plus récent dans le spool. La justification « les plus anciens sont supprimés en premier » reste vraie si le spool a une rétention (4096 / 7 j). |
| R-WRK-05 | **Détection de décalage** : les mails relayés sortent de la recherche mais sont plus anciens que la fenêtre suivante (positions inchangées) ; un mail **arrivé ou supprimé** pendant le passage décale tout. Contrôle : `consistent = consistent && result.total === expected`, avec `expected = result.total - removed` (removed = mails sortis de la recherche dans la fenêtre : tag posé, tag d'échec posé, ou supprimé). Au pire un mail n'est vu qu'au passage suivant, **lancé aussitôt**. | `Worker.php` l.84-102, 117 | **Obsolète** 🅼 (artefact de la pagination Mailpit). |
| R-WRK-06 | **Fin de passage** : s'arrête dès que `traités >= batch` (en **finissant la fenêtre en cours**) ou après 20 fenêtres. Un passage relaie donc « environ un lot ». | `Worker.php` l.94 | **Adapter** (option B) si l'on veut des passages bornés ; inutile en LMTP. |
| R-WRK-07 | **Valeur de retour** de `sync()` : `true` ⇔ `traités > 0` **et** (`end > 0` (des mails plus récents n'ont pas été lus) **ou** `!consistent`). Si tous les mails lus attendaient leur nouvel essai (`traités == 0`), `false` (pas de boucle chaude). | `Worker.php` l.115-117 | **Adapter** (option B) : éviter la boucle chaude quand tout est en backoff. |
| R-WRK-08 | **Mails en attente de nouvel essai ignorés** : dans une fenêtre, un mail dont `retries[id].next > time()` est sauté **sans** compter dans `traités` ; un lot entièrement en attente **ne bloque pas** les suivants (on passe à la fenêtre plus récente). | `Worker.php` l.140-142 | **Préserver** l'intention « un mail en échec ne bloque pas les autres » (option B). En LMTP, Postfix gère chaque mail indépendamment (file `deferred`). |
| R-WRK-09 | **ID validé** avant traitement : `^[A-Za-z0-9_-]{1,64}$` ; un résumé sans ID valide est **ignoré silencieusement** (aucun log). Même motif que `Message::ID_PATTERN` côté API (l'ID sert aussi de nom de dossier `var/messages/<ID>/`). | `Worker.php` l.134-137 | **Préserver** la contrainte sur l'ID **généré** par le relais V2 (voir R-V2-ID). Ajouter un log si un ID invalide apparaît (silence = risque). |
| R-WRK-10 | `forgetUnseen($seen)` : `retries = array_intersect_key(retries, seen)` ; appelé **seulement** quand tous les mails en attente ont été vus (cas courant, ou `end === 0 && consistent`). Sinon la table des réessais n'est pas élaguée (bornée par le nombre de mails en attente). | `Worker.php` l.110-113, 159-162 | **Adapter** : en Elixir, l'état des réessais vit dans le spool (option B) ou chez Postfix (option A). |
| R-WRK-11 | **Erreur de recherche** (Mailpit injoignable, 401, réponse invalide…) : `WARN recherche des mails à relayer impossible : <message>`, `return false` (attente de l'intervalle). | `Worker.php` l.104-108 | **Obsolète** 🅼. |

### 3. Worker : traitement d'un mail et classification des erreurs (`process`, `deliver`, `parts`, `download`, `retryLater`, `withTag`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-DLV-01 | **Traitement strictement séquentiel** : message, puis pièces une à une, puis tag, avant le mail suivant. **Jamais deux requêtes « mail » simultanées vers l'API** (seul le ping part à côté). | `Worker.php` en-tête, `deliver()` | **Préserver** (l'API sur hébergement mutualisé est fragile ; MySQL `FOR UPDATE`). En LMTP : `lmtp_destination_concurrency_limit = 1` (ou transport dédié avec `maxproc` 1) + un seul worker Elixir sérialisant les envois. À rediscuter si l'API V2 est sur un VPS. |
| R-DLV-02 | **Lecture du mail** : `GET /api/v1/message/{id}` (⚠️ **marque le mail comme lu** dans Mailpit), puis seulement si trouvé `GET /api/v1/message/{id}/headers`. Si l'un des deux répond **404** ⇒ `WARN mail <id> supprimé de Mailpit avant d'avoir été relayé`, le mail est considéré comme **sorti** de la recherche (`process` renvoie `true`), aucun envoi à l'API. | `Worker.php` l.203-209 | **Obsolète** 🅼 sous cette forme. En V2 le relais **reçoit** le MIME brut et doit le **parser** (voir section « Champs du JSON du mail »). |
| R-DLV-03 | **État « non lu » d'origine** : `wasUnread = (summary.Read ?? false) === false` (absent ⇒ considéré non lu). | `Worker.php` l.211-212 | **Obsolète** 🅼. |
| R-DLV-04 | **Construction du JSON** : `payload = résumé de recherche` **moins** `Read`, **plus** `ReturnPath` (du mail complet, sinon du résumé, sinon `''`), `Date` (chaîne du mail complet ou `null`), `Text` (chaîne ou `''`), `HTML` (chaîne ou `''`), `Headers` (`{}` objet JSON si vide — `new stdClass()` pour ne pas produire `[]`), `Parts` (liste sans `SHA256`). Tous les autres champs du résumé Mailpit sont **transmis tels quels** (passage transparent). | `Worker.php` l.214-225 | **Adapter** : le relais V2 doit **produire** chacun de ces champs depuis le MIME + l'enveloppe. **Préserver** : `Headers` vide = objet `{}` (l'API refuse une liste non vide et accepte `[]`/`{}` ; `Message::headers()`), `Read` jamais envoyé, `Text`/`HTML` = `''` quand absents (pas `null`). |
| R-DLV-05 | **Pièces** (`parts()`) : `Inline` (⇒ `Kind: "inline"`) puis `Attachments` (⇒ `Kind: "attachment"`) du mail Mailpit ; chaque entrée sans `PartID` chaîne non vide est ignorée ; indexées par `PartID` (un doublon : la seconde occurrence — donc l'attachment — écrase la première mais garde sa position) ; champs `PartID`, `Kind`, `FileName` (`''`), `ContentType` (`''`), `ContentID` (`''`), `Size` (`max(0, int)`), `SHA256` (de `Checksums.SHA256`, en minuscules, ou `null`). L'ordre de `Parts` = inline d'abord, puis pièces jointes. | `Worker.php` l.265-294 | **Adapter** : produire la même liste depuis l'arbre MIME (voir R-V2-PARTS). **Préserver** : `Kind` ∈ {`inline`,`attachment`} (l'API refuse autre chose), `PartID` compatible `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$`, pas de doublon (l'API répond 422 « PartID en double »), ≤ 1000 pièces (API : 422). |
| R-DLV-06 | **Envoi du message** : `ApiClient::postMessage($payload, RELAY_LABEL)` (avec troncature éventuelle, voir §5) ⇒ état `{complete, missing, too_large}`. | `Worker.php` l.227 | **Préserver** le protocole (si l'API V2 garde le contrat HTTP). |
| R-DLV-07 | **Envoi des pièces réclamées** : pour chaque `partId` de `missing` **de la première réponse** (ordre de l'API = ordre d'insertion `mailpit_parts`), téléchargement depuis Mailpit puis `POST …/part/{partId}` ; l'état est **remplacé** par la réponse de chaque pièce ; compteur `sent`. | `Worker.php` l.229-234 | **Préserver** (envoi séquentiel d'une pièce par requête, avec SHA-256). **Adapter** : contenu lu depuis le MIME décodé (mémoire ou fichier temporaire / spool) au lieu de Mailpit. |
| R-DLV-08 | **Téléchargement d'une pièce** (`download()`) : borne de taille de la réponse = `max(part.Size ?? 0, summary.Size) + 1 Mio` (`DOWNLOAD_MARGIN`) — la taille du mail sert de borne si la pièce n'est pas décrite (pièce annoncée lors d'un envoi précédent). Mailpit 404 ⇒ `TransientException("pièce <id> introuvable dans Mailpit")`. Empreinte comparée (`hash_equals`) à `Checksums.SHA256` de Mailpit si connue ⇒ sinon `TransientException("pièce <id> : empreinte différente de celle annoncée par Mailpit")` et **aucun envoi** de la pièce. | `Worker.php` l.296-318 | **Obsolète** 🅼 (double contrôle Mailpit → relais). **Préserver** l'esprit : le relais calcule le SHA-256 de ce qu'il envoie ; en V2, si le contenu vient d'un spool, vérifier son intégrité (empreinte calculée à la réception). |
| R-DLV-09 | **Après les pièces** : si l'état final n'est pas `complete` ⇒ `TransientException("l'API attend encore : <liste missing>")` (nouvel essai plus tard). | `Worker.php` l.236-238 | **Préserver**. |
| R-DLV-10 | **Livraison confirmée** : `PUT /api/v1/tags` avec les tags du résumé **+** `RELAY_TAG_DONE` (dédoublonnés ; l'API Mailpit **remplace** la liste entière), **puis** si `RELAY_KEEP_UNREAD` et `wasUnread` : `PUT /api/v1/messages {"IDs":[id],"Read":false}`. | `Worker.php` l.240-244, 330-341 | **Obsolète** 🅼. Équivalent V2 : répondre `250` à Postfix (option A) ou marquer « livré » dans le spool (option B) **uniquement après** `complete: true`. **Préserver** cet ordre (« accusé de réception après confirmation complète »). |
| R-DLV-11 | **Log de succès** : `INFO mail <id> enregistré par l'API (<Subject coupé à 60 caractères>), <n> pièce(s) envoyée(s), essai <attempts+1>`. Puis, pour chaque `too_large` de l'**état final** : `WARN mail <id> : pièce <partId> « <FileName> » (<Size> octets) au-delà de la limite de l'API, seule sa description est enregistrée`. | `Worker.php` l.246-262 | **Préserver** (les docs 07/08 citent ces lignes). |
| R-DLV-12 | **Refus définitif** (`PermanentException`) : oubli des réessais, `ERROR mail <id> refusé par l'API (<message>) : tag « <RELAY_TAG_FAILED> » posé dans Mailpit`, pose du tag d'échec (tags existants conservés). Si la pose du tag échoue (passager) : `WARN mail <id> : tag d'échec non posé (<err>), nouvel essai au prochain passage` et le mail reste en attente (il sera **renvoyé** à l'API au prochain passage, sans backoff). | `Worker.php` l.175-186 | **Adapter** : il faut un **lieu de quarantaine** pour les refus définitifs sans tag Mailpit (voir R-V2-DLQ). **Préserver** : un refus définitif n'est **pas** réessayé automatiquement, mais reste **relançable** après correction ; message d'erreur explicite. |
| R-DLV-13 | **Erreur passagère** (`TransientException`) ⇒ `retryLater(id, message)`. **Toute autre exception** (`Throwable` : bug, donnée inattendue) ⇒ `retryLater(id, "<Classe> : <message>")` — le mail reste en attente. | `Worker.php` l.187-192 | **Préserver** : un bug ne doit jamais faire perdre ni marquer « refusé » un mail. En Elixir : `try/rescue` + `catch :exit` autour d'un mail, ou un `Task` supervisé par mail. |
| R-DLV-14 | `process()` renvoie `true` si le mail est **sorti** de la recherche (livré, refusé + tag posé, ou supprimé de Mailpit), sinon `false` — sert au calcul de `removed` (R-WRK-05). | `Worker.php` l.164-195 | **Obsolète** 🅼. |

### 4. Réessais (backoff) — `Worker::retryLater`

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-RETRY-01 | `attempts = retries[id].attempts + 1` ; `delay = min(3600, 30 × 2^min(attempts-1, 10))` ⇒ **30 s, 60 s, 120 s, 240 s, 480 s, 960 s, 1920 s, puis 3600 s** (plafond atteint au 8e échec), sans limite de durée ni de nombre. `next = time() + delay`. | `Worker.php` l.30-31, 320-324 | **Préserver** la courbe (documentée : « 30 s, 1 min, 2 min… puis toutes les heures, sans limite »). Option A : `minimal_backoff_time = 30s`, `maximal_backoff_time = 3600s`, `queue_run_delay` ≤ 30 s, et surtout `maximal_queue_lifetime`/`bounce_queue_lifetime` à rallonger (défaut Postfix : 5 jours puis **bounce**) — la courbe Postfix n'est pas exactement la même. Option B : implémentation à l'identique. |
| R-RETRY-02 | Log de chaque échec : `mail <id> : échec de l'essai <n> (<erreur>), nouvel essai dans <delay> s` — niveau **WARN** pour n < 10, **ERROR** à partir du 10e essai. | `Worker.php` l.326-327 | **Préserver** (escalade de gravité). |
| R-RETRY-03 | **Mémoire seulement** : la table `retries` est perdue au redémarrage ⇒ tous les mails en attente sont réessayés **tout de suite** (documenté dans « Limites »). Le compteur `essai N` du log de succès repart aussi à 1. | `Worker.php` l.39-44, README « Limites » | **Adapter** : option A ⇒ l'état est dans la file Postfix (persistant) ; option B ⇒ décider si l'état de backoff est persistant (fichier d'état) ou non. |
| R-RETRY-04 | Un mail en backoff n'est **pas** renvoyé avant `next`, même si un webhook arrive (le webhook ne fait que déclencher une recherche). | `Worker.php` l.140 | **Préserver** (option B). |

### 5. Contrat avec l'API et troncature (`src/ApiClient.php`, `src/MessageTruncator.php`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-API-01 | Toutes les requêtes API portent `Authorization: Bearer <RELAY_API_TOKEN>` (ajouté par `send()`), `User-Agent: mailpit-relay/2.0`, `Expect:` (vide, désactive `100-continue`), délai `RELAY_TIMEOUT` (60 s) ou 10 s pour le ping. Pas d'authentification HTTP basique vers l'API. | `ApiClient.php` l.142-147, `Http.php` l.32 | **Préserver** (Bearer). **Adapter** le `User-Agent` (ex. `amnesic-relay/3.0`) si l'API ne s'en sert pas (à vérifier : la fausse API de test l'enregistre mais ne le contrôle pas). |
| R-API-02 | En-tête **`Mailpit-Label: <RELAY_LABEL>`** sur `POST /v1/messages` et `POST /v1/health`, **pas** sur les pièces ; absent si le libellé est vide ; `\r` et `\n` **retirés** (anti-injection d'en-têtes). Côté API : colonne `mailpit_label` (coupée à 255) et label des pings. | `ApiClient.php` l.128-136 | **Préserver** le nom d'en-tête tant que l'API V2 garde la colonne/le sens (ou renommer **des deux côtés** de façon coordonnée, ex. `Relay-Label`, avec rétrocompatibilité). |
| R-API-03 | `POST {RELAY_API_URL}/v1/messages`, `Content-Type: application/json`, corps = `MessageTruncator::encode(message)` = `json_encode(JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR)` (UTF-8 invalide remplacé par U+FFFD). | `ApiClient.php` l.42-50, `MessageTruncator.php` l.32-36 | **Préserver** : JSON UTF-8 valide ; **attention Elixir** : `Jason.encode!` lève sur un binaire non UTF-8 ⇒ assainir (`String.replace_invalid/2`) avant encodage. Même encodeur pour la mesure et l'envoi (R-TRN-01). |
| R-API-04 | **Réponse attendue (2xx)** : JSON avec `complete` (booléen **obligatoire**), `missing` (tableau **obligatoire**, valeurs converties en chaîne), `too_large` (tableau facultatif, défaut `[]`). Sinon ⇒ `TransientException("<quoi> réponse inattendue : HTTP <code> <corps 200 car.>")`. Le relais **ignore** `id` et `status` (`created`/`updated`/`duplicate`/`stored`/`already-stored`). | `ApiClient.php` l.149-179 | **Préserver**. |
| R-API-05 | **Classification `POST /v1/messages`** : statut 0 (réseau, DNS, TLS, délai, réponse trop grosse) ⇒ passager `API (message) injoignable : <err curl>` ; **`400`, `413` (après troncatures), `415`, `422` ⇒ permanent** `… refus définitif : HTTP <n> <corps>` ; tout autre non-2xx (`401` jeton, `403` IP/HTTPS, `404`, `405`, `429`, `5xx`, 3xx non suivis…) ⇒ passager. | `ApiClient.php` l.17-21, 155-167 | **Préserver** exactement (tableau dans README et docs 07). |
| R-API-06 | **Classification `POST …/part/{partId}`** : **`409`, `413`, `415` ⇒ permanent** ; **`422` (empreinte différente) ⇒ passager** (« le contenu a pu être abîmé en route ») ; `404` (message ou pièce inconnus, ou mail supprimé pendant l'envoi) ⇒ passager, ce qui fait **renvoyer tout le message** au prochain essai (voulu côté API) ; le reste comme ci-dessus. | `ApiClient.php` l.23-27, 89-102 ; `UploadPartAction.php` | **Préserver**. NB : `409` couvre deux cas API : pièce `too_large` réclamée quand même, et pièce **déjà reçue avec une autre empreinte** (ce second cas met le mail en `relay-failed` alors qu'il est partiellement dans l'API). |
| R-API-07 | `POST {RELAY_API_URL}/v1/messages/{rawurlencode(id)}/part/{rawurlencode(partId)}`, `Content-Type: application/octet-stream`, `X-Content-SHA256: <sha256 hex minuscule du contenu>`, corps = contenu **binaire décodé** (pas le base64 du MIME). Pas de `Mailpit-Label`. | `ApiClient.php` l.89-102 | **Préserver**. **Adapter** : en Elixir, calcul du SHA-256 en flux (`:crypto.hash_init/update/final`) et corps en flux si fichier (pas besoin de tout garder en mémoire). |
| R-API-08 | **Ping** `POST {RELAY_API_URL}/v1/health`, `Content-Type: application/json`, `Mailpit-Label`, corps `{"latency_ms": int|null, "pending": int|null, "failed": int|null}` (toujours les trois clés). Mesure de l'aller-retour avec `hrtime` (monotone), en ms entières. Non-2xx ou statut 0 ⇒ `TransientException` avec `API injoignable : <err>` (statut 0) ou `API : HTTP <n> <corps>` ; la réponse 2xx n'est **pas** analysée (l'API renvoie `{"status":"ok","time":"…Z"}`). | `ApiClient.php` l.104-126 | **Préserver**. API : champs entiers 0..3 600 000 / 0..1e9, `null` permis, corps ≤ 4096 octets, champs inconnus ignorés. |
| R-API-09 | **Pas de suivi de redirection** (`CURLOPT_FOLLOWLOCATION = false`) : un 301/302 est un échec passager (cas typique : `http://` vers une API qui redirige vers `https://`, ou mauvais chemin). | `Http.php` l.35, `HttpTest::testRedirectIsNotFollowed` | **Préserver** — **attention** : `Req` suit les redirections **par défaut** (`redirect: true`) ⇒ forcer `redirect: false`. Suivre une redirection pourrait renvoyer le jeton en clair ou vers un autre hôte. |
| R-TRN-01 | **Troncature sur `413`** (`postMessage`) : boucle `attempt = 1..` : envoi ; si statut ≠ 413 **ou** `attempt > MAX_ATTEMPTS (3)` ⇒ sortie et classification. Sinon : `limit = reportedLimit(corps 413)` ; `budget = budget(strlen(dernier corps envoyé), limit)` ; `truncated = truncate(message D'ORIGINE, budget)` ; si `null` ⇒ **permanent** `API (message) : HTTP 413, mail trop volumineux même sans corps ni en-têtes (<taille d'origine> octets)` ; sinon nouveau corps, libellé `API (message tronqué)`, log `WARN mail <id> trop volumineux pour l'API (<taille d'origine> octets, limite <N octets|non indiquée>) : envoi d'une version tronquée de <taille> octets (essai <attempt>/3)`. Donc **au plus 4 POST** (complet + 3 tronqués) ; un 413 sur le 4e ⇒ permanent `API (message tronqué) refus définitif : HTTP 413 …`. | `ApiClient.php` l.33-83 | **Préserver** tant que l'API impose une limite de corps (sur un VPS Phoenix, la limite peut être relevée, mais le mécanisme protège aussi d'un proxy). |
| R-TRN-02 | `reportedLimit(corps)` : `max_body_size` du JSON de la réponse s'il est un **entier > 0**, sinon `null` (corps HTML d'un proxy, chaîne `"1000"`, `0`, absent). | `MessageTruncator.php` l.49-59 | **Préserver** (contrat API : `413 {"error":"…","max_body_size":N}`, y compris quand l'hébergement vide le corps au-delà de `post_max_size` : limite effective `min(max_body_size, post_max_size)`). |
| R-TRN-03 | `budget(envoyé, limite)` : cible = `limite` si `limite > 0` **et** `limite < envoyé`, sinon `intdiv(envoyé, 2)` ; résultat `max(0, cible - 1024)` (`MARGIN`). Une limite incohérente (≥ envoyé) ⇒ moitié. | `MessageTruncator.php` l.38-47 | **Préserver** (testé par 5 cas). |
| R-TRN-04 | `truncate(message, budget)` — **toujours à partir du mail d'origine** (jamais d'une version déjà tronquée) : `html`, `text` = chaînes ou `''` ; `hadHtml = html !== ''` ; ajoute `Truncated: true` ; construction d'un candidat = `Text = withTextNotice(text)`, `HTML = hadHtml ? withHtmlNotice(html) : ''` ; `excess = strlen(encode(candidat)) - budget`. **Étape 1** tant que `excess > 0` et `html !== ''` : `html = cutHtml(html, strlen(html) - excess)`, recalcul. **Étape 2** idem pour `text` avec `cut`. **Étape 3** tant que `excess > 0` : valeur d'en-tête **non vide la plus longue** (en octets ; première rencontrée en cas d'égalité) ; `keep = strlen(valeur) - excess - 3` (longueur de `…` en UTF-8) ; valeur = `keep > 0 ? cut(valeur, keep) . '…' : ''` ; recalcul ; s'il n'y a plus d'en-tête non vide ⇒ `null`. Le reste (adresses, sujet, `Parts`, tags…) n'est **jamais** modifié. | `MessageTruncator.php` l.61-113, 144-165 | **Préserver** l'algorithme (ordre HTML → texte → en-têtes, mesures **en octets du JSON encodé**, itération jusqu'à tenir). |
| R-TRN-05 | `withTextNotice(text)` = `text === '' ? NOTICE : rtrim(text) . "\n\n" . NOTICE`. `withHtmlNotice(html)` = `html . "\n" . '<p style="margin-top:2em;color:#666;font-style:italic">' . htmlspecialchars(NOTICE, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5) . '</p>'` ⇒ l'apostrophe devient **`&apos;`** (ENT_HTML5). Si le HTML d'origine était non vide mais a été entièrement coupé, `HTML = "\n<p …>NOTICE</p>"` ; s'il était vide, `HTML = ''`. `NOTICE = "[… contenu tronqué par le relais : mail trop volumineux pour l'API]"`. | `MessageTruncator.php` l.20-21, 115-124 | **Préserver la chaîne exacte** (testée, affichée dans le Dashboard). ⚠️ `Phoenix.HTML.html_escape/1` produit `&#39;`, pas `&apos;` : coder l'échappement à la main. |
| R-TRN-06 | `cut(valeur, n)` = `n <= 0 ? '' : mb_strcut(valeur, 0, n, 'UTF-8')` : au plus `n` octets **sans couper un caractère UTF-8** (peut couper un graphème composé : emoji ZWJ, accent combinant). `cutHtml` = `cut` puis, si le dernier `<` n'a pas de `>` après lui, coupe avant ce `<` (pas de balise ouverte à la fin). Ne gère **pas** : entités coupées (`&am`), balises non refermées (`<p>` sans `</p>`), coupe au milieu d'un `<style>`/`<script>`/commentaire, `>` dans un attribut. | `MessageTruncator.php` l.126-142 | **Préserver** le minimum (UTF-8 valide, pas de balise ouverte en fin) ; **amélioration possible** en V2 (entités, commentaires). En Elixir : découpe à une frontière de point de code sur un binaire (remonter tant que l'octet est `10xxxxxx`). |
| R-TRN-07 | Les **pièces ne sont jamais tronquées** : elles ont leur propre limite côté API (`max_attachment_size`, 8 Mo) ; l'API ne les réclame pas et les liste dans `too_large`. | `MessageTruncator.php` en-tête | **Préserver**. |
| R-TRN-08 | Côté API, une version tronquée est enregistrée avec `truncated = 1`, exposée `"truncated": true`, badge « tronqué » au Dashboard ; une version **complète** reçue ensuite la remplace (et remet `truncated = 0`), l'inverse n'arrive jamais. En V1, la version complète **reste dans Mailpit** : pour l'obtenir entière, augmenter `max_body_size` puis retirer le tag `relayed`. | README « Mails trop volumineux », `MessageRepository::UPSERT_MESSAGE` | **Adapter** 🅼 : sans Mailpit, **plus de copie complète** une fois livrée (option A) ⇒ décider d'une archive brute (`.eml`) côté relais ou API, sinon le contenu coupé est perdu définitivement. |

### 6. Ping de santé (`src/Heartbeat.php`, `bin/heartbeat.php`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-HB-01 | Processus séparé ; relit la config ; si `RELAY_HEARTBEAT_INTERVAL == 0` : `INFO ping de santé désactivé (RELAY_HEARTBEAT_INTERVAL=0)`, exit 0 (en pratique `relay.php` ne le lance pas dans ce cas). Config invalide : `ERROR ping de santé : configuration invalide : …`, exit 1. | `bin/heartbeat.php` l.23-33 | **Adapter** (GenServer supervisé, désactivable). |
| R-HB-02 | Délai de chaque requête du ping = `min(RELAY_TIMEOUT, 10 s)` (`Heartbeat::TIMEOUT`), appliqué aussi aux recherches Mailpit du ping (`Config::withTimeout`). | `bin/heartbeat.php` l.35, `Heartbeat.php` l.21-22 | **Préserver** (un ping ne doit pas durer plus que l'intervalle). |
| R-HB-03 | **Cadence fixe sans rafale** : `next = microtime(true)` ; après chaque ping, `next += intervalle` puis tant que `next <= maintenant`, `next += intervalle` (un ping plus long que l'intervalle saute des créneaux au lieu d'enchaîner) ; `usleep` jusqu'à `next` (pas `time_sleep_until`, qui avertit si l'heure est passée). Premier ping **immédiat** au démarrage. | `bin/heartbeat.php` l.39-49 | **Préserver** (en Elixir : `Process.send_after` recalculé sur `System.monotonic_time`, pas `:timer.send_interval`). |
| R-HB-04 | **Orphelin** : si le parent change (`posix_getppid() !== parent`, cas `kill -9` de `relay.php`), exit 0. Pas de gestionnaire de signal : `SIGTERM` le tue directement. | `bin/heartbeat.php` l.37, 51-54 | **Obsolète** (supervision OTP). |
| R-HB-05 | **Compteurs** : `pending = search(pendingQuery, limit 1).total`, `failed = search("tag:<RELAY_TAG_FAILED>", limit 1).total` (mêmes recherches que `status.php`, un seul résultat lu, seul le total compte). Si Mailpit échoue (n'importe laquelle des deux) : **les deux** à `null`, et le ping part **quand même**. | `Heartbeat.php` l.50-58 | **Adapter** 🅼 : sources V2 = taille de la file Postfix (`deferred`/`active`/`incoming` pour le transport LMTP, `hold` pour les refusés ?) ou du spool du relais. Si le relais ne voit pas la file Postfix (conteneur séparé), il faut un moyen (`postqueue -j` via socket `showq`, volume partagé, ou petit agent). **Préserver** `null` = « inconnu » (le Dashboard affiche « inconnu »). |
| R-HB-06 | **Latence** : `latency_ms` = durée de l'aller-retour du ping **précédent accepté** ; `null` au premier ping et après tout échec (« la durée d'un ping perdu ne veut rien dire »). La latence inclut la connexion TCP + TLS (aucune connexion réutilisée : nouveau handle curl à chaque requête). | `Heartbeat.php` l.27-28, 60-71 | **Préserver** la sémantique. ⚠️ En Elixir avec un pool Finch (connexions persistantes), la latence mesurée baissera (plus de poignée de main TLS) : écart de mesure à documenter (la page Statut affiche la latence sur 24 h). |
| R-HB-07 | **Journal sans inondation**, séparément pour `Mailpit` et `API` : 1er échec ⇒ `WARN <message> (rappel toutes les 10 minutes tant que l'échec dure)` ; échecs suivants : compteur++, et si `maintenant - dernier log >= 600 s` ⇒ `WARN <message> (en échec depuis <durée>, <n> essais)` ; rétablissement ⇒ `INFO <message de rétablissement>, après <durée> d'échec (<n> essai(s) en échec)`. Durée : `< 60 s` ⇒ `<n> s`, sinon `<minutes entières> min`. Messages : `ping de santé envoyé sans les compteurs : <err>` / `compteurs du ping de santé de nouveau lus dans Mailpit` ; `ping de santé non enregistré : <err>` / `ping de santé de nouveau accepté par l'API`. Rien n'est écrit quand tout va bien. NB : la déduplication est **par service**, pas par type d'erreur (un changement de cause pendant la panne n'apparaît qu'au rappel suivant). Horloge injectable (tests). | `Heartbeat.php` l.16-110 | **Préserver** (comportement documenté, testé avec horloge simulée). Adapter le libellé « Mailpit » vers la nouvelle source des compteurs. |
| R-HB-08 | `beat()` renvoie `true` si l'API a enregistré le ping (utilisé par les tests). | `Heartbeat.php` l.45-72 | **Préserver** (testabilité). |
| R-HB-09 | Côté API (contrat dont dépend le relais) : chaque ping est stocké (`mailpit_health_pings`, rétention **48 h**), la page **Statut** considère le relais **déconnecté après 90 s sans ping** ⇒ consigne « `RELAY_HEARTBEAT_INTERVAL` ≤ 60 ». Le ping déclenche aussi la **maintenance** de l'API (purge, au plus toutes les 15 min) même sans nouveau mail. Une API ancienne sans la route répond `404` : journalisé, les mails passent quand même. | README « Ping de santé », `HealthAction.php`, `Kernel.php` | **Préserver** (ou déplacer la maintenance dans un job Phoenix/Oban, auquel cas le ping n'a plus ce rôle caché). |

### 7. Récepteur webhook (`src/Receiver.php`, `public/index.php`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-RCV-01 | `POST /hook` : **corps ni lu ni enregistré** (simple signal ⇒ un faux appel ne peut rien injecter, il déclenche juste une recherche) ; si `RELAY_WORKER_PID > 0` et `posix_kill` existe : envoie `SIGUSR1` (constante, repli `10`) ; répond **202** `{"status":"accepted"}`. Aucune authentification : la protection est l'isolement réseau (réseau Podman privé, aucun port publié). | `Receiver.php` l.35-43 | **Obsolète** 🅼 (Postfix livre directement). |
| R-RCV-02 | `GET /health` ⇒ **200** `{"status":"ok"}` — ne vérifie **pas** l'état du Worker ni de l'API (seulement que le récepteur répond). Utilisé dans la recette (08, étape 3.3). | `Receiver.php` l.29 | **Adapter** : un `/health` (ou une sonde LMTP `LHLO`) pour Podman `HealthCmd`, idéalement reflétant l'état réel (supervision OK, dernier ping). |
| R-RCV-03 | Mauvaise méthode sur `/hook` ou `/health` ⇒ **405** `{"error":"Method Not Allowed"}` (sans en-tête `Allow`) ; tout autre chemin ⇒ **404** `{"error":"Not Found"}`. Chemin comparé sans la query (`/hook?x=1` accepté) ; `/hook/` ⇒ 404. Réponses `Content-Type: application/json`, JSON sans échappement des `/` ni de l'Unicode. | `Receiver.php` l.22-51 | **Obsolète** avec le webhook ; à conserver si un endpoint HTTP local subsiste. |
| R-RCV-04 | Serveur intégré PHP (`php -S`), 2 workers (`PHP_CLI_SERVER_WORKERS=2`), écoute `RELAY_LISTEN` (défaut `0.0.0.0:8080`, `EXPOSE 8080`). Côté Mailpit : `MP_WEBHOOK_URL=http://mailpit-relay:8080/hook`, `MP_WEBHOOK_LIMIT=0` (un appel par mail). | `Containerfile`, `docs/mailpit/07-relay.md` étape 7 | **Obsolète** 🅼. En V2 : écoute LMTP (ex. `0.0.0.0:24` ou socket Unix partagée avec Postfix). |

### 8. Conservation du « non lu » et tags Mailpit

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-UNREAD-01 | Lire un mail via l'API Mailpit le marque lu ; après livraison réussie, si `RELAY_KEEP_UNREAD` (défaut `true`) et que le mail était non lu dans le résumé ⇒ `PUT /api/v1/messages {"IDs":[id],"Read":false}`. **Toujours** avec `IDs` : sans liste, Mailpit modifierait **tous** les messages. Un mail déjà lu reste lu (pas de requête). | `Worker.php` l.211-212, 242-244 ; `MailpitClient.php` l.80-89 | **Obsolète** 🅼 (plus d'interface Mailpit). |
| R-UNREAD-02 | ⚠️ **Défaut V1** : le `GET /api/v1/message/{id}` marque lu **avant** l'envoi ; si l'envoi échoue (passager ou définitif), le mail reste **lu** dans Mailpit, et au passage suivant `summary.Read === true` ⇒ `wasUnread = false` ⇒ il ne sera jamais remis en non lu. | `Worker.php` l.203-244 | **Obsolète** (à ne pas reproduire si une notion de « lu » réapparaît). |
| R-TAG-01 | Tag de succès `RELAY_TAG_DONE` (`relayed`) et d'échec `RELAY_TAG_FAILED` (`relay-failed`) posés via `PUT /api/v1/tags {"IDs":[id],"Tags":[…]}` en **remplaçant** la liste (tags actuels du résumé + nouveau, dédoublonnés). ⚠️ Une modification de tags faite par un humain entre la recherche et la pose est écrasée. | `Worker.php` l.330-341, `MailpitClient.php` l.69-78 | **Obsolète** 🅼. Équivalents V2 : états `delivered`/`failed` dans le spool, ou file Postfix (`deferred`/`hold`). |
| R-TAG-02 | **Renvoyer un mail précis** = retirer son tag `relayed` dans l'UI Mailpit : il est renvoyé, l'API le reconnaît comme doublon (`200 duplicate`), le tag est reposé. Utilisé en recette (08, étape 5.3) et pour remplacer une version tronquée par la complète. | README « Limites », docs 07/08 | **Adapter** 🅼 : prévoir une commande « renvoyer » (option B : depuis le spool/archive ; option A : impossible sans archive). |
| R-TAG-03 | Les tags Mailpit du mail (`Tags` du résumé, sauf `relayed`/`relay-failed` puisqu'exclus de la recherche) sont **transmis à l'API** (colonne `tags`, exposée dans l'API développeurs et le Dashboard). | `Worker.php` l.215 | **Adapter** 🅼 : définir la source des `Tags` en V2 (en-tête `X-Tags` comme Mailpit ? étiquettes par `+` dans l'adresse ? toujours `[]` ?). |

### 9. Outils en ligne de commande (`bin/status.php`, `bin/retry-failed.php`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-CLI-01 | `podman exec mailpit-relay php /app/bin/status.php` : deux sections, chacune = recherche Mailpit `limit 20` : `En attente (pas encore enregistrés par l'API) : <total>` (requête `pendingQuery`) et `Refusés par l'API (tag « relay-failed ») : <total>` (`tag:relay-failed`) ; puis jusqu'à 20 lignes `  <ID>  <Created[0..19]>  <Subject[0..60]>` (les **20 plus récents**, ordre Mailpit), puis `  … et <n> autre(s)` si besoin, une ligne vide ; enfin `Le détail des erreurs est dans les logs : journalctl -u mailpit-relay`. Config invalide ⇒ exception PHP non interceptée (trace brute). N'a pas besoin que le relais tourne. | `bin/status.php` | **Adapter** 🅼 : commande de release Elixir (`bin/relay eval`/`rpc "Relay.CLI.status()"`) lisant le spool ou la file Postfix (`postqueue -j`). **Préserver** : comptes en attente / refusés, liste courte, renvoi vers les logs. |
| R-CLI-02 | `podman exec mailpit-relay php /app/bin/retry-failed.php` : boucle `search("tag:<failed>", 100)` ; pour chaque mail : retire **seulement** le tag d'échec (garde les autres) via `PUT /api/v1/tags` ; si un même ID revient deux fois ⇒ `Mailpit n'a pas retiré le tag de <ID> : arrêt.` sur stderr, exit 1 ; s'arrête quand la recherche est vide ; si au moins un mail : `posix_kill(1, SIGUSR1)` (réveil immédiat du relais, **PID 1**) ; affiche `<n> mail(s) remis en attente.`. Le mail remis en attente est renvoyé tout de suite (pas de backoff : l'entrée `retries` a été supprimée lors du refus). | `bin/retry-failed.php` | **Adapter** 🅼 : « relancer les refusés » = déplacer de la quarantaine vers la file (option B) ou `postsuper -H` / `postqueue -f` (option A, si les refus sont mis en `hold`). **Préserver** : commande idempotente, sûre, qui réveille le traitement. |

### 10. Configuration (`src/Config.php`) — détails de validation

Voir aussi la section « Configuration et valeurs par défaut ».

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-CFG-01 | Lecture via `getenv` ; valeur **trimée** ; vide ou blanche ⇒ « absente » ⇒ valeur par défaut. | `Config.php` l.145-150 | **Préserver**. |
| R-CFG-02 | Objet **immuable** (`final readonly`) ; `withTimeout(n)` crée une copie avec un autre délai (ping). | `Config.php` l.13, 118-122 | **Adapter** (struct Elixir). |
| R-CFG-03 | Entiers : `ctype_digit` (chiffres seulement, pas de signe ni d'unité : `30s`, `-5`, `beaucoup` refusés) et `>= min` (1, ou 0 pour `RELAY_HEARTBEAT_INTERVAL`) ; messages `<NOM> doit être un entier positif` / `… positif ou nul`. | `Config.php` l.177-189 | **Préserver** messages et règles pour les variables conservées. |
| R-CFG-04 | Booléens : `FILTER_VALIDATE_BOOLEAN` (`1/true/on/yes` ; `0/false/off/no`), autre ⇒ `<NOM> doit valoir true ou false`. | `Config.php` l.162-175 | **Préserver** si des booléens subsistent. |
| R-CFG-05 | `RELAY_BATCH_SIZE` **plafonné silencieusement à 500** (`min(500, …)`, pas d'erreur). | `Config.php` l.102 | **Obsolète** 🅼 (option A) / **Adapter** (option B). |
| R-CFG-06 | Tags : `^[A-Za-z0-9_.-]{1,50}$` (message `<NOM> : lettres, chiffres, « - », « _ » et « . » uniquement`), et `RELAY_TAG_DONE` ≠ `RELAY_TAG_FAILED` **sans tenir compte de la casse**. | `Config.php` l.88-92, 152-160 | **Obsolète** 🅼. |
| R-CFG-07 | `RELAY_LISTEN` (défaut `0.0.0.0:8080`) existe mais **n'est documentée ni dans le README ni dans `relay.env.example`** (utilisée par les tests). | `Config.php` l.106 | **Obsolète** (récepteur) ; documenter l'équivalent LMTP. |

### 11. Sécurité

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-SEC-01 | **HTTPS obligatoire** vers l'API : `RELAY_API_URL` doit matcher `^https?://` (insensible à la casse), être une URL valide (`FILTER_VALIDATE_URL`), **sans query ni fragment** (`?token=…` refusé : message `RELAY_API_URL ne doit pas contenir de « ?… » : le jeton va dans RELAY_API_TOKEN`), et commencer par `https://` **sauf** si l'hôte est exactement `localhost`, `127.0.0.1` ou `::1` (crochets retirés, casse ignorée ; `localhost.mondomaine.fr`, `127.0.0.2`, une IP publique en `http://` sont refusés). Message : `RELAY_API_URL doit commencer par https:// : le jeton et les mails ne doivent pas circuler en clair (http:// n'est accepté que vers localhost, 127.0.0.1 ou ::1, pour des tests)`. Le `/` final est retiré. Un **chemin** est accepté (ex. `https://x/sous-dossier`), bien que la doc dise « sans chemin ». | `Config.php` l.55-68, 139-143 | **Préserver**. Si l'API V2 tourne sur le même hôte / réseau privé, rediscuter l'exception (réseau Podman privé ≠ localhost). |
| R-SEC-02 | Côté API (contrat) : toute requête non-GET en `http://` ⇒ `403 {"error":"HTTPS obligatoire : renvoyez la requête en https://"}` sans lire le corps (log qui signale un en-tête `Authorization` envoyé en clair) ; GET/HEAD ⇒ 301 (non suivi par le relais) ; HSTS 1 an. | `ForceHttpsMiddleware.php` | **Préserver** côté Phoenix (`Plug.SSL` fait une redirection, pas un 403 pour POST : à adapter). |
| R-SEC-03 | **Jeton** `RELAY_API_TOKEN` : ≥ **32 caractères** (`MIN_TOKEN_LENGTH`, « même règle que l'API »), **sans espace** (`\s`) ; message `RELAY_API_TOKEN manquant ou trop court (32 caractères minimum, sans espace) : même valeur que webhook.token de l'API`. Envoyé **uniquement** dans `Authorization: Bearer` (jamais dans l'URL ; l'API ignore et journalise un `?token=`). Jamais journalisé (4 premiers caractères seulement au démarrage ; testé : le jeton n'apparaît pas dans les logs d'un 401). Générer avec `openssl rand -hex 32`. Changement : config API puis relais ; entre les deux, 401 ⇒ réessais, aucune perte. | `Config.php` l.15-16, 70-76 ; `relay.env.example` ; tests | **Préserver**. Côté API : comparaison à temps constant (`hash_equals`), 401 + `WWW-Authenticate: Bearer`. En Elixir : `Plug.Crypto.secure_compare/2`. |
| R-SEC-04 | **Filtre IP** côté API (`webhook.allowed_ips`) sur les 3 routes du relais : 403 `{"error":"Forbidden"}` **avant** le contrôle du jeton. Le relais sort en IPv4 depuis le réseau Podman (l'IPv6 du serveur n'est pas utilisée). Ordre des middlewares API : HTTPS → filtre IP → jeton → action → maintenance. | `Kernel.php` l.178-181, `IpFilterMiddleware.php`, docs 08 | **Préserver** (ou remplacer si l'API V2 est sur le même hôte). |
| R-SEC-05 | **Mailpit-Label** : CR/LF retirés avant envoi (anti-injection d'en-tête). | `ApiClient.php` l.135 | **Préserver**. |
| R-SEC-06 | **Client HTTP durci** : protocoles limités à `http,https` (`CURLOPT_PROTOCOLS_STR` ; `file://` refusé, testé), redirections non suivies, taille de réponse bornable (`maxSize` : transfert interrompu, statut 0, `réponse de plus de <n> octets`), délai de connexion `min(10, timeout)`, délai total `timeout`. Vérification TLS = défaut de curl (certificat vérifié). | `Http.php` | **Préserver** chaque point. ⚠️ En Erlang/Elixir : vérifier que `:ssl` vérifie le certificat (`verify: :verify_peer`, CA du système via `:public_key.cacerts_get()` ou `castore`) — Mint/Finch le font par défaut, `:httpc` non. ⚠️ Le `receive_timeout` de Finch/Req est un délai **d'inactivité**, pas un délai total : ajouter un délai global. |
| R-SEC-07 | **Récepteur non authentifié** mais inoffensif (signal sans contenu) et **non exposé** (pas de `PublishPort`). | `Receiver.php`, Quadlet | **Adapter** : l'écoute LMTP doit **n'accepter que Postfix** (socket Unix ou réseau privé, pas de port publié) : sinon injection de faux mails dans l'API. Risque **plus élevé** qu'en V1, car en V2 le contenu reçu est relayé (en V1 tout était relu dans Mailpit). |
| R-SEC-08 | Secrets dans `/etc/mailpit/relay.env` (**chmod 600**), chargé par Podman (`EnvironmentFile=`), pas de guillemets autour des valeurs. `RELAY_MAILPIT_AUTH` = identifiants `MP_UI_AUTH` (`utilisateur:motdepasse`, doit contenir `:`, mot de passe pouvant contenir `:`), envoyés en Basic Auth à Mailpit (en clair sur le réseau Podman privé). | `relay.env.example`, `Config.php` l.83-86 | **Adapter** (plus de `RELAY_MAILPIT_AUTH`). |
| R-SEC-09 | **Intégrité** : SHA-256 de chaque pièce vérifié 2 fois (Mailpit → relais, relais → API) ; l'API n'enregistre la pièce que si l'empreinte correspond (422 sinon, passager côté relais). | `Worker.php` l.312-315, `ApiClient.php` l.96, `UploadPartAction.php` | **Préserver** relais → API ; recalculer à la réception en V2. |
| R-SEC-10 | Conteneur **lecture seule**, **sans volume**, utilisateur `www-data`, aucun port publié, réseau privé. | `Containerfile`, Quadlet étape 6 | **Préserver** autant que possible ; l'option B (spool) impose un volume. |

### 12. Client HTTP et journal (`src/Http.php`, `src/Log.php`)

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-HTTP-01 | `Http::request` renvoie `{status, body, error}` ; `status = 0` si la requête n'a pas abouti (réseau, délai, protocole refusé, réponse trop grosse) avec le message curl. Les codes d'erreur HTTP sont **renvoyés** (pas d'exception). Tout reste en mémoire, rien sur disque. | `Http.php` | **Adapter** (Req/Finch), garder la distinction « pas de réponse » / « réponse HTTP ». |
| R-HTTP-02 | `Http::describe` : `<quoi> : <erreur>` (statut 0) ou `<quoi> : HTTP <code> <corps trimé, coupé à 200 caractères (mb)>`. Toutes les erreurs journalisées en dérivent. | `Http.php` l.70-76 | **Préserver** le format (les docs de dépannage citent `HTTP 401`, `HTTP 403`, `HTTP 404`, `HTTP 500`, `injoignable`). |
| R-HTTP-03 | Pas de connexion persistante (un handle curl par requête), pas de HTTP/2 forcé. | `Http.php` | **Adapter** (pool Finch : plus efficace ; impact sur `latency_ms`, voir R-HB-06). |
| R-LOG-01 | Journal sur **stderr**, une ligne par événement : `[relay] %-5s %s` ⇒ `[relay] INFO  …`, `[relay] WARN  …`, `[relay] ERROR …` ; Podman → journald (`journalctl -u mailpit-relay`). Pas d'horodatage (journald l'ajoute). | `Log.php` | **Adapter** : `Logger` Elixir avec un format compatible (`[relay] WARN  …`) si l'on veut garder les docs et les `grep` ; niveaux `info`/`warning`/`error`. |

### 13. Conteneur et déploiement

| ID | Comportement précis | Source | V2 |
|---|---|---|---|
| R-CTR-01 | Image `docker.io/library/php:8.5-cli-alpine` + `pcntl` (`docker-php-ext-install`) ; `php.ini-production` (donc `memory_limit = 128M` : une pièce de 8 Mo max est gardée en mémoire le temps de l'envoi, ×2 avec le corps JSON) ; seuls `bin/`, `public/`, `src/` copiés (pas Composer, pas les tests). Construite **sur le serveur** (`podman build --pull -t localhost/mailpit-relay:latest /opt/mailpit-src/relay`), **pas** gérée par `podman auto-update` (reconstruire de temps en temps pour les correctifs PHP). | `Containerfile`, docs 07 | **Adapter** : image multi-étapes Elixir (build `mix release` puis image runtime Alpine/Debian minimale), ou construction en CI + registre. |
| R-CTR-02 | Quadlet `/etc/containers/systemd/mailpit-relay.container` : `ContainerName=mailpit-relay`, `Image=localhost/mailpit-relay:latest`, `EnvironmentFile=/etc/mailpit/relay.env`, `ReadOnly=true`, `Network=mailpit.network`, pas de `PublishPort`, `After=mailpit.service`, `Restart=always`, `WantedBy=multi-user.target`. Annexe Debian 12 : `podman run --read-only --network mailpit` + `podman generate systemd`. | docs 07 étape 6, annexe | **Adapter** (nouveau service Postfix, dépendances `After=postfix`). |
| R-CTR-03 | Réseau `mailpit.network` : `NetworkName=mailpit`, `Subnet=10.89.25.0/24`, DNS interne `aardvark-dns` (`10.89.25.1`) ; règles ufw : `route allow from 10.88.0.0/16` (build), `route allow from 10.89.25.0/24` (sortie du relais), `allow udp/tcp 53 from 10.89.25.0/24 to 10.89.25.1` (DNS interne), `route allow proto tcp to 10.89.25.0/24 port 1025` (SMTP vers Mailpit). | docs 07 étapes 1 et 4 | **Adapter** : SMTP 25 vers Postfix (port interne à définir), LMTP Postfix → relais **non routé** vers l'extérieur, sortie HTTPS du relais. |
| R-CTR-04 | Mailpit côté config : `MP_WEBHOOK_URL=http://mailpit-relay:8080/hook`, `MP_WEBHOOK_LIMIT=0`, `MP_UI_AUTH`, `MP_MAX_MESSAGES=4096`, `MP_MAX_AGE=7d` (à garder identiques à `webhook.max_messages`/`max_age_days` de l'API). | docs 07 | **Obsolète** 🅼 (sauf la consigne de rétention partagée si un spool existe). |

---

## Contrats externes

### A. Relais → API (HTTP, `RELAY_API_URL`)

Ordre de traitement côté API pour ces 3 routes : `ForceHttps` (POST en clair ⇒ 403) → filtre IP `allowed_ips` (403 `{"error":"Forbidden"}`) → jeton (`401 {"error":"Unauthorized"}` + `WWW-Authenticate: Bearer`) → action → maintenance (purge rétention, au plus toutes les 15 min).

#### A.1 `POST /v1/messages`

Requête :

```
POST {RELAY_API_URL}/v1/messages
Authorization: Bearer <RELAY_API_TOKEN>
Content-Type: application/json
Mailpit-Label: <RELAY_LABEL>            (si non vide, CR/LF retirés)
User-Agent: mailpit-relay/2.0
Expect:                                 (100-continue désactivé)

{ …résumé Mailpit sans "Read"…, "ReturnPath", "Date", "Text", "HTML", "Headers", "Parts", ["Truncated": true] }
```

Réponses (API V1) et réaction du relais :

| Code | Corps | Relais |
|---|---|---|
| 201 | `{"id","status":"created","complete","missing":[…],"too_large":[…]}` | envoie `missing`, puis tag si `complete` |
| 200 | `{"id","status":"updated"\|"duplicate",…}` | idem (renvoi sans risque) |
| 2xx sans `complete` booléen ou `missing` tableau | — | passager « réponse inattendue » |
| 413 | `{"error","max_body_size":N}` (aussi si corps vidé par `post_max_size`, N = limite effective) | troncature (≤ 3), puis permanent |
| 400 | `{"error":"JSON invalide"}` | **permanent** |
| 415 | `{"error":"Content-Type application/json attendu"}` | **permanent** |
| 422 | `{"error":"champ « … » …"}` (validation `Message::fromArray`) | **permanent** |
| 401 / 403 / 404 / 405 / 5xx / 3xx / autre | — | passager (réessai sans limite) |
| (statut 0) | réseau, DNS, TLS, délai | passager `injoignable` |

#### A.2 `POST /v1/messages/{id}/part/{partId}`

```
POST {RELAY_API_URL}/v1/messages/{rawurlencode(ID)}/part/{rawurlencode(PartID)}
Authorization: Bearer <jeton>
Content-Type: application/octet-stream
X-Content-SHA256: <64 hex minuscules>
(corps : contenu décodé, binaire)
```

| Code | Signification API | Relais |
|---|---|---|
| 201 | `{"status":"stored","id","part","complete","missing","too_large"}` | continue ; état remplacé |
| 200 | `already-stored` (même empreinte) | idem |
| 404 | message/pièce inconnus, ID/PartID invalides, ou mail supprimé pendant l'envoi | passager ⇒ le message entier sera renvoyé |
| 409 | pièce `too_large`, ou déjà reçue avec une autre empreinte | **permanent** |
| 413 | contenu au-delà de `max_attachment_size` | **permanent** |
| 415 | mauvais Content-Type | **permanent** |
| 422 | empreinte absente/invalide/différente | passager |

#### A.3 `POST /v1/health`

```
POST {RELAY_API_URL}/v1/health
Authorization: Bearer <jeton>
Content-Type: application/json
Mailpit-Label: <RELAY_LABEL>

{"latency_ms": 85|null, "pending": 0|null, "failed": 2|null}
```

API : `200 {"status":"ok","time":"2026-11-09T08:31:20.474Z"}` ; `400/413/415/422` si invalide (corps ≤ 4096 octets, entiers bornés : latence ≤ 3 600 000, compteurs ≤ 1e9) ; champs inconnus ignorés (« relais plus récent que l'API »). Tout non-2xx = ping perdu (journal anti-inondation), **jamais** d'impact sur les mails.

### B. Relais → Mailpit (HTTP, `RELAY_MAILPIT_URL`, Basic Auth `RELAY_MAILPIT_AUTH`) — 🅼 obsolète en V2

| Requête | Usage | Réponses traitées |
|---|---|---|
| `GET /api/v1/search?query=<q>&limit=<n>&start=<s>` | mails en attente/refusés, du plus récent au plus ancien ; lit `messages_count` (repli `total`) et `messages[]` (résumés) | 200 JSON avec `messages` tableau, sinon passager (`Mailpit : réponse de recherche invalide` / `Mailpit /api/v1/search : HTTP …`) ; 404 ⇒ traité comme « réponse invalide » |
| `GET /api/v1/message/{id}` | mail complet : `ReturnPath`, `Date`, `Text`, `HTML`, `Inline[]`, `Attachments[]` (chacun `PartID`, `FileName`, `ContentType`, `ContentID`, `Size`, `Checksums.SHA256`) — ⚠️ marque lu | 404 ⇒ supprimé ; non-200 ⇒ passager ; JSON non objet ⇒ passager |
| `GET /api/v1/message/{id}/headers` | `{"Nom": ["valeur", …]}` | idem |
| `GET /api/v1/message/{id}/part/{partId}` | contenu binaire d'une pièce, taille bornée | 404 ⇒ « introuvable » (passager) |
| `PUT /api/v1/tags` `{"IDs":[id],"Tags":[…]}` | pose de tag (remplace la liste) | non-2xx ⇒ passager `Mailpit tags : …` |
| `PUT /api/v1/messages` `{"IDs":[id],"Read":false}` | remise en non lu | non-2xx ⇒ passager `Mailpit marquage non lu : …` |

Syntaxe de recherche Mailpit utilisée : `tag:X`, `!tag:X`, plus le filtre libre `RELAY_QUERY` (ex. `after:2026-11-08`). Un filtre mal écrit ⇒ `HTTP 400` sur la recherche (doc de dépannage).

### C. Mailpit → Relais (webhook) — 🅼 obsolète

`POST http://mailpit-relay:8080/hook` (corps = résumé Mailpit, **ignoré**) ⇒ 202 ; `GET /health` ⇒ 200 `{"status":"ok"}`.

### D. Champs du JSON du mail : liste exhaustive (ce que Mailpit fournissait et que le relais V2 devra produire)

Source V1 : résumé de recherche Mailpit (`MessageSummary`) + ajouts du relais. Validation : `api/src/Mailpit/Message.php` et `Part.php`. Stockage : `MessageRepository::save` (table `mailpit_messages`, `mailpit_parts`, `mailpit_message_recipients`). Profondeur JSON max acceptée par l'API : **32**.

> Les comportements de Mailpit marqués « (à vérifier) » viennent de la connaissance générale de Mailpit/enmime, pas du dépôt : à confirmer dans le code source de Mailpit avant d'écrire le parseur V2.

| Champ | Type JSON | Obligatoire pour l'API | Validation / traitement API | Usage aval (API, Dashboard, SDK) | Production en V2 (MIME brut + enveloppe) |
|---|---|---|---|---|---|
| `ID` | chaîne | **oui** | `^[A-Za-z0-9_-]{1,64}$` sinon 422 | clé d'idempotence (`mailpit_id` unique ⇒ `duplicate`), nom de dossier `var/messages/<ID>/`, URL des pièces, `id` de l'API développeurs | **à générer** ; doit être **stable entre deux livraisons du même mail** (sinon doublons, voir R-V2-ID). Mailpit : 22 caractères aléatoires type shortuuid (à vérifier). |
| `MessageID` | chaîne | non (`''`) | coupé à 998 | `message_id` exposé | en-tête `Message-ID` **sans chevrons** (Mailpit retire `<>`, à vérifier) ; si absent, Mailpit en génère un (`…@mailpit`). V2 : `''` proposé (EC-34). |
| `From` | objet `{Name, Address}` ou `null` | non | `Name`/`Address` chaînes sinon 422 ; `from_name` ≤ 255, `from_address` ≤ 320 | affichage, filtres | 1re adresse de `From` (RFC 5322 : nom affiché, guillemets, commentaires, mots encodés RFC 2047 décodés) ; `null` si absent. |
| `To` | liste de `{Name, Address}` | non (`[]`) | liste sinon 422 | JSON + **table des destinataires** (minuscules, trimées) ⇒ **périmètre des jetons développeurs**, filtre `address`, attente `wait` | en-tête `To` (groupes RFC 5322 à aplatir). |
| `Cc` | idem | non | idem | idem | en-tête `Cc`. |
| `Bcc` | idem | non | idem | idem (un destinataire en Cci est retrouvé par son adresse) | Mailpit : en-tête `Bcc` **et** destinataires d'enveloppe (`RCPT TO`) absents de To/Cc (à vérifier) ⇒ en V2 : calculer depuis les `RCPT TO` LMTP. **Critique** pour le périmètre des jetons. |
| `ReplyTo` | idem | non | idem | `reply_to` exposé | en-tête `Reply-To`. |
| `Subject` | chaîne | non | ≤ 998 | liste, recherche, Dashboard, log du relais (60 car.) | `Subject` décodé (RFC 2047, jeux de caractères). |
| `Created` | chaîne date RFC 3339 | **oui** | non vide, date analysable sinon 422 ; convertie en UTC, microsecondes | **tri des listes**, `since` (précision ms), `wait`, **purge à 7 jours** (`deleteReceivedBefore`), `created_at` exposé | **instant de réception** (fin de `DATA` LMTP ou réception SMTP Postfix) avec au moins la milliseconde, fuseau explicite. Mailpit : nanosecondes + fuseau du conteneur. |
| `Username` | chaîne | non | `''` ⇒ `NULL` ; ≤ 255 | `username` exposé | identifiant SMTP AUTH de l'émetteur (Mailpit). En V2 : Postfix SASL ⇒ seulement si transmis (ex. `smtpd_sasl_authenticated_header`) ; sinon `''`. |
| `Tags` | liste de chaînes | non | liste de chaînes sinon 422 | `tags` exposé, Dashboard | Mailpit : tags manuels, `X-Tags`, tags des adresses `nom+tag@…` (par défaut), règles de tags. V2 : à définir (R-TAG-03, EC-36). |
| `Size` | entier ≥ 0 | non (0) | entier/flottant ≥ 0 sinon 422 | `size` exposé ; **borne de téléchargement** des pièces en V1 | taille du message **brut** en octets (tel que reçu ; préciser si les en-têtes ajoutés par Postfix comptent). |
| `Attachments` | entier ≥ 0 | non (0) | idem | `attachments` exposé (compteur) | nombre de pièces `Kind = attachment` (hors inline), à aligner sur `Parts`. |
| `Snippet` | chaîne | non | ≤ 1000 | aperçu dans les listes (API, Dashboard, SDK) | Mailpit : 200 octets du HTML sans balises, sinon du texte, espaces normalisés, puis `...` si le texte est coupé. |
| `Read` | booléen | — | (ignoré : jamais envoyé, retiré par le relais) | — | **ne pas envoyer**. |
| `ReturnPath` | chaîne | non (`''`) | ≤ 320 ; un `''` ne remplace pas une valeur existante | `return_path` exposé | **expéditeur d'enveloppe** (`MAIL FROM` LMTP) ; Mailpit le lit dans l'en-tête `Return-Path`, qu'il pose ou remplace d'après l'enveloppe. `<>` (rebond) : Mailpit rend l'adresse du `From` ; V2 : `''` proposé (EC-35). |
| `Date` | chaîne RFC 3339 ou `null` | non | `null`, `''` ou date zéro Go `0001-01-01…` ⇒ `NULL` ; sinon date analysable (UTC) sinon 422 | `date` exposé | en-tête `Date` (RFC 5322, formats obsolètes, fuseaux nommés) ⇒ RFC 3339 ; absent ou illisible ⇒ `null` (ne **pas** envoyer une date invalide : 422 = refus définitif). |
| `Text` | chaîne (ou `null`) | non | `null` ⇒ inchangé ; coupé à 16 777 215 octets | corps texte (API `GET /v1/messages/{id}`, SDK, Dashboard) | partie `text/plain` principale décodée (transfer-encoding QP/base64, jeu de caractères ⇒ UTF-8, `format=flowed` ?) ; Mailpit/enmime : HTML converti en texte s'il n'y a pas de partie texte (à vérifier). `''` si rien. |
| `HTML` | chaîne (ou `null`) | non | idem | rendu Dashboard (remplacement `cid:` par `data:` via `content_id`), API, SDK | partie `text/html` principale décodée en UTF-8 ; `''` si absente. |
| `Headers` | objet `{nom: [valeurs]}` | non | objet (ou `[]`) dont chaque valeur est une **liste de chaînes** sinon 422 ; `{}` stocké `'{}'` | affichage brut (Dashboard compte et liste), API `headers` (objet) ; **aucune recherche par nom** dans l'API | tous les en-têtes, valeurs dépliées (unfolding), **ordre des noms perdu** (objet), plusieurs occurrences ⇒ plusieurs valeurs. Mailpit (Go `net/mail`) : noms canonisés (`Message-Id`, `Dkim-Signature`…) et valeurs non décodées (à vérifier). Inclut les en-têtes ajoutés par le serveur SMTP (`Received`…). |
| `Parts` | liste d'objets | non (`[]`) | liste ≤ **1000**, `PartID` unique, sinon 422 (détails ci-dessous) | table `mailpit_parts` ; `missing`/`too_large` ; Dashboard (images intégrées, pièces jointes) | voir R-V2-PARTS. |
| `Parts[].PartID` | chaîne | oui | `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` (sert de **nom de fichier**) | URL d'upload, clé de pièce | chemin du nœud dans l'arbre MIME, numérotation enmime/Mailpit : enfants de la racine `1`, `2`…, imbrication `1.2`, `2.1.4` (racine non multipart : `0` ? à vérifier). Doit être **déterministe**. |
| `Parts[].Kind` | `"inline"` \| `"attachment"` | oui | sinon 422 | Dashboard : inline = images du HTML, attachment = pièces jointes | Mailpit : listes `Inline` / `Attachments` d'enmime ; les parties « autres » (`OtherParts`, ex. image de `multipart/related` sans disposition mais avec Content-ID) sont-elles comptées en inline ? (à vérifier). Règle V2 à fixer : `Content-Disposition`, présence d'un `Content-ID` référencé, `multipart/related`. |
| `Parts[].FileName` | chaîne | non | coupé à 255 caractères | affichage, téléchargement | `filename` de `Content-Disposition` ou `name` de `Content-Type`, RFC 2231 (continuations, `*=utf-8''…`) et RFC 2047 décodés. |
| `Parts[].ContentType` | chaîne | non | ≤ 255 | type servi au téléchargement, `data:` du Dashboard | type MIME de la partie (sans paramètres ? Mailpit : type seul, à vérifier). |
| `Parts[].ContentID` | chaîne | non | ≤ 255 | Dashboard : `trim(content_id, '<> ')` puis remplacement `cid:` | `Content-ID` sans chevrons (Mailpit), `''` si absent. |
| `Parts[].Size` | entier ≥ 0 | oui | entier sinon 422 ; `> max_attachment_size` ⇒ pièce `too_large` (contenu jamais demandé) | décision `too_large` **avant** upload | taille **décodée** (après base64/QP) en octets. ⚠️ doit correspondre au contenu envoyé, sinon 409/413 ou `too_large` erroné. |
| `Parts[].SHA256` | — | — | (non envoyé dans le JSON ; seulement en `X-Content-SHA256`) | — | calculé à la réception. |
| `Truncated` | booléen | non (`false`) | booléen sinon 422 | `truncated` exposé, badge Dashboard, règles de remplacement | ajouté par la troncature uniquement. |
| autres champs du résumé Mailpit (ex. `InReplyTo` selon version, à vérifier) | divers | non | ignorés par la validation, **conservés** dans la colonne `payload` (JSON reçu sans `Text`/`HTML`/`Headers`) | `payload` n'est **relu nulle part** dans l'API actuelle | inutile de les produire, sauf si l'API V2 les exploite. |

Exemple de référence (README du relais) :

```json
{
  "ID": "Wdyx4jVvBWELmoNePrh8Ff",
  "MessageID": "…", "From": {"Name": "Alice", "Address": "alice@exemple.fr"},
  "To": [{"Name": "", "Address": "test@test.mondomaine.fr"}], "Cc": [], "Bcc": [], "ReplyTo": [],
  "Subject": "…", "Created": "2026-11-08T21:15:03.123+01:00", "Username": "", "Tags": [],
  "Size": 1234, "Attachments": 1, "Snippet": "…",
  "ReturnPath": "alice@exemple.fr",
  "Date": "2026-11-08T21:15:01+01:00",
  "Text": "Corps du mail en texte",
  "HTML": "<p>Corps du mail en HTML <img src=\"cid:logo123\"></p>",
  "Headers": { "Received": ["…", "…"], "X-Mailer": ["…"] },
  "Parts": [
    { "PartID": "1.2", "Kind": "inline", "FileName": "logo.png", "ContentType": "image/png", "ContentID": "logo123", "Size": 2048 },
    { "PartID": "2", "Kind": "attachment", "FileName": "devis.pdf", "ContentType": "application/pdf", "ContentID": "", "Size": 123456 }
  ]
}
```

### E. Variables d'environnement

Voir le tableau de la section suivante. Toutes préfixées `RELAY_`, plus `RELAY_WORKER_PID` (interne, posée par `relay.php` pour le récepteur), `PHP_CLI_SERVER_WORKERS=2` (image). Variables de test : `FAKE_STATE`, `HEARTBEAT_CLOCK_STEP`.

### F. Fichiers, chemins, signaux, codes de sortie

| Élément | Valeur |
|---|---|
| Config | `/etc/mailpit/relay.env` (chmod 600), modèle `relay/relay.env.example` |
| Code dans l'image | `/app/bin/relay.php`, `/app/bin/heartbeat.php`, `/app/bin/status.php`, `/app/bin/retry-failed.php`, `/app/public/index.php`, `/app/src/*` |
| Source sur le serveur | `/opt/mailpit-src/relay` (git clone) |
| Image | `localhost/mailpit-relay:latest` |
| Quadlet | `/etc/containers/systemd/mailpit-relay.container`, `mailpit.network` |
| Service systemd | `mailpit-relay.service` (Debian 12 : `container-mailpit-relay.service`) |
| Verrou | socket Unix abstraite `\0mailpit-relay.lock` |
| Signaux | `SIGTERM`/`SIGINT` ⇒ arrêt propre (exit 0) ; `SIGUSR1` ⇒ réveil du Worker (envoyé par le récepteur et par `retry-failed.php` au PID 1) |
| Codes de sortie | `relay.php` : 0 arrêt demandé ; 1 config invalide, verrou pris, enfant impossible à lancer, enfant arrêté. `heartbeat.php` : 0 désactivé ou parent disparu ; 1 config invalide. `retry-failed.php` : 1 si un tag n'est pas retiré. |
| Port | 8080/tcp (récepteur), non publié |

### G. Catalogue des lignes de journal (cité par les docs de dépannage)

| Niveau | Message | Origine |
|---|---|---|
| ERROR | `configuration invalide : <msg>` | relay.php |
| ERROR | `un autre relais tourne déjà dans ce conteneur : arrêt` | relay.php |
| ERROR | `impossible de lancer le récepteur de webhook` / `impossible de lancer le ping de santé` | relay.php |
| ERROR | `le récepteur de webhook s'est arrêté` / `le ping de santé s'est arrêté` | relay.php |
| INFO | `démarrage : écoute sur <listen>, <describe>` | relay.php |
| INFO | `arrêt demandé` | relay.php |
| ERROR | `ping de santé : configuration invalide : <msg>` | heartbeat.php |
| INFO | `ping de santé désactivé (RELAY_HEARTBEAT_INTERVAL=0)` | heartbeat.php |
| WARN | `recherche des mails à relayer impossible : <err>` | Worker |
| INFO | `mail <id> enregistré par l'API (<sujet 60>), <n> pièce(s) envoyée(s), essai <n>` | Worker |
| WARN | `mail <id> : pièce <pid> « <nom> » (<taille> octets) au-delà de la limite de l'API, seule sa description est enregistrée` | Worker |
| WARN/ERROR (≥ 10) | `mail <id> : échec de l'essai <n> (<err>), nouvel essai dans <s> s` | Worker |
| ERROR | `mail <id> refusé par l'API (<err>) : tag « <tag> » posé dans Mailpit` | Worker |
| WARN | `mail <id> : tag d'échec non posé (<err>), nouvel essai au prochain passage` | Worker |
| WARN | `mail <id> supprimé de Mailpit avant d'avoir été relayé` | Worker |
| WARN | `mail <id> trop volumineux pour l'API (<o> octets, limite <N octets|non indiquée>) : envoi d'une version tronquée de <o> octets (essai <k>/3)` | ApiClient |
| WARN | `ping de santé envoyé sans les compteurs : <err> (rappel toutes les 10 minutes tant que l'échec dure)` / `… (en échec depuis <d>, <n> essais)` | Heartbeat |
| INFO | `compteurs du ping de santé de nouveau lus dans Mailpit, après <d> d'échec (<n> essai(s) en échec)` | Heartbeat |
| WARN | `ping de santé non enregistré : <err> (rappel …)` / `(en échec depuis …)` | Heartbeat |
| INFO | `ping de santé de nouveau accepté par l'API, après <d> d'échec (<n> essai(s) en échec)` | Heartbeat |

Messages d'erreur internes (apparaissent dans `<err>`) : `API (message) injoignable : …`, `API (message) refus définitif : HTTP …`, `API (message) : HTTP …`, `API (message) réponse inattendue : …`, `API (message tronqué) …`, `API (pièce <pid>) …`, `API (message) : HTTP 413, mail trop volumineux même sans corps ni en-têtes (<o> octets)`, `l'API attend encore : <ids>`, `pièce <pid> introuvable dans Mailpit`, `pièce <pid> : empreinte différente de celle annoncée par Mailpit`, `Mailpit : réponse de recherche invalide`, `Mailpit <chemin> : réponse JSON invalide`, `Mailpit <chemin> : HTTP …`, `Mailpit tags : …`, `Mailpit marquage non lu : …`, `API injoignable : …`, `API : HTTP …`, `réponse de plus de <n> octets`, `<Classe PHP> : <message>` (exception inattendue).

---

## Configuration et valeurs par défaut

### Variables `RELAY_*`

| Variable | Défaut | Validation (message d'erreur) | Documentée | V2 |
|---|---|---|---|---|
| `RELAY_API_URL` | **obligatoire** | `^https?://` + URL valide (`RELAY_API_URL manquante ou invalide (ex. https://api.mondomaine.fr)`) ; pas de `?`/`#` ; `https://` sauf `localhost`/`127.0.0.1`/`::1` ; `/` final retiré | oui | **Préserver** |
| `RELAY_API_TOKEN` | **obligatoire** | ≥ 32 caractères, sans espace | oui | **Préserver** |
| `RELAY_MAILPIT_URL` | `http://mailpit:8025` | `^https?://` (`RELAY_MAILPIT_URL invalide (ex. http://mailpit:8025)`) ; `/` final retiré | oui | **Obsolète** 🅼 |
| `RELAY_MAILPIT_AUTH` | aucun | doit contenir `:` (`RELAY_MAILPIT_AUTH doit être au format utilisateur:motdepasse`) | oui | **Obsolète** 🅼 |
| `RELAY_POLL_INTERVAL` | `30` (s) | entier ≥ 1 | oui | **Obsolète** 🅼 (A) / **Adapter** (B, filet périodique) |
| `RELAY_BATCH_SIZE` | `50` | entier ≥ 1, plafonné à 500 sans erreur | oui | **Obsolète** 🅼 (A) / **Adapter** (B) |
| `RELAY_TAG_DONE` | `relayed` | `^[A-Za-z0-9_.-]{1,50}$`, ≠ TAG_FAILED (casse ignorée) | oui | **Obsolète** 🅼 |
| `RELAY_TAG_FAILED` | `relay-failed` | idem | oui | **Obsolète** 🅼 |
| `RELAY_QUERY` | `''` | aucune (syntaxe Mailpit, erreur à l'exécution : HTTP 400) | oui | **Obsolète** 🅼 (le « premier démarrage qui renvoie tout » n'existe plus) |
| `RELAY_LABEL` | `null` | aucune (CR/LF retirés à l'envoi) | oui | **Préserver** (en-tête `Mailpit-Label`, colonne `mailpit_label`) |
| `RELAY_TIMEOUT` | `60` (s) | entier ≥ 1 ; connexion `min(10, timeout)` ; ping `min(timeout, 10)` | oui | **Préserver** (attention : délai **total**, voir R-SEC-06) ; en option A, il doit tenir dans `lmtp_data_done_timeout` (600 s par défaut) × nombre de requêtes d'un mail |
| `RELAY_HEARTBEAT_INTERVAL` | `30` (s) | entier ≥ 0 ; `0` = désactivé ; consigne ≤ 60 (déconnexion après 90 s) | oui | **Préserver** |
| `RELAY_KEEP_UNREAD` | `true` | booléen | oui | **Obsolète** 🅼 |
| `RELAY_LISTEN` | `0.0.0.0:8080` | aucune | **non** (seulement code/tests) | **Obsolète** (remplacée par l'écoute LMTP) |
| `RELAY_WORKER_PID` | posé par `relay.php` | — | interne | **Obsolète** |

Nouvelles variables probables en V2 (à définir) : adresse d'écoute LMTP (TCP ou socket Unix), répertoire de spool/archive et sa rétention (option B), taille max acceptée en LMTP, source des compteurs du ping, éventuellement politique de génération d'ID.

### Constantes codées en dur

| Constante | Valeur | Fichier |
|---|---|---|
| `Config::MIN_TOKEN_LENGTH` | 32 | Config.php |
| `Config::HEARTBEAT_INTERVAL` | 30 s | Config.php |
| `Worker::MIN_DELAY` / `MAX_DELAY` | 30 s / 3600 s (exposant plafonné à 10) | Worker.php |
| `Worker::DOWNLOAD_MARGIN` | 1 Mio | Worker.php |
| `Worker::MAX_WINDOWS` | 20 lots par passage (20 × 50 = 1000 mails) | Worker.php |
| Seuil de log ERROR des réessais | 10e essai | Worker.php |
| `ApiClient::PERMANENT_MESSAGE_ERRORS` | `[400, 413, 415, 422]` | ApiClient.php |
| `ApiClient::PERMANENT_PART_ERRORS` | `[409, 413, 415]` | ApiClient.php |
| `MessageTruncator::MAX_ATTEMPTS` | 3 versions tronquées | MessageTruncator.php |
| `MessageTruncator::MARGIN` | 1024 octets | MessageTruncator.php |
| `MessageTruncator::NOTICE` | `[… contenu tronqué par le relais : mail trop volumineux pour l'API]` | MessageTruncator.php |
| `MessageTruncator::HEADER_ELLIPSIS` | `…` (3 octets) | MessageTruncator.php |
| Style de la note HTML | `<p style="margin-top:2em;color:#666;font-style:italic">` | MessageTruncator.php |
| `Heartbeat::TIMEOUT` | 10 s | Heartbeat.php |
| `Heartbeat::REMINDER` | 600 s | Heartbeat.php |
| User-Agent | `mailpit-relay/2.0` | Http.php |
| Délai de connexion | `min(10, timeout)` | Http.php |
| Longueur max d'un corps dans les logs | 200 caractères | Http.php |
| Longueur du sujet dans les logs | 60 caractères | Worker.php, status.php |
| `status.php` | 20 mails listés par section | status.php |
| `retry-failed.php` | lots de 100 | retry-failed.php |
| Récepteur | 2 workers PHP | Containerfile |
| Mémoire PHP | 128 Mo (`php.ini-production`) | Containerfile |

### Valeurs côté API et Mailpit dont dépend le relais

| Réglage | Défaut | Effet sur le relais |
|---|---|---|
| API `webhook.token` | — | = `RELAY_API_TOKEN` (32 caractères min.) |
| API `webhook.allowed_ips` | — | IP de sortie IPv4 du serveur ; sinon 403 (passager) |
| API `webhook.max_body_size` | 8 Mio | au-delà : 413 + troncature |
| API `webhook.max_attachment_size` | 8 Mio | pièces au-delà : `too_large` (non réclamées) |
| API `webhook.max_messages` | 4096 | = `MP_MAX_MESSAGES` |
| API `webhook.max_age_days` | 7 | = `MP_MAX_AGE=7d` |
| API `force_https` | true | POST en http ⇒ 403 |
| API santé : corps max / rétention / déconnexion | 4096 o / 48 h / 90 s | consigne `RELAY_HEARTBEAT_INTERVAL ≤ 60` |
| API maintenance | ≤ toutes les 15 min, déclenchée par les requêtes du relais | le ping (30 s) suffit à la déclencher |
| Mailpit `MP_WEBHOOK_URL` / `MP_WEBHOOK_LIMIT` | `http://mailpit-relay:8080/hook` / `0` | réveil immédiat |
| Mailpit `MP_UI_AUTH` | — | = `RELAY_MAILPIT_AUTH` |
| Mailpit `MP_MAX_MESSAGES` / `MP_MAX_AGE` | 4096 / 7d | seule cause possible de perte (mail supprimé avant relais) |

---

## Tests existants

Lancement : `cd relay && composer install && vendor/bin/phpunit` (PHPUnit ^13.4, `require-dev` uniquement ; plate-forme PHP 8.5.0). `phpunit.xml.dist` : stricte (`failOnRisky`, `failOnWarning`, `failOnDeprecation`, `failOnNotice`, `beStrictAboutOutputDuringTests`, `error_reporting=-1`). CI GitHub Actions `.github/workflows/tests.yml`, job `relay` : PHP 8.5, extensions `curl, pcntl, posix`, `vendor/bin/phpunit --fail-on-skipped` (aucun test ignoré toléré en CI).

**Infrastructure de test** (réutilisable comme **base de tests de contrat** en V2) :

- `tests/Support/PhpServer.php` : lance `php -S 127.0.0.1:<port libre>` avec un routeur, attend l'ouverture du port (10 s max) ; `freePort()`.
- `tests/Support/FakeState.php` : état partagé JSON dans un fichier temporaire, verrouillé `flock` à chaque accès, entre le test et les faux serveurs.
- `tests/Fixtures/mailpit-router.php` : **faux Mailpit** (recherche avec filtres `!tag:`/`tag:` seulement, plus récents d'abord, `messages_count` vs `total` ; message complet qui **marque lu** ; en-têtes ; pièces en base64 ; `PUT /api/v1/tags` et `/api/v1/messages` exigeant `IDs` non vide (400 sinon) ; Basic Auth (401 `Unauthorised.`) ; options `_gone` (supprimé entre recherche et lecture) et `_arrives_after` (mail qui apparaît dès qu'un autre a été reçu par la fausse API)).
- `tests/Fixtures/api-router.php` : **fausse API** reproduisant le contrat : jeton Bearer (401), `POST /v1/messages` (`message_status` forcé, `max_body_size` ⇒ 413 avec/sans `max_body_size` via `hide_max_body_size`, 422 si Content-Type ≠ `application/json` ou pas d'`ID`, `failing` par ID, 201 `created` / 200 `duplicate` + `complete/missing/too_large` selon `max_part_size`), `POST …/part/…` (`part_status` forcé, 404 si message inconnu, 422 si SHA-256 faux, 201 `stored`), `POST /v1/health` (`health_failures` ⇒ 503, puis 200 `{"status":"ok","time"}` ; enregistre `_label` et `_type`). Journalise chaque requête (méthode, chemin, taille, en-têtes `content-type`, `x-content-sha256`, `mailpit-label`, `user-agent`).
- `tests/Fixtures/http-router.php` : `/echo`, `/status/{code}`, `/bytes/{n}`, `/redirect` (302), `/sleep/{s}`.
- `tests/Fixtures/run-worker.php [N]` : N passages `sync()` dans un processus séparé chargé par `src/bootstrap.php` (comme en prod) ; stdout = JSON des retours, stderr = logs.
- `tests/Fixtures/run-heartbeat.php [N]` : N pings avec **horloge simulée** (`HEARTBEAT_CLOCK_STEP`, 30 s par défaut, à partir de 1 800 000 000).

### `ConfigTest` (7 méthodes, ~30 cas)

- `testDefaults` : toutes les valeurs par défaut (dont `pendingQuery() = '!tag:relayed !tag:relay-failed'`, `listen = 0.0.0.0:8080`, `heartbeatInterval = 30`).
- `testAllValues` : trims, `/` final retiré, mot de passe Mailpit avec `:`, `no` ⇒ false, `RELAY_BATCH_SIZE=1000` ⇒ 500, tags personnalisés, `pendingQuery` avec `RELAY_QUERY`, `RELAY_HEARTBEAT_INTERVAL=0` ⇒ `describe()` finit par `, ping de santé désactivé`.
- `testApiUrl` (6 cas) : `https`, `HTTPS` majuscules, `http://localhost`, `LOCALHOST`, `127.0.0.1`, `[::1]`.
- `testBlankValuesUseDefaults` : valeurs blanches ⇒ défaut.
- `testDescribeHidesSecrets` : `auth oui`, `jeton 0123…`, ni jeton ni mot de passe.
- `testWithTimeoutKeepsTheRest`.
- `testInvalidEnvironment` (23 cas) : URL absente / sans schéma / ftp / `?token=` / `#` / `http://` public / IP / `localhost.mondomaine.fr` / `127.0.0.2` ; jeton absent / 31 car. / avec espace ; URL Mailpit ; auth sans `:` ; tag avec espace / 51 car. / identiques à la casse près ; délai 0 ; intervalle négatif ; lot en texte ; ping `-1` / `30s` ; booléen illisible — avec le **message exact** attendu.
- `testExampleFileIsValid` : `relay.env.example` produit une config valide.

### `HttpTest` (11)

GET (User-Agent `mailpit-relay/2.0`) ; POST 300 Ko binaire base64 + en-têtes, **pas d'`Expect`** ; PUT ; Basic Auth avec `:` dans le mot de passe ; code d'erreur renvoyé tel quel + `describe` ; **redirection non suivie** (302) ; `maxSize` (1000 OK, 1001 ⇒ statut 0 `réponse de plus de 1000 octets`) ; délai dépassé ⇒ statut 0 ; connexion refusée ⇒ statut 0 ; **`file://` refusé** ; `describe` coupe le corps à 200 caractères multioctets après trim.

### `ReceiverTest` (2)

Routes : `GET /health` 200 `{"status":"ok"}`, `POST /hook` 202 `{"status":"accepted"}`, `GET /hook` 405, `POST /health` 405, `GET /` 404 `{"error":"Not Found"}`. `testHookWakesTheWorkerWithSigusr1` : un faux worker (`sleep(30)` sans gestionnaire) reçoit `SIGUSR1` (termsig vérifié). Ne vérifie **pas** que la boucle de `relay.php` repart.

### `WorkerTest` (19, bout en bout avec faux Mailpit + fausse API)

1. `testDeliversTheFullMessageThenTagsIt` : JSON complet reçu (Subject, Tags, Text, HTML avec `cid:`, ReturnPath, Date, Headers, **pas de `Read`**, `_label`), `Parts` exactes **sans SHA256**, pièces reçues avec le bon SHA-256, tags `['important','relayed']` (tags existants gardés), mail remis non lu, **ordre exact des 10 requêtes** (search, message, headers, POST message, GET part 1.2, POST part 1.2, GET part 2, POST part 2, PUT tags, PUT messages), corps des PUT (`IDs` toujours présent), second passage : une seule recherche.
2. `testMessageAlreadyReadStaysRead`.
3. `testKeepUnreadCanBeDisabled`.
4. `testPermanentRefusalTagsTheMessageAsFailed` (422 message ⇒ `relay-failed`, tags existants gardés, un seul POST sur 2 passages).
5. `testPermanentPartRefusalTagsTheMessageAsFailed` (409 pièce).
6. `testTransientErrorIsRetriedLaterWithoutTag` (500 ⇒ log `échec de l'essai 1 (API (message) : HTTP 500`, `nouvel essai dans 30 s`, pas de renvoi au 2e passage, pas de tag ; « redémarrage » ⇒ livré).
7. `testUnauthorizedIsTransient` (401).
8. `testChecksumMismatchFromMailpitIsTransient` (aucune pièce envoyée).
9. `testTooLargePartsAreNotSent` (`too_large` : log, pièce non téléchargée, mail tagué).
10. `testTooLargeMessageIsSentTruncated` (HTML/texte multioctets, 2 POST, 2e ≤ limite − 1024, log exact `(essai 1/3)`, `Truncated`, UTF-8 valide, note HTML exacte avec `&apos;`, texte complet + note, en-têtes intacts, tag `relayed`).
11. `testTooLargeMessageWithoutAnnouncedLimitIsHalved` (3 POST, moitiés successives − 1024, `limite non indiquée`, `(essai 2/3)`, HTML réduit à la note, texte coupé).
12. `testMessageStillTooLargeAfterThreeTruncatedAttemptsIsRefused` (4 POST, `(essai 3/3)`, `API (message tronqué) refus définitif : HTTP 413`, `relay-failed`).
13. `testBatchesAreProcessedOldestFirst` (lots de 2 : `[true,false]`, ordre ancien → récent).
14. `testBacklogIsProcessedOldestFirstAcrossBatches` (5 mails, lots de 2 ⇒ `[true,true,false]`, ordre m1..m5, séquence exacte des recherches `0+2, 3+2, 0+2, 1+2, 0+2`).
15. `testDeferredOldestBatchDoesNotBlockNewerMessages` (m1/m2 en échec ⇒ m3..m5 livrés, m1/m2 essayés une seule fois).
16. `testMessageArrivingDuringAPassTriggersAnotherPass` (décalage repéré, passage suivant immédiat, ordre `m2,m3,m5,m6,m4`).
17. `testMessageDeletedFromMailpitIsSkipped`.
18. `testMailpitUnreachable`.
19. `testWrongMailpitCredentials` (`Mailpit /api/v1/search : HTTP 401`).

### `MessageTruncatorTest` (8 méthodes, 12 cas)

`testBudget` (5 cas : limite annoncée, sans limite ⇒ moitié, limite = envoi ⇒ moitié, limite > envoi ⇒ moitié, jamais négatif) ; `testReportedLimit` (entier, absent, chaîne, 0, HTML) ; `testHtmlIsCutFirst` (≤ budget, `Truncated`, texte intact + note, HTML coupé **entre deux balises**, UTF-8 valide, en-têtes et sujet intacts, **mail d'origine non modifié**) ; `testUnfinishedTagIsRemoved` (`<a href="…` supprimé) ; `testTextIsCutWhenHtmlIsNotEnough` ; `testTextOnlyMessageGetsNoHtml` (`HTML = ''`) ; `testLongestHeadersAreCutLast` (corps réduits à la note, en-têtes courts intacts, le plus long finit par `é…`, UTF-8 valide) ; `testImpossibleWhenOnlyTheSummaryIsTooLarge` (200 destinataires ⇒ `null`).

### `HeartbeatTest` (5)

Latence du ping précédent (`null` au 1er, entier < 10 000 ms au 2e), compteurs `pending = 2`, `failed = 1` (m1/m4 en attente, m3 refusé, m2 relayé), `_label`, `_type = application/json`, **journal vide quand tout va bien**, recherches exactes (`!tag:relayed !tag:relay-failed` et `tag:relay-failed`, `limit = 1`) ; Mailpit injoignable ⇒ 3 pings acceptés avec compteurs `null`, **une seule** ligne de log ; 4 échecs 503 toutes les 4 min ⇒ exactement 3 lignes (1re à 0 min, rappel à 12 min `(en échec depuis 12 min, 4 essais)`, rétablissement à 16 min `après 16 min d'échec (4 essai(s) en échec)`), 1er ping accepté sans latence ; mauvais jeton ⇒ `HTTP 401`, **jeton absent du journal** ; API injoignable ⇒ `API injoignable : `.

### `RelayProcessTest` (3, nécessite `pcntl`, `posix`, `/proc`)

`bin/relay.php` réel : ping à côté du Worker (2 pings avec `pending=0`, `failed=0`, label, latence) ; `kill -9` du ping ⇒ relais **exit 1**, `ERROR le ping de santé s'est arrêté`, récepteur arrêté ; `SIGTERM` ⇒ exit 0, `INFO arrêt demandé`, ping arrêté ; `RELAY_HEARTBEAT_INTERVAL=0` ⇒ pas de processus ping, `ping de santé désactivé` dans la ligne de démarrage, le Worker tourne.

### Ce qui n'est PAS testé (zones à couvrir en V2)

- `bin/status.php` et `bin/retry-failed.php` (aucun test).
- Verrou d'instance unique (second `relay.php`).
- Progression complète du backoff (seul « 30 s » est vérifié), plafond 3600 s, passage WARN → ERROR au 10e essai.
- Réveil effectif de la boucle par `SIGUSR1` (webhook pendant un passage), `RELAY_POLL_INTERVAL`.
- `MAX_WINDOWS` (20 lots), table des réessais non élaguée.
- Échec de `setTags` après un refus définitif, échec de `markUnread` après tag.
- Pièce : 404 (renvoi du message), 422 SHA côté API, 413/415 ; message : 400/415 ; `réponse inattendue` ; `l'API attend encore`.
- Exception inattendue (`Throwable`) ⇒ réessai.
- Retrait de CR/LF de `Mailpit-Label`.
- Délai de 10 s du ping, cadence fixe sans rafale, arrêt de l'orphelin.
- Vérification TLS réelle (tous les tests sont en `http://127.0.0.1`).

### Réutilisation pour la non-régression V2

- **Scénarios** de `WorkerTest` (hors parties Mailpit), `MessageTruncatorTest`, `HeartbeatTest`, `HttpTest` et `ConfigTest` (variables conservées) à **porter en ExUnit** à l'identique (mêmes entrées, mêmes assertions, mêmes messages de log).
- La **fausse API** (`api-router.php`) est une spécification exécutable du contrat relais → API : à réécrire en `Plug` (avec `Bypass` ou un `Plug.Router` sur un port libre) et à **faire tourner contre l'API Phoenix réelle** pour vérifier la compatibilité (tests de contrat dans les deux sens).
- Le **faux Mailpit** devient un **corpus MIME** : pour chaque scénario, un `.eml` d'entrée + le JSON attendu (champ par champ) — idéalement **généré en V1** en capturant ce que Mailpit produit réellement pour un jeu de mails variés (voir R-V2-CORPUS).
- Recette manuelle `docs/mailpit/08-tests-relay-api.md` (phases 3 à 5 : simple, HTML + `cid:` + PJ, PJ trop grosse, mail tronqué, rafale de 10, vrai mail Internet, relais arrêté, mauvais jeton, renvoi d'un mail, redémarrage serveur) à réécrire pour Postfix.

---

## Impacts V2 (Postfix / Elixir / Phoenix)

### 1. Ce qui disparaît avec Mailpit

- Recherche/pagination/décalage (`R-WRK-01..07, 11`), tags `relayed`/`relay-failed` (`R-TAG-*`), conservation du « non lu » (`R-UNREAD-*`), webhook + `SIGUSR1` + récepteur (`R-RCV-*`, `R-PROC-04, 08, 09`), double contrôle SHA-256 Mailpit (`R-DLV-08`), variables `RELAY_MAILPIT_URL`, `RELAY_MAILPIT_AUTH`, `RELAY_QUERY`, `RELAY_TAG_*`, `RELAY_KEEP_UNREAD`, `RELAY_BATCH_SIZE`, `RELAY_POLL_INTERVAL`, `RELAY_LISTEN`.
- L'**interface web de Mailpit** (consultation, renvoi manuel en retirant un tag) et sa **copie locale de 7 jours** de chaque mail, y compris la version complète d'un mail tronqué.
- Le « premier démarrage qui relaie tout l'existant » (et donc `RELAY_QUERY=after:…`) : sans Mailpit, il n'y a pas d'historique local (sauf migration explicite à prévoir, voir questions).

### 2. Ce qui change de nature : le relais devient un **serveur LMTP + parseur MIME**

- **Entrée** : Postfix livre en **LMTP** (RFC 2033) : `LHLO`, `MAIL FROM` (⇒ `ReturnPath`), `RCPT TO` (⇒ destinataires d'enveloppe, `Bcc` implicites), `DATA` (message brut, dot-stuffing), **une réponse par destinataire** après `DATA`. Bibliothèque : `gen_smtp` (`gen_smtp_server` avec option `protocol: :lmtp`) ou implémentation dédiée (Ranch).
- **Analyse MIME** dans le relais (ou dans l'API, voir question ouverte) : tout le tableau « Champs du JSON du mail » (section D) doit être produit **à l'identique de Mailpit** pour ne pas casser l'API, le Dashboard et le SDK npm (`amnesic-mail-sdk`) : en-têtes RFC 5322 (dépliage, encodage RFC 2047, adresses avec groupes/commentaires/guillemets, dates obsolètes), MIME RFC 2045/2046 (multipart imbriqués, `multipart/alternative|related|mixed`, `message/rfc822` attaché), transfer-encodings (base64, quoted-printable, 7bit/8bit/binary), **jeux de caractères** (ISO-8859-x, Windows-125x, ISO-2022-JP, GB18030, Shift_JIS, KOI8-R… ⇒ UTF-8), RFC 2231 pour les noms de fichiers, `PartID` façon enmime, classification inline/attachment, `Snippet`, conversion HTML → texte si pas de partie texte. Bibliothèques Elixir/Erlang : `mimemail` (gen_smtp), `mail` (DockYard), conversion de jeux de caractères via `iconv` (NIF `eiconv`) ou `codepagex` ; HTML → texte via `floki`. **C'est le chantier le plus risqué de la V2 côté relais.**
- **ID** (R-V2-ID) : à générer, conforme à `^[A-Za-z0-9_-]{1,64}$`, **stable entre deux tentatives de livraison du même mail** (Postfix redélivre si la réponse LMTP n'arrive pas : coupure, délai, redémarrage). Pistes : empreinte du message brut (ex. SHA-256 tronqué en base62/base64url) éventuellement combinée à l'ID de file Postfix (en-tête `Received` ajouté par Postfix, ou attribut `IDENT` de `XFORWARD` : à vérifier). Un ID aléatoire par tentative ⇒ **doublons dans l'API**.
- **Un message = une transaction** : Mailpit stocke un message pour N destinataires. Postfix découpe une transaction au-delà de `lmtp_destination_recipient_limit` (défaut 50) ⇒ plusieurs livraisons ⇒ risque de plusieurs messages (ou d'un `Bcc` incomplet si l'ID est une empreinte du contenu) ; et le relais doit répondre **le même code à tous les destinataires** (sinon Postfix relivre à une partie des destinataires).
- **Rebonds** : Postfix, contrairement à Mailpit, **émet des DSN** (rebonds) sur refus 5xx ou à l'expiration de la file (`maximal_queue_lifetime` = 5 j par défaut). Pour un capteur de mails de test, les rebonds vers les expéditeurs sont indésirables : configurer `soft_bounce`, `bounce_queue_lifetime`, `notify_classes`, ou ne jamais répondre 5xx.

### 3. Deux architectures possibles pour remplacer « Mailpit = file d'attente persistante »

**Option A — LMTP synchrone, la file Postfix sert de file d'attente.** Le relais ne répond `250` qu'après `"complete": true` de l'API ; `4xx` sur erreur passagère (Postfix réessaie : `minimal_backoff_time`/`maximal_backoff_time`/`queue_run_delay` à régler sur 30 s / 3600 s) ; refus définitif ⇒ ? (5xx = rebond ; à la place : mise en `hold` via `header_checks`/`postsuper -h`, ou acceptation en `250` + quarantaine locale).
- ✅ Pas de stockage dans le relais (lecture seule, sans volume, comme en V1) ; garantie « aucun mail perdu » portée par Postfix ; backoff persistant (survit aux redémarrages, mieux qu'en V1).
- ❌ Délais LMTP (`lmtp_data_done_timeout` 600 s) à respecter pour message + N pièces + jusqu'à 4 POST tronqués ; ordre « plus ancien d'abord » non garanti ; file Postfix à 5 jours par défaut (à porter à ≥ 7 j, sans rebond) ; plus de copie complète après livraison (troncature = perte définitive) ; `status`/`retry-failed`/compteurs du ping doivent interroger Postfix (`postqueue -j`, `postsuper`) — difficile si Postfix est dans un autre conteneur.

**Option B — Spool propre au relais.** Le relais accepte en LMTP (après `fsync` du message brut sur disque), répond `250` aussitôt, puis relaie de façon asynchrone avec **exactement les règles V1** (un à la fois, plus ancien d'abord, backoff 30 s → 1 h, quarantaine des refus, commande de relance, rétention 4096 / 7 j alignée sur l'API).
- ✅ Sémantique V1 conservée presque telle quelle (tests portables) ; copie brute disponible (renvoi d'un mail, version complète d'un mail tronqué, re-analyse si le parseur évolue) ; découplage total de Postfix (pas de rebonds, pas de délais LMTP).
- ❌ **Volume persistant** obligatoire (fin du « lecture seule sans volume ») ; durabilité à soigner (écriture atomique, `fsync` avant `250`) ; rétention et purge à implémenter (rôle de `MP_MAX_MESSAGES`/`MP_MAX_AGE`) ; un état de plus à surveiller.

Variante : **le relais disparaît dans l'API Phoenix** (même application : listener LMTP + écriture directe en base), si l'API V2 tourne sur le même serveur. Le contrat HTTP relais → API devient alors interne ; à trancher avec l'inventaire de l'API (la V2 Phoenix ne peut pas tourner sur OVH Perso mutualisé, PHP seulement : l'hébergement de l'API change de toute façon).

### 4. Ce qui devient plus simple

- Plus de pagination/décalage de recherche, plus de tags à poser (et plus d'écrasement de tags concurrents), plus de « non lu » (et plus du défaut R-UNREAD-02), plus de webhook/signal, plus de double contrôle d'empreinte : la livraison est **poussée** par Postfix.
- OTP remplace la plomberie de processus (`proc_open`, `pcntl`, sockets de verrou, surveillance des enfants, orphelins) : supervision, `GenServer` pour le ping, `Registry` pour l'unicité, signaux gérés par la VM.
- Ping isolé par construction (processus BEAM préemptifs), pool HTTP dédié.
- SHA-256 et corps en flux (`:crypto`, `Req`/`Finch` avec corps en flux) : plus de limite « pièce en mémoire / `memory_limit` 128 Mo ».
- Si l'option A est retenue, la persistance des réessais devient gratuite (file Postfix), ce qui corrige la « mémoire seulement » de V1 (R-RETRY-03).

### 5. Ce qui devient difficile

- **Parseur MIME conforme à Mailpit** (section D) : fidélité champ par champ (en particulier `PartID`, `Kind`, `Snippet`, `Text` dérivé du HTML, noms d'en-têtes, `Bcc` d'enveloppe, `Size`), jeux de caractères exotiques, mails malformés (Mailpit/enmime est tolérant : ne jamais refuser un mail mal formé, sinon perte).
- **Idempotence** (ID stable) et **un message = une transaction** (limites de destinataires Postfix).
- **Rebonds Postfix** à neutraliser ; règles d'acceptation (`MP_SMTP_ALLOWED_RECIPIENTS` ⇒ `relay_domains`/`smtpd_recipient_restrictions`), taille max (`message_size_limit`, 10 Mo par défaut chez Postfix : à aligner avec l'API).
- **Sécurité de l'entrée LMTP** : en V1 un faux appel au récepteur ne pouvait rien injecter ; en V2 tout ce qui arrive sur le port LMTP est relayé ⇒ socket Unix partagée ou réseau strictement privé, pas de port publié.
- **Compteurs du ping** (`pending`/`failed`) : nouvelles sources à définir (Postfix ou spool).
- **Outils d'exploitation** (`status`, `retry-failed`, « renvoyer un mail ») : à réinventer selon l'option.
- **Pièges Elixir** : `Jason` et l'UTF-8 invalide (R-API-03) ; `&apos;` vs `&#39;` (R-TRN-05) ; mesures en **octets** (`byte_size`), découpe à une frontière de point de code ; `Req` suit les redirections par défaut (R-API-09) ; délai **total** vs délai d'inactivité ; vérification TLS (`:ssl`) ; latence mesurée avec connexions persistantes (R-HB-06) ; format de log `[relay] WARN  …` si les docs et `grep` doivent rester valables.

### 6. Correspondance V1 → V2 (proposition)

| V1 | V2 (option A) | V2 (option B) |
|---|---|---|
| Mailpit SMTP :25 | Postfix :25 | Postfix :25 |
| Webhook + `SIGUSR1` + poll 30 s | livraison LMTP poussée | LMTP ⇒ spool ⇒ message au worker + poll de secours |
| « à relayer » = `!tag:relayed !tag:relay-failed` | file Postfix (`active`/`deferred`) | spool `pending/` |
| tag `relayed` | réponse LMTP `250` | spool `delivered/` (archive 7 j) ou suppression |
| tag `relay-failed` | `hold` Postfix ? / quarantaine | spool `failed/` |
| `retries` en mémoire | backoff Postfix (persistant) | état de backoff (mémoire ou fichier) |
| `status.php` | commande release + `postqueue -j` | commande release (spool) |
| `retry-failed.php` | `postsuper -H` / `postqueue -f` | commande release (failed ⇒ pending) |
| lecture Mailpit (JSON) | parseur MIME | parseur MIME |
| ping : compteurs Mailpit | compteurs Postfix | compteurs spool |
| conteneur lecture seule, sans volume | idem | **volume** requis |

### 7. Nouveaux éléments V2 référencés dans ce document

| ID | À concevoir | Exigences issues de la V1 |
|---|---|---|
| R-V2-ID | Génération de l'identifiant du mail | `^[A-Za-z0-9_-]{1,64}$` ; stable entre deux livraisons du même mail (idempotence API) ; unique entre mails différents (deux mails identiques envoyés deux fois = deux mails ?) ; utilisable comme nom de dossier. |
| R-V2-PARTS | Liste `Parts` depuis l'arbre MIME | `PartID` déterministe façon enmime (`1`, `1.2`, `2.1.4`), motif API `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$`, unique ; `Kind` inline/attachment selon les règles de Mailpit ; `FileName` (RFC 2231/2047), `ContentType`, `ContentID` sans chevrons, `Size` décodée ; ≤ 1000 pièces (au-delà : décider, l'API répond 422) ; `Attachments` = nombre de `attachment` ; contenu décodé disponible pour l'upload avec son SHA-256. |
| R-V2-DLQ | Quarantaine des refus définitifs | remplace le tag `relay-failed` : pas de réessai automatique, raison conservée (log), compteur `failed` du ping, commande de relance (ex-`retry-failed.php`), liste consultable (ex-`status.php`). |
| R-V2-CORPUS | Corpus de référence MIME → JSON | capturé **sur la V1 en service** (entrée `.eml` + JSON réellement envoyé à l'API par le relais PHP) pour couvrir : texte seul, HTML seul, alternative, related + `cid:`, PJ, PJ dans message attaché, noms de fichiers RFC 2231, sujets RFC 2047, jeux de caractères variés, en-têtes repliés, mail sans `Date`/`Message-ID`/`From`, destinataires en Cci, mail malformé, très gros mail (troncature). |

---

## Risques et questions ouvertes

### Risques

1. **Fidélité du parseur MIME** : tout écart avec Mailpit change ce que voient le Dashboard, l'API développeurs et le SDK npm (texte, HTML, pièces, `Snippet`, destinataires). Les destinataires (`To/Cc/Bcc`) alimentent le **périmètre d'accès** des jetons développeurs : un `Bcc` d'enveloppe manquant = mail invisible pour son destinataire ; une adresse mal normalisée = fuite ou perte d'accès.
2. **Refus définitifs injustifiés** : l'API répond 422 (permanent) sur un JSON qu'elle juge invalide (date illisible, `PartID` hors motif, > 1000 pièces, `Kind` inconnu, `Headers` mal typé). En V1, Mailpit produisait toujours un JSON valide ; en V2, un bug du parseur transforme un mail en refus définitif. Le parseur doit **dégrader** (`Date: null`, pièce renumérotée, `FileName` vide) plutôt qu'échouer.
3. **Doublons** si l'ID n'est pas stable entre deux livraisons Postfix ; **messages éclatés** au-delà de `lmtp_destination_recipient_limit`.
4. **Perte de mails** : option A — expiration de la file Postfix (5 j par défaut, < 7 j de V1) puis rebond ; option B — spool sans `fsync`/écriture atomique.
5. **Rebonds** envoyés à des expéditeurs réels (capteur de mails de test).
6. **Perte de la copie complète** des mails tronqués et de la possibilité de « renvoyer un mail » (option A sans archive).
7. **Sécurité LMTP** : port d'entrée sans authentification ⇒ injection possible si mal isolé.
8. **Charge sur l'API** : V1 garantit « un mail à la fois » ; Postfix livrera en parallèle si la concurrence LMTP n'est pas limitée à 1.
9. **Docs de dépannage** (`docs/mailpit/07-relay.md`, `08-tests-relay-api.md`) fondées sur les lignes de journal exactes : à réécrire ou à rendre compatibles.
10. **Ping** : la page Statut compte une coupure après 90 s sans ping ; un `GenServer` bloqué (appel HTTP sans délai total) ⇒ fausse coupure.

### Défauts ou particularités V1 à ne pas reproduire (ou à décider)

- R-UNREAD-02 : état « non lu » perdu si le premier essai échoue.
- Échec de `markUnread` après la pose du tag : journalisé comme « échec de l'essai » alors que le mail est livré, ligne `enregistré par l'API` absente.
- `setTags` écrase les tags modifiés entre la recherche et la livraison.
- Code `409` sur pièce « déjà reçue avec une autre empreinte » ⇒ `relay-failed` alors que le mail est partiellement dans l'API.
- Déduplication du journal du ping par service et non par cause.
- `RELAY_LISTEN` non documentée ; `RELAY_API_URL` accepte un chemin alors que la doc dit le contraire.
- `status.php`/`retry-failed.php` : config invalide ⇒ trace PHP brute ; `retry-failed.php` suppose le relais en PID 1.
- `/health` du récepteur répond `ok` sans refléter l'état réel.
- Mort d'un processus enfant détectée seulement en fin de passage.
- Résumé sans ID valide ignoré sans aucun log.

### Questions ouvertes

1. **Option A (LMTP synchrone, file Postfix) ou B (spool du relais)** ? Conséquences : volume, garanties, ordre, outils, rétention. Ou fusion du relais dans l'application Phoenix ?
2. **Où vit l'analyse MIME** : dans le relais (contrat HTTP actuel conservé, API inchangée dans sa forme) ou dans l'API Phoenix (le relais envoie le `.eml` brut, l'API parse et conserve l'original : re-analyse possible, téléchargement `.eml`) ? La seconde voie simplifie le relais mais change le contrat et la gestion des tailles (pièces envoyées séparément pour borner les requêtes sur l'hébergement).
3. **Le contrat HTTP relais → API est-il gelé** pour permettre une migration par étapes (ex. relais Elixir + Postfix contre l'API PHP actuelle, puis API Phoenix) ? Si oui, garder `/v1/messages`, `/part/`, `/health`, `Mailpit-Label`, codes, `max_body_size`, `Truncated`.
4. **Génération de l'ID** : empreinte du brut ? ID de file Postfix ? format (longueur 22 comme Mailpit pour ne pas casser d'éventuels clients/SDK qui supposent ce format) ?
5. **`Bcc`** : reproduire l'ajout des destinataires d'enveloppe absents de To/Cc (comportement Mailpit à confirmer) ? Quelle adresse retenir si Postfix réécrit le destinataire (alias, `recipient_delimiter`) : l'originale (`ORCPT`, `X-Original-To`) ou la finale ?
6. **`Tags`** : quelle source en V2 (`X-Tags`, adresses `+tag`, rien) ? **`Username`** : Postfix accepte-t-il de l'AUTH SMTP, et comment transmettre l'identifiant au relais ?
7. **Comportement exact de Mailpit à figer** avant réécriture : longueur et forme du `Snippet`, `Text` dérivé du HTML, canonisation des noms d'en-têtes, décodage (ou non) des valeurs d'en-têtes, `PartID` d'un message non multipart, prise en compte des `OtherParts` en inline, `Size` (brut avec ou sans en-têtes ajoutés), `MessageID` généré si absent, `Return-Path` ajouté. ⇒ **Constituer un corpus** (R-V2-CORPUS) : faire passer en V1 un jeu de `.eml` variés dans Mailpit, capturer le JSON envoyé à l'API, et en faire les tests de référence du parseur Elixir.
8. **Troncature** : la garder (API sur VPS avec limites plus hautes, mais proxy possible) ? Garder la note et `&apos;` à l'identique ?
9. **Ping** : d'où viennent `pending` et `failed` ? Le ping doit-il encore déclencher la maintenance de l'API (ou un job Phoenix planifié s'en charge-t-il) ?
10. **Garder le nom d'en-tête `Mailpit-Label`** et la colonne `mailpit_label` alors que Mailpit disparaît ? (renommage coordonné relais/API/Dashboard/SDK).
11. **HTTPS obligatoire** : maintenir l'exception « localhost seulement » si l'API V2 est sur le même hôte ou le même réseau Podman privé ? (Un réseau privé n'est pas `localhost` : faut-il un TLS interne, ou étendre l'exception à un réseau déclaré ?)
12. **Migration** : que faire des mails présents dans Mailpit au moment de la bascule (les relayer une dernière fois avec le relais V1 avant d'arrêter Mailpit) ? Coexistence des deux relais (même `ID` Mailpit vs nouvel ID V2 : pas de conflit d'idempotence attendu) ?
13. **Concurrence** : conserver « un mail à la fois » si l'API Phoenix supporte le parallélisme (et MySQL ⇒ PostgreSQL ?) ?
14. **Observabilité** : garder le format `[relay] NIVEAU message` ou passer à des logs structurés (et réécrire les docs) ?
