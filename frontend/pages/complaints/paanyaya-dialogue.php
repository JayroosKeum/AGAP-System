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
require_once __DIR__ . '/../../../backend/services/CsrfService.php';
require_once __DIR__ . '/partials/paanyaya-page-bootstrap.php';

$preparationDb = (new Database())->connect();
if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member'], $preparationDb)) {
    agapRedirectUnauthorizedPage($preparationDb);
}

$complaintId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$invitationNumber = filter_var($_GET['inv'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2]]) ?: 1;
$returnKey = match (trim((string) ($_GET['return'] ?? 'paanyaya'))) {
    'dashboard' => 'dashboard',
    'complaint' => 'complaint',
    default => 'paanyaya',
};
$backUrl = match ($returnKey) {
    'dashboard' => ((int) ($_SESSION['role_id'] ?? 0) === 1 ? '../dashboard/admin-dashboard.php' : '../dashboard/clerk-dashboard.php#clerkPaanyayaPreparation'),
    'complaint' => 'complaint-details.php?id=' . $complaintId . '#paanyaya-preparation',
    default => '../paanyaya/index.php',
};
$backLabel = match ($returnKey) {
    'dashboard' => '← Back to Dashboard',
    'complaint' => '← Back to Complaint Details',
    default => '← Back to Paanyaya List',
};

if ($complaintId <= 0 || !agapCanAccessComplaint($preparationDb, $complaintId, agapSessionUserId(), agapGetRoleName($preparationDb), 'read')) {
    $_SESSION['flash'] = [
        'type' => 'warning',
        'title' => 'Session Unavailable',
        'message' => 'Select a valid Stage 0 Paanyaya session to view or record dialogue minutes.',
    ];
    header('Location: ' . $backUrl, true, 303);
    exit;
}

$ctx = agapLoadPaanyayaStageContext($preparationDb, $complaintId, $invitationNumber);
$complaint = $ctx['complaint'];
$preparation = $ctx['preparation'];

if (!$complaint || !$preparation) {
    $_SESSION['flash'] = [
        'type' => 'warning',
        'title' => 'Paanyaya Session Not Found',
        'message' => 'No Stage 0 Paanyaya preparation record was found for that invitation.',
    ];
    header('Location: ' . $backUrl, true, 303);
    exit;
}

$preparationFlash = $_SESSION['paanyaya_preparation_flash'] ?? null;
if (($preparationFlash['complaint_id'] ?? null) === $complaintId) {
    unset($_SESSION['paanyaya_preparation_flash']);
} else {
    $preparationFlash = null;
}

$escapePrep = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$canManagePaanyayaPrep = in_array((int) ($_SESSION['role_id'] ?? 0), [1, 2], true);
$prepCsrf = $escapePrep(CsrfService::token());
$formValues = ($preparationFlash['old'] ?? []) ?: [];
$sysSettings = $ctx['sysSettings'];
$maxPaanyayaSetting = $ctx['maxPaanyayaSetting'];
$allowedMedDays = $ctx['allowedMedDays'];
$allowedMedDayNumbers = $ctx['allowedMedDayNumbers'];
$medHoursStart = $ctx['medHoursStart'];
$medHoursEnd = $ctx['medHoursEnd'];

$savedAppointment = (string) ($preparation['appointment_at'] ?? '');
$latestService = $ctx['latestService'];
$serviceOutcome = $ctx['serviceOutcome'];
$paanyayaMinutes = $ctx['paanyayaMinutes'];
$paanyayaServiceHistory = $ctx['paanyayaServiceHistory'];
$paanyayaServers = $ctx['paanyayaServers'];
$paanyayaServiceUnavailable = $ctx['paanyayaServiceUnavailable'];

