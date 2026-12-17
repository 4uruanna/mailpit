# Étape 8.5 — Retrait de Mailpit et du relais PHP

> **Jalon** : [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Dépend de** : [8.2](008-02-bascule-progressive-par-domaine.md) (base basculée depuis au moins 7 jours), [8.3](008-03-recette-de-bout-en-bout.md) (rapport de parité), [8.4](008-04-import-depuis-mailpit.md) (import fait, vidange constatée), [8.7](008-07-documentation-du-relais-et-textes.md) (PR relue), [1.7](001-07-strategie-de-bascule-et-communication.md) (R9) · **Taille** : M

## Objectif

Plus rien de Mailpit ni du relais PHP ne reste sur le serveur, en production comme en préproduction : ni unité, ni conteneur, ni volume, ni image, ni réseau Podman, ni règle ufw, ni fichier dans `/etc/mailpit`. Postfix ne connaît plus que ses services internes `amnesic*`, qui gardent `soft_bounce=yes` ([D8](001-01-decisions-architecture.md)). Le hook Certbot ne fait plus que recharger Postfix. Les jetons `php-prod` et `php-preprod` sont révoqués ([D23](001-01-decisions-architecture.md)). C'est le point de non-retour du jalon 8 : pour revenir à Mailpit, il faudrait le réinstaller.

## Existant V1

- **Mailpit** (SYS-01, [Partie 1](../../../docs/mailpit/01-podman.md)) :
  - Quadlet `/etc/containers/systemd/mailpit.container`, image épinglée `docker.io/axllent/mailpit:vX.Y.Z` ([D27](001-01-decisions-architecture.md)), volume `mailpit-data` ;
  - `/etc/mailpit/mailpit.env` (600, avec `MP_UI_AUTH`, `MP_SMTP_TLS_*` et `MP_MAX_AGE=7d`) et `/etc/mailpit/certs/` ;
  - ports `127.0.0.1:1025` depuis [2.12](002-12-bascule-documentation-et-observation.md) et `127.0.0.1:8025` (interface par tunnel SSH, UI-01).
- **Relais PHP** (SYS-02, [Partie 7](../../../docs/mailpit/07-relay.md)) :
  - `mailpit-relay.container`, plus le dossier de surcharge `mailpit-relay.container.d/` de [6.5](006-05-bascule-de-production.md) ;
  - image `localhost/mailpit-relay:latest`, construite depuis `/opt/mailpit-src/relay` ;
  - `/etc/mailpit/relay.env` et `relay.env.phoenix`, qui contient le jeton `php-prod` ;
  - réseau `mailpit.network` (`10.89.25.0/24`, `aardvark-dns` sur `10.89.25.1`).
- **Préproduction** ([2.6](002-06-chaine-de-preproduction.md)) : `mailpit-preprod.container` (`127.0.0.1:1026` et `:8026`), volume `mailpit-preprod-data`, `mailpit-preprod.network` (`10.89.26.0/24`), `mailpit-relay-preprod.container`, `/etc/mailpit/mailpit-preprod.env` et `relay-preprod.env` (jeton `php-preprod`).
- **Postfix** ([2.3](002-03-transport-vers-mailpit-et-file.md), [2.6](002-06-chaine-de-preproduction.md)) :
  - services `mailpit` et `mailpit_preprod` dans `master.cf`, avec `soft_bounce=yes` ;
  - `mailpit_destination_recipient_limit` et `mailpit_preprod_destination_recipient_limit` ;
  - `flush-when-ready` appelé par les `ExecStartPost=` des Quadlets Mailpit.

  Depuis [8.2](008-02-bascule-progressive-par-domaine.md), `relay_transport` et la table `transport` visent le relais Elixir.
- **ufw** (NET-01, [Partie 7, étape 1](../../../docs/mailpit/07-relay.md)) :
  - `ufw route allow from 10.89.25.0/24` et les deux règles DNS vers `10.89.25.1` port 53 ;
  - les mêmes règles pour `10.89.26.0/24` ;
  - `ufw route allow from 10.88.0.0/16`, qui sert à construire l'image du relais.

  La règle routée `port 1025` est déjà partie en [2.12](002-12-bascule-documentation-et-observation.md).
- **Hook Certbot** ([2.4](002-04-tls-et-certbot.md), TLS-03) : `/usr/local/bin/mailpit-cert-deploy.sh` copie le certificat dans `/etc/mailpit/certs`, redémarre Mailpit s'il tient le port 25, puis lance `postfix reload`. Il est déclaré dans `/etc/letsencrypt/renewal/mail.mondomaine.fr.conf`.
- **Filets gardés jusqu'ici** :
  - kit `/root/retour-jalon-2/` de [2.11](002-11-procedure-de-retour-arriere.md), qui garde aussi, depuis [8.4](008-04-import-depuis-mailpit.md), `mailpit-relay.container` et `mailpit-relay-preprod.container` ;
  - contrôle hebdomadaire de la date de `/etc/mailpit/certs/fullchain.pem` ;
  - retour arrière par domaine de [8.2](008-02-bascule-progressive-par-domaine.md), « possible jusqu'à 8.5 » ([1.7](001-07-strategie-de-bascule-et-communication.md)).
- **Sauvegarde du serveur de mails** ([2.12](002-12-bascule-documentation-et-observation.md), MAINT-04) : deux archives, jamais un `tar` unique.
  - `amnesic-config.tar.gz`, sans secret : `/etc/containers/systemd` (hors `amnesic-api*`), `/etc/postfix`, `/usr/local/bin/mailpit-cert-deploy.sh` (nommé, sans motif), `/usr/local/lib/amnesic`, les unités `amnesic-queue-check`, `/etc/tmpfiles.d/amnesic.conf` et `/etc/default/amnesic-queue-check` ; depuis [8.1](008-01-transport-lmtp-et-file.md), la configuration du relais Elixir ; depuis [8.6](008-06-domaines-synchronises.md), les fichiers `amnesic-domains*` ;
  - `amnesic-secrets.tar.gz`, chiffrée (`age` ou `gpg`) : `/etc/mailpit`, `/etc/letsencrypt`, `ovh.ini`, `/root/retour-jalon-2` et, depuis 8.1, l'export des secrets Podman du relais.

  Aucun mail n'est sauvegardé ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) : ni le volume de Mailpit, ni le spool, ni la file Postfix.
- **API** :
  - `API_RELAY_TOKENS` contient `php-prod` et `elixir-prod` (en préproduction : `php-preprod` et `elixir-preprod`) ;
  - en cas A, `API_RELAY_ALLOWED_IPS` contient aussi le réseau `mailpit` ([6.5](006-05-bascule-de-production.md)).

## Travail à réaliser

1. **Préalables**, notés au journal de bascule (R11) :
   - la base est basculée depuis au moins 7 jours et plus rien ne vise `mailpit*`. On le vérifie avec `postconf -h relay_transport` et `postmap -s hash:/etc/postfix/amnesic/transport | grep mailpit`, qui doit rester vide ;
   - la vidange de [8.4](008-04-import-depuis-mailpit.md) est faite : aucune entrée `mailpit*` non nulle dans `/run/amnesic/postfix-queue.json` ([2.8](002-08-supervision-de-la-file.md)), `status.php` à 0 en attente au relevé de 8.4, fait avant l'arrêt des relais PHP, chaque refusé relevé alors importé dans `failed/` et expliqué au journal, et import vérifié ;
   - les relais PHP sont arrêtés et leurs fichiers Quadlet sont dans le kit de retour depuis [8.4](008-04-import-depuis-mailpit.md) : `systemctl status mailpit-relay mailpit-relay-preprod` répond « unité introuvable ». Mailpit ne sert plus qu'en lecture, par le tunnel ;
   - les critères de sortie du jalon 8 sont cochés, sauf ceux que cette étape remplit : transports `mailpit*` absents de `/run/amnesic/postfix-queue.json`, Mailpit retiré et `php-prod` absent d'`API_RELAY_TOKENS`, archives sans Mailpit, publication de [8.7](008-07-documentation-du-relais-et-textes.md), étiquette `v2-jalon-8`. Ils sont cochés en fin d'étape ;
   - le retrait a été annoncé à J-7 (R9) et aucune autre fenêtre n'est ouverte ;
   - la PR de [8.7](008-07-documentation-du-relais-et-textes.md) est relue ;
   - le décideur nommé a pris la décision « go retrait ».
2. **Ce qui reste dans Mailpit** : relever le `total` de `curl -s -u admin 'http://127.0.0.1:8025/api/v1/messages?limit=1'` (même appel sur le port 8026). `curl` demande alors le mot de passe : il n'apparaît ni dans l'historique ni dans la liste des processus. Après 7 jours sans livraison, la purge `MP_MAX_AGE` doit l'avoir vidé (sa fréquence est à vérifier).
   - **`total` à 0** : c'est attendu, et noté au journal.
   - **`total` supérieur à 0** : on cherche pourquoi avant tout retrait. Un mail tagué `relayed` ou `relay-failed` est repris par un nouveau passage de `import-mailpit` ([8.4](008-04-import-depuis-mailpit.md), idempotent) ; un mail sans tag bloque le go, car il n'a jamais été relayé. Aucun export du volume n'est fait : les mails ne sont jamais sauvegardés ([D26](001-01-decisions-architecture.md), [3.8](003-08-serveur-postgresql-et-sauvegardes.md)).
3. **Répétition sur la préproduction** (R1, R2) : on retire d'abord la chaîne `preprod.test.mondomaine.fr`, avec les points 4 à 9. Chaque contrôle de « Tests » est rejoué, et la durée est chronométrée.
4. **Postfix d'abord** : plus aucune référence à Mailpit avant d'arrêter quoi que ce soit.
   - Retirer de `master.cf` les services `mailpit` et `mailpit_preprod`, et de `main.cf` leurs deux réglages `*_destination_recipient_limit`. Les gabarits de `v2/postfix/` sont alignés dans la même PR.
   - Contrôler avec `postfix check`. `postconf -n | grep -i mailpit` et `postconf -M | grep '^mailpit'` doivent rester vides. Puis `postfix reload`.
   - `soft_bounce` n'est jamais global. Il reste sur les services internes du relais Elixir (`amnesic` et `amnesic_preprod`, fixés en [8.1](008-01-transport-lmtp-et-file.md)). Le contrôle de [2.9](002-09-ci-de-la-configuration-postfix.md) passe de `mailpit*` à `amnesic*`.
   - `/usr/local/lib/amnesic/flush-when-ready` n'est gardé que si l'unité du relais Elixir l'appelle ([8.1](008-01-transport-lmtp-et-file.md)).
5. **Unités, conteneurs, volumes, images** :
   ```bash
   sudo systemctl stop mailpit mailpit-preprod
   sudo rm -r /etc/containers/systemd/{mailpit.container,mailpit.network,mailpit-relay.container.d} \
     /etc/containers/systemd/{mailpit-preprod.container,mailpit-preprod.network}
   sudo systemctl daemon-reload
   sudo podman network rm mailpit mailpit-preprod
   sudo podman volume rm mailpit-data mailpit-preprod-data
   sudo podman image rm docker.io/axllent/mailpit:vX.Y.Z localhost/mailpit-relay:latest && sudo podman image prune -f
   ```
   Les relais PHP ne sont plus ici : leurs fichiers Quadlet sont dans le kit de retour depuis 8.4, et leurs copies sont détruites avec lui au point 6. Quadlet ne supprime ni le réseau ni le volume quand son fichier disparaît (à vérifier) : d'où les `rm` explicites. Si `podman auto-update --dry-run` ne liste plus rien, on lance `systemctl disable --now podman-auto-update.timer` (MAINT-02).
6. **Fichiers et filets** :
   - `sudo rm -r /etc/mailpit` : fichiers d'environnement (`MP_UI_AUTH`, jetons `php-*`) et `certs/` (copie de la clé privée) ;
   - `/opt/mailpit-src` est supprimé, sauf s'il sert au déploiement de `v2/*` ([7.1](007-01-application-configuration-et-deploiement.md)) ;
   - le kit `/root/retour-jalon-2/` est détruit, avec les fichiers Quadlet des relais PHP déposés en 8.4. [2.11](002-11-procedure-de-retour-arriere.md) et le retour arrière par domaine de [8.2](008-02-bascule-progressive-par-domaine.md) sont marqués « caducs » dans `v2/postfix/README.md`. Le contrôle hebdomadaire des dates du certificat quitte la maintenance.
7. **Hook Certbot** (TLS-03) :
   - Nouveau `/usr/local/bin/amnesic-cert-deploy.sh` (755). Si [2.4](002-04-tls-et-certbot.md) a retenu la copie dans `/etc/postfix/tls/`, ses deux lignes `install` y restent, vers ce dossier.
     ```sh
     #!/bin/sh
     # Appelé par Certbot après chaque obtention / renouvellement de mail.mondomaine.fr.
     # Postfix relit le certificat à chaque reload : aucune connexion coupée.
     set -e
     /usr/sbin/postfix reload
     ```
   - Dans `mail.mondomaine.fr.conf`, la clé du hook (`renew_hook`, à vérifier) pointe vers ce script. `certbot reconfigure` peut faire cette modification, selon la version (à vérifier).
   - Essais : `sudo RENEWED_LINEAGE=/etc/letsencrypt/live/mail.mondomaine.fr /usr/local/bin/amnesic-cert-deploy.sh`, puis `certbot renew --dry-run`. On supprime ensuite `mailpit-cert-deploy.sh`. Le hook de l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)) n'est pas touché.
