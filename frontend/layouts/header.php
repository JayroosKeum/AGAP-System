<?php
require_once __DIR__ . '/../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::applyHttpHeaders();
require_once __DIR__ . '/../../backend/services/CsrfService.php';

if (session_status() === PHP_SESSION_NONE) {
    SecurityBootstrap::startSession();
}

$headerCsrfToken = CsrfService::token();
$headerFlashMessages = [];
if (!empty($_SESSION['complaint_flash']) && is_array($_SESSION['complaint_flash']) && !empty($_SESSION['complaint_flash']['message'])) {
    $headerFlashMessages[] = [
        'message' => (string) $_SESSION['complaint_flash']['message'],
        'type' => (string) ($_SESSION['complaint_flash']['type'] ?? 'success'),
        'title' => isset($_SESSION['complaint_flash']['title']) ? (string) $_SESSION['complaint_flash']['title'] : null,
    ];
    if (isset($_SESSION['complaint_flash']['old'])) {
        $_SESSION['complaint_flash'] = ['old' => $_SESSION['complaint_flash']['old']];
    } else {
        unset($_SESSION['complaint_flash']);
    }
}
if (!empty($_SESSION['resident_flash']) && is_array($_SESSION['resident_flash']) && !empty($_SESSION['resident_flash']['message'])) {
    $headerFlashMessages[] = [
        'message' => (string) $_SESSION['resident_flash']['message'],
        'type' => (string) ($_SESSION['resident_flash']['type'] ?? 'success'),
        'title' => isset($_SESSION['resident_flash']['title']) ? (string) $_SESSION['resident_flash']['title'] : null,
    ];
    unset($_SESSION['resident_flash']);
}
if (!empty($_SESSION['flash']) && is_array($_SESSION['flash']) && !empty($_SESSION['flash']['message'])) {
    $headerFlashMessages[] = [
        'message' => (string) $_SESSION['flash']['message'],
        'type' => (string) ($_SESSION['flash']['type'] ?? 'success'),
        'title' => isset($_SESSION['flash']['title']) ? (string) $_SESSION['flash']['title'] : null,
    ];
    unset($_SESSION['flash']);
}
$headerIsResident = (($_SESSION['role_name'] ?? '') === 'Resident' || (int) ($_SESSION['role_id'] ?? 0) === 5);
?>
<!DOCTYPE html>
<?php if ($headerIsResident): ?>
<html lang="tl" data-agap-lang="tl" data-default-lang="tl" data-resident-portal="1">
<?php else: ?>
<html lang="en">
<?php endif; ?>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="agap-authenticated" content="<?= isset($_SESSION['user_id']) ? '1' : '0' ?>">
    <meta name="agap-role-id" content="<?= (int) ($_SESSION['role_id'] ?? 0) ?>">
    <meta name="theme-color" content="#102b2d">
    <link rel="icon" type="image/jpeg" href="../../assets/images/tumana_logo.jpg">
    <?php if ($headerIsResident): ?>
    <title data-en="AGAP | Automated Grievance Assistance Platform">AGAP | Plataporma ng Tulong sa Sumbong ng Barangay</title>
    <?php else: ?>
    <title>AGAP | Automated Grievance Assistance Platform</title>
    <?php endif; ?>
    <link rel="stylesheet" href="../../assets/css/app.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/app.css'); ?>">
    <link rel="stylesheet" href="../../assets/css/notifications.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/notifications.css'); ?>">
    <link rel="stylesheet" href="../../assets/css/forms.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/forms.css'); ?>">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">
    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script src="../../assets/js/notifications.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/notifications.js'); ?>"></script>
    <script src="../../assets/js/i18n.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/i18n.js'); ?>"></script>
    <script src="../../assets/js/draft-manager.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/draft-manager.js'); ?>"></script>
    <script src="../../assets/js/draft-autosave.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/draft-autosave.js'); ?>"></script>
    <script src="../../assets/js/field-validator.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/field-validator.js'); ?>"></script>
    <script src="../../assets/js/forms.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/forms.js'); ?>"></script>
    <script src="../../assets/js/category-picker.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/category-picker.js'); ?>"></script>
    <script src="../../assets/js/narrative-checklist.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/narrative-checklist.js'); ?>"></script>
    <script>
        (function() {
            try {
                var saved = localStorage.getItem('agap_sidebar_collapsed');
                var isMedium = window.innerWidth > 900 && window.innerWidth <= 1024;
                if (saved === 'true' || (saved === null && isMedium)) {
                    document.documentElement.classList.add('sidebar-collapsed');
                } else if (saved === 'false') {
                    document.documentElement.classList.add('sidebar-expanded');
                }
                var fontPxMap = { '0': '14px', '1': '16px', '2': '18px', '3': '20px' };
                var fStep = localStorage.getItem('agap_font_scale_step');
                if (fStep === null && localStorage.getItem('agap_lupon_font_size') === 'large') fStep = '2';
                if (fStep !== null && fontPxMap[fStep]) {
                    document.documentElement.style.fontSize = fontPxMap[fStep];
                    document.documentElement.setAttribute('data-agap-font-step', fStep);
                }
            } catch (e) {}
        })();
    </script>
    <meta name="agap-csrf-token" content="<?php echo htmlspecialchars($headerCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
