<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

final class DatabaseSecurityEventService
{
    private const ALLOWED_OPERATIONS = ['DELETE', 'UPDATE', 'TRUNCATE', 'DROP', 'ALTER'];
    private const PROTECTED_TABLES = ['complaints', 'cases', 'audit_trails', 'database_security_events'];

    private PDO $db;

    public function __construct(?PDO $connection = null)
    {
        $this->db = $connection ?? (new Database())->connect();
    }

    /**
     * Store normalized evidence from a rejected database statement. Raw SQL is
     * deliberately never persisted because it can contain case PII.
     *
     * @param array<string, mixed> $event
     */
    public function record(array $event): bool
    {
        $operation = strtoupper(trim((string) ($event['operation'] ?? '')));
        $targetTable = strtolower(trim((string) ($event['target_table'] ?? $event['table_name'] ?? '')));
        if (!in_array($operation, self::ALLOWED_OPERATIONS, true)) {
            throw new InvalidArgumentException('Unsupported database security operation.');
        }
        if (!in_array($targetTable, self::PROTECTED_TABLES, true)) {
            throw new InvalidArgumentException('The event does not target an AGAP protected table.');
        }

        $detectedAt = $this->normalizeDate((string) ($event['detected_at'] ?? ''));
        $source = $this->bounded($event['source'] ?? 'AGAP', 32) ?: 'AGAP';
        $databaseAccount = $this->nullableBounded($event['database_account'] ?? $event['db_account'] ?? null, 128);
        $sourceHost = $this->nullableBounded($event['source_host'] ?? $event['ip_address'] ?? null, 255);
        $recordReference = $this->nullableBounded($event['record_reference'] ?? null, 128);
        $sqlState = strtoupper(trim((string) ($event['sqlstate'] ?? '')));
        $sqlState = preg_match('/^[0-9A-Z]{5}$/', $sqlState) === 1 ? $sqlState : null;
        $mysqlErrno = isset($event['mysql_errno']) && is_numeric($event['mysql_errno']) ? (int) $event['mysql_errno'] : null;
        $message = $this->bounded($event['message'] ?? $event['event_message'] ?? 'Blocked database mutation', 512);
        $queryHash = strtolower(trim((string) ($event['query_hash'] ?? '')));
        if ($queryHash === '' && isset($event['sql_text']) && is_string($event['sql_text'])) {
            $queryHash = hash('sha256', $event['sql_text']);
        }
        $queryHash = preg_match('/^[a-f0-9]{64}$/', $queryHash) === 1 ? $queryHash : null;

        $metadata = isset($event['metadata']) && is_array($event['metadata']) ? $event['metadata'] : [];
        unset($metadata['sql_text'], $metadata['query'], $metadata['statement']);
        $metadataJson = $metadata !== []
            ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
            : null;

        $fingerprintMaterial = [
            'detected_at' => $detectedAt,
            'source' => $source,
            'database_account' => $databaseAccount,
            'source_host' => $sourceHost,
            'operation' => $operation,
            'target_table' => $targetTable,
            'record_reference' => $recordReference,
            'sqlstate' => $sqlState,
            'mysql_errno' => $mysqlErrno,
            'message' => $message,
            'query_hash' => $queryHash,
            'external_event_id' => $event['external_event_id'] ?? null,
        ];
        $fingerprint = hash('sha256', (string) json_encode($fingerprintMaterial, JSON_UNESCAPED_SLASHES));

        $stmt = $this->db->prepare(
            'INSERT IGNORE INTO database_security_events
             (event_fingerprint, detected_at, source, database_account, source_host, operation,
              target_table, record_reference, sql_state, mysql_errno, event_message, query_hash, metadata_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $fingerprint,
            $detectedAt,
            $source,
            $databaseAccount,
            $sourceHost,
            $operation,
            $targetTable,
            $recordReference,
            $sqlState,
            $mysqlErrno,
            $message,
            $queryHash,
            $metadataJson,
        ]);
        return $stmt->rowCount() === 1;
    }

    public function recordBlockedException(
        PDOException $exception,
        string $operation,
        string $targetTable,
        ?string $recordReference = null,
        string $source = 'AGAP'
    ): bool {
        return $this->record([
            'detected_at' => date('Y-m-d H:i:s'),
            'source' => $source,
            'database_account' => $this->db->query('SELECT CURRENT_USER()')->fetchColumn() ?: null,
            'source_host' => $_SERVER['REMOTE_ADDR'] ?? 'local-cli',
            'operation' => $operation,
            'target_table' => $targetTable,
            'record_reference' => $recordReference,
            'sqlstate' => $exception->errorInfo[0] ?? $exception->getCode(),
            'mysql_errno' => $exception->errorInfo[1] ?? null,
            'message' => $exception->errorInfo[2] ?? $exception->getMessage(),
        ]);
    }

    private function normalizeDate(string $value): string
    {
        if ($value === '') {
            return date('Y-m-d H:i:s');
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            throw new InvalidArgumentException('Invalid security-event timestamp.', 0, $e);
        }
    }

    /** @param mixed $value */
    private function bounded($value, int $limit): string
    {
        return mb_substr(trim((string) $value), 0, $limit);
    }

    /** @param mixed $value */
    private function nullableBounded($value, int $limit): ?string
    {
        $normalized = $this->bounded($value, $limit);
        return $normalized === '' ? null : $normalized;
    }
}
