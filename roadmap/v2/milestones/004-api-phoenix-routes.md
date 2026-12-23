# Jalon 4 — API Phoenix : routes du relais et des développeurs

> **Statut** : à faire · **Dépend de** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) (étapes [3.1](003-01-projet-configuration-et-journal.md) à [3.7](003-07-commandes-de-release.md) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour l'arrêt propre de 4.9, le rejeu de 4.11 et les essais en préproduction), [1.2](001-02-essais-de-faisabilite.md) (E7 et E8), [1.3](001-03-specification-du-contrat-v1.md), [1.4](001-04-suite-de-contrat-executable.md), [1.5](001-05-corpus-mime-de-reference.md), [1.6](001-06-socle-elixir-et-ci.md) ; [2.4](002-04-serveur-postgresql.md) pour 4.10, [2.6](002-06-preproduction-sur-la-machine.md) pour 4.11 · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, l'API Phoenix sert les huit routes du contrat `/v1`, à l'identique de l'API PHP sauf les écarts inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md) :
- les trois routes du relais : `POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}` et `POST /v1/health` ([D2](001-01-decisions-architecture.md)) ;
- les cinq routes des développeurs : `GET /v1/messages`, `GET` et `DELETE /v1/messages/{id}`, `GET` et `DELETE /v1/addresses` ([D3](001-01-decisions-architecture.md)).

Le contrat n'a aucune extension. La base de l'API porte en plus la vue `postfix_accepted_domains`, que Postfix lira au [jalon 8](008-postfix-reception-et-livraison-au-relais.md) ([D20](001-01-decisions-architecture.md)).

Pour le vérifier :
- la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md) passe à 100 % contre Phoenix, en CI et à travers le proxy de préproduction de la machine ;
- les tests du SDK passent contre Phoenix ;
- le relais PHP de préproduction remplit l'API de préproduction avec des mails complets, pièces rangées en base ([D24](001-01-decisions-architecture.md)).

Plus aucune route ne répond `501`.

## Contexte

Le jalon 3 a laissé en préproduction, sur la machine à la maison, une application Phoenix dont toutes les routes répondent `501 {"error":"Non implémenté"}`. Elle a déjà sa configuration, ses plugs HTTPS et IP, son schéma, le stockage des pièces en PostgreSQL ([3.5](003-05-pieces-jointes-en-postgresql.md)) et sa maintenance. Ce jalon y ajoute le métier, route par route. Dès [4.1](004-01-authentification-du-relais.md), la suite de contrat tourne contre Phoenix dans un job non bloquant, limité à une liste de fichiers : chaque étape y ajoute ceux qu'elle fait passer. [4.11](004-11-compatibilite-sdk-et-parite.md) lance ensuite toute la suite, rend le job bloquant et traite les écarts restants.

La production reste entièrement en V1 pendant ce jalon : API PHP sur OVH Perso, Mailpit et relais PHP sur la machine ([2.2](002-02-reception-v1-sur-la-machine.md)). La bascule de l'API est le [jalon 6](006-bascule-de-l-api.md), qui dépend de tout ce jalon. Ses critères visent la production : suite de contrat verte à travers le proxy, SDK vert, et une observation sans `5xx` ni `401` inattendu sur un jeton `mpt_`. Ce jalon prépare ce résultat en préproduction.

Trois autres jalons s'appuient sur des étapes précises :
- le Dashboard ([jalon 5](005-dashboard-phoenix.md)) utilise les pings de [4.5](004-05-ping-de-sante.md), le périmètre partagé et les fonctions de jetons de [4.6](004-06-jetons-et-portee.md), et les requêtes et comptages de [4.8](004-08-routes-developpeurs.md) ;
- le relais Elixir ([jalon 7](007-relais-elixir.md)) vise ce contrat. Il est développé contre une fausse API, puis contre l'API Phoenix de préproduction ; il n'est jamais branché sur l'API PHP de production ([D1](001-01-decisions-architecture.md)). Il envoie les champs de supervision lus en 4.5 ;
- Postfix ([jalon 8](008-postfix-reception-et-livraison-au-relais.md)) lit en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) la vue de [4.10](004-10-vue-des-domaines-acceptes.md).

