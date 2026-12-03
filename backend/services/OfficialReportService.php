<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/Setting.php';
require_once __DIR__ . '/PiiCryptoService.php';

final class OfficialReportService
{
    public const MONTH_SHORT = [
        1 => 'JAN', 2 => 'FEB', 3 => 'MAR', 4 => 'APR',
        5 => 'MAY', 6 => 'JUN', 7 => 'JUL', 8 => 'AUG',
        9 => 'SEP', 10 => 'OCT', 11 => 'NOV', 12 => 'DEC',
    ];

    /**
     * Resolve year, period scope, covered month list, date boundaries, and display label.
     */
    public static function resolvePeriodParams(array $params): array
    {
        $rawYear = filter_var($params['year'] ?? ($params['form6_year'] ?? date('Y')), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 2000, 'max_range' => 2100],
        ]);
        $year = $rawYear ?: (int) date('Y');

        $rawPeriod = strtolower(trim((string) ($params['period'] ?? ($params['form6_period'] ?? ''))));
        $rawMonths = trim((string) ($params['months'] ?? ''));

        $months = [];
        $periodCode = 'monthly';

        if (in_array($rawPeriod, ['yearly', 'annual', 'all'], true)) {
            $months = range(1, 12);
            $periodCode = 'yearly';
        } elseif (in_array($rawPeriod, ['q1', 'q2', 'q3', 'q4'], true)) {
            $q = (int) substr($rawPeriod, 1);
            $startM = (($q - 1) * 3) + 1;
            $months = [$startM, $startM + 1, $startM + 2];
            $periodCode = $rawPeriod;
        } elseif ($rawMonths !== '') {
            $months = array_values(array_unique(array_filter(
                array_map('intval', explode(',', $rawMonths)),
                static fn (int $m): bool => $m >= 1 && $m <= 12
            )));
            sort($months);
            $periodCode = 'custom';
        }

        if (!$months) {
            if (!empty($params['quarter'])) {
                $q = max(1, min(4, (int) $params['quarter']));
                $startM = (($q - 1) * 3) + 1;
                $months = [$startM, $startM + 1, $startM + 2];
                $periodCode = 'q' . $q;
            } else {
                $month = filter_var($params['month'] ?? date('n'), FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => 12],
                ]) ?: (int) date('n');
                $months = [$month];
                $periodCode = 'monthly';
            }
        }

        sort($months);
        $startDate = sprintf('%04d-%02d-01', $year, min($months));
        $endDate = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, max($months))));

        if ($months === range(1, 12)) {
            $periodLabel = 'Yearly (January – December ' . $year . ')';
            $quarterLabel = 'CY ' . $year . ' (Annual)';
        } elseif (count($months) === 3 && $months[1] === $months[0] + 1 && $months[2] === $months[0] + 2 && (($months[0] - 1) % 3 === 0)) {
            $qNum = (int) ceil($months[0] / 3);
            $periodLabel = 'Q' . $qNum . ' (' . date('M', mktime(0, 0, 0, $months[0], 1)) . ' – ' . date('M', mktime(0, 0, 0, $months[2], 1)) . ' ' . $year . ')';
            $quarterLabel = 'Quarter ' . $qNum;
        } else {
            $periodLabel = implode(', ', array_map(static fn (int $m): string => date('F', mktime(0, 0, 0, $m, 1)), $months)) . ' ' . $year;
            $quarterLabel = 'Quarter ' . (int) ceil($months[0] / 3);
        }

        return [
            'year' => $year,
            'period_code' => $periodCode,
            'months' => $months,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'period_label' => $periodLabel,
            'quarter_label' => $quarterLabel,
        ];
    }

    /**
     * Build consistent report dataset for Form 06, Form 08, KP Monitoring, and CFA Cases.
     */
    public static function buildReportDataset(PDO $db, string $type, int $year, array $months): array
    {
        $months = array_values(array_unique(array_filter(array_map('intval', $months), static fn (int $m): bool => $m >= 1 && $m <= 12)));
        if (!$months) {
            $months = [1];
        }
        sort($months);

        $settings = (new Setting($db))->getAllSettings();
        $profile = Setting::getBarangayProfile($db);

        $availableYears = [(int) date('Y'), $year];
        $yrStmt = $db->query("SELECT DISTINCT YEAR(COALESCE(docket_date, DATE(created_at))) AS yr FROM cases WHERE deleted_at IS NULL AND COALESCE(docket_date, DATE(created_at)) IS NOT NULL ORDER BY yr DESC");
        if ($yrStmt) {
            foreach ($yrStmt->fetchAll(PDO::FETCH_COLUMN) as $yrVal) {
                $yi = (int) $yrVal;
                if ($yi >= 2000 && $yi <= 2100) {
                    $availableYears[] = $yi;
                }
            }
        }
        $availableYears = array_values(array_unique($availableYears));
        rsort($availableYears);

        $placeholders = implode(',', array_fill(0, count($months), '?'));
        $baseSql = "
            SELECT c.case_id,
                   c.complaint_id,
                   c.case_number,
                   c.case_type,
                   c.case_status,
                   COALESCE(c.docket_date, DATE(c.created_at)) AS effective_docket_date,
                   MONTH(COALESCE(c.docket_date, DATE(c.created_at))) AS docket_month,
                   c.docket_date,
                   c.created_at AS date_encoded,
                   co.complaint_title,
                   co.requested_resolution,
                   cat.category_name,
                   (SELECT MIN(DATE(h.hearing_date))
                    FROM hearings h
                    WHERE h.case_id = c.case_id
                      AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Rescheduled')) AS initial_confrontation_date,
                   (SELECT COUNT(*)
                    FROM hearings h
                    WHERE h.case_id = c.case_id
                      AND h.hearing_type = 'Conciliation'
                      AND h.status = 'Completed') AS completed_conciliation,
                   s.settlement_date,
                   s.agreement_details,
                   s.compliance_status,
                   s.compliance_date,
                   ar.award_date,
                   ar.award_details,
                   (SELECT MAX(COALESCE(ep.notice_of_execution_date, DATE(ep.updated_at)))
                    FROM execution_proceedings ep
                    WHERE ep.case_id = c.case_id
                      AND ep.execution_status = 'Enforced / Complied') AS execution_date,
                   cfa.cfa_type,
                   cfa.issuance_date AS cfa_date,
                   cfa.reason AS cfa_reason,
                   cfa.created_at AS cfa_encoded
            FROM cases c
            JOIN complaints co ON co.complaint_id = c.complaint_id
            LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
            LEFT JOIN settlements s ON s.case_id = c.case_id
            LEFT JOIN arbitration_records ar ON ar.case_id = c.case_id
            LEFT JOIN (
                SELECT cfa1.*
                FROM cfa_records cfa1
                INNER JOIN (
                    SELECT case_id, MAX(cfa_id) AS max_cfa_id
                    FROM cfa_records
                    GROUP BY case_id
                ) cfa_m ON cfa_m.max_cfa_id = cfa1.cfa_id
            ) cfa ON cfa.case_id = c.case_id
            WHERE c.deleted_at IS NULL
              AND co.deleted_at IS NULL
        ";

        if ($type === 'certificate') {
            $sql = $baseSql
                . " AND cfa.cfa_id IS NOT NULL"
                . " AND YEAR(COALESCE(cfa.issuance_date, DATE(cfa.created_at))) = ?"
                . " AND MONTH(COALESCE(cfa.issuance_date, DATE(cfa.created_at))) IN ({$placeholders})"
                . " ORDER BY COALESCE(cfa.issuance_date, DATE(cfa.created_at)) ASC, c.case_id ASC";
        } else {
            $sql = $baseSql
                . " AND YEAR(COALESCE(c.docket_date, DATE(c.created_at))) = ?"
                . " AND MONTH(COALESCE(c.docket_date, DATE(c.created_at))) IN ({$placeholders})"
                . " ORDER BY COALESCE(c.docket_date, DATE(c.created_at)) ASC, c.case_id ASC";
        }

        $stmt = $db->prepare($sql);
        $stmt->execute(array_merge([$year], $months));
        $cases = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Hydrate decrypted complainant & respondent names via complaint_parties
        $complaintIds = array_values(array_unique(array_filter(array_map(
            static fn (array $r): int => (int) ($r['complaint_id'] ?? 0),
            $cases
        ))));
        $partyNames = self::loadDecryptedParties($db, $complaintIds);
        foreach ($cases as &$caseRow) {
            $cid = (int) ($caseRow['complaint_id'] ?? 0);
            $caseRow['complainant_name'] = $partyNames[$cid]['Complainant'] ?? '';
            $caseRow['respondent_name'] = $partyNames[$cid]['Respondent'] ?? '';
        }
        unset($caseRow);

        $monthsMatrix = [];
        foreach ($months as $mNum) {
            $monthsMatrix[$mNum] = [
                'month' => $mNum,
                'label' => self::MONTH_SHORT[$mNum],
                'crim' => 0, 'civil' => 0, 'oth' => 0, 'nat_tot' => 0,
                'med' => 0, 'conc' => 0, 'arb' => 0, 'set_tot' => 0,
                'pend' => 0, 'dism' => 0, 'rep' => 0, 'cfa' => 0, 'drop' => 0, 'referred' => 0, 'outside' => 0, 'uns_tot' => 0,
                'total' => 0,
            ];
        }
        $totals = [
            'crim' => 0, 'civil' => 0, 'oth' => 0, 'nat_tot' => 0,
            'med' => 0, 'conc' => 0, 'arb' => 0, 'set_tot' => 0,
            'pend' => 0, 'dism' => 0, 'rep' => 0, 'cfa' => 0, 'drop' => 0, 'referred' => 0, 'outside' => 0, 'uns_tot' => 0,
            'total' => 0,
        ];

        foreach ($cases as $row) {
            $mNum = (int) ($row['docket_month'] ?? 0);
            $nature = strtolower(trim((string) ($row['case_type'] ?? '')));
            $natKey = $nature === 'criminal' ? 'crim' : ($nature === 'civil' ? 'civil' : 'oth');

            if (isset($monthsMatrix[$mNum])) {
                $monthsMatrix[$mNum][$natKey]++;
                $monthsMatrix[$mNum]['nat_tot']++;
                $monthsMatrix[$mNum]['total']++;
            }
            $totals[$natKey]++;
            $totals['nat_tot']++;
            $totals['total']++;

            $cStatus = strtolower(trim((string) ($row['case_status'] ?? '')));
            $isSettled = false;
            $dispKey = 'pend';

            if (!empty($row['award_date']) || $cStatus === 'arbitration' || $cStatus === 'arbitration award') {
                $dispKey = 'arb';
                $isSettled = true;
            } elseif (!empty($row['settlement_date']) || $cStatus === 'settled') {
                $dispKey = ((int) ($row['completed_conciliation'] ?? 0) > 0) ? 'conc' : 'med';
                $isSettled = true;
            } elseif (str_contains($cStatus, 'repudiat')) {
                $dispKey = 'rep';
            } elseif (str_contains($cStatus, 'refer')) {
                $dispKey = 'drop';
                if (isset($monthsMatrix[$mNum])) {
                    $monthsMatrix[$mNum]['referred']++;
                }
                $totals['referred']++;
            } elseif (str_contains($cStatus, 'outside')) {
                $dispKey = 'drop';
                if (isset($monthsMatrix[$mNum])) {
                    $monthsMatrix[$mNum]['outside']++;
                }
                $totals['outside']++;
            } elseif (str_contains($cStatus, 'drop') || str_contains($cStatus, 'withdraw')) {
                $dispKey = 'drop';
            } elseif (str_contains($cStatus, 'dismiss')) {
                $dispKey = 'dism';
            } elseif (!empty($row['cfa_date']) || str_contains($cStatus, 'cfa')) {
                $dispKey = 'cfa';
            }

            if (isset($monthsMatrix[$mNum])) {
                $monthsMatrix[$mNum][$dispKey]++;
                $monthsMatrix[$mNum][$isSettled ? 'set_tot' : 'uns_tot']++;
            }
            $totals[$dispKey]++;
            $totals[$isSettled ? 'set_tot' : 'uns_tot']++;
        }

        $savingsRate = is_numeric($settings['kp_estimated_savings_rate'] ?? null)
            ? (float) $settings['kp_estimated_savings_rate']
            : (float) ($profile['ltia_savings_per_case'] ?? 9500);

        $configuredDemographic = static function (mixed $value, string $legacyPlaceholder): string {
            $normalized = trim((string) $value);
            return ($normalized === '' || strcasecmp($normalized, $legacyPlaceholder) === 0)
                ? 'Not Configured'
                : $normalized;
        };

        $meta = [
            'barangay_name' => trim((string) ($settings['barangay_name'] ?? 'Barangay Tumana')) ?: 'Barangay Tumana',
            'city_name' => trim((string) ($settings['city_name'] ?? 'City of Marikina')) ?: 'City of Marikina',
            'province_name' => trim((string) ($settings['province_name'] ?? 'NCR, Second District')) ?: 'NCR, Second District',
            'region_name' => trim((string) ($settings['region_name'] ?? 'National Capital Region (NCR)')) ?: 'National Capital Region (NCR)',
            'captain_name' => trim((string) ($settings['captain_name'] ?? '')) ?: 'HON. AKIKO LYNNE CENTENO',
            'mayor_name' => trim((string) ($settings['mayor_name'] ?? '')) ?: 'MARJORIE ANN TEODORO',
            'barangay_ira' => $configuredDemographic($settings['barangay_ira'] ?? '', '₱63M+'),
            'population' => $configuredDemographic($settings['barangay_population'] ?? '', '60,000+'),
            'land_area' => $configuredDemographic($settings['land_area'] ?? '', '191.4 Hectares'),
            'secretary_name' => trim((string) ($settings['lupon_secretary_name'] ?? ($settings['barangay_secretary_name'] ?? ''))) ?: 'Lupon Secretary',
            'lupon_count' => trim((string) ($settings['number_of_lupons'] ?? '')),
            'lupon_male' => trim((string) ($settings['lupon_male_count'] ?? '')),
            'lupon_female' => trim((string) ($settings['lupon_female_count'] ?? '')),
        ];

        $missingDemographics = [];
        foreach (['population', 'land_area', 'barangay_ira'] as $requiredMetaKey) {
            if ($meta[$requiredMetaKey] === 'Not Configured') {
                $missingDemographics[] = $requiredMetaKey;
            }
        }

        return [
            'year' => $year,
            'months' => $months,
            'cases' => $cases,
            'months_matrix' => $monthsMatrix,
            'totals' => $totals,
            'settled_pct' => $totals['total'] > 0 ? (int) round(($totals['set_tot'] / $totals['total']) * 100) : 0,
            'savings_rate' => $savingsRate,
            'estimated_savings' => round($totals['set_tot'] * $savingsRate, 2),
            'available_years' => $availableYears,
            'meta' => $meta,
            'missing_demographics' => $missingDemographics,
        ];
    }

    /**
     * Render HTML string as downloadable PDF via Dompdf.
     */
    public static function streamPdfDownload(string $html, string $filename, string $orientation = 'landscape', string $paper = 'A4'): void
    {
        $autoload = __DIR__ . '/../libs/dompdf/autoload.inc.php';
        if (!is_file($autoload)) {
            http_response_code(500);
            exit('PDF engine is not installed.');
        }
        require_once $autoload;

        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->setPaper($paper, $orientation);
        $dompdf->loadHtml($html, 'UTF-8');
        $dompdf->render();
        $pdfBytes = $dompdf->output();

        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        $safeName = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $filename) ?: 'agap-report.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . strlen($pdfBytes));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $pdfBytes;
        exit;
    }

    private static function loadDecryptedParties(PDO $db, array $complaintIds): array
    {
        $map = [];
        if (!$complaintIds) {
            return $map;
        }
        $ph = implode(',', array_fill(0, count($complaintIds), '?'));
        $stmt = $db->prepare("
            SELECT cp.complaint_id, cp.party_type, r.first_name, r.middle_name, r.last_name
            FROM complaint_parties cp
            JOIN residents r ON r.resident_id = cp.resident_id
            WHERE cp.complaint_id IN ({$ph})
            ORDER BY cp.party_id ASC
        ");
        $stmt->execute($complaintIds);
        $rows = PiiCryptoService::decryptPayload($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
        foreach ($rows as $row) {
            $cid = (int) ($row['complaint_id'] ?? 0);
            $pType = (string) ($row['party_type'] ?? '');
            $full = trim(implode(' ', array_filter([
                trim((string) ($row['first_name'] ?? '')),
                trim((string) ($row['middle_name'] ?? '')),
                (($row['last_name'] ?? '') !== '-' ? trim((string) ($row['last_name'] ?? '')) : ''),
            ])));
            if ($cid > 0 && $full !== '' && in_array($pType, ['Complainant', 'Respondent'], true)) {
                $existing = $map[$cid][$pType] ?? [];
                if (!in_array($full, $existing, true)) {
                    $existing[] = $full;
                }
                $map[$cid][$pType] = $existing;
            }
        }
        $out = [];
        foreach ($map as $cid => $types) {
            foreach ($types as $pType => $names) {
                $out[$cid][$pType] = implode(', ', $names);
            }
        }
        return $out;
    }
}
