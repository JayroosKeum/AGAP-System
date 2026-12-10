<?php

declare(strict_types=1);
require_once __DIR__ . '/PiiCryptoService.php';

/**
 * Protect names at the shared PDO boundary, including older parameterized writers.
 * Existing SQL captions (CONCAT/GROUP_CONCAT) remain readable to authorized callers.
 * Sensitive contact/address snapshots are protected here as a final write-boundary
 * safeguard in addition to model-level encryption. Raw ciphertext is available
 * explicitly to migration/verification queries with /* pii:raw * /.
 */
final class PiiNameStatement extends PDOStatement
{
    private ?array $protectedParameters = null;
    private ?array $readableColumns = null;
    private int $defaultFetchMode = PDO::FETCH_ASSOC;
    private array $defaultFetchArgs = [];

    // Only computed person-name captions may contain several encrypted names.
    // A stored narrative aliased to one of these still has a source table and
    // must not be treated as a computed name.
    private const NAME_CAPTIONS = [
        'name', 'full_name', 'display_name', 'parties', 'complainant_name', 'complainant_names',
        'respondent_name', 'respondent_names', 'resident_name', 'member_name', 'officer_name',
        'approver_name', 'attested_by_name', 'attesting_officer_name', 'author_name',
        'bpso_reviewer_name', 'chairman_name', 'chairperson_name', 'challenged_name', 'decided_by_name', 'deleted_by_name',
        'encoded_by_name', 'encoder_name', 'evaluated_by_name', 'evaluator_name',
        'finalized_by_name', 'generated_by_name', 'head_name', 'issued_by_name', 'liso_officer_name', 'liso_reviewer_name', 'pb_name',
        'prepared_by_name', 'presider_name', 'presiding_officer_name', 'ready_by_name',
        'recorded_by_name', 'referring_officer_name', 'released_by_name', 'replacement_name',
        'repudiated_by_name', 'repudiating_party_name', 'resolver_name', 'reviewed_by_name',
        'scheduled_by_name', 'secretary_name', 'served_by_name', 'server_name', 'serving_officer', 'serving_officer_name',
        'sub_name', 'substitute_name', 'substitute_presider_name', 'target_party_name',
        'transmitting_officer_name', 'updated_by_name', 'uploaded_by_name', 'user_name',
    ];

    /**
     * Central write-boundary protection for sensitive columns. Model-level
     * encryption remains supported; encrypt() is idempotent for ciphertext.
     */
    private const PROTECTED_COLUMNS = [
        'residents' => [
            'first_name' => 'name', 'middle_name' => 'name', 'last_name' => 'name', 'suffix' => 'name',
            'contact_no' => 'enc', 'email' => 'enc', 'address' => 'enc', 'house_street' => 'enc',
        ],
        'users' => [
            'first_name' => 'name', 'middle_name' => 'name', 'last_name' => 'name',
            'email' => 'enc', 'contact_no' => 'enc',
        ],
        'complaint_parties' => [
            'guardian_name' => 'enc', 'guardian_contact' => 'enc', 'guardian_address' => 'enc',
        ],
        'paanyayas' => [
            'complainant_name' => 'name', 'invitee_name' => 'name',
            'complainant_address' => 'enc', 'complainant_contact_no' => 'enc', 'complainant_email' => 'enc',
            'invitee_address' => 'enc', 'invitee_contact_no' => 'enc', 'invitee_email' => 'enc',
        ],
        'paanyaya_stages' => ['invitee_name' => 'name'],
        'paanyaya_sessions' => ['invitee_name' => 'name'],
        'summon_deliveries' => ['recipient_name' => 'name', 'service_address' => 'enc'],
    ];

