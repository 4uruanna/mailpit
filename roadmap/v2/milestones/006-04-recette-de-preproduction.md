# Étape 6.4 — Recette de préproduction

> **Jalon** : [Jalon 6 — Bascule de l'API vers Phoenix](006-bascule-de-l-api.md) · **Dépend de** : [6.2](006-02-reprise-des-donnees.md), [6.3](006-03-procedure-de-retour-arriere.md), [4.11 — Compatibilité SDK et parité](004-11-compatibilite-sdk-et-parite.md), [Jalon 5 — Dashboard Phoenix](005-dashboard-phoenix.md), [2.6 — Préproduction sur la machine](002-06-preproduction-sur-la-machine.md), [3.10](003-10-deploiement-et-instance-de-production.md) · **Taille** : L

## Objectif

La version candidate de l'API Phoenix, Dashboard compris, passe sur la préproduction de la machine une recette complète, alimentée par la chaîne V1 de préproduction et à travers le vrai proxy :
- la Partie 8 adaptée aux phases de l'API ;
- le Dashboard, rôle par rôle ;
- le SDK et la suite de contrat.

Deux répétitions générales suivent, chronométrées : la bascule de [6.5](006-05-bascule-de-production.md), jouée ligne à ligne sur des données réelles, puis le retour arrière de [6.3](006-03-procedure-de-retour-arriere.md). L'étape produit le dossier de go de 6.5, qui reprend chaque critère « Go » de [1.7](001-07-strategie-de-bascule-et-communication.md) avec sa valeur mesurée.

## Existant V1

- **Partie 8** ([08-tests-relay-api.md](../../../docs/mailpit/08-tests-relay-api.md)) : phases 0 à 6, repères 🖥️ serveur, ☁️ OVH, 💻 ordinateur hors du réseau, et un journal. On ne passe à l'étape suivante que si la précédente passe.
  - 1.3 à 1.6 : API en ligne, fichiers sensibles, HTTPS obligatoire, premier administrateur.
  - 2.2 à 2.6 : jeton, filtre d'IP, ingestion manuelle (`201 created`, puis `200 duplicate`), requête de 5 Mo.
  - 3.6 : page Statut. 4.1 à 4.5 : trajet complet ; 4.1 bis attend `waited_ms` entre 5000 et 8000 ; 4.3 et 4.3 bis : pièce trop grosse et troncature avec `max_body_size=200000`.
  - 5.1 à 5.4 : relais arrêté, mauvais jeton, renvoi (`tag:relayed` = `total` de l'API), redémarrage.
  - 6 : remise en ordre et relecture de `api.log` (`[auth]`, `[ip-filter]`, `[https]`, `[maintenance]`).
- **Limite des pièces** : l'étape 4.3 envoie une pièce de 6 000 000 octets et attend `too_large`. La production règle donc `max_attachment_size` sous le défaut de 8 Mio de [`config.example.php`](../../../api/config.example.php) ; sa valeur est relevée en [1.5](001-05-corpus-mime-de-reference.md).
- **Préproduction sur la machine** :
  - chaîne V1 de préproduction de [2.6](002-06-preproduction-sur-la-machine.md) : Mailpit de préproduction en SMTP sur `127.0.0.1:1026` seulement, alimenté par injection locale ; relais PHP `mailpit-relay-preprod` ; ressources bornées ([D28](001-01-decisions-architecture.md)) ;
  - [3.9](003-09-release-proxy-tls-et-preproduction.md) : `api-preprod.mondomaine.fr` vers `127.0.0.1:4100`, base `amnesic_preprod`, `API_MAX_MESSAGES=512`, jeton du relais `php-preprod`, relais joint par `AddHost=` ; port 443 de la box vers la machine.
  - Pas de hairpin NAT : un poste de la maison ne joint pas `api-preprod.mondomaine.fr` par l'IP publique ; les contrôles 💻 passent par un réseau mobile ([2.3](002-03-box-dns-et-resolution-locale.md)).
- **Outils** : suite de contrat avec les projets `rapide`, `lent` et `production`, et `sdk/sdk-e2e.test.ts` ([1.4](001-04-suite-de-contrat-executable.md)) ; rejeu à travers le proxy de [4.11](004-11-compatibilite-sdk-et-parite.md).

## Travail à réaliser

1. **Prérequis** : exercice sur table de la bascule du jalon 6 fait ([1.7](001-07-strategie-de-bascule-et-communication.md)) : déroulé du journal, déclencheurs et messages. **Version candidate** : étiquette `v2-jalon-6-rcN` de `v2/api`, CI verte, déployée par `deploy/bin/deploy-api` ([3.10](003-10-deploiement-et-instance-de-production.md)). Les versions sont figées pendant la recette (R6). Une correction donne `rcN+1` ; les phases touchées sont rejouées et listées dans le journal.
2. **Document de recette** `v2/api/recette.md` : la Partie 8 transposée, avec les mêmes repères, la même règle et le même journal.

   | Partie 8 | En préproduction V2 |
   |---|---|
   | 0.1, 0.2 | `swaks --server 127.0.0.1 --port 1026 --to essai@preprod.test.mondomaine.fr`, visible dans le Mailpit de préproduction ; `IP_DU_SERVEUR` notée |
   | 1.2 | `amnesic-api migrate` remplace phpMyAdmin et FTP |
   | 1.3, 1.5 | Mêmes codes à travers le proxy : `POST http://` → `403`, `GET http://` → `301` sans port (depuis la machine, le port 80 n'étant pas redirigé par la box : EC-31, [3.9](003-09-release-proxy-tls-et-preproduction.md)), HSTS présent une seule fois, `404` JSON ou HTML |
   | 1.4 | Liste refaite pour Phoenix : `/.env`, `/priv/…`, `/_build/…`, `/rel/…`, `/v1/app/assets/%2e%2e/…`. Aucun `200` |
   | 1.6 | `amnesic-api create-admin` ; 5 échecs → blocage 72 h ; levée par `unblock` ([3.7](003-07-commandes-de-release.md)) |
   | 2.2 à 2.4 | Avec le jeton `php-preprod` : `401`, `401`, puis `200` ; ingestion manuelle `201 created`, puis `200 duplicate` |
   | 2.5 | `psql` sur `amnesic_preprod` : lignes de `messages` et `parts`, contenu dans `part_contents`, taille et SHA-256 recalculés en base égaux aux colonnes de `parts` ([3.5](003-05-pieces-jointes-en-postgresql.md)) |
   | 3.6 | Page Statut de Phoenix : « Connecté » en moins de 30 s, 0/0 |
   | 4.1, 4.2, 4.4 | Attendus inchangés : HTML, image `cid:`, pièce jointe, rafale de 10, injectés sur le port 1026 |
   | 4.5 | Le vrai mail depuis Internet n'est pas jouable en préproduction avant le jalon 9 : le port 25 est au Mailpit de production. Remplacé par un mail réel d'un client courant, enregistré sans donnée de production et injecté par `swaks --data` ; le vrai trajet est joué en production au J0 de [6.5](006-05-bascule-de-production.md) |
   | 4.1 bis | Attendu inchangé : `waited_ms` entre 5000 et 8000 environ, puisque le mail part 5 s après le début de l'attente. Le réveil suit la notification et non plus un pas de 1 s (EC-13, [D14](001-01-decisions-architecture.md)) : la valeur n'est jamais comparée exactement |
   | 4.3 | `API_MAX_ATTACHMENT_SIZE` vaut déjà la valeur de production relevée en 1.5 ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; pièce plus grande : mail livré, pièce `too_large` |
   | 4.3 bis | `API_MAX_BODY_SIZE=200000`, puis redémarrage de l'unité ; valeur remise ensuite |
   | 5.1 | Relais arrêté 2 minutes : « Déconnecté », puis 3 mails livrés au redémarrage |
   | 5.2 | Mauvais jeton, puis rotation à deux jetons dans `API_RELAY_TOKENS` ([D23](001-01-decisions-architecture.md)) sans mail perdu |
   | 5.3 | Renvoi par `replay.php --ids-from-stdin` ([6.1](006-01-preparation-de-la-v1.md)) : `duplicate`, `total` inchangé ; `tag:relayed` = `total` |
   | 5.4 | Redémarrage des unités de préproduction (`amnesic-api-preprod`, `mailpit-preprod`, relais) : elles repartent et livrent. Le redémarrage complet de la machine, qui coupe aussi la production, a été fait en 3.10 et [2.7](002-07-supervision-et-coupures.md) au créneau de R10 ; il n'est pas refait ici |
   | 6 | Relecture de `journalctl -u amnesic-api-preprod` ; aucun `mpt_` ni jeton du relais (`php-preprod`, `php-preprod-2`, `contrat`), cherchés comme en 4.11 ; mails d'essai purgés |

3. **Rejeu à travers le vrai proxy**, celui de [4.11](004-11-compatibilite-sdk-et-parite.md), joué sur la version candidate : mail de 10 Mo tronqué après négociation ; pièce juste sous `API_MAX_ATTACHMENT_SIZE` (valeur de production) enregistrée en base ; `curl --max-time 70 'https://api-preprod.mondomaine.fr/v1/messages?wait=60'` → `count: 0` après 60 s, sans coupure, depuis la machine puis par réseau mobile ; `POST http://` → `403` ; `OPTIONS /v1/messages` → `405` + `Allow`.
4. **Suite de contrat et SDK**, contre `https://api-preprod.mondomaine.fr` :
   - projets `rapide`, `lent` et `production`, lancés depuis la machine dans un conteneur Node jetable sur le réseau du relais de préproduction, avec `--add-host api-preprod.mondomaine.fr:host-gateway`, pour que Phoenix voie une adresse autorisée. Le projet `production` valide le profil sans danger qu'utilisera 6.5, avec le jeton dédié `contrat` de la préproduction ([4.1](004-01-authentification-du-relais.md)), jamais `php-preprod` : ajouté à `API_RELAY_TOKENS` pour la recette, retiré à sa fin, reçu par `CONTRACT_RELAY_TOKEN` depuis l'environnement, sans être écrit ;
   - `sdk/sdk-e2e.test.ts`, depuis un poste 💻 sur réseau mobile.
5. **Dashboard, rôle par rôle** ([Jalon 5](005-dashboard-phoenix.md)) : super administrateur, administrateur d'organisation, manager d'équipe, membre d'équipe. Par rôle : connexion, mails, organisations et domaines, équipes et listes, jetons (création, retrait), utilisateurs, page Statut ; la même liste avec JavaScript désactivé ; bannière `API_DASHBOARD_BANNER` ([5.1](005-01-gabarit-design-system-et-securite.md)) affichée, puis retirée.
6. **Reprise sur données réelles** (R1) :
   - accès : nginx restreint `api-preprod.mondomaine.fr` aux IP des exploitants et à l'adresse du relais de préproduction (`allow` / `deny`) ;
   - chargement : export de production en mode `normal` ([6.1](006-01-preparation-de-la-v1.md)), miroir, puis `import-v1 --reset` ([6.2](006-02-reprise-des-donnees.md)). Jusqu'à la fin du point 7, `API_MAX_MESSAGES` et `API_MAX_AGE_DAYS` sont égaux au manifeste, sinon `import-v1` s'arrête ; `API_MAX_MESSAGES` revient ensuite à 512 ;
   - contrôles : rapports `check-v1` et `verify-v1` ; un jeton `mpt_` réel lit ses mails par le SDK (pièces `stored`, tailles de l'export) ; une pièce téléchargée depuis le Dashboard de préproduction (`/v1/app/messages/{id}/parts/{partId}`, [5.5](005-05-accueil-et-mails.md)) a le SHA-256 du fichier du miroir ; un compte de test temporaire se connecte ; durée du premier passage de maintenance (`amnesic-api cleanup`, [3.6](003-06-retention-et-maintenance.md)) ; place prise sur la machine (6.2, point 8) ;
   - purge : tables vidées (`part_contents` compris), puis amorçage rechargé comme au point 7 de [4.11](004-11-compatibilite-sdk-et-parite.md) (SQL de `mix contract.seed --sql`), par `psql --dbname amnesic_preprod` avec le rôle `amnesic_preprod_owner` ; export et miroir supprimés ; la purge est notée.
7. **Répétition générale de la bascule.** Le journal de 6.5 est joué ligne à ligne (R11). L'instance V1 de répétition de [6.3](006-03-procedure-de-retour-arriere.md) tient le rôle d'OVH : chargée de l'export réel, placée derrière `api-preprod`, alimentée par le relais de préproduction avec son jeton V1.
   - Pendant toute la répétition : une boucle du SDK (`waitForMessage` toutes les 10 s, depuis un poste 💻) tourne ; un `swaks` part toutes les 30 s vers le port 1026 ; chaque échec est noté.
   - Enchaînement :
     1. bannière, puis `read-only` (T0) ;
     2. arrêt du relais ;
     3. export final (`gel: true`) et delta ; le fichier de pièce d'un mail envoyé par `swaks` avec une pièce jointe, et relayé avant T0, est retiré exprès du miroir ;
     4. `check-v1`, `import-v1 --reset`, `verify-v1`. `--reset` est le seul écart à la commande de 6.5 : `amnesic_preprod` porte l'amorçage, alors que la base de production est vide ;
     5. Phoenix démarré ; amont nginx basculé sur `127.0.0.1:4100` pour la machine et le réseau du relais de préproduction seulement (directive `geo`, à vérifier ici), ce qui simule la résolution locale du J0 ; contrôles du point 5 du J0 joués depuis la machine, dont le projet `production` complet de la suite, avec le jeton `contrat` ;
     6. jeton `php-preprod-2` ajouté à `API_RELAY_TOKENS`, `relay.env` mis à jour, relais redémarré ; rejeu ciblé du mail dont la pièce est importée en `pending`, comme au point 6 du J0, jusqu'à ce que ce mail n'ait plus aucune pièce `pending` ;
     7. instance V1 en `closed` ;
     8. amont nginx basculé sur `127.0.0.1:4100` pour tous, ce qui simule le DNS ;
     9. contrôles du point 9 du J0 (passage court et `sdk-e2e` depuis un poste 💻, étape 4.5 remplacée comme au point 2) et de [1.7](001-07-strategie-de-bascule-et-communication.md), fin du gel notée, puis export de clôture comparé à celui de T0 ;
     10. fin : `relay.env` revient à `php-preprod`, relais redémarré, puis `php-preprod-2` retiré. Le relais PHP de préproduction garde le libellé `php-preprod` jusqu'à son retrait ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)).
   - Abandon répété et chronométré une fois, sur un chargement séparé : arrêt au point 5, avant le point 6, amont nginx remis sur l'instance V1 pour tous, retour de celle-ci en mode `normal` et redémarrage du relais avec son `relay.env` V1, comme le prévoit [6.5](006-05-bascule-de-production.md). Les mails `swaks` du gel arrivent dans la V1 sans rejeu.
   - Mécanisme de résolution locale du J0 : la ligne `AddHost=` du relais de préproduction (3.9) est déplacée dans un drop-in `.container.d` de même forme que celui de [6.1](006-01-preparation-de-la-v1.md) ; après `daemon-reload` et redémarrage, `podman inspect` montre l'entrée ; drop-in retiré, elle disparaît (geste de 6.3) ; puis la ligne est remise.
   - Mesures : durée du gel en entier, au sens de [6.5](006-05-bascule-de-production.md) (point 4), avec la durée de chaque ligne, les gestes d'OVH et le délai du DNS, mesurés à part, étant ajoutés ; échecs de la boucle SDK (0 attendu si le gel reste sous les relances) ; retard maximal d'un `swaks` jusqu'à l'API ; mails `swaks` envoyés = mails présents dans l'API.
   - Le DNS ne se simule pas : le délai d'application d'un changement de la zone OVH et le TTL sont mesurés sur un enregistrement d'essai (`dig +noall +answer`) ; ce délai est à vérifier.
8. **Répétition du retour arrière** ([6.3](006-03-procedure-de-retour-arriere.md)), aussitôt après, avec le rôle du décideur joué. Chaque ligne est chronométrée, puis la suite de contrat est lancée contre l'instance V1.
9. **Dossier de go** `v2/api/go-jalon-6.md`, une valeur mesurée par critère : recette verte, avec le lien vers le journal ; durée de la reprise ; durée du gel mesurée en entier et gel annoncé (au moins 1,5 fois cette durée, avec une marge au moins égale à la durée de l'abandon) ; durée des points 5 à 9 du J0 et de l'abandon, dont l'heure limite de 6.5 est tirée ; place libre sur la machine pour la reprise de production ; durée du retour arrière ; hachés `$2y$` réels vérifiés ([D17](001-01-decisions-architecture.md)) par `check-v1` sur l'export réel, compte témoin compris ; certificat DNS-01 d'`api.mondomaine.fr` prêt ([3.9](003-09-release-proxy-tls-et-preproduction.md)) ; sauvegarde hors de la maison et restauration de la base essayées ([2.5](002-05-sauvegardes-hors-de-la-maison.md), [3.8](003-08-base-de-l-api-sauvegarde-et-restauration.md)) ; supervision de [2.7](002-07-supervision-et-coupures.md) active ; points S de 6.2 acceptés nommément ; choix A / B / C des mails ; écarts à annoncer, tirés du registre de [1.3](001-03-specification-du-contrat-v1.md).

## Comportements à préserver

| Partie 8 (V1) | Recette V2 | Écart ([1.3](001-03-specification-du-contrat-v1.md)) |
|---|---|---|
| Codes de 1.3 et 1.5 (`403`, `301`, HSTS, `404` JSON ou HTML) | Identiques à travers le proxy ; `301` et `403` en clair joués depuis la machine | EC-31 : une URL `http://` venue d'Internet n'aboutit plus (port 80 non redirigé par la box, [D4](001-01-decisions-architecture.md)) |
| 2.4 : `201 created`, `missing`, puis `200 duplicate` | Identique | — |
| 4.1 : tag `relayed` dans Mailpit | Identique (relais PHP inchangé) | — |
| 4.1 bis : `waited_ms` de 5000 à 8000 | Même plage ; réveil dès la notification | EC-13 ([D14](001-01-decisions-architecture.md)), inscrit |
| 4.3 : pièce `too_large`, mail livré | Identique, avec la limite de production | — |
| 4.3 bis : 3 essais, badge « tronqué » | Identique ; limite par variable et redémarrage | Exploitation (README) |
| 5.3 : `tag:relayed` = `total` de l'API | Identique | — |
| 6 : préfixes `[auth]`, `[ip-filter]`, `[https]`, `[maintenance]` | Mêmes préfixes dans journald ([3.1](003-01-projet-configuration-et-journal.md)) | — |
| 1.4 : chemins sensibles de PHP | Liste propre à Phoenix | Chemins V1 sans objet |
| `OPTIONS` | `405` + `Allow` | EC-01 ([D25](001-01-decisions-architecture.md)) |

## Tests

Cette étape est elle-même une campagne de tests, scriptés, depuis la machine (🖥️) et depuis un poste sur réseau mobile (💻) ; les suites automatiques (contrat) sont lancées depuis la machine. La version candidate doit avoir sa CI verte : `contract-phoenix`, `reprise` ([6.2](006-02-reprise-des-donnees.md)), tests du SDK, et jobs V1 de [tests.yml](../../../.github/workflows/tests.yml) (la V1 de 6.1 est déployée).

## Critères d'acceptation

- [ ] Le journal de `v2/api/recette.md` est complet. Chaque étape est ✅, ou son écart est inscrit (registre de [1.3](001-03-specification-du-contrat-v1.md) s'il est visible d'un utilisateur ou d'un client, README de `v2/api` s'il relève de l'exploitation) et accepté.
- [ ] Le rejeu à travers le proxy est vert sur la version candidate.
- [ ] Les projets `rapide`, `lent` et `production` sont 100 % verts contre la préproduction, et `sdk-e2e` est vert. Le jeton `contrat` est retiré à la fin de la recette.
- [ ] La liste de contrôle du Dashboard est verte pour les quatre rôles, JavaScript désactivé compris.
- [ ] Reprise sur données réelles : aucun B ; `verify-v1` identique ; jeton réel, pièce téléchargée depuis le Dashboard et compte de test valides ; premier passage de maintenance chronométré ; place mesurée ; purge faite et notée.
- [ ] Répétition générale : gel mesuré en entier ; gel annoncé fixé ; suite `production` verte avant le changement de cible du relais ; pièce retirée du miroir retrouvée par le rejeu ciblé, passée de `pending` à `stored` ; aucun mail `swaks` perdu ; échecs de la boucle SDK comptés et expliqués ; abandon avant le changement de cible du relais répété et chronométré, sans mail perdu ; drop-in essayé, posé puis retiré.
- [ ] Le retour arrière est chronométré ligne par ligne, et la suite est verte contre l'instance V1.
- [ ] Le dossier de go est complet et validé par le décideur.

## Points d'attention

- > 🔒 Des données de production en préproduction (R1) : accès restreint, aucune copie hors de la machine, purge vérifiée. Les journaux de préproduction de cette phase sont traités comme ceux de la production.
- La préproduction partage la machine avec la production (Mailpit, relais PHP, PostgreSQL) : répétitions et reprises sur données réelles au créneau de faible trafic (R10), sous les bornes de mémoire de [D28](001-01-decisions-architecture.md) ; `import-v1` ne vise jamais `amnesic`.
- Le relais de production n'est jamais repointé vers la préproduction ([D28](001-01-decisions-architecture.md)).
- `API_MAX_MESSAGES` vaut 512 en préproduction : les points 6 et 7 prennent les valeurs du manifeste, pour une mesure représentative et parce que `import-v1` l'exige, puis on revient à 512. `API_MAX_ATTACHMENT_SIZE` a en permanence la valeur de production ([3.9](003-09-release-proxy-tls-et-preproduction.md)), jamais le défaut.
- Les gestes propres à OVH (envoi de `config.php` par FTP, import phpMyAdmin) ne se répètent pas sur l'instance `php:8.5-apache`. Ils sont chronométrés à part, sur OVH ([6.1](006-01-preparation-de-la-v1.md), [6.3](006-03-procedure-de-retour-arriere.md)), et ajoutés aux totaux.
