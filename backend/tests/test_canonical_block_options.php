<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/BlockOptions.php';
require_once __DIR__ . '/../services/ValidationService.php';
require_once __DIR__ . '/../services/AnonymousConcernService.php';
require_once __DIR__ . '/../models/Complaint.php';
require_once __DIR__ . '/../models/Paanyaya.php';

$expected = [
    'BLK 1', 'BLK 2', 'BLK 3', 'BLK 4', 'BLK 5', 'BLK 6', 'BLK 7', 'BLK 8', 'BLK 9', 'BLK 10',
    'BLK 11', 'BLK 12', 'BLK 13-19', 'BLK 14', 'BLK 15', 'BLK 16-69', 'BLK 17', 'BLK 18-21', 'BLK 20', 'BLK 22',
    'BLK 23', 'BLK 24', 'BLK 25', 'BLK 26', 'BLK 27', 'BLK 28', 'BLK 29', 'BLK 30', 'BLK 31-32', 'BLK 33-36',
    'BLK 34-35', 'BLK 35', 'BLK 37', 'BLK 38', 'BLK 39-67', 'BLK 40', 'BLK 41', 'BLK 42-44', 'BLK 43', 'BLK 45',
    'BLK 46', 'BLK 47', 'BLK 48', 'BLK 50/51/56', 'BLK 52', 'BLK 53-54', 'BLK 55', 'BLK 58', 'BLK 66', 'BLK 68',
    'BLK 70-71', 'BLK 72-73', 'BLK 74-75', 'BLK 76/78', 'TUASON VILLE 1', 'GACMAI, ROAD 3', 'RIVENAI, ROAD 3',
    'SAMAKA JDR', 'GREENFIELD', 'ROAD 1-2', 'IWAHIG', 'LIWANAG', 'DPNAI', 'TWINVILLE', 'DAISY ST.',
];

$actual = BlockOptions::all();
if ($actual !== $expected) {
    fwrite(STDERR, "Canonical block list mismatch.\n");
    exit(1);
}
if (count(array_unique($actual)) !== 65 || in_array('', $actual, true)) {
    fwrite(STDERR, "Duplicate or blank option found in BlockOptions::CANONICAL.\n");
    exit(1);
}
$blk30Count = count(array_keys($actual, 'BLK 30', true));
if ($blk30Count !== 1) {
    fwrite(STDERR, "BLK 30 must appear exactly once, got {$blk30Count}.\n");
    exit(1);
}

// Render HTML check
$html = BlockOptions::renderSelectOptions('Purok 2', ['includeNonResident' => true, 'allowLegacy' => true]);
if (!str_contains($html, '<option value="" disabled>')
    || !str_contains($html, '<option value="BLK 13-19">BLK 13-19</option>')
    || !str_contains($html, '<option value="Purok 2" data-legacy-option="1" selected>Purok 2 (Legacy value)</option>')) {
    fwrite(STDERR, "Rendered select options missing disabled placeholder, combined canonical value, or legacy option.\n");
    exit(1);
}

// Every canonical option accepted by ValidationService::residentData
foreach ($expected as $block) {
    $res = ValidationService::residentData([
        'first_name' => 'Juan',
        'last_name' => 'Dela Cruz',
        'contact_no' => '09171234567',
        'address' => '123 Sample St., Tumana',
        'purok' => $block,
        'is_tenant' => '0',
    ]);
    if (empty($res['success'])) {
        fwrite(STDERR, "ValidationService rejected canonical block '{$block}': " . ($res['message'] ?? '') . "\n");
        exit(1);
    }
}

// Arbitrary / tampered block rejected on create
$badCreate = ValidationService::residentData([
    'first_name' => 'Juan',
    'last_name' => 'Dela Cruz',
    'contact_no' => '09171234567',
    'address' => '123 Sample St., Tumana',
    'purok' => 'Purok 2 Tampered',
    'is_tenant' => '0',
]);
if (!empty($badCreate['success'])) {
    fwrite(STDERR, "ValidationService failed to reject arbitrary block value.\n");
    exit(1);
}

// Legacy value preserved ONLY when matching existing stored record value
$legacyUpdateOk = ValidationService::residentData([
    'first_name' => 'Juan',
    'last_name' => 'Dela Cruz',
    'contact_no' => '09171234567',
    'address' => '123 Sample St., Tumana',
    'purok' => 'Purok 2',
    'is_tenant' => '0',
], ['Purok 2']);
if (empty($legacyUpdateOk['success'])) {
    fwrite(STDERR, "ValidationService did not preserve existing legacy block value on update.\n");
    exit(1);
}

$legacyUpdateTampered = ValidationService::residentData([
    'first_name' => 'Juan',
    'last_name' => 'Dela Cruz',
    'contact_no' => '09171234567',
    'address' => '123 Sample St., Tumana',
    'purok' => 'Hacker Block',
    'is_tenant' => '0',
], ['Purok 2']);
if (!empty($legacyUpdateTampered['success'])) {
    fwrite(STDERR, "ValidationService failed to reject arbitrary value during legacy edit.\n");
    exit(1);
}

