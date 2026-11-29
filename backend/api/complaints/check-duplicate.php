<?php

session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../services/ResidentNameLookup.php';

header('Content-Type: application/json; charset=utf-8');

$db = (new Database())->connect();
$isResidentPortal = agapGetRoleName($db) === 'Resident';
$isStaffDuplicateAllowed = agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'BPSO'], $db);
if (!isset($_SESSION['user_id'], $_SESSION['role_id']) || (!$isStaffDuplicateAllowed && !$isResidentPortal)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Authentication required.']);
    exit;
}

// A portal user must not be shown another resident's complaint details. The
// server-side intake handler still performs the duplicate check and routes it
// to a Lupon Member for an authorized screening decision.
if ($isResidentPortal) {
    echo json_encode(['has_duplicate' => false, 'duplicates' => []]);
    exit;
}

$referenceQuery = trim((string) ($_GET['reference_id'] ?? $_POST['reference_id'] ?? ''));
if ($referenceQuery !== '') {
    require_once __DIR__ . '/../../services/PiiCryptoService.php';
    $refNameIds = ResidentNameLookup::matchingIds($db, $referenceQuery);
    $refNameMatch = $refNameIds === [] ? '0 = 1' : 'cp_m.resident_id IN (' . implode(',', $refNameIds) . ')';
    $refDigits = ctype_digit($referenceQuery) ? (int) $referenceQuery : 0;
    if (!$refDigits && preg_match('/(?:^INT-\d{4}-|^CMP-#?)(\d+)$/i', $referenceQuery, $m)) {
        $refDigits = (int) $m[1];
    }
    $refIdClause = $refDigits > 0 ? ' OR c.complaint_id = ?' : '';
    $refSql = "
        SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title, c.intake_source,
               c.incident_date, c.status, c.bpso_status, c.bpso_blotter_no, c.created_at,
               cs.case_number, cs.case_status,
               GROUP_CONCAT(DISTINCT CASE WHEN cp.party_type = 'Complainant' THEN TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) END SEPARATOR ', ') AS complainant_names,
               GROUP_CONCAT(DISTINCT CASE WHEN cp.party_type = 'Respondent' THEN TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) END SEPARATOR ', ') AS respondent_names
        FROM complaints c
        LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
        LEFT JOIN complaint_parties cp ON cp.complaint_id = c.complaint_id
        LEFT JOIN residents r ON r.resident_id = cp.resident_id
        WHERE c.deleted_at IS NULL
          AND c.status NOT IN ('Archived', 'Dismissed', 'Rejected')
          AND COALESCE(c.bpso_status, 'Endorsed to LISO') != 'Rejected'
          AND (
              c.intake_reference LIKE ?
              OR c.complaint_number LIKE ?
              OR c.bpso_blotter_no LIKE ?
              OR cs.case_number LIKE ?
              OR c.complaint_title LIKE ?
              OR CONCAT('INT-', YEAR(c.created_at), '-', LPAD(c.complaint_id, 6, '0')) LIKE ?
              {$refIdClause}
              OR EXISTS (SELECT 1 FROM complaint_parties cp_m WHERE cp_m.complaint_id = c.complaint_id AND {$refNameMatch})
          )
        GROUP BY c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title, c.intake_source,
                 c.incident_date, c.status, c.bpso_status, c.bpso_blotter_no, c.created_at, cs.case_number, cs.case_status
        ORDER BY c.created_at DESC
        LIMIT 8
    ";
    $likeRef = '%' . $referenceQuery . '%';
    $refParams = [$likeRef, $likeRef, $likeRef, $likeRef, $likeRef, $likeRef];
    if ($refDigits > 0) {
        $refParams[] = $refDigits;
    }
    $refStmt = $db->prepare($refSql);
    $refStmt->execute($refParams);
    $refRows = PiiCryptoService::decryptPayload($refStmt->fetchAll(PDO::FETCH_ASSOC));
    $matches = [];
    foreach ($refRows as $r) {
        $matches[] = [
            'complaint_id' => (int) $r['complaint_id'],
            'intake_reference' => $r['intake_reference'],
            'complaint_number' => $r['complaint_number'],
            'case_number' => $r['case_number'],
            'bpso_blotter_no' => $r['bpso_blotter_no'],
            'complaint_source' => $r['intake_source'] ?: 'Walk-in',
            'complaint_title' => $r['complaint_title'],
            'status' => $r['case_status'] ?: ($r['bpso_status'] && $r['bpso_status'] !== 'Endorsed to LISO' ? $r['bpso_status'] : $r['status']),
            'complainant_names' => $r['complainant_names'] ?: 'Complainant',
            'respondent_names' => $r['respondent_names'] ?: 'Respondent',
            'incident_date' => $r['incident_date'],
            'created_at' => $r['created_at'],
        ];
    }
    echo json_encode([
        'has_duplicate' => count($matches) > 0,
        'duplicates' => $matches,
    ]);
    exit;
}

