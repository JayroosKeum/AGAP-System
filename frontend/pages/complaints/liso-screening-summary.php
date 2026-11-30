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
        'message' => 'Select a completed screening entry to view its summary.',
    ];
    header('Location: liso-completed-screenings.php');
    exit;
}

if (!agapCanAccessComplaint($db, $complaintId, $userId, $activeRoleName, 'read')) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => "Screening summary for complaint #{$complaintId} could not be found or is unavailable.",
    ];
    header('Location: liso-completed-screenings.php');
    exit;
}

$record = agapLisoLoadComplaintRecord($db, $complaintId);
if (!$record || !empty($record['is_draft'])) {
    $_SESSION['complaint_flash'] = [
        'type' => 'warning',
        'message' => "Screening summary for complaint #{$complaintId} could not be found.",
    ];
    header('Location: liso-completed-screenings.php');
    exit;
}

$decision = (string) ($record['screening_decision'] ?? 'Pending');
if (in_array($decision, ['Pending', 'Needs Information'], true) && empty($record['case_id'])) {
    header('Location: liso-screening.php?id=' . $complaintId);
    exit;
}

$rulingMeta = agapLisoResolveRulingMeta($record);
$catMeta = agapLisoResolveCategoryDisplay($record);
$officerName = agapLisoFormatStaffName((string) ($record['liso_reviewer_name'] ?? ''));
$timestampRaw = (string) ($record['liso_reviewed_at'] ?: ($record['liso_endorsed_at'] ?: ($record['updated_at'] ?: ($record['created_at'] ?? ''))));
$timestampFmt = $timestampRaw !== '' ? date('M j, Y g:i A', strtotime($timestampRaw)) : 'Not recorded';
$remarksText = trim((string) ($record['review_notes'] ?? ''));
$counselingNotes = trim((string) ($record['liso_counseling_notes'] ?? ''));
$narrative = trim((string) ($record['narrative'] ?? ''));
$bpsoNotes = trim((string) ($record['bpso_private_notes'] ?? ''));

