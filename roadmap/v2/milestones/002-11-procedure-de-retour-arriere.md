# Étape 2.11 — Procédure de retour arrière

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.3](002-03-transport-vers-mailpit-et-file.md), [2.4](002-04-tls-et-certbot.md), [2.8](002-08-supervision-de-la-file.md), [2.9](002-09-ci-de-la-configuration-postfix.md) (scénario `retour`), [1.7](001-07-strategie-de-bascule-et-communication.md) ; répétée avant la clôture de [2.10](002-10-recette-sur-port-d-essai.md) · **Taille** : S

## Objectif

Une procédure écrite, répétée et chronométrée **avant** la bascule rend le port 25 à Mailpit, avec son TLS et sa regex de destinataires, sans perdre de mail. Postfix cesse d'abord d'accepter, puis vide sa file vers Mailpit, puis s'arrête. La procédure reste applicable jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), tant que le hook Certbot copie le certificat pour Mailpit ([1.7](001-07-strategie-de-bascule-et-communication.md)).

## Existant V1

L'état à retrouver est celui des Parties 1, 4 et 7 :

- **Quadlet** `/etc/containers/systemd/mailpit.container` ([Partie 1](../../../docs/mailpit/01-podman.md)) : `PublishPort=25:1025`, `PublishPort=127.0.0.1:8025:8025`, `Volume=/etc/mailpit/certs:/certs:ro`, `Network=mailpit.network`.
- **`/etc/mailpit/mailpit.env`** :
  - `MP_SMTP_ALLOWED_RECIPIENTS` (en production `@([a-z0-9-]+\.)?mail\.amnesic\.dev$`) ;
  - `MP_SMTP_TLS_CERT=/certs/fullchain.pem` et `MP_SMTP_TLS_KEY=/certs/privkey.pem`.
- **Hook** `/usr/local/bin/mailpit-cert-deploy.sh` ([Partie 4](../../../docs/mailpit/04-tls.md)) : il copie `fullchain.pem` et `privkey.pem` dans `/etc/mailpit/certs`, puis lance `systemctl restart mailpit` (`set -e`).
- **ufw** ([Partie 7](../../../docs/mailpit/07-relay.md)) : `ufw route allow proto tcp to 10.89.25.0/24 port 1025 comment 'Mailpit SMTP (reseau mailpit)'`, plus les règles sortantes du relais, qui ne changent pas.
- **Contrôles** ([Partie 5](../../../docs/mailpit/05-maintenance.md)) :
  - `ss -ltnp` montre `0.0.0.0:25` et `127.0.0.1:8025` ;
  - `swaks --server 127.0.0.1 --port 25 --to essai@test.mondomaine.fr --tls` est accepté ;
  - un destinataire hors domaine est refusé en 5xx ([Partie 1, étape 5](../../../docs/mailpit/01-podman.md)).
- **Pas de procédure de retour arrière en V1** : sans file avant Mailpit, rien n'était à vider.

## Travail à réaliser

1. **Rédiger** `v2/postfix/retour-arriere.md` : préalables, déclencheurs, étapes, contrôles, avec une case et une heure par ligne. Ce fichier est recopié dans le journal de bascule (R11 de [1.7](001-07-strategie-de-bascule-et-communication.md)) le jour où il sert.
2. **Kit de retour**, préparé au J-1 de [2.12](002-12-bascule-documentation-et-observation.md) dans `/root/retour-jalon-2/` (`chmod 700`) :
   - copies V1 de `mailpit.container`, `mailpit.env` (regex et TLS) et `mailpit-cert-deploy.sh` (avec `systemctl restart mailpit`) ;
   - sortie de `sudo ufw status numbered` avant bascule ;
   - empreinte de l'image Mailpit ([D27](001-01-decisions-architecture.md)).

   Une seconde personne vérifie le kit avant le go. [8.4](008-04-import-depuis-mailpit.md) y dépose aussi `mailpit-relay.container` et `mailpit-relay-preprod.container`, jusqu'à la destruction du kit en [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md).
