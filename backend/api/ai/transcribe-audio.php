<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);

session_start();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

require_once __DIR__ . '/../../services/CsrfService.php';
require_once __DIR__ . '/../../services/AiRequestRateLimit.php';

// Verify authentication
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized access. Please log in.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed. Only POST is accepted.']);
    exit;
}

CsrfService::enforceForApiRequest();

$maxRequestBytes = (int) (ceil((25 * 1024 * 1024) / 3) * 4) + 4096;
if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxRequestBytes) {
    http_response_code(413);
    echo json_encode(['success' => false, 'message' => 'Audio request exceeds the 25MB limit.']);
    exit;
}

$audio = $_FILES['audio'] ?? ($_FILES['file'] ?? null);
$mime = '';
$consent = $_POST['external_ai_consent'] ?? null;
$audioDurationSec = isset($_POST['audio_duration_sec']) ? (float) $_POST['audio_duration_sec'] : 0.0;

if ($audio === null) {
    $rawInput = file_get_contents('php://input', false, null, 0, $maxRequestBytes + 1);
    if ($rawInput === false || strlen($rawInput) > $maxRequestBytes) {
        http_response_code(413);
        echo json_encode(['success' => false, 'code' => 'AUDIO_TOO_LARGE', 'message' => 'Audio request exceeds the 25MB limit.']);
        exit;
    }
    $json = json_decode($rawInput, true);
    $audio = is_string($json['audio_base64'] ?? null) ? $json['audio_base64'] : null;
    $mime = $json['mime_type'] ?? 'audio/webm';
    $consent = $json['external_ai_consent'] ?? null;
    $audioDurationSec = isset($json['audio_duration_sec']) ? (float) $json['audio_duration_sec'] : $audioDurationSec;
}

if ((!is_array($audio) && (!is_string($audio) || trim($audio) === '')) || !is_string($mime)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'No valid audio recording was received.']);
    exit;
}

if (!in_array($consent, [true, 1, '1', 'true'], true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Confirm that this recording may be sent to Google Gemini for processing.']);
    exit;
}
if (is_array($audio) && in_array($audio['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    require_once __DIR__ . '/../../services/AiTranscriptionUsageService.php';
    AiTranscriptionUsageService::logRequest([
        'user_id' => (int) $_SESSION['user_id'],
        'role_name' => (string) ($_SESSION['role_name'] ?? ''),
        'audio_duration_sec' => max(0.0, $audioDurationSec),
        'audio_bytes' => (int) ($audio['size'] ?? 0),
        'mime_type' => (string) ($audio['type'] ?? $mime),
        'status' => 'rejected_too_large',
        'error_code' => 'AUDIO_TOO_LARGE',
    ]);
    http_response_code(413);
    echo json_encode(['success' => false, 'code' => 'AUDIO_TOO_LARGE', 'message' => 'This recording exceeds the server’s upload limit. Try a shorter clip or type your complaint manually.']);
    exit;
}
if (!AiRequestRateLimit::consumeConfigured()) {
    require_once __DIR__ . '/../../services/AiTranscriptionUsageService.php';
    AiTranscriptionUsageService::logRequest([
        'user_id' => (int) $_SESSION['user_id'],
        'role_name' => (string) ($_SESSION['role_name'] ?? ''),
        'audio_duration_sec' => max(0.0, $audioDurationSec),
        'audio_bytes' => is_array($audio) ? (int) ($audio['size'] ?? 0) : strlen((string) $audio),
        'mime_type' => is_array($audio) ? (string) ($audio['type'] ?? $mime) : $mime,
        'status' => 'rate_limited',
        'error_code' => 'RATE_LIMIT_EXCEEDED',
    ]);
    http_response_code(429);
    echo json_encode(['success' => false, 'code' => 'RATE_LIMIT_EXCEEDED', 'message' => 'Too many AI transcription requests. Please wait a moment before trying again, or type your complaint manually.']);
    exit;
}

try {
    require_once __DIR__ . '/../../controllers/AiServiceController.php';
    $controller = new AiServiceController();
    $userId = (int) $_SESSION['user_id'];
    $roleName = (string) ($_SESSION['role_name'] ?? '');
    session_write_close();
    $result = $controller->transcribeAudio($audio, $mime, [
        'audio_duration_sec' => max(0.0, $audioDurationSec),
        'user_id' => $userId,
        'role_name' => $roleName,
    ]);

    if (!$result['success'] && array_key_exists('http_status', $result)) {
        $upstreamStatus = (int) $result['http_status'];
        $upstreamMsg = (string) ($result['message'] ?? '');
        error_log('AGAP transcribe-audio upstream failure (' . $upstreamStatus . '): ' . ($upstreamMsg !== '' ? $upstreamMsg : 'unknown'));
        $rateLimited = $upstreamStatus === 429;
        $invalidKey = in_array($upstreamStatus, [401, 403], true)
            || stripos($upstreamMsg, 'API key not valid') !== false;
        $message = match (true) {
            $rateLimited => 'Gemini’s transcription limit was reached. Try again later.',
            $invalidKey => 'Gemini API key was rejected or lacks permission. Check Settings or GEMINI_API_KEY.',
            $upstreamStatus === 0 => 'Connection to Google Gemini timed out. Please try again.',
            $upstreamMsg !== '' => $upstreamMsg,
            default => 'Gemini couldn’t process this recording. Try again or type the narrative.',
        };
        http_response_code($rateLimited ? 429 : 422);
        echo json_encode([
            'success' => false,
            'message' => $message,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    http_response_code($result['success'] ? 200 : 422);
    $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded === false) {
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Failed to encode transcription response.']);
        exit;
    }
    echo $encoded;
    exit;
} catch (Throwable $e) {
    error_log('AGAP transcribe-audio exception: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Server error while transcribing audio. Please try again.',
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
