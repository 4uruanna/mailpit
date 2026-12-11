# Amnesic Mail — Spécifications de la refonte

> Cadrage rédigé le 11 décembre 2026 à partir du dépôt `4uruanna/mailpit` (commit `bb48f49`).
> Ce document décrit **ce qu'il faut construire et pourquoi**. L'ordre des travaux et les critères
> de fin de chaque étape sont dans [roadmap.md](roadmap.md).

## Comment lire ce document

Rien de ce qui suit n'est implémenté : c'est une cible. Chaque choix porte l'un de ces trois statuts.

| Statut | Sens | Ce que la session peut en faire |
|---|---|---|
| **Décidé** | Choix du porteur du projet | Ne pas le remettre en cause sans lui poser la question |
| **Recommandé** | Choix du cadrage, avec sa raison | Faire autrement si une meilleure raison apparaît, en l'expliquant |
| **Ouvert** | Pas encore tranché | Poser la question au porteur au moment indiqué (section 12) |

Sauf mention contraire, un choix est **Recommandé**. Les termes de messagerie sont définis dans le
[glossaire](#14-glossaire). Ce qui a réellement été vérifié pendant le cadrage est en [section 13](#13-ce-qui-a-été-vérifié-pendant-le-cadrage).

---

## 1. Le produit

Amnesic Mail devient un **service de mail pour applications** : une application envoie et reçoit
des mails par une API HTTP, pour des domaines que ses propriétaires apportent. Les équivalents
connus sont Postmark, Resend ou Mailgun.

- **Utilisateurs** : des développeurs. Le service est public et gratuit ; la condition d'accès est
  de prouver qu'on contrôle un nom de domaine.
- **Ce qui existe et reste** : la capture de mails de test (adresses jetables, attente d'un mail,
  extraction d'un code ou d'un lien) reste une fonctionnalité du produit.

Hors périmètre de la première version, sans que l'architecture l'interdise plus tard :

- les boîtes aux lettres pour des personnes (IMAP, POP, webmail) ;
- l'envoi par SMTP authentifié (port 587) : seule l'API envoie ;
- les campagnes marketing en masse ;
- la haute disponibilité sur plusieurs serveurs, les équipes, la facturation.

## 2. Point de départ

| Élément actuel | Rôle | Devenir |
|---|---|---|
| `api/` — PHP 8.5, Slim 4, MySQL 8.4, environ 7 500 lignes et 340 tests | API de lecture des mails, Dashboard, jetons | **Conservée et étendue** |
| `sdk/` — `@gutilab/amnesic-mail`, Node.js, 88 tests | Client de l'API pour les tests de bout en bout | **Conservé et étendu** (envoi) |
| Mailpit | Reçoit le SMTP sur le port 25 | **Remplacé par Postfix**. Reste utile en développement comme puits : il capture les mails sortants |
| `relay/` | Copie les mails de Mailpit vers l'API | **Supprimé** quand Postfix livre directement à l'API |
| `docs/mailpit*.md` | Tutoriel d'installation actuel | Remplacé par la documentation d'exploitation |
| Déploiement | API sur un hébergement mutualisé OVH (FTP, migrations importées à la main) ; Mailpit et relais sur un serveur Debian 13 avec Podman | Tout en conteneurs, déployé automatiquement |

**Contrat à préserver.** Le SDK 0.1 et les scripts existants doivent continuer de fonctionner :

- routes développeur : `GET /v1/messages` (avec `address`, `limit`, `offset`, `page`, `since`,
  `wait`), `GET /v1/messages/{id}`, `DELETE /v1/messages/{id}`, `GET /v1/addresses`,
  `DELETE /v1/addresses` ;
- jetons `mpt_…` existants (seule leur empreinte SHA-256 est en base), adresses et motifs
  (`monapp-*@domaine`) qui leur sont associés ;
- comptes du Dashboard et leurs mots de passe.

**À savoir sur le code actuel** (constats de lecture, utiles pour chiffrer) :

- `MessageRepository::save()` et `FileStore` enregistrent un mail et ses pièces jointes. La
  nouvelle ingestion peut les réutiliser : le Dashboard, l'API de lecture et le SDK fonctionneront
  alors sans changement.
- L'identifiant public d'un mail est aujourd'hui l'ID Mailpit (`mailpit_id`), traité partout comme
  une chaîne opaque de la forme `^[A-Za-z0-9_-]{1,64}$`. Tout nouvel identifiant respectant cette
  forme est compatible.
- Les jetons n'ont pas de propriétaire : un administrateur les crée. Les membres réservent des
  adresses, et leur inscription est validée à la main.
- Les tables sont préfixées `mailpit_` et la configuration est un fichier `config.php`.
- Le nettoyage (rétention) est déclenché par les requêtes du relais (`CreateMessageAction`,
  `MaintenanceMiddleware`) ou par le script `bin/cleanup.php`. Sans relais, il faudra le confier à
  un processus dédié ; la logique de `Persistence/Maintenance.php` est réutilisable.
- Chaque requête `GET /v1/messages?wait=…` occupe un processus PHP pendant toute l'attente.

## 3. Décisions prises

| Sujet | Décision (**Décidé**) | Conséquence |
|---|---|---|
| Nature du service | Envoyer et recevoir par API, et gérer les domaines des clients | Pas de boîtes aux lettres ; tout est cloisonné par compte et par domaine |
| Public | SaaS public et gratuit, ouvert dès qu'un domaine est fourni | La preuve de contrôle du domaine devient la porte d'entrée ; l'anti-abus est obligatoire avant l'ouverture |
| Hébergement | Serveur à la maison | L'envoi doit sortir par une machine à l'IP reconnue (section 4) ; la disponibilité est bornée |
| Moteur de messagerie | Postfix + Rspamd (Stalwart, Mailcow, Mailu et Mail-in-a-Box écartés) | Briques les plus éprouvées ; davantage d'intégration à écrire |
| API | Conservée (PHP, Slim, MySQL) | Le contrat actuel reste valable |

## 4. Contraintes

**Le serveur est à la maison.** Recevoir du courrier y fonctionne (c'est le cas aujourd'hui).
Envoyer directement depuis une connexion résidentielle ne fonctionne pas :

- les plages d'adresses des abonnés sont inscrites sur des listes de politique (la PBL de Spamhaus
  notamment) que Gmail, Outlook ou Yahoo consultent : un mail qui en vient est refusé ou classé en
  spam, quel que soit son contenu ;
