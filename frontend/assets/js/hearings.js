const canManageHearings = window.AGAP_HEARINGS?.canManage === true;
let calendarHearings = [];
let calendarCursor = new Date(new Date().getFullYear(), new Date().getMonth(), 1);
let pendingScheduleForm = null;
let currentPage = 1;
const pageSize = 25;
let currentAttendanceFilter = 'all';
let activeHearingAttendanceData = null;
let selectedCalendarDate = '';

document.addEventListener('DOMContentLoaded', async () => {
    bindCalendarControls();
    bindSearchControls();
    bindAttendanceFilterControls();
    bindAttendanceForm();
    await Promise.all([loadHearings(), loadCombinedRecords(1)]);
    if (!canManageHearings) return;
    await loadCases();
    bindReviewForm('addHearingForm', closeAddHearingModal);
    bindReviewForm('editHearingForm', closeEditHearingModal);
    document.getElementById('confirmHearingSchedule')?.addEventListener('click', confirmHearingSchedule);
    configureCreateDateValidation();

    const editDateInput = document.getElementById('editHearingDate');
    if (editDateInput) {
        editDateInput.addEventListener('input', () => validateHearingDateInput(editDateInput));
        editDateInput.addEventListener('change', () => validateHearingDateInput(editDateInput));
    }

    const params = new URLSearchParams(window.location.search);
    if (params.get('hearing_id')) {
        if (params.get('open_attendance') && typeof editHearing === 'function') {
            editHearing(params.get('hearing_id'));
        } else if (typeof viewHearing === 'function') {
            viewHearing(params.get('hearing_id'));
        }
    } else if (params.get('case_id')) {
        openAddHearingModal();
    }

    if (params.get('q') || params.get('status') || params.get('hearing_type') || params.get('date_from') || params.get('date_to')) {
        const details = document.getElementById('hearingsSearchCard');
        if (details) details.open = true;
        if (params.get('q')) {
            const kw = document.getElementById('searchKeyword');
            if (kw) kw.value = params.get('q');
            const clearBtn = document.getElementById('clearSearchInput');
            if (clearBtn) clearBtn.style.display = 'block';
        }
        if (params.get('status')) {
            const st = document.getElementById('searchStatus');
            if (st) st.value = params.get('status');
        }
        if (params.get('hearing_type')) {
            const ht = document.getElementById('searchHearingType');
            if (ht) ht.value = params.get('hearing_type');
        }
        if (params.get('date_from')) {
            const df = document.getElementById('searchDateFrom');
            if (df) df.value = params.get('date_from');
        }
        if (params.get('date_to')) {
            const dt = document.getElementById('searchDateTo');
            if (dt) dt.value = params.get('date_to');
        }
        if (typeof updateActiveFilterBadge === 'function') {
            updateActiveFilterBadge();
        }
    }
});

async function api(url, options = {}) {
    const response = await fetch(url, options);
    const result = await response.json().catch(() => ({ success: false, message: 'Invalid server response.' }));
    if (!response.ok || result.success === false) {
        const error = new Error(result.message || 'Request failed.');
        error.data = result;
        error.alternative_slots = result.alternative_slots || [];
        throw error;
    }
    return result;
}

async function loadHearings() {
    try {
        const result = await api('../../../backend/api/hearings/calendar.php');
        calendarHearings = result.data || [];
        renderCalendar();
        updateNextSchedule();
    } catch (error) {
        console.error('Error loading calendar hearings:', error);
    }
}

async function loadDeadlines() {
    // Kept for backward compatibility if invoked
    return [];
}

async function loadCombinedRecords(page = 1, targetDate = null) {
    currentPage = page;
    if (targetDate !== null) {
        selectedCalendarDate = targetDate;
    }
    const table = document.getElementById('combinedTable');
    if (!table) return;

    table.innerHTML = window.agapSkeleton?.tableRows(4) || '<tr><td colspan="4" class="empty-state">Loading hearings and deadlines...</td></tr>';

    const q = document.getElementById('searchKeyword')?.value.trim() || '';
    const status = document.getElementById('searchStatus')?.value || '';
    const hearingType = document.getElementById('searchHearingType')?.value || '';
    const dateFrom = document.getElementById('searchDateFrom')?.value || '';
    const dateTo = document.getElementById('searchDateTo')?.value || '';

    const params = new URLSearchParams();
    params.set('page', page);
    if (q) params.set('q', q);
    if (status) params.set('status', status);
    if (hearingType) params.set('hearing_type', hearingType);
    if (dateFrom) params.set('date_from', dateFrom);
    if (dateTo) params.set('date_to', dateTo);
    if (currentAttendanceFilter && currentAttendanceFilter !== 'all') {
        params.set('attendance', currentAttendanceFilter);
    }
    if (selectedCalendarDate) {
        params.set('date', selectedCalendarDate);
    }

    try {
        const result = await api('../../../backend/api/hearings/list.php?' + params.toString());
        const records = result.data || [];
        const pagination = result.pagination || { total_records: records.length, per_page: pageSize, current_page: page, total_pages: 1 };

        if (!records.length) {
            const emptyLabel = selectedCalendarDate
                ? `No scheduled hearings or deadlines for ${formatFriendlyDate(selectedCalendarDate)}.`
                : 'No deadlines due today.';
            table.innerHTML = `<tr><td colspan="4" class="empty-state">${escapeHtml(emptyLabel)}</td></tr>`;
            renderPagination(pagination);
            return;
        }

        table.innerHTML = records.map((item) => `
            <tr>
                <td>${item.case_number ? `<span class="badge-case-docket">${escapeHtml(item.case_number)}</span>` : '<span class="empty-cell">—</span>'}</td>
                <td><span class="hearing-type ${getTypeBadgeClass(item)}">${escapeHtml(item.hearing_type)}</span></td>
                <td>${renderTimeCell(item)}</td>
                <td class="action-cell">${renderActionsCell(item)}</td>
            </tr>
        `).join('');

        table.querySelectorAll('[data-view]').forEach((button) => button.addEventListener('click', () => viewHearing(button.dataset.view)));
        table.querySelectorAll('[data-edit]').forEach((button) => button.addEventListener('click', () => editHearing(button.dataset.edit)));
        table.querySelectorAll('[data-nonappearance]').forEach((button) => button.addEventListener('click', () => openNonappearanceModal(button.dataset.nonappearance)));
        table.querySelectorAll('[data-reissue]').forEach((button) => button.addEventListener('click', () => reissueSummons(button.dataset.reissue)));
        table.querySelectorAll('[data-attendance]').forEach((button) => button.addEventListener('click', () => openHearingAttendanceModal(button.dataset.attendance)));

        renderPagination(pagination);
    } catch (error) {
        table.innerHTML = `<tr><td colspan="4" class="empty-state">${escapeHtml(error.message)}</td></tr>`;
        renderPagination({ total_records: 0, per_page: pageSize, current_page: 1, total_pages: 1 });
    }
}

function renderAttendanceCell(item) {
    if (item.record_type !== 'hearing') {
        return '<span class="empty-cell">—</span>';
    }
    const total = Number(item.attendance_count) || 0;
    const unjustified = Number(item.unjustified_absent_count) || 0;
    const excused = Number(item.excused_count) || 0;
    const present = Number(item.present_count) || 0;

    if (total === 0) {
        return '<span class="badge-attendance-pending">Pending Intake</span>';
    }
    if (unjustified > 0) {
        return `<span class="badge-attendance-unjustified" title="${unjustified} absent party; service status must be reviewed">${unjustified} Absent — service review</span>`;
    }
    if (excused > 0) {
        return `<span class="badge-attendance-excused" title="${excused} party excused / justified absence">${excused} Excused</span>`;
    }
    if (present >= 2) {
        return '<span class="badge-attendance-present" title="Both parties appeared">Both Present</span>';
    }
    return `<span class="badge-attendance-present" title="${present} party present">${present} Present</span>`;
}

function renderComplaintCell(item) {
    const number = item.complaint_number ? escapeHtml(item.complaint_number) : '';
    const title = item.complaint_title ? escapeHtml(item.complaint_title) : '';
    if (!number && !title) return '<span class="empty-cell">—</span>';
    return `<div class="complaint-cell">${number ? `<span class="complaint-no">${number}</span>` : ''}${title ? `<span class="complaint-title">${title}</span>` : ''}</div>`;
}

function renderDateTimeCell(item) {
    if (!item.schedule_date) return '<span class="empty-cell">—</span>';
    const dateObj = new Date(item.schedule_date.replace(' ', 'T'));
    if (isNaN(dateObj.getTime())) {
        return escapeHtml(item.schedule_date);
    }
    const dateStr = dateObj.toLocaleDateString('en-US', {
        month: 'short',
        day: 'numeric',
        year: 'numeric'
    });
    if (item.record_type === 'deadline') {
        return `<div class="table-datetime"><span class="datetime-date">${escapeHtml(dateStr)}</span></div>`;
    }
    const timeStr = dateObj.toLocaleTimeString('en-US', {
        hour: 'numeric',
        minute: '2-digit',
        hour12: true
    });
    return `<div class="table-datetime"><span class="datetime-date">${escapeHtml(dateStr)}</span><span class="datetime-time">${escapeHtml(timeStr)}</span></div>`;
}

function getStatusBadgeClass(status) {
    switch (status) {
        case 'Scheduled': return 'badge-status-scheduled';
        case 'Pending': return 'badge-status-pending';
        case 'Completed': return 'badge-status-completed';
        case 'Overdue': return 'badge-status-overdue';
        default: return 'badge-status-default';
    }
}

function getTypeBadgeClass(item) {
    const type = item.hearing_type || '';
    if (type.includes('Mediation Period') || type.includes('Conciliation Period') || type.includes('Extension')) {
        return 'hearing-type-deadline';
    }
    if (type.includes('Mediation')) return 'hearing-type-mediation';
    if (type.includes('Conciliation')) return 'hearing-type-conciliation';
    return 'hearing-type-default';
}

function renderTimeCell(item) {
    if (!item.schedule_date) return '<span class="empty-cell">—</span>';
    if (item.record_type === 'deadline') {
        return '<span class="time-due-badge">Due Today</span>';
    }
    const dateObj = new Date(item.schedule_date.replace(' ', 'T'));
    let timeStr = item.schedule_date;
    if (!isNaN(dateObj.getTime())) {
        timeStr = dateObj.toLocaleTimeString('en-US', {
            hour: 'numeric',
            minute: '2-digit',
            hour12: true
        });
    }

    const compIn = (item.complainant_attendance === 'Present' || item.complainant_attendance === 'Late');
    const respIn = (item.respondent_attendance === 'Present' || item.respondent_attendance === 'Late');
    const isBothReady = compIn && respIn;
    const qStatus = item.queue_status || (isBothReady ? 'Ready' : 'Waiting');

    const now = new Date();
    const isPastCallTime = (qStatus !== 'In_Session' && qStatus !== 'Concluded' && item.status !== 'Completed' && !isNaN(dateObj.getTime()) && dateObj < now);
    const delayMinutes = isPastCallTime ? Math.floor((now - dateObj) / 60000) : 0;

    let badge = '';
    if (qStatus === 'In_Session') {
        badge = `<span style="display:block; font-size:0.7rem; font-weight:700; color:#1e40af; background:#dbeafe; padding:1px 5px; border-radius:3px; margin-top:2px;">In Session</span>`;
    } else if (isBothReady || qStatus === 'Ready') {
        badge = `<span style="display:block; font-size:0.7rem; font-weight:800; color:#15803d; background:#dcfce7; padding:1px 5px; border-radius:3px; margin-top:2px;">Complete &amp; Ready</span>`;
    } else if (qStatus === 'Standby') {
        badge = `<span style="display:block; font-size:0.7rem; font-weight:700; color:#b45309; background:#fef3c7; padding:1px 5px; border-radius:3px; margin-top:2px;">Standby</span>`;
    } else if (qStatus === 'Concluded' || item.status === 'Completed') {
        badge = `<span style="display:block; font-size:0.7rem; font-weight:600; color:#475569; background:#f1f5f9; padding:1px 5px; border-radius:3px; margin-top:2px;">Concluded (${item.actual_duration_minutes || item.duration_minutes || 45}m)</span>`;
    } else {
        badge = `<span style="display:block; font-size:0.7rem; font-weight:600; color:#64748b; margin-top:2px;">Waiting (${compIn ? '1/2' : (respIn ? '1/2' : '0/2')})</span>`;
    }

    if (delayMinutes >= 60 && !isBothReady && qStatus !== 'Standby' && qStatus !== 'In_Session' && qStatus !== 'Concluded') {
        badge += `<span style="display:block; font-size:0.68rem; font-weight:700; color:#dc2626; background:#fee2e2; padding:1px 5px; border-radius:3px; margin-top:2px;">Delayed (${delayMinutes}m)</span>`;
    } else if (delayMinutes > 0 && delayMinutes < 60 && !isBothReady && qStatus !== 'Standby' && qStatus !== 'In_Session' && qStatus !== 'Concluded') {
        badge += `<span style="display:block; font-size:0.68rem; font-weight:600; color:#b45309; background:#fef3c7; padding:1px 5px; border-radius:3px; margin-top:2px;">Grace Period (${delayMinutes}m)</span>`;
    }

    return `<span class="hearing-time-text">${escapeHtml(timeStr)}</span>${badge}`;
}

function renderActionsCell(item) {
    if (item.record_type === 'hearing') {
        const id = Number(item.record_id);
        const compIn = (item.complainant_attendance === 'Present' || item.complainant_attendance === 'Late');
        const respIn = (item.respondent_attendance === 'Present' || item.respondent_attendance === 'Late');
        const isBothReady = compIn && respIn;
        const qStatus = item.queue_status || (isBothReady ? 'Ready' : 'Waiting');
        const isInSession = (qStatus === 'In_Session');
        const isStandby = (qStatus === 'Standby');
        const isConcluded = (qStatus === 'Concluded' || item.status === 'Completed');

        let docketBtns = '';
        if (canManageHearings && !isConcluded) {
            if (!isInSession) {
                // A later ready case may be called before an incomplete earlier case.
                if (isBothReady) docketBtns += `
                    <button type="button" onclick="startDocketHearingSession(${id})" style="font-size:0.72rem; padding:3px 7px; border-radius:4px; background:${isBothReady ? '#16a34a' : '#2563eb'}; color:#fff; border:none; cursor:pointer;" title="Call to Session / Start Hearing (Out-of-Order Activation)">▶️ Start</button>
                `;
                docketBtns += `
                    <button type="button" onclick="toggleDocketStandbyHearing(${id}, ${isStandby ? 'false' : 'true'})" style="font-size:0.72rem; padding:3px 7px; border-radius:4px; background:#fef3c7; color:#b45309; border:1px solid #fde68a; cursor:pointer;" title="${isStandby ? 'Resume from Standby' : 'Put on Standby'}">${isStandby ? '▶️ Resume' : 'Standby'}</button>
                `;
            } else {
                docketBtns += `
                    <button type="button" onclick="concludeDocketHearingSession(${id})" style="font-size:0.72rem; padding:3px 7px; border-radius:4px; background:#b91c1c; color:#fff; border:none; cursor:pointer;" title="Conclude Session">End</button>
                `;
            }
        }

        return `
            <div style="display:flex; gap:4px; align-items:center; flex-wrap:wrap;">
                ${docketBtns}
                <button type="button" class="btn-action-view" ${canManageHearings ? `data-edit="${id}" title="Update Hearing Session"` : `data-view="${id}" title="View Hearing Details"`}>${canManageHearings ? 'Update' : 'View'}</button>
            </div>
        `;
    }
    if (item.case_id) {
        return `<a href="../cases/case-details.php?id=${encodeURIComponent(item.case_id)}" class="btn-action-view" style="text-decoration:none; display:inline-flex;" title="View Case Details">View</a>`;
    }
    return '<span class="empty-cell">—</span>';
}

async function checkInDocketHearing(hearingId, partyType, status, residentId = null) {
    try {
        const payload = { action: 'check_in', hearing_id: hearingId, party_type: partyType, status: status };
        if (residentId) payload.resident_id = residentId;
        const res = await api('../../../backend/api/hearings/queue.php', {
            method: 'POST',
            body: JSON.stringify(payload)
        });
        if (res.success) {
            setMessage(res.message, true);
            loadCombinedRecords(currentPage, selectedCalendarDate);
        }
    } catch (e) {
        setMessage(e.message || 'Error updating party check-in', false);
    }
}

async function toggleDocketStandbyHearing(hearingId, standby) {
    try {
        const res = await api('../../../backend/api/hearings/queue.php', {
            method: 'POST',
            body: JSON.stringify({ action: 'standby', hearing_id: hearingId, standby: standby ? 1 : 0 })
        });
        if (res.success) {
            setMessage(res.message, true);
            loadCombinedRecords(currentPage, selectedCalendarDate);
        }
    } catch (e) {
        setMessage(e.message || 'Error updating standby status', false);
    }
}

