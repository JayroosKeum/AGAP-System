<?php
require_once '../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();
require_once '../../../backend/config/database.php';
require_once '../../../backend/middleware/rbac.php';

// Only the administrator and clerk use the front-desk workflow.
if (!isset($_SESSION['user_id']) || !in_array((int) ($_SESSION['role_id'] ?? 0), [1, 2], true)) {
    agapRedirectUnauthorizedPage();
}

require_once __DIR__ . '/../../../backend/services/PaanyayaPreparationService.php';
$paanyayaQueue = [];
$paanyayaQueueUnavailable = false;
$needsSetupCount = 0;
try {
    $paanyayaQueue = (new PaanyayaPreparationService((new Database())->connect()))->queue();
    foreach ($paanyayaQueue as $qRow) {
        if (empty($qRow['awaiting_server']) && ($qRow['service_outcome'] ?? '') !== 'Delivered') {
            $needsSetupCount++;
        }
    }
} catch (PDOException $exception) {
    error_log('Clerk Paanyaya queue: ' . $exception->getMessage());
    $paanyayaQueueUnavailable = true;
}

$clerkDisplayName = trim((string) ($_SESSION['full_name'] ?? ''));
if ($clerkDisplayName === '') {
    $clerkDisplayName = trim((string) ($_SESSION['username'] ?? 'Lupon Clerk'));
}
$currentQuarter = (int) ceil((int) date('n') / 3);
$todayIso = date('Y-m-d');

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/reports.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/reports.css'); ?>">
<link rel="stylesheet" href="../../assets/css/paanyaya-preparation.css?v=<?= filemtime(__DIR__ . '/../../assets/css/paanyaya-preparation.css') ?>">

