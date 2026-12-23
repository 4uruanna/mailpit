# Étape 9.3 — Bascule de production

> **Jalon** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) · **Dépend de** : [9.1](009-01-recette-de-bout-en-bout.md), [9.2](009-02-procedure-de-retour-arriere.md) (répétée), [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) clos (R4), [1.7](001-07-strategie-de-bascule-et-communication.md), [2.5 — Sauvegardes hors de la maison](002-05-sauvegardes-hors-de-la-maison.md), [2.7 — Supervision et coupures](002-07-supervision-et-coupures.md), [9.6](009-06-documentation-de-la-reception.md) (PR relue au go, partie 1 fusionnée au J0) · **Taille** : L

## Objectif

En production, Postfix tient le port 25 et livre en LMTP au relais Elixir de production, qui enregistre les mails dans l'API Phoenix avec son jeton et son libellé `elixir-prod`. Mailpit n'écoute plus que sur `127.0.0.1:1025` (et `127.0.0.1:8025`) et ne reçoit plus rien ; le relais PHP finit sa file. La coupure du port 25 dure quelques secondes. Les contrôles du J0 sont verts, dont le projet `production` de la suite de contrat avec le jeton `contrat`. L'observation de 7 jours de [9.4](009-04-observation-et-vidange.md) commence.

## Existant V1