async function startDocketHearingSession(hearingId) {
    if (!confirm('Call this hearing to session? Actual start time will be recorded.')) return;
    try {
        const res = await api('../../../backend/api/hearings/queue.php', {
            method: 'POST',
            body: JSON.stringify({ action: 'start_session', hearing_id: hearingId })
        });
        if (res.success) {
            setMessage(res.message, true);
            loadCombinedRecords(currentPage, selectedCalendarDate);
        }
    } catch (e) {
        setMessage(e.message || 'Error starting session', false);
    }
}

async function concludeDocketHearingSession(hearingId) {
    if (!confirm('Conclude this hearing session? Actual end time and duration will be recorded.')) return;
    try {
        const res = await api('../../../backend/api/hearings/queue.php', {
            method: 'POST',
            body: JSON.stringify({ action: 'conclude_session', hearing_id: hearingId })
        });
        if (res.success) {
            setMessage(res.message, true);
            loadCombinedRecords(currentPage, selectedCalendarDate);
        }
    } catch (e) {
        setMessage(e.message || 'Error concluding session', false);
    }
}

window.checkInDocketHearing = checkInDocketHearing;
window.toggleDocketStandbyHearing = toggleDocketStandbyHearing;
window.startDocketHearingSession = startDocketHearingSession;
window.concludeDocketHearingSession = concludeDocketHearingSession;

function renderPagination(pagination) {
    const container = document.getElementById('hearingPagination');
    const summary = document.getElementById('hearingPaginationSummary');
    const controls = document.getElementById('hearingPaginationControls');
    if (!container || !summary || !controls || !pagination) return;

    const total = Number(pagination.total_records) || 0;
    const limit = Number(pagination.per_page) || pageSize;
    const page = Number(pagination.current_page) || 1;
    const totalPages = Number(pagination.total_pages) || 1;

    if (total === 0) {
        container.style.display = 'none';
        return;
    }

    container.style.display = 'flex';
    const first = total > 0 ? ((page - 1) * limit) + 1 : 0;
    const last = Math.min(page * limit, total);
    summary.textContent = `Showing ${first}–${last} of ${total} record${total === 1 ? '' : 's'}`;

    controls.replaceChildren();

    const createBtn = (label, pageNum, disabled = false, current = false, isNav = false) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `complaints-page-btn ${current ? 'active current' : ''} ${isNav ? 'complaints-page-nav-btn' : ''}`;
        btn.textContent = label;
        btn.disabled = disabled;
        if (current) btn.setAttribute('aria-current', 'page');
        btn.addEventListener('click', () => {
            if (page !== pageNum && !disabled) {
                loadCombinedRecords(pageNum);
                const tableContainer = document.querySelector('.table-container');
                if (tableContainer) {
                    tableContainer.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                }
            }
        });
        return btn;
    };

    // Previous button
    controls.appendChild(createBtn('Previous', page - 1, page <= 1, false, true));

    // Page number buttons
    const maxButtons = 5;
    let startPage = Math.max(1, page - Math.floor(maxButtons / 2));
    let endPage = Math.min(totalPages, startPage + maxButtons - 1);
    if (endPage - startPage < maxButtons - 1) {
        startPage = Math.max(1, endPage - maxButtons + 1);
    }

    if (startPage > 1) {
        controls.appendChild(createBtn('1', 1, false, page === 1));
        if (startPage > 2) {
            const ellipsis = document.createElement('span');
            ellipsis.className = 'pagination-ellipsis';
            ellipsis.textContent = '…';
            controls.appendChild(ellipsis);
        }
    }

    for (let p = startPage; p <= endPage; p++) {
        controls.appendChild(createBtn(String(p), p, false, p === page));
    }

    if (endPage < totalPages) {
        if (endPage < totalPages - 1) {
            const ellipsis = document.createElement('span');
            ellipsis.className = 'pagination-ellipsis';
            ellipsis.textContent = '…';
            controls.appendChild(ellipsis);
        }
        controls.appendChild(createBtn(String(totalPages), totalPages, false, page === totalPages));
    }

    // Next button
    controls.appendChild(createBtn('Next', page + 1, page >= totalPages, false, true));
}

function bindSearchControls() {
    const details = document.getElementById('hearingsSearchCard');
    const form = document.getElementById('hearingsSearchForm');
    const keywordInput = document.getElementById('searchKeyword');
    const clearInputBtn = document.getElementById('clearSearchInput');
    const clearBtn = document.getElementById('btnClearSearch');
    const toggleText = document.getElementById('searchToggleText');

    if (details && toggleText) {
        details.addEventListener('toggle', () => {
            toggleText.textContent = details.open ? 'Hide Filters' : 'Show Filters';
        });
    }

    if (keywordInput && clearInputBtn) {
        keywordInput.addEventListener('input', () => {
            clearInputBtn.style.display = keywordInput.value.trim() ? 'block' : 'none';
            updateActiveFilterBadge();
        });

        clearInputBtn.addEventListener('click', () => {
            keywordInput.value = '';
            clearInputBtn.style.display = 'none';
            updateActiveFilterBadge();
            loadCombinedRecords(1);
        });
    }

    ['searchStatus', 'searchHearingType', 'searchDateFrom', 'searchDateTo'].forEach((id) => {
        const el = document.getElementById(id);
        if (el) {
            el.addEventListener('change', updateActiveFilterBadge);
        }
    });

    if (form) {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            updateActiveFilterBadge();
            loadCombinedRecords(1);
        });
    }

    if (clearBtn) {
        clearBtn.addEventListener('click', () => {
            if (keywordInput) keywordInput.value = '';
            if (clearInputBtn) clearInputBtn.style.display = 'none';
            const statusSelect = document.getElementById('searchStatus');
            if (statusSelect) statusSelect.value = '';
            const typeSelect = document.getElementById('searchHearingType');
            if (typeSelect) typeSelect.value = '';
            const dateFromInput = document.getElementById('searchDateFrom');
            if (dateFromInput) dateFromInput.value = '';
            const dateToInput = document.getElementById('searchDateTo');
            if (dateToInput) dateToInput.value = '';

            selectedCalendarDate = '';
            document.querySelectorAll('.calendar-day-selected').forEach((c) => c.classList.remove('calendar-day-selected'));
            updateScheduleBadgeText('');

            updateActiveFilterBadge();
            loadCombinedRecords(1, '');
        });
    }

    updateActiveFilterBadge();
}

function updateActiveFilterBadge() {
    const q = document.getElementById('searchKeyword')?.value.trim() || '';
    const status = document.getElementById('searchStatus')?.value || '';
    const hearingType = document.getElementById('searchHearingType')?.value || '';
    const dateFrom = document.getElementById('searchDateFrom')?.value || '';
    const dateTo = document.getElementById('searchDateTo')?.value || '';

    let activeCount = 0;
    if (q) activeCount++;
    if (status) activeCount++;
    if (hearingType) activeCount++;
    if (dateFrom) activeCount++;
    if (dateTo) activeCount++;

    const badge = document.getElementById('activeFilterBadge');
    if (badge) {
        if (activeCount > 0) {
            badge.textContent = `${activeCount} filter${activeCount > 1 ? 's' : ''} active`;
            badge.style.display = 'inline-flex';
        } else {
            badge.style.display = 'none';
        }
    }

    const details = document.getElementById('hearingsSearchCard');
    const toggleText = document.getElementById('searchToggleText');
    if (details && toggleText) {
        toggleText.textContent = details.open ? 'Hide Filters' : 'Show Filters';
    }
}

async function loadCases() {
    const select = document.getElementById('hearingCaseId'); if (!select) return;
    try {
        const response = await fetch('../../../backend/api/cases/list.php'); const cases = await response.json();
        if (!response.ok) throw new Error(cases.message || 'Unable to load cases.');
        select.replaceChildren(new Option('Select a case', ''));
        cases.filter((item) => item.case_status !== 'Archived').forEach((item) => {
            const option = new Option(`${item.case_number} - ${item.complaint_title}`, item.case_id);
            option.dataset.docketDate = item.docket_date || '';
            option.dataset.filingDate = item.filing_date || item.docket_date || '';
            option.dataset.firstHearingDeadline = item.first_hearing_deadline || '';
            option.dataset.caseStatus = item.case_status || '';
            option.dataset.isLapsed = item.mediation_timer?.is_lapsed ? '1' : '0';
            option.dataset.isPaused = item.mediation_timer?.is_paused ? '1' : '0';
            option.dataset.pauseReason = item.mediation_timer?.pause_reason || '';
            option.dataset.hasConciliationTeam = item.has_conciliation_team ? '1' : '0';
            option.dataset.conciliationTeamMessage = item.conciliation_team_message || '';
            option.dataset.latestHearingDate = item.latest_hearing_date || '';
            select.add(option);
        });
        const params = new URLSearchParams(window.location.search);
        const caseId = params.get('case_id');
        if (caseId && [...select.options].some((option) => option.value === caseId)) select.value = caseId;
        updateNextSchedule();
    } catch (error) { select.replaceChildren(new Option(error.message, '')); }
}

function getCaseLatestHearingDate(caseId) {
    if (!caseId) return '';
    const activeHearings = calendarHearings.filter(
        (item) => String(item.case_id) === String(caseId) &&
                  item.status !== 'Cancelled' &&
                  Number(item.is_superseded) !== 1
    );
    if (activeHearings.length) {
        activeHearings.sort((a, b) => new Date(b.hearing_date.replace(' ', 'T')) - new Date(a.hearing_date.replace(' ', 'T')));
        return activeHearings[0].hearing_date;
    }
    const select = document.getElementById('hearingCaseId');
    const opt = select?.querySelector(`option[value="${caseId}"]`);
    return opt?.dataset.latestHearingDate || '';
}

function calculateBusinessDays(startDate, daysToAdd = 15, holidayList = null) {
    if (typeof window.calculateBusinessDays === 'function' && window.calculateBusinessDays !== calculateBusinessDays) {
        return window.calculateBusinessDays(startDate, daysToAdd, holidayList);
    }
    const fixedHolidays = holidayList || [
        '01-01', '04-09', '05-01', '06-12', '08-21', '11-01', '11-02', '11-30', '12-08', '12-25', '12-30', '12-31'
    ];
    let cur = new Date(startDate);
    cur.setHours(0, 0, 0, 0);
    let added = 0;
    while (added < daysToAdd) {
        cur.setDate(cur.getDate() + 1);
        const day = cur.getDay(); // 0 = Sun, 6 = Sat
        if (day === 0 || day === 6) continue;
        const mm = String(cur.getMonth() + 1).padStart(2, '0');
        const dd = String(cur.getDate()).padStart(2, '0');
        if (fixedHolidays.includes(`${mm}-${dd}`)) continue;
        added++;
    }
    const yyyy = cur.getFullYear();
    const mm = String(cur.getMonth() + 1).padStart(2, '0');
    const dd = String(cur.getDate()).padStart(2, '0');
    return `${yyyy}-${mm}-${dd}`;
}
window.calculateBusinessDays = calculateBusinessDays;

function validateHearingDateInput(dateInput) {
    if (!dateInput) return true;
    const value = dateInput.value;

    // -- Helper: render the inline hint element associated with this input --
    // Convention: the hint element immediately follows the input in the DOM,
    // identified by data-for="<input.id>" or by being the next .date-validation-hint sibling.
    const hintEl = dateInput.id
        ? document.querySelector(`.date-validation-hint[data-for="${dateInput.id}"]`)
        : null;

    const setHint = (msg, valid = false) => {
        if (!hintEl) return;
        if (!msg) {
            hintEl.classList.remove('is-active', 'is-valid');
            hintEl.querySelector('.hint-msg').textContent = '';
        } else {
            hintEl.classList.add('is-active');
            hintEl.classList.toggle('is-valid', valid);
            hintEl.querySelector('.hint-msg').textContent = msg;
        }
    };

    const submitBtn = document.querySelector('#addHearingForm button[type="submit"]');

    const markError = (msg) => {
        dateInput.setCustomValidity(msg);
        dateInput.classList.add('date-input-error');
        dateInput.classList.remove('date-input-valid');
        setHint(msg, false);
        if (submitBtn && dateInput.id === 'hearingDate') {
            submitBtn.disabled = true;
            submitBtn.title = msg;
        }
        return false;
    };

    const markValid = (msg = '') => {
        dateInput.setCustomValidity('');
        dateInput.classList.remove('date-input-error');
        if (value) {
            dateInput.classList.add('date-input-valid');
            setHint(msg || 'Valid schedule — weekday, within office hours.', true);
        } else {
            dateInput.classList.remove('date-input-valid');
            setHint('');
        }
        if (submitBtn && dateInput.id === 'hearingDate') {
            submitBtn.disabled = false;
            submitBtn.title = '';
        }
        return true;
    };

    if (!value) {
        dateInput.setCustomValidity('');
        dateInput.classList.remove('date-input-error', 'date-input-valid');
        setHint('');
        return true;
    }

    const dateObj = new Date(value);
    if (isNaN(dateObj.getTime())) {
        return markError('Please enter a valid date and time.');
    }

    // Barangay Tumana Stage-Specific Day & Time Rules
    const hearingTypeSelect = document.getElementById('hearingType') || document.getElementById('schedHearingType');
    const hType = hearingTypeSelect?.value || 'Mediation';
    const dayOfWeek = dateObj.getDay(); // 0 = Sun, 2 = Tue, 6 = Sat
    const hour = dateObj.getHours();

    if (hType === 'Mediation') {
        if (dayOfWeek !== 2) {
            return markError('Formal Mediation sessions for Barangay Tumana are conducted exclusively on Tuesdays.');
        }
        if (hour < 13 || hour >= 17) {
            return markError('Formal Mediation sessions are conducted exclusively in the afternoon (1:00 PM – 5:00 PM).');
        }
    } else if (hType === 'Conciliation') {
        if (dayOfWeek === 0 || dayOfWeek === 6) {
            return markError('Conciliation hearings cannot be scheduled on weekends.');
        }
        if (dayOfWeek === 2) {
            if (hour < 8 || hour >= 12) {
                return markError('Conciliation hearings on Tuesdays are permitted only in the morning (8:00 AM – 12:00 PM). Tuesday afternoons (1:00 PM – 5:00 PM) are exclusively reserved for Formal Mediation in the Lupon Court Room.');
            }
        } else {
            if ((hour < 8 || hour >= 17) || (hour >= 12 && hour < 13)) {
                return markError('Conciliation hearings must be during regular office hours (8:00 AM – 12:00 PM & 1:00 PM – 5:00 PM, excluding 12-1 PM lunch break).');
            }
        }
    }

    const selectedDay = value.slice(0, 10);

    // 15-working-day statutory restriction removed

    // 2. Existing hearing date progression check (same day or prior date relative to booked hearings)
    const latestDay = dateInput.dataset.latestHearingDay;
    const latestFormatted = dateInput.dataset.latestHearingFormatted || latestDay;
    if (latestDay) {
        if (selectedDay <= latestDay) {
            return markError(`A hearing for this case is already booked on ${latestFormatted}. You cannot schedule another hearing on the same day or on any prior date.`);
        }
    }

    // 3. Min date check if set
    if (dateInput.min && value < dateInput.min) {
        return markError('Hearing date and time cannot be in the past.');
    }

    return markValid();
}

