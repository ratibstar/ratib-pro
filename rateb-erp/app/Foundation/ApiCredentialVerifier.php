<?php
declare(strict_types=1);

namespace Rateb\App\Foundation;

/**
 * Shared password check for API tokens.
 * Accepts the same password columns as ERP web login.
 */
final class ApiCredentialVerifier
{
    /** @param array<string, mixed> $user */
    public static function passwordMatches(array $user, string $password): bool
    {
        if ($password === '') {
            return false;
        }
        foreach (['password', 'password_hash'] as $column) {
            if (!array_key_exists($column, $user)) {
                continue;
            }
            $hash = (string) ($user[$column] ?? '');
            if ($hash !== '' && password_verify($password, $hash)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $user */
    public static function healthcareTokenAllowed(array $user): bool
    {
        if (!HealthcareMode::enabled()) {
            return true;
        }

        return (int) ($user['two_factor_enabled'] ?? 0) === 1;
    }
}
