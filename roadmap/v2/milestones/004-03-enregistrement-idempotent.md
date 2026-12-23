# Étape 4.3 — Enregistrement idempotent

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.2 — Validation et limites de taille](004-02-validation-et-limites-de-taille.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.6 — Rétention et maintenance](003-06-retention-et-maintenance.md) · **Taille** : L

## Objectif

`Amnesic.Messages.save/2` enregistre ou complète un mail en une transaction. Le résultat est le même que l'upsert MySQL de la V1 :
- même statut, `created`, `updated` ou `duplicate` ;
- même fusion entre version tronquée, résumé et version complète ;
- mêmes destinataires indexés, pièces annoncées et complétude.

Deux envois simultanés du même ID ne doivent jamais donner `500`. La réponse est `201` ou `200` avec `{id, status, complete, missing, too_large}`. Ensuite viennent la purge `max_messages` et, si le mail est complet, une diffusion PubSub après le commit, pour réveiller les `wait` de [4.9](004-09-attente-wait-et-since.md) ([D14](001-01-decisions-architecture.md)).

## Existant V1

[`MessageRepository::save`](../../../api/src/Persistence/MessageRepository.php), en une transaction :
- **`UPSERT_MESSAGE`** : `INSERT … ON DUPLICATE KEY UPDATE`. MySQL renvoie `rowCount` 1 (`created`), 2 (`updated`, la ligne a changé) ou 0 (`duplicate`). Seules ces colonnes peuvent changer (MSG-12, MSG-13, DAT-MSG-03 à 05) :
  - `truncated` est calculé **en premier**, sur l'ancienne ligne :
    - (a) résumé seul (ni `Text`, ni `HTML`, ni `Headers`) → drapeau inchangé ;
    - (b) nouvelle version tronquée alors que l'ancienne est complète et a un corps → le drapeau reste 0 ;
    - (c) sinon, le drapeau de la nouvelle version.
  - `text_body`, `html_body` et `headers` : si `new.truncated > truncated` (comparé au drapeau **déjà recalculé**, puisque MySQL applique les affectations dans l'ordre), `COALESCE(ancien, nouveau)` ; sinon `COALESCE(nouveau, ancien)`.
  - `return_path` prend la nouvelle valeur si elle n'est pas vide.
  - `message_date` vaut `COALESCE(nouveau, ancien)`.
  - Le libellé, `source_ip`, `payload`, le sujet et les adresses ne changent jamais après la création.
  - `Headers: {}` compte comme présent : un tel envoi n'est pas un résumé seul.
- **Forme stockée (DAT-MSG-07)** : listes d'adresses en JSON `[{"name": …, "address": …}]`, clés en minuscules, valeurs dans leur casse d'origine ; `headers` vaut `NULL` si la clé est absente, `{}` si l'objet est vide.
- **Séquences testées** ([`MessageRepositoryTest`](../../../api/tests/Integration/MessageRepositoryTest.php)) :

  | Séquence | Statut | Effet |
  |---|---|---|
  | tronqué → complet | `updated` | le complet remplace le corps, `truncated = 0` |
  | complet → tronqué | `duplicate` | rien ne change |
  | résumé → tronqué | `updated` | `truncated = 1` |
  | tronqué → résumé | `duplicate` | drapeau gardé |
  | même tronqué deux fois | `duplicate` | — |
  | résumé → complet | `updated` | corps ajouté |
  | complet → résumé | `duplicate` | rien d'effacé |

- **Destinataires (MSG-15)** :
  - To, Cc et Bcc, sans ReplyTo ;
  - adresses passées par `trim` + `mb_strtolower`, vides ignorées, coupées à 320, dédoublonnées ;
  - `INSERT IGNORE` à **chaque** envoi, même `duplicate`.
- **Pièces annoncées (MSG-16, `UPSERT_PART`)** :
  - upsert par (mail, PartID), avec `too_large` si `Size > max_attachment_size`, sinon `pending` ;
  - un renvoi met à jour kind, file_name, content_type et content_id ;
  - une pièce `stored` garde sa taille et son état ;
  - une pièce non stockée prend la nouvelle taille et le nouvel état : une limite relevée fait passer `too_large` → `pending`, une limite abaissée `pending` → `too_large` (DAT-MSG-10) ;
  - une pièce absente du renvoi n'est pas supprimée.
- **Complétude (MSG-17, `refreshCompletion`)** :
  - `missing` = PartID `pending`, `too_large` = PartID `too_large`, triés par `id` ;
  - `completed_at = COALESCE(completed_at, NOW(6))` si rien ne manque, sinon `NULL`.
- **Action ([`CreateMessageAction.php`](../../../api/src/Action/CreateMessageAction.php))** :
  - libellé = en-tête `Mailpit-Label` (vide → `NULL`), coupé à 255 ;
  - `source_ip` = IP du filtre ;
  - réponse `201` si `created`, sinon `200`, avec le corps `{"id", "status", "complete", "missing", "too_large"}` et les PartID en chaînes (MSG-18) ;
  - après `created` et si `max_messages > 0`, `prune()` supprime au plus 200 mails (MSG-19). Une erreur y est journalisée (`[prune] purge des anciens mails impossible : …`, `[prune] fichiers de %s pas tous effacés`) et ne fait jamais échouer la requête.
- **`received_at`** vient de l'horloge MySQL (EC-11).

## Travail à réaliser

1. **`Amnesic.Messages.save(%Amnesic.Ingest.Message{}, opts)`**. Les options sont `:label`, `:source_ip`, `:payload` et `:max_part_size` (`API_MAX_ATTACHMENT_SIZE`). `now` vient de `Amnesic.Clock`. Dans un `Repo.transaction/1` :
   1. `INSERT … ON CONFLICT (public_id) DO NOTHING RETURNING id`, via `Repo.insert_all(Message, [ligne], on_conflict: :nothing, conflict_target: :public_id, returning: [:id])`. Une ligne renvoyée veut dire `created`. Si une transaction concurrente insère le même ID, PostgreSQL attend son issue avant de conclure au conflit.
   2. Sans ligne renvoyée : `SELECT … FROM messages WHERE public_id = $1 FOR UPDATE`. La ligne est fusionnée en Elixir (point 2). On fait un `UPDATE` seulement si la ligne fusionnée diffère de l'ancienne (`updated`), sinon rien (`duplicate`). Si le `SELECT` ne trouve rien (mail supprimé entre-temps par la purge), toute la transaction est rejouée une fois.
   3. Destinataires, pièces et complétude dans la même transaction (points 4 à 6).
2. **`Amnesic.Messages.Merge`**, module pur : `merge(ancienne, entrante)` → `{:changed, changements}` ou `:unchanged`.
   - Il applique les règles (a), (b) et (c), puis le choix des corps en comparant le drapeau de l'entrée au drapeau **recalculé**.
   - Ensuite `return_path` et `message_date`. Aucune autre colonne n'est touchée.
   - La comparaison porte sur des valeurs déjà nettoyées et coupées par [4.2](004-02-validation-et-limites-de-taille.md) : 16 777 215 octets, coupes en points de code.
   - `headers` est comparé en tant que map décodée (`jsonb` ne garde ni l'ordre ni les doublons), et `nil` est distinct de `%{}`.
   - Les dates sont comparées par `DateTime.compare/2` à la microseconde.
3. **Colonnes à la création** :
   - `public_id`, `message_id`, `from_name`, `from_address` ;
   - `to_addresses`, `cc_addresses`, `bcc_addresses`, `reply_to`, `tags`, `headers`, `payload` (`jsonb`). Les listes d'adresses gardent la forme V1 `[{"name", "address"}]` et la casse reçue : seule la table des destinataires est en minuscules ;
   - `subject`, `snippet`, `text_body`, `html_body`, `return_path`, `message_date` ;
   - `size`, `attachments`, `smtp_username` ;
   - `relay_label`, `created_at` (= `Created`), `received_at` (= `now`, EC-11), `source_ip`, `truncated`.
4. **Libellé ([D18](001-01-decisions-architecture.md), EC-08)** : `AmnesicWeb.RelayLabel.from_conn/1`, partagée avec [4.5](004-05-ping-de-sante.md).
   - Elle prend `Relay-Label` s'il est présent et non vide, sinon `Mailpit-Label` (règle proposée par EC-08, à confirmer).
   - Plusieurs valeurs d'un même en-tête sont jointes par `, `, comme `getHeaderLine`.
   - Le libellé est nettoyé ([4.2](004-02-validation-et-limites-de-taille.md)), coupé à 255 points de code, et vide → `nil`.
   - Il n'est écrit qu'à la création. Il est distinct du libellé du jeton (`conn.assigns.relay_token_label`, [4.1](004-01-authentification-du-relais.md)).
5. **Destinataires** :
   - To + Cc + Bcc ([D11](001-01-decisions-architecture.md)) passés par `Amnesic.Mail.Address.normalize/1` ([3.3](003-03-objets-valeur-et-parseurs.md)) ;
   - vides ignorés, coupés à 320 points de code, `Enum.uniq/1` ;
   - `insert_all(MessageRecipient, …, on_conflict: :nothing)` à chaque envoi, comme en V1, même `duplicate`.

   C'est cet index qui donne aux jetons et au Dashboard la visibilité par Bcc ([4.6](004-06-jetons-et-portee.md)).
6. **Pièces et complétude** :
   - Les pièces passent par `insert_all(Part, lignes, conflict_target: [:message_id, :part_id], on_conflict: requête)`. La requête met à jour kind, file_name, content_type et content_id. `size` et `status` sont gardés par `CASE WHEN parts.status = 'stored' …` avec `EXCLUDED`. En PostgreSQL, toutes les expressions du `SET` lisent l'ancienne ligne : l'ordre des affectations de la V1 ne compte plus.
   - `Amnesic.Messages.refresh_completion(message_id, now)`, partagée avec [4.4](004-04-reception-des-pieces.md), lit les pièces `ORDER BY id`, calcule `missing` et `too_large`, met à jour `completed_at` (`COALESCE(completed_at, $now)` ou `NULL`), et rend aussi `became_complete?`.
7. **Diffusion PubSub ([D14](001-01-decisions-architecture.md))** :
   - Elle a lieu **après** le retour de `Repo.transaction/1`, jamais dedans.
   - Elle est faite si le mail est complet et que l'enregistrement est `created` ou `updated`, ou si `became_complete?` est vrai.
   - Appel : `Phoenix.PubSub.broadcast(Amnesic.PubSub, "messages:complete", {:message_complete, %{id: public_id, recipients: adresses}})`. Le sujet et la forme du message sont fixés ici et repris par [4.9](004-09-attente-wait-et-since.md). Une diffusion de trop est sans danger, car l'attente relit la base.
   - Un mail sans pièce réveille donc un `wait` dès ce `POST`, sans attendre [4.4](004-04-reception-des-pieces.md).
8. **Action `AmnesicWeb.Relay.MessageController.create/2`** : enchaîne [4.2](004-02-validation-et-limites-de-taille.md), `save/2`, la diffusion, puis la purge, et renvoie `201` ou `200` avec le corps V1.
9. **Purge** : après `created`, si `API_MAX_MESSAGES > 0`, la purge est faite hors transaction :
   - appel de `Amnesic.Messages.prune(max, 200)` ([3.6](003-06-retention-et-maintenance.md)). Les pièces, leur contenu (`part_contents`) et les destinataires partent par les cascades de [3.4](003-04-schema-postgresql.md) : il n'y a plus rien à effacer hors de la base ([3.5](003-05-pieces-jointes-en-postgresql.md)) ;
   - toute exception est interceptée et journalisée avec la ligne V1 `[prune] purge des anciens mails impossible : …`, ajoutée à `Amnesic.Log`. La ligne V1 sur les fichiers pas tous effacés n'a plus d'objet et n'est pas portée ;
   - la réponse n'en dépend jamais.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `201 created`, `200 updated` ou `duplicate` (MSG-18) | Identique | — |
| Table de fusion (MSG-12, MSG-13) | Identique, calculée en Elixir | — |
| Course de deux envois : l'upsert MySQL encaisse | `ON CONFLICT DO NOTHING` puis `FOR UPDATE`, jamais de `500` | — |
| Destinataires To, Cc et Bcc, en minuscules, à chaque envoi (MSG-15) | Identique | — |
| Pièces annoncées et pièce `stored` protégée (MSG-16) | Identique | — |
| Complétude et `completed_at` (MSG-17) | Identique, horodatage par `Amnesic.Clock` | — |
| Purge `max_messages` après `created`, jamais bloquante (MSG-19) | Identique ; pièces et contenus supprimés en cascade, dans la même transaction | — |
| `Mailpit-Label` seul | `Relay-Label` ou `Mailpit-Label` | Oui (EC-08, [D18](001-01-decisions-architecture.md)) |
| `ABC` et `abc` désignent le même mail | Deux mails distincts | Oui (EC-06, [D6](001-01-decisions-architecture.md)) |
| `received_at` à l'heure de MySQL | Heure de l'application, UTC | Oui (EC-11) |
| U+0000 stocké | Retiré avant écriture | Oui (EC-07) |
| `payload` et `source_ip` gardés | Identique ; l'enveloppe SMTP reste dans la file du relais ([7.3](007-03-file-d-attente-postgresql.md)) et n'est jamais envoyée à l'API | — ([D12](001-01-decisions-architecture.md)) |
| Aucun signal aux `wait` (boucle SQL) | Diffusion PubSub après commit | Interne ([D14](001-01-decisions-architecture.md)) |

## Tests

Portés de [`MessageRepositoryTest`](../../../api/tests/Integration/MessageRepositoryTest.php) (`DataCase`, CI) :
- `testSaveCreatesMessageWithoutParts` ;
- `testSameMessageTwiceIsDuplicate` ;
- `testSummaryThenFullMessageIsUpdated` ;
- `testTruncatedThenFullMessageReplacesTheBody` ;
- `testTruncatedVersionNeverReplacesTheFullBody` ;
- `testSummaryThenTruncatedMessageIsTruncated` ;
- `testSummaryAfterTruncatedMessageKeepsTheFlag` ;
- `testPartsPendingAndTooLarge` ;
- `testResendKeepsStoredParts` ;
- `testCompletionIsResetWhenANewPartIsAnnounced` ;
- les cas de destinataires de `testRecipientsAndCountByAddress`.

Portés de [`RelayRoutesTest`](../../../api/tests/Http/RelayRoutesTest.php) : `testCreatedThenDuplicate` et `testRetentionDeletesOldMessagesAndFiles` (`max_messages = 2` : le troisième mail supprime le premier, ses pièces et leur contenu ; aucune ligne de `part_contents` ne reste sans pièce).

Nouveaux :
- **`Merge`** : table complète des 4 états de départ (aucun, résumé, tronqué, complet) croisés avec les 3 entrées (résumé, tronqué, complet). Propriété d'idempotence : fusionner deux fois la même entrée donne `:unchanged`.
- **Concurrence réelle** (`RealDbCase`, étiquette `:db_reel`, aide `concurrently/2` de [001-06](001-06-socle-elixir-et-ci.md)) :
  - 20 tâches envoient le même ID en même temps : exactement un `created`, aucune exception, une seule ligne, aucun destinataire en double ;
  - une version tronquée et une version complète envoyées en même temps : la ligne finale est complète, quel que soit l'ordre.
- **Suppression entre le conflit et le `SELECT`** (fonction injectée) : la transaction est rejouée et donne `created`.
- **Casse** : `ABC` puis `abc` donnent deux lignes (EC-06).
- **U+0000** dans le sujet, un en-tête et une clé inconnue : `201`, et rien de stocké n'en contient.
- **Horloge** : `received_at` et `completed_at` égalent l'horloge figée.
- **Libellés** : les quatre combinaisons de `Relay-Label` et `Mailpit-Label`, plus un libellé de 300 caractères coupé à 255.
- **PubSub** (`RealDbCase`) :
  - un mail sans pièce est diffusé, et au moment de la réception une seconde connexion voit déjà la ligne (preuve du « après commit ») ;
  - un mail avec une pièce `pending` n'est pas diffusé ;
  - un `duplicate` n'est pas diffusé ;
  - un `wait` réveillé par un `POST` de mail sans pièce répond avant le repli de 5 s (test partagé avec [4.9](004-09-attente-wait-et-since.md)).
- **Purge en échec** (fonction injectée qui lève) : `201` et une ligne `[prune]`.
- **Pas de purge par l'âge** (intention de `MaintenanceRoutesTest`, renvoyée ici par [3.6](003-06-retention-et-maintenance.md)) : Scheduler désactivé, mails de plus de 7 jours présents, `API_MAX_MESSAGES` assez grand. Un `POST /v1/messages` ne supprime aucun mail : une requête du relais ne purge que selon `max_messages`, jamais selon l'âge.
- **Limite des pièces changée** : une pièce `too_large` redevient `pending` quand un renvoi arrive avec une limite relevée, et une pièce `pending` passe `too_large` avec une limite abaissée. Une pièce `stored` ne bouge pas.
- **Relais en clair** (test de [3.2](003-02-https-en-tetes-et-ip-cliente.md) renforcé) : `POST http://…/v1/messages` donne `403` et la table `messages` reste vide.
- **Suite de contrat** : `relay/messages.test.ts` passe contre Phoenix et entre dans la liste de `contract-phoenix` ([4.1](004-01-authentification-du-relais.md), point 12).

## Critères d'acceptation

- [ ] Les sept séquences de fusion donnent le statut et l'effet de la V1.
- [ ] Le test de concurrence à 20 tâches est vert en CI, sur 50 exécutions consécutives dans le job `:db_reel`.
- [ ] Aucune diffusion PubSub n'a lieu dans une transaction (revue, plus le test « seconde connexion »).
- [ ] La purge ne fait jamais échouer un `POST /v1/messages`.
- [ ] La règle EC-08 est confirmée ou corrigée dans le registre de [001-03](001-03-specification-du-contrat-v1.md).

## Points d'attention

- `SELECT … FOR UPDATE` sur une ligne absente ne verrouille rien. Sans l'étape 1, deux `INSERT` concurrents finissent en violation d'unicité, donc en `500`.
- `ON CONFLICT DO UPDATE … WHERE` ne renvoie aucune ligne quand rien ne change : on ne peut pas s'en servir pour distinguer `updated` et `duplicate`. D'où la fusion en Elixir.
- Le niveau d'isolation reste `READ COMMITTED` (défaut de PostgreSQL). Chaque instruction voit les commits précédents, ce qui fait marcher l'étape 2 après un conflit.
- Comparer deux corps de 16 Mio coûte peu, comparé à leur transfert. En revanche, ne pas relire les corps quand l'entrée est un résumé seul : le `SELECT` peut exclure `text_body` et `html_body` dans ce cas.
- Le relais traite `400`, `413`, `415` et `422` comme des refus définitifs, et tout le reste comme passager ([`relay/src/ApiClient.php`](../../../relay/src/ApiClient.php)). Une erreur de base inattendue donne donc un rejeu, pas une perte. Elle doit rester exceptionnelle et journalisée.
