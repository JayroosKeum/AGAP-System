<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Paanyaya.php';
require_once __DIR__ . '/Setting.php';
require_once __DIR__ . '/../services/DocketScheduleService.php';
require_once __DIR__ . '/../services/SummonDeliveryService.php';
require_once __DIR__ . '/../services/PaanyayaPreparationService.php';
require_once __DIR__ . '/../services/PiiCryptoService.php';

class Report
{
    private $conn;
    private DocketScheduleService $docketScheduleService;
    private SummonDeliveryService $summonDeliveryService;

    public function __construct()
    {
        $this->conn = (new Database())->connect();
        $this->docketScheduleService = new DocketScheduleService($this->conn);
        $this->summonDeliveryService = new SummonDeliveryService($this->conn);
    }

    private function enrichHearingRows(array $rows): array
    {
        if (empty($rows)) {
            return [];
        }
        $partyStmt = $this->conn->prepare("
            SELECT cp.resident_id, cp.party_type,
                   TRIM(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name)) AS full_name,
                   COALESCE(ha.attendance_status, 'Pending') AS attendance_status
            FROM complaint_parties cp
            INNER JOIN residents r ON r.resident_id = cp.resident_id
            LEFT JOIN hearing_attendance ha ON ha.hearing_id = ? AND ha.resident_id = cp.resident_id
            WHERE cp.complaint_id = ?
            ORDER BY FIELD(cp.party_type, 'Complainant', 'Respondent', 'Witness'), r.last_name ASC, r.first_name ASC, cp.resident_id ASC
        ");

        foreach ($rows as &$row) {
            $row['record_type'] = 'hearing';
            $elig = $this->docketScheduleService->evaluateItemEligibility($row, 'hearing');
            $row['is_locked'] = $elig['is_locked'];
            $row['lock_code'] = $elig['lock_code'];
            $row['lock_reason'] = $elig['lock_reason'];

            $hearingId = (int) ($row['hearing_id'] ?? 0);
            $complaintId = (int) ($row['complaint_id'] ?? 0);
            $parties = [];
            $hasComplainant = false;
            $hasRespondent = false;
            $allComplainantsCheckedIn = true;
            $allRespondentsCheckedIn = true;

            if ($hearingId > 0 && $complaintId > 0) {
                $partyStmt->execute([$hearingId, $complaintId]);
                $parties = $partyStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($parties as &$party) {
                    $verif = $this->summonDeliveryService->verifyRecipientServiceForHearing(
                        $hearingId,
                        (int) $party['resident_id'],
                        (string) $party['party_type']
                    );
                    $party['service_verified'] = !empty($verif['verified']);
                    $party['service_status'] = $verif['status'] ?? 'Not Served';
                    $party['service_basis'] = $verif['basis'] ?? null;
                    $party['service_verification'] = $verif;

                    $isCheckedIn = in_array((string) ($party['attendance_status'] ?? ''), ['Present', 'Late'], true);
                    if ($party['party_type'] === 'Complainant') {
                        $hasComplainant = true;
                        if (!$isCheckedIn) {
                            $allComplainantsCheckedIn = false;
                        }
                    } elseif ($party['party_type'] === 'Respondent') {
                        $hasRespondent = true;
                        if (!$isCheckedIn) {
                            $allRespondentsCheckedIn = false;
                        }
                    }
                }
                unset($party);
            }

            if (!$hasComplainant) {
                $allComplainantsCheckedIn = in_array((string) ($row['complainant_attendance'] ?? ''), ['Present', 'Late'], true);
            }
            if (!$hasRespondent) {
                $allRespondentsCheckedIn = in_array((string) ($row['respondent_attendance'] ?? ''), ['Present', 'Late'], true);
            }

            $isCompleteAndReady = $allComplainantsCheckedIn && $allRespondentsCheckedIn;
            $row['parties'] = $parties;
            $row['complainant_checked_in'] = $allComplainantsCheckedIn;
            $row['respondent_checked_in'] = $allRespondentsCheckedIn;
            $row['is_complete_and_ready'] = $isCompleteAndReady;

            $qRaw = trim((string) ($row['queue_status'] ?? ''));
            if ($qRaw === '' || strcasecmp($qRaw, 'Waiting') === 0 || strcasecmp($qRaw, 'Ready') === 0) {
                $row['queue_status'] = $isCompleteAndReady ? 'Ready' : 'Waiting';
            }
        }
        unset($row);
        return PiiCryptoService::decryptPayload($rows);
    }

    private function enrichPaanyayaRows(array $rows): array
    {
        if (empty($rows)) {
            return [];
        }
        $paanyayaModel = new Paanyaya();
        $allWithWorkflow = $paanyayaModel->getAllPaanyayas();
        $workflowById = [];
        foreach ($allWithWorkflow as $w) {
            if (isset($w['paanyaya_id'])) {
                $workflowById[(int) $w['paanyaya_id']] = $w;
            }
        }
        foreach ($rows as &$row) {
            $pid = (int) ($row['paanyaya_id'] ?? 0);
            $row['raw_status'] = $row['status'] ?? 'Scheduled';
            if ($pid > 0 && isset($workflowById[$pid])) {
                $wf = $workflowById[$pid];
                $row['current_workflow_status'] = $wf['current_workflow_status'] ?? $row['status'];
                $row['status'] = $row['current_workflow_status'];
            }
            $row['record_type'] = 'paanyaya';
            $elig = $this->docketScheduleService->evaluateItemEligibility($row, 'paanyaya');
            $row['is_locked'] = $elig['is_locked'];
            $row['lock_code'] = $elig['lock_code'];
            $row['lock_reason'] = $elig['lock_reason'];
        }
        unset($row);
        return PiiCryptoService::decryptPayload($this->attachPreparedPaanyayaMetadata($rows));
    }

    private function attachPreparedPaanyayaMetadata(array $rows): array
    {
        $complaintIds = [];
        foreach ($rows as $row) {
            $cid = (int) ($row['complaint_id'] ?? ($row['escalated_to_complaint_id'] ?? 0));
            if ($cid > 0) {
                $complaintIds[$cid] = $cid;
            }
        }
        if (empty($complaintIds)) {
            foreach ($rows as &$row) {
                $row['is_prepared'] = false;
                $row['invitation_number'] = (int) ($row['attempt_number'] ?? $row['mediation_attempt'] ?? 1);
                $row['document_version'] = null;
                $row['prepared_document_version'] = null;
                $row['service_verified'] = false;
                $row['service_outcome'] = null;
                $row['has_dialogue_minutes'] = false;
                $row['dialogue_url'] = null;
            }
            unset($row);
            return $rows;
        }

        $ids = array_values($complaintIds);
        $ph = implode(',', array_fill(0, count($ids), '?'));

        $prepStmt = $this->conn->prepare(
            "SELECT p.complaint_id, p.invitation_number, p.appointment_at, p.venue, " . PaanyayaPreparationService::CURRENT_VERSION . " AS document_version
             FROM paanyaya_preparations p
             WHERE p.complaint_id IN ({$ph})
             ORDER BY p.complaint_id ASC, p.invitation_number DESC"
        );
        $prepStmt->execute($ids);
        $prepsByComplaint = [];
        foreach ($prepStmt->fetchAll(PDO::FETCH_ASSOC) as $prep) {
            $cid = (int) $prep['complaint_id'];
            $inv = (int) $prep['invitation_number'];
            $prepsByComplaint[$cid][$inv] = $prep;
        }

        $attStmt = $this->conn->prepare(
            "SELECT complaint_id, invitation_number, document_version, outcome, recorded_at
             FROM paanyaya_service_attempts
             WHERE complaint_id IN ({$ph})
             ORDER BY attempt_id DESC"
        );
        $attStmt->execute($ids);
        $latestAttemptByKey = [];
        foreach ($attStmt->fetchAll(PDO::FETCH_ASSOC) as $att) {
            $key = $att['complaint_id'] . ':' . $att['invitation_number'] . ':' . $att['document_version'];
            if (!isset($latestAttemptByKey[$key])) {
                $latestAttemptByKey[$key] = $att;
            }
        }

        $sessStmt = $this->conn->prepare(
            "SELECT session_id, complaint_id, attempt_number
             FROM paanyaya_sessions
             WHERE complaint_id IN ({$ph})
             ORDER BY session_id DESC"
        );
        $sessStmt->execute($ids);
        $sessionsByKey = [];
        foreach ($sessStmt->fetchAll(PDO::FETCH_ASSOC) as $sess) {
            $key = $sess['complaint_id'] . ':' . $sess['attempt_number'];
            if (!isset($sessionsByKey[$key])) {
                $sessionsByKey[$key] = (int) $sess['session_id'];
            }
        }

        $minStmt = $this->conn->prepare(
            "SELECT complaint_id, stage_type
             FROM paanyaya_minutes
             WHERE complaint_id IN ({$ph})"
        );
        $minStmt->execute($ids);
        $minutesByKey = [];
        foreach ($minStmt->fetchAll(PDO::FETCH_ASSOC) as $min) {
            $minutesByKey[$min['complaint_id'] . ':' . $min['stage_type']] = true;
        }

        foreach ($rows as &$row) {
            $cid = (int) ($row['complaint_id'] ?? ($row['escalated_to_complaint_id'] ?? 0));
            $rowAttempt = (int) ($row['attempt_number'] ?? $row['mediation_attempt'] ?? 1);
            $compPreps = $cid > 0 ? ($prepsByComplaint[$cid] ?? []) : [];

            if (empty($compPreps)) {
                $row['is_prepared'] = false;
                $row['invitation_number'] = $rowAttempt > 0 ? $rowAttempt : 1;
                $row['document_version'] = null;
                $row['prepared_document_version'] = null;
                $row['service_verified'] = false;
                $row['service_outcome'] = null;
                $row['has_dialogue_minutes'] = !empty($minutesByKey[$cid . ':Paanyaya ' . $row['invitation_number']]);
                $row['dialogue_url'] = $cid > 0 ? ('../complaints/complaint-details.php?id=' . $cid . '#paanyaya-dialogue-' . $row['invitation_number']) : null;
                continue;
            }

            $prep = $compPreps[$rowAttempt] ?? reset($compPreps);
            $inv = (int) $prep['invitation_number'];
            $docVer = (string) ($prep['document_version'] ?? '');
            $attKey = $cid . ':' . $inv . ':' . $docVer;
            $latestAtt = $latestAttemptByKey[$attKey] ?? null;

            $row['is_prepared'] = true;
            $row['invitation_number'] = $inv;
            $row['document_version'] = $docVer !== '' ? $docVer : null;
            $row['prepared_document_version'] = $row['document_version'];
            $row['service_outcome'] = $latestAtt['outcome'] ?? null;
            $row['service_verified'] = ($latestAtt['outcome'] ?? null) === 'Delivered';
            $row['has_dialogue_minutes'] = !empty($minutesByKey[$cid . ':Paanyaya ' . $inv]);
            $row['dialogue_url'] = '../complaints/complaint-details.php?id=' . $cid . '#paanyaya-dialogue-' . $inv;
            if (empty($row['session_id']) && isset($sessionsByKey[$cid . ':' . $inv])) {
                $row['session_id'] = $sessionsByKey[$cid . ':' . $inv];
            }
        }
        unset($row);

        return $rows;
    }

