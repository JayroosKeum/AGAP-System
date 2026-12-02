<?php

declare(strict_types=1);

/** Central role policy for the settings workspace and its API endpoints. */
final class SettingsAccessPolicy
{
    public static function canManageOperational(int $roleId, ?string $roleName = null): bool
    {
        $normalizedRole = trim((string) $roleName);
        return in_array($roleId, [1, 2], true)
            || in_array($normalizedRole, ['Administrator', 'Super Administrator', 'Lupon Clerk', 'Barangay Secretary', 'Secretary'], true);
    }

    public static function canManageSensitive(int $roleId, ?string $roleName = null): bool
    {
        $normalizedRole = trim((string) $roleName);
        return $roleId === 1
            || in_array($normalizedRole, ['Administrator', 'Super Administrator'], true);
    }
}
