# Étape 6.5 — Bascule de production

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.1](006-01-preparation-de-la-v1.md), [6.2](006-02-reprise-des-donnees.md), [6.3](006-03-procedure-de-retour-arriere.md), [6.4](006-04-recette-de-preproduction.md), [6.6](006-06-documentation-de-l-api-phoenix.md) (PR relue, fusionnée au J0), [1.7](001-07-strategie-de-bascule-et-communication.md), [2.3 — Box, DNS et résolution locale](002-03-box-dns-et-resolution-locale.md), [2.7 — Supervision et coupures](002-07-supervision-et-coupures.md) · **Taille** : L

## Objectif

`api.mondomaine.fr` pointe vers l'IP de la box : l'API Phoenix et sa base PostgreSQL servent la production depuis la machine à la maison ([D4](001-01-decisions-architecture.md)). Le relais PHP de production, inchangé, leur livre les mails avec son propre jeton `php-prod` ([D23](001-01-decisions-architecture.md)), par résolution locale. L'API PHP d'OVH ne répond plus que `503`. Aucun mail ni aucune écriture n'est perdu, et le gel dure moins que la durée annoncée. Après 7 jours d'observation, les critères de sortie du [jalon 6](006-bascule-de-l-api.md) sont cochés (sauf celui de 6.7), l'étiquette `v2-jalon-6` est posée et le retrait d'OVH ([6.7](006-07-retrait-d-ovh.md)) peut commencer.

## Existant V1

