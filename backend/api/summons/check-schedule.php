<?php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../models/Summons.php';
require_once __DIR__ . '/../../models/Setting.php';
require_once __DIR__ . '/../../services/MediationDeadlineService.php';
require_once __DIR__ . '/../../services/OfficeLogisticsService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!isset($_SESSION['user_id'], $_SESSION['role_id']) || !in_array((int) $_SESSION['role_id'], [1, 2, 3], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized.']);
    exit;
}

$input = ($_SERVER['REQUEST_METHOD'] === 'POST') ? $_POST : $_GET;

$date = trim((string) ($input['date'] ?? ''));
$time = trim((string) ($input['time'] ?? ''));
$hearingType = trim((string) ($input['hearing_type'] ?? ($input['stage'] ?? 'Mediation')));
if (!in_array($hearingType, ['Mediation', 'Conciliation', 'Arbitration'], true)) {
    $hearingType = 'Mediation';
}
$complaintId = filter_var($input['complaint_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$caseId = filter_var($input['case_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$getWindow = !empty($input['get_window']) || !empty($input['window']);

$summons = new Summons();
$logisticsSvc = new OfficeLogisticsService();
$defaultVenue = $logisticsSvc->getConfiguredDefaultVenue($hearingType);
$medVenue = ($hearingType === 'Mediation')
    ? (trim((string) Setting::getSetting('mediation_venue', '')) ?: $defaultVenue)
    : $defaultVenue;
$venue = trim((string) ($input['venue'] ?? $defaultVenue)) ?: $defaultVenue;

    $rawMedDays = Setting::getSetting('mediation_day_of_week', 'Tue');
    $allowedMedDays = [];
    if (is_string($rawMedDays)) {
        $dec = json_decode($rawMedDays, true);
        $allowedMedDays = is_array($dec) ? $dec : array_filter(array_map('trim', explode(',', $rawMedDays)));
    } elseif (is_array($rawMedDays)) {
        $allowedMedDays = $rawMedDays;
    }
    if (empty($allowedMedDays)) {
        $allowedMedDays = ['Tue'];
    }
    $pluralMap = [
        'Mon' => 'Mondays', 'Tue' => 'Tuesdays', 'Wed' => 'Wednesdays',
        'Thu' => 'Thursdays', 'Fri' => 'Fridays', 'Sat' => 'Saturdays', 'Sun' => 'Sundays'
    ];
    $medDaysPlural = array_map(fn($d) => $pluralMap[$d] ?? $d, $allowedMedDays);
    $medDaysLabel = implode(', ', $medDaysPlural);
    $workStart = Setting::getSetting('working_hours_start', '08:00');
    $workEnd = Setting::getSetting('working_hours_end', '17:00');
    $medHoursStart = Setting::getSetting('mediation_hours_start', '13:00');
    $medHoursEnd = Setting::getSetting('mediation_hours_end', '16:30');
    $medDefaultDuration = (int) Setting::getSetting('mediation_default_duration_min', 45) ?: 45;
    $medMaxDuration = (int) Setting::getSetting('mediation_max_duration_min', 60) ?: 60;
    $concilDefaultDuration = (int) Setting::getSetting('conciliation_default_duration_min', 60) ?: 60;
    $concilMaxDuration = (int) Setting::getSetting('conciliation_max_duration_min', 90) ?: 90;
    $dailyCap = (int) Setting::getSetting('daily_hearing_capacity', 8) ?: 8;

$db = null;

if (!$caseId && $complaintId) {
    require_once __DIR__ . '/../../config/database.php';
    $db = (new Database())->connect();
    $stmt = $db->prepare('SELECT case_id FROM cases WHERE complaint_id = ?');
    $stmt->execute([$complaintId]);
    $caseId = (int) $stmt->fetchColumn() ?: null;
} elseif ($caseId && !$complaintId) {
    require_once __DIR__ . '/../../config/database.php';
    $db = (new Database())->connect();
    $stmt = $db->prepare('SELECT complaint_id FROM cases WHERE case_id = ?');
    $stmt->execute([$caseId]);
    $complaintId = (int) $stmt->fetchColumn() ?: null;
}

// 1. Build 15-working-day statutory window metadata if complaint_id or get_window is present
$windowMeta = null;
if ($complaintId || $getWindow) {
    if (!$db) {
        require_once __DIR__ . '/../../config/database.php';
        $db = (new Database())->connect();
    }
    $compCreatedAt = null;
    if ($complaintId) {
        $stmtComp = $db->prepare('SELECT created_at FROM complaints WHERE complaint_id = ?');
        $stmtComp->execute([$complaintId]);
        $compCreatedAt = $stmtComp->fetchColumn();
    }

    $todayStr = date('Y-m-d');
    $filingDateStr = $compCreatedAt ? substr($compCreatedAt, 0, 10) : $todayStr;
    $deadlineDateStr = MediationDeadlineService::calculateBusinessDays($filingDateStr, 15);
    $targetDate = !empty($input['target_date']) ? trim((string) $input['target_date']) : null;

    if ($targetDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $targetDate)) {
        // Target month mode: center window around target date's month
        $targetDt = new DateTimeImmutable($targetDate);
        $monthStart = $targetDt->format('Y-m-01');
        $monthEnd = $targetDt->format('Y-m-t');
        $rangeStart = $monthStart;
        $rangeEnd = date('Y-m-d', max(strtotime($monthEnd), strtotime($monthStart . ' +34 days')));
    } else {
        // Range to inspect: today (or filing date) up to 7 calendar days after statutory deadline
        $rangeStart = min($todayStr, $filingDateStr);
        $rangeEnd = date('Y-m-d', strtotime($deadlineDateStr . ' +7 days'));
    }

    $dailyCounts = $summons->getDailyHearingCountsInRange($rangeStart, $rangeEnd, $caseId, $hearingType);

    // Dynamically calculate slot capacity from operating hours & session duration in Settings
    $medStartMin = (int)date('H', strtotime($medHoursStart)) * 60 + (int)date('i', strtotime($medHoursStart));
    $medEndMin = (int)date('H', strtotime($medHoursEnd)) * 60 + (int)date('i', strtotime($medHoursEnd));
    $medDur = max(15, $medDefaultDuration);
    $dynamicMedSlots = 0;
    for ($m = $medStartMin; $m <= $medEndMin; $m += $medDur) {
        $dynamicMedSlots++;
    }
    $medMaxSlots = ($dynamicMedSlots > 0) ? min($dailyCap, $dynamicMedSlots) : $dailyCap;

    $workStartMin = (int)date('H', strtotime($workStart)) * 60 + (int)date('i', strtotime($workStart));
    $workEndMin = (int)date('H', strtotime($workEnd)) * 60 + (int)date('i', strtotime($workEnd));
    $concilDur = max(15, $concilDefaultDuration);
    $concilSlotList = [];
    for ($m = $workStartMin; $m <= $workEndMin - $concilDur; $m += $concilDur) {
        if ($m >= 720 && $m < 780) continue;
        $slotEnd = $m + $concilDur;
        if ($m < 720 && $slotEnd > 720) continue;
        if ($m >= 780 && $slotEnd > $workEndMin) continue;
        $startTimeSlot = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $endTimeSlot = sprintf('%02d:%02d', intdiv($slotEnd, 60), $slotEnd % 60);
        $concilSlotList[] = [
            'time' => $startTimeSlot,
            'end_time' => $endTimeSlot,
            'duration_minutes' => $concilDur,
            'label' => date('g:i', strtotime($startTimeSlot)) . ' - ' . date('g:i A', strtotime($endTimeSlot)),
        ];
    }
    $fullDayConcilSlots = count($concilSlotList);
    $concilMaxFull = min($dailyCap, $fullDayConcilSlots);

    $days = [];
    $cur = new DateTimeImmutable($rangeStart);
    $endDt = new DateTimeImmutable($rangeEnd);

    while ($cur <= $endDt) {
        $dStr = $cur->format('Y-m-d');
        $dayOfWeek = (int) $cur->format('N'); // 1 = Mon, 2 = Tue, ..., 7 = Sun
        $curDayCode = $cur->format('D');
        $isWeekend = ($dayOfWeek === 6 || $dayOfWeek === 7);
$isTuesday = ($dayOfWeek === 2);
        $isHoliday = MediationDeadlineService::isNonWorkingDay($cur);
        $isMedDay = in_array($curDayCode, $allowedMedDays, true);
        $booked = $isHoliday ? 0 : ($dailyCounts[$dStr] ?? 0);

        if (in_array($hearingType, ['Conciliation', 'Arbitration'], true)) {
            // Conciliation is restricted to Mon/Wed/Thu/Fri. Tuesdays are
            // reserved for formal mediation; capacity always derives from
            // settings and never from a hard-coded visual count.
            if ($isWeekend || $isHoliday || ($hearingType === 'Conciliation' && $curDayCode === 'Tue')) {
                $maxSlots = 0;
                $avail = 0;
                $isFull = true;
                $canSchedule = false;
            } else {
                $maxSlots = $concilMaxFull;
                $avail = max(0, $maxSlots - $booked);
                $isFull = ($booked >= $maxSlots);
                $canSchedule = ($dStr >= $todayStr) && !$isFull;
            }
        } else {
            // Mediation allowed only on configured mediation days (which may include Saturday if configured)
            $isSatBlocked = ($dayOfWeek === 6 && !$isMedDay);
            $isSunBlocked = ($dayOfWeek === 7);
            $canMediate = ($isMedDay && !$isSatBlocked && !$isSunBlocked && !$isHoliday);
            $maxSlots = $canMediate ? $medMaxSlots : 0;
            $avail = max(0, $maxSlots - $booked);
            $isFull = ($maxSlots > 0 && $booked >= $maxSlots);
            $isPast = ($dStr < $todayStr);
            $canSchedule = (!$isPast && !$isFull && $canMediate);
        }

        $days[$dStr] = [
            'date' => $dStr,
            'day_name' => $cur->format('D'),
            'day_num' => (int) $cur->format('j'),
            'month_name' => $cur->format('M'),
            'year' => (int) $cur->format('Y'),
            'booked' => $booked,
            'max' => $maxSlots,
            'available' => $avail,
            'is_fully_booked' => $isFull,
            'is_weekend' => $isWeekend,
            'is_tuesday_morning_only' => false,
            'is_non_working_day' => $isHoliday,
            'is_mediation_day' => $isMedDay,
            'is_non_mediation_day' => ($hearingType === 'Mediation' && !$isMedDay),
            'non_mediation_reason' => ($hearingType === 'Mediation' && !$isMedDay) ? "Not a designated mediation day. Formal mediation is held on: {$medDaysLabel}." : null,
            'is_past' => ($dStr < $todayStr),
            'is_outside_window' => false,
            'can_schedule' => $canSchedule
        ];

        $cur = $cur->modify('+1 day');
    }

    $dayNumMap = ['Sun' => 0, 'Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6];
    $windowMeta = [
        'filing_date' => $filingDateStr,
        'deadline_date' => $deadlineDateStr,
        'today' => $todayStr,
        'hearing_type' => $hearingType,
        'max_slots_per_day' => $hearingType === 'Mediation' ? $medMaxSlots : $concilMaxFull,
        'daily_slots' => $days,
        'settings' => [
            'mediation_days' => $allowedMedDays,
            'mediation_days_label' => $medDaysLabel,
            'mediation_day_numbers' => array_values(array_unique(array_filter(array_map(fn($d) => $dayNumMap[$d] ?? null, $allowedMedDays), fn($n) => $n !== null))),
            'working_hours_start' => $workStart,
            'working_hours_end' => $workEnd,
            'mediation_hours_start' => $medHoursStart,
            'mediation_hours_end' => $medHoursEnd,
            'mediation_venue' => $medVenue,
            'default_venue' => $defaultVenue,
            'mediation_default_duration_min' => $medDefaultDuration,
            'mediation_max_duration_min' => $medMaxDuration,
            'conciliation_default_duration_min' => $concilDefaultDuration,
            'conciliation_max_duration_min' => $concilMaxDuration,
            'conciliation_slots' => $concilSlotList,
            'daily_hearing_capacity' => $dailyCap,
            'effective_mediation_slots_per_day' => $medMaxSlots,
            'effective_conciliation_slots_per_day' => $concilMaxFull
        ]
    ];
}

// If no date was supplied but window was requested, return window immediately
if ($date === '' && $windowMeta !== null) {
    echo json_encode([
        'success' => true,
        'window' => $windowMeta
    ]);
    exit;
}

if ($date === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'A valid date (YYYY-MM-DD) is required.']);
    exit;
}

