<?php
// Local browser test router. Never exercise production APIs or a real database.
if (getenv('AGAP_CONNECTIVITY_TEST') !== '1') { http_response_code(404); exit; }
if (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) === '/backend/api/health.php') {
    require __DIR__ . '/../../backend/api/health.php';
    exit;
}
require_once __DIR__ . '/../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['connectivity_test_saves'] = ($_SESSION['connectivity_test_saves'] ?? 0) + 1;
    $_SESSION['connectivity_test_flash'] = 'Saved once';
    header('Location: /__connectivity/result', true, 303);
    exit;
}
header('Content-Type: application/json');
echo json_encode(['saves' => $_SESSION['connectivity_test_saves'] ?? 0, 'flash' => $_SESSION['connectivity_test_flash'] ?? null]);
