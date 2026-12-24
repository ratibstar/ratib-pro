<?php
declare(strict_types=1);

/**
 * HIS lives inside the existing ERP shell.
 * The entry is shown even when the HIS database is unreachable.
 */
if (!class_exists(\Rateb\App\His\HisAccess::class) || !\Rateb\App\His\HisAccess::canOpenShell()) {
    return;
}

$opsSection(__('his_nav'), [
    ['his', 'his_nav_home', 'fa-hospital', '', ''],
    ['his/foundation', 'his_nav_foundation', 'fa-sitemap', '', ''],
    ['his/patients', 'his_nav_patients', 'fa-id-card', '', ''],
    ['his/appointments', 'his_nav_appointments', 'fa-calendar-check', '', ''],
    ['his/pharmacy', 'his_nav_pharmacy', 'fa-pills', '', ''],
    ['his/billing', 'his_nav_billing', 'fa-file-invoice-dollar', '', ''],
], 'fa-hospital');
