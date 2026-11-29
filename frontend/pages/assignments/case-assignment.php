<?php
session_start();
if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../auth/login.php?error=login_required');
    exit;
}
require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/middleware/rbac.php';
$rbacDb = (new Database())->connect();
if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk'], $rbacDb)) {
    agapRedirectUnauthorizedPage($rbacDb);
}

header('Location: ../cases/case-list.php', true, 303);
exit;
