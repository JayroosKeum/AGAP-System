<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/ValidationService.php';

class Setting
{
    private PDO $conn;

    public function __construct(?PDO $conn = null)
    {
        $this->conn = $conn ?: (new Database())->connect();
    }

    public function getConnection(): PDO
    {
        return $this->conn;
    }

    public static function all(?PDO $conn = null): array
    {
        return (new self($conn))->getAllSettings();
    }

    public static function getSetting(string $key, $default = null, ?PDO $conn = null): mixed
    {
        return (new self($conn))->get($key, $default);
    }

    /**
     * Resolves display and signatory defaults from system_settings without
     * hardcoding specific individuals or barangay names when unconfigured.
     */
    public static function getBarangayProfile(?PDO $conn = null): array
    {
        $all = self::all($conn);
        $pick = static function (string $key, string $fallback = '') use ($all): string {
            $val = trim((string) ($all[$key] ?? ''));
            return $val !== '' ? $val : $fallback;
        };

        $barangayName = $pick('barangay_name', 'Barangay');
        $hallAddress = $pick('barangay_hall_address', '');
        $defaultVenue = $pick('default_hearing_venue', $hallAddress !== '' ? $hallAddress : ('Tanggapan ng ' . $barangayName));
        $luponSec = $pick('lupon_secretary_name', $pick('barangay_secretary_name', 'Lupon Secretary'));
        $brgySec = $pick('barangay_secretary_name', $pick('lupon_secretary_name', 'Barangay Secretary'));

        $ltiaTarget = (int) ($all['ltia_target_pct'] ?? 80);
        if ($ltiaTarget < 1 || $ltiaTarget > 100) {
            $ltiaTarget = 80;
        }
        $savingsPerCase = (float) ($all['ltia_savings_per_case'] ?? 9500);
        if ($savingsPerCase < 0) {
            $savingsPerCase = 9500.0;
        }

        return [
            'barangay_name' => $barangayName,
            'city_name' => $pick('city_name', ''),
            'province_name' => $pick('province_name', ''),
            'barangay_hall_address' => $hallAddress,
            'default_venue' => $defaultVenue,
            'captain_name' => $pick('captain_name', 'Punong Barangay'),
            'lupon_secretary_name' => $luponSec,
            'barangay_secretary_name' => $brgySec,
            'ltia_target_pct' => $ltiaTarget,
            'ltia_savings_per_case' => $savingsPerCase,
        ];
    }

    /**
     * Resolves a configured Barangay or City seal URL for web views (frontend pages).
     */
    public static function resolveSealUrl(string $type, array $settings = [], string $pagePrefix = '../../'): string
    {
        $isCity = ($type === 'city');
        $key = $isCity ? 'city_seal_path' : 'barangay_seal_path';
        $defaultRel = $isCity ? 'assets/images/marikina_logo.jpg' : 'assets/images/tumana_logo.jpg';
        $raw = trim((string) ($settings[$key] ?? ''));
        if ($raw === '') {
            return $pagePrefix . $defaultRel;
        }
        $normalized = str_replace('\\', '/', $raw);
        if (str_contains($normalized, 'storage/uploads/seals/')) {
            $basename = basename(parse_url($normalized, PHP_URL_PATH) ?: $normalized);
            $diskPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'seals' . DIRECTORY_SEPARATOR . $basename;
            if (is_file($diskPath)) {
                return '../' . $pagePrefix . 'storage/uploads/seals/' . rawurlencode($basename);
            }
            return $pagePrefix . $defaultRel;
        }
        return $raw;
    }

    /**
     * Resolves the filesystem path to a configured custom seal if it exists on disk.
     */
    public static function resolveSealFilePath(string $type, ?PDO $conn = null): ?string
    {
        $isCity = ($type === 'city');
        $key = $isCity ? 'city_seal_path' : 'barangay_seal_path';
        $raw = trim((string) self::getSetting($key, '', $conn));
        if ($raw !== '') {
            $basename = basename(parse_url(str_replace('\\', '/', $raw), PHP_URL_PATH) ?: $raw);
            if ($basename !== '') {
                $customPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'seals' . DIRECTORY_SEPARATOR . $basename;
                if (is_file($customPath)) {
                    return $customPath;
                }
            }
        }
        return null;
    }

