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
if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk'], $preparationDb)) {
    agapRedirectUnauthorizedPage($preparationDb);
}

$complaintId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$invitationNumber = filter_var($_GET['inv'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2]]) ?: 1;
$returnKey = match (trim((string) ($_GET['return'] ?? 'dashboard'))) {
    'paanyaya' => 'paanyaya',
    'complaint' => 'complaint',
    default => 'dashboard',
};
$backUrl = match ($returnKey) {
    'paanyaya' => '../paanyaya/index.php',
    'complaint' => 'complaint-details.php?id=' . $complaintId . '#paanyaya-preparation',
    default => ((int) ($_SESSION['role_id'] ?? 0) === 1 ? '../dashboard/admin-dashboard.php' : '../dashboard/clerk-dashboard.php#clerkPaanyayaPreparation'),
};
$backLabel = match ($returnKey) {
    'paanyaya' => '← Back to Paanyaya List',
    'complaint' => '← Back to Complaint Details',
    default => '← Back to Dashboard',
};

if ($complaintId <= 0 || !agapCanAccessComplaint($preparationDb, $complaintId, agapSessionUserId(), agapGetRoleName($preparationDb), 'read')) {
    $_SESSION['flash'] = [
        'type' => 'warning',
        'title' => 'Intake Unavailable',
        'message' => 'Select a valid LISO-approved intake to prepare or preview its Paanyaya letter.',
    ];
    header('Location: ' . $backUrl, true, 303);
    exit;
}

$ctx = agapLoadPaanyayaStageContext($preparationDb, $complaintId, $invitationNumber);
$complaint = $ctx['complaint'];
$preparation = $ctx['preparation'];
$sysSettings = $ctx['sysSettings'];
$paanyayaServers = $ctx['paanyayaServers'];

if (!$complaint || !$preparation) {
    $_SESSION['flash'] = [
        'type' => 'warning',
        'title' => 'Paanyaya Preparation Unavailable',
        'message' => 'This intake is not currently eligible for ' . ($invitationNumber === 2 ? '2nd' : '1st') . ' Paanyaya letter preparation.',
    ];
    header('Location: ' . $backUrl, true, 303);
    exit;
}

$savedAppointment = (string) ($preparation['appointment_at'] ?? '');
$defaultDate = $savedAppointment !== '' ? substr($savedAppointment, 0, 10) : '';
if ($defaultDate === '') {
    $cursor = new DateTimeImmutable('+1 day');
    while (in_array((int) $cursor->format('N'), [6, 7], true)) {
        $cursor = $cursor->modify('+1 day');
    }
    $defaultDate = $cursor->format('Y-m-d');
}
$defaultTime = $savedAppointment !== '' ? substr($savedAppointment, 11, 5) : '09:00';
$defaultVenue = trim((string) ($preparation['venue'] ?? '')) ?: 'Tanggapan ng Barangay Tumana';

$prepNarrative = trim((string) ($preparation['narrative'] ?? ($complaint['narrative'] ?? '')));
$serviceOutcome = $ctx['serviceOutcome'];
$latestService = $ctx['latestService'];
$isReprintMode = !empty($preparation['ready_at']) && (!$latestService || $serviceOutcome !== 'Not Delivered');

$seedPayload = [
    'complaint_id' => $complaintId,
    'invitation_number' => $invitationNumber,
    'party_version' => PaanyayaPreparationService::partyVersion($ctx['preparationParties']),
    'doc_title' => $invitationNumber === 2 ? 'I K A L A W A N G   P A A N Y A Y A' : 'P A A N Y A Y A',
    'complainant_display' => implode(' / ', $ctx['compNamesList']) ?: $ctx['compDisplay'],
    'complainant_address' => $ctx['compAddrDisplay'],
    'respondent_display' => implode(' / ', $ctx['respNamesList']) ?: $ctx['respDisplay'],
    'respondent_address' => $ctx['respAddrDisplay'],
    'salaysay' => $prepNarrative !== '' ? $prepNarrative : 'naisin nilang magkausap at magkaliwanagan.',
    'mode' => $isReprintMode ? 'reprint' : 'dispatch',
    'rescheduled' => !empty($preparation['rescheduled']),
];

$refLabel = trim((string) ($complaint['intake_reference'] ?: ($complaint['complaint_number'] ?: ('CMP-' . $complaintId))));
$pageTitle = ($invitationNumber === 2 ? '2nd' : '1st') . ' Paanyaya Letter | ' . $refLabel;

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/dashboard.css') ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?= filemtime(__DIR__ . '/../../assets/css/complaints.css') ?>">
<link rel="stylesheet" href="../../assets/css/case-details-modern.css?v=<?= filemtime(__DIR__ . '/../../assets/css/case-details-modern.css') ?>">
<link rel="stylesheet" href="../../assets/css/paanyaya-preparation.css?v=<?= filemtime(__DIR__ . '/../../assets/css/paanyaya-preparation.css') ?>">
<style>
    .pny-standalone-shell { max-width: 1320px; margin: 0 auto; padding: 16px 20px 28px; display: grid; gap: 14px; }
    .pny-standalone-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; }
    .pny-standalone-meta { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    @media (max-width: 960px) {
        .pny-editor-split-grid { grid-template-columns: 1fr !important; }
    }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content case-details-main">
        <?php include '../../layouts/navbar.php'; ?>

        <main class="pny-standalone-shell">
            <div class="pny-standalone-bar">
                <div class="pny-standalone-meta">
                    <a href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>" class="cd-btn-soft" style="text-decoration:none;"><?= htmlspecialchars($backLabel, ENT_QUOTES, 'UTF-8') ?></a>
                    <span class="liso-compact-ref-pill"><?= htmlspecialchars($refLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    <strong style="font-size:0.96rem; color:#0f172a;">
                        <?= htmlspecialchars($ctx['compDisplay'] . ' vs. ' . $ctx['respDisplay'], ENT_QUOTES, 'UTF-8') ?>
                    </strong>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <?php if (!empty($preparation['prepared_at'])): ?>
                        <a href="paanyaya-dialogue.php?id=<?= $complaintId ?>&amp;inv=<?= $invitationNumber ?>&amp;return=<?= urlencode($returnKey) ?>" class="cd-btn-soft" style="text-decoration:none;">
                            Dialogue &amp; Service Tracking &rarr;
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php
            $pnyEditorInline = true;
            $pnyEditorCancelUrl = $backUrl;
            include __DIR__ . '/partials/paanyaya-letter-editor.php';
            ?>
        </main>
    </div>
</div>

<script src="../../assets/js/complaints.js?v=<?= filemtime(__DIR__ . '/../../assets/js/complaints.js') ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    window.__agapPaanyayaReturnUrl = <?= json_encode($backUrl) ?>;
    if (typeof window.openPaanyayaEditableModal === 'function') {
        window.openPaanyayaEditableModal(
            <?= json_encode($seedPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
            <?= json_encode($defaultDate) ?>,
            <?= json_encode($defaultTime) ?>,
            <?= json_encode($defaultVenue) ?>
        );
    }
});
</script>

<?php include '../../layouts/footer.php'; ?>
