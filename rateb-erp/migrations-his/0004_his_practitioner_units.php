<?php
declare(strict_types=1);

/**
 * Practitioner unit assignments. Target: the HIS database only.
 *
 * Extends 0003. A unit assignment is valid only when the practitioner is already
 * assigned to that unit's facility, and the unit belongs to the same company.
 * org_unit_id, company_id, and branch_id are scalar references. No patient or
 * clinical chart rows. Employee names stay in the ERP.
 */
return [
    'description' => 'HIS practitioner assignments to facility units',
    'statements' => [
        "CREATE TABLE IF NOT EXISTS his_practitioner_units (
            practitioner_id INT UNSIGNED NOT NULL,
            company_id INT UNSIGNED NOT NULL,
            branch_id INT UNSIGNED NOT NULL,
            org_unit_id INT UNSIGNED NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (practitioner_id, org_unit_id),
            KEY idx_his_practitioner_unit (company_id, branch_id, org_unit_id),
            CONSTRAINT fk_his_practitioner_unit_profile FOREIGN KEY (practitioner_id) REFERENCES his_practitioners (id) ON DELETE CASCADE,
            CONSTRAINT fk_his_practitioner_unit_org FOREIGN KEY (org_unit_id) REFERENCES his_org_units (id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ],
];
