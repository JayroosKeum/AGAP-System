<?php

require_once __DIR__ . '/../models/Setting.php';
require_once __DIR__ . '/../services/AuditService.php';
require_once __DIR__ . '/../services/SettingsAccessPolicy.php';

class SettingsController
{
    private const ADMIN_ONLY_SETTING_KEYS = [
        'gemini_api_key', 'gemini_model', 'ai_narrative_refinement_enabled',
        'ai_case_summaries_enabled', 'ai_rate_limit_per_minute',
        'ai_transcription_max_duration_sec', 'ai_transcription_max_chars', 'ai_transcription_tokens_per_minute',
        'session_inactivity_timeout_min', 'password_expiration_days',
        'max_failed_login_attempts', 'lockout_duration_min',
        'offline_sync_enabled', 'offline_queue_retention_hours', 'offline_clear_cache_on_logout',
    ];

    private Setting $model;
    private AuditService $audit;

    public function __construct(?PDO $conn = null)
    {
        $this->model = new Setting($conn);
        $this->audit = new AuditService();
    }

    /**
     * Gets all settings and category metadata for the settings workspace.
     */
    public function getSettings(int $roleId, ?string $roleName = null): array
    {
        $allSettings = $this->model->getAllSettings();
        $categories = $this->model->getCategories();
        $canManageSensitive = SettingsAccessPolicy::canManageSensitive($roleId, $roleName);
        $storage = $canManageSensitive ? $this->model->getStorageBreakdown() : [];
        $diagnostics = $canManageSensitive ? $this->model->getDiagnostics() : [];
        $aiTranscriptionMetrics = [];
        if ($canManageSensitive) {
            require_once __DIR__ . '/../services/AiTranscriptionUsageService.php';
            $aiTranscriptionMetrics = AiTranscriptionUsageService::getMetricsSummary($this->model->getConnection());
        }

        // Mask sensitive API keys for display
        $maskedSettings = $allSettings;
        if (!empty($maskedSettings['gemini_api_key'])) {
            $len = strlen($maskedSettings['gemini_api_key']);
            $maskedSettings['gemini_api_key_masked'] = substr($maskedSettings['gemini_api_key'], 0, 4) . str_repeat('•', max(0, $len - 8)) . substr($maskedSettings['gemini_api_key'], -4);
            $maskedSettings['gemini_api_key_source'] = 'database';
        } else {
            require_once __DIR__ . '/../services/GeminiService.php';
            $resolved = (new GeminiService())->resolveApiKey();
            if ($resolved !== '') {
                $len = strlen($resolved);
                $maskedSettings['gemini_api_key_masked'] = substr($resolved, 0, 4) . str_repeat('•', max(0, $len - 8)) . substr($resolved, -4);
                $maskedSettings['gemini_api_key_source'] = 'env';
            } else {
                $maskedSettings['gemini_api_key_masked'] = '';
                $maskedSettings['gemini_api_key_source'] = 'none';
            }
        }

        // Never return the raw secret through the settings API. Lupon Clerks
        // also receive none of the administrator-only AI/security values.
        unset($maskedSettings['gemini_api_key']);
        if (!$canManageSensitive) {
            foreach (self::ADMIN_ONLY_SETTING_KEYS as $adminOnlyKey) {
                unset($maskedSettings[$adminOnlyKey]);
            }
            unset($maskedSettings['gemini_api_key_masked'], $maskedSettings['gemini_api_key_source']);
        }
        unset($maskedSettings['sms_api_key'], $maskedSettings['sms_provider'], $maskedSettings['sms_sender_name'], $maskedSettings['sms_paanyaya_template'], $maskedSettings['sms_hearing_template']);

        return [
            'success' => true,
            'is_admin' => SettingsAccessPolicy::canManageOperational($roleId, $roleName),
            'can_manage_sensitive_settings' => $canManageSensitive,
            'settings' => $maskedSettings,
            'categories' => $categories,
            'storage' => $storage,
            'diagnostics' => $diagnostics,
            'ai_transcription_metrics' => $aiTranscriptionMetrics
        ];
    }

