# Jalon 5 — Dashboard Phoenix

> **Statut** : à faire · **Dépend de** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md), et du [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) les étapes [4.5](004-05-ping-de-sante.md), [4.6](004-06-jetons-et-portee.md) et [4.8](004-08-routes-developpeurs.md) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, l'application Phoenix de `v2/api` sert tout le Dashboard sous `base_path + /v1/app` en préproduction, **à parité de la V1**. Il garde les URL, champs de formulaire, codes HTTP, textes, en-têtes et règles de droits de la V1, sauf les écarts inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md). Il est rendu côté serveur sans LiveView ([D13](001-01-decisions-architecture.md)), avec des sessions côté serveur ([D22](001-01-decisions-architecture.md)), et il fonctionne sans JavaScript. Aucune refonte de l'interface : la revue de l'interface et du parcours est le [Jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md), qui part de la liste des points repérés pendant ce portage. Vérification : chaque test V1 du Dashboard a son équivalent ExUnit vert, et la recette par rôle de la préproduction passe sur un mail reçu par la chaîne de préproduction ([D28](001-01-decisions-architecture.md)).

## Contexte

Après le [Jalon 4](004-api-phoenix-routes.md), l'API Phoenix de préproduction (`api-preprod.mondomaine.fr`, sur la machine) reçoit les mails de la chaîne V1 de préproduction : Mailpit de préproduction alimenté par injection locale, puis relais PHP de préproduction ([2.6](002-06-preproduction-sur-la-machine.md), démarré en [3.9](003-09-release-proxy-tls-et-preproduction.md)). Elle sert déjà les routes développeurs. Sous `/v1/app`, elle ne rend encore que la page d'erreur minimale de [3.1](003-01-projet-configuration-et-journal.md). La production reste en V1 : API PHP sur OVH Perso, Mailpit et relais PHP sur la machine.

Le Dashboard est la seule interface des comptes, organisations, équipes, listes et jetons `mpt_`. Il part en production avec l'API au [Jalon 6](006-bascule-de-l-api.md), alors que Mailpit et le relais PHP reçoivent les mails jusqu'au [Jalon 9](009-bascule-de-la-reception.md) ([D1](001-01-decisions-architecture.md)). Ses textes doivent donc être vrais avec et sans Mailpit ([D18](001-01-decisions-architecture.md)). Ils sont relus et figés en [9.6](009-06-documentation-de-la-reception.md). Les sessions V1, en fichiers PHP, ne sont pas reprises : chacun se reconnecte à la bascule ([1.7](001-07-strategie-de-bascule-et-communication.md)).

