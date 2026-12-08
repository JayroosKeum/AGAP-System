<?php
/**
 * GET /backend/api/reports/council_brief.php
 *
 * Dedicated 1-Page Printable Monthly Barangay Council Assembly Executive Summary Brief.
 * Formally styled as an Official Sangguniang Barangay / DILG-Compliant Executive Memorandum
 * with official Barangay Tumana and Marikina City seals.
 */

declare(strict_types=1);

session_start();
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../../../frontend/pages/auth/login.php?error=login_required');
    exit;
}
if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member', 'Barangay Secretary', 'Secretary'])) {
    http_response_code(403);
    exit('Access denied for this role.');
}

require_once __DIR__ . '/../../controllers/ReportController.php';
require_once __DIR__ . '/../../models/Setting.php';
require_once __DIR__ . '/../../services/DocxTemplateService.php';
require_once __DIR__ . '/../../services/OfficialReportService.php';

$isPdf = strtolower(trim((string) ($_GET['format'] ?? ''))) === 'pdf';

$year  = filter_var($_GET['year'] ?? date('Y'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]) ?: (int) date('Y');
$month = filter_var($_GET['month'] ?? date('n'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 12]]) ?: (int) date('n');

$startDate = !empty($_GET['start_date']) ? $_GET['start_date'] : sprintf('%04d-%02d-01', $year, $month);
$endDate   = !empty($_GET['end_date'])   ? $_GET['end_date']   : date('Y-m-t', strtotime($startDate));

$monthTimestamp = strtotime($startDate);
$periodLabel = !empty($_GET['period_label'])
    ? trim((string) $_GET['period_label'])
    : date('F Y', $monthTimestamp);
$quarterNum = (int) ceil(((int) date('n', $monthTimestamp)) / 3);

// Load Barangay & Official Signatories from system_settings & shared branding
$settingModel = new Setting();
$sysSettings  = $settingModel->getAllSettings();
$branding     = DocxTemplateService::getSharedBrandingDefaults();

$profile     = Setting::getBarangayProfile();
$barangay    = $profile['barangay_name'];
$city        = $profile['city_name'] !== '' ? $profile['city_name'] : ($branding['city'] ?? 'City / Municipality');
$province    = $profile['province_name'] !== '' ? $profile['province_name'] : ($branding['province'] ?? '');
$address     = $profile['barangay_hall_address'] !== '' ? $profile['barangay_hall_address'] : ($branding['address'] ?? $profile['default_venue']);
$pbName      = $profile['captain_name'];
$luponSec    = $profile['lupon_secretary_name'];
$brgySec     = $profile['barangay_secretary_name'];

// Resolve Official Logos (Base64 Data URIs with relative URL fallback)
$tumanaLogoUri   = DocxTemplateService::getLogoDataUri('tumana_logo.jpg', 'tumana_logo.jpg') ?: '../../../frontend/assets/images/tumana_logo.jpg';
$marikinaLogoUri = DocxTemplateService::getLogoDataUri('marikina_logo.jpg', 'marikina_logo.jpg') ?: '../../../frontend/assets/images/marikina_logo.jpg';

// Fetch Case Register & Analytics via Report model
$reportModel = new Report();
$cases       = $reportModel->getCaseRegister($startDate, $endDate);
$analytics   = $reportModel->getAnalyticsSummary($startDate, $endDate);

$isBaselineAnalytics = false;
if (empty($analytics['top_categories']) || array_sum(array_column($analytics['top_categories'], 'total')) === 0) {
    $analytics = $reportModel->getAnalyticsSummary(null, null);
    $isBaselineAnalytics = true;
}

// Query Stage 0 (Paanyaya) & Intake metrics for the period
$db = (new Database())->connect();
$totalComplaintsFiled = 0;
$paanyayaIssued       = 0;
$paanyayaSettled      = 0;
$paanyayaPending      = 0;

