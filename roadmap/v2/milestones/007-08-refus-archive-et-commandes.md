# Étape 7.8 — Refus, archive et commandes

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.3](007-03-file-d-attente-postgresql.md) (états et transitions), [7.6](007-06-worker-et-client-api.md) (refus et livraison), [7.1](007-01-application-configuration-et-deploiement.md) (release, `rpc`) · **Taille** : M

## Objectif

Les mails refusés restent dans la file à l'état `failed`, avec leur raison, jusqu'à ce qu'un humain les relance ou les supprime. Les mails livrés restent en base à l'état `relayed` : c'est l'archive, bornée à 7 jours après réception, 4096 mails et un plafond en octets ([D7](001-01-decisions-architecture.md)). Les mails en attente ou refusés ne sont jamais purgés automatiquement : une alerte les signale. Cinq commandes d'exploitation remplacent `status.php`, `retry-failed.php` et l'interface de Mailpit : `status`, `retry-failed`, `resend`, `show` et `purge`. Après [9.4](009-04-observation-et-vidange.md), l'archive est la seule source de rejeu : elle remplace Mailpit. C'est vérifiable : `status` affiche les sections attendues, un refus relancé par `retry-failed` est livré, et l'archive ne dépasse jamais ses bornes.

## Existant V1

- **Refus** ([`Worker.php`](../../../relay/src/Worker.php)) : le tag `relay-failed` est posé dans Mailpit, et la raison n'existe que dans le journal : `mail <id> refusé par l'API (<raison>) : tag « relay-failed » posé dans Mailpit`. Si le tag n'a pas pu être posé, le journal porte `tag d'échec non posé (…), nouvel essai au prochain passage`.
- **Copie des mails** : Mailpit garde tous les mails, quel que soit leur état, et supprime les plus anciens au-delà de 4096 mails ou de 7 jours (`MP_MAX_MESSAGES`, `MP_MAX_AGE`, Q-02). D'où la seule perte possible de la chaîne V1 : un mail en attente supprimé par Mailpit pendant une longue panne de l'API.
- **[`bin/status.php`](../../../relay/bin/status.php)** (R-CLI-01), lancé par `sudo podman exec mailpit-relay php /app/bin/status.php` ([Partie 7](../../../docs/mailpit/07-relay.md)) :
  - section `En attente (pas encore enregistrés par l'API) : <n>` ;
  - section `Refusés par l'API (tag « relay-failed ») : <n>` ;
  - dans chaque section, au plus 20 lignes `  <ID>  <Created sur 19 caractères>  <sujet sur 60>`, les plus récents d'abord, puis `  … et <n> autre(s)` ;
  - en fin de sortie : `Le détail des erreurs est dans les logs : journalctl -u mailpit-relay` ;
  - la commande marche relais arrêté (elle lit Mailpit). Avec une configuration invalide, elle affiche une trace PHP brute.