function updateDateRestrictions() {
    const date = document.getElementById('hearingDate');
    const caseSelect = document.getElementById('hearingCaseId');
    const statutoryBadge = document.getElementById('hearing15DayStatutoryBadge');
    const statutoryDeadlineEl = document.getElementById('hearing15DayDeadlineDate');
    if (!date || !caseSelect) return;

    const caseId = caseSelect.value;
    if (!caseId) {
        date.removeAttribute('min');
        date.removeAttribute('max');
        delete date.dataset.firstHearingDeadline;
        delete date.dataset.filingDate;
        delete date.dataset.isFirstHearing;
        delete date.dataset.latestHearingDay;
        delete date.dataset.latestHearingFormatted;
        if (statutoryBadge) statutoryBadge.style.display = 'none';
        validateHearingDateInput(date);
        return;
    }

    const selectedOption = caseSelect.selectedOptions[0];
    const caseStatus = selectedOption?.dataset.caseStatus || '';
    const hearings = calendarHearings.filter((item) => String(item.case_id) === String(caseId));
    const mediationCount = hearings.filter((item) => item.hearing_type === 'Mediation').length;
    const isFirstMediation = (caseStatus !== 'Conciliation' && mediationCount === 0);

    const latestDateStr = getCaseLatestHearingDate(caseId);

    if (caseId && latestDateStr) {
        const latestDay = latestDateStr.slice(0, 10);
        date.dataset.latestHearingDay = latestDay;
        date.dataset.latestHearingFormatted = formatFriendlyDate(latestDay);
    } else {
        delete date.dataset.latestHearingDay;
        delete date.dataset.latestHearingFormatted;
    }

    if (isFirstMediation) {
        const filingDate = selectedOption?.dataset.filingDate || selectedOption?.dataset.docketDate || '';
        let deadline = selectedOption?.dataset.firstHearingDeadline || '';
        if (!deadline && filingDate) {
            deadline = calculateBusinessDays(filingDate, 15);
        }

        date.dataset.isFirstHearing = '1';
        date.dataset.filingDate = filingDate;
        date.dataset.firstHearingDeadline = deadline;

        const today = new Date();
        const todayStr = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
        const minDay = (filingDate && filingDate > todayStr) ? filingDate : todayStr;
        date.min = `${minDay}T08:00`;

        if (statutoryBadge) statutoryBadge.style.display = 'none';
        if (!date.value) {
            const defaultDate = calculateBusinessDays(minDay, 2);
            date.value = `${defaultDate}T09:00`;
            handleHearingDateOrDurationChange();
        }
    } else {
        date.removeAttribute('max');
        delete date.dataset.firstHearingDeadline;
        delete date.dataset.isFirstHearing;
        delete date.dataset.filingDate;
        if (statutoryBadge) statutoryBadge.style.display = 'none';

        if (latestDateStr) {
            const latestDay = latestDateStr.slice(0, 10);
            const nextDay = new Date(latestDay + 'T00:00:00');
            nextDay.setDate(nextDay.getDate() + 1);
            while (nextDay.getDay() === 0 || nextDay.getDay() === 6) {
                nextDay.setDate(nextDay.getDate() + 1);
            }
            const nextDayStr = `${nextDay.getFullYear()}-${String(nextDay.getMonth() + 1).padStart(2, '0')}-${String(nextDay.getDate()).padStart(2, '0')}`;
            date.min = `${nextDayStr}T08:00`;
        } else {
            const today = new Date();
            const todayStr = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`;
            date.min = `${todayStr}T08:00`;
        }
    }

    validateHearingDateInput(date);
}

function configureCreateDateValidation() {
    const date = document.getElementById('hearingDate');
    const caseSelect = document.getElementById('hearingCaseId');
    if (!date || !caseSelect) return;

    date.addEventListener('input', () => validateHearingDateInput(date));
    date.addEventListener('change', () => validateHearingDateInput(date));
    caseSelect.addEventListener('change', () => {
        updateDateRestrictions();
        updateNextSchedule();
    });
    updateDateRestrictions();
}

function updateNextSchedule() {
    const select = document.getElementById('hearingCaseId'); const type = document.getElementById('hearingType'); const help = document.getElementById('hearingProgressionHelp');
    const submitBtn = document.querySelector('#addHearingForm button[type="submit"]');
    if (!select || !type || !help) return;
    const caseId = select.value;
    type.replaceChildren();
    updateDateRestrictions();

    if (!caseId) {
        type.add(new Option('Select a case first', '')); type.disabled = true;
        help.textContent = 'Select a case to see its next permitted schedule.';
        if (submitBtn) { submitBtn.disabled = false; submitBtn.title = ''; }
        return;
    }

    const selectedOption = select.selectedOptions[0];
    const caseStatus = selectedOption?.dataset.caseStatus || '';
    const isLapsed = selectedOption?.dataset.isLapsed === '1';
    const isPaused = selectedOption?.dataset.isPaused === '1';
    const pauseReason = selectedOption?.dataset.pauseReason || '';
    const hasConciliationTeam = selectedOption?.dataset.hasConciliationTeam === '1';

    const hearings = calendarHearings.filter((item) => String(item.case_id) === String(caseId));
    const mediationCount = hearings.filter((item) => item.hearing_type === 'Mediation').length;
    const conciliationCount = hearings.filter((item) => item.hearing_type === 'Conciliation').length;
    let typeValue = ''; let label = '';

    // Conciliation is unlocked only by an authorized server-side referral.
    // Never infer a stage transition from the number of mediation schedules.
    if (caseStatus === 'Conciliation') {
        if (conciliationCount < 3) {
            typeValue = 'Conciliation';
            label = `${ordinal(conciliationCount + 1)} Conciliation`;
        }
    } else if (mediationCount < 3) {
        if (isPaused) {
            type.add(new Option('Mediation clock paused', ''));
            type.disabled = true;
            help.innerHTML = `<span style="color: #b91c1c; font-weight: 600;">The mediation clock is currently paused (${escapeHtml(pauseReason || 'Suspension')}).</span> Resume the clock before scheduling a hearing.`;
            if (submitBtn) { submitBtn.disabled = true; submitBtn.title = 'Mediation clock is paused.'; }
            return;
        }

        // 15-day mediation lapsed restriction removed

        typeValue = 'Mediation';
        label = `${ordinal(mediationCount + 1)} Mediation`;
    } else {
        type.add(new Option('Mediation outcome required', ''));
        type.disabled = true;
        help.innerHTML = `
            <span style="color: #92400e; font-weight: 600;">Two mediation sessions are on record.</span>
            Record and approve the mediation outcome before referring the case to Pangkat. Conciliation cannot be scheduled from the session count alone.
        `;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.title = 'Record and approve a mediation outcome before referring to Pangkat.';
        }
        return;
    }

    if (!typeValue) {
        type.add(new Option('No further schedules permitted', '')); type.disabled = true;
        help.textContent = 'No further Conciliation schedules are permitted for this case.';
        if (submitBtn) { submitBtn.disabled = true; submitBtn.title = 'All schedules completed for this case.'; }
        return;
    }

    // Validation: Admin is for Mediation ONLY. Before booking Conciliation, Lupon team must be chosen.
    if (typeValue === 'Conciliation' && !hasConciliationTeam) {
        type.add(new Option(`${label} (Lupon team required)`, ''));
        type.disabled = true;
        help.innerHTML = `
            <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: 6px; padding: 10px 12px; margin-top: 6px;">
                <strong style="color: #991b1b; display: block; margin-bottom: 4px; font-size: 0.88rem;">Lupon Case Team Required:</strong>
                <span style="color: #7f1d1d; font-size: 0.84rem; display: block; line-height: 1.45;">
                    Before you can book a Conciliation hearing, you must choose your 3-member Lupon team on Case Team Assignment first.
                    The Administrator is for Mediation only.
                </span>
                ${Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2
                    ? `<a href="../complaints/complaint-list.php?status=Ongoing%20Docket" style="display: inline-block; margin-top: 6px; color: #1e40af; font-weight: 600; text-decoration: underline; font-size: 0.84rem;">Open Ongoing Docket &amp; Conciliation &rarr;</a>`
                    : `<a href="../cases/case-list.php?assign_case_id=${encodeURIComponent(caseId)}#caseAssignments" style="display: inline-block; margin-top: 6px; color: #1e40af; font-weight: 600; text-decoration: underline; font-size: 0.84rem;">Assign Lupon Team in Case Assignments &rarr;</a>`}
            </div>
        `;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.title = 'A 3-member Lupon team must be assigned before booking Conciliation.';
        }
        return;
    }

    type.add(new Option(label, typeValue)); type.disabled = false;
    let helpContent = `The next permitted schedule is ${label}.`;
    const latestDateStr = getCaseLatestHearingDate(caseId);
    if (latestDateStr) {
        const latestDay = latestDateStr.slice(0, 10);
        const nextDay = new Date(latestDay + 'T00:00:00');
        nextDay.setDate(nextDay.getDate() + 1);
        while (nextDay.getDay() === 0 || nextDay.getDay() === 6) {
            nextDay.setDate(nextDay.getDate() + 1);
        }
        const nextDayStr = `${nextDay.getFullYear()}-${String(nextDay.getMonth() + 1).padStart(2, '0')}-${String(nextDay.getDate()).padStart(2, '0')}`;
        helpContent += `
            <div style="margin-top: 8px; color: #1e3a8a; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px; padding: 8px 10px; font-size: 0.83rem;">
                <strong>Latest booked hearing:</strong> ${escapeHtml(formatFriendlyDate(latestDay))}.<br>
                <span>New hearings must be scheduled on or after <strong>${escapeHtml(formatFriendlyDate(nextDayStr))}</strong> (Monday – Friday, 8:00 AM – 5:00 PM).</span>
            </div>
        `;
    }

    help.innerHTML = helpContent;
    if (submitBtn) { submitBtn.disabled = false; submitBtn.title = ''; }
    updateDateRestrictions();
}

function bindReviewForm(id, onSuccess) {
    const form = document.getElementById(id); if (!form) return;
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const dateInput = form.querySelector('[name="hearing_date"]');
        if (dateInput && !validateHearingDateInput(dateInput)) {
            dateInput.reportValidity();
            return;
        }
        if (!form.reportValidity()) return;
        pendingScheduleForm = { form, onSuccess };
        renderScheduleReview(form);
        showModal('reviewHearingModal');
    });
}

function renderScheduleReview(form) {
    const values = Object.fromEntries(new FormData(form));
    const caseLabel = form.querySelector('[name="case_id"]')?.selectedOptions?.[0]?.textContent || 'Current case';
    const details = document.getElementById('reviewHearingDetails');
    const rows = [
        ['Case', caseLabel],
        ['Hearing type', values.hearing_type],
        ['Date & time', formatDateTime(values.hearing_date)],
        ['Venue', values.venue],
        ['Remarks', values.remarks || 'None'],
        ['Rescheduling reason', values.reschedule_reason || 'Not applicable']
    ];
    if (values.past_date_exception_reason?.trim()) {
        rows.push(['Administrator past-date exception reason', values.past_date_exception_reason.trim()]);
    }
    details.replaceChildren();
    rows.forEach(([label, value]) => {
        const dt = document.createElement('dt');
        dt.textContent = label;
        const dd = document.createElement('dd');
        dd.textContent = value;
        details.append(dt, dd);
    });
}

async function confirmHearingSchedule() {
    if (!pendingScheduleForm) return; const { form, onSuccess } = pendingScheduleForm; setMessage('');
    try {
        const data = new FormData(form);
        data.set('schedule_reviewed', '1');
        const result = await api(form.getAttribute('action') || window.location.href, { method: 'POST', body: data });
        setMessage(result.message, true);
        closeReviewHearingModal();
        onSuccess();
        form.reset();
        await Promise.all([loadHearings(), loadCombinedRecords(currentPage)]);
        const params = new URLSearchParams(window.location.search);
        const cId = params.get('case_id') || data.get('case_id');
        if (cId) {
            const box = document.getElementById('hearingMessage');
            if (box) {
                box.innerHTML = `${escapeHtml(result.message || 'Hearing scheduled successfully.')} <a href="../cases/mediation-workspace.php?case_id=${encodeURIComponent(cId)}" style="margin-left: 12px; font-weight: 700; color: #15803d; text-decoration: underline;">&larr; Return to Mediation Workspace</a>`;
            }
        }
    } catch (error) {
        let msgHtml = `<strong>Scheduling Blocked:</strong> ${escapeHtml(error.message)}`;
        if (error.alternative_slots && error.alternative_slots.length) {
            msgHtml += `<div style="margin-top: 10px; font-size: 0.85rem;"><strong>Available Alternative Slots:</strong><div style="display: flex; gap: 8px; flex-wrap: wrap; margin-top: 6px;">`;
            error.alternative_slots.forEach((s) => {
                msgHtml += `<button type="button" class="btn-secondary" style="font-size: 0.78rem; padding: 4px 10px; border-radius: 4px; background: #fff; cursor: pointer;" onclick="applySuggestedSlot('${escapeHtml(s.datetime)}')">${escapeHtml(s.formatted_date)} (${escapeHtml(s.start_time)} - ${escapeHtml(s.end_time)})</button>`;
            });
            msgHtml += `</div></div>`;
        }
        const box = document.getElementById('hearingMessage');
        if (box) {
            box.className = 'alert error';
            box.innerHTML = msgHtml;
            box.style.display = 'block';
        } else {
            setMessage(error.message);
        }
        closeReviewHearingModal();
    } finally {
        pendingScheduleForm = null;
    }
}

function applySuggestedSlot(datetimeStr) {
    const addDateInput = document.getElementById('hearingDate');
    const editDateInput = document.getElementById('editHearingDate');
    const targetInput = (addDateInput && addDateInput.offsetParent !== null) ? addDateInput : editDateInput;
    if (targetInput && datetimeStr) {
        targetInput.value = datetimeStr.replace(' ', 'T').substring(0, 16);
        validateHearingDateInput(targetInput);
        setMessage(`Applied suggested slot: ${datetimeStr}. Click Review Schedule to proceed.`, true);
    }
}
window.applySuggestedSlot = applySuggestedSlot;

async function getHearing(id) { return (await api('../../../backend/api/hearings/view.php?id=' + encodeURIComponent(id))).data; }
async function viewHearing(id) {
    try {
        const item = await getHearing(id);
        const details = document.getElementById('hearingDetails');
        details.replaceChildren();
        const absence = item.nonappearance ? `${item.nonappearance.resident_name} (${item.nonappearance.party_type}) - pending action` : 'None recorded';
        const typeStr = (hearingLabel(item) || '').toLowerCase();
        let processContext = 'Stage 1: Punong Barangay Mediation (RA 7160 Sec. 410b) — 15-day statutory conciliation presided by Barangay Captain';
        if (typeStr.includes('conciliation') || typeStr.includes('pangkat')) {
            processContext = 'Stage 2: Pangkat Conciliation (RA 7160 Sec. 410c) — 15-day statutory conciliation presided by 3-member Lupon panel';
        } else if (typeStr.includes('show cause') || typeStr.includes('cause')) {
            processContext = 'Administrative Show Cause Proceeding (RA 7160 Sec. 410b/d) — Due process hearing on non-appearance';
        }
        [['Process & Mandate', processContext], ['Case', item.case_number], ['Complaint', `${item.complaint_number} - ${item.complaint_title}`], ['Type', hearingLabel(item)], ['Date & Time', formatDateTime(item.hearing_date)], ['Venue', item.venue], ['Remarks', item.remarks || 'None'], ['Unjustified non-appearance', absence]].forEach(([label, value]) => {
            const dt = document.createElement('dt'); dt.textContent = label;
            const dd = document.createElement('dd'); dd.textContent = value;
            details.append(dt, dd);
        });
        showModal('viewHearingModal');
    } catch (error) {
        setMessage(error.message);
    }
}

async function openNonappearanceModal(id) {
    try {
        const item = await getHearing(id);
        const select = document.getElementById('nonappearanceResident');
        if (select) {
            select.replaceChildren(new Option('Select an absent party', ''));
            (item.parties || []).forEach((party) => select.add(new Option(`${party.party_type}: ${party.resident_name}`, party.resident_id)));
        }
        const nonAppHearingId = document.getElementById('nonappearanceHearingId');
        if (nonAppHearingId) nonAppHearingId.value = item.hearing_id;
        const nonAppRemarks = document.getElementById('nonappearanceRemarks');
        if (nonAppRemarks) nonAppRemarks.value = '';
        showModal('nonappearanceModal');
    } catch (error) { setMessage(error.message); }
}

async function reissueSummons(id) {
    if (!window.confirm('Issue a follow-up summons for the recorded non-appearance?')) return;
    try {
        const data = new FormData(); data.set('hearing_id', id);
        const result = await api('../../../backend/api/summons/reissue-after-nonappearance.php', { method: 'POST', body: data });
        setMessage(result.message, true);
        await Promise.all([loadHearings(), loadCombinedRecords(currentPage)]);
    } catch (error) { setMessage(error.message); }
}

async function editHearing(id) {
    try {
        const editHearingId = document.getElementById('editHearingId');
        if (editHearingId) {
            const item = await getHearing(id);
            editHearingId.value = item.hearing_id;
            const editHearingType = document.getElementById('editHearingType');
            if (editHearingType) editHearingType.value = hearingLabel(item);
            const editHearingTypeValue = document.getElementById('editHearingTypeValue');
            if (editHearingTypeValue) editHearingTypeValue.value = item.hearing_type;
            const editDateInput = document.getElementById('editHearingDate');
            if (editDateInput) {
                editDateInput.value = toDateTimeLocal(item.hearing_date);
                const now = new Date();
                now.setMinutes(now.getMinutes() - now.getTimezoneOffset());
                editDateInput.min = now.toISOString().slice(0, 16);
                validateHearingDateInput(editDateInput);
            }
            const editHearingVenue = document.getElementById('editHearingVenue');
            if (editHearingVenue) editHearingVenue.value = item.venue || '';
            const editHearingRemarks = document.getElementById('editHearingRemarks');
            if (editHearingRemarks) editHearingRemarks.value = item.remarks || '';
            const rescheduleReason = document.getElementById('rescheduleReason');
            if (rescheduleReason) rescheduleReason.value = '';
        }
        await openHearingAttendanceModal(id);
    } catch (error) {
        setMessage(error.message);
    }
}

function bindCalendarControls() {
    document.getElementById('previousMonth')?.addEventListener('click', () => { calendarCursor.setMonth(calendarCursor.getMonth() - 1); renderCalendar(); });
    document.getElementById('nextMonth')?.addEventListener('click', () => { calendarCursor.setMonth(calendarCursor.getMonth() + 1); renderCalendar(); });
    document.getElementById('scheduleDateBadge')?.addEventListener('click', () => {
        resetToToday();
    });
}

function renderCalendar() {
    const calendar = document.getElementById('hearingCalendar');
    const title = document.getElementById('calendarMonth');
    if (!calendar || !title) return;
    title.textContent = calendarCursor.toLocaleDateString([], { month: 'long', year: 'numeric' });
    const year = calendarCursor.getFullYear();
    const month = calendarCursor.getMonth();
    const firstDay = new Date(year, month, 1).getDay();
    const days = new Date(year, month + 1, 0).getDate();
    const byDay = calendarHearings.reduce((groups, item) => {
        const date = new Date(item.hearing_date.replace(' ', 'T'));
        if (date.getFullYear() === year && date.getMonth() === month) (groups[date.getDate()] ||= []).push(item);
        return groups;
    }, {});
    calendar.replaceChildren();
    ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].forEach((day) => {
        const cell = document.createElement('div');
        cell.className = 'calendar-weekday';
        cell.textContent = day;
        calendar.appendChild(cell);
    });
    for (let blank = 0; blank < firstDay; blank += 1) calendar.appendChild(document.createElement('div'));
    for (let day = 1; day <= days; day += 1) {
        const cell = document.createElement('div');
        cell.className = 'calendar-day calendar-day-actionable';
        const dateStr = `${year}-${String(month + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
        cell.dataset.date = dateStr;

        if (selectedCalendarDate === dateStr) {
            cell.classList.add('calendar-day-selected');
        }

        cell.addEventListener('click', () => {
            selectCalendarDate(year, month, day, dateStr);
        });

        if (canManageHearings) {
            cell.addEventListener('dblclick', () => {
                openCalendarSchedule(year, month, day);
            });
        }

        const number = document.createElement('strong');
        number.textContent = day;
        cell.appendChild(number);
        (byDay[day] || []).forEach((item) => {
            const entry = document.createElement('button');
            entry.type = 'button';
            entry.className = 'calendar-hearing';
            entry.textContent = `${new Date(item.hearing_date.replace(' ', 'T')).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })} ${item.case_number}`;
            entry.addEventListener('click', (event) => {
                event.stopPropagation();
                if (canManageHearings) editHearing(item.hearing_id);
                else viewHearing(item.hearing_id);
            });
            cell.appendChild(entry);
        });
        calendar.appendChild(cell);
    }
}

function selectCalendarDate(year, month, day, dateStr) {
    selectedCalendarDate = dateStr;

    document.querySelectorAll('.calendar-day').forEach((c) => {
        if (c.dataset.date === dateStr) {
            c.classList.add('calendar-day-selected');
        } else {
            c.classList.remove('calendar-day-selected');
        }
    });

    const input = document.getElementById('hearingDate');
    if (input) {
        const selected = new Date(year, month, day, 9, 0);
        selected.setMinutes(selected.getMinutes() - selected.getTimezoneOffset());
        input.value = selected.toISOString().slice(0, 16);
    }

    updateScheduleBadgeText(dateStr);
    loadCombinedRecords(1, dateStr);
}

function updateScheduleBadgeText(dateStr) {
    const badgeLabel = document.getElementById('scheduleDateBadgeLabel');
    if (!badgeLabel) return;
    const now = new Date();
    const todayStr = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;

    if (!dateStr || dateStr === todayStr) {
        const todayFormatted = now.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
        badgeLabel.textContent = `Deadlines Due Today: ${todayFormatted} (Current day only)`;
    } else {
        const friendly = formatFriendlyDate(dateStr);
        badgeLabel.textContent = `Scheduled on: ${friendly} (Click to reset to today)`;
    }
}

function resetToToday() {
    selectedCalendarDate = '';
    document.querySelectorAll('.calendar-day-selected').forEach((c) => c.classList.remove('calendar-day-selected'));
    updateScheduleBadgeText('');
    loadCombinedRecords(1, '');
}

function formatFriendlyDate(dateStr) {
    if (!dateStr) return '';
    const parts = dateStr.split('-');
    if (parts.length === 3) {
        const d = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        if (!isNaN(d.getTime())) {
            return d.toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
        }
    }
    return dateStr;
}

function openCalendarSchedule(year, month, day) {
    const input = document.getElementById('hearingDate');
    if (!input) return;
    const selected = new Date(year, month, day, 9, 0);
    const now = new Date();
    if (selected <= now) {
        setMessage('Choose a future date to schedule a hearing.');
        return;
    }
    selected.setMinutes(selected.getMinutes() - selected.getTimezoneOffset());
    input.value = selected.toISOString().slice(0, 16);
    openAddHearingModal();
}

function showAttendanceModalAlert(message, isSuccess = false) {
    const topAlert = document.getElementById('attModalAlert');
    const bottomAlert = document.getElementById('attModalBottomAlert');
    const className = isSuccess ? 'alert success' : 'alert error';

    [topAlert, bottomAlert].forEach((el) => {
        if (!el) return;
        el.textContent = message;
        el.className = className;
        el.style.display = message ? 'block' : 'none';
    });

    if (message) {
        const targetAlert = bottomAlert && bottomAlert.offsetParent ? bottomAlert : topAlert;
        if (targetAlert) {
            targetAlert.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }
}

function clearAttendanceModalAlert() {
    showAttendanceModalAlert('', false);
}

function setMessage(message, success = false) {
    if (window.agapNotify && message) {
        window.agapNotify(message, success ? 'success' : 'error', success ? 'Hearing Updated' : 'Hearing Notice');
    }
    const box = document.getElementById('hearingMessage');
    if (box) {
        box.textContent = '';
        box.className = '';
        box.style.display = 'none';
    }
    const modal = document.getElementById('editHearingModal');
    if (modal && modal.style.display !== 'none') {
        showAttendanceModalAlert(message, success);
    }
}

function escapeHtml(value) {
    const node = document.createElement('div');
    node.textContent = value || '';
    return node.innerHTML;
}

function formatDate(value) {
    return value ? new Date(value + 'T00:00:00').toLocaleDateString() : '';
}

function formatDateTime(value) {
    return value ? new Date(value.replace(' ', 'T')).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' }) : '';
}

function toDateTimeLocal(value) {
    return value ? value.replace(' ', 'T').slice(0, 16) : '';
}

function ordinal(number) {
    return number === 1 ? '1st' : (number === 2 ? '2nd' : (number === 3 ? '3rd' : `${number}th`));
}

function hearingLabel(item) {
    if (!['Mediation', 'Conciliation'].includes(item.hearing_type)) return item.hearing_type;
    const sequence = calendarHearings
        .filter((entry) => String(entry.case_id) === String(item.case_id) && entry.hearing_type === item.hearing_type)
        .sort((left, right) => String(left.created_at).localeCompare(String(right.created_at)) || Number(left.hearing_id) - Number(right.hearing_id))
        .findIndex((entry) => String(entry.hearing_id) === String(item.hearing_id)) + 1;
    return sequence > 0 ? `${ordinal(sequence)} ${item.hearing_type}` : item.hearing_type;
}

function showModal(id) {
    const el = document.getElementById(id);
    if (el) el.style.display = 'flex';
}

function hideModal(id) {
    const el = document.getElementById(id);
    if (el) el.style.display = 'none';
}

function openAddHearingModal() {
    updateNextSchedule();
    loadPresiders();
    const venueInput = document.getElementById('hearingVenue');
    if (venueInput) venueInput.value = 'Lupon Court Room';
    handleHearingDateOrDurationChange();
    showModal('addHearingModal');
}

function closeAddHearingModal() {
    hideModal('addHearingModal');
}

function closeViewHearingModal() {
    hideModal('viewHearingModal');
}

function closeEditHearingModal() {
    hideModal('editHearingModal');
}

function closeReviewHearingModal() {
    hideModal('reviewHearingModal');
    pendingScheduleForm = null;
}

function closeNonappearanceModal() { hideModal('nonappearanceModal'); }

function closeHearingAttendanceModal() {
    hideModal('editHearingModal');
    activeHearingAttendanceData = null;
}

function bindAttendanceFilterControls() {
    document.querySelectorAll('.btn-att-filter').forEach((btn) => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.btn-att-filter').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            currentAttendanceFilter = btn.dataset.attFilter || 'all';
            loadCombinedRecords(1);
        });
    });
}

async function loadAttendanceKPIs() {
    try {
        const res = await api('../../../backend/api/hearings/attendance.php?action=overview');
        const kpis = res.data?.kpis || {
            total_hearings: 0,
            both_present: 0,
            unjustified_absences: 0,
            excused_count: 0,
            pending_count: 0
        };
        const elTotal = document.getElementById('attKpiTotal');
        const elPresent = document.getElementById('attKpiPresent');
        const elUnjustified = document.getElementById('attKpiUnjustified');
        const elExcused = document.getElementById('attKpiExcused');
        const elPending = document.getElementById('attKpiPending');

        if (elTotal) elTotal.textContent = kpis.total_hearings;
        if (elPresent) elPresent.textContent = kpis.both_present;
        if (elUnjustified) elUnjustified.textContent = kpis.unjustified_absences;
        if (elExcused) elExcused.textContent = kpis.excused_count;
        if (elPending) elPending.textContent = kpis.pending_count;
    } catch (err) {
        console.error('Failed to load attendance KPIs:', err);
    }
}

async function openHearingAttendanceModal(hearingId) {
    clearAttendanceModalAlert();
    const container = document.getElementById('attPartiesContainer');
    if (container) {
        container.innerHTML = '<div style="text-align: center; padding: 24px; color: #64748b;">Loading hearing &amp; party records...</div>';
    }
    showModal('editHearingModal');

    try {
        const res = await api(`../../../backend/api/hearings/attendance.php?hearing_id=${encodeURIComponent(hearingId)}`);
        const data = res.data;
        activeHearingAttendanceData = data;

        const attHearingId = document.getElementById('attHearingId');
        if (attHearingId) attHearingId.value = data.hearing_id;
        const metaCase = document.getElementById('attMetaCaseNumber');
        if (metaCase) metaCase.textContent = data.case_number || '—';
        const metaComplaint = document.getElementById('attMetaComplaintTitle');
        if (metaComplaint) metaComplaint.textContent = data.complaint_title || (data.complaint_number ? `Complaint #${data.complaint_number}` : '—');
        const metaType = document.getElementById('attMetaHearingType');
        if (metaType) metaType.textContent = data.hearing_type || '—';
        const metaDateTime = document.getElementById('attMetaDateTime');
        if (metaDateTime) metaDateTime.textContent = data.hearing_date ? formatDateTime(data.hearing_date) : '—';
        const metaVenue = document.getElementById('attMetaVenue');
        if (metaVenue) metaVenue.textContent = data.venue || '—';

        const summonsCount = Number(data.summons_count) || 0;
        const metaSummons = document.getElementById('attMetaSummons');
        if (metaSummons) {
            metaSummons.textContent = summonsCount > 0
                ? `${summonsCount} Summons${summonsCount > 1 ? 'es' : ''} Issued`
                : 'Initial Notice';
        }

        const elevateBtn = document.getElementById('btnElevateToPangkatQuick');
        if (elevateBtn) {
            elevateBtn.style.display = (data.hearing_type === 'Mediation') ? 'inline-flex' : 'none';
        }

        renderAttendanceParties(data.parties || []);
        evaluateLiveAttendanceSituation();
    } catch (err) {
        if (container) {
            container.innerHTML = `<div class="empty-state" style="color: #dc2626;">Error: ${escapeHtml(err.message)}</div>`;
        }
    }
}

function getHearingSummonDeliveryBadge(p) {
    const status = p.summon_delivery_status || (p.service_confirmed ? 'Served' : 'Pending');
    if (status === 'Served Personal' || status === 'Served — Personal') {
        return `<span class="service-status-badge confirmed" title="Personally served to recipient">Served — Personal</span>`;
    } else if (status === 'Served Substituted' || status === 'Served — Substituted') {
        return `<span class="service-status-badge confirmed" title="Substituted service to household/authorized person">Served — Substituted</span>`;
    } else if (status === 'Served Refused' || status === 'Refused to Receive') {
        return `<span class="service-status-badge confirmed" title="Summon tendered; recipient refused to sign or receive">Refused to Receive</span>`;
    } else if (status === 'Served') {
        return `<span class="service-status-badge confirmed" title="Service confirmed">Served</span>`;
    } else if (status === 'Unserved') {
        const reason = p.summon_unserved_reason ? ` (${p.summon_unserved_reason})` : '';
        return `<span class="service-status-badge unserved" title="Hearing summon unserved">Unserved${escapeHtml(reason)}</span>`;
    } else {
        return `<span class="service-status-badge pending" title="Hearing summon delivery pending">Pending Delivery</span>`;
    }
}

function renderAttendanceParties(parties) {
    const container = document.getElementById('attPartiesContainer');
    if (!container) return;

    if (!parties || !parties.length) {
        container.innerHTML = `
            <div style="background: #fffbeb; border: 1px solid #fef08a; padding: 14px 18px; border-radius: 8px; color: #854d0e; font-size: 0.88rem;">
                <strong>Notice:</strong> No registered complainant or respondent profiles are directly linked to this complaint docket. Ensure parties are registered in the resident registry and linked to the complaint.
            </div>
        `;
        return;
    }

    const docOptions = (activeHearingAttendanceData?.available_documents || []).length
        ? activeHearingAttendanceData.available_documents.map(d => `<option value="${d.document_id}">${escapeHtml(d.template_name)} (#${d.document_id}) - ${escapeHtml(d.service_status)}</option>`).join('')
        : '<option value="">No generated documents found</option>';

    const officerOptions = (activeHearingAttendanceData?.summons_servers || []).length
        ? activeHearingAttendanceData.summons_servers.map(s => `<option value="${s.user_id}">${escapeHtml(s.full_name)}</option>`).join('')
        : '<option value="">Current User / Summons Server</option>';

    const waitingParties = parties.filter(p => (p.party_type === 'Complainant' || p.party_type === 'Respondent') && !p.service_confirmed);
    const waitingBannerHtml = waitingParties.length
        ? `<div style="margin-bottom: 12px; padding: 12px 14px; border-radius: 8px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: 0.84rem;">
                <strong>Waiting for verified service (${waitingParties.length}):</strong>
                ${waitingParties.map(p => `${escapeHtml(p.full_name)} (${escapeHtml(p.party_type)}) — ${escapeHtml(p.service_verification?.next_action || 'Serve notice and log Officer Return in Proof of Service')}`).join(' · ')}
           </div>`
        : '';

    container.innerHTML = waitingBannerHtml + parties.map((p) => {
        const isComplainant = p.party_type === 'Complainant';
        const isRespondent = p.party_type === 'Respondent';
        const cardClass = isComplainant ? 'card-complainant' : (isRespondent ? 'card-respondent' : '');
        const badgeClass = isComplainant ? 'party-badge-complainant' : (isRespondent ? 'party-badge-respondent' : 'party-badge-witness');

        let currentChoice = '';
        if (p.attendance_status === 'Present') currentChoice = 'Present';
        else if (p.attendance_status === 'Late') currentChoice = 'Late';
        else if (p.attendance_status === 'Not Served') currentChoice = 'Not Served';
        else if (p.attendance_status === 'Pending Verification') currentChoice = 'Pending Verification';
        else if (p.attendance_status === 'Excused' || Number(p.is_justified) === 1) currentChoice = 'Excused';
        else if (p.attendance_status === 'Absent') currentChoice = 'Unjustified';

        const isExcused = currentChoice === 'Excused';
        const initialStatus = p.party_type === 'Witness'
            ? (p.attendance_status && p.attendance_status !== 'Pending' ? p.attendance_status : 'Present')
            : (['Present', 'Absent', 'Late', 'Excused', 'Not Served', 'Pending Verification'].includes(p.attendance_status)
                ? p.attendance_status
                : (currentChoice === 'Unjustified' ? 'Absent' : currentChoice));
        const sv = p.service_verification || {};
        const nextActionText = sv.next_action || (p.service_confirmed ? 'Service verified — mark Present, Late, Excused, or Failure to Appear.' : 'Serve operative notice in Proof of Service before marking Failure to Appear.');
        const canIssueShowCauseNotice = Boolean(p.service_confirmed && (p.attendance_status === 'Absent' || currentChoice === 'Unjustified') && !isExcused);
        const historyMarkup = (p.service_history || []).length
            ? p.service_history.map((attempt) => `
                <li style="margin-bottom: 6px;">
                    <strong>${escapeHtml(attempt.service_result)}</strong> · ${escapeHtml(formatDateTime(attempt.service_date))} · Officer: ${escapeHtml(attempt.officer_name || 'Summons Server')} · ${attempt.template_name ? escapeHtml(attempt.template_name) : `Document #${Number(attempt.document_id)}`}
                    <br><strong>Return:</strong> ${escapeHtml(attempt.officer_return || '')}
                    ${attempt.reason ? `<br><span style="color: #b91c1c;">Reason: ${escapeHtml(attempt.reason)}</span>` : ''}
                    ${attempt.supporting_file ? `<br><a href="../../../${escapeHtml(attempt.supporting_file)}" target="_blank" style="color: #0284c7; text-decoration: underline; font-size: 0.78rem;">View Attached Return File</a>` : ''}
                </li>
            `).join('')
            : '<li>No service attempts recorded for this hearing.</li>';

        return `
            <div class="party-att-card ${cardClass}" data-resident-id="${Number(p.resident_id)}" data-party-type="${escapeHtml(p.party_type)}" data-party-name="${escapeHtml(p.full_name)}">
                <input type="hidden" class="att-input-status" name="records[${Number(p.resident_id)}][status]" value="${escapeHtml(initialStatus)}">
                <input type="hidden" class="att-input-justified" name="records[${Number(p.resident_id)}][is_justified]" value="${Number(p.is_justified) === 1 ? '1' : '0'}">

                <div class="party-att-header">
                    <div>
                        <span class="${badgeClass}">${escapeHtml(p.party_type)}</span>
                        <span class="party-att-title" style="margin-left: 6px;">${escapeHtml(p.full_name)}</span>
                        <div class="party-att-address">
                            ${p.purok_name ? `Purok: ${escapeHtml(p.purok_name)}` : ''}${p.address ? ` · ${escapeHtml(p.address)}` : ''}
                        </div>
                    </div>
                </div>

                ${isComplainant || isRespondent ? `
                <div class="hearing-service-panel">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span style="font-size: 0.78rem; font-weight: 700; color: #475569; text-transform: uppercase; letter-spacing: 0.03em;">Summon Delivery Status:</span>
                            ${getHearingSummonDeliveryBadge(p)}
                        </div>
                        ${Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) !== 2 ? `
                        <a href="../gps/proof-service.php?case_id=${encodeURIComponent(activeHearingAttendanceData?.case_id || '')}&hearing_id=${encodeURIComponent(activeHearingAttendanceData?.hearing_id || '')}" target="_blank" style="font-size: 0.78rem; font-weight: 600; color: #0284c7; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; background: #f0f9ff; border: 1px solid #bae6fd; padding: 3px 8px; border-radius: 4px;">
                            Record / Retry in Proof of Service &rarr;
                        </a>` : `<span style="font-size: 0.78rem; font-weight: 600; color: #64748b;">Handled by Summons Server</span>`}
                    </div>
                    <div style="margin-top: 6px; font-size: 0.8rem; color: ${p.service_confirmed ? '#166534' : '#92400e'};">
                        <strong>Next Action:</strong> ${escapeHtml(nextActionText)}
                    </div>

                    ${(p.service_history || []).length ? `
                    <details style="margin-top: 6px;">
                        <summary style="font-size: 0.82rem; font-weight: 600; color: #334155; cursor: pointer;">
                            Service History &amp; Officer’s Returns (${p.service_history.length})
                        </summary>
                        <ul class="party-history-list" style="margin-top: 6px;">
                            ${historyMarkup}
                        </ul>
                    </details>
                    ` : ''}
                </div>
                ` : ''}

                ${(isComplainant || isRespondent) ? `
                <div class="att-status-pills">
                    <button type="button" class="att-status-pill-btn ${currentChoice === 'Present' ? 'selected-present' : ''}" data-choice="Present" ${!canManageHearings ? 'disabled' : ''}>
                        Present
                    </button>
                    <button type="button" class="att-status-pill-btn ${currentChoice === 'Unjustified' ? 'selected-unjustified' : ''}" data-choice="Unjustified" ${!canManageHearings || (!p.service_confirmed && (isComplainant || isRespondent)) ? 'disabled title="Confirm delivery for this party on the operative notice before marking Failure to Appear. Select Not Served or Pending Verification instead."' : ''}>
                        Failure to Appear
                    </button>
                    <button type="button" class="att-status-pill-btn ${currentChoice === 'Not Served' ? 'selected-not-served' : ''}" data-choice="Not Served" ${!canManageHearings ? 'disabled' : ''}>
                        Not Served
                    </button>
                    <button type="button" class="att-status-pill-btn ${currentChoice === 'Pending Verification' ? 'selected-not-served' : ''}" data-choice="Pending Verification" ${!canManageHearings ? 'disabled' : ''}>
                        Pending Verification
                    </button>
                    <button type="button" class="att-status-pill-btn ${currentChoice === 'Excused' ? 'selected-excused' : ''}" data-choice="Excused" ${!canManageHearings ? 'disabled' : ''}>
                        Excused / Justified
                    </button>
                    <button type="button" class="att-status-pill-btn ${currentChoice === 'Late' ? 'selected-late' : ''}" data-choice="Late" ${!canManageHearings ? 'disabled' : ''}>
                        Late Appearance
                    </button>
                </div>

                <div class="att-justification-box" id="justBox_${Number(p.resident_id)}" style="${isExcused ? '' : 'display: none;'}">
                    <label for="justReason_${Number(p.resident_id)}">Justification Cause <span class="required-mark">*</span></label>
                    <select id="justReason_${Number(p.resident_id)}" name="records[${Number(p.resident_id)}][justification_reason]" class="form-control" style="width: 100%; font-size: 0.84rem; padding: 4px 8px; border: 1px solid #cbd5e1; border-radius: 4px;" ${!canManageHearings ? 'disabled' : ''}>
                        <option value="Medical Emergency / Illness" ${p.justification_reason === 'Medical Emergency / Illness' ? 'selected' : ''}>Medical Emergency / Illness</option>
                        <option value="Official Duty / Employment Obligation" ${p.justification_reason === 'Official Duty / Employment Obligation' ? 'selected' : ''}>Official Duty / Employment Obligation</option>
                        <option value="Force Majeure / Calamity / Severe Weather" ${p.justification_reason === 'Force Majeure / Calamity / Severe Weather' ? 'selected' : ''}>Force Majeure / Calamity / Severe Weather</option>
                        <option value="Bereavement / Family Emergency" ${p.justification_reason === 'Bereavement / Family Emergency' ? 'selected' : ''}>Bereavement / Family Emergency</option>
                        <option value="Other Justified Cause" ${p.justification_reason && !['Medical Emergency / Illness', 'Official Duty / Employment Obligation', 'Force Majeure / Calamity / Severe Weather', 'Bereavement / Family Emergency'].includes(p.justification_reason) ? 'selected' : ''}>Other Justified Cause</option>
                    </select>
                </div>
                ` : ''}

                <div class="att-remarks-box">
                    <input type="text" name="records[${Number(p.resident_id)}][remarks]" value="${escapeHtml(p.remarks || '')}" placeholder="${(isComplainant || isRespondent) ? 'Appearance remarks or incident notes (optional)...' : 'Witness testimony notes / remarks (optional)...'}" style="width: 100%; font-size: 0.82rem; border: 1px solid #cbd5e1; border-radius: 4px; padding: 5px 8px;" ${!canManageHearings ? 'readonly' : ''}>
                </div>

                ${(isComplainant || isRespondent) && canManageHearings ? `
                <details class="post-absence-box" style="margin-top: 10px;">
                    <summary style="font-size: 0.85rem; font-weight: 700; color: #1e293b; cursor: pointer;">
                        Nonappearance &amp; Legal Actions Workflow (${escapeHtml(p.party_type)})
                    </summary>
                    <div style="margin-top: 10px;">
                        <div class="post-absence-tabs">
                            <button type="button" class="post-absence-tab-btn active" data-tab-target="tabNotice_${Number(p.resident_id)}">1. Issue Notice (${isComplainant ? 'KP Form 18' : 'KP Form 19'})</button>
                            <button type="button" class="post-absence-tab-btn" data-tab-target="tabExplanation_${Number(p.resident_id)}">2. Record Explanation</button>
                            <button type="button" class="post-absence-tab-btn" data-tab-target="tabLegal_${Number(p.resident_id)}">3. Legal Action Review</button>
                        </div>

                        <!-- Tab 1: Issue Notice of Hearing -->
                        <div id="tabNotice_${Number(p.resident_id)}" class="workflow-tab-content" style="display: block;">
                            <div style="font-size: 0.82rem; color: #475569; margin-bottom: 8px;">
                                Issue official notice to explain failure to appear (${isComplainant ? 'KP Form 18' : 'KP Form 19'}) and assign to Summons Server.
                            </div>
                            <div class="workflow-form-grid">
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Explanation Hearing Date &amp; Time:</label>
                                    <input type="datetime-local" class="form-control" data-notice-date style="width: 100%; font-size: 0.82rem; padding: 6px; border: 1px solid #cbd5e1; border-radius: 4px;">
                                </div>
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Assign to Summons Server:</label>
                                    <select class="form-control" data-notice-server style="width: 100%; font-size: 0.82rem; padding: 6px; border: 1px solid #cbd5e1; border-radius: 4px;">
                                        ${officerOptions}
                                    </select>
                                </div>
                                <button type="button" class="btn-create" data-issue-notice="${Number(p.resident_id)}" style="margin-top: 4px;" ${canIssueShowCauseNotice ? '' : 'disabled title="Verify service for this party and record an unexcused Failure to Appear (Absent) before issuing a show-cause notice."'}>
                                    Generate ${isComplainant ? 'KP Form 18' : 'KP Form 19'} &amp; Assign Server
                                </button>
                                ${!canIssueShowCauseNotice ? `<div style="font-size: 0.76rem; color: #92400e; margin-top: 4px;">Locked until this party has verified service and is recorded as Absent (Failure to Appear).</div>` : ''}
                                <div class="notice-download-container" style="margin-top: 6px;"></div>
                            </div>
                        </div>

                        <!-- Tab 2: Record Explanation Hearing Outcome -->
                        <div id="tabExplanation_${Number(p.resident_id)}" class="workflow-tab-content" style="display: none;">
                            <div style="font-size: 0.82rem; color: #475569; margin-bottom: 8px;">
                                Record the explanation hearing result. If Justified, the original hearing record is preserved and eligible for rescheduling.
                            </div>
                            <div class="workflow-form-grid">
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Explanation Statement:</label>
                                    <textarea data-explanation-text rows="2" placeholder="Statement of reasons for non-appearance..." style="width: 100%; font-size: 0.82rem; padding: 6px; border: 1px solid #cbd5e1; border-radius: 4px;"></textarea>
                                </div>
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Finding / Outcome:</label>
                                    <select data-explanation-outcome class="form-control" style="width: 100%; font-size: 0.82rem; padding: 6px; border: 1px solid #cbd5e1; border-radius: 4px;">
                                        <option value="Pending">Pending Review</option>
                                        <option value="Justified">Justified (Excused / Reschedulable)</option>
                                        <option value="Unjustified">Unjustified (Subject to Statutory Action)</option>
                                    </select>
                                </div>
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Supporting File (Medical cert, etc.):</label>
                                    <input type="file" data-explanation-file accept=".pdf,.jpg,.jpeg,.png" style="font-size: 0.8rem;">
                                </div>
                                <button type="button" class="btn-create" data-save-explanation="${Number(p.resident_id)}" style="margin-top: 4px;">
                                    Save Explanation Finding
                                </button>
                            </div>
                        </div>

                        <!-- Tab 3: Authorized Legal Action Review -->
                        <div id="tabLegal_${Number(p.resident_id)}" class="workflow-tab-content" style="display: none;">
                            <div class="human-review-callout">
                                <strong>Human Review Required:</strong> AGAP never automatically imposes legal consequences. An authorized official must review and approve adverse certifications or court transmittals.
                            </div>
                            <div class="workflow-form-grid">
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Proposed Legal Action:</label>
                                    <select data-legal-action-type class="form-control" style="width: 100%; font-size: 0.82rem; padding: 6px; border: 1px solid #cbd5e1; border-radius: 4px;">
                                        ${isRespondent ? `
                                        <option value="KP Form 22 - Certificate to Bar Counterclaim">KP Form 22 - Certificate to Bar Counterclaim</option>
                                        <option value="Indirect Contempt Certification to Court">Indirect Contempt Certification to Court (MTC)</option>
                                        ` : `
                                        <option value="KP Form 21 - Certificate to Bar Action">KP Form 21 - Certificate to Bar Action / Complaint Dismissal</option>
                                        `}
                                    </select>
                                </div>
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Review Decision:</label>
                                    <select data-legal-action-status class="form-control" style="width: 100%; font-size: 0.82rem; padding: 6px; border: 1px solid #cbd5e1; border-radius: 4px;">
                                        <option value="Approved">Approved (Generate Certificate / Execute Action)</option>
                                        <option value="Pending Review">Pending Review</option>
                                        <option value="Rejected">Rejected</option>
                                        <option value="Recorded">Recorded Only</option>
                                    </select>
                                </div>
                                <div>
                                    <label style="font-size: 0.78rem; font-weight: 600; color: #334155;">Review Findings &amp; Rationale:</label>
                                    <textarea data-legal-action-details rows="2" placeholder="Record official legal review rationale..." style="width: 100%; font-size: 0.82rem; padding: 6px; border: 1px solid #cbd5e1; border-radius: 4px;"></textarea>
                                </div>
                                <button type="button" class="btn-create" data-save-legal-action="${Number(p.resident_id)}" style="margin-top: 4px;">
                                    Record Authorized Legal Review
                                </button>
                            </div>
                        </div>
                    </div>
                </details>
                ` : ''}

                ${(p.explanations || []).length ? `
                <div style="margin-top: 8px; font-size: 0.8rem; background: #f1f5f9; padding: 8px 12px; border-radius: 6px;">
                    <strong>Recorded Explanations:</strong>
                    <ul class="party-history-list">
                        ${p.explanations.map(e => `
                            <li>
                                <span class="badge ${e.outcome === 'Justified' ? 'badge-success' : (e.outcome === 'Unjustified' ? 'badge-danger' : 'badge-secondary')}">${escapeHtml(e.outcome)}</span>
                                ${e.decided_at ? ` · Decided ${escapeHtml(formatDateTime(e.decided_at))} by ${escapeHtml(e.decided_by_name || 'Lupon')}` : ''}
                                <br>${escapeHtml(e.explanation)}
                                ${e.supporting_file ? `<br><a href="../../../${escapeHtml(e.supporting_file)}" target="_blank" style="color: #0284c7; text-decoration: underline;">View Attached Explanation File</a>` : ''}
                            </li>
                        `).join('')}
                    </ul>
                </div>
                ` : ''}

                ${(p.legal_actions || []).length ? `
                <div style="margin-top: 8px; font-size: 0.8rem; background: #fef2f2; border: 1px solid #fee2e2; padding: 8px 12px; border-radius: 6px;">
                    <strong>Authorized Legal Actions:</strong>
                    <ul class="party-history-list">
                        ${p.legal_actions.map(a => `
                            <li>
                                <strong>${escapeHtml(a.action_type)}</strong>
                                <span class="badge ${a.status === 'Approved' ? 'badge-danger' : 'badge-secondary'}">${escapeHtml(a.status)}</span>
                                ${a.reviewed_at ? ` · Reviewed ${escapeHtml(formatDateTime(a.reviewed_at))} by ${escapeHtml(a.reviewed_by_name || 'Authorized Officer')}` : ''}
                                <br>${escapeHtml(a.details)}
                            </li>
                        `).join('')}
                    </ul>
                </div>
                ` : ''}
            </div>
        `;
    }).join('');

    // Tab switching in post-absence workflow box
    container.querySelectorAll('.post-absence-tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            const parent = btn.closest('.post-absence-box');
            parent.querySelectorAll('.post-absence-tab-btn').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            const targetId = btn.dataset.tabTarget;
            parent.querySelectorAll('.workflow-tab-content').forEach(c => c.style.display = 'none');
            const target = parent.querySelector(`#${targetId}`);
            if (target) target.style.display = 'block';
        });
    });

    // Issue Notice of Hearing (KP Form 18/19)
    container.querySelectorAll('[data-issue-notice]').forEach((button) => {
        button.addEventListener('click', async () => {
            const card = button.closest('.party-att-card');
            const resId = button.dataset.issueNotice;
            const hearingId = document.getElementById('attHearingId').value;
            const expDate = card.querySelector('[data-notice-date]')?.value;
            const assignedServer = card.querySelector('[data-notice-server]')?.value;

            button.disabled = true;
            button.textContent = 'Generating...';
            try {
                const fd = new FormData();
                fd.set('action', 'issue_notice');
                fd.set('hearing_id', hearingId);
                fd.set('resident_id', resId);
                if (expDate) fd.set('explanation_date', expDate);
                if (assignedServer) fd.set('assigned_server_id', assignedServer);

                const result = await api('../../../backend/api/hearings/workflow.php', { method: 'POST', body: fd });
                setMessage(result.message, true);
                if (result.download_url) {
                    const downloadContainer = card.querySelector('.notice-download-container');
                    if (downloadContainer) {
                        downloadContainer.innerHTML = `<a href="${result.download_url}" target="_blank" class="btn-att-action btn-att-action-primary" style="display:inline-flex;margin-top:6px;">Download Generated ${escapeHtml(result.form_code || 'Notice')} (PDF)</a>`;
                    }
                }
                await openHearingAttendanceModal(hearingId);
            } catch (error) {
                setMessage(error.message);
                button.disabled = false;
                button.textContent = 'Generate Notice & Assign Server';
            }
        });
    });

    // Record Explanation
    container.querySelectorAll('[data-save-explanation]').forEach((button) => {
        button.addEventListener('click', async () => {
            const card = button.closest('.party-att-card');
            const resId = button.dataset.saveExplanation;
            const hearingId = document.getElementById('attHearingId').value;
            const text = card.querySelector('[data-explanation-text]')?.value?.trim() || '';
            const outcome = card.querySelector('[data-explanation-outcome]')?.value || 'Pending';
            const file = card.querySelector('[data-explanation-file]')?.files[0];

            if (!text) { setMessage('Please enter the explanation statement.'); return; }

            button.disabled = true;
            button.textContent = 'Saving...';
            try {
                const fd = new FormData();
                fd.set('action', 'explanation');
                fd.set('hearing_id', hearingId);
                fd.set('resident_id', resId);
                fd.set('explanation', text);
                fd.set('outcome', outcome);
                if (file) fd.set('supporting_file', file);

                const result = await api('../../../backend/api/hearings/workflow.php', { method: 'POST', body: fd });
                setMessage(result.message, true);
                await openHearingAttendanceModal(hearingId);
                await loadCombinedRecords(currentPage);
            } catch (error) {
                setMessage(error.message);
                button.disabled = false;
                button.textContent = 'Save Explanation Finding';
            }
        });
    });

    // Record Legal Action Review
    container.querySelectorAll('[data-save-legal-action]').forEach((button) => {
        button.addEventListener('click', async () => {
            const card = button.closest('.party-att-card');
            const resId = button.dataset.saveLegalAction;
            const hearingId = document.getElementById('attHearingId').value;
            const type = card.querySelector('[data-legal-action-type]')?.value || '';
            const status = card.querySelector('[data-legal-action-status]')?.value || 'Pending Review';
            const details = card.querySelector('[data-legal-action-details]')?.value?.trim() || '';

            if (!details) { setMessage('Please provide official findings/rationale for this legal action.'); return; }

            button.disabled = true;
            button.textContent = 'Recording...';
            try {
                const fd = new FormData();
                fd.set('action', 'legal_action');
                fd.set('hearing_id', hearingId);
                fd.set('resident_id', resId);
                fd.set('action_type', type);
                fd.set('status', status);
                fd.set('details', details);

                const result = await api('../../../backend/api/hearings/workflow.php', { method: 'POST', body: fd });
                setMessage(result.message, true);
                await openHearingAttendanceModal(hearingId);
                await loadCombinedRecords(currentPage);
            } catch (error) {
                setMessage(error.message);
                button.disabled = false;
                button.textContent = 'Record Authorized Legal Review';
            }
        });
    });

    // Pill Button Clicks
    container.querySelectorAll('.party-att-card').forEach((card) => {
        const resId = card.dataset.residentId;
        const statusInput = card.querySelector('.att-input-status');
        const justifiedInput = card.querySelector('.att-input-justified');
        const justBox = card.querySelector(`#justBox_${resId}`);

        card.querySelectorAll('.att-status-pill-btn').forEach((btn) => {
            btn.addEventListener('click', () => {
                if (!canManageHearings) return;
                const choice = btn.dataset.choice;

                // Reset error highlight on selection
                card.style.border = '';

                // Toggle selection
                card.querySelectorAll('.att-status-pill-btn').forEach((b) => {
                    b.classList.remove('selected-present', 'selected-unjustified', 'selected-excused', 'selected-late', 'selected-not-served');
                });

                if (choice === 'Present') {
                    btn.classList.add('selected-present');
                    statusInput.value = 'Present';
                    justifiedInput.value = '0';
                    if (justBox) justBox.style.display = 'none';
                } else if (choice === 'Unjustified') {
                    btn.classList.add('selected-unjustified');
                    statusInput.value = 'Absent';
                    justifiedInput.value = '0';
                    if (justBox) justBox.style.display = 'none';
                } else if (choice === 'Not Served') {
                    btn.classList.add('selected-not-served');
                    statusInput.value = 'Not Served';
                    justifiedInput.value = '0';
                    if (justBox) justBox.style.display = 'none';
                } else if (choice === 'Pending Verification') {
                    btn.classList.add('selected-not-served');
                    statusInput.value = 'Pending Verification';
                    justifiedInput.value = '0';
                    if (justBox) justBox.style.display = 'none';
                } else if (choice === 'Excused') {
                    btn.classList.add('selected-excused');
                    statusInput.value = 'Excused';
                    justifiedInput.value = '1';
                    if (justBox) justBox.style.display = 'block';
                } else if (choice === 'Late') {
                    btn.classList.add('selected-late');
                    statusInput.value = 'Late';
                    justifiedInput.value = '0';
                    if (justBox) justBox.style.display = 'none';
                }

                evaluateLiveAttendanceSituation();
            });
        });
    });
}