try {
    $stmtFiled = $db->prepare("SELECT COUNT(*) FROM complaints WHERE deleted_at IS NULL AND DATE(created_at) BETWEEN ? AND ?");
    $stmtFiled->execute([$startDate, $endDate]);
    $totalComplaintsFiled = (int) $stmtFiled->fetchColumn();

    $stmtPaa = $db->prepare("SELECT COUNT(DISTINCT p.complaint_id) FROM paanyayas p LEFT JOIN complaints co ON co.complaint_id = p.complaint_id WHERE (co.complaint_id IS NULL OR co.deleted_at IS NULL) AND p.scheduled_date BETWEEN ? AND ?");
    $stmtPaa->execute([$startDate, $endDate]);
    $paanyayaIssued = (int) $stmtPaa->fetchColumn();

    $stmtPaaSettled = $db->prepare(
        "SELECT COUNT(*) FROM complaints
         WHERE deleted_at IS NULL
           AND (status IN ('Settled', 'Resolved at Paanyaya / Closed') OR paanyaya_1_outcome = 'Settled')
           AND DATE(created_at) BETWEEN ? AND ?"
    );
    $stmtPaaSettled->execute([$startDate, $endDate]);
    $paanyayaSettled = (int) $stmtPaaSettled->fetchColumn();

    $stmtPaaPending = $db->prepare(
        "SELECT COUNT(*) FROM complaints
         WHERE deleted_at IS NULL
           AND status = 'Pre-Docketed (Paanyaya)'
           AND DATE(created_at) BETWEEN ? AND ?"
    );
    $stmtPaaPending->execute([$startDate, $endDate]);
    $paanyayaPending = (int) $stmtPaaPending->fetchColumn();
} catch (Throwable $e) {
    // Graceful fallback
}

// Compute Formal Docketed KP Case Metrics
$civil = 0;
$criminal = 0;
$others = 0;

$settledMediation = 0;
$settledConciliation = 0;
$settledArbitration = 0;

$repudiated = 0;
$dropped = 0;
$pending = 0;
$dismissed = 0;
$cfaIssued = 0;
$referred = 0;

$slaOnTime = 0;
$slaDelayed = 0;
$slaNotServed = 0;

foreach ($cases as $c) {
    $type = strtolower((string) ($c['case_type'] ?? ''));
    if ($type === 'civil') $civil++;
    elseif ($type === 'criminal') $criminal++;
    else $others++;

    $status = strtolower((string) ($c['case_status'] ?? ''));
    $hasSettlement = !empty($c['settlement_date']);
    $hasCfa = !empty($c['cfa_issuance_date']);
    $concilSessions = (int) ($c['conciliation_sessions'] ?? 0);

    if ($status === 'settled' || $hasSettlement) {
        if ($concilSessions > 0) {
            $settledConciliation++;
        } else {
            $settledMediation++;
        }
    } elseif ($status === 'arbitration' || !empty($c['award_date'])) {
        $settledArbitration++;
    } elseif (str_contains($status, 'repudiat')) {
        $repudiated++;
    } elseif (str_contains($status, 'drop') || str_contains($status, 'withdraw')) {
        $dropped++;
    } elseif (str_contains($status, 'dismiss')) {
        $dismissed++;
    } elseif ($status === 'cfa issued' || $hasCfa) {
        $cfaIssued++;
    } elseif (str_contains($status, 'refer')) {
        $referred++;
    } else {
        $pending++;
    }

    $sla = $c['summons_timeliness'] ?? '';
    if ($sla === 'On Time') $slaOnTime++;
    elseif ($sla === 'Delayed') $slaDelayed++;
    else $slaNotServed++;
}

$totalDocketed  = count($cases);
$totalIntakeAll = max($totalComplaintsFiled, $totalDocketed + $paanyayaSettled + $paanyayaPending);
$totalSettledFormal = $settledMediation + $settledConciliation + $settledArbitration;
$totalResolvedAll   = $totalSettledFormal + $paanyayaSettled;

$settlementRateFormal = $totalDocketed > 0 ? round(($totalSettledFormal / $totalDocketed) * 100, 1) : 0;
$overallResolutionRate = $totalIntakeAll > 0 ? round(($totalResolvedAll / $totalIntakeAll) * 100, 1) : $settlementRateFormal;

$savingsPerCase = (float) $profile['ltia_savings_per_case'];
$totalSavingsWithPaanyaya = $totalResolvedAll * $savingsPerCase;

