<?php

declare(strict_types=1);

session_start();
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../services/CsrfService.php';
require_once __DIR__ . '/../../services/IdempotencyService.php';
require_once __DIR__ . '/../../services/QuickGrievanceService.php';
require_once __DIR__ . '/../../controllers/ComplaintController.php';

header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']); exit;
}
if (!isset($_SESSION['user_id']) || ($_SESSION['role_name'] ?? '') !== 'Resident') {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Sign in with a resident account to use Quick Grievance.']); exit;
}
CsrfService::enforceForApiRequest();
$payload = $_POST;
$db = (new Database())->connect();
$result = IdempotencyService::run($db, 'resident_quick_grievance', (int) $_SESSION['user_id'], $payload,
    static fn (): array => (new QuickGrievanceService())->save((int) $_SESSION['user_id'], $payload),
    ['lock_payload' => true, 'window_seconds' => 8, 'entity_id' => (string) ($payload['complaint_id'] ?? 'new')]
);
if (!empty($result['success']) && empty($result['idempotent_replay']) && empty($result['duplicate_suppressed'])
    && isset($_FILES['attachment']) && (int) ($_FILES['attachment']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
    $upload = (new ComplaintController())->addAttachment((int) $result['complaint_id'], $_FILES['attachment']);
    if (empty($upload['success'])) {
        $result['attachment_warning'] = (string) ($upload['message'] ?? 'The attachment could not be uploaded.');
        $result['message'] .= ' The record was saved, but please try the attachment again.';
    }
}
http_response_code(!empty($result['success']) ? 200 : 422);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