    /**
     * Updates multiple system settings.
     */
    public function updateSettings(array $data, int $actorUserId, int $roleId, ?string $roleName = null): array
    {
        if (!SettingsAccessPolicy::canManageOperational($roleId, $roleName)) {
            return ['success' => false, 'message' => 'Unauthorized. Only Administrators and Lupon Clerks can modify system settings.'];
        }

        if (!SettingsAccessPolicy::canManageSensitive($roleId, $roleName) && array_intersect(array_keys($data), self::ADMIN_ONLY_SETTING_KEYS) !== []) {
            return [
                'success' => false,
                'code' => 'ADMIN_ONLY_SETTING',
                'message' => 'AI, external service, security, backup, and maintenance settings are restricted to Administrators.',
            ];
        }

        require_once __DIR__ . '/../services/ValidationService.php';
        // Filter and prepare settings array
        $toUpdate = [];

        // 1. Barangay Info & Signatories
        $infoKeys = [
            'barangay_name', 'city_name', 'province_name', 'barangay_hall_address',
            'barangay_contact', 'barangay_email', 'captain_name', 'mayor_name',
            'barangay_population', 'land_area', 'barangay_ira',
            'barangay_secretary_name', 'lupon_secretary_name', 'legal_officer_name', 'signature_style'
        ];
        foreach ($infoKeys as $k) {
            if (isset($data[$k])) {
                $val = ValidationService::normalizeWhitespace((string) $data[$k]);
                if (in_array($k, ['barangay_name', 'city_name', 'province_name'], true)
                    && !ValidationService::addressStrict($val, 2, 255, true)) {
                    return ['success' => false, 'message' => 'LGU identity fields (Barangay, City, Province) must be valid non-blank names.'];
                }
                if ($k === 'barangay_hall_address' && $val !== '' && !ValidationService::addressStrict($val, 3, 255, false)) {
                    return ['success' => false, 'message' => 'Barangay Hall address contains invalid characters.'];
                }
                if ($k === 'barangay_contact' && $val !== '' && !ValidationService::phone($val, true)) {
                    return ['success' => false, 'message' => 'Barangay Hotline must be a valid Philippine mobile (09XXXXXXXXX) or landline number.'];
                }
                if ($k === 'barangay_email' && $val !== '' && (mb_strlen($val) > 150 || !ValidationService::email($val))) {
                    return ['success' => false, 'message' => 'Official Correspondence Email must be a valid email address.'];
                }
                if ($k === 'captain_name' && !ValidationService::name($val, 150, true, false)) {
                    return ['success' => false, 'message' => 'Punong Barangay / Lupon Chairman name must use letters, spaces, hyphens, apostrophes, or periods only.'];
                }
                if (in_array($k, ['mayor_name', 'barangay_secretary_name', 'lupon_secretary_name', 'legal_officer_name'], true)
                    && $val !== '' && !ValidationService::name($val, 150, false, false)) {
                    return ['success' => false, 'message' => 'Signatory names must use letters, spaces, hyphens, apostrophes, or periods only (no numbers or symbols).'];
                }
                $toUpdate[$k] = $val;
            }
        }

        // 2. Hearing Logistics & KP Rules
        $numericLimits = [
            'daily_hearing_capacity' => [1, 20],
            'officer_daily_hearing_capacity' => [1, 10],
            'mediation_default_duration_min' => [15, 120],
            'mediation_max_duration_min' => [30, 180],
            'paanyaya_default_duration_min' => [15, 120],
            'conciliation_default_duration_min' => [15, 120],
            'conciliation_max_duration_min' => [30, 180],
            'mediation_max_sessions' => [1, 2], // Barangay Tumana rule: strict two-session cap
            'conciliation_max_sessions' => [1, 5], // 3 RA 7160
            'paanyaya_max_attempts' => [1, 10], // 6 Tumana cap
            'mediation_session_interval_days' => [1, 14],
            'party_reschedule_limit' => [1, 5],
            'summons_max_attempts' => [1, 6],
            'summons_attempt_interval_days' => [1, 7],
            'summons_sla_working_days' => [1, 5],
            'summons_delivery_warning_days' => [1, 10],
            'jurisdiction_max_imprisonment_years' => [1, 10],
            'jurisdiction_max_fine' => [500, 50000],
            'session_inactivity_timeout_min' => [5, 240],
            'password_expiration_days' => [0, 365],
            'max_failed_login_attempts' => [3, 10],
            'lockout_duration_min' => [5, 120],
            'ai_rate_limit_per_minute' => [5, 60],
            'ai_transcription_max_duration_sec' => [30, 180],
            'ai_transcription_max_chars' => [1000, 15000],
            'ai_transcription_tokens_per_minute' => [500, 10000],
            'document_margin_top' => [5, 40],
            'document_margin_bottom' => [5, 40],
            'document_margin_left' => [5, 40],
            'document_margin_right' => [5, 40],
            'offline_queue_retention_hours' => [24, 720]
        ];

        foreach ($numericLimits as $k => $range) {
            if (isset($data[$k]) && trim((string) $data[$k]) !== '') {
                if (!ValidationService::positiveNumber($data[$k], (float) $range[0], (float) $range[1], true)) {
                    return [
                        'success' => false,
                        'message' => ucwords(str_replace('_', ' ', $k)) . " must be a whole number between {$range[0]} and {$range[1]}."
                    ];
                }
                $toUpdate[$k] = (string) ((int) trim((string) $data[$k]));
            }
        }

        // Keep summons_max_attempts (up to 6) distinct from paanyaya_max_attempts (up to 2)
        if (isset($data['formal_kp_filing_fee_amount']) && trim((string) $data['formal_kp_filing_fee_amount']) !== '') {
            if (!ValidationService::positiveNumber($data['formal_kp_filing_fee_amount'], 0.0, 100000.0, false)) {
                return ['success' => false, 'message' => 'Formal KP filing fee must be a valid non-negative amount up to PHP 100,000.00.'];
            }
            $toUpdate['formal_kp_filing_fee_amount'] = number_format(round((float) $data['formal_kp_filing_fee_amount'], 2), 2, '.', '');
        }
        if (isset($data['require_filing_fee_before_docket'])) {
            $toUpdate['require_filing_fee_before_docket'] = !empty($data['require_filing_fee_before_docket']) ? '1' : '0';
        }

        // Multi-day mediation schedule setting (supports array of selected days or comma-separated string)
        if (isset($data['mediation_days']) && is_array($data['mediation_days'])) {
            $cleanedDays = array_values(array_filter(array_map('trim', $data['mediation_days'])));
            $toUpdate['mediation_day_of_week'] = !empty($cleanedDays) ? implode(',', $cleanedDays) : 'Tue';
        } elseif (isset($data['mediation_day_of_week'])) {
            if (is_array($data['mediation_day_of_week'])) {
                $cleanedDays = array_values(array_filter(array_map('trim', $data['mediation_day_of_week'])));
                $toUpdate['mediation_day_of_week'] = !empty($cleanedDays) ? implode(',', $cleanedDays) : 'Tue';
            } else {
                $toUpdate['mediation_day_of_week'] = trim((string)$data['mediation_day_of_week']);
            }
        }

        // String & toggle settings
        $miscKeys = [
            'working_hours_start', 'working_hours_end',
            'mediation_hours_start', 'mediation_hours_end', 'mediation_venue', 'default_hearing_venue',
            'jurisdiction_auto_referral_notice', 'default_map_latitude', 'default_map_longitude',
            'default_map_zoom', 'document_paper_size', 'auto_serve_complainant_notice',
            'kp_header_title', 'kp_lgu_header', 'gemini_model', 'ai_narrative_refinement_enabled',
            'ai_case_summaries_enabled',
            'map_tile_provider', 'offline_sync_enabled', 'offline_clear_cache_on_logout'
        ];
        foreach ($miscKeys as $k) {
            if (isset($data[$k])) {
                $val = trim((string) $data[$k]);
                if (in_array($k, ['working_hours_start', 'working_hours_end', 'mediation_hours_start', 'mediation_hours_end'], true) && $val !== '') {
                    if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $val) !== 1) {
                        return ['success' => false, 'message' => 'Time settings must use valid 24-hour HH:MM format.'];
                    }
                }
                if (in_array($k, ['mediation_venue', 'default_hearing_venue'], true) && $val !== ''
                    && !ValidationService::addressStrict($val, 2, 255, false)) {
                    return ['success' => false, 'message' => 'Hearing venue contains invalid characters.'];
                }
                $toUpdate[$k] = $val;
            }
        }
        $wStart = $toUpdate['working_hours_start'] ?? '';
        $wEnd = $toUpdate['working_hours_end'] ?? '';
        if ($wStart !== '' && $wEnd !== '' && substr($wEnd, 0, 5) <= substr($wStart, 0, 5)) {
            return ['success' => false, 'message' => 'Barangay closing time must be later than opening time.'];
        }
        $mStart = $toUpdate['mediation_hours_start'] ?? '';
        $mEnd = $toUpdate['mediation_hours_end'] ?? '';
        if ($mStart !== '' && $mEnd !== '' && substr($mEnd, 0, 5) <= substr($mStart, 0, 5)) {
            return ['success' => false, 'message' => 'Mediation session end time must be later than start time.'];
        }
        if (isset($toUpdate['mediation_default_duration_min'], $toUpdate['mediation_max_duration_min'])
            && (int) $toUpdate['mediation_max_duration_min'] < (int) $toUpdate['mediation_default_duration_min']) {
            return ['success' => false, 'message' => 'Max mediation duration must be greater than or equal to default duration.'];
        }
        if (isset($toUpdate['conciliation_default_duration_min'], $toUpdate['conciliation_max_duration_min'])
            && (int) $toUpdate['conciliation_max_duration_min'] < (int) $toUpdate['conciliation_default_duration_min']) {
            return ['success' => false, 'message' => 'Max conciliation duration must be greater than or equal to default duration.'];
        }

        // API keys (only update if not empty and not masked placeholder)
        if (!empty($data['gemini_api_key']) && !str_contains($data['gemini_api_key'], '••••')) {
            $toUpdate['gemini_api_key'] = trim((string)$data['gemini_api_key']);
        }

        // JSON fields (Holidays, Working days, Mediation slots, Puroks)
        if (isset($data['configured_holidays'])) {
            $holidays = is_array($data['configured_holidays']) ? $data['configured_holidays'] : json_decode((string)$data['configured_holidays'], true);
            if (is_array($holidays)) {
                $toUpdate['configured_holidays'] = json_encode(array_values($holidays), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }

        if (isset($data['working_days'])) {
            $days = is_array($data['working_days']) ? $data['working_days'] : json_decode((string)$data['working_days'], true);
            if (is_array($days)) {
                $toUpdate['working_days'] = json_encode(array_values($days));
            }
        }

        if (isset($data['mediation_time_slots'])) {
            $slots = is_array($data['mediation_time_slots']) ? $data['mediation_time_slots'] : json_decode((string)$data['mediation_time_slots'], true);
            if (is_array($slots)) {
                $toUpdate['mediation_time_slots'] = json_encode(array_values($slots));
            }
        }

        if (isset($data['barangay_puroks'])) {
            $puroks = is_array($data['barangay_puroks']) ? $data['barangay_puroks'] : json_decode((string)$data['barangay_puroks'], true);
            if (is_array($puroks)) {
                $cleanPuroks = [];
                foreach ($puroks as $entry) {
                    if (is_string($entry)) {
                        $n = trim($entry);
                        if ($n !== '') {
                            $cleanPuroks[] = ['name' => $n, 'blocks' => ''];
                        }
                    } elseif (is_array($entry)) {
                        $n = trim((string) ($entry['name'] ?? ($entry['purok'] ?? '')));
                        $b = trim((string) ($entry['blocks'] ?? ($entry['streets'] ?? '')));
                        if ($n !== '') {
                            $cleanPuroks[] = ['name' => $n, 'blocks' => $b];
                        }
                    }
                }
                $toUpdate['barangay_puroks'] = json_encode($cleanPuroks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        if (empty($toUpdate)) {
            return ['success' => false, 'message' => 'No valid settings data provided for update.'];
        }

        if (in_array(trim((string) $roleName), ['Barangay Secretary', 'Secretary'], true)) {
            $secretaryAllowedKeys = [
                'barangay_puroks',
                'mediation_default_duration_min',
                'mediation_max_duration_min',
                'conciliation_default_duration_min',
                'conciliation_max_duration_min',
                'paanyaya_default_duration_min',
                'working_hours_start',
                'working_hours_end',
                'mediation_hours_start',
                'mediation_hours_end',
                'mediation_venue',
                'mediation_day_of_week',
            ];
            $toUpdate = array_intersect_key($toUpdate, array_flip($secretaryAllowedKeys));
            if (empty($toUpdate)) {
                return [
                    'success' => false,
                    'code' => 'ADMIN_ONLY_SETTING',
                    'message' => 'Barangay Secretary may only modify Barangay Purok & Blocks and Session Durations & Office Hours.',
                ];
            }
        }

        $ok = $this->model->setMultiple($toUpdate);
        if ($ok) {
            $this->audit->log($actorUserId, 'Updated system settings (' . count($toUpdate) . ' parameters modified)', 'Settings', null);
            return ['success' => true, 'message' => 'System settings updated successfully.'];
        }

        return ['success' => false, 'message' => 'Failed to save settings to the database.'];
    }

    /**
     * Uploads official seal image (Barangay Seal or City Seal).
     */
    public function uploadSeal(string $type, array $file, int $actorUserId, int $roleId): array
    {
        if (!in_array($roleId, [1, 2], true)) {
            return ['success' => false, 'message' => 'Unauthorized to upload official seal images.'];
        }

        if ($file['error'] !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'File upload error code: ' . $file['error']];
        }

        $allowedMimes = ['image/png', 'image/jpeg', 'image/webp'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime, $allowedMimes, true)) {
            return ['success' => false, 'message' => 'Invalid image format. Allowed formats: PNG, JPG, WEBP.'];
        }

        if ($file['size'] > 5 * 1024 * 1024) {
            return ['success' => false, 'message' => 'File size exceeds maximum limit of 5 MB.'];
        }

        $ext = match($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png'
        };

        $targetDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'seals';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $prefix = ($type === 'city') ? 'city_seal' : 'barangay_seal';
        $filename = "{$prefix}_" . date('Ymd_His') . ".{$ext}";
        $destPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            return ['success' => false, 'message' => 'Failed to save uploaded image to storage directory.'];
        }

        // Relative path from frontend/pages/*/* web views to project storage root
        $relativePath = "../../../storage/uploads/seals/{$filename}";
        $settingKey = ($type === 'city') ? 'city_seal_path' : 'barangay_seal_path';

        $this->model->set($settingKey, $relativePath);
        $this->audit->log($actorUserId, "Uploaded new official seal image for {$type}", 'Settings', null);

        return [
            'success' => true,
            'message' => ucfirst($type) . ' seal uploaded and saved successfully.',
            'path' => $relativePath,
            'filename' => $filename
        ];
    }

    /**
     * Resets an official seal image back to the built-in system default asset.
     */
    public function resetSeal(string $type, int $actorUserId, int $roleId): array
    {
        if (!in_array($roleId, [1, 2], true)) {
            return ['success' => false, 'message' => 'Unauthorized to reset official seal images.'];
        }

        $settingKey = ($type === 'city') ? 'city_seal_path' : 'barangay_seal_path';
        $currentVal = trim((string) $this->model->get($settingKey, ''));
        if ($currentVal !== '') {
            $basename = basename(parse_url($currentVal, PHP_URL_PATH) ?: $currentVal);
            if ($basename !== '' && !in_array($basename, ['tumana_logo.jpg', 'marikina_logo.jpg'], true)) {
                $localFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'seals' . DIRECTORY_SEPARATOR . $basename;
                if (is_file($localFile)) {
                    @unlink($localFile);
                }
            }
        }

        $this->model->set($settingKey, '');
        $this->audit->log($actorUserId, "Reset official {$type} seal image to default", 'Settings', null);

        $defaultPath = ($type === 'city') ? '../../assets/images/marikina_logo.jpg' : '../../assets/images/tumana_logo.jpg';
        return [
            'success' => true,
            'message' => ucfirst($type) . ' seal reset to system default.',
            'path' => $defaultPath
        ];
    }

    /**
     * Uploads a custom Punong Barangay / Lupon Chairman e-signature image (PNG/JPG/WEBP).
     */
    public function uploadESignature(array $file, int $actorUserId, int $roleId): array
    {
        if (!in_array($roleId, [1, 2], true)) {
            return ['success' => false, 'message' => 'Unauthorized to update e-signature.'];
        }

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'File upload error code: ' . ($file['error'] ?? 'unknown')];
        }

        $allowedMimes = ['image/png', 'image/jpeg', 'image/webp'];
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime, $allowedMimes, true)) {
            return ['success' => false, 'message' => 'Invalid image format. Allowed formats: PNG, JPG, WEBP.'];
        }

        if (($file['size'] ?? 0) > 2 * 1024 * 1024) {
            return ['success' => false, 'message' => 'Signature image exceeds maximum limit of 2 MB.'];
        }

        $ext = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };

        $targetDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'signatures';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filename = 'captain_esig_' . date('Ymd_His') . '.' . $ext;
        $destPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            return ['success' => false, 'message' => 'Failed to save uploaded e-signature image.'];
        }

        $relativePath = "../../../storage/uploads/signatures/{$filename}";
        $this->model->set('captain_esignature_path', $relativePath);
        $this->audit->log($actorUserId, 'Uploaded custom Punong Barangay e-signature image', 'Settings', null);

        return [
            'success' => true,
            'message' => 'E-signature uploaded and saved successfully.',
            'path' => $relativePath,
            'filename' => $filename,
        ];
    }

    /**
     * Saves a drawn e-signature from an HTML5 canvas (base64 PNG data URI).
     */
    public function saveDrawnESignature(string $dataUrl, int $actorUserId, int $roleId): array
    {
        if (!in_array($roleId, [1, 2], true)) {
            return ['success' => false, 'message' => 'Unauthorized to update e-signature.'];
        }

        $trimmed = trim($dataUrl);
        if (!preg_match('/^data:image\/png;base64,([A-Za-z0-9+\/=\r\n]+)$/', $trimmed, $m)) {
            return ['success' => false, 'message' => 'Invalid drawn signature format. Expected PNG data URI.'];
        }

        $binary = base64_decode($m[1], true);
        if ($binary === false || strlen($binary) < 64) {
            return ['success' => false, 'message' => 'Drawn signature image is empty or corrupted.'];
        }
        if (strlen($binary) > 2 * 1024 * 1024) {
            return ['success' => false, 'message' => 'Drawn signature exceeds 2 MB limit.'];
        }
        // Verify PNG magic header
        if (substr($binary, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            return ['success' => false, 'message' => 'Invalid PNG binary payload.'];
        }

        $targetDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'signatures';
        if (!is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        $filename = 'captain_esig_' . date('Ymd_His') . '.png';
        $destPath = $targetDir . DIRECTORY_SEPARATOR . $filename;

        if (file_put_contents($destPath, $binary, LOCK_EX) === false) {
            return ['success' => false, 'message' => 'Failed to save drawn e-signature image.'];
        }

        $relativePath = "../../../storage/uploads/signatures/{$filename}";
        $this->model->set('captain_esignature_path', $relativePath);
        $this->audit->log($actorUserId, 'Saved drawn Punong Barangay e-signature', 'Settings', null);

        return [
            'success' => true,
            'message' => 'Drawn e-signature saved successfully.',
            'path' => $relativePath,
            'filename' => $filename,
        ];
    }

    /**
     * Resets the e-signature back to the built-in test e-signature asset.
     */
    public function resetESignature(int $actorUserId, int $roleId): array
    {
        if (!in_array($roleId, [1, 2], true)) {
            return ['success' => false, 'message' => 'Unauthorized to reset e-signature.'];
        }

        $currentVal = trim((string) $this->model->get('captain_esignature_path', ''));
        if ($currentVal !== '') {
            $basename = basename(parse_url($currentVal, PHP_URL_PATH) ?: $currentVal);
            if ($basename !== '' && $basename !== 'default_esignature.png') {
                $localFile = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'signatures' . DIRECTORY_SEPARATOR . $basename;
                if (is_file($localFile)) {
                    @unlink($localFile);
                }
            }
        }

        $this->model->set('captain_esignature_path', '');
        $this->audit->log($actorUserId, 'Reset Punong Barangay e-signature to built-in test default', 'Settings', null);

        return [
            'success' => true,
            'message' => 'E-signature reset to built-in test default.',
            'path' => '../../assets/images/default_esignature.png',
        ];
    }

    /**
     * Tests live connection to Google Gemini API.
     */
    public function testGeminiApi(?string $apiKey): array
    {
        $key = trim((string)$apiKey);
        if ($key === '' || str_contains($key, '••••')) {
            require_once __DIR__ . '/../services/GeminiService.php';
            $key = (new GeminiService())->resolveApiKey();
        }

        if ($key === '') {
            return ['success' => false, 'message' => 'Gemini API key is empty. Configure GEMINI_API_KEY in the server environment or enter a key to test it.'];
        }

        if (!function_exists('curl_init')) {
            return ['success' => false, 'message' => 'PHP cURL extension is required for Gemini AI operations.'];
        }

        $configuredModel = (string)$this->model->get('gemini_model', 'gemini-3.5-flash');
        $modelsToTry = array_values(array_unique(array_filter([
            $configuredModel,
            'gemini-3.5-flash',
            'gemini-3.5-flash-lite',
            'gemini-3-flash-preview',
            'gemini-3.8-flash',
        ])));

        $payload = json_encode([
            'contents' => [
                ['parts' => [['text' => 'Hello. Answer in one word: Ready']]]
            ],
            'generationConfig' => [
                'maxOutputTokens' => 5,
                'temperature' => 0.1
            ]
        ]);

        $lastError = 'Connection failed';
        $lastLatency = 0;

        foreach ($modelsToTry as $candidateModel) {
            require_once __DIR__ . '/../services/GeminiService.php';
            $endpoint = GeminiService::buildEndpointUrl($candidateModel);

            $startTime = microtime(true);
            $ch = curl_init($endpoint);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, GeminiService::buildHeaders($key));
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            if (defined('CURLSSLOPT_NATIVE_CA')) {
                curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
            }

            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            @curl_close($ch);

            $lastLatency = round((microtime(true) - $startTime) * 1000);

            if ($error) {
                $lastError = "Connection failed for {$candidateModel}: {$error}";
                continue;
            }

            if ($httpCode === 200 && $response) {
                $resData = json_decode($response, true);
                $reply = $resData['candidates'][0]['content']['parts'][0]['text'] ?? 'Ready';
                return [
                    'success' => true,
                    'message' => "Successfully connected to Google Gemini ({$candidateModel}). Ping latency: {$lastLatency} ms.",
                    'model' => $candidateModel,
                    'latency_ms' => $lastLatency,
                    'response_sample' => trim($reply)
                ];
            }

            $resData = json_decode($response, true);
            $errDetail = $resData['error']['message'] ?? "HTTP Error {$httpCode}";
            $lastError = "API rejected request (HTTP {$httpCode}): {$errDetail}";

            if (!in_array($httpCode, [400, 404], true)) {
                break;
            }
        }

        return [
            'success' => false,
            'message' => $lastError,
            'latency_ms' => $lastLatency
        ];
    }

    /**
     * Exports database dump and provides download.
     */
    public function exportBackup(int $actorUserId, int $roleId, ?string $roleName = null): void
    {
        if (!SettingsAccessPolicy::canManageSensitive($roleId, $roleName)) {
            http_response_code(403);
            die("Unauthorized to export database backups.");
        }

        $sql = $this->model->exportDatabaseDump();
        $filename = "agap_backup_" . date('Ymd_His') . ".sql";

        // Save copy to storage/backups/
        $backupDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0755, true);
        }
        file_put_contents($backupDir . DIRECTORY_SEPARATOR . $filename, $sql);

        $this->audit->log($actorUserId, "Exported full database backup ({$filename})", 'Settings', null);

        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . strlen($sql));
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo $sql;
        exit;
    }

    /**
     * Category CRUD
     */
    public function saveCategory(array $data, int $actorUserId, int $roleId): array
    {
        if (!in_array($roleId, [1, 2], true)) {
            return ['success' => false, 'message' => 'Unauthorized to modify dispute categories.'];
        }
        $result = $this->model->saveCategory($data);
        if ($result['success']) {
            $catId = $result['category_id'] ?? 0;
            $this->audit->log($actorUserId, "Saved dispute category #{$catId} ({$data['category_name']})", 'Settings', $catId);
        }
        return $result;
    }

    public function deleteCategory(int $categoryId, int $actorUserId, int $roleId): array
    {
        if (!in_array($roleId, [1, 2], true)) {
            return ['success' => false, 'message' => 'Unauthorized to delete dispute categories.'];
        }
        $result = $this->model->deleteCategory($categoryId);
        if ($result['success']) {
            $this->audit->log($actorUserId, "Deleted or deactivated dispute category #{$categoryId}", 'Settings', $categoryId);
        }
        return $result;
    }

    /**
     * Personal Profile & Password
     */
    public function getUserProfile(int $userId): array
    {
        $profile = $this->model->getUserProfile($userId);
        if (!$profile) {
            return ['success' => false, 'message' => 'User profile not found.'];
        }
        return ['success' => true, 'profile' => $profile];
    }

    public function updateUserProfile(int $userId, array $data): array
    {
        $result = $this->model->updateUserProfile($userId, $data);
        if ($result['success']) {
            $this->audit->log($userId, 'Updated personal user profile', 'Settings', $userId);
        }
        return $result;
    }

    public function changeUserPassword(int $userId, string $curPass, string $newPass, string $confirmPass): array
    {
        if ($newPass !== $confirmPass) {
            return ['success' => false, 'message' => 'New password and password confirmation do not match.'];
        }
        $result = $this->model->updateUserPassword($userId, $curPass, $newPass);
        if ($result['success']) {
            $this->audit->log($userId, 'Changed account password', 'Settings', $userId);
        }
        return $result;
    }
}
