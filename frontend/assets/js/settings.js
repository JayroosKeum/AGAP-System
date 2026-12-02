/**
 * AGAP System — Settings Module Frontend Controller
 */

document.addEventListener('DOMContentLoaded', () => {
    const csrfToken = document.querySelector('meta[name="agap-csrf-token"]')?.getAttribute('content')
        || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || '';
    let formDirty = false;
    let leafletMiniMap = null;
    let mapMarker = null;

    // Toast helper
    window.showToast = function(message, type = 'success') {
        let toastContainer = document.getElementById('settingsToastContainer');
        if (!toastContainer) {
            toastContainer = document.createElement('div');
            toastContainer.id = 'settingsToastContainer';
            toastContainer.style.cssText = 'position:fixed; top:20px; right:20px; z-index:99999; display:flex; flex-direction:column; gap:10px; pointer-events:none;';
            document.body.appendChild(toastContainer);
        }

        const toast = document.createElement('div');
        const bg = (type === 'success') ? '#15803d' : (type === 'error' ? '#b91c1c' : '#2563eb');
        toast.style.cssText = `background:${bg}; color:#ffffff; padding:12px 18px; border-radius:8px; font-size:0.88rem; font-weight:600; box-shadow:0 4px 12px rgba(0,0,0,0.15); display:flex; align-items:center; gap:8px; animation:fadeIn 0.2s ease; pointer-events:none;`;
        toast.innerHTML = `<span>${type === 'success' ? '✓' : (type === 'error' ? '⚠️' : 'ℹ️')}</span><span>${escapeHtml(message)}</span>`;
        toastContainer.appendChild(toast);

        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transition = 'opacity 0.3s ease';
            setTimeout(() => toast.remove(), 300);
        }, 4000);
    };

    function escapeHtml(str) {
        const d = document.createElement('div');
        d.textContent = str ?? '';
        return d.innerHTML;
    }

    // 1. Tab Switching
    const navButtons = document.querySelectorAll('.settings-nav-btn');
    const tabPanes = document.querySelectorAll('.settings-tab-pane');

    window.switchSettingsTab = function(tabId) {
        navButtons.forEach(btn => {
            btn.classList.toggle('active', btn.dataset.tab === tabId);
        });

        tabPanes.forEach(pane => {
            const isActive = pane.id === tabId;
            pane.classList.toggle('active', isActive);
            if (isActive && tabId === 'tab-categories') {
                setTimeout(initLeafletMiniMap, 150);
            }
            if (isActive && tabId === 'tab-duty-groups' && typeof window.loadDutyGroups === 'function') {
                window.loadDutyGroups();
            }
            if (isActive && tabId === 'tab-offline' && typeof window.loadOfflineSyncAdminPanel === 'function') {
                window.loadOfflineSyncAdminPanel();
            }
        });

        // Update URL hash without scroll jump
        history.replaceState(null, '', '#' + tabId.replace('tab-', ''));
    };

    navButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            switchSettingsTab(btn.dataset.tab);
        });
    });

    // Handle initial query param or hash in URL
    const urlParams = new URLSearchParams(window.location.search);
    const queryTab = urlParams.get('tab');
    let targetTabName = queryTab || window.location.hash.replace('#', '');
    if (targetTabName === 'ai' || targetTabName === 'gemini') {
        targetTabName = 'external';
    }
    if (targetTabName) {
        const fullTabId = targetTabName.startsWith('tab-') ? targetTabName : 'tab-' + targetTabName;
        if (document.getElementById(fullTabId)) {
            switchSettingsTab(fullTabId);
        }
    }
    window.addEventListener('hashchange', () => {
        const hashTab = window.location.hash.replace('#', '');
        if (!hashTab) return;
        const fullTabId = hashTab.startsWith('tab-') ? hashTab : 'tab-' + hashTab;
        if (document.getElementById(fullTabId)) {
            switchSettingsTab(fullTabId);
        }
    });

    const focusTarget = urlParams.get('focus');
    if (focusTarget || targetTabName === 'external') {
        const targetInput = document.getElementById(focusTarget === 'gemini_api_key' ? 'inputGeminiApiKey' : (focusTarget || 'inputGeminiApiKey'));
        if (targetInput) {
            setTimeout(() => {
                targetInput.focus();
                targetInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                targetInput.style.outline = '3px solid #f59e0b';
                targetInput.style.boxShadow = '0 0 12px rgba(245, 158, 11, 0.4)';
                setTimeout(() => {
                    targetInput.style.outline = '';
                    targetInput.style.boxShadow = '';
                }, 3500);
            }, 300);
        }
    }

    // 2. Form Dirty Tracking & Floating Save Bar
    const floatingBar = document.getElementById('settingsFloatingBar');
    const settingsForm = document.getElementById('settingsMainForm');

    function markDirty() {
        if (!formDirty) {
            formDirty = true;
            if (floatingBar) floatingBar.classList.add('visible');
        }
    }

    if (settingsForm) {
        const handleDirtyEvent = (e) => {
            const target = e?.target;
            if (target && (target.hasAttribute?.('data-no-dirty') || target.closest?.('#tab-duty-groups'))) {
                return;
            }
            markDirty();
        };
        settingsForm.addEventListener('input', handleDirtyEvent);
        settingsForm.addEventListener('change', handleDirtyEvent);
    }

    window.resetSettingsForm = function() {
        if (confirm('Are you sure you want to discard unsaved changes?')) {
            window.location.reload();
        }
    };

    // 3. Save Settings Handler
    window.saveAllSettings = async function() {
        const saveBtn = document.getElementById('btnSaveSettings');
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.innerHTML = 'Saving...';
        }

        if (window.AgapFieldValidator && !window.AgapFieldValidator.validateForm(settingsForm)) {
            if (saveBtn) { saveBtn.disabled = false; saveBtn.innerHTML = 'Save Settings'; }
            return;
        }
        const formData = new FormData(settingsForm);
        const payload = {};

        // Extract regular inputs
        for (const [key, value] of formData.entries()) {
            payload[key] = value;
        }

        // Toggles / checkboxes not in form data if unchecked (excluding array checkboxes)
        const toggles = settingsForm.querySelectorAll('input[type="checkbox"]:not([name$="[]"])');
        toggles.forEach(t => {
            if (t.name) {
                payload[t.name] = t.checked ? '1' : '0';
            }
        });

        // Collect multi-select array checkboxes only when rendered in DOM
        const medDayInputs = settingsForm.querySelectorAll('input[name="mediation_days[]"]');
        if (medDayInputs.length > 0) {
            const medDays = [];
            settingsForm.querySelectorAll('input[name="mediation_days[]"]:checked').forEach(cb => {
                medDays.push(cb.value);
            });
            payload['mediation_days'] = medDays;
            payload['mediation_day_of_week'] = medDays.join(',');
        }

        // Holidays JSON only when holidays section is rendered
        if (document.getElementById('holidaysTableTbody')) {
            payload['configured_holidays'] = JSON.stringify(window.currentHolidaysList || []);
        }

        // Purok & Blocks JSON when Barangay Purok & Blocks panel is rendered
        if (document.getElementById('purokBlocksList')) {
            payload['barangay_puroks'] = JSON.stringify(collectPuroksPayload());
        }

        try {
            const res = await fetch('../../../backend/api/settings/index.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify(payload)
            });

            const data = await res.json();
            if (data.success) {
                formDirty = false;
                if (floatingBar) floatingBar.classList.remove('visible');
                showToast(data.message || 'Settings saved successfully!', 'success');
            } else {
                showToast(data.message || 'Failed to save settings.', 'error');
            }
        } catch (err) {
            showToast('Network error while saving settings: ' + err.message, 'error');
        } finally {
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.innerHTML = '💾 Save All Changes';
            }
        }
    };

    // 4. Seal Uploaders
    window.handleSealUpload = async function(type, fileInput) {
        const file = fileInput.files[0];
        if (!file) return;

        const formData = new FormData();
        formData.append('type', type);
        formData.append('seal_file', file);
        formData.append('csrf_token', csrfToken);

        const previewEl = document.getElementById(type + 'SealPreview');
        const statusEl = document.getElementById(type + 'SealStatus');
        if (statusEl) statusEl.textContent = 'Uploading...';

        try {
            const res = await fetch('../../../backend/api/settings/upload-seal.php', {
                method: 'POST',
                headers: {
                    'X-CSRF-Token': csrfToken
                },
                body: formData
            });

            const data = await res.json();
            if (data.success) {
                if (previewEl) previewEl.src = data.path + '?v=' + Date.now();
                if (statusEl) statusEl.textContent = 'Uploaded successfully!';
                showToast(data.message, 'success');
            } else {
                if (statusEl) statusEl.textContent = 'Upload failed';
                showToast(data.message, 'error');
            }
        } catch (err) {
            if (statusEl) statusEl.textContent = 'Error';
            showToast('Failed to upload seal: ' + err.message, 'error');
        }
    };

    window.resetSeal = async function(type) {
        if (!confirm(`Reset ${type === 'city' ? 'Marikina City' : 'Barangay Tumana'} seal back to default?`)) {
            return;
        }
        const formData = new FormData();
        formData.append('type', type);
        formData.append('action', 'reset');
        formData.append('csrf_token', csrfToken);
        const previewEl = document.getElementById(type + 'SealPreview');
        const statusEl = document.getElementById(type + 'SealStatus');
        if (statusEl) statusEl.textContent = 'Resetting...';
        try {
            const res = await fetch('../../../backend/api/settings/upload-seal.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrfToken },
                body: formData
            });
            const data = await res.json();
            if (data.success) {
                if (previewEl && data.path) previewEl.src = data.path + '?v=' + Date.now();
                if (statusEl) statusEl.textContent = 'Reset to default.';
                showToast(data.message || 'Seal reset to default.', 'success');
            } else {
                if (statusEl) statusEl.textContent = 'Reset failed';
                showToast(data.message || 'Unable to reset seal.', 'error');
            }
        } catch (err) {
            if (statusEl) statusEl.textContent = 'Error';
            showToast('Failed to reset seal: ' + err.message, 'error');
        }
    };

    // 5. Leaflet Mini Map Picker
    function initLeafletMiniMap() {
        const mapContainer = document.getElementById('settingsMiniMap');
        if (!mapContainer || leafletMiniMap) return;

        const latInput = document.getElementById('inputMapLat');
        const lngInput = document.getElementById('inputMapLng');
        const zoomInput = document.getElementById('inputMapZoom');

        const lat = parseFloat(latInput?.value) || 14.6644;
        const lng = parseFloat(lngInput?.value) || 121.0967;
        const zoom = parseInt(zoomInput?.value) || 15;

        if (typeof L === 'undefined') return;

        leafletMiniMap = L.map('settingsMiniMap').setView([lat, lng], zoom);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            attribution: '&copy; OpenStreetMap contributors'
        }).addTo(leafletMiniMap);

        mapMarker = L.marker([lat, lng], { draggable: true }).addTo(leafletMiniMap);
        mapMarker.bindPopup('<b>Barangay Tumana Default Pin</b><br>Drag to update default center.').openPopup();

        mapMarker.on('dragend', function (e) {
            const position = mapMarker.getLatLng();
            if (latInput) latInput.value = position.lat.toFixed(6);
            if (lngInput) lngInput.value = position.lng.toFixed(6);
            markDirty();
        });

        leafletMiniMap.on('zoomend', function () {
            if (zoomInput) zoomInput.value = leafletMiniMap.getZoom();
            markDirty();
        });
    }

    // 6. Test Gemini AI Connection
    window.testGeminiApiConnection = async function() {
        const btn = document.getElementById('btnTestGemini');
        const chip = document.getElementById('geminiTestResultChip');
        const apiKeyInput = document.getElementById('inputGeminiApiKey');

        if (btn) btn.disabled = true;
        if (chip) {
            chip.style.display = 'inline-flex';
            chip.style.background = '#f1f5f9';
            chip.style.color = '#475569';
            chip.innerHTML = '⏳ Testing connection to Google Gemini API...';
        }

        try {
            const res = await fetch('../../../backend/api/settings/test-ai.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ gemini_api_key: apiKeyInput?.value || '' })
            });

            const data = await res.json();
            if (data.success) {
                if (chip) {
                    chip.style.background = '#dcfce7';
                    chip.style.color = '#15803d';
                    chip.innerHTML = `✓ <strong>Online</strong> (${data.latency_ms} ms) &bull; ${escapeHtml(data.response_sample)}`;
                }
                showToast(data.message, 'success');
            } else {
                if (chip) {
                    chip.style.background = '#fee2e2';
                    chip.style.color = '#b91c1c';
                    chip.innerHTML = `⚠️ <strong>Failed:</strong> ${escapeHtml(data.message)}`;
                }
                showToast(data.message, 'error');
            }
        } catch (err) {
            if (chip) {
                chip.style.background = '#fee2e2';
                chip.style.color = '#b91c1c';
                chip.innerHTML = '⚠️ Network connection failed';
            }
            showToast('Connection error: ' + err.message, 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    // 8. Categories CRUD Modals & Handlers
    window.openCategoryModal = function(catData = null) {
        document.getElementById('catModalId').value = catData ? (catData.category_id || '') : '';
        document.getElementById('catModalName').value = catData ? (catData.category_name || '') : '';
        document.getElementById('catModalTagalog').value = catData ? (catData.tagalog_name || '') : '';
        document.getElementById('catModalLtia').value = catData ? (catData.ltia_code || '') : '';
        document.getElementById('catModalDesc').value = catData ? (catData.description || '') : '';
        document.getElementById('catModalActive').checked = catData ? (Number(catData.is_active) === 1) : true;
        document.getElementById('catModalTitle').textContent = catData ? 'Edit Dispute Category' : 'Add New Dispute Category';
        document.getElementById('modalCategoryForm')?.classList.add('open');
    };

    window.closeCategoryModal = function() {
        document.getElementById('modalCategoryForm')?.classList.remove('open');
    };

    window.submitCategoryForm = async function() {
        const id = document.getElementById('catModalId')?.value;
        const name = document.getElementById('catModalName')?.value;
        const tagalog = document.getElementById('catModalTagalog')?.value;
        const ltia = document.getElementById('catModalLtia')?.value;
        const desc = document.getElementById('catModalDesc')?.value;
        const active = document.getElementById('catModalActive')?.checked ? 1 : 0;
        if (name && name.trim().length > 150) {
            alert('Category name must be 150 characters or fewer.');
            return;
        }
        if (ltia && ltia.trim().length > 50) {
            alert('LTIA code must be 50 characters or fewer.');
            return;
        }
        if (desc && desc.length > 1000) {
            alert('Description must be 1,000 characters or fewer.');
            return;
        }

        if (!name.trim()) {
            alert('Category name is required.');
            return;
        }

        try {
            const res = await fetch('../../../backend/api/settings/categories.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    category_id: id,
                    category_name: name,
                    tagalog_name: tagalog,
                    ltia_code: ltia,
                    description: desc,
                    is_active: active
                })
            });

            const data = await res.json();
            if (data.success) {
                showToast(data.message, 'success');
                closeCategoryModal();
                reloadCategoriesTable();
            } else {
                showToast(data.message, 'error');
            }
        } catch (err) {
            showToast('Error saving category: ' + err.message, 'error');
        }
    };

    window.deleteCategory = async function(catId, catName) {
        if (!confirm(`Are you sure you want to delete or deactivate category "${catName}"?`)) return;

        try {
            const res = await fetch('../../../backend/api/settings/categories.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({ action: 'delete', category_id: catId })
            });

            const data = await res.json();
            if (data.success) {
                showToast(data.message, 'success');
                reloadCategoriesTable();
            } else {
                showToast(data.message, 'error');
            }
        } catch (err) {
            showToast('Error deleting category: ' + err.message, 'error');
        }
    };

    async function reloadCategoriesTable() {
        try {
            const res = await fetch('../../../backend/api/settings/categories.php');
            const data = await res.json();
            if (data.success && data.categories) {
                const tbody = document.getElementById('categoriesTableTbody');
                if (!tbody) return;
                tbody.innerHTML = data.categories.map(c => `
                    <tr>
                        <td style="font-weight:700; color:#64748b;">#${c.category_id}</td>
                        <td><strong>${escapeHtml(c.category_name)}</strong></td>
                        <td style="color:#047857;">${escapeHtml(c.tagalog_name || '—')}</td>
                        <td><span class="badge-ltia">${escapeHtml(c.ltia_code || 'N/A')}</span></td>
                        <td><span class="${Number(c.is_active) === 1 ? 'badge-active' : 'badge-inactive'}">${Number(c.is_active) === 1 ? 'Active' : 'Inactive'}</span></td>
                        <td>${c.complaint_count || 0}</td>
                        <td style="text-align:right;">
                            <button type="button" class="btn-secondary btn-sm" onclick='openCategoryModal(${JSON.stringify(c)})'>✏️ Edit</button>
                            <button type="button" class="btn-danger btn-sm" onclick='deleteCategory(${c.category_id}, "${escapeHtml(c.category_name)}")'>🗑️</button>
                        </td>
                    </tr>
                `).join('');
            }
        } catch (_) {}
    }

    // 9. Holiday Manager Handlers
    window.openAddHolidayModal = function() {
        document.getElementById('holidayDate').value = new Date().toISOString().split('T')[0];
        document.getElementById('holidayName').value = '';
        document.getElementById('holidayType').value = 'Regular Holiday';
        document.getElementById('modalHolidayForm')?.classList.add('open');
    };

    window.closeHolidayModal = function() {
        document.getElementById('modalHolidayForm')?.classList.remove('open');
    };

    window.submitHolidayForm = function() {
        const date = document.getElementById('holidayDate')?.value;
        const name = document.getElementById('holidayName')?.value;
        const type = document.getElementById('holidayType')?.value;

        if (!date || !name.trim()) {
            alert('Date and holiday name are required.');
            return;
        }

        window.currentHolidaysList = window.currentHolidaysList || [];
        window.currentHolidaysList.push({ date, name: name.trim(), type });
        renderHolidaysTable();
        closeHolidayModal();
        markDirty();
        showToast('Holiday added to schedule queue.', 'info');
    };

    window.removeHoliday = function(index) {
        if (!confirm('Remove this holiday from the schedule exclusion list?')) return;
        window.currentHolidaysList.splice(index, 1);
        renderHolidaysTable();
        markDirty();
    };

    function renderHolidaysTable() {
        const tbody = document.getElementById('holidaysTableTbody');
        if (!tbody) return;
        const list = window.currentHolidaysList || [];
        if (list.length === 0) {
            tbody.innerHTML = '<tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:20px;">No holidays configured.</td></tr>';
            return;
        }
        tbody.innerHTML = list.map((h, idx) => `
            <tr>
                <td style="font-family:monospace; font-weight:700;">${escapeHtml(h.date)}</td>
                <td><strong>${escapeHtml(h.name)}</strong></td>
                <td><span class="badge-ltia">${escapeHtml(h.type || 'Holiday')}</span></td>
                <td style="text-align:right;">
                    <button type="button" class="btn-danger btn-sm" onclick="removeHoliday(${idx})">&times; Remove</button>
                </td>
            </tr>
        `).join('');
    }

    window.renderHolidaysTable = renderHolidaysTable;

    // 10. Personal Profile & Password Update Handlers
    window.savePersonalProfile = async function() {
        const btn = document.getElementById('btnSaveProfile');
        if (btn) btn.disabled = true;

        const fn = document.getElementById('profileFirstName')?.value || '';
        const mn = document.getElementById('profileMiddleName')?.value || '';
        const ln = document.getElementById('profileLastName')?.value || '';
        const email = document.getElementById('profileEmail')?.value || '';
        const contact = document.getElementById('profileContact')?.value || '';
        const audio = document.getElementById('profileAudioToggle')?.checked ? 1 : 0;
        const inbox = document.getElementById('profileInboxToggle')?.checked ? 1 : 0;
        const lang = document.getElementById('profileLangSelect')?.value || 'fil';

        try {
            const res = await fetch('../../../backend/api/settings/profile.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    first_name: fn,
                    middle_name: mn,
                    last_name: ln,
                    email: email,
                    contact_no: contact,
                    notification_audio: audio,
                    notification_inbox: inbox,
                    preferred_language: lang
                })
            });

            const kpLang = document.getElementById('kpFormLangSelect')?.value || 'fil';
            if (typeof window.setKpFormLanguage === 'function') window.setKpFormLanguage(kpLang);
            if (typeof window.setAppLanguage === 'function') window.setAppLanguage(lang === 'fil' ? 'tl' : 'en');

            const data = await res.json();
            if (data.success) {
                showToast(data.message, 'success');
            } else {
                showToast(data.message, 'error');
            }
        } catch (err) {
            showToast('Failed to update profile: ' + err.message, 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    window.savePersonalPassword = async function() {
        const cur = document.getElementById('passCurrent')?.value || '';
        const newP = document.getElementById('passNew')?.value || '';
        const conf = document.getElementById('passConfirm')?.value || '';

        if (!cur || !newP || !conf) {
            showToast('Please fill in all password fields.', 'error');
            return;
        }

        if (newP !== conf) {
            showToast('New password and confirm password do not match.', 'error');
            return;
        }

        if (newP.length < 12 || !/[a-z]/.test(newP) || !/[A-Z]/.test(newP) || !/\d/.test(newP)) {
            showToast('Use at least 12 characters with uppercase, lowercase, and a number.', 'error');
            return;
        }

        const btn = document.getElementById('btnSavePassword');
        if (btn) btn.disabled = true;

        try {
            const res = await fetch('../../../backend/api/settings/change-password.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    current_password: cur,
                    new_password: newP,
                    confirm_password: conf
                })
            });

            const data = await res.json();
            if (data.success) {
                showToast(data.message, 'success');
                document.getElementById('passCurrent').value = '';
                document.getElementById('passNew').value = '';
                document.getElementById('passConfirm').value = '';
            } else {
                showToast(data.message, 'error');
            }
        } catch (err) {
            showToast('Failed to update password: ' + err.message, 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    // =========================================================================
    // MONDAY–FRIDAY WEEKLY LUPON DUTY SCHEDULE MANAGEMENT
    // =========================================================================
    const WEEKDAYS_MON_FRI = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
    let weeklyDutyRoster = { weekdays: WEEKDAYS_MON_FRI, members: [], assignments: [], by_day: {} };

    function formatTime12h(hhmm) {
        if (!hhmm || !hhmm.includes(':')) return hhmm || '8:00 AM';
        const [hRaw, mRaw] = hhmm.split(':');
        let h = parseInt(hRaw, 10);
        const m = mRaw || '00';
        const ampm = h >= 12 ? 'PM' : 'AM';
        h = h % 12 || 12;
        return `${h}:${m} ${ampm}`;
    }

    function populateMemberDropdown() {
        const sel = document.getElementById('dutyAssignMemberId');
        if (!sel) return;
        const prev = sel.value;
        const members = weeklyDutyRoster.members || [];
        if (members.length === 0) {
            sel.innerHTML = '<option value="">No active Lupon Members found</option>';
            return;
        }
        let opts = '<option value="">-- Select Lupon Member --</option>';
        members.forEach((m) => {
            const days = Array.isArray(m.assigned_days) && m.assigned_days.length > 0
                ? ` (${m.assigned_days.map((d) => d.slice(0, 3)).join(', ')})`
                : '';
            opts += `<option value="${Number(m.member_id)}">${escapeHtml(m.full_name || `${m.last_name}, ${m.first_name}`)}${escapeHtml(days)}</option>`;
        });
        sel.innerHTML = opts;
        if (prev) sel.value = prev;
    }

    function renderWeeklyDutyBoard() {
        const board = document.getElementById('weeklyDutyScheduleBoard');
        const totalBadge = document.getElementById('weeklyDutyTotalBadge');
        if (!board) return;

        const assignments = weeklyDutyRoster.assignments || [];
        if (totalBadge) {
            totalBadge.textContent = `${assignments.length} assignment${assignments.length === 1 ? '' : 's'} (Mon–Fri)`;
        }

        const dayStyles = {
            Monday: { accent: '#0284c7', bg: '#f0f9ff', border: '#bae6fd', tag: 'Conciliation / Duty' },
            Tuesday: { accent: '#b45309', bg: '#fffbeb', border: '#fde68a', tag: 'Mediation Day' },
            Wednesday: { accent: '#15803d', bg: '#f0fdf4', border: '#bbf7d0', tag: 'Conciliation / Duty' },
            Thursday: { accent: '#6d28d9', bg: '#f5f3ff', border: '#ddd6fe', tag: 'Conciliation / Duty' },
            Friday: { accent: '#047857', bg: '#ecfdf5', border: '#a7f3d0', tag: 'Conciliation / Duty' }
        };

        board.innerHTML = WEEKDAYS_MON_FRI.map((day) => {
            const st = dayStyles[day] || dayStyles.Monday;
            const dayItems = (weeklyDutyRoster.by_day && weeklyDutyRoster.by_day[day]) ? weeklyDutyRoster.by_day[day] : [];
            const rowsHtml = dayItems.length === 0
                ? `<div style="padding: 18px 12px; text-align: center; color: #94a3b8; font-size: 0.8rem; border: 1.5px dashed #cbd5e1; border-radius: 8px; background: #ffffff;">No Lupon member assigned</div>`
                : dayItems.map((item) => `
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; padding: 10px 12px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px;">
                        <div style="min-width: 0;">
                            <div style="font-weight: 700; color: #0f172a; font-size: 0.86rem; word-break: break-word;">${escapeHtml(item.full_name)}</div>
                            <div style="font-size: 0.76rem; color: #475569; margin-top: 2px;">${escapeHtml(formatTime12h(item.start_time))} – ${escapeHtml(formatTime12h(item.end_time))}</div>
                            ${item.notes ? `<div style="font-size: 0.74rem; color: #64748b; margin-top: 2px; word-break: break-word;">${escapeHtml(item.notes)}</div>` : ''}
                        </div>
                        <button type="button"
                                class="btn-danger btn-sm"
                                style="padding: 3px 8px; font-size: 0.74rem; flex-shrink: 0;"
                                title="Remove ${escapeHtml(item.full_name)} from ${escapeHtml(day)}"
                                onclick="removeLuponDutyMember(${Number(item.id)}, '${escapeHtml(item.full_name).replace(/'/g, "\\'")}', '${escapeHtml(day)}')">
                            Remove
                        </button>
                    </div>
                `).join('');

            return `
                <section style="background: ${st.bg}; border: 1px solid ${st.border}; border-radius: 10px; padding: 14px; display: flex; flex-direction: column; gap: 10px;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 8px;">
                        <div>
                            <div style="font-weight: 800; font-size: 0.96rem; color: ${st.accent};">${escapeHtml(day)}</div>
                            <div style="font-size: 0.72rem; font-weight: 600; color: #64748b;">${escapeHtml(st.tag)} · ${dayItems.length} assigned</div>
                        </div>
                        <button type="button" class="btn-secondary btn-sm" style="padding: 3px 9px; font-size: 0.74rem;" onclick="focusAssignDay('${escapeHtml(day)}')">+ Add</button>
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 8px;">
                        ${rowsHtml}
                    </div>
                </section>
            `;
        }).join('');
    }

    window.focusAssignDay = function(day) {
        const daySel = document.getElementById('dutyAssignDay');
        const memSel = document.getElementById('dutyAssignMemberId');
        if (daySel && WEEKDAYS_MON_FRI.includes(day)) {
            daySel.value = day;
        }
        memSel?.focus();
    };

    window.loadDutyGroups = async function() {
        const board = document.getElementById('weeklyDutyScheduleBoard');
        if (!board) return;
        try {
            const res = await fetch('../../../backend/api/assignments/lupon-duty-schedules.php');
            const json = await res.json();
            if (!res.ok || !json.success) {
                throw new Error(json.message || 'Unable to load duty schedule.');
            }
            weeklyDutyRoster = json.data || weeklyDutyRoster;
            populateMemberDropdown();
            renderWeeklyDutyBoard();
        } catch (e) {
            board.innerHTML = `<div style="grid-column: 1 / -1; text-align: center; color: #dc2626; padding: 20px;">Failed to load Lupon duty schedule: ${escapeHtml(e.message)}</div>`;
        }
    };

    window.assignLuponDutyMember = async function() {
        const memberId = Number(document.getElementById('dutyAssignMemberId')?.value || 0);
        const dutyDay = document.getElementById('dutyAssignDay')?.value || '';
        const startTime = document.getElementById('dutyAssignStart')?.value || '08:00';
        const endTime = document.getElementById('dutyAssignEnd')?.value || '17:00';
        const notes = document.getElementById('dutyAssignNotes')?.value?.trim() || '';

        if (!memberId) {
            showToast('Select an existing Lupon Member first.', 'error');
            document.getElementById('dutyAssignMemberId')?.focus();
            return;
        }
        if (!WEEKDAYS_MON_FRI.includes(dutyDay)) {
            showToast('Select a weekday from Monday to Friday.', 'error');
            return;
        }

        const btn = document.getElementById('btnAssignLuponDay');
        if (btn) btn.disabled = true;

        try {
            const res = await fetch('../../../backend/api/assignments/lupon-duty-schedules.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    action: 'assign',
                    user_id: memberId,
                    duty_day: dutyDay,
                    start_time: startTime,
                    end_time: endTime,
                    notes: notes
                })
            });
            const json = await res.json();
            if (!res.ok || !json.success) {
                throw new Error(json.message || 'Unable to assign Lupon Member.');
            }
            weeklyDutyRoster = json.data || weeklyDutyRoster;
            populateMemberDropdown();
            renderWeeklyDutyBoard();
            const notesInput = document.getElementById('dutyAssignNotes');
            if (notesInput) notesInput.value = '';
            showToast(json.message || 'Lupon duty assignment saved.', 'success');
        } catch (e) {
            showToast(e.message || 'Failed to save duty assignment.', 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    window.removeLuponDutyMember = async function(scheduleId, memberName, dutyDay) {
        if (!confirm(`Remove ${memberName} from ${dutyDay} duty?`)) {
            return;
        }
        try {
            const res = await fetch('../../../backend/api/assignments/lupon-duty-schedules.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    action: 'remove',
                    id: scheduleId
                })
            });
            const json = await res.json();
            if (!res.ok || !json.success) {
                throw new Error(json.message || 'Unable to remove duty assignment.');
            }
            weeklyDutyRoster = json.data || weeklyDutyRoster;
            populateMemberDropdown();
            renderWeeklyDutyBoard();
            showToast(json.message || 'Duty assignment removed.', 'success');
        } catch (e) {
            showToast(e.message || 'Failed to remove duty assignment.', 'error');
        }
    };

    // If initial tab is duty-groups
    if (targetTabName === 'duty-groups' || targetTabName === 'tab-duty-groups') {
        loadDutyGroups();
    }

    // Initialize Holidays Table on initial load
    renderHolidaysTable();

    // 7. Barangay Purok & Blocks Management (Barangay Secretary)
    function collectPuroksPayload() {
        const listEl = document.getElementById('purokBlocksList');
        if (!listEl) return [];
        const items = [];
        listEl.querySelectorAll('.purok-block-row').forEach((row) => {
            const name = (row.querySelector('.purok-name-input')?.value || '').trim();
            const blocks = (row.querySelector('.purok-blocks-input')?.value || '').trim();
            if (name !== '') {
                items.push({ name, blocks });
            }
        });
        return items;
    }

    window.savePurokBlocksNow = async function(successMsg = 'Purok & blocks saved.') {
        const listEl = document.getElementById('purokBlocksList');
        if (!listEl) return;
        const btn = document.getElementById('btnSavePuroks');
        if (btn) btn.disabled = true;
        try {
            const res = await fetch('../../../backend/api/settings/index.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify({
                    barangay_puroks: JSON.stringify(collectPuroksPayload())
                })
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Failed to save Purok & blocks.');
            }
            formDirty = false;
            if (floatingBar) floatingBar.classList.remove('visible');
            showToast(successMsg, 'success');
        } catch (err) {
            showToast(err.message || 'Failed to save Purok & blocks.', 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    window.addPurokBlockRow = async function() {
        const listEl = document.getElementById('purokBlocksList');
        const nameInput = document.getElementById('newPurokName');
        const blocksInput = document.getElementById('newPurokBlocks');
        if (!listEl || !nameInput) return;

        const name = nameInput.value.trim();
        const blocks = (blocksInput?.value || '').trim();
        if (!name) {
            showToast('Enter a Purok name before adding.', 'error');
            nameInput.focus();
            return;
        }

        const row = document.createElement('div');
        row.className = 'purok-block-row';
        row.style.cssText = 'display:grid; grid-template-columns: minmax(140px, 0.36fr) minmax(220px, 1fr) auto; gap:10px; align-items:center; background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:10px 12px;';
        row.innerHTML = `
            <input type="text" class="form-control purok-name-input" value="${escapeHtml(name)}" placeholder="Purok name" aria-label="Purok name">
            <input type="text" class="form-control purok-blocks-input" value="${escapeHtml(blocks)}" placeholder="Blocks / streets" aria-label="Blocks or streets">
            <button type="button" class="btn-danger btn-sm" onclick="removePurokBlockRow(this)">Remove</button>
        `;
        listEl.appendChild(row);
        nameInput.value = '';
        if (blocksInput) blocksInput.value = '';

        await window.savePurokBlocksNow(`Added "${name}" and saved changes.`);
    };

    window.removePurokBlockRow = async function(btn) {
        const row = btn?.closest('.purok-block-row');
        if (!row) return;
        const name = (row.querySelector('.purok-name-input')?.value || 'this entry').trim();
        row.remove();
        await window.savePurokBlocksNow(`Removed "${name}" and saved changes.`);
    };

    window.saveOfflineSyncPolicy = async function() {
        const btn = document.getElementById('btnSaveOfflinePolicy');
        const enabledEl = document.getElementById('settingOfflineSyncEnabled');
        const retentionEl = document.getElementById('settingOfflineRetentionHours');
        const clearLogoutEl = document.getElementById('settingOfflineClearLogout');
        if (btn) btn.disabled = true;
        try {
            const payload = {
                offline_sync_enabled: enabledEl && enabledEl.checked ? '1' : '0',
                offline_queue_retention_hours: String(Math.max(24, Math.min(720, parseInt(retentionEl?.value || '168', 10) || 168))),
                offline_clear_cache_on_logout: clearLogoutEl && clearLogoutEl.checked ? '1' : '0'
            };
            const res = await fetch('../../../backend/api/settings/index.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken
                },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Failed to save offline sync settings.');
            }
            await window.agapOfflineSync?.refreshPolicy?.();
            showToast('Offline & Cloud Sync policy saved.', 'success');
        } catch (err) {
            showToast(err.message || 'Failed to save offline sync settings.', 'error');
        } finally {
            if (btn) btn.disabled = false;
        }
    };

    window.loadOfflineSyncAdminPanel = async function() {
        const tbody = document.getElementById('offlineSyncAuditBody');
        const filter = document.getElementById('offlineSyncAuditFilter')?.value || 'all';
        const localCountEl = document.getElementById('adminDevicePendingCount');
        if (localCountEl && window.agapOfflineSync?.getOutboxItems) {
            const localItems = await window.agapOfflineSync.getOutboxItems();
            const pendingCount = localItems.filter((x) => x.status === 'pending').length;
            localCountEl.textContent = String(pendingCount);
        }
        if (!tbody) return;
        tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:18px; color:#64748b;">Loading cloud sync telemetry...</td></tr>';
        try {
            const res = await fetch(`../../../backend/api/sync/offline.php?action=status&filter=${encodeURIComponent(filter)}&limit=50&_t=${Date.now()}`, {
                cache: 'no-store'
            });
            const data = await res.json();
            if (!res.ok || !data.success) {
                throw new Error(data.message || 'Unable to load offline sync audit log.');
            }
            const sum = data.summary || {};
            const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
            setTxt('offlineAuditSynced24h', String(sum.synced_24h ?? 0));
            setTxt('offlineAuditFailed24h', String(sum.failed_24h ?? 0));
            const avgSec = Number(sum.avg_delay_sec || 0);
            setTxt('offlineAuditAvgDelay', avgSec >= 60 ? `${Math.round(avgSec / 60)}m` : `${avgSec}s`);

            const events = Array.isArray(data.events) ? data.events : [];
            if (events.length === 0) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:20px; color:#64748b;">No offline-replayed submissions logged yet.</td></tr>';
                return;
            }
            tbody.innerHTML = events.map((ev) => {
                const delaySec = Number(ev.delay_seconds || 0);
                const delayLabel = delaySec >= 3600
                    ? `${(delaySec / 3600).toFixed(1)}h`
                    : (delaySec >= 60 ? `${Math.round(delaySec / 60)}m` : `${delaySec}s`);
                const badgeBg = ev.status === 'failed' ? '#fee2e2; color:#991b1b' : '#dcfce7; color:#166534';
                return `
                    <tr>
                        <td style="font-size:0.78rem; color:#475569;">${escapeHtml(ev.synced_at || '—')}</td>
                        <td><strong>${escapeHtml(ev.actor_name || 'User')}</strong><br><small style="color:#64748b;">${escapeHtml(ev.role_name || '')}</small></td>
                        <td><span style="font-weight:700; color:#0f766e;">${escapeHtml(ev.module || 'Offline')}</span></td>
                        <td style="font-size:0.82rem;">${escapeHtml(ev.summary || '')}${ev.error_message ? `<div style="color:#b91c1c; font-size:0.75rem; margin-top:2px;">${escapeHtml(ev.error_message)}</div>` : ''}</td>
                        <td style="font-size:0.8rem; font-weight:700;">+${escapeHtml(delayLabel)}</td>
                        <td><span style="display:inline-block; padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700; background:${badgeBg};">${escapeHtml((ev.status || 'synced').toUpperCase())}</span></td>
                    </tr>
                `;
            }).join('');
        } catch (err) {
            tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:18px; color:#b91c1c;">${escapeHtml(err.message || 'Failed to load offline sync log.')}</td></tr>`;
        }
    };

    if (document.getElementById('tab-offline')?.classList.contains('active')) {
        window.loadOfflineSyncAdminPanel();
    }
    window.addEventListener('agap:offline-synced', () => {
        if (document.getElementById('tab-offline')) {
            window.loadOfflineSyncAdminPanel();
        }
    });
});
