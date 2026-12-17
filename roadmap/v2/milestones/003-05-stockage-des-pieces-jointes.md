# Étape 3.5 — Stockage des pièces jointes

> **Jalon** : [Jalon 3 — API Phoenix : socle, données et hébergement](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.1](003-01-projet-configuration-et-journal.md), [3.3 — Objets valeur et parseurs](003-03-objets-valeur-et-parseurs.md) · **Taille** : S

## Objectif

`Amnesic.FileStore` reproduit le `FileStore` de la V1 :
- écriture en deux temps (fichier temporaire, `fsync`, renommage atomique) ;
- taille et SHA-256 calculées au fil de l'eau ;
- garde-fous contre toute traversée de chemin ;
- dossiers en `0700`, arborescence `<ID>/part-<PartID>` sensible à la casse.

Le dossier de stockage est hors de `priv/static` et n'est servi par aucune URL. Les routes qui l'utilisent ([004-04](004-04-reception-des-pieces.md), [005-05](005-05-accueil-et-mails.md)) et le nettoyage ([3.6](003-06-retention-et-maintenance.md)) n'ont plus qu'à l'appeler.

## Existant V1

[`api/src/Persistence/FileStore.php`](../../../api/src/Persistence/FileStore.php) (FS-01 à FS-05, DAT-PART-02, DAT-PART-07) :
- **Arborescence** : `<storage_dir>/<ID>/part-<PartID>`. Le nom d'origine n'est qu'en base. Fichiers temporaires `<storage_dir>/.upload-<16 hex>` ; `.maintenance` pour le nettoyage. Défaut `api/var/messages`, protégé par [`api/var/.htaccess`](../../../api/var/.htaccess) (`Require all denied`, HOST-04).
- **`receive(body, maxSize)`** :
  - copie par blocs de 1 Mio dans un temporaire ouvert en mode exclusif (`xb`), avec calcul de la taille et du SHA-256 ;
  - au-delà de `maxSize`, temporaire supprimé et `null` renvoyé ;
  - erreurs « impossible de créer un fichier dans … », « écriture incomplète (disque plein ?) », « impossible de forcer l'écriture sur le disque » (`fflush` + `fsync`).
- **`commit(tmp, relativePath)`** : crée le dossier en `0700` de façon récursive, puis `rename`, qui remplace un fichier existant. Erreur « impossible d'enregistrer … ». **`discard(tmp)`** supprime le temporaire.
- **Garde-fous** :
  - nom de dossier `^[A-Za-z0-9_-]{1,64}$` ;
  - fichier `^part-[0-9]{1,4}(\.[0-9]{1,4}){0,9}$` ;
  - `open` n'accepte que `<ID>/part-<PartID>` et renvoie le descripteur et la taille ;
  - `deleteFile` refuse `''`, `.` et `..` ;
  - parcours par `lstat`, liens symboliques jamais suivis.
- **Suppressions** :
  - `deleteMessage(id)` : fichiers puis `rmdir`, non récursif ; renvoie `false` si un effacement échoue (FS-05) ;
  - `deletePart` : supprime le fichier, puis le dossier s'il est vide.
- **Pour le nettoyage** : `deleteStaleUploads(before)`, `messageDirectories()`, `messageFiles(id)`, `deleteDirectoryIfEmpty(id)`.
- **Ordre** : le fichier est sur le disque avant la mise à jour en base. Un plantage entre les deux laisse un orphelin, nettoyé après 1 h (DAT-PART-06).
- **Casse** : comme l'ID est unique sans casse en base, la détection des orphelins compare en minuscules (MSG-21, test `testKnownMessageMatchesWhateverTheCase` de [`MaintenanceTest`](../../../api/tests/Integration/MaintenanceTest.php)).
- **Tests V1** : aucun test unitaire dédié. Le stockage est couvert par [`RelayRoutesTest`](../../../api/tests/Http/RelayRoutesTest.php) et `MaintenanceTest`. Disque plein et `fsync` ne sont pas testés.

## Travail à réaliser

