<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AuditService.php';
require_once __DIR__ . '/ComplaintInformationService.php';
require_once __DIR__ . '/ComplaintRoutingService.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/PiiCryptoService.php';
require_once __DIR__ . '/ValidationService.php';

/**
 * Step 1 (BPSO Intake & Desk Validation) service.
 * Handles online complaint validation before LISO screening, walk-in blotter
 * logging, respondent Barangay Tumana residency confirmation, and formal rejection.
 */
final class BpsoIntakeService
{
    public const MAX_NOTES_LENGTH = 2000;
    public const MAX_BLOTTER_LENGTH = 64;

    /**
     * Canonical Hold / Return action presets grouped by Resident Anti-Spam strike impact.
     */
    public const HOLD_RETURN_ACTIONS = [
        // Ask to Resubmit or Visit BPSO Desk (No strike)
        'incomplete_story' => [
            'group' => 'Ask to Resubmit or Visit BPSO Desk (No strike)',
            'label' => 'Your story is incomplete — submit again or visit BPSO desk',
            'strike' => false,
            'mode' => 'hold',
            'default_message' => 'Your story/narrative is incomplete. Please submit a clearer online report or visit the Barangay Tumana BPSO desk so staff can encode a complete blotter.',
        ],
        'unclear_respondent' => [
            'group' => 'Ask to Resubmit or Visit BPSO Desk (No strike)',
            'label' => 'Respondent name/address unclear — submit again or visit BPSO desk',
            'strike' => false,
            'mode' => 'hold',
            'default_message' => 'The respondent name or Barangay Tumana address is unclear. Please submit a clearer report online or visit the Barangay Tumana BPSO desk.',
        ],
        'custom_resubmit' => [
            'group' => 'Ask to Resubmit or Visit BPSO Desk (No strike)',
            'label' => 'Others (Specify custom message)',
            'strike' => false,
            'mode' => 'hold',
            'default_message' => '',
        ],
        // Desk Visit / Out-of-Scope Referral (No strike)
        'cannot_be_anonymous' => [
            'group' => 'Desk Visit / Out-of-Scope Referral (No strike)',
            'label' => 'Complaint cannot be anonymous — file with name or visit BPSO desk',
            'strike' => false,
            'mode' => 'hold',
            'default_message' => 'A Katarungang Pambarangay complaint cannot be processed anonymously. Please file using your registered name or visit the Barangay Tumana BPSO desk with valid ID.',
        ],
        'visit_desk_confirm' => [
            'group' => 'Desk Visit / Out-of-Scope Referral (No strike)',
            'label' => 'Visit BPSO desk with Reference Number to confirm',
            'strike' => false,
            'mode' => 'hold',
            'default_message' => 'Please visit the Barangay Tumana BPSO desk with your Complaint Reference Number to confirm your filing details.',
        ],
        'outside_tumana' => [
            'group' => 'Desk Visit / Out-of-Scope Referral (No strike)',
            'label' => 'Outside Barangay Tumana — file at proper barangay',
            'strike' => false,
            'mode' => 'hold',
            'default_message' => 'The respondent resides outside Barangay Tumana. Under R.A. 7160, please file this complaint at the barangay where the respondent resides, or visit our BPSO desk for assistance.',
        ],
        'police_emergency' => [
            'group' => 'Desk Visit / Out-of-Scope Referral (No strike)',
            'label' => 'Police / emergency matter — report to PNP / hotline',
            'strike' => false,
            'mode' => 'hold',
            'default_message' => 'This matter involves urgent police or emergency response outside Katarungang Pambarangay coverage. Please report immediately to the Philippine National Police (PNP Marikina) or emergency hotline.',
        ],
        // Return / Reject Submission (Auto +1 Strike)
        'reject_unusable' => [
            'group' => 'Return / Reject Submission (Auto +1 Strike)',
            'label' => 'Return / Reject — Unusable / severely incomplete (Auto +1 Strike)',
            'strike' => true,
            'mode' => 'reject',
            'strike_reason' => 'BPSO returned unusable / severely incomplete submission',
            'default_message' => 'Your online submission was returned because the information provided is severely incomplete or unusable. Please visit the BPSO desk in person for assistance.',
        ],
        'reject_duplicate' => [
            'group' => 'Return / Reject Submission (Auto +1 Strike)',
            'label' => 'Return / Reject — Duplicate report already exists (Auto +1 Strike)',
            'strike' => true,
            'mode' => 'reject',
            'strike_reason' => 'BPSO rejected duplicate online submission',
            'default_message' => 'Your online submission was returned as a duplicate of an existing complaint or blotter entry already on file.',
        ],
        'reject_spam' => [
            'group' => 'Return / Reject Submission (Auto +1 Strike)',
            'label' => 'Return / Reject — Spam / Prank / Abuse (Auto +1 Strike)',
            'strike' => true,
            'mode' => 'reject',
            'strike_reason' => 'BPSO rejected submission as spam / prank / abuse',
            'default_message' => 'Your online submission was rejected as invalid/spam under Barangay Tumana online filing rules.',
        ],
    ];

