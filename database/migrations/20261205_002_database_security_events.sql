-- Append-only evidence stream for blocked direct-database mutations.
-- The blocking trigger cannot write its own durable log because SIGNAL rolls
-- back transactional work. MySQL/Azure audit output is therefore imported by
-- the AGAP security-event collector after the rejected statement completes.

CREATE TABLE IF NOT EXISTS database_security_events (
    security_event_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_fingerprint CHAR(64) NOT NULL,
    detected_at DATETIME NOT NULL,
    source VARCHAR(32) NOT NULL,
    database_account VARCHAR(128) NULL,
    source_host VARCHAR(255) NULL,
    operation VARCHAR(16) NOT NULL,
    target_table VARCHAR(64) NOT NULL,
    record_reference VARCHAR(128) NULL,
    sql_state CHAR(5) NULL,
    mysql_errno INT NULL,
    event_message VARCHAR(512) NOT NULL,
    query_hash CHAR(64) NULL,
    metadata_json JSON NULL,
    collected_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (security_event_id),
    UNIQUE KEY uq_database_security_event_fingerprint (event_fingerprint),
    KEY idx_database_security_events_detected (detected_at),
    KEY idx_database_security_events_target (target_table, operation)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TRIGGER IF EXISTS trg_database_security_events_no_update;
DROP TRIGGER IF EXISTS trg_database_security_events_no_delete;

CREATE TRIGGER trg_database_security_events_no_update
BEFORE UPDATE ON database_security_events
FOR EACH ROW
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Database security events are immutable. UPDATE is prohibited.';

CREATE TRIGGER trg_database_security_events_no_delete
BEFORE DELETE ON database_security_events
FOR EACH ROW
SIGNAL SQLSTATE '45000'
    SET MESSAGE_TEXT = 'Database security events are immutable. DELETE is prohibited.';
