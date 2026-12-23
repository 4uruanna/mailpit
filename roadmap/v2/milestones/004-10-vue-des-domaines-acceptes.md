# Étape 4.10 — Vue des domaines acceptés

> **Jalon** : [Jalon 4 — API Phoenix : routes du relais et des développeurs](004-api-phoenix-routes.md) · **Dépend de** : [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) (rôle `postfix`), essai E8 de [1.2](001-02-essais-de-faisabilite.md) ; [3.9](003-09-release-proxy-tls-et-preproduction.md) pour le contrôle en préproduction · **Taille** : S

## Objectif

Une migration de l'API crée la vue `postfix_accepted_domains`. Postfix la lit en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), par `proxy:pgsql:`, pour accepter les domaines déclarés par les organisations en plus de sa base statique ([D20](001-01-decisions-architecture.md)) :
- une seule colonne, `domain`, et une ligne pour chaque domaine déclaré ;
- les lignes utiles à Postfix sont les domaines externes et les sous-domaines à deux niveaux de la base (EC-22) ;
- lecture par le seul rôle `postfix`, sur cette seule vue ;
- un ajout ou un retrait dans le Dashboard se voit dès la connexion SMTP suivante (EC-21).

Le contrat `/v1` ne change pas ([D2](001-01-decisions-architecture.md)) : aucune route n'est ajoutée. La route `GET /v1/relay/domains` de la première version de la roadmap est abandonnée ; Phoenix y répond `404`, comme à toute route inconnue. Cette étape ne touche pas à Postfix.

## Existant V1

- **Domaines des organisations** : table `mailpit_organization_domains` ([`schema.sql`](../../../api/sql/schema.sql), l.120). `domain` est la clé primaire, « en minuscules », 253 caractères au plus ; l'organisation est en `ON DELETE CASCADE`. Un domaine n'appartient qu'à une organisation, qui en a 20 au plus (`MAX_DOMAINS`) et toujours au moins un ([README](../../../api/README.md), l.715).
- **Forme** : [`Domain.php`](../../../api/src/Mailpit/Domain.php) met en minuscules, retire un `@` devant et un point final, puis exige au moins deux labels `[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?` et 253 caractères au plus. Aucune conversion IDN : un nom accentué est refusé, seule la forme ASCII `xn--…` passe, telle quelle.
- **Aucun lien avec le SMTP** (DOM-03) : Mailpit ne lit pas cette table. Chaque domaine est saisi deux fois, dans le Dashboard puis dans la regex `MP_SMTP_ALLOWED_RECIPIENTS`, suivie d'un redémarrage de Mailpit ([README, « Brancher un domaine »](../../../api/README.md#brancher-un-domaine)). La regex de production n'accepte qu'un niveau de sous-domaine du domaine de test (DOM-02).
- **Côté V2, déjà fixé** :
  - [3.4](003-04-schema-postgresql.md) crée `organization_domains` (`domain` en `COLLATE "C"`, clé primaire) et laisse la vue à cette étape ;
  - [3.3](003-03-objets-valeur-et-parseurs.md) porte `Amnesic.Mail.Domain.parse/1`, avec les règles de `Domain.php` ;
  - [2.4](002-04-serveur-postgresql.md) crée le rôle `postfix` (authentification `peer`), qui ne se connecte qu'à la base `amnesic`. La vue n'existe pas encore : le droit de lecture est donné ici ;
  - [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) fixe la requête de Postfix, `SELECT 'OK' FROM postfix_accepted_domains WHERE domain = '%s'`, interrogée après la table `regexp:` de la base statique.

## Travail à réaliser

