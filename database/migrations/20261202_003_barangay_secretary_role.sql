-- Barangay Secretary role registration, local seeded user, and Purok & Blocks defaults.
-- Idempotent migration for existing databases.

-- 1. Register Barangay Secretary role
INSERT INTO roles (role_name) VALUES ('Barangay Secretary')
ON DUPLICATE KEY UPDATE role_name = VALUES(role_name);

-- 2. Seed local Barangay Secretary account (default local seed password: PassTumana2026!)
INSERT INTO users (
    first_name,
    middle_name,
    last_name,
    username,
    email,
    contact_no,
    password_hash,
    role_id,
    status,
    notification_audio,
    notification_inbox,
    preferred_language
)
SELECT
    'Pamela',
    'D.',
    'Consulta',
    'p.consulta',
    'secretary@agap.test',
    '09171234569',
    '$2y$12$poLM7m4KluD/WLCixCJi8.TSKxaEIthqba6uIhZHiib62Bbu1bZnC',
    roles.role_id,
    'Active',
    1,
    1,
    'fil'
FROM roles
WHERE roles.role_name = 'Barangay Secretary'
  AND NOT EXISTS (
      SELECT 1 FROM users WHERE users.username = 'p.consulta'
  );

-- 3. Seed structured Purok & Blocks master list if missing or empty
INSERT INTO system_settings (setting_key, setting_value, description)
VALUES (
    'barangay_puroks',
    '[{"name":"Purok 1","blocks":"Block 1 – Block 4 (Basketball Court / Sampaguita)"},{"name":"Purok 2","blocks":"Block 1 – Block 5 (Acacia St.)"},{"name":"Purok 3","blocks":"Block 1 – Block 3 (Molave & Mahogany St.)"},{"name":"Purok 4","blocks":"Block 1 – Block 4 (Rosal & Sampaguita)"},{"name":"Purok 5","blocks":"Kamagong St."},{"name":"Purok 6","blocks":"Narra St."},{"name":"Purok 7","blocks":"Block 1 – Block 3"}]',
    'Official Puroks and Blocks/Streets of Barangay Tumana'
)
ON DUPLICATE KEY UPDATE
    setting_value = IF(setting_value IS NULL OR setting_value = '' OR setting_value = '[]', VALUES(setting_value), setting_value);