- **Hébergement de l'API** : multisite OVH `api.amnesic.dev` vers `api/public`, certificat SSL d'OVH ([README, étape 4](../../../api/README.md#4-brancher-le-domaine-apiamnesicdev)). L'hébergement répond aussi en IPv6 ([README, étape 1](../../../api/README.md#1-préparer-les-fichiers-sur-votre-ordinateur)) : la zone a donc sans doute un AAAA pour `api` (à vérifier). La [Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md) laisse le TTL par défaut de la zone, 3600 s (à vérifier).
- **Relais PHP**, sur la machine ([2.2](002-02-reception-v1-sur-la-machine.md), [`relay.env.example`](../../../relay/relay.env.example), [Partie 7](../../../docs/mailpit/07-relay.md)) : `RELAY_API_URL=https://api.mondomaine.fr` ; `RELAY_API_TOKEN` vaut `webhook.token` de `config.php` ; `RELAY_LABEL` part dans l'en-tête `Mailpit-Label` ; l'API filtre par `webhook.allowed_ips`, l'IPv4 publique de la box ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md), étape 3.4). Changer le jeton en V1 ouvre une fenêtre de `401` : le relais réessaie entre les deux modifications ([Partie 7, Au quotidien](../../../docs/mailpit/07-relay.md#au-quotidien)).
- **Mailpit sert de tampon** : relais arrêté, les mails restent sans tag `relayed` ; au redémarrage, le relais les envoie tous, du plus ancien au plus récent. La seule perte possible est un mail supprimé par `MP_MAX_MESSAGES=4096` ou `MP_MAX_AGE=7d`. La ligne de démarrage du relais affiche les premiers caractères du jeton : `démarrage : … API=… (jeton 3f9a…)`. Retirer le tag `relayed` fait renvoyer le mail, que l'API reconnaît comme doublon (Partie 8, étape 5.3). [`status.php`](../../../relay/bin/status.php) compte les mails en attente et refusés.
- **Machine** : port 443 de la box redirigé vers elle depuis [2.3](002-03-box-dns-et-resolution-locale.md) (`api-preprod` l'utilise depuis [3.9](003-09-release-proxy-tls-et-preproduction.md)) ; pas de hairpin NAT ; port 80 fermé ; certificat DNS-01 couvrant `api.mondomaine.fr` ; instance `amnesic-api` migrée et arrêtée, sans section `[Install]`, mise à jour par `deploy-api --sans-demarrage` ([3.9](003-09-release-proxy-tls-et-preproduction.md), points 3, 10 et 11) ; fichiers de l'après-bascule prêts dans `/root/bascule-jalon-6/` ([6.1](006-01-preparation-de-la-v1.md)).
- **Aucun mode maintenance en V1** : [6.1](006-01-preparation-de-la-v1.md) ajoute les modes `read-only` et `closed` (`503` + `Retry-After`).
- **Sessions** : fichiers PHP et cookie `mailpit_admin` (SES-COOKIE), non reprises (inventaire 04, risque 13).
- **SDK 0.1.0** : il relance après un `503`, deux fois par défaut (`maxRetries`), et respecte `Retry-After` jusqu'à 2 minutes ([`sdk/README.md`](../../../sdk/README.md)).
- **Suite de contrat en production** : projet `production` (cas `prod-safe`, organisation de test), lancé depuis la machine, jamais depuis la CI ([1.4](001-04-suite-de-contrat-executable.md)).

## Travail à réaliser

Chaque ligne du J0 est horodatée dans le journal de bascule (R11 de [1.7](001-07-strategie-de-bascule-et-communication.md)). Notations : `IP_DU_SERVEUR`, IP publique de la box ; `IP_LOCALE`, IP locale fixe de la machine ([2.3](002-03-box-dns-et-resolution-locale.md)) ; `IP_OVH`, ancienne IP de `api`, relevée à J-2. Les contrôles « de l'extérieur » passent par un réseau mobile : un poste de la maison ne joint pas l'IP publique.

1. **J-7, annonce** (modèle de [1.7](001-07-strategie-de-bascule-et-communication.md), publics A1 à A4) : créneau choisi selon R10 ; durée du gel mesurée en [6.4](006-04-recette-de-preproduction.md), avec une marge ; changements de la ligne « 6 » du tableau de 1.7, dont la reconnexion obligatoire, les mails jamais sauvegardés ([D26](001-01-decisions-architecture.md)) et les écarts du registre de [1.3](001-03-specification-du-contrat-v1.md) visibles au jalon 6 (EC-01 à EC-08, EC-11, EC-13, EC-18, EC-19, EC-24 à EC-29, EC-31 et EC-32) ; **nouvelle IP** `IP_DU_SERVEUR`, à ajouter tout de suite aux listes d'autorisation sortantes (A1), à côté de l'ancienne ; **hébergement à la maison** : une coupure de courant, de box ou d'accès coupe l'API, les clients du SDK reçoivent alors des erreurs de connexion ([2.7](002-07-supervision-et-coupures.md)) ; `http://api.mondomaine.fr` ne répond plus depuis Internet : port 80 non redirigé par la box ([D4](001-01-decisions-architecture.md), EC-31), utiliser `https://` ; pour A2, les listes qui contenaient des adresses accentuées, nommées par le rapport de [6.2](006-02-reprise-des-donnees.md), leurs managers prévenus un par un ; pour A1, le champ `label` des mails reçus après le J0 vaut `php-prod` (valeur de `RELAY_LABEL`, EC-32) ; ce qui ne change pas : URL, routes, jetons `mpt_`, SDK 0.1.0, réception.

   Le même jour, `config.php` de la V1 reçoit `service.message`, mode `normal` inchangé : la bannière annonce le créneau et la reconnexion dès J-7 ([6.1](006-01-preparation-de-la-v1.md)). Son effet est vérifié après le délai mesuré en 6.1.
2. **J-2, DNS, certificat et configuration** :
   - relever la zone : `dig +noall +answer api.mondomaine.fr A api.mondomaine.fr AAAA` ; noter `IP_OVH` et tout AAAA ;
   - TTL de `api` (A et AAAA) à 300 s, contrôlé auprès d'un serveur faisant autorité : `dig +noall +answer api.mondomaine.fr A @$(dig +short NS mondomaine.fr | head -1)` ;
   - lignage de [3.9](003-09-release-proxy-tls-et-preproduction.md) : `sudo certbot certificates --cert-name api.mondomaine.fr`, plus de 30 jours de validité ; échéance du certificat d'OVH : `openssl s_client -connect IP_OVH:443 -servername api.mondomaine.fr </dev/null | openssl x509 -noout -enddate`. OVH ne le renouvellera plus une fois le DNS changé (à vérifier) : il doit tenir jusqu'à [6.7](006-07-retrait-d-ovh.md) ;
   - version de production : `deploy/bin/deploy-api --sans-demarrage amnesic-api <archive de v2-jalon-6-rcN>` ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 11), avec la même `rcN` que la dernière recette de [6.4](006-04-recette-de-preproduction.md), notée au journal : SHA-256, sauvegarde, migrations par `amnesic_owner_url` (jalons 4 et 5, vue de [4.10](004-10-vue-des-domaines-acceptes.md)), image en `:current`, qui porte `check-v1`, `import-v1` et `verify-v1` de 6.2, unité laissée arrêtée ; contrôle : `systemctl is-active amnesic-api` → `inactive`. Les contrôles de J-1 et les points 4 et 5 du J0 utilisent cette image ;
   - instance `amnesic-api` (secrets Podman de 3.9) : `php-prod` présent depuis 6.1 ; `contrat:<jeton>` ajouté à `API_RELAY_TOKENS`, tiré par `openssl rand -hex 32`. `contrat` est le jeton de relais **dédié** au projet `production` de la suite ([4.1](004-01-authentification-du-relais.md)), jamais celui d'un vrai relais ; sa valeur, propre à la production, n'est que dans le secret Podman et dans un fichier `0600` de root sur la machine ; la suite la reçoit par `CONTRACT_RELAY_TOKEN`, depuis l'environnement. Il n'existe que de J-2 à la clôture (point 6) ;
   - limites égales au `config.php` de production relu à J-2, jamais aux défauts : `API_MAX_BODY_SIZE`, `API_MAX_ATTACHMENT_SIZE`, `API_TOKEN_RATE_LIMIT`, `API_MAX_AGE_DAYS` et `API_MAX_MESSAGES` (ces deux dernières comparées au manifeste par `import-v1`) ; `API_RELAY_ALLOWED_IPS` : le réseau `mailpit` `10.89.25.0/24` (à confirmer à J-1) ; `API_DASHBOARD_BANNER` ([5.1](005-01-gabarit-design-system-et-securite.md)) : « Nouvelle version de l'API : reconnectez-vous. Un problème ? <canal de signalement> » ; `PHX_HOST=api.mondomaine.fr` ;
   - paquets du chemin observé retenus jusqu'à la clôture ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) : `sudo apt-mark hold` des paquets PostgreSQL (`postgresql`, `postgresql-17`, version à vérifier) et `nginx`, puis `apt-mark showhold` noté au journal ; un correctif de sécurité urgent se décide selon R6 ;
   - fichiers de 6.1 relus (`relay.env.phoenix`, drop-in `AddHost=`, ligne `/etc/hosts`) ; kit de retour de [6.3](006-03-procedure-de-retour-arriere.md) rempli (`relay.env` et Quadlet V1, enregistrements DNS relevés) ; espace libre de la machine au moins égal à la place mesurée en 6.4, avec la marge écrite en [6.2](006-02-reprise-des-donnees.md).
3. **J-1, go/no-go et rappel** : critères de [1.7](001-07-strategie-de-bascule-et-communication.md), plus la PR de [6.6](006-06-documentation-de-l-api-phoenix.md) relue, `status.php` à 0/0, le kit de 6.3 vérifié et l'exploitant chez lui chaque soir de la fenêtre (R4). L'instance de production est démarrée le temps de deux contrôles, puis arrêtée :

   ```bash
   sudo podman run --rm --network mailpit --add-host api.mondomaine.fr:host-gateway \
     --entrypoint php localhost/mailpit-relay:latest -r '$c = curl_init("https://api.mondomaine.fr/v1/health");
     curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => "{}", CURLOPT_RETURNTRANSFER => true]);
     curl_exec($c); echo curl_getinfo($c, CURLINFO_RESPONSE_CODE), PHP_EOL;'
   ```

   - On attend `401` : nom résolu localement, certificat valide, proxy traversé, IP acceptée, jeton absent. Un `403` se corrige avec la ligne `[ip-filter]` du journal ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), puis on rejoue. Repli de 6.1 si `host-gateway` n'est pas reconnu : `IP_LOCALE`. Commande à vérifier sur l'image du relais.
   - De l'extérieur : `curl -s -o /dev/null -w '%{http_code}\n' --resolve api.mondomaine.fr:443:IP_DU_SERVEUR https://api.mondomaine.fr/v1/inconnue` → `404` : box, nginx et certificat sont prêts.
   - Arrêt : `sudo systemctl stop amnesic-api`, puis `systemctl is-active amnesic-api` → `inactive`, noté au journal.

   Le go donné, le rappel J-1 part (créneau, durée du gel, nouvelle IP). On relève la ligne de base des `401` : lignes `[api-auth] jeton invalide` par jour dans `var/log/api.log` d'OVH, copié par FTP puis effacé (R1).
4. **J0, gel et bascule.** On commence au temps T0 :
   1. **Repères** : `status.php` à 0/0 ; `total` du jeton `mpt_` de l'organisation de test sur la V1 (`curl -s -H "Authorization: Bearer $JETON_TEST" 'https://api.mondomaine.fr/v1/messages?limit=1'`).
   2. **T0, gel** : `config.php` envoyé avec le mode `read-only`, la bannière mise à jour (gel en cours) et `export.enabled = true`. Après le délai d'effet mesuré en 6.1, `DELETE /v1/messages/{id}` renvoie `503` + `Retry-After`, une écriture du Dashboard est refusée, un `GET` répond encore.
   3. **Arrêt du relais PHP** : `sudo systemctl stop mailpit-relay`. Mailpit continue de recevoir sur le port 25 et garde les mails. Stock en attente pendant le gel (`status.php` tourne dans le conteneur arrêté) :

      ```bash
      curl -s -G -u "$MPAUTH" --data-urlencode 'query=!tag:relayed !tag:relay-failed' \
        --data-urlencode limit=1 http://127.0.0.1:8025/api/v1/search | grep -oE '"messages_count":[0-9]*'
      ```

   4. **Reprise finale** ([6.2](006-02-reprise-des-donnees.md)), unité arrêtée : d'abord `systemctl is-active amnesic-api` → `inactive` (sinon `sudo systemctl stop amnesic-api`, noté au journal) ; export final et delta du miroir des pièces ; contrôles bloquants, import (pièces en base comprises), `fix-sequences.sql` ; `verify-v1`, rapport joint au journal ; `amnesic-backup` lancé à la main ([2.5](002-05-sauvegardes-hors-de-la-maison.md), fragment de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)), sans mail ni pièce.

      **Seuil d'abandon** : si la reprise dépasse 1,5 fois la durée mesurée en 6.4, ou si un contrôle du point 5 échoue, le décideur abandonne avant le point 6. Phoenix est arrêté, sa section `[Install]` retirée (`daemon-reload`). Si l'import a écrit, la base `amnesic` est vidée par `sudo init-db --recreate amnesic` ([2.4](002-04-serveur-postgresql.md) : `DROP DATABASE … WITH (FORCE)`, droits de `postfix` rejoués), puis `amnesic-api migrate` ([3.7](003-07-commandes-de-release.md), comme après une restauration en [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) rejoue les migrations, vue de [4.10](004-10-vue-des-domaines-acceptes.md) et `GRANT` à `postfix` compris ; contrôle par `psql` : aucun compte ni mail dans `amnesic`, noté au journal. Le J0 suivant repart ainsi d'une base vide, sans `--reset`, jamais permis sur `amnesic`. La V1 revient en mode `normal`, le relais redémarre avec son `relay.env` inchangé et livre à OVH les mails gardés, sans rejeu. L'abandon est noté et annoncé (1.7). Après le point 6, seul [6.3](006-03-procedure-de-retour-arriere.md) s'applique.
   5. **Démarrage de Phoenix** : section `[Install] WantedBy=multi-user.target` ajoutée au Quadlet `amnesic-api` ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 3), `sudo systemctl daemon-reload`, puis `sudo systemctl start amnesic-api` ; la production repart désormais seule après une coupure. Depuis la machine, avec `--resolve api.mondomaine.fr:443:127.0.0.1` (et `:80:127.0.0.1` pour le clair) : `/v1/inconnue` → `404` JSON ; HSTS une seule fois ; `GET` en `http://` → `301` sans port, `POST` en `http://` → `403` (EC-31 : de l'extérieur, le clair n'aboutit pas) ; `verify-v1 --http` identique (métadonnées des mails et de leurs pièces), lancé par `podman run --rm --network mailpit --add-host api.mondomaine.fr:host-gateway` (repli `IP_LOCALE`, comme à J-1), jeton `contrat` par `--env CONTRACT_RELAY_TOKEN`, empreinte du certificat de la machine vérifiée ([6.2](006-02-reprise-des-donnees.md), point 7) ; `total` du jeton de test égal au repère du point 1, moins les mails écartés par la rétention à l'import ; un super administrateur se connecte au Dashboard avec son mot de passe V1, haché en `$2y$`, depuis un poste muni d'une entrée `/etc/hosts` provisoire (`IP_LOCALE` à la maison, `IP_DU_SERVEUR` de l'extérieur) ; il télécharge depuis le Dashboard une pièce d'un mail repris, dont le SHA-256 est égal à celui du fichier du miroir (aucune route `/v1` ne sert de contenu, [3.5](003-05-pieces-jointes-en-postgresql.md)) ; puis l'entrée provisoire est retirée du poste.
   6. **Bascule du relais** : `relay.env.phoenix` remplace `/etc/mailpit/relay.env` ; le drop-in est posé dans `/etc/containers/systemd/mailpit-relay.container.d/` ; la ligne de `api.mondomaine.fr` entre dans `/etc/hosts` de l'hôte ; `sudo systemctl daemon-reload && sudo systemctl start mailpit-relay`. Contrôles : ligne de démarrage avec `API=https://api.mondomaine.fr` et les 4 premiers caractères du **nouveau** jeton ; lignes `mail … enregistré par l'API` ; compteur Mailpit du point 3 revenu à 0 ; aucun nouveau `relay-failed` ; page Statut avec `php-prod` « Connecté ». Étape 5.3 de la Partie 8 : un mail relayé avant T0 est retagué, Phoenix répond doublon, le `total` ne bouge pas (l'ID repris fait foi ; [D9](001-01-decisions-architecture.md) n'entre en jeu qu'au jalon 9).
   7. **V1 fermée**, avant le DNS : mode `closed`, `export.enabled` gardé à `true` pour l'export de clôture. `curl --resolve api.mondomaine.fr:443:IP_OVH` reçoit `503` + `Retry-After` sur `GET /v1/messages`, `POST /v1/messages` et `/v1/app/signin` : un client resté sur l'ancienne adresse ne lit jamais de données figées.
   8. **DNS** : A `api` vers `IP_DU_SERVEUR`, AAAA supprimé (IPv4 seulement, [D4](001-01-decisions-architecture.md)), TTL gardé à 300 s. Contrôle auprès du serveur faisant autorité et de `@1.1.1.1`, puis `https://api.mondomaine.fr/v1/inconnue` → `404` de l'extérieur, sans `--resolve`.
   9. **Ouverture** : projet `production` de la suite ([1.4](001-04-suite-de-contrat-executable.md)), dans un conteneur Node jetable sur le réseau `mailpit`, avec le même `--add-host` qu'à J-1 (à vérifier) et `--env CONTRACT_RELAY_TOKEN` (nom seul : la valeur vient de l'environnement) ; `sdk-e2e` de l'extérieur ; étapes 4.1, 4.1 bis (`curl --max-time 70 '…?wait=60'`), 4.2 et 4.5 (vrai mail depuis Internet, par le MX et Mailpit) de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md), sur les adresses de l'organisation de test ; fin du gel notée (durée réelle), PR de [6.6](006-06-documentation-de-l-api-phoenix.md) fusionnée, message de fin ([1.7](001-07-strategie-de-bascule-et-communication.md)), qui annonce [6.7](006-07-retrait-d-ovh.md) pour la clôture de la fenêtre (R9).
   10. **Contrôle rouge ou déclencheur** de 1.7 : le décideur déclenche [6.3](006-03-procedure-de-retour-arriere.md), sans improvisation.
5. **Observation de 7 jours** (R4). Aucun autre changement de production. Le Dashboard Phoenix reste ouvert en écriture : en cas de retour, `export-v1` de 6.3 reporte la configuration créée pendant la fenêtre. Contrôles quotidiens, faits le soir et notés au journal :

   | Contrôle | Mesure | Seuil |
   |---|---|---|
   | `5xx` applicatifs | `journalctl -u amnesic-api --since "<T0>" -p err` (priorité des erreurs Phoenix à vérifier, [3.1](003-01-projet-configuration-et-journal.md)) ; `awk '$5 >= 500'` sur le journal d'accès nginx, au format `amnesic` de [3.9](003-09-release-proxy-tls-et-preproduction.md) | aucun sans cause comprise ; les `503` rendus par nginx pendant un redémarrage (`$8` à `502` ou `504`) sont comptés à part |
   | `401` sur un jeton `mpt_` | lignes `[api-auth] jeton invalide` ([4.6](004-06-jetons-et-portee.md)) comparées à la ligne de base de J-1 ; `401` du journal d'accès regroupés par adresse cliente (`$1`) ; `last_used_at` des jetons utilisés en V1 dans les 7 jours avant T0 | pas plus de refus que la ligne de base, chaque nouvelle adresse expliquée ; `last_used_at` de ces jetons avance. La ligne ne donne ni le jeton ni son indice : le rapprochement reste indirect |
   | Relais | page Statut ; `status.php` ; `journalctl -u amnesic-api \| grep -E '\[(ip-filter\|auth)\]'` | `php-prod` connecté ; 0/0 hors rafale ; aucune ligne |
   | Mails | compteur Mailpit (J0, point 3) ; nouveaux `relay-failed` | 0 hors rafale ; aucun refus sans cause |
   | Mails relayés présents | ID des mails `tag:relayed` reçus par Mailpit depuis le contrôle précédent (depuis le point 6 du J0 au premier jour), cherchés dans `messages` par `public_id` | tous présents, hors mails supprimés (`DELETE` du journal d'accès, méthode en `$4`, ou rétention) |
   | Contrat | projet `production` et `sdk-e2e` | 100 % verts |
   | Rétention | `SELECT count(*), min(created_at) FROM messages;` | au plus `API_MAX_MESSAGES` ; plus ancien de moins de 7 jours et 15 minutes |
   | Base et sauvegarde | `journalctl -u amnesic-db-check --since "<T0>" \| grep WARN` ; témoin `last-success` de `amnesic-backup` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) | aucune ligne ; sauvegarde du jour envoyée hors de la maison |
   | Coupures | alertes de la supervision de [2.7](002-07-supervision-et-coupures.md) | chacune notée (début, fin, cause) et expliquée ; services repartis seuls |
   | Trafic résiduel sur OVH | journaux d'accès de l'hébergement, dans l'espace client (à vérifier) | en baisse ; clients persistants identifiés et prévenus |

   Coupure pendant la fenêtre, règle de [2.7](002-07-supervision-et-coupures.md) (point 9) : début, fin et cause au journal ; contrôles du jour refaits au retour ; la fenêtre n'est pas prolongée, sauf si un critère de sortie n'a pas pu être mesuré : elle l'est alors de la durée de la coupure, sur décision du décideur (R2). Une coupure causée par le composant observé (l'API Phoenix ou sa base) n'en est pas une : c'est un incident, jugé par les déclencheurs de [1.7](001-07-strategie-de-bascule-et-communication.md).

