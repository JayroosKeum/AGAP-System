<?php

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/Setting.php';
require_once __DIR__ . '/../services/AuditService.php';
require_once __DIR__ . '/../services/PasswordResetService.php';
require_once __DIR__ . '/../services/EmailVerificationMailer.php';
require_once __DIR__ . '/../services/GoogleResidentIdentity.php';

class AuthController {

    private $userModel;
    private AuditService $audit;
    private ?string $lastErrorCode = null;
    private int $lastLockoutMinutes = 15;

    public function __construct()
    {
        $this->userModel = new User();
        $this->audit = new AuditService();
    }

    public function getLastErrorCode(): ?string
    {
        return $this->lastErrorCode;
    }

    public function getLastLockoutMinutes(): int
    {
        return $this->lastLockoutMinutes;
    }

    public function login(
        $username,
        $password
    )
    {
        return $this->attemptLogin((string) $username, (string) $password);
    }

    /** Authenticate only an authorized personnel account. */
    public function loginStaff(string $username, string $password): bool
    {
        return $this->attemptLogin($username, $password, false);
    }

    /** Authenticate only a public resident account. */
    public function loginResident(string $username, string $password): bool
    {
        return $this->attemptLogin($username, $password, true);
    }

    public function registerResident(array $data): array
    {
        $googleConfigured = GoogleResidentIdentity::clientId() !== '';
        $identity = $googleConfigured ? ($_SESSION['resident_google_registration'] ?? null) : null;
        $googleMode = (($data['account_mode'] ?? '') === 'google');
        if ($googleMode && (!$googleConfigured || !is_array($identity) || ($identity['expires_at'] ?? 0) <= time())) {
            return ['success' => false, 'code' => 'google_required', 'message' => 'Confirm your Gmail address with Google first.'];
        }

        require_once __DIR__ . '/../services/ValidationService.php';
        $fullNameNormalized = ValidationService::normalizeWhitespace((string) ($data['full_name'] ?? ''));
        $nameParts = preg_split('/\s+/', $fullNameNormalized, 2) ?: [];
        $firstName = trim((string) ($nameParts[0] ?? ''));
        $lastName = trim((string) ($nameParts[1] ?? ''));
        $username = $this->userModel->generateResidentHandle();
        $email = $googleMode ? strtolower(trim((string) $identity['email'])) : strtolower(trim((string) ($data['email'] ?? '')));
        $contactNo = trim((string) ($data['contact_no'] ?? ''));
        $purok = trim((string) ($data['purok'] ?? ''));
        $address = (string) (preg_replace('/\s+/', ' ', trim((string) ($data['address'] ?? ''))) ?? '');
        // Google accounts do not expose a local password during registration,
        // but the stored fallback credential must still satisfy the same
        // complexity validator as a resident-supplied password.
        $password = $googleMode ? 'Gg1' . bin2hex(random_bytes(32)) : (string) ($data['password'] ?? '');
        $confirmation = $googleMode ? $password : (string) ($data['password_confirmation'] ?? '');

        if (($data['terms_agreed'] ?? '') !== '1') {
            return ['success' => false, 'code' => 'validation', 'message' => 'You must agree to the Resident Portal User Agreement.'];
        }

        if (!ValidationService::name($firstName, 100, true, false) || !ValidationService::name($lastName, 100, true, false)) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter your valid full name (first and last name using letters, spaces, hyphens, apostrophes, or periods only).'];
        }
        if ($email === '' || !ValidationService::strictEmail($email)) {
            $emailMsg = ValidationService::isDisposableEmailDomain($email)
                ? 'Disposable email addresses are not allowed. Please enter a valid personal email address.'
                : 'Enter a valid Gmail address ending in @gmail.com.';
            return ['success' => false, 'code' => 'validation', 'message' => $emailMsg];
        }
        if (!ValidationService::gmail($email)) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter a valid Gmail address ending in @gmail.com.'];
        }
        if (!ValidationService::mobile($contactNo, true)) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter a valid 11-digit Philippine mobile number starting with 09 (numbers only, e.g., 09171234567).'];
        }
        $contactNo = ValidationService::normalizeMobile($contactNo);
        if (mb_strlen($address) < 3 || mb_strlen($address) > 255) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter your complete street address in Barangay Tumana (at least 3 characters).'];
        }
        if ($purok === '') {
            $extractedPurok = array_key_exists('purok', $data) ? null : User::extractPurokFromAddress($address);
            if ($extractedPurok === null || $extractedPurok === '') {
                return ['success' => false, 'code' => 'validation', 'message' => 'Please select your Barangay Tumana Block / Purok.'];
            }
            $purok = $extractedPurok;
        } elseif (mb_strlen($purok) > 100) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Barangay Tumana Block / Purok is too long.'];
        }
        if (($error = $this->passwordError($password, $confirmation)) !== null) {
            return ['success' => false, 'code' => 'validation', 'message' => $error];
        }
        if ($this->userModel->usernameInUse($username)) {
            return ['success' => false, 'code' => 'duplicate', 'message' => 'That username is already registered.'];
        }
        if ($this->userModel->emailInUse($email)) {
            return ['success' => false, 'code' => 'duplicate', 'message' => 'That email address is already registered.'];
        }
        if (!$googleMode) {
            require_once __DIR__ . '/../services/EmailOtpService.php';
            if (!EmailOtpService::isEmailVerified($email)) {
                $inlineOtp = trim((string) ($data['email_otp'] ?? ''));
                if ($inlineOtp !== '') {
                    $otpCheck = EmailOtpService::verifyOtp($email, $inlineOtp);
                    if (empty($otpCheck['success'])) {
                        return ['success' => false, 'code' => 'validation', 'message' => $otpCheck['message'] ?? 'Invalid email OTP.'];
                    }
                } else {
                    return ['success' => false, 'code' => 'validation', 'message' => 'Please verify your email address with the 6-digit OTP sent to your email before registering.'];
                }
            }
        }
        if ($this->userModel->contactInUse($contactNo)) {
            return ['success' => false, 'code' => 'duplicate', 'message' => 'That Philippine mobile number is already registered.'];
        }

        $result = $this->userModel->createResidentAccount([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'username' => $username,
            'email' => $email,
            'contact_no' => $contactNo,
            'purok' => $purok,
            'address' => $address,
            'password' => $password,
            'google_subject' => $googleMode ? $identity['google_subject'] : null,
        ]);
        if ($result['success']) {
            unset($_SESSION['resident_google_registration']);
            if (!$googleMode) {
                require_once __DIR__ . '/../services/EmailOtpService.php';
                EmailOtpService::clear();
            }
            $event = $googleMode ? 'Registered with a Google-verified Gmail address and accepted User Agreement'
                : 'Registered resident portal account and accepted User Agreement';
            $this->audit->log((int) $result['user_id'], $event, 'Resident Portal', (int) $result['resident_id']);
            $result['google_verified'] = $googleMode;
            $account = $this->userModel->findByUsername($username);
            if ($account) {
                $this->establishSession($account);
            }
        }
        return $result;
    }

    /**
     * Quick / Unverified Resident registration with auto-generated RES-TMN-XXXXX handle.
     * Supports deferred identity disclosure until BPSO review or self-service profile completion.
     */
    public function registerQuickResident(array $data): array
    {
        if (($data['terms_agreed'] ?? '') !== '1') {
            return ['success' => false, 'code' => 'validation', 'message' => 'You must agree to the Resident Portal User Agreement.'];
        }

        $password = (string) ($data['password'] ?? '');
        $confirmation = (string) ($data['password_confirmation'] ?? '');
        if (($error = $this->passwordError($password, $confirmation)) !== null) {
            return ['success' => false, 'code' => 'validation', 'message' => $error];
        }

        require_once __DIR__ . '/../services/ValidationService.php';
        $firstName = ValidationService::normalizeWhitespace((string) ($data['first_name'] ?? ''));
        $lastName = ValidationService::normalizeWhitespace((string) ($data['last_name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $contactNo = trim((string) ($data['contact_no'] ?? ''));

        if ($firstName === '') {
            $firstName = 'Unverified';
        }
        if ($lastName === '') {
            $lastName = 'Resident';
        }
        if (!ValidationService::name($firstName, 100, true, false) || !ValidationService::name($lastName, 100, true, false)) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter valid name characters (letters, spaces, hyphens, apostrophes, or periods only).'];
        }
        if ($email !== '' && (!ValidationService::email($email) || mb_strlen($email) > 150)) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter a valid email address or leave it blank for now.'];
        }
        if ($email !== '' && $this->userModel->emailInUse($email)) {
            return ['success' => false, 'code' => 'duplicate', 'message' => 'That email address is already registered.'];
        }
        if ($contactNo !== '' && !ValidationService::mobile($contactNo, false)) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter a valid 11-digit Philippine mobile number starting with 09 (e.g., 09171234567) or leave it blank.'];
        }
        if ($contactNo !== '') {
            $contactNo = ValidationService::normalizeMobile($contactNo);
        }

        $handle = $this->userModel->generateResidentHandle();
        $result = $this->userModel->createResidentAccount([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'username' => $handle,
            'email' => $email !== '' ? $email : null,
            'contact_no' => $contactNo !== '' ? $contactNo : null,
            'password' => $password,
            'google_subject' => null,
        ]);

        if (!empty($result['success'])) {
            $this->audit->log((int) $result['user_id'], 'Registered unverified resident account (' . $handle . ')', 'Resident Portal', (int) $result['resident_id']);
            $userRow = $this->userModel->findByUsername($handle);
            if ($userRow) {
                $this->establishSession($userRow);
            }
            $result['username'] = $handle;
            $result['verification_tier'] = 'Unverified / Pending Verification';
        }
        return $result;
    }

    public function acceptResidentGoogleIdentity(array $identity): string
    {
        unset($_SESSION['resident_google_registration']);
        $account = $this->userModel->findResidentByGoogleSubject($identity['google_subject']);
        if ($account) {
            return $account['status'] === 'Active' && $this->establishSession($account) ? 'signed_in' : 'disabled';
        }
        if ($this->userModel->emailInUse($identity['email'])) {
            return 'email_in_use';
        }
        session_regenerate_id(true);
        $_SESSION['resident_google_registration'] = $identity + ['expires_at' => time() + 900];
        return 'register';
    }

    public function residentEmailPending(string $username, string $password): bool
    {
        return $this->pendingResidentAccount($username, $password) !== null;
    }

    public function resendResidentVerification(string $username, string $password): string
    {
        $account = $this->pendingResidentAccount($username, $password);
        if (!$account) {
            return 'invalid_credentials';
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        $id = (int) $account['user_id'];
        if (!$this->userModel->renewResidentVerificationToken($id, $account['email_verification_token'], $hash)) {
            return 'verification_wait';
        }
        if (!$this->sendResidentVerification($account['email'], $account['first_name'], $token, $id)) {
            $this->userModel->restoreResidentVerificationToken($account, $hash);
            return 'verification_failed';
        }
        return 'verification_sent';
    }

    public function confirmResidentEmail(string $token, string $password): bool
    {
        if ($password === '' || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return false;
        }
        $tokenHash = hash('sha256', $token);
        $passwordHash = $this->userModel->pendingResidentPasswordHash($tokenHash);
        return $passwordHash !== null && password_verify($password, $passwordHash)
            && $this->userModel->confirmResidentEmail($tokenHash);
    }

    private function pendingResidentAccount(string $username, string $password): ?array
    {
        $account = $this->userModel->findResidentByMobileOrEmail($username);
        return $account && $account['role_name'] === 'Resident' && $account['status'] === 'Inactive'
            && !empty($account['email_verification_token']) && is_string($account['password_hash'])
            && password_verify($password, $account['password_hash']) ? $account : null;
    }

    private function sendResidentVerification(string $email, string $firstName, string $token, int $userId): bool
    {
        try {
            (new EmailVerificationMailer())->sendResident($email, $firstName, $token);
            return true;
        } catch (Throwable $exception) {
            error_log('AGAP resident verification email failed for user ID ' . $userId . ': ' . $exception->getMessage());
            return false;
        }
    }

    public function requestPasswordReset(array $data): array
    {
        $identity = trim((string) ($data['identity'] ?? ($data['username'] ?? '')));
        if ($identity === '' || mb_strlen($identity) > 150) {
            return ['success' => false, 'message' => 'Enter your username or email address.'];
        }

        $user = $this->userModel->findActiveByUsernameOrEmail($identity);
        if (!$user) {
            return [
                'success' => true,
                'message' => 'If an active account exists for that username or email, a password reset link has been dispatched to the registered address.',
            ];
        }

        if (empty($user['email'])) {
            return [
                'success' => false,
                'message' => 'This account does not have a registered email address on file. Please contact your Lupon administrator to update your profile.',
            ];
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = (new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s');
        if (!$this->userModel->createPasswordResetToken((int) $user['user_id'], hash('sha256', $token), $expiresAt)) {
            return ['success' => false, 'message' => 'Unable to process the reset request at this time. Please try again.'];
        }

        $this->audit->log((int) $user['user_id'], 'Requested password reset', 'Authentication', (int) $user['user_id']);

        $service = new PasswordResetService();
        $service->send($user['email'], $user['username'], $token, (string) ($user['first_name'] ?? ''));

        $maskedEmail = $this->maskEmail($user['email']);
        return [
            'success' => true,
            'message' => "A password reset link has been sent to {$maskedEmail}. It is valid for 1 hour.",
            'masked_email' => $maskedEmail,
        ];
    }

    public function requestPasswordResetWithGoogle(string $credential, string $nonce): array
    {
        try {
            $identity = (new GoogleResidentIdentity())->confirm($credential, $nonce);
        } catch (Throwable $exception) {
            error_log('Google password reset verification failed: ' . $exception->getMessage());
            return [
                'success' => false,
                'message' => 'Google could not verify this Gmail sign-in. Please try signing in with your Gmail account again.',
            ];
        }

        return $this->dispatchPasswordResetForGoogleIdentity($identity);
    }

    public function dispatchPasswordResetForGoogleIdentity(array $identity): array
    {
        $googleSubject = trim((string) ($identity['google_subject'] ?? ''));
        $email = strtolower(trim((string) ($identity['email'] ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['success' => false, 'message' => 'A valid Gmail address is required.'];
        }

        $user = $this->userModel->findActiveByGoogleSubjectOrEmail($googleSubject, $email);
        if (!$user) {
            return [
                'success' => false,
                'message' => "No active AGAP account is registered with {$email}. Please sign in with the Gmail address linked to your account.",
            ];
        }

        $recipientEmail = !empty($user['email']) ? (string) $user['email'] : $email;
        $token = bin2hex(random_bytes(32));
        $expiresAt = (new DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s');
        if (!$this->userModel->createPasswordResetToken((int) $user['user_id'], hash('sha256', $token), $expiresAt)) {
            return ['success' => false, 'message' => 'Unable to process the reset request at this time. Please try again.'];
        }

        $this->audit->log((int) $user['user_id'], 'Requested password reset via Google Gmail sign-in', 'Authentication', (int) $user['user_id']);

        $service = new PasswordResetService();
        if (!$service->send($recipientEmail, (string) $user['username'], $token, (string) ($user['first_name'] ?? ''))) {
            return [
                'success' => false,
                'message' => 'We verified your Gmail account, but could not send the confirmation email right now. Please try again shortly.',
            ];
        }

        $maskedEmail = $this->maskEmail($recipientEmail);
        return [
            'success' => true,
            'email' => $recipientEmail,
            'masked_email' => $maskedEmail,
            'message' => "Gmail verified ({$recipientEmail}). A password reset confirmation email has been sent to your Gmail inbox (valid for 1 hour). Open that email and click the confirmation link to enter your new password.",
        ];
    }

    public function isPasswordResetTokenValid(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1
            && $this->userModel->hasValidPasswordResetToken(hash('sha256', $token));
    }

    public function resetPassword(array $data): array
    {
        $token = trim((string) ($data['token'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $confirm = (string) ($data['password_confirmation'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || ($error = $this->passwordError($password, $confirm)) !== null) {
            return ['success' => false, 'message' => $error ?? 'This reset link is invalid or has expired.'];
        }
        $result = $this->userModel->consumePasswordResetToken(hash('sha256', $token), $password);
        if ($result['success']) {
            $this->audit->log($result['user_id'], 'Reset password', 'Authentication', $result['user_id']);
            $result['redirect'] = (($result['role_name'] ?? '') === 'Resident') ? '../resident/login.php' : 'login.php';
        }
        return $result + ['message' => $result['success'] ? 'Password reset successfully. Redirecting you to sign in…' : $result['message']];
    }

    public function verifyEmail(array $data): array
    {
        $token = trim((string) ($data['token'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $confirm = (string) ($data['password_confirmation'] ?? '');
        if (!preg_match('/^[a-f0-9]{64}$/', $token) || ($error = $this->passwordError($password, $confirm)) !== null) {
            return ['success' => false, 'message' => $error ?? 'This verification link is invalid or has expired.'];
        }
        $result = $this->userModel->consumeEmailVerificationToken(hash('sha256', $token), $password);
        if ($result['success']) {
            $this->audit->log($result['user_id'], 'Verified staff email and activated account', 'Authentication', $result['user_id']);
        }
        return $result + ['message' => $result['success'] ? 'Email verified. Your account is now active; you can sign in.' : $result['message']];
    }

    public function isEmailVerificationTokenValid(string $token): bool
    {
        return preg_match('/^[a-f0-9]{64}$/', $token) === 1
            && $this->userModel->hasValidEmailVerificationToken(hash('sha256', $token));
    }

    /** Backwards-compatible endpoint for the existing activation page. */
    public function activateAccount(array $data): array
    {
        return $this->verifyEmail($data);
    }

    public function changePassword(array $data, int $userId): array
    {
        $current = (string) ($data['current_password'] ?? '');
        $password = (string) ($data['password'] ?? '');
        $confirm = (string) ($data['password_confirmation'] ?? '');
        if (!$this->userModel->verifyPassword($userId, $current)) {
            return ['success' => false, 'message' => 'Your current password is incorrect.'];
        }
        if (($error = $this->passwordError($password, $confirm)) !== null) {
            return ['success' => false, 'message' => $error];
        }
        if ($current === $password) {
            return ['success' => false, 'message' => 'Choose a password different from your current password.'];
        }
        if (!$this->userModel->updatePassword($userId, $password)) {
            return ['success' => false, 'message' => 'Unable to update the password.'];
        }
        if (session_status() !== PHP_SESSION_ACTIVE) session_start();
        session_regenerate_id(true);
        $this->audit->log($userId, 'Changed password', 'Authentication', $userId);
        return ['success' => true, 'message' => 'Password changed successfully.'];
    }

    private function passwordError(string $password, string $confirm): ?string
    {
        if ($password !== $confirm) {
            return 'Password confirmation does not match.';
        }
        if (strlen($password) < 12 || !preg_match('/[a-z]/', $password) || !preg_match('/[A-Z]/', $password) || !preg_match('/\d/', $password)) {
            return 'Use at least 12 characters with uppercase, lowercase, and a number.';
        }
        return null;
    }

    private function attemptLogin(string $username, string $password, ?bool $residentOnly = null): bool
    {
        $this->lastErrorCode = null;
        $this->lastLockoutMinutes = 15;

        $scopePrefix = $residentOnly === true ? 'res' : ($residentOnly === false ? 'staff' : 'any');
        $loginKey = $this->normalizeLoginAttemptKey($username, $scopePrefix);
        $lockRem = $this->getLockoutRemainingMinutes($loginKey);
        if ($lockRem > 0) {
            $this->lastErrorCode = 'account_locked';
            $this->lastLockoutMinutes = $lockRem;
            return false;
        }

        $user = $residentOnly === true
            ? $this->userModel->findResidentByMobileOrEmail($username)
            : (str_contains($username, '@')
                ? $this->userModel->findByUsernameOrEmail($username)
                : $this->userModel->findByUsername($username));
        $isResident = ($user['role_name'] ?? '') === 'Resident';
        if (
            !$user ||
            $user['status'] !== 'Active' ||
            !is_string($user['password_hash'] ?? null) ||
            !password_verify($password, $user['password_hash']) ||
            ($residentOnly !== null && $residentOnly !== $isResident)
        ) {
            $lockTriggeredMins = $this->recordFailedLoginAttempt($loginKey, $user ? (int) $user['user_id'] : null, $username);
            if ($lockTriggeredMins > 0) {
                $this->lastErrorCode = 'account_locked';
                $this->lastLockoutMinutes = $lockTriggeredMins;
            } else {
                $this->lastErrorCode = 'invalid_credentials';
            }
            return false;
        }

        $this->clearFailedLoginAttempts($loginKey);
        return $this->establishSession($user);
    }

    private function normalizeLoginAttemptKey(string $username, string $scopePrefix): string
    {
        $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
        $normalized = strtolower(trim($username));
        return hash('sha256', "{$scopePrefix}|{$normalized}|{$ip}");
    }

    private function ensureLoginLockoutTable(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS auth_login_attempts (
                key_hash CHAR(64) NOT NULL PRIMARY KEY,
                failed_count INT NOT NULL DEFAULT 0,
                locked_until DATETIME NULL DEFAULT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    private function getLockoutRemainingMinutes(string $keyHash): int
    {
        try {
            $pdo = (new Database())->connect();
            $this->ensureLoginLockoutTable($pdo);
            $stmt = $pdo->prepare('SELECT locked_until FROM auth_login_attempts WHERE key_hash = ? LIMIT 1');
            $stmt->execute([$keyHash]);
            $lockedUntil = $stmt->fetchColumn();
            if (!$lockedUntil) {
                return 0;
            }
            $remSec = strtotime((string) $lockedUntil) - time();
            if ($remSec <= 0) {
                $pdo->prepare('DELETE FROM auth_login_attempts WHERE key_hash = ?')->execute([$keyHash]);
                return 0;
            }
            return (int) ceil($remSec / 60);
        } catch (Throwable $e) {
            error_log('Login lockout check error: ' . $e->getMessage());
            return 0;
        }
    }

    private function recordFailedLoginAttempt(string $keyHash, ?int $userId, string $username): int
    {
        try {
            $pdo = (new Database())->connect();
            $this->ensureLoginLockoutTable($pdo);
            $maxAttempts = max(3, min(10, (int) Setting::getSetting('max_failed_login_attempts', 5, $pdo)));
            $lockMinutes = max(5, min(120, (int) Setting::getSetting('lockout_duration_min', 15, $pdo)));

            $stmt = $pdo->prepare('SELECT failed_count FROM auth_login_attempts WHERE key_hash = ? LIMIT 1');
            $stmt->execute([$keyHash]);
            $current = (int) ($stmt->fetchColumn() ?: 0);
            $nextCount = $current + 1;
            $lockedUntil = ($nextCount >= $maxAttempts)
                ? date('Y-m-d H:i:s', time() + ($lockMinutes * 60))
                : null;

            $up = $pdo->prepare('
                INSERT INTO auth_login_attempts (key_hash, failed_count, locked_until, updated_at)
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    failed_count = VALUES(failed_count),
                    locked_until = VALUES(locked_until),
                    updated_at = NOW()
            ');
            $up->execute([$keyHash, $nextCount, $lockedUntil]);

            if ($lockedUntil !== null) {
                $this->audit->log($userId, "Locked login after {$nextCount} failed attempts for {$username}", 'Authentication', $userId);
                return $lockMinutes;
            }
            return 0;
        } catch (Throwable $e) {
            error_log('Record failed login error: ' . $e->getMessage());
            return 0;
        }
    }

    private function clearFailedLoginAttempts(string $keyHash): void
    {
        try {
            $pdo = (new Database())->connect();
            $this->ensureLoginLockoutTable($pdo);
            $pdo->prepare('DELETE FROM auth_login_attempts WHERE key_hash = ?')->execute([$keyHash]);
        } catch (Throwable) {
            // Non-fatal
        }
    }

    private function establishSession(array $user): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
            session_start();
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = $user['user_id'];
        $_SESSION['role_id'] = $user['role_id'];
        $_SESSION['role_name'] = $user['role_name'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['last_activity'] = time();
        return true;
    }

    private function maskEmail(string $email): string
    {
        $parts = explode('@', $email);
        if (count($parts) !== 2) return 'registered email';
        $name = $parts[0];
        $domain = $parts[1];
        $len = strlen($name);
        if ($len <= 2) {
            $masked = substr($name, 0, 1) . '*';
        } else {
            $masked = substr($name, 0, 1) . str_repeat('*', min(4, $len - 2)) . substr($name, -1);
        }
        return $masked . '@' . $domain;
    }

    public function logout(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $_SESSION = [];
        session_destroy();
    }
}
