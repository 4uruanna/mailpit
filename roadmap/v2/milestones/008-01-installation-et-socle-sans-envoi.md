# Étape 8.1 — Installation et socle sans envoi

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md), [1.2](001-02-essais-de-faisabilite.md), [1.7](001-07-strategie-de-bascule-et-communication.md) ; [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) et [2.2](002-02-reception-v1-sur-la-machine.md) (machine, réception V1 sur la machine) ; [2.5](002-05-sauvegardes-hors-de-la-maison.md) pour le fragment de sauvegarde ; Mailpit épinglé par [1.5](001-05-corpus-mime-de-reference.md) · **Taille** : M

## Objectif

Le Postfix de Debian 13 est installé sur la machine à la maison ([D4](001-01-decisions-architecture.md)), sans rien changer au service rendu. Mailpit garde le port 25 et son image épinglée. Postfix n'écoute que sur le port d'essai `2525`, avec le socle « rien ne sort » de [D8](001-01-decisions-architecture.md), versionné dans `v2/postfix/` ([D19](001-01-decisions-architecture.md)). Aucun domaine n'est encore accepté, donc tout destinataire est refusé. Chaque ligne de journal de ses services se lit dans journald. Sa configuration entre dans la sauvegarde de la machine par un fragment d'`amnesic-backup` ([D26](001-01-decisions-architecture.md)).

## Existant V1

