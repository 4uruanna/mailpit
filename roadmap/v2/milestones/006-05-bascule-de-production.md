# Étape 6.5 — Bascule de production

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.1](006-01-preparation-de-la-v1.md), [6.2](006-02-reprise-des-donnees.md), [6.3](006-03-procedure-de-retour-arriere.md), [6.4](006-04-recette-de-preproduction.md), [6.6](006-06-documentation-de-l-api-phoenix.md) (PR relue, fusionnée au J0), [1.7](001-07-strategie-de-bascule-et-communication.md) · **Taille** : L

## Objectif

`api.mondomaine.fr` pointe vers l'API Phoenix et sa base PostgreSQL. Le relais PHP de production lui livre les mails avec son propre jeton ([D23](001-01-decisions-architecture.md)). L'API PHP d'OVH ne répond plus que `503`. Aucun mail ni aucune écriture n'est perdu, et le gel dure moins que la durée annoncée. Après 7 jours d'observation, les critères de sortie du [jalon 6](006-bascule-de-l-api.md) sont cochés (sauf celui de 6.7), l'étiquette `v2-jalon-6` est posée et le retrait d'OVH ([6.7](006-07-retrait-d-ovh.md)) peut commencer.

## Existant V1

- **Hébergement** : multisite OVH `api.amnesic.dev` vers `api/public`, certificat SSL d'OVH ([README, étape 4](../../../api/README.md#4-brancher-le-domaine-apiamnesicdev)). L'hébergement répond aussi en IPv6 ([README, étape 1](../../../api/README.md#1-préparer-les-fichiers-sur-votre-ordinateur)) : la zone a donc sans doute un AAAA pour `api` (à vérifier). La [Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md) laisse le TTL par défaut de la zone, 3600 s (à vérifier).
- **Relais** ([`relay.env.example`](../../../relay/relay.env.example), [Partie 7](../../../docs/mailpit/07-relay.md)) :
  - `RELAY_API_URL=https://api.mondomaine.fr` ;
  - `RELAY_API_TOKEN` vaut `webhook.token` de `config.php` ;
  - `RELAY_LABEL` part dans l'en-tête `Mailpit-Label` ;
  - l'API filtre par `webhook.allowed_ips`, l'IPv4 du serveur ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md), étape 3.4).
- **Changer le jeton en V1** ouvre une fenêtre de `401` : le relais réessaie entre les deux modifications ([Partie 7, Au quotidien](../../../docs/mailpit/07-relay.md#au-quotidien)).
- **Mailpit sert de tampon** :
  - relais arrêté, les mails restent sans tag `relayed`. Au redémarrage, le relais les envoie tous, du plus ancien au plus récent ;
  - la seule perte possible est un mail supprimé par `MP_MAX_MESSAGES=4096` ou `MP_MAX_AGE=7d` ;
  - la ligne de démarrage du relais affiche les premiers caractères du jeton : `démarrage : … API=… (jeton 3f9a…)` ;
  - retirer le tag `relayed` fait renvoyer le mail, que l'API reconnaît comme doublon ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md), étape 5.3) ;
  - [`status.php`](../../../relay/bin/status.php) compte les mails en attente et refusés.
- **Aucun mode maintenance en V1** : [6.1](006-01-preparation-de-la-v1.md) ajoute les modes de service `read-only` et `closed` (`503` + `Retry-After`).
- **Sessions** : fichiers PHP et cookie `mailpit_admin` (SES-COOKIE). Elles ne sont pas reprises (inventaire 04, risque 13).
- **SDK 0.1.0** : il relance après un `503`, deux fois par défaut (`maxRetries`), et respecte `Retry-After` jusqu'à 2 minutes ([`sdk/README.md`](../../../sdk/README.md)).
- **Suite de contrat en production** : projet `production` (cas `prod-safe`, organisation de test). Elle est lancée depuis le serveur du relais, jamais depuis la CI ([1.4](001-04-suite-de-contrat-executable.md)).

## Travail à réaliser

Chaque ligne du J0 est horodatée dans le journal de bascule (R11 de [1.7](001-07-strategie-de-bascule-et-communication.md)). Notations : `IP_DU_SERVEUR` est l'hôte de l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)), `IP_OVH` l'ancienne IP de `api`, relevée à J-2.

1. **J-7, annonce** (modèle de [1.7](001-07-strategie-de-bascule-et-communication.md), publics A1 à A4). Elle donne :
   - le créneau, choisi selon R10 ;
   - la durée du gel : celle mesurée en [6.4](006-04-recette-de-preproduction.md), avec une marge ;
   - les changements de la ligne « 6 » du tableau de 1.7, dont la reconnexion obligatoire et les mails jamais sauvegardés ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)), et les écarts du registre de [1.3](001-03-specification-du-contrat-v1.md) visibles au jalon 6 : EC-01 à EC-08, EC-11, EC-13, EC-18, EC-19 et EC-24 à EC-29 ;
   - la **nouvelle IP** `IP_DU_SERVEUR`, à ajouter tout de suite aux listes d'autorisation sortantes (A1), à côté de l'ancienne ;
   - pour A2 : vérifier les listes qui contenaient des adresses accentuées. Le rapport de [6.2](006-02-reprise-des-donnees.md) les nomme, et leurs managers sont prévenus un par un ;
   - ce qui ne change pas : URL, routes, jetons `mpt_`, SDK 0.1.0.

   Le même jour, le `config.php` de la V1 est envoyé avec `service.message`, mode `normal` inchangé : la bannière annonce le créneau et la reconnexion obligatoire dès J-7, jusqu'au J0 ([6.1](006-01-preparation-de-la-v1.md), canaux de [1.7](001-07-strategie-de-bascule-et-communication.md)). Son effet est vérifié après le délai mesuré en 6.1.
