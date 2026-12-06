<?php
require_once __DIR__ . '/../../backend/middleware/rbac.php';
$roleId = (int) ($_SESSION['role_id'] ?? 0);
$roleName = agapGetRoleName(isset($db) && $db instanceof PDO ? $db : null);
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '';
$normalizedPath = str_replace('\\', '/', $requestPath);
$pathSegments = array_values(array_filter(explode('/', $normalizedPath), static fn($seg) => $seg !== ''));
$currentFile = !empty($pathSegments) ? end($pathSegments) : '';
$currentDir = count($pathSegments) >= 2 ? $pathSegments[count($pathSegments) - 2] : '';

$isActive = static function (array $pages, ?string $dir = null) use ($currentFile, $currentDir): string {
    if ($dir !== null && $currentDir !== $dir) {
        return '';
    }
    return in_array($currentFile, $pages, true) ? ' class="is-active" aria-current="page"' : '';
};
$isGroupActive = static function (array $dirs, array $pages = []) use ($currentFile, $currentDir): bool {
    if (!empty($dirs) && in_array($currentDir, $dirs, true)) {
        return true;
    }
    return !empty($pages) && in_array($currentFile, $pages, true);
};
$dashboardLink = match (true) {
    $roleName === 'Resident' => '../resident/dashboard.php',
    $roleName === 'BPSO' => '../dashboard/bpso-dashboard.php',
    in_array($roleName, ['Barangay Secretary', 'Secretary'], true) => '../dashboard/secretary-dashboard.php',
    default => ([1 => '../dashboard/admin-dashboard.php', 2 => '../dashboard/clerk-dashboard.php', 3 => '../dashboard/lupon-dashboard.php', 4 => '../dashboard/server-dashboard.php'][$roleId] ?? '../auth/login.php'),
};
$isSecretarySidebar = in_array($roleName, ['Barangay Secretary', 'Secretary'], true);
$secretaryUnreadBadge = 0;
if ($isSecretarySidebar && isset($_SESSION['user_id']) && isset($db) && $db instanceof PDO) {
    try {
        $secNotifStmt = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $secNotifStmt->execute([(int) $_SESSION['user_id']]);
        $secretaryUnreadBadge = (int) ($secNotifStmt->fetchColumn() ?: 0);
    } catch (Throwable $secEx) {
        $secretaryUnreadBadge = 0;
    }
}
?>
<aside class="sidebar" id="appSidebar">
    <div class="sidebar-brand">
        <div class="sidebar-brand-main">
            <img class="brand-mark" src="../../assets/images/tumana_logo.jpg" alt="Barangay Tumana seal">
            <div class="sidebar-brand-text"><strong>AGAP</strong><span>Case Management</span></div>
        </div>     
    </div>
    <nav class="sidebar-nav" aria-label="Main navigation">
        <?php
        $isResidentSidebar = ($roleId === 5 || $roleName === 'Resident');
        $residentComplaintCount = 0;
        if ($isResidentSidebar && isset($_SESSION['user_id']) && isset($db) && $db instanceof PDO) {
            try {
                $rcStmt = $db->prepare('SELECT COUNT(*) FROM complaints WHERE submitted_by = ? AND is_draft = 0 AND deleted_at IS NULL');
                $rcStmt->execute([(int) $_SESSION['user_id']]);
                $residentComplaintCount = (int) $rcStmt->fetchColumn();
            } catch (Throwable $rcEx) {
                $residentComplaintCount = 0;
            }
        }
        ?>
        <details class="nav-group" open data-nav-group="workspace">
            <summary>Workspace</summary>
            <div class="nav-group-links">
                <a href="<?php echo $dashboardLink; ?>"<?php echo $isActive(['admin-dashboard.php', 'clerk-dashboard.php', 'lupon-dashboard.php', 'server-dashboard.php', 'bpso-dashboard.php', 'secretary-dashboard.php', 'dashboard.php'], $isResidentSidebar ? 'resident' : 'dashboard'); ?> title="Dashboard">
                    <span class="nav-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9" rx="1"></rect><rect x="14" y="3" width="7" height="5" rx="1"></rect><rect x="14" y="12" width="7" height="9" rx="1"></rect><rect x="3" y="16" width="7" height="5" rx="1"></rect></svg>
                    </span>
                    <span class="nav-link-label">Dashboard</span>
                </a>
                <a href="../notifications/inbox.php"<?php echo $isActive(['inbox.php'], 'notifications'); ?> title="Notifications">
                    <span class="nav-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
                    </span>
                    <span class="nav-link-label">Notifications</span>
                    <?php if ($isSecretarySidebar): ?>
                        <span style="margin-left:auto; font-size:0.72rem; font-weight:700; padding:1px 7px; border-radius:999px; background:#e2e8f0; color:#334155;"><?= $secretaryUnreadBadge ?></span>
                    <?php endif; ?>
                </a>
            </div>
        </details>

        <?php if ($isResidentSidebar): ?>
            <details class="nav-group" open data-nav-group="case-management">
                <summary>Case management</summary>
                <div class="nav-group-links">
                    <a href="../resident/dashboard.php#my-concerns"<?php echo $isActive(['complaint.php', 'complaint-create.php'], null); ?> title="Complaints">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
                        </span>
                        <span class="nav-link-label">Complaints</span>
                        <?php if ($residentComplaintCount > 0): ?>
                            <span style="margin-left:auto; font-size:0.72rem; font-weight:700; padding:1px 7px; border-radius:999px; background:#e2e8f0; color:#334155;"><?= $residentComplaintCount ?></span>
                        <?php endif; ?>
                    </a>
                </div>
            </details>
        <?php endif; ?>

        <?php if ($roleName === 'BPSO'): ?>
            <?php
            $bpsoPendingBadge = 0;
            $bpsoUnverifiedResidentsBadge = 0;
            if (isset($db) && $db instanceof PDO) {
                try {
                    $bpStmt = $db->query("SELECT COUNT(*) FROM complaints WHERE is_draft = 0 AND deleted_at IS NULL AND bpso_status IN ('Pending BPSO Review', 'Needs Clarification')");
                    $bpsoPendingBadge = (int) ($bpStmt ? $bpStmt->fetchColumn() : 0);
                } catch (Throwable $bpEx) {
                    $bpsoPendingBadge = 0;
                }
                try {
                    $rvStmt = $db->query("SELECT COUNT(*) FROM users u INNER JOIN roles r ON r.role_id = u.role_id LEFT JOIN resident_user_profiles p ON p.user_id = u.user_id LEFT JOIN residents res ON res.resident_id = p.resident_id WHERE r.role_name = 'Resident' AND COALESCE(res.residency_verified, 0) = 0");
                    $bpsoUnverifiedResidentsBadge = (int) ($rvStmt ? $rvStmt->fetchColumn() : 0);
                } catch (Throwable $rvEx) {
                    $bpsoUnverifiedResidentsBadge = 0;
                }
            }
            ?>
            <details class="nav-group" open data-nav-group="case-management">
                <summary>Case management</summary>
                <div class="nav-group-links">
                    <a href="../complaints/bpso-validation-queue.php"<?php echo $isActive(['bpso-validation-queue.php', 'bpso-validation-details.php', 'complaint-details.php', 'complaint-create.php', 'add-complaint.php'], 'complaints'); ?> title="Blotter">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
                        </span>
                        <span class="nav-link-label">Blotter</span>
                        <?php if ($bpsoPendingBadge > 0): ?>
                            <span style="margin-left:auto; font-size:0.72rem; font-weight:700; padding:1px 7px; border-radius:999px; background:#e2e8f0; color:#334155;"><?= $bpsoPendingBadge ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="../users/user-list.php?tab=residents"<?php echo $isActive(['user-list.php', 'resident-verification.php'], 'users'); ?> title="Resident Verification">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="m16 11 2 2 4-4"></path></svg>
                        </span>
                        <span class="nav-link-label">Resident Verification</span>
                        <?php if ($bpsoUnverifiedResidentsBadge > 0): ?>
                            <span style="margin-left:auto; font-size:0.72rem; font-weight:700; padding:1px 7px; border-radius:999px; background:#fef3c7; color:#92400e;"><?= $bpsoUnverifiedResidentsBadge ?></span>
                        <?php endif; ?>
                    </a>
                </div>
            </details>
        <?php endif; ?>

        <?php if ($isSecretarySidebar): ?>
            <details class="nav-group" open data-nav-group="operations">
                <summary>Operations</summary>
                <div class="nav-group-links">
                    <a href="../reports/report-list.php"<?php echo $isActive(['report-list.php'], 'reports'); ?> title="LTIA &amp; Transmittals">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"></path><path d="M18 17V9"></path><path d="M13 17V5"></path><path d="M8 17v-3"></path></svg>
                        </span>
                        <span class="nav-link-label">LTIA &amp; Transmittals</span>
                    </a>
                </div>
            </details>
            <details class="nav-group" open data-nav-group="administration">
                <summary>Administration</summary>
                <div class="nav-group-links">
                    <a href="../users/user-list.php?tab=residents"<?php echo $isActive(['user-list.php', 'resident-verification.php'], 'users'); ?> title="Resident Verification">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="m16 11 2 2 4-4"></path></svg>
                        </span>
                        <span class="nav-link-label">Resident Verification</span>
                    </a>
                    <a href="../users/resident-antispam.php"<?php echo $isActive(['resident-antispam.php'], 'users'); ?> title="Resident Anti-Spam">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
                        </span>
                        <span class="nav-link-label">Resident Anti-Spam</span>
                    </a>
                    <a href="../settings/index.php"<?php echo $isActive(['index.php'], 'settings'); ?> title="Settings">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        </span>
                        <span class="nav-link-label">Settings</span>
                    </a>
                </div>
            </details>
        <?php endif; ?>

        <?php if (in_array($roleId, [1, 2], true)): ?>
            <?php
            $isClerkNav = ($roleId === 2 || $roleName === 'Lupon Clerk');
            ?>
            <details class="nav-group"<?php echo $isGroupActive(['paanyaya', 'complaints', 'cases']) ? ' open' : ''; ?> data-nav-group="case-management">
                <summary>Case management</summary>
                <div class="nav-group-links">
                    <?php $isPaanyayaNavActive = ($currentDir === 'paanyaya' && in_array($currentFile, ['index.php', 'stage.php'], true)) || in_array($currentFile, ['paanyaya-letter.php', 'paanyaya-dialogue.php'], true); ?>
                    <a href="../paanyaya/index.php"<?php echo $isPaanyayaNavActive ? ' class="is-active" aria-current="page"' : ''; ?> title="Paanyaya">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"></path><polyline points="22,6 12,13 2,6"></polyline></svg>
                        </span>
                        <span class="nav-link-label">Paanyaya</span>
                    </a>
                    <a href="../complaints/complaint-list.php"<?php echo $isActive(['complaint-list.php', 'complaint-create.php', 'add-complaint.php', 'complaint-details.php'], 'complaints'); ?> title="Complaints">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="12" y1="18" x2="12.01" y2="18"></line><line x1="12" y1="11" x2="12" y2="15"></line></svg>
                        </span>
                        <span class="nav-link-label">Complaints</span>
                    </a>
                </div>
            </details>
            <details class="nav-group"<?php echo $isGroupActive(['gps'], ['report-list.php']) ? ' open' : ''; ?> data-nav-group="operations">
                <summary>Operations</summary>
                <div class="nav-group-links">
                    <?php if (!$isClerkNav): ?>
                        <a href="../gps/proof-service.php"<?php echo $isActive(['proof-service.php'], 'gps'); ?> title="Proof of service">
                            <span class="nav-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s-8-4.5-8-11.8A8 8 0 0 1 12 2a8 8 0 0 1 8 8.2c0 7.3-8 11.8-8 11.8z"></path><path d="m9 10 2 2 4-4"></path></svg>
                            </span>
                            <span class="nav-link-label">Proof of service</span>
                        </a>
                    <?php endif; ?>
                    <?php if (in_array($roleId, [1, 2], true) || in_array($roleName, ['Administrator', 'Lupon Clerk'], true)): ?>
                        <a href="../reports/report-list.php"<?php echo $isActive(['report-list.php'], 'reports'); ?> title="LTIA &amp; DILG Reports">
                            <span class="nav-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"></path><path d="M18 17V9"></path><path d="M13 17V5"></path><path d="M8 17v-3"></path></svg>
                            </span>
                            <span class="nav-link-label">LTIA &amp; Transmittals</span>
                        </a>
                    <?php endif; ?>
                </div>
            </details>
        <?php endif; ?>

        <?php if ($roleId === 3 || $roleName === 'Lupon Member'): ?>
            <?php
            $luponPendingCount = 0;
            if (isset($_SESSION['user_id']) && isset($db) && $db instanceof PDO) {
                try {
                    $lpStmt = $db->prepare("
                        SELECT COUNT(*)
                        FROM complaints c
                        WHERE (c.liso_assigned_to = ? OR c.liso_assigned_to IS NULL)
                          AND c.deleted_at IS NULL
                          AND c.is_draft = 0
                          AND c.status IN ('Submitted', 'Filed', 'Under Review')
                          AND COALESCE(c.bpso_status, 'Endorsed to LISO') = 'Endorsed to LISO'
                          AND c.screening_decision IN ('Pending', 'Needs Information')
                          AND NOT EXISTS (SELECT 1 FROM cases cs WHERE cs.complaint_id = c.complaint_id)
                    ");
                    $lpStmt->execute([(int) $_SESSION['user_id']]);
                    $luponPendingCount = (int) $lpStmt->fetchColumn();
                } catch (Throwable $lpEx) {
                    $luponPendingCount = 0;
                }
            }
            ?>
            <details class="nav-group" open data-nav-group="case-management">
                <summary>Case management</summary>
                <div class="nav-group-links">
                    <a href="../complaints/liso-completed-screenings.php"<?php echo $isActive(['liso-completed-screenings.php', 'liso-screening-summary.php', 'liso-screening.php'], 'complaints'); ?> title="Cases and assignments">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m16 16 3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1Z"></path><path d="m2 16 3-8 3 8c-.87.65-1.92 1-3 1s-2.13-.35-3-1Z"></path><path d="M7 21h10"></path><path d="M12 3v18"></path><path d="M3 7h2c2 0 5-1 7-2 2 1 5 2 7 2h2"></path></svg>
                        </span>
                        <span class="nav-link-label">Cases and assignments</span>
                        <?php if ($luponPendingCount > 0): ?>
                            <span style="margin-left:auto; font-size:0.72rem; font-weight:700; padding:1px 7px; border-radius:999px; background:#e2e8f0; color:#334155;"><?= $luponPendingCount ?></span>
                        <?php endif; ?>
                    </a>
                </div>
            </details>
        <?php endif; ?>

        <?php if ($roleId === 4): ?>
            <details class="nav-group" open data-nav-group="field-service">
                <summary>Operations</summary>
                <div class="nav-group-links">
                    <a href="../gps/proof-service.php"<?php echo $isActive(['proof-service.php'], 'gps'); ?> title="Proof of service">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s-8-4.5-8-11.8A8 8 0 0 1 12 2a8 8 0 0 1 8 8.2c0 7.3-8 11.8-8 11.8z"></path><path d="m9 10 2 2 4-4"></path></svg>
                        </span>
                        <span class="nav-link-label">Proof of service</span>
                    </a>
                </div>
            </details>
        <?php endif; ?>

        <?php if (in_array($roleId, [1, 2], true)): ?>
            <details class="nav-group"<?php echo $isGroupActive(['users', 'settings'], ['audit-trail.php']) ? ' open' : ''; ?> data-nav-group="administration">
                <summary>Administration</summary>
                <div class="nav-group-links">
                    <?php if ($roleId === 1 || in_array($roleName, ['Super Administrator', 'Administrator', 'Secretary'], true)): ?>
                        <?php
                        $isAdminNav = ($roleId === 1 || in_array($roleName, ['Administrator', 'Super Administrator'], true));
                        $usersNavHref = $isAdminNav ? '../users/user-list.php' : '../users/user-list.php?tab=residents';
                        $usersNavLabel = $isAdminNav ? 'Users & Residents' : 'Resident Verification';
                        ?>
                        <a href="<?php echo $usersNavHref; ?>"<?php echo $isActive(['user-list.php', 'resident-verification.php'], 'users'); ?> title="<?php echo htmlspecialchars($usersNavLabel, ENT_QUOTES, 'UTF-8'); ?>">
                            <span class="nav-icon" aria-hidden="true">
                                <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M22 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                            </span>
                            <span class="nav-link-label"><?php echo htmlspecialchars($usersNavLabel, ENT_QUOTES, 'UTF-8'); ?></span>
                        </a>
                        <?php if ($isAdminNav): ?>
                            <a href="../users/resident-antispam.php"<?php echo $isActive(['resident-antispam.php'], 'users'); ?> title="Resident Anti-Spam">
                                <span class="nav-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg>
                                </span>
                                <span class="nav-link-label">Resident Anti-Spam</span>
                            </a>
                            <a href="../reports/audit-trail.php"<?php echo $isActive(['audit-trail.php'], 'reports'); ?> title="System Audit Trail">
                                <span class="nav-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
                                </span>
                                <span class="nav-link-label">System Audit Trail</span>
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                    <a href="../settings/index.php"<?php echo $isActive(['index.php'], 'settings'); ?> title="Settings">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        </span>
                        <span class="nav-link-label">Settings</span>
                    </a>
                </div>
            </details>
        <?php else: ?>
            <?php $isUnifiedPersonalAdmin = ($isResidentSidebar || $roleId === 3 || $roleName === 'Lupon Member' || $roleId === 4 || $roleName === 'Summons Server' || $roleName === 'BPSO'); ?>
            <?php if (!$isSecretarySidebar): ?>
            <details class="nav-group" open data-nav-group="personal">
                <summary><?php echo $isUnifiedPersonalAdmin ? 'Administration' : 'Personal'; ?></summary>
                <div class="nav-group-links">
                    <a href="../settings/index.php?tab=profile"<?php echo $isActive(['index.php'], 'settings'); ?> title="Settings">
                        <span class="nav-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                        </span>
                        <span class="nav-link-label"><?php echo $isUnifiedPersonalAdmin ? 'Settings' : 'Account Settings'; ?></span>
                    </a>
                </div>
            </details>
            <?php endif; ?>
        <?php endif; ?>
    </nav>
</aside>
