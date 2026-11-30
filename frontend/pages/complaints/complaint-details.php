<?php

require_once __DIR__ . '/../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

// A direct workspace URL may be opened after a session expires. Redirect to
// sign-in instead of rendering a bare denial page. Case detail access itself
// remains limited to the roles that handle the case workflow.
if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../auth/login.php?error=login_required');
    exit;
}

$roleId = (int) $_SESSION['role_id'];
if ($roleId === 4) {
    // Summons Servers work from Proof of Service, not the full complaint
    // workspace. This keeps case data scoped to their assigned field role.
    header('Location: ../gps/proof-service.php');
    exit;
}
require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/middleware/rbac.php';
require_once __DIR__ . '/../../../backend/services/CsrfService.php';
require_once __DIR__ . '/../../../backend/services/ComplaintRoutingService.php';
require_once __DIR__ . '/../../../backend/services/ClosureEvidenceService.php';
require_once __DIR__ . '/../../../backend/services/PiiCryptoService.php';
if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member', 'BPSO'])) {
    agapRedirectUnauthorizedPage();
}

$activeRoleName = agapGetRoleName();
$isBpsoUser = ($activeRoleName === 'BPSO');
$isLuponReadOnly = ($roleId === 3 || $isBpsoUser);
$canScreenClassification = in_array($roleId, [1, 2, 3], true);
$canValidateBpsoIntake = in_array($activeRoleName, ['BPSO', 'Administrator', 'Super Administrator'], true);
$canAuthorizePastDate = $roleId === 1;

if (!isset($_GET['id']) || empty($_GET['id'])) {
    $_SESSION['flash'] = [
        'type' => 'warning',
        'title' => 'Complaint Not Specified',
        'message' => 'Please select a complaint from the list to view its details.'
    ];
    header('Location: ' . ($isBpsoUser ? 'bpso-validation-queue.php' : 'complaint-list.php'));
    exit;
}

$complaintId = (int)$_GET['id'];
$preparation = null;
$paanyayaInvitations = [];
$paanyayaInvitationVersions = [];
$preparationFlash = $_SESSION['paanyaya_preparation_flash'] ?? null;
if (($preparationFlash['complaint_id'] ?? null) === $complaintId) {
    unset($_SESSION['paanyaya_preparation_flash']);
} else {
    $preparationFlash = null;
}

