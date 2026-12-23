# Étape 4.4 — Réception des pièces

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1 — Authentification du relais](004-01-authentification-du-relais.md), [4.3 — Enregistrement idempotent](004-03-enregistrement-idempotent.md), [3.5 — Pièces jointes en PostgreSQL](003-05-pieces-jointes-en-postgresql.md) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour les essais en préproduction · **Taille** : M

## Objectif

`POST /v1/messages/{id}/part/{partId}` reçoit le contenu d'une pièce annoncée par [4.3](004-03-enregistrement-idempotent.md). Le corps est lu par blocs de 1 Mio, avec la taille et le SHA-256 calculés au fil de l'eau (`Amnesic.PartStore.receive/2`, [3.5](003-05-pieces-jointes-en-postgresql.md)). Puis l'action :
- compare l'empreinte calculée à celle de `X-Content-SHA256` ;
- dans une seule transaction qui verrouille la ligne du mail, écrit le contenu dans `part_contents`, marque la pièce `stored` et recalcule la complétude du mail (`Amnesic.PartStore.put/5`) ;
- si le mail devient complet, diffuse après le commit ([D14](001-01-decisions-architecture.md)).

Codes, textes et ordre des contrôles restent ceux de la V1, que le relais classe en refus passagers ou définitifs (PART-05). L'API n'écrit plus aucun fichier : ni temporaire, ni dossier par mail, ni chemin en base ([D24](001-01-decisions-architecture.md)).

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
8. La copie du corps dans un fichier temporaire dépasse la limite pendant la lecture : même `413`.
9. Empreinte différente du contenu reçu : le temporaire est supprimé, le journal reçoit `[parts] %s/%s : empreinte différente (contenu abîmé en route ?)`, et la réponse est `422 {"error":"empreinte SHA-256 différente du contenu reçu"}`.
10. Renommage du fichier à sa place, puis `markPartStored` dans une transaction : `SELECT … FOR UPDATE` sur le mail, mise à jour de la pièce (`status`, `size` réelle, `sha256`, chemin, `stored_at`), recalcul de la complétude (PART-04). Si le mail ou la pièce n'existe plus, le fichier est effacé ; le journal reçoit `[parts] %s/%s : mail supprimé pendant l'envoi de la pièce, fichier effacé` (ou `… fichier pas effacé (le nettoyage le retirera)`), et la réponse est `404 {"error":"pièce inconnue : le mail a été supprimé pendant l'envoi"}`.
11. Succès : `201 {"status":"stored","id","part","complete","missing","too_large"}`.

Le fichier est sur le disque avant la mise à jour de la base. Un plantage entre les deux laisse un orphelin, que le nettoyage retire (DAT-PART-06). Le relais traite `409`, `413` et `415` comme définitifs, et `404`, `422` et les `5xx` comme passagers ([`relay/src/ApiClient.php`](../../../relay/src/ApiClient.php)).

## Travail à réaliser

1. **Route** `post "/messages/:id/part/:part_id"` dans le pipeline `:relay` ([4.1](004-01-authentification-du-relais.md)), vers `AmnesicWeb.Relay.PartController.create/2`. Les points de `1.2.3` restent dans le segment `:part_id` (à vérifier avec le routeur Phoenix, test dédié).
2. **Contrôles avant lecture**, dans l'ordre V1 :
   - `MessageId.valid?/1` et `PartId.valid?/1` ([3.3](003-03-objets-valeur-et-parseurs.md)) ;
   - type lu sur le premier `content-type` (découpe à `;`, `trim`, minuscules) ;
   - en-tête `x-content-sha256` passé par `String.trim/1` et `String.downcase/1`, puis `~r/\A[0-9a-f]{64}\z/`.
3. **`Amnesic.Messages.find_part(public_id, part_id)`** → `%{message_pk, status, sha256}` ou `nil`. L'ID est comparé exactement ([D6](001-01-decisions-architecture.md), EC-06). Ensuite :
   - `too_large` donne `409` ;
   - `stored` donne `409` si l'empreinte diffère. Si elle est égale (`Plug.Crypto.secure_compare/2`), la réponse est `200 already-stored` avec `Amnesic.Messages.completion/1`, sans toucher au corps.
4. **Limite annoncée** : `Content-Length` supérieur à `API_MAX_ATTACHMENT_SIZE` ([3.1](003-01-projet-configuration-et-journal.md)) donne `413` avec le texte V1, avant toute lecture.
5. **Lecture en flux** : `Amnesic.PartStore.receive(lecteur, API_MAX_ATTACHMENT_SIZE)` ([3.5](003-05-pieces-jointes-en-postgresql.md)).
   - Le lecteur appelle `Plug.Conn.read_body(conn, length: 1_048_576, read_length: 1_048_576, read_timeout: …)`. Il transporte le `conn` comme état (`{:more | :ok, bloc, conn}`), et `receive` rend le `conn` final : c'est lui qui sert à répondre. Si l'interface de 3.5 ne prévoit pas cet état, elle est ajustée ici. Le traitement d'un `conn` périmé par Bandit est à vérifier.
   - `{:error, :too_large}` donne `413` avec le texte V1 ; rien n'est gardé, et le lecteur n'est plus appelé.
   - Une erreur du lecteur (client parti, délai de lecture dépassé) donne la ligne nouvelle `[parts] %s/%s : lecture interrompue : <raison>` et la fermeture de la connexion, comme le corps interrompu de [4.2](004-02-validation-et-limites-de-taille.md). Si une réponse part, ce n'est jamais `409`, `413` ni `415`, que le relais tient pour définitifs.
   - Succès : `{:ok, upload, conn}`. Le contenu reste en mémoire jusqu'à l'écriture, borné par `API_MAX_ATTACHMENT_SIZE` (budget mesuré par E3 de [1.2](001-02-essais-de-faisabilite.md)).
6. **Écriture** : `Amnesic.PartStore.put(message_pk, part_id, upload, empreinte_annoncée, on_stored)` ([3.5](003-05-pieces-jointes-en-postgresql.md)).
   - `{:error, :sha256_mismatch}` : ligne V1 `[parts] %s/%s : empreinte différente (contenu abîmé en route ?)`, puis `422 {"error":"empreinte SHA-256 différente du contenu reçu"}`. Aucune transaction n'est ouverte, rien n'est écrit.
   - `on_stored` appelle `Amnesic.Messages.refresh_completion/2` de [4.3](004-03-enregistrement-idempotent.md) avec `now` de `Amnesic.Clock`, dans la transaction de `put`. Celle-ci verrouille la ligne du mail (`SELECT … FOR UPDATE`), passe la pièce en `stored` avec sa taille réelle, son `sha256` et `stored_at`, écrit `part_contents` et recalcule la complétude : tout ou rien. `on_stored` rend aussi `became_complete?`.
   - `{:error, :gone}` (mail ou pièce disparus) : ligne `[parts] %s/%s : mail supprimé pendant l'envoi de la pièce`, texte V1 sans sa fin sur le fichier ([3.5](003-05-pieces-jointes-en-postgresql.md), point 10), puis `404 {"error":"pièce inconnue : le mail a été supprimé pendant l'envoi"}`. Rien ne reste à effacer.
   - Erreur de PostgreSQL (base arrêtée, disque plein) : l'exception remonte et donne `500 {"message":"500 Internal Server Error"}`, comme toute erreur imprévue ([3.1](003-01-projet-configuration-et-journal.md)). Le relais réessaie.
