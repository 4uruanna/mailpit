# Étape 8.2 — Domaines acceptés lus dans PostgreSQL

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [8.1 — Installation et socle sans envoi](008-01-installation-et-socle-sans-envoi.md) ; pour le point 4 seulement : [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) (rôle `postfix`), [4.10 — Vue des domaines acceptés](004-10-vue-des-domaines-acceptes.md), essai E8 de [1.2](001-02-essais-de-faisabilite.md) · **Taille** : M

## Objectif

Sur le port d'essai, Postfix accepte pendant la session SMTP toute partie locale des domaines acceptés, et refuse tout le reste en `550` au `RCPT TO`. Les domaines acceptés viennent de deux sources, lues dans cet ordre ([D20](001-01-decisions-architecture.md)) :
- la base statique (domaine de test et un niveau de sous-domaine), dans une table `regexp:` ;
- les domaines déclarés par les organisations, lus dans la base `amnesic` par `proxy:pgsql:` sur la vue `postfix_accepted_domains` de [4.10](004-10-vue-des-domaines-acceptes.md), avec le rôle `postfix` en lecture seule ([2.4](002-04-serveur-postgresql.md)).

Un domaine ajouté ou retiré dans le Dashboard est accepté ou refusé dès la connexion SMTP suivante, sans geste sur Postfix (EC-21, EC-22). Si PostgreSQL ne répond pas, la réponse est temporaire, jamais un refus définitif ([D8](001-01-decisions-architecture.md)). Pour la base statique, les verdicts de Postfix sont exactement ceux de la regex de production de Mailpit.

## Existant V1

