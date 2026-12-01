document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('recordsSearchForm');
    const results = document.getElementById('complaintTable');
    const summary = document.getElementById('resultSummary');
    if (!form || !results) return;

    const complaintView = results.id === 'complaintTable';
    const columnCount = 5;

    const searchInput = document.getElementById('searchQuery');
    const clearInputBtn = document.getElementById('clearSearchInput');
    const clearBtn = document.getElementById('clearSearch');
    const statusSelect = document.getElementById('searchStatus');
    const caseTypeSelect = document.getElementById('searchType');
    const categorySelect = document.getElementById('searchCategory');
    const fromInput = document.getElementById('searchFrom');
    const toInput = document.getElementById('searchTo');
    const drawerToggle = document.getElementById('toggleFilterDrawer');
    const drawerPanel = document.getElementById('filterDrawerPanel');
    const activeDot = document.getElementById('filterActiveDot');
    const chipsContainer = document.getElementById('activeFilterChips');

    // Distinct Lifecycle Attribute Selectors
    const intakeSelect = document.getElementById('searchIntake');
    const stageSelect = document.getElementById('searchStage');
    const dispositionSelect = document.getElementById('searchDisposition');
    const queueSelect = document.getElementById('searchQueue');

    // Sorting Elements
    const sortSelect = document.getElementById('searchSort');
    const sortOrderInput = document.getElementById('sortOrder');
    const sortableHeaders = document.querySelectorAll('.sortable-th');

    let debounceTimer = null;
    let cachedGlobalCounts = null;
    let loadedRows = [];
    let activeRecordsRequest = null;
    let activeSortKey = 'case_no';
    let activeSortDir = 'desc';

    // Pagination State (Default 10 per page, reactive to #complaintPageSize)
    const pageSizeSelect = document.getElementById('complaintPageSize');
    let pageSize = Math.max(1, Number(pageSizeSelect?.value || 10) || 10);
    let currentPage = 1;
    const paginationContainer = document.getElementById('complaintPagination');
    const paginationSummary = document.getElementById('complaintPaginationSummary');
    const paginationControls = document.getElementById('complaintPaginationControls');

    if (pageSizeSelect) {
        pageSizeSelect.addEventListener('change', () => {
            pageSize = Math.max(1, Number(pageSizeSelect.value || 10) || 10);
            currentPage = 1;
            renderPaginatedRows();
        });
    }

    // Toggle secondary filter drawer
    if (drawerToggle && drawerPanel) {
        drawerToggle.addEventListener('click', () => {
            const isOpen = drawerPanel.classList.toggle('open');
            drawerToggle.classList.toggle('active', isOpen);
        });
    }

    // Keyword search input live clear button & debounce
    if (searchInput) {
        const updateClearVisibility = () => {
            if (clearInputBtn) {
                clearInputBtn.style.display = searchInput.value.trim() ? 'block' : 'none';
            }
        };

        searchInput.addEventListener('input', () => {
            updateClearVisibility();
            if (complaintView) {
                clearTimeout(debounceTimer);
                debounceTimer = setTimeout(() => {
                    form.requestSubmit();
                }, 300);
            }
        });

        if (clearInputBtn) {
            clearInputBtn.addEventListener('click', () => {
                searchInput.value = '';
                updateClearVisibility();
                form.requestSubmit();
            });
        }
    }

    // Auto-submit on primary dropdown filter changes
    [caseTypeSelect, categorySelect, queueSelect].forEach(select => {
        if (select) {
            select.addEventListener('change', () => {
                form.requestSubmit();
            });
        }
    });

    // Auto-submit on distinct lifecycle drawer filter changes
    [intakeSelect, stageSelect, dispositionSelect].forEach(select => {
        if (select) {
            select.addEventListener('change', () => {
                // If user filters specifically by intake/stage/disposition, clear single status quick filter
                if (statusSelect && (intakeSelect?.value || stageSelect?.value || dispositionSelect?.value)) {
                    statusSelect.value = '';
                    syncNavTabsWithStatus('');
                }
                form.requestSubmit();
            });
        }
    });

    if (statusSelect) {
        statusSelect.addEventListener('change', () => {
            syncNavTabsWithStatus(statusSelect.value);
            form.requestSubmit();
        });
    }

    // Sort selector dropdown change
    if (sortSelect) {
        sortSelect.addEventListener('change', () => {
            const val = sortSelect.value;
            applySortFromDropdownValue(val);
            updateDrawerActiveState();
        });
    }

    function applySortFromDropdownValue(val) {
        if (val.endsWith('_asc')) {
            activeSortKey = mapSortValueToHeaderKey(val.replace('_asc', ''));
            activeSortDir = 'asc';
        } else if (val.endsWith('_desc')) {
            activeSortKey = mapSortValueToHeaderKey(val.replace('_desc', ''));
            activeSortDir = 'desc';
        } else {
            activeSortKey = mapSortValueToHeaderKey(val);
            activeSortDir = (activeSortKey === 'case_no') ? 'desc' : 'asc';
        }

        updateSortHeadersUI();
        if (loadedRows.length > 0) {
            sortRows(loadedRows, activeSortKey, activeSortDir);
            if (complaintView) {
                currentPage = 1;
                renderPaginatedRows();
            } else {
                renderRows(loadedRows);
            }
        } else {
            form.requestSubmit();
        }
    }

    function mapSortValueToHeaderKey(val) {
        switch (val) {
            case 'case_number': return 'case_no';
            case 'complaint_title':
            case 'complaint_number': return 'complaint';
            case 'parties': return 'parties';
            case 'intake_status':
            case 'current_stage':
            case 'final_disposition': return 'lifecycle';
            default: return val || 'case_no';
        }
    }

    // Interactive Column Header Sorting
    if (sortableHeaders.length > 0) {
        sortableHeaders.forEach(th => {
            th.addEventListener('click', () => {
                const sortKey = th.dataset.sortKey;
                if (!sortKey) return;

                if (activeSortKey === sortKey) {
                    activeSortDir = (activeSortDir === 'asc') ? 'desc' : 'asc';
                } else {
                    activeSortKey = sortKey;
                    activeSortDir = (sortKey === 'case_no') ? 'desc' : 'asc';
                }

                updateSortHeadersUI();

                if (sortOrderInput) {
                    sortOrderInput.value = activeSortDir.toUpperCase();
                }

                // Sync with #searchSort dropdown if appropriate option exists
                syncSortDropdown();

                if (loadedRows.length > 0) {
                    sortRows(loadedRows, activeSortKey, activeSortDir);
                    if (complaintView) {
                        currentPage = 1;
                        renderPaginatedRows();
                    } else {
                        renderRows(loadedRows);
                    }
                } else {
                    form.requestSubmit();
                }
            });
        });
    }

    function updateSortHeadersUI() {
        sortableHeaders.forEach(th => {
            const key = th.dataset.sortKey;
            const ind = document.getElementById(`sortInd_${key}`);
            th.classList.remove('sort-active-asc', 'sort-active-desc');

            if (key === activeSortKey) {
                th.classList.add(`sort-active-${activeSortDir}`);
                if (ind) ind.textContent = (activeSortDir === 'asc') ? '▲' : '▼';
            } else {
                if (ind) ind.textContent = '⇅';
            }
        });
    }

    function syncSortDropdown() {
        if (!sortSelect) return;
        const targetVal = (activeSortKey === 'case_no')
            ? (activeSortDir === 'desc' ? 'case_number_desc' : 'case_number')
            : (activeSortKey === 'complaint')
                ? (activeSortDir === 'desc' ? 'complaint_title_desc' : 'complaint_title')
                : (activeSortKey === 'parties')
                    ? 'parties'
                    : '';

        if (targetVal) {
            const opt = sortSelect.querySelector(`option[value="${targetVal}"]`);
            if (opt) sortSelect.value = targetVal;
        }
    }

    // In-memory row sorting for instantaneous UI feedback
    function sortRows(rows, key, dir) {
        const mult = (dir === 'asc') ? 1 : -1;
        rows.sort((a, b) => {
            switch (key) {
                case 'case_no': {
                    const noA = String(a.case_number || '').toLowerCase();
                    const noB = String(b.case_number || '').toLowerCase();
                    if (!noA && noB) return 1;
                    if (noA && !noB) return -1;
                    return noA.localeCompare(noB) * mult;
                }
                case 'complaint': {
                    const cA = String(a.complaint_title || a.complaint_number || '').toLowerCase();
                    const cB = String(b.complaint_title || b.complaint_number || '').toLowerCase();
                    return cA.localeCompare(cB) * mult;
                }
                case 'parties': {
                    const pA = String(a.parties || '').toLowerCase();
                    const pB = String(b.parties || '').toLowerCase();
                    return pA.localeCompare(pB) * mult;
                }
                case 'lifecycle': {
                    const rank = (r) => {
                        const disp = r.final_disposition || '';
                        if (disp === 'Amicable Settlement') return 10;
                        if (disp.includes('Arbitration')) return 9;
                        if (disp.includes('CFA')) return 8;
                        if (disp.includes('Dismissed')) return 7;
                        const st = r.current_stage || '';
                        if (st.includes('Arbitration')) return 6;
                        if (st.includes('Conciliation')) return 5;
                        if (st.includes('Mediation')) return 4;
                        if (st.includes('Paanyaya')) return 3;
                        if (r.intake_status === 'Under Review') return 2;
                        return 1;
                    };
                    return (rank(a) - rank(b)) * mult;
                }
                default:
                    return 0;
            }
        });
    }

    // Status Navigation Tabs
    const navTabs = document.querySelectorAll('.complaints-nav-tabs .nav-tab-btn');
    navTabs.forEach(tab => {
        tab.addEventListener('click', () => {
            const targetStatus = tab.dataset.tabStatus ?? '';
            navTabs.forEach(t => t.classList.remove('active'));
            tab.classList.add('active');

            if (statusSelect) {
                statusSelect.value = targetStatus;
            }

            // Clear secondary drawer lifecycle filters so tab filter takes priority
            if (intakeSelect) intakeSelect.value = '';
            if (stageSelect) stageSelect.value = '';
            if (dispositionSelect) dispositionSelect.value = '';

            syncNavTabsWithStatus(targetStatus);
            syncUrlState(true);
            form.requestSubmit();
        });
    });

    function syncNavTabsWithStatus(statusVal) {
        navTabs.forEach(tab => {
            const s = tab.dataset.tabStatus ?? '';
            tab.classList.toggle('active', s === statusVal);
        });
        const paanyayaContextBar = document.getElementById('paanyayaContextBar');
        if (paanyayaContextBar) {
            paanyayaContextBar.hidden = (statusVal !== 'Paanyaya');
        }
    }

    function syncUrlState(push = false) {
        if (!complaintView || !window.history) return;
        const url = new URL(window.location.href);
        const statusVal = statusSelect?.value ?? '';
        const qVal = searchInput?.value.trim() ?? '';
        if (statusVal) {
            url.searchParams.set('status', statusVal);
        } else {
            url.searchParams.delete('status');
        }
        url.searchParams.delete('tab');
        if (qVal) {
            url.searchParams.set('q', qVal);
        } else {
            url.searchParams.delete('q');
        }
        const nextUrl = url.pathname + url.search + url.hash;
        const currentUrl = window.location.pathname + window.location.search + window.location.hash;
        if (nextUrl === currentUrl) return;
        if (push) {
            window.history.pushState({ status: statusVal, q: qVal }, '', nextUrl);
        } else {
            window.history.replaceState({ status: statusVal, q: qVal }, '', nextUrl);
        }
    }

    // Form submission
    form.addEventListener('submit', event => {
        event.preventDefault();
        syncNavTabsWithStatus(statusSelect?.value ?? '');
        syncUrlState(false);
        updateDrawerActiveState();
        updateFilterChips();

        results.innerHTML = `
            <tr>
                <td colspan="${columnCount}" class="table-empty-wrap">
                    <div class="empty-icon-circle">⌛</div>
                    <div class="empty-state-title">Loading complaint records...</div>
                </td>
            </tr>
        `;

        if (activeRecordsRequest) activeRecordsRequest.abort();
        const requestController = new AbortController();
        activeRecordsRequest = requestController;
        const requestSeq = (window.__agapRecordsRequestSeq = (window.__agapRecordsRequestSeq || 0) + 1);
        const recordsTimeout = window.setTimeout(() => requestController.abort(), 15000);

        fetch('../../../backend/api/search/records.php?' + new URLSearchParams(new FormData(form)), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { Accept: 'application/json' },
            signal: requestController.signal
        })
            .then(async response => {
                if (requestSeq !== window.__agapRecordsRequestSeq) return null;
                const raw = await response.text();
                let data;
                try {
                    data = JSON.parse(raw);
                } catch (error) {
                    throw new Error('The records API returned invalid JSON. Check the PHP error log.');
                }
                if (!response.ok) throw new Error(data.message || data.error || 'The records could not be loaded.');
                return data;
            })
            .then(rows => {
                if (rows === null || requestSeq !== window.__agapRecordsRequestSeq) return;
                loadedRows = Array.isArray(rows) ? rows : [];
                sortRows(loadedRows, activeSortKey, activeSortDir);
                if (complaintView) {
                    currentPage = 1;
                    updateKpiAndTabCounts(loadedRows);
                    renderPaginatedRows();
                } else {
                    renderRows(loadedRows);
                }
            })
            .catch((error) => {
                if (error?.name === 'AbortError' || requestSeq !== window.__agapRecordsRequestSeq) {
                    return;
                }
                results.innerHTML = `
                    <tr>
                        <td colspan="${columnCount}" class="table-empty-wrap">
                            <div class="empty-icon-circle" style="color: #dc2626; background: #fee2e2;">⚠️</div>
                            <div class="empty-state-title">Unable to load records</div>
                            <div class="empty-state-desc">Please check your connection and try again.</div>
                            <button type="button" class="btn-create" onclick="document.getElementById('recordsSearchForm').requestSubmit()">Retry</button>
                        </td>
                    </tr>
                `;
                if (paginationContainer) paginationContainer.style.display = 'none';
                if (summary) summary.textContent = '';
            })
            .finally(() => {
                window.clearTimeout(recordsTimeout);
                if (activeRecordsRequest === requestController) {
                    activeRecordsRequest = null;
                }
            });
    });

    // Clear search and reset filters
    clearBtn?.addEventListener('click', () => {
        form.reset();
        currentPage = 1;
        if (clearInputBtn) clearInputBtn.style.display = 'none';
        if (drawerPanel) drawerPanel.classList.remove('open');
        if (drawerToggle) drawerToggle.classList.remove('active');

        if (intakeSelect) intakeSelect.value = '';
        if (stageSelect) stageSelect.value = '';
        if (dispositionSelect) dispositionSelect.value = '';
        if (statusSelect) statusSelect.value = '';

        activeSortKey = 'case_no';
        activeSortDir = 'desc';
        updateSortHeadersUI();
        if (sortOrderInput) sortOrderInput.value = 'DESC';
        if (sortSelect) sortSelect.value = 'case_number_desc';

        syncNavTabsWithStatus('');
        updateDrawerActiveState();
        updateFilterChips();

        if (complaintView) {
            form.requestSubmit();
        } else {
            results.innerHTML = `<tr><td colspan="${columnCount}" class="table-empty-wrap">Use the filters above to search records.</td></tr>`;
            if (summary) summary.textContent = '';
        }
    });

    function updateDrawerActiveState() {
        if (!activeDot) return;
        const hasDrawerActive = Boolean(
            (caseTypeSelect && caseTypeSelect.value) ||
            (categorySelect && categorySelect.value) ||
            (sortSelect && sortSelect.value && sortSelect.value !== 'case_number_desc') ||
            (intakeSelect && intakeSelect.value) ||
            (stageSelect && stageSelect.value) ||
            (dispositionSelect && dispositionSelect.value) ||
            (fromInput && fromInput.value) ||
            (toInput && toInput.value)
        );
        activeDot.style.display = hasDrawerActive ? 'inline-block' : 'none';
    }

    function updateFilterChips() {
        if (!chipsContainer) return;
        chipsContainer.innerHTML = '';
        let filterCount = 0;

        const q = searchInput?.value.trim() ?? '';
        if (q) {
            addChip(`Keyword: "${q}"`, () => {
                searchInput.value = '';
                if (clearInputBtn) clearInputBtn.style.display = 'none';
                form.requestSubmit();
            });
            filterCount++;
        }

        const type = caseTypeSelect?.value ?? '';
        if (type) {
            addChip(`Type: ${type}`, () => {
                caseTypeSelect.value = '';
                form.requestSubmit();
            });
            filterCount++;
        }

        const catId = categorySelect?.value ?? '';
        if (catId) {
            const catText = categorySelect.options[categorySelect.selectedIndex]?.text || 'Category';
            addChip(`Category: ${catText}`, () => {
                categorySelect.value = '';
                form.requestSubmit();
            });
            filterCount++;
        }

        const status = statusSelect?.value ?? '';
        if (status) {
            addChip(`Status: ${status === 'in_progress' ? 'In Progress' : status}`, () => {
                statusSelect.value = '';
                syncNavTabsWithStatus('');
                form.requestSubmit();
            });
            filterCount++;
        }

        const intake = intakeSelect?.value ?? '';
        if (intake) {
            addChip(`Intake: ${intake}`, () => {
                intakeSelect.value = '';
                form.requestSubmit();
            });
            filterCount++;
        }

        const stage = stageSelect?.value ?? '';
        if (stage) {
            addChip(`Stage: ${stage}`, () => {
                stageSelect.value = '';
                form.requestSubmit();
            });
            filterCount++;
        }

        const disp = dispositionSelect?.value ?? '';
        if (disp) {
            addChip(`Disposition: ${disp}`, () => {
                dispositionSelect.value = '';
                form.requestSubmit();
            });
            filterCount++;
        }

        const from = fromInput?.value ?? '';
        if (from) {
            addChip(`From: ${from}`, () => {
                fromInput.value = '';
                form.requestSubmit();
            });
            filterCount++;
        }

        const to = toInput?.value ?? '';
        if (to) {
            addChip(`To: ${to}`, () => {
                toInput.value = '';
                form.requestSubmit();
            });
            filterCount++;
        }

        if (clearBtn) {
            clearBtn.style.display = filterCount > 0 ? 'inline-block' : 'none';
        }
    }

    function addChip(label, onRemove) {
        const chip = document.createElement('span');
        chip.className = 'filter-chip';
        chip.innerHTML = `${escapeHtml(label)} <span class="filter-chip-remove" title="Remove filter">&times;</span>`;
        chip.querySelector('.filter-chip-remove').addEventListener('click', onRemove);
        chipsContainer.appendChild(chip);
    }

    function updateKpiAndTabCounts(rows) {
        const isDefaultView = !searchInput?.value.trim() &&
            !caseTypeSelect?.value &&
            !categorySelect?.value &&
            !statusSelect?.value &&
            !intakeSelect?.value &&
            !stageSelect?.value &&
            !dispositionSelect?.value &&
            !fromInput?.value &&
            !toInput?.value;

        if (isDefaultView || !cachedGlobalCounts) {
            const allCount = rows.length;
            const bpsoCount = rows.filter(r => !r.case_id && (r.bpso_status === 'Pending BPSO Review' || r.bpso_status === 'Needs Clarification')).length;
            const reviewCount = rows.filter(r => (r.lifecycle_status === 'Verification' || r.lifecycle_status === 'Under Review') && r.bpso_status !== 'Pending BPSO Review' && r.bpso_status !== 'Needs Clarification').length;
            const mediationCount = rows.filter(r => r.lifecycle_status === 'Mediation').length;
            const conciliationCount = rows.filter(r => r.lifecycle_status === 'Conciliation').length;
            const cfaCount = rows.filter(r => r.lifecycle_status === 'CFA').length;
            const closedCount = rows.filter(r => r.lifecycle_status === 'Resolution / Closed').length;
            const paanyayaCount = rows.filter(r => r.lifecycle_status !== 'Resolution / Closed' && (r.lifecycle_status === 'Paanyaya' || (r.lifecycle_status && r.lifecycle_status.includes('Paanyaya')) || (r.status && r.status.includes('Paanyaya')) || (r.complaint_status && (r.complaint_status.includes('Paanyaya') || r.complaint_status === 'Accepted')) || (!r.case_id && String(r.complaint_number || r.case_number || '').startsWith('P-')))).length;
            const ongoingDocketStatuses = ['Docketed', 'Mediation', 'Conciliation', 'Arbitration', 'CFA Issued'];
            const ongoingDocketCount = rows.filter(r => Boolean(r.case_id) && ongoingDocketStatuses.includes(String(r.case_status || '')) && r.lifecycle_status !== 'Resolution / Closed').length;

            cachedGlobalCounts = {
                all: allCount,
                bpso: bpsoCount,
                review: reviewCount,
                paanyaya: paanyayaCount,
                ongoingDocket: ongoingDocketCount,
                mediation: mediationCount,
                conciliation: conciliationCount,
                cfa: cfaCount,
                closed: closedCount
            };
        }

        const counts = cachedGlobalCounts;
        const setEl = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = String(val);
        };

        setEl('tabCountAll', counts.all);
        setEl('tabCountBpso', counts.bpso || 0);
        setEl('tabCountReview', counts.review || 0);
        setEl('tabCountPaanyaya', counts.paanyaya || 0);
        setEl('tabCountOngoingDocket', counts.ongoingDocket || 0);
        setEl('tabCountMediation', counts.mediation);
        setEl('tabCountConciliation', counts.conciliation);
        setEl('tabCountCfa', counts.cfa);
        setEl('tabCountClosed', counts.closed);
    }

    function renderPaginatedRows() {
        if (!complaintView) {
            renderRows(loadedRows);
            return;
        }

        const total = loadedRows.length;
        const totalPages = Math.ceil(total / pageSize) || 1;

        if (currentPage > totalPages) currentPage = totalPages;
        if (currentPage < 1) currentPage = 1;

        const startIdx = (currentPage - 1) * pageSize;
        const endIdx = Math.min(startIdx + pageSize, total);
        const pageSlice = loadedRows.slice(startIdx, endIdx);

        renderRows(pageSlice, total);
        renderPaginationControls(total, totalPages, startIdx, endIdx);
    }

    function renderPaginationControls(total, totalPages, startIdx, endIdx) {
        if (!paginationContainer || !paginationSummary || !paginationControls) return;

        if (total === 0) {
            paginationContainer.style.display = 'none';
            return;
        }

        paginationContainer.style.display = 'flex';
        const firstNum = total > 0 ? (startIdx + 1) : 0;
        const summaryText = `Showing ${firstNum}–${endIdx} of ${total} complaint record${total === 1 ? '' : 's'}`;
        paginationSummary.textContent = summaryText;

        if (summary) {
            summary.textContent = summaryText;
        }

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
                if (currentPage !== pageNum && !disabled) {
                    currentPage = pageNum;
                    renderPaginatedRows();
                    const tableWrap = document.querySelector('.complaints-table-container');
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
        paginationControls.appendChild(createBtn('‹', currentPage - 1, currentPage <= 1, false, 'Previous page'));

        // Numeric buttons with ellipsis if many pages
        const maxButtons = 5;
        let startPage = Math.max(1, currentPage - Math.floor(maxButtons / 2));
        let endPage = Math.min(totalPages, startPage + maxButtons - 1);
        if (endPage - startPage < maxButtons - 1) {
            startPage = Math.max(1, endPage - maxButtons + 1);
        }

        if (startPage > 1) {
            paginationControls.appendChild(createBtn('1', 1, false, currentPage === 1));
            if (startPage > 2) {
                const ellipsis = document.createElement('span');
                ellipsis.className = 'agap-page-ellipsis';
                ellipsis.textContent = '…';
                paginationControls.appendChild(ellipsis);
            }
        }

        for (let p = startPage; p <= endPage; p++) {
            paginationControls.appendChild(createBtn(String(p), p, false, p === currentPage));
        }

        if (endPage < totalPages) {
            if (endPage < totalPages - 1) {
                const ellipsis = document.createElement('span');
                ellipsis.className = 'agap-page-ellipsis';
                ellipsis.textContent = '…';
                paginationControls.appendChild(ellipsis);
            }
            paginationControls.appendChild(createBtn(String(totalPages), totalPages, false, currentPage === totalPages));
        }

        // Next button
        paginationControls.appendChild(createBtn('›', currentPage + 1, currentPage >= totalPages, false, 'Next page'));
    }

    function renderRows(rows, totalCount) {
        if (!Array.isArray(rows)) throw new Error('Invalid records response.');
        const effectiveTotal = typeof totalCount === 'number' ? totalCount : rows.length;
        if (!effectiveTotal) {
            results.innerHTML = `
                <tr>
                    <td colspan="${columnCount}" class="table-empty-wrap">
                        <div class="empty-icon-circle">🔍</div>
                        <div class="empty-state-title">No complaints found</div>
                        <div class="empty-state-desc">No records match your selected keyword or filter criteria.</div>
                        <button type="button" class="btn-secondary btn-sm" onclick="document.getElementById('clearSearch')?.click()">Reset Filters</button>
                    </td>
                </tr>
            `;
            if (paginationContainer) paginationContainer.style.display = 'none';
            if (summary) summary.textContent = 'Showing 0 complaint records';
            return;
        }
        results.innerHTML = rows.map(row => renderComplaintRow(row)).join('');
    }

    function renderComplaintRow(row) {
        const id = Number(row.complaint_id);
        const caseType = String(row.case_type || 'Civil');
        const caseTypeClass = caseType.toLowerCase() === 'criminal' ? 'badge-type-criminal' : 'badge-type-civil';

        const rowStatus = String(row.complaint_status || row.status || '');
        const caseStatusVal = String(row.case_status || '');
        const hasCase = Boolean(row.case_id);
        const isPaanyaya = !hasCase && (
            rowStatus.includes('Paanyaya') ||
            caseStatusVal.includes('Paanyaya') ||
            row.lifecycle_status === 'Paanyaya' ||
            (Number(row.paanyaya_count || 0) > 0 && !['Docketed', 'Mediation', 'Conciliation', 'Arbitration', 'CFA', 'CFA Issued', 'Settled', 'Resolved'].includes(rowStatus))
        );

        // 1. Case No. / Complaint Reference ID (with small icon badge matching list reference)
        const docIconSvg = `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>`;
        let caseNumberHtml;
        if (!hasCase && (row.intake_reference || row.complaint_number)) {
            const refLabel = String(row.intake_reference || row.complaint_number);
            caseNumberHtml = `
                <div class="agap-rec-id-wrap" title="${isPaanyaya ? 'Pre-Docketed Paanyaya Reference' : 'Complaint Reference ID'}">
                    <span class="agap-rec-icon ${isPaanyaya ? 'is-amber' : 'is-blue'}">${docIconSvg}</span>
                    <a href="complaint-details.php?id=${id}" class="agap-rec-id-text">${escapeHtml(refLabel)}</a>
                </div>
            `;
        } else if (isPaanyaya) {
            const formatPaanyayaDisplay = (cNum, compId, dt) => {
                if (cNum && String(cNum).startsWith('P-')) return String(cNum);
                if (cNum && String(cNum).startsWith('INT-')) return String(cNum);
                const d = dt ? new Date(dt) : new Date();
                const mm = String(d.getMonth() + 1).padStart(2, '0');
                const ss = String(compId || 1).padStart(2, '0');
                const yy = d.getFullYear() || 2026;
                return `P-${mm}-${ss}-${yy}`;
            };
            const displayCaseNum = formatPaanyayaDisplay(row.case_number || row.complaint_number, id, row.incident_date);
            caseNumberHtml = `
                <div class="agap-rec-id-wrap" title="Paanyaya Pre-Docket Number">
                    <span class="agap-rec-icon is-amber">${docIconSvg}</span>
                    <a href="complaint-details.php?id=${id}" class="agap-rec-id-text">${escapeHtml(displayCaseNum)}</a>
                </div>
            `;
        } else if (hasCase) {
            const formatDocketDisplay = (cNum, compId, dt) => {
                if (cNum && !String(cNum).startsWith('CMP-') && !String(cNum).startsWith('P-') && !String(cNum).startsWith('INT-')) return String(cNum);
                const d = dt ? new Date(dt) : new Date();
                const mm = String(d.getMonth() + 1).padStart(2, '0');
                const ss = String(compId || 1).padStart(2, '0');
                const yy = d.getFullYear() || 2026;
                return `${mm}-${ss}-${yy}`;
            };
            const displayCaseNum = formatDocketDisplay(row.case_number || row.complaint_number, id, row.incident_date);
            caseNumberHtml = `
                <div class="agap-rec-id-wrap" title="Docket / Case Number">
                    <span class="agap-rec-icon">${docIconSvg}</span>
                    <a href="complaint-details.php?id=${id}" class="agap-rec-id-text">${escapeHtml(displayCaseNum)}</a>
                </div>
            `;
        } else {
            const fallbackRef = `INT-${new Date().getFullYear()}-${String(id).padStart(6, '0')}`;
            caseNumberHtml = `
                <div class="agap-rec-id-wrap" title="Complaint Reference ID">
                    <span class="agap-rec-icon is-blue">${docIconSvg}</span>
                    <a href="complaint-details.php?id=${id}" class="agap-rec-id-text">${escapeHtml(fallbackRef)}</a>
                </div>
            `;
        }

        // 2. Complaint (Title of complaint / short description)
        const complaintTitle = row.complaint_title ? String(row.complaint_title).trim() : '';
        const rawSource = String(row.complaint_source || row.intake_source || 'Walk-in').trim().toLowerCase();
        const sourceLabel = rawSource === 'online' ? 'Online' : 'Walk-in';
        const sourceBadgeClass = sourceLabel === 'Online' ? 'is-blue' : 'is-emerald';
        let docBadgeHtml = '';
        if (row.document_status === 'Scan Uploaded') {
            docBadgeHtml = `<span class="agap-pill-badge is-slate" style="padding:1px 7px; font-size:0.7rem;" title="KP Form 7 handwritten scan uploaded">Scan Uploaded</span>`;
        } else if (row.document_status === 'Updated Scan Uploaded') {
            docBadgeHtml = `<span class="agap-pill-badge is-amber" style="padding:1px 7px; font-size:0.7rem;" title="Updated KP Form 7 scan uploaded">Updated Scan</span>`;
        }
        const queueLabels = {
            BPSO_VALIDATION: 'BPSO Desk Validation',
            LISO_SCREENING: 'LISO Jurisdiction Screening',
            LUPON_PAANYAYA_PREP: 'Paanyaya Preparation',
            VAWC_REFERRAL_DESK: 'Barangay VAWC Desk',
            BCPC_REFERRAL_DESK: 'Barangay BCPC Desk',
            PNP_PROSECUTOR_REFERRAL: 'PNP / Prosecutor Referral',
            MARIKINA_SETTLEMENT_REFERRAL: 'Marikina Settlement Office',
            CENO_REFERRAL: 'Marikina CENO Endorsement',
            TMO_REFERRAL: 'Marikina TMO Endorsement',
            REVIEW_EXCEPTION_QUEUE: 'Manual Review Queue',
            FORMAL_MEDIATION: 'Formal Mediation'
        };
        const rawQueue = String(row.assigned_queue || '').trim();
        const agencyName = String(row.liso_endorsement_agency || '').trim();
        const rowLifecycle = String(row.lifecycle_status || row.status || '').trim();
        const isPostIntakeStage = Boolean(
            hasCase
            || ['Docketed', 'Mediation', 'Conciliation', 'Arbitration', 'Settled', 'Arbitration Award', 'CFA Issued', 'Closed', 'Dismissed', 'Referred', 'Archived', 'Rejected', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Resolved at Paanyaya / Closed'].includes(rowLifecycle)
        );
        const queueDisplay = agencyName !== ''
            ? agencyName
            : (queueLabels[rawQueue] || rawQueue);
        const queueBadgeHtml = (rawQueue && (!isPostIntakeStage || agencyName !== ''))
            ? `<span class="agap-pill-badge ${rawQueue === 'REVIEW_EXCEPTION_QUEUE' ? 'is-amber' : 'is-slate'}" style="padding:1px 7px; font-size:0.7rem;" title="Assigned receiving queue">${escapeHtml(queueDisplay)}</span>`
            : '';

        const complaintHtml = `
            <div class="cell-complaint-meta">
                <a href="complaint-details.php?id=${id}" class="complaint-title-link" title="${escapeHtml(complaintTitle || 'Untitled Complaint')}">
                    ${escapeHtml(complaintTitle || 'Untitled Complaint')}
                </a>
                <div class="complaint-sub-meta">
                    <span class="badge-case-type ${caseTypeClass}">${escapeHtml(caseType)}</span>
                    <span class="agap-pill-badge ${sourceBadgeClass}" style="padding:1px 7px; font-size:0.7rem;">${escapeHtml(sourceLabel)}</span>
                    ${queueBadgeHtml}
                    ${docBadgeHtml}
                </div>
            </div>
        `;

        // 3. Parties
        let partiesHtml = '<span class="badge-case-none">No parties linked</span>';
        if (row.parties) {
            const partyEntries = String(row.parties).split(' | ');
            const renderedParties = partyEntries.slice(0, 3).map(entry => {
                const parts = entry.split(': ');
                const role = (parts[0] || 'Party').trim();
                const name = (parts[1] || '').trim();
                const isComplainant = role.toLowerCase().includes('complainant');
                const isRespondent = role.toLowerCase().includes('respondent');
                const pillClass = isComplainant ? 'party-pill-complainant' : (isRespondent ? 'party-pill-respondent' : 'party-pill-witness');
                const roleTag = isComplainant ? 'C' : (isRespondent ? 'R' : 'W');
                return `<span class="party-pill-row ${pillClass}" title="${escapeHtml(role)}: ${escapeHtml(name)}"><span class="party-role-tag">${roleTag}</span> ${escapeHtml(name)}</span>`;
            }).join('');

            const extraCount = partyEntries.length > 3 ? `<span style="font-size: 0.76rem; color: #64748b;">+${partyEntries.length - 3} more</span>` : '';
            const repeatFlag = Number(row.repeat_party_count || 0) > 1
                ? `<span class="repeat-alert-badge" title="Resident profile appeared in multiple cases">Repeat (${Number(row.repeat_party_count)})</span>`
                : '';

            partiesHtml = `<div class="parties-stack">${renderedParties}${extraCount}${repeatFlag}</div>`;
        }

        // 4. Granular lifecycle status badges
        let labelsToRender = [];
        if (Array.isArray(row.status_labels) && row.status_labels.length > 0) {
            labelsToRender = row.status_labels;
        } else {
            const isCfaRow = row.lifecycle_status === 'CFA'
                || row.status === 'CFA Issued'
                || row.case_status === 'CFA Issued';
            const isDismissedRow = ['Dismissed', 'DISMISSED_BARRED', 'Rejected'].includes(row.case_status)
                || ['Dismissed', 'DISMISSED_BARRED', 'Rejected'].includes(row.status)
                || ['Dismissed', 'DISMISSED_BARRED', 'Rejected'].includes(row.complaint_status);
            const isRepudiatedRow = !isCfaRow && (row.case_status === 'Repudiated' || row.status === 'Repudiated');
            const isSettledOrClosed = !isCfaRow && !isDismissedRow && !isRepudiatedRow && (
                row.status === 'Settled'
                || row.case_status === 'Settled'
                || row.complaint_status === 'Settled'
                || row.status === 'Resolved at Paanyaya / Closed'
                || row.lifecycle_status === 'Resolution / Closed'
            );

            if (isDismissedRow) {
                const isBarred = row.case_status === 'DISMISSED_BARRED' || row.status === 'DISMISSED_BARRED';
                labelsToRender = [isBarred ? 'Dismissed (Barred)' : 'Dismissed'];
            } else if (isCfaRow) {
                labelsToRender = ['CFA'];
            } else if (isRepudiatedRow) {
                labelsToRender = ['Repudiated'];
            } else if (isSettledOrClosed) {
                if (row.case_status === 'Arbitration Award') {
                    labelsToRender = ['Arbitration Award'];
                } else if (row.case_status === 'Arbitration' || row.status === 'Arbitration') {
                    labelsToRender = ['Arbitration'];
                } else if (!row.case_id || isPaanyaya) {
                    labelsToRender = ['1st Paanyaya', 'Amicable Settlement'];
                } else {
                    labelsToRender = ['Amicable Settlement'];
                }
            } else if (isPaanyaya) {
                labelsToRender = [row.current_stage || ((Number(row.paanyaya_attempt || 1) >= 2 || rowStatus.includes('2nd')) ? '2nd Paanyaya' : '1st Paanyaya')];
            } else if (!hasCase && (row.bpso_status === 'Pending BPSO Review' || row.bpso_status === 'Needs Clarification')) {
                labelsToRender = [row.bpso_status === 'Needs Clarification' ? 'BPSO Clarification' : 'Pending BPSO Review'];
            } else if (!hasCase && row.lifecycle_status === 'Verification') {
                labelsToRender = [row.current_stage || rowStatus || 'Under Review'];
            } else if (row.lifecycle_status && row.lifecycle_status !== 'Resolution / Closed') {
                labelsToRender = [row.current_stage || row.lifecycle_status];
            } else {
                labelsToRender = [hasCase ? '1st Mediation' : (rowStatus || 'Under Review')];
            }
        }

        const badgesHtml = labelsToRender.map(lbl => {
            const badgeClass = String(lbl)
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-|-$/g, '');
            return `<span class="lifecycle-badge badge-lifecycle-${badgeClass}">${escapeHtml(lbl)}</span>`;
        }).join('');

        const timer = row.mediation_timer;
        const showTimerBadge = Boolean(
            timer &&
            timer.badge_label &&
            String(row.case_status || '') === 'Mediation' &&
            row.lifecycle_status !== 'Resolution / Closed'
        );
        const timerText = showTimerBadge
            ? (typeof timer.days_remaining === 'number' && !timer.is_lapsed
                ? `${timer.badge_label} (${timer.days_remaining}d left)`
                : String(timer.badge_label))
            : '';
        const timerHtml = showTimerBadge
            ? `<div class="lifecycle-timer-row"><span class="badge-timer ${escapeHtml(timer.badge_class || 'badge-status-default')}" title="15-Day Mediation Period Tracker">${escapeHtml(timerText)}</span></div>`
            : '';

        const statusHtml = `
            <div class="lifecycle-group">
                ${badgesHtml}
                ${timerHtml}
            </div>
        `;

        // 5. Actions
        const isDisposedOrClosed = Boolean(
            (row.final_disposition && row.final_disposition !== 'Pending') ||
            ['Settled', 'Dismissed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Archived', 'CFA Issued', 'Arbitration Award', 'Resolved at Paanyaya / Closed'].includes(row.case_status) ||
            ['Settled', 'Dismissed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Archived', 'Rejected', 'CFA Issued', 'Arbitration Award', 'Resolved at Paanyaya / Closed'].includes(row.status) ||
            ['Settled', 'Dismissed', 'DISMISSED_BARRED', 'RESPONDENT_DEFAULT', 'Archived', 'Rejected', 'CFA Issued', 'Arbitration Award', 'Resolved at Paanyaya / Closed'].includes(row.complaint_status) ||
            row.lifecycle_status === 'Resolution / Closed' ||
            row.lifecycle_status === 'CFA'
        );
        const isArchived = row.status === 'Archived' || row.case_status === 'Archived' || row.complaint_status === 'Archived';

        const currentRoleId = Number(document.querySelector('meta[name="agap-role-id"]')?.content || 0);
        const currentRoleName = String(document.querySelector('meta[name="agap-role-name"]')?.content || '').trim();
        const canMutateComplaints = ([1, 2].includes(currentRoleId) || ['Super Administrator', 'Administrator', 'Lupon Clerk'].includes(currentRoleName)) && currentRoleName !== 'BPSO';

        const editBtnHtml = (canMutateComplaints && !isDisposedOrClosed)
            ? `<button type="button" class="agap-btn-act is-primary-soft" onclick="window.location.href='complaint-edit.php?id=${id}'" title="Edit complaint">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"></path><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"></path></svg>
                    Edit
                </button>`
            : '';

        const archiveBtnHtml = (canMutateComplaints && !isArchived)
            ? `<button type="button" class="agap-btn-act is-danger-soft" onclick="archiveComplaint(${id})" title="Archive complaint">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="21 8 21 21 3 21 3 8"></polyline><rect x="1" y="3" width="22" height="5"></rect><line x1="10" y1="12" x2="14" y2="12"></line></svg>
                </button>`
            : '';

        const actionsHtml = Number.isInteger(id) && id > 0
            ? `<div class="agap-row-actions">
                <button type="button" class="agap-btn-act" onclick="window.location.href='complaint-details.php?id=${id}'" title="View full details">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                    View
                </button>
                ${editBtnHtml}
                ${archiveBtnHtml}
               </div>`
            : '';

        return `
            <tr>
                <td>${caseNumberHtml}</td>
                <td>${complaintHtml}</td>
                <td>${partiesHtml}</td>
                <td>${statusHtml}</td>
                <td style="text-align: right;">${actionsHtml}</td>
            </tr>
        `;
    }

    function escapeHtml(value) {
        const node = document.createElement('div');
        node.textContent = value ?? '';
        return node.innerHTML;
    }

    function applyUrlParamsToForm() {
        const params = new URLSearchParams(window.location.search);
        const initialQuery = params.get('q') || '';
        let initialStatus = params.get('status') ?? params.get('tab') ?? '';
        const shouldFocusPaanyaya = initialStatus === 'Paanyaya' || initialStatus === 'Pre-Docketed (Paanyaya)';
        const isLisoScreeningParam = ['Under Review', 'Needs Information', 'Submitted', 'Filed'].includes(initialStatus);
        if (shouldFocusPaanyaya || isLisoScreeningParam) {
            initialStatus = '';
        }
        if (searchInput) {
            searchInput.value = initialQuery;
            if (clearInputBtn) clearInputBtn.style.display = initialQuery ? 'block' : 'none';
        }
        if (statusSelect) {
            statusSelect.value = initialStatus;
        }
        syncNavTabsWithStatus(initialStatus);
        if (shouldFocusPaanyaya) {
            window.setTimeout(() => {
                document.getElementById('paanyayaSegregatedSection')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }, 150);
        }
    }

    function initSegregatedPaanyayaSection() {
        const body = document.getElementById('paanyayaSegBody');
        const tabsWrap = document.getElementById('paanyayaSegTabs');
        const searchBox = document.getElementById('paanyayaSegSearch');
        if (!body) return;

        let allItems = [];
        let activeStatusFilter = '';

        const normalizeStatusGroup = (row) => {
            const raw = String(row.current_workflow_status || row.status || 'Scheduled').trim();
            if (['Resolved', 'Completed', 'Settled', 'Done'].includes(raw)) return 'Resolved';
            if (['Escalated', 'Cancelled', 'Dismissed', 'Failed', 'Unresolved'].includes(raw)) return 'Escalated';
            return 'Scheduled';
        };

        const renderSegregatedRows = () => {
            const query = (searchBox?.value || '').trim().toLowerCase();
            const countAll = allItems.length;
            const countSched = allItems.filter(r => normalizeStatusGroup(r) === 'Scheduled').length;
            const countSettled = allItems.filter(r => normalizeStatusGroup(r) === 'Resolved').length;
            const countEsc = allItems.filter(r => normalizeStatusGroup(r) === 'Escalated').length;

            const setText = (id, v) => {
                const el = document.getElementById(id);
                if (el) el.textContent = String(v);
            };
            setText('paanyayaSegCountAll', countAll);
            setText('paanyayaSegCountScheduled', countSched);
            setText('paanyayaSegCountSettled', countSettled);
            setText('paanyayaSegCountEscalated', countEsc);

            const filtered = allItems.filter((row) => {
                const group = normalizeStatusGroup(row);
                if (activeStatusFilter && group !== activeStatusFilter) return false;
                if (query) {
                    const blob = [
                        row.complaint_number,
                        row.kp_number,
                        row.complaint_title,
                        row.complainant_name,
                        row.invitee_name,
                        row.salaysay,
                        row.status
                    ].map(v => String(v || '')).join(' ').toLowerCase();
                    if (!blob.includes(query)) return false;
                }
                return true;
            });

            if (filtered.length === 0) {
                body.innerHTML = `
                    <tr>
                        <td colspan="6" class="table-empty-wrap">
                            <div class="empty-state-title">No LISO-approved Paanyaya records</div>
                            <div class="empty-state-desc">Only complaints endorsed by BPSO and approved by LISO (Eligible) appear in Paanyaya.</div>
                        </td>
                    </tr>
                `;
                return;
            }

            body.innerHTML = filtered.slice(0, 25).map((row) => {
                const cid = Number(row.complaint_id || row.escalated_to_complaint_id || 0);
                const ref = row.complaint_number || row.kp_number || (cid > 0 ? `INT-${cid}` : `P-${row.paanyaya_id || 0}`);
                const title = row.complaint_title || row.salaysay || 'Informal Paanyaya Invitation';
                const comp = row.complainant_name || 'Complainant';
                const resp = row.invitee_name || 'Invitee';
                const attempt = Number(row.attempt_number || 1);
                const sched = row.scheduled_date
                    ? `${row.scheduled_date}${row.scheduled_time ? ' · ' + String(row.scheduled_time).slice(0, 5) : ''}`
                    : 'Needs schedule setup';
                const statusLabel = row.status || 'Scheduled';
                const group = normalizeStatusGroup(row);
                const badgeClass = group === 'Resolved' ? 'badge-lifecycle-amicable-settlement'
                    : (group === 'Escalated' ? 'badge-lifecycle-dismissed' : 'badge-lifecycle-1st-paanyaya');
                const href = cid > 0 ? `complaint-details.php?id=${cid}#paanyaya-preparation` : '../paanyaya/index.php';

                return `
                    <tr>
                        <td>
                            <a href="${href}" class="agap-rec-id-text">${escapeHtml(ref)}</a>
                        </td>
                        <td>
                            <div class="cell-complaint-meta">
                                <a href="${href}" class="complaint-title-link">${escapeHtml(title)}</a>
                            </div>
                        </td>
                        <td>
                            <div class="parties-stack">
                                <span class="party-pill-row party-pill-complainant"><span class="party-role-tag">C</span> ${escapeHtml(comp)}</span>
                                <span class="party-pill-row party-pill-respondent"><span class="party-role-tag">R</span> ${escapeHtml(resp)}</span>
                            </div>
                        </td>
                        <td>
                            <div style="font-size:0.82rem; font-weight:600; color:#0f172a;">Attempt ${attempt}</div>
                            <div style="font-size:0.76rem; color:#64748b;">${escapeHtml(sched)}</div>
                        </td>
                        <td>
                            <span class="lifecycle-badge ${badgeClass}">${escapeHtml(statusLabel)}</span>
                        </td>
                        <td style="text-align: right;">
                            <div class="agap-row-actions">
                                <a href="${href}" class="agap-btn-act" style="text-decoration:none;">
                                    View
                                </a>
                            </div>
                        </td>
                    </tr>
                `;
            }).join('');
        };

        const fetchSegregatedPaanyaya = () => {
            fetch('../../../backend/api/paanyaya/list.php', { headers: { Accept: 'application/json' } })
                .then(res => res.json())
                .then(payload => {
                    const rows = Array.isArray(payload?.data) ? payload.data : [];
                    const seenKeys = new Set();
                    allItems = rows.filter((row) => {
                        const cid = Number(row.complaint_id || row.escalated_to_complaint_id || 0);
                        const pid = Number(row.paanyaya_id || 0);
                        const key = cid > 0 ? `c:${cid}:${Number(row.attempt_number || 1)}` : `p:${pid}`;
                        if (seenKeys.has(key)) return false;
                        seenKeys.add(key);
                        return true;
                    });
                    renderSegregatedRows();
                })
                .catch(() => {
                    body.innerHTML = '<tr><td colspan="6" class="table-empty-wrap">Unable to load LISO-approved Paanyaya records.</td></tr>';
                });
        };

        if (tabsWrap) {
            tabsWrap.querySelectorAll('[data-paanyaya-status]').forEach((btn) => {
                btn.addEventListener('click', () => {
                    tabsWrap.querySelectorAll('[data-paanyaya-status]').forEach(b => b.classList.remove('active'));
                    btn.classList.add('active');
                    activeStatusFilter = btn.getAttribute('data-paanyaya-status') || '';
                    renderSegregatedRows();
                });
            });
        }
        if (searchBox) {
            searchBox.addEventListener('input', () => renderSegregatedRows());
        }

        fetchSegregatedPaanyaya();
        window.addEventListener('agap:data-changed', fetchSegregatedPaanyaya);
    }

    // Prefill search & active tab from URL query (?status=...&q=...) and load initial dataset
    applyUrlParamsToForm();
    initSegregatedPaanyayaSection();
    if (complaintView) {
        form.requestSubmit();
        window.addEventListener('popstate', () => {
            applyUrlParamsToForm();
            form.requestSubmit();
        });
    }
});


// AGAP_UNIFIED_SYNC_SEARCH
window.addEventListener('agap:data-changed', (event) => {
    const changed = event.detail?.modules || [];
    if (!changed.some((name) => ['complaints', 'cases', 'assignments', 'pangkat', 'hearings', 'deadlines', 'history'].includes(name))) {
        return;
    }
    const form = document.getElementById('recordsSearchForm');
    if (form && !form.dataset.syncRefreshing) {
        form.dataset.syncRefreshing = '1';
        form.requestSubmit();
        window.setTimeout(() => delete form.dataset.syncRefreshing, 750);
    }
});
