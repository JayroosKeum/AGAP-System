<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI access only.');
}

require_once __DIR__ . '/../backend/config/database.php';

$db = (new Database())->connect();
$protected = [
    'residents' => [
        'first_name' => 'name:v1:', 'middle_name' => 'name:v1:', 'last_name' => 'name:v1:', 'suffix' => 'name:v1:',
        'contact_no' => 'enc:v1:', 'email' => 'enc:v1:', 'address' => 'enc:v1:', 'house_street' => 'enc:v1:',
    ],
    'users' => [
        'first_name' => 'name:v1:', 'middle_name' => 'name:v1:', 'last_name' => 'name:v1:',
        'email' => 'enc:v1:', 'contact_no' => 'enc:v1:',
    ],
    'complaint_parties' => [
        'guardian_name' => 'enc:v1:', 'guardian_contact' => 'enc:v1:', 'guardian_address' => 'enc:v1:',
    ],
    'paanyayas' => [
        'complainant_name' => 'name:v1:', 'invitee_name' => 'name:v1:',
        'complainant_address' => 'enc:v1:', 'complainant_contact_no' => 'enc:v1:', 'complainant_email' => 'enc:v1:',
        'invitee_address' => 'enc:v1:', 'invitee_contact_no' => 'enc:v1:', 'invitee_email' => 'enc:v1:',
    ],
    'paanyaya_stages' => ['invitee_name' => 'name:v1:'],
    'paanyaya_sessions' => ['invitee_name' => 'name:v1:'],
    'summon_deliveries' => ['recipient_name' => 'name:v1:', 'service_address' => 'enc:v1:'],
];

$plaintextCounts = [];
$readMarkerCounts = [];
$failures = [];

foreach ($protected as $table => $columns) {
    $plaintextCounts[$table] = [];
    $columnNames = array_keys($columns);
    foreach ($columns as $column => $prefix) {
        $statement = $db->query(
            '/* pii:raw */ SELECT COUNT(*) FROM `' . $table . '`'
            . ' WHERE `' . $column . '` IS NOT NULL AND `' . $column . '` <> \'\''
            . ' AND `' . $column . '` NOT LIKE ' . $db->quote($prefix . '%')
        );
        $count = (int) $statement->fetchColumn();
        $plaintextCounts[$table][$column] = $count;
        if ($count !== 0) {
            $failures[] = $table . '.' . $column . ' has ' . $count . ' unencrypted value(s)';
        }
    }

    $rows = $db->query(
        'SELECT ' . implode(', ', array_map(static fn (string $column): string => '`' . $column . '`', $columnNames))
        . ' FROM `' . $table . '`'
    )->fetchAll(PDO::FETCH_ASSOC);
    $markerCount = 0;
    foreach ($rows as $row) {
        foreach ($row as $value) {
            if (is_string($value) && (str_contains($value, 'enc:v1:') || str_contains($value, 'name:v1:'))) {
                $markerCount++;
            }
        }
    }
    $readMarkerCounts[$table] = $markerCount;
    if ($markerCount !== 0) {
        $failures[] = $table . ' exposed ' . $markerCount . ' encryption marker(s) on an authorized read';
    }
}

// Prove that a normal application write is protected before reaching storage.
$futureWriteProtected = null;
$sample = $db->query("SELECT user_id, email FROM users WHERE email IS NOT NULL AND email <> '' LIMIT 1")
    ->fetch(PDO::FETCH_ASSOC);
if (is_array($sample)) {
    $db->beginTransaction();
    try {
        $update = $db->prepare('UPDATE users SET email = ? WHERE user_id = ?');
        $update->execute([(string) $sample['email'], (int) $sample['user_id']]);
        $raw = $db->prepare('/* pii:raw */ SELECT email FROM users WHERE user_id = ?');
        $raw->execute([(int) $sample['user_id']]);
        $stored = $raw->fetchColumn();
        $futureWriteProtected = is_string($stored) && str_starts_with($stored, 'enc:v1:');
    } finally {
        $db->rollBack();
    }
    if (!$futureWriteProtected) {
        $failures[] = 'A normal users.email write was not encrypted at the PDO boundary';
    }
}

$result = [
    'success' => $failures === [],
    'plaintext_counts' => $plaintextCounts,
    'authorized_read_marker_counts' => $readMarkerCounts,
    'future_write_protected' => $futureWriteProtected,
    'failures' => $failures,
];

echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($failures === [] ? 0 : 1);
