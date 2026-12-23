# Étape 8.9 — CI de la configuration Postfix

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [8.1](008-01-installation-et-socle-sans-envoi.md) à [8.8](008-08-supervision-de-la-file.md) (gabarits, scénarios, puits LMTP de [8.7](008-07-corpus-a-travers-postfix.md)) ; [1.6](001-06-socle-elixir-et-ci.md) (workflow V2) ; [7.10](007-10-tests-et-ci.md) (relais du banc, `FakeApi`, failpoints) ; [4.10](004-10-vue-des-domaines-acceptes.md) (vue) · **Taille** : M

## Objectif

Chaque push teste la configuration Postfix versionnée dans `v2/postfix`. Le job vérifie la syntaxe (`postfix check`), compare la configuration effective (`postconf -n`, `postconf -M`) au fichier attendu, puis joue des scénarios `swaks` contre un vrai Postfix de Debian 13. Ce Postfix lit ses domaines dans un vrai PostgreSQL (vue de [4.10](004-10-vue-des-domaines-acceptes.md), rôle `postfix`) et livre en LMTP au relais du banc ou à un puits. Il n'y a plus de Mailpit dans cette CI, hors le scénario `retour` que [9.2](009-02-procedure-de-retour-arriere.md) y ajoute jusqu'à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md). Une modification qui ouvrirait le relais, provoquerait un rebond, refuserait un mail légitime ou rendrait un refus définitif quand la base manque fait échouer la CI avant d'atteindre la machine.

## Existant V1

- **CI V1** ([`tests.yml`](../../../.github/workflows/tests.yml), « Tests ») :
  - jobs `api` (MySQL 8.4, PHP 8.5), `relay` et `sdk` (Node 22 et 24), avec `--fail-on-skipped` ;
  - aucun ne teste SMTP, TLS, Podman ou la configuration de Mailpit.