<div class="dashboard-layout">

    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">

        <?php include '../../layouts/navbar.php'; ?>

        <div class="page-header" style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 14px; margin-bottom: 14px;">
            <div>
                <h1 id="clerkDashboardHeading" style="margin: 0; font-size: 1.55rem; font-weight: 800; color: #0f172a;">
                    Lupon Clerk Dashboard &mdash; <?= htmlspecialchars($clerkDisplayName, ENT_QUOTES, 'UTF-8') ?>
                </h1>
                <p class="clerk-hero-sub">
                    Paanyaya invitations, Mediation &amp; Pangkat Conciliation dockets, and KP Form records.
                </p>
            </div>
            <div class="top-quick-actions" aria-label="Clerk quick access actions" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                <a href="../complaints/complaint-create.php" class="btn-top-secondary" id="btnClerkNewIntake">+ Walk-in Intake</a>
                <a href="../paanyaya/index.php" class="btn-top-primary" id="btnOpenPaanyayaTable">Open Paanyaya Table &rarr;</a>
            </div>
        </div>

        <section class="dashboard-overview" aria-label="Lupon Clerk Front-Desk Overview">

            <!-- 1. LISO-Approved Blotter Alert Banner -->
            <div class="clerk-liso-alert-banner<?= $needsSetupCount === 0 ? ' is-clear' : '' ?>" id="clerkLisoAlertBanner" role="status" aria-live="polite">
                <div class="clerk-alert-left">
                    <span aria-hidden="true">&#128276;</span>
                    <strong id="clerkAlertTitle">
                        <span id="clerkAlertSetupCount"><?= $needsSetupCount ?></span>
                        LISO-approved blotter<?= $needsSetupCount === 1 ? '' : 's' ?> ready for Paanyaya
                    </strong>
                    <span id="clerkAlertSubtitle">Needs schedule &amp; Summons Server assignment.</span>
                </div>
                <button type="button" class="btn-clerk-alert-cta" id="btnShowNeedsPaanyaya">
                    Show Needs Paanyaya &rarr;
                </button>
            </div>

            <!-- 2. Create Reports Strip -->
            <div class="clerk-shortcuts-strip" aria-label="Create Reports">
                <span class="clerk-shortcuts-label">Create Reports</span>
                <div class="clerk-shortcuts-actions">
                    <a href="../reports/report-list.php" class="clerk-shortcut-btn" id="btnClerkPrintRepo">
                        <span>LTIA &amp; Transmittals</span>
                    </a>
                    <a href="../reports/report-list.php?type=monthly" class="clerk-shortcut-btn" id="btnClerkMonthlyReport">
                        <span>Monthly Report</span>
                    </a>
                    <a href="../reports/report-list.php?type=quarterly" class="clerk-shortcut-btn" id="btnClerkQuarterlyReport">
                        <span>Quarterly Report (Q<?= $currentQuarter ?>)</span>
                    </a>
                </div>
            </div>

            <!-- 3. Four Metric Cards -->
            <section class="clerk-kpi-grid" aria-label="Clerk Operational KPIs">
                <article class="clerk-kpi-card" data-kpi-filter="needs_paanyaya" tabindex="0">
                    <span class="clerk-kpi-label">NEEDS PAANYAYA SETUP</span>
                    <div class="clerk-kpi-row">
                        <strong class="clerk-kpi-value is-amber" id="clerkKpiNeedsPaanyaya"><?= $needsSetupCount ?></strong>
                    </div>
                </article>

                <article class="clerk-kpi-card" data-kpi-filter="mediation" tabindex="0">
                    <span class="clerk-kpi-label">ACTIVE MEDIATION</span>
                    <div class="clerk-kpi-row">
                        <strong class="clerk-kpi-value is-blue" id="sysMetricMediation">—</strong>
                    </div>
                </article>

                <article class="clerk-kpi-card" data-kpi-filter="conciliation" tabindex="0">
                    <span class="clerk-kpi-label">ACTIVE CONCILIATION</span>
                    <div class="clerk-kpi-row">
                        <strong class="clerk-kpi-value is-teal" id="sysMetricConciliation">—</strong>
                    </div>
                </article>

                <article class="clerk-kpi-card" data-kpi-filter="settled" tabindex="0">
                    <span class="clerk-kpi-label">SETTLED (<span id="clerkKpiSettledPct">0%</span>)</span>
                    <div class="clerk-kpi-row">
                        <div>
                            <strong class="clerk-kpi-value is-green" id="sysMetricSettled">—</strong>
                            <span class="clerk-kpi-denom" id="clerkKpiTotalCases">/ —</span>
                        </div>
                        <a href="../reports/report-list.php" class="clerk-kpi-reports-btn" id="btnClerkKpiReports">Reports &rarr;</a>
                    </div>
                </article>
            </section>

            <!-- 4. Stage Filter & Search Controls -->
            <div class="clerk-filter-search-bar">
                <select id="clerkCaseFilterSelect" class="clerk-filter-select" aria-label="Filter concerns and cases">
                    <option value="all">All Concerns &amp; Cases</option>
                    <option value="needs_paanyaya">Needs Paanyaya Setup</option>
                    <option value="paanyaya">Paanyaya</option>
                    <option value="mediation">Mediation</option>
                    <option value="conciliation">Conciliation</option>
                    <option value="settled">Settled</option>
                </select>

                <input type="search"
                       id="clerkScheduleSearch"
                       class="clerk-search-input"
                       placeholder="Search ref #, party, narrative..."
                       aria-label="Search concerns, cases, or parties">
            </div>

            <!-- 5. Two-Column Main Workspace -->
            <div class="clerk-workspace-grid">
                <!-- Left Column: Today's Schedule + Paanyaya Setup Queue -->
                <div class="clerk-workspace-main">
                    <section class="clerk-schedule-panel" id="clerkAgendaPanel" aria-labelledby="clerkTodayScheduleTitle">
                        <div class="clerk-schedule-head">
                            <div>
                                <h2 class="clerk-schedule-title" id="clerkTodayScheduleTitle">
                                    Today's Schedule (<span id="clerkTodayDateText"><?= htmlspecialchars($todayIso, ENT_QUOTES, 'UTF-8') ?></span>)
                                </h2>
                                <p class="clerk-schedule-sub" id="clerkTodayScheduleSub">
                                    Showing only Paanyaya, Mediation &amp; Conciliation scheduled for today
                                </p>
                            </div>
                            <button type="button"
                                    class="btn-pb-unavailable-batch"
                                    id="btnPbUnavailableBatchClerk"
                                    onclick="triggerPbUnavailableBatch()"
                                    title="Punong Barangay Unavailable: Batch reschedule today's hearings to next Tuesday"
                                    style="font-size: 0.76rem; padding: 6px 11px;">
                                Punong Barangay Unavailable
                            </button>
                        </div>

                        <div class="clerk-schedule-pills" role="tablist" aria-label="Schedule category filter">
                            <button type="button" class="btn-agenda-filter active" data-filter="all">
                                All Today (<span id="badgeFilterAll">0</span>)
                            </button>
                            <button type="button" class="btn-agenda-filter" data-filter="paanyaya">
                                Paanyaya (<span id="badgeFilterPaanyaya">0</span>)
                            </button>
                            <button type="button" class="btn-agenda-filter" data-filter="mediation">
                                Mediation (<span id="badgeFilterMediation">0</span>)
                            </button>
                            <button type="button" class="btn-agenda-filter" data-filter="conciliation">
                                Conciliation (<span id="badgeFilterConciliation">0</span>)
                            </button>
                        </div>

                        <div id="clerkAgendaStream" aria-live="polite">
                            <div class="clerk-schedule-empty">Loading today's schedule...</div>
                        </div>

                        <div id="clerkUpcomingCasesPanel" class="clerk-upcoming-panel" hidden>
                            <div style="display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;">
                                <strong style="font-size: 0.9rem; color: #0f172a;">All Upcoming Scheduled Sessions</strong>
                                <button type="button" id="btnCloseUpcomingCases" style="border: 1px solid #cbd5e1; background: #fff; color: #334155; border-radius: 6px; padding: 4px 10px; font-size: 0.76rem; font-weight: 600; cursor: pointer;">Hide</button>
                            </div>
                            <div id="clerkUpcomingCasesList" class="clerk-upcoming-list"></div>
                        </div>
                    </section>

                    <!-- LISO-Approved Paanyaya Next Actions / Setup Queue (Paginated Latest-First) -->
                    <?php
                    $queueActionCount = 0;
                    $queueWaitingCount = 0;
                    foreach ($paanyayaQueue as $qRow) {
                        if (!empty($qRow['awaiting_server'])) {
                            $queueWaitingCount++;
                        } else {
                            $queueActionCount++;
                        }
                    }
                    $pqPerPage = 5;
                    $pqTotal = count($paanyayaQueue);
                    $pqTotalPages = max(1, (int) ceil($pqTotal / $pqPerPage));
                    $pqInitialPage = max(1, min($pqTotalPages, (int) ($_GET['pq_page'] ?? 1)));
                    ?>
                    <section class="paanyaya-preparation paanyaya-queue-card" id="clerkPaanyayaPreparation" aria-labelledby="paanyaya-queue-title" data-page-size="<?= $pqPerPage ?>" data-initial-page="<?= $pqInitialPage ?>">
                        <div class="paanyaya-queue-header">
                            <div class="paanyaya-queue-heading">
                                <p class="liso-availability-eyebrow">Stage 0 &middot; LISO-Approved Workflow</p>
                                <div class="paanyaya-queue-title-row">
                                    <h2 id="paanyaya-queue-title">Paanyaya next actions</h2>
                                    <span class="paanyaya-queue-count-pill"><?= $pqTotal ?> total</span>
                                </div>
                                <p class="paanyaya-queue-subtitle">LISO-approved pre-mediation invitations, server deliveries, and dialogue follow-ups ordered newest to oldest.</p>
                            </div>
                            <?php if (!$paanyayaQueueUnavailable && $paanyayaQueue): ?>
                                <div class="paanyaya-queue-summary-pills" aria-label="Paanyaya queue summary">
                                    <?php if ($queueActionCount > 0): ?>
                                        <span class="pq-summary-pill is-action">
                                            <span class="pq-dot" aria-hidden="true"></span>
                                            <?= $queueActionCount ?> Action Needed
                                        </span>
                                    <?php endif; ?>
                                    <?php if ($queueWaitingCount > 0): ?>
                                        <span class="pq-summary-pill is-waiting">
                                            <span class="pq-dot" aria-hidden="true"></span>
                                            <?= $queueWaitingCount ?> Awaiting Server
                                        </span>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <?php if ($paanyayaQueueUnavailable): ?>
                            <div class="paanyaya-queue-empty is-error" role="alert">
                                The Paanyaya queue is currently unavailable. Please refresh or check database connectivity.
                            </div>
                        <?php elseif (!$paanyayaQueue): ?>
                            <div class="paanyaya-queue-empty">
                                <span class="pq-empty-icon" aria-hidden="true">&#10003;</span>
                                <div>
                                    <strong>All caught up</strong>
                                    <span>No LISO-approved complaints are currently waiting for Paanyaya preparation or follow-up.</span>
                                </div>
                            </div>
                        <?php else: ?>
                            <ul class="paanyaya-queue-list" id="paanyayaQueueList">
                                <?php foreach ($paanyayaQueue as $pqIdx => $intake):
                                    $actionText = (string) ($intake['next_action'] ?? 'Pending');
                                    $isWaiting = !empty($intake['awaiting_server']);
                                    $isUrgent = !$isWaiting && (
                                        str_contains($actionText, 'expired')
                                        || str_contains($actionText, 'Reschedule')
                                        || str_contains($actionText, 'Retry')
                                    );
                                    $toneClass = $isUrgent ? 'is-urgent' : ($isWaiting ? 'is-waiting' : 'is-ready');
                                    $invNum = (int) ($intake['invitation_number'] ?? 1);
                                    $refText = (string) ($intake['intake_reference'] ?: ('Intake #' . (int) $intake['complaint_id']));
                                    $apptRaw = (string) ($intake['appointment_at'] ?? '');
                                    $apptLabel = '';
                                    if ($apptRaw !== '') {
                                        $apptTs = strtotime($apptRaw);
                                        if ($apptTs !== false) {
                                            $apptLabel = date('M j, Y · g:i A', $apptTs);
                                        }
                                    }
                                    $itemPage = (int) floor($pqIdx / $pqPerPage) + 1;
                                    $targetSection = (string) ($intake['target_section'] ?? 'paanyaya-preparation');
                                    $cidVal = (int) $intake['complaint_id'];
                                    if (!$isWaiting && in_array($actionText, ['Prepare invitation', 'Prepare second invitation', 'Review invitation for release'], true)) {
                                        $href = '../complaints/paanyaya-letter.php?id=' . $cidVal . '&inv=' . $invNum . '&return=dashboard';
                                    } elseif (!$isWaiting && $actionText === 'Record dialogue minutes') {
                                        $href = '../complaints/paanyaya-dialogue.php?id=' . $cidVal . '&inv=' . $invNum . '&return=dashboard';
                                    } else {
                                        $href = '../complaints/complaint-details.php?id=' . $cidVal . '#' . htmlspecialchars($targetSection, ENT_QUOTES, 'UTF-8');
                                    }
                                    $searchBlob = strtolower($refText . ' ' . (string) ($intake['complaint_title'] ?? '') . ' ' . $actionText);
                                    $needsSetupFlag = (!$isWaiting && ($intake['service_outcome'] ?? '') !== 'Delivered') ? '1' : '0';
                                ?>
                                    <li class="paanyaya-queue-item <?= $toneClass ?>"
                                        data-pq-page="<?= $itemPage ?>"
                                        data-needs-setup="<?= $needsSetupFlag ?>"
                                        data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>"
                                        <?= $itemPage !== $pqInitialPage ? ' hidden' : '' ?>>
                                        <a href="<?= $href ?>" class="paanyaya-queue-link">
                                            <div class="pq-main">
                                                <div class="pq-meta-row">
                                                    <span class="pq-ref-badge"><?= htmlspecialchars($refText, ENT_QUOTES, 'UTF-8') ?></span>
                                                    <span class="pq-stage-badge <?= $invNum === 2 ? 'is-second' : '' ?>">
                                                        <?= $invNum === 2 ? '2nd Paanyaya' : '1st Paanyaya' ?>
                                                    </span>
                                                    <?php if ($apptLabel !== ''): ?>
                                                        <span class="pq-appt-meta<?= !empty($intake['appointment_passed']) && !$isWaiting && ($intake['service_outcome'] ?? '') !== 'Delivered' ? ' is-overdue' : '' ?>">
                                                            <?= htmlspecialchars($apptLabel, ENT_QUOTES, 'UTF-8') ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="pq-title">
                                                    <?= htmlspecialchars((string) ($intake['complaint_title'] ?? ''), ENT_QUOTES, 'UTF-8') ?>
                                                </div>
                                            </div>
                                            <div class="pq-action-wrap">
                                                <span class="pq-action-pill <?= $toneClass ?>">
                                                    <span class="pq-dot" aria-hidden="true"></span>
                                                    <span><?= htmlspecialchars($actionText, ENT_QUOTES, 'UTF-8') ?></span>
                                                    <span aria-hidden="true">&rarr;</span>
                                                </span>
                                            </div>
                                        </a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                            <?php if ($pqTotalPages > 1):
                                $startItem = (($pqInitialPage - 1) * $pqPerPage) + 1;
                                $endItem = min($pqTotal, $pqInitialPage * $pqPerPage);
                            ?>
                                <nav class="paanyaya-queue-pagination" id="paanyayaQueuePagination" aria-label="Paanyaya queue pagination">
                                    <span class="pq-page-info" id="paanyayaQueuePageInfo">Showing <?= $startItem ?>–<?= $endItem ?> of <?= $pqTotal ?></span>
                                    <div class="pq-page-controls" id="paanyayaQueuePageControls">
                                        <button type="button" class="pq-page-btn" id="pqPrevBtn" <?= $pqInitialPage <= 1 ? 'disabled' : '' ?>>&larr; Prev</button>
                                        <?php for ($p = 1; $p <= $pqTotalPages; $p++): ?>
                                            <button type="button" class="pq-page-num<?= $p === $pqInitialPage ? ' is-active' : '' ?>" data-page="<?= $p ?>"<?= $p === $pqInitialPage ? ' aria-current="page"' : '' ?>><?= $p ?></button>
                                        <?php endfor; ?>
                                        <button type="button" class="pq-page-btn" id="pqNextBtn" <?= $pqInitialPage >= $pqTotalPages ? 'disabled' : '' ?>>Next &rarr;</button>
                                    </div>
                                </nav>
                            <?php endif; ?>
                        <?php endif; ?>
                    </section>
                </div>

                <!-- Right Column: Hearing Calendar & Delivery & Case Updates -->
                <aside class="clerk-workspace-side" aria-label="Calendar and recent updates">
                    <div class="clerk-side-card mini-calendar-card" id="miniCalendarCard">
                        <div class="mini-cal-header">
                            <h3 class="mini-cal-title">Hearing Calendar</h3>
                            <div class="mini-cal-nav">
                                <button type="button" id="dashCalPrevBtn" class="btn-cal-nav" title="Previous month" aria-label="Previous month">&lsaquo;</button>
                                <span id="dashCalMonthDisplay" class="cal-month-label"><?= date('M Y') ?></span>
                                <button type="button" id="dashCalNextBtn" class="btn-cal-nav" title="Next month" aria-label="Next month">&rsaquo;</button>
                            </div>
                        </div>

                        <div class="mini-cal-weekdays" aria-hidden="true">
                            <span>S</span><span>M</span><span>T</span><span>W</span><span>T</span><span>F</span><span>S</span>
                        </div>
                        <div class="mini-cal-grid" id="dashboardCalendarGrid"></div>

                        <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px; padding-top: 10px; border-top: 1px solid #f1f5f9;">
                            <button type="button" id="dashCalTodayBtn" style="font-size: 0.76rem; font-weight: 700; color: #0f172a; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 4px 10px; cursor: pointer;">Today</button>
                            <a href="../hearings/calendar.php" class="clerk-full-cal-link">Full calendar &rarr;</a>
                        </div>
                    </div>

                    <div class="clerk-side-card" id="clerkDeliveryUpdatesCard">
                        <div class="clerk-side-head">
                            <h3 class="clerk-side-title">Delivery &amp; Case Updates</h3>
                        </div>
                        <div id="clerkDeliveryUpdatesList" class="clerk-delivery-list" aria-live="polite">
                            <div style="font-size: 0.82rem; color: #64748b; padding: 8px 0;">Loading updates...</div>
                        </div>
                    </div>
                </aside>
            </div>

        </section>

    </div>

