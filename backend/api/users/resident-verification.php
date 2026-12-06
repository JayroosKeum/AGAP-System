<?php

session_start();

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../middleware/rbac.php';
require_once __DIR__ . '/../../services/AuditService.php';
require_once __DIR__ . '/../../services/NotificationService.php';
require_once __DIR__ . '/../../services/PiiCryptoService.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$db = (new Database())->connect();
agapRequireApiRoles(['Super Administrator', 'Administrator', 'Secretary', 'Barangay Secretary', 'BPSO'], $db);
$actorUserId = agapSessionUserId();

function findMatchedResidentForUser(PDO $db, array $user): ?array
{
    $stmt = $db->prepare(
        'SELECT r.resident_id, r.email, r.contact_no, r.purok, r.address, r.residency_verified
         FROM resident_user_profiles p JOIN residents r ON r.resident_id = p.resident_id
         WHERE p.user_id = ?'
    );
    $stmt->execute([(int) $user['user_id']]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    try {
        $uStmt = $db->query("
            SELECT u.user_id, u.first_name, u.middle_name, u.last_name, u.username,
                   u.email, u.contact_no, u.status, u.created_at
            FROM users u
            INNER JOIN roles r ON r.role_id = u.role_id
            WHERE r.role_name = 'Resident'
            ORDER BY u.created_at DESC, u.user_id DESC
        ");
        $users = $uStmt ? $uStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $items = [];
        $summary = ['total' => 0, 'verified' => 0, 'pending' => 0, 'incomplete' => 0];

        foreach ($users as $u) {
            $res = findMatchedResidentForUser($db, $u);
            $email = trim((string) (PiiCryptoService::decryptField($res['email'] ?? null) ?: ($u['email'] ?? '')));
            $contactNo = trim((string) (PiiCryptoService::decryptField($res['contact_no'] ?? null) ?: PiiCryptoService::decryptField($u['contact_no'] ?? null) ?: ''));
            $purok = trim((string) ($res['purok'] ?? ''));
            $address = trim((string) (PiiCryptoService::decryptField($res['address'] ?? null) ?: ''));
            $verified = !empty($res['residency_verified']) ? 1 : 0;
            $hasContact = ($contactNo !== '');
            $hasAddress = ($address !== '' || $purok !== '');
            $profileComplete = ($email !== '' && $hasContact && $hasAddress);

            $summary['total']++;
            if ($verified === 1) {
                $summary['verified']++;
            } else {
                $summary['pending']++;
            }
            if (!$profileComplete) {
                $summary['incomplete']++;
            }

            $items[] = [
                'user_id' => (int) $u['user_id'],
                'resident_id' => $res ? (int) $res['resident_id'] : null,
                'full_name' => trim(implode(' ', array_filter([
                    $u['first_name'] ?? '',
                    $u['middle_name'] ?? '',
                    $u['last_name'] ?? '',
                ]))),
                'username' => (string) ($u['username'] ?? ''),
                'email' => $email,
                'contact_no' => $contactNo,
                'purok' => $purok,
                'address' => $address,
                'residency_verified' => $verified,
                'has_contact' => $hasContact,
                'has_address' => $hasAddress,
                'profile_complete' => $profileComplete,
                'status' => (string) ($u['status'] ?? 'Active'),
                'created_at' => (string) ($u['created_at'] ?? ''),
            ];
        }

        echo json_encode(['success' => true, 'summary' => $summary, 'residents' => $items]);
        exit;
    } catch (Throwable $e) {
        error_log('resident-verification GET error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to load resident verification list right now.']);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = file_get_contents('php://input');
    $payload = json_decode((string) $raw, true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }

    $targetUserId = filter_var($payload['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $action = strtolower(trim((string) ($payload['action'] ?? '')));
    $verified = in_array($payload['verified'] ?? null, [1, '1', true, 'true'], true) || $action === 'verify' ? 1 : 0;
    if ($action === 'reject' || $action === 'pending') {
        $verified = 0;
    }
    $inputPurok = trim((string) ($payload['purok'] ?? ''));
    $inputAddress = trim((string) ($payload['address'] ?? ''));
    $notes = trim((string) ($payload['notes'] ?? ''));

    if (!$targetUserId) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'A valid resident account is required.']);
        exit;
    }

    try {
        $uStmt = $db->prepare("
            SELECT u.user_id, u.first_name, u.middle_name, u.last_name, u.email, u.contact_no
            FROM users u
            INNER JOIN roles r ON r.role_id = u.role_id
            WHERE u.user_id = ? AND r.role_name = 'Resident'
            LIMIT 1
        ");
        $uStmt->execute([$targetUserId]);
        $userRow = $uStmt->fetch(PDO::FETCH_ASSOC);
        if (!$userRow) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Resident account was not found.']);
            exit;
        }

        $res = findMatchedResidentForUser($db, $userRow);
        if (!$res) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'This account has no linked resident profile.']);
            exit;
        }

        $email = trim((string) (PiiCryptoService::decryptField($res['email'] ?? null) ?: ($userRow['email'] ?? '')));
        $contactNo = trim((string) (PiiCryptoService::decryptField($res['contact_no'] ?? null) ?: PiiCryptoService::decryptField($userRow['contact_no'] ?? null) ?: ''));
        $existingPurok = trim((string) ($res['purok'] ?? ''));
        $existingAddress = trim((string) (PiiCryptoService::decryptField($res['address'] ?? null) ?: ''));

        $effectivePurok = $inputPurok !== '' ? $inputPurok : $existingPurok;
        $effectiveAddress = $inputAddress !== '' ? $inputAddress : $existingAddress;

        if ($verified === 1 && ($email === '' || $contactNo === '' || ($effectiveAddress === '' && $effectivePurok === ''))) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'message' => 'Provide the resident’s Barangay Tumana Purok/Block or street address before verifying.',
            ]);
            exit;
        }

        $residentId = (int) $res['resident_id'];
        $crypto = new PiiCryptoService();
        $encryptedAddr = $effectiveAddress !== '' ? $crypto->encrypt($effectiveAddress) : null;
        $upd = $db->prepare('UPDATE residents SET residency_verified = ?, purok = ?, address = ?, updated_at = CURRENT_TIMESTAMP WHERE resident_id = ?');
        $upd->execute([
            $verified,
            $effectivePurok !== '' ? $effectivePurok : null,
            $encryptedAddr,
            $residentId,
        ]);

        $actionLabel = $verified === 1
            ? 'Verified Resident Account Residency'
            : ($action === 'reject' ? 'Rejected / Requested Re-submission for Resident Verification' : 'Revoked Resident Account Residency Verification');
        (new AuditService($db))->log($actorUserId, $actionLabel, 'Residents', $residentId, [
            'after' => [
                'verified' => $verified,
                'action' => $action !== '' ? $action : ($verified === 1 ? 'verify' : 'pending'),
                'purok' => $effectivePurok,
                'notes' => $notes,
            ],
        ]);

        try {
            if ($verified === 1) {
                (new NotificationService())->notifyUser(
                    (int) $targetUserId,
                    'Resident Account Verified',
                    'Barangay Tumana BPSO officials have verified your resident profile and address. You may now submit complaints online.',
                    $actorUserId,
                    'success',
                    '../resident/dashboard.php'
                );
            } elseif ($action === 'reject') {
                (new NotificationService())->notifyUser(
                    (int) $targetUserId,
                    'Resident Verification Needs Attention',
                    $notes !== ''
                        ? ('BPSO verification update: ' . $notes)
                        : 'Your resident verification requires attention. Please visit the Barangay Tumana BPSO Desk with a valid ID and proof of residency.',
                    $actorUserId,
                    'warning',
                    '../resident/dashboard.php'
                );
            }
        } catch (Throwable $ne) {
            error_log('Resident verification notification warning: ' . $ne->getMessage());
        }

        echo json_encode([
            'success' => true,
            'verified' => $verified,
            'resident_id' => $residentId,
            'message' => $verified === 1
                ? 'Resident account verified successfully.'
                : ($action === 'reject'
                    ? 'Resident verification rejected / re-submission requested.'
                    : 'Resident verification status reverted to Pending Verification.'),
        ]);
        exit;
    } catch (Throwable $e) {
        error_log('resident-verification POST error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Unable to update verification status right now.']);
        exit;
    }
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
