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
$requestedTab = trim((string) ($_GET['tab'] ?? 'all'));
$initialFilter = match ($requestedTab) {
    'pending' => 'pending',
    'processed' => 'forwarded',
    'rejected', 'incomplete' => 'rejected',
    'anonymous' => 'anonymous',
    default => 'all',
};

$complaintFlash = $_SESSION['complaint_flash'] ?? null;
unset($_SESSION['complaint_flash']);
if (!$complaintFlash && ($_GET['notice'] ?? '') === 'complaint_not_found') {
    $complaintFlash = [
        'type' => 'warning',
        'message' => 'The requested complaint record could not be found or is unavailable.',
    ];
}

// Build unified blotter rows preserving pending first, then processed chronologically
$blotterRows = [];
foreach ($pendingQueue as $item) {
    $cid = (int) $item['complaint_id'];
    $ref = (string) ($item['intake_reference'] ?: ('CMP-' . $cid));
    $isAnonymous = (($item['identity_submission_mode'] ?? '') === 'Withheld');
    $isClarify = ($item['bpso_status'] ?? '') === 'Needs Clarification';
    $compName = $isAnonymous ? 'Unverified / Pending Verification' : (trim((string) ($item['complainant_names'] ?? '')) ?: 'Complainant');
    $respName = trim((string) ($item['respondent_names'] ?? '')) ?: 'Respondent';
    $place = trim(implode(', ', array_filter([$item['incident_location'] ?? '', $item['incident_purok'] ?? '']))) ?: 'Not provided';

    $statusText = $isAnonymous
        ? 'Anonymous Complaint Filed'
        : ($isClarify
            ? (!empty($item['resident_replied_at']) ? 'Complainant Replied' : 'Needs Clarification')
            : 'Pending BPSO Validation');
    $statusTone = $isAnonymous ? 'is-anon' : ($isClarify ? 'is-clarify' : 'is-pending');

    $blotterRows[] = [
        'complaint_id' => $cid,
        'ref' => $ref,
        'date_sub' => !empty($item['created_at']) ? date('M j, Y g:i A', strtotime((string) $item['created_at'])) : '',
        'title' => trim((string) ($item['narrative_excerpt'] ?: ($item['complaint_title'] ?? 'Community Concern'))),
        'channel_pill' => $isAnonymous ? 'Anonymous' : (($item['intake_source'] ?? 'Online') === 'Walk-in' ? 'Walk-in Blotter' : 'Complaint Filed'),
        'concern_type' => strtolower((string) ($item['concern_type'] ?? 'Unclassified')),
        'place' => $place,
        'complainant' => $compName,
        'respondent' => $respName,
        'status_label' => $statusText,
        'status_tone' => $statusTone,
        'bucket' => 'pending',
        'is_anonymous' => $isAnonymous ? 1 : 0,
        'complainant_verified' => !empty($item['complainant_profile_verified']) ? 1 : 0,
        'blotter_url' => 'blotter-print.php?id=' . $cid,
        'review_url' => 'complaint-details.php?id=' . $cid . '&tab=overview#bpso-validation',
        'review_label' => 'Review',
    ];
}

foreach ($processedQueue as $item) {
    $cid = (int) $item['complaint_id'];
    $ref = (string) ($item['bpso_blotter_no'] ?: ($item['intake_reference'] ?: ('CMP-' . $cid)));
    $isAnonymous = (($item['identity_submission_mode'] ?? '') === 'Withheld');
    $isRejected = ($item['bpso_status'] ?? '') === 'Rejected';
    $isGrievanceRetained = strcasecmp((string) ($item['concern_type'] ?? ''), 'Grievance') === 0
        && (($item['assigned_queue'] ?? '') === 'BPSO_GRIEVANCE' || ($item['status'] ?? '') === 'BPSO Grievance');
    $compName = $isAnonymous ? 'Unverified / Anonymous' : (trim((string) ($item['complainant_names'] ?? '')) ?: 'Complainant');
    $respName = trim((string) ($item['respondent_names'] ?? '')) ?: 'Respondent';
    $place = trim(implode(', ', array_filter([$item['incident_location'] ?? '', $item['incident_purok'] ?? '']))) ?: 'Tumana';

    if ($isRejected) {
        $statusLabel = 'Incomplete / Rejected';
        $statusTone = 'is-rejected';
    } elseif ($isGrievanceRetained) {
        $statusLabel = 'Grievance (BPSO Queue)';
        $statusTone = 'is-clarify';
    } else {
        $kpStatus = (string) ($item['status'] ?? '');
        $screeningDecision = (string) ($item['screening_decision'] ?? 'Pending');
        if ($screeningDecision === 'Eligible' && str_contains($kpStatus, 'Paanyaya')) {
            $statusLabel = 'Forwarded → Paanyaya';
        } elseif ($kpStatus === 'Mediation' || str_contains($kpStatus, 'Docketed')) {
            $statusLabel = 'Forwarded → Mediation';
        } else {
            $statusLabel = 'Forwarded → LISO Screening';
        }
        $statusTone = 'is-endorsed';
    }

    $blotterRows[] = [
        'complaint_id' => $cid,
        'ref' => $ref,
        'date_sub' => !empty($item['bpso_reviewed_at'])
            ? date('M j, Y g:i A', strtotime((string) $item['bpso_reviewed_at']))
            : (!empty($item['created_at']) ? date('M j, Y', strtotime((string) $item['created_at'])) : ''),
        'title' => trim((string) ($item['narrative_excerpt'] ?: ($item['complaint_title'] ?? 'Complaint Record'))),
        'channel_pill' => $isAnonymous ? 'Anonymous' : (($item['intake_source'] ?? 'Walk-in') === 'Walk-in' ? 'Walk-in Blotter' : 'Complaint Filed'),
        'concern_type' => strtolower((string) ($item['concern_type'] ?? 'Unclassified')),
        'place' => $place,
        'complainant' => $compName,
        'respondent' => $respName,
        'status_label' => $statusLabel,
        'status_tone' => $statusTone,
        'bucket' => $isRejected ? 'rejected' : 'forwarded',
        'is_anonymous' => $isAnonymous ? 1 : 0,
        'complainant_verified' => !empty($item['complainant_profile_verified']) ? 1 : 0,
        'blotter_url' => 'blotter-print.php?id=' . $cid,
        'review_url' => 'bpso-validation-details.php?id=' . $cid,
        'review_label' => 'View Action',
    ];
}

