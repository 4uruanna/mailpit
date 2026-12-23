# Étape 2.7 — Supervision et coupures

> **Jalon** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Dépend de** : [2.1 — État des lieux et socle du serveur](002-01-etat-des-lieux-et-socle-du-serveur.md), [2.3 — Box, DNS et résolution locale](002-03-box-dns-et-resolution-locale.md), [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md), [2.5 — Sauvegardes hors de la maison](002-05-sauvegardes-hors-de-la-maison.md) · **Taille** : M

## Objectif

On sait, par écrit et par l'essai, ce qui se passe quand le courant, la box ou l'accès à Internet de la maison tombent : qui perd quoi, ce qui revient seul, et ce qu'on dit aux utilisateurs. L'exploitant est prévenu, où qu'il soit, d'une coupure vue d'Internet, d'une sonde en échec, d'une sauvegarde manquée ou d'un disque qui faiblit. Tous les services de la machine repartent seuls après une coupure de courant. Une machine à la maison est un point unique de panne ([D4](001-01-decisions-architecture.md)) : l'étape ne l'efface pas, elle le rend visible et borné.

## Existant V1

- **Machine allumée en permanence**, sans veille ([Partie 1](../../../docs/mailpit/01-podman.md#serveur-à-la-maison-derrière-une-box)) ; Quadlets avec `Restart=always` et `WantedBy=multi-user.target` ; redémarrage complet essayé en [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) (étape 5.4).
- **Contrôles à la main** ([Partie 5](../../../docs/mailpit/05-maintenance.md), MAINT-01 et MAINT-03) : chaque mois, `apt update && apt upgrade`, état du service (`systemctl status`, `ss -ltnp`, `journalctl`) et date du certificat ; tous les 2 à 3 mois, `pip install --upgrade` de Certbot et du plugin OVH, puis `certbot renew --dry-run` ; venv recréé après une montée majeure de Debian ; redirections revues après un reset de box. Let's Encrypt n'envoie plus de mail avant expiration : le renouvellement se vérifie soi-même.
- **Page Statut** de l'API PHP ([api/README.md](../../../api/README.md#page-statut)) : ping de santé du relais toutes les 30 s, état « Connecté », coupures de plus de 90 s sur 24 heures. Elle n'alerte personne : il faut l'ouvrir. Hébergée sur OVH Perso, elle reste lisible quand la maison est coupée.
- **Aucun canal d'alerte** : le serveur n'envoie aucun mail ([D8](001-01-decisions-architecture.md), [1.7](001-07-strategie-de-bascule-et-communication.md)), et le port 25 sortant est souvent bloqué par la box ([Partie 3](../../../docs/mailpit/03-test.md)).
- **SDK** ([sdk/README.md](../../../sdk/README.md)) : `maxRetries` de 2 après une erreur réseau, `408`, `429` ou `5xx`, délai doublé (8 s au plus), puis `ConnectionError`.

## Travail à réaliser

Fichiers dans `v2/server/supervision/` ; section « Coupures et alertes » du README de `v2/server`.

1. **Effets d'une coupure** (tableau du README, à relire à chaque jalon) :

   | Coupure | Effet | Retour |
   |---|---|---|
   | Courant (machine et box) | Port 25 injoignable : les expéditeurs gardent le mail et réessaient, sans refus (délai propre à chacun, souvent plusieurs jours, à vérifier). Avant [6.5](006-05-bascule-de-production.md), l'API sur OVH reste servie ; après, le SDK reçoit `ConnectionError` et le Dashboard ne répond plus | Démarrage seul (point 2) ; mails des expéditeurs reçus à leur nouvel essai ; minuteries rattrapées |
   | Box ou accès à Internet | Même effet vu d'Internet ; sur la machine, PostgreSQL, l'API et les relais tournent. Avant 6.5, le relais PHP n'atteint plus OVH : les mails déjà reçus attendent dans Mailpit | Retour de la box : bail, redirections et IP à vérifier ([2.3](002-03-box-dns-et-resolution-locale.md)) |
   | Machine seule (panne, mise à jour, redémarrage) | Comme une coupure de courant, sans perte de la box | `Restart=always`, ordre de démarrage |
   | PostgreSQL arrêté ou disque plein | Après 6.5 : l'API répond `503` ou `500`, les relais réessaient ; après [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), réponse temporaire aux domaines déclarés. Rien n'est refusé définitivement | Place libérée ([2.4](002-04-serveur-postgresql.md)), service relancé |

2. **Reprise automatique** :
   - BIOS réglé pour rallumer après une coupure ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) ;
   - toutes les unités de production en service activées (`WantedBy=multi-user.target`, `Restart=always`) : V1 aujourd'hui, puis `amnesic-api-preprod` ([3.9](003-09-release-proxy-tls-et-preproduction.md)) et les unités de [8.1](008-01-installation-et-socle-sans-envoi.md) ; `amnesic-api`, installée en [3.10](003-10-deploiement-et-instance-de-production.md) sans section `[Install]` et arrêtée (un redémarrage ne doit pas la lancer avant la reprise de [6.2](006-02-reprise-des-donnees.md)), ne l'est qu'au J0 de [6.5](006-05-bascule-de-production.md) ; `amnesic-relay`, installé en [7.11](007-11-installation-et-mise-en-service.md) sans section `[Install]` et jamais démarré, ne l'est qu'à sa première mise en marche en [9.1](009-01-recette-de-bout-en-bout.md), avant sa mise en production en [9.3](009-03-bascule-de-production.md) ; `postgresql`, `nginx` et `chrony` activés ;
   - heure : `chrony-wait.service` activé (à vérifier sur Debian 13), et `After=time-sync.target` dans les Quadlets de l'API et des relais Elixir ([3.9](003-09-release-proxy-tls-et-preproduction.md), [7.11](007-11-installation-et-mise-en-service.md)) : sans pile ni réseau au démarrage, l'horloge peut être fausse, et l'ordre de la file en dépend ([7.3](007-03-file-d-attente-postgresql.md)). Box absente au démarrage : l'attente expire et les services démarrent quand même (durée à vérifier) ;
   - minuteries en `Persistent=true` (sauvegarde de [2.5](002-05-sauvegardes-hors-de-la-maison.md), Certbot) : une échéance manquée est jouée au démarrage ;
   - PostgreSQL supporte l'arrêt brutal (WAL) ; la tenue de la base SQLite de Mailpit à un arrêt brutal est à vérifier pendant l'essai du point 9.
3. **Onduleur (facultatif)**, décidé avec l'utilisateur et noté au README :
   - sans onduleur : chaque micro-coupure redémarre la machine ; les données tiennent (point 2), les mails attendent chez les expéditeurs ;
   - avec onduleur : machine et box branchées dessus ; `nut` surveille la batterie par USB et arrête proprement la machine avant qu'elle soit vide (réglages à vérifier selon le modèle).
4. **Sonde extérieure**, hors de la maison :
   - un service de surveillance en ligne, ou une machine tierce hors de la maison, choisi avec l'utilisateur (à vérifier : test d'un port TCP avec lecture de la bannière). Écartés : une sonde à la maison, qui tombe avec elle ; OVH Perso, retiré en [6.7](006-07-retrait-d-ovh.md) ;
   - toutes les 5 minutes : TCP 25 de `mail.mondomaine.fr`, bannière `220` attendue (Mailpit, puis Postfix après [9.3](009-03-bascule-de-production.md)) ; `https://api.mondomaine.fr/v1/inconnue` → `404` (OVH jusqu'à 6.5, la machine ensuite) ; `https://api-preprod.mondomaine.fr/v1/inconnue` → `404`, ajouté en [3.9](003-09-release-proxy-tls-et-preproduction.md) ;
   - certificats à moins de 20 jours de leur fin, sur 443 et, si le service sait le faire, sur 25 par STARTTLS ;
   - alerte après deux échecs de suite (10 minutes au plus), puis au retour, avec la durée ;
   - la sonde ne détient aucun secret et ne voit que des noms publics.
5. **Canal d'alerte de l'exploitant** :
   - une notification poussée sur le téléphone de l'exploitant par HTTPS (service de notification à choisir) ; jeton dans `/etc/amnesic/alert.env` (`0600`, jeu « secrets » de [2.5](002-05-sauvegardes-hors-de-la-maison.md)). Jamais de mail depuis la machine. La sonde extérieure alerte par le même canal si possible ;
   - `amnesic-alert@.service` : déclenché par `OnFailure=amnesic-alert@%n.service` des sondes, de la sauvegarde, et des unités de production (drop-in posé par l'étape qui installe chaque unité) ;
   - message : machine, unité, première ligne du motif lue dans journald. Ni adresse, ni contenu de mail, ni secret. Une alerte par unité et par heure au plus (état dans `/var/lib/amnesic-alert/`).
6. **Sonde `amnesic-machine-check`** (horaire, nom proposé) : `[machine] WARN <motif>` dans journald, état dans `/run/amnesic/machine-check.json` (dossier de [2.4](002-04-serveur-postgresql.md)), code 1 donc alerte, si :
   - `/` ou `/var/lib/postgresql` a moins de 20 % libres ;
   - `chronyc tracking` donne un écart de plus d'une seconde, ou `timedatectl` ne montre plus `System clock synchronized: yes` ;
   - `systemctl --failed` n'est pas vide ;
   - un certificat de `/etc/letsencrypt/live/` expire dans moins de 20 jours (`openssl x509 -checkend`) ;
   - `/var/run/reboot-required` existe depuis plus de 7 jours ;
   - `IP_LOCALE` n'est plus l'adresse de l'interface (la résolution locale de [2.3](002-03-box-dns-et-resolution-locale.md) mentirait).

   Les bases, le témoin de sauvegarde et les collations restent à `amnesic-db-check` ([2.4](002-04-serveur-postgresql.md)).
7. **Santé des disques** : `smartd` (`smartmontools`) surveille chaque disque, test court chaque nuit et long chaque semaine, et appelle le script d'alerte (`-M exec`, à vérifier). Pour un NVMe, `percentage_used` et `media_errors` sont relevés chaque mois au README. Avec un miroir RAID 1, `mdadm --monitor` appelle le même script (à vérifier).
8. **Durée acceptable et communication** (canal et publics de [1.7](001-07-strategie-de-bascule-et-communication.md)) :
   - détection en 10 minutes au plus par la sonde extérieure ;
   - moins de 30 minutes : aucun message, une ligne au journal d'exploitation ;
   - 30 minutes ou plus, ou intervention prévue (montée de version, [2.4](002-04-serveur-postgresql.md)) : message aux développeurs du SDK, aux utilisateurs du Dashboard et aux expéditeurs : ce qui est touché, mails retardés et non perdus, retour estimé. Modèles écrits au README ; une intervention prévue est annoncée 48 h avant (proposé), au créneau de [R10](001-07-strategie-de-bascule-et-communication.md) ;
   - coupure de plus de 24 h (exploitant absent, accès à Internet en panne) : risque accepté. Des expéditeurs peuvent abandonner et prévenir leur propre utilisateur ; aucun repli hors de la maison en V2.0. Une restauration sur une autre machine ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ne sert que si la machine est perdue, pas si l'accès l'est.
9. **Coupure pendant une fenêtre d'observation** (question posée par [1.7](001-07-strategie-de-bascule-et-communication.md)) : notée au journal de bascule avec début, fin et cause ; les contrôles quotidiens de la fenêtre sont refaits au retour ; la fenêtre n'est pas prolongée, sauf si un critère de sortie n'a pas pu être mesuré : elle l'est alors de la durée de la coupure, sur décision de la personne nommée par [R2](001-07-strategie-de-bascule-et-communication.md). Une coupure causée par le composant observé n'en est pas une : c'est un incident, jugé par les déclencheurs de retour arrière.
10. **Exploitation courante** (tableau « Quand / Quoi / Commande » de la même section ; toutes ses lignes sont fixées ici, avec leurs bornes ; celles qui commencent en 7.11, 8.8 ou 9.1 entrent au README à ces étapes ; la Partie 9 de [10.1](010-01-tutoriel-d-installation-v2.md) le reprend) :
    - automatique : mises à jour de sécurité ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)), renouvellement Certbot, `amnesic-backup`, `amnesic-db-check`, `amnesic-machine-check`, `smartd`, sonde extérieure ; à partir de [8.8](008-08-supervision-de-la-file.md), `amnesic-queue-check` (file de Postfix) ; à partir de [9.1](009-01-recette-de-bout-en-bout.md), `amnesic-relay-check` (relais, [7.8](007-08-refus-archive-et-commandes.md)) ;
    - chaque semaine : `systemctl --failed`, `journalctl -p warning --since -7d`, page Statut, `last-run.json` de la sauvegarde ; `status.php` du relais PHP jusqu'à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) ; à partir de [7.11](007-11-installation-et-mise-en-service.md), `sudo amnesic-relay status` et `sudo AMNESIC_RELAY_INSTANCE=preprod amnesic-relay status` ; à partir de [8.8](008-08-supervision-de-la-file.md), `cat /run/amnesic/postfix-queue.json` ;
    - chaque mois, hors fenêtre d'observation : `apt full-upgrade`, redémarrage si `/var/run/reboot-required` ; `ss -ltnp` et `ufw status` comparés à `ufw/rules.sh` ; date du certificat présenté (`openssl s_client`) égale à celle de `certbot certificates` ; relevé NVMe du point 7 ;
    - tous les 3 mois : `/opt/certbot/bin/pip install --upgrade pip certbot certbot-dns-ovh`, puis `certbot renew --dry-run` ; droits (`0600`) et validité du jeton OVH ; `restore-machine --rehearsal` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ;
    - après une montée de version majeure de Debian : venv de Certbot recréé, procédures ICU et de montée de PostgreSQL ([2.4](002-04-serveur-postgresql.md)) ; après un reset de box ou un changement d'IP publique : procédures de [2.3](002-03-box-dns-et-resolution-locale.md).