</div>

<!-- Quick Attendance / Check-In Modal -->
<div id="quickDashboardAttendanceModal" class="report-modal-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="quickAttendanceModalTitle">
    <div class="report-modal-container" style="max-width: 640px;">
        <header class="report-modal-header" style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; background: #f8fafc;">
            <div class="modal-header-info">
                <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px;">
                    <span class="report-modal-badge" style="background:#e0e7ff; color:#3730a3; font-weight:700;">Lupon Court Session</span>
                    <span id="quickAttCaseNumBadge" style="font-size:11.5px; font-weight:700; color:#475569; background:#f1f5f9; padding:2px 8px; border-radius:4px;">Case #</span>
                </div>
                <h2 class="report-modal-title" id="quickAttendanceModalTitle" style="font-size:1.15rem; margin:0; color:#0f172a;">Quick Attendance / Check-In</h2>
                <p class="report-modal-sub" id="quickAttendanceModalSub" style="margin:2px 0 0; font-size:0.8rem; color:#64748b;" data-en="Record each party's attendance before starting the session" data-tl="Itala ang pagdalo ng bawat panig bago simulan ang sesyon">Record each party's attendance before starting the session</p>
            </div>
            <button type="button" class="btn-modal-close" id="quickAttCloseBtn" aria-label="Close modal" style="font-size:1.4rem; cursor:pointer; background:none; border:none; color:#64748b;">&times;</button>
        </header>

        <div class="report-modal-body" style="padding: 20px; max-height: 70vh; overflow-y: auto;">
            <input type="hidden" id="quickAttHearingId" value="">
            <div style="background: #f1f5f9; border-radius: 8px; padding: 10px 14px; margin-bottom: 18px; font-size: 0.83rem; color: #334155; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                <div><strong id="quickAttHearingType">Mediation Hearing</strong> &middot; <span id="quickAttHearingTime">1:00 PM</span></div>
                <div style="color: #64748b; font-size: 0.8rem;"><span id="quickAttHearingVenue">Lupon Court Room</span></div>
            </div>
            <div id="quickAttPartiesContainer" style="display: flex; flex-direction: column; gap: 12px;"></div>
            <div style="margin-top: 12px;">
                <label for="quickAttRemarks" style="display: block; font-size: 0.82rem; font-weight: 700; color: #0f172a; margin-bottom: 6px;">
                    Delay Remarks (Optional)
                </label>
                <textarea id="quickAttRemarks" rows="2" placeholder="Enter a reason if the session started late or was delayed..." data-en-placeholder="Enter a reason if the session started late or was delayed..." data-tl-placeholder="Maglagay ng dahilan kung nahuli o naantala ang pagsisimula..." style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.85rem; box-sizing: border-box; font-family: inherit; resize: vertical;"></textarea>
            </div>
        </div>

        <footer class="report-modal-footer" style="padding: 14px 20px; display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid #e2e8f0; background: #f8fafc;">
            <button type="button" class="btn-modal-close-footer" id="quickAttCancelBtn" style="padding: 7px 16px; font-size: 0.85rem; font-weight: 600; border: 1px solid #cbd5e1; background: #fff; border-radius: 6px; cursor: pointer; color: #475569;" data-en="Cancel" data-tl="Kanselahin">Cancel</button>
            <button type="button" id="quickAttSaveBtn" style="padding: 7px 18px; font-size: 0.85rem; font-weight: 600; border: none; background: #0f172a; color: #fff; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;" data-en="Save Attendance" data-tl="I-save ang Attendance">
                Save Attendance
            </button>
        </footer>
    </div>
