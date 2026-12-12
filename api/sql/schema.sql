-- Schéma MySQL 8.4 de l'API webhook Mailpit.
-- À importer une fois via phpMyAdmin (Espace client OVH > Bases de données > « Aller sur phpMyAdmin » > Importer).

CREATE TABLE IF NOT EXISTS mailpit_messages (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    mailpit_id    VARCHAR(64)     NOT NULL                COMMENT 'ID du message dans Mailpit',
    message_id    VARCHAR(998)    NOT NULL DEFAULT ''     COMMENT 'En-tête Message-ID',
    from_name     VARCHAR(255)    NOT NULL DEFAULT '',
    from_address  VARCHAR(320)    NOT NULL DEFAULT '',
    to_addresses  JSON            NOT NULL                COMMENT '[{"name": "...", "address": "..."}]',
    cc_addresses  JSON            NOT NULL,
    bcc_addresses JSON            NOT NULL,
    reply_to      JSON            NOT NULL,
    subject       VARCHAR(998)    NOT NULL DEFAULT '',
    snippet       TEXT            NOT NULL                COMMENT 'Début du texte (250 caractères max côté Mailpit)',
    text_body     MEDIUMTEXT      NULL                    COMMENT 'Corps texte (envoyé par le relais)',
    html_body     MEDIUMTEXT      NULL                    COMMENT 'Corps HTML (envoyé par le relais)',
    headers       JSON            NULL                    COMMENT 'Tous les en-têtes : {"Nom": ["valeur", …]} (envoyé par le relais)',
    return_path   VARCHAR(320)    NOT NULL DEFAULT ''     COMMENT 'En-tête Return-Path',
    message_date  DATETIME(6)     NULL                    COMMENT 'En-tête Date du mail (UTC)',
    tags          JSON            NOT NULL,
    size          BIGINT UNSIGNED NOT NULL DEFAULT 0      COMMENT 'Taille totale en octets',
    attachments   INT UNSIGNED    NOT NULL DEFAULT 0      COMMENT 'Nombre de pièces jointes',
    smtp_username VARCHAR(255)    NULL                    COMMENT 'Utilisateur SMTP authentifié, le cas échéant',
    mailpit_label VARCHAR(255)    NULL                    COMMENT 'En-tête Mailpit-Label (option MP_LABEL)',
    created_at    DATETIME(6)     NOT NULL                COMMENT 'Réception par Mailpit (UTC)',
    received_at   DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6) COMMENT 'Réception par l''API (UTC)',
    source_ip     VARCHAR(45)     NOT NULL                COMMENT 'IP ayant appelé le webhook',
    payload       JSON            NOT NULL                COMMENT 'Corps brut du webhook (sans Text, HTML ni Headers)',
    completed_at  DATETIME(6)     NULL                    COMMENT 'Toutes les pièces annoncées sont enregistrées (UTC). NULL = mail incomplet',
    truncated     TINYINT(1)      NOT NULL DEFAULT 0      COMMENT '1 = corps (et en-têtes) raccourcis par le relais : mail trop volumineux pour max_body_size',
    PRIMARY KEY (id),
    UNIQUE KEY uq_mailpit_id (mailpit_id),
    KEY idx_created_at (created_at),
    KEY idx_from_address (from_address),
    KEY idx_completed_at (completed_at)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Pièces jointes et images intégrées au HTML de chaque message.
