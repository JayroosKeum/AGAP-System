<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/DatabaseSecurityEventService.php';

if (($argv[1] ?? '') === 'child') {
    $db = (new Database())->connect();
    $admin = $db->query(
        "SELECT u.user_id, u.role_id, u.username, r.role_name
         FROM users u
         JOIN roles r ON r.role_id = u.role_id
         WHERE r.role_name IN ('Administrator', 'Super Administrator')
           AND u.status = 'Active'
         ORDER BY u.user_id
         LIMIT 1"
    )->fetch(PDO::FETCH_ASSOC);
    if (!$admin) {
        fwrite(STDERR, "No active administrator is available for the API integration test.\n");
        exit(2);
    }

    session_id('agap-security-api-' . bin2hex(random_bytes(8)));
    session_start();
    $_SESSION['user_id'] = (int) $admin['user_id'];
    $_SESSION['role_id'] = (int) $admin['role_id'];
    $_SESSION['role_name'] = (string) $admin['role_name'];
    $_SESSION['username'] = (string) $admin['username'];
    session_write_close();

    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['SCRIPT_NAME'] = '/AGAP/backend/api/reports/audit-trail.php';
    $_GET = [
        'role' => 'System',
        'module' => 'Database Security',
        'page' => '1',
        'per_page' => '25',
    ];
    require __DIR__ . '/../api/reports/audit-trail.php';
    exit;
}

$service = new DatabaseSecurityEventService();
$service->record([
    'result' => 'blocked',
    'detected_at' => '2026-12-05T15:00:00+08:00',
    'source' => 'LOCAL_VERIFICATION',
    'database_account' => 'agap_app@localhost',
    'source_host' => '127.0.0.1',
    'operation' => 'DELETE',
    'target_table' => 'complaints',
    'record_reference' => 'VERIFICATION',
    'sqlstate' => '42000',
    'mysql_errno' => 1142,
    'message' => 'DELETE was rejected by the AGAP runtime privilege boundary.',
    'external_event_id' => 'agap-database-security-api-verification-v1',
]);

$process = proc_open(
    [PHP_BINARY, __FILE__, 'child'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    dirname(__DIR__, 2)
);
if (!is_resource($process)) {
    fwrite(STDERR, "FAIL: Unable to launch audit API child process.\n");
    exit(1);
}
$stdout = stream_get_contents($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$exitCode = proc_close($process);
if ($exitCode !== 0) {
    fwrite(STDERR, "FAIL: Audit API child failed ({$exitCode}): {$stderr}\n");
    exit(1);
}

try {
    $payload = json_decode((string) $stdout, true, 64, JSON_THROW_ON_ERROR);
    if (empty($payload['success'])) {
        throw new RuntimeException('Audit API did not report success.');
    }
    if ((int) ($payload['security_summary']['blocked_attempts'] ?? 0) < 1) {
        throw new RuntimeException('Blocked attempt count is missing.');
    }
    $entries = $payload['entries'] ?? [];
    $match = null;
    foreach ($entries as $entry) {
        if (($entry['source_type'] ?? '') === 'security' && ($entry['reference'] ?? '') === 'VERIFICATION') {
            $match = $entry;
            break;
        }
    }
    if (!is_array($match)) {
        throw new RuntimeException('Database Security entry was not returned by the Admin Audit Trail API.');
    }
    if (($match['event_status'] ?? '') !== 'Blocked' || !str_contains((string) ($match['details'] ?? ''), 'complaints')) {
        throw new RuntimeException('Security entry is missing its blocked status or protected table.');
    }
    fwrite(STDOUT, "PASS: Admin Audit Trail API returns blocked database security events.\n");
    fwrite(STDOUT, "PASS: Database Security filtering, summary count, and normalized details are present.\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
