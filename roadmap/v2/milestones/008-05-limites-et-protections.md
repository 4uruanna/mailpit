# Étape 8.5 — Limites et protections

> **Jalon** : [Jalon 8 — Postfix : réception et livraison au relais](008-postfix-reception-et-livraison-au-relais.md) · **Dépend de** : [8.3 — Transport LMTP et file](008-03-transport-lmtp-et-file.md) · **Taille** : M

## Objectif

Postfix applique des limites explicites :
- 50 Mo par mail ([D29](001-01-decisions-architecture.md)) ;
- 1000 destinataires ;
- 1 Gio d'espace libre au minimum.

Tout dépassement est refusé pendant la session SMTP. Postfix n'ajoute que les protections de [D30](001-01-decisions-architecture.md) : aucun filtre ne retarde ni ne refuse un mail de test légitime. Un test aux limites prouve que le relais Elixir accepte tout ce que Postfix accepte. C'est la condition pour qu'aucun mail accepté ne reste bloqué en file à cause de `soft_bounce` ([8.3](008-03-transport-lmtp-et-file.md)).

## Existant V1

- **Taille** (SMTP-06) :
  - aucune limite n'est configurée dans Mailpit, mais la v1.35.1 refuse par défaut un mail de plus de 50 Mio (`552 5.3.4`, `SIZE 52428800` annoncé) ; la v1.27.0 n'a aucune limite. La valeur de la version épinglée est relevée en [1.5](001-05-corpus-mime-de-reference.md) ;
  - la recette accepte un mail de 8,2 Mo, avec une pièce de 6 000 000 octets ([Partie 8](../../../docs/mailpit/08-tests-relay-api.md), 4.3) ;
  - les vraies limites sont dans l'API : `max_body_size` et `max_attachment_size` valent `8 * 1024 * 1024` par défaut ([`config.example.php`](../../../api/config.example.php)). Au-delà, le relais envoie une version tronquée, et la pièce est marquée `too_large` ([relay/README.md, « Mails trop volumineux »](../../../relay/README.md#mails-trop-volumineux)) ;
  - la production règle `max_attachment_size` plus bas que ce défaut (pièce de 6 000 000 octets `too_large` dans la recette) : sa valeur réelle est relevée en [1.5](001-05-corpus-mime-de-reference.md) (relevé de production).
