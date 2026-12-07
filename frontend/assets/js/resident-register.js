(() => {
    'use strict';

    const form = document.getElementById('residentRegistrationForm');
    if (!form) return;

    const fullNameEl = document.getElementById('full_name');
    const emailEl = document.getElementById('email');
    const passwordEl = document.getElementById('password');
    const confirmEl = document.getElementById('password_confirmation');
    const contactEl = document.getElementById('contact_no');
    const purokEl = document.getElementById('purok');
    const addressEl = document.getElementById('address');
    const termsEl = document.getElementById('terms_agreed');
    const sendOtpBtn = document.getElementById('btnSendEmailOtp');
    const verifyOtpBtn = document.getElementById('btnVerifyEmailOtp');
    const otpSection = document.getElementById('emailOtpSection');
    const otpInput = document.getElementById('email_otp');
    const otpStatus = document.getElementById('emailOtpStatus');
    const verifiedBadge = document.getElementById('emailVerifiedBadge');
    const verifiedFlag = document.getElementById('emailOtpVerifiedFlag');
    const csrfInput = form.querySelector('input[name="csrf_token"]');
    const isGoogleMode = form.querySelector('input[name="account_mode"]')?.value === 'google';
    let otpCooldownTimer = null;
    let otpRequestedFor = '';

    const NAME_REGEX = /^(?=.*\p{L})[\p{L}\p{M}]+(?:\.?[ '-][\p{L}\p{M}]+|\.(?=[\p{L}\p{M}]))*\.?$/u;
    const EMAIL_REGEX = /^[a-z0-9](?:[a-z0-9._%+-]{0,62}[a-z0-9])?@(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i;
    const DISPOSABLE_DOMAINS = new Set([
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
    ]);
    const PH_MOBILE_REGEX = /^09\d{9}$/;

    function setError(fieldName, message) {
        const input = form.elements[fieldName];
        const errorEl = form.querySelector(`[data-error-for="${fieldName}"]`);
        if (errorEl) {
            errorEl.textContent = message || '';
        }
        if (input && input.classList) {
            input.classList.toggle('is-invalid', Boolean(message));
            input.setAttribute('aria-invalid', message ? 'true' : 'false');
        }
        return !message;
    }

    function normalizePhMobile(raw) {
        let digits = String(raw || '').replace(/\D+/g, '');
        if (digits.startsWith('639') && digits.length >= 12) {
            digits = '0' + digits.slice(2);
        }
        return digits.slice(0, 11);
    }

    if (contactEl) {
        contactEl.addEventListener('keydown', (event) => {
            if (event.ctrlKey || event.metaKey || event.altKey) return;
            if (event.key.length === 1 && !/^\d$/.test(event.key)) {
                event.preventDefault();
            }
        });
        contactEl.addEventListener('input', () => {
            const normalized = normalizePhMobile(contactEl.value);
            if (contactEl.value !== normalized) {
                contactEl.value = normalized;
            }
            if (contactEl.classList.contains('is-invalid')) {
                validateContact();
            }
        });
        contactEl.addEventListener('paste', (event) => {
            const pasted = (event.clipboardData || window.clipboardData)?.getData('text') || '';
            if (!pasted) return;
            event.preventDefault();
            contactEl.value = normalizePhMobile(pasted);
            validateContact();
        });
        contactEl.addEventListener('blur', validateContact);
    }

    if (fullNameEl) {
        fullNameEl.addEventListener('keydown', (event) => {
            if (event.ctrlKey || event.metaKey || event.altKey) return;
            if (event.key.length === 1 && /\d/.test(event.key)) {
                event.preventDefault();
            }
        });
        fullNameEl.addEventListener('input', () => {
            const cleaned = fullNameEl.value.replace(/\d+/g, '');
            if (fullNameEl.value !== cleaned) {
                fullNameEl.value = cleaned;
            }
            if (fullNameEl.classList.contains('is-invalid')) {
                validateFullName();
            }
        });
        fullNameEl.addEventListener('blur', () => {
            fullNameEl.value = fullNameEl.value.trim().replace(/\s+/g, ' ');
            validateFullName();
        });
    }

    if (emailEl && !emailEl.readOnly) {
        emailEl.addEventListener('input', () => {
            const noSpaces = emailEl.value.replace(/\s+/g, '');
            if (emailEl.value !== noSpaces) {
                emailEl.value = noSpaces;
            }
            if (verifiedFlag && verifiedFlag.value === '1') {
                verifiedFlag.value = '0';
                if (verifiedBadge) {
                    verifiedBadge.hidden = true;
                    verifiedBadge.style.display = 'none';
                }
                if (sendOtpBtn) {
                    sendOtpBtn.textContent = 'Send OTP';
                    sendOtpBtn.disabled = false;
                }
            }
            const currentEmail = emailEl.value.trim().toLowerCase();
            if (otpRequestedFor && currentEmail !== otpRequestedFor) {
                otpRequestedFor = '';
                clearInterval(otpCooldownTimer);
                if (otpSection) otpSection.hidden = true;
                if (otpInput) otpInput.value = '';
                if (otpStatus) {
                    otpStatus.textContent = '';
                    otpStatus.style.color = '#475569';
                }
                setError('email_otp', '');
                if (sendOtpBtn) {
                    sendOtpBtn.disabled = false;
                    sendOtpBtn.textContent = 'Send OTP';
                }
            }
            if (emailEl.classList.contains('is-invalid')) {
                validateEmail();
            }
        });
        emailEl.addEventListener('blur', () => {
            emailEl.value = emailEl.value.trim().toLowerCase();
            validateEmail();
        });
    }

    function startOtpCooldown(seconds) {
        if (!sendOtpBtn) return;
        clearInterval(otpCooldownTimer);
        let remaining = Math.max(0, Number(seconds) || 0);
        if (remaining <= 0) {
            sendOtpBtn.disabled = false;
            sendOtpBtn.textContent = 'Resend OTP';
            return;
        }
        sendOtpBtn.disabled = true;
        sendOtpBtn.textContent = `Resend (${remaining}s)`;
        otpCooldownTimer = setInterval(() => {
            remaining -= 1;
            if (remaining <= 0) {
                clearInterval(otpCooldownTimer);
                if (verifiedFlag?.value !== '1') {
                    sendOtpBtn.disabled = false;
                    sendOtpBtn.textContent = 'Resend OTP';
                }
                return;
            }
            sendOtpBtn.textContent = `Resend (${remaining}s)`;
        }, 1000);
    }

    if (otpInput) {
        otpInput.addEventListener('input', () => {
            otpInput.value = otpInput.value.replace(/\D+/g, '').slice(0, 6);
            setError('email_otp', '');
        });
    }

    function resolveOtpErrorMessage(resp, data, fallback) {
        if (resp?.status === 419) {
            return 'Your session expired. Please refresh the page and try again.';
        }
        return data?.message || fallback;
    }

    if (sendOtpBtn) {
        sendOtpBtn.addEventListener('click', async () => {
            if (!validateEmail()) {
                emailEl?.focus();
                return;
            }
            sendOtpBtn.disabled = true;
            sendOtpBtn.textContent = 'Sending...';
            if (otpStatus) {
                otpStatus.textContent = 'Sending 6-digit verification code to your email...';
                otpStatus.style.color = '#475569';
            }
            try {
                const resp = await fetch('../../../backend/api/auth/send-registration-otp.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-Token': csrfInput?.value || '',
                    },
                    body: JSON.stringify({
                        email: emailEl?.value || '',
                        full_name: fullNameEl?.value || '',
                    }),
                });
                const data = await resp.json().catch(() => ({ success: false, message: 'Invalid server response.' }));
                if (!resp.ok || !data.success) {
                    const errMsg = resolveOtpErrorMessage(resp, data, 'Unable to send OTP.');
                    setError('email', errMsg);
                    if (otpStatus) {
                        otpStatus.textContent = errMsg;
                        otpStatus.style.color = '#b91c1c';
                    }
                    if (data.cooldown_seconds) {
                        startOtpCooldown(data.cooldown_seconds);
                    } else {
                        sendOtpBtn.disabled = false;
                        sendOtpBtn.textContent = 'Send OTP';
                    }
                    return;
                }
                setError('email', '');
                otpRequestedFor = (emailEl?.value || '').trim().toLowerCase();
                if (otpSection) otpSection.hidden = false;
                if (otpStatus) {
                    otpStatus.textContent = data.message || 'Verification code sent. Check your inbox.';
                    otpStatus.style.color = '#15803d';
                }
                startOtpCooldown(data.cooldown_seconds || 60);
                otpInput?.focus();
            } catch (_) {
                sendOtpBtn.disabled = false;
                sendOtpBtn.textContent = 'Send OTP';
                setError('email', 'Network error while sending OTP. Please try again.');
            }
        });
    }

    if (verifyOtpBtn) {
        verifyOtpBtn.addEventListener('click', async () => {
            if (!validateEmail()) {
                emailEl?.focus();
                return;
            }
            const code = (otpInput?.value || '').replace(/\D+/g, '');
            if (code.length !== 6) {
                setError('email_otp', 'Enter the 6-digit verification code.');
                otpInput?.focus();
                return;
            }
            verifyOtpBtn.disabled = true;
            verifyOtpBtn.textContent = 'Verifying...';
            try {
                const resp = await fetch('../../../backend/api/auth/verify-registration-otp.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-Token': csrfInput?.value || '',
                    },
                    body: JSON.stringify({
                        email: emailEl?.value || '',
                        otp: code,
                    }),
                });
                const data = await resp.json().catch(() => ({ success: false, message: 'Invalid server response.' }));
                if (!resp.ok || !data.success) {
                    const errMsg = resolveOtpErrorMessage(resp, data, 'Invalid verification code.');
                    setError('email_otp', errMsg);
                    if (otpStatus) {
                        otpStatus.textContent = errMsg;
                        otpStatus.style.color = '#b91c1c';
                    }
                    verifyOtpBtn.disabled = false;
                    verifyOtpBtn.textContent = 'Verify Code';
                    return;
                }
                setError('email_otp', '');
                setError('email', '');
                if (verifiedFlag) verifiedFlag.value = '1';
                if (otpSection) otpSection.hidden = true;
                if (verifiedBadge) {
                    verifiedBadge.hidden = false;
                    verifiedBadge.style.display = 'inline-flex';
                }
                clearInterval(otpCooldownTimer);
                if (sendOtpBtn) {
                    sendOtpBtn.textContent = 'Verified';
                    sendOtpBtn.disabled = true;
                }
            } catch (_) {
                setError('email_otp', 'Network error while verifying OTP.');
                verifyOtpBtn.disabled = false;
                verifyOtpBtn.textContent = 'Verify Code';
            }
        });
    }

    if (passwordEl) {
        passwordEl.addEventListener('input', () => {
            if (passwordEl.classList.contains('is-invalid')) {
                validatePassword();
            }
            if (confirmEl && confirmEl.value !== '' && confirmEl.classList.contains('is-invalid')) {
                validatePasswordConfirm();
            }
        });
        passwordEl.addEventListener('blur', validatePassword);
    }

    if (confirmEl) {
        confirmEl.addEventListener('input', () => {
            if (confirmEl.classList.contains('is-invalid')) {
                validatePasswordConfirm();
            }
        });
        confirmEl.addEventListener('blur', validatePasswordConfirm);
    }

    if (purokEl) {
        purokEl.addEventListener('change', validatePurok);
    }

    if (addressEl) {
        addressEl.addEventListener('input', () => {
            if (addressEl.classList.contains('is-invalid')) {
                validateAddress();
            }
        });
        addressEl.addEventListener('blur', validateAddress);
    }

    if (termsEl) {
        termsEl.addEventListener('change', validateTerms);
    }

    function validateFullName() {
        if (!fullNameEl) return true;
        const val = fullNameEl.value.replace(/\s+/g, ' ').trim();
        const parts = val ? val.split(' ') : [];
        if (parts.length < 2 || parts[0].length < 1 || parts.slice(1).join(' ').length < 1) {
            return setError('full_name', 'Enter your first and last name.');
        }
        if (!NAME_REGEX.test(val) || /\d/.test(val)) {
            return setError('full_name', 'Use letters, spaces, hyphens, apostrophes, or periods only.');
        }
        return setError('full_name', '');
    }

    function validateEmail() {
        if (!emailEl) return true;
        const val = emailEl.value.trim().toLowerCase();
        if (!val) {
            return setError('email', 'Email address is required.');
        }
        const parts = val.split('@');
        const localPart = parts[0] || '';
        const domainPart = parts[1] || '';
        if (val.length > 150 || parts.length !== 2 || /\s/.test(val) || !EMAIL_REGEX.test(val) || localPart.includes('..') || domainPart.includes('..')) {
            return setError('email', 'Enter a valid email address with a valid domain (e.g., juandelacruz@example.com).');
        }
        if (DISPOSABLE_DOMAINS.has(domainPart)) {
            return setError('email', 'Disposable email addresses are not allowed. Please use a personal email address.');
        }
        if (domainPart !== 'gmail.com') {
            return setError('email', 'Enter a valid Gmail address ending in @gmail.com.');
        }
        return setError('email', '');
    }

    function validatePassword() {
        if (!passwordEl) return true;
        const val = passwordEl.value;
        if (val.length < 12 || !/[a-z]/.test(val) || !/[A-Z]/.test(val) || !/\d/.test(val)) {
            return setError('password', 'Use at least 12 characters with uppercase, lowercase, and a number.');
        }
        return setError('password', '');
    }

    function validatePasswordConfirm() {
        if (!confirmEl || !passwordEl) return true;
        if (confirmEl.value === '' || confirmEl.value !== passwordEl.value) {
            return setError('password_confirmation', 'Password confirmation does not match.');
        }
        return setError('password_confirmation', '');
    }

    function validateContact() {
        if (!contactEl) return true;
        const val = normalizePhMobile(contactEl.value);
        contactEl.value = val;
        if (!PH_MOBILE_REGEX.test(val)) {
            return setError('contact_no', 'Enter a valid 11-digit Philippine mobile number starting with 09 (e.g., 09171234567).');
        }
        return setError('contact_no', '');
    }

    function validatePurok() {
        if (!purokEl) return true;
        if (!String(purokEl.value || '').trim()) {
            return setError('purok', 'Please select your Barangay Tumana Block / Purok.');
        }
        return setError('purok', '');
    }

    function validateAddress() {
        if (!addressEl) return true;
        const val = addressEl.value.replace(/\s+/g, ' ').trim();
        if (val.length < 3 || val.length > 255) {
            return setError('address', 'Enter your complete street address in Barangay Tumana (at least 3 characters).');
        }
        return setError('address', '');
    }

    function validateTerms() {
        if (!termsEl) return true;
        if (termsEl.disabled || termsEl.dataset.termsRead !== '1') {
            return setError('terms_agreed', 'Please open and scroll to the bottom of the Resident Portal User Agreement and Privacy Notice first.');
        }
        if (!termsEl.checked) {
            return setError('terms_agreed', 'You must agree to the Resident Portal User Agreement and Privacy Notice.');
        }
        return setError('terms_agreed', '');
    }

    const agreementBox = document.getElementById('residentAgreementBox');
    if (agreementBox && termsEl) {
        agreementBox.addEventListener('click', (event) => {
            if (!termsEl.disabled) return;
            if (event.target.closest('[data-open-resident-terms]')) return;
            const openBtn = agreementBox.querySelector('[data-open-resident-terms]');
            if (openBtn) openBtn.click();
        });
    }

    form.addEventListener('submit', (event) => {
        if (form.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }
        const checks = [
            [fullNameEl, validateFullName()],
            [emailEl, validateEmail()],
            [sendOtpBtn || emailEl, isGoogleMode || verifiedFlag?.value === '1' ? true : setError('email', 'Click "Send OTP" and verify your email address before registering.')],
            [passwordEl, validatePassword()],
            [confirmEl, validatePasswordConfirm()],
            [contactEl, validateContact()],
            [purokEl, validatePurok()],
            [addressEl, validateAddress()],
            [termsEl, validateTerms()],
        ];
        const firstInvalid = checks.find(([, ok]) => !ok)?.[0];
        if (firstInvalid) {
            event.preventDefault();
            firstInvalid.focus();
            return;
        }
        form.dataset.submitting = '1';
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving Profile...';
        }
    });
})();
