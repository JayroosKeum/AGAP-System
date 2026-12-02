<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Setting.php';
require_once __DIR__ . '/AuditService.php';
require_once __DIR__ . '/BlockOptions.php';
require_once __DIR__ . '/ComplaintClassificationService.php';
require_once __DIR__ . '/PiiCryptoService.php';

/**
 * Manages persistent offline replay idempotency keys, offline sync telemetry,
 * Admin offline policy settings, and role-scoped reference preloading for IndexedDB.
 */
final class OfflineSyncService
{
    private static bool $schemaEnsured = false;

    public static function ensureSchema(PDO $db): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        try {
            $db->exec(
                "CREATE TABLE IF NOT EXISTS sync_idempotency_keys (
                    id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    scope VARCHAR(80) NOT NULL,
                    user_id INT NOT NULL,
                    client_key VARCHAR(96) NOT NULL,
                    response_json LONGTEXT NOT NULL,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    expires_at DATETIME NOT NULL,
                    UNIQUE KEY uq_sync_idem (scope, user_id, client_key),
                    KEY idx_sync_idem_exp (expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $db->exec(
                "CREATE TABLE IF NOT EXISTS offline_sync_events (
                    event_id BIGINT AUTO_INCREMENT PRIMARY KEY,
                    user_id INT NOT NULL,
                    actor_name VARCHAR(150) NOT NULL,
                    role_name VARCHAR(80) NOT NULL,
                    client_key VARCHAR(96) NULL,
                    module VARCHAR(80) NOT NULL,
                    endpoint VARCHAR(180) NOT NULL,
                    summary VARCHAR(255) NOT NULL,
                    captured_offline_at DATETIME NULL,
                    synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    delay_seconds INT NOT NULL DEFAULT 0,
                    status ENUM('synced','replayed','failed') NOT NULL DEFAULT 'synced',
                    http_status SMALLINT NOT NULL DEFAULT 200,
                    error_message VARCHAR(255) NULL,
                    KEY idx_offline_sync_time (synced_at),
                    KEY idx_offline_sync_user (user_id, synced_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            self::$schemaEnsured = true;
        } catch (Throwable $e) {
            error_log('OfflineSyncService::ensureSchema error: ' . $e->getMessage());
        }
    }

    /**
     * @return array{offline_sync_enabled: bool, offline_queue_retention_hours: int, offline_clear_cache_on_logout: bool}
     */
    public static function getPolicy(?PDO $db = null): array
    {
        $conn = $db ?? (new Database())->connect();
        $enabled = (string) Setting::getSetting('offline_sync_enabled', '1', $conn) !== '0';
        $retention = (int) Setting::getSetting('offline_queue_retention_hours', '168', $conn);
        if ($retention < 24) {
            $retention = 24;
        } elseif ($retention > 720) {
            $retention = 720;
        }
        $clearOnLogout = (string) Setting::getSetting('offline_clear_cache_on_logout', '1', $conn) !== '0';

        return [
            'offline_sync_enabled' => $enabled,
            'offline_queue_retention_hours' => $retention,
            'offline_clear_cache_on_logout' => $clearOnLogout,
        ];
    }

    public static function lookupIdempotencyKey(PDO $db, string $scope, int $userId, string $clientKey): ?array
    {
        if ($clientKey === '') {
            return null;
        }
        self::ensureSchema($db);
        try {
            $stmt = $db->prepare(
                'SELECT response_json
                 FROM sync_idempotency_keys
                 WHERE scope = ? AND user_id = ? AND client_key = ? AND expires_at > NOW()
                 LIMIT 1'
            );
            $stmt->execute([$scope, $userId, $clientKey]);
            $raw = $stmt->fetchColumn();
            if (is_string($raw) && $raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        } catch (Throwable $e) {
            error_log('OfflineSyncService::lookupIdempotencyKey warning: ' . $e->getMessage());
        }
        return null;
    }

    public static function storeIdempotencyKey(PDO $db, string $scope, int $userId, string $clientKey, array $result): void
    {
        if ($clientKey === '') {
            return;
        }
        self::ensureSchema($db);
        try {
            $policy = self::getPolicy($db);
            $ttlHours = $policy['offline_queue_retention_hours'];
            $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($encoded)) {
                return;
            }
            $stmt = $db->prepare(
                'INSERT INTO sync_idempotency_keys (scope, user_id, client_key, response_json, created_at, expires_at)
                 VALUES (?, ?, ?, ?, NOW(), DATE_ADD(NOW(), INTERVAL ? HOUR))
                 ON DUPLICATE KEY UPDATE response_json = VALUES(response_json), expires_at = VALUES(expires_at)'
            );
            $stmt->execute([$scope, $userId, $clientKey, $encoded, $ttlHours]);

            // Opportunistically prune stale expired keys
            if (random_int(1, 20) === 1) {
                $db->exec('DELETE FROM sync_idempotency_keys WHERE expires_at < NOW() LIMIT 200');
            }
        } catch (Throwable $e) {
            error_log('OfflineSyncService::storeIdempotencyKey warning: ' . $e->getMessage());
        }
    }

    /**
     * Records an offline-queued action replay outcome in DB telemetry and the append-only audit trail.
     *
     * @param array<string, mixed> $input
     */
    public static function recordEvent(PDO $db, int $userId, string $actorName, string $roleName, array $input): array
    {
        self::ensureSchema($db);

        $clientKey = preg_replace('/[^a-zA-Z0-9._:-]/', '', trim((string) ($input['client_key'] ?? ''))) ?: null;
        $module = mb_substr(trim((string) ($input['module'] ?? 'Offline Sync')) ?: 'Offline Sync', 0, 80);
        $endpoint = mb_substr(trim((string) ($input['endpoint'] ?? '')) ?: 'unknown', 0, 180);
        $summary = mb_substr(trim((string) ($input['summary'] ?? 'Offline action replayed')) ?: 'Offline action replayed', 0, 255);
        $rawStatus = strtolower(trim((string) ($input['status'] ?? 'synced')));
        $status = in_array($rawStatus, ['synced', 'replayed', 'failed'], true) ? $rawStatus : 'synced';
        $httpStatus = max(0, min(599, (int) ($input['http_status'] ?? 200)));
        $errMsg = trim((string) ($input['error_message'] ?? ''));
        $errMsg = $errMsg !== '' ? mb_substr($errMsg, 0, 255) : null;

        $capturedSql = null;
        $delaySeconds = 0;
        $rawCaptured = trim((string) ($input['captured_offline_at'] ?? ''));
        if ($rawCaptured !== '') {
            try {
                $capDt = new DateTimeImmutable($rawCaptured);
                $capLocal = $capDt->setTimezone(new DateTimeZone('Asia/Manila'));
                $capturedSql = $capLocal->format('Y-m-d H:i:s');
                $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
                $delaySeconds = max(0, $now->getTimestamp() - $capLocal->getTimestamp());
            } catch (Throwable) {
                $capturedSql = null;
            }
        }

        $stmt = $db->prepare(
            'INSERT INTO offline_sync_events
                (user_id, actor_name, role_name, client_key, module, endpoint, summary, captured_offline_at, synced_at, delay_seconds, status, http_status, error_message)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            mb_substr($actorName !== '' ? $actorName : 'User #' . $userId, 0, 150),
            mb_substr($roleName !== '' ? $roleName : 'Staff', 0, 80),
            $clientKey,
            $module,
            $endpoint,
            $summary,
            $capturedSql,
            $delaySeconds,
            $status,
            $httpStatus,
            $errMsg,
        ]);
        $eventId = (int) $db->lastInsertId();

        try {
            $action = $status === 'failed' ? 'Offline Sync Replay Failed' : 'Synced Offline Action';
            (new AuditService($db))->log($userId, $action, 'Offline Sync', $eventId, [
                'module' => $module,
                'endpoint' => $endpoint,
                'client_key' => $clientKey,
                'captured_offline_at' => $capturedSql,
                'delay_seconds' => $delaySeconds,
                'status' => $status,
                'http_status' => $httpStatus,
            ]);
        } catch (Throwable $e) {
            error_log('OfflineSyncService audit log warning: ' . $e->getMessage());
        }

        return [
            'success' => true,
            'event_id' => $eventId,
            'delay_seconds' => $delaySeconds,
        ];
    }

    public static function getRecentEvents(PDO $db, int $limit = 50, string $filter = 'all'): array
    {
        self::ensureSchema($db);
        $limit = max(1, min(200, $limit));

        $where = '1 = 1';
        if ($filter === 'failed') {
            $where = "status = 'failed'";
        } elseif ($filter === 'delayed') {
            $where = 'delay_seconds >= 60';
        }

        $stmt = $db->prepare(
            "SELECT event_id, user_id, actor_name, role_name, client_key, module, endpoint, summary,
                    captured_offline_at, synced_at, delay_seconds, status, http_status, error_message
             FROM offline_sync_events
             WHERE {$where}
             ORDER BY synced_at DESC, event_id DESC
             LIMIT {$limit}"
        );
        $stmt->execute();
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $sumStmt = $db->query(
            "SELECT
                COUNT(*) AS total_events,
                SUM(CASE WHEN synced_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND status IN ('synced','replayed') THEN 1 ELSE 0 END) AS synced_24h,
                SUM(CASE WHEN synced_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND status = 'failed' THEN 1 ELSE 0 END) AS failed_24h,
                COALESCE(ROUND(AVG(CASE WHEN status IN ('synced','replayed') THEN delay_seconds END)), 0) AS avg_delay_sec
             FROM offline_sync_events"
        );
        $sumRow = $sumStmt ? ($sumStmt->fetch(PDO::FETCH_ASSOC) ?: []) : [];

        return [
            'events' => $events,
            'summary' => [
                'total_events' => (int) ($sumRow['total_events'] ?? 0),
                'synced_24h' => (int) ($sumRow['synced_24h'] ?? 0),
                'failed_24h' => (int) ($sumRow['failed_24h'] ?? 0),
                'avg_delay_sec' => (int) ($sumRow['avg_delay_sec'] ?? 0),
            ],
        ];
    }

    /**
     * Builds a role-scoped offline reference snapshot for browser IndexedDB caching.
     */
    public static function buildPreloadSnapshot(PDO $db, int $userId, int $roleId, string $roleName): array
    {
        $categories = [];
        try {
            $categories = ComplaintClassificationService::getCategories($db);
        } catch (Throwable) {
            $categories = [];
        }

        $isResident = ($roleName === 'Resident' || $roleId === 5);
        $isStaffIntake = in_array($roleId, [1, 2], true)
            || in_array($roleName, ['Administrator', 'Super Administrator', 'Lupon Clerk', 'BPSO', 'Barangay Secretary', 'Secretary', 'Lupon Member'], true);

        $residents = [];
        if ($isStaffIntake) {
            try {
                $rStmt = $db->query(
                    'SELECT resident_id, first_name, middle_name, last_name, suffix, purok, address, is_tenant
                     FROM residents
                     ORDER BY resident_id DESC
                     LIMIT 150'
                );
                $residents = PiiCryptoService::decryptPayload($rStmt ? ($rStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : []);
            } catch (Throwable) {
                $residents = [];
            }
        }

        $complaints = [];
        try {
            if ($isResident) {
                $cStmt = $db->prepare(
                    'SELECT complaint_id, intake_reference, complaint_number, complaint_title, status, bpso_status, screening_decision, incident_purok, created_at
                     FROM complaints
                     WHERE submitted_by = ? AND deleted_at IS NULL
                     ORDER BY updated_at DESC
                     LIMIT 50'
                );
                $cStmt->execute([$userId]);
                $complaints = $cStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } elseif ($roleId === 4 || $roleName === 'Summons Server') {
                $cStmt = $db->prepare(
                    'SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title, c.status, c.incident_purok, ps.scheduled_date, ps.scheduled_time
                     FROM paanyaya_sessions ps
                     INNER JOIN complaints c ON c.complaint_id = ps.complaint_id
                     WHERE ps.assigned_server_id = ? AND c.deleted_at IS NULL
                     ORDER BY ps.scheduled_date DESC
                     LIMIT 60'
                );
                $cStmt->execute([$userId]);
                $complaints = $cStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            } elseif ($isStaffIntake) {
                $cStmt = $db->query(
                    'SELECT complaint_id, intake_reference, complaint_number, complaint_title, status, bpso_status, screening_decision, incident_purok, created_at
                     FROM complaints
                     WHERE deleted_at IS NULL
                     ORDER BY updated_at DESC
                     LIMIT 100'
                );
                $complaints = $cStmt ? ($cStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
            }
        } catch (Throwable) {
            $complaints = [];
        }

        return [
            'generated_at' => date(DATE_ATOM),
            'role_name' => $roleName,
            'canonical_blocks' => BlockOptions::all(),
            'categories' => $categories,
            'residents' => $residents,
            'complaints' => $complaints,
        ];
    }
}
