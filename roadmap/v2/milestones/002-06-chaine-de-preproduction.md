# Étape 2.6 — Chaîne de préproduction

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.2 — Domaines acceptés](002-02-domaines-acceptes.md), [2.3 — Transport vers Mailpit et file](002-03-transport-vers-mailpit-et-file.md) · **Taille** : M

## Objectif

Postfix route `preprod.test.mondomaine.fr` par `transport_maps` vers une chaîne séparée ([D28](001-01-decisions-architecture.md)). Cette chaîne comprend :
- un Mailpit de préproduction sur `127.0.0.1:1026`, sur son propre réseau Podman ;
- un relais PHP de préproduction, installé mais pas démarré.

Rien ne passe d'une chaîne à l'autre. Le relais PHP de production n'est jamais repointé. Il ne reste à [3.9](003-09-release-proxy-tls-et-preproduction.md) qu'à renseigner l'adresse et le jeton de l'API de préproduction, puis à démarrer le relais.

## Existant V1

- **Une seule chaîne**, décrite par la [Partie 7](../../../docs/mailpit/07-relay.md) :
  - Mailpit et le relais sur le réseau `mailpit` (`Subnet=10.89.25.0/24`, étape 4) ;
  - `mailpit-relay.container` (étape 6) : `Image=localhost/mailpit-relay:latest`, `ReadOnly=true`, `Network=mailpit.network`, `After=mailpit.service` ;
  - `/etc/mailpit/relay.env` en 600 (étape 5) : `RELAY_API_URL`, `RELAY_API_TOKEN`, `RELAY_MAILPIT_URL=http://mailpit:8025`, `RELAY_MAILPIT_AUTH` ;
  - modèle [`relay/relay.env.example`](../../../relay/relay.env.example), qui propose `RELAY_LABEL=mailpit-prod` (en-tête `Mailpit-Label`, R-API-02) (R-CTR-03, R-CTR-04).
