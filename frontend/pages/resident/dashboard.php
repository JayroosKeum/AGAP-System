<?php
declare(strict_types=1);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
setcookie('agap_portal', 'resident', ['expires' => time() + 86400, 'path' => '/', 'samesite' => 'Lax']);

session_start();
if (!isset($_SESSION['user_id']) || ($_SESSION['role_name'] ?? '') !== 'Resident') {
    header('Location: login.php?error=login_required', true, 303);
    exit;
}

require_once '../../../backend/config/database.php';
require_once '../../../backend/services/CsrfService.php';
require_once '../../../backend/services/PiiCryptoService.php';
require_once '../../../backend/services/ResidentAntiSpamService.php';
require_once '../../../backend/services/BlockOptions.php';

$userId = (int) $_SESSION['user_id'];
$residentDashboardFlashes = [];
foreach (['complaint_flash', 'resident_flash', 'flash'] as $flashKey) {
    if (!empty($_SESSION[$flashKey]) && is_array($_SESSION[$flashKey]) && !empty($_SESSION[$flashKey]['message'])) {
        $residentDashboardFlashes[] = [
            'message' => (string) $_SESSION[$flashKey]['message'],
            'type' => (string) ($_SESSION[$flashKey]['type'] ?? 'success'),
            'title' => isset($_SESSION[$flashKey]['title']) ? (string) $_SESSION[$flashKey]['title'] : null,
        ];
    }
    unset($_SESSION[$flashKey]);
}

$db = (new Database())->connect();
$dashboardUnavailable = false;
$profile = [];
$complaints = [];
$residentFilingStatus = ['allowed' => true, 'code' => 'OK', 'reason' => '', 'strikes' => 0, 'max_strikes' => 3, 'cooldown_remaining_sec' => 0];
$initialSearchQuery = trim((string) ($_GET['q'] ?? ''));

try {
    $profileStatement = $db->prepare(
        "SELECT u.username,
                r.resident_id, r.first_name, r.middle_name, r.last_name, r.contact_no, r.email, r.purok, r.address,
                COALESCE(r.residency_verified, 0) AS residency_verified,
                COALESCE(NULLIF(TRIM(CONCAT_WS(' ', r.first_name, r.middle_name, r.last_name)), ''),
                         NULLIF(TRIM(CONCAT_WS(' ', u.first_name, u.last_name)), ''), u.username) AS display_name
         FROM users u
         LEFT JOIN resident_user_profiles rup ON rup.user_id = u.user_id
         LEFT JOIN residents r ON r.resident_id = rup.resident_id
         WHERE u.user_id = ? LIMIT 1"
    );
    $profileStatement->execute([$userId]);
    $rawProfile = $profileStatement->fetch(PDO::FETCH_ASSOC) ?: [];
    $profile = $rawProfile ? PiiCryptoService::decryptPayload($rawProfile) : [];

    $complaintsStatement = $db->prepare(
        'SELECT c.complaint_id, c.intake_reference, c.complaint_number, c.complaint_title, LEFT(COALESCE(c.narrative, ""), 280) AS narrative_excerpt,
                c.status, c.bpso_status, c.bpso_blotter_no, c.bpso_rejection_reason,
                c.screening_decision, c.created_at, c.updated_at, cc.category_name, cc.tagalog_name,
                EXISTS (SELECT 1 FROM complaint_information_requests ir
                    WHERE ir.complaint_id = c.complaint_id AND ir.responded_at IS NULL) AS awaiting_reply
         FROM complaints c
         LEFT JOIN complaint_categories cc ON cc.category_id = c.category_id
         WHERE c.submitted_by = ? AND c.is_draft = 0 AND c.deleted_at IS NULL
         ORDER BY c.updated_at DESC, c.created_at DESC'
    );
    $complaintsStatement->execute([$userId]);
    $complaints = $complaintsStatement->fetchAll(PDO::FETCH_ASSOC);
    if ($complaints) {
        $cIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['complaint_id'] ?? 0), $complaints))));
        if ($cIds) {
            $ph = implode(',', array_fill(0, count($cIds), '?'));
            $pStmt = $db->prepare(
                "SELECT cp.complaint_id, cp.party_type, r.first_name, r.middle_name, r.last_name, r.suffix
                 FROM complaint_parties cp
                 INNER JOIN residents r ON r.resident_id = cp.resident_id
                 WHERE cp.complaint_id IN ({$ph}) AND cp.party_type IN ('Complainant', 'Respondent')
                 ORDER BY FIELD(cp.party_type, 'Complainant', 'Respondent'), cp.party_id ASC"
            );
            $pStmt->execute($cIds);
            $partyRows = PiiCryptoService::decryptPayload($pStmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
            $partyMap = [];
            foreach ($partyRows as $pr) {
                $cid = (int) ($pr['complaint_id'] ?? 0);
                $ln = trim((string) ($pr['last_name'] ?? ''));
                $nm = trim(implode(' ', array_filter([
                    trim((string) ($pr['first_name'] ?? '')),
                    trim((string) ($pr['middle_name'] ?? '')),
                    $ln !== '-' ? $ln : '',
                    trim((string) ($pr['suffix'] ?? '')),
                ])));
                if ($nm === '') continue;
                $ptype = strcasecmp((string) ($pr['party_type'] ?? ''), 'Complainant') === 0 ? 'complainants' : 'respondents';
                $partyMap[$cid][$ptype][] = $nm;
            }
            foreach ($complaints as &$cRow) {
                $cid = (int) ($cRow['complaint_id'] ?? 0);
                $cRow['complainant_names'] = !empty($partyMap[$cid]['complainants']) ? implode(', ', array_unique($partyMap[$cid]['complainants'])) : '';
                $cRow['respondent_names'] = !empty($partyMap[$cid]['respondents']) ? implode(', ', array_unique($partyMap[$cid]['respondents'])) : '';
            }
            unset($cRow);
        }
    }
    $residentFilingStatus = (new ResidentAntiSpamService($db))->checkUserFilingEligibility($userId);
} catch (PDOException $exception) {
    error_log('Resident dashboard query failed: ' . $exception->getMessage());
    http_response_code(503);
    $dashboardUnavailable = true;
}

