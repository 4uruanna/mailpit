# Étape 1.5 — Corpus MIME de référence

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) (D12, D27) ; un premier lot alimente [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) · **Taille** : L

## Objectif

Le dépôt contient, dans `v2/contract/corpus/`, un jeu versionné de mails d'entrée (`.eml` + enveloppe SMTP). Pour chacun, il garde la sortie exacte de la chaîne V1 : le JSON que le relais PHP envoie à `POST /v1/messages`, la taille et le SHA-256 de chaque pièce envoyée, et le verdict de l'API. La capture se fait avec la version de Mailpit épinglée en production ([D27](001-01-decisions-architecture.md)). Ce corpus sert d'oracle au parseur MIME du relais Elixir ([7.4](007-04-en-tetes-adresses-et-encodages.md), [7.5](007-05-arbre-mime-pieces-et-apercu.md)) et de base aux rapports de parité à travers Postfix ([8.7](008-07-corpus-a-travers-postfix.md)) et sur la chaîne réelle ([9.1](009-01-recette-de-bout-en-bout.md)). Le résultat est vérifiable : une nouvelle capture sur le banc redonne, après normalisation, exactement les fichiers versionnés.

## Existant V1

- **Mailpit change sans prévenir.** L'image est `docker.io/axllent/mailpit:latest` avec `AutoUpdate=registry` et le minuteur `podman-auto-update.timer` ([Partie 1, étape 4](../../../docs/mailpit/01-podman.md), [Partie 5](../../../docs/mailpit/05-maintenance.md)). `Snippet`, `PartID` ou la casse des en-têtes peuvent donc changer d'une version à l'autre (SYS-01, MAINT-02).
- **Le JSON relayé est assemblé par `Worker::deliver`** ([`relay/src/Worker.php`](../../../relay/src/Worker.php)) :
  - le résumé de recherche Mailpit, sans `Read` ;
  - `ReturnPath`, `Date`, `Text`, `HTML` et `Headers` (`{}` si vide), lus par `/api/v1/message/{ID}` et `/headers` ([`MailpitClient.php`](../../../relay/src/MailpitClient.php)) ;
  - `Parts` : la liste `Inline`, puis `Attachments`, sans `SHA256`. Les autres parties de Mailpit ne sont pas relayées.
  - Encodage : `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE` ([`MessageTruncator.php`](../../../relay/src/MessageTruncator.php)). Un octet UTF-8 invalide devient U+FFFD.
- **Champs à reproduire** (inventaire 05 §D, inventaire 06 C-DATA) :
  - `ID` : 22 caractères base62 ; `Created` : nanosecondes, fuseau du conteneur ;
  - `Snippet` : environ 250 caractères ; l'algorithme n'est pas dans le dépôt ;
  - `Bcc` : destinataires d'enveloppe absents de `To`/`Cc` (MIME-04) ;
  - `Size` : octets du brut, y compris l'en-tête `Received` ajouté par Mailpit ([Partie 4](../../../docs/mailpit/04-tls.md)) ;
  - `Attachments`, `Tags` (en-tête `X-Tags` ? à vérifier), `Username` ;
  - pour les pièces : `PartID` (`1.2`, `2.1.4`), `Kind`, `ContentID` sans chevrons, `FileName` (RFC 2231/2047) et `Size` décodée (R-V2-PARTS).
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
   - **Mailpit** : la même empreinte d'image en conteneur, avec une copie de `/etc/mailpit/mailpit.env` sans secrets (même `TZ`, même regex de destinataires), SMTP sur `127.0.0.1:1025` et API sur `127.0.0.1:8025`.
   - **Relais PHP réel** : le code de `relay/` au commit noté dans le manifeste, en PHP 8.5, lancé par [`run-worker.php`](../../../relay/tests/Fixtures/run-worker.php) (N passages sans webhook). `RELAY_API_URL=http://127.0.0.1:<port>`, car `http://` n'est accepté que vers la boucle locale.
   - **Fausse API d'enregistrement** `bench/recorder.php` (`php -S`), dérivée de [`api-router.php`](../../../relay/tests/Fixtures/api-router.php) :
     - elle réclame toutes les pièces en `missing` et vérifie `X-Content-SHA256` ;
     - elle enregistre les **octets exacts** du corps (pas de `json_decode` suivi d'un nouvel encodage, sinon `{}` devient `[]`), ainsi que la taille et le SHA-256 de chaque pièce ;
     - elle applique la valeur de production de `webhook.max_attachment_size` relevée au point 7 (pièces `too_large`) et un `max_body_size` réglable par cas (versions tronquées : `413` + `max_body_size`).
   - **Verdict V1** : chaque JSON capturé passe par `Message::fromArray` ([`Message.php`](../../../api/src/Mailpit/Message.php)), et l'on note « accepté » ou le texte exact du `422`.
   - **Injecteur SMTP dédié** (`bench/inject`) : il envoie les octets du `.eml` tels quels, en ajoutant seulement le dédoublement des points de début de ligne, et garde une copie des octets envoyés. Tout envoi d'un cas du corpus, sur le banc comme en production, passe par lui. `swaks --data` est interdit pour ces cas : il peut remplacer des jetons `%…%` dans le contenu (à vérifier). `swaks` reste permis pour les sondes sans contenu imposé.
   - **Un cas à la fois** : injection, passages du relais jusqu'à l'enregistrement, lecture, puis vidage de Mailpit (`DELETE /api/v1/messages`).
3. **Normalisation** (`tools/normalize`). C'est une liste fermée et documentée des valeurs qui changent à chaque capture :
   - `ID` → `"<ID>"` ;
   - `Created` → `"<CREATED>"` ;
   - la valeur du `Received` ajouté par Mailpit → `"<RECEIVED-MAILPIT>"`, en gardant sa position et le nombre d'occurrences.

   Toute autre différence est une vraie différence. Le manifeste note `raw_size` (octets du `.eml`) à côté du `Size` de Mailpit : l'écart mesure l'en-tête ajouté. Le même normaliseur sert aux comparaisons de [7.10](007-10-tests-et-ci.md), [8.7](008-07-corpus-a-travers-postfix.md) et [9.1](009-01-recette-de-bout-en-bout.md) ; 8.7 y ajoute ce qui varie dans le `Received` de Postfix.

   Le comparateur a une option pour l'oracle du relais Elixir (7.4, 7.10, 8.7, 9.1) : elle retire `<RECEIVED-MAILPIT>` des en-têtes attendus et prend pour `Size` attendu la taille du brut que reçoit le relais : `message.eml` quand le relais reçoit le cas directement en LMTP (7.4 et 7.10, tant que 8.7 n'a pas produit `expected/postfix/`), `delivered.eml` de `expected/postfix/` quand Postfix l'a livré (7.4, 7.10 et 8.7 ensuite, 9.1) ; quand le brut vient de Postfix (`delivered.eml`), elle attend en plus un en-tête `Received` de Postfix (EC-12). Le relais ne voit jamais le `Received` de Mailpit, car la chaîne V2 n'a plus Mailpit (écart EC-20).
