# Étape 8.3 — Recette de bout en bout

> **Jalon** : [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Dépend de** : [8.1](008-01-transport-lmtp-et-file.md), [2.7](002-07-corpus-a-travers-postfix.md), [7.10](007-10-tests-et-ci.md) · **Taille** : M

## Objectif

La recette prouve, sur le serveur réel, que la chaîne Postfix → relais Elixir → API Phoenix tient toutes les promesses de la recette V1 ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md), phases 3 à 5). Elle ajoute les cas propres à la V2 :
- destinataire présent seulement dans l'enveloppe ;
- spool plein ;
- perte du spool, qui n'est pas sauvegardé (choix de [3.8](003-08-serveur-postgresql-et-sauvegardes.md)) : reconstruction et mails perdus mesurés ;
- parité du corpus sur la chaîne réelle.

Elle se joue en entier en préproduction, puis en sous-ensemble sur le domaine de test dédié ([8.2](008-02-bascule-progressive-par-domaine.md), palier 1). Son rapport conditionne le go des paliers 1 et 2.

## Existant V1

- **[Partie 8](../../../docs/mailpit/08-tests-relay-api.md)**, journal de tests à remplir :
  - phase 3 : installation, ligne de démarrage, relais ↔ Mailpit, IP vue par l'API, rien d'exposé, page Statut « Connecté » ;
  - phase 4 :
    - 4.1, mail simple : `[relay] INFO  mail <ID> enregistré par l'API (Phase 4.1), 0 pièce(s) envoyée(s), essai 1` en une ou deux secondes ;
    - 4.1 bis, `wait` : `count:1`, `waited_ms` entre 5000 et 8000 ;
    - 4.2 : HTML, `point.png` en ligne (`cid:`) et `note.txt` en pièce jointe ;
    - 4.3 : pièce de 6 000 000 octets, état `too_large` et avertissement « au-delà de la limite de l'API, seule sa description est enregistrée » ;
    - 4.3 bis : `max_body_size` baissé à 200000, mail d'environ 450 Ko, `truncated:true`, note `[… contenu tronqué par le relais : mail trop volumineux pour l'API]` ;
    - 4.4 : rafale de 10 mails, `total` + 10, `status.php` à 0/0 ;
    - 4.5 : vrai mail venu d'Internet ;
  - phase 5 :
    - 5.1, relais arrêté : 3 mails enregistrés au redémarrage ;
    - 5.2, mauvais jeton : `HTTP 401`, essais à 30 s puis 1 min, ping journalisé une fois, « Déconnecté » après 90 s ;
    - 5.3, renvoi : doublon, `total` inchangé, et `tag:relayed` égal au `total` ;
    - 5.4 : redémarrage du serveur.
- **Recette à travers Postfix** ([2.10](002-10-recette-sur-port-d-essai.md)) : la Partie 8 a déjà été rejouée à travers Postfix vers Mailpit.
- **Corpus** ([2.7](002-07-corpus-a-travers-postfix.md)) : chaque cas a `expected/v1/` et `expected/postfix/` (`delivered.eml`, `delivered-envelope.json`, `normalized.json`). Outils : `tools/normalize` (`<ID>`, `<CREATED>`, `<RECEIVED-POSTFIX>`), `tools/compare-paths`, `bench/inject`. 2.7 prévoit que le comparateur soit rejoué ici sur la chaîne réelle.
- **Bcc** (MIME-04) : un destinataire d'enveloppe absent des en-têtes apparaît dans `Bcc`.

## Travail à réaliser

1. **Préparation**. En préproduction :
   - `TO=essai@preprod.test.mondomaine.fr` et `API=https://api-preprod.mondomaine.fr` ;
   - jeton lu sans écho (`read -rsp`), jamais écrit dans un fichier ni dans l'historique ;
   - journal de recette au format de la Partie 8, recopié dans le journal de bascule (R11) ;
   - unité du relais : `amnesic-relay-preprod` ([8.1](008-01-transport-lmtp-et-file.md)).
