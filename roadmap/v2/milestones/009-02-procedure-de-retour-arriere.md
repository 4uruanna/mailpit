# Étape 9.2 — Procédure de retour arrière

> **Jalon** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) · **Dépend de** : [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), [8.3](008-03-transport-lmtp-et-file.md), [8.4](008-04-tls-et-certbot.md), [8.8](008-08-supervision-de-la-file.md), [8.9](008-09-ci-de-la-configuration-postfix.md) (scénario `retour`), [7.8](007-08-refus-archive-et-commandes.md), [2.2](002-02-reception-v1-sur-la-machine.md), [1.7](001-07-strategie-de-bascule-et-communication.md) ; répétée et chronométrée avant le go de [9.3](009-03-bascule-de-production.md) · **Taille** : M

## Objectif

Une procédure écrite, répétée et chronométrée **avant** la bascule rend le port 25 à Mailpit, avec son TLS et sa regex de destinataires, et relance le relais PHP, sans perdre de mail. Postfix cesse d'abord d'écouter, et Mailpit reprend le port aussitôt, sans attendre que la file de Postfix soit vide. Les mails déjà dans la file du relais Elixir y restent et sont relayés. La file de Postfix est vidée ensuite vers le relais Elixir s'il fonctionne ; sinon Postfix la garde, sans écouter, jusqu'à la réparation. En dernier recours seulement, un transport de vidange la livre à Mailpit (`127.0.0.1:1025`). La procédure reste applicable jusqu'au retrait de [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md), tant que le crochet Certbot copie le certificat pour Mailpit ([8.4](008-04-tls-et-certbot.md)).

## Existant V1

L'état à retrouver est celui des Parties 1, 4 et 7, tel que [6.5](006-05-bascule-de-production.md) l'a laissé :

