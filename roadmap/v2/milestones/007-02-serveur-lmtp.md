# Étape 7.2 — Serveur LMTP

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md) ; [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) (E1, E2) · **Taille** : M

## Objectif

Le relais reçoit les mails de Postfix en LMTP (RFC 2033) sur une socket Unix réservée à Postfix ([D21](001-01-decisions-architecture.md)). Il confie chaque mail à la file en PostgreSQL ([7.3](007-03-file-d-attente-postgresql.md)), puis répond à tous les destinataires par le même code. Après acceptation par Postfix, aucune réponse de la session n'est un `5xx`, quelle que soit l'étape, même si la base est indisponible ou pleine ([D8](001-01-decisions-architecture.md)). Pour le vérifier : `swaks --protocol LMTP --socket …` avec deux destinataires reçoit deux fois `250 2.0.0 <ID> mis en file`, et le test de propriété « aucune suite de commandes ne produit de `5xx` » passe.

## Existant V1

Il n'y a ni LMTP ni Postfix en V1 :
- Mailpit reçoit directement en SMTP sur le port 25, derrière la box (C-SMTP) ;
- il range un mail par transaction, quel que soit le nombre de destinataires, et ne rebondit jamais (C-SMTP) ;
- aucune limite n'est configurée, mais Mailpit a les siennes par défaut : 100 destinataires (`MP_SMTP_MAX_RECIPIENTS`), et 50 Mio par mail en v1.35.1 (relevées en [1.5](001-05-corpus-mime-de-reference.md)). En V2, Postfix limite à `smtpd_recipient_limit = 1000` destinataires et `message_size_limit = 52428800` octets ([8.5](008-05-limites-et-protections.md)), et la limite de destinataires du transport garde une transaction entière ([8.3](008-03-transport-lmtp-et-file.md)).

Côté relais PHP, le seul point d'entrée est `POST /hook` ([`Receiver.php`](../../../relay/src/Receiver.php), [`public/index.php`](../../../relay/public/index.php)). C'est un signal sans contenu, non authentifié mais inoffensif, et non exposé (R-RCV-01, R-SEC-07). Le relais V2 reçoit au contraire le contenu complet : son entrée doit être fermée à tout autre processus que Postfix.

L'arrêt du relais PHP peut tomber au milieu d'un envoi sans perte ; au pire, un doublon que l'API ignore (R-PROC-07). En LMTP, la même garantie s'obtient en ne répondant `250` qu'après la transaction validée de [7.3](007-03-file-d-attente-postgresql.md).

## Travail à réaliser

1. **Choix de l'implémentation**, selon E1 :
   - `gen_smtp` en mode LMTP (`protocol: :lmtp`, à vérifier), avec un module de rappel `AmnesicRelay.Lmtp.Session` ;
   - ou une implémentation minimale : `AmnesicRelay.Lmtp.Listener` sur `:gen_tcp.listen(0, ifaddr: {:local, chemin})` (à vérifier), puis un processus `:gen_statem` par connexion, `AmnesicRelay.Lmtp.Session`, qui gère `LHLO`, `MAIL`, `RCPT`, `DATA`, `RSET`, `NOOP`, `QUIT` et `XFORWARD`.

   `gen_smtp` est retenu seulement s'il rend le corps par morceaux, sans le recopier en un seul binaire, et sans découpe par ligne (à vérifier). Sinon, l'implémentation propre est retenue ; elle est estimée ici, avant d'écrire le reste. Le choix est consigné dans 001-01 (D7).
