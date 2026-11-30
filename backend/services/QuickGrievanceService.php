<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/AuditService.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/PiiCryptoService.php';

/** Authenticated resident quick-intake workflow. Drafts always remain outside staff queues. */
final class QuickGrievanceService
{
    private PDO $db;
    private PiiCryptoService $crypto;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? (new Database())->connect();
        $this->crypto = new PiiCryptoService();
    }

    /** @return array<string,mixed>|null */
    public function findOwned(int $complaintId, int $userId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT c.*, r.first_name AS respondent_first_name, r.last_name AS respondent_last_name,
                    r.contact_no AS respondent_contact_no, r.address AS respondent_address
             FROM complaints c
             LEFT JOIN complaint_parties cp ON cp.complaint_id = c.complaint_id AND cp.party_type = 'Respondent'
             LEFT JOIN residents r ON r.resident_id = cp.resident_id
             WHERE c.complaint_id = ? AND c.submitted_by = ? AND c.deleted_at IS NULL
               AND (c.is_draft = 1 OR c.assigned_queue = 'RESIDENT_DRAFT')
             LIMIT 1"
        );
        $stmt->execute([$complaintId, $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? PiiCryptoService::decryptPayload($row) : null;
    }

    /** @return array<string,mixed> */
    public function residentContext(int $userId): array
    {
        $stmt = $this->db->prepare(
            "SELECT r.*, u.username
             FROM resident_user_profiles rup
             JOIN residents r ON r.resident_id = rup.resident_id
             JOIN users u ON u.user_id = rup.user_id
             WHERE rup.user_id = ? LIMIT 1"
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new DomainException('Your resident account is not linked to a resident profile. Please contact the barangay office.');
        }
        return PiiCryptoService::decryptPayload($row);
    }

    /** @return array{success:bool,message:string,complaint_id?:int,reference?:string,is_draft?:bool,errors?:array<string,string>} */
    public function save(int $userId, array $input): array
    {
        $action = strtolower(trim((string) ($input['action'] ?? 'draft')));
        if (!in_array($action, ['draft', 'submit'], true)) {
            return ['success' => false, 'message' => 'Choose Save Draft or Submit for Preliminary BPSO Review.'];
        }

        try {
            $profile = $this->residentContext($userId);
        } catch (DomainException $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        } catch (Throwable $e) {
            error_log('Quick grievance resident context failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Your resident profile could not be loaded. Please return to your dashboard and try again.'];
        }
        $complaintId = filter_var($input['complaint_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $fields = $this->normalize($input);
        $errors = $this->validate($fields, $profile, $action === 'submit');
        if ($errors !== []) {
            return ['success' => false, 'message' => $action === 'submit'
                ? 'Complete the highlighted information before sending this grievance to BPSO.'
                : 'Add the respondent name and a short incident summary before saving.', 'errors' => $errors];
        }

        $this->db->beginTransaction();
        try {
            $owned = null;
            if ($complaintId > 0) {
                $lock = $this->db->prepare("SELECT complaint_id, is_draft, assigned_queue FROM complaints WHERE complaint_id = ? AND submitted_by = ? AND deleted_at IS NULL FOR UPDATE");
                $lock->execute([$complaintId, $userId]);
                $owned = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$owned || (empty($owned['is_draft']) && ($owned['assigned_queue'] ?? '') !== 'RESIDENT_DRAFT')) {
                    throw new DomainException('This quick grievance can no longer be edited.');
                }
            }

            $categoryId = (int) $this->db->query("SELECT category_id FROM complaint_categories WHERE is_active = 1 ORDER BY (category_name LIKE 'Others%' OR category_name LIKE 'Iba pa%') DESC, category_id LIMIT 1")->fetchColumn();
            if ($categoryId <= 0) {
                throw new RuntimeException('No active complaint category is available.');
            }

            $isDraft = $action === 'draft' ? 1 : 0;
            $status = $isDraft ? 'Filed' : 'Submitted';
            $queue = $isDraft ? 'RESIDENT_DRAFT' : 'BPSO_VALIDATION';
            $title = mb_substr(trim($fields['narrative']), 0, 120);
            if (mb_strlen($fields['narrative']) > 120) $title .= '…';

            if ($complaintId === 0) {
                $insert = $this->db->prepare(
                    "INSERT INTO complaints
                        (category_id, case_type, complaint_title, incident_date, incident_time, is_time_unknown,
                         incident_location, incident_street, incident_barangay, incident_city, narrative,
                         intake_source, concern_type, identity_submission_mode, bpso_status, submitted_by,
                         screening_decision, status, is_draft, assigned_queue, privacy_notice_acknowledged,
                         privacy_notice_version, privacy_consented_at)
                     VALUES (?, 'Civil', ?, ?, ?, ?, ?, ?, 'Tumana', 'Marikina City', ?,
                             'Online', 'Grievance', 'Registered', 'Pending BPSO Review', ?,
                             'Pending', ?, ?, ?, ?, ?, ?)"
                );
                $insert->execute([
                    $categoryId, $title, $fields['incident_date'], $fields['incident_time'], $fields['is_time_unknown'],
                    $fields['incident_location'], $fields['incident_location'], $fields['narrative'], $userId,
                    $status, $isDraft, $queue, $fields['privacy_ack'], $fields['privacy_ack'] ? 'resident-portal-v1' : null,
                    $fields['privacy_ack'] ? date('Y-m-d H:i:s') : null,
                ]);
                $complaintId = (int) $this->db->lastInsertId();
                $reference = sprintf('QGR-%s-%05d', date('Y'), $complaintId);
                $this->db->prepare('UPDATE complaints SET intake_reference = ? WHERE complaint_id = ?')->execute([$reference, $complaintId]);
                $this->insertParties($complaintId, (int) $profile['resident_id'], $fields);
            } else {
                $update = $this->db->prepare(
                    "UPDATE complaints SET category_id = ?, complaint_title = ?, incident_date = ?, incident_time = ?,
                        is_time_unknown = ?, incident_location = ?, incident_street = ?, narrative = ?, status = ?,
                        is_draft = ?, assigned_queue = ?, privacy_notice_acknowledged = ?,
                        privacy_notice_version = ?, privacy_consented_at = ? WHERE complaint_id = ?"
                );
                $update->execute([
                    $categoryId, $title, $fields['incident_date'], $fields['incident_time'], $fields['is_time_unknown'],
                    $fields['incident_location'], $fields['incident_location'], $fields['narrative'], $status,
                    $isDraft, $queue, $fields['privacy_ack'], $fields['privacy_ack'] ? 'resident-portal-v1' : null,
                    $fields['privacy_ack'] ? date('Y-m-d H:i:s') : null, $complaintId,
                ]);
                $this->updateRespondent($complaintId, $fields);
                $refStmt = $this->db->prepare('SELECT intake_reference FROM complaints WHERE complaint_id = ?');
                $refStmt->execute([$complaintId]);
                $reference = (string) $refStmt->fetchColumn();
            }

            (new AuditService($this->db))->logStrict($userId, $isDraft ? 'Saved Quick Grievance Draft' : 'Submitted Quick Grievance', 'Complaints', $complaintId, [
                'after' => ['is_draft' => $isDraft, 'assigned_queue' => $queue, 'intake_reference' => $reference],
            ]);
            $this->db->commit();

            if (!$isDraft) {
                try {
                    (new NotificationService($this->db))->notifyRoles(
                        ['BPSO', 'Administrator'], 'New quick grievance for BPSO review',
                        $reference . ' was completed by a resident and is ready for preliminary review.', $userId,
                        'info', '../../frontend/pages/dashboard/bpso-dashboard.php'
                    );
                } catch (Throwable $notificationError) {
                    // The complaint is already committed. A notification outage must
                    // never report the save as failed or invite a duplicate retry.
                    error_log('Quick grievance notification failed: ' . $notificationError->getMessage());
                }
            }

            return ['success' => true, 'message' => $isDraft
                ? 'Draft saved. You can continue it from your dashboard.'
                : 'Your grievance was sent for preliminary BPSO review.',
                'complaint_id' => $complaintId, 'reference' => $reference, 'is_draft' => (bool) $isDraft];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($e instanceof DomainException) return ['success' => false, 'message' => $e->getMessage()];
            error_log('Quick grievance save failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'The quick grievance could not be saved. Please try again.'];
        }
    }

    /** @return array<string,mixed> */
    private function normalize(array $input): array
    {
        $unknown = !empty($input['incident_time_unknown']);
        return [
            'respondent_first_name' => trim((string) ($input['respondent_first_name'] ?? '')),
            'respondent_last_name' => trim((string) ($input['respondent_last_name'] ?? '')),
            'respondent_contact_no' => trim((string) ($input['respondent_contact_no'] ?? '')),
            'respondent_address' => trim((string) ($input['respondent_address'] ?? '')),
            'incident_location' => trim((string) ($input['incident_location'] ?? '')),
            'incident_date' => trim((string) ($input['incident_date'] ?? '')) ?: null,
            'incident_time' => $unknown ? null : (trim((string) ($input['incident_time'] ?? '')) ?: null),
            'is_time_unknown' => $unknown ? 1 : 0,
            'narrative' => trim((string) ($input['narrative'] ?? '')),
            'privacy_ack' => !empty($input['privacy_ack']) ? 1 : 0,
        ];
    }

    /** @return array<string,string> */
    private function validate(array $f, array $profile, bool $complete): array
    {
        $errors = [];
        if (mb_strlen($f['respondent_first_name']) < 1) $errors['respondent_first_name'] = 'Enter the respondent’s first name.';
        if (mb_strlen($f['respondent_last_name']) < 1) $errors['respondent_last_name'] = 'Enter the respondent’s last name.';
        if (mb_strlen($f['narrative']) < 10) $errors['narrative'] = 'Describe what happened in at least 10 characters.';
        if (mb_strlen($f['narrative']) > 10000) $errors['narrative'] = 'Keep the incident summary within 10,000 characters.';
        if (!$complete) return $errors;
        if (empty($profile['residency_verified'])) $errors['profile'] = 'Your Barangay Tumana residency must be verified before BPSO submission.';
        foreach (['first_name', 'last_name', 'contact_no', 'address'] as $key) {
            if (trim((string) ($profile[$key] ?? '')) === '') $errors['profile'] = 'Complete your verified name, contact number, and Tumana address first.';
        }
        if ($f['respondent_address'] === '') $errors['respondent_address'] = 'Enter the respondent’s address.';
        if ($f['incident_location'] === '') $errors['incident_location'] = 'Enter the incident location.';
        if ($f['incident_date'] === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['incident_date'])
            || strtotime($f['incident_date']) === false || $f['incident_date'] > date('Y-m-d')) {
            $errors['incident_date'] = 'Enter a valid incident date that is not in the future.';
        }
        if (!$f['is_time_unknown'] && $f['incident_time'] === null) $errors['incident_time'] = 'Enter the incident time or mark it unknown.';
        if (!$f['privacy_ack']) $errors['privacy_ack'] = 'Confirm the privacy notice before submitting.';
        return $errors;
    }

    private function insertParties(int $complaintId, int $complainantResidentId, array $f): void
    {
        $this->db->prepare("INSERT INTO complaint_parties (complaint_id, resident_id, party_type, residency_verified) VALUES (?, ?, 'Complainant', 1)")
            ->execute([$complaintId, $complainantResidentId]);
        $insert = $this->db->prepare("INSERT INTO residents (first_name, last_name, contact_no, contact_no_hash, contact_last4_hash, address, house_street, barangay, city_municipality, residency_verified) VALUES (?, ?, ?, ?, ?, ?, ?, 'Tumana', 'Marikina City', 0)");
        $insert->execute([
            $this->crypto->encryptName($f['respondent_first_name']), $this->crypto->encryptName($f['respondent_last_name']),
            $this->crypto->encrypt($f['respondent_contact_no'] ?: null), $this->crypto->contactBlindIndex($f['respondent_contact_no'] ?: null),
            $this->crypto->contactLast4BlindIndex($f['respondent_contact_no'] ?: null),
            $this->crypto->encrypt($f['respondent_address'] ?: null), $this->crypto->encrypt($f['respondent_address'] ?: null),
        ]);
        $respondentId = (int) $this->db->lastInsertId();
        $this->db->prepare("INSERT INTO complaint_parties (complaint_id, resident_id, party_type, residency_verified, address_requires_verification) VALUES (?, ?, 'Respondent', 0, 1)")
            ->execute([$complaintId, $respondentId]);
    }

    private function updateRespondent(int $complaintId, array $f): void
    {
        $stmt = $this->db->prepare("SELECT resident_id FROM complaint_parties WHERE complaint_id = ? AND party_type = 'Respondent' LIMIT 1");
        $stmt->execute([$complaintId]);
        $residentId = (int) $stmt->fetchColumn();
        if ($residentId <= 0) throw new RuntimeException('Quick grievance respondent link is missing.');
        $this->db->prepare("UPDATE residents SET first_name = ?, last_name = ?, contact_no = ?, contact_no_hash = ?, contact_last4_hash = ?, address = ?, house_street = ? WHERE resident_id = ?")
            ->execute([
                $this->crypto->encryptName($f['respondent_first_name']), $this->crypto->encryptName($f['respondent_last_name']),
                $this->crypto->encrypt($f['respondent_contact_no'] ?: null), $this->crypto->contactBlindIndex($f['respondent_contact_no'] ?: null),
                $this->crypto->contactLast4BlindIndex($f['respondent_contact_no'] ?: null),
                $this->crypto->encrypt($f['respondent_address'] ?: null), $this->crypto->encrypt($f['respondent_address'] ?: null), $residentId,
            ]);
    }
}
