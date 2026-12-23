# Jalon 8 — Postfix : réception et livraison au relais

> **Statut** : à faire · **Dépend de** : [Jalon 2 — Machine à la maison](002-machine-a-la-maison.md) ([2.3](002-03-box-dns-et-resolution-locale.md), [2.4](002-04-serveur-postgresql.md), [2.6](002-06-preproduction-sur-la-machine.md)) ; [1.2](001-02-essais-de-faisabilite.md), [1.5](001-05-corpus-mime-de-reference.md) ; [4.10](004-10-vue-des-domaines-acceptes.md) pour le point 4 de 8.2 ; [Jalon 7 — Relais Elixir](007-relais-elixir.md) (relais du banc pour 8.3 et 8.9, relais de préproduction pour 8.6 et 8.7) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, Postfix (paquet de Debian 13, sur la machine à la maison, [D4](001-01-decisions-architecture.md)) est prêt à remplacer Mailpit. Il a :
- le socle « rien ne sort » ([D8](001-01-decisions-architecture.md)) ;
- les domaines acceptés lus dans PostgreSQL ([D20](001-01-decisions-architecture.md)) ;
- la livraison LMTP au relais Elixir, par socket Unix ([D7](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md)) ;
- TLS, limites, chaîne de préproduction, corpus, supervision et CI.

Il n'écoute que le port d'essai `2525`, tant que Mailpit tient le port 25. Il ne porte aucun trafic de production. C'est vérifiable : `postconf -n` de la machine est égal au gabarit `v2/postfix/`, la CI de [8.9](008-09-ci-de-la-configuration-postfix.md) est verte, et un mail envoyé depuis Internet au port d'essai pour `preprod.test.mondomaine.fr` arrive dans l'API de préproduction ([8.6](008-06-chaine-de-preproduction.md)).

## Contexte

