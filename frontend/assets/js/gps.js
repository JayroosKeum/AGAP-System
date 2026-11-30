const proofApiUrl = '../../../backend/api/gps/proof-service.php';

function isClerkMonitorOnly() {
    return Number(window.AGAP_USER_ROLE_ID || window.AGAP_SETTINGS?.user_role_id || 0) === 2;
}

function escapeGpsHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function escapeGpsJsArgument(value) {
    return JSON.stringify(String(value ?? ''))
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

async function gpsApi(url) {
    const separator = url.includes('?') ? '&' : '?';

    const response = await fetch(
        `${url}${separator}_t=${Date.now()}`,
        {
            method: 'GET',
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json'
            }
        }
    );

    let data;

    try {
        data = await response.json();
    } catch (error) {
        throw new Error('The server returned an invalid response.');
    }

    if (!response.ok || data.success === false) {
        throw new Error(data.message || 'Unable to load proof-of-service details.');
    }

    return data;
}

function setGpsMessage(message = '', type = 'error') {
    const target = document.getElementById('proofMessage');
    if (!target) return;

    target.textContent = message;
    target.className = message
        ? `proof-message is-visible ${type === 'success' ? 'is-success' : 'is-error'}`
        : 'proof-message';

    if (message && typeof window.agapNotify === 'function') {
        window.agapNotify(message, type === 'success' ? 'success' : 'error', 'Proof of Service');
    }
}

function formatDateTime(value) {
    if (!value) return 'Not recorded';

    const normalized = String(value).includes('T')
        ? String(value)
        : String(value).replace(' ', 'T');

    const date = new Date(normalized);
    if (Number.isNaN(date.getTime())) {
        return String(value);
    }

    return new Intl.DateTimeFormat('en-PH', {
        year: 'numeric',
        month: 'short',
        day: '2-digit',
        hour: 'numeric',
        minute: '2-digit'
    }).format(date);
}

function serviceResultClass(result) {
    const normalized = String(result || '').toLowerCase();
    if (normalized === 'served') return 'badge-served';
    if (normalized === 'not served' || normalized === 'unserved') return 'badge-not-served';
    if (normalized === 'refused') return 'badge-refused';
    if (normalized === 'respondent not found' || normalized === 'address problem') return 'badge-warning';
    return 'badge-other';
}

function serviceStatusClass(status) {
    const normalized = String(status || '').toLowerCase();
    if (normalized === 'served') return 'badge-served';
    if (normalized === 'service failed' || normalized === 'unserved') return 'badge-not-served';
    if (normalized === 'for service' || normalized === 'pending') return 'badge-warning';
    return 'badge-other';
}

function setEmptyState(tableId, colspan, message) {
    const table = document.getElementById(tableId);
    if (!table) return;

    table.innerHTML = `
        <tr>
            <td colspan="${colspan}" class="empty-state" style="padding: 30px; text-align: center; color: #94a3b8;">
                ${escapeGpsHtml(message)}
            </td>
        </tr>
    `;
}

function pluralize(count, singular, plural = `${singular}s`) {
    return `${count} ${count === 1 ? singular : plural}`;
}

function updateCounts(noticeCount = 0, historyCount = 0) {
    const notices = document.getElementById('noticeCount');
    const history = document.getElementById('historyCount');
    if (notices) notices.textContent = pluralize(noticeCount, 'notice');
    if (history) history.textContent = pluralize(historyCount, 'attempt');
}

function resetCaseView() {
    activeExpandedCaseId = null;
    updateCounts(0, 0);
}

/* ==========================================================================
   State Management & Metrics (Tasks 1, 2, 3, 8)
   ========================================================================== */

let allLoadedSummonCases = [];
let filteredSummonCases = [];
let activeFilterTab = 'all'; // 'all' | 'pending' | 'cfa_ready'
let activeExpandedCaseId = null;
let summonPageSize = Number(document.getElementById('summonPageSize')?.value || 10) || 10;
let currentSummonPage = 1;
let activeSummonSortKey = 'hearing_date';
let activeSummonSortDir = 'asc';

function isCasePending(item) {
    const compStatus = String(item.complainant_service_status || 'Pending');
    const compServed = compStatus.startsWith('Served');
    const respServed = String(item.respondent_service_status || '').startsWith('Served');
    if (!item.is_paanyaya) {
        return !compServed || (!respServed && !isCaseCfaReady(item));
    }
    const respFailed = Number(item.respondent_failed_attempts || 0);

    // Pending delivery if either party's service obligation is incomplete
    const maxAttempts = Number(window.AGAP_SETTINGS?.summons_max_attempts || 6);
    return (!compServed) || (!respServed && respFailed < maxAttempts);
}

function isCaseCfaReady(item) {
    return !item?.is_paanyaya && Boolean(item?.cfa_eligibility?.eligible);
}

function updateSummaryMetrics() {
    const total = allLoadedSummonCases.length;
    const pendingCount = allLoadedSummonCases.filter(isCasePending).length;
    const servedCount = allLoadedSummonCases.filter(c => !isCasePending(c) && !isCaseCfaReady(c)).length;

    // Filter Tab Count Badges
    const countAll = document.getElementById('countAllCases');
    const countPending = document.getElementById('countPendingDelivery');
    const countServed = document.getElementById('countServedDelivery');

    if (countAll) countAll.textContent = total;
    if (countPending) countPending.textContent = pendingCount;
    if (countServed) countServed.textContent = servedCount;
}

function setProofFilter(filterKey) {
    activeFilterTab = (filterKey === 'pending' || filterKey === 'served' || filterKey === 'cfa_ready') ? filterKey : 'all';

    // Update Tab Buttons UI
    document.querySelectorAll('.proof-tab-btn').forEach(btn => {
        const isMatch = (btn.dataset.filter === activeFilterTab) ||
            (activeFilterTab === 'all' && btn.id === 'tabFilterAll') ||
            (activeFilterTab === 'pending' && btn.id === 'tabFilterPending') ||
            (activeFilterTab === 'served' && btn.id === 'tabFilterServed');
        btn.classList.toggle('active', isMatch);
        btn.setAttribute('aria-selected', isMatch ? 'true' : 'false');
    });

    currentSummonPage = 1;
    applySummonFilterAndRender();
}
window.setProofFilter = setProofFilter;

function setupProofFilterTabs() {
    document.querySelectorAll('.proof-tab-btn').forEach(btn => {
        if (btn.dataset.filterBound) return;
        btn.dataset.filterBound = '1';
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            const filter = btn.dataset.filter || (btn.id === 'tabFilterPending' ? 'pending' : (btn.id === 'tabFilterServed' ? 'served' : 'all'));
            setProofFilter(filter);
        });
    });
}

function sortSummonCases(cases, key, dir) {
    const mult = (dir === 'asc') ? 1 : -1;
    cases.sort((a, b) => {
        switch (key) {
            case 'kp_number':
            case 'case_no': {
                const noA = String(a.case_number || a.case_id || '').toLowerCase();
                const noB = String(b.case_number || b.case_id || '').toLowerCase();
                if (!noA && noB) return 1;
                if (!noA && !noB) return -1;
                return noA.localeCompare(noB, undefined, { numeric: true, sensitivity: 'base' }) * mult;
            }
            case 'complainant': {
                const cA = String(a.complainant_names || '').toLowerCase();
                const cB = String(b.complainant_names || '').toLowerCase();
                if (!cA && cB) return 1;
                if (cA && !cB) return -1;
                return cA.localeCompare(cB) * mult;
            }
            case 'respondent': {
                const rA = String(a.respondent_names || '').toLowerCase();
                const rB = String(b.respondent_names || '').toLowerCase();
                if (!rA && rB) return 1;
                if (rA && !rB) return -1;
                return rA.localeCompare(rB) * mult;
            }
            case 'hearing_date': {
                const dA = a.hearing_date ? new Date(String(a.hearing_date).replace(' ', 'T')).getTime() : 0;
                const dB = b.hearing_date ? new Date(String(b.hearing_date).replace(' ', 'T')).getTime() : 0;
                if (!dA && dB) return 1;
                if (dA && !dB) return -1;
                if (dA === dB) {
                    return (Number(b.case_id || 0) - Number(a.case_id || 0)) * mult;
                }
                return (dA - dB) * mult;
            }
            case 'service_status': {
                const getStatusWeight = (item) => {
                    if (isCaseCfaReady(item)) return 1;
                    if (isCasePending(item)) return 2;
                    return 3; // Served
                };
                const wA = getStatusWeight(a);
                const wB = getStatusWeight(b);
                if (wA !== wB) return (wA - wB) * mult;
                return (Number(b.case_id || 0) - Number(a.case_id || 0)) * mult;
            }
            default:
                return 0;
        }
    });
}

function updateSummonSortHeadersUI() {
    const headers = document.querySelectorAll('#casesNeedingSummonsSection .sortable-th');
    headers.forEach(th => {
        const key = th.dataset.sortKey;
        const ind = document.getElementById(`sortInd_summon_${key}`);
        th.classList.remove('sort-active-asc', 'sort-active-desc');

        if (key === activeSummonSortKey) {
            th.classList.add(`sort-active-${activeSummonSortDir}`);
            if (ind) ind.textContent = (activeSummonSortDir === 'asc') ? '▲' : '▼';
        } else {
            if (ind) ind.textContent = '⇅';
        }
    });
}

function setupSummonTableSorting() {
    const headers = document.querySelectorAll('#casesNeedingSummonsSection .sortable-th');
    headers.forEach(th => {
        if (th.dataset.sortBound) return;
        th.dataset.sortBound = '1';

        th.addEventListener('click', () => {
            const key = th.dataset.sortKey;
            if (!key) return;

            if (activeSummonSortKey === key) {
                activeSummonSortDir = (activeSummonSortDir === 'asc') ? 'desc' : 'asc';
            } else {
                activeSummonSortKey = key;
                activeSummonSortDir = (key === 'kp_number') ? 'desc' : 'asc';
            }

            updateSummonSortHeadersUI();
            const sortSelect = document.getElementById('summonSortSelect');
            if (sortSelect) {
                const candidate = `${activeSummonSortKey}:${activeSummonSortDir}`;
                if (sortSelect.querySelector(`option[value="${candidate}"]`)) {
                    sortSelect.value = candidate;
                }
            }
            currentSummonPage = 1;
            applySummonFilterAndRender();
        });
    });
}

function renderSummonPaginationControls(total, totalPages, startIdx, endIdx) {
    const paginationContainer = document.getElementById('summonPagination');
    const paginationSummary = document.getElementById('summonPaginationSummary');
    const paginationControls = document.getElementById('summonPaginationControls');

    if (!paginationContainer || !paginationSummary || !paginationControls) return;

    if (total === 0) {
        paginationContainer.style.display = 'none';
        return;
    }

    paginationContainer.style.display = 'flex';
    const firstNum = total > 0 ? (startIdx + 1) : 0;
    const summaryText = `Showing ${firstNum}–${endIdx} of ${total} case${total === 1 ? '' : 's'}`;
    paginationSummary.textContent = summaryText;

    paginationControls.replaceChildren();

    const createBtn = (label, pageNum, disabled = false, current = false, ariaLabel = '') => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `agap-page-btn${current ? ' is-active' : ''}`;
        btn.textContent = label;
        btn.disabled = disabled;
        if (ariaLabel) btn.setAttribute('aria-label', ariaLabel);
        if (current) btn.setAttribute('aria-current', 'page');
        btn.addEventListener('click', () => {
            if (currentSummonPage !== pageNum && !disabled) {
                currentSummonPage = pageNum;
                renderSummonCasesTable(filteredSummonCases);
                const tableWrap = document.getElementById('casesNeedingSummonsSection');
                if (tableWrap) {
                    tableWrap.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            }
        });
        return btn;
    };

    if (totalPages <= 1) {
        paginationControls.appendChild(createBtn('‹', 1, true, false, 'Previous page'));
        paginationControls.appendChild(createBtn('1', 1, false, true));
        paginationControls.appendChild(createBtn('›', 1, true, false, 'Next page'));
        return;
    }

    // Previous button
    paginationControls.appendChild(createBtn('‹', currentSummonPage - 1, currentSummonPage <= 1, false, 'Previous page'));

    // Numeric buttons with ellipsis if many pages
    const maxButtons = 5;
    let startPage = Math.max(1, currentSummonPage - Math.floor(maxButtons / 2));
    let endPage = Math.min(totalPages, startPage + maxButtons - 1);
    if (endPage - startPage < maxButtons - 1) {
        startPage = Math.max(1, endPage - maxButtons + 1);
    }

    if (startPage > 1) {
        paginationControls.appendChild(createBtn('1', 1, false, currentSummonPage === 1));
        if (startPage > 2) {
            const ellipsis = document.createElement('span');
            ellipsis.className = 'agap-page-ellipsis';
            ellipsis.textContent = '…';
            paginationControls.appendChild(ellipsis);
        }
    }

    for (let p = startPage; p <= endPage; p++) {
        paginationControls.appendChild(createBtn(String(p), p, false, p === currentSummonPage));
    }

    if (endPage < totalPages) {
        if (endPage < totalPages - 1) {
            const ellipsis = document.createElement('span');
            ellipsis.className = 'agap-page-ellipsis';
            ellipsis.textContent = '…';
            paginationControls.appendChild(ellipsis);
        }
        paginationControls.appendChild(createBtn(String(totalPages), totalPages, false, currentSummonPage === totalPages));
    }

    // Next button
    paginationControls.appendChild(createBtn('›', currentSummonPage + 1, currentSummonPage >= totalPages, false, 'Next page'));
}

function applySummonFilterAndRender() {
    const searchInput = document.getElementById('summonCaseSearch');
    const query = searchInput ? searchInput.value.trim().toLowerCase() : '';
    const noticeType = document.getElementById('summonNoticeTypeFilter')?.value || '';
    const clearBtn = document.getElementById('clearSummonSearch');
    const resetBtn = document.getElementById('resetSummonFilters');
    const activeDot = document.getElementById('summonFilterActiveDot');

    if (clearBtn) clearBtn.style.display = query ? 'block' : 'none';
    const hasCustomSort = activeSummonSortKey !== 'hearing_date' || activeSummonSortDir !== 'asc';
    if (activeDot) activeDot.style.display = (noticeType || hasCustomSort) ? 'inline-block' : 'none';
    if (resetBtn) resetBtn.style.display = (query || noticeType || hasCustomSort || activeFilterTab !== 'all') ? 'inline-block' : 'none';

    let list = [...allLoadedSummonCases];

    // Apply Filter Tab
    if (activeFilterTab === 'pending') {
        list = list.filter(isCasePending);
    } else if (activeFilterTab === 'served') {
        list = list.filter(item => !isCasePending(item) && !isCaseCfaReady(item));
    } else if (activeFilterTab === 'cfa_ready') {
        list = list.filter(isCaseCfaReady);
    }

    // Exclude informal Paanyaya rows from Formal Summons table and filter strictly by Formal Summons stage
    list = list.filter(item => !item.is_paanyaya);
    if (noticeType) {
        list = list.filter((item) => {
            const ht = String(item.hearing_type || '').toLowerCase();
            if (noticeType === 'mediation') return ht.includes('mediation') || ht.includes('initial');
            if (noticeType === 'conciliation') return ht.includes('conciliation');
            if (noticeType === 'show_cause') return ht.includes('show cause');
            return true;
        });
    }

    // Apply Search Query
    if (query) {
        list = list.filter((item) => {
            const kp = String(item.case_number || '').toLowerCase();
            const comp = String(item.complainant_names || '').toLowerCase();
            const resp = String(item.respondent_names || '').toLowerCase();
            const title = String(item.complaint_title || '').toLowerCase();
            const cno = String(item.complaint_number || '').toLowerCase();
            const date = String(item.hearing_date || '').toLowerCase();
            return kp.includes(query) || comp.includes(query) || resp.includes(query) || title.includes(query) || cno.includes(query) || date.includes(query);
        });
    }

    filteredSummonCases = list;
    sortSummonCases(filteredSummonCases, activeSummonSortKey, activeSummonSortDir);
    renderSummonCasesTable(filteredSummonCases);
}

