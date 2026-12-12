-- Migration : le jeton de liste devient la seule sorte de jeton développeur, et il suit son créateur.
-- Pour une base créée AVANT cette version. Une nouvelle installation n'en a pas besoin :
-- schema.sql contient déjà tout.
-- À importer une fois via phpMyAdmin (onglet Importer), après 2026-12-organizations.sql, et APRÈS
-- l'envoi FTP des nouveaux fichiers (l'ancienne version lit mailpit_token_addresses, supprimée ici).
-- Peut être rejouée sans risque.
--
--  1. ⚠️ les jetons d'instance (list_id NULL, créés par un super administrateur sur l'ancienne page
--     Tokens) sont SUPPRIMÉS, avec leurs adresses et leurs motifs : les scripts et les tests qui les
--     utilisent reçoivent 401 dès l'import. Remplacez-les par des jetons de liste : un manager met les
--     adresses dans une liste de son équipe, puis un membre de l'équipe crée le jeton sur la page de
--     la liste ;
--  2. les jetons de liste dont le créateur n'existe plus sont supprimés : created_by NULL (compte
--     supprimé), ou compte supprimé pendant qu'un import interrompu de ce fichier avait retiré la clé
--     étrangère du créateur ;
--  3. les jetons de liste dont le créateur ne voit plus l'équipe (ni membre de l'équipe, ni
--     administrateur de son organisation, ni super administrateur) sont supprimés : c'est la règle
--     que l'application applique désormais à chaque retrait ou rétrogradation ;
--  4. la table mailpit_token_addresses (adresses et motifs des jetons d'instance) est supprimée ;
--  5. list_id et created_by deviennent obligatoires (NOT NULL), et la clé étrangère de created_by
--     passe de ON DELETE SET NULL à ON DELETE CASCADE : un compte supprimé emporte ses jetons.
--
-- Les mails, les comptes, les organisations, les équipes et les listes ne sont pas touchés. Pour
-- garder la liste des jetons d'instance et de leurs adresses, exportez-la AVANT l'import :
--   SELECT t.name, t.token_hint, t.last_used_at, a.address FROM mailpit_tokens t
--   LEFT JOIN mailpit_token_addresses a ON a.token_id = t.id WHERE t.list_id IS NULL ORDER BY t.name, a.address;

-- Mode strict pour cette session : phpMyAdmin (onglet Importer, option par défaut « Ne pas utiliser
-- AUTO_INCREMENT pour la valeur zéro ») remplace le mode SQL par NO_AUTO_VALUE_ON_ZERO seul. Hors du
-- mode strict, MySQL refuse de rendre NOT NULL une colonne sous une clé étrangère (erreur #1832,
-- étape 5).
SET SESSION sql_mode = IF(@@SESSION.sql_mode = '', 'STRICT_TRANS_TABLES', CONCAT(@@SESSION.sql_mode, ',STRICT_TRANS_TABLES'));

-- 1. Jetons d'instance (leurs adresses suivent : clé étrangère ON DELETE CASCADE).
DELETE FROM mailpit_tokens WHERE list_id IS NULL;

-- 2. Jetons dont le créateur n'existe plus. created_by NULL : compte supprimé (ancienne clé ON DELETE
-- SET NULL). created_by sans compte : compte supprimé alors que la clé manquait (import d'une version
-- antérieure de ce fichier arrêté au milieu de l'étape 5, après le retrait de la clé : erreur #1832
-- sur list_id) ; sans ce nettoyage, la clé ne pourrait pas être recréée (#1452) et le jeton resterait
-- accepté par l'API, sans apparaître sur aucune page.
DELETE t FROM mailpit_tokens t
LEFT JOIN mailpit_users u ON u.id = t.created_by
WHERE u.id IS NULL;

-- 3. Jetons dont le créateur ne voit plus l'équipe de la liste (même règle que
-- App\Persistence\TokenRepository::deleteWhereCreatorLostAccess, pour tous les comptes).
DELETE t FROM mailpit_tokens t
JOIN mailpit_users u ON u.id = t.created_by
JOIN mailpit_lists l ON l.id = t.list_id
JOIN mailpit_teams team ON team.id = l.team_id
WHERE u.role <> 'admin'
  AND NOT EXISTS (
      SELECT 1 FROM mailpit_team_members tm
      WHERE tm.team_id = team.id AND tm.user_id = t.created_by
  )
  AND NOT EXISTS (
      SELECT 1 FROM mailpit_organization_members om
      WHERE om.organization_id = team.organization_id AND om.user_id = t.created_by AND om.role = 'admin'
  );

-- 4. Adresses et motifs des jetons d'instance.
DROP TABLE IF EXISTS mailpit_token_addresses;

-- 5. Colonnes obligatoires, et clé étrangère du créateur en cascade.
-- MySQL refuse une colonne NOT NULL sous une clé étrangère ON DELETE SET NULL : l'ancienne clé est
-- d'abord retirée, puis la colonne modifiée, puis la clé recréée, AVANT de toucher à list_id : si une
-- étape suivante échouait, la table garderait sa clé (un compte supprimé emporte ses jetons). Chaque
-- modification n'est lancée que si information_schema montre qu'elle manque encore : un import
-- interrompu se reprend en important le fichier de nouveau.
SET @sql = (
    SELECT IF(COUNT(*) = 0, 'DO 0', 'ALTER TABLE mailpit_tokens DROP FOREIGN KEY fk_tokens_created_by')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens'
      AND CONSTRAINT_NAME = 'fk_tokens_created_by' AND DELETE_RULE <> 'CASCADE'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0, 'DO 0',
        'ALTER TABLE mailpit_tokens MODIFY COLUMN created_by INT UNSIGNED NOT NULL COMMENT ''mailpit_users.id : le compte qui a créé le jeton''')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME = 'created_by' AND IS_NULLABLE = 'YES'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0,
        'ALTER TABLE mailpit_tokens ADD CONSTRAINT fk_tokens_created_by FOREIGN KEY (created_by) REFERENCES mailpit_users (id) ON DELETE CASCADE',
        'DO 0')
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND CONSTRAINT_NAME = 'fk_tokens_created_by'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;

SET @sql = (
    SELECT IF(COUNT(*) = 0, 'DO 0',
        'ALTER TABLE mailpit_tokens MODIFY COLUMN list_id INT UNSIGNED NOT NULL COMMENT ''mailpit_lists.id : la liste du jeton''')
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mailpit_tokens' AND COLUMN_NAME = 'list_id' AND IS_NULLABLE = 'YES'
);
PREPARE migration FROM @sql;
EXECUTE migration;
DEALLOCATE PREPARE migration;