- le *reverse DNS* de l'adresse appartient à l'opérateur et ne peut pas porter le nom du serveur de
  mail, ce que les grands destinataires exigent ;
- plusieurs opérateurs bloquent le port 25 en sortie, et l'adresse peut changer.

Les mails sortants doivent donc partir d'une machine qui a une IP fixe, un reverse DNS réglable et
le port 25 sortant ouvert. Le choix de cette machine est **Ouvert** (section 12, question 1).

**Le service est public et gratuit.** Tous les clients partagent la même adresse IP d'envoi, donc
la même réputation. Un seul compte abusif peut faire refuser les mails de tous. Les garde-fous de
la section 7.7 ne sont pas un supplément : sans eux le service cesse de délivrer.

**Un seul mainteneur.** Peu de pièces, tout automatisé, et une procédure écrite pour chaque
incident prévisible. Pas de Kubernetes, pas de microservices, pas de bus de messages.

**Conventions du dépôt à garder** : documentation, commentaires et messages en français ; PHP avec
`declare(strict_types=1)` ; tests PHPUnit rangés en `unit`, `integration`, `http` ; licence
Apache-2.0 ; hôte Debian 13 avec Podman.

## 5. Architecture cible

Deux groupes de services, séparés par un réseau privé. Cette séparation est la décision
d'architecture principale : elle permet de placer le groupe mail là où l'IP est bonne, et le groupe
application là où sont les données, sans changer le logiciel.

```
                              Internet
                 SMTP :25 │              │ HTTPS :443
        ┌─────────────────▼──────────────▼─────────────────┐
        │ GROUPE MAIL  (IP fixe, reverse DNS)              │
        │                                                  │
        │  Postfix ◄── milter ──► Rspamd ──► Valkey        │
        │   │  ▲                    │                      │
        │   │  │                    └──► résolveur DNS     │
        │   │  │                                           │
        │   │  │      frontal HTTPS (si l'application      │
        │   │  │      n'est pas exposée directement)       │
        └───┼──┼───────────────────────────────────────────┘
            │  │   réseau privé : même machine, ou tunnel WireGuard
        ┌───┼──┼───────────────────────────────────────────┐
        │   │  │ SMTP interne (mails à envoyer)            │
        │   ▼  │                                           │
        │  POST /internal/inbound (mails reçus)            │
        │                                                  │
        │  API (FrankenPHP) ─── worker                     │
        │     │         │                                  │
        │   MySQL    stockage des messages                 │
        │ GROUPE APPLICATION                               │
        └──────────────────────────────────────────────────┘
```

| Flux | Chemin |
|---|---|
| **Réception** | Serveur expéditeur → Postfix (port 25) → Rspamd note le mail et peut le refuser pendant la session SMTP → file d'attente de Postfix → `POST /internal/inbound` → l'API analyse et enregistre → lecture par `GET /v1/messages` ou webhook |
| **Envoi** | Client → `POST /v1/emails` → l'API valide, compose le mail, le signe en DKIM → SMTP interne vers Postfix → Rspamd contrôle → file d'attente → serveur du destinataire |
| **Retours** | Le serveur du destinataire (ou Postfix) émet un rapport de non-remise vers une adresse technique propre à chaque envoi → il arrive par le flux de réception → l'API met à jour le statut de l'envoi |

Règles qui découlent de la séparation :

- Le groupe mail est le plus exposé : il ne détient **aucun accès à la base**. Il ne connaît qu'un
  jeton pour appeler les routes internes de l'API.
- Tant que l'application est injoignable, Postfix continue d'accepter le courrier des domaines
  connus et le garde en file. Aucun mail accepté n'est perdu.
- En développement et en CI, tout tourne sur une seule machine, avec Mailpit à la place
  d'Internet pour les mails sortants.

## 6. Groupe mail

### 6.1 Postfix

Trois rôles :

1. **Serveur de réception public** (port 25) pour les domaines de réception vérifiés et pour le
   domaine technique des retours.
2. **Écoute interne**, joignable uniquement depuis le groupe application, par laquelle l'API dépose
   les mails à envoyer.
3. **File d'attente et livraison sortante**, en direct ou par un relais (`relayhost`) selon le
   déploiement.

Exigences :

