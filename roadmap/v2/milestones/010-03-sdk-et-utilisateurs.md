# Étape 10.3 — SDK et utilisateurs

> **Jalon** : [Jalon 10 — Documentation, retrait de la V1 et clôture](010-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [10.2](010-02-readme-et-documentation-de-reference.md) (liste des liens publics), [10.4](010-04-retrait-du-code-v1.md) (publication et message, après l'étiquette `v2.0.0`) ; [4.11](004-11-compatibilite-sdk-et-parite.md) (`sdk-e2e`) · **Taille** : S

## Objectif

Prouver que le SDK n'a pas à changer, et publier `amnesic-mail-sdk` 0.1.1. Le texte est neutre (ni Mailpit, ni PHP, ni MySQL) et vrai pour la V2. Seule la constante `VERSION` change dans le code compilé. Les liens du README, publiés et à venir, sont vérifiés en CI. Le message de fin de V2 part vers les publics A1 à A4 (ligne « 10 » de [1.7](001-07-strategie-de-bascule-et-communication.md)).

## Existant V1

- **Paquet 0.1.0** (SDK-20, SDK-22) : [`sdk/package.json`](../../../sdk/package.json).
  - Description : « SDK Node.js typé pour l’API Mailpit : lire, attendre et supprimer les mails de test avec un jeton développeur. »
  - Mots-clés : `mailpit`, `email`, `testing`, `e2e`, `otp`, `sdk`. `homepage` et `repository` visent `github.com/4uruanna/mailpit` (`directory: sdk`).
  - `files: [dist, src]` : les sources TypeScript, donc leurs commentaires, sont publiées. Aucune dépendance d'exécution.
- **Version** : [`src/version.ts`](../../../sdk/src/version.ts) `export const VERSION = '0.1.0'`. Un test vérifie l'égalité avec `package.json`. Le User-Agent est `amnesic-mail-sdk/${VERSION}` ([`http.ts`](../../../sdk/src/http.ts)).
- **[`sdk/README.md`](../../../sdk/README.md)**, figé sur npm avec la 0.1.0 :
  - l.3 : « l'API Mailpit », avec un lien vers `api/README.md` sur GitHub ;
  - l.55 : liens `#jetons-développeurs` et `#motifs--monapp-mailamnesicdev` ;
  - l.78 : exemple de `baseUrl` `https://mondomaine.fr/mailpit-api` et clé PHP `force_https => false` ;
  - l.97 : « date de réception (par Mailpit) » et « horloge du **serveur Mailpit** » (SINCE-05) ;
  - l.134 : « ⚠️ Chaque attente occupe un processus PHP et une connexion MySQL », avec le lien `#attendre-un-mail--wait-et-since` ;
  - l.185 : « il reste dans Mailpit » (DEL-04) ;
  - l.197-210 : commentaires de l'extrait des types (« ID Mailpit », « calculé par Mailpit », « en-tête Mailpit-Label », « réception par Mailpit ») ;
  - « Développer le SDK » cite `api/src/Action/Api/` et le job SDK de `tests.yml` ;
  - « Publier sur npm » : publication manuelle (`npm login`, `npm pack --dry-run`, `npm publish`, double authentification).
- **Commentaires JSDoc** qui citent Mailpit :
  - [`src/types.ts`](../../../sdk/src/types.ts) l.38, 48, 58 (« En-tête `Mailpit-Label` »), 62, 75, 121 (exemple `mailpit-api`), 160, 188 ;
  - [`src/client.ts`](../../../sdk/src/client.ts) l.54, 151, 201.

  Les noms publics (`label`, `createdAt`…) ne citent pas Mailpit : aucun ne change.
- **Tests** : `tests/support/fake-api.ts` reproduit les routes V1. Il diffère du contrat sur des points connus (pas de `429`, pas de `400` sur un motif). [4.11](004-11-compatibilite-sdk-et-parite.md) n'y touche pas ; cette étape ne change que son en-tête (point 8), et l'alignement passe en dette ([10.5](010-05-bilan-et-suites.md)). `sdk-e2e` (suite de contrat) tourne contre Phoenix avec le SDK du dépôt et avec 0.1.0 venu de npm.
- Aucune étiquette git n'existe pour la 0.1.0.

## Travail à réaliser

1. **Preuve que le SDK ne change pas** : `sdk-e2e` vert contre Phoenix avec trois installations, le dépôt, 0.1.0 et 0.1.1 (préversion locale par `npm pack`, puis version publiée). Les exports publics (SDK-21) sont comparés entre 0.1.0 et 0.1.1 sur les `.d.ts` sans commentaires : identiques.
2. **README 0.1.1** (texte seulement) :
   - « API Mailpit » devient « API amnesic » ;
   - l.97 : « réception (par Mailpit) » et « horloge du serveur Mailpit » reprennent les textes neutres retenus en [9.6](009-06-documentation-de-la-reception.md) pour `since` (par exemple « enregistrement par le serveur de réception », [EC-10](001-03-specification-du-contrat-v1.md)), mot pour mot comme le chapitre `sdk` de la documentation intégrée ;
   - l.78 : l'exemple de `baseUrl` devient `https://mondomaine.fr/api` (même forme que `API_BASE_PATH` en [3.1](003-01-projet-configuration-et-journal.md)) et `force_https => false` devient `API_FORCE_HTTPS=false` ;
   - l'encadré ⚠️ PHP et MySQL devient un texte neutre : chaque attente tient une connexion HTTP ouverte jusqu'à 60 s, et la limite de requêtes s'applique, donc pas des dizaines d'attentes en parallèle. Le lien `#attendre-un-mail--wait-et-since` reste ;
   - « il reste dans Mailpit » devient le texte de suppression définitive décidé en 9.6 (« une copie brute reste au plus 7 jours sur le serveur de réception ») ;
   - commentaires de types neutres dans l'extrait des l.197-210, identiques au JSDoc du point 4 ;
   - la phrase « une vérification par seconde au plus » de `pollInterval` reste : elle décrit le SDK, qui ne change pas, et non l'attente côté API ;
   - « Développer le SDK » : `fake-api.ts` renvoie au contrat écrit (`contract/developer.md`) au lieu de `api/src/Action/Api/`, et liste ses différences avec lui (point 8). Le job cité est celui du workflow unique de [10.4](010-04-retrait-du-code-v1.md) ;
   - nouvelle section « Versions » : 0.1.1 = documentation seulement ; même code, même comportement, utile pour qui veut un texte à jour.

   Les liens restent des URL GitHub absolues (`blob/main/api/README.md#…`), lisibles depuis npm. Le nom du dépôt (`4uruanna/mailpit`) y reste : son renommage est renvoyé à [10.5](010-05-bilan-et-suites.md).
3. **`package.json`** :
   - description « SDK Node.js typé pour l’API amnesic : lire, attendre et supprimer les mails de test avec un jeton développeur. » ;
   - mots-clés : `amnesic` remplace `mailpit` ;
   - `version` à `0.1.1`.

   Le reste ne change pas (SDK-20) : `homepage`, `repository`, `license`, `type`, `files`, `engines`, `exports`, `sideEffects`, aucune dépendance d'exécution.
4. **JSDoc de `src/`** : commentaires seulement, sur les lignes listées plus haut. Exemples :
   - « ID du mail : c'est lui qu'attendent `getMessage()` et `deleteMessage()` » ;
   - « Début du texte, calculé à la réception » ;
   - « En-tête de libellé du relais (`RELAY_LABEL`), ou `null` » ;
   - « Enregistrement par le serveur de réception : c'est la date que compare `since` » ;
   - l.121 : exemple `https://mondomaine.fr/api`, comme le README.

   La ligne 75 (« ancien webhook direct ») devient « `null` si l'API n'a pas de corps texte pour ce mail ». Le type `string | null` ne change pas ; quand le relais Elixir envoie `null` ou une chaîne vide est à vérifier contre [7.5](007-05-arbre-mime-pieces-et-apercu.md).
5. **`VERSION`** passe à `'0.1.1'` : le test d'égalité l'impose, et le User-Agent devient `amnesic-mail-sdk/0.1.1`. L'API ne lit pas cet en-tête (à vérifier : aucune règle ne s'en sert dans le contrat).
6. **Preuve du « sans changement de code »** :
   - compiler 0.1.0 (depuis le commit publié, ou depuis l'archive npm) et 0.1.1 avec `tsc -p tsconfig.build.json --removeComments --sourceMap false --declarationMap false` (options à vérifier avec TypeScript 7). Les cartes `.map` sont exclues de la comparaison : [`tsconfig.build.json`](../../../sdk/tsconfig.build.json) les produit, et elles changent dès qu'un commentaire change de nombre de lignes ;
   - `diff -r` des deux sorties : seuls `version.js` et `version.d.ts` diffèrent. Le résultat va dans la PR ;
   - le diff de `src/` ne touche que des commentaires et `version.ts`.
7. **Contrôle des liens dans le job `sdk`** (script `sdk/scripts/check-links.mjs`, nom proposé ; `github-slugger` en dépendance de développement, sans effet sur le paquet) :
   - chaque URL `https://github.com/4uruanna/mailpit/blob/main/<chemin>#<ancre>` ou `tree/main/<chemin>` du README est ramenée au fichier local ;
   - le fichier doit exister, et l'ancre, décodée si elle est encodée (`%C3%A9`), doit être le slug d'un de ses titres, calculé comme GitHub. `#readme` (celui de `homepage`) est une ancre propre à GitHub, acceptée telle quelle ;
   - le script vérifie aussi chaque ligne de `docs/liens-publics.txt` ([10.2](010-02-readme-et-documentation-de-reference.md)), qui garde les liens de 0.1.0 même si le README actuel ne les cite plus ;
   - le job échoue sur un lien cassé. Il tourne à chaque PR, pas seulement quand `sdk/` change, car c'est une réécriture de `api/README.md` qui casserait un lien.
8. **`fake-api.ts`** : son commentaire d'en-tête renvoie au contrat écrit (`contract/developer.md`) au lieu de `api/src/Action/Api/`, et les différences connues avec le contrat sont listées en tête du fichier. Leur alignement complet passe en dette ([10.5](010-05-bilan-et-suites.md)) : il changerait des tests sans rien changer au SDK. Le commentaire décrit `wait` comme le contrat : réveil dès qu'un mail complet arrive, avec une revérification de secours toutes les 5 s ([D14](001-01-decisions-architecture.md), constante de [4.9](004-09-attente-wait-et-since.md), [EC-13](001-03-specification-du-contrat-v1.md)). Il ne promet pas « une vérification par seconde ».
9. **Publication**, après l'étiquette `v2.0.0`, selon la section « Publier sur npm » du README :
   - `npm ci`, `npm run build`, `npm pack --dry-run` ; la liste des fichiers est comparée à celle de 0.1.0 (`npm pack amnesic-mail-sdk@0.1.0`, puis `tar tzf`) ;
   - `npm publish`, avec la double authentification ; pas de `--provenance` : npm ne l'établit que depuis un CI pris en charge, pas depuis un poste ;
   - contrôles : `npm view amnesic-mail-sdk version` donne `0.1.1`, et la page npm montre le nouveau README avec des liens qui fonctionnent ;
   - 0.1.0 n'est **pas** dépréciée : elle fonctionne contre la V2 ;
   - étiquette `sdk-v0.1.1` sur le commit publié (convention nouvelle, écrite dans le README). `sdk-v0.1.0` est posée après coup, si l'on retrouve le commit de la 0.1.0 (à vérifier).
10. **Message de fin de V2** (modèle et canal de signalement de [1.7](001-07-strategie-de-bascule-et-communication.md)), envoyé après `v2.0.0` et la publication :
    - **A1 (SDK, `/v1`)** : contrat inchangé ; écarts visibles listés avec renvoi au registre ; 0.1.1 facultative, documentation seulement ; liens du README toujours valides ;
    - **A2 (Dashboard)** : rien à faire ; renvoi d'un mail par l'exploitant, comme depuis [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) ; la revue de l'interface ([jalon 11](011-revue-de-l-interface-et-du-parcours-utilisateur.md)) sera annoncée à part, et les retours sur les écrans sont déjà les bienvenus par le canal de signalement ;
    - **A3 (expéditeurs)** : rien ne change ;
    - **A4 (exploitants)** : nouveau tutoriel pour la machine à la maison, README à la racine (dont `server/`), fin de l'alias `Mailpit-Label`, étiquettes `v1-final` et `v2.0.0` ;
    - une question ouverte : quelqu'un utilisait-il le webhook de la Partie 6 V1 pour un service tiers ? ([10.1](010-01-tutoriel-d-installation-v2.md)) ;
    - le bilan ([10.5](010-05-bilan-et-suites.md)) suivra.

## Comportements à préserver

| SDK 0.1.0 | 0.1.1 | Écart |
|---|---|---|
| API publique (SDK-21), types, erreurs, relances | Identiques | — |
| Comportement contre l'API | Identique (`sdk-e2e`) | — |
| User-Agent `amnesic-mail-sdk/0.1.0` | `amnesic-mail-sdk/0.1.1` | Voulu ; aucune règle ne le lit |
| Liens du README vers `api/README.md#…` | Mêmes URL, vérifiées en CI | — |
| Description et mots-clés avec Mailpit | Sans Mailpit ni PHP | Voulu ([D18](001-01-decisions-architecture.md)) |
| Publication manuelle, 2FA | Identique | — |
| 0.1.0 utilisable | Utilisable, non dépréciée | — |

Aucun écart du contrat `/v1` : rien à inscrire au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **Portés** : tests Vitest du SDK (Node 22 et 24), dont l'égalité `VERSION`/`package.json` ; `npm pack --dry-run` du job `sdk` ; `sdk-e2e` avec le dépôt et 0.1.0.
- **Nouveaux** :
  - `sdk-e2e` avec 0.1.1, d'abord par une archive locale, puis depuis npm ;
  - script de liens du point 7, avec un cas d'échec volontaire (ancre inconnue) dans ses propres tests ;
  - diff du code compilé sans commentaires (point 6), joint à la PR ;
  - `grep -niw "mailpit\|php\|mysql" sdk/README.md sdk/package.json sdk/src sdk/tests/support` : seules répondent les URL du dépôt (`github.com/4uruanna/mailpit`) et, au besoin, la section « Versions ».

## Critères d'acceptation

- [ ] `sdk-e2e` vert contre Phoenix avec le dépôt, 0.1.0 et 0.1.1.
- [ ] Diff de `dist/` sans commentaires limité à `version.js` et `version.d.ts` ; exports publics identiques.
- [ ] Le README, la description, les mots-clés, le JSDoc et l'en-tête de `fake-api.ts` ne citent plus Mailpit, PHP ni MySQL, hors URL du dépôt.
- [ ] Le script de liens est requis dans le job `sdk` et vérifie le README et `docs/liens-publics.txt`.
- [ ] `npm view amnesic-mail-sdk version` donne `0.1.1` ; liens de la page npm ouverts à la main ; étiquette `sdk-v0.1.1` posée.
- [ ] Message de fin de V2 envoyé à A1–A4, relu avant l'envoi.

## Points d'attention

- **Une version npm ne se republie pas.** Une erreur se corrige par une 0.1.2, jamais par un `npm unpublish`, limité dans le temps et mal vu (délai à vérifier). D'où le `--dry-run` et la comparaison des listes de fichiers.
- **Publier trop tôt.** Avant 10.4, les liens `blob/main/api/README.md#…` mènent au README V1 avec son bandeau : ils fonctionnent, mais le texte n'est plus celui de la V2. C'est pourquoi la publication attend `v2.0.0`.
- **TypeScript 7.** Le compilateur natif peut émettre un JavaScript légèrement différent de celui qui a produit la 0.1.0. On compare donc deux compilations faites avec la **même** version, pas avec l'archive npm (à vérifier).
- **Compte npm** : la publication demande le compte propriétaire et sa double authentification. Le nom du propriétaire et les secrets ne vont jamais dans le dépôt.
- **Ne pas en profiter** pour changer un comportement (par exemple aligner `fake-api.ts` et corriger un test au passage) : toute modification de `src/` hors commentaires et `VERSION` sort du périmètre et attend une 0.2.
- **Coupures de la machine.** L'API est à la maison ([D4](001-01-decisions-architecture.md)) : pendant une coupure, le SDK relance, puis lève `ConnectionError` ou `RequestTimeoutError`, déjà décrites par son README (sections « Erreurs » et « Relances »). Rien à changer dans le SDK ; le message de fin le rappelle à A1 si l'annonce du jalon 6 ne l'a pas fait.
