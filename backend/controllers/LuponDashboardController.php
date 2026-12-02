<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/LuponDutyScheduleService.php';

class LuponDashboardController
{
    private PDO $conn;

    public function __construct()
    {
        $this->conn = (new Database())->connect();
        LuponDutyScheduleService::ensureSchema($this->conn);
    }

    /**
     * Check if a user is an Admin (1) or Clerk (2) overseeing the Lupon dashboard.
     */
    private function isOversightRole(int $userId): bool
    {
        $stmt = $this->conn->prepare("SELECT role_id FROM users WHERE user_id = ? LIMIT 1");
        $stmt->execute([$userId]);
        $roleId = (int) $stmt->fetchColumn();
        return in_array($roleId, [1, 2], true);
    }

    /**
     * Retrieve complete dashboard payload for a Lupon Member.
     */
    public function getDashboardData(int $userId): array
    {
        // 1. Get Member Duty Day & Schedule
        $dutySchedule = $this->getMemberDutySchedule($userId);
        $dutyDay = $dutySchedule['duty_day'] ?? 'No Duty Assigned';
        $dutyDays = $dutySchedule['duty_days'] ?? [];

        // 2. Member's Assigned Pangkat Cases (Active)
        $assignedCases = $this->getAssignedPangkatCases($userId);

        // 3. Duty Day Hearings (defaults to member's duty day or active assigned pangkat sessions)
        $dutyHearings = $this->getDutyHearings($userId, $dutyDays);

        $pendingScreenings = $this->getPendingScreenings($userId);
        $completedScreenings = $this->getCompletedScreenings($userId, 50);
        $approvedPaanyayaCount = count(array_filter(
            $completedScreenings,
            static fn(array $row): bool => ($row['screening_decision'] ?? '') === 'Eligible'
        ));
        $visibleComplaintIds = [];
        foreach ($pendingScreenings as $ps) {
            if (!empty($ps['complaint_id'])) {
                $visibleComplaintIds['c_' . (int) $ps['complaint_id']] = true;
            }
        }
        foreach ($dutyHearings as $dh) {
            if (!empty($dh['complaint_id'])) {
                $visibleComplaintIds['c_' . (int) $dh['complaint_id']] = true;
            } elseif (!empty($dh['case_id'])) {
                $visibleComplaintIds['cs_' . (int) $dh['case_id']] = true;
            }
        }
        foreach ($completedScreenings as $csRow) {
            if (!empty($csRow['complaint_id'])) {
                $visibleComplaintIds['c_' . (int) $csRow['complaint_id']] = true;
            }
        }

        // 4. KPIs for Top Cards
        $totalAssigned = count($assignedCases);
        $chairpersonCount = count(array_filter($assignedCases, fn($c) => ($c['my_role'] ?? '') === 'Chairman'));
        $secretaryCount = count(array_filter($assignedCases, fn($c) => ($c['my_role'] ?? '') === 'Secretary'));
        $memberCount = count(array_filter($assignedCases, fn($c) => ($c['my_role'] ?? '') === 'Member'));

        $todayHearingsCount = count(array_filter($dutyHearings, function ($h) {
            $hearingDate = substr((string) ($h['hearing_date'] ?? ''), 0, 10);
            return $hearingDate === date('Y-m-d');
        }));

        $pendingConciliations = count(array_filter($assignedCases, fn($c) => ($c['case_status'] ?? '') === 'Conciliation'));

        return [
            'user_id' => $userId,
            'duty_schedule' => $dutySchedule,
            'duty_day' => $dutyDay,
            'kpis' => [
                'total_assigned' => $totalAssigned,
                'as_chairman' => $chairpersonCount,
                'as_secretary' => $secretaryCount,
                'as_member' => $memberCount,
                'today_hearings' => $todayHearingsCount,
                'pending_conciliations' => $pendingConciliations,
                'awaiting_screening' => count($pendingScreenings),
                'scheduled_on_duty' => count($dutyHearings),
                'approved_paanyaya' => $approvedPaanyayaCount,
                'total_visible' => count($visibleComplaintIds),
            ],
            'duty_hearings' => $dutyHearings,
            'assigned_cases' => $assignedCases,
            'pending_screenings' => $pendingScreenings,
            'completed_screenings' => $completedScreenings,
        ];
    }

