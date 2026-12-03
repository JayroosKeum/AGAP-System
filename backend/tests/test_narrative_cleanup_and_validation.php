<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Complaint.php';
require_once __DIR__ . '/../models/Resident.php';
require_once __DIR__ . '/../services/CsrfService.php';
require_once __DIR__ . '/TestDataCleanup.php';

function assertNarrVal(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException("ASSERTION FAILED: {$msg}");
    }
    echo "PASS: {$msg}\n";
}

function narrHttp(string $base, array $session, string $method, string $path, array $postData = []): array
{
    $headers = [
        'Accept: application/json,text/html',
        'Cookie: PHPSESSID=' . $session['id'],
        'X-CSRF-Token: ' . $session['csrf_token'],
    ];
    $opts = [
        'method' => $method,
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
    ];
    if ($method === 'POST') {
        $postData['csrf_token'] = $postData['csrf_token'] ?? $session['csrf_token'];
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $opts['content'] = http_build_query($postData);
    }
    $opts['header'] = implode("\r\n", $headers) . "\r\n";

    $raw = @file_get_contents($base . $path, false, stream_context_create(['http' => $opts]));
    $status = 0;
    $respHeaders = $http_response_header ?? [];
    foreach ($respHeaders as $line) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $line, $m)) {
            $status = (int) $m[1];
        }
    }
    return [
        'status' => $status,
        'headers' => implode("\n", $respHeaders),
        'body' => is_string($raw) ? $raw : '',
    ];
}

$db = (new Database())->connect();
$cleanup = new TestDataCleanup($db);

$sessionDir = sys_get_temp_dir() . '/agap_narr_val_' . bin2hex(random_bytes(4));
mkdir($sessionDir, 0777, true);
$port = random_int(18700, 18999);
$base = "http://127.0.0.1:{$port}";
$docRoot = realpath(__DIR__ . '/../../');

$cmd = sprintf('php -d session.save_path=%s -S 127.0.0.1:%d -t %s', escapeshellarg($sessionDir), $port, escapeshellarg($docRoot));
$process = proc_open($cmd, [
    0 => ['pipe', 'r'],
    1 => ['file', $sessionDir . '/stdout.log', 'a'],
    2 => ['file', $sessionDir . '/stderr.log', 'a'],
], $pipes);

$createdUserIds = [];
$createdResidentIds = [];