$dateObj = new DateTimeImmutable($date);
$dayOfWeek = (int) $dateObj->format('N');
$isWeekend = ($dayOfWeek === 6 || $dayOfWeek === 7);
$isTuesday = ($dayOfWeek === 2);
$isNonWorkingDay = MediationDeadlineService::isNonWorkingDay($dateObj);

$curDayCode = $dateObj->format('D');
$isCurMedDay = in_array($curDayCode, $allowedMedDays, true);

if ($hearingType === 'Mediation') {
    if (!$isCurMedDay) {
        echo json_encode([
            'success' => false,
            'has_conflict' => true,
            'is_invalid_day' => true,
            'message' => "Mediation hearings can only be scheduled on designated mediation days ({$medDaysLabel}).",
            'conflict' => [
                'message' => "Selected date ({$curDayCode}) is not a designated mediation day. Formal mediation hearings are held on {$medDaysLabel}."
            ],
            'window' => $windowMeta,
        ]);
        exit;
    }
    if ($time !== '') {
        $tsTime = strtotime($time);
        $timePart = ($tsTime !== false) ? date('H:i', $tsTime) : substr($time, 0, 5);
        $time = $timePart;
        if ($timePart < $medHoursStart || $timePart > $medHoursEnd) {
            $startFmt = date('g:i A', strtotime($medHoursStart));
            $endFmt = date('g:i A', strtotime($medHoursEnd));
            echo json_encode([
                'success' => false,
                'has_conflict' => true,
                'is_invalid_time' => true,
                'message' => "Mediation hearings must be scheduled between {$startFmt} and {$endFmt} (Operating window set in Settings).",
                'conflict' => [
                    'message' => "Selected time ({$time}) is outside the designated mediation hours ({$startFmt} – {$endFmt})."
                ],
                'window' => $windowMeta,
            ]);
            exit;
        }
    }
} elseif (in_array($hearingType, ['Conciliation', 'Arbitration'], true)) {
    if ($isWeekend || $isNonWorkingDay || ($hearingType === 'Conciliation' && $curDayCode === 'Tue')) {
        echo json_encode([
            'success' => false,
            'has_conflict' => true,
            'is_invalid_day' => true,
            'message' => $curDayCode === 'Tue'
                ? 'Conciliation hearings cannot be scheduled on Tuesdays; select Monday, Wednesday, Thursday, or Friday.'
                : 'Conciliation hearings cannot be scheduled on weekends or non-working holidays.',
            'conflict' => [
                'message' => $curDayCode === 'Tue'
                    ? 'Tuesday is reserved for formal mediation. Conciliation hearings are held on Monday, Wednesday, Thursday, and Friday.'
                    : 'Selected date is a ' . ($isWeekend ? 'weekend' : 'non-working holiday') . '.'
            ],
            'window' => $windowMeta,
        ]);
        exit;
    }
    if ($hearingType === 'Conciliation' && $curDayCode === 'Tue' && $time !== '') {
        $hourCheck = (int) date('H', strtotime($time));
        if ($hourCheck >= 12) {
            echo json_encode([
                'success' => false,
                'has_conflict' => true,
                'is_invalid_time' => true,
                'message' => "Tuesday afternoons (1:00 PM – 5:00 PM) are exclusively reserved for Punong Barangay Formal Mediation. Conciliation on Tuesdays is permitted in the morning only (8:00 AM – 12:00 PM).",
                'conflict' => [
                    'message' => "Tuesday afternoons are reserved for Formal Mediation. Please select a morning time (8:00 AM – 12:00 PM) or another weekday."
                ]
            ]);
            exit;
        }
    }
}

