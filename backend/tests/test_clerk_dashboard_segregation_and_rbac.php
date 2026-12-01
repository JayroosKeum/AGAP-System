<?php
declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
session_start();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Paanyaya.php';
require_once __DIR__ . '/../models/Search.php';
require_once __DIR__ . '/../models/Report.php';
require_once __DIR__ . '/../models/Resident.php';
require_once __DIR__ . '/../services/CsrfService.php';
require_once __DIR__ . '/TestDataCleanup.php';

function assertClerkSeg(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "ASSERTION FAILED: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

function clerkSegHttp(string $base, array $session, string $path): array
{
    $headers = [
        'Accept: text/html,application/json',
        'Cookie: PHPSESSID=' . $session['id'],
    ];
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $headers) . "\r\n",
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
        ],
    ]);
    $raw = @file_get_contents($base . $path, false, $context);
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

$sessionDir = sys_get_temp_dir() . '/agap_clerk_seg_' . bin2hex(random_bytes(4));
mkdir($sessionDir, 0777, true);
$port = random_int(18700, 18999);
$base = "http://127.0.0.1:{$port}";
$docRoot = realpath(__DIR__ . '/../../');

$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $sessionDir . '/php_stdout.log', 'a'],
    2 => ['file', $sessionDir . '/php_stderr.log', 'a'],
];
$cmd = sprintf('php -d session.save_path=%s -S 127.0.0.1:%d -t %s', escapeshellarg($sessionDir), $port, escapeshellarg($docRoot));
$process = proc_open($cmd, $descriptors, $pipes);
if (!is_resource($process)) {
    fwrite(STDERR, "Failed to start test HTTP server\n");
    exit(1);
}

$createdResidentIds = [];
$createdUserIds = [];
$createdPaanyayaIds = [];
$createdCaseIds = [];

