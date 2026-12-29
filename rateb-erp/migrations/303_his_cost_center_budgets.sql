-- RATEB ERP + HIS Phase 5 Part 1.5: budgets for mapped healthcare cost centers.
-- Target: ERP database (admin_rateb-erp) only.
-- Existing rateb_budget_lines stay account and year only.
-- No cross-database foreign keys. No financial tables are created in admin_his.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS rateb_his_cost_center_budgets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    cost_center_id INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    fiscal_year SMALLINT UNSIGNED NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_his_cc_budget (company_id, branch_id, cost_center_id, account_id, fiscal_year),
    KEY idx_his_cc_budget_year (company_id, branch_id, fiscal_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
