let users = [];
let staffRoles = [];
let currentUserId = 0;
let cachedResidents = [];
let currentResidentFilter = 'all';
let currentStaffCardFilter = 'all';
let activePopoverTrigger = null;
const LUPON_WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];
let luponDutyByUserId = new Map();

const AVATAR_PALETTES = [
    { bg: '#e0e7ff', fg: '#3730a3' },
    { bg: '#dcfce7', fg: '#166534' },
    { bg: '#fef3c7', fg: '#92400e' },
    { bg: '#fae8ff', fg: '#86198f' },
    { bg: '#e0f2fe', fg: '#075985' },
    { bg: '#ffe4e6', fg: '#9f1239' },
];

const esc = (value) => {
    const node = document.createElement('div');
    node.textContent = value ?? '';
    return node.innerHTML;
};

const pctText = (part, total) => {
    if (!total || total <= 0) return '0%';
    const pct = Math.round((part / total) * 100);
    return `${pct}%`;
};

function renderAvatar(fullName) {
    const clean = String(fullName || '').trim();
    const parts = clean ? clean.split(/\s+/) : ['U'];
    const initials = parts.length >= 2
        ? (parts[0][0] + parts[parts.length - 1][0]).toUpperCase()
        : clean.slice(0, 2).toUpperCase() || 'U';
    let hash = 0;
    for (let i = 0; i < clean.length; i += 1) {
        hash = ((hash << 5) - hash) + clean.charCodeAt(i);
        hash |= 0;
    }
    const palette = AVATAR_PALETTES[Math.abs(hash) % AVATAR_PALETTES.length];
    return `<span class="user-avatar-circle" style="background:${palette.bg}; color:${palette.fg};" aria-hidden="true">${esc(initials)}</span>`;
}

const showMessage = (message, success = false) => {
    if (window.agapNotify && message) {
        window.agapNotify(message, success ? 'success' : 'error', 'User Management');
    }
    const node = document.getElementById('userMessage');
    if (node) {
        node.textContent = '';
        node.className = '';
        node.style.display = 'none';
    }
};

const getCsrfToken = () => window.agapCsrfToken
    || document.querySelector('meta[name="agap-csrf-token"]')?.content
    || '';

const request = async (url, options = {}) => {
    const method = String(options.method || 'GET').toUpperCase();
    const requestOptions = { ...options };
    if (method !== 'GET' && method !== 'HEAD') {
        const headers = new Headers(options.headers || {});
        const csrfToken = getCsrfToken();
        if (csrfToken && !headers.has('X-CSRF-Token')) {
            headers.set('X-CSRF-Token', csrfToken);
        }
        requestOptions.headers = headers;
    }

    const response = await fetch(url, requestOptions);
    const rawText = await response.text();
    let data = null;
    try {
        data = rawText ? JSON.parse(rawText) : null;
    } catch (parseErr) {
        console.error(`[Users API] Non-JSON response from ${url} (HTTP ${response.status}):`, rawText.slice(0, 300));
    }
    if (!data || typeof data !== 'object') {
        throw new Error(`Invalid server response (HTTP ${response.status}).`);
    }
    if (!response.ok || data.success === false) throw new Error(data.message || `Request failed (HTTP ${response.status}).`);
    return data;
};

function getModuleConfig() {
    const root = document.getElementById('usersModuleRoot');
    return {
        isAdmin: root?.getAttribute('data-is-admin') === '1',
        initialTab: root?.getAttribute('data-initial-tab') || 'residents',
    };
}

function closeRowActionPopover() {
    const popover = document.getElementById('rowActionPopover');
    if (popover) {
        popover.hidden = true;
        popover.innerHTML = '';
    }
    if (activePopoverTrigger) {
        activePopoverTrigger.setAttribute('aria-expanded', 'false');
        activePopoverTrigger = null;
    }
}

function openRowActionPopover(triggerBtn, items) {
    const popover = document.getElementById('rowActionPopover');
    if (!popover || !Array.isArray(items) || items.length === 0) return;

    if (activePopoverTrigger === triggerBtn && !popover.hidden) {
        closeRowActionPopover();
        return;
    }

    closeRowActionPopover();
    activePopoverTrigger = triggerBtn;
    triggerBtn.setAttribute('aria-expanded', 'true');

    popover.innerHTML = items.map((item) => {
        if (item.divider) {
            return '<div class="row-action-divider" role="separator"></div>';
        }
        const cls = item.danger ? 'row-action-item is-danger' : (item.accent ? 'row-action-item is-accent' : 'row-action-item');
        const disabledAttr = item.disabled ? ` disabled title="${esc(item.title || '')}"` : '';
        return `<button type="button" class="${cls}" role="menuitem" data-popover-action="${esc(item.action)}" data-popover-id="${Number(item.id)}" data-popover-arg="${esc(item.arg ?? '')}"${disabledAttr}>${esc(item.label)}</button>`;
    }).join('');

    popover.hidden = false;
    const rect = triggerBtn.getBoundingClientRect();
    const popRect = popover.getBoundingClientRect();
    const margin = 10;

    let left = rect.right - popRect.width;
    if (left < margin) left = margin;
    if (left + popRect.width > window.innerWidth - margin) {
        left = window.innerWidth - popRect.width - margin;
    }

    let top = rect.bottom + 6;
    if (top + popRect.height > window.innerHeight - margin) {
        top = Math.max(margin, rect.top - popRect.height - 6);
    }

    popover.style.left = `${Math.round(left)}px`;
    popover.style.top = `${Math.round(top)}px`;
}

