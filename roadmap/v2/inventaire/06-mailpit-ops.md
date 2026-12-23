# Inventaire 06 — Mailpit et exploitation du serveur (V1) → V2 (Postfix / Elixir / Phoenix)

> Document de travail pour la roadmap V2. Périmètre : tout ce que **Mailpit** apporte aujourd'hui et tout ce qui relève de l'**exploitation du serveur** de réception (Podman, systemd, pare-feu, TLS, DNS, maintenance, recette, CI).
>
> Sources lues (code de la V1 de ce dépôt, aucun fichier modifié) :
> `docs/mailpit.md`, `docs/mailpit/01-podman.md` à `08-tests-relay-api.md` (dont `07-relay.md`), `.github/workflows/tests.yml`,
> et, pour les contrats que Mailpit fournit au relais et à l'API : `relay/src/{MailpitClient,Config,Worker,Receiver,Heartbeat}.php`, `relay/bin/{relay,status,retry-failed}.php`, `relay/Containerfile`, `relay/relay.env.example`, `relay/README.md`, `relay/tests/Fixtures/mailpit-router.php`, `api/config.example.php`, `api/sql/schema.sql`, `api/src/Mailpit/{Message,Part,Domain,AddressPattern}.php`, `api/src/Kernel.php` (routes), `api/README.md` (Brancher un domaine, Rétention, Page Statut), `docs/propositions/organisations-equipes-membres.md`, `sdk/src/types.ts`.
>
> Conventions :
> - **Statut V2** : « à préserver tel quel » (comportement observable à garder à l'identique), « à adapter » (le besoin reste, la mise en œuvre change), « obsolète en V2 » (disparaît avec Mailpit/Podman/PHP).
> - ⚠️ **incertain** : point non vérifiable dans le dépôt (comportement interne de Mailpit, valeur par défaut d'une version de Postfix/Debian…) ; une commande de vérification est proposée quand c'est possible.
> - Les valeurs d'exemple des tutoriels (`mondomaine.fr`, `test.mondomaine.fr`, `mail.mondomaine.fr`, `admin:MotDePasseSolide`) sont reprises telles quelles. Les valeurs **réelles** visibles dans le code et les propositions sont : domaine de test `mail.amnesic.dev`, MX joker `*.mail`, API `api.amnesic.dev`, domaine d'organisation externe d'exemple `fly.gutilabcloud.com`.

---

## Résumé

En V1, **Mailpit** (image `docker.io/axllent/mailpit:latest`, conteneur Podman rootful géré par Quadlet sur Debian 13, dans une maison derrière une box) joue **six rôles** que la V2 devra redistribuer entre Postfix, le relais Elixir et l'API Phoenix :

1. **Serveur SMTP entrant** sur le port 25 (publié `25:1025`), sans authentification, STARTTLS proposé mais pas exigé, certificat Let's Encrypt obtenu par Certbot (validation DNS-01 via l'API OVH, aucun port 80/443 ouvert) et copié par un *deploy hook* qui redémarre Mailpit.
2. **Filtre des destinataires** par **une seule expression régulière** (`MP_SMTP_ALLOWED_RECIPIENTS`) appliquée au `RCPT TO` : refus 5xx (550 observé en recette) pour tout autre domaine, ce qui garantit à la fois l'absence d'open relay et l'absence de rebond (backscatter). Plusieurs domaines (organisations du Dashboard) = alternatives dans la regex + un MX par domaine (ou MX joker).
3. **Stockage durable** (SQLite `/data/mailpit.db` dans le volume `mailpit-data`) avec **rétention** `MP_MAX_MESSAGES=4096` / `MP_MAX_AGE=7d`, alignée sur l'API (`webhook.max_messages` / `webhook.max_age_days`).
4. **File d'attente du relais** : le relais PHP est sans état ; un mail est « à relayer » tant qu'il n'a ni le tag `relayed` ni `relay-failed` dans Mailpit. Recherche par l'API de Mailpit (`!tag:… after:…`), du plus ancien au plus récent, nouvel essai 30 s → 1 h sans limite, renvoi d'un mail en retirant son tag, compteurs « en attente / refusés » du ping de santé. **C'est le rôle le plus difficile à remplacer** : Postfix n'a ni tags, ni état « relayé », ni copie conservée après livraison.
5. **Analyse MIME et modèle de données** : Mailpit fournit l'ID du mail (22 caractères base62), `Created`, `Snippet` (200 octets, puis `...`), `Bcc` (destinataires d'enveloppe absents des en-têtes), `Size`, `Attachments`, la liste des pièces avec `PartID` (`2`, `1.2`), `Kind` inline/attachment, SHA-256, le texte/HTML décodés et les en-têtes. L'API et le SDK **dépendent** de ces formats (motifs `ID_PATTERN`, `Part::ID_PATTERN`, route du Dashboard `{partId:[0-9.]+}`). Avec Postfix, **tout ce travail passe à l'Elixir**.
6. **Outils d'exploitation** : interface web + API sur `127.0.0.1:8025` (tunnel SSH, `MP_UI_AUTH`), webhook (`MP_WEBHOOK_URL`, `MP_WEBHOOK_LIMIT=0`) qui réveille le relais, journalisation des seuls refus/erreurs, mises à jour automatiques de l'image (`AutoUpdate=registry` + `podman-auto-update.timer`).

L'exploitation autour (réseau Podman `mailpit` `10.89.25.0/24` + `aardvark-dns`, six règles ufw dont des règles **routées** `FORWARD`, redirection du port 25 sur la box, Certbot en venv pip `/opt/certbot` + timer maison, jeton OVH à validité illimitée, sauvegarde par `podman volume export`) est décrite dans 8 parties de tutoriel et validée par une **recette en 7 phases** (Partie 8) dont le journal du 2026-11-09 consigne les pièges réels (ufw `deny (routed)`, DNS interne Podman bloqué, `$TO` vide…).

**Ce que la V2 simplifie** : Postfix natif (paquet Debian, `unattended-upgrades`) supprime Podman pour le SMTP, les règles ufw routées, la copie des certificats et le redémarrage brutal au renouvellement (`postfix reload`), le webhook et son piège `MP_WEBHOOK_LIMIT`, l'annexe Debian 12 ; Postfix apporte nativement : nouvel essai, file d'attente disque, `message_size_limit`, journaux de chaque connexion, en-tête `Received` qui dit si TLS a été utilisé, rejets propres au `RCPT TO`.

