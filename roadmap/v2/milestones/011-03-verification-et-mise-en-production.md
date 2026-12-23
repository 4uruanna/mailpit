# Étape 11.3 — Vérification et mise en production

> **Jalon** : [Jalon 11 — Revue de l'interface et du parcours utilisateur](011-revue-de-l-interface-et-du-parcours-utilisateur.md) · **Dépend de** : [11.2 — Améliorations du parcours](011-02-ameliorations-du-parcours.md), [Jalon 10 — Documentation, retrait de la V1 et clôture](010-documentation-retrait-v1-et-cloture.md) · **Taille** : M

## Objectif

Les changements de [11.2](011-02-ameliorations-du-parcours.md) sont vérifiés en préproduction : tests, accessibilité, mesures. Ils sont ensuite annoncés, déployés en production, et l'étiquette `v2.1.0` est posée sur le commit déployé. Le gain est chiffré avec les mêmes tâches, le même protocole et les mêmes mesures qu'en [11.1](011-01-audit-des-parcours.md). Le bilan du jalon est écrit. Seule l'API est redéployée ; un retour à `v2.0.0` reste possible à tout moment.

## Existant V1

- **Déploiement V1** : les fichiers PHP sont envoyés en FTP sur l'hébergement ([Envoyer en FTP](../../../api/README.md#3-envoyer-en-ftp)), sans préproduction, sans étiquette, et sans autre retour arrière que renvoyer les anciens fichiers. Le Dashboard V1 n'a aucun canal d'annonce : pas de bannière, et le serveur n'envoie aucun mail ([1.7](001-07-strategie-de-bascule-et-communication.md), [D8](001-01-decisions-architecture.md)).
- **Outils V2 réutilisés** :
  - `deploy/bin/deploy-api <instance> <archive>` ([3.10](003-10-deploiement-et-instance-de-production.md)) : vérification du SHA-256, sauvegarde par `amnesic-backup` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)), migrations avec le rôle `*_owner`, `:current` passé en `:previous`, redémarrage, contrôles ; retour arrière : `:previous` redevient `:current`, sans défaire les migrations ;
  - bannière `API_DASHBOARD_BANNER` ([5.1](005-01-gabarit-design-system-et-securite.md)) : 300 caractères au plus, posée, changée ou retirée par un redémarrage ;
  - règles de [1.7](001-07-strategie-de-bascule-et-communication.md) : R1 (préproduction d'abord), R2 (retour arrière répété), R3 (go chiffré), R6 (étiquettes), R7 (déploiement vérifié sans jeton `contrat`, comme ceux de [10.4](010-04-retrait-du-code-v1.md) : sonde `swaks` lue par `wait` et script de rejeu de [9.1](009-01-recette-de-bout-en-bout.md)), R10 (créneau), R11 (journal) ; ligne « 11 » du plan de communication ; annonce à J-7 ;
  - protocole, jeu de données `audit`, chemin de référence et mesures de 11.1 ; seuil de [5.5](005-05-accueil-et-mails.md) ; test de parcours de 5.1 ; job `dashboard-a11y` ;
  - `roadmap/v2/bilan.md`, écrit en [10.5](010-05-bilan-et-suites.md).

## Travail à réaliser

1. **Release candidate.** Branche principale avec toutes les fusions de 11.2, version `2.1.0` dans le `mix.exs` de l'API. Le relais, inchangé, garde sa release 2.0.0 et n'est pas redéployé. Déploiement en préproduction par `deploy/bin/deploy-api`.
2. **CI complète**, verte sur ce commit : tests ExUnit portés et nouveaux, chemin de référence, test de parcours de [5.1](005-01-gabarit-design-system-et-securite.md), test des URL de 11.2, suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)), tests du SDK, contrôle « `sdk` et `contract` inchangés depuis `v2.0.0` ». Le contrôle d'accessibilité du job `dashboard-a11y` devient bloquant sur toutes les pages de la table du test de parcours : aucune violation de niveau A ou AA.
3. **Accessibilité revérifiée.** La grille de 11.1 est refaite à l'identique, contrôle automatique et manuel, dans les deux thèmes. Chaque non-conformité de 11.1 est notée « conforme » ou renvoyée à sa dérogation écrite. Une non-conformité nouvelle bloque la mise en production.
4. **Mesures refaites**, avec le protocole de 11.1, le même jeu de données et les mêmes seize tâches :
   - chemin de référence : écrans, actions et envois, lus dans le test ;
   - 3 à 5 volontaires, dont au moins trois qui n'ont pas participé à 11.1 ; les temps des volontaires de 11.1 sont notés à part (effet d'apprentissage) ;
   - tableau avant / après par tâche : réussite, écrans, actions, temps médian et maximum ; pour chaque ligne retenue, sa mesure cible atteinte ou non ;
   - 95e centile de [5.5](005-05-accueil-et-mails.md) en préproduction (4096 mails, 1000 adresses), sous le seuil retenu en 5.5 (500 ms proposés).
