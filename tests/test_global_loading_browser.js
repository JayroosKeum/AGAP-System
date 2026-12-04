/* Run: node tests/test_global_loading_browser.js. Uses isolated local fixtures only. */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const os = require('node:os');
const { spawn } = require('node:child_process');

const root = path.resolve(__dirname, '..');
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const browserPath = process.env.CHROME_BINARY || [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium'
].find(fs.existsSync);
assert(browserPath, 'Set CHROME_BINARY to a local Chrome/Chromium executable.');

const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'agap-loading-'));
const pending = new Map();
const browserErrors = [];
let sequence = 0;
let chrome;
let server;
let ws;

async function freePort() {
    const socket = http.createServer();
    await new Promise((resolve) => socket.listen(0, '127.0.0.1', resolve));
    const port = socket.address().port;
    await new Promise((resolve) => socket.close(resolve));
    return port;
}

async function until(test, label, timeout = 5000) {
    const started = Date.now();
    while (Date.now() - started < timeout) {
        if (await test()) return;
        await sleep(25);
    }
    throw new Error(`Timed out: ${label}`);
}

function cdp(method, params = {}) {
    return new Promise((resolve, reject) => {
        const id = ++sequence;
        const timer = setTimeout(() => {
            pending.delete(id);
            reject(new Error(`CDP timeout: ${method}`));
        }, 10000);
        pending.set(id, {
            resolve: (value) => { clearTimeout(timer); resolve(value); },
            reject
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

async function main() {
    const html = `<!doctype html><html><head>
        <link rel="stylesheet" href="/frontend/assets/css/global-loading.css">
        <script src="/frontend/assets/js/global-loading.js"></script>
        </head><body><button id="action">Action</button>
        <form id="prevented"><button type="submit">Prevented</button></form>
        <script>document.getElementById('prevented').addEventListener('submit', event => event.preventDefault());</script>
        </body></html>`;

    server = http.createServer((request, response) => {
        const url = new URL(request.url, 'http://localhost');
        if (url.pathname === '/') {
            response.setHeader('Content-Type', 'text/html');
            response.end(html);
            return;
        }
        if (url.pathname === '/frontend/assets/css/global-loading.css' || url.pathname === '/frontend/assets/js/global-loading.js') {
            const file = path.join(root, url.pathname.slice(1));
            response.setHeader('Content-Type', file.endsWith('.js') ? 'application/javascript' : 'text/css');
            response.end(fs.readFileSync(file));
            return;
        }
        if (url.pathname === '/hang') return;
        const delay = Number(url.searchParams.get('ms') || 0);
        setTimeout(() => {
            response.statusCode = url.pathname === '/fail' ? 500 : 200;
            response.setHeader('Content-Type', 'application/json');
            response.end(JSON.stringify({ ok: response.statusCode === 200 }));
        }, delay);
    });
    await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://127.0.0.1:${server.address().port}`;

    const debugPort = await freePort();
    chrome = spawn(browserPath, [
        '--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check',
        `--remote-debugging-port=${debugPort}`, `--user-data-dir=${profile}`, 'about:blank'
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
    }, 'Chrome startup');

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
        if (message.method === 'Runtime.exceptionThrown') browserErrors.push(message.params.exceptionDetails.text);
        if (message.method === 'Runtime.consoleAPICalled' && message.params.type === 'error') browserErrors.push('console.error');
    };
    await cdp('Page.enable');
    await cdp('Runtime.enable');
    await cdp('Page.navigate', { url: origin });
    await until(() => evaluate("document.readyState === 'complete' && Boolean(window.AGAPLoading)"), 'fixture ready');

    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [0, false]);

    await evaluate("window.shortRequest = fetch('/slow?ms=40'); true");
    await sleep(70);
    assert.deepEqual(await evaluate('window.shortRequest.then(() => [AGAPLoading.activeRequests, AGAPLoading.isLoading])'), [0, false]);
    console.log('PASS short background request does not flicker cursor');

    await evaluate("window.slowRequest = fetch('/slow?ms=300'); true");
    await sleep(160);
    assert.deepEqual(await evaluate("[AGAPLoading.activeRequests, AGAPLoading.isLoading, getComputedStyle(document.getElementById('action')).cursor]"), [1, true, 'progress']);
    assert.deepEqual(await evaluate('window.slowRequest.then(() => [AGAPLoading.activeRequests, AGAPLoading.isLoading])'), [0, false]);
    console.log('PASS delayed GET request shows and clears progress cursor');

    await evaluate("window.parallel = Promise.all([fetch('/slow?ms=250'), fetch('/slow?ms=400')]); true");
    await sleep(290);
    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [1, true]);
    assert.deepEqual(await evaluate('window.parallel.then(() => [AGAPLoading.activeRequests, AGAPLoading.isLoading])'), [0, false]);
    console.log('PASS active request counter holds cursor until all work completes');

    await evaluate("window.mutation = fetch('/slow?ms=180', { method: 'POST' }); true");
    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [1, true]);
    await evaluate('window.mutation');
    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [0, false]);
    console.log('PASS mutations show cursor immediately');

    await evaluate("fetch('/fail', { method: 'POST' }).then(() => true)");
    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [0, false]);
    const aborted = await evaluate("(async () => { const controller = new AbortController(); const task = fetch('/hang', { signal: controller.signal }).catch(error => error.name); controller.abort(); return [await task, AGAPLoading.activeRequests, AGAPLoading.isLoading]; })()");
    assert.deepEqual(aborted, ['AbortError', 0, false]);
    console.log('PASS failed and aborted requests always restore cursor');

    await evaluate("window.silentRequest = fetch('/slow?ms=220', { agapLoading: false }); true");
    await sleep(160);
    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [0, false]);
    await evaluate('window.silentRequest');
    console.log('PASS explicit passive request remains silent');

    await evaluate("document.getElementById('prevented').requestSubmit()");
    await sleep(30);
    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [0, false]);
    const rejected = await evaluate("agapWithLoading(Promise.reject(new Error('expected')), { immediate: true }).catch(() => [AGAPLoading.activeRequests, AGAPLoading.isLoading])");
    assert.deepEqual(rejected, [0, false]);
    await evaluate("AGAPLoading.start({ immediate: true, timeout: 1000 })");
    await sleep(1100);
    assert.deepEqual(await evaluate('[AGAPLoading.activeRequests, AGAPLoading.isLoading]'), [0, false]);
    console.log('PASS prevented forms, rejected explicit work, and safety timeout do not stick');

    assert.deepEqual(browserErrors, []);
    console.log('PASS zero browser console errors');
}

main().then(() => console.log('Global loading browser checks passed.')).catch((error) => {
    console.error(error);
    process.exitCode = 1;
}).finally(async () => {
    ws?.close();
    chrome?.kill();
    server?.closeAllConnections();
    server?.close();
    await sleep(200);
    const resolved = path.resolve(profile);
    assert(resolved.startsWith(path.resolve(os.tmpdir()) + path.sep));
    try { fs.rmSync(resolved, { recursive: true, force: true, maxRetries: 8, retryDelay: 150 }); }
    catch (error) { console.warn('Chrome profile cleanup deferred:', error.code); }
});
