<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../controllers/ReportController.php';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') { http_response_code(405); exit('Method not allowed.'); }
if (!agapHasRole(['Super Administrator', 'Administrator', 'Lupon Clerk', 'Barangay Secretary', 'Secretary'])) { http_response_code(403); exit('Unauthorized.'); }
$reportId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$record = $reportId ? (new ReportController())->getDownload((int) $reportId) : null;
$storage = realpath(dirname(__DIR__, 3) . '/storage/generated-reports');
$file = $record ? realpath(dirname(__DIR__, 3) . '/' . $record['file_path']) : false;
if ($storage === false || $file === false || !str_starts_with($file, $storage . DIRECTORY_SEPARATOR) || !is_file($file)) { http_response_code(404); exit('Generated report not found.'); }

$isXlsx = str_ends_with(strtolower($file), '.xlsx');
$mime = $isXlsx ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'text/csv; charset=utf-8';

if (ob_get_length()) {
    ob_end_clean();
}

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($file));
header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode(basename($file)));
readfile($file);
exit;