function switchModuleTab(tabName) {
    closeRowActionPopover();
    const { isAdmin } = getModuleConfig();
    const activeTab = isAdmin && tabName === 'staff' ? 'staff' : 'residents';

    document.querySelectorAll('[data-module-tab]').forEach((btn) => {
        const match = btn.getAttribute('data-module-tab') === activeTab;
        btn.classList.toggle('active', match);
        btn.setAttribute('aria-selected', match ? 'true' : 'false');
    });

    const staffPanel = document.getElementById('staffPanel');
    const residentsPanel = document.getElementById('residentsPanel');
    const addBtn = document.getElementById('btnAddStaffUser');

    if (staffPanel) staffPanel.hidden = activeTab !== 'staff';
    if (residentsPanel) residentsPanel.hidden = activeTab !== 'residents';
    if (addBtn) addBtn.hidden = activeTab !== 'staff';

    if (isAdmin && window.history?.replaceState) {
        const url = new URL(window.location.href);
        if (activeTab === 'residents') {
            url.searchParams.set('tab', 'residents');
        } else {
            url.searchParams.delete('tab');
        }
        window.history.replaceState({}, '', url.toString());
    }
}

function setResidentFilter(filterVal) {
    currentResidentFilter = filterVal || 'all';
    const sel = document.getElementById('rvFilterSelect');
    if (sel && sel.value !== currentResidentFilter) {
        sel.value = currentResidentFilter;
    }
    document.querySelectorAll('[data-rv-card-filter]').forEach((card) => {
        card.classList.toggle('is-active-filter', card.getAttribute('data-rv-card-filter') === currentResidentFilter);
    });
    renderResidentTable();
}

document.addEventListener('DOMContentLoaded', () => {
    const { isAdmin, initialTab } = getModuleConfig();

    document.querySelectorAll('[data-module-tab]').forEach((btn) => {
        btn.addEventListener('click', () => {
            switchModuleTab(btn.getAttribute('data-module-tab') || 'staff');
        });
    });

    document.getElementById('rvFilterSelect')?.addEventListener('change', (e) => {
        setResidentFilter(e.target.value);
    });

    document.querySelectorAll('[data-rv-card-filter]').forEach((card) => {
        const activate = () => setResidentFilter(card.getAttribute('data-rv-card-filter') || 'all');
        card.addEventListener('click', activate);
        card.addEventListener('keydown', (e) => {
            if (e.key === 'Enter' || e.key === ' ') {
                e.preventDefault();
                activate();
            }
        });
    });

    document.getElementById('rvSearchInput')?.addEventListener('input', renderResidentTable);

    if (isAdmin) {
        loadUsers();
        const form = document.getElementById('userForm');
        if (form) {
            form.addEventListener('submit', saveUser);
            form.addEventListener('input', clearFieldValidationMessage);
            form.addEventListener('change', clearFieldValidationMessage);
        }
        document.getElementById('staffSearchInput')?.addEventListener('input', renderStaffTable);
        document.getElementById('staffRoleFilter')?.addEventListener('change', () => {
            currentStaffCardFilter = 'custom';
            syncStaffCardHighlight();
            renderStaffTable();
        });
        document.getElementById('staffStatusFilter')?.addEventListener('change', () => {
            currentStaffCardFilter = 'custom';
            syncStaffCardHighlight();
            renderStaffTable();
        });
        document.querySelectorAll('[data-staff-card-filter]').forEach((card) => {
            const activate = () => setStaffCardFilter(card.getAttribute('data-staff-card-filter') || 'all');
            card.addEventListener('click', activate);
            card.addEventListener('keydown', (e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    activate();
                }
            });
        });
        syncStaffCardHighlight();
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('duty') === 'reschedule' || urlParams.get('focus') === 'duty') {
            const banner = document.getElementById('dutyRescheduleBanner');
            if (banner) banner.hidden = false;
            currentStaffCardFilter = 'member';
            syncStaffCardHighlight();
        }
    }

    switchModuleTab(initialTab);
    setResidentFilter('all');
    loadResidents();
});

window.addEventListener('scroll', closeRowActionPopover, true);
window.addEventListener('resize', closeRowActionPopover);
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeRowActionPopover();
});

document.addEventListener('click', async (event) => {
    const staffKebab = event.target.closest('[data-staff-menu]');
    if (staffKebab) {
        event.stopPropagation();
        const uid = Number(staffKebab.getAttribute('data-staff-menu'));
        const user = users.find((u) => Number(u.user_id) === uid);
        if (!user) return;
        const isSelf = currentUserId > 0 && uid === currentUserId;
        const isPending = Number(user.pending_verification || 0) === 1;
        const isActive = (user.status || 'Active') === 'Active';
        const menuItems = [
            { action: 'edit-staff', id: uid, label: 'Edit User' },
        ];
        if (isPending) {
            menuItems.push({ action: 'resend-staff', id: uid, label: 'Resend Verification Email' });
        } else if (isActive) {
            menuItems.push({ action: 'status-staff', id: uid, arg: 'Inactive', label: 'Disable Account', disabled: isSelf, title: isSelf ? 'You cannot disable your own account.' : '' });
        } else {
            menuItems.push({ action: 'status-staff', id: uid, arg: 'Active', label: 'Enable Account', accent: true });
        }
        menuItems.push({ divider: true });
        menuItems.push({ action: 'delete-staff', id: uid, label: 'Delete Account', danger: true, disabled: isSelf, title: isSelf ? 'You cannot delete your own account.' : '' });
        openRowActionPopover(staffKebab, menuItems);
        return;
    }

    const resKebab = event.target.closest('[data-resident-menu]');
    if (resKebab) {
        event.stopPropagation();
        const uid = Number(resKebab.getAttribute('data-resident-menu'));
        const item = cachedResidents.find((r) => Number(r.user_id) === uid);
        if (!item) return;
        const { isAdmin } = getModuleConfig();
        const isVerified = Number(item.residency_verified) === 1;
        const canVerify = Boolean(item.profile_complete);
        const isLoginActive = (item.status || 'Active') === 'Active';

        const menuItems = [];
        if (isVerified) {
            menuItems.push({ action: 'rv-review', id: uid, label: 'Edit Address / Review Verification' });
            menuItems.push({ action: 'rv-toggle', id: uid, arg: '0', label: 'Revert Verification to Unverified' });
        } else {
            menuItems.push({
                action: 'rv-review',
                id: uid,
                label: 'Review & Verify Resident',
                accent: true,
            });
            if (canVerify) {
                menuItems.push({
                    action: 'rv-toggle',
                    id: uid,
                    arg: '1',
                    label: 'Quick Verify (Profile Complete)',
                });
            }
        }
        if (isAdmin) {
            menuItems.push({ divider: true });
            menuItems.push(isLoginActive
                ? { action: 'resident-login-status', id: uid, arg: 'Inactive', label: 'Disable Portal Login', danger: true }
                : { action: 'resident-login-status', id: uid, arg: 'Active', label: 'Enable Portal Login', accent: true });
        }
        openRowActionPopover(resKebab, menuItems);
        return;
    }

    const popItem = event.target.closest('[data-popover-action]');
    if (popItem && !popItem.disabled) {
        const action = popItem.getAttribute('data-popover-action');
        const uid = Number(popItem.getAttribute('data-popover-id'));
        const arg = popItem.getAttribute('data-popover-arg') || '';
        closeRowActionPopover();

        if (action === 'edit-staff') editUser(uid);
        if (action === 'resend-staff') await resendVerificationEmail(uid);
        if (action === 'status-staff') await toggleUserStatus(uid, arg);
        if (action === 'delete-staff') await deleteUser(uid);
        if (action === 'resident-login-status') await toggleResidentLoginStatus(uid, arg);
        if (action === 'rv-review') openResidentVerifyModal(uid);
        if (action === 'rv-toggle') await toggleResidentVerification(uid, Number(arg));
        return;
    }

    const rvBtn = event.target.closest('[data-rv-toggle]');
    if (rvBtn && !rvBtn.disabled) {
        const userId = Number(rvBtn.getAttribute('data-rv-toggle'));
        const verified = Number(rvBtn.getAttribute('data-rv-target'));
        await toggleResidentVerification(userId, verified, rvBtn);
        return;
    }

    if (!event.target.closest('#rowActionPopover')) {
        closeRowActionPopover();
    }
});

