<?php
declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once __DIR__ . '/../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

if (($_SESSION['role_name'] ?? '') === 'Resident') {
    header('Location: ../complaints/complaint-create.php', true, 303);
    exit;
}

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/services/CsrfService.php';
require_once __DIR__ . '/../../../backend/services/GoogleResidentIdentity.php';

$identity = $_SESSION['resident_google_registration'] ?? [];
$googleConfigured = GoogleResidentIdentity::clientId() !== '';
$confirmedEmail = $googleConfigured && ($identity['expires_at'] ?? 0) > time() ? $identity['email'] : null;
$googleProfile = $confirmedEmail !== null;

$error = (string) ($_GET['error'] ?? '');
$flashError = $_SESSION['register_validation_error'] ?? null;
$oldRegister = is_array($_SESSION['register_old'] ?? null) ? $_SESSION['register_old'] : [];
unset($_SESSION['register_validation_error'], $_SESSION['register_old']);

$messages = [
    'validation' => 'Please review the required fields, email address, Philippine mobile number, and password requirements.',
    'duplicate' => 'That email address or mobile number is already registered.',
    'unavailable' => 'We could not create your account right now. Please try again later.',
    'google_required' => 'Confirm your Gmail address before registering.',
    'session_expired' => 'Your registration session expired. Please submit your details again.',
];
$displayError = is_string($flashError) && $flashError !== ''
    ? $flashError
    : ($messages[$error] ?? null);
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php require __DIR__ . '/../../layouts/connectivity.php'; ?>
    <meta name="referrer" content="no-referrer-when-downgrade">
    <title>Create Resident Account | AGAP</title>
    <link rel="icon" type="image/jpeg" href="../../assets/images/tumana_logo.jpg">
    <link rel="stylesheet" href="../../assets/css/resident-auth.css?v=<?= filemtime(__DIR__ . '/../../assets/css/resident-auth.css') ?>">
</head>
<body class="resident-auth-page resident-registration-page">
    <main class="resident-auth-shell resident-register-shell">
        <section class="resident-auth-intro" aria-labelledby="resident-register-title">
            <a class="resident-brand" href="../landing/index.php" aria-label="Return to the AGAP home page">
                <img src="../../assets/images/tumana_logo.jpg" alt="Barangay Tumana seal">
                <span><strong>AGAP</strong><small>Barangay Tumana, Marikina City</small></span>
            </a>
            <div>
                <p class="resident-eyebrow">Resident Services</p>
                <h1 id="resident-register-title">Start with a <span>secure resident account.</span></h1>
                <p>Your account lets you submit a concern online and view its status after staff screening.</p>
            </div>
            <div class="resident-registration-note"><strong>No ID Upload Required</strong><span>Your contact details help the Barangay coordinate with you. Address and residency details are verified separately during BPSO review or complaint intake.</span></div>
        </section>

        <section class="resident-auth-panel" aria-label="Create a resident account">
            <div class="resident-auth-card resident-register-card">
                <div class="resident-registration-heading">
                    <div>
                        <p class="resident-eyebrow">Resident Registration</p>
                        <h2>Complete your resident profile</h2>
                    </div>
                </div>
                <p class="resident-auth-lead">
                    <?= $googleProfile ? 'Your Gmail is confirmed. Complete your resident profile to continue to complaint submission.' : 'Enter your details and Gmail address to create a resident profile.' ?>
                </p>

                <?php if ($displayError !== null): ?>
                    <div class="resident-message error" role="alert"><?= htmlspecialchars($displayError, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>

                <?php require __DIR__ . '/profile-form.php'; ?>

                <?php
                if (!$googleProfile) {
                    ob_start();
                    require __DIR__ . '/google-sign-in.php';
                    $googleSignInHtml = trim((string) ob_get_clean());
                    if ($googleSignInHtml !== ''):
                ?>
                <div class="resident-login-google">
                    <div class="resident-login-divider"><span>or</span></div>
                    <?= $googleSignInHtml ?>
                </div>
                <?php
                    endif;
                }
                ?>

                <p class="resident-switch">Already registered? <a href="login.php">Sign in to Resident Portal</a></p>
                <p class="resident-staff-link"><a href="../auth/login.php">Authorized personnel? Sign in to the Staff Portal</a></p>
            </div>
        </section>
    </main>
    <?php include __DIR__ . '/terms-modal.php'; ?>
    <script src="../../assets/js/resident-password-toggle.js" defer></script>
    <script src="../../assets/js/resident-register.js?v=<?= filemtime(__DIR__ . '/../../assets/js/resident-register.js') ?>" defer></script>
</body>
</html>
