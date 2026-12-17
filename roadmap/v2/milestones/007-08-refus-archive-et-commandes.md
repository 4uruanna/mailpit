# Étape 7.8 — Refus, archive et commandes

> **Jalon** : [Jalon 7 — Relais Elixir](007-relais-elixir.md) · **Dépend de** : [7.3](007-03-spool-durable.md) (états et transitions), [7.6](007-06-worker-et-client-api.md) (refus et livraison), [7.1](007-01-application-configuration-et-deploiement.md) (release, `rpc`, commande hôte `amnesic-relay`) ; [3.8](003-08-serveur-postgresql-et-sauvegardes.md) pour la politique de sauvegarde ([D26](001-01-decisions-architecture.md)) · **Taille** : M

## Objectif

Les mails refusés restent dans `failed/`, avec leur raison, jusqu'à ce qu'un humain les relance ou les supprime. Les mails livrés restent dans une archive bornée : 7 jours après réception au plus, 4096 mails et un plafond en octets. Les mails en attente ou refusés ne sont jamais purgés automatiquement : une alerte les signale. Cinq commandes d'exploitation remplacent `status.php`, `retry-failed.php` et l'interface de Mailpit : `status`, `retry-failed`, `resend`, `show` et `purge`. C'est vérifiable en préproduction : `amnesic-relay status` affiche les sections attendues, un refus relancé par `retry-failed` est livré, et l'archive ne dépasse jamais ses bornes.

## Existant V1

- **Refus** ([`Worker.php`](../../../relay/src/Worker.php)) : le tag `relay-failed` est posé dans Mailpit, et la raison n'existe que dans le journal : `mail <id> refusé par l'API (<raison>) : tag « relay-failed » posé dans Mailpit`. Si le tag n'a pas pu être posé, le journal porte `tag d'échec non posé (…), nouvel essai au prochain passage`.
- **Copie des mails** : Mailpit garde tous les mails, quel que soit leur état, et supprime les plus anciens au-delà de 4096 mails ou de 7 jours (`MP_MAX_MESSAGES`, `MP_MAX_AGE`, Q-02). D'où la seule perte possible de la chaîne V1 : un mail en attente supprimé par Mailpit pendant une longue panne de l'API.
- **[`bin/status.php`](../../../relay/bin/status.php)** (R-CLI-01), lancé par `sudo podman exec mailpit-relay php /app/bin/status.php` ([Partie 7](../../../docs/mailpit/07-relay.md)) :
  - section `En attente (pas encore enregistrés par l'API) : <n>` ;
  - section `Refusés par l'API (tag « relay-failed ») : <n>` ;
  - dans chaque section, au plus 20 lignes `  <ID>  <Created sur 19 caractères>  <sujet sur 60>`, les plus récents d'abord, puis `  … et <n> autre(s)` ;
  - en fin de sortie : `Le détail des erreurs est dans les logs : journalctl -u mailpit-relay` ;
  - la commande marche relais arrêté (elle lit Mailpit). Avec une configuration invalide, elle affiche une trace PHP brute.
- **[`bin/retry-failed.php`](../../../relay/bin/retry-failed.php)** (R-CLI-02) :
  - retire seulement le tag d'échec, par lots de 100 ;
  - `Mailpit n'a pas retiré le tag de <ID> : arrêt.` et code 1 si un ID revient ;
  - réveille le relais par `SIGUSR1` au PID 1, puis affiche `<n> mail(s) remis en attente.` ;
  - le mail repart aussitôt, sans attendre de délai.
- **Renvoyer un mail précis** (R-TAG-02) : retirer son tag `relayed` dans Mailpit, et l'API répond doublon. C'est l'étape 5.3 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md). C'est aussi le moyen d'obtenir la version complète d'un mail tronqué ([7.7](007-07-troncature.md)).
- **Lire ou exporter un mail** : l'interface web de Mailpit, par tunnel SSH.
- Aucun test automatisé ne couvre les deux scripts.

## Travail à réaliser

1. **Refus** (`mark_failed/2` de [7.3](007-03-spool-durable.md)) : `state.json` garde `reason`, `failed_at`, `attempts` et `api_seen` (champs de 7.3). Les raisons possibles :
   - refus de l'API, avec le texte de [7.6](007-06-worker-et-client-api.md) ou de [7.7](007-07-troncature.md) ;
   - `analyse impossible : …` ([7.5](007-05-arbre-mime-pieces-et-apercu.md)) ;
   - `ID invalide`, `brut corrompu`, `unité incomplète` ([7.3](007-03-spool-durable.md)).

   Les lignes de journal sont celles de [7.6](007-06-worker-et-client-api.md).
