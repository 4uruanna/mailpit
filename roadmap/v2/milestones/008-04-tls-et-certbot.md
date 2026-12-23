# Étape 8.4 — TLS et Certbot

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [8.1 — Installation et socle sans envoi](008-01-installation-et-socle-sans-envoi.md) ; certificat de Mailpit sur la machine depuis [2.2](002-02-reception-v1-sur-la-machine.md) · **Taille** : S

## Objectif

Postfix propose STARTTLS sans l'exiger, avec le certificat Let's Encrypt de `mail.mondomaine.fr` que le Certbot de la machine tient déjà pour Mailpit (validation DNS-01 chez OVH). Il écrit dans l'en-tête `Received` et dans son journal si la session était chiffrée. Le crochet de déploiement de Certbot sert les deux démons jusqu'au retrait de Mailpit ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) :
- il recharge Postfix ;
- il copie toujours le certificat pour Mailpit tant que Mailpit est installé, et ne redémarre Mailpit que si celui-ci tient le port 25.

Ainsi, un retour arrière ([9.2](009-02-procedure-de-retour-arriere.md)) retrouve un Mailpit au certificat valide.

## Existant V1

[Partie 4](../../../docs/mailpit/04-tls.md) (TLS-01 à TLS-05, SMTP-03, SMTP-04) :
- **Certbot** :
  - installé par pip avec le plugin `dns-ovh` ;
  - validation DNS-01, aucun port 80 ni 443 ouvert pour lui ;
  - identifiants dans `/root/.secrets/ovh.ini` (600) ;
  - renouvellement par le minuteur maison `certbot-renew.timer`.
