# Étape 11.1 — Audit des parcours

> **Jalon** : [Jalon 11 — Revue de l'interface et du parcours utilisateur](011-revue-de-l-interface-et-du-parcours-utilisateur.md) · **Dépend de** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) clos, liste des points d'interface de [5.1 — Gabarit, design system et sécurité](005-01-gabarit-design-system-et-securite.md) · **Taille** : L

## Objectif

Un rapport d'audit décrit les quatre parcours clés du Dashboard tels qu'ils fonctionnent en production, en seize tâches. Pour chaque tâche, il donne les mesures de référence : réussite, écrans, actions, temps. Il classe chaque constat (évaluation heuristique, accessibilité, observation, liste de [5.1](005-01-gabarit-design-system-et-securite.md), retours des utilisateurs, comptages) avec une gravité et une mesure proposée. Il dresse la grille WCAG 2.2 AA des pages de ces parcours. Le protocole est écrit pour être rejoué tel quel en [11.3](011-03-verification-et-mise-en-production.md). Rien n'est corrigé ici, et rien de nouveau n'est collecté sur les utilisateurs.

## Existant V1

- **Le Dashboard V1** ([api/README.md, Dashboard](../../../api/README.md#dashboard)) : pages PHP rendues côté serveur ([`layout.php`](../../../api/templates/layout.php) et un gabarit par page), un seul script [`dashboard.js`](../../../api/templates/assets/dashboard.js) qui ne fait qu'améliorer (thème, tiroir, copie, confirmations, sélection, recherche d'adresses, actualisation toutes les 5 s : JS-THEME à JS-PAGESHOW de l'inventaire 03), une feuille [`dashboard.css`](../../../api/templates/assets/dashboard.css), la police Inter servie par l'API. La CSP de [`SecurityHeaders.php`](../../../api/src/Dashboard/SecurityHeaders.php) (`default-src 'none'`, `connect-src 'self'`) interdit tout outil tiers : la V1 n'a jamais eu de mesure d'audience. Le [jalon 5](005-dashboard-phoenix.md) porte ce HTML, ce CSS et ce JS à l'identique ; c'est eux que l'audit évalue.
- **Accessibilité déjà présente** : `<html lang="fr">`, lien « Aller au contenu », `aria-label` sur les menus, `aria-current="page"` sur l'entrée active et dans le fil d'Ariane, flash `role="status"`, styles `:focus-visible`, règle `prefers-reduced-motion`, graphique SVG de la page Statut décrit en texte ([Page Statut](../../../api/README.md#page-statut)), HTML des mails dans une `iframe` isolée. Aucun audit n'a été fait. En V1, aucun test ne tourne dans un navigateur : les comportements de `dashboard.js` ne sont couverts que par la présence des attributs `data-*` (inventaire 03, tests existants). En V2, le job `dashboard-a11y` de [5.5](005-05-accueil-et-mails.md) en joue quelques-uns.
- **Mise en route en quatre rôles** ([Organisations, équipes et listes](../../../api/README.md#organisations-équipes-et-listes), « Mise en place, dans l'ordre ») : le super administrateur crée l'organisation et son premier domaine, puis lui donne un administrateur ; l'administrateur ajoute les comptes par leur identifiant exact, crée les équipes et leur préfixe définitif, nomme les managers ; le manager crée les listes et leurs adresses ; le membre s'abonne et crée un jeton. Faits V1 qui pèsent sur ce parcours :
  - une inscription attend la validation d'un super administrateur ; la connexion répond `403` « Votre inscription n'a pas encore été validée par un administrateur » ([Administrateurs et membres](../../../api/README.md#administrateurs-et-membres)), et personne n'est prévenu, puisque le serveur n'envoie aucun mail ([D8](001-01-decisions-architecture.md)) ;
  - un compte ajouté à une organisation doit déjà exister et être validé : « Aucun compte actif « x » : la personne doit d'abord créer son compte, et un super administrateur le valider. » ;
  - un compte hors de toute organisation voit « Vous n'êtes dans aucune organisation. », avec son identifiant à transmettre ;
  - le jeton `mpt_` n'est affiché qu'une fois ; le préfixe d'une équipe ne change jamais.
- **Ce que la V2 en production a déjà changé** : le bannissement se lève par le bouton « Lever le bannissement » ([5.11](005-11-utilisateurs-et-bannissements.md)), et la page Statut montre un bloc par relais ([5.9](005-09-page-statut.md), EC-26, EC-27) ; depuis le jalon 9, un domaine déclaré dans le Dashboard est accepté par Postfix dès la connexion SMTP suivante ([D20](001-01-decisions-architecture.md), EC-21).
- **Journaux de la machine** : journal d'accès de nginx `/var/log/nginx/amnesic-api.access.log`, au format `amnesic` de [3.9](003-09-release-proxy-tls-et-preproduction.md) (client, méthode, statut, `$request_time`, statut de Phoenix, chemin sans chaîne de requête) ; journal de l'API dans journald ([3.1](003-01-projet-configuration-et-journal.md)), avec les préfixes V1 `[signin]`, `[signup]`, `[account]`, `[users]`, `[organizations]`, `[delete]`, `[dashboard]`.
- **Outils V2 réutilisés** : liste des points d'interface de [5.1](005-01-gabarit-design-system-et-securite.md) (`docs/points-d-interface.md` du projet de l'API, nom proposé), test de parcours `AmnesicWeb.DashboardCrawlTest` et sa table des routes `GET` (5.1), aide `DashboardBrowser` ([5.2](005-02-sessions-csrf-et-flash.md)), job `dashboard-a11y` (Playwright) et semis de 4096 mails de [5.5](005-05-accueil-et-mails.md), préproduction de la machine ([D28](001-01-decisions-architecture.md)). Les retours sur l'interface reçus par le canal de signalement de [1.7](001-07-strategie-de-bascule-et-communication.md) depuis le jalon 6 sont remis par [10.5](010-05-bilan-et-suites.md), sans nom ni adresse ; si l'audit commence avant, il les relève lui-même, de la même façon.

## Travail à réaliser

1. **Cadre.** La version auditée est la release de l'API en production au moment de l'audit, notée dans le rapport avec son commit, et déployée telle quelle sur `api-preprod.mondomaine.fr`. Le projet de l'API est dans `v2/api` jusqu'à 10.4, dans `api/` ensuite ; le rapport et ses outils le suivent.
2. **Jeu de données `audit`** (SQL joué par `psql` sur `amnesic_preprod`, comme en [5.5](005-05-accueil-et-mails.md)), rejoué avant chaque séance sur une base remise à zéro (jetons des relais de préproduction gardés) : une organisation « Acme » de domaine `acme.preprod.test.mondomaine.fr`, deux équipes, trois listes ; 200 mails semés par SQL, dont des mails HTML avec pièces ; un compte par rôle ; une inscription en attente ; une adresse bannie (adresse de documentation de la RFC 5737) ; des pings semés pour deux relais, l'un connecté, l'autre déconnecté avec une coupure. Aucune donnée de production n'entre en préproduction pour l'audit (R1 de [1.7](001-07-strategie-de-bascule-et-communication.md)).
3. **Parcours et tâches.** Chaque tâche a un rôle, un point de départ et un critère de réussite observable :

   | Tâche | Rôle | Réussie quand |
   |---|---|---|
   | P1.1 Créer son compte | invité | l'inscription est enregistrée, en attente |
   | P1.2 Valider l'inscription | super administrateur | le compte peut se connecter |
   | P1.3 Créer l'organisation et son domaine, lui donner un administrateur | super administrateur | l'administrateur voit l'organisation |
   | P1.4 Ajouter à l'organisation le nouveau compte et un compte préparé, créer une équipe et son préfixe, nommer le compte préparé manager | administrateur d'organisation | le manager voit l'équipe |
   | P1.5 Ajouter le nouveau compte à l'équipe, créer une liste, y mettre une adresse et un motif | manager d'équipe | le nouveau compte voit la liste et ses deux entrées |
   | P1.6 S'abonner à la liste et créer un jeton | membre d'équipe (le nouveau compte) | le jeton `mpt_` est copié |
   | P1.7 Lire le premier mail par le SDK | membre d'équipe (développeur) | le script de `checkpoint()` puis `waitForMessage()` affiche le sujet du mail envoyé par `swaks` |
   | P2.1 Retrouver le dernier mail d'une adresse donnée | membre d'équipe | le mail est ouvert |
   | P2.2 Lire sa version texte et télécharger sa pièce jointe | membre d'équipe | le fichier est enregistré |
   | P2.3 Supprimer deux mails d'une liste filtrée et revenir à cette liste | manager d'équipe | la liste filtrée s'affiche, sans les deux mails |
   | P3.1 Ajouter un compte existant à l'organisation, puis à une équipe | administrateur d'organisation | le compte voit l'équipe |
   | P3.2 Nommer un manager, puis le rétrograder | administrateur d'organisation | le rôle affiché est « membre » |
   | P3.3 Retirer un membre de l'organisation et dire ce que deviennent ses jetons | administrateur d'organisation | retrait fait, réponse juste (jetons supprimés pour les listes qu'il ne voit plus) |
   | P4.1 Réinitialiser le mot de passe d'un compte et transmettre le provisoire | super administrateur | le compte se connecte et change son mot de passe |
   | P4.2 Lever le bannissement d'une adresse | super administrateur | l'adresse n'est plus bannie |
   | P4.3 Dire, depuis la page Statut, si la réception va bien et depuis quand un relais est déconnecté | super administrateur | réponse juste |

   P1.3 donne à la nouvelle organisation le domaine `preprod.test.mondomaine.fr`, laissé libre par le jeu de données. P1.7 utilise la dernière version publiée du SDK (Node 22), `baseUrl` à `https://api-preprod.mondomaine.fr`, et un mail envoyé par `swaks` à une adresse de la liste de P1.5, à travers la chaîne de préproduction ([8.6](008-06-chaine-de-preproduction.md)). C'est 0.1.0 tant que [10.3](010-03-sdk-et-utilisateurs.md) n'a pas publié 0.1.1 ; les deux ont le même code (seuls `VERSION` et le README changent), donc les mesures restent comparables. La version est notée au rapport, et 11.3 note la sienne.
4. **Mesures**, définies dans le rapport et reprises en 11.3 :
   - **réussite** : « sans aide », « avec aide » (l'observateur a dû intervenir) ou « échec » (abandon, résultat faux) ;
   - **écrans** : pages chargées par une requête `GET` de premier plan ; les relectures `?auto=1` ne comptent pas ;
   - **actions** : lien ou bouton cliqué, champ rempli, case cochée, choix dans une liste, formulaire envoyé ;
   - **temps** : du premier écran de la tâche au critère de réussite, chronométré par l'observateur ; médiane et maximum ;
   - **performance** : 95e centile de `$request_time` par motif de page sous `/v1/app`, tiré des comptages du point 8, à côté de la mesure de [5.5](005-05-accueil-et-mails.md).
5. **Chemin de référence.** Test ExUnit `AmnesicWeb.ParcoursReferenceTest` (nom proposé, étiquette `:parcours`), sur l'aide `DashboardBrowser` : il joue P1.1 à P1.6 et P2 à P4 par le chemin le plus court connu, par HTTP seul, donc sans JavaScript. Il affirme pour chaque tâche le nombre d'écrans, d'actions et d'envois de formulaire : ces nombres sont la référence déterministe du rapport. P1.7 reste couvert par le test `sdk-e2e` de la suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)).
6. **Évaluation heuristique**, selon les dix heuristiques de Nielsen. L'exploitant parcourt les seize tâches deux fois, à au moins 7 jours d'écart et sans relire ses premiers constats, puis réunit les deux listes ([R12](001-07-strategie-de-bascule-et-communication.md)). Les textes (flashs, états vides, aides, confirmations) sont relus contre le vocabulaire du projet (« super administrateur », « jeton de liste », « page Statut »…). Largeurs 1240, 960, 760, 560 et 320 px, thèmes clair et sombre.
7. **Audit d'accessibilité**, référentiel WCAG 2.2 niveau AA (correspondance avec le RGAA, fondé sur WCAG 2.1, à vérifier) :
   - **automatique** : `axe-core` lancé par Playwright (`@axe-core/playwright`, à vérifier), ajouté au job CI `dashboard-a11y` de [5.5](005-05-accueil-et-mails.md), sur les pages de la table du test de parcours de [5.1](005-01-gabarit-design-system-et-securite.md), sous les cinq profils et dans les deux thèmes. L'outil tourne en CI, contre une instance de test : il n'entre jamais dans les pages servies. Ce contrôle est non bloquant dans cette étape ; les scénarios du jalon 5 restent bloquants ;
   - **manuel**, sur les pages des quatre parcours : clavier seul (ordre du focus, aucun piège, focus visible et non masqué, 2.4.7 et 2.4.11) ; lecteur d'écran (NVDA avec Firefox, et un second couple à choisir) ; zoom à 200 % et affichage à 320 px de large (1.4.4, 1.4.10) ; contrastes du texte (4,5:1) et des composants (3:1) dans les deux thèmes, teinte d'accent comprise (1.4.3, 1.4.11) ; taille des cibles (2.5.8, 24 px CSS) ; erreurs de formulaire liées à leur champ (3.3.1, 3.3.3) ; flash annoncé (4.1.3) ; collage et gestionnaire de mots de passe acceptés à la connexion (3.3.8) ; titre de l'`iframe` du mail et texte du graphique de la page Statut ;
   - **grille** : pour chaque page et chaque critère, « conforme », « non conforme » ou « non applicable », avec la preuve.
8. **Comptages agrégés.** Un script versionné avec le rapport (`comptages-dashboard.sh`, nom proposé) lit le journal d'accès de nginx et le journal de l'API de production, sur la durée gardée par leur rotation (à vérifier). Il ne sort que des totaux : requêtes par méthode, motif de route (identifiants remplacés par `{id}`) et statut ; `404` et `403` sous `/v1/app` (impasses) ; `429` et `403` de `POST /v1/app/signin` ; lignes `[signup]` et validations `[users]` ; 95e centile de `$request_time` par motif. Il ne lit pas le champ client, ne sort aucune IP, aucun identifiant ni aucune adresse, et n'écrit rien sur la machine.
9. **Séances d'observation.** 3 à 5 volontaires : au moins un développeur qui utilise le SDK (A1 de [1.7](001-07-strategie-de-bascule-et-communication.md)), un administrateur d'organisation ou un manager (A2), et une personne qui n'a jamais ouvert le Dashboard. Chacun joue les seize tâches sur la préproduction, avec un compte préparé par rôle, en pensant à voix haute. Consentement écrit court ; notes nommées « volontaire A » à « volontaire E » ; aucun enregistrement d'écran ni de voix n'est gardé. L'observateur n'aide que sur blocage, et la tâche est alors notée « avec aide ».
10. **Rapport** `docs/audit-de-l-interface.md` du projet de l'API (nom proposé) :
    - protocole (points 1 à 9), assez précis pour 11.3 ;
    - tableau des mesures de référence par tâche : réussite des volontaires, écrans, actions et envois du chemin de référence, temps médian et maximum ;
    - constats, un par ligne : `UX-nn`, tâche, page, source (heuristique, accessibilité, observation, liste 5.1, retours, comptages), gravité, critère WCAG s'il y a lieu, constat, mesure proposée (par exemple « P1.4 réussie sans aide par tous », « deux écrans de moins pour P1 », « contraste d'au moins 4,5:1 ») ;
    - gravité : 1 cosmétique, 2 mineure (gêne contournée seul), 3 majeure (aide ou erreur), 4 bloquante (échec, ou usage impossible au clavier ou au lecteur d'écran) ; une non-conformité AA vaut au moins 3 ;
    - grille WCAG, comptages, et chaque point de la liste de [5.1](005-01-gabarit-design-system-et-securite.md) repris en `UX-nn` ou clos avec sa raison ;
    - idées de nouvelles fonctions, à part : elles rejoignent les pistes V2.x ([10.5](010-05-bilan-et-suites.md)). Un besoin de voir les mails arriver plus vite que l'actualisation de 5 s y est noté avec ses preuves : c'est le critère de décision de la piste LiveView.

## Comportements à préserver

| Élément | Règle |
|---|---|
| Production | Aucun changement de code, de configuration ni de donnée ; les séances ont lieu sur la préproduction |
| Données des utilisateurs | Aucune donnée de production copiée en préproduction pour l'audit (R1) ; aucune capture d'une page de production avec des mails réels |
| Collecte | Aucune nouvelle ligne de journal, aucun traceur, aucun outil tiers dans les pages, même le temps de l'audit ; les journaux existants ne sont lus qu'en agrégé |
| Pages auditées | HTML, CSS et JS de la release en production, sans retouche |
| Liste des points d'interface de 5.1 | Gardée ; chaque point est repris ou clos avec sa raison |

## Tests

- **Chemin de référence** (CI de l'API, étiquette `:parcours`) : vert sur la release auditée ; un pas qui échoue fait échouer le test.
- **Job `dashboard-a11y`** (CI) : scénarios du jalon 5 verts ; contrôle `axe-core` non bloquant ici, rapport joint aux artefacts du job, repris dans la grille.
- **Contrôle du rapport** : chaque constat a un identifiant, une source et une gravité ; chaque point de la liste de 5.1 a sa ligne ; chaque tâche a ses mesures.
- **Recherche de données sensibles** sur le rapport et les notes, comme pour la documentation ([10.2](010-02-readme-et-documentation-de-reference.md)) : aucun jeton `mpt_[0-9a-f]{48}`, aucune IP hors des plages d'exemple, aucune adresse personnelle.

## Critères d'acceptation

- [ ] Le rapport est dans le dépôt, avec le protocole, les seize tâches et leurs mesures de référence.
- [ ] Le chemin de référence passe en CI, sans JavaScript, et ses nombres sont ceux du rapport.
- [ ] La grille WCAG 2.2 AA couvre chaque page des quatre parcours, contrôle automatique et manuel, dans les deux thèmes.
- [ ] Au moins trois séances d'observation ont eu lieu, avec un consentement écrit pour chacune.
- [ ] Chaque constat a sa gravité et sa mesure proposée ; chaque point de la liste de [5.1](005-01-gabarit-design-system-et-securite.md) est repris ou clos.
- [ ] Les comptages sont joints au rapport, sans IP, identifiant ni adresse ; le script est versionné.
- [ ] Le rapport est remis à l'utilisateur pour [11.2](011-02-ameliorations-du-parcours.md).

## Points d'attention

- **Petit échantillon.** Avec 3 à 5 personnes, temps et taux de réussite sont indicatifs. Le rapport donne les valeurs brutes, pas de pourcentages qui feraient croire à une précision.
- **Effet d'apprentissage.** Un volontaire qui rejoue les tâches en 11.3 sera plus rapide sans que l'interface y soit pour rien. Ses temps sont notés à part ; le gain se lit sur des volontaires neufs et sur le chemin de référence.
- **Préproduction et production.** Même release, mais données semées. Les comptages et le 95e centile de production complètent les séances. Un écart entre les deux est noté.
- **Ce que l'outil automatique ne voit pas** : ordre de lecture, pertinence des libellés, compréhension des messages. Le contrôle manuel est obligatoire.
- **Biais de l'observateur.** Les volontaires connaissent souvent l'auteur du Dashboard. Consignes écrites, neutres, identiques pour tous ; aucune aide avant un blocage.
- **Pas une liste de souhaits.** L'audit décrit ce qui gêne dans les parcours existants. Une fonction nouvelle (invitations, rétention par organisation) n'est pas un constat.
- **Rôles joués et rôles réels.** Chaque volontaire joue tous les rôles avec des comptes préparés, mais peu sont super administrateurs dans la vie réelle. Les constats de P4 s'appuient donc davantage sur l'évaluation heuristique.
