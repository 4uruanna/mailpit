# Étape 3.10 — Déploiement et instance de production

> **Jalon** : [Jalon 3 — API Phoenix : socle et données](003-api-phoenix-socle-et-donnees.md) · **Dépend de** : [3.7 — Commandes de release](003-07-commandes-de-release.md), [3.8 — Base de l'API](003-08-base-de-l-api-sauvegarde-et-restauration.md), [3.9 — Release, proxy, TLS et préproduction](003-09-release-proxy-tls-et-preproduction.md), [2.5 — Sauvegardes hors de la maison](002-05-sauvegardes-hors-de-la-maison.md) · **Taille** : M

## Objectif

Une nouvelle version de l'API se déploie, et se retire, par une procédure écrite et répétée en préproduction : `deploy-api` vérifie l'archive, sauvegarde, migre, change l'image, redémarre et contrôle. L'instance de production est prête sur la machine à la maison ([D4](001-01-decisions-architecture.md)), migrée et arrêtée, sans compte ni mail ; `api.mondomaine.fr` reste sur OVH Perso jusqu'à [006-05](006-05-bascule-de-production.md).

## Existant V1

- **Déploiement** : par FTP sur OVH Perso ; migrations importées à la main dans phpMyAdmin ([README](../../../api/README.md#2-créer-les-tables)). Aucun retour arrière écrit.
- **Côté V2, déjà en place** : image livrée par archive, Quadlet et nginx de préproduction, certificat des deux noms ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; commandes `migrate` et `create-admin` ([3.7](003-07-commandes-de-release.md)) ; bases, fragment de sauvegarde et `check-api-db.sql` ([3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)). La préproduction se met encore à jour à la main.

## Travail à réaliser

Les fichiers vont dans `v2/api/deploy/` ([D19](001-01-decisions-architecture.md)), avec une section « Déployer » dans le README de `v2/api`.

1. **Quadlet de production** `amnesic-api.container` et `amnesic-api.network` (unité `amnesic-api`). Mêmes clés que la préproduction ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 3), délais d'arrêt compris, sauf :
   - `ContainerName=amnesic-api` et `Environment=API_UNIT_NAME=amnesic-api` ;
   - réseau : `NetworkName=amnesic-api`, `Subnet=10.89.30.0/24` (plage libre à vérifier par `podman network ls`). Aucune règle `ufw route allow` : aucune sortie vers Internet ;
   - `PublishPort=127.0.0.1:4000:4000` ;
   - `EnvironmentFile=/etc/amnesic/api.env` (`0600`), avec son propre `API_TRUSTED_PROXIES` ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 5) ;
   - `Secret=amnesic_app_url,type=env,target=DATABASE_URL`, secret créé par `init-db` de [2.4](002-04-serveur-postgresql.md), jamais recréé ici ; `amnesic_api_secret_key_base`, `amnesic_api_relay_tokens` et `amnesic_api_release_cookie` (noms proposés), créés ici ;
   - drop-in `OnFailure=amnesic-alert@%n.service` ([2.7](002-07-supervision-et-coupures.md)) ;
   - **pas de section `[Install]`**, comme le relais de production de [7.11](007-11-installation-et-mise-en-service.md) : un redémarrage de la machine ne relance pas l'unité. Le J0 de [006-05](006-05-bascule-de-production.md) ajoute `[Install] WantedBy=multi-user.target` (`daemon-reload`) juste avant `sudo systemctl start amnesic-api` (point 5).

   La section `server` d'`api.mondomaine.fr`, vers `127.0.0.1:4000`, vient du gabarit nginx de [3.9](003-09-release-proxy-tls-et-preproduction.md) (point 4).
2. **Instance de production** : fichiers posés, secrets créés, base `amnesic` migrée par `deploy-api --sans-demarrage` (point 3), puis `check-api-db.sql` de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md) joué sur elle. Dans le fragment de sauvegarde `api.conf` de 3.8, ces fichiers et ces secrets cessent d'être facultatifs. Aucun compte : `import-v1` refuse une base qui contient déjà un mail ou un compte ([006-02](006-02-reprise-des-donnees.md)), et les comptes de production viennent de la V1. `create-admin` se répète en préproduction seulement. L'instance est vérifiée par `curl --resolve api.mondomaine.fr:443:127.0.0.1`, puis arrêtée jusqu'au J0 de [006-05](006-05-bascule-de-production.md) : la reprise de [006-02](006-02-reprise-des-donnees.md) se fait unité arrêtée, et 6.5 ne la démarre avant le J0 que le temps des contrôles de J-1. Elle reçoit chaque version candidate par `deploy-api --sans-demarrage`, migrations comprises (dont la vue de [4.10](004-10-vue-des-domaines-acceptes.md)), jusqu'au J0.
3. **Déployer une version** (`deploy/bin/deploy-api <instance> <archive>`) :
   - vérifier le SHA-256 et charger l'image ;
   - s'arrêter si `getent passwd <uid>` ou `getent group <gid>` trouve sur l'hôte l'UID ou le GID de l'image ([1.6](001-06-socle-elixir-et-ci.md), point 10) ;
   - lancer `amnesic-backup` ([2.5](002-05-sauvegardes-hors-de-la-maison.md), fragment de [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ;
   - jouer `bin/migrate` dans un conteneur ponctuel de la **nouvelle** image, avec le rôle `*_owner`. Toute commande valide la configuration entière ([3.7](003-07-commandes-de-release.md)) : le conteneur reçoit donc les réglages et tous les secrets de l'instance, et seul `DATABASE_URL` change de secret (`amnesic_owner_url`, créé par `init-db` de [2.4](002-04-serveur-postgresql.md)) :

     ```bash
     podman run --rm \
       --env-file /etc/amnesic/api.env \
       --secret amnesic_owner_url,type=env,target=DATABASE_URL \
       --secret amnesic_api_secret_key_base,type=env,target=SECRET_KEY_BASE \
       --secret amnesic_api_relay_tokens,type=env,target=API_RELAY_TOKENS \
       --secret amnesic_api_release_cookie,type=env,target=RELEASE_COOKIE \
       --volume /run/postgresql:/run/postgresql \
       localhost/amnesic-api:<version> /app/bin/migrate
     ```

     Pour la préproduction : `/etc/amnesic/api-preprod.env`, `amnesic_preprod_owner_url` et les secrets `amnesic_api_preprod_*` de [3.9](003-09-release-proxy-tls-et-preproduction.md). `amnesic-api migrate` ([3.7](003-07-commandes-de-release.md)) et `import-v1` ([006-02](006-02-reprise-des-donnees.md)) se lancent par la même commande ;
   - passer `:current` en `:previous` et la nouvelle image en `:current`, redémarrer ;
   - contrôler : unité active, `/v1/inconnue` → `404`, HSTS une fois, pas de `configuration invalide` dans journald, `client_max_body_size` de nginx au-dessus des limites de l'API ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 4).

   Avec `--sans-demarrage` (production avant le J0 de [006-05](006-05-bascule-de-production.md)) : même séquence, de la vérification du SHA-256 aux étiquettes, sans redémarrage ; option refusée si l'unité est active ; contrôle : unité inactive, sans contrôle HTTP.
4. **Migrations en deux temps et retour arrière.** Une release ne fait qu'ajouter (colonnes nulles, tables, index `CONCURRENTLY`) ; ce qui retire attend la release suivante. Retour arrière : `:previous` redevient `:current`, puis redémarrage, sans défaire les migrations ; le contrôle de [3.7](003-07-commandes-de-release.md) accepte une base en avance.
5. **Redémarrage et coupures** : après un redémarrage de la machine ou une coupure de courant ([2.7](002-07-supervision-et-coupures.md)), PostgreSQL, la préproduction et nginx repartent seuls, la production aussi à partir du J0 de [006-05](006-05-bascule-de-production.md) (point 1) ; `timedatectl` montre `NTPSynchronized=yes` (`chrony`, [2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)).

## Comportements à préserver

| V1 | V2 | Écart au registre de [001-03](001-03-specification-du-contrat-v1.md) |
|---|---|---|
| Déploiement par FTP | Archive d'image, migration, redémarrage, retour par étiquette | Exploitation (README) |
| `api.mondomaine.fr` servi par OVH Perso | Inchangé : l'instance de production n'est jointe que par `--resolve`, depuis la machine | — |

## Tests

- **Scripts** : `shellcheck` sur `deploy-api`.
- **Préproduction** : un déploiement puis un retour arrière, chronométrés (indisponibilité visée : 10 s au plus, à vérifier) ; `deploy-api --sans-demarrage` refusé sur `amnesic-api-preprod` démarrée.
- **Production** : `deploy-api --sans-demarrage amnesic-api` laisse l'unité inactive ; `check-api-db.sql` passe sur `amnesic` ; `systemctl show amnesic-api -p OnFailure -p After` montre l'alerte et `time-sync.target` ; instance démarrée le temps des contrôles par `curl --resolve api.mondomaine.fr:443:127.0.0.1`, puis arrêtée.
- **Redémarrage de la machine**, qui coupe aussi la réception V1 de production, donc au créneau de R10 de [001-07](001-07-strategie-de-bascule-et-communication.md) : `amnesic-api-preprod` est active et `amnesic-api` inactive.

## Critères d'acceptation

- [ ] Le déploiement et le retour arrière sont répétés en préproduction, avec leurs durées notées au journal de [001-07](001-07-strategie-de-bascule-et-communication.md) ; `deploy-api --sans-demarrage` met à jour et migre la production sans la démarrer.
- [ ] La base `amnesic` est migrée et `check-api-db.sql` y passe ; elle ne contient ni compte ni mail.
- [ ] `amnesic-api` porte `After=time-sync.target` et `OnFailure=amnesic-alert@%n.service`.
- [ ] Après un redémarrage de la machine, `amnesic-api-preprod` est active et `amnesic-api`, sans section `[Install]`, reste inactive.
- [ ] La procédure de déploiement et de retour arrière est écrite dans le README de `v2/api`.

## Points d'attention

- L'accès de `podman run --rm` aux secrets créés par `init-db` est à vérifier au premier `deploy-api`. Sans tous les secrets, la commande s'arrête sur `[api] configuration invalide : …`.
- `api.mondomaine.fr` n'entre ni dans `/etc/hosts` ni dans le Quadlet du relais PHP de production avant [006-05](006-05-bascule-de-production.md) : sinon ce relais viserait une API vide ([3.9](003-09-release-proxy-tls-et-preproduction.md), point 8).
