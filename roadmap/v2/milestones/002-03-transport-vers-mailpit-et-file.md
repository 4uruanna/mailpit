# Étape 2.3 — Transport vers Mailpit et file

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.2 — Domaines acceptés](002-02-domaines-acceptes.md) · **Taille** : M

## Objectif

Postfix livre chaque mail accepté à Mailpit, sur `127.0.0.1:1025`, par un service dédié :
- une seule transaction pour tous les destinataires ;
- octets inchangés, à part l'en-tête `Received` de Postfix ;
- jamais de rebond.

Quand Mailpit refuse ou est arrêté, le mail reste en file. Il est relivré dans les 60 s qui suivent le retour de Mailpit et gardé 7 jours au plus. Les décisions [D8](001-01-decisions-architecture.md) (`soft_bounce` par service) et [D11](001-01-decisions-architecture.md) (`message_drop_headers`) sont tranchées ici.

## Existant V1

- **Réception directe** : Mailpit reçoit la transaction de l'expéditeur telle quelle. Les en-têtes sont gardés tels quels, y compris `Bcc`, `Resent-Bcc`, `Return-Path` et `Content-Length` s'ils sont présents. Mailpit ajoute un `Received: … with SMTP` (SMTP-04). `Bcc` = destinataires d'enveloppe absents des en-têtes (MIME-04).
- **Limites de Mailpit** :
  - aucune taille configurée (SMTP-06) ;
  - `MP_SMTP_MAX_RECIPIENTS`, 100 par défaut, à vérifier (SMTP-07) ;
  - au-delà, des destinataires sont refusés.
