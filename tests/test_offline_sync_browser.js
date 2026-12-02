/* Run: node tests/test_offline_sync_browser.js
 * Verifies AGAP Approach 1 (PWA + IndexedDB + Local Vendor Assets + Admin Offline UI) in headless Chrome:
 * 1. Zero unpkg.com / cdn.jsdelivr.net CDN requests (local Leaflet & Flatpickr)
 * 2. Navbar Sync Pill + Slide-Over Sync Queue Drawer + Preload Offline Cache into IndexedDB
 * 3. Admin Settings tab-offline policy persistence (offline_queue_retention_hours)
 * 4. Real CDP offline emulation -> offline mutation queued into IndexedDB sync_outbox
 * 5. Real CDP reconnect -> automatic FIFO replay -> offline_sync_events & Admin audit table
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const os = require('node:os');
const { spawn, spawnSync } = require('node:child_process');

const root = path.resolve(__dirname, '..');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const browserPath = [
    process.env.CHROME_BINARY,
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Google/Chrome/Application/chrome.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium'
].find((p) => p && fs.existsSync(p));
assert(browserPath, 'Set CHROME_BINARY to a local Chrome/Chromium executable.');

const phpBin = process.env.PHP_BINARY || 'php';
const mysqlBin = (() => {
    const candidates = ['mysql'];
    const laragonMysqlRoot = 'C:/laragon/bin/mysql';
    if (fs.existsSync(laragonMysqlRoot)) {
        for (const entry of fs.readdirSync(laragonMysqlRoot)) {
            const exe = path.join(laragonMysqlRoot, entry, 'bin', 'mysql.exe');
            if (fs.existsSync(exe)) candidates.unshift(exe);
        }
    }
    return candidates[0];
})();

const dbName = 'agap_offline_browser_test';
const dbEnv = {
    ...process.env,
    DB_HOST: '127.0.0.1',
    DB_PORT: '3306',
    DB_USER: 'root',
    DB_PASS: '',
    DB_NAME: dbName,
    APP_PII_KEY: 'base64:Y2ktZGlzcG9zYWJsZS1hZ2FwLXBpaS1rZXktMzItYnk=',
    APP_AUDIT_HMAC_KEY: 'base64:Y2ktZGlzcG9zYWJsZS1hZ2FwLWF1ZGl0LWtleS0zMiE='
};

async function freePort() {
    const s = http.createServer();
    await new Promise((r) => s.listen(0, '127.0.0.1', r));
    const port = s.address().port;
    await new Promise((r) => s.close(r));
    return port;
}

async function until(fn, label, timeout = 12000) {
    const start = Date.now();
    while (Date.now() - start < timeout) {
        if (await fn()) return;
        await sleep(60);
    }
    throw new Error('Timed out waiting for: ' + label);
}

let chrome, php, ws;
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'agap-offline-browser-'));
const sessionDir = fs.mkdtempSync(path.join(os.tmpdir(), 'agap-offline-sess-'));

async function main() {
    let res = spawnSync(mysqlBin, ['-h', '127.0.0.1', '-P', '3306', '-u', 'root', '-e', `DROP DATABASE IF EXISTS ${dbName}; CREATE DATABASE ${dbName};`], { encoding: 'utf8' });
    assert.equal(res.status, 0, res.stderr);

    const schema = fs.readFileSync(path.join(root, 'database/schema.sql'), 'utf8')
        .replace(/`agap_db`/g, `\`${dbName}\``)
        .replace(/CREATE DATABASE IF NOT EXISTS agap_db/g, `CREATE DATABASE IF NOT EXISTS ${dbName}`)
        .replace(/USE agap_db/g, `USE ${dbName}`);
    res = spawnSync(mysqlBin, ['-h', '127.0.0.1', '-P', '3306', '-u', 'root'], { input: schema, encoding: 'utf8' });
    assert.equal(res.status, 0, res.stderr);

    const seedPhp = `
        require 'backend/config/database.php';
        require 'backend/services/OfflineSyncService.php';
        $db = (new Database())->connect();
        OfflineSyncService::ensureSchema($db);
        $roles = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
        $pw = password_hash('PassTumana2026!', PASSWORD_DEFAULT);
        $insU = $db->prepare("INSERT INTO users (first_name, last_name, username, email, password_hash, role_id, status) VALUES (?, ?, ?, ?, ?, ?, 'Active')");
        $insU->execute(['Admin', 'OfflineTest', 'admin_off_test', 'admin_off@agap.test', $pw, (int)$roles['Administrator']]);
        $adminId = (int)$db->lastInsertId();
        $sid = 'off-br-' . bin2hex(random_bytes(4));
        session_save_path(${JSON.stringify(sessionDir)});
        session_id($sid);
        session_start();
        $_SESSION = [
            'user_id' => $adminId,
            'role_id' => (int)$roles['Administrator'],
            'role_name' => 'Administrator',
            'username' => 'admin_off_test',
            'full_name' => 'Admin OfflineTest',
            'csrf_token' => bin2hex(random_bytes(16))
        ];
        session_write_close();
        echo json_encode(['sid' => $sid, 'adminId' => $adminId]);
    `;
    const seeded = spawnSync(phpBin, ['-r', seedPhp], { cwd: root, env: dbEnv, encoding: 'utf8' });
    assert.equal(seeded.status, 0, seeded.stderr + seeded.stdout);
    const { sid } = JSON.parse(seeded.stdout.trim());

    const phpPort = await freePort();
    php = spawn(phpBin, ['-S', `127.0.0.1:${phpPort}`, '-d', `session.save_path=${sessionDir}`, '-t', root], {
        cwd: root,
        env: dbEnv,
        stdio: ['ignore', 'pipe', 'pipe'],
        windowsHide: true
    });
    await until(async () => {
        try { return (await fetch(`http://127.0.0.1:${phpPort}/backend/api/health.php`)).ok; } catch { return false; }
    }, 'PHP server ready');

    const cdpPort = await freePort();
    chrome = spawn(browserPath, [
        `--remote-debugging-port=${cdpPort}`,
        `--user-data-dir=${profile}`,
        '--headless=new',
        '--disable-gpu',
        '--no-first-run',
        '--no-default-browser-check',
        'about:blank'
    ], { stdio: 'ignore', windowsHide: true });

    let pageWsUrl;
    await until(async () => {
        try {
            const list = await (await fetch(`http://127.0.0.1:${cdpPort}/json/list`)).json();
            const page = list.find((t) => t.type === 'page');
            if (page) { pageWsUrl = page.webSocketDebuggerUrl; return true; }
        } catch {}
        return false;
    }, 'Chrome CDP ready');

    ws = new WebSocket(pageWsUrl);
    await new Promise((r) => { ws.onopen = r; });
    let seq = 0;
    const pending = new Map();
    const pageErrors = [];
    const externalCdnRequests = [];
    const server500s = [];

    ws.onmessage = (ev) => {
        const msg = JSON.parse(ev.data);
        if (msg.method === 'Runtime.exceptionThrown') {
            pageErrors.push(msg.params?.exceptionDetails?.text || 'Runtime exception');
        }
        if (msg.method === 'Network.requestWillBeSent') {
            const reqUrl = msg.params?.request?.url || '';
            if (reqUrl.includes('unpkg.com') || reqUrl.includes('cdn.jsdelivr.net')) {
                externalCdnRequests.push(reqUrl);
            }
        }
        if (msg.method === 'Network.responseReceived') {
            const st = msg.params?.response?.status || 0;
            const u = msg.params?.response?.url || '';
            if (st >= 500) server500s.push({ url: u, status: st });
        }
        if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id);
            pending.delete(msg.id);
            if (msg.error) reject(new Error(msg.error.message));
            else resolve(msg.result);
        }
    };
    const cdp = (method, params = {}) => new Promise((resolve, reject) => {
        const id = ++seq;
        pending.set(id, { resolve, reject });
        ws.send(JSON.stringify({ id, method, params }));
    });
    const evalJs = async (expression) => {
        const r = await cdp('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true, userGesture: true });
        if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails));
        return r.result.value;
    };

    await cdp('Runtime.enable');
    await cdp('Network.enable');
    await cdp('Emulation.setDeviceMetricsOverride', { width: 1366, height: 900, deviceScaleFactor: 1, mobile: false });
    await cdp('Network.setCookie', { name: 'PHPSESSID', value: sid, domain: '127.0.0.1', path: '/' });

    const base = `http://127.0.0.1:${phpPort}`;

    // 1. Navigate to Settings -> Offline & Cloud Sync
    await cdp('Page.navigate', { url: `${base}/frontend/pages/settings/index.php?tab=offline` });
    await until(async () => await evalJs(`Boolean(window.agapOfflineSync && document.getElementById('navOfflineSyncBtn') && document.getElementById('tab-offline'))`), 'Settings tab-offline mounted');

    assert.equal(externalCdnRequests.length, 0, 'Zero unpkg.com or cdn.jsdelivr.net requests');
    const pillInitial = await evalJs(`document.getElementById('navOfflineSyncText').textContent.trim()`);
    assert.equal(pillInitial, 'Cloud Synced', 'Navbar Sync Pill shows Cloud Synced initially');

    // 2. Wait for Service Worker activation & Preload Offline Cache into IndexedDB + Cache Storage
    await until(async () => await evalJs(`(async () => {
        if (!('serviceWorker' in navigator)) return true;
        const reg = await navigator.serviceWorker.ready;
        return Boolean(reg && reg.active && (navigator.serviceWorker.controller || true));
    })()`), 'Service Worker active');

    await evalJs(`window.agapOfflineSync.openDrawer()`);
    const preloadOk = await evalJs(`(async () => await window.agapOfflineSync.preloadCache(true))()`);
    assert.equal(preloadOk, true, 'Preload Offline Cache succeeds');
    const snapCount = await evalJs(`(async () => (await window.agapOfflineSync.getCachedSnapshot())?.canonical_blocks?.length || 0)()`);
    assert.equal(snapCount, 65, 'IndexedDB reference_cache stores all 65 canonical blocks');

    // Wait briefly so PRECACHE_URLS finishes storing Paanyaya HTML + its versioned CSS/JS assets
    await until(async () => await evalJs(`(async () => {
        if (!('caches' in window)) return false;
        const keys = await caches.keys();
        const pageKey = keys.find((k) => k.startsWith('agap-pages-'));
        const staticKey = keys.find((k) => k.startsWith('agap-static-'));
        if (!pageKey || !staticKey) return false;
        const pc = await caches.open(pageKey);
        const sc = await caches.open(staticKey);
        const pHit = await pc.match('/frontend/pages/paanyaya/index.php', { ignoreSearch: true });
        const cssKeys = await sc.keys();
        return Boolean(pHit && cssKeys.some((r) => r.url.includes('agap-list-layout.css')));
    })()`), 'Service Worker cached Paanyaya HTML and agap-list-layout.css');

    // 3. Save Offline Policy online and verify persistence
    await evalJs(`
        document.getElementById('settingOfflineRetentionHours').value = '240';
        window.saveOfflineSyncPolicy();
    `);
    await until(async () => {
        const p = await evalJs(`window.agapOfflineSync.policy.offline_queue_retention_hours`);
        return p === 240;
    }, 'Retention policy saved to 240h');

    // 4. Emulate real browser offline condition and submit a mutation
    await cdp('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: 0, uploadThroughput: 0 });
    await evalJs(`window.dispatchEvent(new Event('offline'))`);
    await until(async () => await evalJs(`document.getElementById('navOfflineSyncBtn').dataset.syncState === 'offline'`), 'Navbar detects offline mode');

    // Trigger Save Offline Policy while offline (retention -> 360)
    await evalJs(`
        document.getElementById('settingOfflineRetentionHours').value = '360';
        window.saveOfflineSyncPolicy();
    `);
    await until(async () => {
        const items = await evalJs(`(async () => await window.agapOfflineSync.getOutboxItems())()`);
        return Array.isArray(items) && items.some((x) => x.status === 'pending');
    }, 'Offline mutation saved to IndexedDB sync_outbox');

    const pillOffline = await evalJs(`document.getElementById('navOfflineSyncText').textContent.trim()`);
    assert(pillOffline.includes('(1)'), `Expected pending count (1) in navbar pill, got: ${pillOffline}`);

    // 5. Reconnect and verify auto-replay -> DB update + Cloud Sync Audit Log
    await cdp('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
    await evalJs(`window.dispatchEvent(new Event('online')); window.agapConnectivity.checkNow();`);
    await until(async () => {
        const items = await evalJs(`(async () => await window.agapOfflineSync.getOutboxItems())()`);
        return Array.isArray(items) && items.length > 0 && items.every((x) => x.status === 'synced');
    }, 'Queued offline mutation auto-synced upon reconnect', 15000);

    await until(async () => {
        await evalJs(`(async () => await window.loadOfflineSyncAdminPanel())()`);
        const txt = await evalJs(`document.getElementById('offlineSyncAuditBody')?.innerText || ''`);
        return txt.includes('REPLAYED');
    }, 'Admin Cloud Offline Sync Audit table shows REPLAYED event', 10000);

    // Verify 360 retention persisted to MySQL after offline replay
    const statusJson = await evalJs(`(async () => await (await fetch('/backend/api/sync/offline.php?action=status&_t=' + Date.now())).json())()`);
    assert.equal(statusJson.policy?.offline_queue_retention_hours, 360, 'Replayed offline setting persisted to MySQL (verified via backend API)');

    // 6. Verify navigating to Paanyaya while Offline still loads all versioned CSS cleanly (no giant unstyled SVGs)
    await cdp('Network.emulateNetworkConditions', { offline: true, latency: 0, downloadThroughput: 0, uploadThroughput: 0 });
    await cdp('Page.navigate', { url: `${base}/frontend/pages/paanyaya/index.php` });
    await until(async () => await evalJs(`Boolean(document.getElementById('btnOpenScheduleModal'))`), 'Paanyaya page rendered while offline');
    const paanyayaStyleCheck = await evalJs(`(() => {
        const links = Array.from(document.querySelectorAll('link[rel="stylesheet"]'));
        const unloaded = links.filter((l) => !l.sheet).map((l) => l.getAttribute('href'));
        const svgRect = document.querySelector('#btnOpenScheduleModal svg')?.getBoundingClientRect();
        return { unloaded, svgWidth: svgRect ? Math.round(svgRect.width) : -1, linkCount: links.length };
    })()`);
    assert.equal(paanyayaStyleCheck.unloaded.length, 0, 'All stylesheets loaded offline on Paanyaya: ' + JSON.stringify(paanyayaStyleCheck));
    assert(paanyayaStyleCheck.svgWidth > 0 && paanyayaStyleCheck.svgWidth <= 32, 'Schedule button SVG stays properly sized offline: ' + JSON.stringify(paanyayaStyleCheck));

    assert.equal(pageErrors.length, 0, 'Zero browser runtime errors: ' + pageErrors.join('; '));
    assert.equal(server500s.length, 0, 'Zero HTTP 500 responses');

    console.log('PASS test_offline_sync_browser (CDN-free local assets, IndexedDB cache/outbox, offline queue, reconnect auto-replay, Admin Sync Audit UI)');
}

main()
    .catch((err) => {
        console.error(err);
        process.exitCode = 1;
    })
    .finally(() => {
        try { ws?.close(); } catch {}
        try { chrome?.kill(); } catch {}
        try { php?.kill(); } catch {}
        spawnSync(mysqlBin, ['-h', '127.0.0.1', '-P', '3306', '-u', 'root', '-e', `DROP DATABASE IF EXISTS ${dbName};`]);
        fs.rmSync(profile, { recursive: true, force: true });
        fs.rmSync(sessionDir, { recursive: true, force: true });
    });
