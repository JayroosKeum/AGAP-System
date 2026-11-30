<?php

require_once '../../controllers/AuthController.php';
require_once __DIR__ . '/../../services/CsrfService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../../../frontend/pages/resident/register.php', true, 303);
    exit;
}

if (!CsrfService::validateRequest()) {
    CsrfService::redirectBrowser('../../../frontend/pages/resident/register.php?error=session_expired');
}

if (($_POST['account_mode'] ?? '') === 'quick') {
    header('Location: ../../../frontend/pages/resident/register.php?error=quick_disabled', true, 303);
    exit;
}
$auth = new AuthController();
$result = $auth->registerResident($_POST);
if (!$result['success']) {
    $code = in_array(($result['code'] ?? ''), ['validation', 'duplicate', 'google_required'], true)
        ? $result['code']
        : 'unavailable';
    header('Location: ../../../frontend/pages/resident/register.php?error=' . rawurlencode($code), true, 303);
    exit;
}

$notice = !empty($result['google_verified']) ? 'email_verified' : 'registered';
if (!empty($_SESSION['user_id']) && ($_SESSION['role_name'] ?? '') === 'Resident') {
    header('Location: ../../../frontend/pages/complaints/complaint-create.php', true, 303);
    exit;
}
header('Location: ../../../frontend/pages/resident/login.php?notice=' . $notice, true, 303);
exit;
