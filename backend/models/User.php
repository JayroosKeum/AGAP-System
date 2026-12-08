<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/PiiCryptoService.php';

class User {

    private PDO $db;
    private PiiCryptoService $crypto;

    private static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    public function __construct(?PiiCryptoService $crypto = null)
    {
        $database = new Database();
        $this->db = $database->connect();
        $this->crypto = $crypto ?? new PiiCryptoService();
    }

    public function findByUsername(string $username): array|false
    {
        $stmt = $this->db->prepare(
            "SELECT u.*, r.role_name
             FROM users u
             INNER JOIN roles r ON r.role_id = u.role_id
             WHERE u.username = ?"
        );

        $stmt->execute([$username]);

        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->crypto->decryptRow($row, ['email', 'contact_no']) : false;
    }

    public function findByUsernameOrEmail(string $identity): array|false
    {
        $clean = trim($identity);
        if ($clean === '') {
            return false;
        }
        $emailHash = $this->crypto->emailBlindIndex($clean);
        $stmt = $this->db->prepare(
            "SELECT u.*, r.role_name
             FROM users u
             INNER JOIN roles r ON r.role_id = u.role_id
             WHERE u.username = ?
                OR (? IS NOT NULL AND u.email_hash = ?)
                OR (u.email IS NOT NULL AND u.email <> '' AND LOWER(u.email) = LOWER(?))
             ORDER BY (u.username = ?) DESC, u.user_id ASC
             LIMIT 1"
        );
        $stmt->execute([$clean, $emailHash, $emailHash, $clean, $clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->crypto->decryptRow($row, ['email', 'contact_no']) : false;
    }

    public function findResidentByMobileOrEmail(string $identity): array|false
    {
        $clean = trim($identity);
        if ($clean === '') {
            return false;
        }
        $emailHash = str_contains($clean, '@') ? $this->crypto->emailBlindIndex($clean) : null;
        $contactHash = preg_match('/^[+\d\s().-]+$/', $clean) ? $this->crypto->contactBlindIndex($clean) : null;
        $stmt = $this->db->prepare(
            "SELECT u.*, r.role_name FROM users u
             INNER JOIN roles r ON r.role_id = u.role_id
             WHERE r.role_name = 'Resident'
               AND ((? IS NOT NULL AND u.email_hash = ?)
                 OR (? IS NOT NULL AND u.contact_no_hash = ?)
                 OR (u.email IS NOT NULL AND u.email <> '' AND LOWER(u.email) = LOWER(?))
                 OR (u.username IS NOT NULL AND u.username <> '' AND UPPER(u.username) = UPPER(?)))
             ORDER BY (UPPER(COALESCE(u.username, '')) = UPPER(?)) DESC, u.user_id ASC LIMIT 1"
        );
        $stmt->execute([$emailHash, $emailHash, $contactHash, $contactHash, $clean, $clean, $clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->crypto->decryptRow($row, ['email', 'contact_no']) : false;
    }

    public function findResidentByGoogleSubject(string $subject): array|false
    {
        $stmt = $this->db->prepare("SELECT u.user_id, u.username, u.role_id, u.status, r.role_name
            FROM users u JOIN roles r ON r.role_id = u.role_id
            WHERE u.google_subject = ? AND r.role_name = 'Resident'");
        $stmt->execute([$subject]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function create(array $data): array
    {
        $password = (string) ($data['password'] ?? '');
        $hasPassword = trim($password) !== '';
        $passwordHash = $hasPassword ? self::hashPassword($password) : null;
        $status = $hasPassword ? 'Active' : 'Inactive';
        $token = $hasPassword ? null : ($data['email_verification_token'] ?? null);
        $expires = $hasPassword ? null : ($data['email_verification_expires_at'] ?? null);

        $contactRaw = isset($data['contact_no']) && trim((string) $data['contact_no']) !== '' ? trim((string) $data['contact_no']) : null;
        $stmt = $this->db->prepare("
            INSERT INTO users
            (
                first_name,
                last_name,
                username,
                email,
                email_hash,
                contact_no,
                contact_no_hash,
                password_hash,
                role_id,
                status,
                email_verification_token,
                email_verification_expires_at
            )
            VALUES
            (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
            )
        ");

        $emailRaw = isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null;
        try {
            $stmt->execute([
                $data['first_name'],
                $data['last_name'],
                $data['username'],
                $this->crypto->encrypt($emailRaw),
                $this->crypto->emailBlindIndex($emailRaw),
                $this->crypto->encrypt($contactRaw),
                $this->crypto->contactBlindIndex($contactRaw),
                $passwordHash,
                $data['role_id'],
                $status,
                $token,
                $expires
            ]);
            return ['success' => true, 'id' => (int) $this->db->lastInsertId(), 'status' => $status];
        } catch (PDOException $exception) {
            return $this->databaseError($exception);
        }
    }

    public function pendingVerificationRecipient(int $userId): array|false
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.first_name, u.username, u.email, r.role_name
             FROM users u INNER JOIN roles r ON r.role_id = u.role_id
             WHERE u.user_id = ? AND u.status = \'Inactive\' AND u.email_verification_token IS NOT NULL
               AND u.password_hash IS NULL LIMIT 1'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->crypto->decryptRow($row, ['email']) : false;
    }

    public function replaceEmailVerificationToken(int $userId, string $tokenHash, string $expiresAt): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE users SET email_verification_token = ?, email_verification_expires_at = ?
             WHERE user_id = ? AND status = 'Inactive' AND password_hash IS NULL"
        );
        return $stmt->execute([$tokenHash, $expiresAt, $userId]) && $stmt->rowCount() === 1;
    }

    public function consumeEmailVerificationToken(string $tokenHash, string $password): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT user_id FROM users
                 WHERE email_verification_token = ? AND email_verification_expires_at >= NOW()
                   AND status = 'Inactive' AND password_hash IS NULL FOR UPDATE"
            );
            $stmt->execute([$tokenHash]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                $this->db->rollBack();
                return ['success' => false, 'message' => 'This verification link is invalid or has expired.'];
            }
            $update = $this->db->prepare(
                "UPDATE users SET password_hash = ?, status = 'Active', email_verification_token = NULL,
                 email_verification_expires_at = NULL WHERE user_id = ?"
            );
            $update->execute([self::hashPassword($password), $user['user_id']]);
            $this->db->commit();
            return ['success' => true, 'user_id' => (int) $user['user_id']];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log($exception->getMessage());
            return ['success' => false, 'message' => 'Unable to verify this account.'];
        }
    }

    public function hasValidEmailVerificationToken(string $tokenHash): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM users WHERE email_verification_token = ?
             AND email_verification_expires_at >= NOW() AND status = 'Inactive' AND password_hash IS NULL LIMIT 1"
        );
        $stmt->execute([$tokenHash]);
        return (bool) $stmt->fetchColumn();
    }

