/* Run: node tests/test_clerk_complaint_details_browser.js
 * Verifies Lupon Clerk complaint-details.php UI in headless Chrome:
 * 1. Strict page-level loading-state interaction lock (zero mutations/tab switches while loading)
 * 2. Removal of standalone Summons & Service Log / Legacy Paanyaya Stage controls for Clerk
 * 3. Single consistent attempt cards with live Summons Server status updates on Paanyaya & Mediation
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

const dbName = 'agap_clerk_browser_test';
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

async function until(fn, label, timeout = 10000) {
    const start = Date.now();
    while (Date.now() - start < timeout) {
        if (await fn()) return;
        await sleep(50);
    }
    throw new Error('Timed out waiting for: ' + label);
}

let chrome, php, proxy, ws;
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'agap-clerk-browser-'));
const sessionDir = fs.mkdtempSync(path.join(os.tmpdir(), 'agap-clerk-sess-'));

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
        require 'backend/models/Resident.php';
        $db = (new Database())->connect();
        $roles = $db->query('SELECT role_name, role_id FROM roles')->fetchAll(PDO::FETCH_KEY_PAIR);
        $insU = $db->prepare("INSERT INTO users (first_name, last_name, username, email, password_hash, role_id, status) VALUES (?, ?, ?, ?, ?, ?, 'Active')");
        $pw = password_hash('TestPass123!', PASSWORD_DEFAULT);
        $insU->execute(['Clara', 'Clerk', 'clerk_browser_test', 'clerk_browser@agap.test', $pw, (int)$roles['Lupon Clerk']]);
        $clerkId = (int)$db->lastInsertId();
        $insU->execute(['Mateo', 'Server', 'server_browser_test', 'server_browser@agap.test', $pw, (int)$roles['Summons Server']]);
        $serverId = (int)$db->lastInsertId();

        $resModel = new Resident($db);
        $compRes = (int)$resModel->create(['first_name' => 'Michelle', 'last_name' => 'Bolds', 'contact_no' => '09171110001', 'address' => 'Purok 1, Tumana']);
        $respRes = (int)$resModel->create(['first_name' => 'Juan', 'last_name' => 'Aquino', 'contact_no' => '09172220002', 'address' => 'Purok 2, Tumana']);
        $catId = (int)$db->query('SELECT category_id FROM complaint_categories LIMIT 1')->fetchColumn();

        // Complaint A: Direct Formal Mediation with initial Pending/Assigned summons
        $db->prepare("INSERT INTO complaints (complaint_number, intake_reference, category_id, case_type, complaint_title, incident_date, incident_street, narrative, status, screening_decision, assigned_queue, bpso_status, submitted_by) VALUES ('11-04-2026', 'INT-2026-000014', ?, 'Civil', 'Direct Mediation Browser Test', CURDATE(), 'Mabini St', 'Boundary dispute test.', 'Mediation', 'Eligible', 'FORMAL_MEDIATION', 'Endorsed to LISO', ?)")->execute([$catId, $clerkId]);
        $cidMed = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO complaint_parties (complaint_id, resident_id, party_type) VALUES (?, ?, 'Complainant'), (?, ?, 'Respondent')")->execute([$cidMed, $compRes, $cidMed, $respRes]);
        $db->prepare("INSERT INTO cases (complaint_id, case_number, case_type, case_status, docket_date) VALUES (?, '11-04-2026', 'Civil', 'Mediation', CURDATE())")->execute([$cidMed]);
        $caseId = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO hearings (case_id, hearing_type, hearing_date, venue, status, mediation_attempt) VALUES (?, 'Mediation', DATE_ADD(NOW(), INTERVAL 2 DAY), 'Lupon Court Room', 'Scheduled', 1)")->execute([$caseId]);
        $hid = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO summon_deliveries (hearing_id, case_id, party_type, resident_id, form_type, attempt_number, delivery_status, served_by, served_by_user_id, recipient_name) VALUES (?, ?, 'Complainant', ?, 'KP Form 8', 1, 'Pending', ?, ?, 'Michelle Bolds'), (?, ?, 'Respondent', ?, 'KP Form 9', 1, 'Pending', ?, ?, 'Juan Aquino')")->execute([$hid, $caseId, $compRes, $serverId, $serverId, $hid, $caseId, $respRes, $serverId, $serverId]);
        $kp9TplId = (int)$db->query("SELECT template_id FROM document_templates WHERE template_name = 'KP Form 9' LIMIT 1")->fetchColumn();
        if (!$kp9TplId) {
            $db->exec("INSERT INTO document_templates (template_name, description) VALUES ('KP Form 9', 'Summons')");
            $kp9TplId = (int)$db->lastInsertId();
        }
        $db->prepare("INSERT INTO generated_documents (case_id, template_id, generated_by, file_path, service_status) VALUES (?, ?, ?, '', 'For Service')")->execute([$caseId, $kp9TplId, $clerkId]);

        // Complaint B: Prepared Paanyaya with Summons Server Delivered return
        $db->prepare("INSERT INTO complaints (complaint_number, intake_reference, category_id, case_type, complaint_title, incident_date, incident_street, narrative, status, screening_decision, assigned_queue, bpso_status, submitted_by) VALUES ('P-11-05-2026', 'INT-2026-000015', ?, 'Civil', 'Paanyaya Prep Browser Test', CURDATE(), 'Rizal St', 'Noise complaint test.', 'Pre-Docketed (Paanyaya)', 'Eligible', 'LUPON_PAANYAYA_PREP', 'Endorsed to LISO', ?)")->execute([$catId, $clerkId]);
        $cidPaa = (int)$db->lastInsertId();
        $db->prepare("INSERT INTO complaint_parties (complaint_id, resident_id, party_type) VALUES (?, ?, 'Complainant'), (?, ?, 'Respondent')")->execute([$cidPaa, $compRes, $cidPaa, $respRes]);
        $db->prepare("INSERT INTO paanyaya_preparations (complaint_id, appointment_at, venue, verified_parties, document_pdf, prepared_by, ready_by, ready_at, invitation_number) VALUES (?, DATE_ADD(NOW(), INTERVAL 3 DAY), 'Tanggapan ng Barangay Tumana', '[]', '%PDF-1.4', ?, ?, NOW(), 1)")->execute([$cidPaa, $clerkId, $clerkId]);
        $db->prepare("INSERT INTO paanyaya_service_attempts (complaint_id, appointment_at, document_version, assigned_to, released_by, invitation_number, outcome, recorded_at) SELECT ?, DATE_ADD(NOW(), INTERVAL 3 DAY), SHA2('%PDF-1.4', 256), ?, ?, 1, 'Delivered', NOW()")->execute([$cidPaa, $serverId, $clerkId]);

        ini_set('session.save_path', ${JSON.stringify(sessionDir)});
        $sid = 'clerk-br-' . bin2hex(random_bytes(4));
        session_id($sid);
        session_start();
        $_SESSION = [
            'user_id' => $clerkId,
            'role_id' => (int)$roles['Lupon Clerk'],
            'role_name' => 'Lupon Clerk',
            'username' => 'clerk_browser_test',
            'first_name' => 'Clara',
            'last_name' => 'Clerk',
            'csrf_token' => bin2hex(random_bytes(16))
        ];
        session_write_close();
        echo json_encode(['sid' => $sid, 'cidMed' => $cidMed, 'cidPaa' => $cidPaa, 'hid' => $hid, 'serverId' => $serverId]);
    `;
    const seeded = spawnSync(phpBin, ['-r', seedPhp], { cwd: root, env: dbEnv, encoding: 'utf8' });
    assert.equal(seeded.status, 0, seeded.stderr + seeded.stdout);
    const { sid, cidMed, cidPaa, hid, serverId } = JSON.parse(seeded.stdout.trim());

    const phpPort = await freePort();
    php = spawn(phpBin, ['-S', `127.0.0.1:${phpPort}`, '-d', `session.save_path=${sessionDir}`, '-t', root], { cwd: root, env: dbEnv, stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true });
    await until(async () => {
        try { return (await fetch(`http://127.0.0.1:${phpPort}/backend/api/health.php`)).ok; } catch { return false; }
    }, 'PHP server ready');

    let delayViewMs = 800;
    const mutationPosts = [];
    const serverErrors = [];
    const proxyPort = await freePort();
    proxy = http.createServer(async (req, res) => {
        const url = new URL(req.url, `http://127.0.0.1:${proxyPort}`);
        const chunks = [];
        for await (const c of req) chunks.push(c);
        const body = Buffer.concat(chunks);
        if (req.method === 'POST') mutationPosts.push(url.pathname);
        if (url.pathname === '/backend/api/complaints/view.php' && delayViewMs > 0) {
            await sleep(delayViewMs);
        }
        try {
            const upstream = await fetch(`http://127.0.0.1:${phpPort}${req.url}`, {
                method: req.method,
                headers: { ...req.headers, host: `127.0.0.1:${phpPort}` },
                body: ['GET', 'HEAD'].includes(req.method) ? undefined : body,
                redirect: 'manual'
            });
            if (upstream.status >= 500) serverErrors.push({ path: url.pathname, status: upstream.status });
            const outHeaders = {};
            upstream.headers.forEach((v, k) => {
                if (!['content-encoding', 'transfer-encoding', 'content-length'].includes(k.toLowerCase())) {
                    outHeaders[k] = v;
                }
            });
            res.writeHead(upstream.status, outHeaders);
            res.end(Buffer.from(await upstream.arrayBuffer()));
        } catch {
            if (!res.headersSent) res.writeHead(502);
            res.end();
        }
    });
    await new Promise((r) => proxy.listen(proxyPort, '127.0.0.1', r));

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
    ws.onmessage = (ev) => {
        const msg = JSON.parse(ev.data);
        if (msg.method === 'Runtime.exceptionThrown') {
            pageErrors.push(msg.params?.exceptionDetails?.text || 'Runtime exception');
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

    const base = `http://127.0.0.1:${proxyPort}`;

    // Phase 1: Loading-state guard during delayed hydration
    await cdp('Page.navigate', { url: `${base}/frontend/pages/complaints/complaint-details.php?id=${cidMed}&tab=paanyaya` });
    await until(async () => await evalJs(`Boolean(document.getElementById('cdUnifiedShell')) && typeof window.__agapComplaintHydrated === 'boolean'`), 'Shell mounted');

    const loadingState = await evalJs(`(() => {
        const shell = document.getElementById('cdUnifiedShell');
        const btnStage = document.getElementById('cdPrimaryStageBtn');
        const btnClose = document.getElementById('openPendingCloseBtn');
        const btnStatus = document.getElementById('statusTrackerButton');
        const btnRoute = document.getElementById('openRoutingOverrideBtn');
        const medTab = document.querySelector('.case-tab-item[data-tab="tab-mediation"]');
        const step3 = document.getElementById('cdStep3');

        const stateBefore = {
            isHydrating: shell.classList.contains('is-hydrating'),
            ariaBusy: shell.getAttribute('aria-busy'),
            hydrated: window.__agapComplaintHydrated,
            stageDisabled: btnStage?.disabled,
            closeDisabled: btnClose?.disabled,
            statusDisabled: btnStatus?.disabled,
            routeDisabled: btnRoute?.disabled,
            tabPointerEvents: medTab ? getComputedStyle(medTab).pointerEvents : null
        };

        // Rapid multi-control clicks while loading
        for (let i = 0; i < 3; i++) {
            btnStage?.click();
            btnClose?.click();
            btnStatus?.click();
            btnRoute?.click();
            medTab?.click();
            step3?.click();
        }

        const openModals = Array.from(document.querySelectorAll('.modal')).filter(m => {
            const d = getComputedStyle(m).display;
            return d === 'flex' || d === 'block';
        }).length;

        return {
            ...stateBefore,
            activePaneAfterRapidClicks: document.querySelector('.case-tab-pane.active')?.id,
            openModals
        };
    })()`);
    assert.equal(loadingState.isHydrating, true, 'is-hydrating active during load');
    assert.equal(loadingState.ariaBusy, 'true', 'aria-busy=true during load');
    assert.equal(loadingState.hydrated, false, 'hydrated=false during load');
    assert.equal(loadingState.stageDisabled, true, 'Primary stage button disabled during load');
    assert.equal(loadingState.closeDisabled, true, 'Pending Close button disabled during load');
    assert.equal(loadingState.statusDisabled, true, 'Status tracker button disabled during load');
    assert.equal(loadingState.routeDisabled, true, 'Queue/Routing button disabled during load');
    assert.equal(loadingState.tabPointerEvents, 'none', 'Tab pointer-events blocked during load');
    assert.equal(loadingState.activePaneAfterRapidClicks, 'tab-paanyaya', 'Rapid clicks do not switch tabs during load');
    assert.equal(loadingState.openModals, 0, 'Rapid clicks open zero modals during load');
    assert.equal(mutationPosts.length, 0, 'Rapid clicks trigger zero POST mutations');
    console.log('PASS Phase 1: Loading-state interaction guard blocked all rapid clicks and mutations');

    // Phase 2: Post-hydration cleanup on Direct Formal Mediation Paanyaya tab
    await until(async () => await evalJs(`window.__agapComplaintHydrated === true`), 'Hydration finished');
    const paanyayaDirect = await evalJs(`(() => {
        const shell = document.getElementById('cdUnifiedShell');
        const shellText = shell.innerText;
        const proofLinks = Array.from(document.querySelectorAll('#cdUnifiedShell a[href*="proof-service.php"], .modal a[href*="proof-service.php"]')).length;
        const officerButtons = Array.from(document.querySelectorAll('#btnContinueOfficerReturn, #btnHeaderProceedOfficerLog, #btnKpDocProceedOfficerLog, #btnPangkatOfficerReturnFull')).length;
        const legacyBtns = Array.from(shell.querySelectorAll('a, button')).filter(el => /Open Legacy Paanyaya Stage/i.test(el.textContent)).length;
        return {
            isHydrating: shell.classList.contains('is-hydrating'),
            ariaBusy: shell.getAttribute('aria-busy'),
            hasSummonsLogText: /Summons & Service Log/i.test(shellText),
            hasBuksanSummons: /Buksan ang Summons/i.test(shellText),
            proofLinks,
            officerButtons,
            legacyBtns,
            hasDirectNotice: /Direct Formal Mediation Docket/i.test(shellText)
        };
    })()`);
    assert.equal(paanyayaDirect.isHydrating, false);
    assert.equal(paanyayaDirect.ariaBusy, 'false');
    assert.equal(paanyayaDirect.hasSummonsLogText, false);
    assert.equal(paanyayaDirect.hasBuksanSummons, false);
    assert.equal(paanyayaDirect.proofLinks, 0);
    assert.equal(paanyayaDirect.officerButtons, 0);
    assert.equal(paanyayaDirect.legacyBtns, 0);
    assert.equal(paanyayaDirect.hasDirectNotice, true);
    console.log('PASS Phase 2: Clerk sees zero Summons & Service Log / Legacy Paanyaya Stage controls');

    // Phase 3: Mediation tab live Summons Server status + real-time update reflection
    delayViewMs = 0;
    await evalJs(`switchCaseTab('tab-mediation')`);
    await until(async () => await evalJs(`document.querySelectorAll('#mediationSessionsListContainer .session-card').length === 1`), 'Initial Mediation card rendered');

    const medBefore = await evalJs(`(() => {
        const cards = document.querySelectorAll('#mediationSessionsListContainer .session-card');
        const text = cards[0].innerText;
        return {
            count: cards.length,
            hasAssigned: /Assigned to Summons Server/i.test(text),
            hasServerName: /Mateo Server/i.test(text),
            hasRecordAttempt: /Record Attempt/i.test(text),
            proofLinks: document.querySelectorAll('#tab-mediation a[href*="proof-service.php"]').length
        };
    })()`);
    assert.equal(medBefore.count, 1);
    assert.equal(medBefore.hasAssigned, true);
    assert.equal(medBefore.hasServerName, true);
    assert.equal(medBefore.hasRecordAttempt, false);
    assert.equal(medBefore.proofLinks, 0);

    // Simulate Summons Server logging Served Personal in backend DB, then trigger live refresh
    const updateReturnPhp = `
        require 'backend/config/database.php';
        $db = (new Database())->connect();
        $db->prepare("UPDATE summon_deliveries SET delivery_status = 'Served Personal', service_method = 'Personal Service', served_at = NOW(), served_by = ?, served_by_user_id = ? WHERE hearing_id = ?")
           ->execute([${serverId}, ${serverId}, ${hid}]);
    `;
    const upd = spawnSync(phpBin, ['-r', updateReturnPhp], { cwd: root, env: dbEnv, encoding: 'utf8' });
    assert.equal(upd.status, 0, upd.stderr);

    await evalJs(`loadHearingSessions('Mediation')`);
    await until(async () => await evalJs(`/Served Personally/i.test(document.querySelector('#mediationSessionsListContainer .session-card')?.innerText || '')`), 'Live Summons update reflected');

    const medAfter = await evalJs(`(() => {
        const cards = document.querySelectorAll('#mediationSessionsListContainer .session-card');
        const text = cards[0].innerText;
        return {
            count: cards.length,
            hasServedPersonally: /Served Personally/i.test(text),
            hasDeliveredTime: /Delivered:/i.test(text),
            hasServerName: /Mateo Server/i.test(text)
        };
    })()`);
    assert.equal(medAfter.count, 1);
    assert.equal(medAfter.hasServedPersonally, true);
    assert.equal(medAfter.hasDeliveredTime, true);
    assert.equal(medAfter.hasServerName, true);
    console.log('PASS Phase 3: Mediation card renders once and reflects live Summons Server updates');

    // Phase 3B: Overview KP Form 9 reconciled status + zero Record/Return + tab bar fit + deduplicated locked toast + summons modal
    await evalJs(`switchCaseTab('tab-overview')`);
    await evalJs(`loadComplaintDetails()`);
    await until(async () => await evalJs(`window.__agapComplaintHydrated === true && /SERVED/i.test(document.getElementById('heroKpFormsList')?.innerText || '')`), 'Overview KP Form 9 status reconciled to SERVED');

    const overviewAudit = await evalJs(`(() => {
        const kpText = document.getElementById('heroKpFormsList')?.innerText || '';
        const recordReturnBtns = Array.from(document.querySelectorAll('#heroKpFormsList button, #heroKpFormsList a')).filter(el => /record\\s*\\/\\s*return/i.test(el.textContent)).length;
        const nav = document.querySelector('.cd-unified-shell .case-tabs-nav');
        const navRect = nav.getBoundingClientRect();
        const tabs = Array.from(nav.querySelectorAll('.case-tab-item'));
        const maxTabRight = Math.max(...tabs.map(t => t.getBoundingClientRect().right));

        // Rapidly click locked Conciliation tab 3 times
        const concTab = document.querySelector('.case-tab-item[data-tab="tab-conciliation"]');
        concTab?.click();
        concTab?.click();
        concTab?.click();
        const lockedToasts = Array.from(document.querySelectorAll('#agapToastContainer > *')).filter(el => /Stage Locked/i.test(el.textContent || '')).length;

        return {
            kpText,
            recordReturnBtns,
            navOverflowX: nav.scrollWidth > nav.clientWidth + 2,
            tabsClipped: maxTabRight > navRect.right + 2,
            lockedToasts
        };
    })()`);
    assert.equal(/KP Form 9[\s\S]*SERVED/i.test(overviewAudit.kpText), true, 'Overview KP Form 9 reconciles with Served Personal delivery. Text: ' + overviewAudit.kpText);
    assert.equal(overviewAudit.recordReturnBtns, 0, 'Clerk sees zero Record / Return buttons in Overview KP Forms');
    assert.equal(overviewAudit.navOverflowX, false, 'Tab bar does not overflow horizontally at 1366x900');
    assert.equal(overviewAudit.tabsClipped, false, 'All 5 stage tabs fit inside nav bar without clipping');
    assert(overviewAudit.lockedToasts <= 1, 'Repeated locked-tab clicks do not stack duplicate toasts: ' + overviewAudit.lockedToasts);

    // Summons Preview Modal: dialog semantics, layout, and Escape-key close
    await evalJs(`openSummonsPreviewModal(window.currentCaseId || window.complaintData?.case_id)`);
    await until(async () => await evalJs(`document.getElementById('summonsPreviewModal')?.style.display === 'flex' && document.getElementById('summonsPreviewLoading')?.style.display === 'none'`), 'Summons modal finished loading');
    const modalAudit = await evalJs(`(() => {
        const m = document.getElementById('summonsPreviewModal');
        const grid = document.getElementById('summonsPreviewGrid');
        const gRect = grid ? grid.getBoundingClientRect() : { height: 0 };
        return {
            role: m.getAttribute('role'),
            ariaModal: m.getAttribute('aria-modal'),
            labelledBy: m.getAttribute('aria-labelledby'),
            gridDisplay: grid ? getComputedStyle(grid).display : 'none',
            gridHeight: gRect.height
        };
    })()`);
    assert.equal(modalAudit.role, 'dialog');
    assert.equal(modalAudit.ariaModal, 'true');
    assert.equal(modalAudit.labelledBy, 'summonsPreviewModalTitle');
    if (modalAudit.gridDisplay === 'grid') {
        assert(modalAudit.gridHeight > 250, 'Summons dual preview grid fills vertical body cleanly');
    }
    await cdp('Input.dispatchKeyEvent', { type: 'keyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27, nativeVirtualKeyCode: 27 });
    await until(async () => await evalJs(`document.getElementById('summonsPreviewModal')?.style.display === 'none'`), 'Summons modal closed on Escape');
    console.log('PASS Phase 3B: Overview KP9 synced, zero Record/Return, tab bar unclipped, deduplicated toast, modal dialog + Escape verified');

    // Phase 4: Prepared Paanyaya tab status + attempt cap
    await cdp('Page.navigate', { url: `${base}/frontend/pages/complaints/complaint-details.php?id=${cidPaa}&tab=paanyaya` });
    await until(async () => await evalJs(`window.__agapComplaintHydrated === true`), 'Prepared Paanyaya hydrated');

    const paaPrep = await evalJs(`(() => {
        const subtabs = document.querySelectorAll('.cd-p-subtab').length;
        const cards = document.querySelectorAll('#paanyaya-invitation-1 .cd-p-party-card').length;
        const txt = document.getElementById('paanyaya-preparation')?.innerText || '';
        const proofLinks = document.querySelectorAll('#cdUnifiedShell a[href*="proof-service.php"]').length;
        const compLinkText = document.querySelector('#paanyaya-invitation-1 .cd-p-party-card a')?.textContent?.trim() || '';
        return {
            subtabs,
            cards,
            hasDelivered: /Naihatid at Natanggap/i.test(txt),
            hasServerName: /Mateo Server/i.test(txt),
            hasTimestamp: /Huling Update:/i.test(txt),
            proofLinks,
            compLinkText
        };
    })()`);
    assert(paaPrep.subtabs <= 2);
    assert.equal(paaPrep.cards, 2);
    assert.equal(paaPrep.hasDelivered, true);
    assert.equal(paaPrep.hasServerName, true);
    assert.equal(paaPrep.hasTimestamp, true);
    assert.equal(paaPrep.proofLinks, 0);
    assert.equal(/Tingnan ang Patunay/i.test(paaPrep.compLinkText), false, 'Complainant PDF link does not claim proof when linking to PDF');
    console.log('PASS Phase 4: Prepared Paanyaya enforces max attempts, embeds live status, and labels PDF link accurately');

    // Phase 5: Missing complaint ID (?id=999999) shows non-silent flash notice after redirect
    await cdp('Page.navigate', { url: `${base}/frontend/pages/complaints/complaint-details.php?id=999999` });
    await until(async () => await evalJs(`/clerk-dashboard\\.php/i.test(location.pathname) && /Complaint Not Found/i.test(document.body?.innerText || '')`), 'Missing complaint shows Complaint Not Found notice');
    console.log('PASS Phase 5: Missing complaint redirect displays user-facing notice');

    // Phase 6: Settings page renders 2-column grid side-by-side at 1366x900
    await cdp('Page.navigate', { url: `${base}/frontend/pages/settings/index.php` });
    await until(async () => await evalJs(`Boolean(document.querySelector('.settings-nav-card') && document.querySelector('.settings-content-column'))`), 'Settings layout mounted');
    const settingsAudit = await evalJs(`(() => {
        const nav = document.querySelector('.settings-nav-card').getBoundingClientRect();
        const content = document.querySelector('.settings-content-column').getBoundingClientRect();
        return { navRight: nav.right, contentLeft: content.left, navTop: nav.top, contentTop: content.top };
    })()`);
    assert(settingsAudit.navRight < settingsAudit.contentLeft, `Settings columns side-by-side (navRight=${settingsAudit.navRight} < contentLeft=${settingsAudit.contentLeft})`);
    assert(Math.abs(settingsAudit.navTop - settingsAudit.contentTop) < 20, 'Settings columns top-aligned');
    console.log('PASS Phase 6: Settings 2-column grid renders side-by-side at 1366x900');

    // Phase 7: Operations sidebar omits Summons & Service Log for Clerk & direct proof-service.php URL is blocked
    const sidebarAudit = await evalJs(`(() => {
        const opsGroup = document.querySelector('#appSidebar details[data-nav-group="operations"]');
        const opsText = opsGroup ? opsGroup.textContent : '';
        const proofLinks = document.querySelectorAll('#appSidebar a[href*="proof-service.php"]').length;
        return {
            hasOpsGroup: Boolean(opsGroup),
            hasLtia: /LTIA/i.test(opsText),
            hasSummonsLog: /Summons\\s*&\\s*Service\\s*Log|Proof\\s*of\\s*service/i.test(opsText),
            proofLinks
        };
    })()`);
    assert.equal(sidebarAudit.hasOpsGroup, true);
    assert.equal(sidebarAudit.hasLtia, true);
    assert.equal(sidebarAudit.hasSummonsLog, false, 'Sidebar Operations omits Summons & Service Log for Lupon Clerk');
    assert.equal(sidebarAudit.proofLinks, 0, 'Sidebar has zero proof-service.php links for Lupon Clerk');

    await cdp('Page.navigate', { url: `${base}/frontend/pages/gps/proof-service.php` });
    await until(async () => await evalJs(`/clerk-dashboard\\.php/i.test(location.pathname) && /Access Restricted/i.test(document.body?.innerText || '')`), 'Direct proof-service.php redirects Lupon Clerk with Access Restricted notice');
    console.log('PASS Phase 7: Sidebar Operations cleanup and direct proof-service.php block verified');

    // Phase 8: Cases & assignments omitted for Clerk; case-list.php redirects to complaint-list.php?status=Ongoing Docket with Mediation timer badge
    const caseMgmtAudit = await evalJs(`(() => {
        const cmGroup = document.querySelector('#appSidebar details[data-nav-group="case-management"]');
        const cmText = cmGroup ? cmGroup.textContent : '';
        const caseLinks = document.querySelectorAll('#appSidebar a[href*="case-list.php"]').length;
        return {
            hasCmGroup: Boolean(cmGroup),
            hasComplaints: /Complaints\\s*&\\s*Paanyaya/i.test(cmText),
            hasCasesAndAssignments: /Cases\\s*and\\s*assignments/i.test(cmText),
            caseLinks
        };
    })()`);
    assert.equal(caseMgmtAudit.hasCmGroup, true);
    assert.equal(caseMgmtAudit.hasComplaints, true);
    assert.equal(caseMgmtAudit.hasCasesAndAssignments, false, 'Sidebar Case management omits Cases and assignments for Lupon Clerk');
    assert.equal(caseMgmtAudit.caseLinks, 0, 'Sidebar has zero case-list.php links for Lupon Clerk');

    await cdp('Page.navigate', { url: `${base}/frontend/pages/cases/case-list.php` });
    await until(async () => await evalJs(`/complaint-list\\.php/i.test(location.pathname) && document.querySelectorAll('#complaintTable tr .agap-rec-id-text').length === 1`), 'case-list.php redirects Clerk to Ongoing Docket on complaint-list.php');
    const ongoingAudit = await evalJs(`(() => {
        const activeTab = document.querySelector('.complaints-nav-tabs .nav-tab-btn.active')?.dataset?.tabStatus || '';
        const tableText = document.getElementById('complaintTable')?.innerText || '';
        const timerBadge = document.querySelector('#complaintTable .badge-timer')?.textContent?.trim() || '';
        const navWrap = document.querySelector('.complaints-nav-tabs');
        const navOverflow = navWrap ? (navWrap.scrollWidth > navWrap.clientWidth + 4) : false;
        return {
            search: location.search,
            activeTab,
            tableText,
            timerBadge,
            navOverflow
        };
    })()`);
    assert.equal(ongoingAudit.activeTab, 'Ongoing Docket', 'Ongoing Docket tab active after case-list.php redirect');
    assert(/11-04-2026/.test(ongoingAudit.tableText), 'Ongoing Docket shows active Mediation case');
    assert.equal(/P-11-05-2026/.test(ongoingAudit.tableText), false, 'Ongoing Docket excludes pre-docket Paanyaya complaints');
    assert(ongoingAudit.timerBadge.length > 0, 'Complaint list Mediation row shows 15-day Mediation timer badge');
    console.log('PASS Phase 8: Cases & assignments removed for Clerk; Ongoing Docket tab & Mediation timer badge verified');

    assert.equal(pageErrors.length, 0, 'Uncaught JS errors: ' + JSON.stringify(pageErrors));
    assert.equal(serverErrors.length, 0, 'HTTP 5xx errors: ' + JSON.stringify(serverErrors));
    console.log('ALL BROWSER-LEVEL CLERK TESTS PASSED (0 JS errors, 0 HTTP 5xx).');
}

main().catch((err) => {
    console.error(err);
    process.exitCode = 1;
}).finally(async () => {
    try { ws?.close(); } catch {}
    try { proxy?.close(); } catch {}
    try { php?.kill(); } catch {}
    try { chrome?.kill(); } catch {}
    spawnSync(mysqlBin, ['-h', '127.0.0.1', '-P', '3306', '-u', 'root', '-e', `DROP DATABASE IF EXISTS ${dbName};`], { stdio: 'ignore' });
    try { fs.rmSync(profile, { recursive: true, force: true }); } catch {}
    try { fs.rmSync(sessionDir, { recursive: true, force: true }); } catch {}
});
