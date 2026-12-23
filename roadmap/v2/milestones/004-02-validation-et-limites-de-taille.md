# Étape 4.2 — Validation et limites de taille

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1 — Authentification du relais](004-01-authentification-du-relais.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md) · **Taille** : L

## Objectif

`POST /v1/messages` lit son corps avec une borne, puis refuse ce qui doit l'être avec les codes et les textes exacts de la V1 (`400`, `413`, `415`, `422`). Le JSON Mailpit accepté devient une structure Elixir déjà nettoyée et coupée, prête pour l'upsert de [4.3](004-03-enregistrement-idempotent.md). Rien de ce qui est accepté ne doit provoquer de `500` à l'écriture : le relais rejouerait ce `500` sans fin. Le validateur est fait de fonctions pures, testées sans base. La lecture bornée et la mesure de profondeur servent aussi au ping de [4.5](004-05-ping-de-sante.md).

## Existant V1

**Ordre de [`CreateMessageAction.php`](../../../api/src/Action/CreateMessageAction.php)** :
1. Le type, `strtolower(trim(explode(';')[0]))`, doit valoir `application/json`. Sinon : `415 {"error":"Content-Type application/json attendu"}`.
2. Si `(int) Content-Length > max_body_size` : `413 {"error":"corps de requête trop volumineux","max_body_size":N}`, sans lire le corps.
3. La lecture est bornée à `max_body_size + 1` octets. Au-delà, même `413`.
4. Corps vide alors que `Content-Length > 0` : `413` spécial « limite post_max_size de PHP ? » (MSG-03).
5. `json_decode(…, true, 32)` échoue : `400 {"error":"JSON invalide"}`. Une chaîne UTF-8 invalide ou une demi-paire UTF-16 (`\ud800`) échoue aussi ici.
6. `Message::fromArray` échoue : `422` avec le message de l'exception.

**Profondeur** : mesurée avec PHP 8.3, `json_decode` à profondeur 32 accepte au plus 31 objets ou listes imbriqués (`[]` compte déjà pour 2). Il refuse 32 niveaux vides comme 32 niveaux contenant un scalaire.

**Messages `422`** de [`Message.php`](../../../api/src/Mailpit/Message.php) et [`Part.php`](../../../api/src/Mailpit/Part.php), relevés par [`MessageTest`](../../../api/tests/Unit/Mailpit/MessageTest.php) (30 cas) et [`PartTest`](../../../api/tests/Unit/Mailpit/PartTest.php) (16 cas invalides) :
- `le corps doit être un objet JSON` (aussi pour `{}`, que PHP décode en tableau vide, donc en liste) ;
- `champ « ID » manquant ou invalide` ; `champ « Created » manquant` ; `champ « Created » : date invalide` ; `champ « Date » : date invalide` ;
- `champ « <Clé> » : texte attendu`, pour MessageID, Subject, Username, Snippet, ReturnPath, Text et HTML ;
- `champ « Size » : entier positif attendu` ; `champ « Attachments » : entier positif attendu` ;
- `champ « From » : adresse invalide` ; `champ « To » : liste attendue` ; idem pour Cc, Bcc et ReplyTo. Un élément de la liste qui n'est pas une adresse donne `champ « To » : adresse invalide` (idem pour les trois autres) ;
- `champ « Tags » : liste attendue` ; `champ « Tags » : liste de textes attendue` ;
- `champ « Headers » : objet attendu` ; `champ « Headers.<Nom> » : liste attendue` ; `… : liste de textes attendue` ;
- `champ « Parts » : liste attendue` ; `champ « Parts » : 1000 pièces au maximum` ; `champ « Parts » : PartID « 2 » en double` ;
- `champ « Parts[i] » : objet attendu`, puis pour chaque pièce : `… « PartID » manquant ou invalide`, `… « Kind » doit valoir attachment ou inline`, `… « Size » doit être un entier positif`, `… « FileName » doit être un texte` (idem ContentType et ContentID) ;
- `champ « Truncated » : booléen attendu`.