try {
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        if (@file_get_contents($base . '/frontend/pages/auth/login.php') !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    assertNarrVal($ready, 'Ephemeral PHP HTTP server ready');

    $suffix = bin2hex(random_bytes(3));
    $roles = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
    $categoryId = (int) $db->query("SELECT category_id FROM complaint_categories WHERE is_active = 1 ORDER BY category_id LIMIT 1")->fetchColumn();
    assertNarrVal($categoryId > 0, 'An active complaint category is available for validation requests');

    $clerkUname = 'clerk_nv_' . $suffix;
    $db->prepare("INSERT INTO users (first_name, last_name, username, email, password_hash, role_id, status) VALUES ('Test', 'ClerkNV', ?, ?, ?, ?, 'Active')")
        ->execute([$clerkUname, $clerkUname . '@test.local', password_hash('Secret123!', PASSWORD_DEFAULT), (int) $roles['Lupon Clerk']]);
    $clerkId = (int) $db->lastInsertId();
    $createdUserIds[] = $clerkId;

    $resUname = 'res_nv_' . $suffix;
    $db->prepare("INSERT INTO users (first_name, last_name, username, email, password_hash, role_id, status) VALUES ('Ana', 'ResNV', ?, ?, ?, ?, 'Active')")
        ->execute([$resUname, $resUname . '@test.local', password_hash('Secret123!', PASSWORD_DEFAULT), (int) ($roles['Resident'] ?? 5)]);
    $resUserId = (int) $db->lastInsertId();
    $createdUserIds[] = $resUserId;

    $resModel = new Resident();
    $compResId = (int) $resModel->create([
        'first_name' => 'Ana',
        'last_name' => 'ResNV_' . $suffix,
        'contact_no' => '09175558801',
        'address' => '10 Sampaguita St, Purok 1, Tumana',
        'purok' => 'Purok 1',
        'residency_verified' => 1,
    ]);
    $createdResidentIds[] = $compResId;
    $db->prepare("INSERT INTO resident_user_profiles (user_id, resident_id) VALUES (?, ?)")->execute([$resUserId, $compResId]);

    $respResId = (int) $resModel->create([
        'first_name' => 'Marco',
        'last_name' => 'RespNV_' . $suffix,
        'contact_no' => '09175558802',
        'address' => '22 Molave St, Purok 2, Tumana',
        'purok' => 'Purok 2',
        'residency_verified' => 1,
    ]);
    $createdResidentIds[] = $respResId;

    $makeSession = static function (int $uid, int $rid, string $rname, string $uname) use ($sessionDir): array {
        $sid = 'agapnv' . bin2hex(random_bytes(8));
        $csrf = bin2hex(random_bytes(16));
        $_SESSION = [
            'user_id' => $uid,
            'role_id' => $rid,
            'role_name' => $rname,
            'username' => $uname,
            'first_name' => 'Test',
            'last_name' => $uname,
            'full_name' => 'Test ' . $uname,
            'csrf_token' => $csrf,
        ];
        file_put_contents($sessionDir . '/sess_' . $sid, session_encode());
        $_SESSION = [];
        return ['id' => $sid, 'csrf_token' => $csrf];
    };

    $clerkSess = $makeSession($clerkId, (int) $roles['Lupon Clerk'], 'Lupon Clerk', $clerkUname);
    $resSess = $makeSession($resUserId, (int) ($roles['Resident'] ?? 5), 'Resident', $resUname);

    // 1. UI checks: Staff complaint-create.php
    $staffCreate = narrHttp($base, $clerkSess, 'GET', '/frontend/pages/complaints/complaint-create.php');
    assertNarrVal(
        $staffCreate['status'] === 200
        && !str_contains($staffCreate['body'], 'Who (Sino)')
        && !str_contains($staffCreate['body'], 'When (Kailan)')
        && !str_contains($staffCreate['body'], 'Where (Saan)')
        && !str_contains($staffCreate['body'], "5 W&#39;s + How")
        && str_contains($staffCreate['body'], 'id="intakeRequirementsSummary"')
        && str_contains($staffCreate['body'], 'evaluateComplaintCompleteness')
        && str_contains($staffCreate['body'], 'syncSubmitButtonLock'),
        'Staff complaint-create.php removes Who/When/Where narrative prompts and enforces completeness validation lock'
    );

    // 2. UI checks: Resident complaint-create.php
    $resCreate = narrHttp($base, $resSess, 'GET', '/frontend/pages/complaints/complaint-create.php');
    assertNarrVal(
        $resCreate['status'] === 200
        && !str_contains($resCreate['body'], 'Who (Sino)')
        && !str_contains($resCreate['body'], 'When (Kailan)')
        && !str_contains($resCreate['body'], 'Where (Saan)')
        && !str_contains($resCreate['body'], "5 W&#39;s + How")
        && str_contains($resCreate['body'], 'id="intakeRequirementsSummary"')
        && str_contains($resCreate['body'], 'syncSubmitButtonLock'),
        'Resident complaint-create.php removes Who/When/Where narrative prompts and enforces completeness validation lock'
    );

    // 3. Server-side validation rejection checks via HTTP create.php?format=json
    $shortNarrRes = narrHttp($base, $clerkSess, 'POST', '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Short Narrative Reject',
        'category_id' => $categoryId,
        'case_type' => 'Civil',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_street' => 'Purok 2 Tumana',
        'incident_city' => 'Marikina City',
        'incident_barangay' => 'Tumana',
        'narrative' => 'Too short',
        'complainant_resident_id' => $compResId,
        'respondent_resident_id' => $respResId,
        'duplicate_acknowledged' => '1',
    ]);
    $shortJson = json_decode($shortNarrRes['body'], true);
    assertNarrVal(
        $shortNarrRes['status'] === 422
        && empty($shortJson['success'])
        && str_contains((string) ($shortJson['message'] ?? ''), '10'),
        'Server rejects too-short narrative (< 10 chars) with HTTP 422 validation error'
    );

    $missingLocRes = narrHttp($base, $clerkSess, 'POST', '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Missing Location Reject',
        'category_id' => $categoryId,
        'case_type' => 'Civil',
        'incident_date' => date('Y-m-d'),
        'incident_street' => '',
        'incident_city' => 'Marikina City',
        'incident_barangay' => 'Tumana',
        'narrative' => 'Valid substantive narrative describing the incident cleanly.',
        'complainant_resident_id' => $compResId,
        'respondent_resident_id' => $respResId,
        'duplicate_acknowledged' => '1',
    ]);
    assertNarrVal($missingLocRes['status'] === 422, 'Server rejects missing incident location with HTTP 422');

    $missingRespondentRes = narrHttp($base, $resSess, 'POST', '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Resident Missing Respondent Reject',
        'incident_datetime' => date('Y-m-d\TH:i', strtotime('-1 hour')),
        'incident_street' => 'Sampaguita St, Tumana',
        'incident_city' => 'Marikina City',
        'incident_barangay' => 'Tumana',
        'narrative' => 'Valid substantive resident statement explaining the neighbor dispute.',
        'privacy_notice_acknowledged' => '1',
    ]);
    $noRespJson = json_decode($missingRespondentRes['body'], true);
    assertNarrVal(
        $missingRespondentRes['status'] === 422 && !empty($noRespJson['message']),
        'Server rejects Resident submission without Respondent Name/Alias (HTTP 422)'
    );

    $missingDateRes = narrHttp($base, $clerkSess, 'POST', '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Missing Date Reject',
        'category_id' => $categoryId,
        'case_type' => 'Civil',
        'incident_date' => '',
        'incident_street' => 'Sampaguita St, Tumana',
        'incident_city' => 'Marikina City',
        'incident_barangay' => 'Tumana',
        'narrative' => 'Valid substantive statement describing the incident clearly.',
        'complainant_resident_id' => $compResId,
        'respondent_resident_id' => $respResId,
        'duplicate_acknowledged' => '1',
    ]);
    assertNarrVal($missingDateRes['status'] === 422, 'Server rejects missing incident date (HTTP 422)');

    // 4. Valid complete submission succeeds cleanly (HTTP 201)
    $validRes = narrHttp($base, $clerkSess, 'POST', '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Valid Complete Intake ' . $suffix,
        'category_id' => $categoryId,
        'case_type' => 'Civil',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_time' => '09:30',
        'incident_street' => 'Sampaguita St, Tumana',
        'incident_city' => 'Marikina City',
        'incident_barangay' => 'Tumana',
        'narrative' => 'Clear chronological statement describing the boundary wall encroachment in detail.',
        'complainant_resident_id' => $compResId,
        'respondent_resident_id' => $respResId,
        'duplicate_acknowledged' => '1',
        'privacy_notice_acknowledged' => '1',
        'jurisdiction_screened' => '1',
    ]);
    $validJson = json_decode($validRes['body'], true);
    $createdCid = (int) ($validJson['complaint_id'] ?? 0);
    if ($createdCid > 0) {
        $cleanup->trackComplaint($createdCid);
    }
    assertNarrVal(
        $validRes['status'] === 201 && !empty($validJson['success']) && $createdCid > 0,
        'Complete valid complaint submits cleanly with HTTP 201'
    );

    // 5. Check complaint-edit.php also omits Who/When/Where narrative guide and includes editRequirementsSummary
    $editPage = narrHttp($base, $clerkSess, 'GET', '/frontend/pages/complaints/complaint-edit.php?id=' . $createdCid);
    assertNarrVal(
        $editPage['status'] === 200
        && !str_contains($editPage['body'], 'Who (Sino)')
        && !str_contains($editPage['body'], "5 W&#39;s + How")
        && str_contains($editPage['body'], 'id="editRequirementsSummary"')
        && str_contains($editPage['body'], 'evaluateEditCompleteness'),
        'complaint-edit.php removes Who/When/Where narrative prompts and enforces completeness validation'
    );

    echo "\nALL NARRATIVE CLEANUP & STRICT VALIDATION TESTS PASSED.\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        @proc_close($process);
    }
    $cleanup->cleanup();
    if ($createdResidentIds) {
        $ph = implode(',', array_fill(0, count($createdResidentIds), '?'));
        $db->prepare("DELETE FROM resident_user_profiles WHERE resident_id IN ({$ph})")->execute($createdResidentIds);
        $db->prepare("DELETE FROM residents WHERE resident_id IN ({$ph})")->execute($createdResidentIds);
    }
    if ($createdUserIds) {
        $ph = implode(',', array_fill(0, count($createdUserIds), '?'));
        $db->prepare("DELETE FROM users WHERE user_id IN ({$ph})")->execute($createdUserIds);
    }
    if (is_dir($sessionDir)) {
        foreach (glob($sessionDir . '/*') ?: [] as $sf) {
            @unlink($sf);
        }
        @rmdir($sessionDir);
    }
}