    public function getPendingScreenings(int $userId): array
    {
        $statement = $this->conn->prepare(
            "SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title,
                    LEFT(COALESCE(c.narrative, ''), 220) AS narrative_excerpt,
                    c.incident_location, c.incident_purok,
                    c.created_at, c.liso_assigned_at, c.bpso_reviewed_at, c.intake_source, cat.category_name,
                    (SELECT MAX(ir.responded_at) FROM complaint_information_requests ir
                     WHERE ir.complaint_id = c.complaint_id) AS resident_replied_at,
                    TRIM(CONCAT_WS(' ', encoder.first_name, NULLIF(encoder.last_name, '-'))) AS encoded_by_name
             FROM complaints c
             LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
             LEFT JOIN users encoder ON encoder.user_id = c.encoded_by
             WHERE (c.liso_assigned_to = ? OR c.liso_assigned_to IS NULL)
               AND c.deleted_at IS NULL
               AND c.is_draft = 0 AND c.status IN ('Submitted', 'Filed', 'Under Review')
               AND COALESCE(c.bpso_status, 'Endorsed to LISO') = 'Endorsed to LISO'
               AND c.screening_decision IN ('Pending', 'Needs Information')
               AND NOT EXISTS (SELECT 1 FROM cases cs WHERE cs.complaint_id = c.complaint_id)
             ORDER BY COALESCE(c.liso_assigned_at, c.bpso_reviewed_at, c.created_at) DESC, c.complaint_id DESC"
        );
        $statement->execute([$userId]);
        require_once __DIR__ . '/../services/PiiCryptoService.php';
        $rows = PiiCryptoService::decryptPayload($statement->fetchAll(PDO::FETCH_ASSOC));
        return $this->attachScreeningParties(is_array($rows) ? $rows : []);
    }

