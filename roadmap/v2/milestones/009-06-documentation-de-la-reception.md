# Étape 9.6 — Documentation de la réception

> **Jalon** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md), [7.11](007-11-installation-et-mise-en-service.md), [7.8](007-08-refus-archive-et-commandes.md), [7.9](007-09-ping-de-sante.md), [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) (8.1 à 8.8), [9.1](009-01-recette-de-bout-en-bout.md) (rapport de parité), [5.10](005-10-documentation-integree.md), [6.6](006-06-documentation-de-l-api-phoenix.md) ; partie 1 relue au go de [9.3](009-03-bascule-de-production.md) et fusionnée à son J0, partie 2 fusionnée au J0 de [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) · **Taille** : M

## Objectif

À la fin du jalon 9, les textes du dépôt et de l'application disent vrai sans Mailpit : le README de `v2/relay` est complet ; celui de `v2/postfix` couvre l'exploitation ; les Parties du tutoriel V1 sont corrigées au minimum ou marquées remplacées ; les textes neutres du Dashboard et de la documentation intégrée sont relus et figés. Un exploitant qui n'a jamais vu la V1 installe, exploite et dépanne la réception avec ces seuls documents. La réécriture complète du tutoriel reste en [10.1](010-01-tutoriel-d-installation-v2.md).

## Existant V1

- **[`relay/README.md`](../../../relay/README.md)** : sections Fichiers, Configuration, Ce qui est envoyé à l'API, Mails trop volumineux, Ping de santé, Limites, Tests. La configuration est dans [`relay.env.example`](../../../relay/relay.env.example).
- **[Partie 7](../../../docs/mailpit/07-relay.md)** (394 lignes) : schéma Mailpit → relais → API ; 9 étapes (outils, code, image, réseau `mailpit`, `relay.env`, Quadlet, webhook, démarrage, test) ; « Au quotidien » (`status.php`, `retry-failed.php`, renvoi par retrait du tag `relayed`) ; « Dépannage relais », environ 30 symptômes ; annexe Debian 12.
- **[Partie 8](../../../docs/mailpit/08-tests-relay-api.md)** (743 lignes) : phases 0 à 6, puis le journal des tests. Elle cite la Partie 7 par l'ancre `#étape-1--installer-les-outils`.
- **Textes V1 qui deviennent faux à la bascule** :

  | Fichier | Passage |
  |---|---|
  | [`docs/mailpit.md`](../../../docs/mailpit.md) l.9 | schéma `port 25 ──► Podman ──► Mailpit` |
  | [`01-podman.md`](../../../docs/mailpit/01-podman.md) | l.26 `disable --now exim4    # ou postfix` ; étape 3 et « Plusieurs domaines » (regex) ; l.103-104 `PublishPort=25:1025` ; étape 6 (règle `ufw route`) |
  | [`02-ovh-dns-zone.md`](../../../docs/mailpit/02-ovh-dns-zone.md) | l.47 (variante : regex) ; l.63 « Dites ensuite à Mailpit d'accepter ces domaines » |
  | [`03-test.md`](../../../docs/mailpit/03-test.md) | `journalctl -u mailpit -f` ; Dépannage l.21 (règle `ufw route`) et l.23 (« recipient rejected » → `MP_SMTP_ALLOWED_RECIPIENTS`) |
  | [`04-tls.md`](../../../docs/mailpit/04-tls.md) | étape 2 (crochet) et étape 4 (TLS de Mailpit) |
  | [`05-maintenance.md`](../../../docs/mailpit/05-maintenance.md) | l.141 `attendu : 0.0.0.0:25 et 127.0.0.1:8025` ; l.147 `ufw status \| grep 1025` ; « Données et sauvegardes » |
  | [`api/README.md`](../../../api/README.md) | l.489 (Dépannage « Aucun mail n'arrive sur le domaine d'une organisation ») ; l.756-763 (« Brancher un domaine ») |

