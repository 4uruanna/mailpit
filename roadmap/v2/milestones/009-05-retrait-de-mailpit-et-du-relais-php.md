# Étape 9.5 — Retrait de Mailpit et du relais PHP

> **Jalon** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) · **Dépend de** : [9.4](009-04-observation-et-vidange.md) (fenêtre close, vidange constatée), [9.6](009-06-documentation-de-la-reception.md) (PR de la partie 2 relue), [1.7](001-07-strategie-de-bascule-et-communication.md) (R9), [2.3 — Box, DNS et résolution locale](002-03-box-dns-et-resolution-locale.md), [2.5 — Sauvegardes hors de la maison](002-05-sauvegardes-hors-de-la-maison.md), [2.6](002-06-preproduction-sur-la-machine.md), [4.1](004-01-authentification-du-relais.md), [8.4](008-04-tls-et-certbot.md) · **Taille** : M

## Objectif

Plus rien de Mailpit ni du relais PHP ne reste sur la machine, en production comme en préproduction : ni unité, ni conteneur, ni volume, ni image, ni réseau Podman, ni règle ufw, ni fichier dans `/etc/mailpit`, ni fragment de sauvegarde. Postfix ne connaît que ses services internes `amnesic` et `amnesic_preprod`, qui gardent `soft_bounce=yes` ([D8](001-01-decisions-architecture.md)). Le crochet Certbot ne fait plus que recharger Postfix. Les jetons `php-prod` et `php-preprod` sont révoqués ([D23](001-01-decisions-architecture.md)). Le port `2525` n'est plus redirigé par la box ni ouvert dans ufw. C'est le point de non-retour du jalon 9 (R9) : pour revenir à Mailpit, il faudrait le réinstaller.

## Existant V1

- **Mailpit** (SYS-01, [Partie 1](../../../docs/mailpit/01-podman.md)) :
  - Quadlet `/etc/containers/systemd/mailpit.container`, image épinglée `docker.io/axllent/mailpit:vX.Y.Z` ([D27](001-01-decisions-architecture.md)), volume `mailpit-data` ;
  - `/etc/mailpit/mailpit.env` (600, avec `MP_UI_AUTH`, `MP_SMTP_TLS_*` et `MP_MAX_AGE=7d`) et `/etc/mailpit/certs/` ;
  - ports `127.0.0.1:1025` depuis [9.3](009-03-bascule-de-production.md) et `127.0.0.1:8025` (interface par tunnel SSH, UI-01).
- **Relais PHP** (SYS-02, [Partie 7](../../../docs/mailpit/07-relay.md)) : `mailpit-relay.container` et le drop-in `mailpit-relay.container.d/` de [6.5](006-05-bascule-de-production.md), rangés dans le kit de retour par [9.4](009-04-observation-et-vidange.md) ; image `localhost/mailpit-relay:latest`, construite depuis `/opt/mailpit-src/relay` ; `/etc/mailpit/relay.env` et `relay.env.phoenix` (jeton `php-prod`) ; réseau `mailpit.network` (`10.89.25.0/24`, `aardvark-dns` sur `10.89.25.1`).
- **Préproduction V1** ([2.6](002-06-preproduction-sur-la-machine.md)) : `mailpit-preprod.container` (`127.0.0.1:1026` et `:8026`), volume `mailpit-preprod-data`, `mailpit-preprod.network` (`10.89.26.0/24`), `mailpit-relay-preprod.container` (dans le kit), `/etc/mailpit/mailpit-preprod.env` et `relay-preprod.env` (jeton `php-preprod`).
- **ufw** (NET-01, [Partie 7, étape 1](../../../docs/mailpit/07-relay.md)) : règle routée vers `10.89.25.0/24` port 1025, gardée pour un retour arrière ; `ufw route allow from 10.89.25.0/24` et les deux règles DNS vers `10.89.25.1` port 53 ; les règles DNS de `10.89.26.0/24` vers `10.89.26.1` ; `ufw route allow from 10.88.0.0/16`, qui sert à construire l'image du relais ; `2525/tcp`, ouvert pour les recettes ([8.1](008-01-installation-et-socle-sans-envoi.md), point 8).
- **Crochet Certbot** ([8.4](008-04-tls-et-certbot.md), TLS-03) : `/usr/local/bin/mailpit-cert-deploy.sh` copie le certificat dans `/etc/mailpit/certs`, redémarre Mailpit s'il tient le port 25, puis lance `postfix reload`. Il est déclaré dans `/etc/letsencrypt/renewal/mail.mondomaine.fr.conf`.
- **Filets gardés jusqu'ici** : kit `/root/retour-jalon-9/` de [9.2](009-02-procedure-de-retour-arriere.md) ; contrôle hebdomadaire de la date de `/etc/mailpit/certs/fullchain.pem` ; scénario `retour` en CI.
- **Sauvegarde** ([2.5](002-05-sauvegardes-hors-de-la-maison.md), MAINT-04) : fragment `/etc/amnesic/backup.d/reception-v1.conf` (Quadlets `mailpit*` et `mailpit-relay*`, `mailpit-cert-deploy.sh` ; secrets : `/etc/mailpit`), « retiré en 9.5 ». Aucun mail n'est sauvegardé ([D26](001-01-decisions-architecture.md)).
- **API** : `API_RELAY_TOKENS` contient `php-prod` et `elixir-prod` (en préproduction : `php-preprod` et `elixir-preprod`) ; `API_RELAY_ALLOWED_IPS` contient `10.89.25.0/24` et `10.89.31.0/24` (en préproduction : `10.89.26.0/24` et `10.89.32.0/24`).

