<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();
if (empty($_SESSION['user_id']) || ($_SESSION['role_name'] ?? '') !== 'Resident') {
    header('Location: login.php?error=login_required', true, 303);
    exit;
}
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
setcookie('agap_portal', 'resident', ['expires' => time() + 86400, 'path' => '/', 'samesite' => 'Lax']);

require_once __DIR__ . '/../../../backend/services/ResidentComplaintTimeline.php';
require_once __DIR__ . '/../../../backend/services/CsrfService.php';
require_once __DIR__ . '/../../../backend/services/ClosureWorkflowService.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$residentUserId = (int) $_SESSION['user_id'];
$db = (new Database())->connect();
$timeline = $id ? (new ResidentComplaintTimeline($db))->find($id, $residentUserId) : null;
if (!$timeline) {
    http_response_code(404);
}
$closureService = new ClosureWorkflowService($db);
$error = null;
$message = '';
$closureFeedback = null;
if ($timeline && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $closureAction = is_string($_POST['closure_action'] ?? null) ? trim($_POST['closure_action']) : '';
    if (in_array($closureAction, ['confirm', 'object'], true)) {
        if (!CsrfService::validateRequest()) {
            http_response_code(419);
            $error = 'Your form expired. Please try again.';
        } else {
            $objectionReason = trim((string) ($_POST['objection_reason'] ?? ''));
            $resp = $closureService->respond($closureAction, (int) $id, $residentUserId, null, null, $objectionReason);
            if (!empty($resp['success'])) {
                $_SESSION['resident_closure_feedback'] = $resp['message'] ?? 'Your closure response was saved.';
                header('Location: complaint.php?id=' . $id . '#closure-verification', true, 303);
                exit;
            }
            http_response_code((int) ($resp['http_code'] ?? 422));
            $error = $resp['message'] ?? 'Unable to record your closure response.';
        }
    } else {
        $message = is_string($_POST['response'] ?? null) ? trim($_POST['response']) : '';
        $requestId = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!CsrfService::validateRequest()) {
            http_response_code(419);
            $error = 'Your form expired. Please try again.';
        } elseif (!$requestId) {
            http_response_code(422);
            $error = 'Select a valid request before replying.';
        } else {
            try {
                (new ComplaintInformationService($db))->reply($id, $residentUserId, $requestId, $message);
                $_SESSION['resident_reply_confirmation'] = $id;
                header('Location: complaint.php?id=' . $id . '#timeline', true, 303);
                exit;
            } catch (DomainException $exception) {
                http_response_code(422);
                $error = $exception->getMessage();
            } catch (Throwable $exception) {
                error_log('Resident complaint reply: ' . $exception->getMessage());
                http_response_code(500);
                $error = 'Unable to save your reply. Please try again.';
            }
            $timeline = (new ResidentComplaintTimeline($db))->find($id, $residentUserId);
        }
    }
}
$closureFeedback = $_SESSION['resident_closure_feedback'] ?? null;
unset($_SESSION['resident_closure_feedback']);
$pendingClosure = null;
if ($timeline) {
    foreach ($closureService->getHistoryForComplaint((int) $id) as $crRow) {
        if (($crRow['status'] ?? '') === 'Pending') {
            $pendingClosure = $crRow;
            break;
        }
    }
}
$confirmed = $id && ($_SESSION['resident_reply_confirmation'] ?? null) === $id;
if ($confirmed) {
    unset($_SESSION['resident_reply_confirmation']);
}
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$complaint = $timeline['complaint'] ?? null;
$request = $timeline['request'] ?? null;
$parties = $timeline['parties'] ?? ['complainants' => [], 'respondents' => []];
$complainants = $parties['complainants'] ?? [];
$respondents = $parties['respondents'] ?? [];
$compNamesSummary = $complainants
    ? implode(', ', array_map(static fn (array $p): string => (string) ($p['name'] ?? ''), $complainants))
    : ((($complaint['identity_submission_mode'] ?? '') === 'Withheld') ? 'Identity Withheld' : '');
$respNamesSummary = $respondents
    ? implode(', ', array_map(static fn (array $p): string => (string) ($p['name'] ?? ''), $respondents))
    : '';