- **Quadlet** `/etc/containers/systemd/mailpit.container` ([Partie 1](../../../docs/mailpit/01-podman.md)) : `PublishPort=25:1025`, `PublishPort=127.0.0.1:8025:8025`, `Volume=/etc/mailpit/certs:/certs:ro`, `Network=mailpit.network`.
- **`/etc/mailpit/mailpit.env`** : `MP_SMTP_ALLOWED_RECIPIENTS` (regex tenue à la main, [Partie 1, « Plusieurs domaines »](../../../docs/mailpit/01-podman.md#plusieurs-domaines)) ; `MP_SMTP_TLS_CERT=/certs/fullchain.pem` et `MP_SMTP_TLS_KEY=/certs/privkey.pem`.
- **Relais PHP** ([Partie 7](../../../docs/mailpit/07-relay.md)) : Quadlet `mailpit-relay.container`, `/etc/mailpit/relay.env` et le drop-in `mailpit-relay.container.d/` de [6.5](006-05-bascule-de-production.md) (API Phoenix par résolution locale, jeton `php-prod`). Il relaie tout mail de Mailpit sans tag `relayed`.
- **Crochet** `/usr/local/bin/mailpit-cert-deploy.sh` ([Partie 4](../../../docs/mailpit/04-tls.md)), réécrit en [8.4](008-04-tls-et-certbot.md) sous le même nom : copie vers `/etc/mailpit/certs`, redémarrage de Mailpit seulement si son Quadlet contient `PublishPort=25:1025`, puis `postfix reload` si Postfix tourne.
- **ufw** ([Partie 7](../../../docs/mailpit/07-relay.md)) : `ufw route allow proto tcp to 10.89.25.0/24 port 1025 comment 'Mailpit SMTP (reseau mailpit)'`, plus les règles sortantes du relais.
- **Contrôles** ([Partie 5](../../../docs/mailpit/05-maintenance.md#vérifier-létat-du-service)) : `ss -ltnp` montre `0.0.0.0:25` et `127.0.0.1:8025` ; un destinataire hors domaine est refusé en 5xx ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md)).
- **Pas de procédure de retour arrière en V1** : sans file avant Mailpit, rien n'était à vider.

## Travail à réaliser

1. **Rédiger** `v2/postfix/retour-arriere.md` : préalables, déclencheurs, étapes, contrôles, avec une case et une heure par ligne. Ce fichier est recopié dans le journal de bascule (R11) le jour où il sert.
2. **Kit de retour**, préparé au J-1 de [9.3](009-03-bascule-de-production.md) dans `/root/retour-jalon-9/` (`chmod 700`) :
   - copies d'avant la bascule de `mailpit.container`, `mailpit.env` (TLS), `mailpit-relay.container` et de son drop-in ;
   - sortie de `sudo ufw status numbered` avant la bascule ;
   - empreintes des images de Mailpit ([D27](001-01-decisions-architecture.md)) et `localhost/mailpit-relay:latest`.

   Au J-1, avant le go, un script `verifie-kit.sh` (nom proposé), rangé avec `retour-arriere.md`, vérifie le kit : empreintes SHA-256 des copies égales à celles des fichiers en place, sortie d'ufw présente, images présentes (`podman image exists`). Sa sortie est jointe au journal ([R12](001-07-strategie-de-bascule-et-communication.md)). [9.4](009-04-observation-et-vidange.md) y range les Quadlets des relais PHP qu'elle arrête. Le kit est détruit en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md).
3. **Préalables vérifiés chaque semaine jusqu'à 9.5** (contrôle écrit dans `v2/postfix/README.md` par [9.6](009-06-documentation-de-la-reception.md)) : la date de fin de `/etc/mailpit/certs/fullchain.pem` (`openssl x509 -noout -enddate -in …`) est égale à celle de `/etc/letsencrypt/live/mail.mondomaine.fr/fullchain.pem` ; les images du kit sont présentes (`podman image exists`) ; `php-prod` figure dans la ligne `[auth] jetons du relais acceptés`.
4. **Déclencheurs**, ceux du jalon 9 dans [1.7](001-07-strategie-de-bascule-et-communication.md) : un mail accepté par Postfix absent de l'API après 15 minutes ; une ligne `status=bounced` ou `status=expired` hors `relay=none` ; une livraison hors des transports internes ; un test anti-relais rouge ; un écart de parité ou un refusé inexpliqués ; des `452` répétés ; un mail `deferred` depuis plus d'1 h sans cause comprise. La décision revient à l'exploitant (R2) ; elle est notée au journal avec l'heure.
5. **Procédure**. Chaque étape a son contrôle ; on ne passe à la suivante qu'avec le résultat attendu, sauf pour l'étape 8, menée en parallèle des contrôles qui la suivent.

   | # | Commande | Attendu |
   |---|---|---|
   | 1 | `sudo amnesic-relay status` ; `cat /run/amnesic/postfix-queue.json` ; `sudo postqueue -p \| tail -1` | état initial noté au journal |
   | 2 | `sudo postconf -e 'master_service_disable = smtp/inet'` puis `sudo postfix reload` (paramètre disponible depuis Postfix 2.6, forme `smtp/inet` à vérifier ; repli : `sudo postconf -M# smtp/inet`, Postfix ≥ 2.11) | `sudo ss -ltn \| grep ':25 '` vide : plus aucune connexion acceptée, les expéditeurs réessaieront |
   | 3 | `mailpit.container` du kit remis, en gardant `PublishPort=127.0.0.1:1025:1025` ; `MP_SMTP_ALLOWED_RECIPIENTS` de `mailpit.env` remplacée par la sortie de `regex-mailpit.sh` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)), ou gardée telle que dans le kit si PostgreSQL ne répond pas (le script le lit par `psql`) ; `sudo systemctl daemon-reload && sudo systemctl restart mailpit` | `active (running)` ; la regex accepte aussi les domaines déclarés depuis la bascule. Avec la regex du kit, Mailpit les refuse en 5xx : elle est remplacée dès que PostgreSQL répond |
   | 4 | si [9.4](009-04-observation-et-vidange.md) l'a arrêté : Quadlet et drop-in du relais PHP remis depuis le kit, `daemon-reload` ; `sudo systemctl start mailpit-relay` | ligne de démarrage avec `API=https://api.mondomaine.fr` et les 4 premiers caractères de `php-prod` |
   | 5 | `sudo RENEWED_LINEAGE=/etc/letsencrypt/live/mail.mondomaine.fr /usr/local/bin/mailpit-cert-deploy.sh` | sans erreur : le crochet de 8.4 sert cet état tel quel |
   | 6 | `sudo ufw delete allow 25/tcp` (règle de 9.3) | `sudo ufw status numbered` identique à la copie du kit ; règle routée vers `10.89.25.0/24` port 1025 présente |
   | 7 | `sudo ss -ltnp \| grep -E ':(25\|1025\|8025) '` | `0.0.0.0:25`, `127.0.0.1:1025` et `127.0.0.1:8025` |
   | 8 | si le relais Elixir fonctionne : `sudo postqueue -f`, puis suivre la file pendant les étapes 9 à 13, sans les retarder | `pending` à 0 pour `amnesic` dans `/run/amnesic/postfix-queue.json`. Un mail en attente pour `amnesic_preprod` ne bloque rien. Sinon, la file reste dans Postfix (point 6) |
   | 9 | `swaks --server 127.0.0.1 --port 25 --to "${TO:?…}" --tls` ; puis `--to quelquun@gmail.com` | accepté ; refus 5xx après `RCPT TO` |
   | 10 | `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr </dev/null` | `CN=mail.mondomaine.fr`, `Verify return code: 0 (ok)` |
   | 11 | depuis l'extérieur : `swaks --server mail.mondomaine.fr --to "${TO:?…}"`, puis un vrai mail Gmail ([Partie 3](../../../docs/mailpit/03-test.md)) | arrivés dans l'API (`enregistré par l'API` dans `journalctl -u mailpit-relay`) |
   | 12 | `sudo podman exec mailpit-relay php /app/bin/status.php` quelques minutes plus tard ; page Statut | 0/0 ; `php-prod` « Connecté » |
   | 13 | `sudo amnesic-relay status`, répété | 0 en attente : la file du relais est relayée à l'API. Le relais n'est jamais arrêté |

   Une fois la file de Postfix vide pour `amnesic` (un mail de préproduction encore en attente reste dans `/var/spool/postfix`) : `sudo systemctl disable --now postfix`, `master_service_disable` gardé, puis `sudo apt-mark hold postfix postfix-pgsql` (sans effet pendant la fenêtre de 9.4, où ils sont déjà retenus) et `apt-mark showhold` noté au journal. Le relais Elixir reste en service : il finit sa file, puis sert au rejeu des mails reçus depuis 9.3, car ses commandes s'adressent au relais en marche ([7.8](007-08-refus-archive-et-commandes.md)). La page Statut montre donc deux relais « Connecté ».
6. **Si la file de Postfix ne se vide pas** : la cause est presque toujours le relais Elixir (arrêté, base indisponible, file pleine). On le répare d'abord. On ne supprime jamais un mail de la file ([D8](001-01-decisions-architecture.md)). En attendant, Postfix garde sa file dans `/var/spool/postfix` sans écouter, et Mailpit reçoit les nouveaux mails. **En dernier recours seulement**, si la réparation n'aboutit pas avant la décision du décideur :
   - service temporaire ajouté à `master.cf`, avec les protections de l'ancien service `mailpit` : `vidange unix - - y - - smtp -o syslog_name=postfix/vidange -o soft_bounce=yes -o smtp_tls_security_level=none -o disable_mime_output_conversion=yes -o smtp_line_length_limit=0` (colonne chroot alignée sur [8.1](008-01-installation-et-socle-sans-envoi.md), noms d'options à vérifier). Ni STARTTLS, ni conversion 8 bits → quoted-printable, ni coupure des lignes longues : Mailpit reçoit les octets de l'expéditeur, comme la parité l'exige ;
   - `sudo postconf -e 'vidange_destination_recipient_limit = $smtpd_recipient_limit'` (1000, [8.5](008-05-limites-et-protections.md)) : ce réglage est lu dans `main.cf`, pas en `-o`. Avec le défaut de 50, un mail à plus de 50 destinataires deviendrait plusieurs mails Mailpit aux `Bcc` partiels ;
   - avant de changer `relay_transport`, trois vérifications : `/etc/mailpit/mailpit.env` contient `MP_SMTP_MAX_RECIPIENTS=1000`, sinon on l'ajoute et on redémarre Mailpit (défaut de 100, SMTP-07, comme `mailpit-preprod.env` en [2.6](002-06-preproduction-sur-la-machine.md)) ; `swaks --server 127.0.0.1 --port 1025 --quit-after EHLO` montre `8BITMIME` et `SMTPUTF8` ; la bannière de Mailpit n'est pas `mail.mondomaine.fr`, sinon Postfix reporte la livraison sans fin (« loops back to myself », à vérifier) ;
   - `sudo postconf -e 'relay_transport = vidange:[127.0.0.1]:1025'`, `sudo postfix reload`, puis `sudo postsuper -r ALL` et `sudo postqueue -f` pour que les mails déjà `deferred` prennent le nouveau transport (à vérifier) ;
   - la table `transport` garde `preprod.test.mondomaine.fr` sur `amnesic_preprod` : les mails de préproduction attendent leur relais, ils ne vont jamais dans le Mailpit de production ;
   - contrôle : `postqueue -p` vide pour le transport de production, mails dans Mailpit puis dans l'API par le relais PHP, avec un ID de Mailpit ; aucune ligne `status=bounced` ;
   - remise en état par un nouveau rendu de `v2/postfix/render` : service `vidange` et `vidange_destination_recipient_limit` retirés, `relay_transport` d'origine.
