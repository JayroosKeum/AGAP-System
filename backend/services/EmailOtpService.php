<?php

declare(strict_types=1);

require_once __DIR__ . '/ValidationService.php';
require_once __DIR__ . '/EmailVerificationMailer.php';
require_once __DIR__ . '/../models/User.php';

final class EmailOtpService
{
    private const SESSION_KEY = 'resident_registration_otp';
    private const OTP_TTL_SECONDS = 600;       // 10 minutes
    private const VERIFIED_TTL_SECONDS = 1800; // 30 minutes to complete registration
    private const RESEND_COOLDOWN_SECONDS = 60;
    private const MAX_ATTEMPTS = 5;

    public static function sendOtp(string $email, string $firstName = 'Resident', ?User $userModel = null, ?callable $mailerFn = null): array
    {
        $normalized = strtolower(trim($email));
        if (!ValidationService::strictEmail($normalized)) {
            $msg = ValidationService::isDisposableEmailDomain($normalized)
                ? 'Disposable email addresses are not allowed. Please enter a valid personal email address.'
                : 'Enter a valid Gmail address ending in @gmail.com.';
            return ['success' => false, 'code' => 'validation', 'message' => $msg];
        }
        if (!ValidationService::gmail($normalized)) {
            return [
                'success' => false,
                'code' => 'gmail_required',
                'message' => 'Enter a valid Gmail address ending in @gmail.com before requesting an OTP.',
            ];
        }

        $users = $userModel ?? new User();
        if ($users->emailInUse($normalized)) {
            return ['success' => false, 'code' => 'duplicate', 'message' => 'That email address is already registered.'];
        }

        $now = time();
        $existing = $_SESSION[self::SESSION_KEY] ?? null;
        if (is_array($existing)
            && ($existing['email'] ?? '') === $normalized
            && !empty($existing['sent_at'])
            && ($now - (int) $existing['sent_at']) < self::RESEND_COOLDOWN_SECONDS
        ) {
            $wait = self::RESEND_COOLDOWN_SECONDS - ($now - (int) $existing['sent_at']);
            return [
                'success' => false,
                'code' => 'cooldown',
                'cooldown_seconds' => $wait,
                'message' => "Please wait {$wait} second(s) before requesting another verification code.",
            ];
        }

        $rawOtp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $otpHash = hash('sha256', $normalized . '|' . $rawOtp);

        try {
            if ($mailerFn !== null) {
                $mailerFn($normalized, $firstName, $rawOtp);
            } else {
                (new EmailVerificationMailer())->sendRegistrationOtp($normalized, $firstName, $rawOtp, 10);
            }
        } catch (Throwable $e) {
            error_log('EmailOtpService sendOtp error: ' . $e->getMessage());
            return [
                'success' => false,
                'code' => 'mail_failed',
                'message' => 'Unable to send verification code to that email right now. Please check the email address and try again.',
            ];
        }

        $_SESSION[self::SESSION_KEY] = [
            'email' => $normalized,
            'otp_hash' => $otpHash,
            'expires_at' => $now + self::OTP_TTL_SECONDS,
            'sent_at' => $now,
            'attempts' => 0,
            'verified' => false,
            'verified_at' => null,
        ];

        return [
            'success' => true,
            'message' => 'A 6-digit verification code has been sent to ' . $normalized . '. It expires in 10 minutes.',
            'cooldown_seconds' => self::RESEND_COOLDOWN_SECONDS,
            'expires_in_seconds' => self::OTP_TTL_SECONDS,
        ];
    }

    public static function verifyOtp(string $email, string $rawOtp): array
    {
        $normalized = strtolower(trim($email));
        $code = preg_replace('/\D+/', '', trim($rawOtp)) ?? '';

        if ($normalized === '' || !ValidationService::gmail($normalized)) {
            return ['success' => false, 'code' => 'gmail_required', 'message' => 'Enter a valid Gmail address ending in @gmail.com first.'];
        }
        if (strlen($code) !== 6) {
            return ['success' => false, 'code' => 'validation', 'message' => 'Enter the 6-digit verification code sent to your email.'];
        }

        $record = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($record) || ($record['email'] ?? '') !== $normalized) {
            return ['success' => false, 'code' => 'not_found', 'message' => 'No verification code found for this email. Click Send OTP first.'];
        }

        if (!empty($record['verified']) && (time() - (int) ($record['verified_at'] ?? 0)) <= self::VERIFIED_TTL_SECONDS) {
            return ['success' => true, 'message' => 'Email address is already verified.'];
        }

        if (time() > (int) ($record['expires_at'] ?? 0)) {
            unset($_SESSION[self::SESSION_KEY]);
            return ['success' => false, 'code' => 'expired', 'message' => 'Verification code has expired. Please request a new OTP.'];
        }

        $attempts = (int) ($record['attempts'] ?? 0) + 1;
        if ($attempts > self::MAX_ATTEMPTS) {
            unset($_SESSION[self::SESSION_KEY]);
            return ['success' => false, 'code' => 'too_many_attempts', 'message' => 'Too many incorrect OTP attempts. Please request a new code.'];
        }
        $_SESSION[self::SESSION_KEY]['attempts'] = $attempts;

        $expectedHash = (string) ($record['otp_hash'] ?? '');
        $actualHash = hash('sha256', $normalized . '|' . $code);
        if ($expectedHash === '' || !hash_equals($expectedHash, $actualHash)) {
            $remaining = max(0, self::MAX_ATTEMPTS - $attempts);
            return [
                'success' => false,
                'code' => 'invalid_otp',
                'message' => $remaining > 0
                    ? "Incorrect verification code. {$remaining} attempt(s) remaining."
                    : 'Incorrect verification code. Please request a new OTP.',
            ];
        }

        $_SESSION[self::SESSION_KEY]['verified'] = true;
        $_SESSION[self::SESSION_KEY]['verified_at'] = time();

        return [
            'success' => true,
            'message' => 'Email address verified! You can now complete your registration.',
        ];
    }

    public static function isEmailVerified(string $email): bool
    {
        $normalized = strtolower(trim($email));
        if (!ValidationService::gmail($normalized)) {
            return false;
        }
        $record = $_SESSION[self::SESSION_KEY] ?? null;
        if (!is_array($record) || empty($record['verified'])) {
            return false;
        }
        if (($record['email'] ?? '') !== $normalized) {
            return false;
        }
        $verifiedAt = (int) ($record['verified_at'] ?? 0);
        return $verifiedAt > 0 && (time() - $verifiedAt) <= self::VERIFIED_TTL_SECONDS;
    }

    public static function clear(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }
}
