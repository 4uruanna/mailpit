# Jalon 2 — Machine à la maison

> **Statut** : à faire · **Dépend de** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) (étapes [1.1](001-01-decisions-architecture.md) et [1.7](001-07-strategie-de-bascule-et-communication.md) ; [1.2](001-02-essais-de-faisabilite.md) pour 2.4, [1.5](001-05-corpus-mime-de-reference.md) pour 2.6, [1.6](001-06-socle-elixir-et-ci.md) pour le job `v2-server`) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, la machine Debian 13 à la maison ([D4](001-01-decisions-architecture.md)) est prête à recevoir l'API ([jalons 3](003-api-phoenix-socle-et-donnees.md) et [6](006-bascule-de-l-api.md)), le relais Elixir ([jalon 7](007-relais-elixir.md)) et Postfix ([jalon 8](008-postfix-reception-et-livraison-au-relais.md)) : système à jour, Podman Quadlet, pare-feu, box et DNS, résolution locale, PostgreSQL avec ses quatre bases et tous ses rôles, sauvegardes hors de la maison restaurées deux fois sur une machine neuve, la seconde d'après le seul README, préproduction installée, supervision active et conduite en coupure écrite. La réception V1 (Mailpit et relais PHP) y tourne, inchangée. L'API PHP reste sur OVH Perso.

## Contexte

La V2 tient sur une seule machine, chez l'exploitant, derrière une box à IP publique fixe (`IP_DU_SERVEUR`) : Postfix, relais Elixir, API Phoenix, nginx, PostgreSQL, Certbot et préproduction ([D4](001-01-decisions-architecture.md), [D28](001-01-decisions-architecture.md)). La zone DNS reste chez OVH. Le tutoriel V1 décrit déjà ce cas : « Serveur à la maison (derrière une box) » de la [Partie 1](../../../docs/mailpit/01-podman.md#serveur-à-la-maison-derrière-une-box), la zone DNS de la [Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md), Certbot en DNS-01 de la [Partie 4](../../../docs/mailpit/04-tls.md) et la [Partie 5](../../../docs/mailpit/05-maintenance.md) (maintenance, sauvegardes). Ce jalon part de là.

L'ordre des bascules est fixé par [D1](001-01-decisions-architecture.md) : l'API d'abord (jalon 6), puis la réception (jalon 9). Postfix ne se place jamais devant Mailpit. La machine doit donc porter en même temps la réception V1, de production et de préproduction, et tout le socle de la V2 :

```
Fin du jalon 2
Internet ─25─► box ─NAT─► machine : Mailpit ─webhook─► relais PHP ─HTTPS /v1─► API PHP (OVH Perso, MySQL)
                          machine : PostgreSQL (4 bases vides, rôles), sauvegardes, sondes, préproduction V1 installée
```

Ce jalon ne bascule rien et n'ouvre aucune fenêtre d'observation. Le seul changement visible possible est le déménagement de Mailpit et du relais PHP sur la machine ([2.2](002-02-reception-v1-sur-la-machine.md)), sans changer de logiciel : il suit [R2](001-07-strategie-de-bascule-et-communication.md), [R3](001-07-strategie-de-bascule-et-communication.md) et [R11](001-07-strategie-de-bascule-et-communication.md) de 1.7. Ensuite, le [jalon 3](003-api-phoenix-socle-et-donnees.md) migre les bases de l'API et déploie sa préproduction ([3.7](003-07-commandes-de-release.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), [3.10](003-10-deploiement-et-instance-de-production.md)), le [jalon 7](007-relais-elixir.md) celles du relais ([7.11](007-11-installation-et-mise-en-service.md)), le [jalon 8](008-postfix-reception-et-livraison-au-relais.md) installe Postfix.

## Périmètre

**Inclus** :

