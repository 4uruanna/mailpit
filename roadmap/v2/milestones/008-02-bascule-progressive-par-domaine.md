# Étape 8.2 — Bascule progressive par domaine

> **Jalon** : [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Dépend de** : [8.1](008-01-transport-lmtp-et-file.md), [8.3](008-03-recette-de-bout-en-bout.md) (recette de préproduction), [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) clos, [5.9](005-09-utilisateurs-et-page-statut.md) · **Taille** : L

## Objectif

Le trafic de production passe de Mailpit et du relais PHP au relais Elixir par paliers. Chaque palier peut être annulé en quelques minutes sans perte. L'ordre suit R5 de [1.7](001-07-strategie-de-bascule-et-communication.md) :
1. préproduction, faite en [8.1](008-01-transport-lmtp-et-file.md) ;
2. domaine de test dédié ;
3. domaines d'organisation, un par un ;
4. base.

Pendant la coexistence, les deux relais alimentent la même API, chacun avec son jeton et son libellé ([D23](001-01-decisions-architecture.md)). Chaque palier a son go/no-go, ses contrôles de parité et sa fenêtre d'observation. Toute la progression a une durée bornée.

## Existant V1

- **Un seul relais**, un seul jeton partagé (AUTH-06), une seule série sur la page Statut. Le relais traite les mails strictement l'un après l'autre : jamais deux requêtes « mail » simultanées vers l'API (R-DLV-01).
- **Après le jalon 6** ([6.5](006-05-bascule-de-production.md), [6.7](006-07-retrait-d-ovh.md)) :
  - le relais PHP de production envoie `RELAY_LABEL=php-prod` avec le jeton `php-prod` ;
  - le projet `production` de la suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)) n'a plus de jeton : son jeton dédié `contrat` a été retiré à la clôture de 6.5, et chaque recette qui rejoue ce projet en ajoute un neuf, puis le retire ;
  - `API_RELAY_TOKENS` est un secret Podman, et la rotation suit [4.1](004-01-authentification-du-relais.md) : ajouter, configurer, vérifier `relay_tokens.last_used_at`, retirer.
- **Routage** ([2.3](002-03-transport-vers-mailpit-et-file.md), [2.6](002-06-chaine-de-preproduction.md)) : tout passe par `relay_transport = mailpit:[127.0.0.1]:1025`. `transport_maps` est réservé aux exceptions et ne contient que la préproduction, passée en LMTP en 8.1.
- **Renvoi et contrôle global** (Partie 8, 5.3 ; R-TAG-02) : retirer le tag `relayed` fait renvoyer le mail, et l'API répond doublon. Le nombre de mails `tag:relayed` égale le `total` de l'API, en l'absence de purge.
- **Retour arrière prévu par 1.7** : retirer l'entrée `transport_maps` et lancer `postfix reload`. Le relais Elixir vide son spool avant d'être arrêté. Ce retour reste possible jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md).

## Travail à réaliser

1. **Préparation**, une seule fois, avant le palier 1 :
   - **jalon 6 clos**, fenêtre d'observation close (R4 de [1.7](001-07-strategie-de-bascule-et-communication.md)) : une seule brique change à la fois. Le palier 0 et la recette de préproduction de [8.3](008-03-recette-de-bout-en-bout.md) ont pu commencer avant ;
   - jeton `elixir-prod` (`openssl rand -hex 32`) ajouté à `API_RELAY_TOKENS` selon [4.1](004-01-authentification-du-relais.md), API redémarrée à l'heure creuse (R10). La ligne `[auth] jetons du relais acceptés : …` doit citer `php-prod` et `elixir-prod` ;
   - instance de production du relais : Quadlet de [7.1](007-01-application-configuration-et-deploiement.md), montages de [8.1](008-01-transport-lmtp-et-file.md) (`/var/spool/postfix/private/amnesic-relay/`), unité `amnesic-relay`, `RELAY_LABEL=elixir-prod`, `RELAY_API_URL=https://api.mondomaine.fr`. Elle tourne d'abord 24 h sans trafic : la page Statut montre `elixir-prod` « Connecté », avec 0 en attente ;
   - **IP du relais** (point 11 de 7.1) : en cas A, le relais Elixir sort de son propre réseau (`10.89.31.0/24`), pas du réseau `mailpit` du relais PHP. Ce sous-réseau entre dans `API_RELAY_ALLOWED_IPS` avec le jeton, pour un seul redémarrage de l'API. Au premier ping, la ligne `[ip-filter]` confirme l'adresse vue par l'API ; un `403` se corrige comme en [6.5](006-05-bascule-de-production.md). En cas B, l'IP de la box est commune aux deux relais et la liste ne change pas ;
   - **groupes de domaines** : une requête en lecture sur la base Phoenix compte, sur 7 jours, les mails dont les destinataires couvrent plusieurs domaines d'organisation (table des destinataires de [3.4](003-04-schema-postgresql.md)). Les domaines qui s'écrivent entre eux forment un groupe, qui basculera en une fois ;
   - **ordre des domaines** : du moins actif au plus actif (nombre de mails sur 7 jours). Les domaines externes de la table de [2.2](002-02-domaines-acceptes.md) sont traités comme les autres ;
   - **message du jalon 8** de [1.7](001-07-strategie-de-bascule-et-communication.md), envoyé avant le palier 1 et rappelé avant le palier 2, comme le fixe son calendrier. Il reprend la ligne « 8 » de 1.7 : format d'ID (EC-09), `created_at` (EC-10), mail de plus de 1000 pièces (EC-14), `Received` de Mailpit absent (EC-20), sous-domaine à deux niveaux déclaré (EC-22), mail de plus après une coupure LMTP (EC-30), mail en double pendant la coexistence (EC-21), mail retenu par Postfix compté dans « Mails en attente » (EC-23, clos au palier 3), deux relais sur la page Statut, consigne A1. Texte : point 6 de [8.7](008-07-documentation-du-relais-et-textes.md). Les propriétaires d'une organisation sont prévenus la veille de la bascule de leur domaine ;
   - journal de bascule ouvert (R11), versions figées (R6). Aucun autre changement de production pendant toute la progression : pas de mise à jour de l'API, du relais ni de Postfix (R4).
