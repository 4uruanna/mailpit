# Étape 8.7 — Documentation du relais et textes

> **Jalon** : [Jalon 8 — Postfix livre au relais Elixir, retrait de Mailpit](008-postfix-vers-le-relais-elixir.md) · **Dépend de** : [7.1](007-01-application-configuration-et-deploiement.md), [7.8](007-08-refus-archive-et-commandes.md) et [7.9](007-09-ping-de-sante.md) (ce qui est décrit), [8.1](008-01-transport-lmtp-et-file.md), [8.3](008-03-recette-de-bout-en-bout.md) (rapport de parité), [8.4](008-04-import-depuis-mailpit.md), [8.6](008-06-domaines-synchronises.md) (textes des domaines) ; PR relue au go/no-go de [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), fusionnée à son J0 · **Taille** : M

## Objectif

À la fin du jalon 8, tous les textes du dépôt et de l'application disent vrai sans Mailpit :
- le README de `v2/relay` est complet ;
- les Parties 7 et 8 du tutoriel décrivent la chaîne Postfix → relais Elixir → API ;
- les autres Parties sont corrigées au minimum ;
- les textes neutres du Dashboard et de la documentation intégrée sont relus et figés ;
- les messages du jalon 8 sont envoyés : format d'ID, `Created`, écarts de `snippet`.

Un exploitant qui n'a jamais vu la V1 installe, exploite et dépanne le relais avec ces seuls documents.

## Existant V1

- **[`relay/README.md`](../../../relay/README.md)** : sections Fichiers, Configuration, Ce qui est envoyé à l'API, Mails trop volumineux, Ping de santé, Limites, Tests. La configuration est dans [`relay.env.example`](../../../relay/relay.env.example).
- **[Partie 7](../../../docs/mailpit/07-relay.md)** (394 lignes) :
  - schéma Mailpit → relais → API ;
  - 9 étapes : outils, code, image, réseau `mailpit`, `relay.env`, Quadlet, webhook, démarrage, test ;
  - « Au quotidien » : `status.php`, `retry-failed.php`, renvoi par retrait du tag `relayed`, `podman build`, `MP_UI_AUTH` ;
  - « Dépannage relais » : environ 30 symptômes, dont ceux d'ufw et d'`aardvark-dns` ;
  - annexe Debian 12.
- **[Partie 8](../../../docs/mailpit/08-tests-relay-api.md)** (743 lignes) : phases 0 à 6 (1 et 2 chez OVH, 3 relais, 4 trajet complet, 5 pannes), puis le journal des tests. La Partie 7 est citée par l'ancre `#étape-1--installer-les-outils`.
- **Corrections déjà faites** : Parties 1 à 5, 7 et 8 corrigées pour Postfix en frontal ([2.12](002-12-bascule-documentation-et-observation.md)) ; bandeaux de renvoi vers `v2/api`, réécriture du tutoriel et du relais laissée à 8.7 et [9.1](009-01-tutoriel-d-installation-v2.md) ([6.6](006-06-documentation-de-l-api-phoenix.md)).
- **Textes neutres à relire**, listés dans [4.8](004-08-routes-developpeurs.md) (« Le mail reste dans Mailpit », DEL-04), [5.5](005-05-accueil-et-mails.md), [5.6](005-06-organisations-domaines-et-membres.md), [5.7](005-07-equipes-listes-et-abonnements.md), [5.9](005-09-utilisateurs-et-page-statut.md) (page Statut) et [5.10](005-10-documentation-integree.md). Ils viennent des gabarits V1 qui citent Mailpit :
  - documentation : [`docs-api.php`](../../../api/templates/docs-api.php), [`docs-attendre.php`](../../../api/templates/docs-attendre.php), [`docs-organisations.php`](../../../api/templates/docs-organisations.php), [`docs-prise-en-main.php`](../../../api/templates/docs-prise-en-main.php), [`docs-sdk.php`](../../../api/templates/docs-sdk.php) ;
  - mails : [`message.php`](../../../api/templates/message.php), [`mailbox.php`](../../../api/templates/mailbox.php) ;
  - statut : [`status.php`](../../../api/templates/status.php), dont « inconnu (Mailpit injoignable) » et `journalctl -u mailpit-relay`.
