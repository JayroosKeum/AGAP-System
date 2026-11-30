<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Resident.php';
require_once __DIR__ . '/../services/BpsoIntakeService.php';
require_once __DIR__ . '/../services/ComplaintInformationService.php';
require_once __DIR__ . '/../services/PaanyayaPreparationService.php';
require_once __DIR__ . '/TestDataCleanup.php';

function assertUi(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("FAILED: {$message}");
    }
    echo "PASS: {$message}\n";
}

function uiHttpCall(string $base, ?array $session, string $path, ?array $postData = null, bool $jsonBody = false, bool $acceptJson = false): array
{
    $headers = $acceptJson ? ['Accept: application/json'] : ['Accept: text/html,application/json'];
    if ($session !== null) {
        $headers[] = 'Cookie: PHPSESSID=' . $session['id'];
        $headers[] = 'X-CSRF-Token: ' . $session['csrf_token'];
    }
    $options = [
        'header' => $headers,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 20,
    ];
    if ($postData !== null) {
        $options['method'] = 'POST';
        if ($jsonBody) {
            $options['header'][] = 'Content-Type: application/json';
            $options['content'] = json_encode($postData);
        } else {
            $options['header'][] = 'Content-Type: application/x-www-form-urlencoded';
            $options['content'] = http_build_query($postData);
        }
    }
    $stream = @fopen($base . $path, 'rb', false, stream_context_create(['http' => $options]));
    if ($stream === false) {
        throw new RuntimeException("No HTTP response for {$path}");
    }
    $meta = stream_get_meta_data($stream);
    $body = (string) stream_get_contents($stream);
    fclose($stream);
    $statusLine = $meta['wrapper_data'][0] ?? '';
    $status = (int) (explode(' ', (string) $statusLine)[1] ?? 0);
    return [
        'status' => $status,
        'headers' => $meta['wrapper_data'] ?? [],
        'body' => $body,
        'json' => json_decode($body, true),
    ];
}

$db = (new Database())->connect();
$token = 'bpsoui-' . bin2hex(random_bytes(5));
$root = dirname(__DIR__, 2);
$sessionDir = sys_get_temp_dir() . '/agap-bpsoui-sessions-' . $token;
if (!is_dir($sessionDir)) {
    mkdir($sessionDir, 0770, true);
}
$logPath = sys_get_temp_dir() . '/agap-bpsoui-http-' . $token . '.log';

$cleanup = new TestDataCleanup($db);
$createdUserIds = [];
$createdResidentIds = [];
$process = null;

