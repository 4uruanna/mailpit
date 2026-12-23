# Étape 11.2 — Améliorations du parcours

> **Jalon** : [Jalon 11 — Revue de l'interface et du parcours utilisateur](011-revue-de-l-interface-et-du-parcours-utilisateur.md) · **Dépend de** : [11.1 — Audit des parcours](011-01-audit-des-parcours.md), [Jalon 10 — Documentation, retrait de la V1 et clôture](010-documentation-retrait-v1-et-cloture.md) (`v2.0.0`, [10.4](010-04-retrait-du-code-v1.md)) · **Taille** : L

## Objectif

Les améliorations que l'utilisateur a retenues dans la liste tirée de [11.1](011-01-audit-des-parcours.md) sont faites dans le Dashboard Phoenix. Chacune a sa mesure cible et ses tests. Les textes et la Documentation intégrée sont à jour. Chaque URL de page de `v2.0.0` est gardée ou redirigée, et chaque changement visible est noté dans le journal des changements d'interface. Le contrat `/v1`, le SDK, les droits, les sessions et les en-têtes de sécurité ne changent pas. Les changements tournent en préproduction ; la production n'est touchée qu'en [11.3](011-03-verification-et-mise-en-production.md).

## Existant V1

Le Dashboard en production est celui de la V1, porté à l'identique au [jalon 5](005-dashboard-phoenix.md). Ce qu'il expose et que les améliorations doivent respecter (inventaire 03, « Contrats externes ») :
- **URL** sous `base_path + /v1/app`, avec leurs paramètres : `address[]`, `sort=asc`, `page` (FILTER), `tab`, `view=text`, `images=1`, `auto=1`, et les contraintes d'identifiants de [`Kernel.php`](../../../api/src/Kernel.php). Un onglet inconnu ramène à l'onglet par défaut : renommer un onglet casserait un favori sans erreur. Une liste filtrée peut être mise en favori ([Dashboard](../../../api/README.md#dashboard)).
- **Formulaires** : noms de champs stables, jeton CSRF dans chaque formulaire (champ `_csrf_token` en V2, EC-24), champ `back` limité par le motif de [`Context.php`](../../../api/src/Dashboard/Context.php) (MSG-BACK) contre la redirection ouverte.
- **Attributs lus par [`dashboard.js`](../../../api/templates/assets/dashboard.js)** : `data-auto-refresh`, `data-refresh-region`, `data-refresh-when-idle`, `data-confirm`, `data-selection`, `data-copy`, `data-theme-toggle`… Le thème est gardé dans `localStorage` sous `dashboard-theme` (JS-THEME).
- **Documentation** : sommaire, trois parcours de lecture, sept chapitres, slugs et ancres de section de [`Documentation.php`](../../../api/src/Dashboard/Documentation.php), cités par des liens (DOCS, [5.10](005-10-documentation-integree.md)).
- **Design system** : un seul [`dashboard.css`](../../../api/templates/assets/dashboard.css), deux thèmes par `light-dark()`, police Inter servie par l'API, icônes SVG en ligne, aucune ressource externe ([Dashboard, « Design »](../../../api/README.md#dashboard)).
- **Textes** : flashs, erreurs et états vides testés mot pour mot par les tests portés.
- **Garanties ajoutées par la V2** : assets versionnés par SHA-256 et servis sans session, test de parcours `AmnesicWeb.DashboardCrawlTest` ([5.1](005-01-gabarit-design-system-et-securite.md)) ; `?auto=1` qui ne prolonge pas la session et ne prend pas le flash, `303` par `see_other/2` et test qui refuse tout `302` ([5.2](005-02-sessions-csrf-et-flash.md)) ; un seul module de périmètre ([5.3](005-03-droits-et-perimetre.md)) ; sessions côté serveur ([D22](001-01-decisions-architecture.md)).
- **Depuis [10.4](010-04-retrait-du-code-v1.md)** : le code Phoenix est dans `api/` ; le test qui exigeait des assets identiques à ceux de la V1 a disparu avec le code PHP. `dashboard.css` et `dashboard.js` peuvent donc changer.

## Travail à réaliser

1. **Liste priorisée** `docs/ameliorations-de-l-interface.md` du projet de l'API (nom proposé), tirée des constats de 11.1 :
   - une ligne par amélioration : constats `UX-nn` traités, changement, mesure cible chiffrée (tâche, mesure, valeur de référence, valeur visée), pages et URL touchées, textes touchés, taille (S, M ou L) ;
   - ordre : non-conformités WCAG 2.2 AA d'abord, puis gravité × nombre de volontaires ou de tâches touchés, puis taille ;
   - l'utilisateur décide de chaque ligne : « retenue », « plus tard » ou « non ». La décision est écrite dans le fichier. Une non-conformité AA non retenue demande une dérogation écrite, avec sa raison ;
   - rien n'est fait hors des lignes retenues. Une idée nouvelle va en bas de la liste, et attend la décision de l'utilisateur.
2. **Maquettes.** Pour chaque ligne qui change la structure d'une page ou l'ordre d'un parcours : maquette statique, en HTML qui n'utilise que `dashboard.css`, ou croquis, rangée dans `docs/maquettes/` (nom proposé) et jamais servie. Elle est montrée à l'utilisateur avant le code. Un changement d'ordre de parcours est essayé sur la maquette par deux volontaires.
3. **Règles de mise en œuvre**, valables pour chaque ligne :
   - contrôleurs et gabarits HEEx, vrais formulaires `POST`, `303` après chaque envoi ; ni LiveView, ni Tailwind, ni esbuild ([D13](001-01-decisions-architecture.md)) ;
   - aucun script ni style en ligne, aucun attribut `style` ni `on*` ; CSP et en-têtes de [5.1](005-01-gabarit-design-system-et-securite.md) inchangés, `/html` et `/parts` gardant les leurs ;
   - aucune ressource hors de l'instance : police, icône, image et script sont servis par l'API. Seul le HTML d'un mail, dans son `iframe` isolée, peut charger des images distantes, et seulement après « Afficher les images distantes » (MSG-HTML) ;
   - `dashboard.js` ne fait qu'améliorer : chaque tâche de 11.1 jouée dans le Dashboard (toutes sauf P1.7) reste faisable sans JavaScript, actualisation automatique exceptée. Un nouveau comportement passe par un attribut `data-*` ;
   - droits inchangés : un écran ne montre jamais plus que le périmètre du compte, `404` avant `403` ([5.3](005-03-droits-et-perimetre.md)) ;
   - aucune amélioration ne repose sur un mail envoyé ([D8](001-01-decisions-architecture.md)) : une information attendue (inscription validée, jeton créé) se montre dans le Dashboard ;
   - accessibilité : chaque écran touché est conforme WCAG 2.2 AA dans les deux thèmes ;
   - aucune requête nouvelle sur les listes de mails sans `EXPLAIN ANALYZE` relu ; le seuil de [5.5](005-05-accueil-et-mails.md) tient.
4. **URL.** La table des routes `GET` du test de parcours de `v2.0.0` sert de référence :
   - une page déplacée garde son ancienne URL comme redirection vers la nouvelle, chaîne de requête comprise (filtres, page, tri). Code `301` ou `303`, à trancher ici : un `301` gardé par le navigateur survivrait à un retour arrière vers `v2.0.0`. Le `Cache-Control: no-store` que [5.1](005-01-gabarit-design-system-et-securite.md) pose sur toute réponse de `/v1/app` devrait l'empêcher (à vérifier dans Firefox et Chromium). La redirection passe par une aide placée à côté de `see_other/2` : la recherche de [5.2](005-02-sessions-csrf-et-flash.md) refuse `redirect(` ailleurs, et son test qui refuse tout `302` reste ;
   - une valeur d'onglet renommée reste acceptée comme alias de la nouvelle ;
   - une route `POST` déplacée garde l'ancienne comme alias de la même action : une redirection perdrait le formulaire ;
   - une nouvelle page qui affiche des mails étend le motif du champ `back`, ancré comme en V1 ;
   - l'URL d'actualisation d'une liste de mails reste l'URL de sa page, plus `auto=1`.
5. **Textes.** Phrases courtes, vocabulaire du projet (« super administrateur », « administrateur d'organisation », « manager d'équipe », « jeton de liste », « page Statut »), vrais avec la réception de la V2. Chaque texte changé met à jour son test dans la même demande de fusion.
6. **Documentation intégrée et README.** Les chapitres qui décrivent un écran changé sont mis à jour dans la même demande de fusion. Slugs et ancres gardés ; une nouvelle section prend une nouvelle ancre, une ancienne n'est jamais retirée. La section « Dashboard » du README de l'API suit ; la liste des ancres publiques de [10.2](010-02-readme-et-documentation-de-reference.md) reste vérifiée en CI.
7. **Journal des changements d'interface** `docs/changements-d-interface.md` du projet de l'API (nom proposé). Une ligne par changement visible : page et URL, avant, après, raison (`UX-nn`), rôles concernés, ce que l'utilisateur doit faire (rien, ou « le bouton X est maintenant sous Y »). Il nourrit l'annonce de la ligne « 11 » de [1.7](001-07-strategie-de-bascule-et-communication.md), le texte de la bannière `API_DASHBOARD_BANNER` et les notes de `v2.1.0`. Le publier aussi dans la Documentation intégrée (page « Ce qui a changé », nouvelle ancre) reste une option, décidée ici avec l'utilisateur. Le registre des écarts de [1.3](001-03-specification-du-contrat-v1.md), final depuis [10.5](010-05-bilan-et-suites.md), n'est pas rouvert : il compare la V2 à la V1, et ces changements sont des évolutions de la V2.
8. **Livraison.** Une demande de fusion par ligne retenue, ou par parcours : code, tests, chemin de référence mis à jour, contrôle d'accessibilité, ligne du journal. Chaque fusion est déployée en préproduction par `deploy/bin/deploy-api` ([3.10](003-10-deploiement-et-instance-de-production.md)), jamais en production avant [11.3](011-03-verification-et-mise-en-production.md).
9. **Données.** Aucune migration n'est attendue. Si une ligne en demande une, elle ne fait qu'ajouter (migrations en deux temps de [3.10](003-10-deploiement-et-instance-de-production.md)) : `v2.0.0` doit encore tourner sur la base migrée, pour le retour arrière de 11.3. Aucune ne touche la vue `postfix_accepted_domains` ([4.10](004-10-vue-des-domaines-acceptes.md)).

## Comportements à préserver

| Contrat | Règle en 11.2 |
|---|---|
| Routes `/v1` hors du Dashboard, JSON, codes, jetons `mpt_`, SDK ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)) | Inchangés : `sdk/` et `contract/` intouchés |
| Cinq en-têtes de sécurité, CSP comprise (SEC-HEADERS) | Identiques octet pour octet |
| Aucun script ni style en ligne (SEC-NO-INLINE) | Identique, garanti par le test de parcours |
| Tout parcours possible sans JavaScript | Identique |
| `?auto=1` : ni activité de session, ni flash pris (AUTO-REQ) | Identique |
| `303` après `POST`, aucun `302` | Identique |
| `404` avant `403`, périmètre relu à chaque requête (ACL-404-403) | Identique |
| URL de pages, filtres, onglets | Gardés, ou redirigés vers la nouvelle page avec leurs paramètres |
| Noms de champs de formulaire | Gardés ; sinon ligne au journal, annoncée |
| Slugs et ancres de la Documentation | Gardés |
| Assets versionnés et servis sans session (AS-ROUTE) | Identique ; la version suit le nouveau contenu |
| Sessions ouvertes ([D22](001-01-decisions-architecture.md)) | Gardées par le déploiement |
| Textes, mise en page, ordre des écrans | Changent volontairement, chacun noté au journal |

## Tests

- **Portés** (ExUnit, CI de l'API) : mis à jour là où un texte ou un écran change ; chaque test modifié cite la ligne du journal qui l'explique.
- **Nouveaux**, par ligne retenue : le comportement visé, cas d'erreur et rôles compris.
- **Chemin de référence** de 11.1 : écrans, actions et envois mis à jour. Un nombre ne monte que si le journal l'explique et si l'utilisateur l'a accepté.
- **Test de parcours** de [5.1](005-01-gabarit-design-system-et-securite.md) : table complétée par les nouvelles routes ; il échoue toujours sur un script ou un style en ligne, un attribut `phx-*` ou une ressource externe.
- **URL** : chaque URL `GET` de la table de `v2.0.0`, avec et sans filtres, répond `200` ou redirige vers une page qui répond `200` ; anciennes valeurs d'onglets ; anciennes routes `POST`.
- **Job `dashboard-a11y`** ([5.5](005-05-accueil-et-mails.md), 11.1) : son contrôle d'accessibilité devient bloquant pour les pages touchées. Un comportement de `dashboard.js` modifié reçoit un test Playwright dans ce job ; les autres (JS-THEME à JS-PAGESHOW), hors ceux que le jalon 5 y joue déjà, sont recettés à la main en préproduction.
- **Contrat** : suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)) et tests du SDK verts, sans modification ; un contrôle en CI vérifie que `git diff v2.0.0 -- sdk contract` est vide et que les routes hors `/v1/app` sont celles de `v2.0.0`.

