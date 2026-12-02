-- Enforce 15-minute default idle session timeout per RA 10173 / Chapter 3 REQ020
INSERT INTO system_settings (setting_key, setting_value, description)
VALUES ('session_inactivity_timeout_min', '15', 'Auto-logout idle sessions after specified inactive duration in minutes')
ON DUPLICATE KEY UPDATE
    setting_value = IF(setting_value = '30' OR setting_value = '', '15', setting_value);
