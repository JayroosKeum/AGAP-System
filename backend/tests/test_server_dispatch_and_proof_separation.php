<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Resident.php';
require_once __DIR__ . '/../services/PaanyayaPreparationService.php';
require_once __DIR__ . '/../services/PaanyayaServiceDelivery.php';
require_once __DIR__ . '/TestDataCleanup.php';

function assertSrv(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("FAILED: {$message}");
    }
    echo "PASS: {$message}\n";
}

function srvHttpCall(string $base, array $session, string $path, ?array $postData = null): array
{
    $headers = [
        'Accept: text/html,application/json',
        'Cookie: PHPSESSID=' . $session['id'],
        'X-CSRF-Token: ' . $session['csrf_token'],
    ];
    $options = [
        'header' => $headers,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 20,
    ];
    if ($postData !== null) {
        $options['method'] = 'POST';
        $options['header'][] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($postData);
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
$token = 'srvui-' . bin2hex(random_bytes(5));
$root = dirname(__DIR__, 2);
$sessionDir = sys_get_temp_dir() . '/agap-srvui-sessions-' . $token;
if (!is_dir($sessionDir)) {
    mkdir($sessionDir, 0770, true);
}
$logPath = sys_get_temp_dir() . '/agap-srvui-http-' . $token . '.log';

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
    $srvUname = 'server_' . $token;
    $clkUname = 'clerk_' . $token;
    $insUser->execute(['Test', 'ServerUi', $srvUname, "{$srvUname}@agap.test", password_hash($token, PASSWORD_DEFAULT), (int) $roles['Summons Server']]);
    $serverId = (int) $db->lastInsertId();
    $createdUserIds[] = $serverId;

    $insUser->execute(['Test', 'ClerkSrvUi', $clkUname, "{$clkUname}@agap.test", password_hash($token, PASSWORD_DEFAULT), (int) $roles['Lupon Clerk']]);
    $clerkId = (int) $db->lastInsertId();
    $createdUserIds[] = $clerkId;

    $resModel = new Resident();
    $compResId = (int) $resModel->create([
        'first_name' => 'Ana',
        'last_name' => 'Gomez_' . $token,
        'contact_no' => '09175550711',
        'address' => '11 Santan St, Barangay Tumana, Marikina City',
        'purok' => 'Purok 3',
        'residency_verified' => 1,
    ]);
    $respResId = (int) $resModel->create([
        'first_name' => 'Jake',
        'last_name' => '-',
        'contact_no' => '09175550722',
        'address' => '22 Ilang-Ilang St, Barangay Tumana, Marikina City',
        'purok' => 'Purok 3',
        'residency_verified' => 1,
    ]);
    $createdResidentIds[] = $compResId;
    $createdResidentIds[] = $respResId;

    $catId = (int) ($db->query("SELECT category_id FROM complaint_categories WHERE category_name NOT LIKE 'Others%' LIMIT 1")->fetchColumn() ?: 1);
    $insComp = $db->prepare(
        "INSERT INTO complaints (
            intake_reference, complaint_title, narrative, requested_resolution,
            category_id, case_type, status, screening_decision, bpso_status,
            liso_reviewed_by, liso_reviewed_at, incident_date, incident_purok, incident_location,
            intake_source, encoded_by, created_at, is_draft
         ) VALUES (?, ?, 'Test narrative', 'Test relief', ?, 'Civil', 'Pre-Docketed (Paanyaya)', 'Eligible', 'Endorsed to LISO',
                   ?, NOW(), CURDATE(), 'Purok 3', 'Barangay Tumana', 'Walk-in', ?, NOW(), 0)"
    );
    $insParty = $db->prepare('INSERT INTO complaint_parties (complaint_id, resident_id, party_type) VALUES (?, ?, ?)');
    $pdfStub = "%PDF-1.4\n%test";
    $docVer = hash('sha256', $pdfStub);
    $insPrep = $db->prepare(
        "INSERT INTO paanyaya_preparations (complaint_id, invitation_number, appointment_at, venue, verified_parties, document_pdf, document_version, prepared_by, prepared_at, ready_by, ready_at)
         VALUES (?, ?, ?, 'Tanggapan ng Barangay Tumana', ?, ?, ?, ?, NOW(), ?, NOW())"
    );
    $insAttempt = $db->prepare(
        "INSERT INTO paanyaya_service_attempts (complaint_id, appointment_at, document_version, assigned_to, released_by, released_at, invitation_number, outcome, notes, recorded_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );

    // Complaint A (older Paanyaya 1 pending delivery released 2 hours ago)
    $insComp->execute(['INT-PA-OLD-' . strtoupper(substr($token, -4)), 'Older Paanyaya Dispute ' . $token, $catId, $clerkId, $clerkId]);
    $olderCompId = (int) $db->lastInsertId();
    $cleanup->trackComplaint($olderCompId);
    $insParty->execute([$olderCompId, $compResId, 'Complainant']);
    $insParty->execute([$olderCompId, $respResId, 'Respondent']);
    $olderPartiesJson = json_encode((new PaanyayaPreparationService($db))->parties($olderCompId), JSON_THROW_ON_ERROR);
    $olderAppt = date('Y-m-d H:i:s', time() + 86400);
    $insPrep->execute([$olderCompId, 1, $olderAppt, $olderPartiesJson, $pdfStub, $docVer, $clerkId, $clerkId]);
    $insAttempt->execute([$olderCompId, $olderAppt, $docVer, $serverId, $clerkId, date('Y-m-d H:i:s', time() - 7200), 1, null, null, null]);
    $olderAttemptId = (int) $db->lastInsertId();

    // Complaint B (grouped multi-attempt: Paanyaya 1 completed + minutes requested Paanyaya 2, Paanyaya 2 pending newest released 5 mins ago)
    $insComp->execute(['INT-PA-GRP-' . strtoupper(substr($token, -4)), 'Multi-Attempt Paanyaya ' . $token, $catId, $clerkId, $clerkId]);
    $groupedCompId = (int) $db->lastInsertId();
    $cleanup->trackComplaint($groupedCompId);
    $insParty->execute([$groupedCompId, $compResId, 'Complainant']);
    $insParty->execute([$groupedCompId, $respResId, 'Respondent']);
    $groupedPartiesJson = json_encode((new PaanyayaPreparationService($db))->parties($groupedCompId), JSON_THROW_ON_ERROR);
    $appt1 = date('Y-m-d H:i:s', time() + 172800);
    $appt2 = date('Y-m-d H:i:s', time() + 259200);
    $insPrep->execute([$groupedCompId, 1, $appt1, $groupedPartiesJson, $pdfStub, $docVer, $clerkId, $clerkId]);
    $insPrep->execute([$groupedCompId, 2, $appt2, $groupedPartiesJson, $pdfStub, $docVer, $clerkId, $clerkId]);
    $insAttempt->execute([$groupedCompId, $appt1, $docVer, $serverId, $clerkId, date('Y-m-d H:i:s', time() - 3600), 1, 'Delivered', 'Delivered 1st notice ' . $token, date('Y-m-d H:i:s', time() - 3000)]);
    $db->prepare("INSERT INTO paanyaya_minutes (complaint_id, stage_type, dialogue_date, discussion_summary, outcome, complainant_choice, recorded_by) VALUES (?, 'Paanyaya 1', NOW(), 'Requested 2nd invitation', 'No_Agreement', 'Request_Paanyaya_2', ?)")
        ->execute([$groupedCompId, $clerkId]);
    $insAttempt->execute([$groupedCompId, $appt2, $docVer, $serverId, $clerkId, date('Y-m-d H:i:s', time() - 300), 2, null, null, null]);
    $newerAttemptId = (int) $db->lastInsertId();

    // Also create a Formal Summons pending delivery between the two timestamps (1 hour ago)
    $insComp->execute(['INT-FM-MID-' . strtoupper(substr($token, -4)), 'Middle Formal Summons Case ' . $token, $catId, $clerkId, $clerkId]);
    $formalCompId = (int) $db->lastInsertId();
    $cleanup->trackComplaint($formalCompId);
    $insParty->execute([$formalCompId, $compResId, 'Complainant']);
    $insParty->execute([$formalCompId, $respResId, 'Respondent']);
    $caseNum = '99-' . random_int(10, 99) . '-2026-' . strtoupper(substr($token, -4));
    $db->prepare("INSERT INTO cases (complaint_id, case_number, case_type, docket_date, case_status) VALUES (?, ?, 'Civil', CURDATE(), 'Mediation')")
        ->execute([$formalCompId, $caseNum]);
    $formalCaseId = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO hearings (case_id, hearing_type, hearing_date, venue, status) VALUES (?, 'Mediation', ?, 'Lupon Hall', 'Scheduled')")
        ->execute([$formalCaseId, date('Y-m-d H:i:s', time() + 86400)]);
    $formalHearingId = (int) $db->lastInsertId();
    $db->prepare("INSERT INTO summon_deliveries (case_id, hearing_id, resident_id, party_type, delivery_status, form_type, attempt_number, created_at) VALUES (?, ?, ?, 'Respondent', 'Pending', 'KP Form 9', 1, ?)")
        ->execute([$formalCaseId, $formalHearingId, $respResId, date('Y-m-d H:i:s', time() - 3600)]);
    $formalDeliveryId = (int) $db->lastInsertId();

    // Start ephemeral PHP built-in server
    $port = random_int(23000, 28999);
    $cmd = sprintf(
        'php -d session.save_path=%s -S 127.0.0.1:%d -t %s',
        escapeshellarg($sessionDir),
        $port,
        escapeshellarg($root)
    );
    $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']], $pipes);
    assertSrv(is_resource($process), 'Started ephemeral PHP test HTTP server');
    $base = "http://127.0.0.1:{$port}";
    $ready = false;
    for ($i = 0; $i < 20; $i++) {
        usleep(150000);
        if (@file_get_contents($base . '/frontend/pages/auth/login.php') !== false) {
            $ready = true;
            break;
        }
    }
    assertSrv($ready, 'Ephemeral HTTP server ready');

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $sid = 'srv' . bin2hex(random_bytes(8));
    $csrfToken = bin2hex(random_bytes(16));
    $_SESSION = [
        'user_id' => $serverId,
        'role_id' => (int) $roles['Summons Server'],
        'role_name' => 'Summons Server',
        'username' => $srvUname,
        'first_name' => 'Test',
        'last_name' => 'ServerUi',
        'csrf_token' => $csrfToken,
    ];
    file_put_contents($sessionDir . '/sess_' . $sid, session_encode());
    $_SESSION = [];
    session_write_close();
    $serverSession = ['id' => $sid, 'csrf_token' => $csrfToken];

    // 1. Server Dashboard API checks: includes all undelivered Paanyaya + Formal Summons sorted strictly newest to oldest
    $dashPage = srvHttpCall($base, $serverSession, '/frontend/pages/dashboard/server-dashboard.php');
    assertSrv($dashPage['status'] === 200, 'server-dashboard.php loads with HTTP 200');

    $dispatchRes = srvHttpCall($base, $serverSession, '/backend/api/dashboard/server-dispatch.php?status=pending');
    assertSrv($dispatchRes['status'] === 200 && !empty($dispatchRes['json']['success']), 'server-dispatch.php?status=pending returns HTTP 200 JSON (got ' . $dispatchRes['status'] . ': ' . $dispatchRes['body'] . ')');
    $tasks = $dispatchRes['json']['data']['tasks'] ?? [];
    $posNewPaanyaya = null;
    $posMidFormal = null;
    $posOldPaanyaya = null;
    foreach ($tasks as $idx => $t) {
        if ((int) ($t['paanyaya_attempt_id'] ?? 0) === $newerAttemptId) $posNewPaanyaya = $idx;
        if ((int) ($t['delivery_id'] ?? 0) === $formalDeliveryId) $posMidFormal = $idx;
        if ((int) ($t['paanyaya_attempt_id'] ?? 0) === $olderAttemptId) $posOldPaanyaya = $idx;
    }
    assertSrv(
        $posNewPaanyaya !== null && $posMidFormal !== null && $posOldPaanyaya !== null
        && $posNewPaanyaya < $posMidFormal && $posMidFormal < $posOldPaanyaya,
        'Pending deliveries mix Formal Summons and undelivered Paanyaya strictly sorted latest-to-oldest (5m -> 1h -> 2h ago)'
    );

    // 2. Proof of Service page separation & grouped Paanyaya + attempts section
    $proofPage = srvHttpCall($base, $serverSession, '/frontend/pages/gps/proof-service.php');
    assertSrv($proofPage['status'] === 200, 'proof-service.php loads with HTTP 200 for Summons Server');
    assertSrv(
        str_contains($proofPage['body'], 'Informal Paanyaya Invitations')
        && str_contains($proofPage['body'], 'Pre-Mediation (Informal)')
        && str_contains($proofPage['body'], 'Formal Summons &amp; Notices')
        && !str_contains($proofPage['body'], '<option value="paanyaya">Paanyaya Notice</option>'),
        'proof-service.php clearly separates Informal Paanyaya Invitations from Formal Summons & Notices'
    );
    assertSrv(
        substr_count($proofPage['body'], "data-cid=\"{$groupedCompId}\"") === 1
        && str_contains($proofPage['body'], '2nd Paanyaya &middot; Attempt 1')
        && str_contains($proofPage['body'], '1st Paanyaya &middot; Attempt 1')
        && str_contains($proofPage['body'], 'Open Invitation PDF')
        && str_contains($proofPage['body'], "value=\"{$newerAttemptId}\""),
        'Grouped Paanyaya section lists complaint once without duplicating rows while exposing all individual attempts, PDF links, and recording form'
    );

    // 3. Record delivery via Paanyaya service endpoint and verify duplicate submission is rejected
    $recordOk = srvHttpCall($base, $serverSession, '/backend/api/paanyaya/service.php', [
        'csrf_token' => $csrfToken,
        'action' => 'record',
        'attempt_id' => $newerAttemptId,
        'outcome' => 'Delivered',
        'notes' => 'Handed personally to Jake ' . $token,
    ]);
    assertSrv($recordOk['status'] === 303, 'Recording Paanyaya 2 delivery succeeds (HTTP 303)');

    // Duplicate record on same attempt_id must not create duplicate or succeed
    $verifyRow = $db->prepare('SELECT outcome, notes FROM paanyaya_service_attempts WHERE attempt_id = ?');
    $verifyRow->execute([$newerAttemptId]);
    $savedAttempt = $verifyRow->fetch(PDO::FETCH_ASSOC);
    assertSrv(($savedAttempt['outcome'] ?? '') === 'Delivered', 'Paanyaya 2 attempt persisted Delivered outcome');

    $dispatchAfter = srvHttpCall($base, $serverSession, '/backend/api/dashboard/server-dispatch.php?status=pending');
    $pendingAttemptIdsAfter = array_column($dispatchAfter['json']['data']['tasks'] ?? [], 'paanyaya_attempt_id');
    assertSrv(!in_array($newerAttemptId, array_map('intval', $pendingAttemptIdsAfter), true), 'Delivered Paanyaya attempt exits pending dashboard queue');

    // Attempt duplicate record on already-delivered attempt
    $dupAttempt = srvHttpCall($base, $serverSession, '/backend/api/dashboard/server-dispatch.php', [
        'paanyaya_attempt_id' => $newerAttemptId,
        'return_outcome' => 'served_personal',
        'remarks' => 'Duplicate click',
    ]);
    assertSrv($dupAttempt['status'] === 422 && empty($dupAttempt['json']['success']), 'Duplicate Paanyaya delivery recording is blocked (HTTP 422)');

    echo "\nALL SERVER DISPATCH & PROOF OF SERVICE SEPARATION TESTS PASSED.\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        @proc_close($process);
    }
    $cleanup->cleanup();
    if ($createdResidentIds) {
        $ph = implode(',', array_fill(0, count($createdResidentIds), '?'));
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
    @unlink($logPath);
}