## Travail à réaliser

1. **Préalables**, notés au journal (R11) :
   - la fenêtre de [9.4](009-04-observation-et-vidange.md) est close, `v2-jalon-9` posé ; la vidange est constatée ; `systemctl status mailpit-relay mailpit-relay-preprod` répond « unité introuvable » ;
   - les critères de sortie du jalon 9 sont cochés, sauf ceux que cette étape et la partie 2 de [9.6](009-06-documentation-de-la-reception.md) remplissent ;
   - le retrait est annoncé depuis au moins 7 jours (message de fin du J0 de [9.3](009-03-bascule-de-production.md), R9), sa date a été confirmée ou reportée à la clôture de 9.4, et aucune fenêtre n'est ouverte ; la PR de la partie 2 de 9.6 est relue ; l'exploitant a pris la décision « go retrait » ;
   - `sudo grep MP_WEBHOOK_URL /etc/mailpit/mailpit.env /etc/mailpit/mailpit-preprod.env` noté au journal : seules `http://mailpit-relay:8080/hook` et `http://mailpit-relay-preprod:8080/hook` sont attendues. Toute autre URL (application tierce, WH-01) est signalée et reprise dans le message de fin de V2 ([10.3](010-03-sdk-et-utilisateurs.md), [10.1](010-01-tutoriel-d-installation-v2.md)).
2. **Ce qui reste dans Mailpit** : relever le `total` de `curl -s -u admin 'http://127.0.0.1:8025/api/v1/messages?limit=1'` (même appel sur le port 8026). `curl` demande alors le mot de passe : il n'apparaît ni dans l'historique ni dans la liste des processus. Après 7 jours sans livraison, la purge `MP_MAX_AGE` doit l'avoir vidé (sa fréquence est à vérifier).
   - **`total` à 0** : attendu, noté au journal.
   - **`total` supérieur à 0** : on cherche pourquoi avant tout retrait. Un mail tagué `relayed` est déjà dans l'API ; un mail `relay-failed` a été expliqué en 9.4 ; un mail sans tag bloque le go, car il n'a jamais été relayé : le relais PHP est relancé depuis le kit pour le relayer. Aucun export du volume n'est fait : les mails ne sont jamais sauvegardés ([D26](001-01-decisions-architecture.md)).
3. **Répétition sur la préproduction** (R1, R2) : on retire d'abord la chaîne V1 de préproduction, avec les points 4 à 8. Chaque contrôle de « Tests » est rejoué, et la durée est chronométrée.
4. **Postfix d'abord** : vérifier qu'il ne cite plus rien de Mailpit. `postconf -n | grep -i -e mailpit -e 1025` et `postconf -M | grep -e mailpit -e vidange` restent vides ; `postconf -h master_service_disable` est vide ; `postconf -n` est égal au gabarit. `soft_bounce` n'est jamais global : il reste sur `amnesic` et `amnesic_preprod` ([8.3](008-03-transport-lmtp-et-file.md)).
5. **Unités, conteneurs, volumes, images** :

   ```bash
   sudo systemctl stop mailpit mailpit-preprod
   sudo rm /etc/containers/systemd/{mailpit.container,mailpit.network} \
     /etc/containers/systemd/{mailpit-preprod.container,mailpit-preprod.network}
   sudo systemctl daemon-reload
   sudo podman network rm mailpit mailpit-preprod
   sudo podman volume rm mailpit-data mailpit-preprod-data
   sudo podman image rm docker.io/axllent/mailpit:vX.Y.Z localhost/mailpit-relay:latest && sudo podman image prune -f
   ```

   Les relais PHP ne sont plus dans `/etc/containers/systemd` : leurs fichiers sont dans le kit, détruit au point 6. Quadlet ne supprime ni le réseau ni le volume quand son fichier disparaît (à vérifier) : d'où les `rm` explicites. Si `podman auto-update --dry-run` ne liste plus rien, on lance `systemctl disable --now podman-auto-update.timer` (MAINT-02).
