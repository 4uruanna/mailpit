# Étape 1.7 — Stratégie de bascule et communication

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) (D1, D2, D3, D18, D23, D27, D28) ; [1.3 — Spécification du contrat V1](001-03-specification-du-contrat-v1.md) (registre des écarts, pour le contrôle de cohérence) · **Taille** : M

## Objectif

Avant toute bascule de production, cette étape fixe trois choses :

- les **règles communes** à toutes les bascules de la V2 (jalons 2, 6 et 8, puis retraits de [6.7](006-07-retrait-d-ovh.md), [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) et [9.4](009-04-retrait-du-code-v1.md)) ;
- la **matrice de compatibilité V1/V2** par jalon ;
- le **plan de communication**.

À la fin, chaque étape de bascule renvoie à ces règles au lieu de les réécrire. Pour chaque état de la production, ce document dit qui tourne, quel retour arrière reste possible et ce que les utilisateurs voient changer.

## Existant V1

- **Aucun précédent de transition.** On déploie à la main : l'API par FTP sur OVH avec migrations SQL dans phpMyAdmin ([`api/README.md`](../../../api/README.md)), le relais par `podman build` puis `systemctl restart mailpit-relay` ([Partie 7](../../../docs/mailpit/07-relay.md)), et Mailpit se met à jour seul (épinglé à partir de [1.5](001-05-corpus-mime-de-reference.md)).
- **Le modèle de procédure est la recette de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md)** : 7 phases, « ne passer à l'étape suivante que si la précédente passe », journal des tests daté.
- **Filet de sécurité actuel : Mailpit garde chaque mail 7 jours** (`MP_MAX_AGE=7d`, 4096 mails au plus). Un mail se renvoie en retirant son tag `relayed` (recette 5.3) ; l'API applique la même rétention.
- **Interfaces publiques à protéger** :
  - le SDK `amnesic-mail-sdk` 0.1.0, publié sur npm, avec un contrat figé : champs, dates `.mmmZ`, codes, clés `error` et `message` ([`sdk/README.md`](../../../sdk/README.md)) ;
  - les routes `/v1` et l'URL publique de l'API ;
  - les jetons `mpt_` ;
  - le comportement SMTP vu des expéditeurs (C-SMTP) : STARTTLS proposé, refus `5xx` hors domaine, aucune authentification.
- **Textes qui supposent Mailpit** : « Reçu par Mailpit », « Il reste dans Mailpit », `since` comparé à l'horloge du serveur Mailpit (DEL-04, SINCE-05), et le README npm qui parle de PHP et MySQL (SDK-22).
- **Aucun canal d'annonce dans l'application** : le serveur n'envoie aucun mail et le Dashboard V1 n'a pas de bannière. Les sessions V1, en fichiers PHP, ne peuvent pas être reprises (inventaire 04, risque 13).

## Travail à réaliser