8. **ufw** (NET-01) : `sudo ufw status numbered` est copié au journal avant et après.
   - **Supprimées** : les règles qui visent `10.89.25.0/24`, `10.89.25.1`, `10.89.26.0/24` et `10.89.26.1`. Comme en [Partie 7](../../../docs/mailpit/07-relay.md) : `sudo ufw status numbered`, puis `sudo ufw delete <numéro>`, du plus grand numéro au plus petit, car la numérotation change à chaque suppression. On peut aussi redonner la règle : `sudo ufw route delete allow from 10.89.25.0/24` pour une règle routée, `sudo ufw delete allow proto udp from 10.89.25.0/24 to 10.89.25.1 port 53` pour une règle DNS.
   - **Selon le cas** : `ufw route allow from 10.88.0.0/16` ne part que si plus aucun conteneur n'utilise le réseau par défaut (`podman ps --format '{{.Names}} {{.Networks}}'`).
   - **Gardées** : `ufw allow 25/tcp` et les règles du réseau du relais Elixir ([7.1](007-01-application-configuration-et-deploiement.md)).
9. **Jetons et IP du relais PHP** (R8 de [1.7](001-07-strategie-de-bascule-et-communication.md)) :
   - retirer `php-prod` du secret `API_RELAY_TOKENS` et redémarrer `amnesic-api` au créneau de R10 ([4.1](004-01-authentification-du-relais.md)). Même chose pour `php-preprod` sur `amnesic-api-preprod` (`php-preprod-2` a déjà été retiré à la fin de la répétition de [6.4](006-04-recette-de-preproduction.md)) ;
   - le journal doit montrer `[auth] jetons du relais acceptés : elixir-prod`, et `SELECT label, removed_at FROM relay_tokens ORDER BY label;` donner un `removed_at` à `php-prod` ;
   - en cas A, retirer `10.89.25.0/24` et `10.89.26.0/24` de `API_RELAY_ALLOWED_IPS`, en gardant l'adresse du relais Elixir. En cas B, il n'y a rien à retirer : l'IP de la box est commune aux deux relais.
