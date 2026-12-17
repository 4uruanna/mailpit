# Étape 2.7 — Corpus à travers Postfix

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [1.5](001-05-corpus-mime-de-reference.md), [2.3](002-03-transport-vers-mailpit-et-file.md), [2.5](002-05-limites-et-protections.md) (gabarits de [2.1](002-01-installation-et-socle-sans-envoi.md) à [2.5](002-05-limites-et-protections.md)), [D27](001-01-decisions-architecture.md) · **Taille** : M

## Objectif

Chaque cas du corpus de [1.5](001-05-corpus-mime-de-reference.md) a un dossier `expected/postfix/`. Il contient les octets exacts que Postfix livre à Mailpit et le JSON que le relais PHP envoie ensuite à l'API. Ces octets, « le brut tel que Postfix le livre », sont l'entrée de l'oracle du [jalon 7](007-relais-elixir.md). Un rapport compare les deux chemins (direct et à travers Postfix). Chaque différence y est expliquée et inscrite au registre des écarts de [1.3](001-03-specification-du-contrat-v1.md). Ce rapport est un critère de sortie du jalon 2.

## Existant V1

- **Chemin V1** : Internet → Mailpit sur le port 25, sans MTA devant. Le seul en-tête ajouté est le `Received` de Mailpit ([Partie 1](../../../docs/mailpit/01-podman.md)).
- **Corpus** ([1.5](001-05-corpus-mime-de-reference.md)) dans `v2/contract/corpus/`. Chaque cas `cases/NNN-slug/` a un `message.eml`, un `envelope.json` et un `expected/v1/` (`message.json`, `normalized.json`, `parts.json`, `verdict.json`). Le banc (`bench/capture`, `bench/inject`, `bench/recorder.php`) fait tourner le vrai relais PHP par [`run-worker.php`](../../../relay/tests/Fixtures/run-worker.php). La fausse API d'enregistrement dérive de [`api-router.php`](../../../relay/tests/Fixtures/api-router.php).
- **Normaliseur** `tools/normalize` : `ID` → `"<ID>"`, `Created` → `"<CREATED>"`, `Received` de Mailpit → `"<RECEIVED-MAILPIT>"`. Le manifeste note `raw_size` à côté du `Size`.
- **Relais PHP** ([`Worker.php`](../../../relay/src/Worker.php)) : il recopie le JSON de Mailpit. `Size` compte le brut stocké par Mailpit, `ReturnPath` vient du `MAIL FROM`, `Headers` contient les `Received` ajoutés par les serveurs (R-V2-CORPUS).
- **Registre** : EC-12 (« En-tête `Received` de Postfix : ajouté dans `headers`, compté dans `size` ») renvoie déjà à cette étape.

## Travail à réaliser