2. **Archive** :
   - `mark_delivered/1` range le mail dans `archive/<ID>/` avec `delivered_at` (et `truncated`, [7.7](007-07-troncature.md)), champs de 7.3 ;
   - le brut et `analysis.json` sont gardés : c'est ce qui permet `resend` et l'export `.eml`.
3. **Variables**, validées par `AmnesicRelay.Config` ([7.1](007-01-application-configuration-et-deploiement.md)), noms proposés :

   | Variable | Défaut | Règle |
   |---|---|---|
   | `RELAY_ARCHIVE_MAX_AGE_DAYS` | `7` | entier de 0 à 7, compté depuis `Created` ; `0` = pas d'archive (un mail livré est supprimé aussitôt) ; au-delà de 7, `configuration invalide` ([D26](001-01-decisions-architecture.md)) |
   | `RELAY_ARCHIVE_MAX_MESSAGES` | `4096` | entier ≥ 0 ; `0` = sans limite en nombre |
   | `RELAY_ARCHIVE_MAX_BYTES` | `5368709120` (5 Gio, à dimensionner avec le volume de [D29](001-01-decisions-architecture.md)) | entier ≥ 0, brut et analyse comptés ; `0` = sans limite |

   La durée de 7 jours vient d'une seule constante, citée par les textes de [8.7](008-07-documentation-du-relais-et-textes.md).
4. **Purge de l'archive** (`AmnesicRelay.Archive`, enfant de `Delivery.Supervisor`) :
   - **quand** : après chaque livraison (nombre et octets), toutes les 15 min (âge), et dès que l'espace libre passe sous 2 × `RELAY_SPOOL_MIN_FREE` ;
   - **ordre** : du `Created` le plus ancien au plus récent ;
   - **retrait** : le propriétaire du spool fait un renommage `archive/<ID>` → `trash/<ID>` par lots de 100, qui ne fait jamais attendre un `commit/2` ([7.3](007-03-spool-durable.md)) ;
   - **effacement** : un processus à part efface `trash/`. Il vérifie que chaque chemin est un dossier direct de `trash/` et ne suit aucun lien symbolique. Le dossier `trash/` de 7.3 est vidé au démarrage ;
   - **journal**, un résumé par passage : `INFO archive : <n> mail(s) supprimé(s) (plus de 7 jours | plus de 4096 mails | plus de <x> octets | espace disque)`.
