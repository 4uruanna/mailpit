# Étape 2.2 — Réception V1 sur la machine

> **Jalon** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Dépend de** : [2.1 — État des lieux et socle du serveur](002-01-etat-des-lieux-et-socle-du-serveur.md), [2.3 — Box, DNS et résolution locale](002-03-box-dns-et-resolution-locale.md) (bail fixe, redirection 25) · **Taille** : S

## Objectif

Mailpit et le relais PHP de production tournent sur la machine à la maison ([D4](001-01-decisions-architecture.md)), avec les mêmes versions et la même configuration qu'avant. Aucun mail n'est perdu pendant le déménagement, et l'ancien hôte est vidé puis arrêté.

L'étape est **sans objet** si l'état des lieux de [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) constate qu'ils tournent déjà sur la machine. On le consigne alors au README de `v2/server`, avec les contrôles du point 7, et on passe à la suite.

## Existant V1

- **Installation** : [Partie 1](../../../docs/mailpit/01-podman.md) (Podman, `mailpit.env`, Quadlet `mailpit.container`, `PublishPort=25:1025` et `127.0.0.1:8025:8025`), [Partie 4](../../../docs/mailpit/04-tls.md) (Certbot dans `/opt/certbot`, plugin `dns-ovh`, `/root/.secrets/ovh.ini`, crochet `/usr/local/bin/mailpit-cert-deploy.sh`), [Partie 7](../../../docs/mailpit/07-relay.md) (réseau `mailpit` en `10.89.25.0/24`, image `localhost/mailpit-relay:latest` construite depuis `/opt/mailpit-src`, `/etc/mailpit/relay.env`, Quadlet `mailpit-relay.container`).
- **Image de Mailpit** épinglée par tag et empreinte depuis [1.5](001-05-corpus-mime-de-reference.md) ([D27](001-01-decisions-architecture.md)).
- **DNS** ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md)) : A `mail.mondomaine.fr` vers `IP_DU_SERVEUR`, MX de `test.mondomaine.fr` (et des domaines des organisations) vers `mail.mondomaine.fr.`, TTL par défaut d'OVH.
- **API PHP** ([api/README.md](../../../api/README.md)) : le relais n'est accepté que depuis une IP de `webhook.allowed_ips` (sinon `403` et une ligne `[ip-filter]` dans `var/log/api.log`). Le relais appelle l'API en IPv4 depuis son conteneur.
- **File du relais PHP** : c'est Mailpit. Un mail est à relayer tant qu'il n'a pas le tag `relayed` ; `podman exec mailpit-relay php /app/bin/status.php` affiche les mails en attente et refusés ([Partie 7](../../../docs/mailpit/07-relay.md)).
- **Sauvegardes** ([Partie 5](../../../docs/mailpit/05-maintenance.md)) : archive `tar` de `/etc/mailpit`, du Quadlet, du crochet, de `/etc/letsencrypt` et de `/root/.secrets/ovh.ini`.

## Travail à réaliser

Le déménagement ne change aucun logiciel : il suit [R2](001-07-strategie-de-bascule-et-communication.md), [R3](001-07-strategie-de-bascule-et-communication.md) et [R11](001-07-strategie-de-bascule-et-communication.md) (retour arrière écrit, go chiffré, journal), sans fenêtre d'observation. Le créneau est choisi selon [R10](001-07-strategie-de-bascule-et-communication.md).

1. **Préparer, quelques jours avant** :
   - abaisser le TTL de l'enregistrement A `mail` à 300 s, au moins une durée de l'ancien TTL avant le jour J ;
   - ajouter l'IPv4 publique de la box (`IP_DU_SERVEUR`) dans `webhook.allowed_ips` de l'API PHP, à côté de l'ancienne : le relais de la machine sortira par la box ;
   - relever sur l'ancien hôte : ligne `Image=` du Quadlet, commit du relais (`git -C /opt/mailpit-src rev-parse HEAD`), contenu de `/etc/mailpit/` (sans recopier les secrets dans le journal).