    private function protectedParameters(): array
    {
        if ($this->protectedParameters !== null) return $this->protectedParameters;
        $this->protectedParameters = [];
        $sql = $this->queryString;
        if (str_contains($sql, '/* pii:raw */')) return [];
        $tablePattern = implode('|', array_map(static fn (string $table): string => preg_quote($table, '/'), array_keys(self::PROTECTED_COLUMNS)));
        if (preg_match('/\bINSERT\s+INTO\s+`?(' . $tablePattern . ')`?\s*\(([^)]+)\)\s*VALUES\s*\(/is', $sql, $match, PREG_OFFSET_CAPTURE)) {
            $table = strtolower($match[1][0]);
            $protectedColumns = self::PROTECTED_COLUMNS[$table] ?? [];
            $columns = array_map(static fn ($column) => strtolower(trim($column, " \t\r\n`")), explode(',', $match[2][0]));
            $valuesStart = $match[0][1] + strlen($match[0][0]);
            $values = self::valueExpressions(substr($sql, $valuesStart));
            $parameter = 0;
            foreach ($values as $index => $expression) {
                $kind = $protectedColumns[$columns[$index] ?? ''] ?? null;
                if ($kind !== null) {
                    if (trim($expression) === '?') $this->protectedParameters[$parameter] = $kind;
                    elseif (preg_match('/^:\w+$/', trim($expression))) $this->protectedParameters[trim($expression)] = $kind;
                }
                $parameter += substr_count($expression, '?');
            }
        } elseif (preg_match('/\bUPDATE\s+`?(' . $tablePattern . ')`?\b/is', $sql, $tableMatch)) {
            $table = strtolower($tableMatch[1]);
            $protectedColumns = self::PROTECTED_COLUMNS[$table] ?? [];
            // Only assignments in SET; never encrypt parameters used for WHERE IDs.
            if (preg_match('/\bSET\b/i', $sql, $setMatch, PREG_OFFSET_CAPTURE)) {
                $setStart = $setMatch[0][1];
                $where = preg_match('/\bWHERE\b/i', $sql, $whereMatch, PREG_OFFSET_CAPTURE, $setStart + 3) ? $whereMatch[0][1] : false;
                $set = substr($sql, $setStart, $where === false ? null : $where - $setStart);
                $columnPattern = implode('|', array_map(static fn (string $column): string => preg_quote($column, '/'), array_keys($protectedColumns)));
                preg_match_all('/`?(' . $columnPattern . ')`?\s*=\s*(\?|:\w+)/i', $set, $assignments, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
                foreach ($assignments as $assignment) {
                    $placeholder = $assignment[2][0];
                    $key = $placeholder === '?' ? substr_count(substr($sql, 0, $setStart + $assignment[2][1]), '?') : $placeholder;
                    $this->protectedParameters[$key] = $protectedColumns[strtolower($assignment[1][0])] ?? 'enc';
                }
            }
        }
        return $this->protectedParameters;
    }

    /** Split one VALUES tuple without splitting commas inside strings/functions. */
    private static function valueExpressions(string $sql): array
    {
        $parts = []; $part = ''; $depth = 0; $quote = null;
        for ($i = 0, $length = strlen($sql); $i < $length; $i++) {
            $ch = $sql[$i];
            if ($quote !== null) {
                $part .= $ch;
                if ($ch === '\\' && $i + 1 < $length) $part .= $sql[++$i];
                elseif ($ch === $quote) {
                    if (($sql[$i + 1] ?? '') === $quote) $part .= $sql[++$i];
                    else $quote = null;
                }
            } elseif ($ch === "'" || $ch === '"') { $quote = $ch; $part .= $ch;
            } elseif ($ch === '(') { $depth++; $part .= $ch;
            } elseif ($ch === ')' && $depth === 0) { $parts[] = $part; break;
            } elseif ($ch === ')') { $depth--; $part .= $ch;
            } elseif ($ch === ',' && $depth === 0) { $parts[] = $part; $part = '';
            } else $part .= $ch;
        }
        return $parts;
    }

    private function protect(mixed $parameter, mixed $value): mixed
    {
        $parameters = $this->protectedParameters();
        $key = is_int($parameter) ? $parameter : ':' . ltrim((string) $parameter, ':');
        $kind = $parameters[$key] ?? null;
        if ($kind === null || $value === null || $value === '') return $value;
        $crypto = new PiiCryptoService();
        return $kind === 'name' ? $crypto->encryptName((string) $value) : $crypto->encrypt((string) $value);
    }

    public function execute(?array $params = null): bool
    {
        $this->readableColumns = null;
        if ($params !== null) foreach ($params as $key => $value) $params[$key] = $this->protect($key, $value);
        return parent::execute($params);
    }

    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        return parent::bindValue($param, $this->protect(is_int($param) ? $param - 1 : $param, $value), $type);
    }

    /** Match result columns, never the contents of arbitrary returned text. */
    private function readableColumns(): array
    {
        if ($this->readableColumns !== null) return $this->readableColumns;
        $this->readableColumns = [];
        if (str_contains($this->queryString, '/* pii:raw */')) return [];
        $protectedTables = array_keys(self::PROTECTED_COLUMNS);
        $protectedTablePattern = implode('|', array_map(static fn (string $table): string => preg_quote($table, '/'), $protectedTables));
        $protectedSources = [];
        preg_match_all('/\b(?:FROM|JOIN)\s+`?(' . $protectedTablePattern . ')`?(?:\s+(?:AS\s+)?`?([a-z_][a-z0-9_]*)`?)?/i', $this->queryString, $sources, PREG_SET_ORDER);
        foreach ($sources as $source) {
            $table = strtolower($source[1]);
            $protectedSources[$table] = $table;
            if (!empty($source[2])) $protectedSources[strtolower($source[2])] = $table;
        }
        for ($column = 0; $column < $this->columnCount(); $column++) {
            $meta = $this->getColumnMeta($column);
            if ($meta === false) continue;
            $field = strtolower($meta['name']);
            $metadataSource = strtolower((string) ($meta['table'] ?? ''));
            $sourceTable = $protectedSources[$metadataSource] ?? (isset(self::PROTECTED_COLUMNS[$metadataSource]) ? $metadataSource : null);
            $directKind = $sourceTable === null ? null : (self::PROTECTED_COLUMNS[$sourceTable][$field] ?? null);
            // MySQL exposes an aliased direct column under its result label
            // (for example first_name AS substitute_first_name). Retain name
            // decryption when metadata still identifies users/residents as the
            // source, while a same-named literal has an empty source table.
            if ($directKind === null
                && in_array($sourceTable, ['users', 'residents'], true)
                && preg_match('/(?:^|_)(?:first_name|middle_name|last_name|suffix)$/', $field) === 1) {
                $directKind = 'name';
            }
            $computedName = ($meta['table'] ?? '') === ''
                && $sources !== []
                && preg_match('/\b(?:first_name|middle_name|last_name)\b/i', $this->queryString)
                && (in_array($field, self::NAME_CAPTIONS, true)
                    // Existing scalar name queries do not all declare an alias.
                    || (preg_match('/^(?:trim|concat|concat_ws|coalesce)\s*\(/i', $field)
                        && preg_match('/\b(?:first_name|middle_name|last_name)\b/i', $field)));
            // Do not infer encryption from a result label alone. A literal or
            // computed value may intentionally reuse a protected column name;
            // only metadata tied to a protected source table may be decrypted.
            $kind = $directKind ?? ($computedName ? 'caption' : null);
            $this->readableColumns[$column] = $kind;
            // PDO associative rows keep the last column with a duplicate label.
            $this->readableColumns[$meta['name']] = $kind;
        }
        return $this->readableColumns;
    }