2. **J-2, DNS, certificat et configuration** :
   - relever la zone : `dig +noall +answer api.mondomaine.fr A api.mondomaine.fr AAAA`. Noter `IP_OVH` et tout AAAA ;
   - passer le TTL de `api` (A et AAAA) à 300 s, puis le contrôler auprès d'un serveur faisant autorité : `dig +noall +answer api.mondomaine.fr A @$(dig +short NS mondomaine.fr | head -1)` ;
   - vérifier le lignage `api.mondomaine.fr` de [3.9](003-09-release-proxy-tls-et-preproduction.md) : `sudo certbot certificates --cert-name api.mondomaine.fr`, plus de 30 jours de validité ;
   - noter l'échéance du certificat d'OVH : `openssl s_client -connect IP_OVH:443 -servername api.mondomaine.fr </dev/null | openssl x509 -noout -enddate`. OVH ne le renouvellera plus une fois le DNS changé (à vérifier) : il doit tenir jusqu'à [6.7](006-07-retrait-d-ovh.md) ;
   - instance `amnesic-api` (secrets Podman de 3.9) :
     - `API_RELAY_TOKENS` reçoit `php-prod:<nouveau jeton>` et `contrat:<jeton>`, chacun tiré par `openssl rand -hex 32` ;
     - `contrat` est le jeton de relais **dédié** au projet `production` de la suite ([4.1](004-01-authentification-du-relais.md), point 8), jamais celui d'un vrai relais. Sa valeur est propre à la production, distincte de celle de la préproduction, et rangée seulement dans le secret Podman et dans un fichier `0600` de root sur le serveur du relais. La suite la reçoit par `CONTRACT_RELAY_TOKEN`, depuis l'environnement, et ne l'écrit nulle part. Il n'existe que le temps de la recette : de J-2 à la clôture (point 6) ;
     - limites égales au `config.php` de production relu à J-2 (comme au relevé de [1.5](001-05-corpus-mime-de-reference.md)), jamais aux défauts : `API_MAX_BODY_SIZE`, `API_MAX_ATTACHMENT_SIZE`, `API_TOKEN_RATE_LIMIT`, `API_MAX_AGE_DAYS` et `API_MAX_MESSAGES` (ces deux dernières comparées au manifeste par `import-v1`) ;
     - `API_RELAY_ALLOWED_IPS` reçoit l'adresse du relais telle que Phoenix la verra : en cas A, le réseau `mailpit` `10.89.25.0/24` (à confirmer à J-1) ; en cas B, l'IPv4 publique de la box, déjà dans `webhook.allowed_ips` ;
     - `API_DASHBOARD_BANNER` ([5.1](005-01-gabarit-design-system-et-securite.md)) : « Nouvelle version de l'API : reconnectez-vous. Un problème ? <canal de signalement> » ;
     - `PHX_HOST=api.mondomaine.fr` ;
   - préparer sans les activer :
     - `relay.env.phoenix`, copie de `/etc/mailpit/relay.env` avec le nouveau jeton et `RELAY_LABEL=php-prod` ;
     - le drop-in `mailpit-relay.container.d/api-phoenix.conf` avec `[Container] AddHost=api.mondomaine.fr:host-gateway` en cas A (version de Podman à vérifier, repli `IP_DU_SERVEUR`), ou `AddHost=api.mondomaine.fr:IP_DU_SERVEUR` en cas B. Les drop-ins `.container.d` de Quadlet sont à vérifier sur le Podman de Debian 13 ; repli : copie complète du `.container`, l'original étant rangé dans le kit de 6.3 ;
     - `RELAY_API_URL` reste `https://api.mondomaine.fr` : c'est le drop-in qui envoie le relais vers Phoenix avant le changement DNS ;
   - le `relay.env` V1 est rangé dans le kit de retour de [6.3](006-03-procedure-de-retour-arriere.md).
