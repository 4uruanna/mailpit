# Étape 3.3 — Objets valeur et parseurs

> **Jalon** : [Jalon 3 — API Phoenix : socle, données et hébergement](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.1 — Projet, configuration et journal](003-01-projet-configuration-et-journal.md) · **Taille** : M

## Objectif

Les règles de forme que la V1 répartit entre `App\Mailpit` et quelques actions existent en modules Elixir purs, partagés par l'API et le Dashboard : adresses, motifs, domaines, préfixes, ID, PartID, `since`, entiers, longueurs et coupes de texte. Leur spécification est l'ensemble des tables de cas des tests PHP, rejouées à l'identique. Pour les motifs, un test de propriété prouve sur PostgreSQL que la comparaison en mémoire et la requête SQL donnent le même résultat.

## Existant V1

- **`Address`** ([`api/src/Mailpit/Address.php`](../../../api/src/Mailpit/Address.php), VO-01) :
  - `normalize` = `mb_strtolower(trim())`, où `trim` PHP retire ` \t\n\r\0\x0B` ;
  - `parse` : texte non vide, au plus 320 **octets**, `filter_var(FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)` ; accents permis dans la partie locale, « Alice <a@b> » refusé.
- **`AddressPattern`** ([`api/src/Mailpit/AddressPattern.php`](../../../api/src/Mailpit/AddressPattern.php), VO-02, PAT-01 à PAT-07) :
  - `*` fusionne les jokers consécutifs ;
  - un nouveau motif a un seul `*`, placé avant le dernier `@`, et doit être une adresse valide ; règle affichée : « un seul joker « * », avant le @ » ;
  - `matches` : préfixe exact, segments du milieu au plus tôt, dernier segment en fin d'adresse sans chevauchement (`ab*ba` ne couvre pas `aba`), comparaison octet par octet ;
  - `toLike` : échappe `!`, `%`, `_` avec `!`, puis `*` → `%`, pour `LIKE ? ESCAPE '!'` en binaire ;
  - les anciens motifs à plusieurs jokers restent compris par `matches` et `toLike` (PAT-07).
- **`Domain`** ([`api/src/Mailpit/Domain.php`](../../../api/src/Mailpit/Domain.php), VO-03) :
  - `@` initial et point final retirés ; au plus 253 caractères, au moins 2 labels ;
  - labels `[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?`, donc pas d'accent ni de `_` ;
  - `of()` = ce qui suit le dernier `@`.
- **`Prefix`** ([`api/src/Mailpit/Prefix.php`](../../../api/src/Mailpit/Prefix.php), VO-04) :
  - joker final retiré ; 1 à 32 caractères ; `^[a-z0-9][a-z0-9._+-]*$` ; pas de `..` ;
  - `overlaps` : l'un commence par l'autre ;
  - `pattern` = `préfixe*@domaine` ;
  - `covers` : préfixe + domaine de l'organisation.
- **ID et PartID** : `Message::ID_PATTERN` `^[A-Za-z0-9_-]{1,64}$` et `Part::ID_PATTERN` `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` ([`Message.php`](../../../api/src/Mailpit/Message.php), [`Part.php`](../../../api/src/Mailpit/Part.php)).
- **`since`** (`ListMessagesAction::date()`, [`api/src/Action/Api/ListMessagesAction.php`](../../../api/src/Action/Api/ListMessagesAction.php), SINCE-01 à SINCE-03) :
  - regex `AAAA-MM-JJ` `T`/`t` `HH:MM`, puis `:SS` et `.` suivi de 1 à 9 chiffres, tous deux facultatifs ; fuseau obligatoire : `Z`/`z`, `±HH:MM` ou `±HHMM` ;
  - heures 00 à 23 ; date réelle (`checkdate`) ;
  - une espace avant un décalage final est lue comme un `+` ;
  - ramenée en UTC, année entre 1000 et 9998, fractions au-delà de la µs tronquées.
