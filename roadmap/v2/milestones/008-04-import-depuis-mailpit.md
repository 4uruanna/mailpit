# Étape 8.4 — Import depuis Mailpit

> **Jalon** : [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Dépend de** : [8.2](008-02-bascule-progressive-par-domaine.md) (palier 3), [7.3](007-03-spool-durable.md), [7.8](007-08-refus-archive-et-commandes.md) · **Taille** : M

## Objectif

Avant le retrait de Mailpit ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)), le relais Elixir reprend la copie brute des mails que le relais PHP a traités et que Mailpit garde encore (7 jours au plus) :
- les mails relayés vont dans l'archive des mails livrés ;
- les mails refusés vont dans `failed/`, avec leur raison.

Chaque mail garde son ID Mailpit et son `Created`. L'ID n'est pas recalculé, sinon l'API créerait des doublons. Ensuite, `show`, l'export `.eml`, `resend` et `retry-failed` ([7.8](007-08-refus-archive-et-commandes.md)) couvrent aussi ces mails : le retrait de Mailpit ne fait rien perdre. L'étape fixe aussi les critères de vidange de l'ancienne chaîne et arrête le relais PHP.

## Existant V1

- **Mailpit** garde 7 jours et 4096 mails au plus (Q-02, `MP_MAX_AGE=7d`, `MP_MAX_MESSAGES=4096`). Son API écoute sur `127.0.0.1:8025` avec la Basic auth `MP_UI_AUTH`. Depuis le réseau Podman `mailpit`, elle est à `http://mailpit:8025`. La préproduction a les mêmes éléments : réseau `mailpit-preprod`, port 8026 ([2.6](002-06-chaine-de-preproduction.md)).
- **Tags** : `relayed` en cas de succès, `relay-failed` en cas de refus définitif (R-TAG-01). Les autres tags du mail sont transmis à l'API (R-TAG-03).
- **Lecture** ([`MailpitClient.php`](../../../relay/src/MailpitClient.php)) :
  - `GET /api/v1/message/{ID}` **marque le mail lu**, et le relais rétablit ensuite « non lu » (R-DLV-02, R-DLV-03) ;
  - puis `/headers`, et `/part/{PartID}` pour chaque pièce, avec contrôle du SHA-256 contre `Checksums.SHA256` (R-DLV-08) ;
  - la route `/api/v1/message/{ID}/raw` sert déjà en [2.7](002-07-corpus-a-travers-postfix.md) (à vérifier sur la version épinglée).
- **JSON envoyé** ([`Worker.php`](../../../relay/src/Worker.php), R-DLV-04, R-DLV-05) :
  - le résumé de recherche, moins `Read` ;
  - plus `ReturnPath`, `Date`, `Text`, `HTML` et `Headers` (`{}` si vide) ;
  - plus `Parts` : les pièces en ligne, puis les pièces jointes.
- **Raison d'un refus** : elle n'est que dans journald, pas dans Mailpit. La ligne a la forme `[relay] ERROR mail <ID> refusé par l'API (<message>) : tag « relay-failed » posé dans Mailpit` (R-DLV-12).
- **Commandes** :
  - [`status.php`](../../../relay/bin/status.php) affiche « En attente (pas encore enregistrés par l'API) : N » et « Refusés par l'API (tag « relay-failed ») : N » (R-CLI-01) ;
  - [`retry-failed.php`](../../../relay/bin/retry-failed.php) affiche « N mail(s) remis en attente. » (R-CLI-02) ;
  - pour renvoyer un mail, on retire son tag `relayed`, et l'API répond doublon (R-TAG-02).
- **Rejeu de [6.1](006-01-preparation-de-la-v1.md)** : `replay.php` renvoie des mails de Mailpit à l'API. Il ne sert pas ici, car l'import n'appelle pas l'API pour enregistrer.

## Travail à réaliser

1. **Critères de vidange**, vérifiés par le script d'import et notés au journal de bascule (R11) :
   - le palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md) est fait depuis au moins 24 h, mais l'import a lieu tôt dans sa fenêtre de 7 jours : passé ce délai, `MP_MAX_AGE` a tout purgé ;
   - `postmap -s /etc/postfix/amnesic/transport` ne contient plus `mailpit` ;
   - `postqueue -j` ne montre aucun destinataire rattaché au transport `mailpit`. Concrètement, la clé `mailpit` est absente de `/run/amnesic/postfix-queue.json`, ou vaut `pending = 0` ;
   - `podman exec mailpit-relay php /app/bin/status.php` donne « En attente … : 0 ». Le nombre de refusés est noté ;
   - les mêmes contrôles sont faits pour `mailpit-preprod` et `mailpit-relay-preprod`.
