<?php
require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/models/Setting.php';
require_once __DIR__ . '/../../../backend/services/CsrfService.php';
require_once __DIR__ . '/../../../backend/services/SettingsAccessPolicy.php';
require_once __DIR__ . '/../../../backend/services/SecretaryDashboardService.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$userId = (int)($_SESSION['user_id'] ?? 0);
$roleId = (int)($_SESSION['role_id'] ?? 0);
$roleName = (string)($_SESSION['role_name'] ?? '');

if ($userId <= 0) {
    header('Location: ../auth/login.php');
    exit;
}

$isAdmin = SettingsAccessPolicy::canManageOperational($roleId, $roleName);
$canManageSensitiveSettings = SettingsAccessPolicy::canManageSensitive($roleId, $roleName);
$isLuponClerk = ($roleId === 2 || $roleName === 'Lupon Clerk');
$isBarangaySecretary = in_array(trim($roleName), ['Barangay Secretary', 'Secretary'], true);
$isResident = (($_SESSION['role_name'] ?? '') === 'Resident' || $roleId === 5);
$activeTab = trim((string)($_GET['tab'] ?? ''));
if (!$activeTab) {
    $activeTab = $isBarangaySecretary ? 'tab-puroks' : ($isLuponClerk ? 'tab-logistics' : ($isAdmin ? 'tab-barangay' : 'tab-profile'));
}
if (!str_starts_with($activeTab, 'tab-')) {
    $activeTab = 'tab-' . $activeTab;
}
if ($activeTab === 'tab-documents') {
    $activeTab = $isBarangaySecretary ? 'tab-puroks' : ($isLuponClerk ? 'tab-logistics' : 'tab-barangay');
}
$sensitiveTabs = ['tab-external', 'tab-security', 'tab-offline'];
if (!$canManageSensitiveSettings && in_array($activeTab, $sensitiveTabs, true)) {
    $activeTab = $isBarangaySecretary ? 'tab-puroks' : ($isLuponClerk ? 'tab-logistics' : ($isAdmin ? 'tab-barangay' : 'tab-profile'));
}
$allowedClerkTabs = ['tab-logistics', 'tab-profile', 'tab-password'];
if ($isLuponClerk && !in_array($activeTab, $allowedClerkTabs, true)) {
    $activeTab = 'tab-logistics';
}
$allowedSecretaryTabs = ['tab-puroks', 'tab-hours', 'tab-profile', 'tab-password'];
if ($isBarangaySecretary && !in_array($activeTab, $allowedSecretaryTabs, true)) {
    $activeTab = 'tab-puroks';
}
$allowedPersonalTabs = ['tab-profile', 'tab-password'];
if (!$isAdmin && !in_array($activeTab, $allowedPersonalTabs, true)) {
    $activeTab = 'tab-profile';
}

$settingModel = new Setting();
if ($isAdmin) {
    require_once __DIR__ . '/../../../backend/controllers/SettingsController.php';
    $settingsController = new SettingsController();
    $settingsPayload = $settingsController->getSettings($roleId, $roleName);
    $settings = $settingsPayload['settings'] ?? $settingModel->getAllSettings();
    $categories = $settingsPayload['categories'] ?? $settingModel->getCategories();
    $storage = $settingsPayload['storage'] ?? [];
    $diagnostics = $settingsPayload['diagnostics'] ?? [];
    $aiTranscriptionMetrics = $settingsPayload['ai_transcription_metrics'] ?? [];
} else {
    $settings = $settingModel->getAllSettings();
    $categories = $settingModel->getCategories();
    $storage = [];
    $diagnostics = [];
    $aiTranscriptionMetrics = [];
}
$profile = $settingModel->getUserProfile($userId) ?: [];

$holidaysJson = $settings['configured_holidays'] ?? '[]';
$workingDays = json_decode($settings['working_days'] ?? '["Mon","Tue","Wed","Thu","Fri"]', true) ?: ["Mon","Tue","Wed","Thu","Fri"];
$puroksList = SecretaryDashboardService::normalizePuroks((string) ($settings['barangay_puroks'] ?? ''));
$ltiaDemographicValue = static function (mixed $value, string $legacyPlaceholder): string {
    $normalized = trim((string) $value);
    return strcasecmp($normalized, $legacyPlaceholder) === 0 ? '' : $normalized;
};
$ltiaPopulation = $ltiaDemographicValue($settings['barangay_population'] ?? '', '60,000+');
$ltiaLandArea = $ltiaDemographicValue($settings['land_area'] ?? '', '191.4 Hectares');
$ltiaIra = $ltiaDemographicValue($settings['barangay_ira'] ?? '', '₱63M+');

$pageTitle = 'System & Personal Settings';
include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/vendor/leaflet/leaflet.css">
<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/settings.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/settings.css'); ?>">

<script>
    window.currentHolidaysList = <?php echo $holidaysJson ?: '[]'; ?>;
