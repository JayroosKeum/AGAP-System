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
$isNarrativeExcerptTitle = $currentTitle !== '' && $scrNarrative !== '' && (str_starts_with($scrNarrative, rtrim($currentTitle, ".… ")) || mb_strlen($currentTitle) >= 80 && str_contains($scrNarrative, mb_substr($currentTitle, 0, 50)));
$scrDefaultTitle = ($currentTitle === '' || $needsLisoClassification || $isNarrativeExcerptTitle || strcasecmp($currentTitle, 'Pending Barangay LISO Classification') === 0)
    ? ($record['complainant_display'] . ' vs. ' . $record['respondent_display'])
    : $currentTitle;

$scrApprovalNoteTemplate = 'Approved by LISO from ' . strtolower($scrChannel) . ' submission. Within Barangay Tumana KP jurisdiction and qualified for Paanyaya.';
$scrDefaultNotes = trim((string) ($record['review_notes'] ?? ''));
$scrInitialNotes = $scrDefaultNotes !== '' ? $scrDefaultNotes : $scrApprovalNoteTemplate;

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
$sysSugCatName = $sysSugConfidence === 'Low'
    ? 'No strong keyword match'
    : (string) ($sysSugPrimary['category_name'] ?? 'No strong keyword match');
$sysSugCaseType = (string) ($sysSuggestion['case_type'] ?? ($sysSugPrimary['case_type'] ?? 'Civil'));
$sysSugTitle = (string) ($sysSuggestion['suggested_title'] ?? '');

$initialSelectedCatId = (!$needsLisoClassification && $currentCatId > 0)
    ? $currentCatId
    : ($sysSugConfidence !== 'Low' ? $sysSugCatId : 0);
$initialCaseType = $currentCaseType;
if ($needsLisoClassification && in_array($sysSugCaseType, ['Civil', 'Criminal'], true)) {
    $initialCaseType = $sysSugCaseType;
}

