<?php
declare(strict_types=1);

/**
 * HIS cash charge capture. Target: the HIS database only.
 *
 * A charge belongs to one encounter, one facility, and one catalog service.
 * The unit price is copied from the active cash price list at capture time.
 * company_id, branch_id, and user ids are scalar ERP references.
 * This migration does not create ERP invoices, journals, charts, or orders.
 */
return [
    'description' => 'HIS cash charge capture',
    'statements' => [
        "CREATE TABLE IF NOT EXISTS his_charges (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NOT NULL,
            encounter_id INT UNSIGNED NOT NULL,
            patient_id INT UNSIGNED NOT NULL,
            service_id INT UNSIGNED NOT NULL,
            price_list_id INT UNSIGNED NOT NULL,
            payer_class ENUM('cash') NOT NULL DEFAULT 'cash',
            quantity INT UNSIGNED NOT NULL,
            unit_amount_cents INT UNSIGNED NOT NULL,
            amount_cents INT UNSIGNED NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'SAR',
            status ENUM('captured') NOT NULL DEFAULT 'captured',
            created_by_user_id INT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_his_charge_encounter (company_id, encounter_id, status),
            KEY idx_his_charge_facility (company_id, branch_id, created_at),
            CONSTRAINT fk_his_charge_encounter FOREIGN KEY (encounter_id) REFERENCES his_encounters (id) ON DELETE RESTRICT,
            CONSTRAINT fk_his_charge_patient FOREIGN KEY (patient_id) REFERENCES his_patients (id) ON DELETE RESTRICT,
            CONSTRAINT fk_his_charge_service FOREIGN KEY (service_id) REFERENCES his_service_catalog (id) ON DELETE RESTRICT,
            CONSTRAINT fk_his_charge_price FOREIGN KEY (price_list_id) REFERENCES his_price_list (id) ON DELETE RESTRICT,
            CONSTRAINT chk_his_charge_branch CHECK (branch_id > 0),
            CONSTRAINT chk_his_charge_quantity CHECK (quantity BETWEEN 1 AND 20),
            CONSTRAINT chk_his_charge_currency CHECK (currency = 'SAR')
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
