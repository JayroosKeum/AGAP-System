<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/PaanyayaPreparationService.php';
require_once __DIR__ . '/../services/PaanyayaServiceDelivery.php';
require_once __DIR__ . '/../services/ComplaintInformationService.php';
require_once __DIR__ . '/TestDataCleanup.php';
require_once __DIR__ . '/TestLisoDuty.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
    echo "PASS: $message\n";
}

function request(string $base, array $session, string $route, ?array $data = null): array
{
    $headers = [
        'Cookie: PHPSESSID=' . $session['id'],
        'Accept: application/json',
        'X-CSRF-Token: ' . $session['csrf_token'],
    ];
    $options = ['header' => $headers, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 20];
    if ($data !== null) {
        $options['method'] = 'POST';
        $options['header'][] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($data);
    }

    $path = str_starts_with($route, '/') ? $route : '/backend/api/' . $route;
    $stream = @fopen($base . $path, 'rb', false, stream_context_create(['http' => $options]));
    if ($stream === false) {
        throw new RuntimeException("No HTTP response for $route");
    }
    $meta = stream_get_meta_data($stream);
    $body = stream_get_contents($stream);
    fclose($stream);
    $wrapperData = $meta['wrapper_data'] ?? [];
    if ($body === false || empty($wrapperData[0])) {
        throw new RuntimeException("No HTTP response for $route");
    }
    $status = (int) explode(' ', (string) $wrapperData[0])[1];
    return ['status' => $status, 'body' => $body, 'json' => json_decode($body, true)];
}

function expectClerkAction(PaanyayaPreparationService $preparations, int $id, ?string $action, ?string $target = null): void
{
    $rows = array_values(array_filter($preparations->queue(), static fn (array $row): bool => (int) $row['complaint_id'] === $id));
    check($action === null ? $rows === [] : count($rows) === 1
        && $rows[0]['next_action'] === $action && $rows[0]['target_section'] === $target,
        $action ? "Clerk queue links to $action" : 'Completed complaint leaves the clerk queue');
}

function expectKp7(string $base, array $clerk, int $id, bool $available): void
{
    $view = request($base, $clerk, "complaints/view.php?id=$id");
    check($view['status'] === 200 && ($view['json']['kp7_available'] ?? null) === $available, 'Complaint workspace reports the expected KP Form 7 availability');
    $preview = request($base, $clerk, "complaints/kp7-preview.php?id=$id&format=json");
    $download = request($base, $clerk, "complaints/kp7-preview.php?id=$id&download=1");
    $generic = request($base, $clerk, "documents/kp-form.php?complaint_id=$id&form_code=KP%20Form%207&preview=1");
    $genericPdf = request($base, $clerk, "documents/kp-form.php?complaint_id=$id&form_code=KP%20Form%207&pdf=1");
    if ($available) {
        check($preview['status'] === 200 && !empty($preview['json']['html']), 'KP Form 7 preview opens after docketing');
        check($download['status'] === 200 && str_starts_with($download['body'], '%PDF-'), 'KP Form 7 download returns a PDF after docketing');
        check($generic['status'] === 200, 'General document preview opens after docketing');
        check($genericPdf['status'] === 200 && str_starts_with($genericPdf['body'], '%PDF-'), 'General document route returns a PDF after docketing');
    } else {
        check($preview['status'] === 403 && ($preview['json']['success'] ?? null) === false, 'Direct KP Form 7 preview is blocked');
        check($download['status'] === 403 && !str_starts_with($download['body'], '%PDF-'), 'Direct KP Form 7 download is blocked');
        check($generic['status'] === 403, 'General document preview is blocked');
        check($genericPdf['status'] === 403, 'General document download is blocked');
        $alias = request($base, $clerk, "documents/kp-form.php?complaint_id=$id&form_code=KP%20Blg.%207&preview=1");
        check($alias['status'] === 403, 'The Filipino form name also enforces the hold');
    }
}

function expectKp7Scan(string $base, array $clerk, int $scanId, int $expectedStatus): void
{
    foreach (['', '&download=1'] as $mode) {
        $scan = request($base, $clerk, "complaints/scanned-document.php?id=$scanId$mode");
        check(
            $scan['status'] === $expectedStatus && str_starts_with($scan['body'], '%PDF-') === ($expectedStatus === 200),
            'Scanned KP Form 7 ' . ($mode ? 'download' : 'preview') . " returns HTTP $expectedStatus"
        );
    }
}

function prepareInvitation(
    string $base, array $clerk, PaanyayaPreparationService $preparations, int $id, int $number
): string {
    $params = ['complaint_id' => $id, 'invitation_number' => $number];
    $result = request($base, $clerk, 'paanyaya/preparation.php', $params + [
        'action' => 'generate',
        'appointment_date' => date('Y-m-d', strtotime("+$number weekdays")),
        'appointment_time' => '14:00',
        'venue' => 'Lupon Court Room',
        'verify_parties' => '1',
        'party_version' => PaanyayaPreparationService::partyVersion($preparations->parties($id)),
    ]);
    $record = $preparations->intake($id, $number);
    $version = $record['document_version'] ?? '';
    check($result['status'] === 303 && $version !== '', "Invitation $number is generated for the original complaint");
    $pdf = request($base, $clerk, 'paanyaya/preparation.php?' . http_build_query($params + ['version' => $version]));
    check($pdf['status'] === 200 && str_starts_with($pdf['body'], '%PDF-'), "Invitation $number has a PDF");
    $result = request($base, $clerk, 'paanyaya/preparation.php', $params + ['action' => 'ready', 'document_version' => $version]);
    check($result['status'] === 303 && !empty($preparations->intake($id, $number)['ready_at']), "Invitation $number is ready for release");
    return $version;
}

function releaseInvitation(string $base, array $clerk, array $server, PDO $db, int $id, int $number, string $version): int
{
    $result = request($base, $clerk, 'paanyaya/service.php', [
        'action' => 'release',
        'complaint_id' => $id,
        'invitation_number' => $number,
        'document_version' => $version,
        'assigned_to' => $server['user_id'],
    ]);
    $latest = PaanyayaServiceDelivery::latestAttempt($db, $id, $number);
    check($result['status'] === 303 && $latest && $latest['outcome'] === null, "Invitation $number is assigned for service");
    $attemptId = (int) $latest['attempt_id'];
    $pdf = request($base, $server, "paanyaya/service.php?attempt_id=$attemptId&view=invitation");
    check($pdf['status'] === 200 && str_starts_with($pdf['body'], '%PDF-'), 'Assigned server can open the invitation');
    return $attemptId;
}

