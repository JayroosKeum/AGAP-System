<?php
/**
 * MODIFIED EXISTING FILE
 * Path: backend/api/hearings/attendance.php
 *
 * Retains attendance and show-cause behavior, enforces confirmed service for
 * Mediation, and records the first actual meeting only after attendance saves.
 */

declare(strict_types=1);

session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../models/HearingAttendance.php';
require_once __DIR__ . '/../../services/SummonServiceGate.php';
require_once __DIR__ . '/../../services/MediationCommencementService.php';

$db = (new Database())->connect();
agapRequireApiRoles(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member'], $db);

$canManage = true;
$hearingAttendance = new HearingAttendance();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $hearingId = filter_input(INPUT_GET, 'hearing_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: (isset($_GET['hearing_id']) ? (int) $_GET['hearing_id'] : null);
    if ($hearingId) {
        agapRequireHearingAccess($db, (int) $hearingId, 'read', true);
        session_write_close();
        $result = $hearingAttendance->getHearingAttendance((int) $hearingId);
        if (!$result['success']) {
            http_response_code(404);
            echo json_encode($result);
            exit;
        }

        $serviceGate = (new SummonServiceGate())->forHearing((int) $hearingId);
        require_once __DIR__ . '/../../controllers/AssignmentController.php';
        $luponMembers = (new AssignmentController())->luponMembers();

        $payload = array_merge($result['hearing'], [
            'summons_count' => $result['summons_count'],
            'parties' => $result['parties'],
            'situation' => $result['situation'],
            'service_gate' => $serviceGate,
            'lupon_members' => is_array($luponMembers) ? $luponMembers : [],
        ]);

        echo json_encode([
            'success' => true,
            'data' => $payload,
            'hearing' => $result['hearing'],
            'summons_count' => $result['summons_count'],
            'parties' => $result['parties'],
            'situation' => $result['situation'],
            'service_gate' => $serviceGate,
            'lupon_members' => is_array($luponMembers) ? $luponMembers : [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $filters = [
        'stage' => trim((string) ($_GET['stage'] ?? '')),
        'situation' => trim((string) ($_GET['situation'] ?? '')),
        'date_from' => trim((string) ($_GET['date_from'] ?? '')),
        'date_to' => trim((string) ($_GET['date_to'] ?? '')),
        'q' => trim((string) ($_GET['q'] ?? '')),
    ];
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(5, min(100, (int) ($_GET['per_page'] ?? 25)));
    $result = $hearingAttendance->getAttendanceMonitoringList($filters, $page, $perPage);

    echo json_encode([
        'success' => true,
        'data' => ['records' => $result['records'], 'kpis' => $result['kpi']],
        'records' => $result['records'],
        'kpi' => $result['kpi'],
        'kpis' => $result['kpi'],
        'pagination' => $result['pagination'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Unauthorized. Only Administrators, Lupon Clerks, and Lupon Members can record attendance.']);
        exit;
    }

    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if (str_contains(strtolower($contentType), 'application/json')) {
        $decoded = json_decode(file_get_contents('php://input'), true);
        if (!is_array($decoded)) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'The request body must contain valid JSON.']);
            exit;
        }
        $inputData = $decoded;
    } else {
        $inputData = $_POST;
    }

    $hearingId = filter_var($inputData['hearing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$hearingId) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'A valid hearing ID is required.']);
        exit;
    }
    agapRequireHearingAccess($db, (int) $hearingId, 'write', true);

    $hDateStmt = $db->prepare("SELECT hearing_date FROM hearings WHERE hearing_id = ? LIMIT 1");
    $hDateStmt->execute([(int) $hearingId]);
    $scheduledDateStr = $hDateStmt->fetchColumn();
    if (is_string($scheduledDateStr) && $scheduledDateStr !== '') {
        $scheduledTs = strtotime($scheduledDateStr);
        if ($scheduledTs !== false && date('Y-m-d', $scheduledTs) > date('Y-m-d')) {
            $allowEarlyAttendance = !empty($inputData['allow_early_attendance'])
                && in_array((int) ($_SESSION['role_id'] ?? 0), [1, 2], true);
            $earlyReason = trim((string) ($inputData['early_attendance_reason'] ?? ''));
            if (!$allowEarlyAttendance) {
                http_response_code(422);
                echo json_encode([
                    'success' => false,
                    'code' => 'FUTURE_HEARING_DATE',
                    'message' => 'Cannot record attendance or complete a hearing scheduled for a future date (' . date('M j, Y', $scheduledTs) . '). Reschedule the hearing or confirm early appearance override.'
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }
            if ($earlyReason === '') {
                $earlyReason = 'Parties appeared ahead of scheduled hearing date';
            }
            try {
                require_once __DIR__ . '/../../services/AuditService.php';
                (new AuditService())->logAction(
                    (int) ($_SESSION['user_id'] ?? 0),
                    'HEARING_EARLY_ATTENDANCE_OVERRIDE',
                    'hearings',
                    (int) $hearingId,
                    null,
                    ['scheduled_date' => date('Y-m-d', $scheduledTs), 'reason' => $earlyReason]
                );
            } catch (Throwable $auditErr) {
                error_log('Hearing early attendance override audit warning: ' . $auditErr->getMessage());
            }
        }
    }

    $serviceGate = (new SummonServiceGate())->forHearing((int) $hearingId);
    $allowGateOverride = !empty($inputData['override_service_gate'])
        && in_array((int) ($_SESSION['role_id'] ?? 0), [1, 2], true);
    if (!$serviceGate['allowed'] && !$allowGateOverride) {
        http_response_code(409);
        echo json_encode([
            'success' => false,
            'message' => $serviceGate['message'],
            'code' => $serviceGate['code'],
            'service_gate' => $serviceGate,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if (!$serviceGate['allowed'] && $allowGateOverride) {
        $overrideReason = trim((string) ($inputData['override_reason'] ?? 'Early attendance/escalation override'));
        try {
            require_once __DIR__ . '/../../services/AuditService.php';
            (new AuditService())->logAction(
                (int) ($_SESSION['user_id'] ?? 0),
                'HEARING_SERVICE_GATE_OVERRIDE',
                'hearings',
                (int) $hearingId,
                null,
                ['reason' => $overrideReason, 'gate_code' => $serviceGate['code'] ?? 'UNKNOWN']
            );
        } catch (Throwable $auditErr) {
            error_log('Hearing service gate override audit warning: ' . $auditErr->getMessage());
        }
    }

    // 1. Enforce Presider Attendance Validation
    if (isset($inputData['presider_attendance'])) {
        $presiderAtt = trim((string) $inputData['presider_attendance']);
        if ($presiderAtt === 'Absent') {
            $substituteId = filter_var($inputData['substitute_presider_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $substituteReason = trim((string) ($inputData['substitute_reason'] ?? ''));
            $consent = !empty($inputData['parties_consent_to_substitute']);

            if (!$substituteId || $substituteReason === '' || !$consent) {
                http_response_code(422);
                echo json_encode([
                    'success' => false,
                    'message' => 'Presider attendance validation failed: When the presider is absent, selecting a designated substitute presider, providing the substitution reason, and confirming mutual party consent are required before the session can proceed.'
                ]);
                exit;
            }

            require_once __DIR__ . '/../../controllers/HearingController.php';
            $subResult = (new HearingController())->assignSubstitute([
                'hearing_id' => $hearingId,
                'substitute_presider_id' => $substituteId,
                'substitute_reason' => $substituteReason,
                'parties_consent_to_substitute' => 1
            ], (int) $_SESSION['user_id']);

            if (empty($subResult['success'])) {
                http_response_code(422);
                echo json_encode($subResult);
                exit;
            }
        }
    }

    // 2. Normalize party records from input
    $rawParties = $inputData['parties'] ?? $inputData['records'] ?? $inputData['attendance'] ?? [];
    $parties = [];
    if (is_array($rawParties)) {
        if (!isset($rawParties[0])) {
            foreach ($rawParties as $residentId => $partyData) {
                if (!is_array($partyData)) continue;
                if (!isset($partyData['resident_id'])) $partyData['resident_id'] = $residentId;
                $parties[] = $partyData;
            }
        } else {
            $parties = $rawParties;
        }
    }

    // 3. Extract Complainant & Respondent summary attendance while preserving exact per-resident statuses
    if ((!isset($inputData['complainant_attendance']) || !isset($inputData['respondent_attendance'])) && !empty($parties)) {
        $stmtCp = (new Database())->connect()->prepare("
            SELECT cp.resident_id, cp.party_type 
            FROM complaint_parties cp
            INNER JOIN cases c ON c.complaint_id = cp.complaint_id
            INNER JOIN hearings h ON h.case_id = c.case_id
            WHERE h.hearing_id = ?
        ");
        $stmtCp->execute([(int) $hearingId]);
        $typeMap = [];
        while ($row = $stmtCp->fetch(PDO::FETCH_ASSOC)) {
            $typeMap[(int) $row['resident_id']] = $row['party_type'];
        }

        $compStatuses = [];
        $respStatuses = [];
        $compReasons = [];
        $respReasons = [];

        foreach ($parties as &$p) {
            $rId = (int) ($p['resident_id'] ?? 0);
            $pType = $p['party_type'] ?? ($typeMap[$rId] ?? '');
            $p['party_type'] = $pType;
            $status = trim((string) ($p['attendance_status'] ?? 'Pending Verification'));
            $reason = trim((string) ($p['justification_reason'] ?? $p['remarks'] ?? ''));

            if ($pType === 'Complainant') {
                $compStatuses[] = $status;
                if ($reason !== '') $compReasons[] = $reason;
            } elseif ($pType === 'Respondent') {
                $respStatuses[] = $status;
                if ($reason !== '') $respReasons[] = $reason;
            }
        }
        unset($p);

        $summarize = function (array $statuses): string {
            if (in_array('Absent', $statuses, true)) return 'Absent';
            if (in_array('Not Served', $statuses, true) || in_array('Pending Verification', $statuses, true)) {
                if (in_array('Present', $statuses, true) || in_array('Late', $statuses, true)) return 'Present';
                return 'Pending Verification';
            }
            if (in_array('Excused', $statuses, true)) {
                if (in_array('Present', $statuses, true) || in_array('Late', $statuses, true)) return 'Present';
                return 'Excused';
            }
            if (in_array('Late', $statuses, true) && !in_array('Present', $statuses, true)) return 'Late';
            return !empty($statuses) ? 'Present' : 'Pending Verification';
        };

        if (!isset($inputData['complainant_attendance'])) {
            $inputData['complainant_attendance'] = $summarize($compStatuses);
            if (!empty($compReasons)) $inputData['complainant_explanation'] = implode('; ', $compReasons);
        }
        if (!isset($inputData['respondent_attendance'])) {
            $inputData['respondent_attendance'] = $summarize($respStatuses);
            if (!empty($respReasons)) $inputData['respondent_explanation'] = implode('; ', $respReasons);
        }
    }

    // 4. Validate and persist per-resident attendance + ShowCauseService workflow
    require_once __DIR__ . '/../../services/ShowCauseService.php';
    if (!isset($inputData['complainant_attendance']) || !isset($inputData['respondent_attendance'])) {
        $inputData['complainant_attendance'] = $inputData['complainant_attendance'] ?? 'Present';
        $inputData['respondent_attendance'] = $inputData['respondent_attendance'] ?? 'Present';
    }
    if (!empty($parties)) {
        $inputData['parties'] = $parties;
    }

    $result = (new ShowCauseService())->recordAttendance((int) $hearingId, $inputData, (int) $_SESSION['user_id']);

    if (!empty($result['success'])) {
        try {
            $db = (new Database())->connect();
            if (!empty($inputData['actual_start_time'])) {
                $timeVal = trim((string) $inputData['actual_start_time']);
                $dateVal = !empty($inputData['scheduled_datetime']) ? date('Y-m-d', strtotime($inputData['scheduled_datetime'])) : date('Y-m-d');
                if (strlen($timeVal) <= 8 && !str_contains($timeVal, '-')) {
                    $actualDateTime = $dateVal . ' ' . (strlen($timeVal) === 5 ? $timeVal . ':00' : $timeVal);
                } else {
                    $actualDateTime = $timeVal;
                }
                $stmtActual = $db->prepare("UPDATE hearings SET actual_start_time = ? WHERE hearing_id = ?");
                $stmtActual->execute([$actualDateTime, $hearingId]);
            }
            if (!empty($inputData['scheduled_datetime'])) {
                $stmtDate = $db->prepare("UPDATE hearings SET hearing_date = ? WHERE hearing_id = ?");
                $stmtDate->execute([$inputData['scheduled_datetime'], $hearingId]);
            }
        } catch (Throwable $e) {
            error_log('Error saving start time / schedule date: ' . $e->getMessage());
        }

        if (!empty($parties)) {
            try {
                $attRes = $hearingAttendance->recordAttendance((int) $hearingId, $parties, (int) $_SESSION['user_id'], $allowGateOverride);
                if (is_array($attRes) && empty($attRes['success'])) {
                    http_response_code(409);
                    echo json_encode($attRes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    exit;
                }
            } catch (Throwable $e) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            }
        }

        // Mediation Commencement Service
        try {
            $commencementInput = $inputData;
            if (!empty($parties)) {
                $commencementInput['parties'] = $parties;
            }
            $result['mediation_commencement'] = (new MediationCommencementService())->recordFromAttendance(
                (int) $hearingId,
                $commencementInput,
                (int) $_SESSION['user_id']
            );
        } catch (Throwable $e) {
            error_log('MediationCommencementService notice: ' . $e->getMessage());
        }
    }

    http_response_code(!empty($result['success']) ? 200 : 422);
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
