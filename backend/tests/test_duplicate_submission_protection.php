<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/IdempotencyService.php';
require_once __DIR__ . '/../models/Resident.php';

function assertDup(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    echo "PASS: {$msg}\n";
}

function dupHttpCall(string $base, array $actor, string $route, array $postData, array $headers = []): array
{
    $cookie = 'PHPSESSID=' . $actor['id'];
    $hdrs = array_merge([
        "Cookie: {$cookie}",
        'Accept: application/json',
        'X-CSRF-Token: ' . $actor['csrf_token'],
        'Content-Type: application/x-www-form-urlencoded',
    ], $headers);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $hdrs) . "\r\n",
            'content' => http_build_query($postData),
            'ignore_errors' => true,
            'timeout' => 15,
        ],
    ]);
    $raw = file_get_contents($base . '/backend/api/' . $route, false, $ctx);
    $statusLine = $http_response_header[0] ?? '';
    $status = (int) (explode(' ', $statusLine)[1] ?? 0);
    return ['status' => $status, 'body' => $raw, 'json' => json_decode((string) $raw, true)];
}

$db = (new Database())->connect();
$token = 'dup-' . bin2hex(random_bytes(5));
$sessDir = sys_get_temp_dir() . '/agap-dup-sess-' . $token;
mkdir($sessDir, 0770, true);
ini_set('session.save_path', $sessDir);
$sid = 'sid-' . $token;
session_id($sid);
session_start();
$root = dirname(__DIR__, 2);
$process = null;
$createdUserIds = [];
$createdResidentIds = [];
$createdComplaintIds = [];

