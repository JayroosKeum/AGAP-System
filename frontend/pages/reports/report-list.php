<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../auth/login.php?error=login_required');
    exit;
}

$roleId = (int) ($_SESSION['role_id'] ?? 0);
$roleName = (string) ($_SESSION['role_name'] ?? '');
if (!in_array($roleId, [1, 2], true) && !in_array($roleName, ['Super Administrator', 'Administrator', 'Lupon Clerk'], true)) {
    http_response_code(403);
    exit('Access denied for this role.');
}

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/models/CaseTransmittal.php';

$transmittalQueue = [];
$transmittalError = false;
$trStats = ['total' => 0, 'ready' => 0, 'locked' => 0, 'transmitted' => 0];

try {
    $db = (new Database())->connect();
    $transmittalModel = new CaseTransmittal($db);
    $transmittalQueue = $transmittalModel->listTransmittalQueue((int) $_SESSION['user_id']);
    foreach ($transmittalQueue as $item) {
        $tr = $item['transmittal'] ?? [];
        $trStats['total']++;
        $status = (string) ($tr['status'] ?? 'Pending');
        if (in_array($status, ['Transmitted', 'Acknowledged'], true)) {
            $trStats['transmitted']++;
        } elseif (!empty($tr['is_ready_for_transmittal']) && empty($tr['is_locked']) && empty($tr['is_repudiated'])) {
            $trStats['ready']++;
        } elseif (!empty($tr['is_locked']) && empty($tr['is_repudiated'])) {
            $trStats['locked']++;
        }
    }
} catch (Throwable $e) {
    error_log('LTIA & Transmittals queue load failed: ' . $e->getMessage());
    $transmittalError = true;
}