$summary = ['total' => count($complaints), 'pending' => 0, 'needs_information' => 0, 'in_progress' => 0];
$concludedResidentStatuses = ['Settled', 'Resolved at Paanyaya / Closed', 'Arbitration Award', 'CFA Issued', 'Dismissed', 'Archived', 'Closed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Rejected'];
foreach ($complaints as $complaint) {
    $decision = (string) ($complaint['screening_decision'] ?? 'Pending');
    $cStatus = trim((string) ($complaint['status'] ?? ''));
    if ($decision === 'Pending') {
        $summary['pending']++;
    } elseif ($decision === 'Needs Information') {
        $summary['needs_information']++;
    } elseif (in_array($decision, ['Eligible', 'Referred'], true) && !in_array($cStatus, $concludedResidentStatuses, true)) {
        $summary['in_progress']++;
    }
}

$translateStatusLabel = static function (string $status): string {
    return match ($status) {
        'Filed' => 'Naisumite',
        'Under Review' => 'Sinusuri',
        'Accepted' => 'Tinanggap',
        'Pre-Docketed (Paanyaya)' => 'Nakatakda sa Paanyaya',
        'Paanyaya In Progress' => 'Nasa Paanyaya',
        '1st Paanyaya Failed (No-Show)' => 'Hindi Dumalo sa Unang Paanyaya',
        'Pre-Docketed (Paanyaya 2 Authorized)' => 'Pinahintulutan ang Ikalawang Paanyaya',
        'Resolved at Paanyaya / Closed' => 'Naayos sa Paanyaya / Sarado',
        'Docketed' => 'Nai-docket Na',
        'Docketed (Mediation)' => 'Nai-docket (Mediation)',
        'Mediation' => 'Nasa Mediation',
        'Conciliation' => 'Nasa Conciliation',
        'Arbitration' => 'Nasa Arbitration',
        'Settled' => 'Naayos Na',
        'CFA Issued' => 'May Inisyung CFA',
        'For CFA' => 'Para sa CFA',
        'Dismissed' => 'Na-dismiss',
        'Needs Information' => 'Kailangan ng Impormasyon',
        default => $status !== '' ? $status : 'Pinoproseso',
    };
};

