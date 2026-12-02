(() => {
    'use strict';
    const monthNames = Array.from({ length: 12 }, (_, index) => new Date(2000, index, 1).toLocaleString('en', { month: 'long' }));
    const descriptions = {
        certificate: ['Certificate to File Action Cases', 'Generate the Certificate to File Action Cases report using recorded CFA issuances.'],
        monitoring: ['Generate KP Monitoring Report', 'Choose the reporting quarter and covering months. Statistics are calculated from docketed cases.'],
        form8: ['Generate LTIA Form 08', 'Generate the KP Case Record and Settlement Log for the selected filing period.'],
        form6: ['Generate LTIA Form 06 – Summary of Cases', 'Generate the official Summary of Cases matching your selected calendar year and period.'],
        'council-brief': ['Sangguniang Barangay Brief', 'Generate or download the one-page executive memorandum with official Barangay Tumana & Marikina seals.']
    };

    document.addEventListener('DOMContentLoaded', () => {
        const modal = document.getElementById('officialReportModal');
        const form = document.getElementById('officialReportForm');
        const month = document.getElementById('officialReportMonth');
        const monthGroup = document.getElementById('officialMonthGroup');
        const periodGroup = document.getElementById('officialPeriodGroup');
        const periodSelect = document.getElementById('officialReportPeriod');
        const year = document.getElementById('officialReportYear');
        const type = document.getElementById('officialReportType');
        const monitoring = document.getElementById('officialMonitoringFields');
        const quarter = document.getElementById('officialReportQuarter');
        const checks = document.getElementById('officialReportMonths');
        const dateAccomplished = document.getElementById('officialReportDateAccomplished');
        const pdfBtn = document.getElementById('officialReportPdfBtn');
        if (!modal || !form || !month || !year || !type) return;

        const now = new Date();
        monthNames.forEach((name, index) => month.add(new Option(name, String(index + 1))));
        checks.innerHTML = monthNames.map((name, index) => `<label><input type="checkbox" name="months[]" value="${index + 1}"> ${name.slice(0, 3)}</label>`).join('');
        month.value = String(now.getMonth() + 1);
        year.value = String(now.getFullYear());
        dateAccomplished.value = now.toISOString().slice(0, 10);

        const close = () => { modal.style.display = 'none'; document.body.style.overflow = ''; };

        const syncVisibility = () => {
            const reportType = type.value;
            const isMonitoring = reportType === 'monitoring';
            const isCouncilBrief = reportType === 'council-brief';

            if (monitoring) {
                monitoring.hidden = !isMonitoring;
                monitoring.style.display = isMonitoring ? 'grid' : 'none';
            }
            if (periodGroup) periodGroup.style.display = (isMonitoring || isCouncilBrief) ? 'none' : '';

            const showMonth = isCouncilBrief || (!isMonitoring && periodSelect?.value === 'monthly');
            if (monthGroup) monthGroup.style.display = showMonth ? '' : 'none';
            month.required = showMonth;
        };

        const setQuarterMonths = () => {
            const start = (Number(quarter.value) - 1) * 3 + 1;
            checks.querySelectorAll('input').forEach(box => {
                const m = Number(box.value);
                box.checked = m >= start && m < start + 3;
            });
            updateAccomplishedDate();
        };

        const updateAccomplishedDate = () => {
            const selected = [...checks.querySelectorAll('input:checked')].map(box => Number(box.value));
            if (!selected.length) return;
            const reportYear = Number(year.value) || now.getFullYear();
            const lastMonth = Math.max(...selected);
            dateAccomplished.value = new Date(reportYear, lastMonth, 0).toISOString().slice(0, 10);
        };

        const buildTargetUrl = (asPdf = false) => {
            const reportType = type.value;
            if (reportType === 'council-brief') {
                const params = new URLSearchParams({
                    year: String(year.value || now.getFullYear()),
                    month: String(month.value || now.getMonth() + 1)
                });
                if (asPdf) {
                    params.set('format', 'pdf');
                }
                return `../../../backend/api/reports/council_brief.php?${params}`;
            }

            const params = new URLSearchParams(new FormData(form));
            if (reportType === 'monitoring') {
                const months = [...checks.querySelectorAll('input:checked')].map(box => box.value);
                if (!months.length) {
                    window.agapNotify?.('Select at least one covering month.', 'error', 'Report period');
                    return null;
                }
                params.delete('months[]');
                params.delete('period');
                params.set('months', months.join(','));
            } else if (periodSelect && periodSelect.value !== 'monthly') {
                params.delete('month');
                params.set('period', periodSelect.value);
            } else {
                params.set('period', 'monthly');
            }

            if (asPdf) {
                params.set('format', 'pdf');
            }
            return `../../../backend/api/reports/official.php?${params}`;
        };

        const open = (reportType) => {
            const [title, description] = descriptions[reportType] || descriptions.form6;
            type.value = reportType;
            document.getElementById('officialReportModalTitle').textContent = title;
            document.getElementById('officialReportDescription').textContent = description;

            // Default year/period sync with top inline Form 06 selectors if present
            const inlineYear = document.querySelector('select[name="form6_year"]')?.value;
            const inlinePeriod = document.querySelector('select[name="form6_period"]')?.value;
            if (inlineYear) year.value = inlineYear;
            if (periodSelect && inlinePeriod) periodSelect.value = inlinePeriod;

            if (reportType === 'monitoring') {
                quarter.value = String(Math.floor(now.getMonth() / 3) + 1);
                setQuarterMonths();
            }
            syncVisibility();
            modal.style.display = 'flex';
            document.body.style.overflow = 'hidden';
        };

        document.querySelectorAll('.official-report-launch').forEach(button => {
            button.addEventListener('click', () => open(button.dataset.reportType));
        });
        [document.getElementById('officialReportClose'), document.getElementById('officialReportCancel')].forEach(button => {
            button?.addEventListener('click', close);
        });
        modal.addEventListener('click', event => { if (event.target === modal) close(); });
        periodSelect?.addEventListener('change', syncVisibility);
        quarter.addEventListener('change', setQuarterMonths);
        checks.addEventListener('change', updateAccomplishedDate);
        year.addEventListener('change', updateAccomplishedDate);

        form.addEventListener('submit', event => {
            event.preventDefault();
            const url = buildTargetUrl(false);
            if (!url) return;
            window.open(url, '_blank', 'width=1200,height=820,noopener,noreferrer');
            close();
        });

        pdfBtn?.addEventListener('click', () => {
            const url = buildTargetUrl(true);
            if (!url) return;
            window.location.assign(url);
            close();
        });
    });
})();