$activeHubTab = (($_GET['tab'] ?? '') === 'transmittals') ? 'transmittals' : 'reports';
$currentYear = (int) date('Y');

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/dashboard.css') ?>">
<link rel="stylesheet" href="../../assets/css/agap-list-layout.css?v=<?= filemtime(__DIR__ . '/../../assets/css/agap-list-layout.css') ?>">
<link rel="stylesheet" href="../../assets/css/reports.css?v=<?= filemtime(__DIR__ . '/../../assets/css/reports.css') ?>">

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="agap-list-shell">
            <section class="agap-list-card" style="margin-bottom: 18px;">
                <div class="agap-list-header" style="margin-bottom: 12px;">
                    <div class="agap-list-title-wrap">
                        <div class="agap-list-title-row">
                            <h1>LTIA Reports &amp; Court Transmittals</h1>
                            <span class="agap-stage-pill">DILG · RA 7160 Compliance</span>
                        </div>
                        <p class="agap-list-subtitle">
                            Generate official Katarungang Pambarangay LTIA compliance reports, export case registers, and manage 10-day court &amp; DILG transmittal packets.
                        </p>
                    </div>
                </div>

                <div class="reports-hub-tabs" role="tablist" aria-label="Reports and Transmittals sections">
                    <button type="button"
                            class="reports-hub-tab <?= $activeHubTab === 'reports' ? 'active' : '' ?>"
                            role="tab"
                            aria-selected="<?= $activeHubTab === 'reports' ? 'true' : 'false' ?>"
                            data-hub-tab="tabReportsPanel">
                        <span>LTIA &amp; DILG Reports</span>
                    </button>
                    <button type="button"
                            class="reports-hub-tab <?= $activeHubTab === 'transmittals' ? 'active' : '' ?>"
                            role="tab"
                            aria-selected="<?= $activeHubTab === 'transmittals' ? 'true' : 'false' ?>"
                            data-hub-tab="tabTransmittalsPanel">
                        <span>Court &amp; DILG Transmittals</span>
                        <span class="reports-hub-badge" title="<?= $trStats['ready'] ?> ready to transmit"><?= $trStats['ready'] > 0 ? $trStats['ready'] . ' Ready' : $trStats['total'] ?></span>
                    </button>
                </div>
            </section>

            <div class="reports-content">
                <div id="reportMessage" style="display:none;"></div>

                <!-- ===============================================================
                     TAB 1: LTIA & DILG REPORTS
                     =============================================================== -->
                <div id="tabReportsPanel" <?= $activeHubTab === 'reports' ? '' : 'hidden' ?>>
                    <section class="report-card">
                        <div class="report-card-head">
                            <div>
                                <h2>Official DILG / LTIA Printable Forms</h2>
                                <p>Generated directly from docketed case records and signed dispositions in Barangay Tumana.</p>
                            </div>
                        </div>

                        <div class="official-forms-grid">
                            <article class="official-form-tile">
                                <div>
                                    <span class="official-form-code">LTIA Form 06</span>
                                    <h3>Summary of Cases</h3>
                                    <p>Official nature of disputes, Mediation/Conciliation/Arbitration settlements, and unsettled dispositions.</p>
                                </div>
                                <button type="button" class="official-report-launch" data-report-type="form6">Generate Form 06</button>
                            </article>

                            <article class="official-form-tile">
                                <div>
                                    <span class="official-form-code">LTIA Form 08</span>
                                    <h3>Case Record &amp; Settlement Log</h3>
                                    <p>Detailed case-by-case docket register with initial confrontation dates, agreements, and CC/PC/NC compliance.</p>
                                </div>
                                <button type="button" class="official-report-launch" data-report-type="form8">Generate Form 08</button>
                            </article>

                            <article class="official-form-tile">
                                <div>
                                    <span class="official-form-code">KP Monitoring</span>
                                    <h3>Quarterly / Monthly KP Report</h3>
                                    <p>Covering-month Lupon filing statistics, action taken breakdown, and estimated government savings.</p>
                                </div>
                                <button type="button" class="official-report-launch" data-report-type="monitoring">Generate Monitoring</button>
                            </article>

                            <article class="official-form-tile">
                                <div>
                                    <span class="official-form-code">KP Form 20 Series</span>
                                    <h3>Certificate to File Action Log</h3>
                                    <p>Summary of all issued Certificates to File Action (20 / 20-A / 20-B) with reasons and dates encoded.</p>
                                </div>
                                <button type="button" class="official-report-launch" data-report-type="certificate">Generate CFA Report</button>
                            </article>

                            <article class="official-form-tile">
                                <div>
                                    <span class="official-form-code">Council Assembly</span>
                                    <h3>Sangguniang Barangay Brief</h3>
                                    <p>One-page executive memorandum with official Barangay Tumana &amp; Marikina seals ready for council presentation.</p>
                                </div>
                                <button type="button" class="official-report-launch" data-report-type="council-brief">Open Council Brief</button>
                            </article>
                        </div>
                    </section>

                    <section class="report-card">
                        <div class="report-card-head">
                            <div>
                                <h2>Period Summary Preview &amp; Excel Export</h2>
                                <p>Inspect period KPIs, category distribution, and export formatted Excel (`.xlsx`) reports.</p>
                            </div>
                        </div>

                        <form id="reportForm" class="report-filters">
                            <div class="form-group">
                                <label for="reportType">Report Period</label>
                                <select id="reportType" name="type">
                                    <option value="Monthly">Monthly Report</option>
                                    <option value="Quarterly">Quarterly Report</option>
                                    <option value="Annual">Annual Report</option>
                                    <option value="DILG">DILG Summary</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label for="reportYear">Calendar Year</label>
                                <input id="reportYear" name="year" type="number" min="2020" max="2100" value="<?= $currentYear ?>" required>
                            </div>
                            <div class="form-group" id="monthGroup">
                                <label for="reportMonth">Month</label>
                                <select id="reportMonth" name="month"></select>
                            </div>
                            <div class="form-group" id="quarterGroup" hidden>
                                <label for="reportQuarter">Quarter</label>
                                <select id="reportQuarter" name="quarter">
                                    <option value="1">Q1 (Jan – Mar)</option>
                                    <option value="2">Q2 (Apr – Jun)</option>
                                    <option value="3">Q3 (Jul – Sep)</option>
                                    <option value="4">Q4 (Oct – Dec)</option>
                                </select>
                            </div>
                            <div class="report-actions">
                                <button type="submit" class="btn-report-primary">Generate Preview</button>
                                <button type="button" id="btnPrintDilg" class="btn-report-secondary">Print Summary</button>
                                <button type="button" id="exportReport" class="btn-export" disabled>Export Period (.xlsx)</button>
                            </div>
                        </form>

                        <hr style="border:none; border-top:1px solid #e2e8f0; margin:18px 0;">

                        <div class="report-filters">
                            <div class="form-group">
                                <label for="registerStartDate">Case Register From (Optional)</label>
                                <input id="registerStartDate" type="date">
                            </div>
                            <div class="form-group">
                                <label for="registerEndDate">Case Register To (Optional)</label>
                                <input id="registerEndDate" type="date">
                            </div>
                            <div class="report-actions">
                                <button type="button" id="btnExportRegister" class="btn-export">Export 21-Column Case Register (.xlsx)</button>
                            </div>
                        </div>
                    </section>

                    <div id="reportOutput" hidden>
                        <section class="report-card">
                            <div class="report-card-head">
                                <div>
                                    <h2 id="reportTitle">Generated Report</h2>
                                </div>
                            </div>
                            <div id="summaryCards" class="report-summary"></div>
                            <div class="report-grid">
                                <div>
                                    <h3 style="margin:0 0 10px; font-size:0.95rem;">By Case Status</h3>
                                    <div id="statusTotals"></div>
                                </div>
                                <div>
                                    <h3 style="margin:0 0 10px; font-size:0.95rem;">By Dispute Category</h3>
                                    <div id="categoryTotals"></div>
                                </div>
                            </div>
                        </section>

                        <section class="report-card">
                            <div class="report-card-head">
                                <div>
                                    <h2>Docketed Cases in Selected Period</h2>
                                </div>
                            </div>
                            <div class="agap-list-table-wrap">
                                <div class="table-responsive">
                                    <table class="data-table">
                                        <thead>
                                            <tr>
                                                <th>Case No.</th>
                                                <th>Complaint</th>
                                                <th>Category</th>
                                                <th>Type</th>
                                                <th>Status</th>
                                                <th>Docket Date</th>
                                                <th>Hearings</th>
                                                <th>Resolution</th>
                                            </tr>
                                        </thead>
                                        <tbody id="reportCases"></tbody>
                                    </table>
                                </div>
                            </div>
                        </section>
                    </div>
                </div>

                <!-- ===============================================================
                     TAB 2: COURT & DILG TRANSMITTALS
                     =============================================================== -->
                <div id="tabTransmittalsPanel" <?= $activeHubTab === 'transmittals' ? '' : 'hidden' ?>>
                    <div class="report-summary">
                        <div class="summary-card">
                            <strong><?= $trStats['total'] ?></strong>
                            <span>Eligible Resolution Packets</span>
                        </div>
                        <div class="summary-card">
                            <strong style="color:#15803d;"><?= $trStats['ready'] ?></strong>
                            <span>Ready to Transmit</span>
                        </div>
                        <div class="summary-card">
                            <strong style="color:#b45309;"><?= $trStats['locked'] ?></strong>
                            <span>10-Day Finality Hold</span>
                        </div>
                        <div class="summary-card">
                            <strong style="color:#1d4ed8;"><?= $trStats['transmitted'] ?></strong>
                            <span>Transmitted / Acknowledged</span>
                        </div>
                    </div>

                    <section class="report-card">
                        <div class="report-card-head">
                            <div>
                                <h2>Court &amp; DILG Transmittal Packets (RA 7160 Sec. 416 &amp; 419)</h2>
                                <p>Track the statutory 10-working-day finality/repudiation window for settlements and awards, print official transmittal letters, and log MTC/DILG receiving copies.</p>
                            </div>
                        </div>

                        <?php if ($transmittalError): ?>
                            <div class="alert error">Unable to load court transmittal records right now. Please try again later.</div>
                        <?php else: ?>
                            <div class="agap-list-subbar" style="margin-bottom: 14px;">
                                <div class="agap-underline-tabs" role="tablist" aria-label="Transmittal status filters">
                                    <button type="button" class="agap-tab-item tr-filter-tab active" data-tr-filter="all">All <span class="agap-tab-count"><?= $trStats['total'] ?></span></button>
                                    <button type="button" class="agap-tab-item tr-filter-tab" data-tr-filter="ready">Ready to Transmit <span class="agap-tab-count"><?= $trStats['ready'] ?></span></button>
                                    <button type="button" class="agap-tab-item tr-filter-tab" data-tr-filter="locked">10-Day Hold <span class="agap-tab-count"><?= $trStats['locked'] ?></span></button>
                                    <button type="button" class="agap-tab-item tr-filter-tab" data-tr-filter="transmitted">Transmitted <span class="agap-tab-count"><?= $trStats['transmitted'] ?></span></button>
                                </div>
                                <div class="agap-inline-controls">
                                    <div class="agap-inline-search">
                                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                                        <input id="transmittalSearchInput" type="search" placeholder="Search TR #, Case #, party..." autocomplete="off">
                                    </div>
                                </div>
                            </div>

                            <div class="agap-list-table-wrap">
                                <div class="table-responsive">
                                    <table class="data-table" id="transmittalsTable">
                                        <thead>
                                            <tr>
                                                <th>Transmittal / Case</th>
                                                <th>Parties &amp; Dispute</th>
                                                <th>Instrument</th>
                                                <th>Finality Window</th>
                                                <th>Status</th>
                                                <th style="text-align:right;">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody id="transmittalsTableBody">
                                            <?php if (!$transmittalQueue): ?>
                                                <tr>
                                                    <td colspan="6" class="empty-state" style="padding:36px; text-align:center; color:#64748b;">
                                                        No settled, arbitrated, or CFA-issued cases currently require court or DILG transmittal.
                                                    </td>
                                                </tr>
                                            <?php else: ?>
                                                <?php foreach ($transmittalQueue as $row):
                                                    $tr = $row['transmittal'] ?? [];
                                                    $status = (string) ($tr['status'] ?? 'Pending');
                                                    $isRepudiated = !empty($tr['is_repudiated']);
                                                    $isLocked = !empty($tr['is_locked']);
                                                    $hasDoc = !empty($tr['has_source_document']);
                                                    $daysLeft = (int) ($tr['working_days_remaining'] ?? 0);
                                                    $isTransmitted = in_array($status, ['Transmitted', 'Acknowledged'], true);
                                                    $filterBucket = $isTransmitted ? 'transmitted' : ((!$isLocked && !$isRepudiated && $hasDoc) ? 'ready' : ($isLocked && !$isRepudiated ? 'locked' : 'other'));
                                                    $searchBlob = strtolower(implode(' ', [
                                                        $tr['transmittal_number'] ?? '',
                                                        $row['case_number'] ?? '',
                                                        $row['complaint_title'] ?? '',
                                                        $row['complainant_names'] ?? '',
                                                        $row['respondent_names'] ?? '',
                                                        $tr['source_type'] ?? '',
                                                    ]));
                                                    $badgeClass = match (true) {
                                                        $isRepudiated => 'badge-red',
                                                        $isTransmitted => 'badge-blue',
                                                        !$hasDoc || $isLocked => 'badge-amber',
                                                        default => 'badge-green',
                                                    };
                                                ?>
                                                    <tr class="tr-row"
                                                        data-tr-bucket="<?= htmlspecialchars($filterBucket, ENT_QUOTES, 'UTF-8') ?>"
                                                        data-tr-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>">
                                                        <td>
                                                            <div style="font-weight:800; color:#0f172a; font-family:ui-monospace,monospace; font-size:0.82rem;">
                                                                <?= htmlspecialchars((string) ($tr['transmittal_number'] ?? 'TR-PENDING'), ENT_QUOTES, 'UTF-8') ?>
                                                            </div>
                                                            <a href="../complaints/complaint-details.php?id=<?= (int) $row['complaint_id'] ?>&amp;tab=transmittal"
                                                               style="font-size:0.8rem; font-weight:700; color:#1b6553;">
                                                                Case #<?= htmlspecialchars($row['case_number'], ENT_QUOTES, 'UTF-8') ?>
                                                            </a>
                                                        </td>
                                                        <td style="max-width:260px;">
                                                            <div style="font-weight:700; color:#0f172a; font-size:0.84rem;">
                                                                <?= htmlspecialchars($row['complainant_names'], ENT_QUOTES, 'UTF-8') ?> vs. <?= htmlspecialchars($row['respondent_names'], ENT_QUOTES, 'UTF-8') ?>
                                                            </div>
                                                            <div style="font-size:0.77rem; color:#64748b; margin-top:2px;">
                                                                <?= htmlspecialchars($row['complaint_title'], ENT_QUOTES, 'UTF-8') ?>
                                                            </div>
                                                        </td>
                                                        <td>
                                                            <span class="tr-badge badge-slate">
                                                                <?= htmlspecialchars((string) ($tr['source_type'] ?? 'Instrument'), ENT_QUOTES, 'UTF-8') ?>
                                                                <?= !empty($tr['source_document_code']) ? ' · ' . htmlspecialchars((string) $tr['source_document_code'], ENT_QUOTES, 'UTF-8') : '' ?>
                                                            </span>
                                                            <?php if (!empty($tr['settlement_date'])): ?>
                                                                <div style="font-size:0.74rem; color:#64748b; margin-top:4px;">
                                                                    Dated: <?= htmlspecialchars(date('M j, Y', strtotime((string) $tr['settlement_date'])), ENT_QUOTES, 'UTF-8') ?>
                                                                </div>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td>
                                                            <?php if ($isRepudiated): ?>
                                                                <span class="tr-badge badge-red">Repudiated / Cancelled</span>
                                                            <?php elseif (!$hasDoc): ?>
                                                                <span class="tr-badge badge-amber">Missing Signed PDF</span>
                                                            <?php elseif ($isLocked): ?>
                                                                <span class="tr-badge badge-amber">
                                                                    Locked · <?= $daysLeft ?> working day<?= $daysLeft === 1 ? '' : 's' ?> left
                                                                </span>
                                                                <?php if (!empty($tr['ten_day_expiry_date'])): ?>
                                                                    <div style="font-size:0.73rem; color:#64748b; margin-top:4px;">
                                                                        Unlocks <?= htmlspecialchars(date('M j, Y', strtotime((string) $tr['ten_day_expiry_date'])), ENT_QUOTES, 'UTF-8') ?>
                                                                    </div>
                                                                <?php endif; ?>
                                                            <?php else: ?>
                                                                <span class="tr-badge badge-green">Final &amp; Unlocked</span>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td>
                                                            <span class="tr-badge <?= $badgeClass ?>">
                                                                <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                                                            </span>
                                                            <?php if (!empty($tr['transmittal_date'])): ?>
                                                                <div style="font-size:0.73rem; color:#475569; margin-top:4px;">
                                                                    Sent <?= htmlspecialchars(date('M j, Y', strtotime((string) $tr['transmittal_date'])), ENT_QUOTES, 'UTF-8') ?>
                                                                    (<?= htmlspecialchars((string) ($tr['target_agency'] ?? 'Both'), ENT_QUOTES, 'UTF-8') ?>)
                                                                </div>
                                                            <?php endif; ?>
                                                            <?php if (!empty($tr['receiving_copy_path'])): ?>
                                                                <div style="margin-top:3px;">
                                                                    <a href="../../../backend/<?= htmlspecialchars((string) $tr['receiving_copy_path'], ENT_QUOTES, 'UTF-8') ?>"
                                                                       target="_blank" rel="noopener"
                                                                       style="font-size:0.74rem; font-weight:700; color:#1d4ed8;">
                                                                        View Receiving Copy
                                                                    </a>
                                                                </div>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td style="text-align:right; white-space:nowrap;">
                                                            <div style="display:inline-flex; gap:6px; flex-wrap:wrap; justify-content:flex-end;">
                                                                <a href="../../../backend/api/transmittals/preview.php?case_id=<?= (int) $row['case_id'] ?>"
                                                                   target="_blank"
                                                                   rel="noopener"
                                                                   class="btn-report-secondary"
                                                                   style="padding:6px 10px; font-size:0.78rem;">
                                                                    Preview Letter
                                                                </a>
                                                                <?php if (!$isLocked && !$isRepudiated && $hasDoc): ?>
                                                                    <button type="button"
                                                                            class="btn-report-primary"
                                                                            style="padding:6px 10px; font-size:0.78rem;"
                                                                            onclick='openTransmittalSubmitModal(<?= json_encode([
                                                                                'case_id' => (int) $row['case_id'],
                                                                                'case_number' => $row['case_number'],
                                                                                'transmittal_number' => $tr['transmittal_number'] ?? '',
                                                                                'target_agency' => $tr['target_agency'] ?? 'Both',
                                                                                'transmittal_date' => $tr['transmittal_date'] ?? date('Y-m-d'),
                                                                                'mtc_received_date' => $tr['mtc_received_date'] ?? '',
                                                                                'mtc_receiver_name' => $tr['mtc_receiver_name'] ?? '',
                                                                                'dilg_received_date' => $tr['dilg_received_date'] ?? '',
                                                                                'dilg_receiver_name' => $tr['dilg_receiver_name'] ?? '',
                                                                                'remarks' => $tr['remarks'] ?? '',
                                                                            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'>
                                                                        <?= $isTransmitted ? 'Update Receipt' : 'Log Transmittal' ?>
                                                                    </button>
                                                                <?php endif; ?>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        <?php endif; ?>
                    </section>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Official LTIA / DILG Report Period Modal (wired to official-reports.js) -->
