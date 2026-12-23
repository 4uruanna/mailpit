# Étape 1.5 — Corpus MIME de référence

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) (D12, D27) ; un premier lot alimente [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) · **Taille** : L

## Objectif

Le dépôt contient, dans `v2/contract/corpus/`, un jeu versionné de mails d'entrée (`.eml` + enveloppe SMTP). Pour chacun, il garde la sortie exacte de la chaîne V1 : le JSON que le relais PHP envoie à `POST /v1/messages`, la taille et le SHA-256 de chaque pièce envoyée, et le verdict de Mailpit et de l'API. La capture se fait avec la version de Mailpit épinglée en production ([D27](001-01-decisions-architecture.md)). Ce corpus sert d'oracle au parseur MIME du relais Elixir ([7.4](007-04-en-tetes-adresses-et-encodages.md), [7.5](007-05-arbre-mime-pieces-et-apercu.md)) et de base aux rapports de parité à travers Postfix ([8.7](008-07-corpus-a-travers-postfix.md)) et sur la chaîne réelle ([9.1](009-01-recette-de-bout-en-bout.md)). Le résultat est vérifiable : une nouvelle capture sur le banc redonne, après normalisation, exactement les fichiers versionnés.

## Existant V1

- **Mailpit change sans prévenir.** L'image est `docker.io/axllent/mailpit:latest` avec `AutoUpdate=registry` et le minuteur `podman-auto-update.timer` ([Partie 1, étape 4](../../../docs/mailpit/01-podman.md), [Partie 5](../../../docs/mailpit/05-maintenance.md)). `Snippet`, `PartID` ou la casse des en-têtes peuvent donc changer d'une version à l'autre (SYS-01, MAINT-02).
- **Le JSON relayé est assemblé par `Worker::deliver`** ([`relay/src/Worker.php`](../../../relay/src/Worker.php)) :
  - le résumé de recherche Mailpit, sans `Read` ;
  - `ReturnPath`, `Date`, `Text`, `HTML` et `Headers` (`{}` si vide), lus par `/api/v1/message/{ID}` et `/headers` ([`MailpitClient.php`](../../../relay/src/MailpitClient.php)) ;
  - `Parts` : la liste `Inline`, puis `Attachments`, sans `SHA256`. Mailpit range dans `Inline` ses « autres parties », sans disposition ; une partie sans nom ni `Content-ID` n'est dans aucune liste.
  - Encodage : `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE` ([`MessageTruncator.php`](../../../relay/src/MessageTruncator.php)). Un octet UTF-8 invalide devient U+FFFD.
- **Champs à reproduire** (inventaire 05 §D, inventaire 06 C-DATA) :
  - `ID` : 22 caractères base62 ; `Created` : nanosecondes, fuseau du conteneur ;
  - `Snippet` : 200 octets au plus, suivis de `...` si le texte est plus long, espaces en série réduits à un seul, tiré du HTML d'abord, sinon du texte (code de Mailpit, `internal/tools/snippets.go` ; [7.5](007-05-arbre-mime-pieces-et-apercu.md), point 5) ;
  - `Bcc` : destinataires d'enveloppe absents de `To`/`Cc` (MIME-04) ;
  - `Size` : octets du brut stocké, y compris tout ce que Mailpit y ajoute (voir plus bas) ;
  - `Attachments`, `Username`, `Tags` (en-tête `X-Tags`, et partie après le `+` des adresses `nom+tag@…`, active par défaut) ;
  - pour les pièces : `PartID` (`1.2`, `2.1.4`), `Kind`, `ContentID` sans chevrons, `FileName` (RFC 2231/2047) et `Size` décodée (R-V2-PARTS).
- **Mailpit modifie le mail avant de le stocker** (`internal/smtpd/main.go`, même principe en v1.21.0, v1.27.0 et v1.35.1). Ces ajouts sont donc dans `Headers` et comptés dans `Size` :
  - `Received`, toujours ([Partie 4](../../../docs/mailpit/04-tls.md)) ;
  - `Return-Path`, posé ou remplacé dès qu'il diffère du `MAIL FROM`. Pour `MAIL FROM:<>`, le champ `ReturnPath` prend l'adresse du `From` ;
  - `Message-ID: <valeur au hasard@mailpit>`, si l'en-tête manque ;
  - `Bcc`, complété par les destinataires d'enveloppe absents de `To`, `Cc` et `Bcc`.

  Le champ `Date` d'un mail sans date lisible reçoit de même l'heure de réception.