2. **Paliers** :

   | Palier | Domaines | Go (grille de 1.7, plus) | Observation avant le suivant |
   |---|---|---|---|
   | 0 | `preprod.test.mondomaine.fr` ([8.1](008-01-transport-lmtp-et-file.md)) | — | jusqu'à la recette de préproduction de [8.3](008-03-recette-de-bout-en-bout.md) verte |
   | 1 | `bascule.test.mondomaine.fr`, attribué à l'organisation de test dédiée de R7 (celle du projet `production` de [1.4](001-04-suite-de-contrat-executable.md)) | 8.3 verte ; rapport de parité sans écart inexpliqué ; injection de pannes de [7.10](007-10-tests-et-ci.md) verte ; retour arrière répété en préproduction (R2) | 48 h, avec le sous-ensemble de production de 8.3 |
   | 2 | domaines d'organisation, un par un ou par groupe | domaine précédent stable ; retour arrière répété sur `bascule.test.mondomaine.fr` et chronométré | 48 h pour le premier, 24 h ensuite |
   | 3 | base : `relay_transport = amnesic:unix:private/amnesic-relay/lmtp`, puis retrait des entrées par domaine (la ligne `preprod` reste) | tous les domaines d'organisation basculés et stables | 7 jours (fenêtre R4) avant [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) ; [8.4](008-04-import-depuis-mailpit.md) se fait dans cette fenêtre, au moins 24 h après le palier 3, tant que Mailpit garde les mails |

   **Durée bornée** : au plus 14 jours entre le palier 1 et le palier 3, borne inscrite dans la grille de 1.7. Au-delà, on regroupe les domaines restants, ou l'on revient entièrement en arrière.
3. **Gestes d'un palier** (domaine `D`) :
   - ajouter `D   amnesic:unix:private/amnesic-relay/lmtp` au gabarit `v2/postfix/amnesic/transport`, puis au fichier du serveur. L'entrée est exacte, comme la ligne `preprod` ;
   - lancer `postmap /etc/postfix/amnesic/transport` puis `postfix reload`, et noter l'heure au journal ;
   - sonde : `swaks --to sonde@D --header "Subject: bascule D"`. On attend `postfix/amnesic/lmtp … status=sent (250 2.0.0 <ID> mis en file)` dans le journal, puis le mail dans l'API, avec un ID de 26 caractères et `relay_label` = `elixir-prod`.
   - Au palier 3 : on change `relay_transport`, on fait `postfix reload`, on envoie une sonde vers un sous-domaine non attribué, puis on retire les entrées par domaine et on refait `postfix reload`.
   - **Banc au palier 3** : le banc de [2.9](002-09-ci-de-la-configuration-postfix.md) rend le gabarit tel quel, donc la PR qui change `relay_transport` l'adapte aussi. Les scénarios qui lisaient le mail dans Mailpit (S1, S7, S8, S15, S16) le lisent dans la fausse API ou le spool du relais du banc ; S10a, S10b et S11 cèdent la place à S20, S21 et S25 de [8.1](008-01-transport-lmtp-et-file.md). L'étape `bench/capture --postfix` de [2.7](002-07-corpus-a-travers-postfix.md) s'arrête : `expected/postfix/` est figé. Les conteneurs Mailpit du banc restent pour la capture directe du corpus ([1.5](001-05-corpus-mime-de-reference.md)) jusqu'à [9.4](009-04-retrait-du-code-v1.md).