1. **Écrire les règles communes** ci-dessous. Les étapes [2.10](002-10-recette-sur-port-d-essai.md) à [2.12](002-12-bascule-documentation-et-observation.md), [6.3](006-03-procedure-de-retour-arriere.md) à [6.5](006-05-bascule-de-production.md), [8.2](008-02-bascule-progressive-par-domaine.md), [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) et [9.4](009-04-retrait-du-code-v1.md) y renvoient.
   - **R1 — Préproduction d'abord ([D28](001-01-decisions-architecture.md)).**
     - Tout changement passe d'abord, recette complète comprise, sur la chaîne de `preprod.test.mondomaine.fr`. Cette chaîne a ses propres pièces : Mailpit sur `127.0.0.1:1026`, relais, API et jetons.
     - Le relais PHP de production n'est jamais repointé.
     - Des données de production n'entrent en préproduction que pour répéter la reprise ([6.2](006-02-reprise-des-donnees.md), [6.4](006-04-recette-de-preproduction.md)). Elles sont alors traitées comme des données de production (accès restreint) et effacées après la répétition.
   - **R2 — Retour arrière prêt avant d'en avoir besoin.**
     - La procédure est écrite, répétée et chronométrée en préproduction **avant** la bascule.
     - Ses déclencheurs sont chiffrés (tableau ci-dessous).
     - Une seule personne, nommée dans le journal, décide de la déclencher.
   - **R3 — Go/no-go chiffré.** La bascule ne commence que si tous les critères « go » sont mesurés et notés dans le journal. Elle n'est close que si les critères de sortie le sont aussi.
   - **R4 — Fenêtre d'observation de 7 jours, jamais plus.**
     - Au-delà, Mailpit (7 jours de rétention) ne permet plus de rejouer les mails reçus depuis la bascule.
     - Une seule fenêtre est ouverte à la fois : la bascule suivante attend la clôture de la précédente, dans l'ordre de [D1](001-01-decisions-architecture.md). Ainsi, les paliers de production du jalon 8 attendent la clôture du jalon 6 (fenêtre d'observation close) : une seule brique change à la fois. La préproduction du jalon 8 peut commencer avant.
     - Pendant la fenêtre, aucun autre changement de production n'a lieu, sauf un correctif de sécurité. Un tel correctif est noté dans le journal, et la fenêtre repart de zéro s'il touche le composant observé.
   - **R5 — Petits pas.** Quand Postfix le permet (jalon 8), on bascule par domaine ([8.2](008-02-bascule-progressive-par-domaine.md)) : sous-domaine de préproduction, puis domaine de test dédié, puis domaines d'organisation un par un, puis la base.
   - **R6 — Versions figées.** Mailpit reste épinglé ([D27](001-01-decisions-architecture.md)). On ne déploie que des releases étiquetées : les candidates portent `v2-jalon-N-rcN` (Phoenix en [6.4](006-04-recette-de-preproduction.md), V1 en [6.1](006-01-preparation-de-la-v1.md)), et l'étiquette `v2-jalon-N` est posée sur le commit déployé à la clôture du jalon. Aucune mise à jour automatique pendant une fenêtre.
   - **R7 — Contrat `/v1` gelé ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)).**
     - La suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)) et les tests du SDK 0.1.0 passent contre chaque état de production. Contre la production, la suite n'utilise que son profil non destructif, sur une organisation de test dédiée. Les retraits de [6.7](006-07-retrait-d-ovh.md) et [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), et les déploiements de [9.4](009-04-retrait-du-code-v1.md), se vérifient sans elle, car le jeton `contrat` n'existe plus à ce moment : une sonde `swaks` lue par `wait` (6.7) et le script de rejeu de [8.3](008-03-recette-de-bout-en-bout.md) (8.5, 9.4) en tiennent lieu ; la suite complète tourne en CI sur le commit déployé.
     - Tout écart est inscrit au registre de [1.3](001-03-specification-du-contrat-v1.md) **avant** la bascule où il devient visible, puis annoncé.
   - **R8 — Un jeton par relais ([D23](001-01-decisions-architecture.md)).** Chaque relais a son jeton et son libellé. On les fait tourner sans fenêtre de `401`, et le jeton d'un relais retiré est révoqué.
   - **R9 — Points de non-retour annoncés.** Ce sont le retrait d'OVH ([6.7](006-07-retrait-d-ovh.md)), le retrait de Mailpit ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)) et le retrait du code V1 ([9.4](009-04-retrait-du-code-v1.md)). Chacun est annoncé 7 jours avant et n'a jamais lieu pendant une fenêtre ouverte.
   - **R10 — Créneau mesuré.** On choisit l'heure de plus faible trafic d'après les 7 derniers jours : `SELECT HOUR(created_at), COUNT(*) FROM mailpit_messages GROUP BY 1` (heure UTC), puis la requête équivalente sur PostgreSQL après le jalon 6.
   - **R11 — Journal de bascule.** Le modèle (point 6) est recopié dans l'étape de bascule et rempli au fil de l'eau, comme le journal de la Partie 8. Les écarts constatés vont au registre de [1.3](001-03-specification-du-contrat-v1.md).
