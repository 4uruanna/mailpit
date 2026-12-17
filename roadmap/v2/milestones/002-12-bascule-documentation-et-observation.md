# Étape 2.12 — Bascule, documentation et observation

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.7](002-07-corpus-a-travers-postfix.md), [2.8](002-08-supervision-de-la-file.md), [2.10](002-10-recette-sur-port-d-essai.md), [2.11](002-11-procedure-de-retour-arriere.md), [1.7](001-07-strategie-de-bascule-et-communication.md) · **Taille** : L

## Objectif

En production, Postfix tient le port 25 et Mailpit n'écoute plus que sur `127.0.0.1:1025`. Les sauvegardes couvrent la nouvelle configuration. La documentation V1 décrit l'état réel, et la CI V1 reste verte. Après 7 jours d'observation, les critères de sortie du jalon 2 sont cochés, l'étiquette `v2-jalon-2` est posée et le bilan de la fenêtre est envoyé.

## Existant V1

- **Mailpit sur le port 25** : `PublishPort=25:1025` dans `mailpit.container` ([Partie 1, étape 4](../../../docs/mailpit/01-podman.md)). Les domaines acceptés sont réglés par `MP_SMTP_ALLOWED_RECIPIENTS`.
- **ufw** : la règle routée `10.89.25.0/24 port 1025` (Partie 7) a remplacé `10.88.0.0/16 1025/tcp`, supprimée pendant la recette V1.
- **Sauvegarde** ([Partie 5](../../../docs/mailpit/05-maintenance.md), lignes 180-183) :
  - `podman volume export mailpit-data` ;
  - `tar czf mailpit-config.tar.gz /etc/mailpit /etc/containers/systemd/mailpit.container /usr/local/bin/mailpit-cert-deploy.sh /etc/letsencrypt /root/.secrets/ovh.ini`.

  Il y manque `mailpit.network` et `mailpit-relay.container`. `relay.env` est couvert par `/etc/mailpit`.
- **Textes V1 qui deviennent faux après la bascule** :

  | Fichier | Passage |
  |---|---|
  | [`docs/mailpit.md`](../../../docs/mailpit.md) l.9 | schéma `port 25 ──► Podman ──► Mailpit` |
  | [`01-podman.md`](../../../docs/mailpit/01-podman.md) | l.26 `disable --now exim4    # ou postfix` ; étape 3 et « Plusieurs domaines » (regex) ; l.103-104 `PublishPort=25:1025` ; étape 6 (règle `ufw route`) |
  | [`02-ovh-dns-zone.md`](../../../docs/mailpit/02-ovh-dns-zone.md) | l.47 (variante : regex) ; l.63 « Dites ensuite à Mailpit d'accepter ces domaines » |
  | [`03-test.md`](../../../docs/mailpit/03-test.md) | `journalctl -u mailpit -f` ; Dépannage l.21 (règle `ufw route`) et l.23 (« recipient rejected » → `MP_SMTP_ALLOWED_RECIPIENTS`) |
  | [`04-tls.md`](../../../docs/mailpit/04-tls.md) | étape 2 (hook) et étape 4 (TLS de Mailpit) |
  | [`05-maintenance.md`](../../../docs/mailpit/05-maintenance.md) | l.141 `attendu : 0.0.0.0:25 et 127.0.0.1:8025` ; l.147 `ufw status \| grep 1025` ; sauvegarde |
  | [`07-relay.md`](../../../docs/mailpit/07-relay.md) | l.129-137 : règle `ufw route … port 1025` |
  | [`08-tests-relay-api.md`](../../../docs/mailpit/08-tests-relay-api.md) | l.420 : `grep '^MP_SMTP_ALLOWED'` pour trouver l'adresse de test |
  | [`api/README.md`](../../../api/README.md) | l.489 (Dépannage « Aucun mail n'arrive sur le domaine d'une organisation ») ; l.756-763 (« Brancher un domaine », point 2) |
  | [`organizations.php`](../../../api/templates/organizations.php) l.40 | « … arriver dans Mailpit (enregistrement MX, et `MP_SMTP_ALLOWED_RECIPIENTS`) » |
  | [`organization-settings.php`](../../../api/templates/organization-settings.php) l.80 | « … domaine accepté par `MP_SMTP_ALLOWED_RECIPIENTS`. <?= $e($maxDomains) ?> domaines au plus. » |
  | [`docs-organisations.php`](../../../api/templates/docs-organisations.php) l.34-35 | « … arriver jusqu'à Mailpit (enregistrement MX, destinataires acceptés) » |

