<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/QuickGrievanceService.php';
require_once __DIR__ . '/../services/BpsoIntakeService.php';
require_once __DIR__ . '/../models/Complaint.php';

$db = (new Database())->connect();
$database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
if ($database === 'agap_db' || !str_contains($database, 'test')) {
    fwrite(STDERR, "Use a disposable database whose name contains 'test'.\n"); exit(1);
}

$passed = 0;
$check = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) { fwrite(STDERR, "FAIL: {$message}\n"); exit(1); }
    $passed++; echo "PASS: {$message}\n";
};

$residentRole = (int) $db->query("SELECT role_id FROM roles WHERE role_name = 'Resident' LIMIT 1")->fetchColumn();
$tag = bin2hex(random_bytes(4));
$db->prepare("INSERT INTO users (first_name,last_name,username,email,password_hash,role_id,status) VALUES ('Quick','Resident',?,?,?,?,'Active')")
    ->execute(['quick_workflow_' . $tag, 'quick.workflow.' . $tag . '@test.local', password_hash('TestPassword123!', PASSWORD_DEFAULT), $residentRole]);
$userId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO residents (first_name,last_name,contact_no,address,house_street,purok,barangay,city_municipality,residency_verified) VALUES ('Quick','Resident','09170009999','12 Test St., Tumana','12 Test St.','Purok 1','Tumana','Marikina City',1)")->execute();
$profileResidentId = (int) $db->lastInsertId();
$db->prepare('INSERT INTO resident_user_profiles (user_id,resident_id) VALUES (?,?)')->execute([$userId,$profileResidentId]);
$usersBefore = (int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn();

$service = new QuickGrievanceService($db);
$draft = $service->save($userId, [
    'action' => 'draft', 'respondent_first_name' => 'Sample', 'respondent_last_name' => 'Person',
    'narrative' => 'A short grievance summary for later completion.',
]);
$check(!empty($draft['success']) && !empty($draft['is_draft']), 'resident can save an essential-details draft');
$complaintId = (int) $draft['complaint_id'];
$row = $db->query('SELECT * FROM complaints WHERE complaint_id = ' . $complaintId)->fetch(PDO::FETCH_ASSOC);
$check((int) $row['is_draft'] === 1 && $row['assigned_queue'] === 'RESIDENT_DRAFT', 'draft stays outside staff queues');
$check(str_starts_with((string) $row['intake_reference'], 'QGR-'), 'draft receives one stable QGR reference');
$check((int) $db->query('SELECT COUNT(*) FROM users')->fetchColumn() === $usersBefore, 'quick intake does not create another resident account');

$bpsoId = (int) $db->query("SELECT user_id FROM users WHERE username='bpso' LIMIT 1")->fetchColumn();
$blocked = (new BpsoIntakeService($db))->reviewOnlineIntake($complaintId, 'endorse', [
    'identity_verified' => 1, 'details_verified' => 1, 'respondent_in_tumana' => 1,
], $bpsoId);
$check(empty($blocked['success']), 'BPSO cannot advance a Draft / Needs Completion record');

// Defense in depth: even a malformed record that bypassed the BPSO state must
// still be rejected by LISO when its Quick Grievance completion fields are absent.
$db->prepare("UPDATE complaints SET is_draft = 0, assigned_queue = 'LISO_SCREENING', bpso_status = 'Endorsed to LISO', status = 'Under Review' WHERE complaint_id = ?")->execute([$complaintId]);
$lisoBlocked = (new Complaint($db))->review($complaintId, 'Accepted', 'Test screening', $bpsoId, false, '', ['jurisdiction_confirmed' => 1]);
$check(empty($lisoBlocked['success']), 'LISO cannot advance an incomplete Quick Grievance to Paanyaya');
$db->prepare("UPDATE complaints SET is_draft = 1, assigned_queue = 'RESIDENT_DRAFT', bpso_status = 'Pending BPSO Review', status = 'Filed' WHERE complaint_id = ?")->execute([$complaintId]);

$incomplete = $service->save($userId, [
    'complaint_id' => $complaintId, 'action' => 'submit', 'respondent_first_name' => 'Sample',
    'respondent_last_name' => 'Person', 'narrative' => 'A short grievance summary for later completion.',
]);
$check(empty($incomplete['success']), 'incomplete quick intake cannot be submitted to BPSO');
$check((int) $db->query('SELECT is_draft FROM complaints WHERE complaint_id = ' . $complaintId)->fetchColumn() === 1, 'failed completion keeps the same draft unchanged');

$complete = $service->save($userId, [
    'complaint_id' => $complaintId, 'action' => 'submit', 'respondent_first_name' => 'Sample',
    'respondent_last_name' => 'Person', 'respondent_address' => '45 Example St., Tumana',
    'incident_location' => 'Purok 1, Barangay Tumana', 'incident_date' => date('Y-m-d'),
    'incident_time_unknown' => 1, 'narrative' => 'A completed grievance summary with the required incident information.',
    'privacy_ack' => 1,
]);
$check(!empty($complete['success']) && empty($complete['is_draft']), 'completed record enters preliminary BPSO review');
$check((int) $complete['complaint_id'] === $complaintId, 'completion updates the same complaint instead of creating a duplicate');
$check((int) $db->query('SELECT COUNT(*) FROM complaints WHERE complaint_id = ' . $complaintId)->fetchColumn() === 1, 'one complaint record remains after draft completion');
$check((string) $db->query('SELECT assigned_queue FROM complaints WHERE complaint_id = ' . $complaintId)->fetchColumn() === 'BPSO_VALIDATION', 'completed quick grievance joins the standard BPSO queue');

echo "Quick grievance workflow: {$passed} checks passed.\n";