1. **Banc Postfix + Mailpit** : celui de [2.1](002-01-installation-et-socle-sans-envoi.md) (`v2/postfix/banc/`, fichier Compose), complété en [2.3](002-03-transport-vers-mailpit-et-file.md) et branché en CI par [2.9](002-09-ci-de-la-configuration-postfix.md). Cette étape y ajoute le mode capture.
   - Conteneur `postfix` : image `debian:trixie` épinglée par empreinte, configuration rendue par `v2/postfix/render` à partir des gabarits de 2.1 à 2.5. Seules diffèrent les valeurs du fichier `values/banc.env` (nom d'hôte, certificat autosigné) ; la différence est listée dans le rapport.
   - Conteneur `mailpit` à l'empreinte du manifeste ([D27](001-01-decisions-architecture.md)), dans l'espace réseau du conteneur `postfix` (`network_mode: container:postfix`). Le `relay_transport` de 2.3 (`mailpit:[127.0.0.1]:1025`) reste donc identique à la production. En mode capture, Mailpit écoute sur `127.0.0.1:1027` (`MP_SMTP_BIND_ADDR`, nom à vérifier sur la version épinglée) et le tap prend le port 1025.
   - Réseau du banc en `192.0.2.0/24` (plage de documentation) : les `Received` versionnés passent `tools/lint`.
2. **Capture transparente** `bench/tap` entre Postfix et Mailpit.
   - C'est un relais TCP octet pour octet : Postfix parle à `127.0.0.1:1025`, le tap transmet à Mailpit sur `127.0.0.1:1027` et enregistre les deux sens.
   - Il ne répond rien lui-même. La réponse `EHLO` vue par Postfix est celle de Mailpit (`8BITMIME`, `SMTPUTF8`, `SIZE`…), sinon Postfix pourrait convertir le contenu.
   - Un analyseur extrait de la trace le `MAIL FROM`, les `RCPT TO`, le nombre de transactions et les données dé-bourrées (points de début de ligne).
   - Contrôle croisé : le brut lu dans Mailpit (`GET /api/v1/message/{ID}/raw`, route à vérifier), privé de son premier `Received`, doit être égal aux données capturées.
3. **Injection** par `bench/inject` (1.5) vers le conteneur `postfix`, port 25, sans STARTTLS, depuis deux sources :
   - `exterieur` : un conteneur du banc (`192.0.2.20`), hors `mynetworks`. C'est la source par défaut, pour tous les cas ;
   - `local` : `127.0.0.1` dans le conteneur `postfix`, pour les cas sensibles aux réécritures (sans `Message-ID`, sans `Date`, sans `From`, sans `To`, en-tête `Bcc`, `Return-Path` dans les données).
4. **Sortie** `cases/NNN-slug/expected/postfix/`, au format de `expected/v1/` :
   - `delivered.eml` : octets livrés par Postfix, CRLF conservés ;
   - `delivered-envelope.json` : `mail_from`, `rcpt_to[]`, `transactions` ;
   - `message.json`, `normalized.json`, `parts.json`, `verdict.json`, `truncated-N.json` ;
   - `local/` pour la seconde source, quand elle est jouée.

   Les gros cas (`tools/generate`) ne versionnent que leurs empreintes.
5. **Normaliseur** : ajouter `<RECEIVED-POSTFIX>` pour la valeur du `Received` de Postfix, en gardant sa position. Ce `Received` contient l'ID de file, la date et l'IP du client. On ne touche ni à `Size` ni au reste. Vérification calculée : `Size(postfix) - Size(v1)` = longueur du `Received` de Postfix, plus l'écart de longueur du `Received` de Mailpit (client `127.0.0.1` au lieu de l'injecteur), moins la longueur des en-têtes retirés (`Content-Length`, `Resent-Bcc`).
6. **Comparateur** `tools/compare-paths` : il compare `expected/v1/normalized.json` et `expected/postfix/normalized.json` champ par champ, puis `parts.json`. Chaque différence est rangée dans une classe connue (tableau ci-dessous). Une différence hors classe fait échouer le comparateur.
7. **Rapport** `v2/contract/corpus/rapport-postfix.md`, généré par le comparateur. Il donne les versions (Mailpit, `postconf -d mail_version`, empreinte des gabarits `v2/postfix`), puis, par classe, le nombre de cas, les cas cités et le numéro d'écart. Il donne aussi la liste des cas identiques aux champs normalisés près.
8. **Registre** `v2/contract/ecarts.md` ([1.3](001-03-specification-du-contrat-v1.md)) : compléter avec les valeurs mesurées EC-12 (`Received`), EC-15 (`Content-Length`, `Resent-Bcc`), EC-16 (réponses de session, dont le `552` des cas au-delà de 50 Mo) et EC-17 (`header_size_limit`). Une classe observée hors de ces quatre prend le numéro libre suivant du registre (EC-31 et au-delà), « visible au jalon 2 ».
9. **Oracle des jalons 7 et 8** : documenter dans `v2/contract/corpus/README.md` que :
   - [7.4](007-04-en-tetes-adresses-et-encodages.md), [7.5](007-05-arbre-mime-pieces-et-apercu.md) et [7.10](007-10-tests-et-ci.md) prennent `delivered.eml` + `delivered-envelope.json` comme entrée LMTP ;
   - ils comparent leur sortie à `expected/postfix/normalized.json`, hors `ID` ([D9](001-01-decisions-architecture.md), EC-09) et `Created` ([D10](001-01-decisions-architecture.md), EC-10). Cela ne suffit pas : l'oracle contient le `Received` de Mailpit, que le relais Elixir ne voit jamais. Ils activent donc l'option du comparateur de [1.5](001-05-corpus-mime-de-reference.md) qui retire `<RECEIVED-MAILPIT>` des en-têtes attendus et prend `Size` = taille de `delivered.eml` (EC-20) ;
   - [8.3](008-03-recette-de-bout-en-bout.md) rejoue le même comparateur, avec la même option, sur la chaîne réelle.
