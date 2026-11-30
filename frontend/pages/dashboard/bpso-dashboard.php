<?php

declare(strict_types=1);

require_once '../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

require_once '../../../backend/config/database.php';
require_once '../../../backend/middleware/rbac.php';
require_once '../../../backend/services/BpsoIntakeService.php';

$db = (new Database())->connect();
if (!isset($_SESSION['user_id']) || !agapHasRole(['BPSO', 'Administrator', 'Super Administrator'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$dashboardData = (new BpsoIntakeService($db))->getDashboardData();
$kpis = $dashboardData['kpis'];
$pendingOnline = $dashboardData['pending_online'];
$recentProcessed = $dashboardData['recent_processed'];

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<style>
    .bpso-grid-kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
        gap: 14px;
        margin-bottom: 20px;
    }
    .bpso-kpi-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        padding: 16px 18px;
        box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
    }
    .bpso-kpi-label {
        font-size: 0.78rem;
        font-weight: 700;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.04em;
    }
    .bpso-kpi-value {
        font-size: 1.9rem;
        font-weight: 800;
        color: #0f172a;
        margin: 6px 0 4px;
        line-height: 1.1;
    }
    .bpso-kpi-sub {
        font-size: 0.8rem;
        color: #475569;
    }
    .bpso-panel {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 16px;
        padding: 20px;
        margin-bottom: 20px;
        box-shadow: 0 2px 6px rgba(15, 23, 42, 0.04);
    }
    .bpso-panel-head {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 12px;
        margin-bottom: 14px;
    }
    .bpso-panel-head h2 {
        margin: 0;
        font-size: 1.15rem;
        color: #0f172a;
    }
    .bpso-queue-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.84rem;
    }
    .bpso-queue-table th,
    .bpso-queue-table td {
        text-align: left;
        padding: 10px 8px;
        border-bottom: 1px solid #f1f5f9;
        vertical-align: top;
    }
    .bpso-queue-table th {
        font-size: 0.72rem;
        text-transform: uppercase;
        letter-spacing: 0.03em;
        color: #64748b;
        font-weight: 700;
        background: #f8fafc;
    }
    .bpso-action-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 6px 11px;
        border-radius: 8px;
        background: #1b6553;
        color: #ffffff;
        font-size: 0.78rem;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
    }
    .bpso-pill {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 0.74rem;
        font-weight: 700;
        border: 1px solid transparent;
        white-space: nowrap;
    }
    .bpso-pill.is-pending { background: #fef3c7; color: #92400e; border-color: #fde68a; }
    .bpso-pill.is-clarify { background: #dbeafe; color: #1e40af; border-color: #bfdbfe; }
    .bpso-pill.is-endorsed { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
    .bpso-pill.is-rejected { background: #ffe4e6; color: #9f1239; border-color: #fecdd3; }
    .bpso-pill.is-tumana { background: #ecfdf5; color: #065f46; border-color: #a7f3d0; }
    .bpso-pill.is-check { background: #fff7ed; color: #9a3412; border-color: #fed7aa; }
    .bpso-action-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 14px;
        border-radius: 8px;
        background: #1b6553;
        color: #ffffff;
        font-size: 0.82rem;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
    }
    .bpso-action-btn:hover { background: #145041; }
    .bpso-action-btn.is-secondary {
        background: #f1f5f9;
        color: #0f172a;
        border: 1px solid #cbd5e1;
    }
    .bpso-online-queue .bpso-panel-head { border-bottom: 1px solid #e2e8f0; padding-bottom: 14px; }
    .bpso-online-queue .bpso-panel-head p { margin: 4px 0 0; color: #64748b; font-size: .82rem; }
    .bpso-queue-search { background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; color: #0f172a; font: inherit; font-size: .82rem; min-height: 38px; padding: 8px 12px; width: min(260px, 100%); }
    .bpso-queue-search:focus-visible, .bpso-queue-filter:focus-visible { outline: 3px solid #79a98d; outline-offset: 2px; }
    .bpso-queue-toolbar { align-items: center; display: flex; flex-wrap: wrap; gap: 10px; justify-content: space-between; margin-bottom: 14px; }
    .bpso-queue-filters { display: flex; flex-wrap: wrap; gap: 7px; }
    .bpso-queue-filter { background: #f8fafc; border: 1px solid #d8e4dc; border-radius: 7px; color: #475569; cursor: pointer; font: inherit; font-size: .75rem; padding: 7px 11px; }
    .bpso-queue-filter[aria-pressed="true"] { background: #1b6553; border-color: #1b6553; color: #fff; }
    .bpso-queue-role { color: #64748b; font-size: .75rem; }
    .bpso-online-queue .bpso-queue-table { border: 1px solid #e2e8f0; border-collapse: separate; border-radius: 9px; border-spacing: 0; overflow: hidden; }
    .bpso-online-queue .bpso-queue-table th { background: #f8fafc; font-size: .7rem; letter-spacing: 0; padding: 12px 10px; text-transform: none; }
    .bpso-online-queue .bpso-queue-table td { border-bottom: 1px solid #e2e8f0; padding: 14px 10px; vertical-align: middle; }
    .bpso-online-queue .bpso-queue-table tr:last-child td { border-bottom: 0; }
    .bpso-queue-primary { color: #0f172a; display: block; font-size: .8rem; font-weight: 700; }
    .bpso-queue-secondary { color: #64748b; display: block; font-size: .75rem; line-height: 1.4; margin-top: 3px; }
    .bpso-queue-ref { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; white-space: nowrap; }
    .bpso-queue-state { border-radius: 5px; display: inline-block; font-size: .72rem; font-weight: 700; padding: 3px 7px; }
    .bpso-queue-state.is-registered { background: #dcfce7; color: #166534; }
    .bpso-queue-state.is-unverified { background: #fef3c7; color: #92400e; }
    .bpso-online-queue .bpso-action-btn { background: #1b6553; font-size: .76rem; padding: 7px 11px; }
    .bpso-queue-empty { color: #64748b; padding: 22px; text-align: center; }
    .bpso-online-queue .sr-only { clip: rect(0, 0, 0, 0); clip-path: inset(50%); height: 1px; overflow: hidden; position: absolute; white-space: nowrap; width: 1px; }
    @media (max-width: 900px) { .bpso-online-queue .bpso-table-scroll { overflow-x: auto; } .bpso-online-queue .bpso-queue-table { min-width: 920px; } }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="page-header" style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:12px; margin-bottom:18px;">
            <div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <h1 style="margin:0; font-size:1.6rem; color:#0f172a;">BPSO Desk &amp; Blotter Intake</h1>
                    <span style="background:#eef6f2; color:#1b6553; border:1px solid #cde2d6; font-size:0.75rem; font-weight:700; padding:3px 10px; border-radius:9999px;">
                        Step 1 · Validation &amp; Endorsement to LISO
                    </span>
                </div>
                <p style="margin:4px 0 0; color:#475569; font-size:0.9rem;">
                    Validate online grievances (details, identity, and respondent Barangay Tumana residency), log walk-in blotters, and endorse valid cases to LISO.
                </p>
            </div>
            <div class="top-quick-actions" style="display:flex; gap:10px; flex-wrap:wrap;">
                <a href="../complaints/complaint-create.php" class="btn-top-primary" id="btnBpsoLogWalkIn">+ Log Walk-in Blotter</a>
                <a href="../complaints/bpso-validation-queue.php" class="btn-top-secondary">Validation Queue</a>
                <a href="../users/user-list.php?tab=residents" class="btn-top-secondary">Verify Resident Accounts</a>
            </div>
        </div>

        <section class="bpso-grid-kpis" aria-label="BPSO Desk Summary">
            <article class="bpso-kpi-card">
                <div class="bpso-kpi-label">Pending Online Validation</div>
                <div class="bpso-kpi-value"><?= (int) $kpis['pending_online'] ?></div>
                <div class="bpso-kpi-sub">Online grievances awaiting blotter check</div>
            </article>
            <article class="bpso-kpi-card">
                <div class="bpso-kpi-label">Awaiting Clarification</div>
                <div class="bpso-kpi-value"><?= (int) $kpis['needs_clarification'] ?></div>
                <div class="bpso-kpi-sub">Returned to online complainant for info</div>
            </article>
            <article class="bpso-kpi-card">
                <div class="bpso-kpi-label">Endorsed to LISO Today</div>
                <div class="bpso-kpi-value"><?= (int) $kpis['endorsed_today'] ?></div>
                <div class="bpso-kpi-sub">Logged in blotter &amp; forwarded today</div>
            </article>
            <article class="bpso-kpi-card">
                <div class="bpso-kpi-label">Walk-in Blotters Today</div>
                <div class="bpso-kpi-value"><?= (int) $kpis['walkin_today'] ?></div>
                <div class="bpso-kpi-sub">Desk grievances encoded today</div>
            </article>
        </section>

        <section class="bpso-panel bpso-online-queue" aria-labelledby="bpsoOnlineQueueTitle">
            <div class="bpso-panel-head">
                <div>
                    <h2 id="bpsoOnlineQueueTitle">Online Grievance Submissions (BPSO List)</h2>
                    <p>Open a submission to perform BPSO review and forward it to LISO.</p>
                </div>
                <label class="sr-only" for="bpsoQueueSearch">Search submissions</label>
                <input id="bpsoQueueSearch" class="bpso-queue-search" type="search" placeholder="Search ref #, respondent, place..." aria-controls="bpsoQueueRows">
            </div>

            <div class="bpso-queue-toolbar">
                <div class="bpso-queue-filters" role="group" aria-label="Filter by verification state">
                    <button type="button" class="bpso-queue-filter" data-bpso-filter="all" aria-pressed="true">All</button>
                    <button type="button" class="bpso-queue-filter" data-bpso-filter="registered" aria-pressed="false">Registered Resident</button>
                    <button type="button" class="bpso-queue-filter" data-bpso-filter="unverified" aria-pressed="false">Unverified / Pending Verification</button>
                </div>
                <div class="bpso-queue-filters" role="group" aria-label="Filter by concern type">
                    <button type="button" class="bpso-queue-filter" data-bpso-concern-filter="all" aria-pressed="true">All Concern Types</button>
                    <button type="button" class="bpso-queue-filter" data-bpso-concern-filter="complaint" aria-pressed="false">Complaints</button>
                    <button type="button" class="bpso-queue-filter" data-bpso-concern-filter="grievance" aria-pressed="false">Grievances</button>
                    <button type="button" class="bpso-queue-filter" data-bpso-concern-filter="unclassified" aria-pressed="false">Unclassified</button>
                </div>
                <span class="bpso-queue-role">Logged in as: <?= htmlspecialchars((string) ($_SESSION['role_name'] ?? 'BPSO Officer'), ENT_QUOTES, 'UTF-8') ?></span>
            </div>

            <?php if (!$pendingOnline): ?>
                <div style="padding:28px; text-align:center; background:#f8fafc; border-radius:12px; color:#64748b;">
                    No online complaints are currently waiting for BPSO validation.
                </div>
            <?php else: ?>
                <div class="bpso-table-scroll">
                    <table class="bpso-queue-table">
                        <thead>
                            <tr>
                                <th>Complaint<br>Reference Number</th>
                                <th>Verification<br>State</th>
                                <th>Complainant</th>
                                <th>Respondent<br>Information</th>
                                <th>Place of<br>Incident</th>
                                <th>Date</th>
                                <th>Blotter Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody id="bpsoQueueRows">
                            <?php foreach ($pendingOnline as $item): ?>
                                <?php
                                    $cid = (int) $item['complaint_id'];
                                    $ref = (string) ($item['intake_reference'] ?: ('CMP-' . $cid));
                                    $isClarify = ($item['bpso_status'] ?? '') === 'Needs Clarification';
                                    $replied = !empty($item['resident_replied_at']);
                                    $registered = !empty($item['complainant_profile_verified']);
                                    $incidentPlace = trim((string) ($item['incident_location'] ?? ''));
                                    $incidentPurok = trim((string) ($item['incident_purok'] ?? ''));
                                    $purokLabel = '';
                                    if ($incidentPurok !== '' && stripos($incidentPlace, $incidentPurok) === false) {
                                        $purokLabel = stripos($incidentPurok, 'purok') === 0 ? $incidentPurok : ('Purok ' . $incidentPurok);
                                    }
                                    $place = implode(', ', array_filter([$incidentPlace, $purokLabel]));
                                ?>
                                <tr data-bpso-state="<?= $registered ? 'registered' : 'unverified' ?>" data-bpso-concern="<?= htmlspecialchars(strtolower((string) ($item['concern_type'] ?? 'Unclassified')), ENT_QUOTES, 'UTF-8') ?>" data-bpso-search="<?= htmlspecialchars(mb_strtolower(implode(' ', [$ref, $item['concern_type'] ?? 'Unclassified', $item['complainant_names'], $item['respondent_names'], $item['respondent_addresses'], $place, $item['complaint_title']])), ENT_QUOTES, 'UTF-8') ?>">
                                    <td>
                                        <span class="bpso-queue-primary bpso-queue-ref"><?= htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="bpso-queue-secondary"><?= htmlspecialchars((string) ($item['complaint_title'] ?? 'Untitled'), ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td><span class="bpso-queue-state <?= $registered ? 'is-registered' : 'is-unverified' ?>"><?= $registered ? 'Registered' : 'Unverified' ?></span></td>
                                    <td>
                                        <span class="bpso-queue-primary"><?= htmlspecialchars((string) $item['complainant_names'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php if (!$registered): ?><span class="bpso-queue-secondary">Unverified / Pending Verification</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="bpso-queue-primary"><?= htmlspecialchars((string) $item['respondent_names'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="bpso-queue-secondary"><?= htmlspecialchars((string) $item['respondent_addresses'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td><span class="bpso-queue-primary"><?= htmlspecialchars($place !== '' ? $place : 'Not provided', ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td><span class="bpso-queue-secondary"><?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) $item['created_at'])), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    <td>
                                        <span class="bpso-pill <?= $isClarify ? 'is-clarify' : 'is-pending' ?>">
                                            <?= htmlspecialchars((string) $item['bpso_status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <?php if ($replied): ?><span class="bpso-queue-secondary">Resident replied</span><?php endif; ?>
                                    </td>
                                    <td>
                                        <a class="bpso-action-btn" href="../complaints/complaint-details.php?id=<?= $cid ?>&amp;tab=overview#bpso-validation">
                                            Open &rarr;
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <tr id="bpsoQueueNoResults" hidden><td colspan="8" class="bpso-queue-empty">No submissions match your search or filter.</td></tr>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>

        <section class="bpso-panel" aria-labelledby="bpsoRecentTitle">
            <div class="bpso-panel-head">
                <h2 id="bpsoRecentTitle">Recent Blotter Logs, Endorsements &amp; Rejections</h2>
            </div>
            <?php if (!$recentProcessed): ?>
                <p style="color:#64748b; margin:0;">No processed BPSO entries yet.</p>
            <?php else: ?>
                <div style="overflow-x:auto;">
                    <table class="bpso-queue-table">
                        <thead>
                            <tr>
                                <th>Blotter / Intake Ref</th>
                                <th>Channel</th>
                                <th>Parties</th>
                                <th>BPSO Decision</th>
                                <th>KP / LISO Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentProcessed as $item): ?>
                                <?php
                                    $cid = (int) $item['complaint_id'];
                                    $isRejected = ($item['bpso_status'] ?? '') === 'Rejected';
                                ?>
                                <tr>
                                    <td>
                                        <strong><?= htmlspecialchars((string) ($item['bpso_blotter_no'] ?: ($item['intake_reference'] ?: ('CMP-' . $cid))), ENT_QUOTES, 'UTF-8') ?></strong>
                                        <div style="font-size:0.8rem; color:#64748b;"><?= htmlspecialchars((string) ($item['intake_reference'] ?: ''), ENT_QUOTES, 'UTF-8') ?></div>
                                    </td>
                                    <td><?= htmlspecialchars((string) ($item['intake_source'] ?? 'Walk-in'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <div><strong><?= htmlspecialchars((string) $item['complainant_names'], ENT_QUOTES, 'UTF-8') ?></strong> vs. <?= htmlspecialchars((string) $item['respondent_names'], ENT_QUOTES, 'UTF-8') ?></div>
                                        <small style="color:#64748b;"><?= htmlspecialchars((string) ($item['complaint_title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                                    </td>
                                    <td>
                                        <span class="bpso-pill <?= $isRejected ? 'is-rejected' : 'is-endorsed' ?>">
                                            <?= htmlspecialchars((string) $item['bpso_status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </td>
                                    <td><?= htmlspecialchars((string) ($item['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <a class="bpso-action-btn is-secondary" href="../complaints/bpso-validation-details.php?id=<?= $cid ?>">View</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<script src="../../assets/js/bpso-queue.js?v=<?= filemtime(__DIR__ . '/../../assets/js/bpso-queue.js') ?>" defer></script>
<?php include '../../layouts/footer.php'; ?>
