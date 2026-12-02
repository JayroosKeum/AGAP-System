<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AuditService.php';
require_once __DIR__ . '/PDFService.php';

final class PaanyayaPreparationService
{
    private const ASSIGNED_WALK_IN = "
        c.is_draft = 0
        AND c.status <> 'Mediation'
        AND COALESCE(c.assigned_queue, '') <> 'FORMAL_MEDIATION'
        AND NOT EXISTS (SELECT 1 FROM cases cs WHERE cs.complaint_id = c.complaint_id)
        AND NOT EXISTS (SELECT 1 FROM paanyayas p WHERE p.complaint_id = c.complaint_id)
        AND NOT EXISTS (SELECT 1 FROM paanyaya_sessions s WHERE s.complaint_id = c.complaint_id)
        AND NOT EXISTS (SELECT 1 FROM complaint_paanyaya lp WHERE lp.complaint_id = c.complaint_id)
        AND NOT EXISTS (
            SELECT 1 FROM paanyaya_stages ps
            WHERE ps.complaint_id = c.complaint_id AND ps.status <> 'Not Started'
        )";

    private const ELIGIBLE = self::ASSIGNED_WALK_IN . "
        AND c.status = 'Accepted' AND c.screening_decision = 'Eligible'
        AND (c.liso_reviewed_at IS NOT NULL OR c.status = 'Accepted')
        AND (c.liso_assigned_to IS NULL OR c.liso_reviewed_by = c.liso_assigned_to OR EXISTS (
            SELECT 1 FROM users reviewer WHERE reviewer.user_id = c.liso_reviewed_by AND reviewer.role_id IN (1, 2)
        ))";

    private const SECOND_ELIGIBLE = "
        c.status = 'Pre-Docketed (Paanyaya)' AND c.is_draft = 0
        AND EXISTS (SELECT 1 FROM paanyaya_preparations first_notice
                    WHERE first_notice.complaint_id = c.complaint_id AND first_notice.invitation_number = 1 AND first_notice.ready_at IS NOT NULL)
        AND EXISTS (SELECT 1 FROM paanyaya_minutes m WHERE m.complaint_id = c.complaint_id
                    AND m.stage_type = 'Paanyaya 1' AND m.complainant_choice = 'Request_Paanyaya_2')
        AND NOT EXISTS (SELECT 1 FROM paanyaya_stages s WHERE s.complaint_id = c.complaint_id
                        AND s.stage_type = 'Paanyaya 2' AND s.status <> 'Not Started')
        AND NOT EXISTS (SELECT 1 FROM cases cs WHERE cs.complaint_id = c.complaint_id)";

    private const RESCHEDULED_ELIGIBLE = "
        p.document_version IS NOT NULL AND c.status = 'Pre-Docketed (Paanyaya)' AND c.is_draft = 0
        AND NOT EXISTS (SELECT 1 FROM cases cs WHERE cs.complaint_id = c.complaint_id)
        AND NOT EXISTS (SELECT 1 FROM paanyaya_minutes m WHERE m.complaint_id = c.complaint_id
                        AND m.stage_type = CONCAT('Paanyaya ', p.invitation_number))";

    public const CURRENT_VERSION = 'COALESCE(p.document_version, SHA2(p.document_pdf, 256))';

    public function __construct(private PDO $db)
    {
    }

    public static function requiresPreparation(PDO $db, int $id): bool
    {
        $statement = $db->prepare('SELECT 1 FROM complaints c WHERE c.complaint_id = ? AND ' . self::ASSIGNED_WALK_IN);
        $statement->execute([$id]);
        return (bool) $statement->fetchColumn();
    }

    public static function hasReadyInvitation(PDO $db, int $id, int $invitation = 1): bool
    {
        $statement = $db->prepare('SELECT 1 FROM paanyaya_preparations WHERE complaint_id = ? AND invitation_number = ? AND ready_at IS NOT NULL');
        $statement->execute([$id, $invitation]);
        return (bool) $statement->fetchColumn();
    }

    public static function managesDialogue(PDO $db, int $id): bool
    {
        $statement = $db->prepare('SELECT 1 FROM paanyaya_preparations WHERE complaint_id = ? LIMIT 1');
        $statement->execute([$id]);
        return (bool) $statement->fetchColumn();
    }

