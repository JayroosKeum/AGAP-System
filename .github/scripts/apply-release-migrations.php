<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

try {
    $host = (string) getenv('DB_HOST');
    $database = (string) getenv('DB_NAME');
    $username = (string) getenv('DB_USER');
    $port = filter_var(getenv('DB_PORT') ?: '3306', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    if (!preg_match('/^[a-zA-Z0-9.-]+$/', $host) || !preg_match('/^[a-zA-Z0-9_-]+$/', $database) || $username === '' || $port === false) {
        throw new RuntimeException('Set DB_HOST, DB_NAME, DB_USER and DB_PORT for the target database.');
    }
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10];
    if (getenv('WEBSITE_SITE_NAME') || getenv('DB_SSL_CA')) {
        $ca = getenv('DB_SSL_CA') ?: '/etc/ssl/certs/ca-certificates.crt';
        if (!is_readable($ca)) {
            throw new RuntimeException('The database CA file could not be read.');
        }
        $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
        $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
    }
    $db = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $username, (string) getenv('DB_PASS'), $options);
    if ((string) $db->query('SELECT DATABASE()')->fetchColumn() !== $database) {
        throw new RuntimeException('The selected database does not match DB_NAME.');
    }

    $column = $db->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $columnType = static function (string $table, string $name) use ($column): string {
        $column->execute([$table, $name]);
        return (string) $column->fetchColumn();
    };
    if ($columnType('paanyaya_preparations', 'invitation_number') === '') {
        throw new RuntimeException('Install the earlier Paanyaya invitation migrations first.');
    }

    $legacyColumns = [
        ['settlements', 'settlement_status'],
        ['arbitration_records', 'award_status'],
        ['case_transmittals', 'source_document_id'],
        ['execution_proceedings', 'arbitration_id'],
    ];
    $orderFourReady = static function () use ($legacyColumns, $columnType): bool {
        foreach ($legacyColumns as [$table, $name]) {
            if ($columnType($table, $name) === '') {
                return false;
            }
        }
        return true;
    };
    $blockedMutation = static function (string $sql, array $acceptedStates = ['45000', '42000']) use ($db): bool {
        $ownsTransaction = !$db->inTransaction();
        try {
            if ($ownsTransaction) {
                $db->beginTransaction();
            }
            $db->exec($sql);
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            return false;
        } catch (PDOException $e) {
            if ($ownsTransaction && $db->inTransaction()) {
                $db->rollBack();
            }
            return in_array((string) ($e->errorInfo[0] ?? $e->getCode()), $acceptedStates, true);
        }
    };
    $revisionA1A10Ready = static function () use ($db, $columnType, $blockedMutation): bool {
        $hasColumns = $columnType('complaints', 'deleted_at') !== ''
            && $columnType('complaints', 'assigned_queue') !== ''
            && $columnType('complaints', 'routing_rule_version') !== ''
            && $columnType('complaints', 'resolution_type') !== ''
            && $columnType('cases', 'deleted_at') !== ''
            && $columnType('residents', 'contact_no_hash') !== ''
            && $columnType('residents', 'contact_last4_hash') !== ''
            && $columnType('residents', 'email_hash') !== ''
            && $columnType('users', 'email_hash') !== ''
            && $columnType('users', 'contact_no_hash') !== ''
            && $columnType('audit_trails', 'entry_hash') !== ''
            && $columnType('audit_trails', 'prev_hash') !== ''
            && $columnType('closure_requests', 'failed_verification_attempts') !== ''
            && $columnType('closure_requests', 'locked_until') !== '';
        if (!$hasColumns) {
            return false;
        }
        $hasTables = (bool) $db->query("SHOW TABLES LIKE 'anonymous_concerns'")->fetchColumn()
            && (bool) $db->query("SHOW TABLES LIKE 'closure_requests'")->fetchColumn()
            && (bool) $db->query("SHOW TABLES LIKE 'complaint_routing_logs'")->fetchColumn();
        if (!$hasTables) {
            return false;
        }
        $hasSuperAdmin = (bool) $db->query("SELECT 1 FROM roles WHERE role_name = 'Super Administrator' LIMIT 1")->fetchColumn();
        if (!$hasSuperAdmin) {
            return false;
        }
        $triggers = $db->query("SHOW TRIGGERS LIKE 'audit_trails'")->fetchAll(PDO::FETCH_COLUMN);
        if (in_array('trg_audit_trails_no_update', $triggers, true) && in_array('trg_audit_trails_no_delete', $triggers, true)) {
            return true;
        }
        $auditId = $db->query('SELECT audit_id FROM audit_trails ORDER BY audit_id LIMIT 1')->fetchColumn();
        if ($auditId === false) {
            return false;
        }
        return $blockedMutation('DELETE FROM audit_trails WHERE audit_id = ' . (int) $auditId, ['45000', '42000'])
            && $blockedMutation('UPDATE audit_trails SET action = action WHERE audit_id = ' . (int) $auditId, ['45000']);
    };
    $workflowSnapshotsReady = static function () use ($columnType): bool {
        return strtolower($columnType('paanyayas', 'complainant_name')) === 'varchar(512)'
            && strtolower($columnType('paanyayas', 'invitee_name')) === 'varchar(512)'
            && strtolower($columnType('paanyayas', 'complainant_address')) === 'text'
            && strtolower($columnType('paanyayas', 'complainant_contact_no')) === 'varchar(512)'
            && strtolower($columnType('paanyayas', 'complainant_email')) === 'varchar(512)'
            && strtolower($columnType('paanyayas', 'invitee_address')) === 'text'
            && strtolower($columnType('paanyayas', 'invitee_contact_no')) === 'varchar(512)'
            && strtolower($columnType('paanyayas', 'invitee_email')) === 'varchar(512)'
            && strtolower($columnType('paanyaya_stages', 'invitee_name')) === 'varchar(512)'
            && strtolower($columnType('paanyaya_sessions', 'invitee_name')) === 'varchar(512)'
            && strtolower($columnType('summon_deliveries', 'recipient_name')) === 'varchar(512)';
    };
    $coreImmutabilityReady = static function () use ($db, $blockedMutation): bool {
        $rows = $db->query(
            "SELECT TRIGGER_NAME
             FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE()
               AND TRIGGER_NAME IN (
                   'trg_complaints_no_delete',
                   'trg_cases_no_delete',
                   'trg_audit_trails_no_update',
                   'trg_audit_trails_no_delete'
               )"
        )->fetchAll(PDO::FETCH_COLUMN);
        if (count(array_unique($rows)) === 4) {
            return true;
        }

        // A hardened runtime account intentionally has no TRIGGER privilege,
        // so MySQL hides information_schema.TRIGGERS from it. Verify the same
        // controls with non-destructive mutation probes instead. Every probe is
        // expected to fail before changing data; any unexpected success rolls
        // back and fails the release check.
        $complaintId = $db->query('SELECT complaint_id FROM complaints ORDER BY complaint_id LIMIT 1')->fetchColumn();
        $caseId = $db->query('SELECT case_id FROM cases ORDER BY case_id LIMIT 1')->fetchColumn();
        $auditId = $db->query('SELECT audit_id FROM audit_trails ORDER BY audit_id LIMIT 1')->fetchColumn();
        if ($complaintId === false || $caseId === false || $auditId === false) {
            return false;
        }
        return $blockedMutation('DELETE FROM complaints WHERE complaint_id = ' . (int) $complaintId, ['45000', '42000'])
            && $blockedMutation('DELETE FROM cases WHERE case_id = ' . (int) $caseId, ['45000', '42000'])
            && $blockedMutation('DELETE FROM audit_trails WHERE audit_id = ' . (int) $auditId, ['45000', '42000'])
            && $blockedMutation('UPDATE audit_trails SET action = action WHERE audit_id = ' . (int) $auditId, ['45000']);
    };
    $databaseSecurityEventsReady = static function () use ($db, $columnType, $blockedMutation): bool {
        if ($columnType('database_security_events', 'event_fingerprint') === '') {
            return false;
        }
        $rows = $db->query(
            "SELECT TRIGGER_NAME
             FROM information_schema.TRIGGERS
             WHERE TRIGGER_SCHEMA = DATABASE()
               AND TRIGGER_NAME IN (
                   'trg_database_security_events_no_update',
                   'trg_database_security_events_no_delete'
               )"
        )->fetchAll(PDO::FETCH_COLUMN);
        if (count(array_unique($rows)) === 2) {
            return true;
        }
        $eventId = $db->query('SELECT security_event_id FROM database_security_events ORDER BY security_event_id LIMIT 1')->fetchColumn();
        $ownsProbeTransaction = false;
        if ($eventId === false) {
            try {
                $db->beginTransaction();
                $ownsProbeTransaction = true;
                $fingerprint = hash('sha256', 'agap-release-security-trigger-probe');
                $stmt = $db->prepare(
                    "INSERT INTO database_security_events
                     (event_fingerprint, detected_at, source, operation, target_table, event_message)
                     VALUES (?, NOW(), 'RELEASE_PROBE', 'UPDATE', 'database_security_events', 'Trigger verification probe')"
                );
                $stmt->execute([$fingerprint]);
                $eventId = (int) $db->lastInsertId();
            } catch (Throwable $e) {
                if ($ownsProbeTransaction && $db->inTransaction()) {
                    $db->rollBack();
                }
                return false;
            }
        }
        $ready = $blockedMutation('UPDATE database_security_events SET event_message = event_message WHERE security_event_id = ' . (int) $eventId)
            && $blockedMutation('DELETE FROM database_security_events WHERE security_event_id = ' . (int) $eventId);
        if ($ownsProbeTransaction && $db->inTransaction()) {
            $db->rollBack();
        }
        return $ready;
    };
    if (($argv[1] ?? null) !== '--check-only') {
        if (!(int) $db->query("SELECT GET_LOCK(CONCAT('agap-release:', SHA1(DATABASE())), 30)")->fetchColumn()) {
            throw new RuntimeException('Could not acquire the release migration lock.');
        }
        $migrations = [
            '20261115_002_mediation_pause_decisions.sql' => $columnType('mediation_pause_decisions', 'decision_id') === '',
            '20261115_003_preserve_show_cause_and_cfa_decisions.sql' => !str_contains($columnType('show_cause_evaluations', 'action_taken'), "'Excused'") || $columnType('cfa_records', 'resident_id') === '',
            '20261115_004_order4_settlement_arbitration_transmittal.sql' => !$orderFourReady(),
            '20261115_005_link_paanyaya_threads.sql' => true,
            '20261116_001_link_resident_google_identity.sql' => true,
            '20261124_001_category_case_type_mapping_and_paanyaya_other.sql' => $columnType('complaint_categories', 'default_case_type') === '' || $columnType('paanyayas', 'preliminary_other_category_specification') === '',
            '20261126_001_revision_a1_a10.sql' => !$revisionA1A10Ready(),
            '20261126_002_closure_hardening.sql' => $columnType('closure_requests', 'failed_verification_attempts') === '' || $columnType('closure_requests', 'locked_until') === '',
            '20261126_003_closure_notice_delivery.sql' => $columnType('closure_requests', 'notice_delivery_status') === '',
            '20261126_004_encrypt_names.sql' => $columnType('residents', 'first_name') !== 'varchar(512)' || $columnType('users', 'first_name') !== 'varchar(512)',
            '20261130_001_encrypt_workflow_snapshots.sql' => !$workflowSnapshotsReady(),
            '20261205_001_core_record_immutability.sql' => !$coreImmutabilityReady(),
            '20261205_002_database_security_events.sql' => !$databaseSecurityEventsReady(),
        ];
        $migrationDir = $argv[1] ?? dirname(__DIR__, 2) . '/database/migrations';
        foreach ($migrations as $file => $needed) {
            if (!$needed) {
                continue;
            }
            $sql = file_get_contents($migrationDir . '/' . $file);
            if ($sql === false) {
                throw new RuntimeException('Could not read ' . $file);
            }
            $statement = $db->query($sql);
            while ($statement->nextRowset()) {
                // Drain all results so PDO reports errors in any statement in the file.
            }
            $statement->closeCursor();
            fwrite(STDOUT, "Applied {$file}\n");
        }
    }

    $failedChecks = [];
    if (!$orderFourReady()) $failedChecks[] = 'order_four';
    if (!$revisionA1A10Ready()) $failedChecks[] = 'revision_a1_a10';
    if (!$workflowSnapshotsReady()) $failedChecks[] = 'workflow_snapshots';
    if (!$coreImmutabilityReady()) $failedChecks[] = 'core_immutability';
    if (!$databaseSecurityEventsReady()) $failedChecks[] = 'database_security_events';
    if ($columnType('closure_requests', 'notice_delivery_status') === '') $failedChecks[] = 'closure_notice_delivery_status';
    if ($columnType('closure_requests', 'notice_delivery_channels') === '') $failedChecks[] = 'closure_notice_delivery_channels';
    if ($columnType('residents', 'first_name') !== 'varchar(512)' || $columnType('users', 'first_name') !== 'varchar(512)') $failedChecks[] = 'encrypt_names';
    if ($columnType('paanyayas', 'parent_paanyaya_id') === '') $failedChecks[] = 'paanyaya_threads';
    if ($columnType('mediation_pause_decisions', 'decision_id') === '') $failedChecks[] = 'mediation_pause_decisions';
    if (!str_contains($columnType('show_cause_evaluations', 'action_taken'), "'Excused'")) $failedChecks[] = 'show_cause_excused';
    if ($columnType('cfa_records', 'resident_id') === '') $failedChecks[] = 'cfa_resident_id';
    if ($columnType('users', 'google_subject') === '') $failedChecks[] = 'google_subject';
    if (!$db->query("SHOW INDEX FROM users WHERE Key_name = 'uq_users_google_subject' AND Non_unique = 0")->fetch()) $failedChecks[] = 'uq_users_google_subject';
    if ($failedChecks !== []) {
        throw new RuntimeException('The target schema failed the release checks: ' . implode(', ', $failedChecks));
    }
    fwrite(STDOUT, "Release schema verified.\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'Release schema check failed: ' . ($e instanceof PDOException ? 'database error ' . $e->getCode() : $e->getMessage()) . PHP_EOL);
    exit(1);
}
