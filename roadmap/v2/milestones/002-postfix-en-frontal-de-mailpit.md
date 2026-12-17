# Jalon 2 — Postfix en frontal de Mailpit

> **Statut** : à faire · **Dépend de** : [Jalon 1 — Cadrage et fondations](001-cadrage-et-fondations.md) (étapes [1.1](001-01-decisions-architecture.md), [1.2](001-02-essais-de-faisabilite.md), [1.7](001-07-strategie-de-bascule-et-communication.md) ; [1.5](001-05-corpus-mime-de-reference.md) pour 2.7) · **Taille** : L

[← Sommaire de la V2](../roadmap.md)

## Objectif

À la fin du jalon, Postfix (paquet de Debian 13) tient le port 25. Il livre chaque mail accepté à Mailpit, sur `127.0.0.1:1025`, par un transport dédié. Mailpit, le relais PHP et l'API PHP n'ont pas changé. Aucun mail ne peut sortir du serveur, ni par relais ouvert ni par rebond. Pendant 7 jours d'observation, on mesure : aucune ligne `status=bounced`, aucun mail `deferred` depuis plus d'1 h, des tests externes anti-relais et anti-rebond verts, et `bin/status.php` à 0/0. Le sous-domaine `preprod.test.mondomaine.fr` alimente une chaîne de préproduction séparée ([D28](001-01-decisions-architecture.md)).

## Contexte

C'est la première brique remplacée ([D1](001-01-decisions-architecture.md)). Aujourd'hui, Mailpit écoute lui-même sur le port 25 ([Partie 1](../../../docs/mailpit/01-podman.md)). Il refuse pendant la session tout destinataire hors de `MP_SMTP_ALLOWED_RECIPIENTS`. Il ne relaie ni ne rebondit jamais ([docs/mailpit.md](../../../docs/mailpit.md) ; C-SMTP, DOM-04). Postfix, lui, sait relayer et générer des avis de non-remise. Le gros du jalon consiste donc à verrouiller ces deux capacités ([D8](001-01-decisions-architecture.md)), puis à prouver le verrou depuis l'intérieur et depuis Internet (risque 1 de l'inventaire Mailpit).

Placer Postfix d'abord ne change que l'entrée SMTP. Mailpit reste le filet : copie des mails, renvoi en retirant le tag `relayed`, compteurs de `status.php`. Le relais PHP et l'API ne voient presque rien changer : un en-tête `Received` de plus, une `size` un peu plus grande. Le jalon prépare aussi la suite :
- la bascule par domaine (`transport_maps`) ;
- le transport LMTP vers le relais Elixir ([8.1](008-01-transport-lmtp-et-file.md)) ;
- la chaîne de préproduction dont [3.9](003-09-release-proxy-tls-et-preproduction.md) a besoin.

Pendant tout le jalon, la production reste en V1. Tout est préparé et recetté sur un port d'essai, `2525`, tant que Mailpit garde le port 25. Le seul moment de bascule est [2.12](002-12-bascule-documentation-et-observation.md). Il suit les règles R1 à R11 de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Périmètre

**Inclus** :
- installation sans bascule, socle « rien ne sort » versionné dans `v2/postfix` ([D19](001-01-decisions-architecture.md)) ;
- domaines acceptés ([D20](001-01-decisions-architecture.md)) et code de rejet ;
- transport vers Mailpit, file et avis au postmaster ;
- STARTTLS avec le certificat Certbot existant ;
- limites et protections ([D29](001-01-decisions-architecture.md), [D30](001-01-decisions-architecture.md)) ;
- chaîne de préproduction ([D28](001-01-decisions-architecture.md)) ;
- corpus capturé à travers Postfix ;
- supervision de la file ;
- CI de la configuration ;
- recette, retour arrière, bascule, mise à jour de la doc V1 et observation.

**Exclu**, et où c'est traité :
- transport LMTP et relais Elixir : [Jalon 7](007-relais-elixir.md), [8.1](008-01-transport-lmtp-et-file.md) ;
- synchronisation automatique des domaines d'organisation : [8.6](008-06-domaines-synchronises.md) ;
- retrait de Mailpit, du relais PHP et de la copie TLS vers Mailpit : [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md) ;
- API de préproduction et démarrage du relais PHP de préproduction : [3.9](003-09-release-proxy-tls-et-preproduction.md) ;
- âge de la file affiché sur la page Statut : [7.9](007-09-ping-de-sante.md), [5.9](005-09-utilisateurs-et-page-statut.md) ;
- filtrage anti-spam et IPv6 : hors V2.0 ([D30](001-01-decisions-architecture.md)) ;
- tutoriel V2 complet : [9.1](009-01-tutoriel-d-installation-v2.md).

