# Jalon 9 — Documentation, retrait de la V1 et clôture

> **Statut** : à faire · **Dépend de** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md), [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, le dépôt ne contient plus que la V2, rangée à la racine : `api/` (Phoenix), `relay/` (Elixir), `postfix/`, `contract/`, `sdk/` et `docs/`. Le code PHP n'existe plus que sous l'étiquette `v1-final`. Un exploitant installe toute la chaîne sur un Debian 13 neuf en suivant le seul tutoriel `docs/installation.md` : ce fait est vérifié par une installation à blanc. Les README de référence sont à jour et gardent les ancres citées par le SDK 0.1.0. `amnesic-mail-sdk` 0.1.1 est publié sans changement de code. Le relais envoie `Relay-Label`. L'étiquette `v2.0.0` est posée, et le bilan de la V2 (écarts, dette, pistes V2.x) est écrit.

## Contexte

Après le [jalon 8](008-postfix-vers-le-relais-elixir.md), la production n'a plus rien de la V1 : Postfix → relais Elixir (LMTP, spool) → API Phoenix. OVH est retiré ([6.7](006-07-retrait-d-ovh.md)), Mailpit et le relais PHP aussi ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)). Il n'existe plus aucun retour arrière vers la V1 en production (matrice de [1.7](001-07-strategie-de-bascule-et-communication.md)).

Le dépôt, lui, reste dans son état de transition ([D19](001-01-decisions-architecture.md)) :
- le code PHP est dans `api/` et `relay/`. Ses jobs CI `api` et `relay` de [`tests.yml`](../../../.github/workflows/tests.yml) sont requis jusqu'à [9.4](009-04-retrait-du-code-v1.md) ([1.6](001-06-socle-elixir-et-ci.md)) ;
- la V2 est sous `v2/`, avec son workflow `v2.yml`. Plusieurs jobs ne servent qu'à la comparaison avec PHP : `contract-v1`, `parite`, `reprise`, et la capture du corpus par Mailpit ;
- le tutoriel [`docs/mailpit.md`](../../../docs/mailpit.md) est un hybride. Les Parties 7 et 8 sont réécrites pour la V2 ([8.7](008-07-documentation-du-relais-et-textes.md)), mais les Parties 1 à 6 n'ont reçu que des corrections minimales ([2.12](002-12-bascule-documentation-et-observation.md), [6.6](006-06-documentation-de-l-api-phoenix.md), [8.7](008-07-documentation-du-relais-et-textes.md)) ;
- le README publié sur npm avec la 0.1.0 est figé. Il parle de l'« API Mailpit », de PHP et de MySQL, et il cite trois ancres de `api/README.md` (SDK-22).

Ce jalon ne change pas le contrat `/v1` ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)). En production, il ne fait que deux déploiements ordinaires : l'API et le relais reconstruits depuis l'arborescence finale, puis le passage à `Relay-Label` ([D18](001-01-decisions-architecture.md)). Le retrait du code V1 est le dernier point de non-retour annoncé de la V2 (R9 de [1.7](001-07-strategie-de-bascule-et-communication.md)).

## Périmètre

**Inclus** :
- nouveau tutoriel d'installation complet, accès SSH derrière la box compris, Partie 6 (webhook) déclarée obsolète ([9.1](009-01-tutoriel-d-installation-v2.md)) ;
- README de référence finaux, ancres publiques gardées, requêtes d'exploitation, README racine, `docs/propositions/` marqué historique ([9.2](009-02-readme-et-documentation-de-reference.md)) ;
- SDK 0.1.1 (documentation seulement), vérification des liens en CI, communication de fin de V2 ([9.3](009-03-sdk-et-utilisateurs.md)) ;
- suppression du code PHP, `v2/*` remonté à la racine, CI réduite à la V2, `Relay-Label`, étiquettes `v1-final` et `v2.0.0` ([9.4](009-04-retrait-du-code-v1.md)) ;
- registre final des écarts, bilan chiffré, dette et pistes V2.x ([9.5](009-05-bilan-et-suites.md)).

