(() => {
    'use strict';

    const form = document.getElementById('residentRegistrationForm');
    if (!form) return;

    const fullNameEl = document.getElementById('full_name');
    const emailEl = document.getElementById('email');
    const passwordEl = document.getElementById('password');
    const confirmEl = document.getElementById('password_confirmation');
    const contactEl = document.getElementById('contact_no');
    const addressEl = document.getElementById('address');
    const termsEl = document.getElementById('terms_agreed');

    const NAME_REGEX = /^(?=.*\p{L})[\p{L}\p{M}]+(?:\.?[ '-][\p{L}\p{M}]+|\.(?=[\p{L}\p{M}]))*\.?$/u;
    const ADDRESS_REGEX = /^[\p{L}\p{M}0-9\s.,\-#\/'()&]+$/u;
    const GMAIL_REGEX = /^[a-z0-9](?:[a-z0-9._%+-]*[a-z0-9])?@gmail\.com$/i;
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
            if (emailEl.classList.contains('is-invalid')) {
                validateEmail();
            }
        });
        emailEl.addEventListener('blur', () => {
            emailEl.value = emailEl.value.trim().toLowerCase();
            validateEmail();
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
            return setError('email', 'Gmail address is required.');
        }
        const localPart = val.split('@')[0] || '';
        if (val.length > 150 || !GMAIL_REGEX.test(val) || localPart.includes('..')) {
            return setError('email', 'Enter a valid @gmail.com address (e.g., juandelacruz@gmail.com).');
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

    function validateAddress() {
        if (!addressEl) return true;
        const val = addressEl.value.trim().replace(/\s+/g, ' ');
        addressEl.value = val;
        if (val.length < 5 || val.length > 255) {
            return setError('address', 'Enter your complete Barangay Tumana address (at least 5 characters).');
        }
        if (!/[\p{L}0-9]/u.test(val) || !ADDRESS_REGEX.test(val)) {
            return setError('address', 'Address may only use letters, numbers, spaces, and standard punctuation (., -, #, /, \').');
        }
        return setError('address', '');
    }

    function validateTerms() {
        if (!termsEl) return true;
        if (!termsEl.checked) {
            return setError('terms_agreed', 'You must agree to the Resident Portal User Agreement and Privacy Notice.');
        }
        return setError('terms_agreed', '');
    }

    form.addEventListener('submit', (event) => {
        if (form.dataset.submitting === '1') {
            event.preventDefault();
            return;
        }
        const checks = [
            [fullNameEl, validateFullName()],
            [emailEl, validateEmail()],
            [passwordEl, validatePassword()],
            [confirmEl, validatePasswordConfirm()],
            [contactEl, validateContact()],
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
