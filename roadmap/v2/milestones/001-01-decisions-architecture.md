# Étape 1.1 — Décisions d'architecture

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : aucune · **Taille** : M

## Objectif

Les trente décisions qui cadrent la V2 (D1 à D30) sont écrites ici, et seulement ici, en ADR courtes : contexte, décision, conséquences, alternatives écartées. Chacune a un statut : « proposée », puis « validée » ou « amendée » après l'essai de [001-02](001-02-essais-de-faisabilite.md) qui la concerne (E1 à E7), ou après l'accord écrit de l'utilisateur (D1, D4). Les décisions sans essai ni accord particulier changent de statut à la relecture commune (point 1 du travail).

## Existant V1

La V1 n'a pas d'ADR : ses choix sont répartis dans les README et les commentaires de configuration.

- Réception : Mailpit en conteneur Podman (Quadlet), image `docker.io/axllent/mailpit:latest` avec `AutoUpdate=registry`, filtre `MP_SMTP_ALLOWED_RECIPIENTS`, rétention `MP_MAX_MESSAGES=4096` et `MP_MAX_AGE=7d` ([Partie 1](../../../docs/mailpit/01-podman.md)).
- Relais PHP : webhook de Mailpit et lecture de son API, tags `relayed` et `relay-failed`, ping de santé toutes les 30 s ([relay/README.md](../../../relay/README.md), [Partie 7](../../../docs/mailpit/07-relay.md)).
- API et Dashboard : PHP 8.5, Slim, MySQL en `utf8mb4_0900_ai_ci`, sur OVH Perso ([api/README.md](../../../api/README.md), [schema.sql](../../../api/sql/schema.sql), [config.example.php](../../../api/config.example.php)).
- SDK npm `amnesic-mail-sdk` 0.1.0, publié et figé ([sdk/README.md](../../../sdk/README.md)).
- Domaines et sous-domaines « non attribués » : [proposition organisations, équipes, membres](../../../docs/propositions/organisations-equipes-membres.md).

## Travail à réaliser

