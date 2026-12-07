<?php
require_once __DIR__ . '/../../../backend/services/BlockOptions.php';
$prefillName = $googleProfile
    ? trim((string) (($identity['first_name'] ?? '') . ' ' . ($identity['last_name'] ?? '')))
    : trim((string) ($oldRegister['full_name'] ?? ''));
$prefillEmail = $googleProfile
    ? (string) $confirmedEmail
    : trim((string) ($oldRegister['email'] ?? ''));
$prefillContact = preg_replace('/\D+/', '', (string) ($oldRegister['contact_no'] ?? '')) ?? '';
$prefillPurok = trim((string) ($oldRegister['purok'] ?? ''));
$prefillAddress = trim((string) ($oldRegister['address'] ?? ''));
$emailAlreadyOtpVerified = false;
if (!$googleProfile && $prefillEmail !== '') {
    require_once __DIR__ . '/../../../backend/services/EmailOtpService.php';
    $emailAlreadyOtpVerified = EmailOtpService::isEmailVerified($prefillEmail);
}
?>
<form id="residentRegistrationForm" action="../../../backend/api/auth/register-resident.php" method="post" class="resident-profile-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CsrfService::token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="account_mode" value="<?= $googleProfile ? 'google' : 'standard' ?>">
    <div class="resident-profile-fields">
        <div class="resident-name-grid">
            <div class="resident-field">
                <label for="full_name">Full name <?= $googleProfile ? '(from Google) <span>*</span>' : '<span>*</span>' ?></label>
                <input id="full_name" name="full_name" type="text" autocomplete="name" maxlength="201" placeholder="e.g., Maria Clara Santos" value="<?= htmlspecialchars($prefillName, ENT_QUOTES, 'UTF-8') ?>" required>
                <small class="resident-field-error" data-error-for="full_name" aria-live="polite"></small>
            </div>
            <div class="resident-field">
                <label for="email"><?= $googleProfile ? 'Google-confirmed Gmail <span>*</span>' : 'Gmail address <span>*</span>' ?></label>
                <div style="display:flex; gap:8px; align-items:stretch;">
                    <input id="email" name="email" type="email" autocomplete="email" maxlength="150" pattern="[a-zA-Z0-9._%+\-]+@gmail\.com" title="Enter a valid Gmail address ending in @gmail.com." placeholder="e.g., juandelacruz@gmail.com" value="<?= htmlspecialchars($prefillEmail, ENT_QUOTES, 'UTF-8') ?>" <?= $googleProfile ? 'readonly' : '' ?> required style="flex:1; min-width:0;">
                    <?php if (!$googleProfile): ?>
                        <button type="button" id="btnSendEmailOtp" style="white-space:nowrap; padding:0 12px; border-radius:8px; border:1px solid #1b6553; background:#f0fdf4; color:#1b6553; font-weight:700; font-size:0.82rem; cursor:pointer;"><?= $emailAlreadyOtpVerified ? 'Verified' : 'Send OTP' ?></button>
                    <?php endif; ?>
                </div>
                <small class="resident-field-error" data-error-for="email" aria-live="polite"></small>
                <?php if (!$googleProfile): ?>
                    <div id="emailVerifiedBadge" <?= $emailAlreadyOtpVerified ? '' : 'hidden' ?> style="margin-top:6px; display:<?= $emailAlreadyOtpVerified ? 'inline-flex' : 'none' ?>; align-items:center; gap:6px; padding:3px 10px; border-radius:999px; background:#dcfce7; color:#166534; font-size:0.78rem; font-weight:700;">
                        ✓ Email verified via OTP
                    </div>
                    <div id="emailOtpSection" hidden style="margin-top:8px; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; background:#f8fafc;">
                        <label for="email_otp" style="display:block; font-size:0.78rem; font-weight:700; color:#1e293b; margin-bottom:4px;">Enter 6-digit Email OTP</label>
                        <div style="display:flex; gap:8px; align-items:center;">
                            <input id="email_otp" name="email_otp" type="text" inputmode="numeric" maxlength="6" pattern="\d{6}" autocomplete="one-time-code" placeholder="6-digit code" style="flex:1; min-width:0; letter-spacing:3px; font-weight:700;">
                            <button type="button" id="btnVerifyEmailOtp" style="white-space:nowrap; padding:8px 14px; border-radius:8px; border:none; background:#1b6553; color:#ffffff; font-weight:700; font-size:0.82rem; cursor:pointer;">Verify Code</button>
                        </div>
                        <small id="emailOtpStatus" style="display:block; margin-top:5px; font-size:0.78rem; color:#475569;" aria-live="polite"></small>
                        <small class="resident-field-error" data-error-for="email_otp" aria-live="polite"></small>
                    </div>
                    <input type="hidden" id="emailOtpVerifiedFlag" value="<?= $emailAlreadyOtpVerified ? '1' : '0' ?>">
                <?php endif; ?>
            </div>
        </div>
        <?php if (!$googleProfile): ?>
            <div class="resident-name-grid">
                <div class="resident-field">
                    <label for="password">Password <span>*</span></label>
                    <div class="resident-password-wrap">
                        <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" placeholder="At least 12 characters" required>
                        <button class="resident-password-toggle" type="button" aria-controls="password" aria-label="Show password">Show</button>
                    </div>
                    <small class="resident-field-error" data-error-for="password" aria-live="polite"></small>
                </div>
                <div class="resident-field">
                    <label for="password_confirmation">Confirm password <span>*</span></label>
                    <div class="resident-password-wrap">
                        <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" placeholder="Re-enter password" required>
                        <button class="resident-password-toggle" type="button" aria-controls="password_confirmation" aria-label="Show password confirmation">Show</button>
                    </div>
                    <small class="resident-field-error" data-error-for="password_confirmation" aria-live="polite"></small>
                </div>
            </div>
            <p class="resident-password-help">Use at least 12 characters with an uppercase letter, lowercase letter, and number.</p>
        <?php endif; ?>
    </div>
    <div class="resident-field">
        <label for="contact_no">Philippine mobile number <span>*</span></label>
        <input id="contact_no" name="contact_no" type="tel" inputmode="numeric" pattern="^09\d{9}$" minlength="11" maxlength="11" title="Enter an 11-digit Philippine mobile number starting with 09 (numbers only)." autocomplete="tel-national" placeholder="e.g., 09171234567" value="<?= htmlspecialchars($prefillContact, ENT_QUOTES, 'UTF-8') ?>" required>
        <small class="resident-field-hint">11-digit Philippine SIM number starting with 09 (numbers only).</small>
        <small class="resident-field-error" data-error-for="contact_no" aria-live="polite"></small>
    </div>
    <div class="resident-field">
        <label for="purok">Barangay Tumana Block / Purok <span>*</span></label>
        <select id="purok" name="purok" required>
            <?= BlockOptions::renderSelectOptions($prefillPurok, ['includeNonResident' => false, 'allowLegacy' => true, 'placeholder' => 'Select Barangay Tumana Block / Purok']) ?>
        </select>
        <small class="resident-field-error" data-error-for="purok" aria-live="polite"></small>
    </div>
    <div class="resident-field">
        <label for="address">Complete street address <span>*</span></label>
        <input id="address" name="address" type="text" minlength="3" maxlength="255" autocomplete="street-address" placeholder="e.g., Block 2 Lot 7, Sampaguita St., Tumana" value="<?= htmlspecialchars($prefillAddress, ENT_QUOTES, 'UTF-8') ?>" required>
        <small class="resident-field-hint">Your Barangay Tumana house/lot number and street for BPSO residency verification.</small>
        <small class="resident-field-error" data-error-for="address" aria-live="polite"></small>
    </div>
    <div class="resident-agreement" id="residentAgreementBox">
        <input id="terms_agreed" name="terms_agreed" type="checkbox" value="1" required disabled data-terms-locked="1" aria-label="I agree to the Resident Portal User Agreement and Privacy Notice">
        <span>I have read and agree to the </span><button type="button" data-open-resident-terms>Resident Portal User Agreement and Privacy Notice</button><span>.</span>
        <small class="resident-field-hint resident-terms-scroll-hint" id="termsScrollHint">Open and scroll to the bottom of the agreement above to unlock this checkbox.</small>
        <small class="resident-field-error resident-field-error--full" data-error-for="terms_agreed" aria-live="polite"></small>
    </div>
    <button class="resident-submit" type="submit">Save Profile &amp; Continue to Complaint Form <span aria-hidden="true">→</span></button>
</form>
