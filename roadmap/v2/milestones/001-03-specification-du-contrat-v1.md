# Étape 1.3 — Spécification du contrat V1

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) · **Taille** : L

## Objectif

Le dossier `v2/contract/` contient la spécification écrite du contrat HTTP `/v1` (routes du relais, routes développeurs, règles communes) et le registre des écarts assumés. Elle suffit pour écrire la suite de [001-04](001-04-suite-de-contrat-executable.md) et l'API Phoenix sans relire le PHP : chaque cas cite sa source V1 et son identifiant d'inventaire.

## Existant V1

Le contrat n'existe aujourd'hui que dispersé :

- tableaux des routes et dépannage dans [api/README.md](../../../api/README.md) (relais, développeurs, HTTPS obligatoire, proxy) ;
- code : [CreateMessageAction.php](../../../api/src/Action/CreateMessageAction.php), [UploadPartAction.php](../../../api/src/Action/UploadPartAction.php), [HealthAction.php](../../../api/src/Action/HealthAction.php), les actions de [Action/Api](../../../api/src/Action/Api/ListMessagesAction.php), [Message.php](../../../api/src/Mailpit/Message.php), [Part.php](../../../api/src/Mailpit/Part.php), les middlewares ([ForceHttpsMiddleware.php](../../../api/src/Middleware/ForceHttpsMiddleware.php), [IpFilterMiddleware.php](../../../api/src/Middleware/IpFilterMiddleware.php), [TokenAuthMiddleware.php](../../../api/src/Middleware/TokenAuthMiddleware.php), [ApiTokenMiddleware.php](../../../api/src/Middleware/ApiTokenMiddleware.php)), [Json.php](../../../api/src/Http/Json.php), [ErrorHandler.php](../../../api/src/Http/ErrorHandler.php) ;
- tests HTTP : [RelayRoutesTest.php](../../../api/tests/Http/RelayRoutesTest.php) (21), [DeveloperRoutesTest.php](../../../api/tests/Http/DeveloperRoutesTest.php) (20), [WaitForMessageTest.php](../../../api/tests/Http/WaitForMessageTest.php), [HealthRoutesTest.php](../../../api/tests/Http/HealthRoutesTest.php), [ForceHttpsTest.php](../../../api/tests/Http/ForceHttpsTest.php), [ErrorResponsesTest.php](../../../api/tests/Http/ErrorResponsesTest.php) ;
- côté clients : [ApiClient.php](../../../relay/src/ApiClient.php) du relais et sa fausse API [api-router.php](../../../relay/tests/Fixtures/api-router.php) ; la fausse API du SDK [fake-api.ts](../../../sdk/tests/support/fake-api.ts), qui s'écarte du vrai contrat (pas de `429`, pas de `400` sur un motif, analyseurs simplifiés).

Repères : ordre HTTPS → IP → jeton → action ; `403 {"error":"Forbidden"}` ; `401 {"error":"Unauthorized"}` avec `WWW-Authenticate: Bearer` ; `Strict-Transport-Security: max-age=31536000` sur toute réponse HTTPS ; JSON `application/json` sans charset, accents et `/` non échappés ; erreurs non prévues au format Slim (`{"message":"404 Not Found"}`) ; `max_body_size` et `max_attachment_size` à 8 388 608 par défaut (valeurs de production relevées en [001-05](001-05-corpus-mime-de-reference.md)) ; 1000 pièces ; profondeur JSON 32 (8 pour le ping) ; ping de 4096 octets au plus ; `limit` 1 à 25 (5 par défaut) ; `wait` 1 à 60 ; 120 requêtes par jeton toutes les 120 s ; dates `YYYY-MM-DDTHH:MM:SS.mmmZ`.

## Travail à réaliser

1. Créer `v2/contract/` ([D19](001-01-decisions-architecture.md)) :

| Fichier | Contenu |
|---|---|
| `README.md` | portée, vocabulaire, marquage des cas, procédure de changement (registre et 001-01) |
| `transverse.md` | HTTPS, proxy de confiance (`X-Forwarded-Proto` : dernière valeur ; `X-Forwarded-For` lu de droite à gauche ; IPv4 mappée `::ffff:`), filtre IP, jetons, ordre des contrôles, en-têtes de sécurité, format JSON, erreurs non prévues |
| `relay.md` | `POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}`, `POST /v1/health` |
| `developer.md` | `GET /v1/messages`, `GET` et `DELETE /v1/messages/{id}`, `GET /v1/addresses`, `DELETE /v1/addresses?address=` |
| `relay-client.md` | ce que le relais attend : classification définitif ou passager, troncature, en-têtes envoyés |
| `extensions.md` | `GET /v1/relay/domains` |
| `ecarts.md` | registre des écarts assumés |
| `errors.json` | catalogue des textes d'erreur (clé → gabarit), lu par la suite de 001-04 |