</script>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="settings-container">
            <!-- Header -->
            <div class="settings-header">
                <div>
                    <?php
                    $settingsHeaderTitle = match (true) {
                        $isBarangaySecretary => 'System &amp; Account Settings',
                        ($roleId === 2 || $roleName === 'Lupon Clerk') => 'System &amp; Account Settings',
                        ($roleId === 4 || $roleName === 'Summons Server') => 'System &amp; Account Settings',
                        $canManageSensitiveSettings => 'System &amp; Account Settings',
                        $isAdmin => 'Operational Settings',
                        default => 'Personal Account Settings',
                    };
                    $settingsHeaderSubtitle = match (true) {
                        ($isBarangaySecretary || $roleId === 2 || $roleName === 'Lupon Clerk' || $roleId === 4 || $roleName === 'Summons Server' || $canManageSensitiveSettings)
                            => 'Organized by category so settings stay clean and focused.',
                        $isAdmin => 'Manage Barangay Tumana operational settings, KP rules, categories, and Lupon duty schedules.',
                        default => 'Manage your personal user profile, security credentials, notifications, and language preferences.',
                    };
                    ?>
                    <h1 class="settings-header-title">
                        <span><?php echo $settingsHeaderTitle; ?></span>
                    </h1>
                    <p class="settings-header-subtitle">
                        <?php echo $settingsHeaderSubtitle; ?>
                    </p>
                </div>
                <?php if ($canManageSensitiveSettings): ?>
                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                        <a href="../../../backend/api/settings/backup-db.php" class="btn-secondary" title="Export complete database backup">
                            Database Backup (.sql)
                        </a>
                        <a href="../dashboard/admin-dashboard.php" class="btn-secondary" title="Return to Administrator Dashboard">
                            &larr; Dashboard
                        </a>
                    </div>
                <?php elseif ($roleId === 2 || $roleName === 'Lupon Clerk'): ?>
                    <div>
                        <a href="../dashboard/clerk-dashboard.php" class="btn-secondary" title="Return to Lupon Clerk Dashboard">
                            &larr; Dashboard
                        </a>
                    </div>
                <?php elseif ($roleId === 3 || $roleName === 'Lupon Member'): ?>
                    <div>
                        <a href="../dashboard/lupon-dashboard.php" class="btn-secondary" title="Return to Lupon / LISO Dashboard">
                            &larr; Dashboard
                        </a>
                    </div>
                <?php elseif ($roleId === 4 || $roleName === 'Summons Server'): ?>
                    <div>
                        <a href="../dashboard/server-dashboard.php" class="btn-secondary" title="Return to Summons Server Dashboard">
                            &larr; Dashboard
                        </a>
                    </div>
                <?php elseif ($roleName === 'BPSO'): ?>
                    <div>
                        <a href="../dashboard/bpso-dashboard.php" class="btn-secondary" title="Return to BPSO Desk Dashboard">
                            &larr; Dashboard
                        </a>
                    </div>
                <?php elseif ($isBarangaySecretary): ?>
                    <div>
                        <a href="../dashboard/secretary-dashboard.php" class="btn-secondary" title="Return to Secretary Dashboard">
                            &larr; Dashboard
                        </a>
                    </div>
                <?php endif; ?>
            </div>

            <!-- Two-Column Workspace -->
            <div class="settings-layout">
                <!-- Navigation Column -->
                <div class="settings-nav-card">
                    <?php if ($isAdmin): ?>
                        <div class="settings-nav-header">Administrative Controls</div>
                        <ul class="settings-nav-list">
                            <?php if ($isBarangaySecretary): ?>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-puroks' ? 'active' : ''; ?>" data-tab="tab-puroks">
                                    <span>Barangay Purok &amp; Blocks</span>
                                </button>
                            </li>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-hours' ? 'active' : ''; ?>" data-tab="tab-hours">
                                    <span>Session Durations &amp; Office Hours</span>
                                </button>
                            </li>
                            <?php else: ?>
                            <?php if (!$isLuponClerk): ?>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-barangay' ? 'active' : ''; ?>" data-tab="tab-barangay">
                                    <span>Barangay &amp; Signatories</span>
                                </button>
                            </li>
                            <?php endif; ?>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-logistics' ? 'active' : ''; ?>" data-tab="tab-logistics">
                                    <span>KP Rules &amp; Logistics</span>
                                </button>
                            </li>
                            <?php if (!$isLuponClerk): ?>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-categories' ? 'active' : ''; ?>" data-tab="tab-categories">
                                    <span>Categories &amp; Intake</span>
                                </button>
                            </li>
                            <?php if ($canManageSensitiveSettings): ?>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-external' ? 'active' : ''; ?>" data-tab="tab-external">
                                    <span>AI &amp; External Services</span>
                                </button>
                            </li>
                            <?php endif; ?>
                            <?php if ($canManageSensitiveSettings): ?>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-security' ? 'active' : ''; ?>" data-tab="tab-security">
                                    <span>Security &amp; Maintenance</span>
                                </button>
                            </li>
                            <li class="settings-nav-item">
                                <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-offline' ? 'active' : ''; ?>" data-tab="tab-offline">
                                    <span>Offline &amp; Cloud Sync</span>
                                </button>
                            </li>
                            <?php endif; ?>
                            <?php endif; ?>
                            <?php endif; ?>
                        </ul>
                        <div class="settings-nav-divider"></div>
                    <?php endif; ?>

                    <div class="settings-nav-header">Personal Preferences</div>
                    <ul class="settings-nav-list">
                        <li class="settings-nav-item">
                            <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-profile' ? 'active' : ''; ?>" data-tab="tab-profile">
                                <span>User Profile</span>
                            </button>
                        </li>
                        <li class="settings-nav-item">
                            <button type="button" class="settings-nav-btn <?php echo $activeTab === 'tab-password' ? 'active' : ''; ?>" data-tab="tab-password">
                                <span>Change Password</span>
                            </button>
                        </li>
                        <li class="settings-nav-item">
                            <button type="button" class="settings-nav-btn" data-tab="tab-profile" id="btnNavLanguagePref" onclick="window.focusLanguagePreferences && window.focusLanguagePreferences()">
                                <span>Language / Wika</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- Content Column -->
                <div class="settings-content-column">
                    <form id="settingsMainForm" onsubmit="event.preventDefault(); saveAllSettings();">
                        
                        <?php if ($isAdmin && $isBarangaySecretary): ?>
                            <!-- ===================================================================
                                 BARANGAY SECRETARY TAB 1: PUROK & BLOCKS MANAGEMENT
                                 =================================================================== -->
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-puroks' ? 'active' : ''; ?>" id="tab-puroks">
                                <div class="settings-card">
                                    <div class="settings-card-header" style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
                                        <div>
                                            <h3 class="settings-card-title">Barangay Purok &amp; Blocks Management</h3>
                                            <p class="settings-card-subtitle">Edit existing Purok blocks/streets or add new ones for Barangay Tumana.</p>
                                        </div>
                                        <button type="button" class="btn-primary btn-sm" id="btnSavePuroks" onclick="savePurokBlocksNow()">Save Purok Changes</button>
                                    </div>
                                    <div class="settings-card-body">
                                        <div id="purokBlocksList" style="display:flex; flex-direction:column; gap:10px;">
                                            <?php foreach ($puroksList as $purokItem): ?>
                                                <div class="purok-block-row" style="display:grid; grid-template-columns: minmax(140px, 0.36fr) minmax(220px, 1fr) auto; gap:10px; align-items:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:10px 12px;">
                                                    <input type="text" class="form-control purok-name-input" value="<?php echo htmlspecialchars($purokItem['name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="Purok name" aria-label="Purok name">
                                                    <input type="text" class="form-control purok-blocks-input" value="<?php echo htmlspecialchars($purokItem['blocks'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" placeholder="Blocks / streets" aria-label="Blocks or streets">
                                                    <button type="button" class="btn-danger btn-sm" onclick="removePurokBlockRow(this)">Remove</button>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>

                                        <div style="margin-top:14px; border:1.5px dashed #cbd5e1; border-radius:12px; padding:14px; background:#f8fafc;">
                                            <div style="font-size:0.8rem; font-weight:800; color:#2563eb; margin-bottom:10px;">+ Add New Purok / Block</div>
                                            <div style="display:grid; grid-template-columns: minmax(140px, 0.36fr) minmax(220px, 1fr) auto; gap:10px; align-items:center;">
                                                <input type="text" id="newPurokName" class="form-control" data-no-dirty="1" placeholder="e.g., Purok 8" aria-label="New Purok name">
                                                <input type="text" id="newPurokBlocks" class="form-control" data-no-dirty="1" placeholder="e.g., Block 1 – Block 4 (Ilang-Ilang St.)" aria-label="New Purok blocks">
                                                <button type="button" class="btn-primary btn-sm" id="btnAddPurokBlock" onclick="addPurokBlockRow()">Add +</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- ===================================================================
                                 BARANGAY SECRETARY TAB 2: SESSION DURATIONS & OFFICE HOURS
                                 =================================================================== -->
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-hours' ? 'active' : ''; ?>" id="tab-hours">
                                <div class="settings-card">
                                    <div class="settings-card-header" style="display:flex; justify-content:space-between; align-items:flex-start; gap:12px; flex-wrap:wrap;">
                                        <div>
                                            <h3 class="settings-card-title">Session Durations &amp; Office Hours</h3>
                                            <p class="settings-card-subtitle">Standard durations consumed by schedule conflict validators and calendar managers.</p>
                                        </div>
                                        <button type="button" class="btn-primary btn-sm" onclick="saveAllSettings()">Save Office Hours</button>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-2">
                                            <div class="form-group">
                                                <label class="form-label">Mediation Duration (Default / Max)</label>
                                                <div style="display: flex; gap: 8px;">
                                                    <input type="number" name="mediation_default_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_default_duration_min'] ?? '45'); ?>" min="15" max="120" placeholder="Default min">
                                                    <input type="number" name="mediation_max_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_max_duration_min'] ?? '60'); ?>" min="30" max="180" placeholder="Max min">
                                                </div>
                                                <div class="form-help">Minutes allocated per Punong Barangay session.</div>
                                            </div>

                                            <div class="form-group">
                                                <label class="form-label">Conciliation Duration (Default / Max)</label>
                                                <div style="display: flex; gap: 8px;">
                                                    <input type="number" name="conciliation_default_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['conciliation_default_duration_min'] ?? '60'); ?>" min="15" max="120" placeholder="Default min">
                                                    <input type="number" name="conciliation_max_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['conciliation_max_duration_min'] ?? '90'); ?>" min="30" max="180" placeholder="Max min">
                                                </div>
                                                <div class="form-help">Minutes allocated per Pangkat conciliation session.</div>
                                            </div>
                                        </div>

                                        <div class="form-grid-2" style="margin-top: 14px;">
                                            <div class="form-group">
                                                <label class="form-label">Barangay Working Hours Start</label>
                                                <input type="time" name="working_hours_start" class="form-control" value="<?php echo htmlspecialchars($settings['working_hours_start'] ?? '08:00'); ?>">
                                                <div class="form-help">Opening time of Barangay Lupon office.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Barangay Working Hours End</label>
                                                <input type="time" name="working_hours_end" class="form-control" value="<?php echo htmlspecialchars($settings['working_hours_end'] ?? '17:00'); ?>">
                                                <div class="form-help">Closing time of Barangay Lupon office.</div>
                                            </div>
                                        </div>

                                        <div class="form-grid-2" style="margin-top: 14px;">
                                            <div class="form-group">
                                                <label class="form-label">Mediation Session Window (Start / End)</label>
                                                <div style="display: flex; gap: 8px;">
                                                    <input type="time" name="mediation_hours_start" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_hours_start'] ?? '13:00'); ?>">
                                                    <input type="time" name="mediation_hours_end" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_hours_end'] ?? '16:30'); ?>">
                                                </div>
                                                <div class="form-help">Operating hours window for Punong Barangay formal mediation docket calls.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Mediation Hearing Venue</label>
                                                <input type="text" name="mediation_venue" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_venue'] ?? 'Lupon Court Room'); ?>">
                                                <div class="form-help">Designated room or hall for mediation hearings.</div>
                                            </div>
                                        </div>

                                        <?php
                                        $secMedDays = [];
                                        $rawSecMedDays = $settings['mediation_day_of_week'] ?? 'Tue';
                                        if (is_string($rawSecMedDays)) {
                                            $dec = json_decode($rawSecMedDays, true);
                                            $secMedDays = is_array($dec) ? $dec : array_filter(array_map('trim', explode(',', $rawSecMedDays)));
                                        }
                                        if (empty($secMedDays)) {
                                            $secMedDays = ['Tue'];
                                        }
                                        $secWeekdays = ['Mon' => 'Monday', 'Tue' => 'Tuesday', 'Wed' => 'Wednesday', 'Thu' => 'Thursday', 'Fri' => 'Friday', 'Sat' => 'Saturday'];
                                        ?>
                                        <div class="form-group" style="margin-top: 14px;">
                                            <label class="form-label">Mediation Days of Week</label>
                                            <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 6px;">
                                                <?php foreach ($secWeekdays as $code => $lbl): $isChecked = in_array($code, $secMedDays, true); ?>
                                                    <label style="display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; background: <?= $isChecked ? '#f0f9ff' : '#f8fafc' ?>; border: 1.5px solid <?= $isChecked ? '#0284c7' : '#cbd5e1' ?>; border-radius: 8px; cursor: pointer; font-size: 0.86rem; font-weight: 600; color: <?= $isChecked ? '#0369a1' : '#334155' ?>;">
                                                        <input type="checkbox" name="mediation_days[]" value="<?= $code ?>" <?= $isChecked ? 'checked' : '' ?> onchange="this.parentElement.style.borderColor = this.checked ? '#0284c7' : '#cbd5e1'; this.parentElement.style.background = this.checked ? '#f0f9ff' : '#f8fafc'; this.parentElement.style.color = this.checked ? '#0369a1' : '#334155';">
                                                        <?= $lbl ?>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php elseif ($isAdmin): ?>
                            <?php if (!$isLuponClerk): ?>
                            <!-- ===================================================================
                                 TAB 1: BARANGAY INFO & SIGNATORIES
                                 =================================================================== -->
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-barangay' ? 'active' : ''; ?>" id="tab-barangay">
                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">LGU Identity &amp; Contact Details</h3>
                                            <p class="settings-card-subtitle">Official local government details printed on KP letterheads, summons, and transmittals.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-3">
                                            <div class="form-group">
                                                <label class="form-label">Barangay Name <span class="required">*</span></label>
                                                <input type="text" name="barangay_name" data-validate="address" minlength="2" class="form-control" maxlength="255" value="<?php echo htmlspecialchars($settings['barangay_name'] ?? 'Barangay Tumana'); ?>" required>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">City / Municipality <span class="required">*</span></label>
                                                <input type="text" name="city_name" data-validate="address" minlength="2" class="form-control" maxlength="255" value="<?php echo htmlspecialchars($settings['city_name'] ?? 'Lungsod ng Marikina'); ?>" required>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Province / Region <span class="required">*</span></label>
                                                <input type="text" name="province_name" data-validate="address" minlength="2" class="form-control" maxlength="255" value="<?php echo htmlspecialchars($settings['province_name'] ?? 'Kalakhang Maynila (NCR)'); ?>" required>
                                            </div>
                                        </div>

                                        <div class="form-group">
                                            <label class="form-label">Barangay Hall Physical Address</label>
                                            <input type="text" name="barangay_hall_address" data-validate="address" maxlength="255" class="form-control" value="<?php echo htmlspecialchars($settings['barangay_hall_address'] ?? ''); ?>">
                                        </div>

                                        <div class="form-grid-2">
                                            <div class="form-group">
                                                <label class="form-label">Telephone / Mobile Hotline</label>
                                                <input type="tel" name="barangay_contact" class="form-control" maxlength="20" data-validate="phone" data-allow-landline="1" value="<?php echo htmlspecialchars($settings['barangay_contact'] ?? ''); ?>">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Official Correspondence Email</label>
                                                <input type="email" name="barangay_email" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($settings['barangay_email'] ?? ''); ?>">
                                            </div>
                                        </div>

                                        <div class="form-grid-3" style="margin-top: 12px;">
                                            <div class="form-group">
                                                <label class="form-label">Barangay Population (LTIA)</label>
                                                <input type="text" name="barangay_population" class="form-control" maxlength="100" value="<?php echo htmlspecialchars($ltiaPopulation); ?>" placeholder="Not configured">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Land Area (LTIA)</label>
                                                <input type="text" name="land_area" class="form-control" maxlength="100" value="<?php echo htmlspecialchars($ltiaLandArea); ?>" placeholder="Not configured">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Barangay IRA (LTIA)</label>
                                                <input type="text" name="barangay_ira" class="form-control" maxlength="100" value="<?php echo htmlspecialchars($ltiaIra); ?>" placeholder="Not configured">
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Key Signatories &amp; Legal Officers</h3>
                                            <p class="settings-card-subtitle">Default officials populated on KP notices, endorsements, and arbitration awards.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-2">
                                            <div class="form-group">
                                                <label class="form-label">Punong Barangay / Lupon Chairman <span class="required">*</span></label>
                                                <input type="text" name="captain_name" data-validate="name" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($settings['captain_name'] ?? 'HON. AKIKO LYNNE CENTENO'); ?>" required>
                                                <div class="form-help">Automatically presides over 1st &amp; 2nd Mediation hearings.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Barangay Secretary</label>
                                                <input type="text" name="barangay_secretary_name" data-validate="name" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($settings['barangay_secretary_name'] ?? 'MARY JANE G. RAMOS'); ?>">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Lupon Secretary</label>
                                                <input type="text" name="lupon_secretary_name" data-validate="name" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($settings['lupon_secretary_name'] ?? 'MA. CRISTINA D. SANTOS'); ?>">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Legal Officer / City Legal Consultant</label>
                                                <input type="text" name="legal_officer_name" data-validate="name" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($settings['legal_officer_name'] ?? 'ATTY. CARLOS M. VALDEZ'); ?>">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">City Mayor (LTIA Form 06)</label>
                                                <input type="text" name="mayor_name" data-validate="name" class="form-control" maxlength="150" value="<?php echo htmlspecialchars($settings['mayor_name'] ?? 'MARJORIE ANN TEODORO'); ?>" placeholder="e.g. MARJORIE ANN TEODORO">
                                            </div>
                                        </div>

                                        <div class="form-group" style="margin-top: 12px;">
                                            <label class="form-label">Default Document Signature Style</label>
                                            <div style="display: flex; gap: 20px; align-items: center; flex-wrap: wrap; margin-top: 6px;">
                                                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.88rem; cursor: pointer;">
                                                    <input type="radio" name="signature_style" value="wet" <?php echo ($settings['signature_style'] ?? 'digital') === 'wet' ? 'checked' : ''; ?>>
                                                    <span><strong>Wet-Signature</strong> (Clean blank line for physical signing)</span>
                                                </label>
                                                <label style="display: flex; align-items: center; gap: 8px; font-size: 0.88rem; cursor: pointer;">
                                                    <input type="radio" name="signature_style" value="digital" <?php echo ($settings['signature_style'] ?? 'digital') === 'digital' ? 'checked' : ''; ?>>
                                                    <span><strong>Digital E-Signature</strong> (Renders Punong Barangay e-signature on Paanyaya &amp; official KP forms)</span>
                                                </label>
                                            </div>
                                        </div>

                                        <div class="form-group" style="margin-top: 16px; padding: 14px 16px; border: 1px solid #e2e8f0; border-radius: 10px; background: #f8fafc;">
                                            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; margin-bottom: 10px;">
                                                <div>
                                                    <label class="form-label" style="margin-bottom: 2px;">Punong Barangay E-Signature</label>
                                                    <div class="form-help" style="margin-top: 0;">Displayed above the Punong Barangay signatory line on Paanyaya notices (before dispatch) and official KP forms when <strong>Digital E-Signature</strong> is selected.</div>
                                                </div>
                                            </div>

                                            <div style="display: flex; gap: 16px; align-items: center; flex-wrap: wrap;">
                                                <div style="background: #ffffff; border: 1px dashed #cbd5e1; border-radius: 8px; padding: 10px 18px; min-width: 240px; text-align: center;">
                                                    <img id="captainESigPreview" src="<?php echo htmlspecialchars(Setting::resolveESignatureUrl($settings)); ?>" alt="Punong Barangay E-Signature" style="max-height: 64px; max-width: 210px; object-fit: contain; display: block; margin: 0 auto 4px auto;">
                                                    <div style="border-top: 1px solid #334155; padding-top: 3px; font-size: 0.72rem; font-weight: 700; color: #1e293b; text-transform: uppercase;">
                                                        <?php echo htmlspecialchars($settings['captain_name'] ?? 'HON. AKIKO LYNNE CENTENO'); ?>
                                                    </div>
                                                    <div style="font-size: 0.68rem; color: #64748b;">Punong Barangay / Lupon Chairman</div>
                                                </div>

                                                <div style="display: flex; flex-direction: column; gap: 8px; flex: 1; min-width: 220px;">
                                                    <input type="file" id="inputCaptainESig" accept="image/png,image/jpeg,image/webp" style="display: none;" onchange="handleESignatureUpload(this)">
                                                    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                                        <button type="button" class="btn-secondary btn-sm" onclick="toggleESigDrawPad()">
                                                            Draw E-Signature
                                                        </button>
                                                        <button type="button" class="btn-secondary btn-sm" onclick="document.getElementById('inputCaptainESig').click()">
                                                            Upload Image (PNG/JPG)
                                                        </button>
                                                        <button type="button" class="btn-secondary btn-sm" onclick="resetESignature()" title="Restore built-in test e-signature">
                                                            Reset to Test Default
                                                        </button>
                                                    </div>
                                                    <div id="captainESigStatus" style="font-size: 0.78rem; color: #64748b;">Recommended: Transparent PNG or draw directly using the signature pad.</div>
                                                </div>
                                            </div>

                                            <div id="esigDrawPadWrapper" style="display: none; margin-top: 14px; padding-top: 12px; border-top: 1px solid #e2e8f0;">
                                                <div style="font-size: 0.8rem; font-weight: 600; color: #334155; margin-bottom: 6px;">Draw E-Signature Below (Mouse or Touch):</div>
                                                <canvas id="esigDrawCanvas" width="460" height="140" style="background: #ffffff; border: 1.5px solid #94a3b8; border-radius: 8px; cursor: crosshair; touch-action: none; max-width: 100%; display: block;"></canvas>
                                                <div style="display: flex; gap: 8px; margin-top: 8px; flex-wrap: wrap;">
                                                    <button type="button" class="btn-primary btn-sm" onclick="saveDrawnESignature()">Save Drawn E-Signature</button>
                                                    <button type="button" class="btn-secondary btn-sm" onclick="clearESigCanvas()">Clear Pad</button>
                                                    <button type="button" class="btn-secondary btn-sm" onclick="toggleESigDrawPad(false)">Cancel</button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Official Government Seals &amp; Insignia</h3>
                                            <p class="settings-card-subtitle">Upload high-resolution transparent PNG seals embedded in Dompdf forms and preview modals.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="seal-uploader-grid">
                                            <div class="seal-upload-box">
                                                <img id="barangaySealPreview" class="seal-preview-img" src="<?php echo htmlspecialchars(Setting::resolveSealUrl('barangay', $settings)); ?>" alt="Barangay Seal">
                                                <div class="seal-upload-title">Barangay Tumana Seal</div>
                                                <div class="seal-upload-desc">Recommended: 300x300 PNG with transparent background.</div>
                                                <input type="file" id="inputBarangaySeal" accept="image/png,image/jpeg,image/webp" style="display:none;" onchange="handleSealUpload('barangay', this)">
                                                <div style="display:flex; gap:8px; justify-content:center; flex-wrap:wrap;">
                                                    <button type="button" class="btn-secondary btn-sm" onclick="document.getElementById('inputBarangaySeal').click()">
                                                        Upload Barangay Seal
                                                    </button>
                                                    <button type="button" class="btn-secondary btn-sm" onclick="resetSeal('barangay')" title="Restore built-in Barangay Tumana seal">
                                                        Reset Default
                                                    </button>
                                                </div>
                                                <div id="barangaySealStatus" style="font-size:0.75rem; color:#64748b; margin-top:6px;"></div>
                                            </div>

                                            <div class="seal-upload-box">
                                                <img id="citySealPreview" class="seal-preview-img" src="<?php echo htmlspecialchars(Setting::resolveSealUrl('city', $settings)); ?>" alt="City Seal">
                                                <div class="seal-upload-title">Marikina City Seal</div>
                                                <div class="seal-upload-desc">Recommended: 300x300 PNG with transparent background.</div>
                                                <input type="file" id="inputCitySeal" accept="image/png,image/jpeg,image/webp" style="display:none;" onchange="handleSealUpload('city', this)">
                                                <div style="display:flex; gap:8px; justify-content:center; flex-wrap:wrap;">
                                                    <button type="button" class="btn-secondary btn-sm" onclick="document.getElementById('inputCitySeal').click()">
                                                        Upload City Seal
                                                    </button>
                                                    <button type="button" class="btn-secondary btn-sm" onclick="resetSeal('city')" title="Restore built-in Marikina City seal">
                                                        Reset Default
                                                    </button>
                                                </div>
                                                <div id="citySealStatus" style="font-size:0.75rem; color:#64748b; margin-top:6px;"></div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <?php endif; ?>

                            <!-- ===================================================================
                                 TAB 2: KP RULES & HEARING LOGISTICS
                                 =================================================================== -->
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-logistics' ? 'active' : ''; ?>" id="tab-logistics">
                                <?php if ($isLuponClerk): ?>
                                    <?php
                                        $clerkVenue = trim((string) ($settings['default_hearing_venue'] ?? ''));
                                        if ($clerkVenue === '') {
                                            $clerkVenue = 'Barangay Tumana Session Hall';
                                        }
                                        $clerkDuration = (int) ($settings['paanyaya_default_duration_min'] ?? 30);
                                        if (!in_array($clerkDuration, [15, 30, 45, 60], true)) {
                                            $clerkDuration = 30;
                                        }
                                    ?>
                                    <div class="settings-card">
                                        <div class="settings-card-header">
                                            <div>
                                                <h3 class="settings-card-title">KP Rules &amp; Logistics</h3>
                                                <p class="settings-card-subtitle">Default session venue and dialogue duration for Paanyaya &amp; hearings.</p>
                                            </div>
                                        </div>
                                        <div class="settings-card-body">
                                            <div class="form-grid-2">
                                                <div class="form-group">
                                                    <label class="form-label" for="clerkDefaultVenue">Default Paanyaya Venue</label>
                                                    <input type="text" id="clerkDefaultVenue" name="default_hearing_venue" class="form-control" maxlength="255" value="<?php echo htmlspecialchars($clerkVenue, ENT_QUOTES, 'UTF-8'); ?>" required>
                                                </div>
                                                <div class="form-group">
                                                    <label class="form-label" for="clerkDialogueDuration">Dialogue Duration</label>
                                                    <select id="clerkDialogueDuration" name="paanyaya_default_duration_min" class="form-control">
                                                        <option value="15" <?php echo $clerkDuration === 15 ? 'selected' : ''; ?>>15 minutes</option>
                                                        <option value="30" <?php echo $clerkDuration === 30 ? 'selected' : ''; ?>>30 minutes</option>
                                                        <option value="45" <?php echo $clerkDuration === 45 ? 'selected' : ''; ?>>45 minutes</option>
                                                        <option value="60" <?php echo $clerkDuration === 60 ? 'selected' : ''; ?>>60 minutes</option>
                                                    </select>
                                                </div>
                                            </div>
                                            <div style="display: flex; justify-content: flex-end; margin-top: 16px;">
                                                <button type="button" class="btn-primary btn-sm" id="btnSaveKpSettings" onclick="saveAllSettings()">
                                                    Save KP Settings
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                <?php else: ?>
                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Katarungang Pambarangay Statutory Caps (RA 7160)</h3>
                                            <p class="settings-card-subtitle">Mandatory legal session limits and policy thresholds enforced by AGAP automated engines.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-3">
                                            <div class="form-group">
                                                <label class="form-label">Max Mediation Hearings <span class="required">*</span></label>
                                                <input type="number" name="mediation_max_sessions" class="form-control" value="<?php echo htmlspecialchars(min(2, max(1, (int) ($settings['mediation_max_sessions'] ?? 2)))); ?>" min="1" max="2" required>
                                                <div class="form-help">Barangay Tumana Policy Cap: strictly 2 sessions.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Max Conciliation Sessions <span class="required">*</span></label>
                                                <input type="number" name="conciliation_max_sessions" class="form-control" value="<?php echo htmlspecialchars($settings['conciliation_max_sessions'] ?? '3'); ?>" min="1" max="5" required>
                                                <div class="form-help">RA 7160 statutory maximum (3 sessions).</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Max Summon Attempts <span class="required">*</span></label>
                                                <input type="number" name="summons_max_attempts" class="form-control" value="<?php echo htmlspecialchars($settings['summons_max_attempts'] ?? $settings['paanyaya_max_attempts'] ?? '6'); ?>" min="1" max="6" required>
                                                <div class="form-help">Standard cap for summons and officer's return delivery attempts before CFA eligibility or process halting (Default: 6 attempts, min: 1, max: 6).</div>
                                            </div>
                                        </div>

                                        <div class="form-grid-3" style="margin-top: 14px;">
                                            <div class="form-group">
                                                <label class="form-label">Daily Barangay Capacity</label>
                                                <input type="number" name="daily_hearing_capacity" class="form-control" value="<?php echo htmlspecialchars($settings['daily_hearing_capacity'] ?? '8'); ?>" min="1" max="20">
                                                <div class="form-help">Total hearings across all rooms.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Officer Daily Capacity</label>
                                                <input type="number" name="officer_daily_hearing_capacity" class="form-control" value="<?php echo htmlspecialchars($settings['officer_daily_hearing_capacity'] ?? '6'); ?>" min="1" max="10">
                                                <div class="form-help">Max hearings per presiding officer.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Party Reschedule Limit</label>
                                                <input type="number" name="party_reschedule_limit" class="form-control" value="<?php echo htmlspecialchars($settings['party_reschedule_limit'] ?? '2'); ?>" min="1" max="5">
                                                <div class="form-help">Allowed reschedules before escalation.</div>
                                            </div>
                                        </div>

                                        <div class="form-grid-3" style="margin-top: 14px;">
                                            <div class="form-group">
                                                <label class="form-label">Max Paanyaya Invitations</label>
                                                <input type="number" name="paanyaya_max_attempts" class="form-control" value="<?php echo htmlspecialchars($settings['paanyaya_max_attempts'] ?? '2'); ?>" min="1" max="2">
                                                <div class="form-help">Pre-filing Paanyaya limit prior to formal KP Form No. 7 filing (Default: 2).</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">KP Form No. 7 Filing Fee (PHP)</label>
                                                <input type="number" step="0.01" name="formal_kp_filing_fee_amount" class="form-control" value="<?php echo htmlspecialchars($settings['formal_kp_filing_fee_amount'] ?? '100.00'); ?>" min="0" max="100000">
                                                <div class="form-help">Official Barangay Tumana filing fee for formal KP docketing.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Strict Filing Fee Gate</label>
                                                <select name="require_filing_fee_before_docket" class="form-control">
                                                    <option value="0" <?php echo (($settings['require_filing_fee_before_docket'] ?? '0') !== '1') ? 'selected' : ''; ?>>UI Prompted (Flexible API)</option>
                                                    <option value="1" <?php echo (($settings['require_filing_fee_before_docket'] ?? '0') === '1') ? 'selected' : ''; ?>>Strictly Required Before Docketing</option>
                                                </select>
                                                <div class="form-help">Require OR Number or Indigency exemption on all docketing endpoints.</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Session Durations &amp; Office Hours</h3>
                                            <p class="settings-card-subtitle">Standard durations consumed by schedule conflict validators and calendar managers.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-2">
                                            <div class="form-group">
                                                <label class="form-label">Mediation Duration (Default / Max)</label>
                                                <div style="display: flex; gap: 8px;">
                                                    <input type="number" name="mediation_default_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_default_duration_min'] ?? '45'); ?>" placeholder="Default min">
                                                    <input type="number" name="mediation_max_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_max_duration_min'] ?? '60'); ?>" placeholder="Max min">
                                                </div>
                                                <div class="form-help">Minutes allocated per Punong Barangay session.</div>
                                            </div>

                                            <div class="form-group">
                                                <label class="form-label">Conciliation Duration (Default / Max)</label>
                                                <div style="display: flex; gap: 8px;">
                                                    <input type="number" name="conciliation_default_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['conciliation_default_duration_min'] ?? '60'); ?>" placeholder="Default min">
                                                    <input type="number" name="conciliation_max_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['conciliation_max_duration_min'] ?? '90'); ?>" placeholder="Max min">
                                                </div>
                                                <div class="form-help">Minutes allocated per Pangkat conciliation session.</div>
                                            </div>
                                        </div>

                                        <div class="form-grid-2" style="margin-top: 14px;">
                                            <div class="form-group">
                                                <label class="form-label">Barangay Working Hours Start</label>
                                                <input type="time" name="working_hours_start" class="form-control" value="<?php echo htmlspecialchars($settings['working_hours_start'] ?? '08:00'); ?>">
                                                <div class="form-help">Opening time of Barangay Lupon office.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Barangay Working Hours End</label>
                                                <input type="time" name="working_hours_end" class="form-control" value="<?php echo htmlspecialchars($settings['working_hours_end'] ?? '17:00'); ?>">
                                                <div class="form-help">Closing time of Barangay Lupon office.</div>
                                            </div>
                                        </div>

                                        <div class="form-grid-2" style="margin-top: 14px;">
                                            <div class="form-group">
                                                <label class="form-label">Mediation Session Window (Start / End)</label>
                                                <div style="display: flex; gap: 8px;">
                                                    <input type="time" name="mediation_hours_start" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_hours_start'] ?? '13:00'); ?>">
                                                    <input type="time" name="mediation_hours_end" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_hours_end'] ?? '16:30'); ?>">
                                                </div>
                                                <div class="form-help">Operating hours window for Punong Barangay formal mediation docket calls (Default: 1:00 PM - 4:30 PM).</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Mediation Hearing Venue</label>
                                                <input type="text" name="mediation_venue" class="form-control" value="<?php echo htmlspecialchars($settings['mediation_venue'] ?? 'Lupon Court Room'); ?>">
                                                <div class="form-help">Designated room or hall for mediation hearings (Default: Lupon Court Room).</div>
                                            </div>
                                        </div>

                                        <?php
                                        $currentMedDays = [];
                                        $rawMedDays = $settings['mediation_day_of_week'] ?? 'Tue';
                                        if (is_string($rawMedDays)) {
                                            $decoded = json_decode($rawMedDays, true);
                                            if (is_array($decoded)) {
                                                $currentMedDays = $decoded;
                                            } else {
                                                $currentMedDays = array_filter(array_map('trim', explode(',', $rawMedDays)));
                                            }
                                        } elseif (is_array($rawMedDays)) {
                                            $currentMedDays = $rawMedDays;
                                        }
                                        if (empty($currentMedDays)) {
                                            $currentMedDays = ['Tue'];
                                        }
                                        $weekdaysList = [
                                            'Mon' => 'Monday',
                                            'Tue' => 'Tuesday',
                                            'Wed' => 'Wednesday',
                                            'Thu' => 'Thursday',
                                            'Fri' => 'Friday',
                                            'Sat' => 'Saturday'
                                        ];
                                        ?>
                                        <div class="form-group" style="margin-top: 14px;">
                                            <label class="form-label" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap;">
                                                <span>Mediation Days of Week (Select one or multiple days) <span class="required">*</span></span>
                                                <span style="font-size: 0.74rem; font-weight: normal; color: #64748b;">Punong Barangay Formal Mediation</span>
                                            </label>
                                            <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 6px;">
                                                <?php foreach ($weekdaysList as $code => $lbl): 
                                                    $isChecked = in_array($code, $currentMedDays, true);
                                                ?>
                                                    <label style="display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; background: <?= $isChecked ? '#f0f9ff' : '#f8fafc' ?>; border: 1.5px solid <?= $isChecked ? '#0284c7' : '#cbd5e1' ?>; border-radius: 8px; cursor: pointer; font-size: 0.86rem; font-weight: 600; color: <?= $isChecked ? '#0369a1' : '#334155' ?>; transition: all 0.15s ease;">
                                                        <input type="checkbox" name="mediation_days[]" value="<?= $code ?>" <?= $isChecked ? 'checked' : '' ?> onchange="this.parentElement.style.borderColor = this.checked ? '#0284c7' : '#cbd5e1'; this.parentElement.style.background = this.checked ? '#f0f9ff' : '#f8fafc'; this.parentElement.style.color = this.checked ? '#0369a1' : '#334155';">
                                                        <?= $lbl ?> <?= $code === 'Tue' ? '<small style="color: #64748b; font-size: 0.75rem;">(Tumana Rule)</small>' : '' ?>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <div class="form-help">Designated days for Punong Barangay formal mediation hearings. You can select multiple days. Conciliation sessions will be scheduled on the remaining non-mediation weekdays.</div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Marikina City &amp; National Holiday Catalog</h3>
                                            <p class="settings-card-subtitle">Non-working days excluded automatically by MediationDeadlineService from statutory SLA calculations.</p>
                                        </div>
                                        <div>
                                            <button type="button" class="btn-primary btn-sm" onclick="openAddHolidayModal()">+ Add Holiday</button>
                                        </div>
                                    </div>
                                    <div class="settings-card-body" style="padding: 0;">
                                        <div class="settings-table-wrapper" style="border: none; border-radius: 0;">
                                            <table class="settings-table">
                                                <thead>
                                                    <tr>
                                                        <th>Date (YYYY-MM-DD)</th>
                                                        <th>Holiday / Observance Name</th>
                                                        <th>Classification</th>
                                                        <th style="text-align: right;">Action</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="holidaysTableTbody">
                                                    <!-- Rendered via JS -->
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                                <?php endif; ?>
                            </div>

                            <?php if (!$isLuponClerk): ?>
                            <!-- ===================================================================
                                 TAB 3: DISPUTE CATEGORIES & GEOGRAPHIC SCREENING
                                 =================================================================== -->
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-categories' ? 'active' : ''; ?>" id="tab-categories">
                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Dispute Categories &amp; LTIA Tracking Codes</h3>
                                            <p class="settings-card-subtitle">Master classification catalog compliant with DILG LTIA reporting standards.</p>
                                        </div>
                                        <div>
                                            <button type="button" class="btn-primary btn-sm" onclick="openCategoryModal()">+ Add New Category</button>
                                        </div>
                                    </div>
                                    <div class="settings-card-body" style="padding: 0;">
                                        <div class="settings-table-wrapper" style="border: none; border-radius: 0;">
                                            <table class="settings-table">
                                                <thead>
                                                    <tr>
                                                        <th>ID</th>
                                                        <th>Category Name (English)</th>
                                                        <th>Tagalog Translation</th>
                                                        <th>LTIA Code</th>
                                                        <th>Status</th>
                                                        <th>Linked Cases</th>
                                                        <th style="text-align: right;">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="categoriesTableTbody">
                                                    <?php foreach ($categories as $c): ?>
                                                        <tr>
                                                            <td style="font-weight: 700; color: #64748b;">#<?php echo $c['category_id']; ?></td>
                                                            <td><strong><?php echo htmlspecialchars($c['category_name']); ?></strong></td>
                                                            <td style="color: #047857;"><?php echo htmlspecialchars($c['tagalog_name'] ?? '—'); ?></td>
                                                            <td><span class="badge-ltia"><?php echo htmlspecialchars($c['ltia_code'] ?? 'N/A'); ?></span></td>
                                                            <td>
                                                                <span class="<?php echo (int)$c['is_active'] === 1 ? 'badge-active' : 'badge-inactive'; ?>">
                                                                    <?php echo (int)$c['is_active'] === 1 ? 'Active' : 'Inactive'; ?>
                                                                </span>
                                                            </td>
                                                            <td><?php echo (int)($c['complaint_count'] ?? 0); ?></td>
                                                            <td class="category-actions-cell">
                                                                <div class="category-row-actions">
                                                                    <button type="button" class="btn-secondary btn-sm" onclick='openCategoryModal(<?php echo json_encode($c, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>)'>Edit</button>
                                                                    <button type="button" class="btn-danger btn-sm" onclick='deleteCategory(<?php echo $c['category_id']; ?>, "<?php echo addslashes($c['category_name']); ?>")'>Delete</button>
                                                                </div>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Statutory KP Jurisdiction Thresholds (RA 7160 Sec. 408)</h3>
                                            <p class="settings-card-subtitle">Offenses with penalties exceeding these thresholds require automatic court referral advisories.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-2">
                                            <div class="form-group">
                                                <label class="form-label">Max Imprisonment Threshold (Years)</label>
                                                <input type="number" name="jurisdiction_max_imprisonment_years" class="form-control" value="<?php echo htmlspecialchars($settings['jurisdiction_max_imprisonment_years'] ?? '1'); ?>" min="1" max="10" oninput="const el=document.getElementById('jurMaxYrsText');if(el)el.textContent=this.value||'1';">
                                                <div class="form-help">Cases with penalties exceeding <span id="jurMaxYrsText"><?php echo (int)($settings['jurisdiction_max_imprisonment_years'] ?? 1); ?></span> year(s) imprisonment are barred from KP.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Max Statutory Fine Threshold (PHP)</label>
                                                <input type="number" name="jurisdiction_max_fine" class="form-control" value="<?php echo htmlspecialchars($settings['jurisdiction_max_fine'] ?? '5000'); ?>" min="500" max="50000" step="500" oninput="const el=document.getElementById('jurMaxFineText');if(el)el.textContent=Number(this.value||5000).toLocaleString();">
                                                <div class="form-help">Cases with statutory fines exceeding ₱<span id="jurMaxFineText"><?php echo number_format((float)($settings['jurisdiction_max_fine'] ?? 5000)); ?></span> are barred from KP.</div>
                                            </div>
                                        </div>

                                        <label class="switch-label" style="margin-top: 14px;">
                                            <div class="switch-info">
                                                <span class="switch-title">Automatic Legal Advisory Notice</span>
                                                <span class="switch-desc">Display an automated notice in complaint intake when entered facts indicate offense is beyond KP jurisdiction.</span>
                                            </div>
                                            <div class="switch">
                                                <input type="checkbox" name="jurisdiction_auto_referral_notice" value="1" <?php echo ($settings['jurisdiction_auto_referral_notice'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                                <span class="slider"></span>
                                            </div>
                                        </label>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Geographic Screening &amp; Leaflet Map Defaults</h3>
                                            <p class="settings-card-subtitle">Default center point and zoom for Leaflet incident pin placement in Barangay Tumana.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-3">
                                            <div class="form-group">
                                                <label class="form-label">Default Center Latitude</label>
                                                <input type="text" id="inputMapLat" name="default_map_latitude" class="form-control" value="<?php echo htmlspecialchars($settings['default_map_latitude'] ?? '14.6644'); ?>">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Default Center Longitude</label>
                                                <input type="text" id="inputMapLng" name="default_map_longitude" class="form-control" value="<?php echo htmlspecialchars($settings['default_map_longitude'] ?? '121.0967'); ?>">
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Default Zoom Level</label>
                                                <input type="number" id="inputMapZoom" name="default_map_zoom" class="form-control" value="<?php echo htmlspecialchars($settings['default_map_zoom'] ?? '15'); ?>" min="10" max="19">
                                            </div>
                                        </div>

                                        <div style="margin-top: 14px;">
                                            <label class="form-label">Interactive Mini-Map Picker</label>
                                            <div id="settingsMiniMap" style="height: 250px; border-radius: 8px; border: 1px solid #cbd5e1;"></div>
                                            <div class="form-help">Drag the marker above to test or update the default map location coordinates.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- ===================================================================
                                 TAB 4: AI & EXTERNAL SERVICES
                                 =================================================================== -->
                            <?php if ($canManageSensitiveSettings): ?>
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-external' ? 'active' : ''; ?>" id="tab-external">
                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Google Gemini AI Configuration</h3>
                                            <p class="settings-card-subtitle">Powers automated Salaysay legal refinement, voice transcription, and case briefs.</p>
                                        </div>
                                        <div>
                                            <button type="button" class="btn-secondary btn-sm" id="btnTestGemini" onclick="testGeminiApiConnection()">
                                                Test Connection
                                            </button>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-2">
                                            <div class="form-group">
                                                <label class="form-label">Gemini API Key</label>
                                                <input type="password" id="inputGeminiApiKey" name="gemini_api_key" class="form-control" value="<?php echo htmlspecialchars($settings['gemini_api_key_masked'] ?? ''); ?>" placeholder="Enter API Key to update">
                                                <div class="form-help">
                                                    <?php if (!empty($settings['gemini_api_key_masked'])): ?>
                                                        <span style="color:#16a34a; font-weight:600;">Active</span> (<?php echo ($settings['gemini_api_key_source'] ?? '') === 'env' ? 'Configured via .env' : 'Configured in System Settings'; ?>). Google Cloud Console / AI Studio Gemini API Key.
                                                    <?php else: ?>
                                                        Google Cloud Console / AI Studio Gemini API Key. Get a free API key at <a href="https://aistudio.google.com/app/apikey" target="_blank" rel="noopener" style="color:#2563eb; text-decoration:underline; font-weight:600;">Google AI Studio</a>.
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Gemini Model Identifier</label>
                                                <select name="gemini_model" class="form-control">
                                                    <option value="gemini-3.5-flash" <?php echo ($settings['gemini_model'] ?? 'gemini-3.5-flash') === 'gemini-3.5-flash' ? 'selected' : ''; ?>>Gemini 3.5 Flash (Recommended)</option>
                                                    <option value="gemini-3.8-flash" <?php echo ($settings['gemini_model'] ?? '') === 'gemini-3.8-flash' ? 'selected' : ''; ?>>Gemini 3.8 Flash</option>
                                                    <option value="gemini-3.5-flash-lite" <?php echo ($settings['gemini_model'] ?? '') === 'gemini-3.5-flash-lite' ? 'selected' : ''; ?>>Gemini 3.5 Flash-Lite (Lower cost)</option>
                                                    <option value="gemini-2.5-flash" <?php echo ($settings['gemini_model'] ?? '') === 'gemini-2.5-flash' ? 'selected' : ''; ?>>Gemini 2.5 Flash</option>
                                                    <option value="gemini-2.5-flash-lite" <?php echo ($settings['gemini_model'] ?? '') === 'gemini-2.5-flash-lite' ? 'selected' : ''; ?>>Gemini 2.5 Flash-Lite</option>
                                                    <option value="gemini-2.5-pro" <?php echo ($settings['gemini_model'] ?? '') === 'gemini-2.5-pro' ? 'selected' : ''; ?>>Gemini 2.5 Pro (Deep Analysis)</option>
                                                </select>
                                            </div>
                                        </div>

                                        <div id="geminiTestResultChip" style="display: none; padding: 8px 14px; border-radius: 6px; font-size: 0.82rem; margin-bottom: 16px;"></div>

                                        <label class="switch-label">
                                            <div class="switch-info">
                                                <span class="switch-title">AI Salaysay Narrative Assistant</span>
                                                <span class="switch-desc">Allows Lupon intake clerks to polish raw citizen narratives into chronologically structured legal complaint facts.</span>
                                            </div>
                                            <div class="switch">
                                                <input type="checkbox" name="ai_narrative_refinement_enabled" value="1" <?php echo ($settings['ai_narrative_refinement_enabled'] ?? '1') === '1' ? 'checked' : ''; ?>>
                                                <span class="slider"></span>
                                            </div>
                                        </label>

                                        <div class="form-grid-2" style="margin-top: 14px;">
                                            <div class="form-group">
                                                <label class="form-label">Rate Limit per Minute</label>
                                                <input type="number" name="ai_rate_limit_per_minute" class="form-control" value="<?php echo htmlspecialchars($settings['ai_rate_limit_per_minute'] ?? '15'); ?>" min="5" max="60">
                                                <div class="form-help">Maximum AI requests per minute (5–60) to prevent quota exhaustion.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Max Voice Recording Duration (Seconds)</label>
                                                <input type="number" name="ai_transcription_max_duration_sec" class="form-control" value="<?php echo htmlspecialchars($settings['ai_transcription_max_duration_sec'] ?? '120'); ?>" min="30" max="180">
                                                <div class="form-help">Maximum audio clip length per dictation (30–180s; default 120s / 2 minutes).</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Max Transcript &amp; Narrative Characters</label>
                                                <input type="number" name="ai_transcription_max_chars" class="form-control" value="<?php echo htmlspecialchars($settings['ai_transcription_max_chars'] ?? '15000'); ?>" min="1000" max="15000">
                                                <div class="form-help">Strict character cap enforced on transcribed text and complaint narratives (1,000–15,000).</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Estimated Tokens per Minute of Speech</label>
                                                <input type="number" name="ai_transcription_tokens_per_minute" class="form-control" value="<?php echo htmlspecialchars($settings['ai_transcription_tokens_per_minute'] ?? '1920'); ?>" min="500" max="10000">
                                                <div class="form-help">Baseline audio token rate used for capacity &amp; cost estimation (Gemini default: 1,920/min).</div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card" style="margin-top: 18px;">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">AI Voice Transcription Usage &amp; Capacity Monitor</h3>
                                            <p class="settings-card-subtitle">Tracks audio duration, estimated token consumption per minute of speech, character output, and request outcomes.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <?php
                                        $mTotal = (int) ($aiTranscriptionMetrics['total_requests'] ?? 0);
                                        $m24h = (int) ($aiTranscriptionMetrics['requests_last_24h'] ?? 0);
                                        $mSuccess = (int) ($aiTranscriptionMetrics['success_count'] ?? 0);
                                        $mRejected = (int) ($aiTranscriptionMetrics['rejected_count'] ?? 0);
                                        $mFailed = (int) ($aiTranscriptionMetrics['failed_count'] ?? 0);
                                        $mAudioMin = (float) ($aiTranscriptionMetrics['total_audio_minutes'] ?? 0);
                                        $mAudioSec = (float) ($aiTranscriptionMetrics['total_audio_duration_sec'] ?? 0);
                                        $mEstTokens = (int) ($aiTranscriptionMetrics['total_estimated_tokens'] ?? 0);
                                        $mRepTokens = (int) ($aiTranscriptionMetrics['total_reported_tokens'] ?? 0);
                                        $mAvgTpm = (int) ($aiTranscriptionMetrics['avg_tokens_per_minute'] ?? 0);
                                        $mChars = (int) ($aiTranscriptionMetrics['total_transcript_chars'] ?? 0);
                                        $mRecent = is_array($aiTranscriptionMetrics['recent_logs'] ?? null) ? $aiTranscriptionMetrics['recent_logs'] : [];
                                        ?>
                                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin-bottom: 16px;">
                                            <div style="padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc;">
                                                <div style="font-size: 0.74rem; color: #64748b; font-weight: 600; text-transform: uppercase;">Requests (24h / Total)</div>
                                                <div style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-top: 4px;"><?php echo number_format($m24h); ?> <span style="font-size: 0.85rem; font-weight: 500; color: #64748b;">/ <?php echo number_format($mTotal); ?></span></div>
                                                <div style="font-size: 0.75rem; color: #475569; margin-top: 2px;"><?php echo number_format($mSuccess); ?> ok &bull; <?php echo number_format($mRejected); ?> rejected &bull; <?php echo number_format($mFailed); ?> failed</div>
                                            </div>
                                            <div style="padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc;">
                                                <div style="font-size: 0.74rem; color: #64748b; font-weight: 600; text-transform: uppercase;">Audio Processed</div>
                                                <div style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-top: 4px;"><?php echo number_format($mAudioMin, 2); ?> min</div>
                                                <div style="font-size: 0.75rem; color: #475569; margin-top: 2px;"><?php echo number_format($mAudioSec, 1); ?> total seconds</div>
                                            </div>
                                            <div style="padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc;">
                                                <div style="font-size: 0.74rem; color: #64748b; font-weight: 600; text-transform: uppercase;">Tokens (Reported / Est.)</div>
                                                <div style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-top: 4px;"><?php echo number_format($mRepTokens); ?></div>
                                                <div style="font-size: 0.75rem; color: #475569; margin-top: 2px;">Est. audio: <?php echo number_format($mEstTokens); ?> &bull; Avg: <?php echo number_format($mAvgTpm); ?>/min</div>
                                            </div>
                                            <div style="padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 8px; background: #f8fafc;">
                                                <div style="font-size: 0.74rem; color: #64748b; font-weight: 600; text-transform: uppercase;">Transcribed Output</div>
                                                <div style="font-size: 1.25rem; font-weight: 700; color: #0f172a; margin-top: 4px;"><?php echo number_format($mChars); ?></div>
                                                <div style="font-size: 0.75rem; color: #475569; margin-top: 2px;">Total characters generated</div>
                                            </div>
                                        </div>

                                        <?php if (!empty($mRecent)): ?>
                                        <div style="overflow-x: auto;">
                                            <table style="width: 100%; border-collapse: collapse; font-size: 0.8rem;">
                                                <thead>
                                                    <tr style="border-bottom: 1px solid #cbd5e1; text-align: left; color: #475569;">
                                                        <th style="padding: 6px 8px;">Time</th>
                                                        <th style="padding: 6px 8px;">Status</th>
                                                        <th style="padding: 6px 8px;">Duration</th>
                                                        <th style="padding: 6px 8px;">Tokens (Est./Total)</th>
                                                        <th style="padding: 6px 8px;">Chars</th>
                                                        <th style="padding: 6px 8px;">Model</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($mRecent as $logRow): ?>
                                                    <tr style="border-bottom: 1px solid #f1f5f9;">
                                                        <td style="padding: 6px 8px; white-space: nowrap; color: #334155;"><?php echo htmlspecialchars((string) ($logRow['created_at'] ?? '')); ?></td>
                                                        <td style="padding: 6px 8px;">
                                                            <span style="font-weight: 600; color: <?php echo ($logRow['status'] ?? '') === 'success' ? '#15803d' : (($logRow['status'] ?? '') === 'failed' ? '#b91c1c' : '#b45309'); ?>;">
                                                                <?php echo htmlspecialchars((string) ($logRow['status'] ?? '')); ?>
                                                            </span>
                                                            <?php if (!empty($logRow['error_code'])): ?>
                                                                <small style="color: #64748b;">(<?php echo htmlspecialchars((string) $logRow['error_code']); ?>)</small>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td style="padding: 6px 8px;"><?php echo number_format((float) ($logRow['audio_duration_sec'] ?? 0), 1); ?>s</td>
                                                        <td style="padding: 6px 8px;"><?php echo number_format((int) ($logRow['estimated_audio_tokens'] ?? 0)); ?> / <?php echo $logRow['total_tokens'] !== null ? number_format((int) $logRow['total_tokens']) : '—'; ?></td>
                                                        <td style="padding: 6px 8px;"><?php echo number_format((int) ($logRow['transcript_char_count'] ?? 0)); ?></td>
                                                        <td style="padding: 6px 8px; color: #475569;"><?php echo htmlspecialchars((string) ($logRow['model_used'] ?? '—')); ?></td>
                                                    </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                        <?php else: ?>
                                        <p style="font-size: 0.82rem; color: #64748b; margin: 0;">No AI transcription requests have been logged yet.</p>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php endif; ?>

                            <!-- ===================================================================
                                 TAB 5: SECURITY, BACKUPS & MAINTENANCE
                                 =================================================================== -->
                            <?php if ($canManageSensitiveSettings): ?>
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-security' ? 'active' : ''; ?>" id="tab-security">
                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Session &amp; Access Security</h3>
                                            <p class="settings-card-subtitle">Password policy, brute-force lockout, and idle session auto-timeout.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="form-grid-2">
                                            <div class="form-group">
                                                <label class="form-label">Session Inactivity Timeout (Minutes)</label>
                                                <input type="number" name="session_inactivity_timeout_min" class="form-control" value="<?php echo htmlspecialchars($settings['session_inactivity_timeout_min'] ?? '15'); ?>" min="5" max="240">
                                                <div class="form-help">Auto-logout inactive sessions to protect sensitive resident records.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Password Rotation (Days)</label>
                                                <input type="number" name="password_expiration_days" class="form-control" value="<?php echo htmlspecialchars($settings['password_expiration_days'] ?? '0'); ?>" min="0" max="365">
                                                <div class="form-help">Set to 0 to disable mandatory password rotation.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Max Failed Login Attempts</label>
                                                <input type="number" name="max_failed_login_attempts" class="form-control" value="<?php echo htmlspecialchars($settings['max_failed_login_attempts'] ?? '5'); ?>" min="3" max="10">
                                                <div class="form-help">Triggers temporary account lockout.</div>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label">Lockout Duration (Minutes)</label>
                                                <input type="number" name="lockout_duration_min" class="form-control" value="<?php echo htmlspecialchars($settings['lockout_duration_min'] ?? '15'); ?>" min="5" max="120">
                                            </div>
                                        </div>
                                        <div style="margin-top: 14px; padding: 12px 14px; border-radius: 8px; border: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                                            <span style="font-size: 0.8rem; color: #475569;">Resident anti-spam review queues and system audit trail logs are managed directly from their dedicated consoles.</span>
                                            <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                                <a href="../users/resident-antispam.php" class="btn-secondary btn-sm">Resident Anti-Spam Control</a>
                                                <a href="../reports/audit-trail.php" class="btn-secondary btn-sm">System Audit Trail</a>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">1-Click Database Backup &amp; Storage Monitor</h3>
                                            <p class="settings-card-subtitle">Download an immediate SQL database snapshot and inspect active storage volume metrics.</p>
                                        </div>
                                        <div>
                                            <a href="../../../backend/api/settings/backup-db.php" class="btn-primary btn-sm">
                                                Download Full Database Backup (.sql)
                                            </a>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div style="margin-bottom: 20px;">
                                            <div style="display: flex; justify-content: space-between; font-size: 0.84rem; font-weight: 700; color: #334155;">
                                                <span>Total Server Disk Storage: <?php echo htmlspecialchars($storage['disk']['free_readable'] ?? 'N/A'); ?> free of <?php echo htmlspecialchars($storage['disk']['total_readable'] ?? 'N/A'); ?></span>
                                                <span><?php echo htmlspecialchars($storage['disk']['used_percentage'] ?? '0'); ?>% Used</span>
                                            </div>
                                            <div class="storage-progress-bar">
                                                <div class="storage-progress-fill" style="width: <?php echo min(100, max(0, (float)($storage['disk']['used_percentage'] ?? 0))); ?>%;"></div>
                                            </div>
                                        </div>

                                        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px;">
                                            <div class="storage-item-row">
                                                <span>Complaint Evidence Vault (<code>storage/uploads/complaint-evidence/</code>)</span>
                                                <strong><?php echo htmlspecialchars($storage['evidence']['readable'] ?? '0 B'); ?> (<?php echo (int)($storage['evidence']['file_count'] ?? 0); ?> files)</strong>
                                            </div>
                                            <div class="storage-item-row">
                                                <span>Scanned KP Form 7 Archives (<code>storage/uploads/complaint-scans/</code>)</span>
                                                <strong><?php echo htmlspecialchars($storage['scans']['readable'] ?? '0 B'); ?> (<?php echo (int)($storage['scans']['file_count'] ?? 0); ?> files)</strong>
                                            </div>
                                            <div class="storage-item-row">
                                                <span>Paanyaya Invitation PDFs (<code>storage/paanyaya/</code>)</span>
                                                <strong><?php echo htmlspecialchars($storage['paanyaya']['readable'] ?? '0 B'); ?> (<?php echo (int)($storage['paanyaya']['file_count'] ?? 0); ?> files)</strong>
                                            </div>
                                            <div class="storage-item-row">
                                                <span>Generated KP Notices &amp; Summons (<code>storage/generated-documents/</code>)</span>
                                                <strong><?php echo htmlspecialchars($storage['documents']['readable'] ?? '0 B'); ?> (<?php echo (int)($storage['documents']['file_count'] ?? 0); ?> files)</strong>
                                            </div>
                                            <div class="storage-item-row" style="font-weight: 800; color: #0f172a;">
                                                <span>Total Application Storage Utilized</span>
                                                <span><?php echo htmlspecialchars($storage['total']['readable'] ?? '0 B'); ?></span>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Server Diagnostics &amp; Runtime Environment</h3>
                                            <p class="settings-card-subtitle">Active PHP/MySQL platform parameters and required extension health status.</p>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="diagnostics-grid">
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">PHP Runtime Version</div>
                                                <div class="diagnostics-chip-value"><?php echo htmlspecialchars($diagnostics['php_version'] ?? PHP_VERSION); ?></div>
                                            </div>
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">MySQL Database Engine</div>
                                                <div class="diagnostics-chip-value"><?php echo htmlspecialchars($diagnostics['mysql_version'] ?? 'Unknown'); ?></div>
                                            </div>
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">Operating System</div>
                                                <div class="diagnostics-chip-value"><?php echo htmlspecialchars($diagnostics['os'] ?? PHP_OS); ?></div>
                                            </div>
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">Memory Allocation</div>
                                                <div class="diagnostics-chip-value"><?php echo htmlspecialchars($diagnostics['memory_limit'] ?? 'N/A'); ?></div>
                                            </div>
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">Upload File Limit</div>
                                                <div class="diagnostics-chip-value"><?php echo htmlspecialchars($diagnostics['upload_max_filesize'] ?? 'N/A'); ?></div>
                                            </div>
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">System Timezone</div>
                                                <div class="diagnostics-chip-value"><?php echo htmlspecialchars($diagnostics['server_timezone'] ?? 'Asia/Manila'); ?></div>
                                            </div>
                                        </div>

                                        <div style="margin-top: 16px;">
                                            <div class="form-label">Required Extension Verification:</div>
                                            <div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 6px;">
                                                <?php foreach (($diagnostics['extensions'] ?? []) as $ext => $loaded): ?>
                                                    <span style="display: inline-flex; align-items: center; gap: 4px; padding: 4px 10px; border-radius: 6px; font-size: 0.75rem; font-weight: 700; background: <?php echo $loaded ? '#dcfce7' : '#fee2e2'; ?>; color: <?php echo $loaded ? '#15803d' : '#b91c1c'; ?>; border: 1px solid <?php echo $loaded ? '#86efac' : '#fca5a5'; ?>;">
                                                        <?php echo $loaded ? 'Available' : 'Missing'; ?>: <?php echo strtoupper($ext); ?>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- ===================================================================
                                 TAB 5B: OFFLINE RESILIENCE & CLOUD SYNC MONITOR (Admin Only)
                                 =================================================================== -->
                            <div class="settings-tab-pane <?php echo $activeTab === 'tab-offline' ? 'active' : ''; ?>" id="tab-offline">
                                <div class="settings-card">
                                    <div class="settings-card-header">
                                        <div>
                                            <h3 class="settings-card-title">Offline Resilience &amp; Cloud Sync Policy</h3>
                                            <p class="settings-card-desc">Browser IndexedDB &amp; PWA offline storage paired with Azure cloud synchronization (no local Laragon required).</p>
                                        </div>
                                        <span class="badge-admin-only">Admin Only</span>
                                    </div>
                                    <div class="settings-card-body">
                                        <?php
                                        $offlineEnabled = (string) ($settings['offline_sync_enabled'] ?? '1') !== '0';
                                        $offlineRetention = (int) ($settings['offline_queue_retention_hours'] ?? 168);
                                        if ($offlineRetention < 24 || $offlineRetention > 720) {
                                            $offlineRetention = 168;
                                        }
                                        $offlineClearLogout = (string) ($settings['offline_clear_cache_on_logout'] ?? '1') !== '0';
                                        ?>
                                        <div class="settings-grid-2">
                                            <div class="form-group" style="grid-column: 1 / -1;">
                                                <label class="toggle-row" for="settingOfflineSyncEnabled" style="display:flex; align-items:center; gap:10px; cursor:pointer;">
                                                    <input type="checkbox" id="settingOfflineSyncEnabled" <?php echo $offlineEnabled ? 'checked' : ''; ?>>
                                                    <span><strong>Enable Offline Local Queue &amp; PWA Cache</strong> — Automatically save forms &amp; field deliveries in browser IndexedDB when internet drops and sync to Azure upon reconnection.</span>
                                                </label>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label" for="settingOfflineRetentionHours">Idempotency Retention Window (Hours)</label>
                                                <input type="number" id="settingOfflineRetentionHours" class="form-control" min="24" max="720" value="<?php echo $offlineRetention; ?>">
                                                <small class="form-hint">Hours Azure keeps replay protection keys for offline actions (24–720 hours; default 168h / 7 days).</small>
                                            </div>
                                            <div class="form-group">
                                                <label class="form-label" for="settingOfflineClearLogout">Shared Workstation Privacy</label>
                                                <label class="toggle-row" for="settingOfflineClearLogout" style="display:flex; align-items:center; gap:10px; cursor:pointer; padding-top:6px;">
                                                    <input type="checkbox" id="settingOfflineClearLogout" <?php echo $offlineClearLogout ? 'checked' : ''; ?>>
                                                    <span>Auto-clear cached reference data on Sign Out</span>
                                                </label>
                                            </div>
                                        </div>
                                        <div style="margin-top: 16px; display:flex; gap:10px; flex-wrap:wrap; align-items:center;">
                                            <button type="button" class="btn-primary" id="btnSaveOfflinePolicy" onclick="window.saveOfflineSyncPolicy && window.saveOfflineSyncPolicy()">Save Offline Policy</button>
                                            <button type="button" class="btn-secondary" onclick="window.agapOfflineSync && window.agapOfflineSync.openDrawer()">Open This Device's Sync Queue (<span id="adminDevicePendingCount">0</span>)</button>
                                            <button type="button" class="btn-secondary" onclick="window.agapOfflineSync && window.agapOfflineSync.preloadCache(true)">Preload Offline Cache</button>
                                            <button type="button" class="btn-secondary" onclick="window.agapOfflineSync && window.agapOfflineSync.syncNow()">Sync Pending Now</button>
                                        </div>
                                    </div>
                                </div>

                                <div class="settings-card">
                                    <div class="settings-card-header" style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                                        <div>
                                            <h3 class="settings-card-title">Cloud Offline Sync Activity &amp; Audit Log</h3>
                                            <p class="settings-card-desc">Verified audit trail of offline-captured submissions replayed to Azure across Barangay devices.</p>
                                        </div>
                                        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                                            <select id="offlineSyncAuditFilter" class="form-control" style="width:auto;" onchange="window.loadOfflineSyncAdminPanel && window.loadOfflineSyncAdminPanel()">
                                                <option value="all">All Synced Events</option>
                                                <option value="delayed">Delayed Replays (&ge; 1m offline)</option>
                                                <option value="failed">Failed Replays Only</option>
                                            </select>
                                            <button type="button" class="btn-secondary btn-sm" onclick="window.loadOfflineSyncAdminPanel && window.loadOfflineSyncAdminPanel()">Refresh</button>
                                        </div>
                                    </div>
                                    <div class="settings-card-body">
                                        <div class="diagnostics-grid" style="margin-bottom: 14px;">
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">Synced (Last 24h)</div>
                                                <div class="diagnostics-chip-value" id="offlineAuditSynced24h">0</div>
                                            </div>
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">Failed Replays (24h)</div>
                                                <div class="diagnostics-chip-value" id="offlineAuditFailed24h">0</div>
                                            </div>
                                            <div class="diagnostics-chip">
                                                <div class="diagnostics-chip-title">Avg Offline Delay</div>
                                                <div class="diagnostics-chip-value" id="offlineAuditAvgDelay">0s</div>
                                            </div>
                                        </div>
                                        <div class="table-responsive">
                                            <table class="table" style="width:100%; border-collapse:collapse;">
                                                <thead>
                                                    <tr>
                                                        <th>Synced Time</th>
                                                        <th>Actor / Role</th>
                                                        <th>Module</th>
                                                        <th>Action Summary</th>
                                                        <th>Offline Delay</th>
                                                        <th>Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody id="offlineSyncAuditBody">
                                                    <tr><td colspan="6" style="text-align:center; padding:18px; color:#64748b;">Open this tab to view synced offline events.</td></tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>
                        <?php endif; ?>

                        <!-- ===================================================================
                             TAB 6: USER PROFILE & PERSONAL PREFERENCES (All Roles)
                             =================================================================== -->
                        <div class="settings-tab-pane <?php echo $activeTab === 'tab-profile' ? 'active' : ''; ?>" id="tab-profile">
                            <div class="settings-card">
                                <div class="settings-card-header">
                                    <div>
                                        <h3 class="settings-card-title">Personal Profile Information</h3>
                                        <p class="settings-card-subtitle">Manage your personal display name, official email, and contact details.</p>
                                    </div>
                                    <div>
                                        <button type="button" class="btn-primary btn-sm" id="btnSaveProfile" onclick="savePersonalProfile()">
                                            Save Profile
                                        </button>
                                    </div>
                                </div>
                                <div class="settings-card-body">
                                    <div class="form-grid-3">
                                        <div class="form-group">
                                            <label class="form-label">First Name <span class="required">*</span></label>
                                            <input type="text" id="profileFirstName" class="form-control" value="<?php echo htmlspecialchars($profile['first_name'] ?? ''); ?>" required>
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label">Middle Name</label>
                                            <input type="text" id="profileMiddleName" class="form-control" value="<?php echo htmlspecialchars($profile['middle_name'] ?? ''); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label">Last Name <span class="required">*</span></label>
                                            <input type="text" id="profileLastName" class="form-control" value="<?php echo htmlspecialchars($profile['last_name'] ?? ''); ?>" required>
                                        </div>
                                    </div>

                                    <div class="form-grid-3" style="margin-top: 14px;">
                                        <div class="form-group">
                                            <label class="form-label">System Username</label>
                                            <input type="text" class="form-control" value="<?php echo htmlspecialchars($profile['username'] ?? ''); ?>" readonly>
                                            <div class="form-help">Username is locked to ensure audit trail integrity.</div>
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label">Official Email</label>
                                            <input type="email" id="profileEmail" class="form-control" value="<?php echo htmlspecialchars($profile['email'] ?? ''); ?>">
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label">Contact Number</label>
                                            <input type="text" id="profileContact" class="form-control" value="<?php echo htmlspecialchars($profile['contact_no'] ?? ''); ?>">
                                        </div>
                                    </div>

                                    <div style="margin-top: 18px; border-top: 1px solid #f1f5f9; padding-top: 18px;">
                                        <h4 style="font-size: 0.95rem; font-weight: 800; color: #0f172a; margin: 0 0 12px;">Notification &amp; Language Preferences</h4>
                                        <div class="form-grid-2">
                                            <label class="switch-label">
                                                <div class="switch-info">
                                                    <span class="switch-title">Notification Audio Chimes</span>
                                                    <span class="switch-desc">Play an audible chime when hearings or summons delivery updates occur.</span>
                                                </div>
                                                <div class="switch">
                                                    <input type="checkbox" id="profileAudioToggle" <?php echo (int)($profile['notification_audio'] ?? 1) === 1 ? 'checked' : ''; ?>>
                                                    <span class="slider"></span>
                                                </div>
                                            </label>

                                            <label class="switch-label">
                                                <div class="switch-info">
                                                    <span class="switch-title">In-App Notification Alerts</span>
                                                    <span class="switch-desc">Display real-time toast alerts on top of your dashboard.</span>
                                                </div>
                                                <div class="switch">
                                                    <input type="checkbox" id="profileInboxToggle" <?php echo (int)($profile['notification_inbox'] ?? 1) === 1 ? 'checked' : ''; ?>>
                                                    <span class="slider"></span>
                                                </div>
                                            </label>
                                        </div>

                                        <div id="languageSettingsCard" style="margin-top: 16px; padding: 16px 18px; background: #eef6f2; border: 1.5px solid #cde2d6; border-radius: 12px;">
                                            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
                                                <div>
                                                    <h4 style="margin:0; font-size:0.95rem; font-weight:800; color:#102b2d;">Language &amp; Tagalog Settings</h4>
                                                    <div style="font-size:0.8rem; color:#475569; margin-top:2px;">Palitan ang wika ng buong sistema at default na wika ng mga KP Form printouts para sa lahat ng roles.</div>
                                                </div>
                                                <div style="display:inline-flex; gap:4px; background:#ffffff; padding:4px; border-radius:9px; border:1px solid #cde2d6;">
                                                    <button type="button" id="settingsLangEnBtn" class="sidebar-lang-btn" onclick="window.setAppLanguage && window.setAppLanguage('en')" style="padding:6px 12px;">English</button>
                                                    <button type="button" id="settingsLangTlBtn" class="sidebar-lang-btn" onclick="window.setAppLanguage && window.setAppLanguage('tl')" style="padding:6px 12px;">Tagalog (Filipino)</button>
                                                </div>
                                            </div>
                                            <input type="hidden" id="profileLangSelect" value="<?php echo ($profile['preferred_language'] ?? 'fil') === 'fil' ? 'fil' : 'en'; ?>">
                                            <div class="form-grid-2" style="align-items: start;">
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <label class="form-label">KP Form &amp; Printout Language</label>
                                                    <select id="kpFormLangSelect" class="form-control" onchange="window.setKpFormLanguage && window.setKpFormLanguage(this.value)">
                                                        <option value="fil">Tagalog / Filipino (KP Form Standard)</option>
                                                        <option value="en">English / Bilingual</option>
                                                    </select>
                                                </div>
                                                <div class="form-group" style="margin-bottom:0;">
                                                    <?php $agapFontSliderCompact = false; include '../../layouts/font-size-slider.php'; ?>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div style="margin-top: 20px; padding: 14px 18px; background: #f8faf8; border: 1px solid #dbe6df; border-radius: 8px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;">
                                        <div>
                                            <strong style="color: #173638; font-size: 13.5px;">Account Credentials &amp; Security</strong>
                                            <div style="font-size: 12px; color: #687a76; margin-top: 2px;">Update your login password and security credentials.</div>
                                        </div>
                                        <button type="button" class="btn-secondary btn-sm" onclick="switchSettingsTab('tab-password')">
                                            Change Password &rarr;
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- ===================================================================
                             TAB: CHANGE ACCOUNT PASSWORD (FOR ALL ROLES)
                             =================================================================== -->
                        <div class="settings-tab-pane <?php echo $activeTab === 'tab-password' ? 'active' : ''; ?>" id="tab-password">
                            <div class="settings-card">
                                <div class="settings-card-header">
                                    <div>
                                        <h3 class="settings-card-title">Change Account Password</h3>
                                        <p class="settings-card-subtitle">Verify your current credentials to establish a new secure password.</p>
                                    </div>
                                    <div>
                                        <button type="button" class="btn-primary btn-sm" id="btnSavePassword" onclick="savePersonalPassword()">
                                            Update Password
                                        </button>
                                    </div>
                                </div>
                                <div class="settings-card-body">
                                    <div class="form-grid-3">
                                        <div class="form-group">
                                            <label class="form-label">Current Password <span class="required">*</span></label>
                                            <input type="password" id="passCurrent" class="form-control" autocomplete="current-password" placeholder="Enter current password" required>
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label">New Password <span class="required">*</span></label>
                                            <input type="password" id="passNew" class="form-control" autocomplete="new-password" placeholder="Min. 12 characters" required>
                                        </div>
                                        <div class="form-group">
                                            <label class="form-label">Confirm New Password <span class="required">*</span></label>
                                            <input type="password" id="passConfirm" class="form-control" autocomplete="new-password" placeholder="Re-enter new password" required>
                                        </div>
                                    </div>

                                    <div style="margin-top: 20px; padding: 14px 18px; background: #f8faf8; border: 1px solid #dbe6df; border-radius: 8px;">
                                        <h4 style="font-size: 0.82rem; font-weight: 800; color: #173638; margin: 0 0 6px; text-transform: uppercase; letter-spacing: 0.06em;">
                                            Password Security Policy
                                        </h4>
                                        <ul style="margin: 0; padding-left: 18px; font-size: 12px; color: #4e635f; line-height: 1.65;">
                                            <li>Must contain at least <strong>12 characters</strong> in length</li>
                                            <li>Must include at least one <strong>uppercase letter</strong> (A-Z)</li>
                                            <li>Must include at least one <strong>lowercase letter</strong> (a-z)</li>
                                            <li>Must include at least one <strong>number</strong> (0-9)</li>
                                            <li>Must be different from your current password</li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        </div>

                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Floating Save Changes Bar -->
<?php if ($isAdmin): ?>
    <div id="settingsFloatingBar" class="settings-floating-bar">
        <span>You have unsaved changes in your system settings.</span>
        <button type="button" class="btn-secondary btn-sm" onclick="resetSettingsForm()">Discard</button>
        <button type="button" class="btn-primary btn-sm" id="btnSaveSettings" onclick="saveAllSettings()">Save All Changes</button>
    </div>
<?php endif; ?>

<!-- =========================================================================
     MODAL 1: ADD / EDIT DISPUTE CATEGORY
     ========================================================================= -->
<div class="settings-modal-overlay" id="modalCategoryForm">
    <div class="settings-modal">
        <div class="settings-modal-header">
            <h3 class="settings-modal-title" id="catModalTitle">Add New Dispute Category</h3>
            <button type="button" class="settings-modal-close" onclick="closeCategoryModal()">&times;</button>
        </div>
        <div class="settings-modal-body">
            <input type="hidden" id="catModalId" value="">
            <div class="form-group">
                <label class="form-label">Category Name (English) <span class="required">*</span></label>
                <input type="text" id="catModalName" class="form-control" placeholder="e.g. Boundary &amp; Fence Dispute" required>
            </div>
            <div class="form-group">
                <label class="form-label">Tagalog Translation / Katutubong Wika</label>
                <input type="text" id="catModalTagalog" class="form-control" placeholder="e.g. Alitan sa Hangganan at Bakod">
            </div>
            <div class="form-group">
                <label class="form-label">DILG LTIA Tracking Code</label>
                <input type="text" id="catModalLtia" class="form-control" placeholder="e.g. LTIA-CIV-05">
            </div>
            <div class="form-group">
                <label class="form-label">Legal Scope / Notes</label>
                <textarea id="catModalDesc" class="form-control" placeholder="Brief legal definition or KP applicability remarks..."></textarea>
            </div>
            <label class="switch-label">
                <div class="switch-info">
                    <span class="switch-title">Active Category</span>
                    <span class="switch-desc">Available for selection in complaint filing forms.</span>
                </div>
                <div class="switch">
                    <input type="checkbox" id="catModalActive" checked>
                    <span class="slider"></span>
                </div>
            </label>
        </div>
        <div class="settings-modal-footer">
            <button type="button" class="btn-secondary" onclick="closeCategoryModal()">Cancel</button>
            <button type="button" class="btn-primary" onclick="submitCategoryForm()">Save Category</button>
        </div>
    </div>
</div>

<!-- =========================================================================
     MODAL 2: ADD MARIKINA / NATIONAL HOLIDAY
     ========================================================================= -->
<div class="settings-modal-overlay" id="modalHolidayForm">
    <div class="settings-modal">
        <div class="settings-modal-header">
            <h3 class="settings-modal-title">Add Holiday / Observance Exclusion</h3>
            <button type="button" class="settings-modal-close" onclick="closeHolidayModal()">&times;</button>
        </div>
        <div class="settings-modal-body">
            <div class="form-group">
                <label class="form-label">Observance Date <span class="required">*</span></label>
                <input type="date" id="holidayDate" class="form-control" required>
            </div>
            <div class="form-group">
                <label class="form-label">Holiday Name <span class="required">*</span></label>
                <input type="text" id="holidayName" class="form-control" placeholder="e.g. Marikina Cityhood Day" required>
            </div>
            <div class="form-group">
                <label class="form-label">Classification</label>
                <select id="holidayType" class="form-control">
                    <option value="Regular Holiday">Regular Holiday (National)</option>
                    <option value="Special Non-Working">Special Non-Working Day</option>
                    <option value="Local Holiday">Local Holiday (Marikina City)</option>
                </select>
            </div>
        </div>
        <div class="settings-modal-footer">
            <button type="button" class="btn-secondary" onclick="closeHolidayModal()">Cancel</button>
            <button type="button" class="btn-primary" onclick="submitHolidayForm()">Add Holiday</button>
        </div>
    </div>
</div>

<script src="../../assets/vendor/leaflet/leaflet.js"></script>
<script src="../../assets/js/settings.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/settings.js'); ?>"></script>
<script>
window.focusLanguagePreferences = function () {
    if (typeof window.switchSettingsTab === 'function') {
        window.switchSettingsTab('tab-profile');
    }
    const langNavBtn = document.getElementById('btnNavLanguagePref');
    document.querySelectorAll('.settings-nav-btn').forEach(btn => btn.classList.remove('active'));
    if (langNavBtn) langNavBtn.classList.add('active');
    const card = document.getElementById('languageSettingsCard');
    if (card) {
        setTimeout(() => card.scrollIntoView({ behavior: 'smooth', block: 'center' }), 60);
    }
};
</script>

<?php include '../../layouts/footer.php'; ?>
