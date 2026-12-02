<?php

declare(strict_types=1);

require_once __DIR__ . '/OfflineSyncService.php';

/**
 * Serializes concurrent mutations per actor/entity and suppresses rapid
 * accidental duplicate submissions via persistent DB idempotency keys or short payload windows.
 */
final class IdempotencyService
{
    private const KEY_TTL_SECONDS = 300;
    private const DEFAULT_PAYLOAD_WINDOW_SECONDS = 6;

    public static function extractClientKey(array $payload = []): string
    {
        $raw = (string) ($_SERVER['HTTP_X_AGAP_IDEMPOTENCY_KEY'] ?? ($payload['_agap_idempotency_key'] ?? ''));
        $clean = preg_replace('/[^a-zA-Z0-9._:-]/', '', trim($raw));
        return substr((string) $clean, 0, 96);
    }

    /**
     * @template T of array
     * @param callable(): array $callback
     */
    public static function run(PDO $db, string $scope, int $userId, array $payload, callable $callback, array $options = []): array
    {
        $clientKey = self::extractClientKey($payload);
        $lockPayload = !empty($options['lock_payload']);
        $payloadWindow = max(1, (int) ($options['window_seconds'] ?? self::DEFAULT_PAYLOAD_WINDOW_SECONDS));
        $entityId = (string) ($options['entity_id'] ?? '');
        $lockSuffix = $entityId !== '' ? ($scope . ':' . $userId . ':' . $entityId) : ($scope . ':' . $userId);
        $lockName = 'agap_idem_' . substr(sha1($lockSuffix), 0, 48);

        $cacheDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agap-idempotency-cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0770, true);
        }

        $clientCacheFile = $clientKey !== ''
            ? $cacheDir . DIRECTORY_SEPARATOR . 'key_' . sha1($scope . ':' . $userId . ':' . $clientKey) . '.json'
            : null;
        $payloadHash = $lockPayload ? self::hashPayload($scope, $userId, $payload) : '';
        $payloadCacheFile = $lockPayload
            ? $cacheDir . DIRECTORY_SEPARATOR . 'pay_' . $payloadHash . '.json'
            : null;

        $acquiredLock = self::acquireLock($db, $lockName);
        try {
            if ($clientCacheFile !== null) {
                $cached = self::readCache($clientCacheFile, self::KEY_TTL_SECONDS);
                if (is_array($cached) && !empty($cached['success'])) {
                    $cached['idempotent_replay'] = true;
                    return $cached;
                }
                if ($clientKey !== '') {
                    $dbCached = OfflineSyncService::lookupIdempotencyKey($db, $scope, $userId, $clientKey);
                    if (is_array($dbCached) && !empty($dbCached['success'])) {
                        $dbCached['idempotent_replay'] = true;
                        return $dbCached;
                    }
                }
            }

            if ($payloadCacheFile !== null) {
                $cached = self::readCache($payloadCacheFile, $payloadWindow);
                if (is_array($cached) && !empty($cached['success'])) {
                    $cached['duplicate_suppressed'] = true;
                    return $cached;
                }
            }

            $result = $callback();
            if (is_array($result) && !empty($result['success'])) {
                if ($clientCacheFile !== null) {
                    self::writeCache($clientCacheFile, $result);
                    if ($clientKey !== '') {
                        OfflineSyncService::storeIdempotencyKey($db, $scope, $userId, $clientKey, $result);
                    }
                }
                if ($payloadCacheFile !== null) {
                    self::writeCache($payloadCacheFile, $result);
                }
            }

            return $result;
        } finally {
            if ($acquiredLock) {
                self::releaseLock($db, $lockName);
            }
        }
    }

    private static function hashPayload(string $scope, int $userId, array $payload): string
    {
        $filtered = $payload;
        unset($filtered['csrf_token'], $filtered['_agap_idempotency_key'], $filtered['_t']);
        self::normalizeRecursive($filtered);
        return sha1($scope . ':' . $userId . ':' . json_encode($filtered, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function normalizeRecursive(array &$data): void
    {
        ksort($data);
        foreach ($data as &$value) {
            if (is_array($value)) {
                self::normalizeRecursive($value);
            } elseif (is_string($value)) {
                $value = trim($value);
            }
        }
        unset($value);
    }

    private static function readCache(string $path, int $maxAgeSeconds): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $mtime = @filemtime($path);
        if ($mtime === false || (time() - $mtime) > $maxAgeSeconds) {
            @unlink($path);
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function writeCache(string $path, array $result): void
    {
        $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            @file_put_contents($path, $encoded, LOCK_EX);
        }
    }

    private static function acquireLock(PDO $db, string $lockName): bool
    {
        try {
            $stmt = $db->prepare('SELECT GET_LOCK(?, 10)');
            $stmt->execute([$lockName]);
            return ((int) $stmt->fetchColumn()) === 1;
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function releaseLock(PDO $db, string $lockName): void
    {
        try {
            $stmt = $db->prepare('SELECT RELEASE_LOCK(?)');
            $stmt->execute([$lockName]);
        } catch (Throwable $e) {
            // Connection cleanup releases session locks automatically.
        }
    }
}
