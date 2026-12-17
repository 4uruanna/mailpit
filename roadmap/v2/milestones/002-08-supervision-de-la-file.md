# Étape 2.8 — Supervision de la file

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.3](002-03-transport-vers-mailpit-et-file.md), [2.6](002-06-chaine-de-preproduction.md), [D21](001-01-decisions-architecture.md) · **Taille** : S

## Objectif

Chaque minute, l'hôte calcule, pour chaque transport interne, le nombre de mails qui attendent dans la file Postfix et l'âge du plus ancien. Il écrit le résultat dans `/run/amnesic/postfix-queue.json`, lisible par le relais. Au-delà de 15 minutes d'attente, une ligne WARN part dans journald, sans inonder le journal. Les commandes d'exploitation de la file sont écrites et testées.

## Existant V1

- **Aucune file avant Mailpit** : en V1, Mailpit accepte ou refuse pendant la session SMTP. Rien n'attend entre Internet et Mailpit.
- **Compteurs du relais** :
  - [`bin/status.php`](../../../relay/bin/status.php) affiche `En attente (pas encore enregistrés par l'API) : N` et `Refusés par l'API (tag « relay-failed ») : N`, puis 20 lignes au plus ;
  - le ping de santé ([`Heartbeat.php`](../../../relay/src/Heartbeat.php)) envoie `pending` et `failed`, comptés dans Mailpit. Ils valent `null` si Mailpit ne répond pas (R-HB-05), et la page Statut affiche alors « inconnu » (Q-09).
- **Journal sans inondation** (R-HB-07) : premier échec, rappel toutes les 10 minutes, ligne de rétablissement (`ping de santé envoyé sans les compteurs : …`).
- **Contrôles de la [Partie 5](../../../docs/mailpit/05-maintenance.md)** : `systemctl status mailpit`, `ss -ltnp`, `journalctl -u mailpit -p warning`. Aucun ne voit une file.

## Travail à réaliser