1. **Module `Amnesic.FileStore`**, sans état, configuré par `API_STORAGE_DIR` ([3.1](003-01-projet-configuration-et-journal.md)). Le chemin doit être absolu. Au démarrage, refus s'il est situé sous `Application.app_dir(:amnesic, "priv")`, s'il n'est pas un dossier inscriptible ou si ses droits sont plus larges que `0700`. En production, c'est un volume Podman dédié ([3.9](003-09-release-proxy-tls-et-preproduction.md)).
2. **`receive(reader, max_bytes)`** : le lecteur est une fonction qui rend des blocs, branchée par [004-04](004-04-reception-des-pieces.md) sur `Plug.Conn.read_body/2` par blocs de 1 Mio.
   - Ouverture de `.upload-<16 hex>` (`:crypto.strong_rand_bytes(8)`) en `[:write, :exclusive, :binary, :raw]`, fichier en `0600`. `:file.open/2` ne prend pas de mode de droits : `File.chmod/2` juste après l'ouverture, avant toute écriture (un umask `077` du conteneur, par `PodmanArgs=--umask=0077`, serait un second filet, à vérifier).
   - Calcul par `:crypto.hash_init(:sha256)`.
   - Dépassement → suppression et `{:error, :too_large}`.
   - Échec d'écriture (`:enospc`…) → suppression et `{:error, "écriture incomplète (disque plein ?)"}`.
   - `:file.sync/1` avant fermeture, sinon `{:error, "impossible de forcer l'écriture sur le disque"}`.
   - Succès → `{:ok, tmp, size, sha256_hex}`.
3. **`commit(tmp, public_id, part_id)`** :
   - valide les deux noms ([3.3](003-03-objets-valeur-et-parseurs.md)) ;
   - crée le dossier en `0700` : `File.mkdir_p/1` ne fixe pas les droits, il faut un `File.chmod/2` explicite ou un umask ;
   - fait `:file.rename/2`, qui remplace un fichier existant comme en V1 ;
   - fait un `fsync` du dossier après le renommage, absent de la V1 : faisabilité en OTP à vérifier, essai de [001-02](001-02-essais-de-faisabilite.md) ;
   - renvoie le chemin relatif `<ID>/part-<PartID>` stocké dans `parts.storage_path` ([3.4](003-04-schema-postgresql.md)).
4. **`discard/1`, `open/1`, `delete_message/1`, `delete_part/1`** : mêmes garde-fous et mêmes résultats que la V1. `open/1` renvoie `{:ok, chemin_absolu, taille}` pour `Plug.Conn.send_file/5` ; il refuse tout chemin hors du motif strict, même s'il existe.
5. **Fonctions de parcours pour [3.6](003-06-retention-et-maintenance.md)** : `stale_uploads(before)`, `message_directories/0`, `message_files/1`, `delete_file/1`, `delete_directory_if_empty/1`.
   - `File.lstat/1` : un lien est daté lui-même et jamais suivi.
   - À la racine, les noms hors motif (`.gitkeep`, `.htaccess`, `.maintenance`, dossiers au nom invalide) ne sont jamais touchés. Dans un dossier d'ID, `message_files/1` rend en revanche tous les fichiers et liens, **quels que soient leurs noms**, comme `messageFiles` en V1 : un fichier inconnu non référencé y est un orphelin comme un autre ([3.6](003-06-retention-et-maintenance.md)). Les sous-dossiers y sont ignorés.
   - `.maintenance` n'est pas porté : le verrou et l'intervalle passent par [D16](001-01-decisions-architecture.md) en [3.6](003-06-retention-et-maintenance.md).
6. **Casse exacte** : le dossier porte l'ID public tel qu'il est stocké. Aucune fonction ne met un ID en minuscules ([D6](001-01-decisions-architecture.md)). L'adaptation du test V1 de casse est faite avec la détection des orphelins en [3.6](003-06-retention-et-maintenance.md).
7. **Jamais servi** : aucun `Plug.Static` ([3.1](003-01-projet-configuration-et-journal.md)). Les assets du Dashboard passent par un contrôleur dédié, sur une table fixe de fichiers compilés ([005-01](005-01-gabarit-design-system-et-securite.md)), et aucune route ne lit un fichier hors de `open/1`. Le proxy ne sert aucun fichier ([3.9](003-09-release-proxy-tls-et-preproduction.md)).

## Comportements à préserver