- Le port public ne relaie jamais pour un tiers.
- **Domaines acceptés** : la liste vient de l'API (`GET /internal/domains`) et elle est mise en
  cache localement dans une table Postfix, rafraîchie chaque minute. Pas de requête MySQL depuis
  Postfix (voir les règles de la section 5).
- **Destinataires** : toute adresse d'un domaine accepté est reçue. Le tri par compte se fait dans
  l'API.
- **Livraison à l'application** : un transport dédié appelle `POST /internal/inbound`. Tant que
  l'API n'a pas répondu « enregistré », Postfix garde le mail et réessaie (cinq jours par défaut).
  Un échec définitif n'est signalé que sur une réponse `4xx` explicite de l'API.
- **Identifiants de file longs** (`enable_long_queue_ids`) : les identifiants courts sont
  réutilisés, les longs sont uniques dans le temps. L'idempotence de l'ingestion en dépend.
- **File d'attente sur un volume persistant.** Recréer le conteneur ne doit perdre aucun mail.
- **Taille maximale** d'un message identique à celle de l'API, pour refuser pendant la session
  SMTP plutôt qu'après.
- **TLS** : STARTTLS en réception avec un certificat valide, TLS 1.2 au minimum ; chiffrement
  opportuniste en sortie.
- **Limites par adresse cliente** (connexions, messages, destinataires par minute), et filtrage
  avant session (postscreen) sur le port public.
- **Aucune réécriture des mails sortants.** L'API signe en DKIM : toute modification des en-têtes
  signés ou du corps casse la signature. En particulier, désactiver la conversion du corps de
  8 bits vers 7 bits.
- **Adresse cliente réelle.** Postfix doit voir l'IP du serveur expéditeur, pas celle d'une
  passerelle de conteneur : les limites par IP et les contrôles de Rspamd en dépendent. À vérifier
  avec le mode réseau de Podman retenu.
- Conteneur : journaux sur la sortie standard, configuration générée à partir de variables
  d'environnement, image construite sur Debian 13.

### 6.2 Rspamd

Rspamd est le filtre : Postfix lui soumet chaque message (protocole *milter*) et applique son
verdict.

- **En réception**, il vérifie SPF, DKIM et DMARC, interroge les listes noires, applique ses
  règles et son classifieur statistique, puis donne un score. Au-delà d'un seuil, le mail est
  refusé **pendant** la session SMTP, ce qui évite d'émettre des avis de non-remise vers des
  adresses usurpées. Il ajoute les en-têtes `Authentication-Results` et de score, que l'API
  enregistre et expose.
- **En envoi**, il contrôle les mails déposés par l'API avant leur sortie : un mail au score élevé
  est refusé ou retenu. C'est le second filet contre l'abus, le premier étant l'API
  (section 7.7).
- **Si Rspamd ne répond pas**, Postfix répond par un refus temporaire. Aucun mail ne passe sans
  contrôle.
- **Signature DKIM : dans l'API, pas dans Rspamd.** L'API est le composant qui a authentifié le
  jeton et vérifié que le domaine appartient au compte ; elle signe ou elle échoue, de façon
  explicite et testable. Une signature par Rspamd dépendrait de la classification réseau du
  client et d'une copie des clés dans Valkey. Si l'envoi par SMTP authentifié est ajouté un jour,
  la question se reposera pour ce chemin.
- **Valkey** (compatible Redis) conserve ses données d'apprentissage et ses compteurs, sur un
  volume persistant.
- **Résolveur DNS local** (Unbound) : les listes noires limitent ou ignorent les requêtes venant
  des résolveurs publics, ce qui fausse les résultats.
- L'interface web de Rspamd n'est jamais exposée publiquement.
- **Version épinglée** sur une version publiée. Constat du 11 décembre 2026 : l'étiquette `latest`
  de l'image officielle désignait une préversion (`4.3.2-dev`).
- Pas d'antivirus en première version (ClamAV demande plus d'un gigaoctet de mémoire). Refuser à
  la place les pièces jointes exécutables en envoi.

### 6.3 Interfaces entre les deux groupes

| Sens | Interface | Protection |
|---|---|---|
| Mail → application | `POST /internal/inbound` : le message brut dans le corps, l'enveloppe SMTP (expéditeur, destinataires, identifiant de file, IP cliente) dans des en-têtes HTTP | Jeton, filtre par IP, réseau privé |
| Mail → application | `GET /internal/domains` : domaines pour lesquels accepter le courrier | Idem |
| Mail → application | `POST /internal/health` : état de la file d'attente (taille, mails différés), pour la page Statut et les alertes | Idem |
| Application → mail | SMTP sur l'écoute interne de Postfix | Réseau privé, liste d'adresses autorisées |

Les routes `/internal/*` ne doivent jamais répondre depuis Internet : le frontal HTTPS public les
rejette, et l'API vérifie en plus l'IP et le jeton (les mécanismes `IpFilterMiddleware` et
`TokenAuthMiddleware` existent déjà pour le relais). Ne pas se fier au port ou à l'en-tête `Host`
pour reconnaître un appel interne : seule l'adresse du pair TCP est fiable.

## 7. Groupe application

### 7.1 Socle

- **Conteneur** : FrankenPHP (PHP 8.5 et serveur Caddy dans un même processus), qui gère aussi le
  certificat HTTPS. Régler le nombre de fils d'exécution en tenant compte des attentes `?wait=`,
  qui en occupent chacune un.
- **Configuration par variables d'environnement**, secrets fournis par fichiers, validation au
  démarrage comme le fait `Settings` aujourd'hui. `config.php` disparaît.
