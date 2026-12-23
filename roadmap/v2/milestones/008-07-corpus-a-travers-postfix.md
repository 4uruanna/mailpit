# Étape 8.7 — Corpus à travers Postfix

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [1.5 — Corpus MIME de référence](001-05-corpus-mime-de-reference.md), [8.3](008-03-transport-lmtp-et-file.md), [8.5](008-05-limites-et-protections.md) (gabarits de [8.1](008-01-installation-et-socle-sans-envoi.md) à [8.5](008-05-limites-et-protections.md)), [D27](001-01-decisions-architecture.md) ; [Jalon 7 — Relais Elixir](007-relais-elixir.md) (image du relais de préproduction, `mix relay.parity` de [7.10](007-10-tests-et-ci.md)) pour la parité du relais ; [8.6](008-06-chaine-de-preproduction.md) pour le contrôle sur la machine · **Taille** : M

## Objectif

Chaque cas du corpus de [1.5](001-05-corpus-mime-de-reference.md) a un dossier `expected/postfix/`. Il contient les octets exacts que Postfix livre en LMTP, capturés par un puits LMTP du banc et non par le relais, et le JSON que la chaîne V1 produit pour ces octets. Ces octets, « le brut tel que Postfix le livre », sont, après `message.eml`, la seconde entrée de l'oracle du relais Elixir ([7.4](007-04-en-tetes-adresses-et-encodages.md), [7.5](007-05-arbre-mime-pieces-et-apercu.md), [7.10](007-10-tests-et-ci.md)). Le JSON produit par le relais Elixir de préproduction sur ces octets est ensuite comparé au JSON Mailpit de référence. Un rapport de parité explique chaque différence et la rattache au registre des écarts de [1.3](001-03-specification-du-contrat-v1.md). Ce rapport est un critère de sortie du [jalon 8](008-postfix-reception-et-livraison-au-relais.md) et une condition du go du jalon 9 ([1.7](001-07-strategie-de-bascule-et-communication.md)).

## Existant V1