7. **Succès** :
   - après le commit, et seulement si `became_complete?`, diffusion sur le sujet `messages:complete` avec la forme fixée en [4.3](004-03-enregistrement-idempotent.md) ;
   - réponse `201` avec le corps V1.
8. **Journal** : les lignes `[parts]` sont ajoutées à `Amnesic.Log` ([3.1](003-01-projet-configuration-et-journal.md)). Le contenu et l'empreinte annoncée n'y figurent jamais. L'ID et le PartID, oui, comme en V1.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| Ordre `404` (forme), `415`, `422` (en-tête), `404`, `409`, `413` | Identique | — |
| Empreinte en majuscules ou entourée d'espaces acceptée | Identique | — |
| `200 already-stored` sans lire le corps | Identique | — |
| `413` annoncé ou en cours de lecture, texte sans `max_body_size` | Identique | — |
| `422` sur empreinte différente, rien gardé | Identique | — |
| Fichier écrit avant la base, orphelin retiré plus tard (DAT-PART-06) | Contenu, état et complétude dans une seule transaction : ni orphelin ni nettoyage | Exploitation (README) |
| Verrou de la ligne du mail pendant la complétude (PART-04) | Identique | — |
| `404` si le mail a disparu pendant l'envoi | Identique ; rien n'est écrit, ligne `[parts]` sans sa fin sur le fichier | Exploitation (journal) |
| `201 stored` + complétude | Identique, plus diffusion PubSub si le mail devient complet | Interne ([D14](001-01-decisions-architecture.md)) |
| ID comparé sans casse | Comparé exactement | Oui (EC-06) |

## Tests

Portés de [`RelayRoutesTest`](../../../api/tests/Http/RelayRoutesTest.php), avec `MAX_PART_SIZE` à 1024 octets comme dans [`AppTestCase`](../../../api/tests/Support/AppTestCase.php) (CI) :
- `testFullUploadFlow` : un mail à 3 pièces, dont la complétude évolue à chaque envoi jusqu'à `complete: true`, avec l'empreinte en majuscules ;
- `testWrongChecksumIsRejected` ;
- `testConflicts` : `too_large`, contenu différent, puis `already-stored` ;
- `testUnknownMessageOrPart` ;
- `testPartContentTypeAndSize` : `415`, `413` annoncé, `413` en cours de lecture ;
- `testPartOfAMessageDeletedDuringTheUploadIsNotKept`, sur le modèle d'[`OnFirstReadStream`](../../../api/tests/Support/OnFirstReadStream.php) : un lecteur injecté supprime le mail au premier bloc. On vérifie `404`, l'absence de ligne dans `part_contents` et la ligne `[parts]`.

