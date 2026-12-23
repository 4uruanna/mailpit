# Étape 8.3 — Transport LMTP et file

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [8.2 — Domaines acceptés lus dans PostgreSQL](008-02-domaines-acceptes-lus-dans-postgresql.md), points 1 à 3 (base statique, avec les réglages du point 5 ; le point 4 peut suivre), essai E2 de [1.2](001-02-essais-de-faisabilite.md) ; [Jalon 7 — Relais Elixir](007-relais-elixir.md) : [7.11](007-11-installation-et-mise-en-service.md) (Quadlets, dossiers de socket) pour la mise en place sur la machine seulement, [7.2](007-02-serveur-lmtp.md) (serveur LMTP) et le relais du banc ([7.10](007-10-tests-et-ci.md), point 8, livré avant le reste de cette étape) · **Taille** : M

## Objectif

Postfix livre chaque mail accepté au relais Elixir en LMTP, par une socket Unix ([D7](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md)). Le service `amnesic` sert à la production (`relay_transport`), le service `amnesic_preprod` à la préproduction, que [8.6](008-06-chaine-de-preproduction.md) route. Les garanties :
- une seule transaction pour tous les destinataires ;
- octets inchangés, à part l'en-tête `Received` de Postfix ;
- jamais de rebond ([D8](001-01-decisions-architecture.md)) ;
- relivraison en moins de 30 s après le retour du relais ;
- file gardée 7 jours au plus.

La file de Postfix n'est qu'un tampon. Le mail passe sous la garde de la file PostgreSQL du relais dès la réponse `250 2.0.0 <ID> mis en file` ([D7](001-01-decisions-architecture.md)) ; tant que le relais ou sa base est arrêté, il attend chez Postfix. [D11](001-01-decisions-architecture.md) (`message_drop_headers`) est tranchée ici. Aucun trafic de production : le relais de production reste arrêté jusqu'à [9.1](009-01-recette-de-bout-en-bout.md) ([7.11](007-11-installation-et-mise-en-service.md)).

## Existant V1