-- Le contenu est dans un fichier (storage_dir/<mailpit_id>/…), pas dans la base.
CREATE TABLE IF NOT EXISTS mailpit_parts (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    message_id   BIGINT UNSIGNED NOT NULL               COMMENT 'mailpit_messages.id',
    part_id      VARCHAR(50)     NOT NULL               COMMENT 'PartID Mailpit (« 2 », « 1.3 »…)',
    kind         ENUM('attachment', 'inline') NOT NULL  COMMENT 'inline = image intégrée au HTML (cid:…)',
    file_name    VARCHAR(255)    NOT NULL DEFAULT ''    COMMENT 'Nom de fichier d''origine',
    content_type VARCHAR(255)    NOT NULL DEFAULT '',
    content_id   VARCHAR(255)    NOT NULL DEFAULT ''    COMMENT 'Content-ID, référencé par cid:… dans le HTML',
    size         BIGINT UNSIGNED NOT NULL DEFAULT 0     COMMENT 'Taille en octets',
    status       ENUM('pending', 'stored', 'too_large') NOT NULL DEFAULT 'pending'
                                                        COMMENT 'pending = annoncée, contenu pas encore reçu ; too_large = au-delà de la limite, non enregistrée',
    sha256       CHAR(64)        NULL                   COMMENT 'Empreinte du contenu enregistré',
    storage_path VARCHAR(255)    NULL                   COMMENT 'Fichier, relatif à storage_dir',
    stored_at    DATETIME(6)     NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_message_part (message_id, part_id),
    KEY idx_status (status),
    CONSTRAINT fk_parts_message FOREIGN KEY (message_id) REFERENCES mailpit_messages (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Destinataires de chaque message (To, Cc, Bcc), en minuscules : permet de retrouver
-- rapidement les mails d'une adresse (jetons développeurs, GET /v1/messages?address=…).
CREATE TABLE IF NOT EXISTS mailpit_message_recipients (
    message_id BIGINT UNSIGNED NOT NULL COMMENT 'mailpit_messages.id',
    address    VARCHAR(320)    NOT NULL COMMENT 'Adresse e-mail, en minuscules',
    PRIMARY KEY (message_id, address),
    KEY idx_address (address, message_id),
    CONSTRAINT fk_recipients_message FOREIGN KEY (message_id) REFERENCES mailpit_messages (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Comptes du Dashboard (/v1/app). Mot de passe haché avec password_hash().
--  - super administrateurs (role = 'admin') : tous les mails, comptes, organisations, page Statut.
--    Créés avec « php bin/create-admin.php » (voir le README), ou promus par un autre super
--    administrateur.
--  - membres (role = 'member') : les mails que leur donnent
--    leurs organisations et leurs équipes (voir mailpit_organization_members). Ils s'inscrivent eux-mêmes
--    (/v1/app/signup) et ne peuvent se connecter qu'une fois leur compte validé par un super administrateur.
CREATE TABLE IF NOT EXISTS mailpit_users (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username             VARCHAR(255) NOT NULL,
    password             VARCHAR(255) NOT NULL COMMENT 'Haché (password_hash), jamais en clair',
    role                 ENUM('admin', 'member') NOT NULL DEFAULT 'member'
                                                 COMMENT 'admin = administrateur ; member = membre (mails de ses adresses réservées)',
    status               ENUM('pending', 'active') NOT NULL DEFAULT 'pending'
                                                 COMMENT 'pending = inscription en attente de validation par un administrateur',
    must_change_password TINYINT(1)   NOT NULL DEFAULT 0
                                                 COMMENT '1 = mot de passe provisoire (réinitialisé par un administrateur), à changer à la connexion',
    created_at           DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    approved_at          DATETIME(6)  NULL       COMMENT 'Validation de l''inscription par un administrateur (UTC)',
    signup_ip            VARCHAR(45)  NULL       COMMENT 'Adresse de l''inscription (IPv4, ou préfixe /64 d''une IPv6). NULL = compte créé par bin/create-admin.php',
    PRIMARY KEY (id),
    UNIQUE KEY uq_username (username),
    KEY idx_status (status),
    KEY idx_signup_ip_created_at (signup_ip, created_at)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Organisations : chacune reçoit ses mails sur ses propres domaines (un sous-domaine du domaine de
-- test, « acme.mail.amnesic.dev », ou tout autre domaine dirigé vers Mailpit, « fly.gutilabcloud.com »).
-- Créées par un super administrateur (mailpit_users.role = 'admin').
CREATE TABLE IF NOT EXISTS mailpit_organizations (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name       VARCHAR(100) NOT NULL,
    created_at DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_name (name)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Domaines de chaque organisation. Un domaine n'appartient qu'à une organisation (clé primaire) :
-- tous les mails de « *@domaine » sont les siens.
CREATE TABLE IF NOT EXISTS mailpit_organization_domains (
    domain          VARCHAR(253) NOT NULL COMMENT 'Nom de domaine complet, en minuscules',
    organization_id INT UNSIGNED NOT NULL COMMENT 'mailpit_organizations.id',
    created_at      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (domain),
    KEY idx_organization (organization_id),
    CONSTRAINT fk_organization_domains_organization FOREIGN KEY (organization_id) REFERENCES mailpit_organizations (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Comptes de chaque organisation (un compte peut appartenir à plusieurs organisations).
--  - 'admin'  : administrateur de l'organisation, voit tous les mails de ses domaines, gère ses
--               membres et ses équipes ;
--  - 'member' : peut être ajouté à ses équipes.
CREATE TABLE IF NOT EXISTS mailpit_organization_members (
    organization_id INT UNSIGNED NOT NULL COMMENT 'mailpit_organizations.id',
    user_id         INT UNSIGNED NOT NULL COMMENT 'mailpit_users.id',
    role            ENUM('admin', 'member') NOT NULL DEFAULT 'member',
    created_at      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (organization_id, user_id),
    KEY idx_user (user_id),
    CONSTRAINT fk_organization_members_organization FOREIGN KEY (organization_id) REFERENCES mailpit_organizations (id) ON DELETE CASCADE,
    CONSTRAINT fk_organization_members_user FOREIGN KEY (user_id) REFERENCES mailpit_users (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Équipes d'une organisation. Chacune réserve un préfixe d'adresses : l'équipe au préfixe « qa- »
-- possède « qa-*@domaine », sur chaque domaine de l'organisation. Deux préfixes d'une même
-- organisation ne se recouvrent jamais (« qa- » et « qa-mobile- » : refusé par l'application).
CREATE TABLE IF NOT EXISTS mailpit_teams (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    organization_id INT UNSIGNED NOT NULL COMMENT 'mailpit_organizations.id',
    name            VARCHAR(100) NOT NULL,
    prefix          VARCHAR(32)  NOT NULL COMMENT 'Début de la partie locale des adresses de l''équipe, en minuscules',
    created_at      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_organization_name (organization_id, name),
    UNIQUE KEY uq_organization_prefix (organization_id, prefix),
    CONSTRAINT fk_teams_organization FOREIGN KEY (organization_id) REFERENCES mailpit_organizations (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Comptes de chaque équipe, pris parmi ceux de son organisation.
--  - 'manager' : voit tous les mails du préfixe de l'équipe, gère ses membres et ses listes ;
--  - 'member'  : s'abonne aux listes de l'équipe, et crée des jetons pour elles.
CREATE TABLE IF NOT EXISTS mailpit_team_members (
    team_id    INT UNSIGNED NOT NULL COMMENT 'mailpit_teams.id',
    user_id    INT UNSIGNED NOT NULL COMMENT 'mailpit_users.id',
    role       ENUM('manager', 'member') NOT NULL DEFAULT 'member',
    created_at DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (team_id, user_id),
    KEY idx_user (user_id),
    CONSTRAINT fk_team_members_team FOREIGN KEY (team_id) REFERENCES mailpit_teams (id) ON DELETE CASCADE,
    CONSTRAINT fk_team_members_user FOREIGN KEY (user_id) REFERENCES mailpit_users (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Listes de mails d'une équipe, créées par un manager : un nom, et des adresses (mailpit_list_addresses).
CREATE TABLE IF NOT EXISTS mailpit_lists (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    team_id    INT UNSIGNED NOT NULL COMMENT 'mailpit_teams.id',
    name       VARCHAR(100) NOT NULL,
    created_at DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_team_name (team_id, name),
    CONSTRAINT fk_lists_team FOREIGN KEY (team_id) REFERENCES mailpit_teams (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Adresses et motifs (« qa-inscription-*@domaine ») de chaque liste : toujours sous le préfixe de
-- l'équipe, sur un domaine de son organisation.
CREATE TABLE IF NOT EXISTS mailpit_list_addresses (
    list_id    INT UNSIGNED NOT NULL COMMENT 'mailpit_lists.id',
    address    VARCHAR(320) NOT NULL COMMENT 'Adresse e-mail ou motif, en minuscules',
    created_at DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (list_id, address),
    CONSTRAINT fk_list_addresses_list FOREIGN KEY (list_id) REFERENCES mailpit_lists (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Abonnés de chaque liste : un membre de l'équipe abonné voit, dans Messages, les mails de la liste.
CREATE TABLE IF NOT EXISTS mailpit_list_subscribers (
    list_id    INT UNSIGNED NOT NULL COMMENT 'mailpit_lists.id',
    user_id    INT UNSIGNED NOT NULL COMMENT 'mailpit_users.id',
    created_at DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (list_id, user_id),
    KEY idx_user (user_id),
    CONSTRAINT fk_list_subscribers_list FOREIGN KEY (list_id) REFERENCES mailpit_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_list_subscribers_user FOREIGN KEY (user_id) REFERENCES mailpit_users (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Échecs de connexion au Dashboard, comptés sur 24 heures (IPv6 : par préfixe /64) : 5 pour un
-- identifiant depuis une même adresse le bloquent 72 heures depuis cette adresse, 30 pour une adresse,
-- tous identifiants confondus, la bannissent (voir mailpit_login_blocks).
CREATE TABLE IF NOT EXISTS mailpit_login_attempts (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username     VARCHAR(255)    NOT NULL COMMENT 'Identifiant saisi, en minuscules (même s''il n''existe pas)',
    ip           VARCHAR(45)     NOT NULL,
    ip_key       VARCHAR(45)     NOT NULL COMMENT 'Adresse comptée : IPv4 exacte, ou préfixe /64 d''une IPv6',
    attempted_at DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    cleared      TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '1 = suivi d''une connexion réussie : ne compte plus pour l''identifiant, toujours pour l''adresse',
    PRIMARY KEY (id),
    KEY idx_ip_key_date (ip_key, attempted_at),
    KEY idx_username_ip_key_date (username, ip_key, attempted_at),
    KEY idx_attempted_at (attempted_at)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Blocages de connexion au Dashboard, posés par les échecs de mailpit_login_attempts :
--  - un identifiant depuis une adresse (username renseigné), jusqu'à blocked_until : 72 heures ;
--  - une adresse bannie (username vide, blocked_until NULL) : tous les identifiants, sans limite de
--    durée. Pour la débannir : DELETE FROM mailpit_login_blocks WHERE ip_key = '…';
CREATE TABLE IF NOT EXISTS mailpit_login_blocks (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ip_key        VARCHAR(45)     NOT NULL COMMENT 'Adresse bloquée : IPv4 exacte, ou préfixe /64 d''une IPv6',
    username      VARCHAR(255)    NOT NULL DEFAULT '' COMMENT 'Identifiant bloqué depuis cette adresse. Vide = adresse bannie, tous identifiants',
    blocked_at    DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    blocked_until DATETIME(6)     NULL COMMENT 'Fin du blocage. NULL = sans limite de durée (adresse bannie)',
    PRIMARY KEY (id),
    UNIQUE KEY uniq_ip_key_username (ip_key, username),
    KEY idx_blocked_until (blocked_until)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Jetons des développeurs : chacun est celui d'une liste de mails, créé sur sa page par un compte qui
-- voit l'équipe (membre de l'équipe, administrateur de son organisation ou super administrateur). Il
-- lit (et supprime) les mails des adresses et des motifs de la liste (mailpit_list_addresses), tels
-- qu'ils sont au moment de l'appel.
-- Seule l'empreinte SHA-256 du jeton est gardée : il n'est affiché qu'une fois, à sa création.
-- Un jeton suit son créateur : il n'existe que tant que ce compte voit l'équipe de la liste. Retiré
-- de l'équipe ou de l'organisation, ou rétrogradé, le compte perd ses jetons des équipes qu'il ne
-- voit plus (supprimés par l'application) ; son compte supprimé, tous ses jetons le sont
-- (fk_tokens_created_by).
-- Limite de requêtes : un seau de tokens.rate_limit requêtes par jeton (config.php, 120 par
-- défaut ; rate_remaining). Toutes les 2 minutes, les seaux de tous les jetons sont remplis
-- ensemble, par une seule requête UPDATE (mailpit_token_refill ; voir TokenRepository::take).
-- Au-delà : 429.
CREATE TABLE IF NOT EXISTS mailpit_tokens (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name           VARCHAR(255) NOT NULL                COMMENT 'Nom libre (projet, développeur…)',
    token_hash     CHAR(64)     NOT NULL                COMMENT 'SHA-256 du jeton, en hexadécimal',
    token_hint     VARCHAR(16)  NOT NULL                COMMENT 'Début du jeton, pour le reconnaître',
    created_at     DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    last_used_at   DATETIME(6)  NULL,
    rate_remaining INT UNSIGNED NULL                    COMMENT 'Limite de requêtes : reste du seau jusqu''à la prochaine recharge (NULL : seau plein)',
    list_id        INT UNSIGNED NOT NULL                COMMENT 'mailpit_lists.id : la liste du jeton',
    created_by     INT UNSIGNED NOT NULL                COMMENT 'mailpit_users.id : le compte qui a créé le jeton',
    PRIMARY KEY (id),
    UNIQUE KEY uq_token_hash (token_hash),
    KEY idx_list (list_id),
    KEY idx_created_by (created_by),
    CONSTRAINT fk_tokens_list FOREIGN KEY (list_id) REFERENCES mailpit_lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_tokens_created_by FOREIGN KEY (created_by) REFERENCES mailpit_users (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Recharge des seaux des jetons (limite de requêtes, voir mailpit_tokens) : une seule ligne
-- (id = 1), l'heure de la dernière recharge. La première requête d'un jeton qui la trouve vieille de
-- 2 minutes remplit les seaux de tous les jetons. L'application crée la ligne si elle manque.
CREATE TABLE IF NOT EXISTS mailpit_token_refill (
    id          TINYINT UNSIGNED NOT NULL COMMENT 'Toujours 1',
    refilled_at DATETIME(6)      NOT NULL COMMENT 'Dernière recharge de tous les seaux (UTC, heure de MySQL)',
    PRIMARY KEY (id)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;

-- Pings de santé du relais (POST /v1/health, toutes les 30 secondes) : page « Statut » du Dashboard.
-- Les lignes de plus de 48 heures sont supprimées à chaque ping.
CREATE TABLE IF NOT EXISTS mailpit_health_pings (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    received_at DATETIME(6)     NOT NULL DEFAULT CURRENT_TIMESTAMP(6) COMMENT 'Réception par l''API (UTC)',
    latency_ms  INT UNSIGNED    NULL     COMMENT 'Aller-retour HTTP du ping précédent, mesuré par le relais (ms). NULL = inconnu',
    pending     INT UNSIGNED    NULL     COMMENT 'Mails en attente dans Mailpit. NULL = Mailpit injoignable',
    failed      INT UNSIGNED    NULL     COMMENT 'Mails refusés par l''API (tag relay-failed). NULL = Mailpit injoignable',
    source_ip   VARCHAR(45)     NOT NULL COMMENT 'IP du relais',
    label       VARCHAR(255)    NULL     COMMENT 'En-tête Mailpit-Label (RELAY_LABEL)',
    PRIMARY KEY (id),
    KEY idx_received_at (received_at)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;
