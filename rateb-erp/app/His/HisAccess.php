<?php
declare(strict_types=1);

namespace Rateb\App\His;

use Rateb\App\Core\Auth;

/**
 * HIS shell access uses existing ERP authentication.
 * Clinical chart access stays closed in this phase.
 */
final class HisAccess
{
    public static function canOpenShell(): bool
    {
        if (!Auth::check()) {
            return false;
        }
        if (function_exists('rateb_is_super_admin') && rateb_is_super_admin()) {
            return true;
        }

        return (int) ($_SESSION['rateb_company_id'] ?? 0) > 0
            || (int) ($_SESSION['rateb_user_id'] ?? 0) > 0;
    }

    public static function clinicalOpen(): bool
    {
        return false;
    }
}
