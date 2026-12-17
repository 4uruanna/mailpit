# Étape 7.9 — Ping de santé

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md) (arbre, pool `:health`, configuration), [7.3](007-03-spool-durable.md) (`counts/0`, espace libre), [7.6](007-06-worker-et-client-api.md) (client HTTP, libellé, fausse API), [2.8](002-08-supervision-de-la-file.md) (fichier de la file Postfix), [4.5](004-05-ping-de-sante.md) (champs et bornes) ; [5.9](005-09-utilisateurs-et-page-statut.md) pour la vérification en préproduction · **Taille** : M

## Objectif

Le relais Elixir envoie `POST /v1/health` à cadence fixe, sans rafale, indépendamment des envois de mails. Le ping porte la latence du ping précédent, les compteurs du spool, la file Postfix du transport interne, la place libre du spool et des valeurs `null` quand une donnée est inconnue. Il contrôle aussi l'écart d'horloge avec l'API ([D10](001-01-decisions-architecture.md)), et son journal n'inonde pas. C'est vérifiable : les tests portés de `HeartbeatTest` passent, et la page Statut de l'API de préproduction ([5.9](005-09-utilisateurs-et-page-statut.md)) montre le relais `elixir-preprod` « Connecté », avec ses compteurs.

## Existant V1

- [`bin/heartbeat.php`](../../../relay/bin/heartbeat.php), **processus séparé** lancé par `bin/relay.php` :
  - `RELAY_HEARTBEAT_INTERVAL=0` donne `ping de santé désactivé (RELAY_HEARTBEAT_INTERVAL=0)`, et aucun ping ;
  - une configuration invalide donne `ping de santé : configuration invalide : …` et le code 1 ;
  - délai `min(RELAY_TIMEOUT, 10)` s, pour l'API comme pour Mailpit (R-HB-02) ;
  - premier ping immédiat, puis `next += intervalle` tant que `next <= maintenant` : un ping lent saute des créneaux au lieu d'en enchaîner (R-HB-03) ;
  - un processus orphelin s'arrête de lui-même (R-HB-04).
- [`Heartbeat.php`](../../../relay/src/Heartbeat.php) :
  - **compteurs** : `pending` et `failed` sont les totaux de deux recherches Mailpit. Si Mailpit échoue, les deux valent `null`, et le ping part quand même (R-HB-05) ;
  - **latence** : `latency_ms` est la durée de l'aller-retour du ping **précédent accepté**, connexion TCP et TLS comprises (curl, sans connexion persistante). Elle vaut `null` au premier ping et après tout échec (R-HB-06) ;
  - **journal sans inondation**, séparé pour Mailpit et pour l'API (R-HB-07) :
    - premier échec : WARN `<message> (rappel toutes les 10 minutes tant que l'échec dure)` ;
    - puis, au plus une fois par 10 min : WARN `<message> (en échec depuis <durée>, <n> essais)` ;
    - au retour : INFO `<message>, après <durée> d'échec (<n> essai(s) en échec)`, avec une durée en `<n> s` sous la minute, sinon en `<n> min` ;
    - messages : `ping de santé envoyé sans les compteurs : …` et `compteurs du ping de santé de nouveau lus dans Mailpit` ; `ping de santé non enregistré : …` et `ping de santé de nouveau accepté par l'API`.
- [`ApiClient::health`](../../../relay/src/ApiClient.php) : corps `{"latency_ms":…,"pending":…,"failed":…}`, en-tête `Mailpit-Label`. Un code hors 2xx donne `API injoignable : …` ou `API : HTTP <code> …`. La réponse n'est pas lue.
- API ([`HealthAction.php`](../../../api/src/Action/HealthAction.php)) :
  - corps de 4096 octets au plus ;
  - bornes : `latency_ms` de 0 à 3 600 000 ; `pending` et `failed` de 0 à 10⁹, ou `null`. Un ping hors bornes reçoit un `422` et il est perdu ;
  - champs inconnus ignorés ;
  - réponse `{"status":"ok","time":"…Z"}` à la milliseconde ;
  - la page Statut juge le relais déconnecté après 90 s sans ping (R-HB-09).
