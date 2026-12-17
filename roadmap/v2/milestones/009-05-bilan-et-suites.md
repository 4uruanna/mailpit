# Étape 9.5 — Bilan et suites

> **Jalon** : [Jalon 9 — Documentation, retrait de la V1 et clôture](009-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [9.4](009-04-retrait-du-code-v1.md) (release 2.0.0, étiquette `v2.0.0`), [9.3](009-03-sdk-et-utilisateurs.md) (SDK 0.1.1, message de fin) · **Taille** : S

## Objectif

Clore la V2 par un document unique, `roadmap/v2/bilan.md`. Il contient :
- l'état final de chaque écart assumé ;
- un bilan chiffré et sourcé de chaque bascule ;
- le statut de chaque décision ;
- les « à vérifier » de la documentation, soldés ou passés en dette ;
- la dette restante ;
- les pistes V2.x, chacune avec un critère de décision.

Les pistes sont relues avec l'utilisateur, qui choisit celles qui feront une suite. Aucune n'est promise.

## Existant V1

Cette étape ne porte pas de comportement V1. Elle s'appuie sur ce que la V2 a produit, et sur quelques faits V1 qui motivent les pistes :
- **Registre des écarts** `contract/ecarts.md` ([1.3](001-03-specification-du-contrat-v1.md)), limité aux différences visibles d'un utilisateur ou d'un client :
  - EC-01 à EC-14 : par exemple EC-08 (`Relay-Label`), EC-09 (format d'ID), EC-10 (`Created`), EC-12 (`Received`), EC-13 (réveil de `wait`), EC-14 (plus de 1 000 pièces) ;
  - EC-15 à EC-23, réservés en 1.3 : en-têtes retirés par Postfix, réponses de session SMTP de Postfix, en-tête trop long (EC-15 à EC-17, mesurés en [2.7](002-07-corpus-a-travers-postfix.md) et [2.10](002-10-recette-sur-port-d-essai.md)) ; configuration invalide et texte SIGNIN-NOADMIN (EC-18, EC-19) ; `Received` de Mailpit absent (EC-20, [8.3](008-03-recette-de-bout-en-bout.md)) ; mail coupé en deux pendant la coexistence des paliers (EC-21, [8.2](008-02-bascule-progressive-par-domaine.md)) ; sous-domaine à deux niveaux (EC-22, [8.6](008-06-domaines-synchronises.md)) ; mail de la file Postfix absent de `pending` du jalon 2 au jalon 8 (EC-23) ;
  - EC-24 à EC-30, réservés eux aussi en 1.3 : sessions, collation ICU (paires relevées par E6 comprises), textes neutres, page Statut par relais, limites sous verrou et détails de rendu du Dashboard (EC-24 à EC-29, visibles au jalon 6) ; destinataire relivré après une coupure de la session LMTP (EC-30, [7.10](007-10-tests-et-ci.md)) ;
  - EC-31 et au-delà : écarts conditionnels confirmés en chemin (SMTPUTF8, `Host` absent, minuscules Unicode ou saut de ligne final d'un ID, classes d'équivalence du comparateur…) et toute différence découverte ensuite.
- **Rapports figés** : parité du jalon 4 (`contract/parity/rapport-jalon-4.md`, [4.11](004-11-compatibilite-sdk-et-parite.md)), corpus à travers Postfix (`rapport-postfix.md`, 2.7), parité du jalon 8 (`rapport-jalon-8.md`, 8.3), reprise (`rapport-reprise.md`, [6.2](006-02-reprise-des-donnees.md)).
- **Journaux de bascule** (R11 de [1.7](001-07-strategie-de-bascule-et-communication.md)) : jalons 2, 6 et 8, retraits de [6.7](006-07-retrait-d-ovh.md), [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) et [9.4](009-04-retrait-du-code-v1.md), lectures à froid et installation à blanc ([9.1](009-01-tutoriel-d-installation-v2.md)).
- **Décisions** D1 à D30 ([1.1](001-01-decisions-architecture.md)), et les sections « Décisions encore ouvertes » des fichiers de jalon.
- **« À vérifier »** : environ 370 dans les fichiers de jalons et d'étapes au moment de leur écriture (à recompter). La documentation livrée en a aussi.
- **Faits V1 qui motivent des pistes** :
  - webhook de Mailpit vers un tiers sans signature ni nouvel essai (WH-01), devenu obsolète en 9.1 ;
  - rétention globale de 7 jours et 4 096 mails ([`api/README.md`](../../../api/README.md), section Rétention) ;
  - inscription validée par un administrateur, sans invitation ;
  - aucun filtrage anti-spam ([D30](001-01-decisions-architecture.md)) ;
  - aucun AAAA (DNS-01).

## Travail à réaliser

1. **Collecter** les sources listées plus haut dans une branche de travail. Rien n'est recopié en entier : le bilan cite et renvoie.
2. **Registre final** : `contract/ecarts.md` reçoit deux colonnes, sans réécrire les lignes.
   - **Statut**, une des trois valeurs :
     - **permanent** : écart assumé pour toujours, documenté (par exemple EC-09) ;
     - **clos** : il n'était visible que pendant la transition. C'est le cas d'EC-21 (mail coupé en deux quand ses destinataires étaient dans deux domaines routés différemment, [8.2](008-02-bascule-progressive-par-domaine.md)) et d'EC-23 (file Postfix comptée par le relais depuis le jalon 8) ;
     - **obsolète** : il ne concernait que la comparaison avec PHP.
   - **Annoncé** : le message de [1.7](001-07-strategie-de-bascule-et-communication.md) qui l'a fait connaître.

   Un écart permanent jamais annoncé est annoncé dans le message de clôture (point 9).
3. **Bilan chiffré par bascule**, en un tableau dont chaque nombre cite sa source (journal, rapport, requête) :

   | Colonne | Contenu |
   |---|---|
   | Critères de sortie | tenus, ou levés avec leur raison |
   | Fenêtres R4 | nombre, durée, redémarrages de fenêtre |
   | Retours arrière | déclenchés ou non, durée réelle contre durée chronométrée |
   | Incidents | nombre, gravité, correctif |
   | Mails perdus | objectif 0 : comptage du journal Postfix contre l'API |
   | Rebonds | `status=bounced` dans le journal Postfix, objectif 0 ([D8](001-01-decisions-architecture.md)) |
   | Gel annoncé et réel | jalon 6 surtout ([6.5](006-05-bascule-de-production.md)) |
   | Latence | réception SMTP → mail lisible par l'API, p50 et p95, V1 contre V2, si les deux ont été mesurés ; délai de réveil de `wait` (EC-13) |

   Une mesure absente est notée « non mesurée », jamais estimée.
4. **Décisions** : D1 à D30 reçoivent chacune un statut : **validée**, **amendée** (avec le lien vers l'amendement) ou **abandonnée**. Chaque « Décision encore ouverte » d'un jalon est tranchée, avec un lien vers l'endroit où elle l'a été, ou passe en dette.
5. **« À vérifier »** :
   - pour la documentation livrée : `grep -rn "à vérifier" README.md api relay postfix contract docs sdk/README.md`. Chaque occurrence est soldée (le fait est vérifié et la marque retirée), ou passe en dette avec un propriétaire ;
   - pour la roadmap : seulement un comptage et la liste de ceux qui ont changé une décision. Elle reste un document historique.
6. **Dette**, en tableau `Point | Effet aujourd'hui | Proposition | Taille`. Points connus à ce jour :
   - `fake-api.ts` du SDK non aligné sur le contrat (pas de `429`, pas de `400` sur un motif), [9.3](009-03-sdk-et-utilisateurs.md) ;
   - images de base reconstruites à la main chaque mois ([1.6](001-06-socle-elixir-et-ci.md)) ;
   - collations ICU : `REINDEX` à chaque montée d'ICU ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
   - écarts de `snippet` acceptés en [8.3](008-03-recette-de-bout-en-bout.md) ;
   - troncature de [7.7](007-07-troncature.md) peut-être inutile : nombre de mails `truncated` en production depuis le jalon 8, à mesurer avant de la simplifier ;
   - colonnes `payload` et `source_ip` gardées pour la compatibilité ([D12](001-01-decisions-architecture.md)) ;
   - un seul nœud ([D24](001-01-decisions-architecture.md)) ;
   - mails non sauvegardés ([D26](001-01-decisions-architecture.md), choix de [3.8](003-08-serveur-postgresql-et-sauvegardes.md)) : c'est une décision, à rouvrir seulement sur un besoin, avec une purge à 7 jours prouvée à la destination ;
   - publication npm manuelle, sans provenance ;
   - alias `Mailpit-Label`, s'il a été gardé en [9.4](009-04-retrait-du-code-v1.md) ;
   - dépôt GitHub toujours nommé `mailpit`.
7. **Pistes V2.x**. Chacune est décrite par : besoin, esquisse, impact sur le contrat `/v1` et sur la sécurité, prérequis, taille, critère de décision.

   | Piste | Esquisse | Impact et risque | Critère de décision |
   |---|---|---|---|
   | Envoi du `.eml` brut à l'API | Le relais pousse aussi le brut ; route d'extension pour le lire | Stockage plus que doublé ; nouvelle route, `/v1` inchangé | Demande d'A1 de vérifier le MIME ou DKIM d'origine |
   | LiveView pour le Dashboard | Pages en temps réel | Conflit possible avec la CSP stricte ([D13](001-01-decisions-architecture.md)), WebSocket à travers nginx | Besoin réel de rafraîchissement automatique |
   | Multi-nœud | PubSub distribué pour `wait`, spool par nœud | Distribution Erlang à protéger ; casse [D24](001-01-decisions-architecture.md) | Disponibilité exigée au-delà d'un serveur |
   | Rétention et quotas par organisation | Durée et plafond réglés dans le Dashboard | Comportement visible par A1 ; à annoncer | Une organisation qui sature les 4 096 mails |
   | Invitations | Lien d'invitation à copier, car le serveur n'envoie aucun mail ([D8](001-01-decisions-architecture.md)) | Jeton d'invitation à durée courte | Volume d'inscriptions à valider |
   | Webhooks sortants signés | HMAC, nouvel essai, journal de livraison ; successeur de la Partie 6 V1 | Sortie réseau de l'API, risque de SSRF | Demande d'un tiers, réponse au message de 9.3 |
   | MTA-STS, TLS-RPT (DANE) | Politique publiée sur HTTPS, rapports reçus | DANE demande DNSSEC chez OVH (à vérifier) | Expéditeurs qui exigent TLS |
   | Postscreen ou DNSBL | Filtrage avant `RCPT` | Revient sur [D30](001-01-decisions-architecture.md) ; faux refus possibles | Volume de spam mesuré dans le journal Postfix |

   À décrire aussi, en une ligne chacune : domaines lus en direct par `socketmap` au lieu de la table synchronisée ([8.6](008-06-domaines-synchronises.md)) ; IPv6 et AAAA ; montée vers Debian 14 ; SDK 0.2 (fausse API alignée, extensions) ; renommage du dépôt, après vérification des redirections de GitHub pour les liens publiés.
8. **Publier** `roadmap/v2/bilan.md`, puis :
   - lien depuis `roadmap/v2/roadmap.md` ;
   - statut `fait` dans l'en-tête de chaque fichier de jalon et dans celui de `roadmap/v2/roadmap.md` ;
   - notes de la release `v2.0.0` complétées par un lien vers le bilan.
9. **Clore** :
   - message court à A4, et à A1 si un écart permanent n'avait jamais été annoncé ;
   - relecture du bilan avec l'utilisateur : chaque piste reçoit « retenue », « plus tard » ou « non » ;
   - les pistes retenues deviennent le point de départ d'une roadmap V2.x séparée.

## Comportements à préserver

| Élément | Règle |
|---|---|
| Production | Aucun déploiement dans cette étape |
| Registre des écarts | Lignes inchangées ; seules les colonnes Statut et Annoncé s'ajoutent |
| Rapports figés et journaux | Cités, jamais modifiés |
| Contrat `/v1` et SDK | Inchangés ; une piste qui les toucherait le dit dans sa colonne d'impact |

## Tests

- Vérificateur de liens (job de documentation) sur `roadmap/v2/bilan.md` et `contract/ecarts.md`.
- Contrôle scripté du registre : chaque ligne `EC-` a un statut parmi les trois valeurs et un message d'annonce.
- Contrôle scripté des décisions : chaque `D1` à `D30` apparaît une fois dans le tableau des statuts du bilan.
- Recherche de secrets sur le bilan, comme pour la documentation : aucun jeton, aucune IP réelle, aucune adresse personnelle recopiée depuis un journal.
- Relecture par l'utilisateur, notée en tête du bilan.

## Critères d'acceptation

- [ ] Chaque écart du registre a un statut final et son message d'annonce.
- [ ] Le bilan chiffré couvre les jalons 2, 6, 8 et 9 ; chaque nombre a sa source, et les mesures absentes sont marquées « non mesurée ».
- [ ] D1 à D30 ont chacune un statut ; aucune « décision encore ouverte » de jalon n'est restée sans suite.
- [ ] Aucune marque « à vérifier » ne reste dans la documentation livrée hors du tableau de dette.
- [ ] Tableau de dette et pistes V2.x complets, chaque piste avec sa taille et son critère de décision.
- [ ] `roadmap/v2/bilan.md` publié et lié, jalons marqués `fait`, notes de `v2.0.0` complétées.
- [ ] Relecture avec l'utilisateur faite ; décision écrite pour chaque piste.

## Points d'attention

- **Chiffres honnêtes.** Un nombre sans source n'entre pas dans le bilan. Un critère levé pendant un jalon est dit tel quel, avec sa raison.
- **Pas de promesse.** Une piste n'est ni datée ni engagée tant que l'utilisateur ne l'a pas retenue.
- **Données sensibles des journaux.** Les journaux de bascule peuvent contenir des adresses de test, des IP ou des débuts de jeton. Le bilan les agrège et n'en recopie aucune.
- **Roadmap historique.** Après cette étape, on ne corrige plus la roadmap pour la faire coller à la réalité : les écarts sont expliqués dans le bilan.