7. **Communication** : message « incident » de [1.7](001-07-strategie-de-bascule-et-communication.md) aux publics concernés. Ensuite : analyse au journal, correctif, recette partielle ([9.1](009-01-recette-de-bout-en-bout.md)), nouvelle bascule avec un nouveau go.
8. **Répétition chronométrée**, avant le go de [9.3](009-03-bascule-de-production.md), sur une VM Debian 13 jetable qui reproduit la machine : Quadlets des Parties 1 et 7, PostgreSQL avec les bases `amnesic` (vue `postfix_accepted_domains`) et `amnesic_relay`, Postfix rendu depuis `v2/postfix`, relais Elixir, fausse API d'enregistrement de [1.5](001-05-corpus-mime-de-reference.md). On y joue :
   - la séquence du J0 de 9.3 ;
   - un incident : relais Elixir arrêté et 20 mails dans la file de Postfix ;
   - le retour arrière complet, transport de vidange compris ; puis une seconde fois avec le relais réparé et la file vidée vers lui. Dans les deux cas, Mailpit tient le port 25 avant que la file soit vide. L'étape 2 y vérifie la forme `smtp/inet` (port 25 fermé) ;
   - par le transport de vidange, un mail à 60 destinataires et un mail `8bit` avec une ligne de 2000 caractères : chacun arrive en un seul mail Mailpit, brut identique à l'envoi hors `Received` (SHA-256) ;
   - un redémarrage de la VM (étape 5.4 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md)) : services repartis, mail en attente livré sans geste manuel.

   On compte les mails injectés et les mails arrivés dans la fausse API. La durée mesurée va au dossier de go et dans l'annonce (durée de coupure possible).