6. **Clôture** :
   - critères de sortie du jalon cochés, sauf celui de [6.7](006-07-retrait-d-ovh.md) ;
   - dernier export V1 par l'outil de 6.1 (`pull-v1 tables … --ip IP_OVH`, la machine résolvant désormais `api` vers elle-même) : comptages et empreintes identiques à ceux de T0, preuve qu'aucune écriture n'a eu lieu après le gel ; puis `export.enabled = false`. Cet export est gardé, en `0600`, pour l'archive de 6.7 ;
   - `sudo apt-mark unhold` des mêmes paquets, `apt-mark showhold` noté au journal ;
   - TTL de `api` remis à 3600 s ; drop-in `AddHost=` et ligne `/etc/hosts` **gardés** : sans hairpin NAT, c'est ainsi que la machine joint sa propre API ([D4](001-01-decisions-architecture.md)) ;
   - `API_DASHBOARD_BANNER` et le jeton `contrat` retirés en un seul redémarrage, fichier du jeton effacé. La recette de [9.3](009-03-bascule-de-production.md), seule autre à rejouer le projet `production` (R7), en tire un neuf, retiré à la clôture de [9.4](009-04-observation-et-vidange.md) ;
   - étiquette `v2-jalon-6` (R6), message de clôture qui confirme 6.7.