- l'état des lieux (lieu actuel de la réception V1, matériel, disques, fournisseur d'accès) et le socle Debian 13 (mises à jour, `ufw`, SSH par clé, `chrony`, journald persistant, veille désactivée, reprise après coupure) ;
- le déménagement éventuel de la réception V1 sur la machine ;
- la box (bail fixe, redirections 25 et 443), la zone DNS OVH (`api-preprod`), la résolution locale sans hairpin NAT ;
- le serveur PostgreSQL : réglages, quatre bases, rôles `*_owner` et `*_app`, rôle `postfix`, `pg_hba.conf`, budget disque, procédures ICU et montée de version, sonde `amnesic-db-check` ;
- le mécanisme unique de sauvegarde (`amnesic-backup`), ses fragments de la machine, de PostgreSQL et de la réception V1, la restauration complète sur un Debian 13 neuf ;
- la chaîne V1 de préproduction, installée, et les noms de toutes les instances ;
- la supervision (sonde extérieure, canal d'alerte, santé des disques), la conduite en coupure et le calendrier d'exploitation courante.

**Exclu** (et où c'est traité) :

- l'API sur la machine (Quadlets, nginx, certificat de l'API, démarrage du relais PHP de préproduction) : [3.9](003-09-release-proxy-tls-et-preproduction.md), puis [3.10](003-10-deploiement-et-instance-de-production.md) pour l'instance de production ;
- le contenu de la base de l'API et son fragment de sauvegarde : [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md) ;
- les instances du relais Elixir et leur fragment : [7.11](007-11-installation-et-mise-en-service.md) ;
- Postfix, son fragment et le port d'essai `2525` : [jalon 8](008-postfix-reception-et-livraison-au-relais.md) ([8.1](008-01-installation-et-socle-sans-envoi.md), [8.6](008-06-chaine-de-preproduction.md)) ;
- la vue `postfix_accepted_domains` : [4.10](004-10-vue-des-domaines-acceptes.md) ;
- le passage de `api.mondomaine.fr` sur la machine : [6.5](006-05-bascule-de-production.md) ; le retrait d'OVH Perso : [6.7](006-07-retrait-d-ovh.md) ;
- le tutoriel d'installation de la V2 : [10.1](010-01-tutoriel-d-installation-v2.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [2.1 — État des lieux et socle du serveur](002-01-etat-des-lieux-et-socle-du-serveur.md) | état des lieux écrit ; Debian 13 à jour, `unattended-upgrades`, `ufw`, SSH par clé, `chrony` en UTC, journald persistant, veille désactivée ; disques répartis ; arborescence `v2/server` ([D19](001-01-decisions-architecture.md)) | 1.1, 1.7 ; 1.6 pour le job `v2-server` |
| [2.2 — Réception V1 sur la machine](002-02-reception-v1-sur-la-machine.md) | Mailpit et relais PHP sur la machine, inchangés ; ancien hôte vidé puis arrêté ; ou « sans objet » consigné | 2.1 ; 2.3 (bail fixe, redirection 25) |
| [2.3 — Box, DNS et résolution locale](002-03-box-dns-et-resolution-locale.md) | IP publique fixe et port 25 entrant vérifiés de nouveau ; redirections 25 et 443 ; `api-preprod` dans la zone ; résolution locale écrite et essayée | 2.1 |
| [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) | cluster réglé ; `amnesic`, `amnesic_preprod`, `amnesic_relay`, `amnesic_relay_preprod` et leurs rôles ; rôle `postfix` ; budget disque ; procédures ICU et montée de version ; `amnesic-db-check` | 2.1 ; E3 et E6 de [1.2](001-02-essais-de-faisabilite.md) pour les valeurs |
| [2.5 — Sauvegardes hors de la maison](002-05-sauvegardes-hors-de-la-maison.md) | `amnesic-backup`, format des fragments, fragments de la machine et de PostgreSQL ; envoi chiffré quotidien ; restauration complète répétée et chronométrée | 2.1, 2.4 ; 2.2 s'il a lieu |
| [2.6 — Préproduction sur la machine](002-06-preproduction-sur-la-machine.md) | noms de toutes les instances ; Mailpit de préproduction sur `127.0.0.1:1026` ; relais PHP de préproduction installé, arrêté ; ressources bornées | 2.1, 2.4 ; 2.2 ; image épinglée de [1.5](001-05-corpus-mime-de-reference.md) |
| [2.7 — Supervision et coupures](002-07-supervision-et-coupures.md) | conduite en coupure écrite ; reprise automatique essayée ; sonde extérieure, canal d'alerte, santé des disques ; message type pour les utilisateurs ; calendrier d'exploitation | 2.1, 2.3, 2.4, 2.5 |

Ordre conseillé : 2.1 ; puis 2.3 ; puis 2.2 s'il a lieu ; 2.4 en parallèle de 2.2 ; puis 2.5 et 2.6 ; enfin 2.7, qui s'appuie sur les sondes et les témoins des étapes précédentes. Le [jalon 3](003-api-phoenix-socle-et-donnees.md) peut commencer son code dès 1.6 : seules 3.8, 3.9 et 3.10 attendent le jalon 2, 3.9 les étapes 2.3, 2.4 et 2.6, 3.8 les étapes 2.4 et 2.5, 3.10 l'étape 2.5 (et 3.8 et 3.9) ; le test des rôles réels de 3.7 attend 2.4. Le [jalon 7](007-relais-elixir.md) attend 2.4.

## Critères de sortie

- [ ] État des lieux écrit dans `v2/server/README.md` : lieu de la réception V1, matériel, disques, fournisseur d'accès, versions de Debian, Podman et PostgreSQL.
- [ ] Mailpit et le relais PHP tournent sur la machine ; un mail réel venu d'Internet arrive dans l'API PHP et paraît sur la page Statut ; l'ancien hôte, s'il y en avait un, est arrêté.
- [ ] Depuis un réseau extérieur : port 25 ouvert avec la bannière de Mailpit, port 443 redirigé vers la machine, aucun autre port ouvert.
- [ ] `dig +short A api-preprod.mondomaine.fr @1.1.1.1` rend `IP_DU_SERVEUR` ; depuis la machine et depuis un conteneur de préproduction, ce nom se résout vers l'IP locale de la machine.
- [ ] Les quatre bases existent en `C.UTF-8` et UTC, avec leurs rôles ; le rôle `postfix` existe, sans mot de passe, avec une seule ligne `peer` vers `amnesic` ; `check-db.sql` passe ; aucun port 5432 ouvert.
- [ ] Deux sauvegardes quotidiennes successives sont hors de la maison, chiffrées ; la restauration complète a été jouée deux fois sur un Debian 13 neuf, la seconde d'après le seul README, avec sa durée notée.
- [ ] Mailpit de préproduction reçoit un mail injecté sur `127.0.0.1:1026` ; le relais PHP de préproduction est installé et arrêté ; une panne de la préproduction ne touche pas la production.
- [ ] Une coupure de courant réelle (machine et box) a été jouée : tous les services repartent seuls, la sonde extérieure a alerté puis signalé le retour.
- [ ] `amnesic-db-check` et `amnesic-machine-check` tournent chaque heure ; une panne simulée de chacune déclenche une alerte reçue par l'exploitant.
- [ ] Rien de la V1 n'a changé hors du déménagement de 2.2 : ni code, ni configuration de l'API PHP, ni domaines acceptés.

## Risques et parades

| Risque | Parade |
|---|---|
| IP publique non fixe, port 25 entrant bloqué, double NAT chez le fournisseur d'accès | Contrôlé en [1.1](001-01-decisions-architecture.md) avant toute autre étape, rejoué en [2.3](002-03-box-dns-et-resolution-locale.md) ; sinon D4 revue avec l'utilisateur |
| Mail perdu pendant le déménagement de la réception V1 | Ancien hôte gardé jusqu'à sa vidange ; TTL abaissé avant ; retour arrière par l'enregistrement A ([2.2](002-02-reception-v1-sur-la-machine.md)) |
| Disque plein : PostgreSQL s'arrête, l'API et la réception aussi | Système de fichiers à part pour PostgreSQL ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)), budget et seuil de 20 % libres surveillés ([2.4](002-04-serveur-postgresql.md)) |
| Perte, vol ou incendie de la machine | Sauvegardes chiffrées hors de la maison, restauration répétée sur une machine neuve ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) |
| Machine volée : disque non chiffré, données et secrets lisibles | Risque accepté ([D4](001-01-decisions-architecture.md)) ; secrets révoqués dans l'ordre écrit en [2.5](002-05-sauvegardes-hors-de-la-maison.md) (point 10) |
| Sauvegarde qui échoue sans bruit | Témoin daté, sonde horaire, alerte au-delà de 26 h ([2.4](002-04-serveur-postgresql.md), [2.7](002-07-supervision-et-coupures.md)) |
| La préproduction affame la production | Ressources bornées, limites de connexions par rôle ([2.6](002-06-preproduction-sur-la-machine.md), [2.4](002-04-serveur-postgresql.md)) |
| Coupure de courant ou de box non vue | Sonde extérieure hors de la maison, reprise automatique essayée ([2.7](002-07-supervision-et-coupures.md)) |
| Mise à jour automatique pendant une fenêtre d'observation | Paquets du chemin observé retenus (`apt-mark hold`) pendant les fenêtres des jalons 6 et 9 ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md), [R6](001-07-strategie-de-bascule-et-communication.md)) |
| Montée d'ICU qui change l'ordre ou l'égalité des noms | Contrôle des versions de collation par la sonde, procédure écrite ([2.4](002-04-serveur-postgresql.md)) |

