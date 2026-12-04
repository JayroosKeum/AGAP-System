<?php
require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../services/AuditService.php';
require_once __DIR__ . '/../services/ValidationService.php';
require_once __DIR__ . '/../services/EmailVerificationMailer.php';

class UserController {
    private User $user;
    private AuditService $audit;

    public function __construct()
    {
        $this->user = new User();
        $this->audit = new AuditService();
    }

    public function index(bool $staffOnly = false): array
    {
        return $this->user->getAll($staffOnly);
    }

    public function staffRoles(): array
    {
        return $this->user->getStaffRoles();
    }

    public function create(array $data, int $actorId): array
    {
        $validated = $this->validate($data, false);
        if (!$validated['success']) return $validated;
        if ((int) $validated['data']['role_id'] === 1) {
            return ['success' => false, 'message' => 'Creating additional Administrator accounts is not allowed.'];
        }
        $hasPassword = trim((string) ($validated['data']['password'] ?? '')) !== '';
        $token = bin2hex(random_bytes(32));
        $validated['data']['email_verification_token'] = hash('sha256', $token);
        $validated['data']['email_verification_expires_at'] = (new DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s');
        $result = $this->user->create($validated['data']);
        if (!$result['success']) return $result + ['message' => $result['message'] ?? 'Unable to create the user account.'];
        if ($this->user->roleName((int) $validated['data']['role_id']) === 'Resident'
            && !$this->user->createResidentProfileForUser((int) $result['id'], $validated['data'])) {
            return ['success' => false, 'message' => 'The Resident account was created, but its resident profile could not be linked. Remove the account and try again.'];
        }
        if ($hasPassword) {
            $this->audit->log($actorId, 'Created user account with initial password', 'User Management', $result['id']);
            return $result + ['message' => 'User account created successfully.', 'email_sent' => false];
        }
        $this->audit->log($actorId, 'Created pending user account', 'User Management', $result['id']);
        $delivery = $this->sendVerificationEmail((int) $result['id'], $token);
        return $result + ['message' => $delivery
            ? 'User account created. A verification email was sent.'
            : 'User account created, but the verification email could not be sent. You can edit this user to set an initial password or use Resend verification email after configuring mail settings.', 'email_sent' => $delivery];
    }

    public function resendVerificationEmail(int $id, int $actorId): array
    {
        if ($id < 1) return ['success' => false, 'message' => 'A valid user is required.'];
        $recipient = $this->user->pendingVerificationRecipient($id);
        if (!$recipient) return ['success' => false, 'message' => 'Only pending staff accounts can receive a verification email.'];
        $token = bin2hex(random_bytes(32));
        $expiresAt = (new DateTimeImmutable('+24 hours'))->format('Y-m-d H:i:s');
        if (!$this->user->replaceEmailVerificationToken($id, hash('sha256', $token), $expiresAt)) {
            return ['success' => false, 'message' => 'Unable to create a new verification link.'];
        }
        $this->audit->log($actorId, 'Resent staff account verification email', 'User Management', $id);
        if (!$this->sendVerificationEmail($id, $token)) {
            return ['success' => false, 'message' => 'The new verification link was saved, but the email could not be sent. Check Gmail SMTP settings and try again.'];
        }
        return ['success' => true, 'message' => 'A new verification email was sent.'];
    }

    public function resendActivation(int $id, int $actorId): array
    {
        return $this->resendVerificationEmail($id, $actorId);
    }

    public function update(int $id, array $data, int $actorId): array
    {
        if ($id < 1) return ['success' => false, 'message' => 'A valid user is required.'];
        $validated = $this->validate($data, false, $id);
        if (!$validated['success']) return $validated;
        $result = $this->user->update($id, $validated['data']);
        if ($result['success']) $this->audit->log($actorId, 'Updated user account', 'User Management', $id);
        return $result + ['message' => $result['success'] ? 'User account updated.' : ($result['message'] ?? 'Unable to update the user account.')];
    }

    public function setStatus(int $id, string $status, int $actorId): array
    {
        if ($id < 1) {
            return ['success' => false, 'message' => 'A valid user is required.'];
        }
        $normalizedStatus = trim($status);
        if ($id === $actorId && $normalizedStatus === 'Inactive') {
            return ['success' => false, 'message' => 'You cannot disable your own account.'];
        }
        $result = $this->user->setStatus($id, $normalizedStatus);
        if (!empty($result['success'])) {
            $action = $normalizedStatus === 'Inactive' ? 'Disabled user account' : 'Enabled user account';
            $this->audit->log($actorId, $action, 'User Management', $id);
        }
        $defaultMsg = $normalizedStatus === 'Inactive' ? 'User account disabled.' : 'User account enabled.';
        return $result + ['message' => !empty($result['success']) ? $defaultMsg : ($result['message'] ?? 'Unable to update user status.')];
    }

    public function delete(int $id, int $actorId): array
    {
        if ($id < 1) return ['success' => false, 'message' => 'A valid user is required.'];
        if ($id === $actorId) return ['success' => false, 'message' => 'You cannot delete your own account.'];
        $result = $this->user->delete($id);
        if ($result['success']) $this->audit->log($actorId, 'Deleted user account', 'User Management', $id);
        return $result + ['message' => $result['success'] ? 'User account deleted.' : ($result['message'] ?? 'Unable to delete the user account.')];
    }

    private function sendVerificationEmail(int $userId, string $token): bool
    {
        try {
            $recipient = $this->user->pendingVerificationRecipient($userId);
            if (!$recipient) throw new RuntimeException('Pending verification recipient was not found.');
            (new EmailVerificationMailer())->send($recipient['email'], $recipient['first_name'], $recipient['username'], $recipient['role_name'], $token);
            return true;
        } catch (Throwable $exception) {
            error_log('AGAP staff verification email failed for user ID ' . $userId . ': ' . $exception->getMessage());
            return false;
        }
    }

    private function validate(array $data, bool $passwordRequired, ?int $exceptUserId = null): array
    {
        $firstName = ValidationService::normalizeWhitespace((string) ($data['first_name'] ?? ''));
        $lastName = ValidationService::normalizeWhitespace((string) ($data['last_name'] ?? ''));
        $username = trim((string) ($data['username'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $contactNo = trim((string) ($data['contact_no'] ?? ''));
        $password = (string) ($data['password'] ?? '');
        $passwordConfirmation = (string) ($data['password_confirmation'] ?? '');
        $roleId = filter_var($data['role_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (!ValidationService::name($firstName, 100, true, false)) return ['success' => false, 'message' => 'First name must use letters, spaces, hyphens, apostrophes, or periods only (up to 100 characters).'];
        if (!ValidationService::name($lastName, 100, true, false)) return ['success' => false, 'message' => 'Last name must use letters, spaces, hyphens, apostrophes, or periods only (up to 100 characters).'];
        if (!preg_match('/^[A-Za-z0-9_.-]{3,100}$/', $username)) return ['success' => false, 'message' => 'Username must be 3 to 100 letters, numbers, dots, underscores, or hyphens.'];
        if ($this->user->usernameInUse($username, $exceptUserId)) return ['success' => false, 'message' => 'That username is already in use. Please choose another.'];
        if ($email === '' || !ValidationService::strictEmail($email)) return ['success' => false, 'message' => 'Please enter a valid non-disposable email address (up to 150 characters).'];
        if ($this->user->emailInUse($email, $exceptUserId)) return ['success' => false, 'message' => 'That email address is already in use. Please enter another.'];
        if ($contactNo === '') return ['success' => false, 'message' => 'An 11-digit Philippine mobile number starting with 09 is required.'];
        if (!ValidationService::mobile($contactNo, true)) return ['success' => false, 'message' => 'Please enter a valid 11-digit Philippine mobile number starting with 09 (e.g., 09171234567).'];
        $contactNo = ValidationService::normalizeMobile($contactNo);
        if ($this->user->contactInUse($contactNo, $exceptUserId)) return ['success' => false, 'message' => 'That Philippine mobile number is already in use. Please enter another.'];
        if (!$roleId || !$this->user->roleExists((int) $roleId)) return ['success' => false, 'message' => 'Choose a valid role.'];
        if ($passwordRequired && trim($password) === '') return ['success' => false, 'message' => 'Please enter a password for the new user account.'];
        if ($password !== '' && (strlen($password) < 12 || !preg_match('/[a-z]/', $password) || !preg_match('/[A-Z]/', $password) || !preg_match('/\\d/', $password))) return ['success' => false, 'message' => 'Use at least 12 characters with uppercase, lowercase, and a number for the password.'];
        if ($password !== '' && !hash_equals($password, $passwordConfirmation)) return ['success' => false, 'message' => 'Password confirmation does not match the password.'];
        if ($password === '' && $passwordConfirmation !== '') return ['success' => false, 'message' => 'Enter a password before confirming it.'];

        return ['success' => true, 'data' => ['first_name' => $firstName, 'last_name' => $lastName, 'username' => $username, 'email' => $email, 'contact_no' => $contactNo === '' ? null : $contactNo, 'password' => $password, 'role_id' => (int) $roleId]];
    }
}
