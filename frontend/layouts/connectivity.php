<?php // Load before page scripts in every portal, including standalone Resident pages. ?>
<?php if (!isset($headerCsrfToken) && session_status() === PHP_SESSION_ACTIVE):
    require_once __DIR__ . '/../../backend/services/CsrfService.php'; ?>
<meta name="agap-csrf-token" content="<?= htmlspecialchars(CsrfService::token(), ENT_QUOTES, 'UTF-8') ?>">
<?php endif; ?>
<link rel="manifest" href="../../manifest.webmanifest">
<link rel="stylesheet" href="../../assets/css/connectivity.css?v=<?= filemtime(__DIR__ . '/../assets/css/connectivity.css') ?>">
<link rel="stylesheet" href="../../assets/css/offline-sync.css?v=<?= filemtime(__DIR__ . '/../assets/css/offline-sync.css') ?>">
<link rel="stylesheet" href="../../assets/css/global-loading.css?v=<?= filemtime(__DIR__ . '/../assets/css/global-loading.css') ?>">
<script src="../../assets/js/connectivity.js?v=<?= filemtime(__DIR__ . '/../assets/js/connectivity.js') ?>"></script>
<script src="../../assets/js/request-guard.js?v=<?= filemtime(__DIR__ . '/../assets/js/request-guard.js') ?>"></script>
<script src="../../assets/js/offline-sync.js?v=<?= filemtime(__DIR__ . '/../assets/js/offline-sync.js') ?>"></script>
<script src="../../assets/js/global-loading.js?v=<?= filemtime(__DIR__ . '/../assets/js/global-loading.js') ?>"></script>