try {
    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $probe = @file_get_contents($base . '/frontend/pages/auth/login.php');
        if ($probe !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    assertClerkSeg($ready, 'Built-in PHP server starts cleanly');

    $suffix = bin2hex(random_bytes(3));

    $createUser = static function (PDO $db, int $roleId, string $uname) use (&$createdUserIds): int {
        $stmt = $db->prepare("INSERT INTO users (username, email, password_hash, first_name, last_name, role_id, status) VALUES (?, ?, ?, 'Test', ?, ?, 'Active')");
        $stmt->execute([$uname, $uname . '@test.local', password_hash('Secret123!', PASSWORD_DEFAULT), 'Role' . $roleId, $roleId]);
        $id = (int) $db->lastInsertId();
        $createdUserIds[] = $id;
        return $id;
    };

    $roles = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
    $clerkRoleId = (int) ($roles['Lupon Clerk'] ?? 2);
    $adminRoleId = (int) ($roles['Administrator'] ?? 1);
    $bpsoRoleId = (int) ($roles['BPSO'] ?? 0);

    $clerkId = $createUser($db, $clerkRoleId, 'clerk_seg_' . $suffix);
    $adminId = $createUser($db, $adminRoleId, 'admin_seg_' . $suffix);
    $bpsoId = $createUser($db, $bpsoRoleId, 'bpso_seg_' . $suffix);

    $resModel = new Resident();
    $compResId = (int) $resModel->create([
        'first_name' => 'Juan',
        'last_name' => 'Comp' . $suffix,
        'contact_no' => '09175551101',
        'address' => '123 Street, Barangay Tumana',
        'purok' => 'Purok 1',
        'residency_verified' => 1,
    ]);
    $createdResidentIds[] = $compResId;

    $respResId = (int) $resModel->create([
        'first_name' => 'Pedro',
        'last_name' => 'Resp' . $suffix,
        'contact_no' => '09175551102',
        'address' => '124 Street, Barangay Tumana',
        'purok' => 'Purok 1',
        'residency_verified' => 1,
    ]);
    $createdResidentIds[] = $respResId;

    $catId = (int) ($db->query("SELECT category_id FROM complaint_categories WHERE category_name NOT LIKE 'Others%' LIMIT 1")->fetchColumn() ?: 1);
    $insComp = $db->prepare(
        "INSERT INTO complaints (
            complaint_number, intake_reference, complaint_title, narrative, requested_resolution,
            incident_date, incident_purok, incident_location,
            case_type, category_id, intake_source,
            status, screening_decision, bpso_status, assigned_queue, encoded_by, is_draft,
            created_at
        ) VALUES (?, ?, ?, 'Test segregation narrative', 'Amicable settlement', CURDATE(), 'Purok 1', 'Barangay Tumana', 'Civil', ?, 'Walk-in', ?, ?, 'Endorsed to LISO', ?, ?, 0, NOW())"
    );

    // A: Unapproved pending LISO screening complaint
    $refA = 'INT-UNAPP-' . $suffix;
    $insComp->execute([$refA, $refA, 'Unapproved Pending Blotter ' . $suffix, $catId, 'Under Review', 'Pending', 'LISO_SCREENING', $clerkId]);
    $cidUnapproved = (int) $db->lastInsertId();
    $cleanup->trackComplaint($cidUnapproved);

    // Attach stray paanyaya linked to unapproved complaint A to verify filter blocks it!
    $pStray = $db->prepare("INSERT INTO paanyayas (complaint_id, complainant_name, invitee_name, scheduled_date, scheduled_time, venue, salaysay, status, scheduled_by, attempt_number) VALUES (?, 'Juan', 'Pedro', DATE_ADD(CURDATE(), INTERVAL 3 DAY), '09:00:00', 'Barangay Hall', 'Unapproved stray test', 'Scheduled', ?, 1)");
    $pStray->execute([$cidUnapproved, $clerkId]);
    $createdPaanyayaIds[] = (int) $db->lastInsertId();

    // B: LISO-approved awaiting Paanyaya setup
    $refB = 'INT-ELIG-' . $suffix;
    $insComp->execute([$refB, $refB, 'LISO Approved Needs Setup ' . $suffix, $catId, 'Accepted', 'Eligible', 'LUPON_PAANYAYA_PREP', $clerkId]);
    $cidNeedsSetup = (int) $db->lastInsertId();
    $cleanup->trackComplaint($cidNeedsSetup);

    // C: LISO-approved informal Stage 0 Paanyaya
    $refC = 'INT-PAAN-' . $suffix;
    $insComp->execute([$refC, $refC, 'Informal Stage0 Paanyaya ' . $suffix, $catId, 'Pre-Docketed (Paanyaya)', 'Eligible', 'LUPON_PAANYAYA_PREP', $clerkId]);
    $cidInformalPaanyaya = (int) $db->lastInsertId();
    $cleanup->trackComplaint($cidInformalPaanyaya);

    $pValid = $db->prepare("INSERT INTO paanyayas (complaint_id, complainant_name, invitee_name, scheduled_date, scheduled_time, venue, salaysay, status, scheduled_by, attempt_number) VALUES (?, 'Juan', 'Pedro', DATE_ADD(CURDATE(), INTERVAL 2 DAY), '10:00:00', 'Barangay Hall', 'Approved dialogue test', 'Scheduled', ?, 1)");
    $pValid->execute([$cidInformalPaanyaya, $clerkId]);
    $createdPaanyayaIds[] = (int) $db->lastInsertId();

    // D: Formal docketed complaint (Mediation)
    $refD = 'INT-FORMAL-' . $suffix;
    $insComp->execute([$refD, $refD, 'Formal Docketed Mediation ' . $suffix, $catId, 'Mediation', 'Eligible', 'FORMAL_MEDIATION', $clerkId]);
    $cidFormal = (int) $db->lastInsertId();
    $cleanup->trackComplaint($cidFormal);

    $caseIns = $db->prepare("INSERT INTO cases (complaint_id, case_number, case_type, case_status, docket_date, created_at) VALUES (?, ?, 'Civil', 'Mediation', CURDATE(), NOW())");
    $caseNoD = 'FM-' . $suffix;
    $caseIns->execute([$cidFormal, $caseNoD]);
    $caseIdD = (int) $db->lastInsertId();
    $createdCaseIds[] = $caseIdD;

    $partyIns = $db->prepare("INSERT INTO complaint_parties (complaint_id, resident_id, party_type) VALUES (?, ?, ?)");
    foreach ([$cidUnapproved, $cidNeedsSetup, $cidInformalPaanyaya, $cidFormal] as $cid) {
        $partyIns->execute([$cid, $compResId, 'Complainant']);
        $partyIns->execute([$cid, $respResId, 'Respondent']);
    }

    $makeSession = static function (int $uid, int $rid, string $rname, string $uname) use ($sessionDir): array {
        $sid = 'agapseg' . bin2hex(random_bytes(8));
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

    $clerkSess = $makeSession($clerkId, $clerkRoleId, 'Lupon Clerk', 'clerk_seg_' . $suffix);
    $adminSess = $makeSession($adminId, $adminRoleId, 'Administrator', 'admin_seg_' . $suffix);
    $bpsoSess = $makeSession($bpsoId, $bpsoRoleId, 'BPSO', 'bpso_seg_' . $suffix);

    // 1. Lupon Clerk Dashboard UI & API Checks
    $dash = clerkSegHttp($base, $clerkSess, '/frontend/pages/dashboard/clerk-dashboard.php');
    assertClerkSeg($dash['status'] === 200, "Clerk dashboard loads with HTTP 200 (got {$dash['status']}, headers: {$dash['headers']})");
    assertClerkSeg(
        str_contains($dash['body'], 'Open Paanyaya Table &rarr;')
        && str_contains($dash['body'], 'id="clerkLisoAlertBanner"')
        && str_contains($dash['body'], 'id="btnShowNeedsPaanyaya"')
        && str_contains($dash['body'], 'Create Reports (Shortcuts):')
        && str_contains($dash['body'], 'LTIA &amp; Transmittals')
        && str_contains($dash['body'], 'Monthly Report')
        && str_contains($dash['body'], 'Quarterly Report (Q')
        && str_contains($dash['body'], 'NEEDS PAANYAYA SETUP')
        && str_contains($dash['body'], 'ACTIVE MEDIATION')
        && str_contains($dash['body'], 'ACTIVE CONCILIATION')
        && str_contains($dash['body'], 'SETTLED (')
        && str_contains($dash['body'], 'id="clerkCaseFilterSelect"')
        && str_contains($dash['body'], 'id="clerkScheduleSearch"')
        && str_contains($dash['body'], "Today's Schedule")
        && str_contains($dash['body'], 'All Today (')
        && str_contains($dash['body'], 'Hearing Calendar')
        && str_contains($dash['body'], 'Delivery &amp; Case Updates'),
        'Clerk dashboard renders all updated header, alert banner, report shortcuts, 4 KPIs, filters, schedule, calendar, and delivery updates UI elements'
    );
    assertClerkSeg(
        !str_contains($dash['body'], 'Resident Verification')
        && !str_contains($dash['body'], 'user-list.php')
        && str_contains($dash['body'], 'Complaints &amp; Paanyaya')
        && !str_contains($dash['body'], '<span class="nav-link-label">Paanyaya</span>'),
        'Lupon Clerk sidebar hides Resident Verification link and keeps combined Complaints & Paanyaya navigation'
    );

    $statsRes = clerkSegHttp($base, $clerkSess, '/backend/api/dashboard/statistics.php');
    $statsJson = json_decode($statsRes['body'], true);
    assertClerkSeg(
        $statsRes['status'] === 200
        && !empty($statsJson['success'])
        && isset($statsJson['data']['needs_paanyaya_setup'])
        && (int) $statsJson['data']['needs_paanyaya_setup'] >= 1
        && is_array($statsJson['data']['delivery_case_updates']),
        'Dashboard statistics API returns needs_paanyaya_setup and delivery_case_updates cleanly for Clerk'
    );

    // 2. Remove User Verification Access for Lupon Clerk
    $ulClerk = clerkSegHttp($base, $clerkSess, '/frontend/pages/users/user-list.php?tab=residents');
    assertClerkSeg($ulClerk['status'] === 302 && str_contains($ulClerk['headers'], 'clerk-dashboard.php'), 'Lupon Clerk visiting user-list.php is redirected to clerk-dashboard.php');

    $rvClerk = clerkSegHttp($base, $clerkSess, '/frontend/pages/users/resident-verification.php');
    assertClerkSeg($rvClerk['status'] === 302 && str_contains($rvClerk['headers'], 'clerk-dashboard.php'), 'Lupon Clerk visiting resident-verification.php is redirected to clerk-dashboard.php');

    $rvApiClerk = clerkSegHttp($base, $clerkSess, '/backend/api/users/resident-verification.php');
    assertClerkSeg($rvApiClerk['status'] === 403, 'Lupon Clerk calling resident-verification API receives HTTP 403');

    $rvApiAdmin = clerkSegHttp($base, $adminSess, '/backend/api/users/resident-verification.php');
    $rvApiBpso = clerkSegHttp($base, $bpsoSess, '/backend/api/users/resident-verification.php');
    assertClerkSeg($rvApiAdmin['status'] === 200 && $rvApiBpso['status'] === 200, 'Admin and BPSO retain resident-verification API access (HTTP 200)');

    // 3. Segregate Paanyaya from Formal Complaints + LISO-Approved Standalone Filter + Exclude LISO Screening
    $compList = clerkSegHttp($base, $clerkSess, '/frontend/pages/complaints/complaint-list.php?status=Under+Review');
    assertClerkSeg(
        $compList['status'] === 200
        && !str_contains($compList['body'], 'id="tabCountPaanyaya"')
        && !str_contains($compList['body'], 'id="tabCountReview"')
        && str_contains($compList['body'], 'id="paanyayaSegregatedSection"')
        && str_contains($compList['body'], 'LISO-Approved Only'),
        'complaint-list.php removes informal Paanyaya and LISO Screening tabs from formal table and provides segregated LISO-approved Paanyaya section'
    );

    $formalSearchRes = clerkSegHttp($base, $clerkSess, '/backend/api/search/records.php?q=' . urlencode($suffix));
    $formalRows = json_decode($formalSearchRes['body'], true);
    $formalTitles = array_column(is_array($formalRows) ? $formalRows : [], 'complaint_title');
    assertClerkSeg(
        $formalSearchRes['status'] === 200
        && in_array('Formal Docketed Mediation ' . $suffix, $formalTitles, true)
        && !in_array('Unapproved Pending Blotter ' . $suffix, $formalTitles, true)
        && !in_array('Informal Stage0 Paanyaya ' . $suffix, $formalTitles, true)
        && !in_array('LISO Approved Needs Setup ' . $suffix, $formalTitles, true),
        'Formal Complaints records search excludes LISO-screening items, informal Stage 0 Paanyaya, and awaiting-setup records'
    );

    $lisoSearchRes = clerkSegHttp($base, $clerkSess, '/backend/api/search/records.php?status=Under+Review');
    $lisoRows = json_decode($lisoSearchRes['body'], true);
    assertClerkSeg(
        $lisoSearchRes['status'] === 200 && is_array($lisoRows) && count($lisoRows) === 0,
        'Complaints search API with status=Under Review returns zero LISO screening records'
    );

    $paanListRes = clerkSegHttp($base, $clerkSess, '/backend/api/paanyaya/list.php');
    $paanJson = json_decode($paanListRes['body'], true);
    $paanIds = array_map(static fn (array $r): int => (int) ($r['complaint_id'] ?? 0), $paanJson['data'] ?? []);
    assertClerkSeg(
        $paanListRes['status'] === 200
        && in_array($cidNeedsSetup, $paanIds, true)
        && in_array($cidInformalPaanyaya, $paanIds, true)
        && !in_array($cidUnapproved, $paanIds, true),
        'Standalone Paanyaya list API shows LISO-approved items and strictly excludes unapproved pending-screening items'
    );

    $paanPage = clerkSegHttp($base, $clerkSess, '/frontend/pages/paanyaya/index.php');
    assertClerkSeg(
        $paanPage['status'] === 200
        && str_contains($paanPage['body'], $refC)
        && !str_contains($paanPage['body'], $refA),
        'paanyaya/index.php renders LISO-approved item and hides unapproved item'
    );

    $paanyayaModel = new Paanyaya($db);
    $blockedSched = $paanyayaModel->schedule([
        'complaint_id' => $cidUnapproved,
        'invitation_date' => date('Y-m-d', strtotime('+2 days')),
        'invitation_time' => '10:00',
    ], $clerkId);
    assertClerkSeg(empty($blockedSched['success']), 'Paanyaya::schedule rejects scheduling against an unapproved complaint');

    echo "\nALL CLERK DASHBOARD, RBAC & PAANYAYA SEGREGATION TESTS PASSED.\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        @proc_close($process);
    }
    if ($createdCaseIds) {
        $ph = implode(',', array_fill(0, count($createdCaseIds), '?'));
        $db->prepare("DELETE FROM cases WHERE case_id IN ({$ph})")->execute($createdCaseIds);
    }
    if ($createdPaanyayaIds) {
        $ph = implode(',', array_fill(0, count($createdPaanyayaIds), '?'));
        $db->prepare("DELETE FROM paanyayas WHERE paanyaya_id IN ({$ph})")->execute($createdPaanyayaIds);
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
}
