-- Browse indexes for source-native vehicle search. Does not change existing unique keys.
--
-- Rollback procedure. Do not run it as part of this migration.
-- 295 adds indexes only. It has no foreign keys and does not change Phase 1 or Phase 2 tables.
-- Execution order:
-- DROP INDEX IF EXISTS idx_auto_ref_open_market_code ON rateb_auto_ref_open_model_markets;
-- DROP INDEX IF EXISTS idx_auto_ref_open_model_browse ON rateb_auto_ref_open_models;

SET NAMES utf8mb4;

-- MariaDB accepts CREATE INDEX IF NOT EXISTS. MySQL 8 rejects that syntax.
SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_auto_ref_open_models' AND INDEX_NAME = 'idx_auto_ref_open_model_browse');
SET @sql = IF(@idx = 0, 'CREATE INDEX idx_auto_ref_open_model_browse ON rateb_auto_ref_open_models (release_id, kind, make_slug, model_slug)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_auto_ref_open_model_markets' AND INDEX_NAME = 'idx_auto_ref_open_market_code');
SET @sql = IF(@idx = 0, 'CREATE INDEX idx_auto_ref_open_market_code ON rateb_auto_ref_open_model_markets (market_code, model_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
