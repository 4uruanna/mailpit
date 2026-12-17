# Étape 4.4 — Réception des pièces

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1 — Authentification du relais](004-01-authentification-du-relais.md), [4.3 — Enregistrement idempotent](004-03-enregistrement-idempotent.md), [3.5 — Stockage des pièces jointes](003-05-stockage-des-pieces-jointes.md) · **Taille** : M

## Objectif

`POST /v1/messages/{id}/part/{partId}` reçoit le contenu d'une pièce annoncée par [4.3](004-03-enregistrement-idempotent.md). Le corps passe en flux vers un fichier temporaire, avec un SHA-256 calculé au fil de l'eau. Puis l'action :
- vérifie l'empreinte annoncée par `X-Content-SHA256` ;
- range le fichier ;
- marque la pièce `stored` et recalcule la complétude du mail, dans une transaction qui verrouille la ligne du mail ;
- si le mail devient complet, diffuse après le commit ([D14](001-01-decisions-architecture.md)).

Codes, textes et ordre des contrôles restent ceux de la V1, que le relais classe en refus passagers ou définitifs (PART-05).

## Existant V1

[`UploadPartAction.php`](../../../api/src/Action/UploadPartAction.php), dans cet ordre :
1. ID ou PartID invalide : `404 {"error":"pièce inconnue"}`.
2. Content-Type différent de `application/octet-stream` : `415 {"error":"Content-Type application/octet-stream attendu"}`.
3. `X-Content-SHA256` est passé par `trim`, mis en minuscules, et doit suivre `/^[0-9a-f]{64}$/`. Sinon : `422 {"error":"en-tête X-Content-SHA256 absent ou invalide"}`.
4. Pièce introuvable (`findPart`) : `404 {"error":"pièce inconnue : envoyez d'abord le message (POST /v1/messages)"}`.
5. Pièce `too_large` : `409 {"error":"pièce trop volumineuse : elle n'est pas enregistrée"}`.
6. Pièce `stored` :
   - empreinte différente : `409 {"error":"pièce déjà reçue avec un contenu différent"}` ;
   - même empreinte : `200 {"status":"already-stored","id","part","complete","missing","too_large"}`, **sans lire le corps**.