function evaluateLiveAttendanceSituation() {
    const cardContainer = document.getElementById('attPartiesContainer');
    const situationBox = document.getElementById('attSituationCard');
    const iconEl = document.getElementById('attSituationIcon');
    const badgeTextEl = document.getElementById('attSituationBadgeText');
    const refEl = document.getElementById('attSituationRef');
    const consequencesListEl = document.getElementById('attConsequencesList');
    const recommendationTextEl = document.getElementById('attRecommendationText');
    const shortcutsEl = document.getElementById('attActionShortcuts');

    if (!situationBox || !cardContainer) return;

    const cards = cardContainer.querySelectorAll('.party-att-card');
    if (!cards.length) {
        situationBox.className = 'att-situation-box sit-neutral';
        iconEl.textContent = '';
        badgeTextEl.textContent = 'No Parties Found';
        refEl.textContent = 'R.A. 7160';
        consequencesListEl.innerHTML = '<li>Complaint parties must be registered in the resident database.</li>';
        recommendationTextEl.textContent = 'Verify complaint parties before proceeding.';
        shortcutsEl.innerHTML = '';
        return;
    }

    let complainantCount = 0;
    let complainantPresent = 0;
    let complainantUnjustified = 0;
    let complainantExcused = 0;
    let complainantLate = 0;
    let complainantNotServed = 0;
    let complainantPendingVerification = 0;

    let respondentCount = 0;
    let respondentPresent = 0;
    let respondentUnjustified = 0;
    let respondentExcused = 0;
    let respondentLate = 0;
    let respondentNotServed = 0;
    let respondentPendingVerification = 0;

    cards.forEach((card) => {
        const type = card.dataset.partyType;
        const status = card.querySelector('.att-input-status')?.value || '';
        const isJustified = card.querySelector('.att-input-justified')?.value === '1';

        if (type === 'Complainant') {
            complainantCount++;
            if (status === 'Present') complainantPresent++;
            else if (status === 'Late') complainantLate++;
            else if (status === 'Not Served') complainantNotServed++;
            else if (status === 'Pending Verification') complainantPendingVerification++;
            else if (status === 'Excused' || (status === 'Absent' && isJustified)) complainantExcused++;
            else if (status === 'Absent' && !isJustified) complainantUnjustified++;
        } else if (type === 'Respondent') {
            respondentCount++;
            if (status === 'Present') respondentPresent++;
            else if (status === 'Late') respondentLate++;
            else if (status === 'Not Served') respondentNotServed++;
            else if (status === 'Pending Verification') respondentPendingVerification++;
            else if (status === 'Excused' || (status === 'Absent' && isJustified)) respondentExcused++;
            else if (status === 'Absent' && !isJustified) respondentUnjustified++;
        }
    });

    const summonsCount = Number(activeHearingAttendanceData?.summons_count) || 1;
    const caseId = activeHearingAttendanceData?.case_id;
    const hearingId = activeHearingAttendanceData?.hearing_id;

    situationBox.className = 'att-situation-box';
    situationBox.style.display = '';

    // If completely unrecorded
    if (complainantPresent === 0 && complainantUnjustified === 0 && complainantExcused === 0 && complainantLate === 0 && complainantNotServed === 0 && complainantPendingVerification === 0
        && respondentPresent === 0 && respondentUnjustified === 0 && respondentExcused === 0 && respondentLate === 0 && respondentNotServed === 0 && respondentPendingVerification === 0) {
        situationBox.classList.add('sit-neutral');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Pending Appearance Intake';
        refEl.textContent = 'R.A. 7160 Sec. 415';
        consequencesListEl.innerHTML = '<li>Record attendance for Complainant and Respondent to determine statutory proceedings.</li>';
        recommendationTextEl.textContent = 'Select appearance status for each party above.';
        shortcutsEl.innerHTML = '';
        return;
    }

    // Situation: Pending Verification
    if (complainantPendingVerification > 0 || respondentPendingVerification > 0) {
        situationBox.classList.add('sit-warning');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Pending Service Verification — Record Return in Proof of Service';
        refEl.textContent = 'R.A. 7160 Sec. 410(b)';
        consequencesListEl.innerHTML = `
            <li>At least one party is awaiting service verification on the operative notice for this hearing.</li>
            <li>Do not record Failure to Appear or escalate to Show Cause until Officer's Return confirms delivery for that recipient.</li>
        `;
        recommendationTextEl.textContent = 'Log or verify the Officer’s Return in Proof of Service before proceeding with attendance enforcement.';
        const isClerkPortal = Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2;
        shortcutsEl.innerHTML = (caseId && !isClerkPortal) ? `<a href="../gps/proof-service.php?case_id=${encodeURIComponent(caseId)}&hearing_id=${encodeURIComponent(hearingId)}" target="_blank" class="btn-att-action btn-att-action-primary">Open Proof of Service &rarr;</a>` : '';
        return;
    }

    // Situation: Both Not Served
    if (complainantNotServed > 0 && respondentNotServed > 0) {
        situationBox.classList.add('sit-warning');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Both Parties Not Served — Re-issue Notices / Summonses';
        refEl.textContent = 'R.A. 7160 Sec. 410(b)';
        consequencesListEl.innerHTML = `
            <li>Neither the Complainant nor Respondent has verified service of hearing notices.</li>
            <li>Failure to appear cannot be recorded, and no statutory sanctions or dismissal may apply without verified service.</li>
            <li>Summons Server must attempt service again or verify addresses with the Lupong Tagapamayapa.</li>
        `;
        recommendationTextEl.textContent = 'Verify addresses and re-issue notices for a reset appearance date.';
        shortcutsEl.innerHTML = canManageHearings ? `<button type="button" class="btn-att-action btn-att-action-primary" onclick="closeHearingAttendanceModal(); openOfficeCancelModal(${hearingId});">Reschedule / Reset Hearing</button>` : '';
        return;
    }

    // Situation: Respondent Not Served
    if (respondentNotServed > 0) {
        situationBox.classList.add('sit-warning');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Respondent Not Served — Failure to Appear Cannot Be Imposed';
        refEl.textContent = 'R.A. 7160 Sec. 410(b)';
        consequencesListEl.innerHTML = `
            <li>Summons has not been successfully served to the respondent for this hearing.</li>
            <li>Under KP Law, no statutory sanctions, CFA, or counterclaim bars may be imposed without verified service.</li>
            <li>Review the Officer’s Return reasons (e.g. wrong address, not found) and re-dispatch the Summons Server.</li>
        `;
        recommendationTextEl.textContent = 'Re-issue summons with updated address/purok and reschedule appearance date.';
        shortcutsEl.innerHTML = canManageHearings ? `<button type="button" class="btn-att-action btn-att-action-primary" onclick="closeHearingAttendanceModal(); openOfficeCancelModal(${hearingId});">Reschedule / Reset Hearing</button>` : '';
        return;
    }

    // Situation: Complainant Not Served
    if (complainantNotServed > 0) {
        situationBox.classList.add('sit-warning');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Complainant Not Served — Complaint Cannot Be Dismissed';
        refEl.textContent = 'Katarungang Pambarangay Rules';
        consequencesListEl.innerHTML = `
            <li>Notice of hearing was not successfully served to the complainant.</li>
            <li>Complaint cannot be dismissed for failure to prosecute without verified service.</li>
            <li>Verify complainant contact details and serve notice for the reset session.</li>
        `;
        recommendationTextEl.textContent = 'Verify complainant contact information and re-issue notice.';
        shortcutsEl.innerHTML = canManageHearings ? `<button type="button" class="btn-att-action btn-att-action-primary" onclick="closeHearingAttendanceModal(); openOfficeCancelModal(${hearingId});">Reschedule / Reset Hearing</button>` : '';
        return;
    }

    // 1. Both Absent (Unjustified)
    if (complainantUnjustified > 0 && respondentUnjustified > 0) {
        situationBox.classList.add('sit-danger');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Both Parties Absent (Unjustified) — Dismissal Without Prejudice';
        refEl.textContent = 'R.A. 7160 Sec. 415 / KP Rules';
        consequencesListEl.innerHTML = `
            <li>Neither Complainant nor Respondent appeared without justifiable cause despite verified service.</li>
            <li>Dispute is dismissed without prejudice for mutual non-appearance and lack of interest.</li>
            <li>Parties are not barred from filing in the future, but the current docket is closed.</li>
        `;
        recommendationTextEl.textContent = 'Dismiss complaint without prejudice and archive proceedings. Parties must re-file to pursue claims.';
        const isClerkPortal = Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2;
        const casesTargetUrl = isClerkPortal ? '../complaints/complaint-list.php?status=Ongoing%20Docket' : '../cases/case-list.php';
        const casesTargetLabel = isClerkPortal ? 'Open Ongoing Docket' : 'Open Cases &amp; Assignments';
        shortcutsEl.innerHTML = caseId ? `<a href="${casesTargetUrl}" class="btn-att-action btn-att-action-danger" target="_blank">${casesTargetLabel} &rarr;</a>` : '';
        return;
    }

    // 2. Complainant Absent (Unjustified)
    if (complainantUnjustified > 0) {
        situationBox.classList.add('sit-danger');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Complainant Absent (Unjustified) — Dismissal & Judicial Recourse Barred';
        refEl.textContent = 'R.A. 7160 Sec. 415 / KP Rule VI Sec. 8';
        consequencesListEl.innerHTML = `
            <li>Complainant failed to appear at the scheduled session without justifiable cause despite verified service.</li>
            <li><strong>STATUTORY BAR:</strong> Complainant is legally barred from filing this complaint in court or seeking judicial recourse.</li>
            <li>The complaint is subject to dismissal for failure to prosecute. Issue KP Form 18 Notice to Explain.</li>
            <li>Respondent is entitled to a Certificate to Bar Action (KP Form 21) upon authorized human review.</li>
        `;
        recommendationTextEl.textContent = 'Issue KP Form 18 Notice. Following explanation hearing, review dismissal and Certificate to Bar Action.';
        const isClerkPortal = Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2;
        const casesTargetUrl = isClerkPortal ? '../complaints/complaint-list.php?status=Ongoing%20Docket' : '../cases/case-list.php';
        const casesTargetLabel = isClerkPortal ? 'Open Ongoing Docket' : 'Open Cases &amp; Assignments';
        shortcutsEl.innerHTML = caseId ? `<a href="${casesTargetUrl}" class="btn-att-action btn-att-action-danger" target="_blank">${casesTargetLabel} &rarr;</a>` : '';
        return;
    }

    // 3. Respondent Absent (Unjustified)
    if (respondentUnjustified > 0) {
        if (summonsCount <= 1) {
            situationBox.classList.add('sit-warning');
            iconEl.textContent = '';
            badgeTextEl.textContent = 'Respondent Absent (1st Notice) — Issue KP Form 19 Notice to Explain';
            refEl.textContent = 'R.A. 7160 Sec. 410 / KP Form 19';
            consequencesListEl.innerHTML = `
                <li>First unjustified non-appearance of Respondent after verified service of summons.</li>
                <li>Issue Notice of Hearing for Failure to Appear (KP Form 19) to require respondent to explain absence.</li>
                <li>A 2nd Summons (KP Form 9) must be issued with statutory warning of Indirect Contempt (Sec. 515) and bar from filing counterclaims (Sec. 415).</li>
            `;
            recommendationTextEl.textContent = 'Issue KP Form 19 Notice to Explain, and reset hearing date for 2nd Mediation session.';
            shortcutsEl.innerHTML = `
                ${caseId ? `<a href="../documents/summons.php?case_id=${encodeURIComponent(caseId)}" class="btn-att-action btn-att-action-primary" target="_blank">Generate 2nd Summons (KP Form 9) &rarr;</a>` : ''}
                ${canManageHearings ? `<button type="button" class="btn-att-action btn-att-action-secondary" onclick="closeHearingAttendanceModal(); openOfficeCancelModal(${hearingId});">Reschedule / Reset Hearing</button>` : ''}
            `;
        } else if (summonsCount === 2) {
            situationBox.classList.add('sit-warning');
            iconEl.textContent = '';
            badgeTextEl.textContent = 'Respondent Absent (2nd Notice) — Issue 3rd & Final Summons with Warning';
            refEl.textContent = 'R.A. 7160 Sec. 410 / KP Form 9';
            consequencesListEl.innerHTML = `
                <li>Second unjustified non-appearance despite two summons attempts.</li>
                <li>A 3rd and final Summons (KP Form 9) must be issued — last notice before sanctions and bar apply.</li>
                <li>Warn Respondent: failure on 3rd notice leads to Indirect Contempt (Sec. 515) and bar from counterclaims (Sec. 415).</li>
            `;
            recommendationTextEl.textContent = 'Reschedule hearing and issue 3rd (final) Summons with stern statutory warning.';
            shortcutsEl.innerHTML = `
                ${caseId ? `<a href="../documents/summons.php?case_id=${encodeURIComponent(caseId)}" class="btn-att-action btn-att-action-primary" target="_blank">Generate 3rd Summons (KP Form 9) &rarr;</a>` : ''}
                ${canManageHearings ? `<button type="button" class="btn-att-action btn-att-action-secondary" onclick="closeHearingAttendanceModal(); openOfficeCancelModal(${hearingId});">Reschedule / Reset Hearing</button>` : ''}
            `;
        } else {
            situationBox.classList.add('sit-danger');
            iconEl.textContent = '';
            badgeTextEl.textContent = 'Respondent Repeated Non-Appearance — Barred Counterclaim & Issue CFA';
            refEl.textContent = 'R.A. 7160 Sec. 415 & Sec. 515 / KP Form 20 & 22';
            consequencesListEl.innerHTML = `
                <li>Respondent repeatedly and unjustifiably failed to appear despite all summonses (${summonsCount} issued).</li>
                <li><strong>STATUTORY BAR:</strong> Respondent is legally barred from filing any counterclaim arising from this dispute in court (KP Form 22).</li>
                <li>Complainant is entitled to an immediate Certificate to File Action (CFA - KP Form 20) permitting direct court filing.</li>
                <li>Punong Barangay / Lupon may certify Respondent to the Municipal Trial Court (MTC) for Indirect Contempt of Court.</li>
            `;
            recommendationTextEl.textContent = 'Review and approve KP Form 22 (Bar Counterclaim) and issue CFA (KP Form 20) to Complainant.';
            const isClerkPortal = Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2;
            const casesTargetUrl = isClerkPortal ? '../complaints/complaint-list.php?status=Ongoing%20Docket' : '../cases/case-list.php';
            const casesTargetLabel = isClerkPortal ? 'Open Ongoing Docket' : 'Open Cases &amp; Assignments';
            shortcutsEl.innerHTML = `
                ${caseId ? `<a href="../documents/cfa.php?case_id=${encodeURIComponent(caseId)}" class="btn-att-action btn-att-action-danger" target="_blank">Generate Certificate to File Action (CFA) &rarr;</a>` : ''}
                ${caseId ? `<a href="${casesTargetUrl}" class="btn-att-action btn-att-action-secondary" target="_blank">${casesTargetLabel}</a>` : ''}
            `;
        }
        return;
    }

    // 4. Excused / Justified Absence
    if (complainantExcused > 0 || respondentExcused > 0) {
        situationBox.classList.add('sit-info');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Excused / Justified Absence — Reset Without Sanction';
        refEl.textContent = 'R.A. 7160 Sec. 410 & KP Rule VI';
        consequencesListEl.innerHTML = `
            <li>Party absence is verified as justified (medical emergency, official duty, force majeure).</li>
            <li>No adverse sanctions, CFA, or counter-claim bars apply to the excused party.</li>
            <li>The original hearing record is preserved and the dispute remains eligible for amicable conciliation.</li>
        `;
        recommendationTextEl.textContent = 'Reschedule hearing to the next available date. Log justified suspension on mediation clock if needed.';
        const isClerkPortal = Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2;
        const casesTargetUrl = isClerkPortal ? '../complaints/complaint-list.php?status=Ongoing%20Docket' : '../cases/case-list.php';
        const casesTargetLabel = isClerkPortal ? 'Open Ongoing Docket' : 'Open Cases &amp; Assignments';
        shortcutsEl.innerHTML = `
            ${canManageHearings ? `<button type="button" class="btn-att-action btn-att-action-primary" onclick="closeHearingAttendanceModal(); openOfficeCancelModal(${hearingId});">Reschedule / Reset Hearing</button>` : ''}
            ${caseId ? `<a href="${casesTargetUrl}" class="btn-att-action btn-att-action-secondary" target="_blank">${casesTargetLabel} &rarr;</a>` : ''}
        `;
        return;
    }

    // 5. Late Appearance
    if (complainantLate > 0 || respondentLate > 0) {
        situationBox.classList.add('sit-info');
        iconEl.textContent = '';
        badgeTextEl.textContent = 'Late Appearance Noted — Hearing In Progress';
        refEl.textContent = 'KP Procedural Rules';
        consequencesListEl.innerHTML = `
            <li>Party arrived after scheduled time, but parties are now present.</li>
            <li>Session is authorized to proceed or be briefly adjourned to accommodate dialogue.</li>
        `;
        recommendationTextEl.textContent = 'Continue mediation session. Remind parties of prompt punctuality.';
        const isClerkPortal = Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2;
        const casesTargetUrl = isClerkPortal ? '../complaints/complaint-list.php?status=Ongoing%20Docket' : '../cases/case-list.php';
        const casesTargetLabel = isClerkPortal ? 'Open Ongoing Docket' : 'Open Cases &amp; Assignments';
        shortcutsEl.innerHTML = caseId ? `<a href="${casesTargetUrl}" class="btn-att-action btn-att-action-secondary" target="_blank">${casesTargetLabel} &rarr;</a>` : '';
        return;
    }

    // Both parties present requires no separate legal-consequence panel.
    if ((complainantPresent > 0 || complainantCount === 0) && (respondentPresent > 0 || respondentCount === 0)) {
        situationBox.style.display = 'none';
        return;
    }

    // Default neutral
    situationBox.classList.add('sit-neutral');
    iconEl.textContent = '';
    badgeTextEl.textContent = 'Attendance Incomplete';
    refEl.textContent = 'R.A. 7160 Sec. 415';
    consequencesListEl.innerHTML = '<li>Complete attendance selection for all parties to evaluate statutory next steps.</li>';
    recommendationTextEl.textContent = 'Select appearance status for each party.';
    shortcutsEl.innerHTML = '';
}
function bindAttendanceForm() {
    const form = document.getElementById('hearingAttendanceForm');
    const submitBtn = document.getElementById('btnSaveAttendance');

    const handleSaveAttendance = async (event) => {
        if (event) {
            event.preventDefault();
            event.stopPropagation();
        }

        clearAttendanceModalAlert();

        const hearingId = document.getElementById('attHearingId')?.value;
        if (!hearingId || isNaN(Number(hearingId)) || Number(hearingId) <= 0) {
            showAttendanceModalAlert('A valid hearing session reference is required.');
            return;
        }

        const cards = document.querySelectorAll('#attPartiesContainer .party-att-card');
        if (!cards.length) {
            showAttendanceModalAlert('No party records available for this hearing.');
            return;
        }

        const unselectedParties = [];
        const invalidExcuseParties = [];
        const unservedAbsentParties = [];
        const records = [];

        cards.forEach((card) => {
            const residentId = card.dataset.residentId;
            const partyName = card.dataset.partyName || 'Party';
            const partyType = card.dataset.partyType || '';
            const status = card.querySelector('.att-input-status')?.value || '';
            const isJustified = card.querySelector('.att-input-justified')?.value === '1' ? 1 : 0;
            const reasonSelect = card.querySelector(`select[name="records[${residentId}][justification_reason]"]`);
            const reason = reasonSelect?.value?.trim() || '';
            const remarksInput = card.querySelector(`input[name="records[${residentId}][remarks]"]`);
            const remarks = remarksInput?.value?.trim() || '';

            card.style.border = '';
            if (reasonSelect) reasonSelect.classList.remove('is-invalid');
            if (remarksInput) remarksInput.classList.remove('is-invalid');

            if (partyType === 'Witness') {
                records.push({
                    resident_id: Number(residentId),
                    attendance_status: status && status !== 'Pending' ? status : 'Present',
                    is_justified: 0,
                    justification_reason: '',
                    remarks: remarks.substring(0, 500)
                });
                return;
            }

            if (!status || status === 'Pending') {
                unselectedParties.push(partyName);
                card.style.border = '2px solid #ef4444';
            } else {
                // If Excused, validate that a justification cause is selected
                if (isJustified && !reason) {
                    invalidExcuseParties.push(partyName);
                    if (reasonSelect) reasonSelect.classList.add('is-invalid');
                    card.style.border = '2px solid #f59e0b';
                }

                // Check maximum remarks length
                if (remarks.length > 500) {
                    if (remarksInput) remarksInput.classList.add('is-invalid');
                }

                records.push({
                    resident_id: Number(residentId),
                    attendance_status: status,
                    is_justified: isJustified,
                    justification_reason: isJustified ? (reason || 'Excused Non-Appearance') : '',
                    remarks: remarks.substring(0, 500)
                });
            }
        });

        if (unselectedParties.length > 0) {
            showAttendanceModalAlert(`Please select an appearance status (Present, Failure to Appear, Not Served, Excused, or Late) for: ${unselectedParties.join(', ')}.`);
            return;
        }

        if (invalidExcuseParties.length > 0) {
            showAttendanceModalAlert(`Please select a specific Justification Cause for excused party: ${invalidExcuseParties.join(', ')}.`);
            return;
        }

        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.textContent = 'Saving Attendance & Applying Findings...';
        }

        try {
            const res = await api('../../../backend/api/hearings/attendance.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    hearing_id: Number(hearingId),
                    parties: records,
                    records: records
                })
            });

            // Refresh table and KPIs in background
            await Promise.all([loadCombinedRecords(currentPage), loadAttendanceKPIs(), loadHearings()]);

            // Re-render modal in place to show updated status, service badges, and statutory findings
            await openHearingAttendanceModal(hearingId);
            showAttendanceModalAlert(res.message || 'Attendance recorded and statutory findings applied successfully.', true);
        } catch (err) {
            showAttendanceModalAlert(err.message || 'Failed to save attendance.');
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
                submitBtn.textContent = 'Save Attendance & Apply Findings';
            }
        }
    };

    window.handleSaveAttendance = handleSaveAttendance;

    if (form) {
        form.addEventListener('submit', handleSaveAttendance);
    }
    if (submitBtn) {
        submitBtn.addEventListener('click', handleSaveAttendance);
    }
}


