-- Configure City Mayor, Population, Land Area, and Barangay IRA for LTIA Form 06
INSERT INTO system_settings (setting_key, setting_value)
VALUES
    ('mayor_name', 'MARJORIE ANN TEODORO'),
    ('barangay_population', '60,000+'),
    ('land_area', '191.4 Hectares'),
    ('barangay_ira', '₱63M+')
ON DUPLICATE KEY UPDATE
    setting_value = VALUES(setting_value);
