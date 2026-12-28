-- RATEB ERP + HIS Phase 5 Part 1.3: cost allocation rules and runs for HIS units.
-- Target: ERP database (admin_rateb-erp) only.
-- Financial truth stays in rateb_journal_entries and rateb_journal_lines.
-- These tables hold allocation rules, calculation records, and links to journal rows.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS rateb_his_cost_alloc_rules (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    name VARCHAR(160) NOT NULL,
    source_cost_center_id INT UNSIGNED NOT NULL,
    source_account_id INT UNSIGNED NULL,
    method ENUM('direct','proportional') NOT NULL,
    basis ENUM('direct','percent','driver','revenue','equal') NOT NULL,
    basis_label VARCHAR(120) NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    created_by_user_id INT UNSIGNED NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_his_alloc_rule_company (company_id, branch_id, status),
    CONSTRAINT fk_his_alloc_rule_company FOREIGN KEY (company_id) REFERENCES rateb_companies(id) ON DELETE CASCADE,
    CONSTRAINT fk_his_alloc_rule_branch FOREIGN KEY (branch_id) REFERENCES rateb_branches(id) ON DELETE RESTRICT,
    CONSTRAINT fk_his_alloc_rule_source FOREIGN KEY (source_cost_center_id) REFERENCES rateb_cost_centers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rateb_his_cost_alloc_targets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rule_id INT UNSIGNED NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    org_unit_id INT UNSIGNED NOT NULL,
    cost_center_id INT UNSIGNED NOT NULL,
    basis_value DECIMAL(18,4) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_his_alloc_target_center (rule_id, cost_center_id),
    KEY idx_his_alloc_target_company (company_id),
    CONSTRAINT fk_his_alloc_target_rule FOREIGN KEY (rule_id) REFERENCES rateb_his_cost_alloc_rules(id) ON DELETE CASCADE,
    CONSTRAINT fk_his_alloc_target_center FOREIGN KEY (cost_center_id) REFERENCES rateb_cost_centers(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rateb_his_cost_alloc_runs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    rule_id INT UNSIGNED NOT NULL,
    rule_name VARCHAR(160) NOT NULL,
    fiscal_period_id INT UNSIGNED NOT NULL,
    period_start DATE NOT NULL,
    period_end DATE NOT NULL,
    source_cost_center_id INT UNSIGNED NOT NULL,
    source_account_id INT UNSIGNED NULL,
    method ENUM('direct','proportional') NOT NULL,
    basis ENUM('direct','percent','driver','revenue','equal') NOT NULL,
    basis_label VARCHAR(120) NULL,
    journal_entry_id INT UNSIGNED NULL,
    fingerprint CHAR(64) NOT NULL,
    status ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    active_key VARCHAR(40) GENERATED ALWAYS AS (CASE WHEN status = 'active' THEN CONCAT(rule_id, ':', fiscal_period_id) ELSE NULL END) STORED,
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_by_user_id INT UNSIGNED NULL,
    cancelled_at DATETIME NULL,
    UNIQUE KEY uq_his_alloc_run_active (company_id, active_key),
    UNIQUE KEY uq_his_alloc_run_journal (journal_entry_id),
    KEY idx_his_alloc_run_company (company_id, branch_id, status),
    CONSTRAINT fk_his_alloc_run_rule FOREIGN KEY (rule_id) REFERENCES rateb_his_cost_alloc_rules(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rateb_his_cost_alloc_run_lines (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id INT UNSIGNED NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    org_unit_id INT UNSIGNED NOT NULL,
    cost_center_id INT UNSIGNED NOT NULL,
    basis_value DECIMAL(18,4) NOT NULL,
    share_percent DECIMAL(9,4) NOT NULL,
    calculated_amount DECIMAL(14,2) NOT NULL,
    UNIQUE KEY uq_his_alloc_run_line (run_id, cost_center_id),
    CONSTRAINT fk_his_alloc_run_line_run FOREIGN KEY (run_id) REFERENCES rateb_his_cost_alloc_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rateb_his_cost_alloc_sources (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    run_id INT UNSIGNED NOT NULL,
    company_id INT UNSIGNED NOT NULL,
    journal_entry_id INT UNSIGNED NOT NULL,
    journal_line_id INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    active_line_id INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN active = 1 THEN journal_line_id ELSE NULL END) STORED,
    UNIQUE KEY uq_his_alloc_source_active (company_id, active_line_id),
    KEY idx_his_alloc_source_run (run_id),
    CONSTRAINT fk_his_alloc_source_run FOREIGN KEY (run_id) REFERENCES rateb_his_cost_alloc_runs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
