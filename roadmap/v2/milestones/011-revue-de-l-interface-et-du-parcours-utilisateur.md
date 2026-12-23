# Jalon 11 — Revue de l'interface et du parcours utilisateur

> **Statut** : à faire · **Dépend de** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) (pour 11.1), [Jalon 10 — Documentation, retrait de la V1 et clôture](010-documentation-retrait-v1-et-cloture.md) (pour 11.2 et 11.3) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, les parcours clés du Dashboard ont été audités sur la version en production, les améliorations retenues par l'utilisateur sont en production sous l'étiquette `v2.1.0`, et leur effet est chiffré. Vérification : les mêmes tâches, jouées avec le même protocole avant ([11.1](011-01-audit-des-parcours.md)) et après ([11.3](011-03-verification-et-mise-en-production.md)), atteignent la mesure cible que [11.2](011-02-ameliorations-du-parcours.md) fixe à chaque amélioration ; aucune tâche ne recule ; les pages des parcours clés n'ont plus de non-conformité WCAG 2.2 AA, hors dérogation écrite par l'utilisateur. Le contrat `/v1` et le SDK ne changent pas.

## Contexte

L'utilisateur a demandé une étape de révision de l'interface pour améliorer le parcours utilisateur, placée après la bascule. La V2 sort donc avec l'interface de la V1 : le [jalon 5](005-dashboard-phoenix.md) la porte à parité, gabarits repris balise pour balise, `dashboard.css` et `dashboard.js` inchangés. Les tests V1 portés mot pour mot servent de filet pendant les bascules des jalons 6 et 9. Changer l'interface en même temps aurait mêlé deux sources d'erreur et retiré ce filet : une brique à la fois, dans l'esprit de R5 de [1.7](001-07-strategie-de-bascule-et-communication.md).

Ce qui gêne l'usage a été noté sans être corrigé, dans la liste des points d'interface ouverte en [5.1](005-01-gabarit-design-system-et-securite.md) et complétée par les étapes du jalon 5 : retrait d'un domaine sans confirmation quand JavaScript est coupé (seule l'aide des domaines prévient alors du refus de ses mails en `550`, [5.6](005-06-organisations-domaines-et-membres.md), JS-CONFIRM), relais attendu mais jamais vu absent de la page Statut ([5.9](005-09-page-statut.md)), passages obscurs de la Documentation ([5.10](005-10-documentation-integree.md)). Cette liste, avec les retours reçus par le canal de signalement depuis le jalon 6 et remis par [10.5](010-05-bilan-et-suites.md), est le point de départ de l'audit, pas sa limite.

Après le [jalon 9](009-bascule-de-la-reception.md), la production est dans son état final : Postfix → relais Elixir → API Phoenix, tout sur la machine à la maison ([D4](001-01-decisions-architecture.md)). Le [jalon 10](010-documentation-retrait-v1-et-cloture.md) ne change pas l'interface : l'audit peut commencer dès le jalon 9 clos. Les changements d'écrans attendent `v2.0.0` ([10.4](010-04-retrait-du-code-v1.md)) : le code de l'API est alors à la racine (`api/`), le code PHP n'existe plus, et plus aucun test ne compare le Dashboard à la V1.

Trois contraintes tiennent tout le jalon :
- **promesse « amnesic »** : aucun traceur, aucun outil d'analyse d'audience, aucun enregistrement de sessions de navigation, aucune ressource tierce dans les pages. Les journaux de la machine ne servent qu'à des comptages agrégés ;
- **[D13](001-01-decisions-architecture.md)** : rendu serveur, sans LiveView ni JavaScript obligatoire, CSP stricte inchangée, aucun script ni style en ligne ;
- **[D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md)** : contrat `/v1` et SDK intouchés. Seules les pages sous `/v1/app` changent.

## Périmètre

**Inclus** :
- audit de quatre parcours clés en production : mise en route (inscription → organisation → domaine → équipe → liste → jeton → premier mail lu par le SDK), trouver et lire un mail, gérer les membres, super administrateur et page Statut ; évaluation heuristique, audit d'accessibilité WCAG 2.2 AA, séances d'observation avec 3 à 5 volontaires, mesures de référence ([11.1](011-01-audit-des-parcours.md)) ;
- liste priorisée validée par l'utilisateur, maquettes, mise en œuvre dans le Dashboard Phoenix (gabarits HEEx, `dashboard.css`, `dashboard.js` en simple amélioration), textes et documentation intégrée, URL gardées ou redirigées, journal des changements d'interface ([11.2](011-02-ameliorations-du-parcours.md)) ;
- tests à jour, accessibilité revérifiée, mesures refaites, préproduction, déploiement, annonce, étiquette `v2.1.0`, bilan ([11.3](011-03-verification-et-mise-en-production.md)).