10. **Sauvegarde et supervision** :
    - les commandes des deux archives de [2.12](002-12-bascule-documentation-et-observation.md) sont réécrites dans `v2/postfix/README.md`. L'archive des secrets perd `/etc/mailpit` et `/root/retour-jalon-2`, et garde `/etc/letsencrypt`, `ovh.ini` et les secrets Podman du relais. L'archive de configuration remplace `mailpit-cert-deploy.sh` par `amnesic-cert-deploy.sh`, tous deux nommés explicitement (un motif `*cert-deploy.sh` prendrait aussi le hook de l'API, sauvegardé par [3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
    - rien n'est ajouté ici : la configuration du relais est entrée en [8.1](008-01-transport-lmtp-et-file.md), les fichiers `amnesic-domains*` en [8.6](008-06-domaines-synchronises.md). On vérifie seulement qu'ils sont dans la nouvelle archive. Ni le spool, ni la file Postfix ne sont sauvegardés (point 6 de 3.8) ;
    - restauration essayée : les deux archives sont extraites dans un dossier temporaire, celle des secrets après déchiffrement, puis `postconf -c <copie>/etc/postfix -n` est lancé sans erreur et `diff -r` avec le serveur ;
    - les anciennes archives des secrets contiennent encore `relay.env` et `MP_UI_AUTH`. Ces jetons ne donnent plus accès à rien : c'est noté, sans autre action (comme en [6.7](006-07-retrait-d-ovh.md)).
11. **Dépôt et CI** :
    - `v2/postfix/` perd les gabarits Mailpit du serveur : services `mailpit*`, Quadlets de préproduction (`preprod/`), `regex-mailpit.sh` ;
    - S10b de [2.9](002-09-ci-de-la-configuration-postfix.md) est déjà retiré depuis le palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md), qui a porté les scénarios du banc sur le relais ; S21 de [8.1](008-01-transport-lmtp-et-file.md) garde la mutation sur `soft_bounce`. Le contrôle statique de 2.9 ne vise plus que `amnesic*` ;
    - **restent jusqu'à [9.4](009-04-retrait-du-code-v1.md)** : les conteneurs Mailpit du banc `v2/postfix/banc/` (capture directe du corpus de [1.5](001-05-corpus-mime-de-reference.md), intégration de [8.4](008-04-import-depuis-mailpit.md)), le corpus figé en fichiers, le code et la CI de `relay/`. Aucune étape du jalon 8 ne compte sur leur retrait.
