<?php // Load before page scripts in every portal, including standalone Resident pages. ?>
<?php if (!isset($headerCsrfToken) && session_status() === PHP_SESSION_ACTIVE):
    require_once __DIR__ . '/../../backend/services/CsrfService.php'; ?>
<meta name="agap-csrf-token" content="<?= htmlspecialchars(CsrfService::token(), ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<link rel="stylesheet" href="../../assets/css/connectivity.css?v=<?= filemtime(__DIR__ . '/../assets/css/connectivity.css') ?>">
<script src="../../assets/js/connectivity.js?v=<?= filemtime(__DIR__ . '/../assets/js/connectivity.js') ?>"></script>
<script src="../../assets/js/request-guard.js?v=<?= filemtime(__DIR__ . '/../assets/js/request-guard.js') ?>"></script>