- **Une regex** (DOM-01) : `MP_SMTP_ALLOWED_RECIPIENTS=@test\.mondomaine\.fr$` dans `/etc/mailpit/mailpit.env`, fichier en mode 600, sans guillemets ([Partie 1, étape 3](../../../docs/mailpit/01-podman.md#étape-3--créer-le-fichier-de-configuration-de-mailpit)).
  - Toute partie locale est acceptée : c'est un catch-all.
  - Le refus a lieu pendant la session, après `RCPT TO` : `550` observé ([Partie 8, Phase 4](../../../docs/mailpit/08-tests-relay-api.md)).
  - Chaque changement demande un `systemctl restart mailpit`, donc quelques secondes de coupure.
- **Plusieurs domaines** (DOM-02) :
  - le tutoriel propose `@(([a-z0-9-]+\.)*test\.mondomaine\.fr|fly\.autredomaine\.com)$`, avec des sous-domaines à toute profondeur ([Partie 1, « Plusieurs domaines »](../../../docs/mailpit/01-podman.md#plusieurs-domaines)) ;
  - la production n'en garde qu'un niveau, selon la Proposition 3 de [organisations-equipes-membres.md](../../../docs/propositions/organisations-equipes-membres.md) ([D20](001-01-decisions-architecture.md)) ;
  - les mails vers un sous-domaine sans organisation sont gardés « non attribués ».
- **Variante** : domaine principal `@mondomaine\.fr$` ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md), l.47). **MX joker** `*.test`, qui ne couvre pas `test` lui-même ([Partie 2, « Plusieurs domaines : organisations »](../../../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations) ; DNS-02).
- **Dashboard sans lien avec le SMTP** (DOM-03). Seul un super administrateur attribue ou retire un domaine ([README, « Organisations, équipes et listes »](../../../api/README.md#organisations-équipes-et-listes)), et cela ne suffit pas : il faut le MX et la regex. Les textes qui le disent :
  - [api/README.md, « Brancher un domaine »](../../../api/README.md#brancher-un-domaine) et la ligne de dépannage l.489 ;
  - l'aide de [`organizations.php`](../../../api/templates/organizations.php) (l.40) et de [`organization-settings.php`](../../../api/templates/organization-settings.php) (l.80) ;
  - la Documentation du Dashboard, [`docs-organisations.php`](../../../api/templates/docs-organisations.php) l.34-35 : « jusqu'à Mailpit (enregistrement MX, destinataires acceptés) ».

  Un domaine fait au plus 253 caractères, en minuscules, avec au moins deux labels ([`Domain.php`](../../../api/src/Mailpit/Domain.php)). Une organisation a au plus 20 domaines, toujours au moins un, et un domaine n'appartient qu'à une organisation (README, l.715). La table `mailpit_organization_domains` est dans MySQL jusqu'à la reprise de [6.2](006-02-reprise-des-donnees.md), puis dans la base `amnesic`.

## Travail à réaliser

1. **Relever la production.** Copier dans le journal du jalon la ligne `MP_SMTP_ALLOWED_RECIPIENTS` de `/etc/mailpit/mailpit.env` et la comparer aux domaines des organisations (page Organisations du Dashboard ; la vue après [6.2](006-02-reprise-des-donnees.md)).
   - La table du point 3 reproduit exactement la base de la regex relevée. Si celle-ci accepte plusieurs niveaux, on garde ce comportement et [D20](001-01-decisions-architecture.md) est amendée.
   - Un domaine externe de la regex qui n'est déclaré par aucune organisation serait refusé après la bascule : il est signalé, pour être déclaré avant [9.3](009-03-bascule-de-production.md).
   - Un domaine déclaré mais absent de la regex sera accepté à la bascule (EC-21). Si son MX ne vise pas la machine, cela ne change rien. Sinon, ses mails étaient refusés en `550` (DOM-03) : l'accepter corrige ce défaut, et l'organisation en est prévenue.
2. **Paquet** `postfix-pgsql` de Debian 13 (version notée dans [1.1](001-01-decisions-architecture.md)). `postconf -m` doit lister `pgsql` et `proxy`.
3. **Base statique** : fichier `/etc/postfix/amnesic/domaines-base.regexp`, versionné en gabarit dans `v2/postfix/amnesic/` :
   ```
   /^([a-z0-9-]+\.)?test\.mondomaine\.fr$/   OK
   ```
   - On choisit `regexp:` (POSIX, fourni par le paquet `postfix`) plutôt que `pcre:`, qui demande le paquet `postfix-pcre` en plus.
   - Comparaison sans casse : c'est le défaut des tables `regexp:` (drapeau `i`, voir `man 5 regexp_table`).
   - Variante « domaine principal » : `/^([a-z0-9-]+\.)?mondomaine\.fr$/`.
4. **Domaines des organisations**. Ce point attend la vue de [4.10](004-10-vue-des-domaines-acceptes.md) ; d'ici là, les réglages du point 5 sont posés avec la seule table du point 3 dans `relay_domains`, et [8.3](008-03-transport-lmtp-et-file.md) avance en parallèle. Fichier `/etc/postfix/amnesic/domaines-organisations.cf` (gabarit dans `v2/postfix/amnesic/`, mode `0644`, sans secret) :
   ```
   hosts = unix:/var/run/postgresql
   dbname = amnesic
   user = postfix
   retry_interval = 5
   query = SELECT 'OK' FROM postfix_accepted_domains WHERE domain = '%s'
   ```
   - Syntaxe de `hosts` à vérifier par E8 ; nom de la colonne fixé en [4.10](004-10-vue-des-domaines-acceptes.md).
   - Authentification `peer` : `proxymap` tourne sous l'utilisateur `postfix`, qui ouvre le rôle `postfix` (ligne de `pg_hba.conf` posée en [2.4](002-04-serveur-postgresql.md)). Aucun mot de passe, aucun fichier secret.
   - `proxy:` : `smtpd` est chrooté ([8.1](008-01-installation-et-socle-sans-envoi.md)) et ne voit pas la socket ; `proxymap`, hors chroot (à vérifier), garde une connexion pour tous les processus `smtpd`. Le défaut de `proxy_read_maps` contient `$relay_domains` : la table n'a pas à y être ajoutée.
   - Postfix échappe la valeur de `%s` et met le domaine en minuscules avant la requête (à vérifier, E8). La vue rend des domaines en minuscules. Qu'elle contienne ou non les domaines déjà couverts par la base (règle de [4.10](004-10-vue-des-domaines-acceptes.md)) ne change aucun verdict.
   - **Mémoire de `smtpd`** : chaque processus garde ses 100 dernières résolutions d'adresses, échecs compris, d'une session à l'autre et sans expiration. `-o max_use=1` sur le service `smtpd` ([8.1](008-01-installation-et-socle-sans-envoi.md), point 3) donne un processus neuf à chaque connexion : un ajout ou un retrait se voit à la connexion SMTP suivante.
   - **`retry_interval`** : après une panne de PostgreSQL ou un droit retiré, le client `pgsql:` ignore le serveur pendant ce délai, 60 s par défaut. Avec 5 s (valeur proposée), les verdicts reviennent quelques secondes après la base. Les essais attendent ce délai avant de conclure. Les deux réglages sont mesurés par E8.
   - Repli si E8 échoue sur `peer` : mot de passe `scram-sha-256` sur la socket, fichier `.cf` en `0640` lisible du seul groupe `postfix`, ajouté au jeu « secrets » du fragment de [8.1](008-01-installation-et-socle-sans-envoi.md).
5. **Réglages** (`v2/postfix/main.cf`) :
   ```ini
   relay_domains = regexp:/etc/postfix/amnesic/domaines-base.regexp, proxy:pgsql:/etc/postfix/amnesic/domaines-organisations.cf
   relay_recipient_maps =
   relay_domains_reject_code = 550
   # défaut de Debian 13 moins relay_domains (valeur relevée par postconf -d)
   parent_domain_matches_subdomains = …
   ```
   - **Ordre** : la table `regexp:` d'abord. Un domaine de la base est accepté sans interroger PostgreSQL ; une panne de la base ne touche que les autres domaines (à vérifier, E8).
   - `relay_recipient_maps` vide : toute partie locale est valide.
   - Le défaut de `parent_domain_matches_subdomains` contient `relay_domains`. Postfix accepterait alors `x.fly.autredomaine.com` par `fly.autredomaine.com`. D'où le retrait de `relay_domains` de cette liste. Postfix cherche ensuite les parents préfixés d'un point (`.fly.autredomaine.com`, à vérifier) : la vue n'en rend jamais.
   - Une table `regexp:` n'est interrogée qu'avec le domaine complet, sans recherche des parents : `a.b.test.mondomaine.fr` est refusé par la regex, et accepté seulement s'il est déclaré (EC-22).
   - `relay_transport` reste au défaut jusqu'à [8.3](008-03-transport-lmtp-et-file.md). Le service `relay` est absent ([8.1](008-01-installation-et-socle-sans-envoi.md)), donc un mail accepté resterait en file : les tests de cette étape s'arrêtent après `RCPT TO`.
6. **Base indisponible** : un échec de la table `pgsql:` donne une réponse temporaire (`451 4.3.0 <adresse>: Temporary lookup failure`) pour tout domaine hors de la base, jamais un `5xx` ([D8](001-01-decisions-architecture.md)). L'expéditeur réessaie. Cette réponse, que Mailpit ne donnait jamais, complète EC-16 (réponses de session) au registre de [1.3](001-03-specification-du-contrat-v1.md). La latence (médiane et maximum sur 1000 `RCPT TO`, E8) est notée dans le README.
7. **Code de rejet : `550`.** La réponse devient `550 5.7.1 <x@gmail.com>: Relay access denied`.
   - C'est la parité avec la recette V1 (Partie 8, Phase 4) et avec les habitudes (« recipient rejected » chez Gmail).
   - Écarté : `554`, défaut de Postfix. Les deux sont des `5xx`, mais tous les textes V1 citent `550`.
   - Relever le texte exact de Mailpit (`swaks --server 127.0.0.1 --port 25 --to x@gmail.com --quit-after RCPT`). La différence de texte va au registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-16, réponses de session SMTP) et dans le message du jalon 9 de [1.7](001-07-strategie-de-bascule-et-communication.md).
8. **Ajouter ou retirer un domaine** : dans le Dashboard seulement, par un super administrateur. Effet à la connexion SMTP suivante, sans `postmap` ni `postfix reload`. Un mail déjà accepté n'est pas touché : le contrôle a lieu au `RCPT TO`. La procédure « Les domaines viennent du Dashboard » va dans `v2/postfix/README.md`.
9. **Regex équivalente pour Mailpit.** Le script `v2/postfix/regex-mailpit.sh` lit la table `regexp:` et la vue (`sudo -u postfix psql -d amnesic -At -c 'SELECT domain FROM postfix_accepted_domains'`, à vérifier), puis écrit `@(([a-z0-9-]+\.)?test\.mondomaine\.fr|fly\.autredomaine\.com)$`. Il sert à deux choses :
   - avant la bascule, comparer avec la regex en service (`diff`) : chaque différence est un écart EC-21 ou un domaine à déclarer (point 1) ;
   - au retour arrière ([9.2](009-02-procedure-de-retour-arriere.md)), rendre à Mailpit une regex qui accepte aussi les domaines déclarés depuis la bascule. Si `psql` échoue, le script sort en erreur sans rien écrire, et Mailpit garde la regex du kit.
10. **Sous-domaine `preprod` réservé** ([D28](001-01-decisions-architecture.md), [8.6](008-06-chaine-de-preproduction.md)). Vérifier qu'aucune organisation de production n'a `preprod.test.mondomaine.fr` et qu'aucun mail réel n'y arrive (recherche Mailpit sur ce domaine ; syntaxe `to:` à vérifier). Le README interdit de l'attribuer en production. Les domaines déclarés dans la préproduction (base `amnesic_preprod`) ne sont pas lus par Postfix.
11. **Nouveau texte « Brancher un domaine »** : MX, puis domaine déclaré dans le Dashboard ; il est accepté dès la connexion SMTP suivante. Il est écrit dans `v2/postfix/README.md` et transmis à [9.6](009-06-documentation-de-la-reception.md), qui le reprend dans la documentation et les textes du Dashboard à la bascule.

## Comportements à préserver

| V1 (Mailpit) | V2 (Postfix) | Écart |
|---|---|---|
| Toute partie locale acceptée (DOM-01) | `relay_recipient_maps =` | — |
| Refus pendant la session, après `RCPT TO`, en `550` (DOM-01, DOM-04) | `reject_unauth_destination`, `relay_domains_reject_code = 550` | Texte de la réponse différent : EC-16 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| Domaine de test et un niveau de sous-domaine, « non attribués » gardés ([D20](001-01-decisions-architecture.md)) | Table `regexp:` identique à la regex relevée | — |
| Domaines externes : ceux de la regex (DOM-02) | Ceux déclarés dans le Dashboard, lus dans la vue | Oui, EC-21 |
| Deux niveaux refusés (DOM-02) | Acceptés s'ils sont déclarés par une organisation | Oui, EC-22 |
| Domaine du Dashboard sans effet sur le SMTP ; changement = regex et redémarrage de Mailpit (DOM-03) | Accepté ou refusé dès la connexion SMTP suivante, sans coupure | Oui, EC-21 ; amélioration |
| Regex en mémoire de Mailpit, jamais indisponible | Base indisponible : réponse temporaire hors de la base statique | Nouveau, jamais de `5xx` ; `451 4.3.0` dans EC-16 |
| Regex du tutoriel à toute profondeur (`*`) | Non reprise : la doc suit la production ([9.6](009-06-documentation-de-la-reception.md)) | Correction de la doc |

## Tests

**Table de vérité**, sur la machine, en `--quit-after RCPT`. Chaque adresse est envoyée au port 25 (Mailpit) et au port 2525 (Postfix). Les commandes sont protégées par `${TO:?…}` comme en Partie 8 (piège T-3 : une variable vide fait attendre `swaks` indéfiniment).

| Adresse | Mailpit (25) | Postfix (2525) |
|---|---|---|
| `essai@test.mondomaine.fr`, `ESSAI@Test.MonDomaine.fr`, `postmaster@test.mondomaine.fr` | `250` | `250` |
| `essai@acme.test.mondomaine.fr`, `essai@preprod.test.mondomaine.fr` | `250` | `250` |
| `essai@a.b.test.mondomaine.fr` (deux niveaux, non déclaré) | `550` | `550` |
| `essai@mondomaine.fr`, `essai@eviltest.mondomaine.fr`, `essai@test.mondomaine.fr.example.com`, `quelquun@gmail.com` | `550` | `550` |
| `essai@fly.autredomaine.com` (dans la regex et déclaré) | `250` | `250` |
| domaine externe de la regex, non déclaré | `250` | `550` (EC-21, à déclarer avant 9.3) |
| `essai@x.fly.autredomaine.com`, `essai@autredomaine.com` | `550` | `550` |

**Prérequis des essais sur la machine** (table ci-dessus, contrôles plus bas) : base `amnesic` portant la migration de [4.10](004-10-vue-des-domaines-acceptes.md), c'est-à-dire une version candidate posée en production par `deploy-api --sans-demarrage` avant le J0 de [6.5](006-05-bascule-de-production.md) ([3.10](003-10-deploiement-et-instance-de-production.md), point 3), ou ce J0 passé. Sans la vue, toute adresse hors de la base statique reçoit `451`, `gmail.com` compris. Le jalon 8 pouvant avancer avant la clôture du jalon 6 (R4 de [1.7](001-07-strategie-de-bascule-et-communication.md)), ces essais attendent alors ce déploiement ; le banc couvre le reste. `amnesic_preprod` ne les remplace pas : le rôle `postfix` n'y a pas `CONNECT` ([2.4](002-04-serveur-postgresql.md)). Avant la reprise de [6.2](006-02-reprise-des-donnees.md), la vue de production est vide : les lignes « déclaré » se jouent sur le banc, puis sur la machine en [9.1](009-01-recette-de-bout-en-bout.md).

**Sur le banc** (PostgreSQL de Debian 13 dans le conteneur `postfix`, comme le banc d'E8, pour garder `peer` ; rôle `postfix` créé par `init-db amnesic` de [2.4](002-04-serveur-postgresql.md), puis table `organization_domains` réduite à sa colonne `domain` et fichier SQL de la vue de [4.10](004-10-vue-des-domaines-acceptes.md), comme en [8.9](008-09-ci-de-la-configuration-postfix.md)) :
- **À chaud** : domaine `autre.autredomaine.com` ajouté dans la table des domaines du banc, comme le ferait le Dashboard → `250` à la connexion suivante, sans rechargement ; retiré → `550` (EC-21).
- **Deux niveaux** : `a.b.test.mondomaine.fr` déclaré → `250` ; `c.d.test.mondomaine.fr` → `550` ; `x.test.mondomaine.fr` non attribué → `250` ; `x.autredomaine.fr` alors que `autredomaine.fr` est déclaré → `550` (EC-22, parents).
- **Base indisponible** : PostgreSQL arrêté → `451 4.3.0` pour `essai@fly.autredomaine.com` et `quelquun@gmail.com`, `250` pour `essai@test.mondomaine.fr`, jamais de `5xx`. Base relancée, `retry_interval` écoulé → verdicts revenus sans rechargement. Même essai avec le droit `SELECT` du rôle `postfix` retiré.
- **Droits** : le rôle `postfix` lit la vue ; un `SELECT` sur une autre table est refusé ; `psql -U postfix` lancé par un autre utilisateur du système est refusé (`peer`).
- **Script** : `regex-mailpit.sh` rend la regex attendue pour les données du banc ; PostgreSQL arrêté, il sort en erreur sans rien écrire.

**Sur la machine**, en plus de la table et avec le même prérequis : `sudo -u postfix psql -d amnesic -c 'SELECT count(*) FROM postfix_accepted_domains'` répond ; `REVOKE` puis `GRANT` du droit du rôle `postfix` donnent `451` puis, `retry_interval` écoulé, `550` pour un domaine hors base, sans toucher l'API.

La table de vérité et les essais du banc entrent dans la CI de [8.9](008-09-ci-de-la-configuration-postfix.md). Le test depuis Internet est fait en [8.6](008-06-chaine-de-preproduction.md) et [9.1](009-01-recette-de-bout-en-bout.md).

## Critères d'acceptation

- [ ] `postfix-pgsql` installé ; gabarits des deux tables et réglages du point 5 versionnés ; `postconf -n` égal au gabarit sur la machine.
- [ ] Table de vérité : mêmes verdicts sur les ports 25 et 2525 pour la base, différences des domaines externes listées et expliquées dans le journal du jalon.
- [ ] Sur le banc : ajout et retrait vus à la connexion suivante, deux niveaux acceptés s'ils sont déclarés, base indisponible → réponse temporaire, jamais de `5xx`.
- [ ] Code `550`, texte de Mailpit relevé et réponse `451 4.3.0` de la base indisponible inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-16) ; EC-21 et EC-22 marqués vérifiés sur le banc.
- [ ] `regex-mailpit.sh` versionné et vérifié ; procédures « Les domaines viennent du Dashboard » et « Brancher un domaine » écrites dans `v2/postfix/README.md`.
- [ ] Domaines de la regex non déclarés listés et transmis à leurs organisations ; `preprod.test.mondomaine.fr` attribué à aucune organisation de production ; contrôles notés.

## Points d'attention

- **Deux filtres jusqu'à la bascule** : la regex de Mailpit sur le port 25, la vue sur le port 2525. Un domaine déclaré après le relevé du point 1 est accepté par Postfix, mais pas encore par Mailpit : la différence dure jusqu'à [9.3](009-03-bascule-de-production.md) et elle est annoncée (EC-21, [1.7](001-07-strategie-de-bascule-et-communication.md)).
- **Retrait immédiat** : retirer un domaine, ou supprimer son organisation, fait refuser ses mails en `550` dès la connexion SMTP suivante, et l'expéditeur ne réessaie pas. Un sous-domaine couvert par la base reste accepté, en « non attribué ». L'aide du Dashboard doit le dire ([5.6](005-06-organisations-domaines-et-membres.md), texte transmis à [9.6](009-06-documentation-de-la-reception.md)).
- **Panne de la base** : tous les domaines hors de la base reçoivent un `4xx`, y compris ceux qu'on refuserait (`gmail.com`). C'est sans perte. L'alerte vient d'`amnesic-db-check` ([2.4](002-04-serveur-postgresql.md)), pas de Postfix.
- **Domaines internationalisés** : `[a-z0-9-]` n'accepte que la forme ASCII (`xn--…`). Une adresse en UTF-8 envoyée avec `SMTPUTF8` est refusée, comme par la regex de Mailpit (à vérifier en [8.7](008-07-corpus-a-travers-postfix.md)).
- **Chaque `RCPT TO` hors base** passe par `proxymap` et PostgreSQL, parfois en plusieurs requêtes (parents) : la latence d'E8 se lit par adresse, pas par requête.