2. **Phase 3 adaptée** :

   | Étape | Geste V2 | Attendu |
   |---|---|---|
   | 3.1–3.2 | `systemctl status amnesic-relay-preprod`, puis `journalctl -u amnesic-relay-preprod -n 20` | `active (running)` ; ligne de configuration sans secret (4 premiers caractères du jeton, [7.1](007-01-application-configuration-et-deploiement.md)) |
   | 3.3 | `sudo swaks --protocol LMTP --socket /var/spool/postfix/private/amnesic-relay-preprod/lmtp --quit-after LHLO` (options à vérifier) | accueil `220 amnesic-relay LMTP` ; `8BITMIME`, `SMTPUTF8`, `PIPELINING`, `ENHANCEDSTATUSCODES`, `XFORWARD` ; ni `SIZE`, ni `CHUNKING`, ni `DSN` ([7.2](007-02-serveur-lmtp.md), [D8](001-01-decisions-architecture.md)). La limite de 50 Mo reste celle de Postfix ([D29](001-01-decisions-architecture.md)) |
   | 3.4 | page Statut de préproduction | IP source du ping = `IP_DU_SERVEUR` |
   | 3.5 | `ss -ltnp` et `ss -lxp \| grep amnesic` | aucun port du relais ouvert ; une seule socket, dans `private/amnesic-relay-preprod/` |
   | 3.6 | page Statut | deux sections « Connecté » : `mailpit-preprod` et `elixir-preprod` |

3. **Phase 4 rejouée** avec `swaks --server 127.0.0.1 --port 25`, sans changement de commande :
   - **4.1** :
     - journal Postfix `postfix/amnesic-preprod/lmtp … status=sent (250 2.0.0 <ID> mis en file)` ;
     - même ligne `enregistré par l'API` que la V1 ;
     - `"complete":true` et ID conforme à `^[a-z2-7]{26}$` ;
     - latence mesurée et notée (V1 : 1 à 2 s).
   - **4.1 bis** : mêmes valeurs. On note que l'origine de `since` est la remise au relais ([D10](001-01-decisions-architecture.md)).
   - **4.2** : `point.png` en ligne et `note.txt` en pièce jointe, toutes deux `stored`. `ContentID` est sans chevrons, et l'image s'affiche dans le Dashboard.
   - **4.3** : `too_large` et même avertissement. La limite est `API_MAX_ATTACHMENT_SIZE` de la préproduction, égale à la valeur de production relevée en [1.5](001-05-corpus-mime-de-reference.md) ([3.9](003-09-release-proxy-tls-et-preproduction.md)), jamais le défaut de 8 Mio.
   - **4.3 bis** : `API_MAX_BODY_SIZE=200000` sur l'API de préproduction. On attend la ligne `version tronquée … (essai 1/3)`, `truncated:true` et la note exacte. Puis on rétablit la limite et on lance `resend <ID>` ([7.8](007-08-refus-archive-et-commandes.md)) : l'API répond `updated`, et `truncated` passe à `false` (fusion « tronqué → complet » de [4.3](004-03-enregistrement-idempotent.md)).
   - **4.4** : 10 mails envoyés dans la même seconde. Attendus :
     - `total` + 10 ;
     - 10 ID distincts ;
     - `created_at` strictement croissants, dans l'ordre des lignes `status=sent` ;
     - `status` du relais à 0 en attente et 0 refusé.
   - **4.5** : un vrai mail depuis une messagerie publique vers `nimportequoi@preprod.test.mondomaine.fr`, avec une pièce PDF `stored`.
4. **Phase 5 rejouée** :
   - **5.1** : on arrête `amnesic-relay-preprod` et on envoie 3 mails. Attendus :
     - `swaks` reçoit `250` de Postfix ;
     - le journal Postfix montre `status=deferred` (socket absente) ;
     - `transports.amnesic-preprod.pending` vaut 3.

     Au redémarrage, les 3 mails sont dans l'API en moins de 30 s (`ExecStartPost`). « Déconnecté » s'affiche si l'arrêt dépasse 2 minutes.
   - **5.2** : on change un caractère du jeton dans le secret, on redémarre et on envoie un mail. Attendus :
     - Postfix livre (`status=sent`) : le mail est dans le spool, et la file Postfix reste vide ;
     - le relais écrit `mail <ID> : échec de l'essai 1 (… HTTP 401 …), nouvel essai dans 30 s` ([7.6](007-06-worker-et-client-api.md)), puis l'essai 2 à 30 s et l'essai 3 à 1 min ;
     - le ping écrit une seule ligne ;
     - « Déconnecté » après 90 s ;
     - `status` du relais : 1 en attente.

     Après correction et redémarrage, le mail est livré au premier essai que prévoit [7.6](007-06-worker-et-client-api.md).
   - **5.3** : `resend <ID>` d'un mail livré : `duplicate`, `total` inchangé. Le contrôle global devient : nombre de mails `delivered` du relais depuis T = nombre de mails `relay_label = 'elixir-preprod'` de l'API depuis T (hors purge).
   - **5.4** : on arrête le relais, on envoie un mail, puis `sudo reboot`. Après le redémarrage : services `active (running)`, mail livré sans geste manuel, et un nouveau mail livré.