try {
    $roles = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
    $insUser = $db->prepare(
        "INSERT INTO users (first_name, last_name, username, email, password_hash, role_id, status)
         VALUES (?, ?, ?, ?, ?, ?, 'Active')"
    );
    $actors = [];
    foreach (['bpso' => 'BPSO', 'resident' => 'Resident'] as $key => $roleName) {
        $uname = "{$key}_{$token}";
        $insUser->execute(['Test', ucfirst($key), $uname, "{$uname}@agap.test", password_hash($token, PASSWORD_DEFAULT), (int) $roles[$roleName]]);
        $uid = (int) $db->lastInsertId();
        $createdUserIds[] = $uid;
        $actors[$key] = [
            'user_id' => $uid,
            'role_id' => (int) $roles[$roleName],
            'role_name' => $roleName,
            'username' => $uname,
        ];
    }

    $resModel = new Resident();
    $compResId = (int) $resModel->create([
        'first_name' => 'Ana',
        'last_name' => 'Reyes_' . $token,
        'contact_no' => '09175550333',
        'address' => '18 Sampaguita St, Barangay Tumana, Marikina City',
        'purok' => 'Purok 1',
        'residency_verified' => 1,
    ]);
    $createdResidentIds[] = $compResId;
    $db->prepare('INSERT INTO resident_user_profiles (user_id, resident_id) VALUES (?, ?)')->execute([$actors['resident']['user_id'], $compResId]);

    $port = random_int(23000, 28999);
    $cmd = sprintf(
        'php -d session.save_path=%s -S 127.0.0.1:%d -t %s',
        escapeshellarg($sessionDir),
        $port,
        escapeshellarg($root)
    );
    $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']], $pipes);
    assertUi(is_resource($process), 'Started ephemeral PHP test HTTP server');
    $base = "http://127.0.0.1:{$port}";
    $ready = false;
    for ($i = 0; $i < 20; $i++) {
        usleep(150000);
        if (@file_get_contents($base . '/frontend/pages/auth/login.php') !== false) {
            $ready = true;
            break;
        }
    }
    assertUi($ready, 'Ephemeral HTTP server ready');

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $sessions = [];
    foreach ($actors as $key => $actor) {
        $sid = 'sess' . bin2hex(random_bytes(8));
        $csrf = bin2hex(random_bytes(16));
        $_SESSION = [
            'user_id' => $actor['user_id'],
            'role_id' => $actor['role_id'],
            'role_name' => $actor['role_name'],
            'username' => $actor['username'],
            'csrf_token' => $csrf,
        ];
        file_put_contents($sessionDir . '/sess_' . $sid, session_encode());
        $_SESSION = [];
        $sessions[$key] = ['id' => $sid, 'csrf_token' => $csrf];
    }
    session_write_close();

    // 1. Check complaint-create.php HTML for Resident: Pangalan ng Inirereklamo not required, alias present, single-word JS fixed
    $createPage = uiHttpCall($base, $sessions['resident'], '/frontend/pages/complaints/complaint-create.php');
    assertUi($createPage['status'] === 200, 'Resident complaint-create.php returns HTTP 200');
    assertUi(
        preg_match('/<input[^>]*id="fiveRespondentName"[^>]*>/i', $createPage['body'], $mName) === 1
        && !preg_match('/\brequired\b/i', $mName[0]),
        'fiveRespondentName does not have HTML required attribute'
    );
    assertUi(
        !str_contains($createPage['body'], '1. Pangalan ng Inirereklamo</span> <span class="required-mark">*</span>'),
        '1. Pangalan ng Inirereklamo label does not display required asterisk'
    );
    assertUi(str_contains($createPage['body'], 'id="fiveRespondentAlias"'), 'Alyas input exists on complaint-create.php');
    assertUi(!str_contains($createPage['body'], "lastName = parts.length > 1 ? parts.at(-1) : (parts[0] || '')"), 'Single-word name duplication removed from upsertFiveFieldRespondent');
    assertUi(!str_contains($createPage['body'], "canonical.last.value = nameParts.length > 1 ? nameParts.at(-1) : (nameParts[0] || '')"), 'Single-word name duplication removed from syncFiveFields');

    // 2. Reject submission when BOTH respondent name and alias are empty
    $missingBoth = uiHttpCall($base, $sessions['resident'], '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Missing Respondent ' . $token,
        'narrative' => 'Testing missing respondent name and alias.',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_purok' => 'Purok 2',
        'incident_street' => 'Tumana Market',
        'complainant_resident_id' => $compResId,
        'respondent_name' => '',
        'respondent_first_name' => '',
        'respondent_last_name' => '',
        'respondent_alias' => '',
        'privacy_notice_acknowledged' => 1,
    ], false, true);
    assertUi($missingBoth['status'] === 422, 'Submission without respondent name or alias is rejected (422)');

    // 3. Submit with alias only
    $aliasOnly = uiHttpCall($base, $sessions['resident'], '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Alias Only Concern ' . $token,
        'narrative' => 'Loud noise from neighbor known only by alias.',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_purok' => 'Purok 2',
        'incident_street' => '45 Narra St, Tumana',
        'complainant_resident_id' => $compResId,
        'respondent_name' => '',
        'respondent_first_name' => '',
        'respondent_last_name' => '',
        'respondent_alias' => 'Ka Boying_' . $token,
        'respondent_address' => '45 Narra St, Purok 2, Tumana',
        'respondent_purok' => 'Purok 2',
        'privacy_notice_acknowledged' => 1,
    ], false, true);
    assertUi($aliasOnly['status'] === 201 && !empty($aliasOnly['json']['complaint_id']), 'Alias-only submission succeeds');
    $aliasId = (int) $aliasOnly['json']['complaint_id'];
    $cleanup->trackComplaint($aliasId);
    $aliasView = uiHttpCall($base, $sessions['bpso'], '/backend/api/complaints/view.php?id=' . $aliasId, null, false, true);
    $aliasResp = array_values(array_filter($aliasView['json']['parties'] ?? [], static fn ($p) => ($p['party_type'] ?? '') === 'Respondent'));
    assertUi(($aliasResp[0]['resident_name'] ?? '') === 'Alyas Ka Boying_' . $token, 'Alias-only respondent displays cleanly as Alyas Ka Boying');

    // 4. Submit with single-word respondent name "Jake"
    $singleWord = uiHttpCall($base, $sessions['resident'], '/backend/api/complaints/create.php?format=json', [
        'complaint_title' => 'Single Word Respondent ' . $token,
        'narrative' => 'Jake blocked our driveway in Barangay Tumana.',
        'requested_resolution' => 'Remove obstruction from driveway.',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_purok' => 'Purok 2',
        'incident_street' => '22 Narra St, Tumana',
        'complainant_resident_id' => $compResId,
        'respondent_name' => 'Jake',
        'respondent_first_name' => 'Jake',
        'respondent_last_name' => '',
        'respondent_address' => '22 Narra St, Purok 2, Tumana',
        'respondent_purok' => 'Purok 2',
        'privacy_notice_acknowledged' => 1,
    ], false, true);
    assertUi($singleWord['status'] === 201 && !empty($singleWord['json']['complaint_id']), 'Single-word respondent submission succeeds');
    $jakeId = (int) $singleWord['json']['complaint_id'];
    $cleanup->trackComplaint($jakeId);

    // Track auto-created respondent residents for cleanup
    $autoResIds = $db->query("SELECT resident_id FROM complaint_parties WHERE complaint_id IN ({$aliasId}, {$jakeId}) AND resident_id <> {$compResId}")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($autoResIds as $rid) {
        $createdResidentIds[] = (int) $rid;
    }

    $jakeView = uiHttpCall($base, $sessions['bpso'], '/backend/api/complaints/view.php?id=' . $jakeId, null, false, true);
    $jakeResp = array_values(array_filter($jakeView['json']['parties'] ?? [], static fn ($p) => ($p['party_type'] ?? '') === 'Respondent'));
    assertUi(($jakeResp[0]['resident_name'] ?? '') === 'Jake', 'Single-word respondent displays as "Jake" (not "Jake Jake" or "Jake -")');

    $paParties = (new PaanyayaPreparationService($db))->parties($jakeId);
    $paResp = array_values(array_filter($paParties, static fn ($p) => ($p['party_type'] ?? '') === 'Respondent'));
    assertUi(($paResp[0]['full_name'] ?? '') === 'Jake', 'PaanyayaPreparationService::parties() displays "Jake" cleanly');

    // 5. BPSO sends notice -> pending request blocks endorse on both backend and UI
    $noticeRes = uiHttpCall($base, $sessions['bpso'], '/backend/api/complaints/bpso-review.php', [
        'complaint_id' => $jakeId,
        'action' => 'send_notice',
        'concern_type' => 'Complaint',
        'notice_message' => 'Please provide respondent full surname and landmark.',
    ], true, true);
    assertUi($noticeRes['status'] === 200 && ($noticeRes['json']['bpso_status'] ?? '') === 'Needs Clarification', 'BPSO sends notice to complainant');

    $blockedEndorse = uiHttpCall($base, $sessions['bpso'], '/backend/api/complaints/bpso-review.php', [
        'complaint_id' => $jakeId,
        'action' => 'endorse',
        'concern_type' => 'Complaint',
        'identity_verified' => 1,
        'details_verified' => 1,
        'respondent_in_tumana' => 1,
    ], true, true);
    assertUi(
        $blockedEndorse['status'] === 422 && str_contains(strtolower((string) ($blockedEndorse['json']['message'] ?? '')), 'pending'),
        'Backend blocks Record in Blotter & Forward to LISO while BPSO notice is pending'
    );

    $screeningHtml = uiHttpCall($base, $sessions['bpso'], "/frontend/pages/complaints/complaint-details.php?id={$jakeId}&tab=overview");
    assertUi($screeningHtml['status'] === 200, 'BPSO screening page loads with HTTP 200');
    assertUi(str_contains($screeningHtml['body'], 'id="bpsoPendingRequestLockBanner"'), 'Pending request lock banner is rendered in #bpso-validation');
    assertUi(
        preg_match('/<button[^>]*id="btnBpsoEndorseLiso"[^>]*\bdisabled\b/i', $screeningHtml['body']) === 1,
        'Record in Blotter and Forward to LISO button is disabled while request is pending'
    );
    assertUi(!str_contains($screeningHtml['body'], 'HINILING NA LUNAS (RELIEF SOUGHT)'), 'Relief Sought block removed from blotter screening view');
    assertUi(!str_contains($screeningHtml['body'], 'SALAYSAY NG PANGYAYARI'), 'Redundant Salaysay card removed below #bpso-validation');
    assertUi(!str_contains($screeningHtml['body'], 'cd-workflow-section'), 'Redundant 4-step KP workflow bar removed from BPSO screening view');
    assertUi(!str_contains($screeningHtml['body'], 'cd-meta-strip-card'), 'Redundant 6-column metadata strip removed from BPSO screening view');
    assertUi(!str_contains($screeningHtml['body'], 'Involved Parties (<span id="partiesCount">'), 'Redundant Involved Parties card removed below #bpso-validation');
    assertUi(str_contains($screeningHtml['body'], 'type="checkbox" id="bpsoRespondentTumanaCheck"'), 'Respondent Tumana residency check is a visible checkbox');
    assertUi(!str_contains($screeningHtml['body'], 'bpsoIncidentDateDisplay'), 'Redundant Date & Time readonly input removed from #bpso-validation');

    // 6. Resident replies -> BPSO can now endorse
    $reqId = (int) $db->query("SELECT request_id FROM complaint_information_requests WHERE complaint_id = {$jakeId} ORDER BY request_id DESC LIMIT 1")->fetchColumn();
    (new ComplaintInformationService($db))->reply($jakeId, $actors['resident']['user_id'], $reqId, 'Jake lives near the Tumana Basketball Court.');

    $endorseOk = uiHttpCall($base, $sessions['bpso'], '/backend/api/complaints/bpso-review.php', [
        'complaint_id' => $jakeId,
        'action' => 'endorse',
        'concern_type' => 'Complaint',
        'identity_verified' => 1,
        'details_verified' => 1,
        'respondent_in_tumana' => 1,
        'private_notes' => 'Verified complainant reply and Tumana address.',
    ], true, true);
    assertUi($endorseOk['status'] === 200 && ($endorseOk['json']['bpso_status'] ?? '') === 'Endorsed to LISO', 'BPSO can endorse after complainant fulfills request');

    // 7. BPSO complaint-list removal & dedicated validation queue + action-only details
    $listRedirect = uiHttpCall($base, $sessions['bpso'], '/frontend/pages/complaints/complaint-list.php');
    $listHeaders = implode("\n", $listRedirect['headers']);
    assertUi($listRedirect['status'] === 302 && str_contains($listHeaders, 'bpso-validation-queue.php'), 'BPSO visiting complaint-list.php redirects to bpso-validation-queue.php');

    $dashHtml = uiHttpCall($base, $sessions['bpso'], '/frontend/pages/dashboard/bpso-dashboard.php');
    assertUi($dashHtml['status'] === 200 && !str_contains($dashHtml['body'], 'complaint-list.php'), 'BPSO dashboard and sidebar contain no links to complaint-list.php');
    assertUi(!str_contains($dashHtml['body'], 'bpsoOnlineQueueTitle') && !str_contains($dashHtml['body'], 'bpso-online-queue'), 'BPSO dashboard no longer renders the validation queue table');

    $queueHtml = uiHttpCall($base, $sessions['bpso'], '/frontend/pages/complaints/bpso-validation-queue.php?tab=processed');
    assertUi($queueHtml['status'] === 200, 'Dedicated bpso-validation-queue.php loads with HTTP 200');
    assertUi(str_contains($queueHtml['body'], "bpso-validation-details.php?id={$jakeId}"), 'BPSO Validation Queue links processed item to bpso-validation-details.php');
    assertUi(!str_contains($queueHtml['body'], 'complaint-list.php'), 'BPSO Validation Queue has no links to complaint-list.php');

    foreach ([
        "/frontend/pages/complaints/bpso-validation-details.php?id={$jakeId}",
        "/frontend/pages/complaints/complaint-details.php?id={$jakeId}",
    ] as $detailPath) {
        $detailHtml = uiHttpCall($base, $sessions['bpso'], $detailPath);
        assertUi($detailHtml['status'] === 200, "BPSO view {$detailPath} loads with HTTP 200");
        assertUi(str_contains($detailHtml['body'], 'Action Done by BPSO'), "{$detailPath} shows Action Done by BPSO");
        assertUi(str_contains($detailHtml['body'], 'Recorded in Blotter &amp; Forwarded to LISO'), "{$detailPath} shows endorsed BPSO action status");
        assertUi(!str_contains($detailHtml['body'], 'HINILING NA LUNAS'), "{$detailPath} excludes Relief Sought");
        assertUi(!str_contains($detailHtml['body'], 'OFFICIAL KP FORMS'), "{$detailPath} excludes Official KP Forms");
        assertUi(!str_contains($detailHtml['body'], 'Punong Barangay Mediation'), "{$detailPath} excludes Lupon Mediation/Conciliation tabs");
    }

    echo "\nALL BPSO WORKFLOW & UI REGRESSION TESTS PASSED.\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    $cleanup->cleanup();
    if ($createdUserIds) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $db->exec("DELETE FROM resident_user_profiles WHERE user_id IN ({$in})");
        $db->exec("DELETE FROM users WHERE user_id IN ({$in})");
    }
    if ($createdResidentIds) {
        $in = implode(',', array_map('intval', $createdResidentIds));
        $db->exec("DELETE FROM residents WHERE resident_id IN ({$in})");
    }
    @unlink($logPath);
    if (is_dir($sessionDir)) {
        foreach (glob($sessionDir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($sessionDir);
    }
}
