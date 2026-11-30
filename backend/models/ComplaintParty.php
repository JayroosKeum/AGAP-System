<?php

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../services/PiiCryptoService.php';

class ComplaintParty
{
    private PDO $conn;
    private PiiCryptoService $crypto;

    public function __construct(?PDO $conn = null, ?PiiCryptoService $crypto = null)
    {
        $this->conn = $conn ?? (new Database())->connect();
        $this->crypto = $crypto ?? new PiiCryptoService();
    }

    public function create(int $complaintId, int $residentId, string $partyType): array
    {
        if (!in_array($partyType, ['Complainant', 'Respondent', 'Witness'], true)) {
            return ['success' => false, 'message' => 'Invalid party type.'];
        }

        if (!$this->recordExists('complaints', 'complaint_id', $complaintId)) {
            return ['success' => false, 'message' => 'Complaint not found.'];
        }

        if (!$this->recordExists('residents', 'resident_id', $residentId)) {
            return ['success' => false, 'message' => 'Resident not found.'];
        }

        $duplicate = $this->conn->prepare(
            'SELECT party_id FROM complaint_parties WHERE complaint_id = ? AND resident_id = ? AND party_type = ?'
        );
        $duplicate->execute([$complaintId, $residentId, $partyType]);
        if ($duplicate->fetchColumn()) {
            return ['success' => false, 'message' => 'This resident already has that role in the complaint.'];
        }

        $stmt = $this->conn->prepare(
            'INSERT INTO complaint_parties (complaint_id, resident_id, party_type) VALUES (?, ?, ?)'
        );
        $stmt->execute([$complaintId, $residentId, $partyType]);

        return [
            'success' => true,
            'party_id' => (int) $this->conn->lastInsertId(),
            'message' => 'Complaint party added successfully.'
        ];
    }

    public function getByComplaint(int $complaintId): array
    {
        $stmt = $this->conn->prepare(
            "SELECT cp.*,
                    TRIM(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name, r.suffix)) AS resident_name,
                    r.first_name, r.middle_name, r.last_name, r.suffix AS resident_suffix,
                    r.contact_no AS resident_contact, r.purok, r.address, r.email,
                    r.birth_date AS resident_birth_date, r.gender AS resident_gender,
                    r.civil_status AS resident_civil_status, r.is_tenant,
                    COALESCE(r.residency_verified, 0) AS residency_verified
             FROM complaint_parties cp
             INNER JOIN residents r ON r.resident_id = cp.resident_id
             WHERE cp.complaint_id = ?
             ORDER BY FIELD(cp.party_type, 'Complainant', 'Respondent', 'Witness'), r.last_name, r.first_name"
        );
        $stmt->execute([$complaintId]);
        $rows = PiiCryptoService::decryptPayload($stmt->fetchAll(PDO::FETCH_ASSOC));
        foreach ($rows as &$row) {
            $last = trim((string) ($row['last_name'] ?? ''));
            $parts = array_filter([
                trim((string) ($row['first_name'] ?? '')),
                trim((string) ($row['middle_name'] ?? '')),
                $last !== '-' ? $last : '',
                trim((string) ($row['resident_suffix'] ?? '')),
            ], static fn (string $v): bool => $v !== '');
            if ($parts !== []) {
                $row['resident_name'] = implode(' ', $parts);
            }
        }
        unset($row);
        return $rows;
    }

    public function getById(int $partyId): array|false
    {
        $stmt = $this->conn->prepare('SELECT party_id, complaint_id FROM complaint_parties WHERE party_id = ?');
        $stmt->execute([$partyId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function delete(int $partyId): bool
    {
        $stmt = $this->conn->prepare('DELETE FROM complaint_parties WHERE party_id = ?');
        $stmt->execute([$partyId]);
        return $stmt->rowCount() === 1;
    }

    private function recordExists(string $table, string $column, int $id): bool
    {
        $allowed = [
            'complaints.complaint_id',
            'residents.resident_id'
        ];
        if (!in_array($table . '.' . $column, $allowed, true)) {
            return false;
        }

        $stmt = $this->conn->prepare("SELECT 1 FROM {$table} WHERE {$column} = ?");
        $stmt->execute([$id]);
        return (bool) $stmt->fetchColumn();
    }
}
