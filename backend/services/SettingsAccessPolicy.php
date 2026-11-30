<?php

declare(strict_types=1);

/** Central role policy for the settings workspace and its API endpoints. */
final class SettingsAccessPolicy
{
    public static function canManageOperational(int $roleId): bool
    {
        return in_array($roleId, [1, 2], true);
    }

    public static function canManageSensitive(int $roleId): bool
    {
        return $roleId === 1;
    }
}