- **Migrations** : une commande applique les migrations en attente et les note dans une table
  `schema_migrations`. Elle s'exécute à chaque déploiement, avant le démarrage de l'API. Le schéma
  actuel sert de point de départ, pour que la base existante migre sans perte.
- **Santé** : `GET /healthz` (le processus répond) et `GET /readyz` (base joignable, migrations à
  jour).
- **Journaux** en JSON sur la sortie standard, un événement par ligne, avec un identifiant de
  requête. Le fichier `api.log` et sa rotation maison disparaissent.
- **Métriques** au format Prometheus sur une route interne : requêtes, latences, mails reçus et
  envoyés, erreurs.
- **Limitation de débit** par jeton et par IP, avec des compteurs dans Valkey.
- **Renommage des tables** : retirer le préfixe `mailpit_` par une migration, dès le début, pour
  que tout le travail suivant utilise les noms définitifs.

### 7.2 Comptes, domaines et jetons

**Comptes.** Un compte correspond à une personne. Deux rôles : `admin` (l'exploitant) et `member`
(un client). Ajouter une adresse e-mail de contact vérifiée, indispensable pour prévenir d'une
suspension, et un état `suspended`. Double authentification (TOTP) pour les administrateurs.
L'inscription reste validée à la main tant que l'anti-abus n'est pas en place.

**Domaines.** C'est l'objet central du service.

- Le nom est normalisé (minuscules, forme ASCII des noms internationalisés). Sont refusés : les
  suffixes publics (`co.uk`, `github.io`…) et les domaines de la plateforme.
- **Preuve de contrôle** : un enregistrement TXT à publier, que l'API vérifie par une requête DNS.
- Plusieurs comptes peuvent déclarer le même domaine ; seul celui dont l'enregistrement est trouvé
  en devient propriétaire. Déclarer un domaine ne le bloque donc pas pour son vrai titulaire.
- Deux capacités indépendantes, chacune constatée dans le DNS : **prêt pour l'envoi** (clé DKIM
  publiée) et **prêt pour la réception** (le MX pointe vers la plateforme).
- **Revérification quotidienne.** Si la preuve disparaît plusieurs jours de suite, le domaine est
  suspendu : un domaine qui change de mains ne doit pas rester utilisable par l'ancien compte.
- **Clé DKIM par domaine** : RSA 2048 bits, sélecteur daté, clé privée chiffrée au repos avec une
  clé d'application conservée hors de la base. Deux sélecteurs peuvent coexister, pour la rotation.

**Jetons.** Ils appartiennent désormais à un compte, qui les crée lui-même.

- Permissions : `send` (envoyer) et `read` (lire les mails reçus), limitées aux domaines du
  compte.
- Restriction facultative à un domaine, ou à des adresses et motifs : le mécanisme actuel est
  conservé.
- Les jetons existants sont rattachés à l'administrateur qui les gère, lors de la migration.

### 7.3 Réception

`POST /internal/inbound` reçoit le message brut et son enveloppe.

- **Idempotence** : l'identifiant du mail est dérivé de l'identifiant de file de Postfix et du
  domaine destinataire. Une seconde livraison du même message complète la première au lieu de
  créer un doublon.
- **Analyse MIME par une bibliothèque éprouvée** (par exemple `zbateson/mail-mime-parser`, en PHP
  pur), pas par du code maison. Un mail que l'analyse ne comprend pas est tout de même accepté,
  conservé brut et marqué en erreur : répondre `5xx` ferait réessayer Postfix sans fin.
- **Ce qui est enregistré** : les champs actuels, l'enveloppe (expéditeur et destinataires réels),
  les résultats SPF, DKIM et DMARC, le score de Rspamd, et le message brut pour téléchargement ou
  retraitement.
- **Destinataires** : `To` et `Cc` viennent des en-têtes ; `Bcc` regroupe les destinataires de
  l'enveloppe absents des en-têtes. C'est la sémantique actuelle.
- **Appartenance** : le mail est rattaché au domaine destinataire, donc à son propriétaire. Un
  message adressé à deux domaines clients donne une copie par domaine.
- Les mails adressés au domaine technique des retours ne vont dans aucune boîte : ils alimentent le
  suivi des envois (section 7.5).
- **Rétention par domaine**, avec des valeurs par défaut proches des actuelles (7 jours,
  1 000 messages), appliquée par le worker.
