# Jalon 10 — Documentation, retrait de la V1 et clôture

> **Statut** : à faire · **Dépend de** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md), [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, le dépôt ne contient plus que la V2, rangée à la racine : `api/` (Phoenix), `relay/` (Elixir), `postfix/`, `contract/`, `server/`, `sdk/` et `docs/`. Le code PHP n'existe plus que sous l'étiquette `v1-final`. Un exploitant installe toute la chaîne sur une machine Debian 13 neuve, à la maison derrière une box ([D4](001-01-decisions-architecture.md)), en suivant le seul tutoriel `docs/installation.md` : ce fait est vérifié par une installation à blanc. Les README de référence sont à jour et gardent les ancres citées par le SDK 0.1.0. `amnesic-mail-sdk` 0.1.1 est publié sans changement de code. Le relais envoie `Relay-Label`. L'étiquette `v2.0.0` clôt le jalon, et le bilan de la V2 (écarts, dette, pistes V2.x) est écrit. La V2 sort avec l'interface du Dashboard de la V1, portée à parité au [jalon 5](005-dashboard-phoenix.md) ; sa revue vient ensuite, au [jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md).

## Contexte

Après le [jalon 9](009-bascule-de-la-reception.md), la production n'a plus rien de la V1 : Postfix → relais Elixir (LMTP, file PostgreSQL) → API Phoenix, tout sur la machine à la maison. OVH Perso est retiré ([6.7](006-07-retrait-d-ovh.md)) ; la zone DNS reste chez OVH. Mailpit et le relais PHP le sont aussi ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)). Il n'existe plus aucun retour arrière vers la V1 en production (matrice de [1.7](001-07-strategie-de-bascule-et-communication.md)).

Le dépôt, lui, reste dans son état de transition ([D19](001-01-decisions-architecture.md)) :
- le code PHP est dans `api/` et `relay/`. Ses jobs CI `api` et `relay` de [`tests.yml`](../../../.github/workflows/tests.yml) sont requis jusqu'à [10.4](010-04-retrait-du-code-v1.md) ([1.6](001-06-socle-elixir-et-ci.md)) ;
- la V2 est sous `v2/` (`api`, `relay`, `postfix`, `contract`, `server`), avec son workflow `v2.yml`. Plusieurs jobs ne servent qu'à la comparaison avec PHP : `contract-v1`, `contract-v1-lent`, `parite`, `reprise`, et la capture du JSON V1 du corpus par Mailpit et le relais PHP ;
- le tutoriel [`docs/mailpit.md`](../../../docs/mailpit.md) est un hybride. La Partie 4 a reçu des corrections minimales et les Parties 7 et 8 un encadré « remplacée » ([9.6](009-06-documentation-de-la-reception.md)) ; les autres, des bandeaux et des corrections minimales ([6.6](006-06-documentation-de-l-api-phoenix.md), 9.6). Aucune n'est encore réécrite pour la V2. La machine elle-même (box, PostgreSQL, sauvegardes hors de la maison, supervision) n'est décrite que dans le README de `v2/server` ([jalon 2](002-machine-a-la-maison.md)) ;
- le README publié sur npm avec la 0.1.0 est figé. Il parle de l'« API Mailpit », de PHP et de MySQL, et il cite trois ancres de `api/README.md` (SDK-22).

Ce jalon ne change pas le contrat `/v1` ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)) ni l'interface du Dashboard. En production, il ne fait que deux déploiements ordinaires : le passage à `Relay-Label` ([D18](001-01-decisions-architecture.md)), puis l'API et le relais reconstruits depuis l'arborescence finale (release 2.0.0). Le retrait du code V1 est le dernier point de non-retour annoncé de la V2 ([R9](001-07-strategie-de-bascule-et-communication.md)).

## Périmètre

