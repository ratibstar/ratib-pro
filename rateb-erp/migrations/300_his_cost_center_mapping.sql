-- RATEB ERP + HIS Phase 5 Part 1.1: map existing ERP cost centers to HIS facilities and org units.
-- Target: ERP database (admin_rateb-erp) only.
-- HIS organizational units stay in admin_his and are referenced by scalar id.
-- No cross-database foreign keys. No financial tables are created in admin_his.
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS rateb_his_cost_center_maps (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    company_id INT UNSIGNED NOT NULL,
    branch_id INT UNSIGNED NOT NULL,
    facility_id INT UNSIGNED NOT NULL,
    org_unit_id INT UNSIGNED NOT NULL,
    cost_center_id INT UNSIGNED NOT NULL,
    status ENUM('active','inactive') NOT NULL DEFAULT 'active',
    active_org_unit_id INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'active' THEN org_unit_id ELSE NULL END) STORED,
    created_by_user_id INT UNSIGNED NULL,
    updated_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_his_cc_map_active_unit (company_id, active_org_unit_id),
    KEY idx_his_cc_map_company (company_id, status),
    KEY idx_his_cc_map_branch (company_id, branch_id, status),
    KEY idx_his_cc_map_cost_center (company_id, cost_center_id),
    CONSTRAINT fk_his_cc_map_company FOREIGN KEY (company_id) REFERENCES rateb_companies(id) ON DELETE CASCADE,
    CONSTRAINT fk_his_cc_map_branch FOREIGN KEY (branch_id) REFERENCES rateb_branches(id) ON DELETE RESTRICT,
    CONSTRAINT fk_his_cc_map_cost_center FOREIGN KEY (cost_center_id) REFERENCES rateb_cost_centers(id) ON DELETE RESTRICT,
    CONSTRAINT chk_his_cc_map_facility CHECK (facility_id = branch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
