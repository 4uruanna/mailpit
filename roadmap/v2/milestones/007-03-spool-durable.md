# Étape 7.3 — Spool durable

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.2](007-02-serveur-lmtp.md) ; [1.2 — Essais de faisabilité](001-02-essais-de-faisabilite.md) (E3) · **Taille** : L

## Objectif

Chaque mail accepté forme une unité complète sur disque, synchronisée, avant que la session LMTP réponde `250` ([D7](001-01-decisions-architecture.md)). Un seul processus possède le spool. Il calcule l'ID ([D9](001-01-decisions-architecture.md)) et `Created` ([D10](001-01-decisions-architecture.md)), tient l'état de chaque mail et reconstruit son index au démarrage. Il refuse proprement (`452 4.3.1`) quand l'espace manque. Pour le vérifier : après un `kill -9` de la BEAM pendant 1000 écritures, chaque unité de `msgs/` est complète (empreinte juste), `tmp/` est nettoyé au redémarrage, et aucun mail acquitté ne manque.

## Existant V1

- **Mailpit est la file** : base SQLite `/data/mailpit.db` dans le volume `mailpit-data` ; sans lui, les mails disparaissent au redémarrage (Q-01). Rétention `MP_MAX_MESSAGES=4096` et `MP_MAX_AGE=7d`, alignée sur l'API (Q-02).
- **État d'un mail = tags Mailpit** : `relayed` après livraison, `relay-failed` après un refus définitif ; un mail sans ces tags est en attente (Q-03, R-TAG-01). Les compteurs du ping et de [`status.php`](../../../relay/bin/status.php) sont des recherches sur ces tags (Q-09, R-HB-05).
- **Nouveaux essais en mémoire seulement** : le tableau `retries` de [`Worker.php`](../../../relay/src/Worker.php) est perdu au redémarrage, et tous les mails en attente sont retentés aussitôt (R-RETRY-03).
- **ID** : celui de Mailpit, 22 caractères base62 aléatoires. Le relais et l'API exigent `^[A-Za-z0-9_-]{1,64}$` (R-WRK-09, `ID_PATTERN` de [`Message.php`](../../../api/src/Mailpit/Message.php)), car l'ID sert aussi de nom de dossier.
- **`Created`** : instant de réception par Mailpit, en nanosecondes et dans le fuseau du conteneur. L'API le convertit en UTC à la microseconde. Elle s'en sert pour trier, pour `since` et `wait`, et pour la purge à 7 jours ([`MessageRepository.php`](../../../api/src/Persistence/MessageRepository.php)).
- **Ordre** : du plus ancien au plus récent (Q-04).

## Travail à réaliser

