# Étape 9.4 — Retrait du code V1

> **Jalon** : [Jalon 9 — Documentation, retrait de la V1 et clôture](009-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [9.1](009-01-tutoriel-d-installation-v2.md) et [9.2](009-02-readme-et-documentation-de-reference.md) fusionnées, [6.7](006-07-retrait-d-ovh.md) et [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) faites, fenêtres de 7 jours closes (R4) ; annonce à J-7 (R9 de [1.7](001-07-strategie-de-bascule-et-communication.md)) · **Taille** : M

## Objectif

Le dépôt ne contient plus que la V2, à la racine. `api/` et `relay/` en PHP sont supprimés, et `v2/*` prend leur place sans perdre son historique git. La CI ne contient plus ni PHP ni MySQL, ni aucun outil qui n'existait que pour comparer avec la V1 ou pour la quitter. Le relais envoie `Relay-Label` ([D18](001-01-decisions-architecture.md)), et la décision sur l'alias `Mailpit-Label` est écrite et appliquée. La release 2.0.0, construite depuis l'arborescence finale, tourne en production, et l'étiquette `v2.0.0` est posée sur son commit. C'est le dernier point de non-retour de la V2 (R9).

## Existant V1

- **Code PHP** : [`api/`](../../../api/README.md) (Slim, MySQL, gabarits du Dashboard, [`composer.json`](../../../api/composer.json), [`sql/schema.sql`](../../../api/sql/schema.sql)) et [`relay/`](../../../relay/README.md) ([`relay.env.example`](../../../relay/relay.env.example), [`Http.php`](../../../relay/src/Http.php)…). Plus aucun des deux ne tourne en production depuis [6.7](006-07-retrait-d-ovh.md) et [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md).
- **CI V1** : [`tests.yml`](../../../.github/workflows/tests.yml) (« Tests »), avec trois jobs :
  - `api` (« API (PHP 8.5, MySQL 8.4) », service MySQL, cache Composer, `phpunit --fail-on-skipped`) ;
  - `relay` (« Relais (PHP 8.5) ») ;
  - `sdk` (Node 22 et 24 : typecheck, test, build, `npm pack --dry-run`).

  Les trois sont requis jusqu'ici ([1.6](001-06-socle-elixir-et-ci.md)).
- **Outillage V2 lié à la V1**, dans `v2/` et `v2.yml` :
  - jobs `contract-v1`, `contract-v1-lent` et `parite`, adaptateur `php`, chargement MySQL des fixtures, cas `onlyFor('php')` ([1.4](001-04-suite-de-contrat-executable.md), [4.11](004-11-compatibilite-sdk-et-parite.md)) ;
  - capture du corpus par Mailpit épinglé et relais PHP dans le job `corpus` : `bench/capture`, fausse API `bench/recorder.php`, `bench/tap` et conteneurs Mailpit du banc `v2/postfix/banc/` ([1.5](001-05-corpus-mime-de-reference.md), [2.7](002-07-corpus-a-travers-postfix.md)). L'injecteur `bench/inject` n'est pas lié à la V1 : la recette du relais ([8.3](008-03-recette-de-bout-en-bout.md)) s'en sert ;
  - matrice `php` du job `v2-relay-api` et oracle PHP de la troncature (`v2/relay/test/oracle/`, [7.7](007-07-troncature.md), [7.10](007-10-tests-et-ci.md)) ;
  - modules `Amnesic.V1.Mapping` et `Amnesic.V1.Export`, job `reprise` ([6.2](006-02-reprise-des-donnees.md), [6.3](006-03-procedure-de-retour-arriere.md)). `MappingTest` lit `api/sql/schema.sql` ;
  - commande `import-mailpit` ([8.4](008-04-import-depuis-mailpit.md)) ;
  - test d'identité entre `priv/dashboard` et `api/templates/assets` ([5.1](005-01-gabarit-design-system-et-securite.md)) ;
  - procédure `v2/postfix/retour-arriere.md` ([2.11](002-11-procedure-de-retour-arriere.md)), caduque depuis 8.5.
- **Libellé** : une seule constante du relais Elixir vaut `mailpit-label` ([7.6](007-06-worker-et-client-api.md), utilisée aussi par le ping de [7.9](007-09-ping-de-sante.md)). `AmnesicWeb.RelayLabel.from_conn/1` prend `Relay-Label`, sinon `Mailpit-Label` (EC-08, [4.3](004-03-enregistrement-idempotent.md)). En V1, le libellé venait de `RELAY_LABEL` du relais PHP ; `MP_LABEL` ne servait qu'à l'ancien webhook direct de Mailpit (incohérence relevée par l'inventaire 06).
- **User-Agent** : `mailpit-relay/2.0` en V1, `amnesic-relay/<version>` en V2 ([7.6](007-06-worker-et-client-api.md)).

## Travail à réaliser

1. **Passage à `Relay-Label`**, fait dès le début du jalon, en même temps que [9.1](009-01-tutoriel-d-installation-v2.md), pour que sa fenêtre soit close au moment du retrait :
   - Phoenix : une ligne de journal (ou un compteur) quand le libellé vient de `Mailpit-Label`, avec le libellé du jeton du relais ([D23](001-01-decisions-architecture.md)), si rien de tel n'existe encore (à vérifier). Seuls des jetons de vrais relais peuvent y apparaître : le jeton `contrat` n'existe plus depuis la recette du dernier palier de [8.2](008-02-bascule-progressive-par-domaine.md) ;
   - relais : la constante passe à `relay-label`, avec les règles de `Mailpit-Label` (R-API-02) : sur le message et le ping, jamais sur les pièces, absent si `RELAY_LABEL` est vide, CR et LF retirés. Le test du client et celui du ping vérifient le nouvel en-tête ;
   - déploiement ordinaire en préproduction puis en production ([7.1](007-01-application-configuration-et-deploiement.md)), suivi du script de rejeu de [8.3](008-03-recette-de-bout-en-bout.md). La page Statut montre `elixir-prod` « Connecté », et `relay_label` est rempli sur les nouveaux mails ;
   - `contract/relay-client.md` et EC-08 du registre sont mis à jour : « le relais envoie `Relay-Label` depuis ce déploiement ».
2. **Annonce à J-7** (R9) : modèle de [1.7](001-07-strategie-de-bascule-et-communication.md), adressé surtout à A4 et aux contributeurs. Contenu :
   - chemins `v2/…` remontés à la racine ;
   - PR ouvertes à fusionner ou à refaire ;
   - scripts et commandes à adapter (`v2/bin/build-image` devient `bin/build-image`) ;
   - rien ne change pour A1, A2 et A3 ;
   - code V1 lisible à `v1-final`.

   Le journal R11 est ouvert, et la liste des contrôles requis par la protection de branche y est relevée.
3. **Branche de retrait, en quatre commits**, ouverte après la pose de `v1-final` (point 9). Les commits 1, 3 et 4 laissent `mix ci` vert en local ; le commit 2, déplacement pur, peut casser des chemins que le commit 3 répare. La CI de la branche doit être verte sur le dernier commit :
   1. **Retrait de la V1** :
      - `git rm -r api relay` ;
      - dans `tests.yml`, les jobs `api` et `relay` partent, `sdk` reste ;
      - dans `v2/` et `v2.yml`, tout l'outillage V1 listé plus haut part ;
      - banc `v2/postfix/banc/` : ses conteneurs Mailpit, laissés par [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), partent ici avec leurs deux derniers usages, la capture directe du corpus et l'intégration de `import-mailpit`. Les services Postfix et relais des jobs `v2-postfix` et `v2-relay-e2e` restent.

      Restent, figés : rapports de parité (`v2/contract/parity/rapport-jalon-4.md`), rapports du corpus (`rapport-postfix.md`, `rapport-jalon-8.md`), corpus (avec ses `expected/v1/`) et `tools/lint`, `bench/inject`, fixtures de l'oracle de troncature, rapport de reprise. Les blocs `<!-- v1:début -->` de [9.2](009-02-readme-et-documentation-de-reference.md) sont supprimés ;
   2. **Déplacement pur**, sans aucune modification de contenu : `git mv` de `v2/api`, `v2/relay`, `v2/postfix`, `v2/contract`, `v2/bin`, `v2/.tool-versions` et `v2/README.md` vers la racine. `v2/` disparaît ;
   3. **Réécriture des chemins** :
      - CI : `version-file`, `working-directory`, `hashFiles` (cache froid une fois) ;
      - `bin/build-image`, contextes des Containerfiles ;
      - `contract/suite` : `../../../sdk` devient `../../sdk` dans `sdk-e2e` ;
      - documentation : liens relatifs et marques `<!-- source: … -->` de [9.1](009-01-tutoriel-d-installation-v2.md), un `../` de moins ;
   4. **Workflow unique** : les jobs de `v2.yml` rejoignent `tests.yml` (« Tests »), et `v2.yml` est supprimé.
      - Les éventuels filtres de chemins `v2/**` sont retirés, sinon ces jobs ne se lanceraient plus. [1.6](001-06-socle-elixir-et-ci.md) n'en met pas sur les jobs requis : on vérifie qu'il n'en reste aucun.
      - Noms proposés : sans le préfixe `v2-` (`api`, `relay`, `relay-e2e`, `postfix`, `contract`, `images`, `docs`…), avec des noms affichés en français.
      - La décision est écrite dans la PR.
4. **Fusion** par commit de fusion, **jamais** en squash ni en rebase (réglage du dépôt à vérifier). Un squash ferait de `api/README.md` V2 une modification du fichier V1 et casserait `git log --follow`. Avant de fusionner, sur la branche : `git log --follow --oneline -- api/mix.exs | tail -3` montre des commits antérieurs au déplacement (idem pour `relay/mix.exs`, `contract/ecarts.md` et `postfix/main.cf`).
5. **Protection de branche** mise à jour dans la même fenêtre que la fusion : anciens contrôles retirés, nouveaux noms ajoutés, `sdk` (Node 22 et 24) toujours requis. La liste après la fusion est relevée au journal.
6. **Contrôles du dépôt** après la fusion :
   - `git ls-files '*.php' '**/composer.json' '**/composer.lock'` est vide ;
   - `git grep -n 'v2/' -- . ':!roadmap'` ne trouve que la liste d'exceptions écrite dans la PR : rapports figés, registre, notes historiques ;
   - `git grep -niw mailpit -- . ':!roadmap'` ne trouve que les lignes autorisées par [9.1](009-01-tutoriel-d-installation-v2.md), [9.2](009-02-readme-et-documentation-de-reference.md) et [9.3](009-03-sdk-et-utilisateurs.md), plus les rapports figés, le corpus, le registre et les URL du dépôt GitHub `4uruanna/mailpit` ;
   - plus aucune marque `v1:début` ;
   - liens publics de `docs/liens-publics.txt` présents dans `api/README.md`.
7. **Release 2.0.0** :
   - `version: "2.0.0"` dans `api/mix.exs` et `relay/mix.exs`, ce qui donne le User-Agent `amnesic-relay/2.0.0` ;
   - images reconstruites depuis l'arborescence finale par `bin/build-image`, livrées comme d'habitude (`podman save`, `scp`, `podman load`, [3.9](003-09-release-proxy-tls-et-preproduction.md), [7.1](007-01-application-configuration-et-deploiement.md)) ;
   - préproduction, puis production dans un créneau (R10). Aucune migration attendue : si `amnesic-api migrate` en annonce une, on s'arrête ;
   - recette comme en [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) : script de rejeu de [8.3](008-03-recette-de-bout-en-bout.md) (`relay/test/recette/run`) vert, page Statut, sonde `swaks` lue par `wait` avec le jeton `mpt_` de l'organisation de test. Le projet `production` de la suite de contrat n'est pas rejoué : son jeton `contrat` n'a existé que pendant les recettes de [6.4](006-04-recette-de-preproduction.md), [6.5](006-05-bascule-de-production.md) et [8.2](008-02-bascule-progressive-par-domaine.md). Le contrat `/v1` du commit déployé est prouvé par la suite complète en CI (job `contract-phoenix`, renommé au commit 4) ;
   - retour arrière (R2) : images `:previous`, qui ne diffèrent que par la version et l'arborescence.
8. **Alias `Mailpit-Label`** : décision écrite au journal et dans [D18](001-01-decisions-architecture.md).
   - **Recommandation : retrait**, dans la release 2.0.0, si trois conditions sont réunies :
     - aucun `Mailpit-Label` reçu depuis 7 jours (trace du point 1) ;
     - l'image `:previous` du relais envoie déjà `Relay-Label`, ce qui est vrai si le point 1 a été déployé avant ;
     - aucun relais tiers connu.
   - Sinon, l'alias est gardé et son retrait passe en dette ([9.5](009-05-bilan-et-suites.md)).
   - Retrait : `from_conn/1` ne lit plus que `Relay-Label`. Les cas de contrat « `Mailpit-Label` seul » deviennent « libellé absent ». EC-08 reçoit son état final dans `contract/ecarts.md`.
9. **Étiquettes** :
   - `v1-final`, annotée, posée avant d'ouvrir la branche de retrait, sur le commit de `v2-jalon-8` : dernier état complet de la V1 (code PHP, `docs/mailpit/`), déjà cité par [9.1](009-01-tutoriel-d-installation-v2.md) et [9.2](009-02-readme-et-documentation-de-reference.md). Avant la pose, `git diff --stat v2-jalon-8 -- api relay ':!*.md'` est vide : le jalon 9 n'a touché qu'aux liens des README V1 ([9.1](009-01-tutoriel-d-installation-v2.md)), pas au code PHP ;
   - `v2.0.0`, annotée, sur le commit déployé en production, et `v2-jalon-9` sur le même commit (R6) : ni 9.3 ni 9.5 ne déploient ;
   - une release GitHub porte les notes : ce qu'est la V2, renvoi au registre des écarts, SDK inchangé, V1 à `v1-final`, nouveaux chemins.

   Le journal R11 est signé.
10. **Roadmap** : un bandeau en tête de `roadmap/v2/roadmap.md` précise que les liens vers le code V1 valent pour l'étiquette `v1-final`. Les liens de `roadmap/` sont vérifiés une fois contre l'arbre de `v1-final` (`git ls-tree -r v1-final --name-only`), puis exclus du vérificateur de liens courant. Seul `roadmap/v2/bilan.md` ([9.5](009-05-bilan-et-suites.md)), écrit après le retrait, reste vérifié contre l'arborescence courante.

## Comportements à préserver

| V1 ou transition | Après 9.4 | Écart |
|---|---|---|
| Contrat `/v1` servi par Phoenix | Identique ; suite de contrat verte en CI sur le commit déployé, rejeu de 8.3 vert en production | — |
| Libellé reçu par `Mailpit-Label` (EC-08) | `Relay-Label` envoyé ; alias retiré ou gardé selon le point 8 | Voulu ([D18](001-01-decisions-architecture.md)), registre EC-08 |
| User-Agent du relais | `amnesic-relay/2.0.0` | Sans effet : l'API ne le lit pas ([7.6](007-06-worker-et-client-api.md)) |
| Job `sdk` (Node 22 et 24) requis | Gardé tel quel, toujours requis | — |
| Un test sauté fait échouer la CI | Règle gardée dans le workflow unique | — |
| Historique git de `v2/*` | Suivi par `git log --follow` | — |
| Code PHP consultable | À l'étiquette `v1-final` seulement | Voulu ([D19](001-01-decisions-architecture.md)) |

## Tests

- **Portés** : tous les jobs V2 (unitaires, systèmes, conteneurs, contrat Phoenix et lent, corpus, Postfix, bout en bout du relais, `sdk-e2e` avec le dépôt et avec 0.1.0, documentation), verts sur la branche puis sur `main` après la fusion ; job `sdk` inchangé.
- **Nouveaux** :
  - contrôles du point 6, ajoutés au job de documentation ;
  - test de `RelayLabel` réécrit si l'alias est retiré ;
  - test du client du relais pour `Relay-Label` ;
  - `git log --follow` vérifié à la main et noté au journal ;
  - script de rejeu de 8.3 et sonde `swaks` contre la release 2.0.0, en préproduction puis en production.

## Critères d'acceptation

- [ ] Le relais de production envoie `Relay-Label` depuis au moins 7 jours avant la release 2.0.0 ; page Statut correcte.
- [ ] Annonce J-7 envoyée ; journal R11 ouvert et signé.
- [ ] `api/`, `relay/`, `postfix/`, `contract/`, `bin/`, `.tool-versions` et `README.md` sont à la racine ; `v2/` et tout fichier PHP ont disparu.
- [ ] `git log --follow` montre l'historique antérieur au déplacement pour les quatre fichiers du point 4.
- [ ] Un seul workflow ; aucun job PHP ni MySQL ; tous les jobs verts sur `main` ; protection de branche à jour, avec `sdk` requis.
- [ ] Contrôles `git grep` du point 6 conformes à la liste d'exceptions.
- [ ] Release 2.0.0 en production, script de rejeu vert, suite de contrat verte en CI sur son commit, `:previous` disponible.
- [ ] Décision sur l'alias écrite et appliquée ; EC-08 et D18 à jour.
- [ ] `v1-final` pointe sur le commit de `v2-jalon-8` et contient `api/`, `relay/` et `docs/mailpit/` ; `v2.0.0` et `v2-jalon-9` posées ; release GitHub publiée.

## Points d'attention

- **PR ouvertes** sur les chemins `v2/…` : à fusionner ou à fermer avant. Après le déplacement, git suit en général les renommages au rebase, mais pas toujours (à vérifier au cas par cas).
- **Habitudes des exploitants (A4)** : scripts, alias de shell et notes qui citent `v2/`. L'annonce les liste, et la documentation n'a plus qu'un seul chemin.
- **Nom de job réutilisé** : les nouveaux jobs `api` et `relay` portent le nom des jobs PHP. Une protection de branche qui vise l'ancien nom affiché attendrait un contrôle qui n'arrive jamais : on relève la liste avant et après.
- **Ne pas mélanger** le déplacement et des corrections : un fichier modifié pendant le `git mv` peut passer sous le seuil de similarité de git, et son historique se perd.
- **Renommage du dépôt GitHub `mailpit`** : pas ici. Il casserait les URL du README npm si les redirections de GitHub ne tenaient pas (à vérifier). La question est renvoyée à [9.5](009-05-bilan-et-suites.md).
- **`/opt/mailpit-src`** sur le serveur, s'il sert encore au déploiement ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)) : ses chemins changent au prochain `git pull`. À vérifier avant la release 2.0.0.
