<?php

declare(strict_types=1);

session_start();
$actor = (int) ($_SESSION['user_id'] ?? 0);
if ($actor < 1 || !in_array((int) ($_SESSION['role_id'] ?? 0), [1, 2], true)) {
    http_response_code(403);
    exit('Only the Lupon Clerk or Administrator may record dialogue outcomes here.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit;
}

require_once __DIR__ . '/../../models/Paanyaya.php';

$id = filter_var($_POST['complaint_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$number = filter_var($_POST['invitation_number'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2]]);
$action = $_POST['action'] ?? '';
if (!$id || !$number || !in_array($action, ['minutes', 'docket'], true)) {
    http_response_code(400);
    exit('A valid complaint, invitation, and dialogue action are required.');
}

$db = (new Database())->connect();
if (!PaanyayaPreparationService::managesDialogue($db, $id)) {
    http_response_code(404);
    exit('This complaint has no prepared Paanyaya invitation.');
}

$model = new Paanyaya($db);
$pendingMed = $_SESSION['paanyaya_pending_mediation'][$id] ?? [];
$docketPayload = $_POST;
if ($action === 'docket') {
    if (trim((string) ($docketPayload['mediation_date'] ?? '')) === '' && !empty($pendingMed['mediation_date'])) {
        $docketPayload['mediation_date'] = $pendingMed['mediation_date'];
    }
    if (trim((string) ($docketPayload['mediation_time'] ?? '')) === '' && !empty($pendingMed['mediation_time'])) {
        $docketPayload['mediation_time'] = $pendingMed['mediation_time'];
    }
}
$result = $action === 'docket'
    ? $model->escalateToFormalDocketing($id, $actor, null, $docketPayload)
    : $model->recordMinutes($id, 'Paanyaya ' . $number, $_POST, $actor);

if ($action === 'minutes' && !empty($result['success'])) {
    $medDatePost = trim((string) ($_POST['mediation_date'] ?? ''));
    $medTimePost = trim((string) ($_POST['mediation_time'] ?? ''));
    if (($_POST['outcome'] ?? '') === 'Escalate_Mediation' && $medDatePost !== '' && $medTimePost !== '') {
        $_SESSION['paanyaya_pending_mediation'][$id] = [
            'mediation_date' => $medDatePost,
            'mediation_time' => $medTimePost,
        ];
    } else {
        unset($_SESSION['paanyaya_pending_mediation'][$id]);
    }
}

if ($action === 'docket' && !empty($result['success'])) {
    unset($_SESSION['paanyaya_pending_mediation'][$id]);
    $medDate = trim((string) ($docketPayload['mediation_date'] ?? ''));
    $medTime = trim((string) ($docketPayload['mediation_time'] ?? ''));
    if (empty($result['hearing_id']) && $medDate !== '' && $medTime !== '') {
        require_once __DIR__ . '/../../models/Summons.php';
        $summonRes = (new Summons($db))->issueFirstSummon($id, $actor, [
            'mediation_date' => $medDate,
            'mediation_time' => $medTime,
        ]);
        if (!empty($summonRes['success'])) {
            $result['message'] .= ' 1st Formal Mediation scheduled for ' . date('M j, Y', strtotime($medDate)) . ' at ' . date('g:i A', strtotime($medTime)) . '.';
        } elseif (!empty($summonRes['message'])) {
            $result['message'] .= ' (Mediation schedule note: ' . $summonRes['message'] . ')';
        }
    }
}

$old = [];
if (!$result['success'] && in_array($action, ['minutes', 'docket'], true)) {
    foreach (['dialogue_date', 'complainant_attended', 'respondent_attended', 'outcome', 'discussion_summary', 'agreed_terms', 'mediation_date', 'mediation_time', 'allow_immediate_escalation', 'filing_fee_status', 'filing_fee_or_number', 'filing_fee_amount', 'filing_fee_waiver_reason'] as $field) {
        if (is_string($_POST[$field] ?? null)) {
            $old[$field] = mb_substr($_POST[$field], 0, 10000);
        }
    }
}
$_SESSION['paanyaya_preparation_flash'] = [
    'complaint_id' => $id,
    'invitation_number' => $number,
    'type' => $result['success'] ? 'success' : 'error',
    'message' => $result['message'],
    'old' => $old,
];
$returnTo = trim((string) ($_POST['return_to'] ?? ''));
$returnCtx = in_array(trim((string) ($_POST['return_ctx'] ?? '')), ['dashboard', 'paanyaya', 'complaint'], true)
    ? trim((string) $_POST['return_ctx'])
    : 'paanyaya';
if ($returnTo === 'paanyaya_dialogue' && !($action === 'docket' && !empty($result['success']))) {
    $dlgUrl = '../../../frontend/pages/complaints/paanyaya-dialogue.php?id=' . $id . '&inv=' . $number . '&return=' . urlencode($returnCtx);
    header('Location: ' . $dlgUrl, true, 303);
    exit;
}

$target = match (true) {
    $action === 'docket' && $result['success'] => '&tab=mediation',
    ($result['action'] ?? '') === 'request_paanyaya_2' => '#paanyaya-invitation-2',
    default => '#paanyaya-dialogue-' . $number,
};
header('Location: ../../../frontend/pages/complaints/complaint-details.php?id=' . $id . $target, true, 303);
