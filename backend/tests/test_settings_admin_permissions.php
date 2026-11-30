<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../controllers/SettingsController.php';
require_once __DIR__ . '/../services/SettingsAccessPolicy.php';

$db = (new Database())->connect();
$database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($database === 'agap_db' || !str_contains($database, 'test')) {
    fwrite(STDERR, "Use a disposable database whose name contains 'test'.\n");
    exit(1);
}

$passed = 0;
$check = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$message}\n";
};

$check(SettingsAccessPolicy::canManageOperational(2), 'Lupon Clerk keeps operational settings access');
$check(!SettingsAccessPolicy::canManageSensitive(2), 'Lupon Clerk is excluded from administrator-only settings');
$check(SettingsAccessPolicy::canManageSensitive(1), 'Administrator retains AI and security maintenance access');
$check(SettingsAccessPolicy::canManageOperational(6, 'Super Administrator'), 'Super Administrator retains operational settings access');
$check(SettingsAccessPolicy::canManageSensitive(6, 'Super Administrator'), 'Super Administrator retains sensitive settings access');
$check(!SettingsAccessPolicy::canManageOperational(5, 'Resident'), 'Resident is excluded from operational settings access');
$check(!SettingsAccessPolicy::canManageSensitive(5, 'Resident'), 'Resident is excluded from sensitive settings access');

$controller = new SettingsController($db);
$superAdminView = $controller->getSettings(6, 'Super Administrator');
$check(!empty($superAdminView['is_admin']) && !empty($superAdminView['can_manage_sensitive_settings']), 'settings API preserves Super Administrator sensitive-settings access');
$clerkView = $controller->getSettings(2);
$clerkSettings = $clerkView['settings'] ?? [];
$check(empty($clerkView['can_manage_sensitive_settings']), 'settings API marks Clerk as unable to manage sensitive settings');
$check(($clerkView['storage'] ?? []) === [] && ($clerkView['diagnostics'] ?? []) === [], 'settings API withholds storage and diagnostics from Clerk');
foreach ([
    'gemini_api_key', 'gemini_api_key_masked', 'gemini_model', 'ai_rate_limit_per_minute',
    'session_inactivity_timeout_min', 'password_expiration_days',
    'max_failed_login_attempts', 'lockout_duration_min',
] as $key) {
    $check(!array_key_exists($key, $clerkSettings), "settings API withholds {$key} from Clerk");
}

$adminView = $controller->getSettings(1);
$check(!empty($adminView['can_manage_sensitive_settings']), 'settings API preserves Administrator sensitive-settings access');
$check(!array_key_exists('gemini_api_key', $adminView['settings'] ?? []), 'settings API never returns the raw Gemini secret');

foreach ([
    ['gemini_model' => 'gemini-3.8-flash'],
    ['session_inactivity_timeout_min' => '60'],
    ['max_failed_login_attempts' => '6'],
] as $payload) {
    $blocked = $controller->updateSettings($payload, 1, 2);
    $check(empty($blocked['success']) && ($blocked['code'] ?? '') === 'ADMIN_ONLY_SETTING', 'Clerk direct request cannot modify ' . array_key_first($payload));
}

echo "Settings administrator permissions: {$passed} checks passed.\n";
