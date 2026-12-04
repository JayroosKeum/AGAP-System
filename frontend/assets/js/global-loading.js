(() => {
    'use strict';

    if (window.AGAPLoading) return;

    const DEFAULT_DELAY_MS = 125;
    const SAFETY_TIMEOUT_MS = 20000;
    const requests = new Map();
    let nextRequestId = 0;

    const root = document.documentElement;
    const render = () => {
        const visible = Array.from(requests.values()).some((request) => request.visible);
        root.classList.toggle('is-loading', visible);
        root.setAttribute('aria-busy', visible ? 'true' : 'false');
        window.dispatchEvent(new CustomEvent('agap:loading-change', {
            detail: { activeRequests: requests.size, visible }
        }));
    };

    const stop = (token) => {
        const id = typeof token === 'object' && token !== null ? token.id : token;
        const request = requests.get(id);
        if (!request) return;
        window.clearTimeout(request.delayTimer);
        window.clearTimeout(request.safetyTimer);
        requests.delete(id);
        render();
    };

    const start = (options = {}) => {
        const id = ++nextRequestId;
        const delay = options.immediate === true ? 0 : Math.max(0, Number(options.delay ?? DEFAULT_DELAY_MS));
        const timeout = Math.max(1000, Number(options.timeout ?? SAFETY_TIMEOUT_MS));
        const request = {
            id,
            label: String(options.label || 'async'),
            visible: delay === 0,
            delayTimer: null,
            safetyTimer: null
        };
        requests.set(id, request);
        if (delay > 0) {
            request.delayTimer = window.setTimeout(() => {
                if (!requests.has(id)) return;
                request.visible = true;
                render();
            }, delay);
        }
        request.safetyTimer = window.setTimeout(() => stop(id), timeout);
        render();
        return Object.freeze({ id, stop: () => stop(id) });
    };

    const clear = () => {
        Array.from(requests.keys()).forEach(stop);
        root.classList.remove('is-loading');
        root.setAttribute('aria-busy', 'false');
    };

    const track = (work, options = {}) => {
        const token = start(options);
        let promise;
        try {
            promise = typeof work === 'function' ? work() : work;
        } catch (error) {
            stop(token);
            throw error;
        }
        return Promise.resolve(promise).finally(() => stop(token));
    };

    window.AGAPLoading = Object.freeze({
        start,
        stop,
        clear,
        track,
        get activeRequests() { return requests.size; },
        get isLoading() { return root.classList.contains('is-loading'); }
    });
    window.agapWithLoading = track;

    const silentUrlPattern = /(?:health\.php|heartbeat|session[-_]?check|idle[-_]?check|notifications\/unread\.php|offline-sync\.php\?[^#]*\baction=(?:status|preload|log_replay)\b)/i;
    const shouldTrack = (url, init) => {
        if (init.agapLoading === false || init.agapSilent === true) return false;
        if (init.agapLoading === true) return true;
        return !silentUrlPattern.test(url.href);
    };
    const cleanInit = (init) => {
        const next = { ...init };
        delete next.agapLoading;
        delete next.agapSilent;
        delete next.agapLoadingDelay;
        delete next.agapLoadingLabel;
        return next;
    };

    const wrappedFetch = window.fetch.bind(window);
    window.fetch = function agapLoadingFetch(input, init = {}) {
        const requestInit = init || {};
        const request = typeof Request !== 'undefined' && input instanceof Request ? input : null;
        const method = String(requestInit.method || request?.method || 'GET').toUpperCase();
        const url = new URL(request?.url || String(input), window.location.href);
        if (!shouldTrack(url, requestInit)) {
            return wrappedFetch(input, cleanInit(requestInit));
        }
        const mutation = !['GET', 'HEAD', 'OPTIONS'].includes(method);
        const token = start({
            immediate: mutation || requestInit.agapLoading === true,
            delay: requestInit.agapLoadingDelay,
            label: requestInit.agapLoadingLabel || `fetch:${method}`
        });
        let response;
        try {
            response = wrappedFetch(input, cleanInit(requestInit));
        } catch (error) {
            stop(token);
            throw error;
        }
        return Promise.resolve(response).finally(() => stop(token));
    };

    const nativeOpen = XMLHttpRequest.prototype.open;
    const nativeSend = XMLHttpRequest.prototype.send;
    const xhrDetails = new WeakMap();
    XMLHttpRequest.prototype.open = function agapLoadingOpen(method, url, async = true, ...rest) {
        try {
            xhrDetails.set(this, {
                method: String(method || 'GET').toUpperCase(),
                url: new URL(String(url), window.location.href),
                async: async !== false
            });
        } catch (_) {
            xhrDetails.set(this, { method: String(method || 'GET').toUpperCase(), url: null, async: async !== false });
        }
        return nativeOpen.call(this, method, url, async, ...rest);
    };
    XMLHttpRequest.prototype.send = function agapLoadingSend(body) {
        const details = xhrDetails.get(this);
        const silent = this.agapLoading === false || this.agapSilent === true;
        if (!details?.async || silent || (details.url && silentUrlPattern.test(details.url.href))) {
            return nativeSend.call(this, body);
        }
        const mutation = !['GET', 'HEAD', 'OPTIONS'].includes(details.method);
        const token = start({ immediate: mutation, label: `xhr:${details.method}` });
        const finish = () => stop(token);
        this.addEventListener('loadend', finish, { once: true });
        try {
            return nativeSend.call(this, body);
        } catch (error) {
            this.removeEventListener('loadend', finish);
            finish();
            throw error;
        }
    };

    let submittingForms = new WeakSet();
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || form.hasAttribute('data-agap-silent-loading')) return;
        window.setTimeout(() => {
            if (event.defaultPrevented || submittingForms.has(form)) return;
            submittingForms.add(form);
            form.setAttribute('aria-busy', 'true');
            const submitter = event.submitter;
            if (submitter instanceof HTMLElement) {
                submitter.setAttribute('aria-busy', 'true');
                if ('disabled' in submitter) submitter.disabled = true;
            }
            start({ immediate: true, label: 'form-submit' });
        }, 0);
    }, true);

    window.addEventListener('beforeunload', () => start({ immediate: true, label: 'navigation' }));
    window.addEventListener('pagehide', clear);
    window.addEventListener('pageshow', () => {
        submittingForms = new WeakSet();
        document.querySelectorAll('form[aria-busy="true"]').forEach((form) => form.removeAttribute('aria-busy'));
        document.querySelectorAll('[aria-busy="true"][disabled]').forEach((control) => {
            if (control.dataset.agapAutolocked !== '1') control.disabled = false;
            control.removeAttribute('aria-busy');
        });
        clear();
    });
})();
