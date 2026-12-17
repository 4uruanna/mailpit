# Étape 2.5 — Limites et protections

> **Jalon** : [Jalon 2 — Postfix en frontal de Mailpit](002-postfix-en-frontal-de-mailpit.md) · **Dépend de** : [2.3 — Transport vers Mailpit et file](002-03-transport-vers-mailpit-et-file.md) · **Taille** : M

## Objectif

Postfix applique des limites explicites :
- 50 Mo par mail ([D29](001-01-decisions-architecture.md)) ;
- 1000 destinataires ;
- 1 Gio d'espace libre au minimum.

Tout dépassement est refusé pendant la session SMTP. Postfix n'ajoute que les protections de [D30](001-01-decisions-architecture.md) : aucun filtre ne retarde ni ne refuse un mail de test légitime. Un test aux limites prouve que Mailpit accepte tout ce que Postfix accepte. C'est la condition pour qu'aucun mail accepté ne reste bloqué en file à cause de `soft_bounce` ([2.3](002-03-transport-vers-mailpit-et-file.md)).

## Existant V1

- **Taille** (SMTP-06) :
  - aucune limite n'est configurée dans Mailpit, et sa limite par défaut éventuelle n'est pas connue ;
  - la recette accepte un mail de 8,2 Mo, avec une pièce de 6 000 000 octets ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md), 4.3) ;
  - les vraies limites sont dans l'API : `max_body_size` et `max_attachment_size` valent `8 * 1024 * 1024` par défaut ([`config.example.php`](../../../api/config.example.php)). Au-delà, le relais envoie une version tronquée, et la pièce est marquée `too_large` ([relay/README.md, « Mails trop volumineux »](../../../relay/README.md#mails-trop-volumineux)) ;
  - la production règle `max_attachment_size` plus bas que ce défaut (pièce de 6 000 000 octets `too_large` dans la recette) : sa valeur réelle est relevée en [1.5](001-05-corpus-mime-de-reference.md) (relevé de production).
- **Destinataires** : rien n'est configuré. Mailpit applique `MP_SMTP_MAX_RECIPIENTS`, qui vaudrait 100 (à vérifier) ; [2.3](002-03-transport-vers-mailpit-et-file.md) le porte à 1000 (SMTP-07).
- **Filtres** : aucun. Pas de contrôle du HELO, pas de liste noire DNS, pas de délai d'accueil (risque 7 de l'inventaire Mailpit). Les expéditeurs de test (CI, machines sans DNS inverse) passent tous.
- **Rafale** : 10 mails d'affilée, sans perte (Partie 8, 4.4).
- **Disque** : le volume `mailpit-data` ([Partie 5, « Données et sauvegardes »](../../../docs/mailpit/05-maintenance.md)). La réponse de Mailpit quand le disque est plein n'est pas documentée.
- **`VRFY` et `DSN`** : réponses de Mailpit non documentées (à relever avec `swaks --quit-after EHLO` sur le port 25).

## Travail à réaliser

1. **Taille** (`v2/postfix/main.cf`) :
   ```ini
   message_size_limit = 52428800
   mailbox_size_limit = 0
   virtual_mailbox_limit = 0
   ```
   - Le EHLO annonce `SIZE 52428800`. Au-delà, le refus tombe pendant la session, avec deux textes (à vérifier sur le banc) :
     - au `MAIL FROM`, si l'expéditeur annonce sa taille (`SIZE=`) : `552 5.3.4 Message size exceeds fixed limit` ;
     - sinon après `DATA` : `552 5.3.4 Error: message file too big`.
   - Il n'y a jamais de rebond.
   - Les deux autres limites sont mises à 0 : leurs défauts (51 200 000 octets pour `mailbox_size_limit`) sont plus petits que `message_size_limit`, ce que Postfix refuse au démarrage des agents locaux (à vérifier).
   - Côté Mailpit, on se fie à son annonce `SIZE`, relevée en [2.3](002-03-transport-vers-mailpit-et-file.md), point 4 :
     - absente ou d'au moins 52 428 800 : rien à faire ;
     - plus petite : on relève la limite de Mailpit si une option le permet (à vérifier sur la version épinglée). Sinon, on abaisse `message_size_limit` à la valeur de Mailpit et on amende [D29](001-01-decisions-architecture.md). Sans cela, le client `smtp` de Postfix refuserait de livrer, et le mail resterait 7 jours en file.
2. **Espace libre** : `queue_minfree = 1073741824`.
   - Postfix refuse au `MAIL FROM` avec `452 4.3.1 Insufficient system storage` quand l'espace libre passe sous `queue_minfree`, ou ne laisse plus la place de la taille annoncée par `SIZE=` (règle exacte à vérifier). Au démarrage, il avertit si `queue_minfree` est inférieur à 1,5 × `message_size_limit` (75 Mo) : 1 Gio est largement au-dessus.
   - La file et le volume de Mailpit sont sans doute sur le même système de fichiers (`df /var/spool/postfix /var/lib/containers`, à vérifier). 1 Gio laisse de la place à la base SQLite de Mailpit.
   - [2.8](002-08-supervision-de-la-file.md) peut surveiller l'espace libre.