async function toggleResidentVerification(userId, verified, triggerBtn = null, extraPayload = {}) {
    const action = extraPayload.action || (verified === 1 ? 'verify' : 'pending');
    if (!extraPayload.skipConfirm) {
        const actionMsg = verified === 1
            ? 'Verify this resident account using their submitted mobile number and address?'
            : 'Revert this resident account verification status back to Unverified?';
        if (!confirm(actionMsg)) return false;
    }

    let ok = false;
    const runner = window.agapLockAction
        ? (fn) => window.agapLockAction(triggerBtn || `user:rv-toggle:${userId}`, fn, verified === 1 ? 'Verifying...' : 'Updating...')
        : (fn) => fn();
    await runner(async () => {
        if (triggerBtn) triggerBtn.disabled = true;
        try {
            const resp = await fetch('../../../backend/api/users/resident-verification.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-Token': getCsrfToken(),
                },
                body: JSON.stringify({
                    user_id: userId,
                    verified,
                    action,
                    purok: extraPayload.purok || '',
                    address: extraPayload.address || '',
                    notes: extraPayload.notes || '',
                }),
                agapTriggerEl: triggerBtn || undefined,
            });
            const data = await resp.json().catch(() => ({ success: false, message: 'Invalid server response.' }));
            if (!resp.ok || !data.success) {
                window.agapNotify?.(data.message || 'Unable to update verification.', 'error', 'Resident Verification');
                return;
            }
            ok = true;
            window.agapNotify?.(data.message || 'Verification status updated.', 'success', 'Resident Verification');
            await loadResidents();
        } catch (_) {
            window.agapNotify?.('Connection error while updating verification.', 'error', 'Resident Verification');
        } finally {
            if (triggerBtn) triggerBtn.disabled = false;
        }
    });
    return ok;
}

window.closeResidentVerifyModal = function closeResidentVerifyModal() {
    const modal = document.getElementById('residentVerifyModal');
    if (modal) modal.style.display = 'none';
};

function openResidentVerifyModal(userId) {
    const item = cachedResidents.find((r) => Number(r.user_id) === Number(userId));
    const modal = document.getElementById('residentVerifyModal');
    if (!item || !modal) return;

    document.getElementById('rvModalUserId').value = String(item.user_id);
    document.getElementById('rvModalPurok').value = item.purok || '';
    document.getElementById('rvModalAddress').value = item.address || '';
    document.getElementById('rvModalNotes').value = '';
    const isVerified = Number(item.residency_verified) === 1;
    const vStatus = getResidentVerificationStatus(item);
    const statusLabelMap = {
        verified: { label: 'Verified Resident', color: '#15803d' },
        rejected: { label: 'Rejected (Re-submission Requested)', color: '#b91c1c' },
        pending: { label: 'Pending Review', color: '#4338ca' },
        incomplete: { label: 'Incomplete Profile', color: '#b45309' },
    };
    const statusMeta = statusLabelMap[vStatus] || statusLabelMap.pending;
    let rejectionBannerHtml = '';
    if (vStatus === 'rejected') {
        const formattedDate = formatRejectionTimestamp(item.rejected_at);
        const noteText = item.rejection_notes
            ? esc(item.rejection_notes)
            : 'No specific note recorded.';
        rejectionBannerHtml = `
            <div style="margin-top:8px; padding:8px 10px; border:1px solid #fecaca; border-radius:6px; background:#fef2f2; color:#991b1b; font-size:0.82rem; line-height:1.45;">
                <strong>Last Rejected${formattedDate ? ` (${esc(formattedDate)})` : ''}:</strong> ${noteText}
            </div>
        `;
    }
    document.getElementById('rvModalSummary').innerHTML = `
        <div><strong>${esc(item.full_name || item.username)}</strong> <span style="color:#64748b;">(@${esc(item.username)})</span></div>
        <div>Email: ${esc(item.email || '—')} &bull; Mobile: ${esc(item.contact_no || '—')}</div>
        <div>Current Status: <strong style="color:${statusMeta.color};">${statusMeta.label}</strong></div>
        ${rejectionBannerHtml}
    `;
    modal.style.display = 'flex';
}

