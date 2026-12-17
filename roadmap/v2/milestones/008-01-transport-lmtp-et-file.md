# Étape 8.1 — Transport LMTP et file

> **Jalon** : [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Dépend de** : [Jalon 7 — Relais Elixir](007-relais-elixir.md), [2.3](002-03-transport-vers-mailpit-et-file.md), [2.6](002-06-chaine-de-preproduction.md), [2.8](002-08-supervision-de-la-file.md), [2.9](002-09-ci-de-la-configuration-postfix.md) · **Taille** : M

## Objectif

Postfix sait livrer en LMTP au relais Elixir, par une socket Unix ([D21](001-01-decisions-architecture.md)). Le service `amnesic` sert à la production, le service `amnesic_preprod` à la préproduction. Les garanties sont celles de [2.3](002-03-transport-vers-mailpit-et-file.md) :
- une seule transaction pour tous les destinataires ;
- octets inchangés, à part le `Received` de Postfix ;
- jamais de rebond ;
- relivraison en moins de 30 s après le retour du relais ;
- file gardée 7 jours au plus.

La file Postfix n'est qu'un tampon : le mail est sous la garde du spool dès le `250 2.0.0 <ID> mis en file` ([D7](001-01-decisions-architecture.md)). À la fin de l'étape, `preprod.test.mondomaine.fr` passe par le relais Elixir de préproduction : c'est le palier 0 de [8.2](008-02-bascule-progressive-par-domaine.md) ([D28](001-01-decisions-architecture.md)). La production ne change pas, et `relay_transport` vise toujours Mailpit.

## Existant V1

- **V1** : pas de Postfix. Mailpit reçoit la transaction entière et en est le stockage durable. Le relais PHP lit Mailpit par webhook et par une recherche toutes les 30 s. Son backoff (30 s × 2^(n-1), plafonné à 3600 s) n'existe qu'en mémoire : tout est réessayé au redémarrage (R-RETRY-01, R-RETRY-03).
- **Après le jalon 2** ([2.3](002-03-transport-vers-mailpit-et-file.md)) :
  - le service `mailpit` (`smtp`) livre à `127.0.0.1:1025` avec `-o syslog_name=postfix/mailpit`, `smtp_tls_security_level=none`, `disable_mime_output_conversion=yes`, `smtp_line_length_limit=0` et `soft_bounce=yes` ;
  - `main.cf` porte `relay_transport = mailpit:[127.0.0.1]:1025`, `mailpit_destination_recipient_limit = $smtpd_recipient_limit`, `queue_run_delay` et `minimal_backoff_time` à `30s`, `maximal_backoff_time = 1h`, `maximal_queue_lifetime = 7d`, `bounce_queue_lifetime = 1d`, les avis `resource, software` vers `postmaster@test.mondomaine.fr`, et `message_drop_headers = content-length, resent-bcc` ;
  - le Quadlet de Mailpit lance `ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready 1025`.
- **Préproduction** ([2.6](002-06-chaine-de-preproduction.md)) :
  - `transport_maps = hash:/etc/postfix/amnesic/transport` contient une seule ligne, `preprod.test.mondomaine.fr   mailpit_preprod:[127.0.0.1]:1026` ;
  - le service `mailpit_preprod` prend `_` plutôt que `-`, à cause du nom des réglages par transport.
- **Supervision** ([2.8](002-08-supervision-de-la-file.md)) : `/run/amnesic/postfix-queue.json` est réécrit chaque minute par `rename`, avec des clés par transport (`mailpit`, `mailpit-preprod`). Il est destiné au relais Elixir ([7.9](007-09-ping-de-sante.md)).
- **CI** ([2.9](002-09-ci-de-la-configuration-postfix.md)) : scénarios S1 à S17. Le contrôle statique exige `soft_bounce=yes` sur chaque service `mailpit*`. Deux scénarios dépendent du Mailpit de préproduction : S13 (`essai@preprod.test.mondomaine.fr` livré au Mailpit `:1026`) et S10b (ce Mailpit lancé avec une regex qui refuse tout, `soft_bounce` contrôlé par mutation).

## Travail à réaliser

1. **Socket et dossiers** (chemin fixé par l'essai E2 de [1.2](001-02-essais-de-faisabilite.md)) :
   - un sous-dossier de `/var/spool/postfix/private/` par instance, au nom de son unité ([7.1](007-01-application-configuration-et-deploiement.md)) : `amnesic-relay/` et `amnesic-relay-preprod/`. Mode `2750`, propriétaire l'UID fixe du relais vu par l'hôte, groupe `postfix`. Le relais est membre du groupe `postfix` par `GroupAdd=` ([7.1](007-01-application-configuration-et-deploiement.md)) et donne ce groupe à la socket par `File.chgrp/2` ([7.2](007-02-serveur-lmtp.md)). Le bit setgid du dossier sert de filet (à vérifier, E2) ;
   - la socket `lmtp` est créée par le relais en mode `0660` ([7.2](007-02-serveur-lmtp.md)). Le conteneur ne monte que son sous-dossier, jamais tout `private/` (critère de E2) ;
   - les dossiers sont créés par `/etc/tmpfiles.d/amnesic.conf`, à côté de la ligne `/run/amnesic` de 2.8. `postfix check` peut signaler un sous-dossier de `private/` qui n'appartient pas à `postfix` (« not owned by postfix », à vérifier) : un tel avertissement est noté dans le README de `v2/postfix`, aucun autre n'est admis.
2. **Services** dans `v2/postfix/master.cf` :
   ```
   amnesic   unix  -       -       n       -       -       lmtp
     -o syslog_name=postfix/amnesic
     -o lmtp_tls_security_level=none
     -o disable_mime_output_conversion=yes
     -o lmtp_line_length_limit=0
     -o soft_bounce=yes
     -o lmtp_send_xforward_command=yes
   ```
   - Le service `amnesic_preprod` est identique, avec `-o syslog_name=postfix/amnesic-preprod`.
   - Ce sont un à un les réglages du service `mailpit` de [2.3](002-03-transport-vers-mailpit-et-file.md), le préfixe `smtp_` devenant `lmtp_` ; seul `lmtp_send_xforward_command` s'y ajoute. Les noms sont à vérifier avec `postconf -d | grep ^lmtp_`. Le client `lmtp` partage le code du client `smtp` : sans ces options, `delivered.eml` de [2.7](002-07-corpus-a-travers-postfix.md) ne représenterait plus ce que reçoit le relais. Le contrôle statique compare les deux services option par option.
   - [7.2](007-02-serveur-lmtp.md) annonce `XFORWARD` dans sa réponse à `LHLO` : avec `lmtp_send_xforward_command=yes`, l'ID de file Postfix (`IDENT`) et l'IP cliente d'origine arrivent dans le champ `xforward` de `meta.json` ([7.3](007-03-spool-durable.md)) et dans la ligne `mis en file` du relais. Sans cette option, le champ reste vide et la traçabilité passe par le seul journal de Postfix.
   - **Repli TCP**, seulement si E2 a échoué ([7.2](007-02-serveur-lmtp.md), [D21](001-01-decisions-architecture.md)) : nexthop `amnesic:inet:[127.0.0.1]:2424` (forme à vérifier), et sur les deux services `-o lmtp_sasl_auth_enable=yes`, `-o lmtp_sasl_password_maps=hash:/etc/postfix/amnesic/lmtp-sasl` (fichier `0600`, mot de passe hors du dépôt), `-o lmtp_sasl_mechanism_filter=plain`, `-o lmtp_sasl_security_options=noanonymous`. Le module PLAIN vient du paquet `libsasl2-modules` (à vérifier). La préproduction prend un autre port (par exemple `2425`), et `flush-when-ready` reçoit un port au lieu d'une socket ; le reste de l'étape ne change pas.
3. **Réglages** dans `v2/postfix/main.cf` :
   ```ini
   amnesic_destination_recipient_limit = $smtpd_recipient_limit
   amnesic_preprod_destination_recipient_limit = $smtpd_recipient_limit
   amnesic_destination_concurrency_limit = 4
   amnesic_preprod_destination_concurrency_limit = 2
   ```
   - La limite de destinataires est lue par le gestionnaire de file : elle doit être dans `main.cf`, pas en `-o`, comme en 2.3.
   - La concurrence (20 par défaut) borne la mémoire du relais pendant une rafale de mails de 50 Mo. Les valeurs sont des propositions, revues avec les mesures de [7.2](007-02-serveur-lmtp.md) et la rafale de [8.3](008-03-recette-de-bout-en-bout.md).
   - Les délais et la durée de vie de 2.3 s'appliquent tels quels (backoff de 30 s à 1 h, 7 jours) : rien à ajouter.
   - `relay_transport` ne change pas ici. Il change au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md).
4. **Vidage de la file au démarrage du relais** :
   - étendre `v2/postfix/flush-when-ready` pour qu'il accepte `unix:<chemin>` en plus d'un port. Le script attend au plus 30 s qu'une connexion à la socket réussisse (`nc -U -z`, à vérifier sur Debian 13), puis lance `postqueue -f`. Il ne fait toujours rien si Postfix est arrêté ;
   - dans chaque Quadlet du relais ([7.1](007-01-application-configuration-et-deploiement.md)) : `ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready unix:/var/spool/postfix/private/amnesic-relay/lmtp` (`amnesic-relay-preprod/lmtp` pour la préproduction). Le `-` laisse le relais démarrer même si le vidage échoue.
5. **Instance de préproduction du relais** : l'unité `amnesic-relay-preprod` est installée et vérifiée en [7.1](007-01-application-configuration-et-deploiement.md), sans transport Postfix. Ici, on la branche et on vérifie :
   - réseau Podman distinct de `mailpit-preprod` (`10.89.32.0/24` en 7.1, à vérifier), `RELAY_API_URL=https://api-preprod.mondomaine.fr` et `RELAY_LABEL=elixir-preprod` ;
   - jeton `elixir-preprod` présent dans `API_RELAY_TOKENS` de l'API de préproduction, selon la rotation de [4.1](004-01-authentification-du-relais.md). La ligne `[auth] jetons du relais acceptés : …` doit citer `php-preprod` et `elixir-preprod` ;
   - montages : le volume du spool, `/var/spool/postfix/private/amnesic-relay-preprod/`, et `/run/amnesic` en lecture seule. On monte le **dossier** `/run/amnesic` et non le fichier, car le `rename` de 2.8 change l'inode. Ce qui manque à l'unité de 7.1 y est ajouté, dans le dépôt ;
   - `RELAY_POSTFIX_QUEUE_FILE=/run/amnesic/postfix-queue.json`, vide jusqu'ici, et `RELAY_POSTFIX_TRANSPORT=amnesic-preprod` (`amnesic` en production) : [7.9](007-09-ping-de-sante.md) lit cette clé du fichier, selon le nommage de 2.8, et l'ajoute à `pending`.

   L'instance de production est installée en [8.2](008-02-bascule-progressive-par-domaine.md), avec son jeton.
6. **Supervision** : vérifier que `queue-check` ([2.8](002-08-supervision-de-la-file.md)) prend le nom du service avant le premier `:` d'une valeur LMTP (`amnesic_preprod:unix:private/…`). Il doit aussi relire `relay_transport` par `postconf -h` à chaque passage, sans valeur figée. Test S17 étendu. Un mail retenu par Postfix compte désormais dans `pending` : EC-23 est clos pour la préproduction, et le sera pour la production au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md).
7. **Sauvegarde du serveur de mails** ([2.12](002-12-bascule-documentation-et-observation.md), [D26](001-01-decisions-architecture.md)) : la PR de cette étape complète les deux archives avec la configuration du relais du point 13 de [7.1](007-01-application-configuration-et-deploiement.md), pour les deux instances.
   - `amnesic-config.tar.gz` gagne `/etc/amnesic/relay*.env`, `deploy-relay` et `/usr/local/bin/amnesic-relay`. Les Quadlets `amnesic-relay*`, `flush-when-ready` et les dossiers de socket y sont déjà (`/etc/containers/systemd`, `/usr/local/lib/amnesic`, `/etc/tmpfiles.d/amnesic.conf`).
   - `amnesic-secrets.tar.gz`, chiffrée, gagne l'export des secrets Podman du relais (jeton, `RELEASE_COOKIE`, mot de passe du repli TCP), selon la commande écrite au README par 7.1. En repli TCP, `/etc/postfix/amnesic/lmtp-sasl` et sa table passent aussi dans cette archive (`--exclude` dans la première), comme `/etc/postfix/tls` en 2.12.
   - Ni le spool, ni la file Postfix ne sont sauvegardés ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)). L'instance de production de [8.2](008-02-bascule-progressive-par-domaine.md) est couverte par les mêmes motifs.
   - Restauration à blanc dans un dossier temporaire, déchiffrement compris : c'est elle que [8.3](008-03-recette-de-bout-en-bout.md) rejoue après la perte du spool.