- **Configuration de Mailpit** : jamais testée automatiquement. La seule vérification est manuelle ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md#étape-5--démarrer-le-service)) :
  - `swaks --server 127.0.0.1 --port 25 --to essai@test.mondomaine.fr` doit être accepté (`"total":1` dans l'API de Mailpit) ;
  - `--to quelquun@gmail.com` doit être refusé (code 5xx après `RCPT TO`).
- **Workflow V2** ([1.6](001-06-socle-elixir-et-ci.md)) : `.github/workflows/v2.yml` (« Tests V2 »), étiquette `:conteneur` pour les tests qui lancent Postfix, sans filtre de chemins. Les jobs V1 restent requis jusqu'à [10.4](010-04-retrait-du-code-v1.md).

## Travail à réaliser

1. **Arborescence `v2/postfix/`** ([D19](001-01-decisions-architecture.md)). L'essentiel existe déjà :
   - de [8.1](008-01-installation-et-socle-sans-envoi.md) : gabarits `main.cf` et `master.cf`, `render <valeurs> <dossier>`, `values/production.env`, `values/banc.env`, `banc/` (fichier Compose, partagé avec [8.7](008-07-corpus-a-travers-postfix.md)) ;
   - de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et [8.6](008-06-chaine-de-preproduction.md) : tables de `amnesic/` (`domaines-base.regexp`, `domaines-organisations.cf`, `transport`), `regex-mailpit.sh` ;
   - de [8.3](008-03-transport-lmtp-et-file.md) et [8.8](008-08-supervision-de-la-file.md) : `flush-when-ready`, ligne `tmpfiles.d`, `supervision/`.

   Cette étape ajoute :
   - `values/ci-lent.env` (durées de vie de 5 min, `queue_minfree` forcé). Chaque fichier de valeurs ne contient que des variables listées dans un en-tête commenté ;
   - `expected/postconf-n.txt` et `expected/postconf-M.txt` : sortie attendue du rendu de production ;
   - `tests/` : scripts des scénarios (`bash` + `swaks`), une fonction par scénario, sortie TAP.
2. **Banc de test** : celui de [8.1](008-01-installation-et-socle-sans-envoi.md), dans le réseau `192.0.2.0/24`. Cette étape le lance en CI :
   - `postfix` : `debian:trixie` épinglé par empreinte, paquets `postfix` et `postfix-pgsql` installés avec `DEBIAN_FRONTEND=noninteractive` et la réponse debconf `postfix/main_mailer_type select No configuration`, comme en 8.1 ;
   - PostgreSQL de Debian 13 dans ce même conteneur, comme en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), pour garder l'authentification `peer` du rôle `postfix`. Ordre de préparation, sans lancer les migrations de l'API :
     1. `init-db amnesic` de [2.4](002-04-serveur-postgresql.md) (`v2/server/`, secrets écrits dans un dossier temporaire comme dans sa CI ; `init-db` des bases du relais aussi, pour les relais du banc) et son `pg_hba.conf` : base, rôles dont `postfix` (`LOGIN`, `CONNECT`, `USAGE`), comme sur la machine. Ici, `postfix` doit pouvoir se connecter, à la différence du rôle `NOLOGIN` du service PostgreSQL de [1.6](001-06-socle-elixir-et-ci.md) ;
     2. une table `organization_domains` réduite à sa colonne `domain` ;
     3. `v2/api/priv/repo/sql/postfix_accepted_domains.sql` (vue et `GRANT SELECT … TO postfix`), le fichier que lit la migration de [4.10](004-10-vue-des-domaines-acceptes.md). Le rôle existe déjà : le `GRANT` passe sans condition, comme en production ;
   - `relais` et `relais-preprod` (image `amnesic-relay:test`) et `fake-api` (`FakeApi` en service autonome), repris du banc de [7.10](007-10-tests-et-ci.md) ; sockets dans `private/amnesic-relay/` et `private/amnesic-relay-preprod/`, GID `postfix` partagé ; base du relais jointe par la socket PostgreSQL du conteneur `postfix`. `FakeApi` journalise le libellé, ce qui distingue les deux instances ;
   - `puits-lmtp` de [8.7](008-07-corpus-a-travers-postfix.md), mis à la place de `relais` pour les scénarios d'octets ;
   - `exterieur` (`192.0.2.20`) : `swaks`, `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md) et `tcpdump`. C'est un client hors `mynetworks`, qui joue « Internet ».

   Les journaux de Postfix sortent sur la sortie standard du conteneur (`maillog_file = /dev/stdout` dans `values/banc.env`, Postfix ≥ 3.4 ; service `postlog` dans `master.cf`, à vérifier).
3. **Contrôles statiques**, sur le rendu de production :
   - `postfix check` : code 0 et sortie d'erreur vide, hors l'avertissement admis de [8.3](008-03-transport-lmtp-et-file.md) sur les sous-dossiers de `private/` ;
   - `postconf -n` et `postconf -M`, triés, égaux à `expected/` (diff affiché en cas d'écart). Changer un gabarit oblige à mettre à jour `expected/` dans la même PR, ce qui rend le changement visible en revue ;
   - `postconf 2>&1 >/dev/null` ne contient aucun `warning` (paramètre inconnu ou mal écrit) ;
   - lignes obligatoires du socle [D8](001-01-decisions-architecture.md) cherchées une à une : `default_transport = error:`, `local_transport = error:`, `mydestination =`, `smtpd_relay_restrictions = reject_unauth_destination`, `mynetworks = 127.0.0.0/8`, `message_size_limit = 52428800`, `relay_transport = amnesic:`, et le code de rejet `550` de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) ;
   - `max_use=1` sur le service `smtpd` dans `postconf -M` ;
   - aucun `soft_bounce` dans `postconf -n` ; `soft_bounce=yes` sur chaque service `amnesic*` dans `postconf -M` ; les deux services `amnesic*` ont les mêmes options ; `amnesic*_destination_recipient_limit` dans `main.cf` ;
   - aucun service client `smtp` ou `relay` dans `master.cf`, et aucune mention de Mailpit (`1025`, `1026`, `mailpit`) dans les fichiers rendus.
4. **Scénarios** (rendu `banc`). Les codes de refus hors domaine sont ceux tranchés en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) (`550 5.7.1 … Relay access denied`). Un mail à contenu imposé part par `bench/inject`, jamais par `swaks --data` (S8, S16, S17) ; `swaks` sert aux sondes. « Livré » veut dire : un mail reçu par `FakeApi`, avec le libellé attendu.

   | N° | Scénario | Source | Attendu |
   |---|---|---|---|
   | S1 | `essai@test.mondomaine.fr` | extérieur | `250`, livré par `relais` |
   | S2 | `essai@equipe.test.mondomaine.fr` (1 niveau) | extérieur | `250` |
   | S3 | `essai@a.b.test.mondomaine.fr` (2 niveaux, non déclaré) ; puis déclaré dans la base | extérieur | `550` au `RCPT TO` ; puis `250` sans rechargement (EC-22) |
   | S4 | `fly.autredomaine.com` déclaré ; puis retiré | extérieur | `250` ; puis `550` à la connexion suivante (EC-21) ; joué hors de toute panne de la base, ou `retry_interval` écoulé ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), point 4) |
   | S5 | `essai@example.org` | extérieur | `550` au `RCPT TO`, `NOQUEUE: reject` au journal, `postqueue -j` vide |
   | S6 | `essai@example.org` | `127.0.0.1` | même refus : pas de relais ouvert en local |
   | S7 | `MAIL FROM:<>` vers S1 | extérieur | `250`, `ReturnPath` vide dans `FakeApi` |
   | S8 | 60 `RCPT TO` (50 dans `To`/`Cc`, 10 absents) | extérieur | une transaction LMTP, un seul mail avec ses 10 Bcc, ID `^[a-z2-7]{26}$` |
   | S9 | 49 Mo ; puis 60 Mo ; puis `MAIL FROM` avec `SIZE=60000000` ; puis 1000 et 1001 destinataires | extérieur | livré ; `552 5.3.4` en session ; `552 5.3.4` au `MAIL FROM` ; un mail, puis `452 4.5.3` au 1001ᵉ |
   | S10 | relais arrêté, un mail ; relais relancé | extérieur | `250` ; `status=deferred`, aucun `status=bounced` ; livré en moins de 30 s (`flush-when-ready`), et au passage suivant de la file sans lui |
   | S11 | relais forcé à répondre `550` (failpoint de 7.10) | extérieur | `deferred` (`soft_bounce`), aucun `status=bounced`, aucune connexion sortante (`tcpdump`) |
   | S12 | rendu `ci-lent` (`maximal_queue_lifetime = 5m`, `bounce_queue_lifetime = 5m`), relais arrêté, expéditeur `essai@example.net` | extérieur | expiration journalisée ; aucun SYN sortant hors `127.0.0.1` ; rebond refusé par `default_transport` (`relay=none`), double rebond jeté ; rien dans `FakeApi` |
   | S13 | rendu `ci-lent` (`queue_minfree` plus grand que l'espace libre) | extérieur | `452 4.3.1` au `MAIL FROM` |
   | S14 | `essai@preprod.test.mondomaine.fr` ; puis `essai@test.mondomaine.fr` ; puis `relais-preprod` arrêté et relancé | extérieur | livré par `relais-preprod` seul ; livré par `relais` seul ; `deferred` sans `status=bounced`, livré au retour (tests 1, 2 et 5 de [8.6](008-06-chaine-de-preproduction.md)) |
   | S15 | `EHLO`, `STARTTLS`, `VRFY`, `NOTIFY=NEVER`, commandes envoyées avant la bannière | extérieur | `STARTTLS` annoncé (certificat autosigné), `DSN` absent, bannière en moins d'1 s ; `VRFY` → `502` ; `NOTIFY=` → `501 5.7.1` ; `improper command pipelining` au journal |
   | S16 | mail avec `Bcc` et `Return-Path`, sans `Message-ID` ni `Date` ; mail avec `Content-Length` et `Resent-Bcc` | extérieur, puis `127.0.0.1` | premier mail : brut du puits identique à l'envoi, hors `Received`, aucun en-tête ajouté ; second : ces deux en-têtes retirés (EC-15) |
   | S17 | ligne de 2000 caractères, corps 8bit non déclaré, local part UTF-8 | extérieur | SHA-256 du corps identique à l'envoi, dans le puits |
   | S18 | PostgreSQL arrêté ; puis droit `SELECT` du rôle `postfix` retiré | extérieur | `451 4.3.0` pour un domaine hors base et pour `example.org`, `250` pour la base, jamais de `5xx` ; base ou droit rendus, `retry_interval` écoulé : verdicts revenus sans rechargement |
   | S19 | base du relais arrêtée ; puis `RELAY_QUEUE_MAX_BYTES` sous le contenu de la file | extérieur | `deferred` sur `451 4.3.0`, puis sur `452 4.3.1` ; livré après retour |
   | S20 | droits : processus hors du groupe `postfix` sur la socket ; rôle `postfix` sur une autre table | — | `Permission denied` ; `SELECT` refusé |
   | S21 | `flush-when-ready` ([8.3](008-03-transport-lmtp-et-file.md)), `regex-mailpit.sh` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)), tests de `queue-check` et de `comptage` ([8.8](008-08-supervision-de-la-file.md)) | — | verts |

5. **Jobs** dans `.github/workflows/v2.yml` :
   - `v2-postfix` : contrôles statiques, S1 à S11 et S14 à S21 ;
   - `v2-postfix-lent` : S12, S13 et la partie lente de S9.

   Les deux jobs sont requis, comme les autres jobs V2 ([1.6](001-06-socle-elixir-et-ci.md)). En cas d'échec, ils publient en artefact `postconf -n`, les journaux de Postfix, du relais et de `FakeApi`, `postqueue -j` et la sortie de `swaks`.
6. **Version** : le job affiche `postconf -d mail_version`. [9.1](009-01-recette-de-bout-en-bout.md) la compare à celle de la machine.

## Comportements à préserver

| Comportement | V1 | V2 (banc) | Décision |
|---|---|---|---|
| Domaines acceptés | regex `MP_SMTP_ALLOWED_RECIPIENTS`, un niveau de sous-domaine en production | table `regexp:` et vue de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) (S1 à S4) | à préserver pour la base ; EC-21 et EC-22 pour les domaines déclarés |
| Hors domaine | refusé en session par Mailpit (`550`) | refusé au `RCPT TO` par Postfix (S5, S6) | code gardé, texte différent : EC-16 |
| Pièce de 8 Mio, mail de 8,2 Mo (recette 4.3) | accepté | accepté (S9 couvre jusqu'à 49 Mo) | à préserver |
| Jamais de rebond | aucune file | `soft_bounce` par service (S10 à S12), réponse temporaire si la base manque (S18) | à préserver ([D8](001-01-decisions-architecture.md)) |
| Jobs CI V1 | requis | inchangés et requis jusqu'à [10.4](010-04-retrait-du-code-v1.md) | à préserver |

## Tests

Cette étape est elle-même une suite de tests. Pour vérifier qu'elle détecte bien les fautes, on la rejoue dans une PR brouillon, jamais fusionnée, sur quatre mutations :
- `permit_mynetworks` ajouté à `smtpd_relay_restrictions` : S6 doit échouer ;
- `soft_bounce=yes` retiré du service `amnesic` : S11 doit échouer (`status=bounced`) ;
- `message_size_limit` remis au défaut : S9 doit échouer ;
- table `pgsql:` placée avant la table `regexp:`, à l'inverse de l'ordre fixé en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) (point 5) : S18 doit échouer (base statique refusée quand la base manque).

Le scénario S1 reprend le test manuel de la Partie 1, étape 5. Tout tourne en CI, et localement par `v2/postfix/tests/run` (Docker ou Podman avec Compose, à vérifier pour Podman).

## Critères d'acceptation

- [ ] `v2-postfix` et `v2-postfix-lent` sont verts sur la branche principale et marqués requis.
- [ ] Les quatre mutations font échouer le scénario attendu (liens vers les exécutions dans la PR).
- [ ] `expected/postconf-n.txt` correspond au rendu de production installé sur la machine : `postconf -n` de la machine, trié, identique.
- [ ] Les scénarios transmis par [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), [8.3](008-03-transport-lmtp-et-file.md), [8.5](008-05-limites-et-protections.md), [8.6](008-06-chaine-de-preproduction.md) et [8.8](008-08-supervision-de-la-file.md) ont chacun leur numéro S, notés dans `tests/README.md`.
- [ ] Les jobs V1 `api`, `relay` et `sdk` restent requis et verts.
- [ ] Durée de `v2-postfix` relevée dans la PR, pour le suivi.

## Points d'attention

> 🔒 Les exécuteurs GitHub bloquent souvent le port 25 sortant (à vérifier). Un « aucune connexion sortante » peut donc passer par chance. S11 et S12 ne s'appuient que sur `tcpdump` dans l'espace réseau de `postfix` (capacité `NET_RAW`) et sur le journal.

- **Fidélité** : la CI teste le rendu `banc`, pas `production`. Les seules différences autorisées sont listées dans l'en-tête de `values/banc.env` (nom d'hôte, certificat, `maillog_file`). La comparaison de `postconf -n` porte, elle, sur le rendu de production.
- **PostgreSQL du banc** : dans le conteneur `postfix`, comme sur la machine où PostgreSQL et Postfix partagent l'hôte. Une vue changée en 4.10 sans mise à jour de `domaines-organisations.cf` fait échouer S3 et S4 (S1 et S2 passent par la table `regexp:`) : c'est voulu.
- **Images** : les empreintes de `debian:trixie` et de l'image du relais sont mises à jour par PR. Un changement de `mail_version` relance aussi la capture de [8.7](008-07-corpus-a-travers-postfix.md).
- **S9** : générer 60 Mo prend du temps et de l'espace (`head -c 45000000 /dev/urandom`, environ 60 Mo une fois encodé en base64) : fichier créé dans le job, jamais versionné.
- **S10** : le délai de livraison après le retour du relais dépend de `queue_run_delay` et `minimal_backoff_time` (30 s, [8.3](008-03-transport-lmtp-et-file.md)). Sur la machine, c'est l'`ExecStartPost=` de `flush-when-ready` qui garantit la reprise rapide. Le banc teste les deux.
- **Après [9.3](009-03-bascule-de-production.md)**, le gabarit passe du port `2525` au port 25 : `expected/` change dans la même PR, et les scénarios visent le port du gabarit, jamais un port écrit en dur.
