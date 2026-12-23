# Étape 10.1 — Tutoriel d'installation V2

> **Jalon** : [Jalon 10 — Documentation, retrait de la V1 et clôture](010-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) (plus de Mailpit en production), [9.6](009-06-documentation-de-la-reception.md) (README du relais et de Postfix, Parties V1 corrigées au minimum ou marquées remplacées), [6.6](006-06-documentation-de-l-api-phoenix.md) (README de l'API) ; contenu repris du README de `v2/server` ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md) à [2.7](002-07-supervision-et-coupures.md)), de [3.9](003-09-release-proxy-tls-et-preproduction.md), [3.10](003-10-deploiement-et-instance-de-production.md), [7.11](007-11-installation-et-mise-en-service.md), [8.1](008-01-installation-et-socle-sans-envoi.md) à [8.5](008-05-limites-et-protections.md) et [8.8](008-08-supervision-de-la-file.md) · **Taille** : L

## Objectif

`docs/installation.md` et ses Parties remplacent [`docs/mailpit.md`](../../../docs/mailpit.md) et `docs/mailpit/`. Elles décrivent l'installation et l'exploitation de toute la chaîne V2 sur une seule machine Debian 13, à la maison derrière une box ([D4](001-01-decisions-architecture.md)) : machine et accès SSH, box, zone DNS et résolution locale, certificats, PostgreSQL, API et nginx, Postfix, relais, recette, puis maintenance, sauvegardes hors de la maison, supervision et coupures. Le tutoriel guide et renvoie aux README de référence (`server/`, `api/`, `postfix/`, `relay/`) pour le détail, sans le recopier. La preuve : la chaîne est installée sur une machine Debian 13 neuve en suivant seulement le tutoriel, à froid ([R12](001-07-strategie-de-bascule-et-communication.md)), et la recette passe.

## Existant V1

- **Sommaire** [`docs/mailpit.md`](../../../docs/mailpit.md) : schéma « port 25 → Podman → Mailpit », 8 Parties, ordre de lecture, table « Remplacez partout » (`mondomaine.fr`, `test.mondomaine.fr`, `mail.mondomaine.fr`, `IP_DU_SERVEUR`, `admin:MotDePasseSolide` pour `MP_UI_AUTH`, `vous@exemple.fr`), prérequis Debian 13 (Podman 5.4 et Quadlet), sous-domaine conseillé.
- **Parties V1, et ce qu'elles deviennent** :

  | Partie V1 | État avant ce jalon | Sort |
  |---|---|---|
  | [1 — Mailpit avec Podman](../../../docs/mailpit/01-podman.md) (275 lignes) | bandeau « V1 seulement » ([9.6](009-06-documentation-de-la-reception.md)) | Mailpit obsolète ; socle, pare-feu et « Serveur à la maison » (HOME-01) repris en Parties 1 et 2 |
  | [2 — Zone DNS OVH](../../../docs/mailpit/02-ovh-dns-zone.md) | corrections minimales ([6.6](006-06-documentation-de-l-api-phoenix.md), 9.6) | reprise en Partie 2 (DNS-01, DNS-02), plus `api` et la box |
  | [3 — Test de bout en bout](../../../docs/mailpit/03-test.md) | corrections minimales (9.6) | fondue dans les Parties 6 (Postfix) et 8 (recette) |
  | [4 — TLS avec Certbot](../../../docs/mailpit/04-tls.md) | corrections minimales : crochet de [8.4](008-04-tls-et-certbot.md) à l'étape 2, encadré « V1 » à l'étape 4 (9.6) | déplacée par `git mv`, puis réécrite ici en Partie 3, plus le certificat de l'API |
  | [5 — Maintenance](../../../docs/mailpit/05-maintenance.md) | bandeaux (6.6, 9.6) | réécrite en Partie 9 (MAINT-01 à MAINT-04) |
  | [6 — Webhook](../../../docs/mailpit/06-webhook.md) (176 lignes) | bandeau de renvoi (6.6), encadré « la V2 n'utilise plus de webhook » (9.6) | **obsolète** (point 9) |
  | [7 — Relais](../../../docs/mailpit/07-relay.md) | encadré « remplacée », titres et ancres gardés (9.6) | déplacée par `git mv`, puis réécrite ici ; garde son numéro |
  | [8 — Recette](../../../docs/mailpit/08-tests-relay-api.md) | encadré « remplacée », titres et ancres gardés (9.6) | déplacée par `git mv`, puis réécrite ici ; garde son numéro |

- **Annexes Debian 12** (Parties 1, 4, 6 et 7) : Podman 4.3 sans Quadlet (DEB-01). La V2 ne vise que Debian 13 ([1.1](001-01-decisions-architecture.md)).
- **Pièges consignés en V1** (T-3, HOME-01, DNS-01) : CNAME `mail → ssl0.ovh.net.` à supprimer, pas d'AAAA, *hairpin NAT* absent, port 25 sortant bloqué par beaucoup de box, `${TO:?…}` contre un `swaks` qui attend sans fin, `>/dev/null` qui masque un `550`, et règle d'or : « un test local qui passe ne prouve rien ».
- **Jamais documentés en V1** : l'accès SSH à la machine (inventaire 06, UI-01), dont dépendaient pourtant le tunnel vers l'interface Mailpit et toute la recette ; les sauvegardes hors de la machine ; la conduite en coupure de courant ou de box.
- **Incohérences V1 relevées** (inventaire 06) : session de « 2 heures » dans la Partie 8 contre 12 h dans le code ; contrôle `ufw status | grep 1025` périmé ; `tar` de sauvegarde incomplet ; `MP_LABEL` présenté comme libellé de l'API ; minimum « PHP 8.4 » non testé.
- **Liens entrants** vers `docs/mailpit/` : [`api/README.md`](../../../api/README.md) (l.32, 308, 316, 352, 509, 760, 761, 1050), [`relay/README.md`](../../../relay/README.md) (l.30), les Parties entre elles, et les README de `v2/` écrits en [6.6](006-06-documentation-de-l-api-phoenix.md), 9.6 et au [jalon 2](002-machine-a-la-maison.md).

## Travail à réaliser

1. **Étiquettes citées** : `v1-final` est posée en [10.4](010-04-retrait-du-code-v1.md) sur le commit de `v2-jalon-9`, dernier état qui contient le code PHP et `docs/mailpit/`. Les renvois de cette étape la citent déjà ; d'ici 10.4, le même arbre se lit à `v2-jalon-9`.
   - ⚠️ À ce commit, les Parties 7 et 8 portent l'encadré « remplacée », la Partie 4 des corrections minimales et les autres des bandeaux ([9.6](009-06-documentation-de-la-reception.md)). Le tutoriel complet de la chaîne Mailpit + relais PHP se lit à `v2-jalon-6` ([1.7](001-07-strategie-de-bascule-et-communication.md)). Le renvoi du point 13 cite les deux étiquettes.
2. **Arborescence** (noms proposés, fixés dans la PR), dans l'ordre des dépendances : certificats avant les services qui les servent, PostgreSQL avant l'API, l'API (qui crée la vue des domaines) avant Postfix, Postfix (qui crée le dossier de la socket) avant le relais :

   ```
   docs/installation.md                   sommaire, schéma, « Avant de commencer », ce qui a changé depuis la V1
   docs/installation/01-machine.md        Partie 1 — Préparer la machine et y accéder
   docs/installation/02-box-et-dns.md     Partie 2 — Box, zone DNS chez OVH et résolution locale
   docs/installation/03-certificats.md    Partie 3 — Certificats avec Certbot (git mv de docs/mailpit/04-tls.md)
   docs/installation/04-postgresql.md     Partie 4 — PostgreSQL
   docs/installation/05-api.md            Partie 5 — API et nginx
   docs/installation/06-postfix.md        Partie 6 — Recevoir les mails avec Postfix
   docs/installation/07-relais.md         Partie 7 — Relais (git mv de docs/mailpit/07-relay.md)
   docs/installation/08-recette.md        Partie 8 — Recette (git mv de docs/mailpit/08-tests-relay-api.md)
   docs/installation/09-exploitation.md   Partie 9 — Exploitation : maintenance, sauvegardes, supervision
   ```

   Les Parties 3, 7 et 8 sont déplacées par `git mv` dans un commit à part, sans retouche, pour garder leur historique (même piège du seuil de similarité qu'en [10.4](010-04-retrait-du-code-v1.md)) ; elles sont réécrites dans les commits suivants (points 6 et 8). Les titres et ancres que 9.6 a gardés restent, ou les liens qui les citent sont corrigés dans la même PR ; le vérificateur de liens le confirme.
3. **Sommaire `docs/installation.md`** :
   - **schéma** : `Internet ─25─► box ─► Postfix ─LMTP─► relais (file PostgreSQL) ─HTTPS /v1─► API Phoenix (PostgreSQL) ◄─443─ Dashboard, SDK`, le tout sur une machine ;
   - **table « Remplacez partout »** : valeurs d'exemple V1, plus `api.mondomaine.fr`, `preprod.test.mondomaine.fr`, `api-preprod.mondomaine.fr` et `IP_LOCALE` (adresse de la machine sur le réseau de la maison). `admin:MotDePasseSolide` disparaît : il n'y a plus d'interface Mailpit ;
   - **prérequis** : Debian 13 seulement, accès root, box avec IPv4 publique fixe et port 25 entrant ouvert par l'opérateur, zone DNS chez OVH, une destination de sauvegarde hors de la maison et une sonde extérieure ([2.5](002-05-sauvegardes-hors-de-la-maison.md), [2.7](002-07-supervision-et-coupures.md)) ;
   - **section « Ce qui a changé depuis la V1 »** : seul endroit du sommaire qui nomme Mailpit, avec lien vers `v1-final`.
4. **Partie 1 — Préparer la machine et y accéder** ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) :
   - paquets du socle, fuseau UTC et `chrony` ([D10](001-01-decisions-architecture.md) exige une horloge juste), journald persistant, veille masquée, `HandleLidSwitch=ignore` pour un portable, reprise après coupure de courant réglée dans le BIOS (nom du réglage selon le fabricant, à vérifier) ; `/var/lib/postgresql` sur son propre système de fichiers ;
   - **accès SSH**, absent de la V1 : clé seulement (`PasswordAuthentication no`, `KbdInteractiveAuthentication no`, `PermitRootLogin no`), clé essayée avant le rechargement avec une seconde session ouverte ; SSH depuis le réseau local seulement, aucun port 22 redirigé par la box. Encadré : la machine ne s'administre pas hors de la maison ; une panne vue de loin, signalée par la sonde de la Partie 9, attend le retour (VPN : piste de [10.5](010-05-bilan-et-suites.md)) ;
   - **ufw** : `default deny incoming`, `allow 25/tcp`, `allow 443/tcp`, SSH depuis le réseau local. Port 80 fermé ([D4](001-01-decisions-architecture.md), écart [EC-31](001-03-specification-du-contrat-v1.md)) : ni redirigé par la box, ni ouvert par ufw ; nginx ne l'écoute que pour les essais depuis la machine (`curl --resolve …:80:127.0.0.1`, Partie 5). Règle écrite : ne jamais ouvrir 4000, 4100, 5432, 4369 ni les ports de distribution Erlang. Plus aucune règle routée pour le SMTP (NET-01) ; celles des réseaux Podman sont renvoyées aux Parties 5 et 7.
5. **Partie 2 — Box, zone DNS chez OVH et résolution locale** ([2.3](002-03-box-dns-et-resolution-locale.md), HOME-01 repris) :
   - **box** : bail DHCP fixe pour `IP_LOCALE` ; redirections TCP 25 et 443 seulement, ni 22, ni 80, ni 2525 ; « protection SMTP » (ALG) désactivée, car elle masque STARTTLS ; UPnP, DMZ et IPv6 entrant désactivés ; réglages notés au README de `server/`, sans mot de passe. Le 25 sortant souvent bloqué par la box ne gêne rien : la machine n'émet aucun mail ([D8](001-01-decisions-architecture.md)) ;
   - **zone DNS** : reprise de la Partie 2 V1 (A `mail`, MX `test`, MX joker `*.test`, domaines externes, piège du CNAME `ssl0.ovh.net.`, pas d'AAAA), plus A `api` (et `api-preprod` si la préproduction est installée) vers `IP_DU_SERVEUR`. TTL de 300 s conseillé avant tout changement. Un domaine d'organisation ajouté dans le Dashboard est accepté sans geste sur Postfix ([D20](001-01-decisions-architecture.md)) : il ne lui faut que son MX ;
   - **résolution locale** : pas de *hairpin NAT*, donc `api.mondomaine.fr` résolu vers `IP_LOCALE` par `/etc/hosts` et par `AddHost=` dans le Quadlet du relais ; les tests de l'extérieur se font depuis le réseau mobile ;
   - **changement d'IP publique ou de box** : enregistrements A à mettre à jour, bail et redirections à recréer ; conduite détaillée dans le README de `server/`.
6. **Parties 3 à 5** :
   - **Partie 3 — Certificats** : réécrite ici, à partir de la Partie 4 V1 corrigée au minimum en 9.6 et de la section TLS de `v2/postfix/README.md` ([8.4](008-04-tls-et-certbot.md)) : Certbot en venv avec `dns-ovh`, jeton OVH « Unlimited », minuteur `certbot-renew`, `openssl s_client`, `certbot renew --dry-run`, checktls, plus le lignage de `api.mondomaine.fr` et `api-preprod.mondomaine.fr` ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Deux crochets : `amnesic-cert-deploy.sh` (`postfix reload`, aucune coupure) et `amnesic-api-cert-deploy.sh` (`nginx -t && systemctl reload nginx`). Ils sont posés ici, car Certbot les inscrit au renouvellement ; leur échec à la première obtention, avant leur service, est sans effet sur le certificat (à vérifier) ; ils sont relancés à la main en Parties 5 et 6. Rappel : Let's Encrypt n'envoie plus d'avis d'expiration, d'où le contrôle de la Partie 9 ;
   - **Partie 4 — PostgreSQL** ([2.4](002-04-serveur-postgresql.md)) : paquet Debian, socket seulement, `C.UTF-8`, UTC ; quatre bases et leurs rôles `*_owner` et `*_app`, rôle `postfix` en `peer` ; `check-db.sql` et sonde `amnesic-db-check`. Les scripts sont ceux de `server/postgresql/`, copiés, jamais recopiés ;
   - **Partie 5 — API et nginx** ([3.9](003-09-release-proxy-tls-et-preproduction.md), [3.10](003-10-deploiement-et-instance-de-production.md), README de l'API) : secrets Podman, Quadlet `amnesic-api`, nginx, `amnesic-api migrate` (tables et vue `postfix_accepted_domains` de [4.10](004-10-vue-des-domaines-acceptes.md)), premier super administrateur (`amnesic-api create-admin`), première connexion, fragment de sauvegarde de la base ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)), jeton `elixir-prod` créé pour la Partie 7. Tests : `301` et `403` en clair depuis la machine (`curl --resolve`), HSTS, `401`, page Statut, puis `https://api.mondomaine.fr` depuis le réseau mobile. Encadré : `create-admin` ne vaut que pour une **installation neuve** ; la production de [6.5](006-05-bascule-de-production.md) a repris les comptes de la V1 par `import-v1` et n'en a créé aucun.
7. **Partie 6 — Recevoir les mails avec Postfix** ([8.1](008-01-installation-et-socle-sans-envoi.md) à [8.5](008-05-limites-et-protections.md), [8.8](008-08-supervision-de-la-file.md)) :
   - installation sans configuration interactive (debconf « No configuration »), paquets `postfix` et `postfix-pgsql`, configuration rendue depuis `v2/postfix/` (`main.cf`, `master.cf`, tables), `postfix check`, `systemctl enable --now postfix`. Une installation neuve écoute directement sur le port 25 : le port d'essai `2525` n'a servi qu'à la transition ;
   - chaque réglage sensible est expliqué en une ligne : socle « rien ne sort » ([D8](001-01-decisions-architecture.md)), domaines lus dans PostgreSQL ([D20](001-01-decisions-architecture.md)), transport LMTP `amnesic` ([D7](001-01-decisions-architecture.md)), 50 Mo ([D29](001-01-decisions-architecture.md)), aucun filtrage anti-spam ([D30](001-01-decisions-architecture.md)), supervision de la file (`amnesic-queue-check`) ;
   - tests : `swaks` accepté puis refusé (code de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)) ; domaine ajouté dans le Dashboard accepté dès la connexion SMTP suivante, puis refusé après son retrait ([EC-21](001-03-specification-du-contrat-v1.md)) ; relais ouvert refusé depuis l'extérieur et depuis `127.0.0.1` ; mail de plus de 50 Mo refusé en `552 5.3.4` ([EC-16](001-03-specification-du-contrat-v1.md)) ; PostgreSQL arrêté → réponse temporaire, `451 4.3.0`, jamais `5xx` ; vrai mail depuis Internet. Les commandes gardent la garde `${TO:?…}` ;
   - encadré : tant que le relais n'est pas installé (Partie 7), le mail accepté reste dans la file différée. `postqueue -p` le montre avec la raison du report (socket du relais absente), et le journal porte `status=deferred`. Il n'y a aucun rebond ([D8](001-01-decisions-architecture.md)). C'est attendu, et c'est la démonstration de « rien ne se perd » ;
   - dépannage repris de la Partie 3 V1, réécrit pour Postfix : box, MX, refus `RCPT`, `552 5.3.4`. Il cite les lignes du journal Postfix sur lesquelles s'appuient la recette et le dépannage (C-LOG) : `NOQUEUE: reject: RCPT from … Relay access denied`, `message size … exceeds size limit`, `status=deferred`, `Anonymous TLS connection established` (textes exacts relevés sur Debian 13, à vérifier).
8. **Parties 7 et 8 — Relais et recette**, réécrites ici après le `git mv`, à partir de `v2/relay/README.md` ([9.6](009-06-documentation-de-la-reception.md)) et de la recette de [9.1](009-01-recette-de-bout-en-bout.md). Elles guident et renvoient au README du relais pour la configuration, le journal et le dépannage, sans les recopier :
   - Partie 7 : installation du relais ([7.11](007-11-installation-et-mise-en-service.md)) ; ses prérequis sont les Parties 4 à 6 (base `amnesic_relay`, jeton `elixir-prod`, dossier de la socket créé avec Postfix) ; une fois le relais démarré, le mail resté dans la file de Postfix (Partie 6) arrive dans l'API en moins de 30 s ([8.3](008-03-transport-lmtp-et-file.md)) ; « Au quotidien » devient les commandes de [7.8](007-08-refus-archive-et-commandes.md) ;
   - Partie 8 : recette d'une installation neuve, tirée de celle de 9.1 sans le port d'essai, la parité du corpus ni le retour arrière ; elle garde la forme de la Partie 8 V1 (phases, journal de tests), plus les cas propres à la machine : PostgreSQL arrêté puis relancé (réponse temporaire de Postfix, aucun mail perdu), redémarrage complet de la machine (tout repart seul, [2.7](002-07-supervision-et-coupures.md)). Le journal des tests V1 passe en annexe « Résultats de la V1 ».
9. **Partie 6 V1 (webhook) déclarée obsolète**, dans « Ce qui a changé depuis la V1 », avec sa raison :
   - en V1, le webhook de Mailpit servait surtout de signal pour réveiller le relais (WH-03), et facultativement à prévenir une application tierce (WH-01 : une seule URL, 5 s, aucun nouvel essai, aucune signature) ;
   - en V2, Postfix pousse chaque mail au relais en LMTP : plus besoin de signal, et Mailpit, qui émettait le webhook, n'existe plus ;
   - pour réagir à l'arrivée d'un mail : `GET /v1/messages?wait=60` ou `waitForMessage()` du SDK ;
   - des webhooks sortants signés sont une piste V2.x ([10.5](010-05-bilan-et-suites.md)).
10. **Annexe — Préproduction sur la même machine** (facultative) : `preprod.test.mondomaine.fr`, `api-preprod.mondomaine.fr`, Quadlets `amnesic-api-preprod` et `amnesic-relay-preprod`, transport `amnesic_preprod`, ressources bornées ([D28](001-01-decisions-architecture.md)) ; renvoi aux README de `server/` ([2.6](002-06-preproduction-sur-la-machine.md)) et de `postfix/` ([8.6](008-06-chaine-de-preproduction.md)).
11. **Partie 9 — Exploitation : maintenance, sauvegardes, supervision** :
    - **calendrier** (MAINT-01 adapté), en tableau « Quand / Quoi / Commande », tiré du calendrier d'exploitation courante du README de `server/` ([2.7](002-07-supervision-et-coupures.md) point 10, qui fixe toutes les lignes et leurs bornes, celles du relais Elixir (7.11) et de la file de Postfix (8.8) comprises) :
      - automatique : `unattended-upgrades` (sécurité seulement), renouvellement Certbot, `amnesic-backup` quotidien, `amnesic-queue-check`, `amnesic-relay-check`, `amnesic-db-check` et `amnesic-machine-check`, sonde extérieure ;
      - chaque semaine : page Statut, `amnesic-relay status` (en attente, refusés), avertissements de journald ;
      - chaque mois : `apt full-upgrade`, redémarrage si `/var/run/reboot-required`, reconstruction des images sur des bases mises à jour (empreintes épinglées en [1.6](001-06-socle-elixir-et-ci.md), à suivre aussi aux avis de sécurité Debian et OTP), `postconf -n` comparé au gabarit, dates du certificat présenté, santé des disques (`smartctl`) ;
      - tous les 3 mois : mise à jour pip de Certbot puis `renew --dry-run`, restauration d'essai (`restore-machine --rehearsal`, [2.5](002-05-sauvegardes-hors-de-la-maison.md)), contrôle du jeton OVH ;
      - à chaque version majeure de Debian : venv de Certbot recréé, montée de PostgreSQL, contrôle ICU et `REINDEX` ([2.4](002-04-serveur-postgresql.md)) ;
    - **vérifications** (MAINT-03 adapté) : `systemctl --failed`, `ss -ltnp` (25 et 443 ouverts au public ; 80 écouté par nginx pour les essais locaux, fermé par ufw et la box ; 22 pour le réseau local ; API sur `127.0.0.1:4000`, et `127.0.0.1:4100` avec l'annexe de préproduction ; DNS interne de Podman sur la passerelle de ses réseaux, port 53, à vérifier ; rien d'autre), `postqueue -p` et `qshape deferred` en cas d'accumulation, `amnesic-relay status`, `podman healthcheck run`, journal, place disque (PostgreSQL, `queue_minfree`), témoin `last-success` de la sauvegarde ;
    - **sauvegardes hors de la maison** ([D26](001-01-decisions-architecture.md), MAINT-04 corrigé), sans recopier les listes des README : un seul mécanisme, `amnesic-backup`, alimenté par un fragment par composant (machine et PostgreSQL, API, relais, Postfix) ; deux jeux, « configuration » et « secrets », chiffrés par `age` vers deux clés publiques (`/etc/amnesic/backup.age.pub` : celle de l'exploitant et une clé de secours gardée hors ligne, ailleurs, [2.5](002-05-sauvegardes-hors-de-la-maison.md) point 6) et envoyés hors de la maison ; aucune clé privée sur la machine. Mails, pièces, file du relais et file de Postfix ne sont **pas** sauvegardés (promesse « amnesic ») : après une perte, les mails perdus le restent, archive de 7 jours du relais comprise. Restauration complète sur un Debian 13 neuf : renvoi au README de `server/` (`restore-machine`), puis à celui de l'API pour la base ;
    - **supervision et coupures** ([2.7](002-07-supervision-et-coupures.md)) : sonde extérieure hors de la maison et canal d'alerte ; après une coupure de courant, de box ou d'accès, tout repart seul ; les expéditeurs réessaient, les clients du SDK reçoivent des erreurs de connexion pendant la coupure ;
    - **sans interface Mailpit** (UI-01) : « Où est passé mon mail ? », puis `amnesic-relay show <ID>` (et `--eml` pour exporter le brut) ; mails refusés (`amnesic-relay retry-failed`) ; renvoi d'un mail (`amnesic-relay resend <ID>`). Commandes de [7.8](007-08-refus-archive-et-commandes.md), détaillées dans le README du relais, lancées par SSH depuis le réseau local (Partie 1).
12. **Extraits vérifiables** : tout extrait de configuration recopié dans le tutoriel porte un commentaire `<!-- source: v2/postfix/main.cf -->`. Le job de documentation vérifie que chaque ligne de l'extrait existe dans le fichier source. Ailleurs, le tutoriel fait copier le fichier du dépôt (`install -m 644 …`) au lieu de le recopier.
13. **Liens et renvois** :
    - tous les liens entrants sont réécrits (README, Dashboard, Parties) ; toute mention textuelle « Partie N » est relue par `grep -rn "Partie [0-9]"` : les numéros 1 à 6 changent de sens, 7 et 8 restent ;
    - `docs/mailpit/` est supprimé ;
    - `docs/mailpit.md` devient un renvoi de quelques lignes : « Le tutoriel est maintenant `installation.md`. Le dernier état du code V1 est à l'étiquette `v1-final` ; le tutoriel de la chaîne Mailpit + relais PHP, à l'étiquette `v2-jalon-6` » (point 1). Ce renvoi est gardé pour les marque-pages externes, et la décision est écrite dans la PR.
14. **Incohérences V1** listées plus haut : chacune est vérifiée absente ou corrigée (12 h de session, par exemple), dans la description de la PR.
15. **Installation à blanc** (point central des tests) puis lecture à froid ; les manques sont corrigés avant la fusion.

## Comportements à préserver

| Contrat documentaire V1 | V2 | Écart |
|---|---|---|
| Valeurs d'exemple et table « Remplacez partout » | Mêmes valeurs, plus `api.mondomaine.fr`, `api-preprod.mondomaine.fr`, `preprod.test.mondomaine.fr`, `IP_LOCALE` ; `admin:MotDePasseSolide` retiré | Voulu (plus d'interface Mailpit) |
| Ordre « suivre les Parties dans l'ordre », marques 🖥️ 💻, « ne passer à l'étape suivante que si… » | Gardés | — |
| DNS : A `mail`, MX `test`, joker, pas d'AAAA, piège du CNAME (DNS-01, DNS-02) | Identique, plus A `api` | — |
| Certbot en venv, plugin OVH, minuteur, jeton « Unlimited », vérifications TLS (TLS-01 à TLS-05) | Identique ; crochets `postfix reload` et rechargement de nginx | — |
| Contraintes de la box (HOME-01) | Gardées : bail fixe, redirection du 25, tests depuis l'extérieur ; plus la redirection du 443 et la résolution locale ([D4](001-01-decisions-architecture.md)) | Voulu (API à la maison) |
| Services relancés seuls au démarrage (SYS-03) | Postfix, PostgreSQL, nginx et Quadlets ; reprise après coupure de courant vérifiée par l'installation à blanc | — |
| Lignes de journal citées par la doc (C-LOG) | Catalogues des README ([6.6](006-06-documentation-de-l-api-phoenix.md), [9.6](009-06-documentation-de-la-reception.md)), plus les lignes Postfix de la Partie 6 | Textes changés, listés |
| Tests « depuis l'extérieur », garde `${TO:?…}` (T-3) | Gardés dans toutes les Parties | — |
| Calendrier de maintenance (MAINT-01) | Adapté aux nouveaux composants | — |
| Sauvegarde des données de Mailpit (MAINT-04) | Configuration et secrets chiffrés hors de la maison ; aucun mail | Voulu ([D26](001-01-decisions-architecture.md)) |
| Webhook (Partie 6, WH-01) | Obsolète, raison écrite | Voulu ; piste V2.x |
| Annexes Debian 12 (DEB-01) | Supprimées | Voulu (Debian 13 seulement) |
| Interface Mailpit par tunnel (UI-01) | Commandes du relais, page Statut, `postqueue -p` | Voulu ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) |

Aucun écart de contrat `/v1` : rien à inscrire au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **CI** (job de documentation de [6.6](006-06-documentation-de-l-api-phoenix.md), étendu en [9.6](009-06-documentation-de-la-reception.md)) :
  - liens relatifs et ancres de `docs/` et des README, et aucun lien vers `docs/mailpit/` ;
  - extraits marqués du point 12 comparés à leur source ;
  - `grep -rniw mailpit docs/installation*` : seuls répondent « Ce qui a changé depuis la V1 » et l'annexe « Résultats de la V1 » de la Partie 8 ;
  - aucun jeton (`mpt_[0-9a-f]{48}`), aucune IPv4 hors des plages de bouclage, privées (RFC 1918, dont les réseaux Podman `10.88.x.x` et `10.89.x.x`) et de documentation (RFC 5737 : `192.0.2.x`, `198.51.100.x`, `203.0.113.x`), aucune adresse personnelle ;
  - `bash -n` sur les blocs `bash` extraits (les blocs à valeurs à remplacer sont exclus par une marque, à vérifier sur le premier passage).
- **Installation à blanc**, manuelle et consignée au journal de [1.7](001-07-strategie-de-bascule-et-communication.md) :
  - machine Debian 13 neuve (physique ou virtuelle), derrière une box qui n'est pas celle de la production (une autre ligne), avec un sous-domaine d'essai dédié et des jetons à part. À défaut d'une box avec IP fixe et port 25 entrant : machine louée le temps de l'essai, et Partie 2 relue contre la vraie box sans y toucher. Le choix est écrit dans la PR ;
  - menée au moins 7 jours après l'écriture du tutoriel, en suivant seulement son texte ([R12](001-07-strategie-de-bascule-et-communication.md)) ;
  - Parties 1 à 8 suivies telles quelles ; recette de la Partie 8 verte, dont vrai mail depuis Internet, `wait`, relais arrêté puis relancé, PostgreSQL arrêté puis relancé, redémarrage de la machine ; `nmap -Pn` depuis l'extérieur ne montre que 25 et 443 ;
  - sauvegarde hors de la maison puis restauration de la Partie 9 jouées une fois ;
  - durée totale notée ; chaque écart corrigé avant la fusion ;
  - à la fin : machine effacée, redirections de la box d'essai retirées, enregistrements DNS retirés, jeton OVH révoqué (`DELETE /me/api/credential/{id}`, TLS-04), archives d'essai effacées de la destination.
- **Relecture sur la vraie machine** : Parties 2 et 9 comparées au README de `server/` ; accès SSH essayé depuis le réseau local.

## Critères d'acceptation

- [ ] `docs/installation.md` et les 9 Parties existent ; `docs/mailpit/` est supprimé et `docs/mailpit.md` n'est plus qu'un renvoi (ou supprimé, selon la décision écrite).
- [ ] Le renvoi `docs/mailpit.md` et « Ce qui a changé depuis la V1 » citent `v1-final` et `v2-jalon-6`.
- [ ] Partie 6 V1 déclarée obsolète, avec sa raison et le renvoi à la piste V2.x ; annexes Debian 12 retirées.
- [ ] Box, résolution locale, accès SSH depuis le réseau local et absence d'accès hors de la maison documentés.
- [ ] Calendrier de maintenance complet, qui cite la mise à jour des images épinglées ; sauvegarde hors de la maison, restauration complète et conduite en coupure décrites.
- [ ] Contrôles CI verts : liens, extraits, `mailpit`, secrets et IP.
- [ ] Installation à blanc réussie en suivant seulement le tutoriel, à froid ([R12](001-07-strategie-de-bascule-et-communication.md)), recette verte, durée notée, écarts corrigés ; machine et accès d'essai détruits.

## Points d'attention

- **Ne pas recopier les README.** Le tutoriel est un parcours ; les valeurs, options et dépannages détaillés restent dans les README de [10.2](010-02-readme-et-documentation-de-reference.md). Sinon, deux textes divergent dès la première version.
- **Chemins `v2/…`.** Les chemins cités par le tutoriel deviennent `postfix/…`, `api/…`, `relay/…` et `server/…` en [10.4](010-04-retrait-du-code-v1.md), par réécriture mécanique : il n'y a rien à anticiper ici.
- **Machine d'essai.** Beaucoup d'opérateurs bloquent le port 25 entrant sur les offres grand public (à vérifier avant l'essai). Le sous-domaine de l'essai doit avoir son propre MX et ne jamais recevoir de vrais mails de test.
- **Let's Encrypt.** Les limites de fréquence s'appliquent à chaque domaine enregistré (à vérifier). Utiliser `--dry-run` tant que la Partie 3 n'est pas mûre.
- **Webhook tiers.** Si quelqu'un utilisait encore la Partie 6 V1 pour prévenir un service tiers, cela s'est arrêté en 9.5. Le journal de 9.5 doit dire si `MP_WEBHOOK_URL` visait autre chose que le relais. Sinon, la question est posée dans le message de fin de V2 ([10.3](010-03-sdk-et-utilisateurs.md)).
- **Renumérotation.** Les Parties 7 et 8 gardent leur numéro ; les Parties 1 à 6 changent de contenu. Les textes qui disent « Partie N » ailleurs (README, documentation intégrée de [5.10](005-10-documentation-integree.md)) sont corrigés dans la même PR.
- **Box de l'exploitant.** Le tutoriel décrit les réglages de façon générique ; les noms de menus varient selon le modèle. Les réglages réels de la box de production restent au README de `server/`, jamais dans le tutoriel.
