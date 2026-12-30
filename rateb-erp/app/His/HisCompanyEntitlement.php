<?php
declare(strict_types=1);

namespace Rateb\App\His;

use Rateb\App\Services\PlanLimitService;
use Throwable;

/**
 * Company-wide HIS ceiling stored in rateb_companies.modules.
 * `his` opens the medical system. `his:{slug}` opens one HIS section.
 * A company with `his` and no section keys keeps every section open.
 * Role permissions stay separate and still decide who can act inside an allowed section.
 */
final class HisCompanyEntitlement
{
    public const MODULE = 'his';
    public const SECTION_PREFIX = 'his:';

    public static function sectionKey(string $slug): string
    {
        return self::SECTION_PREFIX . $slug;
    }

    public static function isSectionKey(string $key): bool
    {
        return str_starts_with($key, self::SECTION_PREFIX)
            && self::isKnownSection(substr($key, strlen(self::SECTION_PREFIX)));
    }

    public static function isKnownSection(string $slug): bool
    {
        if ($slug === '') {
            return false;
        }
        if (HisModuleCatalog::module($slug) !== null) {
            return true;
        }

        return in_array($slug, self::navItemIds(), true);
    }

    /** @return list<string> */
    public static function sectionSlugs(): array
    {
        $slugs = self::navItemIds();
        foreach (HisModuleCatalog::modules() as $module) {
            $slug = trim((string) ($module['slug'] ?? ''));
            if ($slug !== '' && !in_array($slug, $slugs, true)) {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    /**
     * Every HIS sidebar group and its HIS items, including planned sections.
     * ERP links stay on the ordinary company module list.
     *
     * @return list<array{id:string,label:string,items:list<array{id:string,label:string,module:string,status:string}>}>
     */
    public static function permissionGroups(): array
    {
        $groups = [];
        foreach (HisNavigationCatalog::groups() as $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                if (!empty($item['erp'])) {
                    continue;
                }
                $id = trim((string) ($item['id'] ?? ''));
                if ($id === '') {
                    continue;
                }
                $href = (string) ($item['href'] ?? '');
                $module = str_starts_with($href, 'his/') ? substr($href, 4) : '';
                $items[] = [
                    'id' => $id,
                    'label' => (string) ($item['label'] ?? $id),
                    'module' => $module,
                    'status' => (string) ($item['status'] ?? HisNavigationCatalog::PLANNED),
                ];
            }
            if ($items === []) {
                continue;
            }
            $groups[] = [
                'id' => (string) ($group['id'] ?? ''),
                'label' => (string) ($group['label'] ?? ''),
                'items' => $items,
            ];
        }

        return $groups;
    }

    /** @return list<string> */
    public static function navItemIds(): array
    {
        $ids = [];
        foreach (self::permissionGroups() as $group) {
            foreach ($group['items'] as $item) {
                $ids[] = $item['id'];
            }
        }

        return $ids;
    }

    public static function moduleForNavItem(string $itemId): string
    {
        foreach (self::permissionGroups() as $group) {
            foreach ($group['items'] as $item) {
                if ($item['id'] === $itemId) {
                    return $item['module'];
                }
            }
        }

        return '';
    }

    /** @return list<string> */
    public static function sectionKeys(): array
    {
        return array_map([self::class, 'sectionKey'], self::sectionSlugs());
    }

    /**
     * @param list<string> $posted
     * @return list<string>
     */
    public static function normalizeSavedModules(array $posted): array
    {
        $posted = array_values(array_unique(array_filter(array_map('strval', $posted))));
        $hisOn = in_array(self::MODULE, $posted, true);
        $sections = [];
        foreach ($posted as $key) {
            if (self::isSectionKey($key)) {
                $sections[] = $key;
            }
        }

        $kept = [];
        foreach ($posted as $key) {
            if ($key === self::MODULE || self::isSectionKey($key) || str_starts_with($key, self::SECTION_PREFIX)) {
                continue;
            }
            $kept[] = $key;
        }

        if (!$hisOn) {
            return array_values(array_unique($kept));
        }

        $kept[] = self::MODULE;
        if ($sections === []) {
            $sections = self::sectionKeys();
        } else {
            foreach ($sections as $key) {
                $slug = substr($key, strlen(self::SECTION_PREFIX));
                $module = self::moduleForNavItem($slug);
                if ($module !== '' && self::isKnownSection($module)) {
                    $sections[] = self::sectionKey($module);
                }
            }
        }

        return array_values(array_unique(array_merge($kept, $sections)));
    }

    /**
     * @param list<string> $modules
     */
    public static function companyHasHis(array $modules): bool
    {
        return in_array(self::MODULE, $modules, true);
    }

    /**
     * @param list<string> $modules
     */
    public static function companyHasSection(array $modules, string $slug): bool
    {
        if (!self::companyHasHis($modules) || !self::isKnownSection($slug)) {
            return false;
        }
        $stored = self::storedSectionSlugs($modules);
        if ($stored === [] || self::storedGrantIsComplete($stored)) {
            return true;
        }
        if (in_array($slug, $stored, true)) {
            return true;
        }
        foreach (self::permissionGroups() as $group) {
            foreach ($group['items'] as $item) {
                if ($item['module'] === $slug && in_array($item['id'], $stored, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<string> $modules
     */
    public static function companyHasNavItem(array $modules, string $itemId): bool
    {
        if (!self::companyHasHis($modules) || $itemId === '' || !in_array($itemId, self::navItemIds(), true)) {
            return false;
        }
        $stored = self::storedSectionSlugs($modules);
        if ($stored === [] || self::storedGrantIsComplete($stored)) {
            return true;
        }
        if (in_array($itemId, $stored, true)) {
            return true;
        }
        $module = self::moduleForNavItem($itemId);
        if ($module === '' || !in_array($module, $stored, true)) {
            return false;
        }
        // A legacy save stored module keys only. Keep that module's linked screens open,
        // and keep planned items closed until the company saves the full section list.
        if (self::storedGrantIsLegacyModules($stored)) {
            return $itemId === $module || self::navItemIsLinked($itemId);
        }

        return $itemId === $module;
    }

    public static function runtimeCompanyHasNavItem(int $companyId, string $itemId): bool
    {
        return self::companyHasNavItem(self::runtimeModules($companyId), $itemId);
    }

    /**
     * @param list<string> $modules
     * @return list<string>
     */
    private static function storedSectionSlugs(array $modules): array
    {
        $stored = [];
        foreach ($modules as $key) {
            $key = (string) $key;
            if (self::isSectionKey($key)) {
                $stored[] = substr($key, strlen(self::SECTION_PREFIX));
            }
        }

        return array_values(array_unique($stored));
    }

    /** @param list<string> $stored */
    private static function storedGrantIsComplete(array $stored): bool
    {
        foreach (self::moduleSlugs() as $slug) {
            if (!in_array($slug, $stored, true)) {
                return false;
            }
        }

        return $stored !== [];
    }

    /** @param list<string> $stored */
    private static function storedGrantIsLegacyModules(array $stored): bool
    {
        $modules = self::moduleSlugs();
        foreach ($stored as $slug) {
            if (!in_array($slug, $modules, true)) {
                return false;
            }
        }

        return $stored !== [];
    }

    private static function navItemIsLinked(string $itemId): bool
    {
        return self::moduleForNavItem($itemId) !== '';
    }

    /** @return list<string> */
    private static function moduleSlugs(): array
    {
        $slugs = [];
        foreach (HisModuleCatalog::modules() as $module) {
            $slug = trim((string) ($module['slug'] ?? ''));
            if ($slug !== '') {
                $slugs[] = $slug;
            }
        }

        return $slugs;
    }

    public static function runtimeCompanyHasHis(int $companyId): bool
    {
        return self::companyHasHis(self::runtimeModules($companyId));
    }

    public static function runtimeCompanyHasSection(int $companyId, string $slug): bool
    {
        return self::companyHasSection(self::runtimeModules($companyId), $slug);
    }

    /** @return list<string> */
    private static function runtimeModules(int $companyId): array
    {
        if ($companyId < 1) {
            return [];
        }
        try {
            $limits = (new PlanLimitService())->getLimits($companyId);
            $modules = $limits['modules'] ?? [];

            return is_array($modules) ? array_values(array_map('strval', $modules)) : [];
        } catch (Throwable) {
            return [];
        }
    }
}
