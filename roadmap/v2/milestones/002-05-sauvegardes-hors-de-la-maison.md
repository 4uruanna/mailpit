# Étape 2.5 — Sauvegardes hors de la maison

> **Jalon** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Dépend de** : [2.1 — État des lieux et socle du serveur](002-01-etat-des-lieux-et-socle-du-serveur.md), [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) ; [2.2 — Réception V1 sur la machine](002-02-reception-v1-sur-la-machine.md) s'il a lieu · **Taille** : M

## Objectif

La machine a un seul mécanisme de sauvegarde ([D26](001-01-decisions-architecture.md)) : le script `amnesic-backup`, lancé chaque jour, lit des fragments par composant, produit deux jeux, « configuration » et « secrets », les chiffre vers une clé publique et les envoie hors de la maison (perte, vol, incendie de la machine). Rétention : 30 quotidiennes et 12 mensuelles. Un témoin daté et des alertes disent si la dernière sauvegarde a réussi. Les fragments de la machine, de PostgreSQL et de la réception V1 sont écrits ici ; l'API ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)), le relais ([7.11](007-11-installation-et-mise-en-service.md)) et Postfix ([8.1](008-01-installation-et-socle-sans-envoi.md)) ajoutent les leurs. La restauration complète de la machine sur un Debian 13 neuf est écrite, répétée et chronométrée.

## Existant V1

