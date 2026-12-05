<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

$db = (new Database())->connect();
$currentAccount = strtolower((string) $db->query('SELECT CURRENT_USER()')->fetchColumn());
$grants = $db->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN);
$grantText = implode("\n", $grants);
$isRoot = str_contains($currentAccount, 'root@');
$passed = 0;
$assert = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
    fwrite(STDOUT, "PASS: {$message}\n");
};

$requiredTriggers = [
    'trg_complaints_no_delete' => ['complaints', 'DELETE'],
    'trg_cases_no_delete' => ['cases', 'DELETE'],
    'trg_audit_trails_no_update' => ['audit_trails', 'UPDATE'],
    'trg_audit_trails_no_delete' => ['audit_trails', 'DELETE'],
    'trg_database_security_events_no_update' => ['database_security_events', 'UPDATE'],
    'trg_database_security_events_no_delete' => ['database_security_events', 'DELETE'],
];
$rows = $db->query(
    "SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, EVENT_MANIPULATION, ACTION_TIMING
     FROM information_schema.TRIGGERS
     WHERE TRIGGER_SCHEMA = DATABASE()"
)->fetchAll(PDO::FETCH_ASSOC);
$triggerMap = [];
foreach ($rows as $row) {
    $triggerMap[(string) $row['TRIGGER_NAME']] = $row;
}
if ($isRoot || $triggerMap !== []) {
    foreach ($requiredTriggers as $name => [$table, $event]) {
        $row = $triggerMap[$name] ?? null;
        $assert(
            $row !== null
            && $row['EVENT_OBJECT_TABLE'] === $table
            && $row['EVENT_MANIPULATION'] === $event
            && $row['ACTION_TIMING'] === 'BEFORE',
            "{$name} is an active BEFORE {$event} trigger on {$table}"
        );
    }
} else {
    $assert(preg_match('/\bTRIGGER\b/i', $grantText) !== 1, 'runtime account cannot inspect or modify trigger definitions');
}

$targets = [
    ['complaints', 'complaint_id', 'DELETE'],
    ['cases', 'case_id', 'DELETE'],
    ['audit_trails', 'audit_id', 'DELETE'],
    ['audit_trails', 'audit_id', 'UPDATE'],
];
foreach ($targets as [$table, $primaryKey, $operation]) {
    $id = $db->query("SELECT {$primaryKey} FROM {$table} ORDER BY {$primaryKey} LIMIT 1")->fetchColumn();
    $assert($id !== false, "{$table} contains a record for the non-destructive rejection check");
    try {
        if ($operation === 'DELETE') {
            $stmt = $db->prepare("DELETE FROM {$table} WHERE {$primaryKey} = ?");
        } else {
            $stmt = $db->prepare("UPDATE {$table} SET action = action WHERE {$primaryKey} = ?");
        }
        $stmt->execute([(int) $id]);
        $assert(false, "{$operation} on {$table} must be rejected");
    } catch (PDOException $e) {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $assert(
            in_array($sqlState, ['45000', '42000'], true),
            "{$operation} on {$table} is blocked by the trigger or runtime privilege boundary"
        );
        fwrite(STDOUT, "  SQLSTATE {$sqlState}: mutation rejected; record {$id} remains unchanged.\n");
    }
}

if (!$isRoot) {
    $database = preg_quote((string) $db->query('SELECT DATABASE()')->fetchColumn(), '/');
    $assert(preg_match('/\bDROP\b/i', $grantText) !== 1, 'runtime account has no DROP privilege');
    $databaseWidePrivileges = '';
    foreach ($grants as $grant) {
        if (preg_match('/^GRANT\s+(.+?)\s+ON\s+`?' . $database . '`?\.\*/i', (string) $grant, $match) === 1) {
            $databaseWidePrivileges .= ',' . $match[1];
        }
    }
    $assert(
        preg_match('/\bDELETE\b/i', $databaseWidePrivileges) !== 1,
        'runtime account has no database-wide DELETE privilege'
    );
    $assert(
        preg_match('/\b(ALTER|INDEX)\b/i', $databaseWidePrivileges) !== 1,
        'runtime account has no database-wide ALTER or INDEX privilege on core tables'
    );
}

fwrite(STDOUT, "Database immutability checks: {$passed} passed.\n");
