# Étape 4.10 — Route des domaines acceptés

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [4.1 — Authentification du relais](004-01-authentification-du-relais.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [1.3 — Spécification du contrat V1](001-03-specification-du-contrat-v1.md) · **Taille** : S

## Objectif

`GET /v1/relay/domains` est la seule extension du contrat ([D2](001-01-decisions-architecture.md)). Elle donne au serveur de réception les domaines qu'il doit accepter en plus de sa base statique ([D20](001-01-decisions-architecture.md)). Elle n'existe que dans Phoenix, pour le relais et depuis ses IP, en lecture seule.

La spécification de [1.3](001-03-specification-du-contrat-v1.md) laisse à cette étape la « liste exacte ». Elle est fixée ici :
- `domains` contient les domaines des organisations **non couverts** par la base ;
- un champ `base` rappelle la base telle que l'API la connaît.

[8.6](008-06-domaines-synchronises.md) consomme la route pour générer `/etc/postfix/amnesic/domaines-organisations`. Cette étape ne touche pas à Postfix.

## Existant V1

- **Aucune route équivalente.** Les domaines des organisations (`mailpit_organization_domains`, domaine en minuscules, clé primaire, `Domain::parse` : au moins deux labels) vivent dans la base de l'API. Mailpit ne les connaît pas (DOM-03). Chaque domaine est saisi deux fois : dans le Dashboard, puis dans la regex `MP_SMTP_ALLOWED_RECIPIENTS`.
- **Documentation** : [README, « Brancher un domaine »](../../../api/README.md#brancher-un-domaine) ; [`Domain.php`](../../../api/src/Mailpit/Domain.php) pour la forme d'un domaine.
- **Côté V2, déjà fixé** :
  - [2.2](002-02-domaines-acceptes.md) pose la base `regexp:` (`/^([a-z0-9-]+\.)?test\.mondomaine\.fr$/`, domaine de test et un niveau de sous-domaine) et la table `hash:` des domaines externes, une ligne `domaine OK` ;
  - [1.3](001-03-specification-du-contrat-v1.md) spécifie les codes de la route : `mpt_` → `401`, IP hors liste → `403`, autre méthode → `405` avec `Allow`, `generated_at` en `.mmmZ`, liste en minuscules, triée, sans doublon.

## Travail à réaliser

1. **Configuration** : nouvelle variable obligatoire `API_RELAY_BASE_DOMAINS`, liste de domaines séparés par des virgules. Exemples : `test.mondomaine.fr` en production, `preprod.test.mondomaine.fr` en préproduction. Elle est lue par `Amnesic.Config` ([3.1](003-01-projet-configuration-et-journal.md)) et chaque valeur passe par `Amnesic.Mail.Domain.parse/1` ; une valeur invalide ou une liste vide affichent `[api] configuration invalide : API_RELAY_BASE_DOMAINS …`. Ajouter la variable aux fichiers d'environnement des deux instances ([3.9](003-09-release-proxy-tls-et-preproduction.md)) et à la table des variables du README de `v2/api`.
2. **`Amnesic.Relay.Domains`**, module pur sauf `list/0` :
   - `covered?(domaine, base)` est vrai si le domaine égale un domaine de la base, ou s'il vaut `label <> "." <> base` avec un `label` conforme à `^[a-z0-9-]+$`. C'est exactement la regex de [2.2](002-02-domaines-acceptes.md), et un sous-domaine à deux niveaux n'est donc **pas** couvert ;
   - `list/0` exécute `SELECT domain FROM organization_domains`, retire les domaines couverts, passe en minuscules (déjà vrai à l'écriture), dédoublonne et trie octet par octet (`Enum.sort/1` sur des binaires). Elle rend `%{base: base_triée, domains: liste}`.
3. **Route** `get "/v1/relay/domains"` dans le pipeline `:relay` (`ForceHttps`, `ClientIp`, `IpFilter`, `RelayAuth` de [4.1](004-01-authentification-du-relais.md)), contrôleur `AmnesicWeb.Relay.DomainController.index/2`. Les autres méthodes (`POST`, `DELETE`, `OPTIONS`…) ont déjà `405` + `Allow` par la route attrape-tout de [3.1](003-01-projet-configuration-et-journal.md) ([D25](001-01-decisions-architecture.md)).
4. **Réponse `200`**, par `AmnesicWeb.Json.send/3` :
   ```json
   {"base":["test.mondomaine.fr"],"domains":["a.b.test.mondomaine.fr","autredomaine.fr"],"generated_at":"2026-11-09T14:03:00.123Z"}
   ```
   `generated_at` vient de `Amnesic.Time.api(Amnesic.Clock.now())`. La liste peut être vide (`"domains":[]`) : la route ne décide pas si c'est normal, [8.6](008-06-domaines-synchronises.md) le fait (« retraits bornés »).
5. **Spécification** : mettre à jour `v2/contract/extensions.md` ([1.3](001-03-specification-du-contrat-v1.md)) avec le champ `base`, la règle « non couvert » et l'exemple ci-dessus. Le champ est ajouté : les clés déjà spécifiées ne changent pas.
6. **Jeu de données** de [1.4](001-04-suite-de-contrat-executable.md) (`v2/contract/suite/fixtures/dataset.json`), domaines de l'organisation `test.mondomaine.fr` :
   - `test.mondomaine.fr` et `equipe.test.mondomaine.fr`, tous deux couverts ;
   - `a.b.test.mondomaine.fr`, deux niveaux ;
   - `autredomaine.fr` et `fly.autredomaine.com`, externes.

   `test-config.json` reçoit `relay.base_domains = ["test.mondomaine.fr"]`. L'adaptateur `phoenix` le passe dans `API_RELAY_BASE_DOMAINS` ([4.11](004-11-compatibilite-sdk-et-parite.md)).
7. **Consommateur** : noter dans la description de la route (et pour [8.6](008-06-domaines-synchronises.md)) que :
   - l'URL est toujours en `https://` : en clair, la redirection `301` ferait partir le jeton du relais sans chiffrement ;
   - l'API PHP répond `404` à cette route, et le consommateur doit alors garder la table actuelle ;
   - si `base` diffère de la base `regexp:` du serveur, le consommateur refuse la mise à jour.

## Comportements à préserver

| Contrat | V2 | Écart |
|---|---|---|
| Routes `/v1` de la V1 | Inchangées ; une route de plus, propre à Phoenix | Extension ([D2](001-01-decisions-architecture.md)), « V2 seulement » |
| Codes du relais : `401` pour `mpt_` ou jeton absent, `403` hors IP ; `GET` en clair → `301` | Identiques ([4.1](004-01-authentification-du-relais.md), [3.2](003-02-https-en-tetes-et-ip-cliente.md)) | — |
| `OPTIONS` et autres méthodes | `405` + `Allow` | EC-01 |
| Spécification de 1.3 : `domains`, `generated_at` | Identique, plus `base` | Champ ajouté, à reporter dans `extensions.md` |
| Domaine saisi deux fois (DOM-03) | Inchangé jusqu'à [8.6](008-06-domaines-synchronises.md) | — |

## Tests

- **Unitaires** (`async`) : table de `covered?/2`, avec :
  - `test.mondomaine.fr` et `x.test.mondomaine.fr` couverts ;
  - `a.b.test.mondomaine.fr` non couvert ;
  - `xtest.mondomaine.fr` et `test.mondomaine.fr.autredomaine.fr` non couverts ;
  - `mondomaine.fr` non couvert ;
  - `x_y.test.mondomaine.fr` non couvert, pour rester fidèle à la regex ;
  - plusieurs domaines de base.
- **Contrôleur** (`ConnCase`) :
  - `200` avec la liste attendue du jeu de données, tri octet par octet et `generated_at` égal à l'horloge figée ;
  - `mpt_` → `401` ; jeton du relais depuis une IP hors liste → `403` ; `POST` → `405` avec `Allow` ;
  - deux jetons du relais ([D23](001-01-decisions-architecture.md)) acceptés ;
  - aucune écriture sauf `relay_tokens.last_used_at` (compteur de télémétrie Ecto).
- **Configuration** : `API_RELAY_BASE_DOMAINS` absente, vide ou invalide → la release ne démarre pas (test de `Amnesic.Config.load!/1`).
- **Contrat** : `extensions/relay-domains.test.ts`, `onlyFor('phoenix')`. Contre PHP, le même fichier vérifie le `404` (cas « garder la table »).

## Critères d'acceptation

- [ ] `extensions/relay-domains.test.ts` est vert contre Phoenix dans le job `contract-phoenix`, et le cas `404` est vert contre PHP.
- [ ] Les deux domaines couverts du jeu de données sont absents de `domains`, et `a.b.test.mondomaine.fr` y figure.
- [ ] `v2/contract/extensions.md` décrit `base`, la règle de couverture et le comportement attendu du consommateur.
- [ ] `API_RELAY_BASE_DOMAINS` est réglée sur les deux instances de [3.9](003-09-release-proxy-tls-et-preproduction.md), et `curl` depuis le serveur du relais rend la liste en préproduction.

## Points d'attention

- **Deux copies de la base** : la regex de Postfix et `API_RELAY_BASE_DOMAINS`. Le champ `base` sert à détecter un écart, pas à le corriger : [8.6](008-06-domaines-synchronises.md) refuse la mise à jour et alerte.
- **Sous-domaines à deux niveaux** : ils sont rendus, donc acceptés par Postfix après [8.6](008-06-domaines-synchronises.md) dès qu'une organisation les déclare. C'est la décision proposée ici ; elle est confirmée en 8.6. La V1 de production les refusait (regex à un niveau, DOM-02) : c'est l'écart EC-22 du registre de [1.3](001-03-specification-du-contrat-v1.md), introduit en 8.6.
- **Domaine du Dashboard** : [5.6](005-06-organisations-domaines-et-membres.md) peut réutiliser `covered?/2` pour afficher si un domaine demande une action sur Postfix, plutôt que de dupliquer la regex.
- **Taille** : quelques dizaines de domaines ; aucune pagination ni cache.