function renderTableServiceStatus(item) {
    if (isCaseCfaReady(item)) {
        return `<span class="service-status-pill badge-cfa-ready" title="${escapeGpsHtml(item.cfa_eligibility.reason || '')}">CFA Ready</span>`;
    }

    if (item && item.is_paanyaya) {
        const respServed = String(item.respondent_service_status || '').startsWith('Served');
        const respFailCount = Number(item.respondent_failed_attempts || 0);
        const stageLabel = escapeGpsHtml(item.paanyaya_stage_type || 'Paanyaya');
        if (respServed) {
            return `<span class="service-status-pill badge-served-mini" style="font-weight:700;">Delivered (${stageLabel})</span>`;
        }
        const maxPaanyayaAtt = Number(window.AGAP_SETTINGS?.paanyaya_max_attempts || 6);
        if (respFailCount >= maxPaanyayaAtt) {
            return `<span class="service-status-pill badge-failed-mini">${maxPaanyayaAtt} Attempts Exhausted (${stageLabel})</span>`;
        }
        const currentAtt = Math.min(maxPaanyayaAtt, respFailCount + 1);
        return `<span class="service-status-pill badge-pending-mini">Pending (${stageLabel} - Att. ${currentAtt} of ${maxPaanyayaAtt})</span>`;
    }

    const compStatus = String(item.complainant_service_status || 'Pending');
    const respStatus = String(item.respondent_service_status || 'Pending');
    const compServed = compStatus.startsWith('Served');
    const respServed = respStatus.startsWith('Served');

    if (compServed && respServed) {
        return `<span class="service-status-pill badge-served-mini" style="font-weight:700;">Both Parties Served</span>`;
    }

    let compPill = '';
    if (compServed) {
        compPill = `<span class="service-status-pill badge-served-mini">Comp: Served</span>`;
    } else if (compStatus === 'Unserved') {
        compPill = `<span class="service-status-pill badge-failed-mini">Comp: Unserved</span>`;
    } else {
        compPill = `<span class="service-status-pill badge-pending-mini">Comp: Pending</span>`;
    }

    let respPill = '';
    const respAttCount = Number(item.respondent_total_attempts || 1);
    const respFailCount = Number(item.respondent_failed_attempts || 0);

    if (respServed) {
        respPill = `<span class="service-status-pill badge-served-mini">Resp: Served</span>`;
    } else if (respStatus === 'Unserved') {
        respPill = `<span class="service-status-pill badge-failed-mini">Resp: Unserved (Att. ${respFailCount || respAttCount})</span>`;
    } else {
        respPill = `<span class="service-status-pill badge-pending-mini">Resp: Pending (Att. ${respAttCount})</span>`;
    }

    return `<div class="service-status-dual">${compPill}${respPill}</div>`;
}

function renderSummonCasesTable(cases) {
    const tbody = document.getElementById('casesNeedingSummonsTable');
    const paginationContainer = document.getElementById('summonPagination');
    const paginationSummary = document.getElementById('summonPaginationSummary');
    const paginationControls = document.getElementById('summonPaginationControls');

    const total = cases.length;
    if (!tbody) return;

    if (!total) {
        let emptyDesc = 'No cases match the selected search or filter criteria.';
        if (activeFilterTab === 'pending') {
            emptyDesc = 'Great news! There are currently no pending summons deliveries awaiting service.';
        } else if (activeFilterTab === 'served') {
            emptyDesc = 'No fully served cases found matching your criteria.';
        }
        tbody.innerHTML = `
            <tr>
                <td colspan="6" class="empty-state" style="padding: 40px 16px; text-align: center; color: #64748b;">
                    
                    <div style="font-weight: 700; color: #1e293b; font-size: 0.95rem; margin-bottom: 4px;">No cases found</div>
                    <div style="font-size: 0.85rem; color: #64748b; max-width: 420px; margin: 0 auto;">${escapeGpsHtml(emptyDesc)}</div>
                    ${activeFilterTab !== 'all' ? '<button type="button" class="btn-secondary" style="margin-top: 14px; padding: 6px 14px; border-radius: 6px; font-size: 0.82rem; cursor: pointer; border: 1px solid #cbd5e1; background: #fff;" onclick="setProofFilter(\'all\')">View All Cases</button>' : ''}
                </td>
            </tr>
        `;
        if (paginationContainer) paginationContainer.style.display = 'none';
        if (paginationSummary) paginationSummary.textContent = 'Showing 0 cases';
        if (paginationControls) paginationControls.replaceChildren();
        return;
    }

    const totalPages = Math.ceil(total / summonPageSize) || 1;
    if (currentSummonPage > totalPages) currentSummonPage = totalPages;
    if (currentSummonPage < 1) currentSummonPage = 1;

    const startIdx = (currentSummonPage - 1) * summonPageSize;
    const endIdx = Math.min(startIdx + summonPageSize, total);
    const pageSlice = cases.slice(startIdx, endIdx);

    const rowsHtml = [];
    pageSlice.forEach((item) => {
        const caseId = Number(item.case_id);
        const isExpanded = String(caseId) === String(activeExpandedCaseId);
        const kpNumberRaw = item.case_number || item.complaint_number || (item.case_id ? `Case #${item.case_id}` : 'N/A');
        const userRoleId = Number(window.AGAP_USER_ROLE_ID || window.AGAP_SETTINGS?.user_role_id || 0);
        const canAccessCaseDetails = userRoleId !== 4; // Summons server (Role 4) cannot access full case details

        let kpNumber;
        if (canAccessCaseDetails) {
            const caseDetailsUrl = item.complaint_id
                ? `../complaints/complaint-details.php?id=${encodeURIComponent(item.complaint_id)}${item.is_paanyaya ? '&tab=paanyaya' : ''}`
                : `../cases/case-details.php?id=${encodeURIComponent(item.case_id)}`;

            const kpLinkHtml = `<a href="${caseDetailsUrl}" class="agap-rec-id-text case-kp-link" onclick="event.stopPropagation();" title="View case details for ${escapeGpsHtml(kpNumberRaw)}">${escapeGpsHtml(kpNumberRaw)}</a>`;

            kpNumber = item.is_paanyaya
                ? `<div style="display:inline-flex; align-items:center; gap:6px; flex-wrap:wrap;">${kpLinkHtml}<span class="agap-pill-badge is-emerald" style="padding:1px 7px; font-size:0.7rem;">${escapeGpsHtml(item.paanyaya_stage_type || item.hearing_type || 'Paanyaya')}</span></div>`
                : kpLinkHtml;
        } else {
            kpNumber = item.is_paanyaya
                ? `<div style="display:inline-flex; align-items:center; gap:6px; flex-wrap:wrap;"><span class="agap-rec-id-text">${escapeGpsHtml(kpNumberRaw)}</span><span class="agap-pill-badge is-emerald" style="padding:1px 7px; font-size:0.7rem;">${escapeGpsHtml(item.paanyaya_stage_type || item.hearing_type || 'Paanyaya')}</span></div>`
                : `<span class="agap-rec-id-text">${escapeGpsHtml(kpNumberRaw)}</span>`;
        }
        const getGpsInitials = (rawName) => {
            const words = String(rawName || '').trim().split(/[\s,]+/).filter(Boolean);
            if (!words.length) return 'N';
            if (words.length === 1) return words[0].slice(0, 2).toUpperCase();
            return (words[0][0] + words[words.length - 1][0]).toUpperCase();
        };
        const complainant = item.complainant_names || 'Not recorded';
        const respondent = item.respondent_names || 'Not recorded';
        const hearingDate = item.hearing_date
            ? `
                <div style="font-weight: 600; color: #0f172a; font-size: 0.85rem;">
                    ${escapeGpsHtml(formatDateTime(item.hearing_date))}
                </div>
                ${item.hearing_type ? `<span class="agap-pill-badge is-blue" style="padding: 1px 7px; font-size: 0.7rem; margin-top: 3px;">${escapeGpsHtml(item.hearing_type)}</span>` : ''}
            `
            : '<span style="color: #94a3b8; font-style: italic; font-size: 0.84rem;">Pending schedule</span>';

        const iconToneClass = item.is_paanyaya ? 'is-amber' : '';

        // Main Case Row
        rowsHtml.push(`
            <tr id="case-row-${caseId}" class="case-main-row ${isExpanded ? 'is-expanded' : ''}" onclick="toggleExpandCase(${caseId}, event)">
                <td class="cell-expand" style="text-align: center;">
                    <button type="button" class="row-expand-btn ${isExpanded ? 'is-expanded' : ''}" aria-label="${isExpanded ? 'Collapse' : 'Expand'} details for ${escapeGpsHtml(kpNumberRaw)}" onclick="toggleExpandCase(${caseId}, event)">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                            <polyline points="9 18 15 12 9 6"></polyline>
                        </svg>
                    </button>
                </td>
                <td class="cell-kp">
                    <div class="agap-rec-id-wrap">
                        <span class="agap-rec-icon ${iconToneClass}">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
                        </span>
                        <div>
                            ${kpNumber}
                            ${item.complaint_title ? `<span class="agap-person-sub case-row-subtitle" title="${escapeGpsHtml(item.complaint_title)}">${escapeGpsHtml(item.complaint_title)}</span>` : ''}
                        </div>
                    </div>
                </td>
                <td class="party-name-cell cell-complainant">
                    <span class="mobile-cell-label">Complainant</span>
                    <span class="mobile-cell-val">
                        <div class="agap-person-cell">
                            <span class="agap-person-avatar">${escapeGpsHtml(getGpsInitials(complainant))}</span>
                            <div class="agap-person-meta">
                                <span class="agap-person-name">${escapeGpsHtml(complainant)}</span>
                            </div>
                        </div>
                    </span>
                </td>
                <td class="party-name-cell cell-respondent">
                    <span class="mobile-cell-label">Respondent</span>
                    <span class="mobile-cell-val">
                        <div class="agap-person-cell">
                            <span class="agap-person-avatar is-respondent">${escapeGpsHtml(getGpsInitials(respondent))}</span>
                            <div class="agap-person-meta">
                                <span class="agap-person-name">${escapeGpsHtml(respondent)}</span>
                            </div>
                        </div>
                    </span>
                </td>
                <td class="cell-hearing">
                    <span class="mobile-cell-label">Hearing</span>
                    <span class="mobile-cell-val">${hearingDate}</span>
                </td>
                <td class="cell-status">
                    <span class="mobile-cell-label">Status</span>
                    <div class="mobile-cell-val mobile-status-wrap">
                        ${renderTableServiceStatus(item)}
                    </div>
                </td>
            </tr>
        `);

        // Inline Expanded Row Details (Tasks 3, 4, 5)
        if (isExpanded) {
            rowsHtml.push(`
                <tr id="expanded-row-${caseId}" class="expanded-row-container">
                    <td colspan="6" class="expanded-row-cell">
                        <div id="expanded-content-${caseId}" class="expanded-inline-panel">
                        ${window.agapSkeleton?.block(4) || '<div style="padding: 24px; text-align: center; color: #64748b;">Loading case service records...</div>'}
                        </div>
                    </td>
                </tr>
            `);
        }
    });

    tbody.innerHTML = rowsHtml.join('');
    renderSummonPaginationControls(total, totalPages, startIdx, endIdx);

    // If an expanded row is rendered, fetch and populate its details
    if (activeExpandedCaseId) {
        renderExpandedCaseView(activeExpandedCaseId);
    }
}