**Règles (MSG-05 à MSG-07)** :
- L'ID suit `^[A-Za-z0-9_-]{1,64}$` et le PartID `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$`.
- `Size` et `Attachments` acceptent un entier ou un flottant ≥ 0, tronqué (`12.7` → 12). Absents, ils valent 0.
- La `Size` d'une pièce doit être un entier strict.
- `FileName`, `ContentType` et `ContentID` sont coupés à 255 caractères.
- `Text` ou `HTML` absent ou `null` veut dire : ne rien écraser.
- `Headers: null` donne `NULL`, `{}` donne `{}`.
- `Truncated` est un booléen strict ; absent ou `null`, il vaut `false`.
- `Date` vide, `null` ou commençant par `0001-01-01` (date zéro de Go) : pas de date.
- `Created` et `Date` passent par `new DateTimeImmutable()`, qui accepte aussi `now`, `+1 day` ou `@1700000000`.
- Les clés inconnues sont gardées dans `payload`.

**Coupes** de [`MessageRepository::save`](../../../api/src/Persistence/MessageRepository.php) (MSG-14), en caractères (`mb_substr`) :

| Champ | Limite |
|---|---|
| `message_id`, `subject` | 998 |
| `snippet` | 1000 |
| `from_name`, `smtp_username` (vide → `NULL`) | 255 |
| `from_address`, `return_path` | 320 |

Le texte et le HTML sont coupés à 16 777 215 octets (`MEDIUMTEXT`), sans couper un caractère.

**`payload`** : le JSON reçu, tel quel. S'il contient `Text`, `HTML` ou `Headers`, ces clés sont retirées et le reste est réencodé (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`).

## Travail à réaliser

1. **Lecture bornée : `AmnesicWeb.BoundedBody.read(conn, max_bytes)`** → `{:ok, binaire, conn}`, `{:too_large, conn}` ou `{:error, raison, conn}` :
   - un `Content-Length` annoncé supérieur à `max_bytes` donne `:too_large` sans lire ;
   - sinon, la fonction boucle sur `Plug.Conn.read_body(conn, length: …, read_length: 1_048_576, read_timeout: …)` jusqu'à `max_bytes + 1` octets au plus. Par défaut, Plug prend `length: 8_000_000`, `read_length: 1_000_000` et `read_timeout: 15_000` : les trois sont passés explicitement (prise en compte par Bandit à vérifier) ;
   - le cas sans `Content-Length` (transfert découpé) est couvert par la même borne ;
   - si la lecture est interrompue (client parti, corps plus court que son `Content-Length`), le journal reçoit `[messages] lecture du corps interrompue : <raison>` et la connexion est fermée sans réponse métier. Avec Bandit, ce cas donne une attente jusqu'au délai de lecture, puis une erreur (à vérifier). La réponse exacte est à trancher ici (décision ouverte du jalon). Une contrainte s'impose déjà : ce ne doit jamais être un code que le relais tient pour définitif (`400`, `413`, `415` ou `422` sur cette route, voir `PERMANENT_MESSAGE_ERRORS` dans [`relay/src/ApiClient.php`](../../../relay/src/ApiClient.php)). Une coupure réseau ou un `408` le font réessayer, sans perdre le mail.
2. **Ordre de l'action** `AmnesicWeb.Relay.MessageController.create/2` :
   1. `415` ;
   2. `413` sur le `Content-Length` annoncé ;
   3. lecture bornée, puis `413` ;
   4. profondeur, puis `400` ;
   5. décodage, puis `400` ;
   6. validation, puis `422` ;
   7. nettoyage et coupes ;
   8. [4.3](004-03-enregistrement-idempotent.md).

   Pour le `415`, le type est lu sur le premier en-tête `content-type`, avec la même découpe qu'en V1. Le `413` porte `max_body_size` = `API_MAX_BODY_SIZE` ([3.1](003-01-projet-configuration-et-journal.md)).
