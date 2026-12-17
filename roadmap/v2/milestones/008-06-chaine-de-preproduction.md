# Étape 8.6 — Chaîne de préproduction

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [8.2 — Domaines acceptés lus dans PostgreSQL](008-02-domaines-acceptes-lus-dans-postgresql.md), [8.3 — Transport LMTP et file](008-03-transport-lmtp-et-file.md) ; [2.3](002-03-box-dns-et-resolution-locale.md) (port `2525` de la box), [2.6](002-06-preproduction-sur-la-machine.md) (préproduction V1) ; [Jalon 7 — Relais Elixir](007-relais-elixir.md) (instance `amnesic-relay-preprod` de [7.1](007-01-application-configuration-et-deploiement.md)) ; API de préproduction de [3.9](003-09-release-proxy-tls-et-preproduction.md) · **Taille** : M

## Objectif

Postfix route `preprod.test.mondomaine.fr` par `transport_maps` vers le transport `amnesic_preprod` de [8.3](008-03-transport-lmtp-et-file.md). La chaîne de préproduction de la V2 est alors complète ([D28](001-01-decisions-architecture.md)) : Postfix (port d'essai `2525`) → relais Elixir de préproduction (`amnesic-relay-preprod`, [7.1](007-01-application-configuration-et-deploiement.md)) → API de préproduction (`api-preprod.mondomaine.fr`, [3.9](003-09-release-proxy-tls-et-preproduction.md)).

Rien ne passe d'une chaîne à l'autre :
- le relais de préproduction ne parle qu'à l'API de préproduction, avec le jeton `elixir-preprod` ([D23](001-01-decisions-architecture.md), R8 de [1.7](001-07-strategie-de-bascule-et-communication.md)) ;
- Postfix ne livre jamais à Mailpit, et le relais de production reste arrêté jusqu'à [9.1](009-01-recette-de-bout-en-bout.md) ;
- la chaîne V1 de préproduction de [2.6](002-06-preproduction-sur-la-machine.md) (Mailpit de préproduction, relais PHP de préproduction) reste en place, sans rien recevoir de Postfix, jusqu'à [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md).

La chaîne est alimentée par `swaks` sur la machine et, depuis Internet, par le port `2525` ouvert sur la box le temps de la recette ([2.3](002-03-box-dns-et-resolution-locale.md)). C'est vérifiable : un mail envoyé de l'extérieur à `preprod.test.mondomaine.fr` sur le port d'essai arrive dans l'API de préproduction, et nulle part ailleurs.

## Existant V1

- **Une seule chaîne**, décrite par la [Partie 7](../../../docs/mailpit/07-relay.md) :
  - Mailpit et le relais sur le réseau Podman `mailpit` (`Subnet=10.89.25.0/24`, étape 4) ;
  - `mailpit-relay.container` (étape 6) : `Image=localhost/mailpit-relay:latest`, `ReadOnly=true`, `Network=mailpit.network` ;
  - `/etc/mailpit/relay.env` en 600 (étape 5), sur le modèle [`relay/relay.env.example`](../../../relay/relay.env.example), qui propose `RELAY_LABEL=mailpit-prod` (en-tête `Mailpit-Label`, R-API-02).
- **Pare-feu** ([Partie 7, étape 1](../../../docs/mailpit/07-relay.md)) : `ufw route allow from 10.89.25.0/24`, et le DNS interne autorisé vers `10.89.25.1` port 53. Sans ces règles : `DNS: transient error` ou `Resolving timed out` (NET-01, T-3).
- **Pas de préproduction** : la recette de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) se joue sur la production.
- **DNS** : le MX joker `*.test` couvre `preprod.test.mondomaine.fr` ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations) ; DNS-02). La regex de production, à un niveau, l'accepte. Un mail à cette adresse entre donc aujourd'hui dans l'API de production comme « non attribué ».
- **Sur la machine, avant cette étape** :
  - chaîne V1 de préproduction de [2.6](002-06-preproduction-sur-la-machine.md), démarrée en [3.9](003-09-release-proxy-tls-et-preproduction.md) : Mailpit de préproduction en SMTP sur `127.0.0.1:1026` seulement, alimenté par injection locale, et relais PHP de préproduction (`php-preprod`) vers l'API de préproduction ;
  - relais Elixir de préproduction de [7.1](007-01-application-configuration-et-deploiement.md), démarré, qui pingue l'API de préproduction mais ne reçoit rien : aucun transport ne vise sa socket ;
  - Postfix de [8.1](008-01-installation-et-socle-sans-envoi.md) à [8.3](008-03-transport-lmtp-et-file.md) : service `amnesic_preprod` déclaré dans `master.cf`, sans route.