</div>

<script src="../../assets/js/docket-drag-schedule.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/docket-drag-schedule.js'); ?>"></script>
<script src="../../assets/js/clerk-dashboard.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/clerk-dashboard.js'); ?>"></script>
<script>
(() => {
    const section = document.getElementById('clerkPaanyayaPreparation');
    const list = document.getElementById('paanyayaQueueList');
    const controls = document.getElementById('paanyayaQueuePageControls');
    const infoEl = document.getElementById('paanyayaQueuePageInfo');
    if (!section || !list || !controls) return;

    const items = Array.from(list.querySelectorAll('.paanyaya-queue-item'));
    const pageSize = Math.max(1, parseInt(section.dataset.pageSize || '5', 10) || 5);
    const totalItems = items.length;
    const totalPages = Math.max(1, Math.ceil(totalItems / pageSize));
    if (totalPages <= 1) return;

    let currentPage = Math.min(totalPages, Math.max(1, parseInt(section.dataset.initialPage || '1', 10) || 1));

    const buildPageList = (active, max) => {
        if (max <= 7) {
            return Array.from({ length: max }, (_, idx) => idx + 1);
        }
        const pages = [1];
        if (active > 3) pages.push('ellipsis');
        const start = Math.max(2, active - 1);
        const end = Math.min(max - 1, active + 1);
        for (let p = start; p <= end; p++) pages.push(p);
        if (active < max - 2) pages.push('ellipsis');
        pages.push(max);
        return pages;
    };

    const renderPage = (nextPage, syncHistory = false) => {
        currentPage = Math.min(totalPages, Math.max(1, nextPage));
        const startIdx = (currentPage - 1) * pageSize;
        const endIdx = Math.min(totalItems, startIdx + pageSize);

        items.forEach((li, idx) => {
            li.hidden = !(idx >= startIdx && idx < endIdx);
        });

        if (infoEl) {
            infoEl.textContent = `Showing ${startIdx + 1}–${endIdx} of ${totalItems}`;
        }

        controls.replaceChildren();

        const prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.id = 'pqPrevBtn';
        prevBtn.className = 'pq-page-btn';
        prevBtn.textContent = '← Prev';
        prevBtn.disabled = currentPage <= 1;
        prevBtn.addEventListener('click', () => renderPage(currentPage - 1, true));
        controls.appendChild(prevBtn);

        buildPageList(currentPage, totalPages).forEach((entry) => {
            if (entry === 'ellipsis') {
                const span = document.createElement('span');
                span.className = 'pq-page-ellipsis';
                span.textContent = '…';
                span.setAttribute('aria-hidden', 'true');
                controls.appendChild(span);
                return;
            }
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = `pq-page-num${entry === currentPage ? ' is-active' : ''}`;
            btn.dataset.page = String(entry);
            btn.textContent = String(entry);
            if (entry === currentPage) {
                btn.setAttribute('aria-current', 'page');
            } else {
                btn.addEventListener('click', () => renderPage(entry, true));
            }
            controls.appendChild(btn);
        });

        const nextBtn = document.createElement('button');
        nextBtn.type = 'button';
        nextBtn.id = 'pqNextBtn';
        nextBtn.className = 'pq-page-btn';
        nextBtn.textContent = 'Next →';
        nextBtn.disabled = currentPage >= totalPages;
        nextBtn.addEventListener('click', () => renderPage(currentPage + 1, true));
        controls.appendChild(nextBtn);

        if (syncHistory && window.history?.replaceState) {
            const url = new URL(window.location.href);
            if (currentPage === 1) {
                url.searchParams.delete('pq_page');
            } else {
                url.searchParams.set('pq_page', String(currentPage));
            }
            window.history.replaceState({}, '', url.toString());
        }
    };

    renderPage(currentPage, false);
})();
</script>

<?php include '../../layouts/footer.php'; ?>