$statusDetails = static function (array $complaint) use ($translateStatusLabel): array {
    $bpsoStatus = (string) ($complaint['bpso_status'] ?? 'Endorsed to LISO');
    $decision = (string) ($complaint['screening_decision'] ?? 'Pending');
    $status = trim((string) ($complaint['status'] ?? 'Filed'));
    if ($bpsoStatus === 'Pending BPSO Review' && $decision === 'Pending') {
        return [
            'label' => 'Naghihintay ng beripikasyon ng BPSO',
            'label_en' => 'Pending BPSO Validation',
            'message' => 'Sinusuri ng BPSO Desk ang kumpletong detalye at kung taga-Barangay Tumana ang inirereklamo bago ipasa sa LISO.',
            'message_en' => 'BPSO is validating your submission details and confirming Tumana residency before endorsing to LISO.',
            'tone' => 'pending',
            'bucket' => 'pending',
        ];
    }
    if ($bpsoStatus === 'Rejected') {
        $reason = trim((string) ($complaint['bpso_rejection_reason'] ?? ''));
        return [
            'label' => 'Ibinalik ng BPSO (Hindi kumpleto)',
            'label_en' => 'Returned by BPSO',
            'message' => ($reason !== '' ? $reason . ' ' : '') . 'Maaari kayong magtungo nang personal (walk-in) sa BPSO Desk ng Barangay Tumana.',
            'message_en' => ($reason !== '' ? $reason . ' ' : '') . 'You may visit the Barangay Tumana BPSO Desk in person to file walk-in.',
            'tone' => 'attention',
            'bucket' => 'rejected',
        ];
    }
    if ($status === 'Settled' || $status === 'Resolved at Paanyaya / Closed') {
        return [
            'label' => $translateStatusLabel($status),
            'label_en' => $status,
            'message' => 'Matagumpay na naayos ang usaping ito sa tanggapan ng barangay. Buksan ang timeline upang makita ang mga detalye ng kasunduan.',
            'message_en' => 'This concern has been settled through the barangay. Open the timeline to review settlement details.',
            'tone' => 'progress',
            'bucket' => 'closed',
        ];
    }
    if ($status === 'Arbitration Award') {
        return [
            'label' => 'May Hatol ng Arbitrasyon',
            'label_en' => 'Arbitration Award',
            'message' => 'Naglabas na ng pinal na hatol ng arbitrasyon (KP Form 15) para sa usaping ito.',
            'message_en' => 'An arbitration award (KP Form 15) has been rendered for this dispute.',
            'tone' => 'progress',
            'bucket' => 'closed',
        ];
    }
    if ($status === 'CFA Issued' || $status === 'For CFA') {
        return [
            'label' => $translateStatusLabel($status),
            'label_en' => $status,
            'message' => $status === 'CFA Issued'
                ? 'Naglabas na ang tanggapan ng Katibayan Upang Makadulog sa Hukuman (Certificate to File Action / KP Form 20).'
                : 'Handa na o pinoproseso ang Certificate to File Action (CFA) para sa usaping ito.',
            'message_en' => $status === 'CFA Issued'
                ? 'A Certificate to File Action (KP Form 20 Series) has been issued by the Lupong Tagapamayapa.'
                : 'This dispute is queued for Certificate to File Action (CFA) issuance.',
            'tone' => 'attention',
            'bucket' => $status === 'CFA Issued' ? 'closed' : 'in_progress',
        ];
    }
    if ($status === 'Dismissed') {
        return [
            'label' => 'Na-dismiss',
            'label_en' => 'Dismissed',
            'message' => 'Isinara o na-dismiss ang usaping ito ayon sa mga patakaran ng Katarungang Pambarangay.',
            'message_en' => 'This concern has been dismissed under Katarungang Pambarangay rules.',
            'tone' => 'neutral',
            'bucket' => 'closed',
        ];
    }
    return match ($decision) {
        'Needs Information' => [
            'label' => 'Kailangan ng karagang impormasyon',
            'label_en' => 'More information needed',
            'message' => 'Kailangan ng kawani ng barangay ang karagdagang detalye bago maipagpatuloy ang pagsusuri.',
            'message_en' => 'Barangay personnel need additional details before screening can continue.',
            'tone' => 'attention',
            'bucket' => 'needs_information',
        ],
        'Eligible' => [
            'label' => $translateStatusLabel($status),
            'label_en' => $status !== '' ? $status : 'In progress',
            'message' => 'Nakapasa ang iyong sumbong sa paunang pagsusuri at kasalukuyan nang pinoproseso.',
            'message_en' => 'Your concern passed preliminary screening and is being processed.',
            'tone' => 'progress',
            'bucket' => 'in_progress',
        ],
        'Referred' => [
            'label' => 'Inirekomenda para sa tulong',
            'label_en' => 'Referred for assistance',
            'message' => 'Ang iyong sumbong ay inirekomenda sa naaangkop na susunod na hakbang.',
            'message_en' => 'Your concern has been referred to the appropriate next step.',
            'tone' => 'neutral',
            'bucket' => 'in_progress',
        ],
        'Rejected' => [
            'label' => 'Tapos na ang pagsusuri',
            'label_en' => 'Screening completed',
            'message' => 'Mangyaring makipag-ugnayan sa tanggapan ng barangay kung kailangan mo ng paglilinaw.',
            'message_en' => 'Please contact the barangay office if you need clarification.',
            'tone' => 'neutral',
            'bucket' => 'rejected',
        ],
        'Duplicate' => [
            'label' => 'Itinugma sa umiiral na sumbong',
            'label_en' => 'Matched with an existing concern',
            'message' => 'Sinusuri ng kawani ng barangay ang magkatugmang rekord.',
            'message_en' => 'Barangay personnel are reviewing the matching record.',
            'tone' => 'neutral',
            'bucket' => 'closed',
        ],
        default => [
            'label' => 'Naghihintay ng paunang pagsusuri',
            'label_en' => 'Awaiting preliminary screening',
            'message' => 'Susuriin muna ng isang Miyembro ng Lupon ang iyong isinumite bago ito umusad.',
            'message_en' => 'A Lupon Member will review your submission before it moves forward.',
            'tone' => 'pending',
            'bucket' => 'pending',
        ],
    };
};

$formatTagalogDate = static function (string $dateString): string {
    $ts = strtotime($dateString);
    if ($ts === false) {
        return $dateString;
    }
    $months = [
        1 => 'Ene', 2 => 'Peb', 3 => 'Mar', 4 => 'Abr',
        5 => 'May', 6 => 'Hun', 7 => 'Hul', 8 => 'Ago',
        9 => 'Set', 10 => 'Okt', 11 => 'Nob', 12 => 'Dis',
    ];
    $m = $months[(int) date('n', $ts)] ?? date('M', $ts);
    return $m . ' ' . date('j, Y', $ts);
};

$displayName = trim((string) ($profile['display_name'] ?? 'Residente'));
$firstName = trim((string) strtok($displayName, ' '));
$residentIdInt = (int) ($profile['resident_id'] ?? 0);
$residentHandle = trim((string) ($profile['username'] ?? ($_SESSION['username'] ?? '')));
$residentRefCode = ($residentHandle !== '' && preg_match('/^RES-TMN-/i', $residentHandle))
    ? $residentHandle
    : ($residentIdInt > 0 ? sprintf('RES-TMN-%05d', $residentIdInt) : '');