function toggleExpandCase(caseId, event) {
    if (event) event.stopPropagation();
    if (!caseId) return;

    const strId = String(caseId);
    if (activeExpandedCaseId === strId) {
        // Collapse
        activeExpandedCaseId = null;
    } else {
        // Expand
        activeExpandedCaseId = strId;

        // Switch to case's page if not on it
        const foundIdx = filteredSummonCases.findIndex(item => Number(item.case_id) === Number(caseId));
        if (foundIdx !== -1) {
            const targetPage = Math.floor(foundIdx / summonPageSize) + 1;
            if (targetPage !== currentSummonPage) {
                currentSummonPage = targetPage;
            }
        }
    }

    renderSummonCasesTable(filteredSummonCases);

    if (activeExpandedCaseId) {
        const row = document.getElementById(`case-row-${caseId}`);
        if (row) {
            row.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }
}
window.toggleExpandCase = toggleExpandCase;

function selectSummonCase(caseId) {
    if (!caseId) return;
    toggleExpandCase(caseId);
}
window.selectSummonCase = selectSummonCase;

/* ==========================================================================
   Task 4 & 5: Expanded Row Details & Horizontal Attempt Stepper
   ========================================================================== */

let expandedRenderSeq = 0;
async function renderExpandedCaseView(caseId) {
    const container = document.getElementById(`expanded-content-${caseId}`);
    if (!container) return;
    const mySeq = ++expandedRenderSeq;

    try {
        const currentCaseItem = allLoadedSummonCases.find(c => Number(c.case_id) === Number(caseId)) || {};
        const urlParams = new URLSearchParams(window.location.search);
        const urlHearingId = urlParams.get('hearing_id');
        const hearingIdToUse = (urlHearingId && Number(urlHearingId) > 0) ? urlHearingId : currentCaseItem.hearing_id;
        const targetHearingParam = hearingIdToUse ? `&hearing_id=${encodeURIComponent(hearingIdToUse)}` : '';
        const targetStageParam = (currentCaseItem.hearing_type || currentCaseItem.case_status) ? `&stage=${encodeURIComponent(currentCaseItem.hearing_type || currentCaseItem.case_status)}` : '';
        const result = await gpsApi(`${proofApiUrl}?case_id=${encodeURIComponent(caseId)}&mode=deliveries${targetHearingParam}${targetStageParam}`);
        if (mySeq !== expandedRenderSeq || String(activeExpandedCaseId) !== String(caseId)) return;
        const data = result.data || {};

        if (!data.has_hearings || !Array.isArray(data.hearings) || data.hearings.length === 0) {
            container.innerHTML = `
                <div style="padding: 24px; text-align: center; color: #64748b; background: #fff; border: 1px dashed #cbd5e1; border-radius: 8px;">
                    <div style="font-size: 1.1rem; font-weight: 600; color: #1e293b; margin-bottom: 4px;">No Scheduled Hearings Found</div>
                    <p style="margin: 0; font-size: 0.86rem;">No hearing has been scheduled yet for this case. Issue a summons/notice to establish hearing date and delivery tracking.</p>
                </div>
            `;
            return;
        }

        const activeHearing = (urlHearingId && Number(urlHearingId) > 0)
            ? (data.hearings.find(h => Number(h.hearing_id) === Number(urlHearingId)) || data.hearings[0])
            : data.hearings[0];
        window.activeExpandedHearingData = activeHearing;
        if (activeHearing.replacement_notices?.length) {
            const rows = activeHearing.replacement_notices;
            const awaitingRecipients = rows.filter(n => !n.is_superseded && n.delivery_status !== 'Superseded' && n.is_latest_for_recipient !== false && !String(n.delivery_status || '').startsWith('Served'));
            const awaitingBannerHtml = awaitingRecipients.length
                ? `<div style="margin: 8px 0 12px; padding: 10px 12px; border-radius: 8px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: 0.84rem;">
                        <strong>Waiting for service (${awaitingRecipients.length}):</strong>
                        ${awaitingRecipients.map(n => `${escapeGpsHtml(n.notice_recipient)} (${escapeGpsHtml(n.party_type)}) — ${escapeGpsHtml(n.next_action || 'Log Officer Return')}`).join(' · ')}
                   </div>`
                : `<div style="margin: 8px 0 12px; padding: 10px 12px; border-radius: 8px; background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; font-size: 0.84rem;">
                        All active recipient notices for this hearing have been verified as served.
                   </div>`;

            container.innerHTML = `
                <div class="delivery-card">
                    <h3>Rescheduled hearing notices</h3>
                    <p>${escapeGpsHtml(activeHearing.service_notice)}</p>
                    ${awaitingBannerHtml}
                    <ul class="paanyaya-prep-list">
                        ${rows.map(notice => {
                            const isSuperseded = Boolean(notice.is_superseded || notice.delivery_status === 'Superseded');
                            const isPriorArchived = !isSuperseded && notice.is_latest_for_recipient === false;
                            const isReadOnly = isSuperseded || isPriorArchived;
                            const attemptLabel = Number(notice.attempt_number || 1);
                            const usedAttempts = Number(notice.attempts_used || attemptLabel);
                            const maxAttempts = Number(notice.max_attempts || 6);
                            const statusLabel = isSuperseded
                                ? 'Superseded (Read-Only)'
                                : (isPriorArchived
                                    ? `${notice.delivery_status} · Attempt #${attemptLabel} (Preserved)`
                                    : `${notice.delivery_status} · Attempt #${attemptLabel}/${maxAttempts}`);
                            return `
                            <li>
                                <div>
                                    <strong>${escapeGpsHtml(notice.notice_recipient)}</strong>
                                    · ${escapeGpsHtml(notice.party_type)} · ${escapeGpsHtml(notice.form_type)}
                                    <div>${escapeGpsHtml(formatDateTime(notice.appointment_at))} · <strong>${escapeGpsHtml(statusLabel)}</strong></div>
                                    ${notice.next_action && !isPriorArchived ? `<div style="font-size: 0.8rem; color: #475569; margin-top: 2px;">Next step: ${escapeGpsHtml(notice.next_action)}</div>` : ''}
                                    ${notice.unserved_reason && notice.delivery_status === 'Unserved' ? `<div style="font-size: 0.78rem; color: #991b1b;">Reason: ${escapeGpsHtml(notice.unserved_reason)}${notice.remarks ? ` — ${escapeGpsHtml(notice.remarks)}` : ''}</div>` : ''}
                                </div>
                                <div style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                                    <a href="../../../backend/api/documents/kp-form.php?document_id=${Number(notice.document_id)}" target="_blank" rel="noopener">Preview notice</a>
                                    <a href="../../../backend/api/documents/kp-form.php?document_id=${Number(notice.document_id)}&amp;pdf=1" target="_blank" rel="noopener">Open printable PDF</a>
                                    ${notice.proof_file_path ? `<a href="../../../${escapeGpsHtml(notice.proof_file_path)}" target="_blank" rel="noopener">View proof</a>` : ''}
                                    ${(isReadOnly || isClerkMonitorOnly()) ? '' : `<button type="button" class="btn-log-return" data-replacement-return="${Number(notice.delivery_id)}">${notice.delivery_status === 'Pending' ? 'Log return' : 'Edit return'}</button>`}
                                    ${(!isReadOnly && notice.can_retry) ? `<button type="button" class="btn-create" data-replacement-retry="${Number(notice.delivery_id)}" style="font-size: 0.78rem; padding: 5px 10px;">Retry delivery (Attempt ${usedAttempts + 1}/${maxAttempts})</button>` : ''}
                                </div>
                            </li>
                            `;
                        }).join('')}
                    </ul>
                </div>`;
            container.querySelectorAll('[data-replacement-return]').forEach(button => {
                button.addEventListener('click', () => {
                    const notice = rows.find(row => Number(row.delivery_id) === Number(button.dataset.replacementReturn));
                    if (!notice || notice.is_superseded || notice.delivery_status === 'Superseded' || notice.is_latest_for_recipient === false) return;
                    openOfficerReturnModal(
                        notice.party_type,
                        Number(notice.resident_id),
                        Number(notice.hearing_id || activeHearing.hearing_id),
                        caseId,
                        notice.delivery_status,
                        notice.recipient_name || notice.notice_recipient,
                        notice.relationship || notice.recipient_relationship || '',
                        notice.remarks || '',
                        notice.unserved_reason || '',
                        Number(notice.attempt_number || 1),
                        Number(notice.delivery_id),
                        notice
                    );
                });
            });
            container.querySelectorAll('[data-replacement-retry]').forEach(button => {
                button.addEventListener('click', async () => {
                    const notice = rows.find(row => Number(row.delivery_id) === Number(button.dataset.replacementRetry));
                    if (!notice || !notice.can_retry) return;
                    const nextNum = Number(notice.attempts_used || notice.attempt_number || 1) + 1;
                    if (!window.confirm(`Initiate delivery retry (Attempt #${nextNum}) for ${notice.notice_recipient}? The previous unserved return and proof will be preserved.`)) {
                        return;
                    }
                    const origHtml = button.innerHTML;
                    button.disabled = true;
                    button.textContent = 'Retrying...';
                    try {
                        const fd = new FormData();
                        fd.set('action', 'next_attempt');
                        fd.set('case_id', String(caseId));
                        fd.set('hearing_id', String(notice.hearing_id || activeHearing.hearing_id));
                        fd.set('party_type', String(notice.party_type || 'Respondent'));
                        if (notice.resident_id) fd.set('resident_id', String(notice.resident_id));
                        fd.set('delivery_id', String(notice.delivery_id));

                        const res = await fetch('../../../backend/api/gps/proof-service.php', {
                            method: 'POST',
                            body: fd,
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json' }
                        });
                        const result = await res.json();
                        if (!res.ok || !result.success) {
                            throw new Error(result.message || 'Failed to initiate delivery retry.');
                        }
                        window.agapNotify?.(result.message || 'Delivery retry initiated.', 'success', 'Delivery Retry');
                        await loadCases();
                        if (activeExpandedCaseId) {
                            await renderExpandedCaseView(activeExpandedCaseId);
                        }
                    } catch (err) {
                        window.agapNotify?.(err.message || 'Unable to initiate retry.', 'error', 'Retry Failed');
                        button.disabled = false;
                        button.innerHTML = origHtml;
                    }
                });
            });
            return;
        }
        const isPaanyayaCase = Boolean(currentCaseItem.is_paanyaya || activeHearing.is_paanyaya);
        const isConciliation = (activeHearing.hearing_type === 'Conciliation' || currentCaseItem.case_status === 'Conciliation');
        const canAccessCaseDetails = Number(window.AGAP_USER_ROLE_ID || window.AGAP_SETTINGS?.user_role_id || 0) !== 4;
        const caseDetailsUrl = currentCaseItem.complaint_id
            ? `../complaints/complaint-details.php?id=${encodeURIComponent(currentCaseItem.complaint_id)}&tab=mediation`
            : `../cases/case-details.php?id=${encodeURIComponent(caseId)}`;
        const viewCaseActionHtml = canAccessCaseDetails ? `
            <a href="${caseDetailsUrl}" class="btn-secondary" style="font-size: 0.82rem; padding: 6px 12px; text-decoration: none; display: inline-flex; align-items: center; gap: 5px;">
                View Case &rarr;
            </a>
        ` : '';
        const deliveries = activeHearing.deliveries || [];
        const respAttempts = activeHearing.respondent_attempts || [];
        const compAttempts = activeHearing.complainant_attempts || [];

        const maxAllowedAttempts = isPaanyayaCase
            ? Number(activeHearing.max_attempts || window.AGAP_SETTINGS?.paanyaya_max_attempts || 6)
            : Number(activeHearing.max_attempts || window.AGAP_SETTINGS?.summons_max_attempts || 6);

        const cfaElig = data.cfa_eligibility || currentCaseItem.cfa_eligibility || {};
        const deliveryEligibility = activeHearing.delivery_eligibility || {};
        const failedCount = Number(deliveryEligibility.failed_count || 0);
        const isCfaEligible = Boolean(cfaElig.eligible);

        const kpNumber = currentCaseItem.case_number || `Case #${caseId}`;
        const complaintTitle = currentCaseItem.complaint_title || 'Barangay Grievance Case';
        const hearingDateFormatted = activeHearing.hearing_date ? formatDateTime(activeHearing.hearing_date) : `${activeHearing.hearing_type || 'Hearing'} Session`;
        const venue = activeHearing.venue || 'Barangay Tumana Lupon Office';
        const ordinals = ['', '1st', '2nd', '3rd', '4th', '5th', '6th', '7th'];

        // 1. Complainant Party Details & Status
        const compDeliv = deliveries.find(d => d.party_type === 'Complainant') || activeHearing.complainant_delivery || null;
        const compProfile = compDeliv?.party_profile || (compAttempts[0]?.party_profile) || {};
        const compName = compDeliv?.recipient_name || compProfile.resident_name || (compAttempts[0]?.recipient_name) || currentCaseItem.complainant_names || 'Complainant';
        const compResidentId = compDeliv?.resident_id || compProfile.resident_id || (compAttempts[0]?.resident_id) || 0;

        const isMediation = (activeHearing.hearing_type === 'Mediation');
        const anyCompServed = compAttempts.some(a => a.is_served) || Boolean(compDeliv?.delivery_status && compDeliv.delivery_status !== 'Pending' && compDeliv.delivery_status.startsWith('Served'));
        const compFailedCount = compAttempts.filter(a => a.is_failed).length;
        const canNextComp = Boolean(activeHearing.can_initiate_next_comp_attempt);
        const nextCompNum = activeHearing.next_comp_attempt_number || (compAttempts.length + 1);
        const nextCompOrd = ordinals[nextCompNum] || nextCompNum + 'th';
        const activePendingComp = compAttempts.find(a => a.is_pending) || null;
        const targetCompAttemptForReturn = activePendingComp || (!anyCompServed && compDeliv ? compDeliv : null);

        let compBadgeHtml = '';
        if (anyCompServed && !activePendingComp) {
            compBadgeHtml = `<span class="service-result-badge badge-served">Served</span>`;
        } else if (activePendingComp) {
            compBadgeHtml = `<span class="service-result-badge badge-warning">Attempt #${activePendingComp.attempt_number || (compAttempts.length)} Pending</span>`;
        } else if (compAttempts.length >= maxAllowedAttempts && compFailedCount >= maxAllowedAttempts) {
            compBadgeHtml = `<span class="service-result-badge badge-not-served">${maxAllowedAttempts} Attempts Failed - Max Reached (Unserved)</span>`;
        } else if (compFailedCount > 0) {
            compBadgeHtml = `<span class="service-result-badge badge-not-served">Attempt #${compFailedCount} Failed</span>`;
        } else {
            compBadgeHtml = `<span class="service-result-badge badge-warning">Pending Service</span>`;
        }

        const compFormType = String(compDeliv?.form_type || '');
        const compFormTitle = /18/.test(compFormType)
            ? `KP Form No. 18 – Show Cause Notice (${maxAllowedAttempts} Attempts Max)`
            : (isConciliation
                ? `KP Form No. 12 – Notice of Hearing (Pangkat) (${maxAllowedAttempts} Attempts Max)`
                : 'KP Form No. 8 – Notice of Hearing');

        // 2. Respondent Party Details & Status
        const respDeliv = deliveries.find(d => d.party_type === 'Respondent') || null;
        const respProfile = respDeliv?.party_profile || (respAttempts[0]?.party_profile) || {};
        const respName = respDeliv?.recipient_name || respProfile.resident_name || (respAttempts[0]?.recipient_name) || currentCaseItem.respondent_names || 'Respondent';
        const respResidentId = respDeliv?.resident_id || respProfile.resident_id || (respAttempts[0]?.resident_id) || 0;

        const anyRespServed = respAttempts.some(a => a.is_served);
        const canNextResp = Boolean(activeHearing.can_initiate_next_attempt);
        const nextRespNum = activeHearing.next_attempt_number || (respAttempts.length + 1);
        const nextRespOrd = ordinals[nextRespNum] || nextRespNum + 'th';
        const activePendingResp = respAttempts.find(a => a.is_pending) || null;
        const targetRespAttemptForReturn = activePendingResp || (!anyRespServed ? respDeliv : null);

        let respBadgeHtml = '';
        if (anyRespServed && !activePendingResp) {
            respBadgeHtml = `<span class="service-result-badge badge-served">Served</span>`;
        } else if (activePendingResp) {
            respBadgeHtml = `<span class="service-result-badge badge-warning">Attempt #${activePendingResp.attempt_number || (respAttempts.length)} Pending</span>`;
        } else if (respAttempts.length >= maxAllowedAttempts && failedCount >= maxAllowedAttempts) {
            respBadgeHtml = `<span class="service-result-badge badge-not-served">${maxAllowedAttempts} Attempts Failed - Max Reached (Unserved)</span>`;
        } else if (failedCount > 0) {
            respBadgeHtml = `<span class="service-result-badge badge-not-served">Attempt #${failedCount} Failed</span>`;
        } else {
            respBadgeHtml = `<span class="service-result-badge badge-warning">Pending Service</span>`;
        }

        const respFormType = String(respDeliv?.form_type || '');
        const respFormTitle = isPaanyayaCase
            ? `${escapeGpsHtml(activeHearing.hearing_type || 'Paanyaya')} – Preliminary Invitation Tracking (${maxAllowedAttempts} Attempts Max)`
            : (/19/.test(respFormType)
                ? `KP Form No. 19 – Notice of Hearing / Show Cause (${maxAllowedAttempts} Attempts Max)`
                : (/18/.test(respFormType)
                    ? `KP Form No. 18 – Show Cause Notice (${maxAllowedAttempts} Attempts Max)`
                    : (isConciliation
                        ? `KP Form No. 12 – Notice of Hearing (Pangkat) (${maxAllowedAttempts} Attempts Max)`
                        : `KP Form No. 9 – Summons Delivery Tracking (${maxAllowedAttempts} Attempts Max)`)));

        // Store party attempt state for Interactive Stepper Node Circle & Single Off-Canvas Drawer UX
        window.selectedPartyAttemptMap = window.selectedPartyAttemptMap || {};
        window.activePartyAttemptsState = window.activePartyAttemptsState || {};

        const latestCompNum = compAttempts.length > 0 ? Number(compAttempts[compAttempts.length - 1].attempt_number || compAttempts.length) : 1;
        const latestRespNum = respAttempts.length > 0 ? Number(respAttempts[respAttempts.length - 1].attempt_number || respAttempts.length) : 1;

        if (!window.selectedPartyAttemptMap[`${caseId}_Complainant`]) {
            window.selectedPartyAttemptMap[`${caseId}_Complainant`] = latestCompNum;
        }
        if (!window.selectedPartyAttemptMap[`${caseId}_Respondent`]) {
            window.selectedPartyAttemptMap[`${caseId}_Respondent`] = latestRespNum;
        }

        window.activePartyAttemptsState[`${caseId}_Complainant`] = {
            caseId: Number(caseId),
            hearingId: Number(activeHearing.hearing_id),
            partyType: 'Complainant',
            residentId: Number(compResidentId || 0),
            partyName: compName,
            maxAttempts: maxAllowedAttempts,
            anyServed: anyCompServed,
            attempts: compAttempts,
            fallbackDeliv: compDeliv
        };
        window.activePartyAttemptsState[`${caseId}_Respondent`] = {
            caseId: Number(caseId),
            hearingId: Number(activeHearing.hearing_id),
            partyType: 'Respondent',
            residentId: Number(respResidentId || 0),
            partyName: respName,
            maxAttempts: maxAllowedAttempts,
            anyServed: anyRespServed,
            attempts: respAttempts,
            fallbackDeliv: respDeliv
        };

        // Helper: Party Stepper Node (Complainant or Respondent) — Interactive Clickable Node Circle
        const renderPartyStepperNode = (num, partyType) => {
            const ord = ordinals[num] || num + 'th';
            const attemptsList = (partyType === 'Complainant') ? compAttempts : respAttempts;
            const anyServed = (partyType === 'Complainant') ? anyCompServed : anyRespServed;
            const selectedNum = Number(window.selectedPartyAttemptMap[`${caseId}_${partyType}`] || (partyType === 'Complainant' ? latestCompNum : latestRespNum));
            const latestNum = (partyType === 'Complainant') ? latestCompNum : latestRespNum;

            const att = attemptsList.find(a => Number(a.attempt_number) === Number(num)) || null;
            let circleClass = 'unissued';
            let iconText = num;
            let statusText = 'Not Issued';
            let subText = 'Unissued';
            let clickAttr = '';
            let stepCursor = 'default';
            let extraStepClass = '';

            if (att) {
                if (att.is_served) {
                    circleClass = 'served';
                    iconText = '✓';
                    statusText = 'Served';
                    subText = 'Served';
                } else if (att.is_failed) {
                    circleClass = 'failed';
                    iconText = '✕';
                    statusText = 'Failed';
                    subText = att.unserved_reason || 'Unserved';
                } else {
                    circleClass = 'pending';
                    iconText = num;
                    statusText = 'Pending';
                    subText = 'Pending';
                }

                if (Number(num) === selectedNum) {
                    extraStepClass += ' is-selected';
                }
                if (Number(num) < latestNum) {
                    extraStepClass += ' is-collapsed-history';
                }

                clickAttr = `onclick="handleStepperNodeClick(${Number(caseId)}, '${partyType}', ${Number(num)}, true)"`;
                stepCursor = 'pointer';
            }

            return `
                <button type="button" class="stepper-step${extraStepClass}" data-party="${partyType}" data-attempt="${num}" ${clickAttr} title="${ord} Attempt: ${statusText} (${subText}) — Click node circle to inspect or open Attempt History Drawer" style="cursor: ${stepCursor};">
                    <div class="step-circle ${circleClass}">${iconText}</div>
                    <span class="step-label">${ord}</span>
                    <span class="step-subtext">${escapeGpsHtml(subText)}</span>
                </button>
            `;
        };

        const renderCfaStepperNode = () => {
            if (isPaanyayaCase) return '';
            let circleClass = isCfaEligible ? 'cfa-ready' : 'cfa-locked';
            let iconText = isCfaEligible ? 'CFA' : '—';
            let statusText = isCfaEligible ? 'CFA Ready' : 'CFA';
            const noShowCount = Number(deliveryEligibility.no_show_count || 0);
            let subText = isCfaEligible
                ? 'Eligible'
                : (noShowCount > 0 ? `${noShowCount}/${maxAllowedAttempts} No-shows` : `${failedCount}/${maxAllowedAttempts} Failed`);
            let clickAction = isCfaEligible
                ? `onclick="window.location.href='../documents/cfa.php?case_id=${encodeURIComponent(caseId)}'"`
                : `onclick="window.agapNotify ? window.agapNotify(this.dataset.reason, 'warning', 'CFA Locked') : alert(this.dataset.reason)"`;

            return `
                <button type="button" class="stepper-step" ${clickAction} data-reason="${escapeGpsHtml(cfaElig.reason || 'CFA eligibility is unavailable.')}" title="${statusText} — ${escapeGpsHtml(cfaElig.reason || '')}" style="${!isCfaEligible ? 'cursor: not-allowed;' : ''}">
                    <div class="step-circle ${circleClass}">${iconText}</div>
                    <span class="step-label">${statusText}</span>
                    <span class="step-subtext">${subText}</span>
                </button>
            `;
        };

        // Helper: Single Active Attempt Card (Older attempts are completely collapsed into the interactive stepper & off-canvas drawer)
        const renderPartyDetailsList = (attemptsList, partyType, fallbackDeliv) => {
            if (!attemptsList || attemptsList.length === 0) {
                if (fallbackDeliv) {
                    const isServed = Boolean(fallbackDeliv.delivery_status?.startsWith('Served'));
                    const isFailed = fallbackDeliv.delivery_status === 'Unserved';
                    const statusClass = isServed ? 'badge-served' : (isFailed ? 'badge-not-served' : 'badge-warning');
                    const statusLabel = isServed ? (fallbackDeliv.delivery_status || 'Served') : (isFailed ? 'Unserved / Failed' : 'Pending Service');

                    return `
                        <div class="respondent-attempt-block active-attempt-single-card" id="partyActiveAttemptCard_${caseId}_${partyType}">
                            <div class="active-attempt-card-header">
                                <span class="active-attempt-title">1st Attempt (Active)</span>
                                <span class="service-result-badge ${statusClass}" style="font-size: 0.72rem; padding: 2px 8px;">${escapeGpsHtml(statusLabel)}</span>
                            </div>
                            <div class="compact-attempt-grid">
                                <div class="compact-attempt-item">
                                    <span class="delivery-detail-label">Server</span>
                                    <span class="delivery-detail-val">${escapeGpsHtml(fallbackDeliv.served_by_name || 'Lupon Office (Personal Notice)')}</span>
                                </div>
                                ${fallbackDeliv.served_at ? `
                                    <div class="compact-attempt-item">
                                        <span class="delivery-detail-label">Date/Time Served</span>
                                        <span class="delivery-detail-val">${escapeGpsHtml(formatDateTime(fallbackDeliv.served_at))}</span>
                                    </div>
                                ` : ''}
                                <div class="compact-attempt-item">
                                    <span class="delivery-detail-label">Method</span>
                                    <span class="delivery-detail-val">${escapeGpsHtml(fallbackDeliv.service_method || 'Personal Notice')}</span>
                                </div>
                                ${fallbackDeliv.remarks ? `
                                    <div class="compact-attempt-item compact-attempt-full">
                                        <span class="delivery-detail-label">Remarks</span>
                                        <span class="delivery-detail-val">${escapeGpsHtml(fallbackDeliv.remarks)}</span>
                                    </div>
                                ` : ''}
                            </div>
                        </div>
                    `;
                }

                return `
                    <div class="respondent-attempt-block active-attempt-single-card">
                        <div class="compact-attempt-grid">
                            <div class="compact-attempt-item">
                                <span class="delivery-detail-label">Service Status</span>
                                <span class="delivery-detail-val"><span class="service-result-badge badge-warning">Pending Service</span></span>
                            </div>
                            <div class="compact-attempt-item">
                                <span class="delivery-detail-label">Server</span>
                                <span class="delivery-detail-val">Unassigned</span>
                            </div>
                        </div>
                    </div>
                `;
            }

            const latestNum = Number(attemptsList[attemptsList.length - 1]?.attempt_number || attemptsList.length);
            const selectedNum = Number(window.selectedPartyAttemptMap[`${caseId}_${partyType}`] || latestNum);
            const att = attemptsList.find(a => Number(a.attempt_number) === selectedNum) || attemptsList[attemptsList.length - 1];
            const collapsedCount = Math.max(0, attemptsList.length - 1);

            return `<div id="partyActiveAttemptWrap_${caseId}_${partyType}">${buildSingleAttemptCardHtml(att, attemptsList.length, collapsedCount, latestNum, caseId, partyType)}</div>`;
        };

        // Complainant Action Buttons
        let compActionBtnHtml = '';
        if (canNextComp && nextCompNum <= maxAllowedAttempts && !activePendingComp) {
            compActionBtnHtml = `
                <button type="button" class="btn-create" onclick="initiateNextSummonAttempt(${caseId}, ${activeHearing.hearing_id}, 'Complainant', this)" style="display: inline-flex; align-items: center; gap: 6px; font-size: 0.82rem; padding: 6px 14px;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                    Issue Notice ${nextCompOrd} Attempt
                </button>
            `;
        } else if (anyCompServed && !activePendingComp) {
            compActionBtnHtml = `<span style="background: #dcfce7; color: #166534; font-weight: 700; font-size: 0.8rem; padding: 6px 12px; border-radius: 6px; border: 1px solid #bbf7d0; display: inline-flex; align-items: center; gap: 4px;">✓ Successfully Served</span>`;
        } else if (compAttempts.length >= maxAllowedAttempts && compFailedCount >= maxAllowedAttempts) {
            compActionBtnHtml = `<span style="background: #fee2e2; color: #991b1b; font-weight: 700; font-size: 0.8rem; padding: 6px 12px; border-radius: 6px; border: 1px solid #fecaca; display: inline-flex; align-items: center; gap: 4px;">${maxAllowedAttempts} Attempts Failed - Max Reached (Unserved)</span>`;
        }

        // Respondent Action Buttons
        let respActionBtnHtml = '';
        if (canNextResp && nextRespNum <= maxAllowedAttempts && !activePendingResp) {
            respActionBtnHtml = `
                <button type="button" class="btn-create" onclick="initiateNextSummonAttempt(${caseId}, ${activeHearing.hearing_id}, 'Respondent', this)" style="display: inline-flex; align-items: center; gap: 6px; font-size: 0.82rem; padding: 6px 14px;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
                    ${isConciliation ? 'Issue Notice' : 'Issue Summon'} ${nextRespOrd} Attempt
                </button>
            `;
        } else if (anyRespServed && !activePendingResp) {
            respActionBtnHtml = `<span style="background: #dcfce7; color: #166534; font-weight: 700; font-size: 0.8rem; padding: 6px 12px; border-radius: 6px; border: 1px solid #bbf7d0; display: inline-flex; align-items: center; gap: 4px;">✓ Successfully Served</span>`;
        } else if (respAttempts.length >= maxAllowedAttempts && failedCount >= maxAllowedAttempts) {
            respActionBtnHtml = `<span style="background: #fee2e2; color: #991b1b; font-weight: 700; font-size: 0.8rem; padding: 6px 12px; border-radius: 6px; border: 1px solid #fecaca; display: inline-flex; align-items: center; gap: 4px;">${maxAllowedAttempts} Attempts Failed - Max Reached (Unserved)</span>`;
        }

        let cfaBtnHtml = '';
        if (isCfaEligible) {
            cfaBtnHtml = `
                <a href="../documents/cfa.php?case_id=${encodeURIComponent(caseId)}" class="btn-create" style="display: inline-flex; align-items: center; gap: 6px; background: #16a34a; color: #fff; text-decoration: none; padding: 6px 14px; border-radius: 6px; font-weight: 600; font-size: 0.82rem;">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
                    Print CFA (KP Form 20) &rarr;
                </a>
            `;
        }

        const waitingPartiesList = Array.isArray(activeHearing.waiting_parties) ? activeHearing.waiting_parties : [];
        const waitingSummaryHtml = (!isPaanyayaCase && waitingPartiesList.length)
            ? `<div style="margin-bottom: 12px; padding: 10px 12px; border-radius: 8px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: 0.84rem;">
                    <strong>Waiting for service (${waitingPartiesList.length}):</strong>
                    ${waitingPartiesList.map(w => `${escapeGpsHtml(w.full_name)} (${escapeGpsHtml(w.party_type)}) — ${escapeGpsHtml(w.next_action || 'Serve notice and log Officer Return')}`).join(' · ')}
               </div>`
            : '';

        // Render complete expanded panel
        container.innerHTML = `
            ${viewCaseActionHtml ? `<div style="display: flex; justify-content: flex-end; margin-bottom: 10px;">${viewCaseActionHtml}</div>` : ''}
            ${waitingSummaryHtml}
            <!-- Two-Column Side-by-Side Service Records Grid -->
            <div class="expanded-columns-grid" ${isPaanyayaCase ? 'style="grid-template-columns: 1fr;"' : ''}>
                <!-- Left Column: Complainant Notice (KP Form 12 for Conciliation / KP Form 8 for Mediation) -->
                <div class="delivery-card" style="margin: 0; display: ${isPaanyayaCase ? 'none' : 'flex'}; flex-direction: column; justify-content: space-between;">
                    <div>
                        <div class="delivery-card-header">
                            <div>
                                <span class="delivery-party-role">Complainant</span>
                                <div class="delivery-party-name">
                                    <span>${escapeGpsHtml(compName)}</span>
                                </div>
                                <span class="delivery-form-type">${escapeGpsHtml(compFormTitle)}</span>
                            </div>
                            <div>
                                ${compBadgeHtml}
                            </div>
                        </div>

                        <div class="delivery-card-body">
                            <div style="font-size: 0.82rem; color: #475569; margin-bottom: 8px;">
                                Hearing: <strong>${escapeGpsHtml(activeHearing.hearing_type)}</strong> (${escapeGpsHtml(hearingDateFormatted)})
                            </div>

                            ${true ? `
                                <!-- Horizontal Stepper Tracker for Complainant -->
                                <div class="summon-stepper-wrap">
                                    <div class="summon-stepper">
                                        ${Array.from({length: maxAllowedAttempts}, (_, i) => renderPartyStepperNode(i + 1, 'Complainant')).join('')}
                                    </div>
                                </div>

                                ${(compAttempts.length >= maxAllowedAttempts && compFailedCount >= maxAllowedAttempts) ? `
                                    <div style="background: #fef2f2; border: 1px solid #f87171; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; color: #991b1b; font-size: 0.82rem; line-height: 1.45; display: flex; align-items: flex-start; gap: 8px;">
                                        <span style="font-size: 1rem;">⚠️</span>
                                        <div>
                                            <strong>${maxAllowedAttempts} Attempts Failed - Max Reached (Unserved):</strong> Complainant notice delivery could not be completed after ${maxAllowedAttempts} attempts.
                                        </div>
                                    </div>
                                ` : ''}

                                ${renderPartyDetailsList(compAttempts, 'Complainant', compDeliv)}
                            ` : `
                                <ul class="delivery-detail-list">
                                    <li>
                                        <span class="delivery-detail-label">Date/Time Served</span>
                                        <span class="delivery-detail-val">${escapeGpsHtml(formatDateTime(compDeliv?.served_at || compDeliv?.created_at || activeHearing.hearing_date || new Date()))}</span>
                                    </li>
                                    <li>
                                        <span class="delivery-detail-label">Service Source / Server</span>
                                        <span class="delivery-detail-val">${escapeGpsHtml(compDeliv?.served_by_name || 'Lupon Office (Personal Notice)')}</span>
                                    </li>
                                    <li>
                                        <span class="delivery-detail-label">Service Method</span>
                                        <span class="delivery-detail-val">${escapeGpsHtml(compDeliv?.service_method || 'Personal Notice')}</span>
                                    </li>
                                    <li>
                                        <span class="delivery-detail-label">Remarks</span>
                                        <span class="delivery-detail-val">${escapeGpsHtml(compDeliv?.remarks || 'Personal notice served to complainant upon issuance of mediation summons.')}</span>
                                    </li>
                                </ul>
                            `}
                        </div>
                    </div>

                    <div class="delivery-card-footer" style="display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; align-items: center;">
                        ${(!isClerkMonitorOnly() && targetCompAttemptForReturn) ? `
                            <button type="button" class="btn-log-return" style="font-size: 0.82rem; padding: 6px 12px;" onclick="openOfficerReturnModal(
                                'Complainant',
                                ${compResidentId},
                                ${activeHearing.hearing_id},
                                ${caseId},
                                ${escapeGpsJsArgument(targetCompAttemptForReturn.delivery_status || '')},
                                ${escapeGpsJsArgument(targetCompAttemptForReturn.recipient_name || compName)},
                                ${escapeGpsJsArgument(targetCompAttemptForReturn.relationship || '')},
                                ${escapeGpsJsArgument(targetCompAttemptForReturn.remarks || '')},
                                ${escapeGpsJsArgument(targetCompAttemptForReturn.unserved_reason || '')},
                                ${targetCompAttemptForReturn.attempt_number || 1},
                                ${targetCompAttemptForReturn.delivery_id || 'null'}
                            )">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                Log Officer's Return
                            </button>
                        ` : ''}
                        ${compActionBtnHtml}
                    </div>
                </div>

                <!-- Right Column: Respondent Summons / Notice (KP Form 12 for Conciliation / KP Form 9 for Mediation) -->
                <div class="delivery-card" style="margin: 0; display: flex; flex-direction: column; justify-content: space-between;">
                    <div>
                        <div class="delivery-card-header">
                            <div>
                                <span class="delivery-party-role" style="color: #ea580c;">Respondent ${isPaanyayaCase ? '(Intended Recipient Visited)' : ''}</span>
                                <div class="delivery-party-name">
                                    <span>${escapeGpsHtml(respName)}</span>
                                </div>
                                <span class="delivery-form-type">${escapeGpsHtml(respFormTitle)}</span>
                            </div>
                            <div>
                                ${respBadgeHtml}
                            </div>
                        </div>

                        <div class="delivery-card-body">
                            <!-- Horizontal Stepper Tracker -->
                            <div class="summon-stepper-wrap">
                                <div class="summon-stepper">
                                    ${Array.from({length: maxAllowedAttempts}, (_, i) => renderPartyStepperNode(i + 1, 'Respondent')).join('')}
                                    ${renderCfaStepperNode()}
                                </div>
                            </div>

                            ${(respAttempts.length >= maxAllowedAttempts && failedCount >= maxAllowedAttempts) ? `
                                <div style="background: #fef2f2; border: 1px solid #f87171; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; color: #991b1b; font-size: 0.82rem; line-height: 1.45; display: flex; align-items: flex-start; gap: 8px;">
                                    <span style="font-size: 1rem;">⚠️</span>
                                    <div>
                                        <strong>${maxAllowedAttempts} Attempts Failed - Max Reached (Unserved):</strong> The hearing schedule has been halted. Please verify the respondent's address with the complainant or refer the case for lack of jurisdiction / non-residence.
                                    </div>
                                </div>
                            ` : ''}

                            <!-- Delivery Details List -->
                            ${renderPartyDetailsList(respAttempts, 'Respondent', respDeliv)}
                        </div>
                    </div>

                    <div class="delivery-card-footer" style="display: flex; gap: 8px; flex-wrap: wrap; justify-content: flex-end; align-items: center;">
                        ${(!isClerkMonitorOnly() && targetRespAttemptForReturn) ? `
                            <button type="button" class="btn-log-return" style="font-size: 0.82rem; padding: 6px 12px;" onclick="openOfficerReturnModal(
                                'Respondent',
                                ${respResidentId},
                                ${activeHearing.hearing_id},
                                ${caseId},
                                ${escapeGpsJsArgument(targetRespAttemptForReturn.delivery_status || '')},
                                ${escapeGpsJsArgument(targetRespAttemptForReturn.recipient_name || respName)},
                                ${escapeGpsJsArgument(targetRespAttemptForReturn.relationship || '')},
                                ${escapeGpsJsArgument(targetRespAttemptForReturn.remarks || '')},
                                ${escapeGpsJsArgument(targetRespAttemptForReturn.unserved_reason || '')},
                                ${targetRespAttemptForReturn.attempt_number || 1},
                                ${targetRespAttemptForReturn.delivery_id || 'null'}
                            )">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                                Log Officer's Return
                            </button>
                        ` : ''}
                        ${respActionBtnHtml}
                        ${cfaBtnHtml}
                    </div>
                </div>
            </div>
        `;

    } catch (err) {
        console.error('Failed to load hearing deliveries for case', caseId, err);
        container.innerHTML = `
            <div style="padding: 20px; text-align: center; color: #dc2626; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px;">
                Failed to load service records: ${escapeGpsHtml(err.message || 'Unknown error')}
            </div>
        `;
    }
}
window.renderExpandedCaseView = renderExpandedCaseView;