- L'API de lecture garde ses routes et gagne des champs : enveloppe, authentification, score, et
  le téléchargement du message brut et des pièces jointes (aujourd'hui réservé au Dashboard).

### 7.4 Envoi

`POST /v1/emails`, avec un jeton portant la permission `send` :

```json
{
  "from": "Boutique <commandes@client.fr>",
  "to": ["alice@exemple.fr"],
  "cc": [], "bcc": [], "reply_to": [],
  "subject": "Votre commande",
  "text": "…", "html": "…",
  "headers": { "X-Commande": "1234" },
  "attachments": [{ "filename": "facture.pdf", "content_type": "application/pdf", "content": "<base64>" }],
  "tags": ["commande"]
}
```

Réponse `202` avec l'identifiant de l'envoi et son statut. Traitement, dans cet ordre :

1. Authentification du jeton et de sa permission.
2. Validation : adresses, tailles, nombre de destinataires, en-têtes personnalisés (ceux que la
   plateforme fixe elle-même sont interdits).
3. Le domaine de `from` est vérifié, prêt pour l'envoi, et appartient au compte du jeton.
4. Quotas et limites de débit (section 7.7).
5. Liste de suppression : les destinataires qui y figurent sont écartés.
6. **Idempotence** : l'en-tête `Idempotency-Key` permet au client de réessayer sans double envoi.
   Même clé et même corps : même réponse. Même clé et corps différent : `409`.
7. Enregistrement de l'envoi.
8. Composition du message par une bibliothèque (par exemple `symfony/mime`), corps encodés pour
   être sûrs en 7 bits.
9. Signature DKIM au nom du domaine du client.
10. Dépôt dans Postfix par SMTP interne. L'expéditeur d'enveloppe est une adresse technique unique
    par envoi (VERP) dans le domaine des retours, et les notifications de remise sont demandées
    (DSN, RFC 3461).

Si le dépôt échoue, l'API répond `503` et le client réessaie avec la même clé. Le dépôt est
synchrone : la file durable est celle de Postfix. Une file intermédiaire côté application n'est à
ajouter que si ce choix pose un problème mesuré.

Erreurs : `400` et `422` (requête invalide), `401`, `403` (domaine non possédé ou non prêt),
`409`, `413`, `429` avec `Retry-After`, `503`.

Routes associées : `GET /v1/emails` (liste, filtres), `GET /v1/emails/{id}` (statut par
destinataire, événements).

**Point délicat connu.** La bibliothèque SMTP choisie doit permettre de passer les paramètres DSN
(`NOTIFY`, `ORCPT`, `ENVID`). Sinon, un client SMTP minimal suffit : il ne parle qu'à un Postfix
local de confiance.

### 7.5 Suivi des envois

- **Statut par destinataire** : `queued` (déposé), `delivered` (accepté par le serveur du
  destinataire), `delayed` (échec temporaire, nouvel essai en cours), `bounced` (refus définitif),
  `complained` (signalé comme spam), `suppressed` (non envoyé : adresse sur liste de suppression).
  Le statut global de l'envoi en est déduit.
- **Source des statuts** : les rapports de remise (DSN, RFC 3464) reçus à l'adresse technique de
  l'envoi. Cette adresse identifie l'envoi et le destinataire sans dépendre du contenu du
  rapport ; le rapport fournit le code (`5.1.1`…) et le diagnostic.
- **Classification** : un refus définitif pour adresse inexistante entraîne l'ajout à la liste de
  suppression ; une boîte pleine ou un refus de politique, non. La table de correspondance est à
  écrire et à tester sur des rapports réels.
- Les rapports non conformes restent visibles de l'administrateur plutôt que d'être ignorés.
- **Liste de suppression** par compte : adresse, raison, date. Consultable et modifiable par l'API
  et le Dashboard.
- **Plaintes** : rapports ARF (RFC 5965) des boucles de rétroaction des fournisseurs.
- Les événements sont conservés trente jours.

Lire les journaux de Postfix donnerait le détail de chaque tentative. Ce n'est pas retenu en
première version : les rapports de remise suffisent et ne demandent aucun code côté groupe mail.

### 7.6 Webhooks vers les clients

- Événements : `message.received`, `email.delivered`, `email.delayed`, `email.bounced`,
  `email.complained`.
- Corps JSON signé en HMAC-SHA256 avec un secret par webhook, en-tête horodaté contre le rejeu.
- Nouveaux essais espacés sur 24 heures, désactivation après des échecs prolongés, journal des
  livraisons consultable.
- **Protection contre les appels vers le réseau interne** : HTTPS obligatoire, refus des adresses
  privées et locales après résolution DNS, redirections non suivies, délai court.

### 7.7 Anti-abus et quotas

Valeurs proposées, à valider par le porteur (section 12, question 5) :

| Garde-fou | Proposition |
|---|---|
| Domaine récent | 100 mails par jour et 10 par minute pendant 7 jours |
| Domaine établi, sans incident | 1 000 mails par jour |
| Par message | 50 destinataires, 10 Mo |
| Plafond global de la plateforme | Montée progressive par jour, pour bâtir la réputation de l'IP |
| Suspension automatique de l'envoi | Taux de refus définitifs supérieur à 5 %, ou de plaintes supérieur à 0,1 %, sur une fenêtre glissante |
| Contrôle du contenu | Score Rspamd en sortie ; mails douteux retenus pour revue |
| Inscription | Adresse de contact vérifiée, limites par IP (elles existent), validation manuelle jusqu'à l'ouverture |

S'y ajoutent : un interrupteur par compte et par domaine, une file de revue dans le Dashboard, un
journal d'audit des actions sensibles, et des adresses `abuse@` et `postmaster@` lues.

### 7.8 Worker

Un processus long, dans la même image que l'API, exécute les tâches de fond : rétention,
revérification DNS des domaines, livraison des webhooks, agrégats de consommation, détection
d'abus. Une seule instance à la fois (verrou), arrêt propre sur `SIGTERM`, chaque tâche
rejouable sans effet de bord. Le relais actuel (`relay/bin/relay.php`) est un bon modèle pour la
gestion des signaux et des processus.

### 7.9 Dashboard

Pages nouvelles pour un membre : **Domaines** (ajout, enregistrements DNS à publier avec leur
état, vérification), **Envois** (liste, détail, événements), **Suppressions**, **Webhooks**,
**Jetons** en libre-service, **Consommation**. Pour l'administrateur : comptes et suspensions,
file de revue, état de la file d'attente de Postfix, journal d'audit.

Le système de design existant (`templates/assets/dashboard.css`) et la politique de sécurité des
pages (aucun script ni style en ligne) sont conservés.

### 7.10 Modèle de données

Colonnes principales seulement ; le détail est à concevoir.

| Table | Contenu |
|---|---|
| `users` | Existant, plus : e-mail de contact et sa vérification, état `suspended`, secret TOTP |
| `domains` | Propriétaire, nom, jeton de preuve, état, dates de vérification et de dernier contrôle, sélecteur et clés DKIM (privée chiffrée), prêt pour l'envoi, prêt pour la réception, suspension et motif, rétention |
| `tokens` | Existant, plus : propriétaire, permissions, domaine éventuel |
| `messages`, `parts`, `message_recipients` | Existant, plus : domaine, enveloppe, SPF/DKIM/DMARC, score, chemin du message brut, erreur d'analyse |
| `emails` | Identifiant public, compte, domaine, jeton, expéditeur, sujet, `Message-ID`, taille, statut, clé d'idempotence, étiquettes |
| `email_recipients` | Envoi, adresse, type (`to`, `cc`, `bcc`), statut, code et diagnostic SMTP |
| `email_events` | Envoi, destinataire, type, date, détail |
| `suppressions` | Compte, adresse, raison, envoi d'origine |
| `webhooks`, `webhook_deliveries` | Points d'appel des clients, et journal des livraisons |
| `usage_daily` | Par compte, domaine et jour : envoyés, délivrés, refusés, plaintes, reçus |
| `audit_log` | Auteur, action, cible, IP, date |
| `schema_migrations` | Migrations appliquées |

Préfixer les identifiants publics par leur type (`em_…` pour un envoi) aide au support ; la forme
actuelle des identifiants l'autorise.

### 7.11 Routes publiques

| Routes | État |
|---|---|
| `GET /v1/messages`, `GET /v1/messages/{id}`, `DELETE /v1/messages/{id}`, `GET /v1/addresses`, `DELETE /v1/addresses` | Inchangées |
| `GET /v1/messages/{id}/raw`, `GET /v1/messages/{id}/parts/{partId}` | Nouvelles |
| `POST /v1/emails`, `GET /v1/emails`, `GET /v1/emails/{id}` | Nouvelles |
| `GET /v1/domains`, `GET /v1/domains/{nom}`, `POST /v1/domains`, `POST /v1/domains/{nom}/verify`, `DELETE /v1/domains/{nom}` | Nouvelles |
| `GET /v1/suppressions`, `DELETE /v1/suppressions/{adresse}` | Nouvelles |
| `POST /v1/messages`, `POST /v1/messages/{id}/part/{partId}`, `POST /v1/health` (relais) | Supprimées avec le relais |

### 7.12 SDK

Garder les méthodes actuelles. Ajouter l'envoi (avec clé d'idempotence générée par défaut), la
lecture du statut d'un envoi, l'attente d'un statut final, la gestion des domaines et des
suppressions, et une fonction de vérification de la signature des webhooks.

