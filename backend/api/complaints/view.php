<?php

session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../controllers/ComplaintController.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$db = (new Database())->connect();
agapRequireApiRoles(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member', 'Summons Server', 'BPSO', 'Barangay Secretary', 'Secretary', 'Resident'], $db);

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$caseIdParam = filter_input(INPUT_GET, 'case_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$wantsStageSessions = !empty($_GET['stage_sessions']);

if ($wantsStageSessions) {
    if (!$id && $caseIdParam) {
        $cLookup = $db->prepare('SELECT complaint_id FROM cases WHERE case_id = ? LIMIT 1');
        $cLookup->execute([(int) $caseIdParam]);
        $id = (int) ($cLookup->fetchColumn() ?: 0) ?: null;
    }
    if (!$id && !$caseIdParam) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'A valid case_id or complaint_id is required.']);
        exit;
    }
    if ($id) {
        agapRequireComplaintAccess($db, (int) $id, 'read', true);
    }
    session_write_close();

    require_once __DIR__ . '/../../models/CaseStage.php';
    $resolvedCaseId = (int) ($caseIdParam ?: 0);
    if ($resolvedCaseId < 1 && $id) {
        $csLookup = $db->prepare('SELECT case_id FROM cases WHERE complaint_id = ? LIMIT 1');
        $csLookup->execute([(int) $id]);
        $resolvedCaseId = (int) ($csLookup->fetchColumn() ?: 0);
    }
    if ($resolvedCaseId < 1) {
        echo json_encode([
            'success' => false,
            'code' => 'CASE_NOT_FOUND',
            'message' => 'Case record not found for complaint #' . ($id ?: 0) . '.'
        ]);
        exit;
    }
    try {
        $stageModel = new CaseStage($db);
        $overview = $stageModel->getStageOverview($resolvedCaseId);
        if (!$overview && $id) {
            $csLookup = $db->prepare('SELECT case_id FROM cases WHERE complaint_id = ? ORDER BY case_id DESC LIMIT 1');
            $csLookup->execute([(int) $id]);
            $fallbackCaseId = (int) ($csLookup->fetchColumn() ?: 0);
            if ($fallbackCaseId > 0 && $fallbackCaseId !== $resolvedCaseId) {
                $resolvedCaseId = $fallbackCaseId;
                $overview = $stageModel->getStageOverview($resolvedCaseId);
            }
        }
        if (!$overview) {
            echo json_encode([
                'success' => false,
                'code' => 'CASE_NOT_FOUND',
                'message' => "Case record not found (case_id={$resolvedCaseId}, complaint_id=" . ($id ?: 0) . ').'
            ]);
            exit;
        }
        $overview['mediation_sessions'] = $stageModel->getSessions($resolvedCaseId, 'Mediation');
        $overview['conciliation_sessions'] = $stageModel->getSessions($resolvedCaseId, 'Conciliation');
        try {
            $overview['arbitration_sessions'] = $stageModel->getSessions($resolvedCaseId, 'Arbitration');
        } catch (Throwable) {
            $overview['arbitration_sessions'] = [];
        }
        echo json_encode(
            ['success' => true, 'data' => $overview],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    } catch (Throwable $e) {
        error_log('complaints/view stage_sessions error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
        echo json_encode([
            'success' => false,
            'code' => 'STAGE_DETAILS_ERROR',
            'message' => 'Unable to load hearing session details: ' . $e->getMessage()
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

if (!$id) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'A valid complaint ID is required.']);
    exit;
}

agapRequireComplaintAccess($db, (int) $id, 'read', true);
session_write_close();

$complaint = (new ComplaintController())->show((int) $id);
if ($complaint === false) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Complaint not found.']);
    exit;
}

echo json_encode($complaint);
