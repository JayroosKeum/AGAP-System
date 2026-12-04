<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/EmailOtpService.php';

$passed = 0;
$check = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$message}\n";
};

class StubOtpUserModel extends User
{
    public array $takenEmails = ['taken@gmail.com'];

    public function __construct() {}

    public function emailInUse(string $email, ?int $exceptUserId = null): bool
    {
        return in_array(strtolower(trim($email)), $this->takenEmails, true);
    }
}

$_SESSION = [];
$stubUsers = new StubOtpUserModel();
$capturedOtp = '';

// 1. Reject invalid & duplicate emails before sending OTP
$badEmail = EmailOtpService::sendOtp('not-an-email', 'Juan', $stubUsers);
$check(empty($badEmail['success']) && $badEmail['code'] === 'validation', 'Rejects invalid email before sending OTP');

$nonGmail = EmailOtpService::sendOtp('juan@school.edu.ph', 'Juan', $stubUsers);
$check(empty($nonGmail['success']) && $nonGmail['code'] === 'gmail_required', 'Rejects non-Gmail address before sending OTP');

$dupEmail = EmailOtpService::sendOtp('taken@gmail.com', 'Juan', $stubUsers);
$check(empty($dupEmail['success']) && $dupEmail['code'] === 'duplicate', 'Rejects duplicate email before sending OTP');

// 2. Send OTP successfully with stubbed mailer
$sent = EmailOtpService::sendOtp('juan.otp@gmail.com', 'Juan', $stubUsers, static function (string $email, string $name, string $otp) use (&$capturedOtp): void {
    $capturedOtp = $otp;
});
$check(!empty($sent['success']) && strlen($capturedOtp) === 6 && ctype_digit($capturedOtp), 'Generates 6-digit OTP and dispatches mailer');

// 3. Enforce resend cooldown
$cooldown = EmailOtpService::sendOtp('juan.otp@gmail.com', 'Juan', $stubUsers);
$check(empty($cooldown['success']) && $cooldown['code'] === 'cooldown', 'Enforces 60-second resend cooldown');

// 4. Reject wrong OTP and mismatched email
$wrongOtp = EmailOtpService::verifyOtp('juan.otp@gmail.com', '000000' === $capturedOtp ? '111111' : '000000');
$check(empty($wrongOtp['success']) && $wrongOtp['code'] === 'invalid_otp', 'Rejects incorrect OTP');
$check(!EmailOtpService::isEmailVerified('juan.otp@gmail.com'), 'Email remains unverified after wrong OTP');

$mismatch = EmailOtpService::verifyOtp('other@gmail.com', $capturedOtp);
$check(empty($mismatch['success']) && $mismatch['code'] === 'not_found', 'Rejects OTP verification for different email');

// 5. Verify correct OTP
$ok = EmailOtpService::verifyOtp('juan.otp@gmail.com', $capturedOtp);
$check(!empty($ok['success']), 'Verifies matching 6-digit OTP');
$check(EmailOtpService::isEmailVerified('juan.otp@gmail.com'), 'isEmailVerified returns true for verified email');
$check(!EmailOtpService::isEmailVerified('other@gmail.com'), 'isEmailVerified returns false for unverified email');

// 6. Clear OTP state
EmailOtpService::clear();
$check(!EmailOtpService::isEmailVerified('juan.otp@gmail.com'), 'clear() resets verification state');

echo "Email OTP registration: {$passed} checks passed.\n";
