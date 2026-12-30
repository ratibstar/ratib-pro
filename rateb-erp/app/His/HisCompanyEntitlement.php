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
        return $slug !== '' && HisModuleCatalog::module($slug) !== null;
    }

    /** @return list<string> */
    public static function sectionSlugs(): array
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
        $stored = [];
        foreach ($modules as $key) {
            if (self::isSectionKey((string) $key)) {
                $stored[] = (string) $key;
            }
        }
        if ($stored === []) {
            return true;
        }

        return in_array(self::sectionKey($slug), $stored, true);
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
