<?php

declare(strict_types=1);

require_once __DIR__ . '/ComplaintInformationService.php';
require_once __DIR__ . '/PaanyayaPreparationService.php';
require_once __DIR__ . '/PiiCryptoService.php';

final class ResidentComplaintTimeline
{
    private const SCREENING_LABELS = [
        'Under Review' => 'Screening started',
        'Accepted' => 'Eligible for Paanyaya',
        'Rejected' => 'Screening completed',
        'Referred' => 'Referred for assistance',
        'Duplicate' => 'Matched with an existing concern',
        'Needs Information' => 'More information requested',
    ];
    private const OUTCOME_LABELS = [
        'Settled' => 'Complaint settled',
        'Dismissed' => 'Complaint dismissed',
        'CFA Issued' => 'Certificate to File Action issued',
        'DISMISSED_BARRED' => 'Complaint closed after a bar to action',
        'RESPONDENT_DEFAULT' => 'Respondent default recorded',
        'Repudiated' => 'Settlement or agreement repudiated',
    ];

    public function __construct(private PDO $db)
    {
    }

    public function find(int $id, int $residentUserId): ?array
    {
        $query = $this->db->prepare('SELECT c.complaint_id, c.complaint_title, c.intake_reference, c.complaint_number,
                c.status, c.screening_decision, c.bpso_status, c.bpso_blotter_no, c.bpso_rejection_reason, c.bpso_reviewed_at,
                c.liso_endorsement_agency, c.liso_counseling_notes, c.liso_endorsed_at,
                c.filing_fee_status, c.filing_fee_or_number, c.filing_fee_paid_at,
                c.incident_date, c.incident_time, c.incident_purok, c.incident_location, c.identity_submission_mode,
                cc.category_name, cc.tagalog_name,
                c.created_at, c.updated_at, c.liso_reviewed_at,
                cs.case_id, cs.case_status, cs.docket_date, cs.updated_at AS case_updated_at, c.docketed_at
            FROM complaints c
            LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
            LEFT JOIN complaint_categories cc ON cc.category_id = c.category_id
            WHERE c.complaint_id = ? AND c.submitted_by = ? AND c.is_draft = 0 AND c.deleted_at IS NULL');
        $query->execute([$id, $residentUserId]);
        $complaint = $query->fetch();
        if (!$complaint) {
            return null;
        }

        $parties = ['complainants' => [], 'respondents' => []];
        $partyStmt = $this->db->prepare(
            "SELECT cp.party_type, r.first_name, r.middle_name, r.last_name, r.suffix,
                    r.contact_no, r.address, r.purok, r.residency_verified
             FROM complaint_parties cp
             INNER JOIN residents r ON r.resident_id = cp.resident_id
             WHERE cp.complaint_id = ? AND cp.party_type IN ('Complainant', 'Respondent')
             ORDER BY FIELD(cp.party_type, 'Complainant', 'Respondent'), cp.party_id ASC"
        );
        $partyStmt->execute([$id]);
        $partyRows = PiiCryptoService::decryptPayload($partyStmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        foreach ($partyRows as $row) {
            $ln = trim((string) ($row['last_name'] ?? ''));
            $fullName = trim(implode(' ', array_filter([
                trim((string) ($row['first_name'] ?? '')),
                trim((string) ($row['middle_name'] ?? '')),
                $ln !== '-' ? $ln : '',
                trim((string) ($row['suffix'] ?? '')),
            ])));
            $addr = trim((string) ($row['address'] ?? ''));
            $purok = trim((string) ($row['purok'] ?? ''));
            if ($purok !== '' && ($addr === '' || stripos($addr, $purok) === false)) {
                $fullAddr = trim(implode(', ', array_filter([$addr, $purok])));
            } else {
                $fullAddr = $addr;
            }
            $item = [
                'name' => $fullName !== '' ? $fullName : 'Not specified',
                'contact_no' => trim((string) ($row['contact_no'] ?? '')),
                'purok' => $purok,
                'address' => $fullAddr,
                'residency_verified' => !empty($row['residency_verified']),
            ];
            if (strcasecmp((string) ($row['party_type'] ?? ''), 'Complainant') === 0) {
                $parties['complainants'][] = $item;
            } else {
                $parties['respondents'][] = $item;
            }
        }

        $requests = (new ComplaintInformationService($this->db))->history($id);
        $openRequest = $requests[0] ?? null;
        if ($complaint['status'] !== 'Needs Information' || $complaint['screening_decision'] !== 'Needs Information' || $complaint['case_id']
            || ($openRequest['responded_at'] ?? null) !== null) {
            $openRequest = null;
        }

        $events = [];
        $add = static function (?string $date, string $title, string $detail = '', bool $reply = false) use (&$events): void {
            if ($date) {
                $events[] = ['date' => $date, 'title' => $title, 'detail' => $detail, 'reply' => $reply, 'sequence' => count($events)];
            }
        };
        $add($complaint['created_at'], 'Concern submitted');
        if (($complaint['bpso_status'] ?? '') === 'Endorsed to LISO' && !empty($complaint['bpso_reviewed_at'])) {
            $blotterDetail = !empty($complaint['bpso_blotter_no'])
                ? ('Blotter Ref: ' . $complaint['bpso_blotter_no'] . ' · Validated by BPSO and forwarded to LISO (no barangay visit required for initial screening).')
                : 'Validated by BPSO and forwarded to LISO.';
            $add($complaint['bpso_reviewed_at'], 'Validated by BPSO & Endorsed to LISO', $blotterDetail);
        } elseif (($complaint['bpso_status'] ?? '') === 'Rejected' && !empty($complaint['bpso_reviewed_at'])) {
            $rejReason = trim((string) ($complaint['bpso_rejection_reason'] ?? ''));
            $rejDetail = ($rejReason !== '' ? $rejReason . ' ' : '')
                . 'You may visit the Barangay Tumana BPSO desk in person to file or complete your complaint walk-in.';
            $add($complaint['bpso_reviewed_at'], 'Returned by BPSO (Incomplete / Walk-in Recommended)', $rejDetail);
        }
        foreach ($requests as $request) {
            $add($request['requested_at'], 'More information requested', $request['request_message'],
                $request['request_id'] === ($openRequest['request_id'] ?? null));
            $add($request['responded_at'], 'Your response was sent', $request['response_message'] ?? '');
        }

        $reviews = $this->db->prepare("SELECT action, audit_date FROM audit_trails
            WHERE module_name = 'Complaints' AND affected_record = ? AND action LIKE 'Reviewed Complaint: %'
            ORDER BY audit_date, audit_id");
        $reviews->execute([$id]);
        $seen = [];
        foreach ($reviews->fetchAll() as $review) {
            $status = substr($review['action'], strlen('Reviewed Complaint: '));
            if (isset(self::SCREENING_LABELS[$status]) && ($status !== 'Needs Information' || !$requests)) {
                $add($review['audit_date'], self::SCREENING_LABELS[$status]);
                $seen[$status] = true;
            }
        }
        $screeningStatus = $complaint['screening_decision'] === 'Eligible' ? 'Accepted' : $complaint['screening_decision'];
        if ($screeningStatus === 'Referred' && !empty($complaint['liso_endorsement_agency'])) {
            $refDetail = 'Endorsed to ' . $complaint['liso_endorsement_agency'];
            if (!empty($complaint['liso_counseling_notes'])) {
                $refDetail .= ' — Pre-filing counseling: ' . $complaint['liso_counseling_notes'];
            }
            $add($complaint['liso_endorsed_at'] ?: $complaint['liso_reviewed_at'], 'Pre-filing counseling & agency endorsement', $refDetail);
        } elseif (isset(self::SCREENING_LABELS[$screeningStatus]) && !isset($seen[$screeningStatus])
            && ($screeningStatus !== 'Needs Information' || !$requests)) {
            $add($complaint['liso_reviewed_at'], self::SCREENING_LABELS[$screeningStatus]);
        }

        $appointments = $this->db->prepare("SELECT a.invitation_number, a.appointment_at, p.venue, a.recorded_at
            FROM paanyaya_service_attempts a JOIN paanyaya_preparations p
                ON p.complaint_id = a.complaint_id AND p.invitation_number = a.invitation_number
            WHERE a.complaint_id = ? AND a.outcome = 'Delivered'
                AND a.document_version = " . PaanyayaPreparationService::CURRENT_VERSION . " ORDER BY a.attempt_id");
        $appointments->execute([$id]);
        foreach ($appointments->fetchAll() as $appointment) {
            $label = (int) $appointment['invitation_number'] === 2 ? 'Second Paanyaya appointment confirmed' : 'Paanyaya appointment confirmed';
            $add($appointment['recorded_at'], $label, self::appointmentDetails($appointment['appointment_at'], $appointment['venue']));
        }

        $minutes = $this->db->prepare('SELECT dialogue_date, outcome, complainant_choice FROM paanyaya_minutes
            WHERE complaint_id = ? ORDER BY minutes_id');
        $minutes->execute([$id]);
        $paanyayaClosed = false;
        foreach ($minutes->fetchAll() as $minute) {
            $title = match (true) {
                $minute['outcome'] === 'Settled' => 'Settled at Paanyaya',
                $minute['outcome'] === 'Dismissed' => 'Dismissed at Paanyaya',
                $minute['complainant_choice'] === 'Request_Paanyaya_2' => 'Second Paanyaya requested',
                $minute['complainant_choice'] === 'Escalate_Mediation' => 'Dialogue ended without agreement. Formal mediation requested.',
                default => 'Paanyaya dialogue concluded',
            };
            $paanyayaClosed = $paanyayaClosed || in_array($minute['outcome'], ['Settled', 'Dismissed'], true);
            $add($minute['dialogue_date'], $title);
        }

        if (in_array((string) ($complaint['filing_fee_status'] ?? ''), ['Paid', 'Exempt / Indigent'], true) && !empty($complaint['filing_fee_paid_at'])) {
            $feeDetail = ($complaint['filing_fee_status'] === 'Paid')
                ? ('Official Receipt No.: ' . ($complaint['filing_fee_or_number'] ?: 'Recorded'))
                : 'Approved Indigency / Fee Exemption';
            $add($complaint['filing_fee_paid_at'], 'KP Form No. 7 filing fee recorded', $feeDetail);
        }

        if ($complaint['case_id']) {
            $add($complaint['docketed_at'] ?: $complaint['docket_date'], 'Formal case docketed', (string) $complaint['complaint_number']);
            $hearings = $this->db->prepare("SELECT hearing_type, hearing_date, venue, status, created_at FROM hearings
                WHERE case_id = ? AND hearing_type IN ('Initial Hearing', 'Mediation', 'Conciliation', 'Arbitration')
                AND status IN ('Scheduled', 'Attendance Recorded', 'Completed')
                AND NOT EXISTS (
                    SELECT 1 FROM hearings nh
                    WHERE nh.rescheduled_from_id = hearings.hearing_id
                      AND nh.status NOT IN ('Cancelled', 'Office Cancelled')
                      AND nh.hearing_type NOT IN ('Show Cause (Complainant)', 'Show Cause (Respondent)')
                )
                ORDER BY hearing_id");
            $hearings->execute([$complaint['case_id']]);
            foreach ($hearings->fetchAll() as $hearing) {
                $add($hearing['created_at'], $hearing['hearing_type'] . ' appointment scheduled',
                    self::appointmentDetails($hearing['hearing_date'], $hearing['venue']));
            }
            $settlementSummary = '';
            $settleStmt = $this->db->prepare('SELECT settlement_date, settlement_status, agreement_details FROM settlements WHERE case_id = ? ORDER BY settlement_id DESC LIMIT 1');
            $settleStmt->execute([$complaint['case_id']]);
            if ($sRow = $settleStmt->fetch(PDO::FETCH_ASSOC)) {
                $parts = [];
                if (!empty($sRow['settlement_status'])) {
                    $parts[] = 'Status: ' . $sRow['settlement_status'];
                }
                if (!empty($sRow['settlement_date'])) {
                    $parts[] = 'Executed ' . date('M j, Y', strtotime((string) $sRow['settlement_date']));
                }
                $details = trim((string) ($sRow['agreement_details'] ?? ''));
                if ($details !== '') {
                    $parts[] = mb_strlen($details) > 180 ? mb_substr($details, 0, 177) . '...' : $details;
                }
                $settlementSummary = implode(' · ', $parts);
            }

            $outcomes = $this->db->prepare('SELECT status, updated_at FROM case_history WHERE case_id = ? ORDER BY history_id');
            $outcomes->execute([$complaint['case_id']]);
            $recordedOutcomes = [];
            $lastStatus = null;
            foreach ($outcomes->fetchAll() as $outcome) {
                if ($outcome['status'] !== $lastStatus && isset(self::OUTCOME_LABELS[$outcome['status']])) {
                    $detail = ($outcome['status'] === 'Settled') ? $settlementSummary : '';
                    $add($outcome['updated_at'], self::OUTCOME_LABELS[$outcome['status']], $detail);
                    $recordedOutcomes[$outcome['status']] = true;
                }
                $lastStatus = $outcome['status'];
            }
            $award = $this->db->prepare('SELECT award_date FROM arbitration_records WHERE case_id = ?');
            $award->execute([$complaint['case_id']]);
            $add($award->fetchColumn() ?: null, 'Arbitration award issued');
            $status = $complaint['case_status'];
            if (isset(self::OUTCOME_LABELS[$status]) && !isset($recordedOutcomes[$status])) {
                $detail = ($status === 'Settled') ? $settlementSummary : '';
                $add($complaint['case_updated_at'], self::OUTCOME_LABELS[$status], $detail);
            }
        } elseif (!$paanyayaClosed) {
            $status = $complaint['status'];
            if (isset(self::OUTCOME_LABELS[$status]) || $status === 'Resolved at Paanyaya / Closed') {
                $add($complaint['updated_at'], self::OUTCOME_LABELS[$status] ?? 'Settled at Paanyaya');
            }
        }

        $closureStmt = $this->db->prepare(
            'SELECT closure_request_id, resolution_type, request_reason, expires_at, status,
                    notice_sent_at, confirmed_at, objected_at, objection_reason, closed_at
             FROM closure_requests
             WHERE complaint_id = ?
             ORDER BY closure_request_id ASC'
        );
        $closureStmt->execute([$id]);
        $pendingClosure = null;
        foreach ($closureStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
            $add($cr['notice_sent_at'], 'Closure confirmation requested (' . $cr['resolution_type'] . ')', (string) $cr['request_reason']);
            if ($cr['status'] === 'Pending') {
                $pendingClosure = $cr;
            } elseif ($cr['status'] === 'Confirmed') {
                $add($cr['confirmed_at'], 'Closure confirmed by complainant');
            } elseif ($cr['status'] === 'Objected') {
                $add($cr['objected_at'], 'Closure objection recorded', (string) ($cr['objection_reason'] ?? ''));
            } elseif ($cr['status'] === 'TimedOutClosed') {
                $add($cr['closed_at'], 'Closed after uncontested verification window');
            }
        }

        usort($events, static function (array $left, array $right): int {
            $leftMin = substr((string) $left['date'], 0, 16);
            $rightMin = substr((string) $right['date'], 0, 16);
            $cmpMin = strcmp($leftMin, $rightMin);
            if ($cmpMin !== 0) {
                return $cmpMin;
            }
            // Keep same-minute Paanyaya appointment confirmation before dialogue outcomes (minute-level dialogue_date)
            $isAppt = static fn(string $t): bool => str_contains($t, 'Paanyaya appointment confirmed');
            $isDiag = static fn(string $t): bool => in_array($t, [
                'Settled at Paanyaya',
                'Dismissed at Paanyaya',
                'Second Paanyaya requested',
                'Dialogue ended without agreement. Formal mediation requested.',
                'Paanyaya dialogue concluded',
            ], true);
            if ($isAppt((string) $left['title']) && $isDiag((string) $right['title'])) {
                return -1;
            }
            if ($isDiag((string) $left['title']) && $isAppt((string) $right['title'])) {
                return 1;
            }
            $cmpSec = strcmp(substr((string) $left['date'], 0, 19), substr((string) $right['date'], 0, 19));
            if ($cmpSec !== 0) {
                return $cmpSec;
            }
            return ($left['sequence'] <=> $right['sequence']);
        });
        return ['complaint' => $complaint, 'parties' => $parties, 'events' => $events, 'request' => $openRequest, 'pending_closure' => $pendingClosure];
    }

    private static function appointmentDetails(string $date, string $venue): string
    {
        return date('M j, Y, g:i A', strtotime($date)) . ' · ' . $venue;
    }
}
