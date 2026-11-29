<?php
session_start();

require_once '../../controllers/ResidentController.php';
require_once '../../services/IdempotencyService.php';

$isJson = (!empty($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json')) ||
    (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') ||
    (isset($_GET['format']) && $_GET['format'] === 'json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if ($isJson) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
        exit;
    }
    header('Location: ../../../frontend/pages/residents/resident-list.php');
    exit;
}

if (!isset($_SESSION['user_id'], $_SESSION['role_id']) || !in_array((int) $_SESSION['role_id'], [1, 2], true)) {
    if ($isJson) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Authentication required.']);
        exit;
    }
    header('Location: ../../../frontend/pages/auth/login.php');
    exit;
}

$controller = new ResidentController();
$result = IdempotencyService::run(
    (new Database())->connect(),
    'residents_create',
    (int) $_SESSION['user_id'],
    $_POST,
    static fn (): array => $controller->store($_POST),
    ['lock_payload' => true, 'window_seconds' => 6]
);

if ($isJson) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($result['success'] ? 201 : 422);
    echo json_encode($result);
    exit;
}

$_SESSION['resident_flash'] = [
    'type' => $result['success'] ? 'success' : 'error',
    'message' => $result['message'],
];

header('Location: ../../../frontend/pages/residents/resident-list.php');
exit;
