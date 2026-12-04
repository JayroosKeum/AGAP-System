<?php

declare(strict_types=1);

require_once __DIR__ . '/../models/Setting.php';

final class AiTranscriptionUsageService
{
    public const DEFAULT_MAX_DURATION_SEC = 120;
    public const MIN_DURATION_SEC = 30;
    public const MAX_DURATION_SEC = 180;

    public const DEFAULT_MAX_CHARS = 15000;
    public const MIN_CHARS = 1000;
    public const MAX_CHARS = 15000;

    public const DEFAULT_TOKENS_PER_MINUTE = 1920;
    public const MIN_TOKENS_PER_MINUTE = 500;
    public const MAX_TOKENS_PER_MINUTE = 10000;

    public const DEFAULT_RATE_LIMIT_PER_MINUTE = 15;
    public const MIN_RATE_LIMIT_PER_MINUTE = 5;
    public const MAX_RATE_LIMIT_PER_MINUTE = 60;

    public static function getConfig(?PDO $conn = null): array
    {
        $maxDuration = self::DEFAULT_MAX_DURATION_SEC;
        $maxChars = self::DEFAULT_MAX_CHARS;
        $tokensPerMinute = self::DEFAULT_TOKENS_PER_MINUTE;
        $rateLimitPerMin = self::DEFAULT_RATE_LIMIT_PER_MINUTE;

        try {
            $rawDuration = Setting::getSetting('ai_transcription_max_duration_sec', (string) self::DEFAULT_MAX_DURATION_SEC, $conn);
            $rawChars = Setting::getSetting('ai_transcription_max_chars', (string) self::DEFAULT_MAX_CHARS, $conn);
            $rawTpm = Setting::getSetting('ai_transcription_tokens_per_minute', (string) self::DEFAULT_TOKENS_PER_MINUTE, $conn);
            $rawRate = Setting::getSetting('ai_rate_limit_per_minute', (string) self::DEFAULT_RATE_LIMIT_PER_MINUTE, $conn);

            $maxDuration = self::clampInt($rawDuration, self::MIN_DURATION_SEC, self::MAX_DURATION_SEC, self::DEFAULT_MAX_DURATION_SEC);
            $maxChars = self::clampInt($rawChars, self::MIN_CHARS, self::MAX_CHARS, self::DEFAULT_MAX_CHARS);
            $tokensPerMinute = self::clampInt($rawTpm, self::MIN_TOKENS_PER_MINUTE, self::MAX_TOKENS_PER_MINUTE, self::DEFAULT_TOKENS_PER_MINUTE);
            $rateLimitPerMin = self::clampInt($rawRate, self::MIN_RATE_LIMIT_PER_MINUTE, self::MAX_RATE_LIMIT_PER_MINUTE, self::DEFAULT_RATE_LIMIT_PER_MINUTE);
        } catch (Throwable) {
            // Fall back to safe defaults when DB is unavailable.
        }

        return [
            'max_duration_sec' => $maxDuration,
            'max_chars' => $maxChars,
            'tokens_per_minute' => $tokensPerMinute,
            'rate_limit_per_minute' => $rateLimitPerMin,
        ];
    }

