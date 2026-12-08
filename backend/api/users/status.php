<?php

ini_set('display_errors', '0');
ob_start();
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../controllers/UserController.php';

$respond = static function (array $payload, int $status = 200): void {
    if (ob_get_length() !== false && ob_get_length() > 0) {
        ob_clean();
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $respond(['success' => false, 'message' => 'Method not allowed.'], 405);
}

if (!in_array((int) ($_SESSION['role_id'] ?? 0), [1, 12], true) || !isset($_SESSION['user_id'])) {
    $respond(['success' => false, 'message' => 'Administrator access is required.'], 403);
}

try {
    $raw = file_get_contents('php://input');
    $input = json_decode((string) $raw, true);
    if (!is_array($input) || empty($input)) {
        $input = $_POST;
    }

    $userId = (int) ($input['user_id'] ?? 0);
    $status = trim((string) ($input['status'] ?? ''));

    $result = (new UserController())->setStatus($userId, $status, (int) $_SESSION['user_id']);
    $respond($result, !empty($result['success']) ? 200 : 422);
} catch (Throwable $e) {
    error_log('users/status.php error: ' . $e->getMessage());
    $respond(['success' => false, 'message' => 'Unable to update staff account status right now.'], 500);
}