8. **Bascule de la préproduction** (palier 0, au créneau de R10, notée au journal R11) :
   ```
   preprod.test.mondomaine.fr   amnesic_preprod:unix:private/amnesic-relay-preprod/lmtp
   ```
   Puis `postmap /etc/postfix/amnesic/transport` et `postfix reload`. La forme du nexthop et sa relativité au `queue_directory` sont à vérifier par E2. Le Mailpit et le relais PHP de préproduction restent en marche, sans trafic, jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md). Pour revenir en arrière, on remet la ligne `mailpit_preprod:[127.0.0.1]:1026`, dans l'ordre de [8.2](008-02-bascule-progressive-par-domaine.md).
9. **README de `v2/postfix`** : lignes de journal à connaître, sous la forme `postfix/amnesic/lmtp[…]` (forme à vérifier) :
   - `status=sent (250 2.0.0 <ID> mis en file)` ;
   - `status=deferred (… said: 452 4.3.1 …)` ;
   - `connect to private/amnesic-relay/lmtp: No such file or directory` quand le relais est arrêté.

   Le README note aussi les délais LMTP par défaut de Postfix (`lmtp_data_done_timeout` et les autres, valeurs à relever sur Debian 13) et leur compatibilité avec ceux de 7.2.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Une transaction, tous les destinataires ensemble (MIME-04) | Une transaction LMTP ; limite du transport = `smtpd_recipient_limit` | — |
