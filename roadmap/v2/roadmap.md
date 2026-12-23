# Roadmap V2 — Postfix, PostgreSQL, API Phoenix et relais Elixir

> **Statut** : à faire · Ce document est le sommaire de la V2. Chaque jalon a son fichier dans [`milestones/`](milestones/), et chaque étape le sien (`NNN-SS-….md`).

La V2 remplace les trois briques de la chaîne de réception, sans changer ce que voient les utilisateurs du Dashboard et du SDK [`amnesic-mail-sdk`](../../sdk/README.md). Une fois publiée, elle servira plusieurs centaines d'utilisateurs. Tout tourne sur une seule machine, à la maison :

| Brique V1 | Remplacée par | Achevé au |
|---|---|---|
| [Mailpit](../../docs/mailpit.md) (réception SMTP, stockage des mails, file du relais) | **Postfix** (réception SMTP) et **PostgreSQL** (file du relais, mails, pièces jointes, domaines acceptés) | [Jalon 9](milestones/009-bascule-de-la-reception.md) (Mailpit retiré) |
| [API PHP / Slim / MySQL](../../api/README.md) sur OVH Perso, et son Dashboard | **API Elixir + Phoenix** et **PostgreSQL**, sur la machine à la maison | [Jalon 6](milestones/006-bascule-de-l-api.md) |
| [Relais PHP](../../relay/README.md) (Mailpit → API) | **Relais Elixir** (Postfix → LMTP → file PostgreSQL → API) | [Jalon 9](milestones/009-bascule-de-la-reception.md) |

La V2 ne remplace pas la refonte décrite dans `docs/refonte/` (branche `claude/peaceful-ramanujan-y54mmy`) : ce sont deux parcours distincts. Les choix de la refonte (API PHP et MySQL gardées, envoi de mails par l'API, Rspamd, service public) ne s'appliquent pas ici, et ceux de la V2 ne la modifient pas.

## Principe : deux bascules, réversibles jusqu'à leur point de non-retour

Le contrat HTTP `/v1` de la V1 est **gelé** : celui entre le relais et l'API, et celui des routes développeurs qu'utilise le SDK. C'est la couture qui permet de changer l'API sans toucher à la réception, puis la réception sans toucher à l'API. Chaque bascule a sa préproduction, ses critères chiffrés et un retour arrière répété avant d'être utilisé.

```
Aujourd'hui  Internet ─25─► Mailpit ─webhook─► relais PHP ─HTTPS /v1─► API PHP (OVH Perso, MySQL)
Jalon 6      Internet ─25─► Mailpit ─webhook─► relais PHP ─HTTPS /v1─► API Phoenix (maison, PostgreSQL)
Jalon 9      Internet ─25─► Postfix ─LMTP─► relais Elixir (file PostgreSQL) ─HTTPS /v1─► API Phoenix   (Mailpit retiré)
```

- **L'API d'abord, la réception ensuite** ([D1](milestones/001-01-decisions-architecture.md)) : l'API Phoenix et PostgreSQL arrivent sur la machine au jalon 6, alimentés par Mailpit et le relais PHP, qui ne changent pas. Au jalon 9, Postfix et le relais Elixir remplacent ensemble Mailpit et le relais PHP, en une seule bascule. Postfix ne se place jamais devant Mailpit, et le relais Elixir n'est mis en production qu'une fois, contre Phoenix.
- **PostgreSQL garde tout** ([D5](milestones/001-01-decisions-architecture.md)) : les données de l'API, les mails et leurs pièces jointes ([D24](milestones/001-01-decisions-architecture.md)), la file du relais, qui sert aussi d'archive de rejeu ([D7](milestones/001-01-decisions-architecture.md)), et les domaines que Postfix accepte, lus directement dans la base de l'API ([D20](milestones/001-01-decisions-architecture.md)).
- **Une machine à la maison** ([D4](milestones/001-01-decisions-architecture.md), [jalon 2](milestones/002-machine-a-la-maison.md)) : derrière la box, avec les ports 25 et 443 redirigés, la préproduction sur la même machine et des sauvegardes de configuration envoyées hors de la maison. OVH Perso n'héberge plus rien à la fin du jalon 6.
- **Les développements avancent en parallèle** : le relais Elixir (jalon 7) et Postfix (jalon 8) se construisent pendant les jalons 3 à 6, en préproduction, sans trafic de production.
- **Aucun mail perdu, aucun rebond** : un mail n'est acquitté qu'une fois écrit durablement à l'étage suivant (file de Postfix, puis file PostgreSQL du relais avant le `250` LMTP, puis base de l'API) ; aucun étage interne ne répond `5xx` après acceptation par Postfix ; le serveur n'envoie jamais de mail vers Internet.
- **Trois points de non-retour** ([R9](milestones/001-07-strategie-de-bascule-et-communication.md)), chacun annoncé à J-7 et jamais pendant une fenêtre d'observation : retrait d'OVH Perso ([6.7](milestones/006-07-retrait-d-ovh.md)), retrait de Mailpit et du relais PHP ([9.5](milestones/009-05-retrait-de-mailpit-et-du-relais-php.md)), retrait du code V1 ([10.4](milestones/010-04-retrait-du-code-v1.md)).
- **L'interface vient après** : la V2 sort avec l'interface de la V1 (`v2.0.0`). La revue de l'interface et du parcours utilisateur est le [jalon 11](milestones/011-revue-de-l-interface-et-du-parcours-utilisateur.md).

