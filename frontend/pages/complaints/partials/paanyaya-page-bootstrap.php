<?php

declare(strict_types=1);

/**
 * Shared loader for dedicated Stage 0 Paanyaya pages (Letter Editor & Dialogue Minutes).
 *
 * Expects $db (PDO), $complaintId (int), $invitationNumber (int 1|2) to be set by caller.
 * Returns normalized context array for rendering letter preparation and/or dialogue controls.
 */
function agapLoadPaanyayaStageContext(PDO $db, int $complaintId, int $invitationNumber): array
{
    require_once __DIR__ . '/../../../../backend/models/Setting.php';
    require_once __DIR__ . '/../../../../backend/models/Paanyaya.php';
    require_once __DIR__ . '/../../../../backend/services/PaanyayaPreparationService.php';
    require_once __DIR__ . '/../../../../backend/services/PaanyayaServiceDelivery.php';
    require_once __DIR__ . '/../../../../backend/services/PiiCryptoService.php';

    $sysSettings = Setting::all($db);
    $maxPaanyayaSetting = max(1, min(2, (int) ($sysSettings['paanyaya_max_attempts'] ?? Paanyaya::MAX_ATTEMPTS)));

    $rawMedDays = $sysSettings['mediation_day_of_week'] ?? 'Tue';
    $allowedMedDays = [];
    if (is_string($rawMedDays)) {
        $dec = json_decode($rawMedDays, true);
        $allowedMedDays = is_array($dec) ? $dec : array_filter(array_map('trim', explode(',', $rawMedDays)));
    } elseif (is_array($rawMedDays)) {
        $allowedMedDays = $rawMedDays;
    }
    if (empty($allowedMedDays)) {
        $allowedMedDays = ['Tue'];
    }
    $dayNumMap = ['Sun' => 0, 'Mon' => 1, 'Tue' => 2, 'Wed' => 3, 'Thu' => 4, 'Fri' => 5, 'Sat' => 6];
    $allowedMedDayNumbers = array_values(array_unique(array_filter(
        array_map(static fn ($d) => $dayNumMap[$d] ?? null, $allowedMedDays),
        static fn ($n) => $n !== null
    )));
    if (empty($allowedMedDayNumbers)) {
        $allowedMedDayNumbers = [2];
    }

    $preparationService = new PaanyayaPreparationService($db);
    $delivery = new PaanyayaServiceDelivery($db);
    $minutesModel = new Paanyaya($db);

    $preparation = $preparationService->intake($complaintId, $invitationNumber);
    $otherInvitation = $maxPaanyayaSetting >= 2 ? $preparationService->intake($complaintId, $invitationNumber === 1 ? 2 : 1) : null;

    $cStmt = $db->prepare(
        'SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title,
                c.status, c.narrative, c.case_type, c.review_notes, c.other_category_specification,
                cat.category_name, cs.case_id, cs.case_status
         FROM complaints c
         LEFT JOIN complaint_categories cat ON cat.category_id = c.category_id
         LEFT JOIN cases cs ON cs.complaint_id = c.complaint_id
         WHERE c.complaint_id = ? AND c.deleted_at IS NULL
         LIMIT 1'
    );
    $cStmt->execute([$complaintId]);
    $rawComplaint = $cStmt->fetch(PDO::FETCH_ASSOC);
    $complaint = $rawComplaint ? PiiCryptoService::decryptPayload($rawComplaint) : null;

    $preparationParties = [];
    $paanyayaServers = [];
    $paanyayaServiceHistory = [];
    $latestService = null;
    $paanyayaMinutes = null;
    $paanyayaServiceUnavailable = false;

    if ($preparation) {
        try {
            $preparationParties = !empty($preparation['ready_at']) && !empty($preparation['verified_parties'])
                ? json_decode((string) $preparation['verified_parties'], true, 512, JSON_THROW_ON_ERROR)
                : $preparationService->parties($complaintId);
            if (!empty($preparation['eligible'])) {
                $paanyayaServers = $delivery->servers();
            }
            if (!empty($preparation['prepared_at'])) {
                $paanyayaServiceHistory = $delivery->history($complaintId, $invitationNumber);
                $latestService = PaanyayaServiceDelivery::latestAttempt($db, $complaintId, $invitationNumber);
                if (($latestService['outcome'] ?? null) === 'Delivered') {
                    $paanyayaMinutes = $minutesModel->getStageMinutes($complaintId, 'Paanyaya ' . $invitationNumber);
                }
            }
        } catch (Throwable $e) {
            error_log('Paanyaya stage context warning: ' . $e->getMessage());
            $paanyayaServiceUnavailable = true;
        }
    }

    $compNames = [];
    $respNames = [];
    $compAddrItems = [];
    $respAddrItems = [];
    foreach ($preparationParties as $pt) {
        $nm = trim((string) ($pt['full_name'] ?? ''));
        $addr = trim((string) ($pt['address'] ?? ''));
        $isResp = strcasecmp((string) ($pt['party_type'] ?? ''), 'Respondent') === 0;
        if ($nm !== '') {
            if ($isResp) $respNames[] = $nm; else $compNames[] = $nm;
        }
        if ($addr !== '') {
            if ($isResp) $respAddrItems[] = $addr; else $compAddrItems[] = $addr;
        }
    }

    return [
        'sysSettings' => $sysSettings,
        'maxPaanyayaSetting' => $maxPaanyayaSetting,
        'allowedMedDays' => $allowedMedDays,
        'allowedMedDayNumbers' => $allowedMedDayNumbers,
        'medHoursStart' => (string) ($sysSettings['mediation_hours_start'] ?? '13:00'),
        'medHoursEnd' => (string) ($sysSettings['mediation_hours_end'] ?? '16:30'),
        'complaint' => $complaint,
        'preparation' => $preparation,
        'otherInvitation' => $otherInvitation,
        'preparationParties' => $preparationParties,
        'paanyayaServers' => $paanyayaServers,
        'paanyayaServiceHistory' => $paanyayaServiceHistory,
        'latestService' => $latestService,
        'serviceOutcome' => $latestService['outcome'] ?? null,
        'paanyayaMinutes' => $paanyayaMinutes,
        'paanyayaServiceUnavailable' => $paanyayaServiceUnavailable,
        'compDisplay' => $compNames ? implode(', ', $compNames) : 'May Sumbong (Complainant)',
        'respDisplay' => $respNames ? implode(', ', $respNames) : 'Ipinagsusumbong (Respondent)',
        'compNamesList' => $compNames,
        'respNamesList' => $respNames,
        'compAddrDisplay' => $compAddrItems ? implode(', ', array_unique($compAddrItems)) : 'Barangay Tumana, Marikina City',
        'respAddrDisplay' => $respAddrItems ? implode(', ', array_unique($respAddrItems)) : 'Barangay Tumana, Marikina City',
    ];
}