<div id="officialReportModal" class="reports-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="officialReportModalTitle">
    <div class="reports-modal-card">
        <div class="reports-modal-head">
            <div>
                <h3 id="officialReportModalTitle">Generate Official Report</h3>
                <p id="officialReportDescription" style="margin:4px 0 0; font-size:0.82rem; color:#64748b;"></p>
            </div>
            <button type="button" id="officialReportClose" class="reports-modal-close" aria-label="Close modal">&times;</button>
        </div>
        <form id="officialReportForm" style="display:grid; gap:14px;">
            <input type="hidden" id="officialReportType" name="report_type" value="form6">
            <div class="report-filters">
                <div class="form-group">
                    <label for="officialReportYear">Calendar Year</label>
                    <input id="officialReportYear" name="year" type="number" min="2020" max="2100" value="<?= $currentYear ?>" required>
                </div>
                <div class="form-group">
                    <label for="officialReportMonth">Month
                        <select id="officialReportMonth" name="month" required></select>
                    </label>
                </div>
            </div>

            <div id="officialMonitoringFields" hidden style="display:grid; gap:12px;">
                <div class="form-group">
                    <label for="officialReportQuarter">Quarter</label>
                    <select id="officialReportQuarter" name="quarter">
                        <option value="1">Q1 (Jan – Mar)</option>
                        <option value="2">Q2 (Apr – Jun)</option>
                        <option value="3">Q3 (Jul – Sep)</option>
                        <option value="4">Q4 (Oct – Dec)</option>
                    </select>
                </div>
                <div>
                    <span style="font-size:0.82rem; font-weight:700; color:#334155;">Covering Months</span>
                    <div id="officialReportMonths" class="official-months-grid"></div>
                </div>
                <div class="form-group">
                    <label for="officialReportDateAccomplished">Date Accomplished</label>
                    <input id="officialReportDateAccomplished" name="date_accomplished" type="date">
                </div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:6px;">
                <button type="button" id="officialReportCancel" class="btn-report-secondary">Cancel</button>
                <button type="submit" class="btn-report-primary">Open Printable Report</button>
            </div>
        </form>
    </div>
