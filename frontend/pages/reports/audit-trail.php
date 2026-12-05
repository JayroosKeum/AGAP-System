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
if (!agapHasRole(['Administrator', 'Super Administrator'], $rbacDb)) {
    agapRedirectUnauthorizedPage();
}

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?= filemtime(__DIR__ . '/../../assets/css/dashboard.css') ?>">
<link rel="stylesheet" href="../../assets/css/agap-list-layout.css?v=<?= filemtime(__DIR__ . '/../../assets/css/agap-list-layout.css') ?>">

<style>
.at-shell {
    width: 100%;
    max-width: 1520px;
    margin: 0 auto;
    padding: 20px clamp(14px, 2.2vw, 32px) 44px;
    box-sizing: border-box;
}
.at-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 16px;
    padding: 24px 28px;
    box-shadow: 0 2px 12px rgba(15, 23, 42, 0.04);
}
.at-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 16px;
    flex-wrap: wrap;
}
.at-title-row {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
}
.at-title-row h1 {
    margin: 0;
    font-size: 1.45rem;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: -0.02em;
}
.at-subtitle {
    margin: 5px 0 0;
    font-size: 0.86rem;
    color: #64748b;
}
.at-controls {
    margin-top: 18px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.at-control-group {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}
.at-input, .at-select {
    padding: 8px 11px;
    border: 1px solid #cbd5e1;
    border-radius: 8px;
    font-size: 0.84rem;
    color: #0f172a;
    background: #ffffff;
    font-family: inherit;
}
.at-btn {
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
}
.at-btn:hover:not(:disabled) { background: #f1f5f9; }
.at-btn:disabled { opacity: 0.5; cursor: not-allowed; }
.at-btn-primary { background: #1b6553; border-color: #1b6553; color: #ffffff; }
.at-btn-primary:hover:not(:disabled) { background: #145042; }
.at-chain-badge {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 11px;
    border-radius: 999px;
    font-size: 0.76rem;
    font-weight: 700;
    border: 1px solid #cbd5e1;
    background: #f8fafc;
    color: #334155;
}
.at-chain-badge.is-valid { background: #dcfce7; border-color: #86efac; color: #166534; }
.at-chain-badge.is-invalid { background: #fee2e2; border-color: #fecaca; color: #991b1b; }
.at-security-badge {
    display: inline-flex;
    align-items: center;
    padding: 5px 11px;
    border-radius: 999px;
    font-size: 0.76rem;
    font-weight: 800;
    background: #fff7ed;
    border: 1px solid #fdba74;
    color: #9a3412;
}
.at-table-wrap {
    margin-top: 16px;
    overflow-x: auto;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
}
.at-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 0.84rem;
}
.at-table th {
    text-align: left;
    padding: 11px 14px;
    background: #f8fafc;
    color: #475569;
    font-size: 0.73rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    border-bottom: 1px solid #e2e8f0;
}
.at-table td {
    padding: 11px 14px;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: top;
    color: #0f172a;
}
.at-table tr:last-child td { border-bottom: none; }
.at-table tr.is-security-event td { background: #fff7ed; border-bottom-color: #fed7aa; }
.at-table tr.is-security-event td:first-child { box-shadow: inset 4px 0 0 #dc2626; }
.at-blocked-pill {
    display: inline-flex;
    margin-left: 6px;
    padding: 2px 7px;
    border-radius: 999px;
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
    font-size: 0.68rem;
    font-weight: 800;
    text-transform: uppercase;
}
.at-role-pill {
    display: inline-flex;
    align-items: center;
    padding: 2px 9px;
    border-radius: 999px;
    font-size: 0.74rem;
    font-weight: 700;
    background: #f1f5f9;
    color: #1e293b;
    border: 1px solid #e2e8f0;
    white-space: nowrap;
}
.at-role-pill.role-resident { background: #ecfeff; color: #155e75; border-color: #a5f3fc; }
.at-role-pill.role-bpso { background: #fff7ed; color: #9a3412; border-color: #fed7aa; }
.at-role-pill.role-liso { background: #eef2ff; color: #3730a3; border-color: #c7d2fe; }
.at-role-pill.role-clerk { background: #f0fdf4; color: #166534; border-color: #bbf7d0; }
.at-role-pill.role-server { background: #fefce8; color: #854d0e; border-color: #fef08a; }
.at-role-pill.role-admin { background: #faf5ff; color: #6b21a8; border-color: #e9d5ff; }
.at-pagination {
    margin-top: 16px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    font-size: 0.83rem;
    color: #475569;
}
.at-modal-backdrop {
    position: fixed;
    inset: 0;
    background: rgba(15, 23, 42, 0.55);
    display: none;
    align-items: center;
    justify-content: center;
    z-index: 9999;
    padding: 20px;
}
.at-modal-card {
    background: #ffffff;
    border-radius: 14px;
    max-width: 720px;
    width: 100%;
    max-height: 85vh;
    overflow: auto;
    padding: 22px 24px;
    box-shadow: 0 20px 50px rgba(15, 23, 42, 0.25);
}
.at-pre {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    padding: 12px;
    font-size: 0.78rem;
    overflow-x: auto;
    white-space: pre-wrap;
    word-break: break-word;
}
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content users-ambient-bg">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="at-shell">
            <section class="at-card">
                <div class="at-header">
                    <div>
                        <div class="at-title-row">
                            <h1>📜 System Audit Trail (Read-Only)</h1>
                            <span class="agap-stage-pill">Append-Only · Immutable Log</span>
                            <span id="atChainBadge" class="at-chain-badge">Chain Integrity: Not Checked</span>
                            <span id="atSecurityBadge" class="at-security-badge">Blocked DB attempts: 0</span>
                        </div>
                        <p class="at-subtitle">
                            Immutable chronological log of application actions and blocked direct-database deletion or tampering attempts.
                        </p>
                    </div>
                    <div class="at-control-group">
                        <button type="button" id="atBtnVerifyChain" class="at-btn">Verify Hash Chain</button>
                        <button type="button" id="atBtnExportCsv" class="at-btn at-btn-primary">Export CSV</button>
                        <a href="../dashboard/admin-dashboard.php" class="at-btn">← Dashboard</a>
                    </div>
                </div>

                <div class="at-controls">
                    <div class="at-control-group">
                        <select id="atRoleFilter" class="at-select" aria-label="Filter by role">
                            <option value="all">All Roles</option>
                            <option value="Resident">Resident</option>
                            <option value="BPSO">BPSO</option>
                            <option value="Lupon / LISO">Lupon / LISO</option>
                            <option value="Lupon Clerk">Lupon Clerk</option>
                            <option value="Summons Server">Summons Server</option>
                            <option value="Administrator">Administrator</option>
                            <option value="Super Administrator">Super Administrator</option>
                            <option value="System">System</option>
                        </select>
                        <select id="atModuleFilter" class="at-select" aria-label="Filter by module">
                            <option value="all">All Modules</option>
                        </select>
                        <input type="date" id="atDateFrom" class="at-input" aria-label="From date">
                        <input type="date" id="atDateTo" class="at-input" aria-label="To date">
                    </div>

                    <div class="at-control-group">
                        <input type="search" id="atSearchInput" class="at-input" placeholder="Search actor, action, table, ref #..." style="min-width:250px;">
                        <button type="button" id="atBtnResetFilters" class="at-btn">Reset</button>
                    </div>
                </div>

                <div class="at-table-wrap">
                    <table class="at-table">
                        <thead>
                            <tr>
                                <th>Time</th>
                                <th>Role</th>
                                <th>Actor</th>
                                <th>Action</th>
                                <th>Ref #</th>
                                <th>Details</th>
                            </tr>
                        </thead>
                        <tbody id="atTableBody">
                            <tr><td colspan="6" style="text-align:center; color:#64748b; padding:26px;">Loading immutable audit records...</td></tr>
                        </tbody>
                    </table>
                </div>

                <div class="at-pagination">
                    <div id="atPaginationSummary">Showing 0 records</div>
                    <div class="at-control-group">
                        <button type="button" id="atBtnPrev" class="at-btn">← Previous</button>
                        <span id="atPageIndicator" style="font-weight:700;">Page 1 of 1</span>
                        <button type="button" id="atBtnNext" class="at-btn">Next →</button>
                    </div>
                </div>
            </section>
        </div>
    </div>
</div>

<div class="at-modal-backdrop" id="atDetailModal" role="dialog" aria-modal="true" aria-labelledby="atModalTitle">
    <div class="at-modal-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
            <h3 id="atModalTitle" style="margin:0; font-size:1.05rem; color:#0f172a;">Audit Entry Details</h3>
            <button type="button" class="at-btn" onclick="document.getElementById('atDetailModal').style.display='none'">Close</button>
        </div>
        <div id="atModalBody"></div>
    </div>
</div>

<script>
(() => {
    'use strict';
    const API_URL = '../../../backend/api/reports/audit-trail.php';
    const el = (id) => document.getElementById(id);
    const esc = (v) => String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

    let currentPage = 1;
    let totalPages = 1;
    let modulesPopulated = false;
    let entriesCache = [];
    let searchTimer = null;

    function roleClass(role) {
        const r = String(role || '').toLowerCase();
        if (r.includes('resident')) return 'role-resident';
        if (r.includes('bpso')) return 'role-bpso';
        if (r.includes('lupon / liso') || r.includes('liso') || r.includes('lupon member')) return 'role-liso';
        if (r.includes('clerk')) return 'role-clerk';
        if (r.includes('server')) return 'role-server';
        if (r.includes('admin')) return 'role-admin';
        return '';
    }

    function buildParams(extra = {}) {
        const p = new URLSearchParams();
        p.set('role', el('atRoleFilter')?.value || 'all');
        p.set('module', el('atModuleFilter')?.value || 'all');
        p.set('date_from', el('atDateFrom')?.value || '');
        p.set('date_to', el('atDateTo')?.value || '');
        p.set('q', (el('atSearchInput')?.value || '').trim());
        p.set('page', String(currentPage));
        p.set('per_page', '25');
        Object.entries(extra).forEach(([k, v]) => p.set(k, String(v)));
        return p;
    }

    async function loadLogs(verifyChain = false) {
        const tbody = el('atTableBody');
        try {
            const params = buildParams(verifyChain ? { verify_chain: '1' } : {});
            const res = await fetch(`${API_URL}?${params.toString()}&_t=${Date.now()}`, { cache: 'no-store' });
            const json = await res.json();
            if (!res.ok || !json.success) {
                throw new Error(json.message || 'Unable to load System Audit Trail.');
            }

            if (!modulesPopulated && Array.isArray(json.facets?.modules)) {
                const modSel = el('atModuleFilter');
                json.facets.modules.forEach((m) => {
                    const opt = document.createElement('option');
                    opt.value = m;
                    opt.textContent = m;
                    modSel.appendChild(opt);
                });
                modulesPopulated = true;
            }

            if (json.chain_integrity) {
                const c = json.chain_integrity;
                const badge = el('atChainBadge');
                badge.className = `at-chain-badge ${c.valid ? 'is-valid' : 'is-invalid'}`;
                badge.textContent = c.valid
                    ? `Hash Chain Verified (${c.checked} chained logs)`
                    : `Integrity Warning at #${c.broken_audit_id}`;
            }

            const entries = Array.isArray(json.entries) ? json.entries : [];
            entriesCache = entries;
            const blockedAttempts = Number(json.security_summary?.blocked_attempts || 0);
            el('atSecurityBadge').textContent = `Blocked DB attempts: ${blockedAttempts}`;
            const pg = json.pagination || {};
            currentPage = pg.current_page || 1;
            totalPages = pg.total_pages || 1;

            el('atPageIndicator').textContent = `Page ${currentPage} of ${totalPages}`;
            el('atPaginationSummary').textContent = `Showing ${entries.length} of ${pg.total_records ?? entries.length} matching records (${pg.total_all_logs ?? 0} total immutable logs)`;
            el('atBtnPrev').disabled = currentPage <= 1;
            el('atBtnNext').disabled = currentPage >= totalPages;

            if (!entries.length) {
                tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; color:#64748b; padding:26px;">No audit trail entries match your current filter.</td></tr>';
                return;
            }

            tbody.innerHTML = entries.map((row, idx) => {
                const hasDiff = Boolean(row.before_state || row.after_state);
                return `
                    <tr class="${row.source_type === 'security' ? 'is-security-event' : ''}">
                        <td style="white-space:nowrap;">
                            <div style="font-weight:700; color:#0f172a;">${esc(row.time_formatted || row.audit_date)}</div>
                            <div style="font-size:0.74rem; color:#64748b;">${esc(row.date_formatted)}</div>
                        </td>
                        <td><span class="at-role-pill ${roleClass(row.role_name)}">${esc(row.role_name)}</span></td>
                        <td>
                            <div style="font-weight:700; color:#0f172a;">${esc(row.actor_name)}</div>
                            ${row.actor_username ? `<div style="font-size:0.74rem; color:#64748b;">@${esc(row.actor_username)}</div>` : ''}
                        </td>
                        <td>
                            <div style="font-weight:700; color:#0f172a;">${esc(row.action)}${row.source_type === 'security' ? '<span class="at-blocked-pill">Blocked</span>' : ''}</div>
                            <div style="font-size:0.75rem; color:#64748b;">Module: ${esc(row.module_name)}</div>
                        </td>
                        <td style="white-space:nowrap;"><code>${esc(row.reference)}</code></td>
                        <td>
                            <div style="font-size:0.82rem; color:#334155; max-width:340px;">${esc(row.details)}</div>
                            ${hasDiff ? `<button type="button" class="at-btn" style="padding:2px 8px; font-size:0.74rem; margin-top:4px;" onclick="window.__atInspect(${idx})">View State</button>` : ''}
                        </td>
                    </tr>
                `;
            }).join('');
        } catch (err) {
            tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; color:#b91c1c; padding:26px;">${esc(err.message || 'Unable to load audit trail.')}</td></tr>`;
        }
    }

    window.__atInspect = (idx) => {
        const row = entriesCache[idx];
        if (!row) return;
        const body = el('atModalBody');
        const fmt = (val) => val ? JSON.stringify(val, null, 2) : '— None recorded —';
        body.innerHTML = `
            <div style="font-size:0.84rem; color:#475569; margin-bottom:12px;">
                <strong>Log ${esc(row.audit_id)}</strong> · ${esc(row.audit_date)} · Actor: <strong>${esc(row.actor_name)}</strong> (${esc(row.role_name)}) · IP/Host: <code>${esc(row.ip_address || 'N/A')}</code>
            </div>
            <div style="margin-bottom:10px;">
                <strong style="font-size:0.82rem;">Action:</strong> ${esc(row.action)} <span style="color:#64748b;">(${esc(row.module_name)} · Ref ${esc(row.reference)})</span>
            </div>
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:12px;">
                <div>
                    <strong style="font-size:0.8rem; color:#475569;">Before State</strong>
                    <pre class="at-pre">${esc(fmt(row.before_state))}</pre>
                </div>
                <div>
                    <strong style="font-size:0.8rem; color:#15803d;">After State</strong>
                    <pre class="at-pre">${esc(fmt(row.after_state))}</pre>
                </div>
            </div>
        `;
        el('atDetailModal').style.display = 'flex';
    };

    document.addEventListener('DOMContentLoaded', () => {
        loadLogs(false);

        ['atRoleFilter', 'atModuleFilter', 'atDateFrom', 'atDateTo'].forEach((id) => {
            el(id)?.addEventListener('change', () => {
                currentPage = 1;
                loadLogs(false);
            });
        });

        el('atSearchInput')?.addEventListener('input', () => {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(() => {
                currentPage = 1;
                loadLogs(false);
            }, 250);
        });

        el('atBtnResetFilters')?.addEventListener('click', () => {
            el('atRoleFilter').value = 'all';
            el('atModuleFilter').value = 'all';
            el('atDateFrom').value = '';
            el('atDateTo').value = '';
            el('atSearchInput').value = '';
            currentPage = 1;
            loadLogs(false);
        });

        el('atBtnPrev')?.addEventListener('click', () => {
            if (currentPage > 1) { currentPage--; loadLogs(false); }
        });
        el('atBtnNext')?.addEventListener('click', () => {
            if (currentPage < totalPages) { currentPage++; loadLogs(false); }
        });

        el('atBtnVerifyChain')?.addEventListener('click', () => loadLogs(true));
        el('atBtnExportCsv')?.addEventListener('click', () => {
            const p = buildParams({ format: 'csv' });
            window.location.href = `${API_URL}?${p.toString()}`;
        });
    });
})();
</script>

<?php include '../../layouts/footer.php'; ?>