2. **Matrice de compatibilité.** Elle décrit l'état de la production à la fin de chaque jalon de bascule. Les jalons 3 à 5 et 7 ne changent que la préproduction.

   | | Aujourd'hui | Après jalon 2 | Après jalon 6 | Après jalon 8 | Après jalon 9 |
   |---|---|---|---|---|---|
   | Port 25 | Mailpit | Postfix | Postfix | Postfix | Postfix |
   | Mailpit | public, épinglé dès 1.5 | `127.0.0.1:1025`, épinglé | idem, filet de rejeu | lecture seule 7 jours, puis retiré (8.5) | absent |
   | Relais | PHP | PHP | PHP, vers Phoenix | Elixir (LMTP, spool) ; PHP jusqu'à la vidange | Elixir |
   | API et Dashboard | PHP, MySQL, OVH | PHP (aide corrigée en 2.12) | Phoenix, PostgreSQL ; OVH en secours 7 jours | Phoenix (textes relus en 8.7) | Phoenix |
   | ID des nouveaux mails | Mailpit, 22 caractères | idem | idem | [D9](001-01-decisions-architecture.md), 26 caractères, par domaine basculé | D9 |
   | `Created` | réception par Mailpit | réception par Mailpit, après Postfix | idem | remise au relais ([D10](001-01-decisions-architecture.md)) | idem |
   | En-tête de libellé ([D18](001-01-decisions-architecture.md)) | `Mailpit-Label` | idem | idem ; Phoenix accepte aussi `Relay-Label` | `Mailpit-Label` | `Relay-Label` |
   | SDK | 0.1.0 | 0.1.0 | 0.1.0 (CI de [4.11](004-11-compatibilite-sdk-et-parite.md)) | 0.1.0 | 0.1.1, doc seulement ([9.3](009-03-sdk-et-utilisateurs.md)) |
   | Préproduction | aucune | Mailpit `:1026` et relais PHP | + API Phoenix de préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)) | + relais Elixir de préproduction | idem |
   | Retour arrière possible | — | Mailpit sur le port 25 | API PHP sur OVH, 7 jours | domaine par domaine vers Mailpit, jusqu'à 8.5 | aucun (code V1 à l'étiquette `v1-final`, tutoriel Mailpit complet à `v2-jalon-6`) |

   **Mailpit reste en service jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)** : la demande « remplacer Mailpit » n'est entièrement satisfaite qu'à ce moment.

   Combinaisons relais × API :
   - **PHP → PHP** : aujourd'hui et jusqu'au jalon 6.
   - **PHP → Phoenix** : du jalon 6 à 8.5, vérifiée par la suite de contrat et [6.4](006-04-recette-de-preproduction.md).
   - **Elixir → Phoenix** : la cible, vérifiée par [8.3](008-03-recette-de-bout-en-bout.md).
   - **Elixir → PHP** : compatible par construction (`Mailpit-Label`, champs facultatifs du ping ignorés), mais **non prévue en production**. Elle exigerait le jalon 8 avant le jalon 6, variante B écartée en [D1](001-01-decisions-architecture.md).