- **Port 25** : Mailpit le publie (`PublishPort=25:1025`, [Partie 1, étape 4](../../../docs/mailpit/01-podman.md#étape-4--créer-le-service-systemd-quadlet)), sur la machine depuis [2.2](002-02-reception-v1-sur-la-machine.md). La [Partie 1, étape 2](../../../docs/mailpit/01-podman.md#étape-2--vérifier-que-le-port-25-est-libre) fait arrêter tout MTA présent (`systemctl disable --now exim4 # ou postfix`). Le paquet `exim4` est donc peut-être installé mais arrêté (SMTP-01). Le courrier local de la machine (cron, `unattended-upgrades`) n'est livré nulle part.
- **Garanties** : « Mailpit … ne renvoie jamais les mails ailleurs (ce n'est donc pas un "open relay") » ([docs/mailpit.md](../../../docs/mailpit.md)). Aucun rebond. Un `swaks --server 127.0.0.1 --port 25 --to quelquun@gmail.com` lancé depuis la machine elle-même reçoit un `5xx` après `RCPT TO` ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md#étape-5--démarrer-le-service) ; DOM-04).
- **Sans authentification** (SMTP-02), **IPv4 seulement** : pas d'`AAAA` pour `mail` ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md) ; SMTP-08).
- **Journal** : Mailpit n'écrit que les refus et les erreurs ([Partie 3](../../../docs/mailpit/03-test.md) ; SMTP-05). Debian 13 n'installe pas rsyslog : il n'y a pas de `/var/log/mail.log`.
- **Image** : `latest` avec `AutoUpdate=registry` dans la doc (SYS-01, MAINT-02). L'image est épinglée en [1.5](001-05-corpus-mime-de-reference.md), point 1.
- **Configuration Postfix** : aucune. La seule trace est l'esquisse non testée de l'inventaire Mailpit.

## Travail à réaliser

1. **Préalables.**
   - `grep -E '^(Image|AutoUpdate)=' /etc/containers/systemd/mailpit.container` doit montrer `Image=docker.io/axllent/mailpit:vX.Y.Z` et aucun `AutoUpdate`. Sinon, faire d'abord le point 1 de [1.5](001-05-corpus-mime-de-reference.md).
   - Noter `ss -ltnp` et `postqueue -p 2>&1` dans le journal du jalon (modèle de R11, [1.7](001-07-strategie-de-bascule-et-communication.md)).
   - Sauvegarder `/etc/mailpit` et `/etc/containers/systemd`.
2. **Installation sans configuration** (risque « Postfix démarre avec la configuration Debian » du jalon) :
   ```bash
   echo 'postfix postfix/main_mailer_type select No configuration' | sudo debconf-set-selections
   sudo DEBIAN_FRONTEND=noninteractive apt-get install -y postfix
   ```
   - Le gestionnaire de paquets retire `exim4-*`, en conflit avec Postfix (à vérifier).
   - Avec « No configuration », le paquet ne crée pas de `main.cf` et Postfix ne démarre pas (à vérifier : `systemctl status postfix`).
   - Si `postfix` était déjà installé (variante de la Partie 1, étape 2), son `main.cf` Debian est remplacé au point 4, et le service reste arrêté jusque-là.
   - Noter la version (`postconf -d mail_version` ; 3.10 attendu, à vérifier) dans le tableau des versions de [1.1](001-01-decisions-architecture.md). Le paquet `postfix-pgsql` vient en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).
3. **Gabarit `v2/postfix/master.cf`**, copie du fichier du paquet (`/usr/share/postfix/master.cf.dist`, à vérifier) avec ces changements :
   - ligne `smtp inet … smtpd` commentée, ajout de `2525 inet n - y - - smtpd -o max_use=1` (port d'essai, sur toutes les IPv4, jusqu'à la bascule de [9.3](009-03-bascule-de-production.md), où la ligne du port 25 porte la même option). `max_use=1` donne un processus neuf à chaque connexion : un domaine ajouté ou retiré est vu à la connexion suivante ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), point 4 ; mesuré par E8 de [1.2](001-02-essais-de-faisabilite.md)) ;
   - services clients `smtp unix` et `relay unix` commentés. C'est un garde-fou : un mail routé par erreur vers `smtp:` ou `relay:` (par exemple `relay_transport` par défaut entre 8.2 et 8.3) reste en file avec `mail transport unavailable` au lieu de partir sur Internet (à vérifier). Le programme `lmtp` reste : [8.3](008-03-transport-lmtp-et-file.md) s'en sert pour les services `amnesic` et `amnesic_preprod` ;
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
   # rempli en 8.2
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
   - Seuls `myhostname`, à partir de 8.2 le domaine de base, et en [8.4](008-04-tls-et-certbot.md) les chemins du certificat sont propres à la machine. Ce sont des variables du gabarit, remplacées par `v2/postfix/render <valeurs> <dossier>` à partir de `values/production.env` ou `values/banc.env` (point 10). Chaque fichier de valeurs liste ses variables dans un en-tête commenté ; [8.9](008-09-ci-de-la-configuration-postfix.md) ajoute `values/ci-lent.env`.
5. **Installation des gabarits** :
   - `install -m 644` des deux fichiers rendus avec `values/production.env` dans `/etc/postfix/` ;
   - `postfix check` ne doit rien afficher ;
   - `postconf -n` doit être égal au gabarit (comparaison triée, automatisée en [8.9](008-09-ci-de-la-configuration-postfix.md)) ;
   - alerte de [2.7](002-07-supervision-et-coupures.md) : drop-in `/etc/systemd/system/postfix.service.d/alert.conf` (section `[Unit]`, ligne `OnFailure=amnesic-alert@%n.service`), versionné dans `v2/postfix/`, puis `systemctl daemon-reload`. Il vise l'unité qui fait tourner `master` (point 6) ;
   - `systemctl enable --now postfix` ;
   - `ss -ltnp` doit montrer `master` sur `0.0.0.0:2525`, et le port `0.0.0.0:25` toujours tenu par le conteneur Mailpit.
