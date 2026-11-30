<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Resident.php';
require_once __DIR__ . '/TestDataCleanup.php';

function assertLisoTest(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("FAILED: {$message}");
    }
    echo "PASS: {$message}\n";
}

function lisoHttpCall(string $base, ?array $session, string $path, ?array $postData = null, bool $jsonBody = false): array
{
    $headers = ['Accept: text/html,application/json'];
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

function headerLocation(array $headers): string
{
    foreach ($headers as $h) {
        if (stripos((string) $h, 'Location:') === 0) {
            return trim(substr((string) $h, 9));
        }
    }
    return '';
}

$db = (new Database())->connect();
$token = 'liso-' . bin2hex(random_bytes(5));
$root = dirname(__DIR__, 2);
$sessionDir = sys_get_temp_dir() . '/agap-liso-sessions-' . $token;
if (!is_dir($sessionDir)) {
    mkdir($sessionDir, 0770, true);
}
$logPath = sys_get_temp_dir() . '/agap-liso-http-' . $token . '.log';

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
    $luponUname = 'lupon_' . $token;
    $bpsoUname = 'bpso_' . $token;
    $insUser->execute(['Test', 'LuponOfficer', $luponUname, "{$luponUname}@agap.test", password_hash($token, PASSWORD_DEFAULT), (int) $roles['Lupon Member']]);
    $luponUserId = (int) $db->lastInsertId();
    $createdUserIds[] = $luponUserId;

    $insUser->execute(['Test', 'BpsoOfficer', $bpsoUname, "{$bpsoUname}@agap.test", password_hash($token, PASSWORD_DEFAULT), (int) $roles['BPSO']]);
    $bpsoUserId = (int) $db->lastInsertId();
    $createdUserIds[] = $bpsoUserId;

    $resModel = new Resident();
    $compResId = (int) $resModel->create([
        'first_name' => 'Elena',
        'last_name' => 'Ramos_' . $token,
        'contact_no' => '09175550411',
        'address' => '14 Purok 2, Barangay Tumana, Marikina City',
        'purok' => 'Purok 2',
        'residency_verified' => 1,
    ]);
    $respResId = (int) $resModel->create([
        'first_name' => 'Jake',
        'last_name' => '-',
        'contact_no' => '09175550422',
        'address' => '28 Purok 2, Barangay Tumana, Marikina City',
        'purok' => 'Purok 2',
        'residency_verified' => 1,
    ]);
    $createdResidentIds[] = $compResId;
    $createdResidentIds[] = $respResId;

    $catRow = $db->query("SELECT category_id, category_name FROM complaint_categories WHERE category_name NOT LIKE 'Others%' AND category_name NOT LIKE 'Iba pa%' ORDER BY category_id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $catId = (int) ($catRow['category_id'] ?? 1);
    $catName = (string) ($catRow['category_name'] ?? 'Collection of Debts');

    $insComp = $db->prepare(
        "INSERT INTO complaints (
            intake_reference, complaint_title, narrative, requested_resolution,
            category_id, case_type, status, screening_decision,
            bpso_status, bpso_blotter_no, bpso_private_notes, bpso_reviewed_by, bpso_reviewed_at,
            liso_assigned_to, liso_assigned_at, incident_date, incident_purok, incident_location,
            intake_source, encoded_by, created_at, is_draft
         ) VALUES (?, ?, ?, ?, ?, 'Civil', 'Under Review', 'Pending',
                   'Endorsed to LISO', ?, ?, ?, ?,
                   ?, ?, CURDATE(), 'Purok 2', 'Barangay Tumana',
                   'Walk-in', ?, ?, 0)"
    );

    $olderRef = 'INT-OLD-' . strtoupper(substr($token, -5));
    $newerRef = 'INT-NEW-' . strtoupper(substr($token, -5));

    $insComp->execute([
        $olderRef,
        'Older Utang Intake ' . $token,
        'Matagal na hindi nagbabayad ng utang na halagang sampung libong piso sa tindahan.',
        'Bayaran ang utang.',
        $catId,
        'BLT-OLD-' . strtoupper(substr($token, -4)),
        'BPSO validated walk-in blotter notes for older intake.',
        $bpsoUserId,
        date('Y-m-d H:i:s', time() - 7200),
        $luponUserId,
        date('Y-m-d H:i:s', time() - 7200),
        $bpsoUserId,
        date('Y-m-d H:i:s', time() - 7200),
    ]);
    $olderId = (int) $db->lastInsertId();
    $cleanup->trackComplaint($olderId);

    $insComp->execute([
        $newerRef,
        'Newer Utang Intake ' . $token,
        'Hindi nagbayad ng hiniram na pera at nangako sa harap ng barangay ngunit tumanggi pa rin.',
        'Mabayaran sa Paanyaya.',
        $catId,
        'BLT-NEW-' . strtoupper(substr($token, -4)),
        'BPSO confirmed Tumana address and personal appearance notes for newer intake.',
        $bpsoUserId,
        date('Y-m-d H:i:s', time() - 600),
        $luponUserId,
        date('Y-m-d H:i:s', time() - 600),
        $bpsoUserId,
        date('Y-m-d H:i:s', time() - 600),
    ]);
    $newerId = (int) $db->lastInsertId();
    $cleanup->trackComplaint($newerId);

    $insParty = $db->prepare('INSERT INTO complaint_parties (complaint_id, resident_id, party_type) VALUES (?, ?, ?)');
    foreach ([$olderId, $newerId] as $cid) {
        $insParty->execute([$cid, $compResId, 'Complainant']);
        $insParty->execute([$cid, $respResId, 'Respondent']);
    }

    // Start ephemeral PHP built-in server
    $port = random_int(23000, 28999);
    $cmd = sprintf(
        'php -d session.save_path=%s -S 127.0.0.1:%d -t %s',
        escapeshellarg($sessionDir),
        $port,
        escapeshellarg($root)
    );
    $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']], $pipes);
    assertLisoTest(is_resource($process), 'Started ephemeral PHP test HTTP server');
    $base = "http://127.0.0.1:{$port}";
    $ready = false;
    for ($i = 0; $i < 20; $i++) {
        usleep(150000);
        if (@file_get_contents($base . '/frontend/pages/auth/login.php') !== false) {
            $ready = true;
            break;
        }
    }
    assertLisoTest($ready, 'Ephemeral HTTP server ready');

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $sid = 'liso' . bin2hex(random_bytes(8));
    $csrfToken = bin2hex(random_bytes(16));
    $_SESSION = [
        'user_id' => $luponUserId,
        'role_id' => (int) $roles['Lupon Member'],
        'role_name' => 'Lupon Member',
        'username' => $luponUname,
        'first_name' => 'Test',
        'last_name' => 'LuponOfficer',
        'csrf_token' => $csrfToken,
    ];
    file_put_contents($sessionDir . '/sess_' . $sid, session_encode());
    $_SESSION = [];
    session_write_close();
    $luponSession = ['id' => $sid, 'csrf_token' => $csrfToken];

    // 1. Dashboard + sidebar navigation checks
    $dashPage = lisoHttpCall($base, $luponSession, '/frontend/pages/dashboard/lupon-dashboard.php');
    assertLisoTest($dashPage['status'] === 200, 'lupon-dashboard.php loads with HTTP 200 for Lupon Member');
    assertLisoTest(!str_contains($dashPage['body'], 'Minutes &amp; KP Forms') && !str_contains($dashPage['body'], 'Minutes & KP Forms'), 'Sidebar removed Minutes & KP Forms for Lupon Member');
    assertLisoTest(!str_contains($dashPage['body'], 'Pending Screenings') && !str_contains($dashPage['body'], 'lupon-dashboard.php#jurisdictionQueue'), 'Sidebar removed redundant Pending Screenings item (handled on dashboard)');
    assertLisoTest(str_contains($dashPage['body'], 'liso-completed-screenings.php') && str_contains($dashPage['body'], 'Completed Screenings'), 'Sidebar keeps Completed Screenings link');

    $jsSrc = (string) file_get_contents($root . '/frontend/assets/js/lupon-dashboard.js');
    assertLisoTest(str_contains($jsSrc, '../complaints/liso-screening.php?id=') && !str_contains($jsSrc, '../complaints/complaint-details.php?id=${encodeURIComponent(item.complaint_id)}'), 'lupon-dashboard.js opens pending intakes in liso-screening.php instead of complaint-details.php');

    // 2. Minutes & KP Forms route guards for Lupon Member
    $guardedRoutes = [
        '/frontend/pages/documents/document-center.php',
        '/frontend/pages/documents/kp-form-9.php?case_id=1',
        '/frontend/pages/documents/cfa.php',
        '/frontend/pages/documents/settlements.php',
        '/frontend/pages/complaints/record-dialogue-minutes.php?id=' . $newerId,
        '/frontend/pages/complaints/print-blank-minutes.php',
    ];
    foreach ($guardedRoutes as $route) {
        $resp = lisoHttpCall($base, $luponSession, $route);
        $loc = headerLocation($resp['headers']);
        assertLisoTest(in_array($resp['status'], [302, 303], true) && str_contains($loc, 'lupon-dashboard.php'), "Route {$route} guards against Lupon Member access (HTTP {$resp['status']} -> {$loc})");
    }

    // 3. Pending Screenings API strictly latest to oldest
    $apiDash = lisoHttpCall($base, $luponSession, '/backend/api/dashboard/lupon-member.php');
    assertLisoTest($apiDash['status'] === 200 && !empty($apiDash['json']['success']), 'Lupon dashboard API returns HTTP 200 JSON');
    $pending = $apiDash['json']['data']['pending_screenings'] ?? [];
    $pendingIds = array_map(static fn (array $r): int => (int) $r['complaint_id'], $pending);
    $newPos = array_search($newerId, $pendingIds, true);
    $oldPos = array_search($olderId, $pendingIds, true);
    assertLisoTest($newPos !== false && $oldPos !== false && $newPos < $oldPos, 'Pending screenings are ordered strictly latest to oldest starting at top');

    // 3b. Notification link routing for Lupon Member (legacy stored & newly created)
    $insNotif = $db->prepare("INSERT INTO notifications (user_id, title, message, severity, action_url) VALUES (?, ?, ?, 'info', ?)");
    $insNotif->execute([
        $luponUserId,
        'BPSO Endorsed Complaint to LISO',
        "Legacy stored notice {$token}",
        "../complaints/complaint-details.php?id={$newerId}#intake-screening",
    ]);
    $notifBefore = lisoHttpCall($base, $luponSession, '/backend/api/notifications/list.php');
    assertLisoTest($notifBefore['status'] === 200 && !empty($notifBefore['json']['success']), 'Notifications list API returns HTTP 200 for Lupon Member');
    $urlsBefore = array_column($notifBefore['json']['data'] ?? [], 'action_url');
    assertLisoTest(in_array("../complaints/liso-screening.php?id={$newerId}", $urlsBefore, true) && !in_array("../complaints/complaint-details.php?id={$newerId}#intake-screening", $urlsBefore, true), 'Unscreened Lupon screening notification resolves directly to liso-screening.php (never complaint-details.php#intake-screening)');

    $legacyRedirectPre = lisoHttpCall($base, $luponSession, "/frontend/pages/complaints/complaint-details.php?id={$newerId}");
    assertLisoTest(
        $legacyRedirectPre['status'] === 200
        && str_contains($legacyRedirectPre['body'], '#intake-screening')
        && str_contains($legacyRedirectPre['body'], "liso-screening.php?id={$newerId}"),
        'Residual #intake-screening hook on complaint-details.php routes unscreened Lupon Member to liso-screening.php'
    );

    // 4. Task-focused LISO Screening view
    $screenPage = lisoHttpCall($base, $luponSession, "/frontend/pages/complaints/liso-screening.php?id={$newerId}");
    assertLisoTest($screenPage['status'] === 200, 'liso-screening.php loads with HTTP 200 for unscreened intake');
    assertLisoTest(str_contains($screenPage['body'], 'BPSO confirmed Tumana address and personal appearance notes'), 'liso-screening.php displays BPSO notes');
    assertLisoTest(str_contains($screenPage['body'], 'lisoScreenJurisdiction') && str_contains($screenPage['body'], 'lisoScreenCategoryId') && str_contains($screenPage['body'], 'lisoScreenCaseType'), 'liso-screening.php renders Jurisdiction, KP Category, and Civil/Criminal controls');
    assertLisoTest(str_contains($screenPage['body'], 'btnLisoAutoClassify') && str_contains($screenPage['body'], 'Approve &amp; Send to Paanyaya Queue') && str_contains($screenPage['body'], 'btnLisoReferAgency'), 'liso-screening.php renders AI helper, Approve to Paanyaya CTA, and External Agency Endorsement');
    assertLisoTest(!str_contains($screenPage['body'], 'Hiniling na Lunas') && !str_contains($screenPage['body'], 'Formal Mediation'), 'liso-screening.php excludes Relief Sought and unrelated case lifecycle tabs');
    assertLisoTest(str_contains($screenPage['body'], 'Elena Ramos_' . $token . ' vs. Jake'), 'liso-screening.php renders clean single-word name "Jake" without placeholder dash');

    // Verify AI advisory classify endpoint returns 200
    $aiResp = lisoHttpCall($base, $luponSession, '/backend/api/ai/classify-complaint.php', [
        'complaint_id' => $newerId,
        'narrative' => 'Hindi nagbayad ng hiniram na pera at nangako sa barangay.',
        'requested_resolution' => '',
        'processing_mode' => 'local_only',
        'csrf_token' => $csrfToken,
    ], true);
    assertLisoTest($aiResp['status'] === 200 && !empty($aiResp['json']['success']), 'AI advisory classify-complaint.php returns HTTP 200 for LISO screening');

    // 5. Screen $newerId -> Accepted (Paanyaya Queue), then $olderId -> Referred (PNP)
    $acceptResp = lisoHttpCall($base, $luponSession, '/backend/api/complaints/review.php', [
        'complaint_id' => $newerId,
        'status' => 'Accepted',
        'review_notes' => 'Verified within KP jurisdiction ' . $token,
        'category_id' => $catId,
        'case_type' => 'Civil',
        'complaint_title' => 'Ramos vs. Jake (' . $token . ')',
        'compact_view' => '1',
        'jurisdiction_confirmed' => '1',
    ]);
    assertLisoTest($acceptResp['status'] === 200 && !empty($acceptResp['json']['success']), 'LISO approves eligible intake to Paanyaya Queue (HTTP 200)');

    sleep(1); // Ensure distinct review timestamps for strict latest-to-oldest Completed ordering
    $referResp = lisoHttpCall($base, $luponSession, '/backend/api/complaints/review.php', [
        'complaint_id' => $olderId,
        'status' => 'Referred',
        'endorsement_agency' => 'PNP',
        'counseling_notes' => 'Outside KP jurisdiction advisory counseling ' . $token,
        'review_notes' => 'Referred to PNP ' . $token,
        'category_id' => $catId,
        'case_type' => 'Criminal',
        'complaint_title' => 'Older Intake Referred (' . $token . ')',
        'compact_view' => '1',
        'jurisdiction_confirmed' => '0',
    ]);
    assertLisoTest($referResp['status'] === 200 && !empty($referResp['json']['success']), 'LISO endorses out-of-jurisdiction intake to external agency (HTTP 200)');

    // Opening liso-screening.php on an already-screened intake must cleanly redirect to liso-screening-summary.php
    $redirectScreened = lisoHttpCall($base, $luponSession, "/frontend/pages/complaints/liso-screening.php?id={$newerId}");
    $redLoc = headerLocation($redirectScreened['headers']);
    assertLisoTest($redirectScreened['status'] === 302 && str_contains($redLoc, "liso-screening-summary.php?id={$newerId}"), 'Opening liso-screening.php for already-screened intake redirects cleanly to liso-screening-summary.php');

    // 6. Completed Screenings page
    $completedPage = lisoHttpCall($base, $luponSession, '/frontend/pages/complaints/liso-completed-screenings.php');
    assertLisoTest($completedPage['status'] === 200, 'liso-completed-screenings.php loads with HTTP 200');
    $posOlderComp = strpos($completedPage['body'], "liso-screening-summary.php?id={$olderId}");
    $posNewerComp = strpos($completedPage['body'], "liso-screening-summary.php?id={$newerId}");
    assertLisoTest($posOlderComp !== false && $posNewerComp !== false && $posOlderComp < $posNewerComp, 'Completed Screenings orders latest screened intake ($olderId reviewed second) above earlier screened intake ($newerId)');
    assertLisoTest(!str_contains($completedPage['body'], "complaint-details.php?id={$newerId}") && !str_contains($completedPage['body'], "complaint-details.php?id={$olderId}"), 'Completed Screenings View buttons link to liso-screening-summary.php, never complaint-details.php');

    // 7. Read-only LISO Screening Summary views
    $sumNew = lisoHttpCall($base, $luponSession, "/frontend/pages/complaints/liso-screening-summary.php?id={$newerId}");
    assertLisoTest($sumNew['status'] === 200, 'liso-screening-summary.php loads HTTP 200 for Accepted intake');
    assertLisoTest(
        str_contains($sumNew['body'], 'Within KP Jurisdiction (Eligible)')
        && str_contains($sumNew['body'], 'Paanyaya Queue (Lupon Clerk Scheduling)')
        && str_contains($sumNew['body'], 'Verified within KP jurisdiction ' . $token)
        && str_contains($sumNew['body'], $catName)
        && str_contains($sumNew['body'], 'Test LuponOfficer')
        && !str_contains($sumNew['body'], 'reviewIntake('),
        'liso-screening-summary.php shows full read-only Eligible ruling, category, remarks, Paanyaya Queue destination, and officer without editable controls'
    );

    $sumOld = lisoHttpCall($base, $luponSession, "/frontend/pages/complaints/liso-screening-summary.php?id={$olderId}");
    assertLisoTest($sumOld['status'] === 200, 'liso-screening-summary.php loads HTTP 200 for Referred intake');
    assertLisoTest(
        str_contains($sumOld['body'], 'Outside KP Jurisdiction (External Endorsement)')
        && str_contains($sumOld['body'], 'Philippine National Police')
        && str_contains($sumOld['body'], 'Outside KP jurisdiction advisory counseling ' . $token)
        && str_contains($sumOld['body'], 'Criminal'),
        'liso-screening-summary.php shows External Endorsement ruling, agency destination, Criminal classification, and counseling remarks'
    );

    $notifAfter = lisoHttpCall($base, $luponSession, '/backend/api/notifications/list.php');
    $urlsAfter = array_column($notifAfter['json']['data'] ?? [], 'action_url');
    assertLisoTest(in_array("../complaints/liso-screening-summary.php?id={$newerId}", $urlsAfter, true) && !in_array("../complaints/complaint-details.php?id={$newerId}#intake-screening", $urlsAfter, true), 'Already-screened Lupon notification resolves directly to liso-screening-summary.php');

    $legacyRedirectPost = lisoHttpCall($base, $luponSession, "/frontend/pages/complaints/complaint-details.php?id={$newerId}");
    assertLisoTest(
        $legacyRedirectPost['status'] === 200
        && str_contains($legacyRedirectPost['body'], '#intake-screening')
        && str_contains($legacyRedirectPost['body'], "liso-screening-summary.php?id={$newerId}"),
        'Residual #intake-screening hook on complaint-details.php routes already-screened Lupon Member to liso-screening-summary.php'
    );

    echo "\nALL LUPON LISO SCREENING WORKFLOW TESTS PASSED.\n";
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
        $db->prepare("DELETE FROM notifications WHERE user_id IN ({$ph})")->execute($createdUserIds);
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
