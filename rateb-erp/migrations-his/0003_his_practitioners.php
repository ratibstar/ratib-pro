<?php
declare(strict_types=1);

/**
 * HIS practitioner profiles. Target: the HIS database only.
 *
 * employee_id, user_id, company_id, and branch_id are scalar references to ERP rows.
 * Names, national IDs, salaries, and other HR fields stay in the ERP and are not copied.
 * A profile requires an active ERP employee linked to an active named user of the same company.
 * Visiting clinicians without an HR employee are not stored here.
 */
return [
    'description' => 'HIS practitioner profiles linked to ERP employees and users',
    'statements' => [
        "CREATE TABLE IF NOT EXISTS his_practitioners (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            employee_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            license_no VARCHAR(40) NOT NULL,
            specialty VARCHAR(120) NOT NULL,
            specialty_ar VARCHAR(120) NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by_user_id INT UNSIGNED NULL,
            updated_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_his_practitioner_employee (company_id, employee_id),
            UNIQUE KEY uq_his_practitioner_license (company_id, license_no),
            KEY idx_his_practitioner_user (company_id, user_id, status),
            KEY idx_his_practitioner_status (company_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS his_practitioner_facilities (
            practitioner_id INT UNSIGNED NOT NULL,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (practitioner_id, branch_id),
            KEY idx_his_practitioner_facility (company_id, branch_id),
            CONSTRAINT fk_his_practitioner_facility FOREIGN KEY (practitioner_id) REFERENCES his_practitioners (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
