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
$fullName = trim((string) ($payload['full_name'] ?? ''));
$firstName = trim((string) (strtok($fullName, ' ') ?: ($payload['first_name'] ?? 'Resident')));

$result = EmailOtpService::sendOtp($email, $firstName);
if (empty($result['success'])) {
    $status = match ($result['code'] ?? '') {
        'cooldown' => 429,
        'mail_failed' => 500,
        default => 422,
    };
    http_response_code($status);
}

echo json_encode($result, JSON_UNESCAPED_UNICODE);