- Documentation : sections [Ping de santé](../../../relay/README.md#ping-de-santé) du relais et [Page Statut](../../../api/README.md#page-statut) de l'API.

## Travail à réaliser

1. **`AmnesicRelay.Heartbeat`**, `GenServer` sous `Delivery.Supervisor` ([7.1](007-01-application-configuration-et-deploiement.md)), démarré seulement si l'intervalle est > 0. Sinon, la ligne de démarrage de 7.1 dit `ping de santé désactivé`.
   - **Cadence** : premier ping au démarrage, puis la règle V1 sur `System.monotonic_time/1` : `next += intervalle` tant que `next <= maintenant`, puis `Process.send_after/3`. Un ping encore en cours au créneau suivant fait sauter ce créneau.
   - **Envoi** : dans une tâche, sur le pool `:health`, jamais sur celui du worker. Un gros envoi de pièce ne retarde donc pas le ping. Délai total `min(RELAY_TIMEOUT, 10)` s, par le mécanisme de [7.6](007-06-worker-et-client-api.md).
   - **Plantage** : le superviseur redémarre le processus, et la latence repart à `null`. En V1, la mort du ping arrêtait tout le relais. Une boucle de plantages finit par arrêter l'application ([7.1](007-01-application-configuration-et-deploiement.md)).
2. **Corps du ping**, encodé par `AmnesicRelay.Json`. Il garde toujours les trois clés V1 en tête, puis les trois de [4.5](004-05-ping-de-sante.md) :

   | Champ | Valeur | `null` quand |
   |---|---|---|
   | `latency_ms` | aller-retour du ping précédent accepté, en ms (horloge monotone) | premier ping, ping précédent en échec |
   | `pending` | mails de `msgs/` + `pending` de la file Postfix du transport | spool qui ne répond pas en 1 s, ou file Postfix inconnue (point 3) |
   | `failed` | mails de `failed/` | spool qui ne répond pas |
   | `postfix_pending` | `pending` de la file Postfix du transport | fichier non configuré ou inconnu |
   | `oldest_pending_s` | âge du plus ancien mail en attente, spool (`maintenant − Created`) et file Postfix confondus ; c'est ce que la page Statut affiche sous « Plus ancien en attente » | rien en attente, ou une des deux sources inconnue |
   | `spool_free_bytes` | place libre mesurée par [7.3](007-03-spool-durable.md) | mesure indisponible |

   - les valeurs sont **bornées** à celles de [4.5](004-05-ping-de-sante.md) (`latency_ms` ≤ 3 600 000 ; `pending`, `failed`, `postfix_pending` ≤ 10⁹ ; `oldest_pending_s` ≤ 31 536 000), pour qu'un ping ne reçoive jamais `422` ;
   - le corps reste sous 300 octets ;
   - `content-type: application/json` sans `charset` ([7.6](007-06-worker-et-client-api.md)), en-tête de libellé de [7.6](007-06-worker-et-client-api.md) (`Mailpit-Label`, puis `Relay-Label` après [9.4](009-04-retrait-du-code-v1.md)).
3. **File Postfix** (`AmnesicRelay.PostfixQueue`, fonction pure, horloge injectée). Deux variables, validées par [7.1](007-01-application-configuration-et-deploiement.md), noms proposés :
   - `RELAY_POSTFIX_QUEUE_FILE`, défaut `/run/amnesic/postfix-queue.json` ; vide = non utilisée. Le dossier est monté en lecture seule par [8.1](008-01-transport-lmtp-et-file.md) ;
   - `RELAY_POSTFIX_TRANSPORT`, défaut `amnesic` ; vaut `amnesic-preprod` pour l'instance de préproduction. C'est la clé du fichier, selon la règle de [2.8](002-08-supervision-de-la-file.md) : nom du service avant le premier `:`, `_` remplacé par `-`. Le service `amnesic_preprod` de [8.1](008-01-transport-lmtp-et-file.md) donne donc la clé `amnesic-preprod`.

   Le fichier est relu à chaque ping (64 Kio au plus). Il est **inconnu** dans ces cas : absent ou illisible, JSON invalide, `version` différente de 1, `"ok": false`, `generated_at` vieux de plus de 3 minutes, ou transport absent. Fichier inconnu : `pending`, `postfix_pending` et `oldest_pending_s` valent `null`, pour que la page Statut n'affiche jamais un faux zéro. Variable vide : `pending` compte le spool seul, et les deux champs Postfix valent `null`.
4. **Écart d'horloge** ([D10](001-01-decisions-architecture.md)) :
   - on lit `time` dans la réponse `200`, puis on le compare au milieu de l'aller-retour mesuré par l'horloge système : `écart = time − (départ + aller-retour / 2)` ;
   - si `|écart| − aller-retour / 2 > 1000 ms`, WARN `horloge du relais décalée de <n> ms par rapport à l'API : Created en dépend (D10)`. Ce message suit le même journal sans inondation ; le retour donne INFO `horloge du relais de nouveau alignée sur l'API` ;
   - si la réponse n'a pas de `time` lisible, l'écart n'est pas contrôlé, sans aucun message.
5. **Journal sans inondation** (`AmnesicRelay.Heartbeat.Alerts`, horloge injectée), port exact de R-HB-07 pour quatre services :

   | Service | Échec (WARN) | Retour (INFO) |
   |---|---|---|
   | API | `ping de santé non enregistré : <erreur>` | `ping de santé de nouveau accepté par l'API` |
   | compteurs | `ping de santé envoyé sans les compteurs : <erreur>` | `compteurs du ping de santé de nouveau lus` |
   | file Postfix | `ping de santé envoyé sans la file Postfix : <raison>` | `file Postfix de nouveau lue par le ping de santé` |
   | horloge | ligne du point 4 | ligne du point 4 |

   Les suffixes `(rappel toutes les 10 minutes …)`, `(en échec depuis …)` et `, après … d'échec (…)` sont identiques à la V1. L'erreur vient de `describe/2` de [7.6](007-06-worker-et-client-api.md) : `API injoignable : …` ou `API : HTTP <code> …`. Elle ne contient jamais le jeton.
6. **Contre l'API PHP** : la page Statut V1 ne regroupe pas les pings par libellé : [`HealthRepository.php`](../../../api/src/Persistence/HealthRepository.php) lit tous les pings, triés par `received_at` puis `id`, sans filtre de libellé. Les pings d'un second relais s'y mêleraient à ceux du relais PHP. Tant que l'API visée est en PHP, le relais Elixir tourne donc avec `RELAY_HEARTBEAT_INTERVAL=0` et se surveille par `status` ([7.8](007-08-refus-archive-et-commandes.md)). Les tests de compatibilité avec l'API PHP ([7.10](007-10-tests-et-ci.md)) vérifient tout de même qu'elle accepte le corps, champs nouveaux compris.

## Comportements à préserver

| Comportement | V1 | V2 | Écart |
|---|---|---|---|
| Ping indépendant des envois de mails | processus séparé | processus et pool HTTP séparés | non |
| Cadence fixe sans rafale, premier ping immédiat, délai de 10 s au plus | oui | identique (horloge monotone) | non |
| `latency_ms` du ping précédent, `null` après un échec | connexion neuve à chaque ping | connexion du pool réutilisée : latence plus basse | oui, déjà signalé en [5.9](005-09-utilisateurs-et-page-statut.md) ; Exploitation (README) : la mesure change, pas le comportement de la page Statut |
| Compteurs `null` quand ils sont inconnus, ping envoyé quand même | Mailpit | spool et file Postfix | adapté |
| Sens de `pending` | mails de Mailpit sans tag ; file Postfix absente depuis le jalon 2 | spool + file Postfix | oui : clôt EC-23 du registre de [1.3](001-03-specification-du-contrat-v1.md) (préproduction en [8.1](008-01-transport-lmtp-et-file.md), production au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md)) ; documenté en [8.7](008-07-documentation-du-relais-et-textes.md) |
| Journal : premier échec, rappel à 10 min, retour | API, Mailpit | API, compteurs, file Postfix, horloge ; « dans Mailpit » retiré | texte adapté |
| Mort du ping | arrêt du relais (code 1) | redémarrage par le superviseur | changement volontaire (OTP) |
| `RELAY_HEARTBEAT_INTERVAL=0` | ping désactivé | identique | non |