// Backwards-compatible loadHearingDeliveries
async function loadHearingDeliveries(caseId) {
    if (activeExpandedCaseId === String(caseId)) {
        await renderExpandedCaseView(caseId);
    }
}
window.loadHearingDeliveries = loadHearingDeliveries;

/* ==========================================================================
   Case List Loader
   ========================================================================== */

function setupSummonCaseSearch() {
    const searchInput = document.getElementById('summonCaseSearch');
    const clearBtn = document.getElementById('clearSummonSearch');
    const pageSizeSelect = document.getElementById('summonPageSize');
    const drawerToggle = document.getElementById('toggleSummonFilterDrawer');
    const drawerPanel = document.getElementById('summonFilterDrawerPanel');
    const noticeFilter = document.getElementById('summonNoticeTypeFilter');
    const sortSelect = document.getElementById('summonSortSelect');
    const resetBtn = document.getElementById('resetSummonFilters');

    if (pageSizeSelect && !pageSizeSelect.dataset.bound) {
        pageSizeSelect.dataset.bound = '1';
        summonPageSize = Math.max(1, Number(pageSizeSelect.value || 10) || 10);
        pageSizeSelect.addEventListener('change', () => {
            summonPageSize = Math.max(1, Number(pageSizeSelect.value || 10) || 10);
            currentSummonPage = 1;
            renderSummonCasesTable(filteredSummonCases);
        });
    }

    if (drawerToggle && drawerPanel && !drawerToggle.dataset.bound) {
        drawerToggle.dataset.bound = '1';
        drawerToggle.addEventListener('click', () => {
            const isOpen = drawerPanel.classList.toggle('open');
            drawerToggle.classList.toggle('active', isOpen);
        });
    }

    if (noticeFilter && !noticeFilter.dataset.bound) {
        noticeFilter.dataset.bound = '1';
        noticeFilter.addEventListener('change', () => {
            currentSummonPage = 1;
            applySummonFilterAndRender();
        });
    }

    if (sortSelect && !sortSelect.dataset.bound) {
        sortSelect.dataset.bound = '1';
        sortSelect.addEventListener('change', () => {
            const [key, dir] = String(sortSelect.value || 'hearing_date:asc').split(':');
            activeSummonSortKey = key || 'hearing_date';
            activeSummonSortDir = (dir === 'desc') ? 'desc' : 'asc';
            updateSummonSortHeadersUI();
            currentSummonPage = 1;
            applySummonFilterAndRender();
        });
    }

    if (resetBtn && !resetBtn.dataset.bound) {
        resetBtn.dataset.bound = '1';
        resetBtn.addEventListener('click', () => {
            if (searchInput) searchInput.value = '';
            if (noticeFilter) noticeFilter.value = '';
            activeSummonSortKey = 'hearing_date';
            activeSummonSortDir = 'asc';
            if (sortSelect) sortSelect.value = 'hearing_date:asc';
            updateSummonSortHeadersUI();
            if (drawerPanel) drawerPanel.classList.remove('open');
            if (drawerToggle) drawerToggle.classList.remove('active');
            setProofFilter('all');
        });
    }

    if (!searchInput || searchInput.dataset.bound) return;
    searchInput.dataset.bound = '1';

    const handleFilter = () => {
        currentSummonPage = 1;
        applySummonFilterAndRender();
    };

    searchInput.addEventListener('input', handleFilter);

    if (clearBtn) {
        clearBtn.addEventListener('click', () => {
            searchInput.value = '';
            currentSummonPage = 1;
            applySummonFilterAndRender();
            searchInput.focus();
        });
    }
}