2. **Socket** :
   - au démarrage, si `RELAY_LMTP_SOCKET` existe et qu'une connexion y répond, le relais s'arrête (`un autre relais utilise déjà cette base : arrêt`, [7.1](007-01-application-configuration-et-deploiement.md)). Si elle ne répond pas, le fichier périmé est supprimé ;
   - la socket est créée en 0660 et son groupe passe à `postfix` par `File.chgrp/2`. Le relais est membre de ce groupe par `GroupAdd=`, ce qui suffit sans capacité (à vérifier, E2) ;
   - le dossier `/var/spool/postfix/private/amnesic-relay/` (`amnesic-relay-preprod/` pour la préproduction) est créé sur l'hôte : propriétaire l'UID fixe de l'image, groupe `postfix`, mode `2750`. Le bit setgid sert de filet si `File.chgrp/2` échoue. Le dossier est monté seul dans le conteneur, jamais tout `private/` ;
   - quand la socket écoute, le relais écrit la ligne de démarrage composée en [7.1](007-01-application-configuration-et-deploiement.md), avec les compteurs de la file ;
   - on ne monte pas le fichier de la socket lui-même : il est recréé à chaque démarrage, et un montage de fichier ne suivrait pas le nouveau (à vérifier) ;
   - transport côté Postfix, posé en [8.3](008-03-transport-lmtp-et-file.md) : `amnesic:unix:private/amnesic-relay/lmtp` (`amnesic_preprod:unix:private/amnesic-relay-preprod/lmtp`), chemin relatif au dossier de file, valable avec ou sans chroot (à vérifier, E2).
3. **Repli TCP**, seulement si E2 échoue ; si E2 réussit, ce point est retiré ([D21](001-01-decisions-architecture.md)) :
   - `RELAY_LMTP_TCP` est l'adresse d'écoute dans le conteneur (`0.0.0.0:2424`) ; le Quadlet ne publie que `PublishPort=127.0.0.1:2424:2424` ;
   - le relais annonce `AUTH PLAIN` et exige `RELAY_LMTP_PASSWORD` avant `MAIL` ;
   - côté Postfix, pour ce repli seulement ([8.3](008-03-transport-lmtp-et-file.md)) : `lmtp_sasl_auth_enable = yes`, `lmtp_sasl_password_maps`, `lmtp_sasl_mechanism_filter = plain` et `lmtp_sasl_security_options = noanonymous`. Le client SASL et le module PLAIN doivent être installés côté Postfix (paquet Debian à vérifier) ;
   - sans authentification ou avec un mauvais mot de passe : `421 4.3.0` et fermeture après 1 s, ERROR journalisé. On ne répond ni `530` ni `535`, qui sont des `5xx`.
4. **Accueil et `LHLO`** : `220 amnesic-relay LMTP`, puis la réponse à `LHLO` :

   ```
   250-amnesic-relay
   250-8BITMIME
   250-SMTPUTF8
   250-PIPELINING
   250-ENHANCEDSTATUSCODES
   250 XFORWARD NAME ADDR PROTO HELO IDENT SOURCE
   ```

   Ni `SIZE`, ni `CHUNKING`, ni `DSN` ([D8](001-01-decisions-architecture.md)). Attributs de `XFORWARD` à vérifier dans la documentation de Postfix. Postfix n'envoie `XFORWARD` que si `lmtp_send_xforward_command = yes` : [8.3](008-03-transport-lmtp-et-file.md) le pose sur les deux services, `amnesic` et `amnesic_preprod`. Les valeurs reçues (IP cliente d'origine, ID de file `IDENT`) vont dans l'enveloppe de [7.3](007-03-file-d-attente-postgresql.md). Le relais tolère leur absence (client de test, banc minimal de [7.10](007-10-tests-et-ci.md)).