4. **Coexistence des deux relais** :

   | Relais | `RELAY_LABEL` | Jeton (`API_RELAY_TOKENS`) | Jusqu'à |
   |---|---|---|---|
   | PHP, production | `php-prod` | `php-prod` | arrêt en [8.4](008-04-import-depuis-mailpit.md), révocation en 8.5 |
   | Elixir, production | `elixir-prod` | `elixir-prod` | — |
   | PHP, préproduction | `mailpit-preprod` | `php-preprod` | arrêt en 8.4, révocation en 8.5 |
   | Elixir, préproduction | `elixir-preprod` | `elixir-preprod` | — |

   - **R-DLV-01 ne tient plus globalement** : deux `POST /v1/messages` peuvent arriver en même temps. L'API est idempotente par ID ([4.3](004-03-enregistrement-idempotent.md)), et les deux formes d'ID ne peuvent pas se confondre. C'est un écart interne, pas un écart de contrat.
   - **Mail adressé à deux domaines**, l'un basculé (A), l'autre non (B) :
     - Postfix livre une copie par transport. On obtient donc deux mails dans l'API, l'un avec un ID Mailpit, l'autre avec un ID [D9](001-01-decisions-architecture.md) ;
     - chaque copie ne connaît que les destinataires d'enveloppe de son transport : le Bcc est partiel ;
     - un jeton qui couvre A et B voit le mail deux fois.

     C'est l'écart temporaire EC-21 du registre de [1.3](001-03-specification-du-contrat-v1.md), clos au palier 3 et annoncé. Il est limité par les groupes (point 1) et mesuré exprès (point 5).
5. **Contrôles de parité**, après chaque palier puis chaque jour d'observation, notés au journal :
   - **comptage** : un script de `v2/relay/tools/` relève les ID des lignes `postfix/amnesic/lmtp … status=sent (250 2.0.0 <ID> …)` dans journald. 15 minutes plus tard, chaque ID doit être `delivered` dans le relais (`show <ID>`, [7.8](007-08-refus-archive-et-commandes.md)) et présent dans l'API, sauf suppression par un développeur ou par la rétention, vérifiée au journal de l'API ;
   - **côté Mailpit** : pour les domaines restants, `bin/status.php` reste à 0 en attente, chaque refusé est expliqué au journal, et le nombre de mails `tag:relayed` de la journée correspond aux mails `relay_label = 'php-prod'` de l'API ;
   - **mail à deux domaines, testé exprès** à chaque palier 2 : `To: sonde@A, sonde@B`, Bcc d'enveloppe `cache@A` et `cache@B`. On attend deux mails, chacun avec le seul Bcc de son domaine. Après le palier 3, on attend un seul mail avec les deux Bcc ;
   - **contenu** : le rapport de parité du corpus de [8.3](008-03-recette-de-bout-en-bout.md) fait foi. On le rejoue sur `bascule.test.mondomaine.fr` si une version change (ce qui est interdit pendant la progression) ;
   - **santé** :
     - aucune ligne `status=bounced` hors `relay=none` ;
     - pas de série de `452` ;
     - `failed/` vide ou expliqué ;
     - `transports.amnesic.oldest_pending_s` sous 900 s ;
     - les deux relais « Connecté » sur la page Statut.

   Après chaque palier seulement, le projet `production` de la suite de contrat est joué : un jeton `contrat` neuf est ajouté à `API_RELAY_TOKENS` de l'API de production pour ce passage, puis retiré, chaque fois au créneau de R10 ([4.1](004-01-authentification-du-relais.md), point 8). Hors de ces passages, ce jeton n'existe pas.
6. **Retour arrière d'un domaine** (déclencheurs de [1.7](001-07-strategie-de-bascule-et-communication.md) : mail absent de l'API après 15 min, `status=bounced` hors `relay=none`, écart de parité ou entrée `failed/` inexpliqués, `452` répétés) :
   1. retirer la ligne `D` du fichier, puis `postmap` et `postfix reload`. Au palier 3, remettre `relay_transport = mailpit:[127.0.0.1]:1025` ;
   2. lancer `postqueue -f`. Les mails de `D` encore en file repartent vers Mailpit (nouvelle résolution du transport après `reload` : à vérifier) ;
   3. laisser tourner le relais Elixir jusqu'à `pending = 0` (commande `status` de 7.8 et ping). Ses refusés restent dans `failed/` et se traitent par `retry-failed` ;
   4. seulement ensuite, et si le retour est général, arrêter `amnesic-relay`. Jamais avant `pending = 0`.

   Le geste est répété en préproduction, puis sur `bascule.test.mondomaine.fr`, avec 3 mails en attente dans le spool (API rendue injoignable au relais en préproduction). Sa durée est notée au dossier de go (R2). Après [8.4](008-04-import-depuis-mailpit.md), le relais PHP est relancé depuis le kit de retour.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Un relais, un jeton, une série de pings | Deux relais, deux jetons, deux séries pendant la coexistence ([5.9](005-09-utilisateurs-et-page-statut.md)) | Visible, annoncé (1.7) |
