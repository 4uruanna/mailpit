# Jalon 7 — Relais Elixir

> **Statut** : à faire · **Dépend de** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) (étapes [1.2](001-02-essais-de-faisabilite.md) à [1.6](001-06-socle-elixir-et-ci.md)) ; [2.7](002-07-corpus-a-travers-postfix.md) pour l'oracle à travers Postfix ; [2.8](002-08-supervision-de-la-file.md) et [4.5](004-05-ping-de-sante.md) pour le ping de santé ; développé en parallèle des jalons 3 à 6, mais clos seulement après [3.9](003-09-release-proxy-tls-et-preproduction.md) (API de préproduction), [4.11](004-11-compatibilite-sdk-et-parite.md) (job `contract-phoenix`) et [5.9](005-09-utilisateurs-et-page-statut.md) (page Statut par relais), que ses critères de sortie utilisent · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, `v2/relay` est une release OTP prête à déployer. Elle reçoit les mails de Postfix en LMTP et écrit chacun dans un spool durable avant de répondre `250 2.0.0 <ID> mis en file`. Un worker relaie ensuite le spool vers l'API `/v1`, avec les règles du relais PHP. Le jalon se vérifie ainsi :
- la suite de contrat de [1.4](001-04-suite-de-contrat-executable.md), côté client, est verte ;
- le rapport de parité du corpus n'a aucun écart hors du registre de [1.3](001-03-specification-du-contrat-v1.md) ;
- les tests d'injection de pannes et l'essai de bout en bout avec un vrai Postfix sont verts en CI ;
- une instance de préproduction tourne sur le serveur sous Quadlet.

Aucun mail de production ne passe encore par ce relais : la bascule est au [jalon 8](008-postfix-vers-le-relais-elixir.md).

## Contexte