10. **CI** : le job `corpus` ([1.5](001-05-corpus-mime-de-reference.md), [1.6](001-06-socle-elixir-et-ci.md)) gagne l'étape `bench/capture --postfix`. Elle relance une capture complète quand `v2/postfix/**`, `v2/contract/corpus/**` ou `relay/**` change, et attend « aucune différence après normalisation ». Les gros cas sont étiquetés lents. Toute montée de version de Mailpit ou du paquet Postfix avant le palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md) impose une nouvelle capture des deux dossiers. Au palier 3, le gabarit ne vise plus Mailpit : l'étape `bench/capture --postfix` est retirée du job `corpus` et `expected/postfix/` est figé. Les conteneurs Mailpit du banc restent pour la capture directe de [1.5](001-05-corpus-mime-de-reference.md) jusqu'à [9.4](009-04-retrait-du-code-v1.md).

### Classes de différences attendues

| Classe | Chemin direct (V1) | À travers Postfix | Réglage | Écart |
|---|---|---|---|---|
| `Received` de Postfix | absent | un de plus dans `Headers.Received`, `Size` plus grand | toujours | EC-12 |
| En-tête `Bcc` | gardé dans `Headers` | gardé (absent de `message_drop_headers`) | [2.3](002-03-transport-vers-mailpit-et-file.md), [D11](001-01-decisions-architecture.md) | aucun attendu |
| `Return-Path` dans les données | présent si envoyé (constat 1.5) | gardé (absent de `message_drop_headers`, à vérifier par le banc) | [2.3](002-03-transport-vers-mailpit-et-file.md) | aucun attendu |
| `Content-Length`, `Resent-Bcc` | présents si envoyés | retirés | `message_drop_headers` ([2.3](002-03-transport-vers-mailpit-et-file.md)) | EC-15 |
| Champ d'en-tête de plus de 100 Kio | gardé entier | excédent jeté (à vérifier) | `header_size_limit` ([2.5](002-05-limites-et-protections.md)) | EC-17 |
| Mail au-delà de 50 Mo | selon le constat de 1.5 | `552 5.3.4`, noté dans `verdict.json` | `message_size_limit` ([2.5](002-05-limites-et-protections.md)) | EC-16 |
| `Message-ID`, `Date`, `From` manquants | comme constaté en 1.5 | rien d'ajouté, local compris | `local_header_rewrite_clients =` | aucun attendu |
| Ligne de plus de 998 caractères, corps 8bit non déclaré | octets inchangés | octets inchangés | `smtp_line_length_limit = 0`, `disable_mime_output_conversion = yes` (2.3) | aucun attendu |

## Comportements à préserver

| Comportement | V1 | Jalon 2 | Décision |
|---|---|---|---|
| Corps, pièces (`PartID`, taille, SHA-256), `Subject`, adresses | issus du brut reçu | identiques | à préserver ; écart = défaut à corriger dans 2.3 ou 2.5 |
| `ReturnPath` | `MAIL FROM`, vide pour `MAIL FROM:<>` | identique | à préserver |
| 60 destinataires dont 10 en Bcc | un seul mail | un seul mail, une seule transaction | à préserver (limite de 2.3) |
| Même `.eml` envoyé deux fois | deux mails | deux mails, `Received` différents | à préserver (base de [D9](001-01-decisions-architecture.md)) |
| `Received`, `Size` | `Received` de Mailpit seul | plus celui de Postfix | changement assumé, EC-12 |
| `Bcc`, `Return-Path` en en-tête | gardés | gardés ([2.3](002-03-transport-vers-mailpit-et-file.md)) | à préserver |
| `Content-Length`, `Resent-Bcc` en en-tête | gardés | retirés ([2.3](002-03-transport-vers-mailpit-et-file.md)) | changement assumé, EC-15 |
| Source extérieure ou locale | même traitement (Mailpit ne réécrit pas) | même traitement | à préserver ; une différence est un défaut |