| Contrat V1 | V2 | Écart |
|---|---|---|
| `<ID>/part-<PartID>`, nom d'origine en base seulement (FS-01) | Identique | — |
| Temporaire exclusif, blocs de 1 Mio, taille et SHA-256 au fil de l'eau, arrêt au dépassement (FS-02) | Identique | — |
| `fsync` du fichier, renommage atomique qui remplace | Identique, plus `fsync` du dossier | Durabilité renforcée |
| Dossiers en `0700` (FS-03) | Identique ; fichiers en `0600` au lieu de l'umask | Plus strict |
| Garde-fous de noms, liens jamais suivis (FS-04) | Identiques, regex en `\A…\z` | — |
| `deleteMessage` non récursif, `false` si échec (FS-05) | Identique | — |
| Fichier écrit avant la base ; orphelin nettoyé après 1 h (DAT-PART-06) | Identique ([3.6](003-06-retention-et-maintenance.md)) | — |
| Dossier jamais servi (`Require all denied`, HOST-04) | Hors `priv/static`, aucune route, aucun fichier servi par le proxy | Moyen différent |
| ID comparé sans casse pour les orphelins (MSG-21) | Casse exacte | EC-06 ([D6](001-01-decisions-architecture.md)) |
| `.maintenance` (date + `flock`) | Obsolète : verrou consultatif PostgreSQL ([D16](001-01-decisions-architecture.md)) | Exploitation (README) |

## Tests

Tests unitaires nouveaux (ExUnit, dossier temporaire par test sur le modèle de [`TempDir`](../../../api/tests/Support/TempDir.php), CI) :
- **`receive`** :
  - corps de 0 octet ;
  - exactement `max_bytes`, puis `max_bytes + 1` → `too_large`, sans temporaire restant ;
  - SHA-256 comparé à `:crypto.hash/2` ;
  - lecteur qui échoue au deuxième bloc (équivalent d'[`OnFirstReadStream`](../../../api/tests/Support/OnFirstReadStream.php)) → aucun fichier restant.
- **Disque plein** : écrivain injecté qui renvoie `:enospc` → message V1 et temporaire supprimé. Si le conteneur de CI le permet, un essai réel sur un `tmpfs` de 1 Mio (à vérifier).
- **`commit`** :
  - remplace un fichier existant ;
  - crée le dossier en `0700` et le fichier en `0600` (lecture de `File.stat/1`) ;
  - refuse `../x`, `a/b`, `part-1/../..`, un ID de 65 caractères, `part-1.` ;
  - `abc` et `ABC` donnent deux dossiers distincts.
- **Liens** : un lien symbolique `<ID>/part-1` vers `/etc/passwd` n'est ni ouvert par `open/1` ni suivi par le parcours. Un lien de dossier n'est pas listé.
- **`delete_message`** : dossier contenant un fichier non supprimable → `false`, dossier gardé.
- **Jamais servi** : un fichier placé dans `API_STORAGE_DIR` n'est atteignable par aucune URL testée (`/v1/app/assets/<nom>`, `/<ID>/part-1`, chemin encodé `%2e%2e`). Le démarrage est refusé si `API_STORAGE_DIR` est sous `priv/`.
- **Tests HTTP** : les envois de pièces de `RelayRoutesTest` sont portés en [004-04](004-04-reception-des-pieces.md) sur ce module.

## Critères d'acceptation

- [ ] Les tests ci-dessus passent en CI, y compris « disque plein » par injection.
- [ ] Aucun chemin construit hors de `Amnesic.FileStore` dans `lib/` : contrôle `grep` de `Path.join` sur `storage_dir`.
- [ ] Le README de `v2/api` documente l'emplacement du stockage, ses droits et le fait qu'il n'est sauvegardé nulle part ([D26](001-01-decisions-architecture.md), point 6 de [3.8](003-08-serveur-postgresql-et-sauvegardes.md)).

## Points d'attention

- Le renommage n'est atomique que sur un même système de fichiers : les temporaires restent à la racine de `API_STORAGE_DIR`, jamais dans `/tmp`.
- Le processus qui écrit les fichiers (utilisateur du conteneur) doit être le seul à y accéder. L'UID du conteneur et les droits du volume sont fixés en [3.9](003-09-release-proxy-tls-et-preproduction.md).
- [D24](001-01-decisions-architecture.md) suppose un seul nœud : les pièces sur disque local ne sont pas partagées. Un passage au multi-nœud demanderait un autre stockage (hors V2).
- Une restauration de [3.8](003-08-serveur-postgresql-et-sauvegardes.md) ne contient aucun mail : les fichiers restés sur le disque deviennent des orphelins, que le nettoyage de [3.6](003-06-retention-et-maintenance.md) absorbe.
