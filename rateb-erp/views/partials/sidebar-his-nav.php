<?php
declare(strict_types=1);

/**
 * HIS lives inside the existing ERP shell.
 * The entry is shown even when the HIS database is unreachable.
 * The main HIS item opens the existing HIS home route in a new browser tab.
 */
if (!class_exists(\Rateb\App\His\HisAccess::class) || !\Rateb\App\His\HisAccess::canOpenShell()) {
    return;
}

$hisLinks = [
    ['his', 'his_nav_home', 'fa-hospital', '', ''],
    ['his/foundation', 'his_nav_foundation', 'fa-sitemap', '', ''],
    ['his/patients', 'his_nav_patients', 'fa-id-card', '', ''],
    ['his/appointments', 'his_nav_appointments', 'fa-calendar-check', '', ''],
    ['his/pharmacy', 'his_nav_pharmacy', 'fa-pills', '', ''],
    ['his/billing', 'his_nav_billing', 'fa-file-invoice-dollar', '', ''],
];

$hisHasActive = false;
if (isset($navActive) && is_callable($navActive)) {
    foreach ($hisLinks as $hisLink) {
        if ($navActive(rateb_app_route((string) $hisLink[0]))) {
            $hisHasActive = true;
            break;
        }
    }
}

$hisHref = function_exists('rateb_app_url')
    ? rateb_app_url('his')
    : rateb_url('admin/ops/his');
$hisEsc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$hisOpenClass = $hisHasActive ? ' is-open' : '';

echo '<style id="rateb-his-nav-new-tab">';
echo '.rateb-his-nav-main{gap:.35rem}';
echo '.rateb-his-nav-open{display:flex;align-items:center;gap:.55rem;flex:1;min-width:0;color:inherit;text-decoration:none}';
echo '.rateb-his-nav-expand{display:inline-flex;align-items:center;justify-content:center;border:0;background:transparent;color:inherit;padding:.15rem;cursor:pointer}';
echo '</style>';

echo '<div class="rateb-nav-group' . $hisOpenClass . '" data-nav-group data-his-nav-group>';
echo '<div class="rateb-nav-group-toggle rateb-his-nav-main">';
echo '<a href="' . $hisEsc($hisHref) . '" target="_blank" rel="noopener noreferrer" class="rateb-his-nav-open">';
echo '<i class="fas fa-hospital rateb-nav-group-icon"></i>';
echo '<span class="rateb-nav-group-label">' . $hisEsc(__('his_nav')) . '</span>';
echo '</a>';
echo '<button type="button" class="rateb-his-nav-expand" data-nav-group-toggle aria-expanded="' . ($hisHasActive ? 'true' : 'false') . '" aria-label="' . $hisEsc(__('his_nav')) . '">';
echo '<i class="fas fa-chevron-down rateb-nav-group-chevron" aria-hidden="true"></i>';
echo '</button>';
echo '</div>';
echo '<div class="rateb-nav-group-body">';

$renderHisBody = static function () use ($hisLinks, $opsLink): void {
    foreach ($hisLinks as $link) {
        $opsLink($link[0], $link[1], $link[2], $link[3] ?? '', $link[4] ?? '');
    }
};

if ($hisHasActive) {
    $renderHisBody();
} else {
    echo '<template data-rateb-nav-lazy>';
    $renderHisBody();
    echo '</template>';
}

echo '</div></div>';