document.getElementById('rvModalApproveBtn')?.addEventListener('click', async function () {
    const uid = Number(document.getElementById('rvModalUserId')?.value || 0);
    if (!uid) return;
    const purok = (document.getElementById('rvModalPurok')?.value || '').trim();
    const address = (document.getElementById('rvModalAddress')?.value || '').trim();
    const notes = (document.getElementById('rvModalNotes')?.value || '').trim();
    const ok = await toggleResidentVerification(uid, 1, this, { action: 'verify', purok, address, notes, skipConfirm: true });
    if (ok) window.closeResidentVerifyModal();
});

document.getElementById('rvModalRejectBtn')?.addEventListener('click', async function () {
    const uid = Number(document.getElementById('rvModalUserId')?.value || 0);
    if (!uid) return;
    const purok = (document.getElementById('rvModalPurok')?.value || '').trim();
    const address = (document.getElementById('rvModalAddress')?.value || '').trim();
    const notes = (document.getElementById('rvModalNotes')?.value || '').trim();
    const ok = await toggleResidentVerification(uid, 0, this, { action: 'reject', purok, address, notes, skipConfirm: true });
    if (ok) window.closeResidentVerifyModal();
});

function clearFieldValidationMessage(event) {
    if (event.target instanceof HTMLInputElement || event.target instanceof HTMLSelectElement) {
        event.target.setCustomValidity('');
    }
}

function populateStaffRoleControls(roles) {
    if (!Array.isArray(roles) || roles.length === 0) return;

    const modalSelect = document.getElementById('roleId');
    if (modalSelect) {
        const currentVal = modalSelect.value;
        modalSelect.innerHTML = roles
            .map((role) => `<option value="${Number(role.role_id)}">${esc(role.role_name)}</option>`)
            .join('');
        if (currentVal && modalSelect.querySelector(`option[value="${currentVal}"]`)) {
            modalSelect.value = currentVal;
        }
    }

    const filterSelect = document.getElementById('staffRoleFilter');
    if (filterSelect) {
        const currentFilter = filterSelect.value;
        filterSelect.innerHTML = '<option value="">All roles</option>' + roles
            .map((role) => `<option value="${Number(role.role_id)}">${esc(role.role_name)}</option>`)
            .join('');
        if (currentFilter) {
            filterSelect.value = currentFilter;
        }
    }
}

function matchesStaffCardCategory(user, category) {
    const roleName = String(user.role_name || '');
    const isPending = Number(user.pending_verification || 0) === 1;
    const isActive = (user.status || 'Active') === 'Active';

    switch (category) {
        case 'bpso':
            return /\bbpso\b/i.test(roleName);
        case 'secretary':
            return /secretary/i.test(roleName);
        case 'clerk':
            return /lupon\s*clerk/i.test(roleName);
        case 'member':
            return /lupon\s*members?/i.test(roleName);
        case 'server':
            return /summons?\s*server/i.test(roleName);
        case 'disabled':
            return !isActive && !isPending;
        default:
            return true;
    }
}

function syncStaffCardHighlight() {
    document.querySelectorAll('[data-staff-card-filter]').forEach((card) => {
        card.classList.toggle('is-active-filter', card.getAttribute('data-staff-card-filter') === currentStaffCardFilter);
    });
}

function setStaffCardFilter(category) {
    currentStaffCardFilter = category || 'all';
    const roleSelect = document.getElementById('staffRoleFilter');
    const statusSelect = document.getElementById('staffStatusFilter');

    if (category === 'all') {
        if (roleSelect) roleSelect.value = '';
        if (statusSelect) statusSelect.value = '';
    } else if (category === 'disabled') {
        if (roleSelect) roleSelect.value = '';
        if (statusSelect) statusSelect.value = 'Inactive';
    } else {
        if (statusSelect) statusSelect.value = '';
        if (roleSelect) {
            const matchedRole = staffRoles.find((r) => matchesStaffCardCategory({ role_name: r.role_name, status: 'Active' }, category));
            roleSelect.value = matchedRole ? String(matchedRole.role_id) : '';
        }
    }

    syncStaffCardHighlight();
    renderStaffTable();
}

function updateStaffKpis() {
    const total = users.length;
    let active = 0;
    let bpso = 0;
    let clerk = 0;
    let member = 0;
    let server = 0;
    let disabled = 0;

    users.forEach((user) => {
        const isPending = Number(user.pending_verification || 0) === 1;
        const isActive = (user.status || 'Active') === 'Active';
        if (isActive) active += 1;
        if (!isActive && !isPending) disabled += 1;

        if (matchesStaffCardCategory(user, 'bpso')) bpso += 1;
        if (matchesStaffCardCategory(user, 'clerk')) clerk += 1;
        if (matchesStaffCardCategory(user, 'member')) member += 1;
        if (matchesStaffCardCategory(user, 'server')) server += 1;
    });

    const setTxt = (id, val) => {
        const el = document.getElementById(id);
        if (el) el.textContent = String(val);
    };

    setTxt('staffTotalCount', total);
    setTxt('staffActiveTotalPill', `${active} active`);
    setTxt('staffBpsoCount', bpso);
    setTxt('staffBpsoShare', pctText(bpso, total));
    setTxt('staffClerkCount', clerk);
    setTxt('staffClerkShare', pctText(clerk, total));
    setTxt('staffMemberCount', member);
    setTxt('staffMemberShare', pctText(member, total));
    setTxt('staffServerCount', server);
    setTxt('staffServerShare', pctText(server, total));
    setTxt('staffDisabledCount', disabled);
    setTxt('staffDisabledShare', pctText(disabled, total));
}

