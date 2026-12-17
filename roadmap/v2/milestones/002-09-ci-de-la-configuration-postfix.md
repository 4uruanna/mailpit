# Étape 2.9 — CI de la configuration Postfix

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.1](002-01-installation-et-socle-sans-envoi.md) à [2.6](002-06-chaine-de-preproduction.md) (gabarits), [1.6](001-06-socle-elixir-et-ci.md) (workflow V2), [2.8](002-08-supervision-de-la-file.md) · **Taille** : M

## Objectif

Chaque push teste la configuration Postfix versionnée dans `v2/postfix`. Le job vérifie la syntaxe (`postfix check`), compare la configuration effective (`postconf -n`, `postconf -M`) au fichier attendu, puis joue des scénarios `swaks` contre un vrai Postfix de Debian 13 et un Mailpit épinglé. Une modification qui ouvrirait le relais, provoquerait un rebond ou refuserait un mail légitime fait échouer la CI avant d'atteindre le serveur.

## Existant V1

- **CI V1** ([`tests.yml`](../../../.github/workflows/tests.yml), « Tests ») :
  - jobs `api` (MySQL 8.4, PHP 8.5), `relay` et `sdk` (Node 22 et 24), avec `--fail-on-skipped` ;
  - aucun ne teste SMTP, TLS, Podman ou la configuration de Mailpit.