    /**
     * Resolves the configured Punong Barangay / Lupon Chairman e-signature URL for web views.
     */
    public static function resolveESignatureUrl(array $settings = [], string $pagePrefix = '../../'): string
    {
        $defaultRel = 'assets/images/default_esignature.png';
        $raw = trim((string) ($settings['captain_esignature_path'] ?? ''));
        if ($raw === '') {
            return $pagePrefix . $defaultRel;
        }
        $normalized = str_replace('\\', '/', $raw);
        if (str_contains($normalized, 'storage/uploads/signatures/')) {
            $basename = basename(parse_url($normalized, PHP_URL_PATH) ?: $normalized);
            $diskPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'signatures' . DIRECTORY_SEPARATOR . $basename;
            if (is_file($diskPath)) {
                return '../' . $pagePrefix . 'storage/uploads/signatures/' . rawurlencode($basename);
            }
            return $pagePrefix . $defaultRel;
        }
        return $raw;
    }

    /**
     * Resolves the filesystem path to the Punong Barangay e-signature image (custom or built-in test default).
     */
    public static function resolveESignatureFilePath(?PDO $conn = null): ?string
    {
        $raw = trim((string) self::getSetting('captain_esignature_path', '', $conn));
        if ($raw !== '') {
            $basename = basename(parse_url(str_replace('\\', '/', $raw), PHP_URL_PATH) ?: $raw);
            if ($basename !== '') {
                $customPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'signatures' . DIRECTORY_SEPARATOR . $basename;
                if (is_file($customPath)) {
                    return $customPath;
                }
            }
        }
        $defaultPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'frontend' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . 'default_esignature.png';
        return is_file($defaultPath) ? $defaultPath : null;
    }