**Exclu** (et où c'est traité) :
- toute route `/v1` hors du Dashboard, le JSON, les jetons `mpt_` et le code du SDK : gelés ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)) ;
- LiveView, actualisation en temps réel par WebSocket : écartés par [D13](001-01-decisions-architecture.md) ; piste V2.x de [10.5](010-05-bilan-et-suites.md) ;
- nouvelles fonctions (invitations, rétention par organisation, notifications) : pistes V2.x de [10.5](010-05-bilan-et-suites.md). Le serveur n'envoie aucun mail ([D8](001-01-decisions-architecture.md)) : aucune amélioration ne repose sur un mail envoyé ;
- nouvelle charte graphique : hors jalon. Couleurs et tailles ne changent que pour corriger un constat (contraste, cible trop petite) ;
- réception, Postfix, relais, machine : inchangés ; le relais n'est pas redéployé.

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [11.1 — Audit des parcours](011-01-audit-des-parcours.md) | Rapport d'audit : protocole, 16 tâches, mesures de référence, constats `UX-nn` classés par gravité, grille WCAG 2.2 AA, comptages agrégés ; chemin de référence joué en CI | [Jalon 9](009-bascule-de-la-reception.md) clos ; liste des points d'interface de [5.1](005-01-gabarit-design-system-et-securite.md) |
| [11.2 — Améliorations du parcours](011-02-ameliorations-du-parcours.md) | Liste priorisée validée, maquettes, changements du Dashboard, textes et Documentation à jour, URL gardées ou redirigées, journal des changements d'interface | 11.1 ; [Jalon 10](010-documentation-retrait-v1-et-cloture.md) (`v2.0.0`) |
| [11.3 — Vérification et mise en production](011-03-verification-et-mise-en-production.md) | CI verte, accessibilité revérifiée, mesures refaites et gain chiffré, recette de préproduction, retour arrière répété, annonce, déploiement, `v2.1.0`, bilan | 11.2 ; [Jalon 10](010-documentation-retrait-v1-et-cloture.md) |

**Ordre** : 11.1 dès le jalon 9 clos ; la priorisation et les maquettes de 11.2 peuvent suivre aussitôt, mais aucune ligne de code de l'interface ne change avant `v2.0.0` ; 11.3 après 11.2. Si une page auditée change entre l'audit et `v2.0.0`, ses mesures de référence sont refaites sur `v2.0.0`.

## Critères de sortie

- [ ] Le rapport d'audit de [11.1](011-01-audit-des-parcours.md) est dans le dépôt : chaque tâche a ses mesures de référence, chaque constat sa source, sa gravité et sa mesure proposée, chaque point de la liste de [5.1](005-01-gabarit-design-system-et-securite.md) est repris ou clos avec sa raison.
- [ ] La liste priorisée porte la décision de l'utilisateur pour chaque ligne (« retenue », « plus tard », « non ») ; aucun changement visible hors de cette liste.
- [ ] Chaque amélioration retenue atteint sa mesure cible en [11.3](011-03-verification-et-mise-en-production.md), ou l'écart est expliqué dans le bilan. Aucune tâche ne recule : réussite sans aide, écrans, actions et temps médian au moins aussi bons que la référence.
- [ ] Zéro non-conformité WCAG 2.2 AA sur les pages des quatre parcours, en contrôle automatique et manuel, thèmes clair et sombre, hors dérogation écrite par l'utilisateur.
- [ ] Les quinze tâches jouées dans le Dashboard (toutes sauf P1.7, qui passe par le SDK) passent sans JavaScript, actualisation automatique exceptée : chemin de référence HTTP vert en CI.
- [ ] Le test de parcours de [5.1](005-01-gabarit-design-system-et-securite.md) est vert sur toutes les routes `GET`, nouvelles comprises : aucun script ni style en ligne, CSP et en-têtes V1 identiques octet pour octet, aucune ressource hors de l'instance.
- [ ] Chaque URL de page du Dashboard de `v2.0.0` répond `200`, ou redirige vers une page qui répond `200`, avec ses filtres.
- [ ] Le contrat ne bouge pas : suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)) et tests du SDK verts en CI sur le commit déployé ; `git diff v2.0.0 v2.1.0 -- sdk contract` vide ; routes hors `/v1/app` identiques à celles de `v2.0.0`.
- [ ] Le seuil de 95e centile retenu en [5.5](005-05-accueil-et-mails.md) (4096 mails, 1000 adresses ; 500 ms proposés) tient en préproduction.
- [ ] Le journal des changements d'interface est complet ; l'annonce de la ligne « 11 » de [1.7](001-07-strategie-de-bascule-et-communication.md) est partie à J-7 ; l'étiquette `v2.1.0` porte ses notes de version.
- [ ] La section « Jalon 11 » de `roadmap/v2/bilan.md` ([10.5](010-05-bilan-et-suites.md)) donne le tableau avant / après ; le jalon est marqué `fait`.

## Risques et parades