3. **Profondeur : `Amnesic.Json.depth_ok?(binaire, max)`**. Jason n'a pas de limite de profondeur. Ce module parcourt les octets en sautant les chaînes et leurs échappements, et compte les `{` et `[` ouverts. Il refuse plus de 31 niveaux, ce qui correspond à la profondeur 32 de PHP (7 niveaux pour le ping, profondeur 8). Le refus donne `400 {"error":"JSON invalide"}`. Ce passage linéaire a lieu avant le décodage, pour ne jamais décoder un corps de 50 Mio fait de `[`.
4. **Décodage** par `Jason.decode/1`, sans objets ordonnés ([D3](001-01-decisions-architecture.md)). Toute erreur donne `400 {"error":"JSON invalide"}`. Jason refuse l'UTF-8 invalide dans les chaînes comme PHP. Pour une demi-paire `\ud800`, c'est à vérifier : si Jason l'accepte, le nettoyage du point 6 la remplace.
5. **Validation : `Amnesic.Ingest.MessagePayload.parse(map)`** → `{:ok, %Amnesic.Ingest.Message{}}` ou `{:error, texte}`. C'est une fonction pure, et les textes sont ceux de la V1 mot pour mot.
   - **Ordre des contrôles**, le même que `Message::fromArray`, car seule la première erreur est rendue :
     1. objet ;
     2. `ID` ;
     3. présence de `Created` ;
     4. MessageID ;
     5. From, To, Cc, Bcc, ReplyTo ;
     6. Subject ;
     7. date de `Created` ;
     8. Username ;
     9. Tags ;
     10. Size, Attachments ;
     11. Snippet ;
     12. Text, HTML ;
     13. ReturnPath ;
     14. Date ;
     15. Headers ;
     16. Parts ;
     17. Truncated.
   - **Objet** : `%{}` vide, une liste ou un scalaire donnent `le corps doit être un objet JSON`, comme en PHP.
   - **ID et PartID** : `Amnesic.Mail.MessageId.valid?/1` et `Amnesic.Mail.PartId.valid?/1` ([3.3](003-03-objets-valeur-et-parseurs.md)), regex en `\A…\z`, casse gardée ([D6](001-01-decisions-architecture.md), EC-06).
   - **Dates (EC-04)** : garde `~r/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})\z/`, puis `DateTime.from_iso8601/1`, conversion en UTC et coupe à la microseconde (précision de `timestamptz`). Le traitement d'une partie fractionnaire de 9 chiffres par `from_iso8601` est à vérifier. Les formats relatifs de PHP sont refusés avec le message V1. Pour `Date`, la date zéro de Go, `""` et `null` donnent `nil`.
   - **Entiers bornés** : `Size` vaut au plus 9 223 372 036 854 775 807 (`bigint`). `Attachments` est borné par la capacité de la colonne de [3.4](003-04-schema-postgresql.md) (`integer`, à vérifier). Le `Size` d'une pièce vaut au plus la borne de `bigint`. Au-delà, c'est le message V1 du champ. Jason décode les grands entiers sans perte. Un flottant hors limites (`1e400`) donne une erreur de décodage, donc `400` (à vérifier).
   - **Pièces** : `Amnesic.Ingest.PartPayload.parse(map, index)`, au plus 1000 pièces, doublon de PartID refusé, `Size` entier strict (Jason décode `1.0` en flottant : refusé comme en PHP).
   - Les clés inconnues sont ignorées par la validation et gardées pour `payload`.
6. **Nettoyage (EC-07) : `Amnesic.Ingest.Sanitize`**, appliqué à tout l'arbre décodé une fois la validation passée (clés et valeurs, clés inconnues comprises) :
   - `Amnesic.Text.strip_nul/1` retire U+0000. Sans lui, `jsonb` refuse `\u0000` et `text` refuse `0x00` : `500` ;
   - `Amnesic.Text.scrub_utf8/1` ([3.3](003-03-objets-valeur-et-parseurs.md)) remplace l'UTF-8 invalide par U+FFFD sans rien changer d'autre, en garde-fou. Pas `normalize/1`, qui met en minuscules et ne sert qu'aux adresses ;
   - les mêmes fonctions s'appliquent aux en-têtes HTTP de libellé lus en [4.3](004-03-enregistrement-idempotent.md).
