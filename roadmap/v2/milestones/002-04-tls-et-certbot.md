# Étape 2.4 — TLS et Certbot

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.1 — Installation et socle sans envoi](002-01-installation-et-socle-sans-envoi.md) · **Taille** : S

## Objectif

Postfix propose STARTTLS sans l'exiger, avec le certificat Let's Encrypt de `mail.mondomaine.fr` déjà obtenu par Certbot. Il écrit dans l'en-tête `Received` et dans son journal si la session était chiffrée. Le hook de déploiement de Certbot sert les deux démons jusqu'au jalon 8 :
- il recharge Postfix ;
- il copie toujours le certificat pour Mailpit, et ne redémarre Mailpit que si celui-ci tient encore le port 25.

Ainsi, un retour arrière ([2.11](002-11-procedure-de-retour-arriere.md)) retrouve un Mailpit au certificat valide.

## Existant V1

[Partie 4](../../../docs/mailpit/04-tls.md) (TLS-01 à TLS-05, SMTP-03, SMTP-04) :
- **Certbot** :
  - installé par pip avec le plugin `dns-ovh` ;
  - validation DNS-01, aucun port 80 ni 443 ouvert ;
  - identifiants dans `/root/.secrets/ovh.ini` (600) ;
  - renouvellement par le minuteur maison `certbot-renew.timer`.