**Inclus** :
- nouveau tutoriel d'installation complet pour la machine à la maison : machine et accès SSH, box, zone DNS et résolution locale, certificats DNS-01, PostgreSQL, API et nginx, Postfix, relais, recette, sauvegardes hors de la maison et supervision ; Partie 6 V1 (webhook) déclarée obsolète ([10.1](010-01-tutoriel-d-installation-v2.md)) ;
- README de référence finaux (`api`, `relay`, `postfix`, `contract`, `server`), ancres publiques gardées, requêtes d'exploitation, README racine, `docs/propositions/` marqué historique ([10.2](010-02-readme-et-documentation-de-reference.md)) ;
- SDK 0.1.1 (documentation seulement), vérification des liens en CI, communication de fin de V2 ([10.3](010-03-sdk-et-utilisateurs.md)) ;
- suppression du code PHP, `v2/*` remonté à la racine, CI réduite à la V2, `Relay-Label`, étiquettes `v1-final` et `v2.0.0` ([10.4](010-04-retrait-du-code-v1.md)) ;
- registre final des écarts, bilan chiffré des bascules des jalons 6 et 9, dette et pistes V2.x ([10.5](010-05-bilan-et-suites.md)).

**Exclu** (et où c'est traité) :
- contenu de référence de la réception (README du relais et de Postfix) : écrit en [9.6](009-06-documentation-de-la-reception.md) ; ici, il est seulement finalisé ([10.2](010-02-readme-et-documentation-de-reference.md)), et les Parties 3, 7 et 8 du tutoriel s'en servent sans le recopier ([10.1](010-01-tutoriel-d-installation-v2.md), avec la recette de [9.1](009-01-recette-de-bout-en-bout.md)) ;
- création du README de l'API Phoenix ([6.6](006-06-documentation-de-l-api-phoenix.md)) et de celui de la machine ([jalon 2](002-machine-a-la-maison.md)) : consolidés ici ;
- revue des écrans et des parcours du Dashboard : [jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md), après `v2.0.0` ;
- toute nouvelle fonctionnalité : les pistes V2.x sont seulement décrites en [10.5](010-05-bilan-et-suites.md) ;
- tout changement du contrat `/v1` ou du code du SDK : aucun.

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [10.1 — Tutoriel d'installation V2](010-01-tutoriel-d-installation-v2.md) | `docs/installation.md` et Parties 1 à 9, `docs/mailpit/` retiré, renvoi vers `v1-final` et `v2-jalon-6`, installation à blanc réussie sur un Debian 13 neuf | [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md), [9.6](009-06-documentation-de-la-reception.md), [6.6](006-06-documentation-de-l-api-phoenix.md) ; README de `v2/server` ([jalon 2](002-machine-a-la-maison.md)) |
| [10.2 — README et documentation de référence](010-02-readme-et-documentation-de-reference.md) | README de `api`, `relay`, `postfix`, `contract` et `server` finaux ; futur README racine ; ancres publiques vérifiées en CI ; requêtes SQL complétées et figées ; `docs/propositions/` historique | 10.1, [6.6](006-06-documentation-de-l-api-phoenix.md), [9.6](009-06-documentation-de-la-reception.md) ; [1.4](001-04-suite-de-contrat-executable.md), [1.6](001-06-socle-elixir-et-ci.md), [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) et [8.1](008-01-installation-et-socle-sans-envoi.md) pour les autres README |
| [10.4 — Retrait du code V1](010-04-retrait-du-code-v1.md) | `api/` et `relay/` PHP supprimés, `v2/*` à la racine (historique gardé), CI V2 seule, `Relay-Label`, release 2.0.0 déployée, étiquettes `v1-final` et `v2.0.0` | 10.1, 10.2, [6.7](006-07-retrait-d-ovh.md), [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) ; annonce J-7 |
| [10.3 — SDK et utilisateurs](010-03-sdk-et-utilisateurs.md) | `amnesic-mail-sdk` 0.1.1 publié (seule `VERSION` change dans le code compilé), liens du README vérifiés en CI, message de fin de V2 | 10.2, 10.4 (publication et message), [4.11](004-11-compatibilite-sdk-et-parite.md) (`sdk-e2e`) |
| [10.5 — Bilan et suites](010-05-bilan-et-suites.md) | `roadmap/v2/bilan.md` : registre final, bilan chiffré, décisions et « à vérifier » soldés, dette, pistes V2.x ; jalons 1 à 10 marqués `fait` | 10.4, 10.3 |

**Ordre** : 10.1, puis 10.2, puis 10.4, puis 10.3, puis 10.5.
- Exception : le point 1 de 10.4 (passage du relais à `Relay-Label`, déploiement ordinaire) se fait dès le début du jalon, en même temps que 10.1. Sa fenêtre de 7 jours sans `Mailpit-Label` est ainsi close quand la release 2.0.0 décide du sort de l'alias.
- La documentation passe avant le retrait du code : après 10.4, plus rien ne doit renvoyer à un fichier PHP.
- Les chemins `v2/…` cités par 10.1 et 10.2 sont réécrits mécaniquement en 10.4, sous le contrôle du vérificateur de liens.
- La préparation de 10.3 (textes, script de liens) peut avancer en même temps que 10.4. La publication et le message attendent l'étiquette `v2.0.0`, pour que les liens du README npm visent l'arborescence finale.
- Le [jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md) peut commencer son audit (11.1) dès le jalon 9 clos ; ses changements d'écrans attendent `v2.0.0`.

## Critères de sortie

- [ ] Installation à blanc ([10.1](010-01-tutoriel-d-installation-v2.md)) faite à froid ([R12](001-07-strategie-de-bascule-et-communication.md)), sur une machine Debian 13 neuve : Parties 1 à 8 suivies telles quelles, recette de la Partie 8 verte (redémarrage de la machine compris), sauvegarde hors de la maison et restauration de la Partie 9 jouées, balayage des ports depuis l'extérieur conforme à [D4](001-01-decisions-architecture.md), durée notée, écarts corrigés.
- [ ] `docs/mailpit/` n'existe plus. `docs/mailpit.md` n'est qu'un renvoi de quelques lignes, si cette option est retenue en 10.1.
- [ ] `git ls-files '*.php' '**/composer.json' '**/composer.lock'` ne renvoie rien. `v2/` n'existe plus. `git grep -n 'v2/' -- . ':!roadmap'` ne renvoie que la liste d'exceptions de [10.4](010-04-retrait-du-code-v1.md).
- [ ] `git grep -niw mailpit -- . ':!roadmap'` ne renvoie que des lignes autorisées : annexes « Pour les habitués de la V1 » des README, section « Ce qui a changé depuis la V1 » et annexe « Résultats de la V1 » du tutoriel, registre, corpus et rapports figés, renvoi `docs/mailpit.md`, document historique, URL du dépôt GitHub `4uruanna/mailpit` (nom gardé, [10.5](010-05-bilan-et-suites.md)).
- [ ] La CI ne contient plus de job PHP ni MySQL. Tous les jobs restants sont verts sur la branche principale, la protection de branche est à jour, et le job `sdk` (Node 22 et 24) est toujours requis.
- [ ] `git log --follow` montre l'historique antérieur au déplacement pour `api/mix.exs`, `relay/mix.exs`, `contract/ecarts.md`, `postfix/main.cf` et `server/README.md`.
- [ ] Les URL `https://github.com/4uruanna/mailpit/blob/main/api/README.md#jetons-développeurs`, `#motifs--monapp-mailamnesicdev` et `#attendre-un-mail--wait-et-since` mènent à la bonne section : contrôle hors ligne en CI ([10.3](010-03-sdk-et-utilisateurs.md)), plus une ouverture manuelle après 10.4.
- [ ] `npm view amnesic-mail-sdk version` donne `0.1.1`. La description et les mots-clés ne citent ni Mailpit ni PHP. La comparaison du code compilé de 0.1.0 et 0.1.1 ne montre que la valeur de `VERSION`. `sdk-e2e` est vert contre Phoenix avec le dépôt, 0.1.0 et 0.1.1.
- [ ] En production, le relais envoie `Relay-Label`, la page Statut montre `elixir-prod` « Connecté », et la décision sur l'alias `Mailpit-Label` est écrite et appliquée ([10.4](010-04-retrait-du-code-v1.md)).
- [ ] La release 2.0.0 est vérifiée en production comme après [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) : script de rejeu de [9.1](009-01-recette-de-bout-en-bout.md) vert, sonde `swaks` lue par `wait`. Le jeton `contrat` n'existe plus : la suite de contrat complète ([1.4](001-04-suite-de-contrat-executable.md)) est verte en CI sur le commit déployé ([R7](001-07-strategie-de-bascule-et-communication.md)).
- [ ] Les étiquettes `v1-final` et `v2.0.0` existent, et `v2.0.0` porte les notes de version ([R6](001-07-strategie-de-bascule-et-communication.md)). Le retrait du code a été annoncé à J-7 ([R9](001-07-strategie-de-bascule-et-communication.md)). Le journal de bascule ([R11](001-07-strategie-de-bascule-et-communication.md)) est signé.
- [ ] Le message de fin de V2 (ligne « 10 » de [1.7](001-07-strategie-de-bascule-et-communication.md)) est envoyé aux publics A1 à A4.
- [ ] `roadmap/v2/bilan.md` est publié ([10.5](010-05-bilan-et-suites.md)) : chaque EC du registre a un statut final, [D1](001-01-decisions-architecture.md) à [D30](001-01-decisions-architecture.md) sont validées ou amendées, chaque « à vérifier » des README et de la documentation est soldé ou passé en dette, et les pistes V2.x sont relues avec l'utilisateur.

## Risques et parades

| Risque | Parade |
|---|---|
| Ancres citées par le README npm 0.1.0 cassées par une réécriture ou par le déplacement | Titres repris à l'identique ([6.6](006-06-documentation-de-l-api-phoenix.md)) ; liste d'ancres publiques vérifiée en CI sur `api/README.md` et sur son successeur avant 10.4 ([10.2](010-02-readme-et-documentation-de-reference.md)), puis sur les URL du README du SDK ([10.3](010-03-sdk-et-utilisateurs.md)) |
| Tutoriel qui diverge de la configuration réelle | Extraits marqués par leur fichier source et comparés en CI ; installation à blanc ([10.1](010-01-tutoriel-d-installation-v2.md)) |
| Tutoriel qui ouvre plus que [D4](001-01-decisions-architecture.md) (22, 80, 2525 ou 5432 exposés) | Partie 2 : box limitée aux redirections 25 et 443 ; balayage `nmap` depuis l'extérieur pendant l'installation à blanc ([10.1](010-01-tutoriel-d-installation-v2.md)) |
| Aucune seconde box avec IP fixe et port 25 entrant pour l'installation à blanc | Machine d'essai louée le temps de l'essai, et Partie 2 relue contre la vraie box, sans y toucher ([10.1](010-01-tutoriel-d-installation-v2.md)) |
| Historique git perdu au déplacement de `v2/*` | Suppression et déplacement en commits distincts, fusion sans squash, `git log --follow` vérifié sur la branche ([10.4](010-04-retrait-du-code-v1.md)) |
| Perte de la seule spécification exécutable de la V1 | Contrat écrit et registre dans `contract/`, corpus figé, rapports de parité versionnés ; code PHP lisible à `v1-final` |
| Jobs renommés : protection de branche bloquante, ou contrôles requis qui disparaissent | Liste des contrôles requis mise à jour dans la même fenêtre que la fusion, et relevée avant et après au journal ([10.4](010-04-retrait-du-code-v1.md)) |
| Relais revenu à son image `:previous` après le retrait de l'alias `Mailpit-Label` : libellé perdu sur la page Statut | Alias retiré seulement quand `:previous` envoie aussi `Relay-Label` et après 7 jours sans `Mailpit-Label` reçu ([10.4](010-04-retrait-du-code-v1.md)) |
| Publication npm fautive (code modifié, fichier en trop, version irréversible) | `npm pack --dry-run` comparé à la liste de 0.1.0, code compilé comparé, publication manuelle relue ; une erreur se corrige par une 0.1.2, jamais par un retrait ([10.3](010-03-sdk-et-utilisateurs.md)) |
| Liens externes vers `docs/mailpit/…` cassés | Renvoi `docs/mailpit.md` gardé, et V1 lisible à `v1-final` ([10.1](010-01-tutoriel-d-installation-v2.md)) |
| Tutoriel V1 introuvable : à `v1-final`, les Parties 7 et 8 portent l'encadré « remplacée » et la Partie 4 des corrections minimales ([9.6](009-06-documentation-de-la-reception.md)) | Le renvoi `docs/mailpit.md` cite aussi `v2-jalon-6`, où se lit le tutoriel complet de la chaîne Mailpit + relais PHP ([10.1](010-01-tutoriel-d-installation-v2.md)) |
| Liens de la roadmap vers les fichiers V1 tous cassés après 10.4 | Bandeau en tête de `roadmap/v2/roadmap.md`, et liens de `roadmap/` vérifiés contre l'arbre de `v1-final`, `bilan.md` excepté ([10.4](010-04-retrait-du-code-v1.md)) |
| Secret, jeton ou IP réels recopiés dans la documentation (IP de la box, réglages de la box, inventaire des secrets) | Recherches `mpt_[0-9a-f]{48}`, IPv4 hors plages d'exemple et jetons du relais, dans le job de documentation ; README de `server/` sans aucune valeur secrète ([10.2](010-02-readme-et-documentation-de-reference.md)) |
| Bilan bâclé ou promesses floues | Critères de sortie ci-dessus ; chaque piste a son critère de décision et sa taille ([10.5](010-05-bilan-et-suites.md)) |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D19](001-01-decisions-architecture.md) : V1 supprimée, `v2/*` (dont `v2/server`) remonté à la racine ;
- [D18](001-01-decisions-architecture.md) : `Relay-Label` envoyé par le relais à partir de [10.4](010-04-retrait-du-code-v1.md) ;
- [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) : contrat et SDK 0.1.0 inchangés ;
- [D4](001-01-decisions-architecture.md), [D5](001-01-decisions-architecture.md), [D7](001-01-decisions-architecture.md), [D8](001-01-decisions-architecture.md), [D20](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md), [D26](001-01-decisions-architecture.md), [D28](001-01-decisions-architecture.md), [D29](001-01-decisions-architecture.md) et [D30](001-01-decisions-architecture.md) : décrites dans le tutoriel telles qu'elles sont appliquées ;
- règles [R6](001-07-strategie-de-bascule-et-communication.md), [R9](001-07-strategie-de-bascule-et-communication.md) et [R11](001-07-strategie-de-bascule-et-communication.md).

**Prises dans ce jalon** :
- tutoriel dans `docs/installation.md` et `docs/installation/`, Parties renumérotées dans l'ordre des dépendances (le relais et la recette gardent les numéros 7 et 8), renvoi `docs/mailpit.md`, Partie 6 obsolète, annexes Debian 12 supprimées ([10.1](010-01-tutoriel-d-installation-v2.md)) ;
- étiquette `v1-final` posée sur le commit de `v2-jalon-9`, avant la branche de retrait ; les renvois de [10.1](010-01-tutoriel-d-installation-v2.md) la citent déjà ([10.4](010-04-retrait-du-code-v1.md)) ;
- README racine tiré de `v2/README.md`, ancres publiques listées et vérifiées, sorties des requêtes SQL figées avant la disparition de MySQL ([10.2](010-02-readme-et-documentation-de-reference.md)) ;
- retrait en quatre commits, workflow unique, outils liés à PHP ou à Mailpit retirés (`contract-v1`, `parite`, `reprise`, `import-v1`, `export-v1`, capture du JSON V1 du corpus), réglage de transition `:reception_postfix` retiré avec sa branche `false`, versions 2.0.0 ; `v2.0.0` tient lieu d'étiquette de clôture du jalon ([10.4](010-04-retrait-du-code-v1.md)) ;
- 0.1.1 : seule la constante `VERSION` change dans le code, 0.1.0 n'est pas dépréciée ([10.3](010-03-sdk-et-utilisateurs.md)).

**Écartées** : un tutoriel par mode d'hébergement ([D4](001-01-decisions-architecture.md) n'en retient qu'un) ; garder `v2/` comme dossier de la V2 une fois la V1 retirée ; retoucher l'interface avant `v2.0.0` (le [jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md) le fait).

**Encore ouvertes** :
- administration de la machine hors de la maison : aucun port SSH n'est ouvert sur Internet ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) ; le tutoriel le dit, et un VPN éventuel est une piste de [10.5](010-05-bilan-et-suites.md) ;
- retrait ou maintien de l'alias `Mailpit-Label` dans Phoenix : retrait recommandé, sous conditions ([10.4](010-04-retrait-du-code-v1.md)) ;
- noms des jobs CI après la fusion des workflows ([10.4](010-04-retrait-du-code-v1.md)) ;
- renommage du dépôt GitHub `mailpit` : déconseillé pendant la V2 ; les redirections de GitHub sont à vérifier, et la décision est renvoyée à [10.5](010-05-bilan-et-suites.md) ;
- pistes V2.x retenues pour une suite : décision de l'utilisateur en [10.5](010-05-bilan-et-suites.md).
