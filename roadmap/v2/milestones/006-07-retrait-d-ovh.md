# Étape 6.7 — Retrait d'OVH

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.5](006-05-bascule-de-production.md) (fenêtre close, critères de sortie cochés), [6.6](006-06-documentation-de-l-api-phoenix.md), [1.7](001-07-strategie-de-bascule-et-communication.md) (R9) · **Taille** : S

## Objectif

Plus rien de l'API V1 ne reste chez OVH : ni fichiers, ni base, ni multisite, ni tâche planifiée, ni accès dédié. Les copies de travail de la reprise sont effacées. L'ancien jeton du relais ne vaut plus rien nulle part. Il reste une seule archive : les données de configuration de la V1, chiffrées, hors du serveur, avec une date de destruction écrite. C'est le point de non-retour du jalon 6 : aucun retour vers OVH n'est possible ensuite.

## Existant V1

- **Fichiers chez OVH**, envoyés par FTP ([README, étape 3](../../../api/README.md#3-envoyer-en-ftp)) : le dossier `api/`, avec :
  - `config.php`, qui contient `db.password` et `webhook.token` ;
  - `vendor/` ;
  - `var/messages/` : les pièces jointes ;
  - `var/log/api.log` et `api.log.1` : IP, identifiants, chemins ;
  - `.ovhconfig` et les `.htaccess`.
- **Base MySQL mutualisée** (`xxxxxx.mysql.db`, [`config.example.php`](../../../api/config.example.php)) : 17 tables `mailpit_*` ([`schema.sql`](../../../api/sql/schema.sql)), avec les hachés bcrypt `$2y$`, les empreintes SHA-256 des jetons, les mails et les bannissements. Elle n'est en principe joignable que depuis l'hébergement (inventaire 01, risque 1, à vérifier).
- **Multisite** `api.amnesic.dev`, avec son certificat SSL d'OVH ([étape 4](../../../api/README.md#4-brancher-le-domaine-apiamnesicdev)). Tâche planifiée facultative `api/bin/cleanup.php` ([Rétention](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus)).
- **État après [6.5](006-05-bascule-de-production.md)** :
  - V1 en mode `closed` (`503`), plus aucun appel du relais ;
  - A `api` vers le nouvel hôte, TTL revenu à 3600 s ;
  - export de clôture identique à celui de T0.
- **Nettoyage V1 à l'arrêt** : il n'est lancé qu'après une requête du relais ([README](../../../api/README.md#rétention--7-jours-et-4096-mails-au-plus)). Les mails restés chez OVH dépassent donc les 7 jours promis : c'est une raison de ne pas tarder.
- **Copies hors d'OVH** :
  - exports et miroir des pièces de [6.1](006-01-preparation-de-la-v1.md) et [6.2](006-02-reprise-des-donnees.md), qui contiennent des mails ;
  - kit de retour de [6.3](006-03-procedure-de-retour-arriere.md) : `relay.env` V1 avec l'ancien jeton, outil d'export inverse, accès MySQL ;
  - archives chiffrées des secrets du serveur de mails ([2.12](002-12-bascule-documentation-et-observation.md)), qui contiennent l'ancien `relay.env` (`/etc/mailpit`).
- **Sauvegardes ([D26](001-01-decisions-architecture.md), [3.8](003-08-serveur-postgresql-et-sauvegardes.md))** : deux jeux, « configuration » et « secrets », chiffrés et gardés hors du serveur ; les mails et les pièces ne sont jamais sauvegardés.
- **Points de non-retour** : annoncés 7 jours avant, jamais pendant une fenêtre ouverte (R9 de [1.7](001-07-strategie-de-bascule-et-communication.md)).

## Travail à réaliser

1. **Préalables**, notés au journal de bascule :
   - fenêtre de 6.5 close et critères de sortie du jalon cochés, sauf celui de cette étape ;
   - retrait annoncé depuis au moins 7 jours (message J0 de 6.5) ;
   - aucune autre fenêtre ouverte ;
   - PR de 6.6 fusionnée ;
   - journaux d'accès OVH des 48 dernières heures : seulement des `503` de clients déjà prévenus ;
   - décision « go retrait » prise par le décideur nommé.
2. **Archive finale** :
   - **Contenu** :
     - les tables de configuration de l'export de clôture ([6.5](006-05-bascule-de-production.md)), avec leur `manifest.json` : `mailpit_users`, `_organizations`, `_organization_domains`, `_organization_members`, `_teams`, `_team_members`, `_lists`, `_list_addresses`, `_list_subscribers`, `_tokens`, `_login_blocks` ;
     - `schema.sql` et la liste des migrations appliquées ;
     - le rapport de reprise de [6.2](006-02-reprise-des-donnees.md) et le journal de bascule.
   - **Exclus** : mails, pièces, destinataires, `var/messages/`, pings, tentatives, `token_refill`, journaux, `config.php`. Les mails ont dépassé la rétention, et les secrets sont révoqués plus bas.
   - **Chiffrement** : même outil (`age` ou `gpg`) et même clé publique que [3.8](003-08-serveur-postgresql-et-sauvegardes.md), par exemple `tar -c … | age -r <clé publique> > <nom>.tar.age`. La clé privée n'est jamais sur le serveur.
   - **Rangement** : à la destination des sauvegardes de 3.8, dans un dossier à part. Le nom de fichier porte la date de destruction. `sha256sum` est noté au journal.
   - **Durée proposée : 90 jours**, assez pour découvrir un défaut de reprise signalé tard, sans garder trop longtemps des hachés. La décision est écrite au journal. La suppression à l'échéance est faite à la main, sur rappel noté au journal : l'élagage du script de 3.8 ne compte que ses propres archives (à vérifier).
   - **Vérification avant toute suppression** : déchiffrer sur la machine qui détient la clé, puis, pour chaque `<table>.jsonl`, comparer `sha256sum` au SHA-256 du manifeste et `wc -l` à son `rows`. Ces comptages doivent être égaux au rapport de 6.2. L'archive est un export JSON Lines, pas un dump SQL : il n'y a rien à importer.
3. **Effacement chez OVH**, dans cet ordre :
   1. supprimer la tâche planifiée `api/bin/cleanup.php`, si elle existe ;
   2. retirer `api.amnesic.dev` du multisite **sans laisser OVH modifier la zone DNS** : l'option est à décocher (à vérifier). Le certificat SSL d'OVH part avec ;
   3. supprimer les fichiers : `lftp -u UTILISATEUR_FTP HOTE_FTP -e 'rm -r api; cls; bye'`. Le listing ne doit plus montrer `api/` ;
   4. supprimer la base dans l'espace client (Hébergements → Bases de données). Sur l'offre mutualisée, son utilisateur disparaît avec elle (à vérifier). Si la base sert aussi à autre chose, supprimer seulement les tables `mailpit_*` dans phpMyAdmin, puis changer le mot de passe de l'utilisateur ;
   5. accès :
      - supprimer l'utilisateur FTP dédié créé en 6.1, s'il existe ;
      - changer le mot de passe FTP principal, et celui de SSH si l'offre en a un ;
      - si l'hébergement ne servait qu'à l'API, sa résiliation est décidée par son titulaire, après vérification de `www/` et des autres multisites ;
   6. relever la durée de conservation des sauvegardes automatiques d'OVH, fichiers et base (à vérifier). Noter au journal la date où leurs dernières copies auront disparu.
4. **Effacement côté V2** :
   - supprimer, sur le serveur de l'API et sur le poste de l'exploitant, les exports, le miroir des pièces et les rapports intermédiaires de 6.1 et 6.2. Seule l'archive du point 2 reste ;
   - détruire le kit de retour de 6.3 et marquer la procédure de 6.3 « caduque » dans le README de `v2/api` ;
   - **ancien jeton du relais** :
     - calculer `printf %s "$ANCIEN" | sha256sum`, soit le format de `token_hash` (SHA-256 en hexadécimal minuscule, [3.4](003-04-schema-postgresql.md)), et vérifier que cette empreinte n'est pas dans `SELECT label, token_hash FROM relay_tokens WHERE removed_at IS NULL;` ([3.4](003-04-schema-postgresql.md)) ;
     - vérifier que `API_RELAY_TOKENS` ne contient que `php-prod` ;
     - effacer la variable `ANCIEN`.

     Les anciennes archives de 2.12 contiennent encore ce jeton, qui ne donne plus accès à rien : c'est noté, sans autre action.
5. **DNS** :
   - retirer les enregistrements propres au multisite OVH, s'il y en a (par exemple un TXT de contrôle, à vérifier) ;
   - `dig +short A api.mondomaine.fr` doit donner `IP_DU_SERVEUR`, et `dig +short AAAA api.mondomaine.fr` rien ;
   - la zone, le domaine et le jeton OVH de Certbot (`/root/.secrets/ovh.ini`) **restent** : ils servent aux MX et aux certificats DNS-01.
6. **Documentation et communication** :
   - le bandeau de `api/README.md` reçoit une ligne : « L'hébergement OVH de la V1 est retiré. » ;
   - le README de `v2/api` retire la mention « OVH en secours » ;
   - message de fin aux publics A1 à A4 ;
   - journal : ce qui a été effacé, quand, par qui, avec les preuves (listing FTP, liste des bases et des multisites, sans secret), plus l'empreinte et la date de destruction de l'archive.

## Comportements à préserver

| V1 | Après le retrait | Écart |
|---|---|---|
| `https://api.mondomaine.fr` servi | Inchangé : Phoenix | — |
| Ancienne IP : `503` + `Retry-After` | Plus d'API à cette adresse : page d'OVH ou erreur TLS | Voulu. Le TTL a expiré depuis plus de 7 jours |
| Retour vers OVH possible pendant la fenêtre | Impossible | Point de non-retour annoncé (R9) |
| Mails supprimés après 7 jours | Plus aucun mail V1 conservé ; seule la configuration est archivée, chiffrée et datée | Renforcé ([D26](001-01-decisions-architecture.md)) |
| Code V1 dans le dépôt | Inchangé jusqu'à [9.4](009-04-retrait-du-code-v1.md) | — |

## Tests

- **Avant la suppression** : déchiffrement de l'archive, empreintes et nombres de lignes conformes au manifeste, comptages égaux au rapport de [6.2](006-02-reprise-des-donnees.md).
- **Après la suppression** :
  - listing FTP sans `api/` ; espace client sans la base, ni le multisite, ni la tâche planifiée ;
  - `curl --resolve api.mondomaine.fr:443:IP_OVH https://api.mondomaine.fr/v1/messages` ne renvoie plus le `503` JSON de la V1 ;
  - recherche, sur le serveur et sur le poste de l'exploitant, des dossiers de travail de 6.1 et 6.2 : aucun résultat.
- **Non-régression** : un mail envoyé par `swaks` (sonde sans contenu imposé) à une adresse de l'organisation de test est lu par `GET /v1/messages?wait=60` avec son jeton `mpt_` ; relais `php-prod` « Connecté » sur la page Statut ; `dig` conforme au point 5. Le projet `production` de la suite ([1.4](001-04-suite-de-contrat-executable.md)) n'est pas rejoué : son jeton `contrat` a été retiré à la clôture de [6.5](006-05-bascule-de-production.md).

## Critères d'acceptation

- [ ] L'archive est hors du serveur, déchiffrable, conforme à son manifeste, avec son empreinte et sa date de destruction notées.
- [ ] Chez OVH, plus de fichiers `api/`, de base, de multisite, de tâche planifiée ni d'accès FTP dédié. Le mot de passe FTP principal est changé, ou l'hébergement est résilié.
- [ ] La durée de conservation des sauvegardes d'OVH est notée, avec la date où elles auront disparu.
- [ ] Les exports, le miroir et le kit de retour sont effacés ; la procédure de 6.3 est marquée caduque.
- [ ] L'empreinte de l'ancien jeton du relais est absente de `relay_tokens`, et `API_RELAY_TOKENS` ne contient que `php-prod`.
- [ ] Le `dig` de `api` est conforme ; la zone, le domaine et `ovh.ini` sont intacts.
- [ ] Après le retrait, le mail de non-régression est lu par `wait` et le relais est connecté.
- [ ] Bandeau mis à jour, message envoyé, journal signé.

## Points d'attention

> ⚠️ Le retrait du multisite peut proposer de modifier la zone DNS (à vérifier). Accepté, il pourrait supprimer l'A `api`, qui pointe désormais vers Phoenix : ce serait une coupure. Il faut vérifier `dig` juste après.

- Tout ici est irréversible. L'archive est vérifiée **avant** la moindre suppression, et la base est supprimée en dernier chez OVH.
- Les sauvegardes et les journaux d'accès gardés par OVH échappent à notre contrôle (durées à vérifier). L'effacement n'est complet qu'à leur échéance, et le journal le dit.
- L'archive contient des hachés bcrypt de coût 12 : un mot de passe faible reste attaquable hors ligne. Elle reste chiffrée, et sa date de destruction est tenue.
- Ne pas résilier le domaine ni la zone DNS avec l'hébergement : MX, enregistrement A `mail` et Certbot en dépendent.
- Si un utilisateur signale, après le retrait, une donnée manquante (liste, jeton), on la recherche dans l'archive et on la ressaisit dans le Dashboard Phoenix. On ne réimporte jamais l'archive.