## Comportements à préserver

| V1 | Après la bascule | Registre de [1.3](001-03-specification-du-contrat-v1.md) ou annonce |
|---|---|---|
| URL, `base_path`, routes, JSON, codes, textes d'erreur | Identiques | EC-01 à EC-08, EC-11, EC-13, EC-18, EC-19, EC-24 à EC-29, EC-31 et EC-32 deviennent visibles au J0 |
| Requête `http://` venue d'Internet : `301` ou `403` | Aucune réponse (port 80 non redirigé par la box) ; `301` et `403` vérifiés depuis la machine (point 5 du J0) | EC-31 ; annoncé (1.7) |
| Jetons `mpt_` et mots de passe | Valides sans action ([D3](001-01-decisions-architecture.md), [D17](001-01-decisions-architecture.md)) | — |
| Aucun mail perdu | Mailpit garde les mails pendant le gel, puis le relais les livre | — |
| Changement de jeton du relais avec une fenêtre de `401` | `php-prod` connu de Phoenix avant le relais : aucune fenêtre ([D23](001-01-decisions-architecture.md)) | Exploitation (README) |
| Sessions du Dashboard | Non reprises : reconnexion obligatoire, cookie `amnesic_session` | EC-24 ; annoncé (1.7) |
| IP et certificat de l'API, hébergeur | Nouvelle IP (la box), nouveau certificat, même nom ; disponibilité liée au courant et à la box de la maison | Annoncé (1.7), hors registre |
| Écritures toujours acceptées | `503` + `Retry-After` pendant le gel, puis sur l'ancienne IP | Annoncé (1.7), temporaire |
| Rétention 7 jours / 4096, nettoyage après les requêtes du relais | Mêmes règles, ordonnanceur de [3.6](003-06-retention-et-maintenance.md) | Exploitation (README) |
| Page Statut, une seule série | Une série par relais, libellé `php-prod` ([5.9](005-09-utilisateurs-et-page-statut.md)) | EC-27 |
| Champ `label` des mails : `RELAY_LABEL` de production, souvent absent (`null`) | `php-prod` pour les mails relayés après le J0 | EC-32 ; annoncé (1.7) |

