# Étape 2.10 — Recette sur port d'essai

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.1](002-01-installation-et-socle-sans-envoi.md) à [2.9](002-09-ci-de-la-configuration-postfix.md), [2.11](002-11-procedure-de-retour-arriere.md) (répétition, point 7), [1.7](001-07-strategie-de-bascule-et-communication.md) · **Taille** : L

## Objectif

Avant la bascule, on recette la chaîne complète sur le serveur de production : Postfix (port d'essai) → Mailpit → relais PHP → API. Mailpit garde pendant ce temps le port 25. La recette reprend les Parties 3 et 8, adaptées, et ajoute les tests de sécurité du plan. Chaque résultat est consigné. Une recette entièrement verte est une condition du go de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Existant V1

- **[Partie 3](../../../docs/mailpit/03-test.md)** : un vrai mail envoyé depuis Gmail à `nimportequoi@test.mondomaine.fr`, suivi par `journalctl -u mailpit -f`. Elle prévient que `telnet` depuis chez soi ne prouve rien (port 25 sortant bloqué par les box).
- **[Partie 8](../../../docs/mailpit/08-tests-relay-api.md)** :
  - 0 : `"Subject":"Phase 0"` dans `/api/v1/message/latest` de Mailpit ;
  - 4.1 : `enregistré par l'API (Phase 4.1), 0 pièce(s) envoyée(s), essai 1` en 1 à 2 s ;
  - 4.1 bis : `wait`/`since` ;
  - 4.2 : HTML, `cid:` (`point.png`) et `note.txt` ;
  - 4.3 : pièce de 6 000 000 octets, mail de 8,2 Mo, pièce enregistrée `too_large` ;
  - 4.3 bis : version tronquée ;
  - 4.4 : rafale de 10, total +10, `status.php` à 0/0 ;
  - 4.5 : vrai mail venu d'Internet ;
  - 5.1 à 5.4 : relais arrêté, mauvais jeton, renvoi par retrait du tag `relayed`, redémarrage ;
  - 6 : nettoyage.
- **Garde-fous et journal** : les commandes utilisent `"${TO:?TO est vide : export TO=essai@votre-sous-domaine}"`. Le « Journal des tests » a les colonnes `Date | Étape | Constat | Correction`. Leçons notées au journal de la recette V1 : un test local ne prouve rien, `$TO` vide bloque `swaks`, et un `>/dev/null` a caché un `550`.
- **Serveur à la maison** ([Partie 1](../../../docs/mailpit/01-podman.md)) : le port 25 est redirigé par la box, sans hairpin NAT. Les tests externes se font donc depuis une autre connexion (partage de connexion d'un téléphone, VPS).
- **Contrôles TLS** ([Partie 4, étape 5](../../../docs/mailpit/04-tls.md)) : `openssl s_client -starttls smtp … -servername mail.mondomaine.fr` doit afficher `CN=mail.mondomaine.fr` et `Verify return code: 0 (ok)`.

## Travail à réaliser

1. **Préalables**, cochés dans le journal :
   - CI de [2.9](002-09-ci-de-la-configuration-postfix.md) verte ;
   - `postconf -d mail_version` identique à celui de la CI ;
   - `postconf -n | sort` du serveur identique à `v2/postfix/expected/postconf-n.txt` ;
   - minuteur de [2.8](002-08-supervision-de-la-file.md) actif ;
   - chaîne de préproduction de [2.6](002-06-chaine-de-preproduction.md) en service ;
   - Mailpit joignable sur `127.0.0.1:1025` en plus du port 25. Si [2.3](002-03-transport-vers-mailpit-et-file.md) ne l'a pas déjà fait, il faut ajouter le second `PublishPort` ici, avec une coupure de quelques secondes.
2. **Journal de recette** `v2/postfix/recette.md`, avec les colonnes `Date | Étape | Commande | Attendu | Obtenu | Correction`. La sortie de chaque commande y est collée, sans `>/dev/null`. Variables du shell : `export PORT_ESSAI=<port de 2.1>` et `export TO=essai@<sous-domaine de test>`. Chaque commande garde le garde-fou `${TO:?…}`.
3. **Ouverture temporaire pour les tests externes** :
   - `sudo ufw allow "$PORT_ESSAI"/tcp comment 'recette jalon 2, temporaire'` ;
   - redirection du même port sur la box ;
   - une machine extérieure avec `swaks`.

   Les deux ouvertures sont retirées à la fin de la recette.
4. **Chaîne fonctionnelle**. Ce sont les phases de la Partie 8 rejouées avec `--port "$PORT_ESSAI"`, en local sauf mention. L'attendu est celui de la V1 :

   | Phase | Geste | Attendu |
   |---|---|---|
   | R0 | `swaks --server 127.0.0.1 --port "$PORT_ESSAI" --to "${TO:?…}" --header 'Subject: Phase R0'` | `"Subject":"Phase R0"` dans `/api/v1/message/latest`, deux `Received` (Postfix puis Mailpit) |
   | 3 | même envoi depuis la machine extérieure (`--server mail.mondomaine.fr`) | arrivé ; `journalctl -u postfix@-` montre `status=sent` vers `127.0.0.1[127.0.0.1]:1025` (nom d'unité à vérifier en [2.1](002-01-installation-et-socle-sans-envoi.md)) ; réponse de fin de `DATA` vue par l'expéditeur notée, à côté de celle de Mailpit sur le port 25 (EC-16, annoncé par [1.7](001-07-strategie-de-bascule-et-communication.md)) |
   | 4.1 à 4.4 | phases de la Partie 8, inchangées sauf le port | lignes de journal du relais identiques à la V1 ; rafale : total +10, `status.php` à 0/0 |
   | 4.3+ | pièce de 8 Mio (8 388 608 octets) | mail accepté par Postfix (au-delà des 10 240 000 octets par défaut) ; dans l'API, pièce `too_large`, attendu calculé avec la valeur de `max_attachment_size` de production relevée en [1.5](001-05-corpus-mime-de-reference.md), pas avec le défaut de 8 Mio ([2.5](002-05-limites-et-protections.md), test 2). Valeur et résultat notés, à comparer à la 4.3 de la V1 |
   | 5.1 à 5.3 | relais arrêté, mauvais jeton, renvoi | comme la V1 : Postfix a livré, les mails attendent dans Mailpit |
   | 5.4 | Mailpit arrêté, un mail injecté (`deferred`), puis redémarrage du serveur | après redémarrage, mail livré sans geste manuel (`ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready 1025` de [2.3](002-03-transport-vers-mailpit-et-file.md)) |
   | 6 | nettoyage de la Partie 8 | comme la V1 |

5. **Tests de sécurité.** Les pannes longues sont simulées sur la chaîne de préproduction (`systemctl stop` du Mailpit `:1026`). On évite ainsi de couper la réception réelle, encore servie par le Mailpit de production.

   | N° | Geste | Attendu |
   |---|---|---|
   | SEC-1 | depuis l'extérieur : `--to essai@example.org`, puis `--from essai@test.mondomaine.fr --to essai@example.org` | refus au `RCPT TO` (code de [2.2](002-02-domaines-acceptes.md)), `NOQUEUE: reject` au journal |
   | SEC-2 | même chose depuis `127.0.0.1` | même refus |
   | SEC-3 | Mailpit de préproduction arrêté 20 min ; mail vers `essai@preprod.test.mondomaine.fr`, expéditeur usurpé `victime@example.net` | `status=deferred` ; WARN de 2.8 à 15 min ; après relance, mail livré ; aucun `status=bounced` hors `relay=none` |
   | SEC-4 | mail de 60 Mo | `552 5.3.4` pendant la session, rien en file |
   | SEC-5 | `queue_minfree` porté au-dessus de l'espace libre, puis `postfix reload` | `452 4.3.1` au `MAIL FROM` ; valeur rétablie |
   | SEC-6 | `maximal_queue_lifetime = 5m` et `bounce_queue_lifetime = 5m`, Mailpit de préproduction arrêté | aucune connexion sortante pendant et après l'expiration ; sort du mail consigné ; valeurs rétablies |
   | SEC-7 | `sudo certbot renew --cert-name mail.mondomaine.fr --force-renewal` | hook de [2.4](002-04-tls-et-certbot.md) : `postfix reload` et copie vers `/etc/mailpit/certs` ; nouveau numéro de série vu par `openssl s_client` sur `$PORT_ESSAI` et sur 25 ; un `swaks --tls` lancé pendant le reload réussit |
   | SEC-8 | cas « en-tête `Bcc`, sans `Message-ID` » du corpus ([1.5](001-05-corpus-mime-de-reference.md)) envoyé par `bench/inject` ([1.5](001-05-corpus-mime-de-reference.md), jamais `swaks --data`, qui peut modifier le contenu), depuis l'extérieur puis depuis `127.0.0.1` | deux mails dans l'API, JSON identiques hors `ID`, `Created` et `Received` ; aucun `Message-ID` ajouté |
   | SEC-9 | 60 destinataires dont 10 en Bcc | un seul mail dans Mailpit et dans l'API |
   | SEC-10 | domaine externe ajouté à la table de 2.2, `postfix reload`, envoi, puis retrait | accepté sans redémarrage, puis refusé |
   | SEC-11 | `EHLO` et `VRFY` depuis l'extérieur | bannière et capacités de [2.5](002-05-limites-et-protections.md) : `STARTTLS`, pas de `DSN`, `VRFY` refusé |

   Pendant SEC-3 et SEC-6, `sudo tcpdump -ni any 'tcp[tcpflags] == tcp-syn and dst port 25 and src host IP_DU_SERVEUR'` tourne sur le serveur, avec l'IP locale du serveur à la place de `IP_DU_SERVEUR`. Il doit rester muet (filtre à vérifier).
6. **Remise en état** :
   - réglages temporaires (SEC-5, SEC-6) remis par un nouveau rendu de `v2/postfix/render`, jamais par `postconf -e` ;
   - `postconf -n` comparé de nouveau à l'attendu ;
   - ouverture ufw et redirection de la box retirées ;
   - Mailpit de préproduction relancé.
7. **Retour arrière** : la répétition chronométrée de [2.11](002-11-procedure-de-retour-arriere.md) est faite et consignée avant de clore la recette.
8. **Dossier de go/no-go** ([1.7](001-07-strategie-de-bascule-et-communication.md)) : journal de recette, durée du retour arrière, lien vers l'exécution CI verte, `status.php` à 0/0, nombre de `status=bounced` depuis le début de la recette (0).

## Comportements à préserver

| Comportement | V1 | À travers Postfix | Décision |
|---|---|---|---|
| Lignes du relais (Partie 8) | `enregistré par l'API (Phase 4.1), 0 pièce(s) envoyée(s), essai 1` | identiques | à préserver |
| Pièce de 6 000 000 octets, mail de 8,2 Mo (Partie 8, 4.3) | acceptés, pièce `too_large` | identiques | à préserver ([D29](001-01-decisions-architecture.md)) |
| Rafale de 10, `status.php` à 0/0 | oui | identique | à préserver |
| Hors domaine | `550` de Mailpit | code de 2.2 au `RCPT TO` | écart EC-16, inscrit par 2.2 |
| `headers`, `size` | un `Received` | deux `Received`, taille plus grande | écart assumé EC-12 ([2.7](002-07-corpus-a-travers-postfix.md)) |
| Capacités SMTP | celles de Mailpit | pas de `DSN`, `VRFY` refusé, 50 Mo | écart EC-16, annoncé ([1.7](001-07-strategie-de-bascule-et-communication.md)) |

## Tests

- **Portés** : Partie 3 (sur le port d'essai et depuis l'extérieur), Partie 8 phases 0, 4.1 à 4.4, 5.1 à 5.4 et 6. Le vrai mail Gmail (Partie 3) et la phase 4.5 ne peuvent pas viser un port d'essai, car le MX pointe sur 25 : ils sont joués au J0 de [2.12](002-12-bascule-documentation-et-observation.md).
- **Nouveaux** : SEC-1 à SEC-11, et les critères de [2.8](002-08-supervision-de-la-file.md) observés sur le serveur.
- **Où** : serveur de production (port d'essai et chaîne de préproduction), machine extérieure. Les mêmes scénarios tournent déjà en CI (2.9) : la recette prouve que le serveur réel se comporte comme le banc.

## Critères d'acceptation

- [ ] Chaque ligne du journal de recette est verte, avec la sortie collée.
- [ ] `status=bounced` compté depuis le début de la recette, hors lignes `relay=none` du courrier local expliquées une à une ([2.8](002-08-supervision-de-la-file.md)) : 0.
- [ ] `tcpdump` muet pendant SEC-3 et SEC-6.
- [ ] `postconf -n` du serveur identique à l'attendu après remise en état.
- [ ] Ouverture ufw et redirection de la box du port d'essai retirées (`sudo ufw status numbered`).
- [ ] Retour arrière de 2.11 répété, durée notée.
- [ ] `status.php` à 0/0 à la fin ; page Statut : relais connecté.
- [ ] Dossier de go/no-go complet et transmis au décideur nommé ([1.7](001-07-strategie-de-bascule-et-communication.md)).

## Points d'attention

> ⚠️ Comme en V1, ne jamais rediriger la sortie de `swaks` : un refus doit se voir. Toujours `${TO:?…}`.

- **Limites de Let's Encrypt** sur les renouvellements forcés d'un même certificat (nombre par semaine à vérifier) : SEC-7 une seule fois, `certbot renew --dry-run` pour le reste. Le `--dry-run` ne lance pas les hooks de déploiement par défaut (à vérifier).
- **Mailpit de production** : seule la phase 5.4 l'arrête, brièvement. Les mails réels refusés pendant ce temps sont réessayés par leurs expéditeurs.
- **Sous-domaine de préproduction** : ses mails ne doivent jamais apparaître dans l'API de production. On le vérifie à chaque test qui l'utilise.
- **Box sans hairpin NAT** : un test « extérieur » lancé depuis le réseau de la maison ne prouve rien.