6. **Fichiers et filets** :
   - `sudo rm -r /etc/mailpit` : fichiers d'environnement (`MP_UI_AUTH`, jetons `php-*`) et `certs/` (copie de la clé privée) ;
   - `/opt/mailpit-src` est supprimé, sauf s'il sert au déploiement de `v2/*` ([7.11](007-11-installation-et-mise-en-service.md)) ;
   - le kit `/root/retour-jalon-9/` est détruit, avec les Quadlets des relais PHP et les fichiers `raisons*.txt` de 9.4 ;
   - [9.2](009-02-procedure-de-retour-arriere.md) est marquée « caduque » dans `v2/postfix/README.md` ; le contrôle hebdomadaire des dates du certificat quitte la maintenance.
7. **Crochet Certbot** (TLS-03) :
   - nouveau `/usr/local/bin/amnesic-cert-deploy.sh` (755), versionné à la place de `v2/postfix/mailpit-cert-deploy.sh`. Si [8.4](008-04-tls-et-certbot.md) a retenu la copie dans `/etc/postfix/tls/`, ses lignes `install` y restent :

     ```sh
     #!/bin/sh
     # Appelé par Certbot après chaque obtention / renouvellement de mail.mondomaine.fr.
     # Postfix relit le certificat à chaque reload : aucune connexion coupée.
     set -e
     /usr/sbin/postfix reload
     ```

   - dans `mail.mondomaine.fr.conf`, la clé du crochet (`renew_hook`, à vérifier) pointe vers ce script ; `certbot reconfigure` peut faire cette modification, selon la version (à vérifier) ;
   - essais : `sudo RENEWED_LINEAGE=/etc/letsencrypt/live/mail.mondomaine.fr /usr/local/bin/amnesic-cert-deploy.sh`, puis `certbot renew --dry-run`. On supprime ensuite `mailpit-cert-deploy.sh`. Le crochet de l'API, `amnesic-api-cert-deploy.sh`, n'est pas touché.
8. **ufw** (NET-01) : `sudo ufw status numbered` est copié au journal avant et après.
   - **Supprimées** : les règles qui visent `10.89.25.0/24`, `10.89.25.1`, `10.89.26.0/24` et `10.89.26.1`, et `2525/tcp`. Comme en [Partie 7](../../../docs/mailpit/07-relay.md) : `sudo ufw delete <numéro>`, du plus grand numéro au plus petit, car la numérotation change à chaque suppression. On peut aussi redonner la règle : `sudo ufw route delete allow from 10.89.25.0/24`, `sudo ufw delete allow proto udp from 10.89.25.0/24 to 10.89.25.1 port 53`, `sudo ufw delete allow 2525/tcp`.
   - **Selon l'usage** : `ufw route allow from 10.88.0.0/16` ne part que si plus aucun conteneur n'utilise le réseau par défaut (`podman ps --format '{{.Names}} {{.Networks}}'`) et qu'aucune construction d'image n'en a besoin.
   - **Gardées** : `25/tcp`, `443` et les règles du réseau du relais Elixir ([7.11](007-11-installation-et-mise-en-service.md)).
   - Le script de pare-feu de [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) est aligné dans la même PR.