- **Limites de Mailpit, qui refuse le mail pendant la session** (code de v1.35.1 avec les réglages de production, à confirmer à la version épinglée) :
  - plus de 500 parties MIME, racine non comptée : `554 5.6.0 Unable to parse message`. Au-delà de 10 frontières différentes, une partie devient une pièce `application/octet-stream`. Ces deux limites n'existent pas en v1.27.0, où un mail impossible à analyser reçoit `250` sans être enregistré ;
  - en-têtes illisibles : `550 5.6.0` (`451 4.3.5` en v1.21.0 et v1.27.0) ;
  - plus de 50 Mio : `552 5.3.4`, avec `SIZE 52428800` annoncé (aucune limite en v1.27.0) ;
  - plus de 100 destinataires : `452 4.5.3` à partir du 101e.
- **Bornes de l'API qui transforment un écart du parseur en refus définitif `422`** ([`Message.php`](../../../api/src/Mailpit/Message.php), [`Part.php`](../../../api/src/Mailpit/Part.php)) : `PartID` conforme à `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$`, au plus 1000 pièces (`champ « Parts » : 1000 pièces au maximum`), dates analysables.
- **Aucun corpus réel n'existe.** Le faux Mailpit des tests du relais ([`mailpit-router.php`](../../../relay/tests/Fixtures/mailpit-router.php)) sert du JSON écrit à la main, sans `.eml` (R-V2-CORPUS). Seule la recette 4.2 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) (HTML, image `cid:`, pièce jointe) exerce le vrai MIME.
- **La production garde ce que Mailpit a produit** : `headers`, `snippet`, `tags`, et `payload` (JSON reçu sans `Text`, `HTML` ni `Headers`) dans `mailpit_messages` ([`schema.sql`](../../../api/sql/schema.sql)).

## Travail à réaliser

1. **Épingler Mailpit en production ([D27](001-01-decisions-architecture.md)).**
   - Relever la version en service : `sudo podman exec mailpit /mailpit version`, puis `sudo podman image inspect docker.io/axllent/mailpit:latest --format '{{.Digest}}'`.
   - Dans `/etc/containers/systemd/mailpit.container`, remplacer l'image par `Image=docker.io/axllent/mailpit:vX.Y.Z`, la version **déjà en service**, pour ne rien changer (forme du tag : à vérifier). Retirer `AutoUpdate=registry`.
   - Appliquer : `systemctl daemon-reload`, puis `systemctl restart mailpit`. La coupure dure quelques secondes et les expéditeurs réessaient.
   - Contrôler : `podman auto-update --dry-run` ne liste plus `mailpit`.
   - Noter la version et l'empreinte dans `v2/contract/corpus/manifest.json`.
   - Corriger la doc V1 dans le même commit ([Partie 1, étape 4](../../../docs/mailpit/01-podman.md), [Partie 5](../../../docs/mailpit/05-maintenance.md)) : « version épinglée pendant la transition V2, pas de mise à jour automatique ». L'épinglage tient jusqu'au retrait de Mailpit ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)). Si la réception V1 change de machine ([2.2](002-02-reception-v1-sur-la-machine.md)), elle garde la même empreinte : le manifeste ne change pas.