- **Certificat** : obtenu par `certbot certonly --dns-ovh … -d mail.mondomaine.fr … --deploy-hook /usr/local/bin/mailpit-cert-deploy.sh` ([étape 3](../../../docs/mailpit/04-tls.md#étape-3--obtenir-le-certificat-validation-dns-via-lapi-ovh)). Les options sont gardées dans `/etc/letsencrypt/renewal/mail.mondomaine.fr.conf`.
- **Hook** (étape 2) : `set -e` ; `install -d -m 700 /etc/mailpit/certs` ; copie en 600 de `fullchain.pem` et `privkey.pem` depuis `$RENEWED_LINEAGE` ; `systemctl restart mailpit`. La relance à la main est documentée dans le dépannage : `sudo RENEWED_LINEAGE=/etc/letsencrypt/live/mail.mondomaine.fr /usr/local/bin/mailpit-cert-deploy.sh`.
- **Mailpit** (étape 4) : `MP_SMTP_TLS_CERT=/certs/fullchain.pem`, `MP_SMTP_TLS_KEY=/certs/privkey.pem`, `Volume=/etc/mailpit/certs:/certs:ro`. Il n'y a **pas** de `MP_SMTP_REQUIRE_STARTTLS` : certains expéditeurs ne savent pas faire de TLS.
- **Vérifications** (étape 5) :
  - `openssl s_client -starttls smtp -connect 127.0.0.1:25 -servername mail.mondomaine.fr` doit montrer `CN = mail.mondomaine.fr`, l'émetteur Let's Encrypt et `Verify return code: 0 (ok)` ;
  - puis `swaks --tls`, `certbot renew --dry-run` et checktls.com ;
  - le `Received` de Mailpit dit seulement `with SMTP` : savoir si un expéditeur chiffre demande `tcpdump`.
- **Maintenance** : [Partie 5, « Certbot »](../../../docs/mailpit/05-maintenance.md#certbot) et « Certificat TLS ». Let's Encrypt n'envoie plus d'avertissement avant l'expiration. On compare donc la date de `certbot certificates` à celle du certificat réellement présenté sur le port 25, et on relance le hook à la main si elles diffèrent.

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
   - `smtpd` lit la clé en root avant d'entrer dans le chroot (à vérifier). On pointe donc directement sur `live/` : Postfix ne garde aucune copie à tenir à jour. Repli si la lecture échoue : le hook copie aussi vers `/etc/postfix/tls/` (700), et `smtpd_tls_chain_files` y pointe.
   - Protocoles et chiffrements restent aux défauts de Postfix. Durcir ne protège rien en TLS opportuniste : un expéditeur refusé repasserait en clair.
   - Pas de cache de session sur disque (`smtpd_tls_session_cache_database` vide, tickets TLS par défaut, à vérifier).
2. **Hook réécrit, même nom.** Le chemin `/usr/local/bin/mailpit-cert-deploy.sh` est gardé : le fichier de renouvellement n'a pas à changer. Le renommage attend le retrait de Mailpit ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)). Nouveau contenu, versionné dans `v2/postfix/mailpit-cert-deploy.sh` :
   ```sh
   #!/bin/sh
   # Appelé par Certbot après chaque obtention / renouvellement du certificat.
   # Sert Mailpit et Postfix jusqu'au retrait de Mailpit (jalon 8).
   set -e
   DST=/etc/mailpit/certs
   install -d -m 700 "$DST"
   install -m 600 "$RENEWED_LINEAGE/fullchain.pem" "$DST/fullchain.pem"
   install -m 600 "$RENEWED_LINEAGE/privkey.pem"   "$DST/privkey.pem"
   # Mailpit ne présente le certificat que s'il tient encore le port 25
   if grep -q '^PublishPort=25:1025' /etc/containers/systemd/mailpit.container; then
     systemctl restart mailpit
   fi
   # Postfix relit le certificat à chaque reload
   if /usr/sbin/postfix status >/dev/null 2>&1; then
     /usr/sbin/postfix reload
   fi
   ```
   Comportement selon la période :
   - avant [2.12](002-12-bascule-documentation-et-observation.md) : comme en V1, plus le rechargement de Postfix ;
   - après la bascule : copie et rechargement, sans redémarrer Mailpit, donc sans coupure ;
   - après un retour arrière : la ligne `PublishPort=25:1025` est revenue, et Mailpit est redémarré avec le dernier certificat. Le kit de [2.11](002-11-procedure-de-retour-arriere.md) remet aussi le hook V1, ce qui revient au même.
3. **Installation** : `install -m 755` du hook. `grep hook /etc/letsencrypt/renewal/mail.mondomaine.fr.conf` doit toujours citer `/usr/local/bin/mailpit-cert-deploy.sh` (nom de la clé à vérifier). Puis relance à la main, avec la commande du dépannage V1.
4. **TLS de Mailpit gardé prêt.** Les lignes `MP_SMTP_TLS_*` et le volume `/etc/mailpit/certs` restent jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md). Après la bascule, Mailpit propose encore STARTTLS sur `127.0.0.1:1025`, mais le service `mailpit` de Postfix ne s'en sert pas ([2.3](002-03-transport-vers-mailpit-et-file.md)).
5. **Autres certificats.** Si l'API est hébergée sur le même serveur ([D4](001-01-decisions-architecture.md)), son certificat (`api.mondomaine.fr`, [3.9](003-09-release-proxy-tls-et-preproduction.md)) a son propre lignage et son propre hook. Celui-ci n'y touche pas.
6. **Documentation.** Ajouter une section « TLS » à `v2/postfix/README.md` : réglages, hook, vérifications, lignes de journal. La Partie 4 est réécrite en [2.12](002-12-bascule-documentation-et-observation.md).

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| STARTTLS proposé, jamais exigé (SMTP-03) | `smtpd_tls_security_level = may` | — |
| Certificat `CN=mail.mondomaine.fr` Let's Encrypt, DNS-01 par l'API OVH (TLS-01, TLS-04) | Même certificat, même jeton | — |
| Renouvellement par `certbot-renew.timer` (TLS-02) | Inchangé | — |
| Le hook copie et redémarre Mailpit (TLS-03) | Copie toujours ; redémarre Mailpit seulement sur le port 25 ; recharge Postfix | Adapté |
| `Received … with SMTP`, muet sur le chiffrement (SMTP-04) | `with ESMTPS`, protocole et chiffrement dans le `Received` (format à vérifier) | Amélioration, couverte par l'écart `Received` de [2.3](002-03-transport-vers-mailpit-et-file.md) |
| Savoir si un expéditeur chiffre : `tcpdump` ou checktls.com (TLS-05) | Ligne `Anonymous TLS connection established from …` dans le journal | Plus simple |

## Tests

Sur le serveur, port 2525 :
- `openssl s_client -starttls smtp -connect 127.0.0.1:2525 -servername mail.mondomaine.fr </dev/null` doit montrer `CN = mail.mondomaine.fr`, l'émetteur Let's Encrypt et `Verify return code: 0 (ok)`.
- `swaks --server 127.0.0.1 --port 2525 --tls --to essai@test.mondomaine.fr` : la session est chiffrée (`--quit-after RCPT` si [2.3](002-03-transport-vers-mailpit-et-file.md) n'est pas faite). Une fois 2.3 faite, le brut dans Mailpit porte le `Received` de Postfix `with ESMTPS`.
- Le même envoi sans `--tls` est accepté.
- Le journal contient `Anonymous TLS connection established from localhost[127.0.0.1]: TLSv1.…` (forme à vérifier).
- **Hook à la main** : le journal montre le rechargement de Postfix ; les fichiers de `/etc/mailpit/certs` ont une nouvelle date ; Mailpit a redémarré (`systemctl show mailpit -p ActiveEnterTimestamp`).
- **Sur le banc** : Quadlet sans `PublishPort=25:1025` → Mailpit n'est pas redémarré. Lignage pointant sur une clé illisible → relevé du comportement de `smtpd`, qui passe peut-être en clair avec un avertissement (à vérifier).
- `certbot renew --dry-run` réussit. Certbot ne lance pas les deploy hooks en simulation, sauf avec `--run-deploy-hooks` si la version installée le propose (à vérifier).

Le renouvellement réellement forcé et les vérifications depuis Internet (checktls.com, `openssl s_client` depuis une autre machine) sont faits en [2.10](002-10-recette-sur-port-d-essai.md).

## Critères d'acceptation

- [ ] Réglages TLS et hook versionnés ; hook installé ; fichier de renouvellement inchangé.
- [ ] `openssl s_client` vert sur le port 2525 ; `Received` et journal montrent le chiffrement.
- [ ] Hook relancé à la main : Postfix rechargé, copie pour Mailpit à jour, Mailpit redémarré (avant la bascule).
- [ ] Cas « après bascule » vérifié sur le banc : aucun redémarrage de Mailpit.
- [ ] Section « TLS » de `v2/postfix/README.md` écrite.

## Points d'attention

- Un `postfix reload` ne coupe aucune session : chaque processus `smtpd` déjà lancé garde l'ancien certificat jusqu'à sa fin (`max_idle`, 100 s par défaut). Le contrôle après un renouvellement se fait donc après ce délai.
- Si Postfix ne peut pas lire la clé, il risque de continuer sans TLS au lieu de refuser (à vérifier). La seule trace est un avertissement dans le journal : [2.8](002-08-supervision-de-la-file.md) peut le chercher.
- `set -e` : si la copie pour Mailpit échoue, Postfix n'est pas rechargé et Certbot journalise l'échec du hook. Le certificat renouvelé n'est alors déployé nulle part avant la relance à la main, et Certbot ne relance le hook qu'au renouvellement suivant, environ deux mois plus tard (à vérifier). Il faut donc surveiller la date d'expiration présentée sur le port 25 (`openssl s_client … | openssl x509 -noout -enddate`, [Partie 5](../../../docs/mailpit/05-maintenance.md), « Certificat TLS »).
- Le jeton OVH donne la main sur la zone DNS (TLS-04) : il ne change pas, et n'est jamais copié dans `v2/postfix/`.
