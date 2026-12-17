# Étape 5.10 — Documentation intégrée

> **Jalon** : [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md) · **Dépend de** : [5.1](005-01-gabarit-design-system-et-securite.md), [5.3](005-03-droits-et-perimetre.md), [4.7](004-07-limite-de-requetes.md), [4.9](004-09-attente-wait-et-since.md), [3.2](003-02-https-en-tetes-et-ip-cliente.md) · **Taille** : M

## Objectif

La Documentation du Dashboard est portée en HEEx, page pour page : un sommaire et sept chapitres, aux mêmes URL et ancres que la V1. Ses exemples `curl` visent l'URL réelle de l'instance, en `https://`. Ses chiffres suivent la configuration : limite de requêtes, taille des pièces. Ses textes sont **vrais avec et sans Mailpit** : ils restent justes du jalon 6 au jalon 9, quand Mailpit reçoit encore, et après son retrait ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)). Deux faits changent à la bascule de la réception et ont donc une version pour chaque côté : l'acceptation des domaines ([D20](001-01-decisions-architecture.md)) et la limite de 50 Mo par mail ([D29](001-01-decisions-architecture.md)). La relecture finale, la pose des versions d'après la bascule et le gel des textes ont lieu en [9.6](009-06-documentation-de-la-reception.md).

## Existant V1

- **Routes** ([`Kernel.php`](../../../api/src/Kernel.php), tout compte connecté) :
  - `GET /v1/app/docs` ;
  - `GET /v1/app/docs/{chapter:[a-z-]+}` : slug inconnu → `404` « Chapitre inconnu. » ; `/docs/API` ou `/docs/jetons/creer` ne correspondent à aucune route → `404` « Page introuvable ».