3. **Critères chiffrés et déclencheurs**, avec la commande qui mesure chacun. Les valeurs de sortie sont celles du jalon ; R2 et R3 imposent les autres.

   | Bascule | Go (avant) | Sortie (après 7 jours) | Retour arrière déclenché si |
   |---|---|---|---|
   | Jalon 2 ([2.12](002-12-bascule-documentation-et-observation.md)) | recette [2.10](002-10-recette-sur-port-d-essai.md) verte ; retour arrière [2.11](002-11-procedure-de-retour-arriere.md) chronométré ; CI [2.9](002-09-ci-de-la-configuration-postfix.md) verte ; `bin/status.php` à 0/0 | aucun mail `deferred` de plus d'1 h vers Mailpit ; tests externes anti-relais ouvert et anti-rebond verts ; aucun `status=bounced` hors lignes `relay=none` du courrier local, comptées à part et expliquées une à une ; `bin/status.php` à 0/0 ; rapport de [2.7](002-07-corpus-a-travers-postfix.md) produit | une ligne `status=bounced` hors `relay=none` ; une livraison hors du transport interne ; un test anti-relais rouge ; un mail `deferred` de plus d'1 h sans cause comprise |
   | Jalon 6 ([6.5](006-05-bascule-de-production.md)) | go à J-1, rappel envoyé après le go ; recette [6.4](006-04-recette-de-preproduction.md) verte à travers le vrai proxy ; reprise mesurée en préproduction plus courte que le gel annoncé ; [6.3](006-03-procedure-de-retour-arriere.md) chronométrée ; hachés `$2y$` réels vérifiés ([D17](001-01-decisions-architecture.md)) ; certificat DNS-01 prêt ; TTL de `api` à 300 s depuis J-2 | suite de contrat 100 % verte contre la production à travers le proxy ; tests du SDK verts contre la production ; comptages de reprise identiques ; aucun `5xx` applicatif ni `401` inattendu sur un jeton `mpt_` | pendant le gel, avant le repointage du relais : reprise plus longue que 1,5 × la durée mesurée en 6.4, ou contrôle de Phoenix rouge → abandon, V1 remise en `normal` ; ensuite : un mail relayé absent de l'API ; un jeton `mpt_` antérieur refusé ; suite de contrat rouge ; comptages différents ; un `5xx` applicatif sans cause comprise |
   | Jalon 8, par domaine ([8.2](008-02-bascule-progressive-par-domaine.md)) | jalon 6 clos (R4) ; domaine précédent stable ; parité du corpus à travers Postfix sans écart inexpliqué ; injection de pannes de [7.10](007-10-tests-et-ci.md) verte ; `RELAY_LABEL` et jeton distincts ; page Statut par relais ([5.9](005-09-utilisateurs-et-page-statut.md)) en production | rapport de parité sans écart inexpliqué ; file Postfix vide pour le transport interne ; `failed/` vide ou expliqué ; paliers 1 à 3 en 14 jours au plus (proposé en 8.2 ; au-delà, regroupement des domaines restants ou retour complet) ; Mailpit gardé 7 jours en lecture seule avant 8.5 | un mail accepté par Postfix absent de l'API après 15 minutes ; un `status=bounced` hors `relay=none` ; un écart de parité ou une entrée `failed/` inexpliqués ; des `452` répétés |

   Mesures :
   - `journalctl -u postfix@- --since <début> | grep 'status=bounced' | grep -vc 'relay=none'` (nom de l'unité sur Debian 13 à vérifier) ; les lignes `relay=none` (courrier local du serveur, cron ou `root`, refusé par les transports en `error` de [D8](001-01-decisions-architecture.md)) sont comptées à part et expliquées ([2.8](002-08-supervision-de-la-file.md)) ;
   - âge du plus vieux mail en file, par le minuteur `amnesic-queue-check` de [2.8](002-08-supervision-de-la-file.md) ;
   - `sudo podman exec mailpit-relay php /app/bin/status.php` ;
   - suite de contrat et tests du SDK lancés contre l'URL de production ;
   - journaux de l'API ([3.1](003-01-projet-configuration-et-journal.md)) et du proxy pour les `5xx` et les `401` ;
   - `status` du relais Elixir ([7.8](007-08-refus-archive-et-commandes.md)).
4. **Retours arrière** (procédure, puis ce que le retour coûte) :
   - **Jalon 2** ([2.11](002-11-procedure-de-retour-arriere.md)) : vidage de la file Postfix vers Mailpit, puis Mailpit remis sur le port 25 avec TLS et regex. Rien n'est perdu. Possible jusqu'à 8.5, tant que le crochet Certbot `mailpit-cert-deploy.sh` ([2.4](002-04-tls-et-certbot.md)) copie le certificat pour Mailpit.
   - **Jalon 6** : avant le repointage du relais, un simple abandon ([6.5](006-05-bascule-de-production.md)) ; ensuite [6.3](006-03-procedure-de-retour-arriere.md) : export inverse de la configuration vers MySQL, rejeu depuis Mailpit, DNS remis. Les mails supprimés pendant la fenêtre réapparaissent et tout le monde se reconnecte : c'est annoncé d'avance. Possible jusqu'à la fin de la fenêtre ; [6.7](006-07-retrait-d-ovh.md) est le point de non-retour.
   - **Jalon 8, par domaine** ([8.2](008-02-bascule-progressive-par-domaine.md)) : retrait de l'entrée `transport_maps` et `postfix reload`. Le relais Elixir vide son spool avant d'être arrêté. Possible jusqu'à 8.5.
5. **Plan de communication.**
   - **Publics** :
     - A1 : développeurs qui utilisent le SDK ou les routes `/v1` ;
     - A2 : utilisateurs du Dashboard (super administrateurs, administrateurs d'organisation, managers et membres d'équipe) ;
     - A3 : expéditeurs, c'est-à-dire les applications testées qui envoient vers les domaines de test ;
     - A4 : exploitants.
   - **Canaux** :
     - message direct aux super administrateurs et administrateurs d'organisation (liste tirée de la base), qui relaient à leurs équipes, puisque le serveur n'envoie aucun mail ;
     - documentation intégrée du Dashboard et README, pour l'état durable ;
     - bannière du Dashboard V1 (`service.message`, avec les modes de service `read-only` et `closed` de [6.1](006-01-preparation-de-la-v1.md), affichée dès J-7), puis du Dashboard Phoenix (`API_DASHBOARD_BANNER` de [5.1](005-01-gabarit-design-system-et-securite.md), jalons 6 et 8) ;
     - notes de version jointes à l'étiquette `v2-jalon-N` ;
     - README npm en [9.3](009-03-sdk-et-utilisateurs.md).
   - **Signalement** : un seul canal, désigné dans cette étape, est cité dans chaque message.
   - **Calendrier relatif** : annonce à J-7, rappel à J-1 une fois le go donné, messages de début et de fin à J0, bilan à la clôture de la fenêtre. Au jalon 8 ([8.2](008-02-bascule-progressive-par-domaine.md)), annonce avant le palier 1, rappel avant le palier 2, et chaque organisation prévenue la veille de la bascule de son domaine. Chaque point de non-retour est annoncé à J-7.
   - **Registre des écarts** : chaque ligne du registre de [1.3](001-03-specification-du-contrat-v1.md) porte le jalon où l'écart devient visible, et l'annonce de ce jalon la reprend.

   | Jalon | Ce qui change (visible) | Inchangé | À faire |
   |---|---|---|---|
   | 2 | Bannière `220` et capacités EHLO de Postfix (plus de `DSN`, `VRFY` refusé) ; réponse de fin de `DATA` au format de Postfix (`250 2.0.0 Ok: queued as <ID de file>`) ; limite de 50 Mo ([D29](001-01-decisions-architecture.md)) ; refus hors domaine pendant la session (`550 5.7.1 … Relay access denied`, [2.2](002-02-domaines-acceptes.md)) ; un `Received` de plus dans `headers` et une `size` un peu plus grande ; `Content-Length` et `Resent-Bcc` retirés, en-tête trop long coupé ; un mail retenu dans la file de Postfix n'apparaît ni dans « Mails en attente » de la page Statut (`pending`) ni dans `bin/status.php`, jusqu'au jalon 8 (EC-12, EC-15, EC-16, EC-17, EC-23) ; coupure de quelques secondes du port 25 (les expéditeurs réessaient) ; domaine externe d'organisation ajouté par l'exploitant dans la table de Postfix ([D20](001-01-decisions-architecture.md)) | MX, IP, nom du certificat, STARTTLS proposé, aucune authentification, API, Dashboard, SDK, jetons | A2 : lire l'aide « Brancher un domaine » mise à jour |
   | 6 | Gel annoncé avec sa durée mesurée : Dashboard en lecture seule, routes en `503` + `Retry-After` (le SDK relance), mails gardés par Mailpit puis relayés (retard, sans perte) ; reconnexion obligatoire (mots de passe gardés), nouveau cookie et nouveau champ CSRF pour les clients scriptés du Dashboard ; nouvelle IP et nouveau certificat de l'API ; adresses exactes comparées sans confondre les accents (`cafe` ≠ `café`, [D6](001-01-decisions-architecture.md)) ; `OPTIONS` → `405` ([D25](001-01-decisions-architecture.md)) ; `wait` répond dès l'arrivée du mail ([D14](001-01-decisions-architecture.md)) ; noms d'organisations, d'équipes et de listes comparés et triés sous ICU (paires relevées par E6 publiées) ; textes sans « Mailpit » ([D18](001-01-decisions-architecture.md)), bouton « Lever le bannissement » et bannière du Dashboard ; page Statut par relais ; limites (20 domaines, préfixes, 255 adresses, jetons) tenues même sous requêtes simultanées ; détails de rendu (ordre des conflits, pages `5xx`, version des assets, noms de jeton) ; pour A4, commandes de release et journald au lieu de `bin/*.php` et `var/log/api.log`, release qui refuse de démarrer sur une configuration invalide ; mails jamais sauvegardés ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) : la perte du serveur perd les mails en cours (EC-01 à EC-08, EC-11, EC-13, EC-18, EC-19, EC-24 à EC-29) | URL, `base_path`, routes, JSON, codes, jetons `mpt_`, SDK 0.1.0 | A1 : mettre à jour les listes d'autorisation par IP, ne pas lancer de tests de bout en bout pendant le gel ; A2 : se reconnecter, vérifier les listes qui contiennent des adresses accentuées |
   | 8 | Pour les domaines basculés, ID de 26 caractères minuscules ([D9](001-01-decisions-architecture.md)) ; `created_at` = remise au relais ([D10](001-01-decisions-architecture.md)) ; écarts de `snippet` ou d'en-têtes publiés avec le rapport de parité ([8.3](008-03-recette-de-bout-en-bout.md)) ; un mail de plus de 1000 pièces enregistré avec ses 1000 premières pièces au lieu d'être refusé ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ; pendant la coexistence, un mail adressé à deux domaines peut apparaître deux fois et la page Statut montre deux relais ; après une coupure entre Postfix et le relais, un destinataire peut rarement recevoir un mail de plus, avec un autre ID ; un mail retenu par Postfix compte dans « Mails en attente » ; `Received` de Mailpit absent de `headers`, `size` plus petit d'autant ; sous-domaine à deux niveaux accepté s'il est déclaré par une organisation ([8.6](008-06-domaines-synchronises.md)) ; après 8.5, plus d'interface Mailpit, et une copie brute reste au plus 7 jours sur le serveur de réception (EC-09, EC-10, EC-14, EC-20, EC-22, EC-30 ; EC-21 pendant la coexistence ; EC-23 clos) | routes, formats, motif des ID, `since` et `checkpoint()`, SDK | A1 : ne pas supposer de longueur d'ID |
   | 9 | SDK 0.1.1 (README, description et mots-clés, aucun code) ; README à la racine avec les ancres citées par la 0.1.0 ; `Relay-Label` ; étiquette `v2.0.0` ; bilan des écarts ([9.5](009-05-bilan-et-suites.md)) | tout le contrat | rien (mise à jour du SDK facultative) |
