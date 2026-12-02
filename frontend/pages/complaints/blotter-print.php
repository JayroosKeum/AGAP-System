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
require_once __DIR__ . '/../../../backend/models/Setting.php';
require_once __DIR__ . '/../../../backend/services/PiiCryptoService.php';

$db = (new Database())->connect();
if (!agapHasRole(['BPSO', 'Administrator', 'Super Administrator', 'Lupon Clerk', 'Lupon Member', 'Barangay Secretary', 'Secretary'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$complaintId = filter_var($_GET['id'] ?? $_GET['complaint_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$activeRoleName = agapGetRoleName($db);
if (!$complaintId || !agapCanAccessComplaint($db, (int) $complaintId, agapSessionUserId(), $activeRoleName, 'read')) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => 'Requested blotter record could not be found or is unavailable.',
    ];
    header('Location: ' . ($activeRoleName === 'BPSO' ? 'bpso-validation-queue.php' : 'complaint-list.php'));
    exit;
}

$stmt = $db->prepare(
    "SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title,
            c.intake_source, c.concern_type, c.identity_submission_mode,
            c.bpso_status, c.bpso_blotter_no, c.bpso_respondent_in_tumana,
            c.bpso_identity_verified, c.bpso_reviewed_at, c.bpso_rejection_reason,
            c.status, c.incident_date, c.incident_time, c.incident_purok,
            c.incident_location, c.incident_street, c.narrative, c.additional_details,
            c.created_at, cat.category_name,
            TRIM(CONCAT_WS(' ', bu.first_name, NULLIF(bu.last_name, '-'))) AS bpso_reviewer_name,
            TRIM(CONCAT_WS(' ', enc.first_name, NULLIF(enc.last_name, '-'))) AS encoded_by_name
     FROM complaints c
     LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
     LEFT JOIN users bu ON bu.user_id = c.bpso_reviewed_by
     LEFT JOIN users enc ON enc.user_id = c.encoded_by
     WHERE c.complaint_id = ? AND c.deleted_at IS NULL
     LIMIT 1"
);
$stmt->execute([(int) $complaintId]);
$raw = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$raw) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => 'Blotter record could not be found.',
    ];
    header('Location: ' . ($activeRoleName === 'BPSO' ? 'bpso-validation-queue.php' : 'complaint-list.php'));
    exit;
}
$record = PiiCryptoService::decryptPayload($raw);

$pStmt = $db->prepare(
    "SELECT cp.party_type, cp.resident_id, r.first_name, r.middle_name, r.last_name, r.suffix,
            r.contact_no, r.address, r.purok
     FROM complaint_parties cp
     INNER JOIN residents r ON r.resident_id = cp.resident_id
     WHERE cp.complaint_id = ? AND cp.party_type IN ('Complainant', 'Respondent')
     ORDER BY cp.party_id ASC"
);
$pStmt->execute([(int) $complaintId]);
$parties = PiiCryptoService::decryptPayload($pStmt->fetchAll(PDO::FETCH_ASSOC));

$formatName = static function (array $p): string {
    $ln = trim((string) ($p['last_name'] ?? ''));
    return trim(implode(' ', array_filter([
        $p['first_name'] ?? '',
        $p['middle_name'] ?? '',
        $ln !== '-' ? $ln : '',
        $p['suffix'] ?? '',
    ])));
};

$complainants = [];
$respondents = [];
foreach ($parties as $p) {
    $entry = [
        'name' => $formatName($p) ?: 'Unspecified',
        'contact' => trim((string) ($p['contact_no'] ?? '')) ?: '—',
        'address' => trim(implode(', ', array_filter([$p['address'] ?? '', $p['purok'] ?? '']))) ?: '—',
    ];
    if (strcasecmp((string) ($p['party_type'] ?? ''), 'Respondent') === 0) {
        $respondents[] = $entry;
    } else {
        $complainants[] = $entry;
    }
}

$isAnonymous = (($record['identity_submission_mode'] ?? '') === 'Withheld');
if ($isAnonymous) {
    $complainants = [['name' => 'Identity Withheld / Anonymous Reporter', 'contact' => '—', 'address' => '—']];
} elseif (!$complainants) {
    $complainants = [['name' => 'Walk-in Complainant', 'contact' => '—', 'address' => '—']];
}
if (!$respondents) {
    $respondents = [['name' => 'Unspecified Respondent', 'contact' => '—', 'address' => '—']];
}