$prepCaseType = trim((string) ($preparation['case_type'] ?? ($complaint['case_type'] ?? 'Civil'))) === 'Criminal' ? 'Criminal' : 'Civil';
$prepCategoryText = trim((string) ($preparation['category_name'] ?? ($complaint['category_name'] ?? '')));
$otherSpec = trim((string) ($preparation['other_category_specification'] ?? ($complaint['other_category_specification'] ?? '')));
if ((stripos($prepCategoryText, 'Others') !== false || stripos($prepCategoryText, 'Iba pa') !== false) && $otherSpec !== '') {
    $prepCategoryText = $otherSpec;
}
$prepNarrative = trim((string) ($preparation['narrative'] ?? ($complaint['narrative'] ?? '')));
$compDisplay = $ctx['compDisplay'];
$respDisplay = $ctx['respDisplay'];

$prepEndpoint = '../../../backend/api/paanyaya/preparation.php';
$serviceEndpoint = '../../../backend/api/paanyaya/service.php';
$refLabel = trim((string) ($complaint['intake_reference'] ?: ($complaint['complaint_number'] ?: ('CMP-' . $complaintId))));
$pageTitle = ($invitationNumber === 2 ? '2nd' : '1st') . ' Paanyaya Dialogue Minutes | ' . $refLabel;

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/dashboard.css') ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?= filemtime(__DIR__ . '/../../assets/css/complaints.css') ?>">
<link rel="stylesheet" href="../../assets/css/case-details-modern.css?v=<?= filemtime(__DIR__ . '/../../assets/css/case-details-modern.css') ?>">
<link rel="stylesheet" href="../../assets/css/paanyaya-preparation.css?v=<?= filemtime(__DIR__ . '/../../assets/css/paanyaya-preparation.css') ?>">
<style>
    .pny-dlg-shell { max-width: 1080px; margin: 0 auto; padding: 18px 20px 36px; display: grid; gap: 14px; }
    .pny-dlg-topbar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .pny-dlg-header-meta { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .pny-dlg-card { background: #ffffff; border: 1px solid #cbd5e1; border-radius: 14px; padding: 20px 22px; box-shadow: 0 3px 12px rgba(15, 23, 42, 0.04); }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content case-details-main">
        <?php include '../../layouts/navbar.php'; ?>

        <main class="pny-dlg-shell paanyaya-preparation" style="background:transparent; border:0; padding:18px 20px 36px; margin:0 auto;">
            <div class="pny-dlg-topbar">
                <div class="pny-dlg-header-meta">
                    <a href="<?= $escapePrep($backUrl) ?>" class="cd-btn-soft" style="text-decoration:none;"><?= $escapePrep($backLabel) ?></a>
                    <span class="liso-compact-ref-pill"><?= $escapePrep($refLabel) ?></span>
                    <span style="font-size:0.74rem; font-weight:800; padding:4px 10px; border-radius:999px; background:#f3e8ff; color:#6b21a8; border:1px solid #e9d5ff;">
                        <?= $invitationNumber === 2 ? '2nd Paanyaya' : '1st Paanyaya' ?>
                    </span>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <?php if ($ctx['otherInvitation']): ?>
                        <?php $otherInvNo = $invitationNumber === 1 ? 2 : 1; ?>
                        <a href="paanyaya-dialogue.php?id=<?= $complaintId ?>&amp;inv=<?= $otherInvNo ?>&amp;return=<?= urlencode($returnKey) ?>" class="cd-btn-soft" style="text-decoration:none;">
                            Switch to <?= $otherInvNo === 2 ? '2nd' : '1st' ?> Paanyaya
                        </a>
                    <?php endif; ?>
                    <?php if ($canManagePaanyayaPrep): ?>
                        <a href="paanyaya-letter.php?id=<?= $complaintId ?>&amp;inv=<?= $invitationNumber ?>&amp;return=<?= urlencode($returnKey) ?>" class="cd-btn-soft" style="text-decoration:none;">
                            Preview / Print Letter
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <section class="pny-dlg-card" aria-labelledby="pnyDialoguePageHeading">
                <h1 id="pnyDialoguePageHeading" style="margin:0 0 4px; font-size:1.18rem; font-weight:800; color:#0f172a;">
                    <?= $invitationNumber === 2 ? '2nd' : '1st' ?> Paanyaya Dialogue Minutes &amp; Outcome
                </h1>
                <p style="margin:0 0 14px; font-size:0.84rem; color:#64748b;">
                    Record the summary of the informal dialogue. If a party is absent or follow-up is needed, schedule a 2nd Paanyaya before formal KP docketing.
                </p>

                <?php if ($paanyayaServiceHistory): ?>
                    <details style="margin: 0 0 14px;">
                        <summary style="cursor:pointer; font-size:0.84rem; font-weight:700; color:#334155;">Service history (<?= count($paanyayaServiceHistory) ?>)</summary>
                        <ul class="paanyaya-prep-list" style="margin-top:8px;">
                            <?php foreach ($paanyayaServiceHistory as $attempt): ?>
                                <li>
                                    <div>
                                        <strong><?= $escapePrep($attempt['outcome'] ?? 'Assigned for delivery') ?></strong>
                                        <?php if (empty($attempt['is_current'])): ?> · Superseded invitation<?php endif; ?>
                                        <div><?= $escapePrep(date('M j, Y, g:i a', strtotime((string) $attempt['appointment_at']))) ?><?= !empty($attempt['venue']) ? ' · ' . $escapePrep($attempt['venue']) : '' ?></div>
                                        <div><?= $escapePrep($attempt['server_name']) ?> · Dispatched <?= $escapePrep($attempt['released_at']) ?> by <?= $escapePrep($attempt['released_by_name'] ?: 'Staff account') ?></div>
                                        <?php if (!empty($attempt['recorded_at'])): ?>
                                            <div>Result recorded <?= $escapePrep($attempt['recorded_at']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($attempt['notes'])): ?>
                                            <div><?= nl2br($escapePrep($attempt['notes'])) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                                        <?php if (!empty($attempt['has_pdf'])): ?>
                                            <a href="<?= $serviceEndpoint ?>?view=invitation&amp;attempt_id=<?= (int) $attempt['attempt_id'] ?>" target="_blank" rel="noopener">View invitation PDF</a>
                                        <?php endif; ?>
                                        <?php if (!empty($attempt['proof_mime'])): ?>
                                            <a href="<?= $serviceEndpoint ?>?view=proof&amp;attempt_id=<?= (int) $attempt['attempt_id'] ?>" target="_blank" rel="noopener">View proof image</a>
                                        <?php endif; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </details>
                <?php endif; ?>

                <?php if ($paanyayaServiceUnavailable): ?>
                    <p role="status">Paanyaya service is currently unavailable.</p>
                <?php elseif ($serviceOutcome === 'Delivered' || $paanyayaMinutes !== null): ?>
                    <?php
                    $dialogueReturnTo = 'paanyaya_dialogue';
                    $dialogueReturnCtx = $returnKey;
                    $dialogueBackUrl = $backUrl;
                    $dialogueBackLabel = $backLabel;
                    $dialogueSecondPrepUrl = 'paanyaya-letter.php?id=' . $complaintId . '&inv=2&return=' . urlencode($returnKey);
                    include __DIR__ . '/tabs/paanyaya-dialogue.php';
                    ?>
                <?php else: ?>
                    <?php if ($preparationFlash): ?>
                        <p role="<?= $preparationFlash['type'] === 'error' ? 'alert' : 'status' ?>"
                           style="margin: 0 0 14px; padding: 12px 14px; border-radius: 8px; font-weight: 600; font-size: 0.86rem; <?= $preparationFlash['type'] === 'error' ? 'background:#fef2f2; color:#991b1b; border:1px solid #fecaca;' : 'background:#f0fdf4; color:#166534; border:1px solid #bbf7d0;' ?>">
                            <?= $escapePrep($preparationFlash['message']) ?>
                        </p>
                    <?php endif; ?>

                    <?php if (empty($preparation['ready_at'])): ?>
                        <div class="cd-p-action-box" style="margin-top:8px;">
                            <p style="margin:0 0 12px; font-size:0.86rem; color:#334155;">
                                This Paanyaya invitation has not been confirmed and dispatched to a Summons Server yet.
                            </p>
                            <?php if ($canManagePaanyayaPrep): ?>
                                <a href="paanyaya-letter.php?id=<?= $complaintId ?>&amp;inv=<?= $invitationNumber ?>&amp;return=<?= urlencode($returnKey) ?>" class="cd-btn-green" style="text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                                    Prepare &amp; Dispatch Paanyaya Letter &rarr;
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php elseif ($serviceOutcome === 'Not Delivered'): ?>
                        <div class="cd-p-action-box" style="margin-top:8px;">
                            <strong style="display:block; color:#991b1b; margin-bottom:6px;">Delivery Unsuccessful — Retry Required</strong>
                            <p style="margin:0 0 12px; font-size:0.84rem; color:#475569;">Dialogue minutes unlock once delivery is confirmed by the Summons Server.</p>
                            <?php if ($canManagePaanyayaPrep && strtotime($savedAppointment) > time() && !empty($paanyayaServers)): ?>
                                <form method="post" action="<?= $serviceEndpoint ?>" onsubmit="if(this.dataset.submitting==='1'){event.preventDefault();return false;}this.dataset.submitting='1';const b=this.querySelector('button[type=submit]');if(b){b.disabled=true;b.textContent='Dispatching retry...';}">
                                    <input type="hidden" name="csrf_token" value="<?= $prepCsrf ?>">
                                    <input type="hidden" name="complaint_id" value="<?= $complaintId ?>">
                                    <input type="hidden" name="invitation_number" value="<?= $invitationNumber ?>">
                                    <input type="hidden" name="action" value="release">
                                    <input type="hidden" name="document_version" value="<?= $escapePrep($preparation['document_version']) ?>">
                                    <button type="submit" class="cd-btn-green">Retry Delivery to Summons Server</button>
                                </form>
                            <?php else: ?>
                                <a href="paanyaya-letter.php?id=<?= $complaintId ?>&amp;inv=<?= $invitationNumber ?>&amp;return=<?= urlencode($returnKey) ?>" class="cd-btn-soft" style="text-decoration:none;">
                                    Open Letter / Schedule Details
                                </a>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <div class="cd-p-action-box" style="margin-top:8px;">
                            <strong style="display:block; color:#0369a1; margin-bottom:4px;">Awaiting Summons Server Delivery Confirmation</strong>
                            <p style="margin:0 0 10px; font-size:0.84rem; color:#475569;">
                                Scheduled for <strong><?= $escapePrep($savedAppointment !== '' ? date('M j, Y · g:i A', strtotime($savedAppointment)) : 'Pending') ?></strong>
                                (<?= $escapePrep($preparation['venue'] ?: 'Tanggapan ng Barangay Tumana') ?>).
                                Dialogue recording unlocks automatically as soon as the Summons Server marks this invitation as Delivered.
                            </p>
                            <?php if ($canManagePaanyayaPrep && $latestService && $serviceOutcome === null && !empty($paanyayaServers)): ?>
                                <form method="post" action="<?= $serviceEndpoint ?>" style="margin-top:10px; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; background:#f8fafc; display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
                                    <input type="hidden" name="csrf_token" value="<?= $prepCsrf ?>">
                                    <input type="hidden" name="complaint_id" value="<?= $complaintId ?>">
                                    <input type="hidden" name="invitation_number" value="<?= $invitationNumber ?>">
                                    <input type="hidden" name="attempt_id" value="<?= (int) $latestService['attempt_id'] ?>">
                                    <input type="hidden" name="action" value="reassign">
                                    <div style="font-size:0.8rem; color:#334155;">
                                        <strong>Assigned Summons Server:</strong> <?= $escapePrep($latestService['server_name'] ?? 'Auto-assigned Summons Server') ?>
                                    </div>
                                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                        <select name="assigned_to" aria-label="Reassign Summons Server" style="padding:5px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.8rem; background:#fff;">
                                            <?php foreach ($paanyayaServers as $srv): ?>
                                                <option value="<?= (int) $srv['user_id'] ?>" <?= (int) ($latestService['assigned_to'] ?? 0) === (int) $srv['user_id'] ? 'selected' : '' ?>>
                                                    <?= $escapePrep($srv['full_name']) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="cd-btn-soft" style="padding:5px 11px; font-size:0.78rem;">Reassign Server</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        </main>
    </div>
</div>

<?php include '../../layouts/footer.php'; ?>
