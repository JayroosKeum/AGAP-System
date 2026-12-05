<?php
require_once '../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

// Enforce access control: Admin (1), Lupon Clerk (2), and Lupon Member (3)
if (!isset($_SESSION['user_id']) || !in_array((int) ($_SESSION['role_id'] ?? 0), [1, 2, 3], true)) {
    header('Location: ../auth/login.php');
    exit;
}

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/services/PiiCryptoService.php';

$roleId = (int) ($_SESSION['role_id'] ?? 0);
$userId = (int) ($_SESSION['user_id'] ?? 0);
$officerName = trim((string) ($_SESSION['full_name'] ?? ''));
if ($officerName === '' && $userId > 0) {
    try {
        $db = (new Database())->connect();
        $uStmt = $db->prepare('SELECT first_name, last_name, username FROM users WHERE user_id = ? LIMIT 1');
        $uStmt->execute([$userId]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $uRow = PiiCryptoService::decryptPayload($uRow);
            $officerName = trim(implode(' ', array_filter([
                $uRow['first_name'] ?? '',
                ($uRow['last_name'] ?? '') !== '-' ? ($uRow['last_name'] ?? '') : '',
            ])));
            if ($officerName === '') {
                $officerName = (string) ($uRow['username'] ?? 'Lupon Member');
            }
        }
    } catch (Throwable $e) {
        $officerName = 'Lupon Member';
    }
}
if ($officerName === '') {
    $officerName = 'Lupon Member';
}

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/lupon-dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/lupon-dashboard.css'); ?>">

<div class="dashboard-layout lupon-senior-view">

    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content liso-light-canvas">

        <?php include '../../layouts/navbar.php'; ?>

        <div class="liso-dash-shell">
            <section class="liso-dash-card">
                <!-- Header Row -->
                <header class="liso-dash-header">
                    <div>
                        <h1>
                            Lupon / LISO Dashboard — <?= htmlspecialchars($officerName, ENT_QUOTES, 'UTF-8') ?>
                            <span class="liso-header-duty-tag">(Duty: <span id="lisoHeaderDutyDay">...</span>)</span>
                        </h1>
                        <p class="liso-dash-subtitle">
                            Blotters forwarded to LISO on your assigned duty day, plus cases you approved for Paanyaya and scheduled hearings.
                        </p>
                    </div>
                    <a href="../complaints/liso-completed-screenings.php" class="liso-cta-btn">
                        Open Cases &amp; Assignments &rarr;
                    </a>
                </header>

                <!-- Two-Card Overview Row -->
                <div class="liso-overview-grid">
                    <!-- Left Overview Card -->
                    <section class="liso-subcard" aria-label="LISO Duty & Screening Overview">
                        <div class="liso-subcard-head">
                            <div>
                                <h2>LISO Duty &amp; Screening Overview</h2>
                                <p>Blotters forwarded on your duty day &amp; scheduled Paanyaya / Conciliation</p>
                            </div>
                            <span class="liso-duty-pill">Duty: <strong id="lisoOverviewDutyDay">...</strong></span>
                        </div>

                        <div class="liso-stat-grid">
                            <button type="button" class="liso-stat-tile" data-stream-filter="awaiting">
                                <span class="liso-stat-label">Awaiting (<span id="lisoAwaitingDayLabel">Duty</span>)</span>
                                <strong class="liso-stat-value is-amber" id="kpiAwaitingScreening">0</strong>
                            </button>
                            <button type="button" class="liso-stat-tile" data-stream-filter="scheduled">
                                <span class="liso-stat-label">Scheduled on Duty</span>
                                <strong class="liso-stat-value is-blue" id="kpiScheduledOnDuty">0</strong>
                            </button>
                            <button type="button" class="liso-stat-tile" data-stream-filter="approved">
                                <span class="liso-stat-label">Approved for Paanyaya</span>
                                <strong class="liso-stat-value is-green" id="kpiApprovedPaanyaya">0</strong>
                            </button>
                            <button type="button" class="liso-stat-tile is-selected" data-stream-filter="all">
                                <span class="liso-stat-label">Total Visible</span>
                                <strong class="liso-stat-value" id="kpiTotalVisible">0</strong>
                            </button>
                        </div>
                    </section>

                    <!-- Right Duty Day & LISO Availability Card -->
                    <aside class="liso-subcard liso-duty-aside" aria-label="Assigned Duty Day">
                        <div>
                            <div class="liso-aside-kicker">Assigned Duty Day</div>
                            <div class="liso-aside-sub">Set by Admin</div>
                            <div class="liso-aside-day" id="dutyDayDisplay">Loading...</div>
                            <div class="liso-aside-meta" id="dutyDayDisplaySub">Checking assigned schedule…</div>
                        </div>

                        <div class="liso-aside-actions">
                            <a href="../complaints/liso-completed-screenings.php" class="liso-cta-btn liso-cta-block">
                                Open LISO Cases &rarr;
                            </a>
                            <?php if ($roleId === 3): ?>
                                <div class="liso-duty-toggle-box">
                                    <p id="lisoDutyStatus" class="liso-duty-mini-status" aria-live="polite">Checking duty status…</p>
                                    <div class="liso-duty-toggle-btns">
                                        <button type="button" class="liso-mini-btn is-start" id="btnLisoDutyStart">LISO Duty: OFF &middot; Go ON</button>
                                        <button type="button" class="liso-mini-btn is-end" id="btnLisoDutyEnd" hidden>LISO Duty: ON ✓ &middot; Go OFF</button>
                                    </div>
                                </div>
                            <?php endif; ?>
                        </div>
                    </aside>
                </div>

                <!-- Filter & Search Bar -->
                <div class="liso-stream-toolbar">
                    <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                        <select id="luponStreamFilter" class="liso-select" aria-label="Filter stream">
                            <option value="all">All Concerns &amp; Cases</option>
                            <option value="awaiting">Awaiting Screening (Duty Day)</option>
                            <option value="scheduled">Scheduled on Duty</option>
                            <option value="approved">Approved for Paanyaya</option>
                        </select>
                        <span id="luponStreamCountLabel" style="font-size:0.8rem; color:#64748b; font-weight:600;"></span>
                    </div>
                    <input type="search" id="luponStreamSearch" class="liso-search-input" placeholder="Search ref #, party, narrative..." aria-label="Search LISO stream">
                </div>

                <!-- Duty Day Action & Schedule Stream / LISO Jurisdiction Queue -->
                <section id="jurisdictionQueue" aria-labelledby="luponStreamHeading" style="scroll-margin-top: 84px;">
                    <h2 id="luponStreamHeading" class="liso-section-heading">
                        Duty Day Action &amp; Schedule Stream (<span id="luponStreamDutyDayHeading">...</span>)
                    </h2>
                    <div id="luponActionStream" class="liso-action-stream" aria-live="polite">
                        <div class="agap-skeleton agap-skeleton--compact" role="status" aria-label="Loading duty day stream">
                            <span class="agap-skeleton-line"></span>
                            <span class="agap-skeleton-line" style="width:78%"></span>
                            <span class="agap-skeleton-line" style="width:60%"></span>
                        </div>
                    </div>
                </section>
            </section>

            <!-- Compact Pangkat & Hearing Calendar Section (Preserves Full Conciliation Workflow & Dossier Preview) -->
            <section class="liso-dash-card" id="assignedCasesSection" aria-label="Assigned Pangkat Cases and Hearing Calendar">
                <div class="liso-subcard-head" style="margin-bottom:14px;">
                    <div>
                        <h2 style="font-size:1.08rem;">Pangkat Conciliation &amp; Duty Hearings</h2>
                        <p>Active cases assigned to you as Chairperson, Secretary, or Member with one-click Digital Case Dossier access.</p>
                    </div>
                    <div style="display:flex; gap:8px; flex-wrap:wrap;">
                        <span class="lupon-panel-badge" id="dutyHearingsCountBadge">0 Schedules</span>
                        <span class="lupon-panel-badge" id="assignedCasesCountBadge">0 Cases</span>
                    </div>
                </div>

                <div class="lupon-main-layout">
                    <section class="lupon-panel-card" aria-label="My Duty Day Hearing Calendar">
                        <div class="lupon-panel-header">
                            <div class="lupon-panel-title-wrap">
                                <h3>My Duty Day Hearing Calendar</h3>
                            </div>
                        </div>
                        <div class="duty-hearings-stream" id="luponDutyHearingsContainer">
                            <div class="agap-skeleton" role="status" aria-label="Loading duty day hearings"><span class="agap-skeleton-line"></span><span class="agap-skeleton-line" style="width:82%"></span></div>
                        </div>
                    </section>

                    <section class="lupon-panel-card" aria-label="My Assigned Pangkat Cases">
                        <div class="lupon-panel-header">
                            <div class="lupon-panel-title-wrap">
                                <h3>My Assigned Pangkat Cases</h3>
                            </div>
                        </div>
                        <div class="pangkat-cases-grid" id="luponAssignedCasesContainer">
                            <div class="agap-skeleton" role="status" aria-label="Loading assigned Pangkat cases"><span class="agap-skeleton-line"></span><span class="agap-skeleton-line" style="width:80%"></span></div>
                        </div>
                    </section>
                </div>
            </section>
        </div>
    </div>