Le relais PHP lit Mailpit : recherche, tags, téléchargement des pièces ([`Worker.php`](../../../relay/src/Worker.php)). Il ne stocke rien. En V2, Postfix livre directement au relais ([D7](001-01-decisions-architecture.md)). Le relais reprend donc les rôles de Mailpit :
- file d'attente durable ;
- copie brute gardée (renvoi, version complète d'un mail tronqué) ;
- compteurs du ping de santé ;
- surtout, l'analyse MIME qui produit le JSON du contrat. C'est le chantier le plus risqué de la V2.

Le développement commence dès que [1.2](001-02-essais-de-faisabilite.md) à [1.6](001-06-socle-elixir-et-ci.md) sont faites. Il avance en parallèle des jalons 3 à 6, contre la fausse API du relais ([7.6](007-06-worker-et-client-api.md), dont la fidélité est vérifiée par la suite de [1.4](001-04-suite-de-contrat-executable.md) en [7.10](007-10-tests-et-ci.md)), puis contre l'API Phoenix de préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)) dès qu'elle existe. Le contrat `/v1` est gelé ([D2](001-01-decisions-architecture.md)) : le relais n'a pas besoin de l'API Phoenix pour être testé. Le jalon ne se clôt pourtant qu'après [3.9](003-09-release-proxy-tls-et-preproduction.md), [4.11](004-11-compatibilite-sdk-et-parite.md) et [5.9](005-09-utilisateurs-et-page-statut.md) : ses critères de sortie demandent un mail relayé à l'API de préproduction, le volet `phoenix` de [7.10](007-10-tests-et-ci.md) et la page Statut par relais.

Pendant tout le jalon, la production ne change pas : Postfix livre à Mailpit, le relais PHP relaie vers l'API. Mailpit reste le filet jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md). Ce jalon n'a aucun moment de bascule au sens des règles R1 à R11 de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Périmètre

**Inclus** :
- application OTP, configuration `RELAY_*`, journal au format V1, release, image Debian 13, Quadlet, sonde de santé ;
- serveur LMTP sur socket Unix ([D8](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md)) et spool durable (ID [D9](001-01-decisions-architecture.md), `Created` [D10](001-01-decisions-architecture.md)) ;
- analyse MIME complète (en-têtes, adresses, Bcc [D11](001-01-decisions-architecture.md), arbre, pièces, aperçu, [D12](001-01-decisions-architecture.md)) avec parité mesurée sur le corpus ;
- worker et client HTTP, troncature, quarantaine `failed/`, archive bornée, commandes d'exploitation, ping de santé ;
- tests portés de la V1, injection de pannes, bout en bout avec Postfix en conteneur, job CI ;
- instance de préproduction installée sur le serveur, sans transport Postfix.

**Exclu** (et où c'est traité) :
- service `amnesic` de `master.cf`, `soft_bounce`, limites et délais côté Postfix : [8.1](008-01-transport-lmtp-et-file.md) ;
- bascule par domaine et retour arrière : [8.2](008-02-bascule-progressive-par-domaine.md) ;
- import des mails de Mailpit dans le spool : [8.4](008-04-import-depuis-mailpit.md) ([7.3](007-03-spool-durable.md) prévoit seulement le dossier `import/` et `ingest_import/1`) ;
- fichier candidat des domaines acceptés, son montage et ses variables : [8.6](008-06-domaines-synchronises.md) ;
- ajout de la configuration du relais aux sauvegardes du serveur de mails ([2.12](002-12-bascule-documentation-et-observation.md)) : [8.1](008-01-transport-lmtp-et-file.md), d'après la liste de [7.1](007-01-application-configuration-et-deploiement.md) ;
- README de `v2/relay`, Parties 7 et 8 réécrites : [8.7](008-07-documentation-du-relais-et-textes.md) ;
- minuteur hôte qui écrit l'état de la file Postfix : [2.8](002-08-supervision-de-la-file.md) ; route `POST /v1/health` et page Statut par relais : [4.5](004-05-ping-de-sante.md), [5.9](005-09-utilisateurs-et-page-statut.md) ;
- passage à `Relay-Label` : [9.4](009-04-retrait-du-code-v1.md) ([D18](001-01-decisions-architecture.md)).

**Obsolètes** (déclarés ici, avec leur raison) :
- recherche, lots et décalage (R-WRK-01 à 07, R-WRK-10, R-WRK-11) : Postfix pousse chaque mail, rien n'est à rechercher ;
- tags `relayed` et `relay-failed`, « non lu » (R-TAG-01, R-TAG-02, R-UNREAD-*) : le spool porte l'état ([7.3](007-03-spool-durable.md)), `failed/` remplace le tag ([7.8](007-08-refus-archive-et-commandes.md)) ;
- webhook, `SIGUSR1`, récepteur HTTP et `/health` (R-RCV-*, R-PROC-04, R-PROC-08) : LMTP et sonde de [7.1](007-01-application-configuration-et-deploiement.md) ;
- double contrôle d'empreinte Mailpit → relais (R-DLV-08) : le relais lit son propre spool ;
- variables liées à Mailpit (R-CFG-05 à 07) : ignorées avec un avertissement ([7.1](007-01-application-configuration-et-deploiement.md)).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [7.1 — Application, configuration et déploiement](007-01-application-configuration-et-deploiement.md) | arbre de supervision, `RELAY_*` validées, journal V1, release, image, Quadlet, sonde, instance de préproduction | [1.6](001-06-socle-elixir-et-ci.md) ; [1.2](001-02-essais-de-faisabilite.md) (E2) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour l'installation |
| [7.2 — Serveur LMTP](007-02-serveur-lmtp.md) | session LMTP sur socket Unix, jamais de `5xx`, `250 2.0.0 <ID> mis en file`, arrêt en `421` | 7.1 ; [1.2](001-02-essais-de-faisabilite.md) (E1, E2) |
| [7.3 — Spool durable](007-03-spool-durable.md) | propriétaire unique, unité atomique, ID D9, `Created` D10, états, seuil d'espace libre | 7.2 ; [1.2](001-02-essais-de-faisabilite.md) (E3) |
| [7.4 — En-têtes, adresses et encodages](007-04-en-tetes-adresses-et-encodages.md) | en-têtes, adresses, Bcc, dates, jeux de caractères à parité avec le corpus | 7.1 ; [1.5](001-05-corpus-mime-de-reference.md), [2.7](002-07-corpus-a-travers-postfix.md), [1.2](001-02-essais-de-faisabilite.md) (E4) |
| [7.5 — Arbre MIME, pièces et aperçu](007-05-arbre-mime-pieces-et-apercu.md) | `Parts`, `Text`, `HTML`, `Snippet`, JSON complet figé dans le spool | 7.3, 7.4 |
| [7.6 — Worker et client API](007-06-worker-et-client-api.md) | boucle de relais, backoff, classification, client HTTP durci | 7.3, 7.5 ; [1.3](001-03-specification-du-contrat-v1.md), [1.4](001-04-suite-de-contrat-executable.md) |
| [7.7 — Troncature](007-07-troncature.md) | portage exact de `MessageTruncator` | 7.6 |
| [7.8 — Refus, archive et commandes](007-08-refus-archive-et-commandes.md) | `failed/`, archive bornée, `status`, `retry-failed`, `resend`, `show`, `purge` | 7.3, 7.6 |
| [7.9 — Ping de santé](007-09-ping-de-sante.md) | ping à cadence fixe, `pending` avec la file Postfix (EC-23 clos au jalon 8), écart d'horloge | 7.3, 7.6 ; [2.8](002-08-supervision-de-la-file.md), [4.5](004-05-ping-de-sante.md) ; [5.9](005-09-utilisateurs-et-page-statut.md) pour la vérification en préproduction |
| [7.10 — Tests et CI](007-10-tests-et-ci.md) | tests V1 portés, parité du corpus, injection de pannes, bout en bout avec Postfix | 7.1 à 7.9 ; [4.11](004-11-compatibilite-sdk-et-parite.md) pour le volet Phoenix |

## Critères de sortie

- [ ] Les dix étapes sont acceptées ; jobs `v2-relay`, `v2-images` et bout en bout du relais requis et verts.
- [ ] Suite de contrat de [1.4](001-04-suite-de-contrat-executable.md), côté client, verte contre la fausse API ; un mail réel relayé vers l'API Phoenix de préproduction avec `complete: true`.
- [ ] Parité : 100 % des cas du corpus injectés en LMTP depuis `expected/postfix/` donnent `expected/postfix/normalized.json`, hors `ID` (EC-09) et `Created` (EC-10), avec la valeur de production de `max_attachment_size` relevée en [1.5](001-05-corpus-mime-de-reference.md). Toute autre différence porte un numéro du registre de [1.3](001-03-specification-du-contrat-v1.md) : EC-12, EC-15 et EC-17 (Postfix), EC-14 (plus de 1000 pièces), EC-20 (`Received` de Mailpit, absent du brut livré en LMTP, retiré de l'oracle par l'option du comparateur de 1.5, [7.4](007-04-en-tetes-adresses-et-encodages.md)) ; un écart conditionnel confirmé en [7.4](007-04-en-tetes-adresses-et-encodages.md) ou [7.5](007-05-arbre-mime-pieces-et-apercu.md) prend EC-31 et au-delà.
- [ ] Injection de pannes de [7.10](007-10-tests-et-ci.md) verte, notamment : `kill -9` entre fsync et `250` donne un seul mail dans l'API ; relais forcé en erreur donne zéro rebond ; disque plein donne `452`, puis le mail est livré.
- [ ] Un mail de 50 Mo traverse LMTP, spool et worker sous 1 Gio de mémoire pour la BEAM (seuil repris de E4).
- [ ] Aucune ligne de journal ni aucun rapport de plantage ne contient le jeton de l'API (test de [7.1](007-01-application-configuration-et-deploiement.md)).
- [ ] L'instance `amnesic-relay-preprod` tourne sur le serveur : sonde saine, ligne de démarrage sans secret, `status` lisible, ping reçu par l'API de préproduction sous son libellé.
- [ ] Chaque comportement R-* de l'inventaire du relais marqué « à préserver » ou « à adapter » est couvert par un test nommé, ou fait partie des obsolètes ci-dessus.

## Risques et parades

| Risque | Parade |
|---|---|
| L'analyse MIME diffère de Mailpit (`Snippet`, `PartID`, `Kind`, jeux de caractères) | Oracle du corpus à travers Postfix ([2.7](002-07-corpus-a-travers-postfix.md)), parité en CI ([7.10](007-10-tests-et-ci.md)), écarts au registre, essai E4 avant le choix de bibliothèque |
| Un mail est perdu entre Postfix et le spool | `250` seulement après fsync et renommage ([7.3](007-03-spool-durable.md)), essai E3, tests `kill -9`, `soft_bounce` sur le service ([8.1](008-01-transport-lmtp-et-file.md)) |
| Le même mail arrive deux fois dans l'API | ID stable [D9](001-01-decisions-architecture.md), même réponse à tous les destinataires ([7.2](007-02-serveur-lmtp.md)), doublon détecté dans le spool ; cas résiduel (coupure entre deux réponses de destinataires) testé en [7.10](007-10-tests-et-ci.md), écart EC-30 du registre |
| Un `5xx` interne provoque un rebond vers Internet | Aucune réponse `5xx` dans la session, même pour une erreur de protocole ([7.2](007-02-serveur-lmtp.md)) ; test « relais forcé en erreur » |
| Le disque se remplit (spool, file Postfix, PostgreSQL) | Spool sur un volume distinct ([D29](001-01-decisions-architecture.md)), `RELAY_SPOOL_MIN_FREE` → `452`, archive bornée en octets et alerte ([7.8](007-08-refus-archive-et-commandes.md)) |
| Un processus local injecte de faux mails par l'entrée LMTP (R-SEC-07) | Socket Unix 0660 du groupe `postfix`, aucun port publié ; repli TCP seulement avec un secret ([7.2](007-02-serveur-lmtp.md)) |
| `gen_smtp` ne convient pas en LMTP | Implémentation minimale sur `:gen_tcp`, chiffrée en [7.2](007-02-serveur-lmtp.md) selon E1 |
| Le parseur change entre deux essais d'un même mail | Analyse figée à la première réussite ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ; `--reparse` réservé aux mails jamais acceptés ([7.8](007-08-refus-archive-et-commandes.md)) |
| Le relais n'atteint pas l'API hébergée sur le même hôte (pas de NAT en boucle) | `AddHost=` et IP source observée dans la liste des IP autorisées de l'API, essai depuis le conteneur ([7.1](007-01-application-configuration-et-deploiement.md)) |
| Le jeton fuit dans un journal ou un rapport de plantage | Jeton hors de l'état des processus, `format_status/1`, test de plantage provoqué ([7.1](007-01-application-configuration-et-deploiement.md)) |

## Décisions

Décisions appliquées : [D2](001-01-decisions-architecture.md), [D7](001-01-decisions-architecture.md) à [D12](001-01-decisions-architecture.md), [D18](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md), [D23](001-01-decisions-architecture.md), [D26](001-01-decisions-architecture.md), [D29](001-01-decisions-architecture.md). Choix propres au jalon :
- l'ID et `Created` sont calculés à la fin de `DATA` par le propriétaire du spool ([7.3](007-03-spool-durable.md)), puis repris tels quels par l'analyse ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ;
- la socket est dans un dossier dédié sous `private/`, monté dans le conteneur, sous réserve de E2 ([7.2](007-02-serveur-lmtp.md)) ;
- même une erreur de protocole n'obtient jamais de `5xx` ([7.2](007-02-serveur-lmtp.md)) ;
- le format des lignes de journal V1 est gardé ([7.1](007-01-application-configuration-et-deploiement.md)) ;
- au-delà de 1000 pièces, le mail est dégradé au lieu d'être refusé ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) : écart EC-14 du registre ;
- l'enveloppe (`MAIL FROM`, `RCPT TO`, `XFORWARD`) reste dans `meta.json` et n'est pas envoyée à l'API : le JSON ne porte que les champs du contrat ([D12](001-01-decisions-architecture.md), [7.6](007-06-worker-et-client-api.md)) ;
- au redémarrage, le délai de nouvel essai est ignoré et tous les mails en attente repartent, mais le compteur d'essais est relu ([7.6](007-06-worker-et-client-api.md)) ;
- le spool, archive comprise, n'est pas sauvegardé ([3.8](003-08-serveur-postgresql-et-sauvegardes.md), [D26](001-01-decisions-architecture.md)) ; l'archive des mails livrés garde 7 jours au plus ([7.8](007-08-refus-archive-et-commandes.md)). Seule la configuration du relais est sauvegardée, avec le serveur de mails ([7.1](007-01-application-configuration-et-deploiement.md), point 13).

Décisions ouvertes :
- `gen_smtp` ou implémentation propre (E1, tranchée en [7.2](007-02-serveur-lmtp.md)) ;
- fsync d'un dossier en OTP pur ou petite NIF (E3, tranchée en [7.3](007-03-spool-durable.md)) ;
- bibliothèques MIME et de conversion des jeux de caractères (E4, tranchées en [7.4](007-04-en-tetes-adresses-et-encodages.md)).