    public function queue(): array
    {
        $rows = $this->db->query(
            "SELECT c.complaint_id, c.intake_reference, c.complaint_title,
                    p.prepared_at, p.ready_at, p.appointment_at, invitation.number AS invitation_number,
                    p.document_version IS NOT NULL AS rescheduled,
                    a.attempt_id AS service_attempt_id, a.outcome AS service_outcome, m.complainant_choice,
                    p.appointment_at <= NOW() AS appointment_passed
             FROM complaints c
             CROSS JOIN (SELECT 1 AS number UNION ALL SELECT 2) invitation
             LEFT JOIN paanyaya_preparations p ON p.complaint_id = c.complaint_id AND p.invitation_number = invitation.number
             LEFT JOIN paanyaya_service_attempts a ON a.attempt_id = (
                 SELECT MAX(latest.attempt_id) FROM paanyaya_service_attempts latest
                 WHERE latest.complaint_id = c.complaint_id AND latest.invitation_number = invitation.number
                   AND latest.document_version = " . self::CURRENT_VERSION . "
             )
             LEFT JOIN paanyaya_minutes m ON m.minutes_id = (
                 SELECT MAX(latest_minutes.minutes_id) FROM paanyaya_minutes latest_minutes
                 WHERE latest_minutes.complaint_id = c.complaint_id
                   AND latest_minutes.stage_type = CONCAT('Paanyaya ', invitation.number)
             )
             WHERE (invitation.number = 1 AND (" . self::ELIGIBLE . "))
                OR (invitation.number = 2 AND (" . self::SECOND_ELIGIBLE . "))
                OR (" . self::RESCHEDULED_ELIGIBLE . ")
                OR (c.status = 'Pre-Docketed (Paanyaya)' AND c.is_draft = 0 AND p.ready_at IS NOT NULL
                    AND a.outcome = 'Delivered' AND (m.minutes_id IS NULL OR m.complainant_choice = 'Escalate_Mediation')
                    AND NOT EXISTS (SELECT 1 FROM cases cs WHERE cs.complaint_id = c.complaint_id)
                    AND NOT EXISTS (SELECT 1 FROM paanyaya_minutes other_minutes
                        WHERE other_minutes.complaint_id = c.complaint_id
                          AND invitation.number = 1 AND other_minutes.stage_type = 'Paanyaya 2'))
             ORDER BY COALESCE(c.liso_reviewed_at, c.created_at) DESC, c.complaint_id DESC, invitation.number DESC"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            $number = (int) $row['invitation_number'];
            $row['awaiting_server'] = $row['service_attempt_id'] !== null && $row['service_outcome'] === null;
            [$row['next_action'], $row['target_section']] = match (true) {
                $row['service_outcome'] === 'Delivered' => [
                    $row['complainant_choice'] === 'Escalate_Mediation' ? 'Create formal docket' : 'Record dialogue minutes',
                    'paanyaya-dialogue-' . $number,
                ],
                !$row['prepared_at'] => [
                    $number === 2 ? 'Prepare second invitation' : 'Prepare invitation',
                    'paanyaya-invitation-' . $number,
                ],
                !$row['ready_at'] => ['Review invitation for release', 'paanyaya-invitation-' . $number],
                $row['service_outcome'] === 'Not Delivered' || $row['service_attempt_id'] === null => [
                    $row['appointment_passed'] ? ($row['rescheduled'] ? 'Reschedule expired appointment' : 'Revise expired invitation')
                        : ($row['service_outcome'] === 'Not Delivered' ? 'Retry delivery' : 'Assign for delivery'),
                    'paanyaya-service-' . $number,
                ],
                default => ['Awaiting delivery result', 'paanyaya-invitation-' . $number],
            };
        }
        unset($row);
        return $rows;
    }