let casesLoadSeq = 0;
async function loadCases(preselectedCaseId = '') {
    const select = document.getElementById('proofCaseId');
    const mySeq = ++casesLoadSeq;
    const result = await gpsApi(proofApiUrl);
    if (mySeq !== casesLoadSeq) return;

    const rawCases = Array.isArray(result.data) ? result.data : [];
    const seenCaseIds = new Set();
    allLoadedSummonCases = rawCases.filter((item) => {
        const cid = Number(item?.case_id || 0);
        if (!cid || seenCaseIds.has(cid)) return false;
        seenCaseIds.add(cid);
        return true;
    });

    if (select) {
        select.innerHTML =
            '<option value="">Select a case</option>' +
            allLoadedSummonCases
                .map((item) => {
                    const caseNumber = item.case_number || `Case ${item.case_id}`;
                    const complaintTitle = item.complaint_title || 'Untitled complaint';
                    const label = `${caseNumber} - ${complaintTitle}`;
                    return `<option value="${Number(item.case_id)}">${escapeGpsHtml(label)}</option>`;
                })
                .join('');
    }

    updateSummaryMetrics();
    setupProofFilterTabs();
    setupSummonCaseSearch();
    setupSummonTableSorting();
    updateSummonSortHeadersUI();

    applySummonFilterAndRender();

    const validPreselectedCase =
        preselectedCaseId &&
        allLoadedSummonCases.some((item) => Number(item.case_id) === Number(preselectedCaseId));

    if (validPreselectedCase) {
        toggleExpandCase(preselectedCaseId);
    }
}
window.loadCases = loadCases;

/* ==========================================================================
   Summon Actions & Document Integration (Task 7)
   ========================================================================== */