## Décisions d'architecture

Les 30 décisions (D1 à D30) sont détaillées, avec leurs alternatives écartées, dans [1.1 — Décisions d'architecture](milestones/001-01-decisions-architecture.md). Les principales :

| Sujet | Décision |
|---|---|
| Ordre | L'API au jalon 6, puis la réception (Postfix et relais Elixir ensemble) au jalon 9 ; accord de l'utilisateur |
| Contrat | `/v1` gelé, sans extension ; écarts inévitables tenus dans un registre ([1.3](milestones/001-03-specification-du-contrat-v1.md)) ; SDK 0.1.0 et jetons `mpt_` existants inchangés |
| Hébergement | Une machine Debian 13 à la maison, derrière la box ; Podman Quadlet comme en V1 ; un seul nœud ; accord de l'utilisateur |
| Base | PostgreSQL pour tout : données reprises de MySQL, mails, pièces jointes, file du relais, domaines acceptés ; collation insensible à la casse et aux accents pour les seuls identifiants et noms uniques |
| Relais ↔ Postfix | LMTP sur socket Unix ; mail écrit dans la file PostgreSQL du relais avant le `250` ; jamais de `5xx` |
| Identité d'un mail | ID déterministe (empreinte du brut et des destinataires), `Created` strictement croissant à la milliseconde |
| Domaines acceptés | Domaine de test et un niveau de sous-domaine en table statique ; domaines déclarés par les organisations lus par Postfix dans PostgreSQL, pris en compte aussitôt |
| Dashboard | Rendu serveur Phoenix sans LiveView, CSP stricte, fonctionne sans JavaScript ; sessions côté serveur ; porté à parité, revu au jalon 11 |
| Sauvegardes | Configuration et secrets chiffrés, hors de la maison ; mails jamais sauvegardés |

## Jalons

| Jalon | Livrable | Dépend de |
|---|---|---|
| [1 — Cadrage et fondations](milestones/001-cadrage-et-fondations.md) | Décisions D1 à D30 écrites et validées, essais E1 à E8, contrat `/v1` écrit et vérifié par une suite 100 % verte contre l'API PHP, corpus MIME de référence, socle Elixir en CI, règles de bascule chiffrées | — |
| [2 — Machine à la maison](milestones/002-machine-a-la-maison.md) | Machine Debian 13 prête derrière la box : réception V1 dessus, ports et DNS, résolution locale, PostgreSQL avec toutes ses bases et tous ses rôles, sauvegardes hors de la maison restaurées deux fois sur une machine neuve, préproduction installée, comportement en coupure écrit | 1.1, 1.7 ; 1.2 pour 2.4, 1.5 pour 2.6, 1.6 pour la CI |
| [3 — API Phoenix : socle et données](milestones/003-api-phoenix-socle-et-donnees.md) | Application Phoenix en préproduction sur la machine : schéma PostgreSQL, pièces jointes en base, règles transverses du contrat, rétention, release, proxy et TLS ; routes métier en `501` | 1.1, 1.2, 1.3, 1.6 ; 2.3 à 2.6 pour 3.8 à 3.10 |
| [4 — API Phoenix : routes du relais et des développeurs](milestones/004-api-phoenix-routes.md) | Toutes les routes `/v1` du relais et des développeurs, vue des domaines acceptés lue par Postfix ; suite de contrat et tests du SDK verts contre Phoenix | 3.1 à 3.7 (3.9 pour 4.9, 4.11 et les essais en préproduction), 1.2 à 1.6 ; 2.4 pour 4.10, 2.6 pour 4.11 |
| [5 — Dashboard Phoenix](milestones/005-dashboard-phoenix.md) | Dashboard complet sous `/v1/app`, porté à parité de la V1, rendu serveur sans LiveView, sessions côté serveur, chaque test V1 porté en ExUnit | Jalon 3 ; 4.5, 4.6, 4.8 |
| [6 — Bascule de l'API vers Phoenix](milestones/006-bascule-de-l-api.md) | `api.mondomaine.fr` servi par Phoenix depuis la machine ; données reprises, pièces en base, jetons `mpt_` et mots de passe valides ; Mailpit et relais PHP inchangés ; OVH Perso retiré après 7 jours d'observation | Jalons 2, 4 et 5 ; 3.8, 3.10 |
| [7 — Relais Elixir](milestones/007-relais-elixir.md) | Release OTP du relais : serveur LMTP, file en PostgreSQL, worker vers `/v1`, archive et commandes, parité du corpus, tests de pannes ; développé en parallèle des jalons 3 à 6 | 1.2 à 1.6, 2.4 ; clos après 3.9, 4.11, 5.9 et 8.1 |
| [8 — Postfix : réception et livraison au relais](milestones/008-postfix-reception-et-livraison-au-relais.md) | Postfix prêt sur le port d'essai : rien ne sort, domaines lus dans PostgreSQL, livraison LMTP au relais, TLS, limites, chaîne de préproduction, corpus, supervision, CI ; aucun trafic de production | Jalon 2 ; 1.2, 1.5 ; 4.10 pour le point 4 de 8.2 ; jalon 7 pour 8.3, 8.6, 8.7 et 8.9 |
| [9 — Bascule de la réception](milestones/009-bascule-de-la-reception.md) | Postfix tient le port 25 et livre au relais Elixir ; Mailpit et le relais PHP vidés puis retirés après 7 jours d'observation ; documentation de la réception à jour | Jalon 6 clos ; jalons 7 et 8 |
| [10 — Documentation, retrait de la V1 et clôture](milestones/010-documentation-retrait-v1-et-cloture.md) | V2 rangée à la racine du dépôt, code PHP sous l'étiquette `v1-final`, tutoriel d'installation vérifié à blanc, SDK 0.1.1, étiquette `v2.0.0`, bilan | Jalons 6 et 9 |
| [11 — Revue de l'interface et du parcours utilisateur](milestones/011-revue-de-l-interface-et-du-parcours-utilisateur.md) | Parcours du Dashboard audités en production, améliorations validées puis mesurées, étiquette `v2.1.0` | Jalon 9 pour 11.1 ; jalon 10 |

Les dépendances fines (par étape) sont dans l'en-tête de chaque jalon. En résumé :

```
J1 ─┬─► J2 ───────────────────────────────┬─► J6 ─┐
    ├─► J3 ─► J4 ─► J5 ───────────────────┘       │
    ├─► J7  (en parallèle des jalons 3 à 6) ─┬────┼─► J9 ─► J10 ─► J11
    │                                        ▼    │
    └─► J8  (après J2, en parallèle) ─────────────┘
```

Le relais Elixir (jalon 7) se développe contre une fausse API, puis contre l'API Phoenix de préproduction. Son analyse MIME (7.4 et 7.5), premier risque du jalon, peut commencer dès que 1.5, 1.6 et l'essai E4 sont faits. Il ne se clôt qu'une fois l'API Phoenix de préproduction ([3.9](milestones/003-09-release-proxy-tls-et-preproduction.md)), le job de contrat contre Phoenix ([4.11](milestones/004-11-compatibilite-sdk-et-parite.md)), la page Statut par relais ([5.9](milestones/005-09-page-statut.md)) et le socle de Postfix ([8.1](milestones/008-01-installation-et-socle-sans-envoi.md)) disponibles. La flèche de J7 vers J8 rappelle que 8.3, 8.6, 8.7 et 8.9 attendent des étapes du jalon 7 : le relais du banc pour 8.3 et 8.9, le relais de préproduction pour 8.6 et 8.7. La parité du corpus à travers Postfix est un critère de [8.7](milestones/008-07-corpus-a-travers-postfix.md) seulement. Postfix (jalon 8) s'installe sur la machine dès le jalon 2 fini, sur le port d'essai `2525`, tant que Mailpit tient le port 25. La bascule de la réception (jalon 9) attend la clôture du jalon 6 : une seule fenêtre d'observation à la fois ([1.7](milestones/001-07-strategie-de-bascule-et-communication.md)).

## Étapes par jalon

### [Jalon 1 — Cadrage et fondations](milestones/001-cadrage-et-fondations.md)

| Étape | Taille |
|---|---|
| [1.1 — Décisions d'architecture](milestones/001-01-decisions-architecture.md) | M |
| [1.2 — Essais de faisabilité](milestones/001-02-essais-de-faisabilite.md) | M |
| [1.3 — Spécification du contrat V1](milestones/001-03-specification-du-contrat-v1.md) | L |
| [1.4 — Suite de contrat exécutable](milestones/001-04-suite-de-contrat-executable.md) | L |
| [1.5 — Corpus MIME de référence](milestones/001-05-corpus-mime-de-reference.md) | L |
| [1.6 — Socle Elixir et CI](milestones/001-06-socle-elixir-et-ci.md) | M |
| [1.7 — Stratégie de bascule et communication](milestones/001-07-strategie-de-bascule-et-communication.md) | M |

### [Jalon 2 — Machine à la maison](milestones/002-machine-a-la-maison.md)

| Étape | Taille |
|---|---|
| [2.1 — État des lieux et socle du serveur](milestones/002-01-etat-des-lieux-et-socle-du-serveur.md) | M |
| [2.2 — Réception V1 sur la machine](milestones/002-02-reception-v1-sur-la-machine.md) | S |
| [2.3 — Box, DNS et résolution locale](milestones/002-03-box-dns-et-resolution-locale.md) | M |
| [2.4 — Serveur PostgreSQL](milestones/002-04-serveur-postgresql.md) | L |
| [2.5 — Sauvegardes hors de la maison](milestones/002-05-sauvegardes-hors-de-la-maison.md) | M |
| [2.6 — Préproduction sur la machine](milestones/002-06-preproduction-sur-la-machine.md) | M |
| [2.7 — Supervision et coupures](milestones/002-07-supervision-et-coupures.md) | M |

### [Jalon 3 — API Phoenix : socle et données](milestones/003-api-phoenix-socle-et-donnees.md)

| Étape | Taille |
|---|---|
| [3.1 — Projet, configuration et journal](milestones/003-01-projet-configuration-et-journal.md) | M |
| [3.2 — HTTPS, en-têtes et IP cliente](milestones/003-02-https-en-tetes-et-ip-cliente.md) | M |
| [3.3 — Objets valeur et parseurs](milestones/003-03-objets-valeur-et-parseurs.md) | M |
| [3.4 — Schéma PostgreSQL](milestones/003-04-schema-postgresql.md) | L |
| [3.5 — Pièces jointes en PostgreSQL](milestones/003-05-pieces-jointes-en-postgresql.md) | M |
| [3.6 — Rétention et maintenance](milestones/003-06-retention-et-maintenance.md) | M |
| [3.7 — Commandes de release](milestones/003-07-commandes-de-release.md) | M |
| [3.8 — Base de l'API : sauvegarde et restauration](milestones/003-08-base-de-l-api-sauvegarde-et-restauration.md) | M |
| [3.9 — Release, proxy, TLS et préproduction](milestones/003-09-release-proxy-tls-et-preproduction.md) (à faire juste après 3.2) | L |
| [3.10 — Déploiement et instance de production](milestones/003-10-deploiement-et-instance-de-production.md) | M |

### [Jalon 4 — API Phoenix : routes du relais et des développeurs](milestones/004-api-phoenix-routes.md)

| Étape | Taille |
|---|---|
| [4.1 — Authentification du relais](milestones/004-01-authentification-du-relais.md) | L |
| [4.2 — Validation et limites de taille](milestones/004-02-validation-et-limites-de-taille.md) | L |
| [4.3 — Enregistrement idempotent](milestones/004-03-enregistrement-idempotent.md) | L |
| [4.4 — Réception des pièces](milestones/004-04-reception-des-pieces.md) | M |
| [4.5 — Ping de santé](milestones/004-05-ping-de-sante.md) | S |
| [4.6 — Jetons et portée](milestones/004-06-jetons-et-portee.md) | M |
| [4.7 — Limite de requêtes](milestones/004-07-limite-de-requetes.md) | M |
| [4.8 — Routes développeurs](milestones/004-08-routes-developpeurs.md) | L |
| [4.9 — Attente `wait` et `since`](milestones/004-09-attente-wait-et-since.md) | L |
| [4.10 — Vue des domaines acceptés](milestones/004-10-vue-des-domaines-acceptes.md) | S |
| [4.11 — Compatibilité SDK et parité](milestones/004-11-compatibilite-sdk-et-parite.md) | M |

### [Jalon 5 — Dashboard Phoenix](milestones/005-dashboard-phoenix.md)

| Étape | Taille |
|---|---|
| [5.1 — Gabarit, design system et sécurité](milestones/005-01-gabarit-design-system-et-securite.md) | M |
| [5.2 — Sessions, CSRF et flash](milestones/005-02-sessions-csrf-et-flash.md) | M |
| [5.3 — Droits et périmètre](milestones/005-03-droits-et-perimetre.md) | M |
| [5.4 — Connexion, inscription et mots de passe](milestones/005-04-connexion-inscription-et-mots-de-passe.md) | L |
| [5.5 — Accueil et mails](milestones/005-05-accueil-et-mails.md) | L |
| [5.6 — Organisations, domaines et membres](milestones/005-06-organisations-domaines-et-membres.md) | M |
| [5.7 — Équipes, listes et abonnements](milestones/005-07-equipes-listes-et-abonnements.md) | L |
| [5.8 — Jetons de liste](milestones/005-08-jetons-de-liste.md) | M |
| [5.9 — Page Statut](milestones/005-09-page-statut.md) | M |
| [5.10 — Documentation intégrée](milestones/005-10-documentation-integree.md) | M |
| [5.11 — Utilisateurs et bannissements](milestones/005-11-utilisateurs-et-bannissements.md) | M |

### [Jalon 6 — Bascule de l'API vers Phoenix](milestones/006-bascule-de-l-api.md)

| Étape | Taille |
|---|---|
| [6.1 — Préparation de la V1](milestones/006-01-preparation-de-la-v1.md) | M |
| [6.2 — Reprise des données](milestones/006-02-reprise-des-donnees.md) | L |
| [6.3 — Procédure de retour arrière](milestones/006-03-procedure-de-retour-arriere.md) | M |
| [6.4 — Recette de préproduction](milestones/006-04-recette-de-preproduction.md) | L |
| [6.5 — Bascule de production](milestones/006-05-bascule-de-production.md) | L |
| [6.6 — Documentation de l'API Phoenix](milestones/006-06-documentation-de-l-api-phoenix.md) | M |
| [6.7 — Retrait d'OVH](milestones/006-07-retrait-d-ovh.md) | S |

### [Jalon 7 — Relais Elixir](milestones/007-relais-elixir.md)

| Étape | Taille |
|---|---|
| [7.1 — Application, configuration et release](milestones/007-01-application-configuration-et-deploiement.md) | M |
| [7.2 — Serveur LMTP](milestones/007-02-serveur-lmtp.md) | M |
| [7.3 — File d'attente en PostgreSQL](milestones/007-03-file-d-attente-postgresql.md) | L |
| [7.4 — En-têtes, adresses et encodages](milestones/007-04-en-tetes-adresses-et-encodages.md) | L |
| [7.5 — Arbre MIME, pièces et aperçu](milestones/007-05-arbre-mime-pieces-et-apercu.md) | L |
| [7.6 — Worker et client de l'API](milestones/007-06-worker-et-client-api.md) | L |
| [7.7 — Troncature](milestones/007-07-troncature.md) | M |
| [7.8 — Refus, archive et commandes](milestones/007-08-refus-archive-et-commandes.md) | M |
| [7.9 — Ping de santé](milestones/007-09-ping-de-sante.md) | M |
| [7.10 — Tests et CI](milestones/007-10-tests-et-ci.md) | L |
| [7.11 — Installation et mise en service](milestones/007-11-installation-et-mise-en-service.md) | M |

### [Jalon 8 — Postfix : réception et livraison au relais](milestones/008-postfix-reception-et-livraison-au-relais.md)

| Étape | Taille |
|---|---|
| [8.1 — Installation et socle sans envoi](milestones/008-01-installation-et-socle-sans-envoi.md) | M |
| [8.2 — Domaines acceptés lus dans PostgreSQL](milestones/008-02-domaines-acceptes-lus-dans-postgresql.md) | M |
| [8.3 — Transport LMTP et file](milestones/008-03-transport-lmtp-et-file.md) | M |
| [8.4 — TLS et Certbot](milestones/008-04-tls-et-certbot.md) | S |
| [8.5 — Limites et protections](milestones/008-05-limites-et-protections.md) | M |
| [8.6 — Chaîne de préproduction](milestones/008-06-chaine-de-preproduction.md) | M |
| [8.7 — Corpus à travers Postfix](milestones/008-07-corpus-a-travers-postfix.md) | M |
| [8.8 — Supervision de la file](milestones/008-08-supervision-de-la-file.md) | S |
| [8.9 — CI de la configuration Postfix](milestones/008-09-ci-de-la-configuration-postfix.md) | M |

### [Jalon 9 — Bascule de la réception : Postfix et relais Elixir remplacent Mailpit](milestones/009-bascule-de-la-reception.md)

| Étape | Taille |
|---|---|
| [9.1 — Recette de bout en bout](milestones/009-01-recette-de-bout-en-bout.md) | L |
| [9.2 — Procédure de retour arrière](milestones/009-02-procedure-de-retour-arriere.md) | M |
| [9.3 — Bascule de production](milestones/009-03-bascule-de-production.md) | L |
| [9.4 — Observation et vidange de l'ancienne chaîne](milestones/009-04-observation-et-vidange.md) | M |
| [9.5 — Retrait de Mailpit et du relais PHP](milestones/009-05-retrait-de-mailpit-et-du-relais-php.md) | M |
| [9.6 — Documentation de la réception](milestones/009-06-documentation-de-la-reception.md) | M |

### [Jalon 10 — Documentation, retrait de la V1 et clôture](milestones/010-documentation-retrait-v1-et-cloture.md)

| Étape | Taille |
|---|---|
| [10.1 — Tutoriel d'installation V2](milestones/010-01-tutoriel-d-installation-v2.md) | L |
| [10.2 — README et documentation de référence](milestones/010-02-readme-et-documentation-de-reference.md) | M |
| [10.3 — SDK et utilisateurs](milestones/010-03-sdk-et-utilisateurs.md) | S |
| [10.4 — Retrait du code V1](milestones/010-04-retrait-du-code-v1.md) | M |
| [10.5 — Bilan et suites](milestones/010-05-bilan-et-suites.md) | S |

### [Jalon 11 — Revue de l'interface et du parcours utilisateur](milestones/011-revue-de-l-interface-et-du-parcours-utilisateur.md)

| Étape | Taille |
|---|---|
| [11.1 — Audit des parcours](milestones/011-01-audit-des-parcours.md) | L |
| [11.2 — Améliorations du parcours](milestones/011-02-ameliorations-du-parcours.md) | L |
| [11.3 — Vérification et mise en production](milestones/011-03-verification-et-mise-en-production.md) | M |

## Fin de la V2

La V2 est terminée (étiquette `v2.0.0`, [jalon 10](milestones/010-documentation-retrait-v1-et-cloture.md)) quand toutes ces conditions sont réunies :

- la production tourne sur la machine à la maison : Internet → Postfix → relais Elixir → API Phoenix, avec PostgreSQL ; Mailpit, le relais PHP, l'API PHP et l'hébergement OVH Perso sont retirés ;
- la suite de contrat ([1.4](milestones/001-04-suite-de-contrat-executable.md)) a été 100 % verte contre la production aux J0 de [6.5](milestones/006-05-bascule-de-production.md) et de [9.3](milestones/009-03-bascule-de-production.md), et l'est en CI sur le commit de `v2.0.0` ; la release est vérifiée en production par la sonde `swaks` et le script de rejeu de [9.1](milestones/009-01-recette-de-bout-en-bout.md) ([R7](milestones/001-07-strategie-de-bascule-et-communication.md)) ; le SDK 0.1.0 fonctionne sans changement ; les jetons `mpt_` et les mots de passe de la V1 restent valides ;
- les deux fenêtres d'observation (jalons 6 et 9) sont closes sans mail perdu ni rebond, mesures à l'appui ;
- chaque différence visible avec la V1 est inscrite au registre des écarts ([1.3](milestones/001-03-specification-du-contrat-v1.md)) et a été annoncée selon le plan de communication ([1.7](milestones/001-07-strategie-de-bascule-et-communication.md)) ;
- la restauration de la machine à partir des sauvegardes hors de la maison a été jouée sur une machine neuve ([2.5](milestones/002-05-sauvegardes-hors-de-la-maison.md)) ;
- le dépôt ne contient plus que la V2, et le tutoriel d'installation a été suivi à blanc sur un Debian 13 neuf.

La revue de l'interface et du parcours utilisateur ([jalon 11](milestones/011-revue-de-l-interface-et-du-parcours-utilisateur.md)) vient ensuite et se termine par l'étiquette `v2.1.0`.

## Ce qui attend une décision

L'utilisateur a tranché l'ordre des bascules ([D1](milestones/001-01-decisions-architecture.md)), l'hébergement sur une machine à la maison ([D4](milestones/001-01-decisions-architecture.md)) et le rôle de PostgreSQL, qui garde les mails, les pièces jointes et les domaines ([D5](milestones/001-01-decisions-architecture.md), [D7](milestones/001-01-decisions-architecture.md), [D20](milestones/001-01-decisions-architecture.md), [D24](milestones/001-01-decisions-architecture.md)). Il a aussi choisi de ne pas chiffrer le disque de la machine (D4). Il mène le projet seul ([R12](milestones/001-07-strategie-de-bascule-et-communication.md)) et fait les contrôles des fenêtres d'observation le soir, chez lui ([R4](milestones/001-07-strategie-de-bascule-et-communication.md)). Restent ouverts :

- **Décisions suspendues à un essai** (D5, D6, D7, D8, D12, D14, D17, D20, D21, D24) : leurs modalités sont confirmées ou amendées par les essais E1 à E8 sur Debian 13 ([1.2](milestones/001-02-essais-de-faisabilite.md)).
- **Faits qui peuvent changer D4**, contrôlés en premier, avant toute autre étape ([1.1](milestones/001-01-decisions-architecture.md), point 2) : IP publique fixe, pas de NAT partagé, port 25 entrant ouvert chez le fournisseur d'accès, matériel, endroit où tournent Mailpit et le relais PHP aujourd'hui. [2.3](milestones/002-03-box-dns-et-resolution-locale.md) rejoue ces contrôles et configure la box.
- **Autres faits de la machine**, relevés au début du jalon 2, avant tout déploiement : déménagement éventuel de Mailpit et du relais PHP ([2.2](milestones/002-02-reception-v1-sur-la-machine.md)), place disque pour PostgreSQL ([2.4](milestones/002-04-serveur-postgresql.md)), destination des sauvegardes hors de la maison ([2.5](milestones/002-05-sauvegardes-hors-de-la-maison.md)).
- **Quatre comportements de Mailpit** (`Message-ID` absent, `Return-Path`, tags des adresses `nom+tag@…`, en-têtes illisibles) : valeurs de la V2 proposées en [1.1](milestones/001-01-decisions-architecture.md) (D12) et au registre de [1.3](milestones/001-03-specification-du-contrat-v1.md) (EC-34 à EC-37), à trancher une par une. L'en-tête `Bcc` que Mailpit ajoute (EC-20) se tranche avec eux.
- **Améliorations de l'interface** : choisies avec l'utilisateur à partir de l'audit du [jalon 11](milestones/011-revue-de-l-interface-et-du-parcours-utilisateur.md).
- **Faits marqués « (à vérifier) »** dans les étapes : versions des paquets de Debian 13, options exactes de Postfix, de PostgreSQL, de Podman et des bibliothèques Elixir. Chacun est rattaché à l'essai, au banc ou à la recette qui le confirme.

## Lire la roadmap

- **Numérotation** : `NNN-….md` est un jalon, `NNN-SS-….md` une étape. Dans le texte, « 2.7 » désigne l'étape `002-07`.
- **Gabarits** : un jalon donne son objectif, son contexte, son périmètre, ses étapes, ses critères de sortie, ses risques et ses décisions. Une étape donne son objectif, l'existant V1, le travail, les comportements à préserver, les tests, les critères d'acceptation et les points d'attention.
- **Statut** : `à faire`, `en cours` ou `fait`, dans l'en-tête du sommaire et de chaque jalon. L'en-tête d'une étape donne son jalon, ses dépendances et sa taille. **Taille** : S, M ou L, une taille relative et non une durée. La roadmap ne donne pas de dates : l'ordre et les dépendances suffisent.
- **Renvois** : `D7` renvoie aux décisions de [1.1](milestones/001-01-decisions-architecture.md), `E3` aux essais de [1.2](milestones/001-02-essais-de-faisabilite.md), `EC-08` au registre des écarts de [1.3](milestones/001-03-specification-du-contrat-v1.md) (EC-01 à EC-37), `R4` aux règles de bascule de [1.7](milestones/001-07-strategie-de-bascule-et-communication.md). Les identifiants comme `MSG-14`, `DAT-CNX-01` ou « inventaire 04 » renvoient à l'[inventaire de la V1](inventaire/README.md).
- **Valeurs d'exemple** : `mondomaine.fr`, `test.mondomaine.fr`, `IP_DU_SERVEUR` (l'IP publique de la box), comme dans le [tutoriel V1](../../docs/mailpit.md). Aucun secret n'apparaît dans la roadmap.
- **« (à vérifier) »** signale un fait technique qui n'a pas pu être confirmé en rédigeant. Il faut le confirmer avant de s'en servir.
