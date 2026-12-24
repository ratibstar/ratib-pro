<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

use Rateb\App\Core\Csrf;
use Rateb\App\Core\SessionManager;

/**
 * HIS forms require a session-bound CSRF token.
 * ERP cookie fallback remains available while healthcare mode is off.
 */
final class HealthcareCsrf
{
    public static function validate(string $token): bool
    {
        if (!HealthcareMode::enabled()) {
            return Csrf::validate($token);
        }

        SessionManager::start();
        if ($token === '' || strlen($token) < 16) {
            return false;
        }
        $stored = $_SESSION['_csrf_token'] ?? '';

        return is_string($stored) && $stored !== '' && hash_equals($stored, $token);
    }
}
