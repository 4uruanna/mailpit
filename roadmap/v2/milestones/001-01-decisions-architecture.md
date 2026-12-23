# Étape 1.1 — Décisions d'architecture

> **Jalon** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) · **Dépend de** : aucune · **Taille** : M

## Objectif

Les trente décisions qui cadrent la V2 (D1 à D30) sont écrites ici, et seulement ici, en ADR courtes : contexte, décision, conséquences, alternatives écartées. Chacune a un statut. D1 et D4 sont « validée (accord de l'utilisateur) ». D5, D7, D20 et D24, qui mettent tout en PostgreSQL, sont « validée sur le principe (accord de l'utilisateur), modalités confirmées par En » : l'essai nommé de [1.2](001-02-essais-de-faisabilite.md) confirme ou amende les modalités. Les autres sont « proposée », puis « validée » ou « amendée » après l'essai qui les concerne (E1 à E8) ou, sans essai, à la relecture commune (point 1 du travail).

## Existant V1

La V1 n'a pas d'ADR : ses choix sont répartis dans les README et les commentaires de configuration.

- Réception : Mailpit en conteneur Podman (Quadlet), image `docker.io/axllent/mailpit:latest` avec `AutoUpdate=registry`, filtre `MP_SMTP_ALLOWED_RECIPIENTS`, rétention `MP_MAX_MESSAGES=4096` et `MP_MAX_AGE=7d` ([Partie 1](../../../docs/mailpit/01-podman.md)). Le tutoriel admet un serveur chez soi, derrière une box : bail DHCP fixe, redirection du port 25, pas de hairpin NAT ([Partie 1](../../../docs/mailpit/01-podman.md#serveur-à-la-maison-derrière-une-box), [Partie 5](../../../docs/mailpit/05-maintenance.md#serveur-à-la-maison)).
- Relais PHP : webhook de Mailpit et lecture de son API, tags `relayed` et `relay-failed`, ping de santé toutes les 30 s ([relay/README.md](../../../relay/README.md), [Partie 7](../../../docs/mailpit/07-relay.md)).
- API et Dashboard : PHP 8.5, Slim, MySQL en `utf8mb4_0900_ai_ci`, sur OVH Perso ([api/README.md](../../../api/README.md), [schema.sql](../../../api/sql/schema.sql), [config.example.php](../../../api/config.example.php)) ; pièces jointes en fichiers hors de la base ([FileStore.php](../../../api/src/Persistence/FileStore.php)).
- Domaines : une seule regex de Mailpit, tenue à la main ; déclarer un domaine dans le Dashboard ne change rien à la réception (DOM-01 à DOM-03, [inventaire 06](../inventaire/06-mailpit-ops.md)). Domaines et sous-domaines « non attribués » : [proposition organisations, équipes, membres](../../../docs/propositions/organisations-equipes-membres.md).
- Sauvegardes : facultatives pour Mailpit ([Partie 5](../../../docs/mailpit/05-maintenance.md#données-et-sauvegardes)) ; aucune procédure pour l'API. SDK npm `amnesic-mail-sdk` 0.1.0, publié et figé ([sdk/README.md](../../../sdk/README.md)).

## Travail à réaliser

1. Consigner l'accord de l'utilisateur, acquis : D1 (l'API d'abord, puis la réception), D4 (une machine à la maison, au disque non chiffré) et le stockage de tout en PostgreSQL, mails, pièces jointes, file du relais et domaines (D5, D7, D20, D24). Relire les autres ADR avec lui ; passer à « validée » ou « amendée », à cette relecture, chaque décision qui n'attend aucun essai. Lui faire trancher une par une les valeurs proposées d'EC-34 à EC-37 (D12) et celle de l'en-tête `Bcc` ajouté par Mailpit (EC-20).
2. **À faire en premier, avant toute autre étape** (une demi-heure) : contrôler les faits dont dépend D4. Date et résultat sont notés ici, sans l'adresse IP.
   - **Accès à Internet, bloquant** : IP publique fixe (option du contrat du fournisseur d'accès) ; pas de NAT partagé (l'adresse WAN affichée par la box est l'IP publique) ; port 25 entrant ouvert, prouvé par un essai de l'extérieur (avec une redirection et une écoute provisoires si rien n'écoute encore). Si l'un des trois manque, D4 est revue avec l'utilisateur avant la suite.
   - **Relevé** : matériel de la machine (processeur, mémoire, disque) et endroit où tournent aujourd'hui Mailpit et le relais PHP, sur la future machine ou sur un autre serveur. Si Mailpit reçoit déjà derrière cette box, le port 25 entrant est prouvé.

   L'état des lieux complet est fait en [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md), le déménagement éventuel en [2.2](002-02-reception-v1-sur-la-machine.md). [2.3](002-03-box-dns-et-resolution-locale.md) configure la box et rejoue ces contrôles.
3. Reporter les versions cibles dans `.tool-versions` et les Containerfile de [1.6](001-06-socle-elixir-et-ci.md).
4. Après chaque essai de [1.2](001-02-essais-de-faisabilite.md), passer la décision visée (ou ses modalités) à « validée » ou « amendée », avec un lien vers le compte rendu.
5. Inscrire au registre des écarts de [1.3](001-03-specification-du-contrat-v1.md) chaque décision qui change un comportement observable : D3 (ordre des clés, EC-02), D4 (port 80 non redirigé, EC-31), D5 (horloge de `received_at`, EC-11), D6 (EC-05, EC-06, EC-25), D7 (EC-12, EC-20, EC-23, EC-33), D9 (EC-09), D10 (EC-10), D11 (EC-15), D12 (`Message-ID` absent, `Return-Path`, tags des adresses `nom+tag@…`, en-têtes illisibles, EC-34 à EC-37), D13 (EC-29), D14 (réveil de `wait`, EC-13), D18 (EC-08, EC-19, EC-26), D20 (domaine déclaré accepté aussitôt, EC-21 ; sous-domaine à deux niveaux, EC-22), D22 (sessions, EC-24), D23 (page Statut par relais, EC-27 ; champ `label`, EC-32), D25 (EC-01), D29 et D30 (réponses SMTP, EC-16).
6. Tenir la liste des questions ouvertes (Points d'attention) : chacune nomme l'étape qui la tranche.

### Versions cibles

| Composant | Cible | Remarque |
|---|---|---|
| Système | Debian 13 | la machine à la maison (D4) et la base de toutes les images ; Debian 12 (annexe de la [Partie 1](../../../docs/mailpit/01-podman.md), Podman sans Quadlet) n'est pas pris en charge par la V2 |
| Postfix | paquets `postfix` et `postfix-pgsql` de Debian 13 (3.10, à vérifier) | `postfix-pgsql` pour lire les domaines dans PostgreSQL (D20, E8) ; mises à jour par `unattended-upgrades` |
| PostgreSQL | paquet de Debian 13 (17, à vérifier) | ICU de Debian 13 ; `LIKE` sur collation non déterministe seulement à partir de PG 18 |
| Erlang/OTP, Elixir | OTP 28, Elixir 1.19 (à vérifier) | fixées dans `.tool-versions` ; paquets Debian peut-être plus anciens (à vérifier) : release construite sur Debian 13 |
| Phoenix, Bandit | Phoenix 1.8, Bandit 1.x | sans LiveView, Tailwind ni esbuild (D13) |
| Node.js | 22 et 24 | comme le job `sdk` ; suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)) |

### Options d'ordre (D1)

| Option | Déroulé | Verdict |
|---|---|---|
| **API, puis réception** (retenue) | API Phoenix et PostgreSQL sur la machine, alimentés par Mailpit et le relais PHP inchangés (jalon 6) ; puis Postfix et le relais Elixir remplacent ensemble Mailpit et le relais PHP (jalon 9) | relais Elixir recetté une fois, contre Phoenix ; Mailpit sert de filet de rejeu pendant la bascule de l'API ; coût : Mailpit et relais PHP maintenus jusqu'au jalon 9 (D27, D28) |
| Postfix en frontal de Mailpit, puis API, puis relais (première version de la roadmap) | Postfix prend le port 25 et livre à Mailpit ; l'API ensuite ; le relais Elixir enfin | écartée : refusée par l'utilisateur, Mailpit est à retirer, pas à garder derrière Postfix |
| Réception d'abord, vers l'API PHP | Postfix et le relais Elixir livrent à l'API PHP ; l'API Phoenix ensuite | écartée : relais recetté deux fois ; ID D9 écrits dans MySQL ; vue des domaines ([4.10](004-10-vue-des-domaines-acceptes.md)) absente avant Phoenix |
| Tout en une bascule | Postfix, relais Elixir et API Phoenix mis en production ensemble | écartée : retour arrière le plus lourd, trois briques à la fois, aucun filet de rejeu |

### Hébergement retenu (D4)

Une seule machine Debian 13, chez l'exploitant, derrière une box à IP publique fixe (`IP_DU_SERVEUR`), porte toute la V2 et sa préproduction. Sa mise en place est le [jalon 2](002-machine-a-la-maison.md).

- **Box** ([2.3](002-03-box-dns-et-resolution-locale.md)) : bail DHCP fixe ; redirections TCP `25` et `443` vers la machine ; `2525` ouvert seulement pour les recettes de [8.6](008-06-chaine-de-preproduction.md) et [9.1](009-01-recette-de-bout-en-bout.md), fermé en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) au plus tard ; aucun `80` : certificats par DNS-01 chez OVH, comme la [Partie 4](../../../docs/mailpit/04-tls.md).
- **DNS** (zone OVH, qui reste chez OVH) : `mail.mondomaine.fr` (MX) inchangé, sauf son enregistrement A si Mailpit déménage en [2.2](002-02-reception-v1-sur-la-machine.md) ; `api-preprod.mondomaine.fr` vers la box dès [3.9](003-09-release-proxy-tls-et-preproduction.md) ; `api.mondomaine.fr` passe d'OVH Perso à la box en [6.5](006-05-bascule-de-production.md), TTL de 300 s dès J-2.
- **Résolution locale** : sans hairpin NAT, les services de la machine joignent l'API par `AddHost=` dans les Quadlets et par `/etc/hosts` de l'hôte (à vérifier, [2.3](002-03-box-dns-et-resolution-locale.md)). IPv4 seulement.
- **Coupures** : une coupure de courant, de box ou d'accès coupe l'API et la réception. Les expéditeurs réessaient (pas de perte) ; les clients du SDK reçoivent des erreurs de connexion pendant la coupure. C'est annoncé ([1.7](001-07-strategie-de-bascule-et-communication.md)) et suivi ([2.7](002-07-supervision-et-coupures.md)). Les sauvegardes partent hors de la maison (D26, [2.5](002-05-sauvegardes-hors-de-la-maison.md)).
- **Disque** : non chiffré, par choix de l'utilisateur ; conduite à tenir si la machine est volée en [2.5](002-05-sauvegardes-hors-de-la-maison.md).
- **Écartés** : OVH Perso, qui n'exécute pas la BEAM ; un VPS unique ; l'API sur un VPS séparé de la réception. L'utilisateur veut tout héberger chez lui.

## Décisions D1 à D30

### D1 — Ordre des bascules · validée (accord de l'utilisateur)
**Contexte** : trois briques à remplacer ; le contrat gelé (D2, D3) permet plusieurs ordres ; l'utilisateur a choisi « l'API, puis Postfix et le relais ». **Décision** : deux bascules de production, dans cet ordre : l'API ([jalon 6](006-bascule-de-l-api.md) : API Phoenix et PostgreSQL sur la machine à la maison, alimentés par Mailpit et le relais PHP inchangés), puis la réception ([jalon 9](009-bascule-de-la-reception.md) : Postfix et le relais Elixir remplacent ensemble Mailpit et le relais PHP ; Mailpit retiré). Postfix ne se place jamais devant Mailpit. **Conséquences** : le relais Elixir n'est recetté et mis en production qu'une fois, contre Phoenix ; Mailpit reste la réception de production jusqu'au jalon 9 et le filet de rejeu pendant la bascule de l'API ; la combinaison relais Elixir → API PHP n'existe jamais ; le relais Elixir se développe dès 1.2 à 1.6 et [2.4](002-04-serveur-postgresql.md), en parallèle des jalons 3 à 6, mais le [jalon 7](007-relais-elixir.md) n'est clos qu'après [3.9](003-09-release-proxy-tls-et-preproduction.md), [4.11](004-11-compatibilite-sdk-et-parite.md), [5.9](005-09-page-statut.md) et [8.1](008-01-installation-et-socle-sans-envoi.md) ; matrice en [1.7](001-07-strategie-de-bascule-et-communication.md). **Écartées** : les trois autres options du tableau ci-dessus.

### D2 — Contrat relais → API gelé · proposée
**Contexte** : le relais appelle `POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}` et `POST /v1/health`. **Décision** : routes, codes, textes d'erreur et en-têtes identiques : JSON du mail au format Mailpit, pièces séparées avec `X-Content-SHA256`, troncature négociée par `413` et `max_body_size`. Écarts inévitables au registre de [1.3](001-03-specification-du-contrat-v1.md). Aucune extension : la route `GET /v1/relay/domains` de la première version est abandonnée ; Postfix lit les domaines dans PostgreSQL (D20). **Conséquences** : les relais PHP et Elixir parlent à l'API PHP comme à Phoenix ; 1.3 et 1.4 font foi. **Écartés** : mail brut envoyé à l'API, préfixe `/v2` (bascule en un temps, sans retour arrière).

### D3 — Routes développeurs gelées · proposée
**Contexte** : SDK 0.1.0 publié ; jetons de liste `mpt_…` stockés en SHA-256 hexadécimal ([TokenRepository.php](../../../api/src/Persistence/TokenRepository.php)). **Décision** : les cinq routes restent identiques ; empreintes reprises telles quelles, jetons existants valides ; ordre des clés JSON hors contrat (JSON décodé comparé). **Conséquences** : aucun changement de code du SDK ([10.3](010-03-sdk-et-utilisateurs.md) publie une 0.1.1 de documentation). **Écartés** : nouveau hachage (jetons à recréer) ; `Jason.OrderedObject`, sauf si un client se révèle dépendre de l'ordre.

### D4 — Hébergement : une machine à la maison · validée (accord de l'utilisateur)
**Contexte** : OVH Perso n'exécute pas la BEAM ; l'utilisateur veut tout héberger chez lui. **Décision** : une seule machine Debian 13, chez l'exploitant, derrière une box à IP publique fixe (`IP_DU_SERVEUR`), porte Postfix, le relais Elixir, l'API Phoenix, nginx, PostgreSQL, Certbot et la préproduction (D28) ; box, DNS et résolution locale comme décrit plus haut ; IPv4 seulement. Un seul nœud (D24). Disque non chiffré, par choix de l'utilisateur. API et relais lancés comme la V1 : Podman Quadlet. Si Mailpit et le relais PHP tournent aujourd'hui ailleurs, ils sont d'abord déplacés sur la machine, sans changer de logiciel ([2.2](002-02-reception-v1-sur-la-machine.md)). **Conséquences** : une coupure de courant, de box ou d'accès coupe l'API et la réception ; les expéditeurs réessaient, les clients du SDK reçoivent des erreurs de connexion ([1.7](001-07-strategie-de-bascule-et-communication.md), [2.7](002-07-supervision-et-coupures.md)) ; sauvegardes hors de la maison (D26) ; si la machine est volée, le voleur lit les mails gardés, les hachés de mots de passe et les secrets : risque accepté, conduite à tenir en [2.5](002-05-sauvegardes-hors-de-la-maison.md) ; sans `80`, une URL `http://` venue d'Internet n'aboutit plus (EC-31) ; filtre IP (`allowed_ips`, `trusted_proxies`) contrôlé en préproduction par les lignes `[ip-filter]` du journal ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; OVH Perso retiré en [6.7](006-07-retrait-d-ovh.md), la zone DNS reste chez OVH. **Écartés** : OVH Perso (pas de BEAM) ; VPS unique ; API sur un VPS séparé ; chiffrement du disque.

### D5 — PostgreSQL · validée sur le principe (accord de l'utilisateur), modalités confirmées par E3 et E8
**Contexte** : la base MySQL d'OVH Perso ne suit pas l'API ; l'utilisateur veut tout en base. **Décision** : PostgreSQL de Debian 13 sur la machine ([2.4](002-04-serveur-postgresql.md)) garde tout ce que la V2 conserve : données de l'API (reprises de MySQL en [6.2](006-02-reprise-des-donnees.md)), mails et pièces jointes (D24), file du relais (D7), domaines lus par Postfix (D20). Une base par usage et par instance : `amnesic`, `amnesic_preprod`, `amnesic_relay`, `amnesic_relay_preprod`. **Conséquences** : upsert, JSON et collations à traduire ; `now()` vaut le début de la transaction, les dates viennent donc de l'application ; le disque de PostgreSQL porte les mails (budget en 2.4). **Écartés** : MySQL 8.4 (dépôt Oracle, hors Debian) ; MariaDB (collations, JSON et upsert différents). Oban n'est pas un argument : il aurait un moteur MySQL depuis la 2.17 (à vérifier), et D16 s'en passe.

### D6 — Collations · proposée, essai E6
**Contexte** : `utf8mb4_0900_ai_ci` ignore casse et accents partout, y compris sur les adresses et l'ID du mail (MSG-21). **Décision** : base en `C.UTF-8` ; collation ICU non déterministe `ci_ai` (`und-u-ks-level1`) seulement pour l'unicité de `users.username`, `organizations.name`, `teams.name`, `lists.name` ; tout le reste en `C` (ID public, adresses en minuscules, motifs, préfixes, domaines, empreintes) ; aucun `LIKE` ni regex sur une colonne `ci_ai` (test dédié) ; `REINDEX` après une montée de version d'ICU. **Conséquences** : écarts « accents » et « casse de l'ID » au registre ; la règle V1 « renommage `unchanged` si nom strictement identique » est à retester ; fournisseur de la collation par défaut (`libc`, ou `builtin` à partir de PG 17, à vérifier) noté en E6. **Écarté** : `citext` (casse seulement). **Repli évalué en E6** : colonne `name_key` calculée en Elixir, avec index unique ordinaire.

### D7 — LMTP et file en PostgreSQL · validée sur le principe (accord de l'utilisateur), modalités confirmées par E1 et E3
**Contexte** : en V1, Mailpit sert de file, de copie brute et de compteurs ; le relais PHP le lit. **Décision** : Postfix livre en LMTP au relais. Le relais écrit le brut, l'enveloppe, l'ID (D9), `Created` (D10) et l'état dans sa base `amnesic_relay`, en une seule transaction validée (`synchronous_commit` à `on`), puis répond `250 2.0.0 <ID> mis en file` à chaque destinataire. Un worker relaie comme la V1 : plus ancien d'abord, un à la fois, nouvel essai de 30 s à 1 h sans limite. Les mails relayés restent dans la base, bornés (7 jours, 4096 mails, plafond en octets) : c'est l'archive de rejeu qui remplace Mailpit ([7.8](007-08-refus-archive-et-commandes.md)). **Conséquences** : plus aucun fichier de mail sur disque ; PostgreSQL indisponible ou file pleine → `451 4.3.0` ou `452 4.3.1`, le mail reste dans la file de Postfix ; détail en [7.2](007-02-serveur-lmtp.md) et [7.3](007-03-file-d-attente-postgresql.md). **Écartés** : file sur disque (première version de la roadmap ; l'utilisateur veut tout en base) ; écriture directe dans la base de l'API (le contrat `/v1` ne serait plus la couture, relais et API seraient couplés) ; `pipe(8)` (un processus par mail) ; relayer pendant la session LMTP (Postfix dépendrait de l'API).

### D8 — Jamais de rebond · proposée, essais E1, E2 et E8
**Contexte** : un `5xx` après acceptation devient un avis de non-remise vers un expéditeur souvent falsifié. **Décision** : aucun étage interne ne répond `5xx` après Postfix ; en LMTP, le relais ne refuse jamais qu'avec `421`, `451 4.3.0` ou `452 4.3.1` ; il annonce `8BITMIME`, `SMTPUTF8`, `PIPELINING`, `ENHANCEDSTATUSCODES` (les deux derniers sont exigés par la RFC 2033), pas de `SIZE` inférieur à `message_size_limit` ; refus définitif de l'API → état `failed` dans la file du relais ; `soft_bounce=yes` sur les transports internes `amnesic` et `amnesic_preprod` ; un échec de la table `pgsql:` donne une réponse temporaire, jamais un refus définitif (E8) ; socle « rien ne sort » : `default_transport` et `local_transport` en `error`, `smtpd_relay_restrictions = reject_unauth_destination` sans `permit_mynetworks`, `delay_warning_time = 0h`. **Conséquences** : tests anti-rebond aux jalons 7 et 8, puis dans la recette de [9.1](009-01-recette-de-bout-en-bout.md). **Écarté** : refuser dans le relais.

### D9 — ID d'un mail · proposée
**Contexte** : l'ID venait de Mailpit (base62, 22 caractères). **Décision** : base32 minuscule de 26 caractères, issu des 16 premiers octets de SHA-256(longueur‖brut ‖ longueur‖rcpt1 ‖ …) ; brut = flux LMTP dé-bourré avec le `Received` de notre Postfix. Stable tant que Postfix relivre la même file aux mêmes destinataires : même code pour tous, limite de destinataires du transport ≥ `smtpd_recipient_limit`. Une relivraison à une partie des destinataires, après une coupure entre deux réponses, est reconnue par l'empreinte du brut ([7.3](007-03-file-d-attente-postgresql.md)). **Conséquences** : accepté par l'expression V1 `^[A-Za-z0-9_-]{1,64}$` ; doublon visible, jamais de perte, dans le cas résiduel (`postsuper -r`, qui ajoute un `Received`). **Écartés** : ID aléatoire (doublon à chaque nouvel essai), ID de file Postfix (réutilisé), `Message-ID` (absent ou falsifiable).

### D10 — `Created` · proposée
**Contexte** : `since` et le tri `created_at DESC, id DESC` exigent des dates croissantes. **Décision** : `max(horloge UTC en ms, dernier Created + 1 ms)`, calculé par le relais dans la transaction d'écriture (D7) ; dernier `Created` gardé en base. **Conséquences** : un mail retenu par Postfix est daté de sa remise au relais (EC-10) ; l'horloge de la machine, commune au relais et à l'API, est surveillée par `chrony` ([2.7](002-07-supervision-et-coupures.md)). **Écarté** : en-tête `Date` (fourni par l'expéditeur).

### D11 — Bcc · proposée
**Contexte** : depuis Postfix 3.0, `message_drop_headers` retire l'en-tête `Bcc` des mails reçus. **Décision** : Bcc = union des destinataires d'enveloppe absents de `To`/`Cc` (minuscules) et de l'en-tête `Bcc` s'il subsiste, sans doublon ; `local_header_rewrite_clients =` (vide). **Conséquences** : `message_drop_headers` tranché en [8.3](008-03-transport-lmtp-et-file.md) (`content-length, resent-bcc`, ces deux en-têtes étant retirés, EC-15 ; `Bcc` et `Return-Path` passent tels que reçus).

### D12 — Champs Mailpit sans équivalent · proposée, essai E4
**Décision** : `Tags` tirés de `X-Tags` et du suffixe `+` des adresses `nom+tag@…`, comme Mailpit, sinon `[]` ; `Username` `null` ; `Snippet` selon l'algorithme Mailpit reproduit d'après le corpus ; `Size` = taille du brut ; `Attachments` = nombre de pièces jointes, compté comme Mailpit ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ; `payload` et `source_ip` gardés par l'API ; enveloppe SMTP gardée dans la file du relais, jamais envoyée à l'API ([7.6](007-06-worker-et-client-api.md)) ; analyse figée dans la file à la première réussite. Noms d'en-têtes canonisés comme Mailpit (Go `net/textproto`, `Message-Id`), à confirmer par le relevé de [1.5](001-05-corpus-mime-de-reference.md). **Quatre comportements de Mailpit, valeurs proposées, à trancher par l'utilisateur** (faits au registre de [1.3](001-03-specification-du-contrat-v1.md)) : `Message-ID` absent, rien n'est généré et `MessageID` reste vide (EC-34) ; en-tête `Return-Path` laissé tel que reçu, `ReturnPath` = `MAIL FROM` (EC-35) ; tags des adresses `nom+tag@…` reproduits (EC-36) ; mail aux en-têtes illisibles accepté (EC-37). **Écarté** : casse d'origine (écart sans bénéfice pour les clients).

### D13 — Dashboard sans LiveView · proposée
**Contexte** : Dashboard V1 rendu côté serveur, CSP `default-src 'none'`, fonctionne sans JS. **Décision** : contrôleurs et HEEx ; ni LiveView, ni Tailwind, ni esbuild ; aucun script ni style en ligne ; vrais formulaires POST ; `dashboard.css`, `dashboard.js` et Inter repris. **Conséquences** : le générateur Phoenix 1.8 ajoute Tailwind, daisyUI et un script de thème en ligne (à vérifier), retirés en 1.6 ; `<.link method="post">` dépend de JS ; HEEx demande la dépendance `phoenix_live_view` (à vérifier) ; en-têtes V1 posés par un plug dédié ([5.1](005-01-gabarit-design-system-et-securite.md)). **Écartés** : LiveView, Tailwind.

### D14 — `wait` par PubSub · proposée, essai E7
**Décision** : abonnement à Phoenix.PubSub avant la première vérification ; diffusion après commit par `POST /v1/messages` (mail complet sans pièce) et par la réception des pièces ; relecture à chaque notification ; revérification de secours toutes les 5 s ; aucune connexion Ecto tenue ; délais Bandit et proxy ≥ 90 s. **Écartés** : boucle SQL qui garde une connexion ; `LISTEN/NOTIFY` (inutile avec un seul nœud).

### D15 — Limite de requêtes · proposée
**Décision** : seaux en PostgreSQL (mise à jour atomique), recharge commune toutes les 120 s, heure de l'application en paramètre, sémantique V1 identique ([4.7](004-07-limite-de-requetes.md)). **Écarté** : compteurs en mémoire (perdus au redémarrage).

### D16 — Tâches de fond · proposée
**Décision** : GenServer et `pg_try_advisory_lock`, repassage immédiat s'il reste un paquet (MNT-04) ; la commande manuelle prend le même verrou, en mode bloquant. **Écarté** : Oban (dépendance et tables).

### D17 — Mots de passe · proposée, essai E5
**Contexte** : hachés `password_hash` bcrypt `$2y$` ([PasswordPolicy.php](../../../api/src/Auth/PasswordPolicy.php)). **Décision** : `$2y$` réécrit en `$2b$` avant vérification, réhaché à la connexion. **Conséquences** : la vérification est refaite sur les hachés réels exportés, avant la bascule ([6.2](006-02-reprise-des-donnees.md), critère « go » du jalon 6 en [1.7](001-07-strategie-de-bascule-et-communication.md)). **Écartée** : réinitialisation forcée de tous les comptes.

### D18 — Nommage · proposée
**Décision** : tables sans `mailpit_` ; textes neutres dans l'interface ; `mpt_` et `/v1/...` gardés ; Phoenix accepte `Mailpit-Label` et `Relay-Label` dès le jalon 4 ; le relais Elixir envoie `Relay-Label` dès [7.6](007-06-worker-et-client-api.md) ; `Mailpit-Label` ne sert plus qu'au relais PHP, et Phoenix cesse de l'accepter en [10.4](010-04-retrait-du-code-v1.md).

### D19 — Arborescence · proposée
**Décision** : `v2/api`, `v2/relay`, `v2/postfix`, `v2/contract`, et `v2/server` pour ce qui appartient à la machine (initialisation de PostgreSQL, sauvegardes, supervision, pare-feu) ; V1 inchangée dans `api/` et `relay/` (correctifs seulement) ; README réécrits en [10.2](010-02-readme-et-documentation-de-reference.md), puis code V1 supprimé et `v2/*` déplacé à la racine en [10.4](010-04-retrait-du-code-v1.md).

### D20 — Domaines acceptés lus dans PostgreSQL · validée sur le principe (accord de l'utilisateur), modalités confirmées par E8
**Contexte** : regex V1 de production `@([a-z0-9-]+\.)?mail\.amnesic\.dev$` (proposition citée plus haut), tenue à la main ; un domaine déclaré dans le Dashboard n'est pas accepté pour autant (DOM-03). **Décision** : base statique (domaine de test et un niveau de sous-domaine) dans une table `regexp:` de Postfix. Domaines déclarés par les organisations (domaines externes, et sous-domaines à deux niveaux de la base comme `a.b.test.mondomaine.fr`) lus par Postfix dans la base `amnesic`, par `proxy:pgsql:` sur la vue `postfix_accepted_domains` ([4.10](004-10-vue-des-domaines-acceptes.md)), avec le rôle `postfix` en lecture seule sur cette seule vue ([2.4](002-04-serveur-postgresql.md)). Un domaine ajouté ou retiré dans le Dashboard est accepté ou refusé dès la connexion SMTP suivante (EC-21, EC-22). PostgreSQL indisponible → réponse temporaire, jamais de refus définitif. Les mails « non attribués » restent acceptés, visibles des super administrateurs et purgés par la rétention. **Conséquences** : lecture par Postfix en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), qui tranche aussi le code de rejet hors domaine : `550`, comme la V1 (`554`, défaut de Postfix, écarté). **Écartés** : copie des domaines dans un fichier de Postfix tirée d'une route de l'API (première version de la roadmap) ; table `hash:` tenue à la main.

### D21 — Relais en conteneur, LMTP sur socket · proposée, essai E2
**Décision** : release dans un conteneur Podman (Quadlet), réseau dédié, sortie HTTPS seulement, sans volume de données ; socket Unix `lmtp` dans un sous-dossier dédié de `/var/spool/postfix/private/` par instance (`amnesic-relay`, `amnesic-relay-preprod`), nexthop `unix:private/amnesic-relay/lmtp` ; dossier en `2750`, propriétaire l'UID du relais, groupe `postfix` ; relais membre du groupe `postfix` (`GroupAdd=`), groupe de la socket posé par `File.chgrp/2`, bit setgid en filet ; socket en `0660` ; seul ce sous-dossier est monté dans le conteneur, jamais tout `private/` (tout est confirmé ou amendé par E2) ; le relais joint PostgreSQL par la socket Unix de l'hôte (`/run/postgresql` monté dans le conteneur, à vérifier), avec son rôle `amnesic_relay_app` (ou `amnesic_relay_preprod_app`) ; si E2 échoue, TCP local avec secret ; si E2 réussit, ce repli est retiré de la roadmap (7.1, 7.2, 7.11, risques du jalon 7, 8.1, 8.3 et 9.6) dans la même modification ; actions sur l'hôte (`postqueue -f`, lecture de la file) par des unités systemd de l'hôte.

### D22 — Sessions du Dashboard · proposée
**Contexte** : le cookie signé par défaut de Phoenix resterait valable après déconnexion, serait lisible sans `encryption_salt` et en `SameSite=Lax`. **Décision** : table `dashboard_sessions` (empreinte du jeton, `user_id`, `last_seen_at` au plus une fois par minute, empreinte des identifiants), supprimée à la déconnexion, au changement ou à la réinitialisation du mot de passe et à la suppression du compte ; cookie `HttpOnly`, `Secure`, `SameSite=Strict`, chemin `base_path + /v1/app` (nom proposé : `amnesic_session`).

### D23 — Jetons du relais · proposée
**Contexte** : un seul jeton partagé, rotation avec une fenêtre de `401` (AUTH-06). **Décision** : plusieurs jetons acceptés, chacun libellé, comparés en temps constant : `php-prod`, `php-preprod`, `elixir-prod`, `elixir-preprod` et `contrat` (suite de contrat) ; ceux du relais PHP sont révoqués en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md). **Conséquences** : chaque relais envoie le libellé de son jeton (`RELAY_LABEL`), qui le nomme sur la page Statut (EC-27) et devient le champ `label` des mails (EC-32).

### D24 — Un seul nœud, pièces jointes en PostgreSQL · validée sur le principe (accord de l'utilisateur), modalités confirmées par E3
**Décision** : un nœud BEAM pour l'API (PubSub local). Contenu des pièces jointes en `bytea`, dans une table séparée des métadonnées (`part_contents`, nom proposé), écrit dans la transaction qui vérifie `X-Content-SHA256` ([3.5](003-05-pieces-jointes-en-postgresql.md), [4.4](004-04-reception-des-pieces.md)) ; plus aucun fichier de pièce. **Conséquences** : pièces servies à l'identique ; table exclue des sauvegardes (D26) ; repli prévu par E3 : stockage en morceaux. Multi-nœud reporté en V2.x. **Écarté** : pièces en fichiers sur le disque local, comme la V1.

### D25 — OPTIONS et CORS · proposée
**Décision** : API : `OPTIONS` → `405` avec `Allow` (écart avec le `200` de Slim, au registre), pas de CORS ; Dashboard : `405` comme en V1.

### D26 — Sauvegardes hors de la maison · proposée
**Décision** : deux jeux, chiffrés vers une clé publique (`age` ou `gpg`, au choix de l'exploitant) et envoyés hors de la maison (perte, vol, incendie de la machine). **Configuration**, gardée longtemps : pour l'API, `pg_dump --exclude-table-data` des mails, pièces (`part_contents` compris), destinataires, pings, tentatives et sessions du Dashboard, plus les fichiers non secrets de chaque composant. **Secrets** : archive à part. Un seul mécanisme pour la machine (script `amnesic-backup`, [2.5](002-05-sauvegardes-hors-de-la-maison.md)), alimenté par un fragment par composant : machine et PostgreSQL en 2.5, API en [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md), relais en [7.11](007-11-installation-et-mise-en-service.md), Postfix en [8.1](008-01-installation-et-socle-sans-envoi.md). Jamais sauvegardés (promesse « amnesic ») : mails, pièces, file du relais (base `amnesic_relay*` entière, sauf son schéma, recréé par les migrations), file de Postfix ; après une perte de la machine, les mails perdus le restent, ce que dit la documentation. Restauration testée (machine en 2.5, API en 3.8).

### D27 — Mailpit épinglé · proposée
**Décision** : image épinglée sur une version précise, sans `AutoUpdate=registry`, de la capture du corpus ([1.5](001-05-corpus-mime-de-reference.md)) à son retrait ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)).

### D28 — Préproduction sur la machine · proposée
**Décision** : `preprod.test.mondomaine.fr`, `api-preprod.mondomaine.fr`, bases `amnesic_preprod` et `amnesic_relay_preprod`. Avant le jalon 9 : chaîne V1 de préproduction (Mailpit de préproduction en SMTP sur `127.0.0.1:1026` seulement, alimenté par injection locale, et relais PHP de préproduction vers l'API de préproduction), installée en [2.6](002-06-preproduction-sur-la-machine.md), démarrée en [3.9](003-09-release-proxy-tls-et-preproduction.md). À partir du jalon 8 : Postfix (port d'essai, puis 25) route `preprod.test.mondomaine.fr` vers le transport `amnesic_preprod`, puis relais Elixir de préproduction, puis API de préproduction ([8.6](008-06-chaine-de-preproduction.md)). Ressources de la préproduction bornées (`MemoryMax=`, à vérifier) pour ne jamais affamer la production. Le relais PHP de production n'est jamais repointé.

### D29 — Taille des mails · proposée
**Contexte** : le défaut Postfix (10 240 000 octets) refuserait une pièce de 8 Mo encodée en base64. **Décision** : `message_size_limit = 52428800` à Postfix et au relais ; `queue_minfree` explicite ; file du relais plafonnée en octets (`RELAY_QUEUE_MAX_BYTES`, nom proposé) → `452 4.3.1`.

### D30 — Pas de filtrage anti-spam · proposée
**Décision** : ni `postscreen` ni DNSBL ; `smtpd_helo_required = no` ; seulement `disable_vrfy_command`, `reject_unauth_pipelining`, `smtpd_discard_ehlo_keywords = dsn`, `inet_protocols = ipv4`.

## Comportements à préserver

Aucun code ici. Les décisions qui changent un comportement V1 le disent et renvoient au registre de [1.3](001-03-specification-du-contrat-v1.md) : ordre des clés JSON (D3), horloge de `received_at` (D5), accents, casse de l'ID et noms sous ICU (D6), format d'ID (D9), date `Created` (D10), champs que Mailpit remplit ou refuse (D12, EC-34 à EC-37), réveil de `wait` (D14), en-tête `Relay-Label` (D18), domaine déclaré accepté dès la connexion SMTP suivante et sous-domaines à deux niveaux (D20, EC-21, EC-22), sessions du Dashboard (D22, EC-24), page Statut et champ `label` (D23, EC-27, EC-32), `OPTIONS` (D25), réception par Postfix et file du relais (D7, D11, D29, D30 : EC-12, EC-15, EC-16, EC-20, EC-23, EC-33). L'hébergement à la maison (D4) garde l'URL de l'API, change son IP (annoncé en [1.7](001-07-strategie-de-bascule-et-communication.md)) et ne répond plus en `http://` depuis Internet (EC-31).

## Tests

Pas de test automatique : relecture. Chaque décision « proposée, essai En », et les modalités de chaque décision validée sur le principe, sont confirmées par l'essai correspondant de [1.2](001-02-essais-de-faisabilite.md).

## Critères d'acceptation

- [ ] D1 à D30 écrites ici, chacune avec un statut ; aucune autre étape ne les redéfinit.
- [ ] Accord de l'utilisateur consigné : D1 et D4 « validée », principe de D5, D7, D20 et D24 validé.
- [ ] Avant toute autre étape : IP publique fixe, absence de NAT partagé et port 25 entrant ouvert contrôlés, avec date et résultat ; matériel et lieu actuel de Mailpit et du relais PHP notés. Si un contrôle échoue, D4 revue avec l'utilisateur.
- [ ] D6, D8, D12, D14, D17 et D21 passées à « validée » ou « amendée », et modalités de D5, D7, D20 et D24 confirmées ou amendées, après E1 à E8 ; les autres décisions, à la relecture commune.
- [ ] Versions cibles reportées dans `.tool-versions` ([1.6](001-06-socle-elixir-et-ci.md)).
- [ ] Chaque écart nommé ci-dessus présent au registre de 1.3.

## Points d'attention

Questions ouvertes et étape qui les tranche :

- IP publique fixe, NAT partagé, port 25 entrant (à vérifier), lieu actuel de Mailpit et du relais PHP : cette étape, point 2, avant toute autre. Si l'accès à Internet ne convient pas, D4 est à revoir avec l'utilisateur.
- Redirections de la box, résolution locale sans hairpin NAT : [2.3](002-03-box-dns-et-resolution-locale.md). Déménagement éventuel de Mailpit et du relais PHP : [2.2](002-02-reception-v1-sur-la-machine.md).
- Valeurs de la V2 pour un `Message-ID` absent, le `Return-Path`, les tags des adresses `nom+tag@…` et les en-têtes illisibles (EC-34 à EC-37) : proposées en D12, tranchées par l'utilisateur au point 1 ; les faits sont confirmés en [1.5](001-05-corpus-mime-de-reference.md).
- Budget disque et mémoire de PostgreSQL, qui porte désormais mails, pièces et file du relais : [2.4](002-04-serveur-postgresql.md), d'après les mesures de E3.
- Bornes de la préproduction (`MemoryMax=`) : [2.6](002-06-preproduction-sur-la-machine.md). Plafond en octets de la file du relais : [7.3](007-03-file-d-attente-postgresql.md).
- Pièce en un seul `bytea` ou en morceaux de 1 Mio : E3. Collation ICU ou `name_key` : E6.
- Déjà réglés par l'étape qui les porte : la vue `postfix_accepted_domains` rend tous les domaines déclarés, sans filtre, en une seule colonne `domain` ([4.10](004-10-vue-des-domaines-acceptes.md)) ; le code de rejet hors domaine est `550` ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) ; `message_drop_headers` retire `content-length` et `resent-bcc` ([8.3](008-03-transport-lmtp-et-file.md), D11).

> ⚠️ Une décision amendée après un essai doit être corrigée ici d'abord ; les autres étapes y renvoient sans la recopier.