try {
    $roles = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
    $clerkRoleId = (int) ($roles['Lupon Clerk'] ?? 2);
    $uname = 'clerk_' . $token;
    $db->prepare("INSERT INTO users (first_name, last_name, username, email, password_hash, role_id, status) VALUES ('Test', 'Clerk', ?, ?, ?, ?, 'Active')")
        ->execute([$uname, "{$uname}@agap.test", password_hash($token, PASSWORD_DEFAULT), $clerkRoleId]);
    $clerkUid = (int) $db->lastInsertId();
    $createdUserIds[] = $clerkUid;

    $actor = [
        'user_id' => $clerkUid,
        'role_id' => $clerkRoleId,
        'role_name' => 'Lupon Clerk',
        'csrf_token' => bin2hex(random_bytes(24)),
        'id' => $sid,
    ];
    $_SESSION = array_diff_key($actor, ['id' => true]);
    session_write_close();

    // 1. Unit test IdempotencyService client key replay & payload window suppression
    $calls = 0;
    $_SERVER['HTTP_X_AGAP_IDEMPOTENCY_KEY'] = 'key-' . $token;
    $cb = static function () use (&$calls): array {
        $calls++;
        return ['success' => true, 'id' => 999];
    };
    $r1 = IdempotencyService::run($db, 'unit_test_' . $token, 999999, ['a' => '1'], $cb);
    $r2 = IdempotencyService::run($db, 'unit_test_' . $token, 999999, ['a' => '1'], $cb);
    assertDup($calls === 1 && empty($r1['idempotent_replay']) && !empty($r2['idempotent_replay']) && ($r2['id'] ?? 0) === 999, 'IdempotencyService replays identical X-Agap-Idempotency-Key without re-running callback');

    unset($_SERVER['HTTP_X_AGAP_IDEMPOTENCY_KEY']);
    $pCalls = 0;
    $pCb = static function () use (&$pCalls): array {
        $pCalls++;
        return ['success' => true, 'created_id' => 100 + $pCalls];
    };
    $p1 = IdempotencyService::run($db, 'unit_pay_' . $token, 999998, ['name' => 'Same Name'], $pCb, ['lock_payload' => true, 'window_seconds' => 6]);
    $p2 = IdempotencyService::run($db, 'unit_pay_' . $token, 999998, ['name' => 'Same Name'], $pCb, ['lock_payload' => true, 'window_seconds' => 6]);
    $p3 = IdempotencyService::run($db, 'unit_pay_' . $token, 999998, ['name' => 'Different Name'], $pCb, ['lock_payload' => true, 'window_seconds' => 6]);
    assertDup($pCalls === 2 && !empty($p2['duplicate_suppressed']) && ($p2['created_id'] ?? 0) === 101 && ($p3['created_id'] ?? 0) === 102, 'IdempotencyService suppresses identical rapid payload while allowing distinct payload');

    // 2. HTTP E2E check against complaints/create.php and residents/create.php
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $addr = stream_socket_get_name($sock, false);
    fclose($sock);
    $cmd = sprintf('php -d session.save_path=%s -S %s -t %s', escapeshellarg($sessDir), escapeshellarg($addr), escapeshellarg($root));
    $process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    usleep(500000);
    $base = 'http://' . $addr;

    $catId = (int) $db->query('SELECT category_id FROM complaint_categories LIMIT 1')->fetchColumn();
    $resModel = new Resident($db);
    $compId = (int) $resModel->create(['first_name' => 'Ana', 'last_name' => 'Santos' . substr($token, 0, 5), 'contact_no' => '09175551111', 'address' => '10 Mabini St., Barangay Tumana, Marikina City', 'purok' => 'Purok 1']);
    $respId = (int) $resModel->create(['first_name' => 'Ben', 'last_name' => 'Reyes' . substr($token, 0, 5), 'contact_no' => '09175552222', 'address' => '20 Rizal St., Barangay Tumana, Marikina City', 'purok' => 'Purok 2']);
    $createdResidentIds[] = $compId;
    $createdResidentIds[] = $respId;

    $payload = [
        'category_id' => $catId,
        'case_type' => 'Civil',
        'complaint_title' => 'Rapid Double Submit Test ' . $token,
        'incident_date' => date('Y-m-d'),
        'incident_street' => '10 Mabini St.',
        'incident_purok' => 'Purok 1',
        'narrative' => 'Testing backend idempotency guard for rapid double click submissions.',
        'complainant_resident_id' => $compId,
        'respondent_resident_id' => $respId,
        'jurisdiction_screened' => '1',
        'duplicate_acknowledged' => '1',
        'privacy_notice_acknowledged' => '1',
    ];
    $idemHeader = 'X-Agap-Idempotency-Key: http-' . $token;
    $h1 = dupHttpCall($base, $actor, 'complaints/create.php?format=json', $payload, [$idemHeader]);
    $h2 = dupHttpCall($base, $actor, 'complaints/create.php?format=json', $payload, [$idemHeader]);
    $cid1 = (int) ($h1['json']['complaint_id'] ?? 0);
    $cid2 = (int) ($h2['json']['complaint_id'] ?? 0);
    if ($cid1 > 0) $createdComplaintIds[] = $cid1;
    if ($cid2 > 0 && $cid2 !== $cid1) $createdComplaintIds[] = $cid2;
    assertDup($h1['status'] === 201 && $cid1 > 0 && $cid1 === $cid2 && !empty($h2['json']['idempotent_replay']), 'Duplicate HTTP POST to complaints/create.php returns same complaint_id without creating duplicate row (h1=' . $h1['status'] . ' ' . substr((string) $h1['body'], 0, 220) . ', h2=' . $h2['status'] . ')');

    // Second submission WITHOUT idempotency header (rapid native retry with identical payload within 6s)
    $h3 = dupHttpCall($base, $actor, 'complaints/create.php?format=json', $payload);
    $cid3 = (int) ($h3['json']['complaint_id'] ?? 0);
    if ($cid3 > 0 && !in_array($cid3, $createdComplaintIds, true)) $createdComplaintIds[] = $cid3;
    assertDup($cid3 === $cid1 && !empty($h3['json']['duplicate_suppressed']), 'Rapid identical payload to complaints/create.php within window suppresses duplicate creation');

    // Distinct resident creation still succeeds cleanly
    $rHttp1 = dupHttpCall($base, $actor, 'residents/create.php?format=json', [
        'first_name' => 'Carlo', 'last_name' => 'Lim', 'contact_no' => '09178881111',
        'address' => '12 Pine St., Barangay Tumana, Marikina City', 'purok' => 'Purok 3', 'is_tenant' => '0',
    ]);
    $rHttp2 = dupHttpCall($base, $actor, 'residents/create.php?format=json', [
        'first_name' => 'Carlo', 'last_name' => 'Lim', 'contact_no' => '09178881111',
        'address' => '12 Pine St., Barangay Tumana, Marikina City', 'purok' => 'Purok 3', 'is_tenant' => '0',
    ]);
    $rid1 = (int) ($rHttp1['json']['id'] ?? 0);
    $rid2 = (int) ($rHttp2['json']['id'] ?? 0);
    if ($rid1 > 0) $createdResidentIds[] = $rid1;
    if ($rid2 > 0 && $rid2 !== $rid1) $createdResidentIds[] = $rid2;
    assertDup($rHttp1['status'] === 201 && $rid1 > 0 && $rid1 === $rid2 && !empty($rHttp2['json']['duplicate_suppressed']), 'Rapid duplicate POST to residents/create.php suppresses duplicate resident insert (r1=' . $rHttp1['status'] . ' ' . substr((string) $rHttp1['body'], 0, 220) . ', r2=' . $rHttp2['status'] . ')');

    echo "\nALL DUPLICATE SUBMISSION PROTECTION TESTS PASSED.\n";
} finally {
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if ($createdComplaintIds !== []) {
        $in = implode(',', array_map('intval', $createdComplaintIds));
        $db->exec("DELETE FROM complaint_routing_logs WHERE complaint_id IN ({$in})");
        $db->exec("DELETE FROM complaint_parties WHERE complaint_id IN ({$in})");
        $db->exec("DELETE FROM complaint_intake_screenings WHERE complaint_id IN ({$in})");
        $db->exec("DELETE FROM incident_locations WHERE complaint_id IN ({$in})");
        $db->exec("DELETE FROM complaints WHERE complaint_id IN ({$in})");
    }
    if ($createdUserIds !== []) {
        $in = implode(',', array_map('intval', $createdUserIds));
        $db->exec("DELETE FROM notifications WHERE user_id IN ({$in})");
        $db->exec("DELETE FROM users WHERE user_id IN ({$in})");
    }
    if ($createdResidentIds !== []) {
        $in = implode(',', array_map('intval', $createdResidentIds));
        $db->exec("DELETE FROM residents WHERE resident_id IN ({$in})");
    }
    foreach (glob($sessDir . '/*') ?: [] as $f) @unlink($f);
    @rmdir($sessDir);
}