1. Relire les ADR avec l'utilisateur. Noter son accord écrit sur D1 (variante A ou B) et sur D4 (grille remplie avec la situation réelle du serveur de mails). Passer à « validée » ou « amendée », à cette relecture, chaque décision qui n'attend aucun essai.
2. Reporter les versions cibles dans `.tool-versions` et les Containerfile de [001-06](001-06-socle-elixir-et-ci.md).
3. Après chaque essai de [001-02](001-02-essais-de-faisabilite.md), passer la décision visée à « validée » ou « amendée », avec un lien vers le compte rendu.
4. Inscrire au registre des écarts de [001-03](001-03-specification-du-contrat-v1.md) chaque décision qui change un comportement observable : D3 (ordre des clés, EC-02), D5 (horloge de `received_at`, EC-11), D6 (EC-05, EC-06, EC-25), D9 (EC-09), D10 (EC-10), D14 (réveil de `wait`, EC-13), D18 (EC-08, EC-19, EC-26), D20 (EC-22), D22 (sessions, EC-24), D25 (EC-01).
5. Tenir la liste des questions ouvertes (Points d'attention) : chacune nomme l'étape qui la tranche.

### Versions cibles

| Composant | Cible | Remarque |
|---|---|---|
| Système | Debian 13 | hôte du serveur de mails, base de toutes les images ; Debian 12 (annexe de la [Partie 1](../../../docs/mailpit/01-podman.md), Podman sans Quadlet) n'est pas pris en charge par la V2 |
| Postfix | paquet de Debian 13 (3.10, à vérifier) | mises à jour par `unattended-upgrades` |
| PostgreSQL | paquet de Debian 13 (17, à vérifier) | ICU de Debian 13 ; `LIKE` sur collation non déterministe seulement à partir de PG 18 |
| Erlang/OTP, Elixir | OTP 28, Elixir 1.19 (à vérifier) | fixées dans `.tool-versions` ; paquets Debian peut-être plus anciens (à vérifier) : release construite sur Debian 13 |
| Phoenix, Bandit | Phoenix 1.8, Bandit 1.x | sans LiveView, Tailwind ni esbuild (D13) |
| Node.js | 22 et 24 | comme le job `sdk` ; suite de contrat ([001-04](001-04-suite-de-contrat-executable.md)) |

### Variantes d'ordre (D1)

| | A : Postfix → API → relais (retenue) | B : Postfix + relais → API |
|---|---|---|
| Suite | Postfix devant Mailpit (jalon 2), API Phoenix (jalons 3 à 6), relais Elixir et retrait de Mailpit (jalons 7 et 8) | Postfix et relais Elixir en LMTP vers l'API PHP, puis API Phoenix |
| Demande 1 (retirer Mailpit) | satisfaite au jalon 8 seulement | satisfaite plus tôt |
| Filet pendant la bascule de l'API | Mailpit garde chaque mail 7 jours : rejeu en retirant le tag `relayed` | spool du relais Elixir, encore jeune |
| Coûts | Mailpit et relais PHP maintenus plus longtemps (D27, D28) | relais recetté deux fois (API PHP puis Phoenix) ; ID D9 écrits dans MySQL ; pas de synchronisation des domaines ([008-06](008-06-domaines-synchronises.md)) avant Phoenix |

### Hébergement de l'API (D4)

| Critère | VPS unique (Postfix, relais, API) | Mails à la maison, API sur un VPS séparé | Tout à la maison (écarté) |
|---|---|---|---|
| Disponibilité | une machine pour tout | l'API publique ne dépend pas de la box | API coupée avec la box |
| Exposition | 25 et 443 sur `IP_DU_SERVEUR` (80 selon [003-09](003-09-release-proxy-tls-et-preproduction.md)) | 25 à la maison, 443 sur le VPS | redirection 443 sur la box, `ufw allow 443/tcp` |
| Relais → API | local : `AddHost=api.mondomaine.fr:host-gateway` dans le Quadlet du relais (à vérifier), ufw du sous-réseau Podman du relais vers 443, certificat inchangé | Internet | pas de hairpin NAT ([Partie 1](../../../docs/mailpit/01-podman.md)) : résolution locale obligatoire |
| `allowed_ips` / `trusted_proxies` | sous-réseau Podman du relais / adresse du proxy vue par Phoenix | IP publique de la box / adresse du proxy | idem VPS unique |
| Sauvegardes, coût | chiffrées hors du serveur (D26) ; un VPS | idem ; un VPS de plus | idem ; aucun |

## Décisions D1 à D30

### D1 — Ordre des bascules · proposée, accord de l'utilisateur attendu
**Contexte** : trois briques à remplacer ; le contrat gelé (D2, D3) permet plusieurs ordres. **Décision** : variante A (tableau ci-dessus). **Conséquences** : Mailpit reste en service jusqu'au jalon 8, la demande 1 n'est entièrement satisfaite qu'alors ; le relais Elixir se développe dès que 001-03 à 001-06 sont faits, en parallèle des jalons 3 à 6, mais le jalon 7 n'est clos qu'après [003-09](003-09-release-proxy-tls-et-preproduction.md), [004-11](004-11-compatibilite-sdk-et-parite.md) et [005-09](005-09-utilisateurs-et-page-statut.md) ; matrice en [001-07](001-07-strategie-de-bascule-et-communication.md). **Écartée** : B, faute de filet pendant la bascule de l'API.

### D2 — Contrat relais → API gelé · proposée
**Contexte** : le relais appelle `POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}` et `POST /v1/health`. **Décision** : routes, codes, textes d'erreur et en-têtes identiques : JSON du mail au format Mailpit, pièces séparées avec `X-Content-SHA256`, troncature négociée par `413` et `max_body_size`. Écarts inévitables au registre de [001-03](001-03-specification-du-contrat-v1.md). Seule extension : `GET /v1/relay/domains` ([004-10](004-10-route-des-domaines-acceptes.md)), Phoenix seulement. **Conséquences** : toute paire relais PHP ou Elixir / API PHP ou Phoenix fonctionne ; 001-03 et 001-04 font foi. **Écartés** : mail brut envoyé à l'API, préfixe `/v2` (bascule en un temps, sans retour arrière).

### D3 — Routes développeurs gelées · proposée
**Contexte** : SDK 0.1.0 publié ; jetons de liste `mpt_…` stockés en SHA-256 hexadécimal ([TokenRepository.php](../../../api/src/Persistence/TokenRepository.php)). **Décision** : les cinq routes restent identiques ; empreintes reprises telles quelles, jetons existants valides ; ordre des clés JSON hors contrat (JSON décodé comparé). **Conséquences** : aucun changement de code du SDK ([009-03](009-03-sdk-et-utilisateurs.md) publie une 0.1.1 de documentation). **Écartés** : nouveau hachage (jetons à recréer) ; `Jason.OrderedObject`, sauf si un client se révèle dépendre de l'ordre.

### D4 — Hébergement de l'API · proposée, accord de l'utilisateur attendu
**Contexte** : OVH Perso n'exécute pas la BEAM. **Décision** : même VPS Debian 13 que Postfix si le serveur de mails est un VPS ; VPS séparé s'il est à la maison (grille ci-dessus). Un seul nœud (D24). API et relais lancés de la même façon : Podman Quadlet, comme la V1. **Conséquences** : DNS, TLS, filtre IP et sauvegardes changent ([003-08](003-08-serveur-postgresql-et-sauvegardes.md), [003-09](003-09-release-proxy-tls-et-preproduction.md)) ; contrôle en préproduction par les lignes `[ip-filter]` du journal. **Écartés** : OVH Perso ; API publique derrière la box.

### D5 — PostgreSQL · proposée
**Contexte** : la base MySQL d'OVH Perso ne suit pas l'API. **Décision** : PostgreSQL de Debian 13, reprise des données MySQL ([006-02](006-02-reprise-des-donnees.md)). **Conséquences** : upsert, JSON et collations à traduire ; `now()` vaut le début de la transaction, les dates viennent donc de l'application. **Écartés** : MySQL 8.4 (dépôt Oracle, hors Debian) ; MariaDB (collations, JSON et upsert différents). Oban n'est pas un argument : il aurait un moteur MySQL depuis la 2.17 (à vérifier), et D16 s'en passe.

### D6 — Collations · proposée, essai E6
**Contexte** : `utf8mb4_0900_ai_ci` ignore casse et accents partout, y compris sur les adresses et l'ID du mail (MSG-21). **Décision** : base en `C.UTF-8` ; collation ICU non déterministe `ci_ai` (`und-u-ks-level1`) seulement pour l'unicité de `users.username`, `organizations.name`, `teams.name`, `lists.name` ; tout le reste en `C` (ID public, adresses en minuscules, motifs, préfixes, domaines, empreintes) ; aucun `LIKE` ni regex sur une colonne `ci_ai` (test dédié) ; `REINDEX` après une montée de version d'ICU. **Conséquences** : écarts « accents » et « casse de l'ID » au registre ; la règle V1 « renommage `unchanged` si nom strictement identique » est à retester ; fournisseur de la collation par défaut (`libc`, ou `builtin` à partir de PG 17, à vérifier) noté en E6. **Écarté** : `citext` (casse seulement). **Repli évalué en E6** : colonne `name_key` calculée en Elixir, avec index unique ordinaire.

### D7 — LMTP et spool durable · proposée, essais E1 et E3
**Contexte** : en V1, Mailpit sert de file, de copie brute et de compteurs ; le relais PHP le lit. **Décision** : Postfix livre en LMTP au relais, qui écrit brut, enveloppe et métadonnées dans un spool (unité atomique, fsync, renommage sans écrasement) puis répond `250 2.0.0 <ID> mis en file`. Un worker relaie comme la V1 : plus ancien d'abord, un à la fois, nouvel essai de 30 s à 1 h sans limite. **Conséquences** : la file Postfix n'est qu'un tampon quand le relais est arrêté ; détail en [007-02](007-02-serveur-lmtp.md) et [007-03](007-03-spool-durable.md). **Écartés** : `pipe(8)` (un processus par mail) ; relayer pendant la session LMTP (Postfix dépendrait de l'API).

