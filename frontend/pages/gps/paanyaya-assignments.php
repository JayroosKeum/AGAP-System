<?php

declare(strict_types=1);

if (!isset($paanyayaGroups) || !class_exists('CsrfService', false)) {
    header('Location: proof-service.php');
    exit;
}

$escapeService = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$serviceUrl = '../../../backend/api/paanyaya/service.php';
$serviceCsrf = $escapeService(CsrfService::token());
$isSummonsServer = ((int) ($roleId ?? 0) === 4);
$requestedComplaintFocus = filter_var($_GET['complaint_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

$paanyayaCountAll = count($paanyayaGroups);
$paanyayaCountPending = 0;
$paanyayaCountDelivered = 0;
$paanyayaCountFailed = 0;
foreach ($paanyayaGroups as $pg) {
    if ($pg['status_bucket'] === 'pending') {
        $paanyayaCountPending++;
    } elseif ($pg['status_bucket'] === 'not_delivered') {
        $paanyayaCountFailed++;
    } else {
        $paanyayaCountDelivered++;
    }
}
$paanyayaPerPage = 5;
?>
<style>
    .paanyaya-section-card { margin-bottom: 22px; }
    .paanyaya-stage-pill { background: #fffbeb; border-color: #fde68a; color: #92400e; }
    .paanyaya-expand-row td { background: #f8fafc; padding: 18px 20px; border-bottom: 1px solid #e2e8f0; }
    .paanyaya-expand-panel { display: grid; gap: 14px; }
    .paanyaya-party-banner { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; padding: 12px 14px; border: 1px solid #e2e8f0; border-radius: 10px; background: #ffffff; }
    .paanyaya-party-item small { display: block; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: #64748b; }
    .paanyaya-party-item strong { display: block; font-size: 0.88rem; color: #0f172a; margin-top: 2px; }
    .paanyaya-party-item span { display: block; font-size: 0.78rem; color: #475569; margin-top: 2px; }
    .paanyaya-attempt-list { display: grid; gap: 10px; }
    .paanyaya-attempt-card { background: #ffffff; border: 1px solid #dbe3ef; border-left: 3px solid #1b6553; border-radius: 10px; padding: 14px 16px; display: grid; gap: 10px; }
    .paanyaya-attempt-card.is-pending { border-left-color: #d97706; }
    .paanyaya-attempt-card.is-failed { border-left-color: #dc2626; }
    .paanyaya-attempt-card.is-superseded { border-left-color: #94a3b8; background: #fcfdfd; }
    .paanyaya-attempt-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .paanyaya-attempt-badges { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .paanyaya-attempt-meta { display: flex; align-items: center; gap: 10px 16px; flex-wrap: wrap; font-size: 0.8rem; color: #475569; }
    .paanyaya-attempt-links { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .paanyaya-attempt-links a { font-size: 0.8rem; font-weight: 700; color: #1b6553; text-decoration: underline; }
    .paanyaya-service-form { margin-top: 6px; padding-top: 12px; border-top: 1px dashed #cbd5e1; display: grid; gap: 10px; }
    .paanyaya-pagination-bar { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; margin-top: 14px; padding-top: 12px; border-top: 1px solid #e2e8f0; }
</style>

<section class="agap-list-card paanyaya-section-card" id="paanyaya-service" aria-labelledby="paanyaya-service-heading">
    <div id="paanyaya-assignments"></div>
    <div class="agap-list-header">
        <div class="agap-list-title-wrap">
            <div class="agap-list-title-row">
                <h2 id="paanyaya-service-heading" style="margin:0; font-size:1.45rem; font-weight:800; color:#0f172a; letter-spacing:-0.02em;">Informal Paanyaya Invitations</h2>
                <span class="agap-stage-pill paanyaya-stage-pill">Pre-Mediation (Informal)</span>
            </div>
            <p class="agap-list-subtitle">
                Preliminary barangay dialogue invitations (1st &amp; 2nd Paanyaya) and delivery attempts &mdash; separated from formal KP Form 8 &amp; 9 Summons below.
            </p>
        </div>
    </div>

    <?php if ($paanyayaServiceFlash): ?>
        <div class="proof-message is-visible <?= $paanyayaServiceFlash['type'] === 'error' ? 'is-error' : 'is-success' ?>" role="<?= $paanyayaServiceFlash['type'] === 'error' ? 'alert' : 'status' ?>" style="margin:0 0 14px;">
            <?= $escapeService($paanyayaServiceFlash['message']) ?>
        </div>
    <?php endif; ?>

    <?php if ($paanyayaServiceUnavailable): ?>
        <div class="proof-message is-visible is-error" role="alert">Paanyaya assignments are currently unavailable.</div>
    <?php elseif (!$paanyayaGroups): ?>
        <div style="padding: 24px 18px; text-align: center; color: #64748b; background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 10px;">
            <strong>No informal Paanyaya invitations assigned.</strong>
        </div>
    <?php else: ?>
        <div class="agap-list-subbar">
            <div class="agap-underline-tabs" role="tablist" aria-label="Paanyaya delivery filters">
                <button type="button" class="agap-tab-item paanyaya-tab-btn active" role="tab" aria-selected="true" data-filter="all">
                    All Invitations <span class="agap-tab-count"><?= $paanyayaCountAll ?></span>
                </button>
                <button type="button" class="agap-tab-item paanyaya-tab-btn" role="tab" aria-selected="false" data-filter="pending">
                    Pending Delivery <span class="agap-tab-count"><?= $paanyayaCountPending ?></span>
                </button>
                <button type="button" class="agap-tab-item paanyaya-tab-btn" role="tab" aria-selected="false" data-filter="delivered">
                    Delivered <span class="agap-tab-count"><?= $paanyayaCountDelivered ?></span>
                </button>
                <button type="button" class="agap-tab-item paanyaya-tab-btn" role="tab" aria-selected="false" data-filter="not_delivered">
                    Not Delivered <span class="agap-tab-count"><?= $paanyayaCountFailed ?></span>
                </button>
            </div>

            <div class="agap-inline-controls">
                <div class="agap-inline-search">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="11" cy="11" r="8"></circle>
                        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                    </svg>
                    <input id="paanyayaSearchInput" type="search" placeholder="Search Ref #, parties, title..." autocomplete="off">
                </div>
            </div>
        </div>

        <div class="agap-list-table-wrap">
            <div class="table-responsive" style="border: none; background: transparent;">
                <table class="data-table proof-table" id="paanyayaCasesTable">
                    <thead>
                        <tr>
                            <th style="width: 44px; text-align: center;" aria-label="Expand toggle"></th>
                            <th>Paanyaya Ref #</th>
                            <th>Complainant</th>
                            <th>Respondent</th>
                            <th>Dialogue Schedule</th>
                            <th>Delivery Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($paanyayaGroups as $idx => $group):
                            $cid = (int) $group['complaint_id'];
                            $ref = (string) $group['intake_reference'];
                            $latestInvLabel = ((int) $group['latest_invitation_number']) === 2 ? '2nd Paanyaya' : '1st Paanyaya';
                            $apptStr = !empty($group['latest_appointment_at']) ? date('M j, Y, g:i A', strtotime((string) $group['latest_appointment_at'])) : 'Pending schedule';
                            $attemptCount = count($group['attempts']);
                            $bucket = (string) $group['status_bucket'];
                            $statusPillClass = $bucket === 'delivered' ? 'badge-served-mini' : ($bucket === 'not_delivered' ? 'badge-failed-mini' : 'badge-pending-mini');
                            $statusLabel = $bucket === 'delivered' ? 'Delivered' : ($bucket === 'not_delivered' ? 'Not Delivered' : 'Pending Delivery');
                            $shouldExpand = ($requestedComplaintFocus > 0 && $requestedComplaintFocus === $cid)
                                || ($requestedComplaintFocus === 0 && $idx === 0 && $bucket === 'pending');
                            $searchBlob = strtolower(implode(' ', [
                                $ref,
                                (string) $group['complaint_title'],
                                (string) $group['complainant_names'],
                                (string) $group['respondent_names'],
                                $latestInvLabel,
                                $statusLabel,
                            ]));
                        ?>
                            <tr class="case-main-row paanyaya-main-row<?= $shouldExpand ? ' is-expanded' : '' ?>"
                                data-cid="<?= $cid ?>"
                                data-bucket="<?= $escapeService($bucket) ?>"
                                data-search="<?= $escapeService($searchBlob) ?>">
                                <td class="cell-expand" style="text-align:center;">
                                    <button type="button" class="row-expand-btn paanyaya-expand-btn<?= $shouldExpand ? ' is-expanded' : '' ?>" aria-label="Toggle Paanyaya attempts for <?= $escapeService($ref) ?>">
                                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"></polyline></svg>
                                    </button>
                                </td>
                                <td class="cell-kp">
                                    <div class="agap-rec-id-wrap">
                                        <span class="agap-rec-icon is-amber">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                                        </span>
                                        <div>
                                            <div style="display:inline-flex; align-items:center; gap:6px; flex-wrap:wrap;">
                                                <span class="agap-rec-id-text"><?= $escapeService($ref) ?></span>
                                                <span class="agap-pill-badge is-amber" style="padding:1px 7px; font-size:0.7rem; background:#fffbeb; color:#92400e; border:1px solid #fde68a;"><?= $escapeService($latestInvLabel) ?></span>
                                                <span class="agap-pill-badge" style="padding:1px 7px; font-size:0.7rem; background:#f1f5f9; color:#334155;"><?= $attemptCount ?> <?= $attemptCount === 1 ? 'Attempt' : 'Attempts' ?></span>
                                            </div>
                                            <span class="agap-person-sub case-row-subtitle"><?= $escapeService($group['complaint_title']) ?></span>
                                        </div>
                                    </div>
                                </td>
                                <td><strong><?= $escapeService($group['complainant_names']) ?></strong></td>
                                <td><strong><?= $escapeService($group['respondent_names']) ?></strong></td>
                                <td>
                                    <div style="font-weight:600; color:#0f172a; font-size:0.84rem;"><?= $escapeService($apptStr) ?></div>
                                    <?php if (!empty($group['latest_venue'])): ?>
                                        <span class="agap-person-sub"><?= $escapeService($group['latest_venue']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="service-status-pill <?= $statusPillClass ?>"><?= $escapeService($statusLabel) ?></span>
                                </td>
                            </tr>
                            <tr class="paanyaya-expand-row" data-parent-cid="<?= $cid ?>"<?= $shouldExpand ? '' : ' hidden' ?>>
                                <td colspan="6">
                                    <div class="paanyaya-expand-panel">
                                        <div class="paanyaya-party-banner">
                                            <div class="paanyaya-party-item">
                                                <small>Complainant</small>
                                                <strong><?= $escapeService($group['complainant_names']) ?></strong>
                                            </div>
                                            <div class="paanyaya-party-item">
                                                <small>Respondent &amp; Address</small>
                                                <?php if (!empty($group['respondent_details'])): ?>
                                                    <?php foreach ($group['respondent_details'] as $rd): ?>
                                                        <strong><?= $escapeService($rd['name']) ?></strong>
                                                        <?php if (!empty($rd['address'])): ?>
                                                            <span><?= $escapeService($rd['address']) ?></span>
                                                        <?php endif; ?>
                                                    <?php endforeach; ?>
                                                <?php else: ?>
                                                    <strong><?= $escapeService($group['respondent_names']) ?></strong>
                                                <?php endif; ?>
                                            </div>
                                        </div>

                                        <div class="paanyaya-attempt-list">
                                            <?php foreach ($group['attempts'] as $attempt):
                                                $aid = (int) $attempt['attempt_id'];
                                                $isPendingAttempt = !empty($attempt['is_pending']);
                                                $attOutcome = $attempt['outcome'];
                                                $cardTone = $isPendingAttempt ? 'is-pending' : ($attOutcome === 'Not Delivered' ? 'is-failed' : (empty($attempt['is_current']) ? 'is-superseded' : ''));
                                                $attBadgeClass = $isPendingAttempt ? 'badge-pending-mini' : ($attOutcome === 'Delivered' ? 'badge-served-mini' : ($attOutcome === 'Not Delivered' ? 'badge-failed-mini' : 'badge-other'));
                                                $attBadgeText = $isPendingAttempt ? 'Pending Delivery' : ($attOutcome ?: 'Superseded');
                                                $attAppt = !empty($attempt['appointment_at']) ? date('M j, Y, g:i A', strtotime((string) $attempt['appointment_at'])) : 'Schedule TBD';
                                                $attReleased = !empty($attempt['released_at']) ? date('M j, Y, g:i A', strtotime((string) $attempt['released_at'])) : '';
                                            ?>
                                                <article class="paanyaya-attempt-card <?= $cardTone ?>">
                                                    <div class="paanyaya-attempt-head">
                                                        <div class="paanyaya-attempt-badges">
                                                            <strong style="font-size:0.88rem; color:#0f172a;">
                                                                <?= $escapeService($attempt['invitation_label']) ?> &middot; Attempt <?= (int) $attempt['attempt_sequence'] ?>
                                                            </strong>
                                                            <span class="service-status-pill <?= $attBadgeClass ?>"><?= $escapeService($attBadgeText) ?></span>
                                                            <?php if (empty($attempt['is_current']) && $attOutcome !== null): ?>
                                                                <span class="agap-pill-badge" style="background:#f1f5f9; color:#475569; font-size:0.7rem;">Superseded</span>
                                                            <?php endif; ?>
                                                        </div>
                                                        <div class="paanyaya-attempt-links">
                                                            <?php if (!empty($attempt['has_pdf'])): ?>
                                                                <a href="<?= $serviceUrl ?>?view=invitation&amp;attempt_id=<?= $aid ?>" target="_blank" rel="noopener">Open Invitation PDF</a>
                                                            <?php endif; ?>
                                                            <?php if (!empty($attempt['proof_mime'])): ?>
                                                                <a href="<?= $serviceUrl ?>?view=proof&amp;attempt_id=<?= $aid ?>" target="_blank" rel="noopener">View Proof Image</a>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>

                                                    <div class="paanyaya-attempt-meta">
                                                        <span>Dialogue: <strong><?= $escapeService($attAppt) ?></strong></span>
                                                        <?php if (!empty($attempt['venue'])): ?>
                                                            <span>Venue: <?= $escapeService($attempt['venue']) ?></span>
                                                        <?php endif; ?>
                                                        <span>Assigned Server: <?= $escapeService($attempt['server_name']) ?></span>
                                                        <?php if ($attReleased !== ''): ?>
                                                            <span>Dispatched: <?= $escapeService($attReleased) ?></span>
                                                        <?php endif; ?>
                                                    </div>

                                                    <?php if (!empty($attempt['notes'])): ?>
                                                        <div style="font-size:0.82rem; color:#334155; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:8px 10px;">
                                                            <strong>Delivery Notes:</strong> <?= nl2br($escapeService($attempt['notes'])) ?>
                                                        </div>
                                                    <?php endif; ?>

                                                    <?php if ($isSummonsServer && $isPendingAttempt): ?>
                                                        <form class="paanyaya-service-form" method="post" enctype="multipart/form-data" action="<?= $serviceUrl ?>">
                                                            <input type="hidden" name="csrf_token" value="<?= $serviceCsrf ?>">
                                                            <input type="hidden" name="action" value="record">
                                                            <input type="hidden" name="attempt_id" value="<?= $aid ?>">
                                                            <div class="paanyaya-prep-fields" style="margin:0;">
                                                                <label>Delivery result
                                                                    <select name="outcome" required>
                                                                        <option value="">Select a result</option>
                                                                        <option value="Delivered">Delivered to all listed respondents</option>
                                                                        <option value="Not Delivered">Not delivered</option>
                                                                    </select>
                                                                </label>
                                                                <label>Proof image (optional)
                                                                    <input type="file" name="proof_image" accept="image/jpeg,image/png,image/webp">
                                                                </label>
                                                            </div>
                                                            <div class="paanyaya-prep-fields" style="margin:0;">
                                                                <label>Notes (required if unsuccessful)
                                                                    <textarea name="notes" maxlength="2000" rows="2" placeholder="Enter receiver details or reason for failed delivery..."></textarea>
                                                                </label>
                                                            </div>
                                                            <div>
                                                                <button type="submit" class="btn-create paanyaya-record-btn">Record delivery result</button>
                                                            </div>
                                                        </form>
                                                    <?php endif; ?>
                                                </article>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="paanyayaEmptyFiltered" style="display:none; padding:24px; text-align:center; color:#64748b; background:#f8fafc; border:1px dashed #cbd5e1; border-radius:10px; margin-top:12px;">
            No Paanyaya invitations match the active filter or search term.
        </div>

        <div class="paanyaya-pagination-bar" id="paanyayaPaginationBar" <?= $paanyayaCountAll <= $paanyayaPerPage ? 'style="display:none;"' : '' ?>>
            <span id="paanyayaPaginationSummary" class="agap-page-summary">Showing 1–<?= min($paanyayaPerPage, $paanyayaCountAll) ?> of <?= $paanyayaCountAll ?></span>
            <div id="paanyayaPaginationControls" class="agap-pagination-controls"></div>
        </div>
    <?php endif; ?>
</section>

<script>
(() => {
    const table = document.getElementById('paanyayaCasesTable');
    if (!table) return;

    const mainRows = Array.from(table.querySelectorAll('tbody tr.paanyaya-main-row'));
    const tabBtns = Array.from(document.querySelectorAll('.paanyaya-tab-btn'));
    const searchInput = document.getElementById('paanyayaSearchInput');
    const emptyMsg = document.getElementById('paanyayaEmptyFiltered');
    const pagBar = document.getElementById('paanyayaPaginationBar');
    const pagSummary = document.getElementById('paanyayaPaginationSummary');
    const pagControls = document.getElementById('paanyayaPaginationControls');
    const pageSize = <?= (int) $paanyayaPerPage ?>;

    let activeBucket = 'all';
    let currentPage = 1;

    const getExpandRow = (cid) => table.querySelector(`tbody tr.paanyaya-expand-row[data-parent-cid="${cid}"]`);

    const toggleExpand = (mainRow) => {
        const cid = mainRow.dataset.cid;
        const expandRow = getExpandRow(cid);
        const btn = mainRow.querySelector('.paanyaya-expand-btn');
        if (!expandRow) return;
        const isOpen = !expandRow.hidden;
        expandRow.hidden = isOpen;
        mainRow.classList.toggle('is-expanded', !isOpen);
        btn?.classList.toggle('is-expanded', !isOpen);
    };

    mainRows.forEach((row) => {
        row.addEventListener('click', (ev) => {
            if (ev.target.closest('a, input, select, textarea')) return;
            toggleExpand(row);
        });
    });

    const renderView = () => {
        const q = (searchInput?.value || '').trim().toLowerCase();
        const matched = mainRows.filter((row) => {
            const matchBucket = activeBucket === 'all' || row.dataset.bucket === activeBucket;
            const matchQuery = q === '' || (row.dataset.search || '').includes(q);
            return matchBucket && matchQuery;
        });

        const total = matched.length;
        const totalPages = Math.max(1, Math.ceil(total / pageSize));
        currentPage = Math.min(totalPages, Math.max(1, currentPage));
        const start = (currentPage - 1) * pageSize;
        const end = Math.min(total, start + pageSize);
        const visibleSet = new Set(matched.slice(start, end));

        mainRows.forEach((row) => {
            const show = visibleSet.has(row);
            row.style.display = show ? '' : 'none';
            const exp = getExpandRow(row.dataset.cid);
            if (exp) {
                exp.style.display = show ? '' : 'none';
            }
        });

        if (emptyMsg) {
            emptyMsg.style.display = total === 0 ? 'block' : 'none';
        }
        if (pagBar) {
            pagBar.style.display = totalPages > 1 ? 'flex' : 'none';
        }
        if (pagSummary && total > 0) {
            pagSummary.textContent = `Showing ${start + 1}–${end} of ${total}`;
        }
        if (pagControls && totalPages > 1) {
            pagControls.replaceChildren();
            const mkBtn = (label, targetPage, disabled, active) => {
                const b = document.createElement('button');
                b.type = 'button';
                b.className = `agap-page-btn${active ? ' active' : ''}`;
                b.textContent = label;
                b.disabled = disabled;
                if (!disabled && !active) {
                    b.addEventListener('click', () => {
                        currentPage = targetPage;
                        renderView();
                    });
                }
                return b;
            };
            pagControls.appendChild(mkBtn('Prev', currentPage - 1, currentPage <= 1, false));
            for (let p = 1; p <= totalPages; p++) {
                pagControls.appendChild(mkBtn(String(p), p, false, p === currentPage));
            }
            pagControls.appendChild(mkBtn('Next', currentPage + 1, currentPage >= totalPages, false));
        }
    };

    tabBtns.forEach((btn) => {
        btn.addEventListener('click', () => {
            activeBucket = btn.dataset.filter || 'all';
            currentPage = 1;
            tabBtns.forEach((b) => {
                const active = b === btn;
                b.classList.toggle('active', active);
                b.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            renderView();
        });
    });

    searchInput?.addEventListener('input', () => {
        currentPage = 1;
        renderView();
    });

    // Prevent duplicate Paanyaya delivery form submissions
    table.querySelectorAll('form.paanyaya-service-form').forEach((form) => {
        form.addEventListener('submit', (ev) => {
            if (form.dataset.submitting === '1') {
                ev.preventDefault();
                return;
            }
            form.dataset.submitting = '1';
            const btn = form.querySelector('.paanyaya-record-btn');
            if (btn) {
                btn.disabled = true;
                btn.textContent = 'Recording...';
            }
        });
    });

    renderView();
})();
</script>