- **Destinataires** : rien n'est configuré. Mailpit applique `MP_SMTP_MAX_RECIPIENTS`, qui vaut 100 par défaut : `452 4.5.3` au 101e (SMTP-07).
- **Filtres** : aucun. Pas de contrôle du HELO, pas de liste noire DNS, pas de délai d'accueil (risque 7 de l'inventaire Mailpit). Les expéditeurs de test (CI, machines sans DNS inverse) passent tous.
- **Rafale** : 10 mails d'affilée, sans perte (Partie 8, 4.4).
- **Disque** : le volume `mailpit-data` ([Partie 5, « Données et sauvegardes »](../../../docs/mailpit/05-maintenance.md#données-et-sauvegardes)). La réponse de Mailpit quand le disque est plein n'est pas documentée.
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
   - **Côté relais** : il n'annonce aucun `SIZE` ([D8](001-01-decisions-architecture.md)) et garde un mail jusqu'à `RELAY_LMTP_MAX_SIZE`, `53477376` par défaut (50 Mo + 1 Mio, [7.1](007-01-application-configuration-et-deploiement.md)). La marge couvre le `Received` de Postfix. Au-delà, il répond `451 4.3.0` à chaque destinataire ([7.2](007-02-serveur-lmtp.md)), et le mail resterait 7 jours en file. Si la valeur de production est plus petite, on la relève, ou on abaisse `message_size_limit` et on amende [D29](001-01-decisions-architecture.md).
2. **Espace libre** : `queue_minfree = 1073741824`.
   - Postfix refuse au `MAIL FROM` avec `452 4.3.1 Insufficient system storage` quand l'espace libre passe sous `queue_minfree`, ou ne laisse plus la place de la taille annoncée par `SIZE=` (règle exacte à vérifier). Au démarrage, il avertit si `queue_minfree` est inférieur à 1,5 × `message_size_limit` (75 Mo) : 1 Gio est largement au-dessus.
   - Par défaut, `/var/lib/postgresql` a son propre système de fichiers ([2.1](002-01-etat-des-lieux-et-socle-du-serveur.md)) : `queue_minfree` protège `/`, où sont la file de Postfix et journald, et la place de PostgreSQL est tenue par son budget et le seuil de 20 % ([2.4](002-04-serveur-postgresql.md)). Si l'exception de 2.1 s'applique (`df /var/spool/postfix /var/lib/postgresql` montre le même système de fichiers), 1 Gio laisse de la place au journal d'écriture et à la file du relais, plafonnée par `RELAY_QUEUE_MAX_BYTES` ([D29](001-01-decisions-architecture.md)).
   - L'espace libre de la machine est surveillé en [2.7](002-07-supervision-et-coupures.md).
3. **Destinataires** : `smtpd_recipient_limit = 1000`, explicite même si c'est le défaut. Au 1001ᵉ, la réponse est `452 4.5.3 Error: too many recipients` : l'expéditeur envoie le reste dans une autre transaction. La valeur est alignée sur `amnesic_destination_recipient_limit` ([8.3](008-03-transport-lmtp-et-file.md)) et sur `RELAY_LMTP_MAX_RECIPIENTS` (1000, [7.1](007-01-application-configuration-et-deploiement.md)).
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
   - **`VRFY`** répond `502 5.5.1` : la machine ne sert pas à vérifier des adresses.
   - **`reject_unauth_pipelining`** refuse les clients qui envoient leurs commandes en avance sans y être invités (logiciels d'envoi de spam). Postfix annonce `PIPELINING` : les vrais serveurs ne sont pas touchés.
   - **`DSN`** n'est plus annoncé : aucun expéditeur ne peut demander d'accusé de remise, qui partirait vers une adresse peut-être falsifiée. Un client qui envoie malgré tout `NOTIFY=`, `RET=` ou `ENVID=` reçoit `501 5.7.1 DSN support is disabled` (test 1) : écart EC-16 du registre de [1.3](001-03-specification-du-contrat-v1.md), avec `VRFY` et les textes `552`.
   - Chaque session journalise `discarding EHLO keywords: DSN`. Le mot `silent-discard` supprimerait cette ligne, mais la valeur de [D30](001-01-decisions-architecture.md) est gardée : les filtres de [8.8](008-08-supervision-de-la-file.md) l'ignorent.
   - **Ce qui n'est pas mis en place** : pas de ligne `postscreen` dans `master.cf`, ce qui évite le délai d'accueil d'environ 6 s ; pas de `reject_rbl_client`, ni de `reject_unknown_*`, ni de liste grise, ni de contrôle SPF ou DKIM.
   - **anvil** reste aux défauts (relevés par `postconf -d | grep smtpd_client_`). Seule limite active : `smtpd_client_connection_count_limit = 50` connexions simultanées par IP cliente. Les limites de débit (`smtpd_client_connection_rate_limit`, `smtpd_client_message_rate_limit`, `smtpd_client_recipient_rate_limit`) valent 0. Une CI qui envoie beaucoup de mails n'est donc pas ralentie, sauf au-delà de 50 connexions simultanées depuis la même IP : la limite est écrite dans la section « Limites » du README.
5. **Autres défauts gardés, décision écrite** :
   - **`header_size_limit = 102400`** : la limite porte sur un même champ d'en-tête, lignes de suite comprises. Au-delà de 100 Kio, Postfix jette l'excédent de ce champ (à vérifier). Mailpit gardait tout. C'est l'écart EC-17 du registre de [1.3](001-03-specification-du-contrat-v1.md), et un cas est ajouté au corpus de [8.7](008-07-corpus-a-travers-postfix.md).
   - **`line_length_limit = 2048`** : les lignes plus longues sont découpées dans la file puis recollées à la livraison (à vérifier : test 6).
   - **`smtpd_forbid_bare_newline`** : défaut attendu `normalize` depuis Postfix 3.9 (à vérifier par `postconf -d`). Les lignes terminées par un `LF` seul sont acceptées et traitées comme `CRLF`, mais la fin de `DATA` exige `<CR><LF>.<CR><LF>`. Le défaut est gardé, car il protège contre la contrebande SMTP. Son effet sur les mails mal formés est mesuré en [8.7](008-07-corpus-a-travers-postfix.md).
   - **`soft_bounce`** n'est pas réglé globalement : `postconf soft_bounce` doit répondre `no`, sinon les refus de `smtpd` deviennent des `4xx` ([8.3](008-03-transport-lmtp-et-file.md), point 5).
6. **Publication des limites** : section « Limites » de `v2/postfix/README.md`, avec les valeurs du relais relevées (`RELAY_LMTP_MAX_SIZE`, `RELAY_LMTP_MAX_RECIPIENTS`). La reprise dans la documentation de la réception et dans la Documentation du Dashboard se fait en [9.6](009-06-documentation-de-la-reception.md), l'annonce dans le message du jalon 9 de [1.7](001-07-strategie-de-bascule-et-communication.md).

## Comportements à préserver

| V1 | V2 | Écart |
|---|---|---|
| Mail de 8,2 Mo accepté (Partie 8, 4.3) | Accepté jusqu'à 50 Mo | — |
| 50 Mio par défaut dans Mailpit v1.35.1, non documentée (SMTP-06) | 50 Mo, `552 5.3.4` pendant la session | Même limite, fixée par Postfix : message du jalon 9 de [1.7](001-07-strategie-de-bascule-et-communication.md), EC-16 du registre de [1.3](001-03-specification-du-contrat-v1.md) |
| 100 destinataires, limite par défaut de Mailpit, non documentée (SMTP-07) | 1000, `452 4.5.3` au-delà | Volontaire, plus large ; EC-16 |
| Aucun filtre HELO, DNS ou délai | Aucun ([D30](001-01-decisions-architecture.md)) | — |
| `VRFY`, `DSN` : comportement de Mailpit | `VRFY` refusé, `DSN` non annoncé | Oui, EC-16, communiqué ([1.7](001-07-strategie-de-bascule-et-communication.md)) |
| En-têtes sans limite connue | 100 Kio par champ, excédent jeté | Oui, EC-17 |
| Disque plein : erreur de Mailpit non documentée | `452 4.3.1` au `MAIL FROM`, l'expéditeur réessaie | Amélioration ; réponse dans EC-16 |

## Tests

Sur le banc de [8.1](008-01-installation-et-socle-sans-envoi.md) (Postfix, relais de [7.10](007-10-tests-et-ci.md) et fausse API), puis sur la machine par le port 2525 pour les tests 1, 4 et 9 :
1. **EHLO** : `SIZE 52428800`, `PIPELINING`, `8BITMIME`, `SMTPUTF8`, `ENHANCEDSTATUSCODES`, `STARTTLS` (après [8.4](008-04-tls-et-certbot.md)) ; ni `DSN`, ni `VRFY`. Ensuite, `VRFY root` → `502` ; `RCPT TO:<…> NOTIFY=NEVER` → `501 5.7.1 DSN support is disabled`.
2. **Pièce de 8 Mio** (8 388 608 octets, environ 11 Mo encodée) : `250` de Postfix, `status=sent` vers le relais. Dans l'API, la comparaison est stricte (`size > max_attachment_size`, [`MessageRepository.php`](../../../api/src/Persistence/MessageRepository.php), ligne 154). L'attendu se calcule avec la valeur de production relevée en [1.5](001-05-corpus-mime-de-reference.md), que l'API de préproduction reprend ([3.9](003-09-release-proxy-tls-et-preproduction.md)), pas avec le défaut de 8 Mio. D'après la recette V1 (Partie 8, 4.3), elle est sous 6 000 000 octets : la pièce est donc `too_large`. Valeur et résultat sont notés ensemble.
3. **Mail juste sous la limite** (52 000 000 octets) : `250`, livré au relais (`status=sent`), version tronquée dans l'API. C'est la preuve que le relais accepte la taille maximale de Postfix.
4. **60 Mo** → `552 5.3.4` pendant la session ; `postqueue -p` vide ; rien dans la file du relais.
5. **Destinataires** (banc) : 1000 destinataires → un seul mail dans la fausse API ; 1001 → `452 4.5.3` pour le dernier. C'est la preuve de l'alignement avec `RELAY_LMTP_MAX_RECIPIENTS`.
6. **Ligne de 10 000 caractères**, envoyée par `bench/inject` de [1.5](001-05-corpus-mime-de-reference.md) (jamais `swaks --data`) : SHA-256 du corps identique dans le brut gardé par le relais (complète le test 2 de [8.3](008-03-transport-lmtp-et-file.md), dont la ligne de 2000 caractères reste sous `line_length_limit`).
7. **`queue_minfree`** (banc) : valeur portée au-dessus de l'espace libre, puis `postfix reload` → `452 4.3.1` au `MAIL FROM` ; valeur rétablie.
8. **Pipelining sans invitation** (banc) : commandes envoyées d'un bloc avant la bannière (`printf … | nc`) → refus, avec la ligne `improper command pipelining` dans le journal.
9. **Pas de délai** : bannière `220` reçue en moins d'1 s ; `postconf -n | grep -E 'postscreen|rbl|soft_bounce'` ne renvoie rien.

Sur la machine, les tests 2 et 3 passent par la chaîne de préproduction dès que [8.6](008-06-chaine-de-preproduction.md) la branche. Les tests 1, 4, 5 et 7 à 9 entrent dans la CI de [8.9](008-09-ci-de-la-configuration-postfix.md). Les tests 2 et 4 sont refaits depuis Internet en [9.1](009-01-recette-de-bout-en-bout.md).

## Critères d'acceptation

- [ ] Réglages des points 1 à 5 versionnés ; `postconf -n` égal au gabarit.
- [ ] Tests 1 à 9 verts, sorties notées ; limites réelles du relais (taille, destinataires) relevées dans `v2/postfix/README.md`.
- [ ] Preuve écrite que le relais accepte tout ce que Postfix accepte (tests 3 et 5), ou [D29](001-01-decisions-architecture.md) amendée.
- [ ] Écarts inscrits au registre de [1.3](001-03-specification-du-contrat-v1.md) : EC-16 (deux textes `552`, `452 4.3.1` sous `queue_minfree`, 1000 destinataires et `452 4.5.3` au-delà, `VRFY`, `DSN` dont `NOTIFY=`) et EC-17 (en-têtes).

## Points d'attention

- Un mail de 50 Mo traverse Postfix puis le relais : l'API n'en garde qu'une version tronquée, et ses pièces au-delà de `max_attachment_size` (valeur de production de [1.5](001-05-corpus-mime-de-reference.md)) sont décrites sans contenu. C'est le comportement V1, qui ne change pas. Le relais garde le mail entier 7 jours dans son archive ([7.8](007-08-refus-archive-et-commandes.md)).
- Une rafale de gros mails remplit vite la file du relais : 5 Gio par défaut, soit une centaine de mails de 50 Mo. Elle répond alors `452 4.3.1`, et Postfix garde les mails ([D29](001-01-decisions-architecture.md)) ; la supervision de [8.8](008-08-supervision-de-la-file.md) le montre.
- Le test 3 envoie un gros mail dans l'API de préproduction : utiliser une adresse de test dédiée, puis supprimer le mail.
- Si le relais plafonne sous 50 Mo, il vaut mieux abaisser la limite de Postfix que vivre avec des mails reportés pendant 7 jours.
