<?php

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

session_start();

$roleId = (int) ($_SESSION['role_id'] ?? 0);
$roleName = (string) ($_SESSION['role_name'] ?? '');
$isResidentPortal = $roleName === 'Resident';
$isBpsoPortal = $roleName === 'BPSO';
$isStaffIntake = in_array($roleId, [1, 2], true) || in_array($roleName, ['Administrator', 'Lupon Clerk', 'BPSO', 'Super Administrator'], true);
if (!$isStaffIntake && !$isResidentPortal) {
    $isFromResidentPortal = (($_GET['portal'] ?? '') === 'resident')
        || str_contains((string) ($_SERVER['HTTP_REFERER'] ?? ''), '/resident/')
        || (($_COOKIE['agap_portal'] ?? '') === 'resident');
    $redirect = match ($roleId) {
        3 => '../dashboard/lupon-dashboard.php',
        4 => '../dashboard/server-dashboard.php',
        default => ($isFromResidentPortal ? '../resident/login.php?error=login_required' : '../auth/login.php?error=login_required'),
    };
    header('Location: ' . $redirect, true, 303);
    exit;
}
setcookie('agap_portal', $isResidentPortal ? 'resident' : 'staff', ['expires' => time() + 86400, 'path' => '/', 'samesite' => 'Lax']);

require_once __DIR__ . '/../../../backend/config/database.php';

$db = (new Database())->connect();
$activeLisos = [];
if (!$isResidentPortal) {
    require_once __DIR__ . '/../../../backend/services/LisoDutyService.php';
    try {
        $activeLisos = (new LisoDutyService())->activeMembers();
    } catch (Throwable $exception) {
        // The form remains protected by the server-side assignment validation.
        // This can occur before the LISO duty migration is applied.
        error_log('Unable to load active LISOs for walk-in intake: ' . $exception->getMessage());
    }
}
require_once __DIR__ . '/../../../backend/services/ComplaintClassificationService.php';
require_once __DIR__ . '/../../../backend/services/PiiCryptoService.php';
require_once __DIR__ . '/../../../backend/services/FilingFeeService.php';
$categories = ComplaintClassificationService::getCategories($db);
$filingFeeService = new FilingFeeService($db);
$strictFilingFee = $filingFeeService->isStrictApiEnforcementEnabled();
$defaultFilingFeeAmount = number_format($filingFeeService->getDefaultFeeAmount(), 2, '.', '');
require_once __DIR__ . '/../../../backend/models/Setting.php';
require_once __DIR__ . '/../../../backend/services/ResidentAntiSpamService.php';
$intakeSysSettings = Setting::all($db);
$residentFilingEligibility = ['allowed' => true, 'code' => 'OK', 'reason' => '', 'cooldown_remaining_sec' => 0, 'restriction_remaining_sec' => 0, 'strikes' => 0, 'max_strikes' => 3];
if ($isResidentPortal && !empty($_SESSION['user_id'])) {
    try {
        $residentFilingEligibility = (new ResidentAntiSpamService($db))->checkUserFilingEligibility((int) $_SESSION['user_id']);
    } catch (Throwable $antispamEx) {
        error_log('Resident anti-spam eligibility check warning: ' . $antispamEx->getMessage());
    }
}
$aiNarrativeEnabled = ((string) ($intakeSysSettings['ai_narrative_refinement_enabled'] ?? '1')) === '1';
$aiOcrEnabled = ((string) ($intakeSysSettings['ai_ocr_processing_enabled'] ?? '1')) === '1';
$defaultMapLat = (float) ($intakeSysSettings['default_map_latitude'] ?? 14.6644);
$defaultMapLng = (float) ($intakeSysSettings['default_map_longitude'] ?? 121.0967);
$defaultMapZoom = max(10, min(19, (int) ($intakeSysSettings['default_map_zoom'] ?? 15)));
if ($defaultMapLat < 14.0 || $defaultMapLat > 15.5) $defaultMapLat = 14.6644;
if ($defaultMapLng < 120.5 || $defaultMapLng > 122.0) $defaultMapLng = 121.0967;
$defaultMapCoordsDisplay = number_format($defaultMapLat, 4, '.', '') . '° N, ' . number_format($defaultMapLng, 4, '.', '') . '° E';

$residentSelect = "SELECT resident_id, first_name, middle_name, last_name, suffix, birth_date, gender, civil_status, occupation, contact_no, email, preferred_contact, purok, address, home_latitude, home_longitude, is_tenant, residency_verified FROM residents";
if ($isResidentPortal) {
    // A portal resident may see only their linked directory profile. Respondent
    // details are entered directly; the full barangay directory remains staff-only.
    $residentsStmt = $db->prepare($residentSelect . ' WHERE resident_id = (SELECT resident_id FROM resident_user_profiles WHERE user_id = ?)');
    $residentsStmt->execute([(int) $_SESSION['user_id']]);
} else {
    $residentsStmt = $db->query($residentSelect . ' ORDER BY last_name ASC, first_name ASC');
}
$residents = PiiCryptoService::decryptPayload(
    $residentsStmt ? $residentsStmt->fetchAll(PDO::FETCH_ASSOC) : []
);

$marikinaPath = __DIR__ . '/../../assets/images/marikina_logo.jpg';
$tumanaPath = __DIR__ . '/../../assets/images/tumana_logo.jpg';
$marikinaLogoB64 = file_exists($marikinaPath) ? 'data:image/jpeg;base64,' . base64_encode(file_get_contents($marikinaPath)) : '';
$tumanaLogoB64 = file_exists($tumanaPath) ? 'data:image/jpeg;base64,' . base64_encode(file_get_contents($tumanaPath)) : '';

$renderResidentOptions = function(?int $selectedId = null) use ($residents, $isResidentPortal): string {
    $html = '<option value=""' . ($isResidentPortal ? ' data-en="Select Profile..."' : '') . '>' . ($isResidentPortal ? 'Pumili ng Profile...' : 'Select Profile...') . '</option>';
    foreach ($residents as $res) {
        $lastClean = ($res['last_name'] ?? '') !== '-' ? ($res['last_name'] ?? '') : '';
        $fullName = trim(implode(' ', array_filter([$res['first_name'], $res['middle_name'] ?? '', $lastClean])));
        $displayName = ($lastClean !== '')
            ? ($lastClean . ', ' . $res['first_name'] . (!empty($res['middle_name']) ? ' ' . $res['middle_name'] : ''))
            : $fullName;
        $addrParts = [];
        if (!empty($res['address'])) {
            $addrParts[] = trim($res['address']);
        }
        if (!empty($res['purok']) && (empty($res['address']) || stripos($res['address'], $res['purok']) === false)) {
            $addrParts[] = trim($res['purok']);
        }
        $addressText = !empty($addrParts) ? implode(', ', $addrParts) : ($isResidentPortal ? 'Walang nakatalang address' : 'No address on file');
        $isTenantInt = (int)($res['is_tenant'] ?? 0);
        $purokVal = trim((string)($res['purok'] ?? ''));
        if ($isTenantInt === 2 || strcasecmp($purokVal, 'Non-Resident') === 0) {
            $residencyTag = $isResidentPortal ? 'Hindi Residente' : 'Non-Resident';
        } elseif ($isTenantInt === 1) {
            $residencyTag = $isResidentPortal ? 'Nangungupahan - Tumana' : 'Tenant - Tumana';
        } else {
            $residencyTag = $isResidentPortal ? 'Residente' : 'Resident';
        }
        $optionLabel = $displayName . ' [' . $residencyTag . '] — ' . $addressText;
        $isSelected = ($selectedId !== null && (int)$selectedId === (int)$res['resident_id']) ? ' selected' : '';

        $html .= '<option value="' . (int)$res['resident_id'] . '"'
            . ' data-name="' . htmlspecialchars($fullName, ENT_QUOTES) . '"'
            . ' data-purok="' . htmlspecialchars($res['purok'] ?? '', ENT_QUOTES) . '"'
            . ' data-address="' . htmlspecialchars($res['address'] ?? '', ENT_QUOTES) . '"'
            . ' data-contact="' . htmlspecialchars($res['contact_no'] ?? '', ENT_QUOTES) . '"'
            . ' data-is-tenant="' . (int)($res['is_tenant'] ?? 0) . '"'
            . $isSelected . '>'
            . htmlspecialchars($optionLabel, ENT_QUOTES)
            . '</option>';
    }
    return $html;
};

$residentsJsonData = [];
foreach ($residents as $res) {
    $lastClean = ($res['last_name'] ?? '') !== '-' ? ($res['last_name'] ?? '') : '';
    $fullName = trim(implode(' ', array_filter([$res['first_name'], $res['middle_name'] ?? '', $lastClean])));
    $displayName = ($lastClean !== '')
        ? ($lastClean . ', ' . $res['first_name'] . (!empty($res['middle_name']) ? ' ' . $res['middle_name'] : ''))
        : $fullName;
    $addrParts = [];
    if (!empty($res['address'])) {
        $addrParts[] = trim($res['address']);
    }
    if (!empty($res['purok']) && (empty($res['address']) || stripos($res['address'], $res['purok']) === false)) {
        $addrParts[] = trim($res['purok']);
    }
    $addressText = !empty($addrParts) ? implode(', ', $addrParts) : 'No address on file';
    $searchText = strtolower($fullName . ' ' . $displayName . ' ' . ($res['purok'] ?? '') . ' ' . ($res['address'] ?? '') . ' ' . ($res['contact_no'] ?? ''));

    $isTenantInt = (int)($res['is_tenant'] ?? 0);
    $purokVal = trim((string)($res['purok'] ?? ''));
    if ($isResidentPortal) {
        $resLabel = ($isTenantInt === 2 || strcasecmp($purokVal, 'Non-Resident') === 0) ? 'Hindi Residente' : ($isTenantInt === 1 ? 'Nangungupahan - Tumana' : 'Residente');
    } else {
        $resLabel = ($isTenantInt === 2 || strcasecmp($purokVal, 'Non-Resident') === 0) ? 'Non-Resident' : ($isTenantInt === 1 ? 'Tenant - Tumana' : 'Resident');
    }

    $residentsJsonData[] = [
        'resident_id' => (int) $res['resident_id'],
        'name' => $fullName,
        'display_name' => $displayName,
        'first_name' => $res['first_name'] ?? '',
        'middle_name' => $res['middle_name'] ?? '',
        'last_name' => $res['last_name'] ?? '',
        'suffix' => $res['suffix'] ?? '',
        'birth_date' => $res['birth_date'] ?? '',
        'gender' => $res['gender'] ?? '',
        'civil_status' => $res['civil_status'] ?? '',
        'occupation' => $res['occupation'] ?? '',
        'preferred_contact' => $res['preferred_contact'] ?? 'SMS',
        'purok' => $res['purok'] ?? '',
        'address' => $res['address'] ?? '',
        'address_text' => $addressText,
        'contact_no' => $res['contact_no'] ?? '',
        'email' => $res['email'] ?? '',
        'home_latitude' => isset($res['home_latitude']) && $res['home_latitude'] !== '' && $res['home_latitude'] !== null ? (float)$res['home_latitude'] : null,
        'home_longitude' => isset($res['home_longitude']) && $res['home_longitude'] !== '' && $res['home_longitude'] !== null ? (float)$res['home_longitude'] : null,
        'is_tenant' => $isTenantInt,
        'residency_label' => $resLabel,
        'residency_verified' => (int)($res['residency_verified'] ?? 1),
        'search_text' => $searchText,
    ];
}

$complaintFlash = $_SESSION['complaint_flash'] ?? null;
$old = $complaintFlash['old'] ?? [];
// A resident's linked profile is the initial complainant, including on a fresh intake.
if ($isResidentPortal && !empty($residents[0]) && empty($old['complainant_resident_id']) && empty($old['complainant_first_name'])) {
    $profile = $residents[0];
    $old['complainant_resident_id'] = $profile['resident_id'];
    foreach (['first_name', 'middle_name', 'last_name', 'suffix', 'gender', 'civil_status', 'occupation', 'contact_no', 'email', 'preferred_contact', 'purok', 'address', 'is_tenant'] as $field) {
        $old['complainant_' . $field] = $profile[$field] ?? '';
    }
    $old['complainant_birthdate'] = $profile['birth_date'] ?? '';
    if (!empty($profile['birth_date']) && strtotime((string) $profile['birth_date']) !== false) {
        $old['complainant_age'] = (string) date_diff(new DateTime($profile['birth_date']), new DateTime('today'))->y;
    }
    $old['complainant_latitude'] = $profile['home_latitude'] ?? '';
    $old['complainant_longitude'] = $profile['home_longitude'] ?? '';
    $old['complainant_name'] = trim(implode(' ', array_filter([$profile['first_name'], $profile['middle_name'], $profile['last_name']])));
}
unset($_SESSION['complaint_flash']);

$escalatePaanyayaId = $isResidentPortal ? 0 : (int) ($_GET['escalate_paanyaya_id'] ?? $_GET['paanyaya_id'] ?? 0);
$escalatePaanyaya = null;
if ($escalatePaanyayaId > 0) {
    $epStmt = $db->prepare('SELECT * FROM paanyayas WHERE paanyaya_id = ? LIMIT 1');
    $epStmt->execute([$escalatePaanyayaId]);
    $escalatePaanyaya = $epStmt->fetch(PDO::FETCH_ASSOC);
    if (is_array($escalatePaanyaya)) {
        $escalatePaanyaya = PiiCryptoService::decryptPayload($escalatePaanyaya);
    }
    $existingFormalComplaintId = $escalatePaanyaya
        ? (int)(($escalatePaanyaya['complaint_id'] ?? 0) ?: ($escalatePaanyaya['escalated_to_complaint_id'] ?? 0))
        : 0;
    if ($existingFormalComplaintId > 0) {
        // Do not allow a refreshed or bookmarked transition link to create a
        // second formal complaint from a Paanyaya that is already linked.
        header('Location: complaint-details.php?id=' . $existingFormalComplaintId . '&tab=mediation');
        exit;
    }
    if ($escalatePaanyaya && empty($old)) {
        $old['narrative'] = $escalatePaanyaya['salaysay'] ?? '';
        $old['escalated_from_paanyaya_id'] = $escalatePaanyaya['paanyaya_id'];
        if (!empty($escalatePaanyaya['preliminary_category_id'])) {
            $old['category_id'] = (int) $escalatePaanyaya['preliminary_category_id'];
        }
        if (!empty($escalatePaanyaya['preliminary_other_category_specification'])) {
            $old['other_category_specification'] = (string) $escalatePaanyaya['preliminary_other_category_specification'];
        }
        if (!empty($escalatePaanyaya['preliminary_case_type'])) {
            $old['case_type'] = (string) $escalatePaanyaya['preliminary_case_type'];
        } elseif (!empty($old['category_id'])) {
            $old['case_type'] = ComplaintClassificationService::resolveEffectiveCaseType($db, (int) $old['category_id'], null, null);
        }
        $old['tracking_reference'] = !empty($escalatePaanyaya['tracking_reference'])
            ? (string) $escalatePaanyaya['tracking_reference']
            : sprintf('PA-%s-%04d', date('Y'), (int) $escalatePaanyaya['paanyaya_id']);
        $old['mediation_date'] = isset($_GET['mediation_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['mediation_date'])
            ? (string) $_GET['mediation_date']
            : date('Y-m-d', strtotime('next tuesday'));
        $old['mediation_time'] = isset($_GET['mediation_time']) && preg_match('/^\d{2}:\d{2}/', (string) $_GET['mediation_time'])
            ? substr((string) $_GET['mediation_time'], 0, 5)
            : '13:00';

        // Preserve the party profiles already captured at Stage 0. The clerk
        // only needs to complete the formal complaint details on this page.
        $old['complainant_resident_id'] = $escalatePaanyaya['complainant_resident_id'] ?? '';
        $old['complainant_address'] = $escalatePaanyaya['complainant_address'] ?? '';
        $old['complainant_contact_no'] = $escalatePaanyaya['complainant_contact_no'] ?? '';
        $old['complainant_purok'] = $escalatePaanyaya['complainant_purok'] ?? '';
        $old['complainant_is_tenant'] = strcasecmp(trim((string)$old['complainant_purok']), 'Non-Resident') === 0 ? '2' : '0';
        $old['respondent_resident_id'] = $escalatePaanyaya['invitee_resident_id'] ?? '';
        $old['respondent_address'] = $escalatePaanyaya['invitee_address'] ?? '';
        $old['respondent_contact_no'] = $escalatePaanyaya['invitee_contact_no'] ?? '';
        $old['respondent_purok'] = $escalatePaanyaya['invitee_purok'] ?? '';
        $old['respondent_is_tenant'] = strcasecmp(trim((string)$old['respondent_purok']), 'Non-Resident') === 0 ? '2' : '0';

        $cName = trim((string)($escalatePaanyaya['complainant_name'] ?? ''));
        if ($cName !== '') {
            $parts = explode(' ', $cName);
            $old['complainant_first_name'] = $parts[0] ?? '';
            $old['complainant_last_name'] = count($parts) > 1 ? end($parts) : '';
            $old['complainant_middle_name'] = count($parts) > 2 ? implode(' ', array_slice($parts, 1, -1)) : '';
            $old['complainant_name'] = $cName;
        }

        $rName = trim((string)($escalatePaanyaya['invitee_name'] ?? ''));
        if ($rName !== '') {
            $parts = explode(' ', $rName);
            $old['respondent_first_name'] = $parts[0] ?? '';
            $old['respondent_last_name'] = count($parts) > 1 ? end($parts) : '';
            $old['respondent_middle_name'] = count($parts) > 2 ? implode(' ', array_slice($parts, 1, -1)) : '';
            $old['respondent_name'] = $rName;
        }

        $matchResidentForOld = static function(string $prefix) use (&$old, $residents): void {
            $targetId = (int)($old[$prefix . '_resident_id'] ?? 0);
            $firstName = trim((string)($old[$prefix . '_first_name'] ?? ''));
            $lastName = trim((string)($old[$prefix . '_last_name'] ?? ''));
            foreach ($residents as $r) {
                $idMatch = $targetId > 0 && (int)$r['resident_id'] === $targetId;
                $nameMatch = $firstName !== '' && $lastName !== ''
                    && strcasecmp((string)$r['first_name'], $firstName) === 0
                    && strcasecmp((string)$r['last_name'], $lastName) === 0;
                if ($idMatch || $nameMatch) {
                    $old[$prefix . '_resident_id'] = $r['resident_id'];
                    if (trim((string)($old[$prefix . '_address'] ?? '')) === '') $old[$prefix . '_address'] = $r['address'] ?? '';
                    if (trim((string)($old[$prefix . '_contact_no'] ?? '')) === '') $old[$prefix . '_contact_no'] = $r['contact_no'] ?? '';
                    if (trim((string)($old[$prefix . '_purok'] ?? '')) === '') $old[$prefix . '_purok'] = $r['purok'] ?? '';
                    $isTen = (string)($r['is_tenant'] ?? '0');
                    if (strcasecmp(trim((string)($old[$prefix . '_purok'] ?? '')), 'Non-Resident') === 0) {
                        $isTen = '2';
                    }
                    $old[$prefix . '_is_tenant'] = $isTen;
                    break;
                }
            }
        };
        $matchResidentForOld('complainant');
        $matchResidentForOld('respondent');
    }
}

$isFromPaanyaya = !empty($escalatePaanyaya);

$rText = static function (string $tl, string $en) use ($isResidentPortal): string {
    if (!$isResidentPortal) {
        return htmlspecialchars($en, ENT_QUOTES, 'UTF-8');
    }
    return '<span data-en="' . htmlspecialchars($en, ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars($tl, ENT_QUOTES, 'UTF-8')
        . '</span>';
};
$rOut = static fn (string $tl, string $en): string => $isResidentPortal ? $tl : $en;
$rEnAttr = static fn (string $en, string $attr = 'data-en'): string => $isResidentPortal
    ? ' ' . $attr . '="' . htmlspecialchars($en, ENT_QUOTES, 'UTF-8') . '"'
    : '';

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/complaints.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/complaints.css'); ?>">
<link rel="stylesheet" href="../../assets/css/residents.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/residents.css'); ?>">
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">

<!-- MODERN STEPPER WIZARD REDESIGN: Zanzibar SaaS Reference Style -->
<style id="wizardRedesignStyles">
/* Page Canvas & Wrapper */
.intake-main-wrapper {
    max-width: 1380px !important;
    margin: 0 auto !important;
    padding: 24px 28px 48px !important;
}

/* Modern Header Bar */
.wizard-header-bar {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    margin-bottom: 24px;
    flex-wrap: wrap;
}
.wizard-header-left {
    display: flex;
    align-items: center;
    gap: 16px;
}
.wizard-back-btn {
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: #ffffff;
    border: 1.5px solid #e2e8f0;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.04);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    color: #1e293b;
    text-decoration: none;
    transition: all 0.2s ease;
    flex-shrink: 0;
}
.wizard-back-btn:hover {
    background: #f8fafc;
    border-color: #cbd5e1;
    color: #0f172a;
    transform: translateX(-2px);
    box-shadow: 0 4px 10px rgba(0, 0, 0, 0.06);
}
.wizard-title {
    font-size: 1.55rem !important;
    font-weight: 700 !important;
    color: #0f172a !important;
    margin: 0 !important;
    line-height: 1.25 !important;
    letter-spacing: -0.02em !important;
}
.wizard-subtitle {
    font-size: 0.88rem !important;
    color: #64748b !important;
    margin: 4px 0 0 0 !important;
}
.wizard-header-alt-btn {
    text-decoration: none;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 10px 16px;
    border-radius: 10px;
    background: #f0fdf4;
    border: 1.5px solid #86efac;
    color: #166534;
    font-size: 0.84rem;
    font-weight: 700;
    transition: all 0.2s ease;
}
.wizard-header-alt-btn:hover {
    background: #dcfce7;
    border-color: #4ade80;
}

/* 2-Column Wizard Layout */
.wizard-layout-container {
    display: grid;
    grid-template-columns: 290px minmax(0, 1fr);
    gap: 28px;
    align-items: start;
}
@media (max-width: 1024px) {
    .wizard-layout-container {
        grid-template-columns: 1fr;
        gap: 20px;
    }
}

/* Left Sidebar Stepper */
.wizard-sidebar-col {
    position: static;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.wizard-stepper-card {
    background: transparent;
    padding: 0;
}
.wizard-stepper-header {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    margin-bottom: 8px;
}
.wizard-stepper-title {
    font-size: 0.95rem;
    font-weight: 700;
    color: #0f172a;
    letter-spacing: -0.01em;
}
.wizard-stepper-counter {
    font-size: 0.82rem;
    color: #64748b;
    font-weight: 500;
}
.wizard-progress-track {
    width: 100%;
    height: 4px;
    background: #e2e8f0;
    border-radius: 999px;
    overflow: hidden;
    margin-bottom: 16px;
}
.wizard-progress-bar {
    height: 100%;
    background: #2563eb;
    border-radius: 999px;
    transition: width 0.35s cubic-bezier(0.4, 0, 0.2, 1);
}

/* Steps List */
.wizard-steps-list {
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.wizard-step-item {
    display: flex;
    align-items: center;
    gap: 14px;
    padding: 12px 14px;
    border-radius: 12px;
    border: 1.5px solid transparent;
    background: transparent;
    text-align: left;
    width: 100%;
    cursor: pointer;
    transition: all 0.2s ease;
    outline: none;
    font-family: inherit;
}
.wizard-step-item:hover {
    background: #ffffff;
    border-color: #e2e8f0;
    box-shadow: 0 2px 6px rgba(0, 0, 0, 0.02);
}
.wizard-step-badge {
    width: 32px;
    height: 32px;
    border-radius: 8px;
    background: #ffffff;
    border: 1.5px solid #cbd5e1;
    color: #64748b;
    font-size: 0.84rem;
    font-weight: 700;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    transition: all 0.2s ease;
}
.wizard-step-meta {
    display: flex;
    flex-direction: column;
    min-width: 0;
}
.wizard-step-name {
    font-size: 0.88rem;
    font-weight: 600;
    color: #334155;
    line-height: 1.3;
}
.wizard-step-desc {
    font-size: 0.74rem;
    color: #94a3b8;
    line-height: 1.3;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* Active Step */
.wizard-step-item.is-active {
    background: #eff6ff;
    border-color: #bfdbfe;
    box-shadow: 0 2px 8px rgba(37, 99, 235, 0.08);
}
.wizard-step-item.is-active .wizard-step-badge {
    background: #2563eb;
    border-color: #2563eb;
    color: #ffffff;
    box-shadow: 0 2px 6px rgba(37, 99, 235, 0.3);
}
.wizard-step-item.is-active .wizard-step-name {
    color: #1e40af;
    font-weight: 700;
}
.wizard-step-item.is-active .wizard-step-desc {
    color: #3b82f6;
}

/* Completed Step */
.wizard-step-item.is-completed .wizard-step-badge {
    background: #dcfce7;
    border-color: #86efac;
    color: #166534;
}

/* Need Assistance Card */
.wizard-assist-card {
    background: #f0f7ff;
    border: 1px solid #dbeafe;
    border-radius: 14px;
    padding: 16px;
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-top: 10px;
}
.wizard-assist-icon {
    flex-shrink: 0;
    margin-top: 1px;
}
.wizard-assist-title {
    display: block;
    font-size: 0.88rem;
    font-weight: 700;
    color: #1e40af;
    margin-bottom: 3px;
}
.wizard-assist-desc {
    font-size: 0.76rem;
    color: #2563eb;
    line-height: 1.45;
    margin: 0;
}

/* Right Column: Main Wizard Card */
.wizard-card-container {
    background: #ffffff;
    border-radius: 20px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 4px 25px -4px rgba(0, 0, 0, 0.05);
    padding: 34px 38px;
    min-height: 620px;
    display: flex;
    flex-direction: column;
    justify-content: space-between;
}
@media (max-width: 768px) {
    .wizard-card-container {
        padding: 24px 20px;
        border-radius: 16px;
    }
}
.wizard-card-header {
    margin-bottom: 24px;
    padding-bottom: 16px;
    border-bottom: 1px solid #f1f5f9;
}
.wizard-card-title {
    font-size: 1.35rem !important;
    font-weight: 700 !important;
    color: #0f172a !important;
    margin: 0 0 6px 0 !important;
    letter-spacing: -0.01em !important;
}
.wizard-card-desc {
    font-size: 0.88rem !important;
    color: #64748b !important;
    margin: 0 !important;
    line-height: 1.45 !important;
}

/* Step Panels */
.wizard-step-panel {
    display: none;
}
.wizard-step-panel.is-active {
    display: block;
    animation: fadeInStep 0.22s ease-out;
}
@keyframes fadeInStep {
    from { opacity: 0; transform: translateY(4px); }
    to { opacity: 1; transform: translateY(0); }
}

/* Flatten nested section card visuals inside panels */
.wizard-step-panel .intake-section-card {
    border: none !important;
    box-shadow: none !important;
    padding: 0 !important;
    background: transparent !important;
    margin-bottom: 0 !important;
    border-radius: 0 !important;
}
.wizard-step-panel .intake-section-header {
    display: none !important;
}

/* Wizard Footer */
.wizard-card-footer {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-top: 36px;
    padding-top: 24px;
    border-top: 1px solid #f1f5f9;
    flex-wrap: wrap;
    gap: 12px;
}
.btn-wizard-draft {
    background: #ffffff;
    border: 1.5px solid #cbd5e1;
    color: #334155;
    font-size: 0.88rem;
    font-weight: 600;
    padding: 11px 22px;
    border-radius: 10px;
    cursor: pointer;
    transition: all 0.15s ease;
}
.btn-wizard-draft:hover {
    background: #f8fafc;
    border-color: #94a3b8;
    color: #0f172a;
}
.wizard-footer-right {
    display: flex;
    align-items: center;
    gap: 10px;
}
.btn-wizard-prev {
    background: #ffffff;
    border: 1.5px solid #e2e8f0;
    color: #475569;
    font-size: 0.88rem;
    font-weight: 600;
    padding: 11px 20px;
    border-radius: 10px;
    cursor: pointer;
    transition: all 0.15s ease;
}
.btn-wizard-prev:hover {
    background: #f8fafc;
    border-color: #cbd5e1;
    color: #0f172a;
}
.btn-wizard-next {
    background: #0284c7;
    background: linear-gradient(135deg, #0284c7 0%, #0369a1 100%);
    border: none;
    color: #ffffff;
    font-size: 0.9rem;
    font-weight: 700;
    padding: 11px 26px;
    border-radius: 10px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    box-shadow: 0 4px 12px rgba(2, 132, 199, 0.25);
    transition: all 0.15s ease;
}
.btn-wizard-next:hover {
    box-shadow: 0 6px 16px rgba(2, 132, 199, 0.35);
    transform: translateY(-1px);
}
.btn-wizard-submit {
    background: #16a34a;
    background: linear-gradient(135deg, #16a34a 0%, #15803d 100%);
    border: none;
    color: #ffffff;
    font-size: 0.92rem;
    font-weight: 700;
    padding: 11px 28px;
    border-radius: 10px;
    cursor: pointer;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    box-shadow: 0 4px 14px rgba(22, 163, 74, 0.28);
    transition: all 0.15s ease;
}
.btn-wizard-submit:hover {
    box-shadow: 0 6px 18px rgba(22, 163, 74, 0.38);
    transform: translateY(-1px);
}

/* Pre-filing Review Summary Card in Step 5 */
.wizard-review-summary {
    background: #f8fafc;
    border: 1.5px solid #e2e8f0;
    border-radius: 14px;
    padding: 20px 22px;
    margin-bottom: 24px;
}
.review-summary-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 14px;
    padding-bottom: 10px;
    border-bottom: 1px solid #e2e8f0;
}
.review-summary-title-wrap {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 0.95rem;
    color: #0f172a;
}
.review-summary-badge {
    font-size: 0.74rem;
    color: #0284c7;
    font-weight: 700;
    background: #e0f2fe;
    border: 1px solid #bae6fd;
    padding: 2px 8px;
    border-radius: 6px;
}
.review-summary-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 14px;
    font-size: 0.86rem;
}
.review-summary-item {
    display: flex;
    flex-direction: column;
}
.review-label {
    font-size: 0.72rem;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    margin-bottom: 3px;
}
.review-value {
    font-weight: 600;
    color: #0f172a;
}
.review-value.is-comp { color: #0284c7; }
.review-value.is-resp { color: #be123c; }

/* Step 1 Subject ("WHAT") + AI Auto-Labeling Controls */
.subject-what-group {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px dashed #e2e8f0;
}
.subject-label-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 8px;
}
.subject-label-row label {
    margin-bottom: 0 !important;
    display: inline-flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.blotter-what-pill {
    display: inline-flex;
    align-items: center;
    padding: 2px 8px;
    border-radius: 999px;
    font-size: 0.7rem;
    font-weight: 800;
    letter-spacing: 0.04em;
    text-transform: uppercase;
    background: #dbeafe;
    color: #1e40af;
    border: 1px solid #bfdbfe;
}
.ai-title-status {
    font-size: 0.74rem;
    font-weight: 600;
    color: #64748b;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    min-height: 20px;
}
.ai-title-status.is-loading { color: #2563eb; }
.ai-title-status.is-ai { color: #059669; }
.ai-title-status.is-manual { color: #475569; }
.ai-title-status.is-error { color: #b45309; }
.ai-title-input-row {
    display: flex;
    gap: 8px;
    align-items: stretch;
}
.ai-title-input-row input {
    flex: 1 1 auto;
    min-width: 0;
}
.btn-ai-suggest-title {
    flex-shrink: 0;
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 0 14px;
    border-radius: 10px;
    border: 1.5px solid #bfdbfe;
    background: #eff6ff;
    color: #1d4ed8;
    font-size: 0.84rem;
    font-weight: 700;
    cursor: pointer;
    white-space: nowrap;
    transition: background 0.15s ease, border-color 0.15s ease, transform 0.12s ease;
}
.btn-ai-suggest-title:hover:not(:disabled) {
    background: #dbeafe;
    border-color: #93c5fd;
}
.btn-ai-suggest-title:disabled {
    opacity: 0.65;
    cursor: not-allowed;
}

/* Step 5 Barangay Blotter Review Card */
.blotter-summary-card {
    background: #ffffff;
    border: 1.5px solid #cbd5e1;
    border-radius: 14px;
    overflow: hidden;
    margin-bottom: 22px;
    box-shadow: 0 2px 8px rgba(15, 23, 42, 0.04);
}
.blotter-summary-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
    padding: 14px 20px;
    background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
    border-bottom: 1.5px solid #cbd5e1;
}
.blotter-header-title-wrap {
    display: flex;
    align-items: center;
    gap: 10px;
    color: #0f172a;
}
.blotter-header-sub {
    display: block;
    font-size: 0.76rem;
    color: #475569;
    font-weight: 500;
    margin-top: 1px;
}
.blotter-entry-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0;
}
.blotter-cell {
    padding: 14px 18px;
    border-bottom: 1px solid #e2e8f0;
    border-right: 1px solid #e2e8f0;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.blotter-cell:nth-child(even) {
    border-right: none;
}
.blotter-cell.is-full {
    grid-column: 1 / -1;
    border-right: none;
}
.blotter-cell:last-child {
    border-bottom: none;
}
.blotter-cell-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}
.blotter-cell-label-group {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    flex-wrap: wrap;
}
.blotter-tag {
    font-size: 0.68rem;
    font-weight: 800;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    padding: 2px 7px;
    border-radius: 5px;
    background: #f1f5f9;
    color: #334155;
    border: 1px solid #cbd5e1;
}
.blotter-tag.is-what { background: #dbeafe; color: #1e40af; border-color: #bfdbfe; }
.blotter-tag.is-who { background: #fae8ff; color: #86198f; border-color: #f0abfc; }
.blotter-tag.is-whenwhere { background: #fef3c7; color: #92400e; border-color: #fde68a; }
.blotter-field-name {
    font-size: 0.76rem;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: 0.03em;
}
.blotter-step-edit-btn {
    background: transparent;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    padding: 2px 8px;
    font-size: 0.72rem;
    font-weight: 600;
    color: #2563eb;
    cursor: pointer;
    transition: background 0.15s ease, border-color 0.15s ease;
}
.blotter-step-edit-btn:hover {
    background: #eff6ff;
    border-color: #93c5fd;
}
.blotter-value {
    font-size: 0.92rem;
    font-weight: 600;
    color: #0f172a;
    line-height: 1.45;
    word-break: break-word;
}
.blotter-parties-pair {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}
.blotter-party-sublabel {
    display: block;
    font-size: 0.72rem;
    font-weight: 700;
    color: #64748b;
    margin-bottom: 3px;
}
.blotter-narrative-box {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 10px 12px;
    font-size: 0.88rem;
    font-weight: 400;
    color: #1e293b;
    line-height: 1.55;
    white-space: pre-wrap;
    max-height: 165px;
    overflow-y: auto;
}
@media (max-width: 768px) {
    .ai-title-input-row {
        flex-direction: column;
    }
    .btn-ai-suggest-title {
        justify-content: center;
        padding: 10px 14px;
    }
    .blotter-entry-grid,
    .blotter-parties-pair {
        grid-template-columns: 1fr;
    }
    .blotter-cell {
        border-right: none;
        padding: 12px 14px;
    }
    .blotter-cell:not(:last-child) {
        border-bottom: 1px solid #e2e8f0;
    }
    .blotter-summary-header {
        padding: 12px 14px;
    }
    .wizard-card-container {
        padding: 16px !important;
    }
    .wizard-nav-actions {
        flex-wrap: wrap;
        gap: 10px;
    }
}

/* Enhanced Modern Input Styling inside Wizard Card */
.wizard-card-container input[type="text"],
.wizard-card-container input[type="number"],
.wizard-card-container input[type="date"],
.wizard-card-container input[type="datetime-local"],
.wizard-card-container select,
.wizard-card-container textarea {
    border-radius: 10px !important;
    border: 1.5px solid #cbd5e1 !important;
    padding: 10px 14px !important;
    font-size: 0.92rem !important;
    transition: border-color 0.15s ease, box-shadow 0.15s ease !important;
    background: #ffffff !important;
}
.wizard-card-container input:focus,
.wizard-card-container select:focus,
.wizard-card-container textarea:focus {
    border-color: #2563eb !important;
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12) !important;
    outline: none !important;
}
.wizard-card-container label {
    font-size: 0.86rem !important;
    font-weight: 600 !important;
    color: #334155 !important;
    margin-bottom: 6px !important;
}

/* Five-field intake surface. The full case wizard remains available below for
   supporting evidence, classification, and staff-only verification. */
.five-field-intake {
    background:#fff; border:1px solid #dbe3ee; border-radius:14px; padding:22px;
    margin-bottom:18px; box-shadow:0 8px 24px rgba(15,23,42,.06);
}
.five-field-head { display:flex; justify-content:space-between; gap:16px; align-items:flex-start; border-bottom:1px solid #e2e8f0; padding-bottom:14px; margin-bottom:16px; }
.five-field-head h2 { margin:0; font-size:1.08rem; color:#0f172a; }
.five-field-head p { margin:5px 0 0; font-size:.82rem; color:#64748b; }
.identity-mode-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; margin:10px 0 14px; }
.identity-mode-card { display:flex; gap:9px; align-items:flex-start; border:1px solid #cbd5e1; border-radius:10px; padding:11px; cursor:pointer; background:#f8fafc; }
.identity-mode-card:has(input:checked) { border-color:#2563eb; background:#eff6ff; box-shadow:0 0 0 2px rgba(37,99,235,.1); }
.identity-mode-card strong { display:block; font-size:.83rem; color:#0f172a; }
.identity-mode-card small { display:block; color:#64748b; font-size:.74rem; margin-top:2px; line-height:1.35; }
.resident-summary-banner { padding:11px 13px; border-radius:9px; background:#eff6ff; border:1px solid #bfdbfe; color:#1e3a8a; font-size:.8rem; line-height:1.45; margin-bottom:16px; }
.five-field-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; }
.five-field-item { min-width:0; }
.five-field-item.full { grid-column:1/-1; }
.five-field-item label { display:flex; align-items:center; gap:7px; flex-wrap:wrap; margin-bottom:6px; color:#1e293b; font-weight:700; font-size:.82rem; }
.five-field-item input[type="text"], .five-field-item input[type="datetime-local"], .five-field-item textarea { width:100%; border:1px solid #cbd5e1; border-radius:9px; padding:10px 11px; font:inherit; color:#0f172a; background:#fff; box-sizing:border-box; }
.five-field-item textarea { min-height:118px; resize:vertical; }
.five-field-intake .location-map-pinbox { display:none; }
.five-field-intake .location-map-pinbox.is-open { display:block; }
.five-field-inline { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
.five-field-inline .same-address { margin-left:auto; font-size:.75rem; font-weight:500; color:#475569; }
.five-field-actions { display:flex; justify-content:space-between; gap:10px; align-items:center; border-top:1px solid #e2e8f0; padding-top:14px; margin-top:16px; flex-wrap:wrap; }
.five-helper-btn { border:1px solid #cbd5e1; background:#fff; border-radius:8px; padding:8px 11px; color:#334155; cursor:pointer; font-weight:700; font-size:.78rem; }
.five-primary-btn { border:0; background:#2563eb; color:#fff; border-radius:8px; padding:10px 16px; cursor:pointer; font-weight:800; }
.five-ai-state { color:#2563eb; font-size:.74rem; font-weight:700; }
.intake-advanced-details { border:1px solid #dbe3ee; border-radius:12px; background:#f8fafc; overflow:hidden; }
.intake-advanced-details > summary { cursor:pointer; list-style:none; padding:13px 16px; font-weight:800; color:#334155; }
.intake-advanced-details > summary::after { content:' +'; float:right; color:#2563eb; }
.intake-advanced-details[open] > summary::after { content:' −'; }
.intake-advanced-details .wizard-layout-container { padding:0 12px 12px; }
@media (max-width:760px) { .five-field-grid,.identity-mode-grid { grid-template-columns:1fr; } .five-field-head { display:block; } }
.five-field-item select { width:100%; border:1px solid #cbd5e1; border-radius:9px; padding:10px 11px; font:inherit; color:#0f172a; background:#fff; box-sizing:border-box; }
.five-map-card { margin-top:10px; border:1px solid #cbd5e1; border-radius:10px; overflow:hidden; background:#f8fafc; }
.five-map-topbar { padding:8px 11px; background:#eff6ff; border-bottom:1px solid #bfdbfe; display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; font-size:.76rem; color:#1e3a8a; }
.five-tumana-pill { display:inline-flex; align-items:center; gap:5px; padding:2px 8px; border-radius:999px; background:#dbeafe; color:#1d4ed8; font-weight:700; font-size:.71rem; }
.five-tumana-dot { width:8px; height:8px; border-radius:999px; background:#2563eb; display:inline-block; }
.five-map-actions { display:flex; align-items:center; gap:6px; flex-wrap:wrap; }
.five-map-mini-btn { border:1px solid #93c5fd; background:#ffffff; color:#1e40af; border-radius:6px; padding:3px 8px; font-size:.72rem; font-weight:700; cursor:pointer; }
.five-map-mini-btn:hover { background:#dbeafe; }
.five-map-canvas { height:235px; min-height:235px; width:100%; position:relative; display:block; background:#e2e8f0; z-index:1; }
.five-map-footer { padding:8px 11px; background:#ffffff; border-top:1px solid #e2e8f0; display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; font-size:.74rem; color:#475569; }
.five-map-coords { font-family:ui-monospace,SFMono-Regular,Menlo,monospace; font-size:.71rem; color:#334155; }
.five-narrative-stack { display:flex; flex-direction:column; gap:10px; }
.five-privacy-box { margin-top:14px; padding:12px 14px; border:1px solid #cbd5e1; border-radius:10px; background:#f8fafc; }
.five-privacy-box label { display:flex; align-items:flex-start; gap:9px; margin:0; font-size:.82rem; font-weight:500; color:#1e293b; cursor:pointer; line-height:1.45; }
</style>

<div class="dashboard-layout">
    <?php if (!$isResidentPortal): ?>
        <?php include '../../layouts/sidebar.php'; ?>
    <?php endif; ?>

    <div class="main-content">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="intake-main-wrapper">
            <!-- Header Bar (Matching Modern Reference UI) -->
            <div class="wizard-header-bar">
                <div class="wizard-header-left">
                    <a href="<?= $isResidentPortal ? '../resident/dashboard.php' : ($isBpsoPortal ? 'bpso-validation-queue.php' : 'complaint-list.php') ?>" class="wizard-back-btn" title="<?= $isResidentPortal ? 'Bumalik sa Talaan ng Residente' : ($isBpsoPortal ? 'Back to BPSO Validation Queue' : 'Back to Complaints') ?>"<?= $rEnAttr('Back to Resident Dashboard', 'data-en-title') ?>>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="19" y1="12" x2="5" y2="12"></line><polyline points="12 19 5 12 12 5"></polyline></svg>
                    </a>
                    <div>
                        <h1 class="wizard-title"><?= $isFromPaanyaya ? 'Complete Formal Complaint Details (from Paanyaya)' : $rText('Magsumite ng Sumbong', $isResidentPortal ? 'Submit a Concern' : 'Record a Walk-in Complaint') ?></h1>
                        <p class="wizard-subtitle"<?= $rEnAttr('Katarungang Pambarangay — Preliminary Intake & Screening') ?>><?= $rOut('Katarungang Pambarangay — Paunang Pagsusuri at Pagtatala', 'Katarungang Pambarangay — Preliminary Intake & Screening') ?></p>
                    </div>
                </div>
                <?php if (!$isResidentPortal && !$isBpsoPortal): ?>
                <div class="wizard-header-actions">
                    <a href="../paanyaya/index.php" class="wizard-header-alt-btn">
                        <span>🤝 Prefer an Informal Dialogue first? Go to Paanyaya Module &rarr;</span>
                    </a>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($complaintFlash && !empty($complaintFlash['message'])): ?>
                <script>
                document.addEventListener('DOMContentLoaded', function() {
                    const flashTitle = (typeof window.getAppLanguage === 'function' ? window.getAppLanguage() === 'tl' : <?= $isResidentPortal ? 'true' : 'false' ?>)
                        ? 'Paghahain ng Sumbong'
                        : 'Complaint Intake';
                    window.agapNotify?.(<?php echo json_encode($complaintFlash['message']); ?>, <?php echo json_encode($complaintFlash['type'] ?? 'error'); ?>, flashTitle);
                });
                </script>
            <?php endif; ?>

            <?php if (!empty($escalatePaanyaya)): ?>
                <div class="escalation-banner" style="background: #eff6ff; border: 1.5px solid #93c5fd; border-radius: 10px; padding: 14px 18px; margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; gap: 14px; box-shadow: 0 2px 6px rgba(37,99,235,0.08);">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <span style="font-size: 1.6rem; line-height: 1;">⚖️</span>
                        <div>
                            <div style="font-weight: 800; font-size: 0.96rem; color: #1e40af;">
                                Inilipat mula sa Paanyaya #<?php echo (int)$escalatePaanyaya['paanyaya_id']; ?> (Stage 0 Informal Dialogue)
                            </div>
                            <div style="font-size: 0.82rem; color: #1e3a8a; margin-top: 3px;">
                                Awtomatikong nailipat ang mga panig (<strong><?php echo htmlspecialchars($escalatePaanyaya['complainant_name'] ?? 'Nagpaanyaya'); ?></strong> vs <strong><?php echo htmlspecialchars($escalatePaanyaya['invitee_name'] ?? 'Inanyayahan'); ?></strong>) at ang <strong>Salaysay</strong>. Kumpletuhin ang required na formal details sa ibaba—<strong>complaint category, case type, specific nature, incident date/location</strong>, at iba pang kinakailangan—bago ito ma-docket sa Pormal na Mediation.
                            </div>
                        </div>
                    </div>
                    <span style="font-size: 0.74rem; font-weight: 700; background: #dbeafe; color: #1d4ed8; border: 1px solid #bfdbfe; border-radius: 6px; padding: 4px 10px; white-space: nowrap;">
                        Mediation Escalation
                    </span>
                </div>
            <?php endif; ?>

            <?php if (!$isResidentPortal): ?>
            <section id="walkinLookupCard" style="background:#f8fafc; border:1.5px solid #cbd5e1; border-radius:12px; padding:16px 20px; margin-bottom:18px;">
                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
                    <div>
                        <strong style="font-size:0.95rem; color:#0f172a;">Walk-in Reference Lookup &amp; Duplicate Link</strong>
                        <p style="margin:4px 0 0; font-size:0.82rem; color:#475569;">If the complainant filed online or already has an active complaint, search their Reference ID (e.g. <code>INT-<?php echo date('Y'); ?>-000001</code>), name, or mobile number to link this walk-in visit instead of creating a duplicate.</p>
                    </div>
                </div>
                <div style="display:flex; gap:8px; margin-top:12px; flex-wrap:wrap;">
                    <input type="text" id="walkinLookupQuery" placeholder="Enter Reference ID (INT-...), name, or contact number..." style="flex:1; min-width:240px; padding:8px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.86rem;">
                    <button type="button" id="btnWalkinLookup" class="btn-outline-sm" style="padding:8px 14px; font-weight:700;">Search Existing Filings</button>
                    <button type="button" id="btnClearWalkinLookup" class="btn-secondary btn-sm" style="display:none; padding:8px 12px;">Clear</button>
                </div>
                <div id="walkinLookupResults" style="display:none; margin-top:12px;"></div>
            </section>
            <?php endif; ?>

            <?php if ($isResidentPortal && empty($residentFilingEligibility['allowed'])): ?>
                <?php
                $isCooldownBlock = ($residentFilingEligibility['code'] ?? '') === 'COOLDOWN';
                $blockSecs = (int) ($residentFilingEligibility['cooldown_remaining_sec'] ?? 0);
                ?>
                <div id="residentFilingBlockBanner" data-cooldown-seconds="<?= $blockSecs ?>" style="background: <?= $isCooldownBlock ? '#fffbeb' : '#fef2f2' ?>; border: 1.5px solid <?= $isCooldownBlock ? '#fde68a' : '#fecaca' ?>; color: <?= $isCooldownBlock ? '#92400e' : '#991b1b' ?>; border-radius: 12px; padding: 14px 18px; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
                    <div>
                        <strong style="display:block; font-size:0.95rem; margin-bottom:2px;">
                            <?= $isCooldownBlock ? 'Submission Cooldown Active' : 'Online Complaint Filing Restricted' ?>
                        </strong>
                        <span id="residentFilingBlockText" style="font-size:0.86rem;">
                            <?= htmlspecialchars((string) ($residentFilingEligibility['reason'] ?? 'Online complaint submission is temporarily unavailable.'), ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                    <?php if ($isCooldownBlock && $blockSecs > 0): ?>
                        <span id="residentCooldownBadge" style="font-weight:800; font-size:0.9rem; background:#fef3c7; border:1px solid #f59e0b; color:#92400e; padding:5px 12px; border-radius:999px; white-space:nowrap;">
                            Wait <?= $blockSecs ?>s
                        </span>
                    <?php endif; ?>
                </div>
                <script>
                document.addEventListener('DOMContentLoaded', function() {
                    const banner = document.getElementById('residentFilingBlockBanner');
                    const badge = document.getElementById('residentCooldownBadge');
                    const blockText = document.getElementById('residentFilingBlockText');
                    const formEl = document.getElementById('createComplaintForm');
                    const submitBtns = document.querySelectorAll('#btnSubmitComplaint');
                    let remaining = parseInt(banner?.dataset.cooldownSeconds || '0', 10) || 0;
                    const isHardBlock = <?= $isCooldownBlock ? 'false' : 'true' ?>;

                    const setSubmitLocked = (locked) => {
                        submitBtns.forEach((b) => { b.disabled = locked; });
                    };
                    setSubmitLocked(true);
                    formEl?.addEventListener('submit', function(ev) {
                        if (isHardBlock || remaining > 0) {
                            ev.preventDefault();
                            window.agapNotify?.(blockText?.textContent || 'Online filing is currently restricted.', 'warning', 'Submission Blocked');
                        }
                    });
                    if (!isHardBlock && remaining > 0) {
                        const timer = setInterval(() => {
                            remaining = Math.max(0, remaining - 1);
                            if (badge) badge.textContent = remaining > 0 ? `Wait ${remaining}s` : 'Ready';
                            if (blockText && remaining > 0) {
                                blockText.textContent = `Submission cooldown active. Please wait ${remaining} second(s) before submitting another online complaint.`;
                            }
                            if (remaining <= 0) {
                                clearInterval(timer);
                                setSubmitLocked(false);
                                if (banner) banner.style.display = 'none';
                            }
                        }, 1000);
                    }
                });
                </script>
            <?php endif; ?>

            <form id="createComplaintForm" action="../../../backend/api/complaints/create.php" method="POST" enctype="multipart/form-data" class="complaint-intake-form" novalidate>
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($headerCsrfToken ?? CsrfService::token(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="is_draft" id="complaintIsDraftInput" value="0">
                <input type="hidden" name="bypass_office_hours" value="1">
                <input type="hidden" name="escalated_from_paanyaya_id" value="<?php echo htmlspecialchars((string)($old['escalated_from_paanyaya_id'] ?? ($escalatePaanyaya['paanyaya_id'] ?? ''))); ?>">

                <?php
                $intakeProfile = $residents[0] ?? [];
                $intakeResidentName = trim((string)($old['complainant_name'] ?? implode(' ', array_filter([
                    $old['complainant_first_name'] ?? '', $old['complainant_middle_name'] ?? '', $old['complainant_last_name'] ?? ''
                ]))));
                $intakeResidentId = (int)($old['complainant_resident_id'] ?? ($intakeProfile['resident_id'] ?? 0));
                $sessionHandle = trim((string)($_SESSION['username'] ?? ''));
                $intakeHandle = ($isResidentPortal && $sessionHandle !== '') ? $sessionHandle : ($intakeResidentId > 0 ? sprintf('RES-TMN-%05d', $intakeResidentId) : 'Reference assigned after submission');
                $intakeContact = trim((string)($old['complainant_contact_no'] ?? ($intakeProfile['contact_no'] ?? '')));
                $intakeAddress = trim((string)($old['complainant_address'] ?? ($intakeProfile['address'] ?? '')));
                ?>
                <section class="five-field-intake" aria-labelledby="fiveFieldTitle">
                    <div class="five-field-head">
                        <div>
                            <h2 id="fiveFieldTitle"<?= $rEnAttr($isResidentPortal ? 'Online Grievance / Complaint Submission' : 'Walk-in Grievance / Complaint Intake') ?>><?= $isResidentPortal ? 'Online na Pagsusumite ng Sumbong / Reklamo' : 'Walk-in Grievance / Complaint Intake' ?></h2>
                            <p<?= $rEnAttr('Complete the incident details below. Voice dictation and Barangay Tumana map pinning are available on this form.') ?>><?= $rOut('Kumpletuhin ang mga detalye ng insidente sa ibaba. May diktasyon gamit ang boses at pin sa mapa ng Barangay Tumana sa form na ito.', 'Complete the incident details below. Voice dictation and Barangay Tumana map pinning are available on this form.') ?></p>
                        </div>
                    </div>

                    <div style="font-size:.76rem;color:#475569;"<?= $rEnAttr('Identity Status at Submission') ?>><?= $rOut('Katayuan ng Pagkakakilanlan sa Pagsusumite', 'Identity Status at Submission') ?></div>
                    <div class="identity-mode-grid" role="radiogroup" aria-label="<?= $rOut('Katayuan ng pagkakakilanlan sa pagsusumite', 'Identity status at submission') ?>"<?= $rEnAttr('Identity status at submission', 'data-en-aria-label') ?>>
                        <label class="identity-mode-card">
                            <input type="radio" name="identity_submission_mode" value="Registered" checked>
                            <span><strong<?= $rEnAttr('With Registered Account') ?>><?= $rOut('Gamit ang Nakarehistrong Account', 'With Registered Account') ?></strong><small<?= $rEnAttr('BPSO screens online, then LISO meets the complainant in person.') ?>><?= $rOut('Susuriin muna online ng BPSO, pagkatapos ay personal na kakausapin ng LISO ang nagsusumbong.', 'BPSO screens online, then LISO meets the complainant in person.') ?></small></span>
                        </label>
                        <label class="identity-mode-card">
                            <input type="radio" name="identity_submission_mode" value="Withheld">
                            <span><strong<?= $rEnAttr('Unverified / Identity Withheld') ?>><?= $rOut('Hindi Beripikado / Itinatago ang Pagkakakilanlan', 'Unverified / Identity Withheld') ?></strong><small<?= $rEnAttr('Receives a reference number but cannot be forwarded to LISO until verified.') ?>><?= $rOut('Makakatanggap ng reference number ngunit hindi maililipat sa LISO hangga’t hindi nabeberipika.', 'Receives a reference number but cannot be forwarded to LISO until verified.') ?></small></span>
                        </label>
                    </div>
                    <div class="resident-summary-banner" id="fiveResidentSummary">
                        <strong><?= $intakeResidentName !== '' ? htmlspecialchars($intakeResidentName) : ($isResidentPortal ? 'Nakabinbin ang detalye ng residente' : 'Walk-in resident details pending') ?></strong>
                        · <?= htmlspecialchars($intakeHandle) ?>
                        <?= $intakeContact !== '' ? ' · ' . htmlspecialchars($intakeContact) : '' ?>
                        <?= $intakeAddress !== '' ? ' · ' . htmlspecialchars($intakeAddress) : '' ?>
                    </div>

                    <?php if ($isResidentPortal): ?>
                    <?php
                    $isTimeUnknownOld = !empty($old['is_time_unknown']);
                    $defaultResidentDt = $old['incident_datetime'] ?? '';
                    if (!$defaultResidentDt && !empty($old['incident_date'])) {
                        $defaultResidentDt = $old['incident_date'] . ((!$isTimeUnknownOld && !empty($old['incident_time'])) ? 'T' . substr($old['incident_time'], 0, 5) : '');
                    }
                    ?>
                    <div class="five-field-grid">
                        <div class="five-field-item">
                            <label for="fiveRespondentName"><?= $rText('1. Pangalan ng Inirereklamo', '1. Respondent Name') ?> <span class="optional-label"<?= $rEnAttr('(Optional if alias provided)') ?>><?= $rOut('(Opsyonal kung may alyas)', '(Optional if alias provided)') ?></span></label>
                            <input type="text" id="fiveRespondentName" autocomplete="name" value="<?= htmlspecialchars((string)($old['respondent_name'] ?? '')) ?>" placeholder="<?= $rOut('hal. Juan Dela Cruz', 'e.g., Juan Dela Cruz') ?>"<?= $rEnAttr('e.g., Juan Dela Cruz', 'data-en-placeholder') ?>>
                        </div>

                        <div class="five-field-item">
                            <label for="fiveRespondentAlias"><?= $rText('Alyas / Palayaw ng Inirereklamo', 'Respondent Alias / Nickname') ?> <span class="optional-label"<?= $rEnAttr('(Required if name is blank)') ?>><?= $rOut('(Kailangan kung walang pangalan)', '(Required if name is blank)') ?></span></label>
                            <input type="text" id="fiveRespondentAlias" name="respondent_alias" maxlength="100" value="<?= htmlspecialchars((string)($old['respondent_alias'] ?? '')) ?>" placeholder="<?= $rOut('hal. Ka Berto, Boying (kung kilala sa alyas)', 'e.g., Ka Berto, Boying (if known by alias)') ?>"<?= $rEnAttr('e.g., Ka Berto, Boying (if known by alias)', 'data-en-placeholder') ?>>
                        </div>

                        <div class="five-field-item">
                            <label for="fiveRespondentAddress"><?= $rText('2. Tirahan ng Inirereklamo', '2. Respondent Address') ?> <span class="optional-label"<?= $rEnAttr('(Optional)') ?>><?= $rOut('(Opsyonal)', '(Optional)') ?></span></label>
                            <input type="text" id="fiveRespondentAddress" value="<?= htmlspecialchars((string)($old['respondent_address'] ?? '')) ?>" placeholder="<?= $rOut('hal. Block 3 Lot 8, Purok 2, Tumana (opsyonal)', 'e.g., Block 3 Lot 8, Purok 2, Tumana (optional)') ?>"<?= $rEnAttr('e.g., Block 3 Lot 8, Purok 2, Tumana (optional)', 'data-en-placeholder') ?>>
                            <div class="five-map-card" id="fiveRespondentMapCard">
                                <div class="five-map-topbar">
                                    <span class="five-tumana-pill"><span class="five-tumana-dot"></span> <span<?= $rEnAttr('Barangay Tumana Highlighted') ?>><?= $rOut('Naka-highlight ang Barangay Tumana', 'Barangay Tumana Highlighted') ?></span></span>
                                    <div class="five-map-actions">
                                        <button type="button" class="five-map-mini-btn" id="btnRecenterRespondentMap"<?= $rEnAttr('Recenter Tumana') ?>><?= $rOut('Igitna sa Tumana', 'Recenter Tumana') ?></button>
                                        <button type="button" class="five-map-mini-btn" id="btnClearRespondentMap"<?= $rEnAttr('Clear Pin') ?>><?= $rOut('Alisin ang Pin', 'Clear Pin') ?></button>
                                    </div>
                                </div>
                                <div id="fiveRespondentMap" class="five-map-canvas" aria-label="<?= $rOut('Ituro sa mapa ang tirahan ng inirereklamo sa Barangay Tumana', 'Pin respondent address in Barangay Tumana') ?>"<?= $rEnAttr('Pin respondent address in Barangay Tumana', 'data-en-aria-label') ?>></div>
                                <div class="five-map-footer">
                                    <span id="fiveRespondentMapStatus"<?= $rEnAttr('Click on the map inside Barangay Tumana to pin and auto-fill the respondent address (optional).') ?>><?= $rOut('I-click ang mapa sa loob ng Barangay Tumana upang ituro at awtomatikong punan ang tirahan ng inirereklamo (opsyonal).', 'Click on the map inside Barangay Tumana to pin and auto-fill the respondent address (optional).') ?></span>
                                    <span class="five-map-coords" id="fiveRespondentMapCoords">14.6565° N, 121.0945° E</span>
                                </div>
                            </div>
                        </div>

                        <div class="five-field-item">
                            <div class="five-field-inline">
                                <label for="fiveIncidentPlace"><?= $rText('3. Saan ito nangyari?', '3. Where did it happen?') ?> <span class="required-mark">*</span></label>
                                <label class="same-address"><input type="checkbox" id="fiveSameAddress"> <span<?= $rEnAttr("Same as Respondent's Address") ?>><?= $rOut('Kapareho ng Tirahan ng Inirereklamo', "Same as Respondent's Address") ?></span></label>
                            </div>
                            <input type="text" id="fiveIncidentPlace" name="incident_street" required maxlength="255" value="<?= htmlspecialchars((string)($old['incident_street'] ?? $old['incident_location'] ?? '')) ?>" placeholder="<?= $rOut('hal. Sa harap ng Tumana Market', 'e.g., In front of Tumana Market') ?>"<?= $rEnAttr('e.g., In front of Tumana Market', 'data-en-placeholder') ?>>
                            <div class="five-map-card" id="fiveIncidentMapCard">
                                <div class="five-map-topbar">
                                    <span class="five-tumana-pill"><span class="five-tumana-dot"></span> <span<?= $rEnAttr('Barangay Tumana Highlighted') ?>><?= $rOut('Naka-highlight ang Barangay Tumana', 'Barangay Tumana Highlighted') ?></span></span>
                                    <div class="five-map-actions">
                                        <button type="button" class="five-map-mini-btn" id="btnRecenterIncidentMap"<?= $rEnAttr('Recenter Tumana') ?>><?= $rOut('Igitna sa Tumana', 'Recenter Tumana') ?></button>
                                        <button type="button" class="five-map-mini-btn" id="btnClearIncidentMap"<?= $rEnAttr('Clear Pin') ?>><?= $rOut('Alisin ang Pin', 'Clear Pin') ?></button>
                                    </div>
                                </div>
                                <input type="hidden" name="map_location_state" id="mapLocationState" value="<?= htmlspecialchars((string)($old['map_location_state'] ?? 'none')) ?>" data-map-state>
                                <input type="hidden" name="location_latitude" id="locationLatitude" value="<?= htmlspecialchars((string)($old['location_latitude'] ?? '')) ?>" data-map-latitude>
                                <input type="hidden" name="location_longitude" id="locationLongitude" value="<?= htmlspecialchars((string)($old['location_longitude'] ?? '')) ?>" data-map-longitude>
                                <div id="fiveIncidentMap" class="five-map-canvas" aria-label="<?= $rOut('Ituro sa mapa kung saan nangyari ang insidente sa Barangay Tumana', 'Pin incident location in Barangay Tumana') ?>"<?= $rEnAttr('Pin incident location in Barangay Tumana', 'data-en-aria-label') ?>></div>
                                <div class="five-map-footer">
                                    <span class="map-selection-status" id="fiveIncidentMapStatus" data-map-status<?= $rEnAttr('Click on the map inside Barangay Tumana to pin and auto-fill where it happened.') ?>><?= $rOut('I-click ang mapa sa loob ng Barangay Tumana upang ituro at awtomatikong punan kung saan ito nangyari.', 'Click on the map inside Barangay Tumana to pin and auto-fill where it happened.') ?></span>
                                    <span class="five-map-coords" id="fiveIncidentMapCoords">14.6565° N, 121.0945° E</span>
                                </div>
                            </div>
                        </div>

                        <div class="five-field-item full">
                            <label for="incidentDateTime"><?= $rText('4. Petsa at Oras ng Insidente', '4. Date & Time of Incident') ?> <span class="required-mark">*</span></label>
                            <input type="datetime-local" id="incidentDateTime" name="incident_datetime" required max="<?= date('Y-m-d\TH:i') ?>" value="<?= htmlspecialchars($defaultResidentDt) ?>">
                        </div>

                        <div class="five-field-item full">
                            <label for="narrative"><?= $rText('5. Salaysay ng Pangyayari', '5. Incident Narrative') ?> <span class="required-mark">*</span></label>
                            <div class="five-narrative-stack">
                                <textarea id="narrative" name="narrative" required minlength="10" maxlength="15000" placeholder="<?= $rOut('Ilahad ang pahayag ng pangyayari sa iyong sariling mga salita...', 'State the incident narrative in your own words...') ?>"<?= $rEnAttr('State the incident narrative in your own words...', 'data-en-placeholder') ?>><?= htmlspecialchars((string)($old['narrative'] ?? '')) ?></textarea>
                                <?php include __DIR__ . '/tabs/narrative-dictation.php'; ?>
                            </div>
                        </div>
                    </div>

                    <div class="five-privacy-box">
                        <label>
                            <input type="checkbox" name="privacy_notice_acknowledged" id="privacyNoticeAcknowledged" value="1" required style="margin-top:3px;">
                            <span><strong<?= $rEnAttr('Data Privacy Notice (R.A. 10173 / NPC Circular 2023-06):') ?>><?= $rOut('Abiso sa Data Privacy (R.A. 10173 / NPC Circular 2023-06):', 'Data Privacy Notice (R.A. 10173 / NPC Circular 2023-06):') ?></strong> <span<?= $rEnAttr('I understand that the information in this complaint will be processed by Barangay Tumana for Katarungang Pambarangay screening, documentation, and lawful dispute resolution.') ?>><?= $rOut('Nauunawaan ko na ang impormasyon sa sumbong na ito ay ipoproseso ng Barangay Tumana para sa pagsusuri ng Katarungang Pambarangay, dokumentasyon, at legal na pag-aayos ng alitan.', 'I understand that the information in this complaint will be processed by Barangay Tumana for Katarungang Pambarangay screening, documentation, and lawful dispute resolution.') ?></span></span>
                        </label>
                    </div>

                    <div id="intakeRequirementsSummary" class="alert alert-warning" style="margin-top:12px; padding:10px 14px; border-radius:8px; background:#fffbeb; border:1px solid #fcd34d; color:#92400e; font-size:0.84rem;" role="status" aria-live="polite" hidden></div>

                    <div class="five-field-actions">
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                            <a href="../resident/dashboard.php" class="five-helper-btn" style="text-decoration:none;display:inline-flex;align-items:center;"<?= $rEnAttr('Cancel') ?>><?= $rOut('Kanselahin', 'Cancel') ?></a>
                        </div>
                        <button type="submit" form="createComplaintForm" class="five-primary-btn" id="btnSubmitComplaint"<?= $rEnAttr('Submit Concern →') ?>><?= $rOut('Isumite ang Sumbong →', 'Submit Concern →') ?></button>
                    </div>
                    <?php else: ?>
                    <div class="five-field-grid">
                        <div class="five-field-item">
                            <label for="fiveRespondentName">1. Respondent Name <span class="optional-label">(Optional if alias provided)</span></label>
                            <input type="text" id="fiveRespondentName" autocomplete="name" value="<?= htmlspecialchars((string)($old['respondent_name'] ?? '')) ?>" placeholder="e.g., Juan Dela Cruz">
                        </div>
                        <div class="five-field-item">
                            <label for="fiveRespondentAlias">Respondent Alias / Nickname <span class="optional-label">(Required if name is blank)</span></label>
                            <input type="text" id="fiveRespondentAlias" name="respondent_alias" maxlength="100" value="<?= htmlspecialchars((string)($old['respondent_alias'] ?? '')) ?>" placeholder="e.g., Ka Berto, Boying (if known by alias)">
                        </div>
                        <div class="five-field-item">
                            <label for="fiveRespondentAddress">2. Respondent Address <span class="required-mark">*</span></label>
                            <input type="text" id="fiveRespondentAddress" required value="<?= htmlspecialchars((string)($old['respondent_address'] ?? '')) ?>" placeholder="e.g., Block 3 Lot 8, Purok 2, Tumana">
                        </div>
                        <div class="five-field-item">
                            <div class="five-field-inline">
                                <label for="fiveIncidentPlace">3. Where did it happen? <span class="required-mark">*</span></label>
                                <label class="same-address"><input type="checkbox" id="fiveSameAddress"> Same as Respondent's Address</label>
                            </div>
                            <input type="text" id="fiveIncidentPlace" required value="<?= htmlspecialchars((string)($old['incident_street'] ?? $old['incident_location'] ?? '')) ?>" placeholder="e.g., In front of Tumana Market">
                        </div>
                        <div class="five-field-item">
                            <label for="fiveIncidentDateTime">4. Date &amp; Time of Incident <span class="required-mark">*</span></label>
                            <input type="datetime-local" id="fiveIncidentDateTime" required max="<?= date('Y-m-d\TH:i') ?>" value="<?= htmlspecialchars((string)($old['incident_datetime'] ?? '')) ?>">
                        </div>
                        <div class="five-field-item full">
                            <label for="fiveNarrative">5. Incident Narrative <span class="required-mark">*</span></label>
                            <textarea id="fiveNarrative" required minlength="10" maxlength="15000" placeholder="State the incident narrative in your own words..."><?= htmlspecialchars((string)($old['narrative'] ?? '')) ?></textarea>
                            <div class="five-field-inline" style="margin-top:8px;">
                                <?php if ($aiNarrativeEnabled): ?><button type="button" class="five-helper-btn" id="fiveEnhanceNarrative">Enhance with AI</button><?php endif; ?>
                                <button type="button" class="five-helper-btn" id="fiveToggleMap">Open Precise Map Pinning</button>
                                <span class="five-ai-state" id="fiveSyncStatus" aria-live="polite"></span>
                            </div>
                            <div id="fiveMapMount" style="margin-top:10px;"></div>
                        </div>
                    </div>
                    <div class="five-field-actions">
                        <button type="button" class="five-helper-btn" id="fiveExampleFill">Try Example: Unpaid Debt</button>
                        <button type="button" class="five-primary-btn" id="fiveContinue">Continue to Verification &amp; Submit →</button>
                    </div>
                    <?php endif; ?>
                </section>

                <?php if (!$isResidentPortal): ?>
                <details class="intake-advanced-details" id="intakeAdvancedDetails">
                    <summary>Additional verification, classification, evidence, and review</summary>

                <div class="wizard-layout-container" id="intakeLayoutContainer">

                    <!-- LEFT PANEL COLUMN: Stepper Progress in Digital mode; Document Viewer in Pre-Signed Paper mode -->
                    <div class="wizard-sidebar-col" id="intakeLeftPanel">
                        <?php if (!empty($escalatePaanyaya)): ?>
                        <div class="wizard-stepper-card" id="paanyayaSideBySideRef" style="margin-bottom: 14px; border: 1.5px solid #93c5fd; background: #f8fafc;">
                            <div style="display:flex; justify-content:space-between; align-items:center; gap:6px; margin-bottom:8px;">
                                <strong style="font-size:0.84rem; color:#1e3a8a;">📋 Stage 0 Paanyaya Reference</strong>
                                <span style="font-size:0.72rem; font-weight:700; background:#dbeafe; color:#1d4ed8; padding:2px 7px; border-radius:9999px;">
                                    <?php echo htmlspecialchars((string)($old['tracking_reference'] ?? ('PA-' . $escalatePaanyaya['paanyaya_id']))); ?>
                                </span>
                            </div>
                            <div style="font-size:0.78rem; color:#334155; display:flex; flex-direction:column; gap:6px; line-height:1.4;">
                                <div><strong>Complainant:</strong> <?php echo htmlspecialchars($escalatePaanyaya['complainant_name'] ?? '—'); ?> <span style="color:#16a34a;">(<?php echo htmlspecialchars($escalatePaanyaya['complainant_attended'] ?? 'Present'); ?>)</span></div>
                                <div><strong>Respondent:</strong> <?php echo htmlspecialchars($escalatePaanyaya['invitee_name'] ?? '—'); ?> <span style="color:#dc2626;">(<?php echo htmlspecialchars($escalatePaanyaya['invitee_attended'] ?? 'Absent'); ?>)</span></div>
                                <?php if (!empty($escalatePaanyaya['salaysay'])): ?>
                                <div style="background:#ffffff; border:1px solid #cbd5e1; border-radius:6px; padding:6px 8px;">
                                    <div style="font-size:0.7rem; font-weight:700; color:#475569; text-transform:uppercase;">Original Salaysay (Inherited)</div>
                                    <div style="font-size:0.76rem; color:#0f172a; margin-top:2px;"><?php echo nl2br(htmlspecialchars((string)$escalatePaanyaya['salaysay'])); ?></div>
                                </div>
                                <?php endif; ?>
                                <?php if (!empty($escalatePaanyaya['dialogue_notes'])): ?>
                                <div style="background:#fffbeb; border:1px solid #fde68a; border-radius:6px; padding:6px 8px;">
                                    <div style="font-size:0.7rem; font-weight:700; color:#92400e; text-transform:uppercase;">Session Notes (Separate History)</div>
                                    <div style="font-size:0.76rem; color:#78350f; margin-top:2px;"><?php echo nl2br(htmlspecialchars((string)$escalatePaanyaya['dialogue_notes'])); ?></div>
                                </div>
                                <?php endif; ?>
                                <div style="background:#eff6ff; border:1px solid #bfdbfe; border-radius:6px; padding:8px; margin-top:4px;">
                                    <div style="font-size:0.72rem; font-weight:700; color:#1e40af; margin-bottom:6px;">🗓️ 1st Formal Mediation Schedule</div>
                                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px;">
                                        <div>
                                            <label for="escSideMedDate" style="font-size:0.7rem; color:#334155; display:block;">Date (Tue)</label>
                                            <input type="date" id="escSideMedDate" name="mediation_date" min="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars((string)($old['mediation_date'] ?? date('Y-m-d', strtotime('next tuesday')))); ?>" style="width:100%; font-size:0.76rem; padding:4px 6px; border:1px solid #93c5fd; border-radius:5px;">
                                        </div>
                                        <div>
                                            <label for="escSideMedTime" style="font-size:0.7rem; color:#334155; display:block;">Time (1:00 PM+)</label>
                                            <input type="time" id="escSideMedTime" name="mediation_time" min="08:00" max="17:00" value="<?php echo htmlspecialchars((string)($old['mediation_time'] ?? '13:00')); ?>" style="width:100%; font-size:0.76rem; padding:4px 6px; border:1px solid #93c5fd; border-radius:5px;">
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <!-- PROGRESS STEPPER SIDEBAR (Matching Modern Reference UI, Narrative-First Order) -->
                        <div class="wizard-stepper-card" id="intakeQuickNav">
                            <div class="wizard-stepper-header">
                                <div class="wizard-stepper-title"<?= $rEnAttr('Filing Progress') ?>><?= $rOut('Daloy ng Pagsusumite', 'Filing Progress') ?></div>
                                <div class="wizard-stepper-counter" id="wizardStepIndicator"<?= $rEnAttr('Step 1 of 5') ?>><?= $rOut('Hakbang 1 sa 5', 'Step 1 of 5') ?></div>
                            </div>
                            <div class="wizard-progress-track">
                                <div class="wizard-progress-bar" id="wizardProgressBar" style="width: 20%;"></div>
                            </div>

                            <div class="wizard-steps-list" role="tablist" aria-label="<?= $rOut('Nabigasyon ng mga Hakbang', 'Filing Step Navigation') ?>"<?= $rEnAttr('Filing Step Navigation', 'data-en-aria-label') ?>>
                                <button type="button" class="wizard-step-item is-active" data-step="1" id="wizardStepBtn1">
                                    <span class="wizard-step-badge">1</span>
                                    <div class="wizard-step-meta">
                                        <span class="wizard-step-name"<?= $rEnAttr('Narrative') ?>><?= $rOut('Salaysay', 'Narrative') ?></span>
                                        <span class="wizard-step-desc"<?= $rEnAttr($isResidentPortal ? 'Subject, facts & AI help' : 'Facts & AI suggestions') ?>><?= $isResidentPortal ? 'Paksa, salaysay at tulong ng AI' : 'Facts & AI suggestions' ?></span>
                                    </div>
                                </button>
                                <button type="button" class="wizard-step-item" data-step="2" id="wizardStepBtn2">
                                    <span class="wizard-step-badge">2</span>
                                    <div class="wizard-step-meta">
                                        <span class="wizard-step-name"<?= $rEnAttr('When and where') ?>><?= $rOut('Kailan at saan', 'When and where') ?></span>
                                        <span class="wizard-step-desc"<?= $rEnAttr('Date, address & map pin') ?>><?= $rOut('Petsa, address at pin sa mapa', 'Date, address & map pin') ?></span>
                                    </div>
                                </button>
                                <button type="button" class="wizard-step-item" data-step="3" id="wizardStepBtn3">
                                    <span class="wizard-step-badge">3</span>
                                    <div class="wizard-step-meta">
                                        <span class="wizard-step-name"<?= $rEnAttr('People involved') ?>><?= $rOut('Mga taong sangkot', 'People involved') ?></span>
                                        <span class="wizard-step-desc"<?= $rEnAttr('Complainants & respondents') ?>><?= $rOut('Nagsusumbong at inirereklamo', 'Complainants & respondents') ?></span>
                                    </div>
                                </button>
                                <button type="button" class="wizard-step-item" data-step="4" id="wizardStepBtn4">
                                    <span class="wizard-step-badge">4</span>
                                    <div class="wizard-step-meta">
                                        <span class="wizard-step-name"<?= $rEnAttr($isResidentPortal ? 'Damages & evidence' : 'Outcome & evidence') ?>><?= $isResidentPortal ? 'Halaga at ebidensya' : 'Outcome & evidence' ?></span>
                                        <span class="wizard-step-desc"<?= $rEnAttr($isResidentPortal ? 'Monetary claim & attachments' : 'Relief sought & attachments') ?>><?= $isResidentPortal ? 'Tinatayang halaga at mga kalakip' : 'Relief sought & attachments' ?></span>
                                    </div>
                                </button>
                                <button type="button" class="wizard-step-item" data-step="5" id="wizardStepBtn5">
                                    <span class="wizard-step-badge">5</span>
                                    <div class="wizard-step-meta">
                                        <span class="wizard-step-name"<?= $rEnAttr('Review and submit') ?>><?= $rOut('Suriin at isumite', 'Review and submit') ?></span>
                                        <span class="wizard-step-desc"<?= $rEnAttr($isResidentPortal ? 'Summary & concern submission' : 'Classification & submission') ?>><?= $rOut('Buod at pagsusumite ng sumbong', 'Classification & submission') ?></span>
                                    </div>
                                </button>
                            </div>

                            <!-- NEED ASSISTANCE? HELP CARD (Matching Reference UI) -->
                            <div class="wizard-assist-card">
                                <div class="wizard-assist-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg>
                                </div>
                                <div class="wizard-assist-body">
                                    <strong class="wizard-assist-title"<?= $rEnAttr('Need Assistance?') ?>><?= $rOut('Kailangan ng Tulong?', 'Need Assistance?') ?></strong>
                                    <p class="wizard-assist-desc"<?= $rEnAttr('Barangay Tumana Lupon Secretariat is available during office hours (8AM - 5PM) to assist with filing rules and KP procedures.') ?>><?= $rOut('Bukas ang Lupon Secretariat ng Barangay Tumana tuwing oras ng opisina (8AM - 5PM) upang tumulong sa mga tuntunin at proseso ng KP.', 'Barangay Tumana Lupon Secretariat is available during office hours (8AM - 5PM) to assist with filing rules and KP procedures.') ?></p>
                                </div>
                            </div>
                        </div>

                        <!-- DOCUMENT VIEWER (Pre-Signed Paper Form Mode) -->
                        <div class="paper-doc-viewer" id="paperDocViewer" style="display: none;">
                            <div class="doc-viewer-card">
                                <div class="doc-viewer-header">
                                    <div class="doc-viewer-title-group">
                                        <span class="doc-viewer-icon">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="color: #38bdf8; display: block;">
                                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                <polyline points="14 2 14 8 20 8"></polyline>
                                                <line x1="16" y1="13" x2="8" y2="13"></line>
                                                <line x1="16" y1="17" x2="8" y2="17"></line>
                                                <polyline points="10 9 9 9 8 9"></polyline>
                                            </svg>
                                        </span>
                                        <div>
                                            <div class="doc-viewer-title">Document Viewer</div>
                                            <div class="doc-viewer-subtitle" id="docViewerStatusText">No document loaded</div>
                                        </div>
                                    </div>
                                    <div class="doc-viewer-toolbar">
                                        <button type="button" class="btn-viewer-tool btn-viewer-scan" id="btnScanDocViewer" <?= !$aiOcrEnabled ? 'disabled style="opacity:0.5;cursor:not-allowed;" title="AI OCR Extraction is disabled in System Settings"' : 'title="Scan document using AI OCR and auto-fill form fields"' ?>>
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><circle cx="12" cy="12" r="3"/><line x1="12" y1="9" x2="12" y2="3"/></svg>
                                            <span style="font-weight: 700;">Scan &amp; Auto-Fill</span>
                                        </button>
                                        <button type="button" class="btn-viewer-tool" id="btnDocZoomIn" title="Zoom In">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line><line x1="11" y1="8" x2="11" y2="14"></line><line x1="8" y1="11" x2="14" y2="11"></line></svg>
                                            <span>Zoom In</span>
                                        </button>
                                        <button type="button" class="btn-viewer-tool" id="btnDocZoomOut" title="Zoom Out">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line><line x1="8" y1="11" x2="14" y2="11"></line></svg>
                                            <span>Zoom Out</span>
                                        </button>
                                        <button type="button" class="btn-viewer-tool" id="btnDocRotate" title="Rotate 90 degrees">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
                                            <span>Rotate</span>
                                        </button>
                                        <button type="button" class="btn-viewer-tool" id="btnDocReset" title="Reset View">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>
                                            <span>Reset</span>
                                        </button>
                                    </div>
                                </div>

                                <div class="doc-viewer-viewport" id="docViewerViewport">
                                    <!-- Empty State -->
                                    <div class="doc-viewer-empty" id="docViewerEmpty">
                                        <div class="doc-empty-icon">
                                            <svg width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                <polyline points="14 2 14 8 20 8"></polyline>
                                                <line x1="16" y1="13" x2="8" y2="13"></line>
                                                <line x1="16" y1="17" x2="8" y2="17"></line>
                                                <polyline points="10 9 9 9 8 9"></polyline>
                                            </svg>
                                        </div>
                                        <h4>Scanned Form Viewer</h4>
                                        <p>Upload a scanned handwritten KP Form No. 7 on the right panel to read, transcribe, or auto-fill dispute fields.</p>
                                        <div style="display: flex; gap: 8px; justify-content: center; margin-top: 10px; flex-wrap: wrap;">
                                            <button type="button" class="btn-outline-sm" id="btnTriggerUploadFromViewer">
                                                Select Document
                                            </button>
                                            <?php if ($aiOcrEnabled): ?><button type="button" class="btn-outline-sm btn-viewer-scan" id="btnTriggerScanFromViewer" style="color: #ffffff;"><?php else: ?><button type="button" class="btn-outline-sm btn-viewer-scan" id="btnTriggerScanFromViewer" disabled style="color: #ffffff; opacity: 0.5; cursor: not-allowed;" title="AI OCR Extraction is disabled in System Settings"><?php endif; ?>
                                                ⚡ Auto-Scan &amp; Fill Form
                                            </button>
                                        </div>
                                    </div>

                                    <!-- Laser Scanner Beam & Status Overlay -->
                                    <div class="doc-scanner-beam" id="docScannerBeam" style="display: none;"></div>
                                    <div class="doc-scanner-status" id="docScannerStatus" style="display: none;">
                                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="animation: spin 1s linear infinite;"><line x1="12" y1="2" x2="12" y2="6"></line><line x1="12" y1="18" x2="12" y2="22"></line><line x1="4.93" y1="4.93" x2="7.76" y2="7.76"></line><line x1="16.24" y1="16.24" x2="19.07" y2="19.07"></line><line x1="2" y1="12" x2="6" y2="12"></line><line x1="18" y1="12" x2="22" y2="12"></line><line x1="4.93" y1="19.07" x2="7.76" y2="16.24"></line><line x1="16.24" y1="7.76" x2="19.07" y2="4.93"></line></svg>
                                        <span id="docScannerStatusLabel">AI OCR Scanner analyzing document &amp; reading fields...</span>
                                    </div>

                                    <!-- Floating Quick-Scan Bar when document is loaded -->
                                    <div class="doc-floating-scan-bar" id="docFloatingScanBar" style="display: none;">
                                        <span class="floating-scan-text">⚡ Document loaded</span>
                                        <?php if ($aiOcrEnabled): ?><button type="button" class="btn-floating-scan" id="btnFloatingScanDoc"><?php else: ?><button type="button" class="btn-floating-scan" id="btnFloatingScanDoc" disabled style="opacity:0.5;cursor:not-allowed;" title="AI OCR Extraction is disabled in System Settings"><?php endif; ?>
                                            <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/></svg>
                                            Auto-Fill Fields
                                        </button>
                                    </div>

                                    <!-- PDF Viewer Container -->
                                    <iframe id="docViewerPdf" style="display: none; width: 100%; height: 100%; min-height: 560px; border: none; background: #525659;"></iframe>

                                    <!-- Image Viewer Container -->
                                    <div id="docViewerImgWrapper" style="display: none; width: 100%; height: 100%; min-height: 560px; overflow: auto; align-items: center; justify-content: center; background: #1e293b; padding: 20px;">
                                        <img id="docViewerImg" alt="KP Form 7 Scan" style="max-width: 100%; box-shadow: 0 10px 30px rgba(0,0,0,0.5); border-radius: 4px; transition: transform 0.15s ease-out; transform-origin: center center;" />
                                    </div>
                                </div>

                                <div class="doc-viewer-footer">
                                    <span id="docViewerFileName" style="font-size: 0.76rem; color: #94a3b8; font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 250px;">Waiting for document...</span>
                                    <span id="docViewerZoomDisplay" style="font-size: 0.76rem; color: #cbd5e1; font-weight: 700;">100%</span>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- RIGHT MAIN WIZARD CARD -->
                    <div class="wizard-main-col" id="intakeSectionsContainer">
                        <div class="wizard-card-container">
                            <div class="wizard-card-header">
                                <h2 class="wizard-card-title" id="wizardCurrentStepTitle"<?= $rEnAttr('Narrative') ?>><?= $rOut('Salaysay', 'Narrative') ?></h2>
                                <p class="wizard-card-desc" id="wizardCurrentStepDesc"<?= $rEnAttr($isResidentPortal ? 'Describe what happened in your own words.' : 'Record what happened in the resident’s own words.') ?>><?= $isResidentPortal ? 'Ilahad ang nangyari gamit ang iyong sariling mga salita.' : 'Record what happened in the resident’s own words.' ?></p>
                            </div>

                            <!-- STEP 1 PANEL: NARRATIVE -->
                            <div class="wizard-step-panel is-active" id="wizardPanel1" data-panel-step="1">
                                <!-- Section 1: Narrative -->
                                <section id="section-narrative" class="intake-section-card">
                            <div class="intake-section-header">
                                <div class="section-header-left">
                                    <span class="section-badge-num">1</span>
                                    <div class="section-title-wrap">
                                        <h3<?= $rEnAttr('Narrative') ?>><?= $rOut('Salaysay', 'Narrative') ?></h3>
                                        <p<?= $rEnAttr($isResidentPortal ? 'Describe what happened in your own words.' : 'Record what happened in the resident’s own words.') ?>><?= $isResidentPortal ? 'Ilahad ang nangyari gamit ang iyong sariling mga salita.' : 'Record what happened in the resident’s own words.' ?></p>
                                    </div>
                                </div>
                                <span class="section-step-indicator"<?= $rEnAttr('Section 1 of 5') ?>><?= $rOut('Bahagi 1 sa 5', 'Section 1 of 5') ?></span>
                            </div>

                            <div class="form-group">
                                <label for="narrative"><?= $rText('Salaysay ng Pangyayari', 'Incident Narrative') ?> <span class="required-mark" id="narrativeRequiredStar">*</span></label>
                                <textarea id="narrative" name="narrative" rows="5" minlength="10" maxlength="15000" required placeholder="<?= $rOut('Ilahad ang pahayag ng pangyayari sa iyong sariling mga salita.', 'State the incident narrative in your own words.') ?>"<?= $rEnAttr('State the incident narrative in your own words.', 'data-en-placeholder') ?>><?php echo htmlspecialchars($old['narrative'] ?? ''); ?></textarea>
                                <?php include __DIR__ . '/tabs/narrative-dictation.php'; ?>
                                <div class="ai-narrative-actions">
                                    <div class="ai-narrative-tools">
                                        <?php if ($aiNarrativeEnabled): ?><button type="button" class="btn-outline-sm" data-enhance-narrative<?= $rEnAttr('Enhance with AI') ?>><?= $rOut('Pahusayin gamit ang AI', 'Enhance with AI') ?></button><?php else: ?><span class="field-hint">AI Narrative Assistant is currently disabled in System Settings.</span><?php endif; ?>
                                        <small class="field-hint"<?= $rEnAttr('Keep statements chronological, clear, and focused on key incident details.') ?>><?= $rOut('Panatilihing sunod-sunod, malinaw, at nakatuon sa mahahalagang detalye ng insidente.', 'Keep statements chronological, clear, and focused on key incident details.') ?></small>
                                    </div>
                                    <label class="ai-consent-checkbox-label">
                                        <input type="checkbox" data-ai-external-consent>
                                        <span<?= $rEnAttr('I understand this narrative will be sent to Google Gemini for AI processing.') ?>><?= $rOut('Nauunawaan kong ipapadala ang salaysay na ito sa Google Gemini para sa pagproseso ng AI.', 'I understand this narrative will be sent to Google Gemini for AI processing.') ?></span>
                                    </label>
                                </div>
                                <div class="ai-narrative-preview" data-narrative-preview hidden>
                                    <strong<?= $rEnAttr('AI suggestion') ?>><?= $rOut('Mungkahi ng AI', 'AI suggestion') ?></strong>
                                    <p data-narrative-suggestion></p>
                                    <div class="ai-narrative-preview-actions">
                                        <button type="button" class="btn-create btn-sm" data-apply-narrative<?= $rEnAttr('Apply suggestion') ?>><?= $rOut('Gamitin ang mungkahi', 'Apply suggestion') ?></button>
                                        <button type="button" class="btn-secondary btn-sm" data-discard-narrative<?= $rEnAttr('Keep my original') ?>><?= $rOut('Panatilihin ang akin', 'Keep my original') ?></button>
                                    </div>
                                </div>
                            </div>

                            <?php if ($isResidentPortal): ?>
                            <div class="form-group subject-what-group" id="residentSubjectGroup" style="margin-bottom: 0;">
                                <div class="subject-label-row">
                                    <label for="complaintTitle">
                                        <span class="blotter-what-pill" data-en="WHAT · Blotter Subject">ANO · Paksa sa Blotter</span>
                                        <span data-en="Concern Subject / Brief Title"><?= $rOut('Paksa ng Sumbong / Maikling Pamagat', 'Concern Subject / Brief Title') ?></span>
                                        <span class="required-mark">*</span>
                                    </label>
                                    <span id="aiTitleStatus" class="ai-title-status" aria-live="polite"></span>
                                </div>
                                <div class="ai-title-input-row">
                                    <input
                                        type="text"
                                        id="complaintTitle"
                                        name="complaint_title"
                                        maxlength="255"
                                        required
                                        placeholder="hal. Malakas na ingay sa gabi, Hindi nabayarang utang, Alitan sa hangganan ng lupa"
                                        data-en-placeholder="e.g. Loud noise late at night, Unpaid loan, Property boundary issue"
                                        value="<?php echo htmlspecialchars($old['complaint_title'] ?? ''); ?>"
                                    >
                                    <button type="button" id="btnSuggestComplaintTitle" class="btn-ai-suggest-title" data-en="Auto-Suggest Title">Imungkahi gamit ang AI</button>
                                </div>
                                <small class="field-hint" data-en="Automatically suggested from your narrative above to represent the &quot;WHAT&quot; of the blotter entry. You may freely edit or customize it.">
                                    Awtomatikong iminumungkahi mula sa iyong salaysay sa itaas para sa bahaging &ldquo;ANO&rdquo; ng blotter. Maaari mo itong i-edit o baguhin anumang oras.
                                </small>
                            </div>
                            <?php endif; ?>

                        </section>
                            </div><!-- /#wizardPanel1 -->

                            <!-- STEP 2 PANEL: WHEN AND WHERE -->
                            <div class="wizard-step-panel" id="wizardPanel2" data-panel-step="2" style="display: none;">
                                <!-- Section 2: When and where -->
                                <section id="section-location" class="intake-section-card">
                            <div class="intake-section-header">
                                <div class="section-header-left">
                                    <span class="section-badge-num">2</span>
                                    <div class="section-title-wrap">
                                        <h3<?= $rEnAttr('When and where') ?>><?= $rOut('Kailan at saan', 'When and where') ?></h3>
                                        <p<?= $rEnAttr('Provide the date, time, and location of the incident.') ?>><?= $rOut('Ilagay ang petsa, oras, at lugar kung saan nangyari ang insidente.', 'Provide the date, time, and location of the incident.') ?></p>
                                    </div>
                                </div>
                                <span class="section-step-indicator"<?= $rEnAttr('Section 2 of 5') ?>><?= $rOut('Bahagi 2 sa 5', 'Section 2 of 5') ?></span>
                            </div>

                            <div class="form-group">
                                <?php
                                $isTimeUnknownOld = !empty($old['is_time_unknown']);
                                $defaultDt = $old['incident_datetime'] ?? '';
                                if (!$defaultDt && !empty($old['incident_date'])) {
                                    $defaultDt = $old['incident_date'] . ((!$isTimeUnknownOld && !empty($old['incident_time'])) ? 'T' . substr($old['incident_time'], 0, 5) : '');
                                }
                                if ($isTimeUnknownOld && str_contains($defaultDt, 'T')) {
                                    $defaultDt = explode('T', $defaultDt)[0];
                                }
                                ?>
                                <label for="incidentDateTime" id="lblIncidentDateTime">
                                    <?php if ($isResidentPortal): ?>
                                        <span data-en="<?= $isTimeUnknownOld ? 'Incident Date (Exact Time Unknown)' : 'Incident Date &amp; Time' ?>"><?= $isTimeUnknownOld ? 'Petsa ng Insidente (Hindi Alam ang Eksaktong Oras)' : 'Petsa at Oras ng Insidente' ?></span>
                                    <?php else: ?>
                                        <?php echo $isTimeUnknownOld ? 'Incident Date (Exact Time Unknown)' : 'Incident Date &amp; Time'; ?>
                                    <?php endif; ?> <span class="required-mark">*</span>
                                </label>
                                <input type="<?php echo $isTimeUnknownOld ? 'date' : 'datetime-local'; ?>" id="incidentDateTime" name="incident_datetime" required max="<?php echo $isTimeUnknownOld ? date('Y-m-d') : date('Y-m-d\TH:i'); ?>" value="<?php echo htmlspecialchars($defaultDt); ?>">
                                <div class="time-options-row">
                                    <label class="time-option-label">
                                        <input type="checkbox" name="is_time_approximate" value="1" id="isTimeApproximate" <?php echo !empty($old['is_time_approximate']) ? 'checked' : ''; ?> <?php echo $isTimeUnknownOld ? 'disabled' : ''; ?>>
                                        <span<?= $rEnAttr('Approximate time') ?>><?= $rOut('Tinatayang oras', 'Approximate time') ?></span>
                                    </label>
                                    <label class="time-option-label">
                                        <input type="checkbox" name="is_time_unknown" value="1" id="isTimeUnknown" <?php echo $isTimeUnknownOld ? 'checked' : ''; ?>>
                                        <span<?= $rEnAttr('Exact time unknown') ?>><?= $rOut('Hindi alam ang eksaktong oras', 'Exact time unknown') ?></span>
                                    </label>
                                </div>
                                <span id="futureDateNotice" class="future-date-hint" style="display:none; color:#dc2626; font-weight:600;"<?= $rEnAttr('Incident date and time cannot be in the future.') ?>><?= $rOut('Ang petsa at oras ng insidente ay hindi maaaring nasa hinaharap.', 'Incident date and time cannot be in the future.') ?></span>
                            </div>

                            <div class="location-split-layout">
                                <!-- Left Column: Address Fields -->
                                <div>
                                    <div style="display:flex; flex-wrap:wrap; gap:6px; align-items:center; margin-bottom:10px; padding:8px 10px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px;">
                                        <span style="font-size:0.76rem; font-weight:700; color:#475569; margin-right:4px;"<?= $rEnAttr('Quick Fill Location:') ?>><?= $rOut('Mabilisang Punan ang Lugar:', 'Quick Fill Location:') ?></span>
                                        <button type="button" id="btnPresetIncidentComplainant" class="btn-secondary btn-sm" style="padding:4px 9px; font-size:0.74rem;"<?= $rEnAttr("At Complainant's Address") ?>><?= $rOut('Sa Address ng Nagsusumbong', "At Complainant's Address") ?></button>
                                        <button type="button" id="btnPresetIncidentRespondent" class="btn-secondary btn-sm" style="padding:4px 9px; font-size:0.74rem;"<?= $rEnAttr("At Respondent's Address") ?>><?= $rOut('Sa Address ng Inirereklamo', "At Respondent's Address") ?></button>
                                        <button type="button" id="btnPresetIncidentGps" class="btn-secondary btn-sm" style="padding:4px 9px; font-size:0.74rem;"<?= $rEnAttr('📍 Use Current GPS') ?>><?= $rOut('📍 Gamitin ang Kasalukuyang GPS', '&#128205; Use Current GPS') ?></button>
                                        <span id="incidentPresetStatus" style="font-size:0.74rem; color:#64748b; margin-left:auto;"></span>
                                    </div>
                                    <div class="form-group">
                                        <label for="incidentStreet"><?= $rText('Kalye / Eskinita / Palatandaan', 'Street Address / Alley / Landmark') ?> <span class="required-mark">*</span></label>
                                        <input type="text" id="incidentStreet" name="incident_street" maxlength="255" required placeholder="<?= $rOut('Numero ng bahay, kalye, gusali, o malapit na lugar', 'House #, Street, building, or nearby place') ?>"<?= $rEnAttr('House #, Street, building, or nearby place', 'data-en-placeholder') ?> value="<?php echo htmlspecialchars($old['incident_street'] ?? $old['incident_location'] ?? ''); ?>">
                                    </div>

                                    <div class="detail-info-grid">
                                        <div class="form-group">
                                            <label for="incidentPurok"><?= $rText('Sitio / Sona / Purok (Tumana)', 'Sitio / Zone / Purok (Tumana)') ?></label>
                                            <?php
                                            $currPurok = $old['incident_purok'] ?? '';
                                            $knownPuroks = [
                                                'Outside Tumana',
                                                'Non-Resident',
                                                'Purok 1', 'Purok 2', 'Purok 3', 'Purok 4', 'Purok 5', 'Purok 6', 'Purok 7', 'Purok 8',
                                                'Doña Petra', 'Bagong Farmers', 'Bukang Liwayway', 'Libis Tumana', 'Bagong Purok', 'Palay', 'Mais', 'Singkamas'
                                            ];
                                            $isCustomPurok = !empty($currPurok) && !in_array($currPurok, $knownPuroks, true);
                                            ?>
                                            <select name="incident_purok" id="incidentPurok">
                                                <option value=""<?= $rEnAttr('Select Purok / Area') ?>><?= $rOut('Pumili ng Purok / Lugar', 'Select Purok / Area') ?></option>
                                                <option value="Outside Tumana" id="purokOutsideTumanaOption" <?php echo ($currPurok === 'Outside Tumana' || $currPurok === 'Non-Resident') ? 'selected' : ''; ?><?= $rEnAttr('Outside Tumana') ?>><?= $rOut('Labas ng Tumana', 'Outside Tumana') ?></option>
                                                <optgroup label="<?= $rOut('Mga Numeradong Purok', 'Numbered Puroks') ?>"<?= $rEnAttr('Numbered Puroks', 'data-en-label') ?>>
                                                    <option value="Purok 1" <?php echo ($currPurok === 'Purok 1') ? 'selected' : ''; ?>>Purok 1</option>
                                                    <option value="Purok 2" <?php echo ($currPurok === 'Purok 2') ? 'selected' : ''; ?>>Purok 2</option>
                                                    <option value="Purok 3" <?php echo ($currPurok === 'Purok 3') ? 'selected' : ''; ?>>Purok 3</option>
                                                    <option value="Purok 4" <?php echo ($currPurok === 'Purok 4') ? 'selected' : ''; ?>>Purok 4</option>
                                                    <option value="Purok 5" <?php echo ($currPurok === 'Purok 5') ? 'selected' : ''; ?>>Purok 5</option>
                                                    <option value="Purok 6" <?php echo ($currPurok === 'Purok 6') ? 'selected' : ''; ?>>Purok 6</option>
                                                    <option value="Purok 7" <?php echo ($currPurok === 'Purok 7') ? 'selected' : ''; ?>>Purok 7</option>
                                                    <option value="Purok 8" <?php echo ($currPurok === 'Purok 8') ? 'selected' : ''; ?>>Purok 8</option>
                                                </optgroup>
                                                <optgroup label="<?= $rOut('Mga Sona at Compound', 'Zones & Compounds') ?>"<?= $rEnAttr('Zones & Compounds', 'data-en-label') ?>>
                                                    <option value="Doña Petra" <?php echo ($currPurok === 'Doña Petra') ? 'selected' : ''; ?>>Doña Petra Compound</option>
                                                    <option value="Bagong Farmers" <?php echo ($currPurok === 'Bagong Farmers') ? 'selected' : ''; ?>>Bagong Farmers</option>
                                                    <option value="Bukang Liwayway" <?php echo ($currPurok === 'Bukang Liwayway') ? 'selected' : ''; ?>>Bukang Liwayway</option>
                                                    <option value="Libis Tumana" <?php echo ($currPurok === 'Libis Tumana') ? 'selected' : ''; ?>>Libis Tumana</option>
                                                    <option value="Bagong Purok" <?php echo ($currPurok === 'Bagong Purok') ? 'selected' : ''; ?>>Sitio Bagong Purok</option>
                                                    <option value="Palay" <?php echo ($currPurok === 'Palay') ? 'selected' : ''; ?>>Palay Area</option>
                                                    <option value="Mais" <?php echo ($currPurok === 'Mais') ? 'selected' : ''; ?>>Mais Area</option>
                                                    <option value="Singkamas" <?php echo ($currPurok === 'Singkamas') ? 'selected' : ''; ?>>Singkamas Area</option>
                                                </optgroup>
                                                <?php if ($isCustomPurok): ?>
                                                    <option value="<?php echo htmlspecialchars($currPurok); ?>" selected><?php echo htmlspecialchars($currPurok); ?> <?= $rOut('(Umiiral)', '(Existing)') ?></option>
                                                <?php endif; ?>
                                            </select>
                                        </div>

                                        <div class="form-group">
                                            <label for="incidentBarangay">Barangay</label>
                                            <input type="text" id="incidentBarangay" name="incident_barangay" value="Tumana" readonly style="background:#f1f5f9; color:#475569; cursor:not-allowed;">
                                        </div>
                                    </div>

                                    <div class="detail-info-grid">
                                        <div class="form-group">
                                            <label for="incidentCity"><?= $rText('Lungsod / Munisipyo', 'City / Municipality') ?></label>
                                            <input type="text" id="incidentCity" name="incident_city" value="Marikina City" readonly style="background:#f1f5f9; color:#475569; cursor:not-allowed;">
                                        </div>
                                        <div class="form-group">
                                            <label for="incidentProvince"><?= $rText('Lalawigan / Rehiyon', 'Province / Region') ?></label>
                                            <input type="text" id="incidentProvince" value="Metro Manila" readonly style="background:#f1f5f9; color:#475569; cursor:not-allowed;">
                                        </div>
                                    </div>


                                    <div class="form-group" style="margin-bottom:0;">
                                        <label for="incidentLocationDetails"><?= $rText('Tiyak na Detalye ng Lugar / Palatandaan', 'Specific Location / Landmark Details') ?> <span class="optional-label"<?= $rEnAttr('Optional') ?>><?= $rOut('Opsyonal', 'Optional') ?></span></label>
                                        <textarea id="incidentLocationDetails" name="incident_location_details" rows="2" maxlength="1000" placeholder="<?= $rOut('Palapag, unit number, kanto, direksyon, o karagdagang palatandaan...', 'Floor, unit number, corner, access directions, or additional boundary notes...') ?>"<?= $rEnAttr('Floor, unit number, corner, access directions, or additional boundary notes...', 'data-en-placeholder') ?>><?php echo htmlspecialchars($old['incident_location_details'] ?? ''); ?></textarea>
                                    </div>
                                </div>

                                <!-- Right Column: Map Pinpoint Box -->
                                <div>
                                    <button type="button" class="btn-toggle-paper-map" id="btnTogglePaperMap"<?= $rEnAttr('Pin Precise Map Location (Optional)') ?>><?= $rOut('Ituro ang Eksaktong Lokasyon sa Mapa (Opsyonal)', 'Pin Precise Map Location (Optional)') ?></button>
                                    <div class="location-map-pinbox" id="locationMapPinbox">
                                        <div class="map-pinbox-topbar">
                                            <span><span<?= $rEnAttr('Location Coordinates:') ?>><?= $rOut('Koordinado ng Lokasyon:', 'Location Coordinates:') ?></span> <strong id="mapCoordsDisplay"><?= htmlspecialchars($defaultMapCoordsDisplay) ?></strong></span>
                                            <button type="button" class="btn-recenter-map" id="btnRecenterMap" title="<?= $rOut('Igitna ang mapa sa Barangay Tumana', 'Center map on Barangay Tumana') ?>"<?= $rEnAttr('Center map on Barangay Tumana', 'data-en-title') ?>><?= $rText('Igitna', 'Recenter') ?></button>
                                        </div>

                                        <input type="hidden" name="map_location_state" value="<?php echo htmlspecialchars($old['map_location_state'] ?? 'none'); ?>" data-map-state>
                                        <input type="hidden" name="location_latitude" value="<?php echo htmlspecialchars($old['location_latitude'] ?? ''); ?>" data-map-latitude>
                                        <input type="hidden" name="location_longitude" value="<?php echo htmlspecialchars($old['location_longitude'] ?? ''); ?>" data-map-longitude>

                                        <div id="addComplaintMap" class="complaint-location-map" style="height: 320px; border: none; border-radius: 0;" aria-label="<?= $rOut('Mapa para sa pagpili ng eksaktong lokasyon ng insidente', 'Map for selecting the exact incident location') ?>"<?= $rEnAttr('Map for selecting the exact incident location', 'data-en-aria-label') ?>></div>

                                        <div style="padding: 10px 14px; background: #ffffff; border-top: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                                            <span class="map-selection-status" data-map-status style="font-size:0.8rem; color:#64748b;"<?= $rEnAttr('No map point selected.') ?>><?= $rOut('Walang napiling punto sa mapa.', 'No map point selected.') ?></span>
                                            <button type="button" class="btn-secondary btn-sm" data-clear-map style="padding: 4px 10px; font-size: 0.76rem;"<?= $rEnAttr('Clear pin') ?>><?= $rOut('Alisin ang pin', 'Clear pin') ?></button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </section>
                            </div><!-- /#wizardPanel2 -->

                            <!-- STEP 3 PANEL: PEOPLE INVOLVED -->
                            <div class="wizard-step-panel" id="wizardPanel3" data-panel-step="3" style="display: none;">
                                <!-- Section 3: People involved -->
                                <section id="section-parties" class="intake-section-card">
                            <div class="intake-section-header">
                                <div class="section-header-left">
                                    <span class="section-badge-num">3</span>
                                    <div class="section-title-wrap">
                                        <h3<?= $rEnAttr('People involved') ?>><?= $rOut('Mga taong sangkot', 'People involved') ?></h3>
                                        <p<?= $rEnAttr('Add or verify the complainants, respondents, and any witnesses.') ?>><?= $rOut('Magdagdag o tiyakin ang mga nagsusumbong, inirereklamo, at mga saksi.', 'Add or verify the complainants, respondents, and any witnesses.') ?></p>
                                    </div>
                                </div>
                                <span class="section-step-indicator"<?= $rEnAttr('Section 3 of 5') ?>><?= $rOut('Bahagi 3 sa 5', 'Section 3 of 5') ?></span>
                            </div>

                            <div id="partyDistinctError" class="alert alert-danger" style="display:none; margin: 0 0 16px; padding: 10px 14px; font-size: 0.88rem; border-radius: 6px; background-color: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5;"<?= $rEnAttr('The complainant and respondent cannot be the same profile. Please select or enter different individuals.') ?>>
                                <?= $rOut('Hindi maaaring magkaparehong tao ang nagsusumbong at inirereklamo. Pumili o maglagay ng ibang tao.', 'The complainant and respondent cannot be the same profile. Please select or enter different individuals.') ?>
                            </div>

                            <!-- Checkbox options if there are multiple complainants or respondents -->
                            <div class="party-multiple-toggles">
                                <label class="time-option-label" style="font-weight:600; font-size:0.85rem; color:#1e293b; display:inline-flex; align-items:center; gap:8px; cursor:pointer;">
                                    <input type="checkbox" id="chkMultipleComplainants" name="has_multiple_complainants" value="1">
                                    <span<?= $rEnAttr('Multiple Complainants') ?>><?= $rOut('Maraming Nagsusumbong', 'Multiple Complainants (Maraming Nagrereklamo)') ?></span>
                                </label>
                                <label class="time-option-label" style="font-weight:600; font-size:0.85rem; color:#1e293b; display:inline-flex; align-items:center; gap:8px; cursor:pointer;">
                                    <input type="checkbox" id="chkMultipleRespondents" name="has_multiple_respondents" value="1">
                                    <span<?= $rEnAttr('Multiple Respondents') ?>><?= $rOut('Maraming Inirereklamo', 'Multiple Respondents (Maraming Ipinagrereklamo)') ?></span>
                                </label>
                            </div>

                            <div class="parties-fast-grid">
                                <!-- COMPLAINANTS SUB-SECTION -->
                                <div class="party-group-section" id="complainantsGroupSection">
                                    <div class="party-group-header">
                                        <div class="party-group-title-wrap">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#0284c7" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                                            <h4 class="party-group-title"><?= $rText('Mga Nagsusumbong', 'Complainants (Nagrereklamo)') ?> <span class="required-mark">*</span></h4>
                                        </div>
                                        <button type="button" class="btn-create btn-sm" id="btnAddComplainantModal" style="display:inline-flex; align-items:center; gap:6px; font-size:0.8rem; padding:6px 14px;"<?= $rEnAttr('+ Add Complainant') ?>>
                                            <?= $rOut('+ Magdagdag ng Nagsusumbong', '+ Add Complainant') ?>
                                        </button>
                                    </div>
                                    <div id="complainantsSummaryList" class="party-summary-list"></div>
                                </div>

                                <!-- RESPONDENTS SUB-SECTION -->
                                <div class="party-group-section" id="respondentsGroupSection" style="padding-top:16px; border-top:1px solid #e2e8f0;">
                                    <div class="party-group-header">
                                        <div class="party-group-title-wrap">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#e11d48" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" y1="8" x2="23" y2="14"/><line x1="23" y1="8" x2="17" y2="14"/></svg>
                                            <h4 class="party-group-title"><?= $rText('Mga Inirereklamo', 'Respondents (Ipinagrereklamo)') ?> <span class="required-mark">*</span></h4>
                                        </div>
                                        <button type="button" class="btn-secondary btn-sm" id="btnAddRespondentModal" style="display:inline-flex; align-items:center; gap:6px; font-size:0.8rem; padding:6px 14px; border-color:#fca5a5; color:#be123c; background:#fff1f2;"<?= $rEnAttr('+ Add Respondent') ?>>
                                            <?= $rOut('+ Magdagdag ng Inirereklamo', '+ Add Respondent') ?>
                                        </button>
                                    </div>
                                    <div id="respondentsSummaryList" class="party-summary-list"></div>
                                </div>
                            </div>

                            <!-- WITNESSES SUB-SECTION -->
                            <div class="party-group-section" id="witnessesGroupSection" style="padding-top:16px; border-top:1px solid #e2e8f0; margin-bottom:0;">
                                <div class="party-group-header">
                                    <div class="party-group-title-wrap">
                                        <span class="party-badge" style="background:#f1f5f9; color:#475569; border:1px solid #e2e8f0; font-size:0.75rem;"<?= $rEnAttr('Witness(es) & Additional Parties (Optional)') ?>><?= $rOut('Mga Saksi at Karagdagang Partido (Opsyonal)', 'Witness(es) &amp; Additional Parties (Optional)') ?></span>
                                    </div>
                                    <button type="button" id="addPartyBtn" class="btn-outline-sm" style="font-size:0.78rem;"<?= $rEnAttr('+ Add Witness') ?>>
                                        <?= $rOut('+ Magdagdag ng Saksi', '+ Add Witness') ?>
                                    </button>
                                </div>
                                <div id="additionalPartiesContainer" class="additional-parties-container"></div>
                            </div>

                            <!-- Hidden Inputs for Primary Complainant -->
                            <input type="hidden" id="complainantResidentId" name="complainant_resident_id" value="<?php echo htmlspecialchars((string)($old['complainant_resident_id'] ?? '')); ?>">
                            <input type="hidden" id="complainantName" name="complainant_name" value="<?php echo htmlspecialchars($old['complainant_name'] ?? ''); ?>">
                            <input type="hidden" id="complainantFirstName" name="complainant_first_name" value="<?php echo htmlspecialchars($old['complainant_first_name'] ?? ''); ?>">
                            <input type="hidden" id="complainantMiddleName" name="complainant_middle_name" value="<?php echo htmlspecialchars($old['complainant_middle_name'] ?? ''); ?>">
                            <input type="hidden" id="complainantLastName" name="complainant_last_name" value="<?php echo htmlspecialchars($old['complainant_last_name'] ?? ''); ?>">
                            <input type="hidden" id="complainantSuffix" name="complainant_suffix" value="<?php echo htmlspecialchars($old['complainant_suffix'] ?? ''); ?>">
                            <input type="hidden" id="complainantBirthdate" name="complainant_birthdate" value="<?php echo htmlspecialchars($old['complainant_birthdate'] ?? ''); ?>">
                            <input type="hidden" id="complainantAge" name="complainant_age" value="<?php echo htmlspecialchars((string)($old['complainant_age'] ?? '')); ?>">
                            <input type="hidden" id="complainantGender" name="complainant_gender" value="<?php echo htmlspecialchars($old['complainant_gender'] ?? ''); ?>">
                            <input type="hidden" id="complainantCivilStatus" name="complainant_civil_status" value="<?php echo htmlspecialchars($old['complainant_civil_status'] ?? ''); ?>">
                            <input type="hidden" id="complainantOccupation" name="complainant_occupation" value="<?php echo htmlspecialchars($old['complainant_occupation'] ?? ''); ?>">
                            <input type="hidden" id="complainantContactNo" name="complainant_contact_no" value="<?php echo htmlspecialchars($old['complainant_contact_no'] ?? ''); ?>">
                            <input type="hidden" id="complainantEmail" name="complainant_email" value="<?php echo htmlspecialchars($old['complainant_email'] ?? ''); ?>">
                            <input type="hidden" id="complainantPreferredContact" name="complainant_preferred_contact" value="<?php echo htmlspecialchars($old['complainant_preferred_contact'] ?? 'SMS'); ?>">
                            <input type="hidden" id="complainantPurok" name="complainant_purok" value="<?php echo htmlspecialchars($old['complainant_purok'] ?? ''); ?>">
                            <input type="hidden" id="complainantIsTenant" name="complainant_is_tenant" value="<?php echo htmlspecialchars((string)($old['complainant_is_tenant'] ?? '0')); ?>">
                            <input type="hidden" id="complainantAddress" name="complainant_address" value="<?php echo htmlspecialchars($old['complainant_address'] ?? ''); ?>">
                            <input type="hidden" id="complainantLatitude" name="complainant_latitude" value="<?php echo htmlspecialchars((string)($old['complainant_latitude'] ?? '')); ?>">
                            <input type="hidden" id="complainantLongitude" name="complainant_longitude" value="<?php echo htmlspecialchars((string)($old['complainant_longitude'] ?? '')); ?>">
                            <input type="hidden" id="complainantIsMinor" name="complainant_is_minor" value="<?php echo !empty($old['complainant_is_minor']) ? '1' : '0'; ?>">
                            <input type="hidden" id="complainantGuardianName" name="complainant_guardian_name" value="<?php echo htmlspecialchars($old['complainant_guardian_name'] ?? ''); ?>">
                            <input type="hidden" id="complainantGuardianRelationship" name="complainant_guardian_relationship" value="<?php echo htmlspecialchars($old['complainant_guardian_relationship'] ?? ''); ?>">
                            <input type="hidden" id="complainantGuardianContact" name="complainant_guardian_contact" value="<?php echo htmlspecialchars($old['complainant_guardian_contact'] ?? ''); ?>">
                            <input type="hidden" id="complainantGuardianAddress" name="complainant_guardian_address" value="<?php echo htmlspecialchars($old['complainant_guardian_address'] ?? ''); ?>">

                            <!-- Hidden Inputs for Primary Respondent -->
                            <input type="hidden" id="respondentResidentId" name="respondent_resident_id" value="<?php echo htmlspecialchars((string)($old['respondent_resident_id'] ?? '')); ?>">
                            <input type="hidden" id="respondentName" name="respondent_name" value="<?php echo htmlspecialchars($old['respondent_name'] ?? ''); ?>">
                            <input type="hidden" id="respondentFirstName" name="respondent_first_name" value="<?php echo htmlspecialchars($old['respondent_first_name'] ?? ''); ?>">
                            <input type="hidden" id="respondentMiddleName" name="respondent_middle_name" value="<?php echo htmlspecialchars($old['respondent_middle_name'] ?? ''); ?>">
                            <input type="hidden" id="respondentLastName" name="respondent_last_name" value="<?php echo htmlspecialchars($old['respondent_last_name'] ?? ''); ?>">
                            <input type="hidden" id="respondentSuffix" name="respondent_suffix" value="<?php echo htmlspecialchars($old['respondent_suffix'] ?? ''); ?>">
                            <input type="hidden" id="respondentBirthdate" name="respondent_birthdate" value="<?php echo htmlspecialchars($old['respondent_birthdate'] ?? ''); ?>">
                            <input type="hidden" id="respondentAge" name="respondent_age" value="<?php echo htmlspecialchars((string)($old['respondent_age'] ?? '')); ?>">
                            <input type="hidden" id="respondentGender" name="respondent_gender" value="<?php echo htmlspecialchars($old['respondent_gender'] ?? ''); ?>">
                            <input type="hidden" id="respondentCivilStatus" name="respondent_civil_status" value="<?php echo htmlspecialchars($old['respondent_civil_status'] ?? ''); ?>">
                            <input type="hidden" id="respondentOccupation" name="respondent_occupation" value="<?php echo htmlspecialchars($old['respondent_occupation'] ?? ''); ?>">
                            <input type="hidden" id="respondentContactNo" name="respondent_contact_no" value="<?php echo htmlspecialchars($old['respondent_contact_no'] ?? ''); ?>">
                            <input type="hidden" id="respondentEmail" name="respondent_email" value="<?php echo htmlspecialchars($old['respondent_email'] ?? ''); ?>">
                            <input type="hidden" id="respondentPurok" name="respondent_purok" value="<?php echo htmlspecialchars($old['respondent_purok'] ?? ''); ?>">
                            <input type="hidden" id="respondentIsTenant" name="respondent_is_tenant" value="<?php echo htmlspecialchars((string)($old['respondent_is_tenant'] ?? '0')); ?>">
                            <input type="hidden" id="respondentAddress" name="respondent_address" value="<?php echo htmlspecialchars($old['respondent_address'] ?? ''); ?>">
                            <input type="hidden" id="respondentLatitude" name="respondent_latitude" value="<?php echo htmlspecialchars((string)($old['respondent_latitude'] ?? '')); ?>">
                            <input type="hidden" id="respondentLongitude" name="respondent_longitude" value="<?php echo htmlspecialchars((string)($old['respondent_longitude'] ?? '')); ?>">
                            <input type="hidden" id="respondentIsMinor" name="respondent_is_minor" value="<?php echo !empty($old['respondent_is_minor']) ? '1' : '0'; ?>">
                            <input type="hidden" id="respondentGuardianName" name="respondent_guardian_name" value="<?php echo htmlspecialchars($old['respondent_guardian_name'] ?? ''); ?>">
                            <input type="hidden" id="respondentGuardianRelationship" name="respondent_guardian_relationship" value="<?php echo htmlspecialchars($old['respondent_guardian_relationship'] ?? ''); ?>">
                            <input type="hidden" id="respondentGuardianContact" name="respondent_guardian_contact" value="<?php echo htmlspecialchars($old['respondent_guardian_contact'] ?? ''); ?>">
                            <input type="hidden" id="respondentGuardianAddress" name="respondent_guardian_address" value="<?php echo htmlspecialchars($old['respondent_guardian_address'] ?? ''); ?>">
                            <input type="hidden" id="respContactUnknown" name="respondent_contact_unknown" value="<?php echo !empty($old['respondent_contact_unknown']) ? '1' : '0'; ?>">
                            <input type="hidden" id="respMiddleUnknown" name="respondent_middle_name_unknown" value="<?php echo !empty($old['respondent_middle_name_unknown']) ? '1' : '0'; ?>">
                            <input type="hidden" id="respBirthUnknown" name="respondent_birthdate_unknown" value="<?php echo !empty($old['respondent_birthdate_unknown']) ? '1' : '0'; ?>">

                            <!-- Container for dynamic additional parties hidden inputs -->
                            <div id="additionalPartiesHiddenContainer"></div>
                        </section>
                            </div><!-- /#wizardPanel3 -->

                            <!-- STEP 4 PANEL: REQUESTED OUTCOME & EVIDENCE -->
                            <div class="wizard-step-panel" id="wizardPanel4" data-panel-step="4" style="display: none;">
                                <!-- Section 4: Monetary claim / Requested outcome &amp; evidence -->
                                <section id="section-evidence" class="intake-section-card">
                            <div class="intake-section-header">
                                <div class="section-header-left">
                                    <span class="section-badge-num">4</span>
                                    <div class="section-title-wrap">
                                        <h3<?= $rEnAttr($isResidentPortal ? 'Damages & evidence' : 'Requested outcome & evidence') ?>><?= $isResidentPortal ? 'Tinatayang Halaga at Ebidensya' : 'Requested outcome &amp; evidence' ?></h3>
                                        <p<?= $rEnAttr($isResidentPortal ? 'Enter any estimated monetary claim and attach supporting evidence.' : 'Record what the resident is asking for and attach any available evidence.') ?>><?= $isResidentPortal ? 'Ilagay ang tinatayang halaga kung mayroon at maglakip ng anumang sumusuportang ebidensya.' : 'Record what the resident is asking for and attach any available evidence.' ?></p>
                                    </div>
                                </div>
                                <span class="section-step-indicator"<?= $rEnAttr('Section 4 of 5') ?>><?= $rOut('Bahagi 4 sa 5', 'Section 4 of 5') ?></span>
                            </div>

                            <?php if (!$isResidentPortal): ?>
                            <div class="form-group" id="prayerForReliefGroup" style="margin-bottom:0;">
                                <label for="requestedResolution"><?= $rText('Nais na Solusyon / Kasunduan ng Nagsusumbong', 'Relief / Settlement Desired by Complainant') ?> <span class="optional-label"<?= $rEnAttr('Optional') ?>><?= $rOut('Opsyonal', 'Optional') ?></span></label>
                                <textarea id="requestedResolution" name="requested_resolution" rows="3" maxlength="5000" placeholder="<?= $rOut('Ilahad ang nais na solusyon (hal. pagbabayad ng utang, pag-aayos ng pader, paumanhin, pagtigil ng istorbo)...', 'Specify desired resolution (e.g., payment of debt, boundary wall restoration, public apology, cessation of nuisance)...') ?>"<?= $rEnAttr('Specify desired resolution (e.g., payment of debt, boundary wall restoration, public apology, cessation of nuisance)...', 'data-en-placeholder') ?>><?php echo htmlspecialchars($old['requested_resolution'] ?? ''); ?></textarea>
                            </div>
                            <?php endif; ?>
                            <div class="form-group" id="claimAmountGroup" style="margin-top: <?= $isResidentPortal ? '0' : '14px' ?>; margin-bottom: 0;">
                                <label for="offenseFineMax" style="display:flex; justify-content:space-between; align-items:center;">
                                    <span><?= $rText('Tinatayang Pinsala / Halaga ng Ari-arian o Halagang Hinihingi (₱)', 'Estimated Damages / Property Value or Monetary Claim (₱)') ?> <span class="optional-label"<?= $rEnAttr('Optional') ?>><?= $rOut('Opsyonal', 'Optional') ?></span></span>
                                    <span class="threshold-pill" style="font-size:0.75rem; color:#64748b; font-weight:600; background:#f1f5f9; padding:2px 8px; border-radius:4px; border:1px solid #e2e8f0;"<?= $rEnAttr('KP Statutory Limit: ₱5,000.00') ?>><?= $rOut('Hangganan sa Batas ng KP: ₱5,000.00', 'KP Statutory Limit: ₱5,000.00') ?></span>
                                </label>
                                <div style="position:relative;">
                                    <span style="position:absolute; left:12px; top:50%; transform:translateY(-50%); font-weight:700; color:#64748b; font-size:0.95rem; pointer-events:none; z-index:2;">₱</span>
                                    <input type="number" step="0.01" min="0" id="offenseFineMax" name="offense_fine_max" style="padding-left: 34px !important;" placeholder="0.00" value="<?php echo htmlspecialchars($old['offense_fine_max'] ?? ''); ?>">
                                </div>
                                <small class="field-hint"<?= $rEnAttr('Specify total estimated value of property damaged, unpaid money/debt, or compensation claimed.') ?>><?= $rOut('Ilagay ang kabuuang tinatayang halaga ng nasirang ari-arian, hindi nabayarang utang, o hinihinging danyos.', 'Specify total estimated value of property damaged, unpaid money/debt, or compensation claimed.') ?></small>
                            </div>

                            <!-- Real-time Damages / Statutory Jurisdiction Warning Banner -->
                            <div id="damagesJurisdictionWarning" class="damages-jurisdiction-banner" style="display:none;">
                                <div style="display: flex; gap: 12px; align-items: flex-start;">
                                    <div style="font-size: 1.4rem; line-height: 1; color: #d97706; flex-shrink: 0; margin-top: 2px;">⚠️</div>
                                    <div style="flex: 1;">
                                        <div class="banner-header">
                                            <span<?= $rEnAttr('Police / Court Jurisdiction — Issue Blotter Reference Only') ?>><?= $rOut('Hurisdiksyon ng Pulisya / Korte — Para sa Barangay Blotter Lamang', 'Police / Court Jurisdiction — Issue Blotter Reference Only') ?></span>
                                            <span class="banner-statute-badge">RA 7160 §408(c)</span>
                                        </div>
                                        <p class="banner-desc"<?= $rEnAttr('The estimated damages, claim, or property value exceeds the statutory threshold of ₱5,000.00. Under Katarungang Pambarangay guidelines and Section 408(c) of R.A. 7160, disputes exceeding this limit are outside the compulsory conciliation jurisdiction of the Lupon Tagapamayapa.', 'data-en') ?>>
                                            <?php if ($isResidentPortal): ?>
                                                Ang tinatayang pinsala o halagang hinihingi (<strong id="damagesDisplayAmount">₱0.00</strong>) ay lumampas sa hangganan ng batas na <strong>₱5,000.00</strong>. Ayon sa Seksyon 408(c) ng R.A. 7160, ang mga alitang lampas sa halagang ito ay maaaring mangailangan ng tulong ng pulisya o korte.
                                            <?php else: ?>
                                                The estimated damages, claim, or property value (<strong id="damagesDisplayAmount">₱0.00</strong>) exceeds the statutory threshold of <strong>₱5,000.00</strong>. Under Katarungang Pambarangay guidelines and Section 408(c) of R.A. 7160, disputes exceeding this limit are <strong>outside the compulsory conciliation jurisdiction of the Lupon Tagapamayapa</strong>.
                                            <?php endif; ?>
                                        </p>
                                        <?php if (!$isResidentPortal): ?>
                                        <div class="banner-protocol-box">
                                            <div style="font-size: 0.82rem; color: #78350f; line-height: 1.4; flex: 1;">
                                                <strong>Mandatory Protocol:</strong> Do not issue a conciliation summons/Paanyaya. Issue an official <em>Barangay Blotter Reference Number</em> and advise the parties to seek direct police assistance or court action.
                                            </div>
                                            <button type="button" id="btnFocusBlotterRef" class="btn-blotter-jump">
                                                <span>Assign / Focus Blotter Ref No.</span> &rarr;
                                            </button>
                                        </div>
                                        <label class="banner-ack-label">
                                            <input type="checkbox" name="blotter_only_acknowledged" id="blotterOnlyAcknowledged" value="1" <?php echo !empty($old['blotter_only_acknowledged']) ? 'checked' : ''; ?> style="margin-top: 2px;">
                                            <span>I confirm that this case exceeds ₱5,000 and is recorded strictly as a Blotter Reference (Police / Court Jurisdiction).</span>
                                        </label>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>

                            <!-- Evidence attachments -->
                            <div class="evidence-upload-zone" id="evidenceDropZone" style="margin-top: 16px;">
                                <input type="file" id="evidenceFiles" name="evidence[]" multiple accept="image/*,video/*,.pdf,.doc,.docx" class="evidence-file-input">
                                <div class="upload-zone-body">
                                    <div class="upload-zone-icon">
                                        <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                            <polyline points="17 8 12 3 7 8"/>
                                            <line x1="12" y1="3" x2="12" y2="15"/>
                                        </svg>
                                    </div>
                                    <div class="upload-zone-text">
                                        <p class="upload-primary-text"<?= $rEnAttr('<strong>Choose files</strong> or drag &amp; drop here', 'data-en-html') ?>><?= $isResidentPortal ? '<strong>Pumili ng mga file</strong> o i-drag at i-drop dito' : '<strong>Choose files</strong> or drag &amp; drop here' ?></p>
                                        <p class="upload-secondary-text"<?= $rEnAttr('Images, videos, PDF, and Word documents up to 25 MB each') ?>><?= $rOut('Mga larawan, video, PDF, at Word na dokumento hanggang 25 MB bawat isa', 'Images, videos, PDF, and Word documents up to 25 MB each') ?></p>
                                    </div>
                                    <button type="button" class="btn-browse-files" id="btnBrowseEvidence"<?= $rEnAttr('Browse Files') ?>><?= $rOut('Maghanap ng mga File', 'Browse Files') ?></button>
                                </div>
                            </div>

                            <div id="evidenceValidationAlert" class="evidence-alert-inline" style="display: none;"></div>

                            <!-- Selected files queue preview with Tag Selection -->
                            <div id="evidenceQueueContainer" class="evidence-queue-container" style="display: none; margin-top: 14px;">
                                <div class="evidence-queue-header">
                                    <span class="evidence-queue-title"><span<?= $rEnAttr('Attached Files') ?>><?= $rOut('Mga Kalakip na File', 'Attached Files') ?></span> (<span id="evidenceCount">0</span>)</span>
                                    <button type="button" id="clearAllEvidenceBtn" class="btn-clear-evidence"<?= $rEnAttr('Clear All') ?>><?= $rOut('Alisin Lahat', 'Clear All') ?></button>
                                </div>
                                <ul id="evidenceQueueList" class="evidence-queue-list"></ul>
                            </div>

                        </section>
                            </div><!-- /#wizardPanel4 -->

                            <!-- STEP 5 PANEL: REVIEW, CLASSIFICATION, LISO SCREENING & SUBMIT -->
                            <div class="wizard-step-panel" id="wizardPanel5" data-panel-step="5" style="display: none;">
                                <!-- PRE-FILING COMPLAINT REVIEW SUMMARY -->
                                <?php if ($isResidentPortal): ?>
                                <div class="blotter-summary-card" id="step5ReviewSummary">
                                    <div class="blotter-summary-header">
                                        <div class="blotter-header-title-wrap">
                                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                <polyline points="14 2 14 8 20 8"></polyline>
                                                <line x1="16" y1="13" x2="8" y2="13"></line>
                                                <line x1="16" y1="17" x2="8" y2="17"></line>
                                                <polyline points="10 9 9 9 8 9"></polyline>
                                            </svg>
                                            <div>
                                                <strong data-en="Barangay Blotter Summary">Buod ng Barangay Blotter</strong>
                                                <span class="blotter-header-sub" data-en="Verify your blotter entry before submitting to Barangay Tumana Lupon">Suriin ang iyong blotter entry bago isumite sa Lupon ng Barangay Tumana</span>
                                            </div>
                                        </div>
                                        <span class="review-summary-badge" data-en="Pre-Filing Check">Paunang Pagsusuri</span>
                                    </div>
                                    <div class="blotter-entry-grid">
                                        <div class="blotter-cell is-full">
                                            <div class="blotter-cell-head">
                                                <span class="blotter-cell-label-group">
                                                    <span class="blotter-tag is-what" data-en="WHAT">ANO</span>
                                                    <span class="blotter-field-name" data-en="Concern Subject">Paksa ng Sumbong</span>
                                                </span>
                                                <button type="button" class="blotter-step-edit-btn" onclick="window.setWizardStep?.(1)" data-en="Edit">I-edit</button>
                                            </div>
                                            <div class="blotter-value" id="revCategoryTitle">—</div>
                                        </div>

                                        <div class="blotter-cell is-full">
                                            <div class="blotter-cell-head">
                                                <span class="blotter-cell-label-group">
                                                    <span class="blotter-tag is-who" data-en="WHO">SINO</span>
                                                    <span class="blotter-field-name" data-en="Parties Involved">Mga Taong Sangkot</span>
                                                </span>
                                                <button type="button" class="blotter-step-edit-btn" onclick="window.setWizardStep?.(3)" data-en="Edit">I-edit</button>
                                            </div>
                                            <div class="blotter-parties-pair">
                                                <div>
                                                    <span class="blotter-party-sublabel" data-en="Complainant(s)">Nagsusumbong</span>
                                                    <div class="review-value is-comp" id="revComplainants">—</div>
                                                </div>
                                                <div>
                                                    <span class="blotter-party-sublabel" data-en="Respondent(s)">Inirereklamo</span>
                                                    <div class="review-value is-resp" id="revRespondents">—</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="blotter-cell is-full">
                                            <div class="blotter-cell-head">
                                                <span class="blotter-cell-label-group">
                                                    <span class="blotter-tag is-whenwhere" data-en="WHEN &amp; WHERE">KAILAN AT SAAN</span>
                                                    <span class="blotter-field-name" data-en="Incident Date, Time &amp; Place">Petsa, Oras at Lugar</span>
                                                </span>
                                                <button type="button" class="blotter-step-edit-btn" onclick="window.setWizardStep?.(2)" data-en="Edit">I-edit</button>
                                            </div>
                                            <div class="blotter-value" id="revIncidentInfo">—</div>
                                        </div>

                                        <div class="blotter-cell is-full">
                                            <div class="blotter-cell-head">
                                                <span class="blotter-cell-label-group">
                                                    <span class="blotter-tag" data-en="NARRATIVE">SALAYSAY</span>
                                                    <span class="blotter-field-name" data-en="Statement of Facts">Salaysay ng Pangyayari</span>
                                                </span>
                                                <button type="button" class="blotter-step-edit-btn" onclick="window.setWizardStep?.(1)" data-en="Edit">I-edit</button>
                                            </div>
                                            <div class="blotter-narrative-box" id="revBlotterNarrative">—</div>
                                        </div>

                                        <div class="blotter-cell">
                                            <div class="blotter-cell-head">
                                                <span class="blotter-cell-label-group">
                                                    <span class="blotter-tag" data-en="MONETARY CLAIM">HALAGA</span>
                                                    <span class="blotter-field-name" data-en="Estimated Damages / Claim">Hinihinging Halaga</span>
                                                </span>
                                                <button type="button" class="blotter-step-edit-btn" onclick="window.setWizardStep?.(4)" data-en="Edit">I-edit</button>
                                            </div>
                                            <div class="blotter-value" id="revBlotterClaim">—</div>
                                        </div>

                                        <div class="blotter-cell">
                                            <div class="blotter-cell-head">
                                                <span class="blotter-cell-label-group">
                                                    <span class="blotter-tag" data-en="EVIDENCE">EBIDENSYA</span>
                                                    <span class="blotter-field-name" data-en="Attached Supporting Files">Mga Kalakip na File</span>
                                                </span>
                                                <button type="button" class="blotter-step-edit-btn" onclick="window.setWizardStep?.(4)" data-en="Edit">I-edit</button>
                                            </div>
                                            <div class="blotter-value" id="revBlotterEvidence">—</div>
                                        </div>
                                    </div>
                                </div>
                                <?php else: ?>
                                <div class="wizard-review-summary" id="step5ReviewSummary">
                                    <div class="review-summary-header">
                                        <div class="review-summary-title-wrap">
                                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                                                <polyline points="14 2 14 8 20 8"></polyline>
                                                <line x1="16" y1="13" x2="8" y2="13"></line>
                                                <line x1="16" y1="17" x2="8" y2="17"></line>
                                                <polyline points="10 9 9 9 8 9"></polyline>
                                            </svg>
                                            <strong<?= $rEnAttr('Complaint Summary Review') ?>><?= $rOut('Buod ng Pagsusuri ng Sumbong', 'Complaint Summary Review') ?></strong>
                                        </div>
                                        <span class="review-summary-badge"<?= $rEnAttr('Pre-Filing Check') ?>><?= $rOut('Paunang Pagsusuri', 'Pre-Filing Check') ?></span>
                                    </div>
                                    <div class="review-summary-grid">
                                        <div class="review-summary-item">
                                            <span class="review-label"<?= $rEnAttr('Category & Case Type') ?>>Category &amp; Case Type</span>
                                            <span class="review-value" id="revCategoryTitle">—</span>
                                        </div>
                                        <div class="review-summary-item">
                                            <span class="review-label"<?= $rEnAttr('Incident Schedule & Place') ?>><?= $rOut('Petsa at Lugar ng Insidente', 'Incident Schedule &amp; Place') ?></span>
                                            <span class="review-value" id="revIncidentInfo">—</span>
                                        </div>
                                        <div class="review-summary-item">
                                            <span class="review-label"<?= $rEnAttr('Complainant(s)') ?>><?= $rOut('Mga Nagsusumbong', 'Complainant(s)') ?></span>
                                            <span class="review-value is-comp" id="revComplainants">—</span>
                                        </div>
                                        <div class="review-summary-item">
                                            <span class="review-label"<?= $rEnAttr('Respondent(s)') ?>><?= $rOut('Mga Inirereklamo', 'Respondent(s)') ?></span>
                                            <span class="review-value is-resp" id="revRespondents">—</span>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>

                                <!-- Section 5: Review and submit -->
                                <section id="section-ingestion" class="intake-section-card">
                            <div class="intake-section-header">
                                <div class="section-header-left">
                                    <span class="section-badge-num">5</span>
                                    <div class="section-title-wrap">
                                        <h3<?= $rEnAttr('Review and submit') ?>><?= $rOut('Suriin at isumite', 'Review and submit') ?></h3>
                                        <p<?= $rEnAttr($isResidentPortal ? 'Review your barangay blotter summary above before submitting.' : 'Check the details and record a provisional classification (final category & Civil/Criminal type are confirmed by LISO).') ?>><?= $isResidentPortal ? 'Suriin ang iyong buod ng barangay blotter sa itaas bago isumite.' : 'Check the details and record a provisional classification (final category &amp; Civil/Criminal type are confirmed by LISO).' ?></p>
                                    </div>
                                </div>
                                <span class="section-step-indicator"<?= $rEnAttr('Section 5 of 5') ?>><?= $rOut('Bahagi 5 sa 5', 'Section 5 of 5') ?></span>
                            </div>


                            <?php if (!$isResidentPortal): ?>
                            <dl class="intake-review-summary" id="intakeReviewSummary" hidden>
                                <div><dt><a href="#section-narrative"<?= $rEnAttr('Narrative') ?>><?= $rOut('Salaysay', 'Narrative') ?></a></dt><dd data-review="narrative"></dd></div>
                                <div><dt><a href="#section-location"<?= $rEnAttr('When and where') ?>><?= $rOut('Kailan at saan', 'When and where') ?></a></dt><dd data-review="incident"></dd></div>
                                <div><dt><a href="#section-parties"<?= $rEnAttr('Complainants') ?>><?= $rOut('Mga Nagsusumbong', 'Complainants') ?></a></dt><dd data-review="complainants"></dd></div>
                                <div><dt><a href="#section-parties"<?= $rEnAttr('Respondents') ?>><?= $rOut('Mga Inirereklamo', 'Respondents') ?></a></dt><dd data-review="respondents"></dd></div>
                                <div><dt><a href="#section-evidence"<?= $rEnAttr('Requested outcome') ?>><?= $rOut('Hinihinging aksyon', 'Requested outcome') ?></a></dt><dd data-review="outcome"></dd></div>
                                <div><dt><a href="#section-evidence"<?= $rEnAttr('Evidence') ?>><?= $rOut('Ebidensya', 'Evidence') ?></a></dt><dd data-review="evidence"></dd></div>
                            </dl>
                            <?php endif; ?>

                            <!-- Filing Method Hidden: Default to Digital Intake -->
                            <input type="hidden" name="filing_method" id="filingMethod" value="digital">

                            <?php if ($isResidentPortal): ?>
                                <?php
                                    $residentFallbackCatId = (int) ($categories[0]['category_id'] ?? 51);
                                    foreach ($categories as $cat) {
                                        $cname = (string) ($cat['category_name'] ?? '');
                                        if (stripos($cname, 'Others') !== false || stripos($cname, 'Iba pa') !== false) {
                                            $residentFallbackCatId = (int) $cat['category_id'];
                                            break;
                                        }
                                    }
                                ?>
                                <input type="hidden" id="categoryId" name="category_id" value="<?= $residentFallbackCatId ?>">
                                <input type="hidden" id="otherCategorySpecification" name="other_category_specification" value="Pending Barangay LISO Classification">
                                <input type="hidden" id="caseType" name="case_type" value="Civil">
                                <div style="margin: 10px 0 6px; padding: 12px 14px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; font-size: 0.84rem; color: #1e3a8a; line-height: 1.5;" data-en-html="<strong>Legal Classification by Barangay Lupon (LISO):</strong> You do not need to decide whether your concern is Civil or Criminal or pick a legal category. Review your blotter summary above—the assigned Lupon Member (LISO) will handle formal legal classification and verify Barangay Tumana jurisdiction during screening.">
                                    <strong>Legal na Pag-uuri ng Barangay Lupon (LISO):</strong> Hindi mo kailangang magpasya kung Sibil o Kriminal ang iyong sumbong o pumili ng legal na kategorya. Suriin ang iyong buod ng blotter sa itaas—ang itinalagang Miyembro ng Lupon (LISO) ang mangangasiwa sa pormal na legal na pag-uuri at susuri sa hurisdiksyon ng Barangay Tumana sa panahon ng pagsusuri.
                                </div>
                            <?php else: ?>
                            <?php if (empty($escalatePaanyaya)): ?>
                            <?php
                                $initTrack = ($isBpsoPortal || ($old['filing_track'] ?? '') === 'bpso_to_liso')
                                    ? 'bpso_to_liso'
                                    : (($old['filing_track'] ?? '') === 'formal_mediation' ? 'formal_mediation' : 'paanyaya_intake');
                            ?>
                            <div id="filingTrackCard" style="margin: 8px 0 14px; padding: 14px 16px; border: 1.5px solid #cbd5e1; border-radius: 12px; background: #f8fafc;">
                                <div style="display:flex; align-items:center; justify-content:space-between; gap:8px; flex-wrap:wrap; margin-bottom:10px;">
                                    <div>
                                        <strong style="font-size:0.9rem; color:#0f172a;"><?= $isBpsoPortal ? 'BPSO Step 1 · Walk-in Blotter &amp; Validation' : 'Filing Track (Intake vs. Formal Complaint)' ?></strong>
                                        <div style="font-size:0.78rem; color:#64748b;"><?= $isBpsoPortal ? 'Validate complainant identity and respondent Barangay Tumana residency, log the blotter, and endorse directly to LISO.' : 'Choose whether this enters LISO screening first, Stage 0 Paanyaya, or proceeds directly as a Formal Complaint.' ?></div>
                                    </div>
                                    <span id="kp7AutoTrackBadge" style="display:none; font-size:0.72rem; font-weight:700; padding:3px 9px; border-radius:9999px; background:#dbeafe; color:#1d4ed8; border:1px solid #bfdbfe;">Auto-selected (KP Form 7 Scan Attached)</span>
                                </div>
                                <?php if ($isBpsoPortal): ?>
                                    <div style="display:grid; grid-template-columns:1fr; gap:10px;">
                                        <label id="cardTrackBpsoLiso" style="display:flex; align-items:flex-start; gap:10px; padding:11px 12px; border:1.5px solid #0f766e; border-radius:10px; background:#f0fdfa; cursor:pointer;">
                                            <input type="radio" name="filing_track" value="bpso_to_liso" checked style="margin-top:3px; accent-color:#0f766e;">
                                            <div>
                                                <div style="font-size:0.84rem; font-weight:700; color:#0f172a;">BPSO Desk Blotter &rarr; Endorse to LISO Screening (<code>bpso_to_liso</code>)</div>
                                                <div style="font-size:0.76rem; color:#475569; margin-top:2px;">Validate complainant identity &amp; Tumana residency, log official barangay blotter (BLT), and endorse directly to LISO.</div>
                                            </div>
                                        </label>
                                    </div>
                                <?php else: ?>
                                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px;">
                                    <label id="cardTrackBpsoLiso" style="display:flex; align-items:flex-start; gap:10px; padding:11px 12px; border:1.5px solid <?= $initTrack === 'bpso_to_liso' ? '#0f766e' : '#cbd5e1' ?>; border-radius:10px; background:<?= $initTrack === 'bpso_to_liso' ? '#f0fdfa' : '#ffffff' ?>; cursor:pointer;">
                                        <input type="radio" name="filing_track" value="bpso_to_liso" <?= $initTrack === 'bpso_to_liso' ? 'checked' : '' ?> style="margin-top:3px; accent-color:#0f766e;">
                                        <div>
                                            <div style="font-size:0.84rem; font-weight:700; color:#0f172a;">BPSO Blotter &rarr; LISO Screening</div>
                                            <div style="font-size:0.76rem; color:#64748b; margin-top:2px;">Validate details &amp; Tumana residency, log blotter, and endorse to LISO for Step 2 jurisdiction review.</div>
                                        </div>
                                    </label>
                                    <label id="cardTrackPaanyaya" style="display:flex; align-items:flex-start; gap:10px; padding:11px 12px; border:1.5px solid <?= $initTrack === 'paanyaya_intake' ? '#1b6553' : '#cbd5e1' ?>; border-radius:10px; background:#ffffff; cursor:pointer;">
                                        <input type="radio" name="filing_track" value="paanyaya_intake" <?= $initTrack === 'paanyaya_intake' ? 'checked' : '' ?> style="margin-top:3px; accent-color:#1b6553;">
                                        <div>
                                            <div style="font-size:0.84rem; font-weight:700; color:#0f172a;">Preliminary Intake (Stage 0 Paanyaya)</div>
                                            <div style="font-size:0.76rem; color:#64748b; margin-top:2px;">Standard walk-in intake for Paanyaya invitation and informal dialogue before formal docketing.</div>
                                        </div>
                                    </label>
                                    <label id="cardTrackFormal" style="display:flex; align-items:flex-start; gap:10px; padding:11px 12px; border:1.5px solid <?= $initTrack === 'formal_mediation' ? '#1d4ed8' : '#cbd5e1' ?>; border-radius:10px; background:<?= $initTrack === 'formal_mediation' ? '#eff6ff' : '#ffffff' ?>; cursor:pointer;">
                                        <input type="radio" name="filing_track" value="formal_mediation" <?= $initTrack === 'formal_mediation' ? 'checked' : '' ?> style="margin-top:3px; accent-color:#1d4ed8;">
                                        <div>
                                            <div style="font-size:0.84rem; font-weight:700; color:#1e3a8a;">Formal Complaint (Direct to Mediation)</div>
                                            <div style="font-size:0.76rem; color:#475569; margin-top:2px;">Skips Paanyaya, immediately dockets a formal Case Number (KP Form 7), and enters Stage 1 Mediation.</div>
                                        </div>
                                    </label>
                                </div>
                                <?php endif; ?>

                                <div id="bpsoValidationChecklistBox" style="display:<?= $initTrack === 'bpso_to_liso' ? 'grid' : 'none' ?>; gap:10px; margin-top:12px; padding:12px 14px; border:1.5px solid #99f6e4; border-radius:10px; background:#ffffff;">
                                    <div style="font-size:0.84rem; font-weight:700; color:#115e59;">BPSO Desk Validation Checklist (Required before forwarding to LISO)</div>
                                    <label style="display:flex; align-items:flex-start; gap:8px; font-size:0.82rem; color:#1e293b; cursor:pointer; margin:0;">
                                        <input type="checkbox" id="chkBpsoIdentityVerified" name="bpso_identity_verified" value="1" <?= ($initTrack === 'bpso_to_liso' || !empty($old['bpso_identity_verified'])) ? 'checked' : '' ?> style="margin-top:2px; accent-color:#0f766e;">
                                        <span><strong>Complainant Identity &amp; Details Verified:</strong> Walk-in complainant personally narrated the grievance and details are complete.</span>
                                    </label>
                                    <label style="display:flex; align-items:flex-start; gap:8px; font-size:0.82rem; color:#1e293b; cursor:pointer; margin:0;">
                                        <input type="checkbox" id="chkBpsoRespondentTumana" name="bpso_respondent_in_tumana" value="1" <?= ($initTrack === 'bpso_to_liso' || !empty($old['bpso_respondent_in_tumana'])) ? 'checked' : '' ?> style="margin-top:2px; accent-color:#0f766e;">
                                        <span><strong>Respondent is a Barangay Tumana Resident:</strong> Confirmed that the respondent resides or is situated within Barangay Tumana.</span>
                                    </label>
                                    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:10px;">
                                        <div>
                                            <label for="bpsoAssignLisoSelect" style="font-size:0.78rem; font-weight:600; color:#334155; display:block; margin-bottom:4px;">Assign On-Duty LISO (Optional)</label>
                                            <select id="bpsoAssignLisoSelect" name="liso_assigned_to" class="form-control" style="width:100%; border:1px solid #cbd5e1; border-radius:6px; padding:8px 10px; font-size:0.84rem;">
                                                <option value="">Any Available On-Duty LISO (Queue)</option>
                                                <?php foreach ($activeLisos as $liso): ?>
                                                    <option value="<?= (int) $liso['user_id'] ?>">
                                                        <?= htmlspecialchars(trim(($liso['first_name'] ?? '') . ' ' . ($liso['last_name'] ?? '')), ENT_QUOTES, 'UTF-8') ?> (On Duty)
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div>
                                            <label for="bpsoPrivateNotesInput" style="font-size:0.78rem; font-weight:600; color:#334155; display:block; margin-bottom:4px;">Private BPSO Desk Notes (Staff Only)</label>
                                            <input type="text" id="bpsoPrivateNotesInput" name="bpso_private_notes" maxlength="2000" value="<?= htmlspecialchars((string) ($old['bpso_private_notes'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Internal BPSO notes..." style="width:100%; border:1px solid #cbd5e1; border-radius:6px; padding:8px 10px; font-size:0.84rem;">
                                        </div>
                                    </div>
                                </div>
                                <div id="formalMediationScheduleBox" style="display:<?= $initTrack === 'formal_mediation' ? 'block' : 'none' ?>; margin-top:12px; padding:10px 12px; border:1px dashed #93c5fd; border-radius:8px; background:#ffffff;">
                                    <label style="display:flex; align-items:center; gap:8px; font-size:0.8rem; font-weight:600; color:#1e40af; cursor:pointer; margin:0;">
                                        <input type="checkbox" id="chkDirectMedSchedule" <?= (!empty($old['mediation_date']) && !empty($old['mediation_time'])) ? 'checked' : '' ?>>
                                        <span>Schedule 1st Formal Mediation Hearing now (optional — otherwise schedule on Mediation tab)</span>
                                    </label>
                                    <div id="directMedScheduleFields" style="display:<?= (!empty($old['mediation_date']) && !empty($old['mediation_time'])) ? 'grid' : 'none' ?>; grid-template-columns:1fr 1fr; gap:10px; margin-top:10px;">
                                        <div>
                                            <label for="directMedDate" style="font-size:0.75rem; font-weight:600; color:#334155;">1st Mediation Date</label>
                                            <input type="date" id="directMedDate" name="mediation_date" class="form-control" min="<?= date('Y-m-d', strtotime('+1 day')) ?>" value="<?= htmlspecialchars((string) ($old['mediation_date'] ?? '')) ?>" disabled>
                                        </div>
                                        <div>
                                            <label for="directMedTime" style="font-size:0.75rem; font-weight:600; color:#334155;">Target Call Time</label>
                                            <input type="time" id="directMedTime" name="mediation_time" class="form-control" min="08:00" max="17:00" value="<?= htmlspecialchars((string) ($old['mediation_time'] ?? '13:00')) ?>" disabled>
                                        </div>
                                    </div>
                                    <?php
                                        $initDirectFeeStatus = trim((string) ($old['filing_fee_status'] ?? ($strictFilingFee ? 'Paid' : '')));
                                    ?>
                                    <input type="hidden" id="directFilingFeeEnforce" name="enforce_filing_fee" value="<?= $strictFilingFee ? '1' : '0' ?>">
                                    <div style="margin-top:10px; padding-top:10px; border-top:1px dashed #cbd5e1;">
                                        <div style="font-size:0.78rem; font-weight:700; color:#1e3a8a; margin-bottom:6px;">
                                            Step 5 · Official KP Form No. 7 Filing Fee <?= $strictFilingFee ? '(Required before Docketing)' : '(Optional unless Paid/Exempt)' ?>
                                        </div>
                                        <div style="display:flex; flex-wrap:wrap; gap:10px; margin-bottom:8px;">
                                            <?php if (!$strictFilingFee): ?>
                                                <label style="display:inline-flex; align-items:center; gap:5px; font-size:0.76rem; cursor:pointer;">
                                                    <input type="radio" name="filing_fee_status" value="" <?= $initDirectFeeStatus === '' ? 'checked' : '' ?>>
                                                    <span>Record Later / Unpaid</span>
                                                </label>
                                            <?php endif; ?>
                                            <label style="display:inline-flex; align-items:center; gap:5px; font-size:0.76rem; cursor:pointer; font-weight:600; color:#065f46;">
                                                <input type="radio" name="filing_fee_status" value="Paid" <?= $initDirectFeeStatus === 'Paid' ? 'checked' : '' ?>>
                                                <span>Paid (Official Receipt Issued)</span>
                                            </label>
                                            <label style="display:inline-flex; align-items:center; gap:5px; font-size:0.76rem; cursor:pointer; font-weight:600; color:#1e40af;">
                                                <input type="radio" name="filing_fee_status" value="Exempt / Indigent" <?= $initDirectFeeStatus === 'Exempt / Indigent' ? 'checked' : '' ?>>
                                                <span>Exempt / Indigent (Barangay Waiver)</span>
                                            </label>
                                        </div>
                                        <div id="directFeePaidRow" style="display:<?= $initDirectFeeStatus === 'Paid' ? 'grid' : 'none' ?>; grid-template-columns:1fr 1fr; gap:10px;">
                                            <div>
                                                <label for="directFilingFeeOr" style="font-size:0.75rem; font-weight:600; color:#334155;">Official Receipt (OR) No. <span style="color:#dc2626;">*</span></label>
                                                <input type="text" id="directFilingFeeOr" name="filing_fee_or_number" class="form-control" maxlength="64" placeholder="e.g. OR-2026-00142" value="<?= htmlspecialchars((string) ($old['filing_fee_or_number'] ?? '')) ?>">
                                            </div>
                                            <div>
                                                <label for="directFilingFeeAmount" style="font-size:0.75rem; font-weight:600; color:#334155;">Filing Fee Amount (PHP)</label>
                                                <input type="number" step="0.01" min="0" id="directFilingFeeAmount" name="filing_fee_amount" class="form-control" value="<?= htmlspecialchars((string) ($old['filing_fee_amount'] ?? $defaultFilingFeeAmount)) ?>">
                                            </div>
                                        </div>
                                        <div id="directFeeWaiverRow" style="display:<?= $initDirectFeeStatus === 'Exempt / Indigent' ? 'block' : 'none' ?>;">
                                            <label for="directFilingFeeWaiver" style="font-size:0.75rem; font-weight:600; color:#334155;">Indigency / Exemption Basis <span style="color:#dc2626;">*</span></label>
                                            <input type="text" id="directFilingFeeWaiver" name="filing_fee_waiver_reason" class="form-control" maxlength="255" placeholder="e.g. Barangay Indigency Cert #2026-014" value="<?= htmlspecialchars((string) ($old['filing_fee_waiver_reason'] ?? '')) ?>">
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <!-- Dispute Classification Grid -->
                            <div class="form-row-2" style="margin-top: 10px;">
                                <div class="form-group">
                                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 4px;">
                                        <label for="primaryCategoryInput" style="margin: 0;">Complaint Category <span class="required-mark">*</span></label>
                                        <button type="button" id="btnStaffSuggestCategory" class="btn-outline-sm" style="font-size: 0.72rem; padding: 3px 9px;" title="Auto-suggest category and Civil/Criminal type from the Salaysay">Auto-Classify from Salaysay</button>
                                    </div>
                                    <div style="position: relative;">
                                        <input type="text"
                                               id="primaryCategoryInput"
                                               name="category_name"
                                               list="categoriesList"
                                               class="form-control"
                                               placeholder="Search KP category or type Other / Custom..."
                                               autocomplete="off"
                                               required
                                               value="<?php
                                                   $oldCatName = '';
                                                   if (!empty($old['category_id'])) {
                                                       foreach ($categories as $cat) {
                                                           if ((string)$cat['category_id'] === (string)$old['category_id']) {
                                                               $oldCatName = $cat['category_name'];
                                                               break;
                                                           }
                                                       }
                                                   }
                                                   if (empty($oldCatName) && !empty($old['other_category_specification'])) {
                                                       $oldCatName = $old['other_category_specification'];
                                                   }
                                                   echo htmlspecialchars($oldCatName);
                                               ?>"
                                               style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 6px; padding: 9px 12px; font-size: 0.92rem;">

                                        <!-- Synchronized select for backward-compatibility with scripts and form post -->
                                        <select id="categoryId" name="category_id" style="display: none;">
                                            <option value="">Select Category</option>
                                            <?php foreach ($categories as $cat): ?>
                                                <option value="<?php echo (int)$cat['category_id']; ?>"
                                                        data-case-type="<?php echo htmlspecialchars((string)($cat['default_case_type'] ?? 'Civil')); ?>"
                                                        data-is-other="<?php echo !empty($cat['is_other']) ? '1' : '0'; ?>"
                                                        <?php echo ((string)($old['category_id'] ?? '') === (string)$cat['category_id']) ? 'selected' : ''; ?>>
                                                     <?php echo htmlspecialchars($cat['category_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <small style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 4px;">Searchable KP categories with "Other / Custom" fallback (editable by LISO / Clerk).</small>
                                </div>

                                <div class="form-group">
                                    <label for="caseType">Case Type (Auto-Mapped) <span class="required-mark">*</span></label>
                                    <div class="agap-segmented-group" data-seg-target="caseType" role="group" aria-label="Case type">
                                        <button type="button" class="agap-seg-btn" data-seg-value="Civil">Civil</button>
                                        <button type="button" class="agap-seg-btn" data-seg-value="Criminal">Criminal</button>
                                    </div>
                                    <select id="caseType" name="case_type" required>
                                        <option value="Civil" <?php echo (($old['case_type'] ?? 'Civil') === 'Civil') ? 'selected' : ''; ?>>Civil</option>
                                        <option value="Criminal" <?php echo (($old['case_type'] ?? '') === 'Criminal') ? 'selected' : ''; ?>>Criminal</option>
                                    </select>
                                    <small id="caseTypeAutoHint" style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 4px;">Auto-mapped from selected category; LISO determines final Civil/Criminal classification.</small>
                                </div>
                            </div>

                            <!-- "Others Please Specify" Input (Dynamically shown when explicitly selected/customized) -->
                            <div class="form-group" id="otherCategoryWrapper" style="display: none; margin-top: 8px; margin-bottom: 12px;">
                                <label for="otherCategorySpecification" style="font-weight: 600; color: #1e293b; display: flex; align-items: center; gap: 6px;">
                                    <span>Specify Complaint Category / Pakitukoy ang Kategorya</span>
                                    <span class="required-mark">*</span>
                                </label>
                                <input type="text" id="otherCategorySpecification" name="other_category_specification" maxlength="255" placeholder="Pakitukoy ang partikular na alitan o kategorya (e.g. Alitan sa bintana, ingay ng aircon)..." value="<?php echo htmlspecialchars($old['other_category_specification'] ?? ''); ?>" style="border: 1.5px solid #3b82f6; background: #f8fafc; border-radius: 6px; padding: 9px 12px; font-size: 0.9rem;">
                                <small style="color: #64748b; font-size: 0.8rem; display: block; margin-top: 4px;">Specify the dispute details covered under Katarungang Pambarangay jurisdiction.</small>
                            </div>

                            <?php
                                $hasSecondCategory = !empty($old['secondary_category_id']) || !empty($old['secondary_other_category_specification']) || !empty($old['secondary_category_name']);
                                $oldSecName = $old['secondary_category_name'] ?? '';
                                if (empty($oldSecName) && !empty($old['secondary_category_id'])) {
                                    foreach ($categories as $cat) {
                                        if ((string)$cat['category_id'] === (string)$old['secondary_category_id']) {
                                            $oldSecName = $cat['category_name'];
                                            break;
                                        }
                                    }
                                }
                                if (empty($oldSecName) && !empty($old['secondary_other_category_specification'])) {
                                    $oldSecName = $old['secondary_other_category_specification'];
                                }
                            ?>

                            <!-- SECOND COMPLAINT CATEGORY (Takes 1 or 2 different complaints) -->
                            <div style="margin-top: 8px; margin-bottom: 14px;">
                                <button type="button" class="btn-outline-sm" id="btnAddSecondCategory" style="display: <?php echo $hasSecondCategory ? 'none' : 'inline-flex'; ?>; align-items: center; gap: 6px; font-weight: 600; color: #0284c7; border: 1.5px dashed #0284c7; background: #f0f9ff; padding: 7px 14px; border-radius: 6px; cursor: pointer; transition: all 0.2s ease;">
                                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                                    <span>Add 2nd Complaint / Ikalawang Reklamo (Optional)</span>
                                </button>

                                <div id="secondCategoryContainer" style="display: <?php echo $hasSecondCategory ? 'block' : 'none'; ?>; margin-top: 10px; padding: 14px 16px; background: #f8fafc; border: 1.5px dashed #0284c7; border-radius: 8px;">
                                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                                        <label for="secondaryCategoryInput" style="font-weight: 700; color: #0369a1; font-size: 0.88rem; display: flex; align-items: center; gap: 6px; margin: 0;">
                                            <span style="background: #0284c7; color: #fff; border-radius: 50%; width: 20px; height: 20px; display: inline-flex; align-items: center; justify-content: center; font-size: 0.75rem; font-weight: 800;">2</span>
                                            <span>Second Complaint Category / Ikalawang Reklamo (Optional)</span>
                                        </label>
                                        <button type="button" id="btnRemoveSecondCategory" style="background: none; border: none; color: #ef4444; font-size: 0.82rem; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px; border-radius: 4px;">
                                            &times; Remove 2nd Complaint
                                        </button>
                                    </div>
                                    <input type="text"
                                           id="secondaryCategoryInput"
                                           name="secondary_category_name"
                                           list="categoriesList"
                                           class="form-control"
                                           placeholder="Search or type 2nd complaint category (e.g. Slander, Unjust Vexation, Paninira ng Ari-arian)..."
                                           autocomplete="off"
                                           value="<?php echo htmlspecialchars($oldSecName); ?>"
                                           style="width: 100%; border: 1.5px solid #cbd5e1; border-radius: 6px; padding: 9px 12px; font-size: 0.92rem;">
                                    <input type="hidden" id="secondaryCategoryId" name="secondary_category_id" value="<?php echo htmlspecialchars($old['secondary_category_id'] ?? ''); ?>">
                                    <input type="hidden" id="secondaryOtherSpecification" name="secondary_other_category_specification" value="<?php echo htmlspecialchars($old['secondary_other_category_specification'] ?? ''); ?>">
                                    <small style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 4px;">Pumili o mag-type kung may ikalawang reklamong isinasampa.</small>
                                </div>
                            </div>

                            <!-- Shared HTML5 Datalist for Categories Autocomplete -->
                            <datalist id="categoriesList">
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo htmlspecialchars($cat['category_name']); ?>"
                                            data-category-id="<?php echo (int) $cat['category_id']; ?>"
                                            data-case-type="<?php echo htmlspecialchars((string) ($cat['default_case_type'] ?? 'Civil')); ?>"></option>
                                <?php endforeach; ?>
                            </datalist>

                            <!-- Safe Spaces Act (RA 11313) Mandatory 1st Offense Toggle & VAWC/PNP Routing -->
                            <div class="safe-spaces-offense-box" id="safeSpacesOffenseWrapper" style="display: none;">
                                <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
                                    <label style="margin: 0; font-weight: 700; font-size: 0.92rem; color: #1e293b; display: flex; align-items: center; gap: 6px;">
                                        <span>Safe Spaces Act (R.A. 11313) Offense Tier Verification</span>
                                        <span class="required-mark">*</span>
                                    </label>
                                    <span style="background: #dbeafe; color: #1e40af; border: 1px solid #bfdbfe; font-size: 0.72rem; font-weight: 700; padding: 2px 8px; border-radius: 4px; text-transform: uppercase;">RA 11313 §11(a)</span>
                                </div>
                                <p style="margin: 4px 0 0 0; font-size: 0.82rem; color: #475569;">
                                    Barangay jurisdiction covers <strong>1st Offense Only (Catcalling / Wolf-Whistling)</strong>. Repeat (2nd/3rd) offenses or severe harassment must be routed to the <strong>VAWC Desk / PNP</strong>.
                                </p>
                                <div class="safe-spaces-toggle-row">
                                    <label class="safe-spaces-option-card" id="cardFirstOffenseCatcalling">
                                        <input type="checkbox" id="chkFirstOffenseCatcalling" name="is_first_offense_catcalling" value="1" <?php echo !empty($old['is_first_offense_catcalling']) ? 'checked' : ''; ?> style="margin-top: 3px; width: 16px; height: 16px; accent-color: #16a34a;">
                                        <div>
                                            <div style="font-weight: 700; font-size: 0.86rem; color: #14532d;">1st Offense Only (Catcalling/Whistling) <span class="required-mark">*</span></div>
                                            <div style="font-size: 0.78rem; color: #166534; margin-top: 2px;">Verified 1st offense light street harassment eligible for Barangay handling.</div>
                                        </div>
                                    </label>
                                    <label class="safe-spaces-option-card" id="cardRepeatOffenseVawc">
                                        <input type="checkbox" id="chkRepeatOffenseVawc" name="is_repeat_offense_vawc" value="1" <?php echo !empty($old['is_repeat_offense_vawc']) ? 'checked' : ''; ?> style="margin-top: 3px; width: 16px; height: 16px; accent-color: #dc2626;">
                                        <div>
                                            <div style="font-weight: 700; font-size: 0.86rem; color: #7f1d1d;">2nd / 3rd Offense (Route to VAWC / PNP)</div>
                                            <div style="font-size: 0.78rem; color: #991b1b; margin-top: 2px;">Repeat offender or escalated harassment — outside Lupon conciliation.</div>
                                        </div>
                                    </label>
                                </div>
                                <div id="vawcPnpRoutingBanner" class="vawc-pnp-routing-banner" style="display: none;">
                                    <div style="font-weight: 700; font-size: 0.9rem; margin-bottom: 4px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 6px;">
                                        <span>🚨 Mandatory VAWC / PNP Referral — 2nd / 3rd Offense Outside KP Jurisdiction</span>
                                        <span style="background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; font-size: 0.7rem; padding: 1px 6px; border-radius: 4px;">DO NOT DOCKET FOR MEDIATION</span>
                                    </div>
                                    <p style="margin: 0;">
                                        Under <strong>R.A. 11313 Sec. 11</strong>, 2nd and 3rd offenses of gender-based street harassment carry higher penalties (imprisonment of 6–30 days and fines up to ₱10,000) and cannot be conciliated by the Lupon. Endorse and route this complainant directly to the <strong>Barangay VAWC Desk</strong> or <strong>PNP Women and Children Protection Desk (WCPD)</strong>.
                                    </p>
                                </div>
                            </div>

                            <!-- Criminal jurisdiction warnings removed; defaults kept for server compatibility -->
                            <input type="hidden" name="offense_imprisonment_max" value="0">
                            <input type="hidden" name="has_private_offended_party" value="1">
                            <?php endif; ?>

                            <?php if (!$isResidentPortal): ?>
                            <div class="form-group" style="margin-bottom: 0;">
                                <label for="blotterRefNo">Barangay Blotter Ref No. <span class="optional-label">Optional</span></label>
                                <input type="text" id="blotterRefNo" name="blotter_ref_no" placeholder="e.g. BLT-<?php echo date('Y'); ?>-000108" value="<?php echo htmlspecialchars($old['blotter_ref_no'] ?? ''); ?>">
                                <small class="field-hint">Record internal or physical blotter reference number if applicable (Clerk / desk entry).</small>
                                <div id="blotterJurisdictionNotice" class="field-hint" style="display:none; color:#b45309; font-weight:600; margin-top:5px; background:#fef3c7; padding:4px 8px; border-radius:4px; border:1px solid #fde68a;">
                                    ⚠️ Required for damages > ₱5,000 (Police / Court Jurisdiction — Issue Blotter Reference Only).
                                </div>
                            </div>
                            <?php endif; ?>

                            <!-- Real-time Duplicate Warning Banner -->
                            <div id="duplicateComplaintBanner" class="duplicate-warning-banner" style="display:none;">
                                <div class="duplicate-warning-header">
                                    <span<?= $rEnAttr('Potential Duplicate Complaint Detected') ?>><?= $rOut('Posibleng Kaparehong Reklamo ang Natagpuan', 'Potential Duplicate Complaint Detected') ?></span>
                                    <button type="button" class="btn-clear-evidence" id="dismissDuplicateBanner" style="background:none;border:none;cursor:pointer;font-size:1.1rem;color:#9a3412;">&times;</button>
                                </div>
                                <p style="margin:0;font-size:0.83rem;"<?= $rEnAttr('The system found active complaint record(s) involving the same complainant and respondent:') ?>><?= $rOut('Nakahanap ang system ng aktibong reklamo na may parehong nagsusumbong at inirereklamo:', 'The system found active complaint record(s) involving the same complainant and respondent:') ?></p>
                                <ul class="duplicate-warning-list" id="duplicateComplaintList"></ul>
                                <label style="display:flex;align-items:flex-start;gap:8px;margin-top:10px;font-size:0.8rem;color:#7c2d12;font-weight:600;">
                                    <input type="checkbox" name="duplicate_acknowledged" id="duplicateAcknowledged" value="1" style="margin-top:2px;">
                                    <span<?= $rEnAttr('I reviewed the possible duplicate record(s) and confirm that this filing should proceed.') ?>><?= $rOut('Nasuri ko ang posibleng kaparehong rekord at kinukumpirma kong dapat magpatuloy ang paghahain na ito.', 'I reviewed the possible duplicate record(s) and confirm that this filing should proceed.') ?></span>
                                </label>
                            </div>

                            <div class="agap-privacy-consent-box" style="margin-top:16px;padding:12px 14px;border:1px solid #cbd5e1;border-radius:10px;background:#f8fafc;">
                                <label style="display:flex;align-items:flex-start;gap:8px;font-size:0.84rem;color:#1e293b;cursor:pointer;">
                                    <input type="checkbox" name="privacy_notice_acknowledged" id="privacyNoticeAcknowledged" value="1" required style="margin-top:2px;">
                                    <span><strong>Data Privacy Notice (R.A. 10173 / NPC Circular 2023-06):</strong> The complainant has been informed of the Barangay Tumana Lupon privacy notice, lawful dispute-resolution processing grounds, authorized case access, and data subject rights prior to filing.</span>
                                </label>
                            </div>

                            <input type="hidden" name="jurisdiction_screened" id="jurisdictionScreened" value="1">
                        </section>
                        </div><!-- /#wizardPanel5 -->

                            <div id="staffIntakeRequirementsSummary" class="alert alert-warning" style="margin: 12px 24px 0; padding: 10px 14px; border-radius: 8px; background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; font-size: 0.84rem;" role="status" aria-live="polite" hidden></div>

                            <!-- Modern Wizard Footer (Matching Reference UI) -->
                            <div class="wizard-card-footer">
                                <div class="wizard-footer-left" style="display:flex;align-items:center;gap:8px;">
                                    <a href="<?= $isResidentPortal ? '../resident/dashboard.php' : ($isBpsoPortal ? 'bpso-validation-queue.php' : 'complaint-list.php') ?>" class="btn-wizard-prev" style="text-decoration:none;"<?= $rEnAttr('Cancel') ?>><?= $rOut('Kanselahin', 'Cancel') ?></a>
                                    <?php if (!$isResidentPortal): ?>
                                    <button type="submit" form="createComplaintForm" class="btn-wizard-draft" id="btnSaveComplaintDraft">
                                        Save as Draft
                                    </button>
                                    <?php endif; ?>
                                </div>
                                <div class="wizard-footer-right">
                                    <button type="button" class="btn-wizard-prev" id="btnPrevStep" style="display: none;"<?= $rEnAttr('← Previous Step') ?>>
                                        <?= $rOut('← Nakaraang Hakbang', '&larr; Previous Step') ?>
                                    </button>
                                    <button type="button" class="btn-wizard-next" id="btnNextStep"<?= $rEnAttr('Next Step →') ?>>
                                        <?= $rOut('Susunod na Hakbang →', 'Next Step &rarr;') ?>
                                    </button>
                                    <button type="submit" form="createComplaintForm" class="btn-wizard-submit" id="btnSubmitComplaint" style="display: none;"<?= $isResidentPortal ? $rEnAttr('Submit Concern →') : '' ?>>
                                        <?= $isFromPaanyaya ? 'File Complaint &amp; Proceed to Mediation &rarr;' : ($isResidentPortal ? 'Isumite ang Sumbong →' : ($isBpsoPortal ? 'Record Blotter &amp; Endorse to LISO &rarr;' : 'Submit &amp; Accept Complaint &rarr;')) ?>
                                    </button>
                                </div>
                            </div>
                        </div><!-- /.wizard-card-container -->
                    </div><!-- /.wizard-main-col -->
                </div><!-- /.wizard-layout-container -->

                </details>
                <?php else: ?>
                <!-- Canonical hidden fields for streamlined Resident submission -->
                <input type="hidden" name="filing_method" value="digital">
                <input type="hidden" name="concern_type" value="Complaint">
                <input type="hidden" name="category_id" id="categoryId" value="">
                <input type="hidden" name="other_category_specification" value="Pending Barangay LISO Classification">
                <input type="hidden" name="case_type" id="caseType" value="Civil">
                <input type="hidden" id="complaintTitle" name="complaint_title" value="<?= htmlspecialchars((string)($old['complaint_title'] ?? '')) ?>">
                <input type="hidden" name="is_time_unknown" id="isTimeUnknown" value="0">
                <input type="hidden" name="is_time_approximate" id="isTimeApproximate" value="0">
                <input type="hidden" id="incidentPurok" name="incident_purok" value="<?= htmlspecialchars((string)($old['incident_purok'] ?? 'Tumana')) ?>">
                <input type="hidden" id="incidentBarangay" name="incident_barangay" value="Tumana">
                <input type="hidden" id="incidentCity" name="incident_city" value="Marikina City">
                <input type="hidden" name="jurisdiction_screened" id="jurisdictionScreened" value="1">

                <?php
                $resCompAddress = trim((string)($old['complainant_address'] ?? '')) ?: 'Barangay Tumana, Marikina City';
                $resCompPurok = trim((string)($old['complainant_purok'] ?? ''));
                if ($resCompPurok === '' && preg_match('/\bPurok\s*([0-9]+[A-Za-z]?)\b/i', $resCompAddress, $purokMatch) === 1) {
                    $resCompPurok = 'Purok ' . strtoupper($purokMatch[1]);
                }
                if ($resCompPurok === '') {
                    $resCompPurok = 'Tumana';
                }
                $resCompAddress = trim((string)($old['complainant_address'] ?? '')) ?: 'Barangay Tumana, Marikina City';
                ?>
                <input type="hidden" id="complainantResidentId" name="complainant_resident_id" value="<?= htmlspecialchars((string)($old['complainant_resident_id'] ?? '')) ?>">
                <input type="hidden" id="complainantName" name="complainant_name" value="<?= htmlspecialchars((string)($old['complainant_name'] ?? '')) ?>">
                <input type="hidden" id="complainantFirstName" name="complainant_first_name" value="<?= htmlspecialchars((string)($old['complainant_first_name'] ?? '')) ?>">
                <input type="hidden" id="complainantMiddleName" name="complainant_middle_name" value="<?= htmlspecialchars((string)($old['complainant_middle_name'] ?? '')) ?>">
                <input type="hidden" id="complainantLastName" name="complainant_last_name" value="<?= htmlspecialchars((string)($old['complainant_last_name'] ?? '')) ?>">
                <input type="hidden" id="complainantSuffix" name="complainant_suffix" value="<?= htmlspecialchars((string)($old['complainant_suffix'] ?? '')) ?>">
                <input type="hidden" id="complainantBirthdate" name="complainant_birthdate" value="<?= htmlspecialchars((string)($old['complainant_birthdate'] ?? '')) ?>">
                <input type="hidden" id="complainantAge" name="complainant_age" value="<?= htmlspecialchars((string)($old['complainant_age'] ?? '')) ?>">
                <input type="hidden" id="complainantGender" name="complainant_gender" value="<?= htmlspecialchars((string)($old['complainant_gender'] ?? '')) ?>">
                <input type="hidden" id="complainantCivilStatus" name="complainant_civil_status" value="<?= htmlspecialchars((string)($old['complainant_civil_status'] ?? '')) ?>">
                <input type="hidden" id="complainantOccupation" name="complainant_occupation" value="<?= htmlspecialchars((string)($old['complainant_occupation'] ?? '')) ?>">
                <input type="hidden" id="complainantContactNo" name="complainant_contact_no" value="<?= htmlspecialchars((string)($old['complainant_contact_no'] ?? '')) ?>">
                <input type="hidden" id="complainantEmail" name="complainant_email" value="<?= htmlspecialchars((string)($old['complainant_email'] ?? '')) ?>">
                <input type="hidden" id="complainantPreferredContact" name="complainant_preferred_contact" value="<?= htmlspecialchars((string)($old['complainant_preferred_contact'] ?? 'SMS')) ?>">
                <input type="hidden" id="complainantPurok" name="complainant_purok" value="<?= htmlspecialchars($resCompPurok) ?>">
                <input type="hidden" id="complainantIsTenant" name="complainant_is_tenant" value="<?= htmlspecialchars((string)($old['complainant_is_tenant'] ?? '0')) ?>">
                <input type="hidden" id="complainantAddress" name="complainant_address" value="<?= htmlspecialchars($resCompAddress) ?>">
                <input type="hidden" id="complainantLatitude" name="complainant_latitude" value="<?= htmlspecialchars((string)($old['complainant_latitude'] ?? '')) ?>">
                <input type="hidden" id="complainantLongitude" name="complainant_longitude" value="<?= htmlspecialchars((string)($old['complainant_longitude'] ?? '')) ?>">
                <input type="hidden" id="complainantIsMinor" name="complainant_is_minor" value="<?= !empty($old['complainant_is_minor']) ? '1' : '0' ?>">
                <input type="hidden" id="complainantGuardianName" name="complainant_guardian_name" value="<?= htmlspecialchars((string)($old['complainant_guardian_name'] ?? '')) ?>">
                <input type="hidden" id="complainantGuardianRelationship" name="complainant_guardian_relationship" value="<?= htmlspecialchars((string)($old['complainant_guardian_relationship'] ?? '')) ?>">
                <input type="hidden" id="complainantGuardianContact" name="complainant_guardian_contact" value="<?= htmlspecialchars((string)($old['complainant_guardian_contact'] ?? '')) ?>">
                <input type="hidden" id="complainantGuardianAddress" name="complainant_guardian_address" value="<?= htmlspecialchars((string)($old['complainant_guardian_address'] ?? '')) ?>">

                <input type="hidden" id="respondentResidentId" name="respondent_resident_id" value="<?= htmlspecialchars((string)($old['respondent_resident_id'] ?? '')) ?>">
                <input type="hidden" id="respondentName" name="respondent_name" value="<?= htmlspecialchars((string)($old['respondent_name'] ?? '')) ?>">
                <input type="hidden" id="respondentFirstName" name="respondent_first_name" value="<?= htmlspecialchars((string)($old['respondent_first_name'] ?? '')) ?>">
                <input type="hidden" id="respondentMiddleName" name="respondent_middle_name" value="<?= htmlspecialchars((string)($old['respondent_middle_name'] ?? '')) ?>">
                <input type="hidden" id="respondentLastName" name="respondent_last_name" value="<?= htmlspecialchars((string)($old['respondent_last_name'] ?? '')) ?>">
                <input type="hidden" id="respondentSuffix" name="respondent_suffix" value="<?= htmlspecialchars((string)($old['respondent_suffix'] ?? '')) ?>">
                <input type="hidden" id="respondentBirthdate" name="respondent_birthdate" value="<?= htmlspecialchars((string)($old['respondent_birthdate'] ?? '')) ?>">
                <input type="hidden" id="respondentAge" name="respondent_age" value="<?= htmlspecialchars((string)($old['respondent_age'] ?? '')) ?>">
                <input type="hidden" id="respondentGender" name="respondent_gender" value="<?= htmlspecialchars((string)($old['respondent_gender'] ?? '')) ?>">
                <input type="hidden" id="respondentCivilStatus" name="respondent_civil_status" value="<?= htmlspecialchars((string)($old['respondent_civil_status'] ?? '')) ?>">
                <input type="hidden" id="respondentOccupation" name="respondent_occupation" value="<?= htmlspecialchars((string)($old['respondent_occupation'] ?? '')) ?>">
                <input type="hidden" id="respondentContactNo" name="respondent_contact_no" value="<?= htmlspecialchars((string)($old['respondent_contact_no'] ?? '')) ?>">
                <input type="hidden" id="respondentEmail" name="respondent_email" value="<?= htmlspecialchars((string)($old['respondent_email'] ?? '')) ?>">
                <input type="hidden" id="respondentPurok" name="respondent_purok" value="<?= htmlspecialchars((string)($old['respondent_purok'] ?? '')) ?>">
                <input type="hidden" id="respondentIsTenant" name="respondent_is_tenant" value="<?= htmlspecialchars((string)($old['respondent_is_tenant'] ?? '0')) ?>">
                <input type="hidden" id="respondentAddress" name="respondent_address" value="<?= htmlspecialchars((string)($old['respondent_address'] ?? '')) ?>">
                <input type="hidden" id="respondentLatitude" name="respondent_latitude" value="<?= htmlspecialchars((string)($old['respondent_latitude'] ?? '')) ?>">
                <input type="hidden" id="respondentLongitude" name="respondent_longitude" value="<?= htmlspecialchars((string)($old['respondent_longitude'] ?? '')) ?>">
                <input type="hidden" id="respondentIsMinor" name="respondent_is_minor" value="<?= !empty($old['respondent_is_minor']) ? '1' : '0' ?>">
                <input type="hidden" id="respondentGuardianName" name="respondent_guardian_name" value="<?= htmlspecialchars((string)($old['respondent_guardian_name'] ?? '')) ?>">
                <input type="hidden" id="respondentGuardianRelationship" name="respondent_guardian_relationship" value="<?= htmlspecialchars((string)($old['respondent_guardian_relationship'] ?? '')) ?>">
                <input type="hidden" id="respondentGuardianContact" name="respondent_guardian_contact" value="<?= htmlspecialchars((string)($old['respondent_guardian_contact'] ?? '')) ?>">
                <input type="hidden" id="respondentGuardianAddress" name="respondent_guardian_address" value="<?= htmlspecialchars((string)($old['respondent_guardian_address'] ?? '')) ?>">
                <input type="hidden" id="respContactUnknown" name="respondent_contact_unknown" value="<?= !empty($old['respondent_contact_unknown']) || !$old ? '1' : '0' ?>">
                <input type="hidden" id="respMiddleUnknown" name="respondent_middle_name_unknown" value="1">
                <input type="hidden" id="respBirthUnknown" name="respondent_birthdate_unknown" value="1">
                <div id="additionalPartiesHiddenContainer"></div>
                <?php endif; ?>

            </form>
        </div>

        <!-- Modal for KP Form 7 document preview -->
        <div id="kp7DocPreviewModal" class="modal-overlay" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.7); z-index:9999; align-items:center; justify-content:center; padding:20px;">
            <div class="modal-card" style="background:#fff; border-radius:12px; max-width:850px; width:100%; max-height:90vh; display:flex; flex-direction:column; overflow:hidden; box-shadow:0 20px 25px -5px rgba(0,0,0,0.3);">
                <div style="padding:14px 20px; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center;">
                    <strong style="font-size:1rem; color:#0f172a;">KP Form 7 Document Preview</strong>
                    <button type="button" id="btnCloseKp7PreviewModal" style="background:none; border:none; font-size:1.5rem; cursor:pointer; color:#64748b;">&times;</button>
                </div>
                <div id="kp7ModalBody" style="padding:20px; overflow-y:auto; flex:1; text-align:center; min-height:300px; display:flex; align-items:center; justify-content:center;">
                </div>
                <div style="padding:12px 20px; border-top:1px solid #e2e8f0; display:flex; justify-content:flex-end;">
                    <button type="button" class="btn-secondary btn-sm" id="btnCloseKp7PreviewModalBtn">Close</button>
                </div>
            </div>
        </div>

        <!-- Modal: Digital KP Form 7 Preview & Print -->
        <div id="kp7DigitalPreviewModal" class="modal-overlay" style="display:none; position:fixed; inset:0; background:rgba(15,23,42,0.75); z-index:99999; align-items:center; justify-content:center; padding:12px;">
            <div class="modal-card" style="background:#ffffff; border-radius:14px; max-width:1350px; width:96vw; height:calc(100vh - 24px); max-height:calc(100vh - 24px); display:flex; flex-direction:column; overflow:hidden; box-shadow:0 25px 50px -12px rgba(0,0,0,0.35);">
                <!-- Header -->
                <div style="padding:14px 24px; border-bottom:1px solid #e2e8f0; display:flex; justify-content:space-between; align-items:center; background:#ffffff; flex-shrink:0;">
                    <div style="display:flex; align-items:center; gap:12px;">
                        
                        <div>
                            <h2 style="font-size:1.15rem; margin:0; color:#0f172a; font-weight:700;">Pormularyo ng KP Blg. 7: Reklamo (KP Form No. 7 Preview)</h2>
                            <p style="font-size:0.78rem; color:#64748b; margin:2px 0 0;">Preview and print the official Katarungang Pambarangay complaint before final filing.</p>
                        </div>
                    </div>
                    <button type="button" id="btnCloseKp7DigitalPreviewModal" style="background:none; border:none; font-size:1.6rem; cursor:pointer; color:#64748b; line-height:1;" aria-label="Close modal">&times;</button>
                </div>

                <!-- Document Viewer Body -->
                <div style="flex:1 1 auto; overflow:hidden; background:#334155; display:flex; min-height:0; height:100%;">
                    <iframe id="kp7DigitalPreviewIframe" style="width:100%; height:100%; border:none; background:#334155;"></iframe>
                </div>

                <!-- Footer Actions -->
                <div style="padding:14px 24px; border-top:1px solid #e2e8f0; background:#f8fafc; display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
                    <div style="font-size:0.82rem; color:#64748b; display:flex; align-items:center; gap:6px;">
                        <span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:#16a34a;"></span>
                        <span>Barangay Tumana Official Katarungang Pambarangay Document</span>
                    </div>
                    <div style="display:flex; gap:10px; align-items:center;">
                        <button type="button" class="btn-secondary" id="btnEditComplaintFromModal" style="display:inline-flex; align-items:center; gap:6px;">
                            Edit Details
                        </button>
                        <button type="button" class="btn-secondary" id="btnPrintKp7Digital" style="display:inline-flex; align-items:center; gap:6px; font-weight:600;">
                            Print Form
                        </button>
                        <button type="button" class="btn-create" id="btnConfirmSubmitComplaint" style="display:inline-flex; align-items:center; gap:6px;">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
                            Confirm &amp; Submit Complaint
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Template for dynamic additional parties -->
                <!-- ADD / EDIT PERSON MODAL -->
        <div id="partyDetailsModal" class="party-modal-overlay" style="display:none;">
            <div class="party-modal-card">
                <!-- Modal Header -->
                <div class="party-modal-header">
                    <div class="party-modal-header-left">
                        <h3 id="partyModalTitle"<?= $rEnAttr('Add Person Details') ?>><?= $rOut('Magdagdag ng Detalye ng Tao', 'Add Person Details') ?></h3>
                        <p id="partyModalSubtitle"<?= $rEnAttr('Fill in personal and residence information') ?>><?= $rOut('Ilagay ang personal na impormasyon at detalye ng paninirahan', 'Fill in personal and residence information') ?></p>
                    </div>
                    <button type="button" class="party-modal-close" id="btnClosePartyModal" title="<?= $rOut('Isara', 'Close modal') ?>"<?= $rEnAttr('Close modal', 'data-en-title') ?>>&times;</button>
                </div>

                <!-- Modal Body -->
                <div class="party-modal-body">
                    <?php if (!$isResidentPortal): ?>
                    <!-- Quick-Fill from Directory Combobox -->
                    <div class="party-quickfill-bar" style="margin-bottom: 16px;">
                        <div class="quickfill-header">
                            <span class="quickfill-title">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
                                <span<?= $rEnAttr('Quick-Fill from Registered Directory') ?>><?= $rOut('Mabilisang Punan mula sa Nakarehistrong Talaan', 'Quick-Fill from Registered Directory') ?></span> <span class="optional-pill"<?= $rEnAttr('Optional') ?>><?= $rOut('Opsyonal', 'Optional') ?></span>
                            </span>
                            <button type="button" class="btn-clear-quickfill" id="modalClearQuickFill" style="display:none;"<?= $rEnAttr('Clear Selection') ?>><?= $rOut('Alisin ang Pinili', 'Clear Selection') ?></button>
                        </div>
                        <div class="party-search-combobox" id="modalPartySearchCombobox">
                            <div class="party-search-input-wrap">
                                <input type="text" id="modalPartySearchInput" class="party-search-input" placeholder="<?= $rOut('Mag-type ng pangalan o address upang awtomatikong mapunan...', 'Type resident name or address to auto-populate fields...') ?>"<?= $rEnAttr('Type resident name or address to auto-populate fields...', 'data-en-placeholder') ?> autocomplete="off">
                                <button type="button" class="party-search-clear" id="modalPartySearchClear" title="<?= $rOut('Alisin ang pinili', 'Clear selection') ?>"<?= $rEnAttr('Clear selection', 'data-en-title') ?> style="display:none;">&times;</button>
                            </div>
                            <input type="hidden" id="modalResidentId" value="">
                            <div class="party-search-dropdown" id="modalPartySearchDropdown" style="display:none;"></div>
                        </div>
                    </div>
                    <?php else: ?>
                    <input type="hidden" id="modalResidentId" value="">
                    <?php endif; ?>

                    <!-- In-Modal Validation Error Banner -->
                    <div id="modalPartyValidationError" class="party-validation-error-box" style="display:none;">
                        <div style="font-weight:700; margin-bottom:6px; display:flex; align-items:center; gap:6px;">
                            <span<?= $rEnAttr('⚠️ Please complete the required information before saving:') ?>>⚠️ Pakikumpleto ang mga kinakailangang impormasyon bago i-save:</span>
                        </div>
                        <ul id="modalPartyValidationList" style="margin:0; padding-left:20px; font-size:0.82rem; line-height:1.6;"></ul>
                    </div>

                    <!-- Personal Information Grid -->
                    <div class="party-section-heading">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg>
                        <span<?= $rEnAttr('Personal Information') ?>><?= $rOut('Personal na Impormasyon', 'Personal Information') ?></span>
                    </div>
                    <div class="party-fields-grid-4">
                        <div class="party-field-col">
                            <label for="modalFirstName"><?= $rText('Unang Pangalan', 'First Name') ?> <span class="required-mark">*</span></label>
                            <input type="text" id="modalFirstName" placeholder="<?= $rOut('hal. Juan', 'e.g. Juan') ?>"<?= $rEnAttr('e.g. Juan', 'data-en-placeholder') ?> maxlength="100">
                        </div>
                        <div class="party-field-col">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                <label for="modalMiddleName" style="margin-bottom:0;"><?= $rText('Gitnang Pangalan', 'Middle Name') ?></label>
                                <label class="unknown-check-inline" id="modalWrapMiddleUnknown" style="display:none; align-items:center; gap:5px; font-size:0.74rem; font-weight:500; color:#64748b; cursor:pointer; margin-bottom:0; user-select:none; white-space:nowrap;">
                                    <input type="checkbox" id="modalMiddleUnknown" style="width:14px; height:14px; min-height:14px; margin:0; padding:0; cursor:pointer; flex-shrink:0;"> <span<?= $rEnAttr('Unknown') ?>><?= $rOut('Hindi Alam', 'Unknown') ?></span>
                                </label>
                            </div>
                            <input type="text" id="modalMiddleName" placeholder="<?= $rOut('hal. Santos (Opsyonal)', 'e.g. Santos (Optional)') ?>"<?= $rEnAttr('e.g. Santos (Optional)', 'data-en-placeholder') ?> maxlength="100">
                        </div>
                        <div class="party-field-col">
                            <label for="modalLastName"><?= $rText('Apelyido', 'Last Name') ?> <span class="required-mark">*</span></label>
                            <input type="text" id="modalLastName" placeholder="<?= $rOut('hal. Dela Cruz', 'e.g. Dela Cruz') ?>"<?= $rEnAttr('e.g. Dela Cruz', 'data-en-placeholder') ?> maxlength="100">
                        </div>
                        <div class="party-field-col">
                            <label for="modalSuffix"><?= $rText('Suffix', 'Suffix') ?></label>
                            <input type="text" id="modalSuffix" placeholder="<?= $rOut('hal. Jr., III', 'e.g. Jr., III') ?>"<?= $rEnAttr('e.g. Jr., III', 'data-en-placeholder') ?> maxlength="20">
                        </div>
                    </div>

                    <!-- Demographics & Contact -->
                    <div class="party-fields-grid-4" style="margin-top: 10px;">
                        <div class="party-field-col">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                <label for="modalBirthdate" style="margin-bottom:0;"><?= $rText('Petsa ng Kapanganakan', 'Birthdate') ?></label>
                                <label class="unknown-check-inline" id="modalWrapBirthUnknown" style="display:none; align-items:center; gap:5px; font-size:0.74rem; font-weight:500; color:#64748b; cursor:pointer; margin-bottom:0; user-select:none; white-space:nowrap;">
                                    <input type="checkbox" id="modalBirthUnknown" style="width:14px; height:14px; min-height:14px; margin:0; padding:0; cursor:pointer; flex-shrink:0;"> <span<?= $rEnAttr('Unknown') ?>><?= $rOut('Hindi Alam', 'Unknown') ?></span>
                                </label>
                            </div>
                            <input type="date" id="modalBirthdate" min="1900-01-01" max="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <div class="party-field-col">
                            <label for="modalAge"><?= $rText('Edad', 'Age') ?></label>
                            <input type="number" id="modalAge" min="0" max="130" placeholder="<?= $rOut('hal. 35', 'e.g. 35') ?>"<?= $rEnAttr('e.g. 35', 'data-en-placeholder') ?>>
                        </div>
                        <div class="party-field-col">
                            <label for="modalGender"><?= $rText('Kasarian', 'Gender') ?></label>
                            <select id="modalGender">
                                <option value=""<?= $rEnAttr('Select...') ?>><?= $rOut('Pumili...', 'Select...') ?></option>
                                <option value="Male"<?= $rEnAttr('Male') ?>><?= $rOut('Lalaki', 'Male') ?></option>
                                <option value="Female"<?= $rEnAttr('Female') ?>><?= $rOut('Babae', 'Female') ?></option>
                                <option value="Other"<?= $rEnAttr('Other') ?>><?= $rOut('Iba pa', 'Other') ?></option>
                            </select>
                        </div>
                        <div class="party-field-col">
                            <label for="modalCivilStatus"><?= $rText('Katayuang Sibil', 'Civil Status') ?></label>
                            <select id="modalCivilStatus">
                                <option value=""<?= $rEnAttr('Select...') ?>><?= $rOut('Pumili...', 'Select...') ?></option>
                                <option value="Single"<?= $rEnAttr('Single') ?>><?= $rOut('Walang Asawa', 'Single') ?></option>
                                <option value="Married"<?= $rEnAttr('Married') ?>><?= $rOut('May Asawa', 'Married') ?></option>
                                <option value="Widowed"<?= $rEnAttr('Widowed') ?>><?= $rOut('Balo', 'Widowed') ?></option>
                                <option value="Separated"<?= $rEnAttr('Separated') ?>><?= $rOut('Hiwalay', 'Separated') ?></option>
                            </select>
                        </div>
                    </div>

                    <div class="party-fields-grid-2" style="margin-top: 10px;">
                        <div class="party-field-col">
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                <label for="modalContactNo" style="margin-bottom:0;"><?= $rText('Numero ng Telepono / CP', 'Contact Number') ?></label>
                                <label class="unknown-check-inline" id="modalWrapContactUnknown" style="display:none; align-items:center; gap:5px; font-size:0.74rem; font-weight:500; color:#64748b; cursor:pointer; margin-bottom:0; user-select:none; white-space:nowrap;">
                                    <input type="checkbox" id="modalContactUnknown" style="width:14px; height:14px; min-height:14px; margin:0; padding:0; cursor:pointer; flex-shrink:0;"> <span<?= $rEnAttr('Unknown') ?>><?= $rOut('Hindi Alam', 'Unknown') ?></span>
                                </label>
                            </div>
                            <input type="tel" id="modalContactNo" inputmode="tel" placeholder="<?= $rOut('hal. 0917 123 4567', 'e.g. 0917 123 4567') ?>"<?= $rEnAttr('e.g. 0917 123 4567', 'data-en-placeholder') ?> maxlength="20" data-validate="phone">
                        </div>
                        <div class="party-field-col">
                            <label for="modalEmail"><?= $rText('Email Address', 'Email Address') ?></label>
                            <input type="email" id="modalEmail" placeholder="<?= $rOut('hal. pangalan@example.com', 'e.g. name@example.com') ?>"<?= $rEnAttr('e.g. name@example.com', 'data-en-placeholder') ?> maxlength="150">
                        </div>
                    </div>

                    <!-- Residence & Address -->
                    <div class="party-section-heading" style="margin-top: 16px;">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"></path><polyline points="9 22 9 12 15 12 15 22"></polyline></svg>
                        <span<?= $rEnAttr('Residence Details') ?>><?= $rOut('Detalye ng Paninirahan', 'Residence Details') ?></span> <span class="required-mark">*</span>
                    </div>
                    <div class="party-fields-grid-2">
                        <div class="party-field-col">
                            <label for="modalPurok"><?= $rText('Purok / Lugar (Barangay Tumana)', 'Purok / Area (Barangay Tumana)') ?> <span class="required-mark">*</span></label>
                            <select id="modalPurok" required>
                                <option value=""<?= $rEnAttr('Select Purok...') ?>><?= $rOut('Pumili ng Purok...', 'Select Purok...') ?></option>
                                <optgroup label="<?= $rOut('Mga Numeradong Purok', 'Numbered Puroks') ?>"<?= $rEnAttr('Numbered Puroks', 'data-en-label') ?>>
                                    <option value="Purok 1">Purok 1</option>
                                    <option value="Purok 2">Purok 2</option>
                                    <option value="Purok 3">Purok 3</option>
                                    <option value="Purok 4">Purok 4</option>
                                    <option value="Purok 5">Purok 5</option>
                                    <option value="Purok 6">Purok 6</option>
                                    <option value="Purok 7">Purok 7</option>
                                    <option value="Purok 8">Purok 8</option>
                                </optgroup>
                                <optgroup label="<?= $rOut('Mga Purok / Compound ng Tumana', 'Tumana Puroks / Compounds') ?>"<?= $rEnAttr('Tumana Puroks / Compounds', 'data-en-label') ?>>
                                    <option value="Doña Petra">Doña Petra Compound</option>
                                    <option value="Bagong Farmers">Bagong Farmers</option>
                                    <option value="Bukang Liwayway">Bukang Liwayway</option>
                                    <option value="Libis Tumana">Libis Tumana</option>
                                    <option value="Bagong Purok">Sitio Bagong Purok</option>
                                    <option value="Palay">Palay Area</option>
                                    <option value="Mais">Mais Area</option>
                                    <option value="Singkamas">Singkamas Area</option>
                                </optgroup>
                                <option value="Non-Resident"<?= $rEnAttr('Non-Resident / Outside Tumana') ?>><?= $rOut('Hindi Residente / Labas ng Tumana', 'Non-Resident / Outside Tumana') ?></option>
                            </select>
                        </div>
                        <div class="party-field-col">
                            <label for="modalIsTenant"><?= $rText('Katayuan ng Paninirahan', 'Residency Status') ?> <span class="required-mark">*</span></label>
                            <select id="modalIsTenant" required>
                                <option value="0"<?= $rEnAttr('Resident (Permanent — Tumana)') ?>><?= $rOut('Residente (Permanente — Tumana)', 'Resident (Permanent — Tumana)') ?></option>
                                <option value="1"<?= $rEnAttr('Resident (Tenant / Renter — Tumana)') ?>><?= $rOut('Residente (Nangungupahan — Tumana)', 'Resident (Tenant / Renter — Tumana)') ?></option>
                                <option value="2"<?= $rEnAttr('Non-Resident (Outside Tumana)') ?>><?= $rOut('Hindi Residente (Labas ng Tumana)', 'Non-Resident (Outside Tumana)') ?></option>
                            </select>
                        </div>
                    </div>

                    <!-- Dynamic KP Law Sec. 409 Non-Resident Respondent Warning & Jurisdiction Confirmation -->
                    <div id="modalRespondentKpWarning" style="display: none; margin-top: 14px; background: #fffbeb; border: 1.5px solid #f59e0b; border-left: 5px solid #d97706; border-radius: 8px; padding: 14px 16px;">
                        <div style="display: flex; align-items: flex-start; gap: 10px;">
                            <span style="font-size: 1.4rem; line-height: 1; flex-shrink: 0;" aria-hidden="true">⚠️</span>
                            <div style="flex: 1;">
                                <div style="font-size: 0.88rem; font-weight: 700; color: #92400e; margin-bottom: 5px;">
                                    Babala alinsunod sa KP Law (Sec. 409):
                                </div>
                                <div id="modalRespondentKpWarningText" style="font-size: 0.82rem; color: #78350f; line-height: 1.5; margin-bottom: 10px;">
                                    Ang inirereklamo ay hindi residente ng Barangay Tumana. Ayon sa batas, ang reklamo ay dapat isampa sa Barangay kung saan nakatira ang Respondent <span id="modalRespondentLocalityText" style="font-weight: 700;"></span>, <strong>MALIBAN</strong> na lamang kung ang alitan ay tungkol sa <strong>Lupa/Paupahan sa Tumana (Sec. 409c)</strong> o naganap sa <strong>Lugar ng Trabaho/Paaralan sa Tumana (Sec. 409d)</strong>.
                                </div>
                                <div style="background: #fef3c7; border: 1px solid #fde68a; border-radius: 6px; padding: 10px 12px;">
                                    <label style="display: flex; align-items: flex-start; gap: 8px; cursor: pointer; margin: 0; font-size: 0.84rem; font-weight: 600; color: #92400e;">
                                        <input type="checkbox" id="modalRespondentKpExceptionCheck" style="margin-top: 2px; width: 16px; height: 16px; accent-color: #d97706;">
                                        <span>Ang alitan ay naganap sa Ari-arian / Workplace sa loob ng Tumana</span>
                                    </label>
                                </div>
                                <div id="modalRespondentKpBlockedMsg" style="display: none; margin-top: 8px; font-size: 0.8rem; font-weight: 700; color: #b91c1c; background: #fee2e2; border: 1px solid #fecaca; border-radius: 4px; padding: 8px 10px; line-height: 1.4;">
                                    ⛔ Hinarang ang pag-save: Kung hindi iche-check ang kumpirmasyon ng eksepsiyon (Sec. 409c/d), hindi maaaring tanggapin ang reklamo laban sa non-resident sa Barangay Tumana. Mangyaring payuhan ang complainant na lumipat at isampa ang reklamo sa barangay kung saan nakatira ang respondent.
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="party-field-col" style="margin-top: 10px;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 4px;">
                            <label for="modalAddress" style="margin-bottom: 0;"><?= $rText('Kumpletong Address sa Kalye', 'Complete Street Address') ?> <span class="required-mark">*</span></label>
                            <button type="button" class="btn-secondary btn-sm" id="btnPinPartyAddress" style="padding: 2px 8px; font-size: 0.72rem; border-radius: 4px; display: inline-flex; align-items: center; gap: 4px;" title="<?= $rOut('Hanapin at ituro ang pin sa mapa', 'Find and drop pin on map') ?>"<?= $rEnAttr('Find and drop pin on map', 'data-en-title') ?>>
                                <span<?= $rEnAttr('Pin on Map') ?>><?= $rOut('Ituro sa Mapa', 'Pin on Map') ?></span>
                            </button>
                        </div>
                        <input type="text" id="modalAddress" required placeholder="<?= $rOut('Numero ng bahay, Pangalan ng kalye, Purok/Compound, Barangay Tumana', 'House #, Street name, Purok/Compound, Barangay Tumana') ?>"<?= $rEnAttr('House #, Street name, Purok/Compound, Barangay Tumana', 'data-en-placeholder') ?>>
                        <input type="hidden" id="modalLatitude" value="">
                        <input type="hidden" id="modalLongitude" value="">
                    </div>

                    <!-- Interactive Address Pinning Map -->
                    <div class="party-map-pinbox" style="margin-top: 12px; background: #f8fafc; border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 12px; overflow: hidden;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                            <span style="font-size: 0.82rem; font-weight: 700; color: #1e293b; display: flex; align-items: center; gap: 6px;">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#e11d48" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
                                <span<?= $rEnAttr('Pin Residence Location on Map') ?>><?= $rOut('Ituro ang Lokasyon ng Tirahan sa Mapa', 'Pin Residence Location on Map') ?></span>
                            </span>
                            <div style="display: flex; gap: 6px;">
                                <button type="button" class="btn-secondary btn-sm" id="btnRecenterPartyMap" style="padding: 3px 8px; font-size: 0.72rem; border-radius: 4px;"<?= $rEnAttr('Recenter Tumana') ?>><?= $rOut('Igitna sa Tumana', 'Recenter Tumana') ?></button>
                                <button type="button" class="btn-secondary btn-sm" id="btnClearPartyMap" style="padding: 3px 8px; font-size: 0.72rem; border-radius: 4px;"<?= $rEnAttr('Clear Pin') ?>><?= $rOut('Alisin ang Pin', 'Clear Pin') ?></button>
                            </div>
                        </div>
                        <div id="modalPartyAddressMap" style="height: 200px; width: 100%; border-radius: 6px; border: 1px solid #cbd5e1; background: #e2e8f0; position: relative;"></div>
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 6px; font-size: 0.75rem; color: #64748b;">
                            <span id="modalPartyMapStatus"<?= $rEnAttr('Click on map or drag pin to auto-fill complete street address with house number.') ?>><?= $rOut('I-click ang mapa o i-drag ang pin upang awtomatikong mapunan ang kumpletong address kasama ang numero ng bahay.', 'Click on map or drag pin to auto-fill complete street address with house number.') ?></span>
                            <span id="modalPartyMapCoords" style="font-family: monospace; font-size: 0.72rem; color: #0284c7;"></span>
                        </div>
                    </div>

                    <!-- Minor & Legal Guardian Section -->
                    <input type="hidden" id="modalIsMinor" value="0">

                    <div id="modalGuardianSection" class="conditional-party-details guardian-box" style="display:none; margin-top:16px;">
                        <div class="guardian-box-title" style="font-size:0.84rem; font-weight:700; color:#0369a1; margin-bottom:10px; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:6px;">
                            <span<?= $rEnAttr('Legal Guardian / Representative Details') ?>><?= $rOut('Detalye ng Legal Guardian / Kinatawan', 'Legal Guardian / Representative Details') ?></span>
                            <span style="background:#e0f2fe; color:#0369a1; font-size:0.75rem; font-weight:600; padding:2px 8px; border-radius:9999px;"<?= $rEnAttr('Person is a Minor (< 18 years old)') ?>><?= $rOut('Ang tao ay Menor de Edad (< 18 taong gulang)', 'Person is a Minor (&lt; 18 years old)') ?></span>
                        </div>
                            <div class="party-fields-grid-2">
                                <div class="party-field-col">
                                    <label for="modalGuardianName"><?= $rText('Buong Pangalan ng Guardian', 'Guardian Full Name') ?> <span class="required-mark" id="modalGuardianReqName">*</span></label>
                                    <input type="text" id="modalGuardianName" placeholder="<?= $rOut('Buong pangalan ng magulang o legal guardian', 'Full name of parent or legal guardian') ?>"<?= $rEnAttr('Full name of parent or legal guardian', 'data-en-placeholder') ?>>
                                </div>
                                <div class="party-field-col">
                                    <label for="modalGuardianRelationship"><?= $rText('Relasyon sa Menor de Edad', 'Relationship to Minor') ?> <span class="required-mark" id="modalGuardianReqRel">*</span></label>
                                    <input type="text" id="modalGuardianRelationship" placeholder="<?= $rOut('hal. Ina, Ama, Legal Guardian', 'e.g. Mother, Father, Legal Guardian') ?>"<?= $rEnAttr('e.g. Mother, Father, Legal Guardian', 'data-en-placeholder') ?>>
                                </div>
                            </div>
                            <div class="party-fields-grid-2" style="margin-top:8px;">
                                <div class="party-field-col">
                                    <label for="modalGuardianContact"><?= $rText('Numero ng Telepono ng Guardian', 'Guardian Contact Number') ?></label>
                                    <input type="tel" id="modalGuardianContact" inputmode="tel" placeholder="<?= $rOut('hal. 0917 123 4567', 'e.g. 0917 123 4567') ?>"<?= $rEnAttr('e.g. 0917 123 4567', 'data-en-placeholder') ?> maxlength="20" data-validate="phone">
                                </div>
                                <div class="party-field-col">
                                    <label for="modalGuardianAddress"><?= $rText('Address ng Guardian', 'Guardian Address') ?></label>
                                    <input type="text" id="modalGuardianAddress" placeholder="<?= $rOut('Address kung iba sa tirahan ng menor de edad', 'Address if different from person') ?>"<?= $rEnAttr('Address if different from person', 'data-en-placeholder') ?>>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Modal Footer -->
                    <div class="party-modal-footer">
                        <button type="button" class="btn-secondary" id="btnCancelPartyModal"<?= $rEnAttr('Cancel') ?>><?= $rOut('Kanselahin', 'Cancel') ?></button>
                        <button type="button" class="btn-create" id="btnSavePartyModal"<?= $rEnAttr('Save & Apply Details') ?>><?= $rOut('I-save at Ilapat ang Detalye', 'Save &amp; Apply Details') ?></button>
                    </div>
                </div>
            </div>

        <template id="residentOptionsTemplate">
            <?php echo $renderResidentOptions(null); ?>
        </template>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script src="../../assets/js/complaints.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/complaints.js'); ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const DEFAULT_MAP_LAT = <?php echo json_encode($defaultMapLat); ?>;
    const DEFAULT_MAP_LNG = <?php echo json_encode($defaultMapLng); ?>;
    const DEFAULT_MAP_ZOOM = <?php echo json_encode($defaultMapZoom); ?>;
    const IS_RESIDENT_PORTAL = <?php echo json_encode($isResidentPortal); ?>;
    const isTlLang = () => {
        if (typeof window.getAppLanguage === 'function') {
            return window.getAppLanguage() === 'tl';
        }
        const attr = document.documentElement.getAttribute('data-agap-lang');
        return attr ? attr === 'tl' : IS_RESIDENT_PORTAL;
    };
    const tr = (tl, en) => (isTlLang() ? tl : en);

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>'"]/g, character => ({
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            "'": '&#39;',
            '"': '&quot;'
        }[character] || character));
    }

    // Expose registered residents data for combobox components
    window.AGAP_RESIDENTS = <?php echo json_encode($residentsJsonData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
    window.MARIKINA_LOGO_B64 = <?php echo json_encode($marikinaLogoB64); ?>;
    window.TUMANA_LOGO_B64 = <?php echo json_encode($tumanaLogoB64); ?>;

    const filipinoMonths = [
        'Enero', 'Pebrero', 'Marso', 'Abril', 'Mayo', 'Hunyo',
        'Hulyo', 'Agosto', 'Setyembre', 'Oktubre', 'Nobyembre', 'Disyembre'
    ];

    function partyLinesForKp7(list, defaultFirst, defaultLast, fallback = '________________________') {
        let parties = (list && list.length > 0) ? list : [];
        if (parties.length === 0 && (defaultFirst || defaultLast)) {
            parties = [{ first_name: defaultFirst, last_name: defaultLast }];
        }
        if (parties.length === 0) {
            return '<div style="border-bottom: 1px solid #1e293b; min-height: 4mm; margin-bottom: 5px;">&nbsp;</div>' +
                   '<div style="border-bottom: 1px solid #1e293b; min-height: 4mm; margin-bottom: 5px;">&nbsp;</div>' +
                   '<div style="border-bottom: 1px solid #1e293b; min-height: 4mm; margin-bottom: 5px;">&nbsp;</div>';
        }
        return parties.map(p => {
            const cleanLast = (p.last_name && String(p.last_name).trim() !== '-') ? p.last_name : '';
            const nameParts = [p.first_name, p.middle_name, cleanLast, p.suffix].filter(Boolean).map(s => String(s).trim()).filter(Boolean);
            const full = nameParts.join(' ');
            let line = `<strong>${escapeHtml(full || fallback)}</strong>`;
            if (p.is_minor && p.guardian_name) {
                line += ` <span style="font-size: 8pt; font-weight: normal; color: #475569;">(Kinatawan: ${escapeHtml(p.guardian_name)}${p.guardian_relationship ? ' — ' + escapeHtml(p.guardian_relationship) : ''})</span>`;
            }
            const addr = p.address || p.purok || '';
            if (addr) {
                line += `<div style="font-size: 8pt; font-weight: normal; color: #475569; margin-top: 0.5mm;">${escapeHtml(addr)}</div>`;
            }
            return `<div style="border-bottom: 1px solid #1e293b; padding-bottom: 1.5px; margin-bottom: 3.5px;">${line}</div>`;
        }).join('');
    }

    function partyNamesList(list, defaultFirst, defaultLast, fallback = '________________________') {
        let parties = (list && list.length > 0) ? list : [];
        if (parties.length === 0 && (defaultFirst || defaultLast)) {
            parties = [{ first_name: defaultFirst, last_name: defaultLast }];
        }
        const names = parties.map(p => {
            const cleanLast = (p.last_name && String(p.last_name).trim() !== '-') ? p.last_name : '';
            return [p.first_name, p.middle_name, cleanLast, p.suffix].filter(Boolean).map(s => String(s).trim()).filter(Boolean).join(' ');
        }).filter(Boolean);
        return names.length > 0 ? names.join(', ') : fallback;
    }

    function partySignatureList(list, defaultFirst, defaultLast, fallback = '___________________________') {
        let parties = (list && list.length > 0) ? list : [];
        if (parties.length === 0 && (defaultFirst || defaultLast)) {
            parties = [{ first_name: defaultFirst, last_name: defaultLast }];
        }
        const names = parties.map(p => {
            const cleanLast = (p.last_name && String(p.last_name).trim() !== '-') ? p.last_name : '';
            return [p.first_name, p.middle_name, cleanLast, p.suffix].filter(Boolean).map(s => String(s).trim()).filter(Boolean).join(' ');
        }).filter(Boolean);
        return names.length > 0 ? names.join(' / ') : fallback;
    }

    function generateKp7DocumentHtml(d) {
        const tumanaLogo = window.TUMANA_LOGO_B64 || '';
        const marikinaLogo = window.MARIKINA_LOGO_B64 || '';

        return `<!DOCTYPE html>
<html lang="tl">
<head>
    <meta charset="UTF-8">
    <title>Pormularyo ng KP Blg. 7 - Reklamo</title>
    <style>
        @page {
            size: 8.5in 14in;
            margin: 0;
        }
        * { box-sizing: border-box; }
        html, body {
            margin: 0;
            padding: 0;
            background: #475569;
            font-family: "DejaVu Sans", Arial, sans-serif;
            color: #0f172a;
            line-height: 1.4;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .preview-canvas {
            display: flex;
            justify-content: center;
            align-items: flex-start;
            padding: 24px 16px;
            min-height: 100vh;
            background: #475569;
            box-sizing: border-box;
        }
        .page-sheet {
            background: #ffffff;
            width: 8.5in;
            min-height: 14in;
            padding: 16mm 20mm 20mm 20mm;
            box-sizing: border-box;
            box-shadow: 0 14px 40px rgba(0, 0, 0, 0.45), 0 2px 6px rgba(0, 0, 0, 0.2);
            border-radius: 3px;
            margin: 0 auto;
        }
        @media print {
            html, body {
                background: #ffffff !important;
                margin: 0 !important;
                padding: 0 !important;
                width: 8.5in !important;
            }
            .preview-canvas {
                padding: 0 !important;
                margin: 0 !important;
                background: #ffffff !important;
                display: block !important;
            }
            .page-sheet {
                width: 8.5in !important;
                min-height: 14in !important;
                margin: 0 !important;
                padding: 15mm 20mm 15mm 20mm !important;
                box-shadow: none !important;
                border-radius: 0 !important;
                border: none !important;
                page-break-after: avoid;
                page-break-inside: avoid;
            }
        }
        .form-top-code { font-size: 10pt; font-weight: bold; margin-bottom: 2mm; text-align: left; }
        .header-table { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
        .header-table td { vertical-align: middle; }
        .header-logo-left { width: 95px; text-align: left; }
        .header-logo-right { width: 95px; text-align: right; }
        .header-logo-img { width: 88px; height: 88px; object-fit: contain; }
        .header-center-text { text-align: center; font-size: 9.5pt; line-height: 1.25; }
        .header-center-text .title-bold { font-weight: bold; font-size: 10pt; }
        .header-center-text .office-bold { font-weight: bold; font-size: 10.5pt; letter-spacing: 0.3px; }
        .case-table { width: 100%; border-collapse: collapse; margin: 3mm 0 4mm; }
        .case-table td { vertical-align: top; }
        .parties-col { width: 52%; }
        .meta-col { width: 48%; padding-left: 6mm; }
        .party-role-tag { font-size: 9pt; color: #1e293b; margin-top: 1mm; margin-bottom: 2mm; }
        .versus-tag { font-size: 9pt; margin: 2mm 0; }
        .doc-title-block { text-align: center; margin: 3mm 0 4mm; }
        .doc-title-block h2 { font-size: 13pt; font-weight: bold; margin: 0; letter-spacing: 0.5px; }
        .doc-title-block .subtitle { font-size: 10.5pt; font-weight: bold; margin-top: 1px; }
        .narrative-block { margin: 2.5mm 0 3.5mm; text-align: justify; line-height: 1.45; }
        .narrative-block p { margin: 0 0 2.5mm 0; }
        .narrative-indent { text-indent: 10mm; }
        .date-statement { margin: 6mm 0 6mm 10mm; font-size: 10pt; line-height: 1.5; }
        .sig-table { width: 100%; border-collapse: collapse; margin-top: 4mm; }
        .sig-comp-name { font-weight: bold; font-size: 10pt; text-transform: uppercase; margin-bottom: 1.5mm; }
        .sig-comp-line { border-bottom: 1.5px solid #0f172a; width: 92%; margin: 0 auto; }
        .sig-capt-line { border-top: 1.5px solid #0f172a; width: 92%; margin: 0 auto; padding-top: 1.5mm; font-weight: bold; font-size: 10pt; text-transform: uppercase; }
        .sig-title { font-size: 9pt; margin-top: 1.5mm; color: #1e293b; }
    </style>
</head>
<body>
    <div class="preview-canvas">
        <div class="page-sheet">
            <div class="form-top-code">Pormularyo ng KP Blg. 7</div>

            <table class="header-table">
                <tr>
                    <td class="header-logo-left">
                        ${tumanaLogo ? '<img src="' + tumanaLogo + '" class="header-logo-img" alt="Barangay Tumana">' : ''}
                    </td>
                    <td class="header-center-text">
                        <div>Republika ng Pilipinas</div>
                        <div>Lalawigan ng NCR</div>
                        <div>Lungsod ng Marikina</div>
                        <div>Barangay Tumana</div>
                        <div style="font-size: 8.5pt;">Telephone Nos. 8-238-4208</div>
                        <div style="font-size: 8.5pt;">EMAIL ADDRESS: barangaytumana2023@gmail.com</div>
                        <div class="title-bold" style="margin-top: 1.5mm;">TANGGAPAN NG PUNONG BARANGAY</div>
                        <div class="office-bold">TANGGAPAN NG LUPONG TAGAPAMAYAPA</div>
                    </td>
                    <td class="header-logo-right">
                        ${marikinaLogo ? '<img src="' + marikinaLogo + '" class="header-logo-img" alt="Lungsod ng Marikina">' : ''}
                    </td>
                </tr>
            </table>

            <table class="case-table">
                <tr>
                    <td class="parties-col">
                        <div>${d.complainantsHtml}</div>
                        <div class="party-role-tag">(Mga) Nagrereklamo</div>
                        <div class="versus-tag">-laban kay/kina</div>
                        <div>${d.respondentsHtml}</div>
                        <div class="party-role-tag">(Mga) Inirereklamo</div>
                    </td>
                    <td class="meta-col">
                        <div style="margin-bottom: 3.5mm; font-size: 9.5pt;">
                            Usapin ng Barangay Blg. <strong>${d.caseNumber}</strong>
                        </div>
                        <div style="font-size: 9.5pt;">
                            Para sa: <strong>${d.title}</strong>${d.category ? '<br><span style="font-size: 8.5pt; color: #475569;">Kategorya: ' + d.category + '</span>' : ''}
                        </div>
                    </td>
                </tr>
            </table>

            <div class="doc-title-block">
                <h2>REKLAMO</h2>
                <div class="subtitle">(Complaint)</div>
            </div>

            <div class="narrative-block">
                <p>AKO/KAMI ay nagrereklamo laban sa mga taong pinangalanan sa itaas dahil sa paglabag sa aking/aming karapatan at interes sa mga sumusunod:</p>
                
                <p class="narrative-indent">
                    Personal na nagtungo sa tanggapan sa Barangay si <strong>${d.compNamesStr}</strong> upang ireklamo si <strong>${d.respNamesStr}</strong> sa kadahilanang ${d.narrative ? escapeHtml(d.narrative).replace(/\n/g, '<br>') : 'kami ay may kasunduan na ngunit hindi niya ito natupad.'}
                </p>
                ${d.additional ? '<p class="narrative-indent" style="font-size: 9.5pt; color: #1e293b;"><strong>Karagdagang Salaysay:</strong> ' + escapeHtml(d.additional).replace(/\n/g, '<br>') + '</p>' : ''}
                ${(d.incidentDateStr || d.location) ? `
                <div style="margin-top: 2.5mm; padding: 2mm 3mm; background: #f8fafc; border-left: 2px solid #cbd5e1; font-size: 9pt; color: #334155;">
                    ${d.incidentDateStr ? '<div><strong>Petsa at Oras ng Pangyayari:</strong> ' + d.incidentDateStr + (d.incidentTimeStr ? ' ' + d.incidentTimeStr : '') + '</div>' : ''}
                    ${d.location ? '<div><strong>Lugar ng Pangyayari:</strong> ' + d.location + '</div>' : ''}
                </div>` : ''}

                <p style="margin-top: 3.5mm;">DAHIL DITO, AKO/KAMI ay nakikiusap na ang mga sumusunod na lunas ay ipagkaloob sa akin/amin nang naaayon sa batas at/sa katarungan.</p>
                
                ${d.relief ? '<div class="narrative-indent" style="margin-top: 1.5mm; font-style: italic;">' + escapeHtml(d.relief).replace(/\n/g, '<br>') + '</div>' : ''}
            </div>

            <div class="date-statement">
                <div>Ginawa ngayong ika- <strong>${d.curDay}</strong> ng <strong>${d.curMonth}</strong>, <strong>${d.curYear}</strong>.</div>
                <div style="margin-top: 3.5mm;">Tinanggap ngayong ika- <strong>${d.curDay}</strong> ng <strong>${d.curMonth}</strong>, <strong>${d.curYear}</strong>.</div>
            </div>

            <table class="sig-table">
                <tr>
                    <td style="width: 48%; vertical-align: top; text-align: center;">
                        <div class="sig-comp-name">${d.signatureCompName}</div>
                        <div class="sig-comp-line"></div>
                        <div class="sig-title">(Mga) Nagrereklamo</div>
                    </td>
                    <td style="width: 4%;"></td>
                    <td style="width: 48%;"></td>
                </tr>
                <tr>
                    <td style="width: 48%;"></td>
                    <td style="width: 4%;"></td>
                    <td style="width: 48%; vertical-align: top; text-align: center; padding-top: 14mm;">
                        <div class="sig-capt-line">${d.captainName}</div>
                        <div class="sig-title">Punong Barangay / Tagapangulo ng Lupon</div>
                    </td>
                </tr>
            </table>
        </div>
    </div>
</body>
</html>`;
    }

    window.isKp7Confirmed = false;

    window.openKp7DigitalPreviewModal = function() {
        const compFirst = document.getElementById('complainantFirstName')?.value?.trim();
        const compLast = document.getElementById('complainantLastName')?.value?.trim();
        const respFirst = document.getElementById('respondentFirstName')?.value?.trim();
        const respLast = document.getElementById('respondentLastName')?.value?.trim();

        const catSelect = document.getElementById('categoryId');
        const categoryName = (catSelect && catSelect.options && catSelect.selectedIndex > 0) ? catSelect.options[catSelect.selectedIndex].text : '';
        const otherCategorySpecVal = document.getElementById('otherCategorySpecification')?.value?.trim();
        const effectiveCategoryDisplay = (otherCategorySpecVal && (categoryName.includes('Others') || categoryName.includes('Iba pa')))
            ? `Iba pa: ${otherCategorySpecVal}`
            : categoryName;
        const titleVal = document.getElementById('title')?.value?.trim() || 'Dispute';

        let incidentDateStr = '';
        let incidentTimeStr = '';
        const incDtVal = document.getElementById('incidentDateTime')?.value;
        if (incDtVal) {
            const incDate = new Date(incDtVal);
            if (!isNaN(incDate.getTime())) {
                incidentDateStr = 'ika-' + incDate.getDate() + ' ng ' + filipinoMonths[incDate.getMonth()] + ', ' + incDate.getFullYear();
                const isUnknown = document.getElementById('incidentTimeUnknown')?.checked;
                const isApprox = document.getElementById('incidentTimeApproximate')?.checked;
                if (isUnknown) {
                    incidentTimeStr = '(Hindi tiyak ang oras)';
                } else {
                    let hours = incDate.getHours();
                    const minutes = String(incDate.getMinutes()).padStart(2, '0');
                    const ampm = hours >= 12 ? 'PM' : 'AM';
                    hours = hours % 12 || 12;
                    incidentTimeStr = 'sa ganap na ika-' + hours + ':' + minutes + ' ' + ampm + (isApprox ? ' (tinatayang oras)' : '');
                }
            }
        }

        const addressVal = document.getElementById('incidentAddress')?.value?.trim() || '';
        const landmarkVal = document.getElementById('incidentLandmark')?.value?.trim() || '';
        let locationFull = addressVal;
        if (landmarkVal) {
            locationFull += (locationFull ? ' ' : '') + `(Malapit sa: ${landmarkVal})`;
        }

        const narrativeVal = document.getElementById('narrative')?.value?.trim() || '';
        const additionalVal = '';
        const reliefVal = document.getElementById('prayerForRelief')?.value?.trim() || '';

        const now = new Date();
        const curDay = now.getDate();
        const curMonth = filipinoMonths[now.getMonth()];
        const curYear = now.getFullYear();
        const docketNum = String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0') + '-' + now.getFullYear();

        const htmlData = {
            complainantsHtml: partyLinesForKp7(complainantsList, compFirst, compLast),
            respondentsHtml: partyLinesForKp7(respondentsList, respFirst, respLast),
            compNamesStr: escapeHtml(partyNamesList(complainantsList, compFirst, compLast)),
            respNamesStr: escapeHtml(partyNamesList(respondentsList, respFirst, respLast)),
            signatureCompName: escapeHtml(partySignatureList(complainantsList, compFirst, compLast)),
            caseNumber: docketNum,
            title: escapeHtml(titleVal),
            category: escapeHtml(effectiveCategoryDisplay),
            narrative: narrativeVal,
            additional: additionalVal,
            relief: reliefVal,
            incidentDateStr: incidentDateStr,
            incidentTimeStr: incidentTimeStr,
            location: escapeHtml(locationFull),
            curDay: curDay,
            curMonth: curMonth,
            curYear: curYear,
            captainName: 'HON. AKIKO LYNNE CENTENO'
        };

        const kp7Html = generateKp7DocumentHtml(htmlData);
        const iframe = document.getElementById('kp7DigitalPreviewIframe');
        if (iframe) {
            iframe.srcdoc = kp7Html;
        }

        const modal = document.getElementById('kp7DigitalPreviewModal');
        if (modal) {
            modal.style.display = 'flex';
        }
    };

    // Digital KP7 Preview Modal Actions
    document.getElementById('btnPrintKp7Digital')?.addEventListener('click', function() {
        const iframe = document.getElementById('kp7DigitalPreviewIframe');
        if (iframe && iframe.contentWindow) {
            iframe.contentWindow.focus();
            iframe.contentWindow.print();
        }
    });

    document.getElementById('btnCloseKp7DigitalPreviewModal')?.addEventListener('click', function() {
        const modal = document.getElementById('kp7DigitalPreviewModal');
        if (modal) modal.style.display = 'none';
    });

    document.getElementById('btnEditComplaintFromModal')?.addEventListener('click', function() {
        const modal = document.getElementById('kp7DigitalPreviewModal');
        if (modal) modal.style.display = 'none';
    });

    document.getElementById('btnConfirmSubmitComplaint')?.addEventListener('click', function() {
        this.disabled = true;
        this.textContent = 'Submitting Complaint...';
        window.isKp7Confirmed = true;
        const form = document.getElementById('createComplaintForm');
        if (form) {
            form.submit();
        }
    });

    // Dynamic "Others (Please Specify)" and Typeable / Dual Category Handlers
    const categorySelectEl = document.getElementById('categoryId');
    const primaryCategoryInputEl = document.getElementById('primaryCategoryInput');
    const otherCategoryWrapperEl = document.getElementById('otherCategoryWrapper');
    const otherCategoryInputEl = document.getElementById('otherCategorySpecification');
    const btnAddSecondCategory = document.getElementById('btnAddSecondCategory');
    const btnRemoveSecondCategory = document.getElementById('btnRemoveSecondCategory');
    const secondCategoryContainer = document.getElementById('secondCategoryContainer');
    const secondaryCategoryInputEl = document.getElementById('secondaryCategoryInput');
    const secondaryCategoryIdEl = document.getElementById('secondaryCategoryId');
    const secondaryOtherSpecificationEl = document.getElementById('secondaryOtherSpecification');
    const complaintTitleInputEl = document.getElementById('complaintTitle');

    // Build category map: name -> id, and id -> default_case_type
    const categoriesMap = {};
    const categoryCaseTypeMap = {};
    let othersCategoryId = '51';
    if (categorySelectEl && categorySelectEl.options) {
        for (let i = 0; i < categorySelectEl.options.length; i++) {
            const opt = categorySelectEl.options[i];
            if (opt.value) {
                categoriesMap[opt.text.trim().toLowerCase()] = opt.value;
                categoryCaseTypeMap[opt.value] = opt.dataset.caseType || 'Civil';
                if (opt.dataset.isOther === '1' || /\b(others|iba pa)\b/i.test(opt.text)) {
                    othersCategoryId = opt.value;
                }
            }
        }
    }

    const caseTypeSelectEl = document.getElementById('caseType');
    const caseTypeAutoHintEl = document.getElementById('caseTypeAutoHint');

    caseTypeSelectEl?.addEventListener('change', () => {
        window.AgapCategoryClassification?.syncSegmentedGroupForSelect(caseTypeSelectEl);
    });

    window.addEventListener('pageshow', () => {
        if (categorySelectEl && primaryCategoryInputEl) {
            const selOpt = categorySelectEl.options[categorySelectEl.selectedIndex];
            if (selOpt && selOpt.value) {
                const optText = (selOpt.text || '').trim();
                const spec = (otherCategoryInputEl?.value || '').trim();
                primaryCategoryInputEl.value = (selOpt.dataset.isOther === '1' && spec) ? spec : optText;
            }
        }
        if (caseTypeSelectEl) {
            window.AgapCategoryClassification?.syncSegmentedGroupForSelect(caseTypeSelectEl);
        }
        syncOtherCategoryVisibility();
    });

    function autoSyncCaseTypeFromCategories() {
        if (IS_RESIDENT_PORTAL || !caseTypeSelectEl) return;
        const pId = categorySelectEl?.value || '';
        const sId = secondaryCategoryIdEl?.value || '';
        const pCustom = primaryCategoryInputEl?.value?.trim() || '';
        const sCustom = secondaryCategoryInputEl?.value?.trim() || '';
        let resolved = null;
        if (pId && pId !== othersCategoryId && categoryCaseTypeMap[pId]) {
            resolved = categoryCaseTypeMap[pId];
        } else if (pCustom !== '' && pId === othersCategoryId) {
            resolved = window.AgapCategoryClassification?.inferCaseTypeFromCategoryText(pCustom) || 'Civil';
        }
        if (sId && sId !== othersCategoryId && categoryCaseTypeMap[sId] === 'Criminal') {
            resolved = 'Criminal';
        } else if (sCustom !== '' && sId === othersCategoryId && window.AgapCategoryClassification?.inferCaseTypeFromCategoryText(sCustom) === 'Criminal') {
            resolved = 'Criminal';
        }
        if (resolved === 'Civil' || resolved === 'Criminal') {
            window.AgapCategoryClassification?.setCaseTypeSelectValue(caseTypeSelectEl, resolved);
            if (caseTypeAutoHintEl) {
                caseTypeAutoHintEl.textContent = `Auto-mapped to ${resolved} based on selected category (editable; LISO confirms final type).`;
            }
        }
    }

    function syncOtherCategoryVisibility() {
        if (!categorySelectEl || !categorySelectEl.options || !otherCategoryWrapperEl || !otherCategoryInputEl) return;
        const selectedOption = categorySelectEl.options[categorySelectEl.selectedIndex];
        const selectedText = selectedOption ? selectedOption.text : '';
        const isOthers = selectedText.includes('Others') || selectedText.includes('Iba pa');

        if (isOthers) {
            otherCategoryWrapperEl.style.display = 'block';
            otherCategoryInputEl.required = true;
        } else {
            otherCategoryWrapperEl.style.display = 'none';
            otherCategoryInputEl.required = false;
        }
    }

    let isTitleUserCustomized = false;
    let isApplyingAutoTitle = false;
    let titleSuggestionSource = 'empty'; // 'empty' | 'local' | 'ai' | 'manual'
    const aiTitleStatusEl = document.getElementById('aiTitleStatus');
    const btnSuggestTitleEl = document.getElementById('btnSuggestComplaintTitle');
    const narrativeFieldEl = document.getElementById('narrative');

    function setAiTitleStatus(state, text) {
        if (!aiTitleStatusEl) return;
        aiTitleStatusEl.className = 'ai-title-status' + (state ? ' is-' + state : '');
        aiTitleStatusEl.textContent = text || '';
    }

    function applySuggestedTitleValue(newTitle, sourceState, statusText) {
        if (!complaintTitleInputEl) return;
        isApplyingAutoTitle = true;
        complaintTitleInputEl.value = String(newTitle || '').slice(0, 255);
        titleSuggestionSource = sourceState;
        isTitleUserCustomized = false;
        setAiTitleStatus(sourceState === 'ai' ? 'ai' : (sourceState === 'local' ? 'manual' : ''), statusText);
        complaintTitleInputEl.dispatchEvent(new Event('input', { bubbles: true }));
        isApplyingAutoTitle = false;
    }

    function buildLocalBlotterTitle(text) {
        const cleaned = String(text || '').trim().replace(/\s+/g, ' ');
        if (cleaned.length < 15) return '';

        const topicRules = [
            [/(videoke|karaoke|sound\s*system|loud\s*noise|speaker|maingay|ingay|nagpapatugtog|kantahan|inuman)/i, 'Malakas na ingay at istorbo sa gabi', 'Excessive noise / videoke disturbance'],
            [/(utang|pautang|hindi\s*(pa\s*)?binayaran|di\s*nagbayad|loan|debt|borrowed|singil|naniningil)/i, 'Hindi nabayarang utang / paniningil', 'Unpaid debt / loan obligation dispute'],
            [/(hangganan|bakod|pader|boundary|encroach|lote|lupa|harang\s*sa\s*(daan|eskinita)|right\s*of\s*way|daanan|parking)/i, 'Alitan sa hangganan ng lupa o daanan', 'Property boundary / right-of-way dispute'],
            [/(sinuntok|sinampal|sinakal|binugbog|tinulak|physical|assault|injur|pananakit|sugat|bugbog|suntukan)/i, 'Pananakit o pisikal na alitan', 'Physical altercation / assault incident'],
            [/(pinagbantaan|banta|threat|papatayin|tinakot|harass|pananakot)/i, 'Pagbabanta o pananakot', 'Verbal threat or intimidation'],
            [/(siniraan|chismis|tsismis|slander|libel|defamation|paninirang[-\s]?puri|mura|minura|insulto|binastos)/i, 'Paninirang-puri o masamang pananalita', 'Defamation / verbal abuse complaint'],
            [/(nasira|sinira|binasag|damaged|vandal|basag|kotse|motor|bubong|bintana|ari-arian)/i, 'Pagsira o pinsala sa ari-arian', 'Damage to property complaint'],
            [/(aso|pusa|alagang\s*hayop|dumi|basura|kanal|sanitation|kagat|kinagat)/i, 'Reklamo sa basura, hayop o kalinisan', 'Sanitation / stray animal or waste complaint'],
            [/(upa|upahan|tenant|landlord|paupahan|rent|evict|papalayas|bayad\s*sa\s*upa)/i, 'Alitan ng umuupa at may-ari ng paupahan', 'Landlord-tenant / rental dispute'],
            [/(ninakaw|nakaw|theft|stolen|nawawala|tinangay|scam|niloko|panloloko)/i, 'Hinala ng pagnanakaw o panloloko', 'Suspected theft or fraud complaint']
        ];

        for (const [pattern, tlLabel, enLabel] of topicRules) {
            if (pattern.test(cleaned)) {
                return tr(tlLabel, enLabel);
            }
        }

        const firstSentence = cleaned.split(/[.!?\n]/)[0] || cleaned;
        const stripped = firstSentence
            .replace(/^(noong|kahapon|kanina|kagabi|nitong|last|yesterday|today|on\s+\w+\s+\d{1,2}(,?\s*\d{4})?)\s+/i, '')
            .replace(/^(gusto ko (po(ng)?)? magsumbong (tungkol sa|dahil sa)?|i would like to (report|complain about)|ako ay|nagsusumbong ako)\s+/i, '')
            .trim();
        const words = (stripped || firstSentence).split(/\s+/).filter(Boolean).slice(0, 7);
        if (words.length === 0) return '';
        const summary = words.join(' ').replace(/[,:;.\-]+$/, '');
        return summary.charAt(0).toUpperCase() + summary.slice(1);
    }

    if (complaintTitleInputEl) {
        if (complaintTitleInputEl.value.trim() !== '') {
            isTitleUserCustomized = true;
            titleSuggestionSource = 'manual';
        }
        complaintTitleInputEl.addEventListener('input', () => {
            if (isApplyingAutoTitle) return;
            const hasVal = complaintTitleInputEl.value.trim() !== '';
            isTitleUserCustomized = hasVal;
            titleSuggestionSource = hasVal ? 'manual' : 'empty';
            setAiTitleStatus(
                hasVal ? 'manual' : '',
                hasVal ? tr('Na-edit ng nagsusumbong', 'Customized by you') : ''
            );
        });
    }

    let autoTitleDebounceTimer = null;
    let autoTitleAbortController = null;
    let lastAutoLabeledNarrative = '';

    async function requestComplaintTitleSuggestion(options = {}) {
        if (!IS_RESIDENT_PORTAL || !complaintTitleInputEl || !narrativeFieldEl) return;
        const force = Boolean(options.force);
        const allowPromptConsent = Boolean(options.allowPromptConsent);
        const narrativeText = narrativeFieldEl.value.trim();

        if (narrativeText.length < 15) {
            if (force) {
                window.agapNotify?.(
                    tr('Maglagay muna ng kahit 15 letra sa iyong salaysay bago bumuo ng paksa.', 'Enter at least 15 characters in your narrative before suggesting a title.'),
                    'info',
                    tr('Paksa ng Sumbong', 'Concern Subject')
                );
                narrativeFieldEl.focus();
            }
            return;
        }

        if (!force && isTitleUserCustomized && complaintTitleInputEl.value.trim() !== '') {
            return;
        }
        if (!force && narrativeText === lastAutoLabeledNarrative && complaintTitleInputEl.value.trim() !== '') {
            return;
        }

        const consentBox = document.querySelector('[data-ai-external-consent]');
        let hasConsent = Boolean(consentBox?.checked);

        if (!hasConsent && allowPromptConsent) {
            const approved = window.confirm(tr(
                'Ipapadala sa Google Gemini ang iyong salaysay upang awtomatikong makabuo ng maikling paksa ng sumbong. Payagan at ituloy?',
                'This will send your narrative to Google Gemini to generate a concise concern subject. Approve and continue?'
            ));
            if (approved && consentBox) {
                consentBox.checked = true;
                hasConsent = true;
            }
        }

        if (!hasConsent) {
            const localTitle = buildLocalBlotterTitle(narrativeText);
            if (localTitle) {
                lastAutoLabeledNarrative = narrativeText;
                applySuggestedTitleValue(
                    localTitle,
                    'local',
                    tr('⚡ Awtomatikong binuo mula sa salaysay', '⚡ Auto-labeled from narrative')
                );
            }
            return;
        }

        if (autoTitleAbortController) {
            autoTitleAbortController.abort();
        }
        autoTitleAbortController = new AbortController();

        setAiTitleStatus('loading', tr('Sinusuri ng AI ang salaysay...', 'AI analyzing narrative...'));
        if (btnSuggestTitleEl) btnSuggestTitleEl.disabled = true;

        try {
            const csrfToken = document.querySelector('input[name="csrf_token"]')?.value || '';
            const res = await fetch('../../../backend/api/ai/suggest-title.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    narrative: narrativeText,
                    external_ai_consent: true,
                    language: isTlLang() ? 'tl' : 'en',
                    csrf_token: csrfToken
                }),
                signal: autoTitleAbortController.signal
            });

            const data = await res.json();
            if (res.ok && data?.success && data?.title) {
                if (force || !isTitleUserCustomized || complaintTitleInputEl.value.trim() === '') {
                    lastAutoLabeledNarrative = narrativeText;
                    applySuggestedTitleValue(
                        data.title,
                        'ai',
                        tr('✨ Iminungkahi ng AI', '✨ Suggested by AI')
                    );
                }
                return;
            }
            throw new Error(data?.message || 'AI title suggestion unavailable.');
        } catch (err) {
            if (err && err.name === 'AbortError') return;
            const fallbackTitle = buildLocalBlotterTitle(narrativeText);
            if (fallbackTitle && (force || !isTitleUserCustomized || complaintTitleInputEl.value.trim() === '')) {
                lastAutoLabeledNarrative = narrativeText;
                applySuggestedTitleValue(
                    fallbackTitle,
                    'local',
                    tr('⚡ Awtomatikong binuo mula sa salaysay', '⚡ Auto-labeled from narrative')
                );
            } else if (force) {
                setAiTitleStatus('error', tr('Hindi nakabuo ng mungkahi; ilagay nang manu-mano.', 'Unable to auto-suggest; please enter manually.'));
            }
        } finally {
            if (btnSuggestTitleEl) btnSuggestTitleEl.disabled = false;
        }
    }

    if (IS_RESIDENT_PORTAL && narrativeFieldEl) {
        narrativeFieldEl.addEventListener('input', () => {
            clearTimeout(autoTitleDebounceTimer);
            const len = narrativeFieldEl.value.trim().length;
            if (len < 15) {
                if (!isTitleUserCustomized && titleSuggestionSource !== 'empty' && complaintTitleInputEl) {
                    applySuggestedTitleValue('', 'empty', '');
                    lastAutoLabeledNarrative = '';
                }
                return;
            }
            autoTitleDebounceTimer = setTimeout(() => {
                requestComplaintTitleSuggestion({ force: false });
            }, 850);
        });

        narrativeFieldEl.addEventListener('blur', () => {
            if (!isTitleUserCustomized && narrativeFieldEl.value.trim().length >= 15) {
                clearTimeout(autoTitleDebounceTimer);
                requestComplaintTitleSuggestion({ force: false });
            }
        });

        document.querySelector('[data-ai-external-consent]')?.addEventListener('change', (e) => {
            if (e.target.checked && !isTitleUserCustomized && narrativeFieldEl.value.trim().length >= 15) {
                requestComplaintTitleSuggestion({ force: true });
            }
        });

        btnSuggestTitleEl?.addEventListener('click', () => {
            requestComplaintTitleSuggestion({ force: true, allowPromptConsent: true });
        });
    }

    function autoUpdateComplaintTitle() {
        if (IS_RESIDENT_PORTAL || isTitleUserCustomized || !complaintTitleInputEl) return;
        if (complaintTitleInputEl.value.trim() !== '') return;
        const cat1 = primaryCategoryInputEl?.value?.trim() || '';
        const cat2 = secondaryCategoryInputEl?.value?.trim() || '';
        const resolvedId1 = categorySelectEl?.value || '';
        if (!resolvedId1 && !cat2) return;
        if (cat1 && cat2) {
            complaintTitleInputEl.value = cat1 + ' & ' + cat2;
        } else if (cat1) {
            complaintTitleInputEl.value = cat1;
        } else if (cat2) {
            complaintTitleInputEl.value = cat2;
        }
    }

    function handlePrimaryCategoryInput(commitCustom = true) {
        if (!primaryCategoryInputEl || !categorySelectEl) return;
        const val = primaryCategoryInputEl.value.trim();
        const lower = val.toLowerCase();

        if (lower in categoriesMap) {
            categorySelectEl.value = categoriesMap[lower];
            categorySelectEl.dispatchEvent(new Event('change'));
            if (categoriesMap[lower] !== othersCategoryId) {
                if (otherCategoryInputEl) otherCategoryInputEl.value = '';
            }
            autoSyncCaseTypeFromCategories();
            autoUpdateComplaintTitle();
        } else if (val === '') {
            categorySelectEl.value = '';
            categorySelectEl.dispatchEvent(new Event('change'));
            if (otherCategoryInputEl) otherCategoryInputEl.value = '';
            autoSyncCaseTypeFromCategories();
        } else if (commitCustom) {
            // Custom typed category: set select to Others and store specification once user commits
            categorySelectEl.value = othersCategoryId;
            categorySelectEl.dispatchEvent(new Event('change'));
            if (otherCategoryInputEl) otherCategoryInputEl.value = val;
            autoSyncCaseTypeFromCategories();
            autoUpdateComplaintTitle();
        }
    }

    function handleSecondaryCategoryInput(commitCustom = true) {
        if (!secondaryCategoryInputEl || !secondaryCategoryIdEl) return;
        const val = secondaryCategoryInputEl.value.trim();
        const lower = val.toLowerCase();

        if (lower in categoriesMap) {
            secondaryCategoryIdEl.value = categoriesMap[lower];
            if (secondaryOtherSpecificationEl) {
                secondaryOtherSpecificationEl.value = (categoriesMap[lower] === othersCategoryId) ? val : '';
            }
            autoSyncCaseTypeFromCategories();
            autoUpdateComplaintTitle();
        } else if (val === '') {
            secondaryCategoryIdEl.value = '';
            if (secondaryOtherSpecificationEl) secondaryOtherSpecificationEl.value = '';
            autoSyncCaseTypeFromCategories();
        } else if (commitCustom) {
            secondaryCategoryIdEl.value = othersCategoryId;
            if (secondaryOtherSpecificationEl) secondaryOtherSpecificationEl.value = val;
            autoSyncCaseTypeFromCategories();
            autoUpdateComplaintTitle();
        }
    }

    document.getElementById('btnStaffSuggestCategory')?.addEventListener('click', async () => {
        const btn = document.getElementById('btnStaffSuggestCategory');
        const narText = (document.getElementById('narrative')?.value || '').trim();
        if (narText.length < 10) {
            window.agapNotify?.('Enter at least 10 characters in the Salaysay (Step 2) before auto-classifying.', 'warning', 'Auto-Classify');
            return;
        }
        const consent = Boolean(document.querySelector('[data-ai-external-consent]')?.checked);
        const origLabel = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = 'Classifying...'; }
        try {
            const csrfToken = document.querySelector('input[name="csrf_token"]')?.value || '';
            const res = await fetch('../../../backend/api/ai/classify-complaint.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': csrfToken },
                body: JSON.stringify({
                    narrative: narText,
                    requested_resolution: document.getElementById('requestedResolution')?.value?.trim() || '',
                    processing_mode: consent ? 'gemini' : 'local_only',
                    external_ai_consent: consent ? '1' : '0',
                    csrf_token: csrfToken
                })
            });
            const json = await res.json();
            const sug = json?.suggestion;
            if (res.ok && json.success && sug?.primary?.category_name) {
                if (primaryCategoryInputEl) {
                    primaryCategoryInputEl.value = sug.primary.category_name;
                    handlePrimaryCategoryInput();
                }
                if (sug.case_type && caseTypeSelectEl) {
                    window.AgapCategoryClassification?.setCaseTypeSelectValue(caseTypeSelectEl, sug.case_type);
                }
                if (complaintTitleInputEl && !isTitleUserCustomized && sug.suggested_title) {
                    complaintTitleInputEl.value = sug.suggested_title;
                }
                window.agapNotify?.(`Suggested "${sug.primary.category_name}" (${sug.case_type}). Review before submitting.`, 'success', 'Auto-Classification');
            } else {
                window.agapNotify?.(json?.message || 'Could not auto-classify narrative.', 'warning', 'Auto-Classify');
            }
        } catch (_) {
            window.agapNotify?.('Unable to connect to classification helper.', 'error', 'Auto-Classify');
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = origLabel; }
        }
    });

    primaryCategoryInputEl?.addEventListener('input', () => handlePrimaryCategoryInput(false));
    primaryCategoryInputEl?.addEventListener('change', () => handlePrimaryCategoryInput(true));
    primaryCategoryInputEl?.addEventListener('blur', () => handlePrimaryCategoryInput(true));

    secondaryCategoryInputEl?.addEventListener('input', () => handleSecondaryCategoryInput(false));
    secondaryCategoryInputEl?.addEventListener('change', () => handleSecondaryCategoryInput(true));
    secondaryCategoryInputEl?.addEventListener('blur', () => handleSecondaryCategoryInput(true));

    btnAddSecondCategory?.addEventListener('click', () => {
        if (secondCategoryContainer) secondCategoryContainer.style.display = 'block';
        if (btnAddSecondCategory) btnAddSecondCategory.style.display = 'none';
        secondaryCategoryInputEl?.focus();
    });

        btnRemoveSecondCategory?.addEventListener('click', () => {
        if (secondaryCategoryInputEl) secondaryCategoryInputEl.value = '';
        if (secondaryCategoryIdEl) secondaryCategoryIdEl.value = '';
        if (secondaryOtherSpecificationEl) secondaryOtherSpecificationEl.value = '';
        if (secondCategoryContainer) secondCategoryContainer.style.display = 'none';
        if (btnAddSecondCategory) btnAddSecondCategory.style.display = 'inline-flex';
        autoSyncCaseTypeFromCategories();
        autoUpdateComplaintTitle();
    });

    categorySelectEl?.addEventListener('change', syncOtherCategoryVisibility);
    syncOtherCategoryVisibility();
    // Auto-select unified Neighborhood Nuisance & Animal Disturbances category on keywords
    const complaintTitleEl = document.getElementById('complaintTitle');
    function autoMatchUnifiedNuisanceCategory(text) {
        if (!categorySelectEl || !categorySelectEl.options) return;
        if (categorySelectEl.value === '') {
            const lw = (text || '').toLowerCase();
            if (/\b(catcall|catcalling|whistling|wolf-whistling|pagsipol|paninita|bawal bastos|safe spaces)\b/i.test(lw)) {
                for (let i = 0; i < categorySelectEl.options.length; i++) {
                    const ot = categorySelectEl.options[i].text.toLowerCase();
                    if (ot.includes('safe spaces') || ot.includes('catcalling')) {
                        categorySelectEl.selectedIndex = i;
                        categorySelectEl.dispatchEvent(new Event('change'));
                        return;
                    }
                }
            }
        }
        if (!categorySelectEl || categorySelectEl.value !== '') return;
        const lower = (text || '').toLowerCase();
        if (/\b(stray animal|stray dog|stray cat|barking dog|barking|tahol ng aso|gala na hayop|alagang hayop|loud videoke|videoke|karaoke|ingay|garbage|basura|foul odor|pet waste|dumi ng hayop)\b/i.test(lower)) {
            for (let i = 0; i < categorySelectEl.options.length; i++) {
                const optText = categorySelectEl.options[i].text.toLowerCase();
                if (optText.includes('neighborhood nuisance') || optText.includes('stray animals') || optText.includes('barking dogs') || optText.includes('videoke')) {
                    categorySelectEl.selectedIndex = i;
                    syncOtherCategoryVisibility();
                    break;
                }
            }
        }
    }
    complaintTitleEl?.addEventListener('blur', () => autoMatchUnifiedNuisanceCategory(complaintTitleEl.value));


    // Distinct parties validation
    window.validateDistinctParties = function() {
        const compInput = document.getElementById('complainantResidentId');
        const respInput = document.getElementById('respondentResidentId');
        const errorBox  = document.getElementById('partyDistinctError');
        const compGroup = document.getElementById('complainantsGroupSection');
        const respGroup = document.getElementById('respondentsGroupSection');

        const compVal = compInput ? compInput.value.trim() : '';
        const respVal = respInput ? respInput.value.trim() : '';

        const compFirst = document.getElementById('complainantFirstName')?.value?.trim().toLowerCase() || '';
        const compLast  = document.getElementById('complainantLastName')?.value?.trim().toLowerCase() || '';
        const respFirst = document.getElementById('respondentFirstName')?.value?.trim().toLowerCase() || '';
        const respLast  = document.getElementById('respondentLastName')?.value?.trim().toLowerCase() || '';

        const isSameProfile = (compVal && respVal && compVal === respVal);
        const isSameName = (compFirst && compLast && respFirst && respLast && compFirst === respFirst && compLast === respLast);

        if (isSameProfile || isSameName) {
            if (errorBox) {
                errorBox.innerHTML = '<strong>Same person selected!</strong> The complainant and respondent cannot be the same person. Please specify different individuals.';
                errorBox.style.display = 'block';
            }
            [compGroup, respGroup].forEach(g => {
                if (!g) return;
                g.style.outline = '2px solid #dc2626';
                g.style.outlineOffset = '2px';
            });
            return false;
        }

        if (errorBox) {
            errorBox.style.display = 'none';
        }
        [compGroup, respGroup].forEach(g => {
            if (!g) return;
            g.style.outline = '';
            g.style.outlineOffset = '';
        });
        return true;
    };

    window.syncDistinctPartyOptions = function() {
        window.validateDistinctParties();
    };

    // Initialize all searchable resident comboboxes
    if (window.initAllPartyComboboxes) {
        window.initAllPartyComboboxes();
    }

    // Dynamic additional parties
    const container = document.getElementById('additionalPartiesContainer');
    const addBtn = document.getElementById('addPartyBtn');
    let partyCount = document.querySelectorAll('.additional-party-row').length;

    if (addBtn && container) {
        addBtn.addEventListener('click', () => {
            partyCount++;
            const rowId = `additionalParty_${partyCount}`;
            const div = document.createElement('div');
            div.className = 'additional-party-row';
            div.id = rowId;
            div.innerHTML = `
                <div class="party-row-fields">
                    <div class="form-group party-type-col">
                        <select name="party_types[]" class="party-type-select">
                            <option value="Witness">${tr('Saksi', 'Witness')}</option>
                            <option value="Complainant">${tr('Nagsusumbong', 'Complainant')}</option>
                            <option value="Respondent">${tr('Inirereklamo', 'Respondent')}</option>
                        </select>
                    </div>
                    <div class="form-group party-name-col">
                        <div class="party-search-combobox" data-party-role="additional">
                            <div class="party-search-input-wrap">
                                <input type="text" class="party-search-input" placeholder="${tr('Mag-type ng pangalan o address upang maghanap...', 'Type resident name or address to search...')}" autocomplete="off">
                                <button type="button" class="party-search-clear" title="${tr('Alisin ang pinili', 'Clear selection')}" style="display:none;">&times;</button>
                            </div>
                            <input type="hidden" name="party_resident_ids[]" value="">
                            <input type="hidden" name="party_names[]" value="">
                            <div class="party-search-dropdown" style="display:none;"></div>
                        </div>
                    </div>
                    <button type="button" class="btn-remove-party" title="${tr('Alisin ang partido', 'Remove party')}" onclick="document.getElementById('${rowId}').remove()">&times;</button>
                </div>
                <div class="party-selected-preview additional-party-preview" style="display:none;"></div>
            `;
            container.appendChild(div);

            const newCombobox = div.querySelector('.party-search-combobox');
            if (newCombobox && window.initPartySearchCombobox) {
                window.initPartySearchCombobox(newCombobox, window.AGAP_RESIDENTS);
            }
        });
    }

    // Form submission validation (Frictionless: direct party details allowed)
    const createForm = document.getElementById('createComplaintForm');
    const reviewSummary = document.getElementById('intakeReviewSummary');
    const reviewFields = new Map(Array.from(
        reviewSummary?.querySelectorAll('[data-review]') ?? [],
        field => [field.dataset.review, field]
    ));

    function updateIntakeReview() {
        if (!reviewSummary) return;

        const value = id => document.getElementById(id)?.value.trim() ?? '';
        const shortText = (text, fallback) => {
            if (!text) return fallback;
            const excerpt = Array.from(text);
            return excerpt.length > 180 ? excerpt.slice(0, 177).join('') + '…' : text;
        };

        const rawDate = value('incidentDateTime');
        const date = rawDate ? new Date(rawDate.includes('T') ? rawDate : rawDate + 'T00:00') : null;
        let when = tr('Hindi pa nailalagay ang petsa', 'Date not entered');
        if (date && !Number.isNaN(date.getTime())) {
            when = date.toLocaleDateString(isTlLang() ? 'fil-PH' : 'en-PH', { dateStyle: 'medium' });
            if (document.getElementById('isTimeUnknown')?.checked) {
                when += tr(' (hindi alam ang oras)', ' (time unknown)');
            } else if (rawDate.includes('T')) {
                when += ' · ' + date.toLocaleTimeString('en-PH', { timeStyle: 'short' });
                if (document.getElementById('isTimeApproximate')?.checked) when += tr(' (tinatayang oras)', ' (approximate)');
            }
        }
        const street = value('incidentStreet');
        const place = [street, value('incidentPurok'), value('incidentBarangay'), value('incidentCity')]
            .filter(Boolean).join(', ');
        const fileCount = document.getElementById('evidenceFiles')?.files?.length ?? 0;
        const summary = {
            narrative: shortText(value('narrative'), tr('Hindi pa nailalagay ang salaysay', 'Narrative not entered')),
            incident: when + ' — ' + (street ? place : tr('Hindi pa nailalagay ang lugar', 'Location not entered')),
            complainants: partyNamesList(complainantsList, value('complainantFirstName'), value('complainantLastName'), tr('Walang nakatalang nagsusumbong', 'No complainant added')),
            respondents: partyNamesList(respondentsList, value('respondentFirstName'), value('respondentLastName'), tr('Walang nakatalang inirereklamo', 'No respondent added')),
            outcome: shortText(value('requestedResolution'), tr('Walang tinukoy na solusyon', 'No outcome specified')),
            evidence: fileCount
                ? tr(`${fileCount} ${fileCount === 1 ? 'file' : 'mga file'} ang nakalakip`, `${fileCount} ${fileCount === 1 ? 'file' : 'files'} attached`)
                : tr('Walang kalakip', 'No attachments'),
        };
        reviewFields.forEach((field, key) => {
            field.textContent = summary[key];
        });
        reviewSummary.hidden = false;
    }

    function evaluateComplaintCompleteness(isDraft = false) {
        const missing = [];
        let firstEl = null;
        let step = null;
        let onBlocked = null;
        const addMissing = (label, el = null, wizardStep = null, action = null) => {
            missing.push(label);
            if (!firstEl && !onBlocked) {
                firstEl = el;
                step = wizardStep;
                onBlocked = action;
            }
        };

        if (IS_RESIDENT_PORTAL) {
            const respNameVal = document.getElementById('fiveRespondentName')?.value?.trim() || '';
            const respAliasVal = document.getElementById('fiveRespondentAlias')?.value?.trim() || '';
            const placeEl = document.getElementById('fiveIncidentPlace') || document.getElementById('incidentStreet');
            const placeVal = placeEl?.value?.trim() || '';
            const dtEl = document.getElementById('incidentDateTime');
            const dtVal = dtEl?.value?.trim() || '';
            const narrEl = document.getElementById('narrative');
            const narrVal = narrEl?.value?.trim() || '';
            const privacyBox = document.getElementById('privacyNoticeAcknowledged');

            if (!respNameVal && !respAliasVal) {
                addMissing(tr('Pangalan o Alyas ng inirereklamo', 'Respondent Name or Alias'), document.getElementById('fiveRespondentName'));
            }
            if (placeVal.length < 3) {
                addMissing(tr('Lugar ng insidente (hindi bababa sa 3 letra)', 'Incident Location (min. 3 chars)'), placeEl);
            }
            if (!dtVal) {
                addMissing(tr('Petsa at Oras ng Insidente', 'Incident Date & Time'), dtEl);
            } else {
                const chosen = new Date(dtVal);
                if (Number.isNaN(chosen.getTime()) || chosen > new Date()) {
                    addMissing(tr('Wastong Petsa at Oras ng Insidente (hindi sa hinaharap)', 'Valid Incident Date & Time (not in future)'), dtEl);
                }
            }
            if (narrVal.length < 10) {
                addMissing(tr('Salaysay ng Pangyayari (hindi bababa sa 10 letra)', 'Incident Narrative (min. 10 chars)'), narrEl);
            }
            if (privacyBox && !privacyBox.checked) {
                addMissing(tr('Kumpirmasyon sa Abiso sa Data Privacy', 'Data Privacy Notice Acknowledgement'), privacyBox);
            }
            return { valid: missing.length === 0, missing, firstEl, step, onBlocked };
        }

        const isFiveVisible = Boolean(document.getElementById('fiveNarrative'));
        const narrEl = (isFiveVisible && document.getElementById('fiveNarrative')?.value?.trim())
            ? document.getElementById('fiveNarrative')
            : (document.getElementById('narrative') || document.getElementById('fiveNarrative'));
        const narrVal = (document.getElementById('narrative')?.value?.trim() || document.getElementById('fiveNarrative')?.value?.trim() || '');
        const dtEl = (document.getElementById('fiveIncidentDateTime')?.value?.trim())
            ? document.getElementById('fiveIncidentDateTime')
            : (document.getElementById('incidentDateTime') || document.getElementById('fiveIncidentDateTime'));
        const dtVal = (document.getElementById('incidentDateTime')?.value?.trim() || document.getElementById('fiveIncidentDateTime')?.value?.trim() || '');
        const isUnknownTime = Boolean(document.getElementById('isTimeUnknown')?.checked);
        const streetEl = (document.getElementById('fiveIncidentPlace')?.value?.trim())
            ? document.getElementById('fiveIncidentPlace')
            : (document.getElementById('incidentStreet') || document.getElementById('fiveIncidentPlace'));
        const streetVal = (document.getElementById('incidentStreet')?.value?.trim() || document.getElementById('fiveIncidentPlace')?.value?.trim() || '');

        const compFirst = document.getElementById('complainantFirstName')?.value?.trim() || '';
        const compLast  = document.getElementById('complainantLastName')?.value?.trim() || '';
        const compId    = document.getElementById('complainantResidentId')?.value?.trim() || '';
        const compPurok = document.getElementById('complainantPurok')?.value?.trim() || '';
        const compAddress = document.getElementById('complainantAddress')?.value?.trim() || '';

        const respFirst = document.getElementById('respondentFirstName')?.value?.trim() || '';
        const respLast  = document.getElementById('respondentLastName')?.value?.trim() || '';
        const respId    = document.getElementById('respondentResidentId')?.value?.trim() || '';
        const respAlias = document.getElementById('fiveRespondentAlias')?.value?.trim() || '';
        const respPurok = document.getElementById('respondentPurok')?.value?.trim() || '';
        const respAddress = document.getElementById('respondentAddress')?.value?.trim() || '';

        if (isDraft) {
            if (!narrVal && !compId && !compFirst && !respId && !respFirst && !respAlias) {
                addMissing('At least a party name or incident narrative to save a draft', narrEl, 1);
            }
            return { valid: missing.length === 0, missing, firstEl, step, onBlocked };
        }

        if (narrVal.length < 10) {
            addMissing('Incident Narrative (min. 10 characters)', narrEl, 1);
        }
        if (!dtVal) {
            addMissing('Incident Date & Time', dtEl, 2);
        } else {
            const parsedDt = new Date(isUnknownTime && !dtVal.includes('T') ? dtVal + 'T00:00' : dtVal);
            if (Number.isNaN(parsedDt.getTime()) || parsedDt > new Date()) {
                addMissing('Valid Incident Date & Time (not in future)', dtEl, 2);
            }
        }
        if (streetVal.length < 3) {
            addMissing('Incident Location / Street (min. 3 characters)', streetEl, 2);
        }
        const cityInput = document.getElementById('incidentCity');
        if (cityInput && (!cityInput.value || !cityInput.value.toLowerCase().includes('marikina'))) {
            addMissing('Incident City (must be within Marikina City)', cityInput, 2);
        }
        const mapStateInput = document.querySelector('[data-map-state]');
        const mapLatInput = document.querySelector('[data-map-latitude]');
        const mapLngInput = document.querySelector('[data-map-longitude]');
        if (mapStateInput && mapStateInput.value === 'selected' && mapLatInput && mapLngInput) {
            const latVal = parseFloat(mapLatInput.value);
            const lngVal = parseFloat(mapLngInput.value);
            if (isNaN(latVal) || isNaN(lngVal) || latVal < 14.610 || latVal > 14.690 || lngVal < 121.075 || lngVal > 121.155) {
                addMissing('Map Pin within Marikina City', null, 2);
            }
        }

        if (!compId && (!compFirst || !compLast)) {
            addMissing('Complainant Name', null, 3, () => window.openPartyModal?.('complainant', complainantsList.length > 0 ? 'edit' : 'add', 0));
        } else if (!compPurok || !compAddress) {
            addMissing('Complainant Purok & Address', null, 3, () => window.openPartyModal?.('complainant', 'edit', 0));
        }
        if (!respId && !respFirst && !respLast && !respAlias) {
            addMissing('Respondent Name or Alias', document.getElementById('fiveRespondentName'), 3, () => window.openPartyModal?.('respondent', respondentsList.length > 0 ? 'edit' : 'add', 0));
        } else if (!respPurok || !respAddress) {
            addMissing('Respondent Address / Purok', document.getElementById('fiveRespondentAddress'), 3, () => window.openPartyModal?.('respondent', 'edit', 0));
        }

        const fullComp = `${compFirst || ''} ${compLast || ''}`.trim().toLowerCase();
        const fullResp = `${respFirst || ''} ${respLast || ''}`.trim().toLowerCase();
        if ((compId && respId && compId === respId) || (fullComp && fullResp && fullComp === fullResp)) {
            addMissing('Distinct Complainant and Respondent', null, 3, () => window.validateDistinctParties?.());
        }

        if (document.getElementById('complainantIsMinor')?.value === '1') {
            const gName = document.getElementById('complainantGuardianName')?.value?.trim();
            const gRel  = document.getElementById('complainantGuardianRelationship')?.value?.trim();
            if (!gName || !gRel) {
                addMissing('Legal Guardian Name & Relationship (minor complainant)', null, 3, () => window.openPartyModal?.('complainant', 'edit', 0));
            }
        }

        const primaryCatInputEl = document.getElementById('primaryCategoryInput');
        if (primaryCatInputEl && !primaryCatInputEl.value.trim()) {
            addMissing('Complaint Category', primaryCatInputEl, 5);
        }
        const titleEl = document.getElementById('complaintTitle');
        if (titleEl && !titleEl.value.trim()) {
            addMissing('Complaint Title / Specific Nature', titleEl, 5);
        }
        if (window.isSafeSpacesCategorySelected && window.isSafeSpacesCategorySelected()) {
            if (document.getElementById('chkRepeatOffenseVawc')?.checked) {
                addMissing('VAWC / PNP Routing (2nd/3rd Safe Spaces offense cannot use Lupon mediation)', null, 5);
            } else if (!document.getElementById('chkFirstOffenseCatcalling')?.checked) {
                addMissing('Safe Spaces 1st Offense Confirmation', document.getElementById('chkFirstOffenseCatcalling'), 5);
            }
        }
        const fineVal = parseFloat(document.getElementById('offenseFineMax')?.value) || 0;
        if (fineVal > 5000) {
            if (!document.getElementById('blotterRefNo')?.value?.trim()) {
                addMissing('Barangay Blotter Reference Number (damages > ₱5,000)', document.getElementById('blotterRefNo'), 5);
            }
            if (!document.getElementById('blotterOnlyAcknowledged')?.checked) {
                addMissing('Blotter Jurisdiction Acknowledgement', document.getElementById('blotterOnlyAcknowledged'), 5);
            }
        }
        <?php if (!$isResidentPortal): ?>
        const selectedTrack = document.querySelector('input[name="filing_track"]:checked')?.value || 'paanyaya_intake';
        if (selectedTrack === 'bpso_to_liso') {
            if (!document.getElementById('chkBpsoIdentityVerified')?.checked) {
                addMissing('BPSO Identity Verification Checkbox', document.getElementById('chkBpsoIdentityVerified'), 5);
            }
            if (!document.getElementById('chkBpsoRespondentTumana')?.checked) {
                addMissing('BPSO Respondent Tumana Residency Checkbox', document.getElementById('chkBpsoRespondentTumana'), 5);
            }
        }
        if (selectedTrack === 'formal_mediation') {
            const feeChoice = document.querySelector('input[name="filing_fee_status"]:checked')?.value || '';
            const strictFeePolicy = <?= $strictFilingFee ? 'true' : 'false' ?>;
            if (strictFeePolicy && feeChoice === '') {
                addMissing('KP Form No. 7 Filing Fee Status', null, 5);
            } else if (feeChoice === 'Paid' && !document.getElementById('directFilingFeeOr')?.value?.trim()) {
                addMissing('Official Receipt (OR) Number', document.getElementById('directFilingFeeOr'), 5);
            } else if (feeChoice === 'Exempt / Indigent' && !document.getElementById('directFilingFeeWaiver')?.value?.trim()) {
                addMissing('Fee Exemption / Indigency Basis', document.getElementById('directFilingFeeWaiver'), 5);
            }
        }
        <?php endif; ?>
        if (potentialDuplicatesDetected && !document.getElementById('duplicateAcknowledged')?.checked) {
            addMissing('Duplicate Filing Acknowledgement', document.getElementById('duplicateAcknowledged'), 5);
        }

        return { valid: missing.length === 0, missing, firstEl, step, onBlocked };
    }

    let intakeSummaryRevealed = false;
    function syncSubmitButtonLock(revealSummary = intakeSummaryRevealed) {
        if (!createForm) return;
        const submitBtn = document.getElementById('btnSubmitComplaint');
        const reqSummary = document.getElementById(IS_RESIDENT_PORTAL ? 'intakeRequirementsSummary' : 'staffIntakeRequirementsSummary');
        const isSubmittingNow = createForm.dataset.submitting === '1';
        const res = evaluateComplaintCompleteness(false);

        if (submitBtn) {
            submitBtn.disabled = isSubmittingNow || !res.valid;
            submitBtn.setAttribute('aria-disabled', submitBtn.disabled ? 'true' : 'false');
        }
        if (reqSummary) {
            if (revealSummary && !res.valid && !isSubmittingNow) {
                const preview = res.missing.slice(0, 4).join(', ') + (res.missing.length > 4 ? ` (+${res.missing.length - 4} more)` : '');
                reqSummary.textContent = tr(
                    `Kumpletuhin muna bago isumite: ${preview}`,
                    `Complete required details before submitting: ${preview}`
                );
                reqSummary.hidden = false;
            } else {
                reqSummary.hidden = true;
            }
        }
    }
    window.agapSyncComplaintSubmitLock = syncSubmitButtonLock;

    if (createForm) {
        createForm.addEventListener('input', () => { intakeSummaryRevealed = true; updateIntakeReview(); syncSubmitButtonLock(true); });
        createForm.addEventListener('change', () => { intakeSummaryRevealed = true; updateIntakeReview(); syncSubmitButtonLock(true); });
        window.setTimeout(() => syncSubmitButtonLock(false), 120);
        createForm.addEventListener('submit', (e) => {
            if (createForm.dataset.submitting === '1') {
                e.preventDefault();
                e.stopImmediatePropagation();
                return;
            }
            const isDraftSubmit = document.getElementById('complaintIsDraftInput')?.value === '1';
            const checkRes = evaluateComplaintCompleteness(isDraftSubmit);
            if (!checkRes.valid) {
                e.preventDefault();
                e.stopImmediatePropagation();
                intakeSummaryRevealed = true;
                syncSubmitButtonLock(true);
                if (!IS_RESIDENT_PORTAL && checkRes.step) {
                    const adv = document.getElementById('intakeAdvancedDetails');
                    if (adv) adv.open = true;
                    window.setWizardStep?.(checkRes.step);
                }
                if (typeof checkRes.onBlocked === 'function') {
                    checkRes.onBlocked();
                } else {
                    checkRes.firstEl?.scrollIntoView?.({ behavior: 'smooth', block: 'center' });
                    checkRes.firstEl?.focus?.();
                }
                window.agapNotify?.(
                    tr(
                        `Pakikumpleto ang kinakailangang detalye: ${checkRes.missing[0]}.`,
                        `Please complete required complaint details: ${checkRes.missing[0]}.`
                    ),
                    'error'
                );
                return;
            }

            // Check Safe Spaces Act (RA 11313) mandatory 1st Offense toggle & VAWC/PNP routing
            if (window.isSafeSpacesCategorySelected && window.isSafeSpacesCategorySelected()) {
                const isRepeatVawc = document.getElementById('chkRepeatOffenseVawc')?.checked;
                const isFirstOffense = document.getElementById('chkFirstOffenseCatcalling')?.checked;
                if (isRepeatVawc) {
                    e.preventDefault();
                    window.setWizardStep?.(1);
                    window.agapNotify?.(tr(
                        'Hurisdiksyon ng VAWC / PNP: Ang ika-2 at ika-3 paglabag sa ilalim ng Safe Spaces Act (R.A. 11313) ay hindi maaaring i-docket sa mediation ng Lupon. Direktang idulog ito sa Barangay VAWC Desk o PNP WCPD.',
                        'VAWC / PNP Jurisdiction: 2nd and 3rd offenses under the Safe Spaces Act (R.A. 11313) cannot be docketed for Lupon mediation. Route this case directly to the Barangay VAWC Desk or PNP WCPD.'
                    ), 'error');
                    document.getElementById('vawcPnpRoutingBanner')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return;
                }
                if (!isFirstOffense) {
                    e.preventDefault();
                    window.setWizardStep?.(1);
                    window.agapNotify?.(tr(
                        'Kinakailangang Kumpirmasyon: Kumpirmahin ang "1st Offense Only (Catcalling/Whistling)" upang magpatuloy, o ilipat sa VAWC/PNP.',
                        'Mandatory Verification Required: Confirm "1st Offense Only (Catcalling/Whistling)" to proceed, or route 2nd/3rd offenses to VAWC/PNP.'
                    ), 'error');
                    const firstBox = document.getElementById('chkFirstOffenseCatcalling');
                    firstBox?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    firstBox?.focus();
                    return;
                }
            }
            // Check statutory damages jurisdiction (> ₱5,000) for staff desk entry
            const fineVal = parseFloat(document.getElementById('offenseFineMax')?.value) || 0;
            if (!IS_RESIDENT_PORTAL && fineVal > 5000) {
                const blotterVal = document.getElementById('blotterRefNo')?.value?.trim();
                const blotterAck = document.getElementById('blotterOnlyAcknowledged')?.checked;

                if (!blotterVal) {
                    e.preventDefault();
                    window.setWizardStep?.(1);
                    window.agapNotify?.('Police / Court Jurisdiction: Estimated damages exceed ₱5,000. Under Katarungang Pambarangay guidelines (R.A. 7160 §408), please issue and record an official Barangay Blotter Reference Number.', 'error');
                    const bInput = document.getElementById('blotterRefNo');
                    bInput?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    bInput?.focus();
                    bInput?.classList.add('blotter-highlight-pulse');
                    setTimeout(() => bInput?.classList.remove('blotter-highlight-pulse'), 3000);
                    return;
                }

                if (!blotterAck) {
                    e.preventDefault();
                    window.agapNotify?.('Please confirm the acknowledgment checkbox: "I confirm that this case exceeds ₱5,000 and is recorded strictly as a Blotter Reference (Police / Court Jurisdiction)."', 'warning');
                    document.getElementById('blotterOnlyAcknowledged')?.focus();
                    return;
                }
            }
            if (potentialDuplicatesDetected && !document.getElementById('duplicateAcknowledged')?.checked) {
                e.preventDefault();
                document.getElementById('duplicateComplaintBanner').style.display = 'block';
                window.agapNotify?.(tr(
                    'Suriin ang posibleng kaparehong rekord at kumpirmahin kung dapat magpatuloy ang paghahain na ito.',
                    'Review the potential duplicate record(s) and confirm whether this filing should proceed.'
                ), 'error');
                document.getElementById('duplicateAcknowledged')?.focus();
                return;
            }

            const compFirst = document.getElementById('complainantFirstName')?.value?.trim();
            const compLast  = document.getElementById('complainantLastName')?.value?.trim();
            const compId    = document.getElementById('complainantResidentId')?.value?.trim();

            const respFirst = document.getElementById('respondentFirstName')?.value?.trim();
            const respLast  = document.getElementById('respondentLastName')?.value?.trim();
            const respId    = document.getElementById('respondentResidentId')?.value?.trim();

            if (!compId && (!compFirst || !compLast)) {
                e.preventDefault();
                window.setWizardStep?.(3);
                window.agapNotify?.(tr('Pakilagay ang Unang Pangalan at Apelyido ng nagsusumbong.', 'Please provide the complainant\'s First Name and Last Name.'), 'error');
                window.openPartyModal('complainant', complainantsList.length > 0 ? 'edit' : 'add', 0);
                return;
            }

            const respAlias = document.getElementById('fiveRespondentAlias')?.value?.trim() || '';
            if (!respId && !respFirst && !respLast && !respAlias) {
                e.preventDefault();
                window.setWizardStep?.(3);
                window.agapNotify?.(tr('Pakilagay ang Pangalan o Alyas ng inirereklamo.', 'Please provide the respondent\'s Name or Alias.'), 'error');
                window.openPartyModal('respondent', respondentsList.length > 0 ? 'edit' : 'add', 0);
                return;
            }

            const compPurok = document.getElementById('complainantPurok')?.value?.trim();
            const compAddress = document.getElementById('complainantAddress')?.value?.trim();
            if (!compPurok || !compAddress) {
                e.preventDefault();
                window.agapNotify?.(tr('Pakilagay ang kumpletong detalye ng paninirahan ng nagsusumbong (Purok/Lugar at Address sa Kalye).', 'Please provide the complainant\'s complete residence details (Purok/Area and Street Address).'), 'error');
                window.openPartyModal('complainant', complainantsList.length > 0 ? 'edit' : 'add', 0);
                return;
            }

            const respPurok = document.getElementById('respondentPurok')?.value?.trim();
            const respAddress = document.getElementById('respondentAddress')?.value?.trim();
            if (!IS_RESIDENT_PORTAL && (!respPurok || !respAddress)) {
                e.preventDefault();
                window.agapNotify?.(tr('Pakilagay ang kumpletong detalye ng paninirahan ng inirereklamo (Purok/Lugar at Address sa Kalye).', 'Please provide the respondent\'s complete residence details (Purok/Area and Street Address).'), 'error');
                window.openPartyModal('respondent', respondentsList.length > 0 ? 'edit' : 'add', 0);
                return;
            }

            for (let i = 0; i < complainantsList.length; i++) {
                const c = complainantsList[i];
                if (!c.purok || !c.address) {
                    e.preventDefault();
                    window.agapNotify?.(tr(
                        `Pakilagay ang kumpletong detalye ng tirahan para sa Nagsusumbong ${i + 1} (${c.first_name} ${c.last_name}).`,
                        `Please provide complete residence details for Complainant ${i + 1} (${c.first_name} ${c.last_name}).`
                    ), 'error');
                    window.openPartyModal('complainant', 'edit', i);
                    return;
                }
            }

            for (let i = 0; i < respondentsList.length; i++) {
                const r = respondentsList[i];
                if (!IS_RESIDENT_PORTAL && (!r.purok || !r.address)) {
                    e.preventDefault();
                    window.agapNotify?.(tr(
                        `Pakilagay ang kumpletong detalye ng tirahan para sa Inirereklamo ${i + 1} (${r.first_name} ${r.last_name}).`,
                        `Please provide complete residence details for Respondent ${i + 1} (${r.first_name} ${r.last_name}).`
                    ), 'error');
                    window.openPartyModal('respondent', 'edit', i);
                    return;
                }
            }

            // Check distinctness
            const fullComp = `${compFirst || ''} ${compLast || ''}`.trim().toLowerCase();
            const fullResp = `${respFirst || ''} ${respLast || ''}`.trim().toLowerCase();
            if ((compId && respId && compId === respId) || (fullComp && fullResp && fullComp === fullResp)) {
                e.preventDefault();
                window.validateDistinctParties();
                window.agapNotify?.(tr('Hindi maaaring maging iisang tao ang nagsusumbong at inirereklamo.', 'The complainant and respondent cannot be the exact same person.'), 'error');
                return;
            }

            // Check if complainant is a minor and require guardian details
            const compIsMinor = document.getElementById('complainantIsMinor')?.value === '1';
            if (compIsMinor) {
                const gName = document.getElementById('complainantGuardianName')?.value?.trim();
                const gRel  = document.getElementById('complainantGuardianRelationship')?.value?.trim();
                if (!gName || !gRel) {
                    e.preventDefault();
                    window.agapNotify?.(tr(
                        'Dahil menor de edad ang nagsusumbong, kailangan ang buong pangalan at relasyon ng legal guardian.',
                        'Since the complainant is a minor, the legal guardian\'s full name and relationship are required.'
                    ), 'error');
                    window.openPartyModal('complainant', 'edit', 0);
                    return;
                }
            }

            <?php if (!$isResidentPortal): ?>
            const selectedTrack = document.querySelector('input[name="filing_track"]:checked')?.value || 'paanyaya_intake';
            if (selectedTrack === 'formal_mediation' && document.getElementById('complaintIsDraftInput')?.value !== '1') {
                const feeChoice = document.querySelector('input[name="filing_fee_status"]:checked')?.value || '';
                const strictFeePolicy = <?= $strictFilingFee ? 'true' : 'false' ?>;
                if (strictFeePolicy && feeChoice === '') {
                    e.preventDefault();
                    window.setWizardStep?.(5);
                    window.agapNotify?.('Official KP Form No. 7 filing fee payment (OR Number) or Indigency exemption is required before direct formal docketing.', 'error');
                    return;
                }
                if (feeChoice === 'Paid') {
                    const orInput = document.getElementById('directFilingFeeOr');
                    if (!orInput || !orInput.value.trim()) {
                        e.preventDefault();
                        window.setWizardStep?.(5);
                        window.agapNotify?.('Enter the Official Receipt (OR) Number for the formal KP filing fee.', 'error');
                        orInput?.focus();
                        return;
                    }
                } else if (feeChoice === 'Exempt / Indigent') {
                    const waiverInput = document.getElementById('directFilingFeeWaiver');
                    if (!waiverInput || !waiverInput.value.trim()) {
                        e.preventDefault();
                        window.setWizardStep?.(5);
                        window.agapNotify?.('Specify the indigency / fee exemption basis (waiver reason).', 'error');
                        waiverInput?.focus();
                        return;
                    }
                }
            }
            <?php endif; ?>

            const cityInput = document.getElementById('incidentCity');
            if (cityInput && (!cityInput.value || !cityInput.value.toLowerCase().includes('marikina'))) {
                e.preventDefault();
                window.setWizardStep?.(2);
                window.agapNotify?.(tr('Ang lugar ng insidente ay dapat nasa loob ng Lungsod ng Marikina.', 'Incident location must be within Marikina City.'), 'error');
                return;
            }

            const mapStateInput = document.querySelector('[data-map-state]');
            const mapLatInput = document.querySelector('[data-map-latitude]');
            const mapLngInput = document.querySelector('[data-map-longitude]');
            if (mapStateInput && mapStateInput.value === 'selected' && mapLatInput && mapLngInput) {
                const latVal = parseFloat(mapLatInput.value);
                const lngVal = parseFloat(mapLngInput.value);
                if (isNaN(latVal) || isNaN(lngVal) || latVal < 14.610 || latVal > 14.690 || lngVal < 121.075 || lngVal > 121.155) {
                    e.preventDefault();
                    window.agapNotify?.(tr('Ang lugar ng insidente ay dapat nasa loob ng Lungsod ng Marikina.', 'Incident location must be within Marikina City.'), 'error');
                    return;
                }
            }

            const selectedMethod = document.querySelector('input[name="filing_method"]:checked')?.value || 'digital';
            if (selectedMethod !== 'digital') {
                if (!currentKp7File && !kp7Input?.files?.length) {
                    const proceed = confirm(tr(
                        'Walang nakalakip na na-scan na dokumentong sulat-kamay. Nais mo pa rin bang isumite ito?',
                        'No scanned handwritten document file has been attached. Do you still wish to submit this complaint as a paper filing?'
                    ));
                    if (!proceed) {
                        e.preventDefault();
                        return;
                    }
                }
            }

            createForm.dataset.submitting = '1';
            const submitBtn = document.getElementById('btnSubmitComplaint');
            const draftBtn = document.getElementById('btnSaveComplaintDraft');
            if (submitBtn) {
                submitBtn.disabled = true;
                submitBtn.setAttribute('aria-busy', 'true');
                submitBtn.textContent = tr('Sine-save ang Sumbong...', 'Saving Complaint...');
            }
            if (draftBtn) {
                draftBtn.disabled = true;
                draftBtn.setAttribute('aria-busy', 'true');
            }
        });
        window.addEventListener('pageshow', (psEv) => {
            if (psEv.persisted) {
                delete createForm.dataset.submitting;
                const sb = document.getElementById('btnSubmitComplaint');
                const db = document.getElementById('btnSaveComplaintDraft');
                if (sb) {
                    sb.removeAttribute('aria-busy');
                    sb.disabled = false;
                }
                if (db) {
                    db.removeAttribute('aria-busy');
                    db.disabled = false;
                }
                intakeSummaryRevealed = true;
                syncSubmitButtonLock(true);
            }
        });
    }

    // ── Age Calculation Helper ──
    function calculateAge(birthDateStr) {
        if (!birthDateStr) return null;
        const dob = new Date(birthDateStr);
        if (isNaN(dob.getTime())) return null;
        const today = new Date();
        let age = today.getFullYear() - dob.getFullYear();
        const m = today.getMonth() - dob.getMonth();
        if (m < 0 || (m === 0 && today.getDate() < dob.getDate())) {
            age--;
        }
        return age >= 0 ? age : null;
    }

    // ── Involved Parties State & Modal Controller ──
    let complainantsList = [];
    let respondentsList = [];

    // Initialize lists from existing hidden fields
    const initCompFirst = document.getElementById('complainantFirstName')?.value?.trim() || '';
    const initCompLast  = document.getElementById('complainantLastName')?.value?.trim() || '';
    const initCompId    = document.getElementById('complainantResidentId')?.value?.trim() || '';
    if (initCompFirst || initCompLast || initCompId) {
        complainantsList.push({
            resident_id: initCompId,
            first_name: initCompFirst,
            middle_name: document.getElementById('complainantMiddleName')?.value?.trim() || '',
            last_name: initCompLast,
            suffix: document.getElementById('complainantSuffix')?.value?.trim() || '',
            birthdate: document.getElementById('complainantBirthdate')?.value || '',
            age: document.getElementById('complainantAge')?.value || '',
            gender: document.getElementById('complainantGender')?.value || '',
            civil_status: document.getElementById('complainantCivilStatus')?.value || '',
            occupation: document.getElementById('complainantOccupation')?.value?.trim() || '',
            contact_no: document.getElementById('complainantContactNo')?.value?.trim() || '',
            email: document.getElementById('complainantEmail')?.value?.trim() || '',
            preferred_contact: document.getElementById('complainantPreferredContact')?.value || 'SMS',
            purok: document.getElementById('complainantPurok')?.value || '',
            is_tenant: document.getElementById('complainantIsTenant')?.value || '0',
            address: document.getElementById('complainantAddress')?.value?.trim() || '',
            home_latitude: document.getElementById('complainantLatitude')?.value || null,
            home_longitude: document.getElementById('complainantLongitude')?.value || null,
            is_minor: document.getElementById('complainantIsMinor')?.value === '1',
            guardian_name: document.getElementById('complainantGuardianName')?.value?.trim() || '',
            guardian_relationship: document.getElementById('complainantGuardianRelationship')?.value?.trim() || '',
            guardian_contact: document.getElementById('complainantGuardianContact')?.value?.trim() || '',
            guardian_address: document.getElementById('complainantGuardianAddress')?.value?.trim() || ''
        });
    }

    const initRespFirst = document.getElementById('respondentFirstName')?.value?.trim() || '';
    const initRespLast  = document.getElementById('respondentLastName')?.value?.trim() || '';
    const initRespId    = document.getElementById('respondentResidentId')?.value?.trim() || '';
    if (initRespFirst || initRespLast || initRespId) {
        respondentsList.push({
            resident_id: initRespId,
            first_name: initRespFirst,
            middle_name: document.getElementById('respondentMiddleName')?.value?.trim() || '',
            last_name: initRespLast,
            suffix: document.getElementById('respondentSuffix')?.value?.trim() || '',
            birthdate: document.getElementById('respondentBirthdate')?.value || '',
            age: document.getElementById('respondentAge')?.value || '',
            gender: document.getElementById('respondentGender')?.value || '',
            civil_status: document.getElementById('respondentCivilStatus')?.value || '',
            occupation: document.getElementById('respondentOccupation')?.value?.trim() || '',
            contact_no: document.getElementById('respondentContactNo')?.value?.trim() || '',
            email: document.getElementById('respondentEmail')?.value?.trim() || '',
            purok: document.getElementById('respondentPurok')?.value || '',
            is_tenant: document.getElementById('respondentIsTenant')?.value || '0',
            address: document.getElementById('respondentAddress')?.value?.trim() || '',
            home_latitude: document.getElementById('respondentLatitude')?.value || null,
            home_longitude: document.getElementById('respondentLongitude')?.value || null,
            is_minor: document.getElementById('respondentIsMinor')?.value === '1',
            guardian_name: document.getElementById('respondentGuardianName')?.value?.trim() || '',
            guardian_relationship: document.getElementById('respondentGuardianRelationship')?.value?.trim() || '',
            guardian_contact: document.getElementById('respondentGuardianContact')?.value?.trim() || '',
            guardian_address: document.getElementById('respondentGuardianAddress')?.value?.trim() || '',
            contact_unknown: document.getElementById('respContactUnknown')?.value === '1',
            middle_unknown: document.getElementById('respMiddleUnknown')?.value === '1',
            birth_unknown: document.getElementById('respBirthUnknown')?.value === '1'
        });
    }

    // Bridge the concise five-field surface to the existing party-state
    // validator. A respondent entered above becomes the primary respondent
    // card automatically, but a later manual party edit always wins.
    window.upsertFiveFieldRespondent = (fullName, address, alias = '') => {
        const cleanName = String(fullName || '').trim();
        const cleanAddress = String(address || '').trim();
        const cleanAlias = String(alias || '').trim();
        if (!cleanName && !cleanAlias) return;
        if (!cleanAddress && !IS_RESIDENT_PORTAL) return;
        if (respondentsList.length > 0 && !respondentsList[0]?.from_five_field) return;

        let firstName = '';
        let lastName = '';
        if (cleanName) {
            const parts = cleanName.split(/\s+/).filter(Boolean);
            firstName = parts.length > 1 ? parts.slice(0, -1).join(' ') : (parts[0] || '');
            lastName = parts.length > 1 ? parts.at(-1) : '';
        } else {
            firstName = 'Alyas';
            lastName = cleanAlias;
        }
        const detectedPurok = cleanAddress
            ? (typeof autoDetectPurokFromAddress === 'function' ? (autoDetectPurokFromAddress(cleanAddress) || 'Purok 1') : 'Purok 1')
            : '';
        const existingLat = document.getElementById('respondentLatitude')?.value || null;
        const existingLng = document.getElementById('respondentLongitude')?.value || null;
        respondentsList[0] = {
            resident_id: '', first_name: firstName, middle_name: '', last_name: lastName,
            suffix: '', birthdate: '', age: '', gender: '', civil_status: '', occupation: '',
            contact_no: '', email: '', purok: detectedPurok, is_tenant: '0', address: cleanAddress,
            home_latitude: existingLat, home_longitude: existingLng, is_minor: false,
            guardian_name: '', guardian_relationship: '', guardian_contact: '', guardian_address: '',
            contact_unknown: true, middle_unknown: true, birth_unknown: true,
            kp_jurisdiction_exception: 0, from_five_field: true
        };
        syncHiddenPartyInputs();
        renderParties();
    };

    // Modal state variables
    let currentModalRole = 'complainant';
    let currentModalMode = 'add';
    let currentModalIndex = null;

    const modalEl = document.getElementById('partyDetailsModal');
    const modalTitle = document.getElementById('partyModalTitle');
    const modalSubtitle = document.getElementById('partyModalSubtitle');

    window.openPartyModal = function(role, mode = 'add', index = null) {
        currentModalRole = role;
        currentModalMode = mode;
        currentModalIndex = index;

        const isComplainant = (role === 'complainant');
        if (modalTitle) {
            modalTitle.textContent = mode === 'edit'
                ? (isComplainant ? tr('I-edit ang Detalye ng Nagsusumbong', 'Edit Complainant Details') : tr('I-edit ang Detalye ng Inirereklamo', 'Edit Respondent Details'))
                : (isComplainant ? tr('Magdagdag ng Nagsusumbong', 'Add Complainant') : tr('Magdagdag ng Inirereklamo', 'Add Respondent'));
        }
        if (modalSubtitle) {
            modalSubtitle.textContent = isComplainant
                ? tr('Ilagay ang personal na detalye ng nagsusumbong o mabilisang punan mula sa talaan ng residente.', 'Enter complainant personal details directly or quick-fill from resident directory.')
                : tr('Ilagay ang detalye ng inirereklamo o lagyan ng tsek ang "Hindi Alam" kung walang impormasyon.', 'Enter respondent details directly or indicate unknown information if unavailable.');
        }

        // Show/hide respondent-specific unknown toggles
        const wrapMiddle = document.getElementById('modalWrapMiddleUnknown');
        const wrapBirth  = document.getElementById('modalWrapBirthUnknown');
        const wrapContact= document.getElementById('modalWrapContactUnknown');
        if (wrapMiddle) wrapMiddle.style.display = isComplainant ? 'none' : 'inline-flex';
        if (wrapBirth) wrapBirth.style.display = isComplainant ? 'none' : 'inline-flex';
        if (wrapContact) wrapContact.style.display = isComplainant ? 'none' : 'inline-flex';

        // Reset quick-fill search
        resetModalQuickFill();

        if (mode === 'add') {
            resetModalFields();
        } else {
            const party = isComplainant ? complainantsList[index] : respondentsList[index];
            if (party) {
                populateModalWithData(party);
            } else {
                resetModalFields();
            }
        }

        if (modalEl) {
            checkRespondentKpJurisdictionWarning();
            modalEl.style.display = 'flex';
            setTimeout(() => {
                document.getElementById('modalFirstName')?.focus();
                initPartyAddressMap();
                if (partyMapInstance) {
                    partyMapInstance.invalidateSize();
                    const latVal = parseFloat(document.getElementById('modalLatitude')?.value);
                    const lngVal = parseFloat(document.getElementById('modalLongitude')?.value);
                    if (!isNaN(latVal) && !isNaN(lngVal) && latVal !== 0 && lngVal !== 0) {
                        setPartyAddressMapPoint(latVal, lngVal, false);
                    } else {
                        const curAddr = document.getElementById('modalAddress')?.value?.trim();
                        const curPurok = document.getElementById('modalPurok')?.value?.trim();
                        if (curAddr || curPurok) {
                            window.geocodeAndPinPartyAddress?.(curAddr, curPurok);
                        }
                    }
                }
            }, 150);
        }
    };

    window.closePartyModal = function() {
        if (modalEl) {
            modalEl.style.display = 'none';
        }
    };

    document.getElementById('btnClosePartyModal')?.addEventListener('click', window.closePartyModal);
    document.getElementById('btnCancelPartyModal')?.addEventListener('click', window.closePartyModal);
    modalEl?.addEventListener('click', (e) => {
        if (e.target === modalEl) {
            window.closePartyModal();
        }
    });

    document.getElementById('btnAddComplainantModal')?.addEventListener('click', () => {
        window.openPartyModal('complainant', 'add');
    });

    document.getElementById('btnAddRespondentModal')?.addEventListener('click', () => {
        window.openPartyModal('respondent', 'add');
    });

    function resetModalFields() {
        if (partyMapMarker && partyMapInstance) {
            partyMapInstance.removeLayer(partyMapMarker);
            partyMapMarker = null;
        }
        if (partyMapInstance) {
            partyMapInstance.setView([14.6565, 121.0945], 16);
            partyMapInstance.invalidateSize();
        }
        const pStatus = document.getElementById('modalPartyMapStatus');
        if (pStatus) pStatus.textContent = tr('I-click ang mapa o i-drag ang pin upang awtomatikong mapunan ang kumpletong address kasama ang numero ng bahay.', 'Click on map or drag pin to auto-fill complete street address with house number.');
        const pCoords = document.getElementById('modalPartyMapCoords');
        if (pCoords) pCoords.textContent = '';
        const resIdEl = document.getElementById('modalResidentId');
        if (resIdEl) resIdEl.value = '';
        const latEl = document.getElementById('modalLatitude');
        if (latEl) latEl.value = '';
        const lngEl = document.getElementById('modalLongitude');
        if (lngEl) lngEl.value = '';
        ['modalFirstName', 'modalMiddleName', 'modalLastName', 'modalSuffix',
         'modalBirthdate', 'modalAge', 'modalContactNo', 'modalEmail', 'modalAddress',
         'modalGuardianName', 'modalGuardianRelationship', 'modalGuardianContact', 'modalGuardianAddress'].forEach(id => {
            const el = document.getElementById(id);
            if (el) { el.value = ''; el.disabled = false; }
        });
        ['modalGender', 'modalCivilStatus', 'modalPurok'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.value = '';
        });
        // Preferred contact removed
        const tenant = document.getElementById('modalIsTenant');
        if (tenant) tenant.value = '0';

        const isMinor = document.getElementById('modalIsMinor');
        if (isMinor) {
            if (isMinor.type === 'checkbox') isMinor.checked = false;
            isMinor.value = '0';
        }
        const gSec = document.getElementById('modalGuardianSection');
        if (gSec) gSec.style.display = 'none';
        const kpExChk = document.getElementById('modalRespondentKpExceptionCheck');
        if (kpExChk) kpExChk.checked = false;
        const kpBlocked = document.getElementById('modalRespondentKpBlockedMsg');
        if (kpBlocked) kpBlocked.style.display = 'none';
        const kpWarn = document.getElementById('modalRespondentKpWarning');
        if (kpWarn) kpWarn.style.display = 'none';
        clearModalValidationErrors();

        ['modalMiddleUnknown', 'modalBirthUnknown', 'modalContactUnknown'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.checked = false;
        });
    }

    function populateModalWithData(p) {
        const setV = (id, val) => {
            const el = document.getElementById(id);
            if (!el) return;
            if (el.tagName === 'SELECT') {
                const strVal = String(val ?? '').trim();
                if (strVal) {
                    let matched = false;
                    for (let i = 0; i < el.options.length; i++) {
                        if (el.options[i].value.toLowerCase() === strVal.toLowerCase()) {
                            el.selectedIndex = i;
                            matched = true;
                            break;
                        }
                    }
                    if (!matched) {
                        const newOpt = document.createElement('option');
                        newOpt.value = strVal;
                        newOpt.textContent = strVal;
                        el.appendChild(newOpt);
                        el.value = strVal;
                    }
                } else {
                    el.value = '';
                }
            } else {
                el.value = val ?? '';
            }
        };

        setV('modalResidentId', p.resident_id);
        setV('modalFirstName', p.first_name);
        setV('modalMiddleName', p.middle_name);
        setV('modalLastName', p.last_name);
        setV('modalSuffix', p.suffix);
        setV('modalBirthdate', p.birthdate);
        setV('modalAge', p.age);
        setV('modalGender', p.gender);
        setV('modalCivilStatus', p.civil_status);
        setV('modalContactNo', p.contact_no);
        setV('modalEmail', p.email);
        // Preferred contact removed
        setV('modalPurok', p.purok);
        setV('modalIsTenant', p.is_tenant ?? '0');
        setV('modalAddress', p.address);
        setV('modalLatitude', p.home_latitude ?? p.latitude ?? '');
        setV('modalLongitude', p.home_longitude ?? p.longitude ?? '');

        let isMinorVal = false;
        if (p.age !== undefined && p.age !== null && p.age !== '' && !isNaN(p.age)) {
            isMinorVal = Number(p.age) < 18;
        } else if (p.birthdate) {
            const calculated = calculateAge(p.birthdate);
            isMinorVal = (calculated !== null) ? (calculated < 18) : !!p.is_minor;
        } else {
            isMinorVal = !!p.is_minor;
        }

        const isMinorEl = document.getElementById('modalIsMinor');
        if (isMinorEl) {
            isMinorEl.value = isMinorVal ? '1' : '0';
            if (isMinorEl.type === 'checkbox') isMinorEl.checked = isMinorVal;
        }
        const gSec = document.getElementById('modalGuardianSection');
        if (gSec) gSec.style.display = isMinorVal ? 'block' : 'none';

        setV('modalGuardianName', p.guardian_name);
        setV('modalGuardianRelationship', p.guardian_relationship);
        setV('modalGuardianContact', p.guardian_contact);
        setV('modalGuardianAddress', p.guardian_address);
        const kpExChk = document.getElementById('modalRespondentKpExceptionCheck');
        if (kpExChk) kpExChk.checked = Boolean(p.kp_jurisdiction_exception);
        checkRespondentKpJurisdictionWarning();

        const chkMid = document.getElementById('modalMiddleUnknown');
        const midInput = document.getElementById('modalMiddleName');
        if (chkMid && midInput) {
            chkMid.checked = !!p.middle_unknown;
            midInput.disabled = !!p.middle_unknown;
        }

        const chkBirth = document.getElementById('modalBirthUnknown');
        const bdayInput = document.getElementById('modalBirthdate');
        const ageInput = document.getElementById('modalAge');
        if (chkBirth && bdayInput && ageInput) {
            chkBirth.checked = !!p.birth_unknown;
            bdayInput.disabled = !!p.birth_unknown;
            ageInput.disabled = !!p.birth_unknown;
        }

        const chkContact = document.getElementById('modalContactUnknown');
        const contactInput = document.getElementById('modalContactNo');
        if (chkContact && contactInput) {
            chkContact.checked = !!p.contact_unknown;
            contactInput.disabled = !!p.contact_unknown;
        }

        if (p.resident_id && window.AGAP_RESIDENTS) {
            const res = window.AGAP_RESIDENTS.find(r => String(r.resident_id) === String(p.resident_id));
            if (res) {
                const sInput = document.getElementById('modalPartySearchInput');
                if (sInput) sInput.value = res.display_name;
                const clearBtn = document.getElementById('modalClearQuickFill');
                if (clearBtn) clearBtn.style.display = 'inline-block';
                const sClear = document.getElementById('modalPartySearchClear');
                if (sClear) sClear.style.display = 'inline-block';
            }
        }
    }

    // Modal Directory Quick-Fill Combobox
    const modalSearchInput = document.getElementById('modalPartySearchInput');
    const modalSearchDropdown = document.getElementById('modalPartySearchDropdown');
    const modalSearchClear = document.getElementById('modalPartySearchClear');
    const modalClearQuickFill = document.getElementById('modalClearQuickFill');

    function resetModalQuickFill() {
        if (modalSearchInput) modalSearchInput.value = '';
        if (modalSearchDropdown) {
            modalSearchDropdown.style.display = 'none';
            modalSearchDropdown.innerHTML = '';
        }
        if (modalSearchClear) modalSearchClear.style.display = 'none';
        if (modalClearQuickFill) modalClearQuickFill.style.display = 'none';
    }

    if (modalSearchInput && modalSearchDropdown) {
        modalSearchInput.addEventListener('input', () => {
            const query = modalSearchInput.value.trim().toLowerCase();
            if (modalSearchClear) modalSearchClear.style.display = query ? 'inline-block' : 'none';

            if (!query || query.length < 2 || !window.AGAP_RESIDENTS) {
                modalSearchDropdown.style.display = 'none';
                modalSearchDropdown.innerHTML = '';
                return;
            }

            const matches = window.AGAP_RESIDENTS.filter(r => (r.search_text && r.search_text.includes(query))).slice(0, 8);
            if (matches.length === 0) {
                modalSearchDropdown.innerHTML = `<div class="party-search-item" style="color:#94a3b8;cursor:default;">${tr('Walang nakitang katugmang nakarehistrong residente', 'No matching registered residents found')}</div>`;
                modalSearchDropdown.style.display = 'block';
                return;
            }

            modalSearchDropdown.innerHTML = matches.map(r => `
                <div class="party-search-item" data-id="${r.resident_id}">
                    <div class="party-search-item-name">${escapeHtml(r.display_name)}</div>
                    <div class="party-search-item-meta">${escapeHtml(r.residency_label)} • ${escapeHtml(r.address_text)}</div>
                </div>
            `).join('');
            modalSearchDropdown.style.display = 'block';
        });

        modalSearchDropdown.addEventListener('click', (e) => {
            const item = e.target.closest('.party-search-item[data-id]');
            if (!item) return;
            const resId = parseInt(item.dataset.id, 10);
            const res = window.AGAP_RESIDENTS?.find(r => String(r.resident_id) === String(resId));
            if (res) {
                const resIdInput = document.getElementById('modalResidentId');
                if (resIdInput) resIdInput.value = res.resident_id;
                modalSearchInput.value = res.display_name;
                if (modalClearQuickFill) modalClearQuickFill.style.display = 'inline-block';
                if (modalSearchClear) modalSearchClear.style.display = 'inline-block';

                const setV = (id, val) => {
                    const el = document.getElementById(id);
                    if (!el) return;
                    if (el.tagName === 'SELECT') {
                        const strVal = String(val ?? '').trim();
                        if (strVal) {
                            let matched = false;
                            for (let i = 0; i < el.options.length; i++) {
                                if (el.options[i].value.toLowerCase() === strVal.toLowerCase()) {
                                    el.selectedIndex = i;
                                    matched = true;
                                    break;
                                }
                            }
                            if (!matched) {
                                const newOpt = document.createElement('option');
                                newOpt.value = strVal;
                                newOpt.textContent = strVal;
                                el.appendChild(newOpt);
                                el.value = strVal;
                            }
                        } else {
                            el.value = '';
                        }
                    } else {
                        el.value = val ?? '';
                    }
                };

                setV('modalFirstName', res.first_name || '');
                setV('modalMiddleName', res.middle_name || '');
                setV('modalLastName', res.last_name || '');
                setV('modalSuffix', res.suffix || '');
                if (res.birth_date) {
                    setV('modalBirthdate', res.birth_date);
                    const age = calculateAge(res.birth_date);
                    if (age !== null) {
                        setV('modalAge', age);
                        updateModalMinorState(age);
                    }
                } else if (res.age !== undefined && res.age !== null && res.age !== '') {
                    setV('modalAge', res.age);
                    updateModalMinorState(res.age);
                }
                if (res.gender) setV('modalGender', res.gender);
                if (res.civil_status) setV('modalCivilStatus', res.civil_status);
                if (res.contact_no) setV('modalContactNo', res.contact_no);
                if (res.email) setV('modalEmail', res.email);

                // Set Purok and Residency Status with intelligent fallbacks
                if (res.purok) {
                    setV('modalPurok', res.purok);
                }
                let tenantVal = '0';
                if (res.is_tenant !== undefined && res.is_tenant !== null && res.is_tenant !== '') {
                    tenantVal = String(res.is_tenant);
                } else if (res.purok && (res.purok.toLowerCase() === 'non-resident' || res.purok.toLowerCase() === 'outside tumana')) {
                    tenantVal = '2';
                }
                setV('modalIsTenant', tenantVal);

                if (res.address) {
                    setV('modalAddress', res.address);
                }
                const hasLat = res.home_latitude !== undefined && res.home_latitude !== null && res.home_latitude !== '';
                const hasLng = res.home_longitude !== undefined && res.home_longitude !== null && res.home_longitude !== '';
                if (hasLat && hasLng) {
                    setV('modalLatitude', res.home_latitude);
                    setV('modalLongitude', res.home_longitude);
                    setTimeout(() => {
                        if (!partyMapInstance) initPartyAddressMap();
                        if (partyMapInstance) {
                            setPartyAddressMapPoint(parseFloat(res.home_latitude), parseFloat(res.home_longitude), false);
                        }
                    }, 100);
                } else if (res.address) {
                    setV('modalLatitude', '');
                    setV('modalLongitude', '');
                    setTimeout(() => window.geocodeAndPinPartyAddress?.(res.address, res.purok), 100);
                }
            }
            modalSearchDropdown.style.display = 'none';
            checkRespondentKpJurisdictionWarning();
            clearModalValidationErrors();
        });

        // Enter key in Quick-Fill combobox auto-selects first match
        modalSearchInput.addEventListener('keydown', (e) => {
            if (e.key === 'Enter') {
                e.preventDefault();
                const firstItem = modalSearchDropdown.querySelector('.party-search-item[data-id]');
                if (firstItem) {
                    firstItem.click();
                }
            }
        });

        document.addEventListener('click', (e) => {
            if (!modalSearchInput.contains(e.target) && !modalSearchDropdown.contains(e.target)) {
                modalSearchDropdown.style.display = 'none';
            }
        });
    }

    modalSearchClear?.addEventListener('click', () => {
        resetModalQuickFill();
        const resId = document.getElementById('modalResidentId');
        if (resId) resId.value = '';
    });
    modalClearQuickFill?.addEventListener('click', () => {
        resetModalQuickFill();
        const resId = document.getElementById('modalResidentId');
        if (resId) resId.value = '';
    });

    // Helper to automatically update Minor status & Guardian section based on age
    function updateModalMinorState(age) {
        const minorInput = document.getElementById('modalIsMinor');
        const gSec = document.getElementById('modalGuardianSection');
        if (age !== null && age !== undefined && !isNaN(age)) {
            const isMinor = (parseInt(age, 10) < 18);
            if (minorInput) {
                minorInput.value = isMinor ? '1' : '0';
                if (minorInput.type === 'checkbox') minorInput.checked = isMinor;
            }
            if (gSec) gSec.style.display = isMinor ? 'block' : 'none';
        }
    }

    // Modal Birthdate, Age & Minor listeners
    const modalBdayInput = document.getElementById('modalBirthdate');
    const onModalBirthdateChange = () => {
        const bday = modalBdayInput?.value;
        const age = calculateAge(bday);
        const ageInput = document.getElementById('modalAge');
        if (age !== null && ageInput) {
            ageInput.value = age;
            updateModalMinorState(age);
        }
    };
    modalBdayInput?.addEventListener('change', onModalBirthdateChange);
    modalBdayInput?.addEventListener('input', onModalBirthdateChange);

    const modalAgeInput = document.getElementById('modalAge');
    const onModalAgeInput = () => {
        const val = modalAgeInput?.value?.trim();
        if (val !== '' && !isNaN(val)) {
            const age = parseInt(val, 10);
            if (!isNaN(age)) {
                updateModalMinorState(age);
            }
        }
    };
    modalAgeInput?.addEventListener('input', onModalAgeInput);
    modalAgeInput?.addEventListener('change', onModalAgeInput);

    // Modal Respondent Unknown Toggles
    document.getElementById('modalMiddleUnknown')?.addEventListener('change', (e) => {
        const inp = document.getElementById('modalMiddleName');
        if (inp) {
            if (e.target.checked) { inp.value = ''; inp.disabled = true; }
            else { inp.disabled = false; }
        }
    });

    document.getElementById('modalBirthUnknown')?.addEventListener('change', (e) => {
        const bday = document.getElementById('modalBirthdate');
        const age = document.getElementById('modalAge');
        if (e.target.checked) {
            if (bday) { bday.value = ''; bday.disabled = true; }
            if (age) { age.value = ''; age.disabled = true; }
        } else {
            if (bday) bday.disabled = false;
            if (age) age.disabled = false;
        }
    });

    document.getElementById('modalContactUnknown')?.addEventListener('change', (e) => {
        const contact = document.getElementById('modalContactNo');
        if (contact) {
            if (e.target.checked) { contact.value = ''; contact.disabled = true; }
            else { contact.disabled = false; }
        }
    });


        function checkRespondentKpJurisdictionWarning() {
        const warningBox = document.getElementById('modalRespondentKpWarning');
        const localitySpan = document.getElementById('modalRespondentLocalityText');
        const blockedMsg = document.getElementById('modalRespondentKpBlockedMsg');
        if (!warningBox) return;

        if (currentModalRole !== 'respondent') {
            warningBox.style.display = 'none';
            if (blockedMsg) blockedMsg.style.display = 'none';
            return;
        }

        const purokVal = document.getElementById('modalPurok')?.value;
        const isTenantVal = document.getElementById('modalIsTenant')?.value;
        const isNonResident = (purokVal === 'Non-Resident' || isTenantVal === '2');

        if (isNonResident) {
            const addr = document.getElementById('modalAddress')?.value || '';
            let detected = '';
            const marikinaBrgys = [
                'Concepcion Uno', 'Concepcion Dos', 'Malanday', 'Nangka', 'Parang',
                'Marikina Heights', 'Fortune', 'Sto. Niño', 'San Roque', 'Santa Elena',
                'Barangka', 'Tañong', 'Jesus Dela Peña', 'Industrial Valley Complex'
            ];
            for (const b of marikinaBrgys) {
                if (new RegExp('\\b' + b.replace('.', '\\.') + '\\b', 'i').test(addr)) {
                    detected = b;
                    break;
                }
            }
            if (!detected) {
                const brgyMatch = addr.match(/(?:Barangay|Brgy\.?)\s+([A-Za-z0-9\s]+?)(?:,|$)/i);
                if (brgyMatch) detected = brgyMatch[1].trim();
            }

            if (localitySpan) {
                localitySpan.textContent = detected ? `(${detected})` : '(sa kanyang tinitirhang barangay)';
            }

            warningBox.style.display = 'block';
        } else {
            warningBox.style.display = 'none';
            if (blockedMsg) blockedMsg.style.display = 'none';
            const chk = document.getElementById('modalRespondentKpExceptionCheck');
            if (chk) chk.checked = false;
        }
    }
    window.checkRespondentKpJurisdictionWarning = checkRespondentKpJurisdictionWarning;

// Residency Status <-> Purok automatic synchronization
    const modalIsTenantEl = document.getElementById('modalIsTenant');
    const modalPurokEl = document.getElementById('modalPurok');
    if (modalIsTenantEl && modalPurokEl) {
        modalIsTenantEl.addEventListener('change', () => {
            if (modalIsTenantEl.value === '2') {
                // Non-Resident -> automatically Outside Tumana
                modalPurokEl.value = 'Non-Resident';
            } else if (modalPurokEl.value === 'Non-Resident') {
                modalPurokEl.value = '';
            }
            checkRespondentKpJurisdictionWarning();
        });
        modalPurokEl.addEventListener('change', () => {
            if (modalPurokEl.value === 'Non-Resident') {
                modalIsTenantEl.value = '2';
            } else if (modalIsTenantEl.value === '2') {
                modalIsTenantEl.value = '0'; // Reset to Permanent Resident when picking a Tumana purok
            }
            checkRespondentKpJurisdictionWarning();
        });

        document.getElementById('modalAddress')?.addEventListener('input', () => {
            checkRespondentKpJurisdictionWarning();
        });
        document.getElementById('modalRespondentKpExceptionCheck')?.addEventListener('change', function() {
            if (this.checked) {
                const bMsg = document.getElementById('modalRespondentKpBlockedMsg');
                if (bMsg) bMsg.style.display = 'none';
            }
        });
    }

    // Party Residence Address Map controller
    let partyMapInstance = null;
    let partyMapMarker = null;
    let partyMapLookupVersion = 0;

    function isWithinTumana(lat, lng) {
        const poly = window.tumanaBoundary || [
            [14.6554682,121.0857081],[14.6562612,121.0859908],[14.6557911,121.0865123],[14.6566853,121.0867891],
            [14.6573361,121.0874608],[14.6566672,121.0882081],[14.6596216,121.0912009],[14.6605249,121.0911456],
            [14.6609324,121.0914765],[14.6617729,121.0920319],[14.6634173,121.0935248],[14.6639892,121.0936321],
            [14.6643486,121.0936995],[14.6645004,121.0938826],[14.6649347,121.0948585],[14.6652695,121.0952371],
            [14.6652424,121.0956829],[14.6648805,121.0961861],[14.664908,121.0963356],[14.6645002,121.0966408],
            [14.6642299,121.0967374],[14.6637829,121.0977901],[14.6629907,121.0988145],[14.6625832,121.0991486],
            [14.6625136,121.0996819],[14.6625395,121.100022],[14.6623861,121.1006225],[14.6621551,121.1005299],
            [14.6614757,121.1023379],[14.6602368,121.1019108],[14.6595948,121.1016599],[14.6589154,121.1019614],
            [14.6581343,121.1022551],[14.6574788,121.102553],[14.6569962,121.1027094],[14.6566377,121.102703],
            [14.656158,121.1026733],[14.6559169,121.1026982],[14.6553478,121.1027577],[14.6550262,121.1027938],
            [14.6548318,121.1027249],[14.6541841,121.1025018],[14.6534713,121.1024013],[14.6532707,121.102373],
            [14.6510737,121.101336],[14.6508768,121.1007973],[14.6507211,121.0992879],[14.650753,121.0989571],
            [14.6509538,121.098811],[14.6514718,121.0983827],[14.6521496,121.0978851],[14.6527322,121.0972236],
            [14.6535364,121.0959443],[14.6539003,121.0955034],[14.654028,121.0953166],[14.6537619,121.0950108],
            [14.6533329,121.0942299],[14.6530062,121.0934184]
        ];
        let inside = false;
        for (let i = 0, j = poly.length - 1; i < poly.length; j = i++) {
            const xi = poly[i][0], yi = poly[i][1];
            const xj = poly[j][0], yj = poly[j][1];
            const intersect = ((yi > lng) !== (yj > lng)) && (lat < (xj - xi) * (lng - yi) / (yj - yi) + xi);
            if (intersect) inside = !inside;
        }
        return inside;
    }
    window.isWithinTumana = isWithinTumana;

    function autoDetectPurokFromAddress(addr) {
        if (!addr) return '';
        const lower = addr.toLowerCase();
        
        // Check for non-resident indicators
        const outsideKeywords = [
            'concepcion', 'malanday', 'nangka', 'parang', 'marikina heights', 'fortune',
            'sto. niño', 'sto nino', 'san roque', 'santa elena', 'sta. elena', 'barangka',
            'tañong', 'tanong', 'jesus dela peña', 'ivc', 'industrial valley', 'pasig',
            'quezon city', 'antipolo', 'san mateo', 'montalban', 'cainta', 'manila'
        ];
        for (const kw of outsideKeywords) {
            if (new RegExp('\\b' + kw.replace('.', '\\.') + '\\b', 'i').test(lower)) {
                return 'Non-Resident';
            }
        }

        const purokMap = [
            { key: 'dona petra', val: 'Doña Petra' },
            { key: 'doña petra', val: 'Doña Petra' },
            { key: 'bagong farmers', val: 'Bagong Farmers' },
            { key: 'farmers', val: 'Bagong Farmers' },
            { key: 'bukang liwayway', val: 'Bukang Liwayway' },
            { key: 'libis tumana', val: 'Libis Tumana' },
            { key: 'libis', val: 'Libis Tumana' },
            { key: 'bagong purok', val: 'Bagong Purok' },
            { key: 'palay', val: 'Palay' },
            { key: 'mais', val: 'Mais' },
            { key: 'singkamas', val: 'Singkamas' },
            { key: 'purok 1', val: 'Purok 1' },
            { key: 'purok 2', val: 'Purok 2' },
            { key: 'purok 3', val: 'Purok 3' },
            { key: 'purok 4', val: 'Purok 4' },
            { key: 'purok 5', val: 'Purok 5' },
            { key: 'purok 6', val: 'Purok 6' },
            { key: 'purok 7', val: 'Purok 7' },
            { key: 'purok 8', val: 'Purok 8' },
            { key: 'sampaguita', val: 'Purok 1' },
            { key: 'rosal', val: 'Purok 2' },
            { key: 'kalayaan', val: 'Purok 3' }
        ];

        for (const item of purokMap) {
            if (new RegExp('\\b' + item.key + '\\b', 'i').test(lower)) {
                return item.val;
            }
        }
        return '';
    }

    function clearModalValidationErrors() {
        const errorBox = document.getElementById('modalPartyValidationError');
        if (errorBox) errorBox.style.display = 'none';
        const errorList = document.getElementById('modalPartyValidationList');
        if (errorList) errorList.innerHTML = '';
        document.querySelectorAll('.party-modal-body .field-error-highlight').forEach(el => {
            el.classList.remove('field-error-highlight');
        });
    }

    function showModalValidationErrors(errors, errorFieldIds) {
        const errorBox = document.getElementById('modalPartyValidationError');
        const errorList = document.getElementById('modalPartyValidationList');
        if (errorBox && errorList) {
            errorList.innerHTML = errors.map(msg => `<li>${escapeHtml(msg)}</li>`).join('');
            errorBox.style.display = 'block';
            errorBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
        errorFieldIds.forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.classList.add('field-error-highlight');
                const clearFn = () => {
                    el.classList.remove('field-error-highlight');
                    el.removeEventListener('input', clearFn);
                    el.removeEventListener('change', clearFn);
                };
                el.addEventListener('input', clearFn);
                el.addEventListener('change', clearFn);
            }
        });
        if (errorFieldIds.length > 0) {
            document.getElementById(errorFieldIds[0])?.focus();
        }
        window.agapNotify?.(tr('Pakikumpleto ang mga kinakailangang impormasyon sa modal.', 'Please complete the required information in the modal.'), 'error');
    }

    function initPartyAddressMap() {
        const container = document.getElementById('modalPartyAddressMap');
        if (!container || !window.L) return;

        if (!partyMapInstance) {
            partyMapInstance = L.map(container).setView([14.6565, 121.0945], 16);
            L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap contributors',
                maxZoom: 19
            }).addTo(partyMapInstance);

            const boundary = window.tumanaBoundary || [[14.6554682,121.0857081],[14.6562612,121.0859908],[14.6557911,121.0865123],[14.6566853,121.0867891],[14.6573361,121.0874608],[14.6566672,121.0882081],[14.6596216,121.0912009],[14.6605249,121.0911456],[14.6609324,121.0914765],[14.6617729,121.0920319],[14.6634173,121.0935248],[14.6639892,121.0936321],[14.6643486,121.0936995],[14.6645004,121.0938826],[14.6649347,121.0948585],[14.6652695,121.0952371],[14.6652424,121.0956829],[14.6648805,121.0961861],[14.664908,121.0963356],[14.6645002,121.0966408],[14.6642299,121.0967374],[14.6637829,121.0977901],[14.6629907,121.0988145],[14.6625832,121.0991486],[14.6625136,121.0996819],[14.6625395,121.100022],[14.6623861,121.1006225],[14.6621551,121.1005299],[14.6614757,121.1023379],[14.6602368,121.1019108],[14.6595948,121.1016599],[14.6589154,121.1019614],[14.6581343,121.1022551],[14.6574788,121.102553],[14.6569962,121.1027094],[14.6566377,121.102703],[14.656158,121.1026733],[14.6559169,121.1026982],[14.6553478,121.1027577],[14.6550262,121.1027938],[14.6548318,121.1027249],[14.6541841,121.1025018],[14.6534713,121.1024013],[14.6532707,121.102373],[14.6510737,121.101336],[14.6508768,121.1007973],[14.6507211,121.0992879],[14.650753,121.0989571],[14.6509538,121.098811],[14.6514718,121.0983827],[14.6521496,121.0978851],[14.6527322,121.0972236],[14.6535364,121.0959443],[14.6539003,121.0955034],[14.654028,121.0953166],[14.6537619,121.0950108],[14.6533329,121.0942299],[14.6530062,121.0934184]];
            L.polygon(boundary, {
                color: '#2563eb',
                weight: 2,
                fillColor: '#60a5fa',
                fillOpacity: 0.10,
                interactive: false
            }).addTo(partyMapInstance);

            partyMapInstance.on('click', (e) => {
                setPartyAddressMapPoint(e.latlng.lat, e.latlng.lng);
            });

            document.getElementById('btnRecenterPartyMap')?.addEventListener('click', (e) => {
                e.preventDefault();
                partyMapInstance.setView([14.6565, 121.0945], 16);
                partyMapInstance.invalidateSize();
            });

            document.getElementById('btnClearPartyMap')?.addEventListener('click', (e) => {
                e.preventDefault();
                if (partyMapMarker && partyMapInstance) {
                    partyMapInstance.removeLayer(partyMapMarker);
                    partyMapMarker = null;
                }
                const latEl = document.getElementById('modalLatitude');
                if (latEl) latEl.value = '';
                const lngEl = document.getElementById('modalLongitude');
                if (lngEl) lngEl.value = '';
                if (partyMapInstance) {
                    partyMapInstance.setView([14.6565, 121.0945], 16);
                    partyMapInstance.invalidateSize();
                }
                const statusEl = document.getElementById('modalPartyMapStatus');
                if (statusEl) statusEl.textContent = tr('Naalis ang pin. I-click ang mapa upang ituro ang address.', 'Pin cleared. Click on map to pin address.');
                const coordsEl = document.getElementById('modalPartyMapCoords');
                if (coordsEl) coordsEl.textContent = '';
            });
        }
    }

    async function setPartyAddressMapPoint(lat, lng, doReverseGeocode = true) {
        if (!partyMapInstance) return;

        if (!partyMapMarker) {
            partyMapMarker = L.marker([lat, lng], { draggable: true }).addTo(partyMapInstance);
            partyMapMarker.on('dragend', (e) => {
                const pos = e.target.getLatLng();
                setPartyAddressMapPoint(pos.lat, pos.lng, true);
            });
        } else {
            partyMapMarker.setLatLng([lat, lng]);
            if (!partyMapInstance.hasLayer(partyMapMarker)) {
                partyMapMarker.addTo(partyMapInstance);
            }
        }

        const latInput = document.getElementById('modalLatitude');
        const lngInput = document.getElementById('modalLongitude');
        if (latInput) latInput.value = lat;
        if (lngInput) lngInput.value = lng;

        const coordsEl = document.getElementById('modalPartyMapCoords');
        if (coordsEl) {
            coordsEl.textContent = `${lat.toFixed(6)}° N, ${lng.toFixed(6)}° E`;
        }

        if (!doReverseGeocode) {
            partyMapInstance.setView([lat, lng], 17);
            partyMapInstance.invalidateSize();
            const statusEl = document.getElementById('modalPartyMapStatus');
            if (statusEl) statusEl.textContent = tr('Naituro ang address mula sa naka-save na lokasyon ng profile.', 'Address pinned from saved profile coordinates.');
            return;
        }

        const statusEl = document.getElementById('modalPartyMapStatus');
        if (statusEl) statusEl.textContent = tr('Hinahanap ang kumpletong address kasama ang numero ng bahay...', 'Locating complete address including house number...');

        const requestVersion = ++partyMapLookupVersion;

        try {
            const response = await fetch(`https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&zoom=18&addressdetails=1`, {
                headers: { 'Accept': 'application/json' }
            });
            const result = await response.json();
            if (requestVersion !== partyMapLookupVersion) return;

            const addr = result.address || {};

            // 1. House Number or Building / Unit
            let houseNo = addr.house_number || addr.building || '';
            const existingAddress = document.getElementById('modalAddress')?.value?.trim() || '';
            if (!houseNo && existingAddress) {
                const houseMatch = existingAddress.match(/^(?:(?:#|no\.?|unit|lot|blk|block)\s*[^,]+|[0-9]+[A-Za-z]?(?:\s*-\s*[0-9]+)?)\b/i);
                if (houseMatch) {
                    houseNo = houseMatch[0].trim();
                }
            }

            // 2. Road / Street
            const road = addr.road || addr.pedestrian || addr.footway || addr.street || addr.path || '';

            // 3. Street line with house number
            let streetPart = '';
            if (houseNo && road) {
                streetPart = road.toLowerCase().includes(houseNo.toLowerCase()) ? road : `${houseNo} ${road}`;
            } else {
                streetPart = houseNo || road;
            }

            // 4. Neighbourhood / Suburb / Purok
            const neighbourhood = addr.neighbourhood || addr.suburb || addr.quarter || addr.residential || addr.subdivision || '';

            // 5. Check if inside Barangay Tumana
            const checkTumana = window.isWithinTumana || isWithinTumana;
            const inTumana = (typeof checkTumana === 'function') ? checkTumana(lat, lng) : true;

            let barangay = '';
            if (inTumana) {
                barangay = 'Barangay Tumana';
            } else {
                barangay = addr.village || addr.city_district || '';
                if (!barangay && addr.suburb && addr.suburb.toLowerCase().includes('barangay')) {
                    barangay = addr.suburb;
                }
            }

            // 6. City
            const city = addr.city || addr.town || addr.municipality || 'Marikina City';

            // Assemble the WHOLE ADDRESS (include house number, street, purok, barangay, city)
            const addressParts = [];
            if (streetPart) addressParts.push(streetPart);
            if (neighbourhood && neighbourhood !== road && neighbourhood !== barangay) {
                addressParts.push(neighbourhood);
            }
            if (barangay) addressParts.push(barangay);
            if (city) addressParts.push(city);

            let wholeAddress = addressParts.join(', ');
            if (!wholeAddress && result.display_name) {
                wholeAddress = result.display_name;
            }

            const addressInput = document.getElementById('modalAddress');
            if (addressInput && wholeAddress) {
                isReverseGeocodingPartyMap = true;
                addressInput.value = wholeAddress;
                setTimeout(() => { isReverseGeocodingPartyMap = false; }, 400);
            }

            // Auto-update Purok & Residency Status based on map location
            const purokSelect = document.getElementById('modalPurok');
            const residencySelect = document.getElementById('modalIsTenant');

            if (inTumana) {
                if (purokSelect) {
                    const searchPool = (wholeAddress + ' ' + (result.display_name || '')).toLowerCase();
                    let matchedPurok = '';
                    for (const opt of purokSelect.options) {
                        if (!opt.value || opt.value === 'Non-Resident') continue;
                        const optLower = opt.value.toLowerCase();
                        if (searchPool.includes(optLower)) {
                            matchedPurok = opt.value;
                            break;
                        }
                        const words = optLower.split(/\s+/).filter(w => w.length > 2);
                        if (words.some(w => searchPool.includes(w))) {
                            matchedPurok = opt.value;
                            break;
                        }
                    }
                    if (matchedPurok) {
                        purokSelect.value = matchedPurok;
                    }
                }
                if (residencySelect && residencySelect.value === '2') {
                    residencySelect.value = '0'; // Reset Non-Resident to Permanent Resident
                }
            } else {
                // Outside Tumana -> automatically Non-Resident / Outside Tumana!
                if (purokSelect) purokSelect.value = 'Non-Resident';
                if (residencySelect) residencySelect.value = '2';
            }

            if (statusEl) {
                statusEl.textContent = tr(`Nakuha ang address: ${wholeAddress}`, `Address captured: ${wholeAddress}`);
            }
        } catch (err) {
            if (statusEl) statusEl.textContent = tr(`Naituro ang lokasyon (${lat.toFixed(5)}, ${lng.toFixed(5)}). Maaaring i-edit ang numero ng bahay sa itaas.`, `Point pinned (${lat.toFixed(5)}, ${lng.toFixed(5)}). Complete house number can be edited above.`);
        }
    }

    let isReverseGeocodingPartyMap = false;
    let partyGeocodeTimer = null;

    const TUMANA_PUROK_COORDS = {
        'dona petra': [14.6578, 121.0935],
        'doña petra': [14.6578, 121.0935],
        'bagong farmers': [14.6612, 121.0955],
        'farmers': [14.6612, 121.0955],
        'bukang liwayway': [14.6588, 121.0982],
        'libis tumana': [14.6538, 121.0968],
        'libis': [14.6538, 121.0968],
        'bagong purok': [14.6598, 121.0942],
        'palay': [14.6558, 121.0998],
        'mais': [14.6572, 121.1008],
        'singkamas': [14.6548, 121.1018]
    };

    async function geocodeAndPinPartyAddress(addressText, preferPurok = '', force = false) {
        if (!partyMapInstance) initPartyAddressMap();
        if (!partyMapInstance) return;

        const addr = (addressText || document.getElementById('modalAddress')?.value || '').trim();
        const purok = (preferPurok || document.getElementById('modalPurok')?.value || '').trim();

        if (!addr && !purok) return;

        const statusEl = document.getElementById('modalPartyMapStatus');
        const coordsEl = document.getElementById('modalPartyMapCoords');
        if (statusEl) statusEl.textContent = tr('Hinahanap ang lokasyon sa mapa...', 'Searching location on map...');

        const requestVersion = ++partyMapLookupVersion;

        // Build candidate search queries
        const queries = [];
        const isNonResident = (purok === 'Non-Resident') || (document.getElementById('modalIsTenant')?.value === '2');

        const clean = addr.replace(/\b(barangay|brgy\.?|bgy\.?|city)\b/gi, '').replace(/\s+/g, ' ').trim();
        const strippedStreet = clean.replace(/^(?:(?:#|no\.?|unit|lot|blk|block)\s*[^,]+|[0-9]+[A-Za-z]?(?:\s*-\s*[0-9]+)?)\s*,?\s*/i, '').trim();

        if (clean) {
            if (/tumana/i.test(clean)) {
                queries.push(`${clean}, Marikina`);
            } else if (!isNonResident) {
                queries.push(`${clean}, Tumana, Marikina`);
                queries.push(`${clean}, Marikina`);
            } else {
                queries.push(clean);
                queries.push(`${clean}, Metro Manila`);
            }
        }
        if (strippedStreet && strippedStreet !== clean && strippedStreet.length >= 3) {
            if (!isNonResident) {
                queries.push(`${strippedStreet}, Tumana, Marikina`);
                queries.push(`${strippedStreet}, Marikina`);
            } else {
                queries.push(`${strippedStreet}, Philippines`);
            }
        }
        if (purok && purok !== 'Non-Resident') {
            const cleanPurok = purok.replace(/\b(area|compound|sitio)\b/gi, '').trim();
            queries.push(`${cleanPurok}, Tumana, Marikina`);
            queries.push(`${cleanPurok}, Marikina`);
        }




        let foundLat = null;
        let foundLng = null;
        let matchedDisplay = '';

        for (const q of queries) {
            if (requestVersion !== partyMapLookupVersion) return;
            try {
                const res = await fetch(`https://nominatim.openstreetmap.org/search?format=jsonv2&limit=1&q=${encodeURIComponent(q)}`, {
                    headers: { 'Accept': 'application/json' }
                });
                const data = await res.json();
                if (Array.isArray(data) && data.length > 0 && data[0].lat && data[0].lon) {
                    foundLat = parseFloat(data[0].lat);
                    foundLng = parseFloat(data[0].lon);
                    matchedDisplay = data[0].display_name || q;
                    break;
                }
            } catch (e) {
                // Continue to next query
            }
        }

        // Fallback to local Tumana Purok coordinates if Nominatim returned 0 or was unreachable
        if (foundLat === null && !isNonResident) {
            const searchPool = `${addr} ${purok}`.toLowerCase();
            for (const [key, coords] of Object.entries(TUMANA_PUROK_COORDS)) {
                if (searchPool.includes(key)) {
                    foundLat = coords[0];
                    foundLng = coords[1];
                    matchedDisplay = `${purok || key}, Barangay Tumana`;
                    break;
                }
            }
            if (foundLat === null && /tumana/i.test(addr)) {
                foundLat = 14.6565;
                foundLng = 121.0945;
                matchedDisplay = 'Barangay Tumana, Marikina City';
            }
        }

        if (requestVersion !== partyMapLookupVersion) return;

        if (foundLat !== null && foundLng !== null) {
            const latInput = document.getElementById('modalLatitude');
            const lngInput = document.getElementById('modalLongitude');
            if (latInput) latInput.value = foundLat;
            if (lngInput) lngInput.value = foundLng;

            if (!partyMapMarker) {
                partyMapMarker = L.marker([foundLat, foundLng], { draggable: true }).addTo(partyMapInstance);
                partyMapMarker.on('dragend', (e) => {
                    const pos = e.target.getLatLng();
                    setPartyAddressMapPoint(pos.lat, pos.lng);
                });
            } else {
                partyMapMarker.setLatLng([foundLat, foundLng]);
                if (!partyMapInstance.hasLayer(partyMapMarker)) {
                    partyMapMarker.addTo(partyMapInstance);
                }
            }

            partyMapInstance.setView([foundLat, foundLng], 17);
            partyMapInstance.invalidateSize();

            if (coordsEl) {
                coordsEl.textContent = `${foundLat.toFixed(6)}° N, ${foundLng.toFixed(6)}° E`;
            }
            if (statusEl) {
                statusEl.textContent = tr(`Naituro ang address sa mapa: ${addr || matchedDisplay}`, `Address pinned on map: ${addr || matchedDisplay}`);
            }
        } else {
            if (statusEl) {
                statusEl.textContent = tr('Hindi awtomatikong matukoy ang address. I-click ang mapa upang ituro ang pin.', 'Could not pinpoint address automatically. Click on map to place pin.');
            }
        }
    }
    window.geocodeAndPinPartyAddress = geocodeAndPinPartyAddress;

    // Address input events for auto-pinning
    const modalAddrInput = document.getElementById('modalAddress');
    if (modalAddrInput) {
        modalAddrInput.addEventListener('input', () => {
            const curPurok = document.getElementById('modalPurok')?.value;
            if (!curPurok && modalAddrInput.value) {
                const detected = autoDetectPurokFromAddress(modalAddrInput.value);
                if (detected) {
                    const pEl = document.getElementById('modalPurok');
                    if (pEl) {
                        pEl.value = detected;
                        if (detected === 'Non-Resident') {
                            const isTen = document.getElementById('modalIsTenant');
                            if (isTen) isTen.value = '2';
                        }
                        checkRespondentKpJurisdictionWarning();
                    }
                }
            }
            if (isReverseGeocodingPartyMap) return;
            clearTimeout(partyGeocodeTimer);
            partyGeocodeTimer = setTimeout(() => {
                geocodeAndPinPartyAddress(modalAddrInput.value);
            }, 600);
        });
        modalAddrInput.addEventListener('change', () => {
            if (isReverseGeocodingPartyMap) return;
            clearTimeout(partyGeocodeTimer);
            partyGeocodeTimer = setTimeout(() => {
                geocodeAndPinPartyAddress(modalAddrInput.value);
            }, 200);
        });
    }

    document.getElementById('btnPinPartyAddress')?.addEventListener('click', (e) => {
        e.preventDefault();
        geocodeAndPinPartyAddress(document.getElementById('modalAddress')?.value, '', true);
    });

    const modalPurokSelectEl = document.getElementById('modalPurok');
    if (modalPurokSelectEl) {
        modalPurokSelectEl.addEventListener('change', () => {
            if (isReverseGeocodingPartyMap) return;
            const currentAddr = document.getElementById('modalAddress')?.value?.trim() || '';
            clearTimeout(partyGeocodeTimer);
            partyGeocodeTimer = setTimeout(() => {
                geocodeAndPinPartyAddress(currentAddr, modalPurokSelectEl.value);
            }, 300);
        });
    }

    // Save Party from Modal
    document.getElementById('btnSavePartyModal')?.addEventListener('click', () => {
        clearModalValidationErrors();

        let firstName = document.getElementById('modalFirstName')?.value?.trim() || '';
        let lastName  = document.getElementById('modalLastName')?.value?.trim() || '';

        // Fallback: If user entered the full name into the Quick-Fill search box instead of First/Last Name inputs
        if ((!firstName || !lastName) && modalSearchInput?.value?.trim()) {
            const rawSearch = modalSearchInput.value.trim();
            if (rawSearch.includes(',')) {
                const parts = rawSearch.split(',').map(s => s.trim());
                if (parts.length >= 2) {
                    if (!lastName) {
                        lastName = parts[0];
                        const lEl = document.getElementById('modalLastName');
                        if (lEl) lEl.value = lastName;
                    }
                    if (!firstName) {
                        firstName = parts[1].split(' ')[0];
                        const fEl = document.getElementById('modalFirstName');
                        if (fEl) fEl.value = firstName;
                    }
                }
            } else {
                const parts = rawSearch.split(/\s+/);
                if (parts.length >= 2) {
                    if (!firstName) {
                        firstName = parts[0];
                        const fEl = document.getElementById('modalFirstName');
                        if (fEl) fEl.value = firstName;
                    }
                    if (!lastName) {
                        lastName = parts.slice(1).join(' ');
                        const lEl = document.getElementById('modalLastName');
                        if (lEl) lEl.value = lastName;
                    }
                }
            }
        }

        const errors = [];
        const errorFieldIds = [];

        if (!firstName) {
            errors.push('Ilagay ang First Name (Pangalan).');
            errorFieldIds.push('modalFirstName');
        }

        if (!lastName) {
            errors.push('Ilagay ang Last Name (Apelyido).');
            errorFieldIds.push('modalLastName');
        }

        let purok = document.getElementById('modalPurok')?.value?.trim() || '';
        let isTenant = document.getElementById('modalIsTenant')?.value;
        let address = document.getElementById('modalAddress')?.value?.trim() || '';

        // If purok is missing, attempt auto-detect from street address
        if (!purok && address) {
            purok = autoDetectPurokFromAddress(address);
            if (purok) {
                const pEl = document.getElementById('modalPurok');
                if (pEl) pEl.value = purok;
            }
        }

        if (!purok) {
            errors.push('Piliin ang Purok / Area sa ilalim ng Residence Details.');
            errorFieldIds.push('modalPurok');
        }

        if (isTenant === '' || isTenant === undefined || isTenant === null) {
            isTenant = (purok === 'Non-Resident') ? '2' : '0';
            const tEl = document.getElementById('modalIsTenant');
            if (tEl) tEl.value = isTenant;
        }

        if (!address) {
            errors.push('Ilagay ang Complete Street Address sa ilalim ng Residence Details.');
            errorFieldIds.push('modalAddress');
        }

        if (currentModalRole === 'respondent') {
            const isNonResident = (purok === 'Non-Resident' || isTenant === '2');
            if (isNonResident) {
                const exceptionChecked = document.getElementById('modalRespondentKpExceptionCheck')?.checked;
                if (!exceptionChecked) {
                    const blockedMsg = document.getElementById('modalRespondentKpBlockedMsg');
                    if (blockedMsg) blockedMsg.style.display = 'block';

                    const warningBox = document.getElementById('modalRespondentKpWarning');
                    if (warningBox) {
                        warningBox.scrollIntoView({ behavior: 'smooth', block: 'center' });
                        warningBox.style.boxShadow = '0 0 0 3px rgba(220, 38, 38, 0.45)';
                        setTimeout(() => { if (warningBox) warningBox.style.boxShadow = 'none'; }, 2500);
                    }

                    errors.push('Babala sa Non-Resident Respondent: Ayon sa KP Law (Sec. 409), lagyan ng tsek ang "Kumpirmasyon ng Hurisdiksyon" kung may legal na eksepsiyon (ari-arian o trabaho sa Tumana).');
                    errorFieldIds.push('modalRespondentKpExceptionCheck');
                }
            }
        }

        const minorEl = document.getElementById('modalIsMinor');
        const isMinor = (minorEl?.type === 'checkbox') ? !!minorEl?.checked : (minorEl?.value === '1');
        if (isMinor) {
            const gName = document.getElementById('modalGuardianName')?.value?.trim();
            const gRel  = document.getElementById('modalGuardianRelationship')?.value?.trim();
            if (!gName) {
                errors.push('Dahil menor de edad (< 18), kailangan ang buong pangalan ng Legal Guardian.');
                errorFieldIds.push('modalGuardianName');
            }
            if (!gRel) {
                errors.push('Tukuyin ang relasyon ng Legal Guardian sa menor de edad (hal. Nanay, Tatay, Tagapangalaga).');
                errorFieldIds.push('modalGuardianRelationship');
            }
        }

        if (window.AgapFieldValidator) {
            const modalCheck = window.AgapFieldValidator.collectPartyModalErrors({
                firstName,
                middleName: document.getElementById('modalMiddleUnknown')?.checked ? '' : (document.getElementById('modalMiddleName')?.value || ''),
                lastName,
                birthDate: document.getElementById('modalBirthUnknown')?.checked ? '' : (document.getElementById('modalBirthdate')?.value || ''),
                age: document.getElementById('modalAge')?.value || '',
                contactNo: document.getElementById('modalContactNo')?.value || '',
                contactUnknown: document.getElementById('modalContactUnknown')?.checked || false,
                email: document.getElementById('modalEmail')?.value || '',
                isMinor,
                guardianName: document.getElementById('modalGuardianName')?.value || '',
                guardianContact: document.getElementById('modalGuardianContact')?.value || '',
                allowEntity: document.querySelector('[name="party_is_juridical"]')?.checked || document.querySelector('[name="party_is_government"]')?.checked || false
            });
            errors.push(...modalCheck.errors);
            errorFieldIds.push(...modalCheck.fieldIds);
        }
        if (errors.length > 0) {
            showModalValidationErrors(errors, errorFieldIds);
            return;
        }

        const partyData = {
            resident_id: document.getElementById('modalResidentId')?.value?.trim() || '',
            first_name: firstName,
            middle_name: document.getElementById('modalMiddleName')?.value?.trim() || '',
            last_name: lastName,
            suffix: document.getElementById('modalSuffix')?.value?.trim() || '',
            birthdate: document.getElementById('modalBirthdate')?.value || '',
            age: document.getElementById('modalAge')?.value || '',
            gender: document.getElementById('modalGender')?.value || '',
            civil_status: document.getElementById('modalCivilStatus')?.value || '',
            occupation: '',
            contact_no: document.getElementById('modalContactNo')?.value?.trim() || '',
            email: document.getElementById('modalEmail')?.value?.trim() || '',
            preferred_contact: 'SMS',
            purok: document.getElementById('modalPurok')?.value || '',
            is_tenant: document.getElementById('modalIsTenant')?.value || '0',
            address: document.getElementById('modalAddress')?.value?.trim() || '',
            home_latitude: document.getElementById('modalLatitude')?.value || null,
            home_longitude: document.getElementById('modalLongitude')?.value || null,
            is_minor: !!isMinor,
            guardian_name: isMinor ? (document.getElementById('modalGuardianName')?.value?.trim() || '') : '',
            guardian_relationship: isMinor ? (document.getElementById('modalGuardianRelationship')?.value?.trim() || '') : '',
            guardian_contact: isMinor ? (document.getElementById('modalGuardianContact')?.value?.trim() || '') : '',
            guardian_address: isMinor ? (document.getElementById('modalGuardianAddress')?.value?.trim() || '') : '',
            contact_unknown: document.getElementById('modalContactUnknown')?.checked || false,
            middle_unknown: document.getElementById('modalMiddleUnknown')?.checked || false,
            birth_unknown: document.getElementById('modalBirthUnknown')?.checked || false,
            kp_jurisdiction_exception: (currentModalRole === 'respondent' && (purok === 'Non-Resident' || isTenant === '2')) ? (document.getElementById('modalRespondentKpExceptionCheck')?.checked ? 1 : 0) : 0,
        };

        if (currentModalRole === 'complainant') {
            if (currentModalMode === 'add') {
                complainantsList.push(partyData);
            } else if (currentModalIndex !== null && complainantsList[currentModalIndex]) {
                complainantsList[currentModalIndex] = partyData;
            } else {
                complainantsList[0] = partyData;
            }
        } else {
            if (currentModalMode === 'add') {
                respondentsList.push(partyData);
            } else if (currentModalIndex !== null && respondentsList[currentModalIndex]) {
                respondentsList[currentModalIndex] = partyData;
            } else {
                respondentsList[0] = partyData;
            }
        }

        window.closePartyModal();
        syncHiddenPartyInputs();
        renderParties();
        window.validateDistinctParties?.();
        triggerDuplicateCheck();

        const roleText = currentModalRole === 'complainant'
            ? tr('Nagsusumbong', 'Complainant')
            : tr('Inirereklamo', 'Respondent');
        window.agapNotify?.(tr(
            `Matagumpay na naitala si ${partyData.first_name} ${partyData.last_name} bilang ${roleText}.`,
            `Successfully recorded ${partyData.first_name} ${partyData.last_name} as ${roleText}.`
        ), 'success');
    });

    window.removeParty = function(role, index) {
        if (role === 'complainant') {
            if (complainantsList.length <= 1) {
                if (!confirm(tr(
                    'Sigurado ka bang nais mong alisin ang nagsusumbong na ito? Kinakailangan ng kahit isang nagsusumbong sa sumbong.',
                    'Are you sure you want to remove this complainant? A complaint requires at least one complainant.'
                ))) {
                    return;
                }
            }
            complainantsList.splice(index, 1);
        } else {
            if (respondentsList.length <= 1) {
                if (!confirm(tr(
                    'Sigurado ka bang nais mong alisin ang inirereklamong ito? Kinakailangan ng kahit isang inirereklamo sa sumbong.',
                    'Are you sure you want to remove this respondent? A complaint requires at least one respondent.'
                ))) {
                    return;
                }
            }
            respondentsList.splice(index, 1);
        }
        syncHiddenPartyInputs();
        renderParties();
        window.validateDistinctParties?.();
        triggerDuplicateCheck();
        window.agapSyncComplaintSubmitLock?.();
    };

    function syncHiddenPartyInputs() {
        // Sync primary complainant
        const comp = complainantsList[0] || null;
        const setComp = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.value = val ?? '';
        };

        if (comp) {
            const compFullName = [comp.first_name, comp.middle_name, comp.last_name, comp.suffix].filter(Boolean).join(' ');
            setComp('complainantResidentId', comp.resident_id);
            setComp('complainantName', compFullName);
            setComp('complainantFirstName', comp.first_name);
            setComp('complainantMiddleName', comp.middle_name);
            setComp('complainantLastName', comp.last_name);
            setComp('complainantSuffix', comp.suffix);
            setComp('complainantBirthdate', comp.birthdate);
            setComp('complainantAge', comp.age);
            setComp('complainantGender', comp.gender);
            setComp('complainantCivilStatus', comp.civil_status);
            setComp('complainantOccupation', comp.occupation);
            setComp('complainantContactNo', comp.contact_no);
            setComp('complainantEmail', comp.email);
            setComp('complainantPreferredContact', comp.preferred_contact);
            let compPurok = (comp.purok || '').trim();
            if (!compPurok && comp.address) {
                const purokMatch = String(comp.address).match(/\b(Purok\s*\d+|Do[ñn]a\s+Petra|Sitio|Non-Resident)\b/i);
                if (purokMatch) {
                    compPurok = purokMatch[1].replace(/\s+/g, ' ').replace(/^purok/i, 'Purok');
                    comp.purok = compPurok;
                }
            }
            setComp('complainantPurok', compPurok);
            setComp('complainantIsTenant', comp.is_tenant);
            setComp('complainantAddress', comp.address);
            setComp('complainantLatitude', comp.home_latitude ?? comp.latitude ?? '');
            setComp('complainantLongitude', comp.home_longitude ?? comp.longitude ?? '');
            setComp('complainantIsMinor', comp.is_minor ? '1' : '0');
            setComp('complainantGuardianName', comp.guardian_name);
            setComp('complainantGuardianRelationship', comp.guardian_relationship);
            setComp('complainantGuardianContact', comp.guardian_contact);
            setComp('complainantGuardianAddress', comp.guardian_address);
        } else {
            ['complainantResidentId', 'complainantName', 'complainantFirstName', 'complainantMiddleName',
             'complainantLastName', 'complainantSuffix', 'complainantBirthdate', 'complainantAge',
             'complainantGender', 'complainantCivilStatus', 'complainantOccupation', 'complainantContactNo',
             'complainantEmail', 'complainantPurok', 'complainantAddress', 'complainantLatitude', 'complainantLongitude', 'complainantGuardianName',
             'complainantGuardianRelationship', 'complainantGuardianContact', 'complainantGuardianAddress'].forEach(id => setComp(id, ''));
            setComp('complainantPreferredContact', 'SMS');
            setComp('complainantIsTenant', '0');
            setComp('complainantIsMinor', '0');
        }

        // Sync primary respondent
        const resp = respondentsList[0] || null;
        const setResp = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.value = val ?? '';
        };

        if (resp) {
            const respFullName = [resp.first_name, resp.middle_name, resp.last_name, resp.suffix].filter(Boolean).join(' ');
            setResp('respondentResidentId', resp.resident_id);
            setResp('respondentName', respFullName);
            setResp('respondentFirstName', resp.first_name);
            setResp('respondentMiddleName', resp.middle_name);
            setResp('respondentLastName', resp.last_name);
            setResp('respondentSuffix', resp.suffix);
            setResp('respondentBirthdate', resp.birthdate);
            setResp('respondentAge', resp.age);
            setResp('respondentGender', resp.gender);
            setResp('respondentCivilStatus', resp.civil_status);
            setResp('respondentOccupation', resp.occupation);
            setResp('respondentContactNo', resp.contact_no);
            setResp('respondentEmail', resp.email);
            setResp('respondentPurok', resp.purok);
            setResp('respondentIsTenant', resp.is_tenant);
            setResp('respondentAddress', resp.address);
            setResp('respondentLatitude', resp.home_latitude ?? resp.latitude ?? '');
            setResp('respondentLongitude', resp.home_longitude ?? resp.longitude ?? '');
            setResp('respondentIsMinor', resp.is_minor ? '1' : '0');
            setResp('respondentGuardianName', resp.guardian_name);
            setResp('respondentGuardianRelationship', resp.guardian_relationship);
            setResp('respondentGuardianContact', resp.guardian_contact);
            setResp('respondentGuardianAddress', resp.guardian_address);
            setResp('respContactUnknown', resp.contact_unknown ? '1' : '0');
            setResp('respMiddleUnknown', resp.middle_unknown ? '1' : '0');
            setResp('respBirthUnknown', resp.birth_unknown ? '1' : '0');
        } else {
            ['respondentResidentId', 'respondentName', 'respondentFirstName', 'respondentMiddleName',
             'respondentLastName', 'respondentSuffix', 'respondentBirthdate', 'respondentAge',
             'respondentGender', 'respondentCivilStatus', 'respondentOccupation', 'respondentContactNo',
             'respondentEmail', 'respondentPurok', 'respondentAddress', 'respondentLatitude', 'respondentLongitude', 'respondentGuardianName',
             'respondentGuardianRelationship', 'respondentGuardianContact', 'respondentGuardianAddress',
             'respContactUnknown', 'respMiddleUnknown', 'respBirthUnknown'].forEach(id => setResp(id, ''));
            setResp('respondentIsTenant', '0');
            setResp('respondentIsMinor', '0');
        }

        // Sync additional parties container
        const addContainer = document.getElementById('additionalPartiesHiddenContainer');
        if (addContainer) {
            let html = '';
            // Additional complainants (index 1+)
            for (let i = 1; i < complainantsList.length; i++) {
                const p = complainantsList[i];
                const fn = [p.first_name, p.middle_name, p.last_name, p.suffix].filter(Boolean).join(' ');
                html += `
                    <input type="hidden" name="party_types[]" value="Complainant">
                    <input type="hidden" name="party_resident_ids[]" value="${escapeHtml(p.resident_id || '')}">
                    <input type="hidden" name="party_names[]" value="${escapeHtml(fn)}">
                    <input type="hidden" name="party_first_names[]" value="${escapeHtml(p.first_name || '')}">
                    <input type="hidden" name="party_middle_names[]" value="${escapeHtml(p.middle_name || '')}">
                    <input type="hidden" name="party_last_names[]" value="${escapeHtml(p.last_name || '')}">
                    <input type="hidden" name="party_suffixes[]" value="${escapeHtml(p.suffix || '')}">
                    <input type="hidden" name="party_contacts[]" value="${escapeHtml(p.contact_no || '')}">
                    <input type="hidden" name="party_addresses[]" value="${escapeHtml(p.address || '')}">
                    <input type="hidden" name="party_puroks[]" value="${escapeHtml(p.purok || '')}">
                    <input type="hidden" name="party_is_tenant[]" value="${escapeHtml(String(p.is_tenant ?? (p.purok === 'Non-Resident' ? '2' : '0')))}">
                    <input type="hidden" name="party_latitudes[]" value="${escapeHtml(p.home_latitude ?? p.latitude ?? '')}">
                    <input type="hidden" name="party_longitudes[]" value="${escapeHtml(p.home_longitude ?? p.longitude ?? '')}">
                `;
            }
            // Additional respondents (index 1+)
            for (let i = 1; i < respondentsList.length; i++) {
                const p = respondentsList[i];
                const fn = [p.first_name, p.middle_name, p.last_name, p.suffix].filter(Boolean).join(' ');
                html += `
                    <input type="hidden" name="party_types[]" value="Respondent">
                    <input type="hidden" name="party_resident_ids[]" value="${escapeHtml(p.resident_id || '')}">
                    <input type="hidden" name="party_names[]" value="${escapeHtml(fn)}">
                    <input type="hidden" name="party_first_names[]" value="${escapeHtml(p.first_name || '')}">
                    <input type="hidden" name="party_middle_names[]" value="${escapeHtml(p.middle_name || '')}">
                    <input type="hidden" name="party_last_names[]" value="${escapeHtml(p.last_name || '')}">
                    <input type="hidden" name="party_suffixes[]" value="${escapeHtml(p.suffix || '')}">
                    <input type="hidden" name="party_contacts[]" value="${escapeHtml(p.contact_no || '')}">
                    <input type="hidden" name="party_addresses[]" value="${escapeHtml(p.address || '')}">
                    <input type="hidden" name="party_puroks[]" value="${escapeHtml(p.purok || '')}">
                    <input type="hidden" name="party_is_tenant[]" value="${escapeHtml(String(p.is_tenant ?? (p.purok === 'Non-Resident' ? '2' : '0')))}">
                    <input type="hidden" name="party_latitudes[]" value="${escapeHtml(p.home_latitude ?? p.latitude ?? '')}">
                    <input type="hidden" name="party_longitudes[]" value="${escapeHtml(p.home_longitude ?? p.longitude ?? '')}">
                `;
            }
            addContainer.innerHTML = html;
        }
    }

    function getResidencyPillHtml(p) {
        const isTen = String(p?.is_tenant ?? (p?.purok === 'Non-Resident' ? '2' : '0'));
        if (isTen === '2' || p?.purok === 'Non-Resident') {
            return `<span class="party-role-pill" style="background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; font-size: 0.68rem;">${tr('Hindi Residente', 'Non-Resident')}</span>`;
        }
        if (isTen === '1') {
            return `<span class="party-role-pill" style="background: #eef2ff; color: #4338ca; border: 1px solid #c7d2fe; font-size: 0.68rem;">${tr('Residente • Nangungupahan', 'Resident • Tenant')}</span>`;
        }
        return `<span class="party-role-pill" style="background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; font-size: 0.68rem;">${tr('Residente', 'Resident')}</span>`;
    }

    function renderParties() {
        renderComplainants();
        renderRespondents();
        updateIntakeReview();
    }

    function renderComplainants() {
        const listEl = document.getElementById('complainantsSummaryList');
        if (!listEl) return;

        if (complainantsList.length === 0) {
            listEl.innerHTML = `
                <div class="party-empty-card" onclick="openPartyModal('complainant', 'add')" style="border-color:#bae6fd; background:#f0f9ff; color:#0369a1;">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg>
                    <div>
                        <strong>${tr('Wala pang nakatalang nagsusumbong', 'No complainant recorded yet')}</strong>
                        <div style="font-size: 0.78rem; color: #0284c7; margin-top:2px;">${tr('I-click ito o "+ Magdagdag ng Nagsusumbong" upang ilagay ang detalye', 'Click here or "+ Add Complainant" to fill in complainant details')}</div>
                    </div>
                </div>
            `;
        } else {
            listEl.innerHTML = complainantsList.map((c, idx) => {
                const initials = ((c.first_name?.[0] || '') + (c.last_name?.[0] || '')).toUpperCase() || 'C';
                const fullName = [c.first_name, c.middle_name, c.last_name, c.suffix].filter(Boolean).join(' ');
                const roleLabel = idx === 0
                    ? tr('Pangunahing Nagsusumbong', 'Primary Complainant')
                    : tr(`Karagdagang Nagsusumbong #${idx + 1}`, `Additional Complainant #${idx + 1}`);
                const rolePillClass = idx === 0 ? 'primary-complainant' : 'additional-party';

                const chips = [];
                if (c.contact_no) {
                    chips.push(`<span class="party-detail-chip"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg> Tel: ${escapeHtml(c.contact_no)}</span>`);
                }
                if (c.purok || c.address) {
                    const addrArr = [];
                    if (c.address) addrArr.push(c.address);
                    if (c.purok && (!c.address || !c.address.includes(c.purok))) addrArr.push(c.purok);
                    chips.push(`<span class="party-detail-chip"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg> ${escapeHtml(addrArr.join(', '))}</span>`);
                }
                const demo = [];
                if (c.age) demo.push(tr(`${escapeHtml(c.age)} taong gulang`, `${escapeHtml(c.age)} yrs old`));
                if (c.gender) demo.push(escapeHtml(c.gender));
                if (c.civil_status) demo.push(escapeHtml(c.civil_status));
                if (demo.length) {
                    chips.push(`<span class="party-detail-chip"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg> ${demo.join(' • ')}</span>`);
                }
                if (c.is_minor && c.guardian_name) {
                    chips.push(`<span class="party-detail-chip chip-accent">${tr('Menor de Edad (Guardian', 'Minor (Guardian')}: ${escapeHtml(c.guardian_name)}${c.guardian_relationship ? ' - ' + escapeHtml(c.guardian_relationship) : ''})</span>`);
                }

                return `
                    <div class="party-summary-card is-complainant-card">
                        <div class="party-summary-top">
                            <div class="party-summary-left">
                                <div class="party-avatar-badge is-complainant">${escapeHtml(initials)}</div>
                                <div class="party-summary-info">
                                    <div class="party-summary-title-row">
                                        <span class="party-summary-name">${escapeHtml(fullName)}</span>
                                        <span class="party-role-pill ${rolePillClass}">${roleLabel}</span>
                                        ${getResidencyPillHtml(c)}
                                    </div>
                                </div>
                            </div>
                            <div class="party-summary-actions">
                                <button type="button" class="btn-summary-action" onclick="openPartyModal('complainant', 'edit', ${idx})" title="${tr('I-edit ang Detalye', 'Edit Details')}">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                    <span>${tr('I-edit', 'Edit')}</span>
                                </button>
                                <button type="button" class="btn-summary-action remove-party-action" onclick="removeParty('complainant', ${idx})" title="${tr('Alisin ang Partido', 'Remove Party')}">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                                    <span>${tr('Alisin', 'Remove')}</span>
                                </button>
                            </div>
                        </div>
                        ${chips.length ? `<div class="party-summary-details">${chips.join('')}</div>` : ''}
                    </div>
                `;
            }).join('');
        }

        const addBtn = document.getElementById('btnAddComplainantModal');
        const isMultiple = document.getElementById('chkMultipleComplainants')?.checked;
        if (addBtn) {
            if (complainantsList.length === 0) {
                addBtn.style.display = 'inline-flex';
                addBtn.textContent = tr('+ Magdagdag ng Nagsusumbong', '+ Add Complainant');
            } else if (isMultiple) {
                addBtn.style.display = 'inline-flex';
                addBtn.textContent = tr('+ Magdagdag ng Isa Pang Nagsusumbong', '+ Add Another Complainant');
            } else {
                addBtn.style.display = 'none';
            }
        }
    }

    function renderRespondents() {
        const listEl = document.getElementById('respondentsSummaryList');
        if (!listEl) return;

        if (respondentsList.length === 0) {
            listEl.innerHTML = `
                <div class="party-empty-card" onclick="openPartyModal('respondent', 'add')" style="border-color:#fecaca; background:#fff1f2; color:#be123c;">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="17" y1="8" x2="23" y2="14"/><line x1="23" y1="8" x2="17" y2="14"/></svg>
                    <div>
                        <strong>${tr('Wala pang nakatalang inirereklamo', 'No respondent recorded yet')}</strong>
                        <div style="font-size: 0.78rem; color: #be123c; margin-top:2px;">${tr('I-click ito o "+ Magdagdag ng Inirereklamo" upang ilagay ang detalye', 'Click here or "+ Add Respondent" to fill in respondent details')}</div>
                    </div>
                </div>
            `;
        } else {
            listEl.innerHTML = respondentsList.map((r, idx) => {
                const cleanLast = (r.last_name && String(r.last_name).trim() !== '-') ? String(r.last_name).trim() : '';
                const initials = ((r.first_name?.[0] || '') + (cleanLast?.[0] || '')).toUpperCase() || 'R';
                const fullName = [r.first_name, r.middle_name, cleanLast, r.suffix].filter(Boolean).join(' ');
                const roleLabel = idx === 0
                    ? tr('Pangunahing Inirereklamo', 'Primary Respondent')
                    : tr(`Karagdagang Inirereklamo #${idx + 1}`, `Additional Respondent #${idx + 1}`);
                const rolePillClass = idx === 0 ? 'primary-respondent' : 'additional-party';

                const chips = [];
                if (r.contact_unknown) {
                    chips.push(`<span class="party-detail-chip">${tr('Tel: Hindi Alam ang Numero', 'Tel: Contact Unknown')}</span>`);
                } else if (r.contact_no) {
                    chips.push(`<span class="party-detail-chip"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72 12.84 12.84 0 0 0 .7 2.81 2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45 12.84 12.84 0 0 0 2.81.7A2 2 0 0 1 22 16.92z"></path></svg> Tel: ${escapeHtml(r.contact_no)}</span>`);
                }
                if (r.purok || r.address) {
                    const addrArr = [];
                    if (r.address) addrArr.push(r.address);
                    if (r.purok && (!r.address || !r.address.includes(r.purok))) addrArr.push(r.purok);
                    chips.push(`<span class="party-detail-chip"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg> ${escapeHtml(addrArr.join(', '))}</span>`);
                }
                const demo = [];
                if (r.birth_unknown) {
                    demo.push(tr('Hindi Alam ang Kapanganakan', 'Birthdate Unknown'));
                } else if (r.age) {
                    demo.push(tr(`${escapeHtml(r.age)} taong gulang`, `${escapeHtml(r.age)} yrs old`));
                }
                if (r.gender) demo.push(escapeHtml(r.gender));
                if (r.civil_status) demo.push(escapeHtml(r.civil_status));
                if (demo.length) {
                    chips.push(`<span class="party-detail-chip"><svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path><circle cx="12" cy="7" r="4"></circle></svg> ${demo.join(' • ')}</span>`);
                }
                if (r.is_minor && r.guardian_name) {
                    chips.push(`<span class="party-detail-chip chip-accent">${tr('Menor de Edad (Guardian', 'Minor (Guardian')}: ${escapeHtml(r.guardian_name)}${r.guardian_relationship ? ' - ' + escapeHtml(r.guardian_relationship) : ''})</span>`);
                }

                const exceptionPill = (r.purok === "Non-Resident" || r.is_tenant === "2") && r.kp_jurisdiction_exception 
                    ? `<span class="party-role-pill" style="background: #fef3c7; color: #92400e; border: 1px solid #fde68a; font-size: 0.68rem;">${tr('Eksepsiyon sa KP Sec. 409(c/d)', 'KP Sec. 409(c/d) Exception')}</span>` 
                    : '';

                return `
                    <div class="party-summary-card is-respondent-card">
                        <div class="party-summary-top">
                            <div class="party-summary-left">
                                <div class="party-avatar-badge is-respondent">${escapeHtml(initials)}</div>
                                <div class="party-summary-info">
                                    <div class="party-summary-title-row">
                                        <span class="party-summary-name">${escapeHtml(fullName)}</span>
                                        <span class="party-role-pill ${rolePillClass}">${roleLabel}</span>
                                        ${getResidencyPillHtml(r)}
                                        ${exceptionPill}
                                    </div>
                                </div>
                            </div>
                            <div class="party-summary-actions">
                                <button type="button" class="btn-summary-action" onclick="openPartyModal('respondent', 'edit', ${idx})" title="${tr('I-edit ang Detalye', 'Edit Details')}">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                    <span>${tr('I-edit', 'Edit')}</span>
                                </button>
                                <button type="button" class="btn-summary-action remove-party-action" onclick="removeParty('respondent', ${idx})" title="${tr('Alisin ang Partido', 'Remove Party')}">
                                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
                                    <span>${tr('Alisin', 'Remove')}</span>
                                </button>
                            </div>
                        </div>
                        ${chips.length ? `<div class="party-summary-details">${chips.join('')}</div>` : ''}
                    </div>
                `;
            }).join('');
        }

        const addBtn = document.getElementById('btnAddRespondentModal');
        const isMultiple = document.getElementById('chkMultipleRespondents')?.checked;
        if (addBtn) {
            if (respondentsList.length === 0) {
                addBtn.style.display = 'inline-flex';
                addBtn.textContent = tr('+ Magdagdag ng Inirereklamo', '+ Add Respondent');
            } else if (isMultiple) {
                addBtn.style.display = 'inline-flex';
                addBtn.textContent = tr('+ Magdagdag ng Isa Pang Inirereklamo', '+ Add Another Respondent');
            } else {
                addBtn.style.display = 'none';
            }
        }
    }

    // Multiple Checkbox Listeners
    const chkMultComp = document.getElementById('chkMultipleComplainants');
    if (chkMultComp) {
        if (complainantsList.length > 1) chkMultComp.checked = true;
        chkMultComp.addEventListener('change', () => {
            if (!chkMultComp.checked && complainantsList.length > 1) {
                if (confirm(tr(
                    'Ang pag-alis ng tsek sa maraming nagsusumbong ay magpapanatili lamang sa pangunahing nagsusumbong. Magpatuloy?',
                    'Unchecking multiple complainants will keep only the primary complainant. Continue?'
                ))) {
                    complainantsList = complainantsList.slice(0, 1);
                    syncHiddenPartyInputs();
                    renderParties();
                } else {
                    chkMultComp.checked = true;
                }
            } else {
                renderComplainants();
            }
        });
    }

    const chkMultResp = document.getElementById('chkMultipleRespondents');
    if (chkMultResp) {
        if (respondentsList.length > 1) chkMultResp.checked = true;
        chkMultResp.addEventListener('change', () => {
            if (!chkMultResp.checked && respondentsList.length > 1) {
                if (confirm(tr(
                    'Ang pag-alis ng tsek sa maraming inirereklamo ay magpapanatili lamang sa pangunahing inirereklamo. Magpatuloy?',
                    'Unchecking multiple respondents will keep only the primary respondent. Continue?'
                ))) {
                    respondentsList = respondentsList.slice(0, 1);
                    syncHiddenPartyInputs();
                    renderParties();
                } else {
                    chkMultResp.checked = true;
                }
            } else {
                renderRespondents();
            }
        });
    }

    // Initial render of parties
    renderParties();
    syncHiddenPartyInputs();

    // ── Real-Time Duplicate Complaint Check ──
    let dupTimeout = null;
    let potentialDuplicatesDetected = false;
    function triggerDuplicateCheck() {
        clearTimeout(dupTimeout);
        dupTimeout = setTimeout(runDuplicateCheck, 400);
    }

    async function runDuplicateCheck() {
        const compId = document.getElementById('complainantResidentId')?.value?.trim();
        const respId = document.getElementById('respondentResidentId')?.value?.trim();
        const compFirst = document.getElementById('complainantFirstName')?.value?.trim() || '';
        const compLast = document.getElementById('complainantLastName')?.value?.trim() || '';
        const respFirst = document.getElementById('respondentFirstName')?.value?.trim() || '';
        const respLast = document.getElementById('respondentLastName')?.value?.trim() || '';

        const banner = document.getElementById('duplicateComplaintBanner');
        const list = document.getElementById('duplicateComplaintList');
        if (!banner || !list) return;

        if ((!compId && (!compFirst || !compLast)) || (!respId && (!respFirst || !respLast))) {
            banner.style.display = 'none';
            list.innerHTML = '';
            potentialDuplicatesDetected = false;
            return;
        }

        const title = document.getElementById('complaintTitle')?.value?.trim() || '';
        const dt = document.getElementById('incidentDateTime')?.value?.trim() || '';
        const incDate = dt.includes('T') ? dt.split('T')[0] : dt;

        try {
            const params = new URLSearchParams();
            if (compId) params.append('complainant_resident_id', compId);
            if (respId) params.append('respondent_resident_id', respId);
            if (compFirst) params.append('complainant_first_name', compFirst);
            if (compLast) params.append('complainant_last_name', compLast);
            if (respFirst) params.append('respondent_first_name', respFirst);
            if (respLast) params.append('respondent_last_name', respLast);
            if (title) params.append('complaint_title', title);
            if (incDate) params.append('incident_date', incDate);

            const resp = await fetch(`../../../backend/api/complaints/check-duplicate.php?${params.toString()}`);
            const data = await resp.json();
            if (data && data.has_duplicate && data.duplicates && data.duplicates.length > 0) {
                list.innerHTML = data.duplicates.map(d => `
                    <li>
                        <strong>${escapeHtml(d.complaint_number || 'No Case #')}</strong>:
                        ${escapeHtml(d.complaint_title)}
                        <span class="badge-lifecycle-paanyaya" style="font-size:0.75rem;padding:1px 6px;margin-left:4px;">${escapeHtml(d.status)}</span>
                        <span style="color:#64748b;font-size:0.75rem;">(Incident: ${escapeHtml(d.incident_date || 'N/A')})</span>
                        <a href="complaint-details.php?id=${d.complaint_id}" target="_blank" class="duplicate-warning-link" style="margin-left:6px;">View Record &rarr;</a>
                    </li>
                `).join('');
                banner.style.display = 'block';
                potentialDuplicatesDetected = true;
            } else {
                banner.style.display = 'none';
                list.innerHTML = '';
                potentialDuplicatesDetected = false;
                const acknowledgement = document.getElementById('duplicateAcknowledged');
                if (acknowledgement) acknowledgement.checked = false;
            }
        } catch (err) {
            console.warn('Duplicate check error:', err);
        }
    }

    document.getElementById('dismissDuplicateBanner')?.addEventListener('click', () => {
        const banner = document.getElementById('duplicateComplaintBanner');
        if (banner) banner.style.display = 'none';
    });
    document.getElementById('complaintTitle')?.addEventListener('input', triggerDuplicateCheck);
    document.getElementById('incidentDateTime')?.addEventListener('change', triggerDuplicateCheck);

    // ── Time & Future Date Helpers ──
    const dtField = document.getElementById('incidentDateTime');
    const lblDtField = document.getElementById('lblIncidentDateTime');
    const futureNotice = document.getElementById('futureDateNotice');
    function getLocalMaxDateTime(isDateOnly) {
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        const datePart = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
        return isDateOnly ? datePart : `${datePart}T${pad(now.getHours())}:${pad(now.getMinutes())}`;
    }
    function checkFutureDate() {
        if (!dtField || !futureNotice) return true;
        const isDateOnly = dtField.type === 'date';
        dtField.max = getLocalMaxDateTime(isDateOnly);
        const val = dtField.value;
        if (!val) {
            futureNotice.style.display = 'none';
            dtField.setCustomValidity('');
            return true;
        }
        const now = new Date();
        let isFuture = false;
        if (isDateOnly && /^\d{4}-\d{2}-\d{2}$/.test(val)) {
            const todayStr = getLocalMaxDateTime(true);
            isFuture = val > todayStr;
        } else {
            const selDate = new Date(val);
            isFuture = !Number.isNaN(selDate.getTime()) && selDate > now;
        }
        futureNotice.style.display = isFuture ? 'block' : 'none';
        dtField.setCustomValidity(isFuture ? tr('Ang petsa at oras ng insidente ay hindi maaaring nasa hinaharap.', 'Incident date and time cannot be in the future.') : '');
        return !isFuture;
    }
    if (dtField) {
        dtField.addEventListener('change', checkFutureDate);
        dtField.addEventListener('input', checkFutureDate);
        checkFutureDate();
    }

    const timeUnknownCheck = document.getElementById('isTimeUnknown');
    const timeApproxCheck  = document.getElementById('isTimeApproximate');

    function syncDateTimeInputs() {
        if (!dtField || dtField.type === 'hidden') return;
        if (timeUnknownCheck && timeUnknownCheck.checked) {
            if (lblDtField) lblDtField.innerHTML = `${tr('Petsa ng Insidente (Hindi Alam ang Eksaktong Oras)', 'Incident Date (Exact Time Unknown)')} <span class="required-mark">*</span>`;
            const currVal = dtField.value;
            if (currVal && currVal.includes('T')) {
                dtField.value = currVal.split('T')[0];
            }
            dtField.type = 'date';
            if (timeApproxCheck) {
                timeApproxCheck.checked = false;
                timeApproxCheck.disabled = true;
            }
        } else {
            if (lblDtField) lblDtField.innerHTML = `${tr('Petsa at Oras ng Insidente', 'Incident Date &amp; Time')} <span class="required-mark">*</span>`;
            const currVal = dtField.value;
            dtField.type = 'datetime-local';
            if (currVal && !currVal.includes('T') && currVal.length === 10) {
                dtField.value = currVal + 'T12:00';
            }
            if (timeApproxCheck) {
                timeApproxCheck.disabled = false;
            }
        }
        checkFutureDate();
    }

    if (timeUnknownCheck) {
        timeUnknownCheck.addEventListener('change', syncDateTimeInputs);
        if (timeUnknownCheck.checked) {
            syncDateTimeInputs();
        }
    }

    if (timeApproxCheck) {
        timeApproxCheck.addEventListener('change', () => {
            if (timeApproxCheck.checked && timeUnknownCheck && timeUnknownCheck.checked) {
                timeUnknownCheck.checked = false;
                syncDateTimeInputs();
            }
        });
    }

    // ── Formal Complaint Document (KP Form 7) Upload Handling ──
    const kp7Input = document.getElementById('scannedKp7Input');
    const kp7DropZone = document.getElementById('kp7DropZone');
    const btnBrowseKp7 = document.getElementById('btnBrowseKp7');
    const kp7Preview = document.getElementById('kp7SelectedPreview');
    const kp7FileName = document.getElementById('kp7FileName');
    const kp7FileTypeBadge = document.getElementById('kp7FileTypeBadge');
    const kp7FileSize = document.getElementById('kp7FileSize');
    const kp7ThumbWrap = document.getElementById('kp7ThumbWrap');
    const kp7Badge = document.getElementById('kp7DocStatusBadge');
    const kp7Alert = document.getElementById('kp7UploadAlert');
    const btnReplaceKp7 = document.getElementById('btnReplaceKp7');
    const btnRemoveKp7 = document.getElementById('btnRemoveKp7');
    const btnPreviewModal = document.getElementById('btnPreviewKp7Modal');
    const kp7Modal = document.getElementById('kp7DocPreviewModal');
    const kp7ModalBody = document.getElementById('kp7ModalBody');

    let currentKp7File = null;
    let currentKp7Url = null;

    let currentDocZoom = 1.0;
    let currentDocRotation = 0;

    function applyDocViewerTransforms() {
        const img = document.getElementById('docViewerImg');
        const zoomText = document.getElementById('docViewerZoomDisplay');
        if (img) {
            img.style.transform = `scale(${currentDocZoom}) rotate(${currentDocRotation}deg)`;
        }
        if (zoomText) {
            zoomText.textContent = `${Math.round(currentDocZoom * 100)}%`;
        }
    }

    function renderDocumentInLeftViewer(file, url) {
        const emptyState = document.getElementById('docViewerEmpty');
        const pdfFrame   = document.getElementById('docViewerPdf');
        const imgWrapper = document.getElementById('docViewerImgWrapper');
        const img        = document.getElementById('docViewerImg');
        const statusText = document.getElementById('docViewerStatusText');
        const fileNameEl = document.getElementById('docViewerFileName');

        const floatingScan = document.getElementById('docFloatingScanBar');
        if (!file || !url) {
            if (emptyState) emptyState.style.display = 'block';
            if (pdfFrame) { pdfFrame.style.display = 'none'; pdfFrame.src = ''; }
            if (imgWrapper) { imgWrapper.style.display = 'none'; }
            if (statusText) statusText.textContent = 'No document loaded';
            if (fileNameEl) fileNameEl.textContent = 'Waiting for document...';
            if (floatingScan) floatingScan.style.display = 'none';
            return;
        }
        if (floatingScan) floatingScan.style.display = 'flex';

        const ext = file.name.split('.').pop().toLowerCase();
        if (emptyState) emptyState.style.display = 'none';
        if (fileNameEl) fileNameEl.textContent = file.name;
        if (statusText) statusText.textContent = `${ext.toUpperCase()} (${formatFileSize(file.size)})`;

        currentDocZoom = 1.0;
        currentDocRotation = 0;
        applyDocViewerTransforms();

        if (ext === 'pdf') {
            if (imgWrapper) imgWrapper.style.display = 'none';
            if (pdfFrame) {
                pdfFrame.style.display = 'block';
                pdfFrame.src = url;
            }
        } else {
            if (pdfFrame) {
                pdfFrame.style.display = 'none';
                pdfFrame.src = '';
            }
            if (imgWrapper && img) {
                imgWrapper.style.display = 'flex';
                img.src = url;
            }
        }
    }

    document.getElementById('btnDocZoomIn')?.addEventListener('click', () => {
        currentDocZoom = Math.min(currentDocZoom + 0.25, 4.0);
        applyDocViewerTransforms();
    });
    document.getElementById('btnDocZoomOut')?.addEventListener('click', () => {
        currentDocZoom = Math.max(currentDocZoom - 0.25, 0.5);
        applyDocViewerTransforms();
    });
    document.getElementById('btnDocRotate')?.addEventListener('click', () => {
        currentDocRotation = (currentDocRotation + 90) % 360;
        applyDocViewerTransforms();
    });
    document.getElementById('btnDocReset')?.addEventListener('click', () => {
        currentDocZoom = 1.0;
        currentDocRotation = 0;
        applyDocViewerTransforms();
    });
    document.getElementById('btnTriggerUploadFromViewer')?.addEventListener('click', () => {
        document.getElementById('scannedKp7Input')?.click();
    });

    function handleKp7FileSelection(file) {
        if (!file) return;
        if (kp7Alert) { kp7Alert.style.display = 'none'; kp7Alert.textContent = ''; }

        const maxBytes = 25 * 1024 * 1024;
        const allowedExts = ['pdf', 'jpg', 'jpeg', 'png'];
        const ext = file.name.split('.').pop().toLowerCase();

        if (file.size > maxBytes) {
            if (kp7Alert) {
                kp7Alert.textContent = `File exceeds 25 MB limit (${(file.size / (1024*1024)).toFixed(1)} MB). Please select a smaller scan.`;
                kp7Alert.style.display = 'block';
            }
            return;
        }
        if (!allowedExts.includes(ext)) {
            if (kp7Alert) {
                kp7Alert.textContent = `Format .${ext} is not allowed. Only PDF, JPG, JPEG, and PNG files are accepted.`;
                kp7Alert.style.display = 'block';
            }
            return;
        }

        currentKp7File = file;
        if (currentKp7Url) URL.revokeObjectURL(currentKp7Url);
        currentKp7Url = URL.createObjectURL(file);

        if (kp7FileName) kp7FileName.textContent = file.name;
        if (kp7FileTypeBadge) kp7FileTypeBadge.textContent = ext.toUpperCase();
        if (kp7FileSize) kp7FileSize.textContent = formatFileSize(file.size);

        if (kp7ThumbWrap) {
            if (['jpg', 'jpeg', 'png'].includes(ext)) {
                kp7ThumbWrap.innerHTML = `<img src="${currentKp7Url}" class="kp7-preview-thumb" alt="Preview">`;
            } else {
                kp7ThumbWrap.innerHTML = `<div class="kp7-preview-icon">PDF</div>`;
            }
        }

        if (kp7DropZone) kp7DropZone.style.display = 'none';
        if (kp7Preview) kp7Preview.style.display = 'flex';
        if (kp7Badge) {
            kp7Badge.className = 'badge-doc-status badge-doc-uploaded';
            kp7Badge.textContent = 'Scan Uploaded';
        }

        if (typeof window.onKp7ScanAttachedForTrack === 'function') {
            window.onKp7ScanAttachedForTrack(true);
        }

        renderDocumentInLeftViewer(file, currentKp7Url);
    }

    function resetKp7Selection() {
        currentKp7File = null;
        if (currentKp7Url) {
            URL.revokeObjectURL(currentKp7Url);
            currentKp7Url = null;
        }
        if (kp7Input) kp7Input.value = '';
        if (kp7Preview) kp7Preview.style.display = 'none';
        if (kp7DropZone) kp7DropZone.style.display = 'block';
        if (kp7Badge) {
            kp7Badge.className = 'badge-doc-status badge-doc-no-scan';
            kp7Badge.textContent = 'No Scan Uploaded';
        }
        if (kp7Alert) {
            kp7Alert.style.display = 'none';
            kp7Alert.textContent = '';
        }

        if (typeof window.onKp7ScanAttachedForTrack === 'function') {
            window.onKp7ScanAttachedForTrack(false);
        }

        renderDocumentInLeftViewer(null, null);
    }

    if (btnBrowseKp7 && kp7Input) {
        btnBrowseKp7.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            kp7Input.click();
        });
    }
    if (kp7DropZone && kp7Input) {
        kp7DropZone.addEventListener('click', (e) => {
            if (e.target !== btnBrowseKp7) {
                kp7Input.click();
            }
        });
        ['dragenter', 'dragover'].forEach(name => {
            kp7DropZone.addEventListener(name, (e) => {
                e.preventDefault();
                e.stopPropagation();
                kp7DropZone.classList.add('dragover');
            });
        });
        ['dragleave', 'dragend', 'drop'].forEach(name => {
            kp7DropZone.addEventListener(name, (e) => {
                e.preventDefault();
                e.stopPropagation();
                kp7DropZone.classList.remove('dragover');
            });
        });
        kp7DropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            e.stopPropagation();
            kp7DropZone.classList.remove('dragover');
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                const file = e.dataTransfer.files[0];
                const dt = new DataTransfer();
                dt.items.add(file);
                kp7Input.files = dt.files;
                handleKp7FileSelection(file);
            }
        });
    }

    if (kp7Input) {
        kp7Input.addEventListener('change', () => {
            if (kp7Input.files && kp7Input.files.length > 0) {
                handleKp7FileSelection(kp7Input.files[0]);
            }
        });
    }

    if (btnReplaceKp7 && kp7Input) {
        btnReplaceKp7.addEventListener('click', () => kp7Input.click());
    }
    if (btnRemoveKp7) {
        btnRemoveKp7.addEventListener('click', resetKp7Selection);
    }

    // Preview Modal
    if (btnPreviewModal && kp7Modal && kp7ModalBody) {
        btnPreviewModal.addEventListener('click', () => {
            if (!currentKp7Url || !currentKp7File) return;
            const ext = currentKp7File.name.split('.').pop().toLowerCase();
            if (['jpg', 'jpeg', 'png'].includes(ext)) {
                kp7ModalBody.innerHTML = `<img src="${currentKp7Url}" style="max-width:100%; max-height:70vh; object-fit:contain; border-radius:6px; box-shadow:0 4px 6px rgba(0,0,0,0.1);" alt="KP Form 7 Preview">`;
            } else {
                kp7ModalBody.innerHTML = `<iframe src="${currentKp7Url}" style="width:100%; height:70vh; border:none; border-radius:6px;"></iframe>`;
            }
            kp7Modal.style.display = 'flex';
        });
    }

    ['btnCloseKp7PreviewModal', 'btnCloseKp7PreviewModalBtn'].forEach(id => {
        document.getElementById(id)?.addEventListener('click', () => {
            if (kp7Modal) kp7Modal.style.display = 'none';
        });
    });
    if (kp7Modal) {
        kp7Modal.addEventListener('click', (e) => {
            if (e.target === kp7Modal) kp7Modal.style.display = 'none';
        });
    }

    // ── Modern Stepper Controller (Matching Reference UI, Narrative-First Order) ──
    function getWizardStepMeta(step) {
        const meta = {
            1: {
                title: tr('Salaysay', 'Narrative'),
                desc: tr(
                    IS_RESIDENT_PORTAL ? 'Ilahad ang nangyari gamit ang iyong sariling mga salita at kumpirmahin ang paksa ng sumbong.' : 'Record what happened in the order it occurred so AI can assist with classification.',
                    IS_RESIDENT_PORTAL ? 'Describe what happened in your own words and confirm the concern subject.' : 'Record what happened in the order it occurred so AI can assist with classification.'
                )
            },
            2: {
                title: tr('Kailan at saan', 'When and where'),
                desc: tr('Kumpirmahin ang petsa, oras, at lugar na binanggit sa salaysay.', 'Confirm the date, time, and place described in the narrative.')
            },
            3: {
                title: tr('Mga taong sangkot', 'People involved'),
                desc: tr('Magdagdag o tiyakin ang mga nagsusumbong, inirereklamo, at mga saksi.', 'Add and manage all dispute participants cleanly without cluttering the screen.')
            },
            4: {
                title: IS_RESIDENT_PORTAL
                    ? tr('Halaga at ebidensya', 'Damages & evidence')
                    : tr('Hinihinging aksyon at ebidensya', 'Requested outcome & evidence'),
                desc: IS_RESIDENT_PORTAL
                    ? tr('Ilagay ang tinatayang halaga kung mayroon at maglakip ng anumang sumusuportang ebidensya.', 'Enter any estimated monetary claim and attach supporting evidence.')
                    : tr('Sabihin sa amin kung anong solusyon ang hinihingi mo at maglakip ng anumang ebidensya.', 'Record what outcome is requested and attach any available supporting evidence.')
            },
            5: {
                title: tr('Suriin at isumite', 'Review and submit'),
                desc: tr(
                    IS_RESIDENT_PORTAL ? 'Suriin ang iyong buod ng barangay blotter bago isumite.' : 'Check the details, select the complaint classification, and submit the walk-in complaint.',
                    IS_RESIDENT_PORTAL ? 'Review your barangay blotter summary before submitting.' : 'Check the details, select the complaint classification, and submit the walk-in complaint.'
                )
            }
        };
        return meta[step] || null;
    }

    let currentWizardStep = 1;
    const totalWizardSteps = 5;

    function validateStep(step) {
        if (step === 1) {
            const narrative = (document.getElementById('narrative')?.value || '').trim();
            if (!narrative || narrative.length < 10) {
                window.agapNotify?.(tr('Pakilagay ang salaysay ng pangyayari (hindi bababa sa 10 letra).', 'Please provide the incident narrative (at least 10 characters).'), 'error');
                document.getElementById('narrative')?.focus();
                return false;
            }
            if (IS_RESIDENT_PORTAL) {
                const titleInputEl = document.getElementById('complaintTitle');
                let title = (titleInputEl?.value || '').trim();
                if (!title && typeof buildLocalBlotterTitle === 'function' && narrative.length >= 15 && !isTitleUserCustomized) {
                    const quickTitle = buildLocalBlotterTitle(narrative);
                    if (quickTitle && typeof applySuggestedTitleValue === 'function') {
                        applySuggestedTitleValue(
                            quickTitle,
                            'local',
                            tr('⚡ Awtomatikong binuo mula sa salaysay', '⚡ Auto-labeled from narrative')
                        );
                        title = quickTitle;
                    }
                }
                if (!title) {
                    window.agapNotify?.(tr('Pakilagay ang Paksa o Maikling Pamagat ng iyong sumbong.', 'Please enter a Concern Subject / Brief Title for your concern.'), 'error');
                    titleInputEl?.focus();
                    return false;
                }
            }
            return true;
        } else if (step === 2) {
            const dt = document.getElementById('incidentDateTime')?.value;
            if (!dt) {
                window.agapNotify?.(tr('Pakilagay ang petsa at oras ng insidente.', 'Please provide the incident date and time.'), 'error');
                document.getElementById('incidentDateTime')?.focus();
                return false;
            }
            if (!checkFutureDate()) {
                window.agapNotify?.(tr('Ang petsa at oras ng insidente ay hindi maaaring nasa hinaharap.', 'Incident date and time cannot be in the future.'), 'error');
                document.getElementById('incidentDateTime')?.focus();
                return false;
            }
            const street = (document.getElementById('incidentStreet')?.value || '').trim();
            if (!street) {
                window.agapNotify?.(tr('Pakilagay ang kalye / palatandaan ng insidente.', 'Please provide the street address / landmark of the incident.'), 'error');
                document.getElementById('incidentStreet')?.focus();
                return false;
            }
            return true;
        } else if (step === 3) {
            if (!complainantsList || complainantsList.length === 0) {
                window.agapNotify?.(tr('Magdagdag ng kahit isang nagsusumbong.', 'Please add at least one complainant.'), 'error');
                window.openPartyModal('complainant', 'add');
                return false;
            }
            syncHiddenPartyInputs();
            const compPurokVal = (document.getElementById('complainantPurok')?.value || '').trim();
            const compAddrVal = (document.getElementById('complainantAddress')?.value || '').trim();
            if (!compPurokVal || !compAddrVal) {
                window.agapNotify?.(tr(
                    'Pakilagay ang kumpletong detalye ng paninirahan ng nagsusumbong (Purok/Lugar at Address sa Kalye).',
                    'Please complete the complainant residence details (Purok/Area and Street Address).'
                ), 'error');
                window.openPartyModal('complainant', 'edit', 0);
                return false;
            }
            if (!respondentsList || respondentsList.length === 0) {
                window.agapNotify?.(tr('Magdagdag ng kahit isang inirereklamo.', 'Please add at least one respondent.'), 'error');
                window.openPartyModal('respondent', 'add');
                return false;
            }
            return true;
        } else if (step === 4) {
            return true;
        } else if (step === 5) {
            const primaryCatInputEl = document.getElementById('primaryCategoryInput');
            if (primaryCatInputEl) {
                const cat = (primaryCatInputEl.value || '').trim();
                if (!cat) {
                    window.agapNotify?.(tr('Pumili o maglagay ng Kategorya ng Reklamo.', 'Please enter or select a Complaint Category.'), 'error');
                    primaryCatInputEl.focus();
                    return false;
                }
            }
            if (window.isSafeSpacesCategorySelected && window.isSafeSpacesCategorySelected()) {
                if (document.getElementById('chkRepeatOffenseVawc')?.checked) {
                    window.agapNotify?.(tr(
                        'Hurisdiksyon ng VAWC / PNP: Ang ika-2 at ika-3 paglabag sa ilalim ng Safe Spaces Act (R.A. 11313) ay hindi maaaring i-docket sa mediation ng Lupon. Direktang idulog ito sa Barangay VAWC Desk o PNP WCPD.',
                        'VAWC / PNP Jurisdiction: 2nd and 3rd offenses under the Safe Spaces Act (R.A. 11313) cannot be docketed for Lupon mediation. Route this case directly to the Barangay VAWC Desk or PNP WCPD.'
                    ), 'error');
                    return false;
                }
                if (!document.getElementById('chkFirstOffenseCatcalling')?.checked) {
                    window.agapNotify?.(tr(
                        'Kinakailangang Kumpirmasyon: Kumpirmahin ang "1st Offense Only (Catcalling/Whistling)" upang magpatuloy, o ilipat sa VAWC/PNP.',
                        'Mandatory Verification Required: Confirm "1st Offense Only (Catcalling/Whistling)" to proceed, or route 2nd/3rd offenses to VAWC/PNP.'
                    ), 'error');
                    document.getElementById('chkFirstOffenseCatcalling')?.focus();
                    return false;
                }
            }
            const titleEl = document.getElementById('complaintTitle');
            const title = (titleEl?.value || '').trim();
            if (titleEl && !title) {
                if (IS_RESIDENT_PORTAL) {
                    window.setWizardStep?.(1);
                }
                window.agapNotify?.(tr('Pakilagay ang Paksa o Pamagat ng Sumbong.', 'Please enter the Complaint Title / Specific Nature.'), 'error');
                titleEl.focus();
                return false;
            }
            return true;
        }
        return true;
    }

    function updateStep5ReviewSummary() {
        const primaryCatEl = document.getElementById('primaryCategoryInput');
        const cat = primaryCatEl?.value?.trim() || '—';
        const type = document.getElementById('caseType')?.value || 'Civil';
        const title = document.getElementById('complaintTitle')?.value?.trim() || '';
        const catEl = document.getElementById('revCategoryTitle');
        if (catEl) {
            catEl.textContent = primaryCatEl
                ? `${cat} • ${type}${title ? ' — "' + title + '"' : ''}`
                : (title || tr('Wala pang nakalagay na paksa', 'No concern subject entered'));
        }

        const dt = document.getElementById('incidentDateTime')?.value || '';
        const street = document.getElementById('incidentStreet')?.value?.trim() || '';
        const purok = document.getElementById('incidentPurok')?.value || 'Tumana';
        const incEl = document.getElementById('revIncidentInfo');
        if (incEl) {
            const parsedDt = dt ? new Date(dt.includes('T') ? dt : dt + 'T00:00') : null;
            let formattedDt = dt ? dt.replace('T', ' ') : tr('Hindi nakasaad', 'Not specified');
            if (parsedDt && !Number.isNaN(parsedDt.getTime())) {
                formattedDt = parsedDt.toLocaleDateString(isTlLang() ? 'fil-PH' : 'en-PH', { dateStyle: 'medium' });
                if (document.getElementById('isTimeUnknown')?.checked) {
                    formattedDt += tr(' (hindi alam ang oras)', ' (time unknown)');
                } else if (dt.includes('T')) {
                    formattedDt += ' · ' + parsedDt.toLocaleTimeString('en-PH', { timeStyle: 'short' });
                    if (document.getElementById('isTimeApproximate')?.checked) {
                        formattedDt += tr(' (tinatayang oras)', ' (approximate)');
                    }
                }
            }
            const rawParts = [street, purok, 'Tumana, Marikina City'].filter(Boolean);
            const locParts = [];
            rawParts.forEach((seg) => {
                const cleanSeg = String(seg).trim().replace(/^,+|,+$/g, '');
                if (!cleanSeg) return;
                const curJoined = locParts.join(', ').toLowerCase();
                if (!curJoined.includes(cleanSeg.toLowerCase())) {
                    locParts.push(cleanSeg);
                }
            });
            incEl.textContent = `${formattedDt} — ${locParts.join(', ')}`;
        }

        const compEl = document.getElementById('revComplainants');
        if (compEl) {
            if (complainantsList && complainantsList.length > 0) {
                compEl.innerHTML = complainantsList.map((c) => {
                    const name = [c.first_name, c.middle_name, c.last_name, c.suffix].filter(Boolean).join(' ');
                    const pill = (typeof getResidencyPillHtml === 'function') ? getResidencyPillHtml(c) : '';
                    return `<div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:2px;"><span>${escapeHtmlLocal(name)}</span>${pill}</div>`;
                }).join('');
            } else {
                compEl.textContent = tr('Walang nakatala', 'None recorded');
            }
        }

        const respEl = document.getElementById('revRespondents');
        if (respEl) {
            if (respondentsList && respondentsList.length > 0) {
                respEl.innerHTML = respondentsList.map((r) => {
                    const name = [r.first_name, r.middle_name, r.last_name, r.suffix].filter(Boolean).join(' ');
                    const pill = (typeof getResidencyPillHtml === 'function') ? getResidencyPillHtml(r) : '';
                    return `<div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap; margin-bottom:2px;"><span>${escapeHtmlLocal(name)}</span>${pill}</div>`;
                }).join('');
            } else {
                respEl.textContent = tr('Walang nakatala', 'None recorded');
            }
        }

        const narrativeRevEl = document.getElementById('revBlotterNarrative');
        if (narrativeRevEl) {
            const narrativeTxt = (document.getElementById('narrative')?.value || '').trim();
            narrativeRevEl.textContent = narrativeTxt || tr('Walang nakalagay na salaysay', 'No narrative entered');
        }

        const claimRevEl = document.getElementById('revBlotterClaim');
        if (claimRevEl) {
            const rawClaim = document.getElementById('offenseFineMax')?.value?.trim() || '';
            const numClaim = parseFloat(rawClaim);
            if (rawClaim !== '' && !Number.isNaN(numClaim) && numClaim > 0) {
                const formattedAmt = '₱' + numClaim.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                claimRevEl.textContent = numClaim > 5000
                    ? `${formattedAmt} (${tr('Lampas sa ₱5,000 KP limit', 'Exceeds ₱5,000 KP limit')})`
                    : formattedAmt;
            } else {
                claimRevEl.textContent = tr('Walang tinukoy na halaga', 'No monetary claim specified');
            }
        }

        const evidenceRevEl = document.getElementById('revBlotterEvidence');
        if (evidenceRevEl) {
            const attached = Array.from(document.getElementById('evidenceFiles')?.files || []);
            if (attached.length === 0) {
                evidenceRevEl.textContent = tr('Walang kalakip na ebidensya', 'No attachments');
            } else {
                const countLabel = tr(
                    `${attached.length} ${attached.length === 1 ? 'file ang nakalakip' : 'mga file ang nakalakip'}`,
                    `${attached.length} ${attached.length === 1 ? 'file attached' : 'files attached'}`
                );
                const namesPreview = attached.slice(0, 3).map(f => f.name).join(', ')
                    + (attached.length > 3 ? ` (+${attached.length - 3})` : '');
                evidenceRevEl.textContent = `${countLabel}: ${namesPreview}`;
            }
        }
    }

    function setWizardStep(step, validateCurrent = false) {
        if (step < 1 || step > totalWizardSteps) return;

        if (validateCurrent && step > currentWizardStep) {
            if (!validateStep(currentWizardStep)) {
                return;
            }
        }

        currentWizardStep = step;

        // Update Progress Header & Bar
        const stepIndicator = document.getElementById('wizardStepIndicator');
        if (stepIndicator) stepIndicator.textContent = tr(`Hakbang ${step} sa ${totalWizardSteps}`, `Step ${step} of ${totalWizardSteps}`);

        const progressBar = document.getElementById('wizardProgressBar');
        if (progressBar) progressBar.style.width = `${(step / totalWizardSteps) * 100}%`;

        // Update Stepper List
        const stepItems = document.querySelectorAll('.wizard-step-item');
        stepItems.forEach(item => {
            const itemStep = parseInt(item.getAttribute('data-step'), 10);
            item.classList.remove('is-active', 'is-completed');
            const badge = item.querySelector('.wizard-step-badge');
            if (itemStep === step) {
                item.classList.add('is-active');
                if (badge) badge.textContent = itemStep;
            } else if (itemStep < step) {
                item.classList.add('is-completed');
                if (badge) badge.innerHTML = '&#10003;';
            } else {
                if (badge) badge.textContent = itemStep;
            }
        });

        // Update Card Header
        const cardTitle = document.getElementById('wizardCurrentStepTitle');
        const cardDesc = document.getElementById('wizardCurrentStepDesc');
        const stepMeta = getWizardStepMeta(step);
        if (cardTitle && stepMeta) cardTitle.textContent = stepMeta.title;
        if (cardDesc && stepMeta) cardDesc.textContent = stepMeta.desc;

        // Show/Hide Panels
        for (let s = 1; s <= totalWizardSteps; s++) {
            const panel = document.getElementById(`wizardPanel${s}`);
            if (panel) {
                if (s === step) {
                    panel.style.display = 'block';
                    panel.classList.add('is-active');
                } else {
                    panel.style.display = 'none';
                    panel.classList.remove('is-active');
                }
            }
        }

        // Update Action Buttons
        const prevBtn = document.getElementById('btnPrevStep');
        const nextBtn = document.getElementById('btnNextStep');
        const submitBtn = document.getElementById('btnSubmitComplaint');

        if (prevBtn) prevBtn.style.display = step > 1 ? 'inline-flex' : 'none';
        if (nextBtn) nextBtn.style.display = step < totalWizardSteps ? 'inline-flex' : 'none';
        if (submitBtn) submitBtn.style.display = step === totalWizardSteps ? 'inline-flex' : 'none';

        // Step-specific hooks
        if (step === 2) {
            setTimeout(() => {
                window.complaintMaps?.addComplaintMap?.map?.invalidateSize?.();
            }, 180);
        }
        if (step === 5) {
            updateStep5ReviewSummary();
            updateIntakeReview();
        }

        // Scroll to top of wizard card smoothly
        const wizardCard = document.querySelector('.wizard-card-container');
        if (wizardCard) {
            const cardTop = wizardCard.getBoundingClientRect().top + window.pageYOffset - 80;
            window.scrollTo({ top: Math.max(0, cardTop), behavior: 'smooth' });
        }
    }

    document.querySelectorAll('.wizard-step-item').forEach(btn => {
        btn.addEventListener('click', () => {
            const targetStep = parseInt(btn.getAttribute('data-step'), 10);
            setWizardStep(targetStep, targetStep > currentWizardStep);
        });
    });

    document.getElementById('btnNextStep')?.addEventListener('click', () => {
        setWizardStep(currentWizardStep + 1, true);
    });
    document.getElementById('btnPrevStep')?.addEventListener('click', () => {
        setWizardStep(currentWizardStep - 1, false);
    });

    [
        'primaryCategoryInput', 'caseType', 'complaintTitle',
        'narrative', 'incidentDateTime', 'incidentStreet', 'incidentPurok', 'offenseFineMax',
        'isTimeUnknown', 'isTimeApproximate'
    ].forEach((fieldId) => {
        document.getElementById(fieldId)?.addEventListener('input', updateStep5ReviewSummary);
        document.getElementById(fieldId)?.addEventListener('change', updateStep5ReviewSummary);
    });

    window.setWizardStep = setWizardStep;

    // ── Resident Portal Draft State Persistence Across Steps & Accidental Reloads ──
    if (IS_RESIDENT_PORTAL && window.sessionStorage) {
        const draftStorageKey = 'agap_resident_complaint_draft_<?php echo (int) ($_SESSION['user_id'] ?? 0); ?>';
        const submittedFlagKey = `${draftStorageKey}_submitted`;
        const hasServerFlashError = <?php echo json_encode(!empty($complaintFlash)); ?>;
        const draftFieldIds = [
            'narrative', 'complaintTitle', 'incidentDateTime', 'incidentStreet',
            'incidentPurok', 'incidentLocationDetails', 'offenseFineMax',
            'requestedResolution', 'primaryCategoryInput', 'caseType'
        ];
        const draftCheckboxIds = [
            'isTimeApproximate', 'isTimeUnknown',
            'chkMultipleComplainants', 'chkMultipleRespondents'
        ];

        function saveResidentWizardDraft() {
            try {
                const payload = {
                    step: currentWizardStep,
                    titleCustomized: Boolean(isTitleUserCustomized),
                    titleSource: titleSuggestionSource || 'empty',
                    respondents: Array.isArray(respondentsList) ? respondentsList : [],
                    extraComplainants: (Array.isArray(complainantsList) && complainantsList.length > 1)
                        ? complainantsList.slice(1)
                        : []
                };
                draftFieldIds.forEach((id) => {
                    const el = document.getElementById(id);
                    if (el) payload[id] = el.value;
                });
                draftCheckboxIds.forEach((id) => {
                    const el = document.getElementById(id);
                    if (el) payload[`chk_${id}`] = Boolean(el.checked);
                });
                window.sessionStorage.setItem(draftStorageKey, JSON.stringify(payload));
            } catch (e) {}
        }
        window.saveResidentWizardDraft = saveResidentWizardDraft;

        const origSetWizardStep = setWizardStep;
        setWizardStep = function(step, validateCurrent = false) {
            origSetWizardStep(step, validateCurrent);
            saveResidentWizardDraft();
        };
        window.setWizardStep = setWizardStep;

        if (!hasServerFlashError) {
            try {
                window.sessionStorage.removeItem(submittedFlagKey);
                const rawDraft = window.sessionStorage.getItem(draftStorageKey);
                if (rawDraft) {
                    const saved = JSON.parse(rawDraft);
                    draftCheckboxIds.forEach((id) => {
                        const el = document.getElementById(id);
                        if (el && typeof saved[`chk_${id}`] === 'boolean') {
                            el.checked = saved[`chk_${id}`];
                            if (id === 'isTimeUnknown' || id === 'chkMultipleComplainants' || id === 'chkMultipleRespondents') {
                                el.dispatchEvent(new Event('change', { bubbles: true }));
                            }
                        }
                    });
                    const isRawCiphertext = (v) => typeof v === 'string' && /^(enc|name):v1:/.test(v.trim());
                    draftFieldIds.forEach((id) => {
                        const el = document.getElementById(id);
                        if (el && typeof saved[id] === 'string' && saved[id] !== '' && !isRawCiphertext(saved[id]) && el.value.trim() === '') {
                            el.value = saved[id];
                        }
                    });
                    const stripCiphertextFields = (party) => {
                        if (!party || typeof party !== 'object') return party;
                        ['contact_no', 'email', 'address', 'guardian_name', 'guardian_contact', 'guardian_address'].forEach((k) => {
                            if (isRawCiphertext(party[k])) party[k] = '';
                        });
                        return party;
                    };
                    if (Array.isArray(saved.respondents) && saved.respondents.length > 0 && typeof respondentsList !== 'undefined' && respondentsList.length === 0) {
                        respondentsList.push(...saved.respondents.map(stripCiphertextFields));
                    }
                    if (Array.isArray(saved.extraComplainants) && saved.extraComplainants.length > 0 && typeof complainantsList !== 'undefined' && complainantsList.length <= 1) {
                        complainantsList.push(...saved.extraComplainants.map(stripCiphertextFields));
                    }
                    if (typeof syncHiddenPartyInputs === 'function') syncHiddenPartyInputs();
                    if (typeof renderParties === 'function') renderParties();

                    if (typeof saved.titleCustomized === 'boolean' && complaintTitleInputEl?.value?.trim() !== '') {
                        isTitleUserCustomized = saved.titleCustomized;
                        titleSuggestionSource = saved.titleSource || (saved.titleCustomized ? 'manual' : 'local');
                        if (!isTitleUserCustomized && saved.titleSource === 'ai') {
                            setAiTitleStatus('ai', tr('✨ Iminungkahi ng AI', '✨ Suggested by AI'));
                        } else if (!isTitleUserCustomized && saved.titleSource === 'local') {
                            setAiTitleStatus('manual', tr('⚡ Awtomatikong binuo mula sa salaysay', '⚡ Auto-labeled from narrative'));
                        }
                    }
                    const restoredStep = parseInt(saved.step, 10);
                    if (Number.isFinite(restoredStep) && restoredStep > 1 && restoredStep <= totalWizardSteps) {
                        origSetWizardStep(restoredStep, false);
                    }
                    setTimeout(() => {
                        checkDamagesJurisdiction?.();
                        updateStep5ReviewSummary();
                        updateIntakeReview();
                    }, 0);
                }
            } catch (e) {}
        }

        [...draftFieldIds, ...draftCheckboxIds].forEach((id) => {
            document.getElementById(id)?.addEventListener('input', saveResidentWizardDraft);
            document.getElementById(id)?.addEventListener('change', saveResidentWizardDraft);
        });
        document.getElementById('btnSavePartyModal')?.addEventListener('click', () => {
            setTimeout(saveResidentWizardDraft, 40);
        });

        createForm?.addEventListener('submit', (e) => {
            if (!e.defaultPrevented) {
                try {
                    window.sessionStorage.removeItem(draftStorageKey);
                    window.sessionStorage.setItem(submittedFlagKey, '1');
                } catch (err) {}
            }
        });

        window.addEventListener('pageshow', (event) => {
            let wasSubmitted = false;
            try {
                wasSubmitted = window.sessionStorage.getItem(submittedFlagKey) === '1';
                if (wasSubmitted) window.sessionStorage.removeItem(submittedFlagKey);
            } catch (err) {}
            if (event.persisted && wasSubmitted) {
                window.location.reload();
            }
        });
    }

    // ── Filing Method Dynamic Selector ──
    const methodRadios = document.querySelectorAll('input[name="filing_method"]');
    const cardDigital = document.getElementById('labelMethodDigital');
    const cardPaper = document.getElementById('labelMethodPaper');
    const paperUploadBox = document.getElementById('paperUploadBox');
    const narrativeInput = document.getElementById('narrative');
    const narrativeReqStar = document.getElementById('narrativeRequiredStar');

    function syncFilingMethod() {
        const selected = document.querySelector('input[name="filing_method"]:checked')?.value || 'digital';
        const mainWrapper = document.querySelector('.intake-main-wrapper');
        const layoutContainer = document.getElementById('intakeLayoutContainer');
        const quickNav = document.getElementById('intakeQuickNav');
        const docViewer = document.getElementById('paperDocViewer');

        if (selected === 'paper') {
            cardDigital?.classList.remove('is-selected');
            cardPaper?.classList.add('is-selected');
            if (paperUploadBox) paperUploadBox.style.display = 'block';

            if (mainWrapper) mainWrapper.classList.add('paper-mode-active');
            if (layoutContainer) layoutContainer.classList.add('paper-mode-layout');
            if (quickNav) quickNav.style.display = 'none';
            if (docViewer) docViewer.style.display = 'block';

            if (narrativeInput) {
                narrativeInput.removeAttribute('required');
                if (!narrativeInput.value.trim() || narrativeInput.dataset.autoFilled === 'true') {
                    narrativeInput.value = 'See attached scanned KP Form 7';
                    narrativeInput.dataset.autoFilled = 'true';
                }
            }
            if (narrativeReqStar) narrativeReqStar.style.display = 'none';

            if (currentKp7File && currentKp7Url) {
                renderDocumentInLeftViewer(currentKp7File, currentKp7Url);
            }
        } else {
            cardDigital?.classList.add('is-selected');
            cardPaper?.classList.remove('is-selected');
            if (paperUploadBox) paperUploadBox.style.display = 'none';

            if (mainWrapper) mainWrapper.classList.remove('paper-mode-active');
            if (layoutContainer) layoutContainer.classList.remove('paper-mode-layout');
            if (quickNav) quickNav.style.display = 'block';
            if (docViewer) docViewer.style.display = 'none';

            if (narrativeInput) {
                narrativeInput.setAttribute('required', 'required');
                if (narrativeInput.dataset.autoFilled === 'true' && narrativeInput.value.trim() === 'See attached scanned KP Form 7') {
                    narrativeInput.value = '';
                    delete narrativeInput.dataset.autoFilled;
                }
            }
            if (narrativeReqStar) narrativeReqStar.style.display = 'inline';
        }
    }
    methodRadios.forEach(r => r.addEventListener('change', syncFilingMethod));
    syncFilingMethod();

    <?php if (!$isResidentPortal): ?>
    // ── Staff Filing Track (Stage 0 Paanyaya vs. Direct Formal Complaint to Mediation) ──
    const trackRadios = document.querySelectorAll('input[name="filing_track"]');
    const cardTrackBpsoLiso = document.getElementById('cardTrackBpsoLiso');
    const cardTrackPaanyaya = document.getElementById('cardTrackPaanyaya');
    const cardTrackFormal = document.getElementById('cardTrackFormal');
    const bpsoChecklistBox = document.getElementById('bpsoValidationChecklistBox');
    const chkBpsoIdentityVerified = document.getElementById('chkBpsoIdentityVerified');
    const chkBpsoRespondentTumana = document.getElementById('chkBpsoRespondentTumana');
    const formalScheduleBox = document.getElementById('formalMediationScheduleBox');
    const chkDirectMedSchedule = document.getElementById('chkDirectMedSchedule');
    const directMedFields = document.getElementById('directMedScheduleFields');
    const directMedDate = document.getElementById('directMedDate');
    const directMedTime = document.getElementById('directMedTime');
    const kp7AutoTrackBadge = document.getElementById('kp7AutoTrackBadge');
    const submitComplaintBtn = document.getElementById('btnSubmitComplaint');
    let autoSelectedFormalFromKp7 = false;

    function syncFilingTrack() {
        if (!trackRadios.length) return;
        const selected = document.querySelector('input[name="filing_track"]:checked')?.value || 'paanyaya_intake';
        const isFormal = selected === 'formal_mediation';
        const isBpsoLiso = selected === 'bpso_to_liso';

        if (cardTrackBpsoLiso) {
            cardTrackBpsoLiso.style.borderColor = isBpsoLiso ? '#0f766e' : '#cbd5e1';
            cardTrackBpsoLiso.style.background = isBpsoLiso ? '#f0fdfa' : '#ffffff';
        }
        if (cardTrackPaanyaya) {
            cardTrackPaanyaya.style.borderColor = (!isFormal && !isBpsoLiso) ? '#1b6553' : '#cbd5e1';
            cardTrackPaanyaya.style.background = (!isFormal && !isBpsoLiso) ? '#f0fdf4' : '#ffffff';
        }
        if (cardTrackFormal) {
            cardTrackFormal.style.borderColor = isFormal ? '#1d4ed8' : '#cbd5e1';
            cardTrackFormal.style.background = isFormal ? '#eff6ff' : '#ffffff';
        }
        if (bpsoChecklistBox) {
            bpsoChecklistBox.style.display = isBpsoLiso ? 'grid' : 'none';
        }
        if (chkBpsoIdentityVerified) chkBpsoIdentityVerified.disabled = !isBpsoLiso;
        if (chkBpsoRespondentTumana) chkBpsoRespondentTumana.disabled = !isBpsoLiso;
        if (formalScheduleBox) {
            formalScheduleBox.style.display = isFormal ? 'block' : 'none';
        }

        const schedActive = isFormal && Boolean(chkDirectMedSchedule?.checked);
        if (directMedFields) {
            directMedFields.style.display = schedActive ? 'grid' : 'none';
        }
        if (directMedDate) {
            directMedDate.disabled = !schedActive;
            directMedDate.required = schedActive;
        }
        if (directMedTime) {
            directMedTime.disabled = !schedActive;
            directMedTime.required = schedActive;
        }
        syncDirectFeeFields(isFormal);

        if (submitComplaintBtn && !<?= $isFromPaanyaya ? 'true' : 'false' ?>) {
            submitComplaintBtn.innerHTML = isFormal
                ? 'File Formal Complaint &amp; Go to Mediation &rarr;'
                : (isBpsoLiso ? 'Record Blotter &amp; Endorse to LISO &rarr;' : 'Submit &amp; Accept Complaint &rarr;');
        }
    }
    syncFilingTrack();

    function syncDirectFeeFields(isFormal) {
        const paidRow = document.getElementById('directFeePaidRow');
        const waiverRow = document.getElementById('directFeeWaiverRow');
        const orInp = document.getElementById('directFilingFeeOr');
        const amtInp = document.getElementById('directFilingFeeAmount');
        const waiverInp = document.getElementById('directFilingFeeWaiver');
        const feeStatus = document.querySelector('input[name="filing_fee_status"]:checked')?.value || '';
        const isPaid = isFormal && feeStatus === 'Paid';
        const isExempt = isFormal && feeStatus === 'Exempt / Indigent';
        if (paidRow) paidRow.style.display = isPaid ? 'grid' : 'none';
        if (waiverRow) waiverRow.style.display = isExempt ? 'block' : 'none';
        if (orInp) { orInp.disabled = !isPaid; orInp.required = isPaid; }
        if (amtInp) { amtInp.disabled = !isPaid; }
        if (waiverInp) { waiverInp.disabled = !isExempt; waiverInp.required = isExempt; }
        document.querySelectorAll('input[name="filing_fee_status"]').forEach((r) => { r.disabled = !isFormal; });
    }
    document.querySelectorAll('input[name="filing_fee_status"]').forEach((r) => {
        r.addEventListener('change', () => syncDirectFeeFields((document.querySelector('input[name="filing_track"]:checked')?.value || '') === 'formal_mediation'));
    });

    trackRadios.forEach((r) => r.addEventListener('change', () => {
        autoSelectedFormalFromKp7 = false;
        if (r.value !== 'formal_mediation' && kp7AutoTrackBadge) {
            kp7AutoTrackBadge.style.display = 'none';
        }
        syncFilingTrack();
    }));
    chkDirectMedSchedule?.addEventListener('change', syncFilingTrack);

    window.onKp7ScanAttachedForTrack = function (hasScan) {
        if (!trackRadios.length) return;
        if (hasScan) {
            const formalRadio = document.querySelector('input[name="filing_track"][value="formal_mediation"]');
            if (formalRadio && !formalRadio.checked) {
                formalRadio.checked = true;
                autoSelectedFormalFromKp7 = true;
            }
            if (kp7AutoTrackBadge) {
                kp7AutoTrackBadge.style.display = 'inline-flex';
            }
        } else {
            if (kp7AutoTrackBadge) {
                kp7AutoTrackBadge.style.display = 'none';
            }
            if (autoSelectedFormalFromKp7) {
                const paanyayaRadio = document.querySelector('input[name="filing_track"][value="paanyaya_intake"]');
                if (paanyayaRadio) paanyayaRadio.checked = true;
                autoSelectedFormalFromKp7 = false;
            }
        }
        syncFilingTrack();
    };
    syncFilingTrack();
    <?php endif; ?>


    // ── Map Controls & Live Coordinates Badge ──
    const btnTogglePaperMap = document.getElementById('btnTogglePaperMap');
    const locationMapPinbox = document.getElementById('locationMapPinbox');
    if (btnTogglePaperMap && locationMapPinbox) {
        btnTogglePaperMap.addEventListener('click', () => {
            const isOpen = locationMapPinbox.classList.toggle('is-open');
            btnTogglePaperMap.textContent = isOpen
                ? tr('Itago ang Pin sa Mapa', 'Hide Map Pin')
                : tr('Ituro ang Eksaktong Lokasyon sa Mapa (Opsyonal)', 'Pin Precise Map Location (Optional)');
            if (isOpen) {
                setTimeout(() => {
                    const mapController = window.complaintMaps?.addComplaintMap;
                    mapController?.map?.invalidateSize?.();
                    mapController?.refresh?.();
                }, 150);
            }
        });
    }

    const btnRecenter = document.getElementById('btnRecenterMap');
    if (btnRecenter) {
        btnRecenter.addEventListener('click', (e) => {
            e.preventDefault();
            const mapController = window.complaintMaps?.addComplaintMap;
            if (mapController?.map) {
                mapController.map.setView([DEFAULT_MAP_LAT, DEFAULT_MAP_LNG], DEFAULT_MAP_ZOOM);
                mapController.refresh?.();
            }
        });
    }

    const latInput = document.querySelector('[data-map-latitude]');
    const lngInput = document.querySelector('[data-map-longitude]');
    const coordsDisplay = document.getElementById('mapCoordsDisplay');

    function updateCoordsDisplay() {
        if (!coordsDisplay) return;
        const lat = parseFloat(latInput?.value);
        const lng = parseFloat(lngInput?.value);
        if (!isNaN(lat) && !isNaN(lng)) {
            coordsDisplay.textContent = `${lat.toFixed(6)}° N, ${lng.toFixed(6)}° E`;
        } else {
            coordsDisplay.textContent = `${DEFAULT_MAP_LAT.toFixed(4)}° N, ${DEFAULT_MAP_LNG.toFixed(4)}° E (Default)`;
        }
    }
    if (latInput) {
        latInput.addEventListener('change', updateCoordsDisplay);
        latInput.addEventListener('input', updateCoordsDisplay);
    }
    const mapBox = document.getElementById('addComplaintMap');
    if (mapBox) {
        mapBox.addEventListener('click', () => setTimeout(updateCoordsDisplay, 200));
    }
    document.querySelector('[data-clear-map]')?.addEventListener('click', () => {
        setTimeout(updateCoordsDisplay, 100);
    });
    updateCoordsDisplay();

    // Default datetime to now if empty (staff walk-in convenience only; resident date/time must be chosen explicitly)
    const dtInput = document.getElementById('incidentDateTime');
    if (!IS_RESIDENT_PORTAL && dtInput && !dtInput.value) {
        const now = new Date();
        const year = now.getFullYear();
        const month = String(now.getMonth() + 1).padStart(2, '0');
        const day = String(now.getDate()).padStart(2, '0');
        const hours = String(now.getHours()).padStart(2, '0');
        const minutes = String(now.getMinutes()).padStart(2, '0');
        dtInput.value = `${year}-${month}-${day}T${hours}:${minutes}`;
    }

    // Initialize standalone map immediately
    if (window.initialiseComplaintMap) {
        window.initialiseComplaintMap('addComplaintMap', 'none');
    }

    // Evidence file queue handling (DataTransfer backed)
    const evidenceInput = document.getElementById('evidenceFiles');
    const evidenceDropZone = document.getElementById('evidenceDropZone');
    const btnBrowseEvidence = document.getElementById('btnBrowseEvidence');
    const evidenceAlert = document.getElementById('evidenceValidationAlert');
    const queueContainer = document.getElementById('evidenceQueueContainer');
    const queueList = document.getElementById('evidenceQueueList');
    const countDisplay = document.getElementById('evidenceCount');
    const clearAllBtn = document.getElementById('clearAllEvidenceBtn');

    let evidenceDataTransfer = new DataTransfer();
    const maxFileSize = 25 * 1024 * 1024; // 25 MB
    const allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'webm', 'pdf', 'doc', 'docx'];

    function showEvidenceAlert(msg) {
        if (!evidenceAlert) return;
        evidenceAlert.textContent = msg;
        evidenceAlert.style.display = 'block';
    }

    function hideEvidenceAlert() {
        if (!evidenceAlert) return;
        evidenceAlert.textContent = '';
        evidenceAlert.style.display = 'none';
    }

    function formatFileSize(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    }

    function getFileTypeInfo(file) {
        const ext = file.name.split('.').pop().toLowerCase();
        if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) {
            return { type: 'image', badge: tr('Larawan', 'Image'), iconClass: 'icon-image', text: 'IMG' };
        }
        if (['mp4', 'webm'].includes(ext)) {
            return { type: 'video', badge: 'Video', iconClass: 'icon-video', text: 'VID' };
        }
        if (ext === 'pdf') {
            return { type: 'pdf', badge: 'PDF', iconClass: 'icon-pdf', text: 'PDF' };
        }
        if (['doc', 'docx'].includes(ext)) {
            return { type: 'doc', badge: 'Word', iconClass: 'icon-doc', text: 'DOC' };
        }
        return { type: 'other', badge: ext.toUpperCase(), iconClass: 'icon-file', text: 'FILE' };
    }

    function renderEvidenceQueue() {
        updateIntakeReview();
        updateStep5ReviewSummary();
        if (!queueContainer || !queueList || !countDisplay) return;
        const files = Array.from(evidenceDataTransfer.files);
        countDisplay.textContent = files.length;

        if (files.length === 0) {
            queueContainer.style.display = 'none';
            queueList.innerHTML = '';
            return;
        }

        queueContainer.style.display = 'block';
        queueList.innerHTML = '';

        files.forEach((file, index) => {
            const fileInfo = getFileTypeInfo(file);
            const li = document.createElement('li');
            li.className = 'evidence-queue-item';

            const leftDiv = document.createElement('div');
            leftDiv.className = 'evidence-item-left';

            if (fileInfo.type === 'image') {
                const img = document.createElement('img');
                img.className = 'evidence-item-thumb';
                img.src = URL.createObjectURL(file);
                img.alt = file.name;
                img.onload = () => URL.revokeObjectURL(img.src);
                leftDiv.appendChild(img);
            } else {
                const icon = document.createElement('div');
                icon.className = `evidence-item-icon ${fileInfo.iconClass}`;
                icon.textContent = fileInfo.text;
                leftDiv.appendChild(icon);
            }

            const detailsDiv = document.createElement('div');
            detailsDiv.className = 'evidence-item-details';

            const nameSpan = document.createElement('span');
            nameSpan.className = 'evidence-item-name';
            nameSpan.textContent = file.name;
            nameSpan.title = file.name;

            const metaSpan = document.createElement('span');
            metaSpan.className = 'evidence-item-meta';
            metaSpan.innerHTML = `<span class="evidence-type-badge">${fileInfo.badge}</span> ${formatFileSize(file.size)}`;

            detailsDiv.appendChild(nameSpan);
            detailsDiv.appendChild(metaSpan);
            leftDiv.appendChild(detailsDiv);

            const actionsDiv = document.createElement('div');
            actionsDiv.className = 'evidence-item-actions';
            actionsDiv.style.cssText = 'display:flex;align-items:center;gap:8px;flex-shrink:0;';

            // Document Category Tag Selector
            const tagSelect = document.createElement('select');
            tagSelect.name = 'evidence_tags[]';
            tagSelect.className = 'evidence-tag-select';
            tagSelect.innerHTML = `
                <option value="Photo Evidence">${tr('Larawang Ebidensya', 'Photo Evidence')}</option>
                <option value="Barangay Blotter Copy">${tr('Kopya ng Barangay Blotter', 'Barangay Blotter Copy')}</option>
                <option value="KP Form 7">KP Form 7</option>
                <option value="Medical Certificate">${tr('Sertipikong Medikal', 'Medical Certificate')}</option>
                <option value="Sworn Statement">${tr('Sinumpaang Salaysay', 'Sworn Statement')}</option>
                <option value="Other Document">${tr('Ibang Dokumento', 'Other Document')}</option>
            `;
            const lowerName = file.name.toLowerCase();
            if (lowerName.includes('blotter')) {
                tagSelect.value = 'Barangay Blotter Copy';
            } else if (lowerName.includes('kp') || lowerName.includes('form 7') || lowerName.includes('form7')) {
                tagSelect.value = 'KP Form 7';
            } else if (lowerName.includes('med') || lowerName.includes('cert')) {
                tagSelect.value = 'Medical Certificate';
            } else if (lowerName.includes('affidavit') || lowerName.includes('salaysay') || lowerName.includes('statement')) {
                tagSelect.value = 'Sworn Statement';
            } else if (fileInfo.type === 'image') {
                tagSelect.value = 'Photo Evidence';
            } else {
                tagSelect.value = 'Other Document';
            }
            actionsDiv.appendChild(tagSelect);

            const removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'btn-remove-evidence-item';
            removeBtn.innerHTML = '&times;';
            removeBtn.title = tr('Alisin ang file na ito', 'Remove this file');
            removeBtn.addEventListener('click', (e) => {
                e.stopPropagation();
                removeFileFromQueue(index);
            });
            actionsDiv.appendChild(removeBtn);

            li.appendChild(leftDiv);
            li.appendChild(actionsDiv);
            queueList.appendChild(li);
        });
    }

    function addFilesToQueue(incomingFiles) {
        hideEvidenceAlert();
        let errors = [];

        Array.from(incomingFiles).forEach(file => {
            if (file.size > maxFileSize) {
                errors.push(tr(
                    `Ang "${file.name}" ay lumampas sa 25 MB na limitasyon.`,
                    `"${file.name}" exceeds the 25 MB limit.`
                ));
                return;
            }

            const ext = file.name.split('.').pop().toLowerCase();
            if (!allowedExtensions.includes(ext)) {
                errors.push(tr(
                    `Hindi pinapayagan ang format ng "${file.name}" (JPG, PNG, GIF, WebP, MP4, WebM, PDF, DOC, DOCX lamang).`,
                    `"${file.name}" is not an allowed format (JPG, PNG, GIF, WebP, MP4, WebM, PDF, DOC, DOCX).`
                ));
                return;
            }

            const alreadyExists = Array.from(evidenceDataTransfer.files).some(
                existing => existing.name === file.name && existing.size === file.size && existing.lastModified === file.lastModified
            );
            if (alreadyExists) return;

            evidenceDataTransfer.items.add(file);
        });

        if (errors.length > 0) {
            showEvidenceAlert(errors.join(' '));
        }

        evidenceInput.files = evidenceDataTransfer.files;
        renderEvidenceQueue();
    }

    function removeFileFromQueue(indexToRemove) {
        const newDt = new DataTransfer();
        Array.from(evidenceDataTransfer.files).forEach((file, idx) => {
            if (idx !== indexToRemove) {
                newDt.items.add(file);
            }
        });
        evidenceDataTransfer = newDt;
        evidenceInput.files = evidenceDataTransfer.files;
        renderEvidenceQueue();
    }

    if (evidenceInput) {
        evidenceInput.addEventListener('change', () => {
            if (evidenceInput.files && evidenceInput.files.length > 0) {
                addFilesToQueue(evidenceInput.files);
            }
        });
    }

    if (btnBrowseEvidence && evidenceInput) {
        btnBrowseEvidence.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
            evidenceInput.click();
        });
    }

    if (clearAllBtn) {
        clearAllBtn.addEventListener('click', (e) => {
            e.preventDefault();
            evidenceDataTransfer = new DataTransfer();
            if (evidenceInput) evidenceInput.files = evidenceDataTransfer.files;
            hideEvidenceAlert();
            renderEvidenceQueue();
        });
    }

    if (evidenceDropZone) {
        ['dragenter', 'dragover'].forEach(eventName => {
            evidenceDropZone.addEventListener(eventName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                evidenceDropZone.classList.add('drag-over');
            });
        });

        ['dragleave', 'dragend'].forEach(eventName => {
            evidenceDropZone.addEventListener(eventName, (e) => {
                e.preventDefault();
                e.stopPropagation();
                evidenceDropZone.classList.remove('drag-over');
            });
        });

        evidenceDropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            e.stopPropagation();
            evidenceDropZone.classList.remove('drag-over');
            if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
                addFilesToQueue(e.dataTransfer.files);
            }
        });
    }

        // ═════════════════════════════════════════════════════════════════════════
    // DOCUMENT VIEWER AI SCANNER & AUTO-FILL SYSTEM
    // ═════════════════════════════════════════════════════════════════════════
    let isScanningDocument = false;
    let pendingScanData = null;

    async function triggerDocumentScanner(fileToScan) {
        if (isScanningDocument) return;

        const targetFile = fileToScan || currentKp7File;
        if (!targetFile) {
            window._autoScanOnSelect = true;
            window.agapNotify?.('Please select or upload a KP Form 7 document to scan.', 'info', 'Document Scanner');
            document.getElementById('scannedKp7Input')?.click();
            return;
        }

        const beam = document.getElementById('docScannerBeam');
        const statusOverlay = document.getElementById('docScannerStatus');
        const statusLabel = document.getElementById('docScannerStatusLabel');
        const scanBtn = document.getElementById('btnScanDocViewer');
        const floatingScanBtn = document.getElementById('btnFloatingScanDoc');

        isScanningDocument = true;
        if (beam) beam.style.display = 'block';
        if (statusOverlay) statusOverlay.style.display = 'flex';
        if (statusLabel) statusLabel.textContent = `Scanning "${targetFile.name}" with AI OCR...`;
        if (scanBtn) {
            scanBtn.disabled = true;
            scanBtn.innerHTML = `
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" style="animation: spin 1s linear infinite;"><line x1="12" y1="2" x2="12" y2="6"></line><line x1="12" y1="18" x2="12" y2="22"></line><line x1="4.93" y1="4.93" x2="7.76" y2="7.76"></line><line x1="16.24" y1="16.24" x2="19.07" y2="19.07"></line><line x1="2" y1="12" x2="6" y2="12"></line><line x1="18" y1="12" x2="22" y2="12"></line><line x1="4.93" y1="19.07" x2="7.76" y2="16.24"></line><line x1="16.24" y1="7.76" x2="19.07" y2="4.93"></line></svg>
                <span>Scanning...</span>
            `;
        }
        if (floatingScanBtn) {
            floatingScanBtn.disabled = true;
            floatingScanBtn.textContent = 'Scanning...';
        }

        try {
            const formData = new FormData();
            formData.append('document', targetFile, targetFile.name);

            const resp = await fetch('../../../backend/api/ai/scan-kp-document.php', {
                method: 'POST',
                body: formData
            });
            const result = await resp.json();

            if (result && result.success && result.data) {
                pendingScanData = result.data;
                showScanReviewModal(result.data, targetFile.name);
            } else {
                window.agapNotify?.(result?.message || 'Unable to scan document. Please check the file.', 'error', 'Document Scanner');
            }
        } catch (err) {
            console.error('Scan error:', err);
            window.agapNotify?.('Failed to connect to scanner service. Please try again.', 'error', 'Document Scanner');
        } finally {
            isScanningDocument = false;
            if (beam) beam.style.display = 'none';
            if (statusOverlay) statusOverlay.style.display = 'none';
            if (scanBtn) {
                scanBtn.disabled = false;
                scanBtn.innerHTML = `
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/><circle cx="12" cy="12" r="3"/><line x1="12" y1="9" x2="12" y2="3"/></svg>
                    <span style="font-weight: 700;">Scan &amp; Auto-Fill</span>
                `;
            }
            if (floatingScanBtn) {
                floatingScanBtn.disabled = false;
                floatingScanBtn.innerHTML = `
                    <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7V5a2 2 0 0 1 2-2h2"/><path d="M17 3h2a2 2 0 0 1 2 2v2"/><path d="M21 17v2a2 2 0 0 1-2 2h-2"/><path d="M7 21H5a2 2 0 0 1-2-2v-2"/></svg>
                    Auto-Fill Fields
                `;
            }
        }
    }

    function showScanReviewModal(data, fileName) {
        let modalEl = document.getElementById('scanReviewModalOverlay');
        if (!modalEl) {
            modalEl = document.createElement('div');
            modalEl.id = 'scanReviewModalOverlay';
            modalEl.className = 'scan-review-modal-overlay';
            document.body.appendChild(modalEl);
        }

        const complainants = Array.isArray(data.complainants) && data.complainants.length > 0 ? data.complainants : [{}];
        const respondents = Array.isArray(data.respondents) && data.respondents.length > 0 ? data.respondents : [{}];

        const compCards = complainants.map((comp, idx) => {
            const compName = [comp.first_name, comp.middle_name, comp.last_name, comp.suffix].filter(Boolean).join(' ') || (complainants.length > 1 ? `Complainant #${idx + 1}` : 'Complainant detected');
            return `
                <div class="scan-review-party-card is-comp">
                    <div style="font-size:0.72rem; font-weight:800; color:#0369a1; text-transform:uppercase;">Complainant ${complainants.length > 1 ? '#' + (idx + 1) : ''}</div>
                    <div style="font-weight:700; color:#0f172a; font-size:0.95rem; margin-top:2px;">${escapeHtml(compName)}</div>
                    <div style="font-size:0.78rem; color:#475569; margin-top:4px;">
                        ${comp.contact_no ? '<div>📞 ' + escapeHtml(comp.contact_no) + '</div>' : ''}
                        ${(comp.address || comp.purok) ? '<div>📍 ' + escapeHtml([comp.address, comp.purok].filter(Boolean).join(', ')) + '</div>' : ''}
                    </div>
                </div>
            `;
        }).join('');

        const respCards = respondents.map((resp, idx) => {
            const respName = [resp.first_name, resp.middle_name, resp.last_name, resp.suffix].filter(Boolean).join(' ') || (respondents.length > 1 ? `Respondent #${idx + 1}` : 'Respondent detected');
            return `
                <div class="scan-review-party-card is-resp">
                    <div style="font-size:0.72rem; font-weight:800; color:#be123c; text-transform:uppercase;">Respondent ${respondents.length > 1 ? '#' + (idx + 1) : ''}</div>
                    <div style="font-weight:700; color:#0f172a; font-size:0.95rem; margin-top:2px;">${escapeHtml(respName)}</div>
                    <div style="font-size:0.78rem; color:#475569; margin-top:4px;">
                        ${resp.contact_no ? '<div>📞 ' + escapeHtml(resp.contact_no) + '</div>' : ''}
                        ${(resp.address || resp.purok) ? '<div>📍 ' + escapeHtml([resp.address, resp.purok].filter(Boolean).join(', ')) + '</div>' : ''}
                    </div>
                </div>
            `;
        }).join('');

        const statusBanner = data.extraction_source === 'gemini_ai'
            ? `<div style="background:#f0fdf4; border:1px solid #bbf7d0; color:#166534; padding:6px 12px; border-radius:6px; font-size:0.78rem; margin-bottom:12px; display:flex; align-items:center; gap:6px;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg>
                <span>Document processed with <strong>Google Gemini AI</strong> (${escapeHtml(data.model_used || 'gemini-3.8-flash')}).</span>
               </div>`
            : `<div style="background:#fef3c7; border:1px solid #fde68a; color:#92400e; padding:6px 12px; border-radius:6px; font-size:0.78rem; margin-bottom:12px; display:flex; align-items:center; gap:6px;">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span>${escapeHtml(data._fallback_note || 'Offline smart intake template. Review and edit fields as needed before saving.')}</span>
               </div>`;

        modalEl.innerHTML = `
            <div class="scan-review-modal">
                <div class="scan-review-header">
                    <h3>
                        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                        Document Scanned Successfully
                    </h3>
                    <button type="button" id="btnCloseScanReview" style="background:none; border:none; color:#ffffff; font-size:1.5rem; cursor:pointer; line-height:1;">&times;</button>
                </div>
                <div class="scan-review-body">
                    ${statusBanner}
                    <div style="font-size:0.83rem; color:#64748b; margin-bottom:6px;">
                        Extracted from <strong>${escapeHtml(fileName)}</strong>. Review the detected details below before applying to the complaint form:
                    </div>

                    <div class="scan-review-grid">
                        <div class="scan-review-item">
                            <div class="scan-review-label">Case Classification</div>
                            <div class="scan-review-val">${escapeHtml(data.category_name || 'General Dispute')} <span style="font-size:0.75rem; color:#0284c7; font-weight:700;">(${escapeHtml(data.case_type || 'Civil')})</span></div>
                        </div>
                        <div class="scan-review-item">
                            <div class="scan-review-label">Incident Date &amp; Time</div>
                            <div class="scan-review-val">${escapeHtml(data.incident_date || 'Not specified')} ${data.incident_time ? 'at ' + escapeHtml(data.incident_time) : ''}</div>
                        </div>
                        <div class="scan-review-item full-width">
                            <div class="scan-review-label">Specific Nature of Dispute</div>
                            <div class="scan-review-val">${escapeHtml(data.dispute_nature || 'Dispute intake')}</div>
                        </div>
                    </div>

                    <div class="scan-review-label" style="margin-top:6px;">Involved Parties</div>
                    <div class="scan-review-parties">
                        ${compCards}
                        ${respCards}
                    </div>

                    <div class="scan-review-item full-width">
                        <div class="scan-review-label">Narrative Statement</div>
                        <div class="scan-review-val" style="font-size:0.83rem; font-weight:400; line-height:1.5; max-height:110px; overflow-y:auto;">
                            ${escapeHtml(data.narrative || 'See attached scanned document')}
                        </div>
                    </div>

                    ${data.requested_resolution ? `
                        <div class="scan-review-item full-width">
                            <div class="scan-review-label">Relief / Remedy Demanded</div>
                            <div class="scan-review-val" style="font-size:0.83rem; font-weight:500;">
                                ${escapeHtml(data.requested_resolution)}
                            </div>
                        </div>
                    ` : ''}
                </div>
                <div class="scan-review-footer">
                    <button type="button" class="btn-secondary btn-sm" id="btnCancelScanReview">Discard</button>
                    <button type="button" class="btn-create btn-sm" id="btnApplyScanReview" style="display:inline-flex; align-items:center; gap:6px; font-weight:700;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>
                        Apply to Form Fields
                    </button>
                </div>
            </div>
        `;

        modalEl.style.display = 'flex';

        document.getElementById('btnCloseScanReview')?.addEventListener('click', () => { modalEl.style.display = 'none'; });
        document.getElementById('btnCancelScanReview')?.addEventListener('click', () => { modalEl.style.display = 'none'; });
        document.getElementById('btnApplyScanReview')?.addEventListener('click', () => {
            applyScannedDataToForm(data);
            modalEl.style.display = 'none';
        });
    }

    function applyScannedDataToForm(data) {
        if (!data) return;

        function highlightEl(el) {
            if (!el) return;
            el.classList.remove('field-scan-highlight');
            void el.offsetWidth;
            el.classList.add('field-scan-highlight');
        }

        // 1. Classification & Case Type
        const catSelect = document.getElementById('categoryId');
        const primaryCatInput = document.getElementById('primaryCategoryInput');
        if (catSelect && data.category_id) {
            catSelect.value = String(data.category_id);
            if (primaryCatInput && catSelect.selectedIndex > 0) {
                primaryCatInput.value = catSelect.options[catSelect.selectedIndex].text.trim();
                primaryCatInput.dispatchEvent(new Event('change', { bubbles: true }));
                highlightEl(primaryCatInput);
            } else {
                catSelect.dispatchEvent(new Event('change', { bubbles: true }));
            }
            highlightEl(catSelect);
        } else if (catSelect && catSelect.options && data.category_name) {
            for (let i = 0; i < catSelect.options.length; i++) {
                if (catSelect.options[i].text.toLowerCase().includes(data.category_name.toLowerCase())) {
                    catSelect.selectedIndex = i;
                    if (primaryCatInput) {
                        primaryCatInput.value = catSelect.options[i].text.trim();
                        primaryCatInput.dispatchEvent(new Event('change', { bubbles: true }));
                        highlightEl(primaryCatInput);
                    } else {
                        catSelect.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                    highlightEl(catSelect);
                    break;
                }
            }
        }

        const caseTypeSelect = document.getElementById('caseType');
        if (caseTypeSelect && data.case_type && ['Civil', 'Criminal'].includes(data.case_type)) {
            window.AgapCategoryClassification?.setCaseTypeSelectValue(caseTypeSelect, data.case_type);
            highlightEl(caseTypeSelect);
        }

        // 2. Dispute Title / Nature
        const titleInput = document.getElementById('complaintTitle');
        if (titleInput && data.dispute_nature) {
            titleInput.value = data.dispute_nature;
            titleInput.dispatchEvent(new Event('input', { bubbles: true }));
            highlightEl(titleInput);
        }

        // 3. Incident Date & Time
        const dtField = document.getElementById('incidentDateTime');
        if (dtField && data.incident_date) {
            const timePart = data.incident_time || '14:00';
            dtField.value = dtField.type === 'date' ? data.incident_date : `${data.incident_date}T${timePart}`;
            dtField.dispatchEvent(new Event('change', { bubbles: true }));
            dtField.dispatchEvent(new Event('input', { bubbles: true }));
            highlightEl(dtField);
        }

        // 4. Incident Location
        const streetInput = document.getElementById('incidentStreet');
        if (streetInput && data.incident_street) {
            streetInput.value = data.incident_street;
            streetInput.dispatchEvent(new Event('input', { bubbles: true }));
            highlightEl(streetInput);
        }

        const purokSelect = document.getElementById('incidentPurok');
        if (purokSelect && data.incident_purok) {
            for (let i = 0; i < purokSelect.options.length; i++) {
                if (purokSelect.options[i].value.toLowerCase() === data.incident_purok.toLowerCase() ||
                    purokSelect.options[i].text.toLowerCase().includes(data.incident_purok.toLowerCase())) {
                    purokSelect.selectedIndex = i;
                    purokSelect.dispatchEvent(new Event('change', { bubbles: true }));
                    highlightEl(purokSelect);
                    break;
                }
            }
        }

        // 5. Blotter Ref
        const blotterInput = document.getElementById('blotterRefNo');
        if (blotterInput && data.blotter_ref_no) {
            blotterInput.value = data.blotter_ref_no;
            blotterInput.dispatchEvent(new Event('input', { bubbles: true }));
            highlightEl(blotterInput);
        }

        // 6. Narrative & Relief
        const narrativeTa = document.getElementById('narrative');
        if (narrativeTa && data.narrative) {
            narrativeTa.value = data.narrative;
            narrativeTa.dispatchEvent(new Event('input', { bubbles: true }));
            highlightEl(narrativeTa);
        }

        const reliefTa = document.getElementById('requestedResolution');
        if (reliefTa && data.requested_resolution) {
            reliefTa.value = data.requested_resolution;
            reliefTa.dispatchEvent(new Event('input', { bubbles: true }));
            highlightEl(reliefTa);
        }

        // 6b. Damages / Fine Max
        if (data.offense_fine_max || data.damages_amount) {
            const fineInput = document.getElementById('offenseFineMax');
            if (fineInput) {
                fineInput.value = data.offense_fine_max || data.damages_amount;
                fineInput.dispatchEvent(new Event('input', { bubbles: true }));
                highlightEl(fineInput);
            }
        }

        // 7. Complainants List
        if (Array.isArray(data.complainants) && data.complainants.length > 0) {
            complainantsList = data.complainants.map((c, idx) => ({
                resident_id: '',
                first_name: c.first_name || '',
                middle_name: c.middle_name || '',
                last_name: c.last_name || '',
                suffix: c.suffix || '',
                birthdate: c.birthdate || '',
                age: c.age || '',
                gender: c.gender || 'Male',
                civil_status: c.civil_status || 'Single',
                occupation: c.occupation || '',
                contact_no: c.contact_no || '',
                email: c.email || '',
                preferred_contact: 'SMS',
                purok: c.purok || 'Purok 1',
                is_tenant: '0',
                address: c.address || '',
                is_minor: false,
                guardian_name: '',
                guardian_relationship: '',
                guardian_contact: '',
                guardian_address: ''
            }));
            const chkMultComp = document.getElementById('chkMultipleComplainants');
            if (chkMultComp) {
                chkMultComp.checked = complainantsList.length > 1;
                chkMultComp.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }

        // 8. Respondents List
        if (Array.isArray(data.respondents) && data.respondents.length > 0) {
            respondentsList = data.respondents.map((r, idx) => ({
                resident_id: '',
                first_name: r.first_name || '',
                middle_name: r.middle_name || '',
                last_name: r.last_name || '',
                suffix: r.suffix || '',
                birthdate: r.birthdate || '',
                age: r.age || '',
                gender: r.gender || 'Male',
                civil_status: r.civil_status || 'Single',
                occupation: r.occupation || '',
                contact_no: r.contact_no || '',
                email: r.email || '',
                preferred_contact: 'Personal Delivery',
                purok: r.purok || 'Purok 1',
                is_tenant: '0',
                address: r.address || '',
                is_minor: false,
                guardian_name: '',
                guardian_relationship: '',
                guardian_contact: '',
                guardian_address: '',
                contact_unknown: !r.contact_no,
                middle_unknown: !r.middle_name,
                birth_unknown: !r.age && !r.birthdate,
                kp_jurisdiction_exception: false
            }));
            const chkMultResp = document.getElementById('chkMultipleRespondents');
            if (chkMultResp) {
                chkMultResp.checked = respondentsList.length > 1;
                chkMultResp.dispatchEvent(new Event('change', { bubbles: true }));
            }
        }

        // Sync & re-render
        syncHiddenPartyInputs();
        renderParties();
        window.validateDistinctParties?.();
        triggerDuplicateCheck();

        const compListEl = document.getElementById('complainantsSummaryList');
        const respListEl = document.getElementById('respondentsSummaryList');
        highlightEl(compListEl);
        highlightEl(respListEl);

        window.agapNotify?.('Form fields successfully populated from document scan!', 'success', 'Document Scanner');
    }

    // Attach Scanner Trigger Listeners
    document.getElementById('btnScanDocViewer')?.addEventListener('click', () => {
        triggerDocumentScanner(currentKp7File);
    });
    document.getElementById('btnTriggerScanFromViewer')?.addEventListener('click', () => {
        triggerDocumentScanner(currentKp7File);
    });
    document.getElementById('btnFloatingScanDoc')?.addEventListener('click', () => {
        triggerDocumentScanner(currentKp7File);
    });

    // Auto-scan callback when file is selected if user clicked scan on empty state
    const origHandleKp7 = handleKp7FileSelection;
    handleKp7FileSelection = function(file) {
        origHandleKp7(file);
        if (window._autoScanOnSelect) {
            window._autoScanOnSelect = false;
            setTimeout(() => { triggerDocumentScanner(file); }, 250);
        }
    };

    // ═════════════════════════════════════════════════════════════════════════
    // ACCIDENTAL REFRESH / NAVIGATION PROTECTION
    // ═════════════════════════════════════════════════════════════════════════
    let isFormDirty = false;
    let isSubmitting = false;

    createForm?.addEventListener('input', () => { isFormDirty = true; });
    createForm?.addEventListener('change', () => { isFormDirty = true; });

    window.addEventListener('beforeunload', (e) => {
        if (isFormDirty && !isSubmitting) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    createForm?.addEventListener('submit', (e) => {
        if (e.defaultPrevented) return;
        isSubmitting = true;
        isFormDirty = false;
    });

    // ── Damages > ₱5,000 Statutory Jurisdiction Warning & Blotter Enforcement ──
    const offenseFineInput = document.getElementById('offenseFineMax');
    const damagesWarningBanner = document.getElementById('damagesJurisdictionWarning');
    const damagesDisplaySpan = document.getElementById('damagesDisplayAmount');
    const blotterRefInput = document.getElementById('blotterRefNo');
    const blotterNoticeEl = document.getElementById('blotterJurisdictionNotice');
    const blotterAckBox = document.getElementById('blotterOnlyAcknowledged');
    const btnJumpBlotter = document.getElementById('btnFocusBlotterRef');
    const resolutionInput = document.getElementById('requestedResolution');

    function checkDamagesJurisdiction() {
        if (!offenseFineInput || !damagesWarningBanner) return;
        let amount = parseFloat(offenseFineInput.value) || 0;

        if (amount <= 0 && resolutionInput && resolutionInput.value) {
            const matches = resolutionInput.value.match(/(?:(?:₱|php|pesos?|amount|cost|worth)\s*([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{2})?|[0-9]+(?:\.[0-9]{2})?)|([0-9]{1,3}(?:,[0-9]{3})*(?:\.[0-9]{2})?|[0-9]+(?:\.[0-9]{2})?)\s*(?:pesos?|php))/i);
            if (matches) {
                const rawNum = (matches[1] || matches[2] || '').replace(/,/g, '');
                const parsed = parseFloat(rawNum);
                if (parsed > 5000) {
                    amount = parsed;
                    offenseFineInput.value = parsed.toFixed(2);
                }
            }
        }

        if (amount > 5000) {
            damagesWarningBanner.style.display = 'block';
            if (damagesDisplaySpan) {
                damagesDisplaySpan.textContent = '₱' + amount.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            }
            if (blotterNoticeEl) blotterNoticeEl.style.display = 'block';
            if (blotterRefInput && !blotterRefInput.value.trim()) {
                blotterRefInput.style.borderColor = '#d97706';
            }
        } else {
            damagesWarningBanner.style.display = 'none';
            if (blotterNoticeEl) blotterNoticeEl.style.display = 'none';
            if (blotterRefInput) {
                blotterRefInput.style.borderColor = '';
                blotterRefInput.classList.remove('blotter-highlight-pulse');
            }
        }
    }

    offenseFineInput?.addEventListener('input', checkDamagesJurisdiction);
    offenseFineInput?.addEventListener('change', checkDamagesJurisdiction);
    resolutionInput?.addEventListener('blur', () => {
        if (offenseFineInput && (!offenseFineInput.value || parseFloat(offenseFineInput.value) <= 0)) {
            checkDamagesJurisdiction();
        }
    });

    btnJumpBlotter?.addEventListener('click', () => {
        if (!blotterRefInput) return;
        blotterRefInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
        blotterRefInput.focus();
        blotterRefInput.classList.add('blotter-highlight-pulse');
        setTimeout(() => {
            blotterRefInput.classList.remove('blotter-highlight-pulse');
        }, 3000);

        if (!blotterRefInput.value.trim()) {
            const currentYear = new Date().getFullYear();
            blotterRefInput.value = 'BLT-' + currentYear + '-';
            blotterRefInput.setSelectionRange(blotterRefInput.value.length, blotterRefInput.value.length);
        }
    });

    checkDamagesJurisdiction();
    window.checkDamagesJurisdiction = checkDamagesJurisdiction;

    // ── Safe Spaces Act (RA 11313) Mandatory 1st Offense Toggle & VAWC/PNP Routing ──
    const safeSpacesWrapperEl = document.getElementById('safeSpacesOffenseWrapper');
    const chkFirstOffenseEl = document.getElementById('chkFirstOffenseCatcalling');
    const chkRepeatVawcEl = document.getElementById('chkRepeatOffenseVawc');
    const cardFirstOffenseEl = document.getElementById('cardFirstOffenseCatcalling');
    const cardRepeatVawcEl = document.getElementById('cardRepeatOffenseVawc');
    const vawcRoutingBannerEl = document.getElementById('vawcPnpRoutingBanner');

    function isSafeSpacesCategorySelected() {
        if (!categorySelectEl || !categorySelectEl.options || categorySelectEl.selectedIndex <= 0) return false;
        const txt = (categorySelectEl.options[categorySelectEl.selectedIndex]?.text || '').toLowerCase();
        return txt.includes('safe spaces') || txt.includes('catcalling') || txt.includes('bawal bastos') || txt.includes('11313');
    }

    function syncSafeSpacesOffenseUI() {
        if (!safeSpacesWrapperEl) return;
        const active = isSafeSpacesCategorySelected();
        if (!active) {
            safeSpacesWrapperEl.style.display = 'none';
            if (chkFirstOffenseEl) chkFirstOffenseEl.required = false;
            return;
        }

        safeSpacesWrapperEl.style.display = 'block';
        const caseTypeSel = document.getElementById('caseType');
        if (caseTypeSel && caseTypeSel.value !== 'Criminal') {
            caseTypeSel.value = 'Criminal';
        }

        const isFirst = !!chkFirstOffenseEl?.checked;
        const isRepeat = !!chkRepeatVawcEl?.checked;

        if (chkFirstOffenseEl) {
            chkFirstOffenseEl.required = !isRepeat;
        }

        cardFirstOffenseEl?.classList.toggle('active-first', isFirst);
        cardRepeatVawcEl?.classList.toggle('active-vawc', isRepeat);
        safeSpacesWrapperEl.classList.toggle('is-verified-first', isFirst && !isRepeat);
        safeSpacesWrapperEl.classList.toggle('is-vawc-routed', isRepeat);

        if (vawcRoutingBannerEl) {
            vawcRoutingBannerEl.style.display = isRepeat ? 'block' : 'none';
        }
    }

    chkFirstOffenseEl?.addEventListener('change', () => {
        if (chkFirstOffenseEl.checked && chkRepeatVawcEl) {
            chkRepeatVawcEl.checked = false;
        }
        syncSafeSpacesOffenseUI();
    });

    chkRepeatVawcEl?.addEventListener('change', () => {
        if (chkRepeatVawcEl.checked && chkFirstOffenseEl) {
            chkFirstOffenseEl.checked = false;
        }
        syncSafeSpacesOffenseUI();
    });

    categorySelectEl?.addEventListener('change', syncSafeSpacesOffenseUI);
    syncSafeSpacesOffenseUI();
    window.isSafeSpacesCategorySelected = isSafeSpacesCategorySelected;

    // ─── Stage 1 Automation: Draft flag toggle ────────────────────────────────
    const draftFlagInput = document.getElementById('complaintIsDraftInput');
    document.getElementById('btnSaveComplaintDraft')?.addEventListener('click', () => {
        if (draftFlagInput) draftFlagInput.value = '1';
    });
    document.getElementById('btnSubmitComplaint')?.addEventListener('click', () => {
        if (draftFlagInput) draftFlagInput.value = '0';
    });

    // ─── Stage 1 Automation: Walk-in Lookup & Duplicate Linking ───────────────
    const lookupQueryInput = document.getElementById('walkinLookupQuery');
    const lookupBtn = document.getElementById('btnWalkinLookup');
    const clearLookupBtn = document.getElementById('btnClearWalkinLookup');
    const lookupResultsEl = document.getElementById('walkinLookupResults');

    function escapeHtmlLocal(val) {
        return String(val ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ch]));
    }

    async function runWalkinLookup() {
        const q = (lookupQueryInput?.value || '').trim();
        if (q.length < 2) {
            window.agapNotify?.('Enter at least 2 characters (Reference ID, name, or contact number).', 'warning', 'Walk-in Lookup');
            return;
        }
        if (lookupBtn) lookupBtn.disabled = true;
        try {
            const resp = await fetch(`../../../backend/api/complaints/check-duplicate.php?reference_id=${encodeURIComponent(q)}`, {
                headers: { Accept: 'application/json' }
            });
            const data = await resp.json();
            const rows = Array.isArray(data.duplicates) ? data.duplicates : [];
            if (clearLookupBtn) clearLookupBtn.style.display = 'inline-flex';
            if (!lookupResultsEl) return;
            lookupResultsEl.style.display = 'block';

            if (!rows.length) {
                lookupResultsEl.innerHTML = '<div style="padding:10px 12px; background:#fff; border:1px solid #cbd5e1; border-radius:8px; font-size:0.84rem; color:#475569;">No matching active complaint found. Proceed with filing a new Walk-in complaint below.</div>';
                return;
            }

            lookupResultsEl.innerHTML = rows.map((row) => {
                const ref = row.intake_reference || row.complaint_number || ('INT-' + row.complaint_id);
                const src = row.complaint_source === 'Online' ? 'Online' : 'Walk-in';
                const srcBg = src === 'Online' ? '#dbeafe; color:#1d4ed8' : '#e2e8f0; color:#334155';
                return `
                    <div style="padding:12px 14px; background:#fff; border:1.5px solid #93c5fd; border-radius:8px; margin-bottom:8px;">
                        <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap;">
                            <div>
                                <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                    <strong style="color:#0f172a; font-size:0.9rem;">${escapeHtmlLocal(ref)}</strong>
                                    <span style="padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700; background:${srcBg};">${escapeHtmlLocal(src)}</span>
                                    <span style="padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700; background:#fef3c7; color:#92400e;">${escapeHtmlLocal(row.status || 'Filed')}</span>
                                </div>
                                <div style="font-size:0.84rem; color:#1e293b; font-weight:600; margin-top:4px;">${escapeHtmlLocal(row.complaint_title || 'Untitled Complaint')}</div>
                                <div style="font-size:0.78rem; color:#64748b; margin-top:2px;">Parties: ${escapeHtmlLocal(row.complainant_names || 'Complainant')} vs ${escapeHtmlLocal(row.respondent_names || 'Respondent')}</div>
                            </div>
                            <div style="display:flex; gap:6px; align-items:center;">
                                <a href="complaint-details.php?id=${Number(row.complaint_id)}" class="btn-secondary btn-sm" style="text-decoration:none;">View Record</a>
                                <button type="button" class="btn-create btn-sm" data-link-existing-id="${Number(row.complaint_id)}" data-link-existing-ref="${escapeHtmlLocal(ref)}">Link Walk-in Visit</button>
                            </div>
                        </div>
                    </div>
                `;
            }).join('');

            lookupResultsEl.querySelectorAll('[data-link-existing-id]').forEach((btn) => {
                btn.addEventListener('click', async () => {
                    const targetId = btn.getAttribute('data-link-existing-id');
                    const targetRef = btn.getAttribute('data-link-existing-ref');
                    const walkinNotes = window.prompt(`Optional walk-in verification notes for ${targetRef}:`, 'Complainant appeared in person to confirm/follow up on online submission.');
                    if (walkinNotes === null) return;
                    btn.disabled = true;
                    try {
                        const fd = new FormData();
                        fd.append('complaint_id', String(targetId));
                        fd.append('walkin_notes', walkinNotes);
                        const linkResp = await fetch('../../../backend/api/complaints/link-duplicate.php', {
                            method: 'POST',
                            body: fd
                        });
                        const linkRes = await linkResp.json();
                        if (linkRes.success) {
                            window.agapNotify?.(linkRes.message || `Linked walk-in visit to ${targetRef}.`, 'success', 'Walk-in Linked');
                            if (linkRes.redirect_url) {
                                window.location.href = linkRes.redirect_url;
                            } else {
                                window.location.href = `complaint-details.php?id=${encodeURIComponent(String(targetId))}`;
                            }
                        } else {
                            window.agapNotify?.(linkRes.message || 'Unable to link walk-in visit.', 'error', 'Walk-in Lookup');
                            btn.disabled = false;
                        }
                    } catch (_) {
                        window.agapNotify?.('Connection error while linking walk-in visit.', 'error', 'Walk-in Lookup');
                        btn.disabled = false;
                    }
                });
            });
        } catch (_) {
            window.agapNotify?.('Unable to search existing filings right now.', 'error', 'Walk-in Lookup');
        } finally {
            if (lookupBtn) lookupBtn.disabled = false;
        }
    }

    lookupBtn?.addEventListener('click', runWalkinLookup);
    lookupQueryInput?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            runWalkinLookup();
        }
    });
    clearLookupBtn?.addEventListener('click', () => {
        if (lookupQueryInput) lookupQueryInput.value = '';
        if (lookupResultsEl) {
            lookupResultsEl.innerHTML = '';
            lookupResultsEl.style.display = 'none';
        }
        clearLookupBtn.style.display = 'none';
    });

    // ─── Stage 1 Automation: Voice-to-Salaysay (STT) ──────────────────────────
    const voiceBtn = document.getElementById('btnComplaintVoiceRecord');
    const voiceStatus = document.getElementById('complaintVoiceStatus');
    const voiceNarrativeInput = document.getElementById('narrative');
    let voiceRecorder = null;
    let voiceChunks = [];
    let voiceStream = null;
    let isVoiceRecording = false;

    function setVoiceUi(recording, statusText = '') {
        isVoiceRecording = recording;
        if (voiceBtn) {
            voiceBtn.innerHTML = recording ? '&#9209; Stop Recording' : '&#127908; Record Voice (STT)';
            voiceBtn.style.borderColor = recording ? '#dc2626' : '';
            voiceBtn.style.color = recording ? '#dc2626' : '';
        }
        if (voiceStatus) {
            voiceStatus.textContent = statusText;
            voiceStatus.style.display = statusText ? 'inline' : 'none';
        }
    }

    voiceBtn?.addEventListener('click', async () => {
        if (isVoiceRecording && voiceRecorder) {
            voiceRecorder.stop();
            return;
        }

        const consentBox = document.querySelector('[data-ai-external-consent]');
        if (!consentBox?.checked) {
            const approved = window.confirm('Voice dictation sends audio to Google Gemini to draft an editable narrative. Check consent and start recording?');
            if (!approved) {
                window.agapNotify?.('Check external AI consent before recording voice dictation.', 'info', 'Voice Dictation');
                return;
            }
            if (consentBox) consentBox.checked = true;
        }

        if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
            window.agapNotify?.('Audio recording is not supported in this browser.', 'error', 'Voice Dictation');
            return;
        }

        try {
            voiceStream = await navigator.mediaDevices.getUserMedia({ audio: true });
            voiceChunks = [];
            voiceRecorder = new MediaRecorder(voiceStream);
            voiceRecorder.ondataavailable = (ev) => {
                if (ev.data && ev.data.size > 0) voiceChunks.push(ev.data);
            };
            voiceRecorder.onstop = async () => {
                voiceStream?.getTracks().forEach((t) => t.stop());
                voiceStream = null;
                setVoiceUi(false, 'Transcribing recording...');
                if (voiceBtn) voiceBtn.disabled = true;
                try {
                    const mime = voiceRecorder.mimeType || 'audio/webm';
                    const blob = new Blob(voiceChunks, { type: mime });
                    const ext = mime.includes('ogg') ? 'ogg' : (mime.includes('mp4') ? 'm4a' : 'webm');
                    const fd = new FormData();
                    fd.append('audio', blob, `salaysay.${ext}`);
                    fd.append('external_ai_consent', '1');
                    const resp = await fetch('../../../backend/api/ai/transcribe-audio.php', {
                        method: 'POST',
                        body: fd
                    });
                    const rawBody = await resp.text();
                    let res = null;
                    try {
                        res = rawBody ? JSON.parse(rawBody) : null;
                    } catch (_) {
                        res = null;
                    }
                    const text = String(res?.text || res?.transcript || '').trim();
                    let hasNonLatin = false;
                    try {
                        hasNonLatin = new RegExp('(?!\\p{Script=Latin})\\p{L}', 'u').test(text);
                    } catch (_) {
                        hasNonLatin = /[\u1100-\u11FF\u3040-\u30FF\u3130-\u318F\u3400-\u4DBF\u4E00-\u9FFF\uAC00-\uD7AF\u0400-\u04FF\u0600-\u06FF\u0E00-\u0E7F]/.test(text);
                    }
                    const hasUnintelligibleTag = /[\[\(<]\s*(?:no\s+(?:intelligible\s+)?speech|inaudible|unintelligible|illegible|indistinct|unclear|silence|silent|music|noise|background\s+noise|foreign(?:\s+language)?|non[- ]?(?:english|tagalog|filipino)|garbled)\s*[\]\)>]/i.test(text);

                    if (resp.ok && res?.success && text && !hasNonLatin && !hasUnintelligibleTag) {
                        if (voiceNarrativeInput) {
                            const existing = voiceNarrativeInput.value.trim();
                            voiceNarrativeInput.value = existing ? `${existing}\n${text}` : text;
                            voiceNarrativeInput.dispatchEvent(new Event('input', { bubbles: true }));
                        }
                        setVoiceUi(false, '');
                        window.agapNotify?.('Voice transcript inserted as an editable draft. Review before saving.', 'success', 'Voice Dictation');
                    } else {
                        const isWarn = res?.code === 'UNSUPPORTED_LANGUAGE' || res?.code === 'UNINTELLIGIBLE_SPEECH' || hasNonLatin || hasUnintelligibleTag;
                        const msg = hasNonLatin
                            ? 'Warning: Only Tagalog or English speech is accepted. The detected output was blocked and not inserted.'
                            : hasUnintelligibleTag
                                ? 'Warning: Speech was unclear or illegible. Speak clearly in Tagalog or English and try again; nothing was inserted.'
                                : (res?.message || 'Unable to transcribe audio recording.');
                        setVoiceUi(false, msg);
                        window.agapNotify?.(msg, isWarn ? 'warning' : 'error', 'Voice Dictation');
                    }
                } catch (_) {
                    setVoiceUi(false, '');
                    window.agapNotify?.('Connection error while transcribing voice recording.', 'error', 'Voice Dictation');
                } finally {
                    if (voiceBtn) voiceBtn.disabled = false;
                }
            };
            voiceRecorder.start();
            setVoiceUi(true, 'Listening... click Stop Recording when done.');
        } catch (_) {
            setVoiceUi(false, '');
            window.agapNotify?.('Microphone permission denied or unavailable.', 'error', 'Voice Dictation');
        }
    });

    // ─── Stage 1 Automation: 1-Click Incident Location & Party Address Presets ─
    function applyPartyAddressToIncident(partyType) {
        const streetEl = document.getElementById('incidentStreet');
        const purokEl = document.getElementById('incidentPurok');
        const statusEl = document.getElementById('incidentPresetStatus');
        const list = partyType === 'complainant' ? (typeof complainantsList !== 'undefined' ? complainantsList : []) : (typeof respondentsList !== 'undefined' ? respondentsList : []);
        const fallbackAddr = document.getElementById(partyType === 'complainant' ? 'complainantAddress' : 'respondentAddress')?.value?.trim() || '';
        const fallbackPurok = document.getElementById(partyType === 'complainant' ? 'complainantPurok' : 'respondentPurok')?.value?.trim() || '';
        const party = (Array.isArray(list) && list.length > 0) ? list[0] : { address: fallbackAddr, purok: fallbackPurok };
        const addr = String(party?.address || fallbackAddr || '').trim();
        const purok = String(party?.purok || fallbackPurok || '').trim();
        const partyLabelTl = partyType === 'complainant' ? 'nagsusumbong' : 'inirereklamo';

        if (!addr && !purok) {
            window.agapNotify?.(tr(
                `Ilagay muna ang address ng ${partyLabelTl}.`,
                `Enter the ${partyType}'s address first.`
            ), 'info', tr('Lokasyon ng Insidente', 'Incident Location'));
            return;
        }
        if (streetEl && addr) {
            streetEl.value = addr;
            streetEl.dispatchEvent(new Event('input', { bubbles: true }));
        }
        if (purokEl && purok) {
            const matchOpt = Array.from(purokEl.options).find((opt) => opt.value.toLowerCase() === purok.toLowerCase());
            if (matchOpt) {
                purokEl.value = matchOpt.value;
            } else if (purok.toLowerCase().includes('non-resident') || purok.toLowerCase().includes('outside')) {
                purokEl.value = 'Outside Tumana';
            }
            purokEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
        const partyLat = party?.home_latitude ?? party?.latitude ?? null;
        const partyLng = party?.home_longitude ?? party?.longitude ?? null;
        if (partyLat !== null && partyLat !== '' && partyLng !== null && partyLng !== '' && window.complaintMaps?.addComplaintMap?.setPoint) {
            document.getElementById('locationMapPinbox')?.classList.add('is-open');
            window.complaintMaps.addComplaintMap.map?.invalidateSize?.();
            window.complaintMaps.addComplaintMap.setPoint(Number(partyLat), Number(partyLng), 'selected', false);
        }
        if (statusEl) {
            statusEl.textContent = tr(
                `Kinopya mula sa address ng ${partyLabelTl}.`,
                `Copied from ${partyType}'s address.`
            );
        }
    }

    document.getElementById('btnPresetIncidentComplainant')?.addEventListener('click', () => applyPartyAddressToIncident('complainant'));
    document.getElementById('btnPresetIncidentRespondent')?.addEventListener('click', () => applyPartyAddressToIncident('respondent'));
    document.getElementById('btnPresetIncidentGps')?.addEventListener('click', () => {
        const statusEl = document.getElementById('incidentPresetStatus');
        if (!navigator.geolocation) {
            window.agapNotify?.(tr('Hindi sinusuportahan ang GPS geolocation sa device na ito.', 'GPS geolocation is not supported on this device.'), 'error', tr('Lokasyon sa GPS', 'Location GPS'));
            return;
        }
        if (statusEl) statusEl.textContent = tr('Kinukuha ang lokasyon sa GPS...', 'Detecting GPS location...');
        navigator.geolocation.getCurrentPosition(
            (pos) => {
                const { latitude, longitude } = pos.coords;
                document.getElementById('locationMapPinbox')?.classList.add('is-open');
                const controller = window.complaintMaps?.addComplaintMap;
                controller?.map?.invalidateSize?.();
                const ok = controller?.setPoint?.(latitude, longitude, 'selected', true);
                if (statusEl) {
                    statusEl.textContent = ok === false
                        ? tr('Ang lokasyon ng GPS ay nasa labas ng Lungsod ng Marikina; pakibago nang mano-mano.', 'GPS point is outside Marikina City; adjust manually.')
                        : tr('Naituro ang GPS at na-update ang address.', 'GPS pinned and address updated.');
                }
            },
            () => {
                if (statusEl) statusEl.textContent = '';
                window.agapNotify?.(tr('Hindi makuha ang koordinado ng GPS.', 'Unable to retrieve GPS coordinates.'), 'warning', tr('Lokasyon sa GPS', 'Location GPS'));
            },
            { enableHighAccuracy: true, timeout: 10000 }
        );
    });

    document.getElementById('btnModalSameAsComplainant')?.addEventListener('click', () => {
        const comp = (Array.isArray(complainantsList) && complainantsList.length > 0) ? complainantsList[0] : null;
        if (!comp) {
            window.agapNotify?.(tr('Magdagdag muna ng Nagsusumbong bago kopyahin ang kanilang address.', 'Add the Complainant first before copying their address.'), 'info', tr('Detalye ng Partido', 'Party Details'));
            return;
        }
        const modalPurokEl = document.getElementById('modalPurok');
        const modalAddressEl = document.getElementById('modalAddress');
        const modalLatEl = document.getElementById('modalLatitude');
        const modalLngEl = document.getElementById('modalLongitude');
        if (modalPurokEl && comp.purok) {
            modalPurokEl.value = comp.purok;
            modalPurokEl.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (modalAddressEl && comp.address) {
            modalAddressEl.value = comp.address;
            modalAddressEl.dispatchEvent(new Event('input', { bubbles: true }));
        }
        const compLat = comp.home_latitude ?? comp.latitude ?? '';
        const compLng = comp.home_longitude ?? comp.longitude ?? '';
        if (modalLatEl && compLat) modalLatEl.value = compLat;
        if (modalLngEl && compLng) modalLngEl.value = compLng;
        if (compLat && compLng && typeof setPartyAddressMapPoint === 'function') {
            setPartyAddressMapPoint(Number(compLat), Number(compLng), false);
        }
        window.agapNotify?.(tr('Kinopya ang Purok at address ng nagsusumbong.', "Copied complainant's Purok and street address."), 'success', tr('Detalye ng Partido', 'Party Details'));
    });

    window.addEventListener('agapLanguageChanged', () => {
        const stepIndicator = document.getElementById('wizardStepIndicator');
        if (stepIndicator) {
            stepIndicator.textContent = tr(`Hakbang ${currentWizardStep} sa ${totalWizardSteps}`, `Step ${currentWizardStep} of ${totalWizardSteps}`);
        }
        const cardTitle = document.getElementById('wizardCurrentStepTitle');
        const cardDesc = document.getElementById('wizardCurrentStepDesc');
        const stepMeta = getWizardStepMeta(currentWizardStep);
        if (cardTitle && stepMeta) cardTitle.textContent = stepMeta.title;
        if (cardDesc && stepMeta) cardDesc.textContent = stepMeta.desc;
        if (btnTogglePaperMap && locationMapPinbox) {
            const isOpen = locationMapPinbox.classList.contains('is-open');
            btnTogglePaperMap.textContent = isOpen
                ? tr('Itago ang Pin sa Mapa', 'Hide Map Pin')
                : tr('Ituro ang Eksaktong Lokasyon sa Mapa (Opsyonal)', 'Pin Precise Map Location (Optional)');
        }
        document.querySelectorAll('.additional-party-row').forEach((row) => {
            const sel = row.querySelector('.party-type-select');
            if (sel) {
                const map = { Witness: ['Saksi', 'Witness'], Complainant: ['Nagsusumbong', 'Complainant'], Respondent: ['Inirereklamo', 'Respondent'] };
                Array.from(sel.options).forEach((opt) => {
                    if (map[opt.value]) opt.textContent = tr(map[opt.value][0], map[opt.value][1]);
                });
            }
            const inp = row.querySelector('.party-search-input');
            if (inp) inp.placeholder = tr('Mag-type ng pangalan o address upang maghanap...', 'Type resident name or address to search...');
        });
        syncDateTimeInputs();
        renderParties();
        renderEvidenceQueue();
        updateStep5ReviewSummary();
    });
});
</script>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const DEFAULT_MAP_LAT = <?php echo json_encode($defaultMapLat); ?>;
    const DEFAULT_MAP_LNG = <?php echo json_encode($defaultMapLng); ?>;
    const DEFAULT_MAP_ZOOM = <?php echo json_encode($defaultMapZoom); ?>;
    const IS_RESIDENT_PORTAL = <?php echo json_encode($isResidentPortal); ?>;
    const tr = (tl, en) => {
        const lang = (typeof window.getAppLanguage === 'function')
            ? window.getAppLanguage()
            : (document.documentElement.getAttribute('data-agap-lang') || (IS_RESIDENT_PORTAL ? 'tl' : 'en'));
        return lang === 'tl' ? tl : en;
    };

    const hasFiveNarrative = Boolean(document.getElementById('fiveNarrative'));
    const quick = {
        name: document.getElementById('fiveRespondentName'),
        alias: document.getElementById('fiveRespondentAlias'),
        address: document.getElementById('fiveRespondentAddress'),
        place: document.getElementById('fiveIncidentPlace'),
        datetime: document.getElementById('fiveIncidentDateTime') || document.getElementById('incidentDateTime'),
        narrative: document.getElementById('fiveNarrative') || document.getElementById('narrative')
    };
    const canonical = {
        name: document.getElementById('respondentName'),
        first: document.getElementById('respondentFirstName'),
        last: document.getElementById('respondentLastName'),
        address: document.getElementById('respondentAddress'),
        place: document.getElementById('incidentStreet'),
        datetime: document.getElementById('fiveIncidentDateTime') ? document.getElementById('incidentDateTime') : null,
        narrative: hasFiveNarrative ? document.getElementById('narrative') : null,
        title: document.getElementById('complaintTitle')
    };
    const status = document.getElementById('fiveSyncStatus');

    const syncFiveFields = () => {
        const rawName = quick.name?.value.trim() || '';
        const rawAlias = quick.alias?.value.trim() || '';
        const effectiveName = rawName || (rawAlias ? `Alyas ${rawAlias}` : '');
        if (canonical.name) canonical.name.value = effectiveName;
        if (canonical.address) canonical.address.value = quick.address?.value.trim() || '';
        if (canonical.place) canonical.place.value = quick.place?.value.trim() || '';
        if (canonical.datetime && quick.datetime?.value) canonical.datetime.value = quick.datetime.value;
        if (canonical.narrative) {
            canonical.narrative.value = quick.narrative?.value.trim() || '';
            canonical.narrative.dispatchEvent(new Event('input', {bubbles:true}));
        }
        if (rawName) {
            const nameParts = rawName.split(/\s+/).filter(Boolean);
            if (canonical.first) canonical.first.value = nameParts.length > 1 ? nameParts.slice(0, -1).join(' ') : (nameParts[0] || '');
            if (canonical.last) canonical.last.value = nameParts.length > 1 ? nameParts.at(-1) : '';
        } else if (rawAlias) {
            if (canonical.first) canonical.first.value = 'Alyas';
            if (canonical.last) canonical.last.value = rawAlias;
        } else {
            if (canonical.first) canonical.first.value = '';
            if (canonical.last) canonical.last.value = '';
        }
        window.upsertFiveFieldRespondent?.(rawName, quick.address?.value || '', rawAlias);
        if (canonical.title && (!canonical.title.value.trim() || canonical.title.dataset.autoGenerated === '1')) {
            const respTarget = rawName || (rawAlias ? `Alyas ${rawAlias}` : '');
            if (IS_RESIDENT_PORTAL) {
                if (respTarget || quick.narrative?.value.trim()) {
                    canonical.title.value = respTarget ? `Complaint vs. ${respTarget}` : 'Online Community Concern';
                    canonical.title.dataset.autoGenerated = '1';
                    canonical.title.dispatchEvent(new Event('input', {bubbles:true}));
                }
            } else if (quick.narrative?.value.trim()) {
                canonical.title.value = quick.narrative.value.trim().replace(/\s+/g, ' ').slice(0, 120);
                canonical.title.dataset.autoGenerated = '1';
                canonical.title.dispatchEvent(new Event('input', {bubbles:true}));
            }
        }
        if (status && !IS_RESIDENT_PORTAL) status.textContent = 'Five essential details synced';
    };

    Object.values(quick).forEach((field) => field?.addEventListener('input', syncFiveFields));
    document.getElementById('fiveSameAddress')?.addEventListener('change', (event) => {
        if (event.target.checked && quick.place && quick.address) {
            quick.place.value = quick.address.value;
            quick.place.readOnly = true;
        } else if (quick.place) {
            quick.place.readOnly = false;
        }
        syncFiveFields();
    });

    document.getElementById('fiveExampleFill')?.addEventListener('click', () => {
        if (quick.name) quick.name.value = 'Juan Dela Cruz';
        if (quick.address) quick.address.value = 'Block 3 Lot 8, Purok 2, Tumana';
        if (quick.place) quick.place.value = 'In front of Tumana Market, Sampaguita Street';
        if (quick.narrative) quick.narrative.value = 'The respondent borrowed money and agreed to repay it on the stated date, but payment remains unpaid despite follow-up requests.';
        syncFiveFields();
    });

    document.getElementById('fiveEnhanceNarrative')?.addEventListener('click', () => {
        syncFiveFields();
        document.querySelector('[data-enhance-narrative]')?.click();
        const aiState = document.getElementById('fiveAiState');
        if (aiState) aiState.textContent = 'AI review requested';
    });

    const mapPinbox = document.getElementById('locationMapPinbox');
    const mapMount = document.getElementById('fiveMapMount');
    if (mapPinbox && mapMount) mapMount.appendChild(mapPinbox);
    document.getElementById('fiveToggleMap')?.addEventListener('click', () => {
        document.getElementById('btnTogglePaperMap')?.click();
        const open = mapPinbox?.classList.contains('is-open');
        const toggleBtn = document.getElementById('fiveToggleMap');
        if (toggleBtn) toggleBtn.textContent = open ? 'Close Precise Map Pinning' : 'Open Precise Map Pinning';
    });

    if (IS_RESIDENT_PORTAL) {
        const tumanaPoly = window.tumanaBoundary || [
            [14.6554682,121.0857081],[14.6562612,121.0859908],[14.6557911,121.0865123],[14.6566853,121.0867891],
            [14.6573361,121.0874608],[14.6566672,121.0882081],[14.6596216,121.0912009],[14.6605249,121.0911456],
            [14.6609324,121.0914765],[14.6617729,121.0920319],[14.6634173,121.0935248],[14.6639892,121.0936321],
            [14.6643486,121.0936995],[14.6645004,121.0938826],[14.6649347,121.0948585],[14.6652695,121.0952371],
            [14.6652424,121.0956829],[14.6648805,121.0961861],[14.664908,121.0963356],[14.6645002,121.0966408],
            [14.6642299,121.0967374],[14.6637829,121.0977901],[14.6629907,121.0988145],[14.6625832,121.0991486],
            [14.6625136,121.0996819],[14.6625395,121.100022],[14.6623861,121.1006225],[14.6621551,121.1005299],
            [14.6614757,121.1023379],[14.6602368,121.1019108],[14.6595948,121.1016599],[14.6589154,121.1019614],
            [14.6581343,121.1022551],[14.6574788,121.102553],[14.6569962,121.1027094],[14.6566377,121.102703],
            [14.656158,121.1026733],[14.6559169,121.1026982],[14.6553478,121.1027577],[14.6550262,121.1027938],
            [14.6548318,121.1027249],[14.6541841,121.1025018],[14.6534713,121.1024013],[14.6532707,121.102373],
            [14.6510737,121.101336],[14.6508768,121.1007973],[14.6507211,121.0992879],[14.650753,121.0989571],
            [14.6509538,121.098811],[14.6514718,121.0983827],[14.6521496,121.0978851],[14.6527322,121.0972236],
            [14.6535364,121.0959443],[14.6539003,121.0955034],[14.654028,121.0953166],[14.6537619,121.0950108],
            [14.6533329,121.0942299],[14.6530062,121.0934184]
        ];
        const checkInTumana = (lat, lng) => (typeof window.isWithinTumana === 'function' ? window.isWithinTumana(lat, lng) : false);

        const buildPinnedAddress = (result, lat, lng, existingText) => {
            const inTumana = checkInTumana(lat, lng);
            const addr = (result && result.address) || {};
            let houseNo = addr.house_number || addr.building || '';
            if (!houseNo && existingText) {
                const m = existingText.trim().match(/^(?:(?:#|no\.?|unit|lot|blk|block)\s*[^,]+|[0-9]+[A-Za-z]?(?:\s*-\s*[0-9]+)?)\b/i);
                if (m) houseNo = m[0].trim();
            }
            const road = addr.road || addr.pedestrian || addr.footway || addr.street || addr.path || '';
            const streetPart = (houseNo && road)
                ? (road.toLowerCase().includes(houseNo.toLowerCase()) ? road : `${houseNo} ${road}`)
                : (houseNo || road);
            const rawNeighbourhood = addr.neighbourhood || addr.suburb || addr.quarter || addr.residential || addr.subdivision || '';
            const neighbourhood = rawNeighbourhood && rawNeighbourhood.toLowerCase() !== 'tumana' ? rawNeighbourhood : '';
            const locality = inTumana
                ? 'Barangay Tumana, Marikina City'
                : ([addr.suburb || addr.quarter || addr.village, addr.city || addr.town || 'Marikina City'].filter(Boolean).join(', '));
            const parts = [streetPart, neighbourhood, locality].filter((part, idx, arr) => {
                if (!part) return false;
                return arr.findIndex((other) => other.toLowerCase() === part.toLowerCase()) === idx;
            });
            return parts.length > 0
                ? parts.join(', ')
                : `${tr('Naiturong Lokasyon', 'Pinned Location')} (${lat.toFixed(5)}, ${lng.toFixed(5)}), ${inTumana ? 'Barangay Tumana, Marikina City' : 'Marikina City'}`;
        };

        const createTumanaPinMap = ({
            mapId,
            addressInput,
            latInput,
            lngInput,
            stateInput,
            statusEl,
            coordsEl,
            recenterBtn,
            clearBtn,
            defaultStatusTl,
            defaultStatusEn,
            onPinResolved
        }) => {
            const container = document.getElementById(mapId);
            if (!container || typeof L === 'undefined') {
                if (statusEl) {
                    statusEl.textContent = tr('Hindi na-load ang mapa ng Leaflet. Maaari mong i-type ang address sa itaas.', 'Leaflet map could not load. You may type the address above.');
                }
                return null;
            }

            const map = L.map(container, { center: [DEFAULT_MAP_LAT, DEFAULT_MAP_LNG], zoom: DEFAULT_MAP_ZOOM });
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; OpenStreetMap contributors',
                maxZoom: 19
            }).addTo(map);

            const tumanaLayer = L.polygon(tumanaPoly, {
                color: '#1d4ed8',
                weight: 2.5,
                fillColor: '#3b82f6',
                fillOpacity: 0.16,
                interactive: false
            }).addTo(map);
            map.setView([DEFAULT_MAP_LAT, DEFAULT_MAP_LNG], DEFAULT_MAP_ZOOM);
            setTimeout(() => map.invalidateSize(true), 180);
            window.addEventListener('load', () => map.invalidateSize(true));
            if (typeof ResizeObserver !== 'undefined') {
                const ro = new ResizeObserver(() => map.invalidateSize());
                ro.observe(container);
            }

            let marker = null;
            let lookupVersion = 0;

            const setPin = async (lat, lng, options = {}) => {
                const { reverseGeocode = true, pan = true } = options;
                if (!marker) {
                    marker = L.marker([lat, lng], { draggable: true }).addTo(map);
                    marker.on('dragend', (ev) => {
                        const pos = ev.target.getLatLng();
                        setPin(pos.lat, pos.lng, { reverseGeocode: true, pan: false });
                    });
                } else {
                    marker.setLatLng([lat, lng]);
                    if (!map.hasLayer(marker)) marker.addTo(map);
                }

                if (latInput) latInput.value = lat.toFixed(6);
                if (lngInput) lngInput.value = lng.toFixed(6);
                if (stateInput) stateInput.value = 'selected';
                if (coordsEl) coordsEl.textContent = `${lat.toFixed(6)}° N, ${lng.toFixed(6)}° E`;
                if (pan) map.panTo([lat, lng]);

                const inTumana = checkInTumana(lat, lng);
                if (!reverseGeocode) {
                    if (statusEl) {
                        statusEl.textContent = inTumana
                            ? tr('Naituro sa loob ng Barangay Tumana.', 'Pinned inside Barangay Tumana.')
                            : tr('Naituro sa labas ng hangganan ng Barangay Tumana.', 'Pinned outside Barangay Tumana boundary.');
                        statusEl.style.color = inTumana ? '#15803d' : '#b45309';
                    }
                    return;
                }

                const reqVer = ++lookupVersion;
                if (statusEl) {
                    statusEl.textContent = tr('Hinahanap ang address mula sa pin...', 'Resolving pinned address...');
                    statusEl.style.color = '#1d4ed8';
                }

                let resolved = `${tr('Naiturong Lokasyon', 'Pinned Location')} (${lat.toFixed(5)}, ${lng.toFixed(5)}), ${inTumana ? 'Barangay Tumana, Marikina City' : 'Marikina City'}`;
                try {
                    const resp = await fetch(
                        `https://nominatim.openstreetmap.org/reverse?format=jsonv2&lat=${encodeURIComponent(lat)}&lon=${encodeURIComponent(lng)}&zoom=18&addressdetails=1`,
                        { headers: { Accept: 'application/json' } }
                    );
                    if (resp.ok) {
                        const data = await resp.json();
                        if (reqVer !== lookupVersion) return;
                        resolved = buildPinnedAddress(data, lat, lng, addressInput?.value || '');
                    }
                } catch (_) {
                    if (reqVer !== lookupVersion) return;
                }

                if (addressInput) {
                    addressInput.value = resolved;
                    addressInput.dispatchEvent(new Event('input', { bubbles: true }));
                }
                if (statusEl) {
                    statusEl.textContent = inTumana
                        ? tr('Naituro sa loob ng Barangay Tumana · Napunan ang address.', 'Pinned inside Barangay Tumana · Address updated.')
                        : tr('Naituro malapit/sa labas ng Tumana · Napunan ang address.', 'Pinned near/outside Tumana boundary · Address updated.');
                    statusEl.style.color = inTumana ? '#15803d' : '#b45309';
                }
                if (typeof onPinResolved === 'function') {
                    onPinResolved({ lat, lng, address: resolved, inTumana });
                }
            };

            const clearPin = () => {
                if (marker && map.hasLayer(marker)) {
                    map.removeLayer(marker);
                }
                marker = null;
                if (latInput) latInput.value = '';
                if (lngInput) lngInput.value = '';
                if (stateInput) stateInput.value = 'none';
                if (coordsEl) coordsEl.textContent = `${DEFAULT_MAP_LAT.toFixed(4)}° N, ${DEFAULT_MAP_LNG.toFixed(4)}° E`;
                if (statusEl) {
                    statusEl.textContent = tr(defaultStatusTl, defaultStatusEn);
                    statusEl.style.color = '#475569';
                }
                map.setView([DEFAULT_MAP_LAT, DEFAULT_MAP_LNG], DEFAULT_MAP_ZOOM);
            };

            map.on('click', (ev) => {
                setPin(ev.latlng.lat, ev.latlng.lng, { reverseGeocode: true, pan: false });
            });
            recenterBtn?.addEventListener('click', (ev) => {
                ev.preventDefault();
                map.setView([DEFAULT_MAP_LAT, DEFAULT_MAP_LNG], DEFAULT_MAP_ZOOM);
                map.invalidateSize(true);
            });
            clearBtn?.addEventListener('click', (ev) => {
                ev.preventDefault();
                clearPin();
                if (typeof onPinResolved === 'function') {
                    onPinResolved({ lat: null, lng: null, address: addressInput?.value || '', inTumana: false, cleared: true });
                }
            });

            if (latInput?.value && lngInput?.value) {
                const initLat = parseFloat(latInput.value);
                const initLng = parseFloat(lngInput.value);
                if (!Number.isNaN(initLat) && !Number.isNaN(initLng)) {
                    setPin(initLat, initLng, { reverseGeocode: false, pan: true });
                }
            }

            return { map, setPin, clearPin };
        };

        const respLatInput = document.getElementById('respondentLatitude');
        const respLngInput = document.getElementById('respondentLongitude');
        const respPurokInput = document.getElementById('respondentPurok');
        const incLatInput = document.getElementById('locationLatitude');
        const incLngInput = document.getElementById('locationLongitude');
        const incStateInput = document.getElementById('mapLocationState');
        const incPurokInput = document.getElementById('incidentPurok');
        const sameAddressCheck = document.getElementById('fiveSameAddress');

        let incidentMapCtrl = null;
        createTumanaPinMap({
            mapId: 'fiveRespondentMap',
            addressInput: quick.address,
            latInput: respLatInput,
            lngInput: respLngInput,
            stateInput: null,
            statusEl: document.getElementById('fiveRespondentMapStatus'),
            coordsEl: document.getElementById('fiveRespondentMapCoords'),
            recenterBtn: document.getElementById('btnRecenterRespondentMap'),
            clearBtn: document.getElementById('btnClearRespondentMap'),
            defaultStatusTl: 'I-click ang mapa sa loob ng Barangay Tumana upang ituro at awtomatikong punan ang tirahan ng inirereklamo (opsyonal).',
            defaultStatusEn: 'Click on the map inside Barangay Tumana to pin and auto-fill the respondent address (optional).',
            onPinResolved: ({ lat, lng, address, cleared }) => {
                if (respPurokInput) {
                    respPurokInput.value = cleared
                        ? ''
                        : ((typeof autoDetectPurokFromAddress === 'function' ? autoDetectPurokFromAddress(address) : '') || 'Purok 1');
                }
                if (sameAddressCheck?.checked && quick.place) {
                    quick.place.value = address;
                    if (!cleared && lat !== null && lng !== null && incidentMapCtrl) {
                        incidentMapCtrl.setPin(lat, lng, { reverseGeocode: false, pan: true });
                    } else if (cleared && incidentMapCtrl) {
                        incidentMapCtrl.clearPin();
                    }
                }
                syncFiveFields();
            }
        });

        incidentMapCtrl = createTumanaPinMap({
            mapId: 'fiveIncidentMap',
            addressInput: quick.place,
            latInput: incLatInput,
            lngInput: incLngInput,
            stateInput: incStateInput,
            statusEl: document.getElementById('fiveIncidentMapStatus'),
            coordsEl: document.getElementById('fiveIncidentMapCoords'),
            recenterBtn: document.getElementById('btnRecenterIncidentMap'),
            clearBtn: document.getElementById('btnClearIncidentMap'),
            defaultStatusTl: 'I-click ang mapa sa loob ng Barangay Tumana upang ituro at awtomatikong punan kung saan ito nangyari.',
            defaultStatusEn: 'Click on the map inside Barangay Tumana to pin and auto-fill where it happened.',
            onPinResolved: ({ address, cleared }) => {
                if (incPurokInput && !cleared) {
                    incPurokInput.value = (typeof autoDetectPurokFromAddress === 'function' ? autoDetectPurokFromAddress(address) : '') || 'Tumana';
                }
                syncFiveFields();
            }
        });

        sameAddressCheck?.addEventListener('change', (ev) => {
            if (ev.target.checked) {
                const rLat = parseFloat(respLatInput?.value || '');
                const rLng = parseFloat(respLngInput?.value || '');
                if (!Number.isNaN(rLat) && !Number.isNaN(rLng) && incidentMapCtrl) {
                    incidentMapCtrl.setPin(rLat, rLng, { reverseGeocode: false, pan: true });
                }
                if (incPurokInput && respPurokInput?.value) {
                    incPurokInput.value = respPurokInput.value;
                }
            }
        });

        const syncResidentIncidentMetadata = () => {
            const timeUnknownHidden = document.getElementById('isTimeUnknown');
            if (timeUnknownHidden) {
                timeUnknownHidden.value = '0';
            }
            if (incPurokInput && quick.place?.value) {
                const detectedIncPurok = typeof autoDetectPurokFromAddress === 'function' ? autoDetectPurokFromAddress(quick.place.value) : '';
                if (detectedIncPurok) incPurokInput.value = detectedIncPurok;
            }
            if (canonical.title) {
                const rawNarr = (quick.narrative?.value || '').trim();
                const firstSentence = rawNarr.split(/[\r\n.!?]+/)[0].trim();
                const fallbackSubject = quick.name?.value.trim() || quick.alias?.value.trim() || 'Sumbong';
                const derivedTitle = firstSentence.slice(0, 90) || `Reklamo laban kay ${fallbackSubject}`;
                if (!canonical.title.dataset.manual || !canonical.title.value.trim()) {
                    canonical.title.value = derivedTitle;
                }
            }
        };

        quick.datetime?.addEventListener('change', syncResidentIncidentMetadata);
        quick.place?.addEventListener('input', syncResidentIncidentMetadata);
        quick.narrative?.addEventListener('input', syncResidentIncidentMetadata);

        const residentForm = document.getElementById('createComplaintForm');
        residentForm?.addEventListener('submit', (e) => {
            syncFiveFields();
            syncResidentIncidentMetadata();

            const respNameVal = quick.name?.value?.trim() || '';
            const respAliasVal = quick.alias?.value?.trim() || '';
            const incPlaceVal = quick.place?.value?.trim() || '';
            const dtVal = quick.datetime?.value?.trim() || '';
            const narrVal = quick.narrative?.value?.trim() || '';
            const privacyBox = document.getElementById('privacyNoticeAcknowledged');

            if (!respNameVal && !respAliasVal) {
                e.preventDefault();
                e.stopImmediatePropagation();
                window.agapNotify?.(tr('Pakilagay ang Pangalan o Alyas ng inirereklamo.', 'Please enter the Respondent Name or Alias.'), 'error');
                quick.name?.focus();
                return;
            }
            if (!incPlaceVal) {
                e.preventDefault();
                e.stopImmediatePropagation();
                window.agapNotify?.(tr('Pakilagay o ituro sa mapa kung saan nangyari ang insidente.', 'Please enter or pin where the incident happened.'), 'error');
                quick.place?.focus();
                return;
            }
            if (!dtVal) {
                e.preventDefault();
                e.stopImmediatePropagation();
                window.agapNotify?.(tr('Pakilagay ang Petsa at Oras ng Insidente.', 'Please enter the Date & Time of Incident.'), 'error');
                quick.datetime?.focus();
                return;
            }
            const chosen = new Date(dtVal);
            if (Number.isNaN(chosen.getTime()) || chosen > new Date()) {
                e.preventDefault();
                e.stopImmediatePropagation();
                window.agapNotify?.(tr('Ang petsa at oras ng insidente ay hindi maaaring nasa hinaharap.', 'Incident date and time cannot be in the future.'), 'error');
                quick.datetime?.focus();
                return;
            }
            if (narrVal.length < 10) {
                e.preventDefault();
                e.stopImmediatePropagation();
                window.agapNotify?.(tr('Pakilahad ang nangyari sa Salaysay.', 'Please describe what happened in the Narrative.'), 'error');
                quick.narrative?.focus();
                return;
            }
            if (privacyBox && !privacyBox.checked) {
                e.preventDefault();
                e.stopImmediatePropagation();
                window.agapNotify?.(tr('Pakikumpirma ang Abiso sa Data Privacy bago magsumite.', 'Please acknowledge the Data Privacy Notice before submitting.'), 'error');
                privacyBox.focus();
                return;
            }
        }, true);

        syncResidentIncidentMetadata();
    }

    document.getElementById('fiveContinue')?.addEventListener('click', () => {
        if (!quick.name?.value.trim() && !quick.alias?.value.trim()) {
            quick.name?.focus();
            window.agapNotify?.(tr('Pakilagay ang Pangalan o Alyas ng inirereklamo.', 'Please enter the Respondent Name or Alias.'), 'error');
            return;
        }
        const required = [quick.address, quick.place, quick.narrative];
        const missing = required.find((field) => !field?.value.trim());
        if (missing) {
            missing.focus();
            missing.reportValidity?.();
            return;
        }
        syncFiveFields();
        const advanced = document.getElementById('intakeAdvancedDetails');
        if (advanced) advanced.open = true;
        document.getElementById('intakeLayoutContainer')?.scrollIntoView({behavior:'smooth', block:'start'});
    });

    document.querySelectorAll('input[name="identity_submission_mode"]').forEach((radio) => {
        radio.addEventListener('change', () => {
            const banner = document.getElementById('fiveResidentSummary');
            if (!banner) return;
            banner.style.background = radio.value === 'Withheld' && radio.checked ? '#fff7ed' : '#eff6ff';
            banner.style.borderColor = radio.value === 'Withheld' && radio.checked ? '#fed7aa' : '#bfdbfe';
        });
    });

    syncFiveFields();
});
</script>

<?php
$initialComplainant = null;
if (!empty($old['complainant_resident_id']) || !empty($old['complainant_first_name']) || !empty($old['complainant_name'])) {
    $initialComplainant = [
        'resident_id' => $old['complainant_resident_id'] ?? '',
        'first_name' => $old['complainant_first_name'] ?? '',
        'middle_name' => $old['complainant_middle_name'] ?? '',
        'last_name' => $old['complainant_last_name'] ?? '',
        'suffix' => $old['complainant_suffix'] ?? '',
        'birthdate' => $old['complainant_birthdate'] ?? '',
        'age' => $old['complainant_age'] ?? '',
        'gender' => $old['complainant_gender'] ?? '',
        'civil_status' => $old['complainant_civil_status'] ?? '',
        'occupation' => $old['complainant_occupation'] ?? '',
        'contact_no' => $old['complainant_contact_no'] ?? '',
        'email' => $old['complainant_email'] ?? '',
        'preferred_contact' => $old['complainant_preferred_contact'] ?? 'SMS',
        'purok' => $old['complainant_purok'] ?? '',
        'is_tenant' => $old['complainant_is_tenant'] ?? '0',
        'address' => $old['complainant_address'] ?? '',
        'is_minor' => !empty($old['complainant_is_minor']) ? '1' : '0',
        'guardian_name' => $old['complainant_guardian_name'] ?? '',
        'guardian_relationship' => $old['complainant_guardian_relationship'] ?? '',
        'guardian_contact' => $old['complainant_guardian_contact'] ?? '',
        'guardian_address' => $old['complainant_guardian_address'] ?? ''
    ];
}
$initialRespondent = null;
if (!empty($old['respondent_resident_id']) || !empty($old['respondent_first_name']) || !empty($old['respondent_name'])) {
    $initialRespondent = [
        'resident_id' => $old['respondent_resident_id'] ?? '',
        'first_name' => $old['respondent_first_name'] ?? '',
        'middle_name' => $old['respondent_middle_name'] ?? '',
        'last_name' => $old['respondent_last_name'] ?? '',
        'suffix' => $old['respondent_suffix'] ?? '',
        'birthdate' => $old['respondent_birthdate'] ?? '',
        'age' => $old['respondent_age'] ?? '',
        'gender' => $old['respondent_gender'] ?? '',
        'civil_status' => $old['respondent_civil_status'] ?? '',
        'occupation' => $old['respondent_occupation'] ?? '',
        'contact_no' => $old['respondent_contact_no'] ?? '',
        'email' => $old['respondent_email'] ?? '',
        'purok' => $old['respondent_purok'] ?? '',
        'is_tenant' => $old['respondent_is_tenant'] ?? '0',
        'address' => $old['respondent_address'] ?? '',
        'is_minor' => !empty($old['respondent_is_minor']) ? '1' : '0',
        'guardian_name' => $old['respondent_guardian_name'] ?? '',
        'guardian_relationship' => $old['respondent_guardian_relationship'] ?? '',
        'guardian_contact' => $old['respondent_guardian_contact'] ?? '',
        'guardian_address' => $old['respondent_guardian_address'] ?? '',
        'contact_unknown' => !empty($old['respondent_contact_unknown']) ? '1' : '0',
        'middle_unknown' => !empty($old['respondent_middle_name_unknown']) ? '1' : '0',
        'birth_unknown' => !empty($old['respondent_birthdate_unknown']) ? '1' : '0'
    ];
}
?>
<?php include '../../layouts/footer.php'; ?>
