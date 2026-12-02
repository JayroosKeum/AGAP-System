<?php
require_once '../../../backend/services/SecurityBootstrap.php';
require_once '../../../backend/services/BlockOptions.php';
SecurityBootstrap::startSession();

// Enforce strict Summons Server access control on the field dispatch dashboard
$sessionRoleId = (int) ($_SESSION['role_id'] ?? 0);
$sessionRoleName = (string) ($_SESSION['role_name'] ?? '');
if (!isset($_SESSION['user_id']) || ($sessionRoleId !== 4 && $sessionRoleName !== 'Summons Server')) {
    if ($sessionRoleId === 1) {
        header('Location: admin-dashboard.php', true, 303);
    } elseif ($sessionRoleId === 2) {
        header('Location: clerk-dashboard.php', true, 303);
    } elseif ($sessionRoleId === 3) {
        header('Location: lupon-dashboard.php', true, 303);
    } elseif ($sessionRoleName === 'BPSO') {
        header('Location: bpso-dashboard.php', true, 303);
    } elseif (in_array($sessionRoleName, ['Barangay Secretary', 'Secretary'], true)) {
        header('Location: secretary-dashboard.php', true, 303);
    } else {
        header('Location: ../auth/login.php', true, 303);
    }
    exit;
}

$serverDisplayName = trim((string) ($_SESSION['full_name'] ?? ''));
if ($serverDisplayName === '' && !empty($_SESSION['user_id'])) {
    try {
        require_once '../../../backend/config/database.php';
        require_once '../../../backend/services/PiiCryptoService.php';
        $srvDb = (new Database())->connect();
        $uStmt = $srvDb->prepare('SELECT first_name, last_name, username FROM users WHERE user_id = ? LIMIT 1');
        $uStmt->execute([(int) $_SESSION['user_id']]);
        $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if ($uRow) {
            $uRow = PiiCryptoService::decryptPayload($uRow);
            $serverDisplayName = trim(implode(' ', array_filter([
                $uRow['first_name'] ?? '',
                ($uRow['last_name'] ?? '') !== '-' ? ($uRow['last_name'] ?? '') : '',
            ])));
            if ($serverDisplayName === '') {
                $serverDisplayName = (string) ($uRow['username'] ?? '');
            }
        }
    } catch (Throwable $e) {
        $serverDisplayName = '';
    }
}
if ($serverDisplayName === '') {
    $serverDisplayName = trim((string) ($_SESSION['username'] ?? 'Summons Server'));
}

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/server-dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/server-dashboard.css'); ?>">

