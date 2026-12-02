<?php

ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');

try {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
        exit;
    }

    require_once __DIR__ . '/../../config/database.php';
    require_once __DIR__ . '/../../middleware/rbac.php';
    $db = (new Database())->connect();
    if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member', 'Summons Server', 'Resident', 'BPSO', 'Barangay Secretary', 'Secretary'], $db)) {
        http_response_code(403);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'message' => 'Unauthorized.'
        ]);
        exit;
    }

    $rawInput = file_get_contents('php://input');
    $json = $rawInput ? json_decode($rawInput, true) : null;

    $ids = [];
    if (!empty($json['notification_ids']) && is_array($json['notification_ids'])) {
        $ids = array_filter(array_map('intval', $json['notification_ids']), fn($i) => $i > 0);
    } elseif (!empty($_POST['notification_ids'])) {
        if (is_array($_POST['notification_ids'])) {
            $ids = array_filter(array_map('intval', $_POST['notification_ids']), fn($i) => $i > 0);
        } else {
            $ids = array_filter(array_map('intval', explode(',', (string) $_POST['notification_ids'])), fn($i) => $i > 0);
        }
    } elseif (!empty($_POST['notification_id'])) {
        $singleId = (int) $_POST['notification_id'];
        if ($singleId > 0) $ids = [$singleId];
    } elseif (!empty($json['notification_id'])) {
        $singleId = (int) $json['notification_id'];
        if ($singleId > 0) $ids = [$singleId];
    }

    if (empty($ids)) {
        http_response_code(422);
        echo json_encode([
            'status' => 'error',
            'success' => false,
            'message' => 'A valid notification ID or list of IDs is required.'
        ]);
        exit;
    }

    require_once __DIR__ . '/../../controllers/NotificationController.php';

    $controller = new NotificationController();
    if (count($ids) === 1) {
        $result = $controller->delete(reset($ids), (int) $_SESSION['user_id']);
    } else {
        $result = $controller->deleteMultiple($ids, (int) $_SESSION['user_id']);
    }

    http_response_code($result['success'] ? 200 : 422);
    echo json_encode($result);
} catch (Throwable $e) {
    error_log("Notifications delete.php exception: " . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'success' => false,
        'message' => 'Unable to delete notification(s).',
        'error_detail' => $e->getMessage()
    ]);
}
