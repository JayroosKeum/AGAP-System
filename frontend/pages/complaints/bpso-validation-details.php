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
require_once __DIR__ . '/../../../backend/services/BpsoIntakeService.php';
require_once __DIR__ . '/../../../backend/services/ComplaintInformationService.php';
require_once __DIR__ . '/../../../backend/services/PiiCryptoService.php';

$db = (new Database())->connect();
if (!agapHasRole(['BPSO', 'Administrator', 'Super Administrator'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$complaintId = (int) ($_GET['id'] ?? 0);
if ($complaintId <= 0) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => 'Select a submission from the BPSO Validation Queue to view its details.',
    ];
    header('Location: bpso-validation-queue.php');
    exit;
}

$activeRoleName = agapGetRoleName($db);
$isBpsoUser = ($activeRoleName === 'BPSO');
$canValidateBpsoIntake = in_array($activeRoleName, ['BPSO', 'Administrator', 'Super Administrator'], true);

if (!agapCanAccessComplaint($db, $complaintId, agapSessionUserId(), $activeRoleName, 'read')) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => "Complaint #{$complaintId} could not be found or is unavailable.",
    ];
    header('Location: bpso-validation-queue.php');
    exit;
}

$stmt = $db->prepare(
    "SELECT c.complaint_id, c.liso_assigned_to, c.screening_decision, c.status, c.submitted_by, c.is_draft,
            c.bpso_status, c.bpso_blotter_no, c.bpso_respondent_in_tumana, c.bpso_identity_verified,
            c.bpso_private_notes, c.bpso_rejection_reason, c.bpso_reviewed_at, c.concern_type,
            c.assigned_queue, c.resolution_notes,
            c.intake_source, c.intake_reference, c.complaint_number, c.complaint_title,
            c.created_at, c.incident_date, c.incident_time, c.incident_purok,
            c.incident_location, c.incident_street, c.additional_details, c.narrative,
            TRIM(CONCAT_WS(' ', bpso_u.first_name, bpso_u.last_name)) AS bpso_reviewer_name,
            TRIM(CONCAT_WS(' ', liso_u.first_name, liso_u.last_name)) AS liso_assigned_name
     FROM complaints c
     LEFT JOIN users bpso_u ON bpso_u.user_id = c.bpso_reviewed_by
     LEFT JOIN users liso_u ON liso_u.user_id = c.liso_assigned_to
     WHERE c.complaint_id = ? AND c.deleted_at IS NULL
     LIMIT 1"
);
$stmt->execute([$complaintId]);
$rawMeta = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
if (!$rawMeta) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => "Complaint #{$complaintId} could not be found.",
    ];
    header('Location: bpso-validation-queue.php');
    exit;
}

$intakeScreeningMeta = PiiCryptoService::decryptPayload($rawMeta);
$bpsoStatusVal = trim((string) ($intakeScreeningMeta['bpso_status'] ?? 'Pending BPSO Review'));
$informationRequests = (new ComplaintInformationService($db))->history($complaintId);

$bpStmt = $db->prepare(
    "SELECT cp.party_type, r.first_name, r.middle_name, r.last_name, r.contact_no,
            r.address, r.purok, r.is_tenant, r.residency_verified
     FROM complaint_parties cp
     INNER JOIN residents r ON r.resident_id = cp.resident_id
     WHERE cp.complaint_id = ? AND cp.party_type IN ('Complainant', 'Respondent')"
);
$bpStmt->execute([$complaintId]);
$bpsoParties = PiiCryptoService::decryptPayload($bpStmt->fetchAll(PDO::FETCH_ASSOC));

$bpsoFullName = static function (array $p): string {
    $ln = trim((string) ($p['last_name'] ?? ''));
    return trim(implode(' ', array_filter([
        $p['first_name'] ?? '',
        $p['middle_name'] ?? '',
        $ln !== '-' ? $ln : '',
    ])));
};

$bpsoComplainant = [];
$bpsoComplainantNamesList = [];
$bpsoRespondentNamesList = [];
$bpsoRespondentAddrList = [];
foreach ($bpsoParties as $bp) {
    $bpName = $bpsoFullName($bp);
    if (strcasecmp((string) ($bp['party_type'] ?? ''), 'Respondent') === 0) {
        if ($bpName !== '') $bpsoRespondentNamesList[] = $bpName;
        $rAddr = trim(implode(', ', array_filter([$bp['address'] ?? '', $bp['purok'] ?? ''])));
        if ($rAddr !== '') $bpsoRespondentAddrList[] = $rAddr;
    } elseif (strcasecmp((string) ($bp['party_type'] ?? ''), 'Complainant') === 0) {
        if (!$bpsoComplainant) $bpsoComplainant = $bp;
        if ($bpName !== '') $bpsoComplainantNamesList[] = $bpName;
    }
}

$bpsoComplainantName = $bpsoComplainantNamesList ? implode(', ', array_unique($bpsoComplainantNamesList)) : 'Complainant';
$bpsoRespondentName = $bpsoRespondentNamesList ? implode(', ', array_unique($bpsoRespondentNamesList)) : 'Respondent not specified';
$bpsoComplainantAddress = trim(implode(', ', array_filter([$bpsoComplainant['address'] ?? '', $bpsoComplainant['purok'] ?? '']))) ?: 'No address provided';
$bpsoRespondentAddress = $bpsoRespondentAddrList ? implode(' · ', array_unique($bpsoRespondentAddrList)) : 'No address provided';