## Comportements à préserver

| V1 | Après 2.7 |
|---|---|
| Machine toujours allumée, services relancés au démarrage | Inchangé, prouvé par une coupure réelle |
| Aucun mail envoyé par le serveur | Inchangé : alertes par notification HTTPS |
| Page Statut du relais | Inchangée ; la sonde extérieure s'y ajoute |
| Coupure de la maison : réception retardée, API servie par OVH | Jusqu'à 6.5 ; ensuite l'API tombe aussi, annoncé au jalon 6 ([1.7](001-07-strategie-de-bascule-et-communication.md)) |

Aucun écart au registre de [1.3](001-03-specification-du-contrat-v1.md) : une indisponibilité n'est pas un changement de contrat.

## Tests

Sur la machine et depuis l'extérieur, notés au README, au créneau de [R10](001-07-strategie-de-bascule-et-communication.md) :

- **Coupure de courant réelle** (machine et box débranchées 5 minutes) : la machine redémarre seule ; services actifs ; heure juste (`timedatectl`) ; la sonde extérieure alerte puis signale le retour ; un mail envoyé pendant la coupure arrive ensuite, retard noté ; Mailpit relit sa base sans erreur.
- **Box seule débranchée 15 minutes** : alerte en 10 minutes au plus ; sur la machine, rien ne s'arrête.
- **Échecs simulés** : `systemctl start amnesic-alert@essai.service` → notification reçue ; une unité d'essai en échec avec `OnFailure=` → une alerte, puis aucune autre dans l'heure ; seuil de place abaissé le temps d'un essai → `[machine] WARN` ; `smartctl -t short` sur chaque disque, résultat lu.
- **CI** (job `v2-server`) : `shellcheck` sur les scripts de `supervision/` ; `amnesic-machine-check` lancé sur un dossier d'essai avec des seuils forcés.