if (in_array($hearingType, ['Conciliation', 'Arbitration'], true)) {
    if ($isWeekend || $isNonWorkingDay || ($hearingType === 'Conciliation' && $curDayCode === 'Tue')) {
        $maxSlots = 0;
    } else {
        $maxSlots = $concilMaxFull;
    }
} else {
    $isSatBlocked = ($dayOfWeek === 6 && !$isCurMedDay);
    $isSunBlocked = ($dayOfWeek === 7);
    $maxSlots = ($isCurMedDay && !$isSatBlocked && !$isSunBlocked && !$isNonWorkingDay) ? $medMaxSlots : 0;
}

$scheduledMediations = ($isNonWorkingDay || $maxSlots <= 0)
    ? []
    : $summons->getScheduledHearingsForDate($date, $hearingType, $caseId);
$totalBooked = count($scheduledMediations);
$availableSlots = max(0, $maxSlots - $totalBooked);
$isFullyBooked = ($maxSlots > 0 && $totalBooked >= $maxSlots);

$isOutside15DayWindow = false;
$deadlineMessage = null;

$hasConflict = false;
$conflictData = null;

if ($hearingType === 'Conciliation' && $isTuesday) {
    $hasConflict = true;
    $conflictData = [
        'case_number' => '',
        'hearing_type' => 'Tuesday Blocked',
        'hearing_date' => $date,
        'start_time' => $time,
        'end_time' => '',
        'venue' => $venue,
        'message' => 'Tuesday is reserved for formal mediation. Conciliation hearings are held on Monday, Wednesday, Thursday, and Friday.'
    ];
} elseif ($hearingType === 'Mediation' && !$isCurMedDay) {
    $hasConflict = true;
    $conflictData = [
        'case_number' => '',
        'hearing_type' => 'Restricted Mediation Day',
        'hearing_date' => $date,
        'start_time' => '',
        'end_time' => '',
        'venue' => $venue,
        'message' => "Mediation hearings can only be held on designated mediation days ({$medDaysLabel}) according to Office Hours Settings."
    ];
} elseif ($isNonWorkingDay) {
    $hasConflict = true;
    $conflictData = [
        'case_number' => '',
        'hearing_type' => 'Holiday Restriction',
        'hearing_date' => $date,
        'start_time' => '',
        'end_time' => '',
        'venue' => $venue,
        'message' => 'The selected date is a declared holiday or non-working day. Mediation hearings cannot be scheduled.'
    ];
} elseif ($time !== '' && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $time)) {
    $timeMin = (int) date('H', strtotime($time)) * 60 + (int) date('i', strtotime($time));
    $workStartMin = (int)date('H', strtotime($workStart)) * 60 + (int)date('i', strtotime($workStart));
    $workEndMin = (int)date('H', strtotime($workEnd)) * 60 + (int)date('i', strtotime($workEnd));
    $medStartMin = (int)date('H', strtotime($medHoursStart)) * 60 + (int)date('i', strtotime($medHoursStart));
    $medEndMin = (int)date('H', strtotime($medHoursEnd)) * 60 + (int)date('i', strtotime($medHoursEnd));
    if ($hearingType === 'Mediation' && ($timeMin < $medStartMin || $timeMin > $medEndMin)) {
        $hasConflict = true;
        $conflictData = [
            'case_number' => '',
            'hearing_type' => 'Operating Hours Restriction',
            'hearing_date' => $date,
            'start_time' => $time,
            'end_time' => '',
            'venue' => $venue,
            'message' => "Mediation sessions must have target call times within the configured Mediation Session Window (" . date('g:i A', strtotime($medHoursStart)) . " – " . date('g:i A', strtotime($medHoursEnd)) . ")."
        ];
    } elseif (in_array($hearingType, ['Conciliation', 'Arbitration'], true)) {
        require_once __DIR__ . '/../../services/OfficeLogisticsService.php';
        $logisticsCheck = (new OfficeLogisticsService($db))->validateHearingSchedule(
            substr($date, 0, 10) . ' ' . substr($time, 0, 5) . ':00',
            $hearingType === 'Arbitration' ? $medDefaultDuration : $concilDefaultDuration,
            $hearingType
        );
        if (empty($logisticsCheck['valid'])) {
            $hasConflict = true;
            $conflictData = [
                'case_number' => '',
                'hearing_type' => 'Operating Hours Restriction',
                'hearing_date' => $date,
                'start_time' => $time,
                'end_time' => '',
                'venue' => $venue,
                'message' => $logisticsCheck['message']
            ];
        }
    }
    if (!$hasConflict) {
        $hearingDateTime = substr($date, 0, 10) . ' ' . substr($time, 0, 5) . ':00';
        $conflict = $summons->findMediationConflict($hearingDateTime, $venue, $caseId, null, $hearingType);
        if ($conflict) {
            $hasConflict = true;
            $conflictData = [
                'case_number' => $conflict['case_number'] ?? '',
                'hearing_type' => $conflict['hearing_type'] ?? 'Mediation',
                'hearing_date' => $conflict['hearing_date'],
                'start_time' => $conflict['start_time'] ?? date('g:i A', strtotime($conflict['hearing_date'])),
                'end_time' => $conflict['end_time'] ?? date('g:i A', strtotime($conflict['hearing_date'] . ' +' . ($hearingType === 'Conciliation' ? $concilDefaultDuration : $medDefaultDuration) . ' minutes')),
                'venue' => $conflict['venue'] ?? $venue,
                'queue_status' => $conflict['queue_status'] ?? '',
                'message' => $conflict['message'] ?? sprintf(
                    '⚠️ Schedule Conflict: A %s is already scheduled on %s (%s).',
                    $conflict['hearing_type'] ?? 'Mediation',
                    date('M j, Y g:i A', strtotime($conflict['hearing_date'])),
                    $conflict['venue'] ?? 'Barangay Hall'
                )
            ];
        }
    }
}