7. **Coupes** : `Amnesic.Text.cut/2` en points de code pour le tableau ci-dessus et pour les champs de pièce (255). `Amnesic.Text.cut_bytes/2` à 16 777 215 octets pour `Text` et `HTML`, sans couper un caractère. Un `Username` vide devient `nil`. Les coupes sont faites ici, avant la fusion de 4.3, qui compare des valeurs déjà coupées.
8. **`payload` ([D12](001-01-decisions-architecture.md))** : l'arbre nettoyé, sans `Text`, `HTML` ni `Headers`, rangé tel quel en `jsonb`. L'enveloppe SMTP n'arrive jamais à l'API : elle reste dans la file du relais Elixir, en PostgreSQL ([7.3](007-03-file-d-attente-postgresql.md)), et le worker ne l'envoie pas ([7.6](007-06-worker-et-client-api.md)).
9. **Cas obsolète (EC-03)** : le `413` « corps vide alors que Content-Length annonce N octets » n'a plus de raison d'être (pas de `post_max_size`). Il n'est pas porté, et le test V1 `testEmptyBodyWithContentLengthIsTooLarge` est marqué « V1 seulement ». Un corps vide annoncé à 0 donne `400 JSON invalide`, comme en V1.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `415` avant `413`, `charset` toléré | Identique | — |
| `413` + `max_body_size`, sans lire si le `Content-Length` dépasse | Identique | — |
| `400 JSON invalide`, profondeur 32 au sens de PHP | Identique (31 niveaux) | — |
| Textes `422` de `Message` et `Part`, première erreur rendue | Identiques, même ordre | — |
| `{}` → « le corps doit être un objet JSON » | Identique | — |
| Dates relatives (`now`, `+1 day`) acceptées | Refusées (`422`) | Oui (EC-04) |
| Date zéro de Go ignorée pour `Date` | Identique | — |
| Corps vide + `Content-Length` > 0 → `413` spécial | Cas obsolète | Oui (EC-03) |
| U+0000 stocké tel quel | Retiré avant écriture | Oui (EC-07) |
| Entiers sans borne explicite (erreur MySQL possible) | Bornés, `422` avec le message du champ | Non visible pour le relais |
| Coupes en caractères, corps en octets | Identiques, en points de code | — |
| `payload` = JSON reçu, sans corps ni en-têtes | Même contenu, en `jsonb` (ordre des clés et espaces non gardés) | Non visible (en V1, aucune route ni page ne lit cette colonne) |

## Tests

Portés de la V1, en CI de `v2/api` :
- **`MessageTest`** (30 cas) et **`PartTest`** (16 cas invalides) deviennent des tables ExUnit `async` sur `MessagePayload.parse/1`, avec les textes exacts. Les cas de dates relatives changent d'attente (`422`) et renvoient à EC-04.
- **`RelayRoutesTest`** : `testWrongContentType`, `testContentTypeWithCharsetIsAccepted`, `testInvalidJson`, `testBodyTooLarge` (413 annoncé, puis 413 en lecture), `testTruncatedMessageIsStoredAndExposed`, `testInvalidPayload`, avec `MAX_BODY_SIZE` à 64 Kio comme dans [`AppTestCase`](../../../api/tests/Support/AppTestCase.php).

