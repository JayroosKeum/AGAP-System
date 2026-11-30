<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Resident.php';
require_once __DIR__ . '/../services/PaanyayaPreparationService.php';
require_once __DIR__ . '/TestDataCleanup.php';

function assertClerkUi(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("FAILED: {$message}");
    }
    echo "PASS: {$message}\n";
}

function clerkUiHttpCall(string $base, array $session, string $path): array
{
    $options = [
        'header' => [
            'Accept: text/html,application/json',
            'Cookie: PHPSESSID=' . $session['id'],
            'X-CSRF-Token: ' . $session['csrf_token'],
        ],
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 20,
    ];
    $stream = @fopen($base . $path, 'rb', false, stream_context_create(['http' => $options]));
    if ($stream === false) {
        throw new RuntimeException("No HTTP response for {$path}");
    }
    $meta = stream_get_meta_data($stream);
    $body = (string) stream_get_contents($stream);
    fclose($stream);
    $statusLine = $meta['wrapper_data'][0] ?? '';
    $status = (int) (explode(' ', (string) $statusLine)[1] ?? 0);
    return ['status' => $status, 'body' => $body];
}

$db = (new Database())->connect();
$token = 'clkui-' . bin2hex(random_bytes(5));
$root = dirname(__DIR__, 2);
$sessionDir = sys_get_temp_dir() . '/agap-clerkui-sessions-' . $token;
if (!is_dir($sessionDir)) {
    mkdir($sessionDir, 0770, true);
}
$logPath = sys_get_temp_dir() . '/agap-clerkui-http-' . $token . '.log';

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
    $clerkUname = 'clerk_' . $token;
    $insUser->execute(['Test', 'ClerkUi', $clerkUname, "{$clerkUname}@agap.test", password_hash($token, PASSWORD_DEFAULT), (int) $roles['Lupon Clerk']]);
    $clerkUserId = (int) $db->lastInsertId();
    $createdUserIds[] = $clerkUserId;

    $resModel = new Resident();
    $compResId = (int) $resModel->create([
        'first_name' => 'Maria',
        'last_name' => 'Cruz_' . $token,
        'contact_no' => '09175550611',
        'address' => '11 Purok 1, Barangay Tumana, Marikina City',
        'purok' => 'Purok 1',
        'residency_verified' => 1,
    ]);
    $respResId = (int) $resModel->create([
        'first_name' => 'Jake',
        'last_name' => '-',
        'contact_no' => '09175550622',
        'address' => '12 Purok 1, Barangay Tumana, Marikina City',
        'purok' => 'Purok 1',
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
         ) VALUES (?, ?, 'Salaysay test', 'Pay debt', ?, 'Civil', 'Accepted', 'Eligible', 'Endorsed to LISO',
                   ?, ?, CURDATE(), 'Purok 1', 'Barangay Tumana', 'Online', ?, ?, 0)"
    );
    $insParty = $db->prepare('INSERT INTO complaint_parties (complaint_id, resident_id, party_type) VALUES (?, ?, ?)');

    // Create 6 queued complaints across distinct timestamps so newest-to-oldest + pagination (>5 items) are tested
    $createdCids = [];
    for ($i = 1; $i <= 6; $i++) {
        $ts = date('Y-m-d H:i:s', time() + ($i * 60) - 3600);
        $ref = sprintf('INT-CLK-%s-%02d', strtoupper(substr($token, -4)), $i);
        $insComp->execute([$ref, "Paanyaya Queue Item {$i} {$token}", $catId, $clerkUserId, $ts, $clerkUserId, $ts]);
        $cid = (int) $db->lastInsertId();
        $cleanup->trackComplaint($cid);
        $insParty->execute([$cid, $compResId, 'Complainant']);
        $insParty->execute([$cid, $respResId, 'Respondent']);
        $createdCids[$i] = $cid;
    }

    // Verify PaanyayaPreparationService::queue() orders strictly newest to oldest
    $queue = (new PaanyayaPreparationService($db))->queue();
    $queueIds = array_map(static fn (array $r): int => (int) $r['complaint_id'], $queue);
    $pos6 = array_search($createdCids[6], $queueIds, true);
    $pos1 = array_search($createdCids[1], $queueIds, true);
    assertClerkUi($pos6 !== false && $pos1 !== false && $pos6 < $pos1, 'PaanyayaPreparationService::queue() orders newest complaint before older complaints');

    // Start ephemeral PHP built-in server
    $port = random_int(23000, 28999);
    $cmd = sprintf(
        'php -d session.save_path=%s -S 127.0.0.1:%d -t %s',
        escapeshellarg($sessionDir),
        $port,
        escapeshellarg($root)
    );
    $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']], $pipes);
    assertClerkUi(is_resource($process), 'Started ephemeral PHP test HTTP server');
    $base = "http://127.0.0.1:{$port}";
    $ready = false;
    for ($i = 0; $i < 20; $i++) {
        usleep(150000);
        if (@file_get_contents($base . '/frontend/pages/auth/login.php') !== false) {
            $ready = true;
            break;
        }
    }
    assertClerkUi($ready, 'Ephemeral HTTP server ready');

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $sid = 'clk' . bin2hex(random_bytes(8));
    $csrfToken = bin2hex(random_bytes(16));
    $_SESSION = [
        'user_id' => $clerkUserId,
        'role_id' => (int) $roles['Lupon Clerk'],
        'role_name' => 'Lupon Clerk',
        'username' => $clerkUname,
        'first_name' => 'Test',
        'last_name' => 'ClerkUi',
        'csrf_token' => $csrfToken,
    ];
    file_put_contents($sessionDir . '/sess_' . $sid, session_encode());
    $_SESSION = [];
    session_write_close();
    $clerkSession = ['id' => $sid, 'csrf_token' => $csrfToken];

    // 1. Clerk Dashboard page checks
    $dash1 = clerkUiHttpCall($base, $clerkSession, '/frontend/pages/dashboard/clerk-dashboard.php');
    assertClerkUi($dash1['status'] === 200, 'clerk-dashboard.php loads with HTTP 200');
    assertClerkUi(
        str_contains($dash1['body'], 'id="btnClerkNewIntake"')
        && str_contains($dash1['body'], 'id="btnClerkPrintRepo"')
        && !str_contains($dash1['body'], 'Verify Residents')
        && !str_contains($dash1['body'], '>Paanyaya Queue<'),
        'Top action bar retains + Walk-in Intake and LTIA & Transmittals and removes Verify Residents and Paanyaya Queue buttons'
    );
    $overviewPos = strpos($dash1['body'], 'class="dashboard-overview"');
    $queueCardPos = strpos($dash1['body'], 'id="clerkPaanyayaPreparation"');
    assertClerkUi($overviewPos !== false && $queueCardPos !== false && $overviewPos < $queueCardPos, 'Paanyaya next actions card sits inside .dashboard-overview for balanced workspace width and margins');
    assertClerkUi(str_contains($dash1['body'], 'id="paanyayaQueuePagination"') && str_contains($dash1['body'], 'Showing 1–5 of'), 'Pagination footer renders with 5 items per page on Page 1');

    // Verify newest item appears before item #1 on page 1 DOM
    $domPos6 = strpos($dash1['body'], "complaint-details.php?id={$createdCids[6]}#");
    $domPos1 = strpos($dash1['body'], "complaint-details.php?id={$createdCids[1]}#");
    assertClerkUi($domPos6 !== false && $domPos1 !== false && $domPos6 < $domPos1, 'Rendered Paanyaya queue list puts newest item first at the top');

    // Verify ?pq_page=2 renders Showing 6–
    $dash2 = clerkUiHttpCall($base, $clerkSession, '/frontend/pages/dashboard/clerk-dashboard.php?pq_page=2');
    assertClerkUi($dash2['status'] === 200 && str_contains($dash2['body'], 'Showing 6–'), 'clerk-dashboard.php?pq_page=2 renders Page 2 pagination state cleanly');

    // 2. Complaint details header bar in Paanyaya stage
    $detail = clerkUiHttpCall($base, $clerkSession, "/frontend/pages/complaints/complaint-details.php?id={$createdCids[6]}");
    assertClerkUi($detail['status'] === 200, 'complaint-details.php loads with HTTP 200 during Paanyaya stage');
    assertClerkUi(
        !str_contains($detail['body'], '<span>+ Paanyaya</span>')
        && !str_contains($detail['body'], '<span>Queue / Routing</span>')
        && !str_contains($detail['body'], 'id="openRoutingOverrideBtn"')
        && !str_contains($detail['body'], 'id="routingOverrideModal"'),
        'complaint-details.php header removes + Paanyaya and Queue / Routing controls cleanly'
    );
    assertClerkUi(str_contains($detail['body'], 'id="paanyaya-preparation"') && str_contains($detail['body'], 'tab-paanyaya'), 'complaint-details.php preserves Paanyaya stage tab and workspace below header');

    echo "\nALL CLERK DASHBOARD & COMPLAINT HEADER UI TESTS PASSED.\n";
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