Aujourd'hui, Mailpit écoute lui-même le port 25 ([Partie 1](../../../docs/mailpit/01-podman.md)), sur la machine depuis [2.2](002-02-reception-v1-sur-la-machine.md). Il refuse pendant la session tout destinataire hors de `MP_SMTP_ALLOWED_RECIPIENTS`. Il ne relaie ni ne rebondit jamais ([docs/mailpit.md](../../../docs/mailpit.md) ; C-SMTP, DOM-04). Postfix, lui, sait relayer et générer des avis de non-remise. Le gros du jalon consiste donc à verrouiller ces deux capacités ([D8](001-01-decisions-architecture.md)), puis à prouver le verrou depuis l'intérieur et depuis Internet (risque 1 de l'inventaire Mailpit).

Postfix ne se place jamais devant Mailpit ([D1](001-01-decisions-architecture.md)). Il remplace Mailpit en une seule bascule, avec le relais Elixir qui remplace le relais PHP : c'est le [jalon 9](009-bascule-de-la-reception.md). Ce jalon prépare tout sauf la bascule :
- Postfix est installé à côté de Mailpit, sur le port d'essai ;
- il ne livre qu'au relais Elixir, jamais à Mailpit : aucun transport `mailpit`. Seule exception, le transport de vidange de dernier recours, écrit dans la procédure de retour arrière de [9.2](009-02-procedure-de-retour-arriere.md) ;
- le relais de préproduction du [jalon 7](007-relais-elixir.md) reçoit `preprod.test.mondomaine.fr` ([D28](001-01-decisions-architecture.md), [8.6](008-06-chaine-de-preproduction.md)) ;
- le relais de production est installé mais reste arrêté jusqu'à la recette de [9.1](009-01-recette-de-bout-en-bout.md) ([7.11](007-11-installation-et-mise-en-service.md)).

Le jalon commence après le [jalon 2](002-machine-a-la-maison.md) (machine, box, PostgreSQL, préproduction V1) et avance en parallèle des jalons 3 à 7. Le point 4 de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) attend la vue de [4.10](004-10-vue-des-domaines-acceptes.md), sans retenir 8.3 ; 8.3 attend le relais du banc ; 8.6 et 8.7 attendent le relais de préproduction. Pendant tout le jalon, la production reste en V1 : Mailpit → relais PHP → API (PHP jusqu'à [6.5](006-05-bascule-de-production.md), Phoenix ensuite). Les règles R1 à R12 de [1.7](001-07-strategie-de-bascule-et-communication.md) s'appliquent dès qu'une étape touche la machine.

## Périmètre

**Inclus** :
- installation sans bascule, socle « rien ne sort » versionné dans `v2/postfix` ([D19](001-01-decisions-architecture.md)), journal, fragment de sauvegarde ([D26](001-01-decisions-architecture.md)) ;
- domaines acceptés : base statique et domaines des organisations lus dans PostgreSQL ([D20](001-01-decisions-architecture.md)), code de rejet ;
- transport LMTP vers le relais, file de Postfix, avis au postmaster ;
- STARTTLS avec le certificat Certbot de `mail.mondomaine.fr` ;
- limites et protections ([D29](001-01-decisions-architecture.md), [D30](001-01-decisions-architecture.md)) ;
- chaîne de préproduction Postfix → relais Elixir de préproduction → API de préproduction ([D28](001-01-decisions-architecture.md)) ;
- corpus capturé à travers Postfix, supervision de la file, CI de la configuration.

**Exclu**, et où c'est traité :
- code du relais (LMTP, file en PostgreSQL, analyse MIME, worker, commandes) : [Jalon 7](007-relais-elixir.md) ;
- vue `postfix_accepted_domains` et rôle `postfix` : [4.10](004-10-vue-des-domaines-acceptes.md), [2.4](002-04-serveur-postgresql.md) ;
- box et port `2525`, DNS, PostgreSQL, sauvegardes, chaîne V1 de préproduction : [Jalon 2](002-machine-a-la-maison.md) ;
- recette de bout en bout, retour arrière, bascule du port 25, observation, retrait de Mailpit et du relais PHP, documentation de la réception : [Jalon 9](009-bascule-de-la-reception.md) ;
- âge de la file sur la page Statut : [7.9](007-09-ping-de-sante.md), [5.9](005-09-page-statut.md) ;
- filtrage anti-spam et IPv6 : hors V2.0 ([D30](001-01-decisions-architecture.md)) ; tutoriel V2 complet : [10.1](010-01-tutoriel-d-installation-v2.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [8.1 — Installation et socle sans envoi](008-01-installation-et-socle-sans-envoi.md) | Paquet installé sans configuration Debian, gabarits `v2/postfix/main.cf` et `master.cf`, `render` et banc local, écoute sur le port d'essai `2525`, tout refusé, journal vérifié, fragment de sauvegarde | 1.1, 1.2, 1.7 ; 2.1, 2.2, 2.5 ; Mailpit épinglé par 1.5 |
| [8.2 — Domaines acceptés lus dans PostgreSQL](008-02-domaines-acceptes-lus-dans-postgresql.md) | Base statique `regexp:`, domaines des organisations par `proxy:pgsql:` sur la vue de 4.10, rejet `550` au `RCPT TO`, réponse temporaire si la base manque, EC-21 et EC-22 vérifiés | 8.1 ; pour le point 4 : 2.4, 4.10, E8 |
| [8.3 — Transport LMTP et file](008-03-transport-lmtp-et-file.md) | Services `amnesic` et `amnesic_preprod` (LMTP sur socket, `soft_bounce=yes`), une transaction par mail, file de 7 jours en tampon, vidage au démarrage du relais, avis au postmaster | 8.2 (points 1 à 3), E2, Jalon 7 (7.2, relais du banc du point 8 de 7.10 ; 7.11 pour la mise en place sur la machine) |
| [8.4 — TLS et Certbot](008-04-tls-et-certbot.md) | STARTTLS opportuniste, `Received` qui dit le chiffrement, crochet Certbot qui sert Postfix et Mailpit | 8.1 ; certificat de Mailpit depuis 2.2 |
| [8.5 — Limites et protections](008-05-limites-et-protections.md) | 50 Mo, `queue_minfree`, 1000 destinataires, VRFY et DSN coupés, preuve que le relais accepte tout ce que Postfix accepte | 8.3 |
| [8.6 — Chaîne de préproduction](008-06-chaine-de-preproduction.md) | `preprod.test.mondomaine.fr` → transport `amnesic_preprod` → relais Elixir de préproduction → API de préproduction, alimentée par le port d'essai ; isolation testée | 8.2, 8.3, 2.3 (port `2525`), 2.6, Jalon 7 (instance `amnesic-relay-preprod` de 7.11), API de préproduction de 3.9 |
| [8.7 — Corpus à travers Postfix](008-07-corpus-a-travers-postfix.md) | `expected/postfix/`, rapport de parité, écarts EC-12, EC-15 à EC-17 et EC-20 mesurés | 1.5, 8.3, 8.5, 8.6 pour le contrôle sur la machine, Jalon 7 (image du relais de préproduction, `mix relay.parity` de 7.10) |
| [8.8 — Supervision de la file](008-08-supervision-de-la-file.md) | Minuteur `amnesic-queue-check`, fichier `/run/amnesic/postfix-queue.json`, alerte poussée sur le téléphone au-delà de 15 min, script `comptage` des rebonds | 8.3, 8.6 ; lecteur du fichier en 7.9 |
| [8.9 — CI de la configuration Postfix](008-09-ci-de-la-configuration-postfix.md) | Job CI : `postfix check`, `postconf -n` comparé, scénarios `swaks` et LMTP | 8.1 à 8.8, 1.6, 7.10 (relais du banc, `FakeApi`, failpoints), 4.10 |

Une fois 8.1 faite, 8.4 avance en parallèle de 8.2 et 8.3. Après 8.3, 8.5 et 8.6 avancent en parallèle ; 8.7 suit 8.5 (et 8.6 pour son contrôle sur la machine), et 8.8 suit 8.6. Le banc local (conteneurs Debian 13) naît en 8.1 et chaque étape y ajoute ses conteneurs ; 8.9 le branche en CI. Sur la machine, rien ne touche au port 25 : la bascule est en [9.3](009-03-bascule-de-production.md). Le port `2525` n'est ouvert sur la box que pour les recettes de 8.6 et de [9.1](009-01-recette-de-bout-en-bout.md) ; il est fermé en [9.5](009-05-retrait-de-mailpit-et-du-relais-php.md) au plus tard ([2.3](002-03-box-dns-et-resolution-locale.md)).

## Critères de sortie

- [ ] `postconf -n` et `postconf -M` de la machine sont égaux au gabarit `v2/postfix/`. `relay_transport` vise le service `amnesic`, `transport_maps` ne contient que la ligne de préproduction ([8.6](008-06-chaine-de-preproduction.md)), et `postconf soft_bounce` répond `no`.
- [ ] `ss -ltnp` montre `master` sur `0.0.0.0:2525` seulement, et Mailpit toujours sur `0.0.0.0:25`, image épinglée ([D27](001-01-decisions-architecture.md)).
- [ ] Depuis Internet, pendant la recette de [8.6](008-06-chaine-de-preproduction.md) :
  - `swaks --to x@gmail.com` sur le port d'essai → `550` au `RCPT TO` ; un domaine accepté → `250` ;
  - STARTTLS présente `CN=mail.mondomaine.fr` avec `Verify return code: 0 (ok)` ;
  - aucune connexion sortante vers un port 25 (`tcpdump`).
- [ ] Aucune ligne `status=bounced` ou `status=expired` hors `relay=none` dans le journal de Postfix depuis [8.1](008-01-installation-et-socle-sans-envoi.md) ; chaque ligne `relay=none` est expliquée ([8.8](008-08-supervision-de-la-file.md)).
- [ ] Table de vérité de [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) jouée ; base indisponible → réponse temporaire, jamais de `5xx` ; EC-21 et EC-22 vérifiés sur le banc.
- [ ] Un mail envoyé depuis Internet à `preprod.test.mondomaine.fr` sur le port d'essai arrive dans l'API de préproduction par le relais `elixir-preprod`, et nulle part ailleurs ([8.6](008-06-chaine-de-preproduction.md)).
- [ ] Le rapport de [8.7](008-07-corpus-a-travers-postfix.md) est produit ; chaque écart expliqué renvoie au registre de [1.3](001-03-specification-du-contrat-v1.md).
- [ ] Le minuteur `amnesic-queue-check` est actif, et son alerte a été déclenchée une fois sur la machine : notification reçue sur le téléphone de l'exploitant ([8.8](008-08-supervision-de-la-file.md)).
- [ ] La CI de [8.9](008-09-ci-de-la-configuration-postfix.md) est verte sur `main`, comme les jobs V1 `api`, `relay` et `sdk`.
- [ ] Le crochet Certbot, relancé à la main, a rechargé Postfix et copié le certificat pour Mailpit ([8.4](008-04-tls-et-certbot.md)).
- [ ] Le fragment Postfix d'`amnesic-backup` est en place, sa restauration à blanc est essayée, et il ne contient aucun mail ni la file ([D26](001-01-decisions-architecture.md)).
- [ ] Aucun mail d'essai n'attend le relais de production : `postqueue -p` ne montre rien pour le transport `amnesic` ([8.3](008-03-transport-lmtp-et-file.md)).
- [ ] `v2/postfix/README.md` couvre installation, domaines, transport, TLS, limites et supervision.

## Risques et parades

| Risque | Parade |
|---|---|
| Relais ouvert (le défaut Postfix contient `permit_mynetworks`) | `smtpd_relay_restrictions = reject_unauth_destination` seul, `default_transport` en `error`, clients `smtp`/`relay` retirés du `master.cf` ([8.1](008-01-installation-et-socle-sans-envoi.md)) ; tests externes ([8.6](008-06-chaine-de-preproduction.md), [9.1](009-01-recette-de-bout-en-bout.md)) |
| Rebond vers un expéditeur falsifié (backscatter) | `soft_bounce=yes` sur les services `amnesic*`, `delay_warning_time = 0h`, DSN coupé, rebonds sans issue ([8.3](008-03-transport-lmtp-et-file.md), [8.5](008-05-limites-et-protections.md)) |
| PostgreSQL indisponible : domaines des organisations refusés en `5xx` | Base statique lue d'abord, réponse temporaire sinon, testée ([8.2](008-02-domaines-acceptes-lus-dans-postgresql.md), E8) |
| Mail découpé en plusieurs livraisons LMTP (50 destinataires par défaut) : Bcc partiel, doublons | `amnesic_destination_recipient_limit = $smtpd_recipient_limit`, test à 60 destinataires ([8.3](008-03-transport-lmtp-et-file.md)) |
| Socket injoignable depuis Postfix (chemin, droits, espace de noms de Podman) | Essai E2, test de droits, dossiers par `tmpfiles.d` ([8.3](008-03-transport-lmtp-et-file.md)) |
| Le relais refuse ce que Postfix a accepté (taille, destinataires) : mail retenu 7 jours | Limites du relais au-dessus de celles de Postfix, tests aux limites ([8.5](008-05-limites-et-protections.md)) ; alerte de [8.8](008-08-supervision-de-la-file.md) |
| `Bcc`, `Return-Path` retirés, en-têtes ajoutés pour les clients locaux | `message_drop_headers = content-length, resent-bcc`, `local_header_rewrite_clients =` ([D11](001-01-decisions-architecture.md), [8.3](008-03-transport-lmtp-et-file.md)) |
| `wait=60` du SDK dépassé après un redémarrage du relais (essais toutes les 300 s par défaut) | Délais à 30 s, `postqueue -f` au démarrage du relais ([8.3](008-03-transport-lmtp-et-file.md)) |
| Mails de 8 Mo refusés par la limite par défaut (10 240 000 octets) | `message_size_limit = 52428800` ([8.5](008-05-limites-et-protections.md)) |
| Certificat non rechargé, ou certificat de Mailpit périmé après un retour arrière | Le crochet recharge Postfix et copie toujours pour Mailpit ([8.4](008-04-tls-et-certbot.md)) ; renouvellement forcé en [9.1](009-01-recette-de-bout-en-bout.md) |
| Postfix démarre avec la configuration Debian, ou échoue (port 25 pris), journal des services chrootés perdu | debconf « No configuration », port d'essai, journal vérifié avant toute autre étape ([8.1](008-01-installation-et-socle-sans-envoi.md)) |
| `soft_bounce` global : refus en `4xx` au lieu de `5xx` | Réglage par service seulement ; `postconf soft_bounce` = `no` vérifié en CI ([8.9](008-09-ci-de-la-configuration-postfix.md)) |
| Défauts différents selon `compatibility_level` | Niveau fixé et `postconf -n` comparé en CI ([8.1](008-01-installation-et-socle-sans-envoi.md), [8.9](008-09-ci-de-la-configuration-postfix.md)) |
| Mails de préproduction mêlés à la production, ou préproduction qui affame la production | Transport et relais séparés, isolation testée ([8.6](008-06-chaine-de-preproduction.md)) ; concurrence bornée ([8.3](008-03-transport-lmtp-et-file.md)), `MemoryMax=` ([D28](001-01-decisions-architecture.md)) |
| Mails d'essai retenus pour le relais de production, livrés à l'API de production en 9.1 | Essais de production arrêtés au `RCPT TO` ; file du transport `amnesic` contrôlée vide à la clôture ([8.3](008-03-transport-lmtp-et-file.md)) |

## Décisions

**Appliquées**, sans être redéfinies ici : [D7](001-01-decisions-architecture.md), [D8](001-01-decisions-architecture.md), [D11](001-01-decisions-architecture.md), [D20](001-01-decisions-architecture.md), [D21](001-01-decisions-architecture.md), [D26](001-01-decisions-architecture.md), [D27](001-01-decisions-architecture.md), [D28](001-01-decisions-architecture.md), [D29](001-01-decisions-architecture.md) et [D30](001-01-decisions-architecture.md).

**Prises dans ce jalon** :
- socle « rien ne sort », port d'essai `2525` jusqu'à la bascule, fragment Postfix de la sauvegarde : [8.1](008-01-installation-et-socle-sans-envoi.md) ;
- base statique en table `regexp:` lue d'abord, domaines des organisations par `proxy:pgsql:`, code de rejet **550** comme la recette V1 : [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) ;
- `relay_transport` vers le service `amnesic` dès 8.3, un service LMTP et un sous-dossier de `private/` par instance du relais ; `message_drop_headers = content-length, resent-bcc` (parité, [D11](001-01-decisions-architecture.md)) ; `soft_bounce` par service ; puits des avis à `postmaster@test.mondomaine.fr` : [8.3](008-03-transport-lmtp-et-file.md) ;
- crochet Certbot qui garde son nom et sert Postfix et Mailpit jusqu'au retrait de Mailpit, qui le renomme `amnesic-cert-deploy.sh` ([9.5](009-05-retrait-de-mailpit-et-du-relais-php.md)) : [8.4](008-04-tls-et-certbot.md) ;
- 50 Mo, 1000 destinataires, 1 Gio d'espace libre au minimum : [8.5](008-05-limites-et-protections.md).

**Écartées** : Postfix en frontal de Mailpit ([D1](001-01-decisions-architecture.md), refusé par l'utilisateur) ; copie des domaines dans un fichier de Postfix tirée d'une route de l'API, et table `hash:` tenue à la main ([D20](001-01-decisions-architecture.md)).

**Encore ouvertes**, avec l'essai ou l'étape qui les tranche :
- `compatibility_level`, journal des services chrootés : [8.1](008-01-installation-et-socle-sans-envoi.md) ;
- syntaxe de la connexion `pgsql:`, effet de `max_use=1` et de `retry_interval`, latence : E8 de [1.2](001-02-essais-de-faisabilite.md), appliqué en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) ;
- forme du nexthop LMTP, droits de la socket, effet de `-o soft_bounce=yes` limité au service : E2, appliqué en [8.3](008-03-transport-lmtp-et-file.md) ;
- concurrence LMTP retenue : mesures de [7.2](007-02-serveur-lmtp.md) et rafale de [9.1](009-01-recette-de-bout-en-bout.md) ;
- `smtpd_forbid_bare_newline` et les mails à fins de ligne nues : [8.5](008-05-limites-et-protections.md), [8.7](008-07-corpus-a-travers-postfix.md).