document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('nonappearanceForm');
    form?.addEventListener('submit', async (event) => {
        event.preventDefault(); if (!form.reportValidity()) return;
        try {
            const result = await api('../../../backend/api/hearings/nonappearance.php', { method: 'POST', body: new FormData(form) });
            setMessage(result.message, true); closeNonappearanceModal();
            await Promise.all([loadHearings(), loadCombinedRecords(currentPage)]);
        } catch (error) { setMessage(error.message); }
    });
});


// ========================================================
// OFFICE LOGISTICS, SESSION MINUTES & STATUTORY WORKFLOWS
// ========================================================

function closeModal(id) {
    hideModal(id);
}
window.closeModal = closeModal;

function handleHearingTypeChange(type) {
    const durationSelect = document.getElementById('hearingDuration');
    const venueInput = document.getElementById('hearingVenue');
    const hintEl = document.getElementById('hearingDateStaticHint');
    const morningBtn = document.getElementById('btnApprovedMorning');
    const afternoonBtn = document.getElementById('btnApprovedAfternoon');

    if (type === 'Mediation') {
        if (durationSelect) durationSelect.value = '60';
        if (hintEl) hintEl.textContent = 'Mediation sessions for Barangay Tumana are conducted exclusively on Tuesday afternoons (1:00 PM – 5:00 PM).';
        if (morningBtn) {
            morningBtn.disabled = true;
            morningBtn.style.opacity = '0.5';
            morningBtn.title = 'Morning slots are disabled for Mediation (Tuesday afternoon only)';
        }
        if (afternoonBtn) {
            afternoonBtn.disabled = false;
            afternoonBtn.style.opacity = '1';
            afternoonBtn.textContent = 'Afternoon: 1:00 PM – 5:00 PM';
        }
    } else if (type === 'Conciliation') {
        if (durationSelect) durationSelect.value = '45';
        if (hintEl) hintEl.textContent = 'Conciliation hearings before the Pangkat are held on Mon, Wed, Thu, Fri (8:00 AM – 12:00 PM & 1:00 PM – 5:00 PM) and Tuesday Mornings (8:00 AM – 12:00 PM).';
        if (morningBtn) {
            morningBtn.disabled = false;
            morningBtn.style.opacity = '1';
            morningBtn.textContent = 'Morning: 8:00 AM – 12:00 PM';
            morningBtn.title = 'Available on Mon, Tue morning, Wed, Thu, Fri';
        }
        if (afternoonBtn) {
            afternoonBtn.disabled = false;
            afternoonBtn.style.opacity = '1';
            afternoonBtn.textContent = 'Afternoon: 1:00 PM – 5:00 PM';
        }
    }
    if (venueInput) {
        venueInput.value = 'Lupon Court Room';
    }
    handleHearingDateOrDurationChange();
}
window.handleHearingTypeChange = handleHearingTypeChange;

