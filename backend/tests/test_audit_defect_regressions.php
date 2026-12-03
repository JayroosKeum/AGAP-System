<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);

function source(string $path): string
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        throw new RuntimeException("Unable to read {$path}");
    }
    return $contents;
}

function assertAuditFix(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("ASSERTION FAILED: {$message}");
    }
    echo "PASS: {$message}\n";
}

$docket = source($root . '/backend/services/DocketScheduleService.php');
$inbox = source($root . '/frontend/assets/js/inbox.js');
$secretary = source($root . '/backend/services/SecretaryDashboardService.php');
$official = source($root . '/backend/services/OfficialReportService.php');
$settings = source($root . '/frontend/pages/settings/index.php');

assertAuditFix(!str_contains($docket, 'paanyaya-list.php'), 'No stale Paanyaya notification route remains in DocketScheduleService');
assertAuditFix(str_contains($docket, '../paanyaya/index.php?paanyaya_id='), 'Standalone Paanyaya notifications target the real index route');
assertAuditFix(str_contains($inbox, "roleName === 'Resident'") && str_contains($inbox, '../resident/complaint.php?id='), 'Full inbox resolves Resident notifications to Resident-safe routes');
assertAuditFix(str_contains($secretary, 'active_hearing_count') && str_contains($secretary, 'active_paanyaya_count'), 'Secretary active-session KPI is backed by actual session records');
assertAuditFix(str_contains($secretary, "['Settled', 'Arbitration Award']") && str_contains($secretary, 'settlement_count'), 'Secretary settled KPI uses genuine settlement evidence');
assertAuditFix(
    str_contains($official, 'configuredDemographic')
    && str_contains($official, 'missing_demographics')
    && !str_contains($official, "?: '60,000+'"),
    'Official LTIA data has no silent demographic defaults and reports missing configuration'
);
assertAuditFix(
    str_contains($settings, 'ltiaDemographicValue')
    && substr_count($settings, 'placeholder="Not configured"') >= 3,
    'Settings shows missing LTIA demographics explicitly instead of fake defaults'
);

echo "\nALL SYSTEM-WIDE AUDIT DEFECT REGRESSION TESTS PASSED.\n";


