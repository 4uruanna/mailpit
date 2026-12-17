# Étape 7.7 — Troncature

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.6](007-06-worker-et-client-api.md) (client de l'API, encodeur, boucle du worker), [7.5](007-05-arbre-mime-pieces-et-apercu.md) (JSON figé) · **Taille** : M

## Objectif

Quand l'API répond `413` à `POST /v1/messages`, le relais Elixir renvoie au plus trois versions raccourcies du mail, exactement comme le relais PHP : même budget, même ordre de coupe, même note, même `"Truncated": true`, mêmes lignes de journal. La troncature reste un calcul fait à l'envoi : le JSON figé de la file n'est jamais modifié ([D12](001-01-decisions-architecture.md)). C'est vérifiable : les tests portés de `MessageTruncatorTest` et les trois scénarios de troncature de `WorkerTest` passent, et un oracle produit par le code V1 donne les mêmes octets que le portage.

## Existant V1

- [`MessageTruncator.php`](../../../relay/src/MessageTruncator.php) :
  - constantes : note `[… contenu tronqué par le relais : mail trop volumineux pour l'API]`, `MAX_ATTEMPTS = 3`, `MARGIN = 1024`, fin d'en-tête `…` (3 octets) ;
  - `budget(envoyé, limite)` : la limite si elle est > 0 et plus petite que l'envoi précédent, sinon la moitié de l'envoi (`intdiv`), puis moins 1024, jamais sous 0 ;
  - `reportedLimit(corps)` : `max_body_size` seulement si c'est un entier > 0 dans un objet JSON. Sinon `null` : `413` HTML d'un proxy, `"1000"` en texte, `0` ;
  - `truncate(mail, budget)` part toujours du mail d'origine et pose `Truncated` à `true`. Le texte reçoit la note : seule si le texte est vide, sinon `rtrim(texte) . "\n\n" . note`. Le HTML, s'il en existait un, reçoit `"\n<p style=\"margin-top:2em;color:#666;font-style:italic\">" . note . "</p>"`, la note échappée par `htmlspecialchars` (`ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5`, `UTF-8`), donc avec `&apos;` ;
  - trois boucles, tant que le JSON encodé dépasse le budget : le HTML est coupé à `taille − excès` sans laisser de `<` ouvert à la fin ; puis le texte de même ; puis la valeur d'en-tête la plus longue (la première en cas d'égalité) est coupée à `taille − excès − 3` octets et terminée par `…`, ou vidée si ce reste est ≤ 0. S'il n'y a plus d'en-tête non vide, le résultat est `null` ;
  - les coupes passent par `mb_strcut` : jamais au milieu d'un caractère UTF-8 ;
  - l'encodage de mesure est aussi celui de l'envoi (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE`).
- [`ApiClient::postMessage`](../../../relay/src/ApiClient.php) : au plus 4 POST (l'original, puis 3 versions tronquées). Chaque budget part de la taille du **dernier** envoi et de la limite lue dans la **dernière** réponse. À chaque version, WARN `mail <id> trop volumineux pour l'API (<taille d'origine> octets, limite <N> octets | non indiquée) : envoi d'une version tronquée de <n> octets (essai <k>/3)`. Le libellé d'erreur devient `API (message tronqué)`. Un résultat `null` est un refus définitif `<libellé> : HTTP 413, mail trop volumineux même sans corps ni en-têtes (<taille d'origine> octets)`. Un 4e `413` donne `API (message tronqué) refus définitif : HTTP 413 …`.
- API : `413 {"error":"…","max_body_size":N}`, avec `webhook.max_body_size` à 8 Mo par défaut en V1 et `API_MAX_BODY_SIZE` en V2 ([4.2](004-02-validation-et-limites-de-taille.md)). Une version complète reçue après une version tronquée la remplace, jamais l'inverse (MSG-13, [4.3](004-03-enregistrement-idempotent.md)).
- Documentation : section [Mails trop volumineux](../../../relay/README.md#mails-trop-volumineux) du README du relais. Pour obtenir la version complète, elle dit : relever `max_body_size`, puis retirer le tag `relayed` dans Mailpit. Recette : étape 4.3 bis de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) (limite à 200 000 octets, mail d'environ 450 Ko, badge **tronqué**).
- Tests : [`MessageTruncatorTest`](../../../relay/tests/MessageTruncatorTest.php) (8 méthodes, dont 5 cas pour `budget`) ; trois scénarios de [`WorkerTest`](../../../relay/tests/WorkerTest.php).

## Travail à réaliser

1. **Module `AmnesicRelay.Truncator`**, fonctions pures, sans horloge ni accès à la base : `budget/2`, `reported_limit/1`, `truncate/2`, et les constantes `@notice`, `@max_attempts 3`, `@margin 1024`, `@ellipsis "…"`. Chaque fonction cite en commentaire la ligne PHP qu'elle porte.
2. **Représentation du mail** : le JSON figé (`analysis_json`, [7.5](007-05-arbre-mime-pieces-et-apercu.md)) est décodé avec `Jason.decode!(json, objects: :ordered_objects)`, ce qui garde l'ordre des clés (option et type `Jason.OrderedObject` à vérifier sur la version retenue). Deux raisons :
   - l'égalité entre deux en-têtes de même longueur se tranche par l'ordre de `Headers`, comme le `foreach` de PHP ;
   - le JSON réencodé garde l'ordre d'origine. `Truncated` s'ajoute à la fin s'il est absent du JSON figé ([7.5](007-05-arbre-mime-pieces-et-apercu.md) ne le produit pas), et `Text` et `HTML` sont remplacés à leur place, comme une affectation dans un tableau PHP.

   La mesure et l'envoi passent par le même `AmnesicRelay.Json` ([7.6](007-06-worker-et-client-api.md)) : `byte_size/1` du résultat, jamais une estimation.
3. **Portage ligne à ligne** :
   - `Text` et `HTML` qui ne sont pas des chaînes valent `""` ; `had_html` est calculé avant toute coupe ;
   - le `rtrim` est réécrit avec la liste de PHP : espace, `\t`, `\n`, `\r`, `\0`, `\x0B`. `String.trim_trailing/1` ne convient pas, car il retire d'autres blancs Unicode ;
   - la note HTML est une **constante écrite en clair**, `&apos;` compris. `Phoenix.HTML` et `Plug.HTML` produisent `&#39;`, qui changerait les octets envoyés ;
   - `cut/2` reproduit `mb_strcut` : si l'octet de coupe tombe dans un caractère, la coupe recule au début de ce caractère. Une longueur ≤ 0 donne `""`. On ne compte pas en graphèmes : un émoji composé peut être coupé entre deux points de code, comme en V1 ;
   - `cut_html/2` retire tout ce qui suit le dernier `<` quand aucun `>` ne le suit ;
   - recherche de l'en-tête le plus long : valeurs non vides de type chaîne, longueur en octets, strictement plus grande pour remplacer, noms dans l'ordre de `Headers` puis valeurs dans l'ordre de la liste. `Headers` absent ou qui n'est pas un objet donne `nil` dès que l'excès reste positif.

   Chaque tour raccourcit strictement une valeur : les trois boucles se terminent toujours.
4. **Intégration dans `AmnesicRelay.ApiClient.post_message/3`** ([7.6](007-06-worker-et-client-api.md)), avec la même boucle que la V1 :
   - essai 1 : les octets exacts du JSON figé. Sur `413`, tant que l'essai est ≤ 3 : `reported_limit(corps)`, puis `budget(byte_size(dernier envoi), limite)`, puis `truncate(original, budget)` ;
   - `nil` donne `{:permanent, "<libellé> : HTTP 413, mail trop volumineux même sans corps ni en-têtes (<taille d'origine> octets)"}`, avec le libellé du moment (`API (message)` au premier refus) ;
   - sinon : encodage, ligne WARN identique à la V1, libellé `API (message tronqué)`, envoi suivant ;
   - après la boucle, la classification de [7.6](007-06-worker-et-client-api.md) s'applique : un 4e `413` est un refus définitif, qui passe le mail en `failed` ([7.8](007-08-refus-archive-et-commandes.md)) ;
   - le JSON figé n'est décodé qu'au premier `413`, pour ne rien coûter aux mails ordinaires. Les versions tronquées ne sont jamais écrites dans la file : elles sont recalculées à chaque essai, et le calcul est déterministe.
5. **Trace dans la file** : quand la réponse finale `complete` suit une version tronquée, `mark_relayed/2` pose `truncated` à vrai (colonne de [7.3](007-03-file-d-attente-postgresql.md)), lue par `status` et `show` ([7.8](007-08-refus-archive-et-commandes.md)). La ligne INFO de livraison reste celle de la V1.
6. **Version complète** : l'archive garde le brut et le JSON figé complet. Pour remplacer une version tronquée dans l'API, on relève `API_MAX_BODY_SIZE` ([4.2](004-02-validation-et-limites-de-taille.md)), puis on lance `amnesic-relay resend <ID>` ([7.8](007-08-refus-archive-et-commandes.md)). L'API remplace alors la version tronquée (MSG-13). Cette procédure remplace le « retirez le tag `relayed` » du README V1. Elle est écrite dans le README de `v2/relay` en [9.6](009-06-documentation-de-la-reception.md).
7. **Oracle PHP** : un script de `v2/relay/test/oracle/` passe une vingtaine de mails (tirés du corpus de [1.5](001-05-corpus-mime-de-reference.md) et des cas limites ci-dessous) à `MessageTruncator::truncate` avec plusieurs budgets. Les résultats (JSON encodé ou `null`) sont versionnés dans `test/fixtures/troncature/`. Le script n'est relancé qu'à la main : la CI du relais n'a pas besoin de PHP.

## Comportements à préserver

| Comportement | V1 | V2 | Écart |
|---|---|---|---|
| Budget et limite annoncée | `budget`, `reportedLimit` | identiques, mêmes cas de test | non |
| Ordre de coupe HTML → texte → en-têtes, `…` final | oui | identique | non |
| Jamais de caractère UTF-8 coupé ni de balise ouverte | oui | identique (points de code, pas graphèmes) | non |
| Note, paragraphe HTML, `&apos;`, `"Truncated": true` | oui | identiques, octet pour octet | non |
| Toujours depuis l'original ; 3 versions, 4 POST au plus | oui | identique | non |
| Lignes WARN et textes de refus | oui | identiques | non |
| Refus après le 4e `413` | tag `relay-failed` | état `failed` avec la raison | suit [7.8](007-08-refus-archive-et-commandes.md) |
| Obtenir la version complète | relever la limite, retirer `relayed` dans Mailpit | relever la limite, `resend <ID>` | oui : Exploitation (README, [9.6](009-06-documentation-de-la-reception.md)) |
| Échappement des caractères de contrôle | `\u001f` (PHP) | forme de Jason, casse des chiffres à vérifier | sans effet sur la taille ni sur la valeur enregistrée par l'API ; hors registre |

## Tests

- **Portés** de `MessageTruncatorTest`, en ExUnit avec les mêmes entrées et les mêmes attentes :
  - `testBudget`, 5 cas : `100000` envoyés et limite `40000` → `38976` ; sans limite → `48976` ; limite égale à l'envoi → `48976` ; limite plus grande que l'envoi → `48976` ; `1000` envoyés et limite `500` → `0` ;
  - `testReportedLimit` : `1000` lu ; absent, `"1000"`, `0` et page HTML → `nil` ;
  - `testHtmlIsCutFirst` (`<p>Été 🌍</p>` répété, en-têtes et sujet intacts, original non modifié), `testUnfinishedTagIsRemoved`, `testTextIsCutWhenHtmlIsNotEnough`, `testTextOnlyMessageGetsNoHtml`, `testLongestHeadersAreCutLast` (valeur finie par `é…`, `Subject` et `DKIM-Signature` courts intacts), `testImpossibleWhenOnlyTheSummaryIsTooLarge` (200 destinataires `To`, budget 2000 → `nil`).
- **Portés** de `WorkerTest`, contre la fausse API `AmnesicRelay.FakeApi` créée en [7.6](007-06-worker-et-client-api.md) :
  - `testTooLargeMessageIsSentTruncated` : `max_body_size` 20000, 2 POST, le second ≤ 18976 octets, `(essai 1/3)` ;
  - `testTooLargeMessageWithoutAnnouncedLimitIsHalved` : limite cachée, 3 POST, chaque taille ≤ moitié de la précédente − 1024, `limite non indiquée`, `(essai 2/3)`, HTML commençant par `\n<p style=` ;
  - `testMessageStillTooLargeAfterThreeTruncatedAttemptsIsRefused` : 4 POST, `(essai 3/3)`, `API (message tronqué) refus définitif : HTTP 413`, mail en `failed`.
- **Nouveaux** :
  - oracle : chaque fixture PHP est reproduite octet pour octet (JSON encodé, ou `nil`) ;
  - égalité de longueur entre deux en-têtes : le premier dans l'ordre de `Headers` est coupé ;
  - texte finissant par `\f` ou par une espace insécable : gardés, comme avec `rtrim` ;
  - `413` d'un proxy en HTML au premier essai, puis `413` JSON avec limite au deuxième ;
  - `nil` au deuxième essai : le libellé est `API (message tronqué)` ;
  - `truncated` vrai dans la file après une livraison tronquée ; `resend` avec une limite relevée : la fausse API reçoit le JSON figé complet ;
  - propriétés (StreamData) : pour un mail et un budget quelconques, le résultat tient dans le budget ou vaut `nil` ; il est en UTF-8 valide ; sans balise ouverte à la fin du HTML coupé ; identique à deux appels ;
  - mail de 50 Mo de texte (`:lent`) : les trois versions sont calculées sous 1 Gio de mémoire et en quelques secondes (seuil à fixer après mesure).

## Critères d'acceptation

- [ ] Les 8 méthodes portées de `MessageTruncatorTest`, dont les 5 cas de `budget`, et les 3 scénarios de `WorkerTest` passent avec les lignes de journal V1.
- [ ] Les fixtures de l'oracle PHP sont versionnées, et le portage les reproduit toutes octet pour octet.
- [ ] Le JSON figé de la file est identique avant et après une livraison tronquée (empreinte comparée dans un test).
- [ ] `resend` après une hausse de la limite remplace la version tronquée dans l'API Phoenix de préproduction (`"truncated": false` ensuite).
- [ ] La recette 4.3 bis est rejouée en préproduction avec le relais Elixir : ligne `(essai 1/3)`, puis badge **tronqué** dans le Dashboard.

## Points d'attention

- **Ordre des clés** : sans décodage ordonné, une map Elixir trie les clés. L'égalité entre en-têtes et l'ordre du JSON envoyé changeraient sans qu'aucun test simple ne le voie. Seul l'oracle le révèle.
- **Coût** : chaque tour réencode tout le mail. Pour un HTML de plusieurs Mo, la boucle 1 peut tourner plusieurs fois (échappements JSON plus longs que le texte brut). La V1 a le même coût ; on le mesure sur le mail de 50 Mo avant de l'optimiser.
- **Proxy devant l'API** : un `413` HTML de nginx ([3.9](003-09-release-proxy-tls-et-preproduction.md)) fait couper de moitié, au lieu de viser la limite. La parade est de régler nginx au-dessus de `API_MAX_BODY_SIZE` ([4.2](004-02-validation-et-limites-de-taille.md)), pas de changer l'algorithme.
- **Grandes limites** : un `max_body_size` au-delà de 2⁶³ est un flottant en PHP (`null`) mais un entier en Elixir. Le résultat est le même, car une limite plus grande que l'envoi donne la moitié de l'envoi.
- Les pièces ne sont jamais tronquées : l'API les marque `too_large` et ne les réclame pas ([7.6](007-06-worker-et-client-api.md)).