**Exclu** (et où c'est traité) :
- contenu des Parties 7 (relais) et 8 (recette) : écrit en [8.7](008-07-documentation-du-relais-et-textes.md), seulement déplacé ici ;
- création du README de l'API Phoenix : [6.6](006-06-documentation-de-l-api-phoenix.md), consolidé ici ;
- toute nouvelle fonctionnalité : les pistes V2.x sont seulement décrites en [9.5](009-05-bilan-et-suites.md) ;
- tout changement du contrat `/v1` ou du code du SDK : aucun.

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [9.1 — Tutoriel d'installation V2](009-01-tutoriel-d-installation-v2.md) | `docs/installation.md` et Parties 1 à 8, `docs/mailpit/` retiré, renvoi vers `v1-final` et `v2-jalon-6`, installation à blanc réussie | [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), [8.7](008-07-documentation-du-relais-et-textes.md), [6.6](006-06-documentation-de-l-api-phoenix.md) |
| [9.2 — README et documentation de référence](009-02-readme-et-documentation-de-reference.md) | README de `api`, `relay`, `postfix`, `contract` finaux ; futur README racine ; ancres publiques vérifiées en CI ; requêtes SQL complétées et figées ; `docs/propositions/` historique | 9.1, [6.6](006-06-documentation-de-l-api-phoenix.md), [8.7](008-07-documentation-du-relais-et-textes.md) |
| [9.4 — Retrait du code V1](009-04-retrait-du-code-v1.md) | `api/` et `relay/` PHP supprimés, `v2/*` à la racine (historique gardé), CI V2 seule, `Relay-Label`, release 2.0.0 déployée, étiquettes `v1-final` et `v2.0.0` | 9.1, 9.2, [6.7](006-07-retrait-d-ovh.md), [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) ; annonce J-7 |
| [9.3 — SDK et utilisateurs](009-03-sdk-et-utilisateurs.md) | `amnesic-mail-sdk` 0.1.1 publié (seule `VERSION` change dans le code compilé), liens du README vérifiés en CI, message de fin de V2 | 9.2, 9.4 (publication et message) |
| [9.5 — Bilan et suites](009-05-bilan-et-suites.md) | `roadmap/v2/bilan.md` : registre final, bilan chiffré, décisions et « à vérifier » soldés, dette, pistes V2.x ; jalons marqués `fait` | 9.4, 9.3 |

**Ordre** : 9.1, puis 9.2, puis 9.4, puis 9.3, puis 9.5.
- Exception : le point 1 de 9.4 (passage du relais à `Relay-Label`, déploiement ordinaire) se fait dès le début du jalon, en même temps que 9.1. Sa fenêtre de 7 jours sans `Mailpit-Label` est ainsi close quand la release 2.0.0 décide du sort de l'alias.
- La documentation passe avant le retrait du code : après 9.4, plus rien ne doit renvoyer à un fichier PHP.
- Les chemins `v2/…` cités par 9.1 et 9.2 sont réécrits mécaniquement en 9.4, sous le contrôle du vérificateur de liens.
- La préparation de 9.3 (textes, script de liens) peut avancer en même temps que 9.4. La publication et le message attendent l'étiquette `v2.0.0`, pour que les liens du README npm visent l'arborescence finale.

## Critères de sortie

- [ ] Installation à blanc ([9.1](009-01-tutoriel-d-installation-v2.md)) faite par une personne qui n'a pas écrit le tutoriel, sur un VPS Debian 13 jetable : Parties 1 à 7 suivies telles quelles, recette de la Partie 7 verte (redémarrage du serveur compris), sauvegarde et restauration de la Partie 8 jouées, durée notée, écarts corrigés.
- [ ] `docs/mailpit/` n'existe plus. `docs/mailpit.md` n'est qu'un renvoi de quelques lignes, si cette option est retenue en 9.1.
- [ ] `git ls-files '*.php' '**/composer.json' '**/composer.lock'` ne renvoie rien. `v2/` n'existe plus. `git grep -n 'v2/' -- . ':!roadmap'` ne renvoie que la liste d'exceptions de [9.4](009-04-retrait-du-code-v1.md).
- [ ] `git grep -niw mailpit -- . ':!roadmap'` ne renvoie que des lignes autorisées : annexes « Pour les habitués de la V1 » des README, section « Ce qui a changé depuis la V1 » et annexe « Résultats de la V1 » du tutoriel, registre, corpus et rapports figés, renvoi `docs/mailpit.md`, document historique, URL du dépôt GitHub `4uruanna/mailpit` (nom gardé, [9.5](009-05-bilan-et-suites.md)).
- [ ] La CI ne contient plus de job PHP ni MySQL. Tous les jobs restants sont verts sur la branche principale, la protection de branche est à jour, et le job `sdk` (Node 22 et 24) est toujours requis.
- [ ] `git log --follow` montre l'historique antérieur au déplacement pour `api/mix.exs`, `relay/mix.exs`, `contract/ecarts.md` et `postfix/main.cf`.
- [ ] Les URL `https://github.com/4uruanna/mailpit/blob/main/api/README.md#jetons-développeurs`, `#motifs--monapp-mailamnesicdev` et `#attendre-un-mail--wait-et-since` mènent à la bonne section : contrôle hors ligne en CI ([9.3](009-03-sdk-et-utilisateurs.md)), plus une ouverture manuelle après 9.4.
- [ ] `npm view amnesic-mail-sdk version` donne `0.1.1`. La description et les mots-clés ne citent ni Mailpit ni PHP. La comparaison du code compilé de 0.1.0 et 0.1.1 ne montre que la valeur de `VERSION`. `sdk-e2e` est vert contre Phoenix avec le dépôt, 0.1.0 et 0.1.1.
- [ ] En production, le relais envoie `Relay-Label`, la page Statut montre `elixir-prod` « Connecté », et la décision sur l'alias `Mailpit-Label` est écrite et appliquée ([9.4](009-04-retrait-du-code-v1.md)).
- [ ] La release 2.0.0 est vérifiée en production comme après [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) : script de rejeu de [8.3](008-03-recette-de-bout-en-bout.md) vert, sonde `swaks` lue par `wait`. Le jeton `contrat` n'existe plus : la suite de contrat complète ([1.4](001-04-suite-de-contrat-executable.md)) est verte en CI sur le commit déployé.
- [ ] Les étiquettes `v1-final` et `v2.0.0` existent, et `v2.0.0` porte les notes de version (R6). Le retrait du code a été annoncé à J-7 (R9). Le journal de bascule (R11) est signé.
- [ ] Le message de fin de V2 (ligne « 9 » de [1.7](001-07-strategie-de-bascule-et-communication.md)) est envoyé aux publics A1 à A4.
- [ ] `roadmap/v2/bilan.md` est publié ([9.5](009-05-bilan-et-suites.md)) : chaque EC du registre a un statut final, D1 à D30 sont validées ou amendées, chaque « à vérifier » des README et de la documentation est soldé ou passé en dette, et les pistes V2.x sont relues avec l'utilisateur.

## Risques et parades

| Risque | Parade |
|---|---|
| Ancres citées par le README npm 0.1.0 cassées par une réécriture ou par le déplacement | Titres repris à l'identique ([6.6](006-06-documentation-de-l-api-phoenix.md)) ; liste d'ancres publiques vérifiée en CI sur `api/README.md` et sur son successeur avant 9.4 ([9.2](009-02-readme-et-documentation-de-reference.md)), puis sur les URL du README du SDK ([9.3](009-03-sdk-et-utilisateurs.md)) |
| Tutoriel qui diverge de la configuration réelle | Extraits marqués par leur fichier source et comparés en CI ; installation à blanc ([9.1](009-01-tutoriel-d-installation-v2.md)) |
| Historique git perdu au déplacement de `v2/*` | Suppression et déplacement en deux commits distincts, fusion sans squash, `git log --follow` vérifié sur la branche ([9.4](009-04-retrait-du-code-v1.md)) |
| Perte de la seule spécification exécutable de la V1 | Contrat écrit et registre dans `contract/`, corpus figé, rapports de parité versionnés ; code PHP lisible à `v1-final` |
| Jobs renommés : protection de branche bloquante, ou contrôles requis qui disparaissent | Liste des contrôles requis mise à jour dans la même fenêtre que la fusion, et relevée avant et après au journal ([9.4](009-04-retrait-du-code-v1.md)) |
| Relais revenu à son image `:previous` après le retrait de l'alias `Mailpit-Label` : libellé perdu sur la page Statut | Alias retiré seulement quand `:previous` envoie aussi `Relay-Label` et après 7 jours sans `Mailpit-Label` reçu ([9.4](009-04-retrait-du-code-v1.md)) |
| Publication npm fautive (code modifié, fichier en trop, version irréversible) | `npm pack --dry-run` comparé à la liste de 0.1.0, code compilé comparé, publication manuelle relue ; une erreur se corrige par une 0.1.2, jamais par un retrait ([9.3](009-03-sdk-et-utilisateurs.md)) |
| Liens externes vers `docs/mailpit/…` cassés | Renvoi `docs/mailpit.md` gardé, et V1 lisible à `v1-final` ([9.1](009-01-tutoriel-d-installation-v2.md)) |
| Tutoriel V1 introuvable : à `v1-final`, les Parties 7 et 8 sont déjà celles de la V2 ([8.7](008-07-documentation-du-relais-et-textes.md)) | Le renvoi `docs/mailpit.md` cite aussi `v2-jalon-6`, où se lit le tutoriel complet de la chaîne Mailpit + relais PHP ([9.1](009-01-tutoriel-d-installation-v2.md)) |
| Liens de la roadmap vers les fichiers V1 tous cassés après 9.4 | Bandeau en tête de `roadmap/v2/roadmap.md`, et liens de `roadmap/` vérifiés contre l'arbre de `v1-final`, `bilan.md` excepté ([9.4](009-04-retrait-du-code-v1.md)) |
| Tutoriel qui place l'API derrière la box, cas écarté par [D4](001-01-decisions-architecture.md) | Partie 1 : la box ne redirige que le 25 (et l'accès SSH) ; l'API est sur un VPS en cas B ([9.1](009-01-tutoriel-d-installation-v2.md)) |
| Secret, jeton ou IP réels recopiés dans la documentation | Recherches `mpt_[0-9a-f]{48}`, IPv4 hors plages d'exemple et jetons du relais, dans le job de documentation |
| Bilan bâclé ou promesses floues | Critères de sortie ci-dessus ; chaque piste a son critère de décision et sa taille ([9.5](009-05-bilan-et-suites.md)) |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D19](001-01-decisions-architecture.md) : V1 supprimée, `v2/*` remonté à la racine ;
- [D18](001-01-decisions-architecture.md) : `Relay-Label` envoyé par le relais à partir de [9.4](009-04-retrait-du-code-v1.md) ;
- [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) : contrat et SDK 0.1.0 inchangés ;
- [D4](001-01-decisions-architecture.md), [D8](001-01-decisions-architecture.md), [D20](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md), [D26](001-01-decisions-architecture.md), [D29](001-01-decisions-architecture.md) et [D30](001-01-decisions-architecture.md) : décrites dans le tutoriel telles qu'elles sont appliquées ;
- règles R6, R9 et R11 de [1.7](001-07-strategie-de-bascule-et-communication.md).

