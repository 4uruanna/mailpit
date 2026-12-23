# Jalon 7 — Relais Elixir

> **Statut** : à faire · **Dépend de** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) (étapes [1.2](001-02-essais-de-faisabilite.md) à [1.6](001-06-socle-elixir-et-ci.md)) ; [2.4](002-04-serveur-postgresql.md) (bases et rôles du relais) ; développé en parallèle des jalons 3 à 6, mais clos seulement après [3.9](003-09-release-proxy-tls-et-preproduction.md) (API de préproduction), [4.11](004-11-compatibilite-sdk-et-parite.md) (job `contract-phoenix` bloquant), [5.9](005-09-page-statut.md) (page Statut par relais) et [8.1](008-01-installation-et-socle-sans-envoi.md) (groupe `postfix` sur la machine), que ses critères de sortie utilisent · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, `v2/relay` est une release OTP prête à déployer. Elle reçoit les mails de Postfix en LMTP. Elle écrit chacun dans sa file en PostgreSQL, en une seule transaction validée, avant de répondre `250 2.0.0 <ID> mis en file` ([D7](001-01-decisions-architecture.md)). Un worker relaie ensuite la file vers l'API `/v1`, avec les règles du relais PHP, et garde les mails livrés dans une archive bornée. Le jalon se vérifie ainsi :
- la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md), côté client, est verte ;
- le rapport de parité du corpus n'a aucun écart hors du registre de [1.3](001-03-specification-du-contrat-v1.md) ; la parité sur les octets livrés par Postfix est un critère de [8.7](008-07-corpus-a-travers-postfix.md) ;
- les tests d'injection de pannes et le banc de bout en bout avec un vrai Postfix sont verts en CI ;
- l'instance de préproduction tourne sur la machine sous Quadlet et livre à l'API Phoenix de préproduction.

Aucun mail de production ne passe encore par ce relais. Il est mis en production une seule fois, avec Postfix, en [9.3](009-03-bascule-de-production.md) ([D1](001-01-decisions-architecture.md)).

## Contexte

Le relais PHP lit Mailpit : recherche, tags, téléchargement des pièces ([`Worker.php`](../../../relay/src/Worker.php)). Il ne stocke rien. En V2, Postfix livre directement au relais ([D7](001-01-decisions-architecture.md)). Le relais reprend donc les rôles de Mailpit :
- file d'attente durable, dans sa base `amnesic_relay` (`amnesic_relay_preprod` en préproduction, [D28](001-01-decisions-architecture.md)) ;
- copie brute gardée : archive de rejeu, renvoi, version complète d'un mail tronqué ;
- compteurs du ping de santé ;
- surtout, l'analyse MIME qui produit le JSON du contrat. C'est le chantier le plus risqué de la V2.

Le développement commence dès que [1.2](001-02-essais-de-faisabilite.md) à [1.6](001-06-socle-elixir-et-ci.md) sont faites. L'analyse MIME ([7.4](007-04-en-tetes-adresses-et-encodages.md), puis [7.5](007-05-arbre-mime-pieces-et-apercu.md)) est le premier risque du jalon et le morceau le plus long : elle n'attend que [1.5](001-05-corpus-mime-de-reference.md), [1.6](001-06-socle-elixir-et-ci.md) et E4, et peut donc avancer en premier, à côté de [7.1](007-01-application-configuration-et-deploiement.md). Seule l'écriture de l'analyse figée attend la file de [7.3](007-03-file-d-attente-postgresql.md). [2.4](002-04-serveur-postgresql.md) crée les bases et les rôles de la machine, dont 7.3 et l'installation ([7.11](007-11-installation-et-mise-en-service.md)) ont besoin. Le développement avance en parallèle des jalons 3 à 6, contre la fausse API du relais ([7.6](007-06-worker-et-client-api.md), dont la fidélité est vérifiée par la suite de [1.4](001-04-suite-de-contrat-executable.md) en [7.10](007-10-tests-et-ci.md)), puis contre l'API Phoenix de préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)) dès qu'elle existe. Le contrat `/v1` est gelé ([D2](001-01-decisions-architecture.md)) : le relais n'a pas besoin de l'API Phoenix pour être testé. Il ne parle jamais à l'API PHP : cette paire n'existe pas ([D1](001-01-decisions-architecture.md)).

