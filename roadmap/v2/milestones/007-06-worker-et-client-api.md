# Étape 7.6 — Worker et client de l'API

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md) (configuration, journal, supervision), [7.3](007-03-file-d-attente-postgresql.md) (états et lecture de la file), [7.5](007-05-arbre-mime-pieces-et-apercu.md) (JSON figé et table des pièces), [1.3](001-03-specification-du-contrat-v1.md) (contrat) · **Taille** : L

## Objectif

Un worker unique relaie vers l'API les mails `pending` de la file en PostgreSQL, avec les règles du relais PHP : plus ancien d'abord, un mail à la fois, pièces réclamées une par une avec leur SHA-256, nouvel essai de 30 s à 1 h sans limite, refus définitifs mis de côté. Le client HTTP garde les garanties V1 : HTTPS, TLS vérifié, pas de redirection, délai total, jeton jamais journalisé. C'est vérifiable : les scénarios portés de `WorkerTest` et `HttpTest` passent contre la fausse API, et le relais livre à l'API Phoenix ([7.10](007-10-tests-et-ci.md)).

## Existant V1

- [`Worker.php`](../../../relay/src/Worker.php) :
  - **ordre** : du plus ancien au plus récent ; un mail qui attend son nouvel essai est sauté et ne bloque pas les suivants (R-WRK-03, R-WRK-08) ; jamais deux requêtes « mail » en même temps vers l'API (R-DLV-01) ;
  - **un mail** : `POST /v1/messages`, puis une requête par PartID de `missing` (**première** réponse, dans son ordre), l'état étant remplacé par chaque réponse ; état final non `complete` → passager `l'API attend encore : <ids>` ; tag `relayed` posé seulement après `"complete": true` (R-DLV-06 à R-DLV-10) ;
  - **nouvel essai** : `min(3600, 30 × 2^min(n−1, 10))`, soit 30, 60, 120, 240, 480, 960, 1920 puis 3600 s, sans limite ; table en mémoire, donc un redémarrage réessaie tout aussitôt et repart à « essai 1 » (R-RETRY-01 à R-RETRY-03) ; WARN avant le 10e essai, ERROR ensuite ;
  - **exception inattendue** : passager `<Classe> : <message>`, jamais un refus (R-DLV-13).
- [`ApiClient.php`](../../../relay/src/ApiClient.php) : `Authorization: Bearer` sur chaque requête ; `Mailpit-Label` sur le message et le ping, pas sur les pièces, absent si vide, `\r` et `\n` retirés ; pièce en `application/octet-stream` avec `X-Content-SHA256` (hexadécimal minuscule) ; ID et PartID passés par `rawurlencode`. Une réponse 2xx n'est valide que si `complete` est un booléen et `missing` une liste (valeurs converties en chaînes) ; `too_large` est facultatif ; `id` et `status` sont ignorés (R-API-04).
- [`Http.php`](../../../relay/src/Http.php) : `User-Agent: mailpit-relay/2.0`, `Expect:` vide, connexion `min(10, délai)` s, délai **total** `RELAY_TIMEOUT` (60 s), redirections non suivies, protocoles `http,https` seulement, statut 0 quand il n'y a pas de réponse. `describe` donne `<quoi> : <erreur>` ou `<quoi> : HTTP <code> <corps>`, corps nettoyé aux deux bouts et coupé à 200 caractères (R-HTTP-02).
- Encodage JSON : `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE` ([`MessageTruncator::encode`](../../../relay/src/MessageTruncator.php)).
- Classification (tableau du [README du relais](../../../relay/README.md), R-API-05, R-API-06) :

  | Requête | Refus définitif | Passager (nouvel essai) |
  |---|---|---|
  | `POST /v1/messages` | `400`, `415`, `422` ; `413` après 3 versions tronquées ([7.7](007-07-troncature.md)) | statut 0 (`injoignable`), `401`, `403`, `404`, `405`, `429`, `3xx`, `5xx`, tout autre code ; 2xx invalide |
  | `POST /v1/messages/{id}/part/{partId}` | `409`, `413`, `415` | `404` (le message entier repart au prochain essai), `422` (empreinte), le reste comme ci-dessus |

- Non testé en V1 : progression complète du nouvel essai et passage en ERROR, `404`/`422`/`413`/`415` sur une pièce, `400`/`415` sur le message, « réponse inattendue », « l'API attend encore », exception, CR/LF du libellé, TLS réel.

## Travail à réaliser

1. **`AmnesicRelay.Http`**, portage de `Http.php` sur Finch :
   - deux pools : `:api` (worker, une connexion) et `:health` ([7.9](007-09-ping-de-sante.md)), enfants ajoutés à l'arbre de [7.1](007-01-application-configuration-et-deploiement.md) ;
   - `request/6` rend `%{status: 0 | code, body: binaire, error: nil | texte}` et ne lève jamais ;
   - connexion : `min(10, délai)` s ; inactivité (`receive_timeout`) : le délai ; **délai total** imposé par le relais, car le `receive_timeout` de Finch ne mesure que l'inactivité (R-SEC-06). La requête tourne dans une tâche, tuée à l'échéance : statut 0, `délai total de <n> s dépassé` ;
   - Finch ne suit pas les redirections : un 3xx est passager (R-API-09). Si Req est préféré, `redirect: false` et `retry: false` sont obligatoires ;
   - réponse bornée à 1 Mio, ce qui est nouveau : au-delà, statut 0 et `réponse de plus de 1048576 octets` (`Finch.stream_while/5`, à vérifier sur la version retenue) ;
   - TLS : `verify_peer`, vérification du nom d'hôte, CA du système (paquet `ca-certificates` de l'image de [7.1](007-01-application-configuration-et-deploiement.md)). Le magasin utilisé par défaut par Mint est à vérifier. Les tests injectent leur CA par la configuration de test, jamais par une variable d'environnement ;
   - en-têtes : `user-agent: amnesic-relay/<version>` (l'API ne lit pas cet en-tête : aucune occurrence dans `api/src`) ; pas d'`expect: 100-continue` ;
   - `describe/2` reprend les deux formats V1. Le corps est assaini (UTF-8 invalide → U+FFFD), débarrassé aux deux bouts des seuls caractères du `trim` de PHP (espace, `\t`, `\n`, `\r`, `\0`, `\x0B`), puis coupé à 200 **points de code**. `String.slice/3` ne convient pas : il compte des graphèmes.
2. **`AmnesicRelay.Json`**, encodeur unique du relais, à aligner avec [7.5](007-05-arbre-mime-pieces-et-apercu.md). Il assainit l'UTF-8 invalide (`String.replace_invalid/2`, Elixir ≥ 1.16), puis appelle `Jason.encode!(…, escape: :javascript_safe)` : `/` et l'Unicode restent tels quels, U+2028 et U+2029 sont échappés comme le fait PHP par défaut (équivalence à vérifier par l'oracle de [7.7](007-07-troncature.md)). Il sert au JSON figé, aux versions tronquées et au ping. Sans l'assainissement, `Jason` lèverait une exception sur un binaire non UTF-8, et le mail serait réessayé sans fin.
3. **`AmnesicRelay.ApiClient`** :
   - `post_message/3` envoie **les octets exacts du JSON figé** (`analysis_json`, identiques à chaque essai, à chaque `resend` et à chaque `retry-failed`), avec `content-type: application/json` sans `charset`, comme les lignes 44 (message) et 116 (ping) d'`ApiClient.php`, et le libellé. Sur `413`, il délègue à [7.7](007-07-troncature.md). Le `Created` envoyé est donc celui du JSON figé, à la milliseconde ;
   - `post_part/5` : `content-type: application/octet-stream`, `x-content-sha256`, corps décodé par morceaux depuis le brut, et `content-length` explicite, comme curl en V1 : jamais de corps `chunked`, que la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md) n'exerce pas (traitement par nginx, [3.9](003-09-release-proxy-tls-et-preproduction.md), et par Bandit à vérifier). L'URL est encodée par `URI.encode(x, &URI.char_unreserved?/1)`, équivalent de `rawurlencode` ;
   - jeton : `authorization: Bearer <RELAY_API_TOKEN>` partout, jamais dans l'URL ni dans le journal ;
   - libellé : en-tête `relay-label` ([D18](001-01-decisions-architecture.md)), défini par une seule constante : le relais Elixir ne parle qu'à Phoenix, qui l'accepte depuis [4.3](004-03-enregistrement-idempotent.md). CR/LF retirés, absent si `RELAY_LABEL` est vide, pas sur les pièces ;
   - classification : `@permanent_message [400, 413, 415, 422]` et `@permanent_part [409, 413, 415]`, résultat `{:ok, état} | {:transient, texte} | {:permanent, texte}`. Les textes reprennent les libellés V1 : `API (message)`, `API (message tronqué)`, `API (pièce <pid>)`, suivis de ` injoignable`, ` refus définitif` ou ` réponse inattendue` ;
   - réponse 2xx : objet JSON avec `complete` booléen et `missing` liste (entiers convertis en chaînes) ; `too_large` liste facultative, `[]` par défaut ; `id` et `status` ignorés ;
   - enveloppe : `MAIL FROM`, `RCPT TO` et `XFORWARD` restent dans la file et ne sont **pas** envoyés à l'API. Le JSON ne contient que les champs du contrat ([D12](001-01-decisions-architecture.md), [7.5](007-05-arbre-mime-pieces-et-apercu.md)) : aucune colonne ni clé de `payload` n'est donc à prévoir côté API ([3.4](003-04-schema-postgresql.md)).
4. **`AmnesicRelay.Worker`**, un seul `GenServer` nommé, actif seulement quand le verrou d'instance est tenu ([7.3](007-03-file-d-attente-postgresql.md)) :
   - **choix** : `next_due/1` rend le mail `pending` au `Created` le plus ancien, puis à l'ID le plus petit, dont le prochain essai est échu. S'il n'y en a aucun, une minuterie court jusqu'au plus proche, plafonnée à 30 s (filet de sécurité). La file réveille le worker après chaque mail validé en LMTP, et les commandes de [7.8](007-08-refus-archive-et-commandes.md) font de même. Un réveil reçu pendant un envoi relance un choix dès la fin de cet envoi (R-PROC-08) ;
   - **un envoi à la fois**, dans une tâche (`Task.Supervisor.async_nolink`) que le worker attend sans se bloquer : il répond pendant ce temps à `status` et aux réveils. Un `raise`, un `exit` ou un `throw` de la tâche est un échec passager `<Module> : <message>` (R-DLV-13), sauf pendant l'analyse ([7.5](007-05-arbre-mime-pieces-et-apercu.md), point 8). Seuls des appels courts à la base se font dans le `GenServer` : la lecture d'un brut et l'analyse tournent dans la tâche ;
   - **livraison d'un mail** :
     1. l'ID doit respecter `^[A-Za-z0-9_-]{1,64}$`, sinon refus `ID invalide` et ERROR (V1 : ignoré sans rien écrire, R-WRK-09). La contrainte de la table ([7.3](007-03-file-d-attente-postgresql.md)) rend ce cas théorique ;
     2. analyse figée absente : le worker demande l'analyse à [7.5](007-05-arbre-mime-pieces-et-apercu.md), puis `freeze_analysis/2`. Une exception donne un refus « analyse impossible » ([7.8](007-08-refus-archive-et-commandes.md)) ; un délai ou un tas dépassé donne un échec passager, puis ce même refus au troisième ;
     3. `post_message`. À la première réponse 2xx, `mark_api_seen/1` ([7.3](007-03-file-d-attente-postgresql.md)), qui conditionne `retry-failed --reparse` ([7.8](007-08-refus-archive-et-commandes.md)) ;
     4. pour chaque PartID de `missing` de la première réponse : contenu décodé fourni par [7.5](007-05-arbre-mime-pieces-et-apercu.md), lu dans le brut grâce à `parts_index` ; SHA-256 recalculé par morceaux et comparé à l'empreinte figée, puis `post_part`. Un PartID absent de `parts_index` donne un refus `l'API réclame la pièce <pid>, inconnue de l'analyse figée`. Une empreinte différente donne un refus `brut corrompu`, comme en [7.5](007-05-arbre-mime-pieces-et-apercu.md) ;
     5. état final non `complete` : passager `l'API attend encore : <ids>` ;
     6. `complete` : `mark_relayed/2` passe le mail en `relayed` (avec `truncated`, [7.7](007-07-troncature.md)) : il reste en base, dans l'archive ([7.8](007-08-refus-archive-et-commandes.md)). Puis le worker écrit INFO et un WARN par pièce `too_large`.
   - **échec passager** : `record_attempt/3` écrit `attempts`, `last_error`, `last_error_kind` et `next_attempt_at`. Si cette écriture se perd lors d'un arrêt brutal, le compteur est simplement un peu plus bas ;
   - **retour de l'API** : le worker retient tout échec `injoignable` ou `5xx`, d'un envoi ou d'un ping ([7.9](007-09-ping-de-sante.md)). Au premier succès qui suit, envoi ou ping, `reschedule_api_failures/0` remet à maintenant l'échéance des mails `pending` dont la dernière erreur est de ce type, puis le worker se réveille. `attempts` ne change pas. Deux remises sont séparées d'au moins 10 min, valeur proposée (la seconde est différée, pas perdue) : un mail qui provoque à lui seul un `5xx` ne repart donc pas à chaque ping ;
   - **base indisponible** : le worker ne choisit plus rien et réessaie toutes les 30 s ; journal sans inondation du module de [7.9](007-09-ping-de-sante.md) (`base du relais indisponible : <erreur>`, rappel toutes les 10 min, INFO au retour). Si l'API a répondu `complete` mais que `mark_relayed/2` échoue, le mail reste `pending` : il est renvoyé plus tard et l'API répond doublon ;
   - **démarrage** : `next_attempt_at` des mails `pending` est remis à l'heure du démarrage, donc tous sont échus (un redémarrage relance tout, ce qu'attend l'étape 5.2 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md)). Le compteur d'essais, lui, est gardé. C'est la réponse à la décision ouverte du [jalon](007-relais-elixir.md) sur le délai au redémarrage ;
   - **refus définitif** : `mark_failed/2` passe le mail en `failed`, avec la raison. Si cette écriture échoue, le worker écrit un WARN et le mail reste en attente, avec le délai normal ;
   - **arrêt** (`SIGTERM`) : la tâche en cours est tuée et rien n'est marqué. Le mail repart au démarrage, et l'API le reconnaît comme doublon (R-PROC-07) ;
   - **sonde** : le `GenServer` publie son heure toutes les 10 s pour `AmnesicRelay.Health` ([7.11](007-11-installation-et-mise-en-service.md)), par une minuterie propre, envoi en cours ou non, base disponible ou non ;
   - **envoi long** : au bout de 2 min, puis toutes les 10 min, un WARN le signale, sans effet sur la sonde.