5. **Recette de préproduction**, sur `api-preprod.mondomaine.fr` :
   - cinq profils (invité, super administrateur, administrateur d'organisation, manager d'équipe, membre d'équipe), avec et sans JavaScript ;
   - Firefox et Chromium, thèmes clair et sombre, largeurs 1240, 960, 760, 560 et 320 px : aucune violation CSP dans la console ;
   - anciennes URL relevées dans le journal des changements d'interface, ouvertes par `curl` : `200`, ou redirection vers une page qui répond `200`, filtres gardés ;
   - un onglet ouvert sur la release précédente reste utilisable après le déploiement (actualisation, puis navigation).
6. **Retour arrière répété** en préproduction (R2) : `2.1.0` → `:previous` (`2.0.0`) → `2.1.0`, chronométré. `v2.0.0` démarre sur la base migrée ; les sessions ouvertes survivent (lignes de `dashboard_sessions`, [D22](001-01-decisions-architecture.md), à vérifier) ; une redirection d'URL suivie avant le retour n'est pas rejouée par le navigateur après (à vérifier si 11.2 retient `301`). Durées notées au journal.
7. **Go / no-go** (R3), écrit dans un journal de déploiement sur le modèle de R11 : CI verte ; grille d'accessibilité sans non-conformité hors dérogation ; mesures refaites, aucune tâche en recul ; seuil de 5.5 tenu ; retour arrière chronométré ; journal des changements d'interface complet ; annonce partie à J-7 ; accord de l'utilisateur. Une seule personne, nommée au journal, décide du go et d'un éventuel retour arrière.
8. **Annonce** (ligne « 11 » de [1.7](001-07-strategie-de-bascule-et-communication.md)) :
   - J-7 : message direct aux super administrateurs et aux administrateurs d'organisation, qui relaient à leurs équipes ; bannière `API_DASHBOARD_BANNER` qui annonce le changement et renvoie au journal ; brouillon des notes de version ;
   - J-1 : rappel, une fois le go donné ;
   - J0 : messages de début et de fin ; la bannière dit que l'interface a changé, puis est retirée au plus tôt 7 jours après, par un redémarrage ordinaire ;
   - chaque message cite le canal de signalement désigné en 1.7.
9. **Déploiement de production**, au créneau de R10 :
   - `deploy/bin/deploy-api` sur l'instance de production, sauvegarde comprise ;
   - `https://api.mondomaine.fr/v1/inconnue` → `404` ; `curl -I` sur une page du Dashboard et sur un asset : cinq en-têtes identiques octet pour octet à ceux de `v2.0.0`, aucun `Set-Cookie` sur l'asset ;
   - un compte de chaque rôle, dans une organisation de test créée pour l'occasion et supprimée après, joue une tâche de chaque parcours, avec et sans JavaScript ;
   - sonde `swaks` lue par `wait` et script de rejeu de [9.1](009-01-recette-de-bout-en-bout.md) : la chaîne de réception et le contrat ne sont pas touchés ;
   - aucun `5xx` sous `/v1/app` dans le journal d'accès de nginx depuis le déploiement.
10. **Déclencheurs du retour arrière** : une des seize tâches impossible en production ; un `5xx` sous `/v1/app` sans cause comprise ; une violation CSP ou une ressource bloquée ; la sonde `swaks` ou le script de rejeu en échec ; un compte qui voit plus que son périmètre. Retour : `:previous` redevient `:current`, comme répété au point 6, puis message par le canal de 1.7.
11. **Étiquette `v2.1.0`** sur le commit déployé (R6), avec ses notes : résumé du journal des changements d'interface, tableau avant / après, lien vers le bilan. Le jalon 11 est marqué `fait` dans son en-tête et dans `roadmap/v2/roadmap.md`.
12. **Bilan**, section « Jalon 11 » de `roadmap/v2/bilan.md` ([10.5](010-05-bilan-et-suites.md)), relue avec l'utilisateur :
    - tableau avant / après par tâche ; une mesure absente est notée « non mesurée », jamais estimée ;
    - lignes retenues, faites, repassées « plus tard » ; non-conformités closes et dérogations ;
    - incidents et retours arrière, avec leurs durées ;
    - comptages agrégés de 11.1 relevés à nouveau sur la même durée, par le même script (impasses `404` et `403`, `429` de connexion, 95e centile par motif de page) ;
    - lignes « plus tard » et idées nouvelles versées aux pistes de la roadmap V2.x séparée (10.5).

## Comportements à préserver

| Élément | Règle pendant la mise en production |
|---|---|
| Contrat `/v1`, jetons `mpt_`, SDK ([D2](001-01-decisions-architecture.md), [D3](001-01-decisions-architecture.md)) | Inchangés : suite de contrat verte en CI sur le commit déployé, sonde `swaks` et script de rejeu verts en production (R7) |
| Réception : Postfix, relais Elixir, file | Non redéployés, non arrêtés |
| Sessions ouvertes | Gardées : personne n'est déconnecté par le déploiement ([D22](001-01-decisions-architecture.md)) |
| Comptes, organisations, listes, jetons, mails | Inchangés ; au plus une migration additive |
| En-têtes de sécurité et CSP | Identiques octet pour octet à `v2.0.0` |
| Promesse « amnesic » | Aucun traceur ni outil tiers, en préproduction comme en production ; mesures par séances et comptages agrégés seulement |
| Fenêtre d'observation | Aucune : R4 n'en prévoit qu'aux jalons 6 et 9. Le retour arrière reste possible tant que `v2.0.0` démarre sur la base |

## Tests

- **CI** du commit déployé : tout ce que liste le point 2, `dashboard-a11y` bloquant.
- **Préproduction** : recette du point 5, retour arrière du point 6, mesure de [5.5](005-05-accueil-et-mails.md).
- **Production** : contrôles du point 9, notés au journal de déploiement.
- **Mesures** : séances et chemin de référence du point 4, avec le protocole écrit en 11.1.
- **Bilan** : vérificateur de liens et recherche de données sensibles sur `roadmap/v2/bilan.md`, comme en [10.5](010-05-bilan-et-suites.md).

## Critères d'acceptation

- [ ] La CI est verte sur le commit déployé, `dashboard-a11y` bloquant compris.
- [ ] La grille WCAG 2.2 AA refaite n'a aucune non-conformité hors dérogation écrite.
- [ ] Le tableau avant / après couvre les seize tâches ; aucune ne recule ; chaque ligne retenue a sa mesure cible atteinte, ou son écart expliqué.
- [ ] Le 95e centile de 5.5 tient en préproduction.
- [ ] Le retour arrière vers `v2.0.0` a été répété et chronométré en préproduction.
- [ ] L'annonce est partie à J-7 et la bannière a été affichée.
- [ ] La production sert `2.1.0` ; les contrôles du point 9 sont verts et notés au journal de déploiement.
- [ ] L'étiquette `v2.1.0` existe, avec ses notes de version.
- [ ] La section « Jalon 11 » du bilan est écrite et relue avec l'utilisateur ; le jalon est marqué `fait`.

## Points d'attention

- **Gain indicatif.** Avec 3 à 5 volontaires, un temps médian peut varier d'une séance à l'autre. Le chemin de référence donne la partie sûre du gain (écrans, actions, envois) ; les temps l'illustrent.
- **Bannière et redémarrage.** Poser ou retirer `API_DASHBOARD_BANNER` redémarre l'API : quelques secondes d'indisponibilité, comme un déploiement (durée mesurée en [3.10](003-10-deploiement-et-instance-de-production.md)). Faire coïncider le changement de texte du J0 avec le déploiement.
- **Ancien JavaScript.** Un onglet ouvert avant le déploiement garde l'ancien `dashboard.js` jusqu'au rechargement ; le nouveau HTML ne doit pas le casser (point 5).
- **Redirections et retour arrière.** Une redirection gardée par le navigateur mènerait, après un retour à `v2.0.0`, vers une page qui n'existe plus. D'où la vérification du point 6.
- **Migration.** Si 11.2 en a ajouté une, la sauvegarde de `deploy-api` précède la migration ; le retour arrière ne la défait pas, et `v2.0.0` doit l'ignorer.
- **Signalements après la mise en production.** Une gêne signalée par le canal de 1.7 est notée au journal ; elle ne déclenche un retour arrière que si elle tombe sous un déclencheur du point 10. Sinon, elle attend une release suivante.