- **Certificat** : obtenu par `certbot certonly --dns-ovh … -d mail.mondomaine.fr … --deploy-hook /usr/local/bin/mailpit-cert-deploy.sh` ([étape 3](../../../docs/mailpit/04-tls.md#étape-3--obtenir-le-certificat-validation-dns-via-lapi-ovh)). Les options sont gardées dans `/etc/letsencrypt/renewal/mail.mondomaine.fr.conf`.
- **Crochet** ([étape 2](../../../docs/mailpit/04-tls.md#étape-2--créer-le-script-de-déploiement)) : `set -e` ; `install -d -m 700 /etc/mailpit/certs` ; copie en 600 de `fullchain.pem` et `privkey.pem` depuis `$RENEWED_LINEAGE` ; `systemctl restart mailpit`. La relance à la main est documentée dans le dépannage : `sudo RENEWED_LINEAGE=/etc/letsencrypt/live/mail.mondomaine.fr /usr/local/bin/mailpit-cert-deploy.sh`.
- **Mailpit** ([étape 4](../../../docs/mailpit/04-tls.md#étape-4--brancher-le-certificat-sur-mailpit)) : `MP_SMTP_TLS_CERT=/certs/fullchain.pem`, `MP_SMTP_TLS_KEY=/certs/privkey.pem`, `Volume=/etc/mailpit/certs:/certs:ro`. Il n'y a **pas** de `MP_SMTP_REQUIRE_STARTTLS` : certains expéditeurs ne savent pas faire de TLS.
- **Vérifications** ([étape 5](../../../docs/mailpit/04-tls.md#étape-5--vérifier)) :
  - `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr` doit montrer `CN = mail.mondomaine.fr`, l'émetteur Let's Encrypt et `Verify return code: 0 (ok)` ;
  - puis `swaks --tls`, `certbot renew --dry-run` et checktls.com ;
  - le `Received` de Mailpit dit seulement `with SMTP` : savoir si un expéditeur chiffre demande `tcpdump`.
- **Maintenance** : [Partie 5, « Certbot »](../../../docs/mailpit/05-maintenance.md#certbot) et [« Certificat TLS »](../../../docs/mailpit/05-maintenance.md#certificat-tls). Let's Encrypt n'envoie plus d'avertissement avant l'expiration. On compare donc la date de `certbot certificates` à celle du certificat réellement présenté sur le port 25, et on relance le crochet à la main si elles diffèrent.

## Travail à réaliser

1. **Réglages** (`v2/postfix/main.cf`) :
   ```ini
   smtpd_tls_security_level = may
   smtpd_tls_chain_files = /etc/letsencrypt/live/mail.mondomaine.fr/privkey.pem,
       /etc/letsencrypt/live/mail.mondomaine.fr/fullchain.pem
   smtpd_tls_loglevel = 1
   smtpd_tls_received_header = yes
   ```
   - `may` : TLS opportuniste, comme Mailpit. `encrypt`, l'équivalent de `MP_SMTP_REQUIRE_STARTTLS`, est écarté.
   - `smtpd` lit la clé en root avant d'entrer dans le chroot (à vérifier). On pointe donc directement sur `live/` : Postfix ne garde aucune copie à tenir à jour. Repli si la lecture échoue : le crochet copie aussi vers `/etc/postfix/tls/` (700), `smtpd_tls_chain_files` y pointe, et ce dossier passe dans le jeu « secrets » du fragment de sauvegarde de [8.1](008-01-installation-et-socle-sans-envoi.md).
   - Protocoles et chiffrements restent aux défauts de Postfix. Durcir ne protège rien en TLS opportuniste : un expéditeur refusé repasserait en clair.
   - Pas de cache de session sur disque (`smtpd_tls_session_cache_database` vide, tickets TLS par défaut, à vérifier).
   - Les chemins du certificat sont des variables du gabarit ([8.1](008-01-installation-et-socle-sans-envoi.md)) ; le banc prend un certificat autosigné.
2. **Crochet réécrit, même nom.** Le chemin `/usr/local/bin/mailpit-cert-deploy.sh` est gardé : le fichier de renouvellement n'a pas à changer. Le renommage en `amnesic-cert-deploy.sh` attend le retrait de Mailpit ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)). Nouveau contenu, versionné dans `v2/postfix/mailpit-cert-deploy.sh` :
   ```sh
   #!/bin/sh
   # Appelé par Certbot après chaque obtention / renouvellement du certificat.
   # Sert Postfix, et Mailpit tant qu'il est installé (retour arrière, 9.2).
   set -e
   Q=/etc/containers/systemd/mailpit.container
   if [ -f "$Q" ]; then
     DST=/etc/mailpit/certs
     install -d -m 700 "$DST"
     install -m 600 "$RENEWED_LINEAGE/fullchain.pem" "$DST/fullchain.pem"
     install -m 600 "$RENEWED_LINEAGE/privkey.pem"   "$DST/privkey.pem"
     # Mailpit ne présente le certificat que s'il tient le port 25
     if grep -q '^PublishPort=25:1025' "$Q"; then
       systemctl restart mailpit
     fi
   fi
   # Postfix relit le certificat à chaque reload
   if /usr/sbin/postfix status >/dev/null 2>&1; then
     /usr/sbin/postfix reload
   fi
   ```
   Comportement selon la période :
   - avant la bascule de [9.3](009-03-bascule-de-production.md) : comme en V1, plus le rechargement de Postfix ;
   - après la bascule, Mailpit sur `127.0.0.1:1025` seulement : copie et rechargement, sans redémarrer Mailpit, donc sans coupure ;
   - après un retour arrière ([9.2](009-02-procedure-de-retour-arriere.md)) : la ligne `PublishPort=25:1025` est revenue, et Mailpit est redémarré avec le dernier certificat ;
   - après le retrait de Mailpit ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) : rechargement de Postfix seulement.
3. **Installation** : `install -m 755` du crochet. `grep hook /etc/letsencrypt/renewal/mail.mondomaine.fr.conf` doit toujours citer `/usr/local/bin/mailpit-cert-deploy.sh` (nom de la clé à vérifier). Puis relance à la main, avec la commande du dépannage V1, à l'heure creuse (R10 de [1.7](001-07-strategie-de-bascule-et-communication.md)) : avant la bascule, elle redémarre Mailpit, donc coupe le port 25 quelques secondes. Le crochet reste sauvegardé par le fragment `reception-v1.conf` de [2.5](002-05-sauvegardes-hors-de-la-maison.md) ; 8.4 ne l'ajoute à aucun autre fragment, car un chemin cité par deux fragments est une erreur. C'est [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) qui fait entrer `amnesic-cert-deploy.sh` dans le fragment de Postfix de [8.1](008-01-installation-et-socle-sans-envoi.md).
4. **TLS de Mailpit gardé prêt.** Les lignes `MP_SMTP_TLS_*` et le volume `/etc/mailpit/certs` restent jusqu'au retrait de Mailpit ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)). Le retour arrière en a besoin : Mailpit y reprend le port 25 avec STARTTLS.
5. **Autres certificats.** Le certificat de l'API (`api.mondomaine.fr` et `api-preprod.mondomaine.fr`) a son propre lignage et son propre crochet, `amnesic-api-cert-deploy.sh` ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Celui-ci n'y touche pas.
6. **Documentation.** Ajouter une section « TLS » à `v2/postfix/README.md` : réglages, crochet, vérifications, lignes de journal. La Partie 4 est corrigée au minimum en [9.6](009-06-documentation-de-la-reception.md) (étape 2 : crochet de 8.4 ; étape 4 : encadré « V1 » ; crochet `amnesic-cert-deploy.sh` après 9.5), puis réécrite en Partie 3 du tutoriel V2 en [10.1](010-01-tutoriel-d-installation-v2.md), à partir de cette section du README.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| STARTTLS proposé, jamais exigé (SMTP-03) | `smtpd_tls_security_level = may` | — |
| Certificat `CN=mail.mondomaine.fr` Let's Encrypt, DNS-01 par l'API OVH (TLS-01, TLS-04) | Même certificat, même jeton | — |
| Renouvellement par `certbot-renew.timer` (TLS-02) | Inchangé | — |
| Le crochet copie et redémarre Mailpit (TLS-03) | Copie pour Mailpit tant qu'il est installé ; le redémarre seulement s'il tient le port 25 ; recharge Postfix | Adapté |
| `Received … with SMTP`, muet sur le chiffrement (SMTP-04) | `with ESMTPS`, protocole et chiffrement dans le `Received` (format à vérifier) | Amélioration, couverte par l'écart `Received` (EC-12) de [8.3](008-03-transport-lmtp-et-file.md) |
| Savoir si un expéditeur chiffre : `tcpdump` ou checktls.com (TLS-05) | Ligne `Anonymous TLS connection established from …` dans le journal | Plus simple |

## Tests

Sur la machine, port 2525 :
- `openssl s_client -starttls smtp -connect 127.0.0.1:2525 -servername mail.mondomaine.fr </dev/null` doit montrer `CN = mail.mondomaine.fr`, l'émetteur Let's Encrypt et `Verify return code: 0 (ok)`.
- `swaks --server 127.0.0.1 --port 2525 --tls --to essai@test.mondomaine.fr --quit-after RCPT` : la session est chiffrée. Le même envoi sans `--tls` est accepté.
- Le journal contient `Anonymous TLS connection established from localhost[127.0.0.1]: TLSv1.…` (forme à vérifier).
- **Crochet à la main** : le journal montre le rechargement de Postfix ; les fichiers de `/etc/mailpit/certs` ont une nouvelle date ; Mailpit a redémarré (`systemctl show mailpit -p ActiveEnterTimestamp`).
- `certbot renew --dry-run` réussit. Certbot ne lance pas les crochets de déploiement en simulation, sauf avec `--run-deploy-hooks` si la version installée le propose (à vérifier).

Sur le banc (Quadlet factice, `systemctl` remplacé par un témoin qui note ses appels) :
- les trois périodes du point 2 : Mailpit sur le port 25 → copie et redémarrage ; Mailpit sur `127.0.0.1:1025` seulement → copie sans redémarrage ; Quadlet absent → ni copie ni redémarrage. Postfix est rechargé dans les trois cas ;
- une fois [8.3](008-03-transport-lmtp-et-file.md) faite, un envoi `--tls` : le brut gardé par le relais du banc porte le `Received` de Postfix `with ESMTPS` ;
- lignage pointant sur une clé illisible → relevé du comportement de `smtpd`, qui passe peut-être en clair avec un avertissement (à vérifier).

Le renouvellement réellement forcé et les vérifications depuis Internet (`openssl s_client` depuis une autre machine sur le port d'essai) sont faits en [9.1](009-01-recette-de-bout-en-bout.md) ; checktls.com, qui vise le port 25, après la bascule de [9.3](009-03-bascule-de-production.md).

## Critères d'acceptation

- [ ] Réglages TLS et crochet versionnés ; crochet installé ; fichier de renouvellement inchangé.
- [ ] `openssl s_client` vert sur le port 2525 ; `Received` et journal montrent le chiffrement.
- [ ] Crochet relancé à la main : Postfix rechargé, copie pour Mailpit à jour, Mailpit redémarré (avant la bascule).
- [ ] Les deux autres périodes vérifiées sur le banc : aucun redémarrage de Mailpit, Postfix toujours rechargé.
- [ ] Section « TLS » de `v2/postfix/README.md` écrite.

## Points d'attention

- Un `postfix reload` ne coupe aucune session : une session ouverte garde l'ancien certificat jusqu'à sa fin. Chaque connexion a son propre processus `smtpd` (`max_use=1`, [8.1](008-01-installation-et-socle-sans-envoi.md)) : le contrôle après un renouvellement se fait sur une connexion neuve.
- Si Postfix ne peut pas lire la clé, il risque de continuer sans TLS au lieu de refuser (à vérifier). La seule trace est un avertissement dans le journal : [8.8](008-08-supervision-de-la-file.md) peut le chercher.
- `set -e` : si la copie pour Mailpit échoue, Postfix n'est pas rechargé et Certbot journalise l'échec du crochet. Le certificat renouvelé n'est alors déployé nulle part avant la relance à la main, et Certbot ne relance le crochet qu'au renouvellement suivant, environ deux mois plus tard (à vérifier). Il faut donc surveiller la date d'expiration présentée sur le port d'essai, puis sur le port 25 (`openssl s_client … | openssl x509 -noout -enddate`, [Partie 5](../../../docs/mailpit/05-maintenance.md), « Certificat TLS »).
- Le jeton OVH donne la main sur la zone DNS (TLS-04) : il ne change pas, et n'est jamais copié dans `v2/postfix/`.