    private function readableValue(mixed $value, string|int $column): mixed
    {
        $kind = $this->readableColumns()[$column] ?? null;
        if ($kind === null || !is_string($value)) return $value;
        if (($kind === 'name' || $kind === 'caption') && str_contains($value, 'name:v1:')) {
            $crypto = new PiiCryptoService();
            if ($kind === 'name') {
                $value = $crypto->decrypt($value);
            } else {
                $value = preg_replace_callback('/name:v1:[A-Za-z0-9+\/=]+/', static function (array $match) use ($crypto): string {
                    try {
                        return (string) $crypto->decrypt($match[0]);
                    } catch (Throwable $e) {
                        error_log('PiiNameStatement caption token decrypt failed: ' . $e->getMessage());
                        return '';
                    }
                }, $value) ?? '';
                $value = trim((string) (preg_replace('/\s{2,}/', ' ', $value) ?? $value));
            }
        }
        if (is_string($value) && (str_contains($value, 'enc:v1:') || str_contains($value, 'name:v1:'))) {
            return PiiCryptoService::decryptStringTokens($value);
        }
        return $value;
    }

    private function readableRow(mixed $value, int $columnOffset = 0): mixed
    {
        if (is_array($value)) {
            foreach ($value as $field => $item) $value[$field] = $this->readableValue($item, is_int($field) ? $field + $columnOffset : $field);
        } elseif ($value instanceof stdClass) {
            foreach ($value as $field => $item) $value->$field = $this->readableValue($item, $field);
        }
        return $value;
    }

    #[\ReturnTypeWillChange]
    public function setFetchMode(int $mode, mixed ...$args): bool
    {
        $success = parent::setFetchMode($mode, ...$args);
        if ($success) { $this->defaultFetchMode = $mode; $this->defaultFetchArgs = $args; }
        return $success;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
    {
        $value = parent::fetch($mode, $cursorOrientation, $cursorOffset);
        $effectiveMode = $mode === PDO::FETCH_DEFAULT ? $this->defaultFetchMode : $mode;
        return $effectiveMode === PDO::FETCH_COLUMN
            ? $this->readableValue($value, $mode === PDO::FETCH_DEFAULT ? ($this->defaultFetchArgs[0] ?? 0) : 0)
            : $this->readableRow($value);
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        $effectiveMode = $mode === PDO::FETCH_DEFAULT ? $this->defaultFetchMode : $mode;
        $effectiveArgs = $mode === PDO::FETCH_DEFAULT ? $this->defaultFetchArgs : $args;
        $baseMode = $effectiveMode & 0xffff;
        $unique = ($effectiveMode & PDO::FETCH_UNIQUE) === PDO::FETCH_UNIQUE;
        $grouped = !$unique && ($effectiveMode & PDO::FETCH_GROUP) === PDO::FETCH_GROUP;
        $result = [];
        foreach ($rows as $key => $value) {
            if ($baseMode === PDO::FETCH_KEY_PAIR) {
                $result[$this->readableValue($key, 0)] = $this->readableValue($value, 1);
            } elseif ($unique || $grouped) {
                $key = $this->readableValue($key, 0);
                if ($unique) $result[$key] = $baseMode === PDO::FETCH_COLUMN
                    ? $this->readableValue($value, $effectiveArgs[0] ?? 1) : $this->readableRow($value, 1);
                else foreach ($value as $item) $result[$key][] = $baseMode === PDO::FETCH_COLUMN
                    ? $this->readableValue($item, $effectiveArgs[0] ?? 1) : $this->readableRow($item, 1);
            } else {
                $result[$key] = $baseMode === PDO::FETCH_COLUMN
                    ? $this->readableValue($value, $effectiveArgs[0] ?? 0) : $this->readableRow($value);
            }
        }
        return $result;
    }

    public function fetchColumn(int $column = 0): mixed
    { return $this->readableValue(parent::fetchColumn($column), $column); }
}