5. **Cas propres à la V2**, en préproduction seulement :
   - **Enveloppe ≠ en-têtes** :
     - `swaks --to liste-b@preprod.test.mondomaine.fr --header "To: liste-a@preprod.test.mondomaine.fr"` donne un seul mail, avec `liste-b@…` dans `bcc` ([D11](001-01-decisions-architecture.md)) ;
     - le mail est visible avec un jeton `mpt_` dont le motif ne couvre que `liste-b*` ([4.6](004-06-jetons-et-portee.md)) ;
     - même cas avec `RCPT` A et B et `To: A` : un seul mail, et `bcc` = B.
   - **Spool plein** : `RELAY_SPOOL_MIN_FREE` est porté au-dessus de l'espace libre, puis le relais redémarre. Attendus :
     - `452 4.3.1` au `RCPT` dans le journal de Postfix, mail `deferred`, aucun `bounced` ;
     - ping avec `postfix_pending` à 1 ;
     - réglage rétabli : mail livré en moins de 30 s.
   - **Perte du spool** ([D26](001-01-decisions-architecture.md)) : le point 6 de [3.8](003-08-serveur-postgresql-et-sauvegardes.md) a choisi de ne copier le spool nulle part. On mesure donc la reconstruction, pas une restauration :
     - préparation : API de préproduction arrêtée, 3 mails en attente dans le spool, des mails livrés dans l'archive ; puis relais arrêté et 2 mails envoyés, qui restent `deferred` dans Postfix ;
     - reconstruction : volume du spool supprimé, configuration du relais restaurée depuis les deux archives de [2.12](002-12-bascule-documentation-et-observation.md), telles que [8.1](008-01-transport-lmtp-et-file.md) les a complétées (configuration ; secrets Podman, après déchiffrement), relais redémarré sur un volume vide, API relancée ;
     - attendus : les 2 mails gardés par Postfix arrivent dans l'API en moins de 30 s ; les 3 mails du spool sont perdus, comptés et notés au journal : c'est le risque accepté par 3.8 ; `show` d'un ancien ID répond « inconnu » ; le premier `Created` donné après la reconstruction est plus grand que le dernier `Created` de l'API, car `state/last_created` est perdu avec le volume ([D10](001-01-decisions-architecture.md), [7.3](007-03-spool-durable.md) : à vérifier, l'horloge seule le garantit).
   - **Arrêt brutal** : `podman kill --signal KILL amnesic-relay-preprod` pendant une rafale de 10 mails à un destinataire. Après le redémarrage, chaque mail est une seule fois dans l'API ([7.10](007-10-tests-et-ci.md)). Le cas à deux destinataires (EC-30) est couvert par l'injection de pannes de 7.10.
   - **Gros mail** : 49 Mo (S9 de [2.9](002-09-ci-de-la-configuration-postfix.md)) accepté, écrit dans le spool et enregistré. La pièce dépasse la limite : `too_large`. La mémoire maximale du conteneur est notée (`podman stats`).
   - **Deux envois identiques** : le même `.eml` envoyé deux fois par `bench/inject` donne deux mails, car le `Received` de Postfix diffère ([D9](001-01-decisions-architecture.md)).
   - **Anti-relais** : S5 et S6 de 2.9 rejoués sur le serveur. Aucune ligne `status=bounced` sur toute la recette.
6. **Parité du corpus sur la chaîne réelle** :
   - `bench/inject` ([1.5](001-05-corpus-mime-de-reference.md)) envoie chaque cas vers `preprod.test.mondomaine.fr`, jamais `swaks --data`, qui peut modifier le contenu ;
   - lecture dans l'API de préproduction (`GET /v1/messages/{id}`) ;
   - `tools/normalize`, puis `tools/compare-paths` contre `expected/postfix/normalized.json`. Les adresses du corpus doivent être réécrites vers le domaine de préproduction, par une option `--domain-map` à ajouter si elle n'existe pas (à vérifier) ;
   - `expected/postfix/` contient encore le `Received` ajouté par Mailpit (`<RECEIVED-MAILPIT>`, [2.7](002-07-corpus-a-travers-postfix.md)). La chaîne LMTP ne l'a pas : il manque à `headers`, et `size` est plus petit d'autant. C'est EC-20, qui touche chaque cas. `tools/compare-paths` prend donc l'option EC-20 du comparateur de 1.5, comme [7.4](007-04-en-tetes-adresses-et-encodages.md) et [7.10](007-10-tests-et-ci.md) : `<RECEIVED-MAILPIT>` retiré des en-têtes attendus, `Size` attendu = taille de `delivered.eml`. Sans elle, tous les cas sortiraient « inexpliqués ».

   Le rapport `v2/contract/corpus/rapport-jalon-8.md` classe chaque cas : identique, écart expliqué (renvoi au registre de [1.3](001-03-specification-du-contrat-v1.md)) ou écart inexpliqué. Les écarts de `snippet` et d'en-têtes sont listés à part, pour publication par [8.7](008-07-documentation-du-relais-et-textes.md). Un écart qui n'est pas encore au registre y prend le numéro libre suivant (EC-31 et au-delà), comme en [7.4](007-04-en-tetes-adresses-et-encodages.md) et [7.5](007-05-arbre-mime-pieces-et-apercu.md).
7. **Sous-ensemble de production**, au palier 1 sur `bascule.test.mondomaine.fr` avec le jeton de l'organisation de test :
   - 4.1, 4.1 bis, 4.2, 4.4 et 4.5 ;
   - 5.3 ;
   - cas « enveloppe ≠ en-têtes » ;
   - 10 cas du corpus marqués `prod-safe`, envoyés par `bench/inject`.

   Pas d'arrêt de relais, de mauvais jeton ni de spool plein en production.
8. **Script de rejeu** `v2/relay/test/recette/run` : 4.1, 4.2, 4.4, 5.3 et le cas Bcc, avec sortie OK/KO. Il est rejoué après chaque palier de 8.2 et après toute mise à jour du relais.

## Comportements à préserver

| V1 (Partie 8) | V2 | Écart |
|---|---|---|
| 4.1 : enregistré en 1 à 2 s | Même ligne de journal ; latence mesurée | — |
| ID Mailpit de 22 caractères dans les lignes du relais (exemple de 4.1) | ID de 26 caractères en base32 minuscule | Oui, EC-09 |
| 4.4 : `status.php` à 0/0 | `status` du relais à 0/0 ; `created_at` strictement croissants | — |
| 5.1 : Mailpit garde, envoi au redémarrage | Postfix garde (`deferred`), vidage au démarrage | — |
| 5.2 : le mail reste dans Mailpit sans tag | Le mail reste dans le spool ; file Postfix vide | — |
| 5.3 : retrait du tag `relayed`, doublon | `resend <ID>`, doublon ; contrôle par `relay_label` | Commande différente ([8.7](008-07-documentation-du-relais-et-textes.md)) |
| Résumé, en-têtes, `snippet` vus par Mailpit | Analyse du relais, identique au corpus | Écarts mesurés au rapport, publiés |

## Tests

- **Portés de la V1** : phases 3 à 5 de la Partie 8, ci-dessus. Les tests unitaires de `relay/tests/` (dont [`WorkerTest.php`](../../../relay/tests/WorkerTest.php)) sont déjà portés en [7.10](007-10-tests-et-ci.md).
- **Nouveaux** : cas du point 5, parité du point 6, script du point 8. Ce script est testé une fois contre une API de préproduction arrêtée : il doit répondre KO.

## Critères d'acceptation

- [ ] Journal de recette de préproduction complet : chaque étape OK, ou KO corrigé puis rejoué.
- [ ] `rapport-jalon-8.md` sans écart inexpliqué ; écarts expliqués présents au registre.
- [ ] Aucune ligne `status=bounced` et aucun mail perdu sur toute la recette. Chaque ID relevé dans le journal de Postfix se retrouve dans l'API.
- [ ] Reconstruction après perte du spool faite et chronométrée, mails perdus comptés ; durée et risque notés dans le README de `v2/relay` ([8.7](008-07-documentation-du-relais-et-textes.md)).
- [ ] Sous-ensemble de production vert au palier 1.
- [ ] Concurrence LMTP de [8.1](008-01-transport-lmtp-et-file.md) confirmée ou corrigée d'après la rafale et le gros mail.

## Points d'attention

- 4.3 bis change la configuration de l'API. Cela se fait en préproduction seulement, avec un retour noté au journal.
- Les tests de panne touchent le relais de préproduction, jamais `amnesic-relay`.
- Un mail de recette laissé en `deferred` fausse les comptes de [8.2](008-02-bascule-progressive-par-domaine.md). On finit par la phase 6 de la Partie 8 : configuration rétablie, `postqueue -p` vide pour `amnesic-preprod`.
- `wait` répond dès l'arrivée du mail (EC-13, jalon 6) : 4.1 bis vérifie `waited_ms`, pas une durée fixe.
