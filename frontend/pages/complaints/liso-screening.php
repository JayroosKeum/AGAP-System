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
require_once __DIR__ . '/../../../backend/services/ComplaintClassificationService.php';
require_once __DIR__ . '/partials/liso-screening-helper.php';

$db = (new Database())->connect();
if (!agapHasRole(['Lupon Member', 'Administrator', 'Super Administrator', 'Lupon Clerk'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$activeRoleName = agapGetRoleName($db);
$userId = agapSessionUserId();
$complaintId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

if ($complaintId <= 0) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => 'Select a pending intake from your screening queue to evaluate.',
    ];
    header('Location: ../dashboard/lupon-dashboard.php#jurisdictionQueue');
    exit;
}

$unavailableNotice = null;
$unavailableHttpCode = 404;

if (!agapCanAccessComplaint($db, $complaintId, $userId, $activeRoleName, 'read')) {
    $diagStmt = $db->prepare(
        'SELECT complaint_id, intake_reference, status, screening_decision, bpso_status, liso_assigned_to, is_draft, deleted_at
         FROM complaints
         WHERE complaint_id = ?
         LIMIT 1'
    );
    $diagStmt->execute([$complaintId]);
    $diagRow = $diagStmt->fetch(PDO::FETCH_ASSOC);

    if (!$diagRow || $diagRow['deleted_at'] !== null) {
        $unavailableHttpCode = 404;
        $unavailableNotice = [
            'badge' => 'Intake Not Found',
            'title' => "Complaint #{$complaintId} is not available",
            'message' => "Complaint #{$complaintId} could not be found in the active intake registry (it may not exist or may have been removed).",
        ];
    } else {
        $unavailableHttpCode = 403;
        $refText = trim((string) ($diagRow['intake_reference'] ?? '')) ?: "#{$complaintId}";
        $bpsoStatus = (string) ($diagRow['bpso_status'] ?? '');
        $assignedTo = (int) ($diagRow['liso_assigned_to'] ?? 0);
        if (!empty($diagRow['is_draft'])) {
            $reason = "Complaint {$refText} is still saved as a draft by the filer and has not been submitted for screening.";
        } elseif ($bpsoStatus !== '' && $bpsoStatus !== 'Endorsed to LISO') {
            $reason = "Complaint {$refText} is still at BPSO validation ({$bpsoStatus}) and has not yet been endorsed to LISO.";
        } elseif ($assignedTo > 0 && $assignedTo !== $userId) {
            $reason = "Complaint {$refText} is currently assigned to another LISO officer and is not in your screening queue.";
        } else {
            $reason = "Complaint {$refText} is outside your assigned screening queue or has already transitioned out of LISO intake.";
        }
        $unavailableNotice = [
            'badge' => 'Screening Unavailable',
            'title' => "Cannot open Complaint {$refText}",
            'message' => $reason,
        ];
    }
}

$record = $unavailableNotice === null ? agapLisoLoadComplaintRecord($db, $complaintId) : null;
if ($unavailableNotice === null && (!$record || !empty($record['is_draft']))) {
    $unavailableHttpCode = $record && !empty($record['is_draft']) ? 403 : 404;
    $unavailableNotice = [
        'badge' => $record && !empty($record['is_draft']) ? 'Draft Intake' : 'Intake Not Found',
        'title' => "Complaint #{$complaintId} is unavailable for screening",
        'message' => $record && !empty($record['is_draft'])
            ? "Complaint #{$complaintId} is still a draft and cannot be screened yet."
            : "Complaint #{$complaintId} could not be found or is unavailable.",
    ];
}

if ($unavailableNotice !== null) {
    http_response_code($unavailableHttpCode);
    $pageTitle = 'LISO Screening Unavailable | Complaint #' . $complaintId;
    include '../../layouts/header.php';
    ?>
    <link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
    <link rel="stylesheet" href="../../assets/css/complaints.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/complaints.css'); ?>">
    <div class="dashboard-layout">
        <?php include '../../layouts/sidebar.php'; ?>
        <div class="main-content case-details-main">
            <?php include '../../layouts/navbar.php'; ?>
            <main style="max-width:860px;margin:28px auto;padding:0 20px;">
                <section style="background:#fff;border:1px solid #e2e8f0;border-left:5px solid #d97706;border-radius:14px;padding:24px;box-shadow:0 8px 20px rgba(15,23,42,0.05);" role="status" aria-live="polite">
                    <span style="display:inline-block;padding:4px 10px;border-radius:999px;background:#fef3c7;color:#92400e;font-size:0.75rem;font-weight:700;margin-bottom:10px;"><?= htmlspecialchars($unavailableNotice['badge'], ENT_QUOTES, 'UTF-8') ?></span>
                    <h1 style="margin:0 0 8px;font-size:1.3rem;color:#0f172a;"><?= htmlspecialchars($unavailableNotice['title'], ENT_QUOTES, 'UTF-8') ?></h1>
                    <p style="margin:0 0 18px;color:#475569;line-height:1.55;"><?= htmlspecialchars($unavailableNotice['message'], ENT_QUOTES, 'UTF-8') ?></p>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;">
                        <a href="../dashboard/lupon-dashboard.php#jurisdictionQueue" style="display:inline-flex;align-items:center;padding:9px 16px;border-radius:9px;background:#0f766e;color:#fff;font-weight:700;font-size:0.86rem;text-decoration:none;">&larr; Back to Pending Screenings</a>
                        <a href="liso-completed-screenings.php" style="display:inline-flex;align-items:center;padding:9px 16px;border-radius:9px;border:1px solid #cbd5e1;background:#fff;color:#0f172a;font-weight:700;font-size:0.86rem;text-decoration:none;">View Completed Screenings</a>
                    </div>
                </section>
            </main>
        </div>
    </div>
    <?php
    include '../../layouts/footer.php';
    exit;
}

$decision = (string) ($record['screening_decision'] ?? 'Pending');
$isAlreadyScreened = !empty($record['case_id']) || in_array($decision, ['Eligible', 'Referred', 'Rejected', 'Duplicate'], true);
if ($isAlreadyScreened) {
    header('Location: liso-screening-summary.php?id=' . $complaintId);
    exit;
}

$isBpsoEndorsed = (($record['bpso_status'] ?? 'Endorsed to LISO') === 'Endorsed to LISO');
$hasResidentAccount = !empty($record['submitted_by']);
$informationRequests = (new ComplaintInformationService($db))->history($complaintId);
$awaitingResidentReply = false;
if ($informationRequests && $decision === 'Needs Information') {
    $latestReq = $informationRequests[count($informationRequests) - 1] ?? null;
    if ($latestReq && empty($latestReq['responded_at'])) {
        $awaitingResidentReply = true;
    }
}

$screeningCategories = ComplaintClassificationService::getCategories($db);
$currentCatId = (int) ($record['category_id'] ?? 0);
$currentSecCatId = (int) ($record['secondary_category_id'] ?? 0);
$currentOtherSpec = (string) ($record['other_category_specification'] ?? '');
$currentSecOtherSpec = (string) ($record['secondary_other_category_specification'] ?? '');
$currentCaseType = (string) ($record['case_type'] ?? 'Civil');
$currentTitle = trim((string) ($record['complaint_title'] ?? ''));
$needsLisoClassification = strcasecmp(trim($currentOtherSpec), 'Pending Barangay LISO Classification') === 0;

$scrNarrative = trim((string) ($record['narrative'] ?? ''));
$scrRelief = trim((string) ($record['requested_resolution'] ?? ''));
$scrBpsoNotes = trim((string) ($record['bpso_private_notes'] ?? ''));
$scrChannel = trim((string) ($record['intake_source'] ?? 'Online')) ?: 'Online';
$scrInitialNotes = trim((string) ($record['review_notes'] ?? ''));

$sysSuggestion = ComplaintClassificationService::suggestFromNarrative($db, $scrNarrative, $scrRelief);
$sysSugPrimary = $sysSuggestion['primary'] ?? null;
$proposedCatId = (int) ($record['proposed_category_id'] ?? 0);
if ($proposedCatId > 0 && (!empty($sysSugPrimary['confidence']) && $sysSugPrimary['confidence'] === 'Low')) {
    foreach ($screeningCategories as $sc) {
        if ((int) $sc['category_id'] === $proposedCatId) {
            $sysSugPrimary = [
                'category_id' => $proposedCatId,
                'category_name' => (string) $sc['category_name'],
                'case_type' => (string) ($sc['default_case_type'] ?? 'Civil'),
                'confidence' => 'Medium',
            ];
            break;
        }
    }
}
$sysSugConfidence = (string) ($sysSugPrimary['confidence'] ?? 'Low');
$sysSugCatId = (int) ($sysSugPrimary['category_id'] ?? 0);
$sysSugCatName = (string) ($sysSugPrimary['category_name'] ?? 'Others (Please Specify)');
$sysSugCaseType = (string) ($sysSuggestion['case_type'] ?? ($sysSugPrimary['case_type'] ?? 'Civil'));
$sysSugReason = trim((string) ($sysSugPrimary['reason'] ?? ''));
$sysSugTitle = (string) ($sysSuggestion['suggested_title'] ?? '');
$storedRoutingRoute = strtoupper(trim((string) ($record['routing_route'] ?? '')));
$routeToAgencyMap = [
    'PNP' => 'PNP',
    'PROSECUTOR' => 'MTC / Prosecutor',
    'MARIKINA_SETTLEMENT' => 'Marikina Settlement Office',
    'CENO' => 'CENO',
    'TMO' => 'TMO',
    'VAWC' => 'VAWC',
    'BCPC' => 'BCPC',
];
$initialEndorseAgency = $routeToAgencyMap[$storedRoutingRoute] ?? '';
$fineMaxVal = (float) ($record['offense_fine_max'] ?? 0);
$isAiOutsideSuggested = $initialEndorseAgency !== '' || $fineMaxVal > 5000.0;
$aiJurisdictionHeadline = $isAiOutsideSuggested
    ? ('Outside KP Jurisdiction' . ($initialEndorseAgency !== '' ? (' - Endorse to ' . $initialEndorseAgency) : ''))
    : ('Within KP Jurisdiction - ' . $sysSugCaseType);
if ($sysSugReason === '' || $sysSugConfidence === 'Low') {
    $sysSugAdvisoryText = $isAiOutsideSuggested
        ? 'Intake flags indicate potential external agency jurisdiction or statutory threshold exceeded under R.A. 7160 §408.'
        : 'Dispute characteristics align with Barangay Lupon conciliation guidelines under R.A. 7160 §408.';
} else {
    $sysSugAdvisoryText = $sysSugCatName . ' — ' . $sysSugReason;
}

$initialSelectedCatId = (!$needsLisoClassification && $currentCatId > 0)
    ? $currentCatId
    : ($sysSugConfidence !== 'Low' ? $sysSugCatId : 0);
$initialCaseType = $currentCaseType;
if ($needsLisoClassification && in_array($sysSugCaseType, ['Civil', 'Criminal'], true)) {
    $initialCaseType = $sysSugCaseType;
}
$gateThresholdInitial = $fineMaxVal <= 5000.0 && !in_array($storedRoutingRoute, ['PNP', 'PROSECUTOR'], true);
$gateTerritorialInitial = $storedRoutingRoute !== 'MARIKINA_SETTLEMENT';
$gatePersonalityInitial = true;
$initialGateWithin = $gateThresholdInitial && $gateTerritorialInitial && $gatePersonalityInitial && !$isAiOutsideSuggested;

$pageTitle = 'LISO Jurisdiction Screening | ' . $record['ref_display'];
include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/complaints.css'); ?>">
<link rel="stylesheet" href="../../assets/css/case-details-modern.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/case-details-modern.css'); ?>">
<style>
    .liso-screen-shell { width: 100%; max-width: 1220px; margin: 0 auto; padding: 18px 20px 36px; display: grid; gap: 16px; }
    .liso-screen-topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .liso-back-link { display: inline-flex; align-items: center; gap: 7px; padding: 8px 14px; border-radius: 9px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: 0.84rem; font-weight: 700; text-decoration: none; }
    .liso-back-link:hover { background: #f8fafc; }
    .liso-screen-subnav { display: flex; gap: 8px; flex-wrap: wrap; }
    .liso-banner-warn { padding: 16px 18px; border-radius: 12px; border: 1px solid #fde68a; background: #fffbeb; color: #92400e; display: grid; gap: 6px; }

    /* Top Header & Summary Stack (Light Theme) */
    .liso-case-card { background: #ffffff; border: 1px solid #dbe3ef; border-radius: 14px; padding: 20px 22px; box-shadow: 0 4px 16px rgba(15, 23, 42, 0.04); display: grid; gap: 14px; }
    .liso-case-header { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; padding-bottom: 12px; border-bottom: 1px solid #e2e8f0; }
    .liso-case-header > div { flex: 1 1 320px; min-width: 0; }
    .liso-case-ref { font-size: 0.78rem; font-weight: 800; color: #1d4ed8; letter-spacing: 0.02em; display: inline-flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .liso-case-title { margin: 4px 0 3px; font-size: 1.24rem; font-weight: 800; color: #0f172a; line-height: 1.3; }
    .liso-case-subline { margin: 0; font-size: 0.82rem; color: #64748b; }
    .liso-status-pill { display: inline-flex; align-items: center; padding: 6px 12px; border-radius: 999px; border: 1px solid #cbd5e1; background: #f8fafc; color: #1e293b; font-size: 0.76rem; font-weight: 700; white-space: nowrap; }
    .liso-summary-meta-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
    .liso-summary-box { padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 10px; background: #f8fafc; }
    .liso-summary-label { display: block; font-size: 0.72rem; font-weight: 600; color: #64748b; margin-bottom: 4px; }
    .liso-summary-val { display: block; font-size: 0.88rem; font-weight: 700; color: #0f172a; line-height: 1.38; }
    .liso-summary-sub { display: block; margin-top: 3px; font-size: 0.78rem; color: #475569; line-height: 1.35; }
    .liso-full-box { padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 10px; background: #f8fafc; }
    .liso-full-box p { margin: 0; font-size: 0.88rem; color: #0f172a; line-height: 1.5; }

    /* Lower 2-Column Screening Workspace */
    .liso-workspace-grid { display: grid; grid-template-columns: minmax(0, 1.38fr) minmax(260px, 0.92fr); gap: 16px; align-items: start; }
    .liso-left-col { display: grid; gap: 16px; }
    .liso-right-col { display: grid; gap: 16px; }
    .liso-panel-card { background: #ffffff; border: 1px solid #dbe3ef; border-radius: 14px; padding: 18px 20px; box-shadow: 0 4px 16px rgba(15, 23, 42, 0.04); display: grid; gap: 12px; }

    /* 3-Point Statutory Gate */
    .liso-gate-header { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .liso-gate-title { margin: 0; font-size: 0.82rem; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; color: #0f172a; display: inline-flex; align-items: center; gap: 7px; }
    .liso-gate-statute { font-size: 0.75rem; font-weight: 700; color: #1d4ed8; background: #eff6ff; border: 1px solid #bfdbfe; padding: 2px 9px; border-radius: 999px; }
    .liso-gate-list { display: grid; gap: 10px; }
    .liso-gate-item { display: flex; align-items: flex-start; gap: 12px; padding: 12px 14px; border-radius: 10px; border: 1.5px solid #e2e8f0; background: #f8fafc; cursor: pointer; transition: border-color .15s ease, background .15s ease; }
    .liso-gate-item:hover { border-color: #cbd5e1; background: #f1f5f9; }
    .liso-gate-item.is-checked { border-color: #a7f3d0; background: #f0fdf4; }
    .liso-gate-item input[type="checkbox"] { margin-top: 2px; width: 17px; height: 17px; accent-color: #059669; cursor: pointer; flex-shrink: 0; }
    .liso-gate-item strong { display: block; font-size: 0.88rem; color: #0f172a; }
    .liso-gate-item small { display: block; font-size: 0.78rem; color: #475569; margin-top: 2px; line-height: 1.38; }

    /* Dynamic Assessment Banner */
    .liso-gate-assessment { padding: 12px 14px; border-radius: 10px; border: 1.5px solid #86efac; background: #f0fdf4; display: grid; gap: 4px; font-size: 0.84rem; color: #0f172a; }
    .liso-gate-assessment.is-outside { border-color: #fca5a5; background: #fef2f2; }
    .liso-gate-badge { font-weight: 800; letter-spacing: 0.02em; }
    .liso-gate-badge.is-eligible { color: #047857; }
    .liso-gate-badge.is-outside { color: #b91c1c; }

    /* AI Suggestion & KP Jurisdiction Reference */
    .liso-ai-card { background: #f0fdf4; border: 1.5px solid #10b981; border-radius: 14px; padding: 16px 18px; display: grid; gap: 8px; box-shadow: 0 4px 12px rgba(16, 185, 129, 0.08); }
    .liso-ai-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
    .liso-ai-label { font-size: 0.84rem; font-weight: 800; color: #047857; display: inline-flex; align-items: center; gap: 6px; }
    .liso-ai-actions { display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .liso-btn-apply-ai { border: 1px solid #cbd5e1; background: #ffffff; color: #0f172a; border-radius: 8px; padding: 6px 12px; font: inherit; font-size: 0.78rem; font-weight: 700; cursor: pointer; }
    .liso-btn-apply-ai:hover { background: #f8fafc; border-color: #94a3b8; }
    .liso-btn-ai { border: 1px solid #10b981; background: #ecfdf5; color: #065f46; border-radius: 8px; padding: 6px 10px; font: inherit; font-size: 0.74rem; font-weight: 700; cursor: pointer; }
    .liso-btn-ai:hover:not(:disabled) { background: #d1fae5; }
    .liso-btn-ai:disabled { opacity: 0.6; cursor: not-allowed; }
    .liso-ref-card { background: #ffffff; border: 1px solid #dbe3ef; border-radius: 14px; padding: 16px 18px; display: grid; gap: 10px; box-shadow: 0 4px 16px rgba(15, 23, 42, 0.04); }
    .liso-ref-card h3 { margin: 0; font-size: 0.9rem; font-weight: 800; color: #0f172a; }
    .liso-ref-item { font-size: 0.8rem; color: #475569; line-height: 1.5; border-top: 1px solid #f1f5f9; padding-top: 8px; }
    .liso-ref-item strong { color: #0f172a; }

    /* Decision Form */
    .liso-form-grid-2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .liso-field-group { display: grid; gap: 5px; }
    .liso-outside-endorse-box { padding: 12px 14px; border-radius: 10px; border: 1px solid #fecaca; background: #fff5f5; display: grid; gap: 8px; }
    .liso-action-row { display: flex; align-items: center; justify-content: flex-end; gap: 10px; flex-wrap: wrap; margin-top: 4px; }
    .liso-btn-refer { border: 1.5px solid #dc2626; background: #ffffff; color: #b91c1c; border-radius: 9px; padding: 10px 18px; font: inherit; font-size: 0.86rem; font-weight: 700; cursor: pointer; transition: all .15s ease; }
    .liso-btn-refer:hover:not(:disabled) { background: #fef2f2; }
    .liso-btn-refer:disabled { opacity: 0.6; cursor: not-allowed; }

    @media (max-width: 760px) {
        .liso-workspace-grid { grid-template-columns: 1fr; }
    }
    @media (max-width: 680px) {
        .liso-summary-meta-grid, .liso-form-grid-2 { grid-template-columns: 1fr; }
    }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content case-details-main">
        <?php include '../../layouts/navbar.php'; ?>

        <main class="liso-screen-shell">
            <div class="liso-screen-topbar">
                <a href="../dashboard/lupon-dashboard.php#jurisdictionQueue" class="liso-back-link">
                    <span aria-hidden="true">&larr;</span>
                    <span>Back to Pending Screenings</span>
                </a>
                <div class="liso-screen-subnav">
                    <a href="liso-completed-screenings.php" class="liso-back-link">Completed Screenings</a>
                </div>
            </div>

            <?php if (!$isBpsoEndorsed): ?>
                <section class="liso-banner-warn" aria-live="polite">
                    <strong>Pending BPSO Validation</strong>
                    <span>This complaint is still in Step 1 (BPSO desk &amp; Tumana residency validation). LISO screening unlocks once BPSO endorses it.</span>
                </section>
            <?php elseif ($awaitingResidentReply): ?>
                <section class="liso-banner-warn" id="intake-request-history" aria-live="polite">
                    <strong>Awaiting Complainant Reply</strong>
                    <span>LISO requested additional details from the complainant. Screening controls unlock as soon as the complainant submits their response.</span>
                </section>
            <?php else: ?>
                <div id="intake-screening" aria-labelledby="intake-screening-title" style="display:grid; gap:16px;">
                    <!-- 1. TOP CASE HEADER & STRUCTURED SUMMARY CARDS -->
                    <section class="liso-case-card">
                        <header class="liso-case-header">
                            <div>
                                <div class="liso-case-ref">
                                    <span><?= htmlspecialchars($record['ref_display'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php if (!empty($record['bpso_blotter_no'])): ?>
                                        <span class="liso-compact-ref-pill" style="background:#f0fdfa;border-color:#99f6e4;color:#115e59;">Blotter <?= htmlspecialchars((string) $record['bpso_blotter_no'], ENT_QUOTES, 'UTF-8') ?></span>
                                    <?php endif; ?>
                                </div>
                                <h1 id="intake-screening-title"
                                    class="liso-case-title"
                                    data-party-pair="<?= htmlspecialchars($record['complainant_display'] . ' vs. ' . $record['respondent_display'], ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($record['complainant_header_display'] . ' vs. ' . $record['respondent_display'], ENT_QUOTES, 'UTF-8') ?>
                                </h1>
                                <p class="liso-case-subline">
                                    <?php
                                        $subParts = array_filter([
                                            $record['complainant_contacts'] !== '' ? $record['complainant_contacts'] : null,
                                            $record['complainant_address'] !== '' ? $record['complainant_address'] : null,
                                            $scrChannel . ' intake',
                                            !empty($record['encoded_by_name']) ? 'Encoded by ' . agapLisoFormatStaffName((string) $record['encoded_by_name']) : null,
                                        ]);
                                        echo htmlspecialchars(implode(' · ', $subParts), ENT_QUOTES, 'UTF-8');
                                    ?>
                                </p>
                            </div>
                            <span class="liso-status-pill">
                                <?= $decision === 'Needs Information' ? 'Re-screening · Resident Replied' : 'Pending LISO Screening' ?>
                            </span>
                        </header>

                        <!-- 3-Column Metadata Row -->
                        <div class="liso-summary-meta-grid">
                            <div class="liso-summary-box">
                                <span class="liso-summary-label">Respondent</span>
                                <strong class="liso-summary-val"><?= htmlspecialchars($record['respondent_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <small class="liso-summary-sub"><?= htmlspecialchars($record['respondent_address'], ENT_QUOTES, 'UTF-8') ?></small>
                            </div>
                            <div class="liso-summary-box">
                                <span class="liso-summary-label">Place of Incident</span>
                                <strong class="liso-summary-val"><?= htmlspecialchars($record['incident_place_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                            </div>
                            <div class="liso-summary-box">
                                <span class="liso-summary-label">Date/Time</span>
                                <strong class="liso-summary-val"><?= htmlspecialchars($record['incident_datetime_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                            </div>
                        </div>

                        <!-- Full-width Narrative (Salaysay) -->
                        <div class="liso-full-box">
                            <span class="liso-summary-label">Narrative (Salaysay)</span>
                            <p id="complaintNarrative"><?= nl2br(htmlspecialchars($scrNarrative !== '' ? $scrNarrative : 'Walang nakasaad na salaysay.', ENT_QUOTES, 'UTF-8')) ?></p>
                        </div>

                        <!-- Full-width BPSO Notes -->
                        <div class="liso-full-box">
                            <span class="liso-summary-label">BPSO Notes</span>
                            <p><?= $scrBpsoNotes !== '' ? nl2br(htmlspecialchars($scrBpsoNotes, ENT_QUOTES, 'UTF-8')) : 'No additional BPSO screening notes were recorded.' ?></p>
                            <?php if (!empty($record['bpso_reviewed_at']) || !empty($record['bpso_reviewer_name'])): ?>
                                <small style="display:block;margin-top:6px;color:#0f766e;font-weight:600;">
                                    Endorsed by <?= htmlspecialchars(agapLisoFormatStaffName((string) ($record['bpso_reviewer_name'] ?? 'BPSO')), ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (!empty($record['bpso_reviewed_at'])): ?>
                                        on <?= htmlspecialchars(date('M j, Y g:i A', strtotime((string) $record['bpso_reviewed_at'])), ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>
                                </small>
                            <?php endif; ?>
                        </div>

                        <?php if ($informationRequests): ?>
                            <details id="intake-request-history" style="padding:10px 12px;border:1px solid #cbd5e1;border-radius:9px;background:#f8fafc;">
                                <summary style="font-size:0.8rem;font-weight:700;color:#334155;cursor:pointer;">Clarification &amp; Information Request History (<?= count($informationRequests) ?>)</summary>
                                <div style="display:grid;gap:8px;margin-top:8px;">
                                    <?php foreach ($informationRequests as $req): ?>
                                        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:6px;padding:8px 10px;font-size:0.8rem;">
                                            <div style="color:#64748b;font-size:0.72rem;">Requested · <?= htmlspecialchars((string) ($req['requested_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                            <div><?= nl2br(htmlspecialchars((string) ($req['request_message'] ?? ''), ENT_QUOTES, 'UTF-8')) ?></div>
                                            <?php if (!empty($req['responded_at'])): ?>
                                                <div style="margin-top:6px;padding-top:6px;border-top:1px dashed #e2e8f0;color:#065f46;">
                                                    <strong>Complainant Replied · <?= htmlspecialchars((string) $req['responded_at'], ENT_QUOTES, 'UTF-8') ?></strong>
                                                    <div><?= nl2br(htmlspecialchars((string) ($req['response_message'] ?? ''), ENT_QUOTES, 'UTF-8')) ?></div>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                        <?php endif; ?>
                    </section>

                    <!-- 2. TWO-COLUMN STATUTORY GATE + AI & REFERENCE GRID -->
                    <div class="liso-workspace-grid">
                        <!-- LEFT COLUMN: 3-POINT STATUTORY GATE + DECISION FORM -->
                        <div class="liso-left-col">
                            <!-- 3-Point Legal Screening Gate -->
                            <section class="liso-panel-card" aria-label="LISO Statutory 3-Point Legal Screening Gate">
                                <div class="liso-gate-header">
                                    <h2 class="liso-gate-title">
                                        <span aria-hidden="true">&#9878;</span>
                                        <span>LISO STATUTORY 3-POINT LEGAL SCREENING GATE (RA 7160)</span>
                                    </h2>
                                    <span class="liso-gate-statute">RA 7160 Sec. 408</span>
                                </div>

                                <div class="liso-gate-list">
                                    <label class="liso-gate-item <?= $gateThresholdInitial ? 'is-checked' : '' ?>" for="gateThresholdCheck">
                                        <input type="checkbox" id="gateThresholdCheck" class="liso-gate-checkbox" <?= $gateThresholdInitial ? 'checked' : '' ?> onchange="syncLisoGateAssessment('checkbox')">
                                        <div>
                                            <strong>1. Penalty / Claim Threshold</strong>
                                            <small>Imprisonment &le; 1 yr / Fine / Claim &le; &#8369;5,000.00 (within KP limits)</small>
                                        </div>
                                    </label>

                                    <label class="liso-gate-item <?= $gateTerritorialInitial ? 'is-checked' : '' ?>" for="gateTerritorialCheck">
                                        <input type="checkbox" id="gateTerritorialCheck" class="liso-gate-checkbox" <?= $gateTerritorialInitial ? 'checked' : '' ?> onchange="syncLisoGateAssessment('checkbox')">
                                        <div>
                                            <strong>2. Territorial Jurisdiction</strong>
                                            <small>Both Parties Reside in Barangay Tumana / Adjoining Area</small>
                                        </div>
                                    </label>

                                    <label class="liso-gate-item <?= $gatePersonalityInitial ? 'is-checked' : '' ?>" for="gatePersonalityCheck">
                                        <input type="checkbox" id="gatePersonalityCheck" class="liso-gate-checkbox" <?= $gatePersonalityInitial ? 'checked' : '' ?> onchange="syncLisoGateAssessment('checkbox')">
                                        <div>
                                            <strong>3. Legal Personality Gate</strong>
                                            <small>Natural Living Persons Only (No Corporations / Juridical Entities)</small>
                                        </div>
                                    </label>
                                </div>

                                <div id="lisoGateAssessmentBox" class="liso-gate-assessment <?= $initialGateWithin ? '' : 'is-outside' ?>">
                                    <div>
                                        Screening Assessment:
                                        <span id="lisoGateStatusText" class="liso-gate-badge <?= $initialGateWithin ? 'is-eligible' : 'is-outside' ?>">
                                            <?= $initialGateWithin ? '[ ELIGIBLE FOR LUPON CONCILIATION ]' : '[ OUTSIDE KP JURISDICTION ]' ?>
                                        </span>
                                    </div>
                                    <div>
                                        Action:
                                        <strong id="lisoGateActionText">
                                            <?= $initialGateWithin ? '[ Proceed to Paanyaya Pre-Docket Preparation ]' : '[ Endorse / Refer to Proper External Authority ]' ?>
                                        </strong>
                                    </div>
                                </div>
                            </section>

                            <!-- 3. CONDITIONAL DECISION FORM -->
                            <section class="liso-panel-card" aria-label="LISO Jurisdiction Decision Form">
                                <div class="liso-field-group">
                                    <label for="lisoScreenJurisdiction" class="liso-compact-field-label">Within Barangay / KP Jurisdiction? <span style="color:#dc2626;">*</span></label>
                                    <select id="lisoScreenJurisdiction" class="liso-compact-select" onchange="onLisoJurisdictionDropdownChange()">
                                        <option value="within" <?= $initialGateWithin ? 'selected' : '' ?>>Yes — Within Jurisdiction (Eligible for Paanyaya)</option>
                                        <option value="outside" <?= !$initialGateWithin ? 'selected' : '' ?>>No — Outside Jurisdiction (Refer / Dismiss)</option>
                                    </select>
                                </div>

                                <div id="lisoWithinFieldsWrap" style="display: <?= $initialGateWithin ? 'grid' : 'none' ?>; gap: 12px;">
                                    <div class="liso-form-grid-2">
                                        <div class="liso-field-group">
                                            <label for="lisoScreenCaseType" class="liso-compact-field-label">Case Type <span style="font-weight:500;color:#64748b;">(Auto-detected, editable)</span></label>
                                            <select id="lisoScreenCaseType" class="liso-compact-select" onchange="const h = document.getElementById('lisoScreenCaseTypeHint'); if (h) h.textContent = '';">
                                                <option value="Civil" <?= $initialCaseType === 'Civil' ? 'selected' : '' ?>>Mga Kasong Sibil (Civil)</option>
                                                <option value="Criminal" <?= $initialCaseType === 'Criminal' ? 'selected' : '' ?>>Mga Kasong Kriminal (Criminal)</option>
                                                <option value="Misc">Samu't-saring Kaso</option>
                                            </select>
                                            <small id="lisoScreenCaseTypeHint" style="display:block;color:#64748b;font-size:0.72rem;"></small>
                                        </div>

                                        <div class="liso-field-group">
                                            <div class="liso-compact-field-label-row" style="margin-bottom:0;">
                                                <label for="lisoScreenCategoryId" class="liso-compact-field-label">Official KP Category <span style="color:#dc2626;">*</span></label>
                                                <button type="button" id="btnToggleLisoSecondaryCat" class="liso-compact-add-sec-btn" aria-expanded="false" aria-controls="lisoSecondaryCatRow" onclick="toggleLisoSecondaryCategory()">
                                                    + Add 2nd Category
                                                </button>
                                            </div>
                                            <select id="lisoScreenCategoryId" class="liso-compact-select" onchange="syncLisoScreenOtherInputs()">
                                                <option value="">Select official KP category...</option>
                                                <?php foreach ($screeningCategories as $sc): ?>
                                                    <option value="<?= (int) $sc['category_id'] ?>"
                                                            data-case-type="<?= htmlspecialchars((string) ($sc['default_case_type'] ?? 'Civil'), ENT_QUOTES, 'UTF-8') ?>"
                                                            data-is-other="<?= !empty($sc['is_other']) ? '1' : '0' ?>"
                                                            <?= ((int) $sc['category_id'] === $initialSelectedCatId) ? 'selected' : '' ?>>
                                                        <?= htmlspecialchars((string) $sc['category_name'], ENT_QUOTES, 'UTF-8') ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                    </div>

                                    <div id="lisoScreenOtherWrap" style="display: none;">
                                        <label for="lisoScreenOtherSpec" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Specify Category (Others) <span style="color:#dc2626;">*</span></label>
                                        <input type="text"
                                               id="lisoScreenOtherSpec"
                                               class="liso-compact-input"
                                               maxlength="255"
                                               value="<?= htmlspecialchars($needsLisoClassification ? '' : $currentOtherSpec, ENT_QUOTES, 'UTF-8') ?>"
                                               placeholder="Specify the dispute category...">
                                    </div>

                                    <div id="lisoSecondaryCatRow" style="display: none;">
                                        <label for="lisoScreenSecondaryCategoryId" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Secondary KP Category <span style="font-weight:500; color:#64748b;">(Optional)</span></label>
                                        <select id="lisoScreenSecondaryCategoryId" class="liso-compact-select" onchange="syncLisoScreenOtherInputs()">
                                            <option value="">None</option>
                                            <?php foreach ($screeningCategories as $sc): ?>
                                                <option value="<?= (int) $sc['category_id'] ?>"
                                                        data-case-type="<?= htmlspecialchars((string) ($sc['default_case_type'] ?? 'Civil'), ENT_QUOTES, 'UTF-8') ?>"
                                                        data-is-other="<?= !empty($sc['is_other']) ? '1' : '0' ?>">
                                                    <?= htmlspecialchars((string) $sc['category_name'], ENT_QUOTES, 'UTF-8') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div id="lisoScreenSecondaryOtherWrap" style="margin-top:8px; display: none;">
                                            <input type="text"
                                                   id="lisoScreenSecondaryOtherSpec"
                                                   class="liso-compact-input"
                                                   maxlength="255"
                                                   value=""
                                                   placeholder="Specify the 2nd dispute category...">
                                        </div>
                                    </div>
                                </div>

                                <div id="lisoOutsideFieldsWrap" class="liso-outside-endorse-box" style="display: <?= !$initialGateWithin ? 'grid' : 'none' ?>;">
                                    <label for="lisoEndorsementAgency" class="liso-compact-field-label">External Referral / Endorsement Destination <span style="font-weight:500; color:#64748b;">(Select agency to refer, or dismiss without agency)</span></label>
                                    <select id="lisoEndorsementAgency" class="liso-compact-select">
                                        <option value="">Dismiss / Reject Outside KP Jurisdiction (No Agency Endorsement)</option>
                                        <?php foreach (ComplaintRoutingService::EXTERNAL_AGENCIES as $agKey => $agMeta): ?>
                                            <option value="<?= htmlspecialchars($agKey, ENT_QUOTES, 'UTF-8') ?>" <?= $initialEndorseAgency === $agKey ? 'selected' : '' ?>>
                                                <?= htmlspecialchars($agMeta['label'] . ' — ' . $agMeta['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="liso-field-group">
                                    <label for="lisoScreeningDecisionNotes" class="liso-compact-field-label">LISO Screening Notes</label>
                                    <textarea id="lisoScreeningDecisionNotes"
                                              class="liso-compact-textarea"
                                              rows="3"
                                              maxlength="2000"
                                              placeholder="Remarks from in-person screening..."><?= htmlspecialchars($scrInitialNotes, ENT_QUOTES, 'UTF-8') ?></textarea>
                                </div>

                                <div class="liso-action-row">
                                    <button type="button"
                                            id="btnMarkIntakeEligible"
                                            class="liso-compact-submit-btn"
                                            style="display: <?= $initialGateWithin ? 'inline-flex' : 'none' ?>; width: auto; min-width: 240px; justify-content: center;"
                                            onclick="reviewIntake(<?= (int) $complaintId ?>, 'Accepted')">
                                        <span>Approve &amp; Send to Paanyaya Queue &rarr;</span>
                                    </button>
                                    <button type="button"
                                            id="btnLisoReferAgency"
                                            class="liso-btn-refer"
                                            style="display: <?= !$initialGateWithin ? 'inline-flex' : 'none' ?>;"
                                            onclick="submitOutsideJurisdiction(<?= (int) $complaintId ?>)">
                                        Mark Outside Jurisdiction / Refer
                                    </button>
                                </div>

                                <?php if ($hasResidentAccount): ?>
                                    <details style="margin-top:4px;">
                                        <summary style="font-size:0.78rem; color:#64748b; font-weight:700; cursor:pointer;">Other Screening Actions (Request Resident Information)</summary>
                                        <div style="margin-top:10px; padding:12px; border-radius:8px; background:#f8fafc; border:1px solid #e2e8f0; display:grid; gap:10px;">
                                            <div>
                                                <label for="lisoResidentRequest" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Clarification Message to Complainant (Required for Needs Information)</label>
                                                <textarea id="lisoResidentRequest" class="liso-compact-textarea" rows="2" data-initial-value="" maxlength="<?= ComplaintInformationService::REQUEST_LIMIT ?>"></textarea>
                                            </div>
                                            <div style="display:flex; justify-content:flex-end;">
                                                <button type="button" id="btnIntakeNeedsInfo" class="cd-btn-soft" onclick="reviewIntake(<?= (int) $complaintId ?>, 'Needs Information')">Request Information</button>
                                            </div>
                                        </div>
                                    </details>
                                <?php endif; ?>
                            </section>
                        </div>

                        <!-- RIGHT COLUMN: AI SUGGESTION + KP JURISDICTION REFERENCE -->
                        <div class="liso-right-col">
                            <div id="lisoSystemSuggestionCard" class="liso-ai-card">
                                <div class="liso-ai-head">
                                    <span class="liso-ai-label">
                                        <span aria-hidden="true">&#10022;</span>
                                        <span>AI Suggestion (Advisory Only)</span>
                                    </span>
                                    <div class="liso-ai-actions">
                                        <button type="button" id="btnLisoAutoClassify" class="liso-btn-ai" onclick="runLisoAutoClassify(<?= (int) $complaintId ?>)" title="Re-analyze narrative">Analyze</button>
                                        <button type="button"
                                                id="btnApplyLisoSystemSuggestion"
                                                class="liso-btn-apply-ai"
                                                data-cat-id="<?= (int) $sysSugCatId ?>"
                                                data-case-type="<?= htmlspecialchars($sysSugCaseType, ENT_QUOTES, 'UTF-8') ?>"
                                                data-outside="<?= $isAiOutsideSuggested ? '1' : '0' ?>"
                                                data-agency="<?= htmlspecialchars($initialEndorseAgency, ENT_QUOTES, 'UTF-8') ?>"
                                                onclick="applyLisoSystemSuggestion()">
                                            Apply AI Suggestion
                                        </button>
                                    </div>
                                </div>
                                <strong id="lisoSuggestionName" style="font-size:0.9rem;color:#0f172a;">
                                    <?= htmlspecialchars($aiJurisdictionHeadline, ENT_QUOTES, 'UTF-8') ?>
                                </strong>
                                <small id="lisoSuggestionMeta" style="color:#334155;font-size:0.8rem;line-height:1.45;">
                                    <?= htmlspecialchars($sysSugAdvisoryText, ENT_QUOTES, 'UTF-8') ?>
                                </small>
                            </div>

                            <aside class="liso-ref-card" aria-label="KP Jurisdiction Reference">
                                <h3>KP Jurisdiction Reference</h3>
                                <div class="liso-ref-item"><strong>1. Kasong Kriminal:</strong> Slight/Less Serious Physical Injuries, Threats, Coercion, Trespass, Slander, Alarms &amp; Scandals, Small Theft/Estafa, BP 22, Altering Boundaries.</div>
                                <div class="liso-ref-item"><strong>2. Kasong Sibil:</strong> Paglikom ng Utang/Upa, Pagpapaalis/Hangganan, Kontrata, Bayad-Pinsala, Relasyong Pampamilya.</div>
                                <div class="liso-ref-item"><strong>3. Samu't-saring Kaso:</strong> Lokal na Ordinansa, Price Control, Agraryo, Manggagawa.</div>
                            </aside>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<script src="../../assets/js/category-picker.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/category-picker.js'); ?>"></script>
<script>
    window.__agapReviewIntakeSubmitting = false;

    function getGateStates() {
        const threshold = document.getElementById('gateThresholdCheck');
        const territorial = document.getElementById('gateTerritorialCheck');
        const personality = document.getElementById('gatePersonalityCheck');
        return {
            threshold,
            territorial,
            personality,
            allChecked: Boolean(threshold?.checked && territorial?.checked && personality?.checked),
        };
    }

    function syncLisoGateCardsVisual() {
        document.querySelectorAll('.liso-gate-item').forEach((card) => {
            const cb = card.querySelector('input[type="checkbox"]');
            card.classList.toggle('is-checked', Boolean(cb?.checked));
        });
    }

    function syncLisoGateAssessment(source = 'checkbox') {
        const { allChecked } = getGateStates();
        const jurisdictionEl = document.getElementById('lisoScreenJurisdiction');
        syncLisoGateCardsVisual();

        if (source === 'checkbox' && jurisdictionEl) {
            jurisdictionEl.value = allChecked ? 'within' : 'outside';
        }

        const isWithin = jurisdictionEl ? (jurisdictionEl.value === 'within' && (source !== 'checkbox' ? true : allChecked)) : allChecked;
        const box = document.getElementById('lisoGateAssessmentBox');
        const statusEl = document.getElementById('lisoGateStatusText');
        const actionEl = document.getElementById('lisoGateActionText');
        const withinWrap = document.getElementById('lisoWithinFieldsWrap');
        const outsideWrap = document.getElementById('lisoOutsideFieldsWrap');
        const approveBtn = document.getElementById('btnMarkIntakeEligible');
        const referBtn = document.getElementById('btnLisoReferAgency');

        if (box) box.classList.toggle('is-outside', !isWithin);
        if (statusEl) {
            statusEl.textContent = isWithin ? '[ ELIGIBLE FOR LUPON CONCILIATION ]' : '[ OUTSIDE KP JURISDICTION ]';
            statusEl.className = 'liso-gate-badge ' + (isWithin ? 'is-eligible' : 'is-outside');
        }
        if (actionEl) {
            actionEl.textContent = isWithin
                ? '[ Proceed to Paanyaya Pre-Docket Preparation ]'
                : '[ Endorse / Refer to Proper External Authority ]';
        }
        if (withinWrap) withinWrap.style.display = isWithin ? 'grid' : 'none';
        if (outsideWrap) outsideWrap.style.display = isWithin ? 'none' : 'grid';
        if (approveBtn) {
            approveBtn.style.display = isWithin ? 'inline-flex' : 'none';
            approveBtn.disabled = !isWithin || !allChecked || Boolean(window.__agapReviewIntakeSubmitting);
        }
        if (referBtn) {
            referBtn.style.display = isWithin ? 'none' : 'inline-flex';
            referBtn.disabled = Boolean(window.__agapReviewIntakeSubmitting);
        }
    }

    function onLisoJurisdictionDropdownChange() {
        const jurisdictionEl = document.getElementById('lisoScreenJurisdiction');
        const { threshold, territorial, personality, allChecked } = getGateStates();
        if (jurisdictionEl?.value === 'within' && !allChecked) {
            if (threshold) threshold.checked = true;
            if (territorial) territorial.checked = true;
            if (personality) personality.checked = true;
        }
        syncLisoGateAssessment('dropdown');
    }

    function syncLisoScreenOtherInputs() {
        const catEl = document.getElementById('lisoScreenCategoryId');
        const otherWrap = document.getElementById('lisoScreenOtherWrap');
        const otherInp = document.getElementById('lisoScreenOtherSpec');
        if (catEl && otherWrap) {
            const selectedText = catEl.options[catEl.selectedIndex]?.text || '';
            const isOther = catEl.value !== '' && /others|iba pa/i.test(selectedText);
            otherWrap.style.display = isOther ? 'block' : 'none';
            if (isOther && otherInp && otherInp.value.trim().toLowerCase() === 'pending barangay liso classification') {
                otherInp.value = '';
            }
        }

        const secEl = document.getElementById('lisoScreenSecondaryCategoryId');
        const secWrap = document.getElementById('lisoScreenSecondaryOtherWrap');
        if (secEl && secWrap) {
            const secText = secEl.options[secEl.selectedIndex]?.text || '';
            secWrap.style.display = (secEl.value !== '' && /others|iba pa/i.test(secText)) ? 'block' : 'none';
        }

        autoMapLisoScreenCaseType();
    }

    function autoMapLisoScreenCaseType() {
        const pSel = document.getElementById('lisoScreenCategoryId');
        const sSel = document.getElementById('lisoScreenSecondaryCategoryId');
        const caseTypeEl = document.getElementById('lisoScreenCaseType');
        const hintEl = document.getElementById('lisoScreenCaseTypeHint');
        if (!pSel || !caseTypeEl) return;

        const pOpt = pSel.options[pSel.selectedIndex];
        const sOpt = sSel ? sSel.options[sSel.selectedIndex] : null;
        let resolved = null;
        if (pOpt && pOpt.value && pOpt.dataset.isOther !== '1') {
            resolved = pOpt.dataset.caseType || 'Civil';
        } else if (pOpt && pOpt.value && pOpt.dataset.isOther === '1') {
            const typed = (document.getElementById('lisoScreenOtherSpec')?.value || '').trim();
            if (typed) {
                resolved = window.AgapCategoryClassification?.inferCaseTypeFromCategoryText(typed) || 'Civil';
            }
        }
        if (sOpt && sOpt.value && sOpt.dataset.isOther !== '1' && sOpt.dataset.caseType === 'Criminal') {
            resolved = 'Criminal';
        }
        if (resolved === 'Civil' || resolved === 'Criminal') {
            caseTypeEl.value = resolved;
            if (hintEl) hintEl.textContent = `Auto-mapped to ${resolved} (editable if needed).`;
        } else if (hintEl) {
            hintEl.textContent = '';
        }
    }

    function toggleLisoSecondaryCategory(forceState) {
        const row = document.getElementById('lisoSecondaryCatRow');
        const btn = document.getElementById('btnToggleLisoSecondaryCat');
        const secEl = document.getElementById('lisoScreenSecondaryCategoryId');
        const secOtherEl = document.getElementById('lisoScreenSecondaryOtherSpec');
        if (!row) return;
        const shouldShow = typeof forceState === 'boolean' ? forceState : (row.style.display === 'none');
        row.style.display = shouldShow ? 'block' : 'none';
        if (btn) {
            btn.textContent = shouldShow ? '− Remove 2nd Category' : '+ Add 2nd Category';
            btn.setAttribute('aria-expanded', shouldShow ? 'true' : 'false');
        }
        if (!shouldShow) {
            if (secEl) secEl.value = '';
            if (secOtherEl) secOtherEl.value = '';
            syncLisoScreenOtherInputs();
        }
    }

    function resolveLisoDerivedCaseCaption() {
        const catEl = document.getElementById('lisoScreenCategoryId');
        const otherEl = document.getElementById('lisoScreenOtherSpec');
        if (!catEl || !catEl.value) return '';
        const selectedOpt = catEl.options[catEl.selectedIndex];
        const selectedText = (selectedOpt?.textContent || '').trim();
        const isOther = selectedOpt?.dataset?.isOther === '1' || /others|iba pa/i.test(selectedText);
        if (isOther) {
            return (otherEl?.value || '').trim();
        }
        return selectedText;
    }

    function applyLisoSystemSuggestion() {
        const btn = document.getElementById('btnApplyLisoSystemSuggestion');
        const catEl = document.getElementById('lisoScreenCategoryId');
        const caseTypeEl = document.getElementById('lisoScreenCaseType');
        const agencyEl = document.getElementById('lisoEndorsementAgency');
        if (!btn || !catEl) return;

        const isOutside = btn.dataset.outside === '1';
        const { threshold, territorial, personality } = getGateStates();
        if (isOutside) {
            if (threshold) threshold.checked = false;
            if (agencyEl && btn.dataset.agency) {
                agencyEl.value = btn.dataset.agency;
            }
            syncLisoGateAssessment('checkbox');
            window.agapNotify?.('AI advisory recommendation applied (Outside KP Jurisdiction). Review screening notes before submitting.', 'info', 'AI Suggestion Applied');
            return;
        }

        if (threshold) threshold.checked = true;
        if (territorial) territorial.checked = true;
        if (personality) personality.checked = true;
        syncLisoGateAssessment('checkbox');

        const sugCatId = btn.dataset.catId || '';
        const sugCaseType = btn.dataset.caseType || '';
        if (sugCatId && sugCatId !== '0') {
            catEl.value = sugCatId;
        }
        syncLisoScreenOtherInputs();
        if (caseTypeEl && (sugCaseType === 'Civil' || sugCaseType === 'Criminal')) {
            caseTypeEl.value = sugCaseType;
            const hintEl = document.getElementById('lisoScreenCaseTypeHint');
            if (hintEl) hintEl.textContent = `Auto-mapped to ${sugCaseType} (editable if needed).`;
        }
        window.agapNotify?.('AI suggestion applied to screening gate, case type, and category.', 'success', 'AI Suggestion Applied');
    }

    async function runLisoAutoClassify(complaintId) {
        const btn = document.getElementById('btnLisoAutoClassify');
        const narText = String(document.getElementById('complaintNarrative')?.textContent || '').trim();
        if (narText.length < 10) {
            window.agapNotify?.('Narrative must contain at least 10 characters to auto-classify.', 'warning', 'AI Advisory');
            return;
        }
        const csrfToken = document.querySelector('meta[name="agap-csrf-token"]')?.getAttribute('content') || '';
        const origText = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = 'Analyzing...'; }
        try {
            const res = await fetch('../../../backend/api/ai/classify-complaint.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    ...(csrfToken ? { 'X-CSRF-Token': csrfToken } : {}),
                },
                body: JSON.stringify({
                    complaint_id: complaintId,
                    narrative: narText,
                    requested_resolution: '',
                    processing_mode: 'local_only',
                    csrf_token: csrfToken,
                }),
            });
            const json = await res.json();
            const sug = json?.suggestion?.primary;
            if (res.ok && json.success && sug?.category_id) {
                const applyBtn = document.getElementById('btnApplyLisoSystemSuggestion');
                const sugNameEl = document.getElementById('lisoSuggestionName');
                const sugMetaEl = document.getElementById('lisoSuggestionMeta');
                const caseType = json.suggestion?.case_type || sug.case_type || 'Civil';
                if (sugNameEl) sugNameEl.textContent = `Within KP Jurisdiction - ${caseType}`;
                if (sugMetaEl) sugMetaEl.textContent = `${sug.category_name || 'Suggested Category'}${sug.reason ? ' — ' + sug.reason : ''}`;
                if (applyBtn) {
                    applyBtn.dataset.catId = String(sug.category_id);
                    applyBtn.dataset.caseType = String(caseType);
                    applyBtn.dataset.outside = '0';
                }
                applyLisoSystemSuggestion();
            } else {
                window.agapNotify?.(json?.message || 'Unable to determine a strong category suggestion.', 'warning', 'AI Advisory');
            }
        } catch (_) {
            window.agapNotify?.('Unable to connect to the classification helper.', 'error', 'AI Advisory');
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = origText; }
        }
    }

    function submitOutsideJurisdiction(complaintId) {
        const agencyVal = (document.getElementById('lisoEndorsementAgency')?.value || '').trim();
        reviewIntake(complaintId, agencyVal !== '' ? 'Referred' : 'Rejected');
    }

    async function reviewIntake(complaintId, status) {
        if (window.__agapReviewIntakeSubmitting) return;

        syncLisoScreenOtherInputs();

        const catEl = document.getElementById('lisoScreenCategoryId');
        const otherEl = document.getElementById('lisoScreenOtherSpec');
        const secRowEl = document.getElementById('lisoSecondaryCatRow');
        const secCatEl = document.getElementById('lisoScreenSecondaryCategoryId');
        const secOtherEl = document.getElementById('lisoScreenSecondaryOtherSpec');
        const btnToggleSec = document.getElementById('btnToggleLisoSecondaryCat');
        const caseTypeEl = document.getElementById('lisoScreenCaseType');
        const notesEl = document.getElementById('lisoScreeningDecisionNotes');
        const requestEl = document.getElementById('lisoResidentRequest');
        const jurisdictionEl = document.getElementById('lisoScreenJurisdiction');
        const gateChecks = document.querySelectorAll('.liso-gate-checkbox');
        const btnNeedsInfo = document.getElementById('btnIntakeNeedsInfo');
        const btnEligible = document.getElementById('btnMarkIntakeEligible');
        const btnReferAgency = document.getElementById('btnLisoReferAgency');
        const btnAutoClassify = document.getElementById('btnLisoAutoClassify');
        const btnApplyAi = document.getElementById('btnApplyLisoSystemSuggestion');
        const agencyEl = document.getElementById('lisoEndorsementAgency');

        const { allChecked } = getGateStates();
        const notesVal = (notesEl?.value || '').trim();

        if (status === 'Rejected') {
            if (!notesVal) {
                window.agapNotify?.('Enter the outside-jurisdiction basis or dismissal remarks in LISO Screening Notes.', 'error', 'Screening Notes Required');
                notesEl?.focus();
                return;
            }
        }

        if (status === 'Referred') {
            const agencyVal = (agencyEl?.value || '').trim();
            if (!agencyVal) {
                window.agapNotify?.('Select an external government agency destination or leave blank to dismiss.', 'warning', 'Agency Endorsement');
                agencyEl?.focus();
                return;
            }
            if (!notesVal) {
                window.agapNotify?.('Enter pre-filing counseling notes and jurisdictional basis in LISO Screening Notes.', 'warning', 'Screening Notes Required');
                notesEl?.focus();
                return;
            }
        }

        if (status === 'Needs Information') {
            const reqMsg = (requestEl?.value || '').trim();
            if (!reqMsg) {
                window.agapNotify?.('Enter a clarification message for the complainant before requesting information.', 'warning', 'Needs Information');
                requestEl?.focus();
                return;
            }
        }

        if (status === 'Accepted') {
            if (!allChecked || !jurisdictionEl || jurisdictionEl.value !== 'within') {
                window.agapNotify?.('All 3 statutory screening gate checks must be confirmed ("Yes — Within Jurisdiction") before sending to the Paanyaya Queue.', 'warning', 'Statutory Gate Required');
                jurisdictionEl?.focus();
                return;
            }
            if (!catEl?.value) {
                window.agapNotify?.('Select an Official KP Category before approving to the Paanyaya Queue.', 'error');
                catEl?.focus();
                return;
            }
            const catText = catEl.options[catEl.selectedIndex]?.text || '';
            const isOther = /others|iba pa/i.test(catText);
            const otherVal = (otherEl?.value || '').trim();
            if (isOther && (!otherVal || otherVal.toLowerCase() === 'pending barangay liso classification')) {
                window.agapNotify?.('Specify the exact dispute category under "Others" before approving.', 'error');
                otherEl?.focus();
                return;
            }
        }

        window.__agapReviewIntakeSubmitting = true;
        const activeBtn = status === 'Accepted'
            ? btnEligible
            : ((status === 'Rejected' || status === 'Referred') ? btnReferAgency : btnNeedsInfo);
        const originalHtml = activeBtn ? activeBtn.innerHTML : '';
        const allControls = [
            btnNeedsInfo, btnEligible, btnReferAgency, btnAutoClassify, btnApplyAi, btnToggleSec,
            agencyEl, notesEl, requestEl, catEl, otherEl, secCatEl, secOtherEl,
            caseTypeEl, jurisdictionEl, ...gateChecks
        ];

        allControls.forEach((el) => {
            if (el) {
                el.disabled = true;
                el.style.pointerEvents = 'none';
                el.style.opacity = '0.65';
            }
        });
        if (activeBtn) {
            activeBtn.textContent = 'Saving...';
        }

        let resolvedPostCaseType = caseTypeEl?.value || 'Civil';
        if (resolvedPostCaseType === 'Misc') {
            const catOpt = catEl?.options?.[catEl.selectedIndex];
            resolvedPostCaseType = (catOpt?.dataset?.caseType === 'Criminal') ? 'Criminal' : 'Civil';
        }

        const form = new FormData();
        form.append('complaint_id', String(complaintId));
        form.append('status', status);
        form.append('review_notes', notesVal);
        const includeClassification = status !== 'Rejected' && (status === 'Accepted' || Boolean(catEl?.value));
        if (includeClassification) {
            if (catEl) form.append('category_id', catEl.value);
            if (otherEl) form.append('other_category_specification', otherEl.value.trim());
            const isSecVisible = secRowEl && secRowEl.style.display !== 'none';
            if (secCatEl) form.append('secondary_category_id', isSecVisible ? secCatEl.value : '');
            if (secOtherEl) form.append('secondary_other_category_specification', isSecVisible ? secOtherEl.value.trim() : '');
            form.append('case_type', resolvedPostCaseType);
            const derivedCaption = resolveLisoDerivedCaseCaption();
            if (derivedCaption !== '') {
                form.append('complaint_title', derivedCaption);
            }
        }
        if (status !== 'Rejected') {
            form.append('compact_view', '1');
            form.append('jurisdiction_confirmed', (allChecked && jurisdictionEl?.value === 'within') ? '1' : '0');
        }
        if (status === 'Needs Information' && requestEl) {
            form.append('request_message', requestEl.value.trim());
        }
        if (status === 'Referred') {
            if (agencyEl) form.append('endorsement_agency', agencyEl.value.trim());
            form.append('counseling_notes', notesVal);
        }

        try {
            const response = await fetch('../../../backend/api/complaints/review.php', { method: 'POST', body: form });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.message || 'Unable to save the screening decision.');
            }
            window.agapNotify?.(result.message || 'Screening decision saved.', 'success');
            if (status === 'Needs Information') {
                window.location.href = '../dashboard/lupon-dashboard.php#jurisdictionQueue';
                return;
            }
            window.location.href = `liso-screening-summary.php?id=${encodeURIComponent(complaintId)}`;
        } catch (error) {
            window.__agapReviewIntakeSubmitting = false;
            allControls.forEach((el) => {
                if (el) {
                    el.disabled = false;
                    el.style.pointerEvents = '';
                    el.style.opacity = '';
                }
            });
            if (activeBtn && originalHtml) {
                activeBtn.innerHTML = originalHtml;
            }
            syncLisoGateAssessment('dropdown');
            window.agapNotify?.(error.message || 'Unable to save the screening decision.', 'error');
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        syncLisoScreenOtherInputs();
        syncLisoGateAssessment('checkbox');
    });
</script>

<?php include '../../layouts/footer.php'; ?>
