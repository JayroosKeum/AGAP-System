(() => {
    'use strict';
    const root = document.querySelector('.admin-brief');
    if (!root) return;

    const state = { loading: false, navigating: false, mediationHearings: [] };
    const byId = (id) => document.getElementById(id);
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;'
    }[ch]));
    const num = (value) => Number(value || 0);
    const statusKey = (value) => String(value || '').toLowerCase();
    const caseUrl = (item, tab = 'overview') => item.complaint_id
        ? `../complaints/complaint-details.php?id=${encodeURIComponent(item.complaint_id)}&tab=${encodeURIComponent(tab)}`
        : '../complaints/complaint-list.php';

    const formatSchedule = (value) => {
        if (!value) return 'Schedule pending';
        const raw = String(value).trim();
        const match = raw.match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/);
        if (match) return `${match[1]} ${match[2]}`;
        const date = new Date(raw.replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? raw : new Intl.DateTimeFormat('en-PH', {
            dateStyle: 'medium',
            timeStyle: 'short'
        }).format(date);
    };

    const formatTime = (value) => {
        if (!value) return '';
        const date = new Date(String(value).replace(' ', 'T'));
        if (Number.isNaN(date.getTime())) return String(value);
        return new Intl.DateTimeFormat('en-PH', {
            hour: 'numeric',
            minute: '2-digit'
        }).format(date);
    };

    const truncate = (value, max = 140) => {
        const text = String(value || '').replace(/\s+/g, ' ').trim();
        if (!text || text.length <= max) return text;
        return `${text.slice(0, max - 1).trimEnd()}…`;
    };

    function guardedNavigate(url, source) {
        if (!url || state.navigating) return;
        state.navigating = true;
        source?.setAttribute('aria-disabled', 'true');
        source?.setAttribute('data-loading', 'true');
        window.location.assign(url);
    }

    root.addEventListener('click', (event) => {
        const link = event.target.closest('a[data-guard-nav]');
        if (!link) return;
        event.preventDefault();
        guardedNavigate(link.href, link);
    });

    function buildPartiesHtml(item) {
        const complainant = String(item.complainant_names || '').trim();
        const respondent = String(item.respondent_names || '').trim();
        const handle = String(item.complainant_handle || '').trim();
        const complainantWithHandle = complainant
            ? (handle ? `${escapeHtml(complainant)} <span class="admin-brief__case-handle">(${escapeHtml(handle)})</span>` : escapeHtml(complainant))
            : '';
        if (complainantWithHandle && respondent) {
            return `${complainantWithHandle} vs. ${escapeHtml(respondent)}`;
        }
        return complainantWithHandle || escapeHtml(respondent || item.complaint_title || 'Parties not recorded');
    }

    function renderPriorityOneCase(item) {
        const ref = item.intake_reference || item.complaint_number || item.case_number || `Case #${item.case_id || ''}`;
        const partiesText = [item.complainant_names, item.complainant_handle, item.respondent_names].filter(Boolean).join(' ');
        const title = String(item.complaint_title || '').trim();
        const category = String(item.category_name || '').trim();
        const subtitleParts = [];
        if (title) subtitleParts.push(`“${title}”`);
        if (category && category.toLowerCase() !== title.toLowerCase()) subtitleParts.push(category);
        const subtitleLine = subtitleParts.join(' | ');
        const narrativeSnippet = truncate(item.narrative, 145);

        const schedDate = item.hearing_date || item.next_hearing_date;
        const schedStatus = item.latest_summons_status === 'Served'
            ? 'Mediation Summons Served'
            : (item.next_hearing_status || item.status)
                ? `Mediation ${item.next_hearing_status || item.status}`
                : 'Awaiting Mediation Schedule';
        const scheduleLine = `Schedule: ${formatSchedule(schedDate)} · ${schedStatus}`;

        const searchable = [ref, item.case_number, partiesText, title, category, item.narrative, scheduleLine]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return `
            <article class="admin-brief__case" data-status="${escapeHtml(statusKey(item.case_status || item.hearing_type || 'mediation'))}" data-search="${escapeHtml(searchable)}">
                <div class="admin-brief__case-body">
                    <div class="admin-brief__case-top">
                        <span class="admin-brief__case-ref">${escapeHtml(ref)}</span>
                        <span class="admin-brief__case-sep" aria-hidden="true">·</span>
                        <span class="admin-brief__case-parties">${buildPartiesHtml(item)}</span>
                    </div>
                    ${subtitleLine ? `<p class="admin-brief__case-category">${escapeHtml(subtitleLine)}</p>` : ''}
                    ${narrativeSnippet ? `<p class="admin-brief__case-narrative">${escapeHtml(narrativeSnippet)}</p>` : ''}
                    <small class="admin-brief__case-meta">${escapeHtml(scheduleLine)}</small>
                </div>
                <a class="admin-brief__button admin-brief__button--primary" href="${escapeHtml(caseUrl(item, 'mediation'))}" data-guard-nav>Open Mediation <span aria-hidden="true">→</span></a>
            </article>
        `;
    }

    function describeResolutionStatus(item) {
        const status = String(item.case_status || '').trim();
        if (/conciliation/i.test(status)) {
            return item.next_hearing_date
                ? `Pangkat Conciliation Scheduled (${formatSchedule(item.next_hearing_date)})`
                : 'Pangkat Conciliation Scheduled';
        }
        if (/settled/i.test(status)) {
            return 'Settled — Amicable Settlement';
        }
        if (/cfa|court/i.test(status)) {
            return 'CFA Issued — Court Endorsement';
        }
        if (/arbitration/i.test(status)) {
            return 'Arbitration Proceeding';
        }
        return status || 'Pending review';
    }

    function renderPriorityTwoCase(item) {
        const ref = item.intake_reference || item.complaint_number || item.case_number || `Case #${item.case_id || ''}`;
        const statusLine = describeResolutionStatus(item);
        const tab = /conciliation/i.test(item.case_status || '') ? 'conciliation' : 'arbitration';
        const searchable = [ref, item.case_number, item.complainant_names, item.complainant_handle, item.respondent_names, item.complaint_title, item.category_name, item.narrative, statusLine]
            .filter(Boolean)
            .join(' ')
            .toLowerCase();

        return `
            <article class="admin-brief__case" data-status="${escapeHtml(statusKey(item.case_status))}" data-search="${escapeHtml(searchable)}">
                <div class="admin-brief__case-body">
                    <div class="admin-brief__case-top">
                        <span class="admin-brief__case-ref">${escapeHtml(ref)}</span>
                        <span class="admin-brief__case-sep" aria-hidden="true">·</span>
                        <span class="admin-brief__case-parties">${buildPartiesHtml(item)}</span>
                    </div>
                    <p class="admin-brief__case-substatus">${escapeHtml(statusLine)}</p>
                </div>
                <a class="admin-brief__button" href="${escapeHtml(caseUrl(item, tab))}" data-guard-nav>Inspect Case <span aria-hidden="true">→</span></a>
            </article>
        `;
    }

    function applyFilters() {
        const filter = byId('adminCaseFilter')?.value || 'all';
        const query = (byId('adminCaseSearch')?.value || '').trim().toLowerCase();
        root.querySelectorAll('.admin-brief__case').forEach((card) => {
            const status = card.dataset.status || '';
            const filterMatch = filter === 'all'
                || status.includes(filter)
                || (filter === 'cfa' && (status.includes('cfa') || status.includes('court')));
            const searchMatch = !query || (card.dataset.search || '').includes(query);
            card.hidden = !(filterMatch && searchMatch);
        });
    }

    function mergeMediationItems(data) {
        const cases = Array.isArray(data.cases) ? data.cases : [];
        const mediationCases = cases.filter((item) => statusKey(item.case_status) === 'mediation');
        const caseById = new Map(cases.map((item) => [String(item.case_id || item.complaint_id || ''), item]));

        const hearings = (Array.isArray(data.today_hearings) ? data.today_hearings : [])
            .filter((item) => statusKey(item.hearing_type).includes('mediation'));

        const seen = new Set();
        const merged = [];

        hearings.forEach((h) => {
            const key = String(h.case_id || h.complaint_id || '');
            if (!key || seen.has(key)) return;
            seen.add(key);
            const base = caseById.get(key) || {};
            merged.push({ ...base, ...h, case_status: base.case_status || h.case_status || 'Mediation' });
        });

        mediationCases.forEach((c) => {
            const key = String(c.case_id || c.complaint_id || '');
            if (!key || seen.has(key)) return;
            seen.add(key);
            merged.push(c);
        });

        return merged;
    }

    function render(data) {
        const captain = data.captain_summary || {};
        const resolutionRate = num(captain.overall_resolution_rate_pct);
        const rateLabel = Number.isInteger(resolutionRate) ? `${resolutionRate}%` : `${resolutionRate.toFixed(1)}%`;

        byId('adminMetricMediation').textContent = num(data.mediation_cases);
        byId('adminMetricConciliation').textContent = num(data.pangkat_conciliations);
        byId('adminMetricSettled').textContent = num(data.settled_cases);
        byId('adminMetricCfa').textContent = num(data.cfa_cases);
        byId('adminUsersCount').textContent = `(${num(data.active_users)})`;
        if (byId('adminAuditCount')) {
            const auditTotal = data.audit_total ?? (Array.isArray(data.audit_feed) ? data.audit_feed.length : 0);
            byId('adminAuditCount').textContent = `(${num(auditTotal)})`;
        }
        byId('adminSettlementRate').textContent = `${rateLabel} overall settlement rate`;
        byId('adminBriefFocus').textContent = `Priority focus: ${num(data.mediation_cases)} mediation hearing(s) you preside over, ${num(data.cfa_cases)} CFA court endorsement(s), and ${rateLabel} settlement rate.`;

        const mediationItems = mergeMediationItems(data);
        state.mediationHearings = (Array.isArray(data.calendar_hearings) ? data.calendar_hearings : [])
            .filter((item) => String(item.record_type || 'hearing').toLowerCase() === 'hearing')
            .filter((item) => /mediation|initial hearing/i.test(String(item.hearing_type || '')))
            .map((item) => ({
                type: 'hearing',
                id: Number(item.hearing_id || 0),
                complaint_id: Number(item.complaint_id || 0),
                case_id: Number(item.case_id || 0),
                queue_date: String(item.hearing_date || '').slice(0, 10),
                official_time: String(item.hearing_date || ''),
                venue: item.venue || '',
                presiding_officer_id: item.presiding_officer_id ? Number(item.presiding_officer_id) : null,
                presiding_officer_name: item.presiding_officer_name || '',
                updated_at: item.updated_at || '',
                queue_order: Number(item.queue_order || 0),
                title: `${item.case_number || `Case #${item.case_id || ''}`} — ${item.complaint_title || 'Mediation'}`,
                is_locked: Boolean(item.is_locked),
                lock_reason: item.lock_reason || ''
            }))
            .filter((item) => item.id > 0);
        byId('priorityOneCount').textContent = `(${mediationItems.length})`;
        byId('adminMediationQueue').innerHTML = mediationItems.length
            ? mediationItems.slice(0, 5).map(renderPriorityOneCase).join('')
            : '<div class="admin-brief__empty">No PB mediation hearings currently require attention.</div>';

        const resolutionItems = (Array.isArray(data.cases) ? data.cases : [])
            .filter((item) => /conciliation|settled|cfa|court|arbitration/i.test(item.case_status || ''));
        byId('priorityTwoCount').textContent = `(${resolutionItems.length})`;
        byId('adminResolutionQueue').innerHTML = resolutionItems.length
            ? resolutionItems.slice(0, 8).map(renderPriorityTwoCase).join('')
            : '<div class="admin-brief__empty">No conciliation, CFA, or settled cases match the current period.</div>';

        const bpsoCount = data.bpso_pending !== undefined ? num(data.bpso_pending) : num(data.pending_review);
        const lisoCount = data.liso_pending !== undefined ? num(data.liso_pending) : num(data.pending_review);
        const paanyayaCount = num(data.active_paanyaya ?? data.paanyaya_complaints);
        const mediationCount = num(data.mediation_cases);
        const conciliationCount = num(data.pangkat_conciliations);
        const resolvedCount = num(data.settled_cases) + num(data.cfa_cases);

        const pipeline = [
            ['BPSO Blotter / Verification', bpsoCount, ''],
            ['LISO Screening', lisoCount, ''],
            ['Stage 0: Paanyaya', paanyayaCount, ''],
            ['Stage 1: PB Mediation', mediationCount, 'admin-brief__pipeline-row--blue'],
            ['Stage 2: Pangkat Conciliation', conciliationCount, 'admin-brief__pipeline-row--indigo'],
            ['Settled / CFA Issued', resolvedCount, 'admin-brief__pipeline-row--green']
        ];
        const pipelineTotal = pipeline.reduce((sum, row) => sum + row[1], 0);
        byId('adminPipelineTotal').textContent = `(${pipelineTotal} Total)`;
        byId('adminPipeline').innerHTML = pipeline
            .map(([label, value, klass]) => `<div class="admin-brief__pipeline-row ${klass}"><span>${escapeHtml(label)}</span><b>${value}</b></div>`)
            .join('');

        const activity = Array.isArray(data.audit_feed) ? data.audit_feed.slice(0, 5) : [];
        byId('adminRecentActivity').innerHTML = activity.length
            ? activity.map((item) => {
                const actor = escapeHtml(item.user_name || 'System');
                const action = escapeHtml(item.action || 'Updated AGAP records');
                const refOrModule = escapeHtml(item.target_reference || item.module_name || 'System');
                const timeText = escapeHtml(formatTime(item.audit_date));
                return `
                    <article class="admin-brief__activity-item">
                        <p class="admin-brief__activity-title"><strong>${actor}</strong> - <span class="admin-brief__activity-action">${action}</span></p>
                        <small>${refOrModule}${timeText ? ` · ${timeText}` : ''}</small>
                    </article>
                `;
            }).join('')
            : '<div class="admin-brief__empty">No recent staff activity recorded.</div>';

        applyFilters();
    }

    async function loadDashboard() {
        if (state.loading) return;
        state.loading = true;
        root.classList.add('is-loading');
        byId('adminBriefMessage').textContent = '';
        try {
            const response = await fetch('../../../backend/api/dashboard/statistics.php?period=all', {
                headers: { Accept: 'application/json' },
                cache: 'no-store'
            });
            if (response.status === 401 || response.status === 403) {
                guardedNavigate('../auth/login.php?error=session_expired');
                return;
            }
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || payload.success === false) {
                throw new Error(payload.message || 'Unable to load dashboard data.');
            }
            render(payload.data || payload);
        } catch (error) {
            byId('adminBriefMessage').textContent = error.message || 'Unable to load the dashboard. Please refresh the page.';
            byId('adminMediationQueue').innerHTML = '<div class="admin-brief__empty">Mediation queue is temporarily unavailable.</div>';
            byId('adminResolutionQueue').innerHTML = '<div class="admin-brief__empty">Case queue is temporarily unavailable.</div>';
        } finally {
            state.loading = false;
            root.classList.remove('is-loading');
        }
    }

    byId('adminCaseFilter')?.addEventListener('change', applyFilters);
    byId('adminCaseSearch')?.addEventListener('input', applyFilters);
    byId('adminRescheduleMediationBtn')?.addEventListener('click', () => {
        const controller = window.AgapDocketDragSchedule;
        if (!controller?.openReschedulePicker) {
            byId('adminBriefMessage').textContent = 'The rescheduling controls did not load. Please refresh the dashboard.';
            return;
        }
        controller.openReschedulePicker(state.mediationHearings, {
            apiUrl: '../../../backend/api/hearings/queue.php',
            onRefresh: loadDashboard,
            onToast: (message, isError) => {
                if (window.agapNotify) window.agapNotify(message, isError ? 'error' : 'success', isError ? 'Reschedule Error' : 'Mediation Rescheduled');
                else byId('adminBriefMessage').textContent = message;
            }
        });
    });
    window.addEventListener('agap:hearing-schedule-updated', loadDashboard);
    loadDashboard();
})();
