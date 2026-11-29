<?php if ($withGoogle && $confirmedEmail === null): ?>
    <div class="resident-registration-google"><?php require __DIR__ . '/google-sign-in.php'; ?></div>
<?php else: ?>
    <?php $googleProfile = $withGoogle && $confirmedEmail !== null; ?>
    <form action="../../../backend/api/auth/register-resident.php" method="post" class="resident-profile-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(CsrfService::token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="account_mode" value="<?= $googleProfile ? 'google' : 'standard' ?>">
        <div class="resident-profile-fields">
            <div class="resident-name-grid">
                <div class="resident-field">
                    <label for="full_name">Full name <?= $googleProfile ? '(from Google)' : '<span>*</span>' ?></label>
                    <input id="full_name" name="full_name" type="text" autocomplete="name" maxlength="201" placeholder="e.g., Maria Clara Santos" value="<?= htmlspecialchars(trim((string) (($identity['first_name'] ?? '') . ' ' . ($identity['last_name'] ?? ''))), ENT_QUOTES, 'UTF-8') ?>" required>
                </div>
                <div class="resident-field">
                    <label for="email"><?= $googleProfile ? 'Google-confirmed Gmail' : 'Email address (Optional)' ?></label>
                    <input id="email" name="email" type="email" autocomplete="email" maxlength="150" placeholder="e.g., name@example.com" value="<?= htmlspecialchars((string) ($googleProfile ? $confirmedEmail : ''), ENT_QUOTES, 'UTF-8') ?>" <?= $googleProfile ? 'readonly' : '' ?>>
                </div>
            </div>
            <?php if (!$googleProfile): ?>
                <div class="resident-name-grid">
                    <div class="resident-field"><label for="password">Password <span>*</span></label><div class="resident-password-wrap"><input id="password" name="password" type="password" autocomplete="new-password" minlength="12" placeholder="At least 12 characters" required><button class="resident-password-toggle" type="button" aria-controls="password" aria-label="Show password">Show</button></div></div>
                    <div class="resident-field"><label for="password_confirmation">Confirm password <span>*</span></label><div class="resident-password-wrap"><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" placeholder="Re-enter password" required><button class="resident-password-toggle" type="button" aria-controls="password_confirmation" aria-label="Show password confirmation">Show</button></div></div>
                </div>
            <?php endif; ?>
        </div>
        <div class="resident-field"><label for="contact_no">Mobile / contact number <span>*</span></label><input id="contact_no" name="contact_no" type="tel" inputmode="tel" pattern="[0-9+() .-]{10,20}" title="Enter a valid mobile or contact number." autocomplete="tel" maxlength="20" placeholder="e.g., 0918-555-0192" required></div>
        <div class="resident-field"><label for="address">Complete Address (Purok &amp; Street) <span>*</span></label><input id="address" name="address" type="text" autocomplete="street-address" maxlength="255" placeholder="Block 2 Lot 7, Sampaguita St., Purok 4, Tumana" required></div>
        <div class="resident-agreement"><input id="terms_agreed" name="terms_agreed" type="checkbox" value="1" required aria-label="I agree to the Resident Portal User Agreement and Privacy Notice"><span>I have read and agree to the </span><button type="button" data-open-resident-terms>Resident Portal User Agreement and Privacy Notice</button><span>.</span></div>
        <button class="resident-submit" type="submit">Save Profile &amp; Continue to Blotter Form <span aria-hidden="true">→</span></button>
    </form>
<?php endif; ?>
