<?php

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../controllers/SettingsController.php';

header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$roleId = (int)($_SESSION['role_id'] ?? 0);

if ($userId <= 0) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthenticated session.']);
    exit;
}

$controller = new SettingsController();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode($controller->getSettings($roleId));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $data = $_POST;
    }
    $result = $controller->updateSettings($data, $userId, $roleId);
    if (($result['code'] ?? '') === 'ADMIN_ONLY_SETTING') {
        http_response_code(403);
    }
    echo json_encode($result);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
