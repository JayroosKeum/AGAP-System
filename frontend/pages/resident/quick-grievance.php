<?php
declare(strict_types=1);
session_start();
if (!isset($_SESSION['user_id']) || ($_SESSION['role_name'] ?? '') !== 'Resident') {
    header('Location: login.php?error=login_required', true, 303); exit;
}
require_once '../../../backend/config/database.php';
require_once '../../../backend/services/CsrfService.php';
require_once '../../../backend/services/QuickGrievanceService.php';
$service = new QuickGrievanceService();
try {
    $profile = $service->residentContext((int) $_SESSION['user_id']);
} catch (Throwable $profileError) {
    error_log('Quick grievance page profile load failed: ' . $profileError->getMessage());
    $_SESSION['resident_flash'] = ['type' => 'error', 'message' => 'Your resident profile could not be loaded. Please try again or contact the barangay office.'];
    header('Location: dashboard.php', true, 303); exit;
}
$complaintId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
$draft = $complaintId ? $service->findOwned($complaintId, (int) $_SESSION['user_id']) : null;
if ($complaintId && !$draft) {
    $_SESSION['resident_flash'] = ['type' => 'error', 'message' => 'That Quick Grievance draft was not found or can no longer be edited.'];
    header('Location: dashboard.php', true, 303); exit;
}
$attachments = [];
if ($draft) {
    $attachmentStmt = (new Database())->connect()->prepare('SELECT attachment_id, file_name, file_type, uploaded_at FROM complaint_attachments WHERE complaint_id = ? ORDER BY attachment_id DESC');
    $attachmentStmt->execute([$complaintId]);
    $attachments = $attachmentStmt->fetchAll(PDO::FETCH_ASSOC);
}
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$displayName = trim(implode(' ', array_filter([$profile['first_name'] ?? '', $profile['middle_name'] ?? '', $profile['last_name'] ?? ''])));
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Quick Grievance | AGAP</title><link rel="icon" href="../../assets/images/tumana_logo.jpg">
<link rel="stylesheet" href="../../assets/css/resident-dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/resident-dashboard.css') ?>">
<link rel="stylesheet" href="../../assets/css/resident-quick-grievance.css?v=<?= filemtime(__DIR__ . '/../../assets/css/resident-quick-grievance.css') ?>">
<script src="../../assets/js/resident-quick-grievance.js?v=<?= filemtime(__DIR__ . '/../../assets/js/resident-quick-grievance.js') ?>" defer></script></head>
<body class="resident-dashboard-page"><?php include __DIR__ . '/../../layouts/resident-topbar.php'; ?>
<main class="qg-shell"><a class="qg-back" href="dashboard.php">← Back to dashboard</a>
<section class="qg-header"><div><span class="qg-kicker">AUTHENTICATED RESIDENT INTAKE</span><h1>Quick Grievance Submission</h1><p>Submit the essential details now and complete supporting information later.</p></div>
<?php if ($draft): ?><span class="qg-reference"><?= $e($draft['intake_reference']) ?> · Draft / Needs Completion</span><?php endif; ?></section>
<div class="qg-grid"><form id="quickGrievanceForm" class="qg-card" novalidate>
<input type="hidden" name="csrf_token" value="<?= $e(CsrfService::token()) ?>"><input type="hidden" name="complaint_id" value="<?= (int) $complaintId ?>">
<section><h2>Account-bound resident details</h2><p class="qg-help">These details come from your existing resident profile and cannot create another RES-TMN account.</p>
<div class="qg-profile-grid"><label>Resident handle<input value="<?= $e($profile['username'] ?? '') ?>" readonly></label><label>Verified name<input value="<?= $e($displayName) ?>" readonly></label><label>Contact number<input value="<?= $e($profile['contact_no'] ?? '') ?>" readonly></label><label>Tumana address<input value="<?= $e(trim(($profile['address'] ?? '') . ' ' . ($profile['purok'] ?? ''))) ?>" readonly></label></div>
<?php if (empty($profile['residency_verified'])): ?><div class="qg-warning">Your profile is still pending residency verification. You may save a draft, but BPSO submission stays locked until verification is complete.</div><?php endif; ?></section>
<section><h2>Essential details</h2><div class="qg-two"><label>Respondent first name <span>*</span><input name="respondent_first_name" maxlength="100" required value="<?= $e($draft['respondent_first_name'] ?? '') ?>"><small data-error-for="respondent_first_name"></small></label><label>Respondent last name <span>*</span><input name="respondent_last_name" maxlength="100" required value="<?= $e($draft['respondent_last_name'] ?? '') ?>"><small data-error-for="respondent_last_name"></small></label></div>
<div class="qg-two"><label>Respondent contact (optional)<input name="respondent_contact_no" maxlength="20" value="<?= $e($draft['respondent_contact_no'] ?? '') ?>"></label><label>Respondent address <em>required for BPSO submission</em><input name="respondent_address" maxlength="255" value="<?= $e($draft['respondent_address'] ?? '') ?>"><small data-error-for="respondent_address"></small></label></div>
<label>Basic incident summary / narrative <span>*</span><textarea name="narrative" minlength="10" maxlength="10000" required><?= $e($draft['narrative'] ?? '') ?></textarea><small data-error-for="narrative"></small></label></section>
<section><h2>Complete now or later</h2><p class="qg-help">These fields may be left blank when saving a draft, but they are required before preliminary BPSO review.</p>
<label>Incident location<input name="incident_location" maxlength="255" value="<?= $e($draft['incident_location'] ?? '') ?>"><small data-error-for="incident_location"></small></label>
<div class="qg-two"><label>Incident date<input type="date" name="incident_date" max="<?= date('Y-m-d') ?>" value="<?= $e($draft['incident_date'] ?? '') ?>"><small data-error-for="incident_date"></small></label><label>Incident time<input type="time" name="incident_time" value="<?= $e(isset($draft['incident_time']) ? substr((string)$draft['incident_time'],0,5) : '') ?>"><small data-error-for="incident_time"></small><span class="qg-check"><input type="checkbox" name="incident_time_unknown" value="1" <?= !empty($draft['is_time_unknown']) ? 'checked' : '' ?>> Exact time is unknown</span></label></div>
<label class="qg-consent"><input type="checkbox" name="privacy_ack" value="1" <?= !empty($draft['privacy_notice_acknowledged']) ? 'checked' : '' ?>> I confirm that this information may be used by Barangay Tumana for grievance screening and case processing.</label><small data-error-for="privacy_ack"></small><small data-error-for="profile"></small></section>
<section><h2>Supporting attachment (optional)</h2><p class="qg-help">Add one image, PDF, or supported document each time you save. You can return and add more later.</p><label>Choose a file<input type="file" name="attachment" accept=".jpg,.jpeg,.png,.pdf,.doc,.docx"></label>
<?php if ($attachments): ?><ul class="qg-files"><?php foreach ($attachments as $attachment): ?><li><span><?= $e($attachment['file_name']) ?></span><small><?= $e(date('M j, Y · g:i A', strtotime((string) $attachment['uploaded_at']))) ?></small></li><?php endforeach; ?></ul><?php endif; ?></section>
<div id="qgMessage" class="qg-message" hidden></div><div class="qg-actions"><button type="button" data-qg-action="draft" class="qg-secondary">Save Draft / Needs Completion</button><button type="button" data-qg-action="submit" class="qg-primary">Submit for Preliminary BPSO Review →</button></div>
</form><aside class="qg-side"><h2>How this works</h2><ol><li><b>Save once.</b> A draft gets one QGR reference.</li><li><b>Resume the same record.</b> Continue it from your dashboard.</li><li><b>Staff gate.</b> BPSO and LISO cannot advance an incomplete draft.</li></ol><p>For emergencies or immediate danger, contact the appropriate emergency service instead of relying on this form.</p></aside></div></main></body></html>