function setVenuePreset(type) {
    const venueInput = document.getElementById('hearingVenue') || document.getElementById('editHearingVenue');
    if (!venueInput) return;
    venueInput.value = 'Lupon Court Room';
}
window.setVenuePreset = setVenuePreset;

function setApprovedBlock(block) {
    const dateInput = document.getElementById('hearingDate') || document.getElementById('editHearingDate');
    const typeSelect = document.getElementById('hearingType');
    const hType = typeSelect?.value || 'Mediation';
    if (!dateInput) return;

    if (hType === 'Mediation' && block === 'morning') {
        if (window.agapNotify) {
            window.agapNotify('Mediation sessions for Barangay Tumana are conducted exclusively on Tuesday afternoons (1:00 PM – 5:00 PM). Morning slots are not permitted for Mediation.', 'warning', 'Mediation Scheduling');
        } else {
            alert('Mediation sessions for Barangay Tumana are conducted exclusively on Tuesday afternoons (1:00 PM – 5:00 PM). Morning slots are not permitted for Mediation.');
        }
        return;
    }

    let baseDate = dateInput.value ? dateInput.value.slice(0, 10) : '';
    if (!baseDate) {
        const tomorrow = new Date();
        tomorrow.setDate(tomorrow.getDate() + 1);
        if (hType === 'Mediation') {
            while (tomorrow.getDay() !== 2) {
                tomorrow.setDate(tomorrow.getDate() + 1);
            }
        } else {
            // Conciliation can be on Mon, Tue morning, Wed, Thu, Fri (only skip weekends, or Tue afternoon if block === 'afternoon')
            while (tomorrow.getDay() === 0 || tomorrow.getDay() === 6 || (tomorrow.getDay() === 2 && block === 'afternoon')) {
                tomorrow.setDate(tomorrow.getDate() + 1);
            }
        }
        baseDate = tomorrow.toISOString().slice(0, 10);
    }
    if (dateInput.dataset.isFirstHearing === '1' && dateInput.dataset.firstHearingDeadline) {
        if (baseDate > dateInput.dataset.firstHearingDeadline) {
            baseDate = dateInput.dataset.firstHearingDeadline;
        }
    }
    const time = block === 'morning' ? '09:00' : (hType === 'Mediation' ? '13:00' : '13:30');
    dateInput.value = `${baseDate}T${time}`;
    handleHearingDateOrDurationChange();
    validateHearingDateInput(dateInput);
}
window.setApprovedBlock = setApprovedBlock;

