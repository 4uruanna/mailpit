# Étape 9.1 — Tutoriel d'installation V2

> **Jalon** : [Jalon 9 — Documentation, retrait de la V1 et clôture](009-documentation-retrait-v1-et-cloture.md) · **Dépend de** : [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) (plus de Mailpit en production), [8.7](008-07-documentation-du-relais-et-textes.md) (Parties 7 et 8 réécrites), [6.6](006-06-documentation-de-l-api-phoenix.md) (README de l'API) ; contenu repris de [2.1](002-01-installation-et-socle-sans-envoi.md) à [2.5](002-05-limites-et-protections.md), [2.12](002-12-bascule-documentation-et-observation.md), [3.8](003-08-serveur-postgresql-et-sauvegardes.md), [3.9](003-09-release-proxy-tls-et-preproduction.md), [7.1](007-01-application-configuration-et-deploiement.md), [8.1](008-01-transport-lmtp-et-file.md) et [8.6](008-06-domaines-synchronises.md) · **Taille** : L

## Objectif

`docs/installation.md` et ses Parties remplacent [`docs/mailpit.md`](../../../docs/mailpit.md) et `docs/mailpit/`. Elles décrivent l'installation et l'exploitation de toute la chaîne V2 sur un Debian 13 neuf : serveur et accès SSH (box comprise), DNS, Postfix, TLS, PostgreSQL et API, relais, recette, maintenance et sauvegardes. Le tutoriel guide et renvoie aux README de référence pour le détail, sans le recopier. La preuve : une personne qui n'a pas écrit le tutoriel installe la chaîne sur un VPS jetable en le suivant seul, et la recette passe.

## Existant V1

- **Sommaire** [`docs/mailpit.md`](../../../docs/mailpit.md) : schéma « port 25 → Podman → Mailpit », 8 Parties, ordre de lecture, table « Remplacez partout » (`mondomaine.fr`, `test.mondomaine.fr`, `mail.mondomaine.fr`, `IP_DU_SERVEUR`, `admin:MotDePasseSolide` pour `MP_UI_AUTH`, `vous@exemple.fr`), prérequis Debian 13 (Podman 5.4 et Quadlet), sous-domaine conseillé.
- **Parties V1, et ce qu'elles deviennent** :

  | Partie V1 | État avant ce jalon | Sort |
  |---|---|---|
  | [1 — Mailpit avec Podman](../../../docs/mailpit/01-podman.md) (275 lignes) | bandeau « V1 seulement » ([8.7](008-07-documentation-du-relais-et-textes.md)) | Mailpit obsolète ; « Serveur à la maison » (HOME-01) et pare-feu repris en Partie 1 |
  | [2 — Zone DNS OVH](../../../docs/mailpit/02-ovh-dns-zone.md) | corrigée en [2.12](002-12-bascule-documentation-et-observation.md) | reprise (DNS-01, DNS-02), plus l'enregistrement `api` |
  | [3 — Test de bout en bout](../../../docs/mailpit/03-test.md) | corrigée en 2.12 | fondue dans la Partie 3 (Postfix) |
  | [4 — TLS avec Certbot](../../../docs/mailpit/04-tls.md) | hook de [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) | reprise (TLS-01 à TLS-05), certificat de l'API en plus |
  | [5 — Maintenance](../../../docs/mailpit/05-maintenance.md) | bandeaux de 8.7 | réécrite en Partie 8 (MAINT-01 à MAINT-04) |
  | [6 — Webhook](../../../docs/mailpit/06-webhook.md) (176 lignes) | bandeau « la V2 n'utilise plus de webhook » | **obsolète** (point 7) |
  | [7 — Relais](../../../docs/mailpit/07-relay.md) | réécrite pour la V2 en 8.7 | déplacée telle quelle, devient Partie 6 |
  | [8 — Recette](../../../docs/mailpit/08-tests-relay-api.md) | réécrite pour la V2 en 8.7 | déplacée telle quelle, devient Partie 7 |

- **Annexes Debian 12** (Parties 1, 4, 6 et 7) : Podman 4.3 sans Quadlet (DEB-01). La V2 ne vise que Debian 13 ([1.1](001-01-decisions-architecture.md)).
- **Pièges consignés en V1** (T-3, HOME-01, DNS-01) : CNAME `mail → ssl0.ovh.net.` à supprimer, pas d'AAAA, *hairpin NAT* absent, port 25 sortant bloqué par beaucoup de box, `${TO:?…}` contre un `swaks` qui attend sans fin, `>/dev/null` qui masque un `550`, et règle d'or : « un test local qui passe ne prouve rien ».
- **Jamais documenté en V1** : l'accès SSH au serveur derrière la box (inventaire 06, UI-01), dont dépendaient pourtant le tunnel vers l'interface Mailpit et toute la recette.
- **Incohérences V1 relevées** (inventaire 06) : session de « 2 heures » dans la Partie 8 contre 12 h dans le code ; contrôle `ufw status | grep 1025` périmé ; `tar` de sauvegarde incomplet ; `MP_LABEL` présenté comme libellé de l'API ; minimum « PHP 8.4 » non testé.
- **Liens entrants** vers `docs/mailpit/` : [`api/README.md`](../../../api/README.md) (l.32, 308, 316, 352, 509, 760, 761, 1050), [`relay/README.md`](../../../relay/README.md) (l.30), les Parties entre elles, et les README de `v2/` écrits en [6.6](006-06-documentation-de-l-api-phoenix.md) et 8.7.

## Travail à réaliser

1. **Étiquettes citées** : `v1-final` est posée en [9.4](009-04-retrait-du-code-v1.md) sur le commit de `v2-jalon-8`, dernier état qui contient le code PHP et `docs/mailpit/`. Les renvois de cette étape la citent déjà ; d'ici 9.4, le même arbre se lit à `v2-jalon-8`.
   - ⚠️ À ce commit, les Parties 7 et 8 sont déjà celles de la V2 ([8.7](008-07-documentation-du-relais-et-textes.md)) et les Parties 1 à 5 portent les corrections de [2.12](002-12-bascule-documentation-et-observation.md). Le tutoriel complet de la chaîne Mailpit + relais PHP se lit à `v2-jalon-6` ([1.7](001-07-strategie-de-bascule-et-communication.md)). Le renvoi du point 12 cite les deux étiquettes.
2. **Arborescence** (noms proposés, fixés dans la PR) :

   ```
   docs/installation.md                 sommaire, schéma, « Avant de commencer », ce qui a changé depuis la V1
   docs/installation/01-serveur.md      Partie 1 — Préparer le serveur et y accéder
   docs/installation/02-dns.md          Partie 2 — Zone DNS chez OVH
   docs/installation/03-postfix.md      Partie 3 — Recevoir les mails avec Postfix
   docs/installation/04-tls.md          Partie 4 — TLS avec Certbot
   docs/installation/05-api.md          Partie 5 — PostgreSQL et API
   docs/installation/06-relais.md       Partie 6 — Relais (git mv de docs/mailpit/07-relay.md)
   docs/installation/07-recette.md      Partie 7 — Recette (git mv de docs/mailpit/08-tests-relay-api.md)
   docs/installation/08-maintenance.md  Partie 8 — Exploitation, maintenance et sauvegardes
   ```

   Les Parties 6 et 7 sont déplacées par `git mv`, pour garder leur historique. Seuls changent leur numéro, leur titre et les liens. Les ancres d'étape que [8.7](008-07-documentation-du-relais-et-textes.md) a gardées restent telles quelles ; le vérificateur de liens le confirme.
3. **Sommaire `docs/installation.md`** :
   - **schéma** : `Internet ─25─► Postfix ─LMTP─► relais (spool) ─HTTPS /v1─► API Phoenix (PostgreSQL) ◄─ Dashboard, SDK` ;
   - **cas d'hébergement** de [D4](001-01-decisions-architecture.md) : le cas retenu est décrit en entier, l'autre en encadré ;
   - **table « Remplacez partout »** : valeurs d'exemple V1, plus `api.mondomaine.fr` et `preprod.test.mondomaine.fr`. `admin:MotDePasseSolide` disparaît : il n'y a plus d'interface Mailpit ;
   - **prérequis** : Debian 13 seulement, accès root, IPv4 fixe, zone DNS chez OVH, port 25 entrant ouvert chez l'hébergeur ou l'opérateur ;
   - **section « Ce qui a changé depuis la V1 »** : seul endroit du sommaire qui nomme Mailpit, avec lien vers `v1-final`.
4. **Partie 1 — Préparer le serveur et y accéder** :
   - paquets (`podman`, `swaks`, `bind9-dnsutils`, `ufw`, `unattended-upgrades`), fuseau UTC, `HandleLidSwitch=ignore` pour une machine à la maison ;
   - **accès SSH**, absent de la V1 :
     - authentification par clé seulement (`PasswordAuthentication no`, `PermitRootLogin no`), `ufw limit 22/tcp` ;
     - VPS : console de secours de l'hébergeur, notée avant de fermer les mots de passe ;
     - **derrière la box**, trois options présentées, le choix étant écrit dans la PR :
       - (a) VPN WireGuard sur la box, si elle le permet (à vérifier selon le modèle), ou sur le serveur, avec une redirection UDP (51820 par défaut) ; option recommandée ;
       - (b) redirection d'un port externe vers le 22, clés seulement, `ufw limit` ;
       - (c) administration depuis le réseau local seulement.
     - Un test depuis l'extérieur (partage de connexion d'un téléphone) est obligatoire ;
   - **ufw** : `default deny incoming`, puis selon le cas de [D4](001-01-decisions-architecture.md) (noms de [3.9](003-09-release-proxy-tls-et-preproduction.md)) :
     - cas A, VPS unique : `allow 25/tcp`, `allow 80/tcp` et `allow 443/tcp`. Le port 80 est transmis à Phoenix, qui répond `301` ou `403` : c'est la décision écrite de 3.9 ;
     - cas B, mails à la maison : `allow 25/tcp` sur le serveur de la maison ; 80 et 443 sur le VPS de l'API seulement.

     Règle écrite : ne jamais ouvrir 4000, 5432, 4369 ni les ports de distribution Erlang. Plus aucune règle routée pour le SMTP (NET-01) : celles des réseaux Podman du relais et de l'API sont renvoyées aux Parties 5 et 6 ;
   - **box**, cas B seulement (HOME-01, repris) :
     - bail statique, redirection du **25 seulement** (plus le port SSH ou VPN de l'option retenue). L'API n'est pas derrière la box : D4 écarte ce cas ;
     - IPv4 publique fixe : elle est inscrite dans `API_RELAY_ALLOWED_IPS` de l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md)). Si elle change : enregistrement A `mail` **et** `API_RELAY_ALLOWED_IPS` à mettre à jour ;
     - opérateur qui laisse passer le 25 entrant ; option « protection SMTP » (SMTP ALG) désactivée, car elle masque STARTTLS ;
     - pas de *hairpin NAT* : les tests se font depuis l'extérieur. Le 25 sortant souvent bloqué par la box ne gêne plus rien : le serveur n'émet aucun mail ([D8](001-01-decisions-architecture.md)).