12. **Communication et clôture** :
    - **J-7** : plus d'interface Mailpit ; la copie brute de 7 jours est l'archive du relais ([7.8](007-08-refus-archive-et-commandes.md)) ;
    - **page Statut** : le relais `php-prod` y reste « Déconnecté » jusqu'à la purge des pings de plus de 48 h ([3.6](003-06-retention-et-maintenance.md), R-HB-09) ;
    - **J0** : PR de [8.7](008-07-documentation-du-relais-et-textes.md) fusionnée, puis message de fin aux publics A1 à A4 ;
    - **journal signé** : ce qui a été retiré, quand, sorties des contrôles, `total` de Mailpit relevé au point 2.

## Comportements à préserver

| V1 | Après le retrait | Écart |
|---|---|---|
| Interface Mailpit par tunnel : mails non relayés, refusés (UI-01) | Commandes du relais ([7.8](007-08-refus-archive-et-commandes.md)), page Statut, `postqueue -p` | Voulu, annoncé |
| Copie brute 7 jours, renvoi par retrait du tag `relayed` (R-TAG-02, Q-05) | Archive du spool, commande de renvoi | Assuré depuis [8.4](008-04-import-depuis-mailpit.md) |
| Jamais de rebond (D8) | `soft_bounce=yes` sur `amnesic*`, contrôle de 2.9 | — |
| Hook qui redémarre Mailpit (TLS-03) | `postfix reload` seul, script renommé | Voulu : aucune coupure |
| Retour vers Mailpit ([2.11](002-11-procedure-de-retour-arriere.md), par domaine en 8.2) | Impossible | Point de non-retour (R9) |
| Sauvegarde du volume et de `/etc/mailpit` (MAINT-04) | Deux archives de 2.12, configuration et secrets chiffrés, sans aucun mail ni spool ([D26](001-01-decisions-architecture.md)) | Exploitation (README) |