3. **Préalables vérifiés chaque semaine pendant les jalons 2 à 8** (ligne ajoutée aux contrôles de la Partie 5 par 2.12) : le hook de [2.4](002-04-tls-et-certbot.md) copie toujours le certificat. La date de fin de `/etc/mailpit/certs/fullchain.pem` (`openssl x509 -noout -enddate -in …`) doit être égale à celle de `/etc/letsencrypt/live/mail.mondomaine.fr/fullchain.pem`.
4. **Déclencheurs** ([1.7](001-07-strategie-de-bascule-et-communication.md)) :
   - une ligne `status=bounced` hors `relay=none` du courrier local du serveur ([2.8](002-08-supervision-de-la-file.md)) ;
   - une livraison hors du transport interne ;
   - un test anti-relais rouge ;
   - un mail `deferred` depuis plus d'1 h sans cause comprise.

   La décision revient au décideur nommé dans le dossier de go, et elle est notée au journal avec l'heure.
5. **Procédure**. Chaque étape a son contrôle ; on ne passe à la suivante qu'avec le résultat attendu.

   | # | Commande | Attendu |
   |---|---|---|
   | 1 | `sudo podman exec mailpit-relay php /app/bin/status.php` ; `cat /run/amnesic/postfix-queue.json` | état initial noté au journal |
   | 2 | `sudo postconf -e 'master_service_disable = smtp/inet'` puis `sudo postfix reload` (paramètre disponible depuis Postfix 2.6, forme `smtp/inet` à vérifier ; repli : `sudo postconf -M# smtp/inet`, Postfix ≥ 2.11) | `sudo ss -ltn \| grep ':25 '` vide : plus aucune connexion acceptée, les expéditeurs réessaieront |
   | 3 | `sudo postqueue -f`, puis attendre | `sudo postqueue -p` affiche `Mail queue is empty` ; `pending` à 0 pour `mailpit` dans le fichier de 2.8 |
   | 4 | `sudo systemctl disable --now postfix` | `systemctl is-active postfix` : `inactive` |
   | 5 | remettre `mailpit.container` et `mailpit.env` du kit (`PublishPort=25:1025`, regex, TLS) ; retirer ou neutraliser l'`ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready 1025` de [2.3](002-03-transport-vers-mailpit-et-file.md) (absent de la copie V1 du kit) ; `sudo systemctl daemon-reload && sudo systemctl restart mailpit` | `systemctl status mailpit` : `active (running)` |
   | 6 | remettre le hook V1 du kit à la place du hook de 2.4 | `sudo RENEWED_LINEAGE=/etc/letsencrypt/live/mail.mondomaine.fr /usr/local/bin/mailpit-cert-deploy.sh` sans erreur |
   | 7 | si ufw est actif : `sudo ufw delete allow 25/tcp` ; si elle a été retirée, `sudo ufw route allow proto tcp to 10.89.25.0/24 port 1025 comment 'Mailpit SMTP (reseau mailpit)'` | `sudo ufw status numbered` identique à la copie du kit |
   | 8 | `sudo ss -ltnp \| grep -E ':(25\|8025) '` | `0.0.0.0:25` et `127.0.0.1:8025` |
   | 9 | `swaks --server 127.0.0.1 --port 25 --to "${TO:?…}" --tls` ; puis `--to quelquun@gmail.com` | accepté ; refus 5xx après `RCPT TO` |
   | 10 | `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr </dev/null` | `CN=mail.mondomaine.fr`, `Verify return code: 0 (ok)` |
   | 11 | depuis l'extérieur : `swaks --server mail.mondomaine.fr --to "${TO:?…}"`, puis un vrai mail Gmail ([Partie 3](../../../docs/mailpit/03-test.md)) | arrivés dans l'API (`enregistré par l'API` dans `journalctl -u mailpit-relay`) |
   | 12 | `status.php` quelques minutes plus tard ; page Statut | 0/0 ; relais connecté |

6. **Si la file ne se vide pas** (étape 3) : la cause est presque toujours Mailpit (arrêté, plein, refus). On répare Mailpit d'abord. On ne supprime jamais un mail de la file ([D8](001-01-decisions-architecture.md)). Si l'urgence impose d'aller au bout, Postfix est arrêté avec sa file intacte dans `/var/spool/postfix`. Il sera relancé plus tard, `smtp/inet` toujours désactivé, pour la vider (`postfix start`, `postqueue -f`).
7. **Communication** : message « incident » de [1.7](001-07-strategie-de-bascule-et-communication.md) aux publics concernés. Ensuite : analyse au journal, correctif, nouvelle recette partielle (2.10), nouvelle bascule avec un nouveau go.
8. **Répétition chronométrée**, avant de clore [2.10](002-10-recette-sur-port-d-essai.md), sur une VM Debian 13 jetable qui reproduit le serveur : Quadlets des Parties 1 et 7, Postfix rendu depuis `v2/postfix`, fausse API d'enregistrement de [1.5](001-05-corpus-mime-de-reference.md). On y joue :
   - la bascule de 2.12 ;
   - un incident : Mailpit arrêté et 20 mails en file ;
   - le retour arrière complet.

   On compte les mails injectés et les mails arrivés dans la fausse API. La durée mesurée est reportée dans le dossier de go et dans l'annonce (durée de coupure possible).