## Tests

- **Portés** de [`HeartbeatTest`](../../../relay/tests/HeartbeatTest.php), contre la fausse API de [7.6](007-06-worker-et-client-api.md), avec `TestClock` ([7.3](007-03-spool-durable.md)) :
  - `testPingCarriesThePreviousLatencyAndTheCounters` : `null`, puis un entier < 10 000 ; `pending` 2 et `failed` 1 tirés d'un spool de test ; libellé reçu ; journal vide ;
  - `testMailpitUnreachableStillPings` devient « spool qui ne répond pas » : ping envoyé avec des compteurs `null`, une seule ligne ;
  - `testFailuresAreLoggedOnceThenEvery10MinutesThenOnRecovery` : quatre `503` à 4 min d'intervalle, puis un succès. Trois lignes exactes : la première, `(en échec depuis 12 min, 4 essais)`, puis `après 16 min d'échec (4 essai(s) en échec)` ;
  - `testWrongTokenIsLogged` (jeton absent de la ligne) et `testApiUnreachable`.
- **Portés** de [`RelayProcessTest`](../../../relay/tests/RelayProcessTest.php) : `testHeartbeatCanBeDisabled` (aucun ping, ligne de démarrage) ; `testSigtermStopsTheHeartbeatToo` (arrêt ordonné) ; `testHeartbeatRunsBesideTheWorkerAndStopsTheRelayIfItDies` devient « ping planté et redémarré, worker intact ».
- **Nouveaux** :
  - cadence : une API qui met 25 s à répondre avec un intervalle de 10 s donne des créneaux sautés, jamais deux pings collés ;
  - indépendance : une pièce de 8 Mio bloquée chez la fausse API ne retarde pas le ping ;
  - fichier Postfix : nominal (somme dans `pending`, `postfix_pending`, âge le plus ancien) ; absent ; vieux de 3 min et 1 s ; `"ok": false` ; transport absent ; `version: 2` ; JSON tronqué ; fichier de 1 Mio. Chaque cas inconnu donne les trois `null` et une seule ligne WARN ;
  - variable vide : `pending` = spool seul, champs Postfix `null` ;
  - bornes : `pending` simulé à 2 × 10⁹, puis valeur envoyée à 10⁹ et `200` reçu ;
  - horloge : l'API répond un `time` décalé de +2 s, puis WARN unique et INFO au retour ; décalage de 0,8 s avec un aller-retour de 500 ms, puis aucun message ;
  - corps : clés V1 en tête, moins de 300 octets, accepté par la vraie API Phoenix (`PingPayload`, [4.5](004-05-ping-de-sante.md)) et par l'API PHP (champs ignorés).

## Critères d'acceptation

- [ ] Les 5 tests portés de `HeartbeatTest` et les 3 adaptés de `RelayProcessTest` passent, avec les textes V1 (sauf « dans Mailpit »).
- [ ] Aucun ping ne reçoit `422`, même avec des compteurs extrêmes simulés.
- [ ] Une file Postfix illisible ou périmée donne `null`, jamais `0`.
- [ ] L'écart d'horloge de plus de 1 s est signalé une fois, rappelé à 10 min, et son retour journalisé.
- [ ] En préproduction, la page Statut de [5.9](005-09-utilisateurs-et-page-statut.md) affiche `elixir-preprod` « Connecté », avec ses compteurs du spool. « File Postfix » et « Plus ancien en attente » ne sont vérifiables qu'après le montage de `/run/amnesic` : leur contrôle est un critère de [8.1](008-01-transport-lmtp-et-file.md).

## Points d'attention

- **Avant [8.1](008-01-transport-lmtp-et-file.md)**, `/run/amnesic` n'est pas monté : l'instance de préproduction de [7.1](007-01-application-configuration-et-deploiement.md) tourne avec `RELAY_POSTFIX_QUEUE_FILE` vide. Sinon, `pending` resterait `null`.
- **Connexion réutilisée** : si le proxy de l'API ferme les connexions inactives plus tôt que l'intervalle, chaque ping rouvre une connexion, et la latence remonte (délai d'inactivité du proxy à vérifier en [3.9](003-09-release-proxy-tls-et-preproduction.md)).
- **Seuil de 90 s** de la page Statut : à 30 s d'intervalle, un ping perdu passe inaperçu et deux de suite frôlent le seuil. Au-delà de 45 s d'intervalle, un seul ping perdu ferait afficher « Déconnecté ».
- L'API Phoenix ne fait plus de purge pendant le ping ([3.6](003-06-retention-et-maintenance.md)) : la latence n'a plus de pics dus à la maintenance, ce qui la rend encore moins comparable à celle de la V1.
- Le ping ne voit pas si Postfix arrive à joindre la socket LMTP. Ce cas se lit dans la file Postfix (`postfix_pending` qui grossit) et dans l'alerte de [2.8](002-08-supervision-de-la-file.md).