5. **Partie 2 — Zone DNS** : reprise de la Partie 2 V1 (A `mail`, MX `test`, MX joker `*.test`, domaines externes, piège du CNAME `ssl0.ovh.net.`, pas d'AAAA), plus :
   - enregistrement A `api` selon D4 ;
   - TTL de 300 s conseillé avant tout changement ;
   - renvoi à [8.6](008-06-domaines-synchronises.md) : un domaine d'organisation ajouté dans le Dashboard est accepté sans geste manuel, il ne lui faut que son MX.
6. **Partie 3 — Recevoir les mails avec Postfix** :
   - installation sans configuration interactive (debconf « No configuration », [2.1](002-01-installation-et-socle-sans-envoi.md)), puis copie des gabarits de `v2/postfix/` (`main.cf`, `master.cf`, tables), `postmap`, `postfix check`, `systemctl enable --now postfix` ;
   - chaque réglage sensible est expliqué en une ligne : socle « rien ne sort » ([D8](001-01-decisions-architecture.md)), domaines acceptés ([D20](001-01-decisions-architecture.md)), 50 Mo ([D29](001-01-decisions-architecture.md)), aucun filtrage anti-spam ([D30](001-01-decisions-architecture.md)) ;
   - tests : `swaks` accepté puis refusé (code de [2.2](002-02-domaines-acceptes.md)), relais ouvert refusé depuis l'extérieur et depuis `127.0.0.1`, mail de plus de 50 Mo refusé en `552 5.3.4` (EC-16), vrai mail depuis Internet. Les commandes gardent la garde `${TO:?…}` ;
   - encadré : tant que le relais n'est pas installé (Partie 6), le mail accepté reste dans la file différée. `postqueue -p` le montre avec la raison du report (socket du relais absente), et le journal porte `status=deferred`. Il n'y a aucun rebond ([D8](001-01-decisions-architecture.md)). C'est attendu, et c'est la démonstration de « rien ne se perd » ;
   - dépannage repris de la Partie 3 V1, réécrit pour Postfix : box, MX, refus `RCPT`, `552 5.3.4`. Il cite les lignes du journal Postfix sur lesquelles s'appuient la recette et le dépannage (C-LOG) : `NOQUEUE: reject: RCPT from … Relay access denied`, `message size … exceeds size limit`, `status=deferred`, `Anonymous TLS connection established` (textes exacts relevés sur Debian 13, à vérifier).
7. **Partie 6 V1 (webhook) déclarée obsolète**, dans « Ce qui a changé depuis la V1 », avec sa raison :
   - en V1, le webhook de Mailpit servait surtout de signal pour réveiller le relais (WH-03), et facultativement à prévenir une application tierce (WH-01 : une seule URL, 5 s, aucun nouvel essai, aucune signature) ;
   - en V2, Postfix pousse chaque mail au relais en LMTP : plus besoin de signal, et Mailpit, qui émettait le webhook, n'existe plus ;
   - pour réagir à l'arrivée d'un mail : `GET /v1/messages?wait=60` ou `waitForMessage()` du SDK ;
   - des webhooks sortants signés sont une piste V2.x ([9.5](009-05-bilan-et-suites.md)).
8. **Partie 4 — TLS** : reprise de la Partie 4 V1 (Certbot en venv avec `dns-ovh`, jeton OVH « Unlimited », minuteur `certbot-renew`, vérifications `openssl s_client`, `certbot renew --dry-run`, checktls), avec :
   - le hook `amnesic-cert-deploy.sh` de 8.5 (`postfix reload`, aucune coupure) ;
   - le certificat `api.mondomaine.fr`, sur un lignage séparé, et son propre hook `amnesic-api-cert-deploy.sh` (`nginx -t && systemctl reload nginx`, [3.9](003-09-release-proxy-tls-et-preproduction.md)) ;
   - le rappel : Let's Encrypt n'envoie plus d'avis d'expiration, d'où le contrôle de la Partie 8.
9. **Partie 5 — PostgreSQL et API** : parcours court, en renvoyant au README de l'API pour chaque détail. Étapes : PostgreSQL (`init.sql`, `C.UTF-8`, UTC), secrets Podman, Quadlet `amnesic-api`, nginx, migration, premier super administrateur (`amnesic-api create-admin`), première connexion, minuteur de sauvegarde, jeton de relais créé pour la Partie 6. Test : `curl` `301` et `403` en clair, HSTS, `401`, page Statut.
   - Encadré : `create-admin` ne vaut que pour une **installation neuve** (ce tutoriel, une préproduction). La production de [6.5](006-05-bascule-de-production.md) a repris les comptes de la V1 par `import-v1` et n'a créé aucun compte.
10. **Partie 8 — Exploitation, maintenance et sauvegardes** :
    - **calendrier** (MAINT-01 adapté), en tableau « Quand / Quoi / Commande » :
      - automatique : `unattended-upgrades` (Postfix, PostgreSQL, nginx, Podman), renouvellement Certbot, sauvegarde quotidienne, `amnesic-queue-check` ([2.8](002-08-supervision-de-la-file.md)) ;
      - chaque semaine : page Statut, `amnesic-relay status` (mails en attente et `failed/`), avertissements de journald ;
      - chaque mois : `apt full-upgrade`, redémarrage si le noyau change, reconstruction des images sur des bases mises à jour (empreintes épinglées en [1.6](001-06-socle-elixir-et-ci.md), à suivre aussi aux avis de sécurité Debian et OTP), `postconf -n` comparé au gabarit, dates du certificat présenté ;
      - tous les 3 mois : mise à jour pip de Certbot puis `renew --dry-run`, essai de restauration, contrôle du jeton OVH ;
      - à chaque version majeure de Debian : venv de Certbot recréé, montée de PostgreSQL, contrôle ICU et `REINDEX` ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) ;
    - **vérifications** (MAINT-03 adapté) : `systemctl --failed`, `ss -ltnp` (ports publics : ceux du cas D4 retenu, 22 compris, rien d'autre), `postqueue -p` et `qshape deferred` en cas d'accumulation, `amnesic-relay status`, `podman healthcheck run`, journal, place disque (spool, PostgreSQL, `queue_minfree`) ;
    - **sauvegardes** ([D26](001-01-decisions-architecture.md), MAINT-04 corrigé), sans recopier les listes des README. Deux sauvegardes distinctes qui ne se recouvrent pas, même sur un seul VPS. Chacune fait deux archives copiées hors du serveur, configuration et secrets ; les secrets sont chiffrés à part (`age` ou `gpg`) :
      - **API** ([3.8](003-08-serveur-postgresql-et-sauvegardes.md)) : `amnesic-api-backup`, base de configuration et fichiers de l'API seule (dont `amnesic-api-cert-deploy.sh`), chiffrés eux aussi ; en secrets, ceux de Podman pour l'API (et `ovh.ini` en cas B) ;
      - **serveur de mails** ([2.12](002-12-bascule-documentation-et-observation.md), complétée en [8.1](008-01-transport-lmtp-et-file.md), [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) et [8.6](008-06-domaines-synchronises.md)) : `/etc/postfix` et ses tables, `amnesic-cert-deploy.sh`, configuration et Quadlets du relais, unités et fichiers `amnesic-domains*` ; en secrets, `/etc/letsencrypt`, `/root/.secrets/ovh.ini` et secrets Podman du relais ;
      - mails, pièces, spool du relais et file Postfix ne sont **pas** sauvegardés (décision de 3.8, promesse « amnesic »). Après une perte, le spool se reconstruit, et les mails perdus le restent, archive de 7 jours du relais comprise ;
      - restauration pas à pas de chacune, renvoyant aux README de l'API et de Postfix ;
    - **sans interface Mailpit** (UI-01) : « Où est passé mon mail ? », puis `amnesic-relay show <ID>` (et `--eml` pour exporter le brut) ; mails refusés (`amnesic-relay retry-failed`) ; renvoi d'un mail (`amnesic-relay resend <ID>`). Commandes de [7.8](007-08-refus-archive-et-commandes.md), détaillées dans le README du relais.
11. **Extraits vérifiables** : tout extrait de configuration recopié dans le tutoriel porte un commentaire `<!-- source: v2/postfix/main.cf -->`. Le job de documentation vérifie que chaque ligne de l'extrait existe dans le fichier source. Ailleurs, le tutoriel fait copier le fichier du dépôt (`install -m 644 …`) au lieu de le recopier.
12. **Liens et renvois** :
    - tous les liens entrants sont réécrits (README, Dashboard, Parties) ;
    - toute mention textuelle « Partie N » est relue par `grep -rn "Partie [0-9]"` ;
    - `docs/mailpit/` est supprimé ;
    - `docs/mailpit.md` devient un renvoi de quelques lignes : « Le tutoriel est maintenant `installation.md`. Le dernier état du code V1 est à l'étiquette `v1-final` ; le tutoriel de la chaîne Mailpit + relais PHP, à l'étiquette `v2-jalon-6` » (point 1). Ce renvoi est gardé pour les marque-pages externes, et la décision est écrite dans la PR.
13. **Incohérences V1** listées plus haut : chacune est vérifiée absente ou corrigée (12 h de session, par exemple), dans la description de la PR.
14. **Installation à blanc** (point central des tests) puis lecture à froid ; les manques sont corrigés avant la fusion.

## Comportements à préserver

| Contrat documentaire V1 | V2 | Écart |
|---|---|---|
| Valeurs d'exemple et table « Remplacez partout » | Mêmes valeurs, plus `api.mondomaine.fr` ; `admin:MotDePasseSolide` retiré | Voulu (plus d'interface Mailpit) |
| Ordre « suivre les Parties dans l'ordre », marques 🖥️ 💻, « ne passer à l'étape suivante que si… » | Gardés | — |
| DNS : A `mail`, MX `test`, joker, pas d'AAAA, piège du CNAME (DNS-01, DNS-02) | Identique, plus A `api` | — |
| Certbot en venv, plugin OVH, minuteur, jeton « Unlimited », vérifications TLS (TLS-01 à TLS-05) | Identique ; hook `postfix reload` | — |
| Contraintes de la box (HOME-01) | Gardées pour le cas B : redirection du 25 seulement, plus l'accès SSH ; l'API n'est jamais derrière la box ([D4](001-01-decisions-architecture.md)) | IP de la box aussi dans `API_RELAY_ALLOWED_IPS` |
| Services relancés seuls au démarrage (SYS-03) | Postfix, PostgreSQL, nginx et Quadlets ; vérifié par l'installation à blanc | — |
| Lignes de journal citées par la doc (C-LOG) | Catalogues des README ([6.6](006-06-documentation-de-l-api-phoenix.md), [8.7](008-07-documentation-du-relais-et-textes.md)), plus les lignes Postfix de la Partie 3 | Textes changés, listés |
| Tests « depuis l'extérieur », garde `${TO:?…}` (T-3) | Gardés dans toutes les Parties | — |
| Calendrier de maintenance (MAINT-01) | Adapté aux nouveaux composants | — |
| Webhook (Partie 6, WH-01) | Obsolète, raison écrite | Voulu ; piste V2.x |
| Annexes Debian 12 (DEB-01) | Supprimées | Voulu (Debian 13 seulement) |
| Interface Mailpit par tunnel (UI-01) | Commandes du relais, page Statut, `postqueue -p` | Voulu ([8.5](008-05-retrait-de-mailpit-et-du-relais-php.md)) |