## Tests

- **Portés de la V1** (Partie 8, en production, au J0) : 1.5 (`301` et `403` en clair depuis la machine seulement, par `--resolve api.mondomaine.fr:80:127.0.0.1`, et HSTS, au point 5 du J0 ; de l'extérieur, le clair n'aboutit plus : EC-31), 3.6 (page Statut), 4.1, 4.1 bis, 4.2 et 4.5 (trajet complet et `wait`), 5.3 (mail repris renvoyé, reconnu comme doublon).
- **Nouveaux** : `amnesic-api` inactive après le déploiement de J-2, après les contrôles de J-1 et avant la reprise du J0 ; chemin réseau du relais et accès par la box à J-1 ; contrôles `--resolve`, `verify-v1 --http` et pièce téléchargée depuis le Dashboard avant le changement de cible du relais, seuil d'abandon compris (base `amnesic` revenue vide) ; projet `production` (jeton `contrat`) et `sdk-e2e`, au J0 puis chaque jour ; V1 en `503` sur l'ancienne IP ; export de clôture comparé à celui de T0 ; tableau d'observation.
- **Avant la production** : le même déroulé, chronométré, est la répétition générale de [6.4](006-04-recette-de-preproduction.md), abandon compris.

## Critères d'acceptation

- [ ] Le journal de bascule est complet, et la durée réelle du gel ne dépasse pas la durée annoncée.
- [ ] Les comptages de la reprise sont identiques ([6.2](006-02-reprise-des-donnees.md)), et l'export de clôture de la V1 est identique à celui de T0.
- [ ] Le compteur Mailpit des mails non relayés est revenu à 0 après le redémarrage du relais, sans nouveau `relay-failed`.
- [ ] Le projet `production` est vert à 100 % à travers le proxy ; `sdk-e2e` est vert contre la production, de l'extérieur.
- [ ] 7 jours sans `5xx` applicatif ni `401` inattendu sur un jeton `mpt_` ; sauvegarde quotidienne envoyée hors de la maison.
- [ ] L'ancienne IP renvoie `503` + `Retry-After` sur toutes les routes jusqu'à [6.7](006-07-retrait-d-ovh.md).
- [ ] `dig` ne donne pour `api` qu'un A vers `IP_DU_SERVEUR`, sans AAAA. Le TTL est revenu à 3600 s à la clôture.
- [ ] `API_RELAY_TOKENS` ne contient ni l'ancien `webhook.token` ni, après la clôture, le jeton `contrat`.
- [ ] Étiquette `v2-jalon-6` posée, messages J-7, J0 et de clôture envoyés, [6.7](006-07-retrait-d-ovh.md) annoncé.