- **Réception directe** : Mailpit reçoit la transaction de l'expéditeur telle quelle. Les en-têtes reçus sont gardés, y compris `Resent-Bcc` et `Content-Length`. Mailpit ajoute un `Received: … with SMTP` (SMTP-04), pose ou remplace `Return-Path` d'après l'enveloppe, génère un `Message-ID` s'il manque, et complète `Bcc` par les destinataires d'enveloppe absents des en-têtes (MIME-04, [1.5](001-05-corpus-mime-de-reference.md)).
- **Limites de Mailpit** : aucune n'est configurée, ses défauts s'appliquent. 50 Mio par mail en v1.35.1, aucune limite en v1.27.0 (SMTP-06) ; 100 destinataires (`MP_SMTP_MAX_RECIPIENTS`, SMTP-07). Valeurs de la version épinglée relevées en [1.5](001-05-corpus-mime-de-reference.md).
- **Délais** : latence de bout en bout de 1 à 2 s, grâce au webhook `MP_WEBHOOK_LIMIT=0` ([Partie 7, étape 7](../../../docs/mailpit/07-relay.md#étape-7--envoyer-le-webhook-de-mailpit-au-relais) ; [Partie 8](../../../docs/mailpit/08-tests-relay-api.md), 4.1). Le SDK attend jusqu'à `wait=60`. Mailpit et l'API gardent 7 jours et 4096 mails (Q-02).
- **Garde du mail** : Mailpit est le stockage durable. Le relais PHP le lit par webhook et par une recherche toutes les 30 s. Son backoff (30 s × 2^(n-1), plafonné à 3600 s) n'existe qu'en mémoire : tout est réessayé au redémarrage (R-RETRY-01, R-RETRY-03).
- **Panne de Mailpit** : le port 25 est fermé et les expéditeurs réessaient depuis leur propre file. Mailpit ne renvoie jamais de notification.

## Travail à réaliser

1. **Socket et dossiers** (chemin fixé par l'essai E2) :
   - un sous-dossier de `/var/spool/postfix/private/` par instance, au nom de son unité : `amnesic-relay/` et `amnesic-relay-preprod/`. Mode `2750`, propriétaire l'UID fixe du relais vu par l'hôte (20002, [1.6](001-06-socle-elixir-et-ci.md)), groupe `postfix`. Le relais est membre du groupe `postfix` par `GroupAdd=` ([7.11](007-11-installation-et-mise-en-service.md)) et donne ce groupe à la socket par `File.chgrp/2` ([7.2](007-02-serveur-lmtp.md)) ; le bit setgid du dossier sert de filet (à vérifier, E2) ;
   - la socket `lmtp` est créée par le relais en mode `0660`. Le conteneur ne monte que son sous-dossier, jamais tout `private/` (critère de E2) ;
   - les dossiers, créés à la main en 7.11, le sont ici par `/etc/tmpfiles.d/amnesic.conf`. `postfix check` avertit pour tout sous-dossier de `private/` qui n'appartient pas à `postfix` (« not owned by postfix ») : cet avertissement est noté dans le README, aucun autre n'est admis.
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
   - Le service `amnesic_preprod` est identique, avec `-o syslog_name=postfix/amnesic-preprod`. Il prend `_` plutôt que `-`, à cause du nom des réglages par transport. Noms des options à vérifier avec `postconf -d | grep ^lmtp_`.
   - Pas de STARTTLS sur la socket locale. Pas de conversion 8 bits → quoted-printable : le relais annonce `8BITMIME` et `SMTPUTF8` ([D8](001-01-decisions-architecture.md)). Pas de coupure des lignes longues.
   - Avec `soft_bounce`, tout `5xx` du relais devient un report, jamais un rebond (DOM-04 ; risque 2 de l'inventaire Mailpit). Le relais ne répond d'ailleurs jamais `5xx` ([7.2](007-02-serveur-lmtp.md)).
   - Avec `lmtp_send_xforward_command=yes`, l'ID de file de Postfix (`IDENT`) et l'IP cliente d'origine arrivent dans l'enveloppe gardée par le relais ([7.2](007-02-serveur-lmtp.md), [7.3](007-03-file-d-attente-postgresql.md)).
   - **Repli TCP**, seulement si E2 a échoué ([D21](001-01-decisions-architecture.md), [7.2](007-02-serveur-lmtp.md)) : nexthop `amnesic:inet:[127.0.0.1]:2424` (forme à vérifier), et sur les deux services `-o lmtp_sasl_auth_enable=yes`, `-o lmtp_sasl_password_maps=hash:/etc/postfix/amnesic/lmtp-sasl` (fichier `0600`, mot de passe hors du dépôt), `-o lmtp_sasl_mechanism_filter=plain`, `-o lmtp_sasl_security_options=noanonymous`. Le module PLAIN vient du paquet `libsasl2-modules` (à vérifier). La préproduction prend un autre port (par exemple `2425`).
3. **Réglages** (`v2/postfix/main.cf`) :
   ```ini
   relay_transport = amnesic:unix:private/amnesic-relay/lmtp
   amnesic_destination_recipient_limit = $smtpd_recipient_limit
   amnesic_preprod_destination_recipient_limit = $smtpd_recipient_limit
   amnesic_destination_concurrency_limit = 4
   amnesic_preprod_destination_concurrency_limit = 2
   queue_run_delay = 30s
   minimal_backoff_time = 30s
   maximal_backoff_time = 1h
   maximal_queue_lifetime = 7d
   bounce_queue_lifetime = 1d
   notify_classes = resource, software
   error_notice_recipient = postmaster@test.mondomaine.fr
   2bounce_notice_recipient = postmaster@test.mondomaine.fr
   message_drop_headers = content-length, resent-bcc
   local_header_rewrite_clients =
   ```
   - **`relay_transport`** plutôt que `transport_maps`, réservé aux exceptions (préproduction, [8.6](008-06-chaine-de-preproduction.md)). Le chemin est relatif au dossier de file, avec ou sans chroot (à vérifier, E2).
   - **Limite de destinataires** : le défaut de 50 découperait un mail en plusieurs livraisons, avec un Bcc partiel et des doublons dans l'API, l'ID [D9](001-01-decisions-architecture.md) changeant avec les destinataires (risque 6). Ce réglage est lu par le gestionnaire de file : il doit être dans `main.cf`, pas en `-o`. `smtpd_recipient_limit` est fixé en [8.5](008-05-limites-et-protections.md).
   - **Concurrence** (20 par défaut) : elle borne la mémoire du relais pendant une rafale de mails de 50 Mo, sous ses 8 sessions simultanées ([7.2](007-02-serveur-lmtp.md)). Valeurs proposées, revues avec les mesures de 7.2 et la rafale de [9.1](009-01-recette-de-bout-en-bout.md).
   - **Délais** : avec les défauts (300 s, 300 s, 4000 s), un redémarrage du relais retarderait les mails de plus de 5 min, et `wait=60` échouerait.
   - **Durée de vie** : `7d`, comme la rétention, au lieu des 5 jours par défaut. À l'échéance, Postfix écrit `status=expired, returned to sender`, et le rebond n'a aucune issue (`default_transport` en `error`) : le mail est perdu. Seule exception, un expéditeur d'un domaine accepté : son avis de non-remise est livré au relais, jamais au dehors (EC-33). L'alerte à 15 min de [8.8](008-08-supervision-de-la-file.md), poussée sur le téléphone de l'exploitant, doit sonner bien avant. `bounce_queue_lifetime` est court parce que ces rebonds ne partent jamais.
   - **Avis au postmaster** : les avis `resource` et `software` vont à `postmaster@` du domaine de base, un puits assumé. Ils passent par le relais, puis entrent dans l'API comme mails « non attribués », visibles des super administrateurs (écart EC-33 du registre de [1.3](001-03-specification-du-contrat-v1.md), visible au jalon 9) ; pendant ce jalon, un avis retenu pour le transport `amnesic` est lu (`postcat -q <ID>`) puis supprimé (`postsuper -d <ID>`), comme les mails d'essai du point 6 : sinon il partirait vers l'API de production au démarrage du relais en [9.1](009-01-recette-de-bout-en-bout.md). Sans le réglage, ils iraient à `postmaster@mail.mondomaine.fr`, refusé. La classe `2bounce` n'est pas activée : les doubles rebonds (courrier local de [8.1](008-01-installation-et-socle-sans-envoi.md), expirations) sont seulement journalisés (à vérifier).
   - **`message_drop_headers`** : le défaut (`bcc, content-length, resent-bcc, return-path`) retirerait `Bcc` et `Return-Path`, que Mailpit recevait. On les laisse passer tels que reçus. `Content-Length` et `Resent-Bcc` restent retirés : écart EC-15 du registre de [1.3](001-03-specification-du-contrat-v1.md), mesuré en [8.7](008-07-corpus-a-travers-postfix.md).
   - **`local_header_rewrite_clients =`** : un client local (un `swaks` lancé sur la machine) est traité comme Internet. Postfix n'ajoute ni `Message-ID`, ni `Date`, ni `From`, et ne réécrit aucune adresse. Les tests locaux restent représentatifs.
   - **Pas d'en-tête `To:` ajouté** (`undisclosed_recipients_header` vide, défaut depuis Postfix 2.8) et **aucune table de réécriture** (`canonical_maps`, `virtual_alias_maps`, `masquerade_domains` et les autres restent vides) : enveloppe et calcul de `Bcc` (MIME-04) inchangés.
4. **Vidage de la file au démarrage du relais.** Script `v2/postfix/flush-when-ready`, installé dans `/usr/local/lib/amnesic/` (couvert par le fragment de sauvegarde de [8.1](008-01-installation-et-socle-sans-envoi.md)) : `flush-when-ready unix:<chemin>`, ou un port en repli TCP (si E2 échoue).
   - Il attend au plus 30 s qu'une connexion à la socket réussisse (`nc -U -z`, à vérifier sur Debian 13), puis lance `postqueue -f`. Il ne fait rien si Postfix n'est pas actif.
   - Dans chaque Quadlet du relais (`v2/relay/deploy/`, [7.11](007-11-installation-et-mise-en-service.md)) : `ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready unix:/var/spool/postfix/private/amnesic-relay/lmtp` (`amnesic-relay-preprod/lmtp` pour la préproduction). Le `-` laisse le relais démarrer même si le vidage échoue.
   - Sans ce vidage, un mail reporté pendant une longue panne attend son prochain essai, jusqu'à 1 h. Quadlet déclare le service démarré avant que le relais écoute (à vérifier) : d'où l'attente.
5. **`soft_bounce` par service**, gardé tant que les services existent. Si l'effet par service ne se vérifie pas (test 4, E2), le repli est `soft_bounce = yes` global : les refus de `smtpd` deviennent des `4xx`, et il faut adapter la table de vérité de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et le message de [1.7](001-07-strategie-de-bascule-et-communication.md). Ce réglage global est retiré quand [8.5](008-05-limites-et-protections.md) a prouvé que le relais accepte tout ce que Postfix accepte, et après 7 jours de production sans `status=SOFTBOUNCE` (forme à vérifier).
6. **Sur la machine, sans trafic de production.** Le relais de production est arrêté : un mail accepté pour un domaine de production sur le port d'essai reste `deferred` (`connect to private/amnesic-relay/lmtp: No such file or directory`). C'est l'essai du tampon sur la machine. Ensuite, les essais de production s'arrêtent au `RCPT TO`, et tout mail d'essai retenu pour le transport `amnesic` est supprimé (`postsuper -d <ID>`) : sinon, il partirait vers l'API de production en 9.1.
7. **README de `v2/postfix`** : lignes de journal à connaître, sous la forme `postfix/amnesic/lmtp[…]` (forme à vérifier) :
   - `status=sent (250 2.0.0 <ID> mis en file)` ;
   - `status=deferred (… said: 452 4.3.1 …)` (file du relais pleine, [D29](001-01-decisions-architecture.md)) ou `451 4.3.0` (base du relais indisponible) ;
   - `connect to private/amnesic-relay/lmtp: No such file or directory` quand le relais est arrêté.

   Le README note aussi les délais LMTP par défaut de Postfix (`lmtp_data_done_timeout` et les autres, valeurs à relever sur Debian 13) et leur compatibilité avec ceux de 7.2. En repli TCP (si E2 échoue), `/etc/postfix/amnesic/lmtp-sasl` passe dans le jeu « secrets » du fragment de 8.1.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Un mail = une transaction, tous les destinataires ensemble (MIME-04) | Une transaction LMTP ; limite du transport = `smtpd_recipient_limit` | — |
| `Bcc` reçu gardé, complété par Mailpit ; `Return-Path` posé ou remplacé d'après l'enveloppe | `message_drop_headers = content-length, resent-bcc` : les deux en-têtes passent tels que reçus ; Bcc calculé par le relais ([D11](001-01-decisions-architecture.md)) | EC-20 pour l'en-tête `Bcc`, EC-35 pour `Return-Path` : proposés, l'utilisateur tranche |
| `Content-Length` et `Resent-Bcc` gardés | Retirés par Postfix | Oui, EC-15 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| Corps inchangé, un `Received` de Mailpit | Aucune conversion ni coupure ; un `Received` de Postfix à la place de celui de Mailpit, `size` changée d'autant | Oui, EC-12 et EC-20 ; mesurés en [8.7](008-07-corpus-a-travers-postfix.md) |
| Réponse de fin de `DATA` donnée par Mailpit | `250 2.0.0 Ok: queued as <ID de file>` de Postfix | Oui, EC-16 ; texte de Mailpit relevé en [9.1](009-01-recette-de-bout-en-bout.md) |
| `Message-ID` absent : Mailpit en génère un ; en-tête `Date` absent : il le reste | Rien n'est ajouté : `local_header_rewrite_clients =`, `always_add_missing_headers = no` (défaut) | EC-34 pour `Message-ID` : proposé, l'utilisateur tranche |
| Latence de 1 à 2 s | Postfix, socket, file PostgreSQL, worker | À mesurer en [9.1](009-01-recette-de-bout-en-bout.md) |
| Jamais de rebond (DOM-04) | `soft_bounce` sur `amnesic*`, rebonds sans issue | — |
| Panne : les expéditeurs réessaient chez eux ; relais PHP arrêté, reprise au redémarrage (R-RETRY-03) | Postfix accepte, garde 7 jours, vide sa file au retour du relais en moins de 30 s | Amélioration |
| Aucune notification | Avis `resource`/`software` vers `postmaster@test.mondomaine.fr` ; avis de non-remise vers un expéditeur d'un domaine accepté | Volontaire, visible des super administrateurs ; EC-33 |
| `pending` = mails de Mailpit sans tag (R-HB-05) | File du relais plus file de Postfix ([7.9](007-09-ping-de-sante.md), [8.8](008-08-supervision-de-la-file.md)) | Oui, EC-23 |

## Tests

Sur le banc de [8.1](008-01-installation-et-socle-sans-envoi.md), complété ici du relais de [7.10](007-10-tests-et-ci.md), de sa base et d'une fausse API. Les mails à contenu imposé partent par `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md), jamais par `swaks --data`, qui peut modifier le contenu :
1. **60 destinataires, dont 10 absents des en-têtes** : une seule transaction LMTP, un seul ID de file Postfix, un seul mail dans la fausse API, avec ses 10 Bcc. L'ID suit `^[a-z2-7]{26}$`.
2. **Octets inchangés** : ligne de 2000 caractères, corps `8bit`, adresse `élodie@test.mondomaine.fr` en `SMTPUTF8`. Le brut gardé par le relais (`amnesic-relay show <ID> --eml`, [7.8](007-08-refus-archive-et-commandes.md)), privé du `Received` de Postfix, a le même SHA-256 que le fichier envoyé.
3. **En-têtes** : un mail avec `Bcc:` et `Return-Path:`, et un mail sans `Message-ID`, ni `Date`, ni `To:`, envoyés depuis `127.0.0.1`, arrivent sans retrait ni ajout (hors `Received`). Un mail avec `Content-Length:` et `Resent-Bcc:` montre leur retrait. Même essai depuis Internet en [9.1](009-01-recette-de-bout-en-bout.md).
4. **Refus du relais** : relais forcé à répondre `550` (mode de test de 7.10). On attend : `deferred` (ou `SOFTBOUNCE`), aucune ligne `status=bounced`, aucune connexion sortante (`tcpdump` sur le port 25), et toujours `550` pour `quelquun@gmail.com` au `RCPT TO`. Ce test vérifie que `-o soft_bounce=yes` ne s'applique qu'au service.
5. **Panne du relais** : relais arrêté 10 min → `deferred` ; relancé avec `ExecStartPost` → livré en moins de 30 s ; sans `ExecStartPost` → livré au passage suivant de la file.
6. **Base et file du relais** : base du relais arrêtée → `451 4.3.0`, `deferred`, livré après son retour ; `RELAY_QUEUE_MAX_BYTES` abaissé sous le contenu de la file → `452 4.3.1`, `deferred`, livré après correction ([7.3](007-03-file-d-attente-postgresql.md)).
7. **Expiration courte** (`values/ci-lent.env`) : `maximal_queue_lifetime = 5m`, `bounce_queue_lifetime = 5m`, relais arrêté, expéditeur `essai@example.net`. On attend : expiration journalisée (`status=expired`), rebond refusé par `default_transport` (`relay=none`), double rebond jeté, aucune connexion sortante, aucun avis livré.
8. **Droits** : un processus hors du groupe `postfix` ne peut pas se connecter à la socket (`Permission denied`).
9. **`flush-when-ready`** : socket absente (attente de 30 s, code 0), socket présente (un appel à `postqueue -f`), Postfix arrêté (rien).
10. **Contrôle statique** : `soft_bounce=yes` exigé sur chaque service `amnesic*` ; les deux services ont les mêmes options ; les limites `amnesic*_destination_recipient_limit` sont dans `main.cf`. Régression volontaire : retirer `soft_bounce` d'`amnesic` doit faire échouer le test 4.

Sur la machine, port d'essai : point 6 (mail `deferred` faute de relais de production, puis supprimé). Les tests 1, 2 et 5 sont rejoués sur la chaîne de préproduction en [8.6](008-06-chaine-de-preproduction.md). Les tests 1 à 6 et 8 à 10 entrent dans la CI de [8.9](008-09-ci-de-la-configuration-postfix.md), le test 7 dans son job lent.

## Critères d'acceptation

- [ ] Services, réglages, `tmpfiles.d` et script de vidage versionnés dans `v2/postfix/` ; `ExecStartPost=` ajouté aux deux Quadlets de `v2/relay/deploy/`. `postconf -n` et `postconf -M` de la machine égaux au gabarit.
- [ ] Essai E2 passé avec le chemin retenu, sans monter tout `private/` dans le conteneur.
- [ ] Tests 1 à 10 verts sur le banc, et transmis à [8.9](008-09-ci-de-la-configuration-postfix.md).
- [ ] Effet par service de `soft_bounce` vérifié, ou repli global décidé avec son critère de retrait.
- [ ] EC-15 (`Content-Length` et `Resent-Bcc`) inscrit au registre de [1.3](001-03-specification-du-contrat-v1.md) ; EC-12 et EC-33 (avis de Postfix) confirmés.
- [ ] Sur la machine, l'essai du tampon est noté au journal du jalon, et `postqueue -p` ne montre plus aucun mail pour le transport `amnesic`.

## Points d'attention

- PostgreSQL arrêté touche deux étages : les domaines hors de la base statique reçoivent `451` au `RCPT TO` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)), et les mails des domaines de la base statique, toujours acceptés, attendent dans la file de Postfix (test 6). Aucun n'est perdu.
- `soft_bounce` masque les vrais refus : un `5xx` durable du relais devient 7 jours de nouveaux essais. Seuls l'alerte à 15 min de [8.8](008-08-supervision-de-la-file.md) et le journal du relais le montrent.
- Le client LMTP de Postfix peut garder une connexion ouverte entre deux mails (cache de connexions, à vérifier). Le serveur de [7.2](007-02-serveur-lmtp.md) doit accepter plusieurs transactions et `RSET` sur une même connexion.
- Une socket est recréée à chaque démarrage du relais. Une socket orpheline (relais tué) doit être supprimée par le relais avant d'écouter, sinon `EADDRINUSE` (7.2).
- Rootful ou rootless, l'utilisateur du conteneur peut ne pas correspondre à l'UID de l'hôte (`UserNS=`). Le propriétaire du sous-dossier se règle sur l'UID vu par l'hôte (à vérifier avec `podman top <conteneur> huser`).
- `postfix set-permissions` remet `postfix` propriétaire du contenu de `private/`, récursivement (à vérifier, y compris si le paquet Debian le lance à la mise à jour). Après une mise à jour de Postfix, on contrôle le propriétaire des deux sous-dossiers ; `systemd-tmpfiles --create /etc/tmpfiles.d/amnesic.conf` le rétablit.
- L'IP de l'expéditeur d'origine n'est plus que dans le `Received` de Postfix et dans `XFORWARD` : le `Received` de Mailpit disparaît (EC-20).
- Un changement de `master.cf` demande `postfix reload`, pas un redémarrage. Les mails en cours ne sont pas perdus.
