<?php

declare(strict_types=1);

require_once __DIR__ . '/PiiCryptoService.php';

/** Provides Barangay Secretary dashboard, oversight, purok, and LTIA overview datasets. */
final class SecretaryDashboardService
{
    public const DEFAULT_PUROKS = [
        ['name' => 'Purok 1', 'blocks' => 'Block 1 – Block 4 (Basketball Court / Sampaguita)'],
        ['name' => 'Purok 2', 'blocks' => 'Block 1 – Block 5 (Acacia St.)'],
        ['name' => 'Purok 3', 'blocks' => 'Block 1 – Block 3 (Molave & Mahogany St.)'],
        ['name' => 'Purok 4', 'blocks' => 'Block 1 – Block 4 (Rosal & Sampaguita)'],
        ['name' => 'Purok 5', 'blocks' => 'Kamagong St.'],
        ['name' => 'Purok 6', 'blocks' => 'Narra St.'],
        ['name' => 'Purok 7', 'blocks' => 'Block 1 – Block 3'],
    ];

    /** Normalizes stored `barangay_puroks` JSON into `[['name' => ..., 'blocks' => ...], ...]`. */
    public static function normalizePuroks(?string $rawJson): array
    {
        $decoded = is_string($rawJson) && trim($rawJson) !== '' ? json_decode($rawJson, true) : null;
        if (!is_array($decoded) || empty($decoded)) {
            return self::DEFAULT_PUROKS;
        }

        $out = [];
        foreach ($decoded as $item) {
            if (is_string($item)) {
                $name = trim($item);
                if ($name !== '') {
                    $out[] = ['name' => $name, 'blocks' => ''];
                }
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? ($item['purok'] ?? '')));
                $blocks = trim((string) ($item['blocks'] ?? ($item['streets'] ?? '')));
                if ($name !== '') {
                    $out[] = ['name' => $name, 'blocks' => $blocks];
                }
            }
        }

        return !empty($out) ? $out : self::DEFAULT_PUROKS;
    }

    /** Loads full Barangay Secretary KPI summary, case/complaint stream, and Purok directory. */
    public static function getOverviewData(PDO $db, int $limit = 150): array
    {
        $limit = max(1, min(300, $limit));

        // 1. Puroks from system_settings
        $purokStmt = $db->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'barangay_puroks' LIMIT 1");
        $purokStmt->execute();
        $puroks = self::normalizePuroks((string) ($purokStmt->fetchColumn() ?: ''));

        // 2. Minutes totals (Paanyaya dialogue minutes + formal KP hearing minutes)
        $paanyayaMinTotal = 0;
        $hearingMinTotal = 0;
        try {
            $paanyayaMinTotal = (int) $db->query('SELECT COUNT(*) FROM paanyaya_minutes')->fetchColumn();
        } catch (Throwable $e) {
            $paanyayaMinTotal = 0;
        }
        try {
            $hearingMinTotal = (int) $db->query('SELECT COUNT(*) FROM hearing_minutes')->fetchColumn();
        } catch (Throwable $e) {
            $hearingMinTotal = 0;
        }

        // 3. Query all non-draft, non-deleted complaints newest-first
        $sql = "
            SELECT
                c.complaint_id,
                c.complaint_number,
                c.intake_reference,
                c.bpso_blotter_no,
                c.complaint_title,
                c.narrative,
                c.status,
                c.bpso_status,
                c.screening_decision,
                c.identity_submission_mode,
                c.incident_purok,
                c.created_at,
                cs.case_id,
                cs.case_number,
                cs.case_status,
                COALESCE(cat.category_name, c.other_category_specification, 'Pending LISO') AS category_name,
                (SELECT COUNT(*) FROM paanyaya_minutes pm WHERE pm.complaint_id = c.complaint_id) AS paanyaya_minutes_count,
                CASE WHEN cs.case_id IS NOT NULL
                    THEN (SELECT COUNT(*) FROM hearing_minutes hm WHERE hm.case_id = cs.case_id)
                    ELSE 0
                END AS hearing_minutes_count,
                (SELECT COUNT(*) FROM paanyayas pa WHERE pa.complaint_id = c.complaint_id) AS paanyaya_count,
                (
                    SELECT COUNT(*)
                    FROM paanyayas pa_active
                    WHERE pa_active.complaint_id = c.complaint_id
                      AND pa_active.status NOT IN ('Cancelled', 'Completed', 'Resolved', 'Unresolved', 'Escalated')
                ) AS active_paanyaya_count,
                CASE WHEN cs.case_id IS NOT NULL
                    THEN (
                        SELECT COUNT(*)
                        FROM hearings h_active
                        WHERE h_active.case_id = cs.case_id
                          AND h_active.status NOT IN ('Cancelled', 'Office Cancelled', 'Completed', 'Rescheduled')
                          AND COALESCE(h_active.queue_status, 'Waiting') <> 'Concluded'
                    )
                    ELSE 0
                END AS active_hearing_count,
                CASE WHEN cs.case_id IS NOT NULL
                    THEN (SELECT COUNT(*) FROM settlements st WHERE st.case_id = cs.case_id AND st.settlement_date IS NOT NULL)
                    ELSE 0
                END AS settlement_count,
                CASE WHEN cs.case_id IS NOT NULL
                    THEN (SELECT COUNT(*) FROM cfa_records cfa WHERE cfa.case_id = cs.case_id)
                    ELSE 0
                END AS cfa_count,
                CASE WHEN cs.case_id IS NOT NULL
                    THEN (
                        SELECT sd.delivery_status
                        FROM summon_deliveries sd
                        LEFT JOIN hearings hh ON hh.hearing_id = sd.hearing_id
                        WHERE sd.case_id = cs.case_id
                          AND COALESCE(sd.delivery_status, '') <> 'Superseded'
                        ORDER BY
                            CASE WHEN cs.case_status IN ('Settled', 'Arbitration Award', 'CFA Issued', 'Closed', 'Dismissed', 'Archived')
                                      AND sd.delivery_status = 'Served' THEN 0 ELSE 1 END,
                            CASE WHEN hh.hearing_id IS NOT NULL THEN 0 ELSE 1 END,
                            COALESCE(sd.hearing_id, 0) DESC,
                            CASE WHEN sd.delivery_status = 'Served' THEN 0 WHEN sd.delivery_status IN ('Unserved', 'Failed') THEN 1 ELSE 2 END,
                            COALESCE(sd.served_at, sd.attempted_at, sd.created_at) DESC,
                            sd.delivery_id DESC
                        LIMIT 1
                    )
                    ELSE NULL
                END AS summon_delivery_status,
                (SELECT psa.outcome FROM paanyaya_service_attempts psa WHERE psa.complaint_id = c.complaint_id ORDER BY psa.attempt_id DESC LIMIT 1) AS paanyaya_delivery_outcome,
                (SELECT COUNT(*) FROM paanyaya_service_attempts psa2 WHERE psa2.complaint_id = c.complaint_id) AS paanyaya_attempt_count
            FROM complaints c
            LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id AND cs.deleted_at IS NULL
            LEFT JOIN complaint_categories cat ON cat.category_id = COALESCE(c.category_id, c.proposed_category_id)
            WHERE COALESCE(c.is_draft, 0) = 0
              AND c.deleted_at IS NULL
            ORDER BY c.complaint_id DESC
            LIMIT {$limit}
        ";
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // 4. Batch-load party labels (with RES-TMN-XXXXX handles) for all fetched complaint IDs
        $partiesByComplaint = self::loadPartiesByComplaint($db, array_column($rows, 'complaint_id'));

        $kpis = [
            'total' => count($rows),
            'active_hearings' => 0,
            'settled' => 0,
            'cfa_docketed' => 0,
            'minutes_recorded' => $paanyayaMinTotal + $hearingMinTotal,
            'in_paanyaya' => 0,
            'docketed_kp7' => 0,
            'with_minutes_records' => 0,
            'settlement_rate' => 0,
        ];

        $items = [];
        foreach ($rows as $row) {
            $cid = (int) $row['complaint_id'];
            $hasCase = !empty($row['case_id']);
            $cStatus = trim((string) ($row['status'] ?? 'Submitted'));
            $caseStatus = trim((string) ($row['case_status'] ?? ''));
            $bpsoStatus = trim((string) ($row['bpso_status'] ?? 'Endorsed to LISO'));
            $screening = trim((string) ($row['screening_decision'] ?? 'Pending'));
            $isWithheld = (($row['identity_submission_mode'] ?? '') === 'Withheld');

            $partyInfo = $partiesByComplaint[$cid] ?? ['complainants' => [], 'respondents' => []];
            $compStr = !empty($partyInfo['complainants'])
                ? implode(', ', $partyInfo['complainants'])
                : ($isWithheld ? 'Unverified / Pending Verification' : 'Complainant');
            if ($isWithheld && $bpsoStatus !== 'Endorsed to LISO') {
                $compStr = 'Unverified / Pending Verification';
            }
            $respStr = !empty($partyInfo['respondents']) ? implode(', ', $partyInfo['respondents']) : 'Respondent';

            $ref = trim((string) ($row['case_number'] ?? ''));
            if ($ref === '') {
                $ref = trim((string) ($row['complaint_number'] ?? ''));
            }
            if ($ref === '') {
                $ref = trim((string) ($row['intake_reference'] ?? ''));
            }
            if ($ref === '') {
                $ref = sprintf('INT-%s-%06d', date('Y', strtotime((string) ($row['created_at'] ?? 'now'))), $cid);
            }

            $minutesCount = (int) ($row['paanyaya_minutes_count'] ?? 0) + (int) ($row['hearing_minutes_count'] ?? 0);

            $deliveryLabel = 'N/A';
            if (!empty($row['summon_delivery_status'])) {
                $deliveryLabel = (string) $row['summon_delivery_status'];
            } elseif ((int) ($row['paanyaya_attempt_count'] ?? 0) > 0) {
                $outcome = trim((string) ($row['paanyaya_delivery_outcome'] ?? ''));
                $deliveryLabel = $outcome !== '' ? ($outcome === 'Delivered' ? 'Served' : $outcome) : 'Pending';
            }

            $isSettled = in_array($caseStatus, ['Settled', 'Arbitration Award'], true)
                || (int) ($row['settlement_count'] ?? 0) > 0;
            $isCfa = ((int) ($row['cfa_count'] ?? 0) > 0)
                || str_contains(strtolower($cStatus), 'cfa')
                || str_contains(strtolower($caseStatus), 'cfa');
            $isTerminalNonActive = in_array($cStatus, ['Rejected', 'Dismissed', 'Referred', 'Archived'], true)
                || in_array($caseStatus, ['Dismissed', 'Withdrawn', 'Archived', 'Closed'], true);
            $isActive = ((int) ($row['active_hearing_count'] ?? 0) + (int) ($row['active_paanyaya_count'] ?? 0)) > 0;

            $isInPaanyaya = ($cStatus === 'Pre-Docketed (Paanyaya)' || $cStatus === 'Accepted' || ((int) ($row['paanyaya_count'] ?? 0) > 0 && !$hasCase && !$isSettled));

            if ($isSettled) {
                $kpis['settled']++;
            }
            if ($isCfa) {
                $kpis['cfa_docketed']++;
            }
            if ($isActive) {
                $kpis['active_hearings']++;
            }
            if ($isInPaanyaya) {
                $kpis['in_paanyaya']++;
            }
            if ($hasCase) {
                $kpis['docketed_kp7']++;
            }
            if ($minutesCount > 0) {
                $kpis['with_minutes_records']++;
            }

            [$statusBadge, $statusTone] = self::resolveStatusPresentation(
                $cStatus,
                $caseStatus,
                $bpsoStatus,
                $screening,
                $hasCase,
                $deliveryLabel,
                $isSettled,
                $isCfa
            );

            $narrative = trim((string) ($row['narrative'] ?? ''));
            if ($narrative === '') {
                $narrative = trim((string) ($row['complaint_title'] ?? ''));
            }
            if ($narrative === '') {
                $narrative = 'Barangay Justice complaint record.';
            }

            $categoryLabel = trim((string) ($row['category_name'] ?? 'Pending LISO'));
            if ($categoryLabel === '' || ($bpsoStatus !== 'Endorsed to LISO' && !$hasCase && $categoryLabel === 'Pending LISO')) {
                $categoryLabel = 'Pending LISO';
            }

            $items[] = [
                'complaint_id' => $cid,
                'case_id' => $hasCase ? (int) $row['case_id'] : null,
                'ref' => $ref,
                'parties' => $compStr . ' vs. ' . $respStr,
                'narrative' => $narrative,
                'category' => $categoryLabel,
                'status_label' => $statusBadge,
                'status_tone' => $statusTone,
                'minutes_count' => $minutesCount,
                'delivery_label' => $deliveryLabel,
                'has_case' => $hasCase,
                'is_paanyaya' => $isInPaanyaya,
                'is_active' => $isActive,
                'is_settled' => $isSettled,
                'is_cfa' => $isCfa,
                'created_at' => (string) ($row['created_at'] ?? ''),
                'details_url' => '../complaints/complaint-details.php?id=' . $cid,
            ];
        }

        $kpis['settlement_rate'] = $kpis['total'] > 0
            ? (int) round(($kpis['settled'] / $kpis['total']) * 100)
            : 0;

        return [
            'kpis' => $kpis,
            'items' => $items,
            'puroks' => $puroks,
        ];
    }

    /** Loads decrypted complainant & respondent labels keyed by complaint_id. */
    private static function loadPartiesByComplaint(PDO $db, array $complaintIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $complaintIds), static fn (int $id): bool => $id > 0)));
        if (empty($ids)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $db->prepare("
            SELECT
                cp.complaint_id,
                cp.party_type,
                cp.resident_id,
                r.first_name,
                r.middle_name,
                r.last_name,
                r.suffix,
                u.username AS portal_username
            FROM complaint_parties cp
            INNER JOIN residents r ON r.resident_id = cp.resident_id
            LEFT JOIN resident_user_profiles rup ON rup.resident_id = r.resident_id
            LEFT JOIN users u ON u.user_id = rup.user_id
            WHERE cp.complaint_id IN ($placeholders)
              AND cp.party_type IN ('Complainant', 'Respondent')
            ORDER BY cp.party_id ASC
        ");
        $stmt->execute($ids);

        $map = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $row = PiiCryptoService::decryptPayload($row);
            $cid = (int) $row['complaint_id'];
            $first = trim((string) ($row['first_name'] ?? ''));
            $mid = trim((string) ($row['middle_name'] ?? ''));
            $last = trim((string) ($row['last_name'] ?? ''));
            $suffix = trim((string) ($row['suffix'] ?? ''));
            $midInitial = $mid !== '' ? mb_substr($mid, 0, 1) . '.' : '';
            $fullName = trim(implode(' ', array_filter([$first, $midInitial, $last, $suffix], static fn (string $v): bool => $v !== '' && $v !== '-')));
            if ($fullName === '') {
                $fullName = $row['party_type'] === 'Complainant' ? 'Complainant' : 'Respondent';
            }

            if ($row['party_type'] === 'Complainant') {
                $rid = (int) ($row['resident_id'] ?? 0);
                $handle = trim((string) ($row['portal_username'] ?? ''));
                $tag = '';
                if (str_starts_with($handle, 'RES-TMN-')) {
                    $tag = $handle;
                } elseif ($rid > 0) {
                    $tag = sprintf('RES-TMN-%05d', $rid);
                }
                if ($tag !== '' && !str_contains($fullName, 'Unverified')) {
                    $fullName .= ' (' . $tag . ')';
                }
                $map[$cid]['complainants'][] = $fullName;
            } else {
                $map[$cid]['respondents'][] = $fullName;
            }
        }

        return $map;
    }

    /** Resolves user-facing status badge label and visual tone. */
    private static function resolveStatusPresentation(
        string $cStatus,
        string $caseStatus,
        string $bpsoStatus,
        string $screening,
        bool $hasCase,
        string $deliveryLabel,
        bool $isSettled,
        bool $isCfa
    ): array {
        if ($isSettled) {
            return ['Settled — Amicable Settlement', 'ok'];
        }
        if ($isCfa) {
            return ['CFA Issued', 'warn'];
        }
        if ($bpsoStatus === 'Pending BPSO Review') {
            return ['Pending BPSO Screening', 'warn'];
        }
        if ($bpsoStatus === 'Needs Clarification') {
            return ['Needs BPSO Clarification', 'warn'];
        }
        if ($bpsoStatus === 'Rejected' || $cStatus === 'Rejected') {
            return ['Rejected / Archived', 'danger'];
        }
        if ($hasCase && $caseStatus !== '') {
            if ($caseStatus === 'Conciliation') {
                return ['Pangkat Conciliation Scheduled', 'info'];
            }
            if ($caseStatus === 'Mediation') {
                return ['Mediation Hearing Active', 'info'];
            }
            return [$caseStatus, 'info'];
        }
        if ($cStatus === 'Pre-Docketed (Paanyaya)') {
            if ($deliveryLabel === 'Served') {
                return ['Paanyaya Served — Ready for Dialogue', 'ok'];
            }
            if ($deliveryLabel === 'Pending') {
                return ['Paanyaya Assigned to Summons Server', 'info'];
            }
            return ['Pre-Docketed (Paanyaya)', 'info'];
        }
        if ($cStatus === 'Accepted' || $screening === 'Eligible') {
            return ['Eligible — Ready for Paanyaya', 'info'];
        }
        if ($cStatus === 'Referred') {
            return ['Referred to Appropriate Agency', 'neutral'];
        }
        if (in_array($cStatus, ['Submitted', 'Filed', 'Under Review'], true)) {
            return ['Pending LISO Screening', 'warn'];
        }
        return [$cStatus !== '' ? $cStatus : 'Pending LISO Screening', 'neutral'];
    }
}
