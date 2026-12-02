-- Resident Anti-Spam & Online Filing Control storage + policy settings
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_settings (setting_key, setting_value, description)
VALUES
    ('resident_submission_cooldown_seconds', '0', 'Cooldown in seconds between resident online complaint submissions (0 disables automatic cooldown).'),
    ('resident_max_strikes', '3', 'Number of spam/rejection strikes before automatic temporary filing lock.');