// AnonymousConcernService validation (runs its own transaction, clean up after test)
$db = (new Database())->connect();
$anon = new AnonymousConcernService($db);
$badAnon = $anon->submit([
    'concern_title' => 'Streetlight issue',
    'narrative' => 'Broken streetlight near the corner for three days already.',
    'barangay_area' => 'Fake Area 99',
]);
if (!empty($badAnon['success'])) {
    fwrite(STDERR, "AnonymousConcernService failed to reject non-canonical barangay_area.\n");
    exit(1);
}
$okAnon = $anon->submit([
    'concern_title' => 'Streetlight issue test',
    'narrative' => 'Broken streetlight near the corner for three days already.',
    'barangay_area' => 'TUASON VILLE 1',
]);
if (empty($okAnon['success'])) {
    fwrite(STDERR, "AnonymousConcernService rejected canonical TUASON VILLE 1: " . ($okAnon['message'] ?? '') . "\n");
    exit(1);
}
if (!empty($okAnon['concern_id'])) {
    $db->prepare('DELETE FROM anonymous_concerns WHERE concern_id = ?')->execute([(int) $okAnon['concern_id']]);
}

$db->beginTransaction();
try {
    // Paanyaya block validation check
    $paanyaya = new Paanyaya();
    $pRef = new ReflectionMethod($paanyaya, 'isAllowedPaanyayaBlock');
    if (!$pRef->invoke($paanyaya, 'BLK 50/51/56', null) || !$pRef->invoke($paanyaya, 'Non-Resident', null)) {
        fwrite(STDERR, "Paanyaya::isAllowedPaanyayaBlock rejected canonical/non-resident option.\n");
        exit(1);
    }
    if ($pRef->invoke($paanyaya, 'Fake Block XYZ', null)) {
        fwrite(STDERR, "Paanyaya::isAllowedPaanyayaBlock failed to reject arbitrary block.\n");
        exit(1);
    }

    // Complaint model validation (reflection on validateIncidentInput / validatePartiesInput)
    $complaint = new Complaint($db);
    $incRef = new ReflectionMethod($complaint, 'validateIncidentInput');
    $partyRef = new ReflectionMethod($complaint, 'validatePartiesInput');

    $catId = (int) $db->query('SELECT category_id FROM complaint_categories LIMIT 1')->fetchColumn();
    $baseIncident = [
        'case_type' => 'Civil',
        'category_id' => $catId,
        'complaint_title' => 'Canonical Block Verification',
        'incident_date' => date('Y-m-d'),
        'incident_city' => 'Marikina City',
        'incident_barangay' => 'Tumana',
        'incident_street' => '12 Sample St., Tumana',
        'incident_purok' => 'BLK 50/51/56',
        'narrative' => 'This is a verification narrative with sufficient length.',
    ];
    $okInc = $incRef->invokeArgs($complaint, [&$baseIncident, []]);
    if (empty($okInc['success'])) {
        fwrite(STDERR, "Complaint::validateIncidentInput rejected BLK 50/51/56: " . ($okInc['message'] ?? '') . "\n");
        exit(1);
    }

    $badIncident = $baseIncident;
    $badIncident['incident_purok'] = 'Arbitrary Block 123';
    $badIncRes = $incRef->invokeArgs($complaint, [&$badIncident, []]);
    if (!empty($badIncRes['success'])) {
        fwrite(STDERR, "Complaint::validateIncidentInput failed to reject arbitrary incident_purok.\n");
        exit(1);
    }

    $legacyIncident = $baseIncident;
    $legacyIncident['incident_purok'] = 'Purok 2';
    $legIncRes = $incRef->invokeArgs($complaint, [&$legacyIncident, ['Purok 2']]);
    if (empty($legIncRes['success'])) {
        fwrite(STDERR, "Complaint::validateIncidentInput erased/blocked existing legacy incident_purok on edit.\n");
        exit(1);
    }

    $badParties = $partyRef->invoke($complaint, [
        'complainant_first_name' => 'Maria',
        'complainant_last_name' => 'Santos',
        'complainant_purok' => 'Fake Purok',
        'respondent_first_name' => 'Pedro',
        'respondent_last_name' => 'Reyes',
        'respondent_purok' => 'BLK 1',
    ], []);
    if (!empty($badParties['success'])) {
        fwrite(STDERR, "Complaint::validatePartiesInput failed to reject tampered complainant_purok.\n");
        exit(1);
    }

    $badExtraParty = $partyRef->invoke($complaint, [
        'complainant_first_name' => 'Maria',
        'complainant_last_name' => 'Santos',
        'complainant_purok' => 'BLK 1',
        'respondent_first_name' => 'Pedro',
        'respondent_last_name' => 'Reyes',
        'respondent_purok' => 'GACMAI, ROAD 3',
        'party_puroks' => ['Tampered Extra'],
    ], []);
    if (!empty($badExtraParty['success'])) {
        fwrite(STDERR, "Complaint::validatePartiesInput failed to reject tampered party_puroks[].\n");
        exit(1);
    }

    $okParties = $partyRef->invoke($complaint, [
        'complainant_first_name' => 'Maria',
        'complainant_last_name' => 'Santos',
        'complainant_purok' => 'BLK 13-19',
        'respondent_first_name' => 'Pedro',
        'respondent_last_name' => 'Reyes',
        'respondent_purok' => 'Non-Resident',
        'party_puroks' => ['DAISY ST.'],
    ], []);
    if (empty($okParties['success'])) {
        fwrite(STDERR, "Complaint::validatePartiesInput rejected valid canonical parties: " . ($okParties['message'] ?? '') . "\n");
        exit(1);
    }
} finally {
    $db->rollBack();
}

echo "PASS test_canonical_block_options (65 canonical options + validation + legacy preservation)\n";