5. **Journal**, au format `[relay] NIVEAU message` de [7.1](007-01-application-configuration-et-deploiement.md). Le sujet est coupé à 60 points de code :

   | Niveau | Ligne | V1 |
   |---|---|---|
   | INFO | `mail <id> enregistré par l'API (<sujet>), <n> pièce(s) envoyée(s), essai <n>` | identique |
   | WARN | `mail <id> : pièce <pid> « <nom> » (<taille> octets) au-delà de la limite de l'API, seule sa description est enregistrée` | identique |
   | WARN, puis ERROR dès le 10e | `mail <id> : échec de l'essai <n> (<erreur>), nouvel essai dans <s> s` | identique |
   | ERROR | `mail <id> refusé par l'API (<raison>) : mis de côté dans la file du relais (failed)` | fin changée (`tag « relay-failed » posé dans Mailpit`) |
   | WARN | `mail <id> : mise de côté impossible (<erreur>), nouvel essai plus tard` | remplace `tag d'échec non posé` |
   | WARN | `envoi du mail <id> en cours depuis <n> min` | nouveau |

6. **Fausse API** `AmnesicRelay.FakeApi`, créée ici dans `v2/relay/test/support/`, car les tests de cette étape en ont besoin les premiers. C'est un Plug servi par l'aide Bandit de [1.6](001-06-socle-elixir-et-ci.md), portage de [`api-router.php`](../../../relay/tests/Fixtures/api-router.php) avec les mêmes options et le même journal des requêtes (`Relay-Label` à la place de `Mailpit-Label`), plus les comportements listés en [7.10](007-10-tests-et-ci.md) (point 3). [7.7](007-07-troncature.md), [7.8](007-08-refus-archive-et-commandes.md) et [7.9](007-09-ping-de-sante.md) la réutilisent ; 7.10 y ajoute le service autonome et le contrôle de fidélité.
7. **Configuration** : `RELAY_API_URL`, `RELAY_API_TOKEN`, `RELAY_TIMEOUT` et `RELAY_LABEL`, validées par [7.1](007-01-application-configuration-et-deploiement.md) (HTTPS obligatoire, `http://` seulement vers `localhost`, `127.0.0.1` ou `::1`, R-SEC-01). Le client revérifie le schéma avant chaque requête, par défense en profondeur. Aucune variable nouvelle : `RELAY_POLL_INTERVAL` et `RELAY_BATCH_SIZE` disparaissent (filet fixe de 30 s).