    /**
     * Inspects a RIFF/WAVE binary payload and returns its duration in seconds, or null if not WAV.
     */
    public static function inspectWavDurationSec(string $binaryAudio): ?float
    {
        $len = strlen($binaryAudio);
        if ($len < 44 || substr($binaryAudio, 0, 4) !== 'RIFF' || substr($binaryAudio, 8, 4) !== 'WAVE') {
            return null;
        }

        $offset = 12;
        $byteRate = null;
        $dataSize = null;

        while ($offset + 8 <= $len) {
            $chunkId = substr($binaryAudio, $offset, 4);
            $chunkSizeData = unpack('Vsize', substr($binaryAudio, $offset + 4, 4));
            $chunkSize = (int) ($chunkSizeData['size'] ?? 0);
            $payloadOffset = $offset + 8;

            if ($chunkId === 'fmt ' && $chunkSize >= 16 && $payloadOffset + 12 <= $len) {
                $fmtData = unpack('VbyteRate', substr($binaryAudio, $payloadOffset + 8, 4));
                $candidateRate = (int) ($fmtData['byteRate'] ?? 0);
                if ($candidateRate > 0) {
                    $byteRate = $candidateRate;
                }
            } elseif ($chunkId === 'data') {
                $available = max(0, $len - $payloadOffset);
                $dataSize = $chunkSize > 0 ? min($chunkSize, $available) : $available;
            }

            if ($byteRate !== null && $dataSize !== null) {
                break;
            }

            // RIFF chunks are word-aligned (even byte boundary)
            $step = 8 + $chunkSize + ($chunkSize % 2);
            if ($step <= 8) {
                break;
            }
            $offset += $step;
        }

        if ($byteRate === null || $byteRate <= 0 || $dataSize === null) {
            return null;
        }

        return round($dataSize / $byteRate, 2);
    }

    public static function estimateTokens(float $durationSec, int $tokensPerMinute, ?int $promptTokens = null): array
    {
        $safeDuration = max(0.0, $durationSec);
        $safeTpm = max(self::MIN_TOKENS_PER_MINUTE, $tokensPerMinute);
        $estimatedAudioTokens = $safeDuration > 0
            ? max(1, (int) round(($safeDuration / 60.0) * $safeTpm))
            : 0;

        $effectiveTokensPerMin = ($promptTokens !== null && $promptTokens > 0 && $safeDuration > 0.5)
            ? (int) round(($promptTokens / $safeDuration) * 60.0)
            : $safeTpm;

        return [
            'estimated_tokens_per_min' => $safeTpm,
            'estimated_audio_tokens' => $estimatedAudioTokens,
            'effective_tokens_per_min' => $effectiveTokensPerMin,
        ];
    }