5. **Transaction** :
   - `MAIL FROM:<…>` accepte les paramètres `BODY=7BIT|8BITMIME` et `SMTPUTF8`, et en ignore tout autre avec un WARN. `MAIL FROM:<>` (avis de non-remise) est accepté ;
   - `RCPT TO:<…>` accepte toute adresse, UTF-8 compris. Le tri des domaines est le travail de Postfix ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) ;
   - au premier `RCPT`, la session interroge `AmnesicRelay.Queue.accepting?/0` ([7.3](007-03-file-d-attente-postgresql.md)). La réponse vaut pour toute la transaction : `250 2.1.5`, `452 4.3.1 file du relais pleine`, ou `451 4.3.0 base du relais indisponible` pour chaque destinataire ;
   - au-delà de `RELAY_LMTP_MAX_RECIPIENTS`, `451 4.3.0 trop de destinataires`. Cela n'arrive pas si la limite du transport respecte [8.3](008-03-transport-lmtp-et-file.md) ;
   - plusieurs transactions peuvent se suivre sur une connexion (`RSET`, cache de connexions de Postfix, à vérifier).
6. **`DATA`** :
   - corps lu en mode brut, sans découpe par ligne. Un petit automate reconnaît `CRLF.CRLF` et retire le point de bourrage en tête de ligne, même à cheval sur deux paquets. Les octets sont gardés tels quels (CRLF, 8 bits, longues lignes) ; c'est le « brut » de [D9](001-01-decisions-architecture.md), `Received` de Postfix compris ;
   - le corps est gardé en mémoire comme une liste des morceaux reçus, sans copie en un seul binaire avant l'insertion en base (point 8) ; sa taille et son SHA-256 sont calculés au fil de l'eau. Rien n'est écrit sur disque ;
   - au-delà de `RELAY_LMTP_MAX_SIZE`, la lecture continue jusqu'à la fin sans rien garder. Chaque destinataire reçoit alors `451 4.3.0 message trop gros pour le relais`, et un ERROR est journalisé ;
   - `DATA` sans destinataire accepté (possible avec `PIPELINING`) reprend le code donné aux `RCPT` (`452 4.3.1` ou `451 4.3.0`), et non `554` ;
   - à la fin, `AmnesicRelay.Queue.commit/2` reçoit le corps et l'enveloppe (`MAIL FROM`, `RCPT TO` dans l'ordre, `XFORWARD`). La session attend sa réponse, la répète pour chaque destinataire accepté, puis lâche le corps :

     | Résultat de la file | Réponse à chaque destinataire |
     |---|---|
     | `{:ok, id, :nouveau}` ou `{:ok, id, :doublon}` | `250 2.0.0 <ID> mis en file` |
     | `{:error, :plein}` (plafond `RELAY_QUEUE_MAX_BYTES`) | `452 4.3.1 file du relais pleine` |
     | `{:error, :disque}` (PostgreSQL sans place) | `452 4.3.1 espace disque insuffisant` |
     | `{:error, :indisponible}` (base injoignable, verrou d'instance non tenu) | `451 4.3.0 base du relais indisponible` |
     | toute autre erreur, plantage ou délai de garde dépassé | `451 4.3.0 erreur interne du relais` |

7. **Jamais de `5xx`** : commande inconnue, `EHLO` ou `HELO`, commande hors séquence, adresse illisible, ligne trop longue reçoivent `451 4.3.0 <raison>`. Si la session ne peut pas continuer, c'est `421 4.3.0 <raison>` puis la fermeture. Chaque cas est journalisé en ERROR, car seul Postfix parle à cette socket. C'est un écart volontaire aux usages SMTP ; un mail ainsi bloqué reste dans la file de Postfix et se voit dans [8.8](008-08-supervision-de-la-file.md).
8. **Délais et sessions**, compatibles avec le client LMTP de Postfix (`lmtp_data_done_timeout` à 600 s par défaut, les autres à 300 s ou moins, à vérifier) :
   - 300 s d'inactivité entre deux commandes, puis fermeture sans réponse ; 180 s sans octet pendant `DATA`, puis fermeture ;
   - délai de garde de 300 s sur `commit/2`, puis `451 4.3.0`. Si la transaction aboutit quand même, la livraison suivante est reconnue comme doublon ([7.3](007-03-file-d-attente-postgresql.md)) ;
   - au plus 8 sessions simultanées (constante) : chaque corps reste en mémoire jusqu'à sa validation, soit au pire 8 × `RELAY_LMTP_MAX_SIZE` (environ 430 Mo). S'y ajoute la copie en un seul binaire que Postgrex demande à l'insertion, une à la fois ([7.3](007-03-file-d-attente-postgresql.md), point 3) : environ 485 Mo au total, sous le seuil de 1 Gio de la BEAM (à confirmer par E3). Au-delà, `421 4.3.2 trop de connexions`. Les limites de concurrence de [8.3](008-03-transport-lmtp-et-file.md) (`amnesic_destination_concurrency_limit = 4`, `amnesic_preprod_destination_concurrency_limit = 2`) doivent rester en dessous de ces 8 sessions.
9. **Arrêt propre** (`AmnesicRelay.Lmtp` est arrêté en premier, [7.1](007-01-application-configuration-et-deploiement.md)) :
   - l'écoute est fermée et le fichier de la socket supprimé ; Postfix reporte les nouveaux mails ;
   - une session entre deux commandes reçoit `421 4.3.2 arret du relais, nouvel essai plus tard` ;
   - un `DATA` qui se termine dans les 30 s est traité normalement, sinon la connexion est coupée sans réponse : Postfix relivre ;
   - un `commit/2` commencé va toujours jusqu'à sa réponse.
10. **Traçabilité** : Postfix journalise `status=sent (250 2.0.0 <ID> mis en file)`, ce qui relie l'ID de file de Postfix à l'ID du relais. Le relais écrit `INFO mail <ID> mis en file (<n> destinataire(s), <taille> octets, file Postfix <IDENT>)`, sans la dernière parenthèse si `XFORWARD` est absent, ou `INFO mail <ID> déjà dans la file : rien à écrire` pour un doublon.

## Comportements à préserver

| V1 | V2 | |
|---|---|---|
| Mailpit ne rebondit jamais (C-SMTP) | aucune réponse `5xx` dans la session, même base indisponible ou pleine ([D8](001-01-decisions-architecture.md)) | préservé |
| Toute partie locale d'un domaine accepté est reçue | toute adresse est acceptée ; le tri reste dans Postfix | préservé |
| Un mail par transaction, quel que soit le nombre de destinataires | même réponse et même ID pour tous les destinataires | préservé |
| Arrêt à tout moment sans perte, au pire un doublon (R-PROC-07) | `250` seulement après le `COMMIT` ; coupure avant la réponse, puis relivraison | préservé |
| Point d'entrée non exposé (R-SEC-07) | socket Unix 0660, groupe `postfix` ; si E2 échoue, TCP sur `127.0.0.1` avec secret | adapté : l'entrée porte du contenu |
| Aucune limite de taille configurée (C-SMTP) ; 50 Mio par défaut dans Mailpit v1.35.1 | `message_size_limit` de Postfix, 50 Mo aussi ([8.5](008-05-limites-et-protections.md), [D29](001-01-decisions-architecture.md)) ; `RELAY_LMTP_MAX_SIZE` au-dessus, aucun `SIZE` annoncé | même limite, portée par Postfix (EC-16) |

## Tests

- **Outillage créé ici** dans `v2/relay/test/support/` :
  - le client LMTP de test `AmnesicRelay.Test.LmtpClient` (pipelining, plusieurs `RCPT`, lecture réponse par réponse, coupure à un point donné), repris par [7.10](007-10-tests-et-ci.md) ;
  - une file de test qui implémente `accepting?/0` et `commit/2`, et sait simuler un doublon, une file pleine, une base indisponible ou une erreur. La vraie file n'arrive qu'en [7.3](007-03-file-d-attente-postgresql.md) : les tests de cette étape ne l'attendent pas, et ils sont rejoués avec elle une fois 7.3 livrée.
- **Portés de E1** ([1.2](001-02-essais-de-faisabilite.md)), en ExUnit, avec `AmnesicRelay.Test.LmtpClient` sur une socket créée dans `tmp_dir` :
  - réponse à `LHLO` exacte ;
  - deux destinataires, deux réponses identiques `250 2.0.0 <ID> mis en file` ;
  - les mêmes commandes envoyées en un seul paquet (`PIPELINING`) ;
  - `..` dé-bourré, y compris coupé entre deux paquets ;
  - corps 8 bits et adresse UTF-8 acceptés ;
  - erreur forcée de la file, puis `451 4.3.0` pour tous ;
  - mail de 50 Mo (étiquette `:lent`).
- **Nouveaux** :
  - test de propriété (StreamData) : des suites aléatoires de commandes, de paramètres et de coupures ne produisent jamais de code `5xx` ;
  - file pleine : `452 4.3.1` à chaque `RCPT` et à `DATA` ; base indisponible : `451 4.3.0` ; PostgreSQL sans place à la validation : `452 4.3.1` ;
  - message trop gros : `451 4.3.0` après la fin des données, corps lâché ;
  - `XFORWARD` rangé dans l'enveloppe ; doublon : `250` sans écriture ;
  - coupure après la première de deux réponses `250`, puis relivraison au seul second destinataire : `250` avec le même ID, un seul mail dans la file (rejoué de bout en bout en [7.10](007-10-tests-et-ci.md)) ;
  - neuvième session : `421 4.3.2` ;
  - ligne de démarrage écrite quand la socket écoute ;
  - socket périmée supprimée, second relais refusé, droits 0660 et groupe ;
  - arrêt : session inactive, puis `421 4.3.2` ; `DATA` en cours, puis fin normale ou coupure ;
  - repli TCP, seulement si E2 échoue : sans `AUTH` ou avec un mauvais secret, `421` et jamais `535`.
- **Manuel** sur la machine, contre l'instance de préproduction : [7.11](007-11-installation-et-mise-en-service.md).
- **Bout en bout avec Postfix**, journal `status=sent (250 2.0.0 <ID> …)`, et « relais forcé en erreur, zéro rebond » : [7.10](007-10-tests-et-ci.md).

## Critères d'acceptation

- [ ] Implémentation choisie et consignée dans 001-01, avec le résultat de E1.
- [ ] Les cas portés de E1 passent en CI (`v2-relay`) ; le cas de 50 Mo passe en `:lent`.
- [ ] Le test de propriété « jamais de `5xx` » tourne en CI avec au moins 1000 suites générées.
- [ ] Mémoire mesurée avec E3 : 8 mails de 50 Mo reçus en même temps restent sous 1 Gio pour la BEAM, copie de l'insertion comprise, et aucun corps ne reste en mémoire après sa réponse.
- [ ] Socket créée en 0660, groupe `postfix`, dans le dossier monté ; aucun port publié, sauf repli TCP si E2 échoue.
- [ ] `SIGTERM` pendant une session inactive donne `421 4.3.2`, sans mail perdu ni accepté deux fois.

## Points d'attention

- Les textes des réponses SMTP restent en ASCII, sans accents (`arret`) : c'est l'usage du protocole, et Postfix recopie ces textes dans son journal (traitement des octets non ASCII à vérifier).
- `PIPELINING` impose de répondre dans l'ordre, même après un refus. Le `DATA` sans destinataire valide est le piège classique (point 6).
- Si Postfix éclate une transaction (limite de destinataires trop basse), les ID diffèrent et l'API reçoit deux mails. C'est un doublon visible, jamais une perte ([D9](001-01-decisions-architecture.md)) ; [8.3](008-03-transport-lmtp-et-file.md) l'évite.
- Une base indisponible longtemps laisse les mails dans la file de Postfix jusqu'à leur expiration. L'alerte vient de [8.8](008-08-supervision-de-la-file.md), de `amnesic-db-check` ([2.4](002-04-serveur-postgresql.md)) et du journal, jamais d'un rebond.