## Périmètre

**Inclus** :
- authentification du relais (HTTPS, puis IP, puis jeton) avant toute lecture du corps, avec plusieurs jetons libellés ([D23](001-01-decisions-architecture.md)) et les adresses des relais vues depuis la machine ;
- lecture bornée des corps, validation du JSON Mailpit avec les textes d'erreur V1, nettoyage des octets NUL, coupes ;
- enregistrement idempotent (`created`, `updated`, `duplicate`) sans `500` en concurrence : pièces annoncées, complétude, purge `max_messages`, diffusion PubSub ([D14](001-01-decisions-architecture.md)) ;
- réception des pièces en flux, SHA-256 vérifié, contenu écrit en base dans la transaction qui marque la pièce `stored` ;
- ping de santé, y compris les champs de supervision du relais Elixir ;
- jetons de liste `mpt_…` et périmètre (adresses et motifs, Bcc compris) ;
- limite de requêtes en PostgreSQL ([D15](001-01-decisions-architecture.md)) ;
- routes des développeurs, `wait` et `since` ;
- vue `postfix_accepted_domains` et droit `SELECT` du rôle `postfix` ;
- suite de contrat et tests du SDK contre Phoenix, rejeu à travers le proxy de préproduction, tâche `mix contract.seed`.

**Exclu**, et où c'est traité :
- création et suppression des jetons dans le Dashboard : [5.8](005-08-jetons-de-liste.md) ; page Statut : [5.9](005-09-page-statut.md) ;
- reprise des mails, des pièces et des jetons existants : [6.2](006-02-reprise-des-donnees.md) ;
- jeton `php-prod` et bascule de l'API : [6.1](006-01-preparation-de-la-v1.md) et [6.5](006-05-bascule-de-production.md) ; jeton `elixir-prod` : avant la recette de [9.1](009-01-recette-de-bout-en-bout.md) ; révocation des jetons du relais PHP : [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) ;
- relais Elixir et champs de supervision : [jalon 7](007-relais-elixir.md) ; envoi de `Relay-Label` : [7.6](007-06-worker-et-client-api.md) ;
- purge des 7 jours et des pings de 48 h : [3.6](003-06-retention-et-maintenance.md) ;
- création du rôle `postfix` : [2.4](002-04-serveur-postgresql.md) ; lecture de la vue par Postfix et code de refus : [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [4.1 — Authentification du relais](004-01-authentification-du-relais.md) | Plug `RelayAuth` après `IpFilter`, plusieurs jetons comparés en temps constant, corps jamais lu avant, `?token=` journalisé sans valeur, adresses des relais de la machine ; `mix contract.seed`, adaptateur et job `contract-phoenix` non bloquant | 3.1, 3.2, 3.4 ; 1.4, 1.6, 3.7 pour la suite de contrat ; 3.9 pour les essais en préproduction |
| [4.2 — Validation et limites de taille](004-02-validation-et-limites-de-taille.md) | Lecture bornée (`413` + `max_body_size`), parseur pur du JSON Mailpit avec les textes V1, profondeur, dates, entiers bornés, nettoyage NUL, coupes | 4.1, 3.3 |
| [4.3 — Enregistrement idempotent](004-03-enregistrement-idempotent.md) | `Amnesic.Messages.save/2` en trois temps, fusion tronqué/complet, destinataires, pièces annoncées, complétude, purge, PubSub après commit | 4.2, 3.4, 3.6 |
| [4.4 — Réception des pièces](004-04-reception-des-pieces.md) | Flux par blocs avec SHA-256, contenu écrit en base avec l'état `stored` ([3.5](003-05-pieces-jointes-en-postgresql.md)), `already-stored` sans lecture, `409`/`404`/`413`/`415`/`422`, mail supprimé pendant l'envoi | 4.1, 4.3, 3.5 ; 3.9 pour les essais en préproduction |
| [4.5 — Ping de santé](004-05-ping-de-sante.md) | `POST /v1/health` borné à 4 Kio, `{status, time}` à la ms, libellé, champs de supervision facultatifs lus sans changer aucune réponse | 4.1, 4.2 ; 3.9 pour les essais en préproduction |
| [4.6 — Jetons et portée](004-06-jetons-et-portee.md) | Plug `ApiAuth`, jetons `mpt_` en SHA-256, `Amnesic.MailScope` partagé, jeton du relais en lecture seule, `401` contre `403` | 3.2, 3.3, 3.4, 4.1 |
| [4.7 — Limite de requêtes](004-07-limite-de-requetes.md) | Seaux en PostgreSQL, 120 requêtes par 120 s, `429` + `Retry-After` | 3.1, 3.4, 4.6 |
| [4.8 — Routes développeurs](004-08-routes-developpeurs.md) | `GET /v1/messages`, `GET`/`DELETE /v1/messages/{id}`, `GET`/`DELETE /v1/addresses`, dates `.mmmZ` | 3.3, 3.5, 4.3, 4.4, 4.6, 4.7 ; 3.9 pour les essais en préproduction |
| [4.9 — Attente `wait` et `since`](004-09-attente-wait-et-since.md) | `wait` 1 à 60 s par PubSub, `since` strict, `waited_ms`, arrêt propre | 4.3, 4.4, 4.8, 3.9 (point 10, arrêt propre), E7 de 1.2 |
| [4.10 — Vue des domaines acceptés](004-10-vue-des-domaines-acceptes.md) | Vue `postfix_accepted_domains` (colonne `domain`), `SELECT` au seul rôle `postfix`, requête de Postfix servie par l'index | 3.3, 3.4, E8 de 1.2 ; 2.4 pour le rôle, 3.9 pour le contrôle en préproduction |
| [4.11 — Compatibilité SDK et parité](004-11-compatibilite-sdk-et-parite.md) | Job `contract-phoenix` à 100 % et bloquant, tests du SDK, mode `--sql` de `mix contract.seed`, rapport d'écarts, rejeu à travers le proxy avec le jeton `contrat` | 4.1 à 4.10, 1.4, 1.5, 3.9, 2.6 |

Une fois 4.1 faite, deux branches avancent en parallèle : 4.2 → 4.3 → 4.4 d'un côté, 4.6 → 4.7 de l'autre. L'étape 4.5 ne demande que 4.1 et la lecture bornée de 4.2. L'étape 4.10 ne dépend d'aucune route : elle peut être faite à tout moment après 3.4.

## Critères de sortie

- [ ] Le job CI `contract-phoenix` (suite de [1.4](001-04-suite-de-contrat-executable.md), adaptateur `phoenix`) est vert à 100 % sur les projets `rapide` et `lent`, et il est bloquant. Les seuls cas sautés sont les cas « V1 seulement » des écarts de l'API inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md) : EC-01 à EC-08, EC-11, EC-13 et EC-18, plus tout écart nouveau, au numéro libre suivant (EC-38 et au-delà).
- [ ] Les tests du SDK passent contre Phoenix en CI, sans changer le code du SDK ([D3](001-01-decisions-architecture.md)).
- [ ] La CI de `v2/api` passe les tests V1 portés par les étapes 4.1 à 4.10, y compris les tests `:db_reel` de concurrence (upsert, pièces, seaux, `wait`).
- [ ] Le rejeu de [4.11](004-11-compatibilite-sdk-et-parite.md) passe à travers le proxy de préproduction :
  - un mail de 10 Mo reçoit `413` avec `max_body_size`, puis sa version tronquée est enregistrée ;
  - une pièce juste sous `API_MAX_ATTACHMENT_SIZE` de la préproduction (valeur de production relevée en 1.5, [3.9](003-09-release-proxy-tls-et-preproduction.md)) est rangée en base avec le bon SHA-256 ;
  - `wait=60` répond après 60 s, sans `502` ni `504`, depuis la machine et depuis l'extérieur de la maison, à travers la box ;
  - un `POST` en `http://`, envoyé depuis la machine, reçoit `403` en JSON ; depuis l'extérieur, le port 80 n'est pas ouvert (EC-31).
- [ ] Aucune route ne répond `501`, et la table de routage contient exactement les huit routes de 1.3 : un test la parcourt.
- [ ] Le corpus de [1.5](001-05-corpus-mime-de-reference.md), injecté par `bench/inject`, passe dans la chaîne V1 de préproduction (Mailpit de préproduction, relais PHP de préproduction, API Phoenix, [2.6](002-06-preproduction-sur-la-machine.md)). Tous les mails finissent `complete`, chaque pièce `stored` a son SHA-256 et journald ne montre aucune réponse `5xx`.
- [ ] Après la recette, les journaux de la préproduction (niveau debug compris) ne contiennent aucune valeur `mpt_…` ni aucun jeton du relais.
- [ ] Sur la machine, dans `amnesic_preprod`, `has_table_privilege('postfix', 'postfix_accepted_domains', 'SELECT')` est vrai, et faux pour `organization_domains` ; en CI, le rôle n'a aucun autre droit et la requête de Postfix passe par l'index ([4.10](004-10-vue-des-domaines-acceptes.md)). La lecture dans `amnesic` par `sudo -u postfix` relève de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).
- [ ] Le rapport d'écarts de 4.11 ne cite que des écarts du registre de 1.3. Tout écart nouveau y est inscrit, au numéro libre suivant (EC-38 et au-delà), avant la sortie du jalon.

