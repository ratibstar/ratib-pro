<?php
declare(strict_types=1);

/**
 * HIS master patient index and encounter foundation. Target: the HIS database only.
 *
 * Patient identity and encounters stay in admin_his. company_id, branch_id, and
 * user ids are scalar ERP references. No cross-database foreign keys.
 * This migration does not create charges, invoices, charts, orders, or diagnoses.
 */
return [
    'description' => 'HIS master patient index and encounter foundation',
    'statements' => [
        "CREATE TABLE IF NOT EXISTS his_mrn_sequences (
            company_id INT UNSIGNED NOT NULL PRIMARY KEY,
            last_issued INT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS his_patients (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            mrn VARCHAR(32) NOT NULL,
            name_en VARCHAR(150) NOT NULL,
            name_ar VARCHAR(150) NULL,
            sex ENUM('male','female','unknown') NOT NULL,
            date_of_birth DATE NOT NULL,
            nationality VARCHAR(80) NULL,
            national_id VARCHAR(20) NULL,
            iqama VARCHAR(20) NULL,
            passport VARCHAR(40) NULL,
            mobile VARCHAR(30) NOT NULL,
            address VARCHAR(255) NULL,
            preferred_language ENUM('ar','en') NOT NULL DEFAULT 'ar',
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by_user_id INT UNSIGNED NULL,
            updated_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_his_patient_mrn (company_id, mrn),
            UNIQUE KEY uq_his_patient_national_id (company_id, national_id),
            UNIQUE KEY uq_his_patient_iqama (company_id, iqama),
            UNIQUE KEY uq_his_patient_passport (company_id, passport),
            KEY idx_his_patient_list (company_id, status, name_en),
            KEY idx_his_patient_identity (company_id, date_of_birth, mobile)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS his_encounters (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NOT NULL,
            patient_id INT UNSIGNED NOT NULL,
            org_unit_id INT UNSIGNED NULL,
            encounter_type ENUM('outpatient','emergency','inpatient','diagnostic') NOT NULL,
            status ENUM('planned','arrived','in_progress','finished','cancelled') NOT NULL DEFAULT 'planned',
            opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            closed_at DATETIME NULL,
            created_by_user_id INT UNSIGNED NULL,
            updated_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_his_encounter_patient (company_id, patient_id, status),
            KEY idx_his_encounter_facility (company_id, branch_id, status),
            CONSTRAINT fk_his_encounter_patient FOREIGN KEY (patient_id) REFERENCES his_patients (id) ON DELETE RESTRICT,
            CONSTRAINT chk_his_encounter_branch CHECK (branch_id > 0)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