2. **Raisons des refus**, relevées sur l'hôte avant l'arrêt du relais PHP :
   ```bash
   sudo install -d -m 700 /root/amnesic-import
   sudo journalctl -u mailpit-relay --since "8 days ago" -o cat | grep "refusé par l'API" \
     | sudo tee /root/amnesic-import/raisons.txt > /dev/null
   sudo chmod 600 /root/amnesic-import/raisons.txt
   ```
   - Chaque ligne a la forme de [`Worker.php`](../../../relay/src/Worker.php) : `mail <ID> refusé par l'API (<message>) : tag « relay-failed » posé dans Mailpit`. Le sujet n'y est pas. `<message>` est le texte de l'erreur, par exemple `API (message) refus définitif : HTTP 422 <corps>` ou `API (pièce <PartID>) refus définitif : …`, avec au plus 200 caractères du corps de la réponse de l'API.
   - Le fichier ne contient pas de jeton, mais ce début de corps peut citer un champ du mail : il reste en `0600` et il est supprimé avec `import/` à la fin.
   - Pour un ID présent plusieurs fois (refus, `retry-failed.php`, nouveau refus), la dernière ligne fait foi.
   - Même relevé pour `mailpit-relay-preprod`, dans `raisons-preprod.txt`.
3. **Arrêt du relais PHP** :
   - `sudo systemctl stop mailpit-relay` ;
   - `mailpit-relay.container` est déplacé dans le kit de retour `/root/retour-jalon-2/` de [2.11](002-11-procedure-de-retour-arriere.md), puis `daemon-reload`, pour qu'il ne redémarre pas au prochain démarrage du serveur. Une unité Quadlet ne se désactive pas par `systemctl disable` (à vérifier). Même geste en préproduction pour `mailpit-relay-preprod` ;
   - sans cet arrêt, les deux relais géreraient les mêmes refusés (tag d'un côté, `failed/` de l'autre) ;
   - Mailpit reste en marche, en lecture seule, jusqu'à 8.5 ;
   - la page Statut montre `php-prod` « Déconnecté » jusqu'à la purge à 48 h : c'est attendu, et noté au journal ;
   - pour un retour arrière, on remet le fichier et on relance l'unité. C'est possible jusqu'à 8.5.
