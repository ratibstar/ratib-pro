-- RATEB ERP + HIS Phase 5 Part 1.5: fiscal-period healthcare budgets with approval.
-- Target: ERP database (admin_rateb-erp) only.
-- Apply after 303_his_cost_center_budgets.sql.
-- Actual amounts stay in the existing posted journal lines. No HIS financial tables.
-- MariaDB accepts ADD COLUMN IF NOT EXISTS and DROP INDEX IF EXISTS. MySQL 8 rejects that syntax.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS rateb_his_cost_center_budget_docs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    fiscal_period_id INT UNSIGNED NOT NULL,
    status ENUM('draft','submitted','approved','rejected') NOT NULL DEFAULT 'draft',
    submitted_by_user_id INT UNSIGNED NULL,
    submitted_at DATETIME NULL,
    approved_by_user_id INT UNSIGNED NULL,
    approved_at DATETIME NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_his_cc_budget_doc (company_id, branch_id, fiscal_period_id),
    KEY idx_his_cc_budget_doc_period (company_id, fiscal_period_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_center_budgets' AND COLUMN_NAME = 'fiscal_period_id');
SET @sql = IF(@col = 0, 'ALTER TABLE rateb_his_cost_center_budgets ADD COLUMN fiscal_period_id INT UNSIGNED NULL AFTER fiscal_year', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_center_budgets' AND COLUMN_NAME = 'doc_id');
SET @sql = IF(@col = 0, 'ALTER TABLE rateb_his_cost_center_budgets ADD COLUMN doc_id INT UNSIGNED NULL AFTER fiscal_period_id', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_center_budgets' AND INDEX_NAME = 'uq_his_cc_budget');
SET @sql = IF(@idx > 0, 'ALTER TABLE rateb_his_cost_center_budgets DROP INDEX uq_his_cc_budget', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx = (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rateb_his_cost_center_budgets' AND INDEX_NAME = 'uq_his_cc_budget_period');
SET @sql = IF(@idx = 0, 'ALTER TABLE rateb_his_cost_center_budgets ADD UNIQUE KEY uq_his_cc_budget_period (company_id, branch_id, cost_center_id, account_id, fiscal_period_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