## 8. DNS

Les noms ci-dessous sont des exemples (section 12, question 2).

**Côté plateforme :**

- `mx.amnesic.dev` pointe vers l'IP du groupe mail ; le reverse DNS de cette IP renvoie ce même
  nom, que Postfix annonce aussi.
- Un domaine technique pour les retours (`b.amnesic.dev`) : MX vers la plateforme, SPF limité à
  l'IP d'envoi, DMARC.
- SPF, DKIM et DMARC pour les mails que la plateforme envoie elle-même (notifications).
- `abuse@` et `postmaster@` joignables.
- Plus tard : MTA-STS et rapports TLS.

**Côté client**, affichés dans le Dashboard et vérifiés automatiquement :

| But | Type | Nom | Valeur |
|---|---|---|---|
| Prouver le contrôle du domaine | TXT | `_amnesic.client.fr` | `amnesic-verification=<jeton>` |
| Envoyer (DKIM) | TXT | `<sélecteur>._domainkey.client.fr` | `v=DKIM1; k=rsa; p=<clé publique>` |
| Envoyer (DMARC) | TXT | `_dmarc.client.fr` | Recommandé ; avertir s'il manque |
| Recevoir | MX | `client.fr` ou un sous-domaine | `10 mx.amnesic.dev.` |

Le client n'a **pas** à modifier son SPF : l'expéditeur d'enveloppe est dans le domaine des retours
de la plateforme, qui porte son propre SPF. DMARC est satisfait par la signature DKIM, faite au nom
du domaine du client. Un domaine de retour personnalisé (par CNAME), qui aligne aussi SPF, est une
amélioration ultérieure.

## 9. Ce que « niveau industriel » veut dire ici

1. **Aucun mail accepté n'est perdu.** Une réponse `250` en SMTP ou `202` de l'API engage le
   service. C'est démontré par des tests de panne, pas supposé.
2. **Idempotence** de l'ingestion, de l'envoi et des webhooks.
3. **Déploiement reproductible et réversible** : images immuables construites par la CI,
   migrations versionnées, retour arrière documenté.
4. **Observabilité** : journaux structurés, métriques, alertes testées, et une sonde placée hors
   du serveur.