$pageTitle = 'LISO Screening Summary | ' . $record['ref_display'];
include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/complaints.css'); ?>">
<link rel="stylesheet" href="../../assets/css/case-details-modern.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/case-details-modern.css'); ?>">
<style>
    .liso-sum-shell { max-width: 1080px; margin: 0 auto; padding: 18px 20px 36px; display: grid; gap: 16px; }
    .liso-sum-topbar { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .liso-sum-back { display: inline-flex; align-items: center; gap: 7px; padding: 8px 14px; border-radius: 9px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: 0.84rem; font-weight: 700; text-decoration: none; }
    .liso-sum-back:hover { background: #f8fafc; }
    .liso-sum-card { background: #fff; border: 1px solid #dbe3ef; border-radius: 14px; padding: 20px 22px; display: grid; gap: 18px; box-shadow: 0 3px 12px rgba(15, 23, 42, 0.04); }
    .liso-sum-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; padding-bottom: 14px; border-bottom: 1px solid #e2e8f0; }
    .liso-sum-badge { display: inline-flex; align-items: center; padding: 6px 13px; border-radius: 999px; font-size: 0.78rem; font-weight: 800; border: 1px solid transparent; }
    .liso-sum-badge.is-eligible { background: #dcfce7; color: #166534; border-color: #86efac; }
    .liso-sum-badge.is-referred { background: #dbeafe; color: #1e40af; border-color: #93c5fd; }
    .liso-sum-badge.is-rejected { background: #ffe4e6; color: #9f1239; border-color: #fda4af; }
    .liso-sum-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
    .liso-sum-cell { padding: 12px 14px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; }
    .liso-sum-cell span { display: block; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #64748b; }
    .liso-sum-cell strong { display: block; margin-top: 5px; font-size: 0.9rem; color: #0f172a; line-height: 1.4; }
    .liso-sum-cell small { display: block; margin-top: 3px; font-size: 0.76rem; color: #475569; }
    .liso-sum-block { padding: 14px 16px; border-radius: 10px; border: 1px solid #e2e8f0; background: #f8fafc; display: grid; gap: 6px; }
    .liso-sum-block h2 { margin: 0; font-size: 0.8rem; text-transform: uppercase; letter-spacing: 0.04em; color: #475569; }
    .liso-sum-block p { margin: 0; font-size: 0.9rem; color: #0f172a; line-height: 1.55; }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content case-details-main">
        <?php include '../../layouts/navbar.php'; ?>

        <main class="liso-sum-shell">
            <div class="liso-sum-topbar">
                <a href="liso-completed-screenings.php" class="liso-sum-back">
                    <span aria-hidden="true">&larr;</span>
                    <span>Back to Completed Screenings</span>
                </a>
                <a href="../dashboard/lupon-dashboard.php#jurisdictionQueue" class="liso-sum-back">Pending Screenings Queue</a>
            </div>

            <section class="liso-sum-card" aria-labelledby="lisoSummaryHeading">
                <header class="liso-sum-head">
                    <div>
                        <span class="liso-compact-ref-pill"><?= htmlspecialchars($record['ref_display'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php if (!empty($record['bpso_blotter_no'])): ?>
                            <span class="liso-compact-ref-pill" style="background:#f0fdfa;border-color:#99f6e4;color:#115e59;">Blotter <?= htmlspecialchars((string) $record['bpso_blotter_no'], ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>
                        <h1 id="lisoSummaryHeading" style="margin:8px 0 4px;font-size:1.3rem;color:#0f172a;">
                            <?= htmlspecialchars($record['complainant_display'] . ' vs. ' . $record['respondent_display'], ENT_QUOTES, 'UTF-8') ?>
                        </h1>
                        <?php if (!empty($record['complaint_title'])): ?>
                            <p style="margin:0;color:#64748b;font-size:0.86rem;"><?= htmlspecialchars((string) $record['complaint_title'], ENT_QUOTES, 'UTF-8') ?></p>
                        <?php endif; ?>
                    </div>
                    <span class="liso-sum-badge is-<?= htmlspecialchars($rulingMeta['tone'], ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($rulingMeta['badge'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </header>

                <!-- Official Read-Only LISO Screening Decision Grid -->
                <div class="liso-sum-grid">
                    <div class="liso-sum-cell">
                        <span>Jurisdiction Ruling</span>
                        <strong><?= htmlspecialchars($rulingMeta['ruling'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <small>Complaint Status: <?= htmlspecialchars((string) ($record['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                    <div class="liso-sum-cell">
                        <span>Assigned Case Type &amp; KP Category</span>
                        <strong><?= htmlspecialchars((string) ($record['case_type'] ?? 'Civil'), ENT_QUOTES, 'UTF-8') ?> &middot; <?= htmlspecialchars($catMeta['primary'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php if ($catMeta['secondary'] !== ''): ?>
                            <small>Secondary: <?= htmlspecialchars($catMeta['secondary'], ENT_QUOTES, 'UTF-8') ?></small>
                        <?php endif; ?>
                    </div>
                    <div class="liso-sum-cell">
                        <span>Forwarding Destination</span>
                        <strong><?= htmlspecialchars($rulingMeta['destination'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <?php if (!empty($record['case_status'])): ?>
                            <small>Formal Case Status: <?= htmlspecialchars((string) $record['case_status'], ENT_QUOTES, 'UTF-8') ?></small>
                        <?php endif; ?>
                    </div>
                    <div class="liso-sum-cell">
                        <span>Screening Timestamp &amp; Officer</span>
                        <strong><?= htmlspecialchars($timestampFmt, ENT_QUOTES, 'UTF-8') ?></strong>
                        <small>Screened by <?= htmlspecialchars($officerName, ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                </div>

                <!-- LISO Remarks -->
                <div class="liso-sum-block" style="background:#f0fdf4; border-color:#bbf7d0;">
                    <h2>LISO Screening Remarks</h2>
                    <p><?= $remarksText !== '' ? nl2br(htmlspecialchars($remarksText, ENT_QUOTES, 'UTF-8')) : 'No additional screening remarks were recorded.' ?></p>
                    <?php if ($counselingNotes !== '' && $counselingNotes !== $remarksText): ?>
                        <h2 style="margin-top:10px;">Pre-Filing Counseling &amp; Jurisdictional Basis</h2>
                        <p><?= nl2br(htmlspecialchars($counselingNotes, ENT_QUOTES, 'UTF-8')) ?></p>
                    <?php endif; ?>
                    <?php if ($decision === 'Referred' && !empty($record['liso_endorsement_agency'])): ?>
                        <div style="margin-top:8px;">
                            <a href="../../../backend/api/complaints/endorsement-slip.php?complaint_id=<?= $complaintId ?>" target="_blank" rel="noopener" class="cd-btn-soft" style="background:#1d4ed8; color:#fff; border-color:#1d4ed8; text-decoration:none;">Print Endorsement Slip</a>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Evaluated Parties, Incident & Narrative Context (Read-Only) -->
                <div class="liso-sum-grid">
                    <div class="liso-sum-cell" style="background:#fff;">
                        <span>May Sumbong (Complainant)</span>
                        <strong><?= htmlspecialchars($record['complainant_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <small><?= htmlspecialchars($record['complainant_address'], ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                    <div class="liso-sum-cell" style="background:#fff;">
                        <span>Ipinagsusumbong (Respondent)</span>
                        <strong><?= htmlspecialchars($record['respondent_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <small><?= htmlspecialchars($record['respondent_address'], ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                    <div class="liso-sum-cell" style="background:#fff;">
                        <span>Incident Date &amp; Location</span>
                        <strong><?= htmlspecialchars($record['incident_datetime_display'], ENT_QUOTES, 'UTF-8') ?></strong>
                        <small><?= htmlspecialchars($record['incident_place_display'], ENT_QUOTES, 'UTF-8') ?></small>
                    </div>
                </div>

                <div class="liso-sum-block" style="background:#fff;">
                    <h2>Salaysay ng Pangyayari (Evaluated Narrative)</h2>
                    <p><?= $narrative !== '' ? nl2br(htmlspecialchars($narrative, ENT_QUOTES, 'UTF-8')) : 'Walang nakasaad na salaysay.' ?></p>
                </div>

                <?php if ($bpsoNotes !== ''): ?>
                    <div class="liso-sum-block">
                        <h2>BPSO Validation Notes</h2>
                        <p><?= nl2br(htmlspecialchars($bpsoNotes, ENT_QUOTES, 'UTF-8')) ?></p>
                    </div>
                <?php endif; ?>
            </section>
        </main>
    </div>
</div>

<?php include '../../layouts/footer.php'; ?>