| Bcc = destinataires d'enveloppe absents des en-têtes | Identique : le relais reçoit toute l'enveloppe ([D11](001-01-decisions-architecture.md)) | — |
| Jamais de rebond (DOM-04) | `soft_bounce=yes` sur `amnesic` et `amnesic_preprod` ; le relais ne répond jamais `5xx` ([D8](001-01-decisions-architecture.md)) | — |
| Corps et en-têtes inchangés | Pas de conversion MIME ni de coupure de ligne | — |
| Relais arrêté : Mailpit garde le mail, reprise au redémarrage (R-RETRY-03) | Postfix garde le mail (`deferred`), vidage au démarrage du relais : moins de 30 s | — |
| ID Mailpit, choisi par Mailpit | ID [D9](001-01-decisions-architecture.md) de 26 caractères, rendu dans le `250` et visible dans le journal de Postfix | Oui, EC-09 ; visible pour la préproduction dès cette étape |
| Mailpit garde 7 jours | Postfix garde au plus 7 jours, puis le spool garde 7 jours ([7.8](007-08-refus-archive-et-commandes.md)) | — |
| `pending` = mails de Mailpit sans tag (R-HB-05) | `pending` = spool **plus** file Postfix du transport ([7.9](007-09-ping-de-sante.md)) | EC-23 clos (préproduction ici) |