4. **Format d'un cas** : `cases/NNN-slug/` contient :
   - `message.eml` (CRLF conservés) ;
   - `envelope.json` (`mail_from`, `rcpt_to[]`) ;
   - `case.json` (description, source `synthetique` ou `anonymise`, familles couvertes) ;
   - `expected/v1/` : `message.json` (octets reçus), `normalized.json`, `parts.json` (PartID → taille, SHA-256 ou `too_large`), `verdict.json`, et `truncated-N.json` pour les mails tronqués.

   Les gros cas ne sont pas versionnés. Un générateur déterministe (`tools/generate`, graine fixe) les recrée, et seules leurs empreintes attendues sont versionnées.
5. **Cas à couvrir** : au moins 60, dont un **lot 1** de 20 cas (un par famille au moins), livré d'abord pour l'essai MIME de [1.2](001-02-essais-de-faisabilite.md).

   | Famille | Cas minimaux | Ce que l'on observe |
   |---|---|---|
   | Structure | texte seul ; HTML seul ; `alternative` ; `related` + `cid:` ; `mixed` (alternative + related + pièce : le cas `point.png` + `note.txt` de la recette 4.2) ; `message/rfc822` joint avec sa propre pièce ; 4 niveaux d'imbrication ; racine non multipart en `attachment` ; image de `related` sans `Content-Disposition` ; pièce sans nom ; `text/calendar` ; `winmail.dat` | `PartID`, `Kind`, `Text` dérivé du HTML ou non, parties non relayées |
   | Encodages | base64 ; quoted-printable (coupures douces, `=3D`) ; 7bit ; 8bit non déclaré ; binary ; `format=flowed` | `Text`, `HTML`, `Size` des pièces |
   | Jeux de caractères | utf-8, iso-8859-1, iso-8859-15, windows-1252, koi8-r, iso-2022-jp, shift_jis, gb18030 ; charset absent avec octets 8 bits ; utf-8 déclaré mais invalide ; charset inconnu | conversion en UTF-8, U+FFFD |
   | En-têtes | RFC 2047 B et Q (sujet, noms, mots adjacents, mots mal formés) ; RFC 2231 (`filename*0*=`, `utf-8''`) ; `name=` seul ; RFC 2047 dans un nom de fichier ; en-têtes repliés ; `Received` × 3 ; en-tête personnalisé répété ; casses `MESSAGE-ID`, `message-id`, `Content-type` ; `X-Tags` ; `DKIM-Signature` ; en-tête de plus de 998 caractères | noms canonisés ou non, valeurs décodées ou non, `Tags` |
   | Adresses et enveloppe | groupes (`undisclosed-recipients:;`) ; commentaires ; partie locale entre guillemets ; majuscules ; partie locale UTF-8 ; sans `From` ; deux `From` ; `Reply-To` ; RCPT absent de `To`/`Cc` ; en-tête `Bcc` présent ; `MAIL FROM:<>` ; `Return-Path` dans les données ; 60 destinataires dont 10 en Bcc | `Bcc`, `ReturnPath`, normalisation |
   | Manques et défauts | sans `Message-ID` ; sans `Date` ; `Date` mal formée ou obsolète (année sur 2 chiffres, fuseau nommé) ; sans sujet ; corps vide ; octet NUL dans le corps et dans un en-tête ; ligne de plus de 998 caractères ; sans CRLF final ; frontière absente ou jamais fermée ; multipart vide ; base64 corrompu | tolérance de Mailpit, `Date: null`, verdict de l'API |
   | Tailles | pièce de 8 Mio (environ 11,5 Mo en base64) ; mail d'environ 450 Ko avec `max_body_size = 200000` (recette 4.3 bis) ; mail proche de 50 Mo ([D29](001-01-decisions-architecture.md)) ; 1001 petites pièces | `too_large`, versions tronquées, acceptation par Mailpit (à vérifier), `422` V1 |
   | Aperçu (`Snippet`) | texte de plus de 250 caractères ; espaces et sauts de ligne en série ; HTML seul avec `<style>`, `<script>` et entités ; caractère multioctet ou emoji à la limite ; texte et HTML différents | longueur, espaces, points de suspension, source |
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

   Contrôle croisé : 5 cas du lot 1 sont envoyés par `bench/inject` en production à une adresse dédiée, puis lus par `GET /v1/messages/{id}` avec un jeton de liste dédié. Les champs doivent être identiques à ceux du banc, hors champs normalisés. Les résultats vont dans `v2/contract/corpus/README.md`, section « Relevé de production ».
