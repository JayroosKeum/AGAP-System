<?php
/** Printable and PDF-exportable official KP / LTIA reports backed by OfficialReportService. */
declare(strict_types=1);
session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../../../frontend/pages/auth/login.php?error=login_required');
    exit;
}
if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Barangay Secretary', 'Secretary'])) {
    http_response_code(403);
    exit('Access denied for this role.');
}

require_once __DIR__ . '/../../services/AuditService.php';
require_once __DIR__ . '/../../services/DocxTemplateService.php';
require_once __DIR__ . '/../../services/OfficialReportService.php';

function value(string $key, string $default = ''): string
{
    return trim((string) ($_GET[$key] ?? $default));
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function dateLabel(?string $value): string
{
    return $value ? date('M. j, Y', strtotime($value)) : '';
}

$rawType = value('report_type') ?: value('type');
$type = in_array($rawType, ['certificate', 'monitoring', 'form8', 'form6'], true) ? $rawType : 'form6';

$periodInfo = OfficialReportService::resolvePeriodParams($_GET);
$year = $periodInfo['year'];
$months = $periodInfo['months'];
$startDate = $periodInfo['start_date'];
$endDate = $periodInfo['end_date'];
$periodLabel = $periodInfo['period_label'];
$quarterLabel = $periodInfo['quarter_label'];

$db = (new Database())->connect();
$report = OfficialReportService::buildReportDataset($db, $type, $year, $months);
$cases = $report['cases'];
$monthsMatrix = $report['months_matrix'];
$totals = $report['totals'];
$meta = $report['meta'];
$missingDemographics = $report['missing_demographics'] ?? [];
if ($type === 'form6' && !empty($missingDemographics)) {
    http_response_code(422);
    $missingLabels = array_map(
        static fn (string $key): string => match ($key) {
            'population' => 'Barangay Population',
            'land_area' => 'Land Area',
            'barangay_ira' => 'Barangay IRA',
            default => $key,
        },
        $missingDemographics
    );
    $message = 'Official LTIA report generation is blocked until these demographic settings are configured: ' . implode(', ', $missingLabels) . '.';
    if (strtolower(value('format')) === 'pdf') {
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>LTIA Configuration Required</title>'
            . '<body style="font-family:Arial,sans-serif;padding:32px;color:#172033"><h1>LTIA Configuration Required</h1><p>'
            . h($message) . '</p><p><a href="../../../frontend/pages/settings/index.php?tab=barangay">Open Settings</a></p></body></html>';
    }
    exit;
}
$savingsRate = $report['savings_rate'];
$estimatedSavings = $report['estimated_savings'];

$barangay = $meta['barangay_name'];
$city = $meta['city_name'];
$province = $meta['province_name'];
$region = $meta['region_name'];
$pb = $meta['captain_name'];
$secretary = $meta['secretary_name'];

$accomplished = value('date_accomplished', date('Y-m-d'));
$isPdf = strtolower(value('format')) === 'pdf';

try {
    $actionVerb = $isPdf ? 'Exported PDF ' : 'Generated ';
    (new AuditService())->log((int) $_SESSION['user_id'], $actionVerb . strtoupper($type) . ' report for ' . $periodLabel, 'Reports');
} catch (Throwable $e) {
    error_log($e->getMessage());
}

$leftLogo = DocxTemplateService::getLogoDataUri('tumana_logo.jpg', 'tumana_logo.jpg') ?: '../../../frontend/assets/images/tumana_logo.jpg';
$rightLogo = DocxTemplateService::getLogoDataUri('marikina_logo.jpg', 'marikina_logo.jpg') ?: '../../../frontend/assets/images/marikina_logo.jpg';

$pdfQuery = $_GET;
$pdfQuery['format'] = 'pdf';
$pdfUrl = 'official.php?' . http_build_query($pdfQuery);

ob_start();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title><?= h(strtoupper($type)) ?> Report &mdash; <?= h($periodLabel) ?></title>
<style>
@page { size: landscape; margin: 11mm; }
* { box-sizing: border-box; }
body { margin: 0; color: #111; font: 10.5px "DejaVu Sans", Arial, sans-serif; background: <?= $isPdf ? '#fff' : '#eef2f1' ?>; }
.toolbar { position: sticky; top: 0; padding: 10px 16px; display: flex; justify-content: space-between; align-items: center; gap: 12px; background: #fff; border-bottom: 1px solid #d1d5db; z-index: 2; }
.toolbar-meta { font-size: 12px; font-weight: 700; color: #0f172a; }
.toolbar-actions { display: flex; align-items: center; gap: 10px; }
.toolbar button, .toolbar .btn-pdf { background: #166534; color: #fff; border: 0; border-radius: 6px; padding: 8px 14px; font-weight: 700; font-size: 12px; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
.toolbar .btn-pdf { background: #1d4ed8; }
.toolbar .btn-close { color: #334155; text-decoration: none; font-size: 12px; font-weight: 600; padding: 6px 10px; }
.sheet { max-width: 1400px; margin: <?= $isPdf ? '0' : '16px auto' ?>; background: #fff; padding: <?= $isPdf ? '4px' : '18px' ?>; <?= $isPdf ? '' : 'box-shadow: 0 2px 12px rgba(0,0,0,0.12);' ?> }
.heading { position: relative; min-height: 74px; text-align: center; margin-bottom: 10px; }
.heading img.logo-left { position: absolute; top: 0; left: 0; width: 64px; height: 64px; object-fit: contain; }
.heading img.logo-right { position: absolute; top: 0; right: 0; width: 64px; height: 64px; object-fit: contain; }
.heading h1 { font-size: 13.5px; letter-spacing: 0.6px; margin: 4px 76px; }
.heading h2 { font-size: 11.5px; margin: 4px 76px; }
.heading p { margin: 2px 76px; font-size: 10px; color: #334155; }
.meta { width: 100%; border-collapse: collapse; margin: 8px 0 14px; }
.meta td { width: 50%; vertical-align: top; padding: 2px 6px; font-size: 10px; }
.meta p { margin: 2px 0; }
.formal-table { border-collapse: collapse; width: 100%; table-layout: fixed; }
.formal-table th, .formal-table td { border: 1px solid #222; padding: 4px 4px; vertical-align: middle; overflow-wrap: anywhere; }
.formal-table th { text-align: center; font-size: 8.5px; background: #f1f5f9; font-weight: 700; }
.gold th { background: #c99a36; color: #111; }
.center { text-align: center; }
.wide { overflow-x: auto; }
.signatures { width: 100%; border-collapse: collapse; margin-top: 34px; text-align: center; }
.signatures td { width: 33.33%; vertical-align: top; padding: 0 18px; }
.signatures .line { border-top: 1px solid #111; margin: 34px 12px 5px; }
.legend { margin-top: 10px; font-size: 8.5px; color: #334155; }
.small { font-size: 8.5px; }
.monitor th { font-size: 7.8px; }
.monitor td { text-align: center; font-size: 9.5px; }
.monitor td.month-col { font-weight: 700; background: #f8fafc; }
.monitor td.total-col, .monitor tr.total-row td { font-weight: 700; background: #e2e8f0; }
.form-info-table { width: 100%; border-collapse: collapse; margin: 6px 0 10px; border: 1px solid #cbd5e1; background: #f8fafc; }
.form-info-table td { width: 50%; padding: 4px 10px; font-size: 9.5px; }
@media print {
    body { background: #fff; }
    .toolbar { display: none; }
    .sheet { box-shadow: none; margin: 0; padding: 0; }
    .formal-table thead { display: table-header-group; }
    .formal-table tr { break-inside: avoid; }
    .wide { overflow: visible; }
}
</style>
</head>
<body>
<?php if (!$isPdf): ?>
<div class="toolbar">
    <div class="toolbar-meta"><?= h($barangay) ?> &bull; <?= h(strtoupper($type)) ?> Report &bull; <?= h($periodLabel) ?></div>
    <div class="toolbar-actions">
        <a class="btn-pdf" href="<?= h($pdfUrl) ?>">Download PDF</a>
        <button type="button" onclick="window.print()">Print Report</button>
        <a class="btn-close" href="#" onclick="window.close(); return false;">Close Window</a>
    </div>
</div>
<?php endif; ?>

<main class="sheet">
<?php if ($type === 'certificate'): ?>
    <div class="heading">
        <img class="logo-left" src="<?= h($leftLogo) ?>" alt="Barangay Seal">
        <img class="logo-right" src="<?= h($rightLogo) ?>" alt="City Seal">
        <h1>LUPONG TAGAPAMAYAPA</h1>
        <h2>CERTIFICATE TO FILE ACTION CASES (KP FORM 20 SERIES)</h2>
        <p><?= h($periodLabel) ?></p>
    </div>
    <div class="wide">
        <table class="formal-table gold">
            <thead>
                <tr>
                    <th style="width:4%;">#</th>
                    <th style="width:11%;">CASE NO.</th>
                    <th style="width:11%;">FORM TYPE</th>
                    <th style="width:16%;">RESPONDENT</th>
                    <th style="width:16%;">COMPLAINANT</th>
                    <th style="width:17%;">REASON / ACTION</th>
                    <th style="width:15%;">DEMAND / RESOLUTION</th>
                    <th style="width:10%;">DATE ISSUED</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($cases as $i => $c): ?>
                    <tr>
                        <td class="center"><?= $i + 1 ?></td>
                        <td><?= h($c['case_number']) ?></td>
                        <td class="center"><?= h($c['cfa_type'] ?: 'KP Form 20') ?></td>
                        <td><?= h($c['respondent_name'] ?: '—') ?></td>
                        <td><?= h($c['complainant_name'] ?: '—') ?></td>
                        <td><?= h($c['cfa_reason'] ?: '—') ?></td>
                        <td><?= h($c['requested_resolution'] ?: '—') ?></td>
                        <td class="center"><?= h(dateLabel($c['cfa_date'] ?: $c['cfa_encoded'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$cases): ?>
                    <tr><td colspan="8" class="center">No Certificate to File Action records were issued in this reporting period.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <p class="legend">Figures are generated from CFA issuances recorded from <?= h(dateLabel($startDate)) ?> to <?= h(dateLabel($endDate)) ?> (Total: <?= count($cases) ?>).</p>

<?php elseif ($type === 'monitoring'): ?>
    <table class="meta">
        <tr>
            <td>
                <p>REGION: <b><?= h($region) ?></b></p>
                <p>CITY/MUNICIPALITY: <b><?= h($city) ?></b></p>
                <p>PROVINCE: <b><?= h($province) ?></b></p>
                <p>BARANGAY: <b><?= h($barangay) ?></b></p>
            </td>
            <td>
                <p>REPORTING PERIOD: <b><?= h($quarterLabel) ?></b></p>
                <p>CALENDAR YEAR: <b><?= $year ?></b></p>
                <p>DATE ACCOMPLISHED: <b><?= h(dateLabel($accomplished)) ?></b></p>
            </td>
        </tr>
    </table>
    <div class="heading">
        <h1>LUPONG TAGAPAMAYAPA REPORT</h1>
        <h2>SUMMARY OF CASES FILED AND ACTIONS TAKEN</h2>
        <p>&ldquo;<?= h($periodLabel) ?>&rdquo;</p>
    </div>
    <table class="formal-table monitor">
        <thead>
            <tr>
                <th rowspan="3" style="width:9%;">COVERING MONTH</th>
                <th colspan="4">NUMBER OF CASES FILED</th>
                <th colspan="11">ACTION TAKEN BY THE LUPONG TAGAPAMAYAPA</th>
                <th rowspan="3" style="width:10%;">ESTIMATED GOV&apos;T SAVINGS</th>
            </tr>
            <tr>
                <th colspan="3">Nature of Disputes</th>
                <th rowspan="2">Total</th>
                <th colspan="4">Settled Cases</th>
                <th colspan="7">Unsettled Cases</th>
            </tr>
            <tr>
                <th>Crim</th>
                <th>Civil</th>
                <th>Oth</th>
                <th>Med</th>
                <th>Conc</th>
                <th>Arb</th>
                <th>Total</th>
                <th>Rep</th>
                <th>Drop</th>
                <th>Pend</th>
                <th>Dism</th>
                <th>CFA</th>
                <th>Ref</th>
                <th>Total</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($monthsMatrix as $mRow): ?>
                <tr>
                    <td class="month-col"><?= h($mRow['label']) ?></td>
                    <td><?= (int) $mRow['crim'] ?></td>
                    <td><?= (int) $mRow['civil'] ?></td>
                    <td><?= (int) $mRow['oth'] ?></td>
                    <td class="total-col"><?= (int) $mRow['nat_tot'] ?></td>
                    <td><?= (int) $mRow['med'] ?></td>
                    <td><?= (int) $mRow['conc'] ?></td>
                    <td><?= (int) $mRow['arb'] ?></td>
                    <td class="total-col"><?= (int) $mRow['set_tot'] ?></td>
                    <td><?= (int) $mRow['rep'] ?></td>
                    <td><?= (int) $mRow['drop'] ?></td>
                    <td><?= (int) $mRow['pend'] ?></td>
                    <td><?= (int) $mRow['dism'] ?></td>
                    <td><?= (int) $mRow['cfa'] ?></td>
                    <td><?= (int) $mRow['referred'] ?></td>
                    <td class="total-col"><?= (int) $mRow['uns_tot'] ?></td>
                    <td>PHP <?= number_format((int) $mRow['set_tot'] * $savingsRate, 2) ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="total-row">
                <td>TOTAL</td>
                <td><?= (int) $totals['crim'] ?></td>
                <td><?= (int) $totals['civil'] ?></td>
                <td><?= (int) $totals['oth'] ?></td>
                <td><?= (int) $totals['nat_tot'] ?></td>
                <td><?= (int) $totals['med'] ?></td>
                <td><?= (int) $totals['conc'] ?></td>
                <td><?= (int) $totals['arb'] ?></td>
                <td><?= (int) $totals['set_tot'] ?></td>
                <td><?= (int) $totals['rep'] ?></td>
                <td><?= (int) $totals['drop'] ?></td>
                <td><?= (int) $totals['pend'] ?></td>
                <td><?= (int) $totals['dism'] ?></td>
                <td><?= (int) $totals['cfa'] ?></td>
                <td><?= (int) $totals['referred'] ?></td>
                <td><?= (int) $totals['uns_tot'] ?></td>
                <td>PHP <?= number_format($estimatedSavings, 2) ?></td>
            </tr>
        </tbody>
    </table>
    <table class="signatures">
        <tr>
            <td>
                <p>Prepared by:</p>
                <div class="line"></div>
                <b><?= h($secretary) ?></b><br>Lupon Member / Secretary
            </td>
            <td>
                <p>Noted by:</p>
                <div class="line"></div>
                <b><?= h($pb) ?></b><br>Punong Barangay
            </td>
            <td>
                <p>Attested by:</p>
                <div class="line"></div>
                <b><?= h($secretary) ?></b><br>Barangay Secretary
            </td>
        </tr>
    </table>

<?php elseif ($type === 'form8'): ?>
    <div class="heading">
        <img class="logo-left" src="<?= h($leftLogo) ?>" alt="Barangay Seal">
        <img class="logo-right" src="<?= h($rightLogo) ?>" alt="City Seal">
        <h1>CY <?= $year ?> LUPONG TAGAPAMAYAPA INCENTIVES AWARDS</h1>
        <h2>LTIA FORM 8. KP CASE RECORD AND SETTLEMENT LOG</h2>
        <p><?= h($periodLabel) ?></p>
    </div>
    <table class="form-info-table">
        <tr>
            <td><b>Category:</b> Lupong Tagapamayapa</td>
            <td><b>Punong Barangay:</b> <?= h($pb) ?></td>
        </tr>
        <tr>
            <td><b>Barangay:</b> <?= h($barangay) ?></td>
            <td><b>City/Municipality:</b> <?= h($city) ?></td>
        </tr>
        <tr>
            <td><b>Province:</b> <?= h($province) ?></td>
            <td><b>Region:</b> <?= h($region) ?></td>
        </tr>
    </table>
    <div class="wide">
        <table class="formal-table small">
            <thead>
                <tr>
                    <th style="width:3%;">No.</th>
                    <th style="width:8%;">1<br>Case No.</th>
                    <th style="width:12%;">2<br>Case Title</th>
                    <th style="width:6%;">3<br>Nature</th>
                    <th style="width:11%;">4<br>Complaint Title</th>
                    <th style="width:7%;">5<br>Date Filed</th>
                    <th style="width:8%;">6<br>Initial Confrontation</th>
                    <th style="width:7%;">7<br>Action Taken</th>
                    <th style="width:8%;">8<br>Settlement / Award Date</th>
                    <th style="width:7%;">9<br>Execution Date</th>
                    <th style="width:11%;">10<br>Main Point of Agreement</th>
                    <th style="width:6%;">11<br>Compliance</th>
                    <th style="width:6%;">12<br>Remarks</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($cases as $i => $c):
                    $isAward = !empty($c['award_date']);
                    $action = $isAward ? 'Arbitration' : (!empty($c['settlement_date']) ? ((int) $c['completed_conciliation'] > 0 ? 'Conciliation' : 'Mediation') : ($c['case_status'] ?: 'Pending'));
                    $statusMap = [
                        'Complied' => 'CC',
                        'Fully Paid' => 'CC',
                        'Partially Paid' => 'PC',
                        'Pending' => 'NC',
                        'Overdue' => 'NC',
                        'Violated' => 'NC',
                    ];
                ?>
                    <tr>
                        <td class="center"><?= $i + 1 ?></td>
                        <td><?= h($c['case_number']) ?></td>
                        <td><?= h(trim(($c['complainant_name'] ?: 'Complainant') . ' vs. ' . ($c['respondent_name'] ?: 'Respondent'))) ?></td>
                        <td class="center"><?= h($c['case_type']) ?></td>
                        <td><?= h($c['complaint_title'] ?: $c['category_name']) ?></td>
                        <td class="center"><?= h(dateLabel($c['effective_docket_date'])) ?></td>
                        <td class="center"><?= h(dateLabel($c['initial_confrontation_date'])) ?></td>
                        <td class="center"><?= h($action) ?></td>
                        <td class="center"><?= h(dateLabel($isAward ? $c['award_date'] : $c['settlement_date'])) ?></td>
                        <td class="center"><?= h(dateLabel($c['execution_date'])) ?></td>
                        <td><?= h($isAward ? $c['award_details'] : $c['agreement_details']) ?></td>
                        <td class="center"><?= h($statusMap[$c['compliance_status'] ?? ''] ?? '') ?></td>
                        <td class="center"><?= h($c['case_status']) ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$cases): ?>
                    <tr><td colspan="13" class="center">No docketed cases were filed in this reporting period.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <p class="legend"><b>Legend:</b> CC = Complete Compliance; PC = Partial Compliance; NC = Non-compliance. Scope: <?= h(dateLabel($startDate)) ?> to <?= h(dateLabel($endDate)) ?> (Total Cases: <?= count($cases) ?>).</p>

<?php else: ?>
    <div class="heading">
        <img class="logo-left" src="<?= h($leftLogo) ?>" alt="Barangay Seal">
        <img class="logo-right" src="<?= h($rightLogo) ?>" alt="City Seal">
        <h1>CY <?= $year ?> LUPONG TAGAPAMAYAPA INCENTIVES AWARDS</h1>
        <h2>LTIA FORM 06 &mdash; SUMMARY OF CASES</h2>
        <p><?= h($barangay . ', ' . $city . ', ' . $province) ?> &bull; <?= h($periodLabel) ?></p>
    </div>
    <table class="form-info-table">
        <tr>
            <td><b>Punong Barangay:</b> <?= h($pb) ?></td>
            <td><b>Population:</b> <?= h($meta['population']) ?></td>
        </tr>
        <tr>
            <td><b>City Mayor:</b> <?= h($meta['mayor_name']) ?></td>
            <td><b>Land Area:</b> <?= h($meta['land_area']) ?></td>
        </tr>
        <tr>
            <td><b>Brgy. IRA:</b> <?= h($meta['barangay_ira']) ?></td>
            <td><b>Total No. of Cases:</b> <?= (int) $totals['total'] ?></td>
        </tr>
    </table>
    <table class="formal-table monitor">
        <thead>
            <tr>
                <th rowspan="2" style="width:7%;">MONTH</th>
                <th colspan="4">NATURE OF CASES (1)</th>
                <th colspan="4">SETTLED (2)</th>
                <th colspan="6">NOT SETTLED (3)</th>
                <th rowspan="2" style="width:7%;">TOTAL<br>FILED</th>
            </tr>
            <tr>
                <th>Crim<br>(1a)</th>
                <th>Civil<br>(1b)</th>
                <th>Oth<br>(1c)</th>
                <th>Total<br>(1d)</th>
                <th>Med<br>(2a)</th>
                <th>Conc<br>(2b)</th>
                <th>Arb<br>(2c)</th>
                <th>Total<br>(2d)</th>
                <th>Pend<br>(3a)</th>
                <th>Dism<br>(3b)</th>
                <th>Rep<br>(3c)</th>
                <th>CFA<br>(3d)</th>
                <th>Drop<br>(3e)</th>
                <th>Total<br>(3f)</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($monthsMatrix as $mRow): ?>
                <tr>
                    <td class="month-col"><?= h($mRow['label']) ?></td>
                    <td><?= (int) $mRow['crim'] ?></td>
                    <td><?= (int) $mRow['civil'] ?></td>
                    <td><?= (int) $mRow['oth'] ?></td>
                    <td class="total-col"><?= (int) $mRow['nat_tot'] ?></td>
                    <td><?= (int) $mRow['med'] ?></td>
                    <td><?= (int) $mRow['conc'] ?></td>
                    <td><?= (int) $mRow['arb'] ?></td>
                    <td class="total-col"><?= (int) $mRow['set_tot'] ?></td>
                    <td><?= (int) $mRow['pend'] ?></td>
                    <td><?= (int) $mRow['dism'] ?></td>
                    <td><?= (int) $mRow['rep'] ?></td>
                    <td><?= (int) $mRow['cfa'] ?></td>
                    <td><?= (int) $mRow['drop'] ?></td>
                    <td class="total-col"><?= (int) $mRow['uns_tot'] ?></td>
                    <td class="total-col"><?= (int) $mRow['total'] ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="total-row">
                <td>TOTAL</td>
                <td><?= (int) $totals['crim'] ?></td>
                <td><?= (int) $totals['civil'] ?></td>
                <td><?= (int) $totals['oth'] ?></td>
                <td><?= (int) $totals['nat_tot'] ?></td>
                <td><?= (int) $totals['med'] ?></td>
                <td><?= (int) $totals['conc'] ?></td>
                <td><?= (int) $totals['arb'] ?></td>
                <td><?= (int) $totals['set_tot'] ?></td>
                <td><?= (int) $totals['pend'] ?></td>
                <td><?= (int) $totals['dism'] ?></td>
                <td><?= (int) $totals['rep'] ?></td>
                <td><?= (int) $totals['cfa'] ?></td>
                <td><?= (int) $totals['drop'] ?></td>
                <td><?= (int) $totals['uns_tot'] ?></td>
                <td><?= (int) $totals['total'] ?></td>
            </tr>
        </tbody>
    </table>
    <p class="legend">Figures are generated from cases docketed from <?= h(dateLabel($startDate)) ?> to <?= h(dateLabel($endDate)) ?> (Settled Rate: <?= (int) $report['settled_pct'] ?>%, Criminal/Civil: <?= (int) $totals['crim'] ?>/<?= (int) $totals['civil'] ?>, CFA: <?= (int) $totals['cfa'] ?>). Each case is counted once by its latest recorded disposition.</p>
<?php endif; ?>
</main>
</body>
</html>
<?php
$renderedHtml = (string) ob_get_clean();
if ($isPdf) {
    $fileLabel = sprintf('agap-%s-%d-%s.pdf', $type, $year, $periodInfo['period_code']);
    OfficialReportService::streamPdfDownload($renderedHtml, $fileLabel, 'landscape', 'A4');
}
echo $renderedHtml;