- **Mailpit sur le port 25** : `PublishPort=25:1025` dans `mailpit.container` ([Partie 1, étape 4](../../../docs/mailpit/01-podman.md)). Les domaines acceptés sont réglés par `MP_SMTP_ALLOWED_RECIPIENTS`, tenue à la main.
- **ufw** : la règle routée `10.89.25.0/24 port 1025` de la [Partie 7](../../../docs/mailpit/07-relay.md) a remplacé `10.88.0.0/16 1025/tcp` ([Partie 1, étape 6](../../../docs/mailpit/01-podman.md#étape-6--ouvrir-le-port-25-dans-le-pare-feu)).
- **Relais PHP** vers l'API Phoenix depuis [6.5](006-05-bascule-de-production.md) : jeton `php-prod`, résolution locale de `api.mondomaine.fr`. Page Statut par relais ([5.9](005-09-page-statut.md)).
- **Contrôles V1** : [Partie 1, étape 5](../../../docs/mailpit/01-podman.md) (un `swaks` accepté, un refusé en 5xx) ; [Partie 4, étape 5](../../../docs/mailpit/04-tls.md) (`openssl s_client`) ; [Partie 5](../../../docs/mailpit/05-maintenance.md#vérifier-létat-du-service) (`ss` attendu : `0.0.0.0:25` et `127.0.0.1:8025`) ; [Partie 3](../../../docs/mailpit/03-test.md) (vrai mail Gmail) ; [Partie 8](../../../docs/mailpit/08-tests-relay-api.md), étape 4.5.
- **Suite de contrat en production** : projet `production` (cas `prod-safe`, organisation de test), lancé depuis la machine, jamais depuis la CI ([1.4](001-04-suite-de-contrat-executable.md)) ; [6.5](006-05-bascule-de-production.md) l'a joué dans un conteneur Node jetable sur le réseau `mailpit`.

## Travail à réaliser

1. **J-7, annonce** (modèle « Annonce » de [1.7](001-07-strategie-de-bascule-et-communication.md), publics A1 à A4), avec le contenu de la ligne « 9 » du plan de communication :
   - **ce qui change** : bannière `220` et capacités de Postfix (plus de `DSN`, `VRFY` refusé) ; fin de `DATA` en `250 2.0.0 Ok: queued as <ID de file>` ; limite de 50 Mo par mail publiée, fixée par Postfix : c'est déjà la limite actuelle de Mailpit v1.35.1 ([D29](001-01-decisions-architecture.md)) ; refus hors domaine pendant la session (`550 5.7.1 … Relay access denied`) ; réponses temporaires `451 4.3.0` (base des domaines indisponible) et `452 4.3.1` (disque), 1000 destinataires par transaction au lieu de 100, et toujours `452 4.5.3` au-delà ; champ `label` = `elixir-prod` pour les mails reçus par Postfix ; avis de Postfix (postmaster, non-remise vers un domaine accepté) enregistrés comme mails, « non attribués » pour postmaster ; `Received` de Postfix au lieu des ajouts de Mailpit, `size` changé d'autant ; selon ce que l'utilisateur a tranché en [1.1](001-01-decisions-architecture.md), `message_id` vide si l'expéditeur n'en met pas, `return_path` vide pour un avis `<>`, mail aux en-têtes illisibles accepté ; `Content-Length` et `Resent-Bcc` retirés, en-tête trop long coupé ; ID de 26 caractères ([D9](001-01-decisions-architecture.md)) ; `created_at` = remise au relais ([D10](001-01-decisions-architecture.md)) ; plus de 500 parties : mail enregistré au lieu d'être refusé, avec ses 1000 premières pièces au plus ; domaine déclaré ou retiré dans le Dashboard accepté ou refusé aussitôt, sous-domaine à deux niveaux accepté s'il est déclaré ; un mail retenu par Postfix compte dans « Mails en attente » ; deux relais sur la page Statut pendant la vidange ; plus d'interface Mailpit après [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) ; coupure de quelques secondes du port 25 ; écarts EC-09, EC-10, EC-12, EC-14 à EC-17, EC-20 à EC-23, EC-32 à EC-35 et EC-37 (EC-36 si les tags `+` sont abandonnés) du registre de [1.3](001-03-specification-du-contrat-v1.md), et les écarts de `snippet` et d'en-têtes du rapport de [9.1](009-01-recette-de-bout-en-bout.md) ;
   - **ce qui ne change pas** : MX, IP, nom du certificat, STARTTLS proposé, aucune authentification, routes, formats, motif des ID, `since` et `checkpoint()`, jetons, SDK ;
   - **ce que vous devez faire** : A1, ne pas supposer de longueur d'ID ; A2, lire « Brancher un domaine » mis à jour (plus de demande à l'exploitant) ; A4, lire les commandes du relais de [9.6](009-06-documentation-de-la-reception.md).

   La bannière `API_DASHBOARD_BANNER` ([5.1](005-01-gabarit-design-system-et-securite.md)) est posée le même jour, par un redémarrage de `amnesic-api` au créneau de R10.
2. **Domaines** : la sortie de `regex-mailpit.sh` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) est comparée à la regex de `mailpit.env`, à J-7 puis à J-1. Un domaine accepté par Mailpit mais déclaré par aucune organisation serait refusé en `550` après le J0 (EC-21) : son propriétaire le déclare avant le go.
3. **Créneau** (R10) : heure de plus faible trafic sur les 7 derniers jours, parmi celles où l'exploitant est chez lui, par la requête de [1.7](001-07-strategie-de-bascule-et-communication.md) sur la base `amnesic` (nom de table à vérifier).
4. **J-1, go/no-go** ([1.7](001-07-strategie-de-bascule-et-communication.md)), chaque mesure notée au journal :
   - critères « go » du jalon 9 : jalon 6 clos ; recette de [9.1](009-01-recette-de-bout-en-bout.md) verte ; parité du corpus de [8.7](008-07-corpus-a-travers-postfix.md) et de 9.1 sans écart inexpliqué ; injection de pannes de [7.10](007-10-tests-et-ci.md) verte ; CI de [8.9](008-09-ci-de-la-configuration-postfix.md) verte ; [9.2](009-02-procedure-de-retour-arriere.md) répétée et chronométrée ; jeton et libellé `elixir-prod` distincts ; page Statut par relais en production ; `bin/status.php` à 0/0 ;
   - kit de retour vérifié par le script de [9.2](009-02-procedure-de-retour-arriere.md), sortie jointe au journal ; PR de [9.6](009-06-documentation-de-la-reception.md) (partie 1) relue ;
   - `amnesic-backup` lancé, témoin `last-success` à jour ; répétition de restauration de [2.5](002-05-sauvegardes-hors-de-la-maison.md) rejouée ;
   - paquets du chemin observé retenus jusqu'à la clôture ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md), R6) : `sudo apt-mark hold postgresql postgresql-17 nginx postfix postfix-pgsql` (numéro de version de PostgreSQL à vérifier, comme en [6.5](006-05-bascule-de-production.md)), puis `apt-mark showhold` noté au journal ;
   - jeton `contrat` ajouté par la procédure de [4.1](004-01-authentification-du-relais.md), en un seul redémarrage de `amnesic-api` au créneau de R10 ;
   - exploitant chez lui chaque soir de la fenêtre (R4). Go donné : rappel envoyé aux publics A1 à A4 (créneau, coupure du port 25), canal de signalement cité.
5. **Journal de bascule** (R11), modèle de [1.7](001-07-strategie-de-bascule-et-communication.md) : en-tête (responsable ; versions : commit, `v2-jalon-9-rcN`, empreinte de Mailpit, release de l'API, version du relais, `mail_version` ; mesures du go/no-go et décision ; début et fin de fenêtre), puis le tableau `Étape | Heure | Contrôle | Attendu | Obtenu | Décision`.
6. **J0, bascule**. Chaque ligne est horodatée au journal :
   1. contrôles préalables : `bin/status.php` à 0/0 ; `sudo amnesic-relay status` à 0/0 ; `sudo postqueue -p` vide ; `postconf -n` égal à l'attendu. Le relais Elixir de production, démarré en [9.1](009-01-recette-de-bout-en-bout.md), tourne : `elixir-prod` « Connecté », section `[Install]` en place. S'il a été arrêté, il est démarré ici, avant le point 3 ;
   2. message de début de bascule aux publics A1 à A4 ;
   3. rendu de `values/production.env` avec le service `smtp inet` sur le port 25, qui garde `-o max_use=1` ([8.1](008-01-installation-et-socle-sans-envoi.md)), et sans le service du port `2525`, installé dans `/etc/postfix`, puis `sudo postfix check`. Le gabarit et `expected/` changent dans la même PR, étiquetée ([8.9](008-09-ci-de-la-configuration-postfix.md)) ;
   4. `mailpit.container` : `PublishPort=25:1025` remplacé par `PublishPort=127.0.0.1:1025:1025`, `127.0.0.1:8025` gardé ; `mailpit.env` inchangé (regex et TLS gardés pour un retour arrière) ; `sudo systemctl daemon-reload` ;
   5. `sudo ufw allow 25/tcp comment 'Postfix SMTP'`, ajoutée aussi à `ufw/rules.sh` ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) dans la PR de la bascule. Elle est sans effet tant que Mailpit publie le port 25, car la redirection de Podman passe avant la chaîne `INPUT`. La règle routée vers `10.89.25.0/24` port 1025 reste jusqu'à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md), pour un retour arrière ;
   6. `sudo systemctl restart mailpit && sudo systemctl restart postfix` : début et fin de la coupure notés ;
   7. contrôles :
      - `sudo ss -ltnp | grep -E ':(25|1025|2525|8025) '` : `master` sur `0.0.0.0:25`, Mailpit sur `127.0.0.1:1025` et `127.0.0.1:8025`, rien sur `2525` ;
      - `swaks` local accepté, puis refusé (`550 5.7.1 … Relay access denied`) ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md)) ;
      - journal de Postfix `postfix/amnesic/lmtp … status=sent (250 2.0.0 <ID> mis en file)` ; ligne `enregistré par l'API` du relais ; ID de 26 caractères ; `relay_label` à `elixir-prod` dans l'API ;
      - `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr` : `CN=mail.mondomaine.fr`, `Verify return code: 0 (ok)` ;
      - depuis l'extérieur : `swaks` accepté ; anti-relais (`--to essai@example.org` refusé) ; `EHLO` conforme à [8.5](008-05-limites-et-protections.md) ;
      - vrai mail Gmail (Partie 3) et étape 4.5 de la Partie 8 (pièce PDF `stored`), sur les adresses de l'organisation de test ; test checktls.com ;
      - script de rejeu de [9.1](009-01-recette-de-bout-en-bout.md) sur le port 25 : OK ;
      - projet `production` de la suite, dans un conteneur Node jetable sur le réseau `mailpit`, avec le même `--add-host` qu'en 6.5 (à vérifier) et `--env CONTRACT_RELAY_TOKEN` (nom seul : la valeur vient de l'environnement) ; `sdk-e2e` depuis l'extérieur ;
      - page Statut : `php-prod` et `elixir-prod` « Connecté » ; `bin/status.php` à 0 en attente ;
      - `total` de Mailpit (`curl -s -u admin 'http://127.0.0.1:8025/api/v1/messages?limit=1'`) noté : repère de [9.4](009-04-observation-et-vidange.md), qui vérifie qu'il ne monte plus ;
   8. un contrôle rouge ou un déclencheur de [1.7](001-07-strategie-de-bascule-et-communication.md) : le décideur déclenche [9.2](009-02-procedure-de-retour-arriere.md), sans improvisation ;
   9. tout vert : PR de 9.6 (partie 1) fusionnée ; message de fin du J0, qui annonce le retrait de Mailpit ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) pour la clôture de la fenêtre, au plus tôt à J+7 et si tout va bien (R9).