1. **Contenu : tous les domaines déclarés.** Migration `CreatePostfixAcceptedDomains` dans `v2/api/priv/repo/migrations/` :
   ```sql
   CREATE VIEW postfix_accepted_domains AS
     SELECT domain FROM organization_domains;
   ```
   - Les domaines que la base statique couvre déjà (domaine de test, un niveau de sous-domaine) y figurent aussi. C'est sans effet : Postfix interroge la table `regexp:` d'abord, et les deux répondent `OK` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)). Les lignes qui changent un verdict sont les domaines externes et les sous-domaines à deux niveaux (EC-22).
   - Écarté : ne rendre que les domaines non couverts par la base, comme la route de la première version. Il faudrait une copie de la base dans la configuration de l'API, à garder égale à la regex de Postfix, sans qu'aucun verdict change.
   - Ni `DISTINCT` ni tri : la clé primaire garantit l'unicité, et Postfix lit une ligne au plus.
   - Pas de `security_invoker` : la vue s'exécute avec les droits de son propriétaire, `amnesic_owner`, qui lance les migrations ([2.4](002-04-serveur-postgresql.md)). Le rôle `postfix` n'a donc aucun droit sur `organization_domains`.

   Le SQL de la vue et de son droit (point 3) est rangé dans `v2/api/priv/repo/sql/postfix_accepted_domains.sql` (nom proposé), lu par la migration. Le banc de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et la CI de [8.9](008-09-ci-de-la-configuration-postfix.md) chargent ce même fichier, après une table `organization_domains` réduite à sa colonne `domain`.
2. **Forme garantie à l'écriture.** La vue rend les valeurs telles quelles, sans `lower()` ni conversion : une fonction sur la colonne empêcherait l'usage de l'index.
   - Toutes les écritures passent par `Amnesic.Mail.Domain.parse/1`, dans `Amnesic.Organizations` ([5.6](005-06-organisations-domaines-et-membres.md)).
   - La même migration ajoute une contrainte, filet contre une écriture en SQL direct ou une reprise ([6.2](006-02-reprise-des-donnees.md)) :
     ```sql
     ALTER TABLE organization_domains ADD CONSTRAINT organization_domains_domain_form CHECK (
       octet_length(domain) <= 253
       AND domain ~ '^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$');
     ```
     C'est la regex de `Domain.php` : minuscules ASCII, pas de point au début ni à la fin, pas d'accent. Si [3.4](003-04-schema-postgresql.md) pose déjà une contrainte équivalente, on la garde et on n'en ajoute pas.
   - IDN : la V1 ne convertit rien, la V2 non plus. Un nom accentué reste refusé à la saisie ; sa forme `xn--…` est stockée et lue telle quelle. Ce que Postfix reçoit pour une adresse accentuée est vérifié en [8.7](008-07-corpus-a-travers-postfix.md).
   - Aucune ligne ne commence par un point : les recherches de parents de Postfix (`.autredomaine.fr`) ne trouvent jamais rien ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), point 5).
3. **Droits**, dans la même migration :
   ```sql
   REVOKE ALL ON postfix_accepted_domains FROM PUBLIC;
   GRANT SELECT ON postfix_accepted_domains TO postfix;
   ```
   - Le `GRANT` est fait sans condition, sans bloc `DO` : si le rôle `postfix` manque, la migration échoue. Elle lit d'abord `pg_roles` pour s'arrêter avec un message qui renvoie à [2.4](002-04-serveur-postgresql.md). Le rôle existe partout avant les migrations : sur la machine, `init-db` de 2.4 le crée ; en CI ([1.6](001-06-socle-elixir-et-ci.md), `contract-phoenix` de [4.1](004-01-authentification-du-relais.md)) et dans le PostgreSQL du poste, il est créé en `NOLOGIN` ; le job `v2-images` ([3.7](003-07-commandes-de-release.md), rôles réels) et la CI de [8.9](008-09-ci-de-la-configuration-postfix.md) passent par `init-db`. Écarté : un octroi conditionnel, qui laisserait passer une base sans droit.
   - Le rôle est commun au cluster : la vue et le droit existent aussi dans `amnesic_preprod`, mais `postfix` ne peut pas s'y connecter ([2.4](002-04-serveur-postgresql.md)).
   - `down` supprime la vue et la contrainte.
   - `CREATE OR REPLACE VIEW` garde le droit ; `DROP VIEW` le perd. Une migration future qui supprime et recrée la vue redonne le droit dans le même fichier. Un test le garde (§ Tests).
   - Sauvegarde et restauration de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md) : `pg_dump` garde la vue et son droit, à condition de ne pas restaurer avec `--no-privileges` (à vérifier dans le script de 3.8).
