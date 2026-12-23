# Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit

> **Statut** : à faire · **Dépend de** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) clos (R4), [Jalon 7 — Relais Elixir](007-relais-elixir.md), [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, la réception de production est : Internet ─25─► Postfix ─LMTP─► relais Elixir (file PostgreSQL `amnesic_relay`) ─HTTPS /v1─► API Phoenix, sur la machine à la maison. Mailpit et le relais PHP sont retirés, en production comme en préproduction. Les jetons `php-prod` et `php-preprod` sont révoqués. Le port d'essai `2525` est fermé sur la box et sur la machine. Chaque mail accepté par Postfix depuis la bascule est dans l'API, ou son absence est expliquée. La documentation de la réception décrit cet état, et l'étiquette `v2-jalon-9` porte les notes de version.

## Contexte

C'est la seconde bascule de [D1](001-01-decisions-architecture.md). Au départ, le jalon 6 est clos : l'API Phoenix sert la production depuis la machine, alimentée par Mailpit et le relais PHP inchangés (jeton `php-prod`). Le relais Elixir de production est installé mais n'a jamais tourné ([7.11](007-11-installation-et-mise-en-service.md)). Postfix écoute sur le port d'essai `2525`, sans trafic de production. Il livre déjà la préproduction ([8.6](008-06-chaine-de-preproduction.md)).

Postfix et le relais Elixir changent ensemble : l'un ne peut pas changer sans l'autre sans placer Postfix devant Mailpit, option écartée en [D1](001-01-decisions-architecture.md). R5 de [1.7](001-07-strategie-de-bascule-et-communication.md) compense ce pas plus grand par une recette complète sur le vrai chemin ([9.1](009-01-recette-de-bout-en-bout.md)) : port `2525` ouvert sur la box, Postfix et relais de production, API de production. Mailpit et Postfix ne tiennent jamais le port 25 en même temps : la bascule ne se fait pas par étapes.

Après le J0 de [9.3](009-03-bascule-de-production.md), Mailpit n'écoute plus qu'en local (`127.0.0.1:1025`). Il garde 7 jours, en lecture seule, les mails reçus avant la bascule : il sert de source de rejeu ([9.4](009-04-observation-et-vidange.md)). Les mails suivants sont dans l'archive du relais ([7.8](007-08-refus-archive-et-commandes.md)). Le relais PHP finit sa file, puis s'arrête. Le retour arrière vers Mailpit ([9.2](009-02-procedure-de-retour-arriere.md)) reste possible jusqu'au retrait ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)), point de non-retour annoncé dès le J0 de 9.3 (R9).

Les règles R1 à R12 de [1.7](001-07-strategie-de-bascule-et-communication.md) s'appliquent. Ce jalon n'en décrit que l'application. Les écarts du registre de [1.3](001-03-specification-du-contrat-v1.md) visibles ici sont annoncés selon la ligne « 9 » du plan de communication : EC-09, EC-10, EC-12, EC-14 à EC-17, EC-20 à EC-23, EC-33 à EC-35 et EC-37 (EC-36 si les tags `+` sont abandonnés). EC-27 (un rapport par relais sur la page Statut) se voit de nouveau, avec deux relais, pendant la vidange, et EC-32 (champ `label` des mails) passe de `php-prod` à `elixir-prod` pour les mails reçus par Postfix.

## Périmètre

**Inclus** :
- recette de bout en bout sur la machine, par le port d'essai : relais Elixir de production démarré (jeton `elixir-prod`), phases des Parties 3 et 8 adaptées dans le journal de recette (les Parties ne sont corrigées qu'en 9.6), tests de sécurité, pannes, parité du corpus sur la chaîne réelle, script de rejeu et script de comptage ([9.1](009-01-recette-de-bout-en-bout.md)) ;
- retour arrière vers Mailpit et le relais PHP, écrit, répété et chronométré avant le go ([9.2](009-02-procedure-de-retour-arriere.md)) ;
- bascule de production : go/no-go, communication, Postfix sur le port 25, Mailpit en SMTP local, journal ([9.3](009-03-bascule-de-production.md)) ;
- observation de 7 jours, vidange de l'ancienne chaîne, arrêt du relais PHP ([9.4](009-04-observation-et-vidange.md)) ;
- retrait de Mailpit et du relais PHP, production et préproduction, jetons révoqués, port `2525` fermé ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) ;
- documentation de la réception : README de `v2/relay` et `v2/postfix`, renvois du tutoriel V1, textes neutres du Dashboard figés ([9.6](009-06-documentation-de-la-reception.md)).