- **[`bin/retry-failed.php`](../../../relay/bin/retry-failed.php)** (R-CLI-02) : retire seulement le tag d'échec, par lots de 100 ; `Mailpit n'a pas retiré le tag de <ID> : arrêt.` et code 1 si un ID revient ; réveille le relais par `SIGUSR1` au PID 1, puis affiche `<n> mail(s) remis en attente.` ; le mail repart aussitôt, sans attendre de délai.
- **Renvoyer un mail précis** (R-TAG-02) : retirer son tag `relayed` dans Mailpit, et l'API répond doublon. C'est l'étape 5.3 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md). C'est aussi le moyen d'obtenir la version complète d'un mail tronqué ([7.7](007-07-troncature.md)).
- **Lire ou exporter un mail** : l'interface web de Mailpit, par tunnel SSH.
- Aucun test automatisé ne couvre les deux scripts.

## Travail à réaliser

1. **Refus** (`mark_failed/2` de [7.3](007-03-file-d-attente-postgresql.md)) : la ligne garde `reason`, `failed_at`, `attempts` et `api_seen`. Les raisons possibles :
   - refus de l'API, avec le texte de [7.6](007-06-worker-et-client-api.md) ou de [7.7](007-07-troncature.md) ;
   - `analyse impossible : …` ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ;
   - `ID invalide`, `brut corrompu` ([7.3](007-03-file-d-attente-postgresql.md), [7.6](007-06-worker-et-client-api.md)).

   Les lignes de journal sont celles de [7.6](007-06-worker-et-client-api.md).
2. **Archive** : `mark_relayed/2` passe le mail en `relayed` avec `relayed_at` (et `truncated`, [7.7](007-07-troncature.md)). Le brut et l'analyse figée sont gardés : c'est ce qui permet `resend` et l'export `.eml`.
3. **Variables**, validées par `AmnesicRelay.Config` ([7.1](007-01-application-configuration-et-deploiement.md)), noms proposés :

   | Variable | Défaut | Règle |
   |---|---|---|
   | `RELAY_ARCHIVE_MAX_AGE_DAYS` | `7` | entier de 0 à 7, compté depuis `Created` ; `0` = pas d'archive (un mail livré est supprimé aussitôt) ; au-delà de 7, `configuration invalide` ([D7](001-01-decisions-architecture.md)) |
   | `RELAY_ARCHIVE_MAX_MESSAGES` | `4096` | entier ≥ 0 ; `0` = sans limite en nombre |
   | `RELAY_ARCHIVE_MAX_BYTES` | `5368709120` (5 Gio, à dimensionner avec le budget disque de [2.4](002-04-serveur-postgresql.md) ; 1 Gio en préproduction, [7.11](007-11-installation-et-mise-en-service.md)) | entier ≥ 0, brut et analyse figée comptés ; `0` = sans limite |

   La durée de 7 jours vient d'une seule constante, citée par les textes de [9.6](009-06-documentation-de-la-reception.md).
4. **Purge de l'archive** (`AmnesicRelay.Archive`, enfant de `Delivery.Supervisor`) :
   - **quand** : après chaque livraison (nombre et octets) et toutes les 15 min (âge) ;
   - **ordre** : du `Created` le plus ancien au plus récent ;
   - **retrait** : `DELETE` par lots de 100 mails `relayed`, chacun en une courte transaction ; le brut part avec, par la suppression en cascade ([7.3](007-03-file-d-attente-postgresql.md)). La purge ne prend jamais la ligne `relay_state` : elle ne fait jamais attendre une validation LMTP ;
   - **journal**, un résumé par passage : `INFO archive : <n> mail(s) supprimé(s) (plus de 7 jours | plus de 4096 mails | plus de <x> octets)`.
5. **Jamais de purge automatique des mails en attente ou refusés** : à la place, un WARN signale chaque mail `pending` ou `failed` vieux de plus de `RELAY_ARCHIVE_MAX_AGE_DAYS` jours : `WARN <n> mail(s) en attente ou refusé(s) depuis plus de 7 jours : voir amnesic-relay status`. Il est écrit au démarrage, puis toutes les 24 h tant que la situation dure. Le compteur `failed` du ping ([7.9](007-09-ping-de-sante.md)) rend aussi les refusés visibles sur la page Statut.
6. **Commandes** (`AmnesicRelay.Cli`) :
   - des scripts `rel/overlays/bin/<commande>` appellent `bin/amnesic_relay rpc` dans le nœud qui tient le verrou de la base. Ils sont lancés depuis l'hôte par `amnesic-relay <commande>` ([7.11](007-11-installation-et-mise-en-service.md)) ;
   - les arguments sont validés dans le script (ID `^[A-Za-z0-9_-]{1,64}$`, options d'une liste fermée, horodatage ISO 8601), puis passés comme une liste de chaînes : rien d'autre n'entre dans l'expression évaluée ;
   - résultats sur stdout, erreurs sur stderr, code 0 ou 1. La transmission du code de sortie par `rpc` est à vérifier ; sinon, le script lit un statut final convenu ;
   - relais arrêté : `status` et `show` lisent la base en transaction en lecture seule, par le conteneur ponctuel que lance la commande hôte ([7.11](007-11-installation-et-mise-en-service.md)). Les commandes qui modifient la file refusent : `le relais ne tourne pas : systemctl start <unité>, puis relancez la commande`, code 1 ;
   - `<unité>` est la valeur de `RELAY_UNIT_NAME` ([7.1](007-01-application-configuration-et-deploiement.md)) : `amnesic-relay`, ou `amnesic-relay-preprod` en préproduction, jamais un nom écrit en dur. Il en va de même pour `journalctl -u <unité>` dans `status`.
7. **`status [--all] [--json] [--check]`** :

   ```
   En attente (pas encore enregistrés par l'API) : 3
     <ID>  <Created>  <sujet sur 60>  essai 4 : API (message) injoignable : …
   Refusés par l'API : 1
     <ID>  <Created>  <sujet sur 60>  <raison sur 80>
   Livrés, gardés dans l'archive : 812 (1,2 Gio ; 7 jours, 4096 mails au plus)
   File de Postfix (transport amnesic) : 0 en attente (lue il y a 40 s)
   File du relais : 15 Mio sur 5 Gio (plafond)

   Le détail des erreurs est dans les logs : journalctl -u <unité>
   ```

   - comme en V1 : 20 lignes au plus par section, les plus récents d'abord, puis `  … et <n> autre(s)` ; `--all` lève la limite ;
   - le sujet vient de l'analyse figée, ou vaut `(non analysé)` ; les compteurs viennent de `counts/0` ([7.3](007-03-file-d-attente-postgresql.md)) ; la ligne de la file de Postfix vient du lecteur de [7.9](007-09-ping-de-sante.md) ; base injoignable : `base du relais indisponible : <erreur>` et code 1 ;
   - les lignes de détail sont tirées de l'ID, de `Created`, du sujet et de la raison, jamais du corps ;
   - `--json` sert aux scripts de recette ([9.1](009-01-recette-de-bout-en-bout.md)) ;
   - `--check` sert à la sonde du point 12 : une ligne `WARN <motif>` par anomalie et le code 1, ou aucune ligne et le code 0 ;
   - avec une configuration invalide : `configuration invalide : …` et code 1.
8. **`retry-failed [--reparse] [ID…]`** :
   - sans ID, tous les mails `failed` ; `requeue/1` remet `attempts` et `analysis_attempts` à 0 et rend le mail échu, puis le worker est réveillé ;
   - sortie identique à la V1 : `<n> mail(s) remis en attente.` ; un mail déjà en attente est compté à part, ce qui rend la commande idempotente ;
   - `--reparse` efface l'analyse figée avant la remise en attente. Il n'est permis que si `api_seen` est faux, sinon `<ID> : déjà accepté par l'API, --reparse refusé (analyse figée)`, le mail reste `failed` et le code final vaut 1 ([D12](001-01-decisions-architecture.md)) ;
   - un mail refusé pour `analyse impossible` n'a pas d'analyse figée : `retry-failed` seul le fait réanalyser par la release en place.
9. **`resend ID… | resend --since <horodatage>`** :
   - `relayed` → `pending` par `requeue/1`, avec le JSON figé intact. L'API répond `duplicate`, ou `updated` pour remplacer une version tronquée (MSG-13, [7.7](007-07-troncature.md)) ;
   - `--since` renvoie les mails archivés depuis cette date. C'est le filet après une restauration de la base de l'API, dans la limite de 7 jours ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ;
   - erreurs : `<ID> : introuvable dans l'archive`, ou `<ID> : refusé, utilisez retry-failed`.
10. **`show ID [--eml | --json]`** :
    - par défaut, un résumé : état, `Created`, enveloppe et `XFORWARD`, taille et SHA-256 du brut, essais, dernière erreur ou raison, `api_seen`, `truncated`, puis la table des pièces (PartID, `Kind`, taille, nom) ;
    - `--eml` écrit le brut sur stdout, à rediriger dans un fichier (`amnesic-relay show <ID> --eml > mail.eml`) ; `--json` écrit le JSON figé ;
    - l'accès SSH qui permet ces commandes est documenté en [10.1](010-01-tutoriel-d-installation-v2.md).
11. **`purge --archive | purge ID… [--force]`** :
    - sans `--force`, rien n'est supprimé : la commande liste ce qui le serait ;
    - avec `--force`, le mail est supprimé dans n'importe quel état, par le même chemin que la purge automatique ; `--archive --force` vide l'archive ;
    - journal : `WARN purge manuelle : mail <ID> (<état>) supprimé de la file`.

    Sert pour abandonner un refus expliqué, pour une demande d'effacement, ou pour rendre de la place en urgence.
12. **Sonde horaire** `amnesic-relay-check` (nom proposé), pour l'instance de production seule. Les lignes du journal ne préviennent personne : la sonde pousse l'alerte sur le téléphone de l'exploitant ([2.7](002-07-supervision-et-coupures.md), point 5).
    - `v2/relay/deploy/amnesic-relay-check.service` : `Type=oneshot`, `ExecCondition=/usr/bin/pg_isready -q`, `ExecStart=/usr/local/bin/amnesic-relay status --check`, `OnFailure=amnesic-alert@%n.service` ; `amnesic-relay-check.timer`, toutes les heures ;
    - motifs : un mail refusé ; un mail en attente depuis plus de 7 jours (seuil du point 5) ; base du relais indisponible ; file pleine, quand la place qui reste sous `RELAY_QUEUE_MAX_BYTES` est plus petite que `RELAY_LMTP_MAX_SIZE` ;
    - ce que d'autres sondes voient déjà n'est pas répété : PostgreSQL arrêté reste à `amnesic-db-check` ([2.4](002-04-serveur-postgresql.md) ; `ExecCondition=` saute alors le passage), la file de Postfix à `amnesic-queue-check` ([8.8](008-08-supervision-de-la-file.md)), le relais arrêté à l'alerte de son unité ([7.11](007-11-installation-et-mise-en-service.md), point 3) ;
    - la notification revient à chaque passage tant que le motif dure : un refus expliqué est relancé ou supprimé (`purge <ID> --force`) ;
    - unités écrites ici, installées en [7.11](007-11-installation-et-mise-en-service.md) (point 4) ; la minuterie n'est activée qu'avec le relais de production, en [9.1](009-01-recette-de-bout-en-bout.md) (point 2). Avant, `status --check` s'essaie en préproduction.

## Comportements à préserver

| Comportement | V1 | V2 | Écart |
|---|---|---|---|
| Refus définitif mis de côté, raison au journal | tag `relay-failed` | état `failed`, raison aussi en base | adapté |
| `retry-failed` : idempotent, renvoi immédiat, `<n> mail(s) remis en attente.` | `SIGUSR1` | réveil du worker, essais remis à 0 | non |
| `status` : deux sections, 20 lignes, `… et <n> autre(s)`, renvoi au journal | `journalctl -u mailpit-relay` | `journalctl -u <unité>` (`RELAY_UNIT_NAME`), sections ajoutées | adapté ([9.6](009-06-documentation-de-la-reception.md)) |
| `status` sans relais en marche | oui (lit Mailpit) | oui, lecture seule de la base | non |
| Renvoyer un mail précis | retirer `relayed` dans Mailpit | `resend <ID>` | oui : Exploitation (README) |
| Lire et exporter le brut | interface web de Mailpit | `show`, `--eml` | oui : Exploitation (README) |
| Rétention 7 jours et 4096 mails | sur tous les mails, en attente compris | sur l'archive seule ; en attente et refusés jamais purgés, alerte | changement volontaire, plus sûr : Exploitation (README) ; textes « 7 jours » revus en [9.6](009-06-documentation-de-la-reception.md) |
| Configuration invalide | trace PHP | `configuration invalide : …`, code 1 | amélioration |

## Tests

- **Portés** : aucun test V1. Les étapes de recette deviennent des tests ExUnit : 5.3 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) (`resend` donne `duplicate`, total inchangé) et la relance des refusés de la [Partie 7](../../../docs/mailpit/07-relay.md).
- **Nouveaux** (`v2-relay`, base de test, horloge injectée) :
  - archive : 4097 livraisons donnent 4096 mails gardés, le plus ancien supprimé avec son brut ; un mail daté de 7 jours et 1 ms est purgé au passage suivant ; le plafond en octets est respecté ;
  - la purge ne touche jamais les mails `pending` ni `failed`, même à 10 000 refusés : WARN écrit, puis répété au bout de 24 h simulées ;
  - une purge de 1000 mails pendant 8 validations LMTP : aucune validation ne dépasse 50 ms de plus que sans purge ;
  - `retry-failed` : refus `422`, correction de la fausse API, relance, livraison ; compteur remis à 0 ; deuxième appel à 0 mail ;
  - `--reparse` refusé si `api_seen` est vrai ; accepté sinon, l'analyse est recalculée ;
  - `resend` d'un mail tronqué après une hausse de la limite : `updated` ; `resend --since` : seuls les mails archivés après la date repartent ;
  - `show --eml` : octets identiques au brut de la file ; `show` d'un ID inconnu : code 1 ;
  - `purge` sans `--force` : rien n'est supprimé ;
  - `status` : format des lignes, 20 lignes au plus, `--json` valide, configuration invalide ou base injoignable donnant le code 1 ; avec `RELAY_UNIT_NAME=amnesic-relay-preprod`, renvoi à `journalctl -u amnesic-relay-preprod` ;
  - `status --check` : code 0 et aucune ligne au repos ; code 1 et un motif par cas pour un refusé, un mail en attente depuis 7 jours et 1 ms, une file pleine, une base injoignable ;
  - relais arrêté : `status` et `show` marchent ; `retry-failed`, `resend` et `purge` refusent avec le code 1 ;
  - arguments hostiles (`"`, `#{`, `;`) refusés par le script avant `rpc`.