$sysSettings = Setting::all($db);
$barangayName = strtoupper((string) ($sysSettings['barangay_name'] ?? 'BARANGAY TUMANA'));
$cityName = strtoupper((string) ($sysSettings['city_name'] ?? 'LUNGSOD NG MARIKINA'));
$barangayAddr = (string) ($sysSettings['barangay_hall_address'] ?? 'E. Rodriguez St., Barangay Tumana, Marikina City, Metro Manila');
$barangayContact = (string) ($sysSettings['barangay_contact'] ?? '(02) 8942-0123');
$captainName = (string) ($sysSettings['captain_name'] ?? 'HON. AKIKO LYNNE CENTENO');

$blotterNo = trim((string) ($record['bpso_blotter_no'] ?? ''));
$intakeRef = trim((string) ($record['intake_reference'] ?? '')) ?: ('CMP-' . $complaintId);
$displayBlotterRef = $blotterNo !== '' ? $blotterNo : $intakeRef;
$isWalkIn = (($record['intake_source'] ?? 'Online') === 'Walk-in');
$bpsoStatus = trim((string) ($record['bpso_status'] ?? 'Pending BPSO Review'));
$recordedDate = !empty($record['bpso_reviewed_at'])
    ? date('F j, Y · g:i A', strtotime((string) $record['bpso_reviewed_at']))
    : (!empty($record['created_at']) ? date('F j, Y · g:i A', strtotime((string) $record['created_at'])) : date('F j, Y'));

$incidentDateLabel = !empty($record['incident_date'])
    ? date('F j, Y', strtotime((string) $record['incident_date']))
    : 'Not specified';
if (!empty($record['incident_time'])) {
    $incidentDateLabel .= ' at ' . date('g:i A', strtotime((string) $record['incident_time']));
}

$placeParts = array_filter([
    trim((string) ($record['incident_street'] ?? '')),
    trim((string) ($record['incident_location'] ?? '')),
    trim((string) ($record['incident_purok'] ?? '')),
], static fn (string $v): bool => $v !== '');
$incidentPlace = $placeParts ? implode(', ', array_unique($placeParts)) : 'Barangay Tumana, Marikina City';

$bpsoOfficer = trim((string) ($record['bpso_reviewer_name'] ?? '')) ?: (trim((string) ($record['encoded_by_name'] ?? '')) ?: 'BPSO Desk Officer');
$backUrl = $activeRoleName === 'BPSO' ? 'bpso-validation-queue.php' : ('complaint-details.php?id=' . (int) $complaintId);

