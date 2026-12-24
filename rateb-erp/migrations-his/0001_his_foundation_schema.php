<?php
declare(strict_types=1);

/**
 * HIS shared foundation schema. Target: the HIS database (admin_his) only.
 *
 * company_id, branch_id, user_id, and hr_department_id are scalar references to
 * admin_rateb-erp rows (rateb_companies, rateb_branches, rateb_users, rateb_hr_departments).
 * No cross-database foreign keys. No copies of ERP companies, branches, users, roles, or HR data.
 * No clinical or patient tables.
 */
return [
    'description' => 'HIS foundation: org units, unit assignments, append-only sensitive audit, file metadata',
    'statements' => [
        "CREATE TABLE IF NOT EXISTS his_org_units (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NOT NULL,
            parent_id INT UNSIGNED NULL,
            unit_type ENUM('department','clinic','unit','ward') NOT NULL,
            hr_department_id INT UNSIGNED NULL,
            code VARCHAR(50) NOT NULL,
            name VARCHAR(150) NULL,
            name_ar VARCHAR(150) NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_his_unit_code (company_id, branch_id, code),
            UNIQUE KEY uq_his_unit_hr_department (company_id, branch_id, hr_department_id),
            KEY idx_his_unit_branch (company_id, branch_id, status),
            KEY idx_his_unit_parent (parent_id),
            CONSTRAINT fk_his_unit_parent FOREIGN KEY (parent_id) REFERENCES his_org_units (id) ON DELETE RESTRICT,
            CONSTRAINT chk_his_unit_department_link CHECK (
                (unit_type = 'department' AND hr_department_id IS NOT NULL AND name IS NULL AND parent_id IS NULL)
                OR (unit_type <> 'department' AND hr_department_id IS NULL AND name IS NOT NULL AND parent_id IS NOT NULL)
            )
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS his_user_unit_assignments (
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            org_unit_id INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, org_unit_id),
            KEY idx_his_assign_company_user (company_id, user_id),
            CONSTRAINT fk_his_assign_unit FOREIGN KEY (org_unit_id) REFERENCES his_org_units (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS his_audit_chain_heads (
            company_id INT UNSIGNED NOT NULL PRIMARY KEY,
            last_seq BIGINT UNSIGNED NOT NULL DEFAULT 0,
            last_hash CHAR(64) NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS his_sensitive_audit_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            chain_seq BIGINT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NULL,
            user_id INT UNSIGNED NULL,
            action VARCHAR(80) NOT NULL,
            resource_type VARCHAR(80) NOT NULL,
            resource_id VARCHAR(64) NULL,
            sensitivity ENUM('internal','sensitive','clinical') NOT NULL,
            payload_json LONGTEXT NULL,
            ip_address VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            prev_hash CHAR(64) NOT NULL,
            entry_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL,
            UNIQUE KEY uq_his_audit_chain (company_id, chain_seq),
            UNIQUE KEY uq_his_audit_prev (company_id, prev_hash),
            KEY idx_his_audit_company_time (company_id, created_at),
            KEY idx_his_audit_resource (company_id, resource_type, resource_id),
            KEY idx_his_audit_user (company_id, user_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin",

        'DROP TRIGGER IF EXISTS his_sensitive_audit_no_update',
        "CREATE TRIGGER his_sensitive_audit_no_update BEFORE UPDATE ON his_sensitive_audit_log
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'his_sensitive_audit_log is append-only'",
        'DROP TRIGGER IF EXISTS his_sensitive_audit_no_delete',
        "CREATE TRIGGER his_sensitive_audit_no_delete BEFORE DELETE ON his_sensitive_audit_log
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'his_sensitive_audit_log is append-only'",
        'DROP TRIGGER IF EXISTS his_audit_chain_heads_no_delete',
        "CREATE TRIGGER his_audit_chain_heads_no_delete BEFORE DELETE ON his_audit_chain_heads
            FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'his_audit_chain_heads rows cannot be deleted'",
        'DROP TRIGGER IF EXISTS his_audit_chain_heads_forward_only',
        "CREATE TRIGGER his_audit_chain_heads_forward_only BEFORE UPDATE ON his_audit_chain_heads
            FOR EACH ROW BEGIN
                IF NEW.company_id <> OLD.company_id OR NEW.last_seq <> OLD.last_seq + 1 THEN
                    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'his_audit_chain_heads may only advance by one';
                END IF;
            END",

        "CREATE TABLE IF NOT EXISTS his_foundation_files (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NULL,
            owner_user_id INT UNSIGNED NULL,
            original_name VARCHAR(255) NOT NULL,
            stored_name VARCHAR(80) NOT NULL,
            mime_type VARCHAR(120) NOT NULL,
            byte_size INT UNSIGNED NOT NULL DEFAULT 0,
            sha256 CHAR(64) NOT NULL,
            classification ENUM('internal','sensitive','clinical') NOT NULL DEFAULT 'internal',
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_his_foundation_stored (stored_name),
            KEY idx_his_foundation_files_company (company_id, classification)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