$pageTitle = 'LISO Jurisdiction Screening | ' . $record['ref_display'];
include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/complaints.css'); ?>">
<link rel="stylesheet" href="../../assets/css/case-details-modern.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/case-details-modern.css'); ?>">
<style>
    .liso-screen-shell { max-width: 1180px; margin: 0 auto; padding: 18px 20px 36px; display: grid; gap: 16px; }
    .liso-screen-topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .liso-back-link { display: inline-flex; align-items: center; gap: 7px; padding: 8px 14px; border-radius: 9px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: 0.84rem; font-weight: 700; text-decoration: none; }
    .liso-back-link:hover { background: #f8fafc; }
    .liso-screen-subnav { display: flex; gap: 8px; flex-wrap: wrap; }
    .liso-endorse-box { padding: 14px; border-radius: 10px; background: #eff6ff; border: 1.5px solid #bfdbfe; display: grid; gap: 10px; transition: border-color .15s ease, box-shadow .15s ease; }
    .liso-endorse-box.is-highlighted { border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.14); }
    .liso-ai-toolbar { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
    .liso-btn-ai { border: 1px solid #10b981; background: #ecfdf5; color: #065f46; border-radius: 8px; padding: 7px 12px; font: inherit; font-size: 0.78rem; font-weight: 700; cursor: pointer; }
    .liso-btn-ai:hover:not(:disabled) { background: #d1fae5; }
    .liso-btn-ai:disabled { opacity: 0.6; cursor: not-allowed; }
    .liso-action-row { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .liso-banner-warn { padding: 16px 18px; border-radius: 12px; border: 1px solid #fde68a; background: #fffbeb; color: #92400e; display: grid; gap: 6px; }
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
                <section id="intake-screening" class="liso-compact-card" aria-labelledby="intake-screening-title">
                    <header class="liso-compact-header">
                        <div class="liso-compact-title-wrap">
                            <span class="liso-compact-ref-pill"><?= htmlspecialchars($record['ref_display'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php if (!empty($record['bpso_blotter_no'])): ?>
                                <span class="liso-compact-ref-pill" style="background:#f0fdfa;border-color:#99f6e4;color:#115e59;">Blotter <?= htmlspecialchars((string) $record['bpso_blotter_no'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                            <h1 id="intake-screening-title" style="margin:6px 0 0;font-size:1.28rem;color:#0f172a;">
                                <?= htmlspecialchars($record['complainant_display'] . ' vs. ' . $record['respondent_display'], ENT_QUOTES, 'UTF-8') ?>
                            </h1>
                            <p class="liso-reference-party-meta">
                                <?= htmlspecialchars($scrChannel, ENT_QUOTES, 'UTF-8') ?> intake
                                <?php if (!empty($record['encoded_by_name'])): ?>
                                    &middot; Encoded by <?= htmlspecialchars(agapLisoFormatStaffName((string) $record['encoded_by_name']), ENT_QUOTES, 'UTF-8') ?>
                                <?php endif; ?>
                            </p>
                        </div>
                        <span class="liso-reference-status">
                            <?= $decision === 'Needs Information' ? 'Re-screening · Resident Replied' : 'Pending LISO Screening' ?>
                        </span>
                    </header>

                    <div class="liso-compact-body liso-reference-layout">
                        <!-- Party & Incident Summary -->
                        <div class="liso-compact-meta-bar">
                            <div class="liso-reference-summary-cell">
                                <span>May Sumbong (Complainant)</span>
                                <strong><?= htmlspecialchars($record['complainant_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <small><?= htmlspecialchars($record['complainant_address'], ENT_QUOTES, 'UTF-8') ?><?= $record['complainant_contacts'] !== '' ? ' · ' . htmlspecialchars($record['complainant_contacts'], ENT_QUOTES, 'UTF-8') : '' ?></small>
                            </div>
                            <div class="liso-reference-summary-cell">
                                <span>Ipinagsusumbong (Respondent)</span>
                                <strong><?= htmlspecialchars($record['respondent_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <small><?= htmlspecialchars($record['respondent_address'], ENT_QUOTES, 'UTF-8') ?></small>
                            </div>
                            <div class="liso-reference-summary-cell">
                                <span>Incident Date, Time &amp; Place</span>
                                <strong><?= htmlspecialchars($record['incident_datetime_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                                <small><?= htmlspecialchars($record['incident_place_display'], ENT_QUOTES, 'UTF-8') ?></small>
                            </div>
                        </div>

                        <!-- Salaysay Narrative (Task-Focused: no Relief Sought clutter) -->
                        <div class="liso-compact-narrative-box">
                            <div>
                                <span class="liso-compact-block-label">Salaysay ng Pangyayari (Narrative)</span>
                                <p id="complaintNarrative" class="liso-compact-block-text"><?= nl2br(htmlspecialchars($scrNarrative !== '' ? $scrNarrative : 'Walang nakasaad na salaysay.', ENT_QUOTES, 'UTF-8')) ?></p>
                            </div>
                        </div>

                        <!-- Clarification History if present -->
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

                        <!-- BPSO Notes -->
                        <div class="liso-reference-bpso-notes">
                            <span class="liso-compact-block-label">BPSO Validation Notes</span>
                            <p class="liso-compact-block-text"><?= $scrBpsoNotes !== '' ? nl2br(htmlspecialchars($scrBpsoNotes, ENT_QUOTES, 'UTF-8')) : 'No additional BPSO screening notes were recorded.' ?></p>
                            <?php if (!empty($record['bpso_reviewed_at']) || !empty($record['bpso_reviewer_name'])): ?>
                                <small style="display:block;margin-top:6px;color:#0f766e;font-weight:600;">
                                    Endorsed by <?= htmlspecialchars(agapLisoFormatStaffName((string) ($record['bpso_reviewer_name'] ?? 'BPSO')), ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (!empty($record['bpso_reviewed_at'])): ?>
                                        on <?= htmlspecialchars(date('M j, Y g:i A', strtotime((string) $record['bpso_reviewed_at'])), ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>
                                </small>
                            <?php endif; ?>
                        </div>

                        <!-- AI Advisory Helper Card (Right Column) -->
                        <div id="lisoSystemSuggestionCard" class="liso-compact-suggestion-card">
                            <div>
                                <div class="liso-ai-toolbar">
                                    <span class="liso-compact-suggestion-tag">AI Advisory Helper</span>
                                    <button type="button" id="btnLisoAutoClassify" class="liso-btn-ai" onclick="runLisoAutoClassify(<?= (int) $complaintId ?>)">Analyze Narrative</button>
                                </div>
                                <strong id="lisoSuggestionName" class="liso-compact-suggestion-name">
                                    <?= htmlspecialchars($sysSugCatName, ENT_QUOTES, 'UTF-8') ?>
                                </strong>
                                <small id="lisoSuggestionMeta" style="color:#065f46;font-size:0.74rem;">
                                    <?= $sysSugCatId > 0 && $sysSugConfidence !== 'Low' ? ('Suggested Case Type: ' . htmlspecialchars($sysSugCaseType, ENT_QUOTES, 'UTF-8')) : 'Click "Analyze Narrative" or pick an official KP category below.' ?>
                                </small>
                            </div>
                            <button type="button"
                                    id="btnApplyLisoSystemSuggestion"
                                    class="liso-compact-apply-btn"
                                    data-cat-id="<?= (int) $sysSugCatId ?>"
                                    data-case-type="<?= htmlspecialchars($sysSugCaseType, ENT_QUOTES, 'UTF-8') ?>"
                                    data-suggested-title="<?= htmlspecialchars($sysSugTitle, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= ($sysSugCatId > 0 && $sysSugConfidence !== 'Low') ? '' : 'hidden' ?>
                                    onclick="applyLisoSystemSuggestion()">
                                <span>&#10003;</span>
                                <span>Apply AI Suggestion</span>
                            </button>
                        </div>

                        <aside class="liso-reference-guide" aria-label="KP Jurisdiction Reference">
                            <h3>KP Jurisdiction Reference (R.A. 7160)</h3>
                            <div><strong>1. Kasong Kriminal:</strong> Slight/Less Serious Physical Injuries, Threats, Coercion, Trespass, Slander, Alarms &amp; Scandals, Small Theft/Estafa, BP 22, Altering Boundaries.</div>
                            <div><strong>2. Kasong Sibil:</strong> Paglikom ng Utang/Upa, Pagpapaalis/Hangganan, Kontrata, Bayad-Pinsala, Relasyong Pampamilya.</div>
                            <div><strong>3. Outside KP Jurisdiction:</strong> Offenses punishable &gt; 1 year or fine &gt; PHP 5,000, VAWC (R.A. 9262), BCPC/CICL, non-resident respondent (different city/municipality), or urgent court relief.</div>
                        </aside>

                        <!-- Quick Filter Pills -->
                        <div class="liso-compact-quick-row">
                            <span class="liso-compact-quick-label">Quick:</span>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["non-payment of debt","collection of debts"])'>Utang</button>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["slander","defamation"])'>Paninirang-Puri</button>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["boundary","alteration of boundary","easement"])'>Hangganan</button>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["neighborhood nuisance","alarms and scandals"])'>Ingay</button>
                        </div>

                        <!-- Barangay / KP Jurisdiction Determination -->
                        <div class="liso-reference-jurisdiction-field">
                            <label for="lisoScreenJurisdiction" class="liso-compact-field-label">Within Barangay / KP Jurisdiction? <span style="color:#dc2626;">*</span></label>
                            <select id="lisoScreenJurisdiction" class="liso-compact-select" data-initial-value="within" onchange="syncLisoApprovalSubmitState()">
                                <option value="within" selected>Yes — Within Jurisdiction (Eligible for Paanyaya Queue)</option>
                                <option value="outside">No — Outside KP Jurisdiction (Endorse to External Agency)</option>
                                <option value="review">Needs Further Jurisdiction Review</option>
                            </select>
                        </div>

                        <!-- Official KP Category -->
                        <div>
                            <div class="liso-compact-field-label-row">
                                <label for="lisoScreenCategoryId" class="liso-compact-field-label">Official KP Category <span style="color:#dc2626;">*</span></label>
                                <button type="button" id="btnToggleLisoSecondaryCat" class="liso-compact-add-sec-btn" onclick="toggleLisoSecondaryCategory()">
                                    <?= $currentSecCatId > 0 ? '− Remove 2nd Category' : '+ Add 2nd Category' ?>
                                </button>
                            </div>
                            <select id="lisoScreenCategoryId"
                                    class="liso-compact-select"
                                    data-initial-value="<?= $initialSelectedCatId > 0 ? (int) $initialSelectedCatId : '' ?>"
                                    onchange="syncLisoScreenOtherInputs()">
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

                        <div id="lisoScreenOtherWrap" style="display: none;">
                            <label for="lisoScreenOtherSpec" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Specify Category (Others) <span style="color:#dc2626;">*</span></label>
                            <input type="text"
                                   id="lisoScreenOtherSpec"
                                   class="liso-compact-input"
                                   maxlength="255"
                                   data-initial-value="<?= htmlspecialchars($needsLisoClassification ? '' : $currentOtherSpec, ENT_QUOTES, 'UTF-8') ?>"
                                   value="<?= htmlspecialchars($needsLisoClassification ? '' : $currentOtherSpec, ENT_QUOTES, 'UTF-8') ?>"
                                   placeholder="Specify the dispute category...">
                        </div>

                        <div id="lisoSecondaryCatRow" style="display: <?= $currentSecCatId > 0 ? 'block' : 'none' ?>;">
                            <label for="lisoScreenSecondaryCategoryId" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Secondary KP Category <span style="font-weight:500; color:#64748b;">(Optional)</span></label>
                            <select id="lisoScreenSecondaryCategoryId"
                                    class="liso-compact-select"
                                    data-initial-value="<?= $currentSecCatId > 0 ? (int) $currentSecCatId : '' ?>"
                                    onchange="syncLisoScreenOtherInputs()">
                                <option value="">None</option>
                                <?php foreach ($screeningCategories as $sc): ?>
                                    <option value="<?= (int) $sc['category_id'] ?>"
                                            data-case-type="<?= htmlspecialchars((string) ($sc['default_case_type'] ?? 'Civil'), ENT_QUOTES, 'UTF-8') ?>"
                                            data-is-other="<?= !empty($sc['is_other']) ? '1' : '0' ?>"
                                            <?= ((int) $sc['category_id'] === $currentSecCatId) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars((string) $sc['category_name'], ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div id="lisoScreenSecondaryOtherWrap" style="margin-top:8px; display: none;">
                                <input type="text"
                                       id="lisoScreenSecondaryOtherSpec"
                                       class="liso-compact-input"
                                       maxlength="255"
                                       data-initial-value="<?= htmlspecialchars($currentSecOtherSpec, ENT_QUOTES, 'UTF-8') ?>"
                                       value="<?= htmlspecialchars($currentSecOtherSpec, ENT_QUOTES, 'UTF-8') ?>"
                                       placeholder="Specify the 2nd dispute category...">
                            </div>
                        </div>

                        <!-- Civil/Criminal Case Classification + Case Caption -->
                        <div class="liso-compact-two-col">
                            <div>
                                <label for="lisoScreenCaseType" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Case Type <span style="font-weight:500;color:#64748b;">(Civil / Criminal)</span></label>
                                <select id="lisoScreenCaseType"
                                        class="liso-compact-select"
                                        data-initial-value="<?= htmlspecialchars($initialCaseType, ENT_QUOTES, 'UTF-8') ?>">
                                    <option value="Civil" <?= $initialCaseType === 'Civil' ? 'selected' : '' ?>>Civil</option>
                                    <option value="Criminal" <?= $initialCaseType === 'Criminal' ? 'selected' : '' ?>>Criminal</option>
                                </select>
                                <small id="lisoScreenCaseTypeHint" style="display:block;color:#64748b;margin-top:4px;font-size:0.72rem;"></small>
                            </div>
                            <div>
                                <label for="lisoScreenComplaintTitle" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Case Caption</label>
                                <input type="text"
                                       id="lisoScreenComplaintTitle"
                                       class="liso-compact-input"
                                       maxlength="255"
                                       data-initial-value="<?= htmlspecialchars($scrDefaultTitle, ENT_QUOTES, 'UTF-8') ?>"
                                       data-default-title="<?= $currentTitle === '' ? '1' : '0' ?>"
                                       value="<?= htmlspecialchars($scrDefaultTitle, ENT_QUOTES, 'UTF-8') ?>"
                                       placeholder="e.g., Complainant laban kay Respondent">
                            </div>
                        </div>

                        <!-- Screening Remarks -->
                        <div>
                            <label for="lisoScreeningDecisionNotes" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">LISO Screening Remarks</label>
                            <textarea id="lisoScreeningDecisionNotes"
                                      class="liso-compact-textarea"
                                      rows="2"
                                      maxlength="2000"
                                      data-initial-value="<?= htmlspecialchars($scrInitialNotes, ENT_QUOTES, 'UTF-8') ?>"
                                      data-default-note="<?= htmlspecialchars($scrApprovalNoteTemplate, ENT_QUOTES, 'UTF-8') ?>"
                                      placeholder="Enter screening notes or jurisdictional basis..."><?= htmlspecialchars($scrInitialNotes, ENT_QUOTES, 'UTF-8') ?></textarea>
                        </div>

                        <!-- R.A. 7160 Jurisdiction Confirmation -->
                        <label class="liso-compact-confirm-box" for="lisoScreenConfirmJurisdictionCheck">
                            <input type="checkbox" id="lisoScreenConfirmJurisdictionCheck" onchange="syncLisoApprovalSubmitState()">
                            <span>I have reviewed the Salaysay narrative, parties, KP category, and Barangay Tumana jurisdiction under R.A. 7160.</span>
                        </label>

                        <!-- Primary Approval Action -->
                        <div class="liso-action-row">
                            <button type="button" class="cd-btn-soft" onclick="resetLisoCompactScreening()">Reset Fields</button>
                            <button type="button"
                                    id="btnMarkIntakeEligible"
                                    class="liso-compact-submit-btn"
                                    disabled
                                    onclick="reviewIntake(<?= (int) $complaintId ?>, 'Accepted')">
                                <span>Approve &amp; Send to Paanyaya Queue</span>
                            </button>
                        </div>

                        <!-- External Agency Endorsement Card -->
                        <div id="lisoEndorsementSection" class="liso-endorse-box">
                            <div style="font-size:0.86rem; font-weight:800; color:#1e3a8a;">Outside KP Jurisdiction &mdash; External Agency Endorsement &amp; Pre-Filing Counseling</div>
                            <div class="liso-compact-two-col">
                                <div>
                                    <label for="lisoEndorsementAgency" class="liso-compact-field-label" style="display:block; margin-bottom:4px;">Endorse to Government Agency <span style="color:#dc2626;">*</span></label>
                                    <select id="lisoEndorsementAgency" class="liso-compact-select">
                                        <option value="">Select external agency...</option>
                                        <?php foreach (ComplaintRoutingService::EXTERNAL_AGENCIES as $agKey => $agMeta): ?>
                                            <option value="<?= htmlspecialchars($agKey, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($agMeta['label'] . ' — ' . $agMeta['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div>
                                    <label for="lisoCounselingNotes" class="liso-compact-field-label" style="display:block; margin-bottom:4px;">Pre-Filing Counseling &amp; Jurisdictional Basis <span style="color:#dc2626;">*</span></label>
                                    <textarea id="lisoCounselingNotes" class="liso-compact-textarea" rows="2" maxlength="2000" placeholder="Summarize why this falls outside Barangay KP jurisdiction and counseling provided..."></textarea>
                                </div>
                            </div>
                            <div style="text-align:right;">
                                <button type="button" id="btnLisoReferAgency" class="cd-btn-soft" style="background:#1d4ed8; color:#fff; border-color:#1d4ed8;" onclick="reviewIntake(<?= (int) $complaintId ?>, 'Referred')">Endorse to Agency &amp; Save Counseling</button>
                            </div>
                        </div>

                        <!-- Secondary Actions: Clarification / Rejection -->
                        <details style="margin-top:2px;">
                            <summary style="font-size:0.78rem; color:#64748b; font-weight:700; cursor:pointer;">Other Screening Actions (<?= $hasResidentAccount ? 'Request Resident Information / ' : '' ?>Reject Ineligible Intake)</summary>
                            <div style="margin-top:10px; padding:12px; border-radius:8px; background:#f8fafc; border:1px solid #e2e8f0; display:grid; gap:10px;">
                                <?php if ($hasResidentAccount): ?>
                                    <div>
                                        <label for="lisoResidentRequest" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Clarification Message to Complainant (Required for Needs Information)</label>
                                        <textarea id="lisoResidentRequest" class="liso-compact-textarea" rows="2" data-initial-value="" maxlength="<?= ComplaintInformationService::REQUEST_LIMIT ?>"></textarea>
                                    </div>
                                <?php endif; ?>
                                <div style="display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
                                    <?php if ($hasResidentAccount): ?>
                                        <button type="button" id="btnIntakeNeedsInfo" class="cd-btn-soft" onclick="reviewIntake(<?= (int) $complaintId ?>, 'Needs Information')">Request Information</button>
                                    <?php endif; ?>
                                    <button type="button" id="btnMarkIntakeRejected" class="cd-btn-rose" onclick="reviewIntake(<?= (int) $complaintId ?>, 'Rejected')">Mark Ineligible / Reject</button>
                                </div>
                            </div>
                        </details>
                    </div>
                </section>
            <?php endif; ?>
        </main>
    </div>
</div>

<script src="../../assets/js/category-picker.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/category-picker.js'); ?>"></script>
<script>
    window.__agapReviewIntakeSubmitting = false;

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
        }
    }

    function syncLisoApprovalSubmitState() {
        const chk = document.getElementById('lisoScreenConfirmJurisdictionCheck');
        const jurisdiction = document.getElementById('lisoScreenJurisdiction');
        const btn = document.getElementById('btnMarkIntakeEligible');
        const endorseBox = document.getElementById('lisoEndorsementSection');
        if (btn && chk) {
            btn.disabled = !chk.checked || jurisdiction?.value !== 'within' || Boolean(window.__agapReviewIntakeSubmitting);
        }
        if (endorseBox) {
            const showEndorse = jurisdiction?.value === 'outside';
            endorseBox.style.display = showEndorse ? 'grid' : 'none';
            endorseBox.classList.toggle('is-highlighted', showEndorse);
        }
    }
    document.addEventListener('DOMContentLoaded', () => {
        syncLisoApprovalSubmitState();
    });

    function toggleLisoSecondaryCategory(forceState) {
        const row = document.getElementById('lisoSecondaryCatRow');
        const btn = document.getElementById('btnToggleLisoSecondaryCat');
        const secEl = document.getElementById('lisoScreenSecondaryCategoryId');
        const secOtherEl = document.getElementById('lisoScreenSecondaryOtherSpec');
        if (!row) return;
        const shouldShow = typeof forceState === 'boolean' ? forceState : (row.style.display === 'none');
        row.style.display = shouldShow ? 'block' : 'none';
        if (btn) btn.textContent = shouldShow ? '− Remove 2nd Category' : '+ Add 2nd Category';
        if (!shouldShow) {
            if (secEl) secEl.value = '';
            if (secOtherEl) secOtherEl.value = '';
            syncLisoScreenOtherInputs();
        }
    }

    function applyLisoSystemSuggestion() {
        const btn = document.getElementById('btnApplyLisoSystemSuggestion');
        const catEl = document.getElementById('lisoScreenCategoryId');
        const caseTypeEl = document.getElementById('lisoScreenCaseType');
        const titleEl = document.getElementById('lisoScreenComplaintTitle');
        if (!btn || !catEl) return;

        const sugCatId = btn.dataset.catId || '';
        const sugCaseType = btn.dataset.caseType || '';
        const sugTitle = btn.dataset.suggestedTitle || '';

        if (sugCatId) catEl.value = sugCatId;
        syncLisoScreenOtherInputs();
        if (caseTypeEl && (sugCaseType === 'Civil' || sugCaseType === 'Criminal')) {
            caseTypeEl.value = sugCaseType;
        }
        if (titleEl && sugTitle && (!titleEl.value.trim() || titleEl.dataset.defaultTitle === '1')) {
            titleEl.value = sugTitle;
        }
        document.querySelectorAll('.liso-quick-tag-btn').forEach((p) => p.classList.remove('is-active'));
        window.agapNotify?.('AI suggestion applied to category and case classification.', 'success', 'LISO Screening');
    }

    function applyLisoQuickTag(pillBtn, patterns) {
        const catEl = document.getElementById('lisoScreenCategoryId');
        if (!catEl || !Array.isArray(patterns)) return;
        let matchedId = '';
        for (const pat of patterns) {
            const lowerPat = String(pat).toLowerCase();
            for (let i = 0; i < catEl.options.length; i++) {
                const opt = catEl.options[i];
                if (!opt.value) continue;
                if (opt.text.toLowerCase().includes(lowerPat)) {
                    matchedId = opt.value;
                    break;
                }
            }
            if (matchedId) break;
        }
        if (!matchedId) {
            window.agapNotify?.('No matching KP category found for this preset tag.', 'info', 'Quick Filter');
            return;
        }
        catEl.value = matchedId;
        syncLisoScreenOtherInputs();
        document.querySelectorAll('.liso-quick-tag-btn').forEach((p) => p.classList.remove('is-active'));
        pillBtn?.classList.add('is-active');
    }

    function resetLisoCompactScreening() {
        const resetVal = (el) => {
            if (!el) return;
            el.value = el.dataset.initialValue ?? '';
        };
        [
            'lisoScreenCategoryId',
            'lisoScreenSecondaryCategoryId',
            'lisoScreenOtherSpec',
            'lisoScreenSecondaryOtherSpec',
            'lisoScreenCaseType',
            'lisoScreenComplaintTitle',
            'lisoScreeningDecisionNotes',
            'lisoResidentRequest',
            'lisoScreenJurisdiction',
        ].forEach((id) => resetVal(document.getElementById(id)));

        const secEl = document.getElementById('lisoScreenSecondaryCategoryId');
        toggleLisoSecondaryCategory(Boolean(secEl && secEl.value));
        syncLisoScreenOtherInputs();

        const chk = document.getElementById('lisoScreenConfirmJurisdictionCheck');
        if (chk) chk.checked = false;
        syncLisoApprovalSubmitState();
        document.querySelectorAll('.liso-quick-tag-btn').forEach((p) => p.classList.remove('is-active'));
        window.agapNotify?.('Screening controls reset to initial values.', 'info', 'LISO Screening');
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
                if (sugNameEl) sugNameEl.textContent = sug.category_name || 'Suggested Category';
                if (sugMetaEl) sugMetaEl.textContent = `Suggested Case Type: ${caseType}`;
                if (applyBtn) {
                    applyBtn.hidden = false;
                    applyBtn.dataset.catId = String(sug.category_id);
                    applyBtn.dataset.caseType = String(caseType);
                    applyBtn.dataset.suggestedTitle = String(json.suggestion?.suggested_title || '');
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

    async function reviewIntake(complaintId, status) {
        if (window.__agapReviewIntakeSubmitting) return;

        syncLisoScreenOtherInputs();

        const catEl = document.getElementById('lisoScreenCategoryId');
        const otherEl = document.getElementById('lisoScreenOtherSpec');
        const secCatEl = document.getElementById('lisoScreenSecondaryCategoryId');
        const secOtherEl = document.getElementById('lisoScreenSecondaryOtherSpec');
        const caseTypeEl = document.getElementById('lisoScreenCaseType');
        const titleEl = document.getElementById('lisoScreenComplaintTitle');
        const notesEl = document.getElementById('lisoScreeningDecisionNotes');
        const requestEl = document.getElementById('lisoResidentRequest');
        const confirmJurChk = document.getElementById('lisoScreenConfirmJurisdictionCheck');
        const jurisdictionEl = document.getElementById('lisoScreenJurisdiction');
        const btnNeedsInfo = document.getElementById('btnIntakeNeedsInfo');
        const btnEligible = document.getElementById('btnMarkIntakeEligible');
        const btnRejected = document.getElementById('btnMarkIntakeRejected');
        const btnReferAgency = document.getElementById('btnLisoReferAgency');
        const btnAutoClassify = document.getElementById('btnLisoAutoClassify');
        const agencyEl = document.getElementById('lisoEndorsementAgency');
        const counselingEl = document.getElementById('lisoCounselingNotes');

        if (status === 'Rejected') {
            const rejectNotes = (notesEl?.value || '').trim();
            const defaultNote = (notesEl?.dataset.defaultNote || '').trim();
            if (!rejectNotes || (defaultNote !== '' && rejectNotes === defaultNote)) {
                window.agapNotify?.('Enter the rejection reason or jurisdictional basis in LISO Screening Remarks before marking ineligible.', 'error');
                notesEl?.focus();
                return;
            }
        }

        if (status === 'Referred') {
            const agencyVal = (agencyEl?.value || '').trim();
            const counselingVal = (counselingEl?.value || notesEl?.value || '').trim();
            const defaultNote = (notesEl?.dataset.defaultNote || '').trim();
            if (!agencyVal) {
                window.agapNotify?.('Select an approved external government agency for endorsement.', 'warning', 'Agency Endorsement');
                agencyEl?.focus();
                return;
            }
            if (!counselingVal || (defaultNote !== '' && counselingVal === defaultNote)) {
                window.agapNotify?.('Enter pre-filing counseling notes and why this falls outside KP jurisdiction.', 'warning', 'Pre-Filing Counseling');
                counselingEl?.focus();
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
            if (!jurisdictionEl || jurisdictionEl.value !== 'within') {
                window.agapNotify?.('Select "Yes — Within Jurisdiction" before sending this intake to the Paanyaya Queue.', 'warning', 'Jurisdiction Required');
                jurisdictionEl?.focus();
                return;
            }
            if (confirmJurChk && !confirmJurChk.checked) {
                window.agapNotify?.('Confirm the R.A. 7160 jurisdiction review checkbox before approving.', 'warning', 'Confirmation Required');
                confirmJurChk.focus();
                return;
            }
            if (!catEl?.value) {
                window.agapNotify?.('Select an official KP category before approving to the Paanyaya Queue.', 'error');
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
            if (caseTypeEl && !['Civil', 'Criminal'].includes(caseTypeEl.value)) {
                window.agapNotify?.('Select Civil or Criminal for Case Type.', 'error');
                caseTypeEl.focus();
                return;
            }
        }

        window.__agapReviewIntakeSubmitting = true;
        const activeBtn = status === 'Accepted'
            ? btnEligible
            : (status === 'Rejected' ? btnRejected : (status === 'Referred' ? btnReferAgency : btnNeedsInfo));
        const originalLabel = activeBtn ? activeBtn.textContent : '';
        const allControls = [
            btnNeedsInfo, btnEligible, btnRejected, btnReferAgency, btnAutoClassify,
            agencyEl, counselingEl, notesEl, requestEl, catEl, otherEl, secCatEl, secOtherEl,
            caseTypeEl, titleEl, confirmJurChk, jurisdictionEl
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

        const reviewNotes = (notesEl?.value || '').trim();
        const form = new FormData();
        form.append('complaint_id', String(complaintId));
        form.append('status', status);
        form.append('review_notes', reviewNotes);
        if (status !== 'Rejected') {
            if (catEl) form.append('category_id', catEl.value);
            if (otherEl) form.append('other_category_specification', otherEl.value.trim());
            if (secCatEl) form.append('secondary_category_id', secCatEl.value);
            if (secOtherEl) form.append('secondary_other_category_specification', secOtherEl.value.trim());
            if (caseTypeEl) form.append('case_type', caseTypeEl.value);
            if (titleEl) form.append('complaint_title', titleEl.value.trim());
            if (confirmJurChk) {
                form.append('compact_view', '1');
                form.append('jurisdiction_confirmed', confirmJurChk.checked ? '1' : '0');
            }
        }
        if (status === 'Needs Information' && requestEl) {
            form.append('request_message', requestEl.value.trim());
        }
        if (status === 'Referred') {
            if (agencyEl) form.append('endorsement_agency', agencyEl.value.trim());
            if (counselingEl) form.append('counseling_notes', counselingEl.value.trim());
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
            syncLisoApprovalSubmitState();
            if (activeBtn && originalLabel) {
                activeBtn.textContent = originalLabel;
            }
            window.agapNotify?.(error.message || 'Unable to save the screening decision.', 'error');
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        syncLisoScreenOtherInputs();
        syncLisoApprovalSubmitState();
    });
</script>

<?php include '../../layouts/footer.php'; ?>