- **Textes neutres du Dashboard** proposés en [4.8](004-08-routes-developpeurs.md) (« Le mail reste dans Mailpit », DEL-04), [5.4](005-04-connexion-inscription-et-mots-de-passe.md), [5.5](005-05-accueil-et-mails.md), [5.6](005-06-organisations-domaines-et-membres.md), [5.7](005-07-equipes-listes-et-abonnements.md), [5.9](005-09-page-statut.md), [5.10](005-10-documentation-integree.md) et [5.11](005-11-utilisateurs-et-bannissements.md). Les aides sur les domaines et `organisations#parametres` demandent encore de faire accepter le domaine par l'administrateur du serveur, et la limite de 50 Mo n'est pas publiée dans la Documentation. La page Statut cite les deux relais.
- **`@example_message_id`** de 5.10 garde la valeur V1 `2qGgGUqCw5N3mAOHzyFGoJ`, celle des exemples de [`api/README.md`](../../../api/README.md).
- **Tutoriel V1** : la version Mailpit et relais PHP se lit à l'étiquette `v2-jalon-6` ; le code V1, à `v1-final` ([10.4](010-04-retrait-du-code-v1.md)).

## Travail à réaliser

1. **`v2/relay/README.md`**, sur le modèle de `relay/README.md` et du README de `v2/api` ([6.6](006-06-documentation-de-l-api-phoenix.md)) :
   - **Schéma** : `Internet ─25─► Postfix ─LMTP (socket)─► relais (file PostgreSQL) ─HTTPS /v1─► API`.
   - **Garanties** : aucun mail perdu après `250` ([D7](001-01-decisions-architecture.md)) ; jamais de rebond ([D8](001-01-decisions-architecture.md)) ; plus ancien d'abord, un mail à la fois ; nouvel essai de 30 s à 1 h, sans limite, et relance de tous les mails en attente au retour de l'API ; copie brute gardée « 7 jours au plus après réception, sauf mail refusé en attente de traitement » ([7.8](007-08-refus-archive-et-commandes.md)) ; ID au format de [D9](001-01-decisions-architecture.md), `Created` selon [D10](001-01-decisions-architecture.md).
   - **Installation** : renvois vers [7.11](007-11-installation-et-mise-en-service.md) (Quadlet, base `amnesic_relay`, réseau, socket) et vers `v2/postfix/README.md` (transport, domaines).
   - **Configuration** : tableau des `RELAY_*` de 7.1, avec une colonne « V1 » :
     - **gardées** : `RELAY_API_URL`, `RELAY_API_TOKEN` (secret Podman), `RELAY_LABEL`, `RELAY_TIMEOUT`, `RELAY_HEARTBEAT_INTERVAL` ;
     - **obsolètes**, avec leur raison : `RELAY_MAILPIT_URL`, `RELAY_MAILPIT_AUTH`, `RELAY_QUERY`, `RELAY_TAG_DONE`, `RELAY_TAG_FAILED`, `RELAY_KEEP_UNREAD`, `RELAY_BATCH_SIZE`, `RELAY_POLL_INTERVAL`, `RELAY_LISTEN`, le récepteur de webhook et `SIGUSR1` ;
     - **nouvelles** : `RELAY_UNIT_NAME`, `RELAY_DATABASE_URL`, `RELAY_DATABASE_OWNER_URL`, `RELAY_LMTP_SOCKET`, `RELAY_LMTP_TCP` et `RELAY_LMTP_PASSWORD` (seulement si E2 a échoué), `RELAY_LMTP_MAX_SIZE`, `RELAY_LMTP_MAX_RECIPIENTS`, `RELAY_QUEUE_MAX_BYTES`, `RELAY_ARCHIVE_MAX_AGE_DAYS`, `RELAY_ARCHIVE_MAX_MESSAGES`, `RELAY_ARCHIVE_MAX_BYTES`, `RELAY_POSTFIX_QUEUE_FILE`, `RELAY_POSTFIX_TRANSPORT`.
   - **Ce qui est envoyé à l'API** : le même JSON qu'en V1 (spécification de [1.3](001-03-specification-du-contrat-v1.md)). Les différences sont dites : ID, `Created`, `Received` (celui de Postfix au lieu de celui de Mailpit : EC-12, EC-20), `MessageID` et `ReturnPath` (EC-34 et EC-35, selon ce que l'utilisateur a tranché), Bcc ([D11](001-01-decisions-architecture.md)), `Tags` et `Username` ([D12](001-01-decisions-architecture.md)), 1000 pièces déclarées au plus, sans la limite de 500 parties de Mailpit (EC-14).
   - **Mails trop volumineux et limites** : un mail de plus de 50 Mo (`message_size_limit = 52428800`, [D29](001-01-decisions-architecture.md), [8.5](008-05-limites-et-protections.md)) est refusé par Postfix pendant la session SMTP, en `552 5.3.4`, comme par Mailpit v1.35.1 (EC-16) : l'expéditeur reçoit l'erreur, rien n'arrive dans l'API. En dessous, une pièce au-delà de `API_MAX_ATTACHMENT_SIZE` est listée `too_large`, et un mail trop gros pour l'API est tronqué ([7.7](007-07-troncature.md)). Autres limites : `smtpd_recipient_limit = 1000` (`452 4.5.3` au-delà), `RELAY_LMTP_MAX_SIZE` et `RELAY_LMTP_MAX_RECIPIENTS` (valeurs relevées en 8.5, point 6).
   - **Ping de santé** : « Mails en attente » = file du relais **plus** file de Postfix du transport ([7.9](007-09-ping-de-sante.md), EC-23) ; pour le relais PHP, c'étaient les mails de Mailpit sans tag. « Refusés » = état `failed`.
   - **Commandes** de [7.8](007-08-refus-archive-et-commandes.md) (`status`, `retry-failed`, `resend`, `show`, `purge`), avec un exemple de sortie chacune, et `AMNESIC_RELAY_INSTANCE=preprod` pour la préproduction.
   - **Journal** : catalogue des lignes du relais (préfixe, niveau, sens) ; correspondance des lignes V1 (R-LOG-01), par exemple `tag « relay-failed » posé dans Mailpit` → état `failed` ; lien avec Postfix : `status=sent (250 2.0.0 <ID> mis en file)`.
   - **« Où est passé mon mail ? »** : `journalctl -u postfix` par destinataire → ID de file → `<ID>` du relais → `amnesic-relay show <ID>` → API.
   - **Dépannage** : droits de la socket, `452` (file pleine), `451` (base indisponible), `401`, `403`, `404`, WARN de la file de Postfix ([8.8](008-08-supervision-de-la-file.md)), alertes d'`amnesic-relay-check` ([7.8](007-08-refus-archive-et-commandes.md)), perte de la base du relais (mesure de [9.1](009-01-recette-de-bout-en-bout.md)).
   - **Restaurer** : rejouer les mails voulus de moins de 7 jours par `amnesic-relay resend`. Le passage de restauration du README de `v2/api` ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) est aligné.
   - **« Pour les habitués de la V1 »** : seule section où restent `status.php`, `retry-failed.php`, le tag `relayed`, l'interface Mailpit et `journalctl -u mailpit-relay`, avec leurs équivalents.
