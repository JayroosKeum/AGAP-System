<?php

declare(strict_types=1);

require_once __DIR__ . '/../../services/SecurityBootstrap.php';
SecurityBootstrap::startSession();
require_once __DIR__ . '/../../services/CsrfService.php';
require_once __DIR__ . '/../../services/EmailOtpService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

CsrfService::enforceForApiRequest();

$raw = file_get_contents('php://input');
$payload = json_decode((string) $raw, true);
if (!is_array($payload)) {
    $payload = $_POST;
}

$email = trim((string) ($payload['email'] ?? ''));
$otp = trim((string) ($payload['otp'] ?? ''));

$result = EmailOtpService::verifyOtp($email, $otp);
if (empty($result['success'])) {
    http_response_code(422);
}

echo json_encode($result, JSON_UNESCAPED_UNICODE);