- **Délais** :
  - latence de bout en bout de 1 à 2 s, grâce au webhook `MP_WEBHOOK_LIMIT=0` ([Partie 7, étape 7](../../../docs/mailpit/07-relay.md#étape-7--envoyer-le-webhook-de-mailpit-au-relais) ; [Partie 8](../../../docs/mailpit/08-tests-relay-api.md), 4.1) ;
  - le SDK attend jusqu'à `wait=60` ;
  - le relais réessaie de 30 s à 1 h, sans limite (Q-06) ;
  - Mailpit et l'API gardent 7 jours et 4096 mails (Q-02).
- **Panne de Mailpit** : le port 25 est fermé et les expéditeurs réessaient depuis leur propre file. Mailpit ne renvoie jamais de notification. Après un redémarrage (`Restart=always`, changement de regex), il n'y a rien à rattraper côté serveur.
- **Unité** : `/etc/containers/systemd/mailpit.container` ([Partie 1, étape 4](../../../docs/mailpit/01-podman.md#étape-4--créer-le-service-systemd-quadlet)), `PublishPort=25:1025` seulement.

## Travail à réaliser

1. **Mailpit joignable sur la boucle locale.** Ajouter `PublishPort=127.0.0.1:1025:1025` au Quadlet, à côté de `PublishPort=25:1025`, qui reste jusqu'à [2.12](002-12-bascule-documentation-et-observation.md).
   - Dans le même redémarrage, ajouter `MP_SMTP_MAX_RECIPIENTS=1000` à `mailpit.env` (nom et défaut à vérifier sur la version épinglée, avec `mailpit --help`).
   - Puis `systemctl daemon-reload` et `systemctl restart mailpit` : quelques secondes de coupure du port 25, à l'heure creuse (R10 de [1.7](001-07-strategie-de-bascule-et-communication.md)). Le port 1025 de l'hôte doit être libre (`ss`).
2. **Service `mailpit`** dans `v2/postfix/master.cf` :
   ```
   mailpit   unix  -       -       n       -       -       smtp
     -o syslog_name=postfix/mailpit
     -o smtp_tls_security_level=none
     -o disable_mime_output_conversion=yes
     -o smtp_line_length_limit=0
     -o soft_bounce=yes
   ```
   - Pas de STARTTLS vers Mailpit : il propose le certificat public, inutile sur la boucle locale.
   - Pas de conversion 8 bits → quoted-printable, même si Mailpit n'annonce pas `8BITMIME`.
   - Pas de coupure des lignes longues.
   - Avec `soft_bounce`, tout `5xx` de Mailpit devient un report, jamais un rebond (DOM-04 ; risque 2 de l'inventaire Mailpit).
   - Avec `syslog_name`, les lignes s'écrivent `postfix/mailpit/smtp[…]` (forme à vérifier) : [2.8](002-08-supervision-de-la-file.md) et les commandes de [1.7](001-07-strategie-de-bascule-et-communication.md) les filtrent sur ce nom.
3. **Réglages** (`v2/postfix/main.cf`) :
   ```ini
   relay_transport = mailpit:[127.0.0.1]:1025
   mailpit_destination_recipient_limit = $smtpd_recipient_limit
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
   - **`relay_transport`** plutôt que `transport_maps`, réservé aux exceptions : préproduction ([2.6](002-06-chaine-de-preproduction.md)), bascule par domaine ([8.2](008-02-bascule-progressive-par-domaine.md)). Les crochets évitent toute recherche de MX.
   - **Limite de destinataires** : le défaut de 50 découperait un mail en plusieurs messages Mailpit, avec un Bcc partiel et des doublons dans l'API (risque 6). Ce réglage est lu par le gestionnaire de file : il doit être dans `main.cf`, pas en `-o`. `smtpd_recipient_limit` est fixé en [2.5](002-05-limites-et-protections.md).
   - **Délais** : avec les défauts (300 s, 300 s, 4000 s), un redémarrage de Mailpit retarderait les mails de plus de 5 min, et `wait=60` échouerait.
   - **Durée de vie** : `7d`, comme la rétention de Mailpit et de l'API, au lieu des 5 jours par défaut. À l'échéance, le rebond n'a aucune issue (`default_transport` en `error`) : le mail est perdu. Seule exception, un expéditeur d'un domaine accepté : son avis de non-remise est livré dans Mailpit, jamais au dehors. L'alerte à 15 min de [2.8](002-08-supervision-de-la-file.md) doit sonner bien avant. `bounce_queue_lifetime` est court parce que ces rebonds ne partent jamais.
   - **Avis au postmaster** :
     - les avis `resource` et `software` vont à `postmaster@` du domaine de base. C'est un puits assumé : ils entrent dans Mailpit, puis dans l'API comme mails « non attribués », visibles des super administrateurs ;
     - sans le réglage, ils iraient à `postmaster@mail.mondomaine.fr`, refusé ;
     - la classe `2bounce` n'est pas activée : les doubles rebonds (courrier local de [2.1](002-01-installation-et-socle-sans-envoi.md), expirations) sont seulement journalisés (à vérifier). `2bounce_notice_recipient` est réglé au cas où la classe serait ajoutée.
   - **`message_drop_headers`** : le défaut (`bcc, content-length, resent-bcc, return-path`) retirerait `Bcc` et `Return-Path`, que Mailpit recevait. On choisit la parité V1 pour ces deux en-têtes. `Content-Length` et `Resent-Bcc` restent retirés : écart EC-15 du registre de [1.3](001-03-specification-du-contrat-v1.md), mesuré en [2.7](002-07-corpus-a-travers-postfix.md).
   - **`local_header_rewrite_clients =`** : un client local (un `swaks` lancé sur le serveur) est traité comme Internet. Postfix n'ajoute ni `Message-ID`, ni `Date`, ni `From`, et ne réécrit aucune adresse. Les tests locaux restent représentatifs.
   - **Pas d'en-tête `To:` ajouté** : `undisclosed_recipients_header` reste vide (défaut depuis Postfix 2.8). Un mail sans `To:` ni `Cc:` arrive tel quel.
   - **Aucune table de réécriture** : `canonical_maps`, `sender_canonical_maps`, `recipient_canonical_maps`, `virtual_alias_maps` et `masquerade_domains` restent vides (défauts). Adresses d'enveloppe et calcul de `Bcc` (MIME-04) inchangés ; `postconf -n` n'en contient aucune.
4. **Capacités de Mailpit.** Lancer `swaks --server 127.0.0.1 --port 1025 --quit-after EHLO` et noter `8BITMIME`, `SMTPUTF8`, `SIZE` et `PIPELINING` pour la version épinglée.
   - Sans `SMTPUTF8`, Postfix ne peut pas livrer un mail à adresse UTF-8 (« SMTPUTF8 is required, but was not offered », à vérifier). Le mail resterait 7 jours en file à cause de `soft_bounce`. Parade : `smtputf8_enable = no`, refus pendant la session ; cet écart conditionnel prend, s'il se confirme, le numéro libre suivant du registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-31 et au-delà).
   - Mailpit ne doit pas se présenter sous `mail.mondomaine.fr`, sinon Postfix refuse de livrer (« loops back to myself », à vérifier).
   - `SIZE` est traité en [2.5](002-05-limites-et-protections.md).
5. **Vidage de la file au démarrage de Mailpit.** Le script `v2/postfix/flush-when-ready`, installé dans `/usr/local/lib/amnesic/` (à côté du script de [2.8](002-08-supervision-de-la-file.md), et couvert par la même sauvegarde en [2.12](002-12-bascule-documentation-et-observation.md)), s'utilise ainsi : `flush-when-ready <port>`.
   - Il attend au plus 30 s que le port réponde (`timeout 1 bash -c '</dev/tcp/127.0.0.1/<port>'`), puis lance `postqueue -f`. Il ne fait rien si Postfix n'est pas actif.
   - Dans le Quadlet de Mailpit, section `[Service]` : `ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready 1025`. Le `-` garantit que Mailpit démarre même si le vidage échoue.
   - Sans ce vidage, un mail reporté pendant une longue panne attend son prochain essai, jusqu'à 1 h. Quadlet déclare le service démarré avant que Mailpit écoute (à vérifier) : d'où l'attente.
6. **Durée de `soft_bounce`** : gardé sur le service `mailpit` jusqu'à son retrait en [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md). [8.1](008-01-transport-lmtp-et-file.md) en fait autant pour le service `amnesic`.
   - Si l'effet par service ne se vérifie pas (test 4), le repli est `soft_bounce = yes` global. Les refus de `smtpd` deviennent alors des `4xx`. Il faut adapter la table de vérité de [2.2](002-02-domaines-acceptes.md) et le message de [1.7](001-07-strategie-de-bascule-et-communication.md).
   - Dans ce cas, le réglage global est retiré quand deux conditions sont remplies : [2.5](002-05-limites-et-protections.md) a prouvé que Mailpit accepte tout ce que Postfix accepte, et 7 jours se sont écoulés sans `status=SOFTBOUNCE` dans le journal (forme à vérifier).
7. **Lignes de journal à connaître**, ajoutées au README et reprises en [2.8](002-08-supervision-de-la-file.md) :
   - `relay=127.0.0.1[127.0.0.1]:1025, … status=sent (250 …)` ;
   - `status=deferred (host 127.0.0.1[127.0.0.1] said: 550 …)` ;
   - `connect to 127.0.0.1[127.0.0.1]:1025: Connection refused`.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Un mail = une transaction, tous les destinataires ensemble (MIME-04) | Limite du transport = `smtpd_recipient_limit` | — |
| En-têtes `Bcc` et `Return-Path` reçus tels quels | `message_drop_headers = content-length, resent-bcc` | — |
| `Content-Length` et `Resent-Bcc` gardés | Retirés par Postfix | Oui, EC-15 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| Adresses d'enveloppe et d'en-têtes reçues telles quelles | Aucune table de réécriture, `undisclosed_recipients_header` vide | — |
| Corps et en-têtes inchangés, un `Received` de Mailpit | Aucune conversion ni coupure, un `Received` de Postfix en plus, `size` un peu plus grande | Oui, EC-12 du registre et message du jalon 2 ([1.7](001-07-strategie-de-bascule-et-communication.md)) ; mesuré en [2.7](002-07-corpus-a-travers-postfix.md) |
| Réponse de fin de `DATA` donnée par Mailpit | `250 2.0.0 Ok: queued as <ID de file>` de Postfix, l'ID étant celui de la file Postfix | Oui, EC-16 et message du jalon 2 ([1.7](001-07-strategie-de-bascule-et-communication.md)) ; texte de Mailpit relevé en [2.10](002-10-recette-sur-port-d-essai.md) |
| `Message-ID` ou `Date` absents restent absents | `local_header_rewrite_clients =`, `always_add_missing_headers = no` (défaut) | — |
| Latence de 1 à 2 s | Un saut local de plus (moins d'1 s attendu) | Mesurée en [2.10](002-10-recette-sur-port-d-essai.md) |
| Jamais de rebond (DOM-04) | `soft_bounce` sur `mailpit`, rebonds sans issue | — |
| Panne de Mailpit : les expéditeurs réessaient chez eux | Postfix accepte, garde 7 jours, vide sa file au retour | Amélioration |
| Aucune notification | Avis `resource`/`software` vers `postmaster@test.mondomaine.fr` | Volontaire, visible des super administrateurs |

## Tests

Sur le banc de [2.1](002-01-installation-et-socle-sans-envoi.md), complété ici d'un conteneur Mailpit à l'empreinte épinglée, puis sur le serveur par le port 2525 pour les tests 1 à 3. Les mails à contenu imposé (tests 2 et 3) partent par `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md), jamais par `swaks --data`, qui peut modifier le contenu :
1. **60 destinataires, dont 10 en Bcc** (enveloppe seulement) : `total` de `GET /api/v1/messages` sur Mailpit augmente de 1 ; un seul ID de file Postfix ; le mail porte les 10 Bcc. Sur le serveur, un seul mail dans l'API et `bin/status.php` à 0/0.
2. **Octets inchangés** : ligne de 2000 caractères, corps `8bit`, adresse `élodie@test.mondomaine.fr` en `SMTPUTF8`. On compare le SHA-256 du brut Mailpit (`/api/v1/message/<ID>/raw`), une fois retirés les deux `Received` ajoutés, à celui du fichier envoyé.
3. **En-têtes** : mail avec `Bcc:` et `Return-Path:`, plus un mail sans `Message-ID`, ni `Date`, ni `To:`, envoyés depuis `127.0.0.1` → arrivés sans retrait ni ajout (hors `Received`). Un mail avec `Content-Length:` et `Resent-Bcc:` montre leur retrait. Même essai depuis Internet en [2.10](002-10-recette-sur-port-d-essai.md).
4. **Refus de Mailpit** : sur le banc, Mailpit avec `MP_SMTP_ALLOWED_RECIPIENTS=@test\.mondomaine\.fr$` et envoi à `x@acme.test.mondomaine.fr`.
   - On attend : `deferred` (ou `SOFTBOUNCE`), aucune ligne `status=bounced`, et aucune connexion sortante pendant le test (`tcpdump` sur le port 25).
   - Regex retirée, puis Mailpit redémarré → mail livré dans les 60 s.
   - Ce test vérifie que `-o soft_bounce=yes` ne s'applique qu'au service.
5. **Panne** (banc seulement) : Mailpit arrêté 10 min → mail `deferred` ; au redémarrage, livraison mesurée à moins de 60 s grâce au vidage. Le même test sans `ExecStartPost` montre l'attente du prochain essai.
6. **Expiration courte** (banc) : `maximal_queue_lifetime = 5m`, `bounce_queue_lifetime = 5m`, Mailpit arrêté, expéditeur externe `essai@example.net`. On attend : expiration journalisée, rebond refusé par `default_transport` (`relay=none`), double rebond jeté, aucune connexion sortante, aucun avis livré. [2.10](002-10-recette-sur-port-d-essai.md) refait ce test.

Les tests 1, 2 et 4 entrent dans la CI de [2.9](002-09-ci-de-la-configuration-postfix.md).

## Critères d'acceptation

- [ ] Service `mailpit`, réglages et script de vidage versionnés ; `postconf -n` et `postconf -M` égaux au gabarit sur le serveur.
- [ ] Mailpit écoute sur `127.0.0.1:1025`, avec `MP_SMTP_MAX_RECIPIENTS` ≥ 1000 (ou la limite réelle notée et `smtpd_recipient_limit` abaissé en [2.5](002-05-limites-et-protections.md)).
- [ ] Tests 1 à 6 verts ; capacités EHLO de Mailpit notées dans `v2/postfix/README.md`.
- [ ] Effet par service de `soft_bounce` vérifié, ou repli global décidé avec son critère de retrait.
- [ ] Écart `Content-Length` et `Resent-Bcc` inscrit au registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-15) ; EC-12 (`Received`) confirmé.

## Points d'attention

- `soft_bounce` masque les vrais refus : un `5xx` durable de Mailpit devient 7 jours de nouveaux essais. Seule la supervision de [2.8](002-08-supervision-de-la-file.md) le montre.
- Après la bascule, le `Received` de Mailpit nomme Postfix (boucle locale) comme client. L'IP de l'expéditeur d'origine n'est plus que dans le `Received` de Postfix.
- Postfix ouvre jusqu'à 20 connexions parallèles vers Mailpit (défaut de concurrence). Une rafale (Partie 8, 4.4) se mesure en [2.10](002-10-recette-sur-port-d-essai.md).
- Toute montée de version de Mailpit, interdite jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) ([D27](001-01-decisions-architecture.md)), imposerait de revérifier le point 4.
