# Étape 8.6 — Domaines synchronisés

> **Jalon** : [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Dépend de** : [Jalon 6](006-bascule-de-l-api.md) (API Phoenix en production), [4.10](004-10-route-des-domaines-acceptes.md) (route), [8.1](008-01-transport-lmtp-et-file.md) (relais de préproduction branché), [8.2](008-02-bascule-progressive-par-domaine.md) (instance de production du relais), [2.2](002-02-domaines-acceptes.md) (tables) · **Taille** : M

## Objectif

Quand on ajoute ou retire un domaine externe d'organisation dans le Dashboard, Postfix l'accepte ou le refuse quelques minutes plus tard, sans exploitant. Le relais Elixir lit `GET /v1/relay/domains` et écrit un fichier candidat. Une unité `.path` de l'hôte valide ce fichier, l'installe (`postmap`, `postfix reload`), journalise le diff et garde la version précédente. Une liste vide, tronquée ou incohérente ne fait jamais refuser de mails : la table en service reste en place et une alerte part. La base statique ([D20](001-01-decisions-architecture.md)) n'est jamais touchée.

## Existant V1

- **Domaine saisi deux fois** (DOM-03) :
  - dans le Dashboard : table `mailpit_organization_domains`, 20 domaines au plus par organisation, au moins deux labels, 253 caractères au plus ;
  - dans la regex `MP_SMTP_ALLOWED_RECIPIENTS`, suivie d'un `systemctl restart mailpit` ([api/README.md, « Brancher un domaine »](../../../api/README.md#brancher-un-domaine), [Partie 1, « Plusieurs domaines »](../../../docs/mailpit/01-podman.md#plusieurs-domaines)).

  Un domaine oublié dans la regex est refusé en `550`, et l'expéditeur ne réessaie pas.
- **Profondeur** (DOM-02) : la regex de production n'accepte qu'un niveau de sous-domaine du domaine de test. Les sous-domaines sans organisation sont gardés « non attribués ».
- **Depuis [2.2](002-02-domaines-acceptes.md)** :
  - `relay_domains = regexp:/etc/postfix/amnesic/domaines-base.regexp, hash:/etc/postfix/amnesic/domaines-organisations` ;
  - table des domaines externes en lignes `domaine OK`, puis `postmap` et `postfix reload`, faits à la main par un exploitant ;
  - le fichier existe même vide ; refus `550` ; IDN sous la forme `xn--` seulement.
- **Depuis [4.10](004-10-route-des-domaines-acceptes.md)** :
  - la route renvoie `{"base":[…],"domains":[…],"generated_at":…}`. `domains` contient les domaines non couverts par la base, en minuscules, triés octet par octet ;
  - l'API PHP répond `404`, et le consommateur garde alors sa table ;
  - si `base` diffère de la base du serveur, la mise à jour est refusée ;
  - `a.b.test.mondomaine.fr` est rendu : la décision de l'accepter est confirmée ici (EC-22, [D20](001-01-decisions-architecture.md) amendée).
- **[D21](001-01-decisions-architecture.md)** : le conteneur du relais ne lance jamais `postmap`. Les actions sur l'hôte passent par des unités systemd de l'hôte.

## Travail à réaliser

1. **Décision : deux niveaux acceptés s'ils sont déclarés.** Un domaine qu'une organisation déclare est accepté après synchronisation, même `a.b.test.mondomaine.fr`. Un sous-domaine à deux niveaux non déclaré reste refusé par la base.
   - C'est l'écart EC-22 avec DOM-02, au registre de [001-03](001-03-specification-du-contrat-v1.md) (acceptation SMTP), annoncé avec le message du jalon 8 ([1.7](001-07-strategie-de-bascule-et-communication.md)).
   - C'est aussi l'amendement de [D20](001-01-decisions-architecture.md), déjà écrit dans 001-01 : cette étape le met en service.
2. **Module du relais `AmnesicRelay.Domains.Sync`** (GenServer de `v2/relay`, sous `AmnesicRelay.Delivery.Supervisor` comme le prévoit [7.1](007-01-application-configuration-et-deploiement.md)) :
   - **Appel** : au démarrage, puis toutes les `RELAY_DOMAINS_INTERVAL` secondes (proposé : 300 ; `0` désactive), `GET {RELAY_API_URL}/v1/relay/domains` avec le jeton du relais, par le client HTTP de [7.6](007-06-worker-et-client-api.md). On n'utilise que `https://`, et on ne suit **aucune** redirection : la suivre enverrait le jeton ailleurs.
   - **Réponses** :
     - `200` : on valide ;
     - `404` : on garde la table, avec une ligne INFO par démarrage ;
     - `401`, `403`, `5xx` ou délai dépassé : on n'écrit rien, avec un WARN après 3 échecs de suite.
   - **Première barrière** :
     - forme JSON ;
     - `base` égale à `RELAY_BASE_DOMAINS` ;
     - chaque domaine en minuscules ASCII, avec au moins deux labels et 253 caractères au plus, non couvert par la base.

     Un seul domaine invalide fait refuser toute la liste : `[domains] liste refusée : …`.
   - **Écriture** : seulement si le contenu change, dans un fichier temporaire du même dossier, puis `fsync` et renommage sur `domaines-organisations.candidat`.
     - Sur l'hôte, un sous-dossier par instance, au nom de son unité, comme le dossier de socket de [7.1](007-01-application-configuration-et-deploiement.md) : `/var/lib/amnesic-domains/amnesic-relay/` et `/var/lib/amnesic-domains/amnesic-relay-preprod/` (chemins proposés, créés par deux lignes ajoutées à `/etc/tmpfiles.d/amnesic.conf` de [8.1](008-01-transport-lmtp-et-file.md)). Chacun est monté seul, en écriture, sur `/var/lib/amnesic-domains` dans son conteneur, hors du volume du spool (`/var/lib/amnesic-relay`, 7.1). Propriétaire : l'UID fixe du relais vu par l'hôte, mode `0750`.
     - Ce montage et les variables `RELAY_DOMAINS_INTERVAL` et `RELAY_BASE_DOMAINS` (`test.mondomaine.fr` en production, `preprod.test.mondomaine.fr` en préproduction) n'existent pas en 7.1 : ils sont ajoutés ici aux deux Quadlet et à `AmnesicRelay.Config`.
     - Format :
       ```
       # amnesic-domaines v1
       # base: test.mondomaine.fr
       # generated_at: 2026-11-09T14:03:00.123Z
       autredomaine.fr OK
       a.b.test.mondomaine.fr OK
       # fin: 2 domaines
       ```
3. **Script de l'hôte `/usr/local/lib/amnesic/domains-apply`** (Python, comme `queue-check` en [2.8](002-08-supervision-de-la-file.md)), gabarit dans `v2/postfix/amnesic/` :
   1. il lit `/etc/default/amnesic-domains`, ou le fichier donné par `--config` : `BASE_DOMAINS=test.mondomaine.fr`, `MAX_REMOVALS=3`, `CANDIDATE=/var/lib/amnesic-domains/amnesic-relay/domaines-organisations.candidat`, `TABLE=/etc/postfix/amnesic/domaines-organisations`, `RELOAD=yes`, `LOCK=/run/amnesic/domains.lock` et `PAUSE=/etc/postfix/amnesic/domaines-sync.pause`. Puis il prend le verrou (`flock` sur `LOCK`). Verrou et pause sont propres à chaque configuration : une pause de la préproduction n'arrête pas la production ;
   2. il vérifie que chaque domaine de `BASE_DOMAINS` reçoit `OK` de `postmap -q <domaine> regexp:/etc/postfix/amnesic/domaines-base.regexp`. Sinon, il refuse tout : la configuration est incohérente ;
   3. il lit le candidat :
      - ouverture sans suivre de lien symbolique, 1 Mo au plus ;
      - en-tête `# amnesic-domaines v1` présent ;
      - `# base:` égale à `BASE_DOMAINS` ;
      - ligne `# fin: N` présente, et `N` égal au nombre de lignes ;
      - chaque ligne de la forme `^[a-z0-9.-]+ OK$`, domaine valide et non couvert par la base.

      Tout écart est refusé ;
   4. il calcule le diff avec la table en service, sans les commentaires. Il refuse sans `--force` si la liste passe de N à 0 domaine, ou si les retraits dépassent `MAX_REMOVALS` ;
   5. il applique la table :
      - copie de la table et de son `.db` en `.precedent` ;
      - écriture de `domaines-organisations.new`, puis `postmap hash:…new` ;
      - renommage du `.db`, puis du texte ;
      - `postfix check`, puis `postfix reload` si `RELOAD=yes`.

      L'ordre des renommages, qui garantit qu'aucune requête ne lit une table à moitié écrite, est à vérifier (`lmdb:` au lieu de `hash:` selon [2.2](002-02-domaines-acceptes.md)) ;
   6. il journalise `[domains] appliqué : +1 -0 (generated_at …)`, puis une ligne `+ domaine` ou `- domaine` par changement. En cas de refus, il écrit `[domains] WARN refusé : 4 retraits (limite 3), relancer avec --force après vérification`, copie le candidat dans `refuses/` avec l'heure, puis sort en erreur. L'échec se voit dans `systemctl --failed` ;
   7. options :
      - `--dry-run` affiche le diff sans rien changer ;
      - `--config <fichier>` remplace `/etc/default/amnesic-domains` ;
      - `--force` applique un candidat refusé pour ses retraits, jamais pour sa forme ;
      - `--restore-previous` remet `.precedent` et crée le fichier `PAUSE` de cette configuration. Tant qu'il existe, rien n'est appliqué pour elle.
4. **Unités de l'hôte** (gabarits dans `v2/postfix/amnesic/`) :
   - `amnesic-domains.path` : `PathChanged=` sur le candidat, `Unit=amnesic-domains.service`, `WantedBy=paths.target`. Le déclenchement sur un renommage est à vérifier sur le banc, avant la préproduction ;
   - `amnesic-domains.service` : `Type=oneshot`, `ExecStart=/usr/local/lib/amnesic/domains-apply` ;
   - `amnesic-domains.timer` : un passage par heure, filet si un événement est manqué ; sans changement, rien n'est rechargé.
5. **Préproduction d'abord** (R1 de [1.7](001-07-strategie-de-bascule-et-communication.md)).
   - Postfix est commun aux deux chaînes : seul le relais de production écrit la table. Le relais `elixir-preprod` écrit son propre candidat, avec `# base: preprod.test.mondomaine.fr` (`API_RELAY_BASE_DOMAINS` de préproduction, [4.10](004-10-route-des-domaines-acceptes.md)).
   - Une unité `amnesic-domains-preprod.path` lance donc `domains-apply --config /etc/default/amnesic-domains-preprod`. Ce fichier donne `BASE_DOMAINS=preprod.test.mondomaine.fr`, le candidat de `amnesic-relay-preprod/`, `TABLE=/etc/postfix/amnesic/domaines-preprod`, `RELOAD=no`, `LOCK=/run/amnesic/domains-preprod.lock` et `PAUSE=/etc/postfix/amnesic/domaines-preprod-sync.pause`. La table est écrite pour de bon (`postmap`, `.precedent`), mais aucun paramètre de Postfix ne la cite : tout le chemin est essayé sans effet sur les mails. Sans ce fichier, chaque candidat de préproduction serait refusé pour sa base.
   - On ajoute et on retire des domaines dans le Dashboard de préproduction, puis on lit les diffs au journal.
6. **Mise en service en production** :
   1. `RELAY_DOMAINS_INTERVAL` est activé et `/etc/default/amnesic-domains` est créé en mode `--dry-run`. Le premier diff doit être vide, sinon chaque écart est expliqué :
      - un domaine dans la table mais absent du Dashboard est saisi par son organisation, ou retiré après accord ;
      - un domaine présent dans le Dashboard mais absent de la table : soit son MX ne vise pas notre serveur, et l'accepter ne change rien ; soit l'exploitant l'a oublié, et ses mails étaient refusés en `550` (DOM-03). L'accepter corrige ce défaut, et l'organisation en est prévenue.
   2. Le mode `--dry-run` est retiré, avec décision notée au journal.
   3. Dans `v2/postfix/README.md`, la procédure « Ajouter un domaine d'organisation » de [2.2](002-02-domaines-acceptes.md) devient « Les domaines viennent du Dashboard ». On y garde `--force`, la pause et `--restore-previous`.
   4. Les textes « Brancher un domaine » (MX, puis Dashboard) et l'aide des domaines de [5.6](005-06-organisations-domaines-et-membres.md) sont transmis à [8.7](008-07-documentation-du-relais-et-textes.md) : « domaine accepté automatiquement quelques minutes après son ajout ».
7. **Sauvegarde** ([2.12](002-12-bascule-documentation-et-observation.md), [D26](001-01-decisions-architecture.md)) : la PR de cette étape ajoute à l'archive de configuration les unités `/etc/systemd/system/amnesic-domains*` et les fichiers `/etc/default/amnesic-domains*`. `domains-apply` (`/usr/local/lib/amnesic`) et les tables (`/etc/postfix`) y sont déjà. Les candidats, les fichiers de pause et `refuses/` ne sont pas sauvegardés : le relais réécrit un candidat au démarrage. Restauration à blanc essayée.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Domaine du Dashboard sans effet sur le SMTP (DOM-03) | Accepté après synchronisation | Voulu ; annoncé ([1.7](001-07-strategie-de-bascule-et-communication.md)) |
| Domaine de test et un niveau, « non attribués » gardés ([D20](001-01-decisions-architecture.md)) | Base statique, jamais écrite par la synchronisation | — |
| Deux niveaux refusés (DOM-02) | Acceptés s'ils sont déclarés par une organisation | Oui, EC-22 ([001-03](001-03-specification-du-contrat-v1.md)) |
| Refus `550` hors domaine (DOM-01, DOM-04) | Identique, y compris pour un domaine retiré | — |
| Changement = redémarrage de Mailpit | `postmap` et `reload` automatiques, sans coupure | Amélioration |
| 20 domaines par organisation, au moins deux labels | Inchangé (validation de l'API) | — |

## Tests

- **Relais** (CI `v2-relay`, faux serveur HTTP) :
  - `200` écrit le candidat ; une liste identique n'écrit rien ;
  - `404`, `401` ou délai dépassé n'écrivent rien, avec un WARN au troisième échec ;
  - `base` différente ou domaine invalide : liste refusée ;
  - `301` non suivi ;
  - arrêt brutal pendant l'écriture : l'ancien candidat reste intact.
- **Script et Postfix** (banc de [2.9](002-09-ci-de-la-configuration-postfix.md), `swaks --quit-after RCPT`) :
  - ajout → `250` ; retrait → `550` ;
  - 4 retraits → refus, table inchangée, sortie en erreur ; puis `--force` → appliqué ;
  - fichier vide, sans `# fin`, `N` faux, `base` différente ou lien symbolique → refus, et les domaines en service restent acceptés ;
  - liste vide alors que la table a 2 domaines → refus ;
  - `a.b.test.mondomaine.fr` déclaré → `250` ; `c.d.test.mondomaine.fr` → `550` ; `x.test.mondomaine.fr` non attribué → `250` ; `x.autredomaine.fr` alors que `autredomaine.fr` est déclaré → `550` ;
  - `--restore-previous` remet l'ancienne table, et le candidat suivant est ignoré jusqu'au retrait de la pause ;
  - pause et verrou propres : `--restore-previous` avec la configuration de préproduction laisse la production appliquer son candidat, et deux lancements simultanés sur deux configurations ne s'attendent pas.
- **Préproduction** : diffs justes pour trois ajouts et deux retraits ; `postconf -n` ne cite pas `domaines-preprod`.
- **Production** : l'exploitant ajoute un domaine externe dont il tient le MX. Le premier `250` arrive en moins de `RELAY_DOMAINS_INTERVAL` + 1 min. Après retrait, `550`.

## Critères d'acceptation

- [ ] EC-22 vérifié sur le banc et en préproduction (deux niveaux acceptés s'ils sont déclarés, refusés sinon), conforme à D20 amendée.
- [ ] Tests du relais et du banc verts en CI.
- [ ] Le premier diff de production est vide ou expliqué, et noté au journal.
- [ ] En production, un ajout et un retrait sont appliqués sans exploitant dans le délai mesuré. Leurs diffs sont dans journald, et `.precedent` existe.
- [ ] Un candidat invalide est refusé en préproduction, sans changer la table.
- [ ] README de `v2/postfix` à jour, textes transmis à [8.7](008-07-documentation-du-relais-et-textes.md). Les fichiers `amnesic-domains*` sont dans l'archive de configuration de 2.12 (point 7), restauration essayée.

## Points d'attention

> 🔒 Le candidat est écrit par un conteneur et lu par un script root. C'est une entrée non fiable : analyse stricte ligne par ligne, aucune interpolation shell, pas de lien suivi, taille bornée. Une ligne invalide n'est journalisée que sur ses 100 premiers caractères.

- **Quatre copies de la base** : la regex de Postfix, `BASE_DOMAINS` du script, `RELAY_BASE_DOMAINS` et `API_RELAY_BASE_DOMAINS`. Les changer exige une seule fenêtre ; sinon, le relais ou le script refuse. Ce refus est sans danger : la table en service reste.
- **Retraits bornés.** Supprimer une organisation qui a 20 domaines dépasse la limite. Ses domaines restent acceptés jusqu'au `--force`, et leurs mails arrivent « non attribués », purgés en 7 jours. Le WARN n'est visible que dans journald et `systemctl --failed` : la maintenance de [8.7](008-07-documentation-du-relais-et-textes.md) le contrôle.
- **Mails déjà acceptés.** Le contrôle a lieu au `RCPT TO` : un domaine retiré n'affecte pas les mails déjà en file.
- **Parents.** `parent_domain_matches_subdomains` sans `relay_domains` ([2.2](002-02-domaines-acceptes.md)) : `x.autredomaine.fr` n'est pas accepté par `autredomaine.fr` (le banc le vérifie).
- **Rechargement.** Les processus Postfix relisent aussi d'eux-mêmes une table `hash:` modifiée (à vérifier). Le `reload` reste explicite et n'a lieu que s'il y a un changement.
