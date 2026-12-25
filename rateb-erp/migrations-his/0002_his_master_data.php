<?php
declare(strict_types=1);

/**
 * HIS master data. Target: the HIS database only.
 *
 * Stores reference lists that ERP does not own. company_id, branch_id, user_id,
 * and org_unit_id are scalar references. No copies of ERP companies, branches,
 * users, or departments. No patient or clinical chart rows.
 */
return [
    'description' => 'HIS master data reference lists',
    'statements' => [
        "CREATE TABLE IF NOT EXISTS his_master_data (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NULL,
            branch_key INT UNSIGNED AS (IFNULL(branch_id, 0)) STORED,
            org_unit_id INT UNSIGNED NULL,
            category ENUM(
                'service_category',
                'visit_class',
                'priority_level',
                'referral_source',
                'blood_group',
                'allergy_category'
            ) NOT NULL,
            code VARCHAR(40) NOT NULL,
            name VARCHAR(150) NOT NULL,
            name_ar VARCHAR(150) NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by_user_id INT UNSIGNED NULL,
            updated_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_his_master_code (company_id, branch_key, category, code),
            KEY idx_his_master_list (company_id, category, status),
            KEY idx_his_master_branch (company_id, branch_id, status),
            CONSTRAINT chk_his_master_unit_needs_branch CHECK (org_unit_id IS NULL OR branch_id IS NOT NULL)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
