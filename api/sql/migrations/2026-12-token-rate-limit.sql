-- Migration : limite de requêtes par jeton développeur (un seau de 120 requêtes par défaut,
-- réglable avec tokens.rate_limit dans config.php ; tous les seaux remplis toutes les 2 minutes).
-- Pour une base créée AVANT cette version (table mailpit_tokens sans colonne rate_remaining, pas de
-- table mailpit_token_refill). Une nouvelle installation n'en a pas besoin : schema.sql contient
-- déjà tout. À importer une fois via phpMyAdmin (onglet Importer), après 2026-12-list-tokens.sql.
-- Peut être rejouée sans risque.
--
-- MySQL ne connaît pas « ADD COLUMN IF NOT EXISTS » : la colonne n'est ajoutée que si
-- information_schema montre qu'elle manque encore. Les jetons existants partent d'un seau plein
-- (NULL), et rien d'autre ne change : ils restent valides.

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD COLUMN rate_remaining INT UNSIGNED NULL COMMENT ''Limite de requêtes : reste du seau jusqu''''à la prochaine recharge (NULL : seau plein)'' AFTER last_used_at',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME = 'rate_remaining'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

-- Une seule ligne (id = 1) : l'heure de la dernière recharge de tous les seaux. L'application la
-- crée à la première requête d'un jeton.
CREATE TABLE IF NOT EXISTS mailpit_token_refill (
    id          TINYINT UNSIGNED NOT NULL COMMENT 'Toujours 1',
    refilled_at DATETIME(6)      NOT NULL COMMENT 'Dernière recharge de tous les seaux (UTC, heure de MySQL)',
    PRIMARY KEY (id)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_0900_ai_ci;