$capacityColor = ($maxSlots <= 0) ? 'slate' : (($totalBooked <= 4) ? 'green' : (($totalBooked <= 7) ? 'amber' : 'red'));
if ($isNonWorkingDay) {
    $capacityBadgeText = 'Official Non-Working Holiday — Closed for Scheduling';
    $capacityFeedback = 'Official non-working holiday — scheduling is closed for this date';
} elseif ($maxSlots <= 0) {
    $capacityBadgeText = $isWeekend ? 'Weekend — Closed for Scheduling' : 'Not a Designated Hearing Day';
    $capacityFeedback = 'No hearing slots configured for this date';
} else {
    $capacityBadgeText = ($isFullyBooked)
        ? sprintf('%d of %d daily %s slots booked — Date Fully Booked', $totalBooked, $maxSlots, strtolower($hearingType))
        : sprintf('%d of %d daily %s slots booked', $totalBooked, $maxSlots, strtolower($hearingType));
    $capacityFeedback = sprintf('%d of %d slots available for this date', $availableSlots, $maxSlots);
}

echo json_encode([
    'success' => true,
    'date' => $date,
    'is_tuesday' => in_array('Tue', $allowedMedDays, true),
    'is_mediation_day' => $isCurMedDay,
    'mediation_days' => $allowedMedDays,
    'mediation_days_label' => $medDaysLabel,
    'working_hours_start' => $workStart,
    'working_hours_end' => $workEnd,
    'mediation_hours_start' => $medHoursStart,
    'mediation_hours_end' => $medHoursEnd,
    'mediation_venue' => $medVenue,
    'default_venue' => $defaultVenue,
    'mediation_default_duration_min' => $medDefaultDuration,
    'mediation_max_duration_min' => $medMaxDuration,
    'conciliation_default_duration_min' => $concilDefaultDuration,
    'conciliation_max_duration_min' => $concilMaxDuration,
    'conciliation_slots' => $windowMeta['settings']['conciliation_slots'] ?? [],
    'daily_hearing_capacity' => $dailyCap,
    'total_booked' => $totalBooked,
    'max_slots' => $maxSlots,
    'available_slots' => $availableSlots,
    'is_fully_booked' => $isFullyBooked,
    'capacity_color' => $capacityColor,
    'capacity_badge_text' => $capacityBadgeText,
    'is_weekend' => $isWeekend,
    'is_non_working_day' => $isNonWorkingDay,
    'is_outside_window' => $isOutside15DayWindow,
    'deadline_message' => $deadlineMessage,
    'capacity_feedback' => $capacityFeedback,
    'scheduled_mediations' => $scheduledMediations,
    'has_conflict' => $hasConflict,
    'conflict' => $conflictData,
    'window' => $windowMeta
]);
