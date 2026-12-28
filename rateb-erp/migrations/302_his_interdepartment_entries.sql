-- RATEB ERP + HIS Phase 5 Part 1.4: interdepartmental allocation entries for HIS units.
-- Target: ERP database (admin_rateb-erp) only.
-- Financial truth stays in rateb_journal_entries and rateb_journal_lines.
-- This table records the department-to-department entry and its link to a journal row.
-- No cross-database foreign keys. No financial tables are created in admin_his.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS rateb_his_interdept_entries (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    from_org_unit_id INT UNSIGNED NOT NULL,
    to_org_unit_id INT UNSIGNED NOT NULL,
    from_cost_center_id INT UNSIGNED NOT NULL,
    to_cost_center_id INT UNSIGNED NOT NULL,
    account_id INT UNSIGNED NOT NULL,
    account_type ENUM('revenue','expense') NOT NULL,
    amount DECIMAL(14,2) NOT NULL,
    entry_date DATE NOT NULL,
    description VARCHAR(200) NOT NULL,
    journal_entry_id INT UNSIGNED NULL,
    reverses_id INT UNSIGNED NULL,
    status ENUM('active','cancelled') NOT NULL DEFAULT 'active',
    created_by_user_id INT UNSIGNED NULL,
    cancelled_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_at DATETIME NULL,
    UNIQUE KEY uq_his_interdept_reverses (reverses_id),
    KEY idx_his_interdept_company_branch (company_id, branch_id, id),
    KEY idx_his_interdept_journal (company_id, journal_entry_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
