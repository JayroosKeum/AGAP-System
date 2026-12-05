/*
 * Authenticated browser check for complaint soft-archive.
 * Requires a dedicated local test record and test administrator credentials.
 *
 * AGAP_ARCHIVE_TEST_COMPLAINT_ID=123
 * AGAP_TEST_ADMIN_USERNAME=admin
 * AGAP_TEST_ADMIN_PASSWORD=<local test password>
 * node tests/test_database_immutability_browser.js
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const http = require('node:http');
const os = require('node:os');
const path = require('node:path');
const { spawn } = require('node:child_process');

const baseUrl = String(process.env.AGAP_BASE_URL || 'http://localhost/AGAP').replace(/\/$/, '');
const complaintId = Number(process.env.AGAP_ARCHIVE_TEST_COMPLAINT_ID || 0);
const username = String(process.env.AGAP_TEST_ADMIN_USERNAME || '');
const password = String(process.env.AGAP_TEST_ADMIN_PASSWORD || '');
assert(Number.isInteger(complaintId) && complaintId > 0, 'Set AGAP_ARCHIVE_TEST_COMPLAINT_ID to a dedicated test complaint.');
assert(username && password, 'Set the dedicated local test administrator credentials.');

const browserPath = process.env.CHROME_BINARY || [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium'
].find(fs.existsSync);
assert(browserPath, 'Set CHROME_BINARY to Chrome, Edge, or Chromium.');

const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'agap-db-immutability-browser-'));
const pending = new Map();
const browserErrors = [];
const serverErrors = [];
const archiveResponses = [];
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
let sequence = 0;
let chrome;
let ws;

async function freePort() {
    const server = http.createServer();
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const port = server.address().port;
    await new Promise((resolve) => server.close(resolve));
    return port;
}

async function until(test, label, timeout = 12000) {
    const started = Date.now();
    while (Date.now() - started < timeout) {
        if (await test()) return;
        await sleep(50);
    }
    throw new Error(`Timed out: ${label}`);
}

function cdp(method, params = {}) {
    return new Promise((resolve, reject) => {
        const id = ++sequence;
        const timer = setTimeout(() => {
            pending.delete(id);
            reject(new Error(`CDP timeout: ${method}`));
        }, 12000);
        pending.set(id, {
            resolve: (value) => { clearTimeout(timer); resolve(value); },
            reject: (error) => { clearTimeout(timer); reject(error); }
        });
        ws.send(JSON.stringify({ id, method, params }));
    });
}

async function evaluate(expression) {
    const result = await cdp('Runtime.evaluate', {
        expression,
        awaitPromise: true,
        returnByValue: true,
        userGesture: true
    });
    if (result.exceptionDetails) throw new Error(JSON.stringify(result.exceptionDetails));
    return result.result.value;
}

async function navigate(url) {
    await cdp('Page.navigate', { url });
    await until(() => evaluate("document.readyState === 'complete'"), `load ${url}`);
}

async function main() {
    const debugPort = await freePort();
    chrome = spawn(browserPath, [
        '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
        '--disable-background-networking', `--remote-debugging-port=${debugPort}`,
        `--user-data-dir=${profile}`, 'about:blank'
    ], { stdio: 'ignore', windowsHide: true });

    let target;
    await until(async () => {
        try {
            const targets = await (await fetch(`http://127.0.0.1:${debugPort}/json/list`)).json();
            target = targets.find((item) => item.type === 'page');
            return Boolean(target);
        } catch (_) {
            return false;
        }
    }, 'browser startup');

    ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    ws.onmessage = (event) => {
        const message = JSON.parse(event.data);
        const item = pending.get(message.id);
        if (item) {
            pending.delete(message.id);
            message.error ? item.reject(new Error(JSON.stringify(message.error))) : item.resolve(message.result);
            return;
        }
        if (message.method === 'Runtime.exceptionThrown') browserErrors.push(message.params.exceptionDetails.text || 'exception');
        if (message.method === 'Runtime.consoleAPICalled' && message.params.type === 'error') browserErrors.push('console.error');
        if (message.method === 'Network.responseReceived') {
            const response = message.params.response;
            if (response.status >= 500) serverErrors.push(`${response.status} ${response.url}`);
            if (response.url.includes('/backend/api/complaints/archive.php')) {
                archiveResponses.push({ status: response.status, url: response.url });
            }
        }
    };
    await cdp('Page.enable');
    await cdp('Runtime.enable');
    await cdp('Network.enable');

    await navigate(`${baseUrl}/frontend/pages/auth/login.php`);
    await evaluate(`(() => {
        document.getElementById('username').value = ${JSON.stringify(username)};
        document.getElementById('password').value = ${JSON.stringify(password)};
        document.querySelector('form').requestSubmit();
        return true;
    })()`);
    await until(async () => !(await evaluate('location.pathname')).endsWith('/auth/login.php'), 'administrator login');
    console.log('PASS authenticated in a real browser with the dedicated local administrator account');

    await navigate(`${baseUrl}/frontend/pages/complaints/complaint-list.php`);
    await until(() => evaluate("typeof window.confirmArchiveComplaint === 'function' && typeof window.archiveComplaint === 'function'"), 'archive UI ready');
    await evaluate(`window.archiveComplaint(${complaintId}); window.confirmArchiveComplaint(); true`);
    await until(() => archiveResponses.length > 0, 'archive API response');
    assert.equal(archiveResponses.at(-1).status, 200, 'Archive API must return HTTP 200.');
    await sleep(1000);
    console.log('PASS archive modal JavaScript completed through the real archive API');

    assert.deepEqual(serverErrors, [], `HTTP 500 responses: ${serverErrors.join(', ')}`);
    assert.deepEqual(browserErrors, [], `Browser console errors: ${browserErrors.join(', ')}`);
    console.log('PASS zero HTTP 500 and JavaScript console errors');
}

main().catch((error) => {
    console.error(error);
    process.exitCode = 1;
}).finally(async () => {
    ws?.close();
    chrome?.kill();
    await sleep(250);
    const resolved = path.resolve(profile);
    assert(resolved.startsWith(path.resolve(os.tmpdir()) + path.sep));
    try { fs.rmSync(resolved, { recursive: true, force: true, maxRetries: 8, retryDelay: 150 }); }
    catch (error) { console.warn('Browser profile cleanup deferred:', error.code); }
});