    public function intake(int $id, int $invitation = 1): ?array
    {
        $eligibility = ($invitation === 2 ? self::SECOND_ELIGIBLE : self::ELIGIBLE) . ' OR (' . self::RESCHEDULED_ELIGIBLE . ')';
        $statement = $this->db->prepare(
            'SELECT c.complaint_id, c.review_notes, c.status AS complaint_status,
                    c.complaint_title, c.narrative, c.case_type, c.category_id,
                    c.other_category_specification, cat.category_name,
                    cs.case_id, (' . $eligibility . ') AS eligible,
                    p.appointment_at, p.venue, p.prepared_at, p.ready_at, p.verified_parties,
                    ' . self::CURRENT_VERSION . ' AS document_version, p.document_version IS NOT NULL AS rescheduled,
                    TRIM(CONCAT_WS(\' \', preparer.first_name, preparer.last_name)) AS prepared_by_name,
                    TRIM(CONCAT_WS(\' \', approver.first_name, approver.last_name)) AS ready_by_name
             FROM complaints c
             LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
             LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
             LEFT JOIN paanyaya_preparations p ON p.complaint_id = c.complaint_id AND p.invitation_number = ?
             LEFT JOIN users preparer ON preparer.user_id = p.prepared_by
             LEFT JOIN users approver ON approver.user_id = p.ready_by
             WHERE c.complaint_id = ?'
        );
        $statement->execute([$invitation, $id]);
        $record = $statement->fetch(PDO::FETCH_ASSOC);
        return $record && ($record['eligible'] || $record['prepared_at']) ? $record : null;
    }

    public function parties(int $id, bool $lock = false): array
    {
        $statement = $this->db->prepare(
            "SELECT cp.party_type, r.first_name, r.middle_name, r.last_name, r.suffix,
                    TRIM(CONCAT_WS(' ', r.first_name, NULLIF(r.middle_name, ''), r.last_name, NULLIF(r.suffix, ''))) AS full_name,
                    COALESCE(NULLIF(TRIM(r.address), ''), NULLIF(TRIM(r.purok), ''), '') AS address
             FROM complaint_parties cp
             JOIN residents r ON r.resident_id = cp.resident_id
             WHERE cp.complaint_id = ? AND cp.party_type IN ('Complainant', 'Respondent')
             ORDER BY cp.party_id" . ($lock ? ' FOR SHARE' : '')
        );
        $statement->execute([$id]);
        $parties = $statement->fetchAll(PDO::FETCH_ASSOC);
        require_once __DIR__ . '/PiiCryptoService.php';
        $parties = PiiCryptoService::decryptPayload($parties);
        foreach ($parties as &$party) {
            $last = trim((string) ($party['last_name'] ?? ''));
            $parts = array_filter([
                trim((string) ($party['first_name'] ?? '')),
                trim((string) ($party['middle_name'] ?? '')),
                $last !== '-' ? $last : '',
                trim((string) ($party['suffix'] ?? '')),
            ], static fn (string $v): bool => $v !== '');
            $party['full_name'] = $parts !== [] ? implode(' ', $parts) : trim((string) ($party['full_name'] ?? ''));
            unset($party['first_name'], $party['middle_name'], $party['last_name'], $party['suffix']);
        }
        unset($party);
        return $parties;
    }

    public static function partyVersion(array $parties): string
    {
        return hash('sha256', json_encode($parties, JSON_THROW_ON_ERROR));
    }

    public function document(int $id, ?string $version = null, int $invitation = 1): ?string
    {
        $statement = $this->db->prepare(
            'SELECT p.document_pdf, ' . self::CURRENT_VERSION . ' AS document_version
             FROM paanyaya_preparations p WHERE p.complaint_id = ? AND p.invitation_number = ?'
        );
        $statement->execute([$id, $invitation]);
        $document = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$document) {
            return null;
        }
        if ($version !== null && !hash_equals($document['document_version'], $version)) {
            $archived = $this->db->prepare(
                'SELECT document_pdf FROM paanyaya_invitation_versions
                 WHERE complaint_id = ? AND invitation_number = ? AND document_version = ? LIMIT 1'
            );
            $archived->execute([$id, $invitation, $version]);
            $archivedPdf = $archived->fetchColumn();
            if ($archivedPdf === false) {
                throw new DomainException('The requested invitation version is no longer available.');
            }
            return (string) $archivedPdf;
        }
        return $document['document_pdf'];
    }

    /** @return array<int, array<string, mixed>> */
    public function versions(int $id, int $invitation = 1): array
    {
        $statement = $this->db->prepare(
            'SELECT invitation_number, document_version, appointment_at, venue
             FROM paanyaya_invitation_versions
             WHERE complaint_id = ? AND invitation_number = ?
             ORDER BY appointment_at DESC, document_version DESC'
        );
        $statement->execute([$id, $invitation]);
        return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    private function archiveCurrentDocument(int $id, int $invitation): void
    {
        $this->db->prepare('INSERT INTO paanyaya_invitation_versions
                (complaint_id, invitation_number, document_version, appointment_at, venue, document_pdf)
            SELECT p.complaint_id, p.invitation_number, ' . self::CURRENT_VERSION . ', p.appointment_at, p.venue, p.document_pdf
            FROM paanyaya_preparations p WHERE p.complaint_id = ? AND p.invitation_number = ?
            ON DUPLICATE KEY UPDATE document_version = paanyaya_invitation_versions.document_version')
            ->execute([$id, $invitation]);
    }

    public function reschedule(int $id, int $invitation, int $userId, string $appointment, string $venue, string $pdf): void
    {
        $this->archiveCurrentDocument($id, $invitation);
        $statement = $this->db->prepare('UPDATE paanyaya_preparations
            SET appointment_at = ?, venue = ?, document_pdf = ?, document_version = ?,
                prepared_by = ?, prepared_at = NOW(), ready_by = NULL, ready_at = NULL
            WHERE complaint_id = ? AND invitation_number = ?');
        $statement->bindValue(1, $appointment);
        $statement->bindValue(2, $venue);
        $statement->bindValue(3, $pdf, PDO::PARAM_LOB);
        $statement->bindValue(4, bin2hex(random_bytes(32)));
        $statement->bindValue(5, $userId, PDO::PARAM_INT);
        $statement->bindValue(6, $id, PDO::PARAM_INT);
        $statement->bindValue(7, $invitation, PDO::PARAM_INT);
        $statement->execute();
    }

    public function save(int $id, int $userId, string $action, array $input, int $invitation = 1): string
    {
        return (string) ($this->saveWithDetails($id, $userId, $action, $input, $invitation)['message'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    public function saveWithDetails(int $id, int $userId, string $action, array $input, int $invitation = 1): array
    {
        if (!in_array($action, ['generate', 'ready', 'revise', 'confirm_and_dispatch'], true)) {
            throw new DomainException('Choose a valid preparation action.');
        }
        $attemptId = 0;
        $dispatchedServerId = 0;
        $dispatchedServerName = '';
        $dispatchedAppointment = '';
        $returnedVersion = '';

        $this->db->beginTransaction();
        try {
            // Serialize submissions for the same intake, including the first generation.
            $lock = $this->db->prepare('SELECT complaint_id FROM complaints WHERE complaint_id = ? FOR UPDATE');
            $lock->execute([$id]);
            $record = $lock->fetchColumn() ? $this->intake($id, $invitation) : null;
            if (!$record || !$record['eligible']) {
                throw new DomainException('This intake is no longer eligible for Paanyaya preparation.');
            }
            if ($action === 'revise') {
                require_once __DIR__ . '/PaanyayaServiceDelivery.php';
                $latest = PaanyayaServiceDelivery::latestAttempt($this->db, $id, $invitation);
                if (!$record['ready_at'] || ($latest && $latest['outcome'] !== 'Not Delivered')) {
                    throw new DomainException('A completed or assigned invitation cannot be revised.');
                }
                if (!hash_equals($record['document_version'], (string) ($input['document_version'] ?? ''))) {
                    throw new DomainException('Reload the complaint before revising the current invitation.');
                }
                $this->db->prepare('UPDATE paanyaya_preparations SET ready_at = NULL, ready_by = NULL WHERE complaint_id = ? AND invitation_number = ?')
                    ->execute([$id, $invitation]);
                $message = 'Invitation reopened. Preview, print, and confirm to dispatch to the Summons Server.';
                $auditAction = 'Reopened Paanyaya invitation for revision';
            } elseif ($action === 'confirm_and_dispatch') {
                require_once __DIR__ . '/PaanyayaServiceDelivery.php';
                $latest = PaanyayaServiceDelivery::latestAttempt($this->db, $id, $invitation);
                if ($record['ready_at'] && $latest && $latest['outcome'] === null) {
                    throw new DomainException('This invitation is already confirmed and queued with the Summons Server.');
                }
                $parties = $this->parties($id, true);
                if ($record['rescheduled']
                    && (substr((string) $record['appointment_at'], 0, 16) !== ($input['appointment_date'] ?? '') . ' ' . ($input['appointment_time'] ?? '')
                        || (string) $record['venue'] !== trim((string) ($input['venue'] ?? '')))) {
                    throw new DomainException('Change the appointment through the docket rescheduling action.');
                }
                $this->generate($id, $userId, $input, $parties, $invitation, (bool) $record['rescheduled']);
                $this->db->prepare('UPDATE paanyaya_preparations SET ready_by = ?, ready_at = NOW() WHERE complaint_id = ? AND invitation_number = ?')
                    ->execute([$userId, $id, $invitation]);

                $updated = $this->intake($id, $invitation);
                if (!$updated || empty($updated['document_version'])) {
                    throw new RuntimeException('Unable to load confirmed Paanyaya version for dispatch.');
                }
                $returnedVersion = (string) $updated['document_version'];
                $dispatchedAppointment = (string) $updated['appointment_at'];

                $delivery = new PaanyayaServiceDelivery($this->db);
                $requestedServer = !empty($input['assigned_to']) ? (int) $input['assigned_to'] : null;
                $dispatchInfo = $delivery->dispatchInsideTransaction(
                    $id,
                    $userId,
                    $requestedServer,
                    $returnedVersion,
                    $dispatchedAppointment,
                    $invitation
                );
                $attemptId = (int) $dispatchInfo['attempt_id'];
                $dispatchedServerId = (int) $dispatchInfo['server_id'];
                $dispatchedServerName = (string) $dispatchInfo['server_name'];
                $message = sprintf(
                    'Paanyaya invitation confirmed, printed, and automatically dispatched to %s.',
                    $dispatchedServerName !== '' ? $dispatchedServerName : 'the Summons Server'
                );
                $auditAction = 'Confirmed, printed, and auto-dispatched Paanyaya invitation';
            } elseif ($record['ready_at']) {
                $this->db->commit();
                return [
                    'success' => true,
                    'message' => 'This invitation is already confirmed and ready.',
                    'document_version' => (string) ($record['document_version'] ?? ''),
                ];
            } elseif ($action === 'generate') {
                $parties = $this->parties($id, true);
                if ($record['rescheduled']
                    && (substr($record['appointment_at'], 0, 16) !== ($input['appointment_date'] ?? '') . ' ' . ($input['appointment_time'] ?? '')
                        || $record['venue'] !== trim((string) ($input['venue'] ?? '')))) {
                    throw new DomainException('Change the appointment through the docket rescheduling action.');
                }
                $this->generate($id, $userId, $input, $parties, $invitation, (bool) $record['rescheduled']);
                $message = 'Invitation generated. Review or print the PDF before confirmation.';
                $auditAction = 'Generated Paanyaya invitation';
            } else {
                $parties = $this->parties($id, true);
                $this->markReady($id, $userId, $record, $parties, (string) ($input['document_version'] ?? ''), $invitation);
                $message = 'Paanyaya marked Ready for Release.';
                $auditAction = 'Marked Paanyaya Ready for Release';
            }

            if (!(new AuditService($this->db))->log($userId, $auditAction, 'Paanyaya', $id)) {
                throw new RuntimeException('Unable to save the Paanyaya audit entry.');
            }
            $this->db->commit();

            if ($action === 'confirm_and_dispatch' && $dispatchedServerId > 0) {
                (new PaanyayaServiceDelivery($this->db))->notifyDispatchedServer(
                    $id,
                    $userId,
                    $dispatchedServerId,
                    $dispatchedAppointment,
                    $invitation
                );
            }

            return [
                'success' => true,
                'message' => $message,
                'attempt_id' => $attemptId,
                'server_id' => $dispatchedServerId,
                'server_name' => $dispatchedServerName,
                'document_version' => $returnedVersion ?: (string) ($this->intake($id, $invitation)['document_version'] ?? ''),
            ];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    private function generate(int $id, int $userId, array $input, array $parties, int $invitation, bool $rescheduled): void
    {
        $date = (string) ($input['appointment_date'] ?? '');
        $time = (string) ($input['appointment_time'] ?? '');
        $venue = trim((string) ($input['venue'] ?? ''));
        $appointment = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "$date $time");
        if (!$appointment || $appointment->format('Y-m-d H:i') !== "$date $time" || $appointment <= new DateTimeImmutable()) {
            throw new DomainException('Enter a valid future appointment date and time.');
        }
        if ((int) $appointment->format('N') >= 6) {
            throw new DomainException('Paanyaya appointments can only be scheduled on weekdays (Monday to Friday).');
        }
        require_once __DIR__ . '/ValidationService.php';
        if (!ValidationService::addressStrict($venue, 3, 255, true)) {
            throw new DomainException('Enter a valid appointment venue (3 to 255 standard address characters).');
        }
        if (($input['verify_parties'] ?? '') !== '1') {
            throw new DomainException('Confirm the names and addresses of both parties before generating the invitation.');
        }
        if (!hash_equals(self::partyVersion($parties), (string) ($input['party_version'] ?? ''))) {
            throw new DomainException('The party details changed. Verify the current details before generating the invitation.');
        }

        $complainants = [];
        $respondents = [];
        foreach ($parties as $party) {
            if ($party['full_name'] === '' || $party['address'] === '') {
                throw new DomainException('Each complainant and respondent needs a name and an address or purok on the intake record.');
            }
            if ($party['party_type'] === 'Complainant') {
                $complainants[] = $party;
            } else {
                $respondents[] = $party;
            }
        }
        if (!$complainants || !$respondents) {
            throw new DomainException('The intake must include at least one complainant and one respondent.');
        }

        $renderer = new PDFService($this->db);
        $data = $renderer->loadPaanyayaData($id, [
            'attempt_number' => $invitation,
            'issued_date' => date('Y-m-d'),
            'invitation_date' => $date,
            'invitation_time' => $time,
            'venue' => $venue,
            'invitee_name' => trim((string) ($input['respondent_display'] ?? $input['invitee_name'] ?? '')) ?: implode(' / ', array_column($respondents, 'full_name')),
            'has_e_signature' => false,
        ]);
        $data['complainants'] = $complainants;
        $data['respondents'] = $respondents;
        $data['intake_reference'] = $data['complaint']['intake_reference'] ?? '';
        foreach ([
            'doc_title',
            'complainant_display',
            'complainant_address',
            'respondent_address',
            'salutation',
            'salaysay',
            'body_paragraph_1',
            'body_paragraph_2',
            'body_paragraph_3',
            'closing_phrase',
            'captain_name',
        ] as $optKey) {
            if (is_string($input[$optKey] ?? null) && trim($input[$optKey]) !== '') {
                $data[$optKey] = mb_substr(trim($input[$optKey]), 0, 4000);
            }
        }
        $pdf = $renderer->generatePaanyaya($id, ['data' => $data]);

        $this->archiveCurrentDocument($id, $invitation);
        $statement = $this->db->prepare(
            'INSERT INTO paanyaya_preparations
                (complaint_id, appointment_at, venue, verified_parties, document_pdf, prepared_by, invitation_number, document_version)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE appointment_at = VALUES(appointment_at), venue = VALUES(venue),
                 verified_parties = VALUES(verified_parties), document_pdf = VALUES(document_pdf),
                 document_version = VALUES(document_version),
                 prepared_by = VALUES(prepared_by), prepared_at = CURRENT_TIMESTAMP'
        );
        $statement->bindValue(1, $id, PDO::PARAM_INT);
        $statement->bindValue(2, $appointment->format('Y-m-d H:i:s'));
        $statement->bindValue(3, $venue);
        $statement->bindValue(4, json_encode($parties, JSON_THROW_ON_ERROR));
        $statement->bindValue(5, $pdf, PDO::PARAM_LOB);
        $statement->bindValue(6, $userId, PDO::PARAM_INT);
        $statement->bindValue(7, $invitation, PDO::PARAM_INT);
        $version = $rescheduled ? bin2hex(random_bytes(32)) : null;
        $statement->bindValue(8, $version, $version === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $statement->execute();
    }

    private function markReady(int $id, int $userId, array $record, array $parties, string $version, int $invitation): void
    {
        if (!$record['prepared_at']) {
            throw new DomainException('Generate the invitation before marking it Ready for Release.');
        }
        if (!hash_equals($record['document_version'], $version)) {
            throw new DomainException('The invitation was regenerated. Review the current PDF before marking it Ready for Release.');
        }
        if (new DateTimeImmutable($record['appointment_at']) <= new DateTimeImmutable()) {
            throw new DomainException('The appointment has passed. Generate the invitation with a new date and time.');
        }
        // MySQL can reorder keys in JSON objects during storage.
        if (json_decode($record['verified_parties'], true, 512, JSON_THROW_ON_ERROR) != $parties) {
            throw new DomainException('The party details changed. Verify them and generate the invitation again.');
        }
        $this->db->prepare('UPDATE paanyaya_preparations SET ready_by = ?, ready_at = NOW() WHERE complaint_id = ? AND invitation_number = ?')
            ->execute([$userId, $id, $invitation]);
    }
}