    private PDO $db;
    private AuditService $audit;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? (new Database())->connect();
        $this->audit = new AuditService($this->db);
    }

    public static function generateBlotterNumber(int $complaintId): string
    {
        return sprintf('BLT-%s-%06d', date('Y'), max(1, $complaintId));
    }

    /**
     * Heuristic helper for pre-populating the BPSO Tumana residency check from respondent address fields.
     */
    public static function looksLikeTumanaAddress(?string $barangay, ?string $purok, ?string $address, int $isTenant = 0): bool
    {
        if ($isTenant === 2 || strcasecmp(trim((string) $purok), 'Non-Resident') === 0) {
            return false;
        }
        $combined = strtolower(trim(implode(' ', array_filter([$barangay, $purok, $address]))));
        if ($combined === '') {
            return false;
        }
        if (str_contains($combined, 'non-resident') || str_contains($combined, 'outside tumana')) {
            return false;
        }
        return str_contains($combined, 'tumana') || preg_match('/\bpurok\b/i', (string) $purok) === 1;
    }

    /**
     * Processes a BPSO desk decision on a pending online submission:
     * - endorse: validates identity, details, and respondent Tumana residency; assigns blotter no; forwards to LISO.
     * - request_info: sends a clarification request to the online resident portal.
     * - reject: rejects incomplete or non-Tumana filings with a reason + walk-in desk guidance.
     *
     * @param array<string, mixed> $payload
     */
    public function reviewOnlineIntake(int $complaintId, string $action, array $payload, int $actorUserId): array
    {
        if ($complaintId <= 0 || $actorUserId <= 0) {
            return ['success' => false, 'message' => 'A valid complaint and authorized BPSO/staff account are required.'];
        }

        $normalizedAction = strtolower(trim($action));
        if (!in_array($normalizedAction, ['classify', 'grievance', 'endorse', 'request_info', 'send_notice', 'reject'], true)) {
            return ['success' => false, 'message' => 'Select a valid BPSO review action.'];
        }

        $concernType = ucfirst(strtolower(trim((string) ($payload['concern_type'] ?? ''))));
        if ($concernType !== '' && !in_array($concernType, ['Complaint', 'Grievance'], true)) {
            return ['success' => false, 'message' => 'Classify the concern as Complaint or Grievance.'];
        }

        $privateNotes = trim((string) ($payload['private_notes'] ?? $payload['bpso_private_notes'] ?? ''));
        if ($privateNotes !== '' && (mb_strlen($privateNotes) > self::MAX_NOTES_LENGTH || !ValidationService::text($privateNotes, true))) {
            return ['success' => false, 'message' => 'Private BPSO remarks must be 2,000 characters or fewer.'];
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "SELECT c.complaint_id, c.intake_source, c.concern_type, c.intake_reference, c.complaint_title,
                        c.bpso_status, c.bpso_blotter_no, c.status, c.screening_decision,
                        c.submitted_by, c.is_draft, c.routing_route, c.assigned_queue,
                        cs.case_id
                 FROM complaints c
                 LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
                 WHERE c.complaint_id = ? AND c.deleted_at IS NULL
                 FOR UPDATE"
            );
            $stmt->execute([$complaintId]);
            $complaint = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$complaint || !empty($complaint['is_draft']) || ($complaint['assigned_queue'] ?? '') === 'RESIDENT_DRAFT') {
                throw new DomainException('Complaint record was not found.');
            }
            if (!empty($complaint['case_id'])) {
                throw new DomainException('This complaint is already formally docketed.');
            }
            if (($complaint['bpso_status'] ?? '') === 'Endorsed to LISO') {
                throw new DomainException('This complaint has already been logged in the blotter and endorsed to LISO.');
            }
            if (!in_array((string) ($complaint['bpso_status'] ?? ''), ['Pending BPSO Review', 'Needs Clarification', 'Rejected'], true)) {
                throw new DomainException('This complaint is not awaiting BPSO validation.');
            }

            if ($normalizedAction === 'classify') {
                if ($concernType === '') {
                    throw new DomainException('Choose Complaint or Grievance before saving the classification.');
                }
                $queue = $concernType === 'Complaint' ? 'BPSO_VALIDATION' : 'BPSO_GRIEVANCE';
                $hasNotesKey = array_key_exists('private_notes', $payload) || array_key_exists('bpso_private_notes', $payload);
                if ($hasNotesKey) {
                    $this->db->prepare('UPDATE complaints SET concern_type = ?, assigned_queue = ?, bpso_private_notes = ?, bpso_reviewed_by = ?, bpso_reviewed_at = NOW() WHERE complaint_id = ?')
                        ->execute([$concernType, $queue, $privateNotes !== '' ? $privateNotes : null, $actorUserId, $complaintId]);
                } else {
                    $this->db->prepare('UPDATE complaints SET concern_type = ?, assigned_queue = ?, bpso_reviewed_by = ?, bpso_reviewed_at = NOW() WHERE complaint_id = ?')
                        ->execute([$concernType, $queue, $actorUserId, $complaintId]);
                }
                $this->audit->logStrict($actorUserId, 'BPSO Classified Concern', 'Complaints', $complaintId, [
                    'after' => ['concern_type' => $concernType, 'assigned_queue' => $queue],
                ]);
                $this->db->commit();
                return ['success' => true, 'concern_type' => $concernType, 'message' => "Concern classified as {$concernType}."];
            }

            if ($normalizedAction === 'grievance') {
                $handlingNote = trim((string) ($payload['handling_note'] ?? $payload['resolution_notes'] ?? $privateNotes));
                if ($handlingNote === '' || mb_strlen($handlingNote) > self::MAX_NOTES_LENGTH || !ValidationService::text($handlingNote, true)) {
                    throw new DomainException('Provide a BPSO Resolution / Handling Note (up to 2,000 characters) before saving as Grievance.');
                }
                $notesToStore = $privateNotes !== '' ? $privateNotes : $handlingNote;
                $this->db->prepare(
                    "UPDATE complaints
                     SET concern_type = 'Grievance',
                         assigned_queue = 'BPSO_GRIEVANCE',
                         status = 'BPSO Grievance',
                         resolution_notes = ?,
                         bpso_private_notes = ?,
                         bpso_reviewed_by = ?,
                         bpso_reviewed_at = NOW()
                     WHERE complaint_id = ?"
                )->execute([$handlingNote, $notesToStore, $actorUserId, $complaintId]);

                $this->audit->logStrict($actorUserId, 'BPSO Retained Concern as Grievance', 'Complaints', $complaintId, [
                    'after' => [
                        'concern_type' => 'Grievance',
                        'assigned_queue' => 'BPSO_GRIEVANCE',
                        'status' => 'BPSO Grievance',
                    ],
                ]);

                $this->db->commit();
                if (!empty($complaint['submitted_by'])) {
                    $ref = (string) ($complaint['intake_reference'] ?: '#' . $complaintId);
                    $this->notifyResident(
                        (int) $complaint['submitted_by'],
                        $complaintId,
                        'Concern Retained in BPSO Grievance Queue',
                        "Your submission ({$ref}) was classified as a general barangay grievance and retained by BPSO for assistance. Note: {$handlingNote}",
                        $actorUserId,
                        'info'
                    );
                }

                return [
                    'success' => true,
                    'concern_type' => 'Grievance',
                    'bpso_status' => (string) ($complaint['bpso_status'] ?? 'Pending BPSO Review'),
                    'status' => 'BPSO Grievance',
                    'message' => 'Submission retained in the BPSO Grievance Queue.',
                ];
            }

            if ($normalizedAction === 'endorse') {
                $pendingReqStmt = $this->db->prepare(
                    'SELECT request_id FROM complaint_information_requests WHERE complaint_id = ? AND responded_at IS NULL ORDER BY request_id DESC LIMIT 1'
                );
                $pendingReqStmt->execute([$complaintId]);
                $hasUnfulfilledRequest = (bool) $pendingReqStmt->fetchColumn();
                if (
                    $hasUnfulfilledRequest
                    || ($complaint['bpso_status'] ?? '') === 'Needs Clarification'
                    || ($complaint['status'] ?? '') === 'Needs Information'
                    || ($complaint['screening_decision'] ?? '') === 'Needs Information'
                ) {
                    throw new DomainException('Cannot record in blotter or forward to LISO while a BPSO notice or clarification request to the complainant is still pending or unfulfilled.');
                }

                $identityVerified = !empty($payload['identity_verified']) || !empty($payload['bpso_identity_verified']);
                $detailsVerified = array_key_exists('details_verified', $payload) ? !empty($payload['details_verified']) : true;
                $respondentInTumana = !empty($payload['respondent_in_tumana']) || !empty($payload['bpso_respondent_in_tumana']);

                if (!$identityVerified) {
                    throw new DomainException('Confirm complainant identity verification before endorsing to LISO.');
                }
                if (!$detailsVerified) {
                    throw new DomainException('Confirm that the complaint narrative and details are complete before endorsing to LISO.');
                }
                if (!$respondentInTumana) {
                    throw new DomainException('Confirm that the respondent resides in Barangay Tumana. Complaints against non-Tumana respondents cannot be endorsed to LISO for KP proceedings—reject with walk-in/venue guidance instead.');
                }
                // Legacy API clients did not send a classification. Treat an
                // unclassified endorsement as Complaint, while explicitly
                // blocking records already classified as Grievance.
                $effectiveConcernType = $concernType !== '' ? $concernType : (string) ($complaint['concern_type'] ?? 'Unclassified');
                if ($effectiveConcernType === 'Unclassified') {
                    $effectiveConcernType = 'Complaint';
                }
                if ($effectiveConcernType !== 'Complaint') {
                    throw new DomainException('Only concerns classified as Complaint can be recorded and forwarded to LISO.');
                }

                $blotterNo = trim((string) ($payload['blotter_no'] ?? $payload['bpso_blotter_no'] ?? ''));
                if ($blotterNo === '') {
                    $blotterNo = trim((string) ($complaint['bpso_blotter_no'] ?? '')) ?: self::generateBlotterNumber($complaintId);
                }
                if (mb_strlen($blotterNo) > self::MAX_BLOTTER_LENGTH || !ValidationService::text($blotterNo)) {
                    throw new DomainException('Provide a valid blotter reference number of 64 characters or fewer.');
                }

                $assignedLisoId = filter_var($payload['liso_assigned_to'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
                $assignedDutySessionId = null;
                if ($assignedLisoId !== null) {
                    $lisoStmt = $this->db->prepare(
                        "SELECT d.duty_session_id
                         FROM liso_duty_sessions d
                         INNER JOIN users u ON u.user_id = d.user_id
                         INNER JOIN roles r ON r.role_id = u.role_id
                         WHERE d.user_id = ? AND d.active_marker = 1 AND d.ended_at IS NULL
                           AND DATE(d.started_at) = CURDATE()
                           AND u.status = 'Active' AND r.role_name = 'Lupon Member'
                         ORDER BY d.started_at DESC LIMIT 1"
                    );
                    $lisoStmt->execute([$assignedLisoId]);
                    $dutyId = $lisoStmt->fetchColumn();
                    if (!$dutyId) {
                        throw new DomainException('Selected LISO officer is not currently on active LISO duty today.');
                    }
                    $assignedDutySessionId = (int) $dutyId;
                }

                $targetQueue = (string) ($complaint['assigned_queue'] ?? '');
                if ($targetQueue === '' || $targetQueue === 'BPSO_VALIDATION') {
                    $targetQueue = 'LISO_SCREENING';
                }

                $updateSql = "UPDATE complaints
                    SET bpso_status = 'Endorsed to LISO',
                        concern_type = 'Complaint',
                        bpso_blotter_no = ?,
                        bpso_respondent_in_tumana = 1,
                        bpso_identity_verified = 1,
                        bpso_private_notes = ?,
                        bpso_rejection_reason = NULL,
                        bpso_reviewed_by = ?,
                        bpso_reviewed_at = NOW(),
                        status = 'Under Review',
                        screening_decision = 'Pending',
                        assigned_queue = ?";
                $params = [
                    $blotterNo,
                    $privateNotes !== '' ? $privateNotes : null,
                    $actorUserId,
                    $targetQueue,
                ];
                if ($assignedLisoId !== null) {
                    $updateSql .= ', liso_assigned_to = ?, liso_assigned_duty_session_id = ?, liso_assigned_at = NOW()';
                    $params[] = $assignedLisoId;
                    $params[] = $assignedDutySessionId;
                }
                $updateSql .= ' WHERE complaint_id = ?';
                $params[] = $complaintId;
                $this->db->prepare($updateSql)->execute($params);

                // If complainant has an identified resident profile with non-placeholder name & Tumana address,
                // mark residency_verified = 1 upon BPSO identity verification.
                if (!empty($complaint['submitted_by'])) {
                    $resVerifyStmt = $this->db->prepare(
                        'SELECT r.resident_id, r.first_name, r.last_name, r.purok, r.address, r.residency_verified
                         FROM resident_user_profiles p
                         INNER JOIN residents r ON r.resident_id = p.resident_id
                         WHERE p.user_id = ?
                         LIMIT 1'
                    );
                    $resVerifyStmt->execute([(int) $complaint['submitted_by']]);
                    $resRow = $resVerifyStmt->fetch(PDO::FETCH_ASSOC);
                    if ($resRow && empty($resRow['residency_verified'])) {
                        $decRes = PiiCryptoService::decryptPayload($resRow);
                        $fn = trim((string) ($decRes['first_name'] ?? ''));
                        $ln = trim((string) ($decRes['last_name'] ?? ''));
                        $hasRealName = $fn !== '' && $ln !== '' && strcasecmp($fn, 'Unverified') !== 0 && strcasecmp($ln, 'Resident') !== 0;
                        $hasAddr = trim((string) ($decRes['purok'] ?? '')) !== '' || trim((string) ($decRes['address'] ?? '')) !== '';
                        if ($hasRealName && $hasAddr) {
                            $this->db->prepare('UPDATE residents SET residency_verified = 1 WHERE resident_id = ?')
                                ->execute([(int) $resRow['resident_id']]);
                        }
                    }
                }

                $this->audit->logStrict($actorUserId, 'BPSO Endorsed Complaint to LISO', 'Complaints', $complaintId, [
                    'after' => [
                        'bpso_status' => 'Endorsed to LISO',
                        'bpso_blotter_no' => $blotterNo,
                        'bpso_respondent_in_tumana' => 1,
                        'assigned_queue' => $targetQueue,
                        'liso_assigned_to' => $assignedLisoId,
                    ],
                ]);

                $this->db->commit();
                $this->notifyAfterEndorse($complaintId, $complaint, $blotterNo, $actorUserId, $assignedLisoId);

                return [
                    'success' => true,
                    'bpso_status' => 'Endorsed to LISO',
                    'bpso_blotter_no' => $blotterNo,
                    'message' => "Logged in Blotter ({$blotterNo}) and endorsed to LISO for jurisdiction screening.",
                ];
            }

            $holdActionType = trim((string) ($payload['hold_action_type'] ?? ''));
            $holdMeta = $holdActionType !== '' ? (self::HOLD_RETURN_ACTIONS[$holdActionType] ?? null) : null;
            if ($holdActionType !== '' && $holdMeta === null) {
                throw new DomainException('Select a valid Hold / Return action type.');
            }

            if (in_array($normalizedAction, ['request_info', 'send_notice'], true)) {
                if (empty($complaint['submitted_by']) && $normalizedAction === 'request_info' && $holdMeta === null) {
                    throw new DomainException('Clarification messages can only be sent to online resident accounts. Use Reject with walk-in instructions instead.');
                }
                $requestMessage = trim((string) ($payload['request_message'] ?? $payload['notice_message'] ?? ($holdMeta['default_message'] ?? '')));
                if ($requestMessage === '' || !ValidationService::maxLength($requestMessage, ComplaintInformationService::REQUEST_LIMIT)
                    || !ValidationService::text($requestMessage, true)) {
                    throw new DomainException('Provide a clear notice for the complainant (up to 2,000 characters).');
                }
                if (!empty($complaint['submitted_by'])) {
                    $pending = $this->db->prepare('SELECT request_id FROM complaint_information_requests WHERE complaint_id = ? AND responded_at IS NULL ORDER BY request_id DESC LIMIT 1');
                    $pending->execute([$complaintId]);
                    if ($pending->fetchColumn()) {
                        throw new DomainException('Waiting for the resident to reply to the previous clarification request.');
                    }

                    $this->db->prepare('INSERT INTO complaint_information_requests (complaint_id, requested_by, request_message) VALUES (?, ?, ?)')
                        ->execute([$complaintId, $actorUserId, $requestMessage]);
                }

                $this->db->prepare(
                    "UPDATE complaints
                     SET bpso_status = 'Needs Clarification',
                         concern_type = CASE WHEN ? IN ('Complaint','Grievance') THEN ? ELSE concern_type END,
                         bpso_private_notes = ?,
                         bpso_rejection_reason = ?,
                         bpso_reviewed_by = ?,
                         bpso_reviewed_at = NOW(),
                         status = 'Needs Information',
                         screening_decision = 'Needs Information',
                         review_notes = ?
                     WHERE complaint_id = ?"
                )->execute([
                    $concernType,
                    $concernType,
                    $privateNotes !== '' ? $privateNotes : null,
                    $requestMessage,
                    $actorUserId,
                    $requestMessage,
                    $complaintId,
                ]);

                $this->audit->logStrict($actorUserId, 'BPSO Sent Resident Notice', 'Complaints', $complaintId, [
                    'after' => [
                        'bpso_status' => 'Needs Clarification',
                        'concern_type' => $concernType ?: ($complaint['concern_type'] ?? 'Unclassified'),
                        'hold_action_type' => $holdActionType ?: null,
                        'strike_added' => false,
                    ],
                ]);

                $this->db->commit();
                if (!empty($complaint['submitted_by'])) {
                    $this->notifyResident(
                        (int) $complaint['submitted_by'],
                        $complaintId,
                        'BPSO Notice and Blotter Status Update',
                        'BPSO updated your submission (' . ($complaint['intake_reference'] ?: '#' . $complaintId) . '): ' . $requestMessage . ' You may submit a clearer online report or visit the Barangay Tumana BPSO desk.',
                        $actorUserId,
                        'warning'
                    );
                }

                return [
                    'success' => true,
                    'bpso_status' => 'Needs Clarification',
                    'strike_added' => false,
                    'message' => 'Hold notice sent and blotter status updated (No strike added).',
                ];
            }

            // reject
            $reason = trim((string) ($payload['rejection_reason'] ?? $payload['reason'] ?? $payload['notice_message'] ?? ($holdMeta['default_message'] ?? '')));
            if ($reason === '' || mb_strlen($reason) > self::MAX_NOTES_LENGTH || !ValidationService::text($reason, true)) {
                throw new DomainException('Provide a clear rejection note explaining what is missing or why the complaint cannot proceed online (up to 2,000 characters).');
            }

            $respTumanaFlag = array_key_exists('respondent_in_tumana', $payload) || array_key_exists('bpso_respondent_in_tumana', $payload)
                ? ((!empty($payload['respondent_in_tumana']) || !empty($payload['bpso_respondent_in_tumana'])) ? 1 : 0)
                : null;
            $shouldAddStrike = !empty($payload['flag_spam']) || (!empty($holdMeta['strike']));

            $this->db->prepare(
                "UPDATE complaints
                 SET bpso_status = 'Rejected',
                     bpso_respondent_in_tumana = ?,
                     bpso_private_notes = ?,
                     bpso_rejection_reason = ?,
                     bpso_reviewed_by = ?,
                     bpso_reviewed_at = NOW(),
                     status = 'Rejected',
                     screening_decision = 'Rejected',
                     review_notes = ?
                 WHERE complaint_id = ?"
            )->execute([
                $respTumanaFlag,
                $privateNotes !== '' ? $privateNotes : null,
                $reason,
                $actorUserId,
                $reason,
                $complaintId,
            ]);

            $this->audit->logStrict($actorUserId, 'BPSO Rejected Complaint', 'Complaints', $complaintId, [
                'after' => [
                    'bpso_status' => 'Rejected',
                    'bpso_respondent_in_tumana' => $respTumanaFlag,
                    'hold_action_type' => $holdActionType ?: null,
                    'strike_triggered' => $shouldAddStrike,
                ],
            ]);

            $this->db->commit();
            $strikeOutcome = ['strike_added' => false];
            if ($shouldAddStrike && !empty($complaint['submitted_by'])) {
                try {
                    require_once __DIR__ . '/ResidentAntiSpamService.php';
                    $antiSpam = new ResidentAntiSpamService($this->db, $this->audit);
                    $resId = $antiSpam->resolveResidentIdByUserId((int) $complaint['submitted_by']);
                    if (!$resId) {
                        $partyResStmt = $this->db->prepare(
                            "SELECT resident_id FROM complaint_parties WHERE complaint_id = ? AND party_type = 'Complainant' ORDER BY party_id ASC LIMIT 1"
                        );
                        $partyResStmt->execute([$complaintId]);
                        $resId = (int) ($partyResStmt->fetchColumn() ?: 0) ?: null;
                    }
                    if ($resId) {
                        $strikePrefix = (string) ($holdMeta['strike_reason'] ?? 'BPSO rejected submission as spam');
                        $addRes = $antiSpam->addStrike($resId, $actorUserId, $strikePrefix . ': ' . $reason);
                        if (!empty($addRes['success'])) {
                            $strikeOutcome = [
                                'strike_added' => true,
                                'strike_count' => (int) ($addRes['strike_count'] ?? 0),
                                'restriction_level' => (string) ($addRes['restriction_level'] ?? 'none'),
                            ];
                        }
                    }
                } catch (Throwable $se) {
                    error_log('BpsoIntakeService anti-spam strike warning: ' . $se->getMessage());
                }
            }
            if (!empty($complaint['submitted_by'])) {
                $this->notifyResident(
                    (int) $complaint['submitted_by'],
                    $complaintId,
                    'Online Complaint Returned by BPSO',
                    'Your submission (' . ($complaint['intake_reference'] ?: '#' . $complaintId) . ') was not forwarded to LISO. Note: ' . $reason . ' You may visit the Barangay Tumana BPSO desk in person to file or complete your complaint walk-in.',
                    $actorUserId,
                    'warning'
                );
            }

            return array_merge([
                'success' => true,
                'bpso_status' => 'Rejected',
                'message' => !empty($strikeOutcome['strike_added'])
                    ? 'Submission rejected and +1 Resident Anti-Spam strike recorded (total strikes: ' . $strikeOutcome['strike_count'] . ').'
                    : 'Complaint rejected with reason. The complainant has been advised of the walk-in option.',
            ], $strikeOutcome);
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($e instanceof DomainException) {
                return ['success' => false, 'message' => $e->getMessage()];
            }
            error_log('BpsoIntakeService::reviewOnlineIntake error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to process BPSO intake validation right now.'];
        }
    }

    public function getValidationQueueData(int $pendingLimit = 200, int $processedLimit = 200): array
    {
        return $this->getDashboardData($pendingLimit, $processedLimit);
    }

    public function getDashboardData(int $pendingLimit = 50, int $processedLimit = 30): array
    {
        $summary = [
            'pending_online' => 0,
            'needs_clarification' => 0,
            'endorsed_today' => 0,
            'walkin_today' => 0,
            'rejected_total' => 0,
            'endorsed_total' => 0,
            'anonymous_total' => 0,
            'total_pipeline' => 0,
            'forwarding_rate' => 0,
        ];

        $counts = $this->db->query(
            "SELECT
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL AND bpso_status = 'Pending BPSO Review' THEN 1 ELSE 0 END) AS pending_online,
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL AND bpso_status = 'Needs Clarification' THEN 1 ELSE 0 END) AS needs_clarification,
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL AND bpso_status = 'Endorsed to LISO' AND DATE(bpso_reviewed_at) = CURDATE() THEN 1 ELSE 0 END) AS endorsed_today,
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL AND intake_source = 'Walk-in' AND DATE(created_at) = CURDATE() THEN 1 ELSE 0 END) AS walkin_today,
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL AND bpso_status = 'Rejected' THEN 1 ELSE 0 END) AS rejected_total,
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL AND bpso_status = 'Endorsed to LISO' THEN 1 ELSE 0 END) AS endorsed_total,
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL AND identity_submission_mode = 'Withheld' THEN 1 ELSE 0 END) AS anonymous_total,
                SUM(CASE WHEN is_draft = 0 AND deleted_at IS NULL THEN 1 ELSE 0 END) AS total_pipeline
             FROM complaints"
        )->fetch(PDO::FETCH_ASSOC);

        if ($counts) {
            foreach ($summary as $k => $_) {
                if (array_key_exists($k, $counts)) {
                    $summary[$k] = (int) ($counts[$k] ?? 0);
                }
            }
        }
        $summary['forwarding_rate'] = $summary['total_pipeline'] > 0
            ? (int) round(($summary['endorsed_total'] / $summary['total_pipeline']) * 100)
            : 0;

        $pendingOnline = $this->fetchQueueRows(
            "c.is_draft = 0 AND c.deleted_at IS NULL AND c.bpso_status IN ('Pending BPSO Review', 'Needs Clarification') AND NOT (c.concern_type = 'Grievance' AND c.assigned_queue = 'BPSO_GRIEVANCE' AND c.bpso_reviewed_at IS NOT NULL)",
            'ORDER BY c.created_at DESC, c.complaint_id DESC',
            $pendingLimit
        );

        $recentProcessed = $this->fetchQueueRows(
            "c.is_draft = 0 AND c.deleted_at IS NULL AND (c.bpso_status IN ('Endorsed to LISO', 'Rejected') OR (c.concern_type = 'Grievance' AND c.assigned_queue = 'BPSO_GRIEVANCE' AND c.bpso_reviewed_at IS NOT NULL))",
            'ORDER BY COALESCE(c.bpso_reviewed_at, c.created_at) DESC, c.complaint_id DESC',
            $processedLimit
        );

        return [
            'kpis' => $summary,
            'pending_online' => $pendingOnline,
            'recent_processed' => $recentProcessed,
        ];
    }

    private function fetchQueueRows(string $whereClause, string $orderClause, int $limit): array
    {
        $sql = "SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title,
                       LEFT(COALESCE(c.narrative, ''), 220) AS narrative_excerpt,
                       c.intake_source, c.concern_type, c.identity_submission_mode,
                       c.bpso_status, c.bpso_blotter_no, c.bpso_respondent_in_tumana,
                       c.bpso_identity_verified, c.bpso_private_notes, c.bpso_rejection_reason, c.bpso_reviewed_at,
                       c.status, c.screening_decision, c.assigned_queue, c.resolution_notes, c.incident_purok, c.incident_location,
                       c.incident_date, c.incident_time, c.created_at, cat.category_name,
                       TRIM(CONCAT_WS(' ', bu.first_name, bu.last_name)) AS bpso_reviewer_name,
                       TRIM(CONCAT_WS(' ', lu.first_name, lu.last_name)) AS liso_assigned_name,
                       (SELECT MAX(ir.responded_at) FROM complaint_information_requests ir WHERE ir.complaint_id = c.complaint_id) AS resident_replied_at,
                       (SELECT COUNT(*) FROM complaint_information_requests ir2 WHERE ir2.complaint_id = c.complaint_id AND ir2.responded_at IS NULL) AS pending_request_count
                FROM complaints c
                LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
                LEFT JOIN users bu ON bu.user_id = c.bpso_reviewed_by
                LEFT JOIN users lu ON lu.user_id = c.liso_assigned_to
                WHERE {$whereClause}
                {$orderClause}
                LIMIT {$limit}";
        $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

        $partyStmt = $this->db->prepare(
            "SELECT cp.party_type, r.first_name, r.middle_name, r.last_name, r.purok, r.address, r.is_tenant, r.residency_verified
             FROM complaint_parties cp
             INNER JOIN residents r ON r.resident_id = cp.resident_id
             WHERE cp.complaint_id = ?"
        );

        foreach ($rows as &$row) {
            $partyStmt->execute([(int) $row['complaint_id']]);
            $parties = PiiCryptoService::decryptPayload($partyStmt->fetchAll(PDO::FETCH_ASSOC));
            $complainants = [];
            $respondents = [];
            $respondentAddresses = [];
            $tumanaHint = false;
            $complainantVerified = false;
            foreach ($parties as $p) {
                $lastPart = trim((string) ($p['last_name'] ?? ''));
                $fullName = trim(implode(' ', array_filter([
                    $p['first_name'] ?? '',
                    $p['middle_name'] ?? '',
                    $lastPart !== '-' ? $lastPart : '',
                ])));
                if (strcasecmp((string) ($p['party_type'] ?? ''), 'Respondent') === 0) {
                    if ($fullName !== '') {
                        $respondents[] = $fullName;
                    }
                    $addr = trim(implode(', ', array_filter([$p['address'] ?? '', $p['purok'] ?? ''])));
                    if ($addr !== '') {
                        $respondentAddresses[] = $addr;
                    }
                    if (self::looksLikeTumanaAddress('Tumana', $p['purok'] ?? null, $p['address'] ?? null, (int) ($p['is_tenant'] ?? 0))) {
                        $tumanaHint = true;
                    }
                } elseif (strcasecmp((string) ($p['party_type'] ?? ''), 'Complainant') === 0) {
                    if ($fullName !== '') {
                        $complainants[] = $fullName;
                    }
                    if (!empty($p['residency_verified'])) {
                        $complainantVerified = true;
                    }
                }
            }
            $row['complainant_names'] = $complainants ? implode(', ', $complainants) : 'Unspecified Complainant';
            $row['respondent_names'] = $respondents ? implode(', ', $respondents) : 'Unspecified Respondent';
            $row['respondent_addresses'] = $respondentAddresses ? implode(' · ', array_unique($respondentAddresses)) : 'No address provided';
            $row['respondent_tumana_hint'] = $tumanaHint;
            $row['complainant_profile_verified'] = $complainantVerified;
        }
        unset($row);

        return PiiCryptoService::decryptPayload($rows);
    }

    private function notifyAfterEndorse(int $complaintId, array $complaint, string $blotterNo, int $actorUserId, ?int $assignedLisoId): void
    {
        try {
            $notifier = new NotificationService($this->db);
            $ref = (string) ($complaint['intake_reference'] ?: 'CMP-' . $complaintId);
            $title = (string) ($complaint['complaint_title'] ?: 'Complaint Intake');
            if ($assignedLisoId !== null) {
                $notifier->notifyUser(
                    $assignedLisoId,
                    'New BPSO-Endorsed Complaint for LISO Screening',
                    "BPSO logged {$ref} ({$title}) under Blotter {$blotterNo} and assigned it to you for KP jurisdiction evaluation.",
                    $actorUserId,
                    'info',
                    "../complaints/liso-screening.php?id={$complaintId}"
                );
            } else {
                $notifier->notifyRoles(
                    ['Lupon Member'],
                    'BPSO Endorsed Complaint to LISO',
                    "BPSO validated {$ref} ({$title}) under Blotter {$blotterNo}. Ready for LISO jurisdiction screening.",
                    $actorUserId,
                    'info',
                    "../complaints/liso-screening.php?id={$complaintId}"
                );
            }
            if (!empty($complaint['submitted_by'])) {
                $notifier->notifyUser(
                    (int) $complaint['submitted_by'],
                    'Complaint Verified by BPSO & Endorsed to LISO',
                    "Your online complaint ({$ref}) was validated by BPSO (Blotter {$blotterNo}) and forwarded to LISO for jurisdiction screening. No barangay visit is required at this stage.",
                    $actorUserId,
                    'success',
                    'complaint.php?id=' . $complaintId
                );
            }
        } catch (Throwable $e) {
            error_log('BpsoIntakeService::notifyAfterEndorse warning: ' . $e->getMessage());
        }
    }

    private function notifyResident(int $residentUserId, int $complaintId, string $title, string $message, int $actorUserId, string $severity): void
    {
        try {
            (new NotificationService($this->db))->notifyUser(
                $residentUserId,
                $title,
                $message,
                $actorUserId,
                $severity,
                'complaint.php?id=' . $complaintId
            );
        } catch (Throwable $e) {
            error_log('BpsoIntakeService::notifyResident warning: ' . $e->getMessage());
        }
    }
}
