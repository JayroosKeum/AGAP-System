<?php

@ini_set('display_errors', '0');
ob_start();

require_once __DIR__ . '/../../services/SecurityBootstrap.php';
SecurityBootstrap::startSession();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once __DIR__ . '/../../models/CaseStage.php';
require_once __DIR__ . '/../../models/CFA.php';

$sendJson = static function (array $payload, int $statusCode = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($statusCode);
    }
    $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($encoded === false) {
        error_log('stages/details json_encode error: ' . json_last_error_msg());
        if (!headers_sent()) {
            http_response_code(500);
        }
        echo '{"success":false,"message":"Unable to encode hearing session details."}';
        exit;
    }
    echo $encoded;
    exit;
};

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    $sendJson(['success' => false, 'message' => 'Method not allowed.'], 405);
}

if (
    !isset($_SESSION['role_id'])
    || (
        !in_array((int) $_SESSION['role_id'], [1, 2, 3], true)
        && !in_array(trim((string) ($_SESSION['role_name'] ?? '')), ['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member', 'Barangay Secretary', 'Secretary'], true)
    )
) {
    $sendJson(['success' => false, 'message' => 'Unauthorized.'], 403);
}

session_write_close();

$caseId = filter_var($_GET['case_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$complaintId = filter_var($_GET['complaint_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

try {
    $db = (new Database())->connect();
    if (!$caseId && $complaintId) {
        $cStmt = $db->prepare('SELECT case_id FROM cases WHERE complaint_id = ? LIMIT 1');
        $cStmt->execute([$complaintId]);
        $caseId = (int) $cStmt->fetchColumn();
    }

    if (!$caseId) {
        $sendJson(['success' => false, 'message' => 'A valid case_id or complaint_id is required.'], 422);
    }

    $stageModel = new CaseStage($db);
    $overview = $stageModel->getStageOverview($caseId);

    if (!$overview && $complaintId) {
        $cStmt = $db->prepare('SELECT case_id FROM cases WHERE complaint_id = ? ORDER BY case_id DESC LIMIT 1');
        $cStmt->execute([$complaintId]);
        $fallbackCaseId = (int) ($cStmt->fetchColumn() ?: 0);
        if ($fallbackCaseId > 0 && $fallbackCaseId !== $caseId) {
            $caseId = $fallbackCaseId;
            $overview = $stageModel->getStageOverview($caseId);
        }
    }

    if (!$overview) {
        // Return HTTP 200 with success=false so reverse proxies (e.g., Azure Nginx
        // fastcgi_intercept_errors) do not replace the JSON payload with an HTML 404 page.
        $sendJson([
            'success' => false,
            'code' => 'CASE_NOT_FOUND',
            'message' => "Case record not found (case_id={$caseId}, complaint_id=" . ($complaintId ?: 0) . ').'
        ], 200);
    }

    $overview['mediation_sessions'] = $stageModel->getSessions($caseId, 'Mediation');
    $overview['conciliation_sessions'] = $stageModel->getSessions($caseId, 'Conciliation');

    try {
        $overview['arbitration_sessions'] = $stageModel->getSessions($caseId, 'Arbitration');
    } catch (Throwable $arbErr) {
        error_log('stages/details arbitration_sessions warning: ' . $arbErr->getMessage());
        $overview['arbitration_sessions'] = [];
    }

    try {
        $overview['mediation_show_cause_hearings'] = $stageModel->getShowCauseHearings($caseId, 'Mediation');
        $overview['conciliation_show_cause_hearings'] = $stageModel->getShowCauseHearings($caseId, 'Conciliation');
    } catch (Throwable $scErr) {
        error_log('stages/details show_cause_hearings warning: ' . $scErr->getMessage());
        $overview['mediation_show_cause_hearings'] = [];
        $overview['conciliation_show_cause_hearings'] = [];
    }

    try {
        $overview['cfa_records'] = (new CFA($db))->getAllByCase($caseId);
    } catch (Throwable $cfaErr) {
        error_log('stages/details cfa_records warning: ' . $cfaErr->getMessage());
        $overview['cfa_records'] = [];
    }

    $overview['paanyaya_minutes'] = [];
    $linkedComplaintId = (int) ($overview['case']['complaint_id'] ?? 0);
    if ($linkedComplaintId > 0) {
        try {
            $pmStmt = $db->prepare("
                SELECT minutes_id, stage_type, dialogue_date, complainant_attended, respondent_attended,
                       discussion_summary, agreed_terms, session_remarks, outcome, complainant_choice
                FROM paanyaya_minutes
                WHERE complaint_id = ?
                ORDER BY FIELD(stage_type, 'Paanyaya 1', 'Paanyaya 2'), minutes_id ASC
            ");
            $pmStmt->execute([$linkedComplaintId]);
            $overview['paanyaya_minutes'] = $pmStmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $pmErr) {
            error_log('stages/details paanyaya_minutes lookup warning: ' . $pmErr->getMessage());
        }
    }

    $sendJson([
        'success' => true,
        'data' => $overview
    ], 200);
} catch (Throwable $e) {
    error_log('stages/details error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    // Return HTTP 200 with success=false so Azure Nginx error_page 500 (/50x.html -> 404)
    // does not mask the JSON diagnostic payload.
    $sendJson([
        'success' => false,
        'code' => 'STAGE_DETAILS_ERROR',
        'message' => 'Unable to load hearing session details: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
    ], 200);
}
