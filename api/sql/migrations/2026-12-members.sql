-- Migration : membres du Dashboard (inscription validée par un administrateur, adresses réservées).
-- Pour une base créée AVANT cette version (table mailpit_admins).
-- Une nouvelle installation n'en a pas besoin : schema.sql contient déjà tout.
-- À importer une fois via phpMyAdmin (onglet Importer), après 2026-11-message-truncated.sql.
-- Peut être rejouée sans risque.
--
--  1. la table mailpit_admins est renommée en mailpit_users : les comptes existants sont gardés,
--     avec leur mot de passe ;
--  2. elle reçoit les colonnes role, status, must_change_password, created_at, approved_at et
--     signup_ip. Les comptes existants deviennent des administrateurs actifs (role = 'admin',
--     status = 'active') ; un compte ajouté ensuite sans préciser ces colonnes est un membre en
--     attente de validation ;
--  3. la table mailpit_user_addresses (adresses réservées par chaque compte) est créée.
--
-- ⚠️ Une ancienne requête « INSERT INTO mailpit_admins … » (bin/create-admin.php d'une version
-- précédente) ne fonctionne plus : relancez le nouveau script, qui écrit dans mailpit_users.
--
-- MySQL ne connaît ni « ADD COLUMN IF NOT EXISTS » ni « RENAME TABLE IF EXISTS » : chaque
-- modification n'est donc lancée que si information_schema montre qu'elle manque encore.

-- 1. mailpit_admins → mailpit_users, si mailpit_users n'existe pas encore.
SET @sql = (
    SELECT IF(
        SUM(TABLE_NAME = 'mailpit_admins') = 1 AND SUM(TABLE_NAME = 'mailpit_users') = 0,
        'RENAME TABLE mailpit_admins TO mailpit_users',
        'DO 0')
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('mailpit_admins', 'mailpit_users')
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- Table complète, si elle n'existait sous aucun des deux noms.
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

-- 2. Colonne role. Ajoutée avec 'admin' par défaut : les comptes existants sont des administrateurs.
SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_users ADD COLUMN role ENUM(''admin'', ''member'') NOT NULL DEFAULT ''admin'' COMMENT ''admin = administrateur ; member = membre (mails de ses adresses réservées)'' AFTER password',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND COLUMN_NAME = 'role'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- Colonne status. Ajoutée avec 'active' par défaut : les comptes existants peuvent se connecter.
SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_users ADD COLUMN status ENUM(''pending'', ''active'') NOT NULL DEFAULT ''active'' COMMENT ''pending = inscription en attente de validation par un administrateur'' AFTER role',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND COLUMN_NAME = 'status'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- Désormais, un compte ajouté sans préciser son rôle ni son état est un membre en attente.
ALTER TABLE mailpit_users ALTER COLUMN role SET DEFAULT 'member';
ALTER TABLE mailpit_users ALTER COLUMN status SET DEFAULT 'pending';

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = mot de passe provisoire (réinitialisé par un administrateur), à changer à la connexion'' AFTER status',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND COLUMN_NAME = 'must_change_password'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- Les comptes existants prennent la date de la migration.
SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_users ADD COLUMN created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) AFTER must_change_password',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND COLUMN_NAME = 'created_at'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_users ADD COLUMN approved_at DATETIME(6) NULL COMMENT ''Validation de l''''inscription par un administrateur (UTC)'' AFTER created_at',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND COLUMN_NAME = 'approved_at'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_users ADD COLUMN signup_ip VARCHAR(45) NULL COMMENT ''Adresse de l''''inscription (IPv4, ou préfixe /64 d''''une IPv6). NULL = compte créé par bin/create-admin.php'' AFTER approved_at',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND COLUMN_NAME = 'signup_ip'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- Index des comptes en attente (badge du menu Utilisateurs).
SET @sql = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE mailpit_users ADD KEY idx_status (status)', 'DO 0')
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND INDEX_NAME = 'idx_status'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- Index des inscriptions récentes par adresse (limite d'inscriptions).
SET @sql = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE mailpit_users ADD KEY idx_signup_ip_created_at (signup_ip, created_at)', 'DO 0')
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_users' AND INDEX_NAME = 'idx_signup_ip_created_at'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- 3. Adresses e-mail réservées par les comptes du Dashboard : un membre voit les mails reçus par ses
-- adresses. Une adresse n'est réservée que par un seul compte (clé primaire).
CREATE TABLE IF NOT EXISTS mailpit_user_addresses (
    address    VARCHAR(320) NOT NULL COMMENT 'Adresse e-mail, en minuscules',
    user_id    INT UNSIGNED NOT NULL COMMENT 'mailpit_users.id',
    created_at DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (address),
    KEY idx_user_address (user_id, address),
    CONSTRAINT fk_user_addresses_user FOREIGN KEY (user_id) REFERENCES mailpit_users (id) ON DELETE CASCADE
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;
