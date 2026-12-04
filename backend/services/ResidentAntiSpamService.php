<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AuditService.php';
require_once __DIR__ . '/PiiCryptoService.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/../models/Setting.php';

/**
 * Manages Resident online filing cooldowns, spam/rejection strikes,
 * and 24-hour / 7-day / permanent filing locks with immutable audit logging.
 */
final class ResidentAntiSpamService
{
    public const DEFAULT_COOLDOWN_SECONDS = 0;
    public const DEFAULT_MAX_STRIKES = 3;

    private PDO $conn;
    private AuditService $audit;
    private static bool $schemaEnsured = false;

    public function __construct(?PDO $conn = null, ?AuditService $audit = null)
    {
        $this->conn = $conn ?? (new Database())->connect();
        $this->audit = $audit ?? new AuditService($this->conn);
        $this->ensureSchema();
    }

    public function ensureSchema(): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        try {
            $this->conn->exec("
                CREATE TABLE IF NOT EXISTS resident_filing_controls (
                    control_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    resident_id INT UNSIGNED NOT NULL,
                    user_id INT UNSIGNED NULL,
                    strike_count INT UNSIGNED NOT NULL DEFAULT 0,
                    cooldown_until DATETIME NULL,
                    restricted_until DATETIME NULL,
                    is_permanently_locked TINYINT(1) NOT NULL DEFAULT 0,
                    restriction_level ENUM('none', 'cooldown', '24h', '7d', 'permanent') NOT NULL DEFAULT 'none',
                    restriction_reason VARCHAR(500) NULL,
                    last_submission_at DATETIME NULL,
                    last_strike_at DATETIME NULL,
                    updated_by INT UNSIGNED NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY uq_rfc_resident (resident_id),
                    KEY idx_rfc_user (user_id),
                    KEY idx_rfc_locked (is_permanently_locked, restricted_until, cooldown_until),
                    CONSTRAINT fk_rfc_resident FOREIGN KEY (resident_id) REFERENCES residents (resident_id) ON DELETE CASCADE,
                    CONSTRAINT fk_rfc_user FOREIGN KEY (user_id) REFERENCES users (user_id) ON DELETE SET NULL,
                    CONSTRAINT fk_rfc_updated_by FOREIGN KEY (updated_by) REFERENCES users (user_id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
            self::$schemaEnsured = true;
        } catch (Throwable $e) {
            error_log('ResidentAntiSpamService::ensureSchema warning: ' . $e->getMessage());
        }
    }

    /**
     * @return array{cooldown_seconds: int, max_strikes: int}
     */
    public function getPolicy(): array
    {
        $cooldownRaw = Setting::getSetting('resident_submission_cooldown_seconds', (string) self::DEFAULT_COOLDOWN_SECONDS, $this->conn);
        $strikesRaw = Setting::getSetting('resident_max_strikes', (string) self::DEFAULT_MAX_STRIKES, $this->conn);

        $cooldown = max(0, min(86400, (int) $cooldownRaw));
        $maxStrikes = max(1, min(10, (int) $strikesRaw));

        return [
            'cooldown_seconds' => $cooldown,
            'max_strikes' => $maxStrikes,
        ];
    }

    public function updatePolicy(int $cooldownSeconds, int $maxStrikes, int $actorUserId): array
    {
        $before = $this->getPolicy();
        $cooldown = max(0, min(86400, $cooldownSeconds));
        $strikes = max(1, min(10, $maxStrikes));

        $stmt = $this->conn->prepare("
            INSERT INTO system_settings (setting_key, setting_value, description)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([
            'resident_submission_cooldown_seconds',
            (string) $cooldown,
            'Cooldown in seconds between resident online complaint submissions (0 disables cooldown).',
        ]);
        $stmt->execute([
            'resident_max_strikes',
            (string) $strikes,
            'Number of spam/rejection strikes before automatic temporary filing lock.',
        ]);

        $after = ['cooldown_seconds' => $cooldown, 'max_strikes' => $strikes];
        $this->audit->log($actorUserId, 'Updated Resident Anti-Spam Policy', 'Resident Anti-Spam', null, [
            'before' => $before,
            'after' => $after,
        ]);

        return [
            'success' => true,
            'policy' => $after,
            'message' => 'Anti-spam policy settings updated.',
        ];
    }

    public function resolveResidentIdByUserId(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }
        $stmt = $this->conn->prepare('SELECT resident_id FROM resident_user_profiles WHERE user_id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $rid = $stmt->fetchColumn();
        if ($rid) {
            return (int) $rid;
        }

        $stmt2 = $this->conn->prepare('SELECT resident_id FROM resident_filing_controls WHERE user_id = ? LIMIT 1');
        $stmt2->execute([$userId]);
        $rid2 = $stmt2->fetchColumn();
        return $rid2 ? (int) $rid2 : null;
    }

    public function getResidentVerificationInfo(int $userId): array
    {
        $residentId = $this->resolveResidentIdByUserId($userId);
        if (!$residentId) {
            return ['verified' => false, 'resident_id' => null];
        }
        $stmt = $this->conn->prepare('SELECT residency_verified FROM residents WHERE resident_id = ? LIMIT 1');
        $stmt->execute([$residentId]);
        $val = $stmt->fetchColumn();
        return [
            'verified' => !empty($val),
            'resident_id' => $residentId,
        ];
    }

    public function checkUserFilingEligibility(int $userId): array
    {
        $policy = $this->getPolicy();
        $residentId = $this->resolveResidentIdByUserId($userId);
        if (!$residentId) {
            return [
                'allowed' => true,
                'code' => 'OK',
                'reason' => '',
                'strikes' => 0,
                'max_strikes' => $policy['max_strikes'],
                'cooldown_remaining_sec' => 0,
                'restriction_remaining_sec' => 0,
                'standing' => 'Normal Standing',
                'status_label' => 'Allowed to Submit Online',
                'until' => null,
            ];
        }

        $row = $this->fetchRawControlRow($residentId);
        if (!$row) {
            return [
                'allowed' => true,
                'code' => 'OK',
                'reason' => '',
                'resident_id' => $residentId,
                'strikes' => 0,
                'max_strikes' => $policy['max_strikes'],
                'cooldown_remaining_sec' => 0,
                'restriction_remaining_sec' => 0,
                'standing' => 'Normal Standing',
                'status_label' => 'Allowed to Submit Online',
                'until' => null,
            ];
        }

        return $this->evaluateControlState($row, $policy);
    }

    public function recordOnlineSubmission(int $userId): void
    {
        $residentId = $this->resolveResidentIdByUserId($userId);
        if (!$residentId) {
            return;
        }
        $policy = $this->getPolicy();
        $cooldownSeconds = $policy['cooldown_seconds'];

        $nowTs = time();
        $nowStr = date('Y-m-d H:i:s', $nowTs);
        $cooldownUntil = $cooldownSeconds > 0 ? date('Y-m-d H:i:s', $nowTs + $cooldownSeconds) : null;

        $existing = $this->ensureControlRow($residentId, $userId);
        $level = (string) ($existing['restriction_level'] ?? 'none');
        if ($cooldownUntil !== null && ($level === 'none' || $level === 'cooldown')) {
            $level = 'cooldown';
        }

        $stmt = $this->conn->prepare("
            UPDATE resident_filing_controls
            SET user_id = COALESCE(user_id, ?),
                last_submission_at = ?,
                cooldown_until = ?,
                restriction_level = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE resident_id = ?
        ");
        $stmt->execute([$userId, $nowStr, $cooldownUntil, $level, $residentId]);
    }

    public function addStrike(int $residentId, int $actorUserId, string $reason = '', bool $isTest = false): array
    {
        $resident = $this->fetchResidentIdentity($residentId);
        if (!$resident) {
            return ['success' => false, 'message' => 'Resident record was not found.'];
        }

        $policy = $this->getPolicy();
        $before = $this->ensureControlRow($residentId, $resident['user_id']);
        $newStrikes = ((int) $before['strike_count']) + 1;
        $nowStr = date('Y-m-d H:i:s');

        $restrictedUntil = $before['restricted_until'];
        $isPerm = (int) $before['is_permanently_locked'];
        $level = (string) $before['restriction_level'];
        $cleanReason = trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : ($isTest ? 'Test strike recorded by Administrator' : 'Spam / invalid filing strike');

        if ($isPerm === 0 && $newStrikes >= $policy['max_strikes']) {
            $existingActive = !empty($restrictedUntil) && strtotime((string) $restrictedUntil) > time();
            if (!$existingActive) {
                $restrictedUntil = date('Y-m-d H:i:s', time() + 86400);
                $level = '24h';
            }
        }

        $upd = $this->conn->prepare("
            UPDATE resident_filing_controls
            SET user_id = COALESCE(user_id, ?),
                strike_count = ?,
                restricted_until = ?,
                restriction_level = ?,
                restriction_reason = ?,
                last_strike_at = ?,
                updated_by = ?
            WHERE resident_id = ?
        ");
        $upd->execute([
            $resident['user_id'],
            $newStrikes,
            $restrictedUntil,
            $level,
            $cleanReason,
            $nowStr,
            $actorUserId > 0 ? $actorUserId : null,
            $residentId,
        ]);

        $after = $this->fetchRawControlRow($residentId) ?: [];
        $this->audit->log(
            $actorUserId > 0 ? $actorUserId : null,
            $isTest ? 'Added Anti-Spam Test Strike' : 'Added Resident Spam Strike',
            'Resident Anti-Spam',
            $residentId,
            [
                'before' => [
                    'resident_ref' => $resident['resident_ref'],
                    'strike_count' => (int) $before['strike_count'],
                    'restriction_level' => $before['restriction_level'],
                ],
                'after' => [
                    'resident_ref' => $resident['resident_ref'],
                    'strike_count' => $newStrikes,
                    'restriction_level' => $level,
                    'restricted_until' => $restrictedUntil,
                    'reason' => $cleanReason,
                ],
            ]
        );

        $eval = $this->evaluateControlState($after, $policy);
        return [
            'success' => true,
            'message' => $newStrikes >= $policy['max_strikes']
                ? "Strike recorded ({$newStrikes}/{$policy['max_strikes']}). Automatic 24-hour filing restriction applied."
                : "Strike recorded for {$resident['full_name']} ({$newStrikes}/{$policy['max_strikes']}).",
            'control' => array_merge($resident, $eval),
        ];
    }

    public function applyRestriction(int $residentId, string $durationKey, int $actorUserId, string $reason = ''): array
    {
        $resident = $this->fetchResidentIdentity($residentId);
        if (!$resident) {
            return ['success' => false, 'message' => 'Resident record was not found.'];
        }

        $policy = $this->getPolicy();
        $before = $this->ensureControlRow($residentId, $resident['user_id']);
        $cleanReason = trim($reason) !== '' ? mb_substr(trim($reason), 0, 500) : null;

        $restrictedUntil = null;
        $cooldownUntil = $before['cooldown_until'];
        $isPerm = 0;
        $level = 'none';
        $label = '';

        switch ($durationKey) {
            case '24h':
                $restrictedUntil = date('Y-m-d H:i:s', time() + 86400);
                $level = '24h';
                $label = '24 Hours (First-Time)';
                $cleanReason ??= '24-hour filing restriction applied by Administrator';
                break;
            case '7d':
                $restrictedUntil = date('Y-m-d H:i:s', time() + (7 * 86400));
                $level = '7d';
                $label = '7 Days (Repeat Offense)';
                $cleanReason ??= '7-day filing restriction applied by Administrator';
                break;
            case 'permanent':
                $isPerm = 1;
                $restrictedUntil = null;
                $level = 'permanent';
                $label = 'Permanent Lock';
                $cleanReason ??= 'Permanently locked from online filing due to abuse/spam';
                break;
            case 'cooldown':
                $sec = max(30, $policy['cooldown_seconds']);
                $cooldownUntil = date('Y-m-d H:i:s', time() + $sec);
                $level = 'cooldown';
                $label = "{$sec}s Cooldown";
                $cleanReason ??= "Submission cooldown ({$sec}s) triggered by Administrator";
                break;
            default:
                return ['success' => false, 'message' => 'Select a valid restriction duration (24h, 7d, permanent, or cooldown).'];
        }

        $upd = $this->conn->prepare("
            UPDATE resident_filing_controls
            SET user_id = COALESCE(user_id, ?),
                cooldown_until = ?,
                restricted_until = ?,
                is_permanently_locked = ?,
                restriction_level = ?,
                restriction_reason = ?,
                updated_by = ?
            WHERE resident_id = ?
        ");
        $upd->execute([
            $resident['user_id'],
            $cooldownUntil,
            $restrictedUntil,
            $isPerm,
            $level,
            $cleanReason,
            $actorUserId > 0 ? $actorUserId : null,
            $residentId,
        ]);

        $after = $this->fetchRawControlRow($residentId) ?: [];
        $this->audit->log(
            $actorUserId > 0 ? $actorUserId : null,
            "Applied {$label} Online Filing Restriction",
            'Resident Anti-Spam',
            $residentId,
            [
                'before' => [
                    'resident_ref' => $resident['resident_ref'],
                    'restriction_level' => $before['restriction_level'],
                    'is_permanently_locked' => (int) $before['is_permanently_locked'],
                    'restricted_until' => $before['restricted_until'],
                ],
                'after' => [
                    'resident_ref' => $resident['resident_ref'],
                    'restriction_level' => $level,
                    'is_permanently_locked' => $isPerm,
                    'restricted_until' => $restrictedUntil,
                    'cooldown_until' => $cooldownUntil,
                    'reason' => $cleanReason,
                ],
            ]
        );

        if (!empty($resident['user_id'])) {
            try {
                (new NotificationService())->notifyUser(
                    (int) $resident['user_id'],
                    'Online Filing Restriction Notice',
                    "Your online complaint filing access has a {$label} restriction: {$cleanReason}",
                    $actorUserId > 0 ? $actorUserId : null,
                    'warning',
                    '../resident/dashboard.php'
                );
            } catch (Throwable $ne) {
                error_log('Resident anti-spam notify warning: ' . $ne->getMessage());
            }
        }

        $eval = $this->evaluateControlState($after, $policy);
        return [
            'success' => true,
            'message' => "{$label} restriction applied to {$resident['full_name']}.",
            'control' => array_merge($resident, $eval),
        ];
    }

    public function resetAndUnlock(int $residentId, int $actorUserId): array
    {
        $resident = $this->fetchResidentIdentity($residentId);
        if (!$resident) {
            return ['success' => false, 'message' => 'Resident record was not found.'];
        }

        $policy = $this->getPolicy();
        $before = $this->ensureControlRow($residentId, $resident['user_id']);

        $upd = $this->conn->prepare("
            UPDATE resident_filing_controls
            SET strike_count = 0,
                cooldown_until = NULL,
                restricted_until = NULL,
                is_permanently_locked = 0,
                restriction_level = 'none',
                restriction_reason = NULL,
                updated_by = ?
            WHERE resident_id = ?
        ");
        $upd->execute([$actorUserId > 0 ? $actorUserId : null, $residentId]);

        $this->audit->log(
            $actorUserId > 0 ? $actorUserId : null,
            'Reset Resident Strikes & Unlocked Filing',
            'Resident Anti-Spam',
            $residentId,
            [
                'before' => [
                    'resident_ref' => $resident['resident_ref'],
                    'strike_count' => (int) $before['strike_count'],
                    'restriction_level' => $before['restriction_level'],
                    'is_permanently_locked' => (int) $before['is_permanently_locked'],
                ],
                'after' => [
                    'resident_ref' => $resident['resident_ref'],
                    'strike_count' => 0,
                    'restriction_level' => 'none',
                    'is_permanently_locked' => 0,
                ],
            ]
        );

        $after = $this->fetchRawControlRow($residentId) ?: [];
        $eval = $this->evaluateControlState($after, $policy);
        return [
            'success' => true,
            'message' => "Strikes reset and online filing unlocked for {$resident['full_name']}.",
            'control' => array_merge($resident, $eval),
        ];
    }

    public function resetAllResidents(int $actorUserId): array
    {
        $affectedStmt = $this->conn->query("
            SELECT COUNT(*) FROM resident_filing_controls
            WHERE strike_count > 0 OR is_permanently_locked = 1
               OR (restricted_until IS NOT NULL AND restricted_until > NOW())
               OR (cooldown_until IS NOT NULL AND cooldown_until > NOW())
        ");
        $affectedBefore = (int) ($affectedStmt ? $affectedStmt->fetchColumn() : 0);

        $upd = $this->conn->prepare("
            UPDATE resident_filing_controls
            SET strike_count = 0,
                cooldown_until = NULL,
                restricted_until = NULL,
                is_permanently_locked = 0,
                restriction_level = 'none',
                restriction_reason = NULL,
                updated_by = ?
        ");
        $upd->execute([$actorUserId > 0 ? $actorUserId : null]);

        $this->audit->log(
            $actorUserId > 0 ? $actorUserId : null,
            'Reset All Resident Anti-Spam Counters & Locks',
            'Resident Anti-Spam',
            null,
            [
                'before' => ['active_flagged_accounts' => $affectedBefore],
                'after' => ['active_flagged_accounts' => 0],
            ]
        );

        return [
            'success' => true,
            'message' => 'All resident anti-spam strikes, cooldowns, and restrictions have been reset.',
        ];
    }

    public function listResidentControls(): array
    {
        $policy = $this->getPolicy();
        $sql = "
            SELECT
                r.resident_id,
                rup.user_id,
                r.first_name,
                r.middle_name,
                r.last_name,
                r.email AS res_email,
                r.contact_no AS res_contact_no,
                r.purok,
                r.residency_verified,
                u.username,
                u.email AS user_email,
                u.status AS user_status,
                u.created_at AS registered_at,
                rfc.control_id,
                COALESCE(rfc.strike_count, 0) AS strike_count,
                rfc.cooldown_until,
                rfc.restricted_until,
                COALESCE(rfc.is_permanently_locked, 0) AS is_permanently_locked,
                COALESCE(rfc.restriction_level, 'none') AS restriction_level,
                rfc.restriction_reason,
                rfc.last_submission_at,
                rfc.last_strike_at,
                (
                    SELECT COUNT(*)
                    FROM complaints c
                    WHERE c.submitted_by = rup.user_id AND c.is_draft = 0 AND c.deleted_at IS NULL
                ) AS submission_count,
                (
                    SELECT COUNT(*)
                    FROM complaints c
                    WHERE c.submitted_by = rup.user_id AND c.is_draft = 0 AND c.deleted_at IS NULL
                      AND (c.bpso_status = 'Rejected' OR c.screening_decision = 'Rejected')
                ) AS rejected_count
            FROM residents r
            INNER JOIN resident_user_profiles rup ON rup.resident_id = r.resident_id
            INNER JOIN users u ON u.user_id = rup.user_id
            INNER JOIN roles ro ON ro.role_id = u.role_id AND ro.role_name = 'Resident'
            LEFT JOIN resident_filing_controls rfc ON rfc.resident_id = r.resident_id
            ORDER BY
                COALESCE(rfc.is_permanently_locked, 0) DESC,
                (rfc.restricted_until IS NOT NULL AND rfc.restricted_until > NOW()) DESC,
                COALESCE(rfc.strike_count, 0) DESC,
                u.created_at DESC,
                r.resident_id DESC
        ";

        $stmt = $this->conn->query($sql);
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $items = [];
        $summary = [
            'total_residents' => 0,
            'restricted_count' => 0,
            'cooldown_count' => 0,
            'with_strikes_count' => 0,
            'allowed_count' => 0,
        ];

        foreach ($rows as $raw) {
            $decrypted = PiiCryptoService::decryptPayload($raw);
            $fullName = trim(implode(' ', array_filter([
                $decrypted['first_name'] ?? '',
                $decrypted['middle_name'] ?? '',
                (($decrypted['last_name'] ?? '') !== '-' ? ($decrypted['last_name'] ?? '') : ''),
            ])));
            $residentId = (int) $raw['resident_id'];
            $residentRef = sprintf('RES-TMN-%05d', $residentId);
            $email = trim((string) ($decrypted['res_email'] ?: ($decrypted['user_email'] ?? '')));
            $contact = trim((string) ($decrypted['res_contact_no'] ?? ''));

            $eval = $this->evaluateControlState($raw, $policy);
            $summary['total_residents']++;
            if ($eval['strikes'] > 0) {
                $summary['with_strikes_count']++;
            }
            if (!$eval['allowed']) {
                if ($eval['code'] === 'COOLDOWN') {
                    $summary['cooldown_count']++;
                } else {
                    $summary['restricted_count']++;
                }
            } else {
                $summary['allowed_count']++;
            }

            $items[] = array_merge($eval, [
                'resident_id' => $residentId,
                'user_id' => $raw['user_id'] ? (int) $raw['user_id'] : null,
                'resident_ref' => $residentRef,
                'full_name' => $fullName !== '' ? $fullName : (string) ($raw['username'] ?? $residentRef),
                'username' => (string) ($raw['username'] ?? ''),
                'email' => $email,
                'contact_no' => $contact,
                'purok' => (string) ($raw['purok'] ?? ''),
                'residency_verified' => !empty($raw['residency_verified']) ? 1 : 0,
                'user_status' => (string) ($raw['user_status'] ?? 'Active'),
                'submission_count' => (int) ($raw['submission_count'] ?? 0),
                'rejected_count' => (int) ($raw['rejected_count'] ?? 0),
                'last_submission_at' => $raw['last_submission_at'] ?: null,
                'last_strike_at' => $raw['last_strike_at'] ?: null,
                'restriction_reason' => (string) ($raw['restriction_reason'] ?? ''),
            ]);
        }

        return [
            'policy' => $policy,
            'summary' => $summary,
            'residents' => $items,
        ];
    }

    private function fetchResidentIdentity(int $residentId): ?array
    {
        $stmt = $this->conn->prepare("
            SELECT r.resident_id, r.first_name, r.middle_name, r.last_name, rup.user_id, u.username
            FROM residents r
            LEFT JOIN resident_user_profiles rup ON rup.resident_id = r.resident_id
            LEFT JOIN users u ON u.user_id = rup.user_id
            WHERE r.resident_id = ?
            LIMIT 1
        ");
        $stmt->execute([$residentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $dec = PiiCryptoService::decryptPayload($row);
        $fullName = trim(implode(' ', array_filter([
            $dec['first_name'] ?? '',
            $dec['middle_name'] ?? '',
            (($dec['last_name'] ?? '') !== '-' ? ($dec['last_name'] ?? '') : ''),
        ])));
        return [
            'resident_id' => (int) $row['resident_id'],
            'user_id' => !empty($row['user_id']) ? (int) $row['user_id'] : null,
            'resident_ref' => sprintf('RES-TMN-%05d', (int) $row['resident_id']),
            'full_name' => $fullName !== '' ? $fullName : (string) ($row['username'] ?? ('Resident #' . $residentId)),
        ];
    }

    private function fetchRawControlRow(int $residentId): ?array
    {
        $stmt = $this->conn->prepare('SELECT * FROM resident_filing_controls WHERE resident_id = ? LIMIT 1');
        $stmt->execute([$residentId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function ensureControlRow(int $residentId, ?int $userId): array
    {
        $existing = $this->fetchRawControlRow($residentId);
        if ($existing) {
            return $existing;
        }
        $ins = $this->conn->prepare('INSERT IGNORE INTO resident_filing_controls (resident_id, user_id) VALUES (?, ?)');
        $ins->execute([$residentId, $userId]);
        return $this->fetchRawControlRow($residentId) ?: [
            'resident_id' => $residentId,
            'user_id' => $userId,
            'strike_count' => 0,
            'cooldown_until' => null,
            'restricted_until' => null,
            'is_permanently_locked' => 0,
            'restriction_level' => 'none',
            'restriction_reason' => null,
        ];
    }

    private function evaluateControlState(array $row, array $policy): array
    {
        $now = time();
        $strikes = (int) ($row['strike_count'] ?? 0);
        $maxStrikes = (int) ($policy['max_strikes'] ?? self::DEFAULT_MAX_STRIKES);
        $isPerm = !empty($row['is_permanently_locked']);
        $restrictedUntil = !empty($row['restricted_until']) ? (string) $row['restricted_until'] : null;
        $cooldownUntil = !empty($row['cooldown_until']) ? (string) $row['cooldown_until'] : null;
        $level = (string) ($row['restriction_level'] ?? 'none');
        $reasonText = trim((string) ($row['restriction_reason'] ?? ''));

        $restrictionSec = $restrictedUntil ? max(0, strtotime($restrictedUntil) - $now) : 0;
        $cooldownSec = $cooldownUntil ? max(0, strtotime($cooldownUntil) - $now) : 0;

        if ($isPerm) {
            return [
                'allowed' => false,
                'code' => 'PERMANENT_LOCK',
                'reason' => $reasonText !== ''
                    ? "Your online filing privilege is permanently locked: {$reasonText}. Please visit the Barangay Hall in person."
                    : 'Your online filing privilege is permanently locked due to repeated spam/abuse. Please visit the Barangay Hall in person.',
                'strikes' => $strikes,
                'max_strikes' => $maxStrikes,
                'cooldown_remaining_sec' => 0,
                'restriction_remaining_sec' => 0,
                'is_permanently_locked' => 1,
                'restriction_level' => 'permanent',
                'standing' => 'Permanently Locked',
                'status_label' => 'Permanently Locked (Admin)',
                'until' => null,
            ];
        }

        if ($restrictionSec > 0) {
            $untilFmt = date('M j, Y g:i A', strtotime((string) $restrictedUntil));
            $durationLabel = $level === '7d' ? '7-Day Restricted' : '24h Restricted';
            return [
                'allowed' => false,
                'code' => 'RESTRICTED',
                'reason' => "Online complaint submission is temporarily restricted until {$untilFmt}." . ($reasonText !== '' ? " Reason: {$reasonText}." : ''),
                'strikes' => $strikes,
                'max_strikes' => $maxStrikes,
                'cooldown_remaining_sec' => 0,
                'restriction_remaining_sec' => $restrictionSec,
                'is_permanently_locked' => 0,
                'restriction_level' => $level === '7d' ? '7d' : '24h',
                'standing' => $durationLabel,
                'status_label' => "Restricted until {$untilFmt}",
                'until' => $restrictedUntil,
            ];
        }

        if ($cooldownSec > 0) {
            return [
                'allowed' => false,
                'code' => 'COOLDOWN',
                'reason' => "Submission cooldown active. Please wait {$cooldownSec} second(s) before submitting another online complaint.",
                'strikes' => $strikes,
                'max_strikes' => $maxStrikes,
                'cooldown_remaining_sec' => $cooldownSec,
                'restriction_remaining_sec' => 0,
                'is_permanently_locked' => 0,
                'restriction_level' => 'cooldown',
                'standing' => 'Cooldown Active',
                'status_label' => "Cooldown ({$cooldownSec}s left)",
                'until' => $cooldownUntil,
            ];
        }

        $standing = $strikes > 0
            ? ($strikes >= $maxStrikes ? 'Strike Threshold Reached' : 'Warning Standing')
            : 'Normal Standing';

        return [
            'allowed' => true,
            'code' => 'OK',
            'reason' => '',
            'strikes' => $strikes,
            'max_strikes' => $maxStrikes,
            'cooldown_remaining_sec' => 0,
            'restriction_remaining_sec' => 0,
            'is_permanently_locked' => 0,
            'restriction_level' => 'none',
            'standing' => $standing,
            'status_label' => 'Allowed to Submit Online',
            'until' => null,
        ];
    }
}