## Comportements à préserver

| Comportement | V1 | V2 | Écart |
|---|---|---|---|
| Ordre, un à la fois, pas de blocage par un mail en attente | Mailpit, `retries` | file en base, tâche unique | non |
| Courbe 30 s → 3600 s, sans limite | mémoire | colonnes `attempts` et `next_attempt_at` | non |
| Retour de l'API après une panne | chaque mail garde son délai, jusqu'à 1 h | mails en attente relancés au premier succès | oui, plus rapide : Exploitation (README) |
| Redémarrage : tout est réessayé aussitôt | oui, « essai 1 » | oui, compteur conservé | oui (journal seulement) : Exploitation (README) |
| Classification des codes, « réponse inattendue », « l'API attend encore » | `ApiClient.php` | identique | non |
| Pièce introuvable ou empreinte différente | passager (Mailpit pouvait se rattraper) | refus définitif, `brut corrompu` pour l'empreinte (rien ne changera) | oui, interne au relais |
| Exception → passager | `Throwable` | `raise`, `exit`, `throw`, hors analyse ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) | non |
| Jeton seulement dans `Authorization` ; libellé nettoyé | oui | identique, en-tête `Relay-Label` | EC-08 |
| `User-Agent` | `mailpit-relay/2.0` | `amnesic-relay/<version>` | oui, sans effet (l'API ne le lit pas) |
| Textes d'erreur réseau | messages de curl (`Could not resolve host`…) | messages de Mint | oui : dépannage écrit dans `v2/relay/README.md` en [9.6](009-06-documentation-de-la-reception.md) ; la [Partie 7](../../../docs/mailpit/07-relay.md) y est marquée « remplacée », puis réécrite en [10.1](010-01-tutoriel-d-installation-v2.md) |

## Tests

Portés en ExUnit (job `v2-relay`), contre la fausse API du point 6 et avec la base de test de [1.6](001-06-socle-elixir-et-ci.md) (point 7) :
- [`WorkerTest`](../../../relay/tests/WorkerTest.php) :
  - `testDeliversTheFullMessageThenTagsIt` : JSON figé reçu octet pour octet, pièces avec le bon SHA-256, ordre exact des requêtes, mail `relayed` ;
  - `testPermanentRefusalTagsTheMessageAsFailed` et `testPermanentPartRefusalTagsTheMessageAsFailed` (`422`, `409`) : `failed`, un seul envoi sur deux passages ;
  - `testTransientErrorIsRetriedLaterWithoutTag` : `500`, `nouvel essai dans 30 s`, pas de renvoi avant l'échéance, livré après redémarrage ;
  - `testUnauthorizedIsTransient`, `testTooLargePartsAreNotSent` ;
  - `testBatchesAreProcessedOldestFirst` et `testBacklogIsProcessedOldestFirstAcrossBatches`, réunis : 5 mails livrés dans l'ordre des `Created` ;
  - `testDeferredOldestBatchDoesNotBlockNewerMessages` : m1 et m2 en échec, m3 à m5 livrés ;
  - `testMessageArrivingDuringAPassTriggersAnotherPass` devient « un mail validé pendant un envoi part juste après, sans attendre le filet » ;
  - `testChecksumMismatchFromMailpitIsTransient` devient « empreinte différente de celle figée → refus `brut corrompu` » ;
  - les cas Mailpit (non lu, mail supprimé, Mailpit injoignable, mauvais identifiants) sont obsolètes.
- [`HttpTest`](../../../relay/tests/HttpTest.php) : POST avec en-têtes et corps, sans `Expect` ; code d'erreur rendu tel quel ; redirection non suivie ; taille maximale ; délai dépassé ; connexion refusée ; `http` et `https` seuls acceptés (`file://` refusé) ; `describe` coupé à 200 points de code. GET, PUT et Basic Auth servaient Mailpit : obsolètes.

Nouveaux :
- courbe complète, avec une horloge simulée : 30, 60, 120, 240, 480, 960, 1920, 3600, 3600 s, WARN jusqu'au 9e essai, ERROR au 10e ;
- compteur relu après redémarrage, tous les mails échus au démarrage ;
- API à `503` pendant 2 h simulées, puis `200` : tous les mails en attente partent en moins d'une minute, que le premier succès soit un envoi ou un ping ; un mail qui reçoit toujours `500` ne repart pas plus d'une fois par 10 min à cause des pings ;
- envoi simulé de 5 min (horloge injectée) : l'heure du worker reste publiée toutes les 10 s, un seul WARN `envoi du mail … en cours depuis 2 min` ;
- chaque code des deux tableaux, plus `2xx` sans `complete`, `missing` qui n'est pas une liste, `missing` d'entiers ;
- `404` sur une pièce, puis renvoi du message entier au prochain essai ;
- « l'API attend encore » quand la fausse API garde une pièce en `missing` ;
- exception levée dans la tâche, puis `exit` : passager, worker vivant ;
- PartID réclamé inconnu : refus ;
- PostgreSQL arrêté pendant un envoi : mail resté `pending`, renvoyé au retour de la base, `duplicate` reçu ;
- libellé avec `\r\n` : en-tête propre ; libellé vide : pas d'en-tête ; pièces sans libellé ;
- `Content-Type` journalisé par la fausse API : `application/json` exact, sans `charset`, pour le message et le ping ;
- jeton absent du journal sur un `401` ;
- `content-length` présent et pas de `transfer-encoding: chunked` sur une pièce de 8 Mio ;
- délai total : une fausse API qui envoie un octet par seconde est coupée à `RELAY_TIMEOUT` ; réponse de 2 Mio : statut 0 ;
- TLS : certificat auto-signé refusé (passager), CA de test acceptée, nom d'hôte faux refusé ;
- JSON figé contenant de l'UTF-8 invalide : U+FFFD envoyé, aucune exception ;
- la fausse API compte les requêtes simultanées sur `/v1/messages*` : jamais plus d'une.

Contre l'API Phoenix : job `v2-relay-api` de [7.10](007-10-tests-et-ci.md), puis l'instance de préproduction en [7.11](007-11-installation-et-mise-en-service.md).

## Critères d'acceptation

- [ ] Les 11 scénarios portés de `WorkerTest` (les 3 de troncature sont en [7.7](007-07-troncature.md)) et les 8 de `HttpTest` passent, avec les mêmes lignes de journal (sauf les deux lignes changées du tableau).
- [ ] La classification est couverte code par code pour le message et pour la pièce.
- [ ] Courbe de nouvel essai, passage en ERROR au 10e essai et relance au retour de l'API vérifiés avec une horloge simulée.
- [ ] Jamais plus d'une requête « mail » à la fois vers l'API, mesuré par la fausse API.
- [ ] Délai total, borne de réponse, refus des redirections et vérification TLS testés.
- [ ] Les deux lignes de journal changées, l'écart sur le compteur d'essais et la relance au retour de l'API sont notés pour le README de `v2/relay` ([9.6](009-06-documentation-de-la-reception.md)) : ce sont des écarts d'exploitation, hors du registre de [1.3](001-03-specification-du-contrat-v1.md).

## Points d'attention

- **Rattrapage après une panne de l'API** : le premier ping accepté relance tous les mails en attente (point 4), donc 30 s environ après le retour. Sans ping (`RELAY_HEARTBEAT_INTERVAL=0`), il faut attendre le premier envoi réussi. Si l'API reste injoignable au démarrage, chaque mail coûte jusqu'à 10 s (connexion), et jusqu'à `RELAY_TIMEOUT` si l'API accepte la connexion puis se tait.
- **Même machine** : relais et API sont sur la machine à la maison ([D4](001-01-decisions-architecture.md)) ; une pièce de 8 Mio ne passe plus par la box. `RELAY_TIMEOUT` garde sa valeur V1 ; le relever seulement si le journal montre `délai total … dépassé`.
- **Un seul envoi à la fois** reste la règle, même si Phoenix supporterait le parallélisme ([D7](001-01-decisions-architecture.md)). Le revoir relève de la V2.x.
- **`409` « pièce déjà reçue avec un contenu différent »** met le mail de côté alors qu'il est en partie dans l'API (défaut V1 connu). Avec l'analyse figée, ce cas ne survient qu'après un `--reparse`.
- **Tâche tuée à l'échéance** : la connexion de Finch doit être fermée, pas rendue au pool (à vérifier).
- 🔒 La liste des en-têtes journalisés exclut `authorization`. Un test vérifie que le jeton n'apparaît dans aucune ligne, même en `debug`.