    /**
     * Retrieves all system settings as an associative key => value array.
     */
    public function getAllSettings(): array
    {
        $stmt = $this->conn->query("SELECT setting_key, setting_value, description FROM system_settings ORDER BY setting_key ASC");
        $results = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $results[$row['setting_key']] = $row['setting_value'];
        }
        return $results;
    }

    /**
     * Gets a single setting value with optional default fallback.
     */
    public function get(string $key, $default = null): mixed
    {
        $stmt = $this->conn->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return ($val !== false) ? $val : $default;
    }

    /**
     * Updates or inserts a single setting.
     */
    public function set(string $key, string $value, ?string $description = null): bool
    {
        if ($description !== null) {
            $stmt = $this->conn->prepare("
                INSERT INTO system_settings (setting_key, setting_value, description)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), description = VALUES(description), updated_at = CURRENT_TIMESTAMP
            ");
            return $stmt->execute([$key, $value, $description]);
        }

        $stmt = $this->conn->prepare("
            INSERT INTO system_settings (setting_key, setting_value)
            VALUES (?, ?)
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP
        ");
        return $stmt->execute([$key, $value]);
    }

    /**
     * Atomically saves multiple key-value pairs.
     */
    public function setMultiple(array $settings): bool
    {
        $this->conn->beginTransaction();
        try {
            $stmt = $this->conn->prepare("
                INSERT INTO system_settings (setting_key, setting_value)
                VALUES (?, ?)
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP
            ");
            foreach ($settings as $key => $val) {
                if (is_array($val)) {
                    $val = json_encode($val, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
                $stmt->execute([$key, (string)$val]);
            }
            $this->conn->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log("Failed to setMultiple settings: " . $e->getMessage());
            return false;
        }
    }

    /**
     * Fetches all dispute categories with translations and LTIA tracking codes.
     */
    public function getCategories(): array
    {
        $stmt = $this->conn->query("
            SELECT cc.category_id, cc.category_name, cc.tagalog_name, cc.ltia_code, cc.description, cc.is_active,
                   COUNT(c.complaint_id) AS complaint_count
            FROM complaint_categories cc
            LEFT JOIN complaints c ON c.category_id = cc.category_id
            GROUP BY cc.category_id, cc.category_name, cc.tagalog_name, cc.ltia_code, cc.description, cc.is_active
            ORDER BY 
                CASE 
                    WHEN cc.category_name LIKE 'Others%' OR cc.category_name LIKE 'Iba pa%' THEN 1 
                    ELSE 0 
                END ASC, 
                cc.category_name ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Creates or updates a dispute category.
     */
    public function saveCategory(array $data): array
    {
        $categoryId = !empty($data['category_id']) ? (int)$data['category_id'] : 0;
        $name = trim((string)($data['category_name'] ?? ''));
        $tagalog = trim((string)($data['tagalog_name'] ?? ''));
        $ltiaCode = trim((string)($data['ltia_code'] ?? ''));
        $desc = trim((string)($data['description'] ?? ''));
        $isActive = isset($data['is_active']) ? ((int)$data['is_active'] ? 1 : 0) : 1;

        if ($name === '') {
            return ['success' => false, 'message' => 'Category name is required.'];
        }

        try {
            if ($categoryId > 0) {
                // Check duplicate name excluding self
                $dup = $this->conn->prepare("SELECT COUNT(*) FROM complaint_categories WHERE category_name = ? AND category_id != ?");
                $dup->execute([$name, $categoryId]);
                if ($dup->fetchColumn() > 0) {
                    return ['success' => false, 'message' => "Category '{$name}' already exists."];
                }

                $stmt = $this->conn->prepare("
                    UPDATE complaint_categories
                    SET category_name = ?, tagalog_name = ?, ltia_code = ?, description = ?, is_active = ?, updated_at = CURRENT_TIMESTAMP
                    WHERE category_id = ?
                ");
                $stmt->execute([$name, $tagalog ?: null, $ltiaCode ?: null, $desc ?: null, $isActive, $categoryId]);
                return ['success' => true, 'message' => 'Category updated successfully.', 'category_id' => $categoryId];
            } else {
                // Check duplicate name
                $dup = $this->conn->prepare("SELECT COUNT(*) FROM complaint_categories WHERE category_name = ?");
                $dup->execute([$name]);
                if ($dup->fetchColumn() > 0) {
                    return ['success' => false, 'message' => "Category '{$name}' already exists."];
                }

                $stmt = $this->conn->prepare("
                    INSERT INTO complaint_categories (category_name, tagalog_name, ltia_code, description, is_active)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $stmt->execute([$name, $tagalog ?: null, $ltiaCode ?: null, $desc ?: null, $isActive]);
                $newId = (int)$this->conn->lastInsertId();
                return ['success' => true, 'message' => 'Category created successfully.', 'category_id' => $newId];
            }
        } catch (Throwable $e) {
            error_log("saveCategory error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Database error: ' . $e->getMessage()];
        }
    }

    /**
     * Toggles active state or deletes a category if unreferenced.
     */
    public function deleteCategory(int $categoryId): array
    {
        // Check if complaints are linked to this category
        $countStmt = $this->conn->prepare("SELECT COUNT(*) FROM complaints WHERE category_id = ?");
        $countStmt->execute([$categoryId]);
        $linked = (int)$countStmt->fetchColumn();

        if ($linked > 0) {
            // Soft-deactivate to preserve historical complaint linkages
            $stmt = $this->conn->prepare("UPDATE complaint_categories SET is_active = 0, updated_at = CURRENT_TIMESTAMP WHERE category_id = ?");
            $stmt->execute([$categoryId]);
            return ['success' => true, 'message' => "Category has {$linked} existing complaint(s). It has been marked Inactive instead of permanently deleted."];
        }

        $stmt = $this->conn->prepare("DELETE FROM complaint_categories WHERE category_id = ?");
        $stmt->execute([$categoryId]);
        return ['success' => true, 'message' => 'Category deleted permanently.'];
    }

    /**
     * Calculates storage directory usage.
     */
    public function getStorageBreakdown(): array
    {
        $baseStorage = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage';
        $dirs = [
            'evidence' => $baseStorage . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'complaint-evidence',
            'scans' => $baseStorage . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'complaint-scans',
            'seals' => $baseStorage . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'seals',
            'paanyaya' => $baseStorage . DIRECTORY_SEPARATOR . 'paanyaya',
            'documents' => $baseStorage . DIRECTORY_SEPARATOR . 'generated-documents',
            'backups' => $baseStorage . DIRECTORY_SEPARATOR . 'backups'
        ];

        $results = [];
        $totalBytes = 0;

        foreach ($dirs as $key => $dir) {
            $bytes = 0;
            $count = 0;
            if (is_dir($dir)) {
                $it = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS)
                );
                foreach ($it as $file) {
                    if ($file->isFile()) {
                        $bytes += $file->getSize();
                        $count++;
                    }
                }
            }
            $results[$key] = [
                'bytes' => $bytes,
                'readable' => $this->formatBytes($bytes),
                'file_count' => $count
            ];
            $totalBytes += $bytes;
        }

        $results['total'] = [
            'bytes' => $totalBytes,
            'readable' => $this->formatBytes($totalBytes)
        ];

        // Disk space
        $diskTotal = @disk_total_space($baseStorage) ?: 0;
        $diskFree = @disk_free_space($baseStorage) ?: 0;
        $results['disk'] = [
            'total_bytes' => $diskTotal,
            'free_bytes' => $diskFree,
            'total_readable' => $this->formatBytes($diskTotal),
            'free_readable' => $this->formatBytes($diskFree),
            'used_percentage' => $diskTotal > 0 ? round((($diskTotal - $diskFree) / $diskTotal) * 100, 1) : 0
        ];

        return $results;
    }

    /**
     * Diagnostics information.
     */
    public function getDiagnostics(): array
    {
        $mysqlVer = 'Unknown';
        try {
            $mysqlVer = $this->conn->query("SELECT VERSION()")->fetchColumn() ?: 'Unknown';
        } catch (_) {}

        $requiredExts = ['pdo', 'pdo_mysql', 'openssl', 'curl', 'gd', 'mbstring', 'zlib', 'fileinfo', 'json'];
        $extStatus = [];
        foreach ($requiredExts as $ext) {
            $extStatus[$ext] = extension_loaded($ext);
        }

        return [
            'php_version' => PHP_VERSION,
            'mysql_version' => $mysqlVer,
            'server_software' => $_SERVER['SERVER_SOFTWARE'] ?? php_uname('s'),
            'os' => PHP_OS . ' (' . php_uname('m') . ')',
            'memory_limit' => ini_get('memory_limit'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'max_execution_time' => ini_get('max_execution_time') . 's',
            'server_timezone' => date_default_timezone_get(),
            'current_time' => date('Y-m-d H:i:s T'),
            'extensions' => $extStatus
        ];
    }

    /**
     * Exports full database dump into SQL format.
     */
    public function exportDatabaseDump(): string
    {
        $dbName = 'agap_db';
        try {
            $dbName = $this->conn->query("SELECT DATABASE()")->fetchColumn() ?: 'agap_db';
        } catch (_) {}

        $tables = $this->conn->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);

        $dump = "-- =====================================================\n";
        $dump .= "-- AGAP System Full Database Backup\n";
        $dump .= "-- Database: {$dbName}\n";
        $dump .= "-- Generated: " . date('Y-m-d H:i:s') . " (Asia/Manila)\n";
        $dump .= "-- PHP Version: " . PHP_VERSION . "\n";
        $dump .= "-- =====================================================\n\n";
        $dump .= "SET FOREIGN_KEY_CHECKS=0;\n";
        $dump .= "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
        $dump .= "SET time_zone = \"+08:00\";\n\n";

        foreach ($tables as $table) {
            // 1. Table structure
            $createStmt = $this->conn->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_ASSOC);
            $createSql = $createStmt['Create Table'] ?? '';
            $dump .= "-- -----------------------------------------------------\n";
            $dump .= "-- Structure for table `{$table}`\n";
            $dump .= "-- -----------------------------------------------------\n";
            $dump .= "DROP TABLE IF EXISTS `{$table}`;\n";
            $dump .= $createSql . ";\n\n";

            // 2. Table data
            $rows = $this->conn->query("SELECT * FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows) > 0) {
                $dump .= "-- Dumping data for table `{$table}` (" . count($rows) . " rows)\n";
                $columns = array_keys($rows[0]);
                $colNames = implode('`, `', $columns);

                // Batch inserts in chunks of 50
                $chunks = array_chunk($rows, 50);
                foreach ($chunks as $chunk) {
                    $valSets = [];
                    foreach ($chunk as $row) {
                        $escapedVals = [];
                        foreach ($columns as $c) {
                            $v = $row[$c];
                            if ($v === null) {
                                $escapedVals[] = 'NULL';
                            } else {
                                $escapedVals[] = $this->conn->quote((string)$v);
                            }
                        }
                        $valSets[] = "(" . implode(', ', $escapedVals) . ")";
                    }
                    $dump .= "INSERT INTO `{$table}` (`{$colNames}`) VALUES\n" . implode(",\n", $valSets) . ";\n";
                }
                $dump .= "\n";
            }
        }

        $dump .= "SET FOREIGN_KEY_CHECKS=1;\n";
        $dump .= "-- Backup completed successfully.\n";

        return $dump;
    }

    /**
     * Retrieves personal user profile and preferences.
     */
    public function getUserProfile(int $userId): ?array
    {
        $stmt = $this->conn->prepare("
            SELECT u.user_id, u.first_name, u.middle_name, u.last_name, u.username, u.email, u.contact_no,
                   u.role_id, r.role_name, u.status, u.notification_audio, u.notification_inbox,
                   u.preferred_language, u.avatar_path, u.created_at
            FROM users u
            INNER JOIN roles r ON r.role_id = u.role_id
            WHERE u.user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($user) {
            require_once __DIR__ . '/../services/PiiCryptoService.php';
            $user['email'] = PiiCryptoService::decryptField($user['email'] ?? null);
            $user['contact_no'] = PiiCryptoService::decryptField($user['contact_no'] ?? null);
        }
        return $user ?: null;
    }

    /**
     * Updates user profile fields and preferences.
     */
    public function updateUserProfile(int $userId, array $data): array
    {
        $fn = trim((string)($data['first_name'] ?? ''));
        $mn = trim((string)($data['middle_name'] ?? '')) ?: null;
        $ln = trim((string)($data['last_name'] ?? ''));
        $email = trim((string)($data['email'] ?? '')) ?: null;
        $contact = trim((string)($data['contact_no'] ?? '')) ?: null;
        $audio = isset($data['notification_audio']) ? ((int)$data['notification_audio'] ? 1 : 0) : 1;
        $inbox = isset($data['notification_inbox']) ? ((int)$data['notification_inbox'] ? 1 : 0) : 1;
        $lang = in_array(trim((string)($data['preferred_language'] ?? '')), ['en', 'fil'], true) ? trim((string)$data['preferred_language']) : 'fil';
        $hasPurok = array_key_exists('purok', $data);
        $hasAddress = array_key_exists('address', $data);
        $hasIsTenant = array_key_exists('is_tenant', $data) && $data['is_tenant'] !== '' && $data['is_tenant'] !== null;
        $purok = $hasPurok ? (trim((string)$data['purok']) ?: null) : null;
        $address = $hasAddress ? (trim((string)$data['address']) ?: null) : null;
        $isTenant = null;
        if ($hasIsTenant) {
            if (!in_array((string)$data['is_tenant'], ['0', '1', '2'], true)) {
                return ['success' => false, 'message' => 'Please select a valid residency status (Resident, Tenant / Renter, or Non-Resident).'];
            }
            $isTenant = (int)$data['is_tenant'];
        } elseif ($hasPurok && strcasecmp((string)$purok, 'Non-Resident') === 0) {
            $isTenant = 2;
        }
        if ($isTenant === 2 && ($purok === null || $purok === '')) {
            $purok = 'Non-Resident';
            $hasPurok = true;
        }

        if (!ValidationService::name($fn, 100, true)) {
            return ['success' => false, 'message' => 'Please enter a valid first name (letters only, up to 100 characters).'];
        }
        if ($mn !== null && !ValidationService::name($mn, 100, false)) {
            return ['success' => false, 'message' => 'Please enter a valid middle name (letters only, up to 100 characters).'];
        }
        if (!ValidationService::name($ln, 100, true)) {
            return ['success' => false, 'message' => 'Please enter a valid last name (letters only, up to 100 characters).'];
        }
        if ($contact !== null && (mb_strlen($contact, 'UTF-8') > 20 || !ValidationService::phone($contact))) {
            return ['success' => false, 'message' => 'Please enter a valid Philippine mobile or telephone number (up to 20 characters).'];
        }
        if ($email !== null && !ValidationService::email($email)) {
            return ['success' => false, 'message' => 'Please enter a valid email address (up to 150 characters).'];
        }

        if ($purok !== null) {
            require_once __DIR__ . '/../services/BlockOptions.php';
            $legacyPuroks = [];
            $legStmt = $this->conn->prepare(
                'SELECT r.purok FROM resident_user_profiles rup INNER JOIN residents r ON r.resident_id = rup.resident_id WHERE rup.user_id = ? LIMIT 1'
            );
            $legStmt->execute([$userId]);
            $storedPurok = trim((string) ($legStmt->fetchColumn() ?: ''));
            if ($storedPurok !== '') {
                $legacyPuroks[] = $storedPurok;
            }
            if (!BlockOptions::isAllowed($purok, [
                'allowEmpty' => true,
                'allowNonResident' => true,
                'legacyValues' => $legacyPuroks,
            ])) {
                return ['success' => false, 'message' => BlockOptions::validationMessage('Block / Area')];
            }
        }
        if ($address !== null && (!ValidationService::maxLength($address, 255) || !ValidationService::address($address))) {
            return ['success' => false, 'message' => 'Please enter a valid street address (up to 255 characters).'];
        }

        if ($fn === '' || $ln === '') {
            return ['success' => false, 'message' => 'First name and last name are required.'];
        }

        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'Invalid email address format.'];
        }

        require_once __DIR__ . '/../services/PiiCryptoService.php';
        $crypto = new PiiCryptoService();

        // Check duplicate email using blind index + legacy fallback
        if ($email !== null) {
            $eHash = $crypto->emailBlindIndex($email);
            $dup = $this->conn->prepare("SELECT COUNT(*) FROM users WHERE ((? IS NOT NULL AND email_hash = ?) OR LOWER(email) = LOWER(?)) AND user_id != ?");
            $dup->execute([$eHash, $eHash, $email, $userId]);
            if ($dup->fetchColumn() > 0) {
                return ['success' => false, 'message' => 'Email address is already in use by another account.'];
            }
        }

        try {
            $stmt = $this->conn->prepare("
                UPDATE users
                SET first_name = ?, middle_name = ?, last_name = ?, email = ?, email_hash = ?, contact_no = ?, contact_no_hash = ?,
                    notification_audio = ?, notification_inbox = ?, preferred_language = ?, updated_at = CURRENT_TIMESTAMP
                WHERE user_id = ?
            ");
            $stmt->execute([
                $fn,
                $mn,
                $ln,
                $crypto->encrypt($email),
                $crypto->emailBlindIndex($email),
                $crypto->encrypt($contact),
                $crypto->contactBlindIndex($contact),
                $audio,
                $inbox,
                $lang,
                $userId
            ]);

            if (
                session_status() === PHP_SESSION_ACTIVE
                && ($_SESSION['user_id'] ?? 0) === $userId
                && ($_SESSION['role_name'] ?? '') === 'Resident'
            ) {
                $targetResidentId = (int) ($_SESSION['resident_id'] ?? 0);
                if ($targetResidentId <= 0 && $email !== null) {
                    $eHash = $crypto->emailBlindIndex($email);
                    $findRes = $this->conn->prepare('SELECT resident_id FROM residents WHERE email_hash = ? OR LOWER(email) = LOWER(?) LIMIT 1');
                    $findRes->execute([$eHash, $email]);
                    $targetResidentId = (int) ($findRes->fetchColumn() ?: 0);
                }
                if ($targetResidentId > 0) {
                    $resSets = [
                        'first_name = ?',
                        'middle_name = ?',
                        'last_name = ?',
                        'email = ?',
                        'email_hash = ?',
                        'contact_no = ?',
                        'contact_no_hash = ?',
                        'contact_last4_hash = ?',
                    ];
                    $resParams = [
                        $fn,
                        $mn,
                        $ln,
                        $crypto->encrypt($email),
                        $crypto->emailBlindIndex($email),
                        $crypto->encrypt($contact),
                        $crypto->contactBlindIndex($contact),
                        $crypto->contactLast4BlindIndex($contact),
                    ];
                    if ($hasPurok) {
                        $resSets[] = 'purok = ?';
                        $resParams[] = $purok;
                    }
                    if ($isTenant !== null) {
                        $resSets[] = 'is_tenant = ?';
                        $resParams[] = $isTenant;
                        $resSets[] = 'barangay = ?';
                        $resParams[] = ($isTenant === 2 || strcasecmp((string)$purok, 'Non-Resident') === 0) ? 'Outside Tumana' : 'Tumana';
                    }
                    if ($hasAddress) {
                        $resSets[] = 'address = ?';
                        $resSets[] = 'house_street = ?';
                        $encAddr = $crypto->encrypt($address);
                        $resParams[] = $encAddr;
                        $resParams[] = $encAddr;
                    }
                    $resSets[] = 'updated_at = CURRENT_TIMESTAMP';
                    $resParams[] = $targetResidentId;
                    $resStmt = $this->conn->prepare('UPDATE residents SET ' . implode(', ', $resSets) . ' WHERE resident_id = ?');
                    $resStmt->execute($resParams);
                    $_SESSION['resident_id'] = $targetResidentId;
                } else {
                    $resolvedTenant = $isTenant ?? ((strcasecmp((string)$purok, 'Non-Resident') === 0) ? 2 : 0);
                    $resolvedBrgy = ($resolvedTenant === 2 || strcasecmp((string)$purok, 'Non-Resident') === 0) ? 'Outside Tumana' : 'Tumana';
                    $encAddr = $crypto->encrypt($address);
                    $insRes = $this->conn->prepare("
                        INSERT INTO residents (
                            first_name, middle_name, last_name, contact_no, contact_no_hash, contact_last4_hash,
                            email, email_hash, preferred_contact,
                            address, house_street, barangay, city_municipality, purok, is_tenant, residency_verified
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Marikina City', ?, ?, 0)
                    ");
                    $insRes->execute([
                        $fn,
                        $mn,
                        $ln,
                        $crypto->encrypt($contact),
                        $crypto->contactBlindIndex($contact),
                        $crypto->contactLast4BlindIndex($contact),
                        $crypto->encrypt($email),
                        $crypto->emailBlindIndex($email),
                        $contact ? 'SMS' : 'Email',
                        $encAddr,
                        $encAddr,
                        $resolvedBrgy,
                        $purok,
                        $resolvedTenant,
                    ]);
                    $_SESSION['resident_id'] = (int) $this->conn->lastInsertId();
                }
            }

            // Update session cache if current user
            if (session_status() === PHP_SESSION_ACTIVE && ($_SESSION['user_id'] ?? 0) === $userId) {
                $_SESSION['preferred_language'] = $lang;
            }

            return ['success' => true, 'message' => 'Profile updated successfully.'];
        } catch (Throwable $e) {
            error_log("updateUserProfile error: " . $e->getMessage());
            return ['success' => false, 'message' => 'Database error: ' . $e->getMessage()];
        }
    }

    /**
     * Updates user password with mandatory current password verification.
     */
    public function updateUserPassword(int $userId, string $currentPassword, string $newPassword): array
    {
        if (strlen($newPassword) < 12 || !preg_match('/[a-z]/', $newPassword) || !preg_match('/[A-Z]/', $newPassword) || !preg_match('/\d/', $newPassword)) {
            return ['success' => false, 'message' => 'Use at least 12 characters with uppercase, lowercase, and a number.'];
        }

        if ($currentPassword === $newPassword) {
            return ['success' => false, 'message' => 'Choose a password different from your current password.'];
        }

        $stmt = $this->conn->prepare("SELECT password_hash FROM users WHERE user_id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $currentHash = $stmt->fetchColumn();

        if (!$currentHash || !password_verify($currentPassword, (string)$currentHash)) {
            return ['success' => false, 'message' => 'Your current password is incorrect.'];
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $upStmt = $this->conn->prepare("UPDATE users SET password_hash = ?, updated_at = CURRENT_TIMESTAMP WHERE user_id = ?");
        $upStmt->execute([$newHash, $userId]);

        return ['success' => true, 'message' => 'Password updated successfully.'];
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes <= 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = floor(log($bytes, 1024));
        $i = min($i, count($units) - 1);
        return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
    }
}
