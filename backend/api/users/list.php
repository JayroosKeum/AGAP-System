<?php

ini_set('display_errors', '0');
ob_start();
session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/../../controllers/UserController.php';

$respond = static function (array $payload, int $status = 200): void {
    if (ob_get_length() !== false && ob_get_length() > 0) {
        ob_clean();
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    $respond(['success' => false, 'message' => 'Method not allowed.'], 405);
}
if (!in_array((int) ($_SESSION['role_id'] ?? 0), [1, 12], true)) {
    $respond(['success' => false, 'message' => 'Administrator access is required.'], 403);
}
$currentUserId = (int) ($_SESSION['user_id'] ?? 0);
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $controller = new UserController();
    $respond([
        'success' => true,
        'current_user_id' => $currentUserId,
        'users' => $controller->index(true),
        'roles' => $controller->staffRoles(),
    ], 200);
} catch (Throwable $e) {
    error_log('users/list.php error: ' . $e->getMessage());
    $respond([
        'success' => false,
        'message' => 'Unable to load staff accounts right now. Please try again.',
    ], 500);
}