$db = (new Database())->connect();
$cleanup = new TestDataCleanup($db);
$preparations = new PaanyayaPreparationService($db);
$token = bin2hex(random_bytes(8));
$sessionDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agap-test-' . $token;
mkdir($sessionDir);
ini_set('session.save_path', $sessionDir);
ini_set('session.use_cookies', '0');
$process = null;
$logPath = $sessionDir . DIRECTORY_SEPARATOR . 'server.log';
$residentUserIds = [];
register_shutdown_function(static function () use ($db, &$residentUserIds, &$process, $sessionDir): void {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    foreach (glob($sessionDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($sessionDir);
    foreach ($residentUserIds as $residentUserId) {
        $db->prepare('DELETE FROM users WHERE user_id = ?')->execute([$residentUserId]);
    }
});

$actors = [];
$lookup = $db->prepare('SELECT u.user_id, u.role_id, r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id WHERE u.username = ? AND u.status = \'Active\'');
foreach (['clerk', 'bpso', 'luponmember', 'luponhead', 'summonsserver'] as $username) {
    $lookup->execute([$username]);
    $actors[$username] = $lookup->fetch() ?: throw new RuntimeException("Seed the local $username test account.");
}
$dutyId = startTestLisoDuty($db, (int) $actors['luponmember']['user_id']);
$residents = $db->query("SELECT resident_id FROM residents WHERE barangay = 'Tumana' ORDER BY resident_id LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
if (count($residents) !== 2) {
    throw new RuntimeException('The Paanyaya suite requires two seeded resident profiles.');
}
$residentRole = (int) $db->query("SELECT role_id FROM roles WHERE role_name = 'Resident'")->fetchColumn();
$insertResidentUser = $db->prepare("INSERT INTO users (first_name, last_name, username, email, password_hash, role_id, status)
    VALUES ('Test', 'Resident', ?, ?, ?, ?, 'Active')");
foreach (['resident', 'otherresident'] as $name) {
    $insertResidentUser->execute(["$name-$token", "$name-$token@agap.test", password_hash($token, PASSWORD_DEFAULT), $residentRole]);
    $residentUserIds[] = $residentUserId = (int) $db->lastInsertId();
    $actors[$name] = ['user_id' => $residentUserId, 'role_id' => $residentRole, 'role_name' => 'Resident'];
}
$residentUserId = $actors['resident']['user_id'];
$db->prepare('INSERT INTO resident_user_profiles (user_id, resident_id) VALUES (?, ?)')->execute([$residentUserId, $residents[0]]);

foreach ($actors as $name => &$actor) {
    $actor['id'] = "$token-$name";
    $actor['csrf_token'] = bin2hex(random_bytes(32));
    session_id($actor['id']);
    session_start();
    $_SESSION = array_diff_key($actor, ['id' => true]);
    session_write_close();
}
unset($actor);
$clerk = $actors['clerk'];
$liso = $actors['luponmember'];
$server = $actors['summonsserver'];

$socket = stream_socket_server('tcp://127.0.0.1:0');
if ($socket === false) {
    throw new RuntimeException('Could not reserve a localhost port for the PHP test server.');
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$root = dirname(__DIR__, 2);
$scanPath = "storage/paanyaya-test-$token.pdf";
register_shutdown_function(static function () use ($root, $scanPath): void {
    if (is_file("$root/$scanPath")) {
        unlink("$root/$scanPath");
    }
});
$process = proc_open(
    [PHP_BINARY, '-d', 'error_reporting=E_ALL&~E_DEPRECATED', '-d', "session.save_path=$sessionDir", '-S', $address, '-t', $root],
    [1 => ['file', $logPath, 'a'], 2 => ['file', $logPath, 'a']],
    $pipes,
    $root
);
if (!is_resource($process)) {
    throw new RuntimeException('Could not start the PHP test server.');
}
for ($attempt = 0; $attempt < 30; $attempt++) {
    $connection = @stream_socket_client("tcp://$address", $errorCode, $error, 0.1);
    if ($connection) {
        fclose($connection);
        break;
    }
    if (!proc_get_status($process)['running'] || $attempt === 29) {
        throw new RuntimeException('PHP test server failed to start: ' . file_get_contents($logPath));
    }
    usleep(100000);
}
$base = "http://$address";
$caseLookup = $db->prepare('SELECT case_id, case_status FROM cases WHERE complaint_id = ?');
$minutesLookup = $db->prepare('SELECT outcome, complainant_choice FROM paanyaya_minutes WHERE complaint_id = ? AND stage_type = ?');
$complaintLookup = $db->prepare('SELECT intake_source, submitted_by, liso_assigned_duty_session_id, status, resolved_without_docketing FROM complaints WHERE complaint_id = ?');

try {
    foreach (['Walk-in' => $clerk, 'Online' => $actors['resident']] as $source => $filer) {
        $created = request($base, $filer, 'complaints/create.php', [
            'complaint_title' => "Paanyaya E2E $source $token",
            'category_id' => 1,
            'case_type' => 'Civil',
            'incident_date' => date('Y-m-d', strtotime('-1 day')),
            'incident_time' => '09:30',
            'incident_street' => 'Synthetic test street',
            'narrative' => 'Synthetic boundary dispute used to verify intake and dialogue.',
            'complainant_resident_id' => $residents[0],
            'respondent_resident_id' => $residents[1],
            'latitude' => 14.6521,
            'longitude' => 121.0854,
            'jurisdiction_screened' => '1',
            'duplicate_acknowledged' => '1',
            'liso_assigned_to' => $liso['user_id'],
        ]);
        $id = (int) ($created['json']['complaint_id'] ?? 0);
        $cleanup->trackComplaint($id);
        check($created['status'] === 201 && $id > 0, "$source intake was created: " . ($created['json']['message'] ?? $created['body']));
        $complaintLookup->execute([$id]);
        $complaint = $complaintLookup->fetch();
        check($complaint['intake_source'] === $source, 'Intake source is recorded');
        if ($source === 'Walk-in') {
            check($complaint['status'] === 'Accepted', 'Walk-in intake is immediately Accepted without LISO duty screening');
            check($complaint['liso_assigned_duty_session_id'] === null, 'Walk-in intake bypasses LISO duty session assignment');
            $review = request($base, $liso, 'complaints/review.php', ['complaint_id' => $id, 'status' => 'Accepted']);
            check($review['status'] === 422, 'Already-accepted Walk-in does not accept duplicate LISO screening');
        } else {
            check((int) $complaint['submitted_by'] === $residentUserId && $complaint['liso_assigned_duty_session_id'] === null, 'Online intake belongs to the resident account');
            $bpsoReview = request($base, $actors['bpso'], 'complaints/bpso-review.php', [
                'complaint_id' => $id,
                'action' => 'endorse',
                'respondent_in_tumana' => 1,
                'identity_verified' => 1,
                'details_verified' => 1,
                'notes' => 'Verified complainant identity and Tumana respondent residency.',
            ]);
            check($bpsoReview['status'] === 200, 'BPSO validates and endorses online complaint to LISO');
            $details = "/frontend/pages/resident/complaint.php?id=$id";
            $requestData = ['complaint_id' => $id, 'status' => 'Needs Information', 'review_notes' => 'Private screening note for test'];
            check(request($base, $liso, 'complaints/review.php', $requestData)['status'] === 422, 'Online information request needs a resident-facing message');
            $information = new ComplaintInformationService($db);
            $queueIds = static function () use ($base, $liso): array {
                $dashboard = request($base, $liso, 'dashboard/lupon-member.php');
                $queue = $dashboard['json']['data']['pending_screenings'];
                return array_map('intval', array_column($queue, 'complaint_id'));
            };
            $previousReply = null;
            foreach (['Please explain when the damage started.', 'Please include the street number.'] as $question) {
                $requestData['request_message'] = $question;
                check(request($base, $liso, 'complaints/review.php', $requestData)['status'] === 200, 'LISO sends a resident-facing request');
                check(!in_array($id, $queueIds(), true), 'Complaint waits for the resident before re-screening');
                check(request($base, $liso, 'complaints/review.php', ['complaint_id' => $id, 'status' => 'Accepted'])['status'] === 422, 'Screening cannot complete while a reply is pending');
                $dashboard = request($base, $filer, '/frontend/pages/resident/dashboard.php');
                check(str_contains($dashboard['body'], "complaint.php?id=$id#reply"), 'Dashboard links directly to the reply form');
                $page = request($base, $filer, $details);
                check($page['status'] === 200 && str_contains($page['body'], $question)
                    && str_contains($page['body'], 'Go to reply form')
                    && !str_contains($page['body'], $requestData['review_notes']), 'Resident sees the request and reply link without internal notes');
                $reply = ['request_id' => $information->history($id)[0]['request_id'], 'response' => 'My response to: ' . $question];
                check(request($base, $actors['otherresident'], $details)['status'] === 404
                    && request($base, $actors['otherresident'], $details, $reply)['status'] === 404, 'A different resident cannot view or reply to the complaint');
                if ($previousReply) {
                    check(request($base, $filer, $details, $previousReply)['status'] === 422, 'An old request cannot answer a newer request');
                }
                $wrongToken = array_replace($filer, ['csrf_token' => 'invalid']);
                check(request($base, $wrongToken, $details, $reply)['status'] === 419, 'Resident replies require a valid session token');
                check(request($base, $filer, $details, $reply)['status'] === 303, 'Resident replies on the original complaint');
                check(request($base, $filer, $details, $reply)['status'] === 422, 'Duplicate replies are rejected');
                check(in_array($id, $queueIds(), true), 'Resident reply returns to the assigned LISO queue');
                $previousReply = $reply;
            }
            $staffPage = request($base, $liso, "/frontend/pages/complaints/complaint-details.php?id=$id");
            check($staffPage['status'] === 200 && substr_count($staffPage['body'], 'Resident replied') === 2,
                'LISO workspace shows both request and response rounds');
            check(
                str_contains($staffPage['body'], 'Pending LISO Screening')
                && str_contains($staffPage['body'], 'liso-reference-layout')
                && str_contains($staffPage['body'], 'Narrative')
                && str_contains($staffPage['body'], 'Hiniling na Lunas (Prayer / Relief)')
                && str_contains($staffPage['body'], 'BPSO Notes')
                && str_contains($staffPage['body'], 'AI Suggestion (Advisory Only)')
                && str_contains($staffPage['body'], 'Apply AI Suggestion')
                && str_contains($staffPage['body'], 'KP Jurisdiction Reference')
                && str_contains($staffPage['body'], 'Within Barangay / KP Jurisdiction?')
                && str_contains($staffPage['body'], 'Official KP Category')
                && str_contains($staffPage['body'], 'Case Type')
                && str_contains($staffPage['body'], 'LISO Screening Notes')
                && str_contains($staffPage['body'], 'Approve &amp; Send to Paanyaya Queue'),
                'Lupon member sees the reference-aligned LISO screening controls and cards'
            );
            check(request($base, $actors['luponhead'], 'complaints/review.php', ['complaint_id' => $id, 'status' => 'Accepted'])['status'] === 422,
                'Another Lupon member cannot re-screen the assigned online intake');
            check(request($base, $liso, 'complaints/review.php', [
                'complaint_id' => $id,
                'status' => 'Accepted',
                'compact_view' => '1',
                'jurisdiction_confirmed' => '0',
            ])['status'] === 422, 'Compact View approval requires R.A. 7160 jurisdiction confirmation checkbox');
            $reviewData = [
                'complaint_id' => $id,
                'status' => 'Accepted',
                'compact_view' => '1',
                'jurisdiction_confirmed' => '1',
            ];
            $review = request($base, $liso, 'complaints/review.php', $reviewData);
            check($review['status'] === 200 && ($review['json']['success'] ?? false),
                "$source intake is marked eligible: " . ($review['json']['message'] ?? $review['body']));
            check(request($base, $liso, 'complaints/review.php', $reviewData)['status'] === 422, 'Repeated eligibility is rejected');
        }
        check(!empty($preparations->intake($id)['eligible']), "$source intake enters the preparation queue");
        expectClerkAction($preparations, $id, 'Prepare invitation', 'paanyaya-invitation-1');
        expectKp7($base, $clerk, $id, false);
        $earlyDocket = request($base, $clerk, 'complaints/docket.php', ['complaint_id' => $id]);
        check(($earlyDocket['json']['success'] ?? null) === false, 'Direct docketing is rejected before dialogue');

        $version = prepareInvitation($base, $clerk, $preparations, $id, 1);
        $scanBytes = $preparations->document($id, $version);
        check(file_put_contents("$root/$scanPath", $scanBytes) !== false, 'Synthetic scan fixture is available');
        $db->prepare("INSERT INTO complaint_scanned_documents (complaint_id, file_name, file_path, file_type, file_size)
            VALUES (?, 'synthetic-test.pdf', ?, 'application/pdf', ?)")
            ->execute([$id, $scanPath, strlen($scanBytes)]);
        $scanId = (int) $db->lastInsertId();
        expectKp7Scan($base, $clerk, $scanId, 403);
        $firstAttempt = releaseInvitation($base, $clerk, $server, $db, $id, 1, $version);
        if ($source === 'Online') {
            $page = request($base, $filer, $details);
            check(!str_contains($page['body'], 'Paanyaya appointment confirmed'), 'Resident timeline waits for confirmed service before showing the appointment');
        }
        $outcome = $source === 'Walk-in' ? 'Settled' : 'Request_Paanyaya_2';
        $minutes = [
            'action' => 'minutes', 'complaint_id' => $id, 'invitation_number' => 1,
            'complainant_attended' => 'Present', 'respondent_attended' => 'Present',
            'discussion_summary' => 'Both parties discussed the dispute.',
            'agreed_terms' => 'The parties will confirm the boundary together.',
            'outcome' => $outcome,
            'dialogue_date' => date('Y-m-d\TH:i'),
        ];
        if ($source === 'Walk-in') {
            $recorded = request($base, $server, 'paanyaya/service.php', [
                'action' => 'record', 'attempt_id' => $firstAttempt, 'outcome' => 'Not Delivered', 'notes' => 'Recipient unavailable',
            ]);
            check($recorded['status'] === 303 && PaanyayaServiceDelivery::latestAttempt($db, $id)['outcome'] === 'Not Delivered', 'Unsuccessful delivery is recorded');
            expectClerkAction($preparations, $id, 'Retry delivery', 'paanyaya-service-1');
            $clerkPage = request($base, $clerk, '/frontend/pages/dashboard/clerk-dashboard.php');
            $workspace = request($base, $clerk, "/frontend/pages/complaints/complaint-details.php?id=$id");
            check(str_contains($clerkPage['body'], "complaint-details.php?id=$id#paanyaya-service-1")
                && str_contains($workspace['body'], 'id="paanyaya-service-1"'), 'The clerk dashboard link lands on the delivery retry action');
            request($base, $clerk, 'paanyaya/dialogue.php', $minutes);
            $minutesLookup->execute([$id, 'Paanyaya 1']);
            check($minutesLookup->fetch() === false, 'Failed service does not unlock dialogue');
            $attemptId = releaseInvitation($base, $clerk, $server, $db, $id, 1, $version);
            check($attemptId !== $firstAttempt, 'Retry creates a separate service attempt for the same invitation');
        } else {
            $attemptId = $firstAttempt;
        }
        $recorded = request($base, $server, 'paanyaya/service.php', [
            'action' => 'record', 'attempt_id' => $attemptId, 'outcome' => 'Delivered',
        ]);
        check($recorded['status'] === 303 && PaanyayaServiceDelivery::latestAttempt($db, $id)['outcome'] === 'Delivered', 'Successful delivery activates dialogue');
        expectClerkAction($preparations, $id, 'Record dialogue minutes', 'paanyaya-dialogue-1');
        $minutes['dialogue_date'] = date('Y-m-d\TH:i');
        $recorded = request($base, $clerk, 'paanyaya/dialogue.php', $minutes);
        $minutesLookup->execute([$id, 'Paanyaya 1']);
        $saved = $minutesLookup->fetch();
        check($recorded['status'] === 303 && (in_array($outcome, $saved ?: [], true)), "Dialogue records $outcome after confirmed service");
        $caseLookup->execute([$id]);
        check($caseLookup->fetchAll() === [], 'Dialogue does not create a formal case');

        if ($source === 'Walk-in') {
            $complaintLookup->execute([$id]);
            $settled = $complaintLookup->fetch();
            check($settled['status'] === 'Settled' && (int) $settled['resolved_without_docketing'] === 1, 'Settlement closes the complaint at Paanyaya');
            expectKp7($base, $clerk, $id, false);
            expectKp7Scan($base, $clerk, $scanId, 403);
            expectClerkAction($preparations, $id, null);
            continue;
        }

        check(!empty($preparations->intake($id, 2)['eligible']), 'First dialogue unlocks a second invitation');
        expectClerkAction($preparations, $id, 'Prepare second invitation', 'paanyaya-invitation-2');
        $secondVersion = prepareInvitation($base, $clerk, $preparations, $id, 2);
        check($secondVersion !== $version && $preparations->intake($id, 1)['document_version'] === $version, 'The two invitations retain separate PDFs');
        $secondAttempt = releaseInvitation($base, $clerk, $server, $db, $id, 2, $secondVersion);
        $minutes['invitation_number'] = 2;
        $minutes['outcome'] = 'Escalate_Mediation';
        request($base, $clerk, 'paanyaya/dialogue.php', $minutes);
        $minutesLookup->execute([$id, 'Paanyaya 2']);
        check($minutesLookup->fetch() === false, 'First delivery does not unlock the second dialogue');
        request($base, $server, 'paanyaya/service.php', ['action' => 'record', 'attempt_id' => $secondAttempt, 'outcome' => 'Delivered']);
        check(PaanyayaServiceDelivery::latestAttempt($db, $id, 2)['outcome'] === 'Delivered', 'Second invitation records its own delivery');
        expectClerkAction($preparations, $id, 'Record dialogue minutes', 'paanyaya-dialogue-2');
        $minutes['dialogue_date'] = date('Y-m-d\TH:i');
        request($base, $clerk, 'paanyaya/dialogue.php', $minutes);
        $minutesLookup->execute([$id, 'Paanyaya 2']);
        check(($minutesLookup->fetch()['complainant_choice'] ?? '') === 'Escalate_Mediation', 'Second dialogue records escalation to mediation');
        expectClerkAction($preparations, $id, 'Create formal docket', 'paanyaya-dialogue-2');
        expectKp7($base, $clerk, $id, false);

        $docket = ['action' => 'docket', 'complaint_id' => $id, 'invitation_number' => 2];
        request($base, $clerk, 'paanyaya/dialogue.php', $docket);
        $caseLookup->execute([$id]);
        $cases = $caseLookup->fetchAll();
        check(count($cases) === 1 && $cases[0]['case_status'] === 'Mediation', 'Escalation dockets one mediation case on the original complaint');
        expectClerkAction($preparations, $id, null);
        $page = request($base, $filer, $details);
        check($page['status'] === 200 && str_contains($page['body'], 'Eligible for Paanyaya')
            && str_contains($page['body'], 'Paanyaya appointment confirmed')
            && str_contains($page['body'], 'Second Paanyaya appointment confirmed')
            && str_contains($page['body'], 'Formal case docketed')
            && substr_count($page['body'], 'Your response was sent') === 2
            && !str_contains($page['body'], 'id="reply"'), 'Resident timeline shows screening, confirmed appointments, replies and docketing');
        request($base, $clerk, 'paanyaya/dialogue.php', $docket);
        $caseLookup->execute([$id]);
        check($caseLookup->fetchAll() === $cases, 'Retrying docketing keeps the same single formal case');
        expectKp7($base, $clerk, $id, true);
        expectKp7Scan($base, $clerk, $scanId, 200);

        $db->prepare("INSERT INTO generated_documents (case_id, template_id, file_path)
            SELECT ?, template_id, ? FROM document_templates WHERE template_name = 'KP Form 7'")
            ->execute([$cases[0]['case_id'], $scanPath]);
        $documentId = (int) $db->lastInsertId();
        $stored = request($base, $clerk, "documents/download.php?id=$documentId&download=1");
        check($stored['status'] === 200 && str_starts_with($stored['body'], '%PDF-'), 'Stored KP Form 7 downloads after docketing');

        // Seed a recorded formal disposition for the timeline after checking docketing and KP Form 7.
        $db->prepare("UPDATE cases SET case_status = 'Settled' WHERE case_id = ?")->execute([$cases[0]['case_id']]);
        $db->prepare("INSERT INTO case_history (case_id, status, remarks) VALUES (?, 'Settled', 'Private formal case remarks')")
            ->execute([$cases[0]['case_id']]);
        $page = request($base, $filer, $details);
        check(str_contains($page['body'], 'Complaint settled') && !str_contains($page['body'], 'Private formal case remarks'),
            'Resident timeline shows the recorded outcome without staff remarks');
    }

    // Verify standalone Paanyaya 1st + 2nd attempt grouping, duplicate guard, and status progression.
    require_once __DIR__ . '/../models/Paanyaya.php';
    require_once __DIR__ . '/../models/Search.php';
    $standalonePaanyaya = new Paanyaya($db);
    $threadTag = 'Thread-' . $token;
    $p1Insert = $db->prepare("
        INSERT INTO paanyayas (
            complaint_id, complainant_resident_id, invitee_resident_id, complainant_name, invitee_name, scheduled_date, scheduled_time,
            status, attempt_number, venue, salaysay, scheduled_by
        ) VALUES (NULL, ?, ?, ?, ?, ?, '14:00:00', 'Scheduled', 1, 'Tanggapan ng Barangay Tumana', 'Debt collection dialogue', ?)
    ");
    $p1Insert->execute([$residents[0], $residents[1], "Comp $threadTag", "Inv $threadTag", date('Y-m-d', strtotime('+2 days')), $clerk['user_id']]);
    $p1Id = (int) $db->lastInsertId();
    $createdPaanyayaIds = [$p1Id];
    register_shutdown_function(static function () use ($db, &$createdPaanyayaIds): void {
        if ($createdPaanyayaIds) {
            $placeholders = implode(',', array_fill(0, count($createdPaanyayaIds), '?'));
            $db->prepare("DELETE FROM paanyayas WHERE paanyaya_id IN ($placeholders)")->execute($createdPaanyayaIds);
        }
    });

    $p2Res = $standalonePaanyaya->scheduleSecondPaanyaya($p1Id, (int) $clerk['user_id'], [
        'p2_date' => date('Y-m-d', strtotime('+4 days')),
        'p2_time' => '14:00',
        'complainant_attended' => 'Present',
        'invitee_attended' => 'Absent',
        'salaysay' => 'Debt collection dialogue',
        'dialogue_notes' => 'P1 dialogue summary kept upon advancing.',
    ]);
    $p2Id = (int) ($p2Res['new_paanyaya_id'] ?? 0);
    if ($p2Id > 0) {
        $createdPaanyayaIds[] = $p2Id;
    }
    check(!empty($p2Res['success']) && $p2Id > 0, 'Standalone 2nd Paanyaya schedules cleanly');

    $p1NotesCheck = $db->prepare('SELECT salaysay, dialogue_notes FROM paanyayas WHERE paanyaya_id = ?');
    $p1NotesCheck->execute([$p1Id]);
    $p1RowCheck = $p1NotesCheck->fetch();
    check(($p1RowCheck['dialogue_notes'] ?? '') === 'P1 dialogue summary kept upon advancing.' && ($p1RowCheck['salaysay'] ?? '') === 'Debt collection dialogue',
        'Advancing 1st Paanyaya to 2nd Paanyaya preserves both salaysay and dialogue_notes');

    $parentCheck = $db->prepare('SELECT parent_paanyaya_id, attempt_number FROM paanyayas WHERE paanyaya_id = ?');
    $parentCheck->execute([$p2Id]);
    $p2Row = $parentCheck->fetch();
    check((int) ($p2Row['parent_paanyaya_id'] ?? 0) === $p1Id && (int) ($p2Row['attempt_number'] ?? 0) === 2, 'Standalone 2nd Paanyaya links to Attempt 1 parent');

    $dupP2 = $standalonePaanyaya->scheduleSecondPaanyaya($p1Id, (int) $clerk['user_id'], [
        'p2_date' => date('Y-m-d', strtotime('+5 days')),
        'p2_time' => '15:00',
    ]);
    check(empty($dupP2['success']), 'Duplicate 2nd Paanyaya attempt is rejected for the same thread');

    $grouped = $standalonePaanyaya->getGroupedPaanyayaCases(null, $threadTag);
    check(count($grouped) === 1 && count($grouped[0]['items'] ?? []) === 2 && !empty($grouped[0]['has_second_paanyaya']),
        'Grouped Paanyaya list nests 1st and 2nd standalone attempts under one progression thread');

    $p1Insert->execute([$residents[1], $residents[0], "Comp $threadTag", "Inv $threadTag", date('Y-m-d', strtotime('+4 days')), $clerk['user_id']]);
    $unrelatedId = (int) $db->lastInsertId();
    $createdPaanyayaIds[] = $unrelatedId;
    $db->prepare('UPDATE paanyayas SET attempt_number = 2 WHERE paanyaya_id = ?')->execute([$unrelatedId]);
    check(count($standalonePaanyaya->getGroupedPaanyayaCases(null, $threadTag)) === 2,
        'Unlinked legacy invitations with matching names appear as separate disputes');

    $attendance = request($base, $clerk, 'paanyaya/attendance.php', [
        'paanyaya_id' => $p2Id,
        'complainant_attended' => 'Present',
        'invitee_attended' => 'Absent',
        'salaysay' => 'Updated debt collection salaysay.',
        'dialogue_notes' => 'Respondent remained absent on 2nd Paanyaya.',
    ]);
    check($attendance['status'] === 200 && !empty($attendance['json']['success']), 'Clerk saves attendance before the formal complaint handoff');

    $attendanceEdit = request($base, $clerk, 'paanyaya/attendance.php', [
        'paanyaya_id' => $p2Id,
        'complainant_attended' => 'Present',
        'invitee_attended' => 'Absent',
        'salaysay' => 'Updated debt collection salaysay.',
        'dialogue_notes' => 'Edited: Respondent did not appear at 2nd Paanyaya.',
    ]);
    $p2NotesCheck = $db->prepare('SELECT salaysay, dialogue_notes FROM paanyayas WHERE paanyaya_id = ?');
    $p2NotesCheck->execute([$p2Id]);
    $p2RowAfter = $p2NotesCheck->fetch();
    check($attendanceEdit['status'] === 200
        && ($p2RowAfter['salaysay'] ?? '') === 'Updated debt collection salaysay.'
        && ($p2RowAfter['dialogue_notes'] ?? '') === 'Edited: Respondent did not appear at 2nd Paanyaya.',
        'Editing Paanyaya salaysay and dialogue_notes replaces cleanly without duplicating prior notes');

    // Verify serving officer roster is restricted strictly to Summons Servers (#6)
    require_once __DIR__ . '/../models/ProofOfService.php';
    $posModel = new ProofOfService($db);
    $serversList = $posModel->getSummonsServers();
    $nonServerFound = false;
    foreach ($serversList as $srv) {
        $roleName = (string) ($db->query('SELECT r.role_name FROM users u INNER JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ' . (int) $srv['user_id'])->fetchColumn() ?: '');
        if ($roleName !== 'Summons Server') {
            $nonServerFound = true;
        }
    }
    check(count($serversList) >= 1 && !$nonServerFound, 'Serving officers list contains only active Summons Server accounts');

    $filing = [
        'complaint_title' => "Escalated $threadTag",
        'case_type' => 'Civil',
        'category_id' => 1,
        'narrative' => 'Synthetic standalone Paanyaya escalated to formal mediation.',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_time' => '09:30',
        'incident_street' => 'Synthetic test street',
        'complainant_resident_id' => $residents[0],
        'respondent_resident_id' => $residents[1],
        'latitude' => 14.6521,
        'longitude' => 121.0854,
        'jurisdiction_screened' => '1',
        'duplicate_acknowledged' => '1',
    ];
    $filingLookup = $db->prepare('SELECT COUNT(*) FROM complaints WHERE complaint_title = ?');
    $sourceLookup = $db->prepare('SELECT complaint_id, escalated_to_complaint_id, status FROM paanyayas WHERE paanyaya_id = ?');
    foreach (['escalated_from_paanyaya_id', 'escalate_paanyaya_id'] as $sourceField) {
        $denied = request($base, $actors['resident'], 'complaints/create.php', $filing + [$sourceField => $p2Id]);
        check($denied['status'] === 403, 'Resident filing cannot escalate a standalone invitation through ' . $sourceField);
    }
    $invalid = request($base, $clerk, 'complaints/create.php', $filing + ['escalated_from_paanyaya_id' => PHP_INT_MAX]);
    $stale = request($base, $clerk, 'complaints/create.php', $filing + ['escalated_from_paanyaya_id' => $p1Id]);
    $filingLookup->execute([$filing['complaint_title']]);
    $sourceLookup->execute([$p2Id]);
    $source = $sourceLookup->fetch();
    check($invalid['status'] === 422 && $stale['status'] === 422 && (int) $filingLookup->fetchColumn() === 0
        && $source['complaint_id'] === null && $source['escalated_to_complaint_id'] === null && $source['status'] === 'Scheduled',
        'Denied and invalid handoffs leave both the complaint and the invitation untouched');

    $db->exec("CREATE TRIGGER test_paanyaya_docket_failure BEFORE INSERT ON cases FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Synthetic docket failure'");
    try {
        $failedDocket = request($base, $clerk, 'complaints/create.php', $filing + ['escalated_from_paanyaya_id' => $p2Id]);
    } finally {
        $db->exec('DROP TRIGGER test_paanyaya_docket_failure');
    }
    $filingLookup->execute([$filing['complaint_title']]);
    $sourceLookup->execute([$p2Id]);
    $source = $sourceLookup->fetch();
    check($failedDocket['status'] === 422 && (int) $filingLookup->fetchColumn() === 0 && $source['complaint_id'] === null && $source['status'] === 'Scheduled',
        'A docketing error rolls back the complaint and invitation changes');

    $handoff = request($base, $clerk, 'complaints/create.php', $filing + ['escalated_from_paanyaya_id' => $p2Id]);
    $escalatedPre = $handoff['json'];
    $escalatedCid = (int) ($escalatedPre['complaint_id'] ?? 0);
    if ($escalatedCid > 0) {
        $cleanup->trackComplaint($escalatedCid);
    }
    check($handoff['status'] === 201 && !empty($escalatedPre['success']) && $escalatedCid > 0 && !empty($escalatedPre['case_id']),
        'Staff handoff after a docketing error creates both complaint and formal case');
    $retry = request($base, $clerk, 'complaints/create.php', $filing + ['escalated_from_paanyaya_id' => $p2Id]);
    $filingLookup->execute([$filing['complaint_title']]);
    check($retry['status'] === 422 && (int) $filingLookup->fetchColumn() === 1, 'A repeated handoff cannot create a second complaint');
    $sourceLookup->execute([$unrelatedId]);
    check($sourceLookup->fetch()['complaint_id'] === null, 'Docketing preserves an unrelated invitation with matching names');

    $threadLinks = $db->prepare('SELECT paanyaya_id, complaint_id, escalated_to_complaint_id, status FROM paanyayas WHERE paanyaya_id IN (?, ?) ORDER BY paanyaya_id');
    $threadLinks->execute([$p1Id, $p2Id]);
    $linkedRows = $threadLinks->fetchAll();
    check(count($linkedRows) === 2
        && (int) $linkedRows[0]['complaint_id'] === $escalatedCid
        && (int) $linkedRows[1]['complaint_id'] === $escalatedCid
        && $linkedRows[1]['status'] === 'Escalated',
        'Escalating 2nd Paanyaya links both thread rows to the formal complaint');

    $searchModel = new Search($db);
    $preLifecycle = $searchModel->resolveLifecycle([
        'complaint_status' => 'Pre-Docketed (Paanyaya)',
        'case_id' => null,
        'paanyaya_attempt' => 1,
    ]);
    $preStd = $searchModel->resolveStatusLabels([
        'complaint_status' => 'Pre-Docketed (Paanyaya)',
        'case_id' => null,
        'paanyaya_attempt' => 2,
    ]);
    check($preLifecycle['current_stage'] === '1st Paanyaya' && $preLifecycle['intake_status'] === 'Pre-Docketed (Paanyaya)'
        && $preStd === ['2nd Paanyaya'],
        'Search lifecycle reports Paanyaya stage accurately before formal docketing instead of 1st Mediation');

    $viewRes = request($base, $clerk, "complaints/view.php?id=$escalatedCid");
    $viewJson = json_decode($viewRes['body'], true);
    $escCaseId = (int) ($viewJson['case_id'] ?? 0);
    $escComplaintStmt = $db->prepare('SELECT status, screening_decision, docketed_by, docketed_at, paanyaya_1_outcome, max_paanyaya_reached FROM complaints WHERE complaint_id = ? LIMIT 1');
    $escComplaintStmt->execute([$escalatedCid]);
    $escComplaint = $escComplaintStmt->fetch(PDO::FETCH_ASSOC);
    $escStageStmt = $db->prepare("SELECT stage_status, started_at FROM case_stages WHERE case_id = ? AND stage_type = 'Mediation' LIMIT 1");
    $escStageStmt->execute([$escCaseId]);
    $escStageRow = $escStageStmt->fetch(PDO::FETCH_ASSOC);
    $groupedRows = (new Paanyaya($db))->getGroupedPaanyayaCases();
    $escGroup = null;
    foreach ($groupedRows as $g) {
        if (($g['group_key'] ?? '') === 'complaint:' . $escalatedCid) {
            $escGroup = $g;
            break;
        }
    }
    check($viewRes['status'] === 200
        && $escCaseId > 0
        && ($viewJson['case_status'] ?? '') === 'Mediation'
        && ($viewJson['lifecycle_status'] ?? '') === 'Mediation'
        && ($viewJson['case_workspace']['stages']['mediation']['stage_status'] ?? '') === 'In Progress'
        && ($escComplaint['status'] ?? '') === 'Mediation'
        && ($escComplaint['screening_decision'] ?? '') === 'Eligible'
        && !empty($escComplaint['docketed_by'])
        && !empty($escComplaint['docketed_at'])
        && ($escComplaint['paanyaya_1_outcome'] ?? '') === 'Impasse_Escalate'
        && (int) ($escComplaint['max_paanyaya_reached'] ?? 0) === 1
        && ($escStageRow['stage_status'] ?? '') === 'In Progress'
        && !empty($escStageRow['started_at'])
        && ($escGroup['workflow_stage'] ?? '') === 'Stage 1 · Punong Barangay Mediation',
        'Formal complaint escalated from Paanyaya updates complaint screening, case_stages (Mediation In Progress), lifecycle, and Paanyaya workflow stage');

    // Streamlined Editable Print/Preview + Auto-Dispatch + Pending Close Guard E2E
    $streamRes = request($base, $clerk, 'complaints/create.php', [
        'complaint_title' => "Streamlined Paanyaya $token",
        'category_id' => 1,
        'case_type' => 'Civil',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_time' => '09:30',
        'incident_street' => 'Tumana Test St',
        'narrative' => 'Initial intake statement for streamlined preview test.',
        'complainant_resident_id' => $residents[0],
        'respondent_resident_id' => $residents[1],
        'jurisdiction_screened' => '1',
        'duplicate_acknowledged' => '1',
    ]);
    $streamId = (int) ($streamRes['json']['complaint_id'] ?? 0);
    if ($streamId > 0) {
        $cleanup->trackComplaint($streamId);
    }
    check($streamRes['status'] === 201 && $streamId > 0, 'Streamlined Paanyaya walk-in complaint created');

    $streamPage = request($base, $clerk, '../../frontend/pages/complaints/complaint-details.php?id=' . $streamId . '&tab=paanyaya');
    check(
        $streamPage['status'] === 200
        && !str_contains($streamPage['body'], 'Mark Ready for Release')
        && !str_contains($streamPage['body'], 'Release and assign')
        && str_contains($streamPage['body'], 'paanyayaEditablePreviewModal')
        && preg_match('/id="openPendingCloseBtn"[^>]*style="display:none;"/', $streamPage['body']) === 1,
        'Paanyaya complaint hides Request Pending Close and removes manual Mark Ready / Release controls'
    );

    $streamApptDate = date('Y-m-d', strtotime('+2 weekdays'));
    $customBodyText = 'Kayo po ay inaaanyayahan sa custom edited paragraph test ' . $token . '.';
    $previewHtml = request($base, $clerk, 'paanyaya/preparation.php', [
        'action' => 'render_preview',
        'complaint_id' => $streamId,
        'invitation_number' => 1,
        'appointment_date' => $streamApptDate,
        'appointment_time' => '14:30',
        'venue' => 'Barangay Session Hall',
        'body_paragraph_1' => $customBodyText,
    ]);
    check(
        $previewHtml['status'] === 200 && str_contains($previewHtml['body'], $customBodyText),
        'Editable Paanyaya preview renders custom edited wording'
    );

    $dispatchRes = request($base, $clerk, 'paanyaya/preparation.php', [
        'action' => 'confirm_and_dispatch',
        'response_mode' => 'json',
        'complaint_id' => $streamId,
        'invitation_number' => 1,
        'appointment_date' => $streamApptDate,
        'appointment_time' => '14:30',
        'venue' => 'Barangay Session Hall',
        'verify_parties' => '1',
        'party_version' => PaanyayaPreparationService::partyVersion($preparations->parties($streamId)),
        'body_paragraph_1' => $customBodyText,
    ]);
    $dispatchAttempt = PaanyayaServiceDelivery::latestAttempt($db, $streamId, 1);
    $dispatchPrep = $preparations->intake($streamId, 1);
    $dispatchedServerId = (int) ($dispatchRes['json']['server_id'] ?? 0);
    $serverQueue = $dispatchedServerId > 0 ? (new PaanyayaServiceDelivery($db))->assignments($dispatchedServerId) : [];
    $inServerQueue = array_filter($serverQueue, fn ($row) => (int) ($row['complaint_id'] ?? 0) === $streamId);
    check(
        $dispatchRes['status'] === 200
        && !empty($dispatchRes['json']['success'])
        && !empty($dispatchPrep['ready_at'])
        && $dispatchAttempt !== null
        && $dispatchAttempt['outcome'] === null
        && !empty($inServerQueue),
        'Confirm & print automatically marks ready and dispatches Paanyaya to Summons Server Proof of Service queue'
    );

    // Direct Formal Complaint -> Stage 1 Mediation (bypasses Stage 0 Paanyaya)
    $staffCreatePage = request($base, $clerk, '/frontend/pages/complaints/complaint-create.php');
    $residentCreatePage = request($base, $filer, '/frontend/pages/complaints/complaint-create.php');
    check(
        $staffCreatePage['status'] === 200
        && str_contains($staffCreatePage['body'], 'id="filingTrackCard"')
        && str_contains($staffCreatePage['body'], 'name="filing_track"')
        && str_contains($staffCreatePage['body'], 'value="formal_mediation"')
        && $residentCreatePage['status'] === 200
        && !str_contains($residentCreatePage['body'], 'id="filingTrackCard"')
        && !str_contains($residentCreatePage['body'], 'name="filing_track"'),
        'Direct Formal Complaint (Mediation) filing track appears for staff only'
    );

    $resFormalBlocked = request($base, $filer, 'complaints/create.php', [
        'complaint_title' => "Resident Formal Spoof $token",
        'category_id' => 1,
        'case_type' => 'Civil',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_street' => 'Tumana Test St',
        'narrative' => 'Resident attempting to bypass LISO and Paanyaya via formal_mediation.',
        'respondent_resident_id' => $residents[1],
        'privacy_notice_acknowledged' => '1',
        'filing_track' => 'formal_mediation',
    ]);
    check(
        $resFormalBlocked['status'] === 403 && ($resFormalBlocked['json']['code'] ?? '') === 'FORMAL_MEDIATION_FORBIDDEN',
        'Residents cannot bypass screening/Paanyaya by spoofing formal_mediation'
    );

    $formalRes = request($base, $clerk, 'complaints/create.php', [
        'complaint_title' => "Direct Formal Complaint $token",
        'category_id' => 1,
        'case_type' => 'Civil',
        'incident_date' => date('Y-m-d', strtotime('-1 day')),
        'incident_time' => '09:30',
        'incident_street' => 'Tumana Test St',
        'narrative' => 'Complainant executed formal complaint (KP Form 7) directly for Punong Barangay Mediation.',
        'complainant_resident_id' => $residents[0],
        'respondent_resident_id' => $residents[1],
        'privacy_notice_acknowledged' => '1',
        'jurisdiction_screened' => '1',
        'duplicate_acknowledged' => '1',
        'filing_track' => 'formal_mediation',
    ]);
    $formalId = (int) ($formalRes['json']['complaint_id'] ?? 0);
    if ($formalId > 0) {
        $cleanup->trackComplaint($formalId);
    }
    $caseLookup->execute([$formalId]);
    $formalCases = $caseLookup->fetchAll();
    $complaintLookup->execute([$formalId]);
    $formalRow = $complaintLookup->fetch();
    $inPrepQueueIds = array_map(fn ($r) => (int) ($r['complaint_id'] ?? 0), $preparations->queue());
    check(
        $formalRes['status'] === 201
        && !empty($formalRes['json']['direct_formal_mediation'])
        && str_contains((string) ($formalRes['json']['redirect_url'] ?? ''), '&tab=mediation')
        && count($formalCases) === 1
        && ($formalCases[0]['case_status'] ?? '') === 'Mediation'
        && ($formalRow['status'] ?? '') === 'Mediation'
        && !PaanyayaPreparationService::requiresPreparation($db, $formalId)
        && !in_array($formalId, $inPrepQueueIds, true),
        'Direct Formal Complaint skips Paanyaya queue and dockets directly into Mediation (got ' . $formalRes['status'] . ': ' . ($formalRes['json']['message'] ?? $formalRes['body']) . ')'
    );
    expectKp7($base, $clerk, $formalId, true);
} catch (Throwable $exception) {
    fwrite(STDERR, file_get_contents($logPath));
    throw $exception;
}
