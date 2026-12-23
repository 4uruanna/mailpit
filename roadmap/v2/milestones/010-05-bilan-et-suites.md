# Étape 10.5 — Bilan et suites

> **Jalon** : [Jalon 10 — Documentation, retrait de la V1 et clôture](010-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [10.4](010-04-retrait-du-code-v1.md) (release 2.0.0, étiquette `v2.0.0`), [10.3](010-03-sdk-et-utilisateurs.md) (SDK 0.1.1, message de fin) · **Taille** : S

## Objectif

Clore la V2.0 par un document unique, `roadmap/v2/bilan.md`. Il contient :
- l'état final de chaque écart assumé ;
- un bilan chiffré et sourcé des deux bascules de production, l'API au jalon 6 et la réception au jalon 9 ;
- le statut de chaque décision ;
- les « à vérifier » de la documentation, soldés ou passés en dette ;
- la dette restante ;
- les pistes V2.x, chacune avec un critère de décision.

Les pistes sont relues avec l'utilisateur, qui choisit celles qui feront une suite. Aucune n'est promise. La revue de l'interface n'est pas une piste : c'est le [jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md), déjà décidé, qui suit `v2.0.0` ; le bilan lui transmet ce qu'il a appris des utilisateurs du Dashboard.

## Existant V1

Cette étape ne porte pas de comportement V1. Elle s'appuie sur ce que la V2 a produit, et sur quelques faits V1 qui motivent les pistes :
- **Registre des écarts** `contract/ecarts.md` ([1.3](001-03-specification-du-contrat-v1.md)), limité aux différences visibles d'un utilisateur ou d'un client :
  - [EC-01](001-03-specification-du-contrat-v1.md) à [EC-14](001-03-specification-du-contrat-v1.md) : par exemple [EC-08](001-03-specification-du-contrat-v1.md) (`Relay-Label`), [EC-09](001-03-specification-du-contrat-v1.md) (format d'ID), [EC-10](001-03-specification-du-contrat-v1.md) (`Created`), [EC-12](001-03-specification-du-contrat-v1.md) (`Received` de Postfix), [EC-13](001-03-specification-du-contrat-v1.md) (réveil de `wait`), [EC-14](001-03-specification-du-contrat-v1.md) (plus de 500 parties) ;
  - [EC-15](001-03-specification-du-contrat-v1.md) à [EC-23](001-03-specification-du-contrat-v1.md) : en-têtes retirés par Postfix, réponses de session SMTP de Postfix, en-tête trop long ([EC-15](001-03-specification-du-contrat-v1.md) à [EC-17](001-03-specification-du-contrat-v1.md), mesurés en [8.7](008-07-corpus-a-travers-postfix.md) et [9.1](009-01-recette-de-bout-en-bout.md)) ; configuration invalide et texte SIGNIN-NOADMIN ([EC-18](001-03-specification-du-contrat-v1.md), [EC-19](001-03-specification-du-contrat-v1.md)) ; `Received` de Mailpit absent, ainsi que l'en-tête `Bcc` qu'il ajoutait, selon ce que l'utilisateur tranche ([EC-20](001-03-specification-du-contrat-v1.md)) ; domaine déclaré ou retiré accepté ou refusé dès la connexion SMTP suivante ([EC-21](001-03-specification-du-contrat-v1.md), [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) ; sous-domaine à deux niveaux ([EC-22](001-03-specification-du-contrat-v1.md), [4.10](004-10-vue-des-domaines-acceptes.md)) ; mail de la file de Postfix compté dans `pending` ([EC-23](001-03-specification-du-contrat-v1.md), [8.8](008-08-supervision-de-la-file.md)) ; tous visibles au jalon 9 sauf [EC-18](001-03-specification-du-contrat-v1.md) et [EC-19](001-03-specification-du-contrat-v1.md) ;
  - [EC-24](001-03-specification-du-contrat-v1.md) à [EC-29](001-03-specification-du-contrat-v1.md) : sessions, collation ICU (paires relevées par [E6](001-02-essais-de-faisabilite.md) comprises), textes neutres, page Statut par relais, limites sous verrou et détails de rendu du Dashboard ([EC-24](001-03-specification-du-contrat-v1.md) à [EC-29](001-03-specification-du-contrat-v1.md), visibles au jalon 6) ;
  - [EC-31](001-03-specification-du-contrat-v1.md) à [EC-33](001-03-specification-du-contrat-v1.md) : URL `http://` sans réponse depuis Internet, faute de port 80 ([EC-31](001-03-specification-du-contrat-v1.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), visible au jalon 6) ; champ `label` par relais, `php-prod` puis `elixir-prod` ([EC-32](001-03-specification-du-contrat-v1.md), visible au jalon 6 puis 9) ; avis de Postfix enregistrés comme mails ([EC-33](001-03-specification-du-contrat-v1.md), [8.3](008-03-transport-lmtp-et-file.md), visible au jalon 9) ;
  - [EC-34](001-03-specification-du-contrat-v1.md) à [EC-37](001-03-specification-du-contrat-v1.md), visibles au jalon 9, selon ce que l'utilisateur tranche en [1.1](001-01-decisions-architecture.md) : `Message-ID` non généré, `Return-Path` non posé, tags `nom+tag@…`, mail aux en-têtes illisibles accepté ;
  - EC-38 et au-delà : écarts conditionnels confirmés en chemin (SMTPUTF8, `Host` absent, minuscules Unicode ou saut de ligne final d'un ID, classes d'équivalence du comparateur…), et toute différence découverte ensuite.
- **Rapports figés** : parité du jalon 4 (`contract/parity/rapport-jalon-4.md`, [4.11](004-11-compatibilite-sdk-et-parite.md)), corpus à travers Postfix (`rapport-postfix.md`, 8.7), parité sur la chaîne réelle (`contract/corpus/rapport-jalon-9.md`, [9.1](009-01-recette-de-bout-en-bout.md)), reprise (`rapport-reprise.md`, [6.2](006-02-reprise-des-donnees.md)).
- **Journaux de bascule** ([R11](001-07-strategie-de-bascule-et-communication.md)) : jalons 6 et 9 ; déménagement de la réception V1 ([2.2](002-02-reception-v1-sur-la-machine.md)) s'il a eu lieu ; retraits de [6.7](006-07-retrait-d-ovh.md), [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) et [10.4](010-04-retrait-du-code-v1.md) ; restaurations répétées ([2.5](002-05-sauvegardes-hors-de-la-maison.md)), lectures à froid et installation à blanc ([10.1](010-01-tutoriel-d-installation-v2.md)).
- **Supervision** : alertes et coupures relevées par la sonde extérieure et les sondes horaires ([2.7](002-07-supervision-et-coupures.md)).
- **Décisions** [D1](001-01-decisions-architecture.md) à [D30](001-01-decisions-architecture.md) ([1.1](001-01-decisions-architecture.md)), dont celles qui attendaient un essai de [1.2](001-02-essais-de-faisabilite.md), et les sections « Décisions encore ouvertes » des fichiers de jalon.
- **« À vérifier »** : plusieurs centaines dans les fichiers de jalons et d'étapes (comptage fait au début de l'étape). La documentation livrée en a aussi.
- **Faits V1 qui motivent des pistes** :
  - webhook de Mailpit vers un tiers sans signature ni nouvel essai (WH-01), devenu obsolète en 10.1 ;
  - rétention globale de 7 jours et 4 096 mails ([`api/README.md`](../../../api/README.md), section Rétention) ;
  - inscription validée par un administrateur, sans invitation ;
  - aucun filtrage anti-spam ([D30](001-01-decisions-architecture.md)) ;
  - aucun AAAA (DNS-01).

## Travail à réaliser

1. **Collecter** les sources listées plus haut dans une branche de travail. Rien n'est recopié en entier : le bilan cite et renvoie.
2. **Registre final** : `contract/ecarts.md` reçoit deux colonnes, sans réécrire les lignes.
   - **Statut**, une des trois valeurs :
     - **permanent** : écart assumé pour toujours, documenté (par exemple [EC-09](001-03-specification-du-contrat-v1.md), [EC-21](001-03-specification-du-contrat-v1.md)) ;
     - **clos** : il n'était visible que pendant une transition ; la valeur reste prévue pour un écart trouvé en chemin, aucun écart connu n'étant dans ce cas à l'écriture de la roadmap ;
     - **obsolète** : il ne concernait qu'un artefact de PHP ou la comparaison avec la V1 (par exemple [EC-03](001-03-specification-du-contrat-v1.md)).
   - **Annoncé** : le message de [1.7](001-07-strategie-de-bascule-et-communication.md) qui l'a fait connaître (jalon 6, 9 ou 10).

   Un écart permanent jamais annoncé est annoncé dans le message de clôture (point 9).
3. **Bilan chiffré par bascule**, en un tableau par jalon (6 et 9) dont chaque nombre cite sa source (journal, rapport, requête) :

   | Colonne | Contenu |
   |---|---|
   | Critères de sortie | tenus, ou levés avec leur raison |
   | Fenêtre [R4](001-07-strategie-de-bascule-et-communication.md) | durée, redémarrages de la fenêtre |
   | Retours arrière | déclenchés ou non, durée réelle contre durée chronométrée |
   | Incidents | nombre, gravité, correctif |
   | Coupures | coupures de courant, de box ou d'accès : nombre, durée, mails retardés (sonde extérieure) |
   | Mails perdus | objectif 0 : jalon 6, mails relayés par le relais PHP contre l'API ; jalon 9, lignes `status=sent` du journal de Postfix contre l'API (script de comptage de 9.1) |
   | Rebonds | `status=bounced` ou `status=expired` hors `relay=none`, d'après le script de comptage de 8.8, objectif 0 ([D8](001-01-decisions-architecture.md)) |
   | Gel annoncé et réel | jalon 6 ([6.5](006-05-bascule-de-production.md)) |
   | Latence | réception SMTP → mail lisible par l'API, p50 et p95, V1 contre V2, si les deux ont été mesurés ; délai de réveil de `wait` ([EC-13](001-03-specification-du-contrat-v1.md)) |

   Une mesure absente est notée « non mesurée », jamais estimée. Les retraits (6.7, 9.5, 10.4) ont une ligne chacun : date relative, incident éventuel.
4. **Décisions** : [D1](001-01-decisions-architecture.md) à [D30](001-01-decisions-architecture.md) reçoivent chacune un statut : **validée**, **amendée** (avec le lien vers l'amendement) ou **abandonnée**. Celles qui attendaient un essai citent son résultat (par exemple [D7](001-01-decisions-architecture.md) et [D24](001-01-decisions-architecture.md) avec [E3](001-02-essais-de-faisabilite.md), [D20](001-01-decisions-architecture.md) avec [E8](001-02-essais-de-faisabilite.md)). Chaque « Décision encore ouverte » d'un jalon est tranchée, avec un lien vers l'endroit où elle l'a été, ou passe en dette.
5. **« À vérifier »** :
   - pour la documentation livrée : `grep -rn "à vérifier" README.md api relay postfix contract server docs sdk/README.md`. Chaque occurrence est soldée (le fait est vérifié et la marque retirée), ou passe en dette avec un propriétaire ;
   - pour la roadmap : seulement un comptage et la liste de ceux qui ont changé une décision. Elle reste un document historique.
6. **Dette**, en tableau `Point | Effet aujourd'hui | Proposition | Taille`. Points connus à ce jour :
   - `fake-api.ts` du SDK non aligné sur le contrat (pas de `429`, pas de `400` sur un motif), [10.3](010-03-sdk-et-utilisateurs.md) ;
   - images de base reconstruites à la main chaque mois ([1.6](001-06-socle-elixir-et-ci.md)) ;
   - collations ICU : `REINDEX` à chaque montée d'ICU ([2.4](002-04-serveur-postgresql.md)) ;
   - écarts de `snippet` acceptés en [9.1](009-01-recette-de-bout-en-bout.md) ;
   - troncature de [7.7](007-07-troncature.md) peut-être inutile : nombre de mails `truncated` en production depuis le jalon 9, à mesurer avant de la simplifier ;
   - colonnes `payload` et `source_ip` gardées pour la compatibilité ([D12](001-01-decisions-architecture.md)) ;
   - un seul nœud ([D24](001-01-decisions-architecture.md)) ;
   - pièces jointes en `bytea` ([D24](001-01-decisions-architecture.md)) : place et mémoire suivies ; stockage en morceaux (repli d'[E3](001-02-essais-de-faisabilite.md)) seulement si une mesure l'exige ;
   - mails non sauvegardés ([D26](001-01-decisions-architecture.md), choix de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) : c'est une décision, à rouvrir seulement sur un besoin, avec une purge à 7 jours prouvée à la destination ;
   - une seule machine, à la maison ([D4](001-01-decisions-architecture.md)) : une coupure arrête l'API et la réception ; aucune administration hors de la maison ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) ;
   - publication npm manuelle, sans provenance ;
   - dépôt GitHub toujours nommé `mailpit`.
7. **Pistes V2.x**. Chacune est décrite par : besoin, esquisse, impact sur le contrat `/v1` et sur la sécurité, prérequis, taille, critère de décision.

   | Piste | Esquisse | Impact et risque | Critère de décision |
   |---|---|---|---|
   | Envoi du `.eml` brut à l'API | Le relais pousse aussi le brut ; route d'extension pour le lire | Stockage plus que doublé dans PostgreSQL ; nouvelle route, `/v1` inchangé | Demande d'A1 de vérifier le MIME ou DKIM d'origine |
   | LiveView pour le Dashboard | Pages en temps réel | Conflit possible avec la CSP stricte ([D13](001-01-decisions-architecture.md)), WebSocket à travers nginx | Besoin réel de rafraîchissement automatique, relevé par l'audit de [11.1](011-01-audit-des-parcours.md) |
   | Multi-nœud | PubSub distribué pour `wait`, plusieurs nœuds de l'API | Distribution Erlang à protéger ; casse [D24](001-01-decisions-architecture.md) ; demande une seconde machine ([D4](001-01-decisions-architecture.md)) | Disponibilité exigée au-delà d'une machine |
   | Rétention et quotas par organisation | Durée et plafond réglés dans le Dashboard | Comportement visible par A1 ; à annoncer | Une organisation qui sature les 4 096 mails |
   | Invitations | Lien d'invitation à copier, car le serveur n'envoie aucun mail ([D8](001-01-decisions-architecture.md)) | Jeton d'invitation à durée courte | Volume d'inscriptions à valider |
   | Webhooks sortants signés | HMAC, nouvel essai, journal de livraison ; successeur de la Partie 6 V1 | Sortie réseau de l'API, risque de SSRF | Demande d'un tiers, réponse au message de 10.3 |
   | MTA-STS, TLS-RPT (DANE) | Politique publiée sur HTTPS, rapports reçus | DANE demande DNSSEC chez OVH (à vérifier) | Expéditeurs qui exigent TLS |
   | Postscreen ou DNSBL | Filtrage avant `RCPT` | Revient sur [D30](001-01-decisions-architecture.md) ; faux refus possibles | Volume de spam mesuré dans le journal Postfix |

   À décrire aussi, en une ligne chacune : administration hors de la maison par un VPN (port UDP à rediriger sur la box, contraire à la règle « 25 et 443 seulement » de [D4](001-01-decisions-architecture.md)) ; hébergement de secours hors de la maison si les coupures mesurées au point 3 dépassent ce que les utilisateurs acceptent (revient sur [D4](001-01-decisions-architecture.md)) ; IPv6 et AAAA ; montée vers Debian 14 ; SDK 0.2 (fausse API alignée, extensions) ; renommage du dépôt, après vérification des redirections de GitHub pour les liens publiés.
8. **Publier** `roadmap/v2/bilan.md`, puis :
   - lien depuis `roadmap/v2/roadmap.md` ;
   - statut `fait` dans l'en-tête des fichiers des jalons 1 à 10 ; le sommaire `roadmap/v2/roadmap.md` dit « V2.0 faite, jalon 11 en cours » (ou « à faire ») ;
   - notes de la release `v2.0.0` complétées par un lien vers le bilan.
9. **Clore** :
   - message court à A4, et à A1 si un écart permanent n'avait jamais été annoncé ;
   - relecture du bilan avec l'utilisateur : chaque piste reçoit « retenue », « plus tard » ou « non » ;
   - les pistes retenues deviennent le point de départ d'une roadmap V2.x séparée ;
   - les retours sur l'interface reçus par le canal de signalement depuis le jalon 6 sont remis à l'audit de [11.1](011-01-audit-des-parcours.md), sans adresse ni nom recopiés.

## Comportements à préserver

| Élément | Règle |
|---|---|
| Production | Aucun déploiement dans cette étape |
| Registre des écarts | Lignes inchangées ; seules les colonnes Statut et Annoncé s'ajoutent |
| Rapports figés et journaux | Cités, jamais modifiés |
| Contrat `/v1` et SDK | Inchangés ; une piste qui les toucherait le dit dans sa colonne d'impact |
| Interface du Dashboard | Inchangée ; sa revue appartient au [jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md) |

## Tests

- Vérificateur de liens (job de documentation) sur `roadmap/v2/bilan.md` et `contract/ecarts.md`.
- Contrôle scripté du registre : chaque ligne `EC-` a un statut parmi les trois valeurs et un message d'annonce, sauf [EC-30](001-03-specification-du-contrat-v1.md), numéro supprimé.
- Contrôle scripté des décisions : chaque `D1` à `D30` apparaît une fois dans le tableau des statuts du bilan.
- Recherche de secrets sur le bilan, comme pour la documentation : aucun jeton, aucune IP réelle (ni celle de la box), aucune adresse personnelle recopiée depuis un journal.
- Relecture par l'utilisateur, notée en tête du bilan.

## Critères d'acceptation

- [ ] Chaque écart du registre a un statut final et son message d'annonce.
- [ ] Le bilan chiffré couvre les bascules des jalons 6 et 9 et les retraits 6.7, 9.5 et 10.4 ; chaque nombre a sa source, et les mesures absentes sont marquées « non mesurée ».
- [ ] [D1](001-01-decisions-architecture.md) à [D30](001-01-decisions-architecture.md) ont chacune un statut ; aucune « décision encore ouverte » de jalon n'est restée sans suite.
- [ ] Aucune marque « à vérifier » ne reste dans la documentation livrée hors du tableau de dette.
- [ ] Tableau de dette et pistes V2.x complets, chaque piste avec sa taille et son critère de décision.
- [ ] `roadmap/v2/bilan.md` publié et lié, jalons 1 à 10 marqués `fait`, notes de `v2.0.0` complétées.
- [ ] Relecture avec l'utilisateur faite ; décision écrite pour chaque piste ; retours sur l'interface remis à 11.1.

## Points d'attention

- **Chiffres honnêtes.** Un nombre sans source n'entre pas dans le bilan. Un critère levé pendant un jalon est dit tel quel, avec sa raison.
- **Pas de promesse.** Une piste n'est ni datée ni engagée tant que l'utilisateur ne l'a pas retenue.
- **Données sensibles des journaux.** Les journaux de bascule peuvent contenir des adresses de test, des IP ou des débuts de jeton. Le bilan les agrège et n'en recopie aucune.
- **Roadmap historique.** Après cette étape, on ne corrige plus la roadmap des jalons 1 à 10 pour la faire coller à la réalité : les écarts sont expliqués dans le bilan. Seul le jalon 11 avance encore.
- **Disponibilité.** Les coupures de la machine à la maison sont le prix assumé de [D4](001-01-decisions-architecture.md). Le bilan les chiffre sans les juger ; la décision d'y remédier revient à l'utilisateur, par la piste d'hébergement de secours.