## Risques et parades

| Risque | Parade |
|---|---|
| Corps lu avant l'authentification (un `Plug.Parsers` qui revient, un plug de journal) | Test en boîte noire de [4.1](004-01-authentification-du-relais.md) : `401` ou `403` sans attendre un corps annoncé de 50 Mio |
| `500` sur un octet NUL, un entier hors `bigint` ou une date exotique, que le relais rejoue sans fin | Nettoyage, bornes et format de date strict en [4.2](004-02-validation-et-limites-de-taille.md), tests de propriété jusqu'à l'écriture en base |
| Deux envois simultanés du même mail donnent une violation d'unicité, donc un `500` | `INSERT … ON CONFLICT DO NOTHING RETURNING`, puis `SELECT … FOR UPDATE`, puis test de concurrence réelle en [4.3](004-03-enregistrement-idempotent.md) |
| Comparaison des jetons dont la durée trahit le jeton | Empreintes de même longueur, comparées en temps constant sur toute la liste ([4.1](004-01-authentification-du-relais.md)) |
| Diffusion PubSub faite avant le commit, ou oubliée pour un mail sans pièce : `wait` relit trop tôt ou dort jusqu'au repli | Diffusion après commit depuis 4.3 et 4.4, repli de 5 s en [4.9](004-09-attente-wait-et-since.md), test « mail sans pièce » |
| Proxy laissé à ses réglages par défaut : `413` HTML sans `max_body_size`, mise en tampon, `wait=60` coupé | Exigences de [3.9](003-09-release-proxy-tls-et-preproduction.md) ; rejeu de 4.11 à travers le proxy, et à travers la box |
| Le serveur répond `413` sans lire le corps et le client reçoit une RST avant la réponse (comportement de Bandit à vérifier) | Test avec un vrai client qui envoie 10 Mio sans `Expect`, en [4.2](004-02-validation-et-limites-de-taille.md) |
| Date ou ordre des clés différents, ce qui casse un client | `Amnesic.Time.api/1` seul formateur ; JSON décodé comparé ([D3](001-01-decisions-architecture.md)) ; tests du SDK en 4.11 |
| Fenêtre de `401` pendant la rotation d'un jeton du relais | Plusieurs jetons acceptés ([D23](001-01-decisions-architecture.md)) ; procédure de rotation en 4.1 |
| Mail supprimé pendant l'envoi d'une pièce : contenu gardé sans mail, ou `500` | Verrou de la ligne du mail dans la transaction d'écriture de [3.5](003-05-pieces-jointes-en-postgresql.md) ; `404`, rien d'écrit ([4.4](004-04-reception-des-pieces.md)) |
| Pièce de 8 Mio copiée plusieurs fois en mémoire (BEAM, Postgrex, PostgreSQL) | Budget mesuré par E3 de [1.2](001-02-essais-de-faisabilite.md), repli en blocs de 1 Mio ([3.5](003-05-pieces-jointes-en-postgresql.md)) ; une pièce à la fois par relais |
| Vue perdue ou trop ouverte après une migration : Postfix ne lit plus rien, ou lit plus qu'il ne faut | Vue et droits créés par la même migration ; test d'introspection des droits du rôle `postfix` ([4.10](004-10-vue-des-domaines-acceptes.md)) |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) : contrats gelés, sans extension ;
- [D6](001-01-decisions-architecture.md) : ID public et adresses comparés exactement ;
- [D10](001-01-decisions-architecture.md) : `time` du ping exact à la ms ;
- [D11](001-01-decisions-architecture.md) et [D12](001-01-decisions-architecture.md) : Bcc indexé, `payload` et `source_ip` gardés ;
- [D14](001-01-decisions-architecture.md) et [D15](001-01-decisions-architecture.md) : `wait` par PubSub, seaux en PostgreSQL ;
- [D18](001-01-decisions-architecture.md) : `Mailpit-Label` et `Relay-Label` acceptés ;
- [D20](001-01-decisions-architecture.md) : domaines déclarés lus par Postfix dans une vue de la base de l'API ;
- [D23](001-01-decisions-architecture.md) : plusieurs jetons du relais ;
- [D24](001-01-decisions-architecture.md), [D25](001-01-decisions-architecture.md) et [D29](001-01-decisions-architecture.md) : un seul nœud et contenu des pièces en base, `OPTIONS` → `405`, 50 Mo à tous les étages.