## Tests

Sur le banc de [2.9](002-09-ci-de-la-configuration-postfix.md) : conteneur Postfix avec le gabarit de production, conteneur du relais de [7.10](007-10-tests-et-ci.md) et fausse API. Ces scénarios s'ajoutent au job `v2-postfix` :
- **S18** — mail vers un domaine routé par `amnesic` : `status=sent (250 2.0.0 <ID> mis en file)`. L'ID suit `^[a-z2-7]{26}$`, et le même ID arrive à la fausse API.
- **S19** — 60 destinataires, dont 10 absents des en-têtes (port du test 1 de 2.3) : une seule transaction LMTP, une seule ligne de file, un seul mail dans la fausse API avec ses 10 Bcc.
- **S20** — relais arrêté : `deferred` et aucun `bounced`. Relais relancé avec `ExecStartPost` : livré en moins de 30 s. Sans `ExecStartPost` : livré au prochain passage de file.
- **S21** — relais forcé à répondre `550` (mode de test de 7.10) : le mail reste `deferred` (`soft_bounce`), aucun `status=bounced`, aucune connexion sortante (`tcpdump`).
- **S22** — octets : ligne de 2000 caractères, corps `8bit`, adresse `élodie@test.mondomaine.fr` en `SMTPUTF8`. Le `message.eml` du spool, privé du `Received` de Postfix, a le même SHA-256 que le fichier envoyé.
- **S23** — droits : un processus qui n'est pas dans le groupe `postfix` ne peut pas se connecter à la socket (`Permission denied`).
- **S24** (job `v2-postfix-lent`) — `RELAY_SPOOL_MIN_FREE` plus grand que l'espace libre : `452 4.3.1` au `RCPT`, `deferred`, puis livré après correction.
- **S25** (job `v2-postfix-lent`) — expiration courte (`maximal_queue_lifetime = 5m`), relais arrêté : expiration journalisée, aucun avis livré, aucune connexion sortante (port du test 6 de 2.3).
- **S13 adapté** — `essai@preprod.test.mondomaine.fr` est livré au relais de préproduction du banc (service `amnesic_preprod`), rien n'arrive dans Mailpit.
- **S10b déplacé** — la préproduction n'a plus de Mailpit dans le gabarit : c'est le Mailpit de production du banc qui est lancé avec la regex qui refuse tout, pour un mail routé par `relay_transport`. S10b vaut tant que `relay_transport` vise Mailpit : il est retiré au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md), et S21 le remplace.
- **Contrôle statique** : `soft_bounce=yes` est exigé sur chaque service `mailpit*` et `amnesic*` ; chaque option `smtp_*` de `mailpit` a son équivalent `lmtp_*` sur `amnesic*` ; les limites `amnesic*_destination_recipient_limit` doivent être présentes dans `main.cf`. Régression volontaire : retirer `soft_bounce` d'`amnesic` doit faire échouer S21, et le retirer de `mailpit` doit faire échouer S10b (jusqu'au palier 3).
- **`flush-when-ready`** : socket absente (expiration de 30 s, code 0), socket présente (un appel à `postqueue -f`), Postfix arrêté (rien).
- **Sur le serveur, en préproduction** : S18, S19 et S20 rejoués à la main avant la bascule de la ligne `preprod`.