## Comportements à préserver

| Comportement | V1 | Après retour arrière | Décision |
|---|---|---|---|
| Mailpit sur 25, STARTTLS, regex | oui | fichiers du kit ; regex rendue par `regex-mailpit.sh`, ou celle du kit tant que PostgreSQL ne répond pas | à retrouver, domaines déclarés depuis la bascule compris |
| Crochet qui redémarre Mailpit | oui | crochet de 8.4, inchangé | sinon certificat expiré sans bruit |
| Règle ufw routée vers `10.89.25.0/24:1025` | présente | gardée jusqu'à 9.5 | à retrouver |
| Mails reçus depuis 9.3 | — | gardent leur ID de 26 caractères et le `Received` de Postfix | différence assumée, sans effet sur l'API |
| Aucun mail perdu | — | files vidées avant tout arrêt, ou gardées sur disque | obligatoire ([D8](001-01-decisions-architecture.md)) |

## Tests

- **Exercice sur table** de [1.7](001-07-strategie-de-bascule-et-communication.md), avant [9.1](009-01-recette-de-bout-en-bout.md) : lecture de la procédure, rôles, déclencheurs.
- **Répétition sur VM** (point 8) : zéro mail perdu, durée notée.
- **Banc de CI** : scénario `retour` ajouté à `v2/postfix/tests/` ([8.9](008-09-ci-de-la-configuration-postfix.md)), avec un conteneur Mailpit à l'image épinglée comme cible. Il désactive le service d'écoute du gabarit en vigueur, puis recharge : port fermé. Ce service est `2525/inet` jusqu'au J0 de [9.3](009-03-bascule-de-production.md), puis `smtp/inet` ; il suit le gabarit, jamais écrit en dur, comme le port des autres scénarios ([8.9](008-09-ci-de-la-configuration-postfix.md)), et change avec la PR du gabarit. Un mail en file, relais arrêté, est livré à Mailpit par le transport de vidange ; la file finit vide, sans rebond. La syntaxe de `master_service_disable` et la reprise des mails `deferred` sont donc vérifiées en CI. La forme `smtp/inet` de l'étape 2 l'est sur la VM du point 8 (séquence du J0, puis retour arrière). Le scénario est retiré en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md).