$bpsoRawPlaceParts = array_filter([
    trim((string) ($intakeScreeningMeta['incident_street'] ?? '')),
    trim((string) ($intakeScreeningMeta['incident_location'] ?? '')),
    trim((string) ($intakeScreeningMeta['incident_purok'] ?? '')),
], static fn (string $v): bool => $v !== '');
$bpsoPlaceParts = [];
foreach ($bpsoRawPlaceParts as $part) {
    $duplicate = false;
    foreach ($bpsoPlaceParts as $existing) {
        if (strcasecmp($existing, $part) === 0 || stripos($existing, $part) !== false || stripos($part, $existing) !== false) {
            $duplicate = true;
            break;
        }
    }
    if (!$duplicate) {
        $bpsoPlaceParts[] = $part;
    }
}
$bpsoPlace = $bpsoPlaceParts ? implode(', ', $bpsoPlaceParts) : 'Not provided';
$bpsoIncidentDateTime = trim((string) ($intakeScreeningMeta['incident_date'] ?? ''));
if (!empty($intakeScreeningMeta['incident_time'])) {
    $bpsoIncidentDateTime .= ' ' . substr((string) $intakeScreeningMeta['incident_time'], 0, 5);
}

$refDisplay = trim((string) ($intakeScreeningMeta['bpso_blotter_no'] ?: ($intakeScreeningMeta['intake_reference'] ?: ('CMP-' . $complaintId))));
$headlineDisplay = ($bpsoComplainantNamesList && $bpsoRespondentNamesList)
    ? ($bpsoComplainantName . ' vs. ' . $bpsoRespondentName)
    : ((string) ($intakeScreeningMeta['complaint_title'] ?: $refDisplay));

$complaintFlash = $_SESSION['complaint_flash'] ?? null;
unset($_SESSION['complaint_flash']);

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/complaints.css'); ?>">
<link rel="stylesheet" href="../../assets/css/case-details-modern.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/case-details-modern.css'); ?>">

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content case-details-main">
        <?php include '../../layouts/navbar.php'; ?>

        <?php if ($complaintFlash && !empty($complaintFlash['message'])): ?>
            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    window.agapNotify && window.agapNotify(
                        <?php echo json_encode($complaintFlash['message']); ?>,
                        <?php echo json_encode(($complaintFlash['type'] ?? '') === 'success' ? 'success' : 'error'); ?>
                    );
                });
            </script>
        <?php endif; ?>

        <div class="cd-unified-shell">
            <header class="cd-shell-header">
                <div class="cd-breadcrumb-row">
                    <nav class="cd-breadcrumb" aria-label="Breadcrumb">
                        <span>BPSO Desk &amp; Blotter</span>
                        <span>&rsaquo;</span>
                        <a href="bpso-validation-queue.php">BPSO Validation Queue</a>
                        <span>&rsaquo;</span>
                        <span class="cd-breadcrumb-current"><?= htmlspecialchars($refDisplay, ENT_QUOTES, 'UTF-8') ?></span>
                    </nav>
                    <span class="cd-office-pill">BPSO Desk &amp; Blotter Validation</span>
                    <div class="agap-lang-switch" role="group" aria-label="Language toggle" style="display:inline-flex;align-items:center;border:1px solid #cbd5e1;border-radius:999px;overflow:hidden;background:#fff;margin-left:8px;">
                        <button type="button" class="agap-lang-btn active" data-set-lang="en" style="border:0;background:transparent;padding:3px 9px;font-size:0.72rem;font-weight:700;cursor:pointer;">EN</button>
                        <button type="button" class="agap-lang-btn" data-set-lang="tl" style="border:0;background:transparent;padding:3px 9px;font-size:0.72rem;font-weight:700;cursor:pointer;">TL</button>
                    </div>
                </div>

                <div class="cd-title-row" style="gap: 10px;">
                    <h1 class="cd-parties-headline"><?= htmlspecialchars($headlineDisplay, ENT_QUOTES, 'UTF-8') ?></h1>
                    <span class="case-stage-pill status-mediation"><?= htmlspecialchars($bpsoStatusVal, ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="sophos-ref-pill" style="margin-left: 2px;"><?= htmlspecialchars($refDisplay, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <p class="cd-subtitle">Record of BPSO preliminary validation and blotter action.</p>

                <?php if (in_array($bpsoStatusVal, ['Pending BPSO Review', 'Needs Clarification'], true)): ?>
                    <div class="cd-action-row">
                        <div class="cd-action-left">
                            <a href="complaint-details.php?id=<?= $complaintId ?>&amp;tab=overview#bpso-validation" class="cd-btn-green">
                                <span>Open BPSO Screening Controls &rarr;</span>
                            </a>
                        </div>
                    </div>
                <?php endif; ?>
            </header>

            <div class="cd-tab-content-area" style="padding: 18px 24px 28px;">
                <?php include __DIR__ . '/partials/bpso-action-summary.php'; ?>
            </div>
        </div>
    </div>
</div>

<?php include '../../layouts/footer.php'; ?>