4. **Requête de Postfix et index.**
   - Postfix met le domaine en minuscules avant la requête (à vérifier, E8). Si E8 montre le contraire, [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) écrit `domain = lower('%s')`, jamais `lower(domain) = …`, que l'index ne sert plus.
   - La vue est dépliée par le planificateur : la comparaison passe par l'index de la clé primaire, en `COLLATE "C"`, octet par octet. Le plan (`EXPLAIN` après `ANALYZE`, 10 000 domaines générés) est noté dans le README de `v2/api`.
5. **Ajout et retrait.** La vue n'a ni copie ni cache :
   - un domaine ajouté est visible au commit de la transaction du Dashboard, un domaine retiré disparaît au commit ;
   - la suppression d'une organisation retire ses domaines par la cascade de [3.4](003-04-schema-postgresql.md) ;
   - `proxymap` ne garde aucun résultat entre deux requêtes (à vérifier, E8). `smtpd` garde les siens d'une session à l'autre, sauf avec `max_use=1` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), point 4). Postfix voit donc le changement à la connexion SMTP suivante (EC-21).
6. **Garde-fous**, repris de la première version et adaptés à une lecture directe :
   - la base statique ne dépend jamais de la vue ni de PostgreSQL. Une vue vide ne fait refuser que des domaines d'organisation, jamais le domaine de test ni ses sous-domaines à un niveau ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), ordre des tables) ;
   - vue illisible, droit retiré ou PostgreSQL arrêté : réponse temporaire `451 4.3.0 <adresse>: Temporary lookup failure`, jamais de `5xx` ([D8](001-01-decisions-architecture.md)) ;
   - les « retraits bornés » de la première version sont écartés : un retrait est voulu immédiat (EC-21). Les confirmations de retrait d'un domaine et de suppression d'une organisation de [5.6](005-06-organisations-domaines-et-membres.md) préviennent d'un refus possible en `550`, avant comme après le jalon 9. L'aide des domaines, changée au jalon 9 par [9.6](009-06-documentation-de-la-reception.md), annonce alors l'acceptation dès l'ajout et le refus dès le retrait. Les confirmations passent par `dashboard.js` : sans JavaScript, seule l'aide prévient.
7. **Documentation** : README de `v2/api`, section « Domaines lus par Postfix » : définition de la vue, droit, contrainte, plan d'exécution et règle « recréer la vue, c'est redonner le droit ». Le registre de [1.3](001-03-specification-du-contrat-v1.md) n'a rien à ajouter : EC-21 et EC-22 y sont déjà.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Domaine du Dashboard sans effet sur la réception (DOM-03) | Lu par Postfix dans la vue, dès la connexion SMTP suivante, après la bascule de la réception ([9.3](009-03-bascule-de-production.md)) | EC-21 |
| Deux niveaux refusés (DOM-02) | Acceptés s'ils sont déclarés par une organisation | EC-22 |
| Domaine de test et un niveau de sous-domaine acceptés, « non attribués » gardés | Base statique de Postfix, indépendante de la vue | — |
| Domaine en minuscules, deux labels, 253 caractères, forme ASCII | Identique, plus la contrainte du point 2 | — |
| 20 domaines par organisation, un domaine pour une seule organisation | Inchangé (validation de l'API, clé primaire) | — |
| Aucune route des domaines | Aucune route : `404` comme toute route inconnue | — |

## Tests

- **Contenu** (`DataCase`, `v2/api`) :
  - jeu vide → vue vide ;
  - une organisation avec `test.mondomaine.fr`, `acme.test.mondomaine.fr`, `a.b.test.mondomaine.fr`, `autredomaine.fr` et `xn--caf-dma.example` → ces cinq lignes, une fois chacune ;
  - domaine retiré → absent ; organisation supprimée → tous ses domaines absents ;
  - domaine ajouté dans une transaction non validée → invisible d'une autre connexion, visible après le commit (`RealDbCase`).
- **Forme** : en SQL direct, la contrainte refuse `Autredomaine.fr`, `autredomaine.fr.`, `.autredomaine.fr`, `café.fr`, `localhost`, `a_b.fr` et un nom de 254 octets ; elle accepte `xn--caf-dma.fr` et un nom de 253 octets. `Amnesic.Mail.Domain.parse/1` rend les mêmes verdicts, sauf la normalisation (`Autredomaine.fr` → `autredomaine.fr`).
- **Droits** (`RealDbCase`, `SET ROLE postfix`) :
  - `SELECT` sur la vue → lignes ;
  - `SELECT` sur `organization_domains`, `messages` ou `relay_tokens` → refusé ; `INSERT` dans la vue → refusé ;
  - introspection : sur toutes les tables, vues et séquences du schéma, `has_table_privilege('postfix', …, 'SELECT')` n'est vrai que pour la vue, et aucun droit d'écriture n'existe ;
  - la vue n'a pas l'option `security_invoker`.
- **Migrations** : `rollback` puis `migrate` → vue, contrainte et droit revenus ; rôle `postfix` absent → échec avec le message attendu ; un contrôle `grep` des migrations refuse un `DROP VIEW postfix_accepted_domains` sans `GRANT` dans le même fichier.
- **Requête de Postfix** : la requête exacte, lue dans le gabarit `domaines-organisations.cf` de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) dès qu'il est versionné (recopiée dans le test d'ici là), `%s` remplacé : `autredomaine.fr` → `OK`, `gmail.com` → aucune ligne. `EXPLAIN` sur 10 000 domaines : parcours d'index sur la clé primaire, jamais `Seq Scan`.
- **Route abandonnée** : `404` JSON, vérifié par la table de routage de [4.11](004-11-compatibilite-sdk-et-parite.md).
- **Verdicts SMTP** : hors de cette étape, sur le banc de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et en CI en [8.9](008-09-ci-de-la-configuration-postfix.md).