</div>

<!-- Court / DILG Transmittal Submission Modal -->
<div id="transmittalSubmitModal" class="reports-modal-overlay" role="dialog" aria-modal="true" aria-labelledby="trModalTitle">
    <div class="reports-modal-card">
        <div class="reports-modal-head">
            <div>
                <h3 id="trModalTitle">Record Court &amp; DILG Transmittal</h3>
                <p id="trModalSubtitle" style="margin:4px 0 0; font-size:0.82rem; color:#64748b;"></p>
            </div>
            <button type="button" class="reports-modal-close" onclick="closeTransmittalSubmitModal()" aria-label="Close modal">&times;</button>
        </div>
        <form id="transmittalSubmitForm" enctype="multipart/form-data" style="display:grid; gap:12px;">
            <input type="hidden" id="trCaseId" name="case_id" value="">
            <div class="report-filters">
                <div class="form-group">
                    <label for="trTargetAgency">Target Agency</label>
                    <select id="trTargetAgency" name="target_agency">
                        <option value="Both">Both (MTC &amp; DILG)</option>
                        <option value="MTC">Metropolitan Trial Court (MTC)</option>
                        <option value="DILG">DILG Field Office</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="trTransmittalDate">Transmittal Date</label>
                    <input id="trTransmittalDate" name="transmittal_date" type="date" value="<?= date('Y-m-d') ?>" required>
                </div>
            </div>

            <div class="report-filters">
                <div class="form-group">
                    <label for="trMtcReceivedDate">MTC Received Date (Optional)</label>
                    <input id="trMtcReceivedDate" name="mtc_received_date" type="date">
                </div>
                <div class="form-group">
                    <label for="trMtcReceiverName">MTC Receiver Name</label>
                    <input id="trMtcReceiverName" name="mtc_receiver_name" type="text" maxlength="150" placeholder="Clerk of Court / Receiving Staff">
                </div>
            </div>

            <div class="report-filters">
                <div class="form-group">
                    <label for="trDilgReceivedDate">DILG Received Date (Optional)</label>
                    <input id="trDilgReceivedDate" name="dilg_received_date" type="date">
                </div>
                <div class="form-group">
                    <label for="trDilgReceiverName">DILG Receiver Name</label>
                    <input id="trDilgReceiverName" name="dilg_receiver_name" type="text" maxlength="150" placeholder="CMLGOO / Receiving Officer">
                </div>
            </div>

            <div class="form-group">
                <label for="trReceivingCopy" style="display:block; margin-bottom:6px; font-weight:600; font-size:0.82rem; color:#334155;">Stamped Receiving Copy (PDF/Image, Optional)</label>
                <input id="trReceivingCopy" name="receiving_copy" type="file" accept=".pdf,.jpg,.jpeg,.png,.webp" style="width:100%; padding:7px; border:1px solid #cbd5e1; border-radius:8px;">
            </div>

            <div class="form-group">
                <label for="trRemarks" style="display:block; margin-bottom:6px; font-weight:600; font-size:0.82rem; color:#334155;">Transmittal Remarks (Optional)</label>
                <textarea id="trRemarks" name="remarks" rows="2" style="width:100%; padding:9px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.86rem;" placeholder="e.g., Delivered personal copy with signed KP Form 16"></textarea>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:4px;">
                <button type="button" class="btn-report-secondary" onclick="closeTransmittalSubmitModal()">Cancel</button>
                <button type="submit" id="trSubmitBtn" class="btn-report-primary">Save Transmittal Record</button>
            </div>
        </form>
    </div>
