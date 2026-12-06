<?php
require_once '../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();
require_once '../../../backend/config/database.php';
require_once '../../../backend/middleware/rbac.php';

if (!agapHasRole(['Super Administrator', 'Administrator', 'Secretary', 'Barangay Secretary', 'BPSO'], (new Database())->connect())) {
    $roleId = (int) ($_SESSION['role_id'] ?? 0);
    $fallback = match ($roleId) {
        2 => '../dashboard/clerk-dashboard.php',
        3 => '../dashboard/lupon-dashboard.php',
        4 => '../dashboard/server-dashboard.php',
        6 => '../dashboard/bpso-dashboard.php',
        default => '../auth/login.php',
    };
    header('Location: ' . $fallback);
    exit;
}

header('Location: user-list.php?tab=residents');
exit;