## Tests

- **Portés** : capture `expected/v1/` de 1.5 rejouée sans différence (le banc direct reste en place) ; `tools/lint` sur les nouveaux fichiers.
- **Nouveaux** :
  - capture à travers Postfix de tous les cas, deux fois de suite : aucune différence après normalisation ;
  - contrôle croisé tap / brut de Mailpit pour chaque cas ;
  - sources `exterieur` et `local` : `normalized.json` identiques ;
  - cas « 60 destinataires dont 10 en Bcc » : `transactions = 1`, un seul `ID` ;
  - tests unitaires du normaliseur (`<RECEIVED-POSTFIX>` gardé à sa place, `Received` repliés sur plusieurs lignes) et du comparateur (une différence inventée fait échouer).
- **Où** : localement par `bench/capture --postfix` ; en CI dans le job `corpus`, jusqu'au palier 3 de [8.2](008-02-bascule-progressive-par-domaine.md) (point 10).

## Critères d'acceptation

- [ ] `expected/postfix/` existe pour 100 % des cas (empreintes seules pour les gros cas).
- [ ] Deux captures successives ne diffèrent pas après normalisation.
- [ ] Le comparateur ne trouve aucune différence hors classe ; corps et pièces sont identiques sur tous les cas.
- [ ] Les sources `exterieur` et `local` donnent le même `normalized.json`.
- [ ] `rapport-postfix.md` est produit, avec les versions. EC-12, EC-15, EC-16 et EC-17 sont complétés avec les mesures ; toute autre classe observée a son numéro dans `ecarts.md`.
- [ ] `v2/contract/corpus/README.md` désigne `expected/postfix/` comme entrée de l'oracle des jalons 7 et 8.
- [ ] Le job `corpus` est vert avec l'étape `--postfix`.

## Points d'attention

> ⚠️ Un tap qui répondrait lui-même à `EHLO` fausserait tout. Sans `8BITMIME` annoncé, Postfix peut convertir un corps 8bit en quoted-printable. Le réglage `disable_mime_output_conversion` l'interdit, mais il doit être prouvé par le banc, pas supposé.

- **Local part UTF-8** : il faut `SMTPUTF8` de bout en bout (`smtputf8_enable`, valeur par défaut sur Debian 13 à vérifier). Si Postfix refuse le cas, on corrige [2.3](002-03-transport-vers-mailpit-et-file.md) (point 4) ou on inscrit l'écart conditionnel de 2.3 (numéro libre suivant, EC-31 et au-delà) ; on ne retire pas le cas.
- **LMTP au jalon 8** : le client `lmtp` de Postfix partage le code du client `smtp`. Les mêmes réglages (pas de conversion, pas de coupure de lignes) doivent figurer sur le service de [8.1](008-01-transport-lmtp-et-file.md), avec le préfixe `lmtp_` : `-o lmtp_line_length_limit=0` ; `disable_mime_output_conversion` n'a pas de préfixe. Sinon `delivered.eml` ne représente plus ce que reçoit le relais Elixir.
- **Version du paquet** : le banc et le serveur doivent avoir le même `mail_version`. [2.10](002-10-recette-sur-port-d-essai.md) le contrôle.
- **TLS** : le banc injecte sans STARTTLS. Avec TLS, `smtpd_tls_received_header` ([2.4](002-04-tls-et-certbot.md)) change seulement la valeur du `Received`, qui est normalisée.
- **Cas « près de 50 Mo »** : ils dépendent de `message_size_limit` ([2.5](002-05-limites-et-protections.md)). Un cas au-delà de la limite attend un `552` noté dans `verdict.json` (EC-16), pas un JSON.
