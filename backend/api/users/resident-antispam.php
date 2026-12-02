<?php

declare(strict_types=1);

session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../services/CsrfService.php';
require_once __DIR__ . '/../../services/ResidentAntiSpamService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$db = (new Database())->connect();
agapRequireApiRoles(['Administrator', 'Super Administrator', 'Barangay Secretary', 'Secretary'], $db);
$actorUserId = agapSessionUserId();
$service = new ResidentAntiSpamService($db);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $data = $service->listResidentControls();
        echo json_encode(array_merge(['success' => true], $data), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    } catch (Throwable $e) {
        error_log('resident-antispam GET error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to load Resident Anti-Spam records right now.']);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CsrfService::validateRequest()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Invalid or expired CSRF token. Refresh the page and try again.']);
        exit;
    }

    $raw = file_get_contents('php://input');
    $payload = (is_string($raw) && trim($raw) !== '' && str_starts_with(trim($raw), '{'))
        ? json_decode($raw, true)
        : $_POST;
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $action = trim((string) ($payload['action'] ?? ''));

    try {
        switch ($action) {
            case 'add_strike': {
                $residentId = filter_var($payload['resident_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$residentId) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => 'Select a valid resident first.']);
                    exit;
                }
                $reason = trim((string) ($payload['reason'] ?? ''));
                $isTest = !empty($payload['is_test']);
                $result = $service->addStrike((int) $residentId, $actorUserId, $reason, $isTest);
                break;
            }

            case 'apply_restriction': {
                $residentId = filter_var($payload['resident_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$residentId) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => 'Select a valid resident first.']);
                    exit;
                }
                $duration = trim((string) ($payload['duration'] ?? ''));
                $reason = trim((string) ($payload['reason'] ?? ''));
                $result = $service->applyRestriction((int) $residentId, $duration, $actorUserId, $reason);
                break;
            }

            case 'reset_resident': {
                $residentId = filter_var($payload['resident_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (!$residentId) {
                    http_response_code(422);
                    echo json_encode(['success' => false, 'message' => 'Select a valid resident first.']);
                    exit;
                }
                $result = $service->resetAndUnlock((int) $residentId, $actorUserId);
                break;
            }

            case 'reset_all': {
                $result = $service->resetAllResidents($actorUserId);
                break;
            }

            case 'update_policy': {
                $cooldownSeconds = isset($payload['cooldown_seconds']) ? (int) $payload['cooldown_seconds'] : 30;
                $maxStrikes = isset($payload['max_strikes']) ? (int) $payload['max_strikes'] : 3;
                $result = $service->updatePolicy($cooldownSeconds, $maxStrikes, $actorUserId);
                break;
            }

            default:
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Unsupported anti-spam action.']);
                exit;
        }

        $snapshot = $service->listResidentControls();
        http_response_code(!empty($result['success']) ? 200 : 422);
        echo json_encode(array_merge($result, $snapshot), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    } catch (Throwable $e) {
        error_log('resident-antispam POST error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Server error while updating resident anti-spam control.']);
        exit;
    }
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
