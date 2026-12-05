<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../config/database.php';

/**
 * Creates/rotates a least-privilege AGAP runtime account without printing its
 * password. Run with a migration/admin account in DB_* and either provide
 * AGAP_DB_APP_PASSWORD or pass --generate-password --write-env for local use.
 */
try {
    $options = getopt('', ['app-user::', 'app-host::', 'generate-password', 'write-env']);
    $appUser = trim((string) ($options['app-user'] ?? 'agap_app'));
    $appHost = trim((string) ($options['app-host'] ?? 'localhost'));
    if (!preg_match('/^[A-Za-z0-9_]{1,32}$/', $appUser)) {
        throw new RuntimeException('The application database username is invalid.');
    }
    if (!preg_match('/^[A-Za-z0-9._%-]{1,255}$/', $appHost)) {
        throw new RuntimeException('The application database host is invalid.');
    }

    $password = (string) getenv('AGAP_DB_APP_PASSWORD');
    if ($password === '' && array_key_exists('generate-password', $options)) {
        $password = rtrim(strtr(base64_encode(random_bytes(36)), '+/', '-_'), '=') . '!aA7';
    }
    if (strlen($password) < 20
        || preg_match('/[a-z]/', $password) !== 1
        || preg_match('/[A-Z]/', $password) !== 1
        || preg_match('/[0-9]/', $password) !== 1
        || preg_match('/[^A-Za-z0-9]/', $password) !== 1) {
        throw new RuntimeException('AGAP_DB_APP_PASSWORD must be at least 20 characters and include upper, lower, number, and symbol characters.');
    }

    $databaseConfig = new Database(); // Loads ignored local .env values into the CLI environment.
    $adminUser = trim((string) getenv('AGAP_DB_ADMIN_USER'));
    if ($adminUser !== '') {
        $adminPassword = (string) getenv('AGAP_DB_ADMIN_PASSWORD');
        $allowLegacyBlankAdmin = strtolower((string) getenv('APP_ENV')) === 'test'
            && (string) getenv('AGAP_ALLOW_INSECURE_TEST_DB') === '1';
        if ($adminPassword === '' && !$allowLegacyBlankAdmin) {
            throw new RuntimeException('AGAP_DB_ADMIN_PASSWORD cannot be blank outside the one-time local test migration.');
        }
        $adminHost = (string) ($_SERVER['DB_HOST'] ?? $_ENV['DB_HOST'] ?? '127.0.0.1');
        $adminPort = (int) ($_SERVER['DB_PORT'] ?? $_ENV['DB_PORT'] ?? 3306);
        $adminDatabase = (string) ($_SERVER['DB_NAME'] ?? $_ENV['DB_NAME'] ?? 'agap_db');
        $db = new PDO(
            "mysql:host={$adminHost};port={$adminPort};dbname={$adminDatabase};charset=utf8mb4",
            $adminUser,
            $adminPassword,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } else {
        $db = $databaseConfig->connect();
    }
    $database = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
        throw new RuntimeException('The selected database name is invalid.');
    }

    $account = "'" . str_replace("'", "''", $appUser) . "'@'" . str_replace("'", "''", $appHost) . "'";
    $quotedPassword = $db->quote($password);
    $quotedDatabase = '`' . str_replace('`', '``', $database) . '`';

    $db->exec("CREATE USER IF NOT EXISTS {$account} IDENTIFIED BY {$quotedPassword}");
    $db->exec("ALTER USER {$account} IDENTIFIED BY {$quotedPassword}");
    $db->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM {$account}");
    $db->exec("GRANT SELECT, INSERT, UPDATE, CREATE, CREATE TEMPORARY TABLES ON {$quotedDatabase}.* TO {$account}");

    $deleteTables = $db->query(
        "SELECT TABLE_NAME
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_TYPE = 'BASE TABLE'
           AND TABLE_NAME NOT IN ('complaints', 'cases', 'audit_trails', 'database_security_events')"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($deleteTables as $table) {
        $quotedTable = '`' . str_replace('`', '``', (string) $table) . '`';
        $db->exec("GRANT DELETE, ALTER, INDEX ON {$quotedDatabase}.{$quotedTable} TO {$account}");
    }

    if (array_key_exists('write-env', $options)) {
        $envPath = dirname(__DIR__, 2) . '/.env';
        $raw = is_file($envPath) ? file_get_contents($envPath) : '';
        if ($raw === false) {
            throw new RuntimeException('Unable to read the local .env file.');
        }
        $values = [
            'DB_USER' => $appUser,
            'DB_PASS' => $password,
        ];
        foreach ($values as $key => $value) {
            $encoded = $key . '="' . addcslashes($value, "\\\"") . '"';
            if (preg_match('/^' . preg_quote($key, '/') . '=.*$/m', $raw) === 1) {
                $raw = (string) preg_replace('/^' . preg_quote($key, '/') . '=.*$/m', $encoded, $raw, 1);
            } else {
                $raw .= ($raw !== '' && !str_ends_with($raw, "\n") ? PHP_EOL : '') . $encoded . PHP_EOL;
            }
        }
        $tempPath = $envPath . '.tmp-' . bin2hex(random_bytes(6));
        if (file_put_contents($tempPath, $raw, LOCK_EX) === false || !rename($tempPath, $envPath)) {
            @unlink($tempPath);
            throw new RuntimeException('Unable to update the local .env file atomically.');
        }
    }

    $verification = new PDO(
        'mysql:host=127.0.0.1;port=3306;dbname=' . $database . ';charset=utf8mb4',
        $appUser,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $grants = $verification->query('SHOW GRANTS FOR CURRENT_USER')->fetchAll(PDO::FETCH_COLUMN);
    $grantText = implode("\n", $grants);
    $databaseWidePrivileges = '';
    foreach ($grants as $grant) {
        if (preg_match('/^GRANT\s+(.+?)\s+ON\s+`?' . preg_quote($database, '/') . '`?\.\*/i', (string) $grant, $match) === 1) {
            $databaseWidePrivileges .= ',' . $match[1];
        }
    }
    if (preg_match('/\b(DROP|TRIGGER|DELETE|ALTER|INDEX)\b/i', $databaseWidePrivileges) === 1) {
        throw new RuntimeException('Least-privilege grant verification failed.');
    }

    fwrite(STDOUT, "Database runtime account hardened for {$appUser}@{$appHost}.\n");
    fwrite(STDOUT, "DELETE/ALTER/INDEX are not granted on complaints, cases, audit_trails, or database_security_events; DROP/TRIGGER are not granted.\n");
    fwrite(STDOUT, "The generated/provided password was not printed.\n");
} catch (Throwable $e) {
    fwrite(STDERR, 'Database hardening failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
