<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/ValidationService.php';

$passed = 0;
$check = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$message}\n";
};

// Valid emails
$check(ValidationService::strictEmail('juan.delacruz@gmail.com'), 'Accepts valid @gmail.com email');
$check(ValidationService::strictEmail('maria@example.com'), 'Accepts valid @example.com email');
$check(ValidationService::strictEmail('user+tag@yahoo.com.ph'), 'Accepts valid multi-level TLD email');
$check(ValidationService::gmail('juan.delacruz@gmail.com'), 'Accepts Gmail address for resident OTP registration');
$check(ValidationService::gmail('JUAN.DELACRUZ@GMAIL.COM'), 'Accepts Gmail domain case-insensitively');
$check(!ValidationService::gmail('juan@school.edu.ph'), 'Rejects non-Gmail address for resident OTP registration');
$check(!ValidationService::gmail('juan@gmail.com.example.org'), 'Rejects lookalike Gmail domain');

// Invalid / malformed / disposable emails
$check(!ValidationService::strictEmail('user@'), 'Rejects email missing domain');
$check(!ValidationService::strictEmail('test@domain'), 'Rejects email missing TLD');
$check(!ValidationService::strictEmail('user name@example.com'), 'Rejects email with spaces');
$check(!ValidationService::strictEmail('user..name@example.com'), 'Rejects email with consecutive dots');
$check(!ValidationService::strictEmail('.username@example.com'), 'Rejects email starting with dot');
$check(!ValidationService::strictEmail('user@mailinator.com'), 'Rejects disposable email domain (mailinator.com)');
$check(!ValidationService::strictEmail('user@tempmail.com'), 'Rejects disposable email domain (tempmail.com)');

// Philippine mobile validation & normalization
$check(ValidationService::mobile('09171234567', true), 'Accepts 11-digit 09XXXXXXXXX mobile');
$check(ValidationService::mobile('+639171234567', true), 'Accepts +639XXXXXXXXX mobile for normalization');
$check(ValidationService::normalizeMobile('+639171234567') === '09171234567', 'Normalizes +639XXXXXXXXX to 09XXXXXXXXX');
$check(!ValidationService::mobile('12345', true), 'Rejects short phone number');
$check(!ValidationService::mobile('08123456789', true), 'Rejects non-09 prefix');
$check(!ValidationService::mobile('0917abc1234', true), 'Rejects phone number with letters');
$check(!ValidationService::mobile('091712345678', true), 'Rejects >11 digit phone number');

echo "Registration validation: {$passed} checks passed.\n";