2. **`v2/postfix/README.md` complété** (les jalons 7 et 8 en ont écrit l'installation) : exploitation au quotidien, « Brancher un domaine » de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), commandes de supervision de [8.8](008-08-supervision-de-la-file.md), TLS de [8.4](008-04-tls-et-certbot.md), mises à jour du paquet, retour arrière de [9.2](009-02-procedure-de-retour-arriere.md) avec son contrôle hebdomadaire du certificat, « valable jusqu'à 9.5 ».
3. **Tutoriel V1 et README de l'API, corrections minimales** (partie 1, vraie dès le J0 de 9.3) :
   - `docs/mailpit.md` : schéma de la V2 et encadré qui renvoie à `v2/postfix` et `v2/relay` ;
   - Partie 1 : encadré en tête, « la réception passe par Postfix depuis le jalon 9 » ; titre « Plusieurs domaines » gardé, car `api/README.md` l.761 et `02-ovh-dns-zone.md` l.63 visent `#plusieurs-domaines` ;
   - Partie 2 : l.63 devient « Déclarez ensuite ces domaines dans le Dashboard » (renvoi à « Brancher un domaine ») ;
   - Partie 3 : suivi par `journalctl -u postfix -f` ; dépannage : `550 5.7.1 … Relay access denied`, `552 5.3.4`, `status=deferred` ;
   - Partie 4 : étape 2 décrit le crochet de [8.4](008-04-tls-et-certbot.md) ; étape 4 reçoit un encadré « V1 » ; les contrôles `openssl s_client` restent : c'est Postfix qui répond ;
   - Partie 5 : `ss` attendu `0.0.0.0:25` (Postfix), `127.0.0.1:1025` et `127.0.0.1:8025` ; renvoi aux commandes de 8.8 ;
   - Parties 7 et 8 : encadré en tête, « remplacée », qui renvoie à `v2/relay/README.md` et à la recette de 9.1, et à l'étiquette `v2-jalon-6` pour la version V1. Titres et ancres gardés : [10.1](010-01-tutoriel-d-installation-v2.md) les réécrit ;
   - `relay/README.md` : encadré « Version 1 (PHP, Mailpit) », lien vers `v2/relay/README.md` ;
   - `api/README.md` l.489 et l.756-763 : renvoi à « Brancher un domaine » de `v2/api/README.md`, qui reprend le texte de 8.2 ;
   - `v2/api/README.md`, section « Mails trop volumineux » ([6.6](006-06-documentation-de-l-api-phoenix.md)) : le refus à 50 Mo en `552 5.3.4` en tête, première limite rencontrée, puis la troncature.
4. **Partie 2 de la PR**, vraie dès le J0 de 9.5 : Partie 1, encadré « V1 seulement : Mailpit est retiré » ; Partie 4, crochet `amnesic-cert-deploy.sh` ; Partie 5, encadré « V1 seulement » sur « Mailpit (image du conteneur) » et « Changer le mot de passe de l'interface web », `ss` sans `1025` ni `8025`, « Données et sauvegardes » renvoyée aux fragments de [2.5](002-05-sauvegardes-hors-de-la-maison.md), sans aucun mail ; Partie 6, encadré « la V2 n'utilise plus de webhook » ; `relay/README.md`, « plus en service » ; `v2/postfix/README.md`, retour arrière marqué caduc.
5. **Relecture des textes neutres.** Chaque ligne des tableaux de 4.8 et de 5.4 à 5.11 est confrontée au comportement final. Une décision est écrite par ligne : gardé ou changé.
   - **Inscription et connexion** ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) : l'accroche et le texte SIGNIN-NOADMIN (EC-19) ne citent aucun outil V1.
   - **`wait`** ([5.10](005-10-documentation-integree.md)) : aucun texte ne dit que le serveur vérifie chaque seconde ; ils décrivent le réveil immédiat, avec un repli périodique (EC-13, [D14](001-01-decisions-architecture.md)). Les conseils au client (pas plus d'une vérification par seconde, `pollInterval` de 1000 ms du SDK) restent.
   - **Suppression** : « Une copie brute reste au plus 7 jours sur le serveur de réception » est gardé. L'archive de [7.8](007-08-refus-archive-et-commandes.md) garde le brut au plus 7 jours après réception (purge de 7.8), même après une suppression par l'API, qui n'a aucun droit sur `amnesic_relay` ([2.4](002-04-serveur-postgresql.md)). Un mail visible dans le Dashboard a été accepté par l'API : l'exception des mails refusés ne le concerne pas. La durée vient d'une seule constante.
   - **Origine de `since`** : `created_at` est l'heure de remise au relais (EC-10). Le texte de `api#lister` devient « `created_at` est l'heure d'enregistrement par le serveur de réception : quelques secondes après la réception, plus tard si le relais était arrêté ».
   - **Domaines et 50 Mo** : textes nouveaux, vrais seulement quand Postfix reçoit. Le domaine est accepté dès la connexion SMTP suivante ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), EC-21).

     | Où | Texte à partir du jalon 9 |
     |---|---|
     | Aide de création d'une organisation ([5.6](005-06-organisations-domaines-et-membres.md)) | « Un sous-domaine du domaine de test, ou tout autre domaine : le serveur de réception accepte ses mails dès la création ; il lui faut seulement un enregistrement MX vers le serveur. » |
     | Aide des domaines (5.6) | « Le serveur de réception accepte les mails d'un domaine dès son ajout ici : il lui faut seulement un enregistrement MX vers le serveur. Dès son retrait, ils sont refusés (erreur 550 à l'expéditeur), sauf pour un sous-domaine direct du domaine de test. 20 domaines au plus. » |
     | `organisations#parametres` (5.10) | « Un domaine ajouté dans le Dashboard est accepté par le serveur de réception dès son ajout : il lui faut seulement un enregistrement MX vers le serveur. Dès son retrait, ses mails sont refusés, sauf pour un sous-domaine direct du domaine de test. » |
     | `prise-en-main#principe` (5.10), nouveau paragraphe sans nouvelle ancre | « Un mail de plus de 50 Mo est refusé par le serveur de réception : l'expéditeur reçoit une erreur, aucun mail n'apparaît. » C'est la limite `message_size_limit` de Postfix ([D29](001-01-decisions-architecture.md), [8.5](008-05-limites-et-protections.md), EC-16), la même que dans les README |

     Les confirmations de retrait d'un domaine et de suppression d'une organisation préviennent déjà d'un refus possible en `550` (5.6, EC-26) : gardées.
   - **Page Statut** ([5.9](005-09-page-statut.md)) : aide sous « Mails en attente » : « reçus par le serveur, pas encore enregistrés par l'API (file du relais et file de Postfix) ». La variante PHP (`mailpit-relay<s>`, `bin/status.php`) part dans la partie 2 ; restent `journalctl -u amnesic-relay<s>` et `amnesic-relay status`. Les noms d'unités restent tirés de la configuration.
   - **`@example_message_id`** : un ID au format D9 (`[a-z2-7]`, 26 caractères), calculé par la fonction de [7.3](007-03-file-d-attente-postgresql.md) sur un mail du corpus de [1.5](001-05-corpus-mime-de-reference.md). On n'invente pas la valeur.
   - Un texte du Dashboard qui s'écarte de la proposition du jalon 5 met à jour la ligne EC-26 du registre de [1.3](001-03-specification-du-contrat-v1.md), sous le même numéro. Un texte d'exploitation va au README.