3. **Destinataires** : `smtpd_recipient_limit = 1000`, explicite même si c'est le défaut. Au 1001ᵉ, la réponse est `452 4.5.3 Error: too many recipients` : l'expéditeur envoie le reste dans une autre transaction. La valeur est alignée sur `mailpit_destination_recipient_limit` et `MP_SMTP_MAX_RECIPIENTS` ([2.3](002-03-transport-vers-mailpit-et-file.md)).
4. **Protections de [D30](001-01-decisions-architecture.md)** :
   ```ini
   disable_vrfy_command = yes
   smtpd_data_restrictions = reject_unauth_pipelining
   smtpd_discard_ehlo_keywords = dsn
   smtpd_helo_required = no
   smtpd_client_restrictions =
   smtpd_helo_restrictions =
   smtpd_sender_restrictions =
   ```
   - **`VRFY`** répond `502 5.5.1` : le serveur ne sert pas à vérifier des adresses.
   - **`reject_unauth_pipelining`** refuse les clients qui envoient leurs commandes en avance sans y être invités (logiciels d'envoi de spam). Postfix annonce `PIPELINING` : les vrais serveurs ne sont pas touchés.
   - **`DSN`** n'est plus annoncé : aucun expéditeur ne peut demander d'accusé de remise, qui partirait vers une adresse peut-être falsifiée. Un client qui envoie malgré tout `NOTIFY=`, `RET=` ou `ENVID=` devrait recevoir `555 5.5.4 Unsupported option` (à vérifier, test 1) : écart EC-16 du registre de [1.3](001-03-specification-du-contrat-v1.md), avec `VRFY` et les textes `552`.
   - Chaque session journalise `discarding EHLO keywords: DSN`. Le mot `silent-discard` supprimerait cette ligne, mais la valeur de [D30](001-01-decisions-architecture.md) est gardée : les filtres de [2.8](002-08-supervision-de-la-file.md) l'ignorent.
   - **Ce qui n'est pas mis en place** :
     - pas de ligne `postscreen` dans `master.cf`, ce qui évite le délai d'accueil d'environ 6 s ;
     - pas de `reject_rbl_client`, ni de `reject_unknown_*`, ni de liste grise, ni de contrôle SPF ou DKIM.
   - **anvil** reste aux défauts (relevés par `postconf -d | grep smtpd_client_`). Seule limite active : `smtpd_client_connection_count_limit = 50` connexions simultanées par IP cliente. Les limites de débit (`smtpd_client_connection_rate_limit`, `smtpd_client_message_rate_limit`, `smtpd_client_recipient_rate_limit`) valent 0. Une CI qui envoie beaucoup de mails n'est donc pas ralentie, sauf au-delà de 50 connexions simultanées depuis la même IP : la limite est écrite dans la section « Limites » du README.
5. **Autres défauts gardés, décision écrite** :
   - **`header_size_limit = 102400`** : la limite porte sur un même champ d'en-tête, lignes de suite comprises. Au-delà de 100 Kio, Postfix jette l'excédent de ce champ (à vérifier). Mailpit gardait tout. C'est l'écart EC-17 du registre de [1.3](001-03-specification-du-contrat-v1.md), et un cas est ajouté au corpus de [2.7](002-07-corpus-a-travers-postfix.md).
   - **`line_length_limit = 2048`** : les lignes plus longues sont découpées dans la file puis recollées à la livraison (à vérifier : test 6).
   - **`smtpd_forbid_bare_newline`** : défaut attendu `normalize` depuis Postfix 3.9 (à vérifier par `postconf -d`). Les lignes terminées par un `LF` seul sont acceptées et traitées comme `CRLF`, mais la fin de `DATA` exige `<CR><LF>.<CR><LF>`. Le défaut est gardé, car il protège contre la contrebande SMTP. Son effet sur les mails mal formés est mesuré en [2.7](002-07-corpus-a-travers-postfix.md).
   - **`soft_bounce`** n'est pas réglé globalement : `postconf soft_bounce` doit répondre `no`, sinon les refus de `smtpd` deviennent des `4xx` ([2.3](002-03-transport-vers-mailpit-et-file.md), point 6).
6. **Publication des limites** : section « Limites » de `v2/postfix/README.md`. La reprise dans la doc V1 et dans le message du jalon 2 ([1.7](001-07-strategie-de-bascule-et-communication.md)) se fait en [2.12](002-12-bascule-documentation-et-observation.md). La Documentation du Dashboard Phoenix est traitée en [5.10](005-10-documentation-integree.md).

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Mail de 8,2 Mo accepté (Partie 8, 4.3) | Accepté jusqu'à 50 Mo | — |
| Aucune limite de taille documentée (SMTP-06) | 50 Mo, `552 5.3.4` pendant la session | Oui, volontaire : message de [1.7](001-07-strategie-de-bascule-et-communication.md), EC-16 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| Limite de Mailpit (100 ?) non documentée (SMTP-07) | 1000, `452 4.5.3` au-delà | Volontaire, plus large |
| Aucun filtre HELO, DNS ou délai | Aucun ([D30](001-01-decisions-architecture.md)) | — |
| `VRFY`, `DSN` : comportement de Mailpit | `VRFY` refusé, `DSN` non annoncé | Oui, EC-16, communiqué ([1.7](001-07-strategie-de-bascule-et-communication.md)) |
| En-têtes sans limite connue | 100 Kio par champ, excédent jeté | Oui, EC-17 |
| Disque plein : erreur de Mailpit non documentée | `452 4.3.1` au `MAIL FROM`, l'expéditeur réessaie | Amélioration |

## Tests

Sur le banc de [2.1](002-01-installation-et-socle-sans-envoi.md) (Postfix et Mailpit épinglé en conteneurs), puis sur le serveur par le port 2525 pour les tests 1 à 3 :
1. **EHLO** : `SIZE 52428800`, `PIPELINING`, `8BITMIME`, `SMTPUTF8`, `ENHANCEDSTATUSCODES`, `STARTTLS` (après [2.4](002-04-tls-et-certbot.md)) ; ni `DSN`, ni `VRFY`. Ensuite, `VRFY root` → `502` ; `RCPT TO:<…> NOTIFY=NEVER` → code relevé (`555 5.5.4` attendu).
2. **Pièce de 8 Mio** (8 388 608 octets, environ 11 Mo encodée) : `250` de Postfix, `status=sent` vers Mailpit. Dans l'API, la comparaison est stricte (`size > max_attachment_size`, [`MessageRepository.php`](../../../api/src/Persistence/MessageRepository.php), ligne 154). L'attendu se calcule avec la valeur de production relevée en [1.5](001-05-corpus-mime-de-reference.md), pas avec le défaut de 8 Mio. D'après la recette V1 (Partie 8, 4.3), elle est sous 6 000 000 octets : la pièce est donc `too_large`. Valeur et résultat sont notés ensemble.
3. **Mail juste sous la limite** (52 000 000 octets) : `250`, livré à Mailpit (`status=sent`), version tronquée dans l'API. C'est la preuve que Mailpit accepte la taille maximale de Postfix.
4. **60 Mo** → `552 5.3.4` pendant la session ; `postqueue -p` vide ; rien dans Mailpit.
5. **Destinataires** (banc) : 1000 destinataires → un seul mail dans Mailpit ; 1001 → `452 4.5.3` pour le dernier. C'est la preuve de l'alignement avec `MP_SMTP_MAX_RECIPIENTS`.
6. **Ligne de 10 000 caractères**, envoyée par `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md) (jamais `swaks --data`) : SHA-256 du corps identique après Postfix et Mailpit (complète le test 2 de [2.3](002-03-transport-vers-mailpit-et-file.md), dont la ligne de 2000 caractères reste sous `line_length_limit`).
7. **`queue_minfree`** (banc) : valeur portée au-dessus de l'espace libre, puis `postfix reload` → `452 4.3.1` au `MAIL FROM` ; valeur rétablie.
8. **Pipelining sans invitation** (banc) : commandes envoyées d'un bloc avant la bannière (`printf … | nc`) → refus, avec la ligne `improper command pipelining` dans le journal.
9. **Pas de délai** : bannière `220` reçue en moins d'1 s ; `postconf -n | grep -E 'postscreen|rbl|soft_bounce'` ne renvoie rien.

Les tests 1, 4, 5, 7 et 9 entrent dans la CI de [2.9](002-09-ci-de-la-configuration-postfix.md). Les tests 2 et 4 sont refaits en [2.10](002-10-recette-sur-port-d-essai.md) depuis Internet.

## Critères d'acceptation

- [ ] Réglages des points 1 à 5 versionnés ; `postconf -n` égal au gabarit.
- [ ] Tests 1 à 9 verts, sorties notées ; limites réelles de Mailpit (taille, destinataires) relevées dans `v2/postfix/README.md`.
- [ ] Preuve écrite que Mailpit accepte tout ce que Postfix accepte (tests 3 et 5), ou [D29](001-01-decisions-architecture.md) amendée.
- [ ] Écarts inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md) : EC-16 (deux textes `552`, `VRFY`, `DSN` dont `NOTIFY=`) et EC-17 (en-têtes).

## Points d'attention

- Un mail de 50 Mo traverse Mailpit puis le relais : l'API n'en garde qu'une version tronquée, et ses pièces au-delà de `max_attachment_size` (valeur de production de [1.5](001-05-corpus-mime-de-reference.md)) sont décrites sans contenu. C'est le comportement V1, qui ne change pas. Mailpit, lui, garde le mail entier pendant 7 jours.
- Le test 3 en production envoie un gros mail dans l'API réelle : utiliser une adresse de test dédiée, puis supprimer le mail.
- Si Mailpit plafonne sous 50 Mo, il vaut mieux abaisser la limite de Postfix que vivre avec des mails reportés pendant 7 jours.
- Plus tard, la même preuve sera exigée du relais Elixir : taille LMTP ≥ `message_size_limit` ([7.2](007-02-serveur-lmtp.md)).
