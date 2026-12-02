<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../auth/login.php?error=login_required');
    exit;
}

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/middleware/rbac.php';
require_once __DIR__ . '/../../../backend/controllers/LuponDashboardController.php';
require_once __DIR__ . '/partials/liso-screening-helper.php';

$db = (new Database())->connect();
if (!agapHasRole(['Lupon Member', 'Administrator', 'Super Administrator', 'Lupon Clerk'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$roleId = (int) ($_SESSION['role_id'] ?? 0);
$userId = agapSessionUserId();
$controller = new LuponDashboardController();
$dashData = $controller->getDashboardData($userId);
$dutyDay = (string) ($dashData['duty_day'] ?? 'Assigned');
$pendingScreenings = $dashData['pending_screenings'] ?? [];
$dutyHearings = $dashData['duty_hearings'] ?? [];
$completedScreenings = $controller->getCompletedScreenings($userId, 200);
$initialSearch = trim((string) ($_GET['q'] ?? ''));

// Build unified items list preserving order & deduplication cleanly
$unifiedRows = [];
$seenKeys = [];

foreach ($pendingScreenings as $item) {
    $cid = (int) $item['complaint_id'];
    $key = 'c_' . $cid;
    $seenKeys[$key] = true;
    $ref = trim((string) ($item['intake_reference'] ?: ($item['complaint_number'] ?: ('CMP-' . $cid))));
    $loc = trim((string) ($item['incident_location'] ?: ($item['incident_purok'] ?: 'Barangay Tumana')));
    $comp = trim((string) ($item['complainant_names'] ?? '')) ?: 'Complainant';
    $resp = trim((string) ($item['respondent_names'] ?? '')) ?: 'Respondent';
    $decision = (string) ($item['screening_decision'] ?? 'Pending');
    $forwardedDay = !empty($item['liso_assigned_at']) ? date('l', strtotime((string) $item['liso_assigned_at'])) : $dutyDay;

    $unifiedRows[] = [
        'bucket' => 'awaiting',
        'decision' => $decision,
        'ref' => $ref,
        'date_sub' => !empty($item['created_at']) ? date('M j, Y', strtotime((string) $item['created_at'])) : '',
        'title' => (string) ($item['complaint_title'] ?? 'Community Concern'),
        'location' => $loc,
        'badge_meta' => 'Forwarded: ' . $forwardedDay,
        'complainant' => $comp,
        'respondent' => $resp,
        'status_pill' => $decision === 'Needs Information' ? 'Needs Info' : 'LISO Screening',
        'status_tone' => 'pending',
        'status_sub' => $decision === 'Needs Information' ? 'Awaiting Clarification' : 'Pending LISO Screening',
        'action_label' => 'Screen →',
        'action_url' => 'liso-screening.php?id=' . $cid . (!empty($item['resident_replied_at']) ? '#intake-request-history' : ''),
    ];
}

foreach ($dutyHearings as $h) {
    $caseId = (int) ($h['case_id'] ?? 0);
    $hid = (int) ($h['hearing_id'] ?? 0);
    $ref = !empty($h['case_number']) ? ('Case #' . $h['case_number']) : ('Hearing #' . $hid);
    $comp = trim((string) ($h['complainant_names'] ?? '')) ?: 'Complainant';
    $resp = trim((string) ($h['respondent_names'] ?? '')) ?: 'Respondent';
    $schedDt = !empty($h['hearing_date']) ? date('Y-m-d g:i A', strtotime((string) $h['hearing_date'])) : 'Scheduled';
    $hType = (string) ($h['hearing_type'] ?? 'Hearing');
    $wsUrl = ($hType === 'Conciliation' || !empty($h['pangkat_id'])) ? '../cases/pangkat-workspace.php' : '../cases/mediation-workspace.php';

    $unifiedRows[] = [
        'bucket' => 'scheduled',
        'decision' => 'Scheduled',
        'ref' => $ref,
        'date_sub' => !empty($h['hearing_date']) ? date('M j, Y', strtotime((string) $h['hearing_date'])) : '',
        'title' => (string) ($h['complaint_title'] ?? ($hType . ' Session')),
        'location' => (string) ($h['venue'] ?: 'Lupon Chamber'),
        'badge_meta' => 'Scheduled: ' . $schedDt . ' · ' . $hType,
        'complainant' => $comp,
        'respondent' => $resp,
        'status_pill' => $hType,
        'status_tone' => 'referred',
        'status_sub' => (string) ($h['status'] ?? 'Scheduled'),
        'action_label' => 'View Details →',
        'action_url' => $wsUrl . '?case_id=' . $caseId . '&hearing_id=' . $hid,
    ];
}

foreach ($completedScreenings as $item) {
    $cid = (int) $item['complaint_id'];
    $decision = (string) ($item['screening_decision'] ?? 'Pending');
    $rulingMeta = agapLisoResolveRulingMeta($item);
    $catMeta = agapLisoResolveCategoryDisplay($item);
    $ref = trim((string) ($item['intake_reference'] ?: ($item['complaint_number'] ?: ('CMP-' . $cid))));
    $timestampRaw = (string) ($item['liso_reviewed_at'] ?: ($item['liso_endorsed_at'] ?: ($item['updated_at'] ?: ($item['created_at'] ?? ''))));
    $timestampFmt = $timestampRaw !== '' ? date('M j, Y', strtotime($timestampRaw)) : '';
    $comp = trim((string) ($item['complainant_names'] ?? '')) ?: 'Complainant';
    $resp = trim((string) ($item['respondent_names'] ?? '')) ?: 'Respondent';
    $bucket = $decision === 'Eligible' ? 'approved' : 'completed';

    $unifiedRows[] = [
        'bucket' => $bucket,
        'decision' => $decision,
        'ref' => $ref,
        'date_sub' => $timestampFmt,
        'title' => (string) ($item['complaint_title'] ?? 'Screened Intake'),
        'location' => (string) ($item['case_type'] ?? 'Civil') . ' · ' . ($catMeta['primary'] ?? 'KP Dispute'),
        'badge_meta' => $rulingMeta['destination'] ?: 'LISO Screened',
        'complainant' => $comp,
        'respondent' => $resp,
        'status_pill' => $rulingMeta['badge'],
        'status_tone' => $rulingMeta['tone'],
        'status_sub' => $rulingMeta['ruling'],
        'action_label' => 'View →',
        'action_url' => 'liso-screening-summary.php?id=' . $cid,
    ];
}

$countAwaiting = count(array_filter($unifiedRows, static fn($r) => $r['bucket'] === 'awaiting'));
$countApproved = count(array_filter($unifiedRows, static fn($r) => $r['bucket'] === 'approved'));
$countScheduled = count(array_filter($unifiedRows, static fn($r) => $r['bucket'] === 'scheduled'));
$countAll = count($unifiedRows);
$defaultFilter = $countAwaiting > 0 ? 'awaiting' : 'all';

$pageTitle = 'Lupon Member & LISO Screenings';
include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/agap-list-layout.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/agap-list-layout.css'); ?>">
<style>
    .liso-cs-page {
        background: #f8fafc;
    }
    .liso-cs-shell {
        width: 100%;
        max-width: 1440px;
        margin: 0 auto;
        padding: 20px clamp(14px, 2.2vw, 30px) 44px;
        box-sizing: border-box;
        display: flex;
        flex-direction: column;
        gap: 16px;
    }
    .liso-cs-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 16px;
        padding: 20px 24px;
        box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
    }
    .liso-cs-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        flex-wrap: wrap;
    }
    .liso-cs-header h1 {
        margin: 0;
        color: #0f172a;
        font-size: 1.38rem;
        font-weight: 800;
        letter-spacing: -0.02em;
    }
    .liso-cs-header p {
        margin: 4px 0 0;
        color: #64748b;
        font-size: 0.86rem;
    }
    .liso-cs-duty-btn {
        background: #2563eb;
        border: 1px solid #1d4ed8;
        color: #ffffff;
        border-radius: 9px;
        padding: 8px 15px;
        font-family: inherit;
        font-size: 0.83rem;
        font-weight: 700;
        cursor: pointer;
        white-space: nowrap;
    }
    .liso-cs-duty-btn.is-active {
        background: #15803d;
        border-color: #166534;
    }
    .liso-cs-back {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 8px 13px;
        border-radius: 9px;
        border: 1px solid #cbd5e1;
        background: #fff;
        color: #0f172a;
        font-size: 0.82rem;
        font-weight: 700;
        text-decoration: none;
    }
    .liso-cs-back:hover { background: #f8fafc; }
    .liso-cs-section-top {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        gap: 14px;
        flex-wrap: wrap;
        margin-bottom: 14px;
    }
    .liso-cs-duty-badge {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        background: #eff6ff;
        border: 1px solid #bfdbfe;
        color: #1d4ed8;
        font-size: 0.75rem;
        font-weight: 700;
    }
    .liso-cs-toolbar {
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        margin-bottom: 12px;
    }
    .liso-cs-filters {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .liso-cs-filter {
        background: #f8fafc;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        color: #334155;
        cursor: pointer;
        font: inherit;
        font-size: 0.8rem;
        font-weight: 700;
        padding: 7px 13px;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .liso-cs-filter[aria-pressed="true"] {
        background: #0f172a;
        border-color: #0f172a;
        color: #ffffff;
    }
    .liso-cs-filter-cnt {
        font-size: 0.72rem;
        padding: 1px 6px;
        border-radius: 999px;
        background: rgba(148, 163, 184, 0.25);
    }
    .liso-cs-search {
        background: #fff;
        border: 1px solid #cbd5e1;
        border-radius: 8px;
        color: #0f172a;
        font: inherit;
        font-size: 0.84rem;
        min-height: 38px;
        padding: 8px 12px;
        width: min(320px, 100%);
    }
    .liso-cs-table-wrap {
        overflow-x: auto;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        background: #ffffff;
    }
    .liso-cs-table {
        width: 100%;
        border-collapse: collapse;
        font-size: 0.84rem;
    }
    .liso-cs-table th {
        background: #f8fafc;
        color: #64748b;
        font-size: 0.72rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        padding: 11px 12px;
        text-align: left;
        border-bottom: 1px solid #e2e8f0;
    }
    .liso-cs-table td {
        padding: 13px 12px;
        border-bottom: 1px solid #f1f5f9;
        vertical-align: middle;
    }
    .liso-cs-table tr:last-child td { border-bottom: 0; }
    .liso-cs-ref {
        font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
        font-weight: 700;
        color: #0f172a;
        display: block;
    }
    .liso-cs-sub {
        color: #64748b;
        font-size: 0.76rem;
        display: block;
        margin-top: 2px;
    }
    .liso-cs-meta-chip {
        display: inline-block;
        margin-top: 5px;
        padding: 2px 8px;
        border-radius: 6px;
        background: #f1f5f9;
        border: 1px solid #e2e8f0;
        color: #334155;
        font-size: 0.73rem;
        font-weight: 600;
    }
    .liso-cs-pill {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        font-size: 0.74rem;
        font-weight: 700;
        border: 1px solid transparent;
        white-space: nowrap;
    }
    .liso-cs-pill.is-pending { background: #fef3c7; color: #92400e; border-color: #fde68a; }
    .liso-cs-pill.is-eligible { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
    .liso-cs-pill.is-referred { background: #dbeafe; color: #1e40af; border-color: #bfdbfe; }
    .liso-cs-pill.is-rejected { background: #ffe4e6; color: #9f1239; border-color: #fecdd3; }
    .liso-cs-btn {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 7px 14px;
        border-radius: 8px;
        background: #2563eb;
        color: #ffffff;
        font-size: 0.79rem;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
    }
    .liso-cs-btn:hover { background: #1d4ed8; color: #ffffff; }
    .liso-cs-empty { padding: 36px 20px; text-align: center; color: #64748b; }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content liso-cs-page">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="liso-cs-shell">
            <!-- Top Role Header Card -->
            <section class="liso-cs-card">
                <div class="liso-cs-header">
                    <div>
                        <h1>Lupon Member &amp; LISO Dashboard</h1>
                        <p>Meet the complainant in person, classify KP Category &amp; Case Type, and mark Eligible for Paanyaya.</p>
                    </div>
                    <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                        <?php if ($roleId === 3): ?>
                            <span id="lisoDutyStatus" style="font-size:0.78rem; color:#64748b;">Checking LISO duty…</span>
                            <button type="button" class="liso-cs-duty-btn" id="btnLisoDutyStart">LISO Duty: OFF &middot; Start</button>
                            <button type="button" class="liso-cs-duty-btn is-active" id="btnLisoDutyEnd" hidden>LISO Duty: ON ✓</button>
                        <?php endif; ?>
                        <a href="../dashboard/lupon-dashboard.php" class="liso-cs-back">&larr; Dashboard</a>
                    </div>
                </div>
            </section>

            <!-- Screenings & Assignments Table Card -->
            <section class="liso-cs-card">
                <div class="liso-cs-section-top">
                    <div>
                        <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                            <h2 style="margin:0; font-size:1.12rem; font-weight:800; color:#0f172a;">My LISO Intake Screenings</h2>
                            <span class="liso-cs-duty-badge">Assigned Duty Day: <?= htmlspecialchars($dutyDay, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <p style="margin:4px 0 0; font-size:0.82rem; color:#64748b;">
                            View blotters forwarded to LISO on your assigned duty day, cases approved for Paanyaya, and scheduled hearings.
                        </p>
                    </div>
                    <input type="search" id="lisoCompletedSearchInput" class="liso-cs-search" value="<?= htmlspecialchars($initialSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search ref #, complainant, respondent..." aria-label="Search LISO screenings">
                </div>

                <div class="liso-cs-toolbar">
                    <div class="liso-cs-filters" role="group" aria-label="Filter LISO intakes and cases">
                        <button type="button" class="liso-cs-filter" data-filter="awaiting" aria-pressed="<?= $defaultFilter === 'awaiting' ? 'true' : 'false' ?>">
                            <span>Awaiting Screening (Duty Day)</span>
                            <span class="liso-cs-filter-cnt"><?= $countAwaiting ?></span>
                        </button>
                        <button type="button" class="liso-cs-filter" data-filter="approved" aria-pressed="false">
                            <span>Approved for Paanyaya</span>
                            <span class="liso-cs-filter-cnt"><?= $countApproved ?></span>
                        </button>
                        <button type="button" class="liso-cs-filter" data-filter="scheduled" aria-pressed="false">
                            <span>Scheduled on Duty (Paanyaya / Conciliation)</span>
                            <span class="liso-cs-filter-cnt"><?= $countScheduled ?></span>
                        </button>
                        <button type="button" class="liso-cs-filter" data-filter="all" aria-pressed="<?= $defaultFilter === 'all' ? 'true' : 'false' ?>">
                            <span>All Visible</span>
                            <span class="liso-cs-filter-cnt"><?= $countAll ?></span>
                        </button>
                    </div>
                    <span id="lisoVisibleSummary" style="font-size:0.79rem; color:#64748b; font-weight:600;"></span>
                </div>

                <div class="liso-cs-table-wrap">
                    <?php if (!$unifiedRows): ?>
                        <div class="liso-cs-empty">
                            <strong>No LISO screenings or duty schedules found right now.</strong>
                            <p style="margin:6px 0 0;">Forwarded intakes and duty day schedules will appear here automatically.</p>
                        </div>
                    <?php else: ?>
                        <table class="liso-cs-table" id="lisoCompletedScreeningsTable">
                            <thead>
                                <tr>
                                    <th>Case / Ref No.</th>
                                    <th>Case &amp; Schedule</th>
                                    <th>Parties</th>
                                    <th>Status</th>
                                    <th style="text-align:right;">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($unifiedRows as $row):
                                    $searchHaystack = strtolower(implode(' ', [
                                        $row['ref'],
                                        $row['title'],
                                        $row['location'],
                                        $row['badge_meta'],
                                        $row['complainant'],
                                        $row['respondent'],
                                        $row['status_pill'],
                                        $row['status_sub'],
                                    ]));
                                ?>
                                    <tr data-bucket="<?= htmlspecialchars($row['bucket'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>">
                                        <td>
                                            <span class="liso-cs-ref"><?= htmlspecialchars($row['ref'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php if ($row['date_sub'] !== ''): ?>
                                                <span class="liso-cs-sub"><?= htmlspecialchars($row['date_sub'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <strong style="color:#0f172a;"><?= htmlspecialchars($row['title'], ENT_QUOTES, 'UTF-8') ?></strong>
                                            <span class="liso-cs-sub"><?= htmlspecialchars($row['location'], ENT_QUOTES, 'UTF-8') ?></span>
                                            <span class="liso-cs-meta-chip"><?= htmlspecialchars($row['badge_meta'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td>
                                            <div style="color:#1d4ed8; font-weight:700; font-size:0.82rem;">C: <?= htmlspecialchars($row['complainant'], ENT_QUOTES, 'UTF-8') ?></div>
                                            <div style="color:#dc2626; font-weight:600; font-size:0.82rem; margin-top:2px;">R: <?= htmlspecialchars($row['respondent'], ENT_QUOTES, 'UTF-8') ?></div>
                                        </td>
                                        <td>
                                            <span class="liso-cs-pill is-<?= htmlspecialchars($row['status_tone'], ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($row['status_pill'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                            <span class="liso-cs-sub"><?= htmlspecialchars($row['status_sub'], ENT_QUOTES, 'UTF-8') ?></span>
                                        </td>
                                        <td style="text-align:right;">
                                            <a class="liso-cs-btn" href="<?= htmlspecialchars($row['action_url'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($row['action_label'], ENT_QUOTES, 'UTF-8') ?></a>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <div id="lisoCompletedEmptyFiltered" class="liso-cs-empty" hidden>
                            No cases match your current tab or search term.
                        </div>
                    <?php endif; ?>
                </div>
            </section>
        </div>
    </div>
</div>

<script>
    (() => {
        const table = document.getElementById('lisoCompletedScreeningsTable');
        if (!table) return;
        const rows = Array.from(table.querySelectorAll('tbody tr'));
        const filterBtns = Array.from(document.querySelectorAll('.liso-cs-filter'));
        const searchInput = document.getElementById('lisoCompletedSearchInput');
        const emptyFiltered = document.getElementById('lisoCompletedEmptyFiltered');
        const summaryLabel = document.getElementById('lisoVisibleSummary');
        const dutyDayLabel = <?= json_encode($dutyDay, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        let activeFilter = <?= json_encode($defaultFilter, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

        const applyFilter = () => {
            const query = (searchInput?.value || '').trim().toLowerCase();
            let visibleCount = 0;
            rows.forEach((row) => {
                const bucket = row.dataset.bucket || '';
                const matchesBucket = activeFilter === 'all' || bucket === activeFilter;
                const matchesQuery = query === '' || (row.dataset.search || '').includes(query);
                const visible = matchesBucket && matchesQuery;
                row.style.display = visible ? '' : 'none';
                if (visible) visibleCount += 1;
            });
            if (emptyFiltered) {
                emptyFiltered.hidden = visibleCount > 0;
            }
            if (summaryLabel) {
                summaryLabel.textContent = `Showing ${visibleCount} case(s) · Duty Day: ${dutyDayLabel}`;
            }
        };

        filterBtns.forEach((btn) => {
            btn.addEventListener('click', () => {
                activeFilter = btn.dataset.filter || 'all';
                filterBtns.forEach((b) => b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'));
                applyFilter();
            });
        });

        searchInput?.addEventListener('input', applyFilter);
        applyFilter();
    })();
</script>
<?php if ($roleId === 3): ?>
    <script src="../../assets/js/liso-duty.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/liso-duty.js'); ?>"></script>
<?php endif; ?>

<?php include '../../layouts/footer.php'; ?>
