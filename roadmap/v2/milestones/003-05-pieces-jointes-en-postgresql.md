# Étape 3.5 — Pièces jointes en PostgreSQL

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md), [3.4 — Schéma PostgreSQL](003-04-schema-postgresql.md) (table `part_contents`), essai E3 de [1.2](001-02-essais-de-faisabilite.md) · **Taille** : M

## Objectif

Le contenu des pièces jointes est rangé dans PostgreSQL, en `bytea`, dans la table `part_contents` de [3.4](003-04-schema-postgresql.md) ([D24](001-01-decisions-architecture.md)). Un seul module, `Amnesic.PartStore`, l'écrit et le lit :
- il lit le corps par blocs de 1 Mio et calcule taille et SHA-256 au fil de l'eau, en s'arrêtant dès la limite dépassée ;
- il n'écrit qu'un contenu dont l'empreinte égale `X-Content-SHA256` ;
- il écrit le contenu et marque la pièce `stored` dans une seule transaction, validée avant la réponse ;
- il rend le contenu pour le téléchargement et les images intégrées du Dashboard.

L'API n'écrit plus aucun fichier : ni dossier de stockage, ni fichier temporaire, ni orphelin à nettoyer. Les routes ([004-04](004-04-reception-des-pieces.md), [005-05](005-05-accueil-et-mails.md)) et la reprise ([006-02](006-02-reprise-des-donnees.md)) n'ont plus qu'à l'appeler.

## Existant V1