</div>

<!-- Digital Case Dossier Modal -->
<div id="digitalCaseDossierModal" class="dossier-modal-overlay" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="dossierModalTitle">
    <div class="dossier-modal-container">
        <header class="dossier-modal-header">
            <div>
                <div style="display: flex; align-items: center; gap: 10px; margin-bottom: 2px;">
                    <h2 class="dossier-modal-title" id="dossierModalTitle">
                        Digital Case Dossier
                    </h2>
                    <span id="dossierModalCaseNumber" style="background:#3b82f6; color:#fff; font-size:0.85rem; font-weight:800; padding:3px 10px; border-radius:6px;">Case #</span>
                </div>
                <p class="dossier-modal-sub" id="dossierModalSub">Quick review of complaint details, parties, contact information, and prior agreements</p>
            </div>
            <button type="button" class="dossier-close-btn" id="dossierCloseBtn" aria-label="Close Dossier">&times;</button>
        </header>

        <div class="dossier-modal-body" id="dossierModalBody">
            <div style="padding: 30px; text-align: center; color: #64748b; font-size: 1rem;">Loading full case dossier...</div>
        </div>

        <footer class="dossier-modal-footer">
            <button type="button" class="btn-lupon-touch btn-secondary" id="dossierPrintBtn">
                Print Dossier
            </button>
            <button type="button" class="btn-lupon-touch" id="dossierCloseFooterBtn">
                Close
            </button>
        </footer>
    </div>
</div>

<script src="../../assets/js/lupon-dashboard.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/lupon-dashboard.js'); ?>"></script>
<?php if ($roleId === 3): ?>
    <script src="../../assets/js/liso-duty.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/liso-duty.js'); ?>"></script>
<?php endif; ?>

<?php include '../../layouts/footer.php'; ?>