- **Réception** ([Partie 5](../../../docs/mailpit/05-maintenance.md#données-et-sauvegardes)) : sauvegarde « facultative : ce sont des mails de test », à garder hors du serveur et à protéger. `podman volume export mailpit-data -o mailpit-data.tar` pour les mails ; `tar czf mailpit-config.tar.gz /etc/mailpit /etc/containers/systemd/mailpit.container /usr/local/bin/mailpit-cert-deploy.sh /etc/letsencrypt /root/.secrets/ovh.ini` pour la configuration ; restauration par `podman volume import`.
- **Oublis** de cette archive : `mailpit.network` et `mailpit-relay.container` de la [Partie 7](../../../docs/mailpit/07-relay.md), les unités `certbot-renew.*` de la [Partie 4](../../../docs/mailpit/04-tls.md).
- **Aucun chiffrement**, aucune planification, aucun témoin. `ovh.ini` permet de modifier la zone DNS ([Partie 4](../../../docs/mailpit/04-tls.md)).
- **API PHP** : aucune procédure de sauvegarde ni de restauration ([api/README.md](../../../api/README.md)).

## Travail à réaliser

Fichiers dans `v2/server/backup/` ; procédures dans la section « Sauvegardes » du README de `v2/server`.

1. **Format des fragments** (`/etc/amnesic/backup.d/*.conf`, un par composant, une directive par ligne, `#` pour un commentaire) :

   | Directive | Effet | Jeu |
   |---|---|---|
   | `config <chemin>` | fichier ou dossier copié tel quel | configuration |
   | `secret <chemin>` | fichier ou dossier copié tel quel | secrets |
   | `podman-secret <nom>` | valeur du secret Podman | secrets |
   | `pg-dump <base> [options]` | `pg_dump -Fc` joué par `postgres`, contrôlé par `pg_restore --list`, avec un fichier de comptages par table | configuration |
   | `pg-globals` | `pg_dumpall --globals-only` (rôles et empreintes de mots de passe) | secrets |

   - un `?` après la directive (`config? /etc/nginx/nginx.conf`) rend l'élément facultatif : absent, il est noté et ignoré ; sans `?`, un élément absent est une erreur ;
   - chemins absolus ; un `*` est permis (`/etc/systemd/system/amnesic-*`), avec au moins une correspondance sauf `?` ; un même chemin dans deux fragments est une erreur ;
   - directive inconnue, chemin manquant ou doublon : rien n'est produit ni envoyé, `[backup] ERROR <motif>` et code de sortie 1.
2. **Fragments de cette étape** :
   - `machine.conf` — configuration : fichiers de `v2/server/socle/` posés en [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md), règles `ufw` (`/etc/ufw/`), `/etc/hosts`, unités et scripts `amnesic-*` (`/etc/systemd/system/`, `/usr/local/sbin/`), `/etc/tmpfiles.d/amnesic-run.conf` ([2.4](002-04-serveur-postgresql.md)), `/etc/amnesic/backup.conf`, `/etc/amnesic/backup.d/`, la clé publique `/etc/amnesic/backup.age.pub`, `certbot-renew.service` et `.timer`, `config? /etc/nginx/nginx.conf` (nginx en général, à partir de [3.9](003-09-release-proxy-tls-et-preproduction.md)). Secrets : `/root/.secrets/ovh.ini`, `/etc/letsencrypt` (clés des certificats), clés d'hôte SSH, `/etc/amnesic/alert.env` ([2.7](002-07-supervision-et-coupures.md)) ;
   - `postgresql.conf` — configuration : `conf.d/amnesic.conf`, `pg_hba.conf` et `/etc/logrotate.d/postgresql-common` de [2.4](002-04-serveur-postgresql.md). Secrets : `pg-globals`. Aucune donnée de base : chaque composant déclare la sienne ;
   - `reception-v1.conf` — configuration : Quadlets `mailpit*` et `mailpit-relay*` (réseaux compris ; [2.6](002-06-preproduction-sur-la-machine.md) y ajoute ceux de préproduction), `/usr/local/bin/mailpit-cert-deploy.sh`. Secrets : `/etc/mailpit` (`MP_UI_AUTH`, jetons du relais). Retiré en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md).
3. **Jamais sauvegardés** ([D26](001-01-decisions-architecture.md)) : mails et pièces (tables exclues par [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)), volumes de Mailpit, données des bases `amnesic_relay*` (file et archive), file de Postfix, `amnesic_preprod`, journald, images (reconstruites depuis leurs étiquettes, [R6](001-07-strategie-de-bascule-et-communication.md)), venv de Certbot (recréé). La sauvegarde V1 des mails de Mailpit est abandonnée.
4. **Script `amnesic-backup`** (`/usr/local/sbin/`, lancé par root ; `apt install -y age rclone`) :
   - lit `/etc/amnesic/backup.conf` (destination, nom du dépôt `rclone`, rétention ; aucun secret) et valide tous les fragments avant de commencer ;
   - prépare dans un `tmpfs` à lui (`/run/amnesic-backup`, `0700`) les dumps, les comptages, les valeurs des secrets Podman (`podman secret inspect --showsecret`, version de Podman à vérifier ; repli : fichiers source en `0600` sous `/root`) et un manifeste (versions des paquets par `dpkg-query -W`, images et empreintes par `podman images --digests`, `pg_lsclusters`, commit de `/opt/mailpit-src`, liste des fragments) ;
   - écrit chaque jeu par `tar … | age -R /etc/amnesic/backup.age.pub > <jeu>-<horodatage UTC>.tar.age` : aucun fichier en clair sur le disque ; le `tmpfs` est vidé en fin de course, même en erreur ;
   - envoie par `rclone copy` (ou `rsync` sur SSH vers une machine hors de la maison), puis compare tailles et empreintes à distance ;
   - rétention : 30 quotidiennes ; la première de chaque mois est gardée aussi comme mensuelle, 12 mois. L'élagage ne touche que les archives `configuration-*` et `secrets-*` du dossier de `amnesic-backup` à la destination ; tout autre dossier, comme celui de l'archive finale de la V1 de [6.7](006-07-retrait-d-ovh.md), est hors de sa portée, et une règle de rétention tenue par le service (point 6) est bornée à ce même dossier ;
   - un dump qui échoue (PostgreSQL en redémarrage) est rejoué une fois après 10 minutes ;
   - succès : témoin `/var/lib/amnesic-backup/last-success` (horodatage) et `last-run.json` (tailles, durées) ; échec : `[backup] ERROR <motif>` dans journald, code 1, alerte de [2.7](002-07-supervision-et-coupures.md). La sonde de [2.4](002-04-serveur-postgresql.md) alerte si le témoin a plus de 26 h ;
   - `--local <dossier>` : mêmes archives, sans envoi ni rétention ni témoin (CI, essais de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ; `--fragment <fichier>` : ce seul fragment.
5. **Planification** : `amnesic-backup.timer`, une fois par jour à l'heure creuse de [R10](001-07-strategie-de-bascule-et-communication.md), `Persistent=true` (une sauvegarde manquée pendant une coupure est rattrapée au démarrage), `RandomizedDelaySec=30min`. `deploy-api` de [3.10](003-10-deploiement-et-instance-de-production.md) lance aussi `amnesic-backup` avant chaque migration.
6. **Clés et destination** :
   - paire `age` créée sur l'ordinateur de l'exploitant (`age-keygen`), jamais sur la machine ; deux destinataires dans `backup.age.pub` : la clé de l'exploitant et une clé de secours gardée hors ligne, dans un autre lieu. Le README dit où elles sont, sans leur contenu. Repli : `gpg` vers une clé publique, si `age` manquait dans Debian 13 (à vérifier) ;
   - destination hors de la maison, choisie avec l'utilisateur : un service de stockage joint par `rclone`, ou une machine tierce par `rsync` sur SSH ;
   - les identifiants de la machine vers la destination ne doivent pas pouvoir effacer ni réécrire une archive, si le service le permet (à vérifier) ; la rétention est alors tenue par le service. Sinon, le risque (un intrus sur la machine efface les sauvegardes) est écrit au README ;
   - ni la clé privée ni les identifiants complets de la destination ne sont dans une archive : l'exploitant les garde, avec l'inventaire des secrets.
7. **Inventaire des secrets** (README) : nom, usage, emplacement, qui y accède, comment le renouveler. Les fragments de 3.8, 7.11 et 8.1 y ajoutent leurs lignes.
8. **Restauration complète** (`restore-machine`, section « Restaurer la machine ») sur un Debian 13 neuf :
   1. socle de [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) et paquets du manifeste ;
   2. télécharger les deux archives sur l'ordinateur de l'exploitant, les déchiffrer (`age -d -i <clé>`), les copier sur la machine ;
   3. `restore-machine <configuration> <secrets>` : fichiers reposés avec leurs droits, secrets Podman recréés (`podman secret create <nom> -`), `systemctl daemon-reload` ;
   4. PostgreSQL : rôles par `pg-globals`, puis `init-db` des quatre bases ([2.4](002-04-serveur-postgresql.md)) : les secrets d'URL restent valides ;
   5. images : Mailpit par son empreinte ([D27](001-01-decisions-architecture.md)), relais PHP reconstruit depuis le commit du manifeste ; plus tard, images de l'API et du relais Elixir rechargées depuis leurs releases étiquetées ;
   6. venv de Certbot recréé ([Partie 4](../../../docs/mailpit/04-tls.md)) ; `/etc/letsencrypt` restauré, sans nouveau certificat ;
   7. composants : base de l'API par [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), bases du relais recréées vides par `amnesic-relay migrate` ([7.11](007-11-installation-et-mise-en-service.md)), Postfix par son fragment ([8.1](008-01-installation-et-socle-sans-envoi.md)) ;
   8. box : bail fixe pour la nouvelle machine avec la même `IP_LOCALE`, redirections ([2.3](002-03-box-dns-et-resolution-locale.md)) ;
   9. contrôles du jalon : services actifs, mail réel, page Statut, sondes.
9. **Répétition** sur une machine virtuelle Debian 13 neuve, deux fois : la première pour écrire la procédure, la seconde d'après le seul README ; durée notée. Rejouée avant [6.5](006-05-bascule-de-production.md) et avant [9.3](009-03-bascule-de-production.md). `restore-machine --rehearsal` désactive sur la copie les relais, les minuteries de sauvegarde et de Certbot, et les alertes : une copie ne doit ni relayer, ni écrire chez la destination, ni être derrière la box.
10. **Machine volée** (section du README). Le disque n'est pas chiffré ([D4](001-01-decisions-architecture.md)) : tout secret de la machine est tenu pour lu. Dans l'ordre, depuis l'ordinateur de l'exploitant :
    1. jeton OVH révoqué (`DELETE /me/api/credential/{id}`) : il permet de détourner la zone DNS et d'obtenir des certificats ;
    2. accès de la machine à la destination des sauvegardes révoqué ;
    3. certificats révoqués (`certbot revoke --reason keycompromise`, avec le certificat et la clé tirés de l'archive de secrets ; à vérifier) ;
    4. jeton de notification ([2.7](002-07-supervision-et-coupures.md)) révoqué ;
    5. restauration du point 8, redirections de la box coupées tant que chaque secret de l'inventaire n'est pas renouvelé : jeton OVH, certificats, `SECRET_KEY_BASE`, mots de passe des bases, jetons des relais ;
    6. utilisateurs prévenus : les mails encore gardés ont pu être lus, et les mots de passe du Dashboard sont à changer. Les jetons `mpt_` restent valides, car la base n'en garde que l'empreinte ([D3](001-01-decisions-architecture.md)).

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Configuration de la réception gardée hors du serveur | Jeux chiffrés, quotidiens, hors de la maison | Renforcé |
| `/etc/letsencrypt` et `ovh.ini` dans l'archive | Dans le jeu « secrets », chiffré | Renforcé |
| Export facultatif des mails de Mailpit | Aucun mail sauvegardé ([D26](001-01-decisions-architecture.md)) | Exploitation (README) |
| Restauration de Mailpit par `podman volume import` | Restauration complète de la machine, répétée | Nouveau |

Aucun écart au registre de [1.3](001-03-specification-du-contrat-v1.md) : rien de visible des expéditeurs ni des clients du SDK.

## Tests

- **CI** (job `v2-server`) : `amnesic-backup --local` sur des fragments d'essai, avec une clé `age` d'essai ; déchiffrement, puis listes des deux jeux comparées à une liste attendue ; aucune valeur de secret dans le jeu « configuration ». Cas d'erreur : directive inconnue, chemin manquant, chemin en double → code 1, aucune archive. `shellcheck` sur `amnesic-backup` et `restore-machine`.
- **Machine** : deux sauvegardes quotidiennes successives présentes à la destination ; une archive de chaque jeu téléchargée et déchiffrée sur l'ordinateur de l'exploitant ; `tar -t` ne montre ni volume de Mailpit ni fichier `mailpit.db` ; un fichier témoin déposé dans un dossier voisin de la destination survit à l'élagage.
- **Échecs simulés** : destination injoignable (règle `ufw deny out` provisoire) → `[backup] ERROR` et alerte ; fragment cassé → refus avant tout envoi.
- **Restauration** : les deux répétitions du point 9, chronométrées.

## Critères d'acceptation

- [ ] `amnesic-backup`, son format de fragments et les trois fragments de l'étape sont versionnés et posés.
- [ ] Deux jours successifs de sauvegarde sont hors de la maison, chiffrés pour deux destinataires ; le témoin est à jour.
- [ ] Les identifiants de la machine ne peuvent pas effacer une archive, ou le risque est écrit.
- [ ] La restauration complète a été jouée deux fois sur un Debian 13 neuf, la seconde d'après le seul README ; durée notée.
- [ ] L'inventaire des secrets est écrit ; l'exploitant a vérifié qu'il détient la clé privée, la clé de secours et l'accès à la destination.
- [ ] La section « Machine volée » est au README, dans l'ordre du point 10.
- [ ] Le job `v2-server` couvre le mode local et les cas d'erreur.

## Points d'attention

- Le jeu « secrets » ouvre tout : clés TLS, jeton OVH (qui modifie la zone DNS), mots de passe des bases, jetons des relais. Sans la clé privée, il est inutile ; avec elle, il faut tout renouveler en cas de fuite. La procédure de renouvellement est dans l'inventaire.
- Restaurer exige l'ordinateur de l'exploitant, sa clé et l'accès à la destination : si les trois sont à la maison, un incendie les emporte. La clé de secours est rangée ailleurs.
- Une copie restaurée qui tourne en même temps que la machine relaierait des mails ou écraserait des sauvegardes : d'où le mode `--rehearsal`.
- Une sauvegarde qui tombe pendant un redémarrage de PostgreSQL n'alerte qu'après le second essai (point 4) ; une coupure longue est rattrapée par `Persistent=true`.
- Le choix « aucun mail sauvegardé » peut être revu en V2.x, à condition d'une purge à 7 jours prouvée à la destination ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)).