4. **Module `AmnesicRelay.Import.Mailpit`** dans `v2/relay`, exposé comme commande de release `import-mailpit`, sur le modèle des commandes de [7.8](007-08-refus-archive-et-commandes.md). Il a trois sous-commandes :
   - **`fetch`** : lancé dans un conteneur ponctuel de l'image du relais, sur le réseau `mailpit`. `MP_UI_AUTH` arrive par un secret Podman, jamais par la ligne de commande. Le conteneur monte le volume du spool, où il n'écrit que dans `import/`, et `raisons.txt` en lecture seule.
     - Il fait des recherches paginées `tag:relayed`, puis `tag:relay-failed` (`/api/v1/search`, `limit=100`, `start`, total lu dans `messages_count`), en commençant par les plus anciens.
     - Pour chaque mail, il lit `/raw`, qui donne `message.eml` tel quel. Il garde le `Received` ajouté par Mailpit, que l'API a reçu dans `Headers`.
     - Il lit aussi `/api/v1/message/{ID}` et `/headers`, et reconstruit le JSON exactement comme `Worker::deliver` : `Read` retiré, `Tags` sans `relayed` ni `relay-failed`, `Text` et `HTML` à `''` et `Headers` à `{}` s'ils manquent. Il rétablit « non lu » si le mail l'était (R-DLV-03), par `PUT /api/v1/messages` avec `{"IDs":["<ID>"],"Read":false}`. Sans `IDs`, Mailpit change l'état de tous les mails.
     - Pièces : le parseur de [7.5](007-05-arbre-mime-pieces-et-apercu.md) les extrait du brut, par `PartID`, et leur SHA-256 est comparé à `Checksums.SHA256` de Mailpit. En cas d'écart, la pièce est téléchargée par `/part/{PartID}`, vérifiée, puis gardée dans `parts/<PartID>`. Le mail est marqué « pièces de Mailpit ».
     - Il écrit `import/<ID>/` sur le volume du spool, avec `fsync` :
       - `message.eml` ;
       - `analysis.json` : le JSON reconstruit, qui devient l'analyse figée ([D12](001-01-decisions-architecture.md)). Il garde la chaîne `Created` d'origine, telle que Mailpit la donne (nanosecondes de Go comprises). Dans sa table des pièces, une pièce gardée renvoie à `parts/<PartID>` au lieu d'une position dans le brut (point 8 de [7.5](007-05-arbre-mime-pieces-et-apercu.md)) ; [7.6](007-06-worker-et-client-api.md) la lit là ;
       - `meta.json`, aux champs de [7.3](007-03-spool-durable.md) : `version`, `id` (ID Mailpit), `created` (`Created` de Mailpit tronqué à la ms, UTC : il ne sert qu'au tri, à la purge et à `show`), `mail_from` (`ReturnPath`), `rcpt_to` déduit (`To` + `Cc` + `Bcc`), `xforward: null`, `raw_size`, `raw_sha256` et `origin` à `mailpit`, que `show` affiche ([7.8](007-08-refus-archive-et-commandes.md)) ;
       - `state.json` : `attempts` à 0, `api_seen`, puis `delivered_at` (heure de l'import) pour un mail relayé, ou `failed_at` et `reason` pour un refusé. `api_seen` est vrai pour un mail relayé, et pour un refusé dont la raison commence par `API (pièce` : le message avait été accepté, seule une pièce a été refusée. Il est faux pour les autres refusés.
     - Un mail disparu entre la recherche et la lecture (expiration à 7 jours) est compté « introuvable », sans erreur.
     - Le dossier `import/` est ignoré par le nœud jusqu'à l'ingestion, ce qui garde un seul propriétaire du spool. [7.3](007-03-spool-durable.md) le prévoit : `import/` n'est ni vidé ni indexé, et un ID de 22 caractères est valide dans `failed/` et `archive/`.
   - **`ingest`** : lancé dans le nœud en marche par `sudo amnesic-relay import-mailpit ingest` (commande hôte de [7.1](007-01-application-configuration-et-deploiement.md), `AMNESIC_RELAY_INSTANCE=preprod` pour la préproduction).
     - Chaque unité passe par le propriétaire du spool, par `ingest_import/1` de 7.3 : contrôle d'existence, renommage, sync des deux dossiers parents. Aucun autre code n'écrit dans `archive/` ni dans `failed/`.
     - Pour chaque `import/<ID>/` : si l'ID existe déjà dans `msgs/`, `archive/` ou `failed/`, il est compté « déjà présent ». Sinon, l'unité va dans `archive/` (relayé) ou dans `failed/` (raison : la ligne de `raisons.txt`, ou à défaut « refus définitif du relais PHP, raison absente du journal »).
     - `Created` est gardé. Le dernier `Created` persisté ([D10](001-01-decisions-architecture.md)) n'est pas modifié.
     - Il refuse de commencer si l'espace libre tomberait sous `RELAY_SPOOL_MIN_FREE`, plus la taille de l'import, plus 10 %.
     - Il refuse aussi si l'archive dépasserait ses bornes de 7.8 (4096 mails, octets). Le message donne le compte. On relève alors la borne le temps de la fenêtre, ou l'on accepte la purge des plus anciens avec `--accept-purge`.
     - `--dry-run` compte sans rien écrire. La commande est idempotente.
   - **`verify`** : pour chaque mail importé `delivered`, `GET /v1/messages/{id}` avec le jeton du relais. Les absents (suppression par un développeur, rétention) sont listés, pas comptés comme des erreurs. Il écrit un rapport au journal : relayés, refusés, déjà présents, introuvables, absents de l'API, pièces de Mailpit.
5. **Règles des commandes de 7.8 sur un mail importé** :
   - `show` et l'export `.eml` rendent le brut de Mailpit ;
   - `resend` et `retry-failed` envoient les octets du JSON figé ([7.6](007-06-worker-et-client-api.md)) : ID Mailpit et chaîne `Created` d'origine, à la nanoseconde, jamais une chaîne recalculée depuis `meta.json`. Pour `resend`, l'API répond `duplicate` ;
   - `--reparse` suit `api_seen`, comme en 7.8 : refusé pour un mail importé `delivered` et pour un refus de pièce, déjà acceptés par l'API ; permis pour un refus du message, jamais accepté. L'ID est gardé ; `Created` est alors rendu par [7.5](007-05-arbre-mime-pieces-et-apercu.md) depuis `meta.json`, à la milliseconde. L'API n'ayant jamais vu ce mail, la différence (moins d'1 ms) est seulement notée au journal.
6. **Déroulé** :
   1. en préproduction d'abord (R1), sur `mailpit-preprod` ;
   2. en production : points 1 à 3, `fetch`, `ingest --dry-run`, `ingest`, `verify` ;
   3. `status` du relais : le nombre de refusés augmente du nombre importé ;
   4. chaque refusé importé est expliqué au journal (critère « `failed/` vide ou expliqué » de [1.7](001-07-strategie-de-bascule-et-communication.md)). `retry-failed` n'est lancé que si la cause du refus a disparu ;
   5. `import/` est vide à la fin, puis supprimé, ainsi que `/root/amnesic-import/`.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Copie brute 7 jours, lisible dans l'interface de Mailpit | Copie brute dans l'archive du relais (`show`, export `.eml`) jusqu'à 7 jours après `Created` | Interface web remplacée par des commandes ([8.7](008-07-documentation-du-relais-et-textes.md)) |
| ID et `Created` de Mailpit | Gardés tels quels | — |
| Renvoi : retirer `relayed`, l'API répond doublon (R-TAG-02) | `resend <ID>` : `duplicate` | Commande différente |
| Refusés tagués `relay-failed`, `retry-failed.php` | `failed/` avec raison, `retry-failed` | La raison vient du journal |
| JSON construit depuis Mailpit, tags transmis (R-TAG-03) | Même JSON, figé | — |
| Lecture d'un mail sans changer son état « non lu » | Identique pendant l'import | — |

## Tests

- **Faux Mailpit en Plug**, port de [`mailpit-router.php`](../../../relay/tests/Fixtures/mailpit-router.php) : search, message, headers, part, tags et `_gone`, plus `/raw`. Cas testés :
  - pagination (250 mails) ;
  - mail disparu entre recherche et lecture : « introuvable » ;
  - écart de SHA-256 sur une pièce : pièce téléchargée et gardée ;
  - analyse de `raisons.txt` : ligne présente, absente, plusieurs lignes pour un même ID, message d'erreur avec parenthèses (l'analyse s'ancre sur la fin ` : tag « relay-failed » posé dans Mailpit`) ;
  - `api_seen` : vrai pour un refus `API (pièce …)`, faux pour un refus `API (message) …` ;
  - deux passages successifs : 0 nouveau ;
  - refus pour espace libre et pour borne d'archive ;
  - `--reparse` refusé pour un `delivered` importé ;
  - « non lu » rétabli pour le seul mail lu : les autres mails du faux Mailpit ne changent pas d'état.
- **Oracle** : pour chaque cas du corpus ([1.5](001-05-corpus-mime-de-reference.md)), le JSON reconstruit depuis les réponses Mailpit capturées est égal au JSON attendu de `expected/v1/`.
- **Intégration** (job lent) : image Mailpit épinglée et relais PHP contre la fausse API, corpus injecté, tags posés. Puis `fetch`, `ingest`, `verify`. On attend :
  - `resend` d'un mail importé : `duplicate` ;
  - `retry-failed` d'un refusé importé : même JSON, octet pour octet (`Created` à la nanoseconde compris), et même ID qu'en V1.
- **Préproduction** : les comptes de `verify` correspondent à `messages_count` de Mailpit. Le SHA-256 de `show` sur 10 mails est égal à celui de `/raw`.

## Critères d'acceptation

- [ ] Critères de vidange vérifiés et notés, en préproduction puis en production.
- [ ] Mails importés = `tag:relayed` + `tag:relay-failed` au moment de `fetch`, introuvables listés.
- [ ] Sur 10 mails tirés au hasard, `show` rend un brut identique (SHA-256) à celui de Mailpit.
- [ ] `resend` d'un mail importé donne `duplicate`, et le `total` de l'API ne bouge pas.
- [ ] Chaque refusé importé a une raison, et chacun est expliqué au journal.
- [ ] Relais PHP arrêté, absent après un redémarrage du serveur, et procédure de relance dans le kit de retour.
- [ ] `import/` vide ; aucune valeur de `MP_UI_AUTH` dans journald ni dans l'historique du shell.

## Points d'attention

- Mailpit continue d'expirer ses mails pendant l'import. On lance `fetch` juste après les critères de vidange.
- L'enveloppe d'origine n'existe pas dans Mailpit. On la déduit de `To`, `Cc` et `Bcc` (MIME-04), ce qui suffit à `resend`, mais pas à une nouvelle livraison LMTP.
- Le `Received` de Mailpit reste dans le brut importé : un export `.eml` ne ressemble donc pas tout à fait à un mail livré par LMTP.
- Après l'import, la règle « 7 jours » s'applique depuis `Created`. Des mails importés tout près de leur fin de vie sont purgés vite par l'archive : c'est le comportement de Mailpit.
- On ne fait jamais de `resend` en masse des mails importés. L'API répondrait `duplicate`, mais une mise à jour de version tronquée (`updated`) changerait des mails que les développeurs ont déjà lus.