**Prises dans ce jalon** :
- algorithme d'upsert en trois temps et table de fusion calculée en Elixir ([4.3](004-03-enregistrement-idempotent.md)) ;
- sujet PubSub et forme du message diffusé (4.3, repris en [4.9](004-09-attente-wait-et-since.md)) ;
- formats de date acceptés pour `Created` et `Date`, profondeur JSON et bornes des entiers ([4.2](004-02-validation-et-limites-de-taille.md)) ;
- noms et bornes des champs de supervision du ping, lus sans changer aucune réponse de la V1 ([4.5](004-05-ping-de-sante.md)) ;
- module de périmètre partagé `Amnesic.MailScope` ([4.6](004-06-jetons-et-portee.md), utilisé par [5.3](005-03-droits-et-perimetre.md)) ;
- contenu de la vue `postfix_accepted_domains` (tous les domaines déclarés) et droit du rôle `postfix` accordé par la migration qui la crée ([4.10](004-10-vue-des-domaines-acceptes.md)).

**Encore ouvertes** :
- priorité de `Relay-Label` quand les deux en-têtes sont présents (EC-08, règle proposée), à confirmer en 4.3 ;
- réponse à un corps plus court que son `Content-Length` (délai de lecture de Bandit), à trancher en 4.2 ;
- casse du domaine passé par Postfix à la requête de la vue, à vérifier par E8 et à fixer en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).