    public function restoreResidentVerificationToken(array $account, string $failedTokenHash): void
    {
        $stmt = $this->db->prepare("UPDATE users SET email_verification_token = ?, email_verification_expires_at = ?
            WHERE user_id = ? AND status = 'Inactive' AND email_verification_token = ?");
        $stmt->execute([$account['email_verification_token'], $account['email_verification_expires_at'], $account['user_id'], $failedTokenHash]);
    }

    public function renewResidentVerificationToken(int $userId, string $previousHash, string $newHash): bool
    {
        $stmt = $this->db->prepare("UPDATE users SET email_verification_token = ?, email_verification_expires_at = DATE_ADD(NOW(), INTERVAL 24 HOUR)
            WHERE user_id = ? AND status = 'Inactive' AND email_verification_token = ?
              AND email_verification_expires_at <= DATE_ADD(NOW(), INTERVAL 1439 MINUTE)");
        $stmt->execute([$newHash, $userId, $previousHash]);
        return $stmt->rowCount() === 1;
    }

    public function confirmResidentEmail(string $tokenHash): bool
    {
        $stmt = $this->db->prepare("UPDATE users u JOIN roles r ON r.role_id = u.role_id
            SET u.status = 'Active', u.email_verification_token = NULL, u.email_verification_expires_at = NULL
            WHERE r.role_name = 'Resident' AND u.status = 'Inactive' AND u.password_hash IS NOT NULL
              AND u.email_verification_token = ? AND u.email_verification_expires_at >= NOW()");
        $stmt->execute([$tokenHash]);
        return $stmt->rowCount() === 1;
    }

    public function pendingResidentPasswordHash(string $tokenHash): ?string
    {
        $stmt = $this->db->prepare("SELECT u.password_hash FROM users u JOIN roles r ON r.role_id = u.role_id
            WHERE r.role_name = 'Resident' AND u.status = 'Inactive' AND u.password_hash IS NOT NULL
              AND u.email_verification_token = ? AND u.email_verification_expires_at >= NOW()");
        $stmt->execute([$tokenHash]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) ? $hash : null;
    }

    public function findActiveByUsernameOrEmail(string $identity): array|false
    {
        $clean = trim($identity);
        $emailHash = $this->crypto->emailBlindIndex($clean);
        $stmt = $this->db->prepare(
            "SELECT user_id, username, email, first_name, last_name FROM users
             WHERE status = 'Active' AND (username = ? OR (? IS NOT NULL AND email_hash = ?) OR LOWER(email) = LOWER(?)) LIMIT 1"
        );
        $stmt->execute([$clean, $emailHash, $emailHash, $clean]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->crypto->decryptRow($row, ['email']) : false;
    }

    public function findActiveByGoogleSubjectOrEmail(string $googleSubject, string $email): array|false
    {
        $emailHash = $this->crypto->emailBlindIndex($email);
        $stmt = $this->db->prepare(
            "SELECT u.user_id, u.username, u.email, u.first_name, u.last_name, u.role_id, r.role_name
             FROM users u
             INNER JOIN roles r ON r.role_id = u.role_id
             WHERE u.status = 'Active'
               AND ((? <> '' AND u.google_subject = ?) OR (? IS NOT NULL AND u.email_hash = ?) OR LOWER(u.email) = LOWER(?))
             ORDER BY (? <> '' AND u.google_subject = ?) DESC, u.user_id ASC
             LIMIT 1"
        );
        $stmt->execute([$googleSubject, $googleSubject, $emailHash, $emailHash, $email, $googleSubject, $googleSubject]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $this->crypto->decryptRow($row, ['email']) : false;
    }

    public function verifyPassword(int $userId, string $password): bool
    {
        $stmt = $this->db->prepare('SELECT password_hash FROM users WHERE user_id = ? AND status = \'Active\'');
        $stmt->execute([$userId]);
        $hash = $stmt->fetchColumn();
        return is_string($hash) && password_verify($password, $hash);
    }

    public function updatePassword(int $userId, string $password): bool
    {
        $stmt = $this->db->prepare('UPDATE users SET password_hash = ? WHERE user_id = ? AND status = \'Active\'');
        return $stmt->execute([self::hashPassword($password), $userId]) && $stmt->rowCount() === 1;
    }

    public function createPasswordResetToken(int $userId, string $tokenHash, string $expiresAt): bool
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL')->execute([$userId]);
            $stmt = $this->db->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)');
            $stmt->execute([$userId, $tokenHash, $expiresAt]);
            $this->db->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log($exception->getMessage());
            return false;
        }
    }

    public function consumePasswordResetToken(string $tokenHash, string $password): array
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT reset_id, user_id FROM password_reset_tokens WHERE token_hash = ? AND used_at IS NULL AND expires_at >= NOW() FOR UPDATE');
            $stmt->execute([$tokenHash]);
            $token = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$token) { $this->db->rollBack(); return ['success' => false, 'message' => 'This reset link is invalid or has expired.']; }
            $update = $this->db->prepare('UPDATE users SET password_hash = ? WHERE user_id = ? AND status = \'Active\'');
            $update->execute([self::hashPassword($password), $token['user_id']]);
            if ($update->rowCount() !== 1) { $this->db->rollBack(); return ['success' => false, 'message' => 'This account is no longer active.']; }
            $this->db->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE reset_id = ?')->execute([$token['reset_id']]);
            $roleStmt = $this->db->prepare('SELECT r.role_name FROM users u INNER JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ? LIMIT 1');
            $roleStmt->execute([$token['user_id']]);
            $roleName = (string) ($roleStmt->fetchColumn() ?: '');
            $this->db->commit();
            return ['success' => true, 'user_id' => (int) $token['user_id'], 'role_name' => $roleName];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack(); error_log($exception->getMessage());
            return ['success' => false, 'message' => 'Unable to reset the password.'];
        }
    }

