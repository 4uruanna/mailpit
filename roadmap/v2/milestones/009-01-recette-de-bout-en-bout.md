# Étape 9.1 — Recette de bout en bout

> **Jalon** : [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](009-bascule-de-la-reception.md) · **Dépend de** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) (8.1 à 8.9), [7.10](007-10-tests-et-ci.md), [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) clos (R4), [1.7](001-07-strategie-de-bascule-et-communication.md), [4.1](004-01-authentification-du-relais.md), [7.11](007-11-installation-et-mise-en-service.md), [1.5](001-05-corpus-mime-de-reference.md) · **Taille** : L

## Objectif

Avant la bascule, on recette sur la machine la chaîne de production complète : Postfix (port d'essai `2525`, ouvert sur la box) → LMTP → relais Elixir de production (`amnesic-relay`, base `amnesic_relay`, jeton `elixir-prod`) → API Phoenix de production. Mailpit garde le port 25 pendant ce temps. La recette reprend les Parties 3 et 8, adaptées dans son propre journal : les Parties elles-mêmes ne changent pas ici, [9.6](009-06-documentation-de-la-reception.md) leur met des corrections et un encadré, [10.1](010-01-tutoriel-d-installation-v2.md) les réécrit. Elle ajoute les tests de sécurité, les pannes, les cas propres à la V2 et la parité du corpus sur la chaîne réelle. Elle se joue sur l'organisation de test dédiée (R7). Elle livre deux outils réutilisés ensuite : le script de rejeu (R7) et le script de comptage, commencé en [8.8](008-08-supervision-de-la-file.md) ([9.4](009-04-observation-et-vidange.md)). Une recette entièrement verte est une condition du go de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Existant V1

- **[Partie 3](../../../docs/mailpit/03-test.md)** : un vrai mail envoyé depuis Gmail à `nimportequoi@test.mondomaine.fr`, suivi par `journalctl -u mailpit -f`. Elle prévient que `telnet` depuis chez soi ne prouve rien (port 25 sortant bloqué par les box).
- **[Partie 8](../../../docs/mailpit/08-tests-relay-api.md)**, journal de tests à remplir :
  - phase 3 : installation, ligne de démarrage, relais ↔ Mailpit, IP vue par l'API, rien d'exposé, page Statut « Connecté » ;
  - 4.1 : `[relay] INFO  mail <ID> enregistré par l'API (Phase 4.1), 0 pièce(s) envoyée(s), essai 1` en une ou deux secondes ;
  - 4.1 bis : `wait`, `count:1`, `waited_ms` entre 5000 et 8000 ; 4.2 : HTML, `point.png` en ligne (`cid:`) et `note.txt` en pièce jointe ;
  - 4.3 : pièce de 6 000 000 octets, état `too_large` ; 4.3 bis : version tronquée ; 4.4 : rafale de 10, `total` + 10, `status.php` à 0/0 ; 4.5 : vrai mail venu d'Internet ;
  - 5.1 à 5.4 : relais arrêté (3 mails enregistrés au redémarrage), mauvais jeton (`HTTP 401`, « Déconnecté » après 90 s), renvoi par retrait du tag `relayed` (doublon, `total` inchangé), redémarrage ; 6 : remise en ordre.
- **Garde-fous et journal** : les commandes utilisent `"${TO:?TO est vide : export TO=essai@votre-sous-domaine}"`. Le « Journal des tests » a les colonnes `Date | Étape | Constat | Correction`. Leçons de la recette V1 : un test local ne prouve rien, `$TO` vide bloque `swaks`, et un `>/dev/null` a caché un `550`.
- **Serveur à la maison** ([Partie 1](../../../docs/mailpit/01-podman.md#serveur-à-la-maison-derrière-une-box)) : port 25 redirigé par la box, sans hairpin NAT. Les tests externes se font depuis une autre connexion (partage de connexion d'un téléphone).
- **Contrôles TLS** ([Partie 4, étape 5](../../../docs/mailpit/04-tls.md)) : `openssl s_client -starttls smtp … -servername mail.mondomaine.fr` affiche `CN=mail.mondomaine.fr` et `Verify return code: 0 (ok)`.
- **Bcc** (MIME-04) : un destinataire d'enveloppe absent des en-têtes apparaît dans `Bcc`.

## Travail à réaliser

1. **Préalables**, cochés dans le journal :
   - jalon 6 clos (R4) ; exercice sur table de la bascule fait ([1.7](001-07-strategie-de-bascule-et-communication.md)) ;
   - CI de [8.9](008-09-ci-de-la-configuration-postfix.md) verte ; `postconf -d mail_version` identique à celui de la CI ; `postconf -n | sort` identique à `v2/postfix/expected/postconf-n.txt` ;
   - minuteur `amnesic-queue-check.timer` actif ([8.8](008-08-supervision-de-la-file.md)) ; chaîne de préproduction de [8.6](008-06-chaine-de-preproduction.md) en service ;
   - `sudo postqueue -p` sans aucun mail pour le transport `amnesic` : un mail d'essai oublié partirait vers l'API de production dès le démarrage du relais ([8.3](008-03-transport-lmtp-et-file.md), point 6) ;
   - candidate `v2-jalon-9-rcN` étiquetée (R6) ; relais déployé par `deploy-relay --sans-demarrage amnesic-relay <archive de v2-jalon-9-rcN>` ([7.11](007-11-installation-et-mise-en-service.md), point 4), unité laissée arrêtée (`systemctl is-active amnesic-relay` → `inactive`) ; configuration Postfix rendue et installée. Le premier démarrage est celui du point 2.
2. **Mise en service du relais de production** :
   - jeton `elixir-prod` ajouté par la procédure de [4.1](004-01-authentification-du-relais.md) (point 8), et `10.89.31.0/24` ajouté à `API_RELAY_ALLOWED_IPS`, en un seul redémarrage de `amnesic-api`, au créneau de R10. Journal : `[auth] jetons du relais acceptés : php-prod, elixir-prod` ;
   - jeton dans le secret Podman du relais ; `/etc/amnesic/relay.env` avec `RELAY_LABEL=elixir-prod` et `RELAY_API_URL=https://api.mondomaine.fr` ; `AddHost=api.mondomaine.fr:host-gateway` ([7.11](007-11-installation-et-mise-en-service.md)) ;
   - section `[Install]` ajoutée au Quadlet (à vérifier, [7.11](007-11-installation-et-mise-en-service.md)), `sudo systemctl daemon-reload && sudo systemctl start amnesic-relay` ;
   - contrôles : ligne de démarrage sans secret ; `relay_tokens.last_used_at` mis à jour pour `elixir-prod` ; page Statut de production avec `php-prod` et `elixir-prod` « Connecté » ([5.9](005-09-page-statut.md)) ;
   - `sudo systemctl enable --now amnesic-relay-check.timer` : la sonde horaire du relais ([7.8](007-08-refus-archive-et-commandes.md), point 12) commence ici.

   Le relais reste ensuite en service jusqu'à la bascule. Son ping prouve sa tenue ; seuls les mails de recette l'atteignent.
3. **Journal de recette** `v2/postfix/recette.md`, colonnes `Date | Étape | Commande | Attendu | Obtenu | Correction`. La sortie de chaque commande y est collée, sans `>/dev/null`. Variables : `export TO=essai@recette.test.mondomaine.fr` (sous-domaine de l'organisation de test, nom d'exemple), jeton `mpt_` de cette organisation lu sans écho (`read -rsp`). Chaque commande garde le garde-fou `${TO:?…}`.
4. **Volume** : la recette crée une centaine de mails en production. Chaque mail compte dans `API_MAX_MESSAGES` : à la limite, l'API purgerait les plus vieux mails réels (MSG-19). La marge est vérifiée avant de commencer, ainsi que la place disque pour les onze mails de 49 Mo du point 10 (budget de [2.4](002-04-serveur-postgresql.md)). Les mails de recette sont supprimés à la fin (point 13).
5. **Ouverture temporaire** : redirection TCP `2525` de la box ([2.3](002-03-box-dns-et-resolution-locale.md)) et `sudo ufw allow 2525/tcp comment 'recette jalon 9, temporaire'`. Ouverture et fermeture sont notées au journal. Une machine extérieure, sur un partage de connexion, porte `swaks`.
6. **Phase 3 adaptée** :

   | Étape | Geste V2 | Attendu |
   |---|---|---|
   | 3.1–3.2 | `systemctl status amnesic-relay`, puis `journalctl -u amnesic-relay -n 20` | `active (running)` ; ligne de configuration avec les 4 premiers caractères du jeton seulement |
   | 3.3 | `sudo swaks --protocol LMTP --socket /var/spool/postfix/private/amnesic-relay/lmtp --quit-after LHLO` (options à vérifier) | `220 amnesic-relay LMTP` ; capacités de [7.2](007-02-serveur-lmtp.md) ; ni `SIZE`, ni `CHUNKING`, ni `DSN` |
   | 3.4 | `journalctl -u amnesic-api` depuis le démarrage du relais ; journal d'accès nginx `/var/log/nginx/amnesic-api.access.log` (format `amnesic` de [3.9](003-09-release-proxy-tls-et-preproduction.md)) | aucune ligne `[ip-filter]` ; requêtes `POST /v1/health` du relais (ping) venues d'un client de `10.89.31.0/24`, statut 2xx. Une ligne `[ip-filter]` (`403`) donne l'adresse réelle à mettre dans `API_RELAY_ALLOWED_IPS` |
   | 3.5 | `sudo ss -ltnp` ; `sudo ss -lxp \| grep amnesic` | aucun port du relais ; une socket dans `private/amnesic-relay/` ; `master` sur `0.0.0.0:2525`, Mailpit sur `0.0.0.0:25` |
   | 3.6 | page Statut | deux sections « Connecté » : `php-prod` et `elixir-prod` |

7. **Phase 4** avec `swaks --server 127.0.0.1 --port 2525`, puis les mêmes envois depuis la machine extérieure (`--server mail.mondomaine.fr --port 2525`) :
   - **4.1** : journal de Postfix `postfix/amnesic/lmtp … status=sent (250 2.0.0 <ID> mis en file)` (forme à vérifier) ; même ligne `enregistré par l'API` que la V1 ; `"complete":true` ; ID conforme à `^[a-z2-7]{26}$` ; latence notée (V1 : 1 à 2 s) ;
   - **4.1 bis** : `count:1`, `waited_ms` cohérent avec l'heure d'envoi ; l'origine de `since` est la remise au relais ([D10](001-01-decisions-architecture.md)) ;
   - **4.2** : `point.png` en ligne et `note.txt` en pièce jointe, toutes deux `stored` ; `ContentID` sans chevrons ; image affichée dans le Dashboard ;
   - **4.3** : `too_large` et même avertissement, avec `API_MAX_ATTACHMENT_SIZE` de production ([1.5](001-05-corpus-mime-de-reference.md)) ;
   - **4.4** : 10 mails dans la même seconde : `total` + 10, 10 ID distincts, `created_at` strictement croissants dans l'ordre des lignes `status=sent`, `amnesic-relay status` à 0 en attente et 0 refusé.

   4.3 bis change la configuration de l'API : elle reste jouée en préproduction ([7.10](007-10-tests-et-ci.md) l'automatise). 4.5 et le vrai mail Gmail ne peuvent pas viser le port d'essai, car le MX mène au port 25 : ils sont joués au J0 de [9.3](009-03-bascule-de-production.md).
8. **Phase 5**, sur le relais de production, qui ne porte encore que des mails de recette :
   - **5.1** : `systemctl stop amnesic-relay`, 3 mails. `swaks` reçoit `250` de Postfix ; journal `status=deferred` (socket absente) ; `pending` à 3 pour `amnesic` dans `/run/amnesic/postfix-queue.json`. Au redémarrage, les 3 mails sont dans l'API en moins de 30 s (`flush-when-ready`) ; « Déconnecté » s'affiche si l'arrêt dépasse 90 s ;
   - **5.2** : un caractère du jeton changé dans le secret, redémarrage, un mail. Postfix livre (`status=sent`) ; le relais écrit `mail <ID> : échec de l'essai 1 (… HTTP 401 …), nouvel essai dans 30 s` ([7.6](007-06-worker-et-client-api.md)), puis l'essai 2 à 30 s et l'essai 3 à 1 min ; le ping n'écrit qu'une ligne ; « Déconnecté » après 90 s ; `status` : 1 en attente. Jeton corrigé : mail livré ;
   - **5.3** : `amnesic-relay resend <ID>` d'un mail livré : `duplicate`, `total` inchangé. Contrôle global : mails `relayed` du relais depuis T = mails `relay_label = 'elixir-prod'` de l'API depuis T ;
   - **5.4** : la machine n'est pas redémarrée, car elle porte la production. Le redémarrage est joué sur la VM de [9.2](009-02-procedure-de-retour-arriere.md) ; ici, on vérifie seulement que le Quadlet porte sa section `[Install]` (`systemctl is-enabled amnesic-relay` répond `generated` pour une unité de Quadlet, à vérifier).
9. **Tests de sécurité**. Les pannes longues visent la chaîne de préproduction. PostgreSQL n'est jamais arrêté sur la machine : cet essai reste sur le banc (S18, S19 de [8.9](008-09-ci-de-la-configuration-postfix.md)).

   | N° | Geste | Attendu |
   |---|---|---|
   | SEC-1 | depuis l'extérieur : `--to essai@example.org`, puis `--from essai@test.mondomaine.fr --to essai@example.org` | `550 5.7.1 <essai@example.org>: Relay access denied` au `RCPT TO`, `NOQUEUE: reject` au journal |
   | SEC-2 | même chose depuis `127.0.0.1` | même refus |
   | SEC-3 | relais de préproduction arrêté 20 min ; mail vers `essai@preprod.test.mondomaine.fr`, expéditeur usurpé `victime@example.net` | `status=deferred` ; WARN de [8.8](008-08-supervision-de-la-file.md) à 15 min ; après relance, mail livré ; aucun `status=bounced` ni `status=expired` hors `relay=none` |
   | SEC-4 | mail de 60 Mo | `552 5.3.4` pendant la session, rien en file |
   | SEC-5 | `queue_minfree` au-dessus de l'espace libre, `postfix reload` | `452 4.3.1` au `MAIL FROM` ; valeur rétablie |
   | SEC-6 | `maximal_queue_lifetime = 5m` et `bounce_queue_lifetime = 5m`, relais de préproduction arrêté | `status=expired` au journal ; aucune connexion sortante pendant et après l'expiration ; sort du mail consigné ; valeurs rétablies |
   | SEC-7 | `sudo certbot renew --cert-name mail.mondomaine.fr --force-renewal` | crochet de [8.4](008-04-tls-et-certbot.md) : copie vers `/etc/mailpit/certs`, redémarrage de Mailpit, `postfix reload` ; nouveau numéro de série vu sur `2525` et sur 25 ; un `swaks --tls` lancé pendant le rechargement réussit |
   | SEC-8 | cas « en-tête `Bcc`, sans `Message-ID` » du corpus, par `bench/inject` (jamais `swaks --data`), depuis l'extérieur puis depuis `127.0.0.1` | deux mails dans l'API, JSON identiques hors `ID`, `Created` et `Received` ; aucun `Message-ID` ajouté |
   | SEC-9 | 60 destinataires, dont 10 en Bcc | un seul mail dans l'API |
   | SEC-10 | `x.recette.test.mondomaine.fr` déclaré dans le Dashboard, envoi, puis domaine retiré, envoi (EC-21, EC-22) | accepté dès la connexion suivante, sans rechargement ; puis `550`. Joué avant SEC-12, ou une fois `retry_interval` écoulé |
   | SEC-11 | `EHLO` et `VRFY` depuis l'extérieur | bannière et capacités de [8.5](008-05-limites-et-protections.md) : `STARTTLS`, pas de `DSN`, `VRFY` refusé |
   | SEC-12 | `REVOKE SELECT ON postfix_accepted_domains FROM postfix` ; `x.recette.test.mondomaine.fr` déclaré de nouveau (hors de la table `regexp:`), envoi ; puis `GRANT` | `451 4.3.0` au `RCPT TO`, jamais `5xx` ; après le `GRANT`, une fois `retry_interval` écoulé ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), point 4), accepté |
   | SEC-13 | `REVOKE CONNECT ON DATABASE amnesic_relay FROM amnesic_relay_app` et fin de ses sessions par `pg_terminate_backend` (à vérifier) ; un mail ; puis `GRANT` | `451 4.3.0 base du relais indisponible` ([7.2](007-02-serveur-lmtp.md)), `deferred`, aucun rebond ; livré après le `GRANT` |

   Pendant SEC-3, SEC-6 et SEC-13, `sudo tcpdump -ni any 'tcp[tcpflags] == tcp-syn and dst port 25 and src host IP_LOCALE'` tourne sur la machine, `IP_LOCALE` étant son IP sur le réseau de la maison. Il reste muet (filtre à vérifier).
