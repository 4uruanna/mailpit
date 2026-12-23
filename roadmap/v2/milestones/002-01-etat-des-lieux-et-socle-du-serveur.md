# Étape 2.1 — État des lieux et socle du serveur

> **Jalon** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md), [1.7 — Stratégie de bascule et communication](001-07-strategie-de-bascule-et-communication.md) ; [1.6](001-06-socle-elixir-et-ci.md) pour le job `v2-server` · **Taille** : M

## Objectif

On sait où tourne aujourd'hui la réception V1, sur quel matériel et derrière quel accès à Internet. La machine qui portera toute la V2 ([D4](001-01-decisions-architecture.md)) a un socle Debian 13 sûr et reproductible : mises à jour automatiques hors des fenêtres d'observation, pare-feu, SSH par clé, heure juste en UTC, journal persistant, aucune mise en veille, redémarrage seule après une coupure. Ses disques laissent une place réservée à PostgreSQL. Chaque fichier posé sur la machine a sa source dans `v2/server` ([D19](001-01-decisions-architecture.md)).

## Existant V1

- **Prérequis** ([tutoriel](../../../docs/mailpit.md)) : Debian 13, Podman 5.4 avec Quadlet, en root ; `apt install -y podman swaks` ([Partie 1, étape 1](../../../docs/mailpit/01-podman.md)) ; `exim4` arrêté pour libérer le port 25 (étape 2).
- **Pare-feu** : facultatif. S'il est actif, règles `ufw route` vers Mailpit ([Partie 1, étape 6](../../../docs/mailpit/01-podman.md#étape-6--ouvrir-le-port-25-dans-le-pare-feu)), sortie et DNS interne du réseau `mailpit` en `10.89.25.0/24` ([Partie 7, étape 1](../../../docs/mailpit/07-relay.md#si-ufw-est-actif--laisser-sortir-les-conteneurs)).
- **Serveur à la maison** ([Partie 1](../../../docs/mailpit/01-podman.md#serveur-à-la-maison-derrière-une-box)) : bail DHCP statique, redirection du port 25, port 8025 jamais ouvert, pas de mise en veille. [Partie 5](../../../docs/mailpit/05-maintenance.md) : `HandleLidSwitch=ignore` pour un portable, conduite après un changement de box ou d'IP.
- **Mises à jour** ([Partie 5](../../../docs/mailpit/05-maintenance.md)) : `unattended-upgrades` activé par `dpkg-reconfigure -plow unattended-upgrades` ; venv de Certbot à recréer après une montée de version majeure de Debian.
- **Rien d'écrit** sur le lieu réel de Mailpit et du relais PHP, ni sur le matériel. L'API PHP n'accepte le relais que depuis les adresses de `webhook.allowed_ips` ([api/README.md](../../../api/README.md)), qui contient l'IPv4 du serveur de Mailpit.

## Travail à réaliser

`v2/server`, créé vide en [1.6](001-06-socle-elixir-et-ci.md), reçoit : `README.md` (état des lieux, procédures d'exploitation), `socle/`, `ufw/`, puis `postgresql/` ([2.4](002-04-serveur-postgresql.md)), `backup/` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)), `preprod/` ([2.6](002-06-preproduction-sur-la-machine.md)) et `supervision/` ([2.7](002-07-supervision-et-coupures.md)). Chaque fichier copié sur la machine a sa source ici ; le README donne la commande qui le pose.

1. **État des lieux** (section du README, mise à jour à chaque changement ; il complète le relevé fait en [1.1](001-01-decisions-architecture.md), point 2) :
   - lieu de la réception V1 : `dig +short A mail.mondomaine.fr @1.1.1.1` comparé à l'IP publique de la box (`curl -4 -s https://ifconfig.me` depuis la machine) ; sur l'hôte qui répond, `systemctl is-active mailpit mailpit-relay` et `ss -ltnp | grep -E ':(25|8025)\b'`. Même IP et services actifs sur la machine : [2.2](002-02-reception-v1-sur-la-machine.md) est sans objet ;
   - versions en service : `grep -E '^(Image|AutoUpdate)=' /etc/containers/systemd/mailpit.container` (épinglage de [D27](001-01-decisions-architecture.md)), `git -C /opt/mailpit-src rev-parse HEAD` pour le relais PHP ;
   - volumes V1 : taille du volume `mailpit-data` (`podman volume inspect`, puis `du -sh` du point de montage), mails reçus par jour, taille de la base MySQL et du dossier des pièces de l'API PHP sur OVH. Ces chiffres nourrissent le budget de [2.4](002-04-serveur-postgresql.md) ;
   - matériel : type de machine (mini PC, portable, tour), processeur, mémoire (`free -h`), disques (`lsblk -o NAME,SIZE,TYPE,ROTA,MODEL`, `smartctl -i /dev/<disque>`), onduleur présent ou non ;
   - accès à Internet : fournisseur, modèle de box, IP publique fixe (option du contrat), IPv6 active ou non. Les contrôles bloquants de [1.1](001-01-decisions-architecture.md) sont rejoués, avec les redirections, en [2.3](002-03-box-dns-et-resolution-locale.md) ;
   - versions de Debian, de Podman et du paquet PostgreSQL disponible (`apt-cache policy postgresql`), comparées aux versions cibles de [1.1](001-01-decisions-architecture.md).
2. **Paquets** : `apt install -y podman swaks aardvark-dns chrony ufw unattended-upgrades smartmontools bind9-dnsutils git curl`. `exim4` reste arrêté comme en V1. Le courrier local (cron, `unattended-upgrades`) ne part nulle part jusqu'à [9.3](009-03-bascule-de-production.md) ([8.1](008-01-installation-et-socle-sans-envoi.md)).
3. **Mises à jour automatiques** (`socle/apt/52amnesic-unattended`, nom proposé) :
   - mises à jour de sécurité seulement, comme le réglage V1 ; `Unattended-Upgrade::Automatic-Reboot "false";` : un redémarrage se décide à la main, la sonde de [2.7](002-07-supervision-et-coupures.md) signale `/var/run/reboot-required` ;
   - **hors fenêtres d'observation** ([R4](001-07-strategie-de-bascule-et-communication.md), [R6](001-07-strategie-de-bascule-et-communication.md)) : pendant les 7 jours des jalons [6](006-bascule-de-l-api.md) et [9](009-bascule-de-la-reception.md), les paquets du chemin observé sont retenus par `apt-mark hold` (jalon 6 : `postgresql`, `postgresql-<version>` et `nginx`, de [6.5](006-05-bascule-de-production.md) à sa clôture ; jalon 9 : les mêmes plus `postfix` et `postfix-pgsql`, de [9.3](009-03-bascule-de-production.md) à la clôture de [9.4](009-04-observation-et-vidange.md)), puis libérés par `apt-mark unhold`. `apt-mark showhold` est noté au journal de bascule au début et à la fin de la fenêtre. Un correctif de sécurité urgent sur un paquet retenu se décide selon R6 ;
   - une mise à jour de PostgreSQL redémarre le cluster : quelques secondes d'erreurs de l'API et des relais, qui réessaient ([2.7](002-07-supervision-et-coupures.md)).
4. **Pare-feu** (`ufw/rules.sh`, idempotent, nom proposé) :
   - politique : `ufw default deny incoming`, `ufw default allow outgoing`, `ufw default deny routed` ;
   - SSH depuis le réseau local seulement : `ufw allow from <réseau local> to any port 22 proto tcp` ;
   - règles V1 reprises telles quelles : SMTP vers Mailpit (`route allow proto tcp to 10.89.25.0/24 port 1025`), sortie du réseau `mailpit` et de `10.88.0.0/16` (construction de l'image), DNS interne vers `10.89.25.1` port 53 ;
   - les règles posées **avant** `ufw enable` : activer ufw sans elles coupe la réception V1, alors que `swaks` vers `127.0.0.1` passe encore ([Partie 7](../../../docs/mailpit/07-relay.md)) ;
   - les étapes suivantes ajoutent leurs règles dans le même script : préproduction ([2.6](002-06-preproduction-sur-la-machine.md)), 443 ([3.9](003-09-release-proxy-tls-et-preproduction.md)), relais ([7.11](007-11-installation-et-mise-en-service.md)), `25/tcp` ([9.3](009-03-bascule-de-production.md), point 6) ; [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) (point 8) en retire les règles de Mailpit (`10.89.25.0/24`, `10.89.25.1`, `10.89.26.0/24`, `10.89.26.1`), dans le même commit que les `ufw delete`. La règle `2525/tcp` ([8.1](008-01-installation-et-socle-sans-envoi.md), point 8) reste hors du script : posée et retirée à la main pour les recettes de [8.6](008-06-chaine-de-preproduction.md) et [9.1](009-01-recette-de-bout-en-bout.md), notée au journal ;
   - aucun port 5432, 8025, 8026, 4000 ou 4100 ouvert.
5. **SSH** (`socle/sshd/amnesic.conf` dans `/etc/ssh/sshd_config.d/`) : `PasswordAuthentication no`, `KbdInteractiveAuthentication no`, `PermitRootLogin no`. Clé de l'exploitant installée et essayée **avant** le rechargement, une seconde session ouverte pendant l'essai. Aucun port 22 redirigé par la box.
6. **Heure** : `chrony` actif, `timedatectl set-timezone Etc/UTC`. `timedatectl` montre `System clock synchronized: yes` ; `chronyc tracking` donne l'écart. Le conteneur de Mailpit garde son `TZ=Europe/Paris` ([Partie 1](../../../docs/mailpit/01-podman.md)) : l'heure de l'hôte ne change pas ce qu'il affiche. Les dates de la V2 sont en UTC ([3.4](003-04-schema-postgresql.md), [2.4](002-04-serveur-postgresql.md)).
7. **Journal** (`socle/journald/amnesic.conf` dans `/etc/systemd/journald.conf.d/`) : `Storage=persistent`, `SystemMaxUse=2G`, `MaxRetentionSec=14day` (valeurs proposées). Quatorze jours couvrent une fenêtre d'observation de 7 jours et son bilan. Pas de `rsyslog` : `/var/log/mail.log` n'existe pas, tout se lit par `journalctl`, sauf le journal de PostgreSQL, dans `/var/log/postgresql/`, gardé 14 jours aussi ([2.4](002-04-serveur-postgresql.md)).
8. **Veille et reprise** :
   - `systemctl mask sleep.target suspend.target hibernate.target hybrid-sleep.target` ;
   - portable : `HandleLidSwitch=ignore` et `HandleLidSwitchExternalPower=ignore` dans `/etc/systemd/logind.conf.d/amnesic.conf` ([Partie 5](../../../docs/mailpit/05-maintenance.md)) ;
   - BIOS : reprise après coupure de courant réglée sur « allumer » (nom variable selon le fabricant : *Restore on AC Power Loss*, *After Power Failure* ; à vérifier sur le matériel). L'essai réel est fait en [2.7](002-07-supervision-et-coupures.md).
9. **Disques** :
   - `/var/lib/postgresql` sur son propre système de fichiers (volume logique LVM de préférence), pour qu'un disque plein de PostgreSQL ne bloque ni le système ni journald, et l'inverse ;
   - place libre laissée dans le groupe de volumes pour agrandir ; taille de départ tirée du budget de [2.4](002-04-serveur-postgresql.md) ;
   - pas de chiffrement du disque ([D4](001-01-decisions-architecture.md)) ;
   - deux disques : miroir RAID 1 conseillé, à décider selon le matériel ;
   - machine déjà installée sans place libre : PostgreSQL reste sur `/`, et le seuil de 20 % libres de [2.4](002-04-serveur-postgresql.md) vaut pour le système entier (noté au README).
10. **CI** : job `v2-server` (nom proposé) dans le workflow `Tests V2` de [1.6](001-06-socle-elixir-et-ci.md), sans filtre de chemins : `shellcheck` sur les scripts de `v2/server`. [2.4](002-04-serveur-postgresql.md) et [2.5](002-05-sauvegardes-hors-de-la-maison.md) y ajoutent leurs essais.

## Comportements à préserver

| V1 | Après 2.1 |
|---|---|
| Mailpit sur le port 25, interface sur `127.0.0.1:8025` seulement | Inchangé |
| Règles ufw de la Partie 7 (si ufw actif) | Reprises dans `ufw/rules.sh`, avant toute activation |
| Mises à jour de sécurité automatiques | Gardées, sauf paquets retenus pendant les fenêtres d'observation |
| Pas de mise en veille | Cibles de veille masquées, couvercle ignoré |
| Heure de Mailpit en `Europe/Paris` | Inchangée ; hôte en UTC |

Aucun comportement de l'API PHP n'est touché.

## Tests

Sur la machine, notés au README :

- `ufw status verbose` : politique `deny (incoming)`, `allow (outgoing)`, `deny (routed)` ; liste identique à `ufw/rules.sh`. Un mail envoyé de l'extérieur arrive encore dans Mailpit ([Partie 3](../../../docs/mailpit/03-test.md)).
- `sshd -T | grep -E '^(passwordauthentication|permitrootlogin)'` rend `no` deux fois ; une connexion par mot de passe depuis une autre machine du réseau local est refusée.
- `timedatectl` : fuseau `Etc/UTC`, `System clock synchronized: yes`.
- Après un redémarrage : `journalctl --list-boots` montre le démarrage précédent ; `systemctl is-active mailpit mailpit-relay` rend `active` deux fois ; `swaks --to essai@test.mondomaine.fr --server 127.0.0.1` passe.
- `systemctl status sleep.target` : `masked`.
- `apt-mark hold nginx` puis `apt-mark showhold`, puis `apt-mark unhold nginx` : procédure essayée une fois.
- CI : `shellcheck` vert dans le job `v2-server`.

## Critères d'acceptation

- [ ] L'état des lieux du README répond aux six points du point 1, dont le lieu de la réception V1 et la décision sur [2.2](002-02-reception-v1-sur-la-machine.md).
- [ ] Les fichiers de `socle/` et `ufw/` sont versionnés et posés ; la machine les reflète (contrôles ci-dessus).
- [ ] Aucune connexion SSH par mot de passe possible ; aucun port 22 redirigé.
- [ ] Journal persistant, heure juste en UTC (`chrony`), veille masquée.
- [ ] Réglage du BIOS noté au README (valeur et nom de l'option sur ce matériel).
- [ ] `/var/lib/postgresql` a son système de fichiers, ou l'exception est écrite.
- [ ] Job `v2-server` vert.

## Points d'attention

- Activer ufw sur une machine qui reçoit déjà des mails est le piège principal : poser d'abord les règles de la Partie 7, puis activer, puis envoyer un mail de l'extérieur.
- Administration hors de la maison : aucun port SSH n'est ouvert sur Internet. Si l'exploitant doit intervenir à distance, un VPN est à ajouter plus tard ; il n'est pas dans ce jalon. Sans lui, une panne vue de loin attend le retour à la maison ([2.7](002-07-supervision-et-coupures.md)), y compris pendant les fenêtres d'observation, dont les contrôles se font le soir, sur place ([R4](001-07-strategie-de-bascule-et-communication.md)).
- Durée du journal : 14 jours proposés. Les lignes de Postfix contiennent des adresses de destinataires : plus long irait contre la promesse « amnesic », plus court gênerait le bilan des fenêtres d'observation. À confirmer avec l'utilisateur.
- Machine en Debian 12 : la montée en Debian 13 précède tout le reste ; le venv de Certbot est recréé ensuite ([Partie 5](../../../docs/mailpit/05-maintenance.md)).
- Une machine trop juste en mémoire ou en disque pour PostgreSQL, l'API, le relais et la préproduction se voit ici, pas au jalon 6 : chiffres comparés au budget de [2.4](002-04-serveur-postgresql.md) et à celui d'E3 ([1.2](001-02-essais-de-faisabilite.md)).
