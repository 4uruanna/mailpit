# Étape 8.8 — Supervision de la file

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [8.3 — Transport LMTP et file](008-03-transport-lmtp-et-file.md), [8.6 — Chaîne de préproduction](008-06-chaine-de-preproduction.md) ; lecteur du fichier en [7.9](007-09-ping-de-sante.md) ; [D21](001-01-decisions-architecture.md) · **Taille** : S

## Objectif

Chaque minute, l'hôte calcule, pour chaque transport interne (`amnesic`, `amnesic_preprod`), le nombre de mails qui attendent dans la file de Postfix et l'âge du plus ancien. Il écrit le résultat dans `/run/amnesic/postfix-queue.json`, que le relais Elixir lit en lecture seule ([7.9](007-09-ping-de-sante.md)). Au-delà de 15 minutes d'attente, une ligne WARN part dans journald, sans inonder le journal ; pour le transport de production `amnesic`, l'exploitant reçoit aussi une notification sur son téléphone ([2.7](002-07-supervision-et-coupures.md)). Les commandes d'exploitation de la file sont écrites et testées. C'est vérifiable en préproduction : quand le relais de préproduction refuse un mail en `452`, la page Statut montre « File Postfix » à 1 et « Plus ancien en attente » qui grandit ([5.9](005-09-page-statut.md)).

## Existant V1

- **Aucune file avant Mailpit** : en V1, Mailpit accepte ou refuse pendant la session SMTP. Rien n'attend entre Internet et Mailpit.
- **Compteurs du relais** :
  - [`bin/status.php`](../../../relay/bin/status.php) affiche `En attente (pas encore enregistrés par l'API) : N` et `Refusés par l'API (tag « relay-failed ») : N`, puis 20 lignes au plus ;
  - le ping de santé ([`Heartbeat.php`](../../../relay/src/Heartbeat.php)) envoie `pending` et `failed`, comptés dans Mailpit. Ils valent `null` si Mailpit ne répond pas (R-HB-05), et la page Statut affiche alors « inconnu » (Q-09).