function renderStaffTable() {
    const tbody = document.getElementById('userTable');
    if (!tbody) return;

    const search = (document.getElementById('staffSearchInput')?.value || '').trim().toLowerCase();
    const roleFilter = document.getElementById('staffRoleFilter')?.value || '';
    const statusFilter = document.getElementById('staffStatusFilter')?.value || '';

    const filtered = users.filter((user) => {
        const isPending = Number(user.pending_verification || 0) === 1;
        const isActive = (user.status || 'Active') === 'Active';

        if (!['all', 'custom'].includes(currentStaffCardFilter) && roleFilter === '' && statusFilter === '') {
            if (!matchesStaffCardCategory(user, currentStaffCardFilter)) return false;
        }
        if (roleFilter !== '' && String(user.role_id) !== roleFilter) return false;
        if (statusFilter === 'Active' && !isActive) return false;
        if (statusFilter === 'pending' && !isPending) return false;
        if (statusFilter === 'Inactive' && (isActive || isPending)) return false;

        if (!search) return true;
        const hay = `${user.first_name || ''} ${user.last_name || ''} ${user.username || ''} ${user.email || ''} ${user.contact_no || ''} ${user.role_name || ''}`.toLowerCase();
        return hay.includes(search);
    }).sort((a, b) => Number(b.user_id || 0) - Number(a.user_id || 0));

    const shownMeta = document.getElementById('staffShownMeta');
    if (shownMeta) {
        shownMeta.textContent = `${filtered.length} of ${users.length} shown`;
    }

    tbody.innerHTML = filtered.map((user) => {
        const uid = Number(user.user_id);
        const fullName = `${user.first_name || ''} ${user.last_name || ''}`.trim() || user.username;
        const isPending = Number(user.pending_verification || 0) === 1;
        const isActive = (user.status || 'Active') === 'Active';
        const statusLabel = isActive ? 'Active' : (isPending ? 'Pending' : 'Disabled');
        const statusClass = isActive ? 'status-active' : (isPending ? 'status-pending' : 'status-disabled');
        const isLuponMember = Number(user.role_id) === 3 || /lupon\s*members?/i.test(String(user.role_name || ''));
        const assignedDays = luponDutyByUserId.get(uid) || [];
        const primaryDutyDay = assignedDays[0] || '';
        const dutyCellHtml = isLuponMember
            ? `<select class="users-duty-day-select" data-duty-user-id="${uid}" data-prev-day="${esc(primaryDutyDay)}" aria-label="LISO Duty Day for ${esc(fullName)}">
                    <option value="">— Unassigned —</option>
                    ${LUPON_WEEKDAYS.map((day) => `<option value="${day}"${primaryDutyDay === day ? ' selected' : ''}>${day}</option>`).join('')}
               </select>`
            : '<span class="cell-muted">—</span>';

        return `
        <tr class="${!isActive && !isPending ? 'row-user-disabled' : ''}">
            <td>
                <div class="user-identity-cell">
                    ${renderAvatar(fullName)}
                    <div class="user-identity-text">
                        <strong>${esc(fullName)}</strong>
                        <span>@${esc(user.username)}</span>
                    </div>
                </div>
            </td>
            <td class="cell-muted">${esc(user.email)}</td>
            <td class="cell-muted">${esc(user.contact_no || '—')}</td>
            <td><span class="role-chip">${esc(user.role_name)}</span></td>
            <td>${dutyCellHtml}</td>
            <td><span class="user-status-badge ${statusClass}">${esc(statusLabel)}</span></td>
            <td class="col-actions">
                <button type="button" class="btn-kebab" data-staff-menu="${uid}" aria-haspopup="menu" aria-expanded="false" aria-label="Actions for ${esc(fullName)}">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.8"></circle><circle cx="12" cy="12" r="1.8"></circle><circle cx="12" cy="19" r="1.8"></circle></svg>
                </button>
            </td>
        </tr>`;
    }).join('') || '<tr><td colspan="7" class="table-state-cell">No staff accounts match the current filter.</td></tr>';
}

function populateLuponDutyMap(rosterData) {
    luponDutyByUserId = new Map();
    const members = Array.isArray(rosterData?.members) ? rosterData.members : [];
    members.forEach((m) => {
        const mid = Number(m.member_id || m.user_id || 0);
        if (mid > 0) {
            luponDutyByUserId.set(mid, Array.isArray(m.assigned_days) ? m.assigned_days : []);
        }
    });
}

window.clearDutyRescheduleFilter = function () {
    const banner = document.getElementById('dutyRescheduleBanner');
    if (banner) banner.hidden = true;
    setStaffCardFilter('all');
};

document.addEventListener('change', async (event) => {
    const sel = event.target.closest('.users-duty-day-select');
    if (!sel) return;
    const uid = Number(sel.getAttribute('data-duty-user-id') || 0);
    const prevDay = sel.getAttribute('data-prev-day') || '';
    const nextDay = sel.value || '';
    if (uid <= 0 || nextDay === prevDay) return;

    const csrfToken = window.agapCsrfToken || document.querySelector('meta[name="agap-csrf-token"]')?.content || '';
    sel.disabled = true;
    try {
        if (prevDay) {
            await request('../../../backend/api/assignments/lupon-duty-schedules.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    ...(csrfToken ? { 'X-CSRF-Token': csrfToken } : {}),
                },
                body: JSON.stringify({ action: 'remove', user_id: uid, duty_day: prevDay }),
            });
        }
        let res = null;
        if (nextDay) {
            res = await request('../../../backend/api/assignments/lupon-duty-schedules.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    ...(csrfToken ? { 'X-CSRF-Token': csrfToken } : {}),
                },
                body: JSON.stringify({ action: 'assign', user_id: uid, duty_day: nextDay }),
            });
        }
        if (res?.data) {
            populateLuponDutyMap(res.data);
        } else {
            const dutyRes = await request('../../../backend/api/assignments/lupon-duty-schedules.php');
            populateLuponDutyMap(dutyRes?.data);
        }
        sel.setAttribute('data-prev-day', nextDay);
        showMessage(
            nextDay ? `LISO Duty Day updated to ${nextDay}.` : 'LISO Duty Day assignment removed.',
            true
        );
    } catch (err) {
        sel.value = prevDay;
        showMessage(err.message || 'Unable to update LISO Duty Day.', false);
    } finally {
        sel.disabled = false;
    }
});

