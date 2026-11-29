/* Run: node tests/test_connectivity_browser.js. Requires local Chrome and PHP.
 * Uses Chrome DevTools Protocol offline emulation against isolated HTTP fixtures.
 * No AGAP accounts, database writes, or production endpoints are involved.
 */
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const os = require('node:os');
const { spawn, spawnSync } = require('node:child_process');
const root = path.resolve(__dirname, '..');
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
const browserPath = process.env.CHROME_BINARY || ['C:/Program Files/Google/Chrome/Application/chrome.exe', '/usr/bin/google-chrome', '/usr/bin/chromium'].find(fs.existsSync);
assert(browserPath, 'Set CHROME_BINARY to a local Chrome/Chromium executable.');
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'agap-connectivity-'));
let chrome, php, server, ws, healthUnavailable = false, dropNative = true;
const pending = new Map();
let sequence = 0;
const saves = new Map();
const nativeAttempts = [];
let actionRequests = 0;
async function freePort() { const s = http.createServer(); await new Promise(r => s.listen(0, '127.0.0.1', r)); const port = s.address().port; await new Promise(r => s.close(r)); return port; }
async function until(test, label, timeout = 5000) { const start = Date.now(); while (Date.now() - start < timeout) { if (await test()) return; await sleep(40); } throw Error('Timed out: ' + label); }
function cdp(method, params = {}) { return new Promise((resolve, reject) => { const id = ++sequence; const timer = setTimeout(() => { pending.delete(id); reject(Error('CDP timeout: ' + method)); }, 12000); pending.set(id, { resolve: result => { clearTimeout(timer); resolve(result); }, reject }); ws.send(JSON.stringify({ id, method, params })); }); }
async function evaluate(expression) { const result = await cdp('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true, userGesture: true }); if (result.exceptionDetails) throw Error(JSON.stringify(result.exceptionDetails)); return result.result.value; }
async function offline(value) { await cdp('Network.emulateNetworkConditions', { offline: value, latency: 0, downloadThroughput: -1, uploadThroughput: -1 }); }
const harness = `<main style="padding:24px"><h1>Connectivity verification</h1>
<form id="actionForm"><input name="details" id="details" value="Keep these details"><textarea name="notes">Keep these notes</textarea><input id="attachment" type="file"><button id="save" type="submit">Save details</button><button disabled type="button" id="restricted">Restricted action</button></form>
<div class="modal-overlay" style="position:fixed;inset:150px 20px auto;background:white;border:1px solid #ccc;padding:20px"><button id="modalAction" type="button">Confirm modal action</button><input id="modalInput" value="Keep modal input"></div>
<form id="nativeForm" method="post" action="/__connectivity/native"><input name="response" value="Keep native response"><input type="hidden" name="csrf_token" value="resident-original-token"><button type="submit" id="nativeSave" name="decision" value="confirm">Send native response</button></form>
<div id="loader"></div></main>
<script>
window.results=[]; window.notices=[]; window.agapNotify=(...args)=>notices.push(args);
window.mode='ok'; window.deadline=30000;
const form=document.getElementById('actionForm');
form.addEventListener('submit',async e=>{e.preventDefault();const b=document.getElementById('save');b.disabled=true;b.innerHTML='<span class="spinner">Saving...</span>';try{const r=await fetch('/__connectivity/action?mode='+window.mode,{method:'POST',body:new FormData(form),agapTimeoutMs:window.deadline});results.push(await r.json());b.disabled=false;b.textContent='Save details';}catch(error){results.push({error:error.name,message:error.message});}});
document.getElementById('modalAction').onclick=async function(){this.disabled=true;this.textContent='Working...';try{await fetch('/__connectivity/hang',{agapTimeoutMs:100});}catch(error){results.push({error:error.name});}};
const data=new DataTransfer();data.items.add(new File(['proof'],'proof.txt',{type:'text/plain',lastModified:1}));document.getElementById('attachment').files=data.files;
</script></body></html>`;
const portalHtml = new Map();
function renderPortal(role) {
    if (portalHtml.has(role)) return portalHtml.get(role);
    const resident = role === 'Resident';
    const code = resident
        ? `echo '<!doctype html><html lang="en"><head>'; include 'frontend/layouts/connectivity.php'; echo '</head><body>';`
        : `session_start(); $_SESSION=['role_id'=>${({ Admin: 1, Staff: 2, BPSO: 5, Server: 4, Lupon: 3 })[role]},'role_name'=>'${role}']; include 'frontend/layouts/header.php';`;
    const rendered = spawnSync(process.env.PHP_BINARY || 'php', ['-r', code], { cwd: root, encoding: 'utf8' });
    assert.equal(rendered.status, 0, rendered.stderr);
    assert(!rendered.stderr.trim(), rendered.stderr);
    const html = rendered.stdout.replace(/<(?:script|link)\b[^>]*(?:src|href)="https:[^"]*"[^>]*>(?:<\/script>)?/g, '') + harness;
    portalHtml.set(role, html);
    return html;
}
async function main() {
    const phpPort = await freePort();
    php = spawn(process.env.PHP_BINARY || 'php', ['-S', `127.0.0.1:${phpPort}`, 'tests/fixtures/connectivity.php'], { cwd: root, env: { ...process.env, AGAP_CONNECTIVITY_TEST: '1' }, stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true });
    let phpErrors = ''; php.stderr.on('data', chunk => { phpErrors += chunk; });
    await until(async () => { try { return (await fetch(`http://127.0.0.1:${phpPort}/__connectivity/count`)).ok; } catch { return false; } }, 'PHP fixture startup');
    const health = await fetch(`http://127.0.0.1:${phpPort}/backend/api/health.php`);
    assert.deepEqual(await health.json(), { service: 'agap', status: 'ok' });
    assert.equal(health.headers.get('Set-Cookie'), null);
    assert.match(health.headers.get('Cache-Control'), /no-store/);
    assert.equal((await fetch(`http://127.0.0.1:${phpPort}/backend/api/health.php`, { method: 'POST' })).status, 405);
    console.log('PASS real health endpoint is session-free, uncached and read-only');
    server = http.createServer(async (req, res) => {
        const url = new URL(req.url, 'http://localhost');
        if (url.pathname.endsWith('/connectivity-test.php')) { res.setHeader('Content-Type', 'text/html'); res.end(renderPortal(url.searchParams.get('role') || 'Admin')); return; }
        if (url.pathname === '/backend/api/health.php') { res.setHeader('Content-Type', 'application/json'); res.statusCode = healthUnavailable ? 503 : 200; res.end(JSON.stringify(healthUnavailable ? { status: 'down' } : { status: 'ok', service: 'agap' })); return; }
        if (url.pathname === '/__connectivity/hang') return;
        if (url.pathname === '/__connectivity/stall') { res.writeHead(200, { 'Content-Type': 'application/json' }); res.write('{'); return; }
        if (url.pathname === '/__connectivity/native' || url.pathname === '/__connectivity/count') {
            const chunks = []; for await (const chunk of req) chunks.push(chunk);
            if (req.method === 'POST') nativeAttempts.push({ key: req.headers['x-agap-idempotency-key'], navigation: req.headers['x-agap-navigation'], body: Buffer.concat(chunks).toString(), cookie: req.headers.cookie });
            const upstream = await fetch(`http://127.0.0.1:${phpPort}${req.url}`, { method: req.method, headers: { ...req.headers, host: `127.0.0.1:${phpPort}` }, body: req.method === 'POST' ? Buffer.concat(chunks) : undefined, redirect: 'manual' });
            if (req.method === 'POST') Object.assign(nativeAttempts.at(-1), { status: upstream.status, headers: Object.fromEntries(upstream.headers) });
            if (req.method === 'POST' && dropNative) { dropNative = false; res.writeHead(200, { 'Content-Type': 'text/html', 'Content-Length': '1000' }); res.write('Interrupted'); setImmediate(() => res.destroy()); return; }
            res.writeHead(upstream.status, Object.fromEntries(upstream.headers)); res.end(Buffer.from(await upstream.arrayBuffer())); return;
        }
        if (url.pathname === '/__connectivity/result') { res.end('<!doctype html><h1 id="confirmed">Native action saved</h1>'); return; }
        if (url.pathname === '/__connectivity/action') {
            for await (const _ of req) {} // Wait for the full upload.
            actionRequests++;
            const key = req.headers['x-agap-idempotency-key'];
            const first = !saves.has(key); if (first) saves.set(key, 1);
            if (url.searchParams.get('mode') === 'drop' && first) { res.writeHead(200, { 'Content-Type': 'application/json', 'Content-Length': '1000' }); res.write('{'); setImmediate(() => res.destroy()); return; }
            const respond = () => { res.setHeader('Content-Type', 'application/json'); res.end(JSON.stringify({ success: true, key, replay: !first })); };
            if (url.searchParams.get('mode') === 'slow') setTimeout(respond, 500); else respond();
            return;
        }
        const local = path.resolve(root, '.' + url.pathname);
        if (local.startsWith(root + path.sep) && /\.(js|css|jpg)$/.test(local) && fs.existsSync(local)) { res.setHeader('Content-Type', local.endsWith('.js') ? 'application/javascript' : local.endsWith('.css') ? 'text/css' : 'image/jpeg'); res.end(fs.readFileSync(local)); return; }
        res.writeHead(404); res.end('Not found');
    });
    await new Promise(r => server.listen(0, '127.0.0.1', r));
    const origin = `http://127.0.0.1:${server.address().port}`;
    const debugPort = await freePort();
    chrome = spawn(browserPath, ['--headless=new', '--disable-gpu', '--no-first-run', '--no-default-browser-check', `--remote-debugging-port=${debugPort}`, `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore', windowsHide: true });
    let target;
    await until(async () => { try { target = (await (await fetch(`http://127.0.0.1:${debugPort}/json/list`)).json()).find(t => t.type === 'page'); return Boolean(target); } catch { return false; } }, 'Chrome startup');
    ws = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject; });
    ws.onmessage = event => { const msg = JSON.parse(event.data); const item = pending.get(msg.id); if (item) { pending.delete(msg.id); msg.error ? item.reject(Error(JSON.stringify(msg.error))) : item.resolve(msg.result); } };
    await cdp('Page.enable'); await cdp('Network.enable');
    async function portal(role = 'Admin') { await offline(false); const url = `${origin}/frontend/pages/${role === 'Resident' ? 'resident' : 'dashboard'}/connectivity-test.php?role=${role}`; await cdp('Page.navigate', { url }); await until(() => evaluate(`location.href===${JSON.stringify(url)} && document.readyState==='complete' && Boolean(window.agapConnectivity && document.getElementById('save') && agapConnectivity.state==='online')`), role + ' ready'); }
    async function ready() { await offline(false); await evaluate('agapConnectivity.checkNow()'); await until(() => evaluate("agapConnectivity.state==='online'"), 'reconnected'); }
    for (const role of ['Admin', 'Staff', 'BPSO', 'Server', 'Lupon', 'Resident']) {
        await portal(role); await offline(true);
        await until(() => evaluate("agapConnectivity.state==='offline' && !document.getElementById('agapConnectionBanner').hidden"), role + ' offline banner');
        const before = actionRequests;
        await evaluate("document.getElementById('save').click()");
        assert.equal(actionRequests, before, 'Offline submit must not reach server');
        assert.deepEqual(await evaluate("[document.getElementById('details').value,document.getElementById('attachment').files[0].name,document.getElementById('save').disabled,document.getElementById('restricted').disabled]"), ['Keep these details', 'proof.txt', false, true]);
        await ready();
        assert.equal(await evaluate("document.getElementById('agapConnectionBanner').dataset.state"), 'restored');
        if (role === 'Resident') {
            assert.equal(await evaluate("document.getElementById('nativeForm').addEventListener('submit',e=>e.preventDefault(),{once:true});document.getElementById('nativeForm').requestSubmit();document.querySelector('#nativeForm input[name=csrf_token]').value"), 'resident-original-token');
        }
        console.log('PASS portal offline/restore and form preservation: ' + role);
    }
    await portal();
    await evaluate("window.mode='drop'; document.getElementById('save').click()");
    await until(() => evaluate("results.length===1 && !document.getElementById('save').disabled"), 'mid-request reset');
    assert.match(await evaluate('results[0].message') || JSON.stringify({ results: await evaluate('results'), requests: actionRequests, keys: [...saves.keys()] }), /may have received/);
    await ready(); await evaluate("document.getElementById('save').click()");
    await until(() => evaluate('results.length===2'), 'safe retry');
    assert.equal(await evaluate('results[1].replay'), true);
    assert.equal(await evaluate("document.getElementById('save').textContent"), 'Save details');
    console.log('PASS response lost after commit: retry keeps idempotency key');
    await evaluate("document.getElementById('modalAction').click()");
    await until(() => evaluate("!document.getElementById('modalAction').disabled && results.length===3"), 'modal timeout recovery');
    assert.equal(await evaluate('results[2].error'), 'TimeoutError');
    assert.equal(await evaluate("document.getElementById('modalInput').value"), 'Keep modal input');
    const stalled = await evaluate("fetch('/__connectivity/stall',{agapTimeoutMs:100}).then(()=>false,e=>e.name)");
    assert.equal(stalled, 'TimeoutError');
    console.log('PASS request/header and response-body deadlines; modal controls restored');
    const cancelled = await evaluate("(async()=>{const c=new AbortController();const p=fetch('/__connectivity/hang',{signal:c.signal});c.abort();try{await p;}catch(e){return [e.name,agapConnectivity.state];}})()");
    assert.deepEqual(cancelled, ['AbortError', 'online']);
    const duplicateBefore = actionRequests;
    const duplicate = await evaluate("Promise.all([fetch('/__connectivity/action?mode=slow',{method:'POST',body:'same'}),fetch('/__connectivity/action?mode=slow',{method:'POST',body:'same'})]).then(rs=>rs.map(r=>r.status))");
    assert.deepEqual(duplicate.sort(), [200, 409]); assert.equal(actionRequests - duplicateBefore, 1);
    console.log('PASS caller cancellation stays quiet and concurrent duplicates are blocked');
    const requestInput = await evaluate("fetch(new Request(location.origin+'/__connectivity/action',{method:'POST',body:'request-body'})).then(r=>r.json()).then(r=>r.success)");
    assert.equal(requestInput, true);
    await evaluate("fetch('http://127.0.0.1:9/unreachable').catch(()=>{}).then(()=>agapConnectivity.checkNow())");
    assert.equal(await evaluate('agapConnectivity.state'), 'online');
    console.log('PASS Request objects work and third-party failure does not mark AGAP offline');
    healthUnavailable = true; await evaluate('agapConnectivity.checkNow()');
    assert.deepEqual(await evaluate('[navigator.onLine,agapConnectivity.state]'), [true, 'unreachable']);
    assert.equal(await evaluate("document.getElementById('agapConnectionBanner').hidden"), false);
    healthUnavailable = false; await ready();
    console.log('PASS active health check detects server loss while Wi-Fi remains online');
    await evaluate("window.mode='slow';document.getElementById('save').click()");
    await sleep(80); await offline(true);
    await until(() => evaluate("!document.getElementById('save').disabled"), 'offline during active request');
    assert.equal(await evaluate("document.getElementById('details').value"), 'Keep these details');
    await cdp('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
    assert.equal(await evaluate("document.getElementById('actionForm').getBoundingClientRect().top >= document.getElementById('agapConnectionBanner').getBoundingClientRect().bottom"), true);
    fs.mkdirSync(path.join(root, 'output'), { recursive: true });
    const shot = await cdp('Page.captureScreenshot', { format: 'png' });
    fs.writeFileSync(path.join(root, 'output/connectivity-offline.png'), Buffer.from(shot.data, 'base64'));
    await ready();
    console.log('PASS browser offline event aborts in-flight actions and mobile banner reserves space');
    const xhrResult = await evaluate("new Promise(resolve=>{const x=new XMLHttpRequest();x.open('GET','/__connectivity/hang');x.timeout=100;const events=[];x.ontimeout=()=>events.push('timeout');x.onloadend=()=>resolve(events.concat('loadend'));x.send();})");
    assert.deepEqual(xhrResult, ['timeout', 'loadend']);
    await offline(true);
    const xhrOffline = await evaluate("new Promise(resolve=>{const x=new XMLHttpRequest();x.open('POST','/__connectivity/action');const events=[];x.onerror=()=>events.push('error');x.onloadend=()=>resolve(events.concat('loadend'));x.send('offline');})");
    assert.deepEqual(xhrOffline, ['error', 'loadend']);
    await ready();
    console.log('PASS XHR timeout and offline error/loadend lifecycle');
    await evaluate("document.getElementById('loader').innerHTML='<div class=agap-skeleton>Loading...</div>';fetch('/__connectivity/stall',{agapTimeoutMs:100}).catch(()=>{})");
    await until(() => evaluate("document.querySelector('#loader .agap-network-feedback')!==null"), 'page loader fallback');
    console.log('PASS abandoned page skeletons exit their loading state');
    // Establish the cookie before deliberately losing a committed native response.
    await evaluate("fetch('/__connectivity/count').then(r=>r.json())");
    await evaluate("document.getElementById('nativeSave').click()");
    await until(() => evaluate("document.querySelector('#nativeForm .agap-network-feedback')!==null && !document.getElementById('nativeSave').disabled"), 'native failure restores form');
    assert.equal(await evaluate("document.querySelector('#nativeForm input[name=response]').value"), 'Keep native response');
    await ready();
    await evaluate("document.getElementById('nativeSave').click()");
    await until(() => evaluate("Boolean(document.getElementById('confirmed'))"), 'native retry navigation');
    const nativeCount = await evaluate("fetch('/__connectivity/count').then(r=>r.json())");
    assert.equal(nativeCount.saves, 1, JSON.stringify({ nativeCount, nativeAttempts }));
    assert.equal(nativeCount.flash, 'Saved once');
    const history = await cdp('Page.getNavigationHistory');
    await cdp('Page.navigateToHistoryEntry', { entryId: history.entries[history.currentIndex - 1].id });
    await until(() => evaluate("Boolean(document.getElementById('nativeSave') && !document.getElementById('nativeSave').disabled)"), 'back navigation restores native controls');
    assert(!/PHP (Warning|Fatal error|Parse error)/.test(phpErrors), phpErrors);
    console.log('PASS actual PHP guarded navigation replays lost redirect without duplicate saves or consumed flash');
    for (const file of ['frontend/pages/resident/dashboard.php', 'frontend/pages/resident/complaint.php', 'frontend/pages/resident/login.php', 'frontend/pages/resident/register.php', 'frontend/pages/resident/verify-email.php', 'frontend/pages/landing/index.php', 'frontend/pages/landing/anonymous-concern.php', 'frontend/layouts/header.php']) {
        assert(fs.readFileSync(path.join(root, file), 'utf8').includes("/connectivity.php'"), 'Missing global include: ' + file);
    }
    console.log('PASS all standalone and shared portal layouts include the guard');
}
main().then(() => console.log('Connectivity browser checks passed.')).catch(error => { console.error(error); process.exitCode = 1; }).finally(async () => {
    ws?.close(); chrome?.kill(); php?.kill();
    server?.closeAllConnections(); server?.close();
    await sleep(300);
    // Chrome helpers can briefly retain locks after the parent exits on Windows.
    const resolvedProfile = path.resolve(profile);
    assert(resolvedProfile.startsWith(path.resolve(os.tmpdir()) + path.sep) && path.basename(resolvedProfile).startsWith('agap-connectivity-'));
    try { fs.rmSync(resolvedProfile, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 }); }
    catch (error) { console.warn('Chrome profile cleanup deferred:', error.code); }
});
