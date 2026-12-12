-- Migration : limite de requêtes par jeton développeur (en seau ; 120 par minute par défaut,
-- réglable avec tokens.rate_limit dans config.php).
-- Pour une base créée AVANT cette version (table mailpit_tokens sans colonnes rate_remaining et
-- rate_updated_at). Une nouvelle installation n'en a pas besoin : schema.sql contient déjà tout.
-- À importer une fois via phpMyAdmin (onglet Importer), après 2026-12-list-tokens.sql.
-- Peut être rejouée sans risque.
--
-- MySQL ne connaît pas « ADD COLUMN IF NOT EXISTS » : chaque colonne n'est ajoutée que si
-- information_schema montre qu'elle manque encore. Les jetons existants partent d'un seau plein
-- (NULL), et rien d'autre ne change : ils restent valides.

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD COLUMN rate_remaining DOUBLE NULL COMMENT ''Limite de requêtes : reste du seau à rate_updated_at (NULL : seau plein)'' AFTER last_used_at',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME = 'rate_remaining'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD COLUMN rate_updated_at DATETIME(6) NULL COMMENT ''Limite de requêtes : dernière requête permise'' AFTER rate_remaining',
        'DO 0')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME = 'rate_updated_at'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;
