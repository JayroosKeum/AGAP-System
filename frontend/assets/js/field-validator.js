/**
 * AGAP Unified Client-Side Field Validator
 * Enforces field-level rules across all forms before submission and on blur/input.
 */
(() => {
    const isTl = () => (typeof window.getAppLanguage === 'function'
        ? window.getAppLanguage() === 'tl'
        : document.documentElement.getAttribute('data-agap-lang') === 'tl');
    const msgTxt = (tl, en) => (isTl() ? tl : en);

    const NAME_REGEX = /^(?=.{1,150}$)(?=.*\p{L})[\p{L}\p{M}]+(?:\.?[ '-][\p{L}\p{M}]+|\.(?=[\p{L}\p{M}]))*\.?$/u;
    const ADDRESS_REGEX = /^[\p{L}\p{M}0-9\s.,\-#\/'()&]+$/u;
    const USERNAME_REGEX = /^[A-Za-z0-9_.-]+$/;
    const EMAIL_REGEX = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
    const TIME_REGEX = /^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/;
    const PH_MOBILE_STRICT_REGEX = /^(?:09\d{9}|\+639\d{9})$/;

    function normalizeWhitespace(value) {
        return String(value ?? '').trim().replace(/\s+/g, ' ');
    }

    function normalizePhMobile(raw) {
        let digits = String(raw || '').replace(/\D+/g, '');
        if (digits.startsWith('639') && digits.length >= 12) {
            digits = '0' + digits.slice(2);
        }
        return digits.slice(0, 11);
    }

    function todayIsoDate() {
        const d = new Date();
        const y = d.getFullYear();
        const m = String(d.getMonth() + 1).padStart(2, '0');
        const day = String(d.getDate()).padStart(2, '0');
        return `${y}-${m}-${day}`;
    }

    function nowIsoMinute() {
        const d = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
    }

    function isValidName(value) {
        const v = normalizeWhitespace(value);
        if (!v) return true;
        return NAME_REGEX.test(v);
    }

    function isValidAddress(value, minLen = 1, maxLen = 255) {
        const v = normalizeWhitespace(value);
        if (!v) return true;
        return v.length >= minLen && v.length <= maxLen && /[\p{L}0-9]/u.test(v) && ADDRESS_REGEX.test(v);
    }

    function isValidPhone(value, allowLandline = false) {
        const v = String(value || '').trim();
        if (!v) return true;
        if (PH_MOBILE_STRICT_REGEX.test(v)) return true;
        if (!allowLandline) return false;
        if (!/^\+?[0-9 .()\-]+$/.test(v) || v.length > 20) return false;
        let digits = v.replace(/\D/g, '');
        if (v.startsWith('+')) {
            if (!digits.startsWith('63')) return false;
            digits = digits.slice(2);
        } else if (digits.startsWith('63')) {
            digits = digits.slice(2);
        } else if (digits.startsWith('0')) {
            digits = digits.slice(1);
        }
        return /^(?:2[0-9]{8}|[3-8][0-9]{8,9})$/.test(digits);
    }

    function isValidEmail(value) {
        const v = String(value || '').trim();
        if (!v) return true;
        return v.length <= 150 && EMAIL_REGEX.test(v);
    }

    function isValidPassword(value, minLen = 12) {
        const v = String(value || '');
        if (!v) return true;
        return v.length >= minLen && /[a-z]/.test(v) && /[A-Z]/.test(v) && /[0-9]/.test(v);
    }

    function isControlCharFree(value, allowLineBreaks = false) {
        const v = String(value || '');
        const re = allowLineBreaks
            ? /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/
            : /[\x00-\x1F\x7F]/;
        return !re.test(v);
    }

    function isVisibleElement(el) {
        if (!el || el.disabled) return false;
        if (el.type === 'hidden') return false;
        if (el.closest('[hidden], [aria-hidden="true"]')) return false;
        return el.offsetParent !== null || el.getClientRects().length > 0;
    }

    function shouldSkipForm(form) {
        if (!form || form.hasAttribute('data-skip-global-validate')) return true;
        if (form.classList.contains('complaints-toolbar-form') || form.classList.contains('paanyaya-search-form')) {
            return true;
        }
        return false;
    }

    function formAllowsEntityNames(form) {
        if (!form) return false;
        const jur = form.querySelector('[name="party_is_juridical"], [name="party_is_government"]');
        if (jur && jur.checked) return true;
        const cap = form.querySelector('[name="party_capacity_type"]');
        if (cap && ['juridical', 'government'].includes(String(cap.value || '').toLowerCase())) return true;
        return false;
    }

    function getValidationError(el) {
        if (!el || el.disabled || el.readOnly) return '';
        if (el.type === 'hidden' || el.type === 'checkbox' || el.type === 'radio'
            || el.type === 'button' || el.type === 'submit' || el.type === 'reset' || el.type === 'search') {
            return '';
        }

        if (el.type === 'file') {
            if (el.hasAttribute('required') && (!el.files || el.files.length === 0)) {
                return msgTxt('Pakilakip ang kinakailangang file.', 'Please attach the required file.');
            }
            if (el.files && el.files.length > 0) {
                const maxMb = Number(el.dataset.maxMb || 25);
                const maxBytes = maxMb * 1024 * 1024;
                const acceptRaw = (el.getAttribute('accept') || '').trim();
                const acceptTokens = acceptRaw ? acceptRaw.split(',').map((t) => t.trim().toLowerCase()).filter(Boolean) : [];
                for (const file of el.files) {
                    if (file.size > maxBytes) {
                        return msgTxt(
                            `Ang "${file.name}" ay lumampas sa limitasyong ${maxMb} MB.`,
                            `"${file.name}" exceeds the ${maxMb} MB file size limit.`
                        );
                    }
                    if (acceptTokens.length > 0) {
                        const lowerName = file.name.toLowerCase();
                        const mime = (file.type || '').toLowerCase();
                        const ok = acceptTokens.some((tok) => {
                            if (tok.startsWith('.')) return lowerName.endsWith(tok);
                            if (tok.endsWith('/*')) return mime.startsWith(tok.slice(0, -1));
                            return mime === tok;
                        });
                        if (!ok) {
                            return msgTxt(
                                `Hindi sinusuportahang uri ng file ang "${file.name}". Pinapayagan: ${acceptRaw}`,
                                `Unsupported file type for "${file.name}". Allowed: ${acceptRaw}`
                            );
                        }
                    }
                }
            }
            return '';
        }

        const raw = String(el.value ?? '');
        const trimmed = raw.trim();
        const name = String(el.name || '');
        const id = String(el.id || '');
        const form = el.form || el.closest('form');
        const validateHint = String(el.dataset.validate || '').toLowerCase();

        // Check masked API key placeholder in settings
        if (trimmed.includes('••••') && /api_key/i.test(name)) {
            return '';
        }

        if (el.hasAttribute('required') && trimmed === '') {
            return msgTxt('Kinakailangan ang field na ito at hindi maaaring iwanang blangko.', 'This field is required and cannot be blank.');
        }

        if (!isControlCharFree(raw, el.tagName === 'TEXTAREA')) {
            return msgTxt('Hindi pinapayagan ang mga hindi sinusuportahang control character.', 'Unsupported control characters are not allowed.');
        }

        if (trimmed === '') {
            return '';
        }

        const minLen = el.getAttribute('minlength');
        if (minLen && trimmed.length < Number(minLen)) {
            return msgTxt(`Dapat hindi bababa sa ${minLen} karakter.`, `Must be at least ${minLen} characters.`);
        }
        const maxLen = el.getAttribute('maxlength');
        if (maxLen && raw.length > Number(maxLen)) {
            return msgTxt(`Dapat hindi hihigit sa ${maxLen} karakter.`, `Must be ${maxLen} characters or fewer.`);
        }

        if (el.type === 'number' || validateHint === 'amount') {
            if (el.validity && el.validity.badInput) {
                return msgTxt('Maglagay ng wastong numero.', 'Enter a valid numeric value.');
            }
            const num = Number(trimmed);
            if (!Number.isFinite(num)) {
                return msgTxt('Maglagay ng wastong numero.', 'Enter a valid numeric value.');
            }
            if (validateHint === 'amount' && num < 0) {
                return msgTxt('Ang halaga ay hindi maaaring negatibo.', 'Amount cannot be negative.');
            }
            if (el.min !== '' && num < Number(el.min)) {
                return msgTxt(`Ang halaga ay dapat hindi bababa sa ${el.min}.`, `Value must be at least ${el.min}.`);
            }
            if (el.max !== '' && num > Number(el.max)) {
                return msgTxt(`Ang halaga ay hindi dapat lumampas sa ${el.max}.`, `Value must not exceed ${el.max}.`);
            }
            if (name === 'mediation_max_duration_min' && form) {
                const defEl = form.querySelector('[name="mediation_default_duration_min"]');
                if (defEl && defEl.value && num < Number(defEl.value)) {
                    return msgTxt('Ang max duration ay dapat mas malaki o katumbas ng default.', 'Max mediation duration must be at least the default duration.');
                }
            }
            if (name === 'conciliation_max_duration_min' && form) {
                const defEl = form.querySelector('[name="conciliation_default_duration_min"]');
                if (defEl && defEl.value && num < Number(defEl.value)) {
                    return msgTxt('Ang max duration ay dapat mas malaki o katumbas ng default.', 'Max conciliation duration must be at least the default duration.');
                }
            }
        }

        if (el.type === 'email' || validateHint === 'email' || /(?:^|_)email$/i.test(name)) {
            if (!isValidEmail(trimmed)) {
                return msgTxt('Maglagay ng wastong email address (hal. pangalan@example.com).', 'Enter a valid email address (e.g. name@example.com).');
            }
        }

        const allowLandline = el.dataset.allowLandline === '1' || /^barangay_contact$/i.test(name);
        if (validateHint === 'phone' || el.type === 'tel'
            || (/(?:contact|phone|mobile|recipient)(?:_no)?$/i.test(name) && !/unknown/i.test(name))) {
            if (!isValidPhone(trimmed, allowLandline)) {
                return allowLandline
                    ? msgTxt('Maglagay ng wastong Philippine mobile (09XXXXXXXXX) o landline number.', 'Enter a valid Philippine mobile (09XXXXXXXXX) or landline number.')
                    : msgTxt('Maglagay ng wastong 11-digit Philippine mobile number na nagsisimula sa 09 (hal. 09171234567).', 'Enter a valid 11-digit Philippine mobile number starting with 09 (e.g., 09171234567).');
            }
        }

        const isPersonNameField = (validateHint === 'name'
            || (/^(?:complainant_|respondent_|invitee_|guardian_)?(?:first_name|middle_name|last_name|full_name|guardian_name|name)$/i.test(name) && !formAllowsEntityNames(form))
            || /^(?:fiveRespondentName|schedComplainantFirstName|schedComplainantMiddleName|schedComplainantLastName|schedInviteeFirstName|schedInviteeMiddleName|schedInviteeLastName|staffCompFirstName|staffCompMiddleName|staffCompLastName|modalFirstName|modalMiddleName|modalLastName|modalGuardianName|firstName|lastName)$/i.test(id)
            || /^(?:captain_name|mayor_name|barangay_secretary_name|lupon_secretary_name|legal_officer_name|received_by|signatory_name)$/i.test(name));
        if (isPersonNameField && !isValidName(trimmed)) {
            return msgTxt('Maglagay ng wastong pangalan gamit lamang ang mga letra, espasyo, gitling, kudlit, o tuldok (walang numero o simbolo).', 'Enter a valid name using letters, spaces, hyphens, apostrophes, or periods only (no numbers or symbols).');
        }

        const isAddressField = (validateHint === 'address'
            || /^(?:address|house_street|complainant_address|respondent_address|invitee_address|guardian_address|incident_street|incident_location|venue|barangay_hall_address|mediation_venue|default_hearing_venue)$/i.test(name)
            || /^(?:fiveRespondentAddress|fiveIncidentPlace|staffCompAddress|schedComplainantAddress|schedInviteeAddress|schedIncidentPlace|schedVenue)$/i.test(id));
        if (isAddressField && !isValidAddress(trimmed, Number(minLen || 1), Number(maxLen || 255))) {
            return msgTxt('Maglagay ng wastong address gamit ang mga letra, numero, espasyo, at karaniwang bantas (., -, #, /, \').', 'Enter a valid address using letters, numbers, spaces, and standard punctuation (., -, #, /, \').');
        }

        const isLoginForm = Boolean(form && /auth\/login\.php/i.test(form.getAttribute('action') || ''));
        if (validateHint === 'login-identity' || (name === 'username' && isLoginForm)) {
            if (trimmed.length < 3 || trimmed.length > 150 || (!USERNAME_REGEX.test(trimmed) && !isValidEmail(trimmed))) {
                return msgTxt('Maglagay ng wastong username o email address.', 'Enter a valid username or email address.');
            }
        } else if (validateHint === 'username' || name === 'username') {
            const minU = Number(minLen || 3);
            const maxU = Number(maxLen || 100);
            if (trimmed.length < minU || trimmed.length > maxU || !USERNAME_REGEX.test(trimmed)) {
                return msgTxt(
                    `Ang username ay dapat ${minU}–${maxU} karakter (mga letra, numero, tuldok, underscore, o gitling).`,
                    `Username must be ${minU}–${maxU} characters (letters, numbers, dots, underscores, or hyphens).`
                );
            }
        }

        const isLoginPassword = isLoginForm;
        const isCurrentPassword = /current/i.test(name) || /current/i.test(id);
        const isPasswordEl = el.type === 'password' || el.dataset.agapPasswordField === '1';
        const isNewPassword = validateHint === 'password'
            || (!isLoginPassword && !isCurrentPassword && isPasswordEl && /^(?:password|new_password)$/i.test(name));
        if (isNewPassword) {
            if (!isValidPassword(raw, 12)) {
                return msgTxt('Ang password ay dapat hindi bababa sa 12 karakter at may malaking titik, maliit na titik, at numero.', 'Password must be at least 12 characters with uppercase, lowercase, and a number.');
            }
        }

        if (validateHint === 'password-confirm' || name === 'password_confirmation' || name === 'confirm_password') {
            const scope = form || document;
            const targetId = el.dataset.match;
            const pwInput = targetId
                ? document.getElementById(targetId)
                : scope.querySelector('input[name="password"], input[name="new_password"]');
            if (pwInput && raw !== String(pwInput.value || '')) {
                return msgTxt('Hindi tugma ang kumpirmasyon ng password.', 'Password confirmation does not match.');
            }
        }

        if (el.type === 'date') {
            if (!/^\d{4}-\d{2}-\d{2}$/.test(trimmed)) {
                return msgTxt('Maglagay ng wastong petsa (YYYY-MM-DD).', 'Enter a valid date (YYYY-MM-DD).');
            }
            const parsedCheck = new Date(`${trimmed}T12:00:00`);
            if (Number.isNaN(parsedCheck.getTime()) || trimmed < '1900-01-01') {
                return msgTxt('Maglagay ng makatotohanang petsa.', 'Enter a valid realistic date.');
            }
            if (el.min && trimmed < el.min) {
                return msgTxt(`Hindi maaaring mas maaga sa ${el.min} ang petsa.`, `Date cannot be earlier than ${el.min}.`);
            }
            const maxDate = el.max || (/birth|incident|execution|repudiation|award|dialogue/i.test(name || id) ? todayIsoDate() : '');
            if (maxDate && trimmed > maxDate) {
                return /birth/i.test(name || id)
                    ? msgTxt('Ang petsa ng kapanganakan ay hindi maaaring nasa hinaharap.', 'Birth date cannot be in the future.')
                    : msgTxt(`Hindi maaaring lumampas sa ${maxDate} ang petsa.`, `Date cannot be later than ${maxDate}.`);
            }
        }

        if (el.type === 'datetime-local') {
            if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?$/.test(trimmed)) {
                return msgTxt('Maglagay ng wastong petsa at oras.', 'Enter a valid date and time.');
            }
            const chosenDt = new Date(trimmed);
            if (Number.isNaN(chosenDt.getTime()) || trimmed < '1900-01-01T00:00') {
                return msgTxt('Maglagay ng wastong petsa at oras.', 'Enter a valid date and time.');
            }
            if (el.min && trimmed < el.min) {
                return msgTxt('Hindi maaaring mas maaga sa itinakdang limitasyon ang petsa at oras.', 'Date and time cannot be earlier than the allowed minimum.');
            }
            if (/incident|dialogue/i.test(name || id)) {
                if (chosenDt > new Date()) {
                    return msgTxt('Ang petsa at oras ay hindi maaaring nasa hinaharap.', 'Date and time cannot be in the future.');
                }
            } else if (el.max && trimmed > el.max) {
                return msgTxt('Ang petsa at oras ay lampas sa pinapayagang limitasyon.', 'Date and time exceed the allowed maximum.');
            }
        }

        if (el.type === 'time') {
            if (!TIME_REGEX.test(trimmed)) {
                return msgTxt('Maglagay ng wastong oras (HH:MM).', 'Enter a valid time (HH:MM).');
            }
            if (name === 'working_hours_end' && form) {
                const startEl = form.querySelector('[name="working_hours_start"]');
                if (startEl && startEl.value && trimmed <= startEl.value) {
                    return msgTxt('Ang oras ng pagsasara ay dapat pagkatapos ng oras ng pagbubukas.', 'Closing time must be after opening time.');
                }
            }
            if (name === 'mediation_hours_end' && form) {
                const startEl = form.querySelector('[name="mediation_hours_start"]');
                if (startEl && startEl.value && trimmed <= startEl.value) {
                    return msgTxt('Ang oras ng pagtatapos ng mediation ay dapat pagkatapos ng oras ng pagsisimula.', 'Mediation end time must be after start time.');
                }
            }
        }

        if (/latitude/i.test(name || id) && el.type !== 'hidden') {
            const lat = Number(trimmed);
            if (!Number.isFinite(lat) || lat < -90 || lat > 90) {
                return msgTxt('Ang latitude ay dapat wastong numero sa pagitan ng -90 at 90.', 'Latitude must be a valid number between -90 and 90.');
            }
        }
        if (/longitude/i.test(name || id) && el.type !== 'hidden') {
            const lng = Number(trimmed);
            if (!Number.isFinite(lng) || lng < -180 || lng > 180) {
                return msgTxt('Ang longitude ay dapat wastong numero sa pagitan ng -180 at 180.', 'Longitude must be a valid number between -180 and 180.');
            }
        }

        const pattern = el.getAttribute('pattern');
        if (pattern) {
            try {
                const re = new RegExp(`^(?:${pattern})$`);
                if (!re.test(trimmed)) {
                    return el.getAttribute('title') || msgTxt('Hindi tugma ang format sa kinakailangang pattern.', 'Input format does not match the required pattern.');
                }
            } catch (_) {
                // Ignore malformed custom pattern
            }
        }

        return '';
    }

    function renderFieldError(el, message) {
        if (typeof el.setCustomValidity === 'function') {
            el.setCustomValidity(message || '');
        }
        const host = el.closest('.form-group, .party-field-col, .staff-comp-field, .five-field-item, .att-field-group, .resident-field') || el.parentElement;
        if (!host) return;
        let msgEl = host.querySelector(':scope > .agap-field-error');
        if (message) {
            el.classList.add('agap-field-invalid');
            el.setAttribute('aria-invalid', 'true');
            if (!msgEl) {
                msgEl = document.createElement('div');
                msgEl.className = 'agap-field-error';
                msgEl.setAttribute('role', 'alert');
                host.appendChild(msgEl);
            }
            msgEl.textContent = message;
        } else {
            el.classList.remove('agap-field-invalid');
            el.removeAttribute('aria-invalid');
            if (msgEl) msgEl.remove();
        }
    }

    function validateElement(el, showMessage = true) {
        const msg = getValidationError(el);
        if (showMessage || !msg) {
            renderFieldError(el, msg);
        } else if (typeof el.setCustomValidity === 'function') {
            el.setCustomValidity(msg);
        }
        return msg === '';
    }

    function validateForm(form) {
        if (shouldSkipForm(form)) return true;
        const fields = Array.from(form.querySelectorAll('input, select, textarea'));
        let firstInvalid = null;

        for (const el of fields) {
            if (!isVisibleElement(el)) {
                if (typeof el.setCustomValidity === 'function') el.setCustomValidity('');
                continue;
            }
            const ok = validateElement(el, true);
            if (!ok && !firstInvalid) {
                firstInvalid = el;
            }
        }

        if (firstInvalid) {
            firstInvalid.focus({ preventScroll: false });
            firstInvalid.scrollIntoView({ behavior: 'smooth', block: 'center' });
            return false;
        }
        return true;
    }

    document.addEventListener('input', (e) => {
        const el = e.target;
        if (!(el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement)) return;
        const form = el.form || el.closest('form');
        if (form && shouldSkipForm(form)) return;
        if (el.classList.contains('agap-field-invalid') || el.getAttribute('name') === 'password_confirmation' || el.getAttribute('name') === 'confirm_password') {
            validateElement(el, true);
        } else if (typeof el.setCustomValidity === 'function') {
            el.setCustomValidity('');
        }
    }, true);

    document.addEventListener('blur', (e) => {
        const el = e.target;
        if (!(el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement)) return;
        const form = el.form || el.closest('form');
        if (form && shouldSkipForm(form)) return;
        if (!isVisibleElement(el)) return;
        if (String(el.value || '').trim() !== '' || el.classList.contains('agap-field-invalid')) {
            validateElement(el, true);
        }
    }, true);

    document.addEventListener('change', (e) => {
        const el = e.target;
        if (!(el instanceof HTMLInputElement || el instanceof HTMLSelectElement || el instanceof HTMLTextAreaElement)) return;
        const form = el.form || el.closest('form');
        if (form && shouldSkipForm(form)) return;
            if (isVisibleElement(el)) {
            if (String(el.value || '').trim() !== '' || el.hasAttribute('required')) {
                validateElement(el, true);
            }
        }
    }, true);

    document.addEventListener('submit', (e) => {
        const form = e.target;
        if (!(form instanceof HTMLFormElement) || shouldSkipForm(form)) return;
        if (!validateForm(form)) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    function collectPartyModalErrors({
        firstName = '',
        middleName = '',
        lastName = '',
        birthDate = '',
        age = '',
        contactNo = '',
        contactUnknown = false,
        email = '',
        isMinor = false,
        guardianName = '',
        guardianContact = '',
        allowEntity = false
    }) {
        const errors = [];
        const fieldIds = [];
        const birth = String(birthDate || '').trim();
        const ageRaw = String(age || '').trim();
        const contact = String(contactNo || '').trim();
        const mail = String(email || '').trim();
        const gName = String(guardianName || '').trim();
        const gContact = String(guardianContact || '').trim();

        if (!allowEntity) {
            if (firstName && !isValidName(firstName)) {
                errors.push(msgTxt('Hindi wastong Unang Pangalan: gumamit lamang ng mga letra, espasyo, gitling, kudlit, o tuldok.', 'Invalid First Name: use letters, spaces, hyphens, apostrophes, or periods only.'));
                fieldIds.push('modalFirstName');
            }
            if (middleName && !isValidName(middleName)) {
                errors.push(msgTxt('Hindi wastong Gitnang Pangalan: gumamit lamang ng mga letra, espasyo, gitling, kudlit, o tuldok.', 'Invalid Middle Name: use letters, spaces, hyphens, apostrophes, or periods only.'));
                fieldIds.push('modalMiddleName');
            }
            if (lastName && !isValidName(lastName)) {
                errors.push(msgTxt('Hindi wastong Apelyido: gumamit lamang ng mga letra, espasyo, gitling, kudlit, o tuldok.', 'Invalid Last Name: use letters, spaces, hyphens, apostrophes, or periods only.'));
                fieldIds.push('modalLastName');
            }
        }
        if (birth && (!/^\d{4}-\d{2}-\d{2}$/.test(birth) || birth > todayIsoDate())) {
            errors.push(msgTxt('Ang petsa ng kapanganakan ay dapat wastong petsa at hindi maaaring nasa hinaharap.', 'Birthdate must be a valid date and cannot be in the future.'));
            fieldIds.push('modalBirthdate');
        }
        if (ageRaw !== '') {
            const ageNum = Number(ageRaw);
            if (!Number.isInteger(ageNum) || ageNum < 0 || ageNum > 130) {
                errors.push(msgTxt('Ang edad ay dapat buong numero mula 0 hanggang 130.', 'Age must be a whole number from 0 to 130.'));
                fieldIds.push('modalAge');
            }
        }
        if (!contactUnknown && contact && !isValidPhone(contact)) {
            errors.push(msgTxt('Maglagay ng wastong Philippine mobile (09XXXXXXXXX / +639XXXXXXXXX) o landline number.', 'Enter a valid Philippine mobile (09XXXXXXXXX / +639XXXXXXXXX) or landline number.'));
            fieldIds.push('modalContactNo');
        }
        if (mail && !isValidEmail(mail)) {
            errors.push(msgTxt('Maglagay ng wastong email address (hanggang 150 karakter).', 'Enter a valid email address (up to 150 characters).'));
            fieldIds.push('modalEmail');
        }
        if (isMinor) {
            if (gName && !isValidName(gName)) {
                errors.push(msgTxt('Ang pangalan ng Legal Guardian ay dapat maglaman lamang ng mga letra, espasyo, gitling, kudlit, o tuldok.', 'Legal Guardian name may contain letters, spaces, hyphens, apostrophes, or periods only.'));
                fieldIds.push('modalGuardianName');
            }
            if (gContact && !isValidPhone(gContact)) {
                errors.push(msgTxt('Maglagay ng wastong numero ng telepono sa Pilipinas para sa Legal Guardian.', 'Enter a valid Philippine contact number for the Legal Guardian.'));
                fieldIds.push('modalGuardianContact');
            }
        }
        return { errors, fieldIds };
    }

    function isMobileOnlyField(el) {
        if (!(el instanceof HTMLInputElement)) return false;
        const allowLandline = el.dataset.allowLandline === '1' || /^barangay_contact$/i.test(String(el.name || ''));
        if (allowLandline) return false;
        return el.type === 'tel' || el.dataset.validate === 'phone'
            || (/(?:contact|phone|mobile)(?:_no)?$/i.test(String(el.name || el.id || '')) && !/unknown/i.test(String(el.name || el.id || '')));
    }

    function isStrictNameInput(el) {
        if (!(el instanceof HTMLInputElement)) return false;
        const form = el.form || el.closest('form');
        if (form && formAllowsEntityNames(form)) return false;
        const name = String(el.name || '');
        const id = String(el.id || '');
        return String(el.dataset.validate || '').toLowerCase() === 'name'
            || /^(?:complainant_|respondent_|invitee_|guardian_)?(?:first_name|middle_name|last_name|full_name|guardian_name)$/i.test(name)
            || /^(?:fiveRespondentName|schedComplainantFirstName|schedComplainantMiddleName|schedComplainantLastName|schedInviteeFirstName|schedInviteeMiddleName|schedInviteeLastName|staffCompFirstName|staffCompMiddleName|staffCompLastName|modalFirstName|modalMiddleName|modalLastName|modalGuardianName|firstName|lastName)$/i.test(id)
            || /^(?:captain_name|mayor_name|barangay_secretary_name|lupon_secretary_name|legal_officer_name)$/i.test(name);
    }

    function applyNumericMobileAttrs(el) {
        if (isMobileOnlyField(el)) {
            el.setAttribute('inputmode', 'numeric');
        }
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('input').forEach(applyNumericMobileAttrs);
    });

    document.addEventListener('focusin', (event) => {
        if (event.target instanceof HTMLInputElement) {
            applyNumericMobileAttrs(event.target);
        }
    }, true);

    document.addEventListener('keydown', (event) => {
        const el = event.target;
        if (!(el instanceof HTMLInputElement) || el.readOnly || el.disabled) return;
        if (event.ctrlKey || event.metaKey || event.altKey) return;
        if (isMobileOnlyField(el)) {
            applyNumericMobileAttrs(el);
            if (event.key.length === 1 && !/^\d$/.test(event.key)) {
                event.preventDefault();
            }
            return;
        }
        const allowLandline = el.dataset.allowLandline === '1' || /^barangay_contact$/i.test(String(el.name || ''));
        if (allowLandline && event.key.length === 1 && /[a-zA-Z]/.test(event.key)) {
            event.preventDefault();
            return;
        }
        if (isStrictNameInput(el) && event.key.length === 1 && /[0-9]/.test(event.key)) {
            event.preventDefault();
        }
    }, true);

    document.addEventListener('paste', (event) => {
        const el = event.target;
        if (!isMobileOnlyField(el) || el.readOnly || el.disabled) return;
        const pasted = (event.clipboardData || window.clipboardData)?.getData('text') || '';
        if (!pasted) return;
        event.preventDefault();
        el.value = normalizePhMobile(pasted);
        el.dispatchEvent(new Event('input', { bubbles: true }));
    }, true);

    document.addEventListener('input', (event) => {
        const el = event.target;
        if (!(el instanceof HTMLInputElement) || el.readOnly || el.disabled) return;
        if (isMobileOnlyField(el)) {
            applyNumericMobileAttrs(el);
            const cleaned = normalizePhMobile(el.value);
            if (el.value !== cleaned) {
                el.value = cleaned;
            }
            return;
        }
        const allowLandline = el.dataset.allowLandline === '1' || /^barangay_contact$/i.test(String(el.name || ''));
        if (allowLandline) {
            const cleaned = el.value.replace(/[a-zA-Z]+/g, '');
            if (el.value !== cleaned) el.value = cleaned;
            return;
        }
        if (isStrictNameInput(el)) {
            const cleaned = el.value.replace(/[0-9]+/g, '');
            if (el.value !== cleaned) el.value = cleaned;
        }
    }, true);

    document.addEventListener('blur', (event) => {
        const el = event.target;
        if (!(el instanceof HTMLInputElement) || el.readOnly || el.disabled) return;
        if (isStrictNameInput(el) || String(el.dataset.validate || '').toLowerCase() === 'address') {
            const collapsed = normalizeWhitespace(el.value);
            if (el.value !== collapsed) {
                el.value = collapsed;
            }
        }
    }, true);

    window.AgapFieldValidator = {
        isValidName,
        isValidAddress,
        isValidPhone,
        isValidEmail,
        isValidPassword,
        isValidTime: (v) => !v || TIME_REGEX.test(String(v).trim()),
        isControlCharFree,
        normalizeWhitespace,
        normalizePhMobile,
        nowIsoMinute,
        validateElement,
        validateForm,
        renderFieldError,
        collectPartyModalErrors,
    };
})();