3. **J-1, go/no-go et rappel** : critères de [1.7](001-07-strategie-de-bascule-et-communication.md), plus la PR de [6.6](006-06-documentation-de-l-api-phoenix.md) relue, `status.php` à 0/0, le kit de 6.3 vérifié et le décideur nommé. Le chemin réseau du relais est contrôlé, instance de production démarrée le temps du contrôle :

   ```bash
   sudo podman run --rm --network mailpit --add-host api.mondomaine.fr:host-gateway \
     --entrypoint php localhost/mailpit-relay:latest -r '$c = curl_init("https://api.mondomaine.fr/v1/health");
     curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => "{}", CURLOPT_RETURNTRANSFER => true]);
     curl_exec($c); echo curl_getinfo($c, CURLINFO_RESPONSE_CODE), PHP_EOL;'
   ```

   On attend `401` : nom résolu, certificat valide, proxy traversé, IP acceptée, jeton absent. Un `403` se corrige avec la ligne `[ip-filter]` du journal ([3.2](003-02-https-en-tetes-et-ip-cliente.md)), puis on rejoue. En cas B, remplacer `host-gateway` par `IP_DU_SERVEUR`. Commande à vérifier sur l'image du relais.

   Le go donné, le rappel J-1 de 1.7 part (créneau, durée du gel, nouvelle IP). On relève aussi la ligne de base des `401` : lignes `[api-auth] jeton invalide` par jour dans `var/log/api.log` d'OVH, copié par FTP puis effacé (R1).