9. **Box** ([2.3](002-03-box-dns-et-resolution-locale.md)) : la redirection TCP `2525` est retirée si elle reste ; seules restent `25` et `443`. Contrôle depuis l'extérieur : `swaks --server mail.mondomaine.fr --port 2525` ne joint rien.
10. **Jetons et IP du relais PHP** (R8) :
    - retirer `php-prod` de `API_RELAY_TOKENS` et `10.89.25.0/24` de `API_RELAY_ALLOWED_IPS`, en gardant `10.89.31.0/24`, puis redémarrer `amnesic-api` au créneau de R10 ([4.1](004-01-authentification-du-relais.md)). Ce redémarrage déploie aussi la release de la partie 2 de [9.6](009-06-documentation-de-la-reception.md) (page Statut sans variante PHP). Même chose pour `php-preprod` et `10.89.26.0/24` sur `amnesic-api-preprod` ;
    - le journal montre `[auth] jetons du relais acceptés : elixir-prod`, et `SELECT label, removed_at FROM relay_tokens ORDER BY label;` donne un `removed_at` à `php-prod`.
11. **Sauvegarde** ([D26](001-01-decisions-architecture.md)) :
    - le fragment `reception-v1.conf` est retiré, et `amnesic-cert-deploy.sh` entre dans le fragment de Postfix de [8.1](008-01-installation-et-socle-sans-envoi.md), dans le même changement : un chemin cité par deux fragments est une erreur ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ;
    - `amnesic-backup` lancé, témoin `last-success` à jour ; restauration à blanc de 2.5 : `postconf -c <copie>/etc/postfix -n` sans erreur et `diff -r` avec la machine ;
    - les anciennes archives des secrets contiennent encore `/etc/mailpit` (`MP_UI_AUTH`, jetons `php-*`). Ces jetons ne donnent plus accès à rien : c'est noté, sans autre action (comme en [6.7](006-07-retrait-d-ovh.md)).
12. **Dépôt et CI** :
    - `v2/postfix/` perd `regex-mailpit.sh`, la branche Mailpit du crochet et le scénario `retour` de 9.2 ; S21 de [8.9](008-09-ci-de-la-configuration-postfix.md) ne teste plus `regex-mailpit.sh` ;
    - **restent jusqu'à [10.4](010-04-retrait-du-code-v1.md)** : le banc V1 de [1.5](001-05-corpus-mime-de-reference.md) avec son Mailpit épinglé, le corpus figé en fichiers, le code et la CI de `relay/`. Aucune étape du jalon 9 ne compte sur leur retrait.
13. **Communication et clôture** :
    - l'annonce du retrait, envoyée dans le message de fin du J0 de 9.3 et reprise à la clôture de 9.4 avec la date retenue, dit : plus d'interface Mailpit ; la copie brute de 7 jours est l'archive du relais ([7.8](007-08-refus-archive-et-commandes.md)) ;
    - J0 : PR de la partie 2 de 9.6 fusionnée, puis message de fin aux publics A1 à A4 ;
    - journal signé : ce qui a été retiré, quand, sorties des contrôles, `total` de Mailpit relevé au point 2.

## Comportements à préserver

| V1 | Après le retrait | Écart |
|---|---|---|
| Interface Mailpit par tunnel : mails non relayés, refusés (UI-01) | commandes du relais ([7.8](007-08-refus-archive-et-commandes.md)), page Statut, `postqueue -p` | voulu, annoncé |
| Copie brute de 7 jours, renvoi par retrait du tag `relayed` (R-TAG-02, Q-05) | archive du relais, `amnesic-relay resend` | assuré depuis le J0 de 9.3 |
| Jamais de rebond ([D8](001-01-decisions-architecture.md)) | `soft_bounce=yes` sur `amnesic*`, contrôle statique de 8.9 | — |
| Crochet qui redémarre Mailpit (TLS-03) | `postfix reload` seul, script renommé | voulu : aucune coupure |
| Retour vers Mailpit ([9.2](009-02-procedure-de-retour-arriere.md)) | impossible | point de non-retour (R9) |
| Sauvegarde du volume et de `/etc/mailpit` (MAINT-04) | fragments de 2.5, sans aucun mail ni file ([D26](001-01-decisions-architecture.md)) | exploitation (README) |