**Exclu** (et où c'est traité) :
- code du relais Elixir : [Jalon 7](007-relais-elixir.md) ; configuration de Postfix et chaîne de préproduction : [Jalon 8](008-postfix-reception-et-livraison-au-relais.md) ;
- import des mails de Mailpit dans l'API : option supprimée. Mailpit garde les mails d'avant la bascule pendant leurs 7 jours de rétention, soit toute la fenêtre ; un rejeu ciblé suffit ([9.4](009-04-observation-et-vidange.md)) ;
- réécriture complète du tutoriel d'installation : [10.1](010-01-tutoriel-d-installation-v2.md) ; README de référence : [10.2](010-02-readme-et-documentation-de-reference.md) ;
- suppression de `relay/` et des Parties V1 du dépôt, retrait de l'alias `Mailpit-Label` ([D18](001-01-decisions-architecture.md)) : [10.4](010-04-retrait-du-code-v1.md) ;
- revue de l'interface : [Jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md) ;
- IPv6 : aucune ([D4](001-01-decisions-architecture.md)).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [9.1 — Recette de bout en bout](009-01-recette-de-bout-en-bout.md) | Relais de production en service (`elixir-prod`, `v2-jalon-9-rcN`) ; journal de recette vert sur le port `2525` ; tests de sécurité et de pannes ; `rapport-jalon-9.md` ; script de rejeu et script de comptage ; dossier de go | [Jalon 8](008-postfix-reception-et-livraison-au-relais.md) (8.1 à 8.9), [7.11](007-11-installation-et-mise-en-service.md), [7.10](007-10-tests-et-ci.md), jalon 6 clos (R4), [1.5](001-05-corpus-mime-de-reference.md), [1.7](001-07-strategie-de-bascule-et-communication.md), [4.1](004-01-authentification-du-relais.md) |
| [9.2 — Procédure de retour arrière](009-02-procedure-de-retour-arriere.md) | `v2/postfix/retour-arriere.md`, kit `/root/retour-jalon-9/`, transport de vidange de dernier recours, scénario `retour` en CI, répétition chronométrée sur VM | [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), [8.3](008-03-transport-lmtp-et-file.md), [8.4](008-04-tls-et-certbot.md), [8.8](008-08-supervision-de-la-file.md), [8.9](008-09-ci-de-la-configuration-postfix.md), [7.8](007-08-refus-archive-et-commandes.md), [2.2](002-02-reception-v1-sur-la-machine.md), [1.7](001-07-strategie-de-bascule-et-communication.md) ; répétée avant 9.3 |
| [9.3 — Bascule de production](009-03-bascule-de-production.md) | J-7, J-1 (go/no-go), J0 : Postfix sur le port 25, Mailpit en `127.0.0.1:1025`, contrôles, suite `production` avec `contrat` ; journal de bascule | 9.1, 9.2, jalon 6 clos (R4), [1.7](001-07-strategie-de-bascule-et-communication.md), [2.5](002-05-sauvegardes-hors-de-la-maison.md), [2.7](002-07-supervision-et-coupures.md) ; PR de 9.6 relue au go |
| [9.4 — Observation et vidange de l'ancienne chaîne](009-04-observation-et-vidange.md) | Contrôles quotidiens de 7 jours, vidange du relais PHP constatée puis arrêt, rejeu depuis Mailpit, clôture, `v2-jalon-9` | 9.3, 9.1 (script de comptage), [8.8](008-08-supervision-de-la-file.md), [7.8](007-08-refus-archive-et-commandes.md), [6.1](006-01-preparation-de-la-v1.md), [1.7](001-07-strategie-de-bascule-et-communication.md), [2.7](002-07-supervision-et-coupures.md) |
| [9.5 — Retrait de Mailpit et du relais PHP](009-05-retrait-de-mailpit-et-du-relais-php.md) | Unités, conteneurs, images, volumes, réseaux, secrets et règles ufw retirés ; `php-prod` et `php-preprod` révoqués ; NAT `2525` retiré ; crochet `amnesic-cert-deploy.sh` ; vérification sans la suite | 9.4, 9.6, [1.7](001-07-strategie-de-bascule-et-communication.md), [2.3](002-03-box-dns-et-resolution-locale.md), [2.5](002-05-sauvegardes-hors-de-la-maison.md), [2.6](002-06-preproduction-sur-la-machine.md), [4.1](004-01-authentification-du-relais.md), [8.4](008-04-tls-et-certbot.md) ; annoncé au J0 de 9.3 (R9) |
| [9.6 — Documentation de la réception](009-06-documentation-de-la-reception.md) | README de `v2/relay` et de `v2/postfix`, Parties V1 corrigées ou marquées remplacées, textes neutres du Dashboard figés | [7.1](007-01-application-configuration-et-deploiement.md), [7.11](007-11-installation-et-mise-en-service.md), [7.8](007-08-refus-archive-et-commandes.md), [7.9](007-09-ping-de-sante.md), [Jalon 8](008-postfix-reception-et-livraison-au-relais.md) (8.1 à 8.8), 9.1, [5.10](005-10-documentation-integree.md), [6.6](006-06-documentation-de-l-api-phoenix.md) ; partie 1 fusionnée au J0 de 9.3, partie 2 au J0 de 9.5 |

9.2 et 9.6 s'écrivent pendant 9.1. La répétition de 9.2 précède le go de 9.3.

## Critères de sortie

- [ ] La recette de [9.1](009-01-recette-de-bout-en-bout.md) est verte, chaque ligne avec sa sortie collée. `v2/contract/corpus/rapport-jalon-9.md` n'a aucun écart inexpliqué.
- [ ] Le retour arrière de [9.2](009-02-procedure-de-retour-arriere.md) a été répété sur VM sans perte (20 mails injectés, 20 arrivés). Sa durée figure dans le dossier de go. Le scénario `retour` est vert en CI.
- [ ] Les critères « go » de [1.7](001-07-strategie-de-bascule-et-communication.md) sont mesurés et notés au journal avant le J0.
- [ ] Au J0, le projet `production` de la suite ([1.4](001-04-suite-de-contrat-executable.md)) est vert avec le jeton `contrat`, et `sdk/sdk-e2e.test.ts` est vert depuis un poste hors de la maison.
- [ ] Pendant les 7 jours d'observation ([9.4](009-04-observation-et-vidange.md)) :
  - aucune ligne `status=bounced` ou `status=expired` hors `relay=none` ;
  - aucun mail accepté par Postfix absent de l'API après 15 minutes (script de comptage de 9.1, joué chaque jour) ;
  - file de Postfix vide pour les transports `amnesic` et `amnesic_preprod`, hors rafale ([8.8](008-08-supervision-de-la-file.md)) ;
  - mails refusés par l'API (état `failed`) absents ou expliqués ; aucune série de `452` ;
  - sauvegarde quotidienne réussie (`last-success` de `amnesic-backup`), aucune alerte de `amnesic-db-check` ;
  - chaque coupure relevée par [2.7](002-07-supervision-et-coupures.md) notée et expliquée.
- [ ] Tests anti-relais et anti-rebond verts à la clôture, depuis l'extérieur, sur le port 25.
- [ ] Vidange constatée : Mailpit ne reçoit plus rien depuis le J0, `bin/status.php` à 0 en attente, refus expliqués, relais PHP arrêté.
- [ ] L'étiquette `v2-jalon-9` porte les notes de version (R6). Le journal de bascule (R11) est archivé.
- [ ] [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) est faite, annoncée au moins 7 jours avant : plus aucune unité, conteneur, volume, réseau, image ni secret de Mailpit ou du relais PHP ; `php-prod` et `php-preprod` reçoivent `401` ; ni la box ni ufw ne laissent passer `2525` ; le crochet Certbot ne recharge que Postfix ; sonde `swaks` et script de rejeu verts.
- [ ] [9.6](009-06-documentation-de-la-reception.md) est publiée : aucune page du Dashboard ne rend le mot « Mailpit ».
- [ ] Aucun jeton du relais ni valeur `mpt_…` dans les journaux de Postfix, du relais et de l'API (recherche `grep` après la fenêtre).

## Risques et parades

| Risque | Parade |
|---|---|
| Mail accepté par Postfix puis perdu (arrêt brutal du relais, de PostgreSQL) | `250` LMTP seulement après la validation de la transaction ([D7](001-01-decisions-architecture.md)) ; injection de pannes de [7.10](007-10-tests-et-ci.md) ; `podman kill` en recette ([9.1](009-01-recette-de-bout-en-bout.md)) ; script de comptage chaque jour |
| Rebond vers un expéditeur usurpé | [D8](001-01-decisions-architecture.md) : `soft_bounce=yes` sur `amnesic` et `amnesic_preprod`, aucun client `smtp` dans `master.cf` ; `tcpdump` muet en recette ; test anti-rebond rejoué à la clôture |
| Relais ouvert | Domaines limités à la table `regexp:` et à la vue ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) ; CI de [8.9](008-09-ci-de-la-configuration-postfix.md) ; test depuis l'extérieur en 9.1 et à la clôture |
| Domaine accepté par la regex de Mailpit, non déclaré dans le Dashboard : refusé en `550` après le J0 (EC-21) | Relevé de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) ; écart entre `regex-mailpit.sh` et la regex en place, vérifié à J-7 et à J-1 ; domaine déclaré avant le go ([9.3](009-03-bascule-de-production.md)) |
| PostgreSQL indisponible | Postfix répond `451 4.3.0` (à vérifier, E8), jamais `5xx` ; le relais garde sa file ; les expéditeurs réessaient ; essai fait en 9.1 sans arrêter le serveur |
| Retour arrière avec un relais Elixir en panne : file de Postfix bloquée | Mailpit reprend le port 25 sans attendre cette file, que Postfix garde sans écouter ; transport de vidange vers Mailpit en dernier recours ; aucun mail supprimé ([9.2](009-02-procedure-de-retour-arriere.md), [D8](001-01-decisions-architecture.md)) |
| Certificat de Mailpit expiré le jour d'un retour arrière | Crochet de [8.4](008-04-tls-et-certbot.md) qui copie le certificat tant que Mailpit est installé ; contrôle hebdomadaire jusqu'à 9.5 |
| Relais PHP arrêté avant d'avoir tout relayé | Arrêt seulement à `0` en attente ([9.4](009-04-observation-et-vidange.md)) ; rejeu par `replay.php` depuis Mailpit jusqu'à 9.5 |
| Mail d'avant la bascule à rejouer après 9.5 | Impossible, et annoncé : la rétention de Mailpit (7 jours) couvre la fenêtre ; 9.5 attend la fin de la fenêtre |
| Mise à jour d'un paquet du chemin pendant la fenêtre | PostgreSQL, nginx, `postfix` et `postfix-pgsql` retenus par `apt-mark hold` du J-1 de [9.3](009-03-bascule-de-production.md) à la clôture de [9.4](009-04-observation-et-vidange.md) ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md), R6) |
| File du relais pleine (`452 4.3.1`) | Plafond `RELAY_QUEUE_MAX_BYTES` mesuré en 9.1 ; Postfix réessaie ; des `452` répétés sont un déclencheur de retour |
| Mail de préproduction enregistré en production | Table `transport` de [8.6](008-06-chaine-de-preproduction.md) ; contrôle en 9.1 ; après un retour arrière, ces mails arrivent « non attribués » dans Mailpit, comme en V1 |
| Coupure de courant ou de box pendant la fenêtre | Les expéditeurs réessaient ; Postfix, PostgreSQL et le relais repartent seuls ; coupure notée au journal ([2.7](002-07-supervision-et-coupures.md)) |
| Port `2525` oublié ouvert | Fermé à la fin de 9.1, retiré de la box et d'ufw en 9.5 au plus tard ; il porte la même configuration que le port 25 |
| Deux relais sur la page Statut : lecture confuse | Un rapport par libellé ([5.9](005-09-page-statut.md)), annoncé (EC-27) ; section `php-prod` disparue après 9.5 |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici : [D1](001-01-decisions-architecture.md) (réception en une seule bascule, Postfix jamais devant Mailpit) ; [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) (contrat gelé) ; [D7](001-01-decisions-architecture.md) (LMTP, file en PostgreSQL, archive de rejeu) ; [D8](001-01-decisions-architecture.md) (jamais de rebond) ; [D9](001-01-decisions-architecture.md) et [D10](001-01-decisions-architecture.md) (ID, `Created`) ; [D11](001-01-decisions-architecture.md) (Bcc) ; [D18](001-01-decisions-architecture.md) (le relais Elixir envoie `Relay-Label`) ; [D20](001-01-decisions-architecture.md) (domaines lus dans PostgreSQL) ; [D21](001-01-decisions-architecture.md) (socket LMTP) ; [D23](001-01-decisions-architecture.md) (un jeton par relais) ; [D26](001-01-decisions-architecture.md) (mails jamais sauvegardés) ; [D27](001-01-decisions-architecture.md) (Mailpit épinglé jusqu'à son retrait) ; [D28](001-01-decisions-architecture.md) (préproduction) ; [D29](001-01-decisions-architecture.md) (50 Mo) ; règles R1 à R12 de [1.7](001-07-strategie-de-bascule-et-communication.md).

**Prises dans ce jalon** :
- recette sur la chaîne de production elle-même, par le port d'essai, avec l'organisation de test dédiée ; relais de production en service dès la recette ([9.1](009-01-recette-de-bout-en-bout.md)) ;
- retour arrière : Postfix cesse d'écouter, Mailpit reprend le port 25 aussitôt, et la file de Postfix est vidée ensuite ; transport de vidange vers Mailpit en dernier recours seulement ([9.2](009-02-procedure-de-retour-arriere.md)) ;
- Mailpit gardé 7 jours en SMTP local et en lecture seule, sans import ([9.3](009-03-bascule-de-production.md), [9.4](009-04-observation-et-vidange.md)) ;
- crochet Certbot renommé `amnesic-cert-deploy.sh` au retrait ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) ;
- documentation fusionnée en deux fois : au J0 de la bascule, puis au J0 du retrait ([9.6](009-06-documentation-de-la-reception.md)).

**Encore ouvertes** :
- forme de `master_service_disable = smtp/inet` sur le Postfix de Debian 13 (à vérifier sur la VM de [9.2](009-02-procedure-de-retour-arriere.md), point 8 ; le scénario `retour` ne vise `smtp/inet` qu'après le J0 de [9.3](009-03-bascule-de-production.md)) ;
- prise en compte d'un `relay_transport` modifié par les mails déjà `deferred` (à vérifier, scénario `retour` de 9.2) ;
- clé du fichier de renouvellement de Certbot pour le crochet renommé (à vérifier en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) ;
- durée du retour arrière annoncée : fixée après la répétition de 9.2.