    public static function logRequest(array $entry, ?PDO $conn = null, ?string $logFilePath = null): void
    {
        $durationSec = round(max(0.0, (float) ($entry['audio_duration_sec'] ?? 0)), 2);
        $audioBytes = max(0, (int) ($entry['audio_bytes'] ?? 0));
        $mimeType = substr(trim((string) ($entry['mime_type'] ?? '')), 0, 64);
        $tokensPerMin = max(1, (int) ($entry['estimated_tokens_per_min'] ?? self::DEFAULT_TOKENS_PER_MINUTE));
        $estimatedAudioTokens = max(0, (int) ($entry['estimated_audio_tokens'] ?? 0));
        $promptTokens = isset($entry['prompt_tokens']) && $entry['prompt_tokens'] !== null ? max(0, (int) $entry['prompt_tokens']) : null;
        $completionTokens = isset($entry['completion_tokens']) && $entry['completion_tokens'] !== null ? max(0, (int) $entry['completion_tokens']) : null;
        $totalTokens = isset($entry['total_tokens']) && $entry['total_tokens'] !== null ? max(0, (int) $entry['total_tokens']) : null;
        $charCount = max(0, (int) ($entry['transcript_char_count'] ?? 0));
        $status = substr(trim((string) ($entry['status'] ?? 'success')), 0, 32);
        $errorCode = isset($entry['error_code']) && $entry['error_code'] !== '' ? substr((string) $entry['error_code'], 0, 64) : null;
        $modelUsed = isset($entry['model_used']) && $entry['model_used'] !== '' ? substr((string) $entry['model_used'], 0, 100) : null;
        $latencyMs = isset($entry['latency_ms']) && $entry['latency_ms'] !== null ? max(0, (int) $entry['latency_ms']) : null;
        $userId = isset($entry['user_id']) && (int) $entry['user_id'] > 0 ? (int) $entry['user_id'] : null;
        $roleName = isset($entry['role_name']) && $entry['role_name'] !== '' ? substr((string) $entry['role_name'], 0, 64) : null;

        $logRecord = [
            'timestamp' => date('c'),
            'user_id' => $userId,
            'role_name' => $roleName,
            'audio_duration_sec' => $durationSec,
            'audio_bytes' => $audioBytes,
            'mime_type' => $mimeType,
            'estimated_tokens_per_min' => $tokensPerMin,
            'estimated_audio_tokens' => $estimatedAudioTokens,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $totalTokens,
            'transcript_char_count' => $charCount,
            'status' => $status,
            'error_code' => $errorCode,
            'model_used' => $modelUsed,
            'latency_ms' => $latencyMs,
        ];

        // 1. Structured file log for operational monitoring
        try {
            $targetLog = $logFilePath ?? (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'ai_transcription.log');
            $logDir = dirname($targetLog);
            if (!is_dir($logDir)) {
                @mkdir($logDir, 0775, true);
            }
            $encoded = json_encode($logRecord, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                @file_put_contents($targetLog, $encoded . PHP_EOL, FILE_APPEND | LOCK_EX);
            }
        } catch (Throwable) {
            // Never fail a request due to file logging.
        }

        // 2. Database log for Admin Settings metrics dashboard
        try {
            $db = $conn ?: (new Database())->connect();
            if (!$db) {
                return;
            }
            $insertSql = "
                INSERT INTO ai_transcription_logs (
                    user_id, role_name, audio_duration_sec, audio_bytes, mime_type,
                    estimated_tokens_per_min, estimated_audio_tokens,
                    prompt_tokens, completion_tokens, total_tokens,
                    transcript_char_count, status, error_code, model_used, latency_ms
                ) VALUES (
                    :user_id, :role_name, :audio_duration_sec, :audio_bytes, :mime_type,
                    :estimated_tokens_per_min, :estimated_audio_tokens,
                    :prompt_tokens, :completion_tokens, :total_tokens,
                    :transcript_char_count, :status, :error_code, :model_used, :latency_ms
                )
            ";
            $params = [
                ':user_id' => $userId,
                ':role_name' => $roleName,
                ':audio_duration_sec' => $durationSec,
                ':audio_bytes' => $audioBytes,
                ':mime_type' => $mimeType,
                ':estimated_tokens_per_min' => $tokensPerMin,
                ':estimated_audio_tokens' => $estimatedAudioTokens,
                ':prompt_tokens' => $promptTokens,
                ':completion_tokens' => $completionTokens,
                ':total_tokens' => $totalTokens,
                ':transcript_char_count' => $charCount,
                ':status' => $status,
                ':error_code' => $errorCode,
                ':model_used' => $modelUsed,
                ':latency_ms' => $latencyMs,
            ];
            try {
                $stmt = $db->prepare($insertSql);
                $stmt->execute($params);
            } catch (PDOException $e) {
                // Create table lazily if migration has not yet been applied
                if (str_contains($e->getMessage(), '1146') || stripos($e->getMessage(), 'doesn\'t exist') !== false || stripos($e->getMessage(), 'no such table') !== false) {
                    self::ensureTableExists($db);
                    $stmt = $db->prepare($insertSql);
                    $stmt->execute($params);
                }
            }
        } catch (Throwable $e) {
            error_log('AGAP ai_transcription_logs insert error: ' . $e->getMessage());
        }
    }