async function loadUsers() {
    const tbody = document.getElementById('userTable');
    if (!tbody) return;
    const tracker = window.agapLatestRequest?.('users:list');
    try {
        const [data, dutyRes] = await Promise.all([
            request('../../../backend/api/users/list.php', tracker ? { signal: tracker.signal } : {}),
            request('../../../backend/api/assignments/lupon-duty-schedules.php').catch(() => null),
        ]);
        if (tracker && !tracker.isLatest()) return;
        users = Array.isArray(data.users) ? data.users : [];
        staffRoles = Array.isArray(data.roles) ? data.roles : [];
        currentUserId = Number(data.current_user_id || 0);
        if (dutyRes?.data) {
            populateLuponDutyMap(dutyRes.data);
        }
        populateStaffRoleControls(staffRoles);
        updateStaffKpis();

        const countBadge = document.getElementById('staffTabCountBadge');
        if (countBadge) {
            countBadge.textContent = String(users.length);
            countBadge.hidden = false;
        }
        const urlParams = new URLSearchParams(window.location.search);
        if ((urlParams.get('duty') === 'reschedule' || urlParams.get('focus') === 'duty') && currentStaffCardFilter === 'member') {
            const roleSelect = document.getElementById('staffRoleFilter');
            if (roleSelect && !roleSelect.value) {
                const matchedRole = staffRoles.find((r) => matchesStaffCardCategory({ role_name: r.role_name, status: 'Active' }, 'member'));
                if (matchedRole) roleSelect.value = String(matchedRole.role_id);
            }
        }
        renderStaffTable();
    } catch (error) {
        if (error?.name === 'AbortError' || (tracker && !tracker.isLatest())) return;
        tbody.innerHTML = `<tr><td colspan="7" class="table-state-cell is-error">${esc(error.message)}</td></tr>`;
    }
}

function getResidentVerificationStatus(item) {
    if (item && typeof item.verification_status === 'string' && item.verification_status) {
        return item.verification_status;
    }
    if (Number(item?.residency_verified) === 1) return 'verified';
    if (item?.is_rejected) return 'rejected';
    return item?.profile_complete ? 'pending' : 'incomplete';
}

function formatRejectionTimestamp(raw) {
    if (!raw) return '';
    const d = new Date(String(raw).replace(' ', 'T'));
    if (Number.isNaN(d.getTime())) return String(raw);
    return d.toLocaleString('en-PH', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: '2-digit',
    });
}

function renderResidentTable() {
    const tbody = document.getElementById('residentVerificationTbody');
    const q = (document.getElementById('rvSearchInput')?.value || '').trim().toLowerCase();
    if (!tbody) return;

    const rows = cachedResidents.filter((item) => {
        const vStatus = getResidentVerificationStatus(item);
        if (currentResidentFilter === 'pending' && vStatus !== 'pending') return false;
        if (currentResidentFilter === 'verified' && vStatus !== 'verified') return false;
        if (currentResidentFilter === 'incomplete' && vStatus !== 'incomplete') return false;
        if (currentResidentFilter === 'rejected' && vStatus !== 'rejected') return false;
        if (!q) return true;
        const hay = `${item.full_name} ${item.username} ${item.email} ${item.contact_no} ${item.purok} ${item.address} ${item.rejection_notes || ''}`.toLowerCase();
        return hay.includes(q);
    });

    const shownMeta = document.getElementById('rvShownMeta');
    if (shownMeta) {
        shownMeta.textContent = `${rows.length} of ${cachedResidents.length} shown`;
    }

    if (rows.length === 0) {
        tbody.innerHTML = '<tr><td colspan="6" class="table-state-cell">No resident accounts match the current filter.</td></tr>';
        return;
    }

    tbody.innerHTML = rows.map((item) => {
        const uid = Number(item.user_id);
        const fullName = item.full_name || item.username;
        const vStatus = getResidentVerificationStatus(item);
        const isLoginActive = (item.status || 'Active') === 'Active';
        const addrParts = [item.purok, item.address].filter(Boolean);
        const addrHtml = addrParts.length > 0
            ? esc(addrParts.join(' — '))
            : '<span class="cell-placeholder">Not added yet in profile</span>';
        const mobileHtml = item.contact_no
            ? esc(item.contact_no)
            : '<span class="cell-placeholder">Not added yet in profile</span>';

        let statusBadge = '<span class="user-status-badge status-pending" title="Profile complete — ready for BPSO verification review">Pending Review</span>';
        if (vStatus === 'verified') {
            statusBadge = '<span class="user-status-badge status-active">Verified Resident</span>';
        } else if (vStatus === 'rejected') {
            const rejectedWhen = formatRejectionTimestamp(item.rejected_at);
            const tooltipParts = ['Rejected by BPSO'];
            if (rejectedWhen) tooltipParts.push(`on ${rejectedWhen}`);
            if (item.rejection_notes) tooltipParts.push(`— ${item.rejection_notes}`);
            statusBadge = `<span class="user-status-badge status-rejected" title="${esc(tooltipParts.join(' '))}">Rejected</span>`;
        } else if (vStatus === 'incomplete') {
            statusBadge = '<span class="user-status-badge status-incomplete" title="Missing mobile number or Barangay Tumana address in resident profile">Incomplete Profile</span>';
        }

        const loginBadge = !isLoginActive
            ? '<span class="user-status-badge status-disabled" style="margin-left:4px;">Disabled</span>'
            : '';

        return `
            <tr class="${!isLoginActive ? 'row-user-disabled' : ''}">
                <td>
                    <div class="user-identity-cell">
                        ${renderAvatar(fullName)}
                        <div class="user-identity-text">
                            <strong>${esc(fullName)}</strong>
                            <span>@${esc(item.username)}</span>
                        </div>
                    </div>
                </td>
                <td class="cell-muted">${esc(item.email || '—')}</td>
                <td class="cell-muted">${mobileHtml}</td>
                <td class="cell-muted">${addrHtml}</td>
                <td>${statusBadge}${loginBadge}</td>
                <td class="col-actions">
                    <button type="button" class="btn-kebab" data-resident-menu="${uid}" aria-haspopup="menu" aria-expanded="false" aria-label="Actions for ${esc(fullName)}">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="12" cy="5" r="1.8"></circle><circle cx="12" cy="12" r="1.8"></circle><circle cx="12" cy="19" r="1.8"></circle></svg>
                    </button>
                </td>
            </tr>
        `;
    }).join('');
}