4. **J0, gel et bascule.** On commence au temps T0 :
   1. **Contrôles et repères** : `status.php` à 0/0. On note le `total` du jeton `mpt_` de l'organisation de test sur la V1 (`curl -s -H "Authorization: Bearer $JETON_TEST" 'https://api.mondomaine.fr/v1/messages?limit=1'`).
   2. **T0, gel** : `config.php` envoyé avec le mode `read-only` de [6.1](006-01-preparation-de-la-v1.md), la bannière V1 mise à jour (gel en cours) et `export.enabled = true`. On attend le délai d'effet mesuré en 6.1 (OPcache), puis on vérifie que `DELETE /v1/messages/{id}` renvoie `503` + `Retry-After`, qu'une écriture du Dashboard est refusée et qu'un `GET` répond encore.
   3. **Arrêt du relais PHP** : `sudo systemctl stop mailpit-relay`. Postfix continue de livrer à Mailpit, qui garde les mails. Pour suivre le stock en attente pendant le gel (`status.php` tourne dans le conteneur arrêté) :

      ```bash
      curl -s -G -u "$MPAUTH" --data-urlencode 'query=!tag:relayed !tag:relay-failed' \
        --data-urlencode limit=1 http://127.0.0.1:8025/api/v1/search | grep -oE '"messages_count":[0-9]*'
      ```

   4. **Reprise finale** ([6.2](006-02-reprise-des-donnees.md)) :
      - export final ([6.1](006-01-preparation-de-la-v1.md)), puis delta du miroir des pièces ;
      - contrôles bloquants, import, `fix-sequences.sql` ;
      - `verify-v1`, puis rapport de comptages, joint au journal ;
      - sauvegarde « configuration » lancée à la main ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)).

      **Seuil d'abandon** : si la reprise dépasse 1,5 fois la durée mesurée en 6.4, ou si un contrôle du point 5 échoue, le décideur abandonne avant le point 6. Phoenix est arrêté, la V1 revient en mode `normal`, et le relais redémarre, `relay.env` encore inchangé : il livre à OVH les mails gardés, sans rejeu. L'abandon est noté au journal et annoncé (1.7). Après le point 6, seul [6.3](006-03-procedure-de-retour-arriere.md) s'applique.
   5. **Démarrage de Phoenix** : `sudo systemctl start amnesic-api`. Contrôles avec `--resolve api.mondomaine.fr:443:IP_DU_SERVEUR` :
      - `/v1/inconnue` renvoie `404` JSON ;
      - HSTS est présent une seule fois ;
      - `POST` en `http://` renvoie `403` ;
      - `verify-v1 --http` ([6.2](006-02-reprise-des-donnees.md)) est identique ;
      - le `total` du jeton de test est égal au repère du point 1, moins les mails écartés par la rétention à l'import ;
      - un super administrateur se connecte au Dashboard avec son mot de passe V1, haché en `$2y$`. Le poste de l'exploitant passe par une entrée `/etc/hosts` provisoire, retirée ensuite.
   6. **Bascule du relais** :
      - `relay.env.phoenix` remplace `relay.env`, le drop-in `AddHost` est posé ;
      - `sudo systemctl daemon-reload && sudo systemctl start mailpit-relay` ;
      - contrôles :
        - la ligne de démarrage montre `API=https://api.mondomaine.fr` et les 4 premiers caractères du **nouveau** jeton ;
        - des lignes `mail … enregistré par l'API` apparaissent ;
        - le compteur Mailpit du point 3 retombe à 0 ;
        - aucun nouveau `relay-failed` ;
        - la page Statut, ouverte avec `--resolve`, montre `php-prod` « Connecté » ;
      - étape 5.3 de la Partie 8 : un mail relayé avant T0 est retagué. Phoenix répond doublon et le `total` ne bouge pas : l'ID repris fait foi ([D9](001-01-decisions-architecture.md) n'entre en jeu qu'au jalon 8).
   7. **V1 fermée**, avant le DNS : mode `closed` de 6.1, `export.enabled` gardé à `true` pour l'export de clôture. On vérifie que `curl --resolve api.mondomaine.fr:443:IP_OVH` reçoit `503` + `Retry-After` sur `GET /v1/messages`, `POST /v1/messages` et `/v1/app/signin`. Un client qui garde l'ancienne adresse ne lit donc jamais de données figées.
   8. **DNS** : A `api` vers `IP_DU_SERVEUR`, AAAA supprimé (pas d'IPv6 en V2.0, [3.9](003-09-release-proxy-tls-et-preproduction.md)), TTL gardé à 300 s. Contrôle auprès du serveur faisant autorité et de `@1.1.1.1`.
   9. **Ouverture** :
      - projet `production` de la suite de contrat ([1.4](001-04-suite-de-contrat-executable.md)), lancé dans un conteneur Node jetable sur le réseau `mailpit`, avec le même `--add-host` qu'au contrôle de J-1 (à vérifier) et le jeton `contrat` passé par `--env CONTRACT_RELAY_TOKEN` (nom seul : la valeur vient de l'environnement, jamais de la ligne de commande) ;
      - `sdk-e2e` contre `https://api.mondomaine.fr` ;
      - étapes 4.1, 4.1 bis (`curl --max-time 70 '…?wait=60'`), 4.2 et 4.5 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md), sur les adresses de l'organisation de test ;
      - fin du gel notée (durée réelle), PR de [6.6](006-06-documentation-de-l-api-phoenix.md) fusionnée, message de fin ([1.7](001-07-strategie-de-bascule-et-communication.md)). Ce message annonce aussi [6.7](006-07-retrait-d-ovh.md) pour la clôture de la fenêtre (R9).
   10. **Contrôle rouge ou déclencheur** de [1.7](001-07-strategie-de-bascule-et-communication.md) : le décideur déclenche [6.3](006-03-procedure-de-retour-arriere.md), sans improvisation.