    public static function getMetricsSummary(?PDO $conn = null, int $recentLimit = 10): array
    {
        $empty = [
            'available' => false,
            'total_requests' => 0,
            'requests_last_24h' => 0,
            'requests_last_30d' => 0,
            'success_count' => 0,
            'rejected_count' => 0,
            'failed_count' => 0,
            'total_audio_duration_sec' => 0.0,
            'total_audio_minutes' => 0.0,
            'total_estimated_tokens' => 0,
            'total_reported_tokens' => 0,
            'avg_tokens_per_minute' => 0,
            'total_transcript_chars' => 0,
            'recent_logs' => [],
        ];

        try {
            $db = $conn ?: (new Database())->connect();
            if (!$db) {
                return $empty;
            }

            $aggSql = "
                SELECT
                    COUNT(*) AS total_requests,
                    SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END) AS requests_last_24h,
                    SUM(CASE WHEN created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) AS requests_last_30d,
                    SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS success_count,
                    SUM(CASE WHEN status LIKE 'rejected_%' OR status = 'rate_limited' THEN 1 ELSE 0 END) AS rejected_count,
                    SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_count,
                    COALESCE(SUM(audio_duration_sec), 0) AS total_audio_duration_sec,
                    COALESCE(SUM(estimated_audio_tokens), 0) AS total_estimated_tokens,
                    COALESCE(SUM(COALESCE(total_tokens, estimated_audio_tokens)), 0) AS total_reported_tokens,
                    COALESCE(SUM(transcript_char_count), 0) AS total_transcript_chars
                FROM ai_transcription_logs
            ";
            $agg = $db->query($aggSql)->fetch(PDO::FETCH_ASSOC);
            if (!is_array($agg)) {
                return $empty;
            }

            $totalDurationSec = round((float) ($agg['total_audio_duration_sec'] ?? 0), 2);
            $totalAudioMinutes = round($totalDurationSec / 60.0, 2);
            $totalReportedTokens = (int) ($agg['total_reported_tokens'] ?? 0);
            $avgTokensPerMin = $totalDurationSec > 0
                ? (int) round(($totalReportedTokens / $totalDurationSec) * 60.0)
                : 0;

            $limit = max(1, min(50, $recentLimit));
            $recentStmt = $db->prepare("
                SELECT log_id, user_id, role_name, audio_duration_sec, audio_bytes,
                       estimated_tokens_per_min, estimated_audio_tokens, total_tokens,
                       transcript_char_count, status, error_code, model_used, latency_ms, created_at
                FROM ai_transcription_logs
                ORDER BY log_id DESC
                LIMIT :lim
            ");
            $recentStmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $recentStmt->execute();
            $recentLogs = $recentStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

            return [
                'available' => true,
                'total_requests' => (int) ($agg['total_requests'] ?? 0),
                'requests_last_24h' => (int) ($agg['requests_last_24h'] ?? 0),
                'requests_last_30d' => (int) ($agg['requests_last_30d'] ?? 0),
                'success_count' => (int) ($agg['success_count'] ?? 0),
                'rejected_count' => (int) ($agg['rejected_count'] ?? 0),
                'failed_count' => (int) ($agg['failed_count'] ?? 0),
                'total_audio_duration_sec' => $totalDurationSec,
                'total_audio_minutes' => $totalAudioMinutes,
                'total_estimated_tokens' => (int) ($agg['total_estimated_tokens'] ?? 0),
                'total_reported_tokens' => $totalReportedTokens,
                'avg_tokens_per_minute' => $avgTokensPerMin,
                'total_transcript_chars' => (int) ($agg['total_transcript_chars'] ?? 0),
                'recent_logs' => $recentLogs,
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    private static function ensureTableExists(PDO $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS ai_transcription_logs (
                log_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                role_name VARCHAR(64) NULL,
                audio_duration_sec DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                audio_bytes INT UNSIGNED NOT NULL DEFAULT 0,
                mime_type VARCHAR(64) NOT NULL DEFAULT '',
                estimated_tokens_per_min INT UNSIGNED NOT NULL DEFAULT 1920,
                estimated_audio_tokens INT UNSIGNED NOT NULL DEFAULT 0,
                prompt_tokens INT UNSIGNED NULL,
                completion_tokens INT UNSIGNED NULL,
                total_tokens INT UNSIGNED NULL,
                transcript_char_count INT UNSIGNED NOT NULL DEFAULT 0,
                status VARCHAR(32) NOT NULL DEFAULT 'success',
                error_code VARCHAR(64) NULL,
                model_used VARCHAR(100) NULL,
                latency_ms INT UNSIGNED NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_ai_trans_created (created_at),
                INDEX idx_ai_trans_status (status),
                INDEX idx_ai_trans_user (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    private static function clampInt($value, int $min, int $max, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        $intVal = (int) $value;
        if ($intVal < $min) {
            return $min;
        }
        if ($intVal > $max) {
            return $max;
        }
        return $intVal;
    }
}