6. **Journal.** Lancer `swaks --server 127.0.0.1 --port 2525 --to essai@test.mondomaine.fr`, puis `journalctl -u postfix --since -5min`. Sur Debian 13, l'unité de l'instance par défaut est `postfix.service` ; l'ancien nom `postfix@-` a disparu avec le paquet 3.9.1-7 (numéro exact à vérifier ici). On doit voir `postfix/smtpd[…]: connect from localhost[127.0.0.1]` et `NOQUEUE: reject: RCPT from …: 554 5.7.1 …: Relay access denied`.
   - Si les lignes de `smtpd`, service chrooté, manquent (pas de `/dev/log` dans le chroot sans rsyslog, à vérifier), passer la colonne chroot à `n` dans tout le `master.cf` (défaut de Postfix hors Debian) plutôt qu'installer rsyslog. Autre repli, à comparer : `maillog_file` (Postfix ≥ 3.4, service `postlog` du `master.cf`), au prix d'un fichier à faire tourner.
   - Ce choix est reporté dans `v2/postfix/README.md` et signalé aux essais E2 et E8 de [1.2](001-02-essais-de-faisabilite.md) : si la colonne chroot passe à `n`, ils sont joués avec ce `master.cf`.
7. **Courrier local.** `printf 'Subject: essai\n\ncorps\n' | /usr/sbin/sendmail root` : l'adresse devient `root@mail.mondomaine.fr`, que rien n'accepte. Elle est refusée par `default_transport`, avec une ligne `status=bounced`, `relay=none` (à vérifier). Le rebond lui-même n'a pas d'issue et il est jeté ([8.3](008-03-transport-lmtp-et-file.md)). Rien ne sort.
   - Les sources connues (cron, `unattended-upgrades`) gardent leur destinataire jusqu'à la bascule : leur courrier est refusé ainsi, sans sortir. Une fois le relais de production en service ([9.3](009-03-bascule-de-production.md)), elles peuvent recevoir une adresse du domaine de test (`MAILTO=serveur@test.mondomaine.fr`, `Unattended-Upgrade::Mail`) : ce courrier entre alors dans l'API comme mail « non attribué », visible des super administrateurs. Une source dont le courrier ne sert à rien reçoit plutôt `MAILTO=""`.
   - La mesure des rebonds de [1.7](001-07-strategie-de-bascule-et-communication.md) compte donc à part les lignes `relay=none` de ce courrier local, et les explique une à une ([8.8](008-08-supervision-de-la-file.md)).
   - Si le nom du MX est aussi le domaine de base (cas de la Proposition 3 de [organisations-equipes-membres.md](../../../docs/propositions/organisations-equipes-membres.md)), `root@$myhostname` serait relayé vers le relais. `myorigin` prend alors un nom non relayé (`localhost.invalid`, à décider).
8. **Port d'essai fermé.** Ni la box ([2.3](002-03-box-dns-et-resolution-locale.md)) ni le pare-feu de la machine ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) ne laissent passer `2525` : ils l'ouvrent seulement pour les recettes de [8.6](008-06-chaine-de-preproduction.md) et [9.1](009-01-recette-de-bout-en-bout.md), et le ferment en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) au plus tard. Postfix tourne sur l'hôte, hors conteneur : une règle `ufw allow 2525/tcp` suffit alors, sans règle `route`.
9. **Sauvegarde** ([D26](001-01-decisions-architecture.md)) : fragment `/etc/amnesic/backup.d/postfix.conf` (nom proposé, format de [2.5](002-05-sauvegardes-hors-de-la-maison.md)).
   - Jeu « configuration » : `/etc/postfix` (fichiers rendus et tables de `amnesic/`), `/usr/local/lib/amnesic` (scripts de [8.3](008-03-transport-lmtp-et-file.md) et [8.8](008-08-supervision-de-la-file.md)), `/etc/tmpfiles.d/amnesic.conf`, le drop-in d'alerte du point 5 (hors du motif `/etc/systemd/system/amnesic-*` de `machine.conf`).
   - Jeu « secrets » : rien à cette étape. Les replis qui portent un secret l'y ajoutent : mot de passe de la base ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)), secret LMTP du repli TCP, seulement si E2 échoue ([8.3](008-03-transport-lmtp-et-file.md)), copie de la clé TLS ([8.4](008-04-tls-et-certbot.md)) ; ils sont alors exclus du premier jeu.
   - Jamais la file `/var/spool/postfix`.
   - Restauration à blanc dans un dossier temporaire, déchiffrement compris. Les étapes suivantes complètent les listes (8.3, 8.4, 8.8).