| Risque | Parade |
|---|---|
| Mesures avant / après non comparables (autres tâches, autres données, autres volontaires) | Protocole écrit en [11.1](011-01-audit-des-parcours.md) et rejoué tel quel ; même jeu de données de préproduction ; écrans et envois comptés par un chemin de référence déterministe ; temps et réussite donnés comme indicatifs (3 à 5 personnes) |
| La revue glisse vers une refonte ou de nouvelles fonctions | Rien hors de la liste validée ; chaque ligne a une mesure cible ; les idées hors périmètre vont aux pistes V2.x |
| Régression de sécurité : script ou style en ligne, CSP relâchée, ressource externe | [D13](001-01-decisions-architecture.md) ; test de parcours de [5.1](005-01-gabarit-design-system-et-securite.md) ; CSP comparée octet pour octet ([11.2](011-02-ameliorations-du-parcours.md)) |
| JavaScript devenu obligatoire | Chemin de référence par HTTP seul, en CI ; recette avec JavaScript coupé ([11.3](011-03-verification-et-mise-en-production.md)) |
| Favoris, liens de la Documentation ou clients scriptés cassés | URL gardées ou redirigées, anciens onglets `?tab=` acceptés, noms de champs gardés ; test sur la table des URL de `v2.0.0` ([11.2](011-02-ameliorations-du-parcours.md)) |
| Données personnelles collectées pendant l'audit | Séances sur la préproduction, consentement, notes anonymes, aucun enregistrement gardé ; comptages sans IP ni adresse ([11.1](011-01-audit-des-parcours.md)) |
| Utilisateurs perdus par le changement | Annonce à J-7, bannière, journal des changements d'interface, Documentation à jour ([1.7](001-07-strategie-de-bascule-et-communication.md)) |
| Régression vue après le déploiement | Retour arrière répété en préproduction : la release `v2.0.0` redevient courante ; migrations seulement additives ([11.3](011-03-verification-et-mise-en-production.md)) |
| Listes de mails ralenties par un écran plus riche | Mesure de [5.5](005-05-accueil-et-mails.md) refaite ; requêtes nouvelles relues par `EXPLAIN ANALYZE` |

## Décisions

**Appliquées dans ce jalon**, sans être redéfinies ici :
- [D13](001-01-decisions-architecture.md) : rendu serveur, CSP stricte, sans LiveView ;
- [D2](001-01-decisions-architecture.md) et [D3](001-01-decisions-architecture.md) : contrat et SDK gelés ;
- [D22](001-01-decisions-architecture.md) : sessions côté serveur, gardées par le déploiement (vérifié en [11.3](011-03-verification-et-mise-en-production.md)) ;
- [D8](001-01-decisions-architecture.md) : aucun mail envoyé, donc aucune notification par mail ;
- [D28](001-01-decisions-architecture.md) : séances et recette sur la préproduction de la machine ;
- règles R1, R2, R3, R6, R7, R10, R11 et R12 de [1.7](001-07-strategie-de-bascule-et-communication.md). Pas de fenêtre d'observation : R4 n'en prévoit qu'aux jalons 6 et 9.

**Prises dans ce jalon** :
- aucun outil d'analyse ni traceur ; comptages agrégés tirés des journaux existants, sans nouvelle collecte ([11.1](011-01-audit-des-parcours.md)) ;
- référentiel WCAG 2.2 niveau AA ([11.1](011-01-audit-des-parcours.md)) ;
- mesures par tâche : réussite, écrans, actions, temps ; chemin de référence en CI ([11.1](011-01-audit-des-parcours.md)) ;
- journal des changements d'interface, source de l'annonce et des notes de `v2.1.0` ([11.2](011-02-ameliorations-du-parcours.md)) ;
- seule l'API est redéployée ; retour arrière par la release précédente ([11.3](011-03-verification-et-mise-en-production.md)).

**Écartées** : retoucher l'interface avant `v2.0.0` ; LiveView ([D13](001-01-decisions-architecture.md)) ; outil d'analyse d'audience, enregistrement de sessions ou test A/B (promesse « amnesic », quelques centaines d'utilisateurs ne suffisent pas à un test A/B concluant).

**Encore ouvertes** :
- correspondance avec le RGAA, référentiel français fondé sur une version antérieure des WCAG (à vérifier) ([11.1](011-01-audit-des-parcours.md)) ;
- outil de contrôle automatique : `axe-core` lancé par Playwright (à vérifier) dans le job CI créé en [5.5](005-05-accueil-et-mails.md) ([11.1](011-01-audit-des-parcours.md)) ;
- code des redirections d'URL, `301` ou `303` ([11.2](011-02-ameliorations-du-parcours.md)) ;
- publication du journal des changements d'interface dans la Documentation intégrée, ou seulement dans les notes de version et l'annonce ([11.2](011-02-ameliorations-du-parcours.md)) ;
- liste des améliorations elle-même : décidée par l'utilisateur en [11.2](011-02-ameliorations-du-parcours.md).
