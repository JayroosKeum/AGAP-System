<?php

declare(strict_types=1);

/**
 * Remove known automated-test fixtures from the local AGAP database.
 *
 * Dry run (default): php backend/scripts/cleanup_synthetic_test_data.php
 * Execute:           php backend/scripts/cleanup_synthetic_test_data.php --execute
 *
 * The script intentionally refuses to operate on any database other than
 * `agap_db`. Audit-trail rows are append-only and are never deleted.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../tests/TestDataCleanup.php';

$execute = in_array('--execute', $argv, true);
$db = (new Database())->connect();
$databaseName = (string) $db->query('SELECT DATABASE()')->fetchColumn();

if ($databaseName !== 'agap_db') {
    fwrite(STDERR, "Refusing cleanup: expected local database agap_db, connected to {$databaseName}.\n");
    exit(2);
}

$userPredicate = <<<'SQL'
(
    username REGEXP '^(run_e2e_|e2e_|clerk_nv_|res_nv_|clerk_seg_|admin_seg_|bpso_seg_|resident_bpso-|server_bpso-|liso_bpso-|bpso_bpso-|admin_bpso-|tmp_)'
    OR (
        (LOWER(first_name) IN ('test', 'codex') OR LOWER(last_name) REGEXP '^(test|codex)')
        AND LOWER(email) REGEXP '@(test\\.local|agap\\.test|tmp\\.local|example\\.invalid)$'
    )
)
SQL;

$userRows = $db->query("SELECT user_id, username, email FROM users WHERE {$userPredicate} ORDER BY user_id")->fetchAll();
$userIds = array_map(static fn (array $row): int => (int) $row['user_id'], $userRows);

$complaintConditions = [
    "complaint_number REGEXP '^(run_e2e_|e2e_|clerk_nv_|bpso_seg_|resident_bpso-|tmp_|INT-(UNAPP|ELIG|PAAN|FORMAL)-|INT-2026-000499$)'",
    "intake_reference REGEXP '^(run_e2e_|e2e_|clerk_nv_|bpso_seg_|resident_bpso-|tmp_|INT-(UNAPP|ELIG|PAAN|FORMAL)-|INT-2026-000499$)'",
    "complaint_title REGEXP '(Valid Complete Intake|Unapproved Pending Blotter|LISO Approved Needs Setup|Informal Stage0 Paanyaya|Formal Docketed Mediation)'",
    "CONCAT_WS(' ', complaint_title, narrative, requested_resolution) REGEXP '(^|[[:space:]:])QA([[:space:]]|$)|Synthetic|Testing backend|Test arbitration|test fixture|referral test|E2E'",
    "EXISTS (
        SELECT 1
        FROM complaint_parties cp_fixture
        JOIN residents r_fixture ON r_fixture.resident_id = cp_fixture.resident_id
        WHERE cp_fixture.complaint_id = complaints.complaint_id
          AND (LOWER(r_fixture.first_name) IN ('testquick', 'codextest', 'e2e') OR r_fixture.last_name REGEXP 'dup-[0-9a-f]+$')
    )",
];
$params = [];
if ($userIds !== []) {
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    foreach (['encoded_by', 'submitted_by', 'bpso_reviewed_by', 'liso_reviewed_by', 'liso_assigned_to', 'docketed_by'] as $column) {
        $complaintConditions[] = "{$column} IN ({$placeholders})";
        array_push($params, ...$userIds);
    }
}

$complaintSql = 'SELECT complaint_id, complaint_number, complaint_title FROM complaints WHERE ' . implode(' OR ', $complaintConditions) . ' ORDER BY complaint_id';
$complaintStmt = $db->prepare($complaintSql);
$complaintStmt->execute($params);
$complaintRows = $complaintStmt->fetchAll();
$complaintIds = array_map(static fn (array $row): int => (int) $row['complaint_id'], $complaintRows);

$residentSql = "SELECT DISTINCT r.resident_id, r.first_name, r.last_name
                FROM residents r
                LEFT JOIN resident_user_profiles rup ON rup.resident_id = r.resident_id
                WHERE LOWER(r.first_name) IN ('testquick', 'codextest', 'e2e')
                   OR r.last_name REGEXP '^(ResNV_|RespNV_|Comp[0-9a-f]{6}$|Resp[0-9a-f]{6}$|.*dup-[0-9a-f]+$)'
                   OR r.resident_id IN (
                       SELECT cp_legacy.resident_id
                       FROM complaint_parties cp_legacy
                       JOIN complaints c_legacy ON c_legacy.complaint_id = cp_legacy.complaint_id
                       WHERE (c_legacy.complaint_number = 'INT-2026-000499' OR c_legacy.intake_reference = 'INT-2026-000499')
                         AND cp_legacy.party_type = 'Complainant'
                   )";
$residentParams = [];
if ($userIds !== []) {
    $residentSql .= ' OR rup.user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')';
    $residentParams = $userIds;
}
$residentSql .= ' ORDER BY r.resident_id';
$residentStmt = $db->prepare($residentSql);
$residentStmt->execute($residentParams);
$residentRows = $residentStmt->fetchAll();
$residentIds = array_map(static fn (array $row): int => (int) $row['resident_id'], $residentRows);

echo ($execute ? "EXECUTE" : "DRY RUN") . " synthetic fixture cleanup on agap_db\n";
echo 'Users: ' . count($userRows) . "\n";
foreach ($userRows as $row) {
    echo "  user #{$row['user_id']} {$row['username']} <{$row['email']}>\n";
}
echo 'Complaints: ' . count($complaintRows) . "\n";
foreach ($complaintRows as $row) {
    echo "  complaint #{$row['complaint_id']} {$row['complaint_number']} — {$row['complaint_title']}\n";
}
echo 'Residents: ' . count($residentRows) . "\n";

if (!$execute) {
    echo "No rows changed. Re-run with --execute after reviewing this list.\n";
    exit(0);
}

$db->beginTransaction();
try {
    $cleanup = new TestDataCleanup($db);
    foreach ($complaintIds as $complaintId) {
        $cleanup->trackComplaint($complaintId);
    }
    $cleanup->cleanup();

    if ($userIds !== []) {
        $ph = implode(',', array_fill(0, count($userIds), '?'));
        // These tables use RESTRICT user references; rows owned by synthetic
        // accounts are fixtures too. Audit trails are deliberately excluded.
        foreach ([
            "DELETE FROM liso_duty_sessions WHERE user_id IN ({$ph}) OR started_by IN ({$ph}) OR ended_by IN ({$ph})",
            "DELETE FROM pangkat_roster_groups WHERE chairman_id IN ({$ph}) OR secretary_id IN ({$ph}) OR member_id IN ({$ph})",
        ] as $sql) {
            $stmt = $db->prepare($sql);
            $stmt->execute(array_merge($userIds, $userIds, $userIds));
        }
        $db->prepare("DELETE FROM users WHERE user_id IN ({$ph})")->execute($userIds);
    }

    if ($residentIds !== []) {
        $ph = implode(',', array_fill(0, count($residentIds), '?'));
        $db->prepare("DELETE FROM resident_user_profiles WHERE resident_id IN ({$ph})")->execute($residentIds);
        $db->prepare("DELETE FROM residents WHERE resident_id IN ({$ph})")->execute($residentIds);
    }

    $db->commit();
    echo "Cleanup committed. Append-only audit_trails were preserved.\n";
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "Cleanup rolled back: {$e->getMessage()}\n");
    exit(1);
}