## Critères d'acceptation

- [ ] Sur une base vide, la migration crée la vue, sa contrainte et son droit ; les tests du § Tests sont verts en CI.
- [ ] `\dp postfix_accepted_domains` : `postfix` n'a que `r` sur la vue, et rien ailleurs (aucune autre table ni séquence) ; `*_app` garde les privilèges par défaut de [2.4](002-04-serveur-postgresql.md), qui valent aussi pour les vues.
- [ ] Le plan d'exécution de la requête de Postfix est un parcours d'index ; il est noté dans le README de `v2/api`, avec la section du point 7.
- [ ] Sur la machine, une fois la préproduction mise à jour ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 1) : dans `amnesic_preprod`, `has_table_privilege('postfix', 'postfix_accepted_domains', 'SELECT')` est vrai, et faux pour `organization_domains`. La lecture par `sudo -u postfix` dans `amnesic` se fait en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).
- [ ] Le fichier SQL du point 1 est versionné, prêt pour le banc de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).

## Points d'attention

- **Aucun effet avant la bascule de la réception.** Jusqu'à [9.3](009-03-bascule-de-production.md), Mailpit filtre la production avec sa regex ; la vue n'est lue que par Postfix sur le port d'essai ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)). Avant 9.3, 8.2 compare la regex en service et la vue : un domaine de la regex non déclaré serait refusé après la bascule.
- **Retrait immédiat.** Retirer un domaine ou supprimer une organisation fait refuser ses mails en `550` dès la connexion SMTP suivante, et l'expéditeur ne réessaie pas. Un mail déjà accepté n'est pas touché : le contrôle a lieu au `RCPT TO`. Un sous-domaine couvert par la base reste accepté, « non attribué ».
- **Base de production seulement.** Postfix ne lit que `amnesic`. Les domaines déclarés dans le Dashboard de préproduction ne sont pas acceptés ; la préproduction reçoit sur `preprod.test.mondomaine.fr`, couvert par la base ([8.6](008-06-chaine-de-preproduction.md)).
- **Sous-domaines d'un domaine déclaré.** `x.autredomaine.fr` n'est pas accepté grâce à `autredomaine.fr` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), `parent_domain_matches_subdomains`). Chaque sous-domaine se déclare à part, dans la limite de 20 par organisation.
- **Reprise.** La contrainte du point 2 s'applique aux données reprises de MySQL ([6.2](006-02-reprise-des-donnees.md)). Une ligne V1 saisie hors du Dashboard qui ne la passe pas fait échouer la reprise : 6.2 la cherche avant, avec la même regex.
- **Charge.** Quelques dizaines de lignes, une requête par `RCPT TO` hors base, servie par l'index ; `proxymap` garde une connexion pour tous les processus `smtpd`.
- **Noms figés.** `postfix_accepted_domains` et `domain` sont lus par [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et son script `regex-mailpit.sh`. Les changer demande une migration et un changement de Postfix dans la même fenêtre.