## Critères d'acceptation

- [ ] Tableau des coupures, durées acceptables et modèles de message écrits au README.
- [ ] Coupure de courant réelle jouée : tout repart seul, aucun mail perdu.
- [ ] Sonde extérieure active sur le port 25 et `api.mondomaine.fr`, alerte reçue sur le téléphone de l'exploitant.
- [ ] `amnesic-alert@`, `amnesic-machine-check` et `smartd` en place ; chaque alerte simulée reçue.
- [ ] Décision sur l'onduleur notée.
- [ ] Calendrier d'exploitation courante écrit au README de `v2/server`, avec sa commande pour chaque ligne.
- [ ] Règle « coupure pendant une fenêtre » écrite et transmise à [1.7](001-07-strategie-de-bascule-et-communication.md), [6.5](006-05-bascule-de-production.md) et [9.4](009-04-observation-et-vidange.md).

## Points d'attention

- Le service de sonde et celui de notification sont deux dépendances extérieures : leur panne ne coupe rien, mais rend aveugle. La sonde extérieure doit aussi signaler son propre silence (alerte « pas de nouvelles » si le service l'offre, à vérifier).
- Hors de la maison, l'exploitant n'a pas d'accès SSH ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) : une panne vue de loin attend son retour, ce que la durée acceptable doit refléter. Pendant une fenêtre d'observation, il est chez lui chaque soir ([R4](001-07-strategie-de-bascule-et-communication.md)).
- La sonde de bout en bout suggérée par [1.7](001-07-strategie-de-bascule-et-communication.md) (mail envoyé de l'extérieur puis lu par le SDK) n'est pas faite ici : la machine tierce de la sonde pourrait l'envoyer si son port 25 sortant est ouvert (à vérifier).
- Une mise à jour de PostgreSQL ou un redémarrage voulu déclenchent la sonde extérieure s'ils dépassent 10 minutes : prévenir le service de sonde (pause) avant une intervention longue.
- Après une coupure de la box, vérifier que le bail fixe et les redirections ont survécu ([2.3](002-03-box-dns-et-resolution-locale.md)) ; la sonde le montre pour 25 et 443.