5. **Observation de 7 jours** (R4). Aucun autre changement de production. Le Dashboard Phoenix reste ouvert en écriture : en cas de retour, `export-v1` de [6.3](006-03-procedure-de-retour-arriere.md) reporte la configuration créée pendant la fenêtre. Les contrôles ci-dessous sont faits chaque jour et notés au journal :

   | Contrôle | Mesure | Seuil |
   |---|---|---|
   | `5xx` applicatifs | `journalctl -u amnesic-api --since "<T0>" -p err` (priorité des erreurs Phoenix à vérifier, [3.1](003-01-projet-configuration-et-journal.md)) ; `awk '$5 >= 500'` sur le journal d'accès nginx, au format `amnesic` de [3.9](003-09-release-proxy-tls-et-preproduction.md) | aucun sans cause comprise. Les `503` rendus par nginx pendant un redémarrage (`$8`, statut de Phoenix, à `502` ou `504`) sont comptés à part |
   | `401` sur un jeton `mpt_` | lignes `[api-auth] jeton invalide` comptées ([4.6](004-06-jetons-et-portee.md)) et comparées à la ligne de base relevée à J-1 dans `var/log/api.log` d'OVH ; `401` du journal d'accès nginx regroupés par adresse cliente (`$1`) ; `last_used_at` des jetons utilisés en V1 dans les 7 jours avant T0 | pas plus de refus que la ligne de base, chaque nouvelle adresse expliquée ; `last_used_at` de ces jetons avance dans Phoenix. La ligne ne donne ni le jeton ni son indice (4.6, point 6) : le rapprochement reste indirect |
   | Relais | page Statut ; `status.php` ; `journalctl -u amnesic-api \| grep -E '\[(ip-filter\|auth)\]'` | `php-prod` connecté ; 0/0 hors rafale ; aucune ligne |
   | Mails | compteur Mailpit (J0, point 3) ; nouveaux `relay-failed` | 0 hors rafale ; aucun refus sans cause |
   | Mails relayés présents | ID des mails `tag:relayed` reçus par Mailpit depuis le contrôle précédent (depuis le point 6 du J0 au premier jour), cherchés dans `messages` par `public_id` | tous présents, hors mails supprimés entre-temps (`DELETE` du journal d'accès nginx, méthode en `$4`, ou rétention) |
   | Contrat | projet `production` et `sdk-e2e` | 100 % verts |
   | Rétention | `SELECT count(*), min(created_at) FROM messages;` | au plus `API_MAX_MESSAGES` ; plus ancien de moins de 7 jours et 15 minutes |
   | Base et sauvegarde | `journalctl -u amnesic-db-check --since "<T0>" \| grep WARN` ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) | aucune ligne |
   | Trafic résiduel sur OVH | journaux d'accès de l'hébergement, dans l'espace client (à vérifier) | en baisse ; clients persistants identifiés et prévenus |

6. **Clôture** :
   - critères de sortie du jalon cochés, sauf celui de [6.7](006-07-retrait-d-ovh.md) ;
   - dernier export V1 par l'outil de 6.1 : comptages et empreintes identiques à ceux de T0, ce qui prouve qu'aucune écriture n'a eu lieu après le gel. Puis `export.enabled = false`. Cet export est gardé, en `0600`, pour l'archive de [6.7](006-07-retrait-d-ovh.md) ;
   - TTL de `api` remis à 3600 s ;
   - en cas B, drop-in `AddHost` retiré, relais redémarré et livraison contrôlée. En cas A, il reste, comme pour la préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
   - `API_DASHBOARD_BANNER` et le jeton `contrat` retirés en un seul redémarrage, fichier du jeton effacé. Ce jeton n'existe plus ensuite : une recette qui rejoue le projet `production` (après chaque palier de [8.2](008-02-bascule-progressive-par-domaine.md)) en ajoute un neuf, puis le retire ;
   - étiquette `v2-jalon-6` (R6), message de clôture qui confirme [6.7](006-07-retrait-d-ovh.md).

## Comportements à préserver

| V1 | Après la bascule | Registre de [1.3](001-03-specification-du-contrat-v1.md) ou annonce |
|---|---|---|
| URL, `base_path`, routes, JSON, codes, textes d'erreur | Identiques | EC-01 à EC-08, EC-11, EC-13, EC-18, EC-19 et EC-24 à EC-29 deviennent visibles au J0 |
| Jetons `mpt_` et mots de passe | Valides sans action ([D3](001-01-decisions-architecture.md), [D17](001-01-decisions-architecture.md)) | — |
| Aucun mail perdu | Mailpit garde les mails pendant le gel, puis le relais les livre | — |
| Changement de jeton du relais avec une fenêtre de `401` | Jeton `php-prod` connu de Phoenix avant le relais : aucune fenêtre ([D23](001-01-decisions-architecture.md)) | Exploitation (README) |
| Sessions du Dashboard | Non reprises : reconnexion obligatoire, cookie `amnesic_session` | EC-24 ; annoncé (1.7) |
| IP et certificat de l'API | Nouvelle IP, nouveau certificat, même nom | Annoncé (1.7), hors registre |
| Écritures toujours acceptées | `503` + `Retry-After` pendant le gel, puis sur l'ancienne IP | Annoncé (1.7), temporaire |
| Rétention 7 jours / 4096, nettoyage après les requêtes du relais | Mêmes règles, ordonnanceur de [3.6](003-06-retention-et-maintenance.md) | Exploitation (README) |
| Page Statut, une seule série | Une série par relais, libellé `php-prod` ([5.9](005-09-utilisateurs-et-page-statut.md)) | EC-27 |