## Étapes

| Étape | Livrable | Dépend de |
|---|---|---|
| [2.1 — Installation et socle sans envoi](002-01-installation-et-socle-sans-envoi.md) | Paquet installé sans configuration Debian, gabarits `v2/postfix/main.cf` et `master.cf`, `render` et banc local, écoute sur le port d'essai `2525`, tout refusé, journal vérifié | 1.1, 1.2, 1.7 |
| [2.2 — Domaines acceptés](002-02-domaines-acceptes.md) | Tables `relay_domains` (base à un niveau + domaines externes), rejet `550` au `RCPT TO`, catch-all | 2.1 |
| [2.3 — Transport vers Mailpit et file](002-03-transport-vers-mailpit-et-file.md) | Service `mailpit` (`soft_bounce`, sans conversion), un seul message par mail, file de 7 jours, avis au postmaster, vidage au démarrage de Mailpit | 2.2 |
| [2.4 — TLS et Certbot](002-04-tls-et-certbot.md) | STARTTLS opportuniste, `Received` qui dit le chiffrement, hook Certbot qui sert Postfix et Mailpit | 2.1 |
| [2.5 — Limites et protections](002-05-limites-et-protections.md) | 50 Mo, `queue_minfree`, 1000 destinataires, VRFY et DSN coupés, preuve que Mailpit accepte tout ce que Postfix accepte | 2.3 |
| [2.6 — Chaîne de préproduction](002-06-chaine-de-preproduction.md) | `transport_maps` vers un Mailpit de préproduction (`127.0.0.1:1026`), relais PHP de préproduction installé, isolation testée | 2.2, 2.3 |
| [2.7 — Corpus à travers Postfix](002-07-corpus-a-travers-postfix.md) | `expected/postfix/` : octets livrés par Postfix et JSON du relais PHP, écarts EC-12 et EC-15 à EC-17 au registre | 2.3, 2.5, 1.5 |
| [2.8 — Supervision de la file](002-08-supervision-de-la-file.md) | Minuteur `amnesic-queue-check`, fichier JSON, alerte au-delà de 15 min, écart temporaire EC-23 au registre | 2.3, 2.6 |
| [2.9 — CI de la configuration Postfix](002-09-ci-de-la-configuration-postfix.md) | Job CI : `postfix check`, `postconf -n` comparé, scénarios `swaks` | 2.1 à 2.6, 2.8, 1.6 |
| [2.10 — Recette sur port d'essai](002-10-recette-sur-port-d-essai.md) | Parties 3 et 8 adaptées et tests de sécurité, depuis le serveur et depuis Internet | 2.4, 2.5, 2.6, 2.8, 2.9, 2.11 (répétition) |
| [2.11 — Procédure de retour arrière](002-11-procedure-de-retour-arriere.md) | Procédure écrite, répétée et chronométrée | 2.3, 2.4, 2.8, 2.9 |
| [2.12 — Bascule, documentation et observation](002-12-bascule-documentation-et-observation.md) | Postfix sur 25, Mailpit sur `127.0.0.1:1025`, doc V1 corrigée, 7 jours mesurés, communication | 2.7, 2.8, 2.10, 2.11 |

Une fois 2.1 faite, 2.4 peut avancer en parallèle de 2.2 et 2.3. Après 2.3, 2.5 et 2.6 avancent en parallèle ; 2.7 suit 2.5, et 2.8 suit 2.6. Le banc local (conteneurs Debian 13) naît en 2.1 et chaque étape y ajoute ses conteneurs ; 2.9 le branche en CI. La répétition de 2.11 est faite avant la clôture de 2.10. Sur le serveur, rien ne touche au port 25 avant 2.12.

## Critères de sortie

- [ ] Critères de sortie du jalon 2 dans [1.7](001-07-strategie-de-bascule-et-communication.md), mesurés pendant toute la fenêtre de 7 jours et notés dans le journal de bascule :
  - aucune ligne `status=bounced` (les lignes `relay=none` du courrier local du serveur sont comptées à part et expliquées une à une, [2.8](002-08-supervision-de-la-file.md)) ;
  - aucun mail `deferred` depuis plus d'1 h vers Mailpit ;
  - tests externes anti-relais ouvert et anti-rebond verts ;
  - `bin/status.php` à 0/0 ;
  - rapport de [2.7](002-07-corpus-a-travers-postfix.md) produit.
- [ ] `ss -ltnp` montre `master` sur `0.0.0.0:25`, Mailpit seulement sur `127.0.0.1:1025` et `127.0.0.1:8025`, et plus rien sur `2525`.
- [ ] Depuis Internet :
  - `swaks --to x@gmail.com` → `550` au `RCPT TO` ;
  - un domaine accepté → `250` ;
  - STARTTLS présente `CN=mail.mondomaine.fr` avec `Verify return code: 0 (ok)`.
- [ ] La CI de [2.9](002-09-ci-de-la-configuration-postfix.md) est verte sur `main`, comme les jobs V1 `api`, `relay` et `sdk`.
- [ ] Le retour arrière de [2.11](002-11-procedure-de-retour-arriere.md) a été répété avant la bascule, avec sa durée notée.
- [ ] Un renouvellement forcé du certificat a rechargé Postfix et copié le certificat pour Mailpit, sans coupure ([2.4](002-04-tls-et-certbot.md), [2.10](002-10-recette-sur-port-d-essai.md)).
- [ ] Le minuteur `amnesic-queue-check` est actif, et son alerte a été déclenchée une fois sur le banc ([2.8](002-08-supervision-de-la-file.md)).
- [ ] Un mail envoyé à `preprod.test.mondomaine.fr` depuis Internet arrive dans le Mailpit de préproduction, et pas dans celui de production ([2.6](002-06-chaine-de-preproduction.md)).
- [ ] Doc V1 et aide des gabarits PHP corrigées ([2.12](002-12-bascule-documentation-et-observation.md)) : plus aucune consigne ne parle de `MP_SMTP_ALLOWED_RECIPIENTS` ni du port 25 de Mailpit, sauf dans la procédure de retour arrière.
- [ ] Messages du jalon 2 de [1.7](001-07-strategie-de-bascule-et-communication.md) envoyés (annonce, rappel, début et fin du J0, bilan), et étiquette `v2-jalon-2` posée sur le commit déployé.

## Risques et parades

| Risque | Parade |
|---|---|
| Relais ouvert (le défaut Postfix contient `permit_mynetworks`) | `smtpd_relay_restrictions = reject_unauth_destination` seul, `default_transport` en `error`, clients `smtp`/`relay` retirés du `master.cf` ([2.1](002-01-installation-et-socle-sans-envoi.md)) ; tests externes ([2.10](002-10-recette-sur-port-d-essai.md)) |
| Rebond vers un expéditeur falsifié (backscatter) | `soft_bounce=yes` sur le transport `mailpit`, `delay_warning_time = 0h`, DSN coupé, rebonds sans issue ([2.3](002-03-transport-vers-mailpit-et-file.md), [2.5](002-05-limites-et-protections.md)) |
| Mailpit refuse ce que Postfix a accepté (regex divergente, taille, destinataires) | Regex retirée de Mailpit à la bascule, test aux limites ([2.5](002-05-limites-et-protections.md)) ; sinon le mail reste `deferred` et l'alerte de [2.8](002-08-supervision-de-la-file.md) sonne |
| Un mail à plus de 50 destinataires est découpé (Bcc partiel, doublons) | `mailpit_destination_recipient_limit = $smtpd_recipient_limit` ([2.3](002-03-transport-vers-mailpit-et-file.md)) |
| `Bcc`, `Return-Path` retirés, en-têtes ajoutés pour les clients locaux | `message_drop_headers = content-length, resent-bcc`, `local_header_rewrite_clients =` ([D11](001-01-decisions-architecture.md), [2.3](002-03-transport-vers-mailpit-et-file.md)) |
| `wait=60` du SDK dépassé après un redémarrage de Mailpit (essais toutes les 300 s par défaut) | Délais à 30 s, `postqueue -f` au démarrage de Mailpit ([2.3](002-03-transport-vers-mailpit-et-file.md)) |
| Mails de 8 Mo refusés par la limite par défaut (10 240 000 octets) | `message_size_limit = 52428800` ([2.5](002-05-limites-et-protections.md)) |
| Certificat non rechargé, ou certificat de Mailpit périmé après un retour arrière | Le hook copie toujours pour Mailpit et recharge Postfix, renouvellement forcé recetté ([2.4](002-04-tls-et-certbot.md)) |
| Postfix démarre avec la configuration Debian à l'installation, ou n'arrive pas à démarrer (port 25 pris) | debconf « No configuration », port d'essai ([2.1](002-01-installation-et-socle-sans-envoi.md)) |
| Journal des services chrootés perdu sans rsyslog | Vérifié en [2.1](002-01-installation-et-socle-sans-envoi.md) avant toute autre étape |
| Délais ou refus de mails légitimes (postscreen, DNSBL, HELO) | Aucun filtre ([D30](001-01-decisions-architecture.md), [2.5](002-05-limites-et-protections.md)) |
| `soft_bounce` global : refus en `4xx` au lieu de `5xx` | Réglage par service seulement ; `postconf soft_bounce` = `no` vérifié en CI ([2.9](002-09-ci-de-la-configuration-postfix.md)) |
| File expirée après 5 jours (défaut) pendant une longue panne | `maximal_queue_lifetime = 7d`, alerte à 15 min ([2.3](002-03-transport-vers-mailpit-et-file.md), [2.8](002-08-supervision-de-la-file.md)) |
| Défauts différents selon `compatibility_level` | Niveau fixé et `postconf -n` comparé en CI ([2.1](002-01-installation-et-socle-sans-envoi.md), [2.9](002-09-ci-de-la-configuration-postfix.md)) |
| Mise à jour automatique du paquet `postfix` pendant la fenêtre (nouveau `main.cf` proposé, redémarrage) | Paquet retenu (`apt-mark hold`) pendant les 7 jours (R6), `postconf -n` comparé après chaque mise à jour ([2.12](002-12-bascule-documentation-et-observation.md)) |
| Mails de préproduction mêlés à la production | Transport et réseau Podman séparés, isolation testée ([2.6](002-06-chaine-de-preproduction.md)) |

## Décisions

Décisions prises dans ce jalon :
- socle « rien ne sort » ([D8](001-01-decisions-architecture.md)) : [2.1](002-01-installation-et-socle-sans-envoi.md) ;
- base de domaines à un niveau en table `regexp:`, domaines externes en table indexée, code de rejet **550** comme la recette V1 ([D20](001-01-decisions-architecture.md)) : [2.2](002-02-domaines-acceptes.md) ;
- `MP_SMTP_ALLOWED_RECIPIENTS` retiré de Mailpit à la bascule, Postfix seul filtre : [2.2](002-02-domaines-acceptes.md), appliqué en [2.12](002-12-bascule-documentation-et-observation.md) ;
- `message_drop_headers = content-length, resent-bcc` (parité, [D11](001-01-decisions-architecture.md)), `soft_bounce` par service et gardé jusqu'à [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), puits des avis à `postmaster@test.mondomaine.fr` : [2.3](002-03-transport-vers-mailpit-et-file.md) ;
- hook Certbot qui garde son nom et sert les deux démons jusqu'au jalon 8 : [2.4](002-04-tls-et-certbot.md) ;
- sauvegarde du serveur de mails en deux archives, configuration et secrets chiffrés, sans aucun mail ([D26](001-01-decisions-architecture.md)) : [2.12](002-12-bascule-documentation-et-observation.md). Ses listes nomment le hook (`mailpit-cert-deploy.sh`) sans motif ; elles sont complétées en [8.1](008-01-transport-lmtp-et-file.md) et [8.6](008-06-domaines-synchronises.md), puis réduites en [8.5](008-05-retrait-de-mailpit-et-du-relais-php.md), qui renomme le hook `amnesic-cert-deploy.sh`.

Décisions encore ouvertes, avec l'essai qui les tranche :
- `compatibility_level`, nom de l'unité systemd (`postfix@-`, à vérifier, comme dans [1.7](001-07-strategie-de-bascule-et-communication.md)), journal des services chrootés : [2.1](002-01-installation-et-socle-sans-envoi.md) ;
- effet de `-o soft_bounce=yes` limité au service, sinon réglage global avec critère de retrait : [2.3](002-03-transport-vers-mailpit-et-file.md) ;
- limites propres à Mailpit (taille, `MP_SMTP_MAX_RECIPIENTS`, `SMTPUTF8`) sur la version épinglée : [2.3](002-03-transport-vers-mailpit-et-file.md), [2.5](002-05-limites-et-protections.md) ;
- `smtpd_forbid_bare_newline` et les mails à fins de ligne nues : [2.5](002-05-limites-et-protections.md), [2.7](002-07-corpus-a-travers-postfix.md).
