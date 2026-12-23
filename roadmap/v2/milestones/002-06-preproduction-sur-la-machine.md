# Étape 2.6 — Préproduction sur la machine

> **Jalon** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) · **Dépend de** : [2.1 — État des lieux et socle du serveur](002-01-etat-des-lieux-et-socle-du-serveur.md), [2.2 — Réception V1 sur la machine](002-02-reception-v1-sur-la-machine.md), [2.4 — Serveur PostgreSQL](002-04-serveur-postgresql.md) ; image de Mailpit épinglée en [1.5](001-05-corpus-mime-de-reference.md) · **Taille** : M

## Objectif

La préproduction de [D28](001-01-decisions-architecture.md) a ses noms, écrits une fois pour toutes les instances, et sa première chaîne en place sur la machine : la chaîne V1 de préproduction. Le Mailpit de préproduction reçoit en SMTP sur `127.0.0.1:1026` seulement, alimenté par injection locale. Le relais PHP de préproduction est installé mais arrêté : [3.9](003-09-release-proxy-tls-et-preproduction.md) le démarre vers `api-preprod.mondomaine.fr`. Réseaux Podman séparés, ressources bornées et jetons distincts garantissent qu'une panne ou une charge de la préproduction ne touche jamais la production ([R1](001-07-strategie-de-bascule-et-communication.md)). Les instances Elixir et Postfix de préproduction arrivent en [3.9](003-09-release-proxy-tls-et-preproduction.md), [7.11](007-11-installation-et-mise-en-service.md) et [8.6](008-06-chaine-de-preproduction.md).

## Existant V1

