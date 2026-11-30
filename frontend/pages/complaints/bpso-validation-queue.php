<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/middleware/rbac.php';
require_once __DIR__ . '/../../../backend/services/BpsoIntakeService.php';

$db = (new Database())->connect();
if (!isset($_SESSION['user_id']) || !agapHasRole(['BPSO', 'Administrator', 'Super Administrator'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$queueData = (new BpsoIntakeService($db))->getValidationQueueData(200, 200);
$pendingQueue = $queueData['pending_online'];
$processedQueue = $queueData['recent_processed'];
$initialSearch = trim((string) ($_GET['q'] ?? ''));
$initialTab = trim((string) ($_GET['tab'] ?? 'pending'));
if (!in_array($initialTab, ['pending', 'processed'], true)) {
    $initialTab = 'pending';
}

$complaintFlash = $_SESSION['complaint_flash'] ?? null;
unset($_SESSION['complaint_flash']);
if (!$complaintFlash && ($_GET['notice'] ?? '') === 'complaint_not_found') {
    $complaintFlash = [
        'type' => 'warning',
        'message' => 'The requested complaint record could not be found or is unavailable.',
    ];
}

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/agap-list-layout.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/agap-list-layout.css'); ?>">
<style>
    .bpso-vq-shell { max-width: 1380px; margin: 0 auto; }
    .bpso-vq-tabs { display: flex; gap: 8px; flex-wrap: wrap; border-bottom: 1px solid #e2e8f0; margin-bottom: 16px; padding-bottom: 10px; }
    .bpso-vq-tab { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 9px; color: #334155; cursor: pointer; font: inherit; font-size: 0.84rem; font-weight: 700; padding: 8px 14px; display: inline-flex; align-items: center; gap: 8px; }
    .bpso-vq-tab.is-active { background: #1b6553; border-color: #1b6553; color: #ffffff; }
    .bpso-vq-count { background: rgba(15, 23, 42, 0.1); border-radius: 999px; font-size: 0.74rem; padding: 2px 8px; }
    .bpso-vq-tab.is-active .bpso-vq-count { background: rgba(255, 255, 255, 0.22); color: #ffffff; }
    .bpso-vq-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
    .bpso-vq-filters { display: flex; flex-wrap: wrap; gap: 7px; }
    .bpso-vq-filter { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 7px; color: #475569; cursor: pointer; font: inherit; font-size: 0.76rem; font-weight: 600; padding: 6px 11px; }
    .bpso-vq-filter[aria-pressed="true"] { background: #1b6553; border-color: #1b6553; color: #ffffff; }
    .bpso-vq-search { background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; color: #0f172a; font: inherit; font-size: 0.84rem; min-height: 38px; padding: 8px 12px; width: min(320px, 100%); }
    .bpso-vq-table-wrap { overflow-x: auto; border: 1px solid #e2e8f0; border-radius: 10px; background: #ffffff; }
    .bpso-vq-table { width: 100%; border-collapse: collapse; font-size: 0.84rem; min-width: 860px; }
    .bpso-vq-table th { background: #f8fafc; color: #64748b; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; padding: 11px 10px; text-align: left; border-bottom: 1px solid #e2e8f0; }
    .bpso-vq-table td { padding: 12px 10px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .bpso-vq-table tr:last-child td { border-bottom: 0; }
    .bpso-vq-ref { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-weight: 700; color: #0f172a; display: block; }
    .bpso-vq-sub { color: #64748b; font-size: 0.75rem; display: block; margin-top: 2px; }
    .bpso-vq-pill { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: 0.74rem; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
    .bpso-vq-pill.is-pending { background: #fef3c7; color: #92400e; border-color: #fde68a; }
    .bpso-vq-pill.is-clarify { background: #dbeafe; color: #1e40af; border-color: #bfdbfe; }
    .bpso-vq-pill.is-endorsed { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
    .bpso-vq-pill.is-rejected { background: #ffe4e6; color: #9f1239; border-color: #fecdd3; }
    .bpso-vq-btn { display: inline-flex; align-items: center; gap: 5px; padding: 7px 12px; border-radius: 8px; background: #1b6553; color: #ffffff; font-size: 0.78rem; font-weight: 700; text-decoration: none; white-space: nowrap; }
    .bpso-vq-btn:hover { background: #145041; }
    .bpso-vq-btn.is-secondary { background: #f8fafc; color: #0f172a; border: 1px solid #cbd5e1; }
    .bpso-vq-btn.is-secondary:hover { background: #f1f5f9; }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">
        <?php include '../../layouts/navbar.php'; ?>

        <?php if ($complaintFlash && !empty($complaintFlash['message'])): ?>
            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    window.agapNotify && window.agapNotify(
                        <?php echo json_encode($complaintFlash['message']); ?>,
                        <?php echo json_encode(in_array($complaintFlash['type'] ?? '', ['success', 'warning', 'info'], true) ? $complaintFlash['type'] : 'error'); ?>
                    );
                });
            </script>
        <?php endif; ?>

        <div class="agap-list-shell bpso-vq-shell">
            <div class="agap-list-card">
                <div class="agap-list-header">
                    <div class="agap-list-title-wrap">
                        <div class="agap-list-title-row">
                            <h1>BPSO Validation Queue</h1>
                        </div>
                        <p class="agap-list-subtitle">Validate online submissions, review complainant responses, and inspect actions recorded by BPSO.</p>
                    </div>
                    <div class="agap-list-header-actions">
                        <a href="complaint-create.php" class="agap-list-primary-btn">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                            <span>Log Walk-in Blotter</span>
                        </a>
                    </div>
                </div>

                <div class="bpso-vq-tabs" role="tablist" aria-label="BPSO Queue Views">
                    <button type="button" class="bpso-vq-tab <?= $initialTab === 'pending' ? 'is-active' : '' ?>" data-vq-tab="pending" aria-selected="<?= $initialTab === 'pending' ? 'true' : 'false' ?>">
                        <span>Pending Validation</span>
                        <span class="bpso-vq-count"><?= count($pendingQueue) ?></span>
                    </button>
                    <button type="button" class="bpso-vq-tab <?= $initialTab === 'processed' ? 'is-active' : '' ?>" data-vq-tab="processed" aria-selected="<?= $initialTab === 'processed' ? 'true' : 'false' ?>">
                        <span>BPSO Actions Taken</span>
                        <span class="bpso-vq-count"><?= count($processedQueue) ?></span>
                    </button>
                </div>

                <div class="bpso-vq-toolbar">
                    <div class="bpso-vq-filters" id="bpsoVqFilters">
                        <button type="button" class="bpso-vq-filter" data-vq-concern="all" aria-pressed="true">All Concern Types</button>
                        <button type="button" class="bpso-vq-filter" data-vq-concern="complaint" aria-pressed="false">Complaint</button>
                        <button type="button" class="bpso-vq-filter" data-vq-concern="grievance" aria-pressed="false">Grievance</button>
                        <button type="button" class="bpso-vq-filter" data-vq-concern="unclassified" aria-pressed="false">Unclassified</button>
                    </div>
                    <input type="search" id="bpsoVqSearch" class="bpso-vq-search" value="<?= htmlspecialchars($initialSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search ref #, blotter #, party, place..." aria-label="Search BPSO queue">
                </div>

                <!-- Panel 1: Pending Validation -->
                <div id="bpsoVqPanelPending" <?= $initialTab === 'pending' ? '' : 'hidden' ?>>
                    <?php if (!$pendingQueue): ?>
                        <div style="padding:28px; text-align:center; background:#f8fafc; border-radius:12px; color:#64748b;">
                            No submissions are currently waiting for BPSO validation.
                        </div>
                    <?php else: ?>
                        <div class="bpso-vq-table-wrap">
                            <table class="bpso-vq-table">
                                <thead>
                                    <tr>
                                        <th>Ref #</th>
                                        <th>Complainant</th>
                                        <th>Respondent</th>
                                        <th>Place of Incident</th>
                                        <th>Submitted</th>
                                        <th>Blotter Status</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody id="bpsoVqPendingBody">
                                    <?php foreach ($pendingQueue as $item): ?>
                                        <?php
                                            $cid = (int) $item['complaint_id'];
                                            $ref = (string) ($item['intake_reference'] ?: ('CMP-' . $cid));
                                            $isClarify = ($item['bpso_status'] ?? '') === 'Needs Clarification';
                                            $replied = !empty($item['resident_replied_at']);
                                            $hasPendingReq = !empty($item['pending_request_count']);
                                            $place = trim(implode(', ', array_filter([$item['incident_location'] ?? '', $item['incident_purok'] ?? '']))) ?: 'Not provided';
                                            $searchBlob = mb_strtolower(implode(' ', [
                                                $ref,
                                                $item['concern_type'] ?? 'Unclassified',
                                                $item['complainant_names'] ?? '',
                                                $item['respondent_names'] ?? '',
                                                $item['respondent_addresses'] ?? '',
                                                $place,
                                                $item['complaint_title'] ?? '',
                                                $item['bpso_status'] ?? '',
                                            ]));
                                        ?>
                                        <tr data-vq-row data-vq-concern="<?= htmlspecialchars(strtolower((string) ($item['concern_type'] ?? 'Unclassified')), ENT_QUOTES, 'UTF-8') ?>" data-vq-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>">
                                            <td>
                                                <span class="bpso-vq-ref"><?= htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') ?></span>
                                                <span class="bpso-vq-sub"><?= htmlspecialchars((string) ($item['concern_type'] ?? 'Unclassified'), ENT_QUOTES, 'UTF-8') ?></span>
                                            </td>
                                            <td>
                                                <strong><?= htmlspecialchars((string) $item['complainant_names'], ENT_QUOTES, 'UTF-8') ?></strong>
                                                <span class="bpso-vq-sub"><?= !empty($item['complainant_profile_verified']) ? 'Registered Resident' : 'Unverified / Pending' ?></span>
                                            </td>
                                            <td>
                                                <strong><?= htmlspecialchars((string) $item['respondent_names'], ENT_QUOTES, 'UTF-8') ?></strong>
                                                <span class="bpso-vq-sub"><?= htmlspecialchars((string) $item['respondent_addresses'], ENT_QUOTES, 'UTF-8') ?></span>
                                            </td>
                                            <td><?= htmlspecialchars($place, ENT_QUOTES, 'UTF-8') ?></td>
                                            <td><span class="bpso-vq-sub"><?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) $item['created_at'])), ENT_QUOTES, 'UTF-8') ?></span></td>
                                            <td>
                                                <span class="bpso-vq-pill <?= $isClarify ? 'is-clarify' : 'is-pending' ?>">
                                                    <?= htmlspecialchars((string) $item['bpso_status'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                                <?php if ($hasPendingReq): ?>
                                                    <span class="bpso-vq-sub">Awaiting complainant reply</span>
                                                <?php elseif ($replied): ?>
                                                    <span class="bpso-vq-sub" style="color:#065f46;font-weight:600;">Complainant replied</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <a class="bpso-vq-btn" href="complaint-details.php?id=<?= $cid ?>&amp;tab=overview#bpso-validation">Validate &rarr;</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr id="bpsoVqPendingEmpty" hidden><td colspan="7" style="text-align:center;color:#64748b;padding:20px;">No pending records match your filter.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Panel 2: Processed / Actions Done by BPSO -->
                <div id="bpsoVqPanelProcessed" <?= $initialTab === 'processed' ? '' : 'hidden' ?>>
                    <?php if (!$processedQueue): ?>
                        <div style="padding:28px; text-align:center; background:#f8fafc; border-radius:12px; color:#64748b;">
                            No BPSO actions have been recorded yet.
                        </div>
                    <?php else: ?>
                        <div class="bpso-vq-table-wrap">
                            <table class="bpso-vq-table">
                                <thead>
                                    <tr>
                                        <th>Blotter / Intake Ref</th>
                                        <th>Channel</th>
                                        <th>Parties</th>
                                        <th>Concern Type</th>
                                        <th>Action Done by BPSO</th>
                                        <th>Reviewed</th>
                                        <th>View</th>
                                    </tr>
                                </thead>
                                <tbody id="bpsoVqProcessedBody">
                                    <?php foreach ($processedQueue as $item): ?>
                                        <?php
                                            $cid = (int) $item['complaint_id'];
                                            $isRejected = ($item['bpso_status'] ?? '') === 'Rejected';
                                            $blotterRef = (string) ($item['bpso_blotter_no'] ?: ($item['intake_reference'] ?: ('CMP-' . $cid)));
                                            $reviewedAt = !empty($item['bpso_reviewed_at'])
                                                ? date('M j, Y · g:i A', strtotime((string) $item['bpso_reviewed_at']))
                                                : date('M j, Y · g:i A', strtotime((string) $item['created_at']));
                                            $searchBlob = mb_strtolower(implode(' ', [
                                                $blotterRef,
                                                $item['intake_reference'] ?? '',
                                                $item['concern_type'] ?? 'Unclassified',
                                                $item['complainant_names'] ?? '',
                                                $item['respondent_names'] ?? '',
                                                $item['complaint_title'] ?? '',
                                                $item['bpso_status'] ?? '',
                                            ]));
                                        ?>
                                        <tr data-vq-row data-vq-concern="<?= htmlspecialchars(strtolower((string) ($item['concern_type'] ?? 'Unclassified')), ENT_QUOTES, 'UTF-8') ?>" data-vq-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>">
                                            <td>
                                                <span class="bpso-vq-ref"><?= htmlspecialchars($blotterRef, ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php if (!empty($item['intake_reference']) && $item['intake_reference'] !== $blotterRef): ?>
                                                    <span class="bpso-vq-sub"><?= htmlspecialchars((string) $item['intake_reference'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars((string) ($item['intake_source'] ?? 'Walk-in'), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td>
                                                <strong><?= htmlspecialchars((string) $item['complainant_names'], ENT_QUOTES, 'UTF-8') ?></strong>
                                                vs. <?= htmlspecialchars((string) $item['respondent_names'], ENT_QUOTES, 'UTF-8') ?>
                                            </td>
                                            <td><?= htmlspecialchars((string) ($item['concern_type'] ?? 'Unclassified'), ENT_QUOTES, 'UTF-8') ?></td>
                                            <td>
                                                <span class="bpso-vq-pill <?= $isRejected ? 'is-rejected' : 'is-endorsed' ?>">
                                                    <?= htmlspecialchars((string) $item['bpso_status'], ENT_QUOTES, 'UTF-8') ?>
                                                </span>
                                            </td>
                                            <td>
                                                <span class="bpso-vq-sub"><?= htmlspecialchars((string) ($item['bpso_reviewer_name'] ?: 'BPSO Officer'), ENT_QUOTES, 'UTF-8') ?></span>
                                                <span class="bpso-vq-sub"><?= htmlspecialchars($reviewedAt, ENT_QUOTES, 'UTF-8') ?></span>
                                            </td>
                                            <td>
                                                <a class="bpso-vq-btn is-secondary" href="bpso-validation-details.php?id=<?= $cid ?>">View Action &rarr;</a>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr id="bpsoVqProcessedEmpty" hidden><td colspan="7" style="text-align:center;color:#64748b;padding:20px;">No processed records match your filter.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const tabs = [...document.querySelectorAll('[data-vq-tab]')];
    const panelPending = document.getElementById('bpsoVqPanelPending');
    const panelProcessed = document.getElementById('bpsoVqPanelProcessed');
    const concernBtns = [...document.querySelectorAll('[data-vq-concern]')];
    const searchInput = document.getElementById('bpsoVqSearch');
    let selectedConcern = 'all';

    const applyFilters = () => {
        const q = (searchInput?.value || '').trim().toLowerCase();
        [
            { bodyId: 'bpsoVqPendingBody', emptyId: 'bpsoVqPendingEmpty' },
            { bodyId: 'bpsoVqProcessedBody', emptyId: 'bpsoVqProcessedEmpty' },
        ].forEach(({ bodyId, emptyId }) => {
            const body = document.getElementById(bodyId);
            const empty = document.getElementById(emptyId);
            if (!body) return;
            let visible = 0;
            body.querySelectorAll('tr[data-vq-row]').forEach((row) => {
                const matchConcern = selectedConcern === 'all' || row.dataset.vqConcern === selectedConcern;
                const matchSearch = q === '' || (row.dataset.vqSearch || '').includes(q);
                const show = matchConcern && matchSearch;
                row.hidden = !show;
                if (show) visible++;
            });
            if (empty) empty.hidden = visible !== 0;
        });
    };

    tabs.forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = btn.dataset.vqTab;
            tabs.forEach((t) => {
                const active = t === btn;
                t.classList.toggle('is-active', active);
                t.setAttribute('aria-selected', String(active));
            });
            if (panelPending) panelPending.hidden = target !== 'pending';
            if (panelProcessed) panelProcessed.hidden = target !== 'processed';
            try {
                const url = new URL(window.location.href);
                url.searchParams.set('tab', target);
                window.history.replaceState({}, '', url);
            } catch (_) {}
        });
    });

    concernBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            selectedConcern = btn.dataset.vqConcern || 'all';
            concernBtns.forEach((b) => b.setAttribute('aria-pressed', String(b === btn)));
            applyFilters();
        });
    });

    searchInput?.addEventListener('input', applyFilters);
    applyFilters();
});
</script>
<?php include '../../layouts/footer.php'; ?>