Le jalon ne se clôt pourtant qu'après [3.9](003-09-release-proxy-tls-et-preproduction.md), [4.11](004-11-compatibilite-sdk-et-parite.md), [5.9](005-09-page-statut.md) et [8.1](008-01-installation-et-socle-sans-envoi.md). Ses critères de sortie demandent un mail relayé à l'API de préproduction, le job `v2-relay-api` de [7.10](007-10-tests-et-ci.md), la page Statut par relais et l'installation de 7.11, qui utilise le groupe `postfix` posé en 8.1. Le jalon 8 a besoin, lui, du relais du banc de 7.10 pour [8.3](008-03-transport-lmtp-et-file.md) et [8.9](008-09-ci-de-la-configuration-postfix.md), et de l'instance de préproduction de [7.11](007-11-installation-et-mise-en-service.md) pour la mise en place de 8.3 sur la machine, pour [8.6](008-06-chaine-de-preproduction.md) et pour [8.7](008-07-corpus-a-travers-postfix.md) : les deux jalons se recouvrent. 7.11 suit donc 7.9 sans attendre la fin de [7.10](007-10-tests-et-ci.md).

Pendant tout le jalon, la production ne change pas : Mailpit reçoit sur le port 25, le relais PHP relaie vers l'API de production. Mailpit reste le filet jusqu'à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md). Ce jalon n'a aucun moment de bascule au sens des règles R1 à R12 de [1.7](001-07-strategie-de-bascule-et-communication.md) : la bascule de la réception est le jalon 9.

## Périmètre

**Inclus** :
- application OTP, configuration `RELAY_*`, journal au format V1, migrations, release, image Debian 13, Quadlet, sonde de santé ;
- serveur LMTP sur socket Unix ([D8](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md)) ;
- file en PostgreSQL : ID [D9](001-01-decisions-architecture.md), `Created` [D10](001-01-decisions-architecture.md), une seule instance par base, plafond en octets ([D29](001-01-decisions-architecture.md)) ;
- analyse MIME complète (en-têtes, adresses, Bcc [D11](001-01-decisions-architecture.md), arbre, pièces, aperçu, [D12](001-01-decisions-architecture.md)) avec parité mesurée sur le corpus ;
- worker et client HTTP, troncature, état `failed`, archive bornée, commandes d'exploitation, ping de santé ;
- tests portés de la V1, injection de pannes, banc de bout en bout avec Postfix en conteneur, jobs CI ;
- sur la machine : instance `amnesic-relay-preprod` démarrée ; instance `amnesic-relay` installée et mise à jour par `deploy-relay --sans-demarrage`, base migrée, jamais démarrée ici ; fragment de sauvegarde du relais, configuration seulement ([D26](001-01-decisions-architecture.md)).

