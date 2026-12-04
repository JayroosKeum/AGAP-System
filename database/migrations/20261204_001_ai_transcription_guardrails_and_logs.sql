-- AI Verbal Complaint Transcription Guardrails & Usage Monitoring
-- Adds ai_transcription_logs table and configurable rate/length/token caps in system_settings.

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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES
    ('ai_transcription_max_duration_sec', '120', 'Maximum audio recording duration in seconds for AI transcription (30-180s)'),
    ('ai_transcription_max_chars', '15000', 'Maximum character limit for transcribed text and complaint narratives (1000-15000)'),
    ('ai_transcription_tokens_per_minute', '1920', 'Estimated Gemini token consumption per minute of speech audio (500-10000)');