- **Chemin V1** : Internet → Mailpit sur le port 25, sans MTA devant ([Partie 1](../../../docs/mailpit/01-podman.md)). Mailpit ajoute lui-même des en-têtes au brut : `Received` (SMTP-04), `Return-Path`, `Message-ID` s'il manque, `Bcc` ([1.5](001-05-corpus-mime-de-reference.md)).
- **Corpus** ([1.5](001-05-corpus-mime-de-reference.md)) dans `v2/contract/corpus/`. Chaque cas `cases/NNN-slug/` a un `message.eml`, un `envelope.json` et un `expected/v1/` (`message.json`, `normalized.json`, `parts.json`, `verdict.json`). Le banc (`bench/capture`, `bench/inject`, `bench/recorder.php`) fait tourner Mailpit à l'empreinte épinglée et le vrai relais PHP par [`run-worker.php`](../../../relay/tests/Fixtures/run-worker.php). La fausse API d'enregistrement dérive de [`api-router.php`](../../../relay/tests/Fixtures/api-router.php).
- **Normaliseur** `tools/normalize` : `ID` → `"<ID>"`, `Created` → `"<CREATED>"`, `Received` de Mailpit → `"<RECEIVED-MAILPIT>"`, `Message-ID` généré par Mailpit → `"<MESSAGE-ID-MAILPIT>"`, `Date` absente → `"<DATE-MAILPIT>"`. Le manifeste note `raw_size` à côté du `Size`, et la longueur de chaque ajout de Mailpit. Le comparateur a l'option EC-20 de 1.5 (point 3).
- **Relais PHP** ([`Worker.php`](../../../relay/src/Worker.php)) : il recopie le JSON de Mailpit. `Size` compte le brut stocké par Mailpit, `ReturnPath` vient du `MAIL FROM` (de l'adresse du `From` pour `<>`), `Headers` contient les `Received` ajoutés par les serveurs et les ajouts de Mailpit (R-V2-CORPUS).
- **Registre** : EC-12 (`Received` de Postfix), EC-15 (`Content-Length`, `Resent-Bcc`), EC-16 (réponses de session) et EC-17 (`header_size_limit`) renvoient à cette étape pour leurs mesures ; EC-20 (`Received` et `Bcc` de Mailpit absents, `size` plus petit) aussi.

## Travail à réaliser

1. **Banc en mode capture** : celui de [8.1](008-01-installation-et-socle-sans-envoi.md) (`v2/postfix/banc/`, fichier Compose), complété en [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md) et [8.3](008-03-transport-lmtp-et-file.md), branché en CI par [8.9](008-09-ci-de-la-configuration-postfix.md). Lancé par `bench/capture --postfix` :
   - conteneur `postfix` : configuration rendue par `v2/postfix/render` à partir des gabarits de 8.1 à 8.5. Seules diffèrent les valeurs de `values/banc.env` (nom d'hôte, certificat autosigné, journal) ; la différence est listée dans le rapport ;
   - conteneur `puits-lmtp` (`bench/lmtp-sink`) à la place du relais, sur la socket `private/amnesic-relay/lmtp` du dossier partagé : `relay_transport` reste identique à la production ;
   - réseau du banc en `192.0.2.0/24` (plage de documentation) : les `Received` versionnés passent `tools/lint`.
2. **Puits LMTP** `bench/lmtp-sink` :
   - il répond à `LHLO` exactement comme le relais ([7.2](007-02-serveur-lmtp.md)) : `8BITMIME`, `SMTPUTF8`, `PIPELINING`, `ENHANCEDSTATUSCODES`, `XFORWARD`, ni `SIZE`, ni `DSN`. Sinon Postfix pourrait convertir le contenu, et les octets ne seraient plus ceux que reçoit le relais ;
   - il répond `250` à chaque destinataire après `DATA`, et enregistre `MAIL FROM`, les `RCPT TO`, le nombre de transactions, les attributs `XFORWARD` (contrôle de [8.3](008-03-transport-lmtp-et-file.md), non comparés) et les données dé-bourrées (points de début de ligne) ;
   - un test compare sa réponse à `LHLO` à celle de l'image du relais : toute différence fait échouer la capture.
3. **Injection** par `bench/inject` ([1.5](001-05-corpus-mime-de-reference.md)) vers le port d'essai du conteneur `postfix` (`2525`, comme le gabarit), sans STARTTLS, depuis deux sources :
   - `exterieur` : un conteneur du banc (`192.0.2.20`), hors `mynetworks`. C'est la source par défaut, pour tous les cas ;
   - `local` : `127.0.0.1` dans le conteneur `postfix`, pour les cas sensibles aux réécritures (sans `Message-ID`, sans `Date`, sans `From`, sans `To`, en-tête `Bcc`, `Return-Path` dans les données).
4. **Sortie** `cases/NNN-slug/expected/postfix/`, au format de `expected/v1/` :
   - `delivered.eml` : octets livrés par Postfix, CRLF conservés ; `delivered-envelope.json` : `mail_from`, `rcpt_to[]`, `transactions` ;
   - `message.json`, `normalized.json`, `parts.json`, `verdict.json`, `truncated-N.json` : JSON de la chaîne V1 pour ces octets. `delivered.eml` et son enveloppe sont rejoués par `bench/inject` sur le banc V1 de 1.5 (Mailpit épinglé, relais PHP, `recorder.php`). Une différence entre `expected/v1/` et `expected/postfix/` vient donc de Postfix seul, jamais du relais Elixir ;
   - `local/` pour la seconde source, quand elle est jouée. Un cas refusé par Postfix (au-delà de 50 Mo) n'a que `verdict.json`, avec la réponse de la session. Un cas que Mailpit refuse (point 2 de 1.5) garde `delivered.eml` et son enveloppe, sans JSON V1 : son attendu est `expected/v2/`.

   Les gros cas (`tools/generate`) ne versionnent que leurs empreintes.
5. **Normaliseur** : ajouter `<RECEIVED-POSTFIX>` pour la valeur du `Received` de Postfix, en gardant sa position. Ce `Received` contient l'ID de file, la date et l'IP du client. On ne touche ni à `Size` ni au reste ; le manifeste note la longueur en octets de ce `Received`, à côté de `raw_size`. Vérification calculée : `taille(delivered.eml) − taille(message.eml)` = longueur du `Received` de Postfix, moins la longueur des en-têtes retirés (`Content-Length`, `Resent-Bcc`) et de l'excédent jeté (EC-17), plus les `CR` ajoutés aux fins de ligne nues (à mesurer).
6. **Comparateur des chemins** `tools/compare-paths` : il compare `expected/v1/normalized.json` et `expected/postfix/normalized.json` champ par champ, puis `parts.json`. Chaque différence est rangée dans une classe connue (tableau ci-dessous). Une différence hors classe fait échouer le comparateur. Il gagne l'option EC-12 « autre Postfix », pour comparer un mail passé par le Postfix de la machine à la sortie du banc (point 11, [9.1](009-01-recette-de-bout-en-bout.md)) : les deux valeurs du `Received` de Postfix sont déjà normalisées, et `Size` ne peut différer que de l'écart entre leurs longueurs notées au manifeste.
7. **Parité du relais Elixir** : `mix relay.parity` de [7.10](007-10-tests-et-ci.md), avec l'image déployée en préproduction ([7.11](007-11-installation-et-mise-en-service.md)), sur `delivered.eml` et `delivered-envelope.json` de chaque cas, `FakeApi` réglée sur la valeur de production de `max_attachment_size` (manifeste de 1.5) :
   - comparaison avec la référence Mailpit `expected/v1/`, avec les options de [7.4](007-04-en-tetes-adresses-et-encodages.md) : ajouts de Mailpit retirés (option EC-20 : EC-20, EC-34, EC-35), `Received` de Postfix en plus (EC-12), `Size` attendu = taille de `delivered.eml` ; hors `ID` (EC-09) et `Created` (EC-10). Pour un cas que Mailpit refuse, la référence est `expected/v2/` (EC-14, EC-37). Les écarts admis de `test/parite/ecarts.exs` doivent correspondre, cas par cas, aux classes du comparateur des chemins (EC-15, EC-17), plus EC-14 ;
   - contrôle croisé : le même JSON, comparé à `expected/postfix/normalized.json` avec la seule option EC-20, n'a aucune différence, hors des cas que Mailpit refuse (EC-14, EC-37). Toute différence est une différence d'analyse du relais, à corriger en 7.4 ou 7.5.
8. **Rapport** `v2/contract/corpus/rapport-postfix.md`, généré. Il donne les versions (Mailpit, `postconf -d mail_version`, empreinte des gabarits `v2/postfix`, version du relais), puis :
   - par classe de Postfix : nombre de cas, cas cités, numéro d'écart ; la liste des cas identiques aux champs normalisés près ;
   - pour le relais : cas identiques, écarts par numéro du registre, durée, mémoire maximale (repris de `parite-relais.md` de 7.10) ;
   - le contrôle sur la machine (point 11).
9. **Registre** `v2/contract/ecarts.md` ([1.3](001-03-specification-du-contrat-v1.md)) : compléter avec les valeurs mesurées EC-12 (`Received`), EC-15 (`Content-Length`, `Resent-Bcc`), EC-16 (réponses de session, dont le `552` des cas au-delà de 50 Mo), EC-17 (`header_size_limit`) et EC-20 (écart de `size`). Une classe observée hors de celles-ci prend le numéro libre suivant du registre (EC-38 et au-delà), « visible au jalon 9 ».
10. **Oracle** : documenter dans `v2/contract/corpus/README.md` que :
    - [7.4](007-04-en-tetes-adresses-et-encodages.md), [7.5](007-05-arbre-mime-pieces-et-apercu.md) et [7.10](007-10-tests-et-ci.md) prennent aussi `delivered.eml` et `delivered-envelope.json` comme entrée LMTP, et comparent leur sortie à `expected/v1/` avec les options du point 7 ;
    - [9.1](009-01-recette-de-bout-en-bout.md) rejoue `tools/compare-paths` sur la chaîne réelle, contre `expected/postfix/normalized.json`, avec la seule option EC-20 du contrôle croisé (point 7) et l'option EC-12 « autre Postfix » du point 6, pour le `Received` ajouté par le Postfix de la machine.
11. **Contrôle sur la machine**, après [8.6](008-06-chaine-de-preproduction.md) : les 20 cas du lot 1 sont envoyés par `bench/inject` au port d'essai, à une adresse dédiée de `preprod.test.mondomaine.fr`, puis lus dans l'API de préproduction par `GET /v1/messages/{id}`, avec un jeton de liste de préproduction. Les champs doivent être égaux à ceux de la parité du banc, hors champs normalisés et `Size` admis par l'option EC-12 « autre Postfix » (point 6) ; le `Bcc` attendu tient compte de l'adresse dédiée ([D11](001-01-decisions-architecture.md)). Les mails sont supprimés ensuite.
12. **CI** : le job `corpus` ([1.5](001-05-corpus-mime-de-reference.md), [1.6](001-06-socle-elixir-et-ci.md)) gagne l'étape `bench/capture --postfix`. Une étape interne la saute si ni `v2/postfix/**`, ni `v2/contract/corpus/**`, ni `relay/**` n'ont changé (règle de 1.6 : pas de filtre de chemins) ; sinon, elle refait une capture complète et attend « aucune différence après normalisation ». Les gros cas sont étiquetés lents. Toute montée de version de Mailpit ou du paquet Postfix impose une nouvelle capture des deux dossiers. Après le retrait du code V1 ([10.4](010-04-retrait-du-code-v1.md)), le banc V1 disparaît : seule la capture des octets par le puits reste, et le JSON V1 de `expected/postfix/` est figé.

### Classes de différences attendues

| Classe | Chemin direct (V1) | À travers Postfix | Réglage | Écart |
|---|---|---|---|---|
| `Received` de Postfix | absent | un de plus dans `Headers.Received`, `Size` plus grand | toujours | EC-12 |
| Ajouts de Mailpit (`Received`, `Bcc`, `Message-ID`, `Return-Path`) | présents, comptés dans `Size` | absents du brut que reçoit le relais | option EC-20 du comparateur (parité du relais, point 7) | EC-20, EC-34, EC-35 |
| `Received` du Postfix de la machine | — | autre valeur que celui du banc, `Size` décalé de l'écart de longueur | option EC-12 « autre Postfix » (point 11, [9.1](009-01-recette-de-bout-en-bout.md)) | EC-12 |
| En-tête `Bcc` | gardé dans `Headers` | gardé (absent de `message_drop_headers`) | [8.3](008-03-transport-lmtp-et-file.md), [D11](001-01-decisions-architecture.md) | aucun attendu |
| `Return-Path` dans les données | remplacé par Mailpit s'il diffère de l'enveloppe | gardé (à vérifier par le banc) | [8.3](008-03-transport-lmtp-et-file.md) | aucun attendu entre les deux chemins, qui passent par Mailpit ; EC-35 pour le relais |
| `Content-Length`, `Resent-Bcc` | présents si envoyés | retirés | `message_drop_headers` ([8.3](008-03-transport-lmtp-et-file.md)) | EC-15 |
| Champ d'en-tête de plus de 100 Kio | gardé entier | excédent jeté (à vérifier) | `header_size_limit` ([8.5](008-05-limites-et-protections.md)) | EC-17 |
| Mail au-delà de 50 Mo | `552 5.3.4` aussi en v1.35.1, aucune limite en v1.27.0 (constat de 1.5) | `552 5.3.4`, noté dans `verdict.json` | `message_size_limit` ([8.5](008-05-limites-et-protections.md)) | EC-16 |
| `Message-ID`, `Date`, `From` manquants | `Message-ID` généré par Mailpit, rien d'autre | rien d'ajouté, local compris | `local_header_rewrite_clients =` ([8.3](008-03-transport-lmtp-et-file.md)) | aucun attendu entre les deux chemins ; EC-34 pour le relais |
| Ligne de plus de 998 caractères, corps 8bit non déclaré | octets inchangés | octets inchangés | `lmtp_line_length_limit = 0`, `disable_mime_output_conversion = yes` ([8.3](008-03-transport-lmtp-et-file.md)) | aucun attendu |
| Fins de ligne nues (`LF` seul) | selon Mailpit | traitées comme `CRLF` (`smtpd_forbid_bare_newline`, à vérifier) | défaut gardé ([8.5](008-05-limites-et-protections.md)) | à mesurer ; EC-38 et au-delà s'il est visible |

## Comportements à préserver

| Comportement | V1 | À travers Postfix | Décision |
|---|---|---|---|
| Corps, pièces (`PartID`, taille, SHA-256), `Subject`, adresses | issus du brut reçu | identiques | à préserver ; un écart est un défaut à corriger en 8.3 ou 8.5 |
| `ReturnPath` | `MAIL FROM` ; adresse du `From` pour `MAIL FROM:<>` | `MAIL FROM` ; vide pour `<>` | EC-35, proposé, l'utilisateur tranche |
| 60 destinataires dont 10 en Bcc | un seul mail | une seule transaction LMTP, un seul mail | à préserver (limite de 8.3) |
| Même `.eml` envoyé deux fois | deux mails | deux mails, `Received` différents | à préserver (base de [D9](001-01-decisions-architecture.md)) |
| `Received`, `Size` | `Received` de Mailpit seul | celui de Postfix à la place | changement assumé, EC-12 et EC-20 |
| `Content-Length`, `Resent-Bcc` en en-tête | gardés | retirés | changement assumé, EC-15 |
| Source extérieure ou locale | même traitement (Mailpit ne réécrit pas) | même traitement | à préserver ; une différence est un défaut |

## Tests

- **Portés** : capture `expected/v1/` de 1.5 rejouée sans différence ; `tools/lint` sur les nouveaux fichiers.
- **Nouveaux** :
  - capture de tous les cas, deux fois de suite : aucune différence après normalisation ;
  - réponse `LHLO` du puits égale à celle du relais ; pour 5 cas, le brut gardé par le relais du banc (`amnesic-relay show <ID> --eml`, [7.8](007-08-refus-archive-et-commandes.md)) égale `delivered.eml`, hors valeur du `Received` de Postfix ;
  - sources `exterieur` et `local` : `normalized.json` identiques ;
  - cas « 60 destinataires dont 10 en Bcc » : `transactions = 1` ;
  - tests unitaires du normaliseur (`<RECEIVED-POSTFIX>` gardé à sa place, `Received` repliés sur plusieurs lignes) et du comparateur (une différence inventée fait échouer ; avec l'option EC-12 « autre Postfix », un `Size` décalé d'autre chose que l'écart des deux `Received` aussi).
- **Où** : localement par `bench/capture --postfix` ; en CI dans le job `corpus` (point 12) et, pour la parité du relais, dans `v2-relay-corpus` de 7.10 ; contrôle du point 11 à la main sur la machine.

## Critères d'acceptation

- [ ] `expected/postfix/` existe pour 100 % des cas (empreintes seules pour les gros cas) ; deux captures successives ne diffèrent pas après normalisation.
- [ ] Le comparateur des chemins ne trouve aucune différence hors classe ; corps et pièces identiques sur tous les cas ; sources `exterieur` et `local` identiques.
- [ ] Parité du relais Elixir sur les octets livrés par Postfix : 100 % des cas, aucun écart hors registre, contrôle croisé du point 7 sans différence, hors des cas que Mailpit refuse (EC-14, EC-37).
- [ ] `rapport-postfix.md` produit, avec les versions ; EC-12, EC-15, EC-16, EC-17 et EC-20 complétés avec les mesures ; toute autre classe a son numéro dans `ecarts.md`.
- [ ] `v2/contract/corpus/README.md` désigne `expected/postfix/` comme seconde entrée de l'oracle du relais.
- [ ] Contrôle du lot 1 sur la machine identique au banc, noté dans le rapport.
- [ ] Le job `corpus` est vert avec l'étape `--postfix`.

## Points d'attention

> ⚠️ Un puits qui n'annoncerait pas `8BITMIME` fausserait tout : Postfix peut alors convertir un corps 8bit en quoted-printable. Le réglage `disable_mime_output_conversion` l'interdit, mais il doit être prouvé par le banc, pas supposé.

- **Local part UTF-8** : il faut `SMTPUTF8` de bout en bout (`smtputf8_enable`, défaut sur Debian 13 à vérifier). Si Postfix refuse le cas, on corrige [8.3](008-03-transport-lmtp-et-file.md) (`smtputf8_enable = yes`) ou, à défaut, on inscrit un écart au registre de [1.3](001-03-specification-du-contrat-v1.md) (numéro libre, EC-38 et au-delà), annoncé au jalon 9 ; on ne retire pas le cas. Un domaine en UTF-8 est refusé comme par la regex de Mailpit (à vérifier ici, [8.2](008-02-domaines-acceptes-lus-dans-postgresql.md)).
- **Enveloppe des cas** : chaque `rcpt_to` doit viser un domaine accepté par le banc (base statique ou domaine déclaré dans la base du banc). Un cas qui en sort est corrigé dans 1.5, pas contourné ici.
- **Version du paquet** : le banc et la machine doivent avoir le même `mail_version`. [9.1](009-01-recette-de-bout-en-bout.md) le contrôle.
- **TLS** : le banc injecte sans STARTTLS. Avec TLS, `smtpd_tls_received_header` ([8.4](008-04-tls-et-certbot.md)) ne change que la valeur du `Received`, qui est normalisée.
- **Cas « près de 50 Mo »** : ils dépendent de `message_size_limit` ([8.5](008-05-limites-et-protections.md)). Un cas au-delà attend un `552` dans `verdict.json` (EC-16), pas un JSON.
- 🔒 Le contrôle du point 11 n'envoie que des cas anonymisés du corpus, jamais un mail réel.