    /**
     * Retrieve already-screened LISO intakes visible to the user, ordered strictly latest to oldest.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCompletedScreenings(int $userId, int $limit = 200): array
    {
        $safeLimit = max(1, min(500, $limit));
        $isOversight = $this->isOversightRole($userId);

        $visibilityClause = $isOversight
            ? '1 = 1'
            : "(
                c.liso_reviewed_by = ?
                OR c.liso_assigned_to = ?
                OR EXISTS (
                    SELECT 1 FROM cases cs_vis
                    LEFT JOIN case_assignments ca_vis ON ca_vis.case_id = cs_vis.case_id AND ca_vis.member_id = ?
                    LEFT JOIN pangkat_groups pg_vis ON pg_vis.case_id = cs_vis.case_id
                    LEFT JOIN pangkat_members pm_vis ON pm_vis.pangkat_id = pg_vis.pangkat_id AND pm_vis.member_id = ?
                    LEFT JOIN hearings h_vis ON h_vis.case_id = cs_vis.case_id AND (h_vis.presiding_officer_id = ? OR h_vis.substitute_presider_id = ?)
                    WHERE cs_vis.complaint_id = c.complaint_id
                      AND (ca_vis.assignment_id IS NOT NULL OR pm_vis.pangkat_member_id IS NOT NULL OR h_vis.hearing_id IS NOT NULL)
                )
            )";

        $sql = "SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title,
                       c.status, c.screening_decision, c.case_type, c.category_id, cat.category_name,
                       c.secondary_category_id, sec_cat.category_name AS secondary_category_name,
                       c.other_category_specification, c.secondary_other_category_specification,
                       c.review_notes, c.liso_endorsement_agency, c.liso_counseling_notes,
                       c.assigned_queue, c.routing_route, c.intake_source,
                       c.liso_reviewed_at, c.liso_endorsed_at, c.liso_reviewed_by, c.liso_assigned_at,
                       c.created_at, c.updated_at,
                       TRIM(CONCAT_WS(' ', rev.first_name, NULLIF(rev.last_name, '-'))) AS liso_reviewer_name,
                       TRIM(CONCAT_WS(' ', encoder.first_name, NULLIF(encoder.last_name, '-'))) AS encoded_by_name
                FROM complaints c
                LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
                LEFT JOIN complaint_categories sec_cat ON sec_cat.category_id = c.secondary_category_id
                LEFT JOIN users rev ON rev.user_id = c.liso_reviewed_by
                LEFT JOIN users encoder ON encoder.user_id = c.encoded_by
                WHERE c.deleted_at IS NULL
                  AND c.is_draft = 0
                  AND c.screening_decision IN ('Eligible', 'Referred', 'Rejected', 'Duplicate')
                  AND {$visibilityClause}
                ORDER BY COALESCE(c.liso_reviewed_at, c.liso_endorsed_at, c.updated_at, c.created_at) DESC, c.complaint_id DESC
                LIMIT {$safeLimit}";

        $stmt = $this->conn->prepare($sql);
        $params = $isOversight ? [] : [$userId, $userId, $userId, $userId, $userId, $userId];
        $stmt->execute($params);
        require_once __DIR__ . '/../services/PiiCryptoService.php';
        $rows = PiiCryptoService::decryptPayload($stmt->fetchAll(PDO::FETCH_ASSOC));
        return $this->attachScreeningParties(is_array($rows) ? $rows : []);
    }

    /**
     * Attach formatted complainant and respondent names to screening rows without showing single-word '-' placeholders.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function attachScreeningParties(array $rows): array
    {
        if (!$rows) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(array_map(
            static fn (array $r): int => (int) ($r['complaint_id'] ?? 0),
            $rows
        ))));

        $partyMap = [];
        if ($ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $pStmt = $this->conn->prepare(
                "SELECT cp.complaint_id, cp.party_type, r.first_name, r.middle_name, r.last_name, r.suffix
                 FROM complaint_parties cp
                 INNER JOIN residents r ON r.resident_id = cp.resident_id
                 WHERE cp.complaint_id IN ({$placeholders})
                   AND cp.party_type IN ('Complainant', 'Respondent')
                 ORDER BY cp.party_id ASC"
            );
            $pStmt->execute($ids);
            $partyRows = $pStmt->fetchAll(PDO::FETCH_ASSOC);
            require_once __DIR__ . '/../services/PiiCryptoService.php';
            $partyRows = PiiCryptoService::decryptPayload($partyRows);

            foreach ($partyRows as $p) {
                $cid = (int) ($p['complaint_id'] ?? 0);
                $ln = trim((string) ($p['last_name'] ?? ''));
                $name = trim(implode(' ', array_filter([
                    trim((string) ($p['first_name'] ?? '')),
                    trim((string) ($p['middle_name'] ?? '')),
                    $ln !== '-' ? $ln : '',
                    trim((string) ($p['suffix'] ?? '')),
                ], static fn (string $v): bool => $v !== '')));
                if ($name === '') {
                    continue;
                }
                $typeKey = strcasecmp((string) ($p['party_type'] ?? ''), 'Respondent') === 0 ? 'Respondent' : 'Complainant';
                $partyMap[$cid][$typeKey][] = $name;
            }
        }

        foreach ($rows as &$row) {
            $cid = (int) ($row['complaint_id'] ?? 0);
            $compList = array_values(array_unique($partyMap[$cid]['Complainant'] ?? []));
            $respList = array_values(array_unique($partyMap[$cid]['Respondent'] ?? []));
            $row['complainant_names'] = $compList ? implode(', ', $compList) : '';
            $row['respondent_names'] = $respList ? implode(', ', $respList) : '';
        }
        unset($row);

        return $rows;
    }

    /**
     * Get member's duty schedule from lupon_duty_schedules or fallback to Wednesday.
     */
    public function getMemberDutySchedule(int $userId): array
    {
        $schedule = $this->getMemberDutyScheduleRow($userId);
        return array_merge($schedule, $this->getMemberDutyGroup($userId));
    }