7. **Après le J0** : la fenêtre d'observation, la vidange et la clôture sont l'objet de [9.4](009-04-observation-et-vidange.md). Le jeton `contrat` et la bannière y sont retirés à la clôture, en un seul redémarrage.

## Comportements à préserver

| Comportement | V1 | Après bascule | Décision |
|---|---|---|---|
| Adresses et domaines acceptés | regex de Mailpit | table `regexp:` et vue `postfix_accepted_domains` ; mêmes domaines, plus les domaines déclarés | à préserver ([D20](001-01-decisions-architecture.md)) ; EC-21, EC-22 |
| MX, IP, nom du certificat, STARTTLS proposé, aucune authentification | oui | inchangés | à préserver |
| Bannière, capacités, limite de taille, code de refus | ceux de Mailpit | ceux de Postfix ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), [8.5](008-05-limites-et-protections.md)) | changement annoncé, EC-16 |
| `headers`, `size` | ajouts de Mailpit (`Received`, `Return-Path`, parfois `Message-ID` et `Bcc`) | `Received` de Postfix | écart assumé, EC-12, EC-20 ; en-tête `Bcc` (EC-20), EC-34 et EC-35 proposés, l'utilisateur tranche |
| ID, `created_at` | Mailpit, 22 caractères ; arrivée dans Mailpit | [D9](001-01-decisions-architecture.md), 26 caractères ; remise au relais | EC-09, EC-10 |
| « Mails en attente » | mails de Mailpit sans tag | file du relais et file de Postfix | EC-23 |
| Champ `label` des mails | `php-prod` (depuis [6.5](006-05-bascule-de-production.md)) | `elixir-prod` | changement annoncé, EC-32 |
| Avis de Postfix | aucun : Mailpit n'en émet pas | mails dans l'API ; ceux de postmaster « non attribués » | changement annoncé, EC-33 |
| Interface Mailpit `127.0.0.1:8025`, rétention 7 jours | oui | en lecture seule jusqu'à 9.5 | à préserver jusqu'au retrait |
| Ajout d'un domaine externe | regex et redémarrage de Mailpit, par l'exploitant | déclaré dans le Dashboard, accepté aussitôt | changement annoncé (A2) |