Aucun écart de contrat `/v1` : rien à inscrire au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

- **CI** (job de documentation de [6.6](006-06-documentation-de-l-api-phoenix.md), étendu en [8.7](008-07-documentation-du-relais-et-textes.md)) :
  - liens relatifs et ancres de `docs/` et des README, et aucun lien vers `docs/mailpit/` ;
  - extraits marqués du point 11 comparés à leur source ;
  - `grep -rniw mailpit docs/installation*` : seuls répondent « Ce qui a changé depuis la V1 » et l'annexe « Résultats de la V1 » de la Partie 7. L'import depuis Mailpit ([8.4](008-04-import-depuis-mailpit.md)) n'est plus décrit dans la Partie 6 : sa commande disparaît en [9.4](009-04-retrait-du-code-v1.md) ;
  - aucun jeton (`mpt_[0-9a-f]{48}`), aucune IPv4 hors des plages de bouclage, privées (RFC 1918, dont les réseaux Podman `10.88.x.x` et `10.89.x.x`) et de documentation (RFC 5737 : `192.0.2.x`, `198.51.100.x`, `203.0.113.x`), aucune adresse personnelle ;
  - `bash -n` sur les blocs `bash` extraits (les blocs à valeurs à remplacer sont exclus par une marque, à vérifier sur le premier passage).