$cntAll = count($blotterRows);
$cntPending = count(array_filter($blotterRows, static fn($r) => $r['bucket'] === 'pending'));
$cntAnon = count(array_filter($blotterRows, static fn($r) => $r['is_anonymous'] === 1));
$cntRejected = count(array_filter($blotterRows, static fn($r) => $r['bucket'] === 'rejected'));
$cntForwarded = count(array_filter($blotterRows, static fn($r) => $r['bucket'] === 'forwarded'));

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/agap-list-layout.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/agap-list-layout.css'); ?>">
<style>
    .bpso-vq-page { background: #f8fafc; }
    .bpso-vq-shell { max-width: 1440px; margin: 0 auto; padding: 20px clamp(14px, 2.2vw, 30px) 44px; box-sizing: border-box; }
    .bpso-vq-card { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 22px 26px; box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04); }
    .bpso-vq-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px; }
    .bpso-vq-tab {
        background: #f8fafc;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        color: #334155;
        cursor: pointer;
        font: inherit;
        font-size: 0.81rem;
        font-weight: 700;
        padding: 7px 13px;
        display: inline-flex;
        align-items: center;
        gap: 7px;
    }
    .bpso-vq-tab.is-active { background: #0f172a; border-color: #0f172a; color: #ffffff; }
    .bpso-vq-count { background: rgba(148, 163, 184, 0.22); border-radius: 999px; font-size: 0.72rem; padding: 1px 7px; }
    .bpso-vq-tab.is-active .bpso-vq-count { background: rgba(255, 255, 255, 0.22); color: #ffffff; }
    .bpso-vq-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 10px; }
    .bpso-vq-search, .bpso-vq-select {
        background: #fff;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        color: #0f172a;
        font: inherit;
        font-size: 0.84rem;
        min-height: 38px;
        padding: 7px 12px;
    }
    .bpso-vq-search { width: min(320px, 100%); }
    .bpso-vq-table-wrap { overflow-x: auto; border: 1px solid #e2e8f0; border-radius: 12px; background: #ffffff; margin-top: 10px; }
    .bpso-vq-table { width: 100%; border-collapse: collapse; font-size: 0.84rem; }
    .bpso-vq-table th { background: #f8fafc; color: #64748b; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; padding: 11px 12px; text-align: left; border-bottom: 1px solid #e2e8f0; }
    .bpso-vq-table td { padding: 12px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .bpso-vq-table tr:last-child td { border-bottom: 0; }
    .bpso-vq-ref { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-weight: 700; color: #0f172a; display: block; }
    .bpso-vq-sub { color: #64748b; font-size: 0.75rem; display: block; margin-top: 2px; }
    .bpso-vq-type-chip { display: inline-block; margin-top: 4px; padding: 2px 8px; border-radius: 6px; background: #f1f5f9; border: 1px solid #e2e8f0; color: #334155; font-size: 0.72rem; font-weight: 600; }
    .bpso-vq-pill { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: 0.73rem; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
    .bpso-vq-pill.is-pending { background: #fef3c7; color: #92400e; border-color: #fde68a; }
    .bpso-vq-pill.is-anon { background: #ffedd5; color: #9a3412; border-color: #fed7aa; }
    .bpso-vq-pill.is-clarify { background: #dbeafe; color: #1e40af; border-color: #bfdbfe; }
    .bpso-vq-pill.is-endorsed { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
    .bpso-vq-pill.is-rejected { background: #ffe4e6; color: #9f1239; border-color: #fecdd3; }
    .bpso-vq-btn { display: inline-flex; align-items: center; gap: 5px; padding: 6px 11px; border-radius: 7px; background: #2563eb; color: #ffffff; font-size: 0.77rem; font-weight: 700; text-decoration: none; white-space: nowrap; }
    .bpso-vq-btn:hover { background: #1d4ed8; color: #ffffff; }
    .bpso-vq-btn.is-secondary { background: #f8fafc; color: #0f172a; border: 1px solid #cbd5e1; }
    .bpso-vq-btn.is-secondary:hover { background: #f1f5f9; }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content bpso-vq-page">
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

        <div class="bpso-vq-shell">
            <div class="bpso-vq-card">
                <div class="agap-list-header" style="margin-bottom:14px;">
                    <div class="agap-list-title-wrap">
                        <div class="agap-list-title-row">
                            <h1>Blotter</h1>
                        </div>
                        <p class="agap-list-subtitle">Review incoming resident submissions or record a Barangay Public Safety Office (BPSO) Blotter entry.</p>
                    </div>
                    <div class="agap-list-header-actions">
                        <a href="complaint-create.php" class="bpso-vq-btn" style="padding:9px 15px; font-size:0.83rem;">
                            + Record BPSO Blotter
                        </a>
                    </div>
                </div>

                <!-- Pill Filter Tabs -->
                <div class="bpso-vq-tabs" role="tablist" aria-label="BPSO Blotter Filters">
                    <button type="button" class="bpso-vq-tab <?= $initialFilter === 'all' ? 'is-active' : '' ?>" data-vq-filter="all" aria-pressed="<?= $initialFilter === 'all' ? 'true' : 'false' ?>">
                        <span>All</span>
                        <span class="bpso-vq-count"><?= $cntAll ?></span>
                    </button>
                    <button type="button" class="bpso-vq-tab <?= $initialFilter === 'pending' ? 'is-active' : '' ?>" data-vq-filter="pending" aria-pressed="<?= $initialFilter === 'pending' ? 'true' : 'false' ?>">
                        <span>Blotter / Pending</span>
                        <span class="bpso-vq-count"><?= $cntPending ?></span>
                    </button>
                    <button type="button" class="bpso-vq-tab <?= $initialFilter === 'anonymous' ? 'is-active' : '' ?>" data-vq-filter="anonymous" aria-pressed="<?= $initialFilter === 'anonymous' ? 'true' : 'false' ?>">
                        <span>Anonymous Filed</span>
                        <span class="bpso-vq-count"><?= $cntAnon ?></span>
                    </button>
                    <button type="button" class="bpso-vq-tab <?= $initialFilter === 'rejected' ? 'is-active' : '' ?>" data-vq-filter="rejected" aria-pressed="<?= $initialFilter === 'rejected' ? 'true' : 'false' ?>">
                        <span>Incomplete (Rejected)</span>
                        <span class="bpso-vq-count"><?= $cntRejected ?></span>
                    </button>
                    <button type="button" class="bpso-vq-tab <?= $initialFilter === 'forwarded' ? 'is-active' : '' ?>" data-vq-filter="forwarded" aria-pressed="<?= $initialFilter === 'forwarded' ? 'true' : 'false' ?>">
                        <span>Forwarded to Lupon</span>
                        <span class="bpso-vq-count"><?= $cntForwarded ?></span>
                    </button>
                </div>

                <!-- Search & Type Filter -->
                <div class="bpso-vq-toolbar">
                    <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                        <input type="search" id="bpsoVqSearch" class="bpso-vq-search" value="<?= htmlspecialchars($initialSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search complaints..." aria-label="Search BPSO blotter records">
                        <select id="bpsoVqConcernSelect" class="bpso-vq-select" aria-label="Filter by concern type">
                            <option value="all">Filter: All Types</option>
                            <option value="complaint">Complaint</option>
                            <option value="grievance">Grievance</option>
                            <option value="unclassified">Unclassified</option>
                        </select>
                    </div>
                    <span id="bpsoVqShowingCount" style="font-size:0.79rem; color:#64748b; font-weight:600;"></span>
                </div>

                <div class="bpso-vq-table-wrap">
                    <?php if (!$blotterRows): ?>
                        <div style="padding:28px; text-align:center; color:#64748b;">
                            No BPSO blotter or online submission records found.
                        </div>
                    <?php else: ?>
                        <table class="bpso-vq-table" id="bpsoBlotterTable">
                            <thead>
                                <tr>
                                    <th>Case / Ref No.</th>
                                    <th>Complaint</th>
                                    <th>Parties</th>
                                    <th>Status</th>
                                    <th style="text-align:right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($blotterRows as $row):
                                    $searchBlob = mb_strtolower(implode(' ', [
                                        $row['ref'],
                                        $row['title'],
                                        $row['channel_pill'],
                                        $row['concern_type'],
                                        $row['place'],
                                        $row['complainant'],
                                        $row['respondent'],
                                        $row['status_label'],
                                    ]));
                                ?>
                                    <tr data-vq-row
                                        data-vq-bucket="<?= htmlspecialchars($row['bucket'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-vq-anon="<?= (int) $row['is_anonymous'] ?>"
                                        data-vq-concern="<?= htmlspecialchars($row['concern_type'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-vq-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>">
                                        <td>
                                            <span class="bpso-vq-ref"><?= htmlspecialchars($row['ref'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php if ($row['date_sub'] !== ''): ?>
                                                <span class="bpso-vq-sub"><?= htmlspecialchars($row['date_sub'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <div style="font-weight:700; color:#0f172a; max-width:340px;"><?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?></div>
                                            <span class="bpso-vq-type-chip"><?= htmlspecialchars($row['channel_pill'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td>
                                            <div style="color:#1d4ed8; font-weight:700; font-size:0.82rem; display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                <span>C: <?= htmlspecialchars($row['complainant'], ENT_QUOTES, 'UTF-8') ?></span>
                                                <span class="bpso-vq-pill <?= !empty($row['complainant_verified']) ? 'is-endorsed' : 'is-pending' ?>" style="font-size:0.66rem; padding:1px 7px;">
                                                    <?= !empty($row['complainant_verified']) ? 'Verified Resident' : 'Unverified' ?>
                                                </span>
                                            </div>
                                            <div style="color:#dc2626; font-weight:600; font-size:0.82rem; margin-top:2px;">R: <?= htmlspecialchars($row['respondent'], ENT_QUOTES, 'UTF-8') ?></div>
                                        </td>
                                        <td>
                                            <span class="bpso-vq-pill <?= htmlspecialchars($row['status_tone'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($row['status_label'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                        <td style="text-align:right;">
                                            <div style="display:inline-flex; gap:6px; justify-content:flex-end;">
                                                <a class="bpso-vq-btn is-secondary" href="<?= htmlspecialchars($row['blotter_url'], ENT_QUOTES, 'UTF-8') ?>">Blotter</a>
                                                <a class="bpso-vq-btn" href="<?= htmlspecialchars($row['review_url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($row['review_label'], ENT_QUOTES, 'UTF-8') ?></a>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div id="bpsoVqEmptyFiltered" hidden style="padding:26px; text-align:center; color:#64748b;">
                            No records match your selected filter or search term.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const filterBtns = [...document.querySelectorAll('.bpso-vq-tab[data-vq-filter]')];
    const concernSelect = document.getElementById('bpsoVqConcernSelect');
    const searchInput = document.getElementById('bpsoVqSearch');
    const rows = [...document.querySelectorAll('#bpsoBlotterTable tbody tr[data-vq-row]')];
    const emptyEl = document.getElementById('bpsoVqEmptyFiltered');
    const countEl = document.getElementById('bpsoVqShowingCount');

    let activeFilter = <?= json_encode($initialFilter, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

    const applyFilters = () => {
        const concern = concernSelect ? concernSelect.value : 'all';
        const q = (searchInput?.value || '').trim().toLowerCase();

        filterBtns.forEach((btn) => {
            const isActive = (btn.dataset.vqFilter || 'all') === activeFilter;
            btn.classList.toggle('is-active', isActive);
            btn.setAttribute('aria-pressed', String(isActive));
        });

        let visible = 0;
        rows.forEach((row) => {
            const bucket = row.dataset.vqBucket || '';
            const isAnon = row.dataset.vqAnon === '1';
            const rowConcern = row.dataset.vqConcern || 'unclassified';

            const matchBucket = activeFilter === 'all'
                || (activeFilter === 'anonymous' ? isAnon : bucket === activeFilter);
            const matchConcern = concern === 'all' || rowConcern === concern;
            const matchQuery = !q || (row.dataset.vqSearch || '').includes(q);
            const show = matchBucket && matchConcern && matchQuery;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyEl) emptyEl.hidden = !(rows.length > 0 && visible === 0);
        if (countEl) countEl.textContent = rows.length ? `Showing ${visible} of ${rows.length} records` : '';
    };

    filterBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            activeFilter = btn.dataset.vqFilter || 'all';
            applyFilters();
        });
    });

    concernSelect?.addEventListener('change', applyFilters);
    searchInput?.addEventListener('input', applyFilters);
    applyFilters();
});
</script>
<?php include '../../layouts/footer.php'; ?>
