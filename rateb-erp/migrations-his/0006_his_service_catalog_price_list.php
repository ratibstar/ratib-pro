<?php
declare(strict_types=1);

/**
 * HIS service catalog and facility price list. Target: the HIS database only.
 *
 * The catalog is company-wide and shared later by scheduling, ordering, and billing.
 * A price is keyed by service, payer class, and facility (ERP branch).
 * Amounts are integer cents. No ERP invoice, journal, or patient rows are created.
 * company_id and branch_id are scalar references. No cross-database foreign keys.
 */
return [
    'description' => 'HIS service catalog and facility price list',
    'statements' => [
        "CREATE TABLE IF NOT EXISTS his_service_catalog (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            code VARCHAR(40) NOT NULL,
            name VARCHAR(150) NOT NULL,
            name_ar VARCHAR(150) NULL,
            category_code VARCHAR(40) NULL,
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by_user_id INT UNSIGNED NULL,
            updated_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_his_service_code (company_id, code),
            KEY idx_his_service_list (company_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS his_price_list (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NOT NULL,
            service_id INT UNSIGNED NOT NULL,
            payer_class ENUM('cash','insurance') NOT NULL,
            amount_cents INT UNSIGNED NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'SAR',
            status ENUM('active','inactive') NOT NULL DEFAULT 'active',
            created_by_user_id INT UNSIGNED NULL,
            updated_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_his_price (company_id, branch_id, service_id, payer_class),
            KEY idx_his_price_facility (company_id, branch_id, status),
            CONSTRAINT chk_his_price_branch CHECK (branch_id > 0),
            CONSTRAINT chk_his_price_currency CHECK (currency = 'SAR')
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
