<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/OfflineSyncService.php';
require_once __DIR__ . '/../services/IdempotencyService.php';
require_once __DIR__ . '/../controllers/SettingsController.php';

function assertOff(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAILED: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

$db = (new Database())->connect();
OfflineSyncService::ensureSchema($db);

// 1. Verify persistent DB idempotency across temp-cache eviction
$scope = 'test_offline_replay_' . bin2hex(random_bytes(4));
$userId = 1;
$clientKey = 'off-test-' . bin2hex(random_bytes(6));
$_SERVER['HTTP_X_AGAP_IDEMPOTENCY_KEY'] = $clientKey;

$execCount = 0;
$first = IdempotencyService::run($db, $scope, $userId, ['sample' => 'val'], function () use (&$execCount): array {
    $execCount++;
    return ['success' => true, 'created_id' => 999];
});
assertOff(!empty($first['success']) && $execCount === 1, 'First idempotent run executes callback once');

// Remove temp-file cache to simulate hours later / Azure worker restart
$tempFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agap-idempotency-cache' . DIRECTORY_SEPARATOR . 'key_' . sha1($scope . ':' . $userId . ':' . $clientKey) . '.json';
if (is_file($tempFile)) {
    @unlink($tempFile);
}

$second = IdempotencyService::run($db, $scope, $userId, ['sample' => 'val'], function () use (&$execCount): array {
    $execCount++;
    return ['success' => true, 'created_id' => 1000];
});
assertOff(
    !empty($second['idempotent_replay']) && ($second['created_id'] ?? 0) === 999 && $execCount === 1,
    'Persistent DB sync_idempotency_keys replays original result without re-executing callback after file cache eviction'
);

// Clean up DB idempotency test row
$db->prepare('DELETE FROM sync_idempotency_keys WHERE scope = ? AND client_key = ?')->execute([$scope, $clientKey]);

// 2. Verify recordEvent telemetry + audit logging
$capTime = (new DateTimeImmutable('-5 minutes', new DateTimeZone('Asia/Manila')))->format(DATE_ATOM);
$evRes = OfflineSyncService::recordEvent($db, $userId, 'Test Admin', 'Administrator', [
    'client_key' => $clientKey,
    'module' => 'Complaints',
    'endpoint' => '/backend/api/complaints/create.php',
    'summary' => 'Offline sync verification test entry',
    'captured_offline_at' => $capTime,
    'status' => 'replayed',
    'http_status' => 201,
]);
assertOff(!empty($evRes['success']) && (int) ($evRes['delay_seconds'] ?? 0) >= 240, 'OfflineSyncService::recordEvent computes offline delay cleanly');

$recent = OfflineSyncService::getRecentEvents($db, 10, 'all');
assertOff(
    count(array_filter($recent['events'], static fn ($e) => (int) $e['event_id'] === (int) $evRes['event_id'])) === 1,
    'OfflineSyncService::getRecentEvents returns recorded sync event'
);
$db->prepare('DELETE FROM offline_sync_events WHERE event_id = ?')->execute([(int) $evRes['event_id']]);

// 3. Settings RBAC: Clerk blocked from offline policy keys; Admin allowed
$settingsCtrl = new SettingsController($db);
$clerkSave = $settingsCtrl->updateSettings(['offline_sync_enabled' => '0'], 2, 2, 'Lupon Clerk');
assertOff(empty($clerkSave['success']) && ($clerkSave['code'] ?? '') === 'ADMIN_ONLY_SETTING', 'Lupon Clerk blocked from changing offline sync policy');

$adminOrig = OfflineSyncService::getPolicy($db);
$adminSave = $settingsCtrl->updateSettings([
    'offline_sync_enabled' => '1',
    'offline_queue_retention_hours' => '240',
    'offline_clear_cache_on_logout' => '1',
], 1, 1, 'Administrator');
assertOff(!empty($adminSave['success']), 'Administrator saves offline sync policy cleanly');
$updatedPolicy = OfflineSyncService::getPolicy($db);
assertOff($updatedPolicy['offline_queue_retention_hours'] === 240, 'Saved offline retention hours persisted accurately');

// Restore original setting
$settingsCtrl->updateSettings([
    'offline_sync_enabled' => $adminOrig['offline_sync_enabled'] ? '1' : '0',
    'offline_queue_retention_hours' => (string) $adminOrig['offline_queue_retention_hours'],
    'offline_clear_cache_on_logout' => $adminOrig['offline_clear_cache_on_logout'] ? '1' : '0',
], 1, 1, 'Administrator');

// 4. Preload snapshot verifies canonical blocks & role scope
$snap = OfflineSyncService::buildPreloadSnapshot($db, 1, 1, 'Administrator');
assertOff(count($snap['canonical_blocks'] ?? []) === 65, 'Preload snapshot includes all 65 canonical Barangay Tumana blocks');

echo "ALL OFFLINE SYNC SERVICE TESTS PASSED.\n";