6. **Mise en production des textes** : les textes « Domaines et 50 Mo » du point 5 et le nouvel `@example_message_id` arrivent par une fusion ordinaire, faite après le J0 de 9.3, dans la release déployée à la clôture de [9.4](009-04-observation-et-vidange.md) (même redémarrage que le retrait de la bannière). Jusque-là, les textes d'avant restent vrais : la démarche pour un domaine devient seulement inutile, et la limite n'est pas publiée. La release sans variante PHP de la page Statut est déployée au redémarrage de 9.5 qui révoque `php-prod`.
7. **Contrôles en CI** (job de [6.6](006-06-documentation-de-l-api-phoenix.md), étendu) : liens et ancres de `v2/relay/README.md`, `v2/postfix/README.md`, `docs/` et `relay/README.md` ; catalogue du journal du README comparé au module de journal du relais ; tableau des `RELAY_*` comparé au module de configuration de 7.1 ; `grep -rniw mailpit` sur `v2/relay/README.md` : seule la section « habitués de la V1 » répond ; tests de pages du Dashboard et des 7 chapitres : aucun « Mailpit » rendu.
8. **Lecture à froid** ([R12](001-07-strategie-de-bascule-et-communication.md)) en préproduction. Au moins 7 jours après l'écriture, l'exploitant suit seulement les documents pour : installer le relais de préproduction ; envoyer un mail et le retrouver par « Où est passé mon mail ? » ; relancer un refusé ; déclarer un domaine. Chaque manque est corrigé avant la fusion.
9. **Calendrier** : un brouillon du README, utilisable par A4, est prêt pour la recette de [9.1](009-01-recette-de-bout-en-bout.md) ; la partie 1 est relue au go de 9.3 et fusionnée à son J0 ; la partie 2, au J0 de 9.5.