async function initiateNextSummonAttempt(caseId, hearingId, partyType = 'Respondent', btn = null) {
    if (!caseId) return;
    const partyLabel = partyType === 'Complainant' ? 'complainant' : 'respondent';
    const noticeLabel = partyType === 'Complainant' ? 'notice' : 'summons/notice';
    if (!window.confirm(`Do you want to initiate the next ${noticeLabel} delivery attempt for the ${partyLabel}?`)) {
        return;
    }

    const targetBtn = btn || (window.event?.target?.closest('button'));
    const origHtml = targetBtn ? targetBtn.innerHTML : '';
    if (targetBtn) {
        targetBtn.disabled = true;
        targetBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true" style="display:inline-block;width:0.85rem;height:0.85rem;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;vertical-align:text-bottom;animation:spinner-border .75s linear infinite;margin-right:5px;"></span> Issuing...';
    }

    try {
        const formData = new FormData();
        formData.append('case_id', caseId);
        if (hearingId) formData.append('hearing_id', hearingId);
        formData.append('party_type', partyType);
        formData.append('action', 'next_attempt');

        const res = await fetch('../../../backend/api/summons/next-attempt.php', {
            method: 'POST',
            body: formData,
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (!res.ok || !data.success) {
            throw new Error(data.message || 'Failed to initiate summons/notice attempt.');
        }

        window.agapNotify?.(data.message || 'Next delivery attempt initiated successfully.', 'success', 'Delivery Attempt');
        await loadCases();
        if (activeExpandedCaseId) {
            await renderExpandedCaseView(activeExpandedCaseId);
        }
    } catch (err) {
        window.agapNotify?.(err.message, 'error', 'Delivery Attempt Failed');
    } finally {
        if (targetBtn) {
            targetBtn.disabled = false;
            targetBtn.innerHTML = origHtml;
        }
    }
}
window.initiateNextSummonAttempt = initiateNextSummonAttempt;

async function printKp9Notice(caseId, hearingId) {
    if (typeof window.openSummonsPreviewModal === 'function') {
        window.openSummonsPreviewModal(caseId, null, hearingId, false);
        return;
    }
    window.location.href = `../documents/kp-form-9.php?case_id=${encodeURIComponent(caseId)}`;
}
window.printKp9Notice = printKp9Notice;

async function printKp8Notice(caseId, hearingId, documentId) {
    if (typeof window.openSummonsPreviewModal === 'function') {
        window.openSummonsPreviewModal(caseId, documentId, hearingId, false);
        return;
    }
    window.location.href = `../complaints/complaint-details.php?id=${encodeURIComponent(caseId)}#print-summons`;
}
window.printKp8Notice = printKp8Notice;

/* ==========================================================================
   Task 6: Slide-in Officer's Return Drawer Implementation
   ========================================================================== */

function buildSingleAttemptCardHtml(att, totalAttempts, collapsedCount, latestNum, caseId, partyType) {
    if (!att) return '';
    const ordinals = ['', '1st', '2nd', '3rd', '4th', '5th', '6th', '7th'];
    const attNum = Number(att.attempt_number || 1);
    const ord = att.attempt_ordinal || ((ordinals[attNum] || attNum + 'th') + ' Attempt');
    const isLatest = (attNum === Number(latestNum));
    const proofPath = att.proof_file_path || att.attachment_path;
    const isServed = Boolean(att.is_served);
    const isFailed = Boolean(att.is_failed);
    const timeVal = att.served_at || att.attempted_at;
    const timeLabel = isServed ? 'Date/Time Served' : (isFailed ? 'Date/Time Attempted' : 'Date/Time Issued');

    let statusBadge = '';
    if (isServed) {
        statusBadge = `<span class="service-result-badge badge-served" style="font-size: 0.72rem; padding: 2px 8px;">${escapeGpsHtml(att.delivery_status || 'Served')}</span>`;
    } else if (isFailed) {
        statusBadge = `<span class="service-result-badge badge-not-served" style="font-size: 0.72rem; padding: 2px 8px;">Unserved / Failed</span>`;
    } else {
        statusBadge = `<span class="service-result-badge badge-warning" style="font-size: 0.72rem; padding: 2px 8px;">Pending Service</span>`;
    }

    const clerkReadOnly = isClerkMonitorOnly();
    const collapsedHeaderHtml = collapsedCount > 0 ? `
        <div class="collapsed-history-bar">
            <div class="collapsed-history-info">
                <span class="collapsed-history-dot"></span>
                <span><strong>${collapsedCount} older attempt${collapsedCount > 1 ? 's' : ''} collapsed</strong> &middot; Tap any node circle above</span>
            </div>
            ${clerkReadOnly ? '' : `
            <button type="button" class="btn-history-drawer-pill" onclick="handleStepperNodeClick(${Number(caseId)}, '${partyType}', ${attNum}, true)">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
                History Drawer (${totalAttempts})
            </button>
            `}
        </div>
    ` : '';

    return `
        ${collapsedHeaderHtml}
        <div class="respondent-attempt-block active-attempt-single-card" id="partyActiveAttemptCard_${caseId}_${partyType}">
            <div class="active-attempt-card-header">
                <div style="display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                    <span class="active-attempt-title">${escapeGpsHtml(ord)}</span>
                    <span class="active-attempt-tag ${isLatest ? 'is-latest' : 'is-historical'}">${isLatest ? 'Latest Attempt' : 'Historical View'}</span>
                </div>
                <div style="display: inline-flex; align-items: center; gap: 6px;">
                    ${statusBadge}
                    ${clerkReadOnly ? '' : `
                    <button type="button" class="btn-Attempt-inspect-inline" onclick="handleStepperNodeClick(${Number(caseId)}, '${partyType}', ${attNum}, true)" title="Open in Off-Canvas Drawer">
                        ${att.is_pending ? 'Log Return' : 'Inspect / Edit'} &rarr;
                    </button>
                    `}
                </div>
            </div>
            <div class="compact-attempt-grid">
                ${timeVal ? `
                    <div class="compact-attempt-item">
                        <span class="delivery-detail-label">${timeLabel}</span>
                        <span class="delivery-detail-val">${escapeGpsHtml(formatDateTime(timeVal))}</span>
                    </div>
                ` : ''}
                <div class="compact-attempt-item">
                    <span class="delivery-detail-label">Server</span>
                    <span class="delivery-detail-val">${escapeGpsHtml(att.served_by_name || window.AGAP_CURRENT_USER_NAME || 'Assigned Process Server')}</span>
                </div>
                ${isFailed && att.unserved_reason ? `
                    <div class="compact-attempt-item">
                        <span class="delivery-detail-label">Failure Reason</span>
                        <span class="delivery-detail-val" style="color: #b91c1c; font-weight: 700;">${escapeGpsHtml(att.unserved_reason)}</span>
                    </div>
                ` : ''}
                ${att.service_method ? `
                    <div class="compact-attempt-item">
                        <span class="delivery-detail-label">Service Method</span>
                        <span class="delivery-detail-val">${escapeGpsHtml(att.service_method)}</span>
                    </div>
                ` : ''}
                ${att.remarks ? `
                    <div class="compact-attempt-item compact-attempt-full">
                        <span class="delivery-detail-label">Remarks</span>
                        <span class="delivery-detail-val">${escapeGpsHtml(att.remarks)}</span>
                    </div>
                ` : ''}
                ${proofPath ? `
                    <div class="compact-attempt-item compact-attempt-full">
                        <span class="delivery-detail-label">Proof Photo</span>
                        <span class="delivery-detail-val">
                            <a href="../../${escapeGpsHtml(proofPath)}" target="_blank" style="color: #0284c7; font-weight: 700; text-decoration: underline; display: inline-flex; align-items: center; gap: 4px;">
                                View Geotagged Proof
                            </a>
                        </span>
                    </div>
                ` : ''}
            </div>
        </div>
    `;
}
window.buildSingleAttemptCardHtml = buildSingleAttemptCardHtml;

function handleStepperNodeClick(caseId, partyType, attemptNumber, openDrawer = true) {
    window.selectedPartyAttemptMap = window.selectedPartyAttemptMap || {};
    window.selectedPartyAttemptMap[`${caseId}_${partyType}`] = Number(attemptNumber);

    const stateObj = window.activePartyAttemptsState?.[`${caseId}_${partyType}`];
    if (!stateObj) return;

    const attemptsList = stateObj.attempts || [];
    const att = attemptsList.find(a => Number(a.attempt_number) === Number(attemptNumber));
    if (!att) return;

    // 1. Update active node circle selection highlight in the horizontal stepper
    document.querySelectorAll(`.stepper-step[data-party="${partyType}"]`).forEach(btn => {
        const btnAtt = Number(btn.getAttribute('data-attempt'));
        btn.classList.toggle('is-selected', btnAtt === Number(attemptNumber));
    });

    // 2. Update the single active attempt card inline (no vertical stacking)
    const wrapEl = document.getElementById(`partyActiveAttemptWrap_${caseId}_${partyType}`);
    if (wrapEl) {
        const latestNum = Number(attemptsList[attemptsList.length - 1]?.attempt_number || attemptsList.length);
        const collapsedCount = Math.max(0, attemptsList.length - 1);
        wrapEl.innerHTML = buildSingleAttemptCardHtml(att, attemptsList.length, collapsedCount, latestNum, caseId, partyType);
    }

    // 3. Open or sync the Single Off-Canvas Drawer for inspecting / editing this attempt and viewing collapsed history
    if (openDrawer && !isClerkMonitorOnly()) {
        const resIdVal = Number(att.resident_id || stateObj.residentId) || 0;
        const deliveryId = Number(att.delivery_id);
        const attDelivId = (Number.isSafeInteger(deliveryId) && deliveryId > 0) ? deliveryId : null;

        openOfficerReturnModal(
            partyType,
            resIdVal,
            stateObj.hearingId,
            stateObj.caseId,
            att.delivery_status || '',
            att.recipient_name || stateObj.partyName,
            att.relationship || '',
            att.remarks || '',
            att.unserved_reason || '',
            Number(attemptNumber),
            attDelivId
        );
    }
}
window.handleStepperNodeClick = handleStepperNodeClick;

function populateDrawerAttemptHistory(partyType, caseId, activeAttemptNum) {
    const section = document.getElementById('drawerAttemptStepperSection');
    const strip = document.getElementById('drawerAttemptNodeStrip');
    const summaryEl = document.getElementById('drawerSelectedAttemptSummary');
    const collapseEl = document.getElementById('drawerOlderAttemptsCollapse');
    const countPill = document.getElementById('drawerAttemptCountPill');
    if (!section || !strip || !summaryEl || !collapseEl) return;

    const stateObj = window.activePartyAttemptsState?.[`${caseId}_${partyType}`];
    const attempts = stateObj?.attempts || [];
    if (!attempts.length) {
        section.style.display = 'none';
        return;
    }

    section.style.display = 'block';
    const ordinals = ['', '1st', '2nd', '3rd', '4th', '5th', '6th', '7th'];
    if (countPill) {
        countPill.textContent = `${attempts.length} Recorded Attempt${attempts.length === 1 ? '' : 's'}`;
    }

    // Render interactive clickable node circles inside the off-canvas drawer
    strip.innerHTML = attempts.map(a => {
        const num = Number(a.attempt_number || 1);
        const ord = ordinals[num] || num + 'th';
        const isSelected = (num === Number(activeAttemptNum));
        let stateClass = 'pending';
        let icon = num;
        if (a.is_served) {
            stateClass = 'served';
            icon = '✓';
        } else if (a.is_failed) {
            stateClass = 'failed';
            icon = '✕';
        }
        return `
            <button type="button" class="drawer-node-pill ${stateClass} ${isSelected ? 'is-selected' : ''}" onclick="handleStepperNodeClick(${Number(caseId)}, '${partyType}', ${num}, true)">
                <span class="drawer-node-circle">${icon}</span>
                <span class="drawer-node-text">${ord}</span>
            </button>
        `;
    }).join('');

    const activeAtt = attempts.find(a => Number(a.attempt_number) === Number(activeAttemptNum)) || attempts[attempts.length - 1];
    if (activeAtt) {
        const num = Number(activeAtt.attempt_number || 1);
        const ord = ordinals[num] || num + 'th';
        const timeVal = activeAtt.served_at || activeAtt.attempted_at;
        const proofPath = activeAtt.proof_file_path || activeAtt.attachment_path;
        const statusStr = activeAtt.is_served
            ? (activeAtt.delivery_status || 'Served')
            : (activeAtt.is_failed ? `Failed (${activeAtt.unserved_reason || 'Unserved'})` : 'Pending Officer Return');

        summaryEl.innerHTML = `
            <div class="drawer-attempt-summary-box">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px;">
                    <strong style="font-size:0.84rem; color:#0f172a;">${ord} Attempt Record</strong>
                    <span style="font-size:0.74rem; font-weight:700; color:${activeAtt.is_served ? '#15803d' : (activeAtt.is_failed ? '#b91c1c' : '#b45309')};">${escapeGpsHtml(statusStr)}</span>
                </div>
                <div style="display:grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap:6px 12px; font-size:0.78rem; color:#475569;">
                    <div><span style="color:#64748b;">Server:</span> <strong id="drawerSummaryServerName">${escapeGpsHtml(activeAtt.served_by_name || window.AGAP_CURRENT_USER_NAME || 'Assigned Process Server')}</strong></div>
                    <div><span style="color:#64748b;">Timestamp:</span> <strong>${timeVal ? escapeGpsHtml(formatDateTime(timeVal)) : 'Pending'}</strong></div>
                    ${activeAtt.remarks ? `<div style="grid-column:1 / -1;"><span style="color:#64748b;">Remarks:</span> ${escapeGpsHtml(activeAtt.remarks)}</div>` : ''}
                    ${proofPath ? `<div style="grid-column:1 / -1;"><a href="../../${escapeGpsHtml(proofPath)}" target="_blank" style="color:#0284c7; font-weight:700; text-decoration:underline;">View Geotagged Photo Proof</a></div>` : ''}
                </div>
            </div>
        `;
    }

    // Collapsible accordion for all attempts inside the single off-canvas drawer
    if (attempts.length > 1) {
        collapseEl.style.display = 'block';
        collapseEl.innerHTML = `
            <details class="drawer-collapsed-log-details">
                <summary>View Full Attempt Log (${attempts.length} Attempts Collapsed)</summary>
                <div class="drawer-collapsed-log-list">
                    ${attempts.map(a => {
                        const n = Number(a.attempt_number || 1);
                        const o = ordinals[n] || n + 'th';
                        const t = a.served_at || a.attempted_at;
                        const st = a.is_served ? (a.delivery_status || 'Served') : (a.is_failed ? `Unserved (${a.unserved_reason || 'Failed'})` : 'Pending');
                        return `
                            <div class="drawer-collapsed-log-row ${n === Number(activeAttemptNum) ? 'is-current' : ''}" onclick="handleStepperNodeClick(${Number(caseId)}, '${partyType}', ${n}, true)">
                                <div>
                                    <strong>${o} Attempt</strong> &middot; <span>${escapeGpsHtml(st)}</span>
                                    <div style="font-size:0.73rem; color:#64748b;">${t ? escapeGpsHtml(formatDateTime(t)) : 'No timestamp'} &bull; ${escapeGpsHtml(a.served_by_name || window.AGAP_CURRENT_USER_NAME || 'Assigned Process Server')}</div>
                                </div>
                                <span style="font-size:0.74rem; font-weight:700; color:#0284c7;">Select</span>
                            </div>
                        `;
                    }).join('')}
                </div>
            </details>
        `;
    } else {
        collapseEl.style.display = 'none';
        collapseEl.innerHTML = '';
    }
}
window.populateDrawerAttemptHistory = populateDrawerAttemptHistory;

function openOfficerReturnModal(partyType, residentId, hearingId, caseId, currentStatus, currentRecipient, currentRelationship, currentNotes, currentUnservedReason, attemptNumber = 1, deliveryId = null, replacement = null) {
    if (currentStatus === 'Superseded') return;
    const modal = document.getElementById('officerReturnModal');
    const overlay = document.getElementById('officerReturnDrawerOverlay');
    if (!modal) return;

    document.getElementById('returnCaseId').value = caseId || '';
    document.getElementById('returnDocumentId').value = replacement?.document_id || '';
    document.getElementById('returnHearingId').value = hearingId || '';
    document.getElementById('returnPartyType').value = partyType || 'Respondent';
    document.getElementById('returnResidentId').value = residentId || '';

    const attemptInput = document.getElementById('returnAttemptNumber');
    if (attemptInput) attemptInput.value = attemptNumber || 1;

    const deliveryIdInput = document.getElementById('returnDeliveryId');
    const hasDelivery = Boolean(deliveryId && deliveryId !== 'null' && Number(deliveryId) > 0);
    const isEditMode = hasDelivery && (!replacement || currentStatus !== 'Pending');
    if (deliveryIdInput) deliveryIdInput.value = hasDelivery ? deliveryId : '';

    // Header Badges & Titles
    const caseItem = allLoadedSummonCases.find(c => Number(c.case_id) === Number(caseId)) || {};
    const kpNum = caseItem.case_number || (caseId ? `Case #${caseId}` : 'Case');
    const isPaanyaya = Boolean(caseItem.is_paanyaya);
    const paaFlagEl = document.getElementById('returnIsPaanyaya');
    if (paaFlagEl) paaFlagEl.value = isPaanyaya ? '1' : '0';
    const paaStageEl = document.getElementById('returnStageType');
    const qStage = (new URLSearchParams(window.location.search)).get('stage');
    if (paaStageEl) paaStageEl.value = isPaanyaya ? (qStage || caseItem.paanyaya_stage_type || 'Paanyaya 1') : '';
    const paaCompIdEl = document.getElementById('returnComplaintId');
    if (paaCompIdEl) paaCompIdEl.value = isPaanyaya ? (caseItem.complaint_id || caseId) : '';

    const caseBadge = document.getElementById('drawerCaseBadge');
    if (caseBadge) caseBadge.textContent = kpNum;

    const partyBadge = document.getElementById('drawerPartyBadge');
    const docBadge = document.getElementById('drawerDocBadge');
    const titleEl = document.getElementById('officerReturnModalTitle');
    const subTitleEl = document.getElementById('officerReturnModalSubtitle');
    const ordinals = ['', '1st', '2nd', '3rd', '4th', '5th', '6th', '7th'];
    const ord = ordinals[attemptNumber] || attemptNumber + 'th';
    const displayParty = (partyType === 'Respondent' && attemptNumber) ? `Respondent (${ord} Attempt)` : partyType;

    const activeExpandedH = window.activeExpandedHearingData || {};
    const isConciliationStage = (activeExpandedH.hearing_type === 'Conciliation' || caseItem.case_status === 'Conciliation');
    const isMediationStage = !isPaanyaya && !isConciliationStage;
    const maxAtt = isPaanyaya ? (window.AGAP_SETTINGS?.paanyaya_max_attempts || 6) : (window.AGAP_SETTINGS?.summons_max_attempts || 6);

    let stageBadgeText = '';
    let docBadgeText = '';

    const activeAttForHeader = (window.activePartyAttemptsState?.[`${caseId}_${partyType || 'Respondent'}`]?.attempts || [])
        .find(a => Number(a.delivery_id) === Number(deliveryId) || Number(a.attempt_number) === Number(attemptNumber))
        || (activeExpandedH.deliveries || []).find(d => Number(d.delivery_id) === Number(deliveryId) || d.party_type === partyType)
        || null;
    const attFormType = String(replacement?.form_type || activeAttForHeader?.form_type || caseItem?.form_type || '');
    if (replacement) {
        docBadgeText = replacement.form_type;
        stageBadgeText = `${partyType} · Rescheduled hearing`;
    } else if (isPaanyaya) {
        docBadgeText = `${caseItem.paanyaya_stage_type || 'Paanyaya'} Invitation`;
        stageBadgeText = `Paanyaya Stage · Invitation Attempt ${attemptNumber} of ${maxAtt}`;
    } else if (/19/.test(attFormType)) {
        docBadgeText = 'KP Form No. 19 – Show Cause Notice (Respondent)';
        stageBadgeText = `Show Cause · KP Form 19 Notice Attempt ${attemptNumber} of ${maxAtt}`;
    } else if (/18/.test(attFormType)) {
        docBadgeText = 'KP Form No. 18 – Show Cause Notice (Complainant)';
        stageBadgeText = `Show Cause · KP Form 18 Notice Attempt ${attemptNumber} of ${maxAtt}`;
    } else if (isConciliationStage) {
        docBadgeText = 'KP Form No. 12 – Notice of Hearing (Conciliation)';
        stageBadgeText = `Conciliation Stage · KP Form 12 Notice Attempt ${attemptNumber} of ${maxAtt}`;
    } else {
        docBadgeText = (partyType === 'Respondent') ? 'KP Form No. 9 – Summons' : 'KP Form No. 8 – Notice of Hearing';
        stageBadgeText = (partyType === 'Respondent')
            ? `Mediation Stage · KP Form 9 Summons Attempt ${attemptNumber} of ${maxAtt}`
            : 'Mediation Stage · KP Form 8 Complainant Notice';
    }

    if (partyBadge) {
        partyBadge.textContent = stageBadgeText;
        partyBadge.className = partyType === 'Respondent' ? 'drawer-badge drawer-badge-party-resp' : 'drawer-badge drawer-badge-party-comp';
    }
    if (docBadge) {
        docBadge.textContent = docBadgeText;
    }
    if (titleEl) {
        titleEl.textContent = isEditMode ? `Edit Officer's Return` : `Log Officer's Return`;
    }
    if (subTitleEl) {
        subTitleEl.textContent = isEditMode
            ? `Update delivery outcome, remarks, and details for ${displayParty}`
            : `Record delivery result and proof of service for ${displayParty}`;
    }

    const submitBtn = document.getElementById('submitOfficerReturnBtn');
    if (submitBtn) {
        submitBtn.innerHTML = isEditMode
            ? `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg> Update Officer's Return`
            : `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg> Save Officer's Return`;
    }

    const statusSelect = document.getElementById('returnDeliveryStatus');
    if (statusSelect) {
        const rawStat = String(currentStatus || '').trim();
        if (['Served Personal', 'Served Substituted', 'Served Refused', 'Unserved'].includes(rawStat)) {
            statusSelect.value = rawStat;
        } else if (rawStat.toLowerCase().startsWith('unserved')) {
            statusSelect.value = 'Unserved';
        } else if (rawStat.toLowerCase().startsWith('served')) {
            statusSelect.value = 'Served Personal';
        } else {
            statusSelect.value = 'Served Personal';
        }
    }

    const getLiveLocalMax = (bufferMinutes = 2) => {
        const d = new Date(Date.now() + bufferMinutes * 60000);
        return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    };
    const nowLocal = new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16);
    const servedAtInput = document.getElementById('returnServedAt');
    if (servedAtInput) {
        servedAtInput.value = replacement?.served_at ? replacement.served_at.replace(' ', 'T').slice(0, 16) : nowLocal;
        servedAtInput.max = getLiveLocalMax(2);
        if (servedAtInput.dataset.liveMaxBound !== '1') {
            servedAtInput.dataset.liveMaxBound = '1';
            const syncServedMax = () => { servedAtInput.max = getLiveLocalMax(2); };
            servedAtInput.addEventListener('focus', syncServedMax);
            servedAtInput.addEventListener('input', syncServedMax);
            servedAtInput.addEventListener('change', syncServedMax);
        }
    }

    const recipientInput = document.getElementById('returnRecipientName');
    if (recipientInput) {
        recipientInput.value = currentRecipient || '';
    }

    const relInput = document.getElementById('returnRelationship');
    if (relInput) {
        relInput.value = currentRelationship || '';
    }

    const remarksInput = document.getElementById('returnRemarks');
    if (remarksInput) {
        remarksInput.value = currentNotes || '';
    }

    const unservedReasonInput = document.getElementById('returnUnservedReason');
    if (unservedReasonInput) {
        if (currentStatus === 'Served Refused') {
            unservedReasonInput.value = 'Refused';
        } else if (currentStatus === 'Unserved' || String(currentStatus || '').toLowerCase().startsWith('unserved')) {
            unservedReasonInput.value = currentUnservedReason || 'Moved Out';
        } else {
            unservedReasonInput.value = '';
        }
    }

    const failNotesInput = document.getElementById('returnFailureNotes');
    if (failNotesInput) {
        failNotesInput.value = replacement?.failure_notes || (String(currentStatus || '').toLowerCase().startsWith('unserved') ? (currentNotes || '') : '');
    }

    const proofImgInput = document.getElementById('returnProofImage');
    if (proofImgInput) proofImgInput.value = '';
    const servedBySelect = document.getElementById('returnServedBy');
    if (servedBySelect) {
        const stateObj = window.activePartyAttemptsState?.[`${caseId}_${partyType || 'Respondent'}`];
        const attempts = stateObj?.attempts || [];
        const activeAtt = attempts.find(a => Number(a.attempt_number) === Number(attemptNumber || 1)) || attempts[attempts.length - 1];
        const isPendingAttempt = !isEditMode || !activeAtt?.delivery_status || String(activeAtt.delivery_status).toLowerCase() === 'pending' || String(activeAtt.delivery_status).toLowerCase() === 'pending service';
        const targetServerId = Number(
            replacement?.served_by
            || (!isPendingAttempt && activeAtt?.served_by_user_id)
            || (!isPendingAttempt && activeAtt?.served_by)
            || window.AGAP_CURRENT_USER_ID
            || 0
        );
        if (targetServerId && Array.from(servedBySelect.options).some(o => Number(o.value) === targetServerId)) {
            servedBySelect.value = String(targetServerId);
        } else if (window.AGAP_CURRENT_USER_ID && Array.from(servedBySelect.options).some(o => Number(o.value) === Number(window.AGAP_CURRENT_USER_ID))) {
            servedBySelect.value = String(window.AGAP_CURRENT_USER_ID);
        }
        servedBySelect.onchange = function() {
            const selOpt = servedBySelect.options[servedBySelect.selectedIndex];
            const summaryServerEl = document.getElementById('drawerSummaryServerName');
            if (summaryServerEl && selOpt) {
                summaryServerEl.textContent = selOpt.getAttribute('data-officer-name') || selOpt.textContent.split('—')[0].trim();
            }
        };
    }

    handleDeliveryStatusChange();
    if (replacement) {
        const history = document.getElementById('drawerAttemptStepperSection');
        if (history) history.style.display = 'none';
    } else {
        populateDrawerAttemptHistory(partyType || 'Respondent', caseId, attemptNumber || 1);
    }

    modal.classList.add('is-open');
    if (overlay) overlay.classList.add('is-open');
}
window.openOfficerReturnModal = openOfficerReturnModal;

function closeOfficerReturnModal() {
    const modal = document.getElementById('officerReturnModal');
    const overlay = document.getElementById('officerReturnDrawerOverlay');
    if (modal) modal.classList.remove('is-open');
    if (overlay) overlay.classList.remove('is-open');
}
window.closeOfficerReturnModal = closeOfficerReturnModal;

function handleDeliveryStatusChange() {
    const status = document.getElementById('returnDeliveryStatus')?.value;
    const servedAtGroup = document.getElementById('servedAtGroup');
    const recipientGroup = document.getElementById('recipientNameGroup');
    const relGroup = document.getElementById('relationshipGroup');
    const unservedReasonGroup = document.getElementById('unservedReasonGroup');
    const failNotesGroup = document.getElementById('failureNotesGroup');
    const recipientReqStar = document.getElementById('recipientReqStar');
    const unservedReasonEl = document.getElementById('returnUnservedReason');

    if (status === 'Unserved') {
        if (servedAtGroup) servedAtGroup.style.display = 'none';
        if (recipientGroup) recipientGroup.style.display = 'none';
        if (relGroup) relGroup.style.display = 'none';
        if (unservedReasonGroup) unservedReasonGroup.style.display = 'block';
        if (failNotesGroup) failNotesGroup.style.display = 'block';
        if (unservedReasonEl && (!unservedReasonEl.value || unservedReasonEl.value === 'Refused')) {
            unservedReasonEl.value = 'Moved Out';
        }
    } else if (status === 'Served Substituted') {
        if (servedAtGroup) servedAtGroup.style.display = 'block';
        if (recipientGroup) recipientGroup.style.display = 'block';
        if (relGroup) relGroup.style.display = 'block';
        if (unservedReasonGroup) unservedReasonGroup.style.display = 'none';
        if (failNotesGroup) failNotesGroup.style.display = 'none';
        if (recipientReqStar) recipientReqStar.style.display = 'inline';
        if (unservedReasonEl) unservedReasonEl.value = '';
    } else if (status === 'Served Refused') {
        if (servedAtGroup) servedAtGroup.style.display = 'block';
        if (recipientGroup) recipientGroup.style.display = 'block';
        if (relGroup) relGroup.style.display = 'none';
        if (unservedReasonGroup) unservedReasonGroup.style.display = 'none';
        if (failNotesGroup) failNotesGroup.style.display = 'none';
        if (recipientReqStar) recipientReqStar.style.display = 'none';
        if (unservedReasonEl) unservedReasonEl.value = 'Refused';
    } else {
        // Served Personal
        if (servedAtGroup) servedAtGroup.style.display = 'block';
        if (recipientGroup) recipientGroup.style.display = 'block';
        if (relGroup) relGroup.style.display = 'none';
        if (unservedReasonGroup) unservedReasonGroup.style.display = 'none';
        if (failNotesGroup) failNotesGroup.style.display = 'none';
        if (recipientReqStar) recipientReqStar.style.display = 'inline';
        if (unservedReasonEl) unservedReasonEl.value = '';
    }
}
window.handleDeliveryStatusChange = handleDeliveryStatusChange;

async function submitOfficerReturn(event) {
    if (event) event.preventDefault();
    const form = document.getElementById('officerReturnForm');
    const submitBtn = document.getElementById('submitOfficerReturnBtn');
    if (!form) return;

    const status = document.getElementById('returnDeliveryStatus')?.value;
    const recipientName = document.getElementById('returnRecipientName')?.value.trim();
    const relationship = document.getElementById('returnRelationship')?.value.trim();
    const failureNotes = document.getElementById('returnFailureNotes')?.value.trim();
    const servedAt = document.getElementById('returnServedAt')?.value;

    if (status === 'Served Personal' && !recipientName) {
        window.agapNotify?.('Please enter the recipient name for personal service.', 'error');
        return;
    }
    if (status === 'Served Substituted') {
        if (!recipientName) {
            window.agapNotify?.('Recipient name is required for substituted service.', 'error');
            return;
        }
        if (!relationship) {
            window.agapNotify?.('Relationship to the party is required for substituted service.', 'error');
            return;
        }
    }
    if (status === 'Unserved' && !failureNotes) {
        window.agapNotify?.('Please provide detailed failure notes for unserved summon.', 'error');
        return;
    }
    if (status !== 'Unserved' && servedAt) {
        const servedDateObj = new Date(servedAt);
        if (servedDateObj > new Date()) {
            window.agapNotify?.('Service date and time cannot be in the future.', 'error');
            return;
        }
    }

    const isEditMode = Boolean(document.getElementById('returnDeliveryId')?.value);
    const cancelReturnBtn = document.getElementById('cancelReturnBtn') || form.querySelector('button[type="button"][onclick*="close"]') || document.querySelector('.proof-drawer-close');
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true" style="display:inline-block;width:0.9rem;height:0.9rem;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;vertical-align:text-bottom;animation:spinner-border .75s linear infinite;margin-right:6px;"></span> ' + (isEditMode ? 'Updating Officer\'s Return...' : 'Saving Officer\'s Return...');
    }
    if (cancelReturnBtn) cancelReturnBtn.disabled = true;

    try {
        const formData = new FormData(form);
        if (status === 'Served Refused') {
            formData.set('unserved_reason', 'Refused');
        } else if (status !== 'Unserved') {
            formData.set('unserved_reason', '');
        }

        const response = await fetch(proofApiUrl, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin'
        });
        const result = await response.json();

        if (!response.ok || !result.success) {
            throw new Error(result.message || 'Failed to record officer return.');
        }

        if (result.max_attempts_reached) {
            const maxAttVal = Number(window.AGAP_SETTINGS?.summons_max_attempts || 6);
            window.agapNotify?.(result.escalation_prompt || `${maxAttVal} Attempts Failed - Max Reached (Unserved). The hearing schedule has been halted. Please verify the respondent's address with the complainant or refer the case for lack of jurisdiction / non-residence.`, 'warning', `Max Attempts Reached (${maxAttVal}/${maxAttVal} Failed)`, 12000);
        } else {
            window.agapNotify?.(result.message || 'Officer return recorded successfully.', 'success');
        }
        closeOfficerReturnModal();

        const caseId = document.getElementById('returnCaseId')?.value;
        await loadCases();
        const targetCaseId = caseId || activeExpandedCaseId;
        if (targetCaseId) {
            await renderExpandedCaseView(targetCaseId);
            if (typeof renderCaseServiceTimeline === 'function') {
                await renderCaseServiceTimeline(targetCaseId);
            }
        }
    } catch (err) {
        window.agapNotify?.(err.message, 'error');
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = `<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg> ${document.getElementById('returnDeliveryId')?.value ? 'Update Officer\'s Return' : 'Save Officer\'s Return'}`;
        }
        if (cancelReturnBtn) cancelReturnBtn.disabled = false;
    }
}
window.submitOfficerReturn = submitOfficerReturn;