6. **Modèles.**
   - **Annonce** : « Ce qui change », « Ce qui ne change pas », « Ce que vous devez faire », « Quand et combien de temps », « Si quelque chose ne va pas » (canal de signalement).
   - **Journal de bascule** :
     - en-tête : jalon, responsable, versions déployées (commit, étiquette, empreinte de Mailpit, release), mesures du go/no-go et décision, début et fin de fenêtre ;
     - tableau : Étape | Heure | Contrôle | Attendu | Obtenu | Décision ;
     - à la fin : écarts constatés (renvoyés au registre) et retours arrière déclenchés.

## Comportements à préserver

| Contrat V1 | Pendant et après la transition |
|---|---|
| Aucun mail perdu une fois accepté | règle de chaque bascule : vidage de file avant tout arrêt ; Mailpit filet de rejeu jusqu'à 8.5 |
| URL de l'API, `base_path`, routes `/v1`, JSON, codes, textes d'erreur | identiques (D2, D3) ; écarts seulement au registre de [1.3](001-03-specification-du-contrat-v1.md), annoncés |
| Jetons `mpt_` et mots de passe valides | conservés par la reprise ([6.2](006-02-reprise-des-donnees.md), [D17](001-01-decisions-architecture.md)) |
| MX, enregistrement A `mail`, comportement SMTP (C-SMTP) | inchangés ; les seuls changements visibles sont ceux du tableau du jalon 2 |
| Copie de 7 jours permettant le renvoi | Mailpit jusqu'à 8.5, puis l'archive du spool ([7.8](007-08-refus-archive-et-commandes.md)) |
| Sessions du Dashboard | **non conservées** au jalon 6 (écart voulu, annoncé, EC-24) |

