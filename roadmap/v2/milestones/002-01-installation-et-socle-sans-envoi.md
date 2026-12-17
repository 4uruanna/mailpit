# Étape 2.1 — Installation et socle sans envoi

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md), [1.2](001-02-essais-de-faisabilite.md), [1.7](001-07-strategie-de-bascule-et-communication.md) ; Mailpit épinglé par [1.5](001-05-corpus-mime-de-reference.md) · **Taille** : M

## Objectif

Le Postfix de Debian 13 est installé sur le serveur de production, sans rien changer au service rendu. Mailpit garde le port 25 et son image épinglée. Postfix n'écoute que sur le port d'essai `2525`, avec le socle « rien ne sort » de [D8](001-01-decisions-architecture.md), versionné dans `v2/postfix/` ([D19](001-01-decisions-architecture.md)). Aucun domaine n'est encore accepté, donc tout destinataire est refusé. Chaque ligne de journal de ses services se lit dans journald.

## Existant V1

- **Port 25** : Mailpit le publie (`PublishPort=25:1025`, [Partie 1, étape 4](../../../docs/mailpit/01-podman.md#étape-4--créer-le-service-systemd-quadlet)). La [Partie 1, étape 2](../../../docs/mailpit/01-podman.md) fait arrêter tout MTA présent (`systemctl disable --now exim4 # ou postfix`). Le paquet `exim4` est donc peut-être installé mais arrêté (SMTP-01). Le courrier local du serveur (cron, `unattended-upgrades`) n'est livré nulle part.
- **Garanties** : « Mailpit … ne renvoie jamais les mails ailleurs (ce n'est donc pas un "open relay") » ([docs/mailpit.md](../../../docs/mailpit.md)). Aucun rebond. Un `swaks --server 127.0.0.1 --port 25 --to quelquun@gmail.com` lancé depuis le serveur lui-même reçoit un `5xx` après `RCPT TO` ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md#étape-5--démarrer-le-service) ; DOM-04).
- **Sans authentification** (SMTP-02), **IPv4 seulement** : pas d'`AAAA` pour `mail` ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md) ; SMTP-08).
- **Journal** : Mailpit n'écrit que les refus et les erreurs ([Partie 3](../../../docs/mailpit/03-test.md) ; SMTP-05). Debian 12 et 13 n'installent pas rsyslog : il n'y a pas de `/var/log/mail.log`.
- **Image** : `latest` avec `AutoUpdate=registry` dans la doc (SYS-01, MAINT-02). L'image est épinglée en [1.5](001-05-corpus-mime-de-reference.md), point 1.
- **Configuration Postfix** : aucune. La seule trace est l'esquisse non testée de l'inventaire Mailpit.

## Travail à réaliser

1. **Préalables.**
   - `grep -E '^(Image|AutoUpdate)=' /etc/containers/systemd/mailpit.container` doit montrer `Image=docker.io/axllent/mailpit:vX.Y.Z` et aucun `AutoUpdate`. Sinon, faire d'abord le point 1 de [1.5](001-05-corpus-mime-de-reference.md).
   - Noter `ss -ltnp` et `postqueue -p 2>&1` dans le journal de bascule (R11).
   - Sauvegarder `/etc/mailpit` et `/etc/containers/systemd`.
2. **Installation sans configuration** (risque « Postfix démarre avec la configuration Debian » du jalon) :
   ```bash
   echo 'postfix postfix/main_mailer_type select No configuration' | sudo debconf-set-selections
   sudo DEBIAN_FRONTEND=noninteractive apt-get install -y postfix
   ```
   - Le gestionnaire de paquets retire `exim4-*`, en conflit avec Postfix (à vérifier).
   - Avec « No configuration », le paquet ne crée pas de `main.cf` et Postfix ne démarre pas (à vérifier : `systemctl status postfix@-`).
   - Si `postfix` était déjà installé (variante de la Partie 1, étape 2), son `main.cf` Debian est remplacé au point 4, et le service reste arrêté jusque-là.
   - Noter la version (`postconf -d mail_version` ; 3.10 attendu, à vérifier) dans le tableau des versions de [1.1](001-01-decisions-architecture.md).
3. **Gabarit `v2/postfix/master.cf`**, copie du fichier du paquet (`/usr/share/postfix/master.cf.dist`, à vérifier) avec ces changements :
   - ligne `smtp inet … smtpd` commentée, ajout de `2525 inet n - y - - smtpd` (port d'essai, sur toutes les IPv4, jusqu'à [2.12](002-12-bascule-documentation-et-observation.md)) ;
   - services clients `smtp unix` et `relay unix` commentés. C'est un garde-fou : un mail routé par erreur vers `smtp:` ou `relay:` (par exemple `relay_transport` par défaut entre 2.2 et 2.3) reste en file avec `mail transport unavailable` au lieu de partir sur Internet (à vérifier). Le programme `smtp` reste installé : [2.3](002-03-transport-vers-mailpit-et-file.md) s'en sert pour le service `mailpit` ;
   - services d'exemple retirés (`maildrop`, `uucp`, `ifmail`, `bsmtp`, `scalemail-backend`, `mailman`) ;
   - colonne chroot laissée à la valeur Debian (`y`), sauf décision du point 6.
4. **Gabarit `v2/postfix/main.cf`**, socle de [D8](001-01-decisions-architecture.md), un commentaire d'une ligne par réglage, **toujours sur sa propre ligne** : Postfix ne connaît pas les commentaires en fin de ligne, un `#` après une valeur en fait partie (extrait) :
   ```ini
   # valeur proposée par le paquet de Debian 13 (à vérifier)
   compatibility_level = 3.6
   # nom du MX et du certificat
   myhostname = mail.mondomaine.fr
   myorigin = $myhostname
   mydestination =
   local_recipient_maps =
   alias_maps =
   alias_database =
   local_transport = error:5.1.1 aucune distribution locale
   default_transport = error:5.7.1 ce serveur n'envoie aucun mail
   # rempli en 2.2
   relay_domains =
   smtpd_relay_restrictions = reject_unauth_destination
   smtpd_recipient_restrictions =
   mynetworks = 127.0.0.0/8
   inet_interfaces = all
   inet_protocols = ipv4
   delay_warning_time = 0h
   smtpd_banner = $myhostname ESMTP
   smtpd_sasl_auth_enable = no
   biff = no
   append_dot_mydomain = no
   ```
   - `compatibility_level` : prendre la valeur que propose le paquet installé (`/usr/share/postfix/main.cf.dist`, ou le `main.cf` que génère « Internet Site » dans un conteneur jetable), jamais celle d'un tutoriel (risque 12 de l'inventaire Mailpit). `postconf -d compatibility_level` ne donne que le défaut intégré, pas le niveau recommandé (à vérifier). Les journaux `using backwards-compatible default setting` disparaissent une fois le niveau fixé.
   - Seuls `myhostname`, à partir de 2.2 le domaine de base, et en 2.4 les chemins du certificat sont propres au serveur. Ce sont des variables du gabarit, remplacées par `v2/postfix/render <valeurs> <dossier>` à partir de `values/production.env` ou `values/banc.env` (point 9). Chaque fichier de valeurs liste ses variables dans un en-tête commenté ; [2.9](002-09-ci-de-la-configuration-postfix.md) ajoute `values/ci-lent.env`.
5. **Installation des gabarits** :
   - `install -m 644` des deux fichiers rendus avec `values/production.env` dans `/etc/postfix/` ;
   - `postfix check` ne doit rien afficher ;
   - `postconf -n` doit être égal au gabarit (comparaison triée, automatisée en [2.9](002-09-ci-de-la-configuration-postfix.md)) ;
   - `systemctl enable --now postfix` ;
   - `ss -ltnp` doit montrer `master` sur `0.0.0.0:2525`, et le port `0.0.0.0:25` toujours tenu par le conteneur Mailpit.
6. **Journal.** Lancer `swaks --server 127.0.0.1 --port 2525 --to essai@test.mondomaine.fr`, puis `journalctl -u postfix@- --since -5min`. `postfix@-` est l'instance par défaut de Debian : nom d'unité à vérifier ici, comme dans les commandes de [1.7](001-07-strategie-de-bascule-et-communication.md). S'il diffère, il est corrigé dans 1.7, [2.8](002-08-supervision-de-la-file.md), [2.10](002-10-recette-sur-port-d-essai.md) et [2.12](002-12-bascule-documentation-et-observation.md). On doit voir `postfix/smtpd[…]: connect from localhost[127.0.0.1]` et `NOQUEUE: reject: RCPT from …: 554 5.7.1 …: Relay access denied`.
   - Si les lignes de `smtpd`, service chrooté, manquent (pas de `/dev/log` dans le chroot sans rsyslog, à vérifier), passer la colonne chroot à `n` dans tout le `master.cf` (défaut de Postfix hors Debian) plutôt qu'installer rsyslog. Autre repli, à comparer : `maillog_file` (Postfix ≥ 3.4, service `postlog` du `master.cf`), au prix d'un fichier à faire tourner.
   - Ce choix est reporté dans `v2/postfix/README.md` et signalé à l'essai E2 de [1.2](001-02-essais-de-faisabilite.md) : si la colonne chroot passe à `n`, E2 est joué avec ce `master.cf`.
7. **Courrier local.** `printf 'Subject: essai\n\ncorps\n' | /usr/sbin/sendmail root` : l'adresse devient `root@mail.mondomaine.fr`, que rien n'accepte. Elle est refusée par `default_transport`, avec une ligne `status=bounced`, `relay=none` (à vérifier). Le rebond lui-même n'a pas d'issue et il est jeté ([2.3](002-03-transport-vers-mailpit-et-file.md)). Rien ne sort.
   - Les sources connues reçoivent une adresse du domaine de test : `MAILTO=serveur@test.mondomaine.fr` pour cron, `Unattended-Upgrade::Mail` pour `unattended-upgrades`. Ce courrier entre alors dans Mailpit comme mail « non attribué », visible des super administrateurs. Une source dont le courrier ne sert à rien reçoit plutôt `MAILTO=""`.
   - La mesure `status=bounced` de [1.7](001-07-strategie-de-bascule-et-communication.md) doit donc compter à part les lignes `relay=none` de ce courrier local, et les expliquer une à une. Les commandes sont dans [2.8](002-08-supervision-de-la-file.md) et [2.12](002-12-bascule-documentation-et-observation.md).
   - Si le nom du MX est aussi le domaine de base (cas de la Proposition 3 de [organisations-equipes-membres.md](../../../docs/propositions/organisations-equipes-membres.md)), `root@$myhostname` serait relayé vers Mailpit. `myorigin` prend alors un nom non relayé (`localhost.invalid`, à décider).
8. **`v2/postfix/README.md`** : installation (points 2 à 5), rôle de chaque réglage, commandes de contrôle (`postfix check`, `postconf -n`, `postqueue -p`, `journalctl`). Le tutoriel V1 n'est corrigé qu'en [2.12](002-12-bascule-documentation-et-observation.md).
9. **Banc local** `v2/postfix/banc/` (fichier Compose), réseau `192.0.2.0/24` (plage de documentation) :
   - conteneur `postfix` : `debian:trixie` épinglé par empreinte, paquet installé comme au point 2, configuration rendue avec `values/banc.env` (nom d'hôte, certificat autosigné, journal sur la sortie standard) ;
   - conteneur `exterieur` (`192.0.2.20`, hors `mynetworks`) avec `swaks` et `tcpdump` : il joue « Internet ».

   Les étapes suivantes y ajoutent leurs conteneurs : Mailpit épinglé ([2.3](002-03-transport-vers-mailpit-et-file.md)), Mailpit de préproduction ([2.6](002-06-chaine-de-preproduction.md)), capture ([2.7](002-07-corpus-a-travers-postfix.md)). [2.9](002-09-ci-de-la-configuration-postfix.md) le branche en CI. Les tests ci-dessous y sont joués avant de l'être sur le serveur.

## Comportements à préserver

| V1 (Mailpit) | V2 après 2.1 | Écart |
|---|---|---|
| Rien ne sort du serveur, aucun rebond (DOM-04, C-SMTP) | Transports `error`, aucun client `smtp`/`relay` dans `master.cf`, restrictions sans `permit_mynetworks` | — |
| Même `127.0.0.1` ne peut pas relayer ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md#étape-5--démarrer-le-service)) | `reject_unauth_destination` seul, `mynetworks` limité à la boucle locale | — |
| Aucune authentification (SMTP-02) | `smtpd_sasl_auth_enable = no` | — |
| IPv4 seulement (SMTP-08) | `inet_protocols = ipv4` | — |
| Port 25 servi par Mailpit (SMTP-01) | Inchangé jusqu'à [2.12](002-12-bascule-documentation-et-observation.md) | — |
| Bannière au nom interne de Mailpit, non documentée (C-SMTP) | `220 mail.mondomaine.fr ESMTP` à partir de [2.12](002-12-bascule-documentation-et-observation.md) | Oui, communiqué ([1.7](001-07-strategie-de-bascule-et-communication.md)), EC-16 (réponses de session) au registre de [1.3](001-03-specification-du-contrat-v1.md) |
| Journal limité aux refus et erreurs (SMTP-05) | Chaque connexion, chaque ID de file, chaque livraison | Amélioration |
| Courrier local livré nulle part | Refusé sans sortir, ou envoyé au domaine de test | Volontaire |

## Tests

Sur le serveur, port d'essai, joués à la main et notés dans le journal de bascule :
- `swaks --server 127.0.0.1 --port 2525 --to essai@test.mondomaine.fr` → `554 5.7.1` au `RCPT TO` (aucun domaine accepté ; le code passe à `550` en [2.2](002-02-domaines-acceptes.md)) ;
- même chose vers `quelquun@gmail.com`, avec `--from root@localhost` et `--ehlo localhost` → refus : la boucle locale ne relaie pas ;
- `postqueue -p` → `Mail queue is empty` ;
- point 7 : une ligne `relay=none`. Pendant le test, `tcpdump -ni any 'tcp[tcpflags] == tcp-syn and dst port 25'` ne montre aucune connexion sortante ;
- `postconf soft_bounce` → `no`, et `postconf -n` égal au gabarit ;
- non-régression V1 : les deux `swaks` de la [Partie 1, étape 5](../../../docs/mailpit/01-podman.md#étape-5--démarrer-le-service), sur le port 25, donnent toujours `250` et `5xx`.

Ces scénarios sont écrits sous une forme rejouable (commande, code attendu) que [2.9](002-09-ci-de-la-configuration-postfix.md) automatise dans un conteneur Debian 13.

## Critères d'acceptation

- [ ] `v2/postfix/main.cf`, `master.cf`, `render`, `values/` et `README.md` sont versionnés. `postfix check` est muet et `postconf -n` est égal au gabarit sur le serveur.
- [ ] Le banc local démarre par une seule commande et rejoue les tests ci-dessous avec les mêmes codes que le serveur.
- [ ] `ss -ltnp` montre Postfix seulement sur `0.0.0.0:2525`, et Mailpit toujours sur `0.0.0.0:25`, image épinglée.
- [ ] Tous les tests ci-dessus sont verts, avec leurs sorties dans le journal de bascule.
- [ ] Les lignes de `smtpd` sont lisibles dans journald. Le choix du chroot est écrit dans le README et signalé à [1.2](001-02-essais-de-faisabilite.md).
- [ ] Version de Postfix, `compatibility_level` et nom d'unité notés dans [1.1](001-01-decisions-architecture.md), avec leur statut passé de « à vérifier » à vérifié.

## Points d'attention

- Lancer `apt-get install postfix` sans le choix debconf préalable propose « Internet Site ». Postfix démarre alors avec la configuration Debian, qui contient `permit_mynetworks`, et il échoue sur le port 25 déjà pris.
- Le port d'essai écoute sur toutes les IPv4, car [2.10](002-10-recette-sur-port-d-essai.md) l'ouvre temporairement à Internet (ufw, box). Avec ufw actif, ou derrière la box, il reste fermé jusque-là. Sur un VPS sans ufw (défaut de Debian), il est joignable dès cette étape : c'est sans risque, puisqu'il porte déjà la configuration verrouillée du futur port 25. Un mail accepté avant [2.3](002-03-transport-vers-mailpit-et-file.md) attend simplement en file (`postqueue -p`).
- Le défaut Postfix de `smtpd_relay_restrictions` (`permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination`) répondrait `4xx` et ferait relayer `mynetworks`. Le gabarit doit donc toujours le surcharger : [2.9](002-09-ci-de-la-configuration-postfix.md) le vérifie.
- Une mise à jour de Debian peut proposer un nouveau `main.cf` ou `master.cf`. On garde la version installée, puis on compare au gabarit.