/* ==========================================================================
   Page Initialization
   ========================================================================== */

document.addEventListener('DOMContentLoaded', async () => {
    setupProofFilterTabs();
    const refreshBtn = document.getElementById('refreshCasesBtn');
    if (refreshBtn) {
        refreshBtn.addEventListener('click', async () => {
            refreshBtn.disabled = true;
            try {
                await loadCases();
                if (activeExpandedCaseId) {
                    await renderExpandedCaseView(activeExpandedCaseId);
                }
                window.agapNotify?.('Case records refreshed successfully.', 'success', 'Proof of Service');
            } catch (e) {
                window.agapNotify?.(e.message || 'Failed to refresh records.', 'error');
            } finally {
                refreshBtn.disabled = false;
            }
        });
    }

    const urlParams = new URLSearchParams(window.location.search);
    const requestedCaseId = urlParams.get('case_id') || '';
    const requestedComplaintId = urlParams.get('complaint_id') || '';
    const requestedPartyType = (urlParams.get('party_type') || urlParams.get('party') || '').trim();
    const shouldOpenReturn = urlParams.get('open_return') === '1';

    try {
        await loadCases(requestedCaseId);

        let targetCase = null;
        if (requestedCaseId) {
            targetCase = allLoadedSummonCases.find(c => Number(c.case_id) === Number(requestedCaseId));
        }
        if (!targetCase && requestedComplaintId) {
            targetCase = allLoadedSummonCases.find(c => Number(c.complaint_id) === Number(requestedComplaintId) || Number(c.case_id) === Number(requestedComplaintId));
        }

        if (targetCase) {
            // Setup Back Link
            const backLink = document.getElementById('backLink');
            const backLinkLabel = document.getElementById('backLinkLabel');
            const userRoleId = Number(window.AGAP_USER_ROLE_ID || window.AGAP_SETTINGS?.user_role_id || 0);
            if (backLink && userRoleId !== 4) {
                backLink.href = `../complaints/complaint-details.php?id=${encodeURIComponent(targetCase.complaint_id || targetCase.case_id)}&tab=paanyaya`;
                if (backLinkLabel) {
                    backLinkLabel.textContent = `Back to Case Details (${targetCase.case_number || targetCase.complaint_number || 'Paanyaya'})`;
                }
                backLink.hidden = false;
            } else if (backLink) {
                backLink.hidden = true;
            }

            if (String(activeExpandedCaseId) !== String(targetCase.case_id)) {
                await toggleExpandCase(targetCase.case_id);
            }

            if (shouldOpenReturn && !isClerkMonitorOnly()) {
                setTimeout(() => {
                    const activeHearing = window.activeExpandedHearingData || {};
                    if (activeHearing.replacement_notices?.length) return;
                    const respAttempts = activeHearing.respondent_attempts || [];
                    const compAttempts = activeHearing.complainant_attempts || [];
                    const compDeliv = activeHearing.complainant_delivery || activeHearing.deliveries?.find(d => d.party_type === 'Complainant');
                    const respDeliv = activeHearing.deliveries?.find(d => d.party_type === 'Respondent');

                    // Determine target party based on URL param or pending status
                    let targetParty = 'Respondent';
                    if (requestedPartyType.toLowerCase() === 'complainant') {
                        targetParty = 'Complainant';
                    } else if (requestedPartyType.toLowerCase() === 'respondent') {
                        targetParty = 'Respondent';
                    } else {
                        const anyRespServed = respAttempts.some(a => a.is_served) || Boolean(respDeliv?.delivery_status && respDeliv.delivery_status !== 'Pending' && respDeliv.delivery_status.startsWith('Served'));
                        const anyCompServed = compAttempts.some(a => a.is_served) || Boolean(compDeliv?.delivery_status && compDeliv.delivery_status !== 'Pending' && compDeliv.delivery_status.startsWith('Served'));
                        if (!anyRespServed) {
                            targetParty = 'Respondent';
                        } else if (!anyCompServed) {
                            targetParty = 'Complainant';
                        } else {
                            targetParty = 'Respondent';
                        }
                    }

                    const targetAttempts = (targetParty === 'Complainant') ? compAttempts : respAttempts;
                    const targetDeliv = (targetParty === 'Complainant') ? compDeliv : respDeliv;
                    const pendingAttempt = targetAttempts.find(a => a.is_pending) || targetAttempts[targetAttempts.length - 1] || null;
                    const nextAttemptNum = pendingAttempt ? (pendingAttempt.attempt_number || 1) : (targetAttempts.length > 0 ? targetAttempts.length : 1);
                    const partyResidentId = Number(pendingAttempt?.resident_id || targetDeliv?.resident_id || 0);
                    const partyName = pendingAttempt?.recipient_name || targetDeliv?.recipient_name || (targetParty === 'Complainant' ? targetCase.complainant_names : targetCase.respondent_names) || targetParty;
                    const deliveryId = pendingAttempt?.delivery_id || targetDeliv?.delivery_id || null;
                    const curStatus = pendingAttempt?.delivery_status || targetDeliv?.delivery_status || 'Pending';
                    const curRel = pendingAttempt?.relationship || targetDeliv?.relationship || '';
                    const curRemarks = pendingAttempt?.remarks || targetDeliv?.remarks || '';
                    const curUnserved = pendingAttempt?.unserved_reason || targetDeliv?.unserved_reason || '';

                    openOfficerReturnModal(
                        targetParty,
                        partyResidentId,
                        activeHearing.hearing_id,
                        targetCase.case_id,
                        curStatus,
                        partyName,
                        curRel,
                        curRemarks,
                        curUnserved,
                        nextAttemptNum,
                        deliveryId
                    );
                }, 400);
            }
        }
    } catch (error) {
        resetCaseView();
        setGpsMessage(error.message || 'Unable to load available cases.');
    }
});