- **Aucune préproduction** : chaque changement V1 s'essaie en local ou directement en production ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md)).
- **Chaîne de production** : Quadlet `mailpit.container` ([Partie 1](../../../docs/mailpit/01-podman.md)), réseau `mailpit` en `10.89.25.0/24`, relais `mailpit-relay` (`ReadOnly=true`, `After=mailpit.service`, image `localhost/mailpit-relay:latest`), webhook `MP_WEBHOOK_URL=http://mailpit-relay:8080/hook` avec `MP_WEBHOOK_LIMIT=0` ([Partie 7](../../../docs/mailpit/07-relay.md)).
- **Relais** ([relay/README.md](../../../relay/README.md)) : `RELAY_LABEL` envoyé dans l'en-tête `Mailpit-Label`, affiché par la page Statut ; au premier démarrage, tous les mails sans tag `relayed` partent, d'où `RELAY_QUERY=after:<date>`.
- **Réglages de Mailpit** : `MP_MAX_MESSAGES=4096`, `MP_MAX_AGE=7d`, `TZ=Europe/Paris`, `MP_UI_AUTH` ([Partie 1, étape 3](../../../docs/mailpit/01-podman.md#étape-3--créer-le-fichier-de-configuration-de-mailpit)).

## Travail à réaliser

Fichiers dans `v2/server/preprod/` ; procédures dans la section « Préproduction » du README de `v2/server`.

1. **Noms des instances** (tableau du README, référence pour toutes les étapes) :

   | Composant | Production | Préproduction | Mise en place |
   |---|---|---|---|
   | Mailpit | `mailpit` : port 25, `127.0.0.1:8025`, réseau `mailpit` (`10.89.25.0/24`) | `mailpit-preprod` : `127.0.0.1:1026`, `127.0.0.1:8026`, réseau `mailpit-preprod` (`10.89.26.0/24`) | V1 ; 2.6 ; retirés en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) |
   | Relais PHP | `mailpit-relay` ; jeton et libellé `php-prod` vers l'API Phoenix à partir de [6.5](006-05-bascule-de-production.md) | `mailpit-relay-preprod`, jeton et libellé `php-preprod` | V1 ; 2.6, démarré en 3.9 ; retirés en 9.5 |
   | API Phoenix | `amnesic-api`, `127.0.0.1:4000`, `10.89.30.0/24`, base `amnesic`, `api.mondomaine.fr` | `amnesic-api-preprod`, `127.0.0.1:4100`, `10.89.33.0/24`, base `amnesic_preprod`, `api-preprod.mondomaine.fr` | [3.9](003-09-release-proxy-tls-et-preproduction.md) ; [3.10](003-10-deploiement-et-instance-de-production.md) pour la production |
   | Relais Elixir | `amnesic-relay`, `10.89.31.0/24`, base `amnesic_relay`, jeton `elixir-prod` | `amnesic-relay-preprod`, `10.89.32.0/24`, base `amnesic_relay_preprod`, jeton `elixir-preprod` | [7.11](007-11-installation-et-mise-en-service.md) |
   | Postfix | transport `amnesic`, domaines de production | transport `amnesic_preprod`, `preprod.test.mondomaine.fr` | [8.3](008-03-transport-lmtp-et-file.md), [8.6](008-06-chaine-de-preproduction.md) |
   | Instance V1 de répétition | — | `amnesic-v1-repetition` (API PHP et `mysql:8.4`), `127.0.0.1:4200`, sans démarrage automatique | [6.3](006-03-procedure-de-retour-arriere.md) ; retirée en [6.7](006-07-retrait-d-ovh.md) |

   Jetons ([D23](001-01-decisions-architecture.md)) : un par relais, plus `contrat`, présent seulement pendant les recettes ([R7](001-07-strategie-de-bascule-et-communication.md)) : en préproduction pendant [4.11](004-11-compatibilite-sdk-et-parite.md) et [6.4](006-04-recette-de-preproduction.md), en production pendant celles de [6.5](006-05-bascule-de-production.md) (retiré à sa clôture) et [9.3](009-03-bascule-de-production.md) (tiré de nouveau, révoqué à la clôture de [9.4](009-04-observation-et-vidange.md)). Plages de réseaux à vérifier par `podman network ls` avant création.
2. **Mailpit de préproduction** :
   - `/etc/mailpit/mailpit-preprod.env` (`0600`) : `MP_DATABASE=/data/mailpit.db`, `MP_MAX_MESSAGES=4096`, `MP_MAX_AGE=7d`, `MP_SMTP_MAX_RECIPIENTS=1000`, `MP_UI_AUTH=admin:<mot de passe propre à la préproduction>`, `TZ=Europe/Paris`. Pas de `MP_SMTP_ALLOWED_RECIPIENTS` : seule l'injection locale l'atteint, et les recettes injectent aussi des domaines d'organisations. Pas de TLS ;
   - `mailpit-preprod.network` : `NetworkName=mailpit-preprod`, `Subnet=10.89.26.0/24`, `Options=isolate=true` (clé à vérifier sur le Podman de Debian 13) ;
   - `mailpit-preprod.container` : `ContainerName=mailpit-preprod`, `Image=` identique à celle de `mailpit.container` (tag et empreinte, [D27](001-01-decisions-architecture.md)), sans `AutoUpdate=`, `EnvironmentFile=/etc/mailpit/mailpit-preprod.env`, `Volume=mailpit-preprod-data:/data`, `Network=mailpit-preprod.network`, `PublishPort=127.0.0.1:1026:1025`, `PublishPort=127.0.0.1:8026:8025`, `[Service] Restart=always`, `[Install] WantedBy=multi-user.target`.
3. **Relais PHP de préproduction** (installé, jamais démarré ici) :
   - `/etc/mailpit/relay-preprod.env` (`0600`) : `RELAY_MAILPIT_URL=http://mailpit-preprod:8025`, `RELAY_MAILPIT_AUTH` aux identifiants de préproduction, `RELAY_LABEL=php-preprod`, `RELAY_API_URL` et `RELAY_API_TOKEN` laissés vides, remplis par [3.9](003-09-release-proxy-tls-et-preproduction.md) ;
   - `mailpit-relay-preprod.container` : `ContainerName=mailpit-relay-preprod`, même image `localhost/mailpit-relay:latest` que la production ([R6](001-07-strategie-de-bascule-et-communication.md)), `ReadOnly=true`, `Network=mailpit-preprod.network`, `EnvironmentFile=/etc/mailpit/relay-preprod.env`, `After=mailpit-preprod.service`, `Restart=always`, **sans** section `[Install]` ;
   - [3.9](003-09-release-proxy-tls-et-preproduction.md) ajoute l'URL, le jeton, `RELAY_QUERY=after:<date>`, le webhook du Mailpit de préproduction (`MP_WEBHOOK_URL=http://mailpit-relay-preprod:8080/hook`, `MP_WEBHOOK_LIMIT=0`), l'`AddHost=` de [2.3](002-03-box-dns-et-resolution-locale.md) et la section `[Install]`.
4. **Pare-feu** (`ufw/rules.sh` de [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) : DNS interne seulement, `allow proto udp` et `tcp from 10.89.26.0/24 to 10.89.26.1 port 53`. Aucune règle `route allow from 10.89.26.0/24` : la préproduction ne sort pas vers Internet. Le relais de préproduction joindra nginx sur l'hôte par le port 443, ouvert en [3.9](003-09-release-proxy-tls-et-preproduction.md).
5. **Ressources bornées** ([D28](001-01-decisions-architecture.md)) :
   - tranche systemd `amnesic-preprod.slice` : `MemoryMax=` à 25 % de la mémoire relevée en [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md), `CPUWeight=20` contre 100 par défaut pour la production (valeurs proposées) ;
   - chaque unité de préproduction a `[Service] Slice=amnesic-preprod.slice` et son propre `MemoryMax=` (Mailpit `256M`, relais PHP `128M`, proposés). Placement du conteneur dans la tranche à vérifier (`systemd-cgls`) ;
   - [3.9](003-09-release-proxy-tls-et-preproduction.md), [6.3](006-03-procedure-de-retour-arriere.md) (instance V1 de répétition, ses deux conteneurs), [7.11](007-11-installation-et-mise-en-service.md) et [8.6](008-06-chaine-de-preproduction.md) placent leurs instances de préproduction dans la même tranche et fixent leur borne. Un mail de 50 Mo (E3 de [1.2](001-02-essais-de-faisabilite.md)) doit y passer ;
   - côté PostgreSQL, les limites de connexions des rôles de préproduction ([2.4](002-04-serveur-postgresql.md)).
6. **Contrôle des Quadlets** avant tout démarrage : `/usr/lib/systemd/system-generators/podman-system-generator --dryrun` sans erreur, puis `systemctl daemon-reload` et `systemctl start mailpit-preprod`.
7. **Sauvegarde** : les Quadlets de préproduction et la tranche entrent dans `reception-v1.conf` et `machine.conf` ([2.5](002-05-sauvegardes-hors-de-la-maison.md)) ; les fichiers `*-preprod.env` sont déjà sous `/etc/mailpit`, dans le jeu « secrets ». Les mails de préproduction ne sont jamais sauvegardés.

## Comportements à préserver

| V1 | Après 2.6 |
|---|---|
| Chaîne de production `mailpit` → `mailpit-relay` → API PHP | Inchangée : le relais de production n'est jamais repointé vers la préproduction ([R1](001-07-strategie-de-bascule-et-communication.md)) |
| Image de Mailpit épinglée | Même ligne `Image=` en production et en préproduction |
| Interface de Mailpit en local seulement | Préproduction aussi : `127.0.0.1:8026` |
| Mails venus d'Internet | Toujours vers la production seule ; la préproduction n'a aucun port public |

Aucun écart au registre de [1.3](001-03-specification-du-contrat-v1.md).

## Tests

Sur la machine, notés au README :

- **Injection** : `swaks --to essai@preprod.test.mondomaine.fr --server 127.0.0.1 --port 1026` ; `curl -s -u admin http://127.0.0.1:8026/api/v1/message/latest` rend ce mail. L'injecteur du corpus de [1.5](001-05-corpus-mime-de-reference.md), pointé sur `127.0.0.1:1026`, dépose tous les cas.
- **Isolation des noms** : `podman exec mailpit-relay php -r 'echo gethostbyname("mailpit-preprod"), PHP_EOL;'` rend le nom tel quel (non résolu) ; `podman run --rm --network mailpit-preprod localhost/mailpit-relay:latest php -r 'echo gethostbyname("mailpit"), PHP_EOL;'` aussi.
- **Isolation des adresses** : depuis `mailpit-relay`, `fsockopen` vers l'adresse de `mailpit-preprod` sur le port 8025 échoue (et l'inverse).
- **Ports** : `ss -ltnp` montre 1026 et 8026 sur `127.0.0.1` seulement ; le balayage extérieur de [2.3](002-03-box-dns-et-resolution-locale.md) ne les voit pas.
- **Relais arrêté** : `systemctl list-dependencies multi-user.target | grep relay-preprod` ne rend rien ; après un redémarrage, `mailpit-preprod` tourne et `mailpit-relay-preprod` non.
- **Bornes** : `systemctl show mailpit-preprod -p MemoryMax -p Slice` ; `systemd-cgls` montre le conteneur sous `amnesic-preprod.slice`.
- **Panne** : `systemctl stop mailpit-preprod`, puis un mail réel de production arrive dans l'API PHP comme avant.

## Critères d'acceptation

- [ ] Tableau des instances écrit au README ; les étapes 3.9, 3.10, 7.11 et 8.6 reprennent ces noms.
- [ ] Mailpit de préproduction actif, joignable seulement sur `127.0.0.1:1026` et `127.0.0.1:8026` ; le corpus y est injecté.
- [ ] Relais PHP de préproduction installé, non activé, avec `RELAY_LABEL=php-preprod`.
- [ ] Réseau `mailpit-preprod` isolé de `mailpit` (noms et adresses).
- [ ] Tranche `amnesic-preprod.slice` en place, bornes vérifiées.
- [ ] Production inchangée pendant et après les essais.

## Points d'attention

- Ne jamais attribuer `preprod.test.mondomaine.fr` à une organisation de production : [8.6](008-06-chaine-de-preproduction.md) route ce domaine vers la préproduction.
- Avant [8.6](008-06-chaine-de-preproduction.md), un mail envoyé d'Internet à `preprod.test.mondomaine.fr` suit le chemin de production (Mailpit de production, selon sa regex) : la préproduction ne le voit pas. Les recettes injectent donc en local.
- Au démarrage en [3.9](003-09-release-proxy-tls-et-preproduction.md), le relais pousserait tous les mails d'essai accumulés : `RELAY_QUERY=after:<date>` l'évite.
- Les ports 1026 et 8026 doivent être libres (`ss -ltnp`) avant création.
- Des données de production n'entrent en préproduction que pour répéter la reprise ([6.2](006-02-reprise-des-donnees.md), [6.4](006-04-recette-de-preproduction.md)), puis en sont effacées ([R1](001-07-strategie-de-bascule-et-communication.md)).
- Production et préproduction partagent le processeur et le disque : les bornes limitent la mémoire et le poids processeur, pas les écritures disque. Une recette lourde se joue à l'heure creuse.