function handleHearingDateOrDurationChange() {
    const dateInput = document.getElementById('hearingDate');
    const durationSelect = document.getElementById('hearingDuration');
    const endText = document.getElementById('calculatedEndTimeText');
    const exceedGroup = document.getElementById('durationExceedGroup');
    const typeSelect = document.getElementById('hearingType');

    if (!dateInput || !durationSelect) return;
    const dateVal = dateInput.value;
    const durationMins = parseInt(durationSelect.value, 10) || 45;

    if (dateVal) {
        const start = new Date(dateVal);
        if (!isNaN(start.getTime())) {
            const end = new Date(start.getTime() + durationMins * 60000);
            const endTimeStr = end.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
            if (endText) {
                endText.textContent = `Expected End: ${endTimeStr} (${durationMins} mins)`;
            }
        }
    }

    const hType = typeSelect?.value || 'Mediation';
    const isExceeded = (hType === 'Mediation' && durationMins > 60) || (hType === 'Conciliation' && durationMins > 90);
    if (exceedGroup) {
        exceedGroup.style.display = isExceeded ? 'block' : 'none';
        const reasonInput = document.getElementById('durationExceedReason');
        if (reasonInput) reasonInput.required = isExceeded;
    }
}
window.handleHearingDateOrDurationChange = handleHearingDateOrDurationChange;