## Comportements à préserver

| Comportement | V1 | Après retour arrière | Décision |
|---|---|---|---|
| Mailpit sur 25, STARTTLS, regex | oui | identique (fichiers du kit) | à retrouver à l'identique |
| Hook qui redémarre Mailpit | oui | hook V1 remis | à retrouver, sinon certificat expiré sans bruit |
| Règle ufw routée vers `10.89.25.0/24:1025` | présente | remise si elle a été retirée | à retrouver |
| Mails reçus pendant le jalon 2 | — | gardent le `Received` de Postfix (EC-12) | différence assumée, sans effet sur l'API |
| Aucun mail perdu | — | file vidée avant l'arrêt, ou gardée sur disque | obligatoire ([D8](001-01-decisions-architecture.md)) |

## Tests

- **Exercice sur table** de [1.7](001-07-strategie-de-bascule-et-communication.md), avant 2.10 : lecture de la procédure, rôles, déclencheurs.
- **Répétition sur VM** (point 8) : zéro mail perdu, durée notée.
- **Banc de CI** : scénario `retour` ajouté à `v2/postfix/tests/` ([2.9](002-09-ci-de-la-configuration-postfix.md)). Il désactive `smtp/inet` puis recharge : port fermé. Ensuite, un mail en file est livré par `postqueue -f`, et `postfix stop` laisse une file vide. La syntaxe de `master_service_disable` est donc vérifiée en CI.

## Critères d'acceptation

- [ ] `v2/postfix/retour-arriere.md` existe, relu par une seconde personne.
- [ ] Répétition sur VM faite : 20 mails injectés, 20 arrivés, durée notée au dossier de go.
- [ ] Le scénario `retour` est vert en CI.
- [ ] Kit présent et vérifié sur le serveur avant le J0 de 2.12.
- [ ] Mailpit démarre même quand Postfix est arrêté (pas de `ExecStartPost` bloquant).
- [ ] Contrôle hebdomadaire du certificat copié ajouté à la Partie 5.

## Points d'attention

> ⚠️ Un `ExecStartPost=` de vidage sans préfixe `-` ferait échouer le démarrage de Mailpit quand le vidage échoue (Postfix arrêté entre-temps, script absent) : le `-` de `ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready 1025` ([2.3](002-03-transport-vers-mailpit-et-file.md)) ne doit jamais disparaître. Le hook de [2.4](002-04-tls-et-certbot.md) ne recharge Postfix que si `postfix status` réussit, et ne redémarre Mailpit que s'il tient le port 25 : il fonctionnerait aussi après le retour arrière. Le kit remet quand même le hook V1, pour retrouver l'état V1 à l'identique.

- **Coupure du port 25** entre les étapes 2 et 5 : sa durée dépend de la vidange. Les serveurs expéditeurs réessaient ; les CI qui envoient pendant ce temps voient un `wait` plus long.
- **Redémarrage intempestif de Postfix** (mise à jour du paquet, redémarrage du serveur) : `systemctl disable` et `master_service_disable` restent en place tous les deux. Le comportement de `deb-systemd-invoke` sur une unité désactivée est à vérifier.
- **File de préproduction** : ses mails suivent la même règle (vidés ou gardés sur disque, jamais supprimés).
- **Préproduction après le retour** : la regex V1 accepte un niveau de sous-domaine. Les mails à `preprod.test.mondomaine.fr` arrivent donc de nouveau dans le Mailpit de production, comme « non attribués », et la chaîne de [2.6](002-06-chaine-de-preproduction.md) n'est plus alimentée. On le signale aux publics de la préproduction avec le message « incident ».
- **Box** : inchangée (25 → 25) dans les deux sens de la bascule.