## Points d'attention

> ⚠️ Un AAAA oublié laisse les clients IPv6 sur OVH, qui ne répond plus que `503`. La zone doit être relevée à J-2.

- Certains clients gardent une adresse au-delà du TTL : JVM, runners de CI qui tournent longtemps. Le mode `closed` leur répond `503` + `Retry-After`, et les journaux d'OVH les révèlent.
- Un gel long avec beaucoup de mails peut atteindre la limite `MP_MAX_MESSAGES=4096` de Mailpit : le compteur du point 3 du J0 est surveillé.
- Une coupure de courant ou de box pendant le gel l'allonge sans rien perdre : Mailpit et PostgreSQL repartent seuls, les expéditeurs réessaient. Avant le point 5 du J0, Phoenix, sans section `[Install]`, reste arrêté, et la reprise interrompue se relance unité arrêtée ([6.2](006-02-reprise-des-donnees.md)) ; après, il repart seul. Si le gel annoncé est dépassé, le décideur abandonne comme au point 4 du J0.
- Les mails incomplets en V1 au moment du gel (pièces encore attendues) ne portent pas le tag `relayed` : le relais les reprend vers Phoenix, qui complète la ligne importée.
- Les mails `relay-failed` de la V1 (par exemple un `413` dû au proxy d'OVH) peuvent être relancés par [`retry-failed.php`](../../../relay/bin/retry-failed.php) une fois la bascule stable. Décision et causes notées au journal.
- Si `API_TRUSTED_PROXIES` est faux, tous les utilisateurs du Dashboard partagent l'adresse du proxy : risque de bannissement collectif. Les premières lignes `[signin]` doivent montrer des adresses réelles ([3.2](003-02-https-en-tetes-et-ip-cliente.md)).
- Le certificat d'OVH n'est plus renouvelé après le changement DNS (à vérifier). S'il expire avant [6.7](006-07-retrait-d-ovh.md), les clients retardataires voient une erreur TLS au lieu du `503`.