Le portage reproduit l'interface V1 telle quelle : `dashboard.css` et `dashboard.js` ne changent pas, les gabarits sont repris balise pour balise. Ce qui gêne l'usage (parcours long, texte obscur, défaut d'accessibilité) est noté dans la liste de [5.1](005-01-gabarit-design-system-et-securite.md), pas corrigé. Le jalon 11 l'audite et le traite après la bascule de la réception, mesures à l'appui.

Le portage est le plus délicat là où les comportements par défaut de Phoenix diffèrent de la V1 : flash consommé par toute réponse, redirections en `302`, session en cookie signé lisible, CSRF en `403`, en-têtes de sécurité partiels, script de thème en ligne du générateur. Chacun est neutralisé par une étape, avec un test qui échoue s'il revient.

## Périmètre

**Inclus** :
- gabarit, design system V1 repris tel quel, en-têtes de sécurité, assets versionnés, pages d'erreur HTML ;
- sessions côté serveur, CSRF, flash, requêtes automatiques `?auto=1` ;
- modèle de droits et périmètre des mails, partagé avec les jetons de [4.6](004-06-jetons-et-portee.md) ;
- connexion, anti-force brute, inscription, politique de mots de passe, « Mon compte » ;
- toutes les pages V1 : Accueil, Mails, mail, organisations, équipes, listes, jetons, utilisateurs, Statut, Documentation ;
- pièces jointes lues dans PostgreSQL pour le téléchargement et les images intégrées ([3.5](003-05-pieces-jointes-en-postgresql.md)) ;
- textes neutres sans « Mailpit » ;
- portage des tests V1 du Dashboard et test de parcours de toutes les pages ;
- liste des points d'interface repérés pendant le portage, remise à [11.1](011-01-audit-des-parcours.md).

**Exclu**, et où c'est traité :
- toute refonte de l'interface ou du parcours : [Jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md) ;
- création du premier super administrateur (installation neuve seulement : la production reprend les comptes V1 en [6.2](006-02-reprise-des-donnees.md)), `unban`, `unblock` : commandes de release de [3.7](003-07-commandes-de-release.md) ;
- purge des sessions expirées et des tentatives de connexion : [3.6](003-06-retention-et-maintenance.md) ;
- reprise des comptes et des hachés V1, sessions non reprises : [6.2](006-02-reprise-des-donnees.md) ;
- mode lecture seule du Dashboard pendant l'observation de la bascule : étudié et écarté en [6.3](006-03-procedure-de-retour-arriere.md) ;
- README de `v2/api` (exploitation, dépannage) : [6.6](006-06-documentation-de-l-api-phoenix.md) ;
- acceptation SMTP des domaines saisis dans le Dashboard : vue de [4.10](004-10-vue-des-domaines-acceptes.md), lue par Postfix en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) ;
- relecture et gel des textes et de la documentation intégrée à la bascule de la réception : [9.6](009-06-documentation-de-la-reception.md) ;
- supervision de la file de Postfix, dont la page Statut affiche seulement les champs : [7.9](007-09-ping-de-sante.md) et [8.8](008-08-supervision-de-la-file.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [5.1 — Gabarit, design system et sécurité](005-01-gabarit-design-system-et-securite.md) | Layout HEEx, assets V1 versionnés, en-têtes V1, pages d'erreur HTML, `405` + `Allow`, test de parcours sans script ni style en ligne, outil de comparaison des pages avec la V1, liste des points d'interface pour 11.1 | 3.1, 3.2 |
| [5.2 — Sessions, CSRF et flash](005-02-sessions-csrf-et-flash.md) | Sessions `dashboard_sessions`, revalidation, 12 h d'inactivité, CSRF → flash + `303`, `?auto=1`, flash à usage unique, page `/v1/app` minimale et déconnexion | 5.1, 3.4, 3.6 |
| [5.3 — Droits et périmètre](005-03-droits-et-perimetre.md) | `Amnesic.Access`, résolveur du périmètre, `require_user`/`require_admin`, `404` contre `403`, navigation | 5.2, 3.3, 3.4, 4.6, 4.8 |
| [5.4 — Connexion, inscription et mots de passe](005-04-connexion-inscription-et-mots-de-passe.md) | Connexion, anti-force brute V1, inscription, politique, mot de passe provisoire, « Mon compte », D17 | 5.2, 3.3, 3.7, E5 de 1.2 |
| [5.5 — Accueil et mails](005-05-accueil-et-mails.md) | Accueil, listes de mails filtrées et actualisées, page d'un mail, HTML isolé, pièces lues dans PostgreSQL, suppression, tests dans un navigateur en CI | 5.3, 5.4, 3.5, 4.8 |
| [5.6 — Organisations, domaines et membres](005-06-organisations-domaines-et-membres.md) | Pages d'organisation, domaines (20 au plus), membres et rôles, suppression, textes neutres des aides et des confirmations de retrait | 5.3, 5.5, 3.3, 3.4, 4.6 |
| [5.7 — Équipes, listes et abonnements](005-07-equipes-listes-et-abonnements.md) | Équipes et préfixes, listes et adresses, abonnements, verrous sur la ligne parente | 5.6, 5.5, 3.3, 4.6, 4.8 |
| [5.8 — Jetons de liste](005-08-jetons-de-liste.md) | Création affichée une fois, suppression, « le jeton suit son créateur » | 5.7, 5.2, 4.6, 4.8, 3.2 |
| [5.9 — Page Statut](005-09-page-statut.md) | Page Statut par relais (EC-27) | 5.4, 5.3, 5.2, 4.5, 3.6 |
| [5.10 — Documentation intégrée](005-10-documentation-integree.md) | Sommaire et 7 chapitres, exemples `curl` de l'instance, textes neutres | 5.1, 5.3, 4.7, 4.9, 3.2 |
| [5.11 — Utilisateurs et bannissements](005-11-utilisateurs-et-bannissements.md) | Inscriptions à valider, comptes, rôles, mot de passe provisoire, « Lever le bannissement » | 5.4, 5.3, 5.2, 3.7 |

Après 5.3, les étapes 5.4 et 5.5 peuvent avancer en parallèle si les tests de 5.5 ouvrent leurs sessions sans le formulaire de connexion. 5.9, 5.10 et 5.11 sont indépendantes de 5.6 à 5.8, sauf le test transversal `testATokenFollowsItsCreator` et deux tests de `TokenRepositoryTest`, verts une fois 5.6 à 5.8 et 5.11 livrées ([5.8](005-08-jetons-de-liste.md)). Les étapes [4.7](004-07-limite-de-requetes.md) et [4.9](004-09-attente-wait-et-since.md) ne servent qu'à 5.10, pour ses exemples : elles ne bloquent pas le reste du jalon. 5.9 se fait dès que 5.3, 5.4 et [4.5](004-05-ping-de-sante.md) sont livrées, sans attendre 5.5 à 5.8. Elle est attendue par la clôture du [Jalon 7](007-relais-elixir.md) (critère de [7.11](007-11-installation-et-mise-en-service.md) en préproduction) et par le jalon 9, où les deux relais pingent la même API pendant la recette de [9.1](009-01-recette-de-bout-en-bout.md) et la vidange de [9.4](009-04-observation-et-vidange.md).

Les étapes 5.1 à 5.3 arrivent avant les pages. Leurs tests visitent la page `/v1/app` minimale de [5.2](005-02-sessions-csrf-et-flash.md), ouvrent leurs sessions par `open_session/1` et passent par des routes de test. Un test porté qui demande une page à venir est marqué « vert à partir de 5.x » dans son étape. Trois contrôles qui portent sur toutes les pages sont dans les critères de sortie ci-dessous : la recette visuelle, l'onglet expiré et les routes `POST` appelées sans droit.

## Critères de sortie

- [ ] La CI de `v2/api` est verte. Chaque test V1 du Dashboard a un équivalent ExUnit nommé : `DashboardTest` (25), `NavigationTest` (13), `MembersTest` (10), `OrganizationsTest` (12), `LoginThrottleTest` (17), `ScopeResolverTest` (7), les tests d'intégration des dépôts lus par le Dashboard (`OrganizationRepositoryTest` (8), `TeamRepositoryTest` (10), `UserRepositoryTest` (9), la partie `lastBefore` de `HealthRepositoryTest` et les six tests de `TokenRepositoryTest` attribués à 5.6 et 5.8 par la table de [4.6](004-06-jetons-et-portee.md)), ainsi que les tests unitaires de `tests/Unit/Dashboard` et `tests/Unit/Auth`. Un test supprimé l'est avec sa raison.
- [ ] Le test de parcours de [5.1](005-01-gabarit-design-system-et-securite.md) est vert sur toutes les routes `GET` du Dashboard et sous cinq profils : invité, super administrateur, administrateur d'organisation, manager d'équipe, membre d'équipe. Aucun script ni style en ligne, et les en-têtes V1 sont exacts.
- [ ] Aucune page ni action des étapes 5.5 à 5.11 ne fait de contrôle de droit hors de `Amnesic.Access` et `AmnesicWeb.Dashboard.Load` ([5.3](005-03-droits-et-perimetre.md)). Vérification par relecture et par un test qui appelle chaque route `POST` avec un compte sans droit.
- [ ] Le job `dashboard-a11y` de [5.5](005-05-accueil-et-mails.md) est vert : aucune erreur CSP dans la console, scénarios de `dashboard.js` joués dans un navigateur, bouton Copier compris.
- [ ] Recette manuelle de toutes les pages dans Firefox et Chromium, thèmes clair et sombre, largeurs 1240, 960, 760 et 560 px : aucune violation CSP dans la console, rendu identique à celui de la V1. Les différences que montre l'outil de comparaison de [5.1](005-01-gabarit-design-system-et-securite.md) sont toutes couvertes par le registre de [1.3](001-03-specification-du-contrat-v1.md).
- [ ] Le mot « Mailpit » n'apparaît ni dans les gabarits HEEx ni dans le HTML rendu par le test de parcours.
- [ ] En préproduction, avec un navigateur dont le JavaScript est coupé, le parcours complet passe : connexion d'un compte créé par `amnesic-api create-admin`, changement du mot de passe provisoire, création d'une organisation, d'une équipe, d'une liste et d'un jeton, lecture puis suppression d'un mail, téléchargement d'une pièce, déconnexion.
- [ ] Après « Déconnexion », une copie du cookie de session rejouée par `curl` reçoit `303` vers `/v1/app/signin`.
- [ ] En préproduction, un onglet laissé ouvert sur une liste de mails pendant `API_SESSION_LIFETIME` + 1 min, réglé à 120 s, revient à la page de connexion avec « Session expirée : reconnectez-vous. » ([5.2](005-02-sessions-csrf-et-flash.md)).
- [ ] Un mail injecté dans la chaîne de préproduction ([2.6](002-06-preproduction-sur-la-machine.md)) pour une adresse de `preprod.test.mondomaine.fr` est visible pour le super administrateur, l'administrateur de l'organisation, le manager dont le préfixe le couvre et le membre abonné à sa liste. Il donne `404` à un compte sans droit. Sa pièce téléchargée a le SHA-256 de l'original.
- [ ] L'anti-force brute se comporte comme la V1 en préproduction : `429` + `Retry-After` au 6e échec, `403` de bannissement au 31e depuis l'adresse, levé par `amnesic-api unban` ([3.7](003-07-commandes-de-release.md)).
- [ ] La page Statut montre le relais PHP de préproduction sous son libellé, « Connecté » ([5.9](005-09-page-statut.md)).
- [ ] Avec 4096 mails et 1000 adresses destinataires en base, `GET /v1/app`, `GET /v1/app/messages` et une page de mail répondent en moins de 500 ms au 95e centile en préproduction. Ce seuil est proposé et sera confirmé en [5.5](005-05-accueil-et-mails.md).
- [ ] La liste des points d'interface repérés pendant le portage est remise à [11.1](011-01-audit-des-parcours.md), sans qu'aucun n'ait été corrigé ici.
- [ ] Les écarts du jalon sont au registre de [1.3](001-03-specification-du-contrat-v1.md). Ce sont : EC-05 (`café` ≠ `cafe`, aussi dans les filtres et les listes), EC-13 (réveil de `wait` décrit en [5.10](005-10-documentation-integree.md)), EC-19 (texte SIGNIN-NOADMIN, [5.4](005-04-connexion-inscription-et-mots-de-passe.md)), EC-24 (cookie `amnesic_session`, sessions V1 non reprises, champ `_csrf_token` et jeton masqué, [5.2](005-02-sessions-csrf-et-flash.md)), EC-25 (noms sous collation ICU `ci_ai`, 3.4, 5.3, 5.4, 5.6, 5.7), EC-26 (textes neutres, confirmations de retrait, bouton « Lever le bannissement », bannière `API_DASHBOARD_BANNER`, 5.1, 5.4 à 5.11), EC-27 (Statut par relais, ids SVG suffixés, [5.9](005-09-page-statut.md)), EC-28 (limites vérifiées sous verrou, 5.6 à 5.8), EC-29 (ordre nom puis préfixe, précision de `last_seen_at`, version des assets en SHA-256, `5xx` en gabarit invité, nom de jeton nettoyé ; 5.1, 5.2, 5.7, 5.8). Toute autre différence prend le numéro libre suivant (EC-38 et au-delà).

## Risques et parades

| Risque | Parade |
|---|---|
| `fetch_flash` consomme le flash à chaque réponse : l'actualisation `?auto=1` toutes les 5 s fait perdre le message | Flash maison, jamais pris par une requête automatique ; `fetch_flash`/`put_flash` interdits par un test ([5.2](005-02-sessions-csrf-et-flash.md)) |
| `redirect/2` répond `302` au lieu de `303` | Aide `AmnesicWeb.Redirect.see_other/2` ; test qui refuse tout `302` sous `/v1/app` ([5.2](005-02-sessions-csrf-et-flash.md)) |
| Session en cookie signé : lisible, valable après déconnexion, `SameSite=Lax` | [D22](001-01-decisions-architecture.md) : identité en base, cookie chiffré et `Strict` ([5.2](005-02-sessions-csrf-et-flash.md)) |
| Script ou style en ligne réintroduit (générateur, `<.link method="post">`, attribut `style=`) | Test de parcours de toutes les pages et recherche en CI ([5.1](005-01-gabarit-design-system-et-securite.md), [1.6](001-06-socle-elixir-et-ci.md)) |
| Le portage glisse vers une refonte : textes ou parcours « améliorés » au passage, parité perdue | Gabarits repris balise pour balise, textes comparés mot pour mot par les tests, pages entières comparées à la V1 à la fin de chaque étape par l'outil de [5.1](005-01-gabarit-design-system-et-securite.md) ; toute idée va dans la liste de [5.1](005-01-gabarit-design-system-et-securite.md) pour le jalon 11 |
| Rôles mis en cache : une rétrogradation ne prend pas effet | Rôles relus à chaque requête, test « rétrogradation immédiate » ([5.3](005-03-droits-et-perimetre.md)) |
| Périmètre du Dashboard et périmètre des jetons divergent | Un seul module de périmètre, partagé avec [4.6](004-06-jetons-et-portee.md), et des tests communs ([5.3](005-03-droits-et-perimetre.md)) |
| Hachés `$2y$` refusés : plus personne ne se connecte après la reprise | [D17](001-01-decisions-architecture.md), essai E5 de [1.2](001-02-essais-de-faisabilite.md), haché `$2y$` produit par PHP en test ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) |
| Courses de l'anti-force brute plus probables sous la BEAM | Tentative écrite avant la vérification, hors transaction ; test concurrent sur base réelle ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) |
| Collation `C` : `alice` et `alicé` comptés à part, la limite par identifiant est contournée | Clé de comptage = identifiant du compte trouvé ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) |
| Textes faux entre les jalons 6 et 9 (« reste dans Mailpit », « supprimé définitivement ») | Textes neutres listés par étape, relus et figés en [9.6](009-06-documentation-de-la-reception.md) |
| Aide sur les domaines fausse d'un côté de la bascule de la réception : acceptation à la main par Mailpit avant, lecture en base par Postfix après | Aides vraies jusqu'au jalon 9, changées par [9.6](009-06-documentation-de-la-reception.md) ; confirmations de retrait vraies des deux côtés ([5.6](005-06-organisations-domaines-et-membres.md)) |
| Téléchargements simultanés de pièces lues entières en mémoire | Lecture par `Amnesic.PartStore`, par blocs si E3 l'exige ([3.5](003-05-pieces-jointes-en-postgresql.md), [5.5](005-05-accueil-et-mails.md)) |
| Listes de mails lentes (comptages par adresse, tri ICU) | Requêtes mesurées sur 4096 mails, plans `EXPLAIN` relus ([5.5](005-05-accueil-et-mails.md)) |
| Étapes 5.4 et 5.5 trop grosses pour une seule revue | Chacune se livre en deux demandes de fusion, découpe indiquée dans l'étape |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D6](001-01-decisions-architecture.md) : unicité `ci_ai` des noms, adresses comparées exactement ;
- [D13](001-01-decisions-architecture.md) : rendu serveur, CSP stricte, assets V1 ;
- [D17](001-01-decisions-architecture.md) : hachés `$2y$` → `$2b$`, réhachage à la connexion ;
- [D18](001-01-decisions-architecture.md) : textes neutres, `mpt_` et `/v1` gardés ;
- [D20](001-01-decisions-architecture.md) : les domaines saisis ici sont lus par Postfix à partir du jalon 9 ;
- [D22](001-01-decisions-architecture.md) : sessions côté serveur ;
- [D24](001-01-decisions-architecture.md) : un seul nœud, pièces jointes en PostgreSQL ;
- [D25](001-01-decisions-architecture.md) : `405` sur le Dashboard comme en V1 ;
- [D28](001-01-decisions-architecture.md) : recette sur la chaîne de préproduction.

