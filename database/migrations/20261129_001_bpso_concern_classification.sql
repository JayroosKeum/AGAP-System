SET @sql = IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND COLUMN_NAME = 'concern_type') = 0,
    "ALTER TABLE complaints ADD COLUMN concern_type ENUM('Unclassified','Complaint','Grievance') NOT NULL DEFAULT 'Unclassified' AFTER intake_source",
    'SELECT 1'
); PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND COLUMN_NAME = 'identity_submission_mode') = 0,
    "ALTER TABLE complaints ADD COLUMN identity_submission_mode ENUM('Registered','Withheld') NOT NULL DEFAULT 'Registered' AFTER concern_type",
    'SELECT 1'
); PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'complaints' AND INDEX_NAME = 'idx_complaints_bpso_concern_type') = 0,
    'ALTER TABLE complaints ADD KEY idx_complaints_bpso_concern_type (concern_type, bpso_status, created_at)',
    'SELECT 1'
); PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