- **Installation à blanc**, manuelle et consignée au journal de [1.7](001-07-strategie-de-bascule-et-communication.md) :
  - VPS Debian 13 jetable, cas A de D4, sous-domaine de test dédié et jetons à part ;
  - menée par une personne qui n'a pas écrit le tutoriel ;
  - Parties 1 à 7 suivies telles quelles ; recette de la Partie 7 verte, dont vrai mail depuis Internet, `wait`, relais arrêté puis relancé, redémarrage du serveur ;
  - sauvegarde puis restauration de la Partie 8 jouées une fois ;
  - durée totale notée ; chaque écart corrigé avant la fusion ;
  - à la fin : VPS détruit, enregistrements DNS retirés, jeton OVH révoqué (`DELETE /me/api/credential/{id}`, TLS-04).
- **Cas B (maison)** : relu sur le vrai serveur, si c'est le cas retenu ; accès SSH testé depuis l'extérieur par l'option choisie.

## Critères d'acceptation

- [ ] `docs/installation.md` et les 8 Parties existent ; `docs/mailpit/` est supprimé et `docs/mailpit.md` n'est plus qu'un renvoi (ou supprimé, selon la décision écrite).
- [ ] Le renvoi `docs/mailpit.md` et « Ce qui a changé depuis la V1 » citent `v1-final` et `v2-jalon-6`.
- [ ] Partie 6 V1 déclarée obsolète, avec sa raison et le renvoi à la piste V2.x ; annexes Debian 12 retirées.
- [ ] Accès SSH documenté pour un VPS et derrière la box ; option retenue écrite.
- [ ] Calendrier de maintenance complet, qui cite la mise à jour des images épinglées ; sauvegarde et restauration décrites.
- [ ] Contrôles CI verts : liens, extraits, `mailpit`, secrets et IP.
- [ ] Installation à blanc réussie par une autre personne, recette verte, durée notée, écarts corrigés ; VPS et accès détruits.