/* ==========================================================================
   Case Service History & Multi-Form Delivered Timeline
   ========================================================================== */

async function renderCaseServiceTimeline(caseId) {
    const section = document.getElementById('caseServiceTimelineSection');
    const container = document.getElementById('caseServiceTimelineContainer');
    const subtitle = document.getElementById('timelineCaseSubtitle');
    if (!section || !container) return;

    section.style.display = 'block';
    container.innerHTML = '<div style="text-align: center; color: #64748b; padding: 24px;"><div style="display: inline-block; width: 20px; height: 20px; border: 2px solid #0284c7; border-top-color: transparent; border-radius: 50%; animation: spin 0.8s linear infinite;"></div> Loading case service history & delivered forms timeline...</div>';

    try {
        const res = await gpsApi(`${proofApiUrl}?case_id=${encodeURIComponent(caseId)}&mode=timeline`);
        if (!res.success || !res.stages) {
            container.innerHTML = `<div style="text-align: center; color: #dc2626; padding: 16px;">${escapeGpsHtml(res.message || 'Unable to load service timeline.')}</div>`;
            return;
        }

        if (subtitle) {
            subtitle.textContent = `Chronological stream of all statutory invitations, notices, summons, and officer returns for Case ${res.case_number} (${res.case_status})`;
        }

        let html = '';
        res.stages.forEach(stg => {
            const items = stg.items || [];
            let badgeStyle = 'background: #f1f5f9; color: #64748b;';
            if (stg.badge === 'In Progress') badgeStyle = 'background: #e0f2fe; color: #0369a1;';
            else if (stg.badge === 'Concluded' || stg.badge === 'Completed') badgeStyle = 'background: #dcfce7; color: #15803d;';

            html += `
                <div class="timeline-stage-group" style="margin-bottom: 22px; border: 1px solid #e2e8f0; border-radius: 10px; overflow: hidden; background: #fff;">
                    <div style="background: #f8fafc; padding: 12px 18px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                        <div>
                            <strong style="font-size: 0.95rem; color: #0f172a;">${escapeGpsHtml(stg.stage_name)}</strong>
                            <span style="font-size: 0.8rem; color: #64748b; margin-left: 8px;">${escapeGpsHtml(stg.stage_title)}</span>
                        </div>
                        <span style="${badgeStyle} font-size: 0.75rem; font-weight: 700; padding: 3px 10px; border-radius: 9999px;">
                            ${escapeGpsHtml(stg.badge)}
                        </span>
                    </div>
                    <div style="padding: 14px 18px;">
            `;

            if (items.length === 0) {
                html += `
                    <div style="color: #94a3b8; font-size: 0.84rem; font-style: italic; padding: 8px 0;">
                        No statutory documents or service attempts recorded for this stage.
                    </div>
                `;
            } else {
                const renderTimelineItemCard = (item) => {
                    let pillBg = '#f1f5f9';
                    let pillColor = '#475569';
                    let pillIcon = '•';
                    if (item.status_pill === 'served-personal') {
                        pillBg = '#dcfce7'; pillColor = '#15803d'; pillIcon = '✓';
                    } else if (item.status_pill === 'served-substituted') {
                        pillBg = '#e0f2fe'; pillColor = '#0369a1'; pillIcon = '✓';
                    } else if (item.status_pill === 'refused') {
                        pillBg = '#fef3c7'; pillColor = '#b45309'; pillIcon = '!';
                    } else if (item.status_pill === 'unserved') {
                        pillBg = '#fee2e2'; pillColor = '#b91c1c'; pillIcon = '✕';
                    }

                    const formattedDate = item.service_datetime ? formatDateTime(item.service_datetime) : 'Pending / Not Recorded';

                    return `
                        <div style="display: flex; gap: 12px; align-items: flex-start; padding: 11px 14px; background: #fafafa; border: 1px solid #eef2f6; border-radius: 8px;">
                            <div style="flex: 1; min-width: 0;">
                                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 4px;">
                                    <div>
                                        <strong style="color: #0f172a; font-size: 0.88rem;">${escapeGpsHtml(item.document_code)}</strong>
                                        <span style="font-size: 0.78rem; color: #475569; margin-left: 6px;">${escapeGpsHtml(item.document_title)}</span>
                                        ${item.attempt_label ? `<span style="margin-left: 6px; background: #e0f2fe; color: #0369a1; font-size: 0.72rem; font-weight: 700; padding: 1px 7px; border-radius: 999px;">${escapeGpsHtml(item.attempt_label)}</span>` : ''}
                                    </div>
                                    <span style="background: ${pillBg}; color: ${pillColor}; font-size: 0.73rem; font-weight: 700; padding: 2px 9px; border-radius: 9999px; display: inline-flex; align-items: center; gap: 4px;">
                                        ${pillIcon} ${escapeGpsHtml(item.delivery_status)}
                                    </span>
                                </div>
                                <div style="font-size: 0.8rem; color: #475569; margin-bottom: 4px; display: flex; flex-wrap: wrap; gap: 12px;">
                                    <span>Recipient: <strong>${escapeGpsHtml(item.recipient_name)}</strong> (${escapeGpsHtml(item.party_type)})</span>
                                    <span>Server: <strong>${escapeGpsHtml(item.served_by_name)}</strong></span>
                                    <span>Timestamp: <strong>${escapeGpsHtml(formattedDate)}</strong></span>
                                    ${item.unserved_reason ? `<span style="color: #dc2626;">Reason: <strong>${escapeGpsHtml(item.unserved_reason)}</strong></span>` : ''}
                                </div>
                                ${item.remarks ? `<div style="font-size: 0.76rem; color: #64748b; font-style: italic; margin-bottom: 4px;">Notes: ${escapeGpsHtml(item.remarks)}</div>` : ''}
                                <div style="display: flex; gap: 10px; align-items: center; font-size: 0.78rem;">
                                    ${item.preview_url ? `<a href="${item.preview_url}" target="_blank" style="color: #0284c7; text-decoration: none; font-weight: 600;">View Document</a>` : ''}
                                    ${item.proof_file_path ? `<a href="../../${escapeGpsHtml(item.proof_file_path)}" target="_blank" style="color: #16a34a; text-decoration: none; font-weight: 600;">View Photo Proof</a>` : ''}
                                </div>
                            </div>
                        </div>
                    `;
                };

                const latestItem = items[items.length - 1];
                const olderItems = items.slice(0, items.length - 1);
                html += `<div style="display: flex; flex-direction: column; gap: 10px;">`;
                html += renderTimelineItemCard(latestItem);
                if (olderItems.length > 0) {
                    html += `
                        <details class="timeline-collapsed-attempts">
                            <summary style="cursor: pointer; font-size: 0.78rem; font-weight: 700; color: #0284c7; padding: 6px 10px; background: #f0f9ff; border: 1px dashed #bae6fd; border-radius: 6px; user-select: none;">
                                +${olderItems.length} older attempt${olderItems.length > 1 ? 's' : ''} collapsed — Click to expand stage history
                            </summary>
                            <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 8px;">
                                ${olderItems.map(it => renderTimelineItemCard(it)).join('')}
                            </div>
                        </details>
                    `;
                }
                html += `</div>`;
            }

            html += `</div></div>`;
        });

        container.innerHTML = html;
    } catch (e) {
        console.error('renderCaseServiceTimeline error:', e);
        container.innerHTML = `<div style="text-align: center; color: #dc2626; padding: 16px;">Failed to load timeline: ${escapeGpsHtml(e.message)}</div>`;
    }
}
window.renderCaseServiceTimeline = renderCaseServiceTimeline;

function toggleTimelineVisibility() {
    const container = document.getElementById('caseServiceTimelineContainer');
    const btn = document.getElementById('toggleTimelineBtn');
    if (!container || !btn) return;
    if (container.style.display === 'none') {
        container.style.display = 'block';
        btn.textContent = 'Collapse Timeline';
    } else {
        container.style.display = 'none';
        btn.textContent = 'Expand Timeline';
    }
}
window.toggleTimelineVisibility = toggleTimelineVisibility;
