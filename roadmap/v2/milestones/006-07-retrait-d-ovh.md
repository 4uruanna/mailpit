# Étape 6.7 — Retrait d'OVH

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.5](006-05-bascule-de-production.md) (fenêtre close, critères de sortie cochés), [6.6](006-06-documentation-de-l-api-phoenix.md), [1.7](001-07-strategie-de-bascule-et-communication.md) (R9), [2.5 — Sauvegardes hors de la maison](002-05-sauvegardes-hors-de-la-maison.md) · **Taille** : S

## Objectif

OVH Perso n'héberge plus rien ([D4](001-01-decisions-architecture.md)) : ni fichiers de l'API V1, ni base, ni multisite, ni tâche planifiée, ni accès dédié ; l'offre est résiliée si elle ne sert à rien d'autre. Chez OVH ne restent que le domaine et la zone DNS. Les copies de travail de la reprise sont effacées de la machine. L'ancien jeton du relais ne vaut plus rien nulle part. Il reste une seule archive : les données de configuration de la V1, chiffrées, hors de la maison, avec une date de destruction écrite. C'est le point de non-retour du jalon 6 : aucun retour vers OVH n'est possible ensuite.

## Existant V1

- **Fichiers chez OVH**, envoyés par FTP ([README, étape 3](../../../api/README.md#3-envoyer-en-ftp)) : le dossier `api/`, avec `config.php` (qui contient `db.password` et `webhook.token`), `vendor/`, `var/messages/` (les pièces jointes), `var/log/api.log` et `api.log.1` (IP, identifiants, chemins), `.ovhconfig` et les `.htaccess`.
- **Base MySQL mutualisée** (`xxxxxx.mysql.db`, [`config.example.php`](../../../api/config.example.php)) : 17 tables `mailpit_*` ([`schema.sql`](../../../api/sql/schema.sql)), avec les hachés bcrypt `$2y$`, les empreintes SHA-256 des jetons, les mails et les bannissements. Elle n'est en principe joignable que depuis l'hébergement (inventaire 01, risque 1, à vérifier).
- **Multisite** `api.amnesic.dev`, avec son certificat SSL d'OVH ([étape 4](../../../api/README.md#4-brancher-le-domaine-apiamnesicdev)). Tâche planifiée facultative `api/bin/cleanup.php` ([Rétention](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus)).
- **Nettoyage V1 à l'arrêt** : il n'est lancé qu'après une requête du relais. Les mails restés chez OVH dépassent donc les 7 jours promis : c'est une raison de ne pas tarder.
- **État après [6.5](006-05-bascule-de-production.md)** : V1 en mode `closed` (`503`), plus aucun appel du relais ; A `api` vers `IP_DU_SERVEUR` (la box), TTL revenu à 3600 s ; export de clôture identique à celui de T0.
- **Copies sur la machine et sur le poste de l'exploitant** : exports et miroir des pièces de [6.1](006-01-preparation-de-la-v1.md) et [6.2](006-02-reprise-des-donnees.md), qui contiennent des mails ; kit de retour de [6.3](006-03-procedure-de-retour-arriere.md) (`relay.env` V1 avec l'ancien jeton, `config.php` avec l'accès MySQL) ; minuteur `amnesic-retour-check` de 6.3.
- **Sauvegardes** ([D26](001-01-decisions-architecture.md), [2.5](002-05-sauvegardes-hors-de-la-maison.md)) : `amnesic-backup`, deux jeux « configuration » et « secrets », chiffrés vers une clé publique et envoyés hors de la maison ; les mails et les pièces ne sont jamais sauvegardés. Les jeux « secrets » d'avant le J0 contiennent l'ancien `relay.env` (`/etc/mailpit`).
- **Points de non-retour** : annoncés 7 jours avant, jamais pendant une fenêtre ouverte (R9 de [1.7](001-07-strategie-de-bascule-et-communication.md)).

## Travail à réaliser

1. **Préalables**, notés au journal de bascule :
   - fenêtre de 6.5 close et critères de sortie du jalon cochés, sauf celui de cette étape ;
   - retrait annoncé depuis au moins 7 jours (message J0 de 6.5) ; aucune autre fenêtre ouverte ;
   - PR de 6.6 fusionnée ;
   - journaux d'accès OVH des 48 dernières heures : seulement des `503` de clients déjà prévenus ;
   - décision « go retrait » prise par l'exploitant.
2. **Archive finale** :
   - **contenu** : les tables de configuration de l'export de clôture ([6.5](006-05-bascule-de-production.md)), avec leur `manifest.json` (`mailpit_users`, `_organizations`, `_organization_domains`, `_organization_members`, `_teams`, `_team_members`, `_lists`, `_list_addresses`, `_list_subscribers`, `_tokens`, `_login_blocks`) ; `schema.sql` et la liste des migrations appliquées ; le rapport de reprise de [6.2](006-02-reprise-des-donnees.md) et le journal de bascule ;
   - **exclus** : mails, pièces, destinataires, dossier des pièces, pings, tentatives, `token_refill`, journaux, `config.php`. Les mails ont dépassé la rétention, et les secrets sont révoqués plus bas ;
   - **chiffrement** : mêmes destinataires que `amnesic-backup` ([2.5](002-05-sauvegardes-hors-de-la-maison.md), point 6) : `tar -c … | age -R /etc/amnesic/backup.age.pub > <nom>.tar.age`, soit la clé de l'exploitant et la clé de secours (repli `gpg` vers les deux mêmes clés). La clé privée n'est jamais sur la machine ;
   - **rangement** : à la destination hors de la maison des sauvegardes de 2.5, dans un dossier à part. Le nom de fichier porte la date de destruction ; `sha256sum` est noté au journal ;
   - **durée proposée : 90 jours**, assez pour découvrir un défaut de reprise signalé tard, sans garder trop longtemps des hachés. La décision est écrite au journal. La suppression à l'échéance est faite à la main, sur rappel noté au journal : l'élagage de `amnesic-backup` ne touche que ses archives `configuration-*` et `secrets-*`, jamais ce dossier à part ([2.5](002-05-sauvegardes-hors-de-la-maison.md), point 4, testé par un fichier témoin) ;
   - **vérification avant toute suppression** : déchiffrer sur la machine qui détient la clé, puis, pour chaque `<table>.jsonl`, comparer `sha256sum` au SHA-256 du manifeste et `wc -l` à son `rows`. Ces comptages doivent être égaux au rapport de 6.2. L'archive est un export JSON Lines, pas un dump SQL : il n'y a rien à importer.
3. **Effacement chez OVH**, dans cet ordre :
   1. supprimer la tâche planifiée `api/bin/cleanup.php`, si elle existe (désactivée à J-2 de 6.5) ;
   2. retirer `api.amnesic.dev` du multisite **sans laisser OVH modifier la zone DNS** : l'option est à décocher (à vérifier). Le certificat SSL d'OVH part avec ;
   3. supprimer les fichiers : `lftp -u UTILISATEUR_FTP HOTE_FTP -e 'rm -r api; cls; bye'`. Le listing ne doit plus montrer `api/` ;
   4. supprimer la base dans l'espace client (Hébergements → Bases de données). Sur l'offre mutualisée, son utilisateur disparaît avec elle (à vérifier). Si la base sert aussi à autre chose, supprimer seulement les tables `mailpit_*` dans phpMyAdmin, puis changer le mot de passe de l'utilisateur ;
   5. accès : supprimer l'utilisateur FTP dédié créé en 6.1, s'il existe ; changer le mot de passe FTP principal, et celui de SSH si l'offre en a un ;
   6. **résiliation de l'hébergement OVH Perso**, par son titulaire, après vérification de `www/` et des autres multisites : plus rien du projet n'y vit ([D4](001-01-decisions-architecture.md)). S'il porte un autre site sans lien avec le projet, il est gardé, vidé de l'API, et c'est noté au journal. Le domaine et la zone DNS ne sont **pas** résiliés ;
   7. relever la durée de conservation des sauvegardes automatiques d'OVH, fichiers et base (à vérifier), et noter au journal la date où leurs dernières copies auront disparu.
4. **Effacement sur la machine** :
   - supprimer, sur la machine et sur le poste de l'exploitant, les exports, le miroir des pièces et les rapports intermédiaires de 6.1 et 6.2 ; seule l'archive du point 2 reste ;
   - détruire le kit de retour de 6.3, arrêter et retirer le minuteur `amnesic-retour-check`, marquer la procédure de 6.3 « caduque » dans le README de `v2/api` ; l'instance V1 de répétition et son conteneur `mysql:8.4` sont retirés de la préproduction, volumes compris ;
   - **ancien jeton du relais** : calculer `printf %s "$ANCIEN" | sha256sum`, soit le format de `token_hash` (SHA-256 en hexadécimal minuscule, [3.4](003-04-schema-postgresql.md)), et vérifier que cette empreinte n'est pas dans `SELECT label, token_hash FROM relay_tokens WHERE removed_at IS NULL;` ; vérifier que `API_RELAY_TOKENS` ne contient que `php-prod` ; effacer la variable `ANCIEN`. Les anciens jeux « secrets » de 2.5 contiennent encore ce jeton, qui ne donne plus accès à rien : c'est noté, sans autre action.
5. **DNS** :
   - retirer les enregistrements propres au multisite OVH, s'il y en a (par exemple un TXT de contrôle, à vérifier) ;
   - `dig +short A api.mondomaine.fr` doit donner `IP_DU_SERVEUR`, et `dig +short AAAA api.mondomaine.fr` rien ;
   - la zone, le domaine et le jeton OVH de Certbot (`/root/.secrets/ovh.ini`) **restent** : ils servent aux MX et aux certificats DNS-01 de `mail` et d'`api`.
6. **Documentation et communication** :
   - le bandeau de `api/README.md` reçoit une ligne : « L'hébergement OVH de la V1 est retiré. » ;
   - le README de `v2/api` retire la mention « OVH en secours » ;
   - message de fin aux publics A1 à A4 ;
   - journal : ce qui a été effacé ou résilié, quand, par qui, avec les preuves (listing FTP, liste des bases, des multisites et des offres, sans secret), plus l'empreinte et la date de destruction de l'archive.

## Comportements à préserver

| V1 | Après le retrait | Écart |
|---|---|---|
| `https://api.mondomaine.fr` servi | Inchangé : Phoenix, sur la machine | — |
| Ancienne IP : `503` + `Retry-After` | Plus d'API à cette adresse : page d'OVH ou erreur TLS | Voulu. Le TTL a expiré depuis plus de 7 jours |
| Retour vers OVH possible pendant la fenêtre | Impossible | Point de non-retour annoncé (R9) |
| Mails supprimés après 7 jours | Plus aucun mail V1 conservé ; seule la configuration est archivée, chiffrée et datée | Renforcé ([D26](001-01-decisions-architecture.md)) |
| Zone DNS et domaine chez OVH | Inchangés | — |
| Code V1 dans le dépôt | Inchangé jusqu'à [10.4](010-04-retrait-du-code-v1.md) | — |

## Tests

- **Avant la suppression** : déchiffrement de l'archive, empreintes et nombres de lignes conformes au manifeste, comptages égaux au rapport de [6.2](006-02-reprise-des-donnees.md).
- **Après la suppression** :
  - listing FTP sans `api/` ; espace client sans la base, ni le multisite, ni la tâche planifiée, ni l'offre si elle est résiliée ;
  - `curl --resolve api.mondomaine.fr:443:IP_OVH https://api.mondomaine.fr/v1/messages` ne renvoie plus le `503` JSON de la V1 ;
  - recherche, sur la machine et sur le poste de l'exploitant, des dossiers de travail de 6.1 et 6.2 : aucun résultat ; `systemctl list-timers` sans `amnesic-retour-check`.
- **Non-régression** (R7 : sans la suite, dont le jeton `contrat` a été retiré à la clôture de [6.5](006-05-bascule-de-production.md)) : un mail envoyé par `swaks` (sonde sans contenu imposé) à une adresse de l'organisation de test, par le MX, est lu par `GET /v1/messages?wait=60` avec son jeton `mpt_` ; relais `php-prod` « Connecté » sur la page Statut ; `dig` conforme au point 5 ; renouvellement `certbot renew --dry-run` réussi pour `api.mondomaine.fr`.

## Critères d'acceptation

- [ ] L'archive est hors de la maison, déchiffrable, conforme à son manifeste, avec son empreinte et sa date de destruction notées.
- [ ] Chez OVH, plus de fichiers `api/`, de base, de multisite, de tâche planifiée ni d'accès FTP dédié ; l'hébergement est résilié, ou gardé pour un autre usage noté, mot de passe FTP principal changé.
- [ ] La durée de conservation des sauvegardes d'OVH est notée, avec la date où elles auront disparu.
- [ ] Les exports, le miroir, le kit de retour, le minuteur `amnesic-retour-check` et l'instance V1 de répétition sont retirés ; la procédure de 6.3 est marquée caduque.
- [ ] L'empreinte de l'ancien jeton du relais est absente de `relay_tokens`, et `API_RELAY_TOKENS` ne contient que `php-prod`.
- [ ] Le `dig` de `api` est conforme ; la zone, le domaine et `ovh.ini` sont intacts.
- [ ] Après le retrait, le mail de non-régression est lu par `wait` et le relais est connecté.
- [ ] Bandeau mis à jour, message envoyé, journal signé.

## Points d'attention

> ⚠️ Le retrait du multisite, ou la résiliation de l'offre, peut proposer de modifier la zone DNS (à vérifier). Accepté, il pourrait supprimer l'A `api`, qui pointe désormais vers la box : ce serait une coupure. Il faut vérifier `dig` juste après.

- Tout ici est irréversible. L'archive est vérifiée **avant** la moindre suppression, et la base est supprimée en dernier chez OVH, avant la résiliation.
- Les sauvegardes et les journaux d'accès gardés par OVH échappent à notre contrôle (durées à vérifier). L'effacement n'est complet qu'à leur échéance, et le journal le dit.
- L'archive contient des hachés bcrypt de coût 12 : un mot de passe faible reste attaquable hors ligne. Elle reste chiffrée, et sa date de destruction est tenue.
- Ne pas résilier le domaine ni la zone DNS avec l'hébergement : MX, enregistrement A `mail`, A `api` et Certbot en dépendent.
- Si un utilisateur signale, après le retrait, une donnée manquante (liste, jeton), on la recherche dans l'archive et on la ressaisit dans le Dashboard Phoenix. On ne réimporte jamais l'archive.
