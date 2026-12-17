# Étape 2.2 — Domaines acceptés

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.1 — Installation et socle sans envoi](002-01-installation-et-socle-sans-envoi.md) · **Taille** : M

## Objectif

Sur le port d'essai, Postfix accepte pendant la session SMTP toute partie locale des domaines de la base. La base, c'est le domaine de test, un niveau de sous-domaine et les domaines externes des organisations ([D20](001-01-decisions-architecture.md)). Tout le reste est refusé en `550` au `RCPT TO`. Pour une même liste d'adresses, les verdicts de Postfix sont exactement ceux de la regex de production de Mailpit. Cette regex est retirée à la bascule : Postfix devient alors le seul filtre.

## Existant V1

- **Une regex** (DOM-01) : `MP_SMTP_ALLOWED_RECIPIENTS=@test\.mondomaine\.fr$` dans `/etc/mailpit/mailpit.env`, fichier en mode 600, sans guillemets ([Partie 1, étape 3](../../../docs/mailpit/01-podman.md#étape-3--créer-le-fichier-de-configuration-de-mailpit)).
  - Toute partie locale est acceptée : c'est un catch-all.
  - Le refus a lieu pendant la session, après `RCPT TO` : `550` observé ([Partie 8, Phase 4](../../../docs/mailpit/08-tests-relay-api.md)).
  - Chaque changement demande un `systemctl restart mailpit`, donc quelques secondes de coupure.
- **Plusieurs domaines** (DOM-02) :
  - le tutoriel propose `@(([a-z0-9-]+\.)*test\.mondomaine\.fr|fly\.autredomaine\.com)$`, avec des sous-domaines à toute profondeur ([Partie 1, « Plusieurs domaines »](../../../docs/mailpit/01-podman.md#plusieurs-domaines)) ;
  - la production n'en garde qu'un niveau, selon la Proposition 3 de [organisations-equipes-membres.md](../../../docs/propositions/organisations-equipes-membres.md) ([D20](001-01-decisions-architecture.md)) ;
  - les mails vers un sous-domaine sans organisation sont gardés « non attribués ».
- **Variante** : domaine principal `@mondomaine\.fr$` ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md), l.47).
- **MX joker** `*.test`, qui ne couvre pas `test` lui-même ([Partie 2, « Plusieurs domaines : organisations »](../../../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations) ; DNS-02).
- **Dashboard sans lien avec le SMTP** (DOM-03). Attribuer un domaine à une organisation ne suffit pas : il faut le MX et la regex. Les textes qui le disent :
  - [api/README.md, « Brancher un domaine »](../../../api/README.md#brancher-un-domaine) et la ligne de dépannage l.489 ;
  - l'aide de [`organizations.php`](../../../api/templates/organizations.php) (l.40) et de [`organization-settings.php`](../../../api/templates/organization-settings.php) (l.80) ;
  - la Documentation du Dashboard, [`docs-organisations.php`](../../../api/templates/docs-organisations.php) l.34-35 : « jusqu'à Mailpit (enregistrement MX, destinataires acceptés) ». Il est corrigé lui aussi en [2.12](002-12-bascule-documentation-et-observation.md).

  Un domaine fait au plus 253 caractères, en minuscules, avec au moins deux labels. Une organisation a au plus 20 domaines (README, l.715).

## Travail à réaliser

1. **Relever la production.** Copier dans le journal de bascule la ligne `MP_SMTP_ALLOWED_RECIPIENTS` de `/etc/mailpit/mailpit.env` et la comparer aux domaines des organisations (page Organisations du Dashboard). La table du point 2 reproduit exactement la regex relevée. Si celle-ci accepte plusieurs niveaux, on garde ce comportement et [D20](001-01-decisions-architecture.md) est amendée. Les domaines attribués dans le Dashboard mais absents de la regex sont signalés à leur organisation, sans être ajoutés d'office.
2. **Base** : fichier `/etc/postfix/amnesic/domaines-base.regexp`, versionné en gabarit dans `v2/postfix/amnesic/` :
   ```
   /^([a-z0-9-]+\.)?test\.mondomaine\.fr$/   OK
   ```
   - On choisit `regexp:` (POSIX, fourni par le paquet `postfix`) plutôt que `pcre:`, qui demande le paquet `postfix-pcre` en plus.
   - Comparaison sans casse : c'est le défaut des tables `regexp:` (drapeau `i`, voir `man 5 regexp_table`).
   - Variante « domaine principal » : `/^([a-z0-9-]+\.)?mondomaine\.fr$/`.
3. **Domaines externes** : fichier `/etc/postfix/amnesic/domaines-organisations`, une ligne `fly.autredomaine.com OK` par domaine, puis `postmap`.
   - Table indexée `hash:`, ou `lmdb:` si `postconf -m` et `postconf -d default_database_type` l'imposent sur Debian 13 (à vérifier).
   - Le fichier existe même vide : une table absente donnerait `451 4.3.0` pour tous les destinataires (à vérifier).
   - [8.6](008-06-domaines-synchronises.md) reprend ce format tel quel.
4. **Réglages** (`v2/postfix/main.cf`) :
   ```ini
   relay_domains = regexp:/etc/postfix/amnesic/domaines-base.regexp, hash:/etc/postfix/amnesic/domaines-organisations
   relay_recipient_maps =
   relay_domains_reject_code = 550
   # défaut de Debian 13 moins relay_domains (valeur relevée par postconf -d)
   parent_domain_matches_subdomains = …
   ```
   - `relay_recipient_maps` vide : toute partie locale est valide.
   - Le défaut de `parent_domain_matches_subdomains` contient `relay_domains` (à vérifier avec `postconf -d`). Postfix chercherait alors aussi les domaines parents dans la table indexée : `x.fly.autredomaine.com` passerait par `fly.autredomaine.com`. D'où le retrait de `relay_domains` de cette liste.
   - Une table `regexp:` n'est interrogée qu'avec le domaine complet, sans recherche des parents : `a.b.test.mondomaine.fr` reste refusé par la regex. Les tests à deux niveaux le vérifient.
   - `relay_transport` reste au défaut jusqu'à [2.3](002-03-transport-vers-mailpit-et-file.md). Le service `relay` est absent ([2.1](002-01-installation-et-socle-sans-envoi.md)), donc un mail accepté resterait en file : les tests de cette étape s'arrêtent après `RCPT TO`.
5. **Code de rejet : `550`.** La réponse devient `550 5.7.1 <x@gmail.com>: Relay access denied`.
   - C'est la parité avec la recette V1 (Partie 8, Phase 4) et avec les habitudes (« recipient rejected » chez Gmail).
   - Écarté : `554`, défaut de Postfix. Les deux sont des `5xx`, mais tous les textes V1 citent `550`.
   - Relever le texte exact de Mailpit (`swaks --server 127.0.0.1 --port 25 --to x@gmail.com --quit-after RCPT`). La différence de texte va au registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-16, réponses de session SMTP) et dans le message du jalon 2 de [1.7](001-07-strategie-de-bascule-et-communication.md).
6. **Ajouter ou retirer un domaine sans coupure** : modifier la ligne, puis `postmap` et `postfix reload`. Plus besoin de redémarrer Mailpit. La procédure « Ajouter un domaine d'organisation » va dans `v2/postfix/README.md`. Jusqu'à [8.6](008-06-domaines-synchronises.md), c'est un exploitant qui a la main sur le serveur qui s'en charge.
7. **Regex équivalente pour Mailpit.** Le script `v2/postfix/regex-mailpit.sh` lit les deux tables et écrit `@(([a-z0-9-]+\.)?test\.mondomaine\.fr|fly\.autredomaine\.com)$`. Il sert à deux choses :
   - avant [2.12](002-12-bascule-documentation-et-observation.md), vérifier que la regex en service est la même (`diff`) ;
   - au retour arrière, rétablir la regex ([2.11](002-11-procedure-de-retour-arriere.md)).
8. **Décision : `MP_SMTP_ALLOWED_RECIPIENTS` est retiré de Mailpit à la bascule** ([2.12](002-12-bascule-documentation-et-observation.md)), et laissé en commentaire dans `mailpit.env` pour le retour arrière.
   - Garder la regex « en défense en profondeur » transformerait tout écart entre les deux filtres en refus de Mailpit après acceptation par Postfix, donc en rebond ou en mail bloqué ([D8](001-01-decisions-architecture.md)).
   - Jusqu'à la bascule, tout domaine ajouté l'est dans les deux.
9. **Sous-domaine `preprod` réservé** ([2.6](002-06-chaine-de-preproduction.md)). Vérifier qu'aucune organisation n'a `preprod.test.mondomaine.fr` et qu'aucun mail réel n'y arrive (recherche Mailpit sur ce domaine ; syntaxe `to:` à vérifier). Le README interdit de l'attribuer.
10. **Nouveau texte « Brancher un domaine »** : MX, puis ligne dans `domaines-organisations`, `postmap`, `postfix reload`. Il est écrit dans `v2/postfix/README.md`. Sa reprise dans `api/README.md`, dans l'aide des deux gabarits PHP et dans `docs-organisations.php` se fait en [2.12](002-12-bascule-documentation-et-observation.md).

## Comportements à préserver

| V1 (Mailpit) | V2 (Postfix) | Écart |
|---|---|---|
| Toute partie locale acceptée (DOM-01) | `relay_recipient_maps =` | — |
| Refus pendant la session, après `RCPT TO`, en `550` (DOM-01, DOM-04) | `reject_unauth_destination`, `relay_domains_reject_code = 550` | Texte de la réponse différent : EC-16 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| Domaine de test et un niveau de sous-domaine, « non attribués » gardés ([D20](001-01-decisions-architecture.md)) | Table `regexp:` identique à la regex relevée | — |
| Domaines externes à l'identique (DOM-02) | Table indexée, sans les parents | — |
| Changement de domaine = redémarrage de Mailpit | `postmap` et `postfix reload`, sans coupure | Amélioration |
| Domaine du Dashboard sans effet sur le SMTP (DOM-03) | Inchangé jusqu'à [8.6](008-06-domaines-synchronises.md) | — |
| Regex du tutoriel à toute profondeur (`*`) | Non reprise : la doc suit la production ([2.12](002-12-bascule-documentation-et-observation.md)) | Correction de la doc |

## Tests

**Table de vérité**, sur le serveur, en `--quit-after RCPT`. Chaque adresse est envoyée deux fois : au port 25 (Mailpit) et au port 2525 (Postfix). Les verdicts doivent être les mêmes ; seul le texte de refus diffère. Les commandes sont protégées par `${TO:?…}` comme en Partie 8 (piège T-3 : une variable vide fait attendre `swaks` indéfiniment).

| Adresse | Attendu |
|---|---|
| `essai@test.mondomaine.fr`, `ESSAI@Test.MonDomaine.fr`, `postmaster@test.mondomaine.fr` | `250` |
| `essai@acme.test.mondomaine.fr`, `essai@preprod.test.mondomaine.fr` | `250` |
| `essai@a.b.test.mondomaine.fr` (deux niveaux) | `550` |
| `essai@fly.autredomaine.com` | `250` |
| `essai@x.fly.autredomaine.com`, `essai@autredomaine.com` | `550` |
| `essai@mondomaine.fr`, `essai@eviltest.mondomaine.fr`, `essai@test.mondomaine.fr.example.com` | `550` |
| `quelquun@gmail.com` | `550` |

Autres tests :
- **À chaud** : ajout de `autre.autredomaine.com`, puis `postmap` et `postfix reload` → `250` sans redémarrage ; retrait → `550`.
- **Sur le banc** (conteneur Debian 13) : fichier `domaines-organisations.db` retiré → code de réponse relevé (`451 4.3.0` attendu, à vérifier), puis rétabli.
- **Script** : `regex-mailpit.sh` redonne la regex en service (`diff` vide).

La table de vérité est reprise dans la CI de [2.9](002-09-ci-de-la-configuration-postfix.md). Le test depuis Internet est fait en [2.10](002-10-recette-sur-port-d-essai.md).

## Critères d'acceptation

- [ ] Gabarits des deux tables et réglages du point 4 versionnés ; `postconf -n` égal au gabarit sur le serveur.
- [ ] Table de vérité : mêmes verdicts sur les ports 25 et 2525, deux niveaux refusés, sortie notée dans le journal de bascule.
- [ ] Code `550` et texte de Mailpit relevé inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-16).
- [ ] `regex-mailpit.sh` versionné et vérifié ; procédures « Ajouter un domaine d'organisation » et « Brancher un domaine » écrites dans `v2/postfix/README.md`.
- [ ] `preprod.test.mondomaine.fr` n'est attribué à aucune organisation ; contrôle noté.

## Points d'attention

- Entre cette étape et [2.12](002-12-bascule-documentation-et-observation.md), il y a deux filtres à tenir. Un domaine présent dans la table de Postfix mais absent de la regex est accepté par Postfix, puis refusé par Mailpit. Le mail reste alors en file (`soft_bounce`, [2.3](002-03-transport-vers-mailpit-et-file.md)), et l'alerte de [2.8](002-08-supervision-de-la-file.md) le signale.
- Domaines internationalisés : `[a-z0-9-]` n'accepte que la forme ASCII (`xn--…`). Une adresse en UTF-8 envoyée avec `SMTPUTF8` est refusée, comme par la regex de Mailpit (à vérifier en [2.7](002-07-corpus-a-travers-postfix.md)).
- Un domaine retiré par erreur fait refuser ses mails en `550` : l'expéditeur ne réessaie pas. Garder la version précédente des tables (`.bak`) avant chaque modification.
