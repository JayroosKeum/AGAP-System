<?php

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../services/SecurityBootstrap.php';
require_once __DIR__ . '/../../services/CsrfService.php';
require_once __DIR__ . '/../../services/OfflineSyncService.php';
require_once __DIR__ . '/../../services/SettingsAccessPolicy.php';
require_once __DIR__ . '/../../services/PiiCryptoService.php';

SecurityBootstrap::startSession();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'code' => 'AUTH_REQUIRED', 'message' => 'Authentication required.']);
    exit;
}

$userId = (int) $_SESSION['user_id'];
$roleId = (int) ($_SESSION['role_id'] ?? 0);
$roleName = trim((string) ($_SESSION['role_name'] ?? 'Staff'));
$db = (new Database())->connect();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    $action = trim((string) ($_GET['action'] ?? 'status'));
    $policy = OfflineSyncService::getPolicy($db);

    if ($action === 'preload') {
        if (!$policy['offline_sync_enabled']) {
            echo json_encode([
                'success' => false,
                'message' => 'Offline caching is currently disabled by the Administrator.',
                'policy' => $policy,
            ]);
            exit;
        }
        $snapshot = OfflineSyncService::buildPreloadSnapshot($db, $userId, $roleId, $roleName);
        echo json_encode([
            'success' => true,
            'policy' => $policy,
            'csrf_token' => CsrfService::token(),
            'preload' => $snapshot,
        ]);
        exit;
    }

    $response = [
        'success' => true,
        'policy' => $policy,
        'csrf_token' => CsrfService::token(),
        'user' => [
            'user_id' => $userId,
            'username' => (string) ($_SESSION['username'] ?? ''),
            'role_id' => $roleId,
            'role_name' => $roleName,
        ],
    ];

    if (SettingsAccessPolicy::canManageSensitive($roleId, $roleName)) {
        $filter = trim((string) ($_GET['filter'] ?? 'all'));
        $limit = (int) ($_GET['limit'] ?? 50);
        $auditData = OfflineSyncService::getRecentEvents($db, $limit, $filter);
        $response['events'] = $auditData['events'];
        $response['summary'] = $auditData['summary'];
    }

    echo json_encode($response);
    exit;
}

if ($method === 'POST') {
    $raw = file_get_contents('php://input');
    $input = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $action = trim((string) ($input['action'] ?? ($_GET['action'] ?? 'log_replay')));
    if ($action !== 'log_replay') {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unsupported sync action.']);
        exit;
    }

    $actorName = trim((string) ($_SESSION['full_name'] ?? ''));
    if ($actorName === '') {
        try {
            $uStmt = $db->prepare('SELECT first_name, last_name, username FROM users WHERE user_id = ? LIMIT 1');
            $uStmt->execute([$userId]);
            $uRow = $uStmt->fetch(PDO::FETCH_ASSOC);
            if ($uRow) {
                $uRow = PiiCryptoService::decryptPayload($uRow);
                $actorName = trim(implode(' ', array_filter([$uRow['first_name'] ?? '', $uRow['last_name'] ?? '']))) ?: (string) ($uRow['username'] ?? '');
            }
        } catch (Throwable) {
            $actorName = (string) ($_SESSION['username'] ?? ('User #' . $userId));
        }
    }

    $res = OfflineSyncService::recordEvent($db, $userId, $actorName, $roleName, $input);
    echo json_encode($res);
    exit;
}

http_response_code(405);
header('Allow: GET, POST');
echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