Portés de [`MessageRepositoryTest`](../../../api/tests/Integration/MessageRepositoryTest.php) : `testMarkPartStoredCompletesTheMessage` et `testMarkPartStoredAfterDeletionReturnsNull`, sur `PartStore.put/5` avec le `on_stored` de cette étape : la dernière pièce rend le mail complet ; après suppression du mail, `{:error, :gone}`. Les tests propres à `put/5` (empreinte, remplacement, cascade) sont en [3.5](003-05-pieces-jointes-en-postgresql.md).

Nouveaux :
- **Corps non lu**, en boîte noire avec Bandit sur un port libre : `already-stored`, `409` et `413` annoncé répondent sans attendre un corps annoncé de 8 Mio.
- **Envoi sans `Content-Length`** (transfert découpé) au-delà de la limite : `413`, et aucune ligne dans `part_contents`.
- **Suppression concurrente réelle** (`RealDbCase`, `:db_reel`) : un client envoie lentement, pendant qu'une tâche supprime le mail. Le résultat est `404`, ou `201` puis suppression, jamais `500`, et aucune ligne de `part_contents` ne reste.
- **Échec dans la transaction** (exception levée par `on_stored`) : réponse `500`, pièce toujours `pending`, aucun contenu. Le rejeu du même envoi donne `201`.
- **Même pièce envoyée deux fois en même temps**, avec deux contenus (`:db_reel`) : quel que soit l'ordre, `parts.sha256` égale `encode(sha256(data), 'hex')` de `part_contents` à la fin.
- **PubSub** : la dernière pièce diffuse une seule fois, après le commit (vérifié par une seconde connexion). Une pièce qui laisse le mail incomplet ne diffuse rien. `already-stored` ne diffuse rien.
- **PartID à points** : `1.2.3` est routé et rangé avec `part_id = '1.2.3'`.
- **Rejeu à travers le proxy** : une pièce juste sous `API_MAX_ATTACHMENT_SIZE` de la préproduction (valeur de production relevée en [1.5](001-05-corpus-mime-de-reference.md), [3.9](003-09-release-proxy-tls-et-preproduction.md)) dans le rejeu de [4.11](004-11-compatibilite-sdk-et-parite.md).

## Critères d'acceptation

- [ ] Les cas portés de `RelayRoutesTest` sont verts ; `relay/parts.test.ts` de la suite de contrat passe contre Phoenix et entre dans la liste de `contract-phoenix` ([4.1](004-01-authentification-du-relais.md), point 12).
- [ ] Une pièce juste sous `API_MAX_ATTACHMENT_SIZE` de la préproduction passe par le proxy : lue par `psql`, sa ligne de `parts` est `stored` avec sa taille, et `sha256(data)`, calculé par PostgreSQL sur `part_contents`, égale le `sha256sum` de l'original (lecture par `GET /v1/messages/{id}` vérifiée en [4.8](004-08-routes-developpeurs.md)).
- [ ] Après chaque test du module, aucune ligne de `part_contents` n'existe sans pièce `stored`, et chaque `parts.sha256` égale l'empreinte de son contenu.
- [ ] Le test de suppression concurrente est vert sur 50 exécutions consécutives.
- [ ] Aucune écriture de fichier par cette route (contrôle de [3.5](003-05-pieces-jointes-en-postgresql.md)).

## Points d'attention

- **Deux envois de la même pièce** avec des contenus différents : en V1, le fichier et l'empreinte en base pouvaient ne plus correspondre. En V2, contenu et empreinte sont écrits dans la même transaction, sous le verrou du mail : le dernier envoi l'emporte et les deux restent d'accord. Le relais envoie de toute façon les pièces d'un mail l'une après l'autre.
- **Proxy** : il ne doit pas mettre en tampon `/v1/messages*`, doit accepter au moins `API_MAX_ATTACHMENT_SIZE` + 1 Mio, et doit avoir des délais d'au moins 90 s ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Sinon une pièce de plus de 1 Mo reçoit un `413` HTML, que le relais prend pour un refus définitif.
- **Délai de lecture** : celui de Bandit doit couvrir une pièce de `API_MAX_ATTACHMENT_SIZE` sur une liaison lente, sans laisser une connexion à l'arrêt bloquer un processus indéfiniment (`read_timeout` fixé par E7 de [1.2](001-02-essais-de-faisabilite.md), repris en [3.9](003-09-release-proxy-tls-et-preproduction.md)).
- **Mémoire** : une pièce est en mémoire de la BEAM, puis copiée par Postgrex et par PostgreSQL. E3 mesure le pic pour 8 Mio ; au-delà du budget, le repli en blocs de 1 Mio de [3.5](003-05-pieces-jointes-en-postgresql.md) s'applique sans changer cette route. Pendant la vidange de [9.4](009-04-observation-et-vidange.md), deux relais peuvent envoyer une pièce en même temps.
- **WAL** : chaque pièce écrite passe par le journal de PostgreSQL ; sa place est réglée en [2.4](002-04-serveur-postgresql.md).
- `already-stored` lit la complétude dans sa propre transaction. Une pièce rangée par un autre envoi entre les deux lectures rend une complétude un peu ancienne, sans effet pour le relais.
