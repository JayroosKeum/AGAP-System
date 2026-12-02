<?php

require_once __DIR__ . '/../config/database.php';

class HearingMinutes
{
    private PDO $conn;

    public function __construct(?PDO $conn = null)
    {
        $this->conn = $conn ?? (new Database())->connect();
    }

    public function getByHearing(int $hearingId): array|false
    {
        $stmt = $this->conn->prepare("
            SELECT hm.*,
                   TRIM(CONCAT_WS(' ', u.first_name, u.middle_name, u.last_name)) AS recorded_by_name,
                   TRIM(CONCAT_WS(' ', uf.first_name, uf.middle_name, uf.last_name)) AS finalized_by_name,
                   h.hearing_type, h.hearing_date, h.venue, h.status AS hearing_status,
                   c.case_number, c.case_status
            FROM hearing_minutes hm
            INNER JOIN hearings h ON h.hearing_id = hm.hearing_id
            INNER JOIN cases c ON c.case_id = hm.case_id
            LEFT JOIN users u ON u.user_id = hm.recorded_by
            LEFT JOIN users uf ON uf.user_id = hm.finalized_by
            WHERE hm.hearing_id = ?
        ");
        $stmt->execute([$hearingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }

        // Add dual-compatibility aliases for frontend binding
        $row['parties_identified'] = (int) ($row['identity_verified'] ?? 0);
        $row['complaint_read_confirmed'] = (int) ($row['complaint_reviewed'] ?? 0);
        $row['complainant_statement_summary'] = $row['complainant_statement'] ?? '';
        $row['respondent_statement_summary'] = $row['respondent_statement'] ?? '';
        $row['dispute_summary'] = $row['main_dispute_identified'] ?? '';
        $row['counter_offer'] = $row['counteroffer'] ?? '';
        $row['session_notes'] = $row['settlement_discussion_notes'] ?? '';
        $row['session_minutes'] = $row['settlement_discussion_notes'] ?? '';
        $row['duration_exceed_reason'] = $row['outcome_remarks'] ?? '';

        return $row;
    }

    public function getByCase(int $caseId): array
    {
        $stmt = $this->conn->prepare("
            SELECT hm.*,
                   TRIM(CONCAT_WS(' ', u.first_name, u.middle_name, u.last_name)) AS recorded_by_name,
                   TRIM(CONCAT_WS(' ', uf.first_name, uf.middle_name, uf.last_name)) AS finalized_by_name,
                   h.hearing_type, h.hearing_date, h.venue
            FROM hearing_minutes hm
            INNER JOIN hearings h ON h.hearing_id = hm.hearing_id
            LEFT JOIN users u ON u.user_id = hm.recorded_by
            LEFT JOIN users uf ON uf.user_id = hm.finalized_by
            WHERE hm.case_id = ?
            ORDER BY h.hearing_date ASC, hm.minute_id ASC
        ");
        $stmt->execute([$caseId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Books the next hearing without rewriting minutes that were already
     * concluded. This is used when a clerk returns solely to schedule the
     * second mediation session from the concluded first-session record.
     */
    public function bookNextHearing(array $data, int $userId): array
    {
        $hearingId = filter_var($data['hearing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $nextDate = trim((string) ($data['next_hearing_date'] ?? ''));
        $nextTime = trim((string) ($data['next_hearing_time'] ?? ''));
        if (!$hearingId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDate) || $nextTime === '') {
            return ['success' => false, 'message' => 'A valid source hearing, next hearing date, and time are required.'];
        }

        $sourceStmt = $this->conn->prepare("\n            SELECT h.*, c.case_status, hm.session_outcome, hm.minute_id\n            FROM hearings h\n            INNER JOIN cases c ON c.case_id = h.case_id\n            INNER JOIN hearing_minutes hm ON hm.hearing_id = h.hearing_id\n            WHERE h.hearing_id = ?\n            LIMIT 1\n        ");
        $sourceStmt->execute([$hearingId]);
        $source = $sourceStmt->fetch(PDO::FETCH_ASSOC);
        if (!$source) {
            return ['success' => false, 'message' => 'The concluded hearing minutes were not found.'];
        }

        $targetType = ($source['hearing_type'] ?? '') === 'Conciliation' ? 'Conciliation' : 'Mediation';
        $expectedOutcome = $targetType === 'Conciliation' ? 'Continue Conciliation' : 'Continue Mediation';
        if (($source['session_outcome'] ?? '') !== $expectedOutcome) {
            return ['success' => false, 'message' => "The source minutes must have the '{$expectedOutcome}' outcome before another session can be booked."];
        }
        if (!in_array((string) ($source['status'] ?? ''), ['Completed', 'Concluded', 'Attendance Recorded'], true)
            && ($source['queue_status'] ?? '') !== 'Concluded') {
            return ['success' => false, 'message' => 'Conclude the current hearing before booking its next session.'];
        }
        if ($targetType === 'Mediation') {
            require_once __DIR__ . '/../services/SummonDeliveryService.php';
            $svcCheck = (new SummonDeliveryService($this->conn))->checkServiceStatus($hearingId);
            if (empty($svcCheck['allowed'])) {
                return [
                    'success' => false,
                    'message' => 'Cannot schedule the next Mediation session until the summons for the current session is marked as delivered (Served). ' . ($svcCheck['message'] ?? '')
                ];
            }
        }

        $nextDateTime = $nextDate . ' ' . (strlen($nextTime) === 5 ? $nextTime . ':00' : $nextTime);
        if (strtotime($nextDateTime) === false || strtotime($nextDateTime) <= strtotime((string) $source['hearing_date'])) {
            return ['success' => false, 'message' => 'The next hearing must be scheduled after the concluded hearing.'];
        }

        $existingStmt = $this->conn->prepare("\n            SELECT hearing_id, hearing_date, venue\n            FROM hearings\n            WHERE case_id = ? AND hearing_type = ? AND hearing_date > ?\n              AND status NOT IN ('Cancelled', 'Office Cancelled')\n            ORDER BY hearing_date ASC LIMIT 1\n        ");
        $existingStmt->execute([(int) $source['case_id'], $targetType, $source['hearing_date']]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC);
        if ($existing) {
            return [
                'success' => true,
                'next_hearing_booked' => true,
                'next_hearing' => [
                    'hearing_id' => (int) $existing['hearing_id'],
                    'hearing_date' => $existing['hearing_date'],
                    'hearing_type' => $targetType,
                    'venue' => $existing['venue'],
                    'already_existed' => true,
                ],
            ];
        }

        require_once __DIR__ . '/Hearing.php';
        require_once __DIR__ . '/../services/DeadlineService.php';
        $venue = trim((string) ($data['next_hearing_venue'] ?? '')) ?: ($source['venue'] ?: 'Lupon Court Room');
        $hearing = new Hearing($this->conn);
        $result = $hearing->createProgression([
            'case_id' => (int) $source['case_id'],
            'hearing_type' => $targetType,
            'hearing_date' => $nextDateTime,
            'venue' => $venue,
            'remarks' => 'Booked from concluded session; parties personally notified and no new summons is required.',
            'presiding_officer_id' => $source['presiding_officer_id'] ?? null,
            'duration_minutes' => 45,
            'schedule_reviewed' => '1',
        ], DeadlineService::deadlineForHearing($targetType, $nextDateTime, $this->conn, (int) $source['case_id']), $userId);

        if (empty($result['success'])) {
            return ['success' => false, 'message' => $result['message'] ?? 'Unable to schedule the next hearing.'];
        }

        return [
            'success' => true,
            'next_hearing_booked' => true,
            'next_hearing' => [
                'hearing_id' => (int) $result['hearing_id'],
                'sequence' => $result['sequence'] ?? null,
                'hearing_date' => $nextDateTime,
                'hearing_type' => $targetType,
                'venue' => $venue,
                'summons_suppressed' => true,
            ],
        ];
    }

    public function save(array $data, int $userId): array
    {
        // 1. Validate hearing_id
        $hearingId = filter_var($data['hearing_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$hearingId) {
            return ['success' => false, 'message' => 'A valid hearing ID is required.'];
        }

        $hStmt = $this->conn->prepare("
            SELECT h.*, c.case_id, c.case_number, c.case_status, c.complaint_id
            FROM hearings h
            INNER JOIN cases c ON c.case_id = h.case_id
            WHERE h.hearing_id = ?
        ");
        $hStmt->execute([$hearingId]);
        $hearing = $hStmt->fetch(PDO::FETCH_ASSOC);

        if (!$hearing) {
            return ['success' => false, 'message' => 'Specified hearing session record was not found.'];
        }

        // Check if existing minutes already exist before enforcing hearing-level read-only lock
        $checkExisting = $this->conn->prepare("SELECT status FROM hearing_minutes WHERE hearing_id = ?");
        $checkExisting->execute([$hearingId]);
        $existingStatus = $checkExisting->fetchColumn();

        $finalCaseStatuses = ['Settled', 'Resolved', 'Completed', 'Dismissed', 'Archived', 'CFA Issued', 'For CFA', 'Repudiated', 'Arbitration', 'Arbitration Award', 'Closed', 'Endorsed to Court', 'Certified'];
        $isCaseFinal = in_array((string) $hearing['case_status'], $finalCaseStatuses, true);
        // Attendance check-in sets hearings.status = 'Completed' before minutes are recorded;
        // only queue_status = 'Concluded'/'Completed' or Finalized minutes lock out saving.
        $isHearingConcluded = in_array((string) ($hearing['queue_status'] ?? ''), ['Concluded', 'Completed'], true)
            || ((string) ($hearing['status'] ?? '') === 'Concluded');
        if ($isCaseFinal || $existingStatus === 'Finalized' || ($isHearingConcluded && $existingStatus !== 'Draft')) {
            return ['success' => false, 'message' => 'This concluded case or hearing session is read-only and its minutes cannot be changed.'];
        }

        $caseId = (int) $hearing['case_id'];

        // 2. Normalize and validate session_type
        $defaultType = ($hearing['hearing_type'] === 'Conciliation') ? '1st Conciliation' : '1st Mediation';
        $rawSessionType = trim((string) ($data['session_type'] ?? $hearing['hearing_type'] ?? $defaultType));
        $allowedSessionTypes = [
            '1st Mediation', '2nd Mediation', '3rd Mediation',
            '1st Conciliation', '2nd Conciliation', '3rd Conciliation',
            'Conciliation', 'Arbitration', 'Show Cause'
        ];
        $sessionType = in_array($rawSessionType, $allowedSessionTypes, true) ? $rawSessionType : $defaultType;
        // Normalize for MySQL enum column which only contains ('1st Mediation','2nd Mediation','3rd Mediation','Conciliation','Arbitration','Show Cause')
        $dbSessionType = str_contains($sessionType, 'Conciliation') ? 'Conciliation' : $sessionType;

        // 3. Normalize and validate checkboxes (0 or 1)
        $opening = !empty($data['opening_conducted']) ? 1 : 0;
        $identity = (!empty($data['identity_verified']) || !empty($data['parties_identified'])) ? 1 : 0;
        $reviewed = (!empty($data['complaint_reviewed']) || !empty($data['complaint_read_confirmed'])) ? 1 : 0;
        $caucus = !empty($data['caucus_conducted']) ? 1 : 0;

        // 4. Normalize and sanitize text statements (with length boundaries)
        $compStmt = mb_substr(trim(strip_tags((string) ($data['complainant_statement'] ?? $data['complainant_statement_summary'] ?? ''))), 0, 5000);
        $respStmt = mb_substr(trim(strip_tags((string) ($data['respondent_statement'] ?? $data['respondent_statement_summary'] ?? ''))), 0, 5000);
        $dispute = mb_substr(trim(strip_tags((string) ($data['main_dispute_identified'] ?? $data['dispute_summary'] ?? ''))), 0, 1000);
        $discussion = mb_substr(trim(strip_tags((string) ($data['settlement_discussion_notes'] ?? $data['session_notes'] ?? $data['session_minutes'] ?? ''))), 0, 5000);
        $caucusNotes = mb_substr(trim(strip_tags((string) ($data['caucus_notes'] ?? ''))), 0, 3000);
        $prevProposal = mb_substr(trim(strip_tags((string) ($data['previous_proposal'] ?? ''))), 0, 3000);
        $newProposal = mb_substr(trim(strip_tags((string) ($data['new_proposal'] ?? ''))), 0, 3000);
        $counteroffer = mb_substr(trim(strip_tags((string) ($data['counteroffer'] ?? $data['counter_offer'] ?? ''))), 0, 3000);
        $additionalEvidence = mb_substr(trim(strip_tags((string) ($data['additional_evidence_notes'] ?? ''))), 0, 3000);
        $remarks = mb_substr(trim(strip_tags((string) ($data['outcome_remarks'] ?? $data['duration_exceed_reason'] ?? ''))), 0, 1000);

        // 5. Validate session outcome enum
        $rawOutcome = trim((string) ($data['session_outcome'] ?? ''));
        if (in_array($rawOutcome, [
            'No Settlement - Set Another Meeting',
            'No Settlement → Set Another Meeting',
            'No Settlement -> Set Another Meeting'
        ], true)) {
            $rawOutcome = 'Continue Mediation';
        }
        $allowedOutcomes = [
            'Settled', 'Continue Mediation', 'Continue Conciliation', 'Continue Arbitration',
            'Failed', 'Party Absent', 'Rescheduled', 'Elevate to Pangkat',
            'Pending CFA', 'Arbitration', 'Arbitration Award', 'Repudiated', 'Dismissed', 'Pending'
        ];
        if (!$rawOutcome || !in_array($rawOutcome, $allowedOutcomes, true)) {
            return ['success' => false, 'message' => 'Please select a valid session outcome (Settled, Continue Mediation, Continue Conciliation, Continue Arbitration, Failed, Party Absent, Rescheduled, Elevate to Pangkat, Pending CFA, or Arbitration Award).'];
        }
        $outcome = $rawOutcome;

        // 6. Validate actual_end_time format if provided
        $actualEndTime = null;
        if (!empty($data['actual_end_time'])) {
            $ts = strtotime($data['actual_end_time']);
            if ($ts === false) {
                return ['success' => false, 'message' => 'Actual session end time has an invalid datetime format.'];
            }
            $actualEndTime = date('Y-m-d H:i:s', $ts);
        }

        // Additional fields
        $agendaTopics = mb_substr(trim(strip_tags((string) ($data['agenda_topics'] ?? ''))), 0, 3000);
        $actionItems = mb_substr(trim(strip_tags((string) ($data['agreements_action_items'] ?? $data['action_items'] ?? ''))), 0, 3000);
        $unresolvedIssues = mb_substr(trim(strip_tags((string) ($data['unresolved_issues'] ?? ''))), 0, 3000);
        $status = (!empty($data['status']) && in_array($data['status'], ['Draft', 'Finalized'], true)) ? $data['status'] : 'Draft';
        require_once __DIR__ . '/../services/ValidationService.php';
        if ($status === 'Finalized') {
            $hasNonBlankSummary = ValidationService::freeText($discussion, 5, 5000, true, true)
                || ValidationService::freeText($compStmt, 5, 5000, true, true)
                || ValidationService::freeText($respStmt, 5, 5000, true, true);
            if (!$hasNonBlankSummary) {
                return ['success' => false, 'message' => 'Enter non-blank hearing minutes or party statements (at least 5 characters) before finalizing.'];
            }
        }
        $finalizedBy = ($status === 'Finalized') ? $userId : null;
        $finalizedAt = ($status === 'Finalized') ? date('Y-m-d H:i:s') : null;

        if ($status === 'Finalized' && $outcome === 'Pending CFA') {
            $compAtt = trim((string) ($hearing['complainant_attendance'] ?? ''));
            $respAtt = trim((string) ($hearing['respondent_attendance'] ?? ''));
            $noCheckIn = empty($hearing['attendance_recorded_at'])
                && in_array($compAtt, ['', 'Pending'], true)
                && in_array($respAtt, ['', 'Pending'], true);
            if ($noCheckIn) {
                return [
                    'success' => false,
                    'message' => 'Record party attendance check-in (after summons delivery verification) before finalizing Conciliation as Pending CFA.'
                ];
            }
        }

        // Validate explicit reschedule date/time before persisting Rescheduled finalization
        if ($outcome === 'Rescheduled' && $status === 'Finalized') {
            $nextDate = trim((string) ($data['next_hearing_date'] ?? $data['reschedule_date'] ?? ''));
            $nextTime = trim((string) ($data['next_hearing_time'] ?? ''));
            if ($nextDate !== '') {
                $candidateDt = ($nextTime !== '')
                    ? $nextDate . ' ' . (strlen($nextTime) === 5 ? ($nextTime . ':00') : $nextTime)
                    : $nextDate;
                require_once __DIR__ . '/Hearing.php';
                $hmValidator = new Hearing($this->conn);
                $duration = !empty($hearing['duration_minutes']) ? (int) $hearing['duration_minutes'] : 45;
                $schedVal = $hmValidator->validateHearingOperatingHours($candidateDt, $duration, (string) $hearing['hearing_type']);
                if (empty($schedVal['valid'])) {
                    return [
                        'success' => false,
                        'message' => $schedVal['message'] ?? 'Selected reschedule date and time violate barangay hearing operating hours.'
                    ];
                }
            }
        }

        $manageTx = false;
        try {
            if (!$this->conn->inTransaction()) {
                $this->conn->beginTransaction();
                $manageTx = true;
            }

            $sql = "
                INSERT INTO hearing_minutes (
                    hearing_id, case_id, session_type, opening_conducted, identity_verified,
                    complaint_reviewed, complainant_statement, respondent_statement,
                    main_dispute_identified, settlement_discussion_notes, caucus_conducted,
                    caucus_notes, previous_proposal, new_proposal, counteroffer,
                    additional_evidence_notes, session_outcome, status, agenda_topics,
                    agreements_action_items, unresolved_issues, finalized_by, finalized_at,
                    outcome_remarks, actual_end_time, recorded_by
                ) VALUES (
                    ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                )
                ON DUPLICATE KEY UPDATE
                    session_type = VALUES(session_type),
                    opening_conducted = VALUES(opening_conducted),
                    identity_verified = VALUES(identity_verified),
                    complaint_reviewed = VALUES(complaint_reviewed),
                    complainant_statement = VALUES(complainant_statement),
                    respondent_statement = VALUES(respondent_statement),
                    main_dispute_identified = VALUES(main_dispute_identified),
                    settlement_discussion_notes = VALUES(settlement_discussion_notes),
                    caucus_conducted = VALUES(caucus_conducted),
                    caucus_notes = VALUES(caucus_notes),
                    previous_proposal = VALUES(previous_proposal),
                    new_proposal = VALUES(new_proposal),
                    counteroffer = VALUES(counteroffer),
                    additional_evidence_notes = VALUES(additional_evidence_notes),
                    session_outcome = VALUES(session_outcome),
                    status = VALUES(status),
                    agenda_topics = VALUES(agenda_topics),
                    agreements_action_items = VALUES(agreements_action_items),
                    unresolved_issues = VALUES(unresolved_issues),
                    finalized_by = VALUES(finalized_by),
                    finalized_at = VALUES(finalized_at),
                    outcome_remarks = VALUES(outcome_remarks),
                    actual_end_time = VALUES(actual_end_time),
                    recorded_by = VALUES(recorded_by),
                    updated_at = CURRENT_TIMESTAMP
            ";

            $stmt = $this->conn->prepare($sql);
            $stmt->execute([
                $hearingId, $caseId, $dbSessionType, $opening, $identity,
                $reviewed, $compStmt ?: null, $respStmt ?: null,
                $dispute ?: null, $discussion ?: null, $caucus,
                $caucusNotes ?: null, $prevProposal ?: null, $newProposal ?: null, $counteroffer ?: null,
                $additionalEvidence ?: null, $outcome, $status, $agendaTopics ?: null,
                $actionItems ?: null, $unresolvedIssues ?: null, $finalizedBy, $finalizedAt,
                $remarks ?: null, $actualEndTime, $userId
            ]);

            // Only conclude the hearing session when minutes are Finalized; saving a Draft leaves the session open.
            if ($status === 'Finalized') {
                $endTimestamp = $actualEndTime ?: date('Y-m-d H:i:s');
                try {
                    $updH = $this->conn->prepare("
                        UPDATE hearings
                        SET actual_end_time = ?,
                            actual_duration_minutes = CASE
                                WHEN actual_start_time IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, actual_start_time, ?)
                                ELSE COALESCE(actual_duration_minutes, duration_minutes, 45)
                            END,
                            queue_status = 'Concluded',
                            status = IF(status IN ('Cancelled', 'Office Cancelled'), status, 'Completed')
                        WHERE hearing_id = ?
                    ");
                    $updH->execute([$endTimestamp, $endTimestamp, $hearingId]);
                } catch (Throwable $updEx) {
                    // Safe fallback if elastic duration / queue columns are absent
                    $updFallback = $this->conn->prepare("
                        UPDATE hearings
                        SET actual_end_time = ?,
                            status = IF(status IN ('Cancelled', 'Office Cancelled'), status, 'Completed')
                        WHERE hearing_id = ?
                    ");
                    $updFallback->execute([$endTimestamp, $hearingId]);
                }
            }

            // Outcome workflow triggers
            if ($outcome === 'Settled') {
                // Separate hearing minutes from formal signed settlement (Order 4A):
                // recording an agreement in minutes leaves case disposition and deadlines pending
                // until staff record the signed and attested KP Form 16 settlement.
                $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $updStage = $this->conn->prepare("
                    INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
                    VALUES (?, ?, 'Awaiting Outcome', 'Settled', ?, NULL)
                    ON DUPLICATE KEY UPDATE
                        stage_status = 'Awaiting Outcome',
                        outcome = 'Settled',
                        outcome_remarks = VALUES(outcome_remarks),
                        completed_at = NULL,
                        updated_at = CURRENT_TIMESTAMP
                ");
                $updStage->execute([
                    $caseId,
                    $stageType,
                    $remarks ?: 'Agreement reached in hearing minutes; pending signed and attested Amicable Settlement (KP Form 16).'
                ]);

                $histMsg = sprintf('%s session concluded: Parties reached an agreement in minutes. Case disposition remains pending until the Amicable Settlement (KP Form 16) is signed and attested.', $sessionType);
                $this->logCaseHistory($caseId, $hearing['case_status'] ?? $stageType, $histMsg, $userId);
            } elseif ($outcome === 'Dismissed' && $status === 'Finalized') {
                $updCase = $this->conn->prepare("UPDATE cases SET case_status = 'Dismissed', updated_at = NOW() WHERE case_id = ?");
                $updCase->execute([$caseId]);

                $updComp = $this->conn->prepare("UPDATE complaints co INNER JOIN cases c ON c.complaint_id = co.complaint_id SET co.status = 'Dismissed', co.updated_at = NOW() WHERE c.case_id = ?");
                $updComp->execute([$caseId]);

                $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $updStage = $this->conn->prepare("
                    INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
                    VALUES (?, ?, 'Completed', 'Dismissed', ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        stage_status = 'Completed',
                        outcome = 'Dismissed',
                        outcome_remarks = VALUES(outcome_remarks),
                        completed_at = NOW(),
                        updated_at = CURRENT_TIMESTAMP
                ");
                $updStage->execute([$caseId, $stageType, $remarks ?: 'Dismissed due to complainant non-appearance']);

                $histMsg = sprintf('%s session concluded: Complaint dismissed due to unexcused absence/non-appearance of the complainant.', $sessionType);
                $this->logCaseHistory($caseId, 'Dismissed', $histMsg, $userId);
            } elseif ($outcome === 'Dismissed') {
                $histMsg = sprintf('%s draft minutes saved with Dismissed outcome (pending finalization).', $sessionType);
                $this->logCaseHistory($caseId, $hearing['case_status'] ?? 'Mediation', $histMsg, $userId);
            } elseif ($outcome === 'Failed') {
                $histMsg = sprintf('%s session concluded: Mediation failed to reach settlement.', $sessionType);
                $this->logCaseHistory($caseId, $hearing['case_status'] ?? 'Mediation', $histMsg, $userId);
            } elseif ($outcome === 'Elevate to Pangkat') {
                $histMsg = sprintf('%s session concluded without settlement: Mediation marked unsuccessful and ready for Pangkat referral review.', $sessionType);
                $this->logCaseHistory($caseId, $hearing['case_status'] ?? 'Mediation', $histMsg, $userId);
            } elseif ($outcome === 'Pending CFA') {
                $histMsg = sprintf('%s session concluded: Conciliation unsuccessful. Eligible for Certificate to File Action (KP Form 20).', $sessionType);
                $this->logCaseHistory($caseId, $hearing['case_status'], $histMsg, $userId);
            } elseif ($outcome === 'Arbitration' && $status === 'Finalized') {
                $histMsg = sprintf('%s session concluded: Parties voluntarily agreed in writing to submit their dispute to binding arbitration under RA 7160 Sec. 413 (KP Form 14).', $sessionType);
                $this->logCaseHistory($caseId, 'Arbitration', $histMsg, $userId);

                $updCase = $this->conn->prepare("UPDATE cases SET case_status = 'Arbitration', updated_at = NOW() WHERE case_id = ?");
                $updCase->execute([$caseId]);
                $updComp = $this->conn->prepare("UPDATE complaints co INNER JOIN cases c ON c.complaint_id = co.complaint_id SET co.status = 'Arbitration', co.updated_at = NOW() WHERE c.case_id = ?");
                $updComp->execute([$caseId]);

                $chkArb = $this->conn->prepare("SELECT arbitration_id FROM arbitration_records WHERE case_id = ? LIMIT 1");
                $chkArb->execute([$caseId]);
                $arbId = $chkArb->fetchColumn();
                if (!$arbId) {
                    $insArb = $this->conn->prepare("
                        INSERT INTO arbitration_records (
                            case_id, agreement_date, agreement_signed, agreement_repudiation_status,
                            repudiation_deadline, award_deadline, award_details
                        )
                        VALUES (?, CURDATE(), 1, 'Within Repudiation Period', DATE_ADD(CURDATE(), INTERVAL 5 DAY), DATE_ADD(CURDATE(), INTERVAL 15 DAY), ?)
                    ");
                    $insArb->execute([
                        $caseId,
                        $remarks ?: 'Both parties voluntarily agreed in writing to submit their dispute to binding arbitration under RA 7160 Sec. 413.'
                    ]);
                }

                $upsertStage = $this->conn->prepare("
                    INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
                    VALUES (?, ?, 'Completed', 'Arbitration', ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        stage_status = 'Completed',
                        outcome = 'Arbitration',
                        outcome_remarks = VALUES(outcome_remarks),
                        completed_at = VALUES(completed_at),
                        updated_at = CURRENT_TIMESTAMP
                ");
                $upsertStage->execute([$caseId, $hearing['hearing_type'], $remarks ?: 'Agreed to voluntary arbitration']);
            } elseif ($outcome === 'Arbitration Award') {
                $histMsg = sprintf('%s session concluded: Arbitration proceedings concluded. Ready for Arbitration Award.', $sessionType);
                $this->logCaseHistory($caseId, 'Arbitration', $histMsg, $userId);
            } elseif ($outcome === 'Party Absent') {
                $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $histMsg = sprintf('%s session concluded: Non-appearance recorded (Party Absent). Show-cause proceedings initiated.', $sessionType);
                $this->logCaseHistory($caseId, $hearing['case_status'] ?? $stageType, $histMsg, $userId);
            } elseif ($outcome === 'Rescheduled') {
                $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $histMsg = sprintf('%s session concluded: Session reset / rescheduled.', $sessionType);
                $this->logCaseHistory($caseId, $hearing['case_status'] ?? $stageType, $histMsg, $userId);
            }

            if ($status === 'Finalized') {
                $this->logCaseHistory($caseId, $hearing['case_status'] ?? 'Mediation', "Session minutes for hearing #{$hearingId} ({$sessionType}) finalized and locked.", $userId);
            }

            if ($manageTx && $this->conn->inTransaction()) {
                $this->conn->commit();
            }

            // A qualifying finalized unsuccessful Mediation session becomes Ready for Referral,
            // leaving opening Conciliation and records handoff strictly to CaseStage::referToPangkat().
            if ($status === 'Finalized'
                && in_array($outcome, ['Elevate to Pangkat', 'Failed'], true)
                && in_array($hearing['hearing_type'], ['Initial Hearing', 'Mediation'], true)) {
                $this->syncMediationReferralReadiness($caseId, $remarks ?: null);
            }

            // Post-commit triggers for Dismissed, Party Absent, Rescheduled (only once Finalized)
            $rescheduledHearingInfo = null;
            if ($status === 'Finalized') {
                if ($outcome === 'Dismissed') {
                    $this->generateKp21OnDismissed($caseId, $hearingId, $userId);
                } elseif ($outcome === 'Party Absent') {
                    $this->handlePartyAbsentOutcome($hearing, $data, $userId, $sessionType, $remarks);
                } elseif ($outcome === 'Rescheduled') {
                    $rescheduledHearingInfo = $this->handleRescheduledSession($hearing, $data, $userId, $remarks);
                }
            }

            $nextBook = $this->maybeBookNextHearingFromMinutes($hearing, $data, $userId, $caseId, $sessionType, $outcome);
            $nextHearingBooked = $nextBook['booked'];
            $nextHearingInfo = $nextBook['info'];
            $nextHearingError = $nextBook['error'];

            $response = [
                'success' => true,
                'message' => ($status === 'Finalized') ? 'Hearing session minutes finalized and locked successfully.' : 'Hearing session minutes saved successfully.',
                'hearing_id' => $hearingId,
                'outcome' => $outcome,
                'status' => $status,
                'case_id' => $caseId
            ];

            if ($nextHearingBooked && $nextHearingInfo) {
                $response['next_hearing_booked'] = true;
                $response['next_hearing'] = $nextHearingInfo;
                if (!empty($nextHearingInfo['already_existed'])) {
                    $response['message'] .= ' (Next session is already scheduled).';
                } else {
                    $response['message'] .= ' Next mediation session was also booked successfully without summons.';
                }
            } elseif ($nextHearingError) {
                $response['next_hearing_error'] = $nextHearingError;
                $response['message'] .= ' (Note: Next hearing could not be scheduled: ' . $nextHearingError . ')';
            }

            if ($rescheduledHearingInfo) {
                if (!empty($rescheduledHearingInfo['success'])) {
                    $response['rescheduled_hearing'] = $rescheduledHearingInfo;
                } else {
                    $response['reschedule_error'] = $rescheduledHearingInfo['message'] ?? 'Unable to create rescheduled hearing.';
                }
            }

            return $response;
        } catch (Throwable $e) {
            if ($manageTx && $this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log('HearingMinutes save error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to save hearing minutes: ' . $e->getMessage()];
        }
    }

    private function maybeBookNextHearingFromMinutes(array $hearing, array $data, int $userId, int $caseId, string $sessionType, string $outcome): array
    {
        $nextHearingBooked = false;
        $nextHearingInfo = null;
        $nextHearingError = null;

        $shouldBookNext = (
            (!empty($data['book_next_hearing']) || in_array($outcome, ['Continue Mediation', 'Continue Conciliation'], true)) &&
            !empty($data['next_hearing_date']) &&
            !empty($data['next_hearing_time'])
        );

        if ($shouldBookNext) {
            $nextDate = trim((string) $data['next_hearing_date']);
            $nextTime = trim((string) $data['next_hearing_time']);
            $nextDateTime = $nextDate . ' ' . (strlen($nextTime) === 5 ? ($nextTime . ':00') : $nextTime);
            $targetType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';

            $checkNext = $this->conn->prepare("
                SELECT hearing_id, hearing_date, venue FROM hearings
                WHERE case_id = ? AND hearing_type = ? AND hearing_date > ? AND status NOT IN ('Cancelled', 'Office Cancelled')
                ORDER BY hearing_date ASC LIMIT 1
            ");
            $checkNext->execute([$caseId, $targetType, $hearing['hearing_date']]);
            $alreadyScheduled = $checkNext->fetch(PDO::FETCH_ASSOC);

            if (!$alreadyScheduled) {
                require_once __DIR__ . '/Hearing.php';
                require_once __DIR__ . '/../services/DeadlineService.php';

                try {
                    $hearingModel = new Hearing($this->conn);
                    $venue = trim((string) ($data['next_hearing_venue'] ?? '')) ?: ($hearing['venue'] ?: 'Lupon Court Room');
                    $presiderId = !empty($data['next_hearing_presider_id']) ? (int) $data['next_hearing_presider_id'] : ($hearing['presiding_officer_id'] ?? null);

                    $schedValues = [
                        'case_id' => $caseId,
                        'hearing_type' => $targetType,
                        'hearing_date' => $nextDateTime,
                        'venue' => $venue,
                        'remarks' => sprintf('Directly booked from %s session minutes (parties personally notified; summons KP Form 9 suppressed under RA 7160 Sec. 410).', $sessionType),
                        'presiding_officer_id' => $presiderId,
                        'duration_minutes' => 45,
                        'schedule_reviewed' => '1'
                    ];

                    $deadline = DeadlineService::deadlineForHearing($targetType, $nextDateTime, $this->conn, $caseId);
                    $bookResult = $hearingModel->createProgression($schedValues, $deadline, $userId);

                    if (!empty($bookResult['success'])) {
                        $nextHearingBooked = true;
                        $nextHearingInfo = [
                            'hearing_id' => $bookResult['hearing_id'],
                            'sequence' => $bookResult['sequence'] ?? 2,
                            'hearing_date' => $nextDateTime,
                            'hearing_type' => $targetType,
                            'venue' => $venue,
                            'summons_suppressed' => true
                        ];
                        $ord = $hearingModel->ordinal($bookResult['sequence'] ?? 2);
                        $this->logCaseHistory(
                            $caseId,
                            $hearing['case_status'] ?? 'Mediation',
                            "Scheduled {$ord} {$targetType} for {$nextDateTime} directly from session minutes. Summons (KP Form 9) suppressed under RA 7160 Sec. 410.",
                            $userId
                        );
                    } else {
                        $nextHearingError = $bookResult['message'] ?? 'Unable to schedule next hearing session.';
                    }
                } catch (Throwable $schedEx) {
                    error_log('Error booking next hearing from minutes: ' . $schedEx->getMessage());
                    $nextHearingError = $schedEx->getMessage();
                }
            } else {
                $nextHearingBooked = true;
                $nextHearingInfo = [
                    'hearing_id' => $alreadyScheduled['hearing_id'],
                    'hearing_date' => $alreadyScheduled['hearing_date'],
                    'venue' => $alreadyScheduled['venue'],
                    'already_existed' => true
                ];
            }
        }

        return ['booked' => $nextHearingBooked, 'info' => $nextHearingInfo, 'error' => $nextHearingError];
    }

    public function updateOutcome(array $data, int $userId): array
    {
        $hearingId = (int) ($data['hearing_id'] ?? 0);
        if ($hearingId <= 0) {
            return ['success' => false, 'message' => 'Valid hearing ID is required.'];
        }

        $hStmt = $this->conn->prepare("
            SELECT h.hearing_id, h.case_id, h.hearing_type, h.hearing_date, h.venue, h.presiding_officer_id, h.status, h.queue_status,
                   c.case_status, c.case_number, c.complaint_id
            FROM hearings h
            INNER JOIN cases c ON c.case_id = h.case_id
            WHERE h.hearing_id = ?
            LIMIT 1
        ");
        $hStmt->execute([$hearingId]);
        $hearing = $hStmt->fetch(PDO::FETCH_ASSOC);
        if (!$hearing) {
            return ['success' => false, 'message' => 'Specified hearing session record was not found.'];
        }

        $finalCaseStatuses = ['Settled', 'Resolved', 'Completed', 'Dismissed', 'Archived', 'CFA Issued', 'For CFA', 'Repudiated', 'Arbitration', 'Arbitration Award', 'Closed', 'Endorsed to Court', 'Certified'];
        if (in_array((string) $hearing['case_status'], $finalCaseStatuses, true)) {
            return ['success' => false, 'message' => 'This concluded case is read-only; outcome cannot be changed.'];
        }

        $minStmt = $this->conn->prepare("SELECT * FROM hearing_minutes WHERE hearing_id = ? LIMIT 1");
        $minStmt->execute([$hearingId]);
        $existing = $minStmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing || ($existing['status'] ?? '') !== 'Finalized') {
            return $this->save($data, $userId);
        }

        $allowedOutcomes = [
            'Pending', 'Continue Mediation', 'Continue Conciliation', 'Continue Arbitration',
            'Settled', 'Failed', 'Party Absent', 'Rescheduled',
            'Elevate to Pangkat', 'Dismissed', 'Pending CFA', 'Arbitration', 'Arbitration Award', 'Repudiated'
        ];
        $outcome = trim((string) ($data['session_outcome'] ?? $existing['session_outcome'] ?? 'Pending'));
        if (!in_array($outcome, $allowedOutcomes, true)) {
            $outcome = 'Pending';
        }

        if ($outcome === 'Pending CFA') {
            $checkConcilStmt = $this->conn->prepare("
                SELECT hearing_id FROM hearings
                WHERE case_id = ? AND hearing_type = 'Conciliation' AND status NOT IN ('Cancelled', 'Office Cancelled')
                LIMIT 1
            ");
            $checkConcilStmt->execute([(int) $hearing['case_id']]);
            if (!$checkConcilStmt->fetchColumn()) {
                return ['success' => false, 'message' => 'Cannot finalize session with Pending CFA before a Conciliation hearing has been conducted.'];
            }
        }

        $remarks = mb_substr(trim(strip_tags((string) ($data['outcome_remarks'] ?? ''))), 0, 5000);
        $rawEnd = trim((string) ($data['actual_end_time'] ?? ''));
        $actualEndTime = null;
        if ($rawEnd !== '') {
            $datePart = substr((string) ($hearing['hearing_date'] ?? date('Y-m-d')), 0, 10);
            $actualEndTime = (strlen($rawEnd) <= 5) ? ($datePart . ' ' . $rawEnd . ':00') : date('Y-m-d H:i:s', strtotime($rawEnd));
        }

        $caseId = (int) $hearing['case_id'];
        $sessionType = (string) ($existing['session_type'] ?? $hearing['hearing_type'] ?? '1st Mediation');

        try {
            $this->conn->beginTransaction();

            $this->conn->prepare("
                UPDATE hearing_minutes
                SET session_outcome = ?,
                    outcome_remarks = ?,
                    actual_end_time = COALESCE(?, actual_end_time),
                    recorded_by = ?,
                    updated_at = CURRENT_TIMESTAMP
                WHERE hearing_id = ? AND status = 'Finalized'
            ")->execute([$outcome, $remarks ?: null, $actualEndTime, $userId, $hearingId]);

            if ($actualEndTime !== null) {
                $this->conn->prepare("UPDATE hearings SET actual_end_time = ? WHERE hearing_id = ?")
                    ->execute([$actualEndTime, $hearingId]);
            }

            if ($outcome === 'Settled') {
                $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $this->conn->prepare("
                    INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
                    VALUES (?, ?, 'Awaiting Outcome', 'Settled', ?, NULL)
                    ON DUPLICATE KEY UPDATE
                        stage_status = 'Awaiting Outcome',
                        outcome = 'Settled',
                        outcome_remarks = VALUES(outcome_remarks),
                        completed_at = NULL,
                        updated_at = CURRENT_TIMESTAMP
                ")->execute([
                    $caseId,
                    $stageType,
                    $remarks ?: 'Agreement reached in hearing outcome; pending signed and attested Amicable Settlement (KP Form 16).'
                ]);
            } elseif ($outcome === 'Dismissed') {
                $this->conn->prepare("UPDATE cases SET case_status = 'Dismissed', updated_at = NOW() WHERE case_id = ?")->execute([$caseId]);
                $this->conn->prepare("UPDATE complaints co INNER JOIN cases c ON c.complaint_id = co.complaint_id SET co.status = 'Dismissed', co.updated_at = NOW() WHERE c.case_id = ?")->execute([$caseId]);
                $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $this->conn->prepare("
                    INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
                    VALUES (?, ?, 'Completed', 'Dismissed', ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        stage_status = 'Completed',
                        outcome = 'Dismissed',
                        outcome_remarks = VALUES(outcome_remarks),
                        completed_at = COALESCE(completed_at, NOW()),
                        updated_at = CURRENT_TIMESTAMP
                ")->execute([$caseId, $stageType, $remarks ?: 'Case dismissed during hearing session.']);
            } elseif ($outcome === 'Arbitration') {
                $this->conn->prepare("UPDATE cases SET case_status = 'Arbitration', updated_at = NOW() WHERE case_id = ?")->execute([$caseId]);
                $this->conn->prepare("UPDATE complaints co INNER JOIN cases c ON c.complaint_id = co.complaint_id SET co.status = 'Arbitration', co.updated_at = NOW() WHERE c.case_id = ?")->execute([$caseId]);
                $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $this->conn->prepare("
                    INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
                    VALUES (?, ?, 'Completed', 'Arbitration', ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        stage_status = 'Completed',
                        outcome = 'Arbitration',
                        outcome_remarks = VALUES(outcome_remarks),
                        completed_at = COALESCE(completed_at, NOW()),
                        updated_at = CURRENT_TIMESTAMP
                ")->execute([$caseId, $stageType, $remarks ?: 'Parties agreed to submit dispute to Voluntary Arbitration.']);
            }

            $this->logCaseHistory($caseId, $hearing['case_status'] ?? 'Mediation', "Updated Step 3 outcome for hearing #{$hearingId} ({$sessionType}) to {$outcome} while preserving finalized minutes.", $userId);
            $this->conn->commit();

            if (in_array($outcome, ['Elevate to Pangkat', 'Failed'], true)
                && in_array($hearing['hearing_type'], ['Initial Hearing', 'Mediation'], true)) {
                $this->syncMediationReferralReadiness($caseId, $remarks ?: null);
            }

            $rescheduledHearingInfo = null;
            if ($outcome === 'Dismissed') {
                $this->generateKp21OnDismissed($caseId, $hearingId, $userId);
            } elseif ($outcome === 'Party Absent') {
                $this->handlePartyAbsentOutcome($hearing, $data, $userId, $sessionType, $remarks);
            } elseif ($outcome === 'Rescheduled') {
                $rescheduledHearingInfo = $this->handleRescheduledSession($hearing, $data, $userId, $remarks);
            }

            $nextBook = $this->maybeBookNextHearingFromMinutes($hearing, $data, $userId, $caseId, $sessionType, $outcome);
            $response = [
                'success' => true,
                'message' => 'Session outcome updated cleanly. Step 2 minutes remain finalized and locked.',
                'hearing_id' => $hearingId,
                'outcome' => $outcome,
                'status' => 'Finalized',
                'case_id' => $caseId
            ];
            if (!empty($nextBook['booked']) && !empty($nextBook['info'])) {
                $response['next_hearing_booked'] = true;
                $response['next_hearing'] = $nextBook['info'];
                $response['message'] .= !empty($nextBook['info']['already_existed'])
                    ? ' (Next session is already scheduled).'
                    : ' Next session was also booked successfully.';
            } elseif (!empty($nextBook['error'])) {
                $response['next_hearing_error'] = $nextBook['error'];
                $response['message'] .= ' (Note: Next hearing could not be scheduled: ' . $nextBook['error'] . ')';
            }
            if ($rescheduledHearingInfo) {
                if (!empty($rescheduledHearingInfo['success'])) {
                    $response['rescheduled_hearing'] = $rescheduledHearingInfo;
                } else {
                    $response['reschedule_error'] = $rescheduledHearingInfo['message'] ?? 'Unable to create rescheduled hearing.';
                }
            }

            return $response;
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log('HearingMinutes updateOutcome error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to update session outcome: ' . $e->getMessage()];
        }
    }

    public function finalize(int $hearingId, int $userId): array
    {
        $minutes = $this->getByHearing($hearingId);
        if (!$minutes) {
            return ['success' => false, 'message' => 'No session minutes found to finalize. Save a draft first.'];
        }

        try {
            $stmt = $this->conn->prepare("
                UPDATE hearing_minutes
                SET status = 'Finalized',
                    finalized_by = ?,
                    finalized_at = NOW(),
                    updated_at = NOW()
                WHERE hearing_id = ?
            ");
            $stmt->execute([$userId, $hearingId]);

            $this->conn->prepare("
                UPDATE hearings
                SET queue_status = 'Concluded',
                    status = IF(status IN ('Cancelled', 'Office Cancelled', 'Rescheduled'), status, 'Completed'),
                    updated_at = NOW()
                WHERE hearing_id = ?
            ")->execute([$hearingId]);

            $caseId = (int) $minutes['case_id'];
            $outcome = $minutes['session_outcome'] ?? '';
            $hearingType = $minutes['hearing_type'] ?? '';

            if (in_array($outcome, ['Elevate to Pangkat', 'Failed'], true)
                && in_array($hearingType, ['Initial Hearing', 'Mediation'], true)) {
                $this->syncMediationReferralReadiness($caseId, $minutes['outcome_remarks'] ?? null);
            } elseif ($outcome === 'Dismissed') {
                $this->conn->prepare("UPDATE cases SET case_status = 'Dismissed', updated_at = NOW() WHERE case_id = ?")->execute([$caseId]);
                $this->conn->prepare("UPDATE complaints co INNER JOIN cases c ON c.complaint_id = co.complaint_id SET co.status = 'Dismissed', co.updated_at = NOW() WHERE c.case_id = ?")->execute([$caseId]);
                $stageType = ($hearingType === 'Conciliation') ? 'Conciliation' : 'Mediation';
                $this->conn->prepare("
                    INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
                    VALUES (?, ?, 'Completed', 'Dismissed', ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        stage_status = 'Completed',
                        outcome = 'Dismissed',
                        outcome_remarks = COALESCE(VALUES(outcome_remarks), outcome_remarks),
                        completed_at = NOW(),
                        updated_at = CURRENT_TIMESTAMP
                ")->execute([$caseId, $stageType, $minutes['outcome_remarks'] ?? 'Dismissed due to complainant non-appearance']);
                $this->generateKp21OnDismissed($caseId, $hearingId, $userId);
            } elseif ($outcome === 'Rescheduled') {
                $this->handleRescheduledSession($minutes, [], $userId, (string) ($minutes['outcome_remarks'] ?? ''));
            } elseif ($outcome === 'Party Absent') {
                $this->handlePartyAbsentOutcome($minutes, [], $userId, (string) ($minutes['session_type'] ?? $hearingType), (string) ($minutes['outcome_remarks'] ?? ''));
            }

            $this->logCaseHistory($caseId, ($minutes['case_status'] ?? 'Mediation'), "Session minutes for hearing #{$hearingId} ({$minutes['session_type']}) finalized and approved.", $userId);

            return [
                'success' => true,
                'message' => 'Session minutes finalized and locked successfully.',
                'hearing_id' => $hearingId,
                'status' => 'Finalized'
            ];
        } catch (Throwable $e) {
            return ['success' => false, 'message' => 'Unable to finalize session minutes: ' . $e->getMessage()];
        }
    }

    private function syncMediationReferralReadiness(int $caseId, ?string $remarks = null): void
    {
        require_once __DIR__ . '/CaseStage.php';
        $eligibility = CaseStage::evaluateMediationReferralEligibility($this->conn, $caseId);
        if (!empty($eligibility['already_referred']) || !empty($eligibility['is_closed'])) {
            return;
        }
        $nextStageStatus = !empty($eligibility['eligible']) ? 'Ready for Referral' : 'In Progress';
        $nextOutcome = !empty($eligibility['eligible']) ? 'Unsuccessful' : 'Pending';
        $stmt = $this->conn->prepare("
            INSERT INTO case_stages (case_id, stage_type, stage_status, outcome, outcome_remarks, completed_at)
            VALUES (?, 'Mediation', ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                stage_status = IF(stage_status = 'Referred to Pangkat', stage_status, VALUES(stage_status)),
                outcome = IF(stage_status = 'Referred to Pangkat', outcome, VALUES(outcome)),
                outcome_remarks = COALESCE(VALUES(outcome_remarks), outcome_remarks),
                completed_at = COALESCE(completed_at, VALUES(completed_at)),
                updated_at = CURRENT_TIMESTAMP
        ");
        $stmt->execute([
            $caseId,
            $nextStageStatus,
            $nextOutcome,
            $remarks,
            !empty($eligibility['eligible']) ? date('Y-m-d H:i:s') : null
        ]);
    }

    private function generateKp21OnDismissed(int $caseId, int $hearingId, int $userId): void
    {
        try {
            require_once __DIR__ . '/../services/KpFormService.php';
            $kpFormService = new KpFormService($this->conn);
            $kpFormService->generateKpForm('KP Form 21', $caseId, $userId, [
                'hearing_id' => $hearingId,
                'bypass_prerequisites' => true
            ]);
        } catch (Throwable $e) {
            error_log('Error generating KP Form 21 on Dismissed: ' . $e->getMessage());
        }
    }

    private function handlePartyAbsentOutcome(array $hearing, array $data, int $userId, string $sessionType, string $remarks): void
    {
        try {
            require_once __DIR__ . '/../services/ShowCauseService.php';
            $showCauseService = new ShowCauseService($this->conn);
            $hearingId = (int) $hearing['hearing_id'];
            $caseId = (int) $hearing['case_id'];

            // Fetch latest attendance status from hearings or input
            $checkH = $this->conn->prepare("SELECT complainant_attendance, respondent_attendance FROM hearings WHERE hearing_id = ?");
            $checkH->execute([$hearingId]);
            $curAtt = $checkH->fetch(PDO::FETCH_ASSOC);

            $compAtt = $data['complainant_attendance'] ?? $curAtt['complainant_attendance'] ?? 'Pending';
            $respAtt = $data['respondent_attendance'] ?? $curAtt['respondent_attendance'] ?? 'Pending';

            if ($compAtt !== 'Absent' && $respAtt !== 'Absent') {
                $attStmt = $this->conn->prepare("
                    SELECT cp.party_type, ha.attendance_status
                    FROM hearing_attendance ha
                    INNER JOIN complaint_parties cp ON cp.resident_id = ha.resident_id AND cp.complaint_id = ?
                    WHERE ha.hearing_id = ? AND ha.attendance_status = 'Absent'
                ");
                $attStmt->execute([(int) $hearing['complaint_id'], $hearingId]);
                $absentRows = $attStmt->fetchAll(PDO::FETCH_ASSOC);
                foreach ($absentRows as $ar) {
                    if ($ar['party_type'] === 'Complainant') $compAtt = 'Absent';
                    if ($ar['party_type'] === 'Respondent') $respAtt = 'Absent';
                }
            }

            if ($compAtt !== 'Absent' && $respAtt !== 'Absent') {
                if (!empty($data['complainant_absent'])) $compAtt = 'Absent';
                if (!empty($data['respondent_absent'])) $respAtt = 'Absent';
                if ($compAtt !== 'Absent' && $respAtt !== 'Absent') {
                    $compAtt = 'Absent';
                    $respAtt = 'Absent';
                }
            }

            // Check existing show cause hearings
            $chkSc = $this->conn->prepare("
                SELECT hearing_type FROM hearings
                WHERE rescheduled_from_id = ? AND hearing_type LIKE 'Show Cause%' AND status NOT IN ('Cancelled', 'Office Cancelled')
            ");
            $chkSc->execute([$hearingId]);
            $existingScTypes = $chkSc->fetchAll(PDO::FETCH_COLUMN);

            $needsCompSc = ($compAtt === 'Absent') && !in_array('Show Cause (Complainant)', $existingScTypes, true);
            $needsRespSc = ($respAtt === 'Absent') && !in_array('Show Cause (Respondent)', $existingScTypes, true);

            if ($needsCompSc || $needsRespSc) {
                $attData = [
                    'complainant_attendance' => ($compAtt === 'Absent') ? 'Absent' : 'Present',
                    'respondent_attendance' => ($respAtt === 'Absent') ? 'Absent' : 'Present',
                    'attendance_notes' => $remarks ?: 'Non-appearance recorded from session minutes.',
                    'bypass_service_check' => true
                ];
                $showCauseService->recordAttendance($hearingId, $attData, $userId);
            }

            $stageType = ($hearing['hearing_type'] === 'Conciliation') ? 'Conciliation' : 'Mediation';
            $histMsg = sprintf('%s session concluded: Non-appearance recorded (Party Absent). Show-cause proceedings initiated.', $sessionType);
            $this->logCaseHistory($caseId, $stageType, $histMsg, $userId);
        } catch (Throwable $e) {
            error_log('handlePartyAbsentOutcome error: ' . $e->getMessage());
        }
    }

    private function handleRescheduledSession(array $hearing, array $data, int $userId, string $remarks): ?array
    {
        try {
            $hearingId = (int) $hearing['hearing_id'];

            // Check if already rescheduled to an active hearing
            $chkResched = $this->conn->prepare("
                SELECT hearing_id, hearing_date, venue FROM hearings
                WHERE rescheduled_from_id = ? AND status NOT IN ('Cancelled', 'Office Cancelled')
                LIMIT 1
            ");
            $chkResched->execute([$hearingId]);
            $existingNew = $chkResched->fetch(PDO::FETCH_ASSOC);

            if ($existingNew) {
                return [
                    'success' => true,
                    'hearing_id' => (int) $existingNew['hearing_id'],
                    'rescheduled_date' => $existingNew['hearing_date'],
                    'venue' => $existingNew['venue'],
                    'already_existed' => true,
                ];
            }

            require_once __DIR__ . '/Hearing.php';
            $hearingModel = new Hearing($this->conn);
            $duration = !empty($hearing['duration_minutes']) ? (int) $hearing['duration_minutes'] : 45;
            $hType = (string) ($hearing['hearing_type'] ?? 'Mediation');

            $nextDate = trim((string) ($data['next_hearing_date'] ?? $data['reschedule_date'] ?? ''));
            $nextTime = trim((string) ($data['next_hearing_time'] ?? ''));
            if ($nextDate !== '' && $nextTime !== '') {
                $newDateTime = $nextDate . ' ' . (strlen($nextTime) === 5 ? ($nextTime . ':00') : $nextTime);
            } elseif ($nextDate !== '' && str_contains($nextDate, ' ')) {
                $newDateTime = $nextDate;
            } else {
                $newDateTime = null;
                $preferredTime = date('H:i:s', strtotime((string) ($hearing['hearing_date'] ?? '09:00:00')));
                foreach ([$preferredTime, '09:00:00', '13:30:00'] as $candidateTime) {
                    for ($offset = 1; $offset <= 45; $offset++) {
                        $candDt = date('Y-m-d', strtotime("+{$offset} days")) . ' ' . $candidateTime;
                        $val = $hearingModel->validateHearingOperatingHours($candDt, $duration, $hType);
                        if (!empty($val['valid'])) {
                            $newDateTime = $val['start_time'];
                            break 2;
                        }
                    }
                }
                if ($newDateTime === null) {
                    return ['success' => false, 'message' => 'No available barangay hearing operating day found in the next 45 days.'];
                }
            }

            $venue = trim((string) ($data['next_hearing_venue'] ?? '')) ?: ($hearing['venue'] ?: 'Lupon Court Room');
            $reason = $remarks ?: 'Hearing session reset / rescheduled from session minutes.';

            return $hearingModel->createRescheduledHearingWithNotices(
                $hearingId,
                $newDateTime,
                $reason,
                $userId,
                $venue
            );
        } catch (Throwable $e) {
            error_log('handleRescheduledSession error: ' . $e->getMessage());
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Retrieve prior hearing minutes or complaint narrative as carryover context.
     */
    public function getCarryoverContext(int $hearingId, int $caseId, string $hType = ''): array
    {
        if ($caseId <= 0) {
            return [];
        }

        $priorStmt = $this->conn->prepare(
            "SELECT hm.session_type, hm.main_dispute_identified, hm.complainant_statement,
                    hm.respondent_statement, hm.agenda_topics, hm.settlement_discussion_notes,
                    hm.unresolved_issues, hm.previous_proposal, hm.new_proposal, hm.counteroffer,
                    hm.agreements_action_items
             FROM hearing_minutes hm
             WHERE hm.case_id = ? AND (? <= 0 OR hm.hearing_id <> ?)
             ORDER BY hm.minute_id DESC
             LIMIT 1"
        );
        $priorStmt->execute([$caseId, $hearingId, $hearingId]);
        $prior = $priorStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($prior) {
            $proposal = trim((string) ($prior['new_proposal'] ?? ($prior['previous_proposal'] ?? ($prior['agreements_action_items'] ?? ''))));
            return [
                'carried_from_stage' => (string) ($prior['session_type'] ?? ($hType !== '' ? $hType : 'Prior Session')),
                'prior_summary' => trim((string) ($prior['settlement_discussion_notes'] ?? '')),
                'complainant_statement' => trim((string) ($prior['complainant_statement'] ?? '')),
                'respondent_statement' => trim((string) ($prior['respondent_statement'] ?? '')),
                'agenda_topics' => trim((string) ($prior['agenda_topics'] ?? '')),
                'counteroffer' => trim((string) ($prior['counteroffer'] ?? '')),
                'unresolved_issues' => trim((string) ($prior['unresolved_issues'] ?? '')),
                'previous_proposal' => $proposal,
                'agreed_terms' => $proposal,
                'main_dispute_identified' => trim((string) ($prior['main_dispute_identified'] ?? '')),
            ];
        }

        $caseStmt = $this->conn->prepare(
            "SELECT comp.complaint_title, comp.narrative, comp.requested_resolution
             FROM cases c
             JOIN complaints comp ON comp.complaint_id = c.complaint_id
             WHERE c.case_id = ?
             LIMIT 1"
        );
        $caseStmt->execute([$caseId]);
        $comp = $caseStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'carried_from_stage' => 'Complaint Intake',
            'prior_summary' => trim((string) ($comp['narrative'] ?? '')),
            'unresolved_issues' => trim((string) ($comp['requested_resolution'] ?? '')),
            'previous_proposal' => '',
            'agreed_terms' => '',
            'main_dispute_identified' => trim((string) ($comp['complaint_title'] ?? '')),
        ];
    }

    private function logCaseHistory(int $caseId, string $status, string $remarks, int $userId): void
    {
        try {
            $stmt = $this->conn->prepare("
                INSERT INTO case_history (case_id, status, remarks, updated_by)
                VALUES (?, ?, ?, ?)
            ");
            $stmt->execute([$caseId, $status, $remarks, $userId]);
        } catch (Throwable $e) {
            error_log('logCaseHistory error: ' . $e->getMessage());
        }
    }
}
