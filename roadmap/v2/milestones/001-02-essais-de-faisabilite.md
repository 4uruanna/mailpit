# Étape 1.2 — Essais de faisabilité

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : [1.1 — Décisions d'architecture](001-01-decisions-architecture.md) ; [1.5 — Corpus MIME de référence](001-05-corpus-mime-de-reference.md) pour E4 seulement · **Taille** : M

## Objectif

Huit essais jetables (E1 à E8), faits sur Debian 13 avec les versions cibles, répondent par oui ou non, mesures à l'appui, aux questions dont dépendent [D5, D6, D7, D8, D12, D14, D17, D20, D21 et D24](001-01-decisions-architecture.md). À la fin, chacune de ces décisions est « validée » ou « amendée » dans 1.1. Pour D5, D7, D20 et D24, dont l'utilisateur a validé le principe (tout en PostgreSQL), l'essai confirme ou amende les modalités.

## Existant V1

- Réception : Mailpit écoute en SMTP sur le port 25 ; aucun LMTP ni socket Unix ([Partie 1](../../../docs/mailpit/01-podman.md)). La durabilité repose sur Mailpit et ses tags ; l'état des nouveaux essais du relais n'est qu'en mémoire ([Worker.php](../../../relay/src/Worker.php)).
- Domaines : une seule regex, `MP_SMTP_ALLOWED_RECIPIENTS`, tenue à la main ; hors domaine, refus `5xx` au `RCPT TO` (550 observé) ; aucune base consultée pendant la session SMTP (DOM-01, DOM-03, [inventaire 06](../inventaire/06-mailpit-ops.md)).
- Stockage : mails dans le volume de Mailpit, puis dans MySQL ; pièces jointes en fichiers, écrites en deux temps (fichier temporaire, empreinte vérifiée, renommage) par [FileStore.php](../../../api/src/Persistence/FileStore.php), 8 Mo au plus par pièce par défaut ([api/README.md](../../../api/README.md)).
- Analyse MIME : faite par Mailpit. Le relais reçoit `From`, `To`, `Cc`, `Bcc`, `Subject`, `Snippet`, `Text`, `HTML`, en-têtes, pièces avec `PartID` (`2`, `1.2`), `Kind`, `Checksums.SHA256` ([MailpitClient.php](../../../relay/src/MailpitClient.php)).
- Mots de passe : `password_hash(..., PASSWORD_DEFAULT)`, bcrypt `$2y$`, 72 octets au plus, réhachage par `password_needs_rehash` à la connexion ([PasswordPolicy.php](../../../api/src/Auth/PasswordPolicy.php), [LoginThrottle.php](../../../api/src/Auth/LoginThrottle.php)).
- Noms uniques : MySQL `utf8mb4_0900_ai_ci`, insensible à la casse et aux accents ([schema.sql](../../../api/sql/schema.sql)).
- `wait` : 1 à 60 s, vérification SQL toutes les 1,0 s (`POLL_INTERVAL`), `waited_ms` dans la réponse, `400 « wait » doit être un nombre de secondes entre 1 et 60` sinon ([ListMessagesAction.php](../../../api/src/Action/Api/ListMessagesAction.php), [WaitForMessageTest.php](../../../api/tests/Http/WaitForMessageTest.php)).

## Travail à réaliser

Banc commun : conteneur `debian:trixie` jetable, Postfix (avec `postfix-pgsql`) et PostgreSQL installés par `apt`, Erlang/OTP et Elixir aux versions de 1.1. Le code vit dans une branche `essais/…` jamais fusionnée. Chaque essai a un script `run.sh` qui rejoue les mesures.

### E1 — Serveur LMTP minimal (D7, D8)

1. Projet `mix` jetable avec `gen_smtp` ; session en mode LMTP (option `protocol: :lmtp`, à vérifier) sur une socket Unix (écoute `{:local, chemin}` par ranch, à vérifier ; sinon `:gen_tcp.listen(0, ifaddr: {:local, chemin})`).
2. `swaks --protocol LMTP --socket /run/essai/lmtp.sock --to a@test.mondomaine.fr --to b@test.mondomaine.fr --data @sonde.eml`, puis avec `--pipeline`. `sonde.eml` est une sonde synthétique sans jeton `%…%`, jamais un cas du corpus : ceux-ci passent par `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md), car `swaks --data` peut modifier le contenu.
3. Vérifier : `LHLO` annonce `8BITMIME`, `SMTPUTF8`, `PIPELINING`, `ENHANCEDSTATUSCODES` et aucun `SIZE` < 52428800 ; après `DATA`, une réponse par destinataire, toutes identiques ; `250 2.0.0 <ID> mis en file` ; erreur forcée → `451 4.3.0` pour tous ; ligne commençant par `..` dé-bourrée ; corps 8 bits et adresse UTF-8 acceptés ; mail de 50 Mo accepté.
4. **Réussi si** tout passe avec `gen_smtp`. **Sinon** : implémentation minimale sur `:gen_tcp` (`LHLO`, `MAIL`, `RCPT`, `DATA`, `RSET`, `NOOP`, `QUIT`), à chiffrer dans [7.2](007-02-serveur-lmtp.md).

### E2 — Socket dans le chroot de Postfix (D21, D8)

1. Lire `postconf -M` : colonne chroot du service `lmtp` sur Debian 13 (`y` attendu, à vérifier).
2. Service `amnesic unix - - n - - lmtp -o soft_bounce=yes -o syslog_name=postfix/amnesic` dans `master.cf` (chroot désactivé explicitement ; si [8.1](008-01-installation-et-socle-sans-envoi.md) a passé toute la colonne chroot à `n`, l'essai est joué avec ce `master.cf`), `transport_maps` : `test.mondomaine.fr amnesic:unix:private/amnesic-relay/lmtp`. Le chemin est relatif au dossier de file `/var/spool/postfix`, où travaillent les démons de Postfix, avec ou sans chroot (à vérifier).
3. Sous-dossier `/var/spool/postfix/private/amnesic-relay/` créé sur l'hôte : propriétaire l'UID du relais dans le conteneur, groupe `postfix`, mode `2750`. Serveur de E1 lancé dans un conteneur Podman (Quadlet) qui ne monte que ce sous-dossier, sans volume de données, et rejoint le groupe `postfix` par `GroupAdd=` (GID numérique de l'hôte, à vérifier) ; socket `lmtp` créée en 0660, son groupe posé par `File.chgrp/2`, le bit setgid du dossier servant de filet ([D21](001-01-decisions-architecture.md)). Même schéma pour l'instance `amnesic-relay-preprod`.
4. Vérifier : `swaks --to x@test.mondomaine.fr --server 127.0.0.1` → `postfix/amnesic/lmtp[…] … status=sent (250 2.0.0 <ID> mis en file)` dans le journal (nom donné par `syslog_name`, à vérifier) ; conteneur arrêté → mail en `deferred`, aucun `status=bounced` ; redémarrage puis `postqueue -f` → livré ; serveur forcé à répondre `550` → mail en `deferred` grâce au `soft_bounce` du service, aucun `status=bounced` (effet d'un `-o soft_bounce` par service à vérifier, il valide [D8](001-01-decisions-architecture.md)).
5. **Réussi si** tout passe sans monter tout `private/` dans le conteneur ; le nom du sous-dossier et les modes retenus sont repris tels quels par [7.11](007-11-installation-et-mise-en-service.md) et [8.3](008-03-transport-lmtp-et-file.md). Le repli TCP est alors retiré de la roadmap (7.1, 7.2, 7.11, risques du jalon 7, 8.1, 8.3 et 9.6) dans la même modification. **Sinon** : repli D21, TCP local sur `127.0.0.1` avec secret (mécanisme précisé en 7.2).

### E3 — Écriture d'un mail en PostgreSQL (D7, D24)

1. Tables d'essai dans une base `essai_relay` : une file (`id`, brut en `bytea`, enveloppe, `created_at`, état) et une table de contenus de pièces (`bytea`), séparée des métadonnées comme le prévoit [D24](001-01-decisions-architecture.md). Le serveur de E1 écrit chaque mail par Postgrex, en une transaction (`synchronous_commit` à `on`), avant de répondre `250`.
2. Insérer un mail de 50 Mo, puis 4 et 8 en même temps : durée, pic de mémoire de la BEAM (`:erlang.memory/0`) et du processus PostgreSQL qui sert la connexion ; stockage TOAST : compression `lz4` ou `pglz` (`default_toast_compression`, `lz4` présent dans le paquet Debian, à vérifier), taille sur disque (`pg_total_relation_size`), `STORAGE EXTERNAL` pour des données déjà compressées (à vérifier).
3. `kill -9` de la BEAM pendant 1000 écritures, puis arrêt brutal de PostgreSQL (`pg_ctl stop -m immediate`, ou `pg_ctlcluster … stop -m immediate` sur Debian, à vérifier) pendant 1000 autres. Un injecteur extérieur note chaque ID acquitté (`250`). Après redémarrage : chaque mail acquitté est présent et complet (SHA-256 juste), aucune ligne partielle.
4. Lire une pièce de 8 Mio pour le téléchargement : durée et mémoire, en une lecture puis par morceaux (`substring` sur le `bytea`, à vérifier).
5. Budget proposé : pic de 1 Gio pour la BEAM, comme E4, et, pour le processus PostgreSQL, une hausse d'au plus trois fois la taille du mail (valeurs revues en [2.4](002-04-serveur-postgresql.md) avec la mémoire de la machine). Ce pic et celui de E4 donnent le `MemoryMax=` du relais de production ([7.11](007-11-installation-et-mise-en-service.md)).
6. **Réussi si** aucun mail acquitté n'est perdu ni incomplet et que le budget tient. **Sinon** : stockage en morceaux (table de blocs de 1 Mio), retenu en [7.3](007-03-file-d-attente-postgresql.md) pour la file et en [3.5](003-05-pieces-jointes-en-postgresql.md) pour les pièces.

### E4 — Analyse MIME de 20 mails (D12)

1. Choisir 20 mails du corpus : jeux de caractères (ISO-8859-1, Windows-1252, UTF-8 invalide), RFC 2047 et 2231, multipart imbriqués, `cid:`, sans `Message-ID`, sans `Date`, en-têtes répétés, frontière malformée, mail de 50 Mo.
2. Les analyser avec la bibliothèque pressentie (`mimemail` de `gen_smtp` ou le paquet Hex `mail`, à vérifier) et comparer au JSON Mailpit du corpus, champ par champ.
3. **Réussi si** 18 mails sur 20 sans écart sur les champs du contrat, écarts restants explicables et corrigeables dans notre code, aucun plantage, mail de 50 Mo analysé sous 1 Gio de mémoire et en moins de 10 s sur la machine cible (sinon sur le banc, puis mesuré de nouveau en [7.5](007-05-arbre-mime-pieces-et-apercu.md)). La durée mesurée fixe le délai de garde de l'analyse en 7.5. **Sinon** : analyseur propre sur des primitives de bas niveau, chiffré dans [7.4](007-04-en-tetes-adresses-et-encodages.md) et [7.5](007-05-arbre-mime-pieces-et-apercu.md).

### E5 — Haché `$2y$` réel (D17)

1. Créer sur la V1 de production un compte d'essai au mot de passe connu, exporter son seul haché (`SELECT password FROM mailpit_users WHERE username = 'essai-bcrypt'`), supprimer le compte.
2. Vérifier avec `bcrypt_elixir` : haché brut (support de `$2y$` à vérifier), puis réécrit en `$2b$` ; bon et mauvais mot de passe ; coût 12 et 10 ; nouveau haché produit en `$2b$`.
3. **Réussi si** la réécriture vérifie juste dans les quatre cas. **Sinon** : D17 amendée, à rediscuter avec l'utilisateur.

### E6 — Collation ICU (D6)

1. Base créée en `C.UTF-8` ; `CREATE COLLATION ci_ai (provider = icu, locale = 'und-u-ks-level1', deterministic = false)` ; index unique sur `name COLLATE ci_ai`.
2. Jouer 40 paires (casse, accents, formes NFC et NFD, `ß`/`ss`, `œ`/`oe`, espaces) : même verdict que MySQL `utf8mb4_0900_ai_ci` (paires jouées aussi sur le MySQL du job `api`).
3. Vérifier : `LIKE` sur la colonne refusé en PG 17 (à vérifier) ; `=` insensible ; `pg_collation_actual_version` relevée ; règle « renommage `unchanged` si nom strictement identique » tenue par une comparaison binaire en Elixir.
4. Alternative : colonne `name_key` (NFD, marques combinantes retirées, `:string.casefold/1`) avec index unique ordinaire, jouée sur les mêmes paires.
5. Noter le fournisseur de la collation par défaut de la base (`libc` ou `builtin`, PG 17, à vérifier) et la version d'ICU ; [2.4](002-04-serveur-postgresql.md) crée les bases avec ce choix.
6. **Réussi si** ICU donne le même verdict que MySQL sur les 40 paires. **Sinon** : `name_key` retenue si elle fait mieux ; les paires encore en désaccord vont au registre de [1.3](001-03-specification-du-contrat-v1.md) (EC-25), et les noms réels sont recontrôlés (doublons) à la reprise ([6.2](006-02-reprise-des-donnees.md)).

### E7 — `wait=60` à travers Bandit et le proxy (D14)

1. Application Phoenix minimale : route `GET /v1/messages?wait=60` qui s'abonne à PubSub avant de vérifier, sans connexion Ecto tenue, et route `POST` qui lit un corps de 50 Mo ; nginx devant (proxy retenu en [3.9](003-09-release-proxy-tls-et-preproduction.md)), avec TLS auto-signé.
2. Mesurer : rien n'arrive → `200` en 60 s ± 1 s à travers le proxy ; diffusion à t = 5 s → réponse en moins de 100 ms ; 50 attentes avec `pool_size: 5` → autres requêtes servies en moins de 100 ms ; client déconnecté → noter si le processus s'arrête avant le terme. Bandit ne lit pas la socket pendant le traitement (à vérifier) : une attente qui va jusqu'au bout est acceptable, puisqu'elle ne tient aucune connexion Ecto. Arrêt de l'application (`SIGTERM`, comme `podman stop`) : un `wait` en cours reçoit `503` aussitôt.
3. Reproduire le `504` avec `proxy_read_timeout` par défaut (60 s) ; vérifier que le délai d'inactivité de Bandit ne coupe pas un traitement de 60 s (à vérifier).
4. **Réussi si** les mesures passent avec des délais de 90 s. **Sinon** : D14 amendée. Dans les deux cas, le compte rendu fixe la durée maximale d'un `wait` et la valeur de `read_timeout` (Bandit) et de `proxy_read_timeout` (nginx). [3.9](003-09-release-proxy-tls-et-preproduction.md) et [4.9](004-09-attente-wait-et-since.md) les reprennent sans les redéfinir ; les délais d'arrêt ne se mesurent pas ici : 3.9 les fixe et teste l'arrêt pendant un envoi lent.

### E8 — Postfix lit ses domaines dans PostgreSQL (D20, D8)

1. Paquet `postfix-pgsql`. Base `amnesic` réduite : une table de domaines d'organisation et une vue `postfix_accepted_domains` de forme provisoire (la vraie vient de [4.10](004-10-vue-des-domaines-acceptes.md)) ; rôle `postfix` en authentification `peer`, avec `SELECT` sur cette seule vue.
2. Fichier `pgsql:` : connexion par la socket Unix (`hosts = unix:/var/run/postgresql`, syntaxe à vérifier), `dbname = amnesic`, `user = postfix`, requête sur la vue. La liste des domaines relayés par Postfix combine la table `regexp:` de la base statique et `proxy:pgsql:` (proxymap hors chroot, à vérifier). Le service `smtpd` porte `-o max_use=1`, et le fichier `pgsql:` `retry_interval = 5` (raisons en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), point 4).
3. Verdicts sur une liste de domaines : domaine de test et un niveau de sous-domaine (table `regexp:`), domaine externe déclaré, sous-domaine à deux niveaux déclaré, domaine non déclaré (`5xx` au `RCPT TO`), domaine en majuscules. Un domaine ajouté puis retiré dans la table est accepté puis refusé dès la connexion suivante, sans `postfix reload` ; les mêmes adresses sont rejouées, avec puis sans `max_use=1`.
4. PostgreSQL arrêté, puis rôle `postfix` privé de son droit : réponse temporaire `451 4.3.0` au `RCPT TO`, jamais `5xx` ; la base statique reste acceptée si sa table est lue la première (à vérifier). Base relancée, puis droit rendu : l'essai attend `retry_interval` avant de conclure.
5. Latence par requête : médiane et maximum sur 1000 `RCPT TO` ; durée d'ouverture d'une connexion avec et sans `max_use=1` ; délai mesuré entre le retour de la base et le premier verdict juste. Le tout est noté pour [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md).
6. **Réussi si** tous les verdicts sont justes, l'ajout et le retrait sont vus à la connexion suivante, sans rechargement, et une panne de la base ne donne jamais de `5xx`. **Sinon** : D20 amendée ; replis évalués dans l'ordre : `pgsql:` sans `proxy:`, avec le service `smtpd` hors chroot ([8.1](008-01-installation-et-socle-sans-envoi.md)) ; mot de passe `scram-sha-256` sur la socket au lieu de `peer`, fichier `.cf` lisible du seul groupe `postfix`.

### Résultats

| Essai | Décisions | Résultat | Statut avant l'essai |
|---|---|---|---|
| E1 | D7, D8 | à remplir | D7 validée sur le principe ; D8 proposée |
| E2 | D21, D8 | à remplir | proposées |
| E3 | D7, D24, D5 | à remplir | validées sur le principe |
| E4 | D12 | à remplir | proposée |
| E5 | D17 | à remplir | proposée |
| E6 | D6 | à remplir | proposée |
| E7 | D14 | à remplir | proposée |
| E8 | D20, D8, D5 | à remplir | D20 et D5 validées sur le principe ; D8 proposée |

## Comportements à préserver

| Comportement V1 | Essai qui le vérifie |
|---|---|
| Un mot de passe V1 reste valable | E5 |
| Noms uniques sans tenir compte de la casse ni des accents | E6 |
| `wait` jusqu'à 60 s, réponse `200` avec `waited_ms` | E7 |
| Aucun mail perdu entre la réception et l'API | E2, E3 |
| Pièce jointe de 8 Mo servie à l'identique | E3 |
| Aucun avis de non-remise vers l'expéditeur | E1, E2, E8 |
| Hors domaine, refus pendant la session SMTP, jamais après | E8 |
| Champs du mail identiques à ceux de Mailpit | E4 |

Les écarts constatés vont au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

Les essais sont des tests manuels scriptés (`run.sh`), joués en local sur le banc Debian 13 ; rien en CI. Les cas utiles sont portés plus tard : E1 en 7.2, E3 en [7.3](007-03-file-d-attente-postgresql.md) (et en [3.5](003-05-pieces-jointes-en-postgresql.md) pour les pièces), E4 dans la parité de [7.10](007-10-tests-et-ci.md), E6 en [3.4](003-04-schema-postgresql.md), E7 en [4.9](004-09-attente-wait-et-since.md), E8 en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et dans la CI de [8.9](008-09-ci-de-la-configuration-postfix.md).

## Critères d'acceptation

- [ ] E1 à E8 joués sur Debian 13 avec les versions de 1.1, tableau des résultats rempli.
- [ ] Chaque décision visée, ou ses modalités, est « validée » ou « amendée » dans 1.1.
- [ ] E3 : chaque mail acquitté retrouvé complet après `kill -9` de la BEAM et arrêt brutal de PostgreSQL ; choix `bytea` d'un bloc ou morceaux noté.
- [ ] E8 : aucune réponse `5xx` causée par une panne de la base ; latence notée.
- [ ] Aucun code d'essai fusionné dans `main` ; aucun haché ni secret de production dans le dépôt.

## Points d'attention

- E4 attend le corpus : livrer les autres essais d'abord.
- E5 touche la production : compte temporaire, supprimé aussitôt ; le haché exporté n'est jamais versionné.
- E3, E6 et E8 se jouent sur le paquet PostgreSQL de Debian 13, pas sur l'image de la CI de [1.6](001-06-socle-elixir-et-ci.md) : version, ICU et options de compilation (`lz4`) peuvent différer.
- La vue de E8 est provisoire : seuls le mécanisme et les réponses de Postfix sont validés ici ; la liste exacte des domaines est tranchée en 4.10.
- Si Debian 13 livre une autre version de PostgreSQL que la 17, revoir le point `LIKE` de D6.

> ⚠️ Un essai jetable ne devient pas le code de `v2/relay` : on garde les mesures, pas le code.