Le contrat `/v1` ne change pas ici : les changements visibles sont ceux de la ligne « 8 » de [1.7](001-07-strategie-de-bascule-et-communication.md). Aucun écart n'est à ajouter au registre de [001-03](001-03-specification-du-contrat-v1.md).

## Tests

- **Après le retrait**, en préproduction puis en production :
  - aucun `mailpit` dans `systemctl list-units --all 'mailpit*'`, `podman ps -a`, `podman volume ls`, `podman network ls` ni `podman images` ;
  - `ss -ltnp | grep -E ':(1025|1026|8025|8026) '` et `ufw status | grep -E '10\.89\.2[56]\.'` ne renvoient rien ;
  - `postfix check` reste muet. `postconf -M | grep -E '^(mailpit|amnesic)'` ne montre que `amnesic` et `amnesic_preprod`, et `postconf -P | grep soft_bounce` ne cite que `amnesic/unix/soft_bounce` et `amnesic_preprod/unix/soft_bounce`, à `yes` ;
  - un vrai mail depuis Internet ([Partie 3](../../../docs/mailpit/03-test.md)) arrive dans l'API en quelques secondes. `swaks --to x@gmail.com --quit-after RCPT` reçoit `550`. Un mail vers `preprod.test.mondomaine.fr` arrive dans l'API de préproduction ;
  - TLS : `openssl s_client -starttls smtp -connect mail.mondomaine.fr:25` donne `Verify return code: 0 (ok)` après le lancement manuel du hook ;
  - un `POST /v1/health` avec l'ancien jeton `php-prod` reçoit `401`. On efface ensuite la variable qui le contenait ;
  - script de rejeu de [8.3](008-03-recette-de-bout-en-bout.md) (`v2/relay/test/recette/run`) vert, `elixir-prod` « Connecté ». Le projet `production` de la suite de contrat n'est pas rejoué : son jeton `contrat` n'a existé que le temps de la recette de chaque palier de [8.2](008-02-bascule-progressive-par-domaine.md) ;
  - après `reboot`, `systemctl --failed` est vide et aucun conteneur Mailpit n'est recréé.