## Critères d'acceptation

- [ ] `v2/postfix/retour-arriere.md` existe.
- [ ] Répétition sur VM faite en suivant seulement ce fichier ([R12](001-07-strategie-de-bascule-et-communication.md)) : 20 mails injectés, 20 arrivés, dans les deux variantes ; durée notée au dossier de go.
- [ ] Le scénario `retour` est vert en CI.
- [ ] Kit présent sur la machine et `verifie-kit.sh` vert avant le J0 de 9.3.
- [ ] Le relais Elixir démarre même quand Postfix est arrêté (`ExecStartPost=-`), et Mailpit démarre sans Postfix.
- [ ] Contrôle hebdomadaire du certificat copié écrit dans `v2/postfix/README.md`.

## Points d'attention

> ⚠️ L'`ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready unix:/var/spool/postfix/private/amnesic-relay/lmtp` des Quadlets du relais ([8.3](008-03-transport-lmtp-et-file.md)) garde son préfixe `-` : sans lui, le relais ne démarrerait pas quand Postfix est arrêté.

- **Coupure du port 25** entre les étapes 2 et 3 : quelques minutes, sans attendre la file de Postfix. Les serveurs expéditeurs réessaient ; les CI qui envoient pendant ce temps voient un `wait` plus long.
- **Redémarrage intempestif de Postfix** (mise à jour, redémarrage de la machine) : `systemctl disable` et `master_service_disable` restent en place tous les deux, et `postfix` et `postfix-pgsql` sont retenus (`apt-mark hold`, reposé au point 5 si la clôture de 9.4 l'a levé). Le comportement de `deb-systemd-invoke` sur une unité désactivée est à vérifier.
- **`postconf -e` pendant l'incident** : la configuration s'écarte du gabarit. L'écart est noté au journal et résorbé par un rendu avant toute nouvelle bascule.
- **Préproduction après le retour** : la regex accepte un niveau de sous-domaine. Les mails à `preprod.test.mondomaine.fr` arrivent donc dans le Mailpit de production, « non attribués », comme en V1, et la chaîne de [8.6](008-06-chaine-de-preproduction.md) n'est plus alimentée. On le signale avec le message « incident ».
- **Rejeu après le retour** : un mail reçu depuis 9.3 se rejoue par `amnesic-relay resend`, relais en marche, tant que son archive le garde ; un mail reçu avant 9.3, par `replay.php` depuis Mailpit ([6.1](006-01-preparation-de-la-v1.md)).
- **Box** : inchangée (25 → 25) dans les deux sens de la bascule.