### D8 — Jamais de rebond · proposée, essai E1
**Contexte** : un `5xx` après acceptation devient un avis de non-remise vers un expéditeur souvent falsifié. **Décision** : aucun étage interne ne répond `5xx` après Postfix ; en LMTP, le relais ne refuse jamais qu'avec `421`, `451 4.3.0` ou `452 4.3.1` ; il annonce `8BITMIME`, `SMTPUTF8`, `PIPELINING`, `ENHANCEDSTATUSCODES` (les deux derniers sont exigés par la RFC 2033), pas de `SIZE` inférieur à `message_size_limit` ; refus définitif de l'API → `failed/` du spool ; `soft_bounce=yes` sur les transports internes (`mailpit`, puis `amnesic`) ; socle « rien ne sort » : `default_transport` et `local_transport` en `error`, `smtpd_relay_restrictions = reject_unauth_destination` sans `permit_mynetworks`, `delay_warning_time = 0h`. **Conséquences** : tests anti-rebond aux jalons 2 et 7. **Écarté** : refuser dans le relais.

### D9 — ID d'un mail · proposée
**Contexte** : l'ID venait de Mailpit (base62, 22 caractères). **Décision** : base32 minuscule de 26 caractères, issu des 16 premiers octets de SHA-256(longueur‖brut ‖ longueur‖rcpt1 ‖ …) ; brut = flux LMTP dé-bourré avec le `Received` de notre Postfix. Stable tant que Postfix relivre la même file aux mêmes destinataires : même code pour tous, limite de destinataires du transport ≥ `smtpd_recipient_limit`. **Conséquences** : accepté par l'expression V1 `^[A-Za-z0-9_-]{1,64}$` ; doublon visible, jamais de perte, dans les cas résiduels (coupure entre deux réponses, éclatement par domaine en [008-02](008-02-bascule-progressive-par-domaine.md), `postsuper -r`). **Écartés** : ID aléatoire (doublon à chaque nouvel essai), ID de file Postfix (réutilisé), `Message-ID` (absent ou falsifiable).