## Tests

- **Portés** : Parties 3, 4 (étape 5) et 5 (« Vérifier l'état du service »), étape 4.5 de la Partie 8, au J0.
- **Nouveaux** : contrôles du point 6.7, dont le script de rejeu, la suite `production` et checktls.com ; comparaison de `regex-mailpit.sh` (point 2) ; restauration de [2.5](002-05-sauvegardes-hors-de-la-maison.md) rejouée avant le go.

## Critères d'acceptation

- [ ] Critères « go » mesurés et notés au journal avant le J0 ; décision écrite.
- [ ] `ss` montre Postfix sur `0.0.0.0:25`, Mailpit sur `127.0.0.1:1025` et `127.0.0.1:8025`, rien sur `2525`.
- [ ] Coupure du port 25 mesurée, plus courte que celle annoncée.
- [ ] Tests externes anti-relais verts au J0 ; vrai mail Gmail et étape 4.5 arrivés avec un ID de 26 caractères et le libellé `elixir-prod`.
- [ ] Script de rejeu OK, projet `production` vert, `sdk-e2e` vert.
- [ ] Annonce de J-7, rappel de J-1, messages de début et de fin du J0 envoyés, retrait de 9.5 annoncé dans le second ; PR de 9.6 (partie 1) fusionnée.

## Points d'attention

> ⚠️ `MP_SMTP_ALLOWED_RECIPIENTS` reste dans `mailpit.env` : Mailpit ne reçoit plus rien, mais un retour arrière en a besoin. [9.2](009-02-procedure-de-retour-arriere.md) la remplace alors par la sortie de `regex-mailpit.sh`, ou la garde si PostgreSQL ne répond pas.

- **Coupure** : pendant le redémarrage, les expéditeurs reçoivent un refus de connexion et réessaient plus tard, souvent après plusieurs minutes. Un `wait` de CI lancé à ce moment peut expirer : c'est dit dans l'annonce.
- **`PublishPort` sur `127.0.0.1`** : la redirection locale de Podman a été prouvée sur la VM de [9.2](009-02-procedure-de-retour-arriere.md). Ne pas la changer au J0.
- **Box** : inchangée (TCP 25 entrant vers la machine).
- **Domaine non déclaré** : refusé en `550`, l'expéditeur ne réessaie pas. D'où le point 2, à J-7 et à J-1.
- **Préproduction** : dès le J0, le MX mène `preprod.test.mondomaine.fr` à la chaîne de [8.6](008-06-chaine-de-preproduction.md). Le Mailpit de production ne reçoit plus ces mails « non attribués ».
- **Une seule fenêtre à la fois** (R4) : aucune autre bascule pendant les 7 jours.
