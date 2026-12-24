<?php
declare(strict_types=1);

/**
 * HIS lives inside the existing ERP shell.
 * The entry is shown even when the HIS database is unreachable.
 * Links stay in the current tab and use the existing HIS routes.
 */
if (!class_exists(\Rateb\App\His\HisAccess::class) || !\Rateb\App\His\HisAccess::canOpenShell()) {
    return;
}

$opsLink('his', 'his_nav_home', 'fa-hospital', '', '');
$opsLink('his/foundation', 'his_nav_foundation', 'fa-sitemap', '', '');
$opsLink('his/patients', 'his_nav_patients', 'fa-id-card', '', '');
$opsLink('his/appointments', 'his_nav_appointments', 'fa-calendar-check', '', '');
$opsLink('his/pharmacy', 'his_nav_pharmacy', 'fa-pills', '', '');
$opsLink('his/billing', 'his_nav_billing', 'fa-file-invoice-dollar', '', '');
$opsLink('his/laboratory', 'his_nav_laboratory', 'fa-flask', '', '');
$opsLink('his/radiology', 'his_nav_radiology', 'fa-x-ray', '', '');

if (class_exists(\Rateb\App\His\HisModuleCatalog::class)) {
    $listed = ['foundation', 'patients', 'appointments', 'pharmacy', 'billing', 'laboratory', 'radiology'];
    foreach (\Rateb\App\His\HisModuleCatalog::modules() as $hisModule) {
        $slug = (string) ($hisModule['slug'] ?? '');
        if ($slug === '' || in_array($slug, $listed, true)) {
            continue;
        }
        $opsLink('his/' . $slug, 'his_nav_' . $slug, (string) ($hisModule['icon'] ?? 'fa-hospital'), '', '');
    }
}
