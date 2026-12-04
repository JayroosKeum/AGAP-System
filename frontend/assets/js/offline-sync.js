/**
 * AGAP Approach 1: Client-side IndexedDB Offline Reference Cache & Mutation Outbox
 * Works alongside connectivity.js and request-guard.js without requiring local Laragon/MySQL.
 */
(() => {
    'use strict';
    if (window.agapOfflineSync) return;

    const DB_NAME = 'agap_offline_db';
    const DB_VERSION = 1;
    const STORE_OUTBOX = 'sync_outbox';
    const STORE_CACHE = 'reference_cache';
    const POLICY_STORAGE_KEY = 'agap:offline-policy';

    const scriptSrc = document.currentScript?.src || '';
    const apiBase = scriptSrc
        ? new URL('../../../backend/api/sync/offline.php', scriptSrc).href
        : '../../../backend/api/sync/offline.php';

    const isAuthenticated = () => document.querySelector('meta[name="agap-authenticated"]')?.content === '1';
    const getUserScope = () => {
        const uid = document.querySelector('meta[name="agap-user-id"]')?.content || '';
        const role = document.querySelector('meta[name="agap-role-name"]')?.content || '';
        return uid ? `u_${uid}` : (role ? `r_${role}` : 'guest');
    };

    const loadPolicyFromStorage = () => {
        try {
            const raw = localStorage.getItem(POLICY_STORAGE_KEY);
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed && typeof parsed === 'object') {
                    return {
                        offline_sync_enabled: parsed.offline_sync_enabled !== false,
                        offline_queue_retention_hours: Number(parsed.offline_queue_retention_hours || 168),
                        offline_clear_cache_on_logout: parsed.offline_clear_cache_on_logout !== false,
                    };
                }
            }
        } catch (_) {}
        return {
            offline_sync_enabled: true,
            offline_queue_retention_hours: 168,
            offline_clear_cache_on_logout: true,
        };
    };

    let policy = loadPolicyFromStorage();
    let dbPromise = null;
    let flushing = false;
    let drawerEls = null;

    const savePolicyToStorage = (next) => {
        policy = {
            offline_sync_enabled: next?.offline_sync_enabled !== false,
            offline_queue_retention_hours: Number(next?.offline_queue_retention_hours || 168),
            offline_clear_cache_on_logout: next?.offline_clear_cache_on_logout !== false,
        };
        try {
            localStorage.setItem(POLICY_STORAGE_KEY, JSON.stringify(policy));
        } catch (_) {}
    };

    const newUuid = () => (
        window.crypto?.randomUUID
            ? window.crypto.randomUUID()
            : `off-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`
    );

    function openDb() {
        if (dbPromise) return dbPromise;
        dbPromise = new Promise((resolve, reject) => {
            if (!('indexedDB' in window)) {
                reject(new Error('IndexedDB unavailable'));
                return;
            }
            const req = window.indexedDB.open(DB_NAME, DB_VERSION);
            req.onupgradeneeded = () => {
                const db = req.result;
                if (!db.objectStoreNames.contains(STORE_OUTBOX)) {
                    const outbox = db.createObjectStore(STORE_OUTBOX, { keyPath: 'id' });
                    outbox.createIndex('by_scope', 'scope', { unique: false });
                    outbox.createIndex('by_status', 'status', { unique: false });
                }
                if (!db.objectStoreNames.contains(STORE_CACHE)) {
                    db.createObjectStore(STORE_CACHE, { keyPath: 'cacheKey' });
                }
            };
            req.onsuccess = () => resolve(req.result);
            req.onerror = () => reject(req.error || new Error('Failed to open IndexedDB'));
        });
        return dbPromise;
    }

    async function idbGetAllOutbox(scopeFilter = null) {
        try {
            const db = await openDb();
            return await new Promise((resolve, reject) => {
                const tx = db.transaction(STORE_OUTBOX, 'readonly');
                const store = tx.objectStore(STORE_OUTBOX);
                const req = scopeFilter ? store.index('by_scope').getAll(scopeFilter) : store.getAll();
                req.onsuccess = () => {
                    const items = Array.isArray(req.result) ? req.result : [];
                    items.sort((a, b) => String(a.capturedOfflineAt || '').localeCompare(String(b.capturedOfflineAt || '')));
                    resolve(items);
                };
                req.onerror = () => reject(req.error);
            });
        } catch (_) {
            return [];
        }
    }

    async function idbPutOutbox(record) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_OUTBOX, 'readwrite');
            tx.objectStore(STORE_OUTBOX).put(record);
            tx.oncomplete = () => resolve(record);
            tx.onerror = () => reject(tx.error || new Error('Failed to write offline outbox'));
        });
    }

    async function idbDeleteOutbox(id) {
        const db = await openDb();
        return new Promise((resolve, reject) => {
            const tx = db.transaction(STORE_OUTBOX, 'readwrite');
            tx.objectStore(STORE_OUTBOX).delete(id);
            tx.oncomplete = () => resolve();
            tx.onerror = () => reject(tx.error);
        });
    }

    async function pruneExpiredSyncedOutbox() {
        const hours = Number(policy.offline_queue_retention_hours || 0);
        if (!Number.isFinite(hours) || hours <= 0) return 0;
        const cutoffMs = Date.now() - (hours * 3600 * 1000);
        const items = await idbGetAllOutbox(getUserScope());
        const expired = items.filter((item) => {
            if (item.status !== 'synced') return false;
            const refIso = item.syncedAt || item.capturedOfflineAt;
            const ts = refIso ? Date.parse(refIso) : NaN;
            return Number.isFinite(ts) && ts < cutoffMs;
        });
        for (const item of expired) {
            try {
                await idbDeleteOutbox(item.id);
            } catch (_) {}
        }
        return expired.length;
    }

    async function idbPutCache(cacheKey, value) {
        try {
            const db = await openDb();
            await new Promise((resolve, reject) => {
                const tx = db.transaction(STORE_CACHE, 'readwrite');
                tx.objectStore(STORE_CACHE).put({
                    cacheKey,
                    scope: getUserScope(),
                    updatedAt: new Date().toISOString(),
                    value,
                });
                tx.oncomplete = () => resolve();
                tx.onerror = () => reject(tx.error);
            });
        } catch (_) {}
    }

    async function idbGetCache(cacheKey) {
        try {
            const db = await openDb();
            return await new Promise((resolve) => {
                const tx = db.transaction(STORE_CACHE, 'readonly');
                const req = tx.objectStore(STORE_CACHE).get(cacheKey);
                req.onsuccess = () => resolve(req.result || null);
                req.onerror = () => resolve(null);
            });
        } catch (_) {
            return null;
        }
    }

    async function idbClearCacheForScope(scope) {
        try {
            const db = await openDb();
            const all = await new Promise((resolve) => {
                const tx = db.transaction(STORE_CACHE, 'readonly');
                const req = tx.objectStore(STORE_CACHE).getAll();
                req.onsuccess = () => resolve(req.result || []);
                req.onerror = () => resolve([]);
            });
            await new Promise((resolve) => {
                const tx = db.transaction(STORE_CACHE, 'readwrite');
                const store = tx.objectStore(STORE_CACHE);
                all.filter((entry) => !scope || entry.scope === scope).forEach((entry) => store.delete(entry.cacheKey));
                tx.oncomplete = () => resolve();
                tx.onerror = () => resolve();
            });
        } catch (_) {}
    }

    function inferModuleFromUrl(urlStr) {
        const p = String(urlStr || '').toLowerCase();
        if (p.includes('/complaints/')) return 'Complaints';
        if (p.includes('/paanyaya/')) return 'Paanyaya';
        if (p.includes('/hearings/') || p.includes('/minutes')) return 'Hearings & Minutes';
        if (p.includes('/summons/') || p.includes('proof')) return 'Summons & Delivery';
        if (p.includes('/residents/')) return 'Residents';
        if (p.includes('/settings/')) return 'Settings';
        if (p.includes('/resident/')) return 'Resident Portal';
        if (p.includes('/anonymous')) return 'Anonymous Concern';
        return 'AGAP Workflow';
    }

    function inferSummary(urlStr, serialized) {
        const mod = inferModuleFromUrl(urlStr);
        let title = '';
        if (serialized?.kind === 'formdata' && Array.isArray(serialized.entries)) {
            const map = Object.fromEntries(serialized.entries.filter((e) => e.type === 'text').map((e) => [e.name, e.value]));
            title = map.complaint_title || map.concern_title || map.first_name || map.delivery_outcome || map.status || '';
        } else if (serialized?.kind === 'urlencoded') {
            const params = new URLSearchParams(serialized.text || '');
            title = params.get('complaint_title') || params.get('concern_title') || params.get('status') || '';
        } else if (serialized?.kind === 'text' && serialized.contentType?.includes('json')) {
            try {
                const obj = JSON.parse(serialized.text || '{}');
                title = obj.complaint_title || obj.concern_title || obj.delivery_outcome || obj.status || obj.action || '';
            } catch (_) {}
        }
        return title ? `${mod}: ${String(title).slice(0, 120)}` : `${mod} action`;
    }

    async function serializeBody(body, headersObj) {
        if (body == null) {
            return { kind: 'empty', text: '' };
        }
        if (typeof FormData !== 'undefined' && body instanceof FormData) {
            const entries = [];
            for (const [name, val] of body.entries()) {
                if (name === 'csrf_token') continue;
                if (typeof File !== 'undefined' && val instanceof File) {
                    entries.push({
                        name,
                        type: 'file',
                        fileName: val.name,
                        mimeType: val.type || 'application/octet-stream',
                        size: val.size,
                        blob: val.slice(0, val.size, val.type),
                    });
                } else {
                    entries.push({ name, type: 'text', value: String(val) });
                }
            }
            return { kind: 'formdata', entries };
        }
        if (typeof URLSearchParams !== 'undefined' && body instanceof URLSearchParams) {
            const copy = new URLSearchParams(body);
            copy.delete('csrf_token');
            return { kind: 'urlencoded', text: copy.toString() };
        }
        if (typeof body === 'string') {
            return {
                kind: 'text',
                text: body,
                contentType: headersObj?.['content-type'] || headersObj?.['Content-Type'] || 'text/plain;charset=UTF-8',
            };
        }
        return { kind: 'text', text: String(body), contentType: 'text/plain;charset=UTF-8' };
    }

    function rebuildBody(serialized, csrfToken, idempotencyKey) {
        if (!serialized || serialized.kind === 'empty') {
            return { body: undefined, contentType: null };
        }
        if (serialized.kind === 'formdata') {
            const fd = new FormData();
            (serialized.entries || []).forEach((item) => {
                if (item.type === 'file' && item.blob) {
                    fd.append(item.name, item.blob, item.fileName || 'upload.bin');
                } else if (item.name !== '_agap_idempotency_key') {
                    fd.append(item.name, item.value ?? '');
                }
            });
            if (csrfToken) fd.set('csrf_token', csrfToken);
            if (idempotencyKey) fd.set('_agap_idempotency_key', idempotencyKey);
            return { body: fd, contentType: null };
        }
        if (serialized.kind === 'urlencoded') {
            const params = new URLSearchParams(serialized.text || '');
            if (csrfToken) params.set('csrf_token', csrfToken);
            if (idempotencyKey) params.set('_agap_idempotency_key', idempotencyKey);
            return { body: params, contentType: null };
        }
        if (serialized.contentType && serialized.contentType.includes('application/json')) {
            try {
                const parsed = JSON.parse(serialized.text || '{}');
                if (parsed && typeof parsed === 'object') {
                    if (csrfToken) parsed.csrf_token = csrfToken;
                    if (idempotencyKey) parsed._agap_idempotency_key = idempotencyKey;
                    return { body: JSON.stringify(parsed), contentType: 'application/json' };
                }
            } catch (_) {}
        }
        return { body: serialized.text || '', contentType: serialized.contentType || null };
    }

    const EXCLUDED_PATH_RE = /\/backend\/api\/(?:auth\/(?:login|logout|resident-login|resident-google|register-resident|request-password-reset|reset-password|verify-email)|ai\/|sync\/offline\.php|public\/closure-verify\.php)/i;

    function canQueueRequest(urlInput, init = {}) {
        if (!policy.offline_sync_enabled) return false;
        if (init.agapNoOfflineQueue === true) return false;
        const url = urlInput instanceof URL ? urlInput : new URL(String(urlInput), location.href);
        if (url.origin !== location.origin) return false;
        const method = String(init.method || 'GET').toUpperCase();
        if (!['POST', 'PUT', 'PATCH'].includes(method)) return false;
        if (EXCLUDED_PATH_RE.test(url.pathname)) return false;
        return true;
    }

    function shouldInterceptSubmit(form, submitter) {
        if (!policy.offline_sync_enabled) return false;
        if (!(form instanceof HTMLFormElement)) return false;
        if (form.id === 'globalLogoutForm') return false;
        const method = String(submitter?.getAttribute('formmethod') || form.getAttribute('method') || 'GET').toUpperCase();
        if (method !== 'POST') return false;
        const actionAttr = submitter?.getAttribute('formaction') || form.getAttribute('action') || location.href;
        const url = new URL(actionAttr, location.href);
        if (url.origin !== location.origin) return false;
        if (EXCLUDED_PATH_RE.test(url.pathname)) return false;
        return navigator.onLine === false || ['offline', 'unreachable'].includes(window.agapConnectivity?.state);
    }

    async function enqueueMutation(urlHref, method, headersInit, body, extra = {}) {
        const headersObj = {};
        new Headers(headersInit || {}).forEach((v, k) => {
            const lk = k.toLowerCase();
            if (!['x-csrf-token', 'content-length'].includes(lk)) {
                headersObj[lk] = v;
            }
        });
        const idempotencyKey = headersObj['x-agap-idempotency-key'] || newUuid();
        headersObj['x-agap-idempotency-key'] = idempotencyKey;

        const serialized = await serializeBody(body, headersObj);
        const record = {
            id: idempotencyKey,
            scope: getUserScope(),
            url: String(urlHref),
            method: String(method || 'POST').toUpperCase(),
            headers: headersObj,
            serialized,
            module: extra.module || inferModuleFromUrl(urlHref),
            summary: extra.summary || inferSummary(urlHref, serialized),
            capturedOfflineAt: new Date().toISOString(),
            syncedAt: null,
            status: 'pending',
            attempts: 0,
            lastError: null,
            httpStatus: null,
        };
        await idbPutOutbox(record);
        await refreshUi();
        return record;
    }

    async function enqueueFetch(urlInput, init = {}) {
        const url = urlInput instanceof URL ? urlInput : new URL(String(urlInput), location.href);
        const record = await enqueueMutation(
            url.href,
            init.method || 'POST',
            init.headers,
            init.body
        );
        window.agapNotify?.('No internet connection — saved locally on this device and queued for cloud sync.', 'info', 'Saved Locally');
        return new Response(JSON.stringify({
            success: true,
            offline_queued: true,
            queue_id: record.id,
            message: 'No internet connection detected. Your entry was saved locally on this device and will sync automatically when online.'
        }), {
            status: 202,
            statusText: 'Accepted (Queued Offline)',
            headers: { 'Content-Type': 'application/json' },
        });
    }

    async function handleOfflineFormSubmit(form, submitter) {
        const actionAttr = submitter?.getAttribute('formaction') || form.getAttribute('action') || location.href;
        const action = new URL(actionAttr, location.href);
        const fd = new FormData(form);
        if (submitter?.name) fd.append(submitter.name, submitter.value);
        const key = window.agapConnectivity?.retryKey?.(`POST:${action.href}`, fd) || newUuid();
        fd.set('_agap_idempotency_key', key);

        const encoding = submitter?.getAttribute('formenctype') || form.enctype;
        const payload = encoding === 'multipart/form-data'
            ? fd
            : new URLSearchParams([...fd].map(([k, v]) => [k, v instanceof File ? v.name : v]));

        const record = await enqueueMutation(action.href, 'POST', {
            Accept: 'application/json,text/html',
            'X-Agap-Idempotency-Key': key,
        }, payload);

        window.agapNotify?.(
            'No internet connection — saved locally on this device. Open Sync Queue in the top bar to track upload.',
            'info',
            'Saved Locally (Offline)'
        );
        openDrawer();
        return record;
    }

    async function refreshSessionAndPolicy() {
        try {
            const res = await fetch(`${apiBase}?action=status&_t=${Date.now()}`, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                agapNoOfflineQueue: true,
                agapLoading: false,
            });
            if (res.status === 401) {
                return { authRequired: true };
            }
            if (!res.ok) return { ok: false };
            const data = await res.json();
            if (data?.policy) {
                savePolicyToStorage(data.policy);
            }
            if (data?.csrf_token) {
                window.agapCsrfToken = data.csrf_token;
                const meta = document.querySelector('meta[name="agap-csrf-token"]');
                if (meta) meta.content = data.csrf_token;
            }
            return { ok: true, data };
        } catch (_) {
            return { ok: false };
        }
    }

    async function logReplayToServer(record, status, httpStatus, errorMsg) {
        if (!isAuthenticated()) return;
        try {
            const csrf = window.agapCsrfToken || document.querySelector('meta[name="agap-csrf-token"]')?.content || '';
            await fetch(`${apiBase}?action=log_replay`, {
                method: 'POST',
                credentials: 'same-origin',
                agapNoOfflineQueue: true,
                agapLoading: false,
                headers: {
                    'Content-Type': 'application/json',
                    ...(csrf ? { 'X-CSRF-Token': csrf } : {}),
                },
                body: JSON.stringify({
                    action: 'log_replay',
                    client_key: record.id,
                    module: record.module,
                    endpoint: new URL(record.url).pathname,
                    summary: record.summary,
                    captured_offline_at: record.capturedOfflineAt,
                    status,
                    http_status: httpStatus,
                    error_message: errorMsg || '',
                }),
            });
        } catch (_) {}
    }

    async function flushQueue(manual = false) {
        if (flushing) return { skipped: true };
        if (navigator.onLine === false) {
            if (manual) notifyDrawerOrToast('Device is still offline. Connect to internet before syncing.', 'warning', 'Offline Sync');
            return { offline: true };
        }
        const items = await idbGetAllOutbox(getUserScope());
        const pending = items.filter((item) => item.status === 'pending' || (manual && item.status === 'failed'));
        if (pending.length === 0) {
            await refreshUi();
            if (manual) notifyDrawerOrToast('All local records are already synced to the cloud.', 'success', 'Cloud Sync');
            return { synced: 0, failed: 0 };
        }

        flushing = true;
        await refreshUi();

        let syncedCount = 0;
        let failedCount = 0;
        try {
            if (isAuthenticated()) {
                const probe = await refreshSessionAndPolicy();
                if (probe.authRequired) {
                    window.agapNotify?.('Please sign in again to finish uploading pending offline entries.', 'warning', 'Sign-In Required');
                    return { authRequired: true };
                }
            }

            const csrf = window.agapCsrfToken || document.querySelector('meta[name="agap-csrf-token"]')?.content || '';

            for (const item of pending) {
                const built = rebuildBody(item.serialized, csrf, item.id);
                const hdrs = new Headers(item.headers || {});
                if (csrf) hdrs.set('X-CSRF-Token', csrf);
                hdrs.set('X-Agap-Idempotency-Key', item.id);
                hdrs.set('X-Agap-Offline-Queued', '1');
                hdrs.set('X-Agap-Captured-At', item.capturedOfflineAt);
                if (built.contentType && !hdrs.has('Content-Type')) {
                    hdrs.set('Content-Type', built.contentType);
                } else if (built.body instanceof FormData) {
                    hdrs.delete('Content-Type');
                }

                item.attempts = Number(item.attempts || 0) + 1;
                try {
                    const resp = await fetch(item.url, {
                        method: item.method || 'POST',
                        headers: hdrs,
                        body: built.body,
                        credentials: 'same-origin',
                        agapNoOfflineQueue: true,
                    });
                    item.httpStatus = resp.status;
                    let jsonMsg = '';
                    let okPayload = resp.ok;
                    const ct = String(resp.headers.get('content-type') || '');
                    if (ct.includes('application/json')) {
                        const parsed = await resp.clone().json().catch(() => null);
                        if (parsed && typeof parsed === 'object') {
                            jsonMsg = parsed.message || '';
                            if (parsed.success === false) okPayload = false;
                        }
                    }

                    if (okPayload && resp.status < 400) {
                        item.status = 'synced';
                        item.syncedAt = new Date().toISOString();
                        item.lastError = null;
                        await idbPutOutbox(item);
                        await logReplayToServer(item, 'replayed', resp.status, '');
                        syncedCount++;
                    } else if (resp.status === 401) {
                        item.status = 'pending';
                        item.lastError = 'Session expired. Sign in again and click Sync Now.';
                        await idbPutOutbox(item);
                        failedCount++;
                        break;
                    } else {
                        item.status = 'failed';
                        item.lastError = jsonMsg || `Server rejected request (HTTP ${resp.status})`;
                        await idbPutOutbox(item);
                        await logReplayToServer(item, 'failed', resp.status, item.lastError);
                        failedCount++;
                    }
                } catch (err) {
                    item.status = 'pending';
                    item.lastError = 'Network interrupted during sync. Will retry when stable.';
                    await idbPutOutbox(item);
                    break;
                }
            }
        } finally {
            flushing = false;
            await pruneExpiredSyncedOutbox();
            await refreshUi();
            if (syncedCount > 0) {
                window.dispatchEvent(new CustomEvent('agap:offline-synced', { detail: { syncedCount, failedCount } }));
                window.agapDataSync?.checkNow?.(true);
                window.agapNotify?.(`Synced ${syncedCount} queued offline record${syncedCount === 1 ? '' : 's'} to cloud.`, 'success', 'Cloud Sync Complete');
            } else if (failedCount > 0 && manual) {
                window.agapNotify?.(`${failedCount} queued item(s) need review in the Sync Queue drawer.`, 'warning', 'Sync Attention Needed');
            }
        }
        return { synced: syncedCount, failed: failedCount };
    }

    async function preloadCache(manual = false) {
        if (!isAuthenticated()) return false;
        if (!policy.offline_sync_enabled) {
            if (manual) window.agapNotify?.('Offline mode is disabled by the Administrator.', 'warning');
            return false;
        }
        try {
            const res = await fetch(`${apiBase}?action=preload&_t=${Date.now()}`, {
                method: 'GET',
                credentials: 'same-origin',
                cache: 'no-store',
                agapNoOfflineQueue: true,
                agapLoading: false,
            });
            if (!res.ok) return false;
            const data = await res.json();
            if (data?.success && data?.preload) {
                await idbPutCache(`${getUserScope()}:snapshot`, data.preload);
                if ('serviceWorker' in navigator) {
                    const swTarget = navigator.serviceWorker.controller
                        || (await navigator.serviceWorker.ready.catch(() => null))?.active;
                    if (swTarget) {
                        const roleName = data.preload.role_name || '';
                        const pagesToWarm = [
                            window.location.href,
                            ...(roleName === 'Resident'
                                ? ['../resident/dashboard.php', '../complaints/complaint-create.php']
                                : roleName === 'Summons Server'
                                    ? ['../dashboard/server-dashboard.php', '../paanyaya/index.php', '../gps/paanyaya-assignments.php']
                                    : [
                                        '../dashboard/clerk-dashboard.php',
                                        '../dashboard/admin-dashboard.php',
                                        '../dashboard/bpso-dashboard.php',
                                        '../complaints/complaint-list.php',
                                        '../complaints/complaint-create.php',
                                        '../complaints/paanyaya-letter.php',
                                        '../complaints/paanyaya-dialogue.php',
                                        '../paanyaya/index.php',
                                        '../cases/case-list.php',
                                        '../residents/resident-list.php',
                                        '../reports/report-list.php'
                                    ]),
                        ];
                        swTarget.postMessage({
                            type: 'PRECACHE_URLS',
                            urls: pagesToWarm.map((p) => new URL(p, location.href).href),
                        });
                    }
                }
                await refreshUi();
                if (manual) notifyDrawerOrToast('Offline reference data & pages updated on this device.', 'success', 'Offline Cache Ready');
                return true;
            }
        } catch (_) {
            if (manual) notifyDrawerOrToast('Unable to preload cache right now.', 'warning');
        }
        return false;
    }

    let drawerNoticeTimer = null;
    function notifyDrawerOrToast(message, type = 'info', title = '') {
        if (drawerEls?.backdrop?.classList.contains('is-open')) {
            const box = document.getElementById('agapSyncDrawerNotice');
            if (box) {
                box.className = `agap-sync-notice is-visible ${type === 'success' ? 'success' : (type === 'warning' ? 'warning' : 'info')}`;
                box.textContent = title ? `${title}: ${message}` : message;
                clearTimeout(drawerNoticeTimer);
                drawerNoticeTimer = setTimeout(() => {
                    box.classList.remove('is-visible');
                }, 4500);
                return;
            }
        }
        window.agapNotify?.(message, type, title);
    }

    async function getCachedSnapshot() {
        const entry = await idbGetCache(`${getUserScope()}:snapshot`);
        return entry?.value || null;
    }

    function ensureDrawer() {
        if (drawerEls) return drawerEls;
        const backdrop = document.createElement('div');
        backdrop.id = 'agapSyncDrawerBackdrop';
        backdrop.className = 'agap-sync-drawer-backdrop';
        backdrop.innerHTML = `
            <aside class="agap-sync-drawer" role="dialog" aria-modal="true" aria-label="Local & Cloud Sync Queue">
                <div class="agap-sync-drawer-head">
                    <div>
                        <h3>Local &amp; Cloud Sync Queue</h3>
                        <p>Browser IndexedDB offline storage paired with Azure cloud</p>
                    </div>
                    <button type="button" class="agap-sync-close-btn" id="agapSyncDrawerClose" data-agap-no-lock aria-label="Close Sync Queue">&times;</button>
                </div>
                <div class="agap-sync-kpis">
                    <div class="agap-sync-kpi"><span>Pending</span><strong id="agapSyncPendingCount">0</strong></div>
                    <div class="agap-sync-kpi"><span>Synced</span><strong id="agapSyncSyncedCount">0</strong></div>
                    <div class="agap-sync-kpi"><span>Attention</span><strong id="agapSyncFailedCount">0</strong></div>
                </div>
                <div class="agap-sync-actions">
                    <button type="button" class="agap-sync-btn primary" id="agapSyncNowBtn" data-agap-no-lock>Sync Now &#8635;</button>
                    <button type="button" class="agap-sync-btn" id="agapPreloadCacheBtn" data-agap-no-lock>Preload Offline Cache</button>
                    <button type="button" class="agap-sync-btn" id="agapClearSyncedBtn" data-agap-no-lock>Clear Synced</button>
                </div>
                <div class="agap-sync-meta-bar">
                    <span id="agapSyncConnLabel">Status: Checking...</span>
                    <span id="agapSyncCacheTime">Cache: Not loaded</span>
                </div>
                <div class="agap-sync-cache-bar" id="agapSyncCacheSummary">IndexedDB Cache: Not preloaded yet</div>
                <div class="agap-sync-notice" id="agapSyncDrawerNotice" role="status" aria-live="polite"></div>
                <div class="agap-sync-list" id="agapSyncList"></div>
            </aside>
        `;
        document.body.appendChild(backdrop);

        backdrop.addEventListener('click', (e) => {
            if (e.target === backdrop) closeDrawer();
        });
        backdrop.querySelector('#agapSyncDrawerClose')?.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            closeDrawer();
        });
        backdrop.querySelector('#agapSyncNowBtn')?.addEventListener('click', () => flushQueue(true));
        backdrop.querySelector('#agapPreloadCacheBtn')?.addEventListener('click', async (e) => {
            const btn = e.currentTarget;
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Preloading...';
            }
            try {
                await preloadCache(true);
            } finally {
                if (btn) {
                    btn.disabled = false;
                    btn.textContent = 'Preload Offline Cache';
                }
            }
        });
        backdrop.querySelector('#agapClearSyncedBtn')?.addEventListener('click', async () => {
            const all = await idbGetAllOutbox(getUserScope());
            for (const item of all.filter((x) => x.status === 'synced')) {
                await idbDeleteOutbox(item.id);
            }
            await refreshUi();
        });

        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && drawerEls?.backdrop?.classList.contains('is-open')) {
                closeDrawer();
            }
        });
        window.addEventListener('pagehide', closeDrawer);
        window.addEventListener('beforeunload', closeDrawer);

        drawerEls = { backdrop };
        return drawerEls;
    }

    function openDrawer() {
        const { backdrop } = ensureDrawer();
        backdrop.classList.add('is-open');
        refreshUi();
    }

    function closeDrawer() {
        drawerEls?.backdrop?.classList.remove('is-open');
    }

    function escHtml(v) {
        const d = document.createElement('div');
        d.textContent = String(v ?? '');
        return d.innerHTML;
    }

    async function refreshUi() {
        const items = await idbGetAllOutbox(getUserScope());
        const pending = items.filter((i) => i.status === 'pending');
        const synced = items.filter((i) => i.status === 'synced');
        const failed = items.filter((i) => i.status === 'failed');

        const pill = document.getElementById('navOfflineSyncBtn');
        const pillText = document.getElementById('navOfflineSyncText');
        const isOffline = navigator.onLine === false || ['offline', 'unreachable'].includes(window.agapConnectivity?.state);

        if (pill && pillText) {
            if (flushing) {
                pill.dataset.syncState = 'syncing';
                pillText.textContent = `Syncing (${pending.length})...`;
            } else if (failed.length > 0) {
                pill.dataset.syncState = 'error';
                pillText.textContent = `Sync Error (${failed.length})`;
            } else if (pending.length > 0) {
                pill.dataset.syncState = isOffline ? 'offline' : 'pending';
                pillText.textContent = `${isOffline ? 'Offline' : 'Pending Sync'} (${pending.length})`;
            } else if (isOffline) {
                pill.dataset.syncState = 'offline';
                pillText.textContent = 'Offline Mode';
            } else {
                pill.dataset.syncState = 'online';
                pillText.textContent = 'Cloud Synced';
            }
        }

        if (!drawerEls?.backdrop?.classList.contains('is-open')) return;

        const pCount = document.getElementById('agapSyncPendingCount');
        const sCount = document.getElementById('agapSyncSyncedCount');
        const fCount = document.getElementById('agapSyncFailedCount');
        if (pCount) pCount.textContent = String(pending.length);
        if (sCount) sCount.textContent = String(synced.length);
        if (fCount) fCount.textContent = String(failed.length);

        const connLbl = document.getElementById('agapSyncConnLabel');
        if (connLbl) {
            connLbl.textContent = isOffline
                ? 'Connection: Offline (saving locally)'
                : (flushing ? 'Connection: Syncing with Azure...' : 'Connection: Online (Azure Cloud)');
        }

        const cacheEntry = await idbGetCache(`${getUserScope()}:snapshot`);
        const cacheLbl = document.getElementById('agapSyncCacheTime');
        if (cacheLbl) {
            cacheLbl.textContent = cacheEntry?.updatedAt
                ? `Cache: ${new Date(cacheEntry.updatedAt).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' })}`
                : 'Cache: Not preloaded';
        }
        const cacheSummary = document.getElementById('agapSyncCacheSummary');
        if (cacheSummary) {
            const snap = cacheEntry?.value;
            if (snap && (snap.canonical_blocks || snap.categories || snap.residents || snap.complaints)) {
                const blocks = Array.isArray(snap.canonical_blocks) ? snap.canonical_blocks.length : 0;
                const cats = Array.isArray(snap.categories) ? snap.categories.length : 0;
                const res = Array.isArray(snap.residents) ? snap.residents.length : 0;
                const cases = Array.isArray(snap.complaints) ? snap.complaints.length : 0;
                cacheSummary.textContent = `IndexedDB Cache: ${blocks} Blocks · ${cats} Categories · ${res} Residents · ${cases} Cases saved locally`;
            } else {
                cacheSummary.textContent = 'IndexedDB Cache: Click "Preload Offline Cache" to download reference data for offline use.';
            }
        }

        const listEl = document.getElementById('agapSyncList');
        if (!listEl) return;

        const ordered = items.slice().reverse();
        if (ordered.length === 0) {
            listEl.innerHTML = `<div class="agap-sync-empty">No queued offline items on this device.<br><small>Actions submitted without internet appear here and upload automatically when reconnected.</small></div>`;
            return;
        }

        listEl.innerHTML = ordered.map((item) => {
            const capStr = item.capturedOfflineAt ? new Date(item.capturedOfflineAt).toLocaleString() : 'Unknown time';
            const badgeText = item.status === 'synced' ? 'Synced to Cloud' : (item.status === 'failed' ? 'Failed' : 'Pending Sync');
            return `
                <div class="agap-sync-item" data-item-id="${escHtml(item.id)}">
                    <div class="agap-sync-item-top">
                        <span class="agap-sync-item-mod">${escHtml(item.module)}</span>
                        <span class="agap-sync-badge ${escHtml(item.status)}">${badgeText}</span>
                    </div>
                    <div class="agap-sync-item-title">${escHtml(item.summary)}</div>
                    <div class="agap-sync-item-time">Captured: ${escHtml(capStr)}${item.syncedAt ? ` · Synced: ${escHtml(new Date(item.syncedAt).toLocaleTimeString())}` : ''}</div>
                    ${item.lastError ? `<div class="agap-sync-item-err">${escHtml(item.lastError)}</div>` : ''}
                    ${item.status !== 'synced' ? `
                        <div class="agap-sync-item-actions">
                            <button type="button" data-sync-action="retry" data-id="${escHtml(item.id)}">Retry Now</button>
                            <button type="button" class="danger" data-sync-action="discard" data-id="${escHtml(item.id)}">Discard</button>
                        </div>
                    ` : ''}
                </div>
            `;
        }).join('');

        listEl.querySelectorAll('button[data-sync-action]').forEach((btn) => {
            btn.addEventListener('click', async () => {
                const action = btn.dataset.syncAction;
                const id = btn.dataset.id;
                const match = items.find((x) => x.id === id);
                if (!match) return;
                if (action === 'retry') {
                    match.status = 'pending';
                    match.lastError = null;
                    await idbPutOutbox(match);
                    await flushQueue(true);
                } else if (action === 'discard') {
                    await idbDeleteOutbox(id);
                    await refreshUi();
                }
            });
        });
    }

    window.addEventListener('agap:connectivity-changed', (ev) => {
        refreshUi();
        if (ev.detail?.state === 'online') {
            flushQueue(false);
        }
    });
    window.addEventListener('online', () => {
        refreshUi();
        flushQueue(false);
    });
    window.addEventListener('offline', () => refreshUi());

    document.addEventListener('DOMContentLoaded', async () => {
        const navBtn = document.getElementById('navOfflineSyncBtn');
        if (navBtn) {
            navBtn.addEventListener('click', () => openDrawer());
        }
        // Clear cached reference PII on sign-out if configured
        const logoutBtn = document.getElementById('globalLogoutBtn');
        const logoutForm = document.getElementById('globalLogoutForm');
        const clearOnLogout = () => {
            if (!policy.offline_clear_cache_on_logout) return;
            idbClearCacheForScope(getUserScope());
            if ('serviceWorker' in navigator && navigator.serviceWorker.controller) {
                navigator.serviceWorker.controller.postMessage({ type: 'CLEAR_PAGE_CACHE' });
            }
        };
        logoutForm?.addEventListener('submit', clearOnLogout);
        logoutBtn?.addEventListener('click', clearOnLogout);

        await pruneExpiredSyncedOutbox();
        await refreshUi();
        if (isAuthenticated() && navigator.onLine !== false) {
            await refreshSessionAndPolicy();
            await pruneExpiredSyncedOutbox();
            await flushQueue(false);
        }
    });

    window.agapOfflineSync = {
        get policy() { return { ...policy }; },
        canQueueRequest,
        shouldInterceptSubmit,
        enqueueFetch,
        handleOfflineFormSubmit,
        flushQueue,
        syncNow: () => flushQueue(true),
        preloadCache,
        getCachedSnapshot,
        getOutboxItems: () => idbGetAllOutbox(getUserScope()),
        openDrawer,
        closeDrawer,
        refreshUi,
        refreshPolicy: refreshSessionAndPolicy,
    };
})();
