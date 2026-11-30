(() => {
    'use strict';
    const root = document.querySelector('.admin-brief');
    if (!root) return;

    const state = { loading: false, navigating: false, cases: [], hearings: [] };
    const byId = (id) => document.getElementById(id);
    const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (ch) => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#039;','"':'&quot;'}[ch]));
    const num = (value) => Number(value || 0);
    const statusKey = (value) => String(value || '').toLowerCase();
    const caseUrl = (item, tab = 'overview') => item.complaint_id ? `../complaints/complaint-details.php?id=${encodeURIComponent(item.complaint_id)}&tab=${encodeURIComponent(tab)}` : '../complaints/complaint-list.php';
    const formatDate = (value) => {
        if (!value) return 'Schedule pending';
        const date = new Date(String(value).replace(' ', 'T'));
        return Number.isNaN(date.getTime()) ? String(value) : new Intl.DateTimeFormat('en-PH', {dateStyle:'medium', timeStyle:'short'}).format(date);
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

    function renderCase(item, actionLabel, tab) {
        const ref = item.case_number || item.complaint_number || `Case #${item.case_id || ''}`;
        const parties = [item.complainant_names, item.respondent_names].filter(Boolean).join(' vs. ') || item.complaint_title || 'Parties not recorded';
        const status = item.hearing_type ? `${item.hearing_type} · ${formatDate(item.hearing_date)}` : (item.case_status || 'Pending review');
        const searchable = [ref, parties, item.complaint_title, item.category_name, status].filter(Boolean).join(' ').toLowerCase();
        return `<article class="admin-brief__case" data-status="${escapeHtml(statusKey(item.case_status || item.hearing_type))}" data-search="${escapeHtml(searchable)}"><div><strong><span class="admin-brief__case-ref">${escapeHtml(ref)}</span>${escapeHtml(parties)}</strong><p>${escapeHtml(item.category_name || item.complaint_title || status)}</p><small>${escapeHtml(status)}</small></div><a class="admin-brief__button" href="${escapeHtml(caseUrl(item, tab))}" data-guard-nav>${escapeHtml(actionLabel)}</a></article>`;
    }

    function applyFilters() {
        const filter = byId('adminCaseFilter')?.value || 'all';
        const query = (byId('adminCaseSearch')?.value || '').trim().toLowerCase();
        root.querySelectorAll('.admin-brief__case').forEach((card) => {
            const status = card.dataset.status || '';
            const filterMatch = filter === 'all' || status.includes(filter) || (filter === 'cfa' && (status.includes('cfa') || status.includes('court')));
            const searchMatch = !query || (card.dataset.search || '').includes(query);
            card.hidden = !(filterMatch && searchMatch);
        });
    }

    function render(data) {
        const captain = data.captain_summary || {};
        byId('adminMetricMediation').textContent = num(data.mediation_cases);
        byId('adminMetricConciliation').textContent = num(data.pangkat_conciliations);
        byId('adminMetricSettled').textContent = num(data.settled_cases);
        byId('adminMetricCfa').textContent = num(data.cfa_cases);
        byId('adminUsersCount').textContent = num(data.active_users);
        byId('adminSettlementRate').textContent = `${num(captain.overall_resolution_rate_pct).toFixed(1)}% overall settlement rate`;
        byId('adminBriefFocus').textContent = `Priority focus: ${num(data.mediation_cases)} mediation hearing(s) for PB oversight, ${num(data.cfa_cases)} CFA / court endorsement(s), and ${num(captain.overall_resolution_rate_pct).toFixed(1)}% settlement rate.`;

        const hearings = (Array.isArray(data.today_hearings) ? data.today_hearings : []).filter((item) => statusKey(item.hearing_type).includes('mediation'));
        const mediationFallback = (Array.isArray(data.cases) ? data.cases : []).filter((item) => statusKey(item.case_status).includes('mediation'));
        const mediationItems = hearings.length ? hearings : mediationFallback;
        byId('priorityOneCount').textContent = `(${mediationItems.length})`;
        byId('adminMediationQueue').innerHTML = mediationItems.length ? mediationItems.slice(0, 5).map((item) => renderCase(item, 'Open Mediation', 'mediation')).join('') : '<div class="admin-brief__empty">No PB mediation hearings currently require attention.</div>';

        const resolutionItems = (Array.isArray(data.cases) ? data.cases : []).filter((item) => /conciliation|settled|cfa|court/i.test(item.case_status || ''));
        byId('priorityTwoCount').textContent = `(${resolutionItems.length})`;
        byId('adminResolutionQueue').innerHTML = resolutionItems.length ? resolutionItems.slice(0, 8).map((item) => renderCase(item, 'Inspect Case', /conciliation/i.test(item.case_status || '') ? 'conciliation' : 'arbitration')).join('') : '<div class="admin-brief__empty">No conciliation, CFA, or settled cases match the current period.</div>';

        const pipeline = [
            ['BPSO Blotter / Verification', num(data.pending_review), ''],
            ['LISO Screening', num(data.pending_review), ''],
            ['Stage 0: Paanyaya', num(data.active_paanyaya || data.paanyaya_complaints), ''],
            ['Stage 1: PB Mediation', num(data.mediation_cases), 'admin-brief__pipeline-row--blue'],
            ['Stage 2: Pangkat Conciliation', num(data.pangkat_conciliations), ''],
            ['Settled / CFA Issued', num(data.settled_cases) + num(data.cfa_cases), 'admin-brief__pipeline-row--green']
        ];
        const pipelineTotal = pipeline.reduce((sum, row) => sum + row[1], 0);
        byId('adminPipelineTotal').textContent = `(${pipelineTotal} total)`;
        byId('adminPipeline').innerHTML = pipeline.map(([label,value,klass]) => `<div class="admin-brief__pipeline-row ${klass}"><span>${escapeHtml(label)}</span><b>${value}</b></div>`).join('');

        const activity = Array.isArray(data.audit_feed) ? data.audit_feed.slice(0, 5) : [];
        byId('adminRecentActivity').innerHTML = activity.length ? activity.map((item) => `<article class="admin-brief__activity-item"><strong>${escapeHtml(item.user_name || 'System')}</strong><p>${escapeHtml(item.action || 'Updated AGAP records')}</p><small>${escapeHtml(item.module_name || 'System')} · ${escapeHtml(formatDate(item.audit_date))}</small></article>`).join('') : '<div class="admin-brief__empty">No recent staff activity recorded.</div>';
        applyFilters();
    }

    async function loadDashboard() {
        if (state.loading) return;
        state.loading = true;
        root.classList.add('is-loading');
        byId('adminBriefMessage').textContent = '';
        try {
            const response = await fetch('../../../backend/api/dashboard/statistics.php?period=all', {headers:{Accept:'application/json'}, cache:'no-store'});
            if (response.status === 401 || response.status === 403) {
                guardedNavigate('../auth/login.php?error=session_expired');
                return;
            }
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || payload.success === false) throw new Error(payload.message || 'Unable to load dashboard data.');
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
    loadDashboard();
})();