7. `Content-Length` non vide et supérieur à `max_attachment_size` : `413 {"error":"contenu au-delà de la limite (N octets)"}`, sans `max_body_size`.
8. `FileStore::receive` dépasse la limite pendant la lecture : même `413`.
9. Empreinte différente du contenu reçu : le temporaire est supprimé, le journal reçoit `[parts] %s/%s : empreinte différente (contenu abîmé en route ?)`, et la réponse est `422 {"error":"empreinte SHA-256 différente du contenu reçu"}`.
10. `commit` (renommage), puis `markPartStored` dans une transaction :
    - `SELECT … FOR UPDATE` sur le mail ;
    - `UPDATE` de la pièce (`status`, `size` réelle, `sha256`, `storage_path`, `stored_at`) ;
    - recalcul de la complétude (PART-04).

    Si le mail ou la pièce n'existe plus, la pièce est supprimée du disque. Le journal reçoit `[parts] %s/%s : mail supprimé pendant l'envoi de la pièce, fichier effacé` ou `… fichier pas effacé (le nettoyage le retirera)`. La réponse est `404 {"error":"pièce inconnue : le mail a été supprimé pendant l'envoi"}`.
11. Succès : `201 {"status":"stored","id","part","complete","missing","too_large"}`.

Le fichier est sur le disque avant la mise à jour de la base. Un plantage entre les deux laisse un orphelin, que le nettoyage retire (DAT-PART-06). Le relais traite `409`, `413` et `415` comme définitifs, et `404`, `422` et les `5xx` comme passagers ([`relay/src/ApiClient.php`](../../../relay/src/ApiClient.php)).

## Travail à réaliser

1. **Route** `post "/messages/:id/part/:part_id"` dans le pipeline `:relay` ([4.1](004-01-authentification-du-relais.md)), vers `AmnesicWeb.Relay.PartController.create/2`. Les points de `1.2.3` restent dans le segment `:part_id` (à vérifier avec le routeur Phoenix, test dédié).
2. **Contrôles avant lecture**, dans l'ordre V1 :
   - `MessageId.valid?/1` et `PartId.valid?/1` ([3.3](003-03-objets-valeur-et-parseurs.md)) ;
   - type lu sur le premier `content-type` (découpe à `;`, `trim`, minuscules) ;
   - en-tête `x-content-sha256` passé par `String.trim/1` et `String.downcase/1`, puis `~r/\A[0-9a-f]{64}\z/`.
3. **`Amnesic.Messages.find_part(public_id, part_id)`** → `%{message_id, status, sha256}` ou `nil`. L'ID est comparé exactement ([D6](001-01-decisions-architecture.md), EC-06). Ensuite :
   - `too_large` donne `409` ;
   - `stored` donne `409` si l'empreinte diffère. Si elle est égale (`Plug.Crypto.secure_compare/2`), la réponse est `200 already-stored` avec `Amnesic.Messages.completion/1`, sans toucher au corps.
4. **Limite annoncée** : `Content-Length` supérieur à `API_MAX_ATTACHMENT_SIZE` ([3.1](003-01-projet-configuration-et-journal.md)) donne `413` avec le texte V1, avant toute lecture.
5. **Réception en flux** : `Amnesic.FileStore.receive(lecteur, limite)` ([3.5](003-05-stockage-des-pieces-jointes.md)).
   - Le lecteur appelle `Plug.Conn.read_body(conn, length: 1_048_576, read_length: 1_048_576, read_timeout: …)`. Il transporte le `conn` comme état (`{:more | :ok, bloc, conn}`), et `receive` rend le `conn` final : c'est lui qui sert à répondre.
   - Si l'interface de 3.5 ne prévoit pas cet état, elle est ajustée ici. Le traitement d'un `conn` périmé par Bandit est à vérifier.
   - `{:error, :too_large}` donne `413`. `{:error, texte}` (disque plein, `fsync`) donne `500` JSON et une ligne `[parts]`, et le relais réessaie.
6. **Empreinte** : `Plug.Crypto.secure_compare/2` entre le SHA-256 calculé et l'en-tête. Si elles diffèrent : `FileStore.discard/1`, ligne `[parts]` V1, `422`.
7. **Rangement** :
   - `FileStore.commit(tmp, public_id, part_id)` renvoie `<ID>/part-<PartID>` ;
   - puis `Amnesic.Messages.mark_part_stored(message_id, part_id, size, sha256, chemin, now)`, en une transaction :
     1. `SELECT id FROM messages WHERE id = $1 FOR UPDATE` ;
     2. `UPDATE parts SET status = 'stored', size, sha256, storage_path, stored_at = $now WHERE message_id AND part_id` ;
     3. `refresh_completion/2` de [4.3](004-03-enregistrement-idempotent.md).

     La fonction rend `nil` si le mail ou la pièce a disparu. `stored_at` vient de `Amnesic.Clock`.
8. **Mail supprimé pendant l'envoi** : sur `nil`, `FileStore.delete_part/1`, une des deux lignes `[parts]` de la V1 selon le résultat, et `404`.
9. **Succès** :
   - après le commit, et seulement si `became_complete?`, diffusion sur le sujet `messages:complete` avec la forme fixée en [4.3](004-03-enregistrement-idempotent.md) ;
   - réponse `201` avec le corps V1.
10. **Journal** : les lignes `[parts]` sont ajoutées à `Amnesic.Log` ([3.1](003-01-projet-configuration-et-journal.md)). Le contenu et l'empreinte annoncée n'y figurent jamais. L'ID et le PartID, oui, comme en V1.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| Ordre `404` (forme), `415`, `422` (en-tête), `404`, `409`, `413` | Identique | — |
| Empreinte en majuscules ou entourée d'espaces acceptée | Identique | — |
| `200 already-stored` sans lire le corps | Identique | — |
| `413` annoncé ou en cours de lecture, texte sans `max_body_size` | Identique | — |
| `422` sur empreinte différente, temporaire supprimé | Identique | — |
| Fichier sur disque avant la base (DAT-PART-06) | Identique | — |
| Verrou de la ligne du mail pendant la complétude (PART-04) | Identique | — |
| `404` et fichier effacé si le mail a disparu | Identique | — |
| `201 stored` + complétude | Identique, plus diffusion PubSub si le mail devient complet | Interne ([D14](001-01-decisions-architecture.md)) |
| ID comparé sans casse | Comparé exactement | Oui (EC-06) |

## Tests

Portés de [`RelayRoutesTest`](../../../api/tests/Http/RelayRoutesTest.php), avec `MAX_PART_SIZE` à 1024 octets comme dans [`AppTestCase`](../../../api/tests/Support/AppTestCase.php) (CI) :
- `testFullUploadFlow` : un mail à 3 pièces, dont la complétude évolue à chaque envoi jusqu'à `complete: true`, avec l'empreinte en majuscules ;
- `testWrongChecksumIsRejected` ;
- `testConflicts` : `too_large`, contenu différent, puis `already-stored` ;
- `testUnknownMessageOrPart` ;
- `testPartContentTypeAndSize` : `415`, `413` annoncé, `413` en cours de lecture ;
- `testPartOfAMessageDeletedDuringTheUploadIsNotKept`. Il est porté sur le modèle d'[`OnFirstReadStream`](../../../api/tests/Support/OnFirstReadStream.php) : un lecteur injecté supprime le mail au premier bloc. On vérifie `404`, l'absence du fichier et la ligne `[parts]`.

Portés de [`MessageRepositoryTest`](../../../api/tests/Integration/MessageRepositoryTest.php) : `testMarkPartStoredCompletesTheMessage` et `testMarkPartStoredAfterDeletionReturnsNull`.

Nouveaux :
- **Corps non lu**, en boîte noire avec Bandit sur un port libre : `already-stored`, `409` et `413` annoncé répondent sans attendre un corps annoncé de 8 Mio.
- **Envoi sans `Content-Length`** (transfert découpé) au-delà de la limite : `413` et aucun temporaire restant.
- **Suppression concurrente réelle** (`RealDbCase`, `:db_reel`) : un client envoie lentement, pendant qu'une tâche supprime le mail. Le résultat est `404` ou `201` puis suppression, jamais `500`, et aucun fichier ne reste.
- **Plantage entre `commit` et `mark_part_stored`** (exception injectée) : le fichier est présent et la pièce reste `pending`. Le rejeu du même envoi donne `201`.
- **PubSub** : la dernière pièce diffuse une seule fois, après le commit (vérifié par une seconde connexion). Une pièce qui laisse le mail incomplet ne diffuse rien. `already-stored` ne diffuse rien.
- **PartID à points** : `1.2.3` est routé et stocké sous `part-1.2.3`.
- **Rejeu à travers le proxy** : une pièce juste sous `API_MAX_ATTACHMENT_SIZE` de la préproduction (valeur de production relevée en [1.5](001-05-corpus-mime-de-reference.md), [3.9](003-09-release-proxy-tls-et-preproduction.md)) dans le rejeu de [4.11](004-11-compatibilite-sdk-et-parite.md).

## Critères d'acceptation

- [ ] Les cas portés de `RelayRoutesTest` et les cas de pièces de la suite de contrat passent contre Phoenix.
- [ ] Une pièce juste sous `API_MAX_ATTACHMENT_SIZE` de la préproduction passe par le proxy et ressort, via `GET /v1/messages/{id}` ([4.8](004-08-routes-developpeurs.md)), avec le même SHA-256.
- [ ] Aucun chemin d'erreur ne laisse de temporaire `.upload-*` (vérifié après chaque test du module).
- [ ] Le test de suppression concurrente est vert sur 50 exécutions consécutives.

## Points d'attention

- Deux envois simultanés de la même pièce avec des contenus différents peuvent laisser un fichier et une empreinte qui ne correspondent pas. C'était déjà vrai en V1. Le relais envoie les pièces d'un mail l'une après l'autre. Si un autre client apparaît, un verrou consultatif par (mail, pièce) autour de `commit` et `mark_part_stored` est la parade (à décider à ce moment-là).
- Le proxy ne doit pas mettre en tampon `/v1/messages*`, doit accepter au moins `API_MAX_ATTACHMENT_SIZE` + 1 Mio, et doit avoir des délais d'au moins 90 s ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Sinon une pièce de plus de 1 Mo reçoit un `413` HTML, que le relais prend pour un refus définitif.
- Le délai de lecture de Bandit doit couvrir une pièce de `API_MAX_ATTACHMENT_SIZE` sur une liaison lente, sans laisser une connexion à l'arrêt bloquer un processus indéfiniment (`read_timeout` fixé par E7 de [1.2](001-02-essais-de-faisabilite.md), repris en [3.9](003-09-release-proxy-tls-et-preproduction.md)).
- `already-stored` lit la complétude dans sa propre transaction. Une pièce stockée par un autre envoi entre les deux lectures rend une complétude un peu ancienne, sans effet pour le relais.