### D10 — `Created` · proposée
**Contexte** : `since` et le tri `created_at DESC, id DESC` exigent des dates croissantes. **Décision** : `max(horloge UTC en ms, dernier Created + 1 ms)`, calculé par le seul propriétaire du spool, dernier `Created` persisté. **Conséquences** : un mail retenu par Postfix est daté de sa remise au relais (écart au registre) ; WARN si l'horloge du relais s'écarte de plus de 1 s du `time` de `POST /v1/health`. **Écartés** : en-tête `Date` (fourni par l'expéditeur).

### D11 — Bcc · proposée
**Contexte** : depuis Postfix 3.0, `message_drop_headers` retire l'en-tête `Bcc` des mails reçus. **Décision** : Bcc = union des destinataires d'enveloppe absents de `To`/`Cc` (minuscules) et de l'en-tête `Bcc` s'il subsiste, sans doublon ; `local_header_rewrite_clients =` (vide). **Conséquences** : `message_drop_headers` tranché en [002-03](002-03-transport-vers-mailpit-et-file.md) (parité pour `Bcc` et `Return-Path` : `content-length, resent-bcc`, ces deux en-têtes étant retirés, EC-15).

### D12 — Champs Mailpit sans équivalent · proposée, essai E4
**Décision** : `Tags` `[]` ou `X-Tags` ; `Username` `null` ; `Snippet` selon l'algorithme Mailpit reproduit d'après le corpus ; `Size` = taille du brut ; `Attachments` = nombre de pièces `attachment` ; `payload` et `source_ip` gardés par l'API ; enveloppe SMTP gardée dans `meta.json` du spool, jamais envoyée à l'API ([007-06](007-06-worker-et-client-api.md)) ; analyse figée dans le spool à la première réussite. Noms d'en-têtes canonisés comme Mailpit (Go `net/textproto`, `Message-Id`), à confirmer par le relevé de [001-05](001-05-corpus-mime-de-reference.md). **Écarté** : casse d'origine (écart sans bénéfice pour les clients).

### D13 — Dashboard sans LiveView · proposée
**Contexte** : Dashboard V1 rendu côté serveur, CSP `default-src 'none'`, fonctionne sans JS. **Décision** : contrôleurs et HEEx ; ni LiveView, ni Tailwind, ni esbuild ; aucun script ni style en ligne ; vrais formulaires POST ; `dashboard.css`, `dashboard.js` et Inter repris. **Conséquences** : le générateur Phoenix 1.8 ajoute Tailwind, daisyUI et un script de thème en ligne (à vérifier), retirés en 001-06 ; `<.link method="post">` dépend de JS ; HEEx demande la dépendance `phoenix_live_view` (à vérifier) ; en-têtes V1 posés par un plug dédié ([005-01](005-01-gabarit-design-system-et-securite.md)). **Écartés** : LiveView, Tailwind.

### D14 — `wait` par PubSub · proposée, essai E7
**Décision** : abonnement à Phoenix.PubSub avant la première vérification ; diffusion après commit par `POST /v1/messages` (mail complet sans pièce) et par la réception des pièces ; relecture à chaque notification ; revérification de secours toutes les 5 s ; aucune connexion Ecto tenue ; délais Bandit et proxy ≥ 90 s. **Écartés** : boucle SQL qui garde une connexion ; `LISTEN/NOTIFY` (inutile avec un seul nœud).

### D15 — Limite de requêtes · proposée
**Décision** : seaux en PostgreSQL (mise à jour atomique), recharge commune toutes les 120 s, heure de l'application en paramètre, sémantique V1 identique ([004-07](004-07-limite-de-requetes.md)). **Écarté** : compteurs en mémoire (perdus au redémarrage).

### D16 — Tâches de fond · proposée
**Décision** : GenServer et `pg_try_advisory_lock`, repassage immédiat s'il reste un paquet (MNT-04) ; la commande manuelle prend le même verrou, en mode bloquant. **Écarté** : Oban (dépendance et tables).

### D17 — Mots de passe · proposée, essai E5
**Contexte** : hachés `password_hash` bcrypt `$2y$` ([PasswordPolicy.php](../../../api/src/Auth/PasswordPolicy.php)). **Décision** : `$2y$` réécrit en `$2b$` avant vérification, réhaché à la connexion. **Conséquences** : la vérification est refaite sur les hachés réels exportés, avant la bascule ([006-02](006-02-reprise-des-donnees.md), critère « go » du jalon 6 en [001-07](001-07-strategie-de-bascule-et-communication.md)). **Écartée** : réinitialisation forcée de tous les comptes.

### D18 — Nommage · proposée
**Décision** : tables sans `mailpit_` ; textes neutres dans l'interface ; `mpt_` et `/v1/...` gardés ; Phoenix accepte `Mailpit-Label` et `Relay-Label` dès le jalon 4 ; le relais Elixir envoie `Mailpit-Label` jusqu'à [009-04](009-04-retrait-du-code-v1.md), `Relay-Label` ensuite.

### D19 — Arborescence · proposée
**Décision** : `v2/api`, `v2/relay`, `v2/postfix`, `v2/contract` ; V1 inchangée dans `api/` et `relay/` (correctifs seulement) ; README réécrits en [009-02](009-02-readme-et-documentation-de-reference.md), puis code V1 supprimé et `v2/*` déplacé à la racine en [009-04](009-04-retrait-du-code-v1.md).

### D20 — Domaines acceptés par Postfix · proposée
**Contexte** : regex V1 de production `@([a-z0-9-]+\.)?mail\.amnesic\.dev$` (proposition citée plus haut). **Décision** : base statique pendant toute la V2 (domaine de test et un niveau de sous-domaine, table `regexp:` ou `pcre:`) plus les domaines externes des organisations ; les mails « non attribués » restent acceptés, visibles des super administrateurs et purgés par la rétention ; synchronisation des domaines externes après le jalon 6 ([008-06](008-06-domaines-synchronises.md)) par fichier candidat, unité systemd `.path` de l'hôte qui valide, `postmap` et version précédente gardée. **Amendement** (rendu par [004-10](004-10-route-des-domaines-acceptes.md), décidé en [008-06](008-06-domaines-synchronises.md), écart EC-22) : après la synchronisation, tout domaine déclaré par une organisation est accepté, y compris un sous-domaine à deux niveaux de la base (`a.b.test.mondomaine.fr`) ; non déclaré, il reste refusé. **Conséquences** : code de rejet (550 ou 554) tranché en [002-02](002-02-domaines-acceptes.md).

### D21 — Relais en conteneur, LMTP sur socket · proposée, essai E2
**Décision** : release dans un conteneur Podman (Quadlet), réseau dédié, sortie HTTPS seulement, volume du spool ; socket Unix `lmtp` dans un sous-dossier dédié de `/var/spool/postfix/private/` par instance (`amnesic-relay`, `amnesic-relay-preprod`), nexthop `unix:private/amnesic-relay/lmtp` ; dossier en `2750`, propriétaire l'UID du relais, groupe `postfix` ; relais membre du groupe `postfix` (`GroupAdd=`), groupe de la socket posé par `File.chgrp/2`, bit setgid en filet ; socket en `0660` ; seul ce sous-dossier est monté dans le conteneur, jamais tout `private/` (tout est confirmé ou amendé par E2) ; repli : TCP local avec secret ; actions sur l'hôte (`postmap`, `postqueue -f`, lecture de la file) par des unités systemd de l'hôte.

### D22 — Sessions du Dashboard · proposée
**Contexte** : le cookie signé par défaut de Phoenix resterait valable après déconnexion, serait lisible sans `encryption_salt` et en `SameSite=Lax`. **Décision** : table `dashboard_sessions` (empreinte du jeton, `user_id`, `last_seen_at` au plus une fois par minute, empreinte des identifiants), supprimée à la déconnexion, au changement ou à la réinitialisation du mot de passe et à la suppression du compte ; cookie `HttpOnly`, `Secure`, `SameSite=Strict`, chemin `base_path + /v1/app` (nom proposé : `amnesic_session`).

### D23 — Jetons du relais · proposée
**Contexte** : un seul jeton partagé, rotation avec une fenêtre de `401` (AUTH-06). **Décision** : plusieurs jetons acceptés, chacun libellé, comparés en temps constant ; un jeton par relais ; celui du relais PHP révoqué en [008-05](008-05-retrait-de-mailpit-et-du-relais-php.md).

### D24 — Un seul nœud · proposée
**Décision** : un nœud BEAM pour l'API (PubSub local, pièces sur disque local) ; multi-nœud reporté en V2.x.

### D25 — OPTIONS et CORS · proposée
**Décision** : API : `OPTIONS` → `405` avec `Allow` (écart avec le `200` de Slim, au registre), pas de CORS ; Dashboard : `405` comme en V1.

### D26 — Sauvegardes · proposée
**Décision** : deux jeux. **Configuration**, gardée longtemps : pour l'API, `pg_dump --exclude-table-data` des mails, pièces, destinataires, pings et tentatives, plus les fichiers non secrets ; chiffrée hors du serveur. **Secrets** : archive chiffrée à part (`age` ou `gpg`, au choix de l'exploitant). Mails, pièces, spool du relais et file de Postfix ne sont **pas** sauvegardés (promesse « amnesic ») ; après une perte, le spool se reconstruit ([008-03](008-03-recette-de-bout-en-bout.md) le teste) et les mails perdus le restent, ce que dit la documentation. Restauration testée. **Conséquences** : sauvegarde du serveur de mails en [002-12](002-12-bascule-documentation-et-observation.md) (Postfix, puis le relais Elixir), de l'API et de PostgreSQL en [003-08](003-08-serveur-postgresql-et-sauvegardes.md) ; sur un même VPS, les deux restent distinctes et sans recouvrement.