5. **Jamais de purge automatique des mails en attente ou refusés** : à la place, un WARN signale chaque mail de `msgs/` ou de `failed/` vieux de plus de `RELAY_ARCHIVE_MAX_AGE_DAYS` jours : `WARN <n> mail(s) en attente ou refusé(s) depuis plus de 7 jours : voir amnesic-relay status`. Il est écrit au démarrage, puis toutes les 24 h tant que la situation dure. Le compteur `failed` du ping ([7.9](007-09-ping-de-sante.md)) rend aussi les refusés visibles sur la page Statut.
6. **Commandes** (`AmnesicRelay.Cli`) :
   - des scripts `rel/overlays/bin/<commande>` appellent `bin/amnesic_relay rpc` dans le nœud qui possède le spool. Ils sont lancés depuis l'hôte par `amnesic-relay <commande>` ([7.1](007-01-application-configuration-et-deploiement.md)) ;
   - les arguments sont validés dans le script (ID `^[A-Za-z0-9_-]{1,64}$`, options d'une liste fermée, horodatage ISO 8601), puis passés comme une liste de chaînes : rien d'autre n'entre dans l'expression évaluée ;
   - résultats sur stdout, erreurs sur stderr, code 0 ou 1. La transmission du code de sortie par `rpc` est à vérifier ; sinon, le script lit un statut final convenu ;
   - relais arrêté : `status` et `show` lisent le volume en lecture seule, par le conteneur ponctuel que lance la commande hôte ([7.1](007-01-application-configuration-et-deploiement.md), point 12). Les commandes qui modifient le spool refusent, car il n'a qu'un propriétaire : `le relais ne tourne pas : systemctl start <unité>, puis relancez la commande`, code 1 ;
   - `<unité>` est la valeur de `RELAY_UNIT_NAME` ([7.1](007-01-application-configuration-et-deploiement.md)) : `amnesic-relay`, ou `amnesic-relay-preprod` en préproduction, jamais un nom écrit en dur. Il en va de même pour `journalctl -u <unité>` dans `status`.
7. **`status [--all] [--json]`** :

   ```
   En attente (pas encore enregistrés par l'API) : 3
     <ID>  <Created>  <sujet sur 60>  essai 4 : API (message) injoignable : …
   Refusés par l'API : 1
     <ID>  <Created>  <sujet sur 60>  <raison sur 80>
   Livrés, gardés dans l'archive : 812 (1,2 Gio ; 7 jours, 4096 mails au plus)
   File Postfix (transport amnesic) : 0 en attente (lue il y a 40 s)
   Espace libre du spool : 37,5 Gio (seuil 2 Gio)

   Le détail des erreurs est dans les logs : journalctl -u <unité>
   ```

   - comme en V1 : 20 lignes au plus par section, les plus récents d'abord, puis `  … et <n> autre(s)` ; `--all` lève la limite ;
   - le sujet vient de l'analyse figée, ou vaut `(non analysé)` ; les compteurs viennent de `counts/0` ([7.3](007-03-spool-durable.md)) ; la ligne de la file Postfix vient du lecteur de [7.9](007-09-ping-de-sante.md) ;
   - les lignes de détail sont tirées de l'ID, de `Created`, du sujet et de la raison, jamais du corps ;
   - `--json` sert aux scripts de recette ([8.3](008-03-recette-de-bout-en-bout.md)) ;
   - avec une configuration invalide : `configuration invalide : …` et code 1.
8. **`retry-failed [--reparse] [ID…]`** :
   - sans ID, tous les mails de `failed/` ; `requeue/1` remet `attempts` à 0 et rend le mail échu, puis le worker est réveillé ;
   - sortie identique à la V1 : `<n> mail(s) remis en attente.` ; un mail déjà en attente est compté à part, ce qui rend la commande idempotente ;
   - `--reparse` supprime l'analyse figée avant la remise en attente. Il n'est permis que si `api_seen` est faux, sinon `<ID> : déjà accepté par l'API, --reparse refusé (analyse figée)`, le mail reste dans `failed/` et le code final vaut 1 ([D12](001-01-decisions-architecture.md)) ;
   - un mail refusé pour `analyse impossible` n'a pas d'analyse figée : `retry-failed` seul le fait réanalyser par la release en place.
9. **`resend ID… | resend --since <horodatage>`** :
   - `archive/` → `msgs/` par `requeue/1`, avec le JSON figé intact. L'API répond `duplicate`, ou `updated` pour remplacer une version tronquée (MSG-13, [7.7](007-07-troncature.md)) ;
   - `--since` renvoie les mails archivés depuis cette date. C'est le filet après une restauration de la base de l'API, dans la limite de 7 jours ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
   - erreurs : `<ID> : introuvable dans l'archive`, ou `<ID> : refusé, utilisez retry-failed`.
10. **`show ID [--eml | --json]`** :
    - par défaut, un résumé : état, `Created`, enveloppe et `XFORWARD` (`meta.json`), taille et SHA-256 du brut, essais, dernière erreur ou raison, `api_seen`, `truncated`, `origin` (`mailpit` pour un mail importé en [8.4](008-04-import-depuis-mailpit.md)), puis la table des pièces (PartID, `Kind`, taille, nom) ;
    - `--eml` écrit le brut sur stdout, à rediriger dans un fichier (`amnesic-relay show <ID> --eml > mail.eml`) ; `--json` écrit le JSON figé ;
    - l'accès SSH qui permet ces commandes est documenté en [9.1](009-01-tutoriel-d-installation-v2.md).
11. **`purge --archive | purge ID… [--force]`** :
    - sans `--force`, rien n'est supprimé : la commande liste ce qui le serait ;
    - avec `--force`, le mail est supprimé dans n'importe quel état, par le même chemin que la purge automatique ;
    - journal : `WARN purge manuelle : mail <ID> (<état>) supprimé du spool`.

    Sert pour abandonner un refus expliqué, ou pour une demande d'effacement.

## Comportements à préserver

| Comportement | V1 | V2 | Écart |
|---|---|---|---|
| Refus définitif mis de côté, raison au journal | tag `relay-failed` | `failed/`, raison aussi dans `state.json` | adapté |
| `retry-failed` : idempotent, renvoi immédiat, `<n> mail(s) remis en attente.` | `SIGUSR1` | réveil du worker, essais remis à 0 | non |
| `status` : deux sections, 20 lignes, `… et <n> autre(s)`, renvoi au journal | `journalctl -u mailpit-relay` | `journalctl -u <unité>` (`RELAY_UNIT_NAME`), sections ajoutées | adapté ([8.7](008-07-documentation-du-relais-et-textes.md)) |
| `status` sans relais en marche | oui (lit Mailpit) | oui, en lecture seule | non |
| Renvoyer un mail précis | retirer `relayed` dans Mailpit | `resend <ID>` | oui : Exploitation (README) |
| Lire et exporter le brut | interface web de Mailpit | `show`, `--eml` | oui : Exploitation (README) |
| Rétention 7 jours et 4096 mails | sur tous les mails, en attente compris | sur l'archive seule ; en attente et refusés jamais purgés, alerte | changement volontaire, plus sûr : Exploitation (README) ; textes « 7 jours » revus en [8.7](008-07-documentation-du-relais-et-textes.md) |
| Configuration invalide | trace PHP | `configuration invalide : …`, code 1 | amélioration |

## Tests

- **Portés** : aucun test V1. Les étapes de recette deviennent des tests ExUnit : 5.3 de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) (`resend` donne `duplicate`, total inchangé) et la relance des refusés de la [Partie 7](../../../docs/mailpit/07-relay.md).
- **Nouveaux** (`v2-relay`, spool en `tmp_dir`, horloge injectée) :
  - archive : 4097 livraisons donnent 4096 mails gardés, le plus ancien supprimé ; un mail daté de 7 jours et 1 ms est purgé au passage suivant ; le plafond en octets et la pression disque (espace simulé) sont respectés ;
  - la purge ne touche jamais `msgs/` ni `failed/`, même à 10 000 refusés : WARN écrit, puis répété au bout de 24 h simulées ;
  - `trash/` est vidé au démarrage ; un lien symbolique placé dans `trash/` n'est pas suivi ;
  - `retry-failed` : refus `422`, correction de la fausse API, relance, livraison ; compteur remis à 0 ; deuxième appel à 0 mail ;
  - `--reparse` refusé si `api_seen` est vrai ; accepté sinon, l'analyse est recalculée ;
  - `resend` d'un mail tronqué après une hausse de la limite : `updated` ;
  - `resend --since` : seuls les mails archivés après la date repartent ;
  - `show --eml` : octets identiques à `message.eml` ; `show` d'un ID inconnu : code 1 ;
  - `purge` sans `--force` : rien n'est supprimé ;
  - `status` : format des lignes, 20 lignes au plus, `--json` valide, configuration invalide donnant le code 1 ; avec `RELAY_UNIT_NAME=amnesic-relay-preprod`, renvoi à `journalctl -u amnesic-relay-preprod` ;
  - relais arrêté : `status` et `show` marchent ; `retry-failed`, `resend` et `purge` refusent avec le code 1 ;
  - arguments hostiles (`"`, `#{`, `;`) refusés par le script avant `rpc`.