    /**
     * Standing Pangkat duty group the member is stationed in (Settings → Pangkat Duty Groups).
     */
    private function getMemberDutyGroup(int $userId): array
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT g.duty_group_id, g.group_name, g.station, gm.position AS group_position
                FROM pangkat_duty_group_members gm
                INNER JOIN pangkat_duty_groups g ON g.duty_group_id = gm.duty_group_id
                WHERE gm.member_id = ? AND g.is_active = 1
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        } catch (PDOException $e) {
            // Duty group tables are created on first use of the Settings panel.
        }
        return ['duty_group_id' => null, 'group_name' => null, 'station' => null, 'group_position' => null];
    }

    private function getMemberDutyScheduleRow(int $userId): array
    {
        try {
            $stmt = $this->conn->prepare("
                SELECT id, user_id, duty_day, start_time, end_time, notes, is_active
                FROM lupon_duty_schedules
                WHERE user_id = ? AND is_active = 1
                ORDER BY FIELD(duty_day, 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'), id ASC
            ");
            $stmt->execute([$userId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if ($rows) {
                $first = $rows[0];
                $days = array_values(array_unique(array_filter(array_map(static fn($r) => (string) ($r['duty_day'] ?? ''), $rows))));
                $first['duty_day'] = implode(', ', $days);
                $first['duty_days'] = $days;
                $first['schedules'] = $rows;
                return $first;
            }
        } catch (PDOException $e) {
            // Table lupon_duty_schedules may not exist yet; use unassigned fallback below
        }

        return [
            'id' => 0,
            'user_id' => $userId,
            'duty_day' => 'No Duty Assigned',
            'duty_days' => [],
            'start_time' => null,
            'end_time' => null,
            'notes' => 'No weekly duty day assigned yet',
            'is_active' => 0,
            'schedules' => []
        ];
    }

    /**
     * Retrieve all active cases where member is Chairman, Secretary, or Member.
     * For Admin/Clerk oversight accounts without direct member rows, returns all active Pangkat cases.
     */
    public function getAssignedPangkatCases(int $userId): array
    {
        $stmt = $this->conn->prepare("
            SELECT c.case_id, c.case_number, c.case_type, c.case_status, c.docket_date,
                   co.complaint_id, co.complaint_number, co.complaint_title, co.incident_date, co.incident_location,
                   cat.category_name,
                   pg.pangkat_id, pg.formation_date, pg.conciliation_deadline,
                   pm.position AS my_role, pm.status AS member_status,
                   COALESCE((
                       SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                       FROM complaint_parties cp
                       JOIN residents r ON r.resident_id = cp.resident_id
                       WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                   ), '') AS complainant_names,
                   COALESCE((
                       SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                       FROM complaint_parties cp
                       JOIN residents r ON r.resident_id = cp.resident_id
                       WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                   ), '') AS respondent_names,
                   (
                       SELECT COUNT(*)
                       FROM hearings h
                       WHERE h.case_id = c.case_id AND h.status NOT IN ('Cancelled', 'Office Cancelled')
                   ) AS hearing_count,
                   (
                       SELECT MAX(h.hearing_date)
                       FROM hearings h
                       WHERE h.case_id = c.case_id AND h.status = 'Completed'
                   ) AS last_hearing_date,
                   (
                       SELECT s.compliance_status
                       FROM settlements s
                       WHERE s.case_id = c.case_id
                       LIMIT 1
                   ) AS settlement_status
            FROM pangkat_members pm
            JOIN pangkat_groups pg ON pg.pangkat_id = pm.pangkat_id
            JOIN cases c ON c.case_id = pg.case_id
            JOIN complaints co ON co.complaint_id = c.complaint_id
            LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
            WHERE pm.member_id = ? AND pm.status = 'Active'
              AND c.deleted_at IS NULL
              AND c.case_status NOT IN ('Settled', 'Dismissed', 'Archived', 'Arbitration Award', 'CFA Issued', 'Closed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Repudiated')
            ORDER BY c.case_id DESC
        ");
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($rows) && $this->isOversightRole($userId)) {
            $oversightStmt = $this->conn->query("
                SELECT c.case_id, c.case_number, c.case_type, c.case_status, c.docket_date,
                       co.complaint_id, co.complaint_number, co.complaint_title, co.incident_date, co.incident_location,
                       cat.category_name,
                       pg.pangkat_id, pg.formation_date, pg.conciliation_deadline,
                       COALESCE((
                           SELECT pm_role.position
                           FROM pangkat_members pm_role
                           WHERE pm_role.pangkat_id = pg.pangkat_id AND pm_role.status = 'Active'
                           ORDER BY FIELD(pm_role.position, 'Chairman', 'Secretary', 'Member')
                           LIMIT 1
                       ), 'Chairman') AS my_role,
                       'Active' AS member_status,
                       COALESCE((
                           SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                           FROM complaint_parties cp
                           JOIN residents r ON r.resident_id = cp.resident_id
                           WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                       ), '') AS complainant_names,
                       COALESCE((
                           SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                           FROM complaint_parties cp
                           JOIN residents r ON r.resident_id = cp.resident_id
                           WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                       ), '') AS respondent_names,
                       (
                           SELECT COUNT(*)
                           FROM hearings h
                           WHERE h.case_id = c.case_id AND h.status NOT IN ('Cancelled', 'Office Cancelled')
                       ) AS hearing_count,
                       (
                           SELECT MAX(h.hearing_date)
                           FROM hearings h
                           WHERE h.case_id = c.case_id AND h.status = 'Completed'
                       ) AS last_hearing_date,
                       (
                           SELECT s.compliance_status
                           FROM settlements s
                           WHERE s.case_id = c.case_id
                           LIMIT 1
                       ) AS settlement_status
                FROM pangkat_groups pg
                JOIN cases c ON c.case_id = pg.case_id
                JOIN complaints co ON co.complaint_id = c.complaint_id
                LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
                WHERE EXISTS (
                    SELECT 1 FROM pangkat_members pm_chk
                    WHERE pm_chk.pangkat_id = pg.pangkat_id AND pm_chk.status = 'Active'
                )
                  AND c.deleted_at IS NULL
                  AND c.case_status NOT IN ('Settled', 'Dismissed', 'Archived', 'Arbitration Award', 'CFA Issued', 'Closed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Repudiated')
                ORDER BY c.case_id DESC
            ");
            $rows = $oversightStmt ? $oversightStmt->fetchAll(PDO::FETCH_ASSOC) : [];
        }

        return $rows;
    }

    /**
     * Retrieve hearings filtered by assigned duty day(s) and member's assigned cases.
     */
    public function getDutyHearings(int $userId, string|array $dutyDay): array
    {
        $isOversight = $this->isOversightRole($userId);
        $days = is_array($dutyDay)
            ? array_values(array_filter(array_map('trim', $dutyDay)))
            : array_values(array_filter(array_map('trim', explode(',', $dutyDay))));
        $days = array_values(array_filter($days, static fn($d) => $d !== '' && $d !== 'No Duty Assigned'));
        $dayClause = $days
            ? 'DAYNAME(h.hearing_date) IN (' . implode(',', array_fill(0, count($days), '?')) . ') OR '
            : '';

        if ($isOversight) {
            $stmt = $this->conn->prepare("
                SELECT h.hearing_id, h.hearing_type, h.hearing_date, h.end_time, h.venue, h.status, h.mediation_attempt,
                       h.complainant_attendance, h.respondent_attendance, h.attendance_notes,
                       DAYNAME(h.hearing_date) AS day_of_week,
                       c.case_id, c.case_number, c.case_status,
                       co.complaint_id, co.complaint_title,
                       pg.pangkat_id,
                       COALESCE(pm.position, (
                           SELECT pm_role.position
                           FROM pangkat_members pm_role
                           WHERE pm_role.pangkat_id = pg.pangkat_id AND pm_role.status = 'Active'
                           ORDER BY FIELD(pm_role.position, 'Chairman', 'Secretary', 'Member')
                           LIMIT 1
                       )) AS my_role,
                       COALESCE((
                           SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                           FROM complaint_parties cp
                           JOIN residents r ON r.resident_id = cp.resident_id
                           WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                       ), '') AS complainant_names,
                       COALESCE((
                           SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                           FROM complaint_parties cp
                           JOIN residents r ON r.resident_id = cp.resident_id
                           WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                       ), '') AS respondent_names
                FROM hearings h
                JOIN cases c ON c.case_id = h.case_id
                JOIN complaints co ON co.complaint_id = c.complaint_id
                LEFT JOIN pangkat_groups pg ON pg.case_id = c.case_id
                LEFT JOIN pangkat_members pm ON pm.pangkat_id = pg.pangkat_id AND pm.member_id = ?
                WHERE ({$dayClause}pg.pangkat_id IS NOT NULL)
                  AND c.deleted_at IS NULL
                  AND c.case_status NOT IN ('Settled', 'Dismissed', 'Archived', 'Arbitration Award', 'CFA Issued', 'Closed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Repudiated')
                  AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Completed', 'Rescheduled')
                  AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
                ORDER BY h.hearing_date ASC
                LIMIT 40
            ");
            $stmt->execute(array_merge([$userId], $days));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return $this->attachScreeningParties(is_array($rows) ? $rows : []);
        }

        $stmt = $this->conn->prepare("
            SELECT h.hearing_id, h.hearing_type, h.hearing_date, h.end_time, h.venue, h.status, h.mediation_attempt,
                   h.complainant_attendance, h.respondent_attendance, h.attendance_notes,
                   DAYNAME(h.hearing_date) AS day_of_week,
                   c.case_id, c.case_number, c.case_status,
                   co.complaint_id, co.complaint_title,
                   pg.pangkat_id,
                   pm.position AS my_role,
                   COALESCE((
                       SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                       FROM complaint_parties cp
                       JOIN residents r ON r.resident_id = cp.resident_id
                       WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Complainant'
                   ), '') AS complainant_names,
                   COALESCE((
                       SELECT GROUP_CONCAT(DISTINCT TRIM(CONCAT_WS(' ', r.first_name, r.last_name)) SEPARATOR ', ')
                       FROM complaint_parties cp
                       JOIN residents r ON r.resident_id = cp.resident_id
                       WHERE cp.complaint_id = co.complaint_id AND cp.party_type = 'Respondent'
                   ), '') AS respondent_names
            FROM hearings h
            JOIN cases c ON c.case_id = h.case_id
            JOIN complaints co ON co.complaint_id = c.complaint_id
            LEFT JOIN pangkat_groups pg ON pg.case_id = c.case_id
            LEFT JOIN pangkat_members pm ON pm.pangkat_id = pg.pangkat_id AND pm.member_id = ?
            WHERE ({$dayClause}pm.member_id IS NOT NULL)
              AND c.deleted_at IS NULL
              AND c.case_status NOT IN ('Settled', 'Dismissed', 'Archived', 'Arbitration Award', 'CFA Issued', 'Closed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Repudiated')
              AND h.status NOT IN ('Cancelled', 'Office Cancelled', 'Completed', 'Rescheduled')
              AND COALESCE(h.queue_status, 'Waiting') <> 'Concluded'
            ORDER BY h.hearing_date ASC
            LIMIT 40
        ");
        $stmt->execute(array_merge([$userId], $days));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $this->attachScreeningParties(is_array($rows) ? $rows : []);
    }

    /**
     * Retrieve Digital Case Dossier for a specific case:
     * Details, parties with contact numbers, hearings history, and agreed terms.
     */
    public function getCaseDossier(int $caseId, int $userId): array
    {
        // 1. Case and Complaint details
        $caseStmt = $this->conn->prepare("
            SELECT c.case_id, c.case_number, c.case_type, c.case_status, c.docket_date,
                   co.complaint_id, co.complaint_number, co.complaint_title, co.narrative, co.requested_resolution,
                   co.incident_date, co.incident_location, co.incident_purok,
                   cat.category_name,
                   pg.pangkat_id, pg.formation_date, pg.conciliation_deadline, pg.selection_method,
                   COALESCE(pm_user.position, (
                       SELECT pm_role.position
                       FROM pangkat_members pm_role
                       WHERE pm_role.pangkat_id = pg.pangkat_id AND pm_role.status = 'Active'
                       ORDER BY FIELD(pm_role.position, 'Chairman', 'Secretary', 'Member')
                       LIMIT 1
                   ), 'Member') AS my_role
            FROM cases c
            JOIN complaints co ON co.complaint_id = c.complaint_id
            LEFT JOIN complaint_categories cat ON cat.category_id = co.category_id
            LEFT JOIN pangkat_groups pg ON pg.case_id = c.case_id
            LEFT JOIN pangkat_members pm_user ON pm_user.pangkat_id = pg.pangkat_id AND pm_user.member_id = ?
            WHERE c.case_id = ?
        ");
        $caseStmt->execute([$userId, $caseId]);
        $case = $caseStmt->fetch(PDO::FETCH_ASSOC);

        if (!$case) {
            throw new RuntimeException("Case dossier not found.");
        }

        $complaintId = (int) $case['complaint_id'];
        $pangkatId = (int) ($case['pangkat_id'] ?? 0);

        // 2. Complaint Parties with contact numbers and addresses
        $partiesStmt = $this->conn->prepare("
            SELECT cp.party_id, cp.party_type,
                   r.resident_id, r.first_name, r.middle_name, r.last_name, r.suffix,
                   TRIM(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name, r.suffix)) AS full_name,
                   r.contact_no, r.email, r.purok, r.house_street, r.address, r.gender, r.civil_status,
                   r.preferred_contact
            FROM complaint_parties cp
            JOIN residents r ON r.resident_id = cp.resident_id
            WHERE cp.complaint_id = ?
            ORDER BY FIELD(cp.party_type, 'Complainant', 'Respondent', 'Witness'), cp.party_id ASC
        ");
        $partiesStmt->execute([$complaintId]);
        $parties = $partiesStmt->fetchAll(PDO::FETCH_ASSOC);
        require_once __DIR__ . '/../services/PiiCryptoService.php';
        foreach ($parties as &$partyRow) {
            $partyRow['contact_no'] = PiiCryptoService::decryptField($partyRow['contact_no'] ?? null);
            $partyRow['email'] = PiiCryptoService::decryptField($partyRow['email'] ?? null);
            $partyRow['house_street'] = PiiCryptoService::decryptField($partyRow['house_street'] ?? null);
            $partyRow['address'] = PiiCryptoService::decryptField($partyRow['address'] ?? null);
        }
        unset($partyRow);

        // 3. Hearing history & minutes
        $hearingsStmt = $this->conn->prepare("
            SELECT h.hearing_id, h.hearing_type, h.hearing_date, h.venue, h.status,
                   h.complainant_attendance, h.respondent_attendance, h.attendance_notes,
                   hm.minute_id, hm.session_type, hm.session_outcome, hm.agreements_action_items,
                   hm.settlement_discussion_notes, hm.unresolved_issues, hm.complainant_statement, hm.respondent_statement
            FROM hearings h
            LEFT JOIN hearing_minutes hm ON hm.hearing_id = h.hearing_id
            WHERE h.case_id = ?
            ORDER BY h.hearing_date ASC
        ");
        $hearingsStmt->execute([$caseId]);
        $hearings = $hearingsStmt->fetchAll(PDO::FETCH_ASSOC);

        // 4. Agreed Terms / Settlement (if exists)
        $settlementStmt = $this->conn->prepare("
            SELECT s.settlement_id, s.settlement_date, s.agreement_details, s.compliance_status,
                   s.compliance_due_date, s.total_amount, s.repudiation_status, s.responsible_party
            FROM settlements s
            WHERE s.case_id = ?
            LIMIT 1
        ");
        $settlementStmt->execute([$caseId]);
        $settlement = $settlementStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        // 5. Pangkat Panel Members
        $pangkatMembers = [];
        if ($pangkatId > 0) {
            $pmStmt = $this->conn->prepare("
                SELECT pm.pangkat_member_id, pm.position, pm.status,
                       u.user_id, u.first_name, u.last_name, u.contact_no,
                       TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) AS full_name
                FROM pangkat_members pm
                JOIN users u ON u.user_id = pm.member_id
                WHERE pm.pangkat_id = ?
                ORDER BY FIELD(pm.position, 'Chairman', 'Secretary', 'Member'), pm.pangkat_member_id ASC
            ");
            $pmStmt->execute([$pangkatId]);
            $pangkatMembers = $pmStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($pangkatMembers as &$pmRow) {
                $pmRow['contact_no'] = PiiCryptoService::decryptField($pmRow['contact_no'] ?? null);
            }
            unset($pmRow);
        }

        return [
            'case' => $case,
            'parties' => $parties,
            'hearings' => $hearings,
            'settlement' => $settlement,
            'pangkat_members' => $pangkatMembers
        ];
    }
}