$tumanaLogoPath = __DIR__ . '/../../assets/images/tumana_logo.jpg';
$marikinaLogoPath = __DIR__ . '/../../assets/images/marikina_logo.jpg';
$hasTumanaLogo = file_exists($tumanaLogoPath);
$hasMarikinaLogo = file_exists($marikinaLogoPath);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Official Barangay Blotter — <?= htmlspecialchars($displayBlotterRef, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" href="../../assets/images/tumana_logo.jpg" type="image/jpeg">
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: 'Segoe UI', Arial, Helvetica, sans-serif;
            background: #f1f5f9;
            color: #0f172a;
            margin: 0;
            padding: 20px 12px 40px;
            line-height: 1.45;
        }
        .action-bar {
            max-width: 8.5in;
            margin: 0 auto 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            border-radius: 10px;
            padding: 10px 16px;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.05);
        }
        .action-bar-title { font-size: 0.9rem; font-weight: 800; color: #0f172a; }
        .action-bar-btns { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn-back, .btn-print {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 8px;
            font-size: 0.83rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
        }
        .btn-back { background: #ffffff; color: #334155; border: 1px solid #cbd5e1; }
        .btn-back:hover { background: #f8fafc; }
        .btn-print { background: #0f172a; color: #ffffff; border: 1px solid #0f172a; }
        .btn-print:hover { background: #1e293b; }
        .sheet {
            width: 8.5in;
            max-width: 100%;
            min-height: 10.6in;
            margin: 0 auto;
            background: #ffffff;
            border: 1px solid #cbd5e1;
            box-shadow: 0 6px 24px rgba(15, 23, 42, 0.08);
            padding: 0.5in 0.58in;
        }
        .header-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
        .header-logo { width: 74px; vertical-align: middle; }
        .header-logo img { width: 64px; height: 64px; object-fit: contain; }
        .header-center { text-align: center; vertical-align: middle; line-height: 1.25; }
        .header-rep { font-size: 9pt; color: #334155; }
        .header-brgy { font-size: 13pt; font-weight: 800; color: #0f172a; letter-spacing: 0.04em; }
        .header-city { font-size: 10pt; font-weight: 700; color: #1e293b; }
        .header-meta { font-size: 7.8pt; color: #475569; margin-top: 2px; }
        .header-rule { border: 0; border-top: 2.5px solid #0f172a; margin: 10px 0 14px; }
        .doc-title-box { text-align: center; margin-bottom: 14px; }
        .doc-title-box h1 { margin: 0; font-size: 13.5pt; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; }
        .doc-title-box p { margin: 3px 0 0; font-size: 8.5pt; font-weight: 700; color: #475569; text-transform: uppercase; letter-spacing: 0.06em; }
        .meta-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin-bottom: 14px; }
        .meta-cell { border: 1px solid #cbd5e1; padding: 7px 10px; background: #f8fafc; }
        .meta-cell span { display: block; font-size: 7.2pt; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.04em; }
        .meta-cell strong { display: block; font-size: 9.2pt; color: #0f172a; margin-top: 2px; }
        .section-heading { font-size: 8.6pt; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #0f172a; border-bottom: 1.5px solid #334155; padding-bottom: 3px; margin: 14px 0 8px; }
        .party-table { width: 100%; border-collapse: collapse; margin-bottom: 10px; font-size: 9pt; }
        .party-table th, .party-table td { border: 1px solid #cbd5e1; padding: 7px 9px; text-align: left; vertical-align: top; }
        .party-table th { background: #f8fafc; font-size: 7.8pt; font-weight: 700; color: #475569; text-transform: uppercase; width: 20%; }
        .narrative-box { border: 1px solid #cbd5e1; padding: 12px 14px; min-height: 150px; font-size: 9.6pt; line-height: 1.55; white-space: pre-wrap; background: #ffffff; }
        .sig-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 18px; margin-top: 34px; }
        .sig-block { text-align: center; font-size: 8.5pt; }
        .sig-line { border-top: 1px solid #0f172a; margin-top: 38px; padding-top: 5px; font-weight: 700; color: #0f172a; }
        .sig-role { font-size: 7.6pt; color: #475569; margin-top: 2px; }
        @media print {
            @page { size: letter portrait; margin: 0.45in; }
            body { background: #ffffff; padding: 0; }
            .action-bar { display: none !important; }
            .sheet { width: 100%; min-height: auto; border: 0; box-shadow: none; padding: 0; }
        }
    </style>
</head>
<body>
    <div class="action-bar">
        <div class="action-bar-title">Printable Official Barangay Blotter Form &middot; <?= htmlspecialchars($displayBlotterRef, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="action-bar-btns">
            <a class="btn-back" href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>">&larr; Back to Blotter List</a>
            <button type="button" class="btn-print" id="btnPrintBlotterSheet" onclick="window.print()">Print Official Blotter</button>
        </div>
    </div>

    <main class="sheet">
        <table class="header-table">
            <tr>
                <td class="header-logo">
                    <?php if ($hasTumanaLogo): ?>
                        <img src="../../assets/images/tumana_logo.jpg" alt="Barangay Tumana Seal">
                    <?php endif; ?>
                </td>
                <td class="header-center">
                    <div class="header-rep">REPUBLIKA NG PILIPINAS</div>
                    <div class="header-city"><?= htmlspecialchars($cityName, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="header-brgy"><?= htmlspecialchars($barangayName, ENT_QUOTES, 'UTF-8') ?></div>
                    <div class="header-meta"><?= htmlspecialchars($barangayAddr, ENT_QUOTES, 'UTF-8') ?> &middot; Tel: <?= htmlspecialchars($barangayContact, ENT_QUOTES, 'UTF-8') ?></div>
                </td>
                <td class="header-logo" style="text-align:right;">
                    <?php if ($hasMarikinaLogo): ?>
                        <img src="../../assets/images/marikina_logo.jpg" alt="Marikina City Seal">
                    <?php endif; ?>
                </td>
            </tr>
        </table>
        <hr class="header-rule">

        <div class="doc-title-box">
            <h1>Official Barangay Blotter Entry</h1>
            <p>Barangay Public Safety Office (BPSO) &mdash; Preliminary Incident &amp; Intake Record</p>
        </div>

        <div class="meta-grid">
            <div class="meta-cell">
                <span>Blotter Reference No.</span>
                <strong style="font-family:monospace;"><?= htmlspecialchars($blotterNo !== '' ? $blotterNo : ($intakeRef . ' (Pending Blotter #)'), ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div class="meta-cell">
                <span>Intake Reference / Channel</span>
                <strong><?= htmlspecialchars($intakeRef, ENT_QUOTES, 'UTF-8') ?> &middot; <?= $isWalkIn ? 'Walk-in' : 'Online' ?></strong>
            </div>
            <div class="meta-cell">
                <span>Date &amp; Time Logged</span>
                <strong><?= htmlspecialchars($recordedDate, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div class="meta-cell">
                <span>Concern Classification</span>
                <strong><?= htmlspecialchars((string) ($record['concern_type'] ?: 'Unclassified'), ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div class="meta-cell">
                <span>BPSO Validation Status</span>
                <strong><?= htmlspecialchars($bpsoStatus, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div class="meta-cell">
                <span>Subject / Nature</span>
                <strong><?= htmlspecialchars((string) ($record['complaint_title'] ?: ($record['category_name'] ?: 'Incident Entry')), ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
        </div>

        <div class="section-heading">I. Parties Involved</div>
        <table class="party-table">
            <?php foreach ($complainants as $idx => $comp): ?>
                <tr>
                    <th>Complainant <?= count($complainants) > 1 ? '#' . ($idx + 1) : '' ?></th>
                    <td><strong><?= htmlspecialchars($comp['name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                    <th>Contact / Address</th>
                    <td><?= htmlspecialchars($comp['contact'], ENT_QUOTES, 'UTF-8') ?> &middot; <?= htmlspecialchars($comp['address'], ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($respondents as $idx => $resp): ?>
                <tr>
                    <th>Respondent <?= count($respondents) > 1 ? '#' . ($idx + 1) : '' ?></th>
                    <td><strong><?= htmlspecialchars($resp['name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                    <th>Contact / Address</th>
                    <td><?= htmlspecialchars($resp['contact'], ENT_QUOTES, 'UTF-8') ?> &middot; <?= htmlspecialchars($resp['address'], ENT_QUOTES, 'UTF-8') ?></td>
                </tr>
            <?php endforeach; ?>
        </table>

        <div class="section-heading">II. Incident Particulars</div>
        <table class="party-table">
            <tr>
                <th>Date &amp; Time of Incident</th>
                <td><?= htmlspecialchars($incidentDateLabel, ENT_QUOTES, 'UTF-8') ?></td>
                <th>Place of Incident</th>
                <td><?= htmlspecialchars($incidentPlace, ENT_QUOTES, 'UTF-8') ?></td>
            </tr>
        </table>

        <div class="section-heading">III. Statement of Facts / Narrative (Salaysay)</div>
        <div class="narrative-box"><?= htmlspecialchars((string) ($record['narrative'] ?: 'No narrative provided.'), ENT_QUOTES, 'UTF-8') ?><?php if (trim((string) ($record['additional_details'] ?? '')) !== ''): ?>


Additional Context:
<?= htmlspecialchars(trim((string) $record['additional_details']), ENT_QUOTES, 'UTF-8') ?><?php endif; ?></div>

        <div class="sig-grid">
            <div class="sig-block">
                <div class="sig-line"><?= htmlspecialchars($complainants[0]['name'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="sig-role">Complainant / Reporting Party</div>
            </div>
            <div class="sig-block">
                <div class="sig-line"><?= htmlspecialchars($bpsoOfficer, ENT_QUOTES, 'UTF-8') ?></div>
                <div class="sig-role">Attending BPSO Desk Officer</div>
            </div>
            <div class="sig-block">
                <div class="sig-line"><?= htmlspecialchars($captainName, ENT_QUOTES, 'UTF-8') ?></div>
                <div class="sig-role">Punong Barangay / Lupon Chairman</div>
            </div>
        </div>
    </main>
</body>
</html>