- **Image** (`v2-images`) : les cinq scripts existent dans la release et répondent `--help`.
- **En préproduction**, depuis l'hôte : [7.11](007-11-installation-et-mise-en-service.md).

## Critères d'acceptation

- [ ] Les cinq commandes sont documentées par leur `--help`, dans l'image.
- [ ] L'archive respecte ses trois bornes dans les tests.
- [ ] Aucun mail en attente ou refusé n'est supprimé sans `purge --force` (test dédié).
- [ ] Les écarts du tableau, tous d'exploitation, sont notés pour le README de `v2/relay` (hors du registre de [1.3](001-03-specification-du-contrat-v1.md)), et [9.6](009-06-documentation-de-la-reception.md) a les noms exacts des commandes.

## Points d'attention

- **Promesse des 7 jours** : elle tient pour l'archive, comptée depuis la réception. Un mail refusé, lui, reste jusqu'à son traitement. Les textes de [9.6](009-06-documentation-de-la-reception.md) doivent dire « 7 jours au plus après réception, sauf mail refusé en attente de traitement ».
- **Pas d'import depuis Mailpit** (option supprimée) : les mails reçus avant la bascule restent dans Mailpit, en lecture seule, pendant l'observation de [9.4](009-04-observation-et-vidange.md), puis disparaissent avec lui en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md). L'archive du relais ne couvre que les mails reçus depuis [9.3](009-03-bascule-de-production.md).
- **Sauvegardes** : la base du relais n'est pas sauvegardée ([D26](001-01-decisions-architecture.md)). L'archive n'est donc un filet que tant que la machine existe.
- **Place disque** : les lignes supprimées ne rendent la place qu'à PostgreSQL, après autovacuum ([2.4](002-04-serveur-postgresql.md)). `purge --archive --force` soulage la file en urgence, pas le disque.
- 🔒 `show` et `--eml` sortent des mails complets, donc des données personnelles. La commande hôte ne recopie que stderr dans journald, jamais stdout ; un fichier exporté se supprime après usage.
- `rpc` dépend du cookie de distribution vu par `podman exec` : même question qu'en [7.11](007-11-installation-et-mise-en-service.md) (à vérifier).