- **Image** (`v2-images`) : les cinq scripts existent dans la release et répondent `--help`.

## Critères d'acceptation

- [ ] Les cinq commandes sont documentées par leur `--help` et marchent en préproduction depuis l'hôte (`amnesic-relay <commande>`).
- [ ] L'archive respecte ses trois bornes dans les tests ; en préproduction, après 8 jours, aucun mail livré n'a plus de 7 jours.
- [ ] Aucun mail en attente ou refusé n'est supprimé sans `purge --force` (test dédié).
- [ ] `resend` et `retry-failed` livrent dans l'API Phoenix de préproduction, avec `duplicate` ou `updated` selon le cas.
- [ ] Les écarts du tableau, tous d'exploitation, sont notés pour le README de `v2/relay` (hors du registre de [1.3](001-03-specification-du-contrat-v1.md)), et [8.7](008-07-documentation-du-relais-et-textes.md) a les noms exacts des commandes.

## Points d'attention

- **Promesse des 7 jours** : elle tient pour l'archive, comptée depuis la réception. Un mail refusé, lui, reste jusqu'à son traitement. Les textes de [8.7](008-07-documentation-du-relais-et-textes.md) doivent dire « 7 jours au plus après réception, sauf mail refusé en attente de traitement ».
- **Mails importés** ([8.4](008-04-import-depuis-mailpit.md)) : leur `Created` est celui de Mailpit. Un mail importé à 6 jours d'âge sort de l'archive le lendemain.
- **Sauvegardes** : le spool n'est pas sauvegardé ([3.8](003-08-serveur-postgresql-et-sauvegardes.md), [D26](001-01-decisions-architecture.md)). L'archive n'est donc un filet que tant que le serveur existe.
- 🔒 `show` et `--eml` sortent des mails complets, donc des données personnelles. La commande hôte ne recopie que stderr dans journald, jamais stdout ; un fichier exporté se supprime après usage.
- `rpc` dépend du cookie de distribution vu par `podman exec` : même question qu'en [7.1](007-01-application-configuration-et-deploiement.md) (à vérifier).
- Une purge de plusieurs Go par `rm` peut durer. Elle se fait hors du propriétaire, et le compte d'octets de l'archive est retiré dès le renommage.