$isVerifiedResident = !empty($profile['residency_verified']);
$isPlaceholderName = strcasecmp(trim((string) ($profile['first_name'] ?? '')), 'Unverified') === 0
    && strcasecmp(trim((string) ($profile['last_name'] ?? '')), 'Resident') === 0;

$concernLink = static function (array $complaint): array {
    $reply = ($complaint['screening_decision'] ?? '') === 'Needs Information' || !empty($complaint['awaiting_reply']);
    return [
        'url' => 'complaint.php?id=' . (int) $complaint['complaint_id'] . ($reply ? '#reply' : '#timeline'),
        'label' => $reply ? 'Sumagot sa kahilingan' : 'Tingnan ang kasaysayan',
        'label_en' => $reply ? 'Reply to request' : 'View timeline',
    ];
};

$renderConcernRow = static function (array $complaint, int $index) use ($statusDetails, $concernLink, $formatTagalogDate): void {
    $detail = $statusDetails($complaint);
    $link = $concernLink($complaint);
    $refTl = (string) ($complaint['intake_reference'] ?: $complaint['complaint_number'] ?: ('REF-' . date('Y', strtotime((string) $complaint['created_at'])) . '-' . str_pad((string) $complaint['complaint_id'], 4, '0', STR_PAD_LEFT)));
    $refEn = $refTl;
    $catEn = (string) ($complaint['category_name'] ?: 'Community Concern');
    $catTl = (string) (($complaint['tagalog_name'] ?? '') !== '' ? $complaint['tagalog_name'] : ($complaint['category_name'] ?: 'Sumbong sa komunidad'));
    $dateTl = 'Naisumite noong ' . $formatTagalogDate((string) $complaint['created_at']);
    $dateEn = 'Submitted ' . date('M j, Y', strtotime((string) $complaint['created_at']));
    $showCategoryMeta = strcasecmp(trim((string) $complaint['complaint_title']), trim($catEn)) !== 0
        && strcasecmp(trim((string) $complaint['complaint_title']), trim($catTl)) !== 0;
    $compNames = trim((string) ($complaint['complainant_names'] ?? ''));
    $respNames = trim((string) ($complaint['respondent_names'] ?? ''));
    $partySummary = ($compNames !== '' && $respNames !== '')
        ? ($compNames . ' vs. ' . $respNames)
        : ($respNames !== '' ? 'Respondent: ' . $respNames : $compNames);
    $searchBlob = mb_strtolower(implode(' ', [
        $refEn,
        (string) ($complaint['complaint_number'] ?? ''),
        (string) ($complaint['complaint_title'] ?? ''),
        (string) ($complaint['narrative_excerpt'] ?? ''),
        $compNames,
        $respNames,
        $catEn,
        $catTl,
        $detail['label_en'],
        $detail['label'],
    ]));
    ?>
    <article class="resident-concern-row"
             data-bucket="<?= htmlspecialchars($detail['bucket'], ENT_QUOTES, 'UTF-8') ?>"
             data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>"
             data-row-index="<?= $index ?>">
        <div class="resident-concern-main">
            <div class="resident-reference"><?= htmlspecialchars($refEn, ENT_QUOTES, 'UTF-8') ?></div>
            <h3><?= htmlspecialchars((string) $complaint['complaint_title'], ENT_QUOTES, 'UTF-8') ?></h3>
            <?php if ($partySummary !== ''): ?>
                <p style="font-weight: 600; color: #28463d; margin-bottom: 3px;"><?= htmlspecialchars($partySummary, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
            <p><?php if ($showCategoryMeta): ?><span data-en="<?= htmlspecialchars($catEn, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($catTl, ENT_QUOTES, 'UTF-8') ?></span> · <?php endif; ?><span data-en="<?= htmlspecialchars($dateEn, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($dateTl, ENT_QUOTES, 'UTF-8') ?></span></p>
            <a class="resident-text-link resident-concern-link" href="<?= htmlspecialchars($link['url'], ENT_QUOTES, 'UTF-8') ?>" data-en="<?= htmlspecialchars($link['label_en'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($link['label'], ENT_QUOTES, 'UTF-8') ?></a>
        </div>
        <div class="resident-concern-status">
            <span class="resident-status-badge tone-<?= htmlspecialchars($detail['tone'], ENT_QUOTES, 'UTF-8') ?>" data-en="<?= htmlspecialchars($detail['label_en'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($detail['label'], ENT_QUOTES, 'UTF-8') ?></span>
            <p data-en="<?= htmlspecialchars($detail['message_en'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($detail['message'], ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </article>
    <?php
};

include '../../layouts/header.php';
?>
<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/dashboard.css') ?>">
<link rel="stylesheet" href="../../assets/css/resident-dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/resident-dashboard.css') ?>">

<?php if (!empty($residentDashboardFlashes)): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const flashes = <?= json_encode($residentDashboardFlashes, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
    flashes.forEach(function(f) {
        if (window.agapNotify && f && f.message) {
            window.agapNotify(f.message, f.type || 'success', f.title || null);
        }
    });
});
</script>
<?php endif; ?>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content resident-dashboard-page">
        <?php include '../../layouts/navbar.php'; ?>

        <main class="resident-dashboard-shell">
            <?php if ($dashboardUnavailable): ?>
                <section class="resident-panel resident-concerns-panel" aria-labelledby="resident-dashboard-title">
                    <h1 id="resident-dashboard-title" data-en="Resident dashboard unavailable">Hindi magamit ang talaan ng residente</h1>
                    <p data-en="We couldn’t load your profile or concerns. Try again shortly. If the problem continues, contact the barangay office.">Hindi namin ma-load ang iyong profile o mga sumbong. Subukang muli maya-maya. Kung magpapatuloy ang problema, makipag-ugnayan sa tanggapan ng barangay.</p>
                    <a class="resident-secondary-action" href="dashboard.php" data-en="Try again">Subukang muli</a>
                </section>
            <?php else: ?>
                <!-- Top Header Bar matching Staff / Resident Unified Layout -->
                <header class="rd-page-header">
                    <div class="rd-page-header-copy">
                        <div class="rd-page-title-row">
                            <h1 id="resident-dashboard-title">
                                <span data-en="Resident Dashboard">Talaan ng Residente</span> — <?= htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8') ?>
                                <?php if ($residentRefCode !== ''): ?>
                                    <span class="rd-ref-code">(<?= htmlspecialchars($residentRefCode, ENT_QUOTES, 'UTF-8') ?>)</span>
                                <?php endif; ?>
                            </h1>
                            <span class="rd-verify-pill <?= $isVerifiedResident ? 'is-verified' : 'is-pending' ?>" data-en="<?= $isVerifiedResident ? 'Verified Resident' : 'Unverified' ?>">
                                <?= $isVerifiedResident ? 'Verified Resident' : 'Unverified' ?>
                            </span>
                        </div>
                        <p class="rd-page-subtitle" data-en="Track your submitted concerns, BPSO notices, LISO screening, and Paanyaya schedules.">
                            Subaybayan ang iyong mga isinumiteng sumbong, abiso ng BPSO, pagsusuri ng LISO, at mga iskedyul ng Paanyaya.
                        </p>
                    </div>
                    <?php if ($isVerifiedResident): ?>
                        <a href="../complaints/complaint-create.php" class="rd-top-primary-btn" data-en="+ Submit a Concern">+ Magsumite ng Sumbong</a>
                    <?php else: ?>
                        <button type="button" class="rd-top-primary-btn is-locked" disabled style="opacity:0.62; cursor:not-allowed; background:#64748b; border-color:#64748b;" title="BPSO account verification is required before filing online complaints." data-en="Verification Required">Kailangan ng Beripikasyon</button>
                    <?php endif; ?>
                </header>

                <?php if (!$isVerifiedResident): ?>
                    <div class="rd-antispam-banner is-warn" id="residentVerificationGateBanner" role="status" style="display:flex; flex-direction:column; gap:6px; padding:14px 16px; border-radius:12px; border:1px solid #f59e0b; background:#fffbeb; color:#78350f; margin-bottom:16px;">
                        <div style="display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap;">
                            <strong data-en="Account Verification Required Before Online Filing">Kailangan ng Beripikasyon ng Account Bago Makapag-file Online</strong>
                            <span class="rd-verify-pill is-pending" data-en="Status: Unverified">Katayuan: Unverified</span>
                        </div>
                        <p style="margin:0; font-size:0.86rem; line-height:1.45;" data-en="Your resident account is currently Unverified. Before you can submit an online complaint, the Barangay Tumana BPSO Desk must verify your identity and residency details. Please visit the BPSO Desk with one (1) valid ID and proof of Barangay Tumana address, or check your notifications for updates.">
                            Ang iyong resident account ay kasalukuyang <strong>Unverified</strong>. Bago ka makapagsumite ng sumbong online, kailangan munang beripikahin ng Barangay Tumana BPSO Desk ang iyong pagkakakilanlan at tirahan. Magdala ng isang (1) valid ID at patunay ng tirahan sa Barangay Tumana sa BPSO Desk, o suriin ang iyong mga notification para sa update.
                        </p>
                    </div>
                <?php endif; ?>

                <?php if (empty($residentFilingStatus['allowed']) || (int) ($residentFilingStatus['strikes'] ?? 0) > 0): ?>
                    <?php $isHardLock = empty($residentFilingStatus['allowed']) && ($residentFilingStatus['code'] ?? '') !== 'COOLDOWN'; ?>
                    <div class="rd-antispam-banner <?= $isHardLock ? 'is-danger' : 'is-warn' ?>" role="status">
                        <strong data-en="<?= htmlspecialchars((string) ($residentFilingStatus['standing'] ?? 'Filing Notice'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) ($residentFilingStatus['standing'] ?? 'Paalala sa Paghahain'), ENT_QUOTES, 'UTF-8') ?></strong>
                        (<span data-en="Strikes:">Mga Strike:</span> <?= (int) ($residentFilingStatus['strikes'] ?? 0) ?> / <?= (int) ($residentFilingStatus['max_strikes'] ?? 3) ?>)
                        <?php if (!empty($residentFilingStatus['reason'])): ?>
                            — <?= htmlspecialchars((string) $residentFilingStatus['reason'], ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <!-- Hero Card -->
                <section class="rd-hero-card" aria-label="Barangay Tumana Resident Portal">
                    <div class="rd-hero-copy">
                        <span class="rd-hero-badge" data-en="BARANGAY TUMANA, MARIKINA CITY">BARANGAY TUMANA, LUNGSOD NG MARIKINA</span>
                        <h2><span data-en="Good day,">Magandang araw,</span> <?= htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8') ?>.</h2>
                        <p class="rd-hero-sub" data-en="Submit a community concern and follow its progress.">Magsumite ng sumbong sa komunidad at subaybayan ang progreso nito.</p>
                        <div class="rd-hero-actions">
                            <a class="rd-hero-ghost" href="#my-concerns" data-en="Track my concerns">Subaybayan ang aking mga sumbong</a>
                        </div>
                    </div>
                    <div class="rd-hero-art" aria-hidden="true">
                        <div class="rd-hero-seal"><img src="../../assets/images/tumana_logo.jpg" alt=""></div>
                    </div>
                </section>

                <!-- 4 KPI Cards -->
                <section class="resident-summary-grid" aria-label="Buod ng aking mga sumbong" data-en-aria-label="My concern summary">
                    <button type="button" class="resident-summary-card is-filter-active" data-kpi-filter="all">
                        <span class="resident-summary-icon resident-icon-deep" aria-hidden="true">▤</span>
                        <div><strong><?= $summary['total'] ?></strong><span data-en="Submitted concerns">Mga naisumiteng sumbong</span></div>
                    </button>
                    <button type="button" class="resident-summary-card" data-kpi-filter="pending">
                        <span class="resident-summary-icon resident-icon-wait" aria-hidden="true">◷</span>
                        <div><strong><?= $summary['pending'] ?></strong><span data-en="Awaiting screening">Naghihintay ng pagsusuri</span></div>
                    </button>
                    <button type="button" class="resident-summary-card" data-kpi-filter="needs_information">
                        <span class="resident-summary-icon resident-icon-attention" aria-hidden="true">!</span>
                        <div><strong><?= $summary['needs_information'] ?></strong><span data-en="Need your information">Kailangan ng iyong impormasyon</span></div>
                    </button>
                    <button type="button" class="resident-summary-card" data-kpi-filter="in_progress">
                        <span class="resident-summary-icon resident-icon-progress" aria-hidden="true">✓</span>
                        <div><strong><?= $summary['in_progress'] ?></strong><span data-en="Moving forward">Umuusad na</span></div>
                    </button>
                </section>

                <!-- Filter & Search Bar above Main Split Grid -->
                <div class="rd-toolbar">
                    <div class="rd-toolbar-left">
                        <select id="residentConcernFilter" class="rd-toolbar-select" aria-label="Filter concerns">
                            <option value="all" data-en="All Concerns & Cases">Lahat ng Sumbong at Kaso</option>
                            <option value="pending" data-en="Awaiting Screening">Naghihintay ng Pagsusuri</option>
                            <option value="needs_information" data-en="Needs Information">Kailangan ng Impormasyon</option>
                            <option value="in_progress" data-en="Moving Forward">Umuusad Na</option>
                            <option value="closed" data-en="Settled / Closed">Naayos / Sarado</option>
                            <option value="rejected" data-en="Returned / Rejected">Ibinalik / Tinanggihan</option>
                        </select>
                        <span id="residentVisibleCount" class="rd-visible-count"></span>
                    </div>
                    <div class="rd-toolbar-right">
                        <input type="search" id="residentConcernSearch" class="rd-toolbar-search" value="<?= htmlspecialchars($initialSearchQuery, ENT_QUOTES, 'UTF-8') ?>" placeholder="Maghanap ng ref #, panig, salaysay..." data-en-placeholder="Search ref #, party, narrative..." aria-label="Maghanap ng sumbong" data-en-aria-label="Search concerns">
                    </div>
                </div>

                <!-- Two-Column Content Grid -->
                <div class="resident-dashboard-grid">
                    <section class="resident-panel resident-concerns-panel" id="my-concerns" aria-labelledby="my-concerns-title">
                        <div class="resident-panel-heading">
                            <div>
                                <p class="resident-dashboard-eyebrow" data-en="My submissions">Aking mga isinumite</p>
                                <h2 id="my-concerns-title" data-en="Recent concerns">Mga kamakailang sumbong</h2>
                            </div>
                        </div>

                        <?php if (!$complaints): ?>
                            <div class="resident-empty-state">
                                <span aria-hidden="true">⌁</span>
                                <h3 data-en="No concerns submitted yet">Wala pang naisumiteng sumbong</h3>
                                <p data-en="When you are ready, submit a concern for preliminary screening by the barangay.">Kapag handa ka na, magsumite ng sumbong para sa paunang pagsusuri ng barangay.</p>
                                <a class="resident-secondary-action" href="../complaints/complaint-create.php" data-en="Submit your first concern">Magsumite ng iyong unang sumbong</a>
                            </div>
                        <?php else: ?>
                            <div class="resident-concern-list" id="residentConcernList">
                                <?php foreach ($complaints as $idx => $complaint): ?>
                                    <?php $renderConcernRow($complaint, $idx); ?>
                                <?php endforeach; ?>
                            </div>
                            <div id="residentNoMatchesState" class="resident-empty-state" hidden style="padding:28px 12px;">
                                <h3 data-en="No matching concerns">Walang tugmang sumbong</h3>
                                <p data-en="Try clearing your search or selecting All Concerns & Cases.">Subukang alisin ang filter o maghanap gamit ang ibang salita.</p>
                            </div>
                        <?php endif; ?>
                    </section>

                    <aside class="resident-sidebar-stack">
                        <section class="resident-panel resident-next-panel" aria-labelledby="next-title">
                            <p class="resident-dashboard-eyebrow" data-en="Your guide">Iyong gabay</p>
                            <h2 id="next-title" data-en="What happens next?">Ano ang susunod na mangyayari?</h2>
                            <ol class="resident-steps">
                                <li><span>1</span><div><strong data-en="Submit">Magsumite</strong><p data-en="Share the concern and the relevant details.">Ibahagi ang sumbong at ang mga mahahalagang detalye.</p></div></li>
                                <li><span>2</span><div><strong data-en="Screening">Pagsusuri</strong><p data-en="A Lupon Member reviews whether informal Paanyaya is appropriate.">Susuriin ng isang Miyembro ng Lupon kung angkop ang impormal na Paanyaya.</p></div></li>
                                <li><span>3</span><div><strong data-en="Barangay action">Aksyon ng Barangay</strong><p data-en="The barangay contacts you when the next action or information is needed.">Makikipag-ugnayan sa iyo ang barangay kapag may susunod na hakbang o kailangang impormasyon.</p></div></li>
                            </ol>
                        </section>

                        <section class="resident-help-card" aria-labelledby="resident-help-title">
                            <div class="resident-help-icon" aria-hidden="true">?</div>
                            <div>
                                <h2 id="resident-help-title" data-en="Need help with a submission?">Kailangan ng tulong sa isinumite?</h2>
                                <p data-en="Visit the barangay office and provide your reference number.">Pumunta sa tanggapan ng barangay at ibigay ang iyong reference number.</p>
                            </div>
                        </section>

                        <?php if (!$isVerifiedResident): ?>
                        <section class="resident-panel" id="resident-verify-profile" aria-labelledby="verify-profile-title" style="padding:18px; border:1.5px solid #fde68a; background:#fffbeb;">
                            <p class="resident-dashboard-eyebrow" style="color:#b45309;" data-en="Identity Verification Tier">Antas ng Beripikasyon ng Pagkakakilanlan</p>
                            <h2 id="verify-profile-title" style="margin:0 0 6px; font-size:1.05rem; color:#78350f;" data-en="Complete Profile for BPSO Verification">Kumpletuhin ang Profile para sa Beripikasyon ng BPSO</h2>
                            <p style="margin:0 0 12px; font-size:0.84rem; color:#92400e; line-height:1.45;" data-en="Your account is currently Unverified / Pending Verification. Provide your legal name and Barangay Tumana address so BPSO can validate your grievance remotely without requiring a personal visit.">
                                Ang iyong account (<strong><?= htmlspecialchars($residentHandle, ENT_QUOTES, 'UTF-8') ?></strong>) ay kasalukuyang <strong>Hindi pa Beripikado / Naghihintay ng Beripikasyon</strong>. Ilagay ang iyong buong pangalan at tirahan sa Barangay Tumana upang masuri ng BPSO ang iyong sumbong nang hindi na kailangang pumunta nang personal.
                            </p>
                            <form id="residentProfileCompleteForm" style="display:grid; gap:8px;" novalidate>
                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                                    <div class="form-group" style="margin:0;">
                                        <input type="text" name="first_name" data-validate="name" required maxlength="100" placeholder="Pangalan *" data-en-placeholder="First Name *" value="<?= htmlspecialchars($isPlaceholderName ? '' : (string) ($profile['first_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="width:100%; box-sizing:border-box; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem;">
                                    </div>
                                    <div class="form-group" style="margin:0;">
                                        <input type="text" name="last_name" data-validate="name" required maxlength="100" placeholder="Apelyido *" data-en-placeholder="Last Name *" value="<?= htmlspecialchars($isPlaceholderName ? '' : (string) ($profile['last_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="width:100%; box-sizing:border-box; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem;">
                                    </div>
                                </div>
                                <div class="form-group" style="margin:0;">
                                    <input type="tel" name="contact_no" data-validate="phone" inputmode="numeric" minlength="11" maxlength="11" pattern="^09\d{9}$" title="Enter an 11-digit Philippine mobile number starting with 09 (numbers only)." placeholder="Numero ng Telepono (hal. 09171234567)" data-en-placeholder="Mobile Number (e.g. 09171234567)" value="<?= htmlspecialchars((string) ($profile['contact_no'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="width:100%; box-sizing:border-box; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem;">
                                </div>
                                <div class="form-group" style="margin:0;">
                                    <input type="email" name="email" maxlength="150" placeholder="Gmail Address (hal. pangalan@gmail.com)" data-en-placeholder="Gmail Address (e.g. name@gmail.com)" value="<?= htmlspecialchars((string) ($profile['email'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="width:100%; box-sizing:border-box; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem;">
                                </div>
                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                                    <select name="purok" id="residentProfilePurok" aria-label="Block / Area" style="padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem; background:#fff; color:#0f172a;">
                                        <?= BlockOptions::renderSelectOptions((string) ($profile['purok'] ?? ''), ['includeNonResident' => true, 'allowLegacy' => true]) ?>
                                    </select>
                                    <div class="form-group" style="margin:0;">
                                        <input type="text" name="address" data-validate="address" minlength="3" maxlength="255" placeholder="Kalye / Numero ng Bahay *" data-en-placeholder="Street / House No. *" value="<?= htmlspecialchars((string) ($profile['address'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" style="width:100%; box-sizing:border-box; padding:8px 10px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.85rem;">
                                    </div>
                                </div>
                                <button type="submit" id="btnSaveResidentProfile" class="rd-hero-cta" style="border:none; cursor:pointer; justify-content:center; padding:9px 14px; font-size:0.86rem;" data-en="Save Details for Verification">I-save ang mga Detalye para sa Beripikasyon</button>
                            </form>
                            <div id="residentProfileMsg" hidden style="margin-top:8px; font-size:0.82rem; font-weight:600;"></div>
                        </section>
                        <script>
                            document.getElementById('residentProfileCompleteForm')?.addEventListener('submit', async (e) => {
                                e.preventDefault();
                                const form = e.currentTarget;
                                if (window.AgapFieldValidator && !window.AgapFieldValidator.validateForm(form)) {
                                    return;
                                }
                                if (form.dataset.submitting === '1') return;
                                form.dataset.submitting = '1';
                                const btn = document.getElementById('btnSaveResidentProfile');
                                const msg = document.getElementById('residentProfileMsg');
                                const payload = Object.fromEntries(new FormData(form).entries());
                                if (btn) btn.disabled = true;
                                try {
                                    const res = await fetch('../../../backend/api/residents/update-profile.php', {
                                        method: 'POST',
                                        headers: {
                                            'Content-Type': 'application/json',
                                            'X-CSRF-Token': <?= json_encode(CsrfService::token(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
                                        },
                                        body: JSON.stringify(payload)
                                    });
                                    const data = await res.json();
                                    if (!res.ok || !data.success) {
                                        throw new Error(data.message || 'Unable to save profile.');
                                    }
                                    if (msg) {
                                        msg.hidden = false;
                                        msg.style.color = '#166534';
                                        msg.textContent = data.message || 'Profile saved.';
                                    }
                                    window.agapNotify?.(data.message || 'Profile updated.', 'success');
                                    setTimeout(() => window.location.reload(), 900);
                                } catch (err) {
                                    if (msg) {
                                        msg.hidden = false;
                                        msg.style.color = '#991b1b';
                                        msg.textContent = err.message || 'Unable to update profile.';
                                    }
                                } finally {
                                    delete form.dataset.submitting;
                                    if (btn) btn.disabled = false;
                                }
                            });
                        </script>
                        <?php endif; ?>
                    </aside>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const filterSel = document.getElementById('residentConcernFilter');
    const searchInput = document.getElementById('residentConcernSearch');
    const navSearchInput = document.getElementById('globalNavSearchInput');
    const kpiCards = Array.from(document.querySelectorAll('.resident-summary-card[data-kpi-filter]'));
    const rows = Array.from(document.querySelectorAll('#residentConcernList .resident-concern-row'));
    const emptyState = document.getElementById('residentNoMatchesState');
    const countLabel = document.getElementById('residentVisibleCount');

    if (navSearchInput && searchInput && searchInput.value) {
        navSearchInput.value = searchInput.value;
    }

    function applyConcernFilter() {
        const bucket = filterSel ? filterSel.value : 'all';
        const q = (searchInput ? searchInput.value : '').trim().toLowerCase();

        kpiCards.forEach((card) => {
            card.classList.toggle('is-filter-active', card.dataset.kpiFilter === bucket);
        });

        let visible = 0;
        rows.forEach((row) => {
            const rowBucket = row.dataset.bucket || '';
            const rowSearch = row.dataset.search || '';
            const matchesBucket = bucket === 'all' || rowBucket === bucket;
            const matchesQuery = !q || rowSearch.includes(q);
            const show = matchesBucket && matchesQuery;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyState) {
            emptyState.hidden = !(rows.length > 0 && visible === 0);
        }
        if (countLabel) {
            const isEn = typeof window.getAppLanguage === 'function'
                ? window.getAppLanguage() === 'en'
                : document.documentElement.getAttribute('data-agap-lang') === 'en';
            countLabel.textContent = rows.length
                ? (isEn ? `${visible} of ${rows.length} shown` : `${visible} sa ${rows.length} ang ipinapakita`)
                : '';
        }
    }

    window.addEventListener('agapLanguageChanged', applyConcernFilter);

    filterSel?.addEventListener('change', applyConcernFilter);
    searchInput?.addEventListener('input', applyConcernFilter);
    kpiCards.forEach((card) => {
        card.addEventListener('click', () => {
            if (filterSel) {
                filterSel.value = card.dataset.kpiFilter || 'all';
                applyConcernFilter();
            }
        });
    });

    applyConcernFilter();
});
</script>

<?php include '../../layouts/footer.php'; ?>
