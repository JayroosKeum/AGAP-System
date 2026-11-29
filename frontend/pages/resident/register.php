<?php
declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

session_start();
if (($_SESSION['role_name'] ?? '') === 'Resident') {
    header('Location: dashboard.php', true, 303);
    exit;
}

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/services/CsrfService.php';
require_once __DIR__ . '/../../../backend/services/GoogleResidentIdentity.php';

$identity = $_SESSION['resident_google_registration'] ?? [];
$googleConfigured = GoogleResidentIdentity::clientId() !== '';
$confirmedEmail = $googleConfigured && ($identity['expires_at'] ?? 0) > time() ? $identity['email'] : null;
$isQuickMode = (($_GET['mode'] ?? '') === 'quick') && $confirmedEmail === null;
$withGoogle = !$isQuickMode && $googleConfigured && (($_GET['mode'] ?? '') !== 'standard');

$error = (string) ($_GET['error'] ?? '');
$messages = [
    'validation' => 'Please review the required fields and password requirements.',
    'duplicate' => 'That email address is already registered.',
    'unavailable' => 'We could not create your account right now. Please try again later.',
    'google_required' => 'Confirm your Gmail address with Google before registering.',
    'session_expired' => 'Your registration session expired. Please submit your details again.',
];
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
            <div class="resident-registration-note"><strong>No ID Upload Required</strong><span>Your contact details and address help the Barangay coordinate with you. Staff will verify your information when needed.</span></div>
        </section>

        <section class="resident-auth-panel" aria-label="Create a resident account">
            <div class="resident-auth-card resident-register-card">
                <div class="resident-registration-heading"><div><p class="resident-eyebrow">Resident Registration</p>
                <h2><?= $isQuickMode ? 'Quick grievance access (Unverified)' : 'Complete your resident profile' ?></h2></div>
                <?php if (!$isQuickMode && $googleConfigured): ?><nav class="resident-registration-tabs" aria-label="Registration method"><a href="register.php" <?= $withGoogle ? 'aria-current="page"' : '' ?>>With Google (Fast)</a><a href="register.php?mode=standard" <?= !$withGoogle ? 'aria-current="page"' : '' ?>>Without Google</a></nav><?php endif; ?></div>
                <p class="resident-auth-lead">
                    <?php if ($isQuickMode): ?>
                        Get an automatically generated <strong>RES-TMN</strong> username immediately. You can submit an online grievance or complete your identity verification later.
                    <?php else: ?>
                        <?= $withGoogle ? 'Confirm your Gmail with Google, then complete your resident profile.' : 'Enter your details to create a resident profile.' ?>
                    <?php endif; ?>
                </p>

                <?php if ($isQuickMode): ?>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px; margin-bottom:16px;">
                        <a href="register.php?mode=standard" style="text-align:center; padding:8px 10px; border-radius:8px; font-size:0.82rem; font-weight:700; text-decoration:none; border:1.5px solid <?= !$isQuickMode ? '#1b6553' : '#cbd5e1' ?>; background:<?= !$isQuickMode ? '#eef6f2' : '#fff' ?>; color:<?= !$isQuickMode ? '#1b6553' : '#475569' ?>;">Standard Account</a>
                        <a href="register.php?mode=quick" style="text-align:center; padding:8px 10px; border-radius:8px; font-size:0.82rem; font-weight:700; text-decoration:none; border:1.5px solid <?= $isQuickMode ? '#1b6553' : '#cbd5e1' ?>; background:<?= $isQuickMode ? '#eef6f2' : '#fff' ?>; color:<?= $isQuickMode ? '#1b6553' : '#475569' ?>;">Quick Handle (RES-TMN)</a>
                    </div>
                <?php endif; ?>

                <?php if (isset($messages[$error])): ?>
                    <div class="resident-message error" role="alert"><?= htmlspecialchars($messages[$error], ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>

                <?php if ($isQuickMode): ?>
                <form action="../../../backend/api/auth/register-resident.php" method="post">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CsrfService::token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="account_mode" value="quick">
                    <div class="resident-field">
                        <label for="quick_handle_preview">Auto-generated Resident Handle</label>
                        <input id="quick_handle_preview" type="text" value="RES-TMN-XXXXX (Assigned automatically)" readonly style="background:#f8fafc; color:#0f766e; font-weight:700;">
                    </div>
                    <div class="resident-name-grid">
                        <div class="resident-field"><label for="quick_first_name">First name (Optional)</label><input id="quick_first_name" name="first_name" type="text" autocomplete="given-name" maxlength="100" placeholder="Optional for now"></div>
                        <div class="resident-field"><label for="quick_last_name">Last name (Optional)</label><input id="quick_last_name" name="last_name" type="text" autocomplete="family-name" maxlength="100" placeholder="Optional for now"></div>
                    </div>
                    <div class="resident-field"><label for="quick_contact_no">Mobile number (Optional)</label><input id="quick_contact_no" name="contact_no" type="tel" inputmode="tel" pattern="[0-9+() .-]{7,20}" maxlength="20" placeholder="Optional for BPSO contact" oninput="this.value=this.value.replace(/[^0-9+() .-]/g,'')"></div>
                    <div class="resident-name-grid">
                        <div class="resident-field">
                            <label for="quick_password">Password <span>*</span></label>
                            <div class="resident-password-wrap">
                                <input id="quick_password" name="password" type="password" autocomplete="new-password" minlength="12" required>
                                <button class="resident-password-toggle" type="button" aria-controls="quick_password" aria-label="Show password">Show</button>
                            </div>
                        </div>
                        <div class="resident-field">
                            <label for="quick_password_confirmation">Confirm password <span>*</span></label>
                            <div class="resident-password-wrap">
                                <input id="quick_password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" required>
                                <button class="resident-password-toggle" type="button" aria-controls="quick_password_confirmation" aria-label="Show password confirmation">Show</button>
                            </div>
                        </div>
                    </div>
                    <p class="resident-password-help">Use at least 12 characters, including an uppercase letter, lowercase letter, and number. Your account starts as <strong>Unverified / Pending Verification</strong> until BPSO validates your details.</p>
                    <div class="resident-agreement">
                        <input id="quick_terms_agreed" name="terms_agreed" type="checkbox" value="1" required aria-label="I agree to the Resident Portal User Agreement and Privacy Notice">
                        <span>I have read and agree to the </span><button type="button" data-open-resident-terms>Resident Portal User Agreement and Privacy Notice</button><span>.</span>
                    </div>
                    <button class="resident-submit" type="submit">Create Quick Account &amp; Continue</button>
                </form>
                <?php else: ?>
                <?php require __DIR__ . '/profile-form.php'; ?>
                <?php endif; ?>

                <p class="resident-switch">Already registered? <a href="login.php">Sign in to Resident Portal</a></p>
                <p class="resident-staff-link"><a href="../auth/login.php">Authorized personnel? Sign in to the Staff Portal</a></p>
            </div>
        </section>
    </main>
    <?php include __DIR__ . '/terms-modal.php'; ?>
    <script src="../../assets/js/resident-password-toggle.js" defer></script>
</body>
</html>
