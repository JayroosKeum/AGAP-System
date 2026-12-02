<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../../../backend/config/database.php';
require_once __DIR__ . '/../../../backend/middleware/rbac.php';

if (!isset($_SESSION['user_id'], $_SESSION['role_id'])) {
    header('Location: ../auth/login.php?error=login_required');
    exit;
}

$rbacDb = (new Database())->connect();
if (!agapHasRole(['Administrator', 'Super Administrator', 'Barangay Secretary', 'Secretary'], $rbacDb)) {
    agapRedirectUnauthorizedPage();
}
$antispamRoleName = agapGetRoleName($rbacDb);
$isSecretaryAntiSpam = in_array($antispamRoleName, ['Barangay Secretary', 'Secretary'], true);
$antispamDashboardUrl = agapDashboardUrl($rbacDb);
$antispamStageLabel = $isSecretaryAntiSpam ? 'Barangay Secretary' : 'Administrator Enforcement';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/dashboard.css') ?>">
<link rel="stylesheet" href="../../assets/css/agap-list-layout.css?v=<?= filemtime(__DIR__ . '/../../assets/css/agap-list-layout.css') ?>">

<style>
.ras-shell {
    width: 100%;
    max-width: 1460px;
    margin: 0 auto;
    padding: 20px clamp(14px, 2.2vw, 32px) 44px;
    box-sizing: border-box;
    display: flex;
    flex-direction: column;
    gap: 18px;
}
.ras-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    padding: 22px 26px;
    box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
}
.ras-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    flex-wrap: wrap;
}
.ras-title-row {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.ras-title-row h1 {
    margin: 0;
    font-size: 1.45rem;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: -0.02em;
}
.ras-subtitle {
    margin: 5px 0 0;
    font-size: 0.86rem;
    color: #64748b;
}
.ras-kpi-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 14px;
    margin-top: 18px;
}
.ras-kpi-box {
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    border-radius: 12px;
    padding: 15px 18px;
}
.ras-kpi-label {
    font-size: 0.78rem;
    font-weight: 700;
    color: #64748b;
    text-transform: uppercase;
    letter-spacing: 0.03em;
}
.ras-kpi-value {
    margin-top: 6px;
    font-size: 1.35rem;
    font-weight: 800;
    color: #0f172a;
    line-height: 1.25;
}
.ras-kpi-meta {
    margin-top: 4px;
    font-size: 0.8rem;
    color: #475569;
}
.ras-control-bar {
    margin-top: 16px;
    padding: 14px 18px;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    background: #ffffff;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
}
.ras-control-actions {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.ras-quick-bar {
    margin-top: 12px;
    padding: 14px 18px;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 14px;
    flex-wrap: wrap;
}
.ras-input, .ras-select {
    padding: 8px 11px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    font-size: 0.84rem;
    color: #0f172a;
    background: #ffffff;
    font-family: inherit;
}
.ras-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 14px;
    border-radius: 8px;
    font-size: 0.83rem;
    font-weight: 700;
    border: 1px solid #cbd5e1;
    background: #ffffff;
    color: #0f172a;
    cursor: pointer;
    text-decoration: none;
    transition: background-color 0.15s ease, border-color 0.15s ease, opacity 0.15s ease;
}
.ras-btn:hover:not(:disabled) {
    background: #f1f5f9;
}
.ras-btn:disabled {
    opacity: 0.55;
    cursor: not-allowed;
}
.ras-btn-warn {
    background: #fffbeb;
    border-color: #f59e0b;
    color: #b45309;
}
.ras-btn-warn:hover:not(:disabled) {
    background: #fef3c7;
}
.ras-btn-primary {
    background: #1b6553;
    border-color: #1b6553;
    color: #ffffff;
}
.ras-btn-primary:hover:not(:disabled) {
    background: #145042;
}
.ras-btn-danger {
    background: #fef2f2;
    border-color: #fca5a5;
    color: #b91c1c;
}
.ras-btn-danger:hover:not(:disabled) {
    background: #fee2e2;
}
.ras-pill {
    display: inline-flex;
    align-items: center;
    padding: 3px 10px;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 700;
}
.ras-pill-ok { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
.ras-pill-warn { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
.ras-pill-danger { background: #fee2e2; color: #991b1b; border: 1px solid #fecaca; }
.ras-table-wrap {
    overflow-x: auto;
    margin-top: 14px;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
}
.ras-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.85rem;
}
.ras-table th {
    text-align: left;
    padding: 11px 14px;
    background: #f8fafc;
    color: #475569;
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    border-bottom: 1px solid #e2e8f0;
}
.ras-table td {
    padding: 12px 14px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
    color: #0f172a;
}
.ras-table tr:last-child td {
    border-bottom: none;
}
.ras-table tr.is-selected {
    background: #f0fdf4;
}
@media (max-width: 900px) {
    .ras-kpi-grid { grid-template-columns: 1fr; }
}
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content users-ambient-bg">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="ras-shell">
            <section class="ras-card">
                <div class="ras-header">
                    <div>
                        <div class="ras-title-row">
                            <h1>🛡️ Resident Anti-Spam &amp; Online Filing Control</h1>
                            <span class="agap-stage-pill"><?php echo htmlspecialchars($antispamStageLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                        </div>
                        <p class="ras-subtitle">
                            Manage resident submission cooldowns, strike limits, and 24-hour / 7-day / permanent filing locks (<?php echo htmlspecialchars($antispamStageLabel, ENT_QUOTES, 'UTF-8'); ?>). Every action is logged immutably in the System Audit Trail.
                        </p>
                    </div>
                    <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                        <select id="rasResidentSelect" class="ras-select" aria-label="Select Active Resident" style="min-width:230px;">
                            <option value="">Loading residents...</option>
                        </select>
                        <a href="<?php echo htmlspecialchars($antispamDashboardUrl, ENT_QUOTES, 'UTF-8'); ?>" class="ras-btn">← Dashboard</a>
                    </div>
                </div>

                <div class="ras-kpi-grid">
                    <div class="ras-kpi-box">
                        <div class="ras-kpi-label">Active Resident</div>
                        <div class="ras-kpi-value" id="rasActiveName">—</div>
                        <div class="ras-kpi-meta" id="rasActiveRef">Select a resident account</div>
                    </div>
                    <div class="ras-kpi-box">
                        <div class="ras-kpi-label">Spam / Rejection Strikes</div>
                        <div class="ras-kpi-value" id="rasStrikeCount" style="color:#d97706;">0 / 3</div>
                        <div class="ras-kpi-meta" id="rasStandingText">Normal Standing</div>
                    </div>
                    <div class="ras-kpi-box">
                        <div class="ras-kpi-label">Submission Cooldown</div>
                        <div class="ras-kpi-value" id="rasCooldownValue">0s</div>
                        <div class="ras-kpi-meta" id="rasCooldownMeta">30s Default Cooldown</div>
                    </div>
                </div>

                <div class="ras-control-bar">
                    <div>
                        <div style="font-weight:700; font-size:0.94rem; color:#0f172a;">
                            <span id="rasBarResidentLabel">No resident selected</span>
                            <span id="rasBarStrikeBadge" style="margin-left:8px; font-size:0.76rem; padding:2px 8px; border-radius:6px; background:#f1f5f9; color:#334155;">Strikes: 0/3</span>
                        </div>
                        <div style="margin-top:4px; font-size:0.83rem; color:#475569;">
                            Status: <strong id="rasBarStatusLabel" style="color:#15803d;">Allowed to Submit Online</strong>
                        </div>
                    </div>

                    <div class="ras-control-actions">
                        <input type="text" id="rasReasonInput" class="ras-input" placeholder="Reason (optional)..." style="min-width:190px;" maxlength="240">
                        <button type="button" id="rasBtnPlusOne" class="ras-btn">+1 Strike</button>
                        <select id="rasRestrictionSelect" class="ras-select" aria-label="Restriction duration">
                            <option value="24h">24 Hours (First-Time)</option>
                            <option value="7d">7 Days (Repeat Offense)</option>
                            <option value="permanent">Permanent Lock (Abuse / Ban)</option>
                            <option value="cooldown">Trigger Submission Cooldown</option>
                        </select>
                        <button type="button" id="rasBtnApplyRestriction" class="ras-btn">Apply Restriction</button>
                    </div>
                </div>

                <div class="ras-quick-bar">
                    <div>
                        <strong style="font-size:0.88rem; color:#0f172a;">Quick Actions &amp; Anti-Spam Policy</strong>
                        <p style="margin:2px 0 0; font-size:0.8rem; color:#64748b;">
                            Simulate a strike, reset resident locks, or adjust the global post-submission cooldown window.
                        </p>
                    </div>
                    <div class="ras-control-actions">
                        <label style="font-size:0.8rem; color:#475569; display:inline-flex; align-items:center; gap:5px;">
                            Cooldown (s):
                            <input type="number" id="rasPolicyCooldown" class="ras-input" min="0" max="86400" value="0" style="width:76px; padding:6px 8px;">
                        </label>
                        <label style="font-size:0.8rem; color:#475569; display:inline-flex; align-items:center; gap:5px;">
                            Max Strikes:
                            <input type="number" id="rasPolicyMaxStrikes" class="ras-input" min="1" max="10" value="3" style="width:62px; padding:6px 8px;">
                        </label>
                        <button type="button" id="rasBtnSavePolicy" class="ras-btn">Save Policy</button>
                        <button type="button" id="rasBtnAddTestStrike" class="ras-btn ras-btn-warn">+ Add Test Strike</button>
                        <button type="button" id="rasBtnResetResident" class="ras-btn ras-btn-primary">Reset Strikes &amp; Unlock ✓</button>
                        <button type="button" id="rasBtnResetAll" class="ras-btn ras-btn-danger" title="Clear all resident strikes and filing restrictions">Reset All</button>
                    </div>
                </div>
            </section>

            <section class="ras-card">
                <div class="ras-header" style="align-items:center;">
                    <div>
                        <h2 style="margin:0; font-size:1.1rem; font-weight:800; color:#0f172a;">Portal Resident Standing Directory</h2>
                        <p class="ras-subtitle" id="rasDirectorySummary">Loading registered portal residents...</p>
                    </div>
                    <div class="ras-control-actions">
                        <select id="rasFilterStatus" class="ras-select" aria-label="Filter by standing">
                            <option value="all">All Residents</option>
                            <option value="allowed">Allowed Only</option>
                            <option value="strikes">With Strikes (&gt; 0)</option>
                            <option value="cooldown">Cooldown Active</option>
                            <option value="restricted">Restricted / Locked</option>
                        </select>
                        <input type="search" id="rasSearchInput" class="ras-input" placeholder="Search name, ref #, email, purok..." style="min-width:240px;">
                    </div>
                </div>

                <div class="ras-table-wrap">
                    <table class="ras-table">
                        <thead>
                            <tr>
                                <th>Resident</th>
                                <th>Contact &amp; Purok</th>
                                <th>Online Filings</th>
                                <th>Strikes</th>
                                <th>Filing Status / Cooldown</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody id="rasTableBody">
                            <tr><td colspan="6" style="text-align:center; color:#64748b; padding:24px;">Loading resident controls...</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</div>

<script>
(() => {
    'use strict';
    const API_URL = '../../../backend/api/users/resident-antispam.php';
    const csrfToken = () => window.agapCsrfToken || document.querySelector('meta[name="agap-csrf-token"]')?.content || '';

    let state = {
        residents: [],
        policy: { cooldown_seconds: 30, max_strikes: 3 },
        summary: { total_residents: 0, restricted_count: 0, cooldown_count: 0, with_strikes_count: 0, allowed_count: 0 },
        selectedResidentId: null,
        loadedAtMs: Date.now(),
    };

    const el = (id) => document.getElementById(id);
    const esc = (v) => String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    function getRemainingSec(baseSeconds) {
        const elapsed = Math.floor((Date.now() - state.loadedAtMs) / 1000);
        return Math.max(0, (parseInt(baseSeconds, 10) || 0) - elapsed);
    }

    function formatDuration(secs) {
        if (secs <= 0) return '0s';
        if (secs < 60) return `${secs}s`;
        const h = Math.floor(secs / 3600);
        const m = Math.floor((secs % 3600) / 60);
        const s = secs % 60;
        if (h > 0) return `${h}h ${m}m`;
        return `${m}m ${s}s`;
    }

    function getSelectedResident() {
        if (!state.residents.length) return null;
        return state.residents.find((r) => Number(r.resident_id) === Number(state.selectedResidentId)) || state.residents[0];
    }

    function renderSelectedCard() {
        const active = getSelectedResident();
        const maxStrikes = state.policy.max_strikes || 3;
        const policyCooldown = state.policy.cooldown_seconds ?? 30;

        if (!active) {
            el('rasActiveName').textContent = 'No Portal Residents';
            el('rasActiveRef').textContent = 'No resident portal accounts found';
            el('rasStrikeCount').textContent = `0 / ${maxStrikes}`;
            el('rasStandingText').textContent = 'N/A';
            el('rasCooldownValue').textContent = '0s';
            el('rasCooldownMeta').textContent = `${policyCooldown}s Policy Cooldown`;
            el('rasBarResidentLabel').textContent = 'No resident selected';
            el('rasBarStrikeBadge').textContent = `Strikes: 0/${maxStrikes}`;
            el('rasBarStatusLabel').textContent = 'N/A';
            return;
        }

        state.selectedResidentId = active.resident_id;
        el('rasActiveName').textContent = active.full_name;
        el('rasActiveRef').textContent = `${active.resident_ref}${active.purok ? ' · ' + active.purok : ''}`;

        const strikeEl = el('rasStrikeCount');
        strikeEl.textContent = `${active.strikes} / ${maxStrikes}`;
        strikeEl.style.color = active.strikes >= maxStrikes ? '#dc2626' : (active.strikes > 0 ? '#d97706' : '#15803d');
        el('rasStandingText').textContent = active.standing || 'Normal Standing';

        const cdSec = getRemainingSec(active.cooldown_remaining_sec);
        const resSec = getRemainingSec(active.restriction_remaining_sec);
        el('rasCooldownValue').textContent = cdSec > 0 ? formatDuration(cdSec) : '0s';
        el('rasCooldownValue').style.color = cdSec > 0 ? '#d97706' : '#0f172a';
        el('rasCooldownMeta').textContent = `${policyCooldown}s Policy Cooldown`;

        el('rasBarResidentLabel').textContent = `${active.full_name} (${active.resident_ref})`;
        el('rasBarStrikeBadge').textContent = `Strikes: ${active.strikes}/${maxStrikes}`;

        const statusLabelEl = el('rasBarStatusLabel');
        if (active.is_permanently_locked) {
            statusLabelEl.textContent = 'Permanently Locked (Admin)';
            statusLabelEl.style.color = '#b91c1c';
        } else if (resSec > 0) {
            statusLabelEl.textContent = `${active.standing} (${formatDuration(resSec)} remaining)`;
            statusLabelEl.style.color = '#b91c1c';
        } else if (cdSec > 0) {
            statusLabelEl.textContent = `Cooldown Active (${formatDuration(cdSec)} left)`;
            statusLabelEl.style.color = '#b45309';
        } else {
            statusLabelEl.textContent = 'Allowed to Submit Online';
            statusLabelEl.style.color = '#15803d';
        }
    }

    function renderResidentDropdown() {
        const sel = el('rasResidentSelect');
        if (!sel) return;
        if (!state.residents.length) {
            sel.innerHTML = '<option value="">No registered residents</option>';
            return;
        }
        const curId = Number(getSelectedResident()?.resident_id || 0);
        sel.innerHTML = state.residents.map((r) => {
            const flag = r.is_permanently_locked ? ' [LOCKED]' : (r.strikes > 0 ? ` [${r.strikes} strike${r.strikes === 1 ? '' : 's'}]` : '');
            return `<option value="${r.resident_id}"${r.resident_id === curId ? ' selected' : ''}>${esc(r.full_name)} (${esc(r.resident_ref)})${esc(flag)}</option>`;
        }).join('');
    }

    function renderTable() {
        const tbody = el('rasTableBody');
        const q = (el('rasSearchInput')?.value || '').trim().toLowerCase();
        const filter = el('rasFilterStatus')?.value || 'all';
        const maxStrikes = state.policy.max_strikes || 3;

        el('rasDirectorySummary').textContent =
            `${state.summary.total_residents} residents · ${state.summary.allowed_count} allowed · ${state.summary.with_strikes_count} with strikes · ${state.summary.cooldown_count} cooling down · ${state.summary.restricted_count} restricted/locked`;

        const filtered = state.residents.filter((r) => {
            const cdSec = getRemainingSec(r.cooldown_remaining_sec);
            const resSec = getRemainingSec(r.restriction_remaining_sec);
            const isRestricted = Boolean(r.is_permanently_locked) || resSec > 0;
            const isCooldown = !isRestricted && cdSec > 0;

            if (filter === 'allowed' && (isRestricted || isCooldown)) return false;
            if (filter === 'strikes' && r.strikes <= 0) return false;
            if (filter === 'cooldown' && !isCooldown) return false;
            if (filter === 'restricted' && !isRestricted) return false;

            if (q) {
                const hay = `${r.full_name} ${r.resident_ref} ${r.email} ${r.contact_no} ${r.purok} ${r.standing}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });

        if (!filtered.length) {
            tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#64748b; padding:24px;">No resident records match the selected filter.</td></tr>';
            return;
        }

        const activeId = Number(getSelectedResident()?.resident_id || 0);
        tbody.innerHTML = filtered.map((r) => {
            const cdSec = getRemainingSec(r.cooldown_remaining_sec);
            const resSec = getRemainingSec(r.restriction_remaining_sec);
            let pillClass = 'ras-pill-ok';
            let statusTxt = 'Allowed to Submit Online';
            if (r.is_permanently_locked) {
                pillClass = 'ras-pill-danger';
                statusTxt = 'Permanently Locked';
            } else if (resSec > 0) {
                pillClass = 'ras-pill-danger';
                statusTxt = `${r.standing} (${formatDuration(resSec)})`;
            } else if (cdSec > 0) {
                pillClass = 'ras-pill-warn';
                statusTxt = `Cooldown (${formatDuration(cdSec)})`;
            } else if (r.strikes > 0) {
                pillClass = 'ras-pill-warn';
                statusTxt = `Allowed · ${r.standing}`;
            }

            const strikePill = r.strikes >= maxStrikes
                ? `<span class="ras-pill ras-pill-danger">${r.strikes} / ${maxStrikes}</span>`
                : (r.strikes > 0
                    ? `<span class="ras-pill ras-pill-warn">${r.strikes} / ${maxStrikes}</span>`
                    : `<span class="ras-pill ras-pill-ok">0 / ${maxStrikes}</span>`);

            return `
                <tr class="${r.resident_id === activeId ? 'is-selected' : ''}" data-resident-id="${r.resident_id}">
                    <td>
                        <div style="font-weight:700; color:#0f172a;">${esc(r.full_name)}</div>
                        <div style="font-size:0.78rem; color:#64748b;">
                            <code>${esc(r.resident_ref)}</code> · ${r.residency_verified ? '<span style="color:#15803d;">Verified</span>' : '<span style="color:#b45309;">Pending Verification</span>'}
                        </div>
                    </td>
                    <td>
                        <div style="font-size:0.82rem;">${esc(r.email || '—')}</div>
                        <div style="font-size:0.77rem; color:#64748b;">${esc(r.contact_no || 'No phone')} · ${esc(r.purok || 'No purok')}</div>
                    </td>
                    <td>
                        <strong>${r.submission_count}</strong> submitted
                        <div style="font-size:0.76rem; color:${r.rejected_count > 0 ? '#b91c1c' : '#64748b'};">${r.rejected_count} rejected</div>
                    </td>
                    <td>${strikePill}</td>
                    <td>
                        <span class="ras-pill ${pillClass}">${esc(statusTxt)}</span>
                        ${r.restriction_reason ? `<div style="font-size:0.75rem; color:#64748b; margin-top:4px; max-width:240px;">${esc(r.restriction_reason)}</div>` : ''}
                    </td>
                    <td>
                        <div style="display:flex; gap:6px; flex-wrap:wrap;">
                            <button type="button" class="ras-btn" onclick="window.__rasSelect(${r.resident_id})">Select</button>
                            <button type="button" class="ras-btn ras-btn-warn" onclick="window.__rasQuickStrike(${r.resident_id})">+1</button>
                            <button type="button" class="ras-btn ras-btn-primary" onclick="window.__rasQuickReset(${r.resident_id})">Unlock</button>
                        </div>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function applySnapshot(data) {
        state.residents = Array.isArray(data.residents) ? data.residents : [];
        state.policy = data.policy || state.policy;
        state.summary = data.summary || state.summary;
        state.loadedAtMs = Date.now();

        if (el('rasPolicyCooldown')) el('rasPolicyCooldown').value = state.policy.cooldown_seconds ?? 30;
        if (el('rasPolicyMaxStrikes')) el('rasPolicyMaxStrikes').value = state.policy.max_strikes ?? 3;

        renderResidentDropdown();
        renderSelectedCard();
        renderTable();
    }

    async function loadControls() {
        try {
            const res = await fetch(API_URL + '?_t=' + Date.now(), { cache: 'no-store' });
            const json = await res.json();
            if (!res.ok || !json.success) {
                throw new Error(json.message || 'Unable to load resident anti-spam data.');
            }
            applySnapshot(json);
        } catch (err) {
            window.agapNotify?.(err.message || 'Failed to load anti-spam console.', 'error', 'Resident Anti-Spam');
        }
    }

    async function postAction(payload, triggerBtn = null) {
        if (triggerBtn) triggerBtn.disabled = true;
        try {
            const res = await fetch(API_URL, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken(),
                    'Accept': 'application/json',
                },
                body: JSON.stringify(payload),
            });
            const json = await res.json();
            if (!res.ok || !json.success) {
                throw new Error(json.message || 'Action failed.');
            }
            applySnapshot(json);
            window.agapNotify?.(json.message || 'Updated successfully.', 'success', 'Resident Anti-Spam');
        } catch (err) {
            window.agapNotify?.(err.message || 'Action failed.', 'error', 'Resident Anti-Spam');
        } finally {
            if (triggerBtn) triggerBtn.disabled = false;
        }
    }

    window.__rasSelect = (residentId) => {
        state.selectedResidentId = residentId;
        renderResidentDropdown();
        renderSelectedCard();
        renderTable();
    };
    window.__rasQuickStrike = (residentId) => {
        state.selectedResidentId = residentId;
        postAction({ action: 'add_strike', resident_id: residentId, reason: el('rasReasonInput')?.value || '' });
    };
    window.__rasQuickReset = (residentId) => {
        state.selectedResidentId = residentId;
        postAction({ action: 'reset_resident', resident_id: residentId });
    };

    document.addEventListener('DOMContentLoaded', () => {
        loadControls();

        el('rasResidentSelect')?.addEventListener('change', (e) => {
            state.selectedResidentId = parseInt(e.target.value, 10) || null;
            renderSelectedCard();
            renderTable();
        });
        el('rasSearchInput')?.addEventListener('input', renderTable);
        el('rasFilterStatus')?.addEventListener('change', renderTable);

        el('rasBtnPlusOne')?.addEventListener('click', (e) => {
            const active = getSelectedResident();
            if (!active) return;
            postAction({ action: 'add_strike', resident_id: active.resident_id, reason: el('rasReasonInput')?.value || '' }, e.currentTarget);
        });
        el('rasBtnAddTestStrike')?.addEventListener('click', (e) => {
            const active = getSelectedResident();
            if (!active) return;
            postAction({ action: 'add_strike', resident_id: active.resident_id, is_test: true, reason: el('rasReasonInput')?.value || 'Test strike recorded from Admin Console' }, e.currentTarget);
        });
        el('rasBtnApplyRestriction')?.addEventListener('click', (e) => {
            const active = getSelectedResident();
            if (!active) return;
            const duration = el('rasRestrictionSelect')?.value || '24h';
            postAction({ action: 'apply_restriction', resident_id: active.resident_id, duration, reason: el('rasReasonInput')?.value || '' }, e.currentTarget);
        });
        el('rasBtnResetResident')?.addEventListener('click', (e) => {
            const active = getSelectedResident();
            if (!active) return;
            postAction({ action: 'reset_resident', resident_id: active.resident_id }, e.currentTarget);
        });
        el('rasBtnResetAll')?.addEventListener('click', (e) => {
            if (!window.confirm('Reset strikes, cooldowns, and filing locks for ALL portal residents?')) return;
            postAction({ action: 'reset_all' }, e.currentTarget);
        });
        el('rasBtnSavePolicy')?.addEventListener('click', (e) => {
            const cooldownSeconds = parseInt(el('rasPolicyCooldown')?.value || '30', 10);
            const maxStrikes = parseInt(el('rasPolicyMaxStrikes')?.value || '3', 10);
            postAction({ action: 'update_policy', cooldown_seconds: cooldownSeconds, max_strikes: maxStrikes }, e.currentTarget);
        });

        setInterval(() => {
            renderSelectedCard();
            renderTable();
        }, 1000);
    });
})();
</script>

<?php include '../../layouts/footer.php'; ?>