- **CI** :
  - S21 vert, contrôle statique sur `amnesic*` seul ; conteneurs Mailpit du banc toujours présents ;
  - mutation : sans `soft_bounce` sur `amnesic`, S21 doit échouer ;
  - injection de pannes de [7.10](007-10-tests-et-ci.md) verte sur le commit étiqueté.

## Critères d'acceptation

- [ ] Préalables et décision notés, retrait annoncé à J-7, aucune fenêtre ouverte.
- [ ] Ni unité, ni conteneur, ni volume, ni image, ni réseau, ni port Mailpit, en production comme en préproduction. `/etc/mailpit` et le kit de 2.11 sont supprimés.
- [ ] `postconf` ne cite plus `mailpit`. `soft_bounce=yes` est sur chaque service `amnesic*` et le contrôle de 2.9 est vert.
- [ ] `amnesic-cert-deploy.sh` est déclaré et essayé, l'ancien hook supprimé, et le certificat présenté est valide.
- [ ] ufw n'a plus de règle `10.89.25` ni `10.89.26`.
- [ ] `php-prod` et `php-preprod` ont un `removed_at`, et l'ancien jeton reçoit `401`.
- [ ] Les deux archives de 2.12 n'ont plus ni `/etc/mailpit` ni le kit de 2.11, nomment `amnesic-cert-deploy.sh` (sans motif `*cert-deploy.sh`), et leur restauration est essayée.
- [ ] Vrai mail reçu dans l'API, script de rejeu vert, redémarrage sans unité en échec.
- [ ] Message de fin envoyé, journal signé, procédures de retour marquées caduques.

## Points d'attention

> ⚠️ Postfix d'abord. Si l'on retire un service `mailpit*` encore cité par `relay_transport` ou par la table `transport`, les mails passent en `deferred` : ils ne sont pas perdus, mais ils restent bloqués (à vérifier en préproduction).

- **Irréversible.** Après `podman volume rm`, il n'y a plus de rejeu depuis Mailpit. Le seul filet est l'archive du relais : un spool abîmé fait perdre la copie de 7 jours.
- **Fichiers Quadlet.** Au démarrage, Quadlet régénère les unités à partir des fichiers : un fichier oublié fait revenir Mailpit, qui reprendrait `127.0.0.1:1025`. Le `reboot` des tests le vérifie.
- **Mot de passe de `MP_UI_AUTH`.** S'il a servi ailleurs, il faut le changer là-bas.
- **Réseau par défaut.** La règle `10.88.0.0/16` peut encore servir à l'API (cas A) ou à la construction d'une image. Il faut vérifier avant de la retirer.
- **Redémarrage de l'API** pour révoquer le jeton : quelques secondes d'indisponibilité. Le relais Elixir réessaie, et le SDK relance.
