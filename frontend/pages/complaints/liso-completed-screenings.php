<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../backend/services/SecurityBootstrap.php';
SecurityBootstrap::startSession();

if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../auth/login.php?error=login_required');
    exit;
}

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/middleware/rbac.php';
require_once __DIR__ . '/../../../backend/controllers/LuponDashboardController.php';
require_once __DIR__ . '/partials/liso-screening-helper.php';

$db = (new Database())->connect();
if (!agapHasRole(['Lupon Member', 'Administrator', 'Super Administrator', 'Lupon Clerk'], $db)) {
    agapRedirectUnauthorizedPage($db);
}

$userId = agapSessionUserId();
$completedScreenings = (new LuponDashboardController())->getCompletedScreenings($userId, 200);
$initialSearch = trim((string) ($_GET['q'] ?? ''));

$pageTitle = 'Completed LISO Screenings';
include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/agap-list-layout.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/agap-list-layout.css'); ?>">
<style>
    .liso-cs-shell { max-width: 1360px; margin: 0 auto; }
    .liso-cs-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 14px; flex-wrap: wrap; margin-bottom: 16px; }
    .liso-cs-back { display: inline-flex; align-items: center; gap: 6px; padding: 8px 13px; border-radius: 9px; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; font-size: 0.82rem; font-weight: 700; text-decoration: none; }
    .liso-cs-back:hover { background: #f8fafc; }
    .liso-cs-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
    .liso-cs-filters { display: flex; flex-wrap: wrap; gap: 7px; }
    .liso-cs-filter { background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 7px; color: #475569; cursor: pointer; font: inherit; font-size: 0.76rem; font-weight: 600; padding: 6px 11px; }
    .liso-cs-filter[aria-pressed="true"] { background: #1b6553; border-color: #1b6553; color: #ffffff; }
    .liso-cs-search { background: #fff; border: 1px solid #cbd5e1; border-radius: 8px; color: #0f172a; font: inherit; font-size: 0.84rem; min-height: 38px; padding: 8px 12px; width: min(340px, 100%); }
    .liso-cs-table-wrap { overflow-x: auto; border: 1px solid #e2e8f0; border-radius: 10px; background: #ffffff; }
    .liso-cs-table { width: 100%; border-collapse: collapse; font-size: 0.84rem; min-width: 920px; }
    .liso-cs-table th { background: #f8fafc; color: #64748b; font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.03em; padding: 11px 10px; text-align: left; border-bottom: 1px solid #e2e8f0; }
    .liso-cs-table td { padding: 12px 10px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .liso-cs-table tr:last-child td { border-bottom: 0; }
    .liso-cs-ref { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-weight: 700; color: #0f172a; display: block; }
    .liso-cs-sub { color: #64748b; font-size: 0.75rem; display: block; margin-top: 2px; }
    .liso-cs-pill { display: inline-flex; align-items: center; padding: 3px 10px; border-radius: 999px; font-size: 0.74rem; font-weight: 700; border: 1px solid transparent; white-space: nowrap; }
    .liso-cs-pill.is-eligible { background: #dcfce7; color: #166534; border-color: #bbf7d0; }
    .liso-cs-pill.is-referred { background: #dbeafe; color: #1e40af; border-color: #bfdbfe; }
    .liso-cs-pill.is-rejected { background: #ffe4e6; color: #9f1239; border-color: #fecdd3; }
    .liso-cs-btn { display: inline-flex; align-items: center; gap: 5px; padding: 7px 13px; border-radius: 8px; background: #1b6553; color: #ffffff; font-size: 0.78rem; font-weight: 700; text-decoration: none; white-space: nowrap; }
    .liso-cs-btn:hover { background: #145041; }
    .liso-cs-empty { padding: 36px 20px; text-align: center; color: #64748b; }
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="liso-cs-shell">
            <div class="liso-cs-header">
                <div>
                    <h1 style="margin:0;color:#0f172a;font-size:1.5rem;">Completed LISO Screenings</h1>
                    <p style="margin:4px 0 0;color:#64748b;font-size:0.9rem;">
                        Already-screened intakes ordered strictly from latest to oldest. Open any item to review its read-only jurisdiction ruling and forwarding details.
                    </p>
                </div>
                <a href="../dashboard/lupon-dashboard.php#jurisdictionQueue" class="liso-cs-back">
                    <span aria-hidden="true">&larr;</span>
                    <span>Pending Screenings Queue</span>
                </a>
            </div>

            <div class="liso-cs-toolbar">
                <div class="liso-cs-filters" role="group" aria-label="Filter completed screenings">
                    <button type="button" class="liso-cs-filter" data-filter="all" aria-pressed="true">All (<?= count($completedScreenings) ?>)</button>
                    <button type="button" class="liso-cs-filter" data-filter="Eligible" aria-pressed="false">Eligible (Paanyaya Queue)</button>
                    <button type="button" class="liso-cs-filter" data-filter="Referred" aria-pressed="false">External Endorsement</button>
                    <button type="button" class="liso-cs-filter" data-filter="Rejected" aria-pressed="false">Rejected / Other</button>
                </div>
                <input type="search" id="lisoCompletedSearchInput" class="liso-cs-search" value="<?= htmlspecialchars($initialSearch, ENT_QUOTES, 'UTF-8') ?>" placeholder="Search ref, party, category, agency, or officer..." aria-label="Search completed screenings">
            </div>

            <div class="liso-cs-table-wrap">
                <?php if (!$completedScreenings): ?>
                    <div class="liso-cs-empty">
                        <strong>No completed screenings yet.</strong>
                        <p style="margin:6px 0 0;">Once you screen an intake from Pending Screenings, its record and ruling appear here.</p>
                    </div>
                <?php else: ?>
                    <table class="liso-cs-table" id="lisoCompletedScreeningsTable">
                        <thead>
                            <tr>
                                <th>Reference &amp; Timestamp</th>
                                <th>Parties &amp; Title</th>
                                <th>Jurisdiction Ruling</th>
                                <th>Case Type &amp; KP Category</th>
                                <th>Forwarding Destination</th>
                                <th>Screening Officer</th>
                                <th style="text-align:right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($completedScreenings as $item):
                                $cid = (int) $item['complaint_id'];
                                $ref = trim((string) ($item['intake_reference'] ?: ($item['complaint_number'] ?: ('CMP-' . $cid))));
                                $decision = (string) ($item['screening_decision'] ?? 'Pending');
                                $rulingMeta = agapLisoResolveRulingMeta($item);
                                $catMeta = agapLisoResolveCategoryDisplay($item);
                                $timestampRaw = (string) ($item['liso_reviewed_at'] ?: ($item['liso_endorsed_at'] ?: ($item['updated_at'] ?: ($item['created_at'] ?? ''))));
                                $timestampFmt = $timestampRaw !== '' ? date('M j, Y g:i A', strtotime($timestampRaw)) : 'Not recorded';
                                $officerName = agapLisoFormatStaffName((string) ($item['liso_reviewer_name'] ?? ''));
                                $compNames = trim((string) ($item['complainant_names'] ?? ''));
                                $respNames = trim((string) ($item['respondent_names'] ?? ''));
                                $partiesLabel = ($compNames !== '' || $respNames !== '')
                                    ? (($compNames ?: 'Complainant') . ' vs. ' . ($respNames ?: 'Respondent'))
                                    : (string) ($item['complaint_title'] ?? 'Complaint');
                                $filterGroup = in_array($decision, ['Eligible', 'Referred'], true) ? $decision : 'Rejected';
                                $searchHaystack = strtolower(implode(' ', [
                                    $ref,
                                    (string) ($item['complaint_title'] ?? ''),
                                    $partiesLabel,
                                    $rulingMeta['ruling'],
                                    (string) ($item['case_type'] ?? ''),
                                    $catMeta['primary'],
                                    $catMeta['secondary'],
                                    $rulingMeta['destination'],
                                    $officerName,
                                ]));
                            ?>
                                <tr data-decision="<?= htmlspecialchars($filterGroup, ENT_QUOTES, 'UTF-8') ?>" data-search="<?= htmlspecialchars($searchHaystack, ENT_QUOTES, 'UTF-8') ?>">
                                    <td>
                                        <span class="liso-cs-ref"><?= htmlspecialchars($ref, ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="liso-cs-sub"><?= htmlspecialchars($timestampFmt, ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td>
                                        <strong style="color:#0f172a;"><?= htmlspecialchars($partiesLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                                        <?php if (!empty($item['complaint_title'])): ?>
                                            <span class="liso-cs-sub"><?= htmlspecialchars((string) $item['complaint_title'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="liso-cs-pill is-<?= htmlspecialchars($rulingMeta['tone'], ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars($rulingMeta['badge'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                    </td>
                                    <td>
                                        <strong style="color:#0f172a;"><?= htmlspecialchars((string) ($item['case_type'] ?? 'Civil'), ENT_QUOTES, 'UTF-8') ?></strong>
                                        <span class="liso-cs-sub"><?= htmlspecialchars($catMeta['primary'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </td>
                                    <td><?= htmlspecialchars($rulingMeta['destination'], ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars($officerName, ENT_QUOTES, 'UTF-8') ?></td>
                                    <td style="text-align:right;">
                                        <a class="liso-cs-btn" href="liso-screening-summary.php?id=<?= $cid ?>">View</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div id="lisoCompletedEmptyFiltered" class="liso-cs-empty" hidden>
                        No completed screenings match your current filter or search term.
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
    (() => {
        const table = document.getElementById('lisoCompletedScreeningsTable');
        if (!table) return;
        const rows = Array.from(table.querySelectorAll('tbody tr'));
        const filterBtns = Array.from(document.querySelectorAll('.liso-cs-filter'));
        const searchInput = document.getElementById('lisoCompletedSearchInput');
        const emptyFiltered = document.getElementById('lisoCompletedEmptyFiltered');
        let activeFilter = 'all';

        const applyFilter = () => {
            const query = (searchInput?.value || '').trim().toLowerCase();
            let visibleCount = 0;
            rows.forEach((row) => {
                const matchesDecision = activeFilter === 'all' || row.dataset.decision === activeFilter;
                const matchesQuery = query === '' || (row.dataset.search || '').includes(query);
                const visible = matchesDecision && matchesQuery;
                row.style.display = visible ? '' : 'none';
                if (visible) visibleCount += 1;
            });
            if (emptyFiltered) {
                emptyFiltered.hidden = visibleCount > 0;
            }
        };

        filterBtns.forEach((btn) => {
            btn.addEventListener('click', () => {
                activeFilter = btn.dataset.filter || 'all';
                filterBtns.forEach((b) => b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'));
                applyFilter();
            });
        });

        searchInput?.addEventListener('input', applyFilter);
        applyFilter();
    })();
</script>

<?php include '../../layouts/footer.php'; ?>