- **Entiers** (`integer()`, LIST-04) : vide ou absent → défaut ; sinon chiffres ASCII seulement (`ctype_digit`), 9 au plus. `05` vaut 5 ; `+5`, `-1`, `1.5` et un tableau (`limit[]=5`) sont invalides.
- **Longueurs et coupes** :
  - `mb_substr` (points de code) pour 998, 1000, 255 et 320 caractères (DAT-MSG-06), et pour 45 caractères (IP) ;
  - `mb_strcut` (octets, sans couper un caractère) pour 16 777 215 octets ;
  - `mb_strlen` pour les noms (100 ou 255) et le minimum du mot de passe (12 points de code, maximum 72 octets, [`PasswordPolicy.php`](../../../api/src/Auth/PasswordPolicy.php)).
- **Tables de cas** :
  - [`AddressTest`](../../../api/tests/Unit/Mailpit/AddressTest.php) (normalisation + 13 cas) ;
  - [`AddressPatternTest`](../../../api/tests/Unit/Mailpit/AddressPatternTest.php) (34 cas + `toLike('mon_app%!-*@test.fr')` → `mon!_app!%!!-%@test.fr`) ;
  - [`DomainTest`](../../../api/tests/Unit/Mailpit/DomainTest.php) (22 cas + `of`) ;
  - [`PrefixTest`](../../../api/tests/Unit/Mailpit/PrefixTest.php) (18 cas + `overlaps`, `pattern`, `covers`) ;
  - [`ListMessagesActionTest`](../../../api/tests/Unit/Action/Api/ListMessagesActionTest.php) (7 dates valides, 11 invalides) ;
  - [`PasswordPolicyTest`](../../../api/tests/Unit/Auth/PasswordPolicyTest.php) (11 cas).

## Travail à réaliser

1. **`Amnesic.Text`** :
   - `normalize/1`, qui retire exactement les caractères de `trim` PHP puis met en minuscules Unicode ;
   - `length/1` en points de code (`String.length/1` compte les graphèmes, à ne pas utiliser) ;
   - `cut/2` en points de code ;
   - `cut_bytes/2`, qui ne coupe jamais un caractère UTF-8 ;
   - `strip_nul/1` ;
   - `valid_utf8?/1`, et `scrub_utf8/1`, qui remplace chaque séquence invalide par U+FFFD sans rien changer d'autre ;
   - `name_key/1` (NFD, diacritiques retirés, puis `:string.casefold/1`), écrit seulement si l'essai de [001-02](001-02-essais-de-faisabilite.md) retient l'alternative de [D6](001-01-decisions-architecture.md) ; [3.4](003-04-schema-postgresql.md) l'utilise alors pour la colonne `name_key`.

   `normalize/1` met aussi en minuscules : il ne sert qu'aux adresses, motifs et identifiants. [005-06](005-06-organisations-domaines-et-membres.md) ajoute à ce module `trim/1` (les six caractères de `trim` PHP, casse gardée) et `clean_name/2`, pour les noms affichés. Le nettoyage des octets NUL (`strip_nul/1`) et de l'UTF-8 invalide (`scrub_utf8/1`) est appliqué aux mails en [004-02](004-02-validation-et-limites-de-taille.md) : PostgreSQL refuse `0x00` dans `text` et `\u0000` dans `jsonb`.
