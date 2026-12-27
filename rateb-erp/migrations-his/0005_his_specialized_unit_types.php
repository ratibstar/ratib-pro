<?php
declare(strict_types=1);

/**
 * Specialized healthcare location types. Target: the HIS database only.
 *
 * Extends 0001. Existing department, clinic, unit, and ward rows stay valid.
 * Laboratory, radiology, pharmacy, operating theatre, and emergency department
 * are HIS locations under a department in one facility (ERP branch).
 * No ERP tables are copied. No sample organization rows are inserted.
 */
return [
    'description' => 'HIS specialized unit types: laboratory, radiology, pharmacy, theatre, emergency',
    'statements' => [
        "ALTER TABLE his_org_units
            MODIFY COLUMN unit_type ENUM(
                'department',
                'clinic',
                'unit',
                'ward',
                'laboratory',
                'radiology',
                'pharmacy',
                'theatre',
                'emergency'
            ) NOT NULL",
    ],
];
