<?php

require_once __DIR__ . '/BlockOptions.php';

class ValidationService
{
    public static function required($value): bool
    {
        return is_scalar($value) && trim((string) $value) !== '';
    }

    public static function email($email): bool
    {
        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function isDisposableEmailDomain(string $email): bool
    {
        $parts = explode('@', strtolower(trim($email)));
        if (count($parts) !== 2) {
            return false;
        }
        $domain = $parts[1];
        static $disposableDomains = [
            'mailinator.com',
            'tempmail.com',
            'temp-mail.org',
            'guerrillamail.com',
            '10minutemail.com',
            'yopmail.com',
            'trashmail.com',
            'throwawaymail.com',
            'fakeinbox.com',
            'sharklasers.com',
            'getnada.com',
            'dispostable.com',
            'maildrop.cc',
        ];
        return in_array($domain, $disposableDomains, true);
    }

    public static function strictEmail($email): bool
    {
        if (!is_string($email)) {
            return false;
        }
        $trimmed = trim($email);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > 150) {
            return false;
        }
        if (preg_match('/\s/', $trimmed) === 1) {
            return false;
        }
        if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $parts = explode('@', $trimmed);
        if (count($parts) !== 2) {
            return false;
        }
        [$local, $domain] = $parts;
        if ($local === '' || $domain === '' || str_contains($local, '..') || str_contains($domain, '..')) {
            return false;
        }
        if (str_starts_with($local, '.') || str_ends_with($local, '.')) {
            return false;
        }
        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain) !== 1) {
            return false;
        }
        return !self::isDisposableEmailDomain($trimmed);
    }

    public static function gmail($email): bool
    {
        if (!self::strictEmail($email)) {
            return false;
        }
        $parts = explode('@', strtolower(trim((string) $email)));
        return count($parts) === 2 && $parts[1] === 'gmail.com';
    }

    public static function date($date, string $format = 'Y-m-d'): bool
    {
        if (!is_string($date) || $date === '') return false;
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $date);
        $errors = DateTimeImmutable::getLastErrors();
        return $parsed !== false
            && $parsed->format($format) === $date
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
    }

    public static function futureOrTodayDate($date): bool
    {
        return self::date($date) && $date >= date('Y-m-d');
    }

    public static function pastOrTodayDate($date): bool
    {
        return self::date($date) && $date <= date('Y-m-d') && $date >= '1900-01-01';
    }

    public static function workingDay($date): bool
    {
        if (!self::date($date)) return false;
        $dow = (int) (new DateTimeImmutable($date))->format('N');
        return $dow >= 1 && $dow <= 5;
    }

    public static function dateTime($value, string $format): bool
    {
        if (!is_string($value) || $value === '') return false;
        $parsed = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        return $parsed !== false
            && $parsed->format($format) === $value
            && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0));
    }

    public static function normalizeWhitespace(string $value): string
    {
        return trim((string) (preg_replace('/\s+/u', ' ', $value) ?? $value));
    }

    public static function normalizeMobile(string $value): string
    {
        $digits = preg_replace('/\D+/', '', $value) ?? '';
        if (str_starts_with($digits, '639') && strlen($digits) >= 12) {
            $digits = '0' . substr($digits, 2);
        }
        return substr($digits, 0, 11);
    }

    public static function maxLength($value, int $length): bool
    {
        return is_string($value) && mb_strlen(trim($value), 'UTF-8') <= $length;
    }

    public static function name(string $value, int $maxLength = 100, bool $required = true, bool $allowDigits = false): bool
    {
        $value = self::normalizeWhitespace($value);
        if ($value === '') return !$required;
        $charClass = $allowDigits ? "\\p{L}\\p{M}0-9" : "\\p{L}\\p{M}";
        return mb_strlen($value, 'UTF-8') <= $maxLength
            && preg_match('/\\p{L}/u', $value) === 1
            && preg_match("/^[{$charClass}]+(?:\\.?[ '-][{$charClass}]+|\\.[{$charClass}]+)*\\.?$/u", $value) === 1;
    }

    public static function address(string $value): bool
    {
        return preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/', $value) !== 1;
    }

    public static function addressStrict(string $value, int $minLength = 1, int $maxLength = 255, bool $required = true): bool
    {
        $value = self::normalizeWhitespace($value);
        if ($value === '') return !$required;
        $len = mb_strlen($value, 'UTF-8');
        if ($len < $minLength || $len > $maxLength || !self::address($value)) {
            return false;
        }
        if (preg_match('/[\\p{L}0-9]/u', $value) !== 1) {
            return false;
        }
        return preg_match("/^[\\p{L}\\p{M}0-9\\s.,\\-#\\/'()&]+$/u", $value) === 1;
    }

    public static function freeText($value, int $minLength = 1, int $maxLength = 15000, bool $required = true, bool $allowLineBreaks = true): bool
    {
        if (!is_scalar($value)) return !$required;
        $trimmed = trim((string) $value);
        if ($trimmed === '') return !$required;
        $len = mb_strlen($trimmed, 'UTF-8');
        return $len >= $minLength && $len <= $maxLength && self::text($trimmed, $allowLineBreaks);
    }

    public static function positiveNumber($value, float $min = 0.0, float $max = 1000000.0, bool $integerOnly = false): bool
    {
        if (!is_scalar($value)) return false;
        $raw = trim((string) $value);
        if ($raw === '' || !is_numeric($raw)) return false;
        if ($integerOnly) {
            $parsed = filter_var($raw, FILTER_VALIDATE_INT);
            if ($parsed === false) return false;
            return $parsed >= $min && $parsed <= $max;
        }
        $parsed = filter_var($raw, FILTER_VALIDATE_FLOAT);
        if ($parsed === false || !is_finite($parsed)) return false;
        return $parsed >= $min && $parsed <= $max;
    }

    public static function incidentDateTime(string $rawDt): ?array
    {
        $rawDt = trim($rawDt);
        if ($rawDt === '') return null;
        $formats = ['!Y-m-d\\TH:i', '!Y-m-d\\TH:i:s', '!Y-m-d H:i', '!Y-m-d H:i:s', '!Y-m-d'];
        $parsed = null;
        $hasTime = false;
        foreach ($formats as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $rawDt);
            $errs = DateTimeImmutable::getLastErrors();
            if ($dt !== false && ($errs === false || ($errs['warning_count'] === 0 && $errs['error_count'] === 0))) {
                $parsed = $dt;
                $hasTime = str_contains($fmt, 'H:i');
                break;
            }
        }
        if (!$parsed) return null;
        $dateStr = $parsed->format('Y-m-d');
        if ($dateStr < '1900-01-01') return null;
        $now = new DateTimeImmutable('now');
        if ($hasTime) {
            if ($parsed > $now) return null;
        } else {
            if ($dateStr > $now->format('Y-m-d')) return null;
        }
        return [
            'date' => $dateStr,
            'time' => $hasTime ? $parsed->format('H:i') : null,
            'datetime' => $parsed,
        ];
    }

    public static function text(string $value, bool $allowLineBreaks = false): bool
    {
        $pattern = $allowLineBreaks
            ? '/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/'
            : '/[\\x00-\\x1F\\x7F]/';
        return preg_match($pattern, $value) !== 1;
    }

    public static function mobile(string $value, bool $required = false): bool
    {
        $value = trim($value);
        if ($value === '') return !$required;
        return preg_match('/^(?:09\\d{9}|\\+639\\d{9})$/', $value) === 1;
    }

    public static function phone(string $value, bool $allowLandline = false): bool
    {
        $value = trim($value);
        if ($value === '') return true;
        $compact = preg_replace('/[\s\-().]+/', '', $value) ?? $value;
        if (self::mobile($compact, false)) return true;
        if (!$allowLandline) return false;
        if (preg_match('/^\\+?[0-9 .()\\-]+$/', $value) !== 1) return false;
        $digits = preg_replace('/\\D/', '', $value);
        if (str_starts_with($value, '+')) {
            if (!str_starts_with($digits, '63')) return false;
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '63')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        // Philippine landlines: Metro Manila (02 + 8 digits) or provincial
        // area code (0 + 2 digits) with a 7- or 8-digit subscriber number.
        return preg_match('/^(?:2[0-9]{8}|[3-8][0-9]{8,9})$/', $digits) === 1;
    }

    public static function cleanText($value): string
    {
        return trim(is_scalar($value) ? (string) $value : '');
    }

    /**
     * Validates resident payload against canonical block options, preserving existing legacy values on updates.
     *
     * @param list<string> $legacyPuroks
     */
    public static function residentData(array $input, array $legacyPuroks = []): array
    {
        $first = self::normalizeWhitespace((string) ($input['first_name'] ?? ''));
        $middle = self::normalizeWhitespace((string) ($input['middle_name'] ?? ''));
        $last = self::normalizeWhitespace((string) ($input['last_name'] ?? ''));
        $birthDate = self::cleanText($input['birth_date'] ?? null);
        $gender = self::cleanText($input['gender'] ?? null);
        $civilStatus = self::cleanText($input['civil_status'] ?? null);
        $contact = self::cleanText($input['contact_no'] ?? null);
        $email = strtolower(self::cleanText($input['email'] ?? null));
        $address = self::normalizeWhitespace((string) ($input['address'] ?? ''));
        $purok = self::cleanText($input['purok'] ?? null);
        $tenant = self::cleanText($input['is_tenant'] ?? null);

        if (!self::name($first)) return ['success' => false, 'message' => 'Please enter a valid first name (letters, spaces, hyphens, apostrophes, or periods only).'];
        if (!self::name($last)) return ['success' => false, 'message' => 'Please enter a valid last name (letters, spaces, hyphens, apostrophes, or periods only).'];
        if (!self::name($middle, 100, false)) return ['success' => false, 'message' => 'Please enter a valid middle name (letters, spaces, hyphens, apostrophes, or periods only).'];
        if ($birthDate !== '' && !self::pastOrTodayDate($birthDate)) return ['success' => false, 'message' => 'Please enter a real birth date that is not in the future.'];
        if ($gender !== '' && !in_array($gender, ['Male', 'Female'], true)) return ['success' => false, 'message' => 'Please select a valid gender.'];
        if ($civilStatus !== '' && !in_array($civilStatus, ['Single', 'Married', 'Widowed', 'Separated'], true)) return ['success' => false, 'message' => 'Please select a valid civil status.'];
        if (!self::mobile($contact, false)) return ['success' => false, 'message' => 'Please enter a valid 11-digit Philippine mobile number starting with 09 (e.g., 09171234567).'];
        if ($contact !== '') $contact = self::normalizeMobile($contact);
        if ($email !== '' && (mb_strlen($email) > 150 || !self::email($email))) return ['success' => false, 'message' => 'Please enter a valid email address (up to 150 characters).'];
        if (!self::addressStrict($address, 3, 255, true)) return ['success' => false, 'message' => 'Complete street address is required (valid alphanumeric/address characters only).'];
        if ($purok !== '' && !BlockOptions::isAllowed($purok, [
            'allowEmpty' => true,
            'allowNonResident' => true,
            'legacyValues' => $legacyPuroks,
        ])) {
            return ['success' => false, 'message' => BlockOptions::validationMessage('Block / Area')];
        }
        if (!in_array($tenant, ['0', '1', '2'], true)) return ['success' => false, 'message' => 'Please select a valid residency status.'];

        return ['success' => true, 'data' => [
            'first_name' => $first,
            'middle_name' => $middle === '' ? null : $middle,
            'last_name' => $last,
            'birth_date' => $birthDate === '' ? null : $birthDate,
            'gender' => $gender === '' ? null : $gender,
            'civil_status' => $civilStatus === '' ? null : $civilStatus,
            'contact_no' => $contact === '' ? null : $contact,
            'email' => $email === '' ? null : $email,
            'address' => $address === '' ? null : $address,
            'purok' => $purok === '' ? null : $purok,
            'is_tenant' => (int) $tenant,
        ]];
    }
}