- **Module** [`Documentation.php`](../../../api/src/Dashboard/Documentation.php) :
  - `PARTS` : `dashboard` (« Le Dashboard ») et `api` (« L'API et les tests automatisés ») ;
  - `CHAPTERS` dans l'ordre de lecture : `prise-en-main` (principe, navigation, abonnement, lire), `roles` (roles, actions, fermees), `organisations` (parametres, membres, equipes, renommer, listes), `jetons` (creer, utiliser, limite, duree), `api` (routes, lister, lire, supprimer, erreurs), `attendre` (wait, exemple, conseils), `sdk` (installation, attendre, extraire, methodes). Chacun a un titre, un résumé, une icône et une partie ;
  - fonctions `chapter`, `number`, `path`, `neighbours`, `inPart`.
- **Gabarits** :
  - [`docs.php`](../../../api/templates/docs.php) : en-tête « N chapitres, chacun sur sa page », trois parcours de lecture (`doc-path`), chapitres par partie avec « Chapitre N ». Note de pied : « … voir le fichier `api/README.md` du dépôt… » ;
  - [`docs-chapter.php`](../../../api/templates/docs-chapter.php) :
    - eyebrow « Chapitre N · Partie », bloc « Sur cette page », pager `rel="prev"` / `rel="next"` ;
    - aide `$code` → `<pre class="code-block"><code>…</code></pre>` ;
    - `$api` = `origin` + `base_path` + `/v1` ;
  - un gabarit par chapitre (`docs-prise-en-main.php` … `docs-sdk.php`). Chaque section est rendue `<section class="section prose" id="x" aria-labelledby="x-titre"><h2 id="x-titre">` ;
  - titre de page `Titre · Documentation · Amnesic Mail`.
- **Textes dépendant de la configuration** (`tokens.rate_limit`, 120 par défaut) :
  - [`docs-jetons.php`](../../../api/templates/docs-jetons.php) : « Chaque jeton a droit à **N requêtes toutes les 2 minutes** » ; « reste sous cette limite » si N > 120, « peut l'atteindre » sinon ; « N toutes les 2 minutes au plus pour un jeton » ; pour 0, « Cette instance ne limite pas le nombre de requêtes d'un jeton. » ;
  - [`docs-api.php`](../../../api/templates/docs-api.php) : la ligne `429` n'est présente que si N > 0 ;
  - [`docs-attendre.php`](../../../api/templates/docs-attendre.php) : conseil « Pas plus d'une vérification par seconde », complété selon N.
- **Textes faux sans Mailpit** :

  | Gabarit, section | Texte V1 |
  |---|---|
  | `docs-prise-en-main.php` l.87 (`lire`) | « (il reste dans Mailpit) » |
  | `docs-api.php` l.28 (`routes`) et l.71 (`supprimer`) | « Supprime ce mail (il reste dans Mailpit). », « Il reste dans Mailpit. » |
  | `docs-api.php` l.56 (`lister`) | « `created_at` est l'heure de réception par Mailpit » |
  | `docs-attendre.php` l.24 (`wait`) | « l'API vérifie chaque seconde » (faux avec [D14](001-01-decisions-architecture.md)) |
  | `docs-attendre.php` l.44 (`conseils`) | « `since` est comparé à l'heure du serveur Mailpit » |
  | `docs-sdk.php` l.28 | « `checkpoint()` … à l'heure du serveur Mailpit » |
  | `docs-organisations.php` l.35 (`parametres`) | « jusqu'à Mailpit (enregistrement MX, destinataires acceptés) » |
  | `docs-api.php` l.53, 63, 70 | ID d'exemple `2qGgGUqCw5N3mAOHzyFGoJ` (format Mailpit, [D9](001-01-decisions-architecture.md)) |
  | `docs-prise-en-main.php` l.33 | « le statut du relais » |

- **Tests** :
  - [`NavigationTest`](../../../api/tests/Http/NavigationTest.php) : `testDocumentationShowsTheConfiguredRateLimit` (120, 300, 0), `testDocumentationIsOpenToEveryAccount`, `testEachDocumentationChapterHasItsOwnPage`. Ce dernier vérifie titres, sections, liens internes valides, exemples `'https://api.test/v1/messages?address=qa-inscription@acme.mail.mondomaine.fr&amp;limit=1'`, `…?address=$ADRESSE&amp;since=$DEPUIS&amp;wait=60&amp;limit=1`, `baseUrl: 'https://api.test', // sans /v1`, « Chapitre inconnu. » et les deux `404` ;
  - [`DocumentationTest`](../../../api/tests/Unit/Dashboard/DocumentationTest.php) (3) : gabarit, icône et partie pour chaque chapitre ; numérotation et chaînage ; chemins.

## Travail à réaliser

1. **`AmnesicWeb.Dashboard.Documentation`** :
   - `parts/0` et `chapters/0` en **listes ordonnées** de tuples `{slug, %{title, summary, icon, part, sections: [{id, titre}]}}`. Une map ne garde pas l'ordre de lecture ;
   - `chapter/1`, `number/1`, `path/1,2`, `neighbours/1`, `in_part/1`.

   Titres, résumés, icônes et parcours sont repris mot pour mot. La barre latérale de [5.3](005-03-droits-et-perimetre.md) lit cette liste.
2. **Routes** : `get "/v1/app/docs"` et `get "/v1/app/docs/:chapter"`, dans le pipeline « compte connecté ». Un plug refuse tout slug hors de `\A[a-z-]+\z` avec le `404` « Page introuvable » de [5.1](005-01-gabarit-design-system-et-securite.md), pour garder la différence V1 entre `/docs/API` et `/docs/inconnu`. `/docs/jetons/creer` ne correspond à aucune route.
3. **Gabarits HEEx** : `docs`, `docs_chapter`, et un composant de fonction par chapitre (`AmnesicWeb.Dashboard.DocsHTML`). Ils sont repris balise pour balise :
   - sections `<section class="section prose" id="…" aria-labelledby="…-titre">`, ancres inchangées : des liens externes y pointent ;
   - `<.code_block>` pour `<pre class="code-block"><code>`. Le contenu est échappé par HEEx, jamais `raw/1` ;
   - assigns `api` (`AmnesicWeb.Https.origin/1` de [3.2](003-02-https-en-tetes-et-ip-cliente.md) + `base_path` + `/v1`), `origin`, `rate_limit`, `max_attachment_size`.
4. **Textes selon la limite de requêtes** : `API_TOKEN_RATE_LIMIT` ([3.1](003-01-projet-configuration-et-journal.md)), mêmes seuils (0, ≤ 120, > 120) et mêmes phrases. Le texte de `429` est celui de [4.7](004-07-limite-de-requetes.md) : un test compare les deux.
5. **Textes neutres** (proposition, relue et figée en [9.6](009-06-documentation-de-la-reception.md)) :

   | Section | V2 |
   |---|---|
   | `prise-en-main#lire`, `api#routes`, `api#supprimer` | « Supprime ce mail pour tous ceux qui le voient. Une copie brute reste au plus 7 jours sur le serveur de réception. » (durée confirmée en 9.6) |
   | `api#lister` | « `created_at` est l'heure à laquelle le serveur de réception a reçu le mail » |
   | `attendre#wait` | « dès qu'il est enregistré : l'API est prévenue de son arrivée, et revérifie d'elle-même toutes les 5 secondes » au lieu de « l'API vérifie chaque seconde » ([D14](001-01-decisions-architecture.md), EC-13 ; durée du repli tirée de la constante de [4.9](004-09-attente-wait-et-since.md)) |
   | `attendre#conseils`, `sdk` | « à l'heure du serveur de réception » |
   | `organisations#parametres`, jusqu'au jalon 9 | « … ses mails doivent aussi arriver jusqu'au serveur de réception (enregistrement MX, domaine accepté par le serveur). Demandez-le à l'administrateur du serveur. » |
   | `organisations#parametres`, à partir du jalon 9 (posé par 9.6) | « Un domaine ajouté dans le Dashboard est accepté par le serveur de réception dès son ajout : il lui faut seulement un enregistrement MX vers le serveur. Dès son retrait, ses mails sont refusés, sauf pour un sous-domaine direct du domaine de test. » (même fait que l'aide de [5.6](005-06-organisations-domaines-et-membres.md)) |
   | `prise-en-main` l.33 | « le statut des relais » ([5.9](005-09-utilisateurs-et-page-statut.md)) |
   | note de pied de `docs` | « voir le README de l'API dans le dépôt », sans chemin : `v2/api/README.md`, réécrit en [10.2](010-02-readme-et-documentation-de-reference.md) et déplacé à la racine en [10.4](010-04-retrait-du-code-v1.md) |

   Les conseils au client restent : « Pas plus d'une vérification par seconde » (`attendre#conseils`) et le rythme du SDK (`jetons#limite`) décrivent les requêtes du client (`pollInterval` de 1000 ms), pas l'attente côté serveur.

   L'ID d'exemple est rangé dans une seule constante `@example_message_id`. Il garde la valeur V1 jusqu'à [9.6](009-06-documentation-de-la-reception.md), qui le remplace par un ID au format de [D9](001-01-decisions-architecture.md). Les deux formats passent l'expression V1 des ID.
6. **Limites publiées**, sans nouvelle section, donc sans nouvelle ancre :
   - nouveau paragraphe dans `prise-en-main#principe` : « Un mail de plus de 50 Mo est refusé par le serveur de réception : l'expéditeur reçoit une erreur, aucun mail n'apparaît. » C'est la limite `message_size_limit` de Postfix ([D29](001-01-decisions-architecture.md), [8.5](008-05-limites-et-protections.md), refus `552` de EC-16). Avant le jalon 9, Mailpit n'a aucune limite configurée (SMTP-06 de l'inventaire 06) : la phrase serait fausse. Elle est écrite et testée ici, mais rendue seulement à partir de 9.6, comme la seconde version de `organisations#parametres` : même réglage `:reception_postfix` qu'en [5.6](005-06-organisations-domaines-et-membres.md), `false` jusque-là. Le README de la réception, réécrit en 9.6, publie le même fait avec le même chiffre ;
   - dans `api#lire` : « Une pièce jointe de plus de … est listée avec `"status": "too_large"`, sans son contenu. » C'est la forme fixée en [4.3](004-03-enregistrement-idempotent.md) et [4.4](004-04-reception-des-pieces.md) et rendue par [4.8](004-08-routes-developpeurs.md). La valeur vient de `API_MAX_ATTACHMENT_SIZE`, formatée par `AmnesicWeb.Format.bytes/1` : en préproduction, la valeur de production relevée en [1.5](001-05-corpus-mime-de-reference.md) ([3.9](003-09-release-proxy-tls-et-preproduction.md)), jamais le défaut de 8 Mio. Elle est vraie des deux côtés de la bascule.
7. **Titre de page** `Titre · Documentation · Amnesic Mail` et fil d'Ariane « Documentation › Titre », par les assigns de [5.1](005-01-gabarit-design-system-et-securite.md).

## Comportements à préserver

| Contrat V1 | V2 | Écart au registre de [1.3](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| URL, slugs, ordre, numéros, ancres, titres, pager | Identiques | — |
| Ouverte à tout compte connecté | Identique | — |
| `/docs/inconnu` → « Chapitre inconnu. » ; `/docs/API`, `/docs/jetons/creer` → « Page introuvable » | Identique | — |
| Exemples à l'URL de l'instance, en `https://`, `base_path` compris | Identique, origine par le proxy de confiance | — (cas OVH Perso obsolète, [3.2](003-02-https-en-tetes-et-ip-cliente.md)) |
| Phrases de limite selon `tokens.rate_limit` | Identiques selon `API_TOKEN_RATE_LIMIT` | — |
| Textes citant Mailpit, « chaque seconde » | Textes neutres ; réveil immédiat et repli de 5 s | EC-26 ([D18](001-01-decisions-architecture.md)) ; EC-13 ([D14](001-01-decisions-architecture.md)) |
| Aucune limite de taille publiée | Taille des pièces publiée ; 50 Mo par mail publiés à partir du jalon 9 | EC-26 (ajout) ; la limite de 50 Mo elle-même : EC-16 |
| Note vers `api/README.md` | Vers le README de l'API | EC-26 (texte) |

## Tests

- **Portés** :
  - les trois tests de `NavigationTest` et les trois de `DocumentationTest`. Les exemples sont comparés après décodage des entités : HEEx écrit `'` en `&#39;` (à vérifier), la V1 le laissait tel quel. L'hôte `api.test` est gardé ;
  - `testEachDocumentationChapterHasItsOwnPage` parcourt les liens internes de chaque page : chaque `href="/v1/app/docs/x#y"` doit viser un chapitre et une section existants.
- **Nouveaux** :
  - aucune page `/v1/app/docs*` ne contient « Mailpit » ni « chaque seconde » ; `attendre#wait` cite le repli de 5 s ; la recherche est faite sur le HTML décodé ;
  - `API_BASE_PATH=/mail` → exemples en `https://api.test/mail/v1/…` et liens internes en `/mail/v1/app/docs/…` ;
  - `API_MAX_ATTACHMENT_SIZE` à 8 Mio puis à 2 Mio → la phrase de `api#lire` suit ;
  - versions d'avant et d'après le jalon 9, rendues avec `:reception_postfix` à `false` puis à `true` : « 50 Mo » absent puis présent dans `prise-en-main#principe`, texte de `organisations#parametres` changé, ancres identiques ;
  - le texte `429` de `docs/api` et celui de [4.7](004-07-limite-de-requetes.md) viennent de la même fonction ;
  - test de rendu : aucune balise `<script>` ni attribut `style` ([D13](001-01-decisions-architecture.md), test commun de [5.1](005-01-gabarit-design-system-et-securite.md)).

## Critères d'acceptation

- [ ] Les huit pages répondent `200` à tout compte connecté ; tests portés verts.
- [ ] Comparées à la V1 sur la même base (texte visible, blancs normalisés), elles ne diffèrent que par les lignes des tableaux de textes neutres et de limites.
- [ ] Aucun « Mailpit » dans la Documentation ; la taille des pièces y figure ; la limite de 50 Mo et le texte d'après le jalon 9 sont prêts et testés, non rendus.
- [ ] La liste des textes changés, avec leurs deux versions quand il y en a deux, est transmise à [9.6](009-06-documentation-de-la-reception.md) pour relecture et gel.
- [ ] Au registre de [1.3](001-03-specification-du-contrat-v1.md), EC-26 est à jour et EC-13 cite le texte de `attendre#wait`.

## Points d'attention

- **Vrai avant et après le jalon 9.** Chaque phrase neutre doit rester exacte quand Mailpit reçoit (jalons 6 à 9) comme quand Postfix livre au relais Elixir. « Serveur de réception » couvre les deux. La durée de 7 jours dépend de la rétention de Mailpit, puis de l'archive du relais ([7.8](007-08-refus-archive-et-commandes.md)) : à confirmer en 9.6.
- **50 Mo est une valeur Postfix**, pas une valeur de l'API. Si [D29](001-01-decisions-architecture.md) est amendée en [8.5](008-05-limites-et-protections.md), le texte change aussi. Une recherche de `52428800` et de « 50 Mo » dans le dépôt les relie.
- **Entre la bascule et 9.6.** De [9.3](009-03-bascule-de-production.md) à 9.6, la Documentation garde les versions d'avant : rien de faux (la limite n'est pas publiée, la démarche pour un domaine devient seulement inutile), mais 9.6 doit suivre la bascule de près.
- **Ancres.** Elles sont citées par le SDK, le README et des messages d'aide (`jetons#limite` depuis la page `api`). Un test fige la liste des `{chapitre, section}`.
- **Contenu long en HEEx.** Sept composants de plusieurs centaines de lignes : un fichier `.heex` par chapitre (`embed_templates`) garde la relecture lisible.
- **Interface.** Ce que la relecture des chapitres révèle d'obscur va dans la liste de [5.1](005-01-gabarit-design-system-et-securite.md) pour le jalon 11, pas dans le texte : la Documentation est portée à l'identique, aux tableaux près.