## Travail à réaliser

1. **Route de la préproduction** (`v2/postfix/main.cf`) :
   ```ini
   transport_maps = hash:/etc/postfix/amnesic/transport
   ```
   - Fichier `transport` (gabarit dans `v2/postfix/amnesic/`), une seule ligne :
     ```
     preprod.test.mondomaine.fr   amnesic_preprod:unix:private/amnesic-relay-preprod/lmtp
     ```
   - Puis `postmap /etc/postfix/amnesic/transport` et `postfix reload`. La forme du nexthop et sa relativité au dossier de file sont celles de `relay_transport` ([8.3](008-03-transport-lmtp-et-file.md), à vérifier par E2 de [1.2](001-02-essais-de-faisabilite.md)).
   - Le domaine est exact. Ses sous-domaines ont deux niveaux : refusés par la base statique, ils ne seraient acceptés que déclarés par une organisation, et partiraient alors vers `relay_transport`. [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) (point 10) interdit de les attribuer.
   - `amnesic_preprod_destination_recipient_limit` et la concurrence de 2 sont déjà dans `main.cf` ([8.3](008-03-transport-lmtp-et-file.md)).
2. **Relais de préproduction branché.** L'instance `amnesic-relay-preprod` est installée et vérifiée en [7.1](007-01-application-configuration-et-deploiement.md). Ici, on contrôle ce que la chaîne demande :
   - `/etc/amnesic/relay-preprod.env` : `RELAY_API_URL=https://api-preprod.mondomaine.fr`, `RELAY_LABEL=elixir-preprod` ; base `amnesic_relay_preprod` jointe par `/run/postgresql` avec le rôle `amnesic_relay_preprod_app` ([D21](001-01-decisions-architecture.md)) ;
   - `api-preprod.mondomaine.fr` résolu localement (`AddHost=`, pas de hairpin NAT, [D4](001-01-decisions-architecture.md), [2.3](002-03-box-dns-et-resolution-locale.md)) ;
   - montages : le seul sous-dossier `/var/spool/postfix/private/amnesic-relay-preprod/`, jamais tout `private/` ; `ExecStartPost=` de vidage ([8.3](008-03-transport-lmtp-et-file.md)). Le montage de `/run/amnesic` vient en [8.8](008-08-supervision-de-la-file.md) ;
   - jeton `elixir-preprod` dans `API_RELAY_TOKENS` de l'API de préproduction : la ligne `[auth] jetons du relais acceptés : …` cite `php-preprod` et `elixir-preprod` ([4.1](004-01-authentification-du-relais.md)). Aucun jeton de préproduction dans l'API de production (R8) ;
   - `MemoryMax=` de l'instance ([D28](001-01-decisions-architecture.md), [7.1](007-01-application-configuration-et-deploiement.md)) et concurrence LMTP de 2 : la préproduction n'affame jamais la production.