## Tests

- **Portés de la V1** (Partie 8, en production, au J0) : 1.5 (`301`, `403`, HSTS), 3.6 (page Statut), 4.1, 4.1 bis, 4.2 et 4.5 (trajet complet et `wait`), 5.3 (mail repris renvoyé, reconnu comme doublon).
- **Nouveaux** : chemin réseau du relais à J-1 ; contrôles `--resolve` et `verify-v1 --http` avant le repointage, seuil d'abandon compris ; projet `production` (jeton `contrat`) et `sdk-e2e`, au J0 puis chaque jour ; V1 en `503` sur l'ancienne IP ; export de clôture comparé à celui de T0 ; tableau d'observation.
- **Avant la production** : le même déroulé, chronométré, est la répétition générale de [6.4](006-04-recette-de-preproduction.md), abandon compris.

## Critères d'acceptation

- [ ] Le journal de bascule est complet, et la durée réelle du gel ne dépasse pas la durée annoncée.
- [ ] Les comptages de la reprise sont identiques ([6.2](006-02-reprise-des-donnees.md)), et l'export de clôture de la V1 est identique à celui de T0.
- [ ] Le compteur Mailpit des mails non relayés est revenu à 0 après le redémarrage du relais, sans nouveau `relay-failed`.
- [ ] Le projet `production` de la suite de contrat est vert à 100 % à travers le proxy ; `sdk-e2e` est vert contre la production.
- [ ] 7 jours sans `5xx` applicatif ni `401` inattendu sur un jeton `mpt_`.
- [ ] L'ancienne IP renvoie `503` + `Retry-After` sur toutes les routes jusqu'à [6.7](006-07-retrait-d-ovh.md).
- [ ] `dig` ne donne pour `api` qu'un A vers `IP_DU_SERVEUR`, sans AAAA. Le TTL est revenu à 3600 s à la clôture.
- [ ] `API_RELAY_TOKENS` ne contient ni l'ancien `webhook.token` ni, après la clôture, le jeton `contrat`.
- [ ] Étiquette `v2-jalon-6` posée, messages J-7, J0 et de clôture envoyés, [6.7](006-07-retrait-d-ovh.md) annoncé.

## Points d'attention

> ⚠️ Un AAAA oublié laisse les clients IPv6 sur OVH, qui ne répond plus que `503`. La zone doit être relevée à J-2.

- Certains clients gardent une adresse au-delà du TTL : JVM, runners de CI qui tournent longtemps. Le mode `closed` leur répond `503` + `Retry-After`, et les journaux d'OVH les révèlent.
- Un gel long avec beaucoup de mails peut atteindre la limite `MP_MAX_MESSAGES=4096` de Mailpit. Le compteur Mailpit du point 3 du J0 est surveillé.
- Les mails incomplets en V1 au moment du gel (pièces encore attendues) ne portent pas le tag `relayed` : le relais les reprend vers Phoenix, qui complète la ligne importée.
- Les mails `relay-failed` de la V1 (par exemple un `413` dû au proxy d'OVH) peuvent être relancés par [`retry-failed.php`](../../../relay/bin/retry-failed.php) une fois la bascule stable. La décision et les causes sont notées au journal.
- Si `API_TRUSTED_PROXIES` est faux, tous les utilisateurs du Dashboard partagent l'adresse du proxy, ce qui peut causer un bannissement collectif. Les premières lignes `[signin]` doivent montrer des adresses réelles ([3.2](003-02-https-en-tetes-et-ip-cliente.md)).
- Le certificat d'OVH n'est plus renouvelé après le changement DNS (à vérifier). S'il expire avant [6.7](006-07-retrait-d-ovh.md), les clients retardataires voient une erreur TLS au lieu du `503`.