## Points d'attention

- **Ne pas recopier les README.** Le tutoriel est un parcours ; les valeurs, options et dépannages détaillés restent dans les README de [9.2](009-02-readme-et-documentation-de-reference.md). Sinon, deux textes divergent dès la première version.
- **Chemins `v2/…`.** Les chemins cités par le tutoriel deviennent `postfix/…`, `api/…` et `relay/…` en [9.4](009-04-retrait-du-code-v1.md), par réécriture mécanique : il n'y a rien à anticiper ici.
- **VPS jetable.** Certains hébergeurs bloquent le port 25 entrant ou sortant sur les nouvelles offres (à vérifier avant de commander). Le sous-domaine de l'essai doit avoir son propre MX et ne jamais recevoir de vrais mails de test.
- **Let's Encrypt.** Les limites de fréquence s'appliquent par domaine enregistré (à vérifier). Utiliser `--dry-run` tant que l'étape n'est pas mûre.
- **Webhook tiers.** Si quelqu'un utilisait encore la Partie 6 V1 pour prévenir un service tiers, cela s'est arrêté en 8.5. Le journal de 8.5 doit dire si `MP_WEBHOOK_URL` visait autre chose que le relais. Sinon, la question est posée dans le message de fin de V2 ([9.3](009-03-sdk-et-utilisateurs.md)).
- **Renumérotation.** Les Parties 7 et 8 de 8.7 deviennent 6 et 7. Les textes qui disent « Partie 7 » ailleurs (README, documentation intégrée) sont corrigés dans la même PR.