$totalServedSummons = $slaOnTime + $slaDelayed;
$slaComplianceRate = $totalServedSummons > 0 ? round(($slaOnTime / $totalServedSummons) * 100, 1) : null;

$topCategories = array_slice($analytics['top_categories'] ?? [], 0, 5);
$purokHotspots = array_slice($analytics['purok_hotspots'] ?? [], 0, 5);
$genderData    = $analytics['gender_breakdown'] ?? ['Male' => 0, 'Female' => 0, 'Other' => 0];
$ageData       = $analytics['age_distribution'] ?? ['minors' => 0, 'youth' => 0, 'adults' => 0, 'seniors' => 0, 'total' => 0];

$topCategoryName = !empty($topCategories[0]['display_name']) ? $topCategories[0]['display_name'] : (!empty($topCategories[0]['category_name']) ? $topCategories[0]['category_name'] : 'No recorded disputes yet');
$topPurokName = !empty($purokHotspots[0]['purok_name']) ? $purokHotspots[0]['purok_name'] : $barangay;

$priorityCases = array_slice(array_reverse($cases), 0, 5);

$firstMondayTs = strtotime('first monday of ' . date('F Y', $monthTimestamp));
$assemblyDateFormatted = date('F j, Y', $firstMondayTs ?: time());
$printedAt = date('F j, Y \a\t h:i A');
$controlNumber = sprintf('SB-KP-%04d-%02d-Q%d', $year, $month, $quarterNum);
if ($isPdf) {
    ini_set('display_errors', '0');
    ob_start();
}
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monthly Barangay Council Assembly Brief – <?php echo htmlspecialchars($periodLabel); ?></title>
    <style>
        @page {
            size: A4 portrait;
            margin: 11mm;
        }
        *, *::before, *::after {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            color: #111111;
            font: 10px "DejaVu Sans", Arial, Helvetica, sans-serif;
            line-height: 1.35;
            background: <?php echo $isPdf ? '#ffffff' : '#eef2f1'; ?>;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        /* Screen Toolbar — matches official.php */
        .toolbar {
            position: sticky;
            top: 0;
            padding: 10px 16px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            background: #ffffff;
            border-bottom: 1px solid #d1d5db;
            z-index: 10;
        }
        .toolbar-meta {
            font-size: 12px;
            font-weight: 700;
            color: #0f172a;
        }
        .toolbar-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .toolbar-select {
            background: #ffffff;
            color: #0f172a;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            padding: 6px 9px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
        }
        .toolbar button,
        .toolbar .btn-pdf {
            background: #166534;
            color: #ffffff;
            border: 0;
            border-radius: 4px;
            padding: 7px 13px;
            font-weight: 700;
            font-size: 12px;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .toolbar .btn-pdf {
            background: #1d4ed8;
        }
        .toolbar .btn-close {
            color: #334155;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 4px;
            text-decoration: none;
            font-size: 12px;
            font-weight: 600;
            padding: 6px 10px;
            cursor: pointer;
        }

        /* Formal Printable Sheet — matches official.php */
        .sheet {
            max-width: 210mm;
            margin: <?php echo $isPdf ? '0' : '16px auto 28px'; ?>;
            background: #ffffff;
            padding: <?php echo $isPdf ? '4px' : '16mm 14mm'; ?>;
            <?php echo $isPdf ? '' : 'box-shadow: 0 2px 12px rgba(0, 0, 0, 0.12);'; ?>
        }

        /* Official Government Heading — matches official.php */
        .heading {
            position: relative;
            min-height: 68px;
            text-align: center;
            margin-bottom: 10px;
            padding-bottom: 8px;
            border-bottom: 2px solid #111111;
        }
        .heading img.logo-left {
            position: absolute;
            top: 0;
            left: 0;
            width: 60px;
            height: 60px;
            object-fit: contain;
        }
        .heading img.logo-right {
            position: absolute;
            top: 0;
            right: 0;
            width: 60px;
            height: 60px;
            object-fit: contain;
        }
        .heading p {
            margin: 1px 72px;
            font-size: 9.5px;
            color: #111111;
        }
        .heading h1 {
            font-size: 12.5px;
            font-weight: 700;
            letter-spacing: 0.4px;
            margin: 3px 72px 2px;
            color: #111111;
            text-transform: uppercase;
        }
        .heading h2 {
            font-size: 10.5px;
            font-weight: 700;
            margin: 4px 72px 2px;
            color: #111111;
            text-transform: uppercase;
        }
        .heading .addr {
            font-size: 8.5px;
            color: #334155;
        }

        /* Form Metadata Table — matches official.php .form-info-table */
        .form-info-table {
            width: 100%;
            border-collapse: collapse;
            margin: 8px 0 12px;
            border: 1px solid #222222;
        }
        .form-info-table td {
            padding: 4px 7px;
            font-size: 9px;
            border: 1px solid #222222;
            vertical-align: top;
        }
        .form-info-table td.meta-label {
            width: 15%;
            font-weight: 700;
            background: #f1f5f9;
            text-transform: uppercase;
            white-space: nowrap;
        }
        .form-info-table td.meta-value {
            width: 35%;
        }

        /* Section Titles — plain formal headings */
        .section-title {
            font-size: 9.5px;
            font-weight: 700;
            text-transform: uppercase;
            color: #111111;
            margin: 11px 0 4px;
            padding-bottom: 2px;
            border-bottom: 1px solid #222222;
        }
        .section-note {
            font-size: 8.5px;
            color: #334155;
            margin: 0 0 5px;
        }

        /* Formal Government Tables — matches official.php .formal-table */
        .formal-table {
            border-collapse: collapse;
            width: 100%;
            margin-bottom: 8px;
        }
        .formal-table th,
        .formal-table td {
            border: 1px solid #222222;
            padding: 4px 6px;
            vertical-align: middle;
            font-size: 8.8px;
            overflow-wrap: anywhere;
        }
        .formal-table th {
            text-align: center;
            font-size: 8.2px;
            background: #f1f5f9;
            font-weight: 700;
            text-transform: uppercase;
            color: #111111;
        }
        .formal-table td.num,
        .formal-table th.num {
            text-align: right;
        }
        .formal-table td.center,
        .formal-table th.center {
            text-align: center;
        }
        .formal-table tr.total-row td {
            font-weight: 700;
            background: #f8fafc;
        }

        .split-tables {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 4px;
        }
        .split-tables > tbody > tr > td {
            width: 50%;
            vertical-align: top;
            padding: 0;
        }
        .split-tables > tbody > tr > td:first-child {
            padding-right: 6px;
        }
        .split-tables > tbody > tr > td:last-child {
            padding-left: 6px;
        }

        /* Formal Summary Remarks Paragraph */
        .remarks-block {
            font-size: 9px;
            line-height: 1.45;
            color: #111111;
            text-align: justify;
            margin: 4px 0 10px;
        }

        /* Certification & Signatures — matches official.php .signatures */
        .certification {
            font-size: 9px;
            font-style: italic;
            color: #111111;
            margin: 12px 0 8px;
            text-align: justify;
        }
        .signatures {
            width: 100%;
            border-collapse: collapse;
            margin-top: 16px;
            text-align: center;
        }
        .signatures td {
            width: 33.33%;
            vertical-align: top;
            padding: 0 10px;
            font-size: 8.8px;
        }
        .signatures .sig-caption {
            text-align: left;
            font-size: 8px;
            font-weight: 700;
            text-transform: uppercase;
            color: #334155;
            margin-bottom: 24px;
        }
        .signatures .line {
            border-top: 1px solid #111111;
            padding-top: 4px;
            font-weight: 700;
            text-transform: uppercase;
            font-size: 9px;
        }
        .signatures .role {
            font-size: 8px;
            color: #334155;
            margin-top: 1px;
        }

        .doc-footer {
            margin-top: 14px;
            padding-top: 5px;
            border-top: 1px solid #cbd5e1;
            display: flex;
            justify-content: space-between;
            font-size: 7.8px;
            color: #475569;
        }

        @media print {
            body {
                background: #ffffff;
            }
            .toolbar {
                display: none !important;
            }
            .sheet {
                box-shadow: none;
                margin: 0;
                padding: 0;
                max-width: none;
            }
            .formal-table thead {
                display: table-header-group;
            }
            .formal-table tr {
                break-inside: avoid;
            }
        }
    </style>
</head>
<body>

<?php if (!$isPdf): ?>
<div class="toolbar">
    <div class="toolbar-meta"><?php echo htmlspecialchars($barangay); ?> &bull; Sangguniang Barangay Monthly Council Brief &bull; <?php echo htmlspecialchars($periodLabel); ?></div>
    <form method="GET" action="council_brief.php" class="toolbar-actions">
        <select name="month" class="toolbar-select" aria-label="Select Month" onchange="this.form.submit()">
            <?php for ($m = 1; $m <= 12; $m++): ?>
                <option value="<?php echo $m; ?>" <?php echo $m === (int) $month ? 'selected' : ''; ?>>
                    <?php echo date('F', mktime(0, 0, 0, $m, 1)); ?>
                </option>
            <?php endfor; ?>
        </select>
        <select name="year" class="toolbar-select" aria-label="Select Year" onchange="this.form.submit()">
            <?php for ($y = (int) date('Y') + 1; $y >= 2023; $y--): ?>
                <option value="<?php echo $y; ?>" <?php echo $y === (int) $year ? 'selected' : ''; ?>>
                    <?php echo $y; ?>
                </option>
            <?php endfor; ?>
        </select>
        <a class="btn-pdf" href="council_brief.php?year=<?php echo (int) $year; ?>&amp;month=<?php echo (int) $month; ?>&amp;format=pdf" download="agap-council-brief-<?php echo (int) $year; ?>-<?php echo sprintf('%02d', (int) $month); ?>.pdf">
            Download PDF
        </a>
        <button type="button" onclick="window.print()">Print Report</button>
        <button type="button" class="btn-close" onclick="window.close()">Close Window</button>
    </form>
</div>
<?php endif; ?>

<main class="sheet">
    <!-- OFFICIAL GOVERNMENT HEADING -->
    <div class="heading">
        <img class="logo-left" src="<?php echo htmlspecialchars($tumanaLogoUri); ?>" alt="Barangay Tumana Seal">
        <img class="logo-right" src="<?php echo htmlspecialchars($marikinaLogoUri); ?>" alt="City of Marikina Seal">
        <p>Republic of the Philippines</p>
        <p><?php echo htmlspecialchars($city); ?>, <?php echo htmlspecialchars($province); ?></p>
        <h1><?php echo htmlspecialchars($barangay); ?></h1>
        <p><strong>OFFICE OF THE SANGGUNIANG BARANGAY AND LUPONG TAGAPAMAYAPA</strong></p>
        <p class="addr"><?php echo htmlspecialchars($address); ?></p>
        <h2>Monthly Katarungang Pambarangay Council Report</h2>
    </div>

    <!-- FORMAL MEMORANDUM METADATA TABLE -->
    <table class="form-info-table">
        <tr>
            <td class="meta-label">FOR:</td>
            <td class="meta-value"><strong>The Honorable Sangguniang Barangay</strong> (Regular Monthly Session)</td>
            <td class="meta-label">CONTROL NO.:</td>
            <td class="meta-value"><strong><?php echo htmlspecialchars($controlNumber); ?></strong></td>
        </tr>
        <tr>
            <td class="meta-label">FROM:</td>
            <td class="meta-value"><strong><?php echo htmlspecialchars($pbName); ?></strong>, Punong Barangay &amp; Lupon Chairperson</td>
            <td class="meta-label">PERIOD COVERED:</td>
            <td class="meta-value"><strong><?php echo htmlspecialchars(strtoupper($periodLabel)); ?></strong> (CY <?php echo (int) $year; ?>, Q<?php echo $quarterNum; ?>)</td>
        </tr>
        <tr>
            <td class="meta-label">SUBJECT:</td>
            <td class="meta-value">Monthly Case Disposition, LTIA Summary, and Peace and Order Report</td>
            <td class="meta-label">ASSEMBLY DATE:</td>
            <td class="meta-value"><?php echo htmlspecialchars($assemblyDateFormatted); ?></td>
        </tr>
    </table>

    <!-- SECTION I: SUMMARY OF CASE VOLUME & RESOLUTION -->
    <div class="section-title">I. Summary of Case Volume and Judiciary Decongestion</div>
    <p class="section-note">Pursuant to Sections 399–422, Republic Act No. 7160 (Local Government Code of 1991) and DILG LTIA Guidelines.</p>
    <table class="formal-table">
        <thead>
            <tr>
                <th>Total Grievances &amp; Intakes</th>
                <th>Resolved at Paanyaya (Stage 0)</th>
                <th>Formal KP Cases Docketed</th>
                <th>Amicably Settled (Formal Docket)</th>
                <th>Overall Resolution Rate</th>
                <th>Estimated Judiciary Savings (PHP 9,500/case)</th>
            </tr>
        </thead>
        <tbody>
            <tr class="total-row">
                <td class="center"><?php echo (int) $totalIntakeAll; ?></td>
                <td class="center"><?php echo (int) $paanyayaSettled; ?></td>
                <td class="center"><?php echo (int) $totalDocketed; ?></td>
                <td class="center"><?php echo (int) $totalSettledFormal; ?></td>
                <td class="center"><?php echo $overallResolutionRate; ?>%</td>
                <td class="center">PHP <?php echo number_format($totalSavingsWithPaanyaya, 2); ?></td>
            </tr>
        </tbody>
    </table>

    <!-- SECTION II: ADJUDICATION & SETTLEMENT DISPOSITION MATRIX -->
    <div class="section-title">II. Adjudication, Settlement Disposition, and Summons Service Compliance</div>
    <p class="section-note">Case Nature Breakdown — Civil: <?php echo (int) $civil; ?> | Criminal: <?php echo (int) $criminal; ?> | Others: <?php echo (int) $others; ?> &nbsp;&bull;&nbsp; Summons SLA Compliance (1-Day Target): <?php echo $slaComplianceRate !== null ? ($slaComplianceRate . '%') : 'N/A'; ?> (On-Time: <?php echo (int) $slaOnTime; ?>, Delayed: <?php echo (int) $slaDelayed; ?>, Pending/Unserved: <?php echo (int) $slaNotServed; ?>)</p>
    <table class="formal-table">
        <thead>
            <tr>
                <th style="width: 68%; text-align: left;">Adjudication / Settlement Stage</th>
                <th class="num" style="width: 16%;">Count</th>
                <th class="num" style="width: 16%;">Share</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Stage 0: Paanyaya (Pre-Docketing Dialogue Resolved)</td>
                <td class="num"><?php echo (int) $paanyayaSettled; ?></td>
                <td class="num"><?php echo $totalIntakeAll > 0 ? round(($paanyayaSettled / $totalIntakeAll) * 100, 1) : 0; ?>%</td>
            </tr>
            <tr>
                <td>Stage 1: Punong Barangay Mediation (KP Form 16)</td>
                <td class="num"><?php echo (int) $settledMediation; ?></td>
                <td class="num"><?php echo $totalDocketed > 0 ? round(($settledMediation / $totalDocketed) * 100, 1) : 0; ?>%</td>
            </tr>
            <tr>
                <td>Stage 2: Pangkat ng Tagapagkasundo Conciliation</td>
                <td class="num"><?php echo (int) $settledConciliation; ?></td>
                <td class="num"><?php echo $totalDocketed > 0 ? round(($settledConciliation / $totalDocketed) * 100, 1) : 0; ?>%</td>
            </tr>
            <tr>
                <td>Stage 3: Voluntary Arbitration Award (KP Form 15)</td>
                <td class="num"><?php echo (int) $settledArbitration; ?></td>
                <td class="num"><?php echo $totalDocketed > 0 ? round(($settledArbitration / $totalDocketed) * 100, 1) : 0; ?>%</td>
            </tr>
            <tr>
                <td>Certificate to File Action Issued (KP Form 20 Series)</td>
                <td class="num"><?php echo (int) $cfaIssued; ?></td>
                <td class="num"><?php echo $totalDocketed > 0 ? round(($cfaIssued / $totalDocketed) * 100, 1) : 0; ?>%</td>
            </tr>
            <tr>
                <td>Dismissed / Dropped / Withdrawn / Repudiated / Referred</td>
                <td class="num"><?php echo (int) ($dismissed + $dropped + $repudiated + $referred); ?></td>
                <td class="num"><?php echo $totalDocketed > 0 ? round((($dismissed + $dropped + $repudiated + $referred) / $totalDocketed) * 100, 1) : 0; ?>%</td>
            </tr>
            <tr class="total-row">
                <td>Pending Carry-Over (Ongoing Paanyaya / Mediation / Pangkat)</td>
                <td class="num"><?php echo (int) ($pending + $paanyayaPending); ?></td>
                <td class="num">&mdash;</td>
            </tr>
        </tbody>
    </table>

    <!-- SECTION III: LEADING DISPUTE CATEGORIES & PUROK DISTRIBUTION -->
    <div class="section-title">III. Leading Dispute Categories, Purok Distribution, and Party Demographics</div>
    <p class="section-note"><?php echo $isBaselineAnalytics ? 'Cumulative Barangay Profile' : 'Reporting Period Breakdown'; ?> &nbsp;&bull;&nbsp; Party Demographics — Female: <?php echo (int) ($genderData['Female'] ?? 0); ?>, Male: <?php echo (int) ($genderData['Male'] ?? 0); ?> | Youth (18–29): <?php echo (int) ($ageData['youth'] ?? 0); ?>, Adults (30–59): <?php echo (int) ($ageData['adults'] ?? 0); ?>, Seniors (60+): <?php echo (int) ($ageData['seniors'] ?? 0); ?></p>
    <table class="split-tables">
        <tbody>
            <tr>
                <td>
                    <table class="formal-table">
                        <thead>
                            <tr>
                                <th style="text-align: left;">Leading Nature of Disputes / Categories</th>
                                <th class="num" style="width: 24%;">Cases</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($topCategories)): ?>
                                <?php foreach (array_slice($topCategories, 0, 5) as $cat): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($cat['display_name'] ?? $cat['category_name'] ?? '—'); ?></td>
                                    <td class="num"><?php echo (int) ($cat['total'] ?? 0); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="2" class="center">No categorized complaints recorded.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </td>
                <td>
                    <table class="formal-table">
                        <thead>
                            <tr>
                                <th style="text-align: left;">Purok / Area Distribution</th>
                                <th class="num" style="width: 24%;">Cases</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($purokHotspots)): ?>
                                <?php foreach (array_slice($purokHotspots, 0, 5) as $ph): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($ph['purok_name'] ?? 'Tumana'); ?></td>
                                    <td class="num"><?php echo (int) ($ph['total'] ?? 0); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr><td colspan="2" class="center">No purok distribution data recorded.</td></tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </td>
            </tr>
        </tbody>
    </table>

    <!-- SECTION IV: DOCKETED CASE REGISTRY -->
    <div class="section-title">IV. Docketed Case Registry (<?php echo count($cases); ?> Formal Cases in Period)</div>
    <table class="formal-table">
        <thead>
            <tr>
                <th style="width: 11%;">Case No.</th>
                <th style="width: 22%; text-align: left;">Complaint Title</th>
                <th style="width: 15%; text-align: left;">Category</th>
                <th style="width: 8%;">Nature</th>
                <th style="width: 24%; text-align: left;">Parties (Complainant vs. Respondent)</th>
                <th class="center" style="width: 7%;">Hearings</th>
                <th style="width: 13%;">Disposition</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($priorityCases)): ?>
                <?php foreach ($priorityCases as $pc):
                    $sessionsCount = (int) ($pc['mediation_sessions'] ?? 0) + (int) ($pc['conciliation_sessions'] ?? 0);
                    $outcomeLabel = $pc['case_status'] ?? 'Active';
                    if (!empty($pc['settlement_date'])) {
                        $outcomeLabel = 'Settled (' . $pc['settlement_date'] . ')';
                    } elseif (!empty($pc['cfa_issuance_date'])) {
                        $outcomeLabel = 'CFA Issued (' . $pc['cfa_issuance_date'] . ')';
                    }
                ?>
                <tr>
                    <td class="center"><strong><?php echo htmlspecialchars($pc['case_number'] ?? '—'); ?></strong></td>
                    <td><?php echo htmlspecialchars(mb_strimwidth((string) ($pc['complaint_title'] ?? '—'), 0, 42, '…')); ?></td>
                    <td><?php echo htmlspecialchars(mb_strimwidth((string) ($pc['category_name'] ?? '—'), 0, 26, '…')); ?></td>
                    <td class="center"><?php echo htmlspecialchars($pc['case_type'] ?? 'Civil'); ?></td>
                    <td><?php echo htmlspecialchars(mb_strimwidth(($pc['complainant_name'] ?? '—') . ' vs. ' . ($pc['respondent_name'] ?? '—'), 0, 44, '…')); ?></td>
                    <td class="center"><?php echo $sessionsCount; ?></td>
                    <td class="center"><?php echo htmlspecialchars($outcomeLabel); ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="7" class="center">No formal KP cases were docketed during <?php echo htmlspecialchars($periodLabel); ?>.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>

    <!-- SECTION V: SUMMARY REMARKS -->
    <div class="section-title">V. Summary Remarks</div>
    <p class="remarks-block">
        For the reporting period of <strong><?php echo htmlspecialchars($periodLabel); ?></strong>, the Lupong Tagapamayapa of <?php echo htmlspecialchars($barangay); ?> recorded <strong><?php echo (int) $totalIntakeAll; ?></strong> total grievances and intakes, with <strong><?php echo (int) $paanyayaSettled; ?></strong> resolved at Stage 0 Paanyaya and <strong><?php echo (int) $totalSettledFormal; ?></strong> amicably settled under formal Mediation, Conciliation, or Arbitration, reflecting an overall resolution rate of <strong><?php echo $overallResolutionRate; ?>%</strong> and estimated court savings of <strong>PHP <?php echo number_format($totalSavingsWithPaanyaya, 2); ?></strong>. The leading dispute category recorded is <strong><?php echo htmlspecialchars($topCategoryName); ?></strong>, with the highest case concentration in <strong><?php echo htmlspecialchars($topPurokName); ?></strong>, submitted for the information and appropriate action of the Sangguniang Barangay.
    </p>

    <!-- CERTIFICATION & SIGNATORIES -->
    <p class="certification">
        I HEREBY CERTIFY that the foregoing Monthly Katarungang Pambarangay Council Report is true and correct based on the official records of the Lupong Tagapamayapa of <?php echo htmlspecialchars($barangay . ', ' . $city); ?>, presented this <?php echo htmlspecialchars($assemblyDateFormatted); ?>.
    </p>
    <table class="signatures">
        <tr>
            <td>
                <div class="sig-caption">Prepared &amp; Submitted By:</div>
                <div class="line"><?php echo htmlspecialchars($luponSec); ?></div>
                <div class="role">Lupon Secretary</div>
            </td>
            <td>
                <div class="sig-caption">Received for the Sanggunian:</div>
                <div class="line"><?php echo htmlspecialchars($brgySec); ?></div>
                <div class="role">Barangay Secretary</div>
            </td>
            <td>
                <div class="sig-caption">Attested &amp; Approved By:</div>
                <div class="line"><?php echo htmlspecialchars($pbName); ?></div>
                <div class="role">Punong Barangay / Lupon Chairperson</div>
            </td>
        </tr>
    </table>

    <div class="doc-footer">
        <span>Republic of the Philippines &bull; <?php echo htmlspecialchars($city . ' — ' . $barangay); ?> (Control No. <?php echo htmlspecialchars($controlNumber); ?>)</span>
        <span>Generated on <?php echo htmlspecialchars($printedAt); ?></span>
    </div>
</main>

<script>
    window.addEventListener('load', () => {
        window.focus();
        <?php if (!empty($_GET['autoprint']) && !$isPdf): ?>
        setTimeout(() => window.print(), 350);
        <?php endif; ?>
    });
</script>
</body>
</html>
<?php
if ($isPdf) {
    $briefHtml = (string) ob_get_clean();
    OfficialReportService::streamPdfDownload($briefHtml, sprintf('agap-council-brief-%d-%02d.pdf', $year, $month), 'portrait', 'legal');
}
