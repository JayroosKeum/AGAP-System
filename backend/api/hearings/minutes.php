<?php
session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../models/HearingMinutes.php';
require_once __DIR__ . '/../../services/AuditService.php';

$db = (new Database())->connect();
agapRequireApiRoles(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member'], $db);
$userId = agapSessionUserId();
session_write_close();
$model = new HearingMinutes();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $hearingId = filter_var($_GET['hearing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $caseId = filter_var($_GET['case_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

    if ($hearingId) {
        agapRequireHearingAccess($db, (int) $hearingId, 'read', true);
        $data = $model->getByHearing($hearingId);
        echo json_encode(['success' => true, 'data' => $data]);
        exit;
    }

    if ($caseId) {
        agapRequireCaseAccess($db, (int) $caseId, 'read', true);
        $data = $model->getByCase($caseId);
        echo json_encode(['success' => true, 'data' => $data]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'hearing_id or case_id is required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input) || empty($input)) {
        $input = $_POST;
    }

    $targetHearingId = filter_var($input['hearing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($targetHearingId) {
        agapRequireHearingAccess($db, (int) $targetHearingId, 'write', true);
    }

    $actionType = (string) ($input['action'] ?? '');
    $requestedStatus = trim((string) ($input['status'] ?? ''));
    if ($targetHearingId && ($actionType === 'update_outcome' || ($actionType !== 'book_next_hearing' && $requestedStatus === 'Finalized'))) {
        $hDateStmt = $db->prepare('SELECT hearing_date, attendance_recorded_at FROM hearings WHERE hearing_id = ? LIMIT 1');
        $hDateStmt->execute([(int) $targetHearingId]);
        $hDateRow = $hDateStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $scheduledDateStr = (string) ($hDateRow['hearing_date'] ?? '');
        if ($scheduledDateStr !== '') {
            $scheduledTs = strtotime($scheduledDateStr);
            if ($scheduledTs !== false && date('Y-m-d', $scheduledTs) > date('Y-m-d')) {
                $roleId = (int) ($_SESSION['role_id'] ?? 0);
                $hasEarlyAuth = in_array($roleId, [1, 2], true)
                    && (!empty($hDateRow['attendance_recorded_at']) || !empty($input['allow_early_attendance']));
                if (!$hasEarlyAuth) {
                    http_response_code(422);
                    echo json_encode([
                        'success' => false,
                        'message' => 'Cannot finalize minutes or record a completed outcome for a future-dated hearing (' . date('M j, Y', $scheduledTs) . ').'
                    ]);
                    exit;
                }
                if (empty($hDateRow['attendance_recorded_at'])) {
                    try {
                        (new AuditService())->logAction(
                            $userId,
                            'HEARING_EARLY_MINUTES_OVERRIDE',
                            'hearings',
                            (int) $targetHearingId,
                            null,
                            ['scheduled_date' => date('Y-m-d', $scheduledTs)]
                        );
                    } catch (Throwable $auditErr) {
                        error_log('Hearing early minutes override audit warning: ' . $auditErr->getMessage());
                    }
                }
            }
        }
    }

    if ($actionType === 'book_next_hearing') {
        $result = $model->bookNextHearing($input, $userId);
        $auditAction = 'Booked next hearing from concluded session';
    } elseif ($actionType === 'update_outcome') {
        $result = $model->updateOutcome($input, $userId);
        $auditAction = 'Updated session outcome after finalizing minutes';
    } else {
        $result = $model->save($input, $userId);
        $auditAction = 'Recorded hearing session minutes';
    }
    if ($result['success']) {
        (new AuditService())->log($userId, $auditAction, 'Hearings', (int) ($input['hearing_id'] ?? 0));
    }

    http_response_code($result['success'] ? 200 : 422);
    echo json_encode($result);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
