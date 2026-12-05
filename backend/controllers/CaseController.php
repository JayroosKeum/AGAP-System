<?php

require_once __DIR__ . '/../models/CaseModel.php';
require_once __DIR__ . '/../services/AuditService.php';
require_once __DIR__ . '/../middleware/rbac.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

class CaseController
{
    private $case;
    private $audit;
    private PDO $conn;

    public function __construct()
    {
        $this->conn = (new Database())->connect();
        $this->case = new CaseModel($this->conn);
        $this->audit = new AuditService($this->conn);
    }

    public function index()
    {
        $rows = $this->case->getAll();
        if (isset($_SESSION['user_id'], $_SESSION['role_id'])) {
            $uid = agapSessionUserId();
            $roleName = agapGetRoleName($this->conn);
            $rows = array_values(array_filter(
                $rows,
                fn (array $row): bool => agapCanAccessCase($this->conn, (int) $row['case_id'], $uid, $roleName, 'read')
            ));
        }
        return $rows;
    }

    public function page(int $page): array
    {
        $result = $this->case->getPage($page, 25);
        if (isset($_SESSION['user_id'], $_SESSION['role_id']) && isset($result['cases']) && is_array($result['cases'])) {
            $uid = agapSessionUserId();
            $roleName = agapGetRoleName($this->conn);
            $result['cases'] = array_values(array_filter(
                $result['cases'],
                fn (array $row): bool => agapCanAccessCase($this->conn, (int) $row['case_id'], $uid, $roleName, 'read')
            ));
        }
        return $result;
    }

    public function show($id)
    {
        $caseId = (int) $id;
        if ($caseId <= 0) {
            return false;
        }
        if (isset($_SESSION['user_id'], $_SESSION['role_id'])) {
            if (!agapCanAccessCase($this->conn, $caseId, agapSessionUserId(), agapGetRoleName($this->conn), 'read')) {
                return false;
            }
        }
        return $this->case->getById($caseId);
    }

    public function workspace(int $id): array
    {
        if (isset($_SESSION['user_id'], $_SESSION['role_id'])) {
            if (!agapCanAccessCase($this->conn, $id, agapSessionUserId(), agapGetRoleName($this->conn), 'read')) {
                return ['success' => false, 'message' => 'Unauthorized to access this case.'];
            }
        }
        $workspace = $this->case->getWorkspace($id);
        return $workspace ? ['success' => true, 'data' => $workspace] : ['success' => false, 'message' => 'Case not found.'];
    }

    public function getDocketingError($complaintId)
    {
        return $this->case->getDocketingError($complaintId);
    }

    public function store($data)
    {
        $result = $this->case->create($data);

        if ($result) {
            $this->audit->log(
                $_SESSION['user_id'],
                'Created Case',
                'Cases'
            );
        }

        return $result;
    }

    public function update($id, $data)
    {
        $result = $this->case->update($id, $data);

        if (is_array($result) && !empty($result['success'])) {
            $this->audit->log(
                $_SESSION['user_id'],
                isset($data['head_id'], $data['secretary_id'], $data['member_id'])
                    ? 'Updated Case and Lupon Team'
                    : 'Updated Case',
                'Cases',
                $id
            );
        }

        return $result;
    }

    public function archive($id)
    {
        $caseId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$caseId) {
            return false;
        }
        $actorId = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : 0;
        try {
            $this->conn->beginTransaction();
            $beforeStmt = $this->conn->prepare(
                'SELECT case_id, case_number, case_status, archived_date, deleted_at FROM cases WHERE case_id = ? FOR UPDATE'
            );
            $beforeStmt->execute([$caseId]);
            $before = $beforeStmt->fetch(PDO::FETCH_ASSOC);
            if (!$before || !$this->case->archive($caseId)) {
                throw new RuntimeException('Unable to archive case.');
            }

            $actorStmt = $this->conn->prepare(
                "SELECT user_id, username, TRIM(CONCAT_WS(' ', first_name, last_name)) AS staff_name FROM users WHERE user_id = ?"
            );
            $actorStmt->execute([$actorId]);
            $actor = $actorStmt->fetch(PDO::FETCH_ASSOC) ?: ['user_id' => $actorId, 'username' => null, 'staff_name' => null];
            $this->audit->logStrict($actorId > 0 ? $actorId : null, 'Archived Case', 'Cases', (int) $caseId, [
                'before' => $before,
                'after' => [
                    'case_id' => (int) $caseId,
                    'case_status' => 'Archived',
                    'archived_date' => date('Y-m-d'),
                    'archived_by_user_id' => $actorId > 0 ? $actorId : null,
                    'archived_by_staff_name' => $actor['staff_name'] ?? null,
                    'archived_by_username' => $actor['username'] ?? null,
                ],
            ]);
            $this->conn->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            error_log('Case archive transaction failed: ' . $e->getMessage());
            return false;
        }
    }
}
