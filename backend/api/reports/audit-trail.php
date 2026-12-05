<?php

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../services/AuditService.php';
require_once __DIR__ . '/../../services/PiiCryptoService.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$db = (new Database())->connect();
agapRequireApiRoles(['Administrator', 'Super Administrator'], $db);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'System Audit Trail is strictly read-only; modifications are prohibited.']);
    exit;
}

function summarizeAuditState(?string $beforeJson, ?string $afterJson, ?string $ipAddress, string $moduleName): array
{
    $before = $beforeJson ? json_decode($beforeJson, true) : null;
    $after = $afterJson ? json_decode($afterJson, true) : null;
    $parts = [];

    $source = is_array($after) ? $after : (is_array($before) ? $before : null);
    if (is_array($source)) {
        foreach ($source as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            if (is_bool($v)) {
                $v = $v ? 'Yes' : 'No';
            } elseif (is_array($v)) {
                $v = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $label = ucwords(str_replace('_', ' ', (string) $k));
            $valStr = mb_substr((string) $v, 0, 90);
            $parts[] = "{$label}: {$valStr}";
            if (count($parts) >= 4) {
                break;
            }
        }
    }

    if (empty($parts) && $ipAddress) {
        $parts[] = "Module: {$moduleName} · IP: {$ipAddress}";
    } elseif ($ipAddress) {
        $parts[] = "IP: {$ipAddress}";
    }

    return [
        'summary' => !empty($parts) ? implode(' · ', $parts) : "Module: {$moduleName}",
        'before_parsed' => is_array($before) ? $before : ($beforeJson ?: null),
        'after_parsed' => is_array($after) ? $after : ($afterJson ?: null),
    ];
}

function formatAuditRoleDisplay(?string $rawRole): string
{
    $role = trim((string) $rawRole);
    if ($role === '') {
        return 'System';
    }
    if ($role === 'Lupon Member') {
        return 'Lupon / LISO';
    }
    return $role;
}

function csvSafeCell(string $value): string
{
    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

try {
    $roleFilter = trim((string) ($_GET['role'] ?? 'all'));
    $moduleFilter = trim((string) ($_GET['module'] ?? 'all'));
    $searchQuery = trim((string) ($_GET['q'] ?? ''));
    $dateFrom = trim((string) ($_GET['date_from'] ?? ''));
    $dateTo = trim((string) ($_GET['date_to'] ?? ''));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(10, min(100, (int) ($_GET['per_page'] ?? 25)));
    $format = strtolower(trim((string) ($_GET['format'] ?? 'json')));
    $verifyChain = !empty($_GET['verify_chain']);

    $where = [];
    $params = [];

    if ($roleFilter !== '' && strcasecmp($roleFilter, 'all') !== 0) {
        if (strcasecmp($roleFilter, 'System') === 0) {
            $where[] = "x.role_name = 'System'";
        } elseif (in_array($roleFilter, ['Lupon / LISO', 'Lupon Member', 'LISO'], true)) {
            $where[] = "x.role_name = 'Lupon Member'";
        } else {
            $where[] = 'x.role_name = ?';
            $params[] = $roleFilter;
        }
    }

    if ($moduleFilter !== '' && strcasecmp($moduleFilter, 'all') !== 0) {
        $where[] = 'x.module_name = ?';
        $params[] = $moduleFilter;
    }

    if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
        $where[] = 'x.audit_date >= ?';
        $params[] = $dateFrom . ' 00:00:00';
    }

    if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
        $where[] = 'x.audit_date <= ?';
        $params[] = $dateTo . ' 23:59:59';
    }

    $whereSql = !empty($where) ? ('WHERE ' . implode(' AND ', $where)) : '';
    $unifiedFrom = "
        FROM (
            SELECT
                CONCAT('AUD-', a.audit_id) AS display_id,
                a.audit_id AS sort_id,
                'audit' AS source_type,
                a.user_id,
                a.action,
                a.module_name,
                a.affected_record,
                a.before_state,
                a.after_state,
                a.ip_address,
                a.entry_hash,
                a.audit_date,
                u.first_name,
                u.middle_name,
                u.last_name,
                u.username,
                COALESCE(r.role_name, 'System') AS role_name,
                COALESCE(NULLIF(co.intake_reference, ''), co.complaint_number) AS complaint_ref,
                cs.case_number AS case_ref,
                NULL AS security_reference,
                NULL AS target_table,
                NULL AS source_label,
                NULL AS operation,
                NULL AS sql_state,
                NULL AS mysql_errno,
                NULL AS query_hash,
                NULL AS event_message
            FROM audit_trails a
            LEFT JOIN users u ON u.user_id = a.user_id
            LEFT JOIN roles r ON r.role_id = u.role_id
            LEFT JOIN complaints co ON a.module_name IN ('Complaints', 'Paanyaya') AND co.complaint_id = a.affected_record
            LEFT JOIN cases cs ON a.module_name IN ('Cases', 'Hearings', 'Mediation', 'Settlements', 'Arbitration', 'CFA', 'Pangkat') AND cs.case_id = a.affected_record

            UNION ALL

            SELECT
                CONCAT('SEC-', e.security_event_id) AS display_id,
                e.security_event_id AS sort_id,
                'security' AS source_type,
                NULL AS user_id,
                CONCAT('Blocked ', e.operation, ' attempt') AS action,
                'Database Security' AS module_name,
                NULL AS affected_record,
                NULL AS before_state,
                JSON_OBJECT(
                    'result', 'Blocked',
                    'source', e.source,
                    'operation', e.operation,
                    'target_table', e.target_table,
                    'record_reference', e.record_reference,
                    'database_account', e.database_account,
                    'source_host', e.source_host,
                    'sqlstate', e.sql_state,
                    'mysql_errno', e.mysql_errno,
                    'message', e.event_message,
                    'query_hash', e.query_hash
                ) AS after_state,
                e.source_host AS ip_address,
                NULL AS entry_hash,
                e.detected_at AS audit_date,
                NULL AS first_name,
                NULL AS middle_name,
                NULL AS last_name,
                e.database_account AS username,
                'System' AS role_name,
                NULL AS complaint_ref,
                NULL AS case_ref,
                COALESCE(NULLIF(e.record_reference, ''), e.target_table) AS security_reference,
                e.target_table,
                e.source AS source_label,
                e.operation,
                e.sql_state,
                e.mysql_errno,
                e.query_hash,
                e.event_message
            FROM database_security_events e
        ) x
    ";
    $baseSelect = "SELECT x.* {$unifiedFrom} {$whereSql} ORDER BY x.audit_date DESC, x.source_type DESC, x.sort_id DESC";

    $hydrateRow = static function (array $row): array {
        $first = trim((string) (PiiCryptoService::decryptField($row['first_name'] ?? null) ?? ''));
        $middle = trim((string) (PiiCryptoService::decryptField($row['middle_name'] ?? null) ?? ''));
        $last = trim((string) (PiiCryptoService::decryptField($row['last_name'] ?? null) ?? ''));
        $fullName = trim(implode(' ', array_filter([$first, $middle, ($last !== '-' ? $last : '')])));
        $isSecurityEvent = ($row['source_type'] ?? '') === 'security';
        $username = trim((string) ($row['username'] ?? ''));
        $actorName = $isSecurityEvent
            ? ($username !== '' ? ('Database account: ' . $username) : 'External database client')
            : ($fullName !== '' ? $fullName : ($username ?: 'System'));
        $roleLabel = formatAuditRoleDisplay($row['role_name'] ?? null);

        $affectedId = !empty($row['affected_record']) ? (int) $row['affected_record'] : null;
        $ref = trim((string) ($row['complaint_ref'] ?: ($row['case_ref'] ?: ($row['security_reference'] ?? ''))));
        if ($ref === '' && $affectedId !== null) {
            $ref = in_array($row['module_name'], ['Residents', 'Resident Anti-Spam'], true)
                ? sprintf('RES-TMN-%05d', $affectedId)
                : ('#' . $affectedId);
        }
        if ($ref === '') {
            $ref = '—';
        }

        $stateInfo = summarizeAuditState(
            $row['before_state'] ?? null,
            $row['after_state'] ?? null,
            $row['ip_address'] ?? null,
            (string) $row['module_name']
        );

        $ts = strtotime((string) $row['audit_date']);
        return [
            'audit_id' => (string) $row['display_id'],
            'audit_date' => (string) $row['audit_date'],
            'date_formatted' => $ts ? date('M j, Y', $ts) : (string) $row['audit_date'],
            'time_formatted' => $ts ? date('g:i A', $ts) : '',
            'role_name' => $roleLabel,
            'raw_role_name' => $row['role_name'] ?? 'System',
            'actor_name' => $actorName,
            'actor_username' => $isSecurityEvent ? '' : $username,
            'action' => (string) $row['action'],
            'module_name' => (string) $row['module_name'],
            'affected_record' => $affectedId,
            'reference' => $ref,
            'details' => $isSecurityEvent
                ? trim(sprintf(
                    '%s on %s · SQLSTATE %s%s · %s',
                    (string) ($row['operation'] ?? 'Mutation'),
                    (string) ($row['target_table'] ?? 'protected table'),
                    (string) ($row['sql_state'] ?? 'N/A'),
                    !empty($row['mysql_errno']) ? (' / ' . (int) $row['mysql_errno']) : '',
                    (string) ($row['event_message'] ?? 'Rejected by database policy')
                ))
                : $stateInfo['summary'],
            'before_state' => $stateInfo['before_parsed'],
            'after_state' => $stateInfo['after_parsed'],
            'ip_address' => (string) ($row['ip_address'] ?? ''),
            'has_hash' => !empty($row['entry_hash']),
            'source_type' => $isSecurityEvent ? 'security' : 'audit',
            'event_status' => $isSecurityEvent ? 'Blocked' : 'Recorded',
            'source_label' => (string) ($row['source_label'] ?? ''),
            'query_hash' => (string) ($row['query_hash'] ?? ''),
        ];
    };

    if ($format === 'csv') {
        $limit = 2000;
        $stmt = $db->prepare($baseSelect . " LIMIT {$limit}");
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="agap_system_audit_trail_' . date('Ymd_His') . '.csv"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Audit ID', 'Timestamp', 'Role', 'Actor', 'Module', 'Action', 'Ref #', 'Details', 'IP Address']);

        $needle = mb_strtolower($searchQuery);
        foreach ($rawRows as $raw) {
            $item = $hydrateRow($raw);
            if ($needle !== '') {
                $haystack = mb_strtolower($item['actor_name'] . ' ' . $item['actor_username'] . ' ' . $item['role_name'] . ' ' . $item['module_name'] . ' ' . $item['action'] . ' ' . $item['reference'] . ' ' . $item['details']);
                if (!str_contains($haystack, $needle)) {
                    continue;
                }
            }
            fputcsv($out, [
                (string) $item['audit_id'],
                csvSafeCell($item['audit_date']),
                csvSafeCell($item['role_name']),
                csvSafeCell($item['actor_name']),
                csvSafeCell($item['module_name']),
                csvSafeCell($item['action']),
                csvSafeCell($item['reference']),
                csvSafeCell($item['details']),
                csvSafeCell($item['ip_address']),
            ]);
        }
        fclose($out);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');

    $entries = [];
    $total = 0;

    if ($searchQuery !== '') {
        // Because actor PII names may be encrypted at rest, scan matching SQL window (up to 1,500 most recent) and filter after decryption.
        $stmt = $db->prepare($baseSelect . ' LIMIT 1500');
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $needle = mb_strtolower($searchQuery);
        $matched = [];
        foreach ($rawRows as $raw) {
            $item = $hydrateRow($raw);
            $haystack = mb_strtolower(implode(' ', [
                $item['actor_name'],
                $item['actor_username'],
                $item['role_name'],
                $item['module_name'],
                $item['action'],
                $item['reference'],
                $item['details'],
                $item['ip_address'],
            ]));
            if (str_contains($haystack, $needle)) {
                $matched[] = $item;
            }
        }
        $total = count($matched);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $entries = array_slice($matched, ($page - 1) * $perPage, $perPage);
    } else {
        $countSql = "SELECT COUNT(*) {$unifiedFrom} {$whereSql}";
        $cStmt = $db->prepare($countSql);
        $cStmt->execute($params);
        $total = (int) ($cStmt ? $cStmt->fetchColumn() : 0);
        $totalPages = max(1, (int) ceil($total / $perPage));
        $page = min($page, $totalPages);
        $offset = ($page - 1) * $perPage;

        $stmt = $db->prepare($baseSelect . " LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($params);
        $rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rawRows as $raw) {
            $entries[] = $hydrateRow($raw);
        }
    }

    $modules = $db->query("SELECT module_name FROM (SELECT DISTINCT module_name FROM audit_trails UNION SELECT 'Database Security') modules ORDER BY module_name ASC")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $totalAuditCount = (int) $db->query('SELECT COUNT(*) FROM audit_trails')->fetchColumn();
    $securityEventCount = (int) $db->query('SELECT COUNT(*) FROM database_security_events')->fetchColumn();
    $totalAllCount = $totalAuditCount + $securityEventCount;

    $payload = [
        'success' => true,
        'entries' => $entries,
        'pagination' => [
            'current_page' => $page,
            'per_page' => $perPage,
            'total_records' => $total,
            'total_pages' => max(1, (int) ceil($total / $perPage)),
            'total_all_logs' => $totalAllCount,
        ],
        'facets' => [
            'modules' => $modules,
            'roles' => ['Resident', 'BPSO', 'Lupon / LISO', 'Lupon Clerk', 'Summons Server', 'Administrator', 'Super Administrator', 'System'],
        ],
        'security_summary' => [
            'blocked_attempts' => $securityEventCount,
            'module' => 'Database Security',
        ],
    ];

    if ($verifyChain) {
        $payload['chain_integrity'] = (new AuditService($db))->verifyChain();
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
} catch (Throwable $e) {
    error_log('audit-trail GET error: ' . $e->getMessage());
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Unable to load System Audit Trail logs right now.']);
    exit;
}
