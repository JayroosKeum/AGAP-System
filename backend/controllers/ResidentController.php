<?php

require_once __DIR__ . '/../models/Resident.php';
require_once __DIR__ . '/../services/ValidationService.php';

class ResidentController
{
    private $resident;

    public function __construct()
    {
        $this->resident = new Resident();
    }

    public function index()
    {
        return $this->resident->getAll();
    }

    public function page(int $page, int $perPage = 25): array
    {
        return $this->resident->getPage($page, $perPage);
    }

    public function show($id)
    {
        return $this->resident->getById($id);
    }

    public function store($data): array
    {
        $validated = ValidationService::residentData(is_array($data) ? $data : []);
        if (!$validated['success']) return $validated;

        $duplicate = $this->resident->findDuplicate($validated['data']);
        if ($duplicate !== null) {
            $existingName = trim(implode(' ', array_filter([$duplicate['first_name'], $duplicate['middle_name'] ?? '', $duplicate['last_name']])));
            $details = !empty($duplicate['address']) ? " at {$duplicate['address']}" : (!empty($duplicate['purok']) ? " in {$duplicate['purok']}" : '');
            return [
                'success' => false,
                'message' => "A resident profile with a similar name and address already exists for {$existingName}{$details} (Profile #RP-" . str_pad((string)$duplicate['resident_id'], 4, '0', STR_PAD_LEFT) . "). Profiles with similar names are permitted only with different addresses."
            ];
        }

        $savedId = $this->resident->create($validated['data']);
        if (!$savedId) return ['success' => false, 'message' => 'Unable to save the resident profile. Please check the information and try again.'];

        require_once __DIR__ . '/../services/AuditService.php';
        (new AuditService())->log($_SESSION['user_id'] ?? null, 'Created Resident Profile', 'Residents', (int) $savedId);
        return [
            'success' => true,
            'message' => 'Resident profile created successfully.',
            'id' => (int) $savedId
        ];
    }

    public function update($id, $data): array
    {
        $residentId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$residentId) return ['success' => false, 'message' => 'Please select a valid resident profile to update.'];

        $existing = $this->resident->getById((int) $residentId);
        $legacyPuroks = [];
        if (is_array($existing) && trim((string) ($existing['purok'] ?? '')) !== '') {
            $legacyPuroks[] = trim((string) $existing['purok']);
        }

        $validated = ValidationService::residentData(is_array($data) ? $data : [], $legacyPuroks);
        if (!$validated['success']) return $validated;

        $duplicate = $this->resident->findDuplicate($validated['data'], (int) $residentId);
        if ($duplicate !== null) {
            $existingName = trim(implode(' ', array_filter([$duplicate['first_name'], $duplicate['middle_name'] ?? '', $duplicate['last_name']])));
            $details = !empty($duplicate['address']) ? " at {$duplicate['address']}" : (!empty($duplicate['purok']) ? " in {$duplicate['purok']}" : '');
            return [
                'success' => false,
                'message' => "Another resident profile with a similar name and address already exists for {$existingName}{$details} (Profile #RP-" . str_pad((string)$duplicate['resident_id'], 4, '0', STR_PAD_LEFT) . "). Profiles with similar names are permitted only with different addresses."
            ];
        }

        $saved = $this->resident->update((int) $residentId, $validated['data']);
        if (!$saved) return ['success' => false, 'message' => 'Unable to update the resident profile. Please check the information and try again.'];

        require_once __DIR__ . '/../services/AuditService.php';
        (new AuditService())->log($_SESSION['user_id'] ?? null, 'Updated Resident Profile', 'Residents', (int) $residentId);
        return [
            'success' => true,
            'message' => 'Resident profile updated successfully.',
            'id' => (int) $residentId
        ];
    }

    public function destroy($id): array
    {
        $residentId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$residentId) {
            return ['success' => false, 'message' => 'Please select a valid resident profile to delete.'];
        }

        try {
            $deleted = $this->resident->delete((int) $residentId);
            if ($deleted) {
                require_once __DIR__ . '/../services/AuditService.php';
                (new AuditService())->log(
                    $_SESSION['user_id'] ?? null,
                    'Deleted Resident Profile',
                    'Residents',
                    (int) $residentId
                );
                return ['success' => true, 'message' => 'Resident profile deleted successfully.'];
            }
            return ['success' => false, 'message' => 'Unable to delete resident profile. Profile may not exist.'];
        } catch (PDOException $e) {
            if ($e->getCode() == '23000' || strpos($e->getMessage(), '1451') !== false) {
                return [
                    'success' => false,
                    'message' => 'This profile cannot be deleted because it is linked to existing complaint or dispute records.'
                ];
            }
            return ['success' => false, 'message' => 'Database error while deleting resident profile.'];
        }
    }
}