async function loadResidents() {
    const tbody = document.getElementById('residentVerificationTbody');
    if (!tbody) return;
    const tracker = window.agapLatestRequest?.('users:residents');
    try {
        const resp = await fetch('../../../backend/api/users/resident-verification.php', {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            signal: tracker?.signal
        });
        if (tracker && !tracker.isLatest()) return;
        const data = await resp.json().catch(() => ({ success: false, message: 'Invalid server response.' }));
        if (tracker && !tracker.isLatest()) return;
        if (!resp.ok || !data.success) {
            tbody.innerHTML = `<tr><td colspan="6" class="table-state-cell is-error">${esc(data.message || 'Unable to load resident accounts.')}</td></tr>`;
            return;
        }
        cachedResidents = Array.isArray(data.residents) ? data.residents : [];
        const sum = data.summary || {};
        const total = Number(sum.total ?? cachedResidents.length);
        const pendingCount = Number(sum.pending ?? 0);
        const verifiedCount = Number(sum.verified ?? 0);
        const incompleteCount = Number(sum.incomplete ?? 0);
        const rejectedCount = Number(sum.rejected ?? 0);

        const setTxt = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.textContent = String(val);
        };

        setTxt('rvTotalCount', total);
        setTxt('rvTotalShare', total > 0 ? '100%' : '0%');
        setTxt('rvVerifiedCount', verifiedCount);
        setTxt('rvVerifiedShare', pctText(verifiedCount, total));
        setTxt('rvPendingCount', pendingCount);
        setTxt('rvPendingShare', pctText(pendingCount, total));
        setTxt('rvIncompleteCount', incompleteCount);
        setTxt('rvIncompleteShare', pctText(incompleteCount, total));
        setTxt('rvRejectedCount', rejectedCount);
        setTxt('rvRejectedShare', pctText(rejectedCount, total));

        const badge = document.getElementById('rvTabPendingBadge');
        if (badge) {
            badge.textContent = String(pendingCount);
            badge.hidden = pendingCount < 1;
        }

        renderResidentTable();
    } catch (error) {
        if (error?.name === 'AbortError' || (tracker && !tracker.isLatest())) return;
        tbody.innerHTML = '<tr><td colspan="6" class="table-state-cell is-error">Connection error while loading resident accounts.</td></tr>';
    }
}

async function toggleResidentLoginStatus(id, targetStatus) {
    const resident = cachedResidents.find((item) => Number(item.user_id) === Number(id));
    const displayName = resident ? `${resident.full_name || resident.username} (@${resident.username})` : `Resident #${id}`;
    const warningText = targetStatus === 'Inactive'
        ? `Disable portal login for ${displayName}? They will not be able to sign in until re-enabled.`
        : `Re-enable portal login for ${displayName}? They will regain access to the Resident Portal.`;

    if (!confirm(warningText)) return;

    try {
        const result = await request('../../../backend/api/users/status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ user_id: Number(id), status: targetStatus }),
        });
        window.agapNotify?.(result.message || 'Resident login access updated.', 'success', 'User Management');
        await loadResidents();
    } catch (error) {
        window.agapNotify?.(error.message, 'error', 'User Management');
    }
}

function openUserModal() {
    const form = document.getElementById('userForm');
    if (!form) return;
    form.reset();
    form.querySelectorAll('input, select').forEach((field) => field.setCustomValidity(''));
    form.querySelectorAll('.is-invalid').forEach((field) => field.classList.remove('is-invalid'));
    form.querySelectorAll('.field-validation-message').forEach((message) => {
        message.hidden = true;
        message.textContent = '';
    });
    form.action = '../../../backend/api/users/create.php';
    document.getElementById('userModalTitle').textContent = 'Add Staff User';
    setAdministratorRoleOption(false);
    document.getElementById('password').required = false;
    document.getElementById('password').value = '';
    document.getElementById('passwordConfirmation').required = false;
    document.getElementById('passwordConfirmation').value = '';
    document.getElementById('passwordGroup').style.display = '';
    document.getElementById('passwordHint').textContent = '(optional; leave blank to send verification email)';
    showMessage('');
    document.getElementById('userModal').style.display = 'flex';
}

function closeUserModal() {
    const modal = document.getElementById('userModal');
    if (modal) modal.style.display = 'none';
}

function editUser(id) {
    const user = users.find((item) => Number(item.user_id) === Number(id));
    if (!user) return;
    openUserModal();
    setAdministratorRoleOption(Number(user.role_id) === 1);
    document.getElementById('userForm').action = '../../../backend/api/users/update.php';
    document.getElementById('userModalTitle').textContent = 'Edit Staff User';
    document.getElementById('userId').value = user.user_id;
    document.getElementById('firstName').value = user.first_name;
    document.getElementById('lastName').value = user.last_name;
    document.getElementById('username').value = user.username;
    document.getElementById('email').value = user.email;
    document.getElementById('contactNo').value = user.contact_no || '';
    document.getElementById('roleId').value = user.role_id;
    document.getElementById('password').required = false;
    document.getElementById('password').value = '';
    document.getElementById('passwordConfirmation').required = false;
    document.getElementById('passwordConfirmation').value = '';
    document.getElementById('passwordGroup').style.display = '';
    document.getElementById('passwordHint').textContent = '(leave blank to keep current password)';
}

