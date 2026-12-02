<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../../backend/services/ComplaintInformationService.php';
require_once __DIR__ . '/../../../../backend/services/ComplaintRoutingService.php';
require_once __DIR__ . '/../../../../backend/services/PiiCryptoService.php';

if (!function_exists('agapLisoFormatResidentName')) {
    /**
     * Format a resident name cleanly without leaking the single-word '-' last-name placeholder.
     *
     * @param array<string, mixed> $party
     */
    function agapLisoFormatResidentName(array $party): string
    {
        $lastName = trim((string) ($party['last_name'] ?? ''));
        return trim(implode(' ', array_filter([
            trim((string) ($party['first_name'] ?? '')),
            trim((string) ($party['middle_name'] ?? '')),
            $lastName !== '-' ? $lastName : '',
            trim((string) ($party['suffix'] ?? '')),
        ], static fn (string $v): bool => $v !== '')));
    }
}

if (!function_exists('agapLisoFormatStaffName')) {
    function agapLisoFormatStaffName(?string $rawName): string
    {
        $decrypted = PiiCryptoService::decryptStringTokens($rawName);
        $clean = trim((string) $decrypted);
        if ($clean === '' || $clean === '-') {
            return 'Barangay LISO Officer';
        }
        return preg_replace('/\s+-\s*$/', '', $clean) ?: 'Barangay LISO Officer';
    }
}

if (!function_exists('agapLisoResolveCategoryDisplay')) {
    /**
     * Build primary & optional secondary KP category display strings.
     *
     * @param array<string, mixed> $row
     * @return array{primary: string, secondary: string}
     */
    function agapLisoResolveCategoryDisplay(array $row): array
    {
        $primary = trim((string) ($row['category_name'] ?? ''));
        $otherSpec = trim((string) ($row['other_category_specification'] ?? ''));
        if ($primary === '') {
            $primary = $otherSpec !== '' ? $otherSpec : 'Unclassified';
        } elseif ((stripos($primary, 'Others') !== false || stripos($primary, 'Iba pa') !== false) && $otherSpec !== '') {
            $primary .= ' (' . $otherSpec . ')';
        }

        $secondary = trim((string) ($row['secondary_category_name'] ?? ''));
        $secOtherSpec = trim((string) ($row['secondary_other_category_specification'] ?? ''));
        if ($secondary !== '' && (stripos($secondary, 'Others') !== false || stripos($secondary, 'Iba pa') !== false) && $secOtherSpec !== '') {
            $secondary .= ' (' . $secOtherSpec . ')';
        }

        return [
            'primary' => $primary,
            'secondary' => $secondary,
        ];
    }
}

if (!function_exists('agapLisoResolveRulingMeta')) {
    /**
     * Return human-readable ruling, forwarding destination, and badge styling metadata for a complaint row.
     *
     * @param array<string, mixed> $row
     * @return array{ruling: string, badge: string, tone: string, destination: string}
     */
    function agapLisoResolveRulingMeta(array $row): array
    {
        $decision = (string) ($row['screening_decision'] ?? 'Pending');
        $agency = trim((string) ($row['liso_endorsement_agency'] ?? ''));
        $caseNumber = trim((string) ($row['case_number'] ?? ''));

        if ($decision === 'Eligible') {
            $dest = 'Paanyaya Queue (Lupon Clerk Scheduling)';
            if ($caseNumber !== '') {
                $dest .= ' · Docketed as ' . $caseNumber;
            }
            return [
                'ruling' => 'Within KP Jurisdiction (Eligible)',
                'badge' => 'Eligible — Paanyaya Queue',
                'tone' => 'eligible',
                'destination' => $dest,
            ];
        }

        if ($decision === 'Referred') {
            return [
                'ruling' => 'Outside KP Jurisdiction (External Endorsement)',
                'badge' => 'Referred — External Agency',
                'tone' => 'referred',
                'destination' => $agency !== '' ? $agency : 'External Government Agency',
            ];
        }

        if ($decision === 'Rejected') {
            return [
                'ruling' => 'Ineligible / Rejected under KP Jurisdiction',
                'badge' => 'Rejected / Ineligible',
                'tone' => 'rejected',
                'destination' => 'Closed / Not Forwarded to Paanyaya',
            ];
        }

        if ($decision === 'Duplicate') {
            return [
                'ruling' => 'Marked Duplicate Intake',
                'badge' => 'Duplicate',
                'tone' => 'rejected',
                'destination' => 'Closed / Duplicate Entry',
            ];
        }

        return [
            'ruling' => 'Pending LISO Jurisdiction Screening',
            'badge' => 'Pending Screening',
            'tone' => 'pending',
            'destination' => 'Awaiting LISO Decision',
        ];
    }
}

