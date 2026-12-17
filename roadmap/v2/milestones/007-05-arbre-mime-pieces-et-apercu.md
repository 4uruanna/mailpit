# Étape 7.5 — Arbre MIME, pièces et aperçu

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.4](007-04-en-tetes-adresses-et-encodages.md), [7.3](007-03-file-d-attente-postgresql.md) · **Taille** : L

## Objectif

À partir d'un mail de la file, `AmnesicRelay.Mime.analyze/2` produit le JSON complet du contrat, sauf `Truncated`, qui revient à [7.7](007-07-troncature.md) :
- `ID` et `Created` repris de la file ;
- les champs de [7.4](007-04-en-tetes-adresses-et-encodages.md) ;
- `Text`, `HTML`, `Snippet`, `Size`, `Attachments` et `Parts` ;
- une table qui situe chaque pièce dans le brut.

Ce résultat est figé dans la file à la première analyse réussie ([D12](001-01-decisions-architecture.md)). Chaque essai, `resend` et `retry-failed` le réutilise. Pour le vérifier :
- la parité du corpus (tous les champs et `parts.json`) n'a aucun écart hors registre ;
- un mail de 1001 pièces part dégradé au lieu d'être refusé ;
- une exception du parseur fait passer le mail en `failed` avec la raison « analyse impossible ».

## Existant V1

- **Pièces** (`parts()` de [`Worker.php`](../../../relay/src/Worker.php), R-DLV-05) :
  - les listes `Inline` puis `Attachments` de Mailpit donnent `Kind` `inline` puis `attachment` ;
  - une entrée sans `PartID` est ignorée ;
  - `FileName`, `ContentType` et `ContentID` valent `''` par défaut, `Size` vaut `max(0, entier)` ;
  - le SHA-256 est en minuscules et part dans `X-Content-SHA256`, pas dans le JSON ;
  - ordre : pièces intégrées d'abord, pièces jointes ensuite.
- **Contenu d'une pièce** : téléchargé depuis Mailpit, avec une borne de taille et un double contrôle d'empreinte (R-DLV-08). Ce mécanisme devient obsolète : le relais lit son propre brut.
- **Validation de l'API** ([`Part.php`](../../../api/src/Mailpit/Part.php), [`Message.php`](../../../api/src/Mailpit/Message.php), MSG-07) :
  - `PartID` doit suivre `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$`, car il sert de nom de fichier en V1 ;
  - `Kind` vaut `attachment` ou `inline` ;
  - au plus 1000 pièces, sinon `champ « Parts » : 1000 pièces au maximum` ; un doublon donne `champ « Parts » : PartID « 2 » en double`. Les deux sont des `422`, donc des refus définitifs (`relay-failed` en V1) ;
  - une pièce plus grosse que `max_attachment_size` est marquée `too_large` et jamais réclamée (MSG-16). Le défaut est de 8 Mio ; la production a une valeur plus basse, relevée en [1.5](001-05-corpus-mime-de-reference.md).
- **Fusion d'un même ID** : une pièce déclarée n'est jamais retirée. Une pièce déjà reçue avec une autre empreinte donne `409`, un refus définitif (MSG-12, MSG-16, PART-04). Deux analyses différentes du même mail bloquent donc sa livraison.
- **Contenu** : `Text` et `HTML` valent `''` si absents ; le Dashboard remplace `cid:` grâce à `ContentID` ; `Snippet` est coupé à 1000 caractères par l'API (MSG-14).
- **Constats du corpus** ([1.5](001-05-corpus-mime-de-reference.md)) : longueur et forme du `Snippet`, `Text` dérivé du HTML ou non, `PartID` d'une racine non multipart, `Kind` d'une image `related` sans disposition. La référence est `expected/v1/parts.json` : PartID → taille, SHA-256 ou `too_large`. Postfix ne touche pas aux corps ([8.3](008-03-transport-lmtp-et-file.md)) : les pièces livrées en LMTP sont celles que Mailpit a vues.
- **Exceptions** : en V1, toute exception imprévue du worker est passagère et retentée sans fin (R-DLV-13).

## Travail à réaliser