async function loadPresiders() {
    try {
        const members = await api('../../../backend/api/assignments/lupon-members.php');
        const rows = Array.isArray(members) ? members : [];
        const presiderSelect = document.getElementById('hearingPresidingOfficer');
        const substituteSelect = document.getElementById('substitutePresiderId');

        [presiderSelect, substituteSelect].forEach(select => {
            if (!select) return;
            const currentVal = select.value;
            select.replaceChildren(new Option(select === presiderSelect ? 'Current Presider / Assigned Mediator' : 'Select an active Lupon Member', ''));
            rows.forEach(m => {
                const name = [m.last_name, m.first_name, m.middle_name].filter(Boolean).join(', ');
                select.add(new Option(name || 'Lupon Member', m.member_id));
            });
            if (currentVal) select.value = currentVal;
        });
    } catch (e) {
        console.warn('Could not load presiders:', e);
    }
}
window.loadPresiders = loadPresiders;

function openSessionMinutesModalCurrent() {
    if (!activeHearingAttendanceData?.hearing_id) return;
    openSessionMinutesModal(activeHearingAttendanceData.hearing_id, activeHearingAttendanceData.case_id);
}
window.openSessionMinutesModalCurrent = openSessionMinutesModalCurrent;

function openSubstitutePresiderModalCurrent() {
    if (!activeHearingAttendanceData?.hearing_id) return;
    openSubstitutePresiderModal(activeHearingAttendanceData.hearing_id);
}
window.openSubstitutePresiderModalCurrent = openSubstitutePresiderModalCurrent;

function openOfficeCancelModalCurrent() {
    if (!activeHearingAttendanceData?.hearing_id) return;
    openOfficeCancelModal(activeHearingAttendanceData.hearing_id);
}
window.openOfficeCancelModalCurrent = openOfficeCancelModalCurrent;

function openFailMediationModalCurrent() {
    if (!activeHearingAttendanceData?.hearing_id) return;
    openFailMediationModal(activeHearingAttendanceData.hearing_id);
}
window.openFailMediationModalCurrent = openFailMediationModalCurrent;

function viewCaseTransferPackageCurrent() {
    if (!activeHearingAttendanceData?.case_id) return;
    viewCaseTransferPackage(activeHearingAttendanceData.case_id);
}
window.viewCaseTransferPackageCurrent = viewCaseTransferPackageCurrent;

function openOfficeCancelModal(hearingId) {
    const input = document.getElementById('officeCancelHearingId');
    const reason = document.getElementById('officeCancelReason');
    const resched = document.getElementById('officeCancelRescheduleDate');
    const alertBox = document.getElementById('officeCancelAlert');
    if (input) input.value = hearingId;
    if (reason) reason.value = '';
    if (resched) resched.value = '';
    if (alertBox) alertBox.style.display = 'none';
    showModal('officeCancelModal');
}
window.openOfficeCancelModal = openOfficeCancelModal;

async function handleOfficeCancelSubmit(event) {
    if (event) event.preventDefault();
    const form = document.getElementById('officeCancelForm');
    const alertBox = document.getElementById('officeCancelAlert');
    if (!form) return;

    try {
        const formData = new FormData(form);
        const result = await api('../../../backend/api/hearings/office-cancel.php', {
            method: 'POST',
            body: formData
        });
        closeModal('officeCancelModal');
        const hearingId = formData.get('hearing_id');
        const successMsg = result.message || 'Hearing cancelled due to emergency. Parties are not penalized.';
        const box = document.getElementById('hearingMessage');
        if (box && result.can_reschedule && !result.new_hearing_id) {
            box.className = 'alert success';
            box.innerHTML = `${escapeHtml(successMsg)} <button type="button" class="btn-secondary" style="margin-left: 10px; font-weight: 700; color: #1e40af; padding: 3px 8px; font-size: 0.8rem;" onclick="editHearing(${Number(hearingId)})">Reschedule Hearing Now &rarr;</button>`;
            box.style.display = 'block';
        } else {
            setMessage(successMsg, true);
        }
        await Promise.all([loadHearings(), loadCombinedRecords(currentPage), loadAttendanceKPIs()]);
        if (activeHearingAttendanceData?.hearing_id) {
            await openHearingAttendanceModal(activeHearingAttendanceData.hearing_id);
        }
    } catch (err) {
        if (alertBox) {
            alertBox.textContent = err.message || 'Office cancellation failed.';
            alertBox.className = 'alert error';
            alertBox.style.display = 'block';
        }
    }
}
window.handleOfficeCancelSubmit = handleOfficeCancelSubmit;

function openSubstitutePresiderModal(hearingId) {
    const input = document.getElementById('substituteHearingId');
    const presiderSelect = document.getElementById('substitutePresiderId');
    const reason = document.getElementById('substituteReason');
    const consent = document.getElementById('partiesConsentCheckbox');
    const alertBox = document.getElementById('substituteAlert');
    if (input) input.value = hearingId;
    if (presiderSelect) presiderSelect.value = '';
    if (reason) reason.value = '';
    if (consent) consent.checked = false;
    if (alertBox) alertBox.style.display = 'none';
    loadPresiders();
    showModal('substitutePresiderModal');
}
window.openSubstitutePresiderModal = openSubstitutePresiderModal;

async function handleSubstituteSubmit(event) {
    if (event) event.preventDefault();
    const form = document.getElementById('substitutePresiderForm');
    const alertBox = document.getElementById('substituteAlert');
    if (!form) return;

    const consent = document.getElementById('partiesConsentCheckbox');
    if (!consent || !consent.checked) {
        if (alertBox) {
            alertBox.textContent = 'Mandatory party consent checkbox must be verified before proceeding.';
            alertBox.className = 'alert error';
            alertBox.style.display = 'block';
        }
        return;
    }

    try {
        const formData = new FormData(form);
        const result = await api('../../../backend/api/hearings/substitute.php', {
            method: 'POST',
            body: formData
        });
        closeModal('substitutePresiderModal');
        setMessage(result.message || 'Substitute presider designated with mutual party consent.', true);
        await Promise.all([loadHearings(), loadCombinedRecords(currentPage)]);
        if (activeHearingAttendanceData?.hearing_id) {
            await openHearingAttendanceModal(activeHearingAttendanceData.hearing_id);
        }
    } catch (err) {
        if (alertBox) {
            alertBox.textContent = err.message || 'Substitute presider assignment failed.';
            alertBox.className = 'alert error';
            alertBox.style.display = 'block';
        }
    }
}
window.handleSubstituteSubmit = handleSubstituteSubmit;

function goToStageMinutesCurrent(hearingId, caseId) {
    const h = activeHearingAttendanceData || {};
    const hId = hearingId || h.hearing_id;
    const cId = caseId || h.case_id;
    if (!hId) return;

    const hType = h.hearing_type || 'Mediation';
    let targetUrl = `../cases/mediation-workspace.php?case_id=${encodeURIComponent(cId)}&hearing_id=${encodeURIComponent(hId)}#minutesSection`;
    if (hType === 'Conciliation') {
        targetUrl = `../cases/pangkat-workspace.php?case_id=${encodeURIComponent(cId)}&hearing_id=${encodeURIComponent(hId)}#minutesSection`;
    } else if (hType === 'Arbitration') {
        targetUrl = `../cases/arbitration-workspace.php?case_id=${encodeURIComponent(cId)}&hearing_id=${encodeURIComponent(hId)}#minutesSection`;
    }

    window.location.href = targetUrl;
}
window.goToStageMinutesCurrent = goToStageMinutesCurrent;
window.openSessionMinutesModalCurrent = goToStageMinutesCurrent;
window.openSessionMinutesModal = goToStageMinutesCurrent;

function openFailMediationModal(hearingId) {
    const hearing = calendarHearings.find((item) => String(item.hearing_id) === String(hearingId)) || activeHearingAttendanceData || {};
    const caseId = hearing.case_id;
    if (!caseId) {
        setMessage('Open a Mediation hearing before referring its case to Pangkat.');
        return;
    }

    // The Mediation workspace owns the complete referral workflow, including
    // the three-member Lupon panel and statutory progression checks.
    window.location.href = `../cases/mediation-workspace.php?case_id=${encodeURIComponent(caseId)}&open_referral=1`;
}
window.openFailMediationModal = openFailMediationModal;

async function handleFailMediationSubmit(event) {
    if (event) event.preventDefault();
    const form = document.getElementById('failMediationForm');
    const alertBox = document.getElementById('failMediationAlert');
    if (!form) return;

    try {
        const formData = new FormData(form);
        const result = await api('../../../backend/api/hearings/fail-mediation.php', {
            method: 'POST',
            body: formData
        });
        closeModal('failMediationModal');
        setMessage(result.message || 'Mediation declared failed. Case elevated to Conciliation and KP Form 10 generated.', true);
        await Promise.all([loadHearings(), loadCombinedRecords(currentPage)]);
        if (activeHearingAttendanceData?.case_id) {
            await viewCaseTransferPackage(activeHearingAttendanceData.case_id);
        }
    } catch (err) {
        if (alertBox) {
            alertBox.textContent = err.message || 'Failed to terminate mediation.';
            alertBox.className = 'alert error';
            alertBox.style.display = 'block';
        }
    }
}
window.handleFailMediationSubmit = handleFailMediationSubmit;

async function viewCaseTransferPackage(caseId) {
    if (!caseId) {
        setMessage('A valid case reference is required.');
        return;
    }
    const container = document.getElementById('transferPackageContent');
    if (container) {
        container.innerHTML = '<div style="text-align: center; padding: 20px; color: #64748b;">Loading case transfer package...</div>';
    }
    showModal('transferPackageModal');
    try {
        const res = await api(`../../../backend/api/hearings/transfer-package.php?case_id=${encodeURIComponent(caseId)}`);
        const pkg = res.data;
        if (!container) return;

        const c = pkg.case || {};
        const hearings = pkg.hearings || [];
        const docs = pkg.documents || [];

        let hearingsHtml = hearings.length ? hearings.map(h => `
            <tr>
                <td><strong>${escapeHtml(h.hearing_type)}</strong></td>
                <td>${escapeHtml(formatDateTime(h.hearing_date))}</td>
                <td>${escapeHtml(h.presider_name || 'Presider')} ${h.substitute_name ? `<br><small style="color: #b45309;">(Sub: ${escapeHtml(h.substitute_name)})</small>` : ''}</td>
                <td><span class="badge ${h.status === 'Completed' ? 'badge-success' : (h.status === 'Office Cancelled' ? 'badge-warning' : 'badge-secondary')}">${escapeHtml(h.status || 'Scheduled')}</span></td>
                <td>${escapeHtml(h.session_outcome || '—')}</td>
            </tr>
        `).join('') : '<tr><td colspan="5" class="empty-state">No mediation sessions on record.</td></tr>';

        let docsHtml = docs.length ? docs.map(d => `
            <div style="display: flex; justify-content: space-between; align-items: center; padding: 8px 12px; background: #fff; border: 1px solid #e2e8f0; border-radius: 6px; margin-bottom: 6px;">
                <div>
                    <strong>${escapeHtml(d.template_name || 'Document')}</strong>
                    <div style="font-size: 0.78rem; color: #64748b;">Generated: ${escapeHtml(formatDateTime(d.created_at))} · Status: ${escapeHtml(d.service_status || 'Generated')}</div>
                </div>
                ${d.file_path ? `<a href="../../../${escapeHtml(d.file_path)}" target="_blank" class="btn-secondary" style="font-size: 0.78rem; padding: 4px 10px;">View PDF</a>` : ''}
            </div>
        `).join('') : '<div class="empty-state">No generated documents yet.</div>';

        container.innerHTML = `
            <div style="display: grid; grid-template-columns: 2fr 1fr; gap: 16px; margin-bottom: 16px;">
                <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px;">
                    <h3 style="margin: 0 0 8px; font-size: 1rem; color: #1e293b;">Case Docket #${escapeHtml(c.case_number || '—')}</h3>
                    <div style="font-size: 0.86rem; color: #334155; line-height: 1.6;">
                        <strong>Complaint:</strong> ${escapeHtml(c.complaint_title || '—')}<br>
                        <strong>Complainant:</strong> ${escapeHtml(c.complainant_name || '—')} (${escapeHtml(c.complainant_contact || 'N/A')})<br>
                        <strong>Respondent:</strong> ${escapeHtml(c.respondent_name || '—')} (${escapeHtml(c.respondent_contact || 'N/A')})<br>
                        <strong>Relief Sought:</strong> ${escapeHtml(c.relief_sought || '—')}
                    </div>
                </div>
                <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 14px;">
                    <h4 style="margin: 0 0 6px; font-size: 0.88rem; color: #1e40af;">Pangkat Handover Status</h4>
                    <p style="font-size: 0.82rem; color: #1e3a8a; margin: 0 0 8px; line-height: 1.45;">
                        Mediation before Punong Barangay concluded. Case is ready for 3-member Pangkat Tagapagkasundo constitution.
                    </p>
                    ${Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0) === 2
                        ? `<a href="../complaints/complaint-details.php?id=${encodeURIComponent(c.complaint_id || c.case_id)}&tab=conciliation" class="btn-create" style="display: block; text-align: center; text-decoration: none; font-size: 0.82rem; padding: 6px 10px;">Constitute Pangkat in Case Details &rarr;</a>`
                        : `<a href="../cases/case-list.php?assign_case_id=${encodeURIComponent(c.case_id)}#caseAssignments" class="btn-create" style="display: block; text-align: center; text-decoration: none; font-size: 0.82rem; padding: 6px 10px;">Constitute Pangkat in Case Assignments &rarr;</a>`}
                </div>
            </div>

            <div style="margin-bottom: 16px;">
                <h4 style="font-size: 0.9rem; font-weight: 700; color: #1e293b; margin: 0 0 8px;">1. Mediation Session History (${hearings.length})</h4>
                <div class="table-container" style="max-height: 200px; overflow-y: auto;">
                    <table>
                        <thead><tr><th>Session</th><th>Date &amp; Time</th><th>Presider</th><th>Status</th><th>Outcome</th></tr></thead>
                        <tbody>${hearingsHtml}</tbody>
                    </table>
                </div>
            </div>

            <div>
                <h4 style="font-size: 0.9rem; font-weight: 700; color: #1e293b; margin: 0 0 8px;">2. Transferred Documents &amp; Notices (${docs.length})</h4>
                ${docsHtml}
            </div>
        `;
    } catch (err) {
        if (container) {
            container.innerHTML = `<div class="alert error">${escapeHtml(err.message)}</div>`;
        }
    }
}
window.viewCaseTransferPackage = viewCaseTransferPackage;


// AGAP_UNIFIED_SYNC_HEARINGS
window.addEventListener('agap:data-changed', async (event) => {
    const changed = event.detail?.modules || [];
    if (!changed.some((name) => ['complaints', 'cases', 'assignments', 'pangkat', 'hearings', 'deadlines', 'history'].includes(name))) {
        return;
    }
    if (document.body.dataset.hearingSyncRefreshing === '1') return;
    document.body.dataset.hearingSyncRefreshing = '1';
    try {
        await Promise.allSettled([
            loadHearings(),
            loadDeadlines(),
            loadCombinedRecords(currentPage),
            loadCases(),
            loadAttendanceKPIs()
        ]);
    } finally {
        window.setTimeout(() => delete document.body.dataset.hearingSyncRefreshing, 400);
    }
});