    public function hasValidPasswordResetToken(string $tokenHash): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM password_reset_tokens
             WHERE token_hash = ? AND used_at IS NULL AND expires_at >= NOW() LIMIT 1'
        );
        $stmt->execute([$tokenHash]);
        return (bool) $stmt->fetchColumn();
    }

    public function getAll(bool $staffOnly = false): array
    {
        $hasVerificationToken = false;
        try {
            $colStmt = $this->db->query("SHOW COLUMNS FROM users LIKE 'email_verification_token'");
            $hasVerificationToken = $colStmt !== false && (bool) $colStmt->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $hasVerificationToken = false;
        }

        $pendingExpr = $hasVerificationToken
            ? "(u.email_verification_token IS NOT NULL AND u.status = 'Inactive')"
            : "0";

        $sql = "SELECT u.user_id, u.first_name, u.last_name, u.username, u.email, u.contact_no, u.role_id, u.status, r.role_name,
                       {$pendingExpr} AS pending_verification,
                       (u.password_hash IS NOT NULL AND u.password_hash <> '') AS has_password
                FROM users u INNER JOIN roles r ON r.role_id = u.role_id";
        if ($staffOnly) {
            $sql .= " WHERE r.role_name IN ('Administrator', 'Super Administrator', 'Lupon Clerk', 'Lupon Member', 'Summons Server', 'BPSO', 'Barangay Secretary')";
        }
        $stmt = $this->db->query($sql . ' ORDER BY u.last_name, u.first_name');
        $rows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        foreach ($rows as &$row) {
            foreach (['email', 'contact_no'] as $field) {
                if (isset($row[$field]) && is_string($row[$field]) && PiiCryptoService::isEncrypted($row[$field])) {
                    try {
                        $row[$field] = $this->crypto->decrypt($row[$field]);
                    } catch (Throwable $e) {
                        error_log('User::getAll decrypt skipped for user_id=' . ($row['user_id'] ?? '?') . ' field=' . $field . ': ' . $e->getMessage());
                        $row[$field] = '';
                    }
                }
            }
        }
        unset($row);
        usort($rows, static fn ($a, $b) => strcasecmp(($a['last_name'] ?? '') . ' ' . ($a['first_name'] ?? ''), ($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? '')));
        return $rows;
    }

    public function getStaffRoles(): array
    {
        return $this->db->query("SELECT role_id, role_name FROM roles WHERE role_name IN ('Administrator', 'Lupon Clerk', 'Lupon Member', 'Summons Server', 'BPSO', 'Barangay Secretary') ORDER BY role_id")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function setStatus(int $id, string $status): array
    {
        if (!in_array($status, ['Active', 'Inactive'], true)) {
            return ['success' => false, 'message' => 'Choose a valid account status.'];
        }
        $this->db->beginTransaction();
        try {
            // Lock the administrator set before changing any status so two
            // concurrent requests cannot both disable the last administrator.
            $admins = $this->db->query("SELECT user_id FROM users WHERE role_id = 1 AND status = 'Active' ORDER BY user_id FOR UPDATE")
                ->fetchAll(PDO::FETCH_COLUMN);
            $statement = $this->db->prepare("SELECT u.role_id, u.status, u.password_hash FROM users u INNER JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ? AND r.role_name IN ('Administrator', 'Lupon Clerk', 'Lupon Member', 'Summons Server', 'BPSO', 'Barangay Secretary') FOR UPDATE");
            $statement->execute([$id]);
            $user = $statement->fetch(PDO::FETCH_ASSOC);
            if (!$user) {
                throw new DomainException('Staff account was not found.');
            }
            if ($user['status'] !== $status) {
                if ($status === 'Inactive' && (int) $user['role_id'] === 1 && count($admins) < 2) {
                    throw new DomainException('At least one administrator must stay active.');
                }
                if ($status === 'Active' && empty($user['password_hash'])) {
                    throw new DomainException('The account must set its password through staff verification first.');
                }
                $this->db->prepare('UPDATE users SET status = ? WHERE user_id = ?')->execute([$status, $id]);
            }
            $this->db->commit();
            return ['success' => true, 'status' => $status];
        } catch (Throwable $error) {
            $this->db->rollBack();
            if ($error instanceof DomainException) {
                return ['success' => false, 'message' => $error->getMessage()];
            }
            error_log('User status update failed: ' . $error->getMessage());
            return ['success' => false, 'message' => 'Unable to update the account status.'];
        }
    }

    public function roleExists(int $roleId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM roles WHERE role_id = ?');
        $stmt->execute([$roleId]);
        return (bool) $stmt->fetchColumn();
    }

    public function roleName(int $roleId): ?string
    {
        $stmt = $this->db->prepare('SELECT role_name FROM roles WHERE role_id = ?');
        $stmt->execute([$roleId]);
        $name = $stmt->fetchColumn();
        return is_string($name) ? $name : null;
    }

    public function createResidentProfileForUser(int $userId, array $data): bool
    {
        try {
            $this->db->beginTransaction();
            $contactRaw = !empty($data['contact_no']) ? trim((string) $data['contact_no']) : null;
            $emailRaw = !empty($data['email']) ? trim((string) $data['email']) : null;
            $resident = $this->db->prepare('INSERT INTO residents (first_name, last_name, contact_no, contact_no_hash, contact_last4_hash, email, email_hash, address, barangay, city_municipality, residency_verified) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, \'Tumana\', \'Marikina City\', 0)');
            $resident->execute([
                $data['first_name'],
                $data['last_name'],
                $this->crypto->encrypt($contactRaw),
                $this->crypto->contactBlindIndex($contactRaw),
                $this->crypto->contactLast4BlindIndex($contactRaw),
                $this->crypto->encrypt($emailRaw),
                $this->crypto->emailBlindIndex($emailRaw),
            ]);
            $residentId = (int) $this->db->lastInsertId();
            $this->db->prepare('INSERT INTO resident_user_profiles (user_id, resident_id) VALUES (?, ?)')->execute([$userId, $residentId]);
            $this->db->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log($exception->getMessage());
            return false;
        }
    }

    /**
     * Create the public resident account, its matching resident record, and the
     * profile link as one transaction.  A resident must never be able to sign in
     * without a corresponding resident profile.
     */
    public function createResidentAccount(array $data): array
    {
        try {
            $this->db->beginTransaction();

            $role = $this->db->prepare("SELECT role_id FROM roles WHERE role_name = 'Resident' LIMIT 1");
            $role->execute();
            $residentRoleId = $role->fetchColumn();
            if ($residentRoleId === false) {
                throw new RuntimeException('The Resident role has not been configured.');
            }

            $contactRaw = !empty($data['contact_no']) ? trim((string) $data['contact_no']) : null;
            $emailRaw = !empty($data['email']) ? trim((string) $data['email']) : null;

            $user = $this->db->prepare(
                "INSERT INTO users (first_name, last_name, username, email, email_hash, contact_no, contact_no_hash, password_hash, role_id, status, google_subject)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Active', ?)"
            );
            $user->execute([
                $data['first_name'],
                $data['last_name'],
                $data['username'],
                $this->crypto->encrypt($emailRaw),
                $this->crypto->emailBlindIndex($emailRaw),
                $this->crypto->encrypt($contactRaw),
                $this->crypto->contactBlindIndex($contactRaw),
                self::hashPassword($data['password']),
                $residentRoleId,
                $data['google_subject'],
            ]);
            $userId = (int) $this->db->lastInsertId();

            $purokClean = trim((string) ($data['purok'] ?? ''));
            $addressClean = trim((string) ($data['address'] ?? '')) ?: null;
            $resolvedPurok = $purokClean !== '' ? $purokClean : self::extractPurokFromAddress($addressClean);
            $encryptedAddress = $addressClean !== null ? $this->crypto->encrypt($addressClean) : null;

            $resident = $this->db->prepare(
                "INSERT INTO residents (first_name, last_name, contact_no, contact_no_hash, contact_last4_hash, email, email_hash, purok, address, barangay, city_municipality, residency_verified)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Tumana', 'Marikina City', 0)"
            );
            $resident->execute([
                $data['first_name'],
                $data['last_name'],
                $this->crypto->encrypt($contactRaw),
                $this->crypto->contactBlindIndex($contactRaw),
                $this->crypto->contactLast4BlindIndex($contactRaw),
                $this->crypto->encrypt($emailRaw),
                $this->crypto->emailBlindIndex($emailRaw),
                $resolvedPurok,
                $encryptedAddress,
            ]);
            $residentId = (int) $this->db->lastInsertId();

            $profile = $this->db->prepare('INSERT INTO resident_user_profiles (user_id, resident_id) VALUES (?, ?)');
            $profile->execute([$userId, $residentId]);

            $this->db->commit();
            return ['success' => true, 'user_id' => $userId, 'resident_id' => $residentId];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                return ['success' => false, 'code' => 'duplicate', 'message' => 'That username or email address is already registered.'];
            }
            error_log($exception->getMessage());
            return ['success' => false, 'code' => 'unavailable', 'message' => 'Unable to create your account at this time.'];
        }
    }

    public function usernameInUse(string $username, ?int $exceptUserId = null): bool
    {
        $sql = 'SELECT 1 FROM users WHERE username = ?';
        $values = [$username];
        if ($exceptUserId !== null) {
            $sql .= ' AND user_id <> ?';
            $values[] = $exceptUserId;
        }
        $stmt = $this->db->prepare($sql . ' LIMIT 1');
        $stmt->execute($values);
        return (bool) $stmt->fetchColumn();
    }

    public function emailInUse(string $email, ?int $exceptUserId = null): bool
    {
        $emailHash = $this->crypto->emailBlindIndex($email);
        $sql = 'SELECT 1 FROM users WHERE ((? IS NOT NULL AND email_hash = ?) OR LOWER(email) = LOWER(?))';
        $values = [$emailHash, $emailHash, trim($email)];
        if ($exceptUserId !== null) {
            $sql .= ' AND user_id <> ?';
            $values[] = $exceptUserId;
        }
        $stmt = $this->db->prepare($sql . ' LIMIT 1');
        $stmt->execute($values);
        return (bool) $stmt->fetchColumn();
    }

    public function contactInUse(string $contactNo, ?int $exceptUserId = null): bool
    {
        $normalized = trim($contactNo);
        if ($normalized === '') {
            return false;
        }
        $contactHash = $this->crypto->contactBlindIndex($normalized);
        $sql = 'SELECT 1 FROM users WHERE ((? IS NOT NULL AND contact_no_hash = ?) OR contact_no = ?)';
        $values = [$contactHash, $contactHash, $normalized];
        if ($exceptUserId !== null) {
            $sql .= ' AND user_id <> ?';
            $values[] = $exceptUserId;
        }
        $stmt = $this->db->prepare($sql . ' LIMIT 1');
        $stmt->execute($values);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Extracts a normalized "Purok X" label from a resident street address when present.
     */
    public static function extractPurokFromAddress(?string $address): ?string
    {
        $addr = trim((string) $address);
        if ($addr === '') {
            return null;
        }
        if (preg_match('/\bPurok\s*([0-9]+[A-Za-z]?)\b/i', $addr, $m) === 1) {
            return 'Purok ' . strtoupper($m[1]);
        }
        if (preg_match('/\b(Non-Resident|Outside\s+Tumana)\b/i', $addr) === 1) {
            return 'Outside Tumana';
        }
        return null;
    }

    /**
     * Generates a unique Resident handle in the RES-TMN-XXXXX format.
     */
    public function generateResidentHandle(): string
    {
        $nextId = (int) ($this->db->query('SELECT COALESCE(MAX(user_id), 0) + 1 FROM users')->fetchColumn() ?: 1);
        for ($offset = 0; $offset < 50; $offset++) {
            $candidate = sprintf('RES-TMN-%05d', $nextId + $offset);
            if (!$this->usernameInUse($candidate)) {
                return $candidate;
            }
        }
        return 'RES-TMN-' . strtoupper(bin2hex(random_bytes(3)));
    }

    /**
     * Updates the signed-in Resident's own profile details for remote BPSO verification.
     *
     * @param array<string, mixed> $data
     */
    public function updateResidentOwnProfile(int $userId, array $data): array
    {
        if ($userId <= 0) {
            return ['success' => false, 'message' => 'A valid resident session is required.'];
        }

        require_once __DIR__ . '/../services/ValidationService.php';
        $firstName = ValidationService::normalizeWhitespace((string) ($data['first_name'] ?? ''));
        $middleName = ValidationService::normalizeWhitespace((string) ($data['middle_name'] ?? ''));
        $lastName = ValidationService::normalizeWhitespace((string) ($data['last_name'] ?? ''));
        $contactNo = trim((string) ($data['contact_no'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $purok = trim((string) ($data['purok'] ?? ''));
        $address = ValidationService::normalizeWhitespace((string) ($data['address'] ?? ''));

        if (!ValidationService::name($firstName, 100, true, false) || !ValidationService::name($lastName, 100, true, false)) {
            return ['success' => false, 'message' => 'Enter a valid legal first and last name using letters, spaces, hyphens, apostrophes, or periods only.'];
        }
        if (!ValidationService::name($middleName, 100, false, false)) {
            return ['success' => false, 'message' => 'Middle name must contain valid name characters and be 100 characters or fewer.'];
        }
        if (!ValidationService::mobile($contactNo, false)) {
            return ['success' => false, 'message' => 'Enter a valid 11-digit Philippine mobile number starting with 09 (e.g., 09171234567).'];
        }
        if ($contactNo !== '') {
            $contactNo = ValidationService::normalizeMobile($contactNo);
        }
        if ($email !== '' && (!ValidationService::email($email) || mb_strlen($email) > 150)) {
            return ['success' => false, 'message' => 'Enter a valid email address.'];
        }
        if ($email !== '' && $this->emailInUse($email, $userId)) {
            return ['success' => false, 'message' => 'That email address is already linked to another account.'];
        }
        if ($address !== '' && !ValidationService::addressStrict($address, 3, 255, false)) {
            return ['success' => false, 'message' => 'Enter a valid Barangay Tumana street address using standard alphanumeric and address characters.'];
        }
        if ($purok === '' && $address === '') {
            return ['success' => false, 'message' => 'Provide your Purok or Barangay Tumana street address.'];
        }

        $this->db->beginTransaction();
        try {
            $linkStmt = $this->db->prepare(
                'SELECT r.resident_id, r.purok
                 FROM resident_user_profiles p
                 INNER JOIN residents r ON r.resident_id = p.resident_id
                 WHERE p.user_id = ?
                 LIMIT 1 FOR UPDATE'
            );
            $linkStmt->execute([$userId]);
            $linkRow = $linkStmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $residentId = (int) ($linkRow['resident_id'] ?? 0);
            if ($residentId <= 0) {
                throw new DomainException('No linked resident profile was found for this account.');
            }

            if ($purok !== '') {
                require_once __DIR__ . '/../services/BlockOptions.php';
                $existingPurok = trim((string) (PiiCryptoService::decryptField($linkRow['purok'] ?? null) ?? ''));
                $legacyPuroks = $existingPurok !== '' ? [$existingPurok] : [];
                if (!BlockOptions::isAllowed($purok, [
                    'allowEmpty' => false,
                    'allowNonResident' => true,
                    'legacyValues' => $legacyPuroks,
                ])) {
                    throw new DomainException(BlockOptions::validationMessage('Block / Area'));
                }
            }

            $contactVal = $contactNo !== '' ? $contactNo : null;
            $emailVal = $email !== '' ? $email : null;
            $middleVal = $middleName !== '' ? $middleName : null;
            $purokVal = $purok !== '' ? mb_substr($purok, 0, 100) : null;
            $addrVal = $address !== '' ? $address : null;

            $this->db->prepare(
                'UPDATE users
                 SET first_name = ?,
                     middle_name = ?,
                     last_name = ?,
                     email = COALESCE(?, email),
                     email_hash = COALESCE(?, email_hash),
                     contact_no = ?,
                     contact_no_hash = ?
                 WHERE user_id = ?'
            )->execute([
                $firstName,
                $middleVal,
                $lastName,
                $emailVal !== null ? $this->crypto->encrypt($emailVal) : null,
                $emailVal !== null ? $this->crypto->emailBlindIndex($emailVal) : null,
                $this->crypto->encrypt($contactVal),
                $this->crypto->contactBlindIndex($contactVal),
                $userId,
            ]);

            $this->db->prepare(
                'UPDATE residents
                 SET first_name = ?,
                     middle_name = ?,
                     last_name = ?,
                     contact_no = ?,
                     contact_no_hash = ?,
                     contact_last4_hash = ?,
                     email = COALESCE(?, email),
                     email_hash = COALESCE(?, email_hash),
                     purok = ?,
                     address = ?,
                     house_street = COALESCE(?, house_street)
                 WHERE resident_id = ?'
            )->execute([
                $firstName,
                $middleVal,
                $lastName,
                $this->crypto->encrypt($contactVal),
                $this->crypto->contactBlindIndex($contactVal),
                $this->crypto->contactLast4BlindIndex($contactVal),
                $emailVal !== null ? $this->crypto->encrypt($emailVal) : null,
                $emailVal !== null ? $this->crypto->emailBlindIndex($emailVal) : null,
                $purokVal,
                $addrVal,
                $addrVal,
                $residentId,
            ]);

            $this->db->commit();
            return ['success' => true, 'resident_id' => $residentId, 'message' => 'Your resident profile was updated and is ready for BPSO verification.'];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof DomainException) {
                return ['success' => false, 'message' => $e->getMessage()];
            }
            error_log('updateResidentOwnProfile error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to update your resident profile right now.'];
        }
    }

    public function update(int $id, array $data): array
    {
        try {
            $contactRaw = isset($data['contact_no']) && trim((string) $data['contact_no']) !== '' ? trim((string) $data['contact_no']) : null;
            $emailRaw = isset($data['email']) && trim((string) $data['email']) !== '' ? trim((string) $data['email']) : null;
            $sql = 'UPDATE users SET first_name=?, last_name=?, username=?, email=?, email_hash=?, contact_no=?, contact_no_hash=?, role_id=?';
            $values = [
                $data['first_name'],
                $data['last_name'],
                $data['username'],
                $this->crypto->encrypt($emailRaw),
                $this->crypto->emailBlindIndex($emailRaw),
                $this->crypto->encrypt($contactRaw),
                $this->crypto->contactBlindIndex($contactRaw),
                $data['role_id']
            ];
            if ($data['password'] !== '') {
                $sql .= ', password_hash=?, status=\'Active\', email_verification_token=NULL, email_verification_expires_at=NULL';
                $values[] = self::hashPassword($data['password']);
            }
            $sql .= ' WHERE user_id=?';
            $values[] = $id;
            $stmt = $this->db->prepare($sql);
            $stmt->execute($values);
            if ($stmt->rowCount() === 0) {
                $exists = $this->db->prepare('SELECT 1 FROM users WHERE user_id = ?');
                $exists->execute([$id]);
                return $exists->fetchColumn()
                    ? ['success' => true]
                    : ['success' => false, 'message' => 'User was not found.'];
            }
            return ['success' => true];
        } catch (PDOException $exception) {
            return $this->databaseError($exception);
        }
    }

    public function delete(int $id): array
    {
        try {
            $stmt = $this->db->prepare('DELETE FROM users WHERE user_id=?');
            $stmt->execute([$id]);
            return $stmt->rowCount() === 1 ? ['success' => true] : ['success' => false, 'message' => 'User was not found.'];
        } catch (PDOException $exception) {
            return ['success' => false, 'message' => 'This user cannot be deleted because their account is referenced by case records.'];
        }
    }

    private function databaseError(PDOException $exception): array
    {
        if ($exception->getCode() === '23000') return ['success' => false, 'message' => 'Username or email address is already in use.'];
        error_log($exception->getMessage());
        return ['success' => false, 'message' => 'Unable to save the user account.'];
    }
}
