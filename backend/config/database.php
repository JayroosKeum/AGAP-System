<?php
date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/../services/GuardedNavigationService.php';
GuardedNavigationService::register();

// All database-backed API mutations pass through this configuration file. Keep
// CSRF enforcement here so new routes do not depend on each controller author
// remembering to add a route-local check. Public authentication endpoints that
// use credentials or single-use cryptographic tokens are exempted.
$agapScriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
if (PHP_SAPI !== 'cli' && str_contains($agapScriptPath, '/backend/api/')) {
    $publicAuthEndpoints = [
        '/backend/api/auth/login.php',
        '/backend/api/auth/request-password-reset.php',
        '/backend/api/auth/reset-password.php',
        '/backend/api/auth/verify-email.php',
        '/backend/api/auth/activate.php',
        '/backend/api/auth/resident-login.php',
        '/backend/api/auth/register-resident.php',
        '/backend/api/auth/resident-google.php',
        '/backend/api/public/track-complaint.php',
        '/backend/api/public/anonymous-submit.php',
        '/backend/api/public/anonymous-track.php',
        '/backend/api/public/closure-verify.php',
    ];
    $isPublicAuth = false;
    foreach ($publicAuthEndpoints as $endpoint) {
        if (str_ends_with($agapScriptPath, $endpoint)) {
            $isPublicAuth = true;
            break;
        }
    }

    if (!$isPublicAuth) {
        require_once __DIR__ . '/../services/CsrfService.php';
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        CsrfService::enforceForApiRequest();
    }
}

class Database {

    private $host;
    private $port;
    private $dbname;
    private $username;
    private $password;
    private $sslCa;

    public function __construct()
    {
        $this->loadEnv();
        $this->host = $this->environment('DB_HOST', '127.0.0.1');
        $this->port = $this->environment('DB_PORT', '3306');
        $this->dbname = $this->environment('DB_NAME', 'agap_db');
        $this->username = $this->environment('DB_USER', '');
        $this->password = $this->environment('DB_PASS', '');
        $this->sslCa = $this->environment('DB_SSL_CA', '');
        if ($this->sslCa === '' && $this->environment('WEBSITE_SITE_NAME', '') !== '' && is_readable('/etc/ssl/certs/ca-certificates.crt')) {
            $this->sslCa = '/etc/ssl/certs/ca-certificates.crt';
        }
    }

    public function connect()
    {
        $appEnv = strtolower($this->environment('APP_ENV', ''));
        $allowInsecureTestDb = in_array(PHP_SAPI, ['cli', 'cli-server'], true)
            && $appEnv === 'test'
            && $this->environment('AGAP_ALLOW_INSECURE_TEST_DB', '') === '1'
            && in_array($this->host, ['127.0.0.1', 'localhost'], true);
        if (!$allowInsecureTestDb && ($this->username === '' || $this->password === '' || strcasecmp($this->username, 'root') === 0)) {
            $message = 'AGAP requires a dedicated non-root database user with a non-empty password.';
            if (PHP_SAPI === 'cli') {
                throw new RuntimeException($message);
            }
            error_log($message);
            http_response_code(500);
            die('Database configuration error.');
        }

        $port = filter_var($this->port, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            $port = 3306;
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_TIMEOUT => 4,
        ];
        require_once __DIR__ . '/../services/PiiNameStatement.php';
        $options[PDO::ATTR_STATEMENT_CLASS] = [PiiNameStatement::class];
        if ($this->sslCa !== '' && is_readable($this->sslCa) && defined('PDO::MYSQL_ATTR_SSL_CA')) {
            $options[PDO::MYSQL_ATTR_SSL_CA] = $this->sslCa;
            if (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT')) {
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
        }

        try {
            $pdo = new PDO(
                "mysql:host={$this->host};port={$port};dbname={$this->dbname};charset=utf8mb4",
                $this->username,
                $this->password,
                $options
            );
            $pdo->exec("SET time_zone = '+08:00'");
            $pdo->exec('SET SESSION group_concat_max_len = 1048576');
            return $pdo;
        } catch(PDOException $e) {
            $isAzure = $this->environment('WEBSITE_SITE_NAME', '') !== '';
            // If a named local host fails, retry on loopback using the same
            // configured least-privilege account. Never fall back to root/blank.
            if (!$isAzure && $this->host !== '127.0.0.1' && $this->host !== 'localhost') {
                try {
                    $localPdo = new PDO(
                        "mysql:host=127.0.0.1;port=3306;dbname={$this->dbname};charset=utf8mb4",
                        $this->username,
                        $this->password,
                        $options
                    );
                    $localPdo->exec("SET time_zone = '+08:00'");
                    $localPdo->exec('SET SESSION group_concat_max_len = 1048576');
                    return $localPdo;
                } catch(PDOException $localEx) {
                    // Keep original exception
                }
            }

            if ($isAzure) {
                error_log('AGAP Azure database connection failed: ' . $e->getMessage());
                http_response_code(500);
                die('Database connection error.');
            }

            die("Database Error: " . $e->getMessage());
        }
    }

    private static bool $envLoaded = false;
    private static array $envValues = [];

    private function loadEnv(): void
    {
        if (self::$envLoaded) return;

        $envFile = dirname(__DIR__, 2) . '/.env';
        if (!file_exists($envFile)) {
            self::$envLoaded = true;
            return;
        }

        $raw = @file_get_contents($envFile);
        if (!is_string($raw)) return;

        self::$envLoaded = true;
        $lines = preg_split('/\R/', $raw) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                $v = trim($v, " \t\n\r\0\x0B\"'");
                if ($k !== '') {
                    self::$envValues[$k] = $v;

                    // Web-server configuration (for example Apache SetEnv) is
                    // deployment-specific and must take precedence over local
                    // .env defaults. Overwriting it here made HTTP requests use
                    // the local database even when the virtual host supplied the
                    // Azure database credentials. Avoid process-global putenv()
                    // in web SAPIs so multithreaded Apache workers cannot race.
                    $serverValue = $_SERVER[$k] ?? ($_ENV[$k] ?? (PHP_SAPI === 'cli' ? getenv($k) : ''));
                    if (!is_string($serverValue) || $serverValue === '') {
                        if ($v !== '' && PHP_SAPI === 'cli') {
                            putenv("$k=$v");
                        }
                        $_ENV[$k] = $v;
                        $_SERVER[$k] = $v;
                    }
                }
            }
        }
    }

    private function environment(string $name, string $default): string
    {
        $this->loadEnv();
        $value = $_SERVER[$name] ?? ($_ENV[$name] ?? '');
        if (is_string($value) && $value !== '') {
            return $value;
        }
        if (isset(self::$envValues[$name]) && self::$envValues[$name] !== '') {
            return self::$envValues[$name];
        }
        $procVal = getenv($name);
        if (is_string($procVal) && $procVal !== '') {
            return $procVal;
        }
        return $default;
    }
}