$compId = filter_var($_GET['complainant_resident_id'] ?? $_POST['complainant_resident_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$respId = filter_var($_GET['respondent_resident_id'] ?? $_POST['respondent_resident_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$title = trim((string) ($_GET['complaint_title'] ?? $_POST['complaint_title'] ?? ''));
$incidentDate = trim((string) ($_GET['incident_date'] ?? $_POST['incident_date'] ?? ''));
$excludeId = filter_var($_GET['exclude_complaint_id'] ?? $_POST['exclude_complaint_id'] ?? null, FILTER_VALIDATE_INT) ?: null;

$db = (new Database())->connect();

if (!$compId && !empty($_GET['complainant_first_name']) && !empty($_GET['complainant_last_name'])) {
    $compId = ResidentNameLookup::find($db, trim((string) $_GET['complainant_first_name']), trim((string) $_GET['complainant_last_name']));
}
if (!$respId && !empty($_GET['respondent_first_name']) && !empty($_GET['respondent_last_name'])) {
    $respId = ResidentNameLookup::find($db, trim((string) $_GET['respondent_first_name']), trim((string) $_GET['respondent_last_name']));
}

if (!$compId || !$respId) {
    echo json_encode(['has_duplicate' => false, 'duplicates' => []]);
    exit;
}

// Find complaints where both complainant and respondent match
$sql = "
    SELECT c.complaint_id, c.complaint_number, c.complaint_title, c.incident_date, c.status, c.created_at,
           cs.case_number, cs.case_status
    FROM complaints c
    INNER JOIN complaint_parties cp1 ON cp1.complaint_id = c.complaint_id AND cp1.resident_id = ? AND cp1.party_type = 'Complainant'
    INNER JOIN complaint_parties cp2 ON cp2.complaint_id = c.complaint_id AND cp2.resident_id = ? AND cp2.party_type = 'Respondent'
    LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
    WHERE c.status NOT IN ('Archived', 'Dismissed')
";

$params = [$compId, $respId];
if ($excludeId) {
    $sql .= " AND c.complaint_id != ?";
    $params[] = $excludeId;
}
$sql .= " ORDER BY c.created_at DESC LIMIT 5";

$stmt = $db->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$duplicates = [];
foreach ($rows as $r) {
    $reason = 'Existing active record involving the same complainant and respondent';
    if (!empty($incidentDate) && $r['incident_date'] === $incidentDate) {
        $reason .= ' on the same incident date (' . $incidentDate . ')';
    }
    $duplicates[] = [
        'complaint_id' => (int) $r['complaint_id'],
        'complaint_number' => $r['complaint_number'],
        'case_number' => $r['case_number'],
        'complaint_title' => $r['complaint_title'],
        'status' => $r['case_status'] ?: $r['status'],
        'incident_date' => $r['incident_date'],
        'created_at' => $r['created_at'],
        'match_reason' => $reason
    ];
}

echo json_encode([
    'has_duplicate' => count($duplicates) > 0,
    'duplicates' => $duplicates
]);
exit;
