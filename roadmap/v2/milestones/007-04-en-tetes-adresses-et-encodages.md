# Étape 7.4 — En-têtes, adresses et encodages

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md) ; [1.5 — Corpus MIME de référence](001-05-corpus-mime-de-reference.md), [1.2](001-02-essais-de-faisabilite.md) (E4) ; [8.7 — Corpus à travers Postfix](008-07-corpus-a-travers-postfix.md) pour la parité sur les octets livrés par Postfix · **Taille** : L

## Objectif

Des modules purs `AmnesicRelay.Mime.*` reçoivent le brut et l'enveloppe. Ils produisent les champs d'en-tête du JSON du contrat : `Headers`, `From`, `To`, `Cc`, `Bcc`, `ReplyTo`, `ReturnPath`, `Subject`, `Date`, `MessageID`, `Tags` et `Username`. Ils fournissent aussi les primitives de décodage (RFC 2047, RFC 2231, jeux de caractères) que [7.5](007-05-arbre-mime-pieces-et-apercu.md) réutilise. Pour le vérifier, on injecte en entrée `expected/postfix/delivered.eml` et `delivered-envelope.json` ([8.7](008-07-corpus-a-travers-postfix.md)), pour 100 % des cas du corpus. Ces champs doivent alors être égaux à ceux du JSON Mailpit de référence (`expected/v1/normalized.json`, [1.5](001-05-corpus-mime-de-reference.md)), ou l'écart doit porter un numéro du registre de [1.3](001-03-specification-du-contrat-v1.md). Les modules ne lèvent jamais d'exception, quels que soient les octets reçus.

## Existant V1

- **Qui analyse** : Mailpit (Go, `net/mail` et enmime). Le relais PHP recopie son résumé de recherche, moins `Read`, plus `ReturnPath`, `Date`, `Text`, `HTML` et `Headers` du mail complet ; `Headers` vaut `{}` s'il est vide ([`Worker.php`](../../../relay/src/Worker.php), R-DLV-04).
- **Validation de l'API** ([`Message.php`](../../../api/src/Mailpit/Message.php), [`Address.php`](../../../api/src/Mailpit/Address.php), MSG-05, MSG-06) :
  - `From` vaut `null` ou un objet `{Name, Address}` de textes, sinon `champ « From » : adresse invalide` ;
  - `To` : `champ « To » : liste attendue` ;
  - `Headers` est un objet dont chaque valeur est une liste de textes, sinon `champ « Headers.<Nom> » : liste de textes attendue` ;
  - `Date` vaut `null`, `''`, ou commence par `0001-01-01` (date zéro de Go) : pas de date. Une autre valeur illisible donne `champ « Date » : date invalide` ;
  - un `422` est un refus définitif. Un champ mal formé fait donc passer le mail en `failed`.
- **Valeurs absentes** : `null` vaut `''` pour les champs texte, donc `Username: null` passe. Coupes à l'écriture, sans refus : `Subject` et `MessageID` à 998 caractères, `ReturnPath` à 320 (MSG-14).
- **Périmètre des jetons** : `To`, `Cc` et `Bcc`, trimés et en minuscules, alimentent la table des destinataires. Elle décide quel jeton de liste voit quel mail (MSG-15). Un destinataire d'enveloppe absent de `Bcc` serait invisible pour son jeton.
- **Constats du corpus** ([1.5](001-05-corpus-mime-de-reference.md), `v2/contract/corpus/README.md`) : canonisation des noms d'en-têtes et décodage des valeurs, `MessageID` absent, `ReturnPath`, `Date` nulle, `Tags` issus de `X-Tags`, règle du `Bcc`.
- **`Received`** : le JSON de référence vient de Mailpit, qui reçoit le mail sans Postfix devant. Il contient le `Received` que Mailpit ajoute (normalisé en `<RECEIVED-MAILPIT>`, [1.5](001-05-corpus-mime-de-reference.md)), compté dans son `Size`. Le brut que Postfix livre au relais en LMTP (`delivered.eml`, [8.7](008-07-corpus-a-travers-postfix.md)) porte au contraire le `Received` de Postfix et pas celui de Mailpit. Les autres écarts dus à Postfix sont mesurés en 8.7 :
  - `Received` de Postfix (EC-12) ;
  - en-têtes retirés par `message_drop_headers = content-length, resent-bcc` ([8.3](008-03-transport-lmtp-et-file.md)), EC-15 ;
  - en-tête plus long que `header_size_limit` ([8.5](008-05-limites-et-protections.md)), EC-17 ;
  - `Received` de Mailpit absent (EC-20).