Nouveaux :
- **Profondeur** : 31 niveaux acceptés et 32 refusés (`400`), avec et sans scalaire au fond. Les chaînes contenant `[[[[` ou `\"[` ne comptent pas.
- **Dates** : `2026-11-08T21:15:01.123456789Z` accepté et coupé à la µs ; `2026-11-08T21:15:01+01:00` converti en UTC. Sont refusés `2026-11-08 21:15:01`, `now`, `+1 day`, `@1700000000` et `2026-11-08T21:15:01z`. `Date: "0001-01-01T00:00:00Z"` donne `nil`.
- **Bornes** : `Size` à 9 223 372 036 854 775 808, `Attachments` au-delà de sa colonne, `Size` d'une pièce égal à `1.0` : chacun donne `422` avec le message V1.
- **Propriété** (StreamData) : des chaînes aléatoires avec U+0000 et des octets invalides sont placées dans chaque champ texte, dans les noms d'en-têtes et dans une clé inconnue. Après `parse` et `Sanitize`, il ne reste aucun U+0000, `String.valid?/1` est vrai et les longueurs respectent les limites (en points de code, ou en octets pour les corps). L'insertion par [4.3](004-03-enregistrement-idempotent.md) dans PostgreSQL réussit (`DataCase`).
- **Emoji composés** : un `subject` de 998 emoji à plusieurs points de code est coupé à 998 points de code, jamais à 998 graphèmes.
- **Vrai client** (`:lent`, serveur Bandit sur un port libre) : un client envoie 10 Mio sans `Expect` et lit bien `413` + `max_body_size` en JSON, pas une RST (à vérifier).
- **`Content-Length` menteur** (`:lent`) : ce test fixe le comportement retenu au point 1, avec aucun `500` et la ligne `[messages]` attendue.
- **Suite de contrat** : les tables `422` de `MessageTest` et `PartTest` déjà portées en [001-04](001-04-suite-de-contrat-executable.md) passent contre Phoenix : `relay/validation.test.ts` entre dans la liste de `contract-phoenix` ([4.1](004-01-authentification-du-relais.md), point 12).

## Critères d'acceptation

- [ ] Les textes de tous les `400`, `413`, `415` et `422` de `POST /v1/messages` sont identiques à la V1 (tables de la suite de contrat vertes).
- [ ] Aucun corps n'est lu au-delà de `API_MAX_BODY_SIZE + 1` octets, y compris sans `Content-Length`.
- [ ] Le test de propriété « rien d'accepté ne casse l'écriture » est vert en CI.
- [ ] EC-03, EC-04 et EC-07 sont mis à jour dans le registre de [001-03](001-03-specification-du-contrat-v1.md) avec les comportements retenus ici.
- [ ] La réponse à un corps interrompu est décidée, écrite et testée.

## Points d'attention

- Un corps de 50 Mio ([D29](001-01-decisions-architecture.md)) est présent deux fois en mémoire, en binaire puis décodé. Avec un seul worker par relais, cela reste acceptable, mais il ne faut jamais garder `conn.assigns` ou le binaire au-delà de la requête.
- Le proxy doit accepter au moins `API_MAX_BODY_SIZE` + 1 Mio et ne pas mettre en tampon `/v1/messages*` ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Sinon il rend un `413` HTML sans `max_body_size`, et le relais tronque à l'aveugle ou abandonne.
- PHP décode `{}` et `[]` en un même tableau vide. Jason, lui, les distingue (`%{}` et `[]`). Les cas limites de PHP sont reproduits un par un :
  - `[]` ou `{}` dans `Headers` est accepté (et rangé `{}`) ;
  - `From` accepte toute liste JSON, traitée comme une adresse vide. Dans une adresse, `Address` ou `Name` absent ou `null` vaut `""` ;
  - `{}` est accepté comme liste vide dans `To`, `Cc`, `Bcc`, `ReplyTo`, `Tags`, `Parts` et les valeurs de `Headers` ;
  - à l'inverse, une pièce `{}` donne `champ « Parts[i] » : objet attendu`, comme un corps `{}`.

  Les cas fixés par `MessageTest` sont suivis tels quels. Un autre cas limite révélé par la suite de contrat est soit reproduit, soit inscrit au registre au numéro libre suivant (EC-38 et au-delà), jamais laissé implicite.
- La coupe vient après le nettoyage. Dans l'ordre inverse, les U+0000 retirés après la coupe rendraient une valeur plus courte que la limite, alors qu'elle aurait pu garder plus de texte.
- Le `[messages]` du point 1 est une ligne nouvelle : elle est ajoutée au catalogue de `Amnesic.Log` ([3.1](003-01-projet-configuration-et-journal.md)).