**Prises dans ce jalon** :
- tutoriel dans `docs/installation.md` et `docs/installation/`, Parties renumérotées, renvoi `docs/mailpit.md`, Partie 6 obsolète, annexes Debian 12 supprimées ([9.1](009-01-tutoriel-d-installation-v2.md)) ;
- étiquette `v1-final` posée sur le commit de `v2-jalon-8`, avant la branche de retrait ; les renvois de [9.1](009-01-tutoriel-d-installation-v2.md) la citent déjà ([9.4](009-04-retrait-du-code-v1.md)) ;
- README racine tiré de `v2/README.md`, ancres publiques listées et vérifiées, sorties des requêtes SQL figées avant la disparition de MySQL ([9.2](009-02-readme-et-documentation-de-reference.md)) ;
- retrait en deux commits, workflow unique, outils liés à PHP ou à Mailpit retirés (`contract-v1`, `parite`, `reprise`, `import-mailpit`, capture du corpus), versions 2.0.0 ([9.4](009-04-retrait-du-code-v1.md)) ;
- 0.1.1 : seule la constante `VERSION` change dans le code, 0.1.0 n'est pas dépréciée ([9.3](009-03-sdk-et-utilisateurs.md)).

**Encore ouvertes** :
- option d'accès SSH au serveur derrière la box (VPN, port redirigé ou réseau local), si le cas B de [D4](001-01-decisions-architecture.md) est retenu ([9.1](009-01-tutoriel-d-installation-v2.md)) ;
- retrait ou maintien de l'alias `Mailpit-Label` dans Phoenix : retrait recommandé, sous conditions ([9.4](009-04-retrait-du-code-v1.md)) ;
- noms des jobs CI après la fusion des workflows ([9.4](009-04-retrait-du-code-v1.md)) ;
- renommage du dépôt GitHub `mailpit` : déconseillé pendant la V2 ; les redirections de GitHub sont à vérifier, et la décision est renvoyée à [9.5](009-05-bilan-et-suites.md) ;
- pistes V2.x retenues pour une suite : décision de l'utilisateur en [9.5](009-05-bilan-et-suites.md).