| Un mail à plusieurs destinataires = un seul mail dans l'API | Identique dans une même chaîne ; deux mails si les domaines sont sur deux chaînes | Oui, EC-21, temporaire ; clos au palier 3 |
| Bcc complet (MIME-04) | Complet dans une même chaîne ; partiel entre deux chaînes | EC-21 |
| `pending` = mails de Mailpit sans tag ; un mail retenu par Postfix n'y est pas (EC-23, depuis le jalon 2) | Compté par le relais Elixir pour son transport ([7.9](007-09-ping-de-sante.md)) | EC-23 clos au palier 3 |
| ID Mailpit, `Created` de Mailpit | Pour les domaines basculés : ID de 26 caractères ([D9](001-01-decisions-architecture.md)), `Created` = remise au relais ([D10](001-01-decisions-architecture.md)) | Oui, EC-09 et EC-10 |
| Mails envoyés un par un à l'API (R-DLV-01) | Un par un par relais ; deux relais en parallèle | Interne |
| Retour arrière par la procédure de [2.11](002-11-procedure-de-retour-arriere.md) | Inchangé jusqu'à 8.5, plus le retour par domaine | — |

## Tests

- **Répétition du retour arrière** en préproduction, avec des mails en attente dans le spool : aucun mail perdu, aucun doublon. Puis répétition sur `bascule.test.mondomaine.fr`, chronométrée.
- **Mail à deux domaines** : avant le palier 3 (deux mails, Bcc partiels), puis après (un mail, Bcc complet).
- **Script de comptage** : testé sur un extrait de journal du banc de [2.9](002-09-ci-de-la-configuration-postfix.md) (S18), avec un ID absent volontairement, qui doit être signalé.
- **Page Statut** : deux sections, `php-prod` et `elixir-prod`. Relais Elixir arrêté 2 minutes en préproduction : seule sa section passe à « Déconnecté ».
- **Suite de contrat**, projet `production`, après chaque palier, avec un jeton `contrat` ajouté puis retiré. `sdk/sdk-e2e.test.ts` après les paliers 1 et 3.

## Critères d'acceptation

- [ ] Paliers 1 à 3 faits dans l'ordre, chacun avec son go, son heure et ses contrôles au journal de bascule.
- [ ] Aucun déclencheur de retour arrière pendant les observations, ou chaque retour est fait et expliqué au journal.
- [ ] Retour arrière d'un domaine répété et chronométré avant le palier 2.
- [ ] Après le palier 3 :
  - `transport_maps` ne contient plus que la ligne `preprod` ;
  - Mailpit ne reçoit plus rien (`total` stable 24 h) ;
  - le transport `mailpit` a disparu de `/run/amnesic/postfix-queue.json`.
- [ ] Durée entre les paliers 1 et 3 inférieure à la borne inscrite dans 1.7.
- [ ] EC-21 annoncé, puis EC-21 et EC-23 marqués clos au registre après le palier 3. Le jeton `contrat` est absent de `API_RELAY_TOKENS` hors des passages de la suite.
- [ ] Banc de 2.9 adapté au palier 3 (point 3) et job `v2-postfix` vert.

## Points d'attention

- **Doublons résiduels** ([D9](001-01-decisions-architecture.md)) : `postsuper -r` ou une coupure avant la réponse LMTP renvoie le même brut aux mêmes destinataires, donc le même ID, et l'API répond `duplicate`. En revanche, une coupure entre les réponses à deux destinataires (EC-30) et deux livraisons d'un mail éclaté entre deux transports (EC-21) donnent deux ID.
- **Domaine ajouté pendant la progression** : il passe par `relay_transport`, donc par Mailpit jusqu'au palier 3. La synchronisation de [8.6](008-06-domaines-synchronises.md) ne touche pas au fichier `transport`.
- **Limite de requêtes** ([4.7](004-07-limite-de-requetes.md)) : le jeton d'un relais n'est jamais limité (RATE-10). Deux relais en parallèle ne provoquent donc aucun `429`.
- **Libellé** : un changement de `RELAY_LABEL` coupe la série de la page Statut. L'ancien libellé reste « Déconnecté » jusqu'à la purge à 48 h. On ne renomme rien pendant la progression.
- **Relais PHP après le palier 3** : il reste en marche jusqu'à [8.4](008-04-import-depuis-mailpit.md), faite dans la fenêtre de 7 jours. Il gère encore ses refusés, et c'est lui qui sert un retour arrière immédiat. Ensuite, il reste relançable depuis le kit de retour jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md).
