<?php
$prefillName = $googleProfile
    ? trim((string) (($identity['first_name'] ?? '') . ' ' . ($identity['last_name'] ?? '')))
    : trim((string) ($oldRegister['full_name'] ?? ''));
$prefillEmail = $googleProfile
    ? (string) $confirmedEmail
    : trim((string) ($oldRegister['email'] ?? ''));
$prefillContact = preg_replace('/\D+/', '', (string) ($oldRegister['contact_no'] ?? '')) ?? '';
$prefillAddress = trim((string) ($oldRegister['address'] ?? ''));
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
                <input id="email" name="email" type="email" autocomplete="email" maxlength="150" pattern="[a-zA-Z0-9](?:[a-zA-Z0-9._%+\-]*[a-zA-Z0-9])?@gmail\.com" title="Enter a valid @gmail.com email address." placeholder="e.g., juandelacruz@gmail.com" value="<?= htmlspecialchars($prefillEmail, ENT_QUOTES, 'UTF-8') ?>" <?= $googleProfile ? 'readonly' : '' ?> required>
                <small class="resident-field-error" data-error-for="email" aria-live="polite"></small>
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
        <label for="address">Complete Address (Purok &amp; Street) <span>*</span></label>
        <input id="address" name="address" type="text" autocomplete="street-address" minlength="5" maxlength="255" placeholder="Block 2 Lot 7, Sampaguita St., Purok 4, Tumana" value="<?= htmlspecialchars($prefillAddress, ENT_QUOTES, 'UTF-8') ?>" required>
        <small class="resident-field-error" data-error-for="address" aria-live="polite"></small>
    </div>
    <div class="resident-agreement">
        <input id="terms_agreed" name="terms_agreed" type="checkbox" value="1" required aria-label="I agree to the Resident Portal User Agreement and Privacy Notice">
        <span>I have read and agree to the </span><button type="button" data-open-resident-terms>Resident Portal User Agreement and Privacy Notice</button><span>.</span>
        <small class="resident-field-error resident-field-error--full" data-error-for="terms_agreed" aria-live="polite"></small>
    </div>
    <button class="resident-submit" type="submit">Save Profile &amp; Continue to Complaint Form <span aria-hidden="true">→</span></button>
</form>