## Comportements à préserver

| Contrat documentaire V1 | V2 | Écart |
|---|---|---|
| Titres et ancres citées des Parties 1 à 8 | gardés, ou liens corrigés dans la même PR | — |
| `status.php`, `retry-failed.php`, renvoi par tag documentés (R-CLI-01, R-CLI-02, R-TAG-02) | commandes de 7.8, avec leur correspondance V1 | — |
| Lignes de journal `[relay] …` décrites (R-LOG-01) | catalogue vérifié en CI | exploitation (README) |
| « Le mail reste dans Mailpit » (DEL-04) | texte vérifié contre l'archive de 7.8 | EC-26 |
| ID base62 de 22 caractères ; `Created` = réception par Mailpit | EC-09, EC-10 annoncés par [9.3](009-03-bascule-de-production.md) | voulu ([D9](001-01-decisions-architecture.md), [D10](001-01-decisions-architecture.md)) |
| URL et ancres de la documentation intégrée ([5.10](005-10-documentation-integree.md)) | inchangées | — |

## Tests

- **CI** : contrôles du point 7 ; `@example_message_id` vérifie `^[a-z2-7]{26}$` et l'expression V1 des ID ; avec `API_UNIT_NAME=amnesic-api-preprod`, la page Statut cite `amnesic-relay-preprod` ; après la partie 2, sans variante PHP ; « 50 Mo » présent dans `prise-en-main#principe`, les deux aides et `organisations#parametres` rendus avec les textes du point 5, ancres de la Documentation identiques.
- **Préproduction** : lecture à froid du point 8 ; chaque commande copiée depuis les README fonctionne.
- **Communication** : les textes figés ici sont ceux que cite l'annonce de [9.3](009-03-bascule-de-production.md) (« Brancher un domaine », commandes du relais).

