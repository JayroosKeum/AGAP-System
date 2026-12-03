<?php

declare(strict_types=1);

require_once '../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

require_once '../../../backend/config/database.php';
require_once '../../../backend/middleware/rbac.php';
require_once '../../../backend/services/SecretaryDashboardService.php';
require_once '../../../backend/services/PiiCryptoService.php';

$db = (new Database())->connect();
if (!isset($_SESSION['user_id']) || !agapHasRole(['Barangay Secretary', 'Secretary', 'Administrator', 'Super Administrator'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$officerName = trim((string) ($_SESSION['full_name'] ?? ''));
if ($officerName === '' && !empty($_SESSION['user_id'])) {
    try {
        $uStmt = $db->prepare('SELECT first_name, middle_name, last_name, username FROM users WHERE user_id = ? LIMIT 1');
        $uStmt->execute([(int) $_SESSION['user_id']]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $uRow = PiiCryptoService::decryptPayload($uRow);
            $mid = trim((string) ($uRow['middle_name'] ?? ''));
            $midInitial = $mid !== '' ? mb_substr(rtrim($mid, '.'), 0, 1) . '.' : '';
            $officerName = trim(implode(' ', array_filter([
                $uRow['first_name'] ?? '',
                $midInitial,
                ($uRow['last_name'] ?? '') !== '-' ? ($uRow['last_name'] ?? '') : '',
            ])));
        }
    } catch (Throwable $e) {
        $officerName = '';
    }
}
if ($officerName === '') {
    $officerName = 'Barangay Secretary';
}

$overview = SecretaryDashboardService::getOverviewData($db, 150);
$kpis = $overview['kpis'];
$items = $overview['items'];
$puroks = $overview['puroks'];

$pageTitle = 'Secretary Dashboard';
include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<style>
    .sec-light-canvas { background: #f8fafc; }
    .sec-shell {
        width: 100%;
        max-width: 1440px;
        margin: 0 auto;
        padding: 20px clamp(14px, 2.2vw, 30px) 44px;
        box-sizing: border-box;
    }
    .sec-shell-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 16px;
        padding: 22px 26px;
        box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
    }
    .sec-top-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 16px;
        flex-wrap: wrap;
        margin-bottom: 18px;
    }
    .sec-top-header h1 {
        margin: 0;
        font-size: 1.42rem;
        font-weight: 800;
        color: #0f172a;
        letter-spacing: -0.02em;
    }
    .sec-top-header p {
        margin: 4px 0 0;
        font-size: 0.86rem;
        color: #64748b;
    }
    .sec-primary-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 9px 16px;
        border-radius: 9px;
        background: #2563eb;
        border: 1px solid #1d4ed8;
        color: #ffffff;
        font-size: 0.84rem;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
        box-shadow: 0 2px 6px rgba(37, 99, 235, 0.18);
        transition: background-color 0.15s ease, transform 0.14s ease;
    }
    .sec-primary-btn:hover { background: #1d4ed8; color: #ffffff; transform: translateY(-1px); }
    .sec-secondary-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 8px 13px;
        border-radius: 9px;
        background: #ffffff;
        border: 1px solid #cbd5e1;
        color: #0f172a;
        font-size: 0.82rem;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
        transition: background-color 0.15s ease, border-color 0.15s ease;
    }
    .sec-secondary-btn:hover { background: #f1f5f9; border-color: #94a3b8; color: #0f172a; }
    .sec-overview-grid {
        display: grid;
        grid-template-columns: minmax(0, 2.25fr) minmax(260px, 1fr);
        gap: 16px;
        margin-bottom: 18px;
    }
    .sec-subcard {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 18px 20px;
    }
    .sec-subcard-head {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 12px;
        margin-bottom: 14px;
    }
    .sec-subcard-head h2 { margin: 0; font-size: 1.02rem; font-weight: 800; color: #0f172a; }
    .sec-subcard-head p { margin: 3px 0 0; font-size: 0.81rem; color: #64748b; }
    .sec-total-num { font-size: 1.65rem; font-weight: 800; color: #0f172a; line-height: 1; }
    .sec-stat-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 10px;
    }
    .sec-stat-tile {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 11px;
        padding: 13px 14px;
        text-align: left;
        cursor: pointer;
        font-family: inherit;
        transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.14s ease;
    }
    .sec-stat-tile:hover { border-color: #93c5fd; transform: translateY(-1px); }
    .sec-stat-tile.is-selected { border-color: #2563eb; box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.12); }
    .sec-stat-label { display: block; font-size: 0.76rem; font-weight: 600; color: #64748b; }
    .sec-stat-val { display: block; margin-top: 6px; font-size: 1.4rem; font-weight: 800; color: #0f172a; }
    .sec-stat-val.is-blue { color: #2563eb; }
    .sec-stat-val.is-green { color: #16a34a; }
    .sec-stat-val.is-amber { color: #d97706; }
    .sec-rate-card {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 12px;
    }
    .sec-rate-pct {
        font-size: 1.95rem;
        font-weight: 800;
        color: #16a34a;
        line-height: 1.1;
        margin-top: 8px;
    }
    .sec-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 16px;
    }
    .sec-select, .sec-search {
        padding: 8px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        background: #ffffff;
        color: #0f172a;
        font-family: inherit;
        font-size: 0.84rem;
    }
    .sec-search { min-width: 245px; }
    .sec-bottom-grid {
        display: grid;
        grid-template-columns: minmax(0, 1.95fr) minmax(270px, 0.9fr);
        gap: 18px;
        align-items: start;
    }
    .sec-feed-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 18px 20px;
    }
    .sec-feed-head {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 12px;
    }
    .sec-feed-head h3 { margin: 0; font-size: 1.02rem; font-weight: 800; color: #0f172a; }
    .sec-feed-head p { margin: 3px 0 0; font-size: 0.8rem; color: #64748b; }
    .sec-tab-row {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
        margin-bottom: 14px;
    }
    .sec-tab-btn {
        padding: 6px 13px;
        border-radius: 999px;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #334155;
        font-size: 0.78rem;
        font-weight: 700;
        cursor: pointer;
        font-family: inherit;
        transition: all 0.14s ease;
    }
    .sec-tab-btn:hover { border-color: #93c5fd; color: #1d4ed8; }
    .sec-tab-btn.is-active {
        background: #2563eb;
        border-color: #1d4ed8;
        color: #ffffff;
    }
    .sec-stream-list { display: flex; flex-direction: column; gap: 10px; }
    .sec-row {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 14px 16px;
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 16px;
    }
    .sec-row-main { min-width: 0; flex: 1; }
    .sec-row-title {
        display: flex;
        align-items: center;
        gap: 7px;
        flex-wrap: wrap;
        font-size: 0.88rem;
        font-weight: 700;
        color: #0f172a;
    }
    .sec-row-ref { color: #2563eb; text-decoration: none; font-weight: 800; }
    .sec-row-ref:hover { text-decoration: underline; }
    .sec-row-desc {
        margin: 5px 0 8px;
        font-size: 0.82rem;
        color: #475569;
        line-height: 1.4;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
    }
    .sec-row-meta {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .sec-meta-chip {
        display: inline-flex;
        align-items: center;
        padding: 3px 9px;
        border-radius: 7px;
        border: 1px solid #e2e8f0;
        background: #f8fafc;
        color: #334155;
        font-size: 0.74rem;
        font-weight: 600;
    }
    .sec-row-actions {
        display: flex;
        align-items: center;
        gap: 10px;
        flex-shrink: 0;
        flex-wrap: wrap;
    }
    .sec-status-pill {
        display: inline-flex;
        align-items: center;
        padding: 4px 10px;
        border-radius: 999px;
        font-size: 0.74rem;
        font-weight: 700;
        white-space: nowrap;
        border: 1px solid #e2e8f0;
        background: #f8fafc;
        color: #334155;
    }
    .sec-status-pill.is-ok { background: #dcfce7; border-color: #86efac; color: #166534; }
    .sec-status-pill.is-warn { background: #fef3c7; border-color: #fde68a; color: #92400e; }
    .sec-status-pill.is-info { background: #dbeafe; border-color: #93c5fd; color: #1d4ed8; }
    .sec-status-pill.is-danger { background: #fee2e2; border-color: #fca5a5; color: #991b1b; }
    .sec-side-stack { display: flex; flex-direction: column; gap: 16px; }
    .sec-side-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 18px;
    }
    .sec-side-head {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 10px;
        margin-bottom: 12px;
    }
    .sec-side-head h3 { margin: 0; font-size: 0.96rem; font-weight: 800; color: #0f172a; }
    .sec-count-pill {
        padding: 2px 9px;
        border-radius: 999px;
        border: 1px solid #cbd5e1;
        background: #ffffff;
        color: #334155;
        font-size: 0.74rem;
        font-weight: 700;
    }
    .sec-purok-list {
        max-height: 290px;
        overflow-y: auto;
        display: flex;
        flex-direction: column;
        gap: 8px;
        padding-right: 4px;
        margin-bottom: 12px;
    }
    .sec-purok-item {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 10px 12px;
    }
    .sec-purok-name {
        font-size: 0.83rem;
        font-weight: 800;
        color: #0f172a;
    }
    .sec-purok-blocks {
        margin-top: 2px;
        font-size: 0.76rem;
        color: #64748b;
    }
    .sec-empty {
        background: #ffffff;
        border: 1px dashed #cbd5e1;
        border-radius: 12px;
        padding: 28px 18px;
        text-align: center;
        color: #64748b;
        font-size: 0.88rem;
    }
    @media (max-width: 1040px) {
        .sec-overview-grid, .sec-bottom-grid { grid-template-columns: 1fr; }
    }
    @media (max-width: 720px) {
        .sec-stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .sec-row { flex-direction: column; align-items: stretch; }
        .sec-row-actions { justify-content: space-between; }
    }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content sec-light-canvas">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="sec-shell">
            <section class="sec-shell-card">
                <div class="sec-top-header">
                    <div>
                        <h1>Secretary Dashboard — <?php echo htmlspecialchars($officerName, ENT_QUOTES, 'UTF-8'); ?></h1>
                        <p>Barangay Justice records, generated KP Forms, hearing minutes, and LTIA reporting.</p>
                    </div>
                    <a href="../reports/report-list.php" class="sec-primary-btn">Open LTIA &amp; Transmittals &rarr;</a>
                </div>

                <div class="sec-overview-grid">
                    <div class="sec-subcard">
                        <div class="sec-subcard-head">
                            <div>
                                <h2>Barangay Justice Summary &amp; Oversight</h2>
                                <p>KP Forms, hearing minutes, and case disposition status</p>
                            </div>
                            <span class="sec-total-num"><?php echo (int) $kpis['total']; ?></span>
                        </div>
                        <div class="sec-stat-grid">
                            <button type="button" class="sec-stat-tile" data-sec-tab-jump="active">
                                <span class="sec-stat-label">Cases with Active Sessions</span>
                                <span class="sec-stat-val is-blue"><?php echo (int) $kpis['active_hearings']; ?></span>
                            </button>
                            <button type="button" class="sec-stat-tile" data-sec-tab-jump="settled">
                                <span class="sec-stat-label">Settled (KP 16)</span>
                                <span class="sec-stat-val is-green"><?php echo (int) $kpis['settled']; ?></span>
                            </button>
                            <button type="button" class="sec-stat-tile" data-sec-tab-jump="cfa">
                                <span class="sec-stat-label">CFA / Docketed</span>
                                <span class="sec-stat-val is-amber"><?php echo (int) $kpis['cfa_docketed']; ?></span>
                            </button>
                            <button type="button" class="sec-stat-tile" data-sec-tab-jump="minutes">
                                <span class="sec-stat-label">Minutes Recorded</span>
                                <span class="sec-stat-val"><?php echo (int) $kpis['minutes_recorded']; ?></span>
                            </button>
                        </div>
                    </div>

                    <div class="sec-subcard sec-rate-card">
                        <div>
                            <div class="sec-subcard-head" style="margin-bottom:4px;">
                                <div>
                                    <h2>LTIA &amp; Settlement Rate</h2>
                                    <p><?php echo (int) $kpis['settled']; ?> of <?php echo (int) $kpis['total']; ?> cases settled</p>
                                </div>
                            </div>
                            <div class="sec-rate-pct"><?php echo (int) $kpis['settlement_rate']; ?>%</div>
                        </div>
                        <a href="../reports/report-list.php" class="sec-primary-btn" style="width:100%;">Generate LTIA Report &rarr;</a>
                    </div>
                </div>

                <div class="sec-toolbar">
                    <select id="secCategorySelect" class="sec-select" aria-label="Filter records">
                        <option value="all">All Concerns &amp; Cases</option>
                        <option value="cases">Formal Cases (Docketed)</option>
                        <option value="paanyaya">Paanyaya / Pre-Docket</option>
                        <option value="active">Cases with Active Sessions</option>
                        <option value="settled">Settled (KP 16)</option>
                        <option value="minutes">With Recorded Minutes</option>
                    </select>
                    <input type="search" id="secSearchInput" class="sec-search" placeholder="Search ref #, party, narrative..." aria-label="Search records">
                </div>

                <div class="sec-bottom-grid">
                    <section class="sec-feed-card">
                        <div class="sec-feed-head">
                            <div>
                                <h3>Documents, KP Forms &amp; Hearing Minutes</h3>
                                <p>Monitor official records and generate Barangay Justice / LTIA reports</p>
                            </div>
                        </div>

                        <div class="sec-tab-row" role="tablist" aria-label="Record status filter tabs">
                            <button type="button" class="sec-tab-btn is-active" data-sec-tab="all">All (<?php echo (int) $kpis['total']; ?>)</button>
                            <button type="button" class="sec-tab-btn" data-sec-tab="active">Active (<?php echo (int) $kpis['active_hearings']; ?>)</button>
                            <button type="button" class="sec-tab-btn" data-sec-tab="settled">Settled (<?php echo (int) $kpis['settled']; ?>)</button>
                            <button type="button" class="sec-tab-btn" data-sec-tab="minutes">With Minutes (<?php echo (int) $kpis['with_minutes_records']; ?>)</button>
                        </div>

                        <div id="secRecordsList" class="sec-stream-list">
                            <?php if (empty($items)): ?>
                                <div class="sec-empty">No complaint or case records found yet.</div>
                            <?php else: ?>
                                <?php foreach ($items as $item): ?>
                                    <article class="sec-row"
                                             data-active="<?php echo $item['is_active'] ? '1' : '0'; ?>"
                                             data-settled="<?php echo $item['is_settled'] ? '1' : '0'; ?>"
                                             data-cfa="<?php echo $item['is_cfa'] ? '1' : '0'; ?>"
                                             data-case="<?php echo $item['has_case'] ? '1' : '0'; ?>"
                                             data-paanyaya="<?php echo $item['is_paanyaya'] ? '1' : '0'; ?>"
                                             data-minutes="<?php echo (int) $item['minutes_count']; ?>"
                                             data-search="<?php echo htmlspecialchars(strtolower($item['ref'] . ' ' . $item['parties'] . ' ' . $item['narrative'] . ' ' . $item['category'] . ' ' . $item['status_label']), ENT_QUOTES, 'UTF-8'); ?>">
                                        <div class="sec-row-main">
                                            <div class="sec-row-title">
                                                <a href="<?php echo htmlspecialchars($item['details_url'], ENT_QUOTES, 'UTF-8'); ?>" class="sec-row-ref"><?php echo htmlspecialchars($item['ref'], ENT_QUOTES, 'UTF-8'); ?></a>
                                                <span>&bull;</span>
                                                <span><?php echo htmlspecialchars($item['parties'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            </div>
                                            <p class="sec-row-desc"><?php echo htmlspecialchars($item['narrative'], ENT_QUOTES, 'UTF-8'); ?></p>
                                            <div class="sec-row-meta">
                                                <span class="sec-meta-chip">Minutes: <?php echo (int) $item['minutes_count']; ?></span>
                                                <span class="sec-meta-chip">Delivery: <?php echo htmlspecialchars($item['delivery_label'], ENT_QUOTES, 'UTF-8'); ?></span>
                                            </div>
                                        </div>
                                        <div class="sec-row-actions">
                                            <span class="sec-status-pill is-<?php echo htmlspecialchars($item['status_tone'], ENT_QUOTES, 'UTF-8'); ?>">
                                                <?php echo htmlspecialchars($item['status_label'], ENT_QUOTES, 'UTF-8'); ?>
                                            </span>
                                            <a href="<?php echo htmlspecialchars($item['details_url'], ENT_QUOTES, 'UTF-8'); ?>" class="sec-secondary-btn">See Progress &rarr;</a>
                                        </div>
                                    </article>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <div id="secFilteredEmpty" class="sec-empty" style="display:none;">No records match your current filter.</div>
                        </div>
                    </section>

                    <aside class="sec-side-stack">
                        <section class="sec-side-card">
                            <div class="sec-side-head">
                                <h3>Purok &amp; Blocks</h3>
                                <span class="sec-count-pill"><?php echo count($puroks); ?> Puroks</span>
                            </div>
                            <div class="sec-purok-list">
                                <?php foreach ($puroks as $p): ?>
                                    <div class="sec-purok-item">
                                        <div class="sec-purok-name"><?php echo htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php if ($p['blocks'] !== ''): ?>
                                            <div class="sec-purok-blocks"><?php echo htmlspecialchars($p['blocks'], ENT_QUOTES, 'UTF-8'); ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <a href="../settings/index.php#puroks" class="sec-secondary-btn" style="width:100%;">⚙️ Edit / Add Purok Blocks &rarr;</a>
                        </section>

                        <section class="sec-side-card">
                            <div class="sec-side-head">
                                <h3>Secretary Reports &amp; Tools</h3>
                            </div>
                            <div style="display:flex; flex-direction:column; gap:8px;">
                                <a href="../reports/report-list.php" class="sec-primary-btn" style="width:100%; font-size:0.8rem;">📊 LTIA Form 06 (Yearly / Quarterly / Monthly)</a>
                                <a href="../reports/report-list.php#secOverviewSection" class="sec-secondary-btn" style="width:100%; font-size:0.8rem;">📄 Documents &amp; Minutes Overview</a>
                            </div>
                        </section>
                    </aside>
                </div>
            </section>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const tabBtns = Array.from(document.querySelectorAll('[data-sec-tab]'));
    const statTiles = Array.from(document.querySelectorAll('[data-sec-tab-jump]'));
    const selectEl = document.getElementById('secCategorySelect');
    const searchEl = document.getElementById('secSearchInput');
    const rows = Array.from(document.querySelectorAll('#secRecordsList .sec-row'));
    const emptyEl = document.getElementById('secFilteredEmpty');

    let currentTab = 'all';

    function applyFilter() {
        const dropMode = selectEl ? selectEl.value : 'all';
        const q = (searchEl ? searchEl.value : '').trim().toLowerCase();
        let shown = 0;

        rows.forEach((row) => {
            let match = true;
            if (currentTab === 'active') match = row.dataset.active === '1';
            else if (currentTab === 'settled') match = row.dataset.settled === '1';
            else if (currentTab === 'minutes') match = Number(row.dataset.minutes || 0) > 0;
            else if (currentTab === 'cfa') match = row.dataset.cfa === '1' || row.dataset.case === '1';

            if (match && dropMode !== 'all') {
                if (dropMode === 'cases') match = row.dataset.case === '1';
                else if (dropMode === 'paanyaya') match = row.dataset.paanyaya === '1';
                else if (dropMode === 'active') match = row.dataset.active === '1';
                else if (dropMode === 'settled') match = row.dataset.settled === '1';
                else if (dropMode === 'minutes') match = Number(row.dataset.minutes || 0) > 0;
            }

            if (match && q !== '') {
                match = (row.dataset.search || '').includes(q);
            }

            row.style.display = match ? '' : 'none';
            if (match) shown++;
        });

        if (emptyEl) {
            emptyEl.style.display = (rows.length > 0 && shown === 0) ? 'block' : 'none';
        }
    }

    tabBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            currentTab = btn.dataset.secTab || 'all';
            tabBtns.forEach((b) => b.classList.toggle('is-active', b === btn));
            statTiles.forEach((t) => t.classList.remove('is-selected'));
            applyFilter();
        });
    });

    statTiles.forEach((tile) => {
        tile.addEventListener('click', () => {
            const target = tile.dataset.secTabJump || 'all';
            currentTab = target;
            statTiles.forEach((t) => t.classList.toggle('is-selected', t === tile));
            const matchingTab = tabBtns.find((b) => b.dataset.secTab === target);
            tabBtns.forEach((b) => b.classList.toggle('is-active', b === matchingTab));
            applyFilter();
        });
    });

    selectEl?.addEventListener('change', applyFilter);
    searchEl?.addEventListener('input', applyFilter);
    applyFilter();
});
</script>

<?php include '../../layouts/footer.php'; ?>