if (!function_exists('agapLisoLoadComplaintRecord')) {
    /**
     * Load a complaint with parties, category metadata, BPSO notes, and LISO officer names.
     *
     * @return array<string, mixed>|null
     */
    function agapLisoLoadComplaintRecord(PDO $db, int $complaintId): ?array
    {
        $stmt = $db->prepare(
            "SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title,
                    c.narrative, c.requested_resolution, c.case_type, c.status, c.screening_decision,
                    c.review_notes, c.submitted_by, c.is_draft, c.intake_source,
                    c.category_id, cat.category_name, c.proposed_category_id,
                    c.secondary_category_id, sec_cat.category_name AS secondary_category_name,
                    c.other_category_specification, c.secondary_other_category_specification,
                    c.incident_date, c.incident_time, c.incident_purok, c.incident_location, c.incident_street,
                    c.bpso_status, c.bpso_blotter_no, c.bpso_private_notes, c.bpso_reviewed_at,
                    c.liso_assigned_to, c.liso_assigned_at, c.liso_reviewed_by, c.liso_reviewed_at,
                    c.liso_endorsement_agency, c.liso_counseling_notes, c.liso_endorsed_at,
                    c.assigned_queue, c.routing_route, c.routing_reasons, c.created_at, c.updated_at,
                    cs.case_id, cs.case_number, cs.case_status,
                    TRIM(CONCAT_WS(' ', rev.first_name, NULLIF(rev.last_name, '-'))) AS liso_reviewer_name,
                    TRIM(CONCAT_WS(' ', bpso_u.first_name, NULLIF(bpso_u.last_name, '-'))) AS bpso_reviewer_name,
                    TRIM(CONCAT_WS(' ', enc.first_name, NULLIF(enc.last_name, '-'))) AS encoded_by_name
             FROM complaints c
             LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
             LEFT JOIN complaint_categories sec_cat ON sec_cat.category_id = c.secondary_category_id
             LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
             LEFT JOIN users rev ON rev.user_id = c.liso_reviewed_by
             LEFT JOIN users bpso_u ON bpso_u.user_id = c.bpso_reviewed_by
             LEFT JOIN users enc ON enc.user_id = c.encoded_by
             WHERE c.complaint_id = ? AND c.deleted_at IS NULL
             LIMIT 1"
        );
        $stmt->execute([$complaintId]);
        $raw = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$raw) {
            return null;
        }

        $record = PiiCryptoService::decryptPayload($raw);

        $pStmt = $db->prepare(
            "SELECT cp.party_type, cp.resident_id, r.first_name, r.middle_name, r.last_name, r.suffix,
                    r.address, r.purok, r.contact_no, r.residency_verified
             FROM complaint_parties cp
             INNER JOIN residents r ON r.resident_id = cp.resident_id
             WHERE cp.complaint_id = ?
               AND cp.party_type IN ('Complainant', 'Respondent')
             ORDER BY cp.party_id ASC"
        );
        $pStmt->execute([$complaintId]);
        $parties = PiiCryptoService::decryptPayload($pStmt->fetchAll(PDO::FETCH_ASSOC));

        $complainants = [];
        $complainantHeaderNames = [];
        $respondents = [];
        $compAddrs = [];
        $respAddrs = [];
        $compContacts = [];

        foreach ($parties as $party) {
            $name = agapLisoFormatResidentName($party);
            $resId = (int) ($party['resident_id'] ?? 0);
            $addrParts = array_filter([
                trim((string) ($party['address'] ?? '')),
                trim((string) ($party['purok'] ?? '')),
            ], static fn (string $v): bool => $v !== '');
            $addr = implode(', ', array_unique($addrParts));
            $contact = trim((string) ($party['contact_no'] ?? ''));

            if (strcasecmp((string) ($party['party_type'] ?? ''), 'Respondent') === 0) {
                if ($name !== '') {
                    $respondents[] = $name;
                }
                if ($addr !== '') {
                    $respAddrs[] = $addr;
                }
            } else {
                if ($name !== '') {
                    $complainants[] = $name;
                    $complainantHeaderNames[] = $resId > 0
                        ? ($name . ' (RES-TMN-' . str_pad((string) $resId, 5, '0', STR_PAD_LEFT) . ')')
                        : $name;
                }
                if ($addr !== '') {
                    $compAddrs[] = $addr;
                }
                if ($contact !== '') {
                    $compContacts[] = $contact;
                }
            }
        }

        $locParts = array_filter([
            trim((string) ($record['incident_purok'] ?? '')),
            trim((string) ($record['incident_location'] ?? '')),
            trim((string) ($record['incident_street'] ?? '')),
        ], static fn (string $v): bool => $v !== '');
        $dedupedLoc = [];
        foreach ($locParts as $part) {
            $isDup = false;
            foreach ($dedupedLoc as $existing) {
                if (strcasecmp($existing, $part) === 0 || stripos($existing, $part) !== false || stripos($part, $existing) !== false) {
                    $isDup = true;
                    break;
                }
            }
            if (!$isDup) {
                $dedupedLoc[] = $part;
            }
        }

        $incDateRaw = trim((string) ($record['incident_date'] ?? ''));
        $incTimeRaw = trim((string) ($record['incident_time'] ?? ''));
        $incDateFmt = $incDateRaw !== '' ? date('M j, Y', strtotime($incDateRaw)) : 'Not recorded';
        $incTimeFmt = $incTimeRaw !== '' ? date('g:i A', strtotime($incTimeRaw)) : '';

        $record['complainant_display'] = $complainants ? implode(', ', array_unique($complainants)) : 'Complainant';
        $record['complainant_header_display'] = $complainantHeaderNames ? implode(', ', array_unique($complainantHeaderNames)) : $record['complainant_display'];
        $record['respondent_display'] = $respondents ? implode(', ', array_unique($respondents)) : 'Respondent not specified';
        $record['complainant_address'] = $compAddrs ? implode(' · ', array_unique($compAddrs)) : 'Barangay Tumana';
        $record['respondent_address'] = $respAddrs ? implode(' · ', array_unique($respAddrs)) : 'Barangay Tumana';
        $record['complainant_contacts'] = $compContacts ? implode(', ', array_unique($compContacts)) : '';
        $record['incident_place_display'] = $dedupedLoc ? implode(', ', $dedupedLoc) : 'Barangay Tumana';
        $record['incident_datetime_display'] = trim($incDateFmt . ($incTimeFmt !== '' ? ' · ' . $incTimeFmt : ''));
        $record['ref_display'] = trim((string) ($record['intake_reference'] ?: ($record['complaint_number'] ?: ('CMP-' . $complaintId))));

        return $record;
    }
}