## Décisions

Le jalon applique [D4](001-01-decisions-architecture.md), [D5](001-01-decisions-architecture.md), [D19](001-01-decisions-architecture.md), [D20](001-01-decisions-architecture.md), [D26](001-01-decisions-architecture.md), [D27](001-01-decisions-architecture.md) et [D28](001-01-decisions-architecture.md), sans les redéfinir. De D4 vient le port 80 jamais redirigé par la box : une URL `http://` venue d'Internet n'aboutit plus après [6.5](006-05-bascule-de-production.md), écart EC-31 du registre de [1.3](001-03-specification-du-contrat-v1.md), annoncé au jalon 6 ([1.7](001-07-strategie-de-bascule-et-communication.md)) et vérifié par le balayage de [2.3](002-03-box-dns-et-resolution-locale.md). Le jalon tranche :

- lieu actuel de la réception V1 (relevé en [1.1](001-01-decisions-architecture.md)) et déménagement : [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md), [2.2](002-02-reception-v1-sur-la-machine.md) ;
- résolution locale : `/etc/hosts` de l'hôte et `AddHost=…:host-gateway` dans les Quadlets, vers l'IP locale fixe de la machine ([2.3](002-03-box-dns-et-resolution-locale.md)) ;
- droit de lecture du rôle `postfix` : accordé sans condition par la migration de [4.10](004-10-vue-des-domaines-acceptes.md) qui crée la vue (elle échoue si le rôle manque) ; rôle créé par `init-db` avant toute migration, vérifié par [2.4](002-04-serveur-postgresql.md) ;
- format des fragments de sauvegarde et chemin du témoin : [2.5](002-05-sauvegardes-hors-de-la-maison.md) ;
- bornes de la préproduction : [2.6](002-06-preproduction-sur-la-machine.md) ;
- coupure pendant une fenêtre d'observation : contrôles refaits au retour, fenêtre prolongée seulement si un critère n'a pas pu être mesuré ([2.7](002-07-supervision-et-coupures.md), question ouverte par [1.7](001-07-strategie-de-bascule-et-communication.md)).

Écartées : PostgreSQL en conteneur (le paquet Debian suit les mises à jour de sécurité, et Postfix lit sa socket en `peer`) ; une sauvegarde par composant (un seul mécanisme, [D26](001-01-decisions-architecture.md)) ; une sonde extérieure hébergée à la maison.

Encore ouvertes, avec l'étape qui les tranche :

- destination des sauvegardes et service de la sonde extérieure : choisis en [2.5](002-05-sauvegardes-hors-de-la-maison.md) et [2.7](002-07-supervision-et-coupures.md), avec l'utilisateur ;
- onduleur : facultatif, décidé en [2.7](002-07-supervision-et-coupures.md) ;
- valeurs mémoire de PostgreSQL : provisoires jusqu'aux mesures d'E3 ([2.4](002-04-serveur-postgresql.md)).