<div class="dashboard-layout">

    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">

        <?php include '../../layouts/navbar.php'; ?>

        <section class="dashboard-overview server-dispatch-view srv-shell" id="serverDispatchRoot" aria-label="Summons &amp; Field Dispatch">
            <div class="srv-shell-card">
                <!-- ── 1. Dashboard Header ────────────────────────────────────────── -->
                <header class="dispatch-page-header" id="dispatchPageHeader">
                    <div>
                        <h1 class="dispatch-main-title">Summons Server Dashboard &mdash; <?php echo htmlspecialchars($serverDisplayName, ENT_QUOTES, 'UTF-8'); ?></h1>
                        <p class="srv-subtitle">Pending field deliveries, Officer's Returns, and served notices.</p>
                    </div>
                    <div class="dispatch-header-actions">
                        <a href="../gps/proof-service.php" class="srv-primary-btn">Open Proof of Service &rarr;</a>
                        <button type="button" class="dispatch-header-btn" id="btnMobilePreview" aria-pressed="false" title="Toggle compact mobile field preview">
                            <span aria-hidden="true">📱</span>
                            <span>Mobile</span>
                        </button>
                        <button type="button" class="dispatch-header-btn" id="btnDispatchReset" title="Refresh dispatch tasks">
                            <span aria-hidden="true">&#8635;</span>
                        </button>
                    </div>
                </header>

                <!-- ── 2. Dispatch List Workspace ─────────────────────────────────── -->
                <div id="dispatchListView">
                    <!-- Split Pipeline + Delivery Rate Cards -->
                    <section class="srv-overview-grid" aria-label="Field Dispatch Pipeline">
                        <div class="srv-subcard">
                            <div class="srv-subcard-head">
                                <div>
                                    <h2>Field Dispatch &amp; Service Pipeline</h2>
                                    <p>Paanyaya, KP 8/KP 9 Summons, and optional Settlement Certificates</p>
                                </div>
                                <span class="srv-pipeline-total" id="kpiPipelineTotal">0</span>
                            </div>
                            <div class="srv-stat-grid">
                                <button type="button" class="srv-stat-tile is-selected" data-kpi-filter="pending">
                                    <span class="srv-stat-label">Nakatakda (Pending)</span>
                                    <span class="srv-stat-val is-amber" id="kpiPendingDelivery">0</span>
                                </button>
                                <button type="button" class="srv-stat-tile" data-kpi-filter="served">
                                    <span class="srv-stat-label">Naihatid (Served)</span>
                                    <span class="srv-stat-val is-green" id="kpiServedTotal">0</span>
                                    <span class="srv-stat-sub">Today: <strong id="kpiServedToday">0</strong></span>
                                </button>
                                <button type="button" class="srv-stat-tile" data-kpi-filter="unserved">
                                    <span class="srv-stat-label">Follow-up Needed</span>
                                    <span class="srv-stat-val is-red" id="kpiUnservedFollowup">0</span>
                                </button>
                                <button type="button" class="srv-stat-tile" data-kpi-filter="all">
                                    <span class="srv-stat-label">Total Assigned</span>
                                    <span class="srv-stat-val" id="kpiTotalAssigned">0</span>
                                </button>
                            </div>
                        </div>

                        <div class="srv-subcard srv-rate-card">
                            <div>
                                <div class="srv-subcard-head" style="margin-bottom:6px;">
                                    <div>
                                        <h2>Delivery Rate</h2>
                                        <p id="kpiDeliveryRatio">0 of 0 served</p>
                                    </div>
                                </div>
                                <div class="srv-rate-pct" id="kpiDeliveryPct">0%</div>
                            </div>
                            <a href="../gps/proof-service.php" class="srv-primary-btn" style="width:100%;">Open Field Dispatch &rarr;</a>
                        </div>
                    </section>

                    <!-- Status Filter Strip + Route Dropdown + Search -->
                    <div class="srv-toolbar">
                        <div class="srv-toolbar-left">
                            <select id="purokRouteSelect" class="dispatch-control srv-select" aria-label="Purok Route Filter">
                                <option value="all">All Concerns &amp; Routes</option>
                            </select>
                            <div class="server-status-tabs srv-status-pills" role="tablist" aria-label="Status Filter">
                                <button type="button" class="btn-status-filter active" data-status="pending" role="tab" aria-selected="true">
                                    Pending (<span id="tabCountPending">0</span>)
                                </button>
                                <button type="button" class="btn-status-filter" data-status="served" role="tab" aria-selected="false">
                                    Served (<span id="tabCountServed">0</span>)
                                </button>
                                <button type="button" class="btn-status-filter" data-status="unserved" role="tab" aria-selected="false">
                                    Follow-up (<span id="tabCountUnserved">0</span>)
                                </button>
                                <button type="button" class="btn-status-filter" data-status="all" role="tab" aria-selected="false">
                                    All
                                </button>
                            </div>
                        </div>
                        <input type="search"
                               id="dispatchSearchInput"
                               class="dispatch-control srv-search"
                               placeholder="Search ref #, party, narrative..."
                               aria-label="Search dispatch items by name or case reference">
                    </div>

                    <div class="srv-stream-head">
                        <h3><span id="dispatchStreamHeading">Pending Deliveries</span> (<span id="dispatchStreamCount">0</span>)</h3>
                    </div>

                    <div class="dispatch-tasks-stream" id="dispatchTasksContainer">
                        <div class="agap-skeleton" role="status" aria-label="Loading field dispatch tasks">
                            <span class="agap-skeleton-line"></span>
                            <span class="agap-skeleton-line" style="width:84%"></span>
                            <span class="agap-skeleton-line" style="width:68%"></span>
                        </div>
                    </div>
                </div>

            <!-- ── 3. Service Logging View (Log Service ->) ─────────────────────── -->
            <div id="serviceLoggingView" style="display: none;" aria-label="Service Logging View">
                <div class="logging-back-row">
                    <button type="button" class="dispatch-back-btn" id="btnBackToDispatchList">
                        &larr; Back to Dispatch List
                    </button>
                </div>

                <div class="service-logging-card">
                    <div class="logging-summary-header">
                        <div class="logging-summary-main">
                            <div class="logging-meta-overline" id="logMetaOverline">REF &middot; STAGE &middot; ATTEMPT 1</div>
                            <h2 class="logging-party-heading" id="logPartyHeading">Recipient Name (Role)</h2>
                            <div class="logging-address-line">
                                <span aria-hidden="true">📍</span>
                                <span id="logAddressLine">Address not specified</span>
                            </div>
                        </div>
                        <div class="logging-schedule-pill" id="logSchedulePill">
                            <span aria-hidden="true">🕒</span>
                            <span id="logScheduleText">Today &middot; 4:00 PM</span>
                        </div>
                    </div>

                    <form id="serviceLoggingForm" class="logging-form-body" enctype="multipart/form-data">
                        <input type="hidden" name="delivery_id" id="logDeliveryId" value="">
                        <input type="hidden" name="paanyaya_attempt_id" id="logPaanyayaAttemptId" value="">

                        <div class="logging-field-group">
                            <label for="logOfficerReturn" class="logging-field-label">
                                Log Officer's Return <span class="required-mark">*</span>
                            </label>
                            <select id="logOfficerReturn" name="return_outcome" class="logging-input" required>
                                <option value="served_personal">&#10003; Served Personally (Personal na Naihatid)</option>
                                <option value="served_substituted">Served via Substituted Service (Iniwan sa Kasama sa Bahay)</option>
                                <option value="served_refused">Refused to Sign / Tendered (Tumanggi Lumagda)</option>
                                <option value="unserved_not_found">Unserved &mdash; Address Not Found ('Di Mahanap ang Tirahan)</option>
                                <option value="unserved_moved_out">Unserved &mdash; Party Moved Out (Lumipat na)</option>
                                <option value="unserved_no_one_home">Unserved &mdash; No One Home (Walang Tao sa Bahay)</option>
                                <option value="unserved_out_of_town">Unserved &mdash; Out of Town / Deceased (Wala sa Lugar / Pumanaw)</option>
                            </select>
                        </div>

                        <div class="logging-field-group">
                            <label for="logRecipientName" class="logging-field-label">
                                Pangalan ng Tumanggap / Panig
                            </label>
                            <input type="text"
                                   id="logRecipientName"
                                   name="recipient_name"
                                   class="logging-input"
                                   placeholder="Ilagay ang pangalan ng tumanggap o panig">
                        </div>

                        <div class="logging-field-group">
                            <button type="button" class="logging-attach-btn" id="btnAttachPhotoProof">
                                <span aria-hidden="true">📷</span>
                                <span>Attach Photo Proof</span>
                            </button>
                            <input type="file"
                                   id="logProofFile"
                                   name="proof_file"
                                   accept="image/*"
                                   capture="environment"
                                   style="display: none;">
                            <div id="logPhotoPreviewWrap" class="logging-photo-preview" style="display: none;"></div>
                        </div>

                        <div class="logging-field-group">
                            <label for="logRemarks" class="logging-field-label">
                                Mga Tala ukol sa Paghahatid (Remarks)
                            </label>
                            <textarea id="logRemarks"
                                      name="remarks"
                                      class="logging-textarea"
                                      rows="4"
                                      placeholder="Halimbawa: Personal na tinanggap sa gate ng bahay..."></textarea>
                        </div>

                        <div class="logging-actions-footer">
                            <button type="button" class="logging-btn-secondary" id="btnLogCancel">Cancel</button>
                            <div class="logging-actions-right">
                                <button type="button" class="logging-btn-secondary" id="btnLogSaveDraft">Save Draft</button>
                                <button type="submit" class="logging-btn-primary" id="btnLogSubmitDelivery">
                                    &#10003; Submit Delivery Status
                                </button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>
            </div>
        </section>

    </div>

</div>

<?php BlockOptions::emitClientAssets('../../assets/js/'); ?>
<script src="../../assets/js/server-dashboard.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/server-dashboard.js'); ?>"></script>

<?php include '../../layouts/footer.php'; ?>