- **Pare-feu** ([Partie 7, étape 1](../../../docs/mailpit/07-relay.md)) : `ufw route allow from 10.89.25.0/24`, et le DNS interne autorisé vers `10.89.25.1` port 53 en UDP et TCP. Sans ces règles, on a `DNS: transient error` ou `Resolving timed out` (NET-01, T-3).
- **Premier démarrage** : le relais envoie à l'API tous les mails déjà présents dans Mailpit, sauf si `RELAY_QUERY=after:<date>` le limite (Partie 7, étape 5).
- **Pas de préproduction** : la recette de la [Partie 8](../../../docs/mailpit/08-tests-relay-api.md) se joue sur la production.
- **DNS** : le MX joker `*.test` couvre `preprod.test.mondomaine.fr` ([Partie 2](../../../docs/mailpit/02-ovh-dns-zone.md#plusieurs-domaines--organisations) ; DNS-02). La regex de production, à un niveau, l'accepte. Aujourd'hui, un mail à cette adresse entre donc dans l'API de production comme « non attribué ».

## Travail à réaliser

1. **Transport.**
   - Dans `v2/postfix/main.cf` :
     ```ini
     transport_maps = hash:/etc/postfix/amnesic/transport
     mailpit_preprod_destination_recipient_limit = $smtpd_recipient_limit
     ```
     Même type de table qu'en [2.2](002-02-domaines-acceptes.md).
   - Fichier `transport` (gabarit dans `v2/postfix/amnesic/`) : une seule ligne `preprod.test.mondomaine.fr   mailpit_preprod:[127.0.0.1]:1026`, puis `postmap`. Le domaine est exact : ses sous-domaines ont deux niveaux et sont déjà refusés.
   - Service `mailpit_preprod` dans `master.cf` : mêmes options que `mailpit` ([2.3](002-03-transport-vers-mailpit-et-file.md)), avec `-o syslog_name=postfix/mailpit-preprod`.
   - Le nom commence par `mailpit`, comme le veut le contrôle `soft_bounce` de [2.9](002-09-ci-de-la-configuration-postfix.md). Il prend `_` plutôt que `-` : le nom du réglage par transport est construit à partir du nom du service, et un tiret y est à éviter (à vérifier). Le libellé `mailpit-preprod` reste celui du conteneur et de [2.8](002-08-supervision-de-la-file.md).
2. **Mailpit de préproduction.**
   - `/etc/mailpit/mailpit-preprod.env` (600) :
     ```ini
     MP_DATABASE=/data/mailpit.db
     MP_MAX_MESSAGES=4096
     MP_MAX_AGE=7d
     MP_SMTP_MAX_RECIPIENTS=1000
     MP_UI_AUTH=admin:<mot de passe propre à la préproduction>
     TZ=Europe/Paris
     ```
     Pas de `MP_SMTP_ALLOWED_RECIPIENTS` : Postfix n'y envoie que le domaine `preprod`. Pas de TLS. Le webhook est ajouté en [3.9](003-09-release-proxy-tls-et-preproduction.md).
   - Quadlet `/etc/containers/systemd/mailpit-preprod.container`, versionné en gabarit dans `v2/postfix/preprod/` :
     ```ini
     [Unit]
     Description=Mailpit de préproduction

     [Container]
     ContainerName=mailpit-preprod
     # Exactement la ligne Image= de mailpit.container (tag et empreinte)
     Image=docker.io/axllent/mailpit:vX.Y.Z
     EnvironmentFile=/etc/mailpit/mailpit-preprod.env
     Volume=mailpit-preprod-data:/data
     Network=mailpit-preprod.network
     PublishPort=127.0.0.1:1026:1025
     PublishPort=127.0.0.1:8026:8025

     [Service]
     Restart=always
     ExecStartPost=-/usr/local/lib/amnesic/flush-when-ready 1026

     [Install]
     WantedBy=multi-user.target
     ```
   - Réseau `mailpit-preprod.network` : `NetworkName=mailpit-preprod`, `Subnet=10.89.26.0/24` (plage libre à vérifier avec `podman network ls` et `ip route`), et `Options=isolate=true` pour que les deux réseaux Podman ne se joignent pas par IP (clé Quadlet et prise en charge par netavark à vérifier).
3. **Pare-feu**, si ufw est actif :
   - `ufw route allow from 10.89.26.0/24 comment 'Podman : sortie du reseau mailpit-preprod'` ;
   - les deux règles DNS vers `10.89.26.1` port 53, calquées sur la Partie 7.

   Aucune règle pour le port 1026 : seul Postfix l'utilise, en local.
4. **Relais PHP de préproduction, installé mais arrêté.**
   - `/etc/mailpit/relay-preprod.env` (600), tiré du modèle : `RELAY_MAILPIT_URL=http://mailpit-preprod:8025`, `RELAY_MAILPIT_AUTH` de la préproduction, `RELAY_LABEL=mailpit-preprod`. `RELAY_API_URL` et `RELAY_API_TOKEN` restent des marqueurs à remplacer.
   - `mailpit-relay-preprod.container` :
     - `ContainerName=mailpit-relay-preprod` ;
     - même image `localhost/mailpit-relay:latest` que la production (R6 de [1.7](001-07-strategie-de-bascule-et-communication.md)) ;
     - `EnvironmentFile=/etc/mailpit/relay-preprod.env`, `ReadOnly=true`, `Network=mailpit-preprod.network`, `After=mailpit-preprod.service`, `Restart=always` ;
     - **sans section `[Install]`** : rien ne le démarre avant [3.9](003-09-release-proxy-tls-et-preproduction.md).
   - [3.9](003-09-release-proxy-tls-et-preproduction.md) s'occupera :
     - de l'adresse de l'API de préproduction et d'un jeton distinct de celui de la production ([D23](001-01-decisions-architecture.md), R8) ;
     - de `RELAY_QUERY=after:<date>`, pour ne pas pousser les mails d'essai accumulés ;
     - de `MP_WEBHOOK_URL=http://mailpit-relay-preprod:8080/hook` et `MP_WEBHOOK_LIMIT=0` sur le Mailpit de préproduction ;
     - de la section `[Install]`.
5. **Démarrage** : `/usr/lib/systemd/system-generators/podman-system-generator --dryrun` (commande de la Partie 7, étape 6, chemin complet) montre les nouveaux services sans erreur. Puis `systemctl daemon-reload`, `systemctl start mailpit-preprod` et `postfix reload`.
6. **DNS.** Le joker `*.test` ne s'applique pas à un nom qui a déjà ses propres enregistrements (RFC 4592). Si [3.9](003-09-release-proxy-tls-et-preproduction.md) crée un `A` ou un `CNAME` sur `preprod.test.mondomaine.fr`, il faut créer en même temps un MX explicite `preprod.test` → `mail.mondomaine.fr.`. Contrôle : `dig +short MX preprod.test.mondomaine.fr`.
7. **Avant la bascule** ([2.12](002-12-bascule-documentation-et-observation.md)), un mail venu d'Internet pour `preprod` arrive encore dans le Mailpit de production par le port 25. La chaîne n'est alimentée que par le port d'essai : les essais de [3.9](003-09-release-proxy-tls-et-preproduction.md) utilisent `swaks --port 2525` jusque-là.
8. **Sauvegarde et documentation.**
   - Les fichiers de configuration (env, Quadlets, réseau, table `transport`) rejoignent la sauvegarde de configuration en [2.12](002-12-bascule-documentation-et-observation.md). Le volume `mailpit-preprod-data` n'est pas sauvegardé : ce sont des données d'essai ([D26](001-01-decisions-architecture.md)).
   - Section « Préproduction » de `v2/postfix/README.md` : schéma, ports (1026 pour le SMTP, 8026 pour l'interface par tunnel SSH), lecture des mails.
9. **Suite** : au jalon 8, cette ligne de `transport` est la première à passer en LMTP vers le relais Elixir de préproduction ([8.1](008-01-transport-lmtp-et-file.md), [8.2](008-02-bascule-progressive-par-domaine.md)).

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Un relais par Mailpit, pointé sur l'API de production (R-CTR-03) | Inchangé ; le relais de production n'est jamais repointé ([D28](001-01-decisions-architecture.md)) | — |
| Un réseau Podman privé par chaîne, règles ufw de sortie et de DNS (NET-01) | Un deuxième réseau, avec les mêmes règles | — |
| Identifiants de Mailpit en 600, interface sur `127.0.0.1` seulement (C-ENV) | Pareil pour la préproduction, mot de passe distinct, port 8026 | — |
| Rétention de 7 jours et 4096 mails (Q-02) | Pareil | — |
| `preprod.test.mondomaine.fr` reçu en production, « non attribué » | Après [2.12](002-12-bascule-documentation-et-observation.md) : chaîne de préproduction seulement | Oui, volontaire ; contrôle d'usage fait en [2.2](002-02-domaines-acceptes.md), point 9 |

## Tests

Sur le serveur, par le port 2525 :
1. **Routage** : `swaks --server 127.0.0.1 --port 2525 --to essai@preprod.test.mondomaine.fr --header "Subject: preprod 1"`.
   - Le journal montre `postfix/mailpit-preprod/smtp … relay=127.0.0.1[127.0.0.1]:1026 … status=sent`.
   - `curl -s -u admin:… http://127.0.0.1:8026/api/v1/message/latest` renvoie ce sujet.
   - Une recherche du même sujet dans le Mailpit de production (port 8025) renvoie `total` 0 (syntaxe de recherche à vérifier).
2. **Sens inverse** : un envoi à `essai@test.mondomaine.fr` n'apparaît que dans le Mailpit de production.
3. **Isolation des noms** : `podman exec mailpit-relay php -r 'echo gethostbyname("mailpit-preprod"), PHP_EOL;'` renvoie le nom tel quel, donc non résolu. Même essai dans un conteneur jetable sur `mailpit-preprod` (`podman run --rm --network mailpit-preprod localhost/mailpit-relay:latest php -r …`) vers `mailpit`.
4. **Isolation des IP**, si `isolate` est pris en charge : `fsockopen` depuis `mailpit-relay` vers l'IP du conteneur `mailpit-preprod`, port 8025 → échec.
5. **Panne de la préproduction** : `mailpit-preprod` arrêté → le mail de préproduction est `deferred`, et les mails de production sont livrés normalement. Au redémarrage, livraison en moins de 60 s.
6. **Écoute** : `ss -ltnp` montre les ports 1026 et 8026 sur `127.0.0.1` seulement. `systemctl list-dependencies multi-user.target | grep relay-preprod` ne renvoie rien : le relais de préproduction ne démarre pas avec le serveur.

Le test 1 depuis Internet est fait après la bascule, en [2.12](002-12-bascule-documentation-et-observation.md) (critère de sortie du jalon). Le banc de [2.1](002-01-installation-et-socle-sans-envoi.md) reçoit un conteneur `mailpit-preprod` (`127.0.0.1:1026`) : les tests 1, 2 et 5 y sont joués avant le serveur, puis entrent dans la CI de [2.9](002-09-ci-de-la-configuration-postfix.md) (S10b, S13).

## Critères d'acceptation

- [ ] Table `transport`, service `mailpit_preprod`, Quadlets, réseau et env (avec marqueurs à la place des secrets) versionnés dans `v2/postfix/`.
- [ ] Tests 1 à 3, 5 et 6 verts sur le serveur ; test 4 vert ou limite notée.
- [ ] Le relais de préproduction est installé, ne démarre pas, et la liste de ce qui reste à faire en [3.9](003-09-release-proxy-tls-et-preproduction.md) est écrite dans le README.
- [ ] Règle DNS (MX explicite si un enregistrement est créé sur `preprod.test`) transmise à [3.9](003-09-release-proxy-tls-et-preproduction.md).

## Points d'attention

- L'image du Mailpit de préproduction doit rester celle de la production ([D27](001-01-decisions-architecture.md)) : toute modification de la ligne `Image=` se fait dans les deux Quadlets en même temps.
- Si `preprod` était un jour attribué à une organisation dans le Dashboard de production, ses membres ne verraient plus rien après la bascule. Le README l'interdit, et [2.2](002-02-domaines-acceptes.md) le vérifie.
- Démarrer le relais de préproduction sans `RELAY_QUERY` pousserait vers l'API de préproduction tous les mails reçus depuis cette étape. C'est sans danger, mais cela fausse les premiers comptages de [3.9](003-09-release-proxy-tls-et-preproduction.md).
- Les ports 1026 et 8026 de l'hôte doivent être libres (à vérifier avec `ss`).