5. **Sauvegardes restaurées pour de vrai**, à intervalle régulier.
6. **Sécurité** : moindre privilège entre les deux groupes, secrets hors du dépôt, clés DKIM
   chiffrées au repos, TLS partout, double authentification des administrateurs, journal d'audit,
   dépendances et images suivies.
7. **Anti-abus** opérationnel avant toute ouverture au public.
8. **Délivrabilité** : authentification complète, montée en charge progressive, surveillance de
   la réputation et des listes noires.
9. **Tests** à tous les niveaux, dont la pile complète en CI.
10. **Procédures écrites** pour les incidents prévisibles.

**Limite assumée.** Un serveur à la maison n'offre ni lien redondant ni alimentation garantie. La
qualité, la sécurité et la non-perte des mails peuvent être de niveau industriel ; la
disponibilité de l'API ne le sera pas. Objectif proposé : 99 % pour l'API, et aucun mail perdu
pendant une coupure.

## 10. Déploiement et exploitation

**Trois environnements.** Développement et CI utilisent un même fichier Compose, avec Mailpit comme
destinataire de tous les mails sortants. La production tourne sous Podman avec des unités systemd
(Quadlet), que le porteur connaît déjà ; les mêmes images et les mêmes variables y sont utilisées.

**Topologie de production** (section 12, question 1) :

| Option | Groupe mail | Groupe application | Appréciation |
|---|---|---|---|
| **A — recommandée** | Petit serveur loué (VPS) : Postfix, Rspamd, Valkey, résolveur, frontal HTTPS | À la maison, relié par un tunnel WireGuard ouvert depuis la maison | Rien n'est exposé à la maison, l'adresse du domicile n'apparaît nulle part, le courrier entrant est mis en file sur le VPS pendant une coupure |
| B | À la maison | À la maison | L'envoi doit passer par un relais commercial, qui exige en général de vérifier chez lui chaque domaine client : mal adapté à ce service |
| C | VPS | VPS | Le plus simple et le plus disponible, mais contraire au choix du serveur à la maison ; solution de repli |

**Images** construites par la CI, publiées dans un registre, étiquetées par commit ; images de base
épinglées et mises à jour par un robot ; analyse de vulnérabilités.

**Secrets** dans des fichiers lisibles par root seul ou des secrets Podman. La clé d'application
qui chiffre les clés DKIM est sauvegardée à part de la base.

**Sauvegardes** : export quotidien de MySQL, chiffré, hors du domicile ; test de restauration
planifié. Objectifs proposés : perte maximale de 24 heures de données, remise en service en
4 heures.

**Surveillance** : exportateurs pour Postfix, Rspamd et MySQL ; métriques de l'API ; alertes
envoyées par un canal qui ne dépend pas du service lui-même. À surveiller au minimum : taille de
la file d'attente, taux de refus et de plaintes, expiration des certificats, espace disque,
fraîcheur des sauvegardes, présence de l'IP sur les listes noires, joignabilité depuis l'extérieur.

**Procédures à écrire** : file d'attente bloquée, IP sur liste noire, compte compromis ou abusif,
restauration complète, rotation d'une clé DKIM, renouvellement de certificat en échec, coupure
longue du domicile.

