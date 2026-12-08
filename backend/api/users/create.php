<?php

ini_set('display_errors', '0');
ob_start();
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../controllers/UserController.php';
require_once __DIR__ . '/../../services/CsrfService.php';
require_once __DIR__ . '/../../services/IdempotencyService.php';

$respond = static function (array $payload, int $status = 200): void {
    if (ob_get_length() !== false && ob_get_length() > 0) {
        ob_clean();
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (!CsrfService::expectsJson()) {
        CsrfService::redirectBrowser('../../../frontend/pages/users/user-list.php');
    }
    $respond(['success' => false, 'message' => 'Method not allowed.'], 405);
}
if (!in_array((int) ($_SESSION['role_id'] ?? 0), [1, 12], true) || !isset($_SESSION['user_id'])) {
    $respond(['success' => false, 'message' => 'Administrator access is required.'], 403);
}

try {
    $actorUserId = (int) $_SESSION['user_id'];
    $result = IdempotencyService::run(
        (new Database())->connect(),
        'users_create',
        $actorUserId,
        $_POST,
        static fn (): array => (new UserController())->create($_POST, $actorUserId),
        ['lock_payload' => true, 'window_seconds' => 6]
    );
    $respond($result, !empty($result['success']) ? 201 : 422);
} catch (Throwable $e) {
    error_log('users/create.php error: ' . $e->getMessage());
    $respond(['success' => false, 'message' => 'Unable to create the staff account right now.'], 500);
}