## Travail à réaliser

1. **Bibliothèques** (E4) : on garde la bibliothèque MIME pressentie (`mimemail` de `gen_smtp` ou le paquet Hex `mail`, à vérifier) seulement si E4 a passé 18 cas sur 20. Sinon, on écrit l'analyseur sur nos propres primitives, prévu dans cette étape et dans [7.5](007-05-arbre-mime-pieces-et-apercu.md). Dans les deux cas, la bibliothèque reste derrière nos modules, et aucun type qui en vient ne sort de `AmnesicRelay.Mime`. Pour les jeux de caractères, on compare :
   - une NIF `iconv` (paquet Hex à vérifier ; modules `gconv` de la glibc présents dans `debian:trixie-slim`, à vérifier) ;
   - `codepagex`, en Elixir pur (couverture des jeux multi-octets à vérifier).

   Le choix, avec ses mesures, est consigné dans 001-01 (D12).
2. **`AmnesicRelay.Mime.Header`** :
   - le bloc d'en-têtes s'arrête à la première ligne vide. Un LF seul est toléré comme fin de ligne ;
   - les valeurs sont dépliées (CRLF suivi d'un blanc : le CRLF est retiré), puis le premier blanc après `:` est retiré ;
   - une ligne sans `:` est ignorée, ou rattachée selon le corpus ;
   - noms canonisés comme Go `textproto.CanonicalMIMEHeaderKey` ([D12](001-01-decisions-architecture.md)) : majuscule en tête et après chaque tiret, minuscules ailleurs (`Message-Id`, `Dkim-Signature`). Un nom qui contient un espace ou un octet invalide reste tel quel (à vérifier sur le corpus) ;
   - `Headers` : nom → liste des valeurs dans l'ordre d'apparition. Valeurs non décodées, comme Mailpit d'après le constat du corpus (à vérifier) ;
   - un bloc vide donne `{}`. L'ordre des clés est hors contrat ([D3](001-01-decisions-architecture.md)).
3. **`AmnesicRelay.Mime.Charset.to_utf8/2`** : il ne lève jamais d'exception.
   - Alias normalisés : `latin1`, `iso_8859-1`, `cp1252`, `utf8`, guillemets et casse ;
   - jeux couverts au minimum par le corpus : `utf-8`, `us-ascii`, `iso-8859-1`, `iso-8859-15`, `windows-1252`, `koi8-r`, `iso-2022-jp`, `shift_jis`, `gb18030` ;
   - jeu inconnu ou octets invalides : règle du corpus. Mailpit remplace-t-il par U+FFFD octet par octet, ou essaie-t-il un autre jeu ? (à vérifier). La fonction `AmnesicRelay.Mime.Utf8.sanitize/1` doit reproduire les octets finaux du corpus. On la compare à `String.replace_invalid/2`, dont la règle de remplacement n'est peut-être pas la même (à vérifier) ;
   - toute chaîne qui sort de `AmnesicRelay.Mime` est de l'UTF-8 valide. Le caractère U+0000 est gardé ; l'API le retire (EC-07).
4. **`AmnesicRelay.Mime.Encoded`** :
   - RFC 2047 : mots `=?jeu?B?…?=` et `=?jeu?Q?…?=`, lettre d'encodage sans casse, `_` vaut une espace en `Q`, blanc retiré entre deux mots encodés adjacents, suffixe de langue `*fr` ignoré ;
   - un mot mal formé (base64 invalide, jeu inconnu) est gardé tel quel, ou décodé au mieux, selon le corpus ;
   - mots encodés dans une chaîne entre guillemets : règle du corpus ;
   - RFC 2231 : `nom*=utf-8''%E2%82%AC`, suites `nom*0*=`, `nom*1=` remises dans l'ordre, segments encodés et non encodés mêlés. Utilisé pour `FileName` en [7.5](007-05-arbre-mime-pieces-et-apercu.md).
5. **`AmnesicRelay.Mime.Address`**, analyse des listes RFC 5322 en `{Name, Address}` :
   - nom affiché en mots ou entre guillemets (échappements), décodé en RFC 2047 ;
   - adresse entre chevrons, route obsolète `<@a,@b:x@y>` réduite à `x@y`, commentaires imbriqués ignorés ;
   - groupes aplatis : `Undisclosed recipients:;` ne donne rien, et `grp: a@x, b@y;` donne deux adresses ;
   - casse et domaine gardés tels quels (pas de conversion IDN) ;
   - une entrée illisible ne fait pas échouer la liste : elle est ignorée, ou gardée brute avec `Name` vide, selon le corpus. Go `ParseAddressList` rejette toute la liste à la première erreur, et le repli de Mailpit dans ce cas est à relever (à vérifier).
6. **Champs** (`AmnesicRelay.Mime.Envelope.fields/2`) :

   | Champ | Règle |
   |---|---|
   | `From` | première adresse du premier `From` ; `null` si absent ou illisible |
   | `To`, `Cc`, `ReplyTo` | listes, `[]` si absentes ; plusieurs en-têtes du même nom concaténés (à confirmer par le corpus) |
   | `Bcc` | [D11](001-01-decisions-architecture.md) : adresses de l'en-tête `Bcc` s'il subsiste, puis destinataires d'enveloppe absents de `To` et `Cc`, comparés en minuscules, sans doublon. Enveloppe lue dans la file ([7.3](007-03-file-d-attente-postgresql.md)), octets non UTF-8 assainis par `Utf8.sanitize/1`. `Name` vide pour ceux de l'enveloppe, ordre selon le corpus |
   | `ReturnPath` | `MAIL FROM` de l'enveloppe ; `<>` donne `""`. Le client LMTP de Postfix n'ajoute pas d'en-tête `Return-Path` |
   | `Subject` | `Subject` déplié et décodé ; `""` si absent |
   | `MessageID` | `Message-Id` sans chevrons ni blancs autour ; `""` si absent. Postfix n'en ajoute pas pour un client distant (`local_header_rewrite_clients =` vide, à vérifier en [8.7](008-07-corpus-a-travers-postfix.md)) |
   | `Date` | RFC 5322 et formes obsolètes (jour absent, année sur 2 chiffres, secondes absentes, fuseaux nommés `UT`, `GMT`, `EST`… `PDT`, militaires, commentaire final), rendue en RFC 3339 avec le décalage d'origine (`2026-11-08T21:15:01+01:00`) ; `null` si absente ou illisible |
   | `Tags` | valeurs de `X-Tags` séparées par des virgules, trimées, sans doublon, comme Mailpit ; `[]` sinon ([D12](001-01-decisions-architecture.md)). Casse, ordre et nettoyage des caractères suivent le corpus (à vérifier) |
   | `Username` | `null` ([D12](001-01-decisions-architecture.md)) |

   La sortie de `Date` est toujours une date RFC 3339 valide ou `null`. Le relais n'envoie jamais une valeur que l'API refuserait par un `422`.
7. **Classes d'équivalence du comparateur** : les valeurs que l'API enregistre de la même façon prennent, si le corpus les confirme, le numéro libre suivant du registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-34 et au-delà) :
   - `Username` : `null` et `""` ;
   - `Date` : `null` et la date zéro de Go, si le corpus la montre ;
   - ordre des clés de `Headers`.

   Le comparateur de parité les accepte, et aucune autre différence. Pour la chaîne Postfix, il prend les options du comparateur de [1.5](001-05-corpus-mime-de-reference.md) que 8.7 utilise : `<RECEIVED-MAILPIT>` retiré des en-têtes attendus (EC-20), `Received` de Postfix attendu en plus (EC-12), `Size` attendu égal à la taille de `delivered.eml` ([7.5](007-05-arbre-mime-pieces-et-apercu.md)).
