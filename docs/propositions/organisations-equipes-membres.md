# Propositions — recevoir les mails par organisation, équipe et membre

> **État : tranché et implémenté.** La proposition 3 (« Sous-domaine ») a été retenue, avec des ajustements : voir [Décisions prises](#7-décisions-prises), à la fin. Le fonctionnement réel est décrit dans le [README de l'API](../../api/README.md#organisations-équipes-et-listes), qui fait foi. Les sections 1 à 6 sont gardées telles qu'elles ont été proposées : elles ne décrivent **pas** toutes ce qui a été construit.

## 1. Aujourd'hui

Tous les mails de `*@mail.amnesic.dev` arrivent dans une seule boîte (`mailpit_messages`), et trois sortes d'appelants en voient une partie :

| Qui | Voit | Géré par |
|---|---|---|
| **Administrateur** | Tous les mails | `bin/create-admin.php`, ou promu par un administrateur |
| **Membre** | Les mails de **ses** adresses réservées (50 au plus, une adresse = un seul compte) | Lui-même, après validation de son inscription par un administrateur |
| **Jeton développeur** | Les mails de ses adresses et de ses motifs (`monapp-*@…`) | Un administrateur, seul à créer les jetons |

Ce que ce modèle ne sait pas faire :

- **partager** : deux membres d'une même équipe ne peuvent pas voir les mêmes mails, sauf à devenir administrateurs (et voir alors tout) ;
- **déléguer** : chaque inscription, chaque jeton, chaque motif passe par un administrateur de l'instance ;
- **cloisonner** : sur un domaine unique, la première personne qui réserve `qa@mail.amnesic.dev` l'emporte, et un motif large (`*@mail.amnesic.dev`) donne tout à un jeton ;
- **répartir la place** : la rétention est globale (1000 mails, 7 jours). Un test de charge d'un projet évince les mails de tous les autres.

## 2. Socle commun aux trois propositions

Les trois propositions ne diffèrent que sur un point : **comment une adresse est rattachée à une organisation** (section 3). Tout le reste est identique, et se construit de la même façon.

**Ce qui ne bouge pas.** Mailpit et le relais : ils continuent d'envoyer tous les mails à l'API, qui décide seule qui les voit. Les routes développeurs et le SDK : un jeton garde la même API, seul son périmètre est calculé autrement.

### Organisations, équipes, rôles

| Niveau | Rôle | Voit | Peut |
|---|---|---|---|
| Instance | **Administrateur** (rôle actuel) | Tous les mails | Créer les organisations, tout gérer, page Statut |
| Organisation | **Responsable** | Tous les mails de l'organisation | Créer les équipes, inviter et valider les membres, créer les jetons de l'organisation |
| Équipe | **Membre de l'équipe** | Les mails des adresses de l'équipe | — |
| Compte | **Membre** | Ses adresses personnelles, celles de ses équipes, les adresses communes de l'organisation | Réserver des adresses personnelles |

Une seule règle de visibilité, à trois niveaux d'adresses :

> Un compte voit un mail si l'un de ses destinataires (`To`, `Cc`, `Bcc`) est **une de ses adresses personnelles**, **une adresse d'une de ses équipes**, ou **une adresse commune de son organisation**. Un responsable voit toutes les adresses de son organisation.

### Tables

```sql
CREATE TABLE mailpit_organizations (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(63)  NOT NULL COMMENT 'acme : minuscules, chiffres, tirets',
    name       VARCHAR(255) NOT NULL,
    created_at DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id), UNIQUE KEY uq_slug (slug)
);

CREATE TABLE mailpit_organization_members (
    organization_id INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    role            ENUM('owner', 'member') NOT NULL DEFAULT 'member' COMMENT 'owner = responsable',
    PRIMARY KEY (organization_id, user_id), KEY idx_user (user_id)
);

CREATE TABLE mailpit_teams (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id INT UNSIGNED NOT NULL,
    slug            VARCHAR(63)  NOT NULL COMMENT 'qa',
    name            VARCHAR(255) NOT NULL,
    PRIMARY KEY (id), UNIQUE KEY uq_org_slug (organization_id, slug)
);

CREATE TABLE mailpit_team_members (
    team_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (team_id, user_id), KEY idx_user (user_id)
);

-- Jetons délégués : NULL = jeton d'instance (ceux d'aujourd'hui, administrateurs seulement).
ALTER TABLE mailpit_tokens
    ADD COLUMN organization_id INT UNSIGNED NULL,
    ADD COLUMN team_id         INT UNSIGNED NULL;
```

(Clés étrangères `ON DELETE CASCADE` omises pour la lisibilité.)

### Jetons délégués

Un jeton appartient à une organisation, et éventuellement à une équipe. Le responsable le crée lui-même, sans passer par un administrateur. Ses adresses et ses motifs doivent rester **dans l'espace de son propriétaire** : c'est ce contrôle qui rend la délégation sûre, et c'est lui qui distingue le plus les trois propositions. Les jetons existants deviennent des « jetons d'instance », inchangés.

### Inscription

Un lien d'invitation par organisation (`/v1/app/signup?invite=…`) : le compte créé est rattaché à l'organisation, et c'est son **responsable** qui le valide, plus un administrateur de l'instance. Sans invitation, rien ne change : un administrateur valide, puis rattache le compte à une organisation.

### Deux effets de bord à traiter

- **Suppression.** Aujourd'hui, supprimer un mail reçu par plusieurs adresses l'efface pour tout le monde. Entre organisations, c'est un pouvoir de trop : un membre d'Acme effacerait un mail aussi adressé à Globex. Proposé : un non-administrateur ne retire que **ses** destinataires (`mailpit_message_recipients`), et le mail disparaît quand il n'en reste aucun.
- **Rétention par organisation.** Un plafond par organisation (`mailpit_organizations.max_messages`) demande de connaître l'organisation d'un mail **à son arrivée** : une colonne `organization_id` dans `mailpit_message_recipients`, remplie par `CreateMessageAction`. Possible avec les propositions 2 et 3, pas proprement avec la 1.

## 3. Trois façons de rattacher une adresse à une organisation

### Proposition 1 — « Partage » : réserver pour soi, pour son équipe ou pour son organisation

Le domaine reste plat. La page **Adresses** gagne un choix à la réservation : *pour moi*, *pour l'équipe QA*, *pour toute l'organisation*.

```
qa-inscription@mail.amnesic.dev   réservée par Alice pour l'équipe QA  → toute l'équipe la voit
alice-test@mail.amnesic.dev       réservée par Alice pour elle         → elle seule (et le responsable)
```

- **Changements** : `mailpit_user_addresses` devient une table de propriétaires (`address`, `organization_id`, `team_id` ou `user_id`). `MessagesController::scope()` renvoie l'union des trois niveaux au lieu des seules adresses du compte. Aucune convention, aucune infrastructure.
- **Pour** : le plus petit chantier. Les réservations actuelles deviennent des adresses personnelles, sans migration des usages.
- **Contre** :
  - pas de cloisonnement : toutes les organisations se partagent le même espace, premier arrivé, premier servi ;
  - pas de motif pour une équipe. Les tests qui créent une adresse par exécution (`monapp-7f3a9c@…`) ont besoin d'un motif, et rien ne dit à qui appartient `test-*@…` si deux organisations le demandent : il faut un arbitrage par un administrateur, donc pas de vraie délégation des jetons ;
  - pas de rétention par organisation (l'appartenance d'une adresse change au fil des réservations).

### Proposition 2 — « Préfixe » : l'organisation et l'équipe au début de l'adresse

L'adresse dit elle-même à qui elle appartient, par une convention dans la partie avant le `@` :

```
acme.<libre>@mail.amnesic.dev        organisation Acme
acme.qa.<libre>@mail.amnesic.dev     équipe QA d'Acme
acme.qa.inscription-42@mail.amnesic.dev
```

- **Changements** : une fonction « espace de cette adresse » (premier segment = organisation, deuxième = équipe s'il porte le nom d'une équipe). Le périmètre d'un compte devient une liste de motifs (`acme.qa.*@…`), que `MessageRepository::list()` sait déjà filtrer. Un jeton d'équipe est limité, par simple contrôle de préfixe, à `acme.qa.*@…`. Aucune infrastructure.
- **Pour** : cloisonnement par construction, adresses illimitées sans réservation, délégation des jetons vérifiable, rétention par organisation possible.
- **Contre** :
  - les adresses s'allongent (`acme.qa.inscription-42@mail.amnesic.dev`) ;
  - l'espace des organisations est **le même** que celui des adresses actuelles : créer l'organisation `john` s'approprierait un `john.doe@mail.amnesic.dev` déjà réservé. Il faut refuser un slug qui recouvre une réservation ou un motif existant, et tenir une liste de slugs interdits ;
  - la convention est invisible pour qui ne la connaît pas : une faute de frappe dans le préfixe envoie le mail « à personne ».

### Proposition 3 — « Sous-domaine » : un domaine par organisation

Chaque organisation reçoit sur son propre sous-domaine. Les équipes y sont un préfixe.

```
<libre>@acme.mail.amnesic.dev        organisation Acme
qa.<libre>@acme.mail.amnesic.dev     équipe QA d'Acme
qa.inscription-42@acme.mail.amnesic.dev
<libre>@mail.amnesic.dev             espace historique, inchangé
```

- **Changements d'infrastructure**, une seule fois, puis plus rien par organisation :
  - zone DNS OVH : un MX joker, sous-domaine `*.mail`, priorité `10`, cible `mail.amnesic.dev.` ;
  - Mailpit : `MP_SMTP_ALLOWED_RECIPIENTS=@([a-z0-9-]+\.)?mail\.amnesic\.dev$`, puis redémarrage ;
  - le certificat TLS ne change pas : il porte le nom du serveur MX, pas celui des domaines reçus ;
  - Parties 1 et 2 du tuto à compléter.
- **Changements de code** : l'organisation d'une adresse est le premier label de son domaine. `AddressPattern` gère déjà `*@acme.mail.amnesic.dev` et `qa.*@acme.mail.amnesic.dev` (joker avant le `@`, domaine exact) : le moteur de motifs n'est pas touché. Un réglage donne le domaine de base (`mail.amnesic.dev`).
- **Pour** :
  - vrai cloisonnement : deux organisations ne peuvent pas se marcher dessus, ni marcher sur l'existant ;
  - **aucune migration** : `*@mail.amnesic.dev` reste l'espace historique, avec ses réservations et ses jetons actuels ;
  - adresses courtes et lisibles, l'organisation se voit d'un coup d'œil ;
  - le motif le plus large d'une organisation (`*@acme.mail.amnesic.dev`) est sans danger, là où `*@mail.amnesic.dev` montre aujourd'hui tout à un jeton ;
  - rétention par organisation simple (le domaine suffit).
- **Contre** :
  - il faut toucher au DNS et à la configuration de Mailpit (une fois) ;
  - le slug doit être un label DNS, avec des noms interdits (`www`, `mx`, `api`, `admin`…) ;
  - Mailpit accepte alors les mails de n'importe quel sous-domaine, même sans organisation : ils sont gardés « non attribués » (visibles des administrateurs, purgés par la rétention) ;
  - renommer une organisation change toutes ses adresses (vrai aussi pour la proposition 2).

Dans les propositions 2 et 3, les **adresses personnelles** restent des réservations (la page **Adresses** actuelle), limitées à l'espace de son organisation : la règle la plus précise l'emporte (réservation personnelle, puis équipe, puis organisation).

## 4. Comparatif

| | 1 — Partage | 2 — Préfixe | 3 — Sous-domaine |
|---|---|---|---|
| Exemple (équipe QA d'Acme) | `qa-x@mail.amnesic.dev` (réservée) | `acme.qa.x@mail.amnesic.dev` | `qa.x@acme.mail.amnesic.dev` |
| Cloisonnement entre organisations | Non | Oui, sauf avec l'existant | Oui |
| Adresses à la volée pour une équipe | Non (réservation une à une) | Oui | Oui |
| Jetons créés par le responsable | Adresses réservées seulement | Oui | Oui |
| Rétention par organisation | Non | Oui | Oui |
| Migration de l'existant | Aucune | Conflits de slugs à gérer | Aucune |
| Infrastructure | Aucune | Aucune | 1 MX joker + 1 ligne Mailpit |
| Chantier | Petit | Moyen | Moyen, plus l'infrastructure |

## 5. Recommandation

**Proposition 3**, avec le préfixe d'équipe et les réservations personnelles. C'est la seule où l'existant et le nouveau ne se touchent pas : le domaine actuel continue de fonctionner tel quel, et chaque organisation arrive dans un espace vide qui lui appartient entièrement. Le prix est un enregistrement DNS et une ligne de configuration, posés une fois.

Si toucher au DNS ou à Mailpit n'est pas souhaitable, la **proposition 2** donne presque les mêmes droits, au prix d'adresses plus longues et d'une règle sur les slugs. La **proposition 1** ne règle que le partage : elle ne vaut que si le cloisonnement et les jetons délégués ne sont pas un besoin.

Découpage proposé, chaque lot livrable seul :

1. **Organisations et rôles** : tables, pages d'administration (créer une organisation, y rattacher des comptes, nommer un responsable). La visibilité des mails ne change pas encore.
2. **Rattachement des adresses** (proposition retenue) : le responsable voit son organisation, les membres ses adresses communes et leurs réservations personnelles.
3. **Équipes** : création par le responsable, membres, adresses d'équipe.
4. **Jetons délégués** : création par le responsable, limités à l'espace de l'organisation ou d'une équipe.
5. **Invitations, suppression par périmètre, rétention par organisation.**

## 6. Questions à trancher

1. **Quelle proposition ?** (recommandée : la 3)
2. **Un compte dans plusieurs organisations ?** Les tables le permettent. Par défaut : oui, avec un sélecteur d'organisation dans le menu seulement pour les comptes concernés.
3. **Adresses de l'organisation hors équipe et non réservées** : visibles de tous ses membres (par défaut), ou des seuls responsables ?
4. **Adresses personnelles** : visibles aussi du responsable (par défaut : oui, c'est une boîte de test), ou strictement privées ?
5. **Un rôle « référent d'équipe »** qui gère les membres et les jetons de son équipe, ou le responsable de l'organisation suffit-il pour commencer (par défaut : il suffit) ?
6. **Qui crée les organisations ?** Un administrateur de l'instance (par défaut), ou libre-service à l'inscription ?
7. **Suppression** : par périmètre comme proposé en section 2, ou garder « supprimé pour tout le monde » ?

## 7. Décisions prises

| Question | Décision | Ce qui a été construit |
|---|---|---|
| 1. Quelle proposition ? | La 3, **sous-domaines**, et d'autres domaines possibles (`fly.gutilabcloud.com`) | Une organisation possède un ou plusieurs **domaines** entiers (20 au plus), sous-domaine du domaine de test ou tout autre domaine. Un domaine n'appartient qu'à une organisation |
| 2. Plusieurs organisations par compte ? | Oui | Rôle propre à chaque organisation. Pas de sélecteur : la barre latérale a une section par organisation du compte, et **Mails** réunit leurs mails (**Administration › Organisations** les liste toutes, pour les super administrateurs) |
| 3. Adresses hors équipe | Sans objet | Pas d'« adresse commune » : hors du préfixe d'une équipe, seuls les administrateurs de l'organisation voient les mails du domaine |
| 4. Adresses personnelles | Supprimées | Les adresses réservées par compte n'existent plus (table `mailpit_user_addresses` supprimée par la migration). Elles sont remplacées par l'**abonnement à une liste** : un compte sans organisation ne voit aucun mail |
| 5. Un rôle par équipe ? | Oui : **manager d'équipe** | Quatre rôles : super administrateur, administrateur d'organisation, manager d'équipe, membre d'équipe |
| 6. Qui crée les organisations ? | Le **super administrateur** | L'ancien rôle « administrateur » de l'instance, renommé à l'affichage |
| 7. Suppression | Non tranchée | Inchangée : un mail supprimé l'est pour tout le monde |

Ce qui diffère des sections 2 et 3 :

- **Équipe = préfixe réservé** (`qa-` → `qa-*@domaine`, sur chaque domaine de l'organisation), fixé à la création, sans chevauchement entre équipes ;
- **Listes de mails** : un manager regroupe des adresses et des motifs de l'espace de son équipe dans une liste nommée ; les membres s'y **abonnent** eux-mêmes pour voir ses mails. C'est ce qui remplace les « adresses d'équipe » et les réservations de la proposition ;
- **Jetons de liste** au lieu des jetons délégués : tout membre de l'équipe crée un jeton pour une liste ; il suit le contenu de la liste ;
- **Plus de jetons d'instance** : le jeton de liste est devenu la seule sorte de jeton développeur. La page **Tokens** des super administrateurs et la table `mailpit_token_addresses` ont disparu (migration `2026-12-list-tokens.sql`, qui supprime les jetons d'instance existants). Un jeton **suit son créateur** : il n'existe que tant que celui-ci voit l'équipe de la liste (membre de l'équipe, administrateur de l'organisation ou super administrateur), et il est supprimé dès que ce n'est plus le cas (retrait de l'équipe ou de l'organisation, rétrogradation, compte supprimé) ;
- **Limites** : 4096 mails gardés 7 jours, 8 Mo par corps de mail, 8 Mo par pièce jointe, 255 adresses et motifs par liste, un seul joker `*` par motif ;
- **Connexion au Dashboard** : 5 échecs en 24 heures pour un identifiant le bloquent 72 heures depuis l'adresse (remis à zéro par une connexion réussie) ; 30 échecs en 24 heures depuis une adresse la bannissent sans limite de durée (jamais remis à zéro) ;
- **Tables** : `mailpit_organizations`, `mailpit_organization_domains`, `mailpit_organization_members`, `mailpit_teams`, `mailpit_team_members`, `mailpit_lists`, `mailpit_list_addresses`, `mailpit_list_subscribers`, deux colonnes sur `mailpit_tokens` (`list_id`, `created_by`, obligatoires depuis `2026-12-list-tokens.sql`), la table `mailpit_login_blocks` et la colonne `mailpit_login_attempts.cleared` ; `mailpit_user_addresses` et `mailpit_token_addresses` disparaissent.

Restent à faire, si le besoin se confirme (lot 5 de la section 5) : invitations par lien, suppression par périmètre, rétention et quotas par organisation, journal des actions consultable dans le Dashboard.