10. **Cas propres à la V2** :
    - **Enveloppe ≠ en-têtes** : `--to recette-b@recette.test.mondomaine.fr --header "To: recette-a@recette.test.mondomaine.fr"` donne un seul mail, `recette-b@…` dans `bcc` ([D11](001-01-decisions-architecture.md)) ; il est visible avec un jeton `mpt_` dont le motif ne couvre que `recette-b*` ([4.6](004-06-jetons-et-portee.md)) ;
    - **File du relais pleine** : `RELAY_QUEUE_MAX_BYTES=1` (sous la taille du mail d'essai), relais redémarré : `452 4.3.1 file du relais pleine` en réponse à la fin du `DATA` dans le journal de Postfix (au `RCPT` seulement si la file contient déjà des mails, [7.3](007-03-file-d-attente-postgresql.md)), mail `deferred`, aucun rebond, `postfix_pending` à 1 dans le ping ; réglage rétabli : livré en moins de 30 s ;
    - **Arrêt brutal** : `podman kill --signal KILL amnesic-relay` pendant une rafale de 10 mails ; après le redémarrage, chaque mail est une seule fois dans l'API ;
    - **Gros mail et concurrence LMTP** : 49 Mo accepté, écrit en base, enregistré, pièces `too_large`. Puis une rafale de 10 mails de 49 Mo sur `127.0.0.1:2525` : pic mémoire de `amnesic-relay` (`podman stats`) et nombre de sessions LMTP simultanées (journal du relais, à vérifier) notés. `amnesic_destination_concurrency_limit = 4` et `amnesic_preprod_destination_concurrency_limit = 2` ([8.3](008-03-transport-lmtp-et-file.md)) sont confirmés, ou corrigés dans `v2/postfix/main.cf` par une nouvelle candidate (R6) ; valeur et mesure notées au README de `v2/postfix` ;
    - **Coût de la supervision** : relais de préproduction arrêté, environ 5000 petits mails vers `preprod.test.mondomaine.fr`. Durée d'un passage d'`amnesic-queue-check` (`postqueue -j`, [8.8](008-08-supervision-de-la-file.md)) notée au même README ; période d'une minute confirmée ou allongée. Relais relancé, file vidée ;
    - **Deux envois identiques** : le même `.eml` deux fois par `bench/inject` donne deux mails, car le `Received` de Postfix diffère ([D9](001-01-decisions-architecture.md)) ;
    - **Perte de la base du relais**, en préproduction seulement : elle n'est jamais sauvegardée ([D26](001-01-decisions-architecture.md)). Base `amnesic_relay_preprod` supprimée puis recréée par les migrations, relais relancé. Les mails gardés par Postfix arrivent ; ceux qui étaient dans la file sont perdus, comptés et notés ; `show` d'un ancien ID répond « inconnu » ; le premier `Created` est plus grand que le dernier de l'API ([D10](001-01-decisions-architecture.md), à vérifier). Durée notée pour le README de [9.6](009-06-documentation-de-la-reception.md).
11. **Parité du corpus sur la chaîne réelle** : `bench/inject` ([1.5](001-05-corpus-mime-de-reference.md)) envoie chaque cas sur le port `2525`, adresses réécrites vers `recette.test.mondomaine.fr` (option `--domain-map` de 1.5 : seule l'enveloppe change). Les adresses ajoutées à `Bcc` par cette réécriture sont ramenées au domaine du cas avant la comparaison, comme l'écrit 1.5. Lecture dans l'API avec le jeton de l'organisation de test, puis `tools/normalize` et `tools/compare-paths` contre `expected/postfix/normalized.json`, avec l'option EC-20 du contrôle croisé ([8.7](008-07-corpus-a-travers-postfix.md), point 7) et l'option EC-12 « autre Postfix » ([8.7](008-07-corpus-a-travers-postfix.md), point 6) : le `Received` ajouté par le Postfix de la machine diffère de celui du banc, et `Size` ne peut différer que de l'écart de longueur des deux `Received` noté au manifeste. Le rapport `v2/contract/corpus/rapport-jalon-9.md` classe chaque cas : identique, écart expliqué (renvoi au registre de [1.3](001-03-specification-du-contrat-v1.md)) ou inexpliqué. Les écarts de `snippet` et d'en-têtes sont listés à part, pour l'annonce de [1.7](001-07-strategie-de-bascule-et-communication.md). Un écart absent du registre y prend le numéro libre suivant (EC-38 et au-delà).
12. **Outils livrés** :
    - **script de rejeu** `v2/relay/test/recette/run` : 4.1, 4.2, 4.4, 5.3 et le cas Bcc, sortie OK/KO ; serveur, port, `TO` et URL en paramètres, jeton lu dans l'environnement. Rejoué après le J0 de [9.3](009-03-bascule-de-production.md), après [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md), après chaque déploiement de [10.4](010-04-retrait-du-code-v1.md) et après toute mise à jour du relais (R7) ;
    - **script de comptage** `v2/postfix/supervision/comptage` de [8.8](008-08-supervision-de-la-file.md) (point 7), complété ici : après le compte des `status=sent`, des rebonds, des expirations et des livraisons hors des transports internes, il relève dans le même journal les ID des lignes `status=sent (250 2.0.0 <ID> mis en file)` du transport `amnesic` ; pour chaque ID de plus de 15 minutes, il vérifie l'état `relayed` (`amnesic-relay show <ID>`) et la présence du mail dans l'API. Il liste les absents, hors suppression (`DELETE` du journal d'accès nginx) ou rétention. Joué à la fin de la recette, puis chaque jour en [9.4](009-04-observation-et-vidange.md).
13. **Remise en état** : réglages temporaires (SEC-5, SEC-6) remis par un nouveau rendu de `v2/postfix/render`, jamais par `postconf -e` ; `postconf -n` comparé de nouveau ; `RELAY_QUEUE_MAX_BYTES` et droits rétablis ; redirection de la box et règle ufw du `2525` retirées ; domaine `x.recette…` retiré ; mails de recette supprimés par `DELETE /v1/messages/{id}` avec le jeton de l'organisation de test ; `postqueue -p` vide ; `amnesic-relay status` à 0/0.
14. **Dossier de go/no-go** ([1.7](001-07-strategie-de-bascule-et-communication.md)) : journal de recette, `rapport-jalon-9.md`, lien vers la CI verte, `mail_version`, durée du retour arrière de 9.2, sortie du script de comptage depuis le début (au moins un `status=sent`, aucun rebond, aucune expiration hors SEC-6, aucun absent), `bin/status.php` à 0/0, étiquette candidate.

## Comportements à préserver

| V1 (Partie 8) | V2 | Écart |
|---|---|---|
| 4.1 : enregistré en 1 à 2 s | même ligne de journal ; latence mesurée | — |
| ID Mailpit de 22 caractères | 26 caractères en base32 minuscule | EC-09 |
| 4.4 : `status.php` à 0/0 | `amnesic-relay status` à 0/0 ; `created_at` strictement croissants | — |
| 5.1 : Mailpit garde, envoi au redémarrage | Postfix garde (`deferred`), vidage au démarrage | EC-23 (`pending` compte la file de Postfix) |
| 5.2 : le mail reste dans Mailpit sans tag | le mail reste dans la file du relais ; file de Postfix vide | — |
| 5.3 : retrait du tag `relayed`, doublon | `resend <ID>`, doublon | commande différente ([9.6](009-06-documentation-de-la-reception.md)) |
| Hors domaine : `550` de Mailpit | `550 5.7.1 … Relay access denied` au `RCPT TO` | EC-16 |
| Un `Received` de Mailpit | un `Received` de Postfix, `size` différent | EC-12, EC-20 |

## Tests

- **Portés** : Partie 3 (port d'essai, depuis l'extérieur) ; Partie 8, phases 3, 4.1 à 4.4, 5.1 à 5.3 et 6. 4.3 bis en préproduction, 5.4 sur la VM de 9.2, 4.5 et le mail Gmail au J0 de 9.3.
- **Nouveaux** : SEC-1 à SEC-13, cas du point 10, parité du point 11. Les deux scripts sont testés une fois contre une API de préproduction arrêtée : ils doivent répondre KO.
- **Où** : la machine (port d'essai, chaîne de préproduction) et une machine extérieure. Les mêmes scénarios tournent déjà en CI ([8.9](008-09-ci-de-la-configuration-postfix.md), [7.10](007-10-tests-et-ci.md)) : la recette prouve que la machine se comporte comme le banc.

## Critères d'acceptation

- [ ] Chaque ligne du journal de recette est verte, avec sa sortie collée ; un KO est corrigé puis rejoué.
- [ ] `status=bounced` ou `status=expired` depuis le début de la recette, hors lignes `relay=none` expliquées et hors l'expiration voulue de SEC-6 : 0, d'après le script de comptage, avec au moins un `status=sent`. `tcpdump` muet pendant SEC-3, SEC-6 et SEC-13.
- [ ] `rapport-jalon-9.md` sans écart inexpliqué ; écarts expliqués présents au registre.
- [ ] Script de comptage : aucun mail accepté par Postfix absent de l'API.
- [ ] `postconf -n` identique à l'attendu après remise en état ; `2525` fermé sur la box et dans ufw (`sudo ufw status numbered`).
- [ ] Relais de production en service, `elixir-prod` « Connecté », `amnesic-relay status` à 0/0.
- [ ] Concurrence LMTP de [8.3](008-03-transport-lmtp-et-file.md) confirmée ou corrigée d'après la rafale et le gros mail ; coût de `postqueue -j` mesuré et noté.
- [ ] Mails de recette supprimés ; perte de la base de préproduction mesurée et notée.
- [ ] Dossier de go/no-go complet, décision de l'exploitant écrite (R2).

## Points d'attention

> ⚠️ Comme en V1, ne jamais rediriger la sortie de `swaks` : un refus doit se voir. Toujours `${TO:?…}`.

- **Limites de Let's Encrypt** sur les renouvellements forcés d'un même certificat (nombre par semaine à vérifier) : SEC-7 une seule fois, `certbot renew --dry-run` pour le reste. Le `--dry-run` ne lance pas les crochets de déploiement par défaut (à vérifier).
- **Mailpit de production** : seul SEC-7 le redémarre, quelques secondes. Les expéditeurs réessaient.
- **Relais en service avant le J0** : tout mail accepté sur le port `2525` part vers l'API de production. Le port reste fermé hors recette ; les essais de préproduction gardent `preprod.test.mondomaine.fr`.
- **Sous-domaine de préproduction** : ses mails n'apparaissent jamais dans l'API de production. On le vérifie à chaque test qui l'utilise.
- **Jeton `contrat`** : pas ici. La suite ne tourne contre la production qu'au J0 de [9.3](009-03-bascule-de-production.md) (R7).
- **Box sans hairpin NAT** : un test « extérieur » lancé depuis le réseau de la maison ne prouve rien.