Le contrat `/v1` ne change pas ici : les changements visibles sont ceux de la ligne « 9 » de [1.7](001-07-strategie-de-bascule-et-communication.md). Aucun écart n'est à ajouter au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **Après le retrait**, en préproduction puis en production :
  - aucun `mailpit` dans `systemctl list-units --all 'mailpit*'`, `podman ps -a`, `podman volume ls`, `podman network ls` ni `podman images` ;
  - `ss -ltnp | grep -E ':(1025|1026|2525|8025|8026) '` et `ufw status | grep -E '10\.89\.2[56]\.|2525'` ne renvoient rien ;
  - `postfix check` n'écrit que l'avertissement admis en [8.3](008-03-transport-lmtp-et-file.md) sur les sous-dossiers de `private/` ; `postconf -M | grep -E '^(mailpit|vidange|amnesic)'` ne montre que `amnesic` et `amnesic_preprod` ; `postconf -P | grep soft_bounce` ne cite que `amnesic/unix/soft_bounce` et `amnesic_preprod/unix/soft_bounce`, à `yes` ;
  - un vrai mail depuis Internet ([Partie 3](../../../docs/mailpit/03-test.md)) arrive dans l'API en quelques secondes ; `swaks --to x@gmail.com --quit-after RCPT` reçoit `550` ; un mail vers `preprod.test.mondomaine.fr` arrive dans l'API de préproduction ;
  - TLS : `openssl s_client -starttls smtp -connect mail.mondomaine.fr:25` donne `Verify return code: 0 (ok)` après le lancement manuel du crochet ;
  - un `POST /v1/health` avec l'ancien jeton `php-prod` reçoit `401`. On efface ensuite la variable qui le contenait ;
  - vérification sans la suite (R7), dont le jeton `contrat` n'existe plus : sonde `swaks` depuis l'extérieur vers une adresse de l'organisation de test, lue par `GET /v1/messages?wait=60` avec son jeton `mpt_` ; script de rejeu de [9.1](009-01-recette-de-bout-en-bout.md) vert ; `elixir-prod` « Connecté » ;
  - après `reboot`, `systemctl --failed` est vide et aucun conteneur Mailpit n'est recréé.
- **CI** : contrôle statique de [8.9](008-09-ci-de-la-configuration-postfix.md) vert ; mutation « `soft_bounce` retiré de `amnesic` » toujours rouge ; injection de pannes de [7.10](007-10-tests-et-ci.md) verte sur le commit étiqueté.

## Critères d'acceptation

- [ ] Préalables et décision notés, retrait annoncé au moins 7 jours avant, aucune fenêtre ouverte.
- [ ] Ni unité, ni conteneur, ni volume, ni image, ni réseau, ni port Mailpit, en production comme en préproduction. `/etc/mailpit` et le kit de 9.2 sont supprimés.
- [ ] `postconf` ne cite plus `mailpit` ; `soft_bounce=yes` est sur chaque service `amnesic*`.
- [ ] `amnesic-cert-deploy.sh` est déclaré et essayé, l'ancien crochet supprimé, le certificat présenté valide.
- [ ] ufw n'a plus de règle `10.89.25`, `10.89.26` ni `2525` ; la box ne redirige plus `2525`.
- [ ] `php-prod` et `php-preprod` ont un `removed_at`, et l'ancien jeton reçoit `401`.
- [ ] `reception-v1.conf` retiré, `amnesic-cert-deploy.sh` sauvegardé par le fragment de Postfix, restauration à blanc essayée.
- [ ] Vrai mail reçu dans l'API, sonde et script de rejeu verts, redémarrage sans unité en échec.
- [ ] Message de fin envoyé, journal signé, procédure de retour marquée caduque.

## Points d'attention

> ⚠️ Postfix d'abord. Si un service de vidange de [9.2](009-02-procedure-de-retour-arriere.md) ou un `relay_transport` vers `127.0.0.1:1025` était resté, les mails passeraient en `deferred` au retrait de Mailpit : pas perdus, mais bloqués. Le point 4 le vérifie.

- **Irréversible.** Après `podman volume rm`, il n'y a plus de rejeu depuis Mailpit. Le seul filet est l'archive du relais : une base `amnesic_relay` perdue fait perdre la copie de 7 jours.
- **Fichiers Quadlet.** Au démarrage, Quadlet régénère les unités à partir des fichiers : un fichier oublié fait revenir Mailpit, qui reprendrait `127.0.0.1:1025`. Le `reboot` des tests le vérifie.
- **Mot de passe de `MP_UI_AUTH`.** S'il a servi ailleurs, il faut le changer là-bas.
- **Réseau par défaut.** La règle `10.88.0.0/16` peut encore servir à la construction d'une image. Il faut vérifier avant de la retirer.
- **Redémarrage de l'API** pour révoquer les jetons : quelques secondes d'indisponibilité. Le relais Elixir réessaie, et le SDK relance.