8. **Constats** (`v2/contract/corpus/README.md`). Pour la version épinglée, chaque règle observée cite les cas qui la montrent :
   - longueur et forme du `Snippet` ;
   - `Text` dérivé du HTML ou non ;
   - canonisation des noms d'en-têtes (Go `net/textproto` ? à vérifier) et décodage des valeurs ;
   - `PartID` d'une racine non multipart ; `Kind` d'une image `related` sans disposition ;
   - `MessageID` absent ; `ReturnPath` ; `Date` nulle ; `Tags` issus de `X-Tags` ; règle du `Bcc`.

   La lecture du code source de Mailpit au tag épinglé sert à expliquer un constat, pas à le remplacer. Les constats confirment ou amendent D12 dans [1.1](001-01-decisions-architecture.md). Les écarts que la V2 assumera vont au registre de [1.3](001-03-specification-du-contrat-v1.md).
9. **Suites.** [8.7](008-07-corpus-a-travers-postfix.md) ajoute `expected/postfix/` : les octets que Postfix livre en LMTP (`delivered.eml` et l'enveloppe livrée) et le JSON V1 attendu pour ces octets, capturé par ce banc (méthode fixée en 8.7). C'est l'oracle du relais Elixir à travers Postfix, rejoué sur la chaîne réelle en [9.1](009-01-recette-de-bout-en-bout.md). Toute montée de version de Mailpit avant [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) impose une nouvelle capture complète, la revue des différences et la mise à jour du registre. Après 9.5, la version ne bouge plus et `expected/` est figé ; les conteneurs Mailpit du banc restent pour rejouer la capture jusqu'au retrait du code V1 ([10.4](010-04-retrait-du-code-v1.md)).

## Comportements à préserver

| Élément | V1 (Mailpit + relais PHP) | Attendu en V2 (relais Elixir) | Traitement par le corpus |
|---|---|---|---|
| Version de Mailpit | `latest`, mise à jour chaque jour | épinglée de 1.5 à 9.5 (changement volontaire d'exploitation, [D27](001-01-decisions-architecture.md)) | manifeste |
| `Text`, `HTML`, `Subject`, adresses, `Bcc`, `Parts` (PartID, Kind, FileName, ContentType, ContentID, Size, SHA-256) | calculés par Mailpit | identiques | comparés tels quels |
| `Snippet`, noms d'en-têtes | calculés par Mailpit | algorithme reproduit, noms canonisés comme Mailpit ([D12](001-01-decisions-architecture.md)) | comparés tels quels |
| `Headers` vide, UTF-8 invalide | `{}`, U+FFFD | identiques | comparés tels quels |
| `ID`, `Created` | base62 aléatoire, réception Mailpit | [D9](001-01-decisions-architecture.md), [D10](001-01-decisions-architecture.md) : écart voulu | normalisés |
| `Received` ajouté, `Size` | `Received` de Mailpit, compté dans `Size` | au jalon 9, `Received` de Postfix en plus (EC-12) et celui de Mailpit absent (EC-20), registre de [1.3](001-03-specification-du-contrat-v1.md) ; mesurés en [8.7](008-07-corpus-a-travers-postfix.md) | normalisé, écart mesuré ; option du comparateur (point 3) |
| Plus de 1000 pièces | `422`, mail `relay-failed` | les 1000 premières pièces déclarées au lieu du refus ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) : écart EC-14 au registre | verdict noté |
| Tolérance aux mails malformés | Mailpit accepte et produit un JSON | jamais de refus d'un mail malformé | cas « défauts » |

## Tests

- **CI, job `corpus`** (workflow V2 de [1.6](001-06-socle-elixir-et-ci.md)) :
  - `tools/lint` à chaque push ;
  - nouvelle capture complète sur le banc (Mailpit à l'empreinte épinglée, PHP 8.5) quand `v2/contract/corpus/**` ou `relay/**` change : aucune différence après normalisation. Le job se lance à chaque push, sans filtre de chemins (règle de [1.6](001-06-socle-elixir-et-ci.md)) ; c'est une étape du job qui compare les chemins modifiés (`git diff` avec la base) et saute la capture s'ils n'ont pas changé. Une capture complète est aussi jouée chaque nuit ;
  - deux captures successives identiques, ce qui prouve que la liste des valeurs normalisées est complète.
- **Tests V1 réutilisés** : le job `relay` existant (`WorkerTest`, `MessageTruncatorTest`) reste vert. Le banc exécute ce même code.
- **Manuel** : relevé de production et contrôle croisé des 5 cas (point 7), consignés dans le README du corpus.

## Critères d'acceptation

- [ ] Mailpit de production épinglé (tag et empreinte dans le manifeste), `AutoUpdate` retiré, Parties 1 et 5 de la doc V1 corrigées.
- [ ] Au moins 60 cas couvrant toutes les familles du tableau, chacun avec `.eml`, enveloppe, description et source ; lot 1 de 20 cas remis à [1.2](001-02-essais-de-faisabilite.md).
- [ ] Capture rejouée en CI sans différence ; deux captures successives identiques.
- [ ] Script d'anonymisation relu (revue tracée dans la PR) ; `tools/lint` vert ; aucun original versionné.
- [ ] Relevé de production consigné sans contenu ; contrôle croisé banc et production identique sur 5 cas.
- [ ] Chaque constat relié à au moins un cas ; D12 confirmée ou amendée dans [1.1](001-01-decisions-architecture.md) ; écarts inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Points d'attention

> ⚠️ Ce corpus est capturé sur le chemin V1 : Mailpit reçoit le mail directement, comme en production jusqu'au jalon 9. Quand Postfix livre au relais Elixir, s'ajoutent un `Received` et la suppression de `Content-Length` et `Resent-Bcc` (`message_drop_headers`, EC-15) ; les réécritures pour les clients locaux sont désactivées ([D11](001-01-decisions-architecture.md)). L'oracle à travers Postfix est donc `expected/postfix/` de [8.7](008-07-corpus-a-travers-postfix.md), pas `expected/v1/` seul.

> 🔒 Aucun mail réel n'entre tel quel dans le dépôt. Le relevé de production ne copie aucun contenu de mail : seulement des noms de clés et des comptages.

- Épingler retarde les correctifs de sécurité de Mailpit, exposé sur le port 25 jusqu'à la bascule de la réception ([9.3](009-03-bascule-de-production.md)). Il faut suivre les avis de sécurité de Mailpit. Une montée de version suit la procédure du point 9, jamais une mise à jour automatique.
- Le comportement de Mailpit peut dépendre de ses options. Le banc reprend donc exactement `mailpit.env` de production, secrets mis à part.
- `JSON_INVALID_UTF8_SUBSTITUTE` est appliqué par le relais PHP, après Mailpit. Le relais Elixir doit reproduire les octets finaux, pas l'étape intermédiaire.
- Les gros cas (8 Mio, 50 Mo, 1001 pièces) rallongent le job : ils portent l'étiquette « lent » et restent dans la capture de référence.
- Points ouverts : limite de taille et de destinataires de Mailpit (`250-SIZE` absent ? `MP_SMTP_MAX_RECIPIENTS` à 100 ?), traitement des `OtherParts`, `Received` ajouté par Mailpit pour chaque cas (à vérifier sur le banc). Si sa longueur varie d'une capture à l'autre (date, adresse du client), `Size` varie aussi : on le vérifie alors par `Size - raw_size` = longueur de ce `Received`, au lieu de l'ajouter à la liste fermée sans justification.
