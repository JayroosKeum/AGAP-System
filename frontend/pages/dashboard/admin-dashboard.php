<?php
require_once '../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();
require_once '../../../backend/config/database.php';
require_once '../../../backend/middleware/rbac.php';

// The administrator overview contains management-wide statistics and report
// controls, so it must not be rendered for an expired session or another role.
if (!isset($_SESSION['user_id'], $_SESSION['role_id']) || (int) $_SESSION['role_id'] !== 1) {
    agapRedirectUnauthorizedPage();
}

require_once '../../../backend/models/Setting.php';
$captainName = '';
$barangayName = 'Barangay Tumana';
$cityName = 'Marikina City';
try {
    $captainName = trim((string) Setting::getSetting('captain_name', ''));
    $barangayName = trim((string) Setting::getSetting('barangay_name', 'Barangay Tumana')) ?: 'Barangay Tumana';
    $cityName = trim((string) Setting::getSetting('city_name', 'Marikina City')) ?: 'Marikina City';
} catch (Throwable) {
    // Fallback to session username below
}
if ($captainName === '') {
    $captainName = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? 'Punong Barangay'));
}

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/reports.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/reports.css'); ?>">
<link rel="stylesheet" href="../../assets/css/official-reports.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/official-reports.css'); ?>">
<link rel="stylesheet" href="../../assets/css/admin-dashboard-light.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/admin-dashboard-light.css'); ?>">

<div class="dashboard-layout">

    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content pb-captain-main">

        <?php include '../../layouts/navbar.php'; ?>

        <?php include '../../layouts/admin-dashboard-overview.php'; ?>

    </div>

</div>

<script src="../../assets/js/docket-drag-schedule.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/docket-drag-schedule.js'); ?>"></script>
<script src="../../assets/js/admin-dashboard-light.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/admin-dashboard-light.js'); ?>"></script>

<?php include '../../layouts/footer.php'; ?>