10. **`v2/postfix/README.md`** : installation (points 2 à 5), rôle de chaque réglage, commandes de contrôle (`postfix check`, `postconf -n`, `postqueue -p`, `journalctl`). La documentation V1 de la réception n'est corrigée qu'en [9.6](009-06-documentation-de-la-reception.md), au minimum, puis réécrite dans le tutoriel V2 en [10.1](010-01-tutoriel-d-installation-v2.md).
11. **Banc local** `v2/postfix/banc/` (fichier Compose), réseau `192.0.2.0/24` (plage de documentation) :
    - conteneur `postfix` : `debian:trixie` épinglé par empreinte, paquet installé comme au point 2, configuration rendue avec `values/banc.env` (nom d'hôte, certificat autosigné, journal sur la sortie standard) ;
    - conteneur `exterieur` (`192.0.2.20`, hors `mynetworks`) avec `swaks` et `tcpdump` : il joue « Internet ».

    Les étapes suivantes y ajoutent leurs conteneurs : PostgreSQL et la vue ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)), relais du banc et fausse API ([8.3](008-03-transport-lmtp-et-file.md)), relais de préproduction ([8.6](008-06-chaine-de-preproduction.md)), capture ([8.7](008-07-corpus-a-travers-postfix.md)). [8.9](008-09-ci-de-la-configuration-postfix.md) le branche en CI. Les tests ci-dessous y sont joués avant de l'être sur la machine.

## Comportements à préserver

| V1 (Mailpit) | V2 après 8.1 | Écart |
|---|---|---|
| Rien ne sort, aucun rebond (DOM-04, C-SMTP) | Transports `error`, aucun client `smtp`/`relay` dans `master.cf`, restrictions sans `permit_mynetworks` | — |
| Même `127.0.0.1` ne peut pas relayer ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md#étape-5--démarrer-le-service)) | `reject_unauth_destination` seul, `mynetworks` limité à la boucle locale | — |
| Aucune authentification (SMTP-02) | `smtpd_sasl_auth_enable = no` | — |
| IPv4 seulement (SMTP-08) | `inet_protocols = ipv4` | — |
| Port 25 servi par Mailpit (SMTP-01) | Inchangé jusqu'à [9.3](009-03-bascule-de-production.md) | — |
| Bannière au nom interne de Mailpit, non documentée (C-SMTP) | `220 mail.mondomaine.fr ESMTP` à partir de [9.3](009-03-bascule-de-production.md) | Oui, EC-16 (réponses de session) au registre de [1.3](001-03-specification-du-contrat-v1.md), annoncé au jalon 9 ([1.7](001-07-strategie-de-bascule-et-communication.md)) |
| Journal limité aux refus et erreurs (SMTP-05) | Chaque connexion, chaque ID de file, chaque livraison | Amélioration |
| Courrier local livré nulle part | Refusé sans sortir, ou envoyé au domaine de test après la bascule | Volontaire |

## Tests

