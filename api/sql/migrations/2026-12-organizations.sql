-- Migration : organisations (domaines), équipes (préfixes réservés), listes de mails et jetons de liste ;
-- fin des adresses réservées par compte ; blocage et bannissement des connexions au Dashboard.
-- Pour une base créée AVANT cette version. Une nouvelle installation n'en a pas besoin :
-- schema.sql contient déjà tout.
-- À importer une fois via phpMyAdmin (onglet Importer), après 2026-12-members.sql.
-- Peut être rejouée sans risque.
--
--  1. les tables des organisations, de leurs domaines et de leurs membres, des équipes et de leurs
--     membres, des listes, de leurs adresses et de leurs abonnés sont créées ;
--  2. mailpit_tokens reçoit les colonnes list_id (jeton d'une liste) et created_by (son créateur).
--     Les jetons existants restent des jetons d'instance (list_id NULL), inchangés ;
--  3. mailpit_login_attempts reçoit la colonne cleared, et la table mailpit_login_blocks est créée
--     (identifiants bloqués 72 heures depuis une adresse, adresses bannies) ;
--  4. ⚠️ la table mailpit_user_addresses est SUPPRIMÉE, avec les adresses que les comptes avaient
--     réservées : un compte ne voit plus que les mails des listes de ses équipes. Les mails, eux,
--     ne sont pas touchés. Pour garder la liste des réservations, exportez la table avant.
--
-- Comptes, jetons d'instance et mails sont gardés tels quels.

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

-- 2. Colonnes list_id et created_by de mailpit_tokens, leurs index et leurs clés étrangères.
-- MySQL ne connaît pas « ADD COLUMN IF NOT EXISTS » : chaque modification n'est lancée que si
-- information_schema montre qu'elle manque encore.
SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD COLUMN list_id INT UNSIGNED NULL COMMENT ''mailpit_lists.id : jeton d''''une liste. NULL = jeton d''''instance'' AFTER last_used_at',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME = 'list_id'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD COLUMN created_by INT UNSIGNED NULL COMMENT ''mailpit_users.id du créateur d''''un jeton de liste. NULL = compte supprimé, ou jeton d''''instance'' AFTER list_id',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME = 'created_by'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE mailpit_tokens ADD KEY idx_list (list_id)', 'DO 0')
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND INDEX_NAME = 'idx_list'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE mailpit_tokens ADD KEY idx_created_by (created_by)', 'DO 0')
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND INDEX_NAME = 'idx_created_by'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD CONSTRAINT fk_tokens_list FOREIGN KEY (list_id) REFERENCES mailpit_lists (id) ON DELETE CASCADE',
        'DO 0')
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND CONSTRAINT_NAME = 'fk_tokens_list'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD CONSTRAINT fk_tokens_created_by FOREIGN KEY (created_by) REFERENCES mailpit_users (id) ON DELETE SET NULL',
        'DO 0')
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND CONSTRAINT_NAME = 'fk_tokens_created_by'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- 3. Connexion au Dashboard : colonne cleared de mailpit_login_attempts (échec suivi d'une connexion
-- réussie : il ne compte plus pour l'identifiant, toujours pour l'adresse), et table des blocages.
SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_login_attempts ADD COLUMN cleared TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = suivi d''''une connexion réussie : ne compte plus pour l''''identifiant, toujours pour l''''adresse'' AFTER attempted_at',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_login_attempts' AND COLUMN_NAME = 'cleared'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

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

-- 4. Fin des adresses réservées par compte.
DROP TABLE IF EXISTS mailpit_user_addresses;
