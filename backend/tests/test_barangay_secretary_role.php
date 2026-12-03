<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../middleware/rbac.php';
require_once __DIR__ . '/../services/SettingsAccessPolicy.php';
require_once __DIR__ . '/../services/SecretaryDashboardService.php';
require_once __DIR__ . '/../controllers/SettingsController.php';
require_once __DIR__ . '/../models/User.php';

function assertSec(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("FAIL: {$msg}");
    }
    echo "PASS: {$msg}\n";
}

$db = (new Database())->connect();

// 1. Role and user seed verification
$roleId = (int) $db->query("SELECT role_id FROM roles WHERE role_name = 'Barangay Secretary' LIMIT 1")->fetchColumn();
assertSec($roleId > 0, 'Barangay Secretary role exists in roles table (id=' . $roleId . ')');

$uStmt = $db->prepare("SELECT user_id, username, role_id, status FROM users WHERE username = 'p.consulta' LIMIT 1");
$uStmt->execute();
$secUser = $uStmt->fetch(PDO::FETCH_ASSOC);
assertSec($secUser && (int) $secUser['role_id'] === $roleId && $secUser['status'] === 'Active', 'Seeded active user p.consulta mapped to Barangay Secretary role');

// 2. User::getStaffRoles and getAll(true) include Barangay Secretary
$userModel = new User();
$staffRoles = array_column($userModel->getStaffRoles(), 'role_name');
assertSec(in_array('Barangay Secretary', $staffRoles, true), 'User::getStaffRoles() exposes Barangay Secretary');
$staffUsers = array_column($userModel->getAll(true), 'username');
assertSec(in_array('p.consulta', $staffUsers, true), 'User::getAll(true) lists p.consulta');

// 3. Access policy & RBAC checks
assertSec(SettingsAccessPolicy::canManageOperational($roleId, 'Barangay Secretary') === true, 'SettingsAccessPolicy::canManageOperational allows Barangay Secretary');
assertSec(SettingsAccessPolicy::canManageSensitive($roleId, 'Barangay Secretary') === false, 'SettingsAccessPolicy::canManageSensitive blocks Barangay Secretary');

$_SESSION = [
    'user_id' => (int) $secUser['user_id'],
    'role_id' => $roleId,
    'role_name' => 'Barangay Secretary',
];
assertSec(agapDashboardUrl($db) === '../dashboard/secretary-dashboard.php', 'agapDashboardUrl() routes Barangay Secretary to secretary-dashboard.php');

$sampleCid = (int) $db->query("SELECT complaint_id FROM complaints WHERE is_draft = 0 AND deleted_at IS NULL ORDER BY complaint_id DESC LIMIT 1")->fetchColumn();
if ($sampleCid > 0) {
    assertSec(agapCanAccessComplaint($db, $sampleCid, (int) $secUser['user_id'], 'Barangay Secretary', 'read') === true, 'Barangay Secretary has read access to complaints');
    assertSec(agapCanAccessComplaint($db, $sampleCid, (int) $secUser['user_id'], 'Barangay Secretary', 'write') === false, 'Barangay Secretary does not have complaint mutation write access');
}

// 4. SettingsController secretary scope enforcement
$settingsCtrl = new SettingsController();
$blockedRes = $settingsCtrl->updateSettings(['captain_name' => 'Unauthorized Change'], (int) $secUser['user_id'], $roleId, 'Barangay Secretary');
assertSec($blockedRes['success'] === false && ($blockedRes['code'] ?? '') === 'ADMIN_ONLY_SETTING', 'SettingsController blocks Secretary from altering non-Secretary keys');

// Roundtrip Purok & Blocks cleanly
$before = $settingsCtrl->getSettings($roleId, 'Barangay Secretary')['settings']['barangay_puroks'] ?? '';
$testPuroks = SecretaryDashboardService::normalizePuroks((string) $before);
$testPuroks[] = ['name' => 'Purok Test', 'blocks' => 'Block Test'];
$overviewAfterAdd = [];
try {
    $saveRes = $settingsCtrl->updateSettings(['barangay_puroks' => $testPuroks], (int) $secUser['user_id'], $roleId, 'Barangay Secretary');
    assertSec($saveRes['success'] === true, 'SettingsController saves Secretary barangay_puroks cleanly');

    $overviewAfterAdd = SecretaryDashboardService::getOverviewData($db, 20);
    $purokNames = array_column($overviewAfterAdd['puroks'], 'name');
    assertSec(in_array('Purok Test', $purokNames, true), 'SecretaryDashboardService reflects added Purok from DB');
} finally {
    // Always restore the operational setting, including assertion failures.
    $origPuroks = SecretaryDashboardService::normalizePuroks((string) $before);
    $restoreRes = $settingsCtrl->updateSettings(['barangay_puroks' => $origPuroks], (int) $secUser['user_id'], $roleId, 'Barangay Secretary');
    if (($restoreRes['success'] ?? false) !== true) {
        fwrite(STDERR, "WARNING: Original barangay_puroks could not be restored.\n");
    }
}
assertSec(($restoreRes['success'] ?? false) === true, 'Original barangay_puroks cleanly restored');

// 5. Overview data structure check
assertSec(isset($overviewAfterAdd['kpis']['total'], $overviewAfterAdd['kpis']['settled'], $overviewAfterAdd['kpis']['minutes_recorded'], $overviewAfterAdd['kpis']['settlement_rate']), 'SecretaryDashboardService returns expected KPI keys');
echo "ALL BARANGAY SECRETARY BACKEND TESTS PASSED\n";