2. **Installer sur la machine** en suivant les Parties 1, 4 et 7, avec les mêmes fichiers :
   - `mailpit.env` et `relay.env` copiés à l'identique par SSH, en `0600` ;
   - même ligne `Image=` (tag et empreinte) ; image du relais construite depuis le même commit ;
   - Certbot : venv dans `/opt/certbot`, nouveau jeton OVH limité comme en [Partie 4](../../../docs/mailpit/04-tls.md) dans `/root/.secrets/ovh.ini`, certificat de `mail.mondomaine.fr` redemandé par DNS-01 (la validation ne dépend pas de l'endroit où pointe le A), crochet reposé ;
   - règles ufw de [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) déjà en place ; redirection TCP 25 de la box vers la machine ([2.3](002-03-box-dns-et-resolution-locale.md)).
3. **Essais avant le jour J**, depuis la machine : `swaks --to essai@test.mondomaine.fr --server 127.0.0.1` arrive dans le Mailpit de la machine ; `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr` montre le nouveau certificat. Le relais de la machine reste arrêté : le mail d'essai sera relayé au démarrage, comme preuve de bout en bout.
4. **Go** noté au journal : TTL abaissé depuis assez longtemps, `allowed_ips` à jour, essais du point 3 passés, retour arrière relu.
5. **Bascule** :
   - démarrer `mailpit-relay` sur la machine ; le mail d'essai arrive dans l'API PHP ; la page Statut montre un ping de santé venu de la nouvelle IP ;
   - changer l'enregistrement A `mail` vers `IP_DU_SERVEUR` ;
   - vérifier `dig +short A mail.mondomaine.fr @1.1.1.1`, puis un mail réel venu d'Internet ([Partie 3](../../../docs/mailpit/03-test.md)).
6. **Vider puis arrêter l'ancien hôte** :
   - il reste en service tant que des expéditeurs ont l'ancienne adresse en cache ou réessaient : ses mails partent vers l'API PHP par son propre relais. Aucun doublon possible : chaque mail n'est que dans un Mailpit ;
   - l'arrêter quand il n'a reçu aucun mail depuis 24 h et que `status.php` y montre 0 en attente et 0 refusé (un refusé est d'abord expliqué) ;
   - ensuite : `systemctl stop mailpit-relay mailpit`, puis fichiers `mailpit*.container` et `mailpit.network` sortis de `/etc/containers/systemd/` (gardés à part jusqu'à la fin du suivi du point 7) et `systemctl daemon-reload` : une unité générée par Quadlet ne se désactive pas par `systemctl disable`. Ancienne IP retirée de `webhook.allowed_ips`, ancien jeton OVH révoqué ([Partie 5](../../../docs/mailpit/05-maintenance.md)), redirection 25 de l'ancien emplacement fermée s'il y en avait une ;
   - les mails déjà reçus par l'ancien hôte sont dans l'API ; son volume n'est pas recopié (le rejeu depuis Mailpit ne vaut que 7 jours). Le recopier reste possible avant le point 5 (`podman volume export`, puis `import`) : les mails marqués `relayed` ne repartent pas.
7. **Contrôles et suivi pendant 48 h** (une surveillance, pas une fenêtre au sens de [R4](001-07-strategie-de-bascule-et-communication.md)) : `systemctl is-active mailpit mailpit-relay`, `status.php` à 0 en attente, aucune ligne `[ip-filter]` dans le journal de l'API PHP, page Statut à jour, interface sur `127.0.0.1:8025` seulement (`ss -ltnp`). Le TTL remonte à sa valeur d'avant.
8. **Retour arrière** (écrit avant le jour J) : remettre le A `mail` sur l'ancienne adresse, arrêter le relais de la machine ; les mails reçus entre-temps par la machine y restent et son relais les envoie quand on le relance. Déclencheur : un mail réel qui n'arrive pas dans l'API dans les 15 minutes, ou `[ip-filter]` qu'on ne corrige pas tout de suite.

## Comportements à préserver

| V1 | Après 2.2 |
|---|---|
| SMTP public sur le port 25, STARTTLS avec le certificat de `mail.mondomaine.fr` | Identique, depuis la machine |
| Domaines acceptés (`MP_SMTP_ALLOWED_RECIPIENTS`), limites de Mailpit, rétention 7 jours et 4096 mails | `mailpit.env` recopié à l'identique |
| Relais PHP : même commit, mêmes variables, même jeton, même libellé | Identique ; IP de sortie changée et déclarée |
| Interface de Mailpit sur `127.0.0.1:8025` | Identique |
| MX vers `mail.mondomaine.fr.` | Inchangé : seul le A change |

Aucun écart au registre de [1.3](001-03-specification-du-contrat-v1.md) : les expéditeurs et les clients du SDK ne voient rien.

## Tests

Sur la machine et depuis l'extérieur, notés au journal :

- tests de la [Partie 1](../../../docs/mailpit/01-podman.md) (étape 5) et de la [Partie 3](../../../docs/mailpit/03-test.md) : mail local, mail réel depuis une messagerie publique, mail hors domaine refusé en `550` ;
- `openssl s_client` depuis un réseau extérieur : nom et dates du certificat ([Partie 4](../../../docs/mailpit/04-tls.md), étape 5) ;
- page Statut de l'API PHP : ping venu de la nouvelle IP, aucun mail en attente ;
- redémarrage de la machine : les deux services repartent et un mail réel arrive ensuite ;
- `certbot renew --dry-run` passe sur la machine.

## Critères d'acceptation

- [ ] L'état des lieux de [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) dit « sans objet », ou les points 1 à 7 sont faits et notés au journal.
- [ ] Un mail réel arrive dans l'API PHP par la machine ; `dig` rend `IP_DU_SERVEUR` pour `mail.mondomaine.fr`.
- [ ] Ligne `Image=` et commit du relais identiques à ceux de l'ancien hôte.
- [ ] L'ancien hôte est arrêté après sa vidange ; son IP n'est plus dans `webhook.allowed_ips` ; son jeton OVH est révoqué.
- [ ] Aucun mail perdu : chaque mail reçu par l'un ou l'autre hôte pendant la transition est dans l'API.

## Points d'attention

- Oublier `webhook.allowed_ips` donne des `403` au relais : les mails restent dans Mailpit, sans perte, mais rien n'arrive. Le premier ping de santé le montre.
- Un fournisseur d'accès qui bloque le port 25 entrant ou une IP non fixe arrête l'étape avant le point 5 : [1.1](001-01-decisions-architecture.md) le contrôle avant toute autre étape, et [2.3](002-03-box-dns-et-resolution-locale.md) de nouveau.
- Une option « SMTP » ou de protection de la box peut masquer STARTTLS : le contrôle `openssl s_client` se fait depuis l'extérieur, pas seulement en local ([2.3](002-03-box-dns-et-resolution-locale.md)).
- Les expéditeurs qui filtrent par IP le serveur de réception sont rares pour des mails de test ; un changement d'IP est tout de même annoncé aux administrateurs d'organisations par le canal de [1.7](001-07-strategie-de-bascule-et-communication.md).
- La sauvegarde V1 de la Partie 5 cesse d'être la référence : la configuration de la réception V1 entre dans le mécanisme de [2.5](002-05-sauvegardes-hors-de-la-maison.md).