- **CI V1** ([`tests.yml`](../../../.github/workflows/tests.yml)) : jobs `api`, `relay`, `sdk`. Aucun test ne cite les textes d'aide des deux gabarits (vérifié par recherche dans `api/tests`).

## Travail à réaliser

1. **J-7, annonce** (modèle « Annonce » de [1.7](001-07-strategie-de-bascule-et-communication.md), publics A1 à A4). Elle dit :
   - **ce qui change** : bannière et réponses SMTP de Postfix (pas de `DSN`, `VRFY` refusé, fin de `DATA` en `250 2.0.0 Ok: queued as <ID de file>`, refus hors domaine pendant la session au code de [2.2](002-02-domaines-acceptes.md), limite de 50 Mo : EC-16), un `Received` de plus dans `headers` et un `size` un peu plus grand (EC-12), `Content-Length` et `Resent-Bcc` retirés (EC-15), champ d'en-tête de plus de 100 Kio tronqué (EC-17), un mail retenu dans la file de Postfix n'apparaît ni dans « Mails en attente » de la page Statut ni dans `status.php` (EC-23, jusqu'au jalon 8), coupure du port 25 de quelques secondes ;
   - **ce que vous devez faire** (A2) : lire « Brancher un domaine » mis à jour. Un domaine externe est désormais ajouté par l'exploitant dans la table de Postfix.
2. **PR de documentation V1**, préparée avant le J0 et fusionnée au J0 après les contrôles. Les jobs `api`, `relay` et `sdk` doivent être verts.
   - **Partie 1** :
     - exim4 seul à désactiver ;
     - nouvelle section « Postfix en frontal », qui renvoie aux gabarits `v2/postfix` et reprend les commandes de 2.1 à 2.5 ;
     - `PublishPort=127.0.0.1:1025:1025` ;
     - domaines selon 2.2 ;
     - étape 6 : `ufw allow 25/tcp`.

     Le titre « Plusieurs domaines » est gardé, ou ses liens entrants sont corrigés : `api/README.md` l.761 et `02-ovh-dns-zone.md` l.63 visent `#plusieurs-domaines`.
   - **Partie 2** : ajout d'un domaine = ligne dans la table de 2.2, puis `sudo postfix reload`.
   - **Partie 3** : suivi par `journalctl -u postfix@- -f` (nom d'unité à vérifier en [2.1](002-01-installation-et-socle-sans-envoi.md)). Nouvelles lignes de dépannage : refus `RCPT` (code de 2.2), `552 5.3.4`, `status=deferred`.
   - **Partie 4** : hook de [2.4](002-04-tls-et-certbot.md) (copie vers Mailpit et `postfix reload`). Les contrôles `openssl s_client` sont inchangés : c'est Postfix qui répond.
   - **Partie 5** :
     - `ss` attendu : `0.0.0.0:25` (Postfix), `127.0.0.1:1025` et `127.0.0.1:8025`, jamais `0.0.0.0:1025` ;
     - nouvelle section « Postfix et sa file » : commandes de [2.8](002-08-supervision-de-la-file.md), contrôle hebdomadaire du certificat copié ([2.11](002-11-procedure-de-retour-arriere.md)), mises à jour du paquet par `apt` ;
     - sauvegarde du point 4.
   - **Partie 7** : la règle `ufw route … port 1025` n'est plus nécessaire pour SMTP. Les règles sortantes du relais restent.
   - **Partie 8** : adresse de test lue dans la table de 2.2 ; journal des tests complété par le résumé de la recette de [2.10](002-10-recette-sur-port-d-essai.md).
   - **`api/README.md`**, les deux gabarits et `docs-organisations.php` : texte neutre, vrai avec et sans Mailpit ([D18](001-01-decisions-architecture.md)). Par exemple : « Ses mails doivent déjà arriver sur le serveur de réception : enregistrement MX vers ce serveur, et domaine ajouté à sa liste des domaines acceptés. »
   - **Limite de 50 Mo** ([2.5](002-05-limites-et-protections.md)) : ajoutée à `api/README.md`, section « Mails trop volumineux », comme première limite rencontrée (`552 5.3.4` pendant la session), avant celles de l'API. La Documentation du Dashboard Phoenix la reprend en [5.10](005-10-documentation-integree.md).
3. **J-1, go/no-go** ([1.7](001-07-strategie-de-bascule-et-communication.md)) :
   - recette de 2.10 verte ;
   - retour arrière de 2.11 chronométré ;
   - CI de [2.9](002-09-ci-de-la-configuration-postfix.md) verte ;
   - `status.php` à 0/0 ;
   - kit de retour vérifié ;
   - sauvegardes faites ;
   - paquet retenu jusqu'à la clôture, aucune mise à jour automatique pendant la fenêtre (R6 de [1.7](001-07-strategie-de-bascule-et-communication.md)) : `sudo apt-mark hold postfix`, vérifié par `apt-mark showhold` ;
   - décideur nommé ;
   - go donné : rappel envoyé aux publics A1 à A4 (créneau, coupure du port 25), canal de signalement cité ([1.7](001-07-strategie-de-bascule-et-communication.md)).
4. **Sauvegardes** ([D26](001-01-decisions-architecture.md)) du **serveur de mails** : Postfix et Mailpit, puis le relais Elixir à partir du jalon 8. Celle de l'API ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) reste distincte et ne la recouvre pas, même sur le même VPS ([D4](001-01-decisions-architecture.md)). La commande V1 est corrigée, complétée et coupée en deux archives, les secrets à part :

   ```bash
   # configuration, sans secret ; les fichiers de l'API relèvent de 3.8
   sudo tar czf amnesic-config.tar.gz --exclude='*/amnesic-api*' /etc/containers/systemd \
     /etc/postfix /usr/local/bin/mailpit-cert-deploy.sh /usr/local/lib/amnesic \
     /etc/systemd/system/amnesic-queue-check.service /etc/systemd/system/amnesic-queue-check.timer \
     /etc/tmpfiles.d/amnesic.conf /etc/default/amnesic-queue-check
   # secrets : chiffrés avant de quitter le serveur
   sudo tar czf amnesic-secrets.tar.gz /etc/mailpit /etc/letsencrypt \
     /root/.secrets/ovh.ini /root/retour-jalon-2
   ```

   - `/etc/containers/systemd` couvre `mailpit.container` (avec l'`ExecStartPost` de [2.3](002-03-transport-vers-mailpit-et-file.md)), `mailpit.network`, `mailpit-relay.container` et les Quadlets de préproduction de [2.6](002-06-chaine-de-preproduction.md). Le hook de [2.4](002-04-tls-et-certbot.md) est nommé explicitement (`mailpit-cert-deploy.sh`) ; [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) remplace ce nom par `amnesic-cert-deploy.sh`. Pas de motif `*cert-deploy.sh` : il prendrait aussi `amnesic-api-cert-deploy.sh` de [3.9](003-09-release-proxy-tls-et-preproduction.md), sauvegardé par [3.8](003-08-serveur-postgresql-et-sauvegardes.md).
   - `/etc/postfix` couvre les tables et leurs `.db` éventuels. Si le repli de [2.4](002-04-tls-et-certbot.md) est en place, `/etc/postfix/tls` contient la clé : il passe dans l'archive des secrets (`--exclude` dans la première).
   - L'archive des secrets contient le jeton OVH, la clé TLS, les mots de passe de Mailpit, le jeton du relais et le kit de retour. Elle est chiffrée sur le serveur (`age` ou `gpg`, outil noté au README), puis copiée hors du serveur ; la copie en clair est effacée.
   - Aucun mail n'est sauvegardé, comme l'a choisi [3.8](003-08-serveur-postgresql-et-sauvegardes.md) : ni `podman volume export mailpit-data` (retiré de la Partie 5), ni la file Postfix, simple transit vidé avant toute intervention.
   - **Mises à jour prévues des deux listes** : [8.1](008-01-transport-lmtp-et-file.md) ajoute la configuration du relais Elixir (point 13 de [7.1](007-01-application-configuration-et-deploiement.md) : `/etc/amnesic/relay*.env`, `deploy-relay`, `/usr/local/bin/amnesic-relay` ; ses Quadlets sont déjà couverts) et l'export de ses secrets Podman dans l'archive chiffrée ; [8.6](008-06-domaines-synchronises.md) ajoute les unités `/etc/systemd/system/amnesic-domains*` et les fichiers `/etc/default/amnesic-domains*` ; [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) retire `/etc/mailpit` et `/root/retour-jalon-2`, et renomme le hook (ci-dessus).
5. **J0, bascule**, dans un créneau de faible trafic. Chaque ligne est horodatée dans le journal de bascule (R11) :
   1. contrôles préalables : `status.php` à 0/0, `sudo postqueue -p` vide, `postconf -n` égal à l'attendu ;
   2. message de début de bascule ([1.7](001-07-strategie-de-bascule-et-communication.md)) aux publics A1 à A4 ;
   3. rendu de `values/production.env` avec le service `smtp inet` sur le port 25 et celui du port d'essai `2525` retiré, installé dans `/etc/postfix`, puis `sudo postfix check` ;
   4. `mailpit.container` : la ligne `PublishPort=25:1025` est retirée (`PublishPort=127.0.0.1:1025:1025` est en place depuis [2.3](002-03-transport-vers-mailpit-et-file.md)) ; `MP_SMTP_ALLOWED_RECIPIENTS` mis en commentaire dans `mailpit.env` ([2.2](002-02-domaines-acceptes.md), point 8) ; `sudo systemctl daemon-reload` ;
   5. `sudo systemctl restart mailpit && sudo systemctl restart postfix` : début et fin de la coupure notés ;
   6. si ufw est actif : `sudo ufw allow 25/tcp comment 'Postfix SMTP'`. La règle routée vers `10.89.25.0/24:1025` reste jusqu'à la clôture, pour faciliter un retour arrière ;
   7. contrôles :
      - `sudo ss -ltnp | grep -E ':(25|1025|8025) '` ;
      - `swaks` local accepté et refusé (Partie 1, étape 5) ;
      - `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr` ;
      - depuis l'extérieur : `swaks` accepté, et anti-relais (`--to essai@example.org` refusé) ;
      - vrai mail Gmail (Partie 3) et phase 4.5 de la Partie 8 ;
      - test checktls.com ;
      - `status.php`, page Statut ;
   8. un contrôle rouge ou un déclencheur de 2.11 : retour arrière, sans improvisation ;
   9. tout vert : fusion de la PR de documentation, message de fin de bascule du J0 ([1.7](001-07-strategie-de-bascule-et-communication.md)).
6. **Observation de 7 jours** (fenêtre unique, R4). Les contrôles ci-dessous sont faits chaque jour et notés au journal (`postfix@-` : nom d'unité à vérifier en 2.1) :

   | Contrôle | Commande | Seuil |
   |---|---|---|
   | Rebonds | `journalctl -u postfix@- --since "<début>" \| grep 'status=bounced' \| grep -vc 'relay=none'` | 0 |
   | Courrier local refusé | même commande avec `grep 'relay=none'` | chaque ligne expliquée ([2.8](002-08-supervision-de-la-file.md)) |
   | Retards vers Mailpit | `journalctl -u amnesic-queue-check --since "<début>" -p warning` | aucune durée ≥ 60 min dans les WARN |
   | Livraison hors transport interne | `journalctl -u postfix@- --since "<début>" \| grep 'relay=' \| grep -v -e 'relay=127.0.0.1\[127.0.0.1\]:102[56]' -e 'relay=none'` | vide |
   | Refus légitimes | lignes `NOQUEUE: reject` relues | aucun domaine attendu refusé |
   | Relais et API | `status.php`, page Statut | 0/0 hors rafale ; relais connecté |
   | Anti-relais externe | `swaks` depuis l'extérieur vers `essai@example.org` | refusé |

7. **Clôture** :
   - rejouer depuis l'extérieur l'anti-relais (SEC-1 de 2.10) et l'anti-rebond (SEC-3, sur la préproduction), cette fois sur le port 25 ;
   - vérifier que le rapport de [2.7](002-07-corpus-a-travers-postfix.md) est produit ;
   - cocher les critères de sortie du [jalon 2](002-postfix-en-frontal-de-mailpit.md) ;
   - retirer la règle routée `10.89.25.0/24 port 1025` (Postfix joint Mailpit depuis l'hôte, sans passer par `FORWARD`, à vérifier par un mail juste après le retrait) et le noter dans le kit de 2.11 ;
   - lever la retenue du paquet (`sudo apt-mark unhold postfix`) ; après chaque mise à jour, `postconf -n` est comparé à l'attendu ;
   - poser l'étiquette `v2-jalon-2` sur le commit déployé (R6) et envoyer le bilan de la fenêtre ([1.7](001-07-strategie-de-bascule-et-communication.md)).

   Le kit de retour est gardé jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md).

## Comportements à préserver

| Comportement | V1 | Après bascule | Décision |
|---|---|---|---|
| Adresses et domaines acceptés | regex de Mailpit | table de Postfix, même ensemble | à préserver ([D20](001-01-decisions-architecture.md)) |
| Interface Mailpit `127.0.0.1:8025`, rétention 7 jours et 4096 mails | oui | inchangées | à préserver |
| Relais PHP, API, `status.php`, ping de santé | oui | inchangés ; la file de Postfix n'y est pas comptée | à préserver ; écart temporaire EC-23 ([2.8](002-08-supervision-de-la-file.md)) |
| Ajout d'un domaine externe | regex + `systemctl restart mailpit` | table de Postfix + `postfix reload`, sans coupure | changement annoncé (A2) |
| Bannière, capacités, limite de taille, code de refus | ceux de Mailpit | ceux de Postfix (2.2, 2.5) | changement annoncé, EC-16 |
| `headers`, `size` | un `Received` | deux | écart assumé EC-12 |

## Tests

- **Portés** : Parties 3, 4 (étape 5) et 5 (« Vérifier l'état du service »), et phase 4.5 de la Partie 8, au J0. CI V1 (`api`, `relay`, `sdk`) sur la PR de documentation.
- **Nouveaux** :
  - contrôles quotidiens du point 6 ;
  - anti-relais et anti-rebond rejoués à la clôture ;
  - restauration des deux archives sur une VM, déchiffrement compris : `postfix check` sans erreur, `postconf -n` égal à l'attendu, certificat et `mailpit.env` présents ;
  - liens de la documentation modifiée vérifiés (ancres comprises).

## Critères d'acceptation

- [ ] `ss` montre Postfix sur `0.0.0.0:25`, Mailpit sur `127.0.0.1:1025` et `127.0.0.1:8025`, et rien d'autre de Mailpit.
- [ ] 7 jours sans mail `deferred` de plus d'1 h vers Mailpit.
- [ ] Zéro `status=bounced` sur la fenêtre (lignes `relay=none` du courrier local expliquées une à une), et aucune livraison hors transport interne.
- [ ] Tests externes anti-relais et anti-rebond verts au J0 et à la clôture.
- [ ] `status.php` à 0/0 à la clôture.
- [ ] Rapport de [2.7](002-07-corpus-a-travers-postfix.md) produit.
- [ ] Sauvegardes faites (archive des secrets chiffrée, hors du serveur) et restaurées sur VM.
- [ ] PR de documentation fusionnée avec la CI V1 verte. `grep -rn MP_SMTP_ALLOWED_RECIPIENTS docs api` ne renvoie plus que la configuration de Mailpit en Partie 1, si elle est gardée.
- [ ] Rappel du J-1, messages de début et de fin du J0 et bilan de la fenêtre envoyés ; étiquette `v2-jalon-2` posée, journal de bascule archivé.

## Points d'attention

> ⚠️ Si `MP_SMTP_ALLOWED_RECIPIENTS` reste plus étroit que la table de Postfix, Mailpit répond `550` à un mail que Postfix a accepté. Avec `soft_bounce`, ce mail reste alors en file jusqu'à 7 jours. C'est pourquoi elle est mise en commentaire au J0 ([2.2](002-02-domaines-acceptes.md), point 8) ; si elle restait, le WARN de 2.8 le signalerait.

- **Coupure** : pendant le redémarrage, les expéditeurs reçoivent un refus de connexion et réessaient plus tard, souvent après plusieurs minutes. Un `wait` de CI lancé à ce moment peut expirer : c'est dit dans l'annonce.
- **`PublishPort` sur `127.0.0.1`** : la redirection locale de Podman a été prouvée en recette (préalable de 2.10). Ne pas la changer au J0.
- **Pare-feu réseau OVH** et redirection de la box : inchangés (TCP 25 entrant).
- **Ancres** : renommer un titre des Parties 1 à 5 casse des liens internes (`#étape-6--ouvrir-le-port-25-dans-le-pare-feu` dans la Partie 3, `#plusieurs-domaines`). Il faut les vérifier dans la PR.
- **Une seule fenêtre à la fois** (R4) : aucune autre bascule pendant les 7 jours.