2. **`Amnesic.Mail.Address`** : `normalize/1` et `parse/1` (texte, non vide, `byte_size ≤ 320`), avec une regex équivalente à `FILTER_VALIDATE_EMAIL` + `FILTER_FLAG_EMAIL_UNICODE`. On recopie la regex de `ext/filter` de PHP dans `Regex` avec l'option `u`. La compatibilité PCRE de PHP avec `:re` est à vérifier : les tables de cas le diront.
3. **`Amnesic.Mail.AddressPattern`** : `pattern?/1`, `normalize/1`, `parse/1` (nouveau motif), `matches?/2` (octets), `to_like/1`, constante `rule/0` avec le texte V1. Les motifs anciens à plusieurs jokers passent par `matches?/2` et `to_like/1` sans passer par `parse/1`.
4. **`Amnesic.Mail.Domain`** (`parse/1`, `of/1`) et **`Amnesic.Mail.Prefix`** (`parse/1`, `overlaps?/2`, `pattern/2`, `covers?/3`, `rule/0`).
5. **`Amnesic.Mail.MessageId`** et **`Amnesic.Mail.PartId`** : `valid?/1` avec `\A…\z`. En PHP, `$` laisse passer un saut de ligne final ; ici il est refusé (voir Points d'attention).
6. **`Amnesic.Params`** :
   - `integer/2` (`\A[0-9]{1,9}\z`, défaut si absent ou vide, `:error` si la valeur n'est pas une chaîne) ;
   - `since/1` : regex V1 appliquée à la chaîne mise en majuscules, espace → `+` devant le décalage, contrôle du calendrier (`Calendar.ISO.valid_date?/3`), construction manuelle du `DateTime` en UTC, troncature à la µs, bornes d'année 1000 à 9998.

   Ne pas utiliser `DateTime.from_iso8601/1` ni `Integer.parse/1`, qui n'ont pas la même tolérance. La comparaison « strictement après, à la milliseconde » de `since` reste en [004-09](004-09-attente-wait-et-since.md).
7. Les messages d'erreur liés à ces règles restent dans les actions ([004-02](004-02-validation-et-limites-de-taille.md), [004-08](004-08-routes-developpeurs.md)) et les formulaires ([005-06](005-06-organisations-domaines-et-membres.md), [005-07](005-07-equipes-listes-et-abonnements.md)). Ici, seules les constantes `rule/0` affichées dans le Dashboard.
8. La politique de mot de passe (`PasswordPolicy`) est portée en [005-04](005-04-connexion-inscription-et-mots-de-passe.md) sur `Amnesic.Text.length/1` et `byte_size/1`. Ici, seules les lignes de `PasswordPolicyTest` qui portent sur les longueurs servent de cas à `length/1`.

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| Normalisation `trim` PHP + `mb_strtolower` (PAT-02) | Mêmes caractères retirés ; minuscules Unicode (cas particuliers en Points d'attention) | Si un cas diffère : nouvelle entrée du registre, au numéro libre suivant (EC-31 et au-delà) |
| Adresse ≤ 320 octets, `FILTER_VALIDATE_EMAIL` Unicode (VO-01) | Identique sur les 13 cas + corpus de motifs réels | — |
| Un seul `*`, avant le dernier `@`, `**` fusionnés (PAT-03) | Identique, même texte de règle | — |
| `matches` octet par octet, `ab*ba` ≠ `aba` (PAT-04) | Identique, prouvé égal à `LIKE … ESCAPE '!'` en collation `C` | — |
| `toLike` (PAT-05) | Identique ; plus de `COLLATE utf8mb4_bin` : la colonne est en `C` ([D6](001-01-decisions-architecture.md)) | Dialecte seulement |
| Motifs à plusieurs jokers lisibles (PAT-07) | Identique | — |
| Domaine, préfixe (VO-03, VO-04) | Identiques | — |
| ID `^[A-Za-z0-9_-]{1,64}$`, PartID `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` | Identiques, mais un saut de ligne final est refusé | Si la V1 l'accepte : nouvelle entrée du registre, au numéro libre suivant (EC-31 et au-delà) |
| `since` : casse, `+` devenu espace, années 1000 à 9998, nanosecondes (SINCE-01 à SINCE-03) | Identique | — |
| Entier : chiffres seuls, 9 au plus, `05` = 5 (LIST-04) | Identique | — |
| Coupes en points de code et en octets (DAT-MSG-06) | Identiques, jamais par graphèmes | — |

## Tests

- **Portés** (ExUnit, `async: true`, CI) : chaque table de cas PHP listée plus haut devient une liste de tuples ExUnit, avec les mêmes libellés en commentaire et les mêmes entrées, y compris « pas une chaîne », `null` et les tableaux.
- **Nouveaux, unitaires** :
  - `cut/2` sur un emoji composé (`U+1F469 U+200D U+1F469 U+200D U+1F467` : 1 graphème, 5 points de code) et sur des lettres avec diacritique combinant ;
  - `cut_bytes/2` sur une frontière au milieu d'un caractère de 4 octets ;
  - `strip_nul/1` ; `scrub_utf8/1` sur `<<0xFF>>` et sur un caractère de 4 octets tronqué ;
  - `name_key/1`, s'il est écrit : `dev` et `Dév`, `ALICE` et `alice` donnent la même clé, `cafe` et `cafe2` non ;
  - `normalize/1` sur `\v`, `\0`, espace insécable (non retirée par `trim` PHP), `İ` et `Σ` final ;
  - `since/1` sur `2026-11-09T14:03:00.999999999Z` (troncature), `+14:00`, `-0000` et `9998-12-31T23:59:59Z`.
- **Propriété sur PostgreSQL** (StreamData, `async: false`, base de test de [001-06](001-06-socle-elixir-et-ci.md)) : pour des motifs générés (0 à 3 jokers, caractères `%`, `_`, `!`, accents, majuscules déjà normalisées) et des adresses générées ou dérivées du motif, `matches?(motif, adresse)` est égal au résultat de `SELECT $2 LIKE $1 ESCAPE '!'`, avec `$1 = to_like(motif)`, sur une table temporaire dont la colonne est en `COLLATE "C"`. 1000 essais par exécution en CI. Le même test est rejoué sur les vraies colonnes `list_addresses.address` et `message_recipients.address` en [3.4](003-04-schema-postgresql.md).
- **Équivalence de la regex d'adresse** : un fichier de cas partagé (cas des tests, plus quelques milliers d'adresses et de motifs générés, sans aucune donnée réelle) est passé à `php -r 'filter_var(…)'` dans le job CI V1 et à `Address.parse/1` dans le job V2. Les deux résultats sont comparés.

## Critères d'acceptation

- [ ] Toutes les lignes des tables de cas PHP citées ont leur équivalent ExUnit vert : nombre de cas égal, vérifié par un décompte dans le test.
- [ ] Le test de propriété `matches?` ↔ `LIKE` passe 1000 essais sans écart en CI.
- [ ] Le fichier de cas d'adresses donne le même verdict en PHP et en Elixir.
- [ ] Aucun appel à `String.slice/3`, `String.length/1`, `Integer.parse/1` ou `DateTime.from_iso8601/1` dans `lib/amnesic/mail` et `lib/amnesic/params.ex` (vérification Credo ou `grep` en CI).

## Points d'attention

- `String.downcase/1` et `mb_strtolower` peuvent différer sur quelques caractères (`İ`, sigma final, à vérifier). Un écart concerne des adresses Unicode rarissimes : on le tranche par un cas de test et, s'il existe, il devient une nouvelle entrée du registre de [1.3](001-03-specification-du-contrat-v1.md), au numéro libre suivant (EC-31 et au-delà).
- `String.trim/1` retire tous les blancs Unicode, `trim` PHP seulement six caractères : `normalize/1` doit retirer exactement ces six.
- En PCRE de PHP, `$` accepte un `\n` final : la V1 laisserait passer un ID `abc\n` (à vérifier par un test V1 dans [001-04](001-04-suite-de-contrat-executable.md)). La V2 le refuse ; si la V1 l'accepte, nouvelle entrée du registre de [1.3](001-03-specification-du-contrat-v1.md), au numéro libre suivant (EC-31 et au-delà).
- La regex de `FILTER_VALIDATE_EMAIL` varie selon les versions de PHP : prendre celle de la version de production de la V1 (8.5), relevée en [001-03](001-03-specification-du-contrat-v1.md).
- Les modules sont purs et sans accès à la base : les droits et le périmètre qui les utilisent (`ScopeResolver`, `MailScope`) sont portés en [005-03](005-03-droits-et-perimetre.md) et [004-06](004-06-jetons-et-portee.md).