8. **Parité** : le test `AmnesicRelay.Mime.ParityTest` lit les entrées de `v2/contract/corpus/cases/*/expected/postfix/` et les compare à `expected/v1/`, champ par champ, avec les options du point 7, hors `ID` (EC-09) et `Created` (EC-10). Les autres différences admises sont listées dans `v2/relay/test/parite/ecarts.exs` (cas, champ, numéro du registre : EC-15, EC-17…) ; toute autre fait échouer. Les gros cas, recréés par `tools/generate`, sont en `:lent`. Tant que 8.7 n'a pas produit `expected/postfix/`, le test tourne sur `message.eml` et `envelope.json` de chaque cas, avec l'option de 1.5 pour un cas reçu directement en LMTP : `<RECEIVED-MAILPIT>` retiré (EC-20), `Size` attendu égal à la taille de `message.eml`, aucun `Received` de Postfix attendu. Le rapport complet du relais (tous les champs) est produit en [7.10](007-10-tests-et-ci.md).

## Comportements à préserver

| Champ ou règle | V1 (Mailpit, puis relais PHP) | V2 | |
|---|---|---|---|
| Noms d'en-têtes | canonisés par Go (`Message-Id`) | même canonisation | préservé |
| `Headers` vide | `{}` | `{}` | préservé |
| `From` absent | `null` | `null` | préservé |
| Destinataires d'enveloppe hors `To`/`Cc` | dans `Bcc` (constat du corpus) | règle [D11](001-01-decisions-architecture.md) | préservé ; périmètre des jetons |
| `ReturnPath` | expéditeur d'enveloppe ; `""` pour `<>` | `MAIL FROM` | préservé |
| `Date` absente | `null` ou date zéro | `null` | équivalent (point 7) |
| `Username` | `""` | `null` | équivalent (point 7) |
| `Tags` | `X-Tags`, sinon `[]` | identique | préservé |
| `Received` de Postfix, en-têtes retirés par `message_drop_headers`, en-tête trop long | absents (pas de Postfix en V1) | présents, ou retirés, ou coupés par Postfix | écarts EC-12, EC-15 et EC-17, visibles au jalon 9 |
| `Received` ajouté par Mailpit | un de plus dans `Headers.Received`, compté dans `Size` | absent | écart EC-20 (point 7) |
| Jamais de champ refusé par un `422` | Mailpit produisait des valeurs valides | sorties toujours valides | préservé |

