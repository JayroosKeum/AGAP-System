<?php

require_once '../../controllers/AuthController.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../../../frontend/pages/auth/login.php', true, 303);
    exit;
}

$username = trim((string) ($_POST['username'] ?? ''));
$password = (string) ($_POST['password'] ?? '');
$auth = new AuthController();

if ($username === '' || $password === '' || !$auth->loginStaff($username, $password)) {
    if ($auth->getLastErrorCode() === 'account_locked') {
        $mins = max(1, (int) $auth->getLastLockoutMinutes());
        header('Location: ../../../frontend/pages/auth/login.php?error=account_locked&minutes=' . $mins, true, 303);
        exit;
    }
    header('Location: ../../../frontend/pages/auth/login.php?error=invalid_credentials', true, 303);
    exit;
}

if (($_SESSION['role_name'] ?? '') === 'Resident') {
    header('Location: ../../../frontend/pages/resident/dashboard.php', true, 303);
    exit;
}

if (($_SESSION['role_name'] ?? '') === 'BPSO') {
    header('Location: ../../../frontend/pages/dashboard/bpso-dashboard.php', true, 303);
    exit;
}

if (in_array(trim((string) ($_SESSION['role_name'] ?? '')), ['Barangay Secretary', 'Secretary'], true)) {
    header('Location: ../../../frontend/pages/dashboard/secretary-dashboard.php', true, 303);
    exit;
}

switch ((int) $_SESSION['role_id']) {
    case 1:
        header('Location: ../../../frontend/pages/dashboard/admin-dashboard.php', true, 303);
        break;
    case 2:
        header('Location: ../../../frontend/pages/dashboard/clerk-dashboard.php', true, 303);
        break;
    case 3:
        header('Location: ../../../frontend/pages/dashboard/lupon-dashboard.php', true, 303);
        break;
    case 4:
        header('Location: ../../../frontend/pages/dashboard/server-dashboard.php', true, 303);
        break;
    default:
        session_unset();
        session_destroy();
        header('Location: ../../../frontend/pages/auth/login.php?error=invalid_credentials', true, 303);
        break;
}

exit;