1. **Arborescence** sous `RELAY_SPOOL_DIR` :

   ```
   state/version          format du spool (« 1 »)
   state/last_created     dernier Created attribué (ms depuis l'époque Unix)
   state/lock             verrou d'instance (7.1)
   tmp/<n>/               réservations en cours, jamais acquittées
   msgs/<ID>/             en attente de relais
   failed/<ID>/           refusés (7.8)
   archive/<ID>/          livrés, purgés par 7.8
   trash/<ID>/            retirés de l'archive, en cours d'effacement (7.8)
   import/<ID>/           mails de Mailpit écrits par l'import de 8.4, pas encore ingérés
   ```

   Une unité contient :
   - `message.eml` : le brut, tel que reçu en LMTP après dé-bourrage ;
   - `meta.json` : `version`, `id`, `created`, `mail_from`, `rcpt_to` (ordre de réception), `xforward` (ou `null`), `raw_size`, `raw_sha256`, `origin` (`lmtp`, ou `mailpit` pour un mail importé en [8.4](008-04-import-depuis-mailpit.md)) ;
   - `state.json` : `attempts`, `next_attempt_at`, `last_error`, `api_seen` (l'API a déjà répondu `2xx` pour ce mail) ; `reason` et `failed_at` pour un refus ; `delivered_at` et `truncated` ([7.7](007-07-troncature.md)) pour un mail livré ;
   - plus tard, `analysis.json` ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ; pour un mail importé seulement, `parts/<PartID>`, pièces gardées telles que Mailpit les rendait (8.4).

   Le plan parle de `tmp/<ID>/`. Mais l'ID n'est connu qu'à la fin de `DATA`, donc la réservation porte un numéro, puis elle est renommée directement en `msgs/<ID>/`.
2. **Propriétaire unique** : le GenServer `AmnesicRelay.Spool` fait seul tout ce qui touche à l'état : création des réservations, attribution de `Created`, écriture de `meta.json` et `state.json`, renommages, purge. Les sessions LMTP ([7.2](007-02-serveur-lmtp.md)) n'écrivent que le corps, dans leur réservation. Le worker et les commandes passent par son API :
   - `reserve/0`, `commit/2`, `space_ok?/0` ;
   - `next_due/1`, `record_attempt/3`, `mark_delivered/1`, `mark_failed/2`, `requeue/1` ;
   - `counts/0`, `get/1` ;
   - `ingest_import/1`, pour [8.4](008-04-import-depuis-mailpit.md) : contrôle d'existence de l'ID, renommage de `import/<ID>` en `archive/<ID>` ou `failed/<ID>`, sync des deux parents. Le dernier `Created` n'est pas modifié.

   Une opération longue (purge de l'archive, vérification d'empreinte) se fait hors du propriétaire ou par petits lots, pour qu'un `commit/2` n'attende jamais plus de quelques millisecondes derrière elle.
3. **Écriture d'un mail** :
   1. la session écrit `message.eml` en flux, puis `:file.sync/1` et fermeture ;
   2. la session relit le fichier une fois et calcule ensemble :
      - l'empreinte D9 : SHA-256 de longueur‖brut‖longueur‖rcpt1‖…, longueurs sur 8 octets gros-boutistes, destinataires triés par octets, casse gardée ;
      - `raw_sha256` ;

      Ces précisions de D9 sont à reporter dans 001-01. L'ID vaut `Base.encode32(binaire_de_16_octets, case: :lower, padding: false)`, soit 26 caractères dans `[a-z2-7]`, conformes au motif de l'API. Ce calcul ne bloque pas le propriétaire ;
   3. `commit/2` : si l'ID existe dans `msgs/`, `failed/` ou `archive/`, la réservation est supprimée et la réponse est `{:ok, id, :doublon}`, sans rien écrire d'autre ;
   4. sinon, `Created = max(horloge UTC en ms, dernier + 1)`. `state/last_created` est réécrit (fichier temporaire, sync, renommage, sync de `state/`) avant que l'unité devienne visible ;
   5. `meta.json` et `state.json` sont écrits puis synchronisés, ainsi que le dossier de la réservation ;
   6. renommage de `tmp/<n>` en `msgs/<ID>`, qui doit échouer si la cible existe : `renameat2(RENAME_NOREPLACE)` par la NIF si E3 la retient. Sinon, la vérification d'index du point 3 suffit, car le propriétaire est seul et une unité n'est jamais vide (`rename(2)` échoue alors sur un dossier non vide, à vérifier) ;
   7. sync de `msgs/` et de `tmp/`, puis `{:ok, id, :nouveau}`. La session répond alors `250`.

   Un arrêt brutal avant le point 7 ne fait rien acquitter : Postfix relivre, et l'ID est le même. Un arrêt après le renommage, mais avant la réponse, produit au pire une seconde livraison, reconnue comme doublon.
4. **Fsync d'un dossier** (E3) : si `:file.open/2` sur un dossier renvoie `{:error, :eisdir}` (attendu, à vérifier), on ajoute une petite NIF `AmnesicRelay.Native` sur ordonnanceur d'E/S « sale ». Elle offre `fsync_dir/1`, `rename_noreplace/2`, `statvfs/1` et `flock/1`. Elle est compilée dans l'image de construction ([1.6](001-06-socle-elixir-et-ci.md)). Le choix est consigné dans 001-01 (D7).
5. **Transitions d'état**, toutes par renommage entre dossiers puis sync des deux parents :

   | Transition | Déclencheur |
   |---|---|
   | `msgs/` → `archive/` | API `complete: true` ([7.6](007-06-worker-et-client-api.md)) |
   | `msgs/` → `failed/` | refus définitif, analyse impossible ([7.5](007-05-arbre-mime-pieces-et-apercu.md), [7.6](007-06-worker-et-client-api.md)) |
   | `failed/` → `msgs/` | `retry-failed` ([7.8](007-08-refus-archive-et-commandes.md)) |
   | `archive/` → `msgs/` | `resend <ID>` ([7.8](007-08-refus-archive-et-commandes.md)) |
   | `archive/` → `trash/` | purge de l'archive ([7.8](007-08-refus-archive-et-commandes.md)) |
   | `import/` → `archive/` ou `failed/` | `ingest_import/1` ([8.4](008-04-import-depuis-mailpit.md)) |

   `state.json` se met à jour par écriture d'un fichier voisin, sync, renommage par-dessus, puis sync du dossier de l'unité. Un arrêt brutal ramène au pire l'état précédent :
   - un mail livré revient en attente : il est renvoyé, et l'API répond doublon ;
   - un mail refusé revient en attente : il est refusé de nouveau.

   Jamais de perte.
6. **Index et démarrage** :
   - `state/version` absent avec un spool vide : écrire `1`. Valeur inconnue : `[relay] ERROR format de spool <v> inconnu : arrêt`, code 1 ;
   - `tmp/` est vidé : `INFO <n> réservation(s) inachevée(s) supprimée(s)`. Elles n'ont jamais été acquittées. `trash/` est vidé aussi ([7.8](007-08-refus-archive-et-commandes.md)) ;
   - `import/` n'est ni vidé ni indexé : il appartient à l'import de [8.4](008-04-import-depuis-mailpit.md) jusqu'à `ingest_import/1` ;
   - `msgs/`, `failed/` et `archive/` sont lus (`meta.json`, `state.json`, taille de `message.eml`). L'index en mémoire est trié par `(Created, ID)` : plus ancien d'abord. Tout nom qui suit `^[A-Za-z0-9_-]{1,64}$` est un ID valide : 26 caractères pour un mail reçu en LMTP, 22 pour un mail importé de Mailpit. Un autre nom est ignoré, avec un ERROR ;
   - une unité illisible ou dont la taille diffère de `raw_size` passe dans `failed/` avec la raison `unité incomplète`, ERROR journalisé. Son brut est gardé ;
   - le dernier `Created` vaut le plus grand de `state/last_created` et des `created` lus ;
   - `raw_sha256` est vérifié avant chaque analyse ([7.5](007-05-arbre-mime-pieces-et-apercu.md)), pas au démarrage, qui reste rapide même avec 4096 unités. Un écart envoie le mail dans `failed/` avec la raison `brut corrompu`.
7. **`Created`** ([D10](001-01-decisions-architecture.md)) : l'horloge vient de `System.os_time(:millisecond)`, injectable pour les tests. Si l'horloge recule, `Created` continue depuis le dernier, avec `WARN horloge en arrière de <n> ms : Created continue depuis le dernier`, au plus une fois par minute. Le contrôle de l'écart avec l'API est en [7.9](007-09-ping-de-sante.md).
8. **Espace libre** :
   - `space_ok?/0` compare l'espace disponible du système de fichiers du spool (`statvfs`, `f_bavail × f_frsize`) à `RELAY_SPOOL_MIN_FREE`. La valeur est relue au plus toutes les 5 s, et après chaque `commit/2` et chaque purge. `:disksup` ne convient que s'il lit l'espace à la demande, et non par un `df` périodique (à vérifier) ; sinon, on passe par la NIF ;
   - la session l'interroge au premier `RCPT` ([7.2](007-02-serveur-lmtp.md)) ;
   - un `ENOSPC` pendant l'écriture du corps ou d'un fichier d'état supprime la réservation, renvoie `{:error, :espace}` (donc `452 4.3.1`), journalise `WARN espace disque insuffisant dans le spool (<x> Mo libres)` et force une relecture de l'espace ;
   - [D29](001-01-decisions-architecture.md) : le spool est sur un système de fichiers distinct de PostgreSQL. S'il partage celui de `/var/spool/postfix`, `RELAY_SPOOL_MIN_FREE` (2 Gio) reste au-dessus de `queue_minfree` (1 Gio, [2.5](002-05-limites-et-protections.md)) : le relais reporte avant que Postfix ne refuse les mails d'Internet ;
   - ces valeurs et l'espace libre sont exposés par `counts/0` à `status` ([7.8](007-08-refus-archive-et-commandes.md)) et au ping ([7.9](007-09-ping-de-sante.md)).

## Comportements à préserver

| V1 | V2 | |
|---|---|---|
| Mails durables dans le volume `mailpit-data` (Q-01) | spool durable dans `amnesic-relay-spool` ([7.1](007-01-application-configuration-et-deploiement.md)) | préservé |
| États par tags : en attente, `relayed`, `relay-failed` (Q-03) | `msgs/`, `archive/`, `failed/` | adapté |
| Plus ancien d'abord (Q-04) | index trié par `(Created, ID)` | préservé |
| Compteurs « en attente » et « refusés » (Q-09) | `counts/0` | préservé |
| Nouveaux essais en mémoire, retentés aussitôt au redémarrage (R-RETRY-03) | `attempts` et `next_attempt_at` persistés ; l'usage au redémarrage est décidé en [7.6](007-06-worker-et-client-api.md) | adapté |
| ID Mailpit, base62 sur 22 caractères | base32 minuscule sur 26 caractères, motif de l'API respecté | écart EC-09 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| `Created` = réception par Mailpit | remise au relais, strictement croissant | écart EC-10 du registre |
| Arrêt sans perte, au pire un doublon (R-PROC-07) | `250` après sync ; doublon reconnu par l'ID | préservé |

## Tests

- **Portés de E3** ([1.2](001-02-essais-de-faisabilite.md)) :
  - ordre des appels système tracé par `strace` : écriture, sync des fichiers, renommage, sync du parent (étiquette `:systeme`) ;
  - `kill -9` pendant 1000 écritures, puis redémarrage : unités complètes, `tmp/` vidé (`:systeme`) ;
  - renommage sur une cible existante : échec, aucune donnée écrasée.
- **Outillage créé ici** dans `v2/relay/test/support/`, repris ensuite par [7.6](007-06-worker-et-client-api.md) à [7.10](007-10-tests-et-ci.md) : `TestClock` (horloge injectée du point 7) et `SpoolFixtures` (unités prêtes dans `tmp_dir`).
- **Nouveaux** (ExUnit, `tmp_dir`) :
  - vecteurs de test de l'ID : brut et destinataires fixés, ID attendu écrit dans le test ; destinataires dans un autre ordre, même ID ; un destinataire de plus, autre ID ;
  - doublon : second `commit/2`, aucun fichier écrit, réservation supprimée ;
  - `Created` : horloge figée ou qui recule, valeurs strictement croissantes ; survie à un redémarrage et à un spool vidé ;
  - index reconstruit : ordre, compteurs, unité tronquée envoyée dans `failed/` ; `import/` laissé intact, ID de 22 caractères indexé dans `archive/` et `failed/`, nom invalide ignoré ;
  - `ingest_import/1` : unité rangée selon son état, ID déjà présent refusé, dernier `Created` inchangé ;
  - transitions, puis redémarrage : chaque état retrouvé ;
  - version de spool inconnue : arrêt, code 1 ;
  - seuil d'espace (fonction `statvfs` simulée) : `space_ok?` faux ;
  - `ENOSPC` réel sur un petit tmpfs (`:systeme`) : réservation supprimée, `{:error, :espace}`, puis écriture normale une fois l'espace rendu ;
  - 20 sessions qui valident en même temps : aucune unité perdue ni mélangée.
- **Injection de pannes de bout en bout** (`kill -9` entre la sync et `250`, `ENOSPC` vu de Postfix) : [7.10](007-10-tests-et-ci.md).

## Critères d'acceptation

- [ ] Choix OTP pur ou NIF consigné dans 001-01, avec la trace `strace` de E3.
- [ ] Les tests de `kill -9` et d'`ENOSPC` passent en CI, dans un job qui accepte `:systeme`.
- [ ] Les vecteurs de test de l'ID sont versionnés et la règle complète de D9 est écrite dans 001-01.
- [ ] Un redémarrage avec 4096 unités reconstruit l'index en moins de 10 s.
- [ ] `commit/2` répond en moins de 50 ms (médiane) pour un mail de 100 Ko sur le banc Debian 13.
- [ ] Aucune fonction hors de `AmnesicRelay.Spool` n'écrit dans `msgs/`, `failed/`, `archive/` ou `state/` (revue et test d'architecture).

## Points d'attention

- `rename(2)` remplace sans prévenir un fichier, et même un dossier vide. Seul l'invariant « une unité n'est jamais vide », plus le contrôle d'index, protège sans `RENAME_NOREPLACE`.
- Le sync des dossiers coûte cher sur certains disques. Sur le volume du spool, on garde les options de montage par défaut (pas de `nobarrier`), et on mesure le coût en recette.
- Sauvegarde : [3.8](003-08-serveur-postgresql-et-sauvegardes.md) a tranché la décision « 7 jours ou rien » de [D26](001-01-decisions-architecture.md) par « rien » pour le jeu « mails », spool du relais compris. Le volume `amnesic-relay-spool` n'entre donc dans aucune sauvegarde. Si ce choix est revu un jour, une copie à chaud peut prendre une unité à moitié renommée : il faudrait un instantané, ou une copie de `archive/` seulement.
- Le spool contient des mails complets, donc des données personnelles : droits 0700 sur `RELAY_SPOOL_DIR`, aucune copie hors du volume, purge de [7.8](007-08-refus-archive-et-commandes.md).