[`api/src/Persistence/FileStore.php`](../../../api/src/Persistence/FileStore.php) et [`UploadPartAction.php`](../../../api/src/Action/UploadPartAction.php) (FS-01 à FS-05, DAT-PART-01 à DAT-PART-08 de l'inventaire 04) :
- **Fichiers** : `<storage_dir>/<ID>/part-<PartID>`, dossiers en `0700`, temporaires `.upload-<16 hex>` ; le nom d'origine n'est qu'en base. Défaut `api/var/messages`, protégé par [`api/var/.htaccess`](../../../api/var/.htaccess) (`Require all denied`, HOST-04). Le même dossier porte `.maintenance` (date du dernier nettoyage et verrou `flock`).
- **Réception** (`receive`) : copie par blocs de 1 Mio dans un temporaire exclusif, taille et SHA-256 calculées au passage ; au-delà de `max_attachment_size` (8 Mio par défaut), temporaire supprimé et `413 {"error":"contenu au-delà de la limite (N octets)"}`. Un `Content-Length` annoncé trop grand est refusé avant toute lecture.
- **Empreinte** : `X-Content-SHA256` comparé en temps constant (`hash_equals`) ; différent → temporaire jeté, ligne `[parts] <ID>/<PartID> : empreinte différente (contenu abîmé en route ?)` et `422` (DAT-PART-03).
- **Durabilité** : fichier forcé sur le disque, puis renommé à sa place, en remplaçant un fichier existant ; ensuite seulement, `markPartStored` (transaction) verrouille la ligne du mail (`SELECT … FOR UPDATE`) et passe la pièce en `stored` avec `size`, `sha256`, `storage_path` et `stored_at` (DAT-PART-04).
- **Mail disparu pendant l'envoi** : la mise à jour ne touche aucune ligne, le fichier posé est effacé, ligne `[parts] … mail supprimé pendant l'envoi de la pièce` et `404`.
- **Ordre** : fichier avant la base ; un plantage entre les deux laisse un fichier orphelin, nettoyé après 1 h (DAT-PART-06), et une pièce `pending` que le relais renvoie.
- **Lecture** : seul le Dashboard lit les pièces : téléchargement (`MessagesController::download`, en-têtes de DAT-PART-07) et images intégrées en `data:` base64 (DAT-PART-08). Aucune route `/v1` ne sert le contenu d'une pièce.
- **Suppression** : chaque suppression de mail (routes `DELETE`, Dashboard, `prune`, nettoyage) efface aussi le dossier ; un échec laisse un orphelin pour le nettoyage.
- **Tests V1** : aucun test dédié ; couverture par [`RelayRoutesTest`](../../../api/tests/Http/RelayRoutesTest.php) et [`MaintenanceTest`](../../../api/tests/Integration/MaintenanceTest.php).

## Travail à réaliser

1. **Module `Amnesic.PartStore`** (`lib/amnesic/part_store.ex`) : seul module qui lit ou écrit `part_contents` et le schéma `Amnesic.Messages.PartContent` de [3.4](003-04-schema-postgresql.md). Sans état, sans configuration propre : la limite vient de `API_MAX_ATTACHMENT_SIZE` ([3.1](003-01-projet-configuration-et-journal.md)).
2. **`receive(reader, max_bytes)`** : le lecteur est une fonction qui rend des blocs, branchée par [004-04](004-04-reception-des-pieces.md) sur `Plug.Conn.read_body/2` par blocs de 1 Mio.
   - Empreinte par `:crypto.hash_init(:sha256)` et `:crypto.hash_update/2`, taille comptée bloc par bloc.
   - Dès que la taille dépasse `max_bytes` : arrêt de la lecture et `{:error, :too_large}`, sans rien garder.
   - Erreur du lecteur (`{:error, :timeout}`, connexion fermée) → `{:error, raison}`, rien n'est écrit.
   - Succès → `{:ok, %Upload{data: iodata, size: n, sha256: hex}}`. Le contenu reste en mémoire, borné par `max_bytes` : une pièce fait au plus `API_MAX_ATTACHMENT_SIZE` (8 Mio par défaut, plus bas en production, valeur relevée en [1.5](001-05-corpus-mime-de-reference.md)).
3. **`put(message_pk, part_id, upload, expected_sha256, on_stored)`** :
   - compare d'abord l'empreinte en temps constant (`Plug.Crypto.secure_compare/2`) : différente → `{:error, :sha256_mismatch}`, aucune transaction ouverte, rien d'écrit ;
   - puis, dans une seule transaction : `SELECT … FROM messages WHERE id = $1 FOR UPDATE` (comme `markPartStored`) ; mise à jour de la pièce (`status = 'stored'`, `size`, `sha256`, `stored_at` par `Amnesic.Clock`) ; `INSERT INTO part_contents (id, data) … ON CONFLICT (id) DO UPDATE SET data = EXCLUDED.data`, qui remplace un contenu existant comme le renommage V1 ;
   - mail ou pièce disparus (aucune ligne) → annulation et `{:error, :gone}` : rien ne reste, rien à effacer ;
   - `on_stored` est appelé dans la même transaction : [004-04](004-04-reception-des-pieces.md) y recalcule la complétude du mail (DAT-MSG-11) ;
   - la transaction est courte : le corps est déjà lu, aucune lecture réseau ne la tient ouverte. La validation est durable (`synchronous_commit` à `on`, défaut gardé en [2.4](002-04-serveur-postgresql.md)) avant que la route réponde.
4. **`read(part)`** : rend `{:ok, binaire, taille}` pour une pièce `stored`, `:error` sinon. Il sert au téléchargement et aux images intégrées de [005-05](005-05-accueil-et-mails.md), dont les en-têtes restent ceux de DAT-PART-07. Si E3 montre qu'une lecture entière dépasse le budget de mémoire, `read_chunks(part, taille_de_bloc)` lit par `substring(data from $2 for $3)` et alimente `Plug.Conn.chunk/2` (efficace seulement avec `STORAGE EXTERNAL`, point 5).
5. **Stockage TOAST**, tranché par E3 de [1.2](001-02-essais-de-faisabilite.md) et posé dans la migration de [3.4](003-04-schema-postgresql.md) :
   - `STORAGE EXTERNAL` (sans compression) : les pièces sont souvent déjà compressées (images, PDF, archives), et `substring` lit alors sans tout décompresser ;
   - ou stockage par défaut avec `default_toast_compression = lz4` (à vérifier sur le paquet Debian) si la mesure montre un gain de place utile.
6. **Repli d'E3** : si la mémoire de la BEAM ou de PostgreSQL dépasse le budget pour une pièce de 8 Mio, `part_contents` devient une table de blocs de 1 Mio (`id`, `seq`, `data`), écrits dans la même transaction et relus dans l'ordre. L'interface de `Amnesic.PartStore` ne change pas.
7. **Suppression** : aucune fonction. Supprimer un mail (routes de [004-08](004-08-routes-developpeurs.md), Dashboard, `prune` de [004-03](004-03-enregistrement-idempotent.md), rétention de [3.6](003-06-retention-et-maintenance.md)) supprime ses pièces, et `part_contents` suit par cascade ([3.4](003-04-schema-postgresql.md)). Aucun contenu ne peut survivre à sa pièce.
8. **Rien n'est servi** : aucun `Plug.Static` ([3.1](003-01-projet-configuration-et-journal.md)) ; aucune route ne lit `part_contents` hors de `read/1` ; le conteneur tourne en lecture seule ([3.9](003-09-release-proxy-tls-et-preproduction.md)) et l'API n'a plus de volume de données.
9. **Reprise : `import_content(part_pk, chunks, size, sha256)`** (nom proposé), appelée par `import-v1` de [006-02](006-02-reprise-des-donnees.md), qui lit le miroir en flux. `put/5` ne convient pas : il attend un `%Upload{}` de `receive/2`, ouvre sa propre transaction et date `stored_at` par `Amnesic.Clock`.
   - `chunks` est un flux de blocs (`File.stream!/2` du fichier de pièce) ; taille et SHA-256 sont calculés au passage et comparés à `size` et `sha256` exportés de la V1, en temps constant ;
   - égaux → écriture dans `part_contents` et pièce passée à `stored`, dans la transaction de l'appelant, sans en ouvrir une (refus si aucune n'est ouverte : `Repo.in_transaction?/0`) et sans `Amnesic.Clock` : `stored_at` vient de l'export V1, posé par `import-v1` ;
   - différents → `{:error, :size_mismatch}` ou `{:error, :sha256_mismatch}`, rien d'écrit, la pièce reste `pending` ;
   - une pièce à la fois en mémoire ; comme `put/5`, elle reste dans `Amnesic.PartStore`, seul module qui écrit `part_contents` (point 1).
10. **Lignes de journal** : `[parts] … empreinte différente …` gardée à l'identique ; la ligne « mail supprimé pendant l'envoi » perd sa fin sur le fichier (« fichier effacé » ou « le nettoyage le retirera »), qui n'a plus d'objet. Textes posés dans `Amnesic.Log` avec [004-04](004-04-reception-des-pieces.md).

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| Nom d'origine en base seulement (FS-01) | Identique (`parts.file_name`) ; contenu dans `part_contents` | — |
| Blocs de 1 Mio, taille et SHA-256 au fil de l'eau, arrêt au dépassement → `413` (FS-02, DAT-PART-02) | Identique, sans fichier | — |
| Empreinte en temps constant, `422`, rien gardé (DAT-PART-03) | Identique | — |
| Contenu durable avant la réponse | Transaction validée avant la réponse | Moyen différent |
| Ligne du mail verrouillée ; mail disparu → `404` (DAT-PART-04) | Identique ; rien n'est écrit | — |
| Contenu renvoyé : le nouveau remplace l'ancien | Identique (`ON CONFLICT … DO UPDATE`) | — |
| Fichier avant la base ; orphelin nettoyé après 1 h (DAT-PART-06) | Une seule transaction : ni orphelin ni nettoyage | Exploitation (README) |
| Dossier jamais servi (HOST-04) ; garde-fous de chemin (FS-04, DAT-PART-07) | Plus aucun chemin : rien à servir ni à traverser | Obsolète |
| ID des orphelins comparé sans casse (MSG-21) | Obsolète : plus d'orphelins ; ID exact partout | EC-06 ([D6](001-01-decisions-architecture.md)) |
| `.maintenance` (date et `flock`) dans le dossier de stockage | Obsolète : aucun dossier ; Scheduler et verrou consultatif ([3.6](003-06-retention-et-maintenance.md), [D16](001-01-decisions-architecture.md)) | Exploitation (README) |
| Pièces jamais sauvegardées | Identique : données de `part_contents` exclues ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) | — |

Les octets servis au téléchargement sont ceux reçus : aucun écart de contrat attendu (vérifié par SHA-256 ci-dessous).

## Tests

Tests ExUnit en CI, sur la base de test de [001-06](001-06-socle-elixir-et-ci.md) :
- **`receive`** : corps de 0 octet ; exactement `max_bytes` ; `max_bytes + 1` → `too_large`, et le lecteur n'est plus appelé ensuite ; SHA-256 comparé à `:crypto.hash/2` ; lecteur qui échoue au deuxième bloc (équivalent d'[`OnFirstReadStream`](../../../api/tests/Support/OnFirstReadStream.php)) → erreur.
- **`put`** :
  - empreinte fausse → `sha256_mismatch`, pièce toujours `pending`, aucune ligne dans `part_contents` ;
  - succès → pièce `stored` avec taille, empreinte et `stored_at` de l'horloge figée ; `read/1` rend les mêmes octets ;
  - deuxième `put` d'un autre contenu → remplacé ;
  - mail supprimé par une autre connexion avant le `put` (`async: false`) → `gone`, aucune ligne ;
  - erreur levée par `on_stored` → transaction annulée, ni contenu ni changement d'état ;
  - deux `put` simultanés sur deux pièces du même mail : le second attend le verrou, les deux finissent `stored`.
- **`import_content`** : hors transaction → refus ; taille ou empreinte fausse → erreur, pièce `pending`, aucune ligne ; succès → pièce `stored`, `stored_at` de l'export inchangé, mêmes octets relus par `read/1` ; erreur levée plus loin dans la transaction de l'appelant → rien ne reste.
- **Cascade** : supprimer le mail supprime ses contenus ; après une série d'écritures et de suppressions, aucune ligne de `part_contents` n'est sans pièce.
- **Isolement** : contrôle CI (`grep`) : `part_contents` et `PartContent` n'apparaissent que dans `lib/amnesic/part_store.ex` et les migrations ; un test sur la télémétrie d'Ecto vérifie que les fonctions de liste et de détail de `Amnesic.Messages` ne lisent jamais `part_contents`.
- **Gros contenu** : pièce de 8 Mio écrite puis relue, SHA-256 identique ; avec `read_chunks`, mêmes octets.
- **Mémoire** (préproduction, repris d'E3) : 10 téléchargements simultanés d'une pièce de 8 Mio ; pic de mémoire de la BEAM et du processus PostgreSQL noté au README.
- **Tests HTTP** : les envois de pièces de `RelayRoutesTest` sont portés en [004-04](004-04-reception-des-pieces.md) sur ce module.

## Critères d'acceptation

- [ ] Les tests ci-dessus passent en CI, y compris l'annulation par `on_stored` et la cascade.
- [ ] Aucun accès à `part_contents` hors de `Amnesic.PartStore` (contrôle CI).
- [ ] Aucune écriture de fichier par l'API : `grep` de `File.write`, `File.open` et `:file.open` dans `lib/` sans résultat hors des assets compilés ([005-01](005-01-gabarit-design-system-et-securite.md)).
- [ ] Le mode retenu après E3 (un `bytea` par pièce ou blocs de 1 Mio, `STORAGE EXTERNAL` ou compression) est écrit dans le README de `v2/api`, avec les mesures.
- [ ] Le README de `v2/api` dit que les pièces sont en base, qu'elles ne sont sauvegardées nulle part ([D26](001-01-decisions-architecture.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) et renvoie au budget disque de [2.4](002-04-serveur-postgresql.md).

## Points d'attention

- Un paramètre `bytea` est copié plusieurs fois : binaire de la BEAM, encodage par Postgrex, mémoire du processus PostgreSQL. E3 mesure ces pics ; le relais n'envoie qu'une pièce à la fois, mais les téléchargements du Dashboard peuvent être simultanés.
- Chaque pièce écrite passe par le WAL : 8 Mio de pièce font au moins 8 Mio de WAL. `max_wal_size` et la place du WAL sont réglés en [2.4](002-04-serveur-postgresql.md).
- Une ligne supprimée laisse sa place dans la table TOAST jusqu'au passage de l'autovacuum, et cette place n'est pas rendue au système : elle est réutilisée ([3.6](003-06-retention-et-maintenance.md), [2.4](002-04-serveur-postgresql.md)).
- Le `pg_dump` de la sauvegarde doit exclure les données de `part_contents`, sinon les sauvegardes garderaient des mails ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)).
- [D24](001-01-decisions-architecture.md) garde un seul nœud BEAM. Les pièces ne dépendent plus d'un disque local, mais le multi-nœud reste reporté (PubSub local de `wait`).
- Option écartée : garder des fichiers sur un volume du conteneur, comme la V1. L'utilisateur veut tout en base ; un fichier et une ligne ne se valident pas ensemble.