require_once __DIR__ . '/../../../backend/services/PaanyayaPreparationService.php';
$preparationDb = (new Database())->connect();
if (!agapCanAccessComplaint($preparationDb, $complaintId, agapSessionUserId(), agapGetRoleName($preparationDb), 'read')) {
    $existsStmt = $preparationDb->prepare('SELECT 1 FROM complaints WHERE complaint_id = ? AND deleted_at IS NULL LIMIT 1');
    $existsStmt->execute([$complaintId]);
    $exists = (bool) $existsStmt->fetchColumn();
    $_SESSION['flash'] = [
        'type' => 'warning',
        'title' => $exists ? 'Access Restricted' : 'Complaint Not Found',
        'message' => $exists
            ? "You do not have permission to view Complaint #{$complaintId}."
            : "Complaint #{$complaintId} could not be found or is no longer available."
    ];
    agapRedirectUnauthorizedPage($preparationDb);
}
$usesPaanyayaPreparation = PaanyayaPreparationService::requiresPreparation($preparationDb, $complaintId);
if (in_array($roleId, [1, 2, 3], true)) {
    try {
        $preparationService = new PaanyayaPreparationService($preparationDb);
        $preparation = $preparationService->intake($complaintId);
        if ($preparation) {
            $paanyayaInvitations[1] = $preparation;
                $paanyayaInvitationVersions[1] = $preparationService->versions($complaintId, 1);
            $secondInvitation = $preparationService->intake($complaintId, 2);
            if ($secondInvitation) {
                $paanyayaInvitations[2] = $secondInvitation;
                    $paanyayaInvitationVersions[2] = $preparationService->versions($complaintId, 2);
            }
        }
    } catch (PDOException $exception) {
        error_log('Paanyaya preparation workspace: ' . $exception->getMessage());
        $preparationFlash ??= ['type' => 'error', 'message' => 'Paanyaya preparation is currently unavailable.'];
    }
}
require_once __DIR__ . '/../../../backend/models/CaseModel.php';
$canScreenSelectedIntake = false;
$assignedLisoId = 0;
$intakeScreeningMeta = null;
$informationRequests = [];
require_once __DIR__ . '/../../../backend/services/ComplaintInformationService.php';
try {
    $assignmentStatement = $preparationDb->prepare(
        'SELECT c.liso_assigned_to, c.screening_decision, c.status, c.submitted_by, c.is_draft,
                c.bpso_status, c.bpso_blotter_no, c.bpso_respondent_in_tumana, c.bpso_identity_verified,
                c.bpso_private_notes, c.bpso_rejection_reason, c.bpso_reviewed_at, c.concern_type,
                c.liso_endorsement_agency, c.liso_counseling_notes, c.liso_endorsed_at, c.liso_assigned_at,
                c.filing_fee_status, c.filing_fee_amount, c.filing_fee_or_number, c.filing_fee_paid_at, c.filing_fee_waiver_reason,
                TRIM(CONCAT_WS(\' \', bpso_u.first_name, bpso_u.last_name)) AS bpso_reviewer_name,
                TRIM(CONCAT_WS(\' \', liso_u.first_name, liso_u.last_name)) AS liso_assigned_name,
                c.category_id, c.proposed_category_id, c.secondary_category_id, c.other_category_specification,
                c.secondary_other_category_specification, c.case_type, c.complaint_title, c.intake_source,
                c.intake_reference, c.complaint_number, c.created_at, c.incident_date, c.incident_time, c.incident_purok,
                c.incident_location, c.incident_street, c.incident_landmark, c.requested_resolution, c.additional_details, c.review_notes,
                c.narrative, cat.category_name, cs.case_id, cs.case_status
         FROM complaints c
         LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
         LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
         LEFT JOIN users bpso_u ON bpso_u.user_id = c.bpso_reviewed_by
         LEFT JOIN users liso_u ON liso_u.user_id = c.liso_assigned_to
         WHERE c.complaint_id = ? LIMIT 1'
    );
    $assignmentStatement->execute([$complaintId]);
    $rawMeta = $assignmentStatement->fetch(PDO::FETCH_ASSOC) ?: null;
    $intakeScreeningMeta = $rawMeta ? PiiCryptoService::decryptPayload($rawMeta) : null;
    if ((!empty($intakeScreeningMeta['submitted_by']) || $canValidateBpsoIntake)
        && ($roleId !== 3 || (int) ($intakeScreeningMeta['liso_assigned_to'] ?? 0) === (int) $_SESSION['user_id'])) {
        $informationRequests = (new ComplaintInformationService($preparationDb))->history($complaintId);
    }
} catch (Throwable $e) {
    $intakeScreeningMeta = null;
}
$isUndocketedIntake = empty($intakeScreeningMeta['case_id']);
$formalCaseStatus = trim((string) ($intakeScreeningMeta['case_status'] ?? ''));
$complaintStatusVal = trim((string) ($intakeScreeningMeta['status'] ?? ''));
$canRequestPendingClose = !$isLuponReadOnly
    && !$isUndocketedIntake
    && !in_array($formalCaseStatus, ['Closed', 'Resolution / Closed', 'DISMISSED_BARRED', 'Pending Close', 'CFA Issued', 'Arbitration Award'], true)
    && !in_array($complaintStatusVal, ['Pending Screening', 'Needs Information', 'Accepted', 'Pre-Docketed (Paanyaya)', 'Closed', 'Resolution / Closed', 'Pending Close', 'Rejected', 'Archived'], true);
$isIntakeAlreadyEligible = in_array(($intakeScreeningMeta['screening_decision'] ?? ''), ['Eligible', 'Referred', 'Rejected', 'Duplicate'], true)
    || !$isUndocketedIntake
    || in_array($intakeScreeningMeta['status'] ?? '', [
        'Accepted',
        'Pre-Docketed (Paanyaya)',
        'Mediation',
        'Conciliation',
        'Arbitration',
        'Settled',
        'Dismissed',
        'Referred',
        'CFA Issued',
        'Archived',
        'Rejected',
        'Resolved at Paanyaya / Closed'
    ], true);
$bpsoStatusVal = trim((string) ($intakeScreeningMeta['bpso_status'] ?? 'Endorsed to LISO'));
$isBpsoEndorsed = ($bpsoStatusVal === 'Endorsed to LISO');
if ($roleId === 3 && $intakeScreeningMeta) {
    $assignedLisoId = (int) ($intakeScreeningMeta['liso_assigned_to'] ?? 0);
    $canScreenSelectedIntake = $isBpsoEndorsed && !$isIntakeAlreadyEligible && !$intakeScreeningMeta['is_draft'] && (
        $assignedLisoId < 1 || $assignedLisoId === (int) $_SESSION['user_id']
    );
}
$hasResidentAccount = !empty($intakeScreeningMeta['submitted_by']);
$pendingBpsoRequest = null;
foreach ($informationRequests as $irRow) {
    if ($irRow['responded_at'] === null) {
        $pendingBpsoRequest = $irRow;
        break;
    }
}
$hasPendingBpsoRequest = $pendingBpsoRequest !== null
    || $bpsoStatusVal === 'Needs Clarification'
    || $complaintStatusVal === 'Needs Information'
    || (($intakeScreeningMeta['screening_decision'] ?? '') === 'Needs Information');
$isBpsoScreeningView = $canValidateBpsoIntake && $isUndocketedIntake && !$isBpsoEndorsed;
$isBpsoActionOnlyView = $isBpsoUser && !$isBpsoScreeningView;
$awaitingResidentReply = ($intakeScreeningMeta['screening_decision'] ?? '') === 'Needs Information'
    && $informationRequests && $informationRequests[0]['responded_at'] === null;
$canFormallyDocket = false;
if (in_array($roleId, [1, 2], true) && !$usesPaanyayaPreparation && !$preparation) {
    try {
        $canFormallyDocket = (new CaseModel($preparationDb))->getDocketingError($complaintId) === null;
    } catch (Throwable $e) {
        $canFormallyDocket = false;
    }
}
$rawTab = trim((string)($_GET['tab'] ?? ''));
if ($rawTab === '' && !empty($preparationFlash)) {
    $rawTab = 'tab-paanyaya';
}
if ($rawTab === '') {
    $rawTab = 'tab-overview';
}
if (!str_starts_with($rawTab, 'tab-')) {
    $rawTab = 'tab-' . $rawTab;
}
$validTabs = ['tab-overview', 'tab-paanyaya', 'tab-mediation', 'tab-conciliation', 'tab-arbitration'];
$activeTab = in_array($rawTab, $validTabs, true) ? $rawTab : 'tab-overview';
if ($isBpsoScreeningView || $isBpsoActionOnlyView) {
    $activeTab = 'tab-overview';
}
$complaintFlash = $_SESSION['complaint_flash'] ?? null;
unset($_SESSION['complaint_flash']);

include '../../layouts/header.php';
require_once __DIR__ . '/../../../backend/models/Setting.php';
require_once __DIR__ . '/../../../backend/models/Paanyaya.php';
require_once __DIR__ . '/../../../backend/models/PartyModel.php';
$partyModel = new PartyModel();
$concurrentDisputes = $partyModel->checkConcurrentDisputesForComplaint($complaintId);
$paanyayaModel = new Paanyaya();
$servingOfficers = $paanyayaModel->getServingOfficers();
$eligiblePresiders = $paanyayaModel->getEligiblePresiders();
$sysSettings = Setting::all();
$maxPaanyayaSetting = max(1, min(2, (int) ($sysSettings['paanyaya_max_attempts'] ?? Paanyaya::MAX_ATTEMPTS)));
if ($maxPaanyayaSetting < 2) {
    unset($paanyayaInvitations[2], $paanyayaInvitationVersions[2]);
}

$rawMedDays = $sysSettings['mediation_day_of_week'] ?? 'Tue';
$allowedMedDays = [];
if (is_string($rawMedDays)) {
    $dec = json_decode($rawMedDays, true);
    $allowedMedDays = is_array($dec) ? $dec : array_filter(array_map('trim', explode(',', $rawMedDays)));
} elseif (is_array($rawMedDays)) {
    $allowedMedDays = $rawMedDays;
}
if (empty($allowedMedDays)) {
    $allowedMedDays = ['Tue'];
}

$pluralMap = [
    'Mon' => 'Mondays', 'Tue' => 'Tuesdays', 'Wed' => 'Wednesdays',
    'Thu' => 'Thursdays', 'Fri' => 'Fridays', 'Sat' => 'Saturdays', 'Sun' => 'Sundays'
];
$dayNumMap = ['Sun' => 0, 'Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6];

$medDaysPlural = array_map(fn($d) => $pluralMap[$d] ?? $d, $allowedMedDays);
if (count($medDaysPlural) === 1) {
    $medDaysLabel = reset($medDaysPlural) . ' ONLY';
} elseif (count($medDaysPlural) === 2) {
    $medDaysLabel = implode(' & ', $medDaysPlural) . ' ONLY';
} else {
    $medDaysLabel = implode(', ', array_slice($medDaysPlural, 0, -1)) . ' & ' . end($medDaysPlural);
}

$allowedMedDayNumbers = array_values(array_unique(array_filter(array_map(fn($d) => $dayNumMap[$d] ?? null, $allowedMedDays), fn($n) => $n !== null)));
$dailyHearingCapacity = (int) ($sysSettings['daily_hearing_capacity'] ?? 8);
$medHoursStart = $sysSettings['mediation_hours_start'] ?? '13:00';
$medHoursEnd = $sysSettings['mediation_hours_end'] ?? '16:30';
$medVenue = $sysSettings['mediation_venue'] ?? 'Lupon Court Room';
$workHoursStart = $sysSettings['working_hours_start'] ?? '08:00';
$workHoursEnd = $sysSettings['working_hours_end'] ?? '17:00';
$medDefaultDuration = (int) ($sysSettings['mediation_default_duration_min'] ?? 45) ?: 45;
$medMaxDuration = (int) ($sysSettings['mediation_max_duration_min'] ?? 60) ?: 60;
$concilDefaultDuration = (int) ($sysSettings['conciliation_default_duration_min'] ?? 60) ?: 60;
$concilMaxDuration = (int) ($sysSettings['conciliation_max_duration_min'] ?? 90) ?: 90;
$medStartFmt = date('g:i A', strtotime($medHoursStart));
$medEndFmt = date('g:i A', strtotime($medHoursEnd));
$workStartFmt = date('g:i A', strtotime($workHoursStart));
$workEndFmt = date('g:i A', strtotime($workHoursEnd));
?>
<script>
window.AGAP_SETTINGS = window.AGAP_SETTINGS || {};
window.AGAP_SETTINGS.paanyaya_max_attempts = <?php echo $maxPaanyayaSetting; ?>;
window.AGAP_SETTINGS.mediation_days = <?= json_encode($allowedMedDays) ?>;
window.AGAP_SETTINGS.mediation_days_label = <?= json_encode($medDaysLabel) ?>;
window.AGAP_SETTINGS.mediation_day_numbers = <?= json_encode($allowedMedDayNumbers) ?>;
window.AGAP_SETTINGS.daily_capacity = <?= (int) $dailyHearingCapacity ?>;
window.AGAP_SETTINGS.mediation_hours_start = <?= json_encode($medHoursStart) ?>;
window.AGAP_SETTINGS.mediation_hours_end = <?= json_encode($medHoursEnd) ?>;
window.AGAP_SETTINGS.mediation_venue = <?= json_encode($medVenue) ?>;
window.AGAP_SETTINGS.working_hours_start = <?= json_encode($workHoursStart) ?>;
window.AGAP_SETTINGS.working_hours_end = <?= json_encode($workHoursEnd) ?>;
window.AGAP_SETTINGS.mediation_default_duration_min = <?= (int) $medDefaultDuration ?>;
window.AGAP_SETTINGS.mediation_max_duration_min = <?= (int) $medMaxDuration ?>;
window.AGAP_SETTINGS.conciliation_default_duration_min = <?= (int) $concilDefaultDuration ?>;
window.AGAP_SETTINGS.conciliation_max_duration_min = <?= (int) $concilMaxDuration ?>;
window.__agapPaanyayaVersions = <?= json_encode($paanyayaInvitationVersions, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<?php

?>

<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/complaints.css'); ?>">
<link rel="stylesheet" href="../../assets/css/cases.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/cases.css'); ?>">
<link rel="stylesheet" href="../../assets/css/case-details-modern.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/case-details-modern.css'); ?>">
<link rel="stylesheet" href="../../assets/css/hearings.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/hearings.css'); ?>">
<link rel="stylesheet" href="../../assets/css/paanyaya-preparation.css?v=<?= filemtime(__DIR__ . '/../../assets/css/paanyaya-preparation.css') ?>">

<div class="dashboard-layout">

    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content case-details-main">

        <?php include '../../layouts/navbar.php'; ?>

        <script>
            window.__agapLuponReadOnly = <?php echo $isLuponReadOnly ? 'true' : 'false'; ?>;
            window.__agapCanScreenClassification = <?php echo $canScreenClassification ? 'true' : 'false'; ?>;
            window.__agapIsBpsoUser = <?php echo $isBpsoUser ? 'true' : 'false'; ?>;
            window.__agapHasPendingBpsoRequest = <?php echo $hasPendingBpsoRequest ? 'true' : 'false'; ?>;
        </script>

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

        <script>
        function resolveLisoCategoryInput(inputEl, selectEl, otherWrapEl, otherInpEl) {
            if (!selectEl) return;
            const map = {};
            let othersId = '';
            for (let i = 0; i < selectEl.options.length; i++) {
                const opt = selectEl.options[i];
                if (!opt.value) continue;
                const text = opt.text.trim();
                map[text.toLowerCase()] = { id: opt.value, text };
                if (!othersId && /others|iba pa/i.test(text)) {
                    othersId = opt.value;
                }
            }

            if (inputEl) {
                const typed = inputEl.value.trim();
                const lower = typed.toLowerCase();
                if (typed === '') {
                    selectEl.value = '';
                    if (otherWrapEl) otherWrapEl.style.display = 'none';
                    if (otherInpEl) otherInpEl.value = '';
                    return;
                }
                if (lower in map) {
                    const matched = map[lower];
                    selectEl.value = matched.id;
                    const isExplicitOther = /others|iba pa/i.test(matched.text);
                    if (otherWrapEl) otherWrapEl.style.display = isExplicitOther ? 'block' : 'none';
                    if (otherInpEl) {
                        if (!isExplicitOther || otherInpEl.value.trim().toLowerCase() === 'pending barangay liso classification') {
                            otherInpEl.value = '';
                        }
                    }
                    return;
                }
                // Custom typed category name: map to Others and store typed text as specification
                selectEl.value = othersId || '51';
                if (otherWrapEl) otherWrapEl.style.display = 'none';
                if (otherInpEl) otherInpEl.value = typed;
                return;
            }

            if (otherWrapEl) {
                const selectedText = selectEl.options[selectEl.selectedIndex]?.text || '';
                const isOther = selectEl.value !== '' && /others|iba pa/i.test(selectedText);
                otherWrapEl.style.display = isOther ? 'block' : 'none';
                if (isOther && otherInpEl && otherInpEl.value.trim().toLowerCase() === 'pending barangay liso classification') {
                    otherInpEl.value = '';
                }
            }
        }

        function syncLisoCriminalFields() {
            // Criminal jurisdiction warnings removed across all intake & screening forms.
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
                const typed = (document.getElementById('lisoScreenCategoryInput')?.value || '').trim();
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
            syncLisoCriminalFields();
        }

        function syncLisoScreenOtherInputs() {
            const catEl = document.getElementById('lisoScreenCategoryId');
            const otherWrap = document.getElementById('lisoScreenOtherWrap');
            const otherInp = document.getElementById('lisoScreenOtherSpec');
            resolveLisoCategoryInput(
                document.getElementById('lisoScreenCategoryInput'),
                catEl,
                otherWrap,
                otherInp
            );
            resolveLisoCategoryInput(
                document.getElementById('lisoScreenSecondaryCategoryInput'),
                document.getElementById('lisoScreenSecondaryCategoryId'),
                document.getElementById('lisoScreenSecondaryOtherWrap'),
                document.getElementById('lisoScreenSecondaryOtherSpec')
            );
            autoMapLisoScreenCaseType();
        }

        function syncLisoApprovalSubmitState() {
            const chk = document.getElementById('lisoScreenConfirmJurisdictionCheck');
            const jurisdiction = document.getElementById('lisoScreenJurisdiction');
            const btn = document.getElementById('btnMarkIntakeEligible');
            if (btn && chk) {
                btn.disabled = !chk.checked || jurisdiction?.value !== 'within' || Boolean(window.__agapReviewIntakeSubmitting);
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
            if (btn) btn.textContent = shouldShow ? '− Alisin ang Pangalawang Kategorya' : '+ Pangalawang Kategorya';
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
            document.querySelectorAll('.liso-quick-tag-btn').forEach(p => p.classList.remove('is-active'));
            window.agapNotify?.('Inilapat ang mungkahi ng system sa classification controls.', 'success', 'LISO Screening');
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
                window.agapNotify?.('Walang direktang kategoryang tumugma para sa quick tag na ito.', 'info', 'Quick Filter');
                return;
            }
            catEl.value = matchedId;
            syncLisoScreenOtherInputs();
            document.querySelectorAll('.liso-quick-tag-btn').forEach(p => p.classList.remove('is-active'));
            pillBtn?.classList.add('is-active');
        }

        function resetLisoCompactScreening() {
            const resetVal = (el) => {
                if (!el) return;
                el.value = el.dataset.initialValue ?? '';
            };
            resetVal(document.getElementById('lisoScreenCategoryId'));
            resetVal(document.getElementById('lisoScreenSecondaryCategoryId'));
            resetVal(document.getElementById('lisoScreenOtherSpec'));
            resetVal(document.getElementById('lisoScreenSecondaryOtherSpec'));
            resetVal(document.getElementById('lisoScreenCaseType'));
            resetVal(document.getElementById('lisoScreenComplaintTitle'));
            resetVal(document.getElementById('lisoScreeningDecisionNotes'));
            resetVal(document.getElementById('lisoResidentRequest'));
            resetVal(document.getElementById('lisoScreenJurisdiction'));

            const secEl = document.getElementById('lisoScreenSecondaryCategoryId');
            toggleLisoSecondaryCategory(Boolean(secEl && secEl.value));
            syncLisoScreenOtherInputs();

            const chk = document.getElementById('lisoScreenConfirmJurisdictionCheck');
            if (chk) chk.checked = false;
            syncLisoApprovalSubmitState();
            document.querySelectorAll('.liso-quick-tag-btn').forEach(p => p.classList.remove('is-active'));
            window.agapNotify?.('Naibalik sa unang estado ang screening form.', 'info', 'Reset Screening');
        }

        async function runLisoAutoClassify(complaintId) {
            const btn = document.getElementById('btnLisoAutoClassify');
            const narText = String(window.complaintData?.narrative || document.getElementById('complaintNarrative')?.textContent || '').trim();
            if (narText.length < 10) {
                window.agapNotify?.('Narrative must contain at least 10 characters to auto-classify.', 'warning', 'Auto-Classify');
                return;
            }
            const origText = btn ? btn.textContent : '';
            if (btn) { btn.disabled = true; btn.textContent = 'Classifying...'; }
            try {
                const resp = await fetch('../../../backend/api/ai/classify-complaint.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': window.agapCsrfToken || '' },
                    body: JSON.stringify({
                        complaint_id: complaintId,
                        narrative: narText,
                        requested_resolution: String(window.complaintData?.requested_resolution || ''),
                        processing_mode: 'local_only',
                        csrf_token: window.agapCsrfToken || ''
                    })
                });
                const json = await resp.json();
                const sug = json?.suggestion;
                if (resp.ok && json.success && sug?.primary?.category_name) {
                    const catInput = document.getElementById('lisoScreenCategoryInput');
                    const catSelect = document.getElementById('lisoScreenCategoryId');
                    const caseTypeEl = document.getElementById('lisoScreenCaseType');
                    const titleEl = document.getElementById('lisoScreenComplaintTitle');
                    if (catInput) catInput.value = sug.primary.category_name;
                    if (catSelect) catSelect.value = String(sug.primary.category_id || '');
                    syncLisoScreenOtherInputs();
                    if (caseTypeEl && sug.case_type) {
                        caseTypeEl.value = sug.case_type;
                        syncLisoCriminalFields();
                    }
                    if (titleEl && sug.suggested_title && !titleEl.value.trim()) {
                        titleEl.value = sug.suggested_title;
                    }
                    window.agapNotify?.(`Suggested "${sug.primary.category_name}" (${sug.case_type}). Verify before marking eligible.`, 'success', 'LISO Classification');
                } else {
                    window.agapNotify?.(json?.message || 'Unable to suggest category from narrative.', 'warning', 'Auto-Classify');
                }
            } catch (_) {
                window.agapNotify?.('Unable to connect to classification helper.', 'error', 'Auto-Classify');
            } finally {
                if (btn) { btn.disabled = false; btn.textContent = origText; }
            }
        }

        async function reviewIntake(complaintId, status) {
            if (window.__agapReviewIntakeSubmitting) return;

            syncLisoScreenOtherInputs();

            const catInputEl = document.getElementById('lisoScreenCategoryInput');
            const catEl = document.getElementById('lisoScreenCategoryId');
            const otherEl = document.getElementById('lisoScreenOtherSpec');
            const secCatInputEl = document.getElementById('lisoScreenSecondaryCategoryInput');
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
            const agencyEl = document.getElementById('lisoEndorsementAgency');
            const counselingEl = document.getElementById('lisoCounselingNotes');

            if (status === 'Rejected') {
                const rejectNotes = (notesEl?.value || '').trim();
                const defaultNote = (notesEl?.dataset.defaultNote || '').trim();
                if (!rejectNotes || (defaultNote !== '' && rejectNotes === defaultNote)) {
                    window.agapNotify?.('Ilagay muna sa Tala sa Pagsusuri ang dahilan o legal basis ng pag-reject bago markahang ineligible.', 'error');
                    notesEl?.focus();
                    return;
                }
            }

            if (status === 'Referred') {
                const agencyVal = (agencyEl?.value || '').trim();
                const counselingVal = (counselingEl?.value || notesEl?.value || '').trim();
                const defaultNote = (notesEl?.dataset.defaultNote || '').trim();
                if (!agencyVal) {
                    window.agapNotify?.('Select the government agency to endorse this complaint to.', 'warning', 'Agency Endorsement');
                    agencyEl?.focus();
                    return;
                }
                if (!counselingVal || (defaultNote !== '' && counselingVal === defaultNote)) {
                    window.agapNotify?.('Enter pre-filing counseling notes and the reason this falls outside KP jurisdiction.', 'warning', 'Pre-Filing Counseling');
                    counselingEl?.focus();
                    return;
                }
            }

            if (status === 'Accepted') {
                if (!jurisdictionEl || jurisdictionEl.value !== 'within') {
                    window.agapNotify?.('Select “Yes — Within Jurisdiction” before sending this complaint to the Paanyaya queue.', 'warning', 'Jurisdiction Required');
                    jurisdictionEl?.focus();
                    return;
                }
                if (confirmJurChk && !confirmJurChk.checked) {
                    window.agapNotify?.('Lagyan ng check ang kumpirmasyon ("Nabasa at nasuri ko ang salaysay, mga partido, at hurisdiksyon (R.A. 7160).") bago aprubahan.', 'warning', 'Confirmation Required');
                    confirmJurChk.focus();
                    return;
                }
                const typedPrimary = (catInputEl?.value || '').trim();
                if (!catEl?.value && !typedPrimary) {
                    window.agapNotify?.('Piliin muna ang Pangunahing Kategorya bago aprubahan sa Paanyaya.', 'error');
                    (catEl || catInputEl)?.focus();
                    return;
                }
                const catText = catEl?.options[catEl.selectedIndex]?.text || '';
                const isOther = /others|iba pa/i.test(catText);
                const otherVal = (otherEl?.value || '').trim();
                if (isOther && (!otherVal || otherVal.toLowerCase() === 'pending barangay liso classification')) {
                    window.agapNotify?.('Tukuyin ang eksaktong kategorya sa "Specify Category (Others)" bago aprubahan.', 'error');
                    (otherEl || catEl)?.focus();
                    return;
                }
                if (caseTypeEl && !['Civil', 'Criminal'].includes(caseTypeEl.value)) {
                    window.agapNotify?.('Piliin kung Civil o Criminal ang Klase ng usapin.', 'error');
                    caseTypeEl.focus();
                    return;
                }
            }

            window.__agapReviewIntakeSubmitting = true;
            const activeBtn = status === 'Accepted' ? btnEligible : (status === 'Rejected' ? btnRejected : (status === 'Referred' ? btnReferAgency : btnNeedsInfo));
            const originalLabel = activeBtn ? activeBtn.textContent : '';
            const allControls = [btnNeedsInfo, btnEligible, btnRejected, btnReferAgency, agencyEl, counselingEl, notesEl, requestEl, catInputEl, catEl, otherEl, secCatInputEl, secCatEl, secOtherEl, caseTypeEl, titleEl, confirmJurChk, jurisdictionEl];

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
            form.append('complaint_id', complaintId);
            form.append('status', status);
            form.append('review_notes', reviewNotes);
            if (status !== 'Rejected') {
                if (catEl) form.append('category_id', catEl.value);
                if (catInputEl) form.append('category_name', catInputEl.value.trim());
                if (otherEl) form.append('other_category_specification', otherEl.value.trim());
                if (secCatEl) form.append('secondary_category_id', secCatEl.value);
                if (secCatInputEl) form.append('secondary_category_name', secCatInputEl.value.trim());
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
                const screeningCard = document.getElementById('intake-screening');
                if (screeningCard) {
                    screeningCard.style.display = 'none';
                }
                if (status === 'Referred') {
                    const badgeEl = document.getElementById('complaintStatusBadge');
                    const agLabel = result.endorsement_agency || (agencyEl?.value || '').trim();
                    if (badgeEl) {
                        badgeEl.textContent = agLabel ? `Referred — ${agLabel}` : 'Referred (External Agency)';
                        badgeEl.style.background = '#eff6ff';
                        badgeEl.style.color = '#1d4ed8';
                        badgeEl.style.border = '1px solid #bfdbfe';
                    }
                }
                window.agapNotify?.(result.message, 'success');
                if (status === 'Accepted') {
                    window.location.href = `complaint-details.php?id=${encodeURIComponent(complaintId)}&tab=paanyaya#paanyaya-preparation`;
                    return;
                }
                window.location.reload();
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
                window.agapNotify?.(error.message, 'error');
            }
        }

        function syncBpsoEndorseButtonState() {
            const btn = document.getElementById('btnBpsoEndorseLiso');
            const guardNote = document.getElementById('bpsoEndorseGuardNote');
            if (!btn) return;

            const hasPending = Boolean(window.__agapHasPendingBpsoRequest);
            const concernType = document.querySelector('input[name="bpso_concern_type"]:checked')?.value || '';
            const idChk = document.getElementById('bpsoIdentityVerifiedCheck');
            const detChk = document.getElementById('bpsoDetailsVerifiedCheck');
            const tumanaChk = document.getElementById('bpsoRespondentTumanaCheck');
            const tumanaOk = tumanaChk ? (tumanaChk.type === 'hidden' ? tumanaChk.value === '1' : Boolean(tumanaChk.checked)) : false;

            let blockReason = '';
            if (hasPending) {
                blockReason = 'Locked: Awaiting complainant response to an active BPSO notice or clarification request.';
            } else if (concernType !== 'Complaint') {
                blockReason = 'Select and save "Complaint" as the Concern Type above before forwarding to LISO.';
            } else if (!idChk?.checked) {
                blockReason = 'Confirm complainant account, mobile #, and address review above.';
            } else if (!detChk?.checked) {
                blockReason = 'Confirm respondent information, place, date/time, and narrative completeness above.';
            } else if (!tumanaOk) {
                blockReason = 'Confirm that the respondent resides in Barangay Tumana before forwarding to LISO.';
            }

            const shouldDisable = Boolean(blockReason) || Boolean(window.__agapBpsoReviewSubmitting);
            btn.disabled = shouldDisable;
            btn.style.opacity = shouldDisable ? '0.55' : '';
            btn.style.cursor = shouldDisable ? 'not-allowed' : '';
            if (guardNote) {
                guardNote.textContent = blockReason;
                guardNote.style.display = blockReason ? 'block' : 'none';
            }
        }

        document.addEventListener('DOMContentLoaded', () => {
            const preset = document.getElementById('bpsoNoticePreset');
            const custom = document.getElementById('bpsoNoticeCustom');
            preset?.addEventListener('change', () => {
                if (custom) custom.hidden = preset.value !== 'custom';
            });
            document.querySelectorAll('input[name="bpso_concern_type"]').forEach((el) => {
                el.addEventListener('change', syncBpsoEndorseButtonState);
            });
            ['bpsoIdentityVerifiedCheck', 'bpsoDetailsVerifiedCheck', 'bpsoRespondentTumanaCheck'].forEach((id) => {
                document.getElementById(id)?.addEventListener('change', syncBpsoEndorseButtonState);
            });
            syncBpsoEndorseButtonState();
        });

        async function submitBpsoReview(complaintId, action) {
            if (window.__agapBpsoReviewSubmitting) return;
            const blotterEl = document.getElementById('bpsoBlotterNoInput');
            const idChk = document.getElementById('bpsoIdentityVerifiedCheck');
            const detChk = document.getElementById('bpsoDetailsVerifiedCheck');
            const tumanaChk = document.getElementById('bpsoRespondentTumanaCheck');
            const lisoSel = document.getElementById('bpsoAssignLisoId');
            const notesEl = document.getElementById('bpsoPrivateNotesInput');
            const clarifyEl = document.getElementById('bpsoClarifyMessage');
            const rejectEl = document.getElementById('bpsoRejectionReason');
            const concernTypeEl = document.querySelector('input[name="bpso_concern_type"]:checked');
            const noticePresetEl = document.getElementById('bpsoNoticePreset');
            const noticeCustomEl = document.getElementById('bpsoNoticeCustom');
            const noticeMessage = noticePresetEl?.value === 'custom' ? (noticeCustomEl?.value || '') : (noticePresetEl?.value || '');

            const payload = {
                complaint_id: complaintId,
                action: action,
                blotter_no: (blotterEl?.value || '').trim(),
                identity_verified: idChk?.checked ? 1 : 0,
                details_verified: detChk?.checked ? 1 : 0,
                respondent_in_tumana: tumanaChk ? (tumanaChk.type === 'hidden' ? Number(tumanaChk.value === '1') : (tumanaChk.checked ? 1 : 0)) : 0,
                liso_assigned_to: (lisoSel?.value || '').trim(),
                private_notes: (notesEl?.value || '').trim(),
                request_message: (clarifyEl?.value || '').trim(),
                notice_message: noticeMessage.trim(),
                rejection_reason: (rejectEl?.value || '').trim(),
                concern_type: concernTypeEl?.value || ''
            };

            const showBpsoInlineError = (msg, targetEl) => {
                let errBox = document.getElementById('bpsoReviewInlineError');
                if (!errBox) {
                    const card = document.getElementById('bpso-validation');
                    if (card) {
                        errBox = document.createElement('div');
                        errBox.id = 'bpsoReviewInlineError';
                        errBox.setAttribute('role', 'alert');
                        errBox.style.cssText = 'margin:10px 0;padding:10px 14px;border-radius:8px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:0.84rem;font-weight:700;';
                        const body = card.querySelector('.liso-compact-body');
                        if (body) body.prepend(errBox);
                    }
                }
                if (errBox) {
                    errBox.textContent = msg;
                    errBox.style.display = 'block';
                    errBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                window.agapNotify?.(msg, 'warning', 'BPSO Validation');
                targetEl?.focus?.();
            };
            const existingBpsoErr = document.getElementById('bpsoReviewInlineError');
            if (existingBpsoErr) existingBpsoErr.style.display = 'none';

            if (action === 'endorse') {
                if (window.__agapHasPendingBpsoRequest) {
                    showBpsoInlineError('Cannot record in blotter or forward to LISO while a BPSO notice or clarification request to the complainant is still pending response.');
                    return;
                }
                if (payload.concern_type !== 'Complaint') {
                    showBpsoInlineError('Classify this concern as Complaint (and save or select Complaint above) before forwarding it to LISO.', document.querySelector('input[name="bpso_concern_type"][value="Complaint"]'));
                    return;
                }
                if (!payload.identity_verified) {
                    showBpsoInlineError('Confirm complainant identity verification first.', idChk);
                    return;
                }
                if (!payload.details_verified) {
                    showBpsoInlineError('Confirm that the complaint details are sufficient first.', detChk);
                    return;
                }
                if (!payload.respondent_in_tumana) {
                    showBpsoInlineError('Confirm that the respondent is a Barangay Tumana resident before endorsing to LISO.', tumanaChk);
                    return;
                }
            } else if (action === 'classify' && !payload.concern_type) {
                showBpsoInlineError('Choose Complaint or Grievance before saving classification.', document.querySelector('input[name="bpso_concern_type"]'));
                return;
            } else if ((action === 'send_notice' || action === 'request_info') && window.__agapHasPendingBpsoRequest) {
                showBpsoInlineError('A notice or clarification request is already awaiting the complainant\'s response.');
                return;
            } else if (action === 'send_notice' && !payload.notice_message) {
                showBpsoInlineError('Choose or write a notice for the complainant.', noticeCustomEl);
                return;
            } else if (action === 'request_info' && !payload.request_message) {
                showBpsoInlineError('Enter a clarification message to send to the resident.', clarifyEl);
                return;
            } else if (action === 'reject' && !payload.rejection_reason) {
                showBpsoInlineError('Provide a clear reason explaining what is missing or why the complaint is rejected.', rejectEl);
                return;
            }

            window.__agapBpsoReviewSubmitting = true;
            const actionBtnIds = ['btnBpsoEndorseLiso', 'btnBpsoRequestInfo', 'btnBpsoSendNotice', 'btnBpsoClassify', 'btnBpsoReject'];
            const btnStates = actionBtnIds.map((id) => {
                const el = document.getElementById(id);
                return el ? { el, wasDisabled: el.disabled, text: el.textContent } : null;
            }).filter(Boolean);
            const activeBtn = document.getElementById(action === 'endorse' ? 'btnBpsoEndorseLiso'
                : (action === 'request_info' ? 'btnBpsoRequestInfo'
                : (action === 'send_notice' ? 'btnBpsoSendNotice'
                : (action === 'classify' ? 'btnBpsoClassify' : 'btnBpsoReject'))));
            btnStates.forEach(({ el }) => {
                el.disabled = true;
            });
            if (activeBtn) {
                activeBtn.textContent = 'Saving...';
            }
            try {
                const res = await fetch('../../../backend/api/complaints/bpso-review.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': window.agapCsrfToken || ''
                    },
                    body: JSON.stringify(payload)
                });
                if (res.status === 401 || res.status === 419) {
                    window.agapNotify?.('Your session has timed out. Please sign in again.', 'warning', 'Session Timed Out');
                    setTimeout(() => { window.location.assign('../auth/login.php?error=session_expired'); }, 700);
                    return;
                }
                const data = await res.json().catch(() => null);
                if (!res.ok || !data || !data.success) {
                    throw new Error(data?.message || 'Unable to save BPSO validation.');
                }
                window.agapNotify?.(data.message || 'BPSO validation saved.', 'success', 'BPSO Desk');
                if (action === 'classify') {
                    window.__agapBpsoReviewSubmitting = false;
                    btnStates.forEach(({ el, wasDisabled, text }) => {
                        el.disabled = wasDisabled;
                        if (el === activeBtn && text) el.textContent = text;
                    });
                    syncBpsoEndorseButtonState();
                    const badge = document.getElementById('bpsoClassifySavedNote');
                    if (badge) {
                        badge.textContent = `Saved as ${data.concern_type || payload.concern_type}`;
                        badge.style.display = 'inline-block';
                    }
                    return;
                }
                if (action === 'endorse' || action === 'reject') {
                    const targetUrl = window.__agapIsBpsoUser
                        ? `bpso-validation-details.php?id=${encodeURIComponent(complaintId)}`
                        : `complaint-details.php?id=${encodeURIComponent(complaintId)}&tab=overview`;
                    window.location.assign(targetUrl);
                    return;
                }
                window.location.assign(`complaint-details.php?id=${encodeURIComponent(complaintId)}&tab=overview#bpso-validation`);
            } catch (err) {
                window.__agapBpsoReviewSubmitting = false;
                btnStates.forEach(({ el, wasDisabled, text }) => {
                    el.disabled = wasDisabled;
                    if (el === activeBtn && text) el.textContent = text;
                });
                syncBpsoEndorseButtonState();
                showBpsoInlineError(err.message || 'Unable to process BPSO validation.');
            }
        }

        async function docketEligibleIntake(complaintId) {
            if (window.__agapDocketIntakeSubmitting) return;
            const currentFeeStatus = <?= json_encode((string) ($intakeScreeningMeta['filing_fee_status'] ?? 'Unpaid')) ?>;
            let orNumber = '';
            let feeAmount = <?= json_encode(number_format((float) ($sysSettings['formal_kp_filing_fee_amount'] ?? 100), 2, '.', '')) ?>;
            let waiverReason = '';
            let feeChoice = currentFeeStatus;
            if (currentFeeStatus === 'Unpaid') {
                const enteredOr = window.prompt(
                    `Step 5 Formal KP Form No. 7 Filing Fee (PHP ${feeAmount}):\nEnter Official Receipt (OR) Number — or type EXEMPT for indigency waiver:`,
                    ''
                );
                if (enteredOr === null) return;
                const cleanInput = enteredOr.trim();
                if (!cleanInput) {
                    window.agapNotify?.('Official Receipt (OR) Number or EXEMPT basis is required before formal docketing.', 'warning', 'Filing Fee Required');
                    return;
                }
                if (cleanInput.toUpperCase() === 'EXEMPT') {
                    const reason = window.prompt('Enter indigency / fee exemption basis (e.g., Barangay Indigency Certificate):', '');
                    if (reason === null || !reason.trim()) {
                        window.agapNotify?.('Exemption basis is required when waiving the filing fee.', 'warning', 'Filing Fee Required');
                        return;
                    }
                    feeChoice = 'Exempt / Indigent';
                    waiverReason = reason.trim();
                } else {
                    feeChoice = 'Paid';
                    orNumber = cleanInput;
                }
            } else if (!window.confirm('Create the formal KP case docket for this eligible intake?')) {
                return;
            }
            window.__agapDocketIntakeSubmitting = true;
            const activeBtn = window.event?.target?.closest?.('button') || document.querySelector('[onclick*="docketEligibleIntake"]');
            const originalText = activeBtn ? activeBtn.textContent : '';
            if (activeBtn) {
                activeBtn.disabled = true;
                activeBtn.textContent = 'Docketing...';
            }
            try {
                const form = new FormData();
                form.append('complaint_id', complaintId);
                form.append('enforce_filing_fee', '1');
                if (currentFeeStatus === 'Unpaid') {
                    form.append('filing_fee_status', feeChoice);
                    if (orNumber) form.append('filing_fee_or_number', orNumber);
                    if (feeAmount) form.append('filing_fee_amount', feeAmount);
                    if (waiverReason) form.append('filing_fee_waiver_reason', waiverReason);
                }
                const response = await fetch('../../../backend/api/complaints/docket.php', { method: 'POST', headers: { 'X-CSRF-Token': window.agapCsrfToken || '' }, body: form });
                const result = await response.json();
                if (!response.ok || !result.success) {
                    throw new Error(result.message || 'Unable to docket this intake.');
                }
                window.agapNotify?.(`Formal case ${result.case_number} created.`, 'success');
                window.location.reload();
            } catch (error) {
                window.__agapDocketIntakeSubmitting = false;
                if (activeBtn) {
                    activeBtn.disabled = false;
                    if (originalText) activeBtn.textContent = originalText;
                }
                window.agapNotify?.(error.message || 'Unable to docket this intake.', 'error');
            }
        }
        </script>

        <!-- Cross-Link Alert Banner (Module 5: Multi-Complaint Handling & Resident Linkage) -->
        <?php $hasConcurrent = !empty($concurrentDisputes['has_concurrent']); ?>
        <div id="crossLinkAlertBanner" class="cross-link-alert-banner" style="<?php echo $hasConcurrent ? 'display: flex;' : 'display: none;'; ?> align-items: center; justify-content: space-between; flex-wrap: wrap; background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px; padding: 10px 16px; margin-bottom: 14px; gap: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.03); max-width: 100%; box-sizing: border-box;">
            <div style="display: flex; align-items: center; gap: 10px; flex: 1 1 280px; min-width: 0;">
                <span style="color: #b45309; display: flex; align-items: center; flex-shrink: 0;">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
                </span>
                <div id="crossLinkBannerContent" style="font-size: 0.88rem; color: #92400e; line-height: 1.4; min-width: 0; overflow-wrap: anywhere;">
                    <?php if ($hasConcurrent): ?>
                        <?php 
                            $alerts = $concurrentDisputes['alerts'] ?? [];
                            if (count($alerts) === 1):
                                $a = $alerts[0];
                        ?>
                            <span><strong>Active Dispute Notice:</strong> <strong><?php echo htmlspecialchars($a['resident_name']); ?></strong> (<?php echo htmlspecialchars($a['current_role']); ?>) is currently an active party in <a href="<?php echo htmlspecialchars($a['view_url']); ?>" style="color: #92400e; font-weight: 700; text-decoration: underline;">Case #<?php echo htmlspecialchars(ltrim((string) $a['concurrent_display_number'], '#')); ?></a> (<?php echo htmlspecialchars($a['concurrent_status']); ?>).</span>
                        <?php else: ?>
                            <?php $pNames = implode(', ', array_unique(array_column($alerts, 'resident_name'))); ?>
                            <?php $pCount = count(array_unique(array_column($alerts, 'resident_name'))); $aCount = count($alerts); ?>
                            <span><strong>Concurrent Disputes Notice:</strong> Active <?php echo $pCount === 1 ? 'party' : 'parties'; ?> (<strong><?php echo htmlspecialchars($pNames); ?></strong>) <?php echo $pCount === 1 ? 'is' : 'are'; ?> involved in <strong><?php echo $aCount; ?> other active <?php echo $aCount === 1 ? 'case' : 'cases'; ?></strong>.</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <a href="case-timeline.php?id=<?php echo $complaintId; ?>" class="cross-link-action-link" style="font-size: 0.84rem; font-weight: 700; color: #b45309; text-decoration: none; white-space: nowrap; display: inline-flex; align-items: center; gap: 4px; padding: 5px 12px; background: #fef3c7; border-radius: 6px; border: 1px solid #fde68a;">
                <span>Cross-Case Timeline &rarr;</span>
            </a>
        </div>

        <!-- Unified Complaint Details Shell -->
        <div id="cdUnifiedShell" class="cd-unified-shell is-hydrating" aria-busy="true">
            <header class="cd-shell-header">
                <div class="cd-breadcrumb-row">
                    <nav class="cd-breadcrumb" aria-label="Breadcrumb">
                        <span><?= ($isBpsoUser || $isBpsoScreeningView) ? 'BPSO Desk &amp; Blotter' : 'Katarungang Pambarangay' ?></span>
                        <span>&rsaquo;</span>
                        <?php if ($isBpsoUser || $isBpsoScreeningView): ?>
                            <a href="bpso-validation-queue.php">BPSO Validation Queue</a>
                        <?php else: ?>
                            <a href="complaint-list.php">Complaints</a>
                        <?php endif; ?>
                        <span>&rsaquo;</span>
                        <span id="cdBreadcrumbCaseNum" class="cd-breadcrumb-current">Case #—</span>
                    </nav>
                    <span class="cd-office-pill">
                        <?= ($isBpsoUser || $isBpsoScreeningView) ? 'BPSO Desk &amp; Blotter Validation' : 'Tanggapan ng Lupong Tagapamayapa' ?>
                    </span>
                </div>

                <div class="cd-title-row">
                    <h1 id="cdPartiesHeadline" class="cd-parties-headline">Loading complaint...</h1>
                    <span id="complaintStatusBadge" class="case-stage-pill status-mediation">Loading...</span>
                    <span id="sophosHeroCaseNum" class="sophos-ref-pill">#—</span>
                    <span id="complaintNumber" style="display:none;">Case #—</span>
                </div>
                <p class="cd-subtitle"><?= ($isBpsoUser || $isBpsoScreeningView) ? 'BPSO preliminary blotter intake, complainant verification, and Tumana residency validation.' : 'Rekord, pagdinig, at mga pinoproceso sa ilalim ng Katarungang Pambarangay (R.A. 7160).' ?></p>

                <?php if (!$isBpsoScreeningView && !$isBpsoActionOnlyView): ?>
                <div class="cd-action-row">
                    <div class="cd-action-left">
                        <?php if (!$isLuponReadOnly): ?>
                            <a id="editComplaintBtn" href="complaint-edit.php?id=<?php echo $complaintId; ?>" class="cd-btn-soft">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                <span>Edit</span>
                            </a>
                            <?php if ($canFormallyDocket): ?>
                                <button type="button" id="cdPrimaryStageBtn" class="cd-btn-green" onclick="docketEligibleIntake(<?php echo $complaintId; ?>)">
                                    <span>+ Formal Docket</span>
                                </button>
                            <?php elseif (!$isUndocketedIntake): ?>
                                <button type="button" id="cdPrimaryStageBtn" class="cd-btn-soft" onclick="openEmbeddedScheduleModal('Mediation')">
                                    <span>Schedule Mediation</span>
                                </button>
                            <?php else: ?>
                                <button type="button" id="cdPrimaryStageBtn" class="cd-btn-green" onclick="switchCaseTab('tab-paanyaya')">
                                    <span>+ Paanyaya</span>
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php $showProofServiceAction = !$isBpsoUser && $roleId !== 2 && !in_array($complaintStatusVal, ['Rejected', 'Pending BPSO Review', 'Needs Clarification'], true) && $isBpsoEndorsed; ?>
                        <?php if ($showProofServiceAction): ?>
                            <a id="cdProofServiceLink" href="../gps/proof-service.php?complaint_id=<?php echo $complaintId; ?>" class="cd-btn-soft">
                                <span>Proof of Service</span>
                            </a>
                        <?php endif; ?>
                        <?php if (!$isLuponReadOnly): ?>
                            <button type="button" id="openPendingCloseBtn" class="cd-btn-rose" onclick="openPendingCloseModal()" title="Request complainant-verified Pending Close"<?php echo $canRequestPendingClose ? '' : ' style="display:none;"'; ?>>
                                <span>Request Pending Close</span>
                            </button>
                        <?php endif; ?>
                    </div>
                    <div class="cd-action-right">
                        <?php if ($roleId === 3 && $assignedLisoId > 0 && $assignedLisoId !== (int) $_SESSION['user_id']): ?>
                            <span style="color:#64748b; font-size:.78rem; font-weight:700;">Assigned to another LISO</span>
                        <?php endif; ?>
                        <?php if ($isLuponReadOnly): ?>
                            <span class="btn-case-status" id="statusTrackerButton" style="cursor:default; pointer-events:none; font-size:0.78rem; padding:6px 12px;">
                                <span id="statusDotIndicator" class="status-dot-indicator"></span>
                                <span id="statusTrackerButtonLabel">Status: Under Review</span>
                            </span>
                        <?php else: ?>
                            <button type="button" class="cd-btn-soft" id="statusTrackerButton" onclick="toggleStatusTracker()" title="Toggle case progression tracking">
                                <span id="statusDotIndicator" class="status-dot-indicator"></span>
                                <span id="statusTrackerButtonLabel">Status: In Progress</span>
                                <span id="statusToggleArrow" class="dropdown-arrow">▼</span>
                            </button>
                            <button type="button" id="openRoutingOverrideBtn" class="cd-btn-soft" onclick="openRoutingOverrideModal()" title="Review or override automated receiving queue">
                                <span>Queue / Routing</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </header>

            <!-- Collapsible 4-Step Horizontal Workflow Bar -->
            <?php if (!$isBpsoScreeningView && !$isBpsoActionOnlyView): ?>
            <div class="cd-workflow-section">
                <div class="cd-workflow-header">
                    <span class="cd-workflow-kicker">CASE WORKFLOW PROGRESS</span>
                    <button type="button" id="cdWorkflowToggleBtn" class="cd-workflow-toggle-btn" onclick="toggleWorkflowStepper()" aria-expanded="true" aria-controls="cdStageStepperWrap">
                        Hide Workflow
                    </button>
                </div>
                <div id="cdStageStepperWrap">
                    <div class="cd-stage-stepper" aria-label="Case Progression">
                        <button type="button" id="cdStep1" class="cd-step-item is-done" onclick="switchCaseTab('tab-overview')">
                            <span class="cd-step-badge" id="cdStepNum1">✓</span>
                            <span style="min-width:0;">
                                <span class="cd-step-title">1. Paghain (Intake)</span>
                                <span class="cd-step-sub" id="cdStepSub1">Online / LISO Approved</span>
                            </span>
                        </button>
                        <span class="cd-step-chevron" aria-hidden="true">&rsaquo;</span>
                        <button type="button" id="cdStep2" class="cd-step-item is-active" onclick="switchCaseTab('tab-paanyaya')">
                            <span class="cd-step-badge" id="cdStepNum2">2</span>
                            <span style="min-width:0;">
                                <span class="cd-step-title">2. Paanyaya sa Magkabilang Panig</span>
                                <span class="cd-step-sub" id="cdStepSub2">Prep / Delivery</span>
                            </span>
                        </button>
                        <span class="cd-step-chevron" aria-hidden="true">&rsaquo;</span>
                        <button type="button" id="cdStep3" class="cd-step-item is-pending" onclick="switchCaseTab('tab-mediation')">
                            <span class="cd-step-badge" id="cdStepNum3">3</span>
                            <span style="min-width:0;">
                                <span class="cd-step-title">3. Pamamagitan (PB Mediation)</span>
                                <span class="cd-step-sub" id="cdStepSub3">15-Day Period</span>
                            </span>
                        </button>
                        <span class="cd-step-chevron" aria-hidden="true">&rsaquo;</span>
                        <button type="button" id="cdStep4" class="cd-step-item is-pending" onclick="switchCaseTab('tab-conciliation')">
                            <span class="cd-step-badge" id="cdStepNum4">4</span>
                            <span style="min-width:0;">
                                <span class="cd-step-title">4. Konsilyasyon / Pangkat</span>
                                <span class="cd-step-sub" id="cdStepSub4">3-Member Lupon Council</span>
                            </span>
                        </button>
                    </div>
                </div>
            </div>
            <?php endif; ?>

        <!-- Horizontal Tabs Navigation Bar -->
        <nav class="case-tabs-nav" aria-label="Case Sections" <?php echo ($isBpsoScreeningView || $isBpsoActionOnlyView || ($isLuponReadOnly && $isUndocketedIntake && !$preparation)) ? 'style="display: none;"' : ''; ?>>
            <button type="button" class="case-tab-item <?php echo $activeTab === 'tab-overview' ? 'active' : ''; ?>" data-tab="tab-overview" onclick="switchCaseTab('tab-overview')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polygon points="16.24 7.76 14.12 14.12 7.76 16.24 9.88 9.88 16.24 7.76"></polygon></svg>
                <span>Overview &amp; Workflow</span>
            </button>
            <?php if ($preparation || $preparationFlash || $usesPaanyayaPreparation || !$isLuponReadOnly): ?>
            <button type="button" class="case-tab-item <?php echo $activeTab === 'tab-paanyaya' ? 'active' : ''; ?>" data-tab="tab-paanyaya" id="navTabPaanyayaLink" onclick="switchCaseTab('tab-paanyaya')">
                <span>🤝 Paanyaya</span>
            </button>
            <?php endif; ?>
            <button type="button" class="case-tab-item <?php echo $activeTab === 'tab-mediation' ? 'active' : ''; ?>" data-tab="tab-mediation" onclick="switchCaseTab('tab-mediation')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                <span>Mediation</span>
                <span class="case-tab-lock-icon" id="tabLockMediation" style="display: none;" title="Locked stage">🔒</span>
            </button>
            <button type="button" class="case-tab-item <?php echo $activeTab === 'tab-conciliation' ? 'active' : ''; ?>" data-tab="tab-conciliation" onclick="switchCaseTab('tab-conciliation')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 16v1a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2h11a2 2 0 0 1 2 2v1"></path><path d="M18 8h4a2 2 0 0 1 2 2v7a2 2 0 0 1-2 2h-4"></path><circle cx="8" cy="12" r="2"></circle><circle cx="18" cy="13" r="1.5"></circle></svg>
                <span>Conciliation</span>
                <span class="case-tab-lock-icon" id="tabLockConciliation" style="display: none;" title="Locked stage">🔒</span>
            </button>
            <button type="button" class="case-tab-item <?php echo $activeTab === 'tab-arbitration' ? 'active' : ''; ?>" data-tab="tab-arbitration" id="caseTabItemOutcomes" onclick="switchCaseTab('tab-arbitration')">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20"></path><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
                <span id="tabOutcomesLabel">Outcome</span>
                <span class="case-tab-count" id="cdOutcomesBadge">PENDING</span>
                <span class="case-tab-lock-icon" id="tabLockArbitration" style="display: none;" title="Locked stage">🔒</span>
            </button>
        </nav>

        <div class="cd-tab-content-area">

        <!-- Collapsible Case Status / Progression Section -->
        <div id="statusTrackerSection" class="status-tracker-section" style="display: none; margin: 0 0 24px;">
            <div class="status-tracker-card">
                <div class="status-tracker-card-header">
                    <div class="status-tracker-header-left">
                        <div class="status-tracker-title-wrap">
                            <span class="status-tracker-icon">
                                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                            </span>
                            <h2>Complaint Status &amp; Progression</h2>
                        </div>
                        <span id="trackerCurrentStageBadge" class="status-pill status-filed">Loading...</span>
                    </div>
                    <button type="button" class="btn-collapse-toggle" onclick="toggleStatusTracker()" title="Collapse case status section" aria-label="Collapse case status section">
                        <span id="trackerCollapseIcon">▲</span>
                    </button>
                </div>

                <div class="status-tracker-body">
                    <!-- Horizontal Progress Tracker Stepper -->
                    <div class="status-stepper-scroll">
                        <div id="statusStepperTrack" class="status-stepper-track">
                            <div class="stepper-loading">Loading case progression…</div>
                        </div>
                    </div>

                    <!-- Current Stage Context Banner -->
                    <div id="statusStageHighlights" class="status-stage-highlights" style="display:none;">
                        <div class="highlight-info-box">
                            <div class="highlight-icon" id="highlightIcon">ℹ</div>
                            <div class="highlight-text">
                                <strong id="highlightStageName">Current Stage: —</strong>
                                <p id="highlightStageDetails" style="margin: 2px 0 0; color: #475569; font-size: 0.88rem;">—</p>
                            </div>
                        </div>
                    </div>

                    <!-- Expandable Case Event History -->
                    <div class="status-history-drawer">
                        <button type="button" class="btn-history-toggle" onclick="toggleCaseHistoryDrawer()">
                            <span id="historyDrawerIcon">▶</span>
                            <span>View Recorded Events &amp; Case History (<span id="historyEventCount">0</span>)</span>
                        </button>
                        <div id="caseHistoryContent" class="case-history-content" style="display: none;">
                            <div id="caseHistoryTimeline" class="case-history-timeline">
                                <p style="color:#64748b; font-size:0.85rem; margin:0;">Loading case events…</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- ===================================================================
             TAB PANE 1: CASE FOLDER (Default Active Tab)
             =================================================================== -->
        <div id="tab-overview" class="case-tab-pane <?php echo $activeTab === 'tab-overview' ? 'active' : ''; ?>">

            <!-- 6-Column Metadata Strip (Overview Tab) -->
            <?php if (!$isBpsoScreeningView && !$isBpsoActionOnlyView): ?>
            <div class="cd-meta-strip cd-meta-strip-card">
                <div class="cd-meta-cell">
                    <span class="cd-meta-label">DISPUTE TYPE</span>
                    <span id="infoCategory" class="cd-meta-val">—</span>
                </div>
                <div class="cd-meta-cell">
                    <span class="cd-meta-label">DATE FILED</span>
                    <span id="infoDateFiled" class="cd-meta-val">—</span>
                </div>
                <div class="cd-meta-cell">
                    <span class="cd-meta-label">FILING CHANNEL</span>
                    <span id="sophosInfoOrigin" class="cd-meta-val">—</span>
                </div>
                <div class="cd-meta-cell">
                    <span class="cd-meta-label">INCIDENT DATE</span>
                    <span id="infoIncidentDate" class="cd-meta-val">—</span>
                </div>
                <div class="cd-meta-cell">
                    <span class="cd-meta-label">LOCATION</span>
                    <span id="locationAddressText" class="cd-meta-val">—</span>
                </div>
                <div class="cd-meta-cell">
                    <span class="cd-meta-label">NEXT STEP</span>
                    <?php if ($isBpsoUser): ?>
                        <span class="cd-meta-val" id="cdNextStepLink"><?php echo htmlspecialchars($bpsoStatusVal === 'Endorsed to LISO' ? 'LISO Jurisdiction Screening' : ($bpsoStatusVal === 'Rejected' ? 'Returned to Complainant' : 'BPSO Blotter Validation'), ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php elseif (in_array($complaintStatusVal, ['Rejected', 'Referred', 'Dismissed', 'Closed'], true) || !$isBpsoEndorsed): ?>
                        <span class="cd-meta-val" id="cdNextStepLink"><?php echo htmlspecialchars($complaintStatusVal ?: $bpsoStatusVal, ENT_QUOTES, 'UTF-8'); ?></span>
                    <?php else: ?>
                        <a id="cdNextStepLink" href="javascript:void(0)" onclick="switchCaseTab('tab-paanyaya')" class="cd-meta-link">Paghahatid ng Paanyaya</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- Celebratory Statutory Countdown Completion Alert Banner -->
            <div id="statutoryTransmittalAlertBanner" style="display: none; margin-bottom: 16px; background: #ecfdf5; border: 1px solid #6ee7b7; border-left: 5px solid #10b981; border-radius: 8px; padding: 14px 18px; color: #065f46; font-size: 0.9rem; align-items: center; justify-content: space-between; gap: 12px; box-shadow: 0 1px 3px rgba(0,0,0,0.05);">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <span style="font-size: 1.4rem; line-height: 1;">ℹ️</span>
                    <div>
                        <strong style="display: block; font-size: 0.95rem; color: #064e3b; margin-bottom: 2px;">
                            10-Working-Day Statutory Period Completed: Court Transmittal Letter is now ready to print.
                        </strong>
                        <span style="font-size: 0.82rem; color: #047857;">
                            The mandatory repudiation window under RA 7160 Sec. 416 has elapsed. You may now print and transmit the official endorsement to the Metropolitan Trial Court (MTCC Marikina City).
                        </span>
                    </div>
                </div>
                <div style="display: flex; gap: 8px; flex-shrink: 0;">
                    <button type="button" class="btn-create" onclick="openPrintTransmittalLetter()" style="background: #059669; font-size: 0.82rem; padding: 7px 14px; display: inline-flex; align-items: center; gap: 5px; cursor: pointer; color: #fff;">
                        🖨️ Print Transmittal Letter
                    </button>
                </div>
            </div>

            <?php if ($informationRequests && !$isBpsoScreeningView && !$isBpsoActionOnlyView): ?>
                <section id="intake-request-history" class="sophos-card paanyaya-preparation" aria-labelledby="intake-request-history-title">
                    <h2 id="intake-request-history-title">Information request history</h2>
                    <ol class="paanyaya-prep-list">
                        <?php foreach ($informationRequests as $informationRequest): ?>
                            <li>
                                <div>
                                    <strong>Request sent</strong> · <?= htmlspecialchars($informationRequest['requested_at']) ?>
                                    <p><?= nl2br(htmlspecialchars($informationRequest['request_message'])) ?></p>
                                    <?php if ($informationRequest['responded_at']): ?>
                                        <strong>Resident replied</strong> · <?= htmlspecialchars($informationRequest['responded_at']) ?>
                                        <p><?= nl2br(htmlspecialchars($informationRequest['response_message'])) ?></p>
                                    <?php else: ?>
                                        <p>Awaiting resident reply</p>
                                    <?php endif; ?>
                                </div>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                </section>
            <?php endif; ?>

            <?php
                require_once __DIR__ . '/../../../backend/services/BpsoIntakeService.php';
                require_once __DIR__ . '/../../../backend/services/IntakeNoticeFormatter.php';
                require_once __DIR__ . '/../../../backend/services/LisoDutyService.php';
                $bpsoFormalRejectTemplate = IntakeNoticeFormatter::formatInsufficientInfoNotice()['combined'];
                $bpsoParties = [];
                try {
                    $bpStmt = $preparationDb->prepare(
                        "SELECT cp.party_type, r.first_name, r.middle_name, r.last_name, r.contact_no,
                                r.address, r.purok, r.is_tenant, r.residency_verified
                         FROM complaint_parties cp
                         INNER JOIN residents r ON r.resident_id = cp.resident_id
                         WHERE cp.complaint_id = ? AND cp.party_type IN ('Complainant', 'Respondent')"
                    );
                    $bpStmt->execute([$complaintId]);
                    $bpsoParties = PiiCryptoService::decryptPayload($bpStmt->fetchAll(PDO::FETCH_ASSOC));
                } catch (Throwable) {
                    $bpsoParties = [];
                }
                $bpsoFullName = static function (array $p): string {
                    $ln = trim((string) ($p['last_name'] ?? ''));
                    return trim(implode(' ', array_filter([
                        $p['first_name'] ?? '',
                        $p['middle_name'] ?? '',
                        $ln !== '-' ? $ln : '',
                    ])));
                };
                $bpsoTumanaHint = false;
                $bpsoCompVerified = false;
                $bpsoComplainant = [];
                $bpsoRespondent = [];
                $bpsoComplainantNamesList = [];
                $bpsoRespondentNamesList = [];
                $bpsoRespondentAddrList = [];
                foreach ($bpsoParties as $bp) {
                    $bpName = $bpsoFullName($bp);
                    if (strcasecmp((string) ($bp['party_type'] ?? ''), 'Respondent') === 0) {
                        if (!$bpsoRespondent) $bpsoRespondent = $bp;
                        if ($bpName !== '') $bpsoRespondentNamesList[] = $bpName;
                        $rAddr = trim(implode(', ', array_filter([$bp['address'] ?? '', $bp['purok'] ?? ''])));
                        if ($rAddr !== '') $bpsoRespondentAddrList[] = $rAddr;
                        if (BpsoIntakeService::looksLikeTumanaAddress('Tumana', $bp['purok'] ?? null, $bp['address'] ?? null, (int) ($bp['is_tenant'] ?? 0))) {
                            $bpsoTumanaHint = true;
                        }
                    } elseif (strcasecmp((string) ($bp['party_type'] ?? ''), 'Complainant') === 0) {
                        if (!empty($bp['residency_verified'])) {
                            $bpsoCompVerified = true;
                        }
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
                if (!empty($intakeScreeningMeta['incident_time'])) $bpsoIncidentDateTime .= ' ' . substr((string) $intakeScreeningMeta['incident_time'], 0, 5);

                $bpsoActiveLisos = [];
                if ($isBpsoScreeningView) {
                    try {
                        $bpsoActiveLisos = (new LisoDutyService())->activeMembers();
                    } catch (Throwable) {
                        $bpsoActiveLisos = [];
                    }
                }
            ?>

            <?php if ($isBpsoScreeningView): ?>
                <?php
                    $bpsoTumanaChecked = $bpsoTumanaHint || !empty($intakeScreeningMeta['bpso_respondent_in_tumana']);
                    $bpsoIdentityChecked = $bpsoCompVerified || !empty($intakeScreeningMeta['bpso_identity_verified']);
                    $bpsoEndorseInitiallyDisabled = $hasPendingBpsoRequest
                        || (($intakeScreeningMeta['concern_type'] ?? '') !== 'Complaint')
                        || !$bpsoIdentityChecked
                        || !$bpsoTumanaChecked;
                    $bpsoAdditionalDetails = trim((string) ($intakeScreeningMeta['additional_details'] ?? ''));
                ?>
                <style>
                    .bpso-review-top { align-items:center; display:flex; justify-content:space-between; margin:0 0 14px; gap:10px; flex-wrap:wrap; }
                    .bpso-review-back { border:1px solid #cbd5e1; border-radius:8px; color:#334155; font-size:.8rem; font-weight:700; padding:7px 11px; text-decoration:none; background:#fff; }
                    .bpso-review-back:hover { background:#f8fafc; }
                    .bpso-review-case { border-bottom:1px solid #e2e8f0; padding-bottom:15px; }
                    .bpso-review-case-line { align-items:center; display:flex; flex-wrap:wrap; gap:8px; justify-content:space-between; }
                    .bpso-review-badge { background:#0f172a; border-radius:5px; color:#fff; font-size:.68rem; font-weight:800; padding:4px 7px; }
                    .bpso-review-status { border:1px solid #2563eb; border-radius:999px; color:#1d4ed8; font-size:.72rem; font-weight:700; padding:4px 10px; }
                    .bpso-review-party { color:#0f172a; font-size:1rem; margin:8px 0 3px; }
                    .bpso-review-meta { color:#64748b; font-size:.76rem; }
                    .bpso-review-summary { display:grid; gap:12px; grid-template-columns:repeat(4,minmax(0,1fr)); margin:18px 0 12px; }
                    .bpso-review-summary-card,.bpso-review-narrative { background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:12px; }
                    .bpso-review-summary-card span,.bpso-review-narrative span { color:#64748b; display:block; font-size:.7rem; margin-bottom:5px; }
                    .bpso-review-summary-card strong,.bpso-review-narrative strong { color:#0f172a; font-size:.82rem; }
                    .bpso-review-narrative { margin-bottom:18px; }
                    .bpso-review-control-card { background:#f8fafc; border:1px solid #e2e8f0; border-radius:9px; margin-bottom:14px; padding:14px; }
                    .bpso-review-actions { display:flex; justify-content:flex-end; margin-top:10px; }
                    .bpso-concern-toggle { display:grid; gap:8px; grid-template-columns:1fr 1fr; }
                    .bpso-concern-toggle label { background:#fff; border:1px solid #cbd5e1; border-radius:8px; cursor:pointer; padding:10px; }
                    .bpso-concern-toggle label:has(input:checked) { border-color:#1b6553; box-shadow:0 0 0 2px rgba(27,101,83,.12); }
                    .bpso-pending-lock-banner { background:#fffbeb; border:1.5px solid #f59e0b; border-radius:10px; color:#92400e; font-size:0.84rem; margin-bottom:14px; padding:12px 14px; }
                    @media(max-width:900px){.bpso-review-summary{grid-template-columns:1fr 1fr}.bpso-concern-toggle{grid-template-columns:1fr}}
                    @media(max-width:540px){.bpso-review-summary{grid-template-columns:1fr}}
                </style>
                <div class="bpso-review-top">
                    <a class="bpso-review-back" href="bpso-validation-queue.php">&larr; Back to BPSO Validation Queue</a>
                    <strong style="font-size:.8rem;color:#64748b;">BPSO Review and Blotter Screening</strong>
                </div>
                <section id="bpso-validation" class="liso-compact-card" style="margin-bottom:18px;" aria-labelledby="bpso-validation-title">
                    <div class="bpso-review-case">
                        <div class="bpso-review-case-line">
                            <div><span style="font-family:monospace;font-size:.74rem;"><?= htmlspecialchars((string) ($intakeScreeningMeta['intake_reference'] ?: ('CMP-' . $complaintId)), ENT_QUOTES, 'UTF-8') ?></span> <span class="bpso-review-badge"><?= (($intakeScreeningMeta['intake_source'] ?? 'Online') === 'Online') ? 'ONLINE GRIEVANCE SUBMISSION' : 'WALK-IN SUBMISSION' ?></span></div>
                            <span class="bpso-review-status"><?= htmlspecialchars($bpsoStatusVal, ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <h2 id="bpso-validation-title" class="bpso-review-party"><?= htmlspecialchars($bpsoComplainantName, ENT_QUOTES, 'UTF-8') ?><?= !empty($intakeScreeningMeta['submitted_by']) ? ' · Registered Resident' : ' · Unverified / Identity Withheld' ?></h2>
                        <div class="bpso-review-meta"><?= htmlspecialchars((string) ($bpsoComplainant['contact_no'] ?? 'No mobile number'), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($bpsoComplainantAddress, ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) ($intakeScreeningMeta['created_at'] ?? 'now'))), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="bpso-review-summary">
                        <div class="bpso-review-summary-card"><span>Respondent Name(s)</span><strong><?= htmlspecialchars($bpsoRespondentName, ENT_QUOTES, 'UTF-8') ?></strong></div>
                        <div class="bpso-review-summary-card"><span>Respondent Address</span><strong><?= htmlspecialchars($bpsoRespondentAddress, ENT_QUOTES, 'UTF-8') ?></strong></div>
                        <div class="bpso-review-summary-card"><span>Place of Incident</span><strong><?= htmlspecialchars($bpsoPlace, ENT_QUOTES, 'UTF-8') ?></strong></div>
                        <div class="bpso-review-summary-card"><span>Date &amp; Time of Incident</span><strong><?= htmlspecialchars($bpsoIncidentDateTime ?: 'Not provided', ENT_QUOTES, 'UTF-8') ?></strong></div>
                    </div>
                    <div class="bpso-review-narrative">
                        <span>Narrative</span>
                        <strong><?= nl2br(htmlspecialchars((string) ($intakeScreeningMeta['narrative'] ?? 'No narrative provided'), ENT_QUOTES, 'UTF-8')) ?></strong>
                        <?php if ($bpsoAdditionalDetails !== ''): ?>
                            <div style="margin-top:10px;padding-top:8px;border-top:1px dashed #cbd5e1;font-size:0.8rem;color:#334155;">
                                <strong>Additional Details:</strong> <?= nl2br(htmlspecialchars($bpsoAdditionalDetails, ENT_QUOTES, 'UTF-8')) ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="liso-compact-body">
                        <div class="liso-compact-meta-bar">
                            <div class="liso-compact-meta-items">
                                <span>Complainant Tier: <strong><?= $bpsoCompVerified ? 'Verified Resident' : 'Unverified / Pending Verification' ?></strong></span>
                                <span>&middot;</span>
                                <span>Respondent Residency: <strong><?= $bpsoTumanaHint ? 'Tumana Address Detected' : 'Verify Address' ?></strong></span>
                            </div>
                        </div>

                        <?php if ($hasPendingBpsoRequest): ?>
                            <div id="bpsoPendingRequestLockBanner" class="bpso-pending-lock-banner" role="status">
                                <strong>Pending Complainant Response:</strong>
                                A BPSO notice or clarification request has been sent to the complainant and has not yet been fulfilled.
                                <strong>Record in Blotter and Forward to LISO</strong> is locked until the complainant replies.
                                <?php if ($pendingBpsoRequest): ?>
                                    <div style="margin-top:6px;padding:8px 10px;background:#ffffff;border:1px solid #fde68a;border-radius:6px;color:#78350f;">
                                        <div style="font-size:0.74rem;color:#92400e;">Sent <?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) $pendingBpsoRequest['requested_at'])), ENT_QUOTES, 'UTF-8') ?></div>
                                        <div><?= nl2br(htmlspecialchars((string) $pendingBpsoRequest['request_message'], ENT_QUOTES, 'UTF-8')) ?></div>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php elseif ($informationRequests): ?>
                            <details style="margin-bottom:10px;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;">
                                <summary style="font-size:0.8rem;font-weight:700;color:#334155;cursor:pointer;">BPSO Notice &amp; Clarification History (<?= count($informationRequests) ?>)</summary>
                                <div style="display:grid;gap:8px;margin-top:8px;">
                                    <?php foreach ($informationRequests as $informationRequest): ?>
                                        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:6px;padding:8px 10px;font-size:0.8rem;">
                                            <div style="color:#64748b;font-size:0.72rem;">Request sent · <?= htmlspecialchars($informationRequest['requested_at'], ENT_QUOTES, 'UTF-8') ?></div>
                                            <div><?= nl2br(htmlspecialchars($informationRequest['request_message'], ENT_QUOTES, 'UTF-8')) ?></div>
                                            <?php if ($informationRequest['responded_at']): ?>
                                                <div style="margin-top:6px;padding-top:6px;border-top:1px dashed #e2e8f0;color:#065f46;">
                                                    <strong>Complainant replied · <?= htmlspecialchars($informationRequest['responded_at'], ENT_QUOTES, 'UTF-8') ?></strong>
                                                    <div><?= nl2br(htmlspecialchars((string) ($informationRequest['response_message'] ?? ''), ENT_QUOTES, 'UTF-8')) ?></div>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </details>
                        <?php endif; ?>

                        <?php if ($bpsoStatusVal === 'Rejected' && !empty($intakeScreeningMeta['bpso_rejection_reason'])): ?>
                            <div style="padding:10px 12px; border-radius:8px; background:#fff1f2; border:1px solid #fecdd3; color:#9f1239; font-size:0.84rem;">
                                <strong>Previously Returned by BPSO:</strong> <?= htmlspecialchars((string) $intakeScreeningMeta['bpso_rejection_reason'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>

                        <div class="bpso-review-control-card">
                            <label class="liso-compact-field-label" style="display:block;margin-bottom:8px;">Concern Type (Complaint vs. Grievance)</label>
                            <div class="bpso-concern-toggle">
                                <label><input type="radio" name="bpso_concern_type" value="Complaint" <?= ($intakeScreeningMeta['concern_type'] ?? '') === 'Complaint' ? 'checked' : '' ?>> <strong>Complaint</strong><small style="display:block;color:#64748b;margin:4px 0 0 21px;">Formal KP concern that may qualify for LISO screening.</small></label>
                                <label><input type="radio" name="bpso_concern_type" value="Grievance" <?= ($intakeScreeningMeta['concern_type'] ?? '') === 'Grievance' ? 'checked' : '' ?>> <strong>Grievance</strong><small style="display:block;color:#64748b;margin:4px 0 0 21px;">General concern retained in the BPSO grievance queue.</small></label>
                            </div>
                            <div class="bpso-review-actions" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;"><button type="button" id="btnBpsoClassify" class="cd-btn-soft" onclick="submitBpsoReview(<?= $complaintId ?>, 'classify')">Save Concern Classification</button><span id="bpsoClassifySavedNote" style="display:none;font-size:0.78rem;font-weight:700;color:#0f766e;"></span></div>
                        </div>

                        <?php if ($hasResidentAccount): ?>
                        <div class="bpso-review-control-card">
                            <label for="bpsoNoticePreset" class="liso-compact-field-label" style="display:block;margin-bottom:6px;">Send Notice to Complainant (Updates Blotter Status)</label>
                            <select id="bpsoNoticePreset" class="liso-compact-select" <?= $hasPendingBpsoRequest ? 'disabled' : '' ?>>
                                <option value="Please visit the BPSO desk with your Complaint Reference Number to confirm your complaint.">Please visit the BPSO desk with your Complaint Reference Number to confirm your complaint.</option>
                                <option value="Please update the respondent address and incident details in your Resident Portal.">Please update the respondent address and incident details in your Resident Portal.</option>
                                <option value="custom">Write a custom notice...</option>
                            </select>
                            <textarea id="bpsoNoticeCustom" class="liso-compact-textarea" rows="2" maxlength="2000" placeholder="Custom notice to the complainant..." hidden style="margin-top:8px;" <?= $hasPendingBpsoRequest ? 'disabled' : '' ?>></textarea>
                            <small style="display:block;color:#64748b;margin-top:6px;">
                                <?= $hasPendingBpsoRequest ? 'Waiting for the complainant to reply to the active notice before another notice can be sent.' : 'The resident sees this message in the Resident Portal, and the blotter status updates automatically.' ?>
                            </small>
                            <div class="bpso-review-actions"><button type="button" id="btnBpsoSendNotice" class="cd-btn-soft" <?= $hasPendingBpsoRequest ? 'disabled' : '' ?> onclick="submitBpsoReview(<?= $complaintId ?>, 'send_notice')">Send Notice &amp; Update Blotter Status</button></div>
                        </div>
                        <?php endif; ?>

                        <h3 style="font-size:.9rem;margin:5px 0 4px;">Record in Blotter and Forward to LISO</h3>
                        <p style="font-size:.78rem;color:#64748b;margin:0 0 10px;">BPSO screens the submission online. LISO will meet the complainant in person at the Barangay Hall.</p>

                        <div style="display:grid; gap:8px; padding:10px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px;">
                            <label style="display:flex; align-items:flex-start; gap:8px; font-size:0.84rem; color:#0f172a; cursor:pointer; margin:0;">
                                <input type="checkbox" id="bpsoIdentityVerifiedCheck" <?= $bpsoIdentityChecked ? 'checked' : '' ?> style="margin-top:2px; accent-color:#0f766e;">
                                <span>Complainant registered account, mobile #, and address reviewed online</span>
                            </label>
                            <label style="display:flex; align-items:flex-start; gap:8px; font-size:0.84rem; color:#0f172a; cursor:pointer; margin:0;">
                                <input type="checkbox" id="bpsoDetailsVerifiedCheck" checked style="margin-top:2px; accent-color:#0f766e;">
                                <span>Respondent information, place, date/time, and narrative are complete</span>
                            </label>
                            <label style="display:flex; align-items:flex-start; gap:8px; font-size:0.84rem; color:#0f172a; cursor:pointer; margin:0;">
                                <input type="checkbox" id="bpsoRespondentTumanaCheck" <?= $bpsoTumanaChecked ? 'checked' : '' ?> style="margin-top:2px; accent-color:#0f766e;">
                                <span>Respondent resides in Barangay Tumana (KP venue confirmed)</span>
                            </label>
                        </div>

                        <input type="hidden" id="bpsoBlotterNoInput" value="<?= htmlspecialchars((string) ($intakeScreeningMeta['bpso_blotter_no'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                        <div>
                            <label for="bpsoAssignLisoId" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Endorse to On-Duty LISO (Optional)</label>
                            <select id="bpsoAssignLisoId" class="liso-compact-select">
                                <option value="">Any Available On-Duty LISO (Queue)</option>
                                <?php foreach ($bpsoActiveLisos as $al): ?>
                                    <option value="<?= (int) $al['user_id'] ?>">
                                        <?= htmlspecialchars(trim(($al['first_name'] ?? '') . ' ' . ($al['last_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?> (On Duty)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (empty($bpsoActiveLisos)): ?>
                                <small style="display:block;color:#64748b;margin-top:4px;font-size:0.72rem;">No LISO officer is currently clocked in today; forwarding places the record in the LISO queue.</small>
                            <?php endif; ?>
                        </div>

                        <div>
                            <label for="bpsoPrivateNotesInput" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Private BPSO Staff Notes (Internal Only)</label>
                            <textarea id="bpsoPrivateNotesInput" class="liso-compact-textarea" rows="2" maxlength="2000" placeholder="Internal BPSO remarks (never shown to resident)..."><?= htmlspecialchars((string) ($intakeScreeningMeta['bpso_private_notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
                        </div>

                        <button type="button" id="btnBpsoEndorseLiso" class="liso-compact-submit-btn" style="background:#0f766e;" <?= $bpsoEndorseInitiallyDisabled ? 'disabled' : '' ?> onclick="submitBpsoReview(<?php echo $complaintId; ?>, 'endorse')">
                            <span>Record in Blotter and Forward to LISO &rarr;</span>
                        </button>
                        <small id="bpsoEndorseGuardNote" style="display:none;color:#b45309;font-size:0.76rem;font-weight:700;margin-top:4px;"></small>

                        <details style="margin-top:2px;">
                            <summary style="font-size:0.78rem; color:#64748b; font-weight:700; cursor:pointer;">Other BPSO Actions (Request Online Clarification / Reject with Walk-in Notice)</summary>
                            <div style="margin-top:10px; padding:12px; border-radius:8px; background:#f8fafc; border:1px solid #e2e8f0; display:grid; gap:10px;">
                                <?php if ($hasResidentAccount): ?>
                                    <div>
                                        <label for="bpsoClarifyMessage" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Clarification Message to Resident Portal</label>
                                        <textarea id="bpsoClarifyMessage" class="liso-compact-textarea" rows="2" maxlength="2000" placeholder="Ask the complainant for missing details or ID verification..." <?= $hasPendingBpsoRequest ? 'disabled' : '' ?>></textarea>
                                        <div style="margin-top:6px; text-align:right;">
                                            <button type="button" id="btnBpsoRequestInfo" class="cd-btn-soft" <?= $hasPendingBpsoRequest ? 'disabled' : '' ?> onclick="submitBpsoReview(<?php echo $complaintId; ?>, 'request_info')">Request Clarification (Online)</button>
                                        </div>
                                    </div>
                                <?php endif; ?>
                                <div style="border-top:1px dashed #cbd5e1; padding-top:10px;">
                                    <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:5px;">
                                        <label for="bpsoRejectionReason" class="liso-compact-field-label" style="margin:0;">Rejection Reason (Shown to complainant with walk-in desk guidance)</label>
                                        <button type="button" class="cd-btn-soft" style="padding:3px 9px; font-size:0.74rem;" onclick='document.getElementById("bpsoRejectionReason").value = <?= json_encode($bpsoFormalRejectTemplate, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'>Insert Formal Incomplete-Info Notice</button>
                                    </div>
                                    <textarea id="bpsoRejectionReason" class="liso-compact-textarea" rows="3" maxlength="2000" placeholder="e.g., Narrative lacks respondent address/identity or respondent resides outside Barangay Tumana..."></textarea>
                                    <div style="margin-top:6px; text-align:right;">
                                        <button type="button" id="btnBpsoReject" class="cd-btn-rose" onclick="submitBpsoReview(<?php echo $complaintId; ?>, 'reject')">Reject &amp; Advise Walk-in</button>
                                    </div>
                                </div>
                            </div>
                        </details>
                    </div>
                </section>
            <?php elseif ($isBpsoActionOnlyView): ?>
                <?php include __DIR__ . '/partials/bpso-action-summary.php'; ?>
            <?php elseif ($isBpsoEndorsed && (!empty($intakeScreeningMeta['bpso_blotter_no']) || !empty($intakeScreeningMeta['bpso_reviewed_at']) || !empty($intakeScreeningMeta['bpso_private_notes']))): ?>
                <div class="sophos-card" style="margin-bottom:16px; border:1px solid #99f6e4; background:#f0fdfa; padding:12px 16px; display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px;">
                    <div>
                        <strong style="font-size:0.88rem; color:#115e59; display:block;">
                            <?php echo !empty($intakeScreeningMeta['bpso_blotter_no'])
                                ? 'BPSO Blotter Logged &amp; Endorsed to LISO'
                                : 'Walk-In Intake Validated &amp; Endorsed to LISO'; ?>
                            <?php if (!empty($intakeScreeningMeta['bpso_blotter_no'])): ?>
                                &middot; <span style="font-family:monospace;"><?= htmlspecialchars((string) $intakeScreeningMeta['bpso_blotter_no'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php endif; ?>
                        </strong>
                        <span style="font-size:0.8rem; color:#0f766e;">
                            Respondent Tumana Residency Confirmed
                            <?php if (!empty($intakeScreeningMeta['bpso_reviewer_name'])): ?>
                                &middot; Validated by <?= htmlspecialchars((string) $intakeScreeningMeta['bpso_reviewer_name'], ENT_QUOTES, 'UTF-8') ?>
                            <?php endif; ?>
                            <?php if (!empty($intakeScreeningMeta['bpso_reviewed_at'])): ?>
                                (<?= htmlspecialchars(date('M j, Y g:i A', strtotime((string) $intakeScreeningMeta['bpso_reviewed_at'])), ENT_QUOTES, 'UTF-8') ?>)
                            <?php endif; ?>
                        </span>
                        <?php if ($canValidateBpsoIntake && !empty($intakeScreeningMeta['bpso_private_notes'])): ?>
                            <div style="margin-top:4px; font-size:0.78rem; color:#334155;">
                                <strong>Private BPSO Notes:</strong> <?= htmlspecialchars((string) $intakeScreeningMeta['bpso_private_notes'], ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <span style="background:#ccfbf1; color:#115e59; border:1px solid #5eead4; border-radius:999px; padding:3px 10px; font-size:0.72rem; font-weight:700;">Step 1 Complete</span>
                </div>
            <?php elseif ($roleId === 3 && !$isBpsoEndorsed && $isUndocketedIntake): ?>
                <div class="sophos-card" style="margin-bottom:16px; border:1px solid #fde68a; background:#fffbeb; padding:12px 16px; color:#92400e; font-size:0.86rem;">
                    <strong>Pending BPSO Validation:</strong> This complaint is currently in Step 1 (BPSO blotter &amp; Tumana residency validation). LISO screening unlocks once BPSO endorses it.
                </div>
            <?php endif; ?>

            <?php if (in_array((string) ($intakeScreeningMeta['filing_fee_status'] ?? ''), ['Paid', 'Exempt / Indigent'], true)): ?>
                <div class="sophos-card" style="margin-bottom:16px; border:1px solid #bbf7d0; background:#f0fdf4; padding:10px 16px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
                    <div style="font-size:0.84rem; color:#14532d;">
                        <strong>Step 5 · Official KP Form No. 7 Filing Fee:</strong>
                        <?php if (($intakeScreeningMeta['filing_fee_status'] ?? '') === 'Paid'): ?>
                            Paid (OR #<?= htmlspecialchars((string) ($intakeScreeningMeta['filing_fee_or_number'] ?? ''), ENT_QUOTES, 'UTF-8') ?> &middot; PHP <?= number_format((float) ($intakeScreeningMeta['filing_fee_amount'] ?? 0), 2) ?>)
                        <?php else: ?>
                            Exempt / Indigent (<?= htmlspecialchars((string) ($intakeScreeningMeta['filing_fee_waiver_reason'] ?? 'Approved waiver'), ENT_QUOTES, 'UTF-8') ?>)
                        <?php endif; ?>
                    </div>
                    <span style="background:#dcfce7; color:#166534; border:1px solid #86efac; border-radius:999px; padding:3px 10px; font-size:0.72rem; font-weight:700;">Filing Fee Cleared</span>
                </div>
            <?php endif; ?>

            <?php if ($roleId === 3 && $canScreenSelectedIntake && !$awaitingResidentReply): ?>
                <?php
                    require_once __DIR__ . '/../../../backend/services/ComplaintClassificationService.php';
                    $screeningCategories = ComplaintClassificationService::getCategories($preparationDb);
                    $screeningParties = [];
                    try {
                        $screeningParties = (new PaanyayaPreparationService($preparationDb))->parties($complaintId);
                    } catch (Throwable) {
                        $screeningParties = [];
                    }
                    $scrCompNames = [];
                    $scrCompAddrs = [];
                    $scrRespNames = [];
                    $scrRespAddrs = [];
                    foreach ($screeningParties as $sp) {
                        $nm = trim((string) ($sp['full_name'] ?? ''));
                        $ad = trim((string) ($sp['address'] ?? ''));
                        if (strcasecmp((string) ($sp['party_type'] ?? ''), 'Respondent') === 0) {
                            if ($nm !== '') $scrRespNames[] = $nm;
                            if ($ad !== '') $scrRespAddrs[] = $ad;
                        } else {
                            if ($nm !== '') $scrCompNames[] = $nm;
                            if ($ad !== '') $scrCompAddrs[] = $ad;
                        }
                    }
                    $scrCompDisplay = $scrCompNames ? implode(', ', $scrCompNames) : 'May Sumbong';
                    $scrCompAddrDisplay = $scrCompAddrs ? implode(', ', array_unique($scrCompAddrs)) : 'Barangay Tumana';
                    $scrRespDisplay = $scrRespNames ? implode(', ', $scrRespNames) : 'Ipinagsusumbong';
                    $scrRespAddrDisplay = $scrRespAddrs ? implode(', ', array_unique($scrRespAddrs)) : 'Barangay Tumana';

                    $currentCatId = (int) ($intakeScreeningMeta['category_id'] ?? 0);
                    $currentSecCatId = (int) ($intakeScreeningMeta['secondary_category_id'] ?? 0);
                    $currentOtherSpec = (string) ($intakeScreeningMeta['other_category_specification'] ?? '');
                    $currentSecOtherSpec = (string) ($intakeScreeningMeta['secondary_other_category_specification'] ?? '');
                    $currentCaseType = (string) ($intakeScreeningMeta['case_type'] ?? 'Civil');
                    $currentTitle = trim((string) ($intakeScreeningMeta['complaint_title'] ?? ''));
                    $needsLisoClassification = strcasecmp(trim($currentOtherSpec), 'Pending Barangay LISO Classification') === 0;
                    $scrRefTag = trim((string) ($intakeScreeningMeta['intake_reference'] ?: ($intakeScreeningMeta['complaint_number'] ?: ('CMP-' . $complaintId))));
                    $scrIncidentRaw = trim((string) ($intakeScreeningMeta['incident_date'] ?? ''));
                    $scrIncidentFmt = $scrIncidentRaw !== '' ? date('M j, Y', strtotime($scrIncidentRaw)) : 'Hindi nakatala';
                    $scrIncidentTimeRaw = trim((string) ($intakeScreeningMeta['incident_time'] ?? ''));
                    $scrIncidentTimeFmt = $scrIncidentTimeRaw !== '' ? date('g:i A', strtotime($scrIncidentTimeRaw)) : '';
                    $scrDateTimeFmt = trim($scrIncidentFmt . ($scrIncidentTimeFmt !== '' ? ' · ' . $scrIncidentTimeFmt : ''));
                    $scrLocParts = array_filter([
                        trim((string) ($intakeScreeningMeta['incident_purok'] ?? '')),
                        trim((string) ($intakeScreeningMeta['incident_location'] ?? '')),
                        trim((string) ($intakeScreeningMeta['incident_street'] ?? '')),
                    ]);
                    $scrLugarFmt = $scrLocParts ? implode(', ', array_unique($scrLocParts)) : 'Barangay Tumana';
                    $scrChannel = trim((string) ($intakeScreeningMeta['intake_source'] ?? 'Online')) ?: 'Online';
                    $scrNarrative = trim((string) ($intakeScreeningMeta['narrative'] ?? ''));
                    $scrRelief = trim((string) ($intakeScreeningMeta['requested_resolution'] ?? ''));
                    $scrBpsoNotes = trim((string) ($intakeScreeningMeta['bpso_private_notes'] ?? ''));
                    $scrDefaultTitle = ($scrCompNames && $scrRespNames && ($currentTitle === '' || strcasecmp($currentTitle, 'Pending Barangay LISO Classification') === 0))
                        ? ($scrCompNames[0] . ' laban kay ' . $scrRespNames[0])
                        : $currentTitle;
                    $scrDefaultNotes = trim((string) ($intakeScreeningMeta['review_notes'] ?? ''));
                    $scrApprovalNoteTemplate = 'Inaprubahan ng LISO mula sa ' . strtolower($scrChannel) . ' submission. Kwalipikado sa Paanyaya.';
                    $scrInitialNotes = $scrDefaultNotes !== '' ? $scrDefaultNotes : $scrApprovalNoteTemplate;

                    $sysSuggestion = ComplaintClassificationService::suggestFromNarrative($preparationDb, $scrNarrative, $scrRelief);
                    $sysSugPrimary = $sysSuggestion['primary'] ?? null;
                    $proposedCatId = (int) ($intakeScreeningMeta['proposed_category_id'] ?? 0);
                    if ($proposedCatId > 0 && (!empty($sysSugPrimary['confidence']) && $sysSugPrimary['confidence'] === 'Low')) {
                        foreach ($screeningCategories as $sc) {
                            if ((int) $sc['category_id'] === $proposedCatId) {
                                $sysSugPrimary = [
                                    'category_id' => $proposedCatId,
                                    'category_name' => (string) $sc['category_name'],
                                    'case_type' => (string) ($sc['default_case_type'] ?? 'Civil'),
                                ];
                                break;
                            }
                        }
                    }
                    $sysSugConfidence = (string) ($sysSugPrimary['confidence'] ?? 'Low');
                    $sysSugCatId = (int) ($sysSugPrimary['category_id'] ?? 0);
                    $sysSugCatName = $sysSugConfidence === 'Low'
                        ? 'Walang tiyak na tugma'
                        : (string) ($sysSugPrimary['category_name'] ?? 'Walang tiyak na tugma');
                    $sysSugCaseType = (string) ($sysSuggestion['case_type'] ?? ($sysSugPrimary['case_type'] ?? 'Civil'));
                    $sysSugTitle = (string) ($sysSuggestion['suggested_title'] ?? '');
                    $initialSelectedCatId = (!$needsLisoClassification && $currentCatId > 0)
                        ? $currentCatId
                        : ($sysSugConfidence !== 'Low' ? $sysSugCatId : 0);
                    $initialCaseType = $currentCaseType;
                    if ($needsLisoClassification && ($sysSugCaseType === 'Civil' || $sysSugCaseType === 'Criminal')) {
                        $initialCaseType = $sysSugCaseType;
                    }
                ?>
                <section id="intake-screening" class="liso-compact-card" aria-labelledby="intake-screening-title">
                    <header class="liso-compact-header">
                        <div class="liso-compact-title-wrap">
                            <span class="liso-compact-ref-pill"><?= htmlspecialchars($scrRefTag, ENT_QUOTES, 'UTF-8') ?></span>
                            <h2 id="intake-screening-title"><?= htmlspecialchars($scrCompDisplay . ' vs. ' . $scrRespDisplay, ENT_QUOTES, 'UTF-8') ?></h2>
                            <p class="liso-reference-party-meta"><?= htmlspecialchars($scrCompAddrDisplay, ENT_QUOTES, 'UTF-8') ?></p>
                        </div>
                        <span class="liso-reference-status">Pending LISO Screening</span>
                    </header>

                    <div class="liso-compact-body liso-reference-layout">
                        <!-- Metadata Strip -->
                        <div class="liso-compact-meta-bar">
                            <div class="liso-reference-summary-cell">
                                <span>Respondent</span><strong><?= htmlspecialchars($scrRespDisplay, ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($scrRespAddrDisplay, ENT_QUOTES, 'UTF-8') ?></small>
                            </div>
                            <div class="liso-reference-summary-cell">
                                <span>Place of Incident</span><strong><?= htmlspecialchars($scrLugarFmt, ENT_QUOTES, 'UTF-8') ?></strong>
                            </div>
                            <div class="liso-reference-summary-cell">
                                <span>Date/Time</span><strong><?= htmlspecialchars($scrDateTimeFmt, ENT_QUOTES, 'UTF-8') ?></strong>
                            </div>
                        </div>

                        <!-- Side-by-Side Parties -->
                        <div class="liso-compact-parties-grid" hidden>
                            <div class="liso-compact-party-card">
                                <div>
                                    <span class="liso-compact-party-role is-comp"><span class="liso-compact-party-dot"></span>May Sumbong</span>
                                    <div class="liso-compact-party-name"><?= htmlspecialchars($scrCompDisplay, ENT_QUOTES, 'UTF-8') ?></div>
                                </div>
                                <span class="liso-compact-party-addr"><?= htmlspecialchars($scrCompAddrDisplay, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                            <div class="liso-compact-party-card">
                                <div>
                                    <span class="liso-compact-party-role is-resp"><span class="liso-compact-party-dot"></span>Ipinagsusumbong</span>
                                    <div class="liso-compact-party-name"><?= htmlspecialchars($scrRespDisplay, ENT_QUOTES, 'UTF-8') ?></div>
                                </div>
                                <span class="liso-compact-party-addr"><?= htmlspecialchars($scrRespAddrDisplay, ENT_QUOTES, 'UTF-8') ?></span>
                            </div>
                        </div>

                        <!-- Full Narrative & Relief Requested -->
                        <div class="liso-compact-narrative-box">
                            <div>
                                <span class="liso-compact-block-label">Narrative</span>
                                <p class="liso-compact-block-text"><?= htmlspecialchars($scrNarrative !== '' ? $scrNarrative : 'Walang nakasaad na salaysay.', ENT_QUOTES, 'UTF-8') ?></p>
                            </div>
                            <div style="border-top: 1px dashed #cbd5e1; padding-top: 10px;">
                                <span class="liso-compact-block-label is-relief">Hiniling na Lunas (Prayer / Relief)</span>
                                <p class="liso-compact-block-text"><?= htmlspecialchars($scrRelief !== '' ? $scrRelief : 'Hindi tinukoy ng may sumbong ang espesipikong hinihiling na lunas.', ENT_QUOTES, 'UTF-8') ?></p>
                            </div>
                        </div>

                        <div class="liso-reference-bpso-notes">
                            <span class="liso-compact-block-label">BPSO Notes</span>
                            <p class="liso-compact-block-text"><?= htmlspecialchars($scrBpsoNotes !== '' ? $scrBpsoNotes : 'No additional BPSO screening notes were recorded.', ENT_QUOTES, 'UTF-8') ?></p>
                        </div>

                        <!-- Mungkahi ng System -->
                        <?php if ($sysSugCatId > 0 && $sysSugConfidence !== 'Low'): ?>
                            <div id="lisoSystemSuggestionCard" class="liso-compact-suggestion-card">
                                <div>
                                    <span class="liso-compact-suggestion-tag">AI Suggestion (Advisory Only)</span>
                                    <strong class="liso-compact-suggestion-name"><?= htmlspecialchars($sysSugCatName, ENT_QUOTES, 'UTF-8') ?></strong>
                                </div>
                                <button type="button"
                                        id="btnApplyLisoSystemSuggestion"
                                        class="liso-compact-apply-btn"
                                        data-cat-id="<?= (int) $sysSugCatId ?>"
                                        data-case-type="<?= htmlspecialchars($sysSugCaseType, ENT_QUOTES, 'UTF-8') ?>"
                                        data-suggested-title="<?= htmlspecialchars($sysSugTitle, ENT_QUOTES, 'UTF-8') ?>"
                                        onclick="applyLisoSystemSuggestion()">
                                    <span>&#10003;</span>
                                    <span>Apply AI Suggestion</span>
                                </button>
                            </div>
                        <?php endif; ?>

                        <aside class="liso-reference-guide" aria-label="KP Jurisdiction Reference">
                            <h3>KP Jurisdiction Reference</h3>
                            <div><strong>1. Kasong Kriminal:</strong> Slight/Less Serious Physical Injuries, Threats, Coercion, Trespass, Slander, Alarms &amp; Scandals, Small Theft/Estafa, BP 22, Altering Boundaries.</div>
                            <div><strong>2. Kasong Sibil:</strong> Paglikom ng Utang/Upa, Pagpapaalis/Hangganan, Kontrata, Bayad-Pinsala, Relasyong Pampamilya.</div>
                            <div><strong>3. Samu't-saring Kaso:</strong> Lokal na Ordinansa, Price Control, Agraryo, Manggagawa.</div>
                        </aside>

                        <!-- Quick Filter / Preset Pills -->
                        <div class="liso-compact-quick-row">
                            <span class="liso-compact-quick-label">Quick:</span>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["non-payment of debt","collection of debts"])'>Utang</button>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["slander","defamation"])'>Paninirang-Puri</button>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["boundary","alteration of boundary","easement"])'>Hangganan</button>
                            <button type="button" class="liso-quick-tag-btn" onclick='applyLisoQuickTag(this, ["neighborhood nuisance","alarms and scandals"])'>Ingay</button>
                        </div>

                        <div class="liso-reference-jurisdiction-field">
                            <label for="lisoScreenJurisdiction" class="liso-compact-field-label">Within Barangay / KP Jurisdiction? <span style="color:#dc2626;">*</span></label>
                            <select id="lisoScreenJurisdiction" class="liso-compact-select" data-initial-value="within" onchange="syncLisoApprovalSubmitState()">
                                <option value="within" selected>Yes — Within Jurisdiction (Eligible for Paanyaya)</option>
                                <option value="outside">No — Outside KP Jurisdiction (Use Agency Endorsement)</option>
                                <option value="review">Needs Further Jurisdiction Review</option>
                            </select>
                        </div>

                        <!-- Pangunahing Kategorya + Optional Secondary -->
                        <div>
                            <div class="liso-compact-field-label-row">
                                <label for="lisoScreenCategoryId" class="liso-compact-field-label">Official KP Category <span style="color:#dc2626;">*</span></label>
                                <button type="button" id="btnToggleLisoSecondaryCat" class="liso-compact-add-sec-btn" onclick="toggleLisoSecondaryCategory()">
                                    <?= $currentSecCatId > 0 ? '− Alisin ang Pangalawang Kategorya' : '+ Pangalawang Kategorya' ?>
                                </button>
                            </div>
                            <select id="lisoScreenCategoryId"
                                    class="liso-compact-select"
                                    data-initial-value="<?= $initialSelectedCatId > 0 ? (int) $initialSelectedCatId : '' ?>"
                                    onchange="syncLisoScreenOtherInputs()">
                                <option value="">Pumili ng opisyal na kategorya...</option>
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
                            <label for="lisoScreenSecondaryCategoryId" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Pangalawang Kategorya <span style="font-weight:500; color:#64748b;">(Opsyonal)</span></label>
                            <select id="lisoScreenSecondaryCategoryId"
                                    class="liso-compact-select"
                                    data-initial-value="<?= $currentSecCatId > 0 ? (int) $currentSecCatId : '' ?>"
                                    onchange="syncLisoScreenOtherInputs()">
                                <option value="">Wala (None)</option>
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

                        <!-- Klase + Pamagat ng Usapin -->
                        <div class="liso-compact-two-col">
                            <div>
                                <label for="lisoScreenCaseType" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Case Type <span style="font-weight:500;color:#64748b;">(Auto-detected, editable)</span></label>
                                <select id="lisoScreenCaseType"
                                        class="liso-compact-select"
                                        data-initial-value="<?= htmlspecialchars($initialCaseType, ENT_QUOTES, 'UTF-8') ?>"
                                        onchange="syncLisoCriminalFields()">
                                    <option value="Civil" <?= $initialCaseType === 'Civil' ? 'selected' : '' ?>>Civil</option>
                                    <option value="Criminal" <?= $initialCaseType === 'Criminal' ? 'selected' : '' ?>>Criminal</option>
                                </select>
                                <?php if (empty($bpsoActiveLisos)): ?>
                                    <small style="display:block;color:#64748b;margin-top:4px;font-size:0.72rem;">No LISO officer is currently clocked in today; forwarding places the record in the LISO queue.</small>
                                <?php endif; ?>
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
                                       placeholder="Hal. Juan Dela Cruz laban kay Pedro Santos">
                            </div>
                        </div>

                        <!-- Tala sa Pagsusuri -->
                        <div>
                            <label for="lisoScreeningDecisionNotes" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">LISO Screening Notes</label>
                            <textarea id="lisoScreeningDecisionNotes"
                                      class="liso-compact-textarea"
                                      rows="2"
                                      maxlength="2000"
                                      data-initial-value="<?= htmlspecialchars($scrInitialNotes, ENT_QUOTES, 'UTF-8') ?>"
                                      data-default-note="<?= htmlspecialchars($scrApprovalNoteTemplate, ENT_QUOTES, 'UTF-8') ?>"
                                      placeholder="Ilagay ang tala sa pagsusuri o dahilan ng pag-reject..."><?= htmlspecialchars($scrInitialNotes, ENT_QUOTES, 'UTF-8') ?></textarea>
                        </div>

                        <!-- Confirmation Checkbox -->
                        <label class="liso-compact-confirm-box" for="lisoScreenConfirmJurisdictionCheck">
                            <input type="checkbox" id="lisoScreenConfirmJurisdictionCheck" onchange="syncLisoApprovalSubmitState()">
                            <span>I reviewed the narrative, parties, category, and KP jurisdiction under R.A. 7160.</span>
                        </label>

                        <!-- Primary Approval CTA -->
                        <button type="button"
                                id="btnMarkIntakeEligible"
                                class="liso-compact-submit-btn"
                                disabled
                                onclick="reviewIntake(<?php echo $complaintId; ?>, 'Accepted')">
                            <span>Approve &amp; Send to Paanyaya Queue</span>
                        </button>

                        <!-- Secondary LISO Actions (Pre-Filing Counseling & Endorsement / Needs Information / Reject) -->
                        <details style="margin-top:2px;">
                            <summary style="font-size:0.78rem; color:#64748b; font-weight:700; cursor:pointer;">Iba pang Aksyon sa Screening (Endorse to External Agency<?= $hasResidentAccount ? ' / Humingi ng Impormasyon' : '' ?> / I-reject)</summary>
                            <div style="margin-top:10px; padding:12px; border-radius:8px; background:#f8fafc; border:1px solid #e2e8f0; display:flex; flex-direction:column; gap:12px;">
                                <div style="padding:10px 12px; border-radius:8px; background:#eff6ff; border:1px solid #bfdbfe; display:grid; gap:8px;">
                                    <div style="font-size:0.82rem; font-weight:700; color:#1e3a8a;">Outside KP Jurisdiction &mdash; Pre-Filing Counseling &amp; Agency Endorsement</div>
                                    <div>
                                        <label for="lisoEndorsementAgency" class="liso-compact-field-label" style="display:block; margin-bottom:4px;">Endorse to Government Agency</label>
                                        <select id="lisoEndorsementAgency" class="liso-compact-select">
                                            <option value="">Select agency...</option>
                                            <?php foreach (ComplaintRoutingService::EXTERNAL_AGENCIES as $agKey => $agMeta): ?>
                                                <option value="<?= htmlspecialchars($agKey, ENT_QUOTES, 'UTF-8') ?>">
                                                    <?= htmlspecialchars($agMeta['label'] . ' — ' . $agMeta['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div>
                                        <label for="lisoCounselingNotes" class="liso-compact-field-label" style="display:block; margin-bottom:4px;">Pre-Filing Counseling &amp; Jurisdictional Basis</label>
                                        <textarea id="lisoCounselingNotes" class="liso-compact-textarea" rows="2" maxlength="2000" placeholder="Explain why this dispute is outside Barangay Tumana KP jurisdiction and summarize the pre-filing counseling provided..."></textarea>
                                    </div>
                                    <div style="text-align:right;">
                                        <button type="button" id="btnLisoReferAgency" class="cd-btn-soft" style="background:#1d4ed8; color:#fff; border-color:#1d4ed8;" onclick="reviewIntake(<?php echo $complaintId; ?>, 'Referred')">Endorse to Agency &amp; Save Counseling</button>
                                    </div>
                                </div>
                                <?php if ($hasResidentAccount): ?>
                                    <div>
                                        <label for="lisoResidentRequest" class="liso-compact-field-label" style="display:block; margin-bottom:5px;">Mensahe sa Residente (kailangan para sa Needs Information)</label>
                                        <textarea id="lisoResidentRequest"
                                                  class="liso-compact-textarea"
                                                  rows="2"
                                                  data-initial-value=""
                                                  maxlength="<?= ComplaintInformationService::REQUEST_LIMIT ?>"></textarea>
                                    </div>
                                <?php endif; ?>
                                <div style="display:flex; justify-content:flex-end; gap:8px; flex-wrap:wrap;">
                                    <?php if ($hasResidentAccount): ?>
                                        <button type="button" id="btnIntakeNeedsInfo" class="cd-btn-soft" onclick="reviewIntake(<?php echo $complaintId; ?>, 'Needs Information')">Humingi ng Impormasyon</button>
                                    <?php endif; ?>
                                    <button type="button" id="btnMarkIntakeRejected" class="cd-btn-rose" onclick="reviewIntake(<?php echo $complaintId; ?>, 'Rejected')">Mark Ineligible / Reject</button>
                                </div>
                            </div>
                        </details>
                    </div>
                    <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            if (typeof syncLisoScreenOtherInputs === 'function') syncLisoScreenOtherInputs();
                            if (typeof syncLisoApprovalSubmitState === 'function') syncLisoApprovalSubmitState();
                        });
                    </script>
                </section>
            <?php elseif (($intakeScreeningMeta['screening_decision'] ?? '') === 'Referred' && !empty($intakeScreeningMeta['liso_endorsement_agency'])): ?>
                <div class="sophos-card" style="margin-bottom: 18px; border: 1.5px solid #bfdbfe; background: #eff6ff; padding: 14px 18px; display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 12px;">
                    <div>
                        <strong style="font-size: 0.92rem; color: #1e3a8a; display: block;">
                            LISO Pre-Filing Counseling &amp; Endorsed to <?= htmlspecialchars((string) $intakeScreeningMeta['liso_endorsement_agency'], ENT_QUOTES, 'UTF-8') ?>
                        </strong>
                        <?php if (!empty($intakeScreeningMeta['liso_counseling_notes'])): ?>
                            <p style="margin: 4px 0 0; font-size: 0.82rem; color: #1e40af;"><?= nl2br(htmlspecialchars((string) $intakeScreeningMeta['liso_counseling_notes'], ENT_QUOTES, 'UTF-8')) ?></p>
                        <?php endif; ?>
                    </div>
                    <a href="../../../backend/api/complaints/endorsement-slip.php?complaint_id=<?= $complaintId ?>" target="_blank" rel="noopener" class="cd-btn-soft" style="background:#1d4ed8; color:#fff; border-color:#1d4ed8; text-decoration:none; white-space:nowrap;">
                        🖨️ Print Endorsement Slip
                    </a>
                </div>
            <?php elseif ($roleId === 3 && ($intakeScreeningMeta['screening_decision'] ?? '') === 'Eligible'): ?>
                <div class="sophos-card" style="margin-bottom: 18px; border: 1.5px solid #bbf7d0; background: #f0fdf4; padding: 12px 18px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <span style="display: inline-flex; width: 24px; height: 24px; border-radius: 50%; background: #16a34a; color: #ffffff; align-items: center; justify-content: center; font-weight: 800; font-size: 0.82rem;">✓</span>
                        <div>
                            <strong style="font-size: 0.9rem; color: #14532d; display: block;">Intake Marked Eligible</strong>
                            <span style="font-size: 0.8rem; color: #166534;">Preliminary screening is complete. This complaint is now routed to the Paanyaya stage.</span>
                        </div>
                    </div>
                    <span style="background: #dcfce7; color: #166534; border: 1px solid #86efac; border-radius: 999px; padding: 4px 12px; font-size: 0.74rem; font-weight: 700;">Screening Completed</span>
                </div>
            <?php endif; ?>

            <?php if (!$isBpsoScreeningView && !$isBpsoActionOnlyView): ?>
            <!-- Overview & Workflow Clean Layout -->
            <div class="cd-overview-top-grid">
                <!-- Left Card: Salaysay ng Pangyayari -->
                <div class="cd-overview-card">
                    <div class="cd-overview-card-head">
                        <h3 class="cd-overview-card-kicker">SALAYSAY NG PANGYAYARI</h3>
                        <span class="cd-overview-card-tag">Sworn Statement</span>
                    </div>
                    <div id="complaintNarrative" class="cd-overview-narrative">Loading narrative statement...</div>
                    <div id="complaintAdditionalDetailsWrap" style="display:none; margin-top: 12px; padding-top: 10px; border-top: 1px dashed #cbd5e1;">
                        <strong style="font-size: 0.74rem; color: #64748b; text-transform: uppercase;">Karagdagang Detalye:</strong>
                        <p id="complaintAdditionalDetails" style="margin: 4px 0 0; font-size: 0.86rem; color: #1e293b;"></p>
                    </div>
                </div>

                <!-- Right Card: Hiniling na Lunas -->
                <div class="cd-overview-card">
                    <div class="cd-overview-card-head">
                        <h3 class="cd-overview-card-kicker">HINILING NA LUNAS (RELIEF SOUGHT)</h3>
                        <span class="cd-overview-card-tag is-blue">Prayer</span>
                    </div>
                    <div id="complaintRequestedResolutionWrap">
                        <p id="complaintRequestedResolution" class="cd-overview-relief">No specific relief recorded.</p>
                    </div>
                </div>
            </div>

            <!-- Involved Parties Card -->
            <div class="cd-overview-card">
                <div class="cd-overview-card-head">
                    <h3 class="cd-overview-card-kicker">Involved Parties (<span id="partiesCount">0</span>)</h3>
                    <?php if (!$isLuponReadOnly): ?>
                        <a href="complaint-edit.php?id=<?php echo $complaintId; ?>" class="cd-btn-soft" style="padding: 5px 11px; font-size: 0.76rem; font-weight: 700;">
                            + Magdagdag
                        </a>
                    <?php endif; ?>
                </div>
                <div id="partiesListContainer" class="cd-overview-parties-grid">
                    <div class="empty-detail-state">Loading involved parties...</div>
                </div>
            </div>

            <!-- OFFICIAL KP FORMS Card -->
            <div class="kp-forms-card-box" id="officialKpFormsCardBox" <?php echo ($isLuponReadOnly && $isUndocketedIntake) ? 'style="display: none;"' : ''; ?>>
                <div class="kp-forms-header">
                    <div>
                        <h3 style="margin: 0;">OFFICIAL KP FORMS</h3>
                        <span class="card-subtitle" style="font-size: 0.82rem; color: #64748b; margin-top: 2px; display: block;">Issued notices &amp; templates</span>
                    </div>
                    <span id="heroKpDocCountBadge" class="badge-issued-chip">0 Issued</span>
                </div>
                <div id="heroKpFormsList" class="kp-forms-list-container">
                    <div class="empty-detail-state">Loading issued KP forms...</div>
                </div>
            </div>
            <?php endif; ?>

        </div>
        <?php if (!$isBpsoScreeningView && !$isBpsoActionOnlyView): ?>
        <!-- ===================================================================
             TAB PANE 1B: PAANYAYA (Stage 0 Pre-Docketing & Dialogue)
             =================================================================== -->
        <div id="tab-paanyaya" class="case-tab-pane <?php echo $activeTab === 'tab-paanyaya' ? 'active' : ''; ?>">
            <div class="cd-p-stage-head">
                <div>
                    <h2 style="margin:0; font-size:1.05rem; font-weight:800; color:#0f172a;">Stage 0 &mdash; Paanyaya (Di-Formal na Usapan bago ang Formal Docket)</h2>
                    <p style="margin:3px 0 0; font-size:0.8rem; color:#64748b;">Paghahatid ng Paanyaya at Paunawa sa Magkabilang Panig mula sa Summons Server.</p>
                </div>
                <?php if (!$isBpsoUser && $roleId !== 2): ?>
                    <a href="../gps/proof-service.php?complaint_id=<?php echo $complaintId; ?>" class="cd-btn-soft" style="border-color:#93c5fd; color:#0284c7 !important;">
                        <span>Buksan ang Buong Proof of Service &#8599;</span>
                    </a>
                <?php endif; ?>
            </div>
            <?php if ($preparation || $preparationFlash): ?>
                <div id="paanyaya-preparation">
                    <?php
                    require_once __DIR__ . '/../../../backend/services/PaanyayaServiceDelivery.php';
                    $delivery = new PaanyayaServiceDelivery($preparationDb);
                    $minutesModel = new Paanyaya($preparationDb);
                    $intakeFlash = $preparationFlash;
                    if (!$paanyayaInvitations) {
                        $paanyayaInvitations[1] = null;
                    }
                    $p1Inv = $paanyayaInvitations[1] ?? null;
                    $p2Inv = ($maxPaanyayaSetting >= 2) ? ($paanyayaInvitations[2] ?? null) : null;
                    $resolvePaanyayaPillLabel = static function (?array $inv, int $invNo, bool $isUnlockedSecond = false) use ($delivery, $minutesModel, $preparationDb, $complaintId): string {
                        if (!$inv) {
                            return $invNo === 2 ? ($isUnlockedSecond ? 'Aktibo' : 'Hindi Kailangan') : 'Not Started';
                        }
                        $min = $minutesModel->getStageMinutes($complaintId, 'Paanyaya ' . $invNo);
                        if ($min) {
                            $minOut = (string) ($min['outcome'] ?? '');
                            if ($minOut === 'Settled') return 'Naayos';
                            if ($minOut === 'Dismissed') return 'Hindi Nagpatuloy';
                            return 'May Katitikan';
                        }
                        $att = $delivery->latestAttempt($preparationDb, $complaintId, $invNo);
                        if ($att) {
                            $out = (string) ($att['outcome'] ?? '');
                            if ($out === 'Delivered') return 'Naihatid';
                            if ($out === 'Failed') return 'Hindi Naihatid';
                            return 'Nai-dispatch';
                        }
                        if (!empty($inv['ready_at'])) return 'Handa I-dispatch';
                        if (!empty($inv['prepared_at'])) return 'Inihanda';
                        return $invNo === 2 ? ($isUnlockedSecond ? 'Aktibo' : 'Hindi Kailangan') : 'Not Started';
                    };
                    $p1MinRecord = $minutesModel->getStageMinutes($complaintId, 'Paanyaya 1');
                    $p2Unlocked = ($p1MinRecord && (($p1MinRecord['complainant_choice'] ?? '') === 'Request_Paanyaya_2'));
                    $p1Label = $resolvePaanyayaPillLabel($p1Inv, 1);
                    $p2Label = $resolvePaanyayaPillLabel($p2Inv, 2, $p2Unlocked);
                    $defaultSubInv = ($maxPaanyayaSetting >= 2 && ((!empty($_SESSION['paanyaya_preparation_flash']['invitation_number']) && (int)$_SESSION['paanyaya_preparation_flash']['invitation_number'] === 2) || isset($paanyayaInvitations[2]))) ? 2 : 1;
                    ?>
                    <div class="cd-p-subtabs" role="tablist" aria-label="Paanyaya Invitations">
                        <button type="button" class="cd-p-subtab <?= $defaultSubInv === 1 ? 'is-active' : '' ?>" id="cdPSubTab1" onclick="switchPaanyayaSubTab(1)">
                            <span>1st Paanyaya (Unang Paanyaya)</span>
                            <span class="cd-p-subtab-pill"><?= htmlspecialchars($p1Label) ?></span>
                        </button>
                        <?php if ($maxPaanyayaSetting >= 2): ?>
                        <button type="button" class="cd-p-subtab <?= $defaultSubInv === 2 ? 'is-active' : '' ?>" id="cdPSubTab2" onclick="switchPaanyayaSubTab(2)">
                            <span>2nd Paanyaya (Ikalawang Paanyaya)</span>
                            <span class="cd-p-subtab-pill"><?= htmlspecialchars($p2Label) ?></span>
                        </button>
                        <?php endif; ?>
                    </div>
                    <?php
                    foreach ($paanyayaInvitations as $invitationNumber => $invitationRecord) {
                        if ((int) $invitationNumber > $maxPaanyayaSetting) {
                            continue;
                        }
                        $preparation = $invitationRecord;
                        $preparationFlash = (int) ($intakeFlash['invitation_number'] ?? 1) === $invitationNumber ? $intakeFlash : null;
                        $preparationParties = [];
                        $paanyayaServiceHistory = [];
                        $latestService = null;
                        $paanyayaServers = [];
                        $paanyayaServiceUnavailable = false;
                        $paanyayaMinutes = null;
                        try {
                            if ($preparation) {
                                $preparationParties = $preparation['ready_at']
                                    ? json_decode($preparation['verified_parties'], true, 512, JSON_THROW_ON_ERROR)
                                    : $preparationService->parties($complaintId);
                                if ($preparation['eligible']) {
                                    $paanyayaServers = $delivery->servers();
                                }
                                if ($preparation['prepared_at']) {
                                    $paanyayaServiceHistory = $delivery->history($complaintId, $invitationNumber);
                                    $latestService = PaanyayaServiceDelivery::latestAttempt($preparationDb, $complaintId, $invitationNumber);
                                    $latestOutcome = $latestService['outcome'] ?? null;
                                    if ($latestOutcome === 'Delivered') {
                                        $paanyayaMinutes = $minutesModel->getStageMinutes($complaintId, 'Paanyaya ' . $invitationNumber);
                                    }
                                }
                            }
                        } catch (Throwable $exception) {
                            error_log('Paanyaya service workspace: ' . $exception->getMessage());
                            $paanyayaServiceUnavailable = true;
                        }
                        $isSubPanelActive = ($invitationNumber === $defaultSubInv);
                        include __DIR__ . '/tabs/paanyaya-preparation.php';
                    }
                    if ($maxPaanyayaSetting >= 2 && !isset($paanyayaInvitations[2])): ?>
                        <div id="cdPaanyayaSubPanel2" class="cd-p-panel is-hidden">
                            <div class="cd-p-action-box" style="text-align:center; padding:24px;">
                                <strong style="display:block; color:#0f172a; margin-bottom:4px;">2nd Paanyaya (Ikalawang Paanyaya)</strong>
                                <span style="font-size:0.84rem; color:#64748b;">Hindi pa kailangan ang ikalawang paanyaya maliban kung hilingin ng may sumbong pagkatapos ng Unang Paanyaya.</span>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <?php
                $legacyStageAttempts = [];
                try {
                    $stageFetch = $preparationDb->prepare(
                        "SELECT ps.stage_type, ps.status, ps.issued_at, ps.invitee_name, ps.invitation_date, ps.invitation_time, ps.venue,
                                a.attempt_id, a.outcome, a.released_at, a.recorded_at,
                                TRIM(CONCAT_WS(' ', srv.first_name, srv.last_name)) AS server_name
                         FROM paanyaya_stages ps
                         LEFT JOIN paanyaya_service_attempts a ON a.attempt_id = (
                             SELECT MAX(latest.attempt_id)
                             FROM paanyaya_service_attempts latest
                             WHERE latest.complaint_id = ps.complaint_id
                               AND latest.invitation_number = IF(ps.stage_type = 'Paanyaya 2', 2, 1)
                         )
                         LEFT JOIN users srv ON srv.user_id = a.assigned_to
                         WHERE ps.complaint_id = ?
                           AND (ps.issued_at IS NOT NULL OR ps.status <> 'Not Started')
                         ORDER BY FIELD(ps.stage_type, 'Paanyaya 1', 'Paanyaya 2')
                         LIMIT " . (int) $maxPaanyayaSetting
                    );
                    $stageFetch->execute([$complaintId]);
                    $legacyStageAttempts = $stageFetch->fetchAll(PDO::FETCH_ASSOC) ?: [];
                } catch (Throwable $legacyStageErr) {
                    $legacyStageAttempts = [];
                }
                ?>
                <?php if ($legacyStageAttempts): ?>
                    <div id="paanyaya-recorded-attempts" style="display: grid; gap: 14px;">
                        <?php foreach ($legacyStageAttempts as $attemptIdx => $attemptRow):
                            $attNum = ((string) ($attemptRow['stage_type'] ?? '') === 'Paanyaya 2') ? 2 : ($attemptIdx + 1);
                            if ($attNum > $maxPaanyayaSetting) {
                                continue;
                            }
                            $attOutcome = $attemptRow['outcome'] ?? null;
                            $attServer = trim((string) ($attemptRow['server_name'] ?? ''));
                            $attBadgeText = match (true) {
                                $attOutcome === 'Delivered' => 'Delivered / Served',
                                $attOutcome === 'Not Delivered' => 'Unserved / Delivery Failed',
                                $attServer !== '' => 'Assigned to Summons Server',
                                ($attemptRow['status'] ?? '') === 'Completed' => 'Completed',
                                default => 'Pending Service',
                            };
                            $attBadgeStyle = match (true) {
                                $attOutcome === 'Delivered', ($attemptRow['status'] ?? '') === 'Completed' => 'background:#dcfce7; color:#15803d; border:1px solid #86efac;',
                                $attOutcome === 'Not Delivered' => 'background:#fee2e2; color:#991b1b; border:1px solid #fca5a5;',
                                $attServer !== '' => 'background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd;',
                                default => 'background:#fef3c7; color:#b45309; border:1px solid #fde68a;',
                            };
                            $attTimestamp = $attemptRow['recorded_at'] ?: ($attemptRow['released_at'] ?: ($attemptRow['issued_at'] ?? null));
                        ?>
                            <div class="cd-p-party-card" style="background:#fff; border:1px solid #e2e8f0; border-radius:12px; padding:18px 20px;">
                                <div class="cd-p-party-top" style="display:flex; justify-content:space-between; align-items:center; gap:10px; flex-wrap:wrap;">
                                    <span class="cd-p-party-badge"><?= htmlspecialchars((string) ($attemptRow['stage_type'] ?? ('Paanyaya ' . $attNum)), ENT_QUOTES, 'UTF-8') ?></span>
                                    <span style="font-size:0.74rem; font-weight:700; padding:3px 10px; border-radius:9999px; <?= $attBadgeStyle ?>">
                                        <?= htmlspecialchars($attBadgeText, ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>
                                <div style="margin-top:8px; font-size:0.9rem; color:#0f172a; font-weight:700;">
                                    Invitee: <?= htmlspecialchars((string) ($attemptRow['invitee_name'] ?: 'Respondent'), ENT_QUOTES, 'UTF-8') ?>
                                </div>
                                <div class="cd-p-meta-box" style="margin-top:8px;">
                                    <div>Schedule: <strong><?= !empty($attemptRow['invitation_date']) ? htmlspecialchars(date('M j, Y', strtotime((string) $attemptRow['invitation_date'])) . (!empty($attemptRow['invitation_time']) ? ' · ' . date('g:i A', strtotime((string) $attemptRow['invitation_time'])) : ''), ENT_QUOTES, 'UTF-8') : 'Not recorded' ?></strong></div>
                                    <div>Venue: <strong><?= htmlspecialchars((string) ($attemptRow['venue'] ?: 'Tanggapan ng Barangay Tumana'), ENT_QUOTES, 'UTF-8') ?></strong></div>
                                    <div>Summons Server: <strong><?= htmlspecialchars($attServer !== '' ? $attServer : 'Awaiting assignment', ENT_QUOTES, 'UTF-8') ?></strong></div>
                                    <?php if ($attTimestamp): ?>
                                        <div>Last Service Update: <strong><?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) $attTimestamp)), ENT_QUOTES, 'UTF-8') ?></strong></div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div class="sophos-card" style="padding: 24px;">
                        <h3 style="margin: 0 0 8px; font-size: 1.05rem; color: #0f172a;">
                            <?= !$isUndocketedIntake ? 'Direct Formal Mediation Docket' : 'Stage 0 &middot; Paanyaya Workspace' ?>
                        </h3>
                        <p style="margin: 0<?= !$isUndocketedIntake ? ' 0 14px' : '' ?>; font-size: 0.9rem; color: #475569;">
                            <?php if (!$isUndocketedIntake): ?>
                                This complaint bypassed preliminary Paanyaya and was docketed directly for formal Punong Barangay Mediation. Summons delivery statuses are tracked directly inside each Mediation session card.
                            <?php else: ?>
                                This complaint is awaiting LISO preliminary screening. Paanyaya preparation will appear here automatically once LISO approves it for preliminary dialogue.
                            <?php endif; ?>
                        </p>
                        <?php if (!$isUndocketedIntake): ?>
                            <button type="button" class="cd-btn-green" onclick="switchCaseTab('tab-mediation')">
                                View Mediation Sessions &rarr;
                            </button>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <!-- ===================================================================
             TAB PANE 2: MEDIATION
             =================================================================== -->
        <div id="tab-mediation" class="case-tab-pane <?php echo $activeTab === 'tab-mediation' ? 'active' : ''; ?>">
            <!-- Punong Barangay Mediation Stage Card / Banner -->
            <div style="margin: 0 30px 20px;">
                <div id="stage1Card" class="stage-card-item active">
                    <div class="stage-card-top">
                        <span class="stage-label-num">STAGE 1 &bull; KATARUNGANG PAMBARANGAY</span>
                        <span id="stage1Icon" style="display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 50%; background: rgba(255,255,255,0.25); font-size: 0.75rem;">1</span>
                    </div>
                    <h3 class="stage-card-title" style="font-size: 1.15rem; margin: 4px 0 4px;">Punong Barangay Mediation</h3>
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                        <span id="stage1StatusText" class="stage-sub-status" style="font-weight: 600;">In Progress</span>
                        <span style="font-size: 0.78rem; opacity: 0.9;">Presiding: Punong Barangay</span>
                    </div>
                </div>
            </div>

            <!-- Inherited Salaysay & Classification Card for Punong Barangay -->
            <?php
                $embInitCaseType = (($intakeScreeningMeta['case_type'] ?? 'Civil') === 'Criminal') ? 'Criminal' : 'Civil';
                $embInitCat = trim((string) ($intakeScreeningMeta['category_name'] ?? 'Unclassified Dispute'));
                if (!empty($intakeScreeningMeta['other_category_specification']) && (stripos($embInitCat, 'Others') !== false || stripos($embInitCat, 'Iba pa') !== false)) {
                    $embInitCat = 'Others: ' . trim((string) $intakeScreeningMeta['other_category_specification']);
                }
                $embInitNarrative = trim((string) ($intakeScreeningMeta['narrative'] ?? ''));
            ?>
            <div class="stage-section-card" id="embeddedMediationSalaysayCard" style="margin: 0 30px 20px;">
                <div class="stage-section-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                    <div>
                        <h3>Statement of Complaint (Salaysay) &amp; Case Classification</h3>
                        <p>Inherited directly from initial intake / Paanyaya — read-only for Punong Barangay review (session minutes remain separate below).</p>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <span id="embeddedMedCaseTypeBadge" class="agap-pill-badge <?php echo $embInitCaseType === 'Criminal' ? 'is-red' : 'is-blue'; ?>" style="<?php echo $embInitCaseType === 'Criminal' ? 'background:#fef2f2; color:#b91c1c; border-color:#fecaca;' : 'background:#eff6ff; color:#1d4ed8; border-color:#bfdbfe;'; ?>"><?php echo htmlspecialchars($embInitCaseType, ENT_QUOTES, 'UTF-8'); ?></span>
                        <span id="embeddedMedCategoryText" style="font-size: 0.8rem; font-weight: 700; color: #334155;"><?php echo htmlspecialchars($embInitCat !== '' ? $embInitCat : '—', ENT_QUOTES, 'UTF-8'); ?></span>
                    </div>
                </div>
                <div style="padding: 16px 20px;">
                    <div id="embeddedMedSalaysayText" class="sophos-narrative-box" style="margin: 0; white-space: pre-wrap;"><?php echo htmlspecialchars($embInitNarrative !== '' ? $embInitNarrative : 'No Salaysay narrative recorded.', ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
            </div>

                        <!-- Embedded Mediation Hearing Sessions Management -->
            <div class="stage-section-card" id="mediationSessionsSection" style="margin: 0 30px 24px;">
                <div class="stage-section-header">
                    <div>
                        <h3>Mediation Hearing Sessions</h3>
                        <p>Scheduled sessions, party appearances, service verification, and minutes status</p>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <span id="mediationSessionsCountBadge" style="font-size: 0.78rem; background: #e2e8f0; color: #475569; padding: 2px 8px; border-radius: 9999px; font-weight: 600;">0 sessions</span>
                        <?php if (!$isLuponReadOnly): ?>
                        <button type="button" class="btn-create" onclick="openEmbeddedScheduleModal('Mediation')" style="font-size: 0.78rem; padding: 6px 14px; display: inline-flex; align-items: center; gap: 4px;">
                            + Schedule Session
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <div id="mediationSessionsListContainer" style="padding: 18px 20px;">
                    <div class="empty-detail-state">Loading mediation hearing sessions...</div>
                </div>
                
            </div>
        </div>

        <!-- ===================================================================
             TAB PANE 3: CONCILIATION
             =================================================================== -->
        <div id="tab-conciliation" class="case-tab-pane <?php echo $activeTab === 'tab-conciliation' ? 'active' : ''; ?>">
            <!-- Pangkat Conciliation Stage Card / Banner -->
            <div style="margin: 0 30px 20px;">
                <div id="stage2Card" class="stage-card-item locked">
                    <div class="stage-card-top">
                        <span class="stage-label-num">STAGE 2 &bull; KATARUNGANG PAMBARANGAY</span>
                        <span id="stage2Icon" style="display: inline-flex; align-items: center; justify-content: center; font-size: 0.85rem;">2</span>
                    </div>
                    <h3 class="stage-card-title" style="font-size: 1.15rem; margin: 4px 0 4px;">Pangkat Conciliation</h3>
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                        <span id="stage2StatusText" class="stage-sub-status" style="font-weight: 600;">Locked until mediation concludes</span>
                        <span style="font-size: 0.78rem; opacity: 0.9;">Pangkat ng Tagapagkasundo &bull; 3-member Lupon panel (RA 7160 Sec. 410c)</span>
                    </div>
                </div>
            </div>

                        <!-- Embedded Pangkat Conciliation Hearing Sessions Management -->
            <div class="stage-section-card" id="conciliationSessionsSection" style="margin: 0 30px 24px;">
                <div class="stage-section-header">
                    <div>
                        <h3>Pangkat Conciliation Hearing Sessions</h3>
                        <p>Pangkat ng Tagapagkasundo &bull; Scheduled conciliation sessions, party appearances, and amicable settlement records</p>
                    </div>
                    <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
                        <span id="conciliationSessionsCountBadge" style="font-size: 0.78rem; background: #e2e8f0; color: #475569; padding: 2px 8px; border-radius: 9999px; font-weight: 600;">0 sessions</span>
                        <?php if (!$isLuponReadOnly): ?>
                        <button type="button" class="btn-secondary" id="btnConstitutePangkatTab" onclick="openEmbeddedReferPangkatModal()" style="font-size: 0.78rem; padding: 6px 12px; display: inline-flex; align-items: center; gap: 4px; border-color: #c7d2fe; color: #3730a3; background: #eef2ff; font-weight: 700;">
                            Constitute / Assign Pangkat
                        </button>
                        <button type="button" class="btn-create" id="btnSchedConciliation" onclick="openEmbeddedScheduleModal('Conciliation')" style="font-size: 0.78rem; padding: 6px 14px; display: inline-flex; align-items: center; gap: 4px;">
                            + Schedule Conciliation Session
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <div id="concilPangkatPanelBar" style="margin: 14px 20px 0; padding: 12px 14px; border-radius: 8px; border: 1px solid #cbd5e1; background: #f8fafc; font-size: 0.82rem; color: #334155;">
                    Checking Pangkat ng Tagapagkasundo panel assignment...
                </div>
                <div id="conciliationSessionsListContainer" style="padding: 18px 20px;">
                    <div class="empty-detail-state">Loading conciliation hearing sessions...</div>
                </div>
                <div style="padding: 14px 20px; border-top: 1px solid #f1f5f9; background: #fafafa; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <span style="font-size: 0.82rem; color: #64748b;">
                        Pangkat is constituted from Lupon members chosen by the parties (KP Form 10/11) to conduct formal conciliation within 15 days.
                    </span>
                    <?php if (!$isLuponReadOnly): ?>
                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                        <button type="button" class="btn-secondary" onclick="openEmbeddedRecordOutcomeModal('Conciliation')" style="font-size: 0.82rem; padding: 6px 12px;">
                            Record Conciliation Outcome
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ===================================================================
             TAB PANE 4: ARBITRATION / OUTCOMES / AMICABLE SETTLEMENT
             =================================================================== -->
        <div id="tab-arbitration" class="case-tab-pane <?php echo $activeTab === 'tab-arbitration' ? 'active' : ''; ?>">
            
            <!-- A. AMICABLE SETTLEMENT DUAL PREVIEW WORKSPACE -->
            <div id="amicableSettlementWorkspace" style="display: none;">
                <!-- Header Banner -->
                <div style="margin: 0 30px 20px;">
                    <div id="stageSettledCard" class="stage-card-item active" style="background: linear-gradient(135deg, #f0fdf4 0%, #ecfdf5 100%); border: 1.5px solid #86efac; border-radius: 12px; padding: 18px 22px; box-shadow: 0 2px 8px rgba(22, 163, 74, 0.08);">
                        <div class="stage-card-top" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <div style="display: flex; align-items: center; gap: 8px;">
                                <h3 id="stageSettledTitle" style="font-size: 1.2rem; margin: 0; color: #064e3b; font-weight: 800;">
                                    Amicable Settlement (Kasunduan)
                                </h3>
                                <span id="stageSettledBadge" class="status-pill" style="background: #dcfce7; color: #166534; font-weight: 800; font-size: 0.78rem; padding: 3px 10px; border-radius: 9999px;">
                                    ✓ Amicably Settled
                                </span>
                            </div>
                        </div>

                        <!-- Statutory Metric Cards -->
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; margin-top: 10px;">
                            <div style="background: #ffffff; padding: 10px 14px; border-radius: 8px; border: 1px solid #bbf7d0;">
                                <span style="font-size: 0.72rem; color: #15803d; text-transform: uppercase; font-weight: 700; display: block;">Execution Date</span>
                                <strong id="metricSettlementDate" style="font-size: 0.95rem; color: #0f172a;">—</strong>
                            </div>
                            <div style="background: #ffffff; padding: 10px 14px; border-radius: 8px; border: 1px solid #bbf7d0;">
                                <span style="font-size: 0.72rem; color: #15803d; text-transform: uppercase; font-weight: 700; display: block;">10-Working-Day Expiry</span>
                                <strong id="metricRepudiationDeadline" style="font-size: 0.95rem; color: #0f172a;">—</strong>
                            </div>
                            <div style="background: #ffffff; padding: 10px 14px; border-radius: 8px; border: 1px solid #bbf7d0;">
                                <span style="font-size: 0.72rem; color: #15803d; text-transform: uppercase; font-weight: 700; display: block;">Repudiation Status</span>
                                <div id="metricCountdownBadge" style="margin-top: 2px;">
                                    <span class="status-pill status-active" style="font-size: 0.8rem;">Calculating...</span>
                                </div>
                            </div>
                        </div>

                        <!-- Repudiation Alert Callout (Shown if case is repudiated) -->
                        <div id="calloutRepudiatedAlert" style="display: none; margin-top: 14px; background: #fef2f2; border: 1.5px solid #f87171; border-radius: 8px; padding: 12px 16px;">
                            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                                <div>
                                    <strong style="color: #991b1b; font-size: 0.92rem; display: flex; align-items: center; gap: 6px;">
                                        <span>⚠️</span> Sworn Statement of Repudiation Filed (KP Form 17)
                                    </strong>
                                    <p id="calloutRepudiatedNotes" style="margin: 4px 0 0; font-size: 0.82rem; color: #7f1d1d; line-height: 1.4;">
                                        Consent was vitiated. The settlement agreement is null and void.
                                    </p>
                                </div>
                                <div style="display: flex; gap: 8px; align-items: center;">
                                    <button type="button" class="btn-secondary" onclick="openKpFormModal(window.currentCaseId || window.complaintData?.case_id || window.currentComplaintId || window.complaintData?.complaint_id, 'KP Form 17', null, window.currentComplaintId || window.complaintData?.complaint_id)" style="font-size: 0.8rem; padding: 5px 12px; border-color: #fca5a5; color: #991b1b;">
                                        View KP Form 17 &rarr;
                                    </button>
                                    <button type="button" id="btnCalloutIssueRepudiatedCfa" class="btn-create" onclick="window.location.href = '../documents/cfa.php?case_id=' + encodeURIComponent(window.currentCaseId || window.complaintData?.case_id || '')" style="font-size: 0.8rem; padding: 5px 14px; background: #dc2626; border-color: #dc2626;">
                                        Issue KP Form 20 (CFA) &rarr;
                                    </button>
                                </div>
                            </div>
                        </div>

                        <?php if (!$isLuponReadOnly): ?>
                        <!-- Top Action Buttons -->
                        <div style="margin-top: 14px; padding-top: 12px; border-top: 1px solid #bbf7d0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <button type="button" class="btn-secondary" onclick="openEditSettlementTermsModal()" style="font-size: 0.82rem; padding: 6px 14px; background: #ffffff; border-color: #86efac; color: #166534; font-weight: 600;">
                                    ✏️ Edit Settlement Terms
                                </button>
                                <button type="button" id="btnActionFileRepudiation" class="btn-secondary" onclick="openFileRepudiationModal()" style="font-size: 0.82rem; padding: 6px 14px; background: #ffffff; border-color: #fca5a5; color: #991b1b; font-weight: 600;">
                                    ⚠️ File Repudiation (KP Form 17)
                                </button>
                            </div>
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <button type="button" id="btnActionIssueExecution" class="btn-secondary" onclick="openIssueExecutionModal()" style="font-size: 0.82rem; padding: 6px 14px; background: #ffffff; border-color: #cbd5e1; color: #334155; font-weight: 600; display: none;">
                                    📜 Issue KP Form 23 (Motion for Execution)
                                </button>
                                <button type="button" id="btnActionRecordTransmittal" class="btn-create" onclick="openRecordTransmittalModal(window.currentCaseId || window.complaintData?.case_id)" style="font-size: 0.82rem; padding: 6px 14px; display: none;">
                                    📋 Record Court &amp; DILG Transmittal
                                </button>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Dual Document Preview Panels -->
                <div class="dual-doc-preview-grid" style="margin: 0 30px 30px; display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
                    
                    <!-- Card 1: KP Form No. 16 (Amicable Settlement) -->
                    <div class="dual-doc-card" style="background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 12px; overflow: hidden; display: flex; flex-direction: column; box-shadow: 0 4px 16px rgba(0,0,0,0.06);">
                        <!-- Header -->
                        <div style="padding: 12px 18px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                            <div>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <strong style="color: #0f172a; font-size: 0.95rem;">KP Form No. 16</strong>
                                    <span class="status-pill" style="background: #dcfce7; color: #166534; font-size: 0.72rem; padding: 2px 8px; border-radius: 9999px; font-weight: 700;">
                                        ✓ Unlocked &amp; Printable
                                    </span>
                                </div>
                                <span style="font-size: 0.76rem; color: #64748b; display: block; margin-top: 1px;">
                                    Kasunduang Pag-aayos &bull; Executed Agreement
                                </span>
                            </div>
                            <div style="display: flex; align-items: center; gap: 6px;">
                                <button type="button" class="btn-create" onclick="printKp16PreviewIframe()" style="font-size: 0.78rem; padding: 5px 12px; display: inline-flex; align-items: center; gap: 4px; background: #16a34a; border-color: #16a34a;">
                                    🖨️ Print Form 16
                                </button>
                                <a id="btnDownloadDualKp16Pdf" href="#" class="btn-secondary" download style="font-size: 0.78rem; padding: 5px 10px; text-decoration: none; display: inline-flex; align-items: center; gap: 3px;">
                                    📥 PDF
                                </a>
                                <button type="button" class="btn-secondary" onclick="openKpFormModal(window.currentCaseId || window.complaintData?.case_id || window.currentComplaintId || window.complaintData?.complaint_id, 'KP Form 16', null, window.currentComplaintId || window.complaintData?.complaint_id)" title="Fullscreen / Scale View" style="font-size: 0.78rem; padding: 5px 8px;">
                                    🔍
                                </button>
                            </div>
                        </div>

                        <!-- Document Canvas Container -->
                        <div style="background: #334155; padding: 16px 12px; height: 680px; overflow: hidden; display: flex; justify-content: center; align-items: stretch; position: relative;">
                            <iframe id="dualKp16PreviewIframe" loading="lazy" style="width: 100%; height: 100%; border: none; background: #ffffff; border-radius: 4px; box-shadow: 0 8px 30px rgba(0,0,0,0.35);" title="KP Form 16 Preview"></iframe>
                        </div>
                    </div>

                    <!-- Card 2: Court Transmittal Letter (MTC / MeTC & DILG) -->
                    <div class="dual-doc-card" style="background: #ffffff; border: 1.5px solid #cbd5e1; border-radius: 12px; overflow: hidden; display: flex; flex-direction: column; box-shadow: 0 4px 16px rgba(0,0,0,0.06);">
                        <!-- Header -->
                        <div style="padding: 12px 18px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                            <div>
                                <div style="display: flex; align-items: center; gap: 8px;">
                                    <strong style="color: #0f172a; font-size: 0.95rem;">Court Transmittal Letter</strong>
                                    <span id="dualTransmittalStatusBadge" class="status-pill status-amber" style="background: #fef3c7; color: #b45309; font-size: 0.72rem; padding: 2px 8px; border-radius: 9999px; font-weight: 700;">
                                        🔒 Locked for Printing
                                    </span>
                                </div>
                                <span style="font-size: 0.76rem; color: #64748b; display: block; margin-top: 1px;">
                                    RA 7160 Sec. 411 / Sec. 416 &bull; MTC &amp; DILG Transmittal
                                </span>
                            </div>
                            <div style="display: flex; align-items: center; gap: 6px;">
                                <button type="button" id="btnDualPrintTransmittal" class="btn-create" onclick="printDualTransmittalIframe()" disabled style="font-size: 0.78rem; padding: 5px 12px; display: inline-flex; align-items: center; gap: 4px; opacity: 0.5; cursor: not-allowed;" title="Locked pursuant to RA 7160 Sec. 416 until repudiation period expires">
                                    🔒 Print Transmittal
                                </button>
                                <a id="btnDownloadDualTransmittalPdf" href="#" class="btn-secondary" style="font-size: 0.78rem; padding: 5px 10px; text-decoration: none; display: inline-flex; align-items: center; gap: 3px; opacity: 0.5; pointer-events: none;" title="Download restricted until 10 working days elapse">
                                    📥 PDF
                                </a>
                                <button type="button" class="btn-secondary" onclick="openPreviewTransmittalModal(window.currentCaseId || window.complaintData?.case_id || window.currentComplaintId || window.complaintData?.complaint_id, window.currentComplaintId || window.complaintData?.complaint_id)" title="Fullscreen / Scale View" style="font-size: 0.78rem; padding: 5px 8px;">
                                    🔍
                                </button>
                            </div>
                        </div>

                        <!-- Document Canvas Container -->
                        <div style="background: #334155; padding: 16px 12px; height: 680px; overflow: hidden; display: flex; justify-content: center; align-items: stretch; position: relative;">
                            <iframe id="dualTransmittalPreviewIframe" loading="lazy" style="width: 100%; height: 100%; border: none; background: #ffffff; border-radius: 4px; box-shadow: 0 8px 30px rgba(0,0,0,0.35);" title="Transmittal Letter Preview"></iframe>
                        </div>
                    </div>

                </div>
            </div>

            <!-- B. VOLUNTARY ARBITRATION 4-STEP PROGRESSIVE WORKSPACE -->
            <div id="arbitrationProgressiveWorkspace" style="display: none;"></div>

            <!-- C. ARBITRATION / CFA WORKSPACE (Existing fallback when outcome != Settled and != Arbitration) -->
            <div id="arbitrationCfaWorkspace">
                <!-- Arbitration / Court Referral Stage Card / Banner -->
                <div style="margin: 0 30px 20px;">
                <div id="stage3Card" class="stage-card-item pending">
                    <div class="stage-card-top">
                        <span class="stage-label-num">STAGE 3 &bull; KATARUNGANG PAMBARANGAY</span>
                        <span id="stage3Icon" style="display: inline-flex; align-items: center; justify-content: center; font-size: 0.85rem;">3</span>
                    </div>
                    <h3 class="stage-card-title" style="font-size: 1.15rem; margin: 4px 0 4px;">Dispute Resolution Outcomes</h3>
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                        <span id="stage3StatusText" class="stage-sub-status" style="font-weight: 600;">Pending</span>
                        <span style="font-size: 0.78rem; opacity: 0.9;">Binding Arbitration (RA 7160 Sec. 413) &bull; Certification to File Action (CFA)</span>
                    </div>
                </div>
            </div>

            <!-- Card: Arbitration / Court Referral State -->
            <div class="hearings-schedule-card">
                <div class="operational-card-header">
                    <div>
                        <h3 style="font-size: 1rem; font-weight: 800; color: #0f172a; margin: 0;">Dispute Resolution &amp; Court Referral Outcomes</h3>
                        <span class="card-subtitle">Voluntary binding arbitration proceedings or formal elevation to court</span>
                    </div>
                    <span id="cwArbitrationStatusBadge" class="status-pill status-locked" style="font-size:0.75rem;">Pending</span>
                </div>
                <div id="cwArbitrationContainer" style="margin-top: 14px;">
                    <div class="empty-detail-state">Loading arbitration details...</div>
                </div>
                <div style="margin-top: 16px; padding-top: 14px; border-top: 1px solid #f1f5f9; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <span style="font-size: 0.82rem; color: #64748b;">
                        Under Sec. 413 of RA 7160, parties may agree in writing to submit their dispute to binding arbitration at any stage of the proceedings.
                    </span>
                    <a id="cwManageArbitrationLink" href="#" class="btn-case-outline" style="font-size: 0.84rem; padding: 6px 14px; display: none;">
                        Open Arbitration Workspace &rarr;
                    </a>
                </div>
            </div>

            <!-- Statutory Pathways: Arbitration vs Court Referral Card -->
            <div class="operational-two-col" style="margin: 0 30px 24px;">
                <div class="operational-card">
                    <div class="operational-card-header">
                        <div>
                            <h3 style="font-size: 0.92rem; font-weight: 800; color: #0f172a; margin: 0;">Binding Arbitration (Sec. 413)</h3>
                            <span class="card-subtitle">Voluntary submission by written agreement</span>
                        </div>
                    </div>
                    <div style="padding: 16px 20px; font-size: 0.84rem; color: #475569; line-height: 1.55;">
                        <p style="margin: 0 0 8px;">Parties may at any stage agree in writing (<strong>KP Form 14</strong>) that the Punong Barangay or Pangkat shall arbitrate the dispute.</p>
                        <p style="margin: 0 0 8px;">An agreement to arbitrate may be repudiated within five (5) days from the date thereof on valid legal grounds.</p>
                        <p style="margin: 0;">The arbitration award (<strong>KP Form 15</strong>) is binding and has the force and effect of a final judgment of a court after 10 days.</p>
                    </div>
                </div>

                <div class="operational-card">
                    <div class="operational-card-header">
                        <div>
                            <h3 style="font-size: 0.92rem; font-weight: 800; color: #0f172a; margin: 0;">Certification to File Action (CFA)</h3>
                            <span class="card-subtitle">Prerequisite condition for court litigation</span>
                        </div>
                    </div>
                    <div style="padding: 16px 20px; font-size: 0.84rem; color: #475569; line-height: 1.55;">
                        <p style="margin: 0 0 8px;">No individual may go directly to court without a valid Certificate to File Action issued under Katarungang Pambarangay rules.</p>
                        <ul style="margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 4px;">
                            <li><strong>KP Form 20:</strong> Issued after confrontation before Punong Barangay and Pangkat fails.</li>
                            <li><strong>KP Form 21:</strong> Issued if Complainant fails/refuses to appear.</li>
                            <li><strong>KP Form 22:</strong> Issued if Respondent fails/refuses to appear.</li>
                        </ul>
                    </div>
                </div>
            </div>
            </div> <!-- close #arbitrationCfaWorkspace -->
        </div> <!-- close #tab-arbitration -->
        <?php endif; ?>

        <!-- Hidden legacy compatibility elements (preserves existing JS selectors) -->
        <?php if ($isBpsoScreeningView || $isBpsoActionOnlyView): ?>
        <div hidden style="display:none !important;">
            <span id="infoCategory">—</span>
            <span id="infoDateFiled">—</span>
            <span id="sophosInfoOrigin">—</span>
            <span id="infoIncidentDate">—</span>
            <span id="locationAddressText">—</span>
            <span id="cdNextStepLink">—</span>
            <div id="complaintNarrative"></div>
            <div id="complaintAdditionalDetailsWrap"><p id="complaintAdditionalDetails"></p></div>
            <div id="complaintRequestedResolutionWrap"><p id="complaintRequestedResolution"></p></div>
            <span id="partiesCount">0</span>
            <div id="partiesListContainer"></div>
            <div id="officialKpFormsCardBox"><span id="heroKpDocCountBadge">0 Issued</span><div id="heroKpFormsList"></div></div>
        </div>
        <?php endif; ?>
        <div id="caseWorkspaceSection" style="display:none;"></div>
        <div id="complaintInfo" style="display:none;"></div>
        <div id="complaintReviewNotes" style="display:none;"></div>
        <table style="display:none;"><tbody id="legacyPartiesTable"></tbody></table>
        <table style="display:none;"><tbody id="attachmentsTable"></tbody></table>
        <span id="complaintCaseTypeBadge" style="display:none;">Civil</span>
        <span id="complaintCategoryBadge" style="display:none;">Category</span>
        <span id="infoComplaintTitle" style="display:none;">—</span>
        <span id="infoCaseType" style="display:none;">—</span>
        <span id="infoIncidentTime" style="display:none;">—</span>
        <span id="infoDocketCase" style="display:none;">—</span>
        <span id="progressionActiveStageBadge" style="display:none;">Active Stage</span>
        <span id="cwDocCountBadge" style="display:none;">0 forms</span>
        <span id="tabDocsCountBadge" style="display:none;">0</span>
        <div id="cwDocumentsContainer" style="display:none;"></div>
        <span id="partiesFullCount" style="display:none;">0</span>
        <div id="partiesFullContainer" style="display:none;"></div>
        <span id="tab2LocationAddress" style="display:none;"></span>
        <span id="tab2LocationLandmark" style="display:none;"></span>
        <span id="tab2LocationCoords" style="display:none;"></span>
        <div id="tab2DetailMap" style="display:none;"></div>
        <div id="tab2ComplaintNarrative" style="display:none;"></div>
        <div hidden style="display:none !important;"><div id="tab2AdditionalDetailsWrap" style="display:none;"><div id="tab2AdditionalDetails"></div></div></div>
        <span id="attachmentsCount" style="display:none;">0</span>
        <div id="attachmentsListContainer" style="display:none;"></div>
        <div id="evidenceDropzone" style="display:none;"><input type="file" id="evidenceFileInput" style="display:none;"><div id="dropzoneUploadProgress" style="display:none;"></div></div>
        <input type="hidden" id="partyComplaintId" value="<?php echo $complaintId; ?>">
        <input type="hidden" id="attachmentComplaintId" value="<?php echo $complaintId; ?>">

        </div> <!-- close .cd-tab-content-area -->
        </div> <!-- close .cd-unified-shell -->

        <script>
        (function () {
            window.__agapComplaintHydrated = false;
            const selector = 'button, a, input, select, textarea, summary, [role="button"], [role="tab"]';

            function applyHydrationLock(locked) {
                const shell = document.getElementById('cdUnifiedShell');
                if (!shell) return;
                window.__agapComplaintHydrated = !locked;
                shell.classList.toggle('is-hydrating', Boolean(locked));
                shell.setAttribute('aria-busy', locked ? 'true' : 'false');

                shell.querySelectorAll(selector).forEach((el) => {
                    if (locked) {
                        if ('disabled' in el && !el.disabled) {
                            el.disabled = true;
                            el.dataset.agapLoadingDisabled = '1';
                        }
                        if (!el.hasAttribute('aria-disabled')) {
                            el.setAttribute('aria-disabled', 'true');
                            el.dataset.agapLoadingAriaDisabled = '1';
                        }
                        if (el.tagName === 'A' || el.getAttribute('role') === 'tab' || el.getAttribute('role') === 'button') {
                            if (el.hasAttribute('tabindex')) {
                                el.dataset.agapLoadingPrevTabindex = el.getAttribute('tabindex');
                            } else {
                                el.dataset.agapLoadingNoTabindex = '1';
                            }
                            el.setAttribute('tabindex', '-1');
                        }
                    } else {
                        if (el.dataset.agapLoadingDisabled === '1') {
                            el.disabled = false;
                            delete el.dataset.agapLoadingDisabled;
                        }
                        if (el.dataset.agapLoadingAriaDisabled === '1') {
                            el.removeAttribute('aria-disabled');
                            delete el.dataset.agapLoadingAriaDisabled;
                        }
                        if (el.dataset.agapLoadingPrevTabindex !== undefined) {
                            el.setAttribute('tabindex', el.dataset.agapLoadingPrevTabindex);
                            delete el.dataset.agapLoadingPrevTabindex;
                        } else if (el.dataset.agapLoadingNoTabindex === '1') {
                            el.removeAttribute('tabindex');
                            delete el.dataset.agapLoadingNoTabindex;
                        }
                    }
                });
                if (!locked && typeof window.syncBpsoEndorseButtonState === 'function') {
                    window.syncBpsoEndorseButtonState();
                }
            }

            window.setComplaintLoadingLock = applyHydrationLock;
            applyHydrationLock(true);

            const blockWhileHydrating = (event) => {
                if (window.__agapComplaintHydrated) return;
                const target = event.target instanceof Element ? event.target : null;
                if (!target || !target.closest('#cdUnifiedShell')) return;
                if (event.type === 'keydown' && !['Enter', ' ', 'Spacebar'].includes(event.key)) return;
                event.preventDefault();
                event.stopPropagation();
                if (typeof event.stopImmediatePropagation === 'function') {
                    event.stopImmediatePropagation();
                }
            };

            document.addEventListener('click', blockWhileHydrating, true);
            document.addEventListener('submit', blockWhileHydrating, true);
            document.addEventListener('keydown', blockWhileHydrating, true);
        })();
        </script>

    </div>

</div>

<!-- Issue Summon Modal -->
<div id="issueSummonModal" class="modal" style="display: none;">
    <div class="modal-content" style="max-width: 520px; max-height: calc(100vh - 40px); display: flex; flex-direction: column; padding: 0; border-radius: 12px; overflow: hidden;">
        <div class="modal-header" style="padding: 18px 24px 14px; margin-bottom: 0; border-bottom: 1px solid #f1f5f9; flex-shrink: 0;">
            <h2 id="issueSummonModalTitle" style="font-size: 1.15rem;">Issue Summon 1st Attempt &amp; Schedule Mediation</h2>
            <button type="button" class="close-btn" onclick="closeIssueSummonModal()">&times;</button>
        </div>
        <form id="issueSummonForm" onsubmit="submitIssueSummon(event)" style="display: flex; flex-direction: column; overflow: hidden; margin: 0; flex: 1 1 auto;">
            <div style="overflow-y: auto; padding: 20px 24px; flex: 1 1 auto; max-height: calc(100vh - 180px);">
                <input type="hidden" id="summonComplaintId" name="complaint_id" value="<?php echo $complaintId; ?>">
                <p style="margin: 0 0 16px; font-size: 0.88rem; color: #475569; line-height: 1.5;">
                    In accordance with Katarungang Pambarangay rules, issuing a summons sets the 1st Mediation hearing and automatically generates <strong>KP Form 8 (Notice of Hearing for Complainant)</strong> and <strong>KP Form 9 (Summons for Respondent)</strong> for service.
                </p>
                <div class="form-group" style="margin-bottom: 14px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                        <label for="summonMediationDate" style="margin-bottom: 0; font-weight: 700; color: #1e293b;">
                            1st Mediation Date
                        </label>
                        <span id="summonWindowStatutoryBadge" style="font-size: 0.72rem; background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 2px 8px; border-radius: 9999px; font-weight: 600;">
                            15-Working-Day Window (RA 7160 Sec. 410)
                        </span>
                    </div>

                    <input type="date" id="summonMediationDate" name="mediation_date" min="<?= date('Y-m-d') ?>" required style="margin-bottom: 8px;">

                    <!-- Visual 15-Working-Day Calendar & Capacity Strip -->
                    <div id="summonVisualDatePickerContainer" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; margin-top: 6px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; font-size: 0.78rem; flex-wrap: wrap; gap: 6px;">
                            <span id="summonVisualDeckTitle" style="font-weight: 700; color: #334155; text-transform: uppercase; letter-spacing: 0.03em; font-size: 0.74rem;">
                                Available Mediation Days (Max 8 Hearings/Day):
                            </span>
                            <div style="display: flex; gap: 10px; font-size: 0.72rem; flex-wrap: wrap;">
                                <span style="display: inline-flex; align-items: center; gap: 4px; color: #166534;"><span style="width: 8px; height: 8px; border-radius: 50%; background: #22c55e;"></span> Available</span>
                                <span style="display: inline-flex; align-items: center; gap: 4px; color: #991b1b;"><span style="width: 8px; height: 8px; border-radius: 50%; background: #ef4444;"></span> 8/8 Full</span>
                                <span style="display: inline-flex; align-items: center; gap: 4px; color: #64748b;"><span style="width: 8px; height: 8px; border-radius: 50%; background: #94a3b8;"></span> Outside 15d</span>
                            </div>
                        </div>

                        <!-- Scrollable Day Cards Grid -->
                        <div id="summonVisualDayGrid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(76px, 1fr)); gap: 6px; max-height: 155px; overflow-y: auto; padding: 4px 2px;">
                            <div style="text-align: center; color: #64748b; font-size: 0.78rem; padding: 12px; grid-column: 1 / -1;">
                                Loading statutory 15-working-day availability &amp; capacity...
                            </div>
                        </div>
                        <div id="summonVisualDateStatusNotice" style="margin-top: 6px; font-size: 0.75rem; color: #64748b; line-height: 1.4;"></div>
                    </div>
                </div>

                <!-- Existing Mediations on selected date -->
                <div id="summonDaySchedulesWrap" style="display: none; margin-bottom: 14px; padding: 10px 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; font-size: 0.84rem;">
                    <div style="font-weight: 600; color: #334155; margin-bottom: 4px; display: flex; align-items: center; justify-content: space-between;">
                        <span>Scheduled Mediations on this Date:</span>
                        <span id="summonDaySlotsCount" style="font-size: 0.72rem; background: #e2e8f0; color: #475569; padding: 2px 7px; border-radius: 9999px; font-weight: 600;">0</span>
                    </div>
                    <div id="summonDaySlotsList" style="color: #64748b; font-size: 0.82rem; line-height: 1.5;">
                        No other mediations scheduled on this day.
                    </div>
                </div>

                <div class="form-group">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                        <label for="summonMediationTime" style="margin-bottom: 0; font-weight: 700; color: #1e293b;">1st Mediation Time</label>
                        <span style="font-size: 0.72rem; color: #0369a1; background: #e0f2fe; padding: 2px 8px; border-radius: 9999px; font-weight: 600;">Select Available Time Slot</span>
                    </div>
                    <div id="summonTimeSlotsGrid" style="display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; margin-bottom: 8px;"></div>
                    <input type="time" id="summonMediationTime" name="mediation_time" value="<?= htmlspecialchars($medHoursStart) ?>" min="<?= htmlspecialchars($medHoursStart) ?>" max="<?= htmlspecialchars($medHoursEnd) ?>" step="900" required>
                    <small id="summonMediationTimeHint" class="field-hint">Designated Mediation session window: <?= htmlspecialchars($medStartFmt) ?> – <?= htmlspecialchars($medEndFmt) ?> (<?= htmlspecialchars($medDaysLabel ?? 'Tuesdays') ?>). Standard duration: <?= (int) $medDefaultDuration ?> mins (max <?= (int) $medMaxDuration ?> mins).</small>
                </div>

                <!-- Conflict Alert Box -->
                <div id="summonScheduleConflictAlert" class="alert alert-danger" style="display: none; margin: 0 0 14px; padding: 10px 12px; font-size: 0.84rem; border-radius: 6px; background-color: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; line-height: 1.4;">
                </div>

                <div class="form-group">
                    <label for="summonMediationVenue">Venue</label>
                    <input type="text" id="summonMediationVenue" name="venue" maxlength="255" value="<?= htmlspecialchars($medVenue) ?>" readonly required style="background: #f8fafc; cursor: not-allowed;">
                    <small style="color: #64748b; font-size: 0.75rem; display: block; margin-top: 4px;">Mediation sessions are conducted in <?= htmlspecialchars($medVenue) ?>.</small>
                </div>
                <div class="form-group" style="margin-bottom: 6px;">
                    <label for="summonMediationRemarks">Remarks <span class="optional-label">Optional</span></label>
                    <textarea id="summonMediationRemarks" name="remarks" maxlength="5000" rows="2" placeholder="Optional mediation instructions or notes..."></textarea>
                </div>
            </div>
            <div class="modal-actions" style="padding: 12px 24px; border-top: 1px solid #e2e8f0; background: #f8fafc; margin-top: 0; flex-shrink: 0; display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" class="btn-secondary" onclick="closeIssueSummonModal()">Cancel</button>
                <button type="submit" class="btn-create" id="submitIssueSummonBtn">Issue Summon &amp; Schedule</button>
            </div>
            <p id="issueSummonMessage" role="status" style="margin: 0; padding: 0 24px 8px; font-size: 0.84rem;"></p>
        </form>
    </div>
</div>

<!-- Session & Process Details Modal (Mediation / Conciliation Details) -->
<div id="sessionProcessDetailsModal" class="modal" style="display: none;" role="dialog" aria-modal="true" aria-labelledby="spModalTitle">
    <div class="modal-content" style="max-width: 840px; max-height: calc(100vh - 40px); display: flex; flex-direction: column; padding: 0; border-radius: 12px; overflow: hidden; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15), 0 10px 10px -5px rgba(0, 0, 0, 0.04);">
        <div class="modal-header" style="padding: 18px 24px 14px; margin-bottom: 0; border-bottom: 1px solid #f1f5f9; flex-shrink: 0; display: flex; justify-content: space-between; align-items: center; background: #ffffff;">
            <div>
                <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                    <h2 id="spModalTitle" style="font-size: 1.2rem; margin: 0; color: #0f172a; font-weight: 800;">Session Details</h2>
                    <span id="spModalStatusBadge" style="font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 4px; text-transform: uppercase;"></span>
                    <span id="spModalStageBadge" style="font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 4px; text-transform: uppercase;"></span>
                </div>
                <div id="spModalSubtitle" style="font-size: 0.82rem; color: #64748b; margin-top: 4px;"></div>
            </div>
            <button type="button" class="close-btn" onclick="closeSessionProcessDetailsModal()" aria-label="Close modal" style="font-size: 1.5rem; border: none; background: transparent; cursor: pointer; color: #64748b; line-height: 1; padding: 4px 8px; border-radius: 6px;">&times;</button>
        </div>
        <div id="spModalBody" style="overflow-y: auto; padding: 20px 24px; flex: 1 1 auto; max-height: calc(100vh - 160px); display: flex; flex-direction: column; gap: 16px; background: #f8fafc;">
            <div style="text-align: center; padding: 40px 20px; color: #64748b;">
                <p style="margin: 0;">Loading session and process details...</p>
            </div>
        </div>
        <div class="modal-actions" style="padding: 14px 24px; border-top: 1px solid #e2e8f0; background: #ffffff; margin-top: 0; flex-shrink: 0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
            <div id="spModalLeftActions" style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
            </div>
            <div style="display: flex; gap: 8px; align-items: center;">
                <button type="button" class="btn-secondary" onclick="closeSessionProcessDetailsModal()">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Hearing session document drawer (minutes and supporting evidence) -->
<div id="sessionDocumentsDrawer" class="modal" style="display: none; z-index: 1100; align-items: center; justify-content: center; padding: 18px;" role="dialog" aria-modal="true" aria-labelledby="sessionDocumentsTitle">
    <div class="modal-content" style="width: min(680px, 100%); max-height: calc(100vh - 36px); display: flex; flex-direction: column; padding: 0; overflow: hidden; border-radius: 12px;">
        <div class="modal-header" style="padding: 18px 22px; margin: 0; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between;">
            <div>
                <h2 id="sessionDocumentsTitle" style="margin: 0; font-size: 1.1rem; color: #0f172a;">Session Documents</h2>
                <p style="margin: 4px 0 0; color: #64748b; font-size: .82rem;">Minutes and supporting evidence for this hearing session.</p>
            </div>
            <button type="button" class="close-btn" onclick="closeSessionDocumentsDrawer()" aria-label="Close documents drawer">&times;</button>
        </div>
        <div style="padding: 18px 22px; overflow-y: auto;">
            <input type="hidden" id="sessionDocumentsHearingId">
            <input type="hidden" id="sessionDocumentsCaseId">
            <div class="session-documents-upload-box">
                <div>
                    <strong>Add document</strong>
                    <span>PDF, image, DOC, or DOCX — up to 10 MB each.</span>
                </div>
                <div class="session-documents-upload-actions">
                    <select id="sessionDocumentsType" aria-label="Document type">
                        <option value="handwritten_minutes">Minutes</option>
                        <option value="evidence_attachment">Evidence</option>
                    </select>
                    <input type="file" id="sessionDocumentsFileInput" accept="image/*,.pdf,.doc,.docx" multiple style="display: none;" onchange="uploadSessionDocuments(this)">
                    <button type="button" id="sessionDocumentsUploadBtn" class="btn-create" onclick="document.getElementById('sessionDocumentsFileInput').click()">Upload</button>
                </div>
            </div>
            <div id="sessionDocumentsList" class="session-documents-list"></div>
        </div>
        <div class="modal-actions" style="padding: 12px 22px; margin: 0; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end;">
            <button type="button" class="btn-secondary" onclick="closeSessionDocumentsDrawer()">Close</button>
        </div>
    </div>
</div>

<!-- Modal: Digital KP Form 7 Preview & Print -->
<div id="kp7DigitalPreviewModal" class="modal" style="display:none; padding: 12px; box-sizing: border-box; align-items: center; justify-content: center; z-index: 9999;" role="dialog" aria-modal="true" aria-labelledby="kp7ModalHeading">
    <div class="modal-content" style="max-width: 1350px; width: 96vw; height: calc(100vh - 24px); max-height: calc(100vh - 24px); display: flex; flex-direction: column; padding: 0; border-radius: 12px; overflow: hidden; box-shadow: 0 25px 35px -5px rgba(0, 0, 0, 0.35); background: #ffffff;">
        <div class="modal-header" style="padding: 14px 24px; margin-bottom: 0; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #ffffff; flex-shrink: 0;">
            <div style="display: flex; align-items: center; gap: 10px;">
                
                <div>
                    <h2 id="kp7ModalHeading" style="font-size: 1.15rem; margin: 0; color: #0f172a; font-weight: 700;">Pormularyo ng KP Blg. 7: Reklamo (Formal Complaint)</h2>
                    <p style="margin: 2px 0 0; font-size: 0.78rem; color: #64748b;">Barangay Tumana Lupong Tagapamayapa Official Katarungang Pambarangay Form</p>
                </div>
            </div>
            <button type="button" class="close-btn" onclick="closeKp7DigitalPreviewModal()" aria-label="Close modal">&times;</button>
        </div>
        <div style="flex: 1 1 auto; overflow: hidden; background: #334155; min-height: 0; height: 100%; display: flex;">
            <iframe id="kp7PreviewIframe" loading="lazy" style="width: 100%; height: 100%; border: none; background: #334155;"></iframe>
        </div>
        <div class="modal-actions" style="padding: 12px 24px; border-top: 1px solid #e2e8f0; background: #f8fafc; margin-top: 0; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-shrink: 0;">
            <div style="font-size: 0.82rem; color: #64748b;">
                Official Katarungang Pambarangay Complaint Document
            </div>
            <div style="display: flex; gap: 8px; align-items: center;">
                <a id="btnDownloadKp7Pdf" href="#" class="btn-pdf-chip" download style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; text-decoration: none; font-size: 0.85rem;">
                    <span>PDF</span>
                </a>
                <button type="button" class="btn-create" onclick="printKp7Iframe()" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 18px; font-weight: 600;">
                    Print Form
                </button>
                <button type="button" class="btn-secondary" onclick="closeKp7DigitalPreviewModal()">Close</button>
            </div>
        </div>
    </div>
</div>

<!-- Official KP Form preview modal is included once below via kp-form-preview-modal.php -->

<!-- Modal: Upload / Replace Handwritten KP Form 7 Scan -->
<div id="kp7UploadScanModal" class="modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="uploadScanModalTitle">
    <div class="modal-content" style="max-width: 520px; padding: 24px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);">
        <div class="modal-header" style="margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center; border-bottom: none; padding-bottom: 0;">
            <div style="display: flex; align-items: center; gap: 10px;">
                
                <h2 id="uploadScanModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Upload Handwritten KP Form 7</h2>
            </div>
            <button type="button" class="close-btn" onclick="closeUploadScanModal()">&times;</button>
        </div>
        <form id="uploadScanForm" onsubmit="submitScanUpload(event)">
            <input type="hidden" name="complaint_id" value="<?php echo $complaintId; ?>">
            <p style="font-size: 0.88rem; color: #475569; margin: 0 0 16px; line-height: 1.5;">
                Upload a scanned copy or clear photo of the physical handwritten KP Form 7. Accepted file formats: <strong>PDF, JPG, JPEG, PNG</strong> (max 25 MB).
            </p>
            <div class="form-group" style="margin-bottom: 14px;">
                <label for="scanFileInput" style="font-weight: 600; font-size: 0.88rem;">Select Document File <span class="required-mark">*</span></label>
                <input type="file" id="scanFileInput" name="scan_file" accept=".pdf,image/jpeg,image/png" required style="padding: 8px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                <div id="scanFileDetails" style="display:none; font-size: 0.8rem; color: #059669; margin-top: 6px; font-weight: 600;"></div>
            </div>
            <div class="form-group" style="margin-bottom: 18px;">
                <label for="scanReplacementReason" style="font-weight: 600; font-size: 0.88rem;">Reason for Upload / Replacement <span class="optional-label">Optional</span></label>
                <input type="text" id="scanReplacementReason" name="replacement_reason" placeholder="e.g. Initial intake scan, corrected copy, signed document" style="padding: 8px 12px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
            </div>
            <div id="scanUploadError" class="alert alert-danger" style="display:none; margin-bottom: 14px; font-size: 0.84rem; padding: 8px 12px;"></div>
            <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 0;">
                <button type="button" class="btn-secondary" onclick="closeUploadScanModal()">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitScanUpload">Upload Document</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: KP Form 7 Scan Version History -->
<div id="kp7ScanHistoryModal" class="modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="historyModalTitle">
    <div class="modal-content" style="max-width: 680px; max-height: calc(100vh - 60px); display: flex; flex-direction: column; padding: 0; border-radius: 12px; overflow: hidden; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);">
        <div class="modal-header" style="padding: 16px 24px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #ffffff;">
            <div style="display: flex; align-items: center; gap: 10px;">
                
                <h2 id="historyModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">KP Form 7 Scan Version History</h2>
            </div>
            <button type="button" class="close-btn" onclick="closeScanHistoryModal()">&times;</button>
        </div>
        <div id="scanHistoryBody" style="overflow-y: auto; padding: 20px 24px; flex: 1 1 auto; max-height: 60vh;">
            <div style="text-align: center; color: #64748b; padding: 20px;">Loading version history...</div>
        </div>
        <div class="modal-actions" style="padding: 12px 24px; border-top: 1px solid #e2e8f0; background: #f8fafc; margin-top: 0; display: flex; justify-content: flex-end;">
            <button type="button" class="btn-secondary" onclick="closeScanHistoryModal()">Close</button>
        </div>
    </div>
</div>

<!-- Modal 1: Paanyaya Document Preview Modal -->
<div id="paanyayaPreviewModal" class="modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="paanyayaModalTitle">
    <div class="modal-content" style="max-width: 900px; width: 95%; height: 90vh; display: flex; flex-direction: column; padding: 0; border-radius: 12px; overflow: hidden; box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25);">
        <div class="modal-header" style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; background: #ffffff;">
            <div style="display: flex; align-items: center; gap: 10px;">
                
                <div>
                    <h2 id="paanyayaModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Official Paanyaya (Invitation Letter) Preview</h2>

                </div>
            </div>
            <div style="display: flex; align-items: center; gap: 10px;">
                <button type="button" class="btn-sm btn-outline-sm" onclick="printPaanyayaIframe()" style="display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 6px;">
                    Print
                </button>
                <button type="button" class="close-btn" onclick="closePaanyayaPreviewModal()">&times;</button>
            </div>
        </div>
        <div style="flex: 1 1 auto; background: #475569; position: relative;">
            <iframe id="paanyayaPreviewIframe" loading="lazy" style="width: 100%; height: 100%; border: none; background: #475569;"></iframe>
        </div>
        <div class="modal-actions" style="padding: 12px 20px; border-top: 1px solid #e2e8f0; background: #f8fafc; margin-top: 0; display: flex; justify-content: flex-end; align-items: center; gap: 10px;">
                <button type="button" class="btn-secondary" onclick="closePaanyayaPreviewModal()">Close</button>
        </div>
    </div>
</div>

<!-- Modal 2: Schedule / Update Paanyaya Modal -->
<div id="paanyayaScheduleModal" class="modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="scheduleModalTitle">
    <div class="modal-content" style="max-width: 560px; padding: 24px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);">
        <div class="modal-header" style="margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center; border-bottom: none; padding-bottom: 0;">
            <div style="display: flex; align-items: center; gap: 10px;">
                
                <h2 id="scheduleModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Schedule Paanyaya Session</h2>
            </div>
            <button type="button" class="close-btn" onclick="closePaanyayaScheduleModal()">&times;</button>
        </div>
        <form id="paanyayaScheduleForm" onsubmit="submitSchedulePaanyaya(event)">
            <input type="hidden" name="complaint_id" value="<?php echo $complaintId; ?>">
            <p style="font-size: 0.88rem; color: #475569; margin: 0 0 16px; line-height: 1.5;">
                Issue an official <strong>Paanyaya (Informal Invitation)</strong> for the parties to appear at the Barangay Hall for an informal dialogue before formal case docketing.
            </p>
            <div class="form-row-2" style="margin-bottom: 12px;">
                <div class="form-group">
                    <label for="modalPaanyayaDate" style="font-weight: 600; font-size: 0.85rem;">Dialogue Date <span class="required-mark">*</span></label>
                    <input type="date" id="modalPaanyayaDate" name="invitation_date" min="<?= date('Y-m-d') ?>" required style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                </div>
                <div class="form-group">
                    <label for="modalPaanyayaTime" style="font-weight: 600; font-size: 0.85rem;">Dialogue Time <span class="required-mark">*</span></label>
                    <input type="time" id="modalPaanyayaTime" name="invitation_time" min="08:00" max="17:00" value="14:00" required style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                </div>
            </div>
            <div class="form-group" style="margin-bottom: 12px;">
                <label for="modalPaanyayaVenue" style="font-weight: 600; font-size: 0.85rem;">Venue</label>
                <input type="text" id="modalPaanyayaVenue" name="venue" value="Tanggapan ng Barangay Tumana" style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
            </div>
            <div class="form-group" style="margin-bottom: 12px;">
                <label for="modalPaanyayaInvitee" style="font-weight: 600; font-size: 0.85rem;">Invitee Name (Person Being Invited)</label>
                <input type="text" id="modalPaanyayaInvitee" name="invitee_name" placeholder="Name of person being invited..." style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
            </div>
            <input type="hidden" id="modalPaanyayaHasSig" name="has_e_signature" value="1">
            <div id="paanyayaScheduleError" class="alert alert-danger" style="display:none; margin-bottom: 14px; font-size: 0.84rem; padding: 8px 12px;"></div>
            <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 0;">
                <button type="button" class="btn-secondary" onclick="closePaanyayaScheduleModal()">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitPaanyayaSchedule" style="background: #16a34a; border-color: #16a34a;">Issue Paanyaya</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal 3: Paanyaya Hearing Outcome Modal -->
<div id="paanyayaOutcomeModal" class="modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="outcomeModalTitle">
    <div class="modal-content" style="max-width: 580px; padding: 24px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);">
        <div class="modal-header" style="margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center; border-bottom: none; padding-bottom: 0;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <span id="outcomeModalIcon" style="font-size: 1.3rem;"></span>
                <h2 id="outcomeModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Record Paanyaya Outcome</h2>
            </div>
            <button type="button" class="close-btn" onclick="closePaanyayaOutcomeModal()">&times;</button>
        </div>
        <form id="paanyayaOutcomeForm" onsubmit="submitPaanyayaOutcome(event)">
            <input type="hidden" id="outcomePaanyayaId" name="paanyaya_id" value="">
            <input type="hidden" id="outcomeComplaintId" name="complaint_id" value="">
            <input type="hidden" id="outcomeActionType" name="outcome" value="Resolved">

            <div id="outcomeResolvedNotice" style="display:none; margin-bottom: 16px; background: #f0fdf4; border: 1px solid #86efac; border-radius: 8px; padding: 12px 14px; font-size: 0.88rem; color: #166534;">
                <strong>Informal Amicable Resolution:</strong>
                <p style="margin: 4px 0 0;">Parties reached an understanding during informal dialogue. The complaint will be closed without starting formal statutory court deadlines.</p>
            </div>

            <div id="outcomeEscalateNotice" style="display:none; margin-bottom: 16px; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 12px 14px; font-size: 0.88rem; color: #991b1b;">
                <strong>Escalate to Formal Docketing (KP Form 7 &amp; 9):</strong>
                <p style="margin: 4px 0 0;">Dialogue failed or respondent failed to attend. The system will assign an official Case Number, set stage to Mediation, and generate KP Form 7 Complaint and KP Form 9 Summons.</p>
            </div>

            <!-- Escalation 1st Mediation Hearing Picker (Visible ONLY on Escalate) -->
            <div id="escalationScheduleSection" style="display: none; background: #f8fafc; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 14px; margin-bottom: 16px;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; flex-wrap: wrap; gap: 6px;">
                    <h4 style="margin: 0; font-size: 0.92rem; color: #0f172a; font-weight: 700;">1st Formal Mediation Hearing Schedule</h4>
                    <span style="font-size: 0.72rem; background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 2px 8px; border-radius: 9999px; font-weight: 700;">
                        <?= htmlspecialchars($medDaysLabel) ?> · <?= htmlspecialchars($medVenue) ?> (Max <?= $dailyHearingCapacity ?>/Day)
                    </span>
                </div>
                <div class="form-row-2">
                    <div class="form-group">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                            <label for="escalationMedDate" style="font-weight: 600; font-size: 0.82rem; margin: 0;">Mediation Date (<?= htmlspecialchars($medDaysLabel) ?>) <span class="required-mark">*</span></label>
                            <span id="escalationCapacityBadge" class="badge-capacity" style="font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 9999px; background: #e2e8f0; color: #475569;">
                                Checking...
                            </span>
                        </div>
                        <input type="date" id="escalationMedDate" name="mediation_date" min="<?= date('Y-m-d') ?>" style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                    </div>
                    <div class="form-group">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                            <label for="escalationMedTime" style="font-weight: 600; font-size: 0.82rem; margin: 0;">Target Call Time (<?= date('g:i A', strtotime($medHoursStart)) ?> - <?= date('g:i A', strtotime($medHoursEnd)) ?>) <span class="required-mark">*</span></label>
                            <span style="font-size: 0.72rem; color: #64748b;">15-min intervals</span>
                        </div>
                        <input type="time" id="escalationMedTime" name="mediation_time" min="<?= $medHoursStart ?>" max="<?= $medHoursEnd ?>" step="900" value="<?= $medHoursStart ?>" style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                        <div style="display: flex; flex-wrap: wrap; gap: 4px; margin-top: 5px;">
                            <button type="button" class="btn-slot-chip" onclick="document.getElementById('escalationMedTime').value='13:00'; document.getElementById('escalationMedTime').dispatchEvent(new Event('change'));" style="font-size: 0.7rem; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer;">1:00 PM</button>
                            <button type="button" class="btn-slot-chip" onclick="document.getElementById('escalationMedTime').value='13:15'; document.getElementById('escalationMedTime').dispatchEvent(new Event('change'));" style="font-size: 0.7rem; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer;">1:15 PM</button>
                            <button type="button" class="btn-slot-chip" onclick="document.getElementById('escalationMedTime').value='13:30'; document.getElementById('escalationMedTime').dispatchEvent(new Event('change'));" style="font-size: 0.7rem; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer;">1:30 PM</button>
                            <button type="button" class="btn-slot-chip" onclick="document.getElementById('escalationMedTime').value='13:45'; document.getElementById('escalationMedTime').dispatchEvent(new Event('change'));" style="font-size: 0.7rem; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer;">1:45 PM</button>
                            <button type="button" class="btn-slot-chip" onclick="document.getElementById('escalationMedTime').value='14:00'; document.getElementById('escalationMedTime').dispatchEvent(new Event('change'));" style="font-size: 0.7rem; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer;">2:00 PM</button>
                            <button type="button" class="btn-slot-chip" onclick="document.getElementById('escalationMedTime').value='14:30'; document.getElementById('escalationMedTime').dispatchEvent(new Event('change'));" style="font-size: 0.7rem; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer;">2:30 PM</button>
                            <button type="button" class="btn-slot-chip" onclick="document.getElementById('escalationMedTime').value='15:00'; document.getElementById('escalationMedTime').dispatchEvent(new Event('change'));" style="font-size: 0.7rem; padding: 2px 6px; border: 1px solid #cbd5e1; border-radius: 4px; background: #fff; cursor: pointer;">3:00 PM</button>
                        </div>
                    </div>
                </div>
                <div class="form-group" style="margin-top: 8px;">
                    <label for="escalationMedVenue" style="font-weight: 600; font-size: 0.82rem;">Hearing Venue</label>
                    <input type="text" id="escalationMedVenue" name="venue" value="<?= htmlspecialchars($medVenue) ?>" readonly style="padding: 8px 10px; font-size: 0.88rem; background: #f1f5f9; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                </div>

                <!-- Live Day Docket Peek -->
                <div id="escalationDocketPeek" style="margin-top: 10px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px;">
                    <div style="font-size: 0.78rem; font-weight: 700; color: #334155; margin-bottom: 6px; display: flex; align-items: center; justify-content: space-between;">
                        <span>📋 Mediation Docket Call (<?= htmlspecialchars($medVenue) ?>)</span>
                        <span id="escalationDocketCount" style="font-size: 0.72rem; color: #64748b;">0 sessions</span>
                    </div>
                    <div id="escalationDocketList" style="font-size: 0.8rem; color: #64748b; line-height: 1.4;">
                        Select a mediation date to peek existing docket calls.
                    </div>
                </div>

                <!-- Inline Overlap Conflict Alert -->
                <div id="escalationConflictAlert" class="alert alert-danger" style="display: none; margin-top: 10px; padding: 8px 12px; font-size: 0.82rem; border-radius: 6px; background-color: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5;"></div>
            </div>

            <div class="form-group" style="margin-bottom: 16px;">
                <label for="outcomeNotes" style="font-weight: 600; font-size: 0.85rem;">Dialogue &amp; Proceedings Notes <span class="required-mark">*</span></label>
                <textarea id="outcomeNotes" name="resolution_notes" rows="3" required placeholder="Describe dialogue outcome, reasons for escalation or terms of informal settlement..." style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;"></textarea>
            </div>

            <div id="paanyayaOutcomeError" class="alert alert-danger" style="display:none; margin-bottom: 14px; font-size: 0.84rem; padding: 8px 12px;"></div>

            <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 0;">
                <button type="button" class="btn-secondary" onclick="closePaanyayaOutcomeModal()">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitPaanyayaOutcome">Confirm Outcome</button>
            </div>
        </form>
    </div>
</div>





<!-- ===================================================================
     MODALS FOR PAANYAYA 1 & 2 WORKFLOW & OFFICER'S RETURN TRACKING
     =================================================================== -->

<!-- Modal 1: Issue Paanyaya Stage Modal (Paanyaya 1 or Paanyaya 2) -->
<div id="issuePaanyayaStageModal" class="modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="issueStageModalHeading">
    <div class="modal-content" style="max-width: 580px; padding: 24px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);">
        <div class="modal-header" style="margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center; border-bottom: none; padding-bottom: 0;">
            <div style="display: flex; align-items: center; gap: 10px;">
                
                <div>
                    <h2 id="issueStageModalHeading" style="font-size: 1.18rem; font-weight: 800; color: #0f172a; margin: 0;">Issue Paanyaya 1</h2>
                    <span id="issueStageModalSub" style="font-size: 0.8rem; color: #64748b;">First Preliminary Invitation (Informal Dialogue)</span>
                </div>
            </div>
            <button type="button" class="close-btn" onclick="closeIssuePaanyayaStageModal()">&times;</button>
        </div>
        <form id="issuePaanyayaStageForm" onsubmit="submitIssuePaanyayaStage(event)">
            <input type="hidden" name="complaint_id" value="<?php echo $complaintId; ?>">
            <input type="hidden" id="issueStageType" name="stage_type" value="Paanyaya 1">

            <p style="font-size: 0.86rem; color: #475569; margin: 0 0 16px; line-height: 1.5;">
                Prepare and issue an official preliminary invitation letter to invite the respondent to an informal dialogue before formal case docketing.
            </p>

            <div class="form-row-2" style="margin-bottom: 12px;">
                <div class="form-group">
                    <label for="issueStageDate" style="font-weight: 600; font-size: 0.84rem;">Dialogue Date <span class="required-mark">*</span></label>
                    <input type="date" id="issueStageDate" name="invitation_date" min="<?= date('Y-m-d') ?>" required style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                </div>
                <div class="form-group">
                    <label for="issueStageTime" style="font-weight: 600; font-size: 0.84rem;">Dialogue Time <span class="required-mark">*</span></label>
                    <input type="time" id="issueStageTime" name="invitation_time" min="08:00" max="17:00" value="14:00" required style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                </div>
            </div>

            <div class="form-group" style="margin-bottom: 12px;">
                <label for="issueStageInvitee" style="font-weight: 600; font-size: 0.84rem;">Invitee Name (Person Being Invited)</label>
                <input type="text" id="issueStageInvitee" name="invitee_name" placeholder="Name of person being invited..." style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
            </div>

            <div class="form-group" style="margin-bottom: 12px;">
                <label for="issueStageVenue" style="font-weight: 600; font-size: 0.84rem;">Venue</label>
                <input type="text" id="issueStageVenue" name="venue" value="Tanggapan ng Barangay Tumana" style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
            </div>

            <input type="hidden" id="issueStageHasSig" name="has_e_signature" value="1">

            <div id="issueStageError" class="alert alert-danger" style="display:none; margin-bottom: 14px; font-size: 0.84rem; padding: 8px 12px;"></div>

            <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 0;">
                <button type="button" class="btn-secondary" onclick="closeIssuePaanyayaStageModal()">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitIssueStage" style="background: #16a34a; border-color: #16a34a;">Issue Invitation &amp; Generate Letter</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal 5: Authorized Lupon Review Modal (Exhausted Attempts / Transition Override) -->
<div id="reviewPaanyayaModal" class="modal" style="display:none;" role="dialog" aria-modal="true" aria-labelledby="rpmModalHeading">
    <div class="modal-content" style="max-width: 580px; padding: 24px; border-radius: 12px; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.15);">
        <div class="modal-header" style="margin-bottom: 14px; display: flex; justify-content: space-between; align-items: center; border-bottom: none; padding-bottom: 0;">
            <div style="display: flex; align-items: center; gap: 10px;">
                
                <div>
                    <h2 id="rpmModalHeading" style="font-size: 1.18rem; font-weight: 800; color: #0f172a; margin: 0;">Authorized Lupon Review Decision</h2>
                    <span id="rpmModalSub" style="font-size: 0.8rem; color: #64748b;">Review for Paanyaya 1</span>
                </div>
            </div>
            <button type="button" class="close-btn" onclick="closePaanyayaReviewModal()">&times;</button>
        </div>

        <form id="reviewPaanyayaForm" onsubmit="submitPaanyayaReview(event)">
            <input type="hidden" name="complaint_id" value="<?php echo $complaintId; ?>">
            <input type="hidden" id="rpmStageType" name="stage_type" value="Paanyaya 1">

            <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 0.86rem; color: #991b1b; line-height: 1.45;">
                <strong>Safeguard Notice:</strong> All six (6) delivery attempts have been exhausted without successful service. The system does not automatically advance or issue summons. An authorized Lupon officer must review and decide the next procedural action.
            </div>

            <div class="form-group" style="margin-bottom: 14px;">
                <label for="rpmDecision" style="font-weight: 600; font-size: 0.84rem;">Authorized Review Determination <span class="required-mark">*</span></label>
                <select id="rpmDecision" name="decision" required style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;">
                    <option value="">-- Select Procedural Decision --</option>
                    <option value="Approved for Paanyaya 2">Authorize Paanyaya 2 (Proceed to Second Preliminary Invitation)</option>
                    <option value="Approved for Summons">Authorize Formal Summons (Escalate to 1st Mediation Summons)</option>
                    <option value="Case Closed">Close Case (Administratively Dismissed / Dropped)</option>
                </select>
            </div>

            <div class="form-group" style="margin-bottom: 16px;">
                <label for="rpmReviewNotes" style="font-weight: 600; font-size: 0.84rem;">Review Notes &amp; Official Justification <span class="required-mark">*</span></label>
                <textarea id="rpmReviewNotes" name="review_notes" rows="3" required placeholder="State official reasons, review findings, and Lupon instructions for this decision..." style="padding: 8px 10px; font-size: 0.88rem; border: 1px solid #cbd5e1; border-radius: 6px; width: 100%;"></textarea>
            </div>

            <div id="rpmErrorBox" class="alert alert-danger" style="display:none; margin-bottom: 14px; font-size: 0.84rem; padding: 8px 12px;"></div>

            <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 0;">
                <button type="button" class="btn-secondary" onclick="closePaanyayaReviewModal()">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitReview" style="background: #dc2626; border-color: #dc2626;">Confirm Decision</button>
            </div>
        </form>
    </div>
</div>

<!-- Modal 6: Proof of Service Lightbox Viewer -->
<div id="paanyayaProofLightboxModal" class="modal" style="display:none; z-index: 10000;" role="dialog" aria-modal="true" aria-labelledby="plbTitle">
    <div class="modal-content" style="max-width: 800px; padding: 20px; border-radius: 12px; background: #ffffff;">
        <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; padding-bottom: 0; border: none;">
            <h3 id="plbTitle" style="margin: 0; font-size: 1.1rem; color: #0f172a; font-weight: 700;">Proof of Service Attachment</h3>
            <button type="button" class="close-btn" onclick="closePaanyayaProofLightbox()">&times;</button>
        </div>
        <div style="text-align: center; max-height: calc(85vh - 120px); overflow: auto; background: #0f172a; border-radius: 8px; padding: 10px;">
            <img id="plbImage" src="" alt="Proof of Service" style="max-width: 100%; max-height: 70vh; object-fit: contain; border-radius: 4px;">
            <div id="plbPdfContainer" style="display: none; padding: 20px; color: #ffffff;">
                <p>This proof is a PDF document.</p>
                <a id="plbPdfLink" href="#" target="_blank" class="btn-create" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px;">
                    Open PDF in New Window
                </a>
            </div>
        </div>
        <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 14px;">
            <a id="plbDownloadBtn" href="#" download class="btn-case-outline" style="text-decoration: none;">Download File</a>
            <button type="button" class="btn-secondary" onclick="closePaanyayaProofLightbox()">Close</button>
        </div>
    </div>
</div>

<?php include __DIR__ . '/../../layouts/summons-preview-modal.php'; ?>

<!-- ========================================== -->
<!-- MODAL: Schedule Hearing Session (Mediation / Conciliation) -->
<!-- ========================================== -->
<div id="wsScheduleModal" class="modal" style="display: none;">
    <div class="modal-content" style="max-width: 580px; max-height: 90vh; display: flex; flex-direction: column; padding: 0; border-radius: 10px; overflow: hidden;">
        <div class="modal-header" style="padding: 16px 24px; border-bottom: 1px solid #e2e8f0; background: #fff; margin-bottom: 0; flex-shrink: 0; display: flex; justify-content: space-between; align-items: center;">
            <h2 id="wsSchedModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Schedule Hearing Session</h2>
            <button type="button" class="close-btn" onclick="closeEmbeddedScheduleModal()">&times;</button>
        </div>
        <form id="wsScheduleForm" onsubmit="submitEmbeddedSchedule(event)" style="display: flex; flex-direction: column; overflow: hidden; margin: 0;">
            <input type="hidden" id="schedHearingType" value="Mediation">
            <input type="hidden" id="schedComplaintId" value="<?php echo (int) $complaintId; ?>">
            <input type="hidden" id="schedCaseId" value="">
            <input type="hidden" id="schedExistingHearingId" value="">
            <div class="modal-body" style="padding: 18px 24px; overflow-y: auto; flex: 1;">
                <p id="wsSchedModalSubtitle" style="color: #64748b; font-size: 0.85rem; margin-top: 0; margin-bottom: 14px; line-height: 1.45;">
                    Enter the date and time to schedule the hearing session. Regular Lupon hearing hours are 8:00 AM to 5:00 PM (Monday to Friday).
                </p>

                <div class="form-group" style="margin-bottom: 14px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                        <label for="schedDate" style="margin-bottom: 0; font-weight: 700; color: #1e293b;">
                            <span id="schedDateLabel">Hearing Date</span>
                        </label>
                        <span id="schedWindowStatutoryBadge" style="font-size: 0.72rem; background: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe; padding: 2px 8px; border-radius: 9999px; font-weight: 600;">
                            15-Working-Day Window (RA 7160 Sec. 410)
                        </span>
                    </div>

                    <input type="date" id="schedDate" name="hearing_date" min="<?= date('Y-m-d') ?>" required onchange="handleSchedDateChange(this.value)" style="margin-bottom: 8px; width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.88rem; box-sizing: border-box; background: #fff;">

                    <!-- Visual 15-Working-Day Calendar & Capacity Strip -->
                    <div id="schedVisualDatePickerContainer" style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; margin-top: 6px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; font-size: 0.78rem; flex-wrap: wrap; gap: 6px;">
                            <span id="schedVisualDeckTitle" style="font-weight: 700; color: #334155; text-transform: uppercase; letter-spacing: 0.03em; font-size: 0.74rem;">
                                AVAILABLE MEDIATION DAYS (<?= htmlspecialchars(strtoupper($medDaysLabel ?? 'TUESDAYS')) ?> ONLY):
                            </span>
                            <div style="display: flex; gap: 10px; font-size: 0.72rem; flex-wrap: wrap;">
                                <span style="display: inline-flex; align-items: center; gap: 4px; color: #166534;"><span style="width: 8px; height: 8px; border-radius: 50%; background: #22c55e;"></span> Available</span>
                                <span style="display: inline-flex; align-items: center; gap: 4px; color: #991b1b;"><span style="width: 8px; height: 8px; border-radius: 50%; background: #ef4444;"></span> 8/8 Full</span>
                                <span style="display: inline-flex; align-items: center; gap: 4px; color: #64748b;"><span style="width: 8px; height: 8px; border-radius: 50%; background: #94a3b8;"></span> Outside 15d</span>
                            </div>
                        </div>

                        <!-- Scrollable Day Cards Grid -->
                        <div id="schedVisualDayGrid" style="display: grid; grid-template-columns: repeat(auto-fill, minmax(76px, 1fr)); gap: 6px; max-height: 155px; overflow-y: auto; padding: 4px 2px;">
                            <div style="text-align: center; color: #64748b; font-size: 0.78rem; padding: 12px; grid-column: 1 / -1;">
                                Loading statutory 15-working-day availability &amp; capacity...
                            </div>
                        </div>
                        <div id="schedVisualDateStatusNotice" style="margin-top: 6px; font-size: 0.75rem; color: #64748b; line-height: 1.4;"></div>
                    </div>
                </div>

                <!-- Existing Sessions on selected date -->
                <div id="schedDaySchedulesWrap" style="display: none; margin-bottom: 14px; padding: 10px 12px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; font-size: 0.84rem;">
                    <div style="font-weight: 600; color: #334155; margin-bottom: 4px; display: flex; align-items: center; justify-content: space-between;">
                        <span>Scheduled Hearings on this Date:</span>
                        <span id="schedDaySlotsCount" style="font-size: 0.72rem; background: #e2e8f0; color: #475569; padding: 2px 7px; border-radius: 9999px; font-weight: 600;">0</span>
                    </div>
                    <div id="schedDaySlotsList" style="color: #64748b; font-size: 0.82rem; line-height: 1.5;">
                        No other hearings scheduled on this day.
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; flex-wrap: wrap; gap: 6px;">
                        <label for="schedTime" style="margin-bottom: 0; font-weight: 700; color: #1e293b;"><span id="schedTimeLabel">Hearing Time</span></label>
                        <span style="font-size: 0.72rem; color: #0369a1; background: #e0f2fe; padding: 2px 8px; border-radius: 9999px; font-weight: 600;">Select Available Time Slot</span>
                    </div>
                    <div id="schedTimeSlotsGrid" style="display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 6px; margin-bottom: 8px;"></div>
                    <input type="time" id="schedTime" name="hearing_time" value="<?= htmlspecialchars($medHoursStart) ?>" min="<?= htmlspecialchars($medHoursStart) ?>" max="<?= htmlspecialchars($medHoursEnd) ?>" step="900" required onchange="handleSchedTimeChange()" style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.88rem; box-sizing: border-box; background: #fff;">
                    <small id="schedTimeHint" class="field-hint" style="color: #64748b; font-size: 0.75rem; display: block; margin-top: 4px;">Designated Mediation session window: <?= htmlspecialchars($medStartFmt) ?> – <?= htmlspecialchars($medEndFmt) ?> (<?= htmlspecialchars($medDaysLabel ?? 'Tuesdays') ?>). Standard duration: <?= (int) $medDefaultDuration ?> mins (max <?= (int) $medMaxDuration ?> mins).</small>
                </div>

                <!-- Conflict Alert Box -->
                <div id="schedScheduleConflictAlert" class="alert alert-danger" style="display: none; margin: 0 0 14px; padding: 10px 12px; font-size: 0.84rem; border-radius: 6px; background-color: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; line-height: 1.4;">
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="schedVenue">Venue</label>
                    <input type="text" id="schedVenue" name="venue" maxlength="255" value="<?= htmlspecialchars($medVenue) ?>" readonly required style="background: #f8fafc; cursor: not-allowed; width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.88rem; box-sizing: border-box;">
                    <small style="color: #64748b; font-size: 0.75rem; display: block; margin-top: 4px;">Hearing sessions are conducted in <?= htmlspecialchars($medVenue) ?>.</small>
                </div>

                <div class="form-group" style="margin-bottom: 6px;">
                    <label for="schedRemarks">Remarks <span class="optional-label">Optional</span></label>
                    <textarea id="schedRemarks" name="remarks" maxlength="5000" rows="2" placeholder="Optional hearing instructions or notes..." style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.84rem; box-sizing: border-box;"></textarea>
                </div>

                <?php if ($canAuthorizePastDate): ?>
                <div class="form-group" style="margin-top: 10px;">
                    <label for="schedPastDateExceptionReason">Administrator past-date exception reason</label>
                    <textarea id="schedPastDateExceptionReason" rows="2" maxlength="2000" placeholder="Required only when scheduling a past date or time (10–2,000 characters)." style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.84rem; box-sizing: border-box;"></textarea>
                    <small style="color: #64748b; font-size: 0.75rem;">The reason is saved with the hearing and audit history.</small>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-actions" style="padding: 12px 24px; border-top: 1px solid #e2e8f0; background: #f8fafc; margin-top: 0; flex-shrink: 0; display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" class="btn-secondary" onclick="closeEmbeddedScheduleModal()">Cancel</button>
                <button type="submit" class="btn-create" id="submitSchedBtn">Save Schedule</button>
            </div>
            <p id="schedMessage" role="status" style="margin: 0; padding: 0 24px 8px; font-size: 0.84rem;"></p>
        </form>
    </div>
</div>

<!-- ========================================== -->
<!-- MODAL: Quick Hearing Session Attendance -->
<!-- ========================================== -->
<div id="wsAttendanceModal" class="modal" style="display: none;">
    <div class="modal-content" style="max-width: 650px; max-height: 90vh; display: flex; flex-direction: column; padding: 0; border-radius: 10px; overflow: hidden;">
        <div class="modal-header" style="padding: 16px 24px; border-bottom: 1px solid #e2e8f0; background: #fff; margin-bottom: 0; flex-shrink: 0; display: flex; justify-content: space-between; align-items: center;">
            <h2 id="wsAttModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Quick Attendance</h2>
            <button type="button" class="close-btn" onclick="closeEmbeddedAttendanceModal()">&times;</button>
        </div>
        <div id="wsAttModalBody" style="padding: 18px 24px; overflow-y: auto; flex: 1;">
            <div class="empty-detail-state">Loading attendance records...</div>
        </div>
    </div>
</div>

<!-- ========================================== -->
<!-- MODAL: Record Stage Procedural Outcome    -->
<!-- ========================================== -->
<div id="wsRecordOutcomeModal" class="modal" style="display: none;">
    <div class="modal-content" style="max-width: 520px; border-radius: 10px; padding: 24px;">
        <div class="modal-header" style="margin-bottom: 16px;">
            <h2 id="wsOutcomeModalTitle" style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Record Stage Outcome</h2>
            <button type="button" class="close-btn" onclick="closeEmbeddedRecordOutcomeModal()">&times;</button>
        </div>
        <form onsubmit="submitEmbeddedRecordOutcome(event)">
            <input type="hidden" id="stageOutcomeType" value="Mediation">
            <p style="margin: 0 0 16px; font-size: 0.86rem; color: #475569; line-height: 1.5;">
                Select the formal procedural determination for this stage.
            </p>
            <div class="form-group" style="margin-bottom: 14px;">
                <label for="stageOutcomeSelect" style="font-weight: 600; font-size: 0.84rem; display: block; margin-bottom: 6px;">Procedural Outcome <span class="required-mark" style="color: #dc2626;">*</span></label>
                <select id="stageOutcomeSelect" required onchange="handleEmbeddedStageOutcomeChange(this.value)" style="width: 100%; padding: 9px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem;">
                    <option value="Settled">Settled — Parties Reached Amicable Settlement (KP Form 16)</option>
 <option value="Arbitration">Arbitration — Parties Agreed to Binding Arbitration (KP Form 14)</option>
                    <option value="Unsuccessful">Unsuccessful — Impasse / Referred to Next Stage</option>
                    <option value="Dismissed">Dismissed — Complainant Wilfully Failed to Appear</option>
                    <option value="Repudiated">Repudiated — Settlement Repudiated by Party</option>
                </select>
            </div>
                        <div id="stageOutcomeArbitrationBanner" style="display: none; background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; padding: 12px 14px; margin-bottom: 14px;">
                <strong style="color: #92400e; font-size: 0.88rem; display: block;">Parties Agreed to Voluntary Arbitration (KP Form 14)</strong>
                <p style="margin: 4px 0 10px; font-size: 0.82rem; color: #78350f;">
                    Both parties have voluntarily agreed in writing to submit their dispute to binding arbitration under RA 7160 Sec. 413.
                </p>
                <button type="button" class="btn-create" onclick="submitEmbeddedRecordOutcome(event)" style="background: #d97706; border-color: #d97706; font-size: 0.82rem; padding: 6px 14px;">Issue Arbitration &rarr;</button>
            </div>
<div class="form-group" style="margin-bottom: 18px;">
                <label for="stageOutcomeRemarks" style="font-weight: 600; font-size: 0.84rem; display: block; margin-bottom: 6px;">Determination Notes / Remarks <span class="optional-label" style="color: #64748b; font-weight: 400;">Optional</span></label>
                <textarea id="stageOutcomeRemarks" rows="3" placeholder="Summary of agreements reached, reasons for failure, or basis of determination..." style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.84rem; box-sizing: border-box;"></textarea>
            </div>
            <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px;">
                <button type="button" class="btn-secondary" onclick="closeEmbeddedRecordOutcomeModal()">Cancel</button>
                <button type="submit" class="btn-create" id="submitOutcomeBtn">Confirm &amp; Record Outcome</button>
            </div>
        </form>
    </div>
</div>

<!-- ========================================== -->
<!-- MODAL: Refer to Pangkat Tagapagkasundo    -->
<!-- ========================================== -->
<div id="wsReferPangkatModal" class="modal" style="display: none;">
    <div class="modal-content" style="max-width: 620px; border-radius: 10px; padding: 24px;">
        <div class="modal-header" style="margin-bottom: 16px;">
            <h2 style="font-size: 1.15rem; font-weight: 700; color: #0f172a; margin: 0;">Refer Case to Pangkat ng Tagapagkasundo</h2>
            <button type="button" class="close-btn" onclick="closeEmbeddedReferPangkatModal()">&times;</button>
        </div>
        <form onsubmit="submitEmbeddedReferPangkat(event)">
            <p style="margin: 0 0 16px; font-size: 0.86rem; color: #475569; line-height: 1.5;">
                In accordance with <strong>RA 7160 Section 410(b)</strong>, when mediation before the Punong Barangay fails or the 15-day limit expires, the case is elevated to formal conciliation by constituting the 3-member <strong>Pangkat ng Tagapagkasundo</strong>. This automatically generates <strong>KP Form 10</strong>.
            </p>

            <div class="embedded-referral-step" id="refStep1">
                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="referDate" style="font-weight: 600; font-size: 0.84rem; display: block; margin-bottom: 6px;">Referral / Formation Date <span class="required-mark" style="color: #dc2626;">*</span></label>
                    <input type="date" id="referDate" required style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.88rem; box-sizing: border-box;">
                </div>

                <div class="form-group" style="margin-bottom: 16px;">
                    <label for="referReason" style="font-weight: 600; font-size: 0.84rem; display: block; margin-bottom: 6px;">Referral Justification / Impasse Notes <span class="required-mark" style="color: #dc2626;">*</span></label>
                    <textarea id="referReason" rows="2" required placeholder="Mediation before the Punong Barangay failed to produce an amicable settlement. Referred for formal conciliation before the Pangkat." style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 8px 10px; font-size: 0.84rem; box-sizing: border-box;"></textarea>
                </div>

                <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" class="btn-secondary" onclick="closeEmbeddedReferPangkatModal()">Cancel</button>
                    <button type="button" class="btn-create" onclick="goEmbeddedReferralStep(2)">Continue to panel selection &rarr;</button>
                </div>
            </div>

            <div class="embedded-referral-step" id="refStep2" style="display:none;">
                <!-- BULK PANGKAT GROUP SELECTION (1-Click Assignment) -->
                <div style="background: #f0fdf4; border: 1.5px solid #86efac; border-radius: 8px; padding: 12px 14px; margin-bottom: 14px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <label for="referBulkPangkatSelect" style="font-size: 0.84rem; font-weight: 800; color: #166534; margin: 0; display: inline-flex; align-items: center; gap: 6px;">
                            <span>⚡ One-Click Pangkat Group Selection</span>
                            <span style="font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 9999px; background: #dcfce7; color: #15803d;">Recommended</span>
                        </label>
                        <a href="../settings/index.php?tab=duty-groups" target="_blank" style="font-size: 0.76rem; color: #0284c7; text-decoration: none; font-weight: 600;">
                            ⚙️ Manage Duty Groups &rarr;
                        </a>
                    </div>
                    <select id="referBulkPangkatSelect" onchange="applyEmbeddedBulkPangkatGroup(this.value)" style="padding: 8px 12px; width: 100%; border: 1.5px solid #86efac; border-radius: 6px; font-size: 0.86rem; font-weight: 600; background: #ffffff; color: #0f172a;">
                        <option value="">-- Choose Standing Pangkat Group (e.g. Wednesday Team) --</option>
                    </select>
                    <div id="referBulkGroupInfo" style="display: none; margin-top: 8px; font-size: 0.78rem; color: #166534; background: #dcfce7; padding: 6px 10px; border-radius: 6px; line-height: 1.45;"></div>
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="referSelectionMethod" style="font-weight: 600; font-size: 0.84rem; display: block; margin-bottom: 6px;">Pangkat Selection Method</label>
                    <select id="referSelectionMethod" style="width: 100%; padding: 8px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem;">
                        <option value="Party Agreement">Party Agreement (Parties chose from Lupon)</option>
                        <option value="PB Assignment">Punong Barangay Assignment</option>
                        <option value="Raffle Draw">Raffle Draw (Lots drawn by PB)</option>
                    </select>
                </div>

                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px; margin-bottom: 16px;">
                    <span style="font-size: 0.82rem; font-weight: 700; color: #1e293b; text-transform: uppercase; display: block; margin-bottom: 10px;">
                        Nominate 3 Active Lupon Members
                    </span>
                    <div class="form-group" style="margin-bottom: 10px;">
                        <label for="referChairmanId" style="font-size: 0.82rem; font-weight: 600; display: block; margin-bottom: 4px;">1. Chairperson / Head <span class="required-mark" style="color: #dc2626;">*</span></label>
                        <select id="referChairmanId" required style="width: 100%; padding: 7px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.84rem;"></select>
                    </div>
                    <div class="form-group" style="margin-bottom: 10px;">
                        <label for="referSecretaryId" style="font-size: 0.82rem; font-weight: 600; display: block; margin-bottom: 4px;">2. Pangkat Secretary <span class="required-mark" style="color: #dc2626;">*</span></label>
                        <select id="referSecretaryId" required style="width: 100%; padding: 7px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.84rem;"></select>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="referMemberId" style="font-size: 0.82rem; font-weight: 600; display: block; margin-bottom: 4px;">3. Regular Member <span class="required-mark" style="color: #dc2626;">*</span></label>
                        <select id="referMemberId" required style="width: 100%; padding: 7px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.84rem;"></select>
                    </div>
                </div>
                <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" class="btn-secondary" onclick="goEmbeddedReferralStep(1)">&larr; Back</button>
                    <button type="button" class="btn-create" onclick="goEmbeddedReferralStep(3)">Review referral &rarr;</button>
                </div>
            </div>

            <div class="embedded-referral-step" id="refStep3" style="display:none;">
                <div id="referReviewSummary" style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:8px; padding:14px; margin-bottom:16px; font-size:.85rem; color:#1e3a8a;"></div>
                <p style="margin:0 0 16px; font-size:.84rem; color:#475569; line-height:1.5;">Confirming creates the Pangkat panel, records the 3-day convening deadline, and generates KP Form 10. You will then continue directly in the Conciliation tab to schedule its first hearing.</p>
                <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px;">
                    <button type="button" class="btn-secondary" onclick="goEmbeddedReferralStep(2)">&larr; Back</button>
                    <button type="button" class="btn-secondary" onclick="closeEmbeddedReferPangkatModal()">Cancel</button>
                    <button type="submit" class="btn-create" id="submitReferBtn" style="background: #0369a1; border-color: #0369a1;">Execute Referral &amp; Generate KP Form 10</button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php include __DIR__ . '/../../layouts/transmittal-modal.php'; ?>
<?php include __DIR__ . '/../../layouts/kp-form-preview-modal.php'; ?>
<?php include __DIR__ . '/../../layouts/hearing-session-wizard-modal.php'; ?>

<!-- MODAL: Sworn Statement of Repudiation (KP Form 17 - 2-Panel 50/50 Split-Screen Live Editor) -->
<div id="modalFileRepudiation" class="modal" role="dialog" aria-modal="true" style="display: none; padding: 14px; z-index: 9999;">
    <div class="modal-content" style="max-width: 1380px; width: 96vw; height: 90vh; max-height: 90vh; border-radius: 12px; padding: 0; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 25px 40px -5px rgba(0,0,0,0.35);">
        <div class="modal-header" style="padding: 14px 22px; margin-bottom: 0; border-bottom: 1px solid #e2e8f0; background: #0f172a; color: #f8fafc; display: flex; justify-content: space-between; align-items: center;">
            <div style="display: flex; align-items: center; gap: 12px;">
                <span style="background: rgba(239,68,68,0.2); border: 1px solid rgba(239,68,68,0.5); color: #fca5a5; font-size: 0.7rem; font-weight: 800; padding: 3px 9px; border-radius: 999px;">50/50 LIVE SPLIT EDITOR</span>
                <div>
                    <h2 style="font-size: 1.1rem; font-weight: 800; color: #f8fafc; margin: 0;">
                        File Sworn Repudiation &mdash; KP Form 17 Live Editor
                    </h2>
                    <p style="margin: 2px 0 0; font-size: 0.76rem; color: #94a3b8;">
                        Pagtatwa ng Kasunduan &bull; RA 7160 Section 416 (50% Form Inputs + 50% Real-Time KP Form 17 Paper Preview)
                    </p>
                </div>
            </div>
            <button type="button" class="close-btn" onclick="closeFileRepudiationModal()" style="font-size: 1.6rem; border: none; background: transparent; cursor: pointer; color: #94a3b8;">&times;</button>
        </div>
        <div style="display: grid; grid-template-columns: 50% 50%; flex: 1 1 0; min-height: 0; overflow: hidden;">
            <!-- Left 50%: Form Inputs -->
            <form onsubmit="handleRepudiationSubmit(event)" style="padding: 20px 24px; overflow-y: auto; background: #ffffff; border-right: 1px solid #cbd5e1; display: flex; flex-direction: column;">
                <input type="hidden" id="repudiationSettlementId" name="settlement_id">

                <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; font-size: 0.8rem; color: #991b1b; line-height: 1.45;">
                    <strong>Statutory Notice (RA 7160 Sec. 416):</strong> Any party may, within ten (10) days from execution, repudiate the settlement by filing a sworn statement alleging that consent was vitiated by fraud, violence, or intimidation.
                </div>

                <!-- Filing Party -->
                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="repudiatingPartySelect" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                        Repudiating Party (Naghahain ng Pagtatwa) <span style="color: #dc2626;">*</span>
                    </label>
                    <select id="repudiatingPartySelect" name="repudiated_by" required onchange="syncWorkflowSplitPreview('kp17')" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                        <option value="">— Select Party Filing Repudiation —</option>
                    </select>
                </div>

                <!-- Statutory Grounds -->
                <div class="form-group" style="margin-bottom: 14px;">
                    <label style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 6px;">
                        Statutory Legal Grounds (RA 7160 Sec. 416) <span style="color: #dc2626;">*</span>
                    </label>
                    <div style="display: flex; flex-direction: column; gap: 6px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px 12px; font-size: 0.84rem;">
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="checkbox" name="ground" value="Fraud (Panlilinlang)" onchange="updateRepudiationGroundsText(); syncWorkflowSplitPreview('kp17');">
                            <span><strong>Panlilinlang (Fraud)</strong> &mdash; Misrepresentation of terms or deceit</span>
                        </label>
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="checkbox" name="ground" value="Violence (Karahasan)" onchange="updateRepudiationGroundsText(); syncWorkflowSplitPreview('kp17');">
                            <span><strong>Karahasan (Violence)</strong> &mdash; Physical force, coercion, or assault</span>
                        </label>
                        <label style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="checkbox" name="ground" value="Intimidation (Pananakot)" onchange="updateRepudiationGroundsText(); syncWorkflowSplitPreview('kp17');">
                            <span><strong>Pananakot (Intimidation)</strong> &mdash; Duress, threats, or grave harassment</span>
                        </label>
                    </div>
                </div>

                <!-- Sworn Narrative -->
                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="repudiationReasonText" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                        Sworn Statement / Narrative Details (Salaysay ng Pagtatwa) <span style="color: #dc2626;">*</span>
                    </label>
                    <textarea id="repudiationReasonText" name="repudiation_reason" rows="4" required oninput="syncWorkflowSplitPreview('kp17')" placeholder="State specific acts of fraud, violence, or intimidation that vitiated consent..." style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.85rem; box-sizing: border-box;"></textarea>
                </div>

                <!-- Date of Sworn Statement -->
                <div class="form-group" style="margin-bottom: 18px;">
                    <label for="repudiationDateInput" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                        Date of Sworn Statement (Petsa ng Sinumpaang Salaysay) <span style="color: #dc2626;">*</span>
                    </label>
                    <input type="date" id="repudiationDateInput" name="repudiation_date" required onchange="syncWorkflowSplitPreview('kp17')" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                </div>

                <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: auto; padding-top: 12px; border-top: 1px solid #e2e8f0;">
                    <button type="button" class="btn-secondary" onclick="closeFileRepudiationModal()">Cancel</button>
                    <button type="submit" id="btnSubmitRepudiation" class="btn-create" style="background: #dc2626; border-color: #dc2626;">
                        Submit Sworn Repudiation &rarr;
                    </button>
                </div>
            </form>
            <!-- Right 50%: Live KP Form 17 Paper Preview -->
            <div style="background: #334155; padding: 14px; display: flex; flex-direction: column; overflow: hidden;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; color: #e2e8f0; font-size: 0.76rem; font-weight: 700;">
                    <span>LIVE KP FORM 17 PAPER PREVIEW (REAL-TIME DOM UPDATE)</span>
                    <button type="button" onclick="document.getElementById('liveSplitKp17Iframe')?.contentWindow?.print()" style="background: #1e293b; border: 1px solid #475569; color: #f8fafc; font-size: 0.72rem; padding: 3px 9px; border-radius: 4px; cursor: pointer;">Print Preview</button>
                </div>
                <iframe id="liveSplitKp17Iframe" title="Live KP Form 17 Preview" style="width: 100%; flex: 1 1 0; border: 0; border-radius: 4px; background: #ffffff;"></iframe>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: Inline Record & Attest Amicable Settlement (KP Form 16) -->
<div id="inlineRecordSettlementModal" class="modal" role="dialog" aria-modal="true" style="display: none; padding: 16px; z-index: 9999;">
    <div class="modal-content" style="max-width: 640px; width: 96vw; border-radius: 12px; padding: 0; overflow: hidden; box-shadow: 0 25px 40px -5px rgba(0,0,0,0.3);">
        <div class="modal-header" style="padding: 16px 22px; margin-bottom: 0; border-bottom: 1px solid #e2e8f0; background: #064e3b; color: #ffffff; display: flex; justify-content: space-between; align-items: center;">
            <div>
                <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700;">Record &amp; Attest Amicable Settlement (KP Form 16)</h3>
                <p style="margin: 2px 0 0; font-size: 0.78rem; color: #a7f3d0;">Complete the settlement terms and required signatures to mark this stage Settled.</p>
            </div>
            <button type="button" class="close-btn" onclick="document.getElementById('inlineRecordSettlementModal').style.display='none'" style="color: #ffffff; background: transparent; border: none; font-size: 1.4rem; cursor: pointer;">&times;</button>
        </div>
        <form id="inlineRecordSettlementForm" onsubmit="submitInlineSettlementForm(event)" style="padding: 20px 22px; display: flex; flex-direction: column; gap: 14px; max-height: 78vh; overflow-y: auto;">
            <input type="hidden" id="inlineSettleHearingId" value="">
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                <div>
                    <label for="inlineSettleDate" style="display: block; font-size: 0.8rem; font-weight: 700; color: #334155; margin-bottom: 4px;">Settlement Date</label>
                    <input type="date" id="inlineSettleDate" required style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; box-sizing: border-box;">
                </div>
                <div>
                    <label for="inlineSettleObligationType" style="display: block; font-size: 0.8rem; font-weight: 700; color: #334155; margin-bottom: 4px;">Obligation Type</label>
                    <select id="inlineSettleObligationType" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; box-sizing: border-box;">
                        <option value="Specific Performance">Action / Conduct (Specific Performance)</option>
                        <option value="Monetary">Monetary</option>
                        <option value="Property Return">Property Return</option>
                        <option value="Hybrid">Mixed (Hybrid)</option>
                    </select>
                </div>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                <div>
                    <label for="inlineSettleAmount" style="display: block; font-size: 0.8rem; font-weight: 700; color: #334155; margin-bottom: 4px;">Total Amount (₱, optional)</label>
                    <input type="number" id="inlineSettleAmount" step="0.01" min="0" placeholder="0.00" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; box-sizing: border-box;">
                </div>
                <div>
                    <label for="inlineSettleDueDate" style="display: block; font-size: 0.8rem; font-weight: 700; color: #334155; margin-bottom: 4px;">Compliance Due Date (optional)</label>
                    <input type="date" id="inlineSettleDueDate" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; box-sizing: border-box;">
                </div>
            </div>
            <div>
                <label for="inlineSettleTerms" style="display: block; font-size: 0.8rem; font-weight: 700; color: #334155; margin-bottom: 4px;">Agreement Terms / Kasunduan Details <span style="color: #dc2626;">*</span></label>
                <textarea id="inlineSettleTerms" rows="4" required placeholder="Enter the agreed settlement terms between Complainant and Respondent..." style="width: 100%; padding: 9px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; box-sizing: border-box; resize: vertical;"></textarea>
            </div>
            <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 12px 14px; display: flex; flex-direction: column; gap: 8px;">
                <strong style="font-size: 0.82rem; color: #166534;">KP Form 16 Required Execution &amp; Attestation</strong>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: #1e293b; cursor: pointer;">
                    <input type="checkbox" id="inlineSettleTermsRead">
                    <span>Terms read aloud &amp; explained to both parties</span>
                </label>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: #1e293b; cursor: pointer;">
                    <input type="checkbox" id="inlineSettleCompSigned" required>
                    <span>Complainant Signed <span style="color: #dc2626;">*</span></span>
                </label>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: #1e293b; cursor: pointer;">
                    <input type="checkbox" id="inlineSettleRespSigned" required>
                    <span>Respondent Signed <span style="color: #dc2626;">*</span></span>
                </label>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: #1e293b; cursor: pointer;">
                    <input type="checkbox" id="inlineSettlePbAttested" required>
                    <span>Punong Barangay Attested <span style="color: #dc2626;">*</span></span>
                </label>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: #1e293b; cursor: pointer;">
                    <input type="checkbox" id="inlineSettleSealed">
                    <span>Barangay Seal Affixed</span>
                </label>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: #1e293b; cursor: pointer;">
                    <input type="checkbox" id="inlineSettleOriginalFiled">
                    <span>Original filed in the case folder</span>
                </label>
                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: #1e293b; cursor: pointer;">
                    <input type="checkbox" id="inlineSettleCopiesIssued">
                    <span>Certified copies issued to parties</span>
                </label>
            </div>
            <div style="display: flex; justify-content: flex-end; gap: 10px; padding-top: 6px;">
                <button type="button" class="btn-secondary" onclick="document.getElementById('inlineRecordSettlementModal').style.display='none'">Cancel</button>
                <button type="submit" id="btnSubmitInlineSettlement" class="btn-create" style="background: #16a34a; border-color: #16a34a; color: #ffffff;">Save KP Form 16 &amp; Finalize Settlement</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL: Edit Settlement Terms (KP Form 16 - 2-Panel 50/50 Split-Screen Live Editor) -->
<div id="modalEditSettlementTerms" class="modal" role="dialog" aria-modal="true" style="display: none; padding: 14px; z-index: 9999;">
    <div class="modal-content" style="max-width: 1380px; width: 96vw; height: 90vh; max-height: 90vh; border-radius: 12px; padding: 0; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 25px 40px -5px rgba(0,0,0,0.35);">
        <div class="modal-header" style="padding: 14px 22px; margin-bottom: 0; border-bottom: 1px solid #e2e8f0; background: #0f172a; color: #f8fafc; display: flex; justify-content: space-between; align-items: center;">
            <div style="display: flex; align-items: center; gap: 12px;">
                <span style="background: rgba(34,197,94,0.18); border: 1px solid rgba(34,197,94,0.45); color: #4ade80; font-size: 0.7rem; font-weight: 800; padding: 3px 9px; border-radius: 999px;">50/50 LIVE SPLIT EDITOR</span>
                <div>
                    <h2 style="font-size: 1.1rem; font-weight: 800; color: #f8fafc; margin: 0;">
                        Edit Settlement Agreement Terms &mdash; KP Form 16 Live Editor
                    </h2>
                    <p style="margin: 2px 0 0; font-size: 0.76rem; color: #94a3b8;">
                        KP Form No. 16 (Kasunduang Pag-aayos &bull; 50% Form Inputs + 50% Real-Time Paper Preview)
                    </p>
                </div>
            </div>
            <button type="button" class="close-btn" onclick="closeEditSettlementTermsModal()" style="font-size: 1.6rem; border: none; background: transparent; cursor: pointer; color: #94a3b8;">&times;</button>
        </div>
        <div style="display: grid; grid-template-columns: 50% 50%; flex: 1 1 0; min-height: 0; overflow: hidden;">
            <!-- Left 50%: Form Inputs -->
            <form onsubmit="handleEditSettlementSubmit(event)" style="padding: 20px 24px; overflow-y: auto; background: #ffffff; border-right: 1px solid #cbd5e1; display: flex; flex-direction: column;">
                <input type="hidden" id="editSettleCaseId" name="case_id">
                <input type="hidden" id="editSettleId" name="settlement_id">

                <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; font-size: 0.8rem; color: #1e3a8a; line-height: 1.4;">
                    <strong>Real-Time 50/50 Split Preview:</strong> Type or refine the settlement stipulations below and watch the official KP Form 16 sheet on the right update immediately.
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="editSettleDate" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                        Date of Execution (Petsa ng Kasunduan) <span style="color: #dc2626;">*</span>
                    </label>
                    <input type="date" id="editSettleDate" name="settlement_date" required onchange="syncWorkflowSplitPreview('kp16')" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                </div>

                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="editSettleTermsText" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                        Detailed Terms of Settlement (Mga Napagkasunduan) <span style="color: #dc2626;">*</span>
                    </label>
                    <textarea id="editSettleTermsText" name="agreement_details" rows="7" required oninput="syncWorkflowSplitPreview('kp16')" placeholder="Specify obligations, amounts, installment dates, or conditions..." style="width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.88rem; line-height: 1.5; box-sizing: border-box;"></textarea>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 12px; margin-bottom: 14px;">
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="editSettleObligationType" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                            Obligation Type
                        </label>
                        <select id="editSettleObligationType" name="obligation_type" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                            <option value="Specific Performance" selected>Action / Conduct (Specific Performance)</option>
                            <option value="Monetary">Monetary</option>
                            <option value="Property Return">Property Return</option>
                            <option value="Hybrid">Hybrid</option>
                        </select>
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="editSettleAmount" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                            Settlement Amount (PHP) <span style="font-weight: 400; color: #64748b;">Optional</span>
                        </label>
                        <input type="number" step="0.01" min="0" id="editSettleAmount" name="total_amount" placeholder="0.00" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="editSettleResponsible" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                            Responsible Party
                        </label>
                        <select id="editSettleResponsible" name="responsible_party" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                            <option value="Respondent" selected>Respondent</option>
                            <option value="Complainant">Complainant</option>
                            <option value="Both">Both Parties</option>
                        </select>
                    </div>
                </div>

                <div style="background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px; padding: 12px 14px; margin-bottom: 14px;">
                    <div style="font-size: 0.78rem; font-weight: 800; color: #0f172a; text-transform: uppercase; letter-spacing: 0.03em; margin-bottom: 8px;">
                        KP Form 16 Execution &amp; Attestation Checklist (RA 7160 Sec. 411 / 416)
                    </div>
                    <div style="display: grid; grid-template-columns: 1fr; gap: 6px; font-size: 0.81rem; color: #334155;">
                        <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                            <input type="checkbox" id="editSettleTermsRead" name="terms_read_to_parties" onchange="syncEditSettlementAttestationButton()">
                            <span>Terms and agreement read aloud to both parties in a language known to them</span>
                        </label>
                        <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                            <input type="checkbox" id="editSettleCompSigned" name="complainant_signed" onchange="syncEditSettlementAttestationButton()">
                            <span><strong>Complainant</strong> signed the Amicable Settlement (KP Form 16)</span>
                        </label>
                        <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                            <input type="checkbox" id="editSettleRespSigned" name="respondent_signed" onchange="syncEditSettlementAttestationButton()">
                            <span><strong>Respondent</strong> signed the Amicable Settlement (KP Form 16)</span>
                        </label>
                        <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                            <input type="checkbox" id="editSettlePbAttested" name="pb_attested" onchange="syncEditSettlementAttestationButton()">
                            <span><strong>Punong Barangay / Pangkat Chairman</strong> formally attested</span>
                        </label>
                        <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                            <input type="checkbox" id="editSettleSealed" name="barangay_sealed">
                            <span>Barangay official seal affixed</span>
                        </label>
                        <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                            <input type="checkbox" id="editSettleOriginalFiled" name="original_in_case_folder">
                            <span>Original signed KP Form 16 filed in official case folder</span>
                        </label>
                        <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer;">
                            <input type="checkbox" id="editSettleCopiesIssued" name="certified_copies_issued">
                            <span>Certified copies furnished to Complainant and Respondent</span>
                        </label>
                    </div>
                    <small style="display: block; margin-top: 8px; font-size: 0.74rem; color: #475569;">
                        Checking both party signatures and Punong Barangay / Chairman attestation transitions KP Form 16 to <strong>Signed and Attested</strong>, closes the case as <strong>Settled</strong>, and starts the 10-working-day finality period.
                    </small>
                </div>

                <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: auto; padding-top: 12px; border-top: 1px solid #e2e8f0;">
                    <button type="button" class="btn-secondary" onclick="closeEditSettlementTermsModal()">Cancel</button>
                    <button type="submit" id="btnSubmitEditSettlement" class="btn-create">Save Changes &amp; Refresh Preview</button>
                </div>
            </form>
            <!-- Right 50%: Live KP Form 16 Paper Preview -->
            <div style="background: #334155; padding: 14px; display: flex; flex-direction: column; overflow: hidden;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; color: #e2e8f0; font-size: 0.76rem; font-weight: 700;">
                    <span>LIVE KP FORM 16 PAPER PREVIEW (REAL-TIME DOM UPDATE)</span>
                    <button type="button" onclick="document.getElementById('liveSplitKp16Iframe')?.contentWindow?.print()" style="background: #1e293b; border: 1px solid #475569; color: #f8fafc; font-size: 0.72rem; padding: 3px 9px; border-radius: 4px; cursor: pointer;">Print Preview</button>
                </div>
                <iframe id="liveSplitKp16Iframe" title="Live KP Form 16 Preview" style="width: 100%; flex: 1 1 0; border: 0; border-radius: 4px; background: #ffffff;"></iframe>
            </div>
        </div>
    </div>
</div>

<!-- MODAL: Issue Motion for Execution (KP Form 23 - 2-Panel 50/50 Split-Screen Live Editor) -->
<div id="modalIssueExecutionKp23" class="modal" role="dialog" aria-modal="true" style="display: none; padding: 14px; z-index: 9999;">
    <div class="modal-content" style="max-width: 1380px; width: 96vw; height: 90vh; max-height: 90vh; border-radius: 12px; padding: 0; display: flex; flex-direction: column; overflow: hidden; box-shadow: 0 25px 40px -5px rgba(0,0,0,0.35);">
        <div class="modal-header" style="padding: 14px 22px; margin-bottom: 0; border-bottom: 1px solid #e2e8f0; background: #0f172a; color: #f8fafc; display: flex; justify-content: space-between; align-items: center;">
            <div style="display: flex; align-items: center; gap: 12px;">
                <span style="background: rgba(59,130,246,0.2); border: 1px solid rgba(59,130,246,0.5); color: #93c5fd; font-size: 0.7rem; font-weight: 800; padding: 3px 9px; border-radius: 999px;">50/50 LIVE SPLIT EDITOR</span>
                <div>
                    <h2 style="font-size: 1.1rem; font-weight: 800; color: #f8fafc; margin: 0;">
                        Issue Motion for Execution &mdash; KP Form 23 Live Editor
                    </h2>
                    <p style="margin: 2px 0 0; font-size: 0.76rem; color: #94a3b8;">
                        Mosyon sa Pagpapatupad &bull; RA 7160 Sec. 417 (50% Form Inputs + 50% Real-Time KP Form 23 Paper Preview)
                    </p>
                </div>
            </div>
            <button type="button" class="close-btn" onclick="closeIssueExecutionModal()" style="font-size: 1.6rem; border: none; background: transparent; cursor: pointer; color: #94a3b8;">&times;</button>
        </div>
        <div style="display: grid; grid-template-columns: 50% 50%; flex: 1 1 0; min-height: 0; overflow: hidden;">
            <!-- Left 50%: Form Inputs -->
            <form onsubmit="handleIssueExecutionSubmit(event)" style="padding: 20px 24px; overflow-y: auto; background: #ffffff; border-right: 1px solid #cbd5e1; display: flex; flex-direction: column;">
                <input type="hidden" id="execSettlementId" name="settlement_id">

                <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 10px 14px; margin-bottom: 14px; font-size: 0.8rem; color: #166534; line-height: 1.45;">
                    <strong>Statutory Finality (RA 7160 Sec. 417):</strong> The 10-working-day repudiation window has elapsed without sworn repudiation. The amicable settlement now has the force and effect of a final court judgment.
                </div>

                <!-- Moving Party -->
                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="execMovingPartySelect" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                        Moving Party (Naghain ng Mosyon) <span style="color: #dc2626;">*</span>
                    </label>
                    <select id="execMovingPartySelect" name="motion_filed_by" required onchange="syncWorkflowSplitPreview('kp23')" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                        <option value="">— Select Moving Party —</option>
                    </select>
                </div>

                <!-- Obligation Violated -->
                <div class="form-group" style="margin-bottom: 14px;">
                    <label for="execObligationText" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                        Obligation Violated / Unsatisfied Settlement Terms <span style="color: #dc2626;">*</span>
                    </label>
                    <textarea id="execObligationText" name="obligation_violated" rows="4" required oninput="syncWorkflowSplitPreview('kp23')" placeholder="Specify what the respondent failed or refused to comply with..." style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.85rem; box-sizing: border-box;"></textarea>
                </div>

                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 18px;">
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="execAmountReq" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                            Amount / Requirement Demanded <span style="color: #dc2626;">*</span>
                        </label>
                        <input type="text" id="execAmountReq" name="amount_or_requirement" required oninput="syncWorkflowSplitPreview('kp23')" placeholder="e.g. PHP 25,000 or Return of Property" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                    </div>
                    <div class="form-group" style="margin-bottom: 0;">
                        <label for="execMotionDate" style="font-weight: 700; font-size: 0.84rem; display: block; margin-bottom: 4px;">
                            Motion Filing Date <span style="color: #dc2626;">*</span>
                        </label>
                        <input type="date" id="execMotionDate" name="motion_date" required onchange="syncWorkflowSplitPreview('kp23')" style="width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 0.86rem; box-sizing: border-box;">
                    </div>
                </div>

                <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; margin-top: auto; padding-top: 12px; border-top: 1px solid #e2e8f0;">
                    <button type="button" class="btn-secondary" onclick="closeIssueExecutionModal()">Cancel</button>
                    <button type="submit" id="btnSubmitExecution" class="btn-create">
                        Generate KP Form 23 &rarr;
                    </button>
                </div>
            </form>
            <!-- Right 50%: Live KP Form 23 Paper Preview -->
            <div style="background: #334155; padding: 14px; display: flex; flex-direction: column; overflow: hidden;">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; color: #e2e8f0; font-size: 0.76rem; font-weight: 700;">
                    <span>LIVE KP FORM 23 PAPER PREVIEW (REAL-TIME DOM UPDATE)</span>
                    <button type="button" onclick="document.getElementById('liveSplitKp23Iframe')?.contentWindow?.print()" style="background: #1e293b; border: 1px solid #475569; color: #f8fafc; font-size: 0.72rem; padding: 3px 9px; border-radius: 4px; cursor: pointer;">Print Preview</button>
                </div>
                <iframe id="liveSplitKp23Iframe" title="Live KP Form 23 Preview" style="width: 100%; flex: 1 1 0; border: 0; border-radius: 4px; background: #ffffff;"></iframe>
            </div>
        </div>
    </div>
</div>

<!-- =====================================================================
     MODAL: Reopen Settled Case for CFA (RA 7160 Sec. 417 Non-Compliance)
     ===================================================================== -->
<div id="modalReopenForCfa" style="display:none; position:fixed; inset:0; z-index:9999; background:rgba(15,23,42,0.55); align-items:center; justify-content:center;">
    <div style="background:#fff; border-radius:12px; max-width:520px; width:92%; padding:28px 28px 22px; box-shadow:0 20px 60px rgba(0,0,0,0.2);">
        <div style="display:flex; align-items:center; gap:10px; margin-bottom:16px;">
            
            <div>
                <h3 style="margin:0; font-size:1rem; color:#0f172a; font-weight:800;">Reopen Case for CFA Issuance</h3>
                <p style="margin:2px 0 0; font-size:0.78rem; color:#64748b;">RA 7160 Sec. 417 — Non-compliance with Amicable Settlement</p>
            </div>
        </div>
        <p style="font-size:0.84rem; color:#475569; margin:0 0 14px; line-height:1.55;">
            This action marks the Amicable Settlement as <strong>Violated</strong> and opens the case for
            Certificate to File Action (KP Form 20) issuance. This is authorised only when the respondent
            fails or refuses to comply with the terms of the settlement.
        </p>
        <div style="margin-bottom:16px;">
            <label for="reopenCfaReason" style="display:block; font-size:0.84rem; font-weight:600; color:#334155; margin-bottom:6px;">
                Non-Compliance Description <span style="color:#dc2626;">*</span>
            </label>
            <textarea id="reopenCfaReason" rows="4" placeholder="Describe specifically how the respondent failed to comply with the settlement terms (e.g., failed to pay agreed amount by due date, refused to vacate property, etc.)"
                style="width:100%; box-sizing:border-box; padding:9px 12px; border:1px solid #e2e8f0; border-radius:7px; font-size:0.84rem; color:#0f172a; resize:vertical; font-family:inherit;"></textarea>
        </div>
        <p style="font-size:0.78rem; color:#94a3b8; margin:0 0 18px;">
            This action is <strong>irreversible</strong>. Ensure all facts of non-compliance are accurately documented before proceeding.
        </p>
        <div style="display:flex; justify-content:flex-end; gap:10px;">
            <button type="button" class="btn-secondary" onclick="closeReopenCfaModal()" id="btnReopenCfaCancel">Cancel</button>
            <button type="button" class="btn-case-primary" id="btnReopenCfaConfirm"
                onclick="submitReopenForCfa()"
                style="background:#dc2626; border-color:#dc2626;"
            >
                Reopen &amp; Issue CFA
            </button>
        </div>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="../../assets/js/summons-preview.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/summons-preview.js'); ?>"></script>
<script src="../../assets/js/complaints.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/complaints.js'); ?>"></script>
<script src="../../assets/js/hearing-session-wizard.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/hearing-session-wizard.js'); ?>"></script>


<!-- ========================================== -->
<!-- MODAL: Issue KP Form 15 (Arbitration Award)-->
<!-- ========================================== -->
<div id="issueArbitrationAwardModal" class="modal" style="display: none; z-index: 1050; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.6); align-items: center; justify-content: center; padding: 20px;">
    <div class="modal-content" style="max-width: 620px; width: 100%; max-height: 90vh; overflow-y: auto; background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 10px 30px rgba(0,0,0,0.2);">
        <div class="modal-header" style="border-bottom: 1px solid #e2e8f0; padding-bottom: 14px; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: flex-start;">
            <div>
                <h2 style="font-size: 1.22rem; font-weight: 800; color: #0f172a; margin: 0;">Issue KP Form 15 (Arbitration Award)</h2>
                <span style="font-size: 0.8rem; color: #64748b;">Gawad ng Paghahatol &bull; Binding Arbitral Ruling under RA 7160 Sec. 413</span>
            </div>
            <button type="button" class="close-btn" onclick="closeIssueArbitrationAwardModal()" style="background: none; border: none; font-size: 1.6rem; color: #64748b; cursor: pointer; line-height: 1;">&times;</button>
        </div>
        <form id="issueArbitrationAwardForm" onsubmit="submitArbitrationAward(event)">
            <input type="hidden" id="arbAwardCaseId" value="">
            <input type="hidden" id="arbAwardAgreementDate" value="">

            <!-- Statutory Window Notice -->
            <div id="arbStatutoryNoticeBanner" style="background: #eff6ff; border: 1.5px solid #bfdbfe; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px;">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <span style="font-size: 1.15rem;">⚖️</span>
                    <strong style="color: #1e40af; font-size: 0.88rem;">RA 7160 Sec. 413 Mandatory Statutory Timeline</strong>
                </div>
                <p id="arbStatutoryNoticeText" style="margin: 4px 0 0; font-size: 0.81rem; color: #1e3a8a; line-height: 1.5;">
                    The arbitration award cannot be issued earlier than <strong>Day 6</strong> (after the 5-day repudiation window expires) and must be rendered no later than <strong>15 calendar days</strong> from signing KP Form 14.
                </p>
            </div>

            <div class="form-group" style="margin-bottom: 14px;">
                <label for="arbAwardDate" style="font-weight: 700; font-size: 0.84rem; color: #0f172a; display: block; margin-bottom: 4px;">
                    Date of Arbitral Award <span class="required-mark" style="color: #dc2626;">*</span>
                </label>
                <input type="date" id="arbAwardDate" required onchange="validateArbitrationAwardDateInput()" style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 6px; padding: 9px 12px; font-size: 0.88rem; box-sizing: border-box;">
                <small id="arbAwardDateHelper" style="color: #64748b; font-size: 0.77rem; display: block; margin-top: 4px;">
                    Allowed statutory range: Day 6 to Day 15.
                </small>
                <div id="arbAwardDateError" style="display: none; color: #dc2626; font-size: 0.8rem; font-weight: 600; margin-top: 5px; padding: 6px 10px; background: #fef2f2; border: 1px solid #fecaca; border-radius: 4px;"></div>
            </div>

            <div class="form-group" style="margin-bottom: 14px;">
                <label for="arbAwardTerms" style="font-weight: 700; font-size: 0.84rem; color: #0f172a; display: block; margin-bottom: 4px;">
                    Specific Terms of Award &amp; Resolution Findings <span class="required-mark" style="color: #dc2626;">*</span>
                </label>
                <textarea id="arbAwardTerms" rows="5" required placeholder="Isaad ang buong hatol ng Lupon, mga ebidensyang isinaalang-alang, at ang mga pinal na obligasyon o kabayaran na dapat tuparin ng mga panig..." style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 6px; padding: 10px 12px; font-size: 0.84rem; line-height: 1.5; box-sizing: border-box;"></textarea>
            </div>

            <div class="form-group" style="margin-bottom: 18px;">
                <label for="arbArbitratorPresider" style="font-weight: 700; font-size: 0.84rem; color: #0f172a; display: block; margin-bottom: 4px;">
                    Signatures / Presiding Arbitrator Details
                </label>
                <input type="text" id="arbArbitratorPresider" placeholder="HON. AKIKO LYNNE CENTENO (Punong Barangay / Tagapangulo)" style="width: 100%; border: 1px solid #cbd5e1; border-radius: 6px; padding: 9px 12px; font-size: 0.84rem; box-sizing: border-box;">
            </div>

            <div class="modal-actions" style="display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid #e2e8f0; padding-top: 14px;">
                <button type="button" class="btn-secondary" onclick="closeIssueArbitrationAwardModal()" style="font-size: 0.84rem; padding: 8px 16px;">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitArbAward" style="font-size: 0.84rem; padding: 8px 20px; background: #2563eb; border-color: #2563eb; font-weight: 700;">Confirm &amp; Render Award (KP Form 15)</button>
            </div>
        </form>
    </div>
</div>


<div id="routingOverrideModal" class="modal" style="display:none;">
    <div class="modal-content" style="max-width:480px;">
        <div class="modal-header">
            <h2>Queue &amp; Routing Override</h2>
            <button type="button" class="close-btn" onclick="closeRoutingOverrideModal()">&times;</button>
        </div>
        <form id="routingOverrideForm" onsubmit="submitRoutingOverride(event)">
            <div class="form-group" style="margin-bottom:12px;">
                <label for="overrideQueueSelect" style="font-weight:700;display:block;margin-bottom:4px;">Approved Receiving Queue</label>
                <select id="overrideQueueSelect" required style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                    <?php foreach (ComplaintRoutingService::APPROVED_QUEUES as $qCode => $qLabel): ?>
                        <option value="<?= htmlspecialchars($qCode, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($qCode . ' — ' . $qLabel, ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="margin-bottom:14px;">
                <label for="overrideQueueReason" style="font-weight:700;display:block;margin-bottom:4px;">Override Reason</label>
                <textarea id="overrideQueueReason" rows="3" required placeholder="State why this queue assignment is being updated..." style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;"></textarea>
            </div>
            <div class="modal-actions" style="display:flex;justify-content:flex-end;gap:10px;">
                <button type="button" class="btn-secondary" onclick="closeRoutingOverrideModal()">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitRoutingOverride">Save Queue Assignment</button>
            </div>
        </form>
    </div>
</div>

<div id="pendingCloseModal" class="modal" style="display:none;">
    <div class="modal-content" style="max-width:500px;">
        <div class="modal-header">
            <h2>Request Pending Close</h2>
            <button type="button" class="close-btn" onclick="closePendingCloseModal()">&times;</button>
        </div>
        <form id="pendingCloseForm" onsubmit="submitPendingCloseRequest(event)">
            <div class="form-group" style="margin-bottom:12px;">
                <label for="pendingCloseType" style="font-weight:700;display:block;margin-bottom:4px;">Resolution Type *</label>
                <select id="pendingCloseType" required style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                    <option value="Administrative Closure">Administrative Closure</option>
                    <option value="Signed Settlement">Signed Settlement</option>
                    <option value="Obligation Compliance">Obligation Compliance</option>
                    <option value="Dismissal">Dismissal</option>
                    <option value="CFA Referral">CFA Referral</option>
                </select>
            </div>
            <div class="form-group" style="margin-bottom:12px;">
                <label for="pendingCloseEvidence" style="font-weight:700;display:block;margin-bottom:4px;">Supporting Evidence / Record Reference</label>
                <select id="pendingCloseEvidence" style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;">
                    <option value="">Select a saved supporting record</option>
                    <?php foreach ((new ClosureEvidenceService($preparationDb))->forComplaint($complaintId) as $closureEvidence): ?>
                        <option value="<?= htmlspecialchars($closureEvidence['reference'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($closureEvidence['label'], ENT_QUOTES, 'UTF-8') ?></option>
                    <?php endforeach; ?>
                </select>
                <small>Upload supporting evidence or finalize the relevant proceeding before requesting closure.</small>
            </div>
            <div class="form-group" style="margin-bottom:14px;">
                <label for="pendingCloseReason" style="font-weight:700;display:block;margin-bottom:4px;">Closure Request Reason *</label>
                <textarea id="pendingCloseReason" rows="3" required placeholder="Explain the basis for requesting closure verification..." style="width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;"></textarea>
            </div>
            <div class="modal-actions" style="display:flex;justify-content:flex-end;gap:10px;">
                <button type="button" class="btn-secondary" onclick="closePendingCloseModal()">Cancel</button>
                <button type="submit" class="btn-create" id="btnSubmitPendingClose">Submit Pending Close Request</button>
            </div>
        </form>
    </div>
</div>

<!-- Editable Paanyaya Print / Preview & Auto-Dispatch Modal -->
<div id="paanyayaEditablePreviewModal" class="modal" style="display:none; z-index: 1080; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.65); align-items: center; justify-content: center; padding: 16px;">
    <div class="modal-content" style="max-width: 1180px; width: 96vw; height: 90vh; max-height: 90vh; display: flex; flex-direction: column; padding: 0; overflow: hidden; border-radius: 14px;">
        <div class="modal-header" style="padding: 14px 22px; border-bottom: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center; flex-shrink: 0;">
            <div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <h2 id="pnyModalHeading" style="margin:0; font-size:1.1rem; font-weight:800; color:#0f172a;">Preview, Edit &amp; Print Paanyaya Letter</h2>
                    <span id="pnyModalInvBadge" style="font-size:0.72rem; font-weight:800; padding:2px 9px; border-radius:9999px; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe;">1st Paanyaya</span>
                </div>
                <p id="pnyModalSub" style="margin:2px 0 0; font-size:0.8rem; color:#64748b;">
                    Suriin at ayusin ang wording kung kinakailangan. Pagkumpirma at pag-print, awtomatikong maipapadala ang Paanyaya sa Summons Server queue.
                </p>
            </div>
            <button type="button" class="close-btn" onclick="closePaanyayaPreviewModal()" aria-label="Close modal" style="font-size:1.6rem; color:#64748b; background:none; border:none; cursor:pointer; line-height:1;">&times;</button>
        </div>

        <div style="display: grid; grid-template-columns: minmax(320px, 420px) 1fr; flex: 1; min-height: 0; overflow: hidden;">
            <!-- Left Panel: Editable Letter Sections -->
            <div style="padding: 16px 18px; border-right: 1px solid #e2e8f0; overflow-y: auto; background: #ffffff; display: flex; flex-direction: column; gap: 12px;">
                <input type="hidden" id="pnyModalComplaintId" value="<?= $complaintId ?>">
                <input type="hidden" id="pnyModalInvNum" value="1">
                <input type="hidden" id="pnyModalPartyVersion" value="">
                <input type="hidden" id="pnyModalMode" value="dispatch">

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                    <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                        Appointment Date (Mon–Fri)
                        <input type="date" id="pnyEditDate" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="syncPaanyayaModalBodyPreview()">
                    </label>
                    <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                        Appointment Time
                        <input type="time" id="pnyEditTime" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="syncPaanyayaModalBodyPreview()">
                    </label>
                </div>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Venue / Tanggapan
                    <input type="text" id="pnyEditVenue" maxlength="255" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="syncPaanyayaModalBodyPreview()">
                </label>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Letter Title Header
                    <input type="text" id="pnyEditDocTitle" maxlength="120" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="schedulePaanyayaModalRender()">
                </label>

                <div style="padding:10px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; display:flex; flex-direction:column; gap:8px;">
                    <div style="font-size:0.74rem; font-weight:800; color:#475569; text-transform:uppercase; letter-spacing:0.04em;">Mga Partido sa Liham</div>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Nagpaanyaya (Complainant)
                        <input type="text" id="pnyEditCompName" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="syncPaanyayaModalBodyPreview()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Address ng Nagpaanyaya
                        <input type="text" id="pnyEditCompAddr" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Inanyayahan (Respondent)
                        <input type="text" id="pnyEditRespName" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Address ng Inanyayahan
                        <input type="text" id="pnyEditRespAddr" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                </div>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Salutation
                    <input type="text" id="pnyEditSalutation" maxlength="120" value="Mahal na G/Gng/Bb:" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="schedulePaanyayaModalRender()">
                </label>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Buod ng Usapin / Salaysay
                    <textarea id="pnyEditSalaysay" rows="2" maxlength="1500" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="syncPaanyayaModalBodyPreview()"></textarea>
                </label>

                <div>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                        <label for="pnyEditBody1" style="font-size:0.78rem; font-weight:700; color:#334155;">Pangunahing Talata ng Paanyaya (Editable)</label>
                        <button type="button" onclick="resetPaanyayaModalBody1()" style="background:none; border:none; padding:0; font-size:0.74rem; color:#0284c7; font-weight:700; cursor:pointer;">Reset Wording</button>
                    </div>
                    <textarea id="pnyEditBody1" rows="5" maxlength="3500" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem; line-height:1.45;" oninput="this.dataset.userEdited='1'; schedulePaanyayaModalRender();"></textarea>
                </div>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Ikalawang Talata (Mediation Role)
                    <textarea id="pnyEditBody2" rows="2" maxlength="1000" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">Ang inyo pong lingkod ay para lamang mamagitan sa anumang inyong mapag-uusapan.</textarea>
                </label>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Pangatlong Talata
                        <input type="text" id="pnyEditBody3" maxlength="500" value="Kung Kaya't inaasahan ang inyong pagtalima sa inyong imbitasyon." style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.8rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Signatory (Punong Barangay)
                        <input type="text" id="pnyEditCaptain" maxlength="160" value="<?= htmlspecialchars((string) ($sysSettings['captain_name'] ?? 'HON. AKIKO LYNNE CENTENO'), ENT_QUOTES, 'UTF-8') ?>" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.8rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                </div>

                <?php
                    $modalServersList = [];
                    try {
                        require_once __DIR__ . '/../../../backend/services/PaanyayaServiceDelivery.php';
                        $modalServersList = (new PaanyayaServiceDelivery($preparationDb))->servers();
                    } catch (Throwable $e) {
                        $modalServersList = [];
                    }
                ?>
                <div id="pnyModalServerWrap" style="padding:10px 12px; background:#ecfdf5; border:1px solid #a7f3d0; border-radius:8px; font-size:0.78rem; color:#065f46; line-height:1.45; display:grid; gap:6px;">
                    <div><strong>Summons Server Dispatch:</strong> Pagkatapos kumpirmahin, awtomatikong mare-release at mapupunta sa Proof of Service queue ang Paanyaya na ito.</div>
                    <label style="font-weight:700; color:#065f46; display:block;">
                        Assign Summons Server
                        <select id="pnyEditAssignedTo" style="width:100%; margin-top:4px; padding:6px 8px; border:1px solid #6ee7b7; border-radius:6px; font-size:0.8rem; background:#ffffff; color:#0f172a;">
                            <option value="">Auto-assign (Active Summons Server)</option>
                            <?php foreach ($modalServersList as $srvItem): ?>
                                <option value="<?= (int) $srvItem['user_id'] ?>">
                                    <?= htmlspecialchars((string) $srvItem['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
            </div>

            <!-- Right Panel: Live Printable A4 Preview -->
            <div style="background:#475569; display:flex; flex-direction:column; min-height:0; overflow:hidden;">
                <div style="padding:8px 14px; background:#334155; color:#e2e8f0; font-size:0.78rem; display:flex; justify-content:space-between; align-items:center;">
                    <span>Live Printable A4 Letter Preview (Barangay Tumana Format)</span>
                    <span id="pnyModalPreviewStatus" style="font-size:0.74rem; color:#93c5fd;">Ready</span>
                </div>
                <iframe id="paanyayaModalPreviewFrame" title="Editable Paanyaya Letter Preview" loading="lazy" style="width:100%; flex:1; border:none; background:#475569;"></iframe>
            </div>
        </div>

        <div style="padding: 12px 22px; border-top: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; flex-shrink: 0;">
            <button type="button" class="cd-btn-soft" onclick="closePaanyayaPreviewModal()">Cancel</button>
            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <button type="button" class="cd-btn-soft" onclick="printPaanyayaModalFrameOnly()">Print Preview Only</button>
                <button type="button" id="pnyModalConfirmPrintBtn" class="cd-btn-green" onclick="confirmPrintAndDispatchPaanyaya()">
                    Confirm &amp; Dispatch to Summons Server
                </button>
            </div>
        </div>
    </div>
</div>

<script>
window.openRecordReturnModal = function(stage) {
    const cId = <?= (int)($complaintId ?? 0) ?>;
    window.location.href = `../gps/proof-service.php?complaint_id=${encodeURIComponent(cId)}&stage=${encodeURIComponent(stage || 'Paanyaya 1')}&open_return=1`;
};
window.openRoutingOverrideModal = function() {
    const el = document.getElementById('routingOverrideModal');
    if (el) el.style.display = 'flex';
};
window.closeRoutingOverrideModal = function() {
    const el = document.getElementById('routingOverrideModal');
    if (el) el.style.display = 'none';
};
window.submitRoutingOverride = async function(ev) {
    ev.preventDefault();
    const res = await fetch('../../../backend/api/complaints/override-routing.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': <?= json_encode(CsrfService::token()) ?>
        },
        body: JSON.stringify({
            complaint_id: <?= (int)($complaintId ?? 0) ?>,
            assigned_queue: document.getElementById('overrideQueueSelect')?.value || '',
            reason: document.getElementById('overrideQueueReason')?.value?.trim() || ''
        })
    });
    const data = await res.json();
    if (data.success) {
        window.agapNotify?.(data.message || 'Queue updated.', 'success');
        closeRoutingOverrideModal();
    } else {
        window.agapNotify?.(data.message || 'Unable to update queue.', 'error');
    }
};
window.openPendingCloseModal = function() {
    const cData = window.complaintData || {};
    const cStatus = String(cData.case_status || cData.case_workspace?.case?.case_status || cData.status || '');
    const preDocketed = !cData.case_id || ['Pending Screening', 'Needs Information', 'Accepted', 'Pre-Docketed (Paanyaya)'].includes(cStatus);
    if (preDocketed) {
        window.agapNotify?.('Pending Close is only available once the complaint is formally docketed into Mediation or Conciliation.', 'warning', 'Formal Complaint Required');
        return;
    }
    const el = document.getElementById('pendingCloseModal');
    if (el) el.style.display = 'flex';
};
window.closePendingCloseModal = function() {
    const el = document.getElementById('pendingCloseModal');
    if (el) el.style.display = 'none';
};
window.submitPendingCloseRequest = async function(ev) {
    ev.preventDefault();
    const res = await fetch('../../../backend/api/complaints/closure-request.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': <?= json_encode(CsrfService::token()) ?>
        },
        body: JSON.stringify({
            action: 'request',
            complaint_id: <?= (int)($complaintId ?? 0) ?>,
            resolution_type: document.getElementById('pendingCloseType')?.value || 'Administrative Closure',
            evidence_path: document.getElementById('pendingCloseEvidence')?.value?.trim() || '',
            request_reason: document.getElementById('pendingCloseReason')?.value?.trim() || ''
        })
    });
    const data = await res.json();
    if (data.success) {
        window.agapNotify?.(data.message || 'Pending Close request submitted.', 'success');
        closePendingCloseModal();
        setTimeout(() => window.location.reload(), 600);
    } else {
        window.agapNotify?.(data.message || 'Unable to submit closure request.', 'error');
    }
};
</script>

<?php include '../../layouts/footer.php'; ?>
