<?php

declare(strict_types=1);

require_once '../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

require_once '../../../backend/config/database.php';
require_once '../../../backend/middleware/rbac.php';
require_once '../../../backend/services/BpsoIntakeService.php';
require_once '../../../backend/services/PiiCryptoService.php';

$db = (new Database())->connect();
if (!isset($_SESSION['user_id']) || !agapHasRole(['BPSO', 'Administrator', 'Super Administrator'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$officerName = trim((string) ($_SESSION['full_name'] ?? ''));
if ($officerName === '' && !empty($_SESSION['user_id'])) {
    try {
        $uStmt = $db->prepare('SELECT first_name, last_name, username FROM users WHERE user_id = ? LIMIT 1');
        $uStmt->execute([(int) $_SESSION['user_id']]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $uRow = PiiCryptoService::decryptPayload($uRow);
            $officerName = trim(implode(' ', array_filter([
                $uRow['first_name'] ?? '',
                ($uRow['last_name'] ?? '') !== '-' ? ($uRow['last_name'] ?? '') : '',
            ])));
        }
    } catch (Throwable $e) {
        $officerName = '';
    }
}
if ($officerName === '') {
    $officerName = 'BPSO Desk Officer';
}

$dashboardData = (new BpsoIntakeService($db))->getDashboardData(100, 100);
$kpis = $dashboardData['kpis'];
$pendingOnline = $dashboardData['pending_online'];
$recentProcessed = $dashboardData['recent_processed'];

$needsVerificationCount = (int) ($kpis['pending_online'] ?? 0) + (int) ($kpis['needs_clarification'] ?? 0);
$anonymousTotal = (int) ($kpis['anonymous_total'] ?? 0);
$incompleteTotal = (int) ($kpis['rejected_total'] ?? 0);
$forwardedTotal = (int) ($kpis['endorsed_total'] ?? 0);
$totalPipeline = (int) ($kpis['total_pipeline'] ?? 0);
$forwardingRate = (int) ($kpis['forwarding_rate'] ?? 0);

// Build unified items list with verification items first so default view focuses on Needs BPSO Verification
$streamItems = [];
foreach ($pendingOnline as $item) {
    $cid = (int) $item['complaint_id'];
    $ref = (string) ($item['intake_reference'] ?: ('CMP-' . $cid));
    $isAnonymous = (($item['identity_submission_mode'] ?? '') === 'Withheld');
    $compLabel = $isAnonymous ? 'Unverified / Pending Verification' : (trim((string) ($item['complainant_names'] ?? '')) ?: 'Complainant');
    $respLabel = trim((string) ($item['respondent_names'] ?? '')) ?: 'Respondent';
    $narrative = trim((string) ($item['narrative_excerpt'] ?? ($item['complaint_title'] ?? '')));

    $streamItems[] = [
        'complaint_id' => $cid,
        'ref' => $ref,
        'parties' => $compLabel . ' vs. ' . $respLabel,
        'narrative' => $narrative !== '' ? $narrative : 'Awaiting BPSO blotter check and Tumana verification.',
        'bucket' => 'verification',
        'is_anonymous' => $isAnonymous ? 1 : 0,
        'status_label' => ($item['bpso_status'] ?? '') === 'Needs Clarification' ? 'Needs Clarification' : 'Needs Verification',
        'status_tone' => 'warn',
        'action_label' => 'Review & Verify →',
        'action_url' => '../complaints/complaint-details.php?id=' . $cid . '&tab=overview',
    ];
}

foreach ($recentProcessed as $item) {
    $cid = (int) $item['complaint_id'];
    $ref = (string) ($item['bpso_blotter_no'] ?: ($item['intake_reference'] ?: ('CMP-' . $cid)));
    $isAnonymous = (($item['identity_submission_mode'] ?? '') === 'Withheld');
    $isRejected = ($item['bpso_status'] ?? '') === 'Rejected';
    $compLabel = $isAnonymous ? 'Anonymous Complainant' : (trim((string) ($item['complainant_names'] ?? '')) ?: 'Complainant');
    $respLabel = trim((string) ($item['respondent_names'] ?? '')) ?: 'Respondent';
    $narrative = trim((string) ($item['narrative_excerpt'] ?? ($item['complaint_title'] ?? '')));

    $streamItems[] = [
        'complaint_id' => $cid,
        'ref' => $ref,
        'parties' => $compLabel . ' vs. ' . $respLabel,
        'narrative' => $narrative !== '' ? $narrative : ('Status: ' . ($item['bpso_status'] ?? '')),
        'bucket' => $isRejected ? 'incomplete' : 'forwarded',
        'is_anonymous' => $isAnonymous ? 1 : 0,
        'status_label' => $isRejected ? 'Incomplete / Rejected' : 'Forwarded to LISO',
        'status_tone' => $isRejected ? 'danger' : 'ok',
        'action_label' => 'View Action →',
        'action_url' => '../complaints/bpso-validation-details.php?id=' . $cid,
    ];
}

$defaultFilter = $needsVerificationCount > 0 ? 'verification' : 'all';

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<style>
    .bpso-light-canvas { background: #f8fafc; }
    .bpso-shell {
        width: 100%;
        max-width: 1440px;
        margin: 0 auto;
        padding: 20px clamp(14px, 2.2vw, 30px) 44px;
        box-sizing: border-box;
    }
    .bpso-shell-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 16px;
        padding: 22px 26px;
        box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
    }
    .bpso-top-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 16px;
        flex-wrap: wrap;
        margin-bottom: 18px;
    }
    .bpso-top-header h1 {
        margin: 0;
        font-size: 1.42rem;
        font-weight: 800;
        color: #0f172a;
        letter-spacing: -0.02em;
    }
    .bpso-top-header p {
        margin: 4px 0 0;
        font-size: 0.86rem;
        color: #64748b;
    }
    .bpso-primary-btn {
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
    .bpso-primary-btn:hover { background: #1d4ed8; color: #ffffff; transform: translateY(-1px); }
    .bpso-secondary-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        padding: 9px 14px;
        border-radius: 9px;
        background: #ffffff;
        border: 1px solid #cbd5e1;
        color: #0f172a;
        font-size: 0.83rem;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
    }
    .bpso-secondary-btn:hover { background: #f1f5f9; }
    .bpso-overview-grid {
        display: grid;
        grid-template-columns: minmax(0, 2.2fr) minmax(260px, 1fr);
        gap: 16px;
        margin-bottom: 18px;
    }
    .bpso-subcard {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 18px 20px;
    }
    .bpso-subcard-head {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 12px;
        margin-bottom: 14px;
    }
    .bpso-subcard-head h2 { margin: 0; font-size: 1.02rem; font-weight: 800; color: #0f172a; }
    .bpso-subcard-head p { margin: 3px 0 0; font-size: 0.81rem; color: #64748b; }
    .bpso-pipeline-total { font-size: 1.6rem; font-weight: 800; color: #0f172a; line-height: 1; }
    .bpso-stat-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 10px;
    }
    .bpso-stat-tile {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 11px;
        padding: 13px 14px;
        text-align: left;
        cursor: pointer;
        font-family: inherit;
        transition: border-color 0.15s ease, box-shadow 0.15s ease, transform 0.14s ease;
    }
    .bpso-stat-tile:hover { border-color: #93c5fd; transform: translateY(-1px); }
    .bpso-stat-tile.is-selected { border-color: #2563eb; box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.12); }
    .bpso-stat-label { display: block; font-size: 0.76rem; font-weight: 600; color: #64748b; }
    .bpso-stat-val { display: block; margin-top: 6px; font-size: 1.4rem; font-weight: 800; color: #0f172a; }
    .bpso-stat-val.is-amber { color: #d97706; }
    .bpso-stat-val.is-red { color: #dc2626; }
    .bpso-stat-val.is-blue { color: #2563eb; }
    .bpso-stat-val.is-green { color: #16a34a; }
    .bpso-rate-card {
        display: flex;
        flex-direction: column;
        justify-content: space-between;
        gap: 12px;
    }
    .bpso-rate-pct {
        font-size: 1.85rem;
        font-weight: 800;
        color: #16a34a;
        line-height: 1.1;
        margin-top: 6px;
    }
    .bpso-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        margin-bottom: 16px;
    }
    .bpso-select, .bpso-search {
        padding: 8px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        background: #ffffff;
        color: #0f172a;
        font-family: inherit;
        font-size: 0.84rem;
    }
    .bpso-search { min-width: 245px; }
    .bpso-bottom-grid {
        display: grid;
        grid-template-columns: minmax(0, 1.9fr) minmax(260px, 0.9fr);
        gap: 18px;
        align-items: start;
    }
    .bpso-stream-heading {
        margin: 0 0 12px;
        font-size: 0.98rem;
        font-weight: 800;
        color: #0f172a;
    }
    .bpso-stream-list { display: flex; flex-direction: column; gap: 10px; }
    .bpso-stream-row {
        display: flex;
        justify-content: space-between;
        align-items: center;
        gap: 14px;
        flex-wrap: wrap;
        padding: 14px 16px;
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        transition: border-color 0.15s ease, background-color 0.15s ease;
    }
    .bpso-stream-row:hover { background: #ffffff; border-color: #cbd5e1; }
    .bpso-stream-row[hidden] { display: none !important; }
    .bpso-stream-main { min-width: 0; flex: 1 1 360px; }
    .bpso-stream-title {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
        font-size: 0.9rem;
        font-weight: 800;
        color: #0f172a;
    }
    .bpso-ref {
        font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
        font-size: 0.82rem;
        color: #1b6553;
    }
    .bpso-sub {
        margin-top: 4px;
        font-size: 0.82rem;
        color: #475569;
        line-height: 1.45;
    }
    .bpso-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.72rem;
        font-weight: 700;
    }
    .bpso-pill.is-warn { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
    .bpso-pill.is-danger { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
    .bpso-pill.is-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
    .bpso-quick-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 16px 18px;
        display: flex;
        flex-direction: column;
        gap: 10px;
    }
    .bpso-quick-card h3 { margin: 0 0 2px; font-size: 0.96rem; font-weight: 800; color: #0f172a; }
    @media (max-width: 980px) {
        .bpso-overview-grid, .bpso-bottom-grid { grid-template-columns: 1fr; }
        .bpso-stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 560px) {
        .bpso-stat-grid { grid-template-columns: 1fr; }
    }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content bpso-light-canvas">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="bpso-shell">
            <section class="bpso-shell-card">
                <!-- Header Row -->
                <header class="bpso-top-header">
                    <div>
                        <h1>BPSO Desk Dashboard — <?= htmlspecialchars($officerName, ENT_QUOTES, 'UTF-8') ?></h1>
                        <p>Incoming grievances needing verification, blotter recording, and LISO forwarding.</p>
                    </div>
                    <a href="../complaints/bpso-validation-queue.php" class="bpso-primary-btn">
                        Open Complaints Table &rarr;
                    </a>
                </header>

                <!-- Overview Split Cards -->
                <div class="bpso-overview-grid">
                    <section class="bpso-subcard" aria-label="BPSO Intake & Blotter Pipeline">
                        <div class="bpso-subcard-head">
                            <div>
                                <h2>BPSO Intake &amp; Blotter Pipeline</h2>
                                <p>Incoming complaints, anonymous reports, incomplete notices, and LISO forwards</p>
                            </div>
                            <strong class="bpso-pipeline-total"><?= $totalPipeline ?></strong>
                        </div>

                        <div class="bpso-stat-grid">
                            <button type="button" class="bpso-stat-tile <?= $defaultFilter === 'verification' ? 'is-selected' : '' ?>" data-bpso-filter="verification">
                                <span class="bpso-stat-label">Needs Verification</span>
                                <strong class="bpso-stat-val is-amber"><?= $needsVerificationCount ?></strong>
                            </button>
                            <button type="button" class="bpso-stat-tile" data-bpso-filter="anonymous">
                                <span class="bpso-stat-label">Anonymous Filed</span>
                                <strong class="bpso-stat-val is-red"><?= $anonymousTotal ?></strong>
                            </button>
                            <button type="button" class="bpso-stat-tile" data-bpso-filter="incomplete">
                                <span class="bpso-stat-label">Incomplete (Notice)</span>
                                <strong class="bpso-stat-val is-blue"><?= $incompleteTotal ?></strong>
                            </button>
                            <button type="button" class="bpso-stat-tile" data-bpso-filter="forwarded">
                                <span class="bpso-stat-label">Forwarded to Lupon</span>
                                <strong class="bpso-stat-val is-green"><?= $forwardedTotal ?></strong>
                            </button>
                        </div>
                    </section>

                    <aside class="bpso-subcard bpso-rate-card" aria-label="Forwarding Rate">
                        <div>
                            <div style="font-size:0.9rem; font-weight:800; color:#0f172a;">Forwarding Rate</div>
                            <div style="font-size:0.78rem; color:#64748b; margin-top:2px;"><?= $forwardedTotal ?> of <?= $totalPipeline ?> forwarded</div>
                            <div class="bpso-rate-pct"><?= $forwardingRate ?>%</div>
                        </div>
                        <a href="../complaints/complaint-create.php" id="btnBpsoLogWalkIn" class="bpso-primary-btn" style="width:100%; box-sizing:border-box;">
                            + Record BPSO Blotter
                        </a>
                    </aside>
                </div>

                <!-- Filter & Search Bar -->
                <div class="bpso-toolbar">
                    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                        <select id="bpsoDashFilter" class="bpso-select" aria-label="Filter BPSO items">
                            <option value="all" <?= $defaultFilter === 'all' ? 'selected' : '' ?>>All Concerns &amp; Cases</option>
                            <option value="verification" <?= $defaultFilter === 'verification' ? 'selected' : '' ?>>Needs Verification</option>
                            <option value="anonymous">Anonymous Filed</option>
                            <option value="incomplete">Incomplete (Rejected)</option>
                            <option value="forwarded">Forwarded to Lupon</option>
                        </select>
                        <span id="bpsoVisibleCount" style="font-size:0.8rem; color:#64748b; font-weight:600;"></span>
                    </div>
                    <input type="search" id="bpsoDashSearch" class="bpso-search" placeholder="Search ref #, party, narrative..." aria-label="Search BPSO desk items">
                </div>

                <!-- Two-Column Verification Stream + Quick Actions -->
                <div class="bpso-bottom-grid">
                    <section aria-labelledby="bpsoVerificationStreamHeading">
                        <h2 id="bpsoVerificationStreamHeading" class="bpso-stream-heading">
                            Needs BPSO Verification (<?= $needsVerificationCount ?>)
                        </h2>

                        <?php if (!$streamItems): ?>
                            <div style="padding:26px; text-align:center; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:12px; color:#64748b;">
                                No blotter or intake records found yet.
                            </div>
                        <?php else: ?>
                            <div class="bpso-stream-list" id="bpsoStreamList">
                                <?php foreach ($streamItems as $item):
                                    $searchHay = mb_strtolower(implode(' ', [
                                        $item['ref'],
                                        $item['parties'],
                                        $item['narrative'],
                                        $item['status_label'],
                                    ]));
                                ?>
                                    <article class="bpso-stream-row"
                                             data-bucket="<?= htmlspecialchars($item['bucket'], ENT_QUOTES, 'UTF-8') ?>"
                                             data-anonymous="<?= (int) $item['is_anonymous'] ?>"
                                             data-search="<?= htmlspecialchars($searchHay, ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="bpso-stream-main">
                                            <div class="bpso-stream-title">
                                                <span class="bpso-ref"><?= htmlspecialchars($item['ref'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <span>&middot;</span>
                                                <span><?= htmlspecialchars($item['parties'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <span class="bpso-pill is-<?= htmlspecialchars($item['status_tone'], ENT_QUOTES, 'UTF-8') ?>">
                                                    <?= htmlspecialchars($item['status_label'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                            </div>
                                            <div class="bpso-sub"><?= htmlspecialchars($item['narrative'], ENT_QUOTES, 'UTF-8') ?></div>
                                        </div>
                                        <a class="bpso-primary-btn" style="padding:7px 14px; font-size:0.8rem;" href="<?= htmlspecialchars($item['action_url'], ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars($item['action_label'], ENT_QUOTES, 'UTF-8') ?>
                                        </a>
                                    </article>
                                <?php endforeach; ?>
                            </div>
                            <div id="bpsoStreamEmpty" hidden style="padding:24px; text-align:center; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:12px; color:#64748b;">
                                No items match your current filter or search.
                            </div>
                        <?php endif; ?>
                    </section>

                    <aside class="bpso-quick-card" aria-label="Quick BPSO Actions">
                        <h3>Quick BPSO Actions</h3>
                        <a href="../complaints/complaint-create.php" class="bpso-primary-btn" style="width:100%; box-sizing:border-box;">
                            + Record BPSO Blotter
                        </a>
                        <a href="../complaints/bpso-validation-queue.php" class="bpso-secondary-btn" style="width:100%; box-sizing:border-box;">
                            Open Complaints &amp; Blotter Desk &rarr;
                        </a>
                        <a href="../users/user-list.php?tab=residents" class="bpso-secondary-btn" style="width:100%; box-sizing:border-box;">
                            Verify Resident Accounts &rarr;
                        </a>
                    </aside>
                </div>
            </section>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const filterSel = document.getElementById('bpsoDashFilter');
    const searchInput = document.getElementById('bpsoDashSearch');
    const tiles = [...document.querySelectorAll('.bpso-stat-tile[data-bpso-filter]')];
    const rows = [...document.querySelectorAll('#bpsoStreamList .bpso-stream-row')];
    const emptyEl = document.getElementById('bpsoStreamEmpty');
    const countEl = document.getElementById('bpsoVisibleCount');
    const headingEl = document.getElementById('bpsoVerificationStreamHeading');

    const headingMap = {
        all: 'All BPSO Pipeline Items',
        verification: 'Needs BPSO Verification',
        anonymous: 'Anonymous Filed Submissions',
        incomplete: 'Incomplete / Rejected Submissions',
        forwarded: 'Forwarded to Lupon / LISO',
    };

    const applyFilter = () => {
        const filter = filterSel ? filterSel.value : 'all';
        const q = (searchInput?.value || '').trim().toLowerCase();

        tiles.forEach((tile) => {
            tile.classList.toggle('is-selected', tile.dataset.bpsoFilter === filter);
        });

        let visible = 0;
        rows.forEach((row) => {
            const bucket = row.dataset.bucket || '';
            const isAnon = row.dataset.anonymous === '1';
            const matchBucket = filter === 'all'
                || (filter === 'anonymous' ? isAnon : bucket === filter);
            const matchQuery = !q || (row.dataset.search || '').includes(q);
            const show = matchBucket && matchQuery;
            row.hidden = !show;
            if (show) visible++;
        });

        if (headingEl) {
            headingEl.textContent = `${headingMap[filter] || 'BPSO Queue'} (${visible})`;
        }
        if (countEl) {
            countEl.textContent = rows.length ? `${visible} of ${rows.length} shown` : '';
        }
        if (emptyEl) {
            emptyEl.hidden = !(rows.length > 0 && visible === 0);
        }
    };

    filterSel?.addEventListener('change', applyFilter);
    searchInput?.addEventListener('input', applyFilter);
    tiles.forEach((tile) => {
        tile.addEventListener('click', () => {
            if (filterSel) {
                filterSel.value = tile.dataset.bpsoFilter || 'all';
                applyFilter();
            }
        });
    });

    applyFilter();
});
</script>

<?php include '../../layouts/footer.php'; ?>