**Exclu** (et où c'est traité) :
- bases `amnesic_relay*`, rôles, `pg_hba.conf`, surveillance du disque de PostgreSQL : [2.4](002-04-serveur-postgresql.md) ; mécanisme des sauvegardes : [2.5](002-05-sauvegardes-hors-de-la-maison.md) ;
- services `amnesic` et `amnesic_preprod` de `master.cf`, `soft_bounce`, limites et délais de Postfix, dossiers des sockets, vidage de la file de Postfix au démarrage du relais : [8.3](008-03-transport-lmtp-et-file.md) ;
- domaines acceptés : Postfix les lit dans PostgreSQL ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), vue de [4.10](004-10-vue-des-domaines-acceptes.md), [D20](001-01-decisions-architecture.md)) ; le relais n'en sait rien ;
- `amnesic-queue-check` et `/run/amnesic/postfix-queue.json`, avec leur montage dans le Quadlet : [8.8](008-08-supervision-de-la-file.md) ; route `POST /v1/health` et page Statut par relais : [4.5](004-05-ping-de-sante.md), [5.9](005-09-page-statut.md) ;
- chaîne de préproduction Postfix → relais → API : [8.6](008-06-chaine-de-preproduction.md) ; capture de `expected/postfix/` : [8.7](008-07-corpus-a-travers-postfix.md) ;
- recette, retour arrière, bascule, observation et retrait de Mailpit : [9.1](009-01-recette-de-bout-en-bout.md) à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) ; README de `v2/relay`, encadrés « remplacée » des Parties 7 et 8 : [9.6](009-06-documentation-de-la-reception.md) ; réécriture du tutoriel : [10.1](010-01-tutoriel-d-installation-v2.md) ;
- retrait de l'alias `Mailpit-Label` dans Phoenix : [10.4](010-04-retrait-du-code-v1.md) ([D18](001-01-decisions-architecture.md)).