</head>
<body>
<script>
(() => {
    const token = document.querySelector('meta[name="agap-csrf-token"]')?.content || '';
    window.agapCsrfToken = token;
    const unsafe = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
    const nativeFetch = window.fetch.bind(window);
    const inFlightMutations = new Map();
    const actionLocks = new Set();
    const latestChannels = new Map();
    let recentTrigger = { el: null, ts: 0 };

    const newIdempotencyKey = () => {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
        return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
    };

    const isNonLockableControl = (el) => {
        if (!el || !(el instanceof HTMLElement)) return true;
        if (el.hasAttribute('data-agap-no-lock')) return true;
        const type = String(el.getAttribute('type') || '').toLowerCase();
        if (type === 'reset') return true;
        if (el.closest('[role="search"], [role="tablist"], .agap-inline-controls, .modal-header')) return true;
        const label = (el.textContent || el.getAttribute('value') || el.getAttribute('aria-label') || '').trim().toLowerCase();
        if (/^(cancel|close|reset|clear|back|dismiss|search|filter)$/.test(label) || el.classList.contains('close-btn')) {
            return true;
        }
        return false;
    };

    const recordTrigger = (event) => {
        if (event.type === 'keydown' && event.key !== 'Enter' && event.key !== ' ') return;
        const el = event.target?.closest?.('button, input[type="submit"], input[type="button"], [role="button"]');
        if (el && !el.disabled && !isNonLockableControl(el)) {
            recentTrigger = { el, ts: Date.now() };
        }
    };
    document.addEventListener('pointerdown', recordTrigger, true);
    document.addEventListener('click', recordTrigger, true);
    document.addEventListener('keydown', recordTrigger, true);

    const buildBodyFingerprint = (body) => {
        if (body == null) return '';
        if (typeof body === 'string') return body;
        if (body instanceof URLSearchParams) return body.toString();
        if (typeof FormData !== 'undefined' && body instanceof FormData) {
            const parts = [];
            for (const [k, v] of body.entries()) {
                if (k === 'csrf_token' || k === '_agap_idempotency_key') continue;
                if (typeof File !== 'undefined' && v instanceof File) {
                    parts.push(`${k}=FILE(${v.name}:${v.size}:${v.lastModified})`);
                } else {
                    parts.push(`${k}=${String(v)}`);
                }
            }
            parts.sort();
            return parts.join('&');
        }
        return String(body);
    };

    window.agapLatestRequest = (channel) => {
        const key = String(channel || 'default');
        const prev = latestChannels.get(key);
        if (prev?.controller) {
            try { prev.controller.abort(); } catch (_) {}
        }
        const seq = (prev?.seq || 0) + 1;
        const controller = new AbortController();
        latestChannels.set(key, { seq, controller });
        return {
            signal: controller.signal,
            isLatest: () => latestChannels.get(key)?.seq === seq
        };
    };

    window.agapLockAction = async (keyOrTrigger, fn, loadingText = null) => {
        const triggerEl = keyOrTrigger instanceof HTMLElement ? keyOrTrigger : null;
        const lockKey = triggerEl
            ? (triggerEl.id || triggerEl.dataset.agapLockKey || `${triggerEl.tagName}:${triggerEl.textContent?.trim()}`)
            : String(keyOrTrigger || 'default-action');
        if (actionLocks.has(lockKey) || triggerEl?.disabled) {
            return undefined;
        }
        actionLocks.add(lockKey);
        const origText = triggerEl && loadingText !== null ? triggerEl.textContent : null;
        if (triggerEl) {
            triggerEl.disabled = true;
            triggerEl.setAttribute('aria-busy', 'true');
            if (loadingText !== null) triggerEl.textContent = loadingText;
        }
        try {
            return await fn();
        } finally {
            actionLocks.delete(lockKey);
            if (triggerEl && triggerEl.isConnected) {
                triggerEl.disabled = false;
                triggerEl.removeAttribute('aria-busy');
                if (origText !== null) triggerEl.textContent = origText;
            }
        }
    };

    window.fetch = (input, init = {}) => {
        const method = String(init.method || (input instanceof Request ? input.method : 'GET')).toUpperCase();
        const url = new URL(input instanceof Request ? input.url : input, window.location.href);
        if (!unsafe.has(method) || url.origin !== window.location.origin || init.agapAllowConcurrent === true) {
            return nativeFetch(input, init);
        }

        const headers = new Headers(init.headers || (input instanceof Request ? input.headers : undefined));
        const activeToken = window.agapCsrfToken || document.querySelector('meta[name="agap-csrf-token"]')?.content || token;
        if (activeToken && !headers.has('X-CSRF-Token')) {
            headers.set('X-CSRF-Token', activeToken);
        }

        const mutationKey = `${method}:${url.pathname}${url.search}:${buildBodyFingerprint(init.body)}`;
        if (inFlightMutations.has(mutationKey)) {
            return Promise.resolve(new Response(JSON.stringify({
                success: false,
                duplicate_blocked: true,
                message: 'Please wait — your previous request is still being processed.'
            }), {
                status: 409,
                statusText: 'Conflict',
                headers: { 'Content-Type': 'application/json' }
            }));
        }

        if (!headers.has('X-Agap-Idempotency-Key')) {
            headers.set('X-Agap-Idempotency-Key', newIdempotencyKey());
        }

        const activeEl = document.activeElement;
        const candidateBtn = (init.agapTriggerEl instanceof HTMLElement ? init.agapTriggerEl : null)
            || (!isNonLockableControl(activeEl) && activeEl?.matches?.('button, input[type="submit"]') ? activeEl : null)
            || (recentTrigger.el && (Date.now() - recentTrigger.ts) < 750 && recentTrigger.el.isConnected ? recentTrigger.el : null);

        let lockedBtn = null;
        if (candidateBtn && !candidateBtn.disabled && !isNonLockableControl(candidateBtn)) {
            lockedBtn = candidateBtn;
            lockedBtn.disabled = true;
            lockedBtn.setAttribute('aria-busy', 'true');
            lockedBtn.dataset.agapAutolocked = '1';
        }

        const nextInit = { ...init, headers, credentials: init.credentials || 'same-origin' };
        let keepLockedForNavigation = false;

        const reqPromise = nativeFetch(input, nextInit)
            .then((response) => {
                try {
                    const ct = String(response.headers.get('content-type') || '');
                    if (ct.includes('application/json')) {
                        response.clone().json().then((data) => {
                            if (data && data.success && data.redirect_url) {
                                keepLockedForNavigation = true;
                            }
                        }).catch(() => {});
                    }
                } catch (_) {}
                return response;
            })
            .finally(() => {
                inFlightMutations.delete(mutationKey);
                if (lockedBtn && lockedBtn.dataset.agapAutolocked === '1') {
                    const release = () => {
                        delete lockedBtn.dataset.agapAutolocked;
                        lockedBtn.disabled = false;
                        lockedBtn.removeAttribute('aria-busy');
                    };
                    if (keepLockedForNavigation) {
                        window.setTimeout(release, 1500);
                    } else {
                        release();
                    }
                }
            });

        inFlightMutations.set(mutationKey, reqPromise);
        return reqPromise;
    };

    // Capture phase: always inject fresh CSRF token on same-origin POST forms
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || String(form.method || 'GET').toUpperCase() !== 'POST') return;
        const action = new URL(form.action || window.location.href, window.location.href);
        if (action.origin !== window.location.origin) return;
        const existing = form.querySelector('input[name="csrf_token"]');
        if (existing) {
            existing.value = token;
        } else {
            const field = document.createElement('input');
            field.type = 'hidden';
            field.name = 'csrf_token';
            field.value = token;
            form.appendChild(field);
        }
        if (!form.querySelector('input[name="_agap_idempotency_key"]')) {
            const idemField = document.createElement('input');
            idemField.type = 'hidden';
            idemField.name = '_agap_idempotency_key';
            idemField.value = newIdempotencyKey();
            form.appendChild(idemField);
        }
    }, true);

    // Bubble phase: lock native (non-prevented) POST submissions against double-click / Enter spam
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (event.defaultPrevented) return;
        if (String(form.method || 'GET').toUpperCase() !== 'POST') return;
        if (String(form.target || '') === '_blank') return;

        if (form.dataset.agapNativeSubmitting === '1') {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        form.dataset.agapNativeSubmitting = '1';
        const submitBtns = Array.from(form.querySelectorAll('button[type="submit"], input[type="submit"], button:not([type])'));
        const locked = [];
        submitBtns.forEach((btn) => {
            if (!btn.disabled) {
                btn.disabled = true;
                btn.setAttribute('aria-busy', 'true');
                locked.push(btn);
            }
        });

        const restore = () => {
            delete form.dataset.agapNativeSubmitting;
            locked.forEach((btn) => {
                btn.disabled = false;
                btn.removeAttribute('aria-busy');
            });
            const idem = form.querySelector('input[name="_agap_idempotency_key"]');
            if (idem) idem.value = newIdempotencyKey();
        };

        window.addEventListener('pageshow', (psEvent) => {
            if (psEvent.persisted) restore();
        }, { once: true });
        window.setTimeout(restore, 20000);
    }, false);
})();
</script>
<?php if (!empty($headerFlashMessages)): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const flashes = <?php echo json_encode($headerFlashMessages); ?>;
    flashes.forEach(function(f) {
        if (window.agapNotify && f && f.message) {
            window.agapNotify(f.message, f.type || 'success', f.title || null);
        }
    });
});
</script>
<?php endif; ?>
