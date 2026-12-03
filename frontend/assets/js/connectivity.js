/* Shared connectivity and transport boundary. No requests are automatically replayed. */
(() => {
    'use strict';
    if (window.agapConnectivity) return;
    const scriptUrl = document.currentScript.src;
    const healthUrl = new URL('../../../backend/api/health.php', scriptUrl);
    const rawFetch = window.fetch.bind(window);
    const active = new Set();
    const unsafe = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
    const retryKeys = new Map();
    const nativeForms = new WeakSet();
    const nativeRestores = new Set();
    const controlStates = new WeakMap();
    const controlRequests = new WeakMap();
    const pendingRecovery = new WeakMap();
    const cancelled = new WeakSet();
    let recentAction = null;
    let state = navigator.onLine === false ? 'offline' : 'checking';
    let banner, bannerText, retryButton, restoredTimer, probePromise, pollTimer;
    let lastNotice = 0;
    let pendingLoadFailure = false;
    let consecutiveProbeFailures = 0;

    const tl = () => (window.getAppLanguage?.() || document.documentElement.dataset.agapLang) === 'tl';
    const tr = (en, tagalog) => tl() ? tagalog : en;
    const messages = {
        offline: () => tr('No internet connection detected. Some actions are paused until your connection is restored.', 'Walang koneksyon sa internet. Pansamantalang nakahinto ang ilang aksyon hanggang bumalik ang koneksyon.'),
        unreachable: () => tr('Cannot reach the AGAP server. Your entries are kept on this page. We are checking the connection.', 'Hindi makontak ang AGAP server. Nananatili sa pahinang ito ang iyong mga inilagay. Sinusuri ang koneksyon.'),
        restored: () => tr('Connection restored. You can retry your action.', 'Bumalik na ang koneksyon. Maaari mong subukang muli ang iyong aksyon.'),
        timeout: () => tr('The request timed out. Your entries are still on this page.', 'Naubos ang oras ng kahilingan. Nananatili sa pahinang ito ang iyong mga inilagay.'),
        failed: () => tr('The connection was interrupted. Your entries are still on this page.', 'Naputol ang koneksyon. Nananatili sa pahinang ito ang iyong mga inilagay.'),
        uncertain: () => tr('The server may have received this action. Check its latest status before retrying. It will not be sent again automatically.', 'Maaaring natanggap na ng server ang aksyon. Tingnan muna ang pinakabagong estado bago subukang muli. Hindi ito awtomatikong ipapadala muli.')
    };
    const newKey = () => window.crypto?.randomUUID?.() || `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
    const errorFor = (kind, sent = false) => {
        const error = new Error(`${messages[kind === 'timeout' ? 'timeout' : kind === 'offline' ? 'offline' : kind === 'unreachable' ? 'unreachable' : 'failed']()}${sent ? ` ${messages.uncertain()}` : ''}`);
        error.name = kind === 'timeout' ? 'TimeoutError' : 'NetworkError';
        error.agapNetworkError = true;
        error.agapOutcomeUncertain = sent;
        return error;
    };
    function resizeBanner() {
        document.documentElement.style.setProperty('--agap-connection-height', `${banner && !banner.hidden ? banner.getBoundingClientRect().height : 0}px`);
    }
    function renderBanner(restored = false) {
        if (!banner) return;
        const visible = restored || state === 'offline' || state === 'unreachable';
        banner.hidden = !visible;
        banner.dataset.state = restored ? 'restored' : state;
        bannerText.textContent = visible ? messages[restored ? 'restored' : state]() : '';
        retryButton.hidden = restored;
        retryButton.textContent = tr('Check connection', 'Suriin ang koneksyon');
        document.documentElement.classList.toggle('agap-connection-visible', visible);
        resizeBanner();
    }
    function setState(next) {
        if (navigator.onLine === false) next = 'offline';
        const previous = state;
        state = next;
        if (previous === next) return;
        clearTimeout(restoredTimer);
        const restored = next === 'online' && ['offline', 'unreachable'].includes(previous);
        renderBanner(restored);
        if (restored) restoredTimer = setTimeout(() => renderBanner(), 4000);
        if (previous !== state) window.dispatchEvent(new CustomEvent('agap:connectivity-changed', { detail: { state, previous } }));
    }
    function mountBanner() {
        if (banner) return;
        banner = document.createElement('div');
        banner.id = 'agapConnectionBanner';
        banner.hidden = true;
        banner.setAttribute('role', 'status');
        banner.setAttribute('aria-live', 'polite');
        banner.setAttribute('aria-atomic', 'true');
        bannerText = document.createElement('span');
        retryButton = document.createElement('button');
        retryButton.type = 'button';
        retryButton.dataset.agapNoLock = '1';
        retryButton.addEventListener('click', () => checkNow(true));
        banner.append(bannerText, retryButton);
        document.body.prepend(banner);
        new ResizeObserver(resizeBanner).observe(banner);
        renderBanner();
        checkNow();
    }
    function report(error, form = null) {
        if (form) {
            let feedback = form.querySelector('.agap-network-feedback');
            if (!feedback) {
                feedback = document.createElement('p');
                feedback.className = 'agap-network-feedback';
                feedback.setAttribute('role', 'alert');
                form.append(feedback);
            }
            feedback.textContent = error.message;
        }
        if (Date.now() - lastNotice > 4000) {
            lastNotice = Date.now();
            window.agapNotify?.(error.message, 'warning');
        }
        window.dispatchEvent(new CustomEvent('agap:request-failed', { detail: { error, form } }));
    }
    async function checkNow(immediate = false) {
        if (navigator.onLine === false) { consecutiveProbeFailures = 0; setState('offline'); return false; }
        if (probePromise) return probePromise;
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 10000);
        probePromise = (async () => {
            try {
                const url = new URL(healthUrl);
                url.searchParams.set('_t', Date.now());
                const response = await rawFetch(url, { cache: 'no-store', credentials: 'omit', redirect: 'error', signal: controller.signal });
                const data = await response.json();
                if (!response.ok || data?.service !== 'agap' || data?.status !== 'ok') throw new Error('Unreachable');
                consecutiveProbeFailures = 0;
                setState('online');
                return true;
            } catch (_) {
                consecutiveProbeFailures += 1;
                if (immediate || state !== 'online' || consecutiveProbeFailures >= 2) {
                    setState('unreachable');
                }
                return false;
            }
            finally { clearTimeout(timer); probePromise = null; }
        })();
        return probePromise;
    }

    const controlsIn = (form) => Array.from(form?.querySelectorAll('button, input[type="submit"], input[type="button"]') || []);
    function snapshot(el) {
        return { el, disabled: el.disabled, html: el.innerHTML, value: el.value, busy: el.getAttribute('aria-busy'), className: el.className };
    }
    function rememberAction(event) {
        if (event.type === 'keydown' && !['Enter', ' '].includes(event.key)) return;
        const el = event.submitter || event.target?.closest?.('button, input[type="submit"], input[type="button"], [role="button"]');
        const form = event.target instanceof HTMLFormElement ? event.target : el?.form || el?.closest('form');
        if (!el && !form) return;
        if (el?.closest('#agapConnectionBanner')) return;
        const controls = new Set([...controlsIn(form), ...(el ? [el] : [])]);
        const time = Date.now();
        controls.forEach((control) => {
            const saved = controlStates.get(control);
            // Keep the state captured before inline onclick/onsubmit handlers run.
            if (!saved || time - saved.time > 1500) controlStates.set(control, { ...snapshot(control), time });
        });
        recentAction = { el, form, controls: [...controls], time };
    }
    ['pointerdown', 'click', 'keydown', 'submit'].forEach((name) => document.addEventListener(name, rememberAction, true));
    function requestUI(init) {
        const explicit = init.agapTriggerEl;
        const context = explicit instanceof HTMLElement
            ? { el: explicit, form: explicit.form || explicit.closest('form'), controls: [explicit] }
            : recentAction && Date.now() - recentAction.time < 1500 ? recentAction : null;
        if (!context) return { fail(error) { window.dispatchEvent(new CustomEvent('agap:request-failed', { detail: { error, form: null } })); }, done() {} };
        const states = context.controls.map(el => controlStates.get(el) || snapshot(el));
        states.forEach(({ el }) => controlRequests.set(el, (controlRequests.get(el) || 0) + 1));
        let failed = false;
        return {
            fail(error) { failed = true; report(error, context.form); },
            done() {
                states.forEach((saved) => {
                    const { el } = saved;
                    const remaining = Math.max(0, (controlRequests.get(el) || 1) - 1);
                    controlRequests.set(el, remaining);
                    if (failed) pendingRecovery.set(el, saved);
                    if (!pendingRecovery.has(el)) return;
                    // Let page-specific catch/finally handlers finish first.
                    setTimeout(() => {
                        if (!el.isConnected || controlRequests.get(el)) return;
                        const original = pendingRecovery.get(el);
                        if (!original) return;
                        pendingRecovery.delete(el);
                        el.disabled = original.disabled;
                        if (el instanceof HTMLInputElement) el.value = original.value;
                        else if (el.innerHTML !== original.html) el.innerHTML = original.html;
                        el.className = original.className;
                        if (original.busy === null) el.removeAttribute('aria-busy');
                        else el.setAttribute('aria-busy', original.busy);
                        delete el.dataset.agapAutolocked;
                    }, 0);
                });
                if (failed && context.form) {
                    delete context.form.dataset.submitting;
                    delete context.form.dataset.agapNativeSubmitting;
                }
                if (failed && window.agapSigningOut) {
                    window.agapSigningOut = false;
                    window.agapDataSync?.resume?.();
                }
            }
        };
    }
    function timeoutFor(url, init) {
        const requested = Number(init.agapTimeoutMs);
        if (Number.isFinite(requested) && requested > 0) return Math.min(requested, 180000);
        if (/\/ai\/|upload|scanned-document|proof-service/.test(url.pathname)) return 120000;
        if (/\/documents\/|\/stages\/|\/pangkat\/|\/transmittals\/|\/complaints\//.test(url.pathname)) return 60000;
        return 30000;
    }
    async function guardedFetch(input, init = {}) {
        init = init || {};
        const request = input instanceof Request ? input : null;
        const url = new URL(request ? request.url : input, location.href);
        const sameOrigin = url.origin === location.origin;
        const mutation = unsafe.has(String(init.method || request?.method || 'GET').toUpperCase());
        const ui = requestUI(init);
        const sourceSignal = init.signal === undefined ? request?.signal : init.signal;
        const controller = new AbortController();
        let sent = false, timedOut = false, dropped = false, timer;
        const cancel = () => controller.abort(sourceSignal.reason);
        const flight = { cancel() { dropped = true; controller.abort(errorFor('offline', mutation && sent)); } };
        try {
            if (sourceSignal?.aborted) throw sourceSignal.reason || new DOMException('Aborted', 'AbortError');
            if (navigator.onLine === false || (sameOrigin && mutation && ['offline', 'unreachable'].includes(state))) {
                const reqMethod = String(init.method || request?.method || 'GET').toUpperCase();
                if (sameOrigin && mutation && window.agapOfflineSync?.canQueueRequest?.(url, { ...init, method: reqMethod })) {
                    return await window.agapOfflineSync.enqueueFetch(url, {
                        ...init,
                        method: reqMethod,
                        body: init.body !== undefined ? init.body : (request ? await request.clone().text() : undefined)
                    });
                }
                throw errorFor(navigator.onLine === false ? 'offline' : 'unreachable');
            }
            sourceSignal?.addEventListener('abort', cancel, { once: true });
            active.add(flight);
            const aborted = new Promise((_, reject) => controller.signal.addEventListener('abort', () => {
                reject(timedOut ? errorFor('timeout', mutation && sent) : dropped ? errorFor('offline', mutation && sent) : controller.signal.reason);
            }, { once: true }));
            timer = setTimeout(() => { timedOut = true; controller.abort(); }, timeoutFor(url, init));
            sent = true;
            const operation = (async () => {
                const response = await rawFetch(input, { ...init, signal: controller.signal });
                // Include stalled/truncated JSON responses in the deadline while avoiding buffering large PDFs/HTML.
                const cType = (response.headers.get('Content-Type') || '').toLowerCase();
                if (response.body && response.type !== 'opaque' && cType.includes('application/json')) {
                    await response.clone().arrayBuffer();
                }
                return response;
            })();
            const response = await Promise.race([operation, aborted]);
            if (sameOrigin && [502, 503, 504].includes(response.status)) {
                setState('unreachable');
                ui.fail(errorFor('failed', mutation && sent));
            }
            return response;
        } catch (caught) {
            // Caller cancellations (search superseded, modal closed) are not outages.
            if (sourceSignal?.aborted && !timedOut && !dropped) { cancelled.add(caught instanceof Object ? caught : {}); throw caught; }
            const error = caught?.agapNetworkError ? caught : errorFor(timedOut ? 'timeout' : 'failed', mutation && sent);
            if (navigator.onLine === false) setState('offline');
            else if (sameOrigin && mutation && !timedOut) setState('unreachable');
            else if (sameOrigin) checkNow();
            if (timedOut || !sameOrigin) checkNow();
            ui.fail(error);
            throw error;
        } finally {
            clearTimeout(timer);
            sourceSignal?.removeEventListener('abort', cancel);
            active.delete(flight);
            ui.done();
            recoverLoaders();
        }
    }

    // Fingerprints stay in memory only; no form data, credentials or files are persisted.
    function fingerprint(body) {
        if (body instanceof FormData || body instanceof URLSearchParams) {
            return JSON.stringify([...body.entries()].filter(([key]) => !['csrf_token', '_agap_idempotency_key'].includes(key)).map(([key, value]) =>
                [key, value instanceof File ? [value.name, value.size, value.lastModified, value.type] : value]));
        }
        return typeof body === 'string' ? body : null;
    }
    function retryKey(scope, body) {
        const payload = fingerprint(body);
        if (payload === null) return newKey();
        // A bounded map with a lifetime shorter than the backend replay cache.
        for (const [id, value] of retryKeys) if (Date.now() - value.time > 240000) retryKeys.delete(id);
        const id = `${scope}:${payload}`;
        if (!retryKeys.has(id)) {
            if (retryKeys.size >= 40) retryKeys.delete(retryKeys.keys().next().value);
            retryKeys.set(id, { key: newKey(), time: Date.now() });
        }
        return retryKeys.get(id).key;
    }
    function clearRetryKey(scope, body) { retryKeys.delete(`${scope}:${fingerprint(body)}`); }

    // XHR users retain their normal error / timeout / loadend lifecycle.
    const xhrOpen = XMLHttpRequest.prototype.open;
    const xhrSend = XMLHttpRequest.prototype.send;
    const xhrInfo = new WeakMap();
    XMLHttpRequest.prototype.open = function (method, url, async = true, ...rest) {
        xhrInfo.set(this, { method: String(method).toUpperCase(), url: new URL(url, location.href), async });
        return xhrOpen.call(this, method, url, async, ...rest);
    };
    XMLHttpRequest.prototype.send = function (body) {
        const info = xhrInfo.get(this);
        if (!info || info.async === false) return xhrSend.call(this, body);
        const ui = requestUI({});
        if (!this.timeout) this.timeout = timeoutFor(info.url, {});
        let failed = false, sent = false;
        const flight = { cancel: () => { fail('offline'); this.abort(); } };
        const fail = (kind) => {
            if (failed) return;
            failed = true;
            const error = errorFor(kind, unsafe.has(info.method) && sent);
            if (navigator.onLine === false) setState('offline');
            else if (info.url.origin === location.origin && kind !== 'timeout') setState('unreachable');
            else checkNow();
            ui.fail(error);
        };
        const onError = () => fail('failed');
        const onTimeout = () => fail('timeout');
        const cleanup = () => {
            active.delete(flight);
            this.removeEventListener('error', onError);
            this.removeEventListener('timeout', onTimeout);
            this.removeEventListener('loadend', cleanup);
            ui.done();
            recoverLoaders();
        };
        this.addEventListener('error', onError);
        this.addEventListener('timeout', onTimeout);
        this.addEventListener('loadend', cleanup);
        active.add(flight);
        if (navigator.onLine === false || (info.url.origin === location.origin && unsafe.has(info.method) && ['offline', 'unreachable'].includes(state))) {
            queueMicrotask(() => {
                fail(navigator.onLine === false ? 'offline' : 'unreachable');
                this.abort();
                this.dispatchEvent(new ProgressEvent('error'));
                this.dispatchEvent(new ProgressEvent('loadend'));
            });
            return;
        }
        try { sent = true; return xhrSend.call(this, body); }
        catch (error) { fail('failed'); cleanup(); throw error; }
    };

    async function submitNative(form, submitter = null) {
        if (nativeForms.has(form)) return;
        nativeForms.add(form);
        const controls = controlsIn(form).map(el => controlStates.get(el) || snapshot(el));
        const trigger = recentAction && Date.now() - recentAction.time < 1500 ? recentAction.el : submitter;
        if (trigger && !controls.some(saved => saved.el === trigger)) controls.push(controlStates.get(trigger) || snapshot(trigger));
        let navigating = false;
        const wasSigningOut = window.agapSigningOut;
        const restore = () => {
            delete form.dataset.submitting;
            delete form.dataset.agapNativeSubmitting;
            controls.forEach(({ el, disabled, html, value, busy }) => {
                el.disabled = disabled;
                if (el instanceof HTMLInputElement) el.value = value;
                else el.innerHTML = html;
                if (busy === null) el.removeAttribute('aria-busy'); else el.setAttribute('aria-busy', busy);
            });
            window.agapSigningOut = false;
            if (wasSigningOut) window.agapDataSync?.resume?.();
        };
        try {
            const actionAttr = submitter?.getAttribute('formaction') || form.getAttribute('action') || location.href;
            const action = new URL(actionAttr, location.href);
            const body = new FormData(form);
            if (submitter?.name) body.append(submitter.name, submitter.value);
            const token = window.agapCsrfToken || document.querySelector('meta[name="agap-csrf-token"]')?.content;
            if (token) body.set('csrf_token', token);
            const scope = `POST:${action.href}`;
            const key = retryKey(scope, body);
            body.set('_agap_idempotency_key', key);
            const encoding = submitter?.getAttribute('formenctype') || form.enctype;
            const payload = encoding === 'multipart/form-data' ? body : new URLSearchParams([...body].map(([name, value]) => [name, value instanceof File ? value.name : value]));
            controls.forEach(({ el }) => {
                if (el.disabled || (el !== trigger && !el.matches('button[type="submit"], input[type="submit"], button:not([type])'))) return;
                el.disabled = true;
                el.setAttribute('aria-busy', 'true');
            });
            const response = await window.fetch(action.href, {
                method: 'POST', body: payload, credentials: 'same-origin',
                headers: { Accept: 'text/html', 'X-Agap-Navigation': '1', 'X-Agap-Idempotency-Key': key },
                agapTriggerEl: trigger
            });
            const redirect = response.headers.get('X-Agap-Redirect');
            if (redirect || response.redirected) {
                const destination = new URL(redirect || response.url, response.url || action.href);
                if (destination.origin !== location.origin) throw new Error('Unexpected redirect destination.');
                navigating = true;
                if (destination.pathname === location.pathname && destination.search === location.search) {
                    if (destination.hash) location.hash = destination.hash;
                    location.reload();
                } else {
                    location.assign(destination.href);
                }
                return;
            }
            const contentType = response.headers.get('Content-Type') || '';
            let message;
            if (contentType.includes('application/json')) {
                const result = await response.json();
                message = result.message;
                if (response.ok && result.success && result.redirect_url) {
                    const destination = new URL(result.redirect_url, action.href);
                    if (destination.origin !== location.origin) throw new Error('Unexpected redirect destination.');
                    navigating = true;
                    if (destination.pathname === location.pathname && destination.search === location.search) {
                        if (destination.hash) location.hash = destination.hash;
                        location.reload();
                    } else {
                        location.assign(destination.href);
                    }
                    return;
                }
            } else {
                const html = new DOMParser().parseFromString(await response.text(), 'text/html');
                message = html.querySelector('[role="alert"], .resident-message.error, .auth-message.error, .resident-detail-feedback')?.textContent?.trim();
            }
            if (response.status < 500) clearRetryKey(scope, body);
            report(new Error(message || tr('The server did not confirm this action. Your entries have been kept. Check the latest status before trying again.', 'Hindi nakumpirma ng server ang aksyon. Nananatili ang iyong mga inilagay. Tingnan muna ang pinakabagong estado bago subukang muli.')), form);
        } catch (error) {
            report(error, form);
        } finally {
            nativeForms.delete(form);
            if (navigating) nativeRestores.add(restore);
            else restore();
        }
    }
    function shouldGuard(form, submitter) {
        const actionAttr = submitter?.getAttribute('formaction') || form.getAttribute('action') || location.href;
        return String(submitter?.getAttribute('formmethod') || form.getAttribute('method') || 'GET').toUpperCase() === 'POST'
            && (!form.target || form.target === '_self') && (!submitter?.formTarget || submitter.formTarget === '_self')
            && new URL(actionAttr, location.href).origin === location.origin;
    }
    // Block or queue locally before inline handlers can clear forms or start loading while offline.
    document.addEventListener('submit', (event) => {
        if (navigator.onLine !== false && !['offline', 'unreachable'].includes(state)) return;
        if (window.agapOfflineSync?.shouldInterceptSubmit?.(event.target, event.submitter)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            window.agapOfflineSync.handleOfflineFormSubmit(event.target, event.submitter);
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        report(errorFor(navigator.onLine === false ? 'offline' : 'unreachable'), event.target);
    }, true);
    // Window bubble runs after form/document AJAX handlers; leave prevented events to them.
    window.addEventListener('submit', (event) => {
        if (event.defaultPrevented || !(event.target instanceof HTMLFormElement) || !shouldGuard(event.target, event.submitter)) return;
        event.preventDefault();
        submitNative(event.target, event.submitter);
    });
    const originalSubmit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        if (shouldGuard(this, null)) { submitNative(this); return; }
        if (navigator.onLine === false) { report(errorFor('offline'), this); return; }
        return originalSubmit.call(this);
    };
    window.fetch = guardedFetch;
    window.agapConnectivity = {
        get state() { return state; }, checkNow, retryKey, clearRetryKey,
        isNetworkError: error => Boolean(error?.agapNetworkError),
        isCancellation: error => error instanceof Object && cancelled.has(error)
    };
    window.addEventListener('offline', () => {
        setState('offline');
        [...active].forEach(flight => flight.cancel());
    });
    window.addEventListener('online', () => checkNow());
    window.addEventListener('focus', () => checkNow());
    window.addEventListener('agapLanguageChanged', () => renderBanner());
    document.addEventListener('visibilitychange', () => { if (!document.hidden) checkNow(); });
    window.addEventListener('pageshow', () => {
        nativeRestores.forEach(restore => restore());
        nativeRestores.clear();
        checkNow();
        startPolling();
    });
    window.addEventListener('pagehide', () => { clearInterval(pollTimer); });
    function recoverLoaders() {
        if (!pendingLoadFailure || active.size) return;
        // Existing view catch/finally handlers get first chance to render their own
        // errors. Replace only placeholders left behind once requests have settled.
        setTimeout(() => {
            if (active.size) return;
            pendingLoadFailure = false;
            document.querySelectorAll('.agap-skeleton:not(.agap-skeleton-line), .agap-skeleton-row').forEach((placeholder) => {
                const notice = document.createElement(placeholder.tagName === 'TR' ? 'tr' : 'div');
                const content = placeholder.tagName === 'TR' ? document.createElement('td') : notice;
                if (content !== notice) { content.colSpan = placeholder.children.length || 1; notice.append(content); }
                content.className = 'agap-network-feedback';
                content.setAttribute('role', 'status');
                content.textContent = tr('Unable to load this content. Check your connection and reopen this view to try again.', 'Hindi ma-load ang nilalaman. Suriin ang koneksyon at buksan muli ang view na ito.');
                placeholder.replaceWith(notice);
            });
        }, 0);
    }
    window.addEventListener('agap:request-failed', (event) => {
        pendingLoadFailure = true;
        if (state === 'online' && banner && event.detail.error?.name === 'TimeoutError') {
            clearTimeout(restoredTimer);
            banner.hidden = false;
            banner.dataset.state = 'request-error';
            bannerText.textContent = event.detail.error.message;
            retryButton.hidden = false;
            document.documentElement.classList.add('agap-connection-visible');
            resizeBanner();
            restoredTimer = setTimeout(() => renderBanner(), 8000);
        }
        recoverLoaders();
    });
    function startPolling() {
        clearInterval(pollTimer);
        pollTimer = setInterval(() => {
            if (document.hidden) return;
            if (state === 'online' && Math.random() < 0.5) return;
            checkNow();
        }, 15000);
    }
    startPolling();
    if (document.body) mountBanner();
    else {
        // A stalled third-party script must not delay showing the warning.
        const bodyObserver = new MutationObserver(() => {
            if (!document.body) return;
            bodyObserver.disconnect();
            mountBanner();
        });
        bodyObserver.observe(document.documentElement, { childList: true });
    }
})();