2. Pour chaque route : méthode, chemin, jeton accepté, ordre des contrôles, chaque réponse (code, corps, en-têtes), source V1 (fichier et test), identifiant d'inventaire.
3. Écrire sans ambiguïté les points délicats :
   - Transverse : jeton lu seulement par `/^Bearer\s+(\S+)\s*$/i` (AUTH-01) ; `?token=` jamais accepté (`401`, avec un avertissement sans la valeur dans le journal pour les routes du relais, AUTH-03) ; jeton du relais sur `DELETE` ou `/v1/addresses` → `401` (AUTH-09) ; `/v1/messages/` avec barre finale → `404` ; méthode non prévue (`PUT`) → `405 {"message":"405 Method Not Allowed"}` avec `Allow` ; `Content-Type` comparé sans la casse ni les paramètres (`application/json; charset=utf-8` accepté) ; réponses en `application/json` exactement.
   - `POST /v1/messages` (MSG-01) : `415` → `413` sur `Content-Length` sans lire → lecture bornée à `max_body_size + 1` → `413` si elle dépasse → corps vide malgré `Content-Length` (EC-03) → `400 {"error":"JSON invalide"}` (profondeur 32 comprise) → `422` → enregistrement ; `413 {"error":"corps de requête trop volumineux","max_body_size":N}` ; ID `^[A-Za-z0-9_-]{1,64}$` ; `Size` décimal accepté et tronqué (`12.7` → 12) ; `Truncated` booléen strict ; clés inconnues gardées dans `payload` ; coupes (MSG-14) ; réponse `201` `created` ou `200` `updated`/`duplicate`, `{"id","status","complete","missing","too_large"}`, `PartID` en chaînes ; fusion tronqué/complet (MSG-12, MSG-13) ; purge `max_messages` (MSG-19).
   - Pièces (PART-01) : les dix contrôles dans l'ordre, de `404 {"error":"pièce inconnue"}` à `201 stored` ; `200 already-stored` sans lire le corps ; `X-Content-SHA256` en majuscules accepté ; `404 pièce inconnue : le mail a été supprimé pendant l'envoi` (PART-03).
   - Ping (HLT-01 à HLT-05) : `GET` → `405` ; au-delà de 4096 octets, `413` sans `max_body_size` ; `[]` et `{}` acceptés ; bornes 0 à 3 600 000 et 0 à 10⁹ ou `null` ; réponse `200 {"status":"ok","time":"…mmmZ"}`.
   - Développeurs : `401` → `429` → validation (AUTH-10) ; `Retry-After` de 1 à 120 ; validation `limit` → conflit `offset`/`page` → `page` ou `offset` → `address` → `since` → `wait` ; paramètre vide = absent ; `since` strictement après, à la milliseconde ; tri `created_at DESC, id DESC` ; même `404 {"error":"mail inconnu"}` pour un mail absent ou hors portée ; jeton du relais en lecture seule depuis `allowed_ips`, sinon `403`.
   - Dates : `.mmmZ` tronquées, jamais arrondies.
4. Remplir `errors.json` à partir du code, pas du README : 422 de [Message.php](../../../api/src/Mailpit/Message.php) et [Part.php](../../../api/src/Mailpit/Part.php), 400 et 403 des routes développeurs, 413 et 415. Gabarits avec paramètres nommés (`champ « {cle} » : texte attendu`).
5. Écrire `relay-client.md` d'après [ApiClient.php](../../../relay/src/ApiClient.php) (R-API-04 à R-API-09, R-TRN-01) : message `400`, `413` après trois versions tronquées, `415`, `422` → définitif ; pièce `409`, `413`, `415` → définitif, `422` et `404` → passager ; tout le reste et l'absence de réponse → passager ; `User-Agent: mailpit-relay/2.0`, `Expect:` vide, aucune redirection suivie, `Mailpit-Label` facultatif (jamais sur les pièces, CR et LF retirés) ; une réponse `2xx` n'est valide que si `complete` est un booléen et `missing` une liste (R-API-04) ; `max_body_size` n'est pris en compte que s'il est un entier > 0 (R-TRN-02).
6. Spécifier l'extension `GET /v1/relay/domains` (cas « V2 seulement », implémentée en [004-10](004-10-route-des-domaines-acceptes.md)) : jeton du relais et filtre IP comme les routes du relais (`mpt_` → `401`, IP hors liste → `403`), autres méthodes → `405` avec `Allow` ; `200 {"domains":["autredomaine.fr"],"generated_at":"…mmmZ"}`, domaines externes des organisations en minuscules, triés, sans doublon ; liste exacte et champ `base` fixés en 004-10.
7. Marquer chaque cas « V1 et V2 », « V1 seulement » ou « V2 seulement ».
8. Ajouter une table de traçabilité : chaque test des six fichiers de tests HTTP cités plus haut → section de la spécification.

### Registre des écarts assumés (`ecarts.md`, contenu initial)

| N° | Cas | V1 | V2 | Raison | Tests | Visible au jalon |
|---|---|---|---|---|---|---|
| EC-01 | `OPTIONS` sur l'API | `200` avec corps d'erreur (Slim, ERR-04) | `405` avec `Allow` | [D25](001-01-decisions-architecture.md) | V1 seulement / V2 seulement | 6 |
| EC-02 | Ordre des clés JSON | ordre d'insertion PHP | non garanti | [D3](001-01-decisions-architecture.md) | JSON décodé comparé | 6 |
| EC-03 | Corps vide avec `Content-Length` > 0 (MSG-03) | `413` « corps de requête vide alors que Content-Length annonce N octets (limite post_max_size de PHP ?) » | cas obsolète : pas de `post_max_size` | artefact de PHP | V1 seulement | 6 |
| EC-04 | Dates relatives dans `Created`, `Date` (MSG-05, MSG-06) | `now`, `+1 day` acceptés | seul le format de Mailpit (RFC 3339, jusqu'à 9 décimales, `Z` ou décalage) ; date zéro de Go ignorée pour `Date` ; sinon `422` | entrée imprévisible | V1 seulement pour les formats relatifs | 6 |
| EC-05 | Accents dans les adresses | `cafe@…` = `café@…` (collation) | comparaison exacte, en minuscules | [D6](001-01-decisions-architecture.md) | V1 seulement / V2 seulement ; Dashboard : [005-03](005-03-droits-et-perimetre.md) (liste `café@…`), [005-05](005-05-accueil-et-mails.md) (filtre `café` ≠ `cafe`), [005-07](005-07-equipes-listes-et-abonnements.md) (deux entrées) | 6 |
| EC-06 | Casse de l'ID (MSG-21) | `ABC` et `abc` = même mail | comparaison exacte | [D6](001-01-decisions-architecture.md) ; `testKnownMessageMatchesWhateverTheCase` ([MaintenanceTest.php](../../../api/tests/Integration/MaintenanceTest.php)) à adapter | V1 seulement / V2 seulement | 6 |
| EC-07 | Caractère U+0000 dans un texte ou un en-tête | accepté par MySQL | retiré avant écriture (`text` et `jsonb` le refusent) | PostgreSQL | V2 seulement | 6 |
| EC-08 | En-tête `Relay-Label` | ignoré | accepté avec `Mailpit-Label` ; `Relay-Label` l'emporte si les deux sont présents (règle proposée, confirmée en 4.3) | [D18](001-01-decisions-architecture.md) | V2 seulement | 6 (envoyé à partir de 9) |
| EC-09 | Format de l'ID | base62, 22 caractères (Mailpit) | base32 minuscule, 26 caractères | [D9](001-01-decisions-architecture.md) | aucun changement de route | 8 |
| EC-10 | `Created` | réception par Mailpit | remise au relais, strictement croissante | [D10](001-01-decisions-architecture.md) | relais | 8 |
| EC-11 | `received_at` (MSG-20) | horloge MySQL | horloge de l'application, UTC | [D5](001-01-decisions-architecture.md) | valeur non comparée | 6 |
| EC-12 | En-tête `Received` de Postfix | absent | ajouté dans `headers`, compté dans `size` | Postfix en frontal ([002-07](002-07-corpus-a-travers-postfix.md)) | corpus ([001-05](001-05-corpus-mime-de-reference.md)) | 2 |
| EC-13 | Réveil de `wait` (WAIT-02) | à la vérification SQL suivante, toutes les 1,0 s | dès la notification PubSub | [D14](001-01-decisions-architecture.md) | `waited_ms` jamais comparé exactement ; texte `attendre#wait` de [005-10](005-10-documentation-integree.md) | 6 |
| EC-14 | Mail de plus de 1000 pièces | `422`, mail `relay-failed` | les 1000 premières pièces déclarées, avec un WARN du relais ([007-05](007-05-arbre-mime-pieces-et-apercu.md)) | mail visible plutôt que refusé | corpus ([001-05](001-05-corpus-mime-de-reference.md)), cas de 1001 pièces | 8 |
| EC-15 | En-têtes `Content-Length` et `Resent-Bcc` | gardés par Mailpit | retirés par Postfix (`message_drop_headers`, [D11](001-01-decisions-architecture.md)) | parité gardée pour `Bcc` et `Return-Path` seulement ([002-03](002-03-transport-vers-mailpit-et-file.md)) | corpus à travers Postfix, mesuré en [002-07](002-07-corpus-a-travers-postfix.md) | 2 |
| EC-16 | Réponses de la session SMTP | celles de Mailpit | celles de Postfix : bannière `220` ([002-01](002-01-installation-et-socle-sans-envoi.md)), refus hors domaine `550 5.7.1 … Relay access denied` ([002-02](002-02-domaines-acceptes.md)), fin de `DATA` `250 2.0.0 Ok: queued as …` ([002-03](002-03-transport-vers-mailpit-et-file.md), [002-10](002-10-recette-sur-port-d-essai.md)), refus pour taille `552`, `VRFY` refusé, `DSN` non annoncé (`555` sur `NOTIFY=`) | Postfix en frontal ([D30](001-01-decisions-architecture.md), [002-05](002-05-limites-et-protections.md)) | sondes de [002-07](002-07-corpus-a-travers-postfix.md) et [002-10](002-10-recette-sur-port-d-essai.md) | 2 |
| EC-17 | En-tête plus long que `header_size_limit` | gardé entier | excédent du champ jeté par Postfix (à vérifier) | protection de Postfix ([002-05](002-05-limites-et-protections.md)) | cas du corpus, mesuré en [002-07](002-07-corpus-a-travers-postfix.md) | 2 |
| EC-18 | Configuration invalide de l'API | `500 {"error":"Erreur de configuration du serveur"}` à chaque requête (ERR-03) | la release ne démarre pas ; journal `[api] configuration invalide : …` | erreur visible au démarrage ([003-01](003-01-projet-configuration-et-journal.md)) | V1 seulement ; test de démarrage de 3.1 | 6 |
| EC-19 | Texte SIGNIN-NOADMIN | `php bin/create-admin.php` ; identifiants « de l'interface de Mailpit » | `amnesic-api create-admin` ; « Les identifiants d'autres outils ne fonctionnent pas ici. » | [D18](001-01-decisions-architecture.md), outil V1 retiré ([005-04](005-04-connexion-inscription-et-mots-de-passe.md)) | Dashboard | 6 |
| EC-20 | En-tête `Received` ajouté par Mailpit | dans `headers`, compté dans `size` | absent de la chaîne LMTP ; `size` plus petit d'autant | Mailpit retiré ([D7](001-01-decisions-architecture.md)) | parité de 7.4 et [007-10](007-10-tests-et-ci.md), puis [008-03](008-03-recette-de-bout-en-bout.md) (option du comparateur de 001-05) | 8 |
| EC-21 | Mail adressé à deux domaines servis par deux chaînes, pendant la coexistence | un mail, `Bcc` complet | deux mails, chacun avec un `Bcc` partiel ; clos au palier 3 | bascule par domaine ([008-02](008-02-bascule-progressive-par-domaine.md)) | test « mail à deux domaines » de 8.2 | 8 (temporaire) |
| EC-22 | Sous-domaine à deux niveaux (`a.b.test.mondomaine.fr`) | refusé (regex à un niveau, DOM-02) | accepté s'il est déclaré par une organisation | [D20](001-01-decisions-architecture.md) amendée ([004-10](004-10-route-des-domaines-acceptes.md), [008-06](008-06-domaines-synchronises.md)) | V2 seulement ; tests de 4.10 et 8.6 | 8 |
| EC-23 | Mail en attente dans la file de Postfix | impossible : aucune file avant Mailpit | absent de `pending` du ping et de `bin/status.php` ; compté par le relais Elixir au jalon 8 ([007-09](007-09-ping-de-sante.md), [008-01](008-01-transport-lmtp-et-file.md)) ; clos au palier 3 | Postfix en frontal ; le relais PHP ne lit pas la file ([002-08](002-08-supervision-de-la-file.md)) | scénario S17 de [002-09](002-09-ci-de-la-configuration-postfix.md), puis ping de 7.9 et 8.1 | 2 (temporaire, clos au jalon 8) |
| EC-24 | Sessions du Dashboard | cookie `mailpit_admin` ; champ `_csrf`, jeton fixe | cookie `amnesic_session`, sessions V1 non reprises (reconnexion à la bascule) ; champ `_csrf_token`, jeton masqué | [D22](001-01-decisions-architecture.md) ; sessions PHP en fichiers | [005-02](005-02-sessions-csrf-et-flash.md), recette de [006-05](006-05-bascule-de-production.md) | 6 |
| EC-25 | Identifiants des comptes, noms d'organisations, d'équipes et de listes : unicité et tri | collation MySQL `utf8mb4_0900_ai_ci` | collation ICU `ci_ai` ; paires en désaccord relevées par E6 ([001-02](001-02-essais-de-faisabilite.md)) | [D6](001-01-decisions-architecture.md) | [003-04](003-04-schema-postgresql.md), [005-03](005-03-droits-et-perimetre.md), [005-04](005-04-connexion-inscription-et-mots-de-passe.md), [005-06](005-06-organisations-domaines-et-membres.md), [005-07](005-07-equipes-listes-et-abonnements.md), [006-02](006-02-reprise-des-donnees.md) | 6 |
| EC-26 | Textes du Dashboard | mentions de Mailpit (accroche d'inscription, aides) ; débannissement en SQL ; aucune bannière | textes neutres ([005-01](005-01-gabarit-design-system-et-securite.md), [005-04](005-04-connexion-inscription-et-mots-de-passe.md) à [005-10](005-10-documentation-integree.md)) ; bouton « Lever le bannissement » ; bannière `API_DASHBOARD_BANNER` | [D18](001-01-decisions-architecture.md) | tests de texte de 5.1 et de 5.4 à 5.10 | 6 |
| EC-27 | Page Statut | un seul rapport pour tous les pings | un rapport par relais (`coalesce(label, source_ip)`), identique avec un seul relais ; identifiants SVG suffixés | plusieurs relais au jalon 8 ([D23](001-01-decisions-architecture.md)) | [005-09](005-09-utilisateurs-et-page-statut.md) | 6 |
| EC-28 | Limites sous concurrence : 20 domaines, dernier domaine, préfixes, 255 adresses, création de jeton | dépassables par deux requêtes simultanées | vérifiées sous verrou : la requête concurrente est refusée | intégrité des limites | tests de concurrence de [005-06](005-06-organisations-domaines-et-membres.md), [005-07](005-07-equipes-listes-et-abonnements.md), [005-08](005-08-jetons-de-liste.md) | 6 |
| EC-29 | Détails de rendu du Dashboard | conflit de liste : le premier trouvé en parcourant les équipes ; inactivité comptée à chaque requête ; assets versionnés par `xxh3` ; `5xx` avec menu ; nom de jeton : NUL gardé | conflit : nom, puis préfixe ; `last_seen_at` en retard d'au plus `min(60 s, durée / 10)` ; empreinte SHA-256 ; `5xx` en gabarit invité ; NUL retiré, UTF-8 invalide refusé | réécriture du Dashboard ([D13](001-01-decisions-architecture.md), [D22](001-01-decisions-architecture.md)) | [005-01](005-01-gabarit-design-system-et-securite.md), [005-02](005-02-sessions-csrf-et-flash.md), [005-07](005-07-equipes-listes-et-abonnements.md), [005-08](005-08-jetons-de-liste.md) | 6 |
| EC-30 | Coupure de la session LMTP entre les réponses à deux destinataires | — (pas de LMTP) | le destinataire relivré donne un mail de plus, avec un ID différent ([D9](001-01-decisions-architecture.md)) ; aucun destinataire perdu | relivraison par Postfix ([D7](001-01-decisions-architecture.md)) | injection de pannes de [007-02](007-02-serveur-lmtp.md) et [007-10](007-10-tests-et-ci.md) | 8 |

Les numéros EC-15 à EC-30 sont réservés dès maintenant ; les paires ICU qu'E6 ou 3.4 trouvent en désaccord avec MySQL vont sous EC-25. Un écart conditionnel qui se confirme (SMTPUTF8 en 2.3, `Host` absent en 3.2, minuscules Unicode et saut de ligne final d'un ID en 3.3, classes d'équivalence du comparateur en 7.4), comme toute nouvelle différence, prend le numéro libre suivant (EC-31 et au-delà), attribué par la personne qui tient le registre. Le registre ne garde que les différences visibles d'un utilisateur ou d'un client (API, Dashboard, contenu des mails, SMTP vu des expéditeurs) ; les changements d'exploitation (configuration, journald, commandes, sauvegardes, ligne de journal du bannissement de 5.4, page 500 qui renvoie à `journalctl -u <API_UNIT_NAME>`) vont dans le README de `v2/api` ou de `v2/relay`.

Le registre est vivant : l'étape qui porte un écart le met à jour, sous le même numéro, avec ce qu'elle retient. 4.2 met à jour EC-03, EC-04 et EC-07 ; 4.3 confirme la priorité de `Relay-Label` (EC-08) ; 4.7 étend EC-11 aux seaux et à `token_refill` ; 4.9 complète EC-13 ; [002-07](002-07-corpus-a-travers-postfix.md) mesure EC-12 et EC-15 à EC-17 ; 2.8 confirme EC-23 ; les étapes du jalon 5 confirment EC-24 à EC-29 ; 7.10 mesure EC-30 ; 8.2 marque EC-21 et EC-23 clos après le palier 3.

## Comportements à préserver

| Famille | V1 → V2 |
|---|---|
| Routes, méthodes, codes | identiques, sauf EC-01 |
| Textes d'erreur | identiques à l'octet (guillemets « » entourés d'espaces ordinaires) |
| Corps JSON | mêmes clés et valeurs ; ordre libre (EC-02) |
| Ordre des contrôles | identique (une requête invalide de deux façons reçoit la même erreur) |
| Limites et défauts | mêmes valeurs par défaut, toujours réglables |
| Classification côté relais | identique : un code définitif reste définitif |
| Dates | `.mmmZ`, UTC |

## Tests

- La suite de [001-04](001-04-suite-de-contrat-executable.md) traduit chaque cas ; contre l'API PHP, tous les cas « V1 et V2 » et « V1 seulement » sont verts.
- Script de contrôle, joué dans le job de contrat : chaque gabarit de `errors.json` est retrouvé dans `api/src` (ou dans `v2/api` quand le cas est « V2 seulement »).
- Relecture par une seconde personne : 10 textes et 5 ordres de contrôles tirés au hasard, comparés au PHP.

## Critères d'acceptation

- [ ] Les huit fichiers existent dans `v2/contract/`.
- [ ] Les huit routes du README (trois du relais, cinq développeurs) ont chacune une section avec tous les codes que le README annonce.
- [ ] 100 % des gabarits de `errors.json` retrouvés dans `api/src` par le script.
- [ ] Traçabilité : chaque test HTTP PHPUnit cité pointe vers une section.
- [ ] EC-01 à EC-30 présents, chacun avec sa portée de tests, sa décision et le jalon où il devient visible ([001-07](001-07-strategie-de-bascule-et-communication.md)).
- [ ] `GET /v1/relay/domains` spécifiée et marquée « V2 seulement ».

## Points d'attention

- Le README paraphrase parfois : seul le code fait foi pour les textes.
- Phoenix répond par défaut `{"errors":{"detail":"Not Found"}}` et `Plug.SSL` redirige les `POST` en `307` (à vérifier) : la spécification impose le format Slim et le `403` V1, à tenir en [003-02](003-02-https-en-tetes-et-ip-cliente.md).
- `Phoenix.Controller.json/2` pose `application/json; charset=utf-8` (à vérifier), alors que la V1 répond `application/json` sans charset : la suite compare l'en-tête exact, à tenir en [003-01](003-01-projet-configuration-et-journal.md).
- Les en-têtes `nosniff`, `X-Frame-Options` et `Referrer-Policy` viennent de [public/.htaccess](../../../api/public/.htaccess) (HOST-03) : ils font partie du contrat, mais Apache les pose, pas le PHP.
- Tout changement ultérieur passe par le registre et par une décision de 001-01 : le contrat est gelé.

> 💡 Le registre est aussi la liste de ce qu'il faudra annoncer aux utilisateurs (plan de communication de [001-07](001-07-strategie-de-bascule-et-communication.md)).