Sur la machine, port d'essai, joués à la main et notés dans le journal du jalon :
- `swaks --server 127.0.0.1 --port 2525 --to essai@test.mondomaine.fr` → `554 5.7.1` au `RCPT TO` (aucun domaine accepté ; le code passe à `550` en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) ;
- même chose vers `quelquun@gmail.com`, avec `--from root@localhost` et `--ehlo localhost` → refus : la boucle locale ne relaie pas ;
- `postqueue -p` → `Mail queue is empty` ;
- point 7 : une ligne `relay=none`. Pendant le test, `sudo tcpdump -ni any 'tcp[tcpflags] == tcp-syn and dst port 25 and src host IP_LOCALE'` (IP de la machine sur le réseau de la maison, [2.3](002-03-box-dns-et-resolution-locale.md) ; filtre de [9.1](009-01-recette-de-bout-en-bout.md), à vérifier) reste muet : le filtre écarte les connexions entrantes vers Mailpit ;
- `postconf soft_bounce` → `no`, et `postconf -n` égal au gabarit ;
- `systemctl show postfix -p OnFailure` cite `amnesic-alert@postfix.service.service` (forme à vérifier) ;
- fragment de sauvegarde : `amnesic-backup` passe, l'archive de configuration contient `/etc/postfix/main.cf`, et aucune ne contient `/var/spool/postfix` ;
- non-régression V1 : les deux `swaks` de la [Partie 1, étape 5](../../../docs/mailpit/01-podman.md#étape-5--démarrer-le-service), sur le port 25, donnent toujours `250` et `5xx`.

Ces scénarios sont écrits sous une forme rejouable (commande, code attendu) que [8.9](008-09-ci-de-la-configuration-postfix.md) automatise dans un conteneur Debian 13.

## Critères d'acceptation

- [ ] `v2/postfix/main.cf`, `master.cf`, `render`, `values/` et `README.md` sont versionnés. `postfix check` est muet et `postconf -n` est égal au gabarit sur la machine.
- [ ] Le banc local démarre par une seule commande et rejoue les tests ci-dessus avec les mêmes codes que la machine.
- [ ] `ss -ltnp` montre Postfix seulement sur `0.0.0.0:2525`, et Mailpit toujours sur `0.0.0.0:25`, image épinglée.
- [ ] Tous les tests ci-dessus sont verts, avec leurs sorties dans le journal du jalon.
- [ ] Les lignes de `smtpd` sont lisibles dans journald. Le choix du chroot est écrit dans le README et signalé à [1.2](001-02-essais-de-faisabilite.md).
- [ ] Le fragment `postfix.conf` est installé ; la restauration à blanc rend `/etc/postfix` à l'identique.
- [ ] Version de Postfix, `compatibility_level` et nom d'unité notés dans [1.1](001-01-decisions-architecture.md), avec leur statut passé de « à vérifier » à vérifié.

## Points d'attention

- Lancer `apt-get install postfix` sans le choix debconf préalable propose « Internet Site ». Postfix démarre alors avec la configuration Debian, qui contient `permit_mynetworks`, et il échoue sur le port 25 déjà pris.
- Le port d'essai écoute sur toutes les IPv4, car [8.6](008-06-chaine-de-preproduction.md) et [9.1](009-01-recette-de-bout-en-bout.md) l'ouvrent temporairement à Internet. Ouvert par erreur avant [9.1](009-01-recette-de-bout-en-bout.md), il ne relaie rien : il porte déjà la configuration verrouillée du futur port 25, et un mail accepté attend en file (`postqueue -p`). Après 9.1, il ouvrirait une seconde entrée vers l'API de production : il est refermé à la fin de chaque recette ([8.6](008-06-chaine-de-preproduction.md)).
- Le défaut Postfix de `smtpd_relay_restrictions` (`permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination`) répondrait `4xx` et ferait relayer `mynetworks`. Le gabarit doit donc toujours le surcharger : [8.9](008-09-ci-de-la-configuration-postfix.md) le vérifie.
- Une mise à jour de Debian peut proposer un nouveau `main.cf` ou `master.cf`. On garde la version installée, puis on compare au gabarit.
- L'installation ne touche ni PostgreSQL, ni nginx, ni les Quadlets de l'API et du relais. Le groupe `postfix` et `/var/spool/postfix`, créés ici, servent au relais Elixir ([7.11](007-11-installation-et-mise-en-service.md), [8.3](008-03-transport-lmtp-et-file.md)).