## Critères d'acceptation

- [ ] `v2/relay/README.md` complet, liens, catalogue et tableau vérifiés en CI.
- [ ] 50 Mo et `552 5.3.4` publiés dans `v2/relay/README.md` et `v2/api/README.md`.
- [ ] `v2/postfix/README.md` couvre l'exploitation et le retour arrière, puis le marque caduc en 9.5.
- [ ] Parties 1 à 8, `docs/mailpit.md`, `relay/README.md` et `api/README.md` vrais après 9.3, puis après 9.5.
- [ ] Une décision écrite pour chaque texte neutre ; `@example_message_id` au format D9 ; aucun « Mailpit » rendu dans le Dashboard.
- [ ] Lecture à froid faite, manques corrigés.
- [ ] Partie 1 fusionnée au J0 de 9.3, partie 2 au J0 de 9.5, CI verte.

## Points d'attention

- **Ne pas écrire deux fois.** Les Parties ne reçoivent que des corrections et des encadrés : [10.1](010-01-tutoriel-d-installation-v2.md) réécrit le tutoriel d'installation de la V2, et s'appuie sur les README écrits ici.
- **Durée de 7 jours.** Elle dépend de la rétention de l'archive de 7.8. Si elle change, tous les textes changent dans une seule PR.
- **Fusion trop tôt.** Avant le J0 de 9.3, un texte qui dit « la réception passe par Postfix », « accepté dès son ajout » ou « 50 Mo » est faux ; avant celui de 9.5, un texte qui dit « Mailpit est retiré » l'est aussi.
- **50 Mo est une valeur Postfix**, pas une valeur de l'API. Si [D29](001-01-decisions-architecture.md) est amendée en [8.5](008-05-limites-et-protections.md), le texte change aussi. Une recherche de `52428800` et de « 50 Mo » dans le dépôt les relie.
- **Écarts de `snippet`.** Ils viennent du rapport de 9.1. Un écart découvert après la publication prend le numéro libre suivant du registre (EC-38 et au-delà) et il est annoncé par le même canal.