**Ce qu'elle rend difficile** : (a) reproduire la **file d'attente observable** (états, renvoi, refusés, plus anciens d'abord, compteurs) et la **copie complète conservée 7 jours** ; (b) réécrire le **parseur MIME** à l'identique des champs Mailpit (encodages, `PartID`, inline/attachment, `Snippet`, casse des en-têtes, `Bcc`) ; (c) configurer Postfix **sans open relay et sans backscatter** (pas de 5xx après acceptation, pas de rebond à l'expiration de la file) ; (d) garder une **taille max** au moins égale à l'actuelle (le défaut Postfix de 10 240 000 octets refuserait un mail contenant une pièce de 8 Mo encodée en base64) ; (e) gérer la **liste des domaines acceptés** (aujourd'hui une regex statique, demain peut-être alimentée par la table `mailpit_organization_domains`) ; (f) l'hébergement de Phoenix : **OVH Perso ne peut très probablement pas exécuter Elixir** — question d'architecture majeure qui change DNS, TLS, filtre IP et sauvegardes.

Recommandation de bascule : **(1)** mettre Postfix **devant** Mailpit (Postfix sur 25, transport vers Mailpit sur `127.0.0.1:1025`, `soft_bounce=yes` le temps de la validation), **(2)** remplacer Mailpit par le relais Elixir (LMTP ou SMTP local) avec un **spool durable** qui reprend les états `pending / relayed / failed`, **(3)** retirer Mailpit, Podman (si plus utile) et les règles ufw routées. Une recette V2 équivalente à la Partie 8 est esquissée en fin de section Tests.

---

## Fonctionnalités et comportements

Chaque entrée : **ID — titre**, comportement V1 précis, source(s), **statut V2** (avec raison), et l'**équivalent V2 proposé**.

### A. Réception SMTP

1. **SMTP-01 — Écoute SMTP publique sur le port 25.**
   - V1 : Quadlet `PublishPort=25:1025` (port 25 de l'hôte → port 1025 du conteneur). Mailpit rootful : le port < 1024 fonctionne sans `sysctl`. Écoute IPv4 `0.0.0.0:25` (vérification Partie 5 : `ss -ltnp | grep -E ':(25|8025) '` → `0.0.0.0:25` et `127.0.0.1:8025`, jamais `0.0.0.0:8025`). Conflit possible avec `exim4`/`postfix` déjà installés : on les désactive (`systemctl disable --now exim4`).
   - Sources : 01-podman.md (étapes 2, 4), 05-maintenance.md (« Vérifier l'état du service »).
   - Statut : **à adapter** (le port et l'exposition restent, le démon change).
   - V2 : Postfix `smtpd` (ou `postscreen` + `smtpd pass`) dans `master.cf`, `inet_interfaces = all`, `inet_protocols = ipv4` (cohérent avec le conseil « pas d'AAAA » de la Partie 2). L'installation du paquet `postfix` remplace `exim4` (paquets en conflit). Vérification identique : `ss -ltnp | grep ':25 '` doit montrer `master` sur `0.0.0.0:25`.

2. **SMTP-02 — Aucune authentification SMTP.**
   - V1 : ne **pas** mettre `MP_SMTP_AUTH` : les serveurs expéditeurs d'Internet ne s'authentifient pas, une auth obligatoire les refuserait tous. Le champ `Username` du résumé Mailpit (utilisateur SMTP authentifié) est donc toujours vide ; l'API le stocke dans `smtp_username`.
   - Sources : 01-podman.md (encadré ℹ️ étape 3), schema.sql (`smtp_username`), sdk/src/types.ts (`username`).
   - Statut : **à préserver tel quel** (comportement) ; champ `Username` **à adapter** (toujours `""`/`null` en V2).
   - V2 : `smtpd_sasl_auth_enable = no` (défaut). Le relais Elixir envoie `Username: ""` (ou l'API V2 supprime la colonne — décision de modèle de données, cf. inventaire 04).

3. **SMTP-03 — STARTTLS proposé, jamais exigé.**
   - V1 : `MP_SMTP_TLS_CERT=/certs/fullchain.pem`, `MP_SMTP_TLS_KEY=/certs/privkey.pem` ; **ne pas** activer `MP_SMTP_REQUIRE_STARTTLS` (certains expéditeurs ne savent pas faire de TLS). Variante test : `sans:mail.mondomaine.fr` (auto-signé généré par Mailpit).
   - Sources : 04-tls.md (étape 4, Variantes).
   - Statut : **à préserver tel quel** (TLS opportuniste).
   - V2 : `smtpd_tls_security_level = may`, `smtpd_tls_chain_files = …/privkey.pem, …/fullchain.pem` (Postfix ≥ 3.4) ou `smtpd_tls_cert_file`/`smtpd_tls_key_file`. Variante auto-signée : le certificat `snakeoil` du paquet Debian `ssl-cert` (configuration par défaut du `main.cf` Debian ⚠️ à vérifier sur Debian 13).

4. **SMTP-04 — En-tête `Received` ajouté par Mailpit, muet sur le chiffrement.**
   - V1 : `Received: … with SMTP` sans indiquer si la session était chiffrée ; la doc conseille `tcpdump` ou checktls.com pour savoir si un expéditeur utilise STARTTLS.
   - Source : 04-tls.md (étape 5, encadré ℹ️).
   - Statut : **à adapter** (amélioration).
   - V2 : `smtpd_tls_received_header = yes` (Postfix écrit `with ESMTPS` et le chiffrement utilisé) et `smtpd_tls_loglevel = 1` (ligne `Anonymous TLS connection established from …` dans le journal). La vérification par `tcpdump` devient inutile.

5. **SMTP-05 — Journalisation minimale.**
   - V1 : Mailpit ne journalise **que les refus et les erreurs** ; un mail accepté n'apparaît pas. `MP_VERBOSE=true` (temporaire) pour voir chaque connexion et l'IP de l'expéditeur. Un appel webhook réussi n'écrit rien non plus.
   - Sources : 03-test.md (encadré ℹ️), 06-webhook.md (Dépannage).
   - Statut : **à adapter**.
   - V2 : Postfix journalise chaque connexion, chaque `queue id`, chaque livraison (`status=sent/deferred/bounced`) → `journalctl -u postfix` ou `maillog_file` (Postfix ≥ 3.4). Debian 12/13 n'installent plus `rsyslog` par défaut : pas de `/var/log/mail.log` sans configuration ⚠️.

6. **SMTP-06 — Taille maximale d'un mail.**
   - V1 : **aucune limite configurée** dans le dépôt côté Mailpit (aucune variable `MP_…` de taille). La recette 4.3 fait accepter un mail de **8,2 Mo** (pièce de 6 000 000 octets) ; les limites réelles sont côté API : `webhook.max_body_size` 8 Mo (JSON hors pièces, `413` → version tronquée par le relais), `webhook.max_attachment_size` 8 Mo par pièce (au-delà : `too_large`, description seule). Limite par défaut de Mailpit : 50 Mio en v1.35.1 (`250-SIZE 52428800` annoncé, `552 5.3.4` au-delà), aucune en v1.27.0. À relever sur la version en service avec `swaks --server 127.0.0.1 --port 25 --quit-after EHLO`.
   - Sources : 08-tests-relay-api.md (4.3, journal), config.example.php, relay/README.md (Mails trop volumineux).
   - Statut : **à adapter** (le comportement « tout mail raisonnable est accepté » doit rester).
   - V2 : `message_size_limit` **explicite et généreux**. Le défaut Postfix (10 240 000 octets) **refuserait** un mail portant une pièce de 8 Mo (≈ 10,9 Mo en base64 + en-têtes) alors que l'API sait en garder la description. Proposition : `message_size_limit = 52428800` (50 Mo), avec `queue_minfree` cohérent (Postfix exige un espace libre d'au moins ~1,5 × `message_size_limit` pour accepter ⚠️). Refus **au moment SMTP** (`552 5.3.4` en DATA, `SIZE` annoncé en EHLO) → aucun rebond.

7. **SMTP-07 — Nombre de destinataires par message.**
   - V1 : non configuré dans le dépôt. Mailpit a une limite par défaut de 100 (`MP_SMTP_MAX_RECIPIENTS`) : `452 4.5.3` au-delà.
   - Statut : **à adapter**.
   - V2 : `smtpd_recipient_limit` (défaut Postfix 1000) ; choisir une valeur explicite. Côté livraison vers le relais, garder **tous les destinataires d'un message ensemble** (`<transport>_destination_recipient_limit` élevé), sinon un mail à N destinataires devient plusieurs livraisons (voir MIME-04 et Risques).

8. **SMTP-08 — IPv4 seulement en pratique.**
   - V1 : la doc déconseille un `AAAA` pour `mail` « sauf si vous avez vérifié que Mailpit répond aussi en IPv6 ». En production, IPv6 du serveur = adresses temporaires (privacy extensions).
   - Sources : 02-ovh-dns-zone.md (étape 2), 08 (étape 0.2).
   - Statut : **à préserver tel quel** (choix IPv4), éventuellement à faire évoluer.
   - V2 : `inet_protocols = ipv4` ; si IPv6 un jour : adresse **stable** (pas de privacy extension) + `AAAA` + test depuis l'extérieur.

### B. Domaines et destinataires acceptés

9. **DOM-01 — Une seule regex de destinataires (`MP_SMTP_ALLOWED_RECIPIENTS`).**
   - V1 : `MP_SMTP_ALLOWED_RECIPIENTS=@test\.mondomaine\.fr$` ; **toute partie locale** est acceptée (catch-all). Garder les `\.`, pas de guillemets. Après modification : `systemctl restart mailpit` (coupure SMTP de quelques secondes). Refus au `RCPT TO` : `swaks --to quelquun@gmail.com` → **5xx après RCPT TO** (550 observé ; Gmail affiche « recipient rejected »).
   - Sources : 01-podman.md (étapes 3, 5), 03-test.md (Dépannage), 08 (Phase 4, « `swaks` se termine par une erreur `550` »).
   - Statut : **à préserver tel quel** (comportement : catch-all par domaine, rejet SMTP immédiat des autres) ; **à adapter** (mécanisme).
   - V2 : `relay_domains` (liste ou table) + `relay_recipient_maps =` vide (toute partie locale acceptée) + `smtpd_relay_restrictions = reject_unauth_destination`. Code de rejet : `relay_domains_reject_code` (défaut **554** `5.7.1 Relay access denied`) — mettre `550` si l'on veut un comportement identique à la recette V1 (⚠️ choix à acter, les deux sont des 5xx). Modification sans coupure : `postmap` + `postfix reload` (ou table dynamique, voir DOM-03).

10. **DOM-02 — Plusieurs domaines et sous-domaines (organisations).**
    - V1 : toujours **une seule** regex : `@(([a-z0-9-]+\.)*test\.mondomaine\.fr|fly\.autredomaine\.com)$` (le sous-domaine de test, **tous** ses sous-domaines à n'importe quelle profondeur, et un domaine d'une autre zone ; un `|…` par domaine supplémentaire). Proposition retenue en production : `@([a-z0-9-]+\.)?mail\.amnesic\.dev$` (un seul niveau). Conséquence assumée : Mailpit accepte **n'importe quel** sous-domaine, même sans organisation ; ces mails sont gardés « non attribués » (visibles des super-administrateurs, purgés par la rétention). Le certificat TLS ne change pas (il porte le nom du MX).
    - Attribuer un domaine à une organisation dans le Dashboard **ne suffit pas** : il faut le MX **et** la regex (README API « Brancher un domaine » ; dépannage « Aucun mail n'arrive sur le domaine d'une organisation »). Le relais et l'API n'ont rien à configurer.
    - Sources : 01-podman.md (« Plusieurs domaines »), 02 (« Plusieurs domaines : organisations »), api/README.md (l. 756-763, 489), propositions (Proposition 3).
    - Statut : **à adapter**.
    - V2 : `relay_domains = test.mondomaine.fr, .test.mondomaine.fr, fly.autredomaine.com` (la forme `.domaine` couvre les sous-domaines ; ⚠️ comportement de `parent_domain_matches_subdomains` à fixer explicitement, il inclut `relay_domains` par défaut dans les versions connues : vérifier avec `postconf -d parent_domain_matches_subdomains`). Pour une regex à l'identique : `relay_domains = pcre:/etc/postfix/amnesic/relay_domains.pcre` (⚠️ à valider : clé = domaine). Respecter la profondeur voulue (`*` à tout niveau en V1 tuto vs un seul niveau en production).

11. **DOM-03 — Pas de lien entre les domaines des organisations (base) et l'acceptation SMTP.**
    - V1 : la table `mailpit_organization_domains` (domaine en minuscules, PK, 253 car. max, `Domain::parse` : au moins deux labels) vit sur OVH ; Mailpit ne la connaît pas. Double saisie manuelle (Dashboard + regex + redémarrage).
    - Statut : **à adapter** (opportunité V2).
    - V2, trois options (⚠️ à arbitrer) : (a) liste statique comme aujourd'hui (simple, double saisie) ; (b) fichier généré par Phoenix/relais (`relay_domains` + `postmap` + `postfix reload`), nécessite un canal serveur ← API ; (c) table dynamique interrogée à chaque `RCPT TO` : `socketmap:` servi par l'Elixir (protocole netstring), `pgsql:`/`mysql:` si la base est joignable localement, ou `tcp:` ; **prévoir un repli** si la source est indisponible (Postfix répond alors `451 4.3.0` temporaire — c'est sain : pas de perte, l'expéditeur réessaie). Garder la possibilité d'un domaine « joker » (tous les sous-domaines) pour ne pas exiger une action SMTP à chaque organisation.

12. **DOM-04 — Rejet au `RCPT TO` = ni open relay, ni backscatter.**
    - V1 : « Mailpit ne renvoie jamais les mails ailleurs (ce n'est donc pas un open relay) » ; il ne génère **aucun** rebond. Tout refus a lieu pendant la session SMTP.
    - Source : docs/mailpit.md (encadré ⚠️).
    - Statut : **à préserver tel quel** (propriété de sécurité critique).
    - V2 (Postfix **sait** relayer et générer des rebonds, il faut le verrouiller) :
      - `smtpd_relay_restrictions = reject_unauth_destination` **sans** `permit_mynetworks` ni `permit_sasl_authenticated` : même `127.0.0.1` ne peut pas relayer vers l'extérieur (identique à Mailpit, où un `swaks` local vers gmail.com est refusé). Le défaut Postfix (`permit_mynetworks, permit_sasl_authenticated, defer_unauth_destination`) répondrait **4xx** et autoriserait `mynetworks`.
      - `mynetworks = 127.0.0.0/8` (ne pas y mettre le LAN de la box ni `10.88/10.89`).
      - Défense en profondeur : `default_transport = error:5.7.1 aucun envoi depuis ce serveur`, `mydestination =` vide, `local_transport = error:…` ; ainsi aucun mail ne peut **sortir**, pas même un rebond.
      - Ne jamais répondre **5xx après acceptation** côté relais (sinon Postfix rebondit vers l'expéditeur, souvent falsifié) : le relais répond `250` (après écriture durable) ou `4xx` (Postfix garde et réessaie).
      - Expiration de la file (`maximal_queue_lifetime`) : génère un rebond ; avec `default_transport = error`, ce rebond devient un double-rebond non livrable ⚠️ (à vérifier : Postfix jette les double-rebonds non livrables). Prévoir `notify_classes`/`2bounce_notice_recipient`.
      - Tests de non-régression : `swaks --server 127.0.0.1 --to quelquun@gmail.com` → 5xx ; test open relay **depuis l'extérieur** ; `postqueue -p` vide après les tests ; aucune ligne `relay=… status=bounced` vers un MX externe.

### C. Stockage, rétention et file d'attente du relais

13. **Q-01 — Stockage durable des mails.**
    - V1 : `MP_DATABASE=/data/mailpit.db` dans le volume nommé `mailpit-data` (sans lui, les mails disparaissent au redémarrage). Place : `du -sh "$(podman volume inspect mailpit-data --format '{{.Mountpoint}}')"`. Vider tout : `curl -u admin -X DELETE http://127.0.0.1:8025/api/v1/messages`.
    - Sources : 01 (étape 3, Dépannage), 05 (Données et sauvegardes).
    - Statut : **à adapter** (selon l'architecture de file retenue, voir Impacts V2).
    - V2 : Postfix ne garde **rien** après livraison. Soit le relais Elixir tient un spool durable (fichiers `.eml` + état), soit on accepte de perdre la copie locale (voir Q-05).

14. **Q-02 — Rétention `MP_MAX_MESSAGES=4096` et `MP_MAX_AGE=7d`.**
    - V1 : suppression automatique des plus anciens au-delà de 4096 et de 7 jours ; mêmes valeurs à garder côté API (`webhook.max_messages = 4096`, `webhook.max_age_days = 7`, 0 = sans limite). Une ancienne installation avait `MP_MAX_AGE=30d` ou `MP_MAX_MESSAGES=1000` : à corriger. L'alignement n'est pas obligatoire (l'API a sa copie) : la limite de Mailpit ne joue que pendant une panne de l'API.
    - **Seule perte possible de la chaîne** : un mail supprimé de Mailpit avant d'être relayé (à la main, ou plus de 4096 mails / plus de 7 jours de panne API). Le relais logue alors `supprimé de Mailpit avant d'avoir été relayé`.
    - Sources : 01 (étape 3), 05 (Données et sauvegardes), 07 (Au quotidien), relay/README.md (Limites), api/README.md (Rétention).
    - Statut : **à adapter**.
    - V2 : Postfix n'a **pas** de limite en nombre ; équivalents : `maximal_queue_lifetime = 7d` (défaut 5d) pour l'âge **dans la file Postfix**, `queue_minfree` pour la place (Postfix **refuse temporairement** les nouveaux mails, `452 4.3.1`, au lieu de supprimer silencieusement les anciens : changement de comportement **favorable**, mais à documenter). Si le relais a un spool : rétention 7 j / 4096 implémentée par le relais (et mêmes valeurs que l'API V2). ⚠️ Les noms `webhook.max_messages` / `webhook.max_age_days` sont un héritage du webhook Mailpit : renommer en V2 avec une table de correspondance.

15. **Q-03 — Mailpit = file d'attente du relais (tags).**
    - V1 : recherche `!tag:relayed !tag:relay-failed <RELAY_QUERY>` (`Config::pendingQuery()`), tags configurables `RELAY_TAG_DONE=relayed`, `RELAY_TAG_FAILED=relay-failed` (regex `^[A-Za-z0-9_.-]{1,50}$`, différents l'un de l'autre, comparaison insensible à la casse). Tag `relayed` posé **seulement** quand l'API répond `"complete": true` ; tag `relay-failed` sur refus définitif. L'API Mailpit ne sait que **remplacer** la liste des tags (`PUT /api/v1/tags {"IDs":[id],"Tags":[…]}`) : le relais réécrit les tags existants + le sien.
    - Statut : **à adapter** (cœur de la réécriture).
    - V2 : états explicites dans le spool du relais (`pending`, `relayed`, `failed`, + date du dernier essai, nombre d'essais, dernière erreur) — plus riche que les tags et **persistant** (aujourd'hui le compteur d'essais est en mémoire et remis à zéro au redémarrage).

16. **Q-04 — Ordre « plus anciens d'abord », lots et fenêtres.**
    - V1 : Mailpit renvoie du plus récent au plus ancien ; le relais lit les lots en partant de la fin (les plus anciens, que Mailpit supprime en premier). `RELAY_BATCH_SIZE=50` (max 500), `MAX_WINDOWS=20` lots par passage (1000 mails), un mail qui attend son nouvel essai ne bloque pas les suivants, détection des décalages par le `total`.
    - Sources : Worker.php, relay/README.md (Limites).
    - Statut : **à préserver** (principe : FIFO, pas de blocage en tête de file) ; **obsolète** (mécanique de fenêtres liée à l'API de recherche Mailpit).
    - V2 : file triée par date d'arrivée dans le spool ; Postfix, lui, ne garantit pas d'ordre entre messages différés (⚠️ acceptable si le relais accepte vite).

17. **Q-05 — Copie complète conservée après relais.**
    - V1 : le mail **complet et non tronqué** reste dans Mailpit 7 jours : permet (a) de renvoyer un mail en retirant le tag `relayed` (doublon reconnu par l'API grâce à `uq_mailpit_id`, ou remplacement de la version tronquée par la complète après hausse de `max_body_size`), (b) de consulter un mail que l'API n'a pas (UI), (c) `RELAY_QUERY` puis retrait pour relayer l'historique.
    - Sources : 07 (Au quotidien), relay/README.md (Mails trop volumineux, Limites), 08 (5.3, Phase 6).
    - Statut : **à adapter** (fonction utile, à décider explicitement).
    - V2 : spool du relais conservé 7 jours **après** livraison (fichiers `.eml` bruts) + commande « renvoyer ». Alternative : l'API V2 stocke le **brut RFC 5322** (supprime aussi le problème de troncature si l'API n'est plus contrainte par OVH/MySQL `MEDIUMTEXT`).

18. **Q-06 — Nouvel essai sans limite et backoff.**
    - V1 : 30 s, 1 min, 2 min, … plafonné à 3600 s (`MIN_DELAY=30`, `MAX_DELAY=3600`, `30 × 2^(n-1)`), sans limite de durée, `ERROR` à partir du 10ᵉ essai (`WARN` avant) ; erreurs passagères : `401`, `403`, `404`, `422` sur une pièce (empreinte), `5xx`, API injoignable ; refus définitifs : message `400/415/422`, pièce `409/413/415`, `413` après 3 versions tronquées. Webhook Mailpit seul : **un seul essai**.
    - Sources : Worker.php, relay/README.md (Réponses de l'API), 06 (Limites).
    - Statut : **à préserver tel quel** côté relais → API (cf. inventaire 05) ; côté Postfix → relais : **à adapter**.
    - V2 Postfix (si le relais est indisponible) : `minimal_backoff_time = 30s`, `maximal_backoff_time = 1h`, `queue_run_delay = 30s` (⚠️ Postfix avertit si `queue_run_delay` > `minimal_backoff_time`), et `postqueue -f` au démarrage du relais pour ne pas attendre le prochain passage (défauts Postfix : 300 s / 4000 s / 300 s → jusqu'à 5 min de retard après un redémarrage du relais, alors qu'en V1 le relais rattrape immédiatement).

19. **Q-07 — Un mail à la fois vers l'API.**
    - V1 : traitement strictement séquentiel (message, pièces une à une, tag) ; un verrou (socket Unix abstraite `\0mailpit-relay.lock`) empêche deux relais dans le même conteneur ; « Ne lancez qu'un seul conteneur relais par Mailpit ».
    - Statut : **à préserver tel quel**.
    - V2 : côté Postfix, `maxproc = 1` sur le transport du relais dans `master.cf` (et/ou `<transport>_destination_concurrency_limit = 1`) si la livraison est synchrone ; côté Elixir, un seul worker de livraison (GenServer nommé), singleton garanti.

20. **Q-08 — `RELAY_QUERY` et premier démarrage.**
    - V1 : au premier démarrage, **tous** les mails présents sans tag `relayed` sont envoyés à l'API ; `RELAY_QUERY=after:AAAA-MM-JJ` (syntaxe de recherche Mailpit) limite aux nouveaux ; mauvaise syntaxe → `HTTP 400` sur la recherche.
    - Statut : **obsolète en V2** (syntaxe Mailpit) mais **besoin de migration** : décider ce qu'on fait des mails présents dans Mailpit au moment de la bascule (vider la file avant : `status.php` à 0/0).

21. **Q-09 — Compteurs « en attente » et « refusés ».**
    - V1 : `bin/status.php` (20 premiers de chaque, `… et N autre(s)`), ping de santé (`pending`, `failed` = `total` d'une recherche `limit=1` ; `null` si Mailpit injoignable → « inconnu » sur la page Statut), recherche `!tag:relayed` dans l'UI.
    - Statut : **à préserver** (contrat `POST /v1/health` `{latency_ms, pending, failed}`) ; source **à adapter**.
    - V2 : compteurs lus dans le spool du relais ; si une partie de l'attente est dans la file Postfix (relais arrêté), l'ajouter (`postqueue -j` filtré sur le transport du relais ⚠️ nécessite l'accès au socket `showq` de Postfix depuis le relais).

22. **Q-10 — État « lu / non lu ».**
    - V1 : lire un mail via l'API Mailpit le marque lu ; le relais le remet non lu (`RELAY_KEEP_UNREAD=true`, `PUT /api/v1/messages {"IDs":[id],"Read":false}` — **toujours** préciser `IDs`, sinon Mailpit modifie **tous** les messages). Le champ `Read` est retiré du JSON envoyé à l'API.
    - Statut : **obsolète en V2** (pas de notion de lecture dans Postfix ni dans le spool).

### D. Analyse MIME et données fournies par Mailpit

23. **MIME-01 — Identifiant du mail.**
    - V1 : ID Mailpit (ex. `Wdyx4jVvBWELmoNePrh8Ff`, 22 caractères base62) → `mailpit_messages.mailpit_id` `VARCHAR(64)` **UNIQUE** (dédoublonnage des renvois), dossier `var/messages/<ID>/`, routes `/v1/messages/{id}`, Dashboard `{id:[A-Za-z0-9_-]+}`, SDK `id`. Validation : `^[A-Za-z0-9_-]{1,64}$` (API `Message::ID_PATTERN`, `FileStore`, relais).
    - Statut : **à préserver tel quel** (format) ; génération **à adapter**.
    - V2 : le relais Elixir génère l'ID **une fois**, au moment de l'écriture durable, et le réutilise à chaque essai (sinon un renvoi crée un doublon). Option : dériver de l'ID de file Postfix avec `enable_long_queue_ids = yes` (caractères compatibles avec le motif) — ⚠️ un même message livré en plusieurs lots de destinataires partagerait le même ID de file.

24. **MIME-02 — Date de réception `Created`.**
    - V1 : `Created` = réception par Mailpit (ex. `2026-11-08T21:15:03.123456789+01:00`, fuseau `TZ=Europe/Paris` du conteneur) → `created_at` UTC `DATETIME(6)`. Sert à la **rétention API** (`max_age_days`), au paramètre `since` des développeurs et au `checkpoint()` du SDK (« ne dépend pas de l'horloge de la machine qui lance le test »). La recette 4.1 bis compare avec `date -u` **du serveur Mailpit**.
    - Statut : **à préserver tel quel** (sémantique : heure de réception SMTP par notre serveur, horloge du serveur).
    - V2 : heure d'acceptation par Postfix (à extraire du `Received` ajouté par notre `smtpd`, ou heure de réception LMTP si la livraison est immédiate ⚠️ décalage si le mail a attendu dans la file Postfix). Envoyer en UTC ISO 8601. NTP obligatoire sur le serveur (`systemd-timesyncd`).

25. **MIME-03 — Champs du résumé calculés par Mailpit.**
    - `MessageID` (en-tête sans `<>`), `From {Name, Address}`, `To/Cc/ReplyTo` (listes, noms décodés RFC 2047), `Subject` (décodé), `Size` (octets du brut), `Attachments` (nombre de pièces jointes), `Snippet` (« Les 250 premiers caractères du texte du mail » ; le SDK dit qu'il « suffit parfois pour lire un code court »), `Tags`, `Username`, `ReturnPath` (via `/api/v1/message/{id}`), `Date` (en-tête `Date`).
    - Sources : 06-webhook.md (Ce que Mailpit envoie), Worker.php (`deliver`), Message.php, schema.sql, sdk/src/types.ts.
    - Statut : **à préserver tel quel** (contrat de l'API et du SDK) ; calcul **à adapter** (Elixir).
    - V2 : spécifier précisément chaque champ (`Snippet` de Mailpit : 200 octets du HTML converti, sinon du texte, espaces compressés, puis `...` ; la documentation V1 dit 250 caractères). `ReturnPath` = `MAIL FROM` de l'enveloppe (LMTP/SMTP local), le serveur LMTP devant l'ajouter puisque Postfix `lmtp` ne pose pas `Return-Path`. `Tags` : Mailpit crée par défaut des tags depuis un en-tête `X-Tags` et depuis les adresses `nom+tag@…` : décider si V2 les reproduit ; sinon `[]`.

26. **MIME-04 — `Bcc` = destinataires d'enveloppe absents des en-têtes.**
    - V1 : Mailpit remplit `Bcc` avec les `RCPT TO` qui ne figurent ni dans `To` ni dans `Cc` ; l'API indexe `To`, `Cc` **et** `Bcc` dans `mailpit_message_recipients` (minuscules) : c'est ce qui permet aux jetons de liste et à `GET /v1/messages?address=` de trouver un mail envoyé en copie cachée.
    - Statut : **à préserver tel quel** (sinon des tests développeurs « en Bcc » cassent).
    - V2 : le relais reçoit la liste des destinataires d'enveloppe (LMTP/SMTP) et recalcule `Bcc`. Conditions : tous les destinataires dans **une seule** livraison (recipient limit), pas de réécriture d'adresse par Postfix (`canonical`/`virtual` vides). Avec une livraison Maildir via `virtual(8)` (option C), un fichier **par destinataire** : comportement différent (N mails au lieu d'un).

27. **MIME-05 — Corps décodés et pièces.**
    - V1 : `/api/v1/message/{id}` donne `Text`, `HTML`, `Inline[]` (images intégrées `cid:`), `Attachments[]` avec `PartID`, `FileName`, `ContentType`, `ContentID`, `Size`, `Checksums.SHA256` ; `/headers` donne `{"Nom": ["valeur", …]}` ; `/part/{PartID}` le binaire décodé. Le relais vérifie le SHA-256 annoncé (`hash_equals`) et borne le téléchargement à `max(Size pièce, Size mail) + 1 Mo`.
    - Contraintes en aval : `Part::ID_PATTERN = ^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` ; route Dashboard `/v1/app/messages/{id}/parts/{partId:[0-9.]+}` ; `mailpit_parts.part_id VARCHAR(50)` ; fichier `part-<PartID>` ; `kind ENUM('attachment','inline')` ; `MAX_PARTS = 1000`.
    - Statut : **à préserver tel quel** (formats) ; calcul **à adapter**.
    - V2 : parseur MIME Elixir (⚠️ bibliothèques à évaluer : `mail`, `gen_smtp`/`mimemail`) avec : numérotation `PartID` façon Mailpit, classification inline/attachment, décodage base64/QP, conversion des jeux de caractères vers UTF-8 (iso-8859-1, windows-1252…), RFC 2047/2231 pour les noms. ⚠️ **Casse des noms d'en-têtes** : Mailpit (Go) renvoie probablement des clés canonisées (`Message-Id`, `Mime-Version`, `Dkim-Signature`) ; si la V2 garde la casse d'origine (`Message-ID`), le contenu de `headers` change pour les utilisateurs du SDK. Vérifier sur la base actuelle (`SELECT JSON_KEYS(headers) FROM mailpit_messages LIMIT 20`).

### E. TLS : Certbot, plugin OVH, hook de déploiement

28. **TLS-01 — Certbot + plugin `dns-ovh` installés par pip.**
    - V1 : Debian 13 ne fournit pas `python3-certbot-dns-ovh`, et un plugin pip est invisible pour le Certbot Debian → `apt remove certbot`, `python3 -m venv /opt/certbot`, `pip install certbot certbot-dns-ovh`, lien `/usr/local/bin/certbot`, `certbot plugins` doit lister `dns-ovh`. Non mis à jour par `apt upgrade`.
    - Source : 04-tls.md (étape 1), 05 (Certbot).
    - Statut : **à préserver tel quel** (indépendant de Mailpit).
    - V2 : identique. Seul le hook change (TLS-03). Si l'API Phoenix est auto-hébergée, le même Certbot peut émettre le certificat de `api.…` (DNS-01, aucun port 80 nécessaire).

29. **TLS-02 — Renouvellement par timer systemd maison.**
    - V1 : `certbot-renew.service` (`Type=oneshot`, `ExecStart=/opt/certbot/bin/certbot renew -q`) + `certbot-renew.timer` (`OnCalendar=*-*-* 00,12:00:00`, `RandomizedDelaySec=1h`, `Persistent=true`, `WantedBy=timers.target`). Le message « Certbot has set up a scheduled task » s'affiche à tort.
    - Statut : **à préserver tel quel**.

30. **TLS-03 — Hook de déploiement.**
    - V1 : `/usr/local/bin/mailpit-cert-deploy.sh` (755, `set -e`) : `install -d -m 700 /etc/mailpit/certs`, copie `fullchain.pem` et `privkey.pem` en 600 depuis `$RENEWED_LINEAGE`, puis `systemctl restart mailpit` (coupure SMTP de quelques secondes). Le conteneur ne voit que ces deux fichiers (`Volume=/etc/mailpit/certs:/certs:ro`). Relance manuelle : `sudo RENEWED_LINEAGE=/etc/letsencrypt/live/mail.mondomaine.fr /usr/local/bin/mailpit-cert-deploy.sh`. Variante rootless : `chown` + `systemctl --user -M user@ restart mailpit` ; Debian 12 : `container-mailpit`.
    - Statut : **à adapter**.
    - V2 (Postfix natif) : Postfix lit la clé avec les droits root au démarrage des processus ⚠️ (à vérifier avec le `master.cf` Debian, où `smtpd` est historiquement chrooté) → pointer directement `/etc/letsencrypt/live/<nom>/` **ou** garder la copie dans `/etc/postfix/tls/` (isolement, même script). Remplacer `systemctl restart` par `systemctl reload postfix` (les nouveaux processus `smtpd` prennent le nouveau certificat, aucune connexion coupée). Renommer le script (`amnesic-cert-deploy.sh`) et mettre à jour `/etc/letsencrypt/renewal/<nom>.conf` (`renew_hook`/`deploy_hook`). Si un relais/API Elixir sert aussi du TLS : le même hook le recharge.

31. **TLS-04 — Jeton d'API OVH.**
    - V1 : créé sur `https://eu.api.ovh.com/createToken/`, validité **Unlimited** (sinon renouvellements en échec silencieux, certificat expiré ~30 jours plus tard), droits `GET /domain/zone/*`, `POST|PUT|DELETE /domain/zone/mondomaine.fr/*` ; fichier `/root/.secrets/ovh.ini` (dossier 700, fichier 600, `dns_ovh_endpoint = ovh-eu`, `application_key`, `application_secret`, `consumer_key`) ; obtention : `certbot certonly --dns-ovh --dns-ovh-credentials … --dns-ovh-propagation-seconds 60 -d mail.mondomaine.fr -m … --agree-tos --no-eff-email --deploy-hook …` (120 s si « No TXT record found ») ; révocation `GET /me/api/credential` puis `DELETE /me/api/credential/{credentialId}`.
    - Statut : **à préserver tel quel**. Pour une 2ᵉ zone (domaine d'organisation externe), le certificat du MX ne change pas : rien à faire.

32. **TLS-05 — Vérifications TLS.**
    - V1 : `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr` → `CN=mail.mondomaine.fr`, `issuer` Let's Encrypt, `Verify return code: 0 (ok)` ; `swaks … --tls` ; `certbot renew --dry-run` ; `systemctl list-timers | grep certbot` ; https://www.checktls.com/TestReceiver → « SSL/TLS is working correctly on this server » ; `tcpdump` pour voir `STARTTLS` ; dates Certbot et certificat présenté identiques et à plus de 30 jours (Let's Encrypt n'envoie plus d'e-mail d'expiration depuis 2025).
    - Statut : **à préserver tel quel** (les mêmes commandes fonctionnent contre Postfix).

### F. Interface web et API de Mailpit

33. **UI-01 — Interface web et API sur `127.0.0.1:8025`.**
    - V1 : `PublishPort=127.0.0.1:8025:8025`, jamais exposé ; accès local `http://localhost:8025` ou tunnel `ssh -L 8025:127.0.0.1:8025 utilisateur@IP_DU_SERVEUR` ; Basic auth `MP_UI_AUTH=admin:MotDePasseSolide` (pas d'espace dans le mot de passe) qui protège **aussi** l'API REST ; erreur 401 si identifiants faux ; variante reverse proxy (Caddy/nginx, garder `MP_UI_AUTH`, transmettre les WebSockets). Changer le mot de passe = modifier `MP_UI_AUTH` **et** `RELAY_MAILPIT_AUTH` puis redémarrer les deux services.
    - Usages : voir tous les mails (y compris non relayés), recherche `!tag:relayed`, retirer un tag pour renvoyer, vider la boîte, `curl -u admin …/api/v1/messages` (`"total":1`), `…/api/v1/message/latest`.
    - Sources : 01 (étapes 4, 7, Pour aller plus loin), 05, 07, 08.
    - Statut : **obsolète en V2** (en tant que composant) ; les **besoins** sont **à adapter** : consultation « côté serveur » des mails pas encore dans l'API, renvoi, refusés.
    - V2 : commandes du relais (équivalents de `status.php`, `retry-failed.php`, « renvoyer ID ») via `bin/relay rpc`/`eval` de la release Elixir ou une petite page d'administration locale ; `mailq`/`postqueue -p` pour la file Postfix ; la page **Statut** de Phoenix pour les compteurs. ⚠️ L'accès SSH au serveur derrière la box (port SSH redirigé ? clés seulement ?) n'est documenté nulle part : à formaliser.

34. **UI-02 — Points d'API Mailpit utilisés par le relais et l'exploitation.**
    - Voir « Contrats externes » (C-MP). Statut : **obsolète en V2** (remplacés par l'interface interne du spool).

### G. Webhook

35. **WH-01 — Webhook `MP_WEBHOOK_URL`.**
    - V1 : `POST` JSON (résumé du mail) vers **une seule** URL, réponse 2xx attendue en **moins de 5 s**, **aucun nouvel essai** (avertissement dans les logs, le mail reste stocké), ni signature ni en-tête d'authentification (conseil : secret dans l'URL `?token=` généré par `openssl rand -hex 24` — **refusé** par l'API, `401`). En-têtes `Content-Type: application/json`, `User-Agent: Mailpit/v1.x.x`, `Mailpit-Label` si `MP_LABEL`. URL invalide → Mailpit refuse de démarrer. URL selon l'emplacement : Internet `https://…`, même serveur `http://host.containers.internal:PORT/hook` (jamais `127.0.0.1`, service à l'écoute sur `0.0.0.0`), LAN `http://192.168.x.x:PORT/hook`. Avec le relais : `MP_WEBHOOK_URL=http://mailpit-relay:8080/hook`.
    - Sources : 06-webhook.md, 07 (étape 7).
    - Statut : **obsolète en V2** pour le réveil du relais (Postfix pousse le mail lui-même) ; **à adapter** si l'on veut garder la fonction « prévenir une application tierce à chaque mail » (Partie 6 facultative) → webhooks sortants **signés** (HMAC) émis par Phoenix après enregistrement complet, avec nouvel essai (⚠️ nouvelle fonctionnalité à décider).

36. **WH-02 — Piège `MP_WEBHOOK_LIMIT`.**
    - V1 : malgré l'aide (« requests per second »), c'est le **nombre minimum de secondes entre deux appels** ; défaut `1` : un 2ᵉ mail dans la même seconde ne déclenche **aucun** appel (ignoré, pas mis en attente). D'où `MP_WEBHOOK_LIMIT=0` (testé par la rafale de 10 mails, étape 4.4). `MP_WEBHOOK_DELAY` (défaut 0), `MP_LABEL` (en-tête + nom dans l'UI).
    - Statut : **obsolète en V2**. À garder comme **test de non-régression** : « 10 mails dans la même seconde → 10 mails dans l'API ».

37. **WH-03 — Le webhook n'est qu'un signal pour le relais.**
    - V1 : récepteur `POST /hook` → `202 {"status":"accepted"}` + `SIGUSR1` au worker ; contenu ignoré (un faux appel ne peut rien injecter) ; repli par recherche toutes les `RELAY_POLL_INTERVAL=30` s ; `GET /health` → `200 {"status":"ok"}` ; 405/404 sinon ; `PHP_CLI_SERVER_WORKERS=2` ; port 8080 **non publié** (seuls les conteneurs du réseau `mailpit`). Retard de 30 s = webhook cassé (diagnostic 4.1).
    - Statut : **obsolète en V2** (mécanisme) ; principe « une notification perdue n'entraîne pas de perte » **à préserver** (le spool est relu périodiquement).

### H. Podman, Quadlet, systemd

38. **SYS-01 — Conteneur Mailpit par Quadlet.**
    - V1 : `/etc/containers/systemd/mailpit.container` — `[Unit] Wants/After=network-online.target` ; `[Container] ContainerName=mailpit`, `Image=docker.io/axllent/mailpit:latest` (nom **complet** : pas de registre par défaut sous Debian), `EnvironmentFile=/etc/mailpit/mailpit.env`, `Volume=mailpit-data:/data`, `Volume=/etc/mailpit/certs:/certs:ro` (Partie 4), `Network=mailpit.network` (Partie 7), `PublishPort=25:1025`, `PublishPort=127.0.0.1:8025:8025`, `AutoUpdate=registry` ; `[Service] Restart=always` ; `[Install] WantedBy=multi-user.target`. Contrôle : `/usr/lib/systemd/system-generators/podman-system-generator --dryrun` (bloc `---mailpit.service---`). **Pas** de `systemctl enable` (erreur avec Quadlet). `podman pull` avant le premier démarrage (sinon délai de démarrage systemd dépassé sur connexion lente). Mode rootful choisi ; rootless décrit (sysctl `net.ipv4.ip_unprivileged_port_start=25`, `loginctl enable-linger`, `~/.config/containers/systemd/`, `WantedBy=default.target`, `systemctl --user`).
    - Statut : **obsolète en V2** (Postfix natif recommandé) ; si Postfix était conteneurisé, tout serait **à adapter** (et la perte de l'IP client réelle à surveiller).

39. **SYS-02 — Réseau Podman privé `mailpit` et conteneur du relais.**
    - V1 : `mailpit.network` (`NetworkName=mailpit`, `Subnet=10.89.25.0/24` fixe pour viser ufw) ; `aardvark-dns` (résolution par nom, `dns_enabled: true`, serveur DNS `10.89.25.1`) ; `mailpit-relay.container` (`After=mailpit.service`, `Image=localhost/mailpit-relay:latest`, `EnvironmentFile=/etc/mailpit/relay.env`, `ReadOnly=true`, sans volume, `Network=mailpit.network`, pas de `PublishPort`, `Restart=always`). Unités générées : `mailpit-network.service`, `mailpit.service`, `mailpit-relay.service`. Image construite localement (`podman build --pull -t localhost/mailpit-relay:latest /opt/mailpit-src/relay`, PHP 8.5 Alpine + `pcntl`, utilisateur `www-data`, `STOPSIGNAL SIGTERM`), **non** couverte par `podman auto-update`.
    - Statut : **à adapter** (si le relais Elixir reste conteneurisé) ou **obsolète** (relais natif).
    - V2 : relais Elixir en **release `mix`** (ERTS embarqué) lancée par une unité systemd native durcie (`User=amnesic-relay`, `ProtectSystem=strict`, `ReadWritePaths=/var/lib/amnesic-relay`, `Restart=always`, `NoNewPrivileges=yes`) — remplace `ReadOnly=true` ; ou image Podman construite en CI. Communication Postfix → relais : `inet:127.0.0.1:<port>` (simple, même avec un conteneur publié sur `127.0.0.1`) ou socket Unix (droits et chroot Postfix ⚠️). Plus besoin de réseau `mailpit` ni d'`aardvark-dns` si tout est natif.

40. **SYS-03 — Démarrage au boot et redémarrage automatique.**
    - V1 : `WantedBy=multi-user.target` + `Restart=always` ; le relais quitte en erreur si le récepteur ou le ping meurt, systemd le relance ; recette 5.4 : après `reboot`, les deux services `active (running)` sans action.
    - Statut : **à préserver tel quel**.
    - V2 : `systemctl enable --now postfix` (unité classique), unité du relais `WantedBy=multi-user.target`, `After=network-online.target postfix.service` ; supervision OTP dans la release.

### I. Pare-feu (ufw, pare-feu OVH)

41. **NET-01 — ufw et trafic routé vers les conteneurs.**
    - V1 (ufw actif en production, `deny (routed)` par défaut) :
      - Partie 1 : `ufw route allow proto tcp to 10.88.0.0/16 port 1025 comment 'Mailpit SMTP (Podman)'` (`ufw allow 25/tcp` **ne suffit pas** : trafic DNAT → chaîne `FORWARD`) ;
      - Partie 7 : `ufw route allow from 10.88.0.0/16` (sortie des conteneurs, build de l'image), `ufw route allow from 10.89.25.0/24` (sortie du réseau `mailpit`), `ufw allow proto udp|tcp from 10.89.25.0/24 to 10.89.25.1 port 53` (DNS interne `aardvark-dns`, filtré comme **entrant**), `ufw route allow proto tcp to 10.89.25.0/24 port 1025` (SMTP entrant après passage sur le réseau `mailpit` — **sans elle plus aucun mail n'arrive d'Internet alors que les tests locaux passent**), suppression de l'ancienne règle `10.88.0.0/16 1025` ;
      - Partie 6 (dépannage) : `ufw allow from 10.88.0.0/16 to any port 9000 proto tcp` pour un service local joint par `host.containers.internal`.
      - Pare-feu réseau OVH (« Edge Network Firewall ») : autoriser TCP 25 entrant si activé.
      - Symptômes documentés : `DNS: transient error` / `unable to select packages` (build), `Resolving timed out` + `UFW BLOCK … DST=10.89.25.1 … DPT=53` (`journalctl -k`), `Could not resolve host`.
    - Statut : **à adapter** (fortement simplifié).
    - V2 (Postfix natif) : `ufw allow 25/tcp comment 'SMTP entrant (Postfix)'` (chaîne `INPUT`, plus de règle routée pour le SMTP). Si le relais reste en conteneur : conserver la règle de sortie et la règle DNS de son réseau, et l'accès Postfix → relais en local. Si l'API Phoenix est auto-hébergée : `ufw allow 443/tcp` (et peut-être 80 pour une redirection) + redirection sur la box — **nouvelle surface d'attaque**. Toujours **ne pas** ouvrir de port d'administration.

### J. Serveur à la maison derrière une box

42. **HOME-01 — Contraintes de la box.**
    - V1 : opérateur qui ne bloque pas le **25 entrant** ; bail DHCP statique (IP `192.168.x.x`, pas `10.88.x.x`) ; redirection TCP 25 externe → 25 interne ; **ne pas** ouvrir 8025 ; `IP_DU_SERVEUR` = IP publique de la box (`curl -4 -s https://ifconfig.me`) ; IPv4 **fixe** indispensable (filtre IP de l'API) ; machine sans veille (`HandleLidSwitch=ignore` dans `/etc/systemd/logind.conf`) ; pas de *hairpin NAT* (tester depuis l'extérieur, partage de connexion d'un téléphone) ; beaucoup de box bloquent le 25 **sortant** (les tests `telnet`/`nc` depuis chez soi ne prouvent rien) ; option « protection SMTP » / SMTP ALG qui masque STARTTLS. Après reset/changement de box : recréer redirection et bail ; changement d'IP publique : mettre à jour l'A OVH et `dig +short A mail.mondomaine.fr @1.1.1.1`.
    - Sources : 01 (« Serveur à la maison »), 03, 04 (Dépannage), 05 (« Serveur à la maison »), 08 (0.2).
    - Statut : **à préserver tel quel** (indépendant du MTA). Bonus V2 : Postfix n'émettant rien (`default_transport = error`), le blocage du 25 sortant est sans effet.

### K. DNS OVH

43. **DNS-01 — Enregistrements A et MX.**
    - V1 : `A mail → IP_DU_SERVEUR` ; `MX test → mail.mondomaine.fr.` priorité 10 (point final obligatoire ; cible = nom d'hôte avec A, jamais IP ni CNAME) ; supprimer le **CNAME `mail → ssl0.ovh.net.`** de la zone OVH par défaut (sinon A refusé ou MX cassé) ou choisir un autre nom (`mx`, `mailpit`) ; possibilité de réutiliser un A existant (`vps.mondomaine.fr`) ; **pas d'AAAA** ; pas besoin de SPF/DKIM/DMARC/PTR pour recevoir ; propagation de quelques minutes à 24 h ; vérification `dig +short A mail…` / `dig +short MX test…` (`bind9-dnsutils`). Variante domaine principal : supprimer `mx0/mx1.mail.ovh.net.`, MX à sous-domaine vide, regex `@mondomaine\.fr$`.
    - Statut : **à préserver tel quel** (le nom `mail…` et le certificat restent).
    - V2 : identique. Optionnel : MTA-STS / TLS-RPT (le domaine qui **reçoit** publie sa politique TLS) ou DANE (DNSSEC OVH) — ⚠️ non nécessaires, à évaluer.

44. **DNS-02 — Plusieurs domaines, MX joker.**
    - V1 : un MX par sous-domaine d'organisation (`acme.test`), ou **joker** `*.test` (couvre tout sous-domaine **sans aucun** enregistrement propre, **pas** `test` lui-même ; si le formulaire OVH refuse : mode textuel `*.test 3600 IN MX 10 mail.mondomaine.fr.`), ou MX dans **sa** zone pour un domaine externe (`fly` → `mail.mondomaine.fr.`, pas de nouvel A). Production : MX joker `*.mail` → `mail.amnesic.dev.`.
    - Statut : **à préserver tel quel**.
    - V2 : si Phoenix devient auto-hébergé : nouvel enregistrement A (ou CNAME) pour `api…` vers la box/VPS, et TLS correspondant (TLS-01).

### L. Maintenance

45. **MAINT-01 — Calendrier.**
    - V1 : chaque mois : `apt update && apt upgrade`, état du service, date du certificat ; tous les 2–3 mois : `pip install --upgrade certbot certbot-dns-ovh` + `renew --dry-run` ; après une mise à jour majeure de Debian (13 → 14) : **recréer** `/opt/certbot` (version de Python) ; après reset de box : redirection et IP ; en cas de doute : vrai mail de test. `unattended-upgrades` (`dpkg-reconfigure -plow unattended-upgrades`).
    - Statut : **à adapter** (même calendrier, nouveaux composants).
    - V2 : Postfix mis à jour par `apt`/`unattended-upgrades` (gain de sécurité). Ajouter : mise à jour de la release Elixir du relais (et d'OTP/ERTS embarqué), contrôle `postfix check`, `postconf -n` versionné, `mailq` vide.

46. **MAINT-02 — Mise à jour de l'image Mailpit.**
    - V1 : `AutoUpdate=registry` + `systemctl enable --now podman-auto-update.timer` (vérification quotidienne, téléchargement, redémarrage, **retour à l'ancienne image** si le nouveau conteneur ne démarre pas) ; manuel `podman auto-update --dry-run` / `podman auto-update` ; version `podman exec mailpit /mailpit version` ; `podman image prune -f` ; risque `latest` (version majeure qui change des options → `journalctl -u mailpit -n 50` et notes de version GitHub). Relais : `git -C /opt/mailpit-src pull`, `podman build --pull …`, `systemctl restart mailpit-relay` (à refaire « de temps en temps » pour les correctifs PHP).
    - Statut : **obsolète en V2** (Mailpit) ; **à adapter** (relais).
    - V2 : versions **épinglées** (Postfix Debian, release du relais taguée) ; pas de mise à jour automatique d'une image `latest`.

47. **MAINT-03 — Vérifications régulières.**
    - V1 : `systemctl status mailpit --no-pager` (`active (running)`), `podman ps` (`Up`), `journalctl -u mailpit --since "7 days ago" -p warning`, `ss -ltnp | grep -E ':(25|8025) '`, `ufw status | grep 1025`, `swaks … --tls`, `ls -l /root/.secrets/ovh.ini` → `-rw-------`, `certbot certificates`, date du certificat présenté.
    - Statut : **à adapter**.
    - V2 : `systemctl status postfix`, `journalctl -u postfix -p warning --since "7 days ago"`, `ss -ltnp | grep ':25 '`, `ufw status | grep 25`, `mailq` (doit être vide ou presque), `qshape deferred` en cas d'accumulation, état du relais (spool : en attente / refusés), même contrôle TLS.

48. **MAINT-04 — Sauvegardes et restauration.**
    - V1 (facultatif, mails de test) : `podman volume export mailpit-data -o mailpit-data.tar` ; `tar czf mailpit-config.tar.gz /etc/mailpit /etc/containers/systemd/mailpit.container /usr/local/bin/mailpit-cert-deploy.sh /etc/letsencrypt /root/.secrets/ovh.ini` (à garder hors du serveur et protéger) ; restauration : `systemctl stop mailpit`, `podman volume import mailpit-data mailpit-data.tar`, `systemctl start mailpit`.
    - Statut : **à adapter**.
    - V2 : `/etc/postfix/` (dont tables `postmap`), `/etc/letsencrypt`, `/root/.secrets/ovh.ini`, hook, unités systemd, config du relais, **spool du relais** (s'il porte la file et la copie 7 jours). La file Postfix elle-même n'est pas à sauvegarder (transitoire). ⚠️ Le `tar` V1 oublie `mailpit.network` et `mailpit-relay.container` (Partie 7).

49. **MAINT-05 — Nettoyage côté API déclenché par le relais.**
    - V1 : l'API nettoie au plus toutes les 15 min après une requête acceptée du relais (mail, pièce ou ping 30 s) ; relais arrêté longtemps → `php bin/cleanup.php` (SSH) ou tâche planifiée OVH quotidienne ; log `var/log/api.log` archivé à 10 Mo (`log_max_size`).
    - Statut : **à adapter** (Phoenix : tâche périodique interne, ex. Oban/`:timer`, indépendante du relais — simplification).

### M. Debian 12 vs 13

50. **DEB-01 — Debian 13 requis, Debian 12 en annexe.**
    - V1 : Debian 13 (Trixie) = Podman 5.4 avec **Quadlet** ; Debian 12 (Bookworm) = Podman 4.3 **sans** Quadlet → `podman run` + `podman generate systemd --new --files --name …` + `systemctl enable --now container-mailpit.service` (et `container-mailpit-relay`), noms d'unité différents à reporter partout (hook TLS, journalctl). `mailpit.env` relu à chaque redémarrage sans régénération. Python de Debian change à chaque version majeure (venv Certbot).
    - Statut : **à adapter / en grande partie obsolète**.
    - V2 : Postfix est dans les deux versions avec la même configuration (⚠️ versions : ~3.7 en Bookworm, ~3.10 en Trixie, à vérifier ; `compatibility_level` à fixer explicitement). Si plus aucun conteneur : l'annexe Debian 12 disparaît. Recommandation : **Debian 13 seulement** en V2 (Debian 12 est en LTS depuis mi-2026 ⚠️ dates à confirmer). Paquets Elixir/Erlang de Debian trop anciens ou incertains ⚠️ → construire la release ailleurs (CI ou conteneur de build) sur la même base Debian (glibc/OpenSSL).

---

## Contrats externes

### C-SMTP — Contrat SMTP vu des expéditeurs (à préserver)

| Élément | V1 (Mailpit) | Attendu en V2 (Postfix) |
|---|---|---|
| Port / interface | TCP 25 sur toutes les IPv4 (via box : 25 → 25) | idem |
| Bannière / nom | ⚠️ non documenté (nom interne Mailpit) | `myhostname = mail.mondomaine.fr` (doit correspondre au MX et au certificat) |
| AUTH | aucune | aucune |
| STARTTLS | proposé, non exigé, certificat `CN=mail.mondomaine.fr` Let's Encrypt | `smtpd_tls_security_level = may`, même certificat |
| `RCPT TO` hors domaines | refus **5xx** (550 vu en recette) | `reject_unauth_destination` → 554 par défaut (`relay_domains_reject_code`, mettre 550 pour l'identique) |
| `RCPT TO` d'un domaine accepté | **toute** partie locale acceptée | `relay_recipient_maps` vide |
| Fin de DATA | `250` | `250 2.0.0 Ok: queued as <ID>` |
| Taille | pas de limite documentée ; 50 Mio par défaut en v1.35.1 | `message_size_limit` explicite (≥ 25 Mo, proposé 50 Mo), refus `552` à la session |
| Rebonds | jamais | jamais (rejets en session, pas de 5xx du relais, `default_transport = error`) |
| IPv6 | non annoncé (pas d'AAAA) | `inet_protocols = ipv4` |

### C-ENV — Variables de Mailpit (`/etc/mailpit/mailpit.env`, 600, sans guillemets)

| Variable | Valeur V1 | Rôle | V2 |
|---|---|---|---|
| `MP_DATABASE` | `/data/mailpit.db` | stockage persistant (SQLite, volume `mailpit-data`) | spool du relais |
| `MP_MAX_MESSAGES` | `4096` (anciennement 1000) | rétention en nombre | rétention du spool / API |
| `MP_MAX_AGE` | `7d` (anciennement 30d) | rétention en âge | idem + `maximal_queue_lifetime = 7d` |
| `MP_SMTP_ALLOWED_RECIPIENTS` | `@test\.mondomaine\.fr$` (ou regex multi-domaines) | filtre `RCPT TO` | `relay_domains` (+ table) |
| `MP_UI_AUTH` | `admin:MotDePasseSolide` | Basic auth UI + API 8025 | obsolète |
| `TZ` | `Europe/Paris` | fuseau de `Created` | obsolète (UTC) |
| `MP_SMTP_TLS_CERT` / `MP_SMTP_TLS_KEY` | `/certs/fullchain.pem` / `/certs/privkey.pem` (ou `sans:…`) | STARTTLS | `smtpd_tls_chain_files` |
| `MP_WEBHOOK_URL` | `http://mailpit-relay:8080/hook` | réveil du relais | obsolète |
| `MP_WEBHOOK_LIMIT` | `0` | secondes minimum entre appels (défaut 1) | obsolète |
| `MP_WEBHOOK_DELAY` | non défini (défaut 0) | délai avant appel | obsolète |
| `MP_LABEL` | non défini | en-tête `Mailpit-Label` du webhook + nom dans l'UI (n'atteint **pas** l'API avec le relais) | obsolète |
| `MP_VERBOSE` | temporaire `true` | journal de chaque connexion | obsolète (Postfix journalise tout) |
| `MP_SMTP_AUTH` | **interdit** | — | `smtpd_sasl_auth_enable = no` |
| `MP_SMTP_REQUIRE_STARTTLS` | **interdit** | — | `smtpd_tls_security_level = may` (pas `encrypt`) |

### C-MP — API HTTP de Mailpit consommée (relais + exploitation) — obsolète en V2, mais spécifie le besoin

Base `http://mailpit:8025` (depuis le relais) ou `http://127.0.0.1:8025` (hôte), Basic auth `MP_UI_AUTH`.

| Méthode / route | Utilisé par | Contrat retenu |
|---|---|---|
| `GET /api/v1/search?query=…&limit=…&start=…` | Worker, status.php, Heartbeat, retry-failed.php, recette 5.3 | résumés **du plus récent au plus ancien** ; total lu dans `messages_count` (sinon `total`) ; syntaxe `tag:x`, `!tag:x`, `after:AAAA-MM-JJ` ; `400` si requête invalide |
| `GET /api/v1/messages[?limit=1]` | recette 0.1/4.1, Partie 1 | liste avec `total`, `Read`, `Tags` |
| `DELETE /api/v1/messages` | Partie 5 (vider) | supprime tout |
| `PUT /api/v1/messages` `{"IDs":[…],"Read":false}` | Worker (`markUnread`) | **sans `IDs`, modifie tous les messages** |
| `GET /api/v1/message/{ID}` / `…/latest` | Worker, recette 0.1, Partie 6 | mail complet (`Text`, `HTML`, `Date`, `ReturnPath`, `Inline[]`, `Attachments[]` avec `PartID`, `FileName`, `ContentType`, `ContentID`, `Size`, `Checksums.SHA256`) ; **marque le mail lu** ; `404` si supprimé |
| `GET /api/v1/message/{ID}/headers` | Worker | `{"Nom": ["valeur", …]}` |
| `GET /api/v1/message/{ID}/part/{PartID}` | Worker | binaire décodé |
| `PUT /api/v1/tags` `{"IDs":[…],"Tags":[…]}` | Worker, retry-failed.php, recette 5.3 | **remplace** la liste ; réponse `ok` |

Tags : `relayed` (livré complet), `relay-failed` (refus définitif). Recherche « en attente » : `!tag:relayed !tag:relay-failed [RELAY_QUERY]`.

### C-WH — Webhook Mailpit → relais (obsolète en V2)

- Requête : `POST http://mailpit-relay:8080/hook`, `Content-Type: application/json`, `User-Agent: Mailpit/v1.x.x`, `Mailpit-Label` si `MP_LABEL` ; corps = résumé (`ID`, `MessageID`, `Read`, `From`, `To`, `Cc`, `Bcc`, `ReplyTo`, `ReturnPath`, `Subject`, `Created`, `Username`, `Tags`, `Size`, `Attachments`, `Snippet`) ; délai 5 s ; aucun nouvel essai.
- Récepteur du relais : `POST /hook` → `202 {"status":"accepted"}` ; `GET /health` → `200 {"status":"ok"}` ; autre méthode sur ces chemins → `405 {"error":"Method Not Allowed"}` ; autre chemin → `404 {"error":"Not Found"}` ; écoute `RELAY_LISTEN=0.0.0.0:8080`.

### C-DATA — Champs produits par Mailpit dont dépendent l'API et le SDK (à reproduire par l'Elixir)

| Champ | Format exigé en aval | Source V1 | Remarque V2 |
|---|---|---|---|
| `ID` | `^[A-Za-z0-9_-]{1,64}$`, unique (`uq_mailpit_id`) | Mailpit (22 car.) | généré une fois par le relais, stable entre essais |
| `Created` | date ISO obligatoire (`champ « Created » manquant` sinon `422`) | réception Mailpit | réception Postfix, UTC |
| `PartID` | `^[0-9]{1,4}(\.[0-9]{1,4}){0,9}$`, route `[0-9.]+` | arbre MIME Mailpit | même numérotation |
| `Kind` | `attachment` \| `inline` | Mailpit (`Attachments` / `Inline`) | règle de classification à spécifier |
| `Snippet` | texte (200 octets puis `...` côté Mailpit) | Mailpit | algorithme à figer |
| `Bcc` | liste d'adresses | enveloppe − en-têtes | idem, tous les RCPT d'une même livraison |
| `Headers` | objet nom → liste | Mailpit (casse ⚠️) | casse à décider |
| `Size` | entier ≥ 0 | octets du brut | inclut le `Received` de Postfix |
| `Username` | chaîne | utilisateur SMTP AUTH (vide) | `""` |
| `Tags` | liste de chaînes | tags Mailpit (`X-Tags`, adresses `nom+tag@…`) | `[]`, ou les mêmes sources |
| `MessageID` | ≤ 998 car., sans `<>` | en-tête | idem |
| `Text` / `HTML` | UTF-8 | décodés par Mailpit | décodage + jeux de caractères |
| SHA-256 des pièces | hex minuscule | `Checksums.SHA256` | calculé par le relais (et vérifié par l'API) |

### C-FILES — Fichiers, chemins, unités

| Chemin / objet | Droits | Rôle | V2 |
|---|---|---|---|
| `/etc/mailpit/mailpit.env` | 600 | config Mailpit | obsolète |
| `/etc/mailpit/relay.env` | 600 | config relais (`RELAY_*`) | config relais Elixir (`/etc/amnesic/relay.env` ?) |
| `/etc/mailpit/certs/{fullchain,privkey}.pem` | dossier 700, fichiers 600 | certificats copiés | `/etc/postfix/tls/` ou lecture directe de `/etc/letsencrypt/live/…` |
| `/etc/containers/systemd/mailpit.container`, `mailpit.network`, `mailpit-relay.container` | — | Quadlet | obsolètes (sauf relais conteneurisé) |
| volume `mailpit-data` → `/data/mailpit.db` | — | base Mailpit | spool du relais |
| `/opt/mailpit-src` (clone Git) | — | sources du relais | artefact de release |
| `localhost/mailpit-relay:latest` | — | image relais | release Elixir |
| `/usr/local/bin/mailpit-cert-deploy.sh` | 755 | hook Certbot | hook renommé, `postfix reload` |
| `/opt/certbot` + `/usr/local/bin/certbot` | — | Certbot pip | inchangé |
| `/etc/systemd/system/certbot-renew.{service,timer}` | — | renouvellement | inchangé |
| `/root/.secrets/ovh.ini` | dossier 700, fichier 600 | jeton OVH | inchangé |
| `/etc/letsencrypt/renewal/mail.mondomaine.fr.conf` | — | options de renouvellement (plugin, hook) | hook à mettre à jour |
| Unités : `mailpit.service`, `mailpit-relay.service`, `mailpit-network.service`, `podman-auto-update.timer`, `certbot-renew.timer` ; Debian 12 : `container-mailpit(.service)`, `container-mailpit-relay` | — | — | `postfix.service`, `amnesic-relay.service`, `certbot-renew.timer` |

### C-NET — Réseau

- Podman par défaut `10.88.0.0/16` ; réseau `mailpit` `10.89.25.0/24`, passerelle/DNS `10.89.25.1`, Mailpit vu en `10.89.25.2` lors de la recette.
- Ports : 25 (public) → 1025 (conteneur) ; 8025 sur `127.0.0.1` ; relais 8080 non publié ; récepteur de test 9000 (temporaire, jamais ouvert).
- Règles ufw exactes : voir NET-01.
- Box : TCP 25 → IP locale:25 ; pas de 8025.
- Le relais sort en **IPv4** (réseau Podman sans IPv6) ; l'API n'autorise que l'IPv4 du serveur (`allowed_ips`).

### C-DNS — Zone OVH

| Type | Nom | Cible | Note |
|---|---|---|---|
| A | `mail` | IP publique (box) | supprimer le CNAME `mail → ssl0.ovh.net.` par défaut |
| MX | `test` (prod : `mail`) | `mail.mondomaine.fr.` prio 10 | point final |
| MX | `*.test` (prod : `*.mail`) | idem | joker : sous-domaines sans enregistrement propre |
| MX | `acme.test` | idem | alternative au joker |
| MX (autre zone) | `fly` dans `autredomaine.com` | `mail.mondomaine.fr.` | pas d'A supplémentaire |
| TXT temporaire | `_acme-challenge.mail` | — | créé/supprimé par Certbot |
| AAAA | — | — | à éviter |

### C-OVHAPI — Jeton OVH pour Certbot

Droits `GET /domain/zone/*`, `POST|PUT|DELETE /domain/zone/<zone>/*` ; validité illimitée ; endpoint `ovh-eu`.

### C-LOG — Messages de journal sur lesquels s'appuient la doc et la recette

- Mailpit : refus et erreurs seulement ; erreurs de webhook `connection refused`, `i/o timeout`, `Client.Timeout exceeded`, `no such host`, codes `401/403/404`.
- Relais : `démarrage : écoute sur 0.0.0.0:8080, Mailpit=… (auth oui), API=… (jeton 3f9a…), recherche « !tag:relayed !tag:relay-failed after:… » toutes les 30 s, ping de santé toutes les 30 s` ; `mail <ID> enregistré par l'API (<sujet>), N pièce(s) envoyée(s), essai N` ; `échec de l'essai N (…), nouvel essai dans N s` ; `refusé par l'API (…) : tag « relay-failed » posé dans Mailpit` ; `supprimé de Mailpit avant d'avoir été relayé` ; `Mailpit /api/v1/search : Resolving timed out` ; `ping de santé non enregistré : …` (puis toutes les 10 min) ; `ping de santé envoyé sans les compteurs : …` ; `un autre relais tourne déjà dans ce conteneur`.
- En V2 : redéfinir ces messages (la recette et le dépannage les citent) et ajouter ceux de Postfix (`status=deferred`, `NOQUEUE: reject: RCPT from … Relay access denied`, `message size … exceeds size limit`, `Anonymous TLS connection established`).

---

## Configuration et valeurs par défaut

### Valeurs V1 et équivalents proposés

| Sujet | V1 (valeur effective) | Défaut de l'outil V1 | Équivalent V2 proposé (⚠️ = à valider) |
|---|---|---|---|
| Écoute SMTP | `PublishPort=25:1025` | Mailpit écoute 1025 | `master.cf` : `smtp inet n - y - - smtpd` (ou `postscreen`), `inet_interfaces = all` |
| Protocoles IP | IPv4 (pas d'AAAA) | — | `inet_protocols = ipv4` |
| Domaines acceptés | regex `MP_SMTP_ALLOWED_RECIPIENTS` | tout accepté si absent | `relay_domains` (liste, `texthash:`, `pcre:` ⚠️, `socketmap:` ⚠️) |
| Parties locales | toutes | — | `relay_recipient_maps =` (vide) |
| Anti-relais | implicite (Mailpit n'envoie rien) | — | `smtpd_relay_restrictions = reject_unauth_destination`, `mynetworks = 127.0.0.0/8`, `default_transport = error:…`, `mydestination =`, `local_transport = error:…` |
| Code de rejet hors domaine | 550 (observé) | — | `relay_domains_reject_code = 550` ⚠️ (défaut 554) |
| Auth SMTP | aucune | — | `smtpd_sasl_auth_enable = no` |
| Restrictions client/HELO/expéditeur | aucune (Mailpit accepte tout) | — | **laisser vides** (`smtpd_client_restrictions =`, `smtpd_helo_restrictions =`, `smtpd_sender_restrictions =`, `smtpd_helo_required = no`) pour ne pas refuser des mails de test « exotiques » (`noreply@localhost`…) ; éventuellement `smtpd_data_restrictions = reject_unauth_pipelining`, `disable_vrfy_command = yes` |
| Anti-robots | aucun (pas d'antispam) | — | `postscreen` **optionnel** : test de pré-salutation seulement, **sans DNSBL** (un expéditeur de test sur une IP cloud listée serait refusé ; les miroirs publics Spamhaus refusent les résolveurs publics) ; ⚠️ `postscreen_greet_wait` ajoute ~6 s à la première connexion de chaque client (impact sur `wait`/SDK) ; tests « profonds » désactivés (ils imposent une reconnexion) |
| Taille max | aucune configurée | 50 Mio en v1.35.1, aucune en v1.27.0 | `message_size_limit = 52428800` ; `queue_minfree` ≥ 1,5 × cette valeur ⚠️ ; `header_size_limit` (102400 par défaut, l'excédent est tronqué ⚠️) |
| Destinataires / message | non configuré | 100 (Mailpit) | `smtpd_recipient_limit = 100` ou `1000` (défaut) — à décider |
| TLS serveur | `MP_SMTP_TLS_CERT/KEY` | pas de TLS | `smtpd_tls_chain_files = /etc/letsencrypt/live/mail…/privkey.pem, …/fullchain.pem`, `smtpd_tls_security_level = may`, `smtpd_tls_loglevel = 1`, `smtpd_tls_received_header = yes`, `smtpd_tls_protocols = >=TLSv1` ⚠️ (rester permissif sur un MX public), `smtpd_tls_session_cache_database = btree:${data_directory}/smtpd_scache` |
| Rétention en âge | `MP_MAX_AGE=7d` | ⚠️ illimitée | spool relais 7 j ; `maximal_queue_lifetime = 7d`, `bounce_queue_lifetime = 7d` ⚠️ |
| Rétention en nombre | `MP_MAX_MESSAGES=4096` | ⚠️ 500 par défaut dans Mailpit (à vérifier) | spool relais 4096 ; côté Postfix : pas d'équivalent, `queue_minfree` |
| Nouvel essai vers le relais | relais : 30 s → 3600 s | — | `minimal_backoff_time = 30s`, `maximal_backoff_time = 1h`, `queue_run_delay = 30s`, `postqueue -f` au démarrage du relais |
| Concurrence vers le relais | 1 mail à la fois | — | `master.cf` : `amnesic unix - - n - 1 lmtp` (maxproc 1) + `amnesic_destination_recipient_limit = 1000` (tous les RCPT ensemble) ⚠️ |
| Transport vers le relais | webhook + API Mailpit | — | `relay_transport = amnesic:inet:127.0.0.1:2424` (LMTP) ou `smtp:[127.0.0.1]:2525` (SMTP local) ; `lmtp_send_xforward_command = yes` ⚠️ (IP du client d'origine et ID de file) ; le serveur du relais **doit annoncer `8BITMIME` et `SMTPUTF8`** (sinon conversion MIME par Postfix ou rebond des adresses UTF-8 ⚠️) ; ou `disable_mime_output_conversion = yes` |
| Pendant la bascule | — | — | `soft_bounce = yes` (tout 5xx devient 4xx : rien n'est perdu si une règle est fausse ; à retirer après validation) |
| Notifications postmaster | — | — | `notify_classes`, `2bounce_notice_recipient` : décider (alias vers une adresse capturée, ex. `postmaster@test.mondomaine.fr`) ⚠️ |
| Journal | refus/erreurs seulement | — | journald (`journalctl -u postfix`) ou `maillog_file = /var/log/postfix.log` |
| Compatibilité | — | — | `compatibility_level` = valeur du paquet installé (ne pas copier une valeur d'un tuto) |
| Webhook | `MP_WEBHOOK_LIMIT=0`, URL relais | `MP_WEBHOOK_LIMIT=1` | sans objet |
| UI | `127.0.0.1:8025`, `MP_UI_AUTH` | ouverte sans auth | sans objet |
| Fuseau | `TZ=Europe/Paris` | UTC | UTC partout, affichage par `app.timezone` (Europe/Paris) |
| Relais (Mailpit) | `RELAY_MAILPIT_URL=http://mailpit:8025`, `RELAY_MAILPIT_AUTH`, `RELAY_POLL_INTERVAL=30`, `RELAY_BATCH_SIZE=50` (≤ 500), `RELAY_TAG_DONE=relayed`, `RELAY_TAG_FAILED=relay-failed`, `RELAY_QUERY` (vide), `RELAY_KEEP_UNREAD=true`, `RELAY_LISTEN=0.0.0.0:8080` | — | obsolètes ; à remplacer par `RELAY_SPOOL_DIR`, `RELAY_LMTP_LISTEN`, rétention, intervalle de relecture du spool |
| Relais (API, inchangés) | `RELAY_API_URL` (https obligatoire sauf localhost/127.0.0.1/::1, sans `?`), `RELAY_API_TOKEN` (≥ 32 car., sans espace), `RELAY_LABEL`, `RELAY_TIMEOUT=60` (ping : 10 s max), `RELAY_HEARTBEAT_INTERVAL=30` (0 = désactivé, ≤ 60 conseillé) | — | à préserver (cf. inventaire 05) |
| API (liés à Mailpit) | `webhook.allowed_ips` (IPv4 du serveur seule), `webhook.max_messages=4096`, `webhook.max_age_days=7`, `webhook.max_body_size=8 Mo`, `webhook.max_attachment_size=8 Mo` | — | à renommer ; `allowed_ips` dépend de l'hébergement de Phoenix |
| Certbot | timer 00:00/12:00 ± 1 h, `Persistent=true`, propagation 60 s | — | inchangé |

### Esquisse de configuration Postfix (proposition, non testée)

```ini
# /etc/postfix/main.cf (extrait) — ⚠️ à valider sur Debian 13 avec postconf -n / postfix check
compatibility_level = <valeur du paquet>
myhostname = mail.mondomaine.fr
myorigin = $myhostname
mydestination =
local_recipient_maps =
local_transport = error:5.1.1 aucune distribution locale
default_transport = error:5.7.1 ce serveur n'envoie aucun mail
inet_interfaces = all
inet_protocols = ipv4
mynetworks = 127.0.0.0/8
smtpd_banner = $myhostname ESMTP
disable_vrfy_command = yes

# Domaines reçus (équivalent de MP_SMTP_ALLOWED_RECIPIENTS)
relay_domains = test.mondomaine.fr, .test.mondomaine.fr
relay_recipient_maps =
relay_domains_reject_code = 550
relay_transport = amnesic:inet:127.0.0.1:2424
smtpd_relay_restrictions = reject_unauth_destination
smtpd_recipient_restrictions = reject_unauth_destination

# Taille, file d'attente, nouveaux essais
message_size_limit = 52428800
maximal_queue_lifetime = 7d
bounce_queue_lifetime = 7d
minimal_backoff_time = 30s
maximal_backoff_time = 1h
queue_run_delay = 30s
amnesic_destination_recipient_limit = 1000
amnesic_destination_concurrency_limit = 1

# TLS entrant opportuniste
smtpd_tls_chain_files = /etc/letsencrypt/live/mail.mondomaine.fr/privkey.pem,
    /etc/letsencrypt/live/mail.mondomaine.fr/fullchain.pem
smtpd_tls_security_level = may
smtpd_tls_loglevel = 1
smtpd_tls_received_header = yes

# Pendant la bascule seulement
soft_bounce = yes
```

```ini
# /etc/postfix/master.cf (extrait)
smtp      inet  n  -  y  -  -  smtpd
amnesic   unix  -  -  n  -  1  lmtp
  -o lmtp_send_xforward_command=yes
```

Hook Certbot V2 :

```sh
#!/bin/sh
# /usr/local/bin/amnesic-cert-deploy.sh — appelé par Certbot après chaque obtention/renouvellement
set -e
systemctl reload postfix
# + rechargement du TLS de Phoenix si l'API est hébergée sur ce serveur
```

---

## Tests existants

### T-1. Recettes manuelles des Parties 1 à 7

| Partie | Vérification | Ce qu'elle prouve | Équivalent V2 |
|---|---|---|---|
| 1 ét. 2 | `ss -ltnp \| grep ':25 '` vide | port libre | idem avant installation de Postfix |
| 1 ét. 4 | `podman-system-generator --dryrun` | Quadlet valide | `postfix check` + `postconf -n` |
| 1 ét. 5 | `podman ps` (Up), `journalctl -u mailpit -n 30` | service démarré | `systemctl status postfix`, `journalctl -u postfix` |
| 1 ét. 5 | `swaks --to essai@test…` → `250` | domaine accepté | idem |
| 1 ét. 5 | `swaks --to quelquun@gmail.com` → 5xx après `RCPT TO` | filtre + pas d'open relay | idem (550/554) + test externe |
| 1 ét. 5 | `curl -u admin …/api/v1/messages` → `"total":1` | stockage | spool du relais / API |
| 1 ét. 6 | `ufw status` → `10.88.0.0/16 1025/tcp ALLOW FWD` | règle routée | `ufw status` → `25/tcp ALLOW` |
| 2 ét. 4 | `dig +short A mail…`, `dig +short MX test…` ; organisations : `dig +short MX acme.test…` | DNS | idem |
| 3 | vrai mail depuis Gmail + `journalctl -f` (+ `MP_VERBOSE`) | chaîne réelle, box, pare-feu | idem, journal Postfix |
| 4 ét. 5 | `openssl s_client -starttls smtp …` (`Verify return code: 0`), `swaks --tls`, `certbot renew --dry-run`, checktls.com, `tcpdump` | TLS réel | idem + en-tête `Received` `ESMTPS` |
| 5 | `ss -ltnp` (25 public, 8025 local), `ufw status \| grep 1025`, `certbot certificates`, dates du certificat | santé | adaptées |
| 6 ét. 3 | récepteur Python sur `0.0.0.0:9000` + `swaks` | contenu du webhook | obsolète (ou test des webhooks Phoenix) |
| 7 ét. 1 | `podman run alpine … nslookup … && wget … && echo OK` | sortie conteneurs + DNS | seulement si relais conteneurisé |
| 7 ét. 6 | `--dryrun \| grep -E '^---\|rror'` → 3 unités | Quadlet | obsolète |
| 7 ét. 8 | ligne `démarrage : …`, `podman network inspect mailpit \| grep dns_enabled` | config relais, DNS | ligne de démarrage du relais Elixir |
| 7 ét. 9 | `swaks … --attach @/etc/os-release` → `enregistré par l'API …, 1 pièce(s)` en 1–2 s ; tag `relayed`, non lu ; tables `mailpit_messages`, `mailpit_parts` (`stored`), `var/messages/<ID>/` ; Statut « Connecté » | chaîne complète | idem sans tag/non-lu |

### T-2. Recette de la Partie 8 (à transposer intégralement)

Repères : 🖥️ serveur (SSH), ☁️ OVH (espace client, FTP, phpMyAdmin), 💻 ordinateur **hors** du réseau du serveur. Règle : ne passer à l'étape suivante que si la précédente passe ; consigner chaque écart dans le journal.

| Étape | Où | Vérifie | Résultat attendu V1 | Transposition V2 |
|---|---|---|---|---|
| 0.1 | 🖥️ | Mailpit tourne et reçoit | `active (running)`, `swaks` OK, `"Subject":"Phase 0"` via `/api/v1/message/latest` | Postfix + relais actifs, `swaks` → `250 … queued as`, mail visible dans le spool/API |
| 0.2 | 🖥️ | IP publiques de sortie | IPv4 fixe notée ; IPv6 temporaire → **non** autorisée ; tous les `curl` en `-4` ; plage `/64` si un jour IPv6 | dépend de l'hébergement de Phoenix (inutile si même machine) |
| 1.1 | 💻 | préparation API | `composer install --no-dev`, `config.php`, jeton `openssl rand -hex 32` | build/release Phoenix, secrets |
| 1.2 | ☁️ | base, FTP, multisite, PHP | tables importées, fichiers cachés envoyés, SSL « Activé », PHP ≥ 8.4 | déploiement Phoenix (migrations Ecto, TLS) |
| 1.3 | 💻 | DNS + SSL + PHP + filtre IP | `POST /v1/messages` → `403` ; `404 text/html` sur `/v1/app/inconnue`, `404 application/json` sur `/v1/inconnue` | idem (codes et types de contenu) |
| 1.4 | 🖥️ | fichiers sensibles | `403`/`404` sur 18 chemins (`config.php`, `.env`-like, `vendor/…`, `var/log/api.log`…), **aucun `200`** | liste à adapter à Phoenix (aucun fichier servi hors `priv/static`) |
| 1.5 | 💻 | HTTPS obligatoire | `301` vers https, `POST` http → `403` `{"error":"HTTPS obligatoire : renvoyez la requête en https://"}`, `strict-transport-security: max-age=31536000` | idem |
| 1.6 | 💻☁️ | premier admin du Dashboard | `bin/create-admin.php` (12 car. min), `INSERT` dans phpMyAdmin, connexion ; blocage 5 échecs/24 h → 72 h ; bannissement à 30 | tâche `mix`/release ; mêmes règles |
| 2.1 | 🖥️ | jeton hors historique | `read -rsp` | idem |
| 2.2 | 🖥️ | jeton obligatoire | `401`, `401`, puis `200` `{"total":0,…}` ; `403` partout = IP/`-4` | idem |
| 2.3 | 🖥️ | filtre IPv4/IPv6 | IPv4 `200`, IPv6 `403` (ou `000`) | selon hébergement |
| 2.4 | 🖥️ | ingestion manuelle | message `201` `{"status":"created","complete":false,"missing":["2"],"too_large":[]}`, pièce avec `X-Content-SHA256` → `201 stored complete:true`, renvoi `200 duplicate`, liste sans `text`, détail avec `text`, `405` = ancienne version ; `Created` = maintenant sinon purge à 7 j | idem (contrat d'ingestion) |
| 2.5 | ☁️ | stockage | lignes `mailpit_messages`/`mailpit_parts`, fichier `part-2` = `hello` ; nettoyage | idem |
| 2.6 | 🖥️ | requête de 5 Mo | `201`, `complete:true` | idem + test **SMTP** d'une pièce de 8 Mo (taille Postfix) |
| 3.1 | 🖥️ | installation relais | `RELAY_QUERY=after:<date du jour>`, règles ufw | installation relais Elixir + transport Postfix |
| 3.2 | 🖥️ | config au démarrage | ligne `démarrage : …` (API, `auth oui`, 4 car. du jeton, `after:`, ping 30 s), pas de `ping … non enregistré` | ligne de démarrage équivalente |
| 3.3 | 🖥️ | relais ↔ Mailpit | `/health` → `{"status":"ok"}`, `gethostbyname("mailpit")` → `10.x`, réseaux, `dns_enabled: true` | Postfix → relais : `swaks --protocol LMTP --server 127.0.0.1:2424` ⚠️ (ou `--port 2525` en SMTP) |
| 3.4 | 🖥️ | IP vue par l'API | IP du conteneur = IPv4 de 0.2 | selon hébergement |
| 3.5 | 🖥️ | rien d'exposé | `podman port mailpit-relay` vide, pas de `:8080` | `ss -ltnp` : port du relais seulement sur `127.0.0.1` |
| 3.6 | 💻 | page Statut | « Connecté », < 30 s, latence, 0/0, disponibilité, rechargement chaque minute | idem |
| 4.1 | 🖥️ | trajet simple | `enregistré par l'API (Phase 4.1), 0 pièce(s), essai 1` en 1–2 s ; API `complete:true` ; Mailpit `Read:false`, `Tags:["relayed"]` ; 30 s = webhook cassé | idem sans tag ; latence SMTP→API ≤ 2 s |
| 4.1 bis | 🖥️ | `wait`/`since` | `count:1`, `waited_ms` 5000–8000, réponse en 6–8 s ; sans mail : `count:0` après 10 s ; `curl: (28)` si `--max-time` < `wait` | idem (sensible au délai `postscreen`) |
| 4.2 | 🖥️ | HTML + image `cid:` + PJ | 2 pièces (`inline` `point.png`, `attachment` `note.txt`) `stored`, `text`, `"cid:" in html`, en-têtes | **critique pour le parseur MIME Elixir** |
| 4.3 | 🖥️ | pièce trop grosse | pièce 6 000 000 octets (mail 8,2 Mo) : mail livré, pièce `too_large`, avertissement | idem + mail accepté par Postfix |
| 4.3 bis | ☁️🖥️ | troncature | `max_body_size=200000`, mail ~450 Ko : `version tronquée … (essai 1/3)`, `truncated:true`, badge, note de fin | idem (ou obsolète si l'API V2 n'a plus cette limite) |
| 4.4 | 🖥️ | rafale de 10 | `total` +10, `status.php` 0/0 | idem (concurrence `smtpd` × relais séquentiel) |
| 4.5 | 💻 | vrai mail Internet + PJ | `stored`, aucun `UFW BLOCK` | idem |
| 5.1 | 🖥️ | relais arrêté | erreurs webhook attendues ; au redémarrage 3 mails livrés ; Statut « Déconnecté » après 2 min puis coupure listée | relais arrêté → `mailq` montre 3 mails `deferred` (connexion refusée) ; au redémarrage + `postqueue -f`, livrés |
| 5.2 | 🖥️ | mauvais jeton | `HTTP 401`, essais 30 s / 1 min…, pas de tag, 1 ligne ping + rappel 10 min ; Statut « Déconnecté » après 90 s ; jeton rétabli → livraison immédiate | idem (spool) |
| 5.3 | 🖥️ | renvoi idempotent | retrait du tag (`PUT /api/v1/tags`), renvoi < 30 s, doublon (`uq_mailpit_id`), `total` inchangé ; contrôle `tag:relayed` = `total` API | commande « renvoyer <ID> » du relais ; contrôle « relayés » = `total` |
| 5.4 | 🖥️ | redémarrage serveur | services actifs sans action, mail `Apres reboot` livré | idem |
| 6 | 🖥️☁️ | remise en ordre | 0/0, `unset JETON MPAUTH`, sort de `RELAY_QUERY`, purge des tests par `created_at` UTC, `debug=false`, `force_https=true`, relecture `api.log` (`[auth]`, `[ip-filter]`, `[https]`, `[maintenance]`) | idem |

Nouvelles étapes V2 indispensables (sans équivalent V1) :

- **Anti open relay** depuis l'extérieur et depuis `127.0.0.1` (5xx, rien dans `mailq`).
- **Anti backscatter** : expéditeur externe falsifié + panne simulée du relais/refus définitif → aucune tentative de livraison sortante dans le journal, aucun `status=bounced` vers Internet.
- **Taille** : mail avec pièce de 8 Mo accepté ; mail > `message_size_limit` refusé **à la session** (`552`).
- **Domaines** : sous-domaine joker accepté, domaine externe d'organisation accepté, domaine inconnu refusé ; ajout d'un domaine sans redémarrage (`postfix reload`).
- **Multi-destinataires et Bcc** : un mail à `To:` A + `RCPT` B (Bcc) → **un** mail dans l'API, B dans `bcc`, visible par un jeton couvrant B.
- **`soft_bounce`** : pendant la bascule, un domaine non listé reçoit un 4xx (pas un 5xx).
- **Expiration de file** (sur environnement de test avec `maximal_queue_lifetime` court) : aucun rebond sortant.
- **Disque plein** (`queue_minfree`) : `452` temporaire, aucun mail perdu.
- **Renouvellement TLS** : `certbot renew --force-renewal` sur test → `postfix reload` → nouveau certificat présenté sans coupure.

### T-3. Journal des tests du 2026-11-09 (leçons à garder)

- Construction d'image en échec (`DNS: transient error`) : ufw `deny (routed)` bloquait toute sortie des conteneurs → règles `route allow from …`, sous-réseau fixe.
- `Resolving timed out` : DNS interne `aardvark-dns` (`10.89.25.1:53`) filtré comme **entrant** → règles `allow … port 53`.
- Après passage sur le réseau `mailpit`, la règle SMTP routée doit viser `10.89.25.0/24` (sinon plus rien d'Internet, alors que `swaks` local passe) ; ancienne règle supprimée.
- Commandes protégées par `${TO:?…}` : `$TO` vide faisait attendre `swaks` indéfiniment ; `>/dev/null` masquait un refus `550`.
- IPv6 temporaire → seule l'IPv4 dans `allowed_ips`, `curl -4` partout.
- `api.log` rempli par les robots (`/wp-login.php`, `/xmlrpc.php`) refusés par le filtre IP → vider de temps en temps (rotation 10 Mo).
- Ces pièges sont **propres à Podman + ufw** : la V2 native les supprime, mais la recette doit garder les contrôles « depuis l'extérieur » (un test local qui passe ne prouve rien).

### T-4. CI (`.github/workflows/tests.yml`)

- Workflow `Tests`, déclenché sur **tout `push` et toute `pull_request`**, `permissions: contents: read`.
- Job **`api`** — « API (PHP 8.5, MySQL 8.4) » : `ubuntu-latest`, service `mysql:8.4` (`MYSQL_ROOT_PASSWORD=root`, base `mailpit_test`, utilisateur/mot de passe `mailpit`, port 3306, santé `mysqladmin ping -h 127.0.0.1 -uroot -proot --silent`, intervalle 5 s, délai 5 s, 30 essais), variables `TEST_DB_HOST=127.0.0.1`, `TEST_DB_PORT=3306`, `TEST_DB_NAME=mailpit_test`, `TEST_DB_USER/PASSWORD=mailpit` ; `actions/checkout@v4`, `shivammathur/setup-php@v2` (PHP `8.5`, extensions `pdo_mysql, mbstring`, `coverage: none`, `composer:v2`), cache Composer `actions/cache@v4` (clé `composer-api-<hash composer.lock>`) ; `composer install --no-interaction --no-progress --prefer-dist` ; `vendor/bin/phpunit --fail-on-skipped` (un test sauté = échec). Suites `unit`, `integration`, `http` ; ~379 méthodes de test dans 47 fichiers.
- Job **`relay`** — « Relais (PHP 8.5) » : mêmes actions, extensions `curl, pcntl, posix`, `phpunit --fail-on-skipped` ; 56 méthodes de test (Worker, Heartbeat, Receiver, Config, Http, MessageTruncator, processus complet) contre un **faux Mailpit** (`tests/Fixtures/mailpit-router.php`, reproduit `search` avec filtres `tag:`/`!tag:`, `message` qui marque lu, `headers`, `part`, `PUT tags`, `PUT messages`, Basic auth, mails `_gone` et `_arrives_after`) et une fausse API.
- Job **`sdk`** — « SDK (Node.js 22 / 24) » : matrice `node: ['22','24']`, `actions/setup-node@v4` (cache npm, `sdk/package-lock.json`), `npm ci`, `npm run typecheck`, `npm test` (Vitest, ~90 tests), `npm run build`, `npm pack --dry-run`.
- **Ce que la CI ne couvre pas** : Mailpit réel, SMTP, TLS, Podman/Quadlet (l'image du relais n'est **pas** construite en CI), ufw, DNS, PHP 8.4 (minimum annoncé par la doc), publication npm (manuelle, `prepublishOnly`), lint/analyse statique.
- **Tests du relais qui spécifient la file d'attente** (à porter en ExUnit contre le spool V2) : `testDeliversTheFullMessageThenTagsIt`, `testPermanentRefusalTagsTheMessageAsFailed`, `testPermanentPartRefusalTagsTheMessageAsFailed`, `testTransientErrorIsRetriedLaterWithoutTag`, `testUnauthorizedIsTransient`, `testChecksumMismatchFromMailpitIsTransient`, `testTooLargePartsAreNotSent`, `testTooLargeMessageIsSentTruncated`, `testTooLargeMessageWithoutAnnouncedLimitIsHalved`, `testMessageStillTooLargeAfterThreeTruncatedAttemptsIsRefused`, `testBatchesAreProcessedOldestFirst`, `testBacklogIsProcessedOldestFirstAcrossBatches`, `testDeferredOldestBatchDoesNotBlockNewerMessages`, `testMessageArrivingDuringAPassTriggersAnotherPass`, `testMessageDeletedFromMailpitIsSkipped`, `testMailpitUnreachable`, `testWrongMailpitCredentials` (ces deux derniers deviennent « spool illisible »), `testMessageAlreadyReadStaysRead` et `testKeepUnreadCanBeDisabled` (obsolètes), `ReceiverTest::testRoutes`, `testHookWakesTheWorkerWithSigusr1` (obsolètes), `RelayProcessTest::*` (supervision : à transposer en arbre de supervision OTP).
- **V2 proposée** : jobs Elixir (`erlef/setup-beam`, cache `deps`/`_build`, `mix format --check-formatted`, `mix compile --warnings-as-errors`, `mix test`, éventuellement Credo/Dialyzer) pour le relais et Phoenix ; base de test (MySQL 8.4 si conservé, sinon PostgreSQL) ; job SDK conservé tel quel ; **nouveau job d'intégration** : Postfix (paquet Ubuntu en mode « No configuration » + `main.cf` du dépôt, ou conteneur Debian 13) + relais + fausse API, scénarios `swaks` (accepté/refusé/taille/TLS auto-signé/multi-RCPT/rafale/relais arrêté → `deferred` puis livré) ; construction de la release ou de l'image du relais en CI.

---

## Impacts V2 (Postfix / Elixir / Phoenix)

### Où va chaque rôle de Mailpit

| Rôle V1 de Mailpit | V2 | Commentaire |
|---|---|---|
| Écoute SMTP 25, STARTTLS | **Postfix** | plus robuste, journalisé, TLS visible dans `Received` |
| Filtre des destinataires | **Postfix** (`relay_domains`) | + option de liste dynamique depuis Phoenix |
| Anti open relay / pas de rebond | **Postfix** (config explicite) | n'est plus « gratuit » : à tester |
| Taille max | **Postfix** (`message_size_limit`) | à régler au-dessus du défaut |
| File d'attente durable | **Postfix** (court terme) + **spool du relais Elixir** | voir options |
| Rétention 7 j / 4096 | **relais** (spool) + **Phoenix** (base) | plus de double réglage Mailpit/API si le relais lit la config |
| Analyse MIME, ID, Snippet, Bcc, PartID, SHA-256 | **relais Elixir** (ou Phoenix) | gros chantier, cf. inventaire 05 |
| Copie complète post-relais | **relais** (spool 7 j) ou **Phoenix** (brut stocké) | à décider |
| UI / API 8025 | **disparaît** | outils CLI du relais + page Statut + `mailq` |
| Webhook | **disparaît** (Postfix pousse) | webhooks sortants Phoenix = fonctionnalité nouvelle optionnelle |
| Mise à jour auto de l'image | **disparaît** | `apt`/`unattended-upgrades` pour Postfix |

### Options pour la file d'attente (décision structurante)

- **Option A — File Postfix seule, relais synchrone sans état.** Le serveur LMTP/SMTP du relais ne répond `250` qu'après `"complete": true` de l'API ; sinon `4xx` (Postfix garde et réessaie). Pour : relais aussi « sans état » qu'aujourd'hui, pas de disque à gérer. Contre : pas de copie après livraison, pas d'état « refusé » (un refus définitif de l'API devrait devenir `4xx` indéfiniment ou `5xx` → **rebond** ⇒ il faut un stockage « refusés » quand même), pas d'ordre garanti, expiration à `maximal_queue_lifetime` = perte + rebond, compteurs `pending`/`failed` difficiles à lire depuis un conteneur (socket `showq`), délai LMTP long pour les gros mails (⚠️ `lmtp_data_done_timeout` 600 s par défaut), un mail bloqué peut ralentir les autres avec `maxproc 1`.
- **Option B — Spool durable du relais (recommandée).** Le relais accepte (`250`) dès que le brut est **écrit et synchronisé sur disque** (`.eml` + métadonnées : ID, `Created`, enveloppe, état, essais, dernière erreur), puis livre en tâche de fond. Postfix ne garde des mails que si le relais est arrêté. Pour : reprend **tous** les comportements V1 (états `pending/relayed/failed`, plus anciens d'abord, renvoi, `retry-failed`, copie 7 jours, compteurs du ping, idempotence par ID stable), aucun 5xx après acceptation. Contre : code et disque à gérer (rétention 7 j / 4096, sauvegarde, `fsync`), c'est le relais qui doit être fiable.
- **Option C — Maildir via `virtual(8)`.** Postfix écrit dans un Maildir (atomique `tmp/` → `new/`), le relais surveille (`inotify`) et déplace en `cur/` (livré) ou `failed/`. Pour : aucune implémentation de protocole SMTP/LMTP côté Elixir. Contre : **un fichier par destinataire** (pas de regroupement To/Cc/Bcc), enveloppe seulement via `Delivered-To`/`X-Original-To`, sémantique `Bcc` différente.
- **Variante D — Postfix → Phoenix directement** (si l'API est sur la même machine) : le « relais » devient un module de l'application Phoenix (serveur LMTP Ranch ou `gen_smtp`), plus de jeton ni de filtre IP entre eux, plus de troncature réseau. Contredit le plan « relais séparé » : à discuter.

### Ce qui change

- **Protocole d'arrivée vers le relais** : HTTP pull (recherche + lecture Mailpit) → **push** LMTP/SMTP local par Postfix. Le relais Elixir doit implémenter un serveur LMTP ou SMTP (⚠️ support LMTP de `gen_smtp` à vérifier ; LMTP est simple à implémenter sur Ranch : `LHLO`, `MAIL`, `RCPT`, `DATA`, une réponse par destinataire), annoncer `8BITMIME`, `SMTPUTF8`, `PIPELINING`, éventuellement `XFORWARD`.
- **Modèle de données à la source** : plus de JSON Mailpit ; le relais construit lui-même le JSON (ou un nouveau contrat) à partir du brut. Tous les champs de C-DATA sont à spécifier et tester sur un **corpus de mails réels** (Gmail, Outlook, apps transactionnelles, encodages exotiques, `winmail.dat`, multipart imbriqués).
- **Pare-feu** : plus de `FORWARD` pour le SMTP ; `ufw allow 25/tcp`.
- **TLS** : `reload` au lieu de `restart`, plus de copie obligatoire.
- **Journalisation** : beaucoup plus verbeuse (chaque connexion), à filtrer ; plus de `MP_VERBOSE`.
- **Hébergement de l'API** : OVH Perso (PHP mutualisé) ne peut **très probablement pas** exécuter une application BEAM ⚠️ → Phoenix sur la même machine (box) ou un VPS : change `allowed_ips`, l'exposition sur Internet (443 via la box ?), les sauvegardes de base, le DNS (`api.…`), le TLS (Certbot DNS-01 réutilisable), la supervision, et tout le bloc ☁️ de la recette.

### Ce qui devient plus simple

- Mises à jour de sécurité du MTA par `apt` (plus d'image `latest` ni d'`auto-update`).
- Plus de Quadlet, de réseau Podman, d'`aardvark-dns`, de règles ufw routées, d'annexe Debian 12 (si tout est natif).
- Plus de webhook ni de piège `MP_WEBHOOK_LIMIT` ; latence de réception directement liée à la livraison Postfix.
- Nouvel essai, backoff, file disque, `queue_minfree`, rejet de taille en session : natifs et éprouvés.
- Vérification STARTTLS par l'en-tête `Received` et le journal.
- Ajout de domaines sans coupure (`postfix reload`) ou dynamique (`socketmap`).
- Nettoyage de l'API par une tâche interne Phoenix plutôt que déclenché par le relais.

### Ce qui devient difficile

- **Parseur MIME** fidèle à Mailpit (IDs de pièces, inline vs attachment, jeux de caractères, `Snippet`, casse des en-têtes, `Bcc`).
- **Garanties « aucun mail perdu »** désormais portées par le relais (écriture durable avant `250`, idempotence, reprise) au lieu de Mailpit.
- **Configuration Postfix sûre** : open relay, backscatter, `soft_bounce`, expiration de file, notifications postmaster, `8BITMIME`/`SMTPUTF8`, regroupement des destinataires.
- **Outils d'exploitation** à recréer (statut, refusés, renvoi, consultation d'un mail côté serveur) sans l'UI Mailpit.
- **Bascule sans coupure** : un seul process peut écouter sur 25 ; données en cours dans Mailpit (`status.php` doit être à 0/0) ; garder les IDs existants (les nouveaux IDs ne doivent pas entrer en collision avec les IDs Mailpit déjà en base, ex. préfixe ou longueur différente ⚠️).
- **Recette** : tous les tests ☁️ et 🖥️ à réécrire, plus les tests de sécurité SMTP nouveaux.

### Plan de bascule suggéré

1. **Préparer** : figer un corpus de mails réels (exporter des `.eml` depuis Mailpit avant sa disparition : `GET /api/v1/message/{ID}/raw` ⚠️ route Mailpit à vérifier) pour les tests du parseur ; relever la casse des en-têtes et les `Snippet` en base.
2. **Postfix devant Mailpit** : déplacer Mailpit sur `PublishPort=127.0.0.1:1025:1025`, installer Postfix sur 25 avec `relay_transport = smtp:[127.0.0.1]:1025` (enveloppe conservée → `Bcc` identique), `soft_bounce = yes`, `relay_domains` ⊆ `MP_SMTP_ALLOWED_RECIPIENTS` (sinon Mailpit refuse après acceptation → rebond). Remplacer la règle ufw routée par `ufw allow 25/tcp`. Dérouler les phases 0, 4 et 5 de la recette. Avantage : Postfix (TLS, taille, anti-relais) est validé en production sans toucher au relais.
3. **Relais Elixir en parallèle** : tester sur un 2ᵉ domaine/sous-domaine (`transport_maps` par domaine) vers le relais Elixir, avec une API de préproduction.
4. **Basculer le transport** du domaine principal vers le relais Elixir quand `status.php` V1 est à 0/0 ; garder Mailpit en lecture seule 7 jours (consultation, renvoi éventuel).
5. **Retirer** `soft_bounce`, Mailpit, `mailpit-relay`, le réseau Podman et les règles ufw associées ; mettre à jour sauvegardes, maintenance et docs.

---

## Risques et questions ouvertes

### Risques (du plus grave au moins grave)

1. **Open relay ou backscatter** par configuration Postfix incomplète (par défaut Postfix sait relayer, `permit_mynetworks`, rebonds). Mailpit en était protégé par construction. → config verrouillée + tests externes obligatoires.
2. **Perte de mails** si le relais Elixir répond `250` avant écriture durable, ou si un 5xx du relais/une expiration de file déclenche un rebond. → option B, `fsync`, jamais de 5xx après acceptation.
3. **Refus des gros mails** avec `message_size_limit` par défaut (10 240 000 octets) : un mail avec une pièce de 8 Mo (limite API) serait refusé, régression silencieuse côté expéditeur.
4. **Hébergement de Phoenix** : impossibilité probable sur OVH Perso ⚠️ ; auto-héberger derrière la box expose 443 et rend l'API dépendante de la connexion domestique (aujourd'hui l'API reste consultable si la box tombe).
5. **Écarts du parseur MIME** (PartID, inline/attachment, encodages, `Snippet`, casse des en-têtes, `Bcc`) → régressions pour le SDK et les jetons de liste. → corpus de non-régression issu de Mailpit.
6. **Doublons ou pertes de destinataires** si Postfix découpe un message multi-destinataires en plusieurs livraisons (recipient limit) ou si l'ID n'est pas stable entre essais.
7. **Délai `postscreen`** (pré-salutation ~6 s) ou DNSBL qui refusent/retardent des mails de test légitimes ; Mailpit n'avait aucun filtre.
8. **Conversion MIME / UTF-8** par Postfix si le serveur du relais n'annonce pas `8BITMIME`/`SMTPUTF8` (contenu modifié ou rebond).
9. **Fin de la copie Mailpit** : plus de renvoi d'un mail complet après hausse de `max_body_size`, plus de consultation des mails pas encore relayés, sauf si le spool la reprend.
10. **Bascule** : collision d'IDs entre anciens (Mailpit) et nouveaux mails ; mails restés dans Mailpit au moment du changement ; coupure du port 25 (les expéditeurs réessaient, sans perte, mais la latence des tests développeurs en pâtit).
11. **Dérive des réglages dupliqués** (rétention 7 j / 4096 aujourd'hui en double Mailpit/API ; domaines en double Dashboard/regex) si la V2 ne les centralise pas.
12. **Versions Debian/Postfix/Elixir** : valeurs par défaut différentes selon `compatibility_level` ; paquets Elixir/OTP Debian anciens.

### Incohérences ou manques relevés dans la documentation V1

- **Durée d'inactivité** : la Partie 8 (étape 3.6) dit que la page Statut revient à la connexion après **2 heures** ; `config.example.php` (`session_lifetime = 12 h`), le README de l'API et le commit `a2f865a` disent **12 heures**.
- **Partie 5** : la vérification `ufw status | grep 1025` attend `10.88.0.0/16 1025/tcp ALLOW FWD`, règle **supprimée** après la Partie 7 (remplacée par `10.89.25.0/24`).
- **Annexe Debian 12 de la Partie 7** : `podman network create mailpit` **sans** `--subnet 10.89.25.0/24`, alors que toutes les règles ufw visent ce sous-réseau.
- **Sauvegarde (Partie 5)** : le `tar` n'inclut ni `mailpit.network` ni `mailpit-relay.container`.
- **`MP_LABEL`** : la Partie 6 et le commentaire de `schema.sql` (`mailpit_label` « option MP_LABEL ») laissent croire qu'il atteint l'API ; avec le relais, c'est `RELAY_LABEL` qui alimente `Mailpit-Label` (le relais ignore le contenu du webhook).
- **IPv6** : `config.example.php` affirme que « Mailpit l'utilisera en priorité pour joindre api.amnesic.dev », alors que la recette montre que le relais sort en IPv4 seulement (réseau Podman sans IPv6).
- **PHP 8.4 minimum** annoncé (Partie 8 1.2, README), mais la CI ne teste que PHP 8.5.
- **Accès SSH** au serveur derrière la box (redirection, durcissement) jamais documenté alors que tunnel et recette en dépendent.
- Partie 8, étape 3.1 : « deux précautions » annoncées, trois listées (mineur).

### Questions ouvertes

1. Où tourne Phoenix (box, VPS OVH, autre) ? L'API et le relais restent-ils séparés par Internet (jeton + `allowed_ips` + HTTPS) ou cohabitent-ils (variante D) ?
2. Quelle option de file d'attente (A, B, C) ? Le relais doit-il garder une **copie brute 7 jours** après livraison (renvoi, consultation) ?
3. L'API V2 stocke-t-elle le **brut RFC 5322** (ce qui rendrait la troncature et une partie du parseur inutiles côté relais) ?
4. Liste des domaines : statique (fichier), générée depuis Phoenix, ou dynamique (`socketmap`/SQL) ? Garde-t-on l'acceptation de **tout** sous-domaine (comportement V1 « non attribués ») ou seulement des domaines connus ?
5. Code de rejet hors domaine : 550 (identique à la recette V1) ou 554 (défaut Postfix) ?
6. `message_size_limit` et nombre max de destinataires : quelles valeurs ? Faut-il annoncer la limite aux utilisateurs (Documentation du Dashboard) ?
7. `postscreen` : oui (pré-salutation seulement) ou non ? DNSBL : non ?
8. Format des nouveaux IDs (longueur/préfixe pour éviter toute collision avec les IDs Mailpit existants) et stabilité entre essais.
9. Faut-il reproduire les tags Mailpit issus de l'en-tête `X-Tags` et le champ `Username` ?
10. Casse des noms d'en-têtes : canonique façon Go (`Message-Id`) pour la compatibilité, ou d'origine ?
11. Garde-t-on une fonction « webhook vers un service tiers » (ex-Partie 6), signée par Phoenix ?
12. Relais Elixir : release native sous systemd ou conteneur Podman ? Socket Unix ou TCP local entre Postfix et le relais ?
13. Debian 12 encore supporté en V2, ou Debian 13 seulement ?
14. Où vont les notifications postmaster et les double-rebonds de Postfix ?
15. Faut-il MTA-STS / TLS-RPT (ou DANE) pour le domaine de réception, ou en rester au TLS opportuniste comme en V1 ?
16. La CI V2 doit-elle inclure un test d'intégration Postfix réel, et sur quelle base (Ubuntu runner vs conteneur Debian 13) ?