</div>

<script src="../../assets/js/reports.js?v=<?= filemtime(__DIR__ . '/../../assets/js/reports.js') ?>"></script>
<script src="../../assets/js/official-reports.js?v=<?= filemtime(__DIR__ . '/../../assets/js/official-reports.js') ?>"></script>
<script>
(() => {
    // Hub tab switcher
    document.querySelectorAll('[data-hub-tab]').forEach(btn => {
        btn.addEventListener('click', () => {
            const targetId = btn.dataset.hubTab;
            document.querySelectorAll('[data-hub-tab]').forEach(b => {
                const active = b === btn;
                b.classList.toggle('active', active);
                b.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            ['tabReportsPanel', 'tabTransmittalsPanel'].forEach(panelId => {
                const el = document.getElementById(panelId);
                if (el) el.hidden = (panelId !== targetId);
            });
        });
    });

    // Transmittals filter + search
    let activeBucket = 'all';
    function filterTransmittals() {
        const query = (document.getElementById('transmittalSearchInput')?.value || '').trim().toLowerCase();
        document.querySelectorAll('#transmittalsTableBody tr.tr-row').forEach(row => {
            const matchesBucket = activeBucket === 'all' || row.dataset.trBucket === activeBucket;
            const matchesQuery = !query || (row.dataset.trSearch || '').includes(query);
            row.style.display = (matchesBucket && matchesQuery) ? '' : 'none';
        });
    }
    document.querySelectorAll('.tr-filter-tab').forEach(btn => {
        btn.addEventListener('click', () => {
            activeBucket = btn.dataset.trFilter || 'all';
            document.querySelectorAll('.tr-filter-tab').forEach(b => b.classList.toggle('active', b === btn));
            filterTransmittals();
        });
    });
    document.getElementById('transmittalSearchInput')?.addEventListener('input', filterTransmittals);

    // Transmittal submission modal
    window.openTransmittalSubmitModal = function(item) {
        const modal = document.getElementById('transmittalSubmitModal');
        if (!modal) return;
        document.getElementById('trCaseId').value = item.case_id || '';
        document.getElementById('trModalSubtitle').textContent = `${item.transmittal_number || 'Transmittal'} · Case #${item.case_number || item.case_id}`;
        document.getElementById('trTargetAgency').value = item.target_agency || 'Both';
        document.getElementById('trTransmittalDate').value = item.transmittal_date || new Date().toISOString().slice(0, 10);
        document.getElementById('trMtcReceivedDate').value = item.mtc_received_date || '';
        document.getElementById('trMtcReceiverName').value = item.mtc_receiver_name || '';
        document.getElementById('trDilgReceivedDate').value = item.dilg_received_date || '';
        document.getElementById('trDilgReceiverName').value = item.dilg_receiver_name || '';
        document.getElementById('trRemarks').value = item.remarks || '';
        const fileEl = document.getElementById('trReceivingCopy');
        if (fileEl) fileEl.value = '';
        modal.style.display = 'flex';
    };
    window.closeTransmittalSubmitModal = function() {
        const modal = document.getElementById('transmittalSubmitModal');
        if (modal) modal.style.display = 'none';
    };
    document.getElementById('transmittalSubmitModal')?.addEventListener('click', (e) => {
        if (e.target.id === 'transmittalSubmitModal') window.closeTransmittalSubmitModal();
    });
    document.getElementById('transmittalSubmitForm')?.addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = document.getElementById('trSubmitBtn');
        if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }
        try {
            const fd = new FormData(e.target);
            const res = await fetch('../../../backend/api/transmittals/submit.php', {
                method: 'POST',
                body: fd,
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Unable to record transmittal.');
            }
            window.agapNotify?.(data.message || 'Transmittal saved.', 'success', 'Court Transmittals');
            window.closeTransmittalSubmitModal();
            window.location.href = 'report-list.php?tab=transmittals';
        } catch (err) {
            window.agapNotify?.(err.message || 'Failed to save transmittal.', 'error', 'Transmittal Error');
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = 'Save Transmittal Record'; }
        }
    });
})();
</script>

<?php include '../../layouts/footer.php'; ?>
