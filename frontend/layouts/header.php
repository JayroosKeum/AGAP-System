<?php
require_once __DIR__ . '/../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::applyHttpHeaders();
require_once __DIR__ . '/../../backend/services/CsrfService.php';

if (session_status() === PHP_SESSION_NONE) {
    SecurityBootstrap::startSession();
}

$headerCsrfToken = CsrfService::token();
$headerFlashMessages = [];
if (!empty($_SESSION['complaint_flash']) && is_array($_SESSION['complaint_flash']) && !empty($_SESSION['complaint_flash']['message'])) {
    $headerFlashMessages[] = [
        'message' => (string) $_SESSION['complaint_flash']['message'],
        'type' => (string) ($_SESSION['complaint_flash']['type'] ?? 'success'),
        'title' => isset($_SESSION['complaint_flash']['title']) ? (string) $_SESSION['complaint_flash']['title'] : null,
    ];
    if (isset($_SESSION['complaint_flash']['old'])) {
        $_SESSION['complaint_flash'] = ['old' => $_SESSION['complaint_flash']['old']];
    } else {
        unset($_SESSION['complaint_flash']);
    }
}
if (!empty($_SESSION['resident_flash']) && is_array($_SESSION['resident_flash']) && !empty($_SESSION['resident_flash']['message'])) {
    $headerFlashMessages[] = [
        'message' => (string) $_SESSION['resident_flash']['message'],
        'type' => (string) ($_SESSION['resident_flash']['type'] ?? 'success'),
        'title' => isset($_SESSION['resident_flash']['title']) ? (string) $_SESSION['resident_flash']['title'] : null,
    ];
    unset($_SESSION['resident_flash']);
}
if (!empty($_SESSION['flash']) && is_array($_SESSION['flash']) && !empty($_SESSION['flash']['message'])) {
    $headerFlashMessages[] = [
        'message' => (string) $_SESSION['flash']['message'],
        'type' => (string) ($_SESSION['flash']['type'] ?? 'success'),
        'title' => isset($_SESSION['flash']['title']) ? (string) $_SESSION['flash']['title'] : null,
    ];
    unset($_SESSION['flash']);
}
$headerIsResident = (($_SESSION['role_name'] ?? '') === 'Resident' || (int) ($_SESSION['role_id'] ?? 0) === 5);
require_once __DIR__ . '/../../backend/services/AiTranscriptionUsageService.php';
$headerAiTranscriptionConfig = AiTranscriptionUsageService::getConfig();
?>
<!DOCTYPE html>
<?php if ($headerIsResident): ?>
<html lang="tl" data-agap-lang="tl" data-default-lang="tl" data-resident-portal="1">
<?php else: ?>
<html lang="en">
<?php endif; ?>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="agap-csrf-token" content="<?php echo htmlspecialchars($headerCsrfToken, ENT_QUOTES, 'UTF-8'); ?>">
    <?php require __DIR__ . '/connectivity.php'; ?>
    <meta name="agap-authenticated" content="<?= isset($_SESSION['user_id']) ? '1' : '0' ?>">
    <meta name="agap-user-id" content="<?= (int) ($_SESSION['user_id'] ?? 0) ?>">
    <meta name="agap-role-id" content="<?= (int) ($_SESSION['role_id'] ?? 0) ?>">
    <meta name="agap-role-name" content="<?= htmlspecialchars((string) ($_SESSION['role_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
    <meta name="theme-color" content="#102b2d">
    <link rel="icon" type="image/jpeg" href="../../assets/images/tumana_logo.jpg">
    <?php if ($headerIsResident): ?>
    <title data-en="AGAP | Automated Grievance Assistance Platform">AGAP | Plataporma ng Tulong sa Sumbong ng Barangay</title>
    <?php else: ?>
    <title data-tl="AGAP | Plataporma ng Tulong sa Sumbong ng Barangay">AGAP | Automated Grievance Assistance Platform</title>
    <?php endif; ?>
    <link rel="stylesheet" href="../../assets/css/app.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/app.css'); ?>">
    <link rel="stylesheet" href="../../assets/css/notifications.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/notifications.css'); ?>">
    <link rel="stylesheet" href="../../assets/css/forms.css?v=<?php echo filemtime(__DIR__ . '/../assets/css/forms.css'); ?>">
    <link rel="stylesheet" href="../../assets/vendor/flatpickr/flatpickr.min.css">
    <script src="../../assets/vendor/flatpickr/flatpickr.min.js"></script>
    <script src="../../assets/js/notifications.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/notifications.js'); ?>"></script>
    <script src="../../assets/js/i18n.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/i18n.js'); ?>"></script>
    <script src="../../assets/js/draft-manager.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/draft-manager.js'); ?>"></script>
    <script src="../../assets/js/draft-autosave.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/draft-autosave.js'); ?>"></script>
    <script src="../../assets/js/field-validator.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/field-validator.js'); ?>"></script>
    <script src="../../assets/js/forms.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/forms.js'); ?>"></script>
    <script src="../../assets/js/category-picker.js?v=<?php echo filemtime(__DIR__ . '/../assets/js/category-picker.js'); ?>"></script>
    <script>
        window.AGAP_AI_TRANSCRIPTION_CONFIG = <?= json_encode([
            'max_duration_sec' => (int) ($headerAiTranscriptionConfig['max_duration_sec'] ?? 120),
            'max_chars' => (int) ($headerAiTranscriptionConfig['max_chars'] ?? 15000),
            'max_capture_bytes' => 4 * 1024 * 1024,
            'max_wav_bytes' => 1792 * 1024,
        ], JSON_UNESCAPED_SLASHES) ?>;
    </script>
    <script>
        (function() {
            try {
                var saved = localStorage.getItem('agap_sidebar_collapsed');
                var isMedium = window.innerWidth > 900 && window.innerWidth <= 1024;
                if (saved === 'true' || (saved === null && isMedium)) {
                    document.documentElement.classList.add('sidebar-collapsed');
                } else if (saved === 'false') {
                    document.documentElement.classList.add('sidebar-expanded');
                }
                var fontPxMap = { '0': '14px', '1': '16px', '2': '18px', '3': '20px' };
                var fStep = localStorage.getItem('agap_font_scale_step');
                if (fStep === null && localStorage.getItem('agap_lupon_font_size') === 'large') fStep = '2';
                if (fStep !== null && fontPxMap[fStep]) {
                    document.documentElement.style.fontSize = fontPxMap[fStep];
                    document.documentElement.setAttribute('data-agap-font-step', fStep);
                }
            } catch (e) {}
        })();
    </script>
</head>
<body>

<?php if (!empty($headerFlashMessages)): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const flashes = <?php echo json_encode($headerFlashMessages); ?>;
    flashes.forEach(function(f) {
        if (window.agapNotify && f && f.message) {
            window.agapNotify(f.message, f.type || 'success', f.title || null);
        }
    });
});
</script>
<?php endif; ?>