## Critères d'acceptation

- [ ] Services, réglages, `tmpfiles.d` et script de vidage versionnés dans `v2/postfix/`. `postconf -n` et `postconf -M` du serveur égaux au gabarit.
- [ ] Essai E2 passé avec le chemin retenu, sans monter tout `private/` dans le conteneur.
- [ ] S18 à S25, S13 adapté, S10b déplacé et le contrôle statique sont verts en CI.
- [ ] `preprod.test.mondomaine.fr` est livré au relais Elixir de préproduction :
  - le journal montre `postfix/amnesic-preprod/lmtp … status=sent` ;
  - la page Statut de préproduction montre `elixir-preprod` « Connecté » ;
  - `transports.amnesic-preprod` est présent dans `/run/amnesic/postfix-queue.json`, et le ping l'additionne à `pending`.
- [ ] Contrôle renvoyé ici par [7.9](007-09-ping-de-sante.md) : la page Statut de préproduction ([5.9](005-09-utilisateurs-et-page-statut.md)) affiche pour `elixir-preprod` « File Postfix » à 0 et « Plus ancien en attente » vide au repos. Avec un mail retenu par un `452` (`RELAY_SPOOL_MIN_FREE` porté au-dessus de l'espace libre), « File Postfix » passe à 1 et « Plus ancien en attente » grandit à chaque ping ; réglage rétabli, les deux reviennent à leur valeur de repos.
- [ ] Sauvegarde complétée (point 7) et restaurée à blanc, déchiffrement compris.
- [ ] Un redémarrage du relais de préproduction, avec un mail en `deferred`, livre ce mail en moins de 30 s.
- [ ] La production est inchangée : `postconf -h relay_transport` donne toujours `mailpit:[127.0.0.1]:1025`.

## Points d'attention

- `soft_bounce` masque les vrais refus. Un `5xx` durable du relais devient 7 jours de nouveaux essais. Seuls l'alerte à 15 min de [2.8](002-08-supervision-de-la-file.md) et le journal du relais le montrent.
- Le client LMTP de Postfix peut garder une connexion ouverte entre deux mails (cache de connexions, comportement par défaut à vérifier). Le serveur de [7.2](007-02-serveur-lmtp.md) doit accepter plusieurs transactions et `RSET` sur une même connexion.
- Une socket est recréée à chaque démarrage du relais. Une socket orpheline (relais tué) doit être supprimée par le relais avant d'écouter, sinon `EADDRINUSE` (7.2).
- Rootful ou rootless, l'utilisateur du conteneur peut ne pas correspondre à l'uid de l'hôte (`UserNS=`). Le propriétaire du sous-dossier se règle sur l'uid vu par l'hôte (à vérifier avec `podman top <conteneur> huser`).
- `postfix set-permissions` remet `postfix` propriétaire du contenu de `private/`, récursivement (à vérifier, y compris si le paquet Debian le lance à la mise à jour). Le relais ne pourrait plus recréer sa socket. Après une mise à jour de Postfix, on contrôle le propriétaire des deux sous-dossiers ; `systemd-tmpfiles --create /etc/tmpfiles.d/amnesic.conf` le rétablit.
- Un changement de `master.cf` demande `postfix reload`, pas un redémarrage. Les mails en cours ne sont pas perdus.