**Prises dans ce jalon** :
- portage à parité, sans refonte ; points d'interface notés pour le jalon 11 ([5.1](005-01-gabarit-design-system-et-securite.md)) ;
- assets servis par un contrôleur dédié, version = empreinte SHA-256 ; bannière facultative `API_DASHBOARD_BANNER` ([5.1](005-01-gabarit-design-system-et-securite.md)) ;
- cookie `amnesic_session` chiffré, ligne `dashboard_sessions` pour l'identité, champ `_csrf_token`, secret à usage unique dans `dashboard_sessions.one_time` ([5.2](005-02-sessions-csrf-et-flash.md)) ;
- un seul module de périmètre pour les comptes et les jetons ([5.3](005-03-droits-et-perimetre.md)) ;
- page Statut regroupée par `coalesce(label, source_ip)`, noms d'unités des relais tirés du suffixe de `API_UNIT_NAME` ([5.9](005-09-page-statut.md)) ;
- clé de l'anti-force brute et nouveaux textes de connexion ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) ;
- actualisation par `fetch` toutes les 5 s gardée, sans PubSub ni LiveView ([5.5](005-05-accueil-et-mails.md)) ;
- une seule confirmation de retrait, vraie avant et après le jalon 9, qui prévient d'un refus possible en `550` ([5.6](005-06-organisations-domaines-et-membres.md)) ; aides sur les domaines et limite de 50 Mo de la Documentation changées au jalon 9 par [9.6](009-06-documentation-de-la-reception.md), dans une fusion ordinaire.

**Encore ouvertes** :
- bibliothèque d'analyse HTML du test de parcours ([5.1](005-01-gabarit-design-system-et-securite.md)) ;
- `Bcrypt.no_user_verify/1` ou haché factice V1 pour le temps constant ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) ;
- seuil de performance des listes de mails ([5.5](005-05-accueil-et-mails.md)) ;
- lecture des pièces entière ou par blocs, selon la mesure d'E3 ([3.5](003-05-pieces-jointes-en-postgresql.md), [5.5](005-05-accueil-et-mails.md)) ;
- comparaison des noms : si [1.2](001-02-essais-de-faisabilite.md) retient la colonne `name_key` plutôt que la collation `ci_ai` ([D6](001-01-decisions-architecture.md)), les égalités de noms de 5.4, 5.6 et 5.7 passent par `Amnesic.Text.name_key/1`.