function setAdministratorRoleOption(allowAdministrator) {
    const roleSelect = document.getElementById('roleId');
    const administratorOption = roleSelect?.querySelector('option[value="1"]');
    if (!roleSelect || !administratorOption) return;

    administratorOption.hidden = !allowAdministrator;
    administratorOption.disabled = !allowAdministrator;
    if (!allowAdministrator && roleSelect.value === '1') {
        const firstNonAdmin = Array.from(roleSelect.options).find((opt) => opt.value !== '1');
        if (firstNonAdmin) {
            roleSelect.value = firstNonAdmin.value;
        }
    }
}

async function resendVerificationEmail(id) {
    if (!confirm('Send a new email-verification link? Existing links will no longer work.')) return;
    const runner = window.agapLockAction
        ? (fn) => window.agapLockAction(`user:resend-verif:${id}`, fn)
        : (fn) => fn();
    await runner(async () => {
        try {
            const form = new FormData();
            form.append('user_id', id);
            const result = await request('../../../backend/api/users/resend-verification.php', { method: 'POST', body: form });
            window.agapNotify?.(result.message, 'success', 'User Management');
        } catch (error) {
            window.agapNotify?.(error.message, 'error', 'User Management');
        }
    });
}

async function saveUser(event) {
    event.preventDefault();
    const form = event.currentTarget;
    if (form.dataset.submitting === '1') return;
    showMessage('');
    const fv = window.AgapFieldValidator;
    for (const field of form.querySelectorAll('input:not([type="hidden"]):not([type="password"])')) {
        field.value = fv?.normalizeWhitespace ? fv.normalizeWhitespace(field.value) : field.value.trim();
        field.setCustomValidity('');
        if (['first_name', 'last_name'].includes(field.name)
            && !(fv ? fv.isValidName(field.value) : /^(?=.*\p{L})[\p{L}\p{M}]+(?:\.?[ '-][\p{L}\p{M}]+|\.(?=[\p{L}\p{M}]))*\.?$/u.test(field.value))) {
            const msg = 'Please enter a valid name using letters, spaces, hyphens, apostrophes, or periods only (no numbers or symbols).';
            field.setCustomValidity(msg);
            fv?.renderFieldError?.(field, msg);
        }
        if (field.name === 'contact_no' && !validPhilippinePhone(field.value)) {
            const msg = 'Enter a valid 11-digit Philippine mobile number starting with 09 (e.g., 09171234567).';
            field.setCustomValidity(msg);
            fv?.renderFieldError?.(field, msg);
        }
    }
    const password = document.getElementById('password');
    const passwordConfirmation = document.getElementById('passwordConfirmation');
    if (password.value !== '' || passwordConfirmation.value !== '') {
        if (password.value === '') {
            password.setCustomValidity('Enter a password before confirming it.');
        }
        if (password.value !== passwordConfirmation.value) {
            passwordConfirmation.setCustomValidity('Password confirmation must match the password.');
        }
    }
    if (fv && !fv.validateForm(form)) return;
    if (!form.reportValidity()) return;

    const submitBtn = form.querySelector('button[type="submit"], button:not([type])');
    const origBtnText = submitBtn ? submitBtn.textContent : '';
    form.dataset.submitting = '1';
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.setAttribute('aria-busy', 'true');
        submitBtn.textContent = 'Saving...';
    }
    try {
        const result = await request(form.getAttribute('action') || window.location.href, { method: 'POST', body: new FormData(form), agapTriggerEl: submitBtn });
        showMessage(result.message, true);
        closeUserModal();
        await loadUsers();
    } catch (error) {
        showMessage(error.message);
    } finally {
        delete form.dataset.submitting;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.removeAttribute('aria-busy');
            submitBtn.textContent = origBtnText;
        }
    }
}

function validPhilippinePhone(value) {
    return /^(?:09\d{9}|\+639\d{9})$/.test(String(value || '').trim());
}

async function toggleUserStatus(id, targetStatus) {
    const user = users.find((item) => Number(item.user_id) === Number(id));
    const displayName = user ? `${user.first_name} ${user.last_name} (@${user.username})` : `User #${id}`;
    const actionWord = targetStatus === 'Inactive' ? 'Disable' : 'Enable';
    const warningText = targetStatus === 'Inactive'
        ? `Disable account for ${displayName}? They will not be able to sign in until re-enabled.`
        : `Re-enable account for ${displayName}? They will regain sign-in access.`;

    if (!confirm(warningText)) return;

    const runner = window.agapLockAction
        ? (fn) => window.agapLockAction(`user:status:${id}`, fn)
        : (fn) => fn();
    await runner(async () => {
        try {
            const result = await request('../../../backend/api/users/status.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ user_id: Number(id), status: targetStatus }),
            });
            window.agapNotify?.(result.message || `${actionWord}d user account.`, 'success', 'User Management');
            await loadUsers();
        } catch (error) {
            window.agapNotify?.(error.message, 'error', 'User Management');
        }
    });
}

async function deleteUser(id) {
    if (!confirm('Delete this user account?')) return;
    const runner = window.agapLockAction
        ? (fn) => window.agapLockAction(`user:delete:${id}`, fn)
        : (fn) => fn();
    await runner(async () => {
        try {
            const form = new FormData();
            form.append('user_id', id);
            const result = await request('../../../backend/api/users/delete.php', { method: 'POST', body: form });
            window.agapNotify?.(result.message, 'success', 'User Management');
            await loadUsers();
        } catch (error) {
            window.agapNotify?.(error.message, 'error', 'User Management');
        }
    });
}