**Cadre légal.** Le service traitera des données personnelles pour le compte de ses clients
(RGPD : rôle de sous-traitant) et hébergera des contenus (obligations d'un hébergeur). Conditions
d'utilisation, politique d'usage acceptable, mentions légales et contact d'abus sont à faire
valider par une personne compétente avant l'ouverture ; ce document ne tient pas lieu d'avis
juridique.

## 11. Tests

| Niveau | Contenu |
|---|---|
| Unitaires, intégration, HTTP | Comme aujourd'hui (PHPUnit, base MySQL de test), étendus à chaque nouveauté |
| Analyse MIME | Jeux d'essai : `multipart/alternative`, pièces jointes, images intégrées, encodages et jeux de caractères variés, en-têtes encodés, mail joint à un mail, mail malformé |
| Rapports de remise | Jeux d'essai de rapports réels de plusieurs fournisseurs |
| Bout en bout | Pile complète lancée en CI : un mail entre par SMTP et se lit par l'API ; un mail part par l'API et arrive dans Mailpit avec une signature DKIM vérifiée ; un refus simulé met à jour le statut |
| Pannes | API arrêtée pendant une réception, puis relancée : le mail arrive, une seule fois. Même essai pour Rspamd, MySQL, et pour une réponse perdue |
| Filtrage | La chaîne de test GTUBE est refusée pendant la session SMTP |
| Compatibilité | Les tests du SDK 0.1 passent contre la nouvelle pile |
| Charge | Mesure simple : débit d'ingestion et d'envoi soutenable, comportement de `?wait=` sous charge |

## 12. Décisions ouvertes

| № | Question | Recommandation | À trancher avant |
|---|---|---|---|
| 1 | D'où partent les mails sortants ? (topologies A, B, C) | A : un VPS pour le groupe mail. Vérifier auprès de l'hébergeur, avant l'achat, que le port 25 sortant est ouvert et le reverse DNS réglable | Mise en production de l'envoi |
| 2 | Noms : serveur de mail, domaine des retours, URL de l'API, nom du nouveau dépôt | `mx.amnesic.dev`, `b.amnesic.dev`, `api.amnesic.dev`, `amnesic-mail` | Bascule de la production |
| 3 | Faut-il un domaine pour s'inscrire, ou le bac à sable partagé (`mail.amnesic.dev`, réception seule) reste-t-il accessible sans domaine ? | Le garder : c'est l'usage actuel, et il ne permet pas d'envoyer | Comptes et domaines |
| 4 | Jusqu'à quand garder la validation manuelle des inscriptions ? | Jusqu'à la fin de l'anti-abus | Ouverture publique |
| 5 | Valeurs des quotas et seuils de suspension (section 7.7) | Celles du tableau | Anti-abus |
| 6 | Que reprendre de l'installation actuelle ? | Comptes, jetons, adresses réservées. Pas les mails : ils expirent en 7 jours | Bascule de la production |
| 7 | Rétention et quotas de réception pour les domaines des clients | 7 jours et 1 000 messages par domaine | Comptes et domaines |
| 8 | Cadre légal : conditions d'utilisation, RGPD, contact d'abus | Faire valider par une personne compétente | Ouverture publique |

## 13. Ce qui a été vérifié pendant le cadrage

**Vérifié le 11 décembre 2026 :**

- Les tests du SDK passent (88) et ses types sont corrects. Les tests PHP n'ont pas été lancés.
- Images disponibles et versions constatées : l'image officielle de FrankenPHP en variante
  PHP 8.5 (FrankenPHP 1.14.1, PHP 8.5.13, Caddy 2.11.9, sur Debian 13 ou Alpine ; `pdo_mysql` n'y
  est pas inclus et doit être ajouté), MySQL 8.4.13, Valkey 8.1.13, Mailpit 1.34.1, et Rspamd dont
  l'étiquette `latest` est une préversion.
- L'extension `pdo_mysql` se compile dans l'image PHP officielle sur Debian sans accès réseau.

**Non vérifié** — tout le reste, notamment : la configuration de Postfix et de Rspamd décrite ici
(tirée de leur documentation, jamais exécutée), le transport vers l'API, le passage des paramètres
DSN, la signature DKIM par `symfony/mime`, le comportement du réseau Podman pour l'adresse cliente.
Chaque point est à confirmer par un test dans la phase qui l'introduit.

**Politique de l'hébergeur.** Les sources consultées se contredisent sur le port 25 sortant des
VPS OVH : la [documentation OVHcloud](https://docs.ovhcloud.com/fr/guides/bare-metal-cloud/dedicated-servers/mail-sending-optimization)
le dit bloqué par défaut et débloqué sur demande, des
[messages du forum](https://community.ovhcloud.com/t/vps-serveur-e-mail-port-25-587/633) le disent
ouvert et surveillé. À confirmer avant tout achat.

**Si la suite se fait dans une session Claude Code dans le cloud**, trois obstacles rencontrés :

- Le réseau par défaut refuse `deb.debian.org` et le dépôt de paquets d'Alpine. Construire une
  image Postfix demande d'autoriser `deb.debian.org` dans l'environnement de la session.
- `composer install` échoue : les archives des dépendances viennent de GitHub, et la session n'a
  accès qu'au dépôt qui lui est attaché. Les tests PHP n'ont donc pas pu tourner en local ; la CI
  GitHub Actions reste la référence. Le problème n'est pas résolu.
- Le PHP installé est en version 8.3, alors que le projet exige 8.4 ou plus. Docker est présent
  (le démon se lance à la main) et les images se récupèrent par le miroir `mirror.gcr.io`, Docker
  Hub répondant « trop de requêtes ».

## 14. Glossaire

| Terme | Sens |
|---|---|
| **MX** | Enregistrement DNS qui désigne le serveur recevant le courrier d'un domaine |
| **Reverse DNS (PTR)** | Nom associé à une adresse IP. Les destinataires vérifient qu'il correspond au nom du serveur expéditeur |
| **SPF** | Enregistrement DNS listant les serveurs autorisés à envoyer pour un domaine |
| **DKIM** | Signature cryptographique d'un mail, vérifiable avec une clé publiée dans le DNS du domaine |
| **DMARC** | Règle publiée par un domaine : que faire d'un mail qui ne passe ni SPF ni DKIM à son nom |
| **Enveloppe** | Expéditeur et destinataires annoncés pendant la session SMTP, distincts des en-têtes `From` et `To` |
| **Milter** | Protocole par lequel Postfix soumet un mail à un filtre externe, ici Rspamd |
| **DSN** | Rapport de remise normalisé : délivré, retardé ou refusé |
| **VERP** | Adresse d'expéditeur d'enveloppe unique par envoi, pour savoir à quel envoi un retour se rapporte |
| **Rebond (bounce)** | Refus d'un mail par le serveur du destinataire ; définitif (adresse inexistante) ou temporaire |
| **Boucle de rétroaction (FBL), ARF** | Un fournisseur transmet à l'expéditeur les signalements « spam » de ses utilisateurs, au format ARF |
| **Liste de suppression** | Adresses auxquelles on n'envoie plus, après un refus définitif ou une plainte |
| **Liste noire (DNSBL), PBL** | Listes d'adresses IP consultées par les serveurs de réception. La PBL recense les plages qui ne doivent pas envoyer de mail directement, dont celles des abonnés à domicile |
| **Relais (`relayhost`)** | Serveur par lequel on fait sortir ses mails au lieu de les livrer soi-même |
| **Montée en charge (warm-up)** | Augmenter progressivement le volume depuis une IP neuve, le temps que sa réputation s'établisse |
| **GTUBE** | Chaîne de test que tout filtre antispam doit refuser |