- **Configuration de Mailpit** : jamais testée automatiquement. La seule vérification est manuelle ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md)) :
  - `swaks --server 127.0.0.1 --port 25 --to essai@test.mondomaine.fr` doit être accepté (`"total":1` dans l'API de Mailpit) ;
  - `--to quelquun@gmail.com` doit être refusé (code 5xx après `RCPT TO`).
- **Workflow V2** ([1.6](001-06-socle-elixir-et-ci.md)) : `.github/workflows/v2.yml` (« Tests V2 »), avec l'étiquette `:conteneur` pour les tests qui lancent Postfix ou Mailpit. Les jobs V1 restent requis jusqu'à [9.4](009-04-retrait-du-code-v1.md).

## Travail à réaliser

1. **Arborescence `v2/postfix/`** ([D19](001-01-decisions-architecture.md)). L'essentiel existe déjà :
   - de [2.1](002-01-installation-et-socle-sans-envoi.md) : gabarits `main.cf` et `master.cf`, `render <valeurs> <dossier>`, `values/production.env`, `values/banc.env`, `banc/` (fichier Compose, partagé avec [2.7](002-07-corpus-a-travers-postfix.md)) ;
   - de [2.2](002-02-domaines-acceptes.md) et [2.6](002-06-chaine-de-preproduction.md) : tables dans `amnesic/`, Quadlets de préproduction dans `preprod/` ;
   - de [2.8](002-08-supervision-de-la-file.md) : `supervision/`.

   Cette étape ajoute :
   - `values/ci-lent.env` (durées de vie de 5 min, `queue_minfree` forcé). Chaque fichier de valeurs ne contient que des variables listées dans un en-tête commenté ;
   - `expected/postconf-n.txt` et `expected/postconf-M.txt` : sortie attendue du rendu de production ;
   - `tests/` : scripts des scénarios (`bash` + `swaks`), une fonction par scénario, sortie TAP.
2. **Banc de test** : celui de [2.1](002-01-installation-et-socle-sans-envoi.md), dans le réseau `192.0.2.0/24`, complété en [2.3](002-03-transport-vers-mailpit-et-file.md) et [2.6](002-06-chaine-de-preproduction.md). Cette étape le lance en CI :
   - `postfix` : `debian:trixie` épinglé par empreinte, installé avec `DEBIAN_FRONTEND=noninteractive` et la réponse debconf `postfix/main_mailer_type select No configuration`, comme en 2.1 ;
   - `mailpit` et `mailpit-preprod` : image épinglée ([D27](001-01-decisions-architecture.md)), dans l'espace réseau de `postfix`, sur `127.0.0.1:1025` et `127.0.0.1:1026` ;
   - `exterieur` (`192.0.2.20`) : `swaks` et `tcpdump`. C'est un client hors `mynetworks`, qui joue « Internet ».

   Les journaux de Postfix sortent sur la sortie standard du conteneur (`maillog_file = /dev/stdout` dans `values/banc.env`, Postfix ≥ 3.4 ; le service `postlog` doit être présent dans `master.cf`, à vérifier).
3. **Contrôles statiques**, sur le rendu de production :
   - `postfix check` : code 0 et sortie d'erreur vide ;
   - `postconf -n` et `postconf -M`, triés, égaux à `expected/` (diff affiché en cas d'écart). Changer un gabarit oblige à mettre à jour `expected/` dans la même PR, ce qui rend le changement visible en revue ;
   - `postconf 2>&1 >/dev/null` ne contient aucun `warning` (paramètre inconnu ou mal écrit) ;
   - lignes obligatoires du socle [D8](001-01-decisions-architecture.md) cherchées une à une (`default_transport = error:`, `local_transport = error:`, `mydestination =`, `smtpd_relay_restrictions = reject_unauth_destination`, `mynetworks = 127.0.0.0/8`, `message_size_limit = 52428800`) ;
   - aucun `soft_bounce` global dans `postconf -n`, et `soft_bounce=yes` sur chaque service `mailpit*` dans `postconf -M`.
4. **Scénarios** (rendu `banc`). Les codes de refus hors domaine sont ceux tranchés en [2.2](002-02-domaines-acceptes.md) (`550 5.7.1 … Relay access denied`). Un mail à contenu imposé part par `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md), jamais par `swaks --data` (S15, S16) ; `swaks` sert aux sondes (anti-relais, `EHLO`, taille) :

   | N° | Scénario | Source | Attendu |
   |---|---|---|---|
   | S1 | `essai@test.mondomaine.fr` | extérieur | `250`, `total` = 1 dans Mailpit |
   | S2 | `essai@equipe.test.mondomaine.fr` (1 niveau) | extérieur | `250` |
   | S3 | `essai@a.b.test.mondomaine.fr` (2 niveaux) | extérieur | refus au `RCPT TO` selon [D20](001-01-decisions-architecture.md) et 2.2 |
   | S4 | domaine externe d'organisation de la table (`fly.autredomaine.com`) | extérieur | `250` |
   | S5 | `essai@example.org` | extérieur | refus au `RCPT TO`, `NOQUEUE: reject` au journal, `postqueue -j` vide |
   | S6 | `essai@example.org` | `127.0.0.1` | même refus : pas de relais ouvert en local |
   | S7 | `MAIL FROM:<>` vers S1 | extérieur | `250`, `ReturnPath` vide dans Mailpit |
   | S8 | 60 `RCPT TO` (50 dans `To`/`Cc`, 10 absents) | extérieur | un seul mail dans Mailpit, un seul ID dans le `250` de Mailpit |
   | S9 | mail de 49 Mo ; puis 60 Mo ; puis `MAIL FROM` avec `SIZE=60000000` | extérieur | accepté ; `552 5.3.4` en session ; `552 5.3.4` au `MAIL FROM` |
   | S10a | Mailpit arrêté, un mail | extérieur | `250` ; `status=deferred`, aucun `status=bounced` ; Mailpit relancé : livré en moins de 90 s sans `postqueue -f` (à vérifier avec `queue_run_delay = 30s`) |
   | S10b | Mailpit de préproduction lancé avec une regex qui refuse tout, mail vers S13 | extérieur | Mailpit répond `550`, Postfix garde le mail (`status=deferred`, effet de `soft_bounce`), aucun `status=bounced` |
   | S11 | rendu `ci-lent` (`maximal_queue_lifetime = 5m`, `bounce_queue_lifetime = 5m`), Mailpit arrêté, expéditeur `essai@example.net` | extérieur | après expiration : aucun SYN sortant de `postfix` hors `127.0.0.1` (`tcpdump`), aucune ligne `relay=` autre que `127.0.0.1` ou `none` ; rebond vers `example.net` refusé par `default_transport` (`relay=none`), double rebond jeté sans avis ([2.3](002-03-transport-vers-mailpit-et-file.md)), rien dans les deux Mailpit (à vérifier) |
   | S12 | rendu `ci-lent` (`queue_minfree` plus grand que l'espace libre) | extérieur | `452 4.3.1` au `MAIL FROM` |
   | S13 | `essai@preprod.test.mondomaine.fr` | extérieur | livré au Mailpit `:1026`, rien dans `:1025` |
   | S14 | `EHLO`, `STARTTLS`, `VRFY` | extérieur | `STARTTLS` annoncé (certificat autosigné), `DSN` absent, `VRFY` refusé (`502`) |
   | S15 | en-tête `Bcc` et pas de `Message-ID` | extérieur, puis `127.0.0.1` | bruts identiques dans Mailpit, hors `Received` ; aucun `Message-ID` ajouté |
   | S16 | ligne de 2000 caractères, corps 8bit non déclaré, local part UTF-8 | extérieur | SHA-256 du corps identique à l'envoi |
   | S17 | tests de `queue-check` ([2.8](002-08-supervision-de-la-file.md)) | — | verts |

5. **Jobs** dans `.github/workflows/v2.yml` :
   - `v2-postfix` : contrôles statiques, S1 à S10b et S13 à S17 ;
   - `v2-postfix-lent` : S11 et S12 (rendu `ci-lent`) et la partie lente de S9.

   Les deux jobs sont requis, comme les autres jobs V2 ([1.6](001-06-socle-elixir-et-ci.md)). En cas d'échec, ils publient en artefact `postconf -n`, les journaux de Postfix, `postqueue -j` et la sortie de `swaks`.
6. **Version** : le job affiche `postconf -d mail_version`. [2.10](002-10-recette-sur-port-d-essai.md) la compare à celle du serveur.

## Comportements à préserver

| Comportement | V1 | Jalon 2 | Décision |
|---|---|---|---|
| Domaines acceptés | regex `MP_SMTP_ALLOWED_RECIPIENTS`, un niveau de sous-domaine en production | table de [2.2](002-02-domaines-acceptes.md), même ensemble (S1 à S4) | à préserver |
| Hors domaine | refusé en session par Mailpit (`550`) | refusé au `RCPT TO` par Postfix | code et texte tranchés en 2.2, écart EC-16 inscrit par 2.2 |
| Pièce de 8 Mio, mail de 8,2 Mo (recette 4.3) | accepté | accepté (S9 couvre jusqu'à 49 Mo) | à préserver |
| Jamais de rebond | aucune file | `soft_bounce` par service (S10a, S10b, S11) | à préserver ([D8](001-01-decisions-architecture.md)) |
| Jobs CI V1 | requis | inchangés et requis jusqu'à 9.4 | à préserver |

## Tests

Cette étape est elle-même une suite de tests. Pour vérifier qu'elle détecte bien les fautes, on la rejoue dans une PR brouillon, jamais fusionnée, sur trois mutations :

- `permit_mynetworks` ajouté à `smtpd_relay_restrictions` : S6 doit échouer ;
- `soft_bounce=yes` retiré des services `mailpit*` : S10b doit échouer (`status=bounced`) ;
- `message_size_limit` remis au défaut : S9 doit échouer.

Le scénario S1 reprend le test manuel de la Partie 1, étape 5. Tout tourne en CI, et localement par `v2/postfix/tests/run` (Docker ou Podman avec Compose, à vérifier pour Podman).

## Critères d'acceptation

- [ ] `v2-postfix` et `v2-postfix-lent` sont verts sur la branche principale et marqués requis.
- [ ] Les trois mutations font échouer le job attendu (liens vers les exécutions dans la PR).
- [ ] `expected/postconf-n.txt` correspond au rendu de production installé en 2.10 : `postconf -n` du serveur, trié, identique.
- [ ] Les jobs V1 `api`, `relay` et `sdk` restent requis et verts.
- [ ] Durée de `v2-postfix` relevée dans la PR, pour le suivi.

## Points d'attention

> 🔒 Les exécuteurs GitHub bloquent souvent le port 25 sortant (à vérifier). Un « aucune connexion sortante » peut donc passer par chance. S11 ne s'appuie que sur `tcpdump` dans l'espace réseau de `postfix` (capacité `NET_RAW`) et sur le journal.

- **Fidélité** : la CI teste le rendu `banc`, pas `production`. Les seules différences autorisées sont listées dans l'en-tête de `values/banc.env` (nom d'hôte, certificat, `maillog_file`). La comparaison de `postconf -n` porte, elle, sur le rendu de production.
- **Images** : l'empreinte de `debian:trixie` est mise à jour par PR. Un changement de `mail_version` relance aussi la capture de [2.7](002-07-corpus-a-travers-postfix.md), tant qu'elle existe (jusqu'au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md)).
- **S9** : générer 60 Mo prend du temps et de l'espace (`head -c 45000000 /dev/urandom`, environ 60 Mo une fois encodé en base64) : fichier créé dans le job, jamais versionné.
- **Jalon 8** : S10b et S13 supposent le Mailpit de préproduction, que [8.1](008-01-transport-lmtp-et-file.md) remplace par le relais Elixir. 8.1 adapte S13 (livré au relais de préproduction) et déplace S10b sur le Mailpit de production du banc. S10b vaut tant que `relay_transport` vise Mailpit. Il est retiré au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md), où S10a, S10b et S11 cèdent la place à S20, S21 et S25 de 8.1 ; les scénarios qui lisaient le mail dans Mailpit le lisent alors dans la fausse API ou le spool du relais du banc. [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) fait passer le contrôle statique `soft_bounce` de `mailpit*` à `amnesic*`.
- **S10a** : le délai de livraison après retour de Mailpit dépend de `queue_run_delay` et `minimal_backoff_time`. Sur le serveur, c'est l'`ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready 1025` de [2.3](002-03-transport-vers-mailpit-et-file.md) qui garantit la reprise rapide. Le banc teste les deux.