- **`@example_message_id`** de 5.10 garde la valeur V1 `2qGgGUqCw5N3mAOHzyFGoJ` jusqu'ici.
- **Point 8 de la restauration de [3.8](003-08-serveur-postgresql-et-sauvegardes.md)** : « tant que Mailpit tourne, rejouer … en retirant le tag `relayed` ».
- **Communication** : ligne « 8 » de [1.7](001-07-strategie-de-bascule-et-communication.md) ; écarts du registre de [001-03](001-03-specification-du-contrat-v1.md) visibles au jalon 8 : EC-09 (format d'ID), EC-10 (`Created`), EC-14 (mail de plus de 1000 pièces), EC-20 (`Received` de Mailpit absent), EC-22 (sous-domaine à deux niveaux déclaré), EC-30 (un mail de plus, avec un autre ID, après une coupure LMTP entre deux réponses de destinataires), et EC-21 pendant la coexistence ; EC-23 (file Postfix hors de `pending`) y est clos. EC-12 (`Received` de Postfix) est visible depuis le jalon 2 et déjà annoncé.
- **Tutoriel V1** : la version Mailpit + relais PHP des Parties 7 et 8 se lit à l'étiquette `v2-jalon-6` ; le code V1, à `v1-final` ([9.4](009-04-retrait-du-code-v1.md)). [9.1](009-01-tutoriel-d-installation-v2.md) renumérote ensuite ces Parties en 6 et 7.

## Travail à réaliser

1. **`v2/relay/README.md`**, sur le modèle de `relay/README.md` et du README de `v2/api` ([6.6](006-06-documentation-de-l-api-phoenix.md)) :
   - **Schéma** : `Internet ─25─► Postfix ─LMTP (socket)─► relais (spool) ─HTTPS /v1─► API`.
   - **Garanties** :
     - aucun mail perdu après `250` ([D7](001-01-decisions-architecture.md)) ; au pire un mail de plus, avec un autre ID, si la session LMTP est coupée entre deux réponses de destinataires (EC-30, [7.10](007-10-tests-et-ci.md)) ;
     - jamais de rebond ([D8](001-01-decisions-architecture.md)) ;
     - plus ancien d'abord, un mail à la fois ;
     - nouvel essai de 30 s à 1 h, sans limite ;
     - copie brute gardée 7 jours au plus dans l'archive ([7.8](007-08-refus-archive-et-commandes.md)) ;
     - ID au format de [D9](001-01-decisions-architecture.md), `Created` selon [D10](001-01-decisions-architecture.md).
   - **Installation** : renvois vers [7.1](007-01-application-configuration-et-deploiement.md) (Quadlet, spool, réseau, socket) et vers `v2/postfix/README.md` (transport, [8.1](008-01-transport-lmtp-et-file.md) ; domaines, [8.6](008-06-domaines-synchronises.md)).
   - **Configuration** : tableau des `RELAY_*` de 7.1. Il porte une colonne « V1 » :
     - **gardées** : `RELAY_API_URL`, `RELAY_API_TOKEN`, `RELAY_LABEL`, `RELAY_TIMEOUT`, `RELAY_HEARTBEAT_INTERVAL` ;
     - **obsolètes**, avec leur raison : `RELAY_MAILPIT_URL`, `RELAY_MAILPIT_AUTH`, `RELAY_QUERY`, `RELAY_TAG_*`, `RELAY_KEEP_UNREAD`, `RELAY_BATCH_SIZE`, `RELAY_POLL_INTERVAL`, `RELAY_LISTEN`, le récepteur de webhook et `SIGUSR1` ;
     - **nouvelles** : `RELAY_UNIT_NAME`, `RELAY_SPOOL_MIN_FREE`, `RELAY_BASE_DOMAINS`, `RELAY_DOMAINS_INTERVAL`…
   - **Ce qui est envoyé à l'API** : le même JSON qu'en V1 (spécification de [001-03](001-03-specification-du-contrat-v1.md)). Les différences sont dites : ID, `Created`, `Received` (celui de Postfix seul, plus celui de Mailpit : EC-20), Bcc ([D11](001-01-decisions-architecture.md)), `Tags` et `Username` ([D12](001-01-decisions-architecture.md)), 1000 pièces déclarées au plus (EC-14). Troncature : [7.7](007-07-troncature.md).
   - **Ping de santé** :
     - « Mails en attente » = spool à relayer **plus** file Postfix du transport interne ([7.9](007-09-ping-de-sante.md), [2.8](002-08-supervision-de-la-file.md)). Pour le relais PHP, c'étaient les mails de Mailpit sans tag ([5.9](005-09-utilisateurs-et-page-statut.md)) ;
     - « Refusés » = `failed/` ;
     - champs facultatifs.
   - **Commandes** de [7.8](007-08-refus-archive-et-commandes.md) (état, relancer les refusés, renvoyer, montrer un mail) et d'import ([8.4](008-04-import-depuis-mailpit.md)), avec un exemple de sortie chacune.
   - **Journal** :
     - catalogue des lignes du relais (préfixe, niveau, sens) ;
     - correspondance des lignes V1 (R-LOG-01), par exemple `tag « relay-failed » posé dans Mailpit` → entrée `failed/` ;
     - lien avec Postfix : `status=sent (250 2.0.0 <ID> mis en file)`.
   - **« Où est passé mon mail ? »** : `journalctl -u postfix@-` par destinataire (nom d'unité à vérifier) → ID de file → `<ID>` du relais → commande « montrer » → API.
   - **Dépannage** : droits de la socket, `452` (spool plein), `451`, `401`, `403`, `404`, base différente (8.6), WARN de file Postfix (2.8).
   - **Restaurer** : le point 8 de 3.8 devient « rejouer les mails voulus de moins de 7 jours par la commande de renvoi du relais ». Ce point est aussi corrigé dans le README de `v2/api`.
   - **« Pour les habitués de la V1 »** : seule section où restent `status.php`, `retry-failed.php`, le tag `relayed`, l'interface Mailpit et `journalctl -u mailpit-relay`, avec leurs équivalents.
2. **Partie 7 réécrite en place**. Le titre reste « Partie 7 — Relayer le contenu complet des mails vers une API » : les liens entrants survivent. Jusqu'à [9.1](009-01-tutoriel-d-installation-v2.md), ce sont bien les Parties 7 et 8 : les renvois écrits ici (README, documentation intégrée) les citent sous ces numéros, et 9.1 les corrige quand il renumérote. Un encadré en tête des deux Parties renvoie à `v2-jalon-6` pour leur version V1.
   - Contenu :
     - schéma ;
     - prérequis : Postfix (Parties 1 à 3) et API Phoenix ;
     - étapes : image, spool, Quadlet, socket, transport Postfix, configuration, démarrage, test ;
     - « Au quotidien » et « Dépannage relais » repris du README, en version courte.
   - Les symptômes ufw et `aardvark-dns` du réseau `mailpit` partent. Ceux du réseau du relais restent.
   - L'annexe Debian 12 part : Debian 12 fournit Podman 4.3, sans Quadlet (arrivé avec Podman 4.4), comme le dit déjà la Partie 7 V1. Le relais Elixir n'a pas de variante sans Quadlet.
   - Les ancres citées ailleurs (`#étape-1--installer-les-outils` en Partie 8) sont gardées, ou leurs liens corrigés dans la même PR.
3. **Partie 8 réécrite** : recette de [8.3](008-03-recette-de-bout-en-bout.md) sous forme de tutoriel, avec les marques 🖥️ et 💻.
   - **Phases 1 et 2 (OVH)** : remplacées par un renvoi au README de `v2/api`.
   - **Phases 3 à 5** :
     - vrai mail, HTML avec image et pièce, pièce trop grosse, mail tronqué ;
     - rafale de 10, `wait` et `since` ;
     - relais arrêté, mauvais jeton, renvoi, redémarrage ;
     - spool plein → `452`.
   - **Garde-fou** : les commandes gardent `${TO:?…}` (piège T-3).
   - **Journal des tests V1** : il devient une annexe « Résultats de la V1 ».
4. **Corrections minimales** (réécriture complète en [9.1](009-01-tutoriel-d-installation-v2.md)) :
   - `docs/mailpit.md` : schéma et sommaire ;
   - Partie 1 : bandeau « V1 seulement : Mailpit est retiré » ;
   - Partie 4 : hook `amnesic-cert-deploy.sh` de [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) ;
   - Partie 5 :
     - « Mailpit (image du conteneur) » et « Changer le mot de passe de l'interface web » reçoivent un bandeau « V1 seulement » ;
     - « Vérifier l'état du service » ajoute `postqueue -p`, l'état du relais et `systemctl --failed` (unités `amnesic-*`, [8.6](008-06-domaines-synchronises.md)) ;
     - « Données et sauvegardes » reprend les deux archives de [2.12](002-12-bascule-documentation-et-observation.md) telles que 8.5 les laisse (configuration ; secrets chiffrés), sans aucun mail ;
   - Partie 6 : bandeau « la V2 n'utilise plus de webhook » ;
   - `relay/README.md` : bandeau « Version 1 (PHP, Mailpit), plus en service », avec un lien vers `v2/relay/README.md` ;
   - `api/README.md` : « Brancher un domaine » = MX puis Dashboard (8.6) ;
   - `v2/postfix/README.md` : sections Mailpit retirées.
5. **Relecture des textes neutres.** Chaque ligne des tableaux de 4.8 et de 5.4 à 5.10 est confrontée au comportement final. Une décision est écrite par ligne : gardé ou changé.
   - **Inscription et connexion** ([5.4](005-04-connexion-inscription-et-mots-de-passe.md)) : l'accroche proposée, « Lisez les mails de test des listes de vos équipes. », est relue contre les droits finals ; le texte SIGNIN-NOADMIN (EC-19) ne cite aucun outil V1.
   - **`wait`** ([5.10](005-10-documentation-integree.md)) : aucun texte ne dit que le serveur vérifie chaque seconde ; ils décrivent le réveil immédiat, avec un repli périodique (EC-13, [D14](001-01-decisions-architecture.md)). Les conseils au client (pas plus d'une vérification par seconde, `pollInterval` de 1000 ms du SDK) restent.
   - **Suppression définitive** : « Une copie brute reste au plus 7 jours sur le serveur de réception » n'est gardé que si l'archive de [7.8](007-08-refus-archive-et-commandes.md) garde bien le brut 7 jours au plus après réception, même après une suppression par l'API (à vérifier). Sinon, la phrase suit 7.8. La durée vient d'une seule constante.
   - **Origine de `since`** : `created_at` est l'heure de remise au relais (EC-10). Le texte proposé pour `api#lister` est « `created_at` est l'heure d'enregistrement par le serveur de réception : quelques secondes après la réception, plus tard si le relais était arrêté ». `attendre#conseils` et `sdk` gardent « à l'heure du serveur de mails ».
   - **Page Statut** :
     - au J0 de 8.5, la variante PHP part (`mailpit-relay<s>`, `bin/status.php`) : restent `journalctl -u amnesic-relay<s>` et `amnesic-relay status` ([7.8](007-08-refus-archive-et-commandes.md)), précédé de `AMNESIC_RELAY_INSTANCE=preprod` en préproduction ;
     - le nom d'unité reste tiré de la configuration (suffixe de `API_UNIT_NAME`, [5.9](005-09-utilisateurs-et-page-statut.md)), jamais écrit en dur. Même vérification pour la page 500 de [3.1](003-01-projet-configuration-et-journal.md) (`journalctl -u <API_UNIT_NAME>`), et pour `status` et les messages des commandes du relais, qui citent `journalctl -u <RELAY_UNIT_NAME>` ([7.8](007-08-refus-archive-et-commandes.md)), jamais `amnesic-relay` ;
     - une aide sous « Mails en attente » : « reçus par le serveur, pas encore enregistrés par l'API (spool du relais et file Postfix) ».
   - **Domaines** (5.6, `organisations#parametres`) : « accepté automatiquement quelques minutes après son ajout » ([8.6](008-06-domaines-synchronises.md)).
   - **`@example_message_id`** : un ID au format D9, calculé par la fonction de [7.3](007-03-spool-durable.md) sur un mail du corpus de [1.5](001-05-corpus-mime-de-reference.md). On n'invente pas la valeur.
   - Un texte du Dashboard qui s'écarte de la proposition du jalon 5 met à jour la ligne EC-26 du registre de [001-03](001-03-specification-du-contrat-v1.md) (textes du Dashboard), sous le même numéro. Un texte d'exploitation (journal, page 500) va au README.
6. **Communication du jalon 8** ([1.7](001-07-strategie-de-bascule-et-communication.md) : modèle d'annonce, publics A1 à A4, canal de signalement) :
   - **Avant le palier 1 de [8.2](008-02-bascule-progressive-par-domaine.md), rappel avant le palier 2** (calendrier de 1.7), pour les domaines basculés :
     - ID de 26 caractères minuscules au lieu de 22 en base62 (EC-09). Le motif `^[A-Za-z0-9_-]{1,64}$` est inchangé. A1 : ne pas supposer de longueur ni de casse ;
     - `created_at` = remise au relais (EC-10) ;
     - un `Received` de moins : celui de Mailpit disparaît de `headers`, et `size` baisse d'autant (EC-20, mesuré en [8.3](008-03-recette-de-bout-en-bout.md)). Le `Received` de Postfix (EC-12) est là depuis le jalon 2 ;
     - un mail de plus de 1000 pièces est enregistré avec ses 1000 premières pièces au lieu d'être refusé (EC-14) ;
     - après une coupure entre Postfix et le relais, un destinataire peut rarement recevoir un mail de plus, avec un autre ID (EC-30) ;
     - un mail adressé à deux domaines peut apparaître deux fois, chacun avec un `Bcc` partiel (EC-21, jusqu'au palier 3), et la page Statut montre deux relais ;
     - un mail retenu par Postfix compte dans « Mails en attente » (EC-23, clos au palier 3) ; un sous-domaine à deux niveaux est accepté s'il est déclaré, dès [8.6](008-06-domaines-synchronises.md) (EC-22).
   - **Avec le rapport de [8.3](008-03-recette-de-bout-en-bout.md)** : les écarts de `snippet` et d'en-têtes publiés, chacun avec sa ligne du registre.
   - **J-7 et J0 de [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)** :
     - plus d'interface Mailpit ;
     - copie brute de 7 jours dans l'archive du relais ;
     - A2 demande un renvoi à l'exploitant.
   - **A3** : rien ne change (même MX, même `550`).
   - **A4** : README et commandes.
   - Notes de version de l'étiquette `v2-jalon-8`.
7. **Contrôles en CI** (job de [6.6](006-06-documentation-de-l-api-phoenix.md), étendu) :
   - liens et ancres de `v2/relay/README.md`, `docs/` et `relay/README.md` ;
   - catalogue du journal du README comparé au module de journal du relais ;
   - tableau des `RELAY_*` comparé au module de configuration de 7.1 ;
   - `grep -rniw mailpit` sur la Partie 7, la Partie 8 et `v2/relay/README.md` : seules les sections « habitués de la V1 », « import » et l'annexe V1 répondent ;
   - tests de pages du Dashboard et des 7 chapitres : aucun « Mailpit » rendu.
8. **Lecture à froid** en préproduction. Une personne qui n'a rien écrit ici suit seulement les documents pour :
   - installer le relais de préproduction depuis la Partie 7 ;
   - jouer la phase 4 de la Partie 8 ;
   - retrouver un mail par « Où est passé mon mail ? » ;
   - relancer un refusé.

   Chaque manque est corrigé avant la fusion.
9. **Calendrier** :
   - un brouillon du README, utilisable par A4, est prêt dès le premier domaine de production de 8.2 ;
   - la PR complète est relue au go/no-go de 8.5 et fusionnée à son J0 : les textes « Mailpit est retiré » ne deviennent vrais qu'à ce moment.

## Comportements à préserver

| Contrat documentaire V1 | V2 | Écart |
|---|---|---|
| Titres et ancres citées des Parties 7 et 8 | Gardés, ou liens corrigés dans la même PR | — |
| `status.php`, `retry-failed.php`, renvoi par tag documentés (R-CLI-01, R-CLI-02, R-TAG-02) | Commandes de 7.8, avec leur correspondance V1 | — |
| Lignes de journal `[relay] …` décrites (R-LOG-01) | Catalogue vérifié en CI | Exploitation (README) |
| « Le mail reste dans Mailpit » (DEL-04) | Texte vérifié contre l'archive de 7.8 | EC-26 (Dashboard, documentation intégrée) |
| ID base62 de 22 caractères ; `Created` = réception par Mailpit | EC-09, EC-10 annoncés | Voulu ([D9](001-01-decisions-architecture.md), [D10](001-01-decisions-architecture.md)) |
| URL et ancres de la documentation intégrée ([5.10](005-10-documentation-integree.md)) | Inchangées | — |

## Tests

- **CI** :
  - contrôles du point 7 ;
  - `@example_message_id` vérifie `^[a-z2-7]{26}$` (alphabet à vérifier avec 7.3) et l'expression V1 des ID ;
  - les tests « aucun Mailpit » de [5.9](005-09-utilisateurs-et-page-statut.md) sont étendus à toutes les pages ; avec `API_UNIT_NAME=amnesic-api-preprod`, la page Statut cite `amnesic-relay-preprod`, sans variante PHP.
- **Préproduction** :
  - la Partie 8 est jouée telle qu'écrite, et chaque commande copiée-collée fonctionne ;
  - la lecture à froid du point 8 est faite.
- **Communication** : chaque ligne du registre visible au jalon 8 est présente dans au moins un message, et chaque message est relu par le décideur nommé.

## Critères d'acceptation

- [ ] `v2/relay/README.md` complet, liens et catalogue vérifiés en CI.
- [ ] Parties 7 et 8 réécrites ; Parties 1, 4, 5 et 6, `docs/mailpit.md`, `relay/README.md` et `api/README.md` vrais après 8.5.
- [ ] Une décision écrite pour chaque texte neutre ; `@example_message_id` au format D9 ; aucun « Mailpit » rendu dans le Dashboard.
- [ ] Point 8 de la restauration de 3.8 corrigé.
- [ ] Lecture à froid faite, manques corrigés.
- [ ] Messages envoyés avant les paliers 1 et 2 de 8.2, avec le rapport de 8.3, à J-7 et J0 de 8.5.
- [ ] PR fusionnée au J0 de 8.5, CI verte.

## Points d'attention

- **Ne pas écrire deux fois.** Les Parties 7 et 8 sont écrites dans leur forme finale : [9.1](009-01-tutoriel-d-installation-v2.md) les déplace et réécrit les Parties 1 à 6 sans les reprendre.
- **Durée de 7 jours.** Elle dépend de la rétention de l'archive de 7.8. Si elle change, tous les textes changent dans une seule PR.
- **Alphabet base32.** « Base32 minuscule » ([D9](001-01-decisions-architecture.md)) peut être RFC 4648 (`a-z2-7`) ou base32hex (`0-9a-v`), à vérifier avec 7.3 avant de publier un exemple.
- **Fusion trop tôt.** Avant le J0 de 8.5, un texte qui dit « Mailpit retiré » est faux. Une PR intermédiaire peut fusionner le README de `v2/relay` seul.
- **Écarts de `snippet`.** Ils viennent du rapport de 8.3. Un écart découvert après la publication prend le numéro libre suivant du registre (EC-31 et au-delà) et il est annoncé par le même canal.
