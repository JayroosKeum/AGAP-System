<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/DatabaseSecurityEventService.php';

$db = (new Database())->connect();
$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $passed++;
    fwrite(STDOUT, "PASS: {$message}\n");
};

try {
    $tableExists = (bool) $db->query("SHOW TABLES LIKE 'database_security_events'")->fetchColumn();
    $assert($tableExists, 'database_security_events exists');

    $db->beginTransaction();
    $service = new DatabaseSecurityEventService($db);
    $event = [
        'result' => 'blocked',
        'detected_at' => '2026-12-05T14:30:00+08:00',
        'source' => 'AUTOMATED_TEST',
        'database_account' => 'security-test@localhost',
        'source_host' => '127.0.0.1',
        'operation' => 'DELETE',
        'target_table' => 'complaints',
        'record_reference' => 'TEST-1',
        'sqlstate' => '45000',
        'mysql_errno' => 1644,
        'message' => 'Hard deletion is prohibited.',
        'external_event_id' => 'database-security-events-test',
        'sql_text' => 'DELETE FROM complaints WHERE complaint_id = 1',
    ];
    $assert($service->record($event), 'normalized blocked event is inserted');
    $assert(!$service->record($event), 'duplicate event is ignored idempotently');

    $row = $db->query("SELECT * FROM database_security_events WHERE source = 'AUTOMATED_TEST' ORDER BY security_event_id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $assert(is_array($row), 'stored security event can be read');
    $assert(($row['operation'] ?? null) === 'DELETE' && ($row['target_table'] ?? null) === 'complaints', 'operation and protected table are normalized');
    $assert(($row['query_hash'] ?? null) === hash('sha256', $event['sql_text']), 'raw SQL is retained only as a SHA-256 hash');
    $assert(!str_contains((string) ($row['metadata_json'] ?? ''), 'DELETE FROM'), 'raw SQL is absent from stored metadata');

    foreach (['UPDATE', 'DELETE'] as $operation) {
        try {
            if ($operation === 'UPDATE') {
                $db->exec('UPDATE database_security_events SET event_message = event_message WHERE security_event_id = ' . (int) $row['security_event_id']);
            } else {
                $db->exec('DELETE FROM database_security_events WHERE security_event_id = ' . (int) $row['security_event_id']);
            }
            $assert(false, "{$operation} must be blocked");
        } catch (PDOException $e) {
            $assert(
                in_array((string) ($e->errorInfo[0] ?? $e->getCode()), ['45000', '42000'], true),
                "{$operation} on database_security_events is blocked"
            );
        }
    }

    $db->rollBack();
    fwrite(STDOUT, "Database security event checks: {$passed} passed.\n");
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