?>
<!doctype html>
<html lang="tl" data-agap-lang="tl" data-default-lang="tl" data-resident-portal="1">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php require __DIR__ . '/../../layouts/connectivity.php'; ?>
    <meta name="theme-color" content="#102b2d">
    <title data-en="Concern details | AGAP Resident Portal">Detalye ng Sumbong | AGAP Portal ng Residente</title>
    <link rel="icon" type="image/jpeg" href="../../assets/images/tumana_logo.jpg">
    <link rel="stylesheet" href="../../assets/css/notifications.css?v=<?= filemtime(__DIR__ . '/../../assets/css/notifications.css') ?>">
    <link rel="stylesheet" href="../../assets/css/resident-dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/resident-dashboard.css') ?>">
    <script src="../../assets/js/notifications.js?v=<?= filemtime(__DIR__ . '/../../assets/js/notifications.js') ?>" defer></script>
    <script src="../../assets/js/i18n.js?v=<?= filemtime(__DIR__ . '/../../assets/js/i18n.js') ?>" defer></script>
</head>
<body class="resident-dashboard-page">
    <?php include __DIR__ . '/../../layouts/resident-topbar.php'; ?>
    <main class="resident-dashboard-shell resident-detail-shell">
        <a class="resident-text-link" href="dashboard.php#my-concerns" data-en="← Back to my concerns">&larr; Bumalik sa aking mga sumbong</a>
        <?php if (!$complaint): ?>
            <section class="resident-panel resident-concerns-panel">
                <h1 data-en="Concern unavailable">Hindi magamit ang sumbong</h1>
                <p data-en="Open a concern from your dashboard to view its progress.">Magbukas ng sumbong mula sa iyong talaan upang makita ang progreso nito.</p>
            </section>
        <?php else: ?>
            <section class="rd-hero-card resident-detail-heading" aria-labelledby="concern-title">
                <div class="rd-hero-copy">
                    <p class="rd-hero-sub"><?= $escape($complaint['intake_reference'] ?: $complaint['complaint_number'] ?: 'Naisumiteng sumbong') ?></p>
                    <h1 id="concern-title"><?= $escape($complaint['complaint_title']) ?></h1>
                    <?php if ($compNamesSummary !== '' || $respNamesSummary !== ''): ?>
                        <p style="margin: 4px 0 0; font-size: 0.92rem; color: rgba(255, 255, 255, 0.9); font-weight: 600;">
                            <?= $escape($compNamesSummary !== '' ? $compNamesSummary : 'Nagreklamo') ?>
                            <?php if ($respNamesSummary !== ''): ?>
                                <span style="opacity: 0.78; font-weight: 400;">vs.</span>
                                <?= $escape($respNamesSummary) ?>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                    <?php if ($request): ?><a class="resident-primary-action" href="#reply" data-en="Reply to information request">Sumagot sa kahilingan ng impormasyon</a><?php endif; ?>
                </div>
            </section>
            <?php if ($complainants || $respondents): ?>
                <section class="resident-panel resident-concerns-panel" aria-labelledby="parties-involved-title" style="padding: 18px 22px;">
                    <h2 id="parties-involved-title" style="margin: 0 0 12px; font-size: 16px;" data-en="Parties Involved">Mga Panig sa Usapin</h2>
                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 12px;">
                        <div style="background: #f8faf9; border: 1px solid #d9e6de; border-radius: 10px; padding: 12px 14px;">
                            <div style="font-size: 11px; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; color: #1b6553; margin-bottom: 6px;" data-en="Complainant">Nagreklamo (Complainant)</div>
                            <?php if (!$complainants): ?>
                                <div style="font-size: 13px; color: #526762;" data-en="Identity withheld / not listed">Hindi nakalista</div>
                            <?php else: ?>
                                <?php foreach ($complainants as $idx => $comp): ?>
                                    <div style="<?= $idx > 0 ? 'margin-top: 8px; padding-top: 8px; border-top: 1px dashed #d9e6de;' : '' ?>">
                                        <div style="font-size: 14px; font-weight: 700; color: #102b2d;"><?= $escape($comp['name']) ?></div>
                                        <?php if (!empty($comp['contact_no'])): ?>
                                            <div style="font-size: 12px; color: #475569; margin-top: 2px;"><span data-en="Contact:">Telepono:</span> <?= $escape($comp['contact_no']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($comp['address'])): ?>
                                            <div style="font-size: 12px; color: #475569; margin-top: 2px;"><span data-en="Address:">Tirahan:</span> <?= $escape($comp['address']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <div style="background: #f8faf9; border: 1px solid #d9e6de; border-radius: 10px; padding: 12px 14px;">
                            <div style="font-size: 11px; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase; color: #b45309; margin-bottom: 6px;" data-en="Respondent">Inireklamo (Respondent)</div>
                            <?php if (!$respondents): ?>
                                <div style="font-size: 13px; color: #526762;" data-en="Not specified">Hindi nakalagay</div>
                            <?php else: ?>
                                <?php foreach ($respondents as $idx => $resp): ?>
                                    <div style="<?= $idx > 0 ? 'margin-top: 8px; padding-top: 8px; border-top: 1px dashed #d9e6de;' : '' ?>">
                                        <div style="font-size: 14px; font-weight: 700; color: #102b2d;"><?= $escape($resp['name']) ?></div>
                                        <?php if (!empty($resp['contact_no'])): ?>
                                            <div style="font-size: 12px; color: #475569; margin-top: 2px;"><span data-en="Contact:">Telepono:</span> <?= $escape($resp['contact_no']) ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($resp['address'])): ?>
                                            <div style="font-size: 12px; color: #475569; margin-top: 2px;"><span data-en="Address:">Tirahan:</span> <?= $escape($resp['address']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
            <?php endif; ?>
            <?php if ($error): ?><p class="resident-detail-feedback tone-attention" role="alert"><?= $escape($error) ?></p><?php endif; ?>
            <?php if ($closureFeedback): ?><p id="closure-verification" class="resident-detail-feedback tone-progress" role="status"><?= $escape($closureFeedback) ?></p><?php endif; ?>
            <?php if ($pendingClosure): ?>
                <section id="closure-verification" class="resident-panel resident-concerns-panel" aria-labelledby="closure-verify-title">
                    <h2 id="closure-verify-title" data-en="Pending Close Verification">Nakabinbing Kumpirmasyon ng Pagsasara</h2>
                    <div style="display:grid;gap:4px;margin:0 0 12px;line-height:1.5;">
                        <div><strong data-en="Proposed Resolution:">Iminungkahing Resolusyon:</strong> <?= $escape($pendingClosure['resolution_type']) ?></div>
                        <div><strong data-en="Reason:">Dahilan:</strong> <?= $escape($pendingClosure['request_reason']) ?></div>
                        <div><strong data-en="Response Deadline:">Huling Araw ng Tugon:</strong> <?= $escape(date('M j, Y · g:i A', strtotime((string) $pendingClosure['expires_at']))) ?></div>
                    </div>
                    <form method="post" action="complaint.php?id=<?= $id ?>#closure-verification" style="display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:12px;">
                        <input type="hidden" name="csrf_token" value="<?= $escape(CsrfService::token()) ?>">
                        <input type="hidden" name="closure_action" value="confirm">
                        <button class="rd-hero-cta" type="submit" id="btnResidentConfirmClosure" data-en="Confirm Final Closure">Kumpirmahin ang Pinal na Pagsasara</button>
                    </form>
                    <form method="post" action="complaint.php?id=<?= $id ?>#closure-verification" class="resident-reply-form">
                        <input type="hidden" name="csrf_token" value="<?= $escape(CsrfService::token()) ?>">
                        <input type="hidden" name="closure_action" value="object">
                        <label for="closure-objection-reason" data-en="If obligations are incomplete or inaccurate, submit an objection to reopen the case:">Kung kulang o hindi tama ang pagtupad sa kasunduan, magsumite ng pagtutol upang muling buksan ang kaso:</label>
                        <textarea id="closure-objection-reason" name="objection_reason" rows="3" maxlength="1000" required placeholder="Ipaliwanag kung bakit dapat manatiling aktibo ang sumbong na ito..." data-en-placeholder="Explain why this complaint should remain active..."></textarea>
                        <button class="resident-primary-action" type="submit" id="btnResidentObjectClosure" data-en="Object & Block Closure">Tumutol at Pigilan ang Pagsasara</button>
                    </form>
                </section>
            <?php endif; ?>
            <?php if ($confirmed): ?><p class="resident-detail-feedback tone-progress" role="status" data-en="Reply sent. Your concern is back with the screening officer.">Naipadala na ang iyong sagot. Ibinalik na sa tagasuring opisyal ang iyong sumbong.</p><?php endif; ?>
            <?php if ($request): ?>
                <section id="reply" class="resident-panel resident-concerns-panel" aria-labelledby="reply-title">
                    <h2 id="reply-title" data-en="Reply to the barangay">Sumagot sa barangay</h2>
                    <p class="resident-message"><?= $escape($request['request_message']) ?></p>
                    <form class="resident-reply-form" method="post" action="complaint.php?id=<?= $id ?>#reply">
                        <input type="hidden" name="csrf_token" value="<?= $escape(CsrfService::token()) ?>">
                        <input type="hidden" name="request_id" value="<?= $escape($request['request_id']) ?>">
                        <label for="resident-response" data-en="Your response">Ang iyong sagot</label>
                        <textarea id="resident-response" name="response" rows="5" maxlength="<?= ComplaintInformationService::RESPONSE_LIMIT ?>" required><?= $escape(mb_substr($message, 0, ComplaintInformationService::RESPONSE_LIMIT)) ?></textarea>
                        <button class="rd-hero-cta" type="submit" data-en="Send response">Ipadala ang sagot</button>
                    </form>
                </section>
            <?php elseif (($complaint['screening_decision'] ?? '') === 'Referred' && !empty($complaint['liso_endorsement_agency'])): ?>
                <div class="resident-detail-feedback tone-progress" role="status">
                    <strong data-en="Pre-Filing Counseling & Agency Endorsement:">Paunang Payo at Pag-endorso sa Ahensya:</strong>
                    <span data-en="This matter falls outside Katarungang Pambarangay jurisdiction and has been endorsed by LISO to">Ang usaping ito ay wala sa saklaw ng Katarungang Pambarangay at ini-endorso ng LISO sa</span> <strong><?= $escape($complaint['liso_endorsement_agency']) ?></strong>.
                    <?php if (!empty($complaint['liso_counseling_notes'])): ?>
                        <br><span><strong data-en="Counseling Note:">Tala ng Payo:</strong> <?= $escape($complaint['liso_counseling_notes']) ?></span>
                    <?php endif; ?>
                    <div style="margin-top:8px;">
                        <a class="resident-text-link" href="../../../backend/api/complaints/endorsement-slip.php?complaint_id=<?= (int) $id ?>" target="_blank" rel="noopener" data-en="Print / View Official Endorsement Slip →">I-print / Tingnan ang Opisyal na Endorsement Slip &rarr;</a>
                    </div>
                </div>
            <?php elseif ($complaint['screening_decision'] === 'Needs Information'): ?>
                <p class="resident-detail-feedback tone-attention" data-en="Contact the barangay office with your reference number to ask what information is needed.">Makipag-ugnayan sa tanggapan ng barangay dala ang iyong reference number upang malaman kung anong detalye ang kailangan.</p>
            <?php elseif (($complaint['bpso_status'] ?? '') === 'Rejected'): ?>
                <div class="resident-detail-feedback tone-attention" role="status">
                    <strong data-en="Submission Returned by BPSO:">Ibinalik ng BPSO ang Isinumite:</strong>
                    <?= $escape(trim((string) ($complaint['bpso_rejection_reason'] ?? 'Insufficient details provided.'))) ?>
                    <br><span data-en="You may visit the Barangay Tumana BPSO Desk in person (walk-in) to provide complete details and file your complaint.">Maaari kang magtungo nang personal (walk-in) sa <strong>Barangay Tumana BPSO Desk</strong> upang magbigay ng kumpletong detalye at maihain ang iyong reklamo.</span>
                </div>
            <?php elseif (($complaint['bpso_status'] ?? '') === 'Pending BPSO Review'): ?>
                <p class="resident-detail-feedback tone-progress" data-en="Your online submission is currently in BPSO Validation. No barangay visit is needed while BPSO verifies your details and forwards the complaint to LISO.">Kasalukuyang nasa <strong>Pagsusuri ng BPSO</strong> ang iyong online na sumbong. Hindi kailangang pumunta sa barangay habang biniberipika ng BPSO ang iyong detalye bago ipasa sa LISO.</p>
            <?php endif; ?>

            <section id="timeline" class="resident-panel resident-concerns-panel" aria-labelledby="timeline-title">
                <h2 id="timeline-title" data-en="Complaint timeline">Kasaysayan ng sumbong</h2>
                <ol class="resident-timeline">
                    <?php foreach ($timeline['events'] as $event): ?>
                        <li>
                            <time datetime="<?= $escape(str_replace(' ', 'T', $event['date'])) ?>"><?= $escape(date(strlen($event['date']) > 10 ? 'M j, Y · g:i A' : 'M j, Y', strtotime($event['date']))) ?></time>
                            <h3><?= $escape($event['title']) ?></h3>
                            <?php if ($event['detail'] !== ''): ?><p class="resident-message"><?= $escape($event['detail']) ?></p><?php endif; ?>
                            <?php if ($event['reply']): ?><a class="resident-text-link" href="#reply" data-en="Go to reply form">Pumunta sa form ng pagsagot</a><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </section>
        <?php endif; ?>
    </main>
</body>
</html>
