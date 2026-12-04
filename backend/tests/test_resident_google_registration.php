<?php

declare(strict_types=1);

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

require_once __DIR__ . '/../controllers/AuthController.php';
require_once __DIR__ . '/../../vendor/autoload.php';

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function signingKey(): array
{
    $options = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];
    $laragonConfig = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (is_readable($laragonConfig)) {
        $options['config'] = $laragonConfig;
    }
    $key = openssl_pkey_new($options);
    check($key !== false && openssl_pkey_export($key, $private, null, $options), 'Generate the test signing key');
    return [$private, openssl_pkey_get_details($key)['key']];
}

function expectRejected(callable $verify): void
{
    try {
        $verify();
    } catch (DomainException | UnexpectedValueException) {
        return;
    }
    throw new RuntimeException('An invalid Google credential was accepted');
}

$db = (new Database())->connect();
$target = (string) $db->query('SELECT DATABASE()')->fetchColumn();
check($target !== 'agap_db' && $target === (string) getenv('DB_NAME'), 'Use a disposable test database');

session_start();
$created = [];
try {
    $fixture = bin2hex(random_bytes(6));
    $client = 'fixture-client.apps.googleusercontent.com';
    putenv('GOOGLE_RESIDENT_CLIENT_ID=' . $client);
    $nonce = bin2hex(random_bytes(32));
    $email = 'resident-' . $fixture . '@gmail.com';
    $subject = 'google-' . $fixture;
    [$private, $public] = signingKey();
    [$otherPrivate] = signingKey();
    $keys = ['fixture' => new Key($public, 'RS256')];
    $claims = [
        'iss' => 'https://accounts.google.com', 'aud' => $client, 'iat' => time() - 5,
        'exp' => time() + 120, 'sub' => $subject, 'email' => $email, 'email_verified' => true, 'nonce' => $nonce,
    ];
    $service = new GoogleResidentIdentity();
    $method = new ReflectionMethod($service, 'verifyCredential');
    $verify = static fn (array $fields, string $signer): array =>
        $method->invoke($service, JWT::encode($fields, $signer, 'RS256', 'fixture'), $nonce, $client, $keys);
    $identity = $verify($claims, $private);
    foreach (['aud' => 'wrong', 'iss' => 'wrong', 'exp' => time() - 1, 'nonce' => 'wrong',
        'email_verified' => false, 'email' => 'fixture@example.test'] as $claim => $value) {
        expectRejected(static fn () => $verify(array_replace($claims, [$claim => $value]), $private));
    }
    expectRejected(static fn () => $verify($claims, $otherPrivate));

    $auth = new AuthController();
    $mobileBase = random_int(1000000, 9999997);
    $data = [
        'full_name' => 'Google Fixture',
        'password' => 'FixturePassword46', 'password_confirmation' => 'FixturePassword46',
        'terms_agreed' => '1', 'email' => 'override-' . $fixture . '@example.test',
        'contact_no' => '0917' . str_pad((string) $mobileBase, 7, '0', STR_PAD_LEFT),
        'address' => 'Block 1 Lot 1, Purok 1, Tumana',
    ];
    $googleData = $data + ['account_mode' => 'google'];
    check($auth->registerResident($googleData)['code'] === 'google_required', 'Google registration requires signed Google proof');
    check($auth->acceptResidentGoogleIdentity($identity) === 'register', 'Google begins a new resident registration');
    $account = $auth->registerResident($googleData);
    check(!empty($account['success']) && !empty($account['google_verified']),
        'Google registration succeeds: ' . json_encode($account));
    $created[] = $account;
    $lookup = $db->prepare('SELECT u.email, u.google_subject, r.residency_verified FROM users u
        JOIN resident_user_profiles p USING (user_id) JOIN residents r USING (resident_id) WHERE u.user_id = ?');
    $lookup->execute([$account['user_id']]);
    $profile = $lookup->fetch();
    require_once __DIR__ . '/../services/PiiCryptoService.php';
    check(PiiCryptoService::decryptField($profile['email'] ?? null) === $email && $profile['google_subject'] === $subject, 'Store the signed identity instead of the posted email');
    check((int) $profile['residency_verified'] === 0, 'Email confirmation preserves separate residency review');
    check($auth->acceptResidentGoogleIdentity($identity) === 'signed_in', 'The same Google subject signs in');
    check((int) $_SESSION['user_id'] === (int) $account['user_id'], 'Google signs in to the matching account');
    check($auth->acceptResidentGoogleIdentity(['email' => $email, 'google_subject' => 'different-' . $fixture]) === 'email_in_use',
        'A different subject cannot link by matching email');

    $disposableEmail = array_replace($data, [
        'account_mode' => 'standard',
        'email' => 'standard-' . $fixture . '@mailinator.com',
    ]);
    check(!$auth->registerResident($disposableEmail)['success'] && $auth->registerResident($disposableEmail)['code'] === 'validation', 'Disposable email resident registration is rejected');

    $letterPhone = array_replace($data, [
        'account_mode' => 'standard',
        'email' => 'standard-' . $fixture . '@gmail.com',
        'contact_no' => '0917abc1234',
    ]);
    check(!$auth->registerResident($letterPhone)['success'] && $auth->registerResident($letterPhone)['code'] === 'validation', 'Contact number containing letters is rejected');

    $badPrefixPhone = array_replace($data, [
        'account_mode' => 'standard',
        'email' => 'standard-' . $fixture . '@gmail.com',
        'contact_no' => '08171234567',
    ]);
    check(!$auth->registerResident($badPrefixPhone)['success'] && $auth->registerResident($badPrefixPhone)['code'] === 'validation', 'Non-09 Philippine mobile number is rejected');

    require_once __DIR__ . '/../services/EmailOtpService.php';
    $verifyEmailForTest = static function (string $targetEmail): void {
        $captured = '';
        $sent = EmailOtpService::sendOtp($targetEmail, 'Test', null, static function (string $e, string $n, string $otp) use (&$captured): void {
            $captured = $otp;
        });
        check(!empty($sent['success']) && $captured !== '', 'Test OTP generated for ' . $targetEmail);
        $verified = EmailOtpService::verifyOtp($targetEmail, $captured);
        check(!empty($verified['success']), 'Test OTP verified for ' . $targetEmail);
    };

    $standardData = array_replace($data, [
        'account_mode' => 'standard',
        'email' => 'standard-' . $fixture . '@gmail.com',
        'contact_no' => '0917' . str_pad((string) ($mobileBase + 1), 7, '0', STR_PAD_LEFT),
    ]);
    $verifyEmailForTest($standardData['email']);
    $standard = $auth->registerResident($standardData);
    check($standard['success'] && !$standard['google_verified'], 'Password registration remains available with verified email and PH mobile');
    $created[] = $standard;
    check($auth->loginResident($standardData['email'], $standardData['password']), 'Existing resident signs in with email');
    check($auth->loginResident($standardData['contact_no'], $standardData['password']), 'Existing resident signs in with mobile number');

    putenv('GOOGLE_RESIDENT_CLIENT_ID=disabled');
    $legacyData = array_replace($data, [
        'account_mode' => 'standard',
        'email' => 'legacy-' . $fixture . '@example.com',
        'contact_no' => '0917' . str_pad((string) ($mobileBase + 2), 7, '0', STR_PAD_LEFT),
    ]);
    $verifyEmailForTest($legacyData['email']);
    $legacy = $auth->registerResident($legacyData);
    check($legacy['success'] && !$legacy['google_verified'], 'Registration remains available with a password and verified email when Google is unconfigured');
    $created[] = $legacy;
    check($auth->loginResident($legacyData['email'], $legacyData['password']), 'The password-only account can sign in by email');
} finally {
    foreach ($created as $account) {
        $db->prepare('DELETE FROM users WHERE user_id = ?')->execute([$account['user_id']]);
        $db->prepare('DELETE FROM residents WHERE resident_id = ?')->execute([$account['resident_id']]);
    }
    session_destroy();
}

echo "PASS: Google token verification, resident registration, returning sign-in, and password-only fallback.\n";