    private static function sortCalendarItems(array &$items): void
    {
        usort($items, static function (array $a, array $b): int {
            $dateA = substr((string) ($a['hearing_date'] ?? ''), 0, 10);
            $dateB = substr((string) ($b['hearing_date'] ?? ''), 0, 10);
            if ($dateA !== $dateB) {
                return strcmp($dateA, $dateB);
            }
            $orderA = (int) ($a['queue_order'] ?? 0);
            $orderB = (int) ($b['queue_order'] ?? 0);
            $normOrderA = $orderA > 0 ? $orderA : 9999;
            $normOrderB = $orderB > 0 ? $orderB : 9999;
            if ($normOrderA !== $normOrderB) {
                return $normOrderA <=> $normOrderB;
            }
            return strcmp((string) ($a['hearing_date'] ?? ''), (string) ($b['hearing_date'] ?? ''));
        });
    }

    public function dashboardStats(string $period = 'all', ?string $startDate = null, ?string $endDate = null): array
    {
        $today = date('Y-m-d');
        // A seven-calendar-day window includes today plus the following six
        // days. Using +7 made the "Next 7 calendar days" card count eight.
        $nextSevenDays = date('Y-m-d', strtotime('+6 days'));

        if ($period === 'all' || !$startDate || !$endDate) {
            $statusRows = $this->conn->query(
                'SELECT c.case_status AS status, COUNT(*) AS total
                 FROM cases c
                 INNER JOIN complaints co ON co.complaint_id = c.complaint_id
                 WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL
                 GROUP BY c.case_status
                 ORDER BY total DESC, c.case_status ASC'
            )->fetchAll(PDO::FETCH_ASSOC);

            $todayHearings = $this->conn->prepare(
                "SELECT h.hearing_id, h.hearing_type, h.hearing_date, h.venue, h.status, h.queue_status,
                        h.actual_start_time, h.actual_end_time, h.attendance_recorded_at, h.presiding_officer_id, h.updated_at,
                        h.complainant_attendance, h.respondent_attendance, h.attendance_notes, h.mediation_attempt, COALESCE(h.queue_order, 0) AS queue_order,
                        c.case_id, c.case_number, c.case_status, co.complaint_id, co.intake_reference, co.complaint_number, co.complaint_title, co.narrative,
                        cat.category_name,
                        TRIM(CONCAT_WS(' ', po.first_name, po.last_name)) AS presiding_officer_name,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                        ), '') AS complainant_names,
                        COALESCE((
                            SELECT COALESCE(
                                MAX(CASE WHEN u.username LIKE 'RES-TMN-%' THEN u.username END),
                                CONCAT('RES-TMN-', LPAD(MIN(r.resident_id), 5, '0'))
                            )
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            LEFT JOIN resident_user_profiles rup ON rup.resident_id = r.resident_id
                            LEFT JOIN users u ON u.user_id = rup.user_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                        ), '') AS complainant_handle,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                        ), '') AS respondent_names
                 FROM hearings h
                 INNER JOIN cases c ON c.case_id = h.case_id
                 INNER JOIN complaints co ON co.complaint_id = c.complaint_id
                 LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
                 LEFT JOIN users po ON po.user_id = h.presiding_officer_id
                 WHERE DATE(h.hearing_date) = ?
                   AND c.deleted_at IS NULL AND co.deleted_at IS NULL
                   AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled')
                   AND h.status <> 'Completed'
                   AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
                   AND NOT EXISTS (
                       SELECT 1 FROM hearings nh
                       WHERE nh.rescheduled_from_id = h.hearing_id
                         AND nh.status NOT IN ('Cancelled', 'Office Cancelled')
                   )
                 ORDER BY CASE WHEN COALESCE(h.queue_order, 0) > 0 THEN h.queue_order ELSE 9999 END ASC, h.hearing_date ASC"
            );
            $todayHearings->execute([$today]);
            $todayHearingItems = $this->enrichHearingRows($todayHearings->fetchAll(PDO::FETCH_ASSOC));

            // Paanyaya sessions (Stage 0 Informal Dialogues - prioritize today & scheduled, include all in All Time mode)
            $todayPaanyayas = $this->conn->prepare(
                "SELECT p.paanyaya_id, p.complaint_id, p.escalated_to_complaint_id, p.complainant_name, p.invitee_name,
                        p.scheduled_date, p.scheduled_time, p.status, p.venue, p.salaysay AS reason, COALESCE(p.queue_order, ps.queue_order, 0) AS queue_order,
                        p.attendance_recorded_at, p.updated_at,
                        co.complaint_number, co.complaint_title,
                        COALESCE(ps.session_id, 0) AS session_id,
                        COALESCE(ps.attempt_number, p.attempt_number, 1) AS attempt_number,
                        COALESCE(ps.complainant_attended, p.complainant_attended, 'Absent') AS complainant_attended,
                        COALESCE(ps.respondent_attended, p.invitee_attended, 'Absent') AS respondent_attended,
                        ps.actual_start_time, ps.actual_end_time, ps.presiding_officer_ids,
                        ps.session_outcome,
                        ps.queue_status AS session_queue_status
                 FROM paanyayas p
                 LEFT JOIN complaints co ON co.complaint_id = COALESCE(NULLIF(p.complaint_id, 0), p.escalated_to_complaint_id)
                 LEFT JOIN paanyaya_sessions ps ON ps.complaint_id = p.complaint_id AND ps.scheduled_date = p.scheduled_date
                 WHERE p.status NOT IN ('Completed', 'Cancelled', 'Resolved', 'Unresolved', 'Escalated')
                   AND (co.complaint_id IS NULL OR co.deleted_at IS NULL)
                   AND (ps.session_id IS NULL OR COALESCE(ps.queue_status, 'Waiting') <> 'Concluded')
                 ORDER BY
                     CASE
                         WHEN p.scheduled_date = ? THEN 0
                         WHEN p.status IN ('Scheduled', 'Pending') THEN 1
                         ELSE 2
                     END,
                     CASE WHEN COALESCE(p.queue_order, 0) > 0 THEN p.queue_order ELSE 9999 END ASC,
                     p.scheduled_date DESC,
                     p.scheduled_time ASC,
                     p.paanyaya_id DESC
                "
            );
            $todayPaanyayas->execute([$today]);
            $paanyayaItems = $this->enrichPaanyayaRows($todayPaanyayas->fetchAll(PDO::FETCH_ASSOC));

            $deadlineCases = $this->conn->prepare(
                "SELECT case_id, case_number, case_status, mediation_deadline_date
                 FROM cases
                 WHERE case_status IN ('Mediation', 'Conciliation')
                   AND mediation_deadline_date IS NOT NULL
                   AND mediation_deadline_date <= ?
                 ORDER BY mediation_deadline_date ASC
                "
            );
            $deadlineCases->execute([$nextSevenDays]);
            $deadlineRows = $deadlineCases->fetchAll(PDO::FETCH_ASSOC);

            $deadlineCount = $this->conn->prepare(
                "SELECT COUNT(*) FROM cases
                 WHERE case_status IN ('Mediation', 'Conciliation')
                   AND mediation_deadline_date IS NOT NULL
                   AND mediation_deadline_date <= ?"
            );
            $deadlineCount->execute([$nextSevenDays]);

            $hearingCountToday = $this->conn->prepare(
                "SELECT COUNT(*) FROM hearings
                 WHERE DATE(hearing_date) = ?
                   AND status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
                   AND COALESCE(queue_status, 'Waiting') <> 'Concluded'"
            );
            $hearingCountToday->execute([$today]);

            $hearingCountWeek = $this->conn->prepare(
                "SELECT COUNT(*) FROM hearings
                 WHERE DATE(hearing_date) BETWEEN ? AND ?
                   AND status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
                   AND COALESCE(queue_status, 'Waiting') <> 'Concluded'"
            );
            $hearingCountWeek->execute([$today, $nextSevenDays]);

            $casesStmt = $this->conn->query(
                "SELECT c.case_id, c.case_number, c.case_type, c.case_status, c.docket_date,
                        co.complaint_id, co.intake_reference, co.complaint_number, co.complaint_title, co.narrative,
                        cat.category_name,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                        ), '') AS complainant_names,
                        COALESCE((
                            SELECT COALESCE(
                                MAX(CASE WHEN u.username LIKE 'RES-TMN-%' THEN u.username END),
                                CONCAT('RES-TMN-', LPAD(MIN(r.resident_id), 5, '0'))
                            )
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            LEFT JOIN resident_user_profiles rup ON rup.resident_id = r.resident_id
                            LEFT JOIN users u ON u.user_id = rup.user_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                        ), '') AS complainant_handle,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                        ), '') AS respondent_names,
                        (
                            SELECT h.hearing_date
                            FROM hearings h
                            WHERE h.case_id = c.case_id
                              AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
                              AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
                            ORDER BY h.hearing_date ASC
                            LIMIT 1
                        ) AS next_hearing_date,
                        (
                            SELECT h.hearing_type
                            FROM hearings h
                            WHERE h.case_id = c.case_id
                              AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
                              AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
                            ORDER BY h.hearing_date ASC
                            LIMIT 1
                        ) AS next_hearing_type,
                        (
                            SELECT h.status
                            FROM hearings h
                            WHERE h.case_id = c.case_id
                              AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
                              AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
                            ORDER BY h.hearing_date ASC
                            LIMIT 1
                        ) AS next_hearing_status,
                        (
                            SELECT sd.delivery_status
                            FROM summon_deliveries sd
                            WHERE sd.case_id = c.case_id
                            ORDER BY sd.delivery_id DESC
                            LIMIT 1
                        ) AS latest_summons_status
                 FROM cases c
                 INNER JOIN complaints co ON co.complaint_id = c.complaint_id
                 LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
                 WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL
                 ORDER BY c.docket_date DESC, c.case_id DESC"
            );
            $casesList = $casesStmt->fetchAll(PDO::FETCH_ASSOC);

            $calendarHearingsStmt = $this->conn->query(
                "SELECT h.hearing_id, h.hearing_type, h.hearing_date, h.venue, h.status, h.queue_status,
                        h.actual_start_time, h.actual_end_time, h.attendance_recorded_at, h.presiding_officer_id, h.updated_at,
                        h.complainant_attendance, h.respondent_attendance, h.attendance_notes, h.mediation_attempt, COALESCE(h.queue_order, 0) AS queue_order,
                        c.case_id, c.case_number, c.case_status, co.complaint_id, co.complaint_title,
                        TRIM(CONCAT_WS(' ', po.first_name, po.last_name)) AS presiding_officer_name,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                        ), '') AS complainant_names,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                        ), '') AS respondent_names
                 FROM hearings h
                 INNER JOIN cases c ON c.case_id = h.case_id
                 INNER JOIN complaints co ON co.complaint_id = c.complaint_id
                 LEFT JOIN users po ON po.user_id = h.presiding_officer_id
                 WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL
                   AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
                   AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
                   AND NOT EXISTS (
                       SELECT 1 FROM hearings nh
                       WHERE nh.rescheduled_from_id = h.hearing_id
                         AND nh.status NOT IN ('Cancelled', 'Office Cancelled')
                   )
                 ORDER BY h.hearing_date ASC"
            );
            $calendarHearings = $this->enrichHearingRows($calendarHearingsStmt->fetchAll(PDO::FETCH_ASSOC));
            // Calendar markers represent active scheduled sessions: formal
            // hearings plus the current Paanyaya session for a dispute.
            // Completed/replaced Paanyaya attempts are filtered by the helper.
            $calendarHearings = array_merge($calendarHearings, $this->getCalendarPaanyayaItems());
            self::sortCalendarItems($calendarHearings);

            $walkinsTodayStmt = $this->conn->prepare(
                "SELECT (
                    (SELECT COUNT(*) FROM complaints WHERE deleted_at IS NULL AND DATE(created_at) = ?)
                    +
                    (SELECT COUNT(*) FROM paanyayas WHERE DATE(created_at) = ? AND (complaint_id IS NULL OR complaint_id = 0) AND (escalated_to_complaint_id IS NULL OR escalated_to_complaint_id = 0))
                )"
            );
            $walkinsTodayStmt->execute([$today, $today]);
            $walkinsToday = (int) $walkinsTodayStmt->fetchColumn();

            $totalPaanyaya = (int) $this->conn->query('
                SELECT (
                    (SELECT COUNT(*) FROM paanyayas)
                    +
                    (SELECT COUNT(*) FROM complaints WHERE deleted_at IS NULL AND (status LIKE "Pre-Docketed%" OR status LIKE "Paanyaya%") AND complaint_id NOT IN (
                        SELECT complaint_id FROM paanyayas WHERE complaint_id IS NOT NULL
                        UNION
                        SELECT escalated_to_complaint_id FROM paanyayas WHERE escalated_to_complaint_id IS NOT NULL
                    ))
                )
            ')->fetchColumn();

            $activePaanyayaOnly = (int) $this->conn->query('
                SELECT (
                    (SELECT COUNT(*) FROM paanyayas WHERE status IN ("Scheduled", "Pending"))
                    +
                    (SELECT COUNT(*) FROM complaints WHERE deleted_at IS NULL AND (status LIKE "Pre-Docketed%" OR status LIKE "Paanyaya%") AND complaint_id NOT IN (
                        SELECT complaint_id FROM paanyayas WHERE complaint_id IS NOT NULL
                        UNION
                        SELECT escalated_to_complaint_id FROM paanyayas WHERE escalated_to_complaint_id IS NOT NULL
                    ))
                )
            ')->fetchColumn();
            $activePaanyaya = $activePaanyayaOnly > 0 ? $activePaanyayaOnly : $totalPaanyaya;

            $pendingForms = (int) $this->conn->query("SELECT COUNT(DISTINCT c.case_id) FROM cases c LEFT JOIN summon_deliveries sd ON sd.case_id = c.case_id WHERE c.deleted_at IS NULL AND c.case_status IN ('Mediation', 'Conciliation') AND (sd.delivery_id IS NULL OR sd.delivery_status = 'Pending')")->fetchColumn();
            $mediationOnlyCases = (int) $this->conn->query("SELECT COUNT(*) FROM cases WHERE deleted_at IS NULL AND case_status = 'Mediation'")->fetchColumn();
            $pangkatConciliations = (int) $this->conn->query("SELECT COUNT(*) FROM cases WHERE deleted_at IS NULL AND case_status = 'Conciliation'")->fetchColumn();
            $activeMediationsTotal = (int) $this->conn->query("SELECT COUNT(*) FROM cases WHERE deleted_at IS NULL AND case_status IN ('Mediation', 'Conciliation')")->fetchColumn();
            $activeUsers = (int) $this->conn->query("SELECT COUNT(*) FROM users WHERE status = 'Active'")->fetchColumn();

            $settledCasesTotal = (int) $this->conn->query(
                "SELECT COUNT(DISTINCT c.case_id) FROM cases c
                 LEFT JOIN settlements s ON s.case_id = c.case_id
                 WHERE c.deleted_at IS NULL AND (c.case_status IN ('Settled', 'Arbitration Award') OR s.settlement_date IS NOT NULL)"
            )->fetchColumn();

            $cfaCasesTotal = (int) $this->conn->query(
                "SELECT COUNT(DISTINCT c.case_id) FROM cases c
                 LEFT JOIN cfa_records cf ON cf.case_id = c.case_id
                 WHERE c.deleted_at IS NULL AND (c.case_status = 'CFA Issued' OR cf.issuance_date IS NOT NULL)"
            )->fetchColumn();

            $archivedCasesTotal = (int) $this->conn->query(
                "SELECT COUNT(*) FROM cases
                 WHERE deleted_at IS NULL AND (case_status = 'Archived' OR archived_date IS NOT NULL)"
            )->fetchColumn();

            $auditStmt = $this->conn->query(
                "SELECT a.audit_id, a.action, a.module_name, a.affected_record, a.audit_date,
                        COALESCE(NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.username, 'System') AS user_name,
                        COALESCE(r.role_name, 'Staff') AS role_name,
                        COALESCE(
                            CASE WHEN a.module_name = 'Complaints' THEN COALESCE(NULLIF(co.intake_reference, ''), co.complaint_number) END,
                            CASE WHEN a.module_name = 'Cases' THEN cs.case_number END
                        ) AS target_reference
                 FROM audit_trails a
                 LEFT JOIN users u ON u.user_id = a.user_id
                 LEFT JOIN roles r ON r.role_id = u.role_id
                 LEFT JOIN complaints co ON a.module_name = 'Complaints' AND co.complaint_id = a.affected_record
                 LEFT JOIN cases cs ON a.module_name = 'Cases' AND cs.case_id = a.affected_record
                 ORDER BY a.audit_date DESC, a.audit_id DESC
                 LIMIT 20"
            );
            $auditFeed = $this->deduplicateAuditRows($auditStmt ? $auditStmt->fetchAll(PDO::FETCH_ASSOC) : []);

            $totalCasesAll = (int) $this->conn->query('SELECT COUNT(*) FROM cases')->fetchColumn();
            $pendingReviewCount = (int) $this->conn->query("SELECT COUNT(*) FROM complaints WHERE status IN ('Under Review', 'Needs Information')")->fetchColumn();
            $bpsoPendingCount = (int) $this->conn->query(
                "SELECT COUNT(*) FROM complaints
                 WHERE is_draft = 0 AND deleted_at IS NULL
                   AND bpso_status IN ('Pending BPSO Review', 'Needs Clarification')"
            )->fetchColumn();
            $lisoPendingCount = (int) $this->conn->query(
                "SELECT COUNT(*) FROM complaints c
                 WHERE c.deleted_at IS NULL AND c.is_draft = 0
                   AND c.status IN ('Submitted', 'Filed', 'Under Review')
                   AND COALESCE(c.bpso_status, 'Endorsed to LISO') = 'Endorsed to LISO'
                   AND c.screening_decision IN ('Pending', 'Needs Information')
                   AND NOT EXISTS (
                       SELECT 1 FROM cases cs
                       WHERE cs.complaint_id = c.complaint_id AND cs.deleted_at IS NULL
                   )"
            )->fetchColumn();
            $auditTotal = (int) $this->conn->query('SELECT COUNT(*) FROM audit_trails')->fetchColumn();
            $clerkExtra = $this->buildClerkDashboardData($totalCasesAll, $settledCasesTotal);

            return array_merge([
                'total_cases' => $totalCasesAll,
                'settled_cases' => $settledCasesTotal,
                'cfa_cases' => $cfaCasesTotal,
                'archived_cases' => $archivedCasesTotal,
                'pending_review' => $pendingReviewCount,
                'bpso_pending' => $bpsoPendingCount,
                'liso_pending' => $lisoPendingCount,
                'audit_total' => $auditTotal,
                'paanyaya_complaints' => $totalPaanyaya,
                'draft_complaints' => 0,
                'hearings_today' => (int) $hearingCountToday->fetchColumn(),
                'hearings_this_week' => (int) $hearingCountWeek->fetchColumn(),
                'active_mediations' => $activeMediationsTotal,
                'mediation_cases' => $mediationOnlyCases,
                'pangkat_conciliations' => $pangkatConciliations,
                'active_users' => $activeUsers,
                'walkins_today' => $walkinsToday,
                'active_paanyaya' => $activePaanyaya,
                'pending_forms' => $pendingForms,
                'audit_feed' => $auditFeed,
                'deadlines_due' => (int) $deadlineCount->fetchColumn(),
                'today_hearings' => $todayHearingItems,
                'today_paanyayas' => $paanyayaItems,
                'calendar_hearings' => $calendarHearings,
                'mediation_deadlines' => $deadlineRows,
                'status_totals' => $statusRows,
                'cases' => $casesList,
                'analytics' => $this->getAnalyticsSummary(),
                'captain_summary' => $this->buildCaptainSummary(null, null, $totalCasesAll, $settledCasesTotal, $mediationOnlyCases, $pendingReviewCount),
            ], $clerkExtra);
        }

        // Period-filtered queries
        $params = [$startDate, $endDate];

        $statusStmt = $this->conn->prepare(
            'SELECT c.case_status AS status, COUNT(*) AS total
             FROM cases c
             INNER JOIN complaints co ON co.complaint_id = c.complaint_id
             WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL AND c.docket_date BETWEEN ? AND ?
             GROUP BY c.case_status
             ORDER BY total DESC, c.case_status ASC'
        );
        $statusStmt->execute($params);
        $statusRows = $statusStmt->fetchAll(PDO::FETCH_ASSOC);

        $hearingsStmt = $this->conn->prepare(
            "SELECT h.hearing_id, h.hearing_type, h.hearing_date, h.venue, h.status, h.queue_status,
                        h.actual_start_time, h.actual_end_time, h.attendance_recorded_at, h.presiding_officer_id, h.updated_at,
                        h.complainant_attendance, h.respondent_attendance, h.attendance_notes, h.mediation_attempt, COALESCE(h.queue_order, 0) AS queue_order,
                        c.case_id, c.case_number, c.case_status, co.complaint_id, co.complaint_title,
                        TRIM(CONCAT_WS(' ', po.first_name, po.last_name)) AS presiding_officer_name,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                        ), '') AS complainant_names,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                        ), '') AS respondent_names
             FROM hearings h
             INNER JOIN cases c ON c.case_id = h.case_id
             INNER JOIN complaints co ON co.complaint_id = c.complaint_id
             LEFT JOIN users po ON po.user_id = h.presiding_officer_id
             WHERE DATE(h.hearing_date) BETWEEN ? AND ?
               AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled')
               AND h.status <> 'Completed'
               AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
               AND NOT EXISTS (
                   SELECT 1 FROM hearings nh
                   WHERE nh.rescheduled_from_id = h.hearing_id
                     AND nh.status NOT IN ('Cancelled', 'Office Cancelled')
               )
             ORDER BY CASE WHEN COALESCE(h.queue_order, 0) > 0 THEN h.queue_order ELSE 9999 END ASC, h.hearing_date ASC"
        );
        $hearingsStmt->execute($params);
        $periodHearings = $this->enrichHearingRows($hearingsStmt->fetchAll(PDO::FETCH_ASSOC));

        // Period Paanyayas
        $paanyayasStmt = $this->conn->prepare(
            "SELECT p.paanyaya_id, p.complaint_id, p.escalated_to_complaint_id, p.complainant_name, p.invitee_name,
                    p.scheduled_date, p.scheduled_time, p.status, p.venue, p.salaysay AS reason, COALESCE(p.queue_order, ps.queue_order, 0) AS queue_order,
                    p.attendance_recorded_at, p.updated_at,
                    co.complaint_number, co.complaint_title,
                    COALESCE(ps.session_id, 0) AS session_id,
                    COALESCE(ps.attempt_number, p.attempt_number, 1) AS attempt_number,
                    COALESCE(ps.complainant_attended, p.complainant_attended, 'Absent') AS complainant_attended,
                    COALESCE(ps.respondent_attended, p.invitee_attended, 'Absent') AS respondent_attended,
                    ps.actual_start_time, ps.actual_end_time, ps.presiding_officer_ids,
                    ps.session_outcome,
                    ps.queue_status AS session_queue_status
             FROM paanyayas p
             LEFT JOIN complaints co ON co.complaint_id = COALESCE(NULLIF(p.complaint_id, 0), p.escalated_to_complaint_id)
             LEFT JOIN paanyaya_sessions ps ON ps.complaint_id = p.complaint_id AND ps.scheduled_date = p.scheduled_date
             WHERE (p.scheduled_date BETWEEN ? AND ? OR DATE(p.created_at) BETWEEN ? AND ?)
               AND p.status NOT IN ('Completed', 'Cancelled', 'Resolved', 'Unresolved', 'Escalated')
               AND (ps.session_id IS NULL OR COALESCE(ps.queue_status, 'Waiting') <> 'Concluded')
             ORDER BY CASE WHEN COALESCE(p.queue_order, 0) > 0 THEN p.queue_order ELSE 9999 END ASC, p.scheduled_date DESC, p.scheduled_time ASC, p.paanyaya_id DESC
            "
        );
        $paanyayasStmt->execute([$startDate, $endDate, $startDate, $endDate]);
        $periodPaanyayas = $this->enrichPaanyayaRows($paanyayasStmt->fetchAll(PDO::FETCH_ASSOC));

        $deadlineStmt = $this->conn->prepare(
            "SELECT case_id, case_number, case_status, mediation_deadline_date
             FROM cases
             WHERE case_status IN ('Mediation', 'Conciliation')
               AND mediation_deadline_date IS NOT NULL
               AND mediation_deadline_date BETWEEN ? AND ?
             ORDER BY mediation_deadline_date ASC"
        );
        $deadlineStmt->execute($params);
        $deadlineRows = $deadlineStmt->fetchAll(PDO::FETCH_ASSOC);

        $totalCasesStmt = $this->conn->prepare("SELECT COUNT(*) FROM cases WHERE deleted_at IS NULL AND docket_date BETWEEN ? AND ?");
        $totalCasesStmt->execute($params);

        $settledStmt = $this->conn->prepare(
            "SELECT COUNT(DISTINCT c.case_id) FROM cases c
             LEFT JOIN settlements s ON s.case_id = c.case_id
             WHERE c.deleted_at IS NULL
               AND (c.case_status IN ('Settled', 'Arbitration Award') OR s.settlement_date IS NOT NULL)
               AND (c.docket_date BETWEEN ? AND ? OR s.settlement_date BETWEEN ? AND ?)"
        );
        $settledStmt->execute([$startDate, $endDate, $startDate, $endDate]);

        $cfaStmt = $this->conn->prepare(
            "SELECT COUNT(DISTINCT c.case_id) FROM cases c
             LEFT JOIN cfa_records cf ON cf.case_id = c.case_id
             WHERE c.deleted_at IS NULL
               AND (c.case_status = 'CFA Issued' OR cf.issuance_date IS NOT NULL)
               AND (c.docket_date BETWEEN ? AND ? OR cf.issuance_date BETWEEN ? AND ?)"
        );
        $cfaStmt->execute([$startDate, $endDate, $startDate, $endDate]);

        $archivedStmt = $this->conn->prepare(
            "SELECT COUNT(*) FROM cases
             WHERE deleted_at IS NULL
               AND (case_status = 'Archived' OR archived_date IS NOT NULL)
               AND (docket_date BETWEEN ? AND ? OR (archived_date IS NOT NULL AND archived_date BETWEEN ? AND ?))"
        );
        $archivedStmt->execute([$startDate, $endDate, $startDate, $endDate]);

        $pendingReviewStmt = $this->conn->prepare(
            "SELECT COUNT(*) FROM complaints
             WHERE deleted_at IS NULL
               AND status IN ('Under Review', 'Needs Information')
               AND DATE(created_at) BETWEEN ? AND ?"
        );
        $pendingReviewStmt->execute($params);

        $paanyayaStmt = $this->conn->prepare('
            SELECT (
                (SELECT COUNT(*) FROM paanyayas WHERE (scheduled_date BETWEEN ? AND ? OR DATE(created_at) BETWEEN ? AND ?))
                +
                (SELECT COUNT(*) FROM complaints WHERE (status LIKE "Pre-Docketed%" OR status LIKE "Paanyaya%") AND DATE(created_at) BETWEEN ? AND ? AND complaint_id NOT IN (
                    SELECT complaint_id FROM paanyayas WHERE complaint_id IS NOT NULL
                    UNION
                    SELECT escalated_to_complaint_id FROM paanyayas WHERE escalated_to_complaint_id IS NOT NULL
                ))
            )
        ');
        $paanyayaStmt->execute([$startDate, $endDate, $startDate, $endDate, $startDate, $endDate]);
        $totalPeriodPaanyaya = (int) $paanyayaStmt->fetchColumn();

        $activePaanyayaStmt = $this->conn->prepare('
            SELECT (
                (SELECT COUNT(*) FROM paanyayas WHERE status IN ("Scheduled", "Pending") AND (scheduled_date BETWEEN ? AND ? OR DATE(created_at) BETWEEN ? AND ?))
                +
                (SELECT COUNT(*) FROM complaints WHERE (status LIKE "Pre-Docketed%" OR status LIKE "Paanyaya%") AND DATE(created_at) BETWEEN ? AND ? AND complaint_id NOT IN (
                    SELECT complaint_id FROM paanyayas WHERE complaint_id IS NOT NULL
                    UNION
                    SELECT escalated_to_complaint_id FROM paanyayas WHERE escalated_to_complaint_id IS NOT NULL
                ))
            )
        ');
        $activePaanyayaStmt->execute([$startDate, $endDate, $startDate, $endDate, $startDate, $endDate]);
        $activePaanyayaOnly = (int) $activePaanyayaStmt->fetchColumn();
        $activePaanyaya = $activePaanyayaOnly > 0 ? $activePaanyayaOnly : $totalPeriodPaanyaya;

        $hearingCountStmt = $this->conn->prepare(
            "SELECT COUNT(*) FROM hearings
             WHERE DATE(hearing_date) BETWEEN ? AND ?
               AND status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
               AND COALESCE(queue_status, 'Waiting') <> 'Concluded'"
        );
        $hearingCountStmt->execute($params);
        $periodHearingCount = (int) $hearingCountStmt->fetchColumn();

        $activeMediationStmt = $this->conn->prepare(
            "SELECT COUNT(*) FROM cases
             WHERE case_status IN ('Mediation', 'Conciliation')
               AND (docket_date BETWEEN ? AND ? OR (mediation_start_date IS NOT NULL AND mediation_start_date BETWEEN ? AND ?))"
        );
        $activeMediationStmt->execute([$startDate, $endDate, $startDate, $endDate]);

        $mediationOnlyStmt = $this->conn->prepare(
            "SELECT COUNT(*) FROM cases
             WHERE case_status = 'Mediation'
               AND (docket_date BETWEEN ? AND ? OR (mediation_start_date IS NOT NULL AND mediation_start_date BETWEEN ? AND ?))"
        );
        $mediationOnlyStmt->execute([$startDate, $endDate, $startDate, $endDate]);

        $deadlineCountStmt = $this->conn->prepare(
            "SELECT COUNT(*) FROM cases
             WHERE case_status IN ('Mediation', 'Conciliation')
               AND mediation_deadline_date IS NOT NULL
               AND mediation_deadline_date BETWEEN ? AND ?"
        );
        $deadlineCountStmt->execute($params);

        $casesStmt = $this->conn->prepare(
            "SELECT c.case_id, c.case_number, c.case_type, c.case_status, c.docket_date,
                    co.complaint_id, co.complaint_number, co.complaint_title,
                    cat.category_name,
                    COALESCE((
                        SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                        FROM complaint_parties cp
                        INNER JOIN residents r ON r.resident_id = cp.resident_id
                        WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                    ), '') AS complainant_names,
                    COALESCE((
                        SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                        FROM complaint_parties cp
                        INNER JOIN residents r ON r.resident_id = cp.resident_id
                        WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                    ), '') AS respondent_names
             FROM cases c
             INNER JOIN complaints co ON co.complaint_id = c.complaint_id
             LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
             WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL AND c.docket_date BETWEEN ? AND ?
             ORDER BY c.docket_date DESC, c.case_id DESC"
        );
        $casesStmt->execute($params);
        $casesList = $casesStmt->fetchAll(PDO::FETCH_ASSOC);

        $calendarHearingsStmt = $this->conn->query(
            "SELECT h.hearing_id, h.hearing_type, h.hearing_date, h.venue, h.status, h.queue_status,
                        h.actual_start_time, h.actual_end_time, h.attendance_recorded_at, h.presiding_officer_id, h.updated_at,
                        h.complainant_attendance, h.respondent_attendance, h.attendance_notes, h.mediation_attempt, COALESCE(h.queue_order, 0) AS queue_order,
                        c.case_id, c.case_number, c.case_status, co.complaint_id, co.complaint_title,
                        TRIM(CONCAT_WS(' ', po.first_name, po.last_name)) AS presiding_officer_name,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                        ), '') AS complainant_names,
                        COALESCE((
                            SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                            FROM complaint_parties cp
                            INNER JOIN residents r ON r.resident_id = cp.resident_id
                            WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                        ), '') AS respondent_names
             FROM hearings h
             INNER JOIN cases c ON c.case_id = h.case_id
             INNER JOIN complaints co ON co.complaint_id = c.complaint_id
             LEFT JOIN users po ON po.user_id = h.presiding_officer_id
             WHERE h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled', 'Completed')
               AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
               AND NOT EXISTS (
                   SELECT 1 FROM hearings nh
                   WHERE nh.rescheduled_from_id = h.hearing_id
                     AND nh.status NOT IN ('Cancelled', 'Office Cancelled')
               )
             ORDER BY h.hearing_date ASC"
        );
        $calendarHearings = $this->enrichHearingRows($calendarHearingsStmt->fetchAll(PDO::FETCH_ASSOC));
        $calendarHearings = array_merge($calendarHearings, $this->getCalendarPaanyayaItems());
        self::sortCalendarItems($calendarHearings);

        $walkinsStmt = $this->conn->prepare(
            "SELECT (
                (SELECT COUNT(*) FROM complaints WHERE deleted_at IS NULL AND DATE(created_at) BETWEEN ? AND ?)
                +
                (SELECT COUNT(*) FROM paanyayas WHERE DATE(created_at) BETWEEN ? AND ? AND (complaint_id IS NULL OR complaint_id = 0) AND (escalated_to_complaint_id IS NULL OR escalated_to_complaint_id = 0))
            )"
        );
        $walkinsStmt->execute([$startDate, $endDate, $startDate, $endDate]);
        $walkinsToday = (int) $walkinsStmt->fetchColumn();

        $pangkatConciliationStmt = $this->conn->prepare("SELECT COUNT(*) FROM cases WHERE deleted_at IS NULL AND case_status = 'Conciliation' AND docket_date BETWEEN ? AND ?");
        $pangkatConciliationStmt->execute($params);
        $pangkatConciliations = (int) $pangkatConciliationStmt->fetchColumn();

        $activeUsers = (int) $this->conn->query("SELECT COUNT(*) FROM users WHERE status = 'Active'")->fetchColumn();
        $pendingForms = (int) $this->conn->query("SELECT COUNT(DISTINCT c.case_id) FROM cases c LEFT JOIN summon_deliveries sd ON sd.case_id = c.case_id WHERE c.deleted_at IS NULL AND c.case_status IN ('Mediation', 'Conciliation') AND (sd.delivery_id IS NULL OR sd.delivery_status = 'Pending')")->fetchColumn();

        $auditStmt = $this->conn->query(
            "SELECT a.audit_id, a.action, a.module_name, a.audit_date,
                    COALESCE(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), u.username, 'System') AS user_name,
                    COALESCE(r.role_name, 'Staff') AS role_name
             FROM audit_trails a
             LEFT JOIN users u ON u.user_id = a.user_id
             LEFT JOIN roles r ON r.role_id = u.role_id
             ORDER BY a.audit_date DESC, a.audit_id DESC
             LIMIT 20"
        );
        $auditFeed = $this->deduplicateAuditRows($auditStmt ? $auditStmt->fetchAll(PDO::FETCH_ASSOC) : []);

        $totalCasesPeriod = (int) $totalCasesStmt->fetchColumn();
        $settledPeriod = (int) $settledStmt->fetchColumn();
        $pendingReviewPeriod = (int) $pendingReviewStmt->fetchColumn();
        $clerkExtra = $this->buildClerkDashboardData($totalCasesPeriod, $settledPeriod);

        return array_merge([
            'total_cases' => $totalCasesPeriod,
            'settled_cases' => $settledPeriod,
            'cfa_cases' => (int) $cfaStmt->fetchColumn(),
            'archived_cases' => (int) $archivedStmt->fetchColumn(),
            'pending_review' => $pendingReviewPeriod,
            'paanyaya_complaints' => $totalPeriodPaanyaya,
            'draft_complaints' => 0,
            'hearings_today' => $periodHearingCount,
            'hearings_this_week' => $periodHearingCount,
            'active_mediations' => (int) $activeMediationStmt->fetchColumn(),
            'mediation_cases' => (int) $mediationOnlyStmt->fetchColumn(),
            'pangkat_conciliations' => $pangkatConciliations,
            'active_users' => $activeUsers,
            'walkins_today' => $walkinsToday,
            'active_paanyaya' => $activePaanyaya,
            'pending_forms' => $pendingForms,
            'audit_feed' => $auditFeed,
            'deadlines_due' => (int) $deadlineCountStmt->fetchColumn(),
            'today_hearings' => $periodHearings,
            'today_paanyayas' => $periodPaanyayas,
            'calendar_hearings' => $calendarHearings,
            'mediation_deadlines' => $deadlineRows,
            'status_totals' => $statusRows,
            'cases' => $casesList,
            'analytics' => $this->getAnalyticsSummary($startDate, $endDate),
            'captain_summary' => $this->buildCaptainSummary($startDate, $endDate, $totalCasesPeriod, $settledPeriod, (int) $pangkatConciliations, $pendingReviewPeriod),
        ], $clerkExtra);
    }

    private function stripSingleWordDash(string $text): string
    {
        return trim((string) preg_replace('/\s+-(?=,|$)/', '', $text));
    }

    private function loadPartySummaries(array $complaintIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $complaintIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->conn->prepare(
            "SELECT cp.complaint_id, cp.party_type, r.first_name, r.middle_name, r.last_name, r.suffix
             FROM complaint_parties cp
             INNER JOIN residents r ON r.resident_id = cp.resident_id
             WHERE cp.complaint_id IN ({$ph}) AND cp.party_type IN ('Complainant', 'Respondent')
             ORDER BY FIELD(cp.party_type, 'Complainant', 'Respondent'), cp.party_id ASC"
        );
        $stmt->execute($ids);
        $rows = PiiCryptoService::decryptPayload($stmt->fetchAll(PDO::FETCH_ASSOC));
        $grouped = [];
        foreach ($rows as $r) {
            $cid = (int) ($r['complaint_id'] ?? 0);
            $last = trim((string) ($r['last_name'] ?? ''));
            $parts = array_filter([
                trim((string) ($r['first_name'] ?? '')),
                trim((string) ($r['middle_name'] ?? '')),
                $last !== '-' ? $last : '',
                trim((string) ($r['suffix'] ?? '')),
            ], static fn (string $v): bool => $v !== '');
            $fullName = $this->stripSingleWordDash(implode(' ', $parts));
            if ($cid > 0 && $fullName !== '') {
                $grouped[$cid][$r['party_type']][] = $fullName;
            }
        }
        return $grouped;
    }

    private function buildClerkDashboardData(int $totalCases, int $settledCases): array
    {
        $prepQueue = [];
        try {
            $prepQueue = (new PaanyayaPreparationService($this->conn))->queue();
        } catch (Throwable $e) {
            $prepQueue = [];
        }

        $queueIds = array_map(static fn (array $r): int => (int) ($r['complaint_id'] ?? 0), $prepQueue);
        $partyMap = $this->loadPartySummaries($queueIds);

        $needsSetupCount = 0;
        $normalizedQueue = [];
        $updates = [];

        foreach ($prepQueue as $row) {
            $cid = (int) ($row['complaint_id'] ?? 0);
            $cNames = implode(', ', $partyMap[$cid]['Complainant'] ?? []);
            $rNames = implode(', ', $partyMap[$cid]['Respondent'] ?? []);
            $ref = trim((string) ($row['intake_reference'] ?? '')) ?: ('Intake #' . $cid);
            $invNum = (int) ($row['invitation_number'] ?? 1);
            $targetSection = (string) ($row['target_section'] ?? 'paanyaya-invitation-' . $invNum);
            $isNeedsSetup = empty($row['awaiting_server']) && ($row['service_outcome'] ?? '') !== 'Delivered';
            if ($isNeedsSetup) {
                $needsSetupCount++;
                $updates[] = [
                    'complaint_id' => $cid,
                    'ref_label' => $ref,
                    'party_summary' => ($cNames !== '' ? $cNames : ($row['complaint_title'] ?? 'Intake #' . $cid)) . ' · Paanyaya',
                    'status_label' => 'Needs Paanyaya Setup',
                    'tone' => 'amber',
                    'url' => '../complaints/complaint-details.php?id=' . $cid . '#' . $targetSection,
                    'sort_ts' => strtotime((string) ($row['prepared_at'] ?? $row['appointment_at'] ?? 'now')) ?: time(),
                    'sort_id' => $cid + 1000000,
                ];
            }
            $normalizedQueue[] = [
                'complaint_id' => $cid,
                'intake_reference' => $ref,
                'complaint_title' => (string) ($row['complaint_title'] ?? ''),
                'complainant_names' => $cNames,
                'respondent_names' => $rNames,
                'invitation_number' => $invNum,
                'appointment_at' => $row['appointment_at'] ?? null,
                'awaiting_server' => !empty($row['awaiting_server']),
                'service_outcome' => $row['service_outcome'] ?? null,
                'next_action' => (string) ($row['next_action'] ?? 'Pending'),
                'target_section' => $targetSection,
                'needs_setup' => $isNeedsSetup,
                'url' => '../complaints/complaint-details.php?id=' . $cid . '#' . $targetSection,
            ];
        }

        try {
            $paanAttStmt = $this->conn->query(
                "SELECT a.attempt_id, a.complaint_id, a.invitation_number, a.outcome, a.released_at, a.recorded_at,
                        co.intake_reference, co.complaint_number, co.complaint_title
                 FROM paanyaya_service_attempts a
                 INNER JOIN complaints co ON co.complaint_id = a.complaint_id
                 WHERE co.deleted_at IS NULL
                 ORDER BY a.attempt_id DESC
                 LIMIT 8"
            );
            $paanAttRows = $paanAttStmt ? $paanAttStmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $paanAttParties = $this->loadPartySummaries(array_column($paanAttRows, 'complaint_id'));
            foreach ($paanAttRows as $ar) {
                $cid = (int) ($ar['complaint_id'] ?? 0);
                $ref = trim((string) ($ar['intake_reference'] ?: ($ar['complaint_number'] ?: ('INT-' . $cid))));
                $cNames = implode(', ', $paanAttParties[$cid]['Complainant'] ?? []);
                $outcome = $ar['outcome'] ?? null;
                $statusLabel = $outcome === null ? 'Pending Service' : ($outcome === 'Delivered' ? 'Delivered' : (string) $outcome);
                $tone = $outcome === 'Delivered' ? 'emerald' : ($outcome === null ? 'amber' : 'danger');
                $inv = max(1, (int) ($ar['invitation_number'] ?? 1));
                $updates[] = [
                    'complaint_id' => $cid,
                    'ref_label' => $ref,
                    'party_summary' => ($cNames !== '' ? $cNames : ($ar['complaint_title'] ?? 'Paanyaya')) . ' · Paanyaya',
                    'status_label' => $statusLabel,
                    'tone' => $tone,
                    'url' => '../complaints/complaint-details.php?id=' . $cid . '#paanyaya-service-' . $inv,
                    'sort_ts' => strtotime((string) ($ar['recorded_at'] ?: ($ar['released_at'] ?: 'now'))) ?: 0,
                    'sort_id' => (int) ($ar['attempt_id'] ?? 0),
                ];
            }
        } catch (Throwable $e) {
            // Keep feed resilient if table differs
        }

        try {
            $sumStmt = $this->conn->query(
                "SELECT sd.delivery_id, sd.delivery_status, sd.created_at, sd.served_at,
                        c.case_number, c.case_status, co.complaint_id, co.intake_reference, co.complaint_title
                 FROM summon_deliveries sd
                 INNER JOIN cases c ON c.case_id = sd.case_id
                 INNER JOIN complaints co ON co.complaint_id = c.complaint_id
                 WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL
                 ORDER BY sd.delivery_id DESC
                 LIMIT 8"
            );
            $sumRows = $sumStmt ? $sumStmt->fetchAll(PDO::FETCH_ASSOC) : [];
            $sumParties = $this->loadPartySummaries(array_column($sumRows, 'complaint_id'));
            foreach ($sumRows as $sr) {
                $cid = (int) ($sr['complaint_id'] ?? 0);
                $ref = trim((string) ($sr['case_number'] ?: ($sr['intake_reference'] ?: ('CASE-' . $cid))));
                $cNames = implode(', ', $sumParties[$cid]['Complainant'] ?? []);
                $dStatus = trim((string) ($sr['delivery_status'] ?? 'Pending'));
                $statusLabel = $dStatus === 'Pending' ? 'Pending Service' : $dStatus;
                $tone = $dStatus === 'Served' ? 'emerald' : ($dStatus === 'Pending' ? 'amber' : 'danger');
                $stage = trim((string) ($sr['case_status'] ?? 'Mediation'));
                $updates[] = [
                    'complaint_id' => $cid,
                    'ref_label' => $ref,
                    'party_summary' => ($cNames !== '' ? $cNames : ($sr['complaint_title'] ?? 'Summons')) . ' · ' . $stage,
                    'status_label' => $statusLabel,
                    'tone' => $tone,
                    'url' => '../complaints/complaint-details.php?id=' . $cid . '#hearing',
                    'sort_ts' => strtotime((string) ($sr['served_at'] ?: ($sr['created_at'] ?: 'now'))) ?: 0,
                    'sort_id' => (int) ($sr['delivery_id'] ?? 0),
                ];
            }
        } catch (Throwable $e) {
            // Keep feed resilient
        }

        usort($updates, static function (array $a, array $b): int {
            if ($b['sort_ts'] !== $a['sort_ts']) {
                return $b['sort_ts'] <=> $a['sort_ts'];
            }
            return $b['sort_id'] <=> $a['sort_id'];
        });

        $dedupedUpdates = [];
        $seen = [];
        foreach ($updates as $u) {
            $k = (string) ($u['ref_label'] ?? '');
            if ($k === '' || isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            unset($u['sort_ts'], $u['sort_id']);
            $dedupedUpdates[] = $u;
            if (count($dedupedUpdates) >= 8) {
                break;
            }
        }

        return [
            'needs_paanyaya_setup' => $needsSetupCount,
            'settled_pct' => $totalCases > 0 ? (int) round(($settledCases / $totalCases) * 100) : 0,
            'paanyaya_preparation_queue' => $normalizedQueue,
            'delivery_case_updates' => $dedupedUpdates,
        ];
    }

    /** Calendar uses one event shape for active formal hearings and Paanyaya sessions. */
    private function buildCaptainSummary(
        ?string $startDate,
        ?string $endDate,
        int $totalCases,
        int $settledCases,
        int $pbMediationActive,
        int $pendingScreening
    ): array {
        $profile = Setting::getBarangayProfile($this->conn);
        $hasPeriod = ($startDate !== null && $endDate !== null);
        $periodParams = $hasPeriod ? [$startDate, $endDate] : [];

        $paanyayaSql = "SELECT COUNT(*) FROM paanyayas WHERE status IN ('Resolved', 'Settled')"
            . ($hasPeriod ? " AND DATE(created_at) BETWEEN ? AND ?" : "");
        $paanyayaStmt = $this->conn->prepare($paanyayaSql);
        $paanyayaStmt->execute($periodParams);
        $paanyayaResolved = (int) $paanyayaStmt->fetchColumn();

        $complaintsSql = "SELECT COUNT(*) FROM complaints"
            . ($hasPeriod ? " WHERE DATE(created_at) BETWEEN ? AND ?" : "");
        $complaintsStmt = $this->conn->prepare($complaintsSql);
        $complaintsStmt->execute($periodParams);
        $totalComplaints = (int) $complaintsStmt->fetchColumn();

        $totalDisputes = max($totalComplaints, $totalCases + $paanyayaResolved);
        $totalResolvedAll = $settledCases + $paanyayaResolved;
        $overallResolutionRate = $totalDisputes > 0 ? round(($totalResolvedAll / $totalDisputes) * 100, 1) : 0.0;
        $ltiaSavings = round($totalResolvedAll * (float) $profile['ltia_savings_per_case'], 2);

        $slaDays = max(1, (int) Setting::getSetting('summons_sla_working_days', 1, $this->conn));
        $slaSql = "SELECT COUNT(*) AS total_served,
                          COALESCE(SUM(CASE WHEN DATEDIFF(DATE(served_at), DATE(created_at)) <= ? THEN 1 ELSE 0 END), 0) AS on_time
                   FROM summon_deliveries
                   WHERE delivery_status = 'Served'
                     AND served_at IS NOT NULL
                     AND created_at IS NOT NULL"
            . ($hasPeriod ? " AND DATE(created_at) BETWEEN ? AND ?" : "");
        $slaStmt = $this->conn->prepare($slaSql);
        $slaStmt->execute(array_merge([$slaDays], $periodParams));
        $slaRow = $slaStmt->fetch(PDO::FETCH_ASSOC) ?: ['total_served' => 0, 'on_time' => 0];
        $totalServed = (int) ($slaRow['total_served'] ?? 0);
        $summonsSlaPct = $totalServed > 0 ? round(((int) ($slaRow['on_time'] ?? 0) / $totalServed) * 100, 1) : null;

        $pendingResidentVerifications = (int) $this->conn->query(
            "SELECT COUNT(*) FROM residents WHERE COALESCE(residency_verified, 0) = 0"
        )->fetchColumn();

        return [
            'barangay_name' => $profile['barangay_name'],
            'ltia_target_pct' => $profile['ltia_target_pct'],
            'ltia_savings_per_case' => $profile['ltia_savings_per_case'],
            'paanyaya_resolved' => $paanyayaResolved,
            'total_disputes' => $totalDisputes,
            'total_resolved_all' => $totalResolvedAll,
            'overall_resolution_rate_pct' => $overallResolutionRate,
            'ltia_estimated_savings' => $ltiaSavings,
            'summons_sla_pct' => $summonsSlaPct,
            'pb_mediation_active' => $pbMediationActive,
            'pending_screening' => $pendingScreening,
            'pending_resident_verifications' => $pendingResidentVerifications,
            'pending_pb_attestations' => 0,
            'pending_transmittals' => 0,
            'action_required_total' => $pendingScreening + $pendingResidentVerifications,
        ];
    }

    private function getCalendarPaanyayaItems(): array
    {
        $defaultVenue = Setting::getBarangayProfile($this->conn)['default_venue'];
        $stmt = $this->conn->prepare("
            SELECT CONCAT('paanyaya-', p.paanyaya_id) AS hearing_id,
                   p.paanyaya_id,
                   COALESCE(ps.session_id, 0) AS session_id,
                   'paanyaya' AS record_type,
                   c.case_id, 'Paanyaya' AS hearing_type,
                   CONCAT(p.scheduled_date, ' ', COALESCE(p.scheduled_time, ps.scheduled_time, '09:00:00')) AS hearing_date,
                   p.scheduled_date, COALESCE(p.scheduled_time, ps.scheduled_time, '09:00:00') AS scheduled_time,
                   COALESCE(NULLIF(TRIM(p.venue), ''), NULLIF(TRIM(ps.venue), ''), ?) AS venue,
                   COALESCE(p.status, 'Scheduled') AS status,
                   COALESCE(ps.queue_status, 'Waiting') AS queue_status,
                   ps.queue_status AS session_queue_status,
                   ps.actual_start_time, ps.actual_end_time, ps.session_outcome,
                   ps.presiding_officer_ids,
                   COALESCE(ps.complainant_attended, p.complainant_attended, 'Absent') AS complainant_attended,
                   COALESCE(ps.respondent_attended, p.invitee_attended, 'Absent') AS respondent_attended,
                   p.invitee_attended,
                   p.attendance_recorded_at, p.updated_at,
                   NULL AS complainant_attendance, NULL AS respondent_attendance,
                   ps.session_remarks AS attendance_notes,
                   COALESCE(ps.attempt_number, p.attempt_number, 1) AS mediation_attempt,
                   COALESCE(ps.attempt_number, p.attempt_number, 1) AS attempt_number,
                   COALESCE(p.queue_order, ps.queue_order, 0) AS queue_order,
                   COALESCE(NULLIF(p.complaint_id, 0), p.escalated_to_complaint_id) AS complaint_id,
                   COALESCE(c.case_number, co.complaint_number) AS case_number,
                   co.complaint_number,
                   co.complaint_title,
                   COALESCE(p.complainant_name, '') AS complainant_names,
                   COALESCE(p.complainant_name, '') AS complainant_name,
                   COALESCE(p.invitee_name, ps.invitee_name, '') AS respondent_names,
                   COALESCE(p.invitee_name, ps.invitee_name, '') AS invitee_name
            FROM paanyayas p
            LEFT JOIN complaints co ON co.complaint_id = COALESCE(NULLIF(p.complaint_id, 0), p.escalated_to_complaint_id)
            LEFT JOIN cases c ON c.complaint_id = co.complaint_id
            LEFT JOIN paanyaya_sessions ps ON ps.complaint_id = p.complaint_id
                AND ps.scheduled_date = p.scheduled_date
                AND ps.session_id = (
                    SELECT MAX(ps2.session_id)
                    FROM paanyaya_sessions ps2
                    WHERE ps2.complaint_id = p.complaint_id
                      AND ps2.scheduled_date = p.scheduled_date
                )
            WHERE COALESCE(p.status, 'Scheduled') IN ('Scheduled', 'Pending')
              AND (ps.session_id IS NULL OR (ps.session_outcome IS NULL AND COALESCE(ps.queue_status, 'Waiting') <> 'Concluded'))
            ORDER BY p.scheduled_date ASC, p.scheduled_time ASC
        ");
        $invitationItems = ($stmt && $stmt->execute([$defaultVenue])) ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];

        // Also include any paanyaya_sessions row that does not have a matching row in paanyayas
        $orphanSessStmt = $this->conn->query("
            SELECT CONCAT('paanyaya-session-', ps.session_id) AS hearing_id,
                   0 AS paanyaya_id,
                   ps.session_id,
                   'paanyaya' AS record_type,
                   c.case_id, 'Paanyaya' AS hearing_type,
                   CONCAT(ps.scheduled_date, ' ', COALESCE(ps.scheduled_time, '09:00:00')) AS hearing_date,
                   ps.scheduled_date, COALESCE(ps.scheduled_time, '09:00:00') AS scheduled_time,
                   ps.venue, 'Scheduled' AS status,
                   COALESCE(ps.queue_status, 'Waiting') AS queue_status,
                   ps.queue_status AS session_queue_status,
                   ps.actual_start_time, ps.actual_end_time, ps.session_outcome,
                   ps.presiding_officer_ids,
                   COALESCE(ps.complainant_attended, 'Absent') AS complainant_attended,
                   COALESCE(ps.respondent_attended, 'Absent') AS respondent_attended,
                   COALESCE(ps.respondent_attended, 'Absent') AS invitee_attended,
                   NULL AS attendance_recorded_at, NULL AS resolved_at, NULL AS escalated_at, ps.updated_at,
                   NULL AS complainant_attendance, NULL AS respondent_attendance,
                   ps.session_remarks AS attendance_notes, ps.attempt_number AS mediation_attempt,
                   ps.attempt_number,
                   COALESCE(ps.queue_order, 0) AS queue_order,
                   co.complaint_id, COALESCE(c.case_number, co.complaint_number) AS case_number,
                   co.complaint_number,
                   co.complaint_title,
                   '' AS complainant_names,
                   '' AS complainant_name,
                   COALESCE(ps.invitee_name, '') AS respondent_names,
                   COALESCE(ps.invitee_name, '') AS invitee_name
            FROM paanyaya_sessions ps
            INNER JOIN complaints co ON co.complaint_id = ps.complaint_id
            LEFT JOIN cases c ON c.complaint_id = co.complaint_id
            WHERE ps.session_outcome IS NULL
              AND COALESCE(ps.queue_status, 'Waiting') <> 'Concluded'
              AND NOT EXISTS (
                  SELECT 1 FROM paanyayas p
                  WHERE p.complaint_id = ps.complaint_id
                    AND p.status IN ('Scheduled', 'Pending')
              )
            ORDER BY ps.scheduled_date ASC, ps.scheduled_time ASC
        ");
        $orphanSessions = $orphanSessStmt ? $orphanSessStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        return $this->enrichPaanyayaRows(array_merge($invitationItems, $orphanSessions));
    }

    /**
     * Compute grievance categories, purok dispute hotspots, and demographic breakdowns
     */
    public function getAnalyticsSummary(?string $startDate = null, ?string $endDate = null): array
    {
        $hasPeriod = !empty($startDate) && !empty($endDate);
        $periodParams = $hasPeriod ? [$startDate, $endDate] : [];

        // 1. Top Complainant Issues (Dispute Categories)
        $catSql = "
            SELECT cat.category_name, COUNT(co.complaint_id) AS total
            FROM complaint_categories cat
            LEFT JOIN complaints co ON co.category_id = cat.category_id " .
            ($hasPeriod ? " AND DATE(co.created_at) BETWEEN ? AND ?" : "") . "
            GROUP BY cat.category_id, cat.category_name
            HAVING total > 0
            ORDER BY total DESC
            LIMIT 6
        ";
        $catStmt = $this->conn->prepare($catSql);
        $catStmt->execute($periodParams);
        $topCategories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fallback if no categorized complaints yet
        if (empty($topCategories)) {
            $fallbackSql = "
                SELECT cat.category_name, 0 AS total
                FROM complaint_categories cat
                ORDER BY cat.category_id ASC
                LIMIT 5
            ";
            $topCategories = $this->conn->query($fallbackSql)->fetchAll(PDO::FETCH_ASSOC);
        }

        // Clean up category display name (remove slash translations if too long)
        foreach ($topCategories as &$tc) {
            $parts = explode('/', $tc['category_name']);
            $tc['display_name'] = trim($parts[0]);
            $tc['total'] = (int) $tc['total'];
        }
        unset($tc);

        // 2. Purok Dispute Hotspots
        $purokSql = "
            SELECT COALESCE(NULLIF(TRIM(co.incident_purok), ''), 'Unspecified Purok') AS purok_name,
                   COUNT(co.complaint_id) AS total
            FROM complaints co " .
            ($hasPeriod ? " WHERE DATE(co.created_at) BETWEEN ? AND ?" : "") . "
            GROUP BY purok_name
            ORDER BY total DESC
            LIMIT 7
        ";
        $purokStmt = $this->conn->prepare($purokSql);
        $purokStmt->execute($periodParams);
        $purokHotspots = $purokStmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. Demographics: Gender Breakdown
        $genderSql = "
            SELECT COALESCE(r.gender, 'Unspecified') AS gender, COUNT(*) as total
            FROM complaint_parties cp
            JOIN residents r ON r.resident_id = cp.resident_id
            JOIN complaints co ON co.complaint_id = cp.complaint_id " .
            ($hasPeriod ? " WHERE DATE(co.created_at) BETWEEN ? AND ?" : "") . "
            GROUP BY gender
        ";
        $genderStmt = $this->conn->prepare($genderSql);
        $genderStmt->execute($periodParams);
        $gendersRaw = $genderStmt->fetchAll(PDO::FETCH_ASSOC);
        $genderBreakdown = ['Male' => 0, 'Female' => 0, 'Other' => 0];
        foreach ($gendersRaw as $g) {
            $key = ucfirst(strtolower(trim($g['gender'])));
            if (isset($genderBreakdown[$key])) {
                $genderBreakdown[$key] += (int) $g['total'];
            } else {
                $genderBreakdown['Other'] += (int) $g['total'];
            }
        }

        // 4. Demographics: Age Group Distribution
        $ageSql = "
            SELECT 
                SUM(CASE WHEN TIMESTAMPDIFF(YEAR, r.birth_date, CURDATE()) < 18 THEN 1 ELSE 0 END) AS minors,
                SUM(CASE WHEN TIMESTAMPDIFF(YEAR, r.birth_date, CURDATE()) BETWEEN 18 AND 29 THEN 1 ELSE 0 END) AS youth,
                SUM(CASE WHEN TIMESTAMPDIFF(YEAR, r.birth_date, CURDATE()) BETWEEN 30 AND 59 THEN 1 ELSE 0 END) AS adults,
                SUM(CASE WHEN TIMESTAMPDIFF(YEAR, r.birth_date, CURDATE()) >= 60 THEN 1 ELSE 0 END) AS seniors,
                COUNT(*) AS total_parties
            FROM complaint_parties cp
            JOIN residents r ON r.resident_id = cp.resident_id
            JOIN complaints co ON co.complaint_id = cp.complaint_id " .
            ($hasPeriod ? " WHERE DATE(co.created_at) BETWEEN ? AND ?" : "") . "
        ";
        $ageStmt = $this->conn->prepare($ageSql);
        $ageStmt->execute($periodParams);
        $ageRow = $ageStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'top_categories' => $topCategories,
            'purok_hotspots' => $purokHotspots,
            'gender_breakdown' => $genderBreakdown,
            'age_distribution' => [
                'minors' => (int) ($ageRow['minors'] ?? 0),
                'youth' => (int) ($ageRow['youth'] ?? 0),
                'adults' => (int) ($ageRow['adults'] ?? 0),
                'seniors' => (int) ($ageRow['seniors'] ?? 0),
                'total' => (int) ($ageRow['total_parties'] ?? 0)
            ]
        ];
    }

    public function getReport(?string $startDate = null, ?string $endDate = null): array
    {
        $whereCases = 'WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL';
        $whereFiled = 'WHERE deleted_at IS NULL';
        $params = [];
        if (!empty($startDate) && !empty($endDate)) {
            $whereCases .= ' AND c.docket_date BETWEEN ? AND ?';
            $whereFiled .= ' AND DATE(created_at) BETWEEN ? AND ?';
            $params = [$startDate, $endDate];
        } elseif (!empty($startDate)) {
            $whereCases .= ' AND c.docket_date >= ?';
            $whereFiled .= ' AND DATE(created_at) >= ?';
            $params = [$startDate];
        } elseif (!empty($endDate)) {
            $whereCases .= ' AND c.docket_date <= ?';
            $whereFiled .= ' AND DATE(created_at) <= ?';
            $params = [$endDate];
        }

        $cases = $this->conn->prepare(
            "SELECT c.case_id, c.case_number, c.case_type, c.case_status, c.docket_date,
                    c.archived_date, co.complaint_number, co.complaint_title, co.incident_date,
                    cat.category_name,
                    (SELECT MIN(s.settlement_date) FROM settlements s WHERE s.case_id = c.case_id) AS settlement_date,
                    (SELECT s2.compliance_status FROM settlements s2 WHERE s2.case_id = c.case_id ORDER BY s2.settlement_id DESC LIMIT 1) AS compliance_status,
                    (SELECT MAX(ar.award_date) FROM arbitration_records ar WHERE ar.case_id = c.case_id) AS award_date,
                    (SELECT MAX(cf.issuance_date) FROM cfa_records cf WHERE cf.case_id = c.case_id) AS cfa_issuance_date,
                    (SELECT COUNT(*) FROM hearings h WHERE h.case_id = c.case_id) AS hearing_count,
                    (SELECT MAX(h.hearing_date) FROM hearings h WHERE h.case_id = c.case_id) AS last_hearing_date
             FROM cases c
             INNER JOIN complaints co ON co.complaint_id = c.complaint_id
             INNER JOIN complaint_categories cat ON cat.category_id = co.category_id
             $whereCases
             ORDER BY c.docket_date ASC, c.case_number ASC"
        );
        $cases->execute($params);
        $caseRows = $cases->fetchAll(PDO::FETCH_ASSOC);

        $filed = $this->conn->prepare(
            "SELECT COUNT(*) FROM complaints $whereFiled"
        );
        $filed->execute($params);

        $categories = $this->conn->prepare(
            "SELECT cat.category_name, COUNT(*) AS total
             FROM cases c
             INNER JOIN complaints co ON co.complaint_id = c.complaint_id
             INNER JOIN complaint_categories cat ON cat.category_id = co.category_id
             $whereCases
             GROUP BY cat.category_id, cat.category_name
             ORDER BY total DESC, cat.category_name ASC"
        );
        $categories->execute($params);

        $totals = [
            'complaints_filed' => (int) $filed->fetchColumn(),
            'cases_docketed' => count($caseRows),
            'civil_cases' => 0,
            'criminal_cases' => 0,
            'settled_cases' => 0,
            'arbitration_cases' => 0,
            'cfa_issued_cases' => 0,
            'archived_cases' => 0,
            'hearings_scheduled' => 0,
        ];
        $statusTotals = [];
        foreach ($caseRows as $case) {
            $totals[$case['case_type'] === 'Criminal' ? 'criminal_cases' : 'civil_cases']++;
            $totals['hearings_scheduled'] += (int) $case['hearing_count'];
            if ($case['case_status'] === 'Settled' || $case['settlement_date'] !== null) {
                $totals['settled_cases']++;
            }
            if ($case['case_status'] === 'Arbitration' || $case['award_date'] !== null) {
                $totals['arbitration_cases']++;
            }
            if ($case['case_status'] === 'CFA Issued' || $case['cfa_issuance_date'] !== null) {
                $totals['cfa_issued_cases']++;
            }
            if ($case['case_status'] === 'Archived' || $case['archived_date'] !== null) {
                $totals['archived_cases']++;
            }
            $status = $case['case_status'];
            $statusTotals[$status] = ($statusTotals[$status] ?? 0) + 1;
        }

        return [
            'totals' => $totals,
            'status_totals' => $statusTotals,
            'categories' => $categories->fetchAll(PDO::FETCH_ASSOC),
            'cases' => $caseRows,
        ];
    }

    public function createGeneratedReport(string $type, int $userId, string $filePath): int
    {
        $statement = $this->conn->prepare(
            'INSERT INTO generated_reports (report_type, generated_by, file_path) VALUES (?, ?, ?)'
        );
        $statement->execute([$type, $userId, $filePath]);
        return (int) $this->conn->lastInsertId();
    }

    public function getGeneratedReport(int $reportId): ?array
    {
        $statement = $this->conn->prepare(
            'SELECT report_id, report_type, file_path FROM generated_reports WHERE report_id = ?'
        );
        $statement->execute([$reportId]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * getCaseRegister()
     *
     * Returns a 1-row-per-case dataset for the Excel Case Register export.
     * Includes: docket info, parties, summons delivery date/server/result,
     * SLA timeliness (served within 1 business day of issuance), hearing count,
     * resolution/outcome, and case status.
     */
    public function getCaseRegister(?string $startDate = null, ?string $endDate = null): array
    {
        $where = 'WHERE c.deleted_at IS NULL AND co.deleted_at IS NULL';
        $params = [];

        if ($startDate && $endDate) {
            $where .= ' AND c.docket_date BETWEEN ? AND ?';
            $params = [$startDate, $endDate];
        } elseif ($startDate) {
            $where .= ' AND c.docket_date >= ?';
            $params = [$startDate];
        } elseif ($endDate) {
            $where .= ' AND c.docket_date <= ?';
            $params = [$endDate];
        }

        $sql = "
            SELECT
                c.case_id,
                c.case_number,
                c.case_type,
                c.case_status,
                c.docket_date,
                co.complaint_number,
                co.complaint_title,
                co.incident_date,
                cat.category_name,

                /* Complainant (first) */
                MAX(CASE WHEN cp.party_type = 'Complainant' THEN
                    TRIM(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name))
                END) AS complainant_name,

                /* Respondent (first) */
                MAX(CASE WHEN cp.party_type = 'Respondent' THEN
                    TRIM(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name))
                END) AS respondent_name,

                /* Summons — 1st attempt from summon_deliveries.
                   created_at ≈ issuance date; served_at = actual delivery datetime */
                MIN(DATE(sd.created_at))           AS summons_issued_date,
                MIN(DATE(sd.served_at))            AS summons_served_date,
                MAX(CONCAT_WS(' ', su.first_name, su.last_name))
                                                   AS serving_officer,
                MAX(sd.delivery_status)            AS delivery_status,
                /* SLA: served within 1 calendar day of issuance */
                CASE
                    WHEN MIN(sd.served_at) IS NOT NULL AND MIN(sd.created_at) IS NOT NULL
                         AND DATEDIFF(MIN(DATE(sd.served_at)), MIN(DATE(sd.created_at))) <= 1
                    THEN 'On Time'
                    WHEN MIN(sd.served_at) IS NOT NULL
                    THEN 'Delayed'
                    ELSE 'Not Served'
                END AS summons_timeliness,

                /* Hearing counts */
                COALESCE(SUM(CASE WHEN h.hearing_type IN ('Mediation','Initial Hearing')
                                       AND h.status != 'Cancelled' THEN 1 ELSE 0 END), 0) AS mediation_sessions,
                COALESCE(SUM(CASE WHEN h.hearing_type = 'Conciliation'
                                       AND h.status != 'Cancelled' THEN 1 ELSE 0 END), 0) AS conciliation_sessions,

                /* Settlement / CFA outcome */
                st.settlement_date,
                st.compliance_status,
                cfa.issuance_date              AS cfa_issuance_date,
                cfa.reason                     AS cfa_reason

            FROM cases c
            INNER JOIN complaints co ON co.complaint_id = c.complaint_id
            LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
            LEFT JOIN complaint_parties cp ON cp.complaint_id = co.complaint_id
                AND cp.party_type IN ('Complainant','Respondent')
            LEFT JOIN residents r ON r.resident_id = cp.resident_id
            LEFT JOIN summon_deliveries sd ON sd.case_id = c.case_id
                AND sd.attempt_number = 1
                AND sd.form_type = 'Summon'
            LEFT JOIN users su ON su.user_id = sd.served_by
            LEFT JOIN hearings h ON h.case_id = c.case_id
            LEFT JOIN settlements st ON st.case_id = c.case_id
            LEFT JOIN cfa_records cfa ON cfa.case_id = c.case_id
            $where
            GROUP BY
                c.case_id, c.case_number, c.case_type, c.case_status,
                c.docket_date, co.complaint_number, co.complaint_title,
                co.incident_date, cat.category_name,
                st.settlement_date, st.compliance_status,
                cfa.issuance_date, cfa.reason
            ORDER BY c.docket_date ASC, c.case_id ASC
        ";

        $stmt = $this->conn->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Collapses accidental duplicate audit log rows for identical actor, action, and minute.
     */
    private function deduplicateAuditRows(array $rows, int $limit = 10): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $minuteKey = substr((string) ($row['audit_date'] ?? ''), 0, 16);
            $sig = strtolower(trim((string) ($row['user_name'] ?? '')) . '|' . trim((string) ($row['action'] ?? '')) . '|' . $minuteKey);
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            $out[] = $row;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }
}