## Tests

- **Portés** : il n'existe aucun test d'analyse en V1 (Mailpit l'assurait). Les cas de E4 ([1.2](001-02-essais-de-faisabilite.md)) deviennent des tests ExUnit nommés d'après leur cas du corpus. Les assertions de [`WorkerTest.php`](../../../relay/tests/WorkerTest.php) sur la forme du JSON (`ReturnPath`, `Date`, `Headers` à `{}`, pas de `Read`) sont portées en [7.6](007-06-worker-et-client-api.md).
- **Unitaires** (`v2-relay`) :
  - canonisation (`content-type`, `X-MAILER`, `dkim-signature`, nom avec espace) ;
  - dépliage (CRLF, LF seul, tabulation) ;
  - RFC 2047 (B, Q, mots adjacents, mot mal formé, jeu inconnu) et RFC 2231 (suites, segments mêlés) ;
  - adresses (groupes, commentaires, route obsolète, guillemets échappés, entrée illisible au milieu d'une liste) ;
  - `Bcc` (To A et RCPT B donnent B dans `Bcc` ; casse différente ; en-tête `Bcc` présent ; adresse d'enveloppe non UTF-8) ;
  - dates (toutes les formes du point 6, date impossible donnant `null`).
- **Propriétés** (StreamData) : sur des octets aléatoires, aucune exception, sortie en UTF-8 valide, `Date` valide ou `null`. Décoder l'encodage RFC 2047 d'un texte UTF-8 redonne le texte.
- **Parité** : `ParityTest` sur 100 % du corpus, en CI ; les gros cas en `:lent`.

## Critères d'acceptation

- [ ] Choix des bibliothèques consigné dans 001-01, avec le résultat de E4.
- [ ] `ParityTest` vert sur 100 % des cas, sur les octets livrés par Postfix ([8.7](008-07-corpus-a-travers-postfix.md)) : chaque différence admise porte un numéro du registre de [1.3](001-03-specification-du-contrat-v1.md).
- [ ] Le test de propriété tourne sur au moins 10 000 entrées sans exception.
- [ ] Aucune sortie ne déclenche un `422` de la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md) quand on l'envoie à la fausse API.
- [ ] Le test « To A, RCPT B » donne B dans `Bcc`, en minuscules dans la table des destinataires de la fausse API.

## Points d'attention

- Le corpus fait foi, pas la lecture du code de Mailpit ni les RFC ([1.5](001-05-corpus-mime-de-reference.md)) : en cas de doute, on ajoute un cas au corpus plutôt que de deviner.
- Les octets non UTF-8 dans les en-têtes bruts (en-têtes 8 bits sans RFC 2047) sont fréquents dans les vrais mails. Leur sort doit être fixé par au moins un cas du corpus.
- `Bcc` décide de la visibilité d'un mail pour un jeton de liste : une erreur ici est une fuite ou une perte de visibilité, pas un détail d'affichage.
- Un nom d'en-tête mal canonisé passe la validation, mais change ce qu'affichent le Dashboard et l'API : il compte comme un écart.
- Le corpus est capturé par le Mailpit épinglé de production ([D27](001-01-decisions-architecture.md)) : une montée de version de Mailpit avant son retrait ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) impose une nouvelle capture et la revue de `ecarts.exs`.