- **Journal sans inondation** (R-HB-07) : premier échec, rappel toutes les 10 minutes, ligne de rétablissement (`ping de santé envoyé sans les compteurs : …`).
- **Contrôles de la [Partie 5](../../../docs/mailpit/05-maintenance.md#vérifier-létat-du-service)** : `systemctl status mailpit`, `ss -ltnp`, `journalctl -u mailpit -p warning`. Aucun ne voit une file.

## Travail à réaliser

1. **Script** `v2/postfix/supervision/queue-check` ([D19](001-01-decisions-architecture.md)), installé en `/usr/local/lib/amnesic/queue-check`. Il est écrit en Python 3, bibliothèque standard seule (`python3` présent sur l'hôte hors venv, à vérifier).
   - Il lance `postqueue -j` : un objet JSON par mail, avec `queue_name`, `queue_id`, `arrival_time`, `message_size`, `sender` et `recipients[]` (`address`, `delay_reason`). Noms des champs à vérifier sur la version de Debian 13.
   - Il rattache chaque destinataire à un transport avec `postmap -q <domaine>` sur la table `transport_maps` de [8.6](008-06-chaine-de-preproduction.md). Sans réponse, il prend `relay_transport` ([8.3](008-03-transport-lmtp-et-file.md)). Les deux valeurs sont relues par `postconf -h` à chaque passage, sans valeur figée : le script ne recopie aucune règle de routage.
   - La clé est le nom du service tel quel, pris avant le premier `:` de la valeur, sans aucun remplacement : `amnesic:unix:private/amnesic-relay/lmtp` donne `amnesic`, `amnesic_preprod:unix:private/…` donne `amnesic_preprod`. C'est la valeur de `RELAY_POSTFIX_TRANSPORT` de [7.9](007-09-ping-de-sante.md).
   - L'ensemble des clés est celui des transports configurés : le service de `relay_transport` et ceux des valeurs de `postmap -s` sur chaque table de `transport_maps`, relus à chaque passage. Chacun est écrit même sans mail en file (compteurs à 0, `oldest_pending_s` à `null`). Un transport qui n'est plus configuré disparaît du fichier : le relais lit une clé absente comme « inconnu », jamais comme 0.
   - Par transport, il compte `pending` (mails), `deferred`, `active` et `oldest_pending_s`, à partir du plus petit `arrival_time`. Il compte aussi `hold` et `corrupt` pour toute la file.
   - Il ajoute `disk_free_bytes` (espace libre du système de fichiers de `/var/spool/postfix`) et `queue_minfree` (`postconf -h queue_minfree`, [8.5](008-05-limites-et-protections.md)). Le nom évite toute confusion avec `queue_free_bytes` du ping ([7.9](007-09-ping-de-sante.md)), qui mesure la place sous le plafond de la file du relais.
2. **Fichier** `/run/amnesic/postfix-queue.json`, en mode `0644`, écrit de façon atomique (fichier temporaire dans `/run/amnesic`, puis `rename`) :

   ```json
   {"version": 1, "generated_at": "AAAA-MM-JJTHH:MM:SSZ", "ok": true,
    "transports": {"amnesic": {"pending": 0, "deferred": 0, "active": 0, "oldest_pending_s": null},
                   "amnesic_preprod": {"pending": 2, "deferred": 2, "active": 0, "oldest_pending_s": 1260}},
    "hold": 0, "corrupt": 0, "disk_free_bytes": 41234567168, "queue_minfree": 1073741824}
   ```

   - Si `postqueue` échoue ou si Postfix est arrêté : `"ok": false` et compteurs à `null`, comme R-HB-05. Lancé par root, `postqueue -j` lit la file lui-même quand Postfix est arrêté et réussit, avec l'avertissement `Mail system is down` : le script traite cet avertissement comme un échec. Un fichier absent ou vieux de plus de 3 minutes veut dire « inconnu » ([7.9](007-09-ping-de-sante.md)).
   - `/run/amnesic` existe dès le jalon 2 : il est créé par `/etc/tmpfiles.d/amnesic-run.conf` de [2.4](002-04-serveur-postgresql.md) (sauvegardé par `machine.conf`), pour les sondes de 2.4 et [2.7](002-07-supervision-et-coupures.md). Ce fichier est distinct de `/etc/tmpfiles.d/amnesic.conf` ([8.3](008-03-transport-lmtp-et-file.md), fragment de [8.1](008-01-installation-et-socle-sans-envoi.md)), qui ne crée que les sous-dossiers des sockets. Cette étape ne recrée pas `/run/amnesic` et n'y ajoute que `postfix-queue.json` et l'état du point 4.
3. **Unités systemd de l'hôte** (jamais dans un conteneur, [D21](001-01-decisions-architecture.md)) :
   - `amnesic-queue-check.service` : `Type=oneshot`, `ExecStart=/usr/local/lib/amnesic/queue-check`, `EnvironmentFile=-/etc/default/amnesic-queue-check`, durcissement (`ProtectSystem=strict`, `ReadWritePaths=/run/amnesic`, `NoNewPrivileges=yes`, `PrivateTmp=yes`), `OnFailure=amnesic-alert@%n.service` ([2.7](002-07-supervision-et-coupures.md), point 5). Compatibilité avec `postqueue` à vérifier.
   - `amnesic-queue-check.timer` : `OnCalendar=*:*:00`, `AccuracySec=1s`. Activation : `sudo systemctl enable --now amnesic-queue-check.timer`.
4. **Alerte**. Le seuil vaut `QUEUE_WARN_AFTER=900` secondes (réglable dans `/etc/default/amnesic-queue-check`). Les lignes sont écrites sur la sortie standard avec le préfixe de priorité `<4>` (warning) ou `<6>` (info) :
   - premier dépassement : `<4>WARN file postfix : 2 mail(s) en attente vers amnesic_preprod, le plus ancien depuis 21 min (<delay_reason du plus ancien>)` ;
   - rappel toutes les 10 minutes tant que le seuil reste dépassé ;
   - retour sous le seuil : `<6>INFO file postfix revenue sous le seuil (amnesic_preprod)` ;
   - même règle pour `postqueue` en échec, et pour `disk_free_bytes < 2 × queue_minfree`.

   L'état (heure du dernier WARN par motif) est gardé dans `/run/amnesic/queue-check.state`.

   **Notification** : une ligne de journal ne prévient personne. Une fois le JSON et l'état écrits, le script sort donc en code 1 tant que l'un de ces trois motifs dure, et `amnesic-alert@` pousse une notification sur le téléphone de l'exploitant, une par heure au plus ([2.7](002-07-supervision-et-coupures.md)) :
   - seuil dépassé pour le transport de production `amnesic` ;
   - `postqueue` en échec ;
   - `disk_free_bytes < 2 × queue_minfree`.

   Un dépassement du seul transport `amnesic_preprod` reste un simple WARN, code 0 : la préproduction ne réveille pas l'exploitant. Tant que l'alerte dure, systemd ajoute au journal ses propres lignes d'échec à chaque passage.
5. **Relais branché sur le fichier** (Quadlets de `v2/relay/deploy/`, [7.11](007-11-installation-et-mise-en-service.md)) :
   - `Volume=/run/amnesic:/run/amnesic:ro` dans `amnesic-relay` et `amnesic-relay-preprod`. On monte le **dossier** et non le fichier, car le `rename` change l'inode ;
   - `/etc/amnesic/relay-preprod.env` : `RELAY_POSTFIX_QUEUE_FILE=/run/amnesic/postfix-queue.json` (vide depuis 7.11) et `RELAY_POSTFIX_TRANSPORT=amnesic_preprod`. L'instance de production garde les défauts (`amnesic`) et reste arrêtée jusqu'à [9.1](009-01-recette-de-bout-en-bout.md) ;
   - le conteneur ne reçoit que le fichier, jamais `postqueue` ni la socket `showq`.
6. **Commandes d'exploitation**, dans `v2/postfix/supervision/README.md` (reprises dans la documentation de la réception par [9.6](009-06-documentation-de-la-reception.md)) :

   | Besoin | Commande | Remarque |
   |---|---|---|
   | Résumé de la supervision | `cat /run/amnesic/postfix-queue.json` | mis à jour chaque minute |
   | Alertes récentes | `journalctl -u amnesic-queue-check --since "1 hour ago" -p warning` | |
   | Voir la file | `sudo postqueue -p` (ou `mailq`) | |
   | File en JSON | `sudo postqueue -j` | |
   | Répartition par destination et par âge | `sudo qshape deferred` | paquet fournissant `qshape` à vérifier |
   | Lire un mail en file | `sudo postcat -vq <ID de file>` | contenu de tiers : ne pas copier hors de la machine |
   | Relancer la livraison | `sudo postqueue -f` ; un seul mail : `sudo postqueue -i <ID de file>` | après le retour du relais |
   | Raisons des reports | `journalctl -u postfix --since today \| grep 'status=deferred'` | |
   | Rebonds et expirations (doit rester à 0) | `sudo /usr/local/lib/amnesic/comptage --since today` (point 7) | mesure de [1.7](001-07-strategie-de-bascule-et-communication.md) ; nulle si aucun `status=sent` n'est lu |
   | Livraison hors des transports internes (déclencheur du jalon 9 de [1.7](001-07-strategie-de-bascule-et-communication.md)) | même sortie | doit rester vide |
   | Courrier local refusé | même sortie, lignes `relay=none` | courrier de la machine (cron, `root`) et rebonds sans issue ([8.1](008-01-installation-et-socle-sans-envoi.md)) : chaque ligne est expliquée |
   | Supprimer un mail | `sudo postsuper -d <ID de file>` | **interdit hors procédure écrite** : perte du mail ([D8](001-01-decisions-architecture.md)) ; seule exception, les mails d'essai de [8.3](008-03-transport-lmtp-et-file.md) |

7. **Script de comptage** `v2/postfix/supervision/comptage` (nom proposé), en Python 3 comme `queue-check`, installé en `/usr/local/lib/amnesic/comptage`. [1.7](001-07-strategie-de-bascule-et-communication.md), [9.1](009-01-recette-de-bout-en-bout.md) et [9.4](009-04-observation-et-vidange.md) l'appellent au lieu de recopier une commande `grep`. Il lit `journalctl -u postfix --since <début>`, ou un fichier (`--journal <fichier>`, pour les tests et le banc), et affiche dans cet ordre :
   - le nombre de `status=sent`. S'il vaut 0, le contrôle est nul : le script le dit et sort en code 1, sauf avec `--sans-trafic`, quand aucun mail n'est attendu. Un journal vide ou un nom d'unité faux ne passe donc jamais pour un bon résultat ;
   - les lignes `status=bounced` ou `status=expired` hors `relay=none` : 0 attendu, sinon code 1. L'expiration s'écrit `status=expired, returned to sender`, sans champ `relay=` ;
   - les livraisons hors des transports internes : 0 attendu, sinon code 1. Par une socket Unix, Postfix écrit `relay=<myhostname>[private/amnesic-relay/lmtp]` : le script cherche `[private/amnesic-relay`, et la forme est confirmée sur le banc ;
   - à part, sans effet sur le code de sortie, les lignes `status=bounced` avec `relay=none` : d'abord le courrier local de la machine, puis les autres, avec leur destinataire. Chacune est expliquée.

   [9.1](009-01-recette-de-bout-en-bout.md) (point 12) complète ce script par la recherche des mails absents de l'API.
8. **Consommateurs** : le format (`version: 1`) est documenté dans le README. Le fichier est lu par les mesures de bascule de [1.7](001-07-strategie-de-bascule-et-communication.md), la recette de [9.1](009-01-recette-de-bout-en-bout.md), l'observation de [9.4](009-04-observation-et-vidange.md) et le relais Elixir ([7.9](007-09-ping-de-sante.md)). Le relais ajoute `pending` du transport à son `pending`, envoie `postfix_pending` et `oldest_pending_s` ([4.5](004-05-ping-de-sante.md)), et la page Statut les affiche ([5.9](005-09-page-statut.md)). Le relais PHP n'est pas modifié.
9. **Sauvegarde** : les scripts sont dans `/usr/local/lib/amnesic`, déjà couvert ; les deux unités `amnesic-queue-check.service` et `.timer` le sont par `machine.conf` (`/etc/systemd/system/amnesic-*`, [2.5](002-05-sauvegardes-hors-de-la-maison.md)) ; le fragment de [8.1](008-01-installation-et-socle-sans-envoi.md) ne gagne que `/etc/default/amnesic-queue-check`, car un chemin cité par deux fragments est une erreur. Rien de `/run/amnesic` n'est sauvegardé.

## Comportements à préserver

| Comportement | V1 | V2 | Décision |
|---|---|---|---|
| `bin/status.php`, `pending`/`failed` du ping | comptés dans Mailpit | inchangés jusqu'au retrait du relais PHP ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) : il ne lit pas le fichier | à préserver (contrat gelé) |
| Mail en attente avant la réception | impossible | compté par le relais Elixir dans `pending` et « File Postfix » ; confirmé ici en préproduction | écart EC-23 du registre de [1.3](001-03-specification-du-contrat-v1.md), visible au jalon 9 |
| `null` = inconnu (R-HB-05) | compteurs du ping | `ok: false` et `null` dans le fichier ; clé absente = inconnu | même règle |
| Journal sans inondation (R-HB-07) | rappel toutes les 10 min | même rythme pour `amnesic-queue-check` | à préserver |

## Tests

- **Unitaires** (`v2/postfix/supervision/tests/`, lancés dans le job de [8.9](008-09-ci-de-la-configuration-postfix.md)), sur des sorties `postqueue -j` enregistrées :
  - file vide : chaque transport configuré présent, compteurs à 0 ;
  - ligne de préproduction retirée de `transport_maps` : la clé `amnesic_preprod` disparaît ;
  - un mail `deferred` vieux de 20 min ;
  - mails mêlés `amnesic` et `amnesic_preprod`, et destinataires des deux transports dans un même mail ;
  - valeur de transport à deux `:` (`amnesic_preprod:unix:private/…`) : clé `amnesic_preprod`, sans aucun remplacement ;
  - ligne JSON illisible ; `postqueue` en échec ; avertissement `Mail system is down` ; place insuffisante.

  Pour chacun : JSON attendu, lignes de journal attendues et code de sortie, avec une horloge simulée pour le rappel à 10 min. Le code est 1 pour un dépassement de `amnesic`, `postqueue` en échec ou la place insuffisante, 0 pour un dépassement du seul `amnesic_preprod` ; le JSON est écrit dans tous les cas.
- **Unitaires de `comptage`**, sur des journaux enregistrés : journal vide → code 1, et code 0 avec `--sans-trafic` ; trafic sain → code 0 ; un `status=bounced` du transport `amnesic`, un `status=expired` et une livraison par un autre `relay=` → code 1 chacun ; `relay=none` local ou non → compté à part, code 0.
- **Intégration** sur le banc de [8.1](008-01-installation-et-socle-sans-envoi.md), complété en [8.3](008-03-transport-lmtp-et-file.md) et [8.6](008-06-chaine-de-preproduction.md) : relais du banc arrêté et un mail injecté → `deferred = 1`, puis `oldest_pending_s` croissant ; avec `QUEUE_WARN_AFTER=60`, un seul WARN, puis un INFO après redémarrage du relais et `postqueue -f`.
- **Sur la machine**, chaîne de préproduction : minuteur actif, fichier rafraîchi chaque minute ; `amnesic-relay-preprod` arrêté plus de 15 min avec un mail en file → WARN, rappel, INFO au retour, aucune notification ; page Statut de préproduction comme au critère ci-dessous.
- **Sur la machine**, transport de production, dont le relais est arrêté jusqu'à [9.1](009-01-recette-de-bout-en-bout.md) : un mail d'essai laissé en file plus de 15 min → WARN, unité en échec et notification reçue sur le téléphone de l'exploitant. Le mail est ensuite supprimé ([8.3](008-03-transport-lmtp-et-file.md), point 6), et l'unité repasse sans erreur.

## Critères d'acceptation

- [ ] `systemctl list-timers amnesic-queue-check.timer` montre un prochain passage à moins d'une minute.
- [ ] `/run/amnesic/postfix-queue.json` est un JSON valide, en `0644`, et sa date de modification (`stat -c %y`) avance chaque minute.
- [ ] Relais de préproduction arrêté plus de 15 min : un WARN, un rappel 10 min plus tard, un INFO au retour, aucune autre ligne et aucune notification.
- [ ] Un mail d'essai retenu plus de 15 min pour le transport `amnesic` : notification reçue sur le téléphone de l'exploitant, puis mail supprimé.
- [ ] Postfix arrêté : `"ok": false`, compteurs `null`, WARN, notification.
- [ ] `comptage` sort en code 1 sur un journal vide, et en code 0 sur la journée d'une chaîne de préproduction saine.
- [ ] Contrôle renvoyé ici par [7.11](007-11-installation-et-mise-en-service.md) : la page Statut de préproduction affiche pour `elixir-preprod` « File Postfix » à 0 et « Plus ancien en attente » vide au repos. Avec `RELAY_QUEUE_MAX_BYTES=1` et le relais redémarré, un mail reste en file (`452 4.3.1`) : « File Postfix » passe à 1 et « Plus ancien en attente » grandit à chaque ping. Un relais arrêté ne le montrerait pas : il n'envoie aucun ping. Réglage rétabli et relais redémarré, les deux reviennent à leur valeur de repos. EC-23 est marqué confirmé au registre.
- [ ] Le tableau des commandes est dans `v2/postfix/supervision/README.md`, et chaque commande a été lancée une fois sur la machine.
- [ ] Les tests unitaires et d'intégration sont verts ; [8.9](008-09-ci-de-la-configuration-postfix.md) les branche en CI.

## Points d'attention

- **Pas de champ transport** dans `postqueue -j` (à vérifier) : d'où la résolution par la table. Un mail à deux domaines de transports différents compte dans les deux.
- **`active` n'est pas un retard**. Pendant une rafale, un mail peut y rester quelques secondes. Le seuil de 15 min porte sur l'âge, pas sur la taille de la file.
- **Seuil et délais** : `maximal_backoff_time = 1h` ([8.3](008-03-transport-lmtp-et-file.md)). Un WARN veut dire « relais absent, ou qui répond `4xx`, depuis 15 min ou plus » ; il ne faut pas attendre le passage suivant de la file pour réagir (`postqueue -f`).
- **Jusqu'à [9.1](009-01-recette-de-bout-en-bout.md)**, le transport `amnesic` n'a pas de relais en marche : tout mail d'essai qui y attend déclenche le WARN et la notification. C'est voulu : il rappelle de le supprimer ([8.3](008-03-transport-lmtp-et-file.md), point 6).
- **Coût** : la durée d'un passage (`postqueue -j` chaque minute) sur une file de plusieurs milliers de mails est mesurée en [9.1](009-01-recette-de-bout-en-bout.md), sur la chaîne de préproduction (relais de préproduction arrêté, environ 5000 petits mails). La période d'une minute y est confirmée ou allongée, et la mesure est notée au README de `v2/postfix`.
- 🔒 Le conteneur du relais ne reçoit que le fichier, jamais `postqueue` ni la socket `showq` ([D21](001-01-decisions-architecture.md)).