1. **Arbre** (`AmnesicRelay.Mime.Tree`) : il parcourt le brut (`load_raw/1` de [7.3](007-03-file-d-attente-postgresql.md)) et produit des nœuds avec leurs positions (en-têtes, début et fin du corps), sans copier les corps. Il gère :
   - frontières RFC 2046 : en début de ligne, blancs de fin tolérés, préambule et épilogue ignorés, frontière finale absente (le corps va jusqu'à la fin du parent), frontière entre guillemets ;
   - `multipart/*` imbriqués. `message/rfc822` est une feuille (pièce jointe), sauf si le corpus montre que Mailpit y descend (à vérifier) ;
   - bornes contre l'abus : 50 niveaux et 10 000 nœuds au plus. Au-delà, le reste est une feuille opaque.
2. **`PartID`**, numérotation de Mailpit et enmime : enfants de la racine `1`, `2`…, imbrication `1.2`, `2.1.4`. Celui d'une racine non multipart suit le constat du corpus (à vérifier). Un nœud au-delà de 10 niveaux, ou dont un rang dépasse 9999, sort du motif de l'API : il n'est pas déclaré (point 7). Les doublons sont impossibles, car un chemin est unique.
3. **Rôles des feuilles**, selon les règles de Mailpit relevées dans le corpus (à vérifier cas par cas) :
   - le premier `text/plain` hors pièce jointe donne `Text`, le premier `text/html` donne `HTML` ;
   - `Content-Disposition: attachment` donne `Kind: attachment` ;
   - une feuille intégrée (`inline`, ou `Content-ID` dans un `multipart/related`, ou image `related` sans disposition) donne `Kind: inline` ;
   - une feuille ni texte principal, ni intégrée, ni jointe n'est pas déclarée, comme les « autres parties » de Mailpit ;
   - un second `text/plain`, et `format=flowed`, suivent le corpus.
4. **Décodage** :
   - `base64` tolérant : caractères hors alphabet ignorés, bourrage manquant accepté ;
   - `quoted-printable` : sauts souples, `=XY` invalide gardé tel quel ;
   - `7bit`, `8bit`, `binary` ; un encodage inconnu donne le contenu tel quel ;
   - le jeu de caractères de `Text` et `HTML` passe par `Charset.to_utf8/2` ([7.4](007-04-en-tetes-adresses-et-encodages.md)). Le jeu annoncé dans une balise `<meta>` du HTML suit le corpus (à vérifier) ;
   - les pièces sont décodées par morceaux pour la taille et le SHA-256 : aucune pièce décodée n'est gardée entière en mémoire.
5. **Champs du message** :

   | Champ | Règle |
   |---|---|
   | `ID` | colonne `id` de la file ([7.3](007-03-file-d-attente-postgresql.md), [D9](001-01-decisions-architecture.md)) |
   | `Created` | `created_ms`, rendu en UTC à la milliseconde : `2026-11-08T20:15:03.123Z` ([D10](001-01-decisions-architecture.md)) |
   | `Text` | partie texte décodée ; sans partie texte, texte dérivé du HTML si le corpus le montre (à vérifier), sinon `""` |
   | `HTML` | partie HTML décodée, `""` si absente |
   | `Snippet` | algorithme de Mailpit reproduit d'après le corpus : source, blancs compressés, longueur, points de suspension (à vérifier) |
   | `Size` | `raw_size`, le brut tel que livré par Postfix, `Received` de Postfix compris ([D12](001-01-decisions-architecture.md), EC-12). Le `Received` que Mailpit ajoutait n'existe plus, d'où un `Size` différent de la référence (EC-20, [7.4](007-04-en-tetes-adresses-et-encodages.md), point 7) |
   | `Attachments` | nombre de pièces déclarées avec `Kind: attachment` |
   | `Parts` | pièces intégrées puis jointes, chacune dans l'ordre de l'arbre |

   Pour chaque pièce : `PartID` ; `Kind` ; `FileName` (`filename` de `Content-Disposition`, sinon `name` de `Content-Type`, décodés en RFC 2231 et 2047, `""` sinon, jamais coupé, car l'API coupe à 255) ; `ContentType` (type et sous-type en minuscules, sans paramètres, à confirmer par le corpus) ; `ContentID` (sans chevrons ni blancs, `""` sinon) ; `Size` (taille décodée). Aucun champ hors contrat n'est ajouté : l'enveloppe et `XFORWARD` restent dans la file, que `show` affiche ([7.8](007-08-refus-archive-et-commandes.md)).
6. **Texte dérivé du HTML** : un module à part, `AmnesicRelay.Mime.HtmlText`, dont la sortie est comparée au corpus. On n'écrit ce module que si le constat montre que Mailpit dérive le texte. Les écarts restants, comme ceux du `Snippet`, prennent le numéro libre suivant du registre (EC-34 et au-delà) et sont publiés en [9.6](009-06-documentation-de-la-reception.md).
7. **Dégradation au lieu d'un `422`** :
   - au-delà de 1000 pièces, ou pour un nœud hors du motif de `PartID`, seules les 1000 premières pièces valides sont déclarées, dans l'ordre du point 5 ;
   - `Attachments` compte les pièces déclarées, pour rester cohérent avec `Parts` ;
   - le relais journalise `WARN mail <ID> : <n> pièce(s), seules les 1000 premières sont déclarées`, ou `… <k> pièce(s) hors numérotation ignorée(s)`.

   C'est un écart volontaire (en V1 : `422`, puis `relay-failed`), déjà inscrit au registre de [1.3](001-03-specification-du-contrat-v1.md) sous EC-14. Le cas de 1001 pièces du corpus le montre.
8. **Analyse figée** ([D12](001-01-decisions-architecture.md)) :
   - `analyze/2` tourne dans une tâche à part, avec `:max_heap_size` (1 Gio) et un délai de 120 s. Le worker l'appelle avant le premier envoi ([7.6](007-06-worker-et-client-api.md)), jamais pendant la session LMTP. `:max_heap_size` se compte en mots : 1 Gio vaut 134 217 728 mots de 8 octets. Les gros binaires, hors du tas du processus, n'y sont comptés qu'avec l'option `include_shared_binaries` (OTP 27 et suivants, à vérifier) : la vraie borne reste le décodage par morceaux du point 4 ;
   - avant d'analyser, `raw_sha256` est vérifié ([7.3](007-03-file-d-attente-postgresql.md)) ;
   - en cas de succès, `freeze_analysis/2` écrit dans la même ligne de la file, en une transaction : `analysis_json` (`bytea`, octets exacts du JSON du message), `parts_index` (`jsonb` : pour chaque `PartID`, position, longueur, encodage, taille décodée et SHA-256) et `analysis_release` (version de la release). Le JSON est gardé en `bytea`, pas en `jsonb`, qui changerait l'ordre des clés et donc les octets envoyés ([7.6](007-06-worker-et-client-api.md), [7.7](007-07-troncature.md)) ;
   - ensuite, le JSON n'est plus jamais recalculé. Le worker lit les pièces dans le brut grâce à `parts_index`, et vérifie leur empreinte avant l'envoi. Un écart fait passer le mail en `failed` avec la raison `brut corrompu` ;
   - une exception, le dépassement du tas ou du délai donne `mark_failed(id, "analyse impossible : <raison courte>")`, puis `ERROR mail <ID> refusé : analyse impossible (<raison>)`. Le mail est relançable après correction par `retry-failed --reparse`. Ce dernier n'est permis que si l'API n'a jamais accepté le mail (`api_seen` faux, [7.8](007-08-refus-archive-et-commandes.md)).
9. **Parité complète** : `ParityTest` ([7.4](007-04-en-tetes-adresses-et-encodages.md)) est étendu à tous les champs et à `parts.json` (PartID, taille, SHA-256, `too_large`). La fausse API applique la valeur de production de `max_attachment_size` relevée en [1.5](001-05-corpus-mime-de-reference.md) et notée dans le manifeste du corpus, jamais le défaut de 8 Mio.

## Comportements à préserver

| V1 | V2 | |
|---|---|---|
| Numérotation `PartID` de Mailpit (R-V2-PARTS) | identique, vérifiée par le corpus | préservé |
| `Kind` dans `inline`/`attachment` ; intégrées puis jointes (R-DLV-05) | identique | préservé |
| `FileName`, `ContentType`, `ContentID` à `''` par défaut ; `ContentID` sans chevrons | identique | préservé |
| `Size` d'une pièce = taille décodée ; SHA-256 en minuscules | identique, calculés par morceaux | préservé |
| `Text`, `HTML` à `''` si absents ; `Snippet` de Mailpit | identique d'après le corpus ; écart restant au registre (point 6), publié en [9.6](009-06-documentation-de-la-reception.md) | préservé |
| `Size` du message (brut stocké par Mailpit, son `Received` compris) | brut livré par Postfix, sans le `Received` de Mailpit | écarts EC-12 et EC-20 ([7.4](007-04-en-tetes-adresses-et-encodages.md)) |
| Plus de 1000 pièces : `422`, puis `relay-failed` | 1000 pièces déclarées, WARN | écart volontaire EC-14 |
| Même mail, même analyse (Mailpit stable) | analyse figée à la première réussite | préservé |
| Exception imprévue : retentée sans fin (R-DLV-13) | exception d'analyse : `failed`, « analyse impossible » | changement volontaire : un plantage déterministe ne boucle plus |

## Tests

- **Portés** : aucun test d'analyse en V1. Les assertions de [`WorkerTest.php`](../../../relay/tests/WorkerTest.php) sur la liste des pièces (ordre, valeurs par défaut, doublon de `PartID`) deviennent des tests de `Parts`.
- **Unitaires** (`v2-relay`) :
  - frontières : finale absente, blancs de fin, préambule, trois niveaux, frontière entre guillemets ;
  - `base64` sale et `quoted-printable` cassé ;
  - `PartID` : racine non multipart, `mixed` avec `alternative` et `related` ;
  - `Kind` d'une image `related` sans disposition ;
  - `FileName` en RFC 2231 et 2047 ;
  - 1001 pièces, puis 1000 déclarées et un WARN ; 11 niveaux, puis le nœud est ignoré.
- **Analyse figée** :
  - un second appel relit `analysis_json` ;
  - avec un module d'analyse remplacé par un autre comportement (injection), le JSON envoyé ne change pas ;
  - exception injectée, puis `failed` avec la raison ; tas dépassé, puis `failed` ;
  - `analysis_json` relu octet pour octet après un redémarrage.
- **Propriétés** (StreamData) : sur des arbres MIME générés au hasard, aucune exception, `PartID` uniques et conformes au motif, et pour chaque pièce, la taille et le SHA-256 calculés par morceaux égalent ceux du contenu décodé en entier.
- **Parité** : 100 % du corpus, tous les champs et `parts.json`. Le cas de 50 Mo (`:lent`) reste sous 1 Gio de mémoire pour la BEAM.

## Critères d'acceptation

- [ ] `ParityTest` étendu, vert sur 100 % des cas ; chaque différence admise porte un numéro du registre.
- [ ] Constats `Snippet`, `Text` dérivé, `PartID` racine et `Kind` des images `related` appliqués, et cités par leurs cas dans les tests.
- [ ] Écart EC-14 « plus de 1000 pièces » du registre de [1.3](001-03-specification-du-contrat-v1.md) couvert par le cas de 1001 pièces.
- [ ] Après une première analyse réussie, aucun chemin de code ne réanalyse un mail sans `--reparse`.
- [ ] Une exception du parseur ne fait jamais tomber le worker : le mail suivant part normalement.

## Points d'attention

- `Text` dérivé du HTML et `Snippet` sont les champs les plus durs à reproduire. On commence par les mesurer sur le corpus avant d'écrire du code, et on publie les écarts plutôt que de viser une copie octet par octet d'un convertisseur Go.
- L'analyse figée double à peu près la place d'un mail dans la base (le brut, plus `analysis_json` qui contient `Text` et `HTML`). Le plafond de la file ([7.3](007-03-file-d-attente-postgresql.md)) ne compte que le brut ; le budget disque de [2.4](002-04-serveur-postgresql.md) et le plafond de l'archive ([7.8](007-08-refus-archive-et-commandes.md)) doivent en tenir compte.
- Corriger le parseur ne change pas les mails déjà analysés : c'est voulu (MSG-16). Le seul recours est `--reparse` sur un mail jamais accepté.
- `winmail.dat` (TNEF) et les pièces chiffrées restent des pièces jointes opaques, comme dans Mailpit (à vérifier sur un cas du corpus).
