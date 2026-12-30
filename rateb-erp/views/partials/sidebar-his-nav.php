<?php
declare(strict_types=1);

/**
 * HIS navigation lives inside the existing ERP shell.
 * Groups collapse with the current sidebar behavior.
 * Planned modules are labels only. Clinical charts stay closed.
 * Visibility follows HisAccess: tenant context plus an explicit his.* grant, or the
 * main-platform Super Admin shell. Linked HIS modules also require their own module permission.
 */
if (!class_exists(\Rateb\App\His\HisAccess::class) || !\Rateb\App\His\HisAccess::canOpenShell()) {
    return;
}

require_once RATEB_ROOT . '/app/His/HisNavigationCatalog.php';
require_once RATEB_ROOT . '/app/His/HisLucideIcons.php';
require_once RATEB_ROOT . '/app/His/FacilityWorkspaceCatalog.php';

$hisFacilityType = \Rateb\App\His\HisNavigationCatalog::facilityTypeForNav();
$hisGroups = \Rateb\App\His\HisNavigationCatalog::visibleGroups($hisFacilityType);
$hisSuperAdmin = function_exists('rateb_is_super_admin') && rateb_is_super_admin();
$hisCompanyAccess = $hisSuperAdmin
    || (function_exists('rateb_company_access_routes_enabled') && rateb_company_access_routes_enabled());
$hisEsc = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');

$hisItemVisible = static function (array $item) use ($hisSuperAdmin, $hisCompanyAccess): bool {
    if (!empty($item['super_only']) && !$hisSuperAdmin) {
        return false;
    }
    $hisItemId = (string) ($item['id'] ?? '');
    if ($hisItemId !== '' && empty($item['erp']) && !\Rateb\App\His\HisAccess::canOpenNavItem($hisItemId)) {
        return false;
    }
    if (!empty($item['erp'])) {
        $href = \Rateb\App\His\HisNavigationCatalog::hrefFor($item, $hisSuperAdmin) ?? (string) ($item['href'] ?? '');
        $entity = function_exists('rateb_entity_perms')
            ? rateb_entity_perms($href)
            : ['module' => '', 'view' => ''];
        $module = (string) ($item['module'] ?? '');
        $perm = (string) ($item['perm'] ?? '');
        if ($module === '') {
            $module = (string) ($entity['module'] ?? '');
        }
        if ($perm === '') {
            $perm = (string) ($entity['view'] ?? '');
        }
        if (in_array($module, ['access_control', 'access'], true) && !$hisCompanyAccess) {
            return false;
        }
        if ($perm === '' && $module === '') {
            return $hisSuperAdmin;
        }
        if (function_exists('rateb_nav_can') && !rateb_nav_can($perm, $module)) {
            return false;
        }

        return true;
    }
    $hisHref = (string) ($item['href'] ?? '');
    if (str_starts_with($hisHref, 'his/') && ($item['status'] ?? '') !== \Rateb\App\His\HisNavigationCatalog::PLANNED) {
        return \Rateb\App\His\HisAccess::canOpenModule(substr($hisHref, 4));
    }

    return true;
};

$hisItemActive = static function (?string $href) use ($navActive): bool {
    if ($href === null || $href === '' || !isset($navActive) || !is_callable($navActive)) {
        return false;
    }
    $route = function_exists('rateb_app_route') ? rateb_app_route($href) : $href;
    if ($navActive($route) || $navActive($href)) {
        return true;
    }

    return false;
};

$hisRenderItem = static function (array $item) use ($hisEsc, $hisSuperAdmin, $hisItemActive): void {
    $status = (string) ($item['status'] ?? \Rateb\App\His\HisNavigationCatalog::PLANNED);
    $label = __((string) ($item['label'] ?? ''));
    $icon = \Rateb\App\His\HisLucideIcons::svg((string) ($item['icon'] ?? 'circle'));
    $href = \Rateb\App\His\HisNavigationCatalog::hrefFor($item, $hisSuperAdmin);

    if ($status === \Rateb\App\His\HisNavigationCatalog::PLANNED || $href === null) {
        $plannedId = $hisEsc((string) ($item['id'] ?? 'planned'));
        echo '<span class="rateb-nav-link rateb-nav-link--planned" role="text" tabindex="-1" aria-disabled="true" data-his-nav-planned="' . $plannedId . '" title="' . $hisEsc(__('his_nav_planned_hint')) . '">';
        echo $icon;
        echo '<span>' . $hisEsc($label) . '</span>';
        echo '<span class="rateb-nav-status rateb-nav-status--planned">' . $hisEsc(__('his_nav_status_planned')) . '</span>';
        echo '</span>';
        return;
    }

    $url = function_exists('rateb_app_url') ? rateb_app_url($href) : $href;
    $active = $hisItemActive($href) ? ' active' : '';
    $statusClass = $status === \Rateb\App\His\HisNavigationCatalog::PARTIAL ? ' rateb-nav-link--partial' : '';
    echo '<a href="' . $hisEsc($url) . '" data-rateb-href="' . $hisEsc($url) . '" class="rateb-nav-link' . $active . $statusClass . '" onclick="return false;">';
    echo $icon;
    echo '<span>' . $hisEsc($label) . '</span>';
    if ($status === \Rateb\App\His\HisNavigationCatalog::PARTIAL) {
        echo '<span class="rateb-nav-status rateb-nav-status--partial">' . $hisEsc(__('his_nav_status_partial')) . '</span>';
    }
    echo '</a>';
};

foreach ($hisGroups as $hisGroup) {
    $visibleItems = [];
    foreach ($hisGroup['items'] as $hisItem) {
        if ($hisItemVisible($hisItem)) {
            $visibleItems[] = $hisItem;
        }
    }
    if ($visibleItems === []) {
        continue;
    }

    $hasActive = false;
    foreach ($visibleItems as $hisItem) {
        $href = \Rateb\App\His\HisNavigationCatalog::hrefFor($hisItem, $hisSuperAdmin);
        if ($hisItemActive($href)) {
            $hasActive = true;
            break;
        }
    }

    $openClass = $hasActive ? ' is-open' : '';
    echo '<div class="rateb-nav-group rateb-his-nav-group' . $openClass . '" data-nav-group data-his-nav-group="' . $hisEsc((string) $hisGroup['id']) . '">';
    echo '<button type="button" class="rateb-nav-group-toggle" aria-expanded="' . ($hasActive ? 'true' : 'false') . '" data-nav-group-toggle>';
    echo \Rateb\App\His\HisLucideIcons::svg((string) $hisGroup['icon'], 'rateb-lucide rateb-nav-group-icon');
    echo '<span class="rateb-nav-group-label">' . $hisEsc(__((string) $hisGroup['label'])) . '</span>';
    echo \Rateb\App\His\HisLucideIcons::svg('chevron-down', 'rateb-lucide rateb-nav-group-chevron');
    echo '</button>';
    echo '<div class="rateb-nav-group-body">';
    $renderBody = static function () use ($visibleItems, $hisRenderItem): void {
        foreach ($visibleItems as $hisItem) {
            $hisRenderItem($hisItem);
        }
    };
    if ($hasActive) {
        $renderBody();
    } else {
        echo '<template data-rateb-nav-lazy>';
        $renderBody();
        echo '</template>';
    }
    echo '</div></div>';
}