## Tests

- **Répétitions en préproduction** : chaque retour arrière est joué et chronométré avant sa bascule (R2) ; la durée est notée dans le journal.
- **Exercice sur table** de la bascule du jalon 2 avant [2.10](002-10-recette-sur-port-d-essai.md) : déroulé du journal, déclencheurs et messages.
- **Contrôle de cohérence** à la relecture de cette étape : chaque ligne du registre de [1.3](001-03-specification-du-contrat-v1.md) a un jalon de visibilité et figure dans le tableau de communication.

## Critères d'acceptation

- [ ] Règles R1 à R11 écrites et citées par toutes les étapes de bascule et de retrait.
- [ ] Matrice validée en revue ; elle montre Mailpit en service jusqu'à 8.5.
- [ ] Pour chaque bascule, critères « go », critères de sortie et déclencheurs chiffrés, chacun avec sa commande de mesure.
- [ ] Plan de communication complet (publics, canaux, calendrier relatif, contenu par jalon) ; canal de signalement désigné.
- [ ] Modèles d'annonce et de journal prêts ; tous les écarts du registre associés à une annonce.

## Points d'attention

- Le Dashboard V1 n'a pas de bannière avant [6.1](006-01-preparation-de-la-v1.md) : l'annonce du jalon 2 ne passe que par le message direct et la documentation.
- Une sonde de bout en bout pendant les fenêtres serait utile : un mail envoyé depuis l'extérieur, puis lu par le SDK, à intervalle fixe. Il reste à choisir d'où l'envoyer, car le port 25 sortant est souvent bloqué chez les hébergeurs et les runners de CI (à vérifier).
- Le TTL par défaut de la zone OVH est de 3600 s : sans la baisse à J-2, une partie des clients reste sur l'ancienne API pendant le gel ([6.5](006-05-bascule-de-production.md)).
- Le profil « production » de la suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)) est non destructif et confiné à une organisation de test. Contre Phoenix, il utilise le jeton dédié `contrat`, présent dans `API_RELAY_TOKENS` de l'instance visée le temps de chaque recette qui joue ce profil (préproduction en [6.4](006-04-recette-de-preproduction.md) ; production en [6.5](006-05-bascule-de-production.md), puis après chaque palier de [8.2](008-02-bascule-progressive-par-domaine.md)), jamais celui du relais de production.
- Les offsets J-7 et J-1 supposent que les administrateurs d'organisation relaient l'information. Le bilan de chaque fenêtre dit si des utilisateurs ont été surpris, et le plan est ajusté en conséquence.