### D27 — Mailpit épinglé · proposée
**Décision** : image épinglée sur une version précise, sans `AutoUpdate=registry`, de la capture du corpus ([001-05](001-05-corpus-mime-de-reference.md)) au retrait ([008-05](008-05-retrait-de-mailpit-et-du-relais-php.md)).

### D28 — Préproduction · proposée
**Décision** : `preprod.test.mondomaine.fr` routé par `transport_maps` vers une chaîne séparée (Mailpit `127.0.0.1:1026` et son relais PHP vers l'API de préproduction, puis relais Elixir en LMTP) ; le relais PHP de production n'est jamais repointé.

### D29 — Taille des mails · proposée
**Contexte** : le défaut Postfix (10 240 000 octets) refuserait une pièce de 8 Mo encodée en base64. **Décision** : `message_size_limit = 52428800` à tous les étages, `queue_minfree` explicite, spool sur un volume distinct de PostgreSQL, `RELAY_SPOOL_MIN_FREE` → `452`.

### D30 — Pas de filtrage anti-spam · proposée
**Décision** : ni `postscreen` ni DNSBL ; `smtpd_helo_required = no` ; seulement `disable_vrfy_command`, `reject_unauth_pipelining`, `smtpd_discard_ehlo_keywords = dsn`, `inet_protocols = ipv4`.

## Comportements à préserver

Aucun code ici. Les décisions qui changent un comportement V1 le disent et renvoient au registre de [001-03](001-03-specification-du-contrat-v1.md) : ordre des clés JSON (D3), horloge de `received_at` (D5), accents, casse de l'ID et noms sous ICU (D6), format d'ID (D9), date `Created` (D10), réveil de `wait` (D14), en-tête `Relay-Label` (D18), sous-domaines à deux niveaux déclarés (D20, EC-22), sessions du Dashboard (D22, EC-24), `OPTIONS` (D25).

## Tests

Pas de test automatique : relecture. Chaque décision « proposée, essai En » est confirmée par l'essai correspondant de [001-02](001-02-essais-de-faisabilite.md).

## Critères d'acceptation

- [ ] D1 à D30 écrites ici, chacune avec un statut ; aucune autre étape ne les redéfinit.
- [ ] Accord écrit de l'utilisateur sur D1 et D4, grille D4 remplie.
- [ ] D6, D7, D8, D12, D14, D17, D21 passées à « validée » ou « amendée » après E1 à E7 ; les autres, à la relecture commune.
- [ ] Versions cibles reportées dans `.tool-versions` ([001-06](001-06-socle-elixir-et-ci.md)).
- [ ] Chaque écart nommé ci-dessus présent au registre de 001-03.

## Points d'attention

Questions ouvertes et étape qui les tranche :

- Situation réelle du serveur de mails (VPS ou maison) : ici, avant le jalon 2.
- Port 80 pour l'API : [003-09](003-09-release-proxy-tls-et-preproduction.md).
- Code de rejet hors domaine (550 ou 554) et `message_drop_headers` : [002-02](002-02-domaines-acceptes.md), [002-03](002-03-transport-vers-mailpit-et-file.md).
- Collation ICU ou `name_key` : E6.

> ⚠️ Une décision amendée après un essai doit être corrigée ici d'abord ; les autres étapes y renvoient sans la recopier.
