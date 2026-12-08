<?php

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../controllers/SettingsController.php';

header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$userId = (int) ($_SESSION['user_id'] ?? 0);
$roleId = (int) ($_SESSION['role_id'] ?? 0);

if ($userId <= 0 || !in_array($roleId, [1, 2], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized. Only Administrators and Lupon Clerks can update the e-signature.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$action = trim((string) ($_POST['action'] ?? 'upload'));
$controller = new SettingsController();

if ($action === 'reset') {
    echo json_encode($controller->resetESignature($userId, $roleId));
    exit;
}

if ($action === 'draw') {
    $signatureData = (string) ($_POST['signature_data'] ?? '');
    if ($signatureData === '') {
        echo json_encode(['success' => false, 'message' => 'No drawn signature data received.']);
        exit;
    }
    echo json_encode($controller->saveDrawnESignature($signatureData, $userId, $roleId));
    exit;
}

if (empty($_FILES['signature_file'])) {
    echo json_encode(['success' => false, 'message' => 'No signature image uploaded.']);
    exit;
}

echo json_encode($controller->uploadESignature($_FILES['signature_file'], $userId, $roleId));
