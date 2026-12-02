<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../controllers/DocumentController.php';
require_once __DIR__ . '/../../services/ComplaintLifecycleService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit('Method not allowed.');
}
$db = (new Database())->connect();
if (!isset($_SESSION['user_id'], $_SESSION['role_id']) || !agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Lupon Member', 'Summons Server', 'Barangay Secretary', 'Secretary', 'Resident'], $db)) {
    http_response_code(403);
    exit('Unauthorized.');
}
$documentId = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if (!$documentId || !agapCanAccessDocument($db, (int) $documentId, agapSessionUserId(), agapGetRoleName($db))) {
    http_response_code(403);
    exit('Unauthorized.');
}
$record = (new DocumentController())->getDownload((int) $documentId);
if (!$record) {
    http_response_code(404);
    exit('Generated document not found.');
}
if (ComplaintLifecycleService::isKpForm7($record['template_name']) && !ComplaintLifecycleService::canAccessKpForm7($record)) {
    http_response_code(403);
    exit('KP Form 7 is on hold until formal docketing.');
}
$root = realpath(dirname(__DIR__, 3));
$storage = realpath(dirname(__DIR__, 3) . '/storage');
$filePath = !empty($record['file_path']) ? ltrim($record['file_path'], '/\\') : '';
$file = ($root && $filePath && is_file($root . DIRECTORY_SEPARATOR . $filePath)) ? realpath($root . DIRECTORY_SEPARATOR . $filePath) : false;
if ($root === false || $storage === false || $file === false || !str_starts_with($file, $storage . DIRECTORY_SEPARATOR) || !is_file($file)) {
    if (($_GET['stored'] ?? '') === '1') {
        http_response_code(404);
        exit('The saved document file is unavailable.');
    }
    // If physical PDF file is missing or in custom path, redirect cleanly to kp-form.php generator
    header('Location: kp-form.php?document_id=' . urlencode((string)$documentId) . '&pdf=1');
    exit;
}

$isAttachment = !empty($_GET['download']) || !empty($_GET['attachment']);
$disposition = $isAttachment ? 'attachment' : 'inline';

// Construct clean AGAP-compliant download filename
$caseNum = !empty($record['case_number']) ? preg_replace('/[^A-Za-z0-9_-]/', '-', $record['case_number']) : 'Case';
$tplName = $record['template_name'] ?? '';
if (str_contains($tplName, 'KP Form 9') || str_contains($tplName, 'Summon')) {
    $fileName = sprintf('AGAP_%s_KP-Form-9_Summons.pdf', $caseNum);
} elseif (str_contains($tplName, 'KP Form 8')) {
    $fileName = sprintf('AGAP_%s_KP-Form-8_Notice.pdf', $caseNum);
} else {
    $cleanTpl = preg_replace('/[^A-Za-z0-9_-]/', '-', $tplName) ?: 'Document';
    $fileName = sprintf('AGAP_%s_%s.pdf', $caseNum, $cleanTpl);
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($file));
header("Content-Disposition: {$disposition}; filename*=UTF-8''" . rawurlencode($fileName));
readfile($file);