**Obsolètes** (déclarés ici, avec leur raison) :
- recherche, lots et décalage (R-WRK-01 à 07, R-WRK-10, R-WRK-11) : Postfix pousse chaque mail, rien n'est à rechercher ;
- tags `relayed` et `relay-failed`, « non lu » (R-TAG-01, R-TAG-02, R-UNREAD-*) : la file porte l'état ([7.3](007-03-file-d-attente-postgresql.md)), l'état `failed` remplace le tag ([7.8](007-08-refus-archive-et-commandes.md)) ;
- webhook, `SIGUSR1`, récepteur HTTP et `/health` (R-RCV-*, R-PROC-04, R-PROC-08) : LMTP et sonde de [7.11](007-11-installation-et-mise-en-service.md) ;
- double contrôle d'empreinte Mailpit → relais (R-DLV-08) : le relais lit sa propre file ;
- variables liées à Mailpit (R-CFG-05 à 07) : ignorées avec un avertissement ([7.1](007-01-application-configuration-et-deploiement.md)).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [7.1 — Application, configuration et release](007-01-application-configuration-et-deploiement.md) | arbre de supervision, `RELAY_*` validées, journal V1, migrations, release, image | [1.6](001-06-socle-elixir-et-ci.md) |
| [7.2 — Serveur LMTP](007-02-serveur-lmtp.md) | session LMTP sur socket Unix, jamais de `5xx`, `250 2.0.0 <ID> mis en file`, refus temporaires liés à la base | 7.1 ; [1.2](001-02-essais-de-faisabilite.md) (E1, E2) |
| [7.3 — File d'attente en PostgreSQL](007-03-file-d-attente-postgresql.md) | tables et migrations, écriture en une transaction, ID D9, `Created` D10, états, verrou, plafond | 7.2 ; [1.2](001-02-essais-de-faisabilite.md) (E3) ; [2.4](002-04-serveur-postgresql.md) |
| [7.4 — En-têtes, adresses et encodages](007-04-en-tetes-adresses-et-encodages.md) | en-têtes, adresses, Bcc, dates, jeux de caractères à parité avec le corpus | [1.6](001-06-socle-elixir-et-ci.md) ; [1.5](001-05-corpus-mime-de-reference.md), [1.2](001-02-essais-de-faisabilite.md) (E4) |
| [7.5 — Arbre MIME, pièces et aperçu](007-05-arbre-mime-pieces-et-apercu.md) | `Parts`, `Text`, `HTML`, `Snippet`, JSON complet figé dans la file | 7.4 ; [1.5](001-05-corpus-mime-de-reference.md), [1.6](001-06-socle-elixir-et-ci.md), [1.2](001-02-essais-de-faisabilite.md) (E4) ; 7.3 pour l'écriture de l'analyse figée seulement |
| [7.6 — Worker et client de l'API](007-06-worker-et-client-api.md) | boucle de relais lue en base, backoff, classification, client HTTP durci | 7.1, 7.3, 7.5 ; [1.3](001-03-specification-du-contrat-v1.md) |
| [7.7 — Troncature](007-07-troncature.md) | portage exact de `MessageTruncator` | 7.5, 7.6 |
| [7.8 — Refus, archive et commandes](007-08-refus-archive-et-commandes.md) | état `failed`, archive bornée, `status`, `retry-failed`, `resend`, `show`, `purge`, sonde horaire `amnesic-relay-check` | 7.1, 7.3, 7.6 |
| [7.9 — Ping de santé](007-09-ping-de-sante.md) | ping à cadence fixe, `pending` avec la file de Postfix (EC-23) | 7.1, 7.3, 7.6 ; [4.5](004-05-ping-de-sante.md) |
| [7.10 — Tests et CI](007-10-tests-et-ci.md) | tests V1 portés, base de test, parité du corpus, injection de pannes, banc avec Postfix | 7.1 à 7.9 ; [1.4](001-04-suite-de-contrat-executable.md), [1.5](001-05-corpus-mime-de-reference.md), [1.6](001-06-socle-elixir-et-ci.md) ; [4.11](004-11-compatibilite-sdk-et-parite.md) pour le job `v2-relay-api` |
| [7.11 — Installation et mise en service](007-11-installation-et-mise-en-service.md) | sonde, Quadlet, réseau, livraison, sauvegarde, instance de préproduction démarrée, instance de production installée sans démarrer | 7.1 à 7.3, 7.6 à 7.9 ; [1.2](001-02-essais-de-faisabilite.md) (E2) ; [2.4](002-04-serveur-postgresql.md) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) ; [8.1](008-01-installation-et-socle-sans-envoi.md) ; [4.11](004-11-compatibilite-sdk-et-parite.md) pour la livraison à l'API ; [5.9](005-09-page-statut.md) pour la page Statut |

## Critères de sortie

- [ ] Les onze étapes sont acceptées ; jobs `v2-relay`, `v2-relay-systeme`, `v2-relay-corpus`, `v2-relay-api`, `v2-relay-e2e` et `v2-images` requis et verts.
- [ ] Suite de contrat de [1.4](001-04-suite-de-contrat-executable.md), côté client, verte contre la fausse API ; un mail réel relayé vers l'API Phoenix de préproduction avec `complete: true`.
- [ ] Parité : 100 % des cas du corpus (`message.eml`, `envelope.json`) injectés en LMTP donnent la référence Mailpit `expected/v1/` ([1.5](001-05-corpus-mime-de-reference.md)), hors `ID` (EC-09) et `Created` (EC-10), avec la valeur de production de `max_attachment_size`. Toute autre différence porte un numéro du registre de [1.3](001-03-specification-du-contrat-v1.md) : EC-14 (plus de 500 parties), EC-20 (`Received` et `Bcc` de Mailpit, absents du brut livré en LMTP), EC-34, EC-35 et EC-37 (`Message-ID`, `Return-Path`, en-têtes illisibles), selon ce que l'utilisateur tranche ; un écart conditionnel confirmé en [7.4](007-04-en-tetes-adresses-et-encodages.md) ou [7.5](007-05-arbre-mime-pieces-et-apercu.md) prend EC-38 et au-delà.
- [ ] Injection de pannes de [7.10](007-10-tests-et-ci.md) verte, notamment : `kill -9` entre le `COMMIT` et `250` donne un seul mail dans l'API ; arrêt brutal de PostgreSQL donne `451`, puis un seul mail ; relais forcé en erreur donne zéro rebond ; file pleine ou disque plein donne `452`, puis le mail est livré.
- [ ] Un mail de 50 Mo traverse LMTP, file et worker sous 1 Gio de mémoire pour la BEAM, et son analyse dure moins de 10 s (seuils de E3 et E4).
- [ ] Aucune ligne de journal ni aucun rapport de plantage ne contient le jeton de l'API ni le mot de passe de la base (test de [7.1](007-01-application-configuration-et-deploiement.md)).
- [ ] L'instance `amnesic-relay-preprod` tourne sur la machine : migrations appliquées, sonde saine, ligne de démarrage sans secret, `status` lisible, ping reçu par l'API de préproduction sous le libellé `elixir-preprod`. L'instance `amnesic-relay` est installée et sa base migrée, sans avoir démarré.
- [ ] Le fragment de sauvegarde du relais est lu par `amnesic-backup` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ; aucun mail ni aucune ligne de la file n'entre dans le jeu sauvegardé.
- [ ] Chaque comportement R-* de l'inventaire du relais marqué « à préserver » ou « à adapter » est couvert par un test nommé, ou fait partie des obsolètes ci-dessus.

## Risques et parades

| Risque | Parade |
|---|---|
| L'analyse MIME diffère de Mailpit (`Snippet`, `PartID`, `Kind`, jeux de caractères) | Parité avec le corpus en CI ([7.10](007-10-tests-et-ci.md)), puis à travers Postfix ([8.7](008-07-corpus-a-travers-postfix.md)), écarts au registre, essai E4 avant le choix de bibliothèque |
| Un mail est perdu entre Postfix et la file | `250` seulement après le `COMMIT`, `synchronous_commit` à `on` ([7.3](007-03-file-d-attente-postgresql.md)), essai E3, tests `kill -9` et arrêt brutal de PostgreSQL, `soft_bounce` sur le transport ([8.3](008-03-transport-lmtp-et-file.md)) |
| Le même mail arrive deux fois dans l'API | ID stable [D9](001-01-decisions-architecture.md), même réponse à tous les destinataires ([7.2](007-02-serveur-lmtp.md)), doublon reconnu dans la transaction, même après une coupure entre deux réponses de destinataires ([7.3](007-03-file-d-attente-postgresql.md)), testé en [7.10](007-10-tests-et-ci.md) |
| Un `5xx` interne provoque un rebond vers Internet | Aucune réponse `5xx` dans la session, même pour une erreur de protocole ([7.2](007-02-serveur-lmtp.md)) ; test « relais forcé en erreur » |
| PostgreSQL est arrêté ou son disque est plein | `451 4.3.0` ou `452 4.3.1` : le mail reste dans la file de Postfix ; worker qui attend la base sans inonder le journal ([7.6](007-06-worker-et-client-api.md)) ; `amnesic-db-check` ([2.4](002-04-serveur-postgresql.md)) |
| La file grossit sans fin (API en panne, refus en série) | Plafond `RELAY_QUEUE_MAX_BYTES` → `452` ([D29](001-01-decisions-architecture.md)), archive bornée, alerte poussée par la sonde horaire (mail refusé, attente de plus de 7 jours, file pleine, [7.8](007-08-refus-archive-et-commandes.md)) |
| Un mail de 50 Mo sature la mémoire (BEAM et PostgreSQL) | Mesure de E3, 8 sessions LMTP au plus ([7.2](007-02-serveur-lmtp.md)), `MemoryMax=` sur le relais de production ([7.11](007-11-installation-et-mise-en-service.md)), repli en blocs de 1 Mio décidé avant la première release déployée ([7.3](007-03-file-d-attente-postgresql.md)) |
| Deux relais écrivent dans la même base | `pg_try_advisory_lock` : le second s'arrête ([7.3](007-03-file-d-attente-postgresql.md)) ; rôles distincts par base ([2.4](002-04-serveur-postgresql.md)) |
| Un processus local injecte de faux mails par l'entrée LMTP (R-SEC-07) | Socket Unix 0660 du groupe `postfix`, aucun port publié ; si E2 échoue, repli TCP avec un secret ([7.2](007-02-serveur-lmtp.md)) |
| `gen_smtp` ne convient pas en LMTP | Implémentation minimale sur `:gen_tcp`, chiffrée en [7.2](007-02-serveur-lmtp.md) selon E1 |
| Le parseur change entre deux essais d'un même mail | Analyse figée à la première réussite ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ; `--reparse` réservé aux mails jamais acceptés ([7.8](007-08-refus-archive-et-commandes.md)) |
| Le relais n'atteint pas l'API hébergée sur la même machine | `AddHost=<nom>:host-gateway`, repli `AddHost=<nom>:IP_LOCALE` (résolution locale de [2.3](002-03-box-dns-et-resolution-locale.md)) ; plage du réseau du relais (`10.89.31.0/24`, `10.89.32.0/24`) dans les IP autorisées de l'API ; essai depuis le conteneur ([7.11](007-11-installation-et-mise-en-service.md)) |
| Le jeton fuit dans un journal ou un rapport de plantage | Jeton hors de l'état des processus, `format_status/1`, test de plantage provoqué ([7.1](007-01-application-configuration-et-deploiement.md)) |

## Décisions

Décisions appliquées : [D1](001-01-decisions-architecture.md), [D2](001-01-decisions-architecture.md), [D7](001-01-decisions-architecture.md) à [D12](001-01-decisions-architecture.md), [D16](001-01-decisions-architecture.md), [D18](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md), [D23](001-01-decisions-architecture.md), [D26](001-01-decisions-architecture.md), [D28](001-01-decisions-architecture.md), [D29](001-01-decisions-architecture.md). Choix propres au jalon :
- l'ID et `Created` sont calculés dans la transaction d'écriture par `AmnesicRelay.Queue` ([7.3](007-03-file-d-attente-postgresql.md)), puis repris tels quels par l'analyse ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ;
- la socket est dans un dossier dédié sous `private/`, monté dans le conteneur, sous réserve de E2 ; le relais joint PostgreSQL par la socket de l'hôte ([7.11](007-11-installation-et-mise-en-service.md)) ;
- même une erreur de protocole n'obtient jamais de `5xx` ([7.2](007-02-serveur-lmtp.md)) ;
- le format des lignes de journal V1 est gardé ([7.1](007-01-application-configuration-et-deploiement.md)) ;
- au-delà de 500 parties, le mail est accepté, et au-delà de 1000 pièces il est dégradé, au lieu d'être refusé ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) : écart EC-14 du registre ;
- l'enveloppe (`MAIL FROM`, `RCPT TO`, `XFORWARD`) reste dans la file et n'est pas envoyée à l'API : le JSON ne porte que les champs du contrat ([D12](001-01-decisions-architecture.md), [7.6](007-06-worker-et-client-api.md)) ;
- au redémarrage, le délai de nouvel essai est ignoré et tous les mails en attente repartent, mais le compteur d'essais est relu ([7.6](007-06-worker-et-client-api.md)) ;
- les mails en attente ou refusés ne sont jamais purgés automatiquement ; l'archive des mails livrés garde 7 jours au plus et devient la source de rejeu après [9.4](009-04-observation-et-vidange.md) ([7.8](007-08-refus-archive-et-commandes.md)) ;
- la base du relais, archive comprise, n'est pas sauvegardée ; seule la configuration du relais l'est, par son fragment ([D26](001-01-decisions-architecture.md), [7.11](007-11-installation-et-mise-en-service.md)).

Options écartées : un dossier de mails sur disque et l'écriture directe dans la base de l'API ([D7](001-01-decisions-architecture.md)) ; l'import des mails de Mailpit dans la file, Mailpit restant lisible pendant l'observation de [9.4](009-04-observation-et-vidange.md) ([7.8](007-08-refus-archive-et-commandes.md)).

Décisions ouvertes :
- `gen_smtp` ou implémentation propre (E1, tranchée en [7.2](007-02-serveur-lmtp.md)) ;
- brut en un seul `bytea` ou en blocs de 1 Mio, mode de stockage TOAST (E3, tranché en [7.3](007-03-file-d-attente-postgresql.md)) ;
- bibliothèques MIME et de conversion des jeux de caractères (E4, tranchées en [7.4](007-04-en-tetes-adresses-et-encodages.md)).