1. **Script** `v2/postfix/supervision/queue-check` ([D19](001-01-decisions-architecture.md)), installé en `/usr/local/lib/amnesic/queue-check`. Il est écrit en Python 3, bibliothèque standard seule (`python3` est déjà présent sur l'hôte pour Certbot, à vérifier hors venv).
   - Il lance `postqueue -j` : un objet JSON par mail, avec `queue_name`, `queue_id`, `arrival_time`, `message_size`, `sender` et `recipients[]` (`address`, `delay_reason`). Noms des champs à vérifier sur la version de Debian 13.
   - Il rattache chaque destinataire à un transport interne avec `postmap -q <domaine>` sur la table `transport_maps` de [2.6](002-06-chaine-de-preproduction.md). Sans réponse, il prend `relay_transport`. Les deux valeurs sont relues par `postconf -h` à chaque passage, sans valeur figée : le script ne recopie aucune règle de domaine.
   - La clé est le nom du service, pris avant le premier `:` de la valeur (`mailpit_preprod:[127.0.0.1]:1026` donne `mailpit_preprod`), avec `_` remplacé par `-` : `mailpit`, `mailpit-preprod`. La même règle donnera `amnesic` et `amnesic-preprod` en [8.1](008-01-transport-lmtp-et-file.md).
   - L'ensemble des clés est celui des transports configurés : le service de `postconf -h relay_transport` et ceux des valeurs de `postmap -s` sur chaque table de `transport_maps`, relus à chaque passage. Chacun est écrit même sans mail en file (compteurs à 0, `oldest_pending_s` à `null`). Un transport qui n'est plus configuré disparaît du fichier : le relais ([7.9](007-09-ping-de-sante.md)) lit une clé absente comme « inconnu », jamais comme 0.
   - Par transport, il compte `pending` (mails), `deferred`, `active` et `oldest_pending_s`, à partir du plus petit `arrival_time`. Il compte aussi `hold` et `corrupt` pour toute la file.
   - Il ajoute `queue_free_bytes` (espace libre de `/var/spool/postfix`) et `queue_minfree` (`postconf -h queue_minfree`).
2. **Fichier** `/run/amnesic/postfix-queue.json`, en mode `0644`, écrit de façon atomique (fichier temporaire puis `rename`) :

   ```json
   {"version": 1, "generated_at": "AAAA-MM-JJTHH:MM:SSZ", "ok": true,
    "transports": {"mailpit": {"pending": 2, "deferred": 2, "active": 0, "oldest_pending_s": 1260},
                   "mailpit-preprod": {"pending": 0, "deferred": 0, "active": 0, "oldest_pending_s": null}},
    "hold": 0, "corrupt": 0, "queue_free_bytes": 41234567168, "queue_minfree": 1073741824}
   ```

   - Si `postqueue` échoue (Postfix arrêté) : `"ok": false` et compteurs à `null`, comme R-HB-05. Un fichier absent ou vieux de plus de 3 minutes veut dire « inconnu ».
   - `/run/amnesic` est créé par `/etc/tmpfiles.d/amnesic.conf` (`d /run/amnesic 0755 root root -`), car `/run` est vidé au démarrage.
3. **Unités systemd de l'hôte** (jamais dans un conteneur, [D21](001-01-decisions-architecture.md)) :
   - `amnesic-queue-check.service` : `Type=oneshot`, `ExecStart=/usr/local/lib/amnesic/queue-check`, `EnvironmentFile=-/etc/default/amnesic-queue-check`, durcissement (`ProtectSystem=strict`, `ReadWritePaths=/run/amnesic`, `NoNewPrivileges=yes`, `PrivateTmp=yes`). Compatibilité avec `postqueue` à vérifier.
   - `amnesic-queue-check.timer` : `OnCalendar=*:*:00`, `AccuracySec=1s`. Activation : `sudo systemctl enable --now amnesic-queue-check.timer`.
4. **Alerte journald**. Le seuil vaut `QUEUE_WARN_AFTER=900` secondes (réglable dans `/etc/default/amnesic-queue-check`). Les lignes sont écrites sur la sortie standard avec le préfixe de priorité `<4>` (warning) ou `<6>` (info) :
   - premier dépassement : `<4>WARN file postfix : 2 mail(s) en attente vers mailpit, le plus ancien depuis 21 min (<delay_reason du plus ancien>)` ;
   - rappel toutes les 10 minutes tant que le seuil reste dépassé ;
   - retour sous le seuil : `<6>INFO file postfix revenue sous le seuil (mailpit)` ;
   - même règle pour `postqueue` en échec, et pour `queue_free_bytes < 2 × queue_minfree`.

   L'état (heure du dernier WARN par motif) est gardé dans `/run/amnesic/queue-check.state`.
5. **Commandes d'exploitation**, dans `v2/postfix/supervision/README.md` (reprises en Partie 5 par [2.12](002-12-bascule-documentation-et-observation.md)) :

   | Besoin | Commande | Remarque |
   |---|---|---|
   | Résumé de la supervision | `cat /run/amnesic/postfix-queue.json` | mis à jour chaque minute |
   | Alertes récentes | `journalctl -u amnesic-queue-check --since "1 hour ago" -p warning` | |
   | Voir la file | `sudo postqueue -p` (ou `mailq`) | |
   | File en JSON | `sudo postqueue -j` | |
   | Répartition par domaine et par âge | `sudo qshape deferred` | paquet fournissant `qshape` à vérifier |
   | Lire un mail en file | `sudo postcat -vq <ID de file>` | contenu de tiers : ne pas copier hors du serveur |
   | Relancer la livraison | `sudo postqueue -f` ; un seul mail : `sudo postqueue -i <ID de file>` | après le retour de Mailpit |
   | Raisons des reports | `journalctl -u postfix@- --since today \| grep 'status=deferred'` | nom d'unité à vérifier en [2.1](002-01-installation-et-socle-sans-envoi.md) (Debian sans rsyslog) |
   | Rebonds (doit rester à 0) | `journalctl -u postfix@- --since today \| grep 'status=bounced' \| grep -vc 'relay=none'` | mesure de [1.7](001-07-strategie-de-bascule-et-communication.md) |
   | Courrier local refusé | `journalctl -u postfix@- --since today \| grep 'status=bounced' \| grep 'relay=none'` | courrier du serveur (cron, `root`) et rebonds sans issue ([2.1](002-01-installation-et-socle-sans-envoi.md)) : chaque ligne est expliquée |
   | Supprimer un mail | `sudo postsuper -d <ID de file>` | **interdit hors procédure écrite** : perte du mail ([D8](001-01-decisions-architecture.md)) |

6. **Consommateurs** : documenter le format (`version: 1`) dans le README. Le fichier est lu par :
   - les mesures de bascule de [1.7](001-07-strategie-de-bascule-et-communication.md) et l'observation de [2.12](002-12-bascule-documentation-et-observation.md) ;
   - le relais Elixir ([7.9](007-09-ping-de-sante.md), monté en lecture seule par [8.1](008-01-transport-lmtp-et-file.md)), qui ajoute `pending` de la file à son `pending` et envoie `postfix_pending` et `oldest_pending_s` ([4.5](004-05-ping-de-sante.md)), affichés par la page Statut ([5.9](005-09-utilisateurs-et-page-statut.md)).

   Le relais PHP n'est pas modifié.

## Comportements à préserver

| Comportement | V1 | Jalon 2 | Décision |
|---|---|---|---|
| `bin/status.php`, `pending`/`failed` du ping | comptés dans Mailpit | inchangés : le relais PHP ne lit pas le fichier | à préserver (contrat gelé) |
| Mail en attente avant Mailpit | impossible | possible, invisible dans `pending` et `bin/status.php` jusqu'au jalon 8 | écart temporaire EC-23 du registre de [1.3](001-03-specification-du-contrat-v1.md), ouvert ici et clos au jalon 8 (préproduction en [8.1](008-01-transport-lmtp-et-file.md), production au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md)) ; couvert par le WARN |
| `null` = inconnu (R-HB-05) | compteurs du ping | `ok: false` et `null` dans le fichier | même règle |
| Journal sans inondation (R-HB-07) | rappel toutes les 10 min | même rythme pour `amnesic-queue-check` | à préserver |

## Tests

- **Unitaires** (`v2/postfix/supervision/tests/`, lancés dans le job de [2.9](002-09-ci-de-la-configuration-postfix.md)), sur des sorties `postqueue -j` enregistrées :
  - file vide : chaque transport configuré présent, compteurs à 0 ;
  - transport retiré de `transport_maps` : sa clé disparaît ;
  - un mail `deferred` vieux de 20 min ;
  - mails mêlés `mailpit` et `mailpit-preprod` ;
  - valeur de transport à deux `:` (`amnesic_preprod:unix:private/…`) : clé `amnesic-preprod` ;
  - destinataires de transports différents dans un même mail ;
  - ligne JSON illisible ;
  - `postqueue` en échec.

  Pour chacun : JSON attendu et lignes de journal attendues, avec une horloge simulée pour le rappel à 10 min.
- **Intégration** sur le banc de [2.1](002-01-installation-et-socle-sans-envoi.md), complété en [2.3](002-03-transport-vers-mailpit-et-file.md) et [2.6](002-06-chaine-de-preproduction.md) :
  - Mailpit arrêté et un mail injecté : `deferred = 1`, puis `oldest_pending_s` croissant ;
  - avec `QUEUE_WARN_AFTER=60` : un seul WARN, puis un INFO après redémarrage de Mailpit et `postqueue -f`.
- **Sur le serveur** ([2.10](002-10-recette-sur-port-d-essai.md)) : minuteur actif, fichier rafraîchi chaque minute, WARN observé pendant la panne simulée.

## Critères d'acceptation

- [ ] `systemctl list-timers amnesic-queue-check.timer` montre un prochain passage à moins d'une minute.
- [ ] `/run/amnesic/postfix-queue.json` est un JSON valide, en `0644`, et sa date de modification (`stat -c %y`) avance chaque minute.
- [ ] Mailpit arrêté plus de 15 min sur le port d'essai : un WARN, un rappel 10 min plus tard, un INFO au retour, et aucune autre ligne.
- [ ] Postfix arrêté : `"ok": false`, compteurs `null`, WARN.
- [ ] Le tableau des commandes est dans `v2/postfix/supervision/README.md`, et chaque commande a été lancée une fois sur le serveur.
- [ ] L'écart temporaire sur `pending` est inscrit au registre sous EC-23, « visible au jalon 2 ».
- [ ] Les tests unitaires et d'intégration sont verts sur le banc ; [2.9](002-09-ci-de-la-configuration-postfix.md) les branche en CI (S17).

## Points d'attention

- **Pas de champ transport** dans `postqueue -j` (à vérifier) : d'où la résolution par la table. Un mail à deux domaines de transports différents compte dans les deux.
- **`active` n'est pas un retard**. Pendant une rafale, un mail peut y rester quelques secondes. Le seuil de 15 min porte sur l'âge, pas sur la file.
- **Le seuil et le backoff** : `maximal_backoff_time = 1h` ([2.3](002-03-transport-vers-mailpit-et-file.md)). Un WARN veut dire « Mailpit absent depuis 15 min ou plus » ; il ne faut pas attendre le passage suivant de la file pour réagir (`postqueue -f`).
- **Coût** : `postqueue -j` chaque minute sur une file de plusieurs milliers de mails reste à mesurer en 2.10 (à vérifier).
- 🔒 Le conteneur du relais ne reçoit que le fichier, jamais `postqueue` ni le socket `showq` ([D21](001-01-decisions-architecture.md)).
