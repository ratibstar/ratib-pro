<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/**
 * Healthcare security gates apply only when explicitly enabled.
 * Default ERP behavior stays unchanged while this flag is off.
 */
final class HealthcareMode
{
    public static function enabled(): bool
    {
        if (defined('RATEB_HEALTHCARE_MODE')) {
            return (bool) RATEB_HEALTHCARE_MODE;
        }
        $env = getenv('RATEB_HEALTHCARE_MODE');
        if ($env === false) {
            return false;
        }

        return in_array(strtolower(trim((string) $env)), ['1', 'true', 'yes', 'on'], true);
    }
}