2. **Banc de capture** dans `v2/contract/corpus/bench/`, lancé par une seule commande (`bench/capture`) :
   - **Mailpit** : la même empreinte d'image en conteneur, avec une copie de `/etc/mailpit/mailpit.env` sans secrets (même `TZ`), SMTP sur `127.0.0.1:1025` et API sur `127.0.0.1:8025`. Seule différence voulue avec `mailpit.env` : la regex de destinataires est propre au banc, car celle de production ne connaît que le vrai domaine et refuserait tous les cas. Elle est bâtie sur les domaines d'exemple admis par `tools/lint` : `MP_SMTP_ALLOWED_RECIPIENTS=@(([a-z0-9-]+\.)*mondomaine\.fr|example\.com)$`.
   - **Relais PHP réel** : le code de `relay/` au commit noté dans le manifeste, en PHP 8.5, lancé par [`run-worker.php`](../../../relay/tests/Fixtures/run-worker.php) (N passages sans webhook). `RELAY_API_URL=http://127.0.0.1:<port>`, car `http://` n'est accepté que vers la boucle locale.
   - **Fausse API d'enregistrement** `bench/recorder.php` (`php -S`), dérivée de [`api-router.php`](../../../relay/tests/Fixtures/api-router.php) :
     - elle réclame toutes les pièces en `missing` et vérifie `X-Content-SHA256` ;
     - elle enregistre les **octets exacts** du corps (pas de `json_decode` suivi d'un nouvel encodage, sinon `{}` devient `[]`), ainsi que la taille et le SHA-256 de chaque pièce ;
     - elle applique la valeur de production de `webhook.max_attachment_size` relevée au point 7 (pièces `too_large`) et un `max_body_size` réglable par cas (versions tronquées : `413` + `max_body_size`).
   - **Verdict V1** : chaque JSON capturé passe par `Message::fromArray` ([`Message.php`](../../../api/src/Mailpit/Message.php)), et l'on note « accepté » ou le texte exact du `422`. Si Mailpit refuse le mail pendant la session, on note « refusé par Mailpit : <code> » avec le texte de la réponse ; s'il répond `250` sans l'enregistrer, « non enregistré par Mailpit ».
   - **Injecteur SMTP dédié** (`bench/inject`) : il envoie les octets du `.eml` tels quels, en ajoutant seulement le dédoublement des points de début de ligne, et garde une copie des octets envoyés. Tout envoi d'un cas du corpus, sur le banc comme en production, passe par lui. `swaks --data` est interdit pour ces cas : il peut remplacer des jetons `%…%` dans le contenu (à vérifier). `swaks` reste permis pour les sondes sans contenu imposé. L'option `--domain-map <domaine du cas>=<domaine réel>` remplace le domaine des destinataires dans l'enveloppe seulement, jamais dans les octets du mail. Elle sert hors du banc ([9.1](009-01-recette-de-bout-en-bout.md)) : les adresses réécrites, absentes de `To` et `Cc`, s'ajoutent alors à `Bcc`. Avant de comparer, on les ramène au domaine du cas et l'on retire de `Bcc` celles que le mail porte déjà en `To`, en `Cc` ou en `Bcc`.
   - **Un cas à la fois** : injection, passages du relais jusqu'à l'enregistrement, lecture, puis vidage de Mailpit (`DELETE /api/v1/messages`).
3. **Normalisation** (`tools/normalize`). C'est une liste fermée et documentée des valeurs qui changent à chaque capture :
   - `ID` → `"<ID>"` ;
   - `Created` → `"<CREATED>"` ;
   - la valeur du `Received` ajouté par Mailpit → `"<RECEIVED-MAILPIT>"`, en gardant sa position et le nombre d'occurrences ;
   - le `Message-ID` généré par Mailpit (`…@mailpit`, quand le `.eml` n'en a pas) → `"<MESSAGE-ID-MAILPIT>"`, dans `MessageID` et dans `Headers` ;
   - `Date`, quand le `.eml` n'a pas de date lisible → `"<DATE-MAILPIT>"`.

   Toute autre différence est une vraie différence. Le manifeste note `raw_size` (octets du `.eml`) à côté du `Size` de Mailpit. L'écart `Size - raw_size` se calcule à partir de tous les ajouts de Mailpit (`Received`, `Return-Path`, `Message-ID`, `Bcc`), et non du seul `Received`. La capture lit le brut stocké (`GET /api/v1/message/{ID}/raw`), le compare au `.eml`, et note au manifeste chaque ajout avec sa longueur. Un écart que ces ajouts n'expliquent pas (fins de ligne d'en-tête réécrites, par exemple) est noté à part.

   Le même normaliseur sert aux comparaisons de [7.10](007-10-tests-et-ci.md), [8.7](008-07-corpus-a-travers-postfix.md) et [9.1](009-01-recette-de-bout-en-bout.md) ; 8.7 y ajoute ce qui varie dans le `Received` de Postfix.

   Le comparateur a une option pour l'oracle du relais Elixir (7.4, 7.10, 8.7, 9.1), appelée option EC-20 : elle retire des en-têtes attendus les ajouts de Mailpit notés au manifeste, c'est-à-dire `<RECEIVED-MAILPIT>`, le `Bcc` ajouté (EC-20), `<MESSAGE-ID-MAILPIT>` (EC-34, `MessageID` attendu vide) et le `Return-Path` (EC-35, valeur du `.eml` s'il en avait un). EC-34, EC-35 et le `Bcc` sont des valeurs proposées : l'option suit ce que l'utilisateur tranche. Elle prend pour `Size` attendu la taille du brut que reçoit le relais : `message.eml` quand le relais reçoit le cas directement en LMTP (7.4 et 7.10), `delivered.eml` de `expected/postfix/` quand Postfix l'a livré (8.7 et 9.1, puis 7.4 et 7.10 une fois cette sortie produite) ; quand le brut vient de Postfix (`delivered.eml`), elle attend en plus un en-tête `Received` de Postfix (EC-12). Le relais ne voit jamais les ajouts de Mailpit, car la chaîne V2 n'a plus Mailpit.
4. **Format d'un cas** : `cases/NNN-slug/` contient :
   - `message.eml` (CRLF conservés) ;
   - `envelope.json` (`mail_from`, `rcpt_to[]`) ;
   - `case.json` (description, source `synthetique` ou `anonymise`, familles couvertes) ;
   - `expected/v1/` : `message.json` (octets reçus), `normalized.json`, `parts.json` (PartID → taille, SHA-256 ou `too_large`), `verdict.json`, et `truncated-N.json` pour les mails tronqués ;
   - `expected/v2/`, seulement pour un cas que Mailpit refuse ou n'enregistre pas : `normalized.json` et `parts.json` écrits à la main, avec ce que la V2 doit rendre. `expected/v1/` n'a alors que `verdict.json`.

   Les gros cas ne sont pas versionnés. Un générateur déterministe (`tools/generate`, graine fixe) les recrée, et seules leurs empreintes attendues sont versionnées.
5. **Cas à couvrir** : au moins 60, dont un **lot 1** de 20 cas (un par famille au moins), livré d'abord pour l'essai MIME de [1.2](001-02-essais-de-faisabilite.md).

   | Famille | Cas minimaux | Ce que l'on observe |
   |---|---|---|
   | Structure | texte seul ; HTML seul ; `alternative` ; `related` + `cid:` ; `mixed` (alternative + related + pièce : le cas `point.png` + `note.txt` de la recette 4.2) ; `message/rfc822` joint avec sa propre pièce ; 4 niveaux d'imbrication ; racine non multipart en `attachment` ; image de `related` sans `Content-Disposition` ; pièce sans nom, avec et sans `Content-ID` ; PDF nommé sans `Content-Disposition` ; deux `text/plain` dans un `mixed` ; `text/calendar` ; `winmail.dat` | `PartID`, `Kind`, `FileName`, `Attachments`, `Text` dérivé du HTML ou joint, parties non relayées |
   | Encodages | base64 ; quoted-printable (coupures douces, `=3D`) ; 7bit ; 8bit non déclaré ; binary ; `format=flowed` | `Text`, `HTML`, `Size` des pièces |
   | Jeux de caractères | utf-8, iso-8859-1, iso-8859-15, windows-1252, koi8-r, iso-2022-jp, shift_jis, gb18030 ; charset absent avec octets 8 bits ; utf-8 déclaré mais invalide ; charset inconnu | conversion en UTF-8, U+FFFD |
   | En-têtes | RFC 2047 B et Q (sujet, noms, mots adjacents, mots mal formés) ; RFC 2231 (`filename*0*=`, `utf-8''`) ; `name=` seul ; RFC 2047 dans un nom de fichier ; en-têtes repliés ; `Received` × 3 ; en-tête personnalisé répété ; casses `MESSAGE-ID`, `message-id`, `Content-type` ; `X-Tags` ; `DKIM-Signature` ; en-tête de plus de 998 caractères | noms canonisés ou non, valeurs décodées ou non, `Tags` |
   | Adresses et enveloppe | groupes (`undisclosed-recipients:;`) ; commentaires ; partie locale entre guillemets ; majuscules ; partie locale UTF-8 ; sans `From` ; deux `From` ; `Reply-To` ; adresse avec `+` dans `To`, `Cc`, `From` et en Bcc d'enveloppe ; RCPT absent de `To`/`Cc` ; en-tête `Bcc` présent ; `MAIL FROM:<>` ; `Return-Path` dans les données, égal à l'enveloppe ; `Return-Path` différent de l'enveloppe ; 60 destinataires dont 10 en Bcc | `Bcc`, `ReturnPath`, en-têtes ajoutés ou remplacés, normalisation |
   | Manques et défauts | sans `Message-ID` ; sans `Date` ; `Date` mal formée ou obsolète (année sur 2 chiffres, fuseau nommé) ; sans sujet ; corps vide ; octet NUL dans le corps et dans un en-tête ; ligne de plus de 998 caractères ; sans CRLF final ; frontière absente ou jamais fermée ; multipart vide ; base64 corrompu ; en-têtes illisibles (ligne sans deux-points) | tolérance ou refus de Mailpit, `Message-ID` généré, `Date` de réception, verdict de l'API |
   | Tailles | pièce de 8 Mio (environ 11,5 Mo en base64) ; mail d'environ 450 Ko avec `max_body_size = 200000` (recette 4.3 bis) ; mail proche de 50 Mo ([D29](001-01-decisions-architecture.md)) ; 501 parties ; 1001 petites pièces (V2 seulement, attendu écrit à la main) | `too_large`, versions tronquées, refus de Mailpit au-delà de 500 parties |
   | Aperçu (`Snippet`) | texte de 200 octets, puis de plus de 200 octets ; HTML sans texte (image seule) avec une partie texte ; espaces et sauts de ligne en série ; HTML seul avec `<style>`, `<script>` et entités ; caractère multioctet ou emoji à la limite ; texte et HTML différents | longueur, espaces, points de suspension, source |
   | Mails réels anonymisés | au moins 10 envois depuis Gmail, Outlook, Apple Mail ou Thunderbird, une application transactionnelle (code de vérification, lien de réinitialisation) et une lettre d'information | réalisme |
   | Doublon | le même `.eml` envoyé deux fois | deux mails et deux ID en V1 (référence pour [D9](001-01-decisions-architecture.md)) |
6. **Anonymisation** des mails réels : un script `tools/anonymize`. Chaque `.eml` anonymisé est relu en entier avant d'être versionné, en plus du contrôle de `tools/lint` ([R12](001-07-strategie-de-bascule-et-communication.md)).
   - Les adresses, noms et domaines deviennent des valeurs d'exemple (`mondomaine.fr`, `test.mondomaine.fr`, `example.com`) avec une correspondance stable. Les IP passent dans les plages de documentation (`192.0.2.0/24`, `198.51.100.0/24`, `203.0.113.0/24`). Les `Message-ID`, URL, jetons et codes sont remplacés à longueur égale.
   - Les parties texte sont décodées puis réencodées dans le même encodage et le même jeu de caractères. Le contenu des pièces devient synthétique, de même type et de même taille. Frontières, ordre et repli des en-têtes sont gardés.
   - On capture **toujours à partir du `.eml` anonymisé**. Les originaux ne sont jamais versionnés et sont effacés après anonymisation.
   - `tools/lint`, lancé en CI, refuse une adresse hors des domaines d'exemple, une IP hors des plages de documentation, un fichier versionné de plus de 1 Mo et un cas sans `case.json` complet.
7. **Relevé en production, sans contenu** (phpMyAdmin, et `config.php` lu par FTP). On ne note que des noms de clés, des comptages et trois limites :
   - `SELECT JSON_KEYS(headers) FROM mailpit_messages ORDER BY id DESC LIMIT 200` : noms d'en-têtes et leur casse (`Message-Id` ou `Message-ID`) ;
   - `JSON_KEYS(payload)` : les champs du résumé Mailpit réellement reçus ;
   - répartition de `CHAR_LENGTH(snippet)` et de son dernier caractère ;
   - nombres de `tags` non vides, de `smtp_username` non nuls, de `message_date` nuls, et le maximum de `attachments` ;
   - valeurs de `webhook.max_body_size`, `webhook.max_attachment_size` et `webhook.max_messages` du `config.php` de production, notées dans le manifeste, sans aucun secret. La recette V1 (Partie 8, 4.3 : pièce de 6 Mo `too_large`) montre que `max_attachment_size` y est plus bas que le défaut. Le banc, l'API de préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)), les parités de [7.10](007-10-tests-et-ci.md) et de [8.7](008-07-corpus-a-travers-postfix.md) et la recette de [9.1](009-01-recette-de-bout-en-bout.md) utilisent ces valeurs, jamais le défaut de [`config.example.php`](../../../api/config.example.php).

   Contrôle croisé : 5 cas du lot 1 sont envoyés par `bench/inject` en production à une adresse dédiée, puis lus par `GET /v1/messages/{id}` avec un jeton de liste dédié. Cette adresse manque dans `To` et `Cc` : Mailpit l'ajoute à `Bcc`. On la retire de `Bcc`, champ et en-tête, avant de comparer. Les champs doivent être identiques à ceux du banc, hors champs normalisés et hors `Size`, que changent la longueur du `Received` et l'adresse dédiée. Les résultats vont dans `v2/contract/corpus/README.md`, section « Relevé de production ».
8. **Constats** (`v2/contract/corpus/README.md`). Pour la version épinglée, chaque règle observée cite les cas qui la montrent :
   - longueur, source et forme du `Snippet` ;
   - `Text` dérivé du HTML ; `Text` de plusieurs `text/plain` ;
   - canonisation des noms d'en-têtes (Go `net/textproto` ? à vérifier) et décodage des valeurs ;
   - `PartID` d'une racine non multipart ; `Kind` d'une partie sans disposition ; sort d'une pièce sans nom ; compteur `Attachments` ;
   - `MessageID` absent ; `ReturnPath` ; `Date` absente ; `Tags` issus de `X-Tags` et des adresses `nom+tag@…` ; règle du `Bcc` ;
   - les quatre limites de l'« Existant V1 » et leurs codes de refus.

   La lecture du code source de Mailpit au tag épinglé sert à expliquer un constat, pas à le remplacer. Les constats confirment ou amendent D12 dans [1.1](001-01-decisions-architecture.md), et les faits d'EC-14 et d'EC-34 à EC-37. Les écarts que la V2 assumera vont au registre de [1.3](001-03-specification-du-contrat-v1.md).
9. **Suites.** [8.7](008-07-corpus-a-travers-postfix.md) ajoute `expected/postfix/` : les octets que Postfix livre en LMTP (`delivered.eml` et l'enveloppe livrée) et le JSON V1 attendu pour ces octets, capturé par ce banc (méthode fixée en 8.7). C'est l'oracle du relais Elixir à travers Postfix, rejoué sur la chaîne réelle en [9.1](009-01-recette-de-bout-en-bout.md). Toute montée de version de Mailpit avant [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) impose une nouvelle capture complète, la revue des différences et la mise à jour du registre. Après 9.5, la version ne bouge plus et `expected/` est figé ; les conteneurs Mailpit du banc restent pour rejouer la capture jusqu'au retrait du code V1 ([10.4](010-04-retrait-du-code-v1.md)).

## Comportements à préserver

| Élément | V1 (Mailpit + relais PHP) | Attendu en V2 (relais Elixir) | Traitement par le corpus |
|---|---|---|---|
| Version de Mailpit | `latest`, mise à jour chaque jour | épinglée de 1.5 à 9.5 (changement volontaire d'exploitation, [D27](001-01-decisions-architecture.md)) | manifeste |
| `Text`, `HTML`, `Subject`, adresses, `Bcc`, `Parts` (PartID, Kind, FileName, ContentType, ContentID, Size, SHA-256) | calculés par Mailpit | identiques | comparés tels quels |
| `Snippet`, noms d'en-têtes | calculés par Mailpit | algorithme reproduit, noms canonisés comme Mailpit ([D12](001-01-decisions-architecture.md)) | comparés tels quels |
| `Tags` | `X-Tags` et adresses `nom+tag@…` | identiques, valeur proposée ([D12](001-01-decisions-architecture.md), EC-36) | comparés tels quels |
| `Headers` vide, UTF-8 invalide | `{}`, U+FFFD | identiques | comparés tels quels |
| `ID`, `Created` | base62 aléatoire, réception Mailpit | [D9](001-01-decisions-architecture.md), [D10](001-01-decisions-architecture.md) : écart voulu | normalisés |
| En-têtes ajoutés, `Size` | `Received`, `Return-Path`, `Message-ID` et `Bcc` de Mailpit, comptés dans `Size` | au jalon 9, `Received` de Postfix en plus (EC-12) et ajouts de Mailpit absents (EC-20 ; EC-34 et EC-35, proposés), registre de [1.3](001-03-specification-du-contrat-v1.md) ; mesurés en [8.7](008-07-corpus-a-travers-postfix.md) | normalisés, écart de `Size` calculé ; option du comparateur (point 3) |
| Plus de 500 parties | `554` de Mailpit pendant la session ; avec une version sans cette limite, `422` et mail `relay-failed` au-delà de 1000 pièces | accepté ; au-delà de 1000 pièces, les 1000 premières déclarées ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) : écart EC-14 au registre | verdict noté, attendu V2 écrit à la main |
| Tolérance aux mails malformés | Mailpit accepte et produit un JSON, sauf si les en-têtes sont illisibles : refus pendant la session | jamais de refus d'un mail malformé (proposé pour les en-têtes illisibles, EC-37) | cas « défauts » |

## Tests

- **CI, job `corpus`** (workflow V2 de [1.6](001-06-socle-elixir-et-ci.md)) :
  - `tools/lint` à chaque push ;
  - nouvelle capture complète sur le banc (Mailpit à l'empreinte épinglée, PHP 8.5) quand `v2/contract/corpus/**` ou `relay/**` change : aucune différence après normalisation. Le job se lance à chaque push, sans filtre de chemins (règle de [1.6](001-06-socle-elixir-et-ci.md)) ; c'est une étape du job qui compare les chemins modifiés (`git diff` avec la base) et saute la capture s'ils n'ont pas changé. Une capture complète est aussi jouée chaque nuit ;
  - deux captures successives identiques, cas sans `Message-ID` et sans `Date` compris, ce qui prouve que la liste des valeurs normalisées est complète.
- **Tests V1 réutilisés** : le job `relay` existant (`WorkerTest`, `MessageTruncatorTest`) reste vert. Le banc exécute ce même code.
- **Manuel** : relevé de production et contrôle croisé des 5 cas (point 7), consignés dans le README du corpus.

## Critères d'acceptation

- [ ] Mailpit de production épinglé (tag et empreinte dans le manifeste), `AutoUpdate` retiré, Parties 1 et 5 de la doc V1 corrigées.
- [ ] Au moins 60 cas couvrant toutes les familles du tableau, chacun avec `.eml`, enveloppe, description et source ; lot 1 de 20 cas remis à [1.2](001-02-essais-de-faisabilite.md).
- [ ] Capture rejouée en CI sans différence ; deux captures successives identiques.
- [ ] Limites de Mailpit confirmées à la version épinglée, avec leur code ; chaque cas refusé a son `verdict.json` et son attendu V2.
- [ ] Script d'anonymisation relu (revue tracée dans la PR) ; `tools/lint` vert ; aucun original versionné.
- [ ] Relevé de production consigné sans contenu ; contrôle croisé banc et production identique sur 5 cas.
- [ ] Chaque constat relié à au moins un cas ; D12 confirmée ou amendée dans [1.1](001-01-decisions-architecture.md) ; écarts inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Points d'attention

> ⚠️ Ce corpus est capturé sur le chemin V1 : Mailpit reçoit le mail directement, comme en production jusqu'au jalon 9. Quand Postfix livre au relais Elixir, les ajouts de Mailpit disparaissent, un `Received` de Postfix s'ajoute, et `Content-Length` et `Resent-Bcc` sont retirés (`message_drop_headers`, EC-15) ; les réécritures pour les clients locaux sont désactivées ([D11](001-01-decisions-architecture.md)). L'oracle à travers Postfix est donc `expected/postfix/` de [8.7](008-07-corpus-a-travers-postfix.md), pas `expected/v1/` seul.

> 🔒 Aucun mail réel n'entre tel quel dans le dépôt. Le relevé de production ne copie aucun contenu de mail : seulement des noms de clés et des comptages.

- Épingler retarde les correctifs de sécurité de Mailpit, exposé sur le port 25 jusqu'à la bascule de la réception ([9.3](009-03-bascule-de-production.md)). Il faut suivre les avis de sécurité de Mailpit. Une montée de version suit la procédure du point 9, jamais une mise à jour automatique.
- Le comportement de Mailpit peut dépendre de ses options. Le banc reprend donc exactement `mailpit.env` de production, secrets et regex de destinataires mis à part (point 2).
- `JSON_INVALID_UTF8_SUBSTITUTE` est appliqué par le relais PHP, après Mailpit. Le relais Elixir doit reproduire les octets finaux, pas l'étape intermédiaire.
- Les gros cas (8 Mio, 50 Mo) rallongent le job : ils portent l'étiquette « lent » et restent dans la capture de référence.
- La longueur du `Received` de Mailpit varie d'une capture à l'autre (date, nom et adresse du client), donc `Size` aussi. Deux captures se comparent par l'égalité `Size - raw_size` = longueur totale des ajouts de Mailpit (point 3), au lieu d'ajouter `Size` à la liste fermée.