3. **Port d'essai ouvert pour la recette.** Redirection TCP `2525` de la box vers la machine ([2.3](002-03-box-dns-et-resolution-locale.md)) et `ufw allow 2525/tcp` ([8.1](008-01-installation-et-socle-sans-envoi.md), point 8). Ouverture et fermeture sont notées dans le journal du jalon. Le port est refermé à la fin de la recette, sauf si [9.1](009-01-recette-de-bout-en-bout.md) suit aussitôt ; il l'est en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) au plus tard.
4. **DNS.** Contrôle : `dig +short MX preprod.test.mondomaine.fr` répond `mail.mondomaine.fr.` par le joker. Le joker ne s'applique pas à un nom qui a ses propres enregistrements (RFC 4592) : si un `A` ou un `CNAME` est un jour créé sur `preprod.test.mondomaine.fr`, un MX explicite `preprod.test` → `mail.mondomaine.fr.` est créé en même temps. La préproduction de l'API est sur `api-preprod.mondomaine.fr` ([D28](001-01-decisions-architecture.md)) : aucun enregistrement n'est prévu sur `preprod.test`.
5. **Avant la bascule** ([9.3](009-03-bascule-de-production.md)), le MX mène au port 25, donc à Mailpit de production : un mail venu d'Internet pour `preprod` y arrive encore, « non attribué », comme en V1. Seul le port d'essai mène à cette chaîne. Les essais de préproduction utilisent donc `--port 2525` jusqu'à la bascule.
6. **Mails d'essai pour la production.** Le relais de production est arrêté : un mail d'essai accepté pour un autre domaine attend dans la file de Postfix (transport `amnesic`). Comme en [8.3](008-03-transport-lmtp-et-file.md) (point 6), il est supprimé (`postsuper -d <ID de file>`) dès l'essai fini ; sinon, il partirait vers l'API de production en [9.1](009-01-recette-de-bout-en-bout.md).
7. **Sauvegarde** ([D26](001-01-decisions-architecture.md)) : la table `transport` est sous `/etc/postfix`, déjà dans le fragment de [8.1](008-01-installation-et-socle-sans-envoi.md). Le `.db` se recrée par `postmap` après une restauration (note du README). La base `amnesic_relay_preprod` n'est jamais sauvegardée.
8. **Section « Préproduction » de `v2/postfix/README.md`** : schéma des chaînes, ligne de `transport`, envoi (`swaks --port 2525` sur la machine ou depuis l'extérieur), lecture (Dashboard de préproduction ; `AMNESIC_RELAY_INSTANCE=preprod amnesic-relay status` et `show`, [7.8](007-08-refus-archive-et-commandes.md)), et sous-domaine `preprod` interdit à toute organisation de production.

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Un relais par chaîne, pointé sur une seule API (R-CTR-03) | Inchangé : `elixir-preprod` vers l'API de préproduction seulement ; le relais PHP de production n'est jamais repointé ([D28](001-01-decisions-architecture.md)) | — |
| Un jeton par relais | `php-preprod` et `elixir-preprod` distincts dans l'API de préproduction (R8) ; deux relais sur sa page Statut, un rapport chacun (EC-27) | — |
| Un réseau Podman privé par chaîne (NET-01) | Réseau `amnesic-relay-preprod`, isolé ([7.1](007-01-application-configuration-et-deploiement.md)) | — |
| Rétention de 7 jours et 4096 mails (Q-02) | Archive du relais bornée de même ([7.8](007-08-refus-archive-et-commandes.md)) | — |
| `preprod.test.mondomaine.fr` reçu en production, « non attribué » | Après [9.3](009-03-bascule-de-production.md) : chaîne de préproduction seulement | Oui, volontaire ; contrôle d'usage fait en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), point 10 |

## Tests

Sur le banc de [8.1](008-01-installation-et-socle-sans-envoi.md), qui gagne une instance de préproduction du relais du banc ([8.3](008-03-transport-lmtp-et-file.md)), puis sur la machine par le port 2525 :
1. **Routage** : `swaks --server 127.0.0.1 --port 2525 --to essai@preprod.test.mondomaine.fr --header "Subject: preprod 1"`.
   - Le journal montre `postfix/amnesic-preprod/lmtp[…] … status=sent (250 2.0.0 <ID> mis en file)` (forme à vérifier).
   - `AMNESIC_RELAY_INSTANCE=preprod amnesic-relay show <ID>` trouve le mail, puis l'API de préproduction le montre (Dashboard de préproduction, super administrateur).
2. **Sens inverse** : `essai@test.mondomaine.fr` sur le port 2525 → `deferred` vers `amnesic` (`connect to private/amnesic-relay/lmtp: No such file or directory`), rien dans l'API de préproduction ; puis `postsuper -d` (point 6).
3. **Aucun passage vers la chaîne V1** : le sujet de l'essai 1 est absent du Mailpit de préproduction (recherche sur `127.0.0.1:8026`, syntaxe à vérifier) ; `postconf -n` et `postconf -M` ne citent ni `1025` ni `1026`.
4. **Isolation** : un conteneur jetable sur le réseau `amnesic-relay-preprod` ne joint ni le nom ni l'IP du conteneur `mailpit-preprod` (si `isolate` est pris en charge, à vérifier) ; le rôle `amnesic_relay_preprod_app` ne se connecte pas à la base `amnesic_relay` (contrôle de [2.4](002-04-serveur-postgresql.md) rejoué).
5. **Panne de la préproduction** : `systemctl stop amnesic-relay-preprod` → le mail de préproduction est `deferred`, sans aucun `status=bounced` ; relais relancé → livré en moins de 30 s (`flush-when-ready`, [8.3](008-03-transport-lmtp-et-file.md)).
6. **Tests rejoués sur la chaîne** : tests 1, 2 et 5 de [8.3](008-03-transport-lmtp-et-file.md) (60 destinataires, octets, panne), tests 2 et 3 de [8.5](008-05-limites-et-protections.md) (pièce de 8 Mio, mail juste sous 50 Mo), avec une adresse de `preprod.test.mondomaine.fr` ; les mails à contenu imposé partent par `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md).
7. **Depuis Internet**, port 2525 ouvert (point 3), depuis un accès hors de la maison (partage de connexion d'un téléphone, par exemple) :
   - `swaks --server mail.mondomaine.fr --port 2525 --tls --to essai@preprod.test.mondomaine.fr` → `250`, mail dans l'API de préproduction ;
   - `swaks … --to x@gmail.com` → `550` au `RCPT TO` ; `swaks … --to essai@test.mondomaine.fr --quit-after RCPT` → `250` ;
   - `openssl s_client -starttls smtp -connect mail.mondomaine.fr:2525 -servername mail.mondomaine.fr` présente `CN = mail.mondomaine.fr` avec `Verify return code: 0 (ok)` ([8.4](008-04-tls-et-certbot.md)) ;
   - pendant ces essais, `sudo tcpdump -ni any 'tcp[tcpflags] == tcp-syn and dst port 25 and src host IP_LOCALE'` (`IP_LOCALE` : IP de la machine sur le réseau de la maison, [2.3](002-03-box-dns-et-resolution-locale.md) ; filtre de [9.1](009-01-recette-de-bout-en-bout.md), à vérifier) reste muet, et le journal ne montre aucune ligne `status=bounced`. Sans `src host`, le filtre montrerait les connexions entrantes que Mailpit reçoit sur le port 25 de production.
8. **Écoute** : `ss -ltnp` montre `master` sur `0.0.0.0:2525`, Mailpit sur `0.0.0.0:25`, et aucun port publié par `amnesic-relay-preprod` (socket seulement).

Les tests 1, 2 et 5 entrent dans la CI de [8.9](008-09-ci-de-la-configuration-postfix.md). Le test 7 est rejoué en [9.1](009-01-recette-de-bout-en-bout.md) pour la production.

## Critères d'acceptation

- [ ] Réglage `transport_maps` et gabarit `transport` versionnés dans `v2/postfix/` ; `postconf -n` de la machine égal au gabarit.
- [ ] Tests 1 à 6 et 8 verts sur la machine ; test 4 vert, ou limite de `isolate` notée.
- [ ] Test 7 vert depuis Internet, sorties notées dans le journal du jalon (critère de sortie du [jalon 8](008-postfix-reception-et-livraison-au-relais.md)).
- [ ] La page Statut de préproduction ([5.9](005-09-utilisateurs-et-page-statut.md)) montre `elixir-preprod` « Connecté », et l'essai 1 dans l'API de préproduction.
- [ ] Aucun mail d'essai n'attend pour le transport `amnesic` (`postqueue -p`).
- [ ] Ouverture et fermeture du port `2525` sur la box notées.
- [ ] Section « Préproduction » du README écrite.

## Points d'attention

- Deux relais alimentent l'API de préproduction : `php-preprod` (chaîne V1, injection locale) et `elixir-preprod`. Leurs mails se distinguent par l'ID (22 ou 26 caractères, EC-09) et par le libellé sur la page Statut.
- Le relais de préproduction garde les mails d'essai dans son archive 7 jours ([7.8](007-08-refus-archive-et-commandes.md)) : un gros mail de test de [8.5](008-05-limites-et-protections.md) y pèse. Purger après la recette si la place manque (`purge`).
- Un sous-domaine de `preprod` déclaré par erreur dans le Dashboard de production partirait vers la production. Le README l'interdit, et [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) le contrôle.
- Le port 2525 ouvert sur Internet porte déjà la configuration verrouillée du futur port 25 ; il est refermé à la fin de chaque recette (8.6, [9.1](009-01-recette-de-bout-en-bout.md)) et fermé définitivement en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) au plus tard. L'oublier ouvert après 9.1 ouvrirait une seconde entrée vers l'API de production.
- Beaucoup d'accès grand public bloquent le port 25 sortant, rarement le 2525 : c'est aussi pourquoi la recette externe passe par le port d'essai.