## Critères d'acceptation

- [ ] Chaque ligne de la liste porte la décision de l'utilisateur, et chaque non-conformité AA non retenue sa dérogation écrite.
- [ ] Chaque ligne retenue est fusionnée avec ses tests et sa ligne du journal, ou repassée « plus tard » avec sa raison.
- [ ] Les maquettes des changements de structure ont été vues par l'utilisateur avant le code.
- [ ] La CI de l'API est verte : tests portés et nouveaux, chemin de référence, test de parcours, test des URL, `dashboard-a11y` sur les pages touchées, suite de contrat, tests du SDK.
- [ ] La Documentation intégrée et le README de l'API décrivent les écrans changés ; aucune ancre n'a disparu.
- [ ] Le journal des changements d'interface est complet et relu par l'utilisateur.
- [ ] La préproduction tourne avec tous les changements, recettée par rôle avec et sans JavaScript.

## Points d'attention

- **Onglets ouverts au déploiement.** Ils gardent l'ancien `dashboard.js` et relisent leur page toutes les 5 s. Garder les noms de régions `data-refresh-region`, ou vérifier que l'ancien script recharge proprement la page (à vérifier sur le comportement de JS-AUTOREFRESH).
- **Tests mot pour mot.** Un texte change, plusieurs tests suivent. Regrouper les changements de texte par page limite les demandes de fusion à relire.
- **Habitudes.** Un écran souvent utilisé (Mails, page d'une liste) coûte à réapprendre. Le gain mesuré doit le justifier ; sinon la ligne attend.
- **Clients scriptés du Dashboard.** Rares, mais ils lisent le HTML et envoient les formulaires. Noms de champs et URL gardés ; tout changement est au journal.
- **Pages plus riches, listes plus lentes.** Un compteur ou un aperçu de plus peut coûter une requête par ligne. Mesure de [5.5](005-05-accueil-et-mails.md) relancée sur la préproduction avant la fusion.
- **Glissement.** Une maquette séduisante n'est pas une ligne retenue. Le critère reste la mesure cible.
