<?php
$roleNames = [1 => 'Administrator', 2 => 'Lupon Clerk', 3 => 'Lupon Member', 4 => 'Summons Server', 5 => 'Resident', 12 => 'Super Administrator', 41 => 'BPSO'];
$navRoleId = (int) ($_SESSION['role_id'] ?? 0);
$sessionNavRole = trim((string) ($_SESSION['role_name'] ?? ''));
$isResidentNav = ($sessionNavRole === 'Resident' || $navRoleId === 5);
$roleName = $sessionNavRole !== '' ? $sessionNavRole : ($roleNames[$navRoleId] ?? ($isResidentNav ? 'Resident' : 'Staff Member'));
$navSettingsHref = $isResidentNav || !(in_array($navRoleId, [1, 2], true) || in_array($roleName, ['Administrator', 'Super Administrator', 'Lupon Clerk', 'Barangay Secretary', 'Secretary'], true))
    ? '../settings/index.php?tab=profile'
    : '../settings/index.php';
?>
<nav class="navbar">
    <button class="nav-menu-toggle" type="button" aria-label="Toggle navigation" data-tl-aria-label="Buksan o isara ang nabigasyon" aria-expanded="false" data-sidebar-toggle title="Toggle navigation" data-tl-title="Buksan o isara ang nabigasyon">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
            <line x1="3" y1="12" x2="21" y2="12"></line>
            <line x1="3" y1="6" x2="21" y2="6"></line>
            <line x1="3" y1="18" x2="21" y2="18"></line>
        </svg>
    </button>
    <?php if ($isResidentNav): ?>
        <div class="navbar-context"><span class="navbar-eyebrow">Barangay Tumana</span><span class="navbar-title">Katarungang Pambarangay</span></div>
        <form class="navbar-search" id="globalNavSearchForm" action="../resident/dashboard.php" method="get" role="search">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><path d="m21 21-4.3-4.3"></path></svg>
            <input type="search" id="globalNavSearchInput" name="q" placeholder="Maghanap ng Kaso #, Sumbong, o Panig..." data-en-placeholder="Search Case #, Complaint, or Party..." aria-label="Maghanap ng mga sumbong at kaso" data-en-aria-label="Search complaints and cases" autocomplete="off">
        </form>
    <?php else: ?>
        <div class="navbar-context"><span class="navbar-eyebrow">Barangay Tumana</span><span class="navbar-title">Katarungang Pambarangay</span></div>
        <form class="navbar-search" id="globalNavSearchForm" action="<?php echo $roleName === 'BPSO' ? '../complaints/bpso-validation-queue.php' : (($roleName === 'Lupon Member' || $navRoleId === 3) ? '../complaints/liso-completed-screenings.php' : '../complaints/complaint-list.php'); ?>" method="get" role="search">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="8"></circle><path d="m21 21-4.3-4.3"></path></svg>
            <input type="search" id="globalNavSearchInput" name="q" placeholder="Search Case #, Complaint, or Party..." data-tl-placeholder="Maghanap ng Kaso #, Reklamo, o Panig..." aria-label="Search complaints and cases" data-tl-aria-label="Maghanap ng mga reklamo at kaso" autocomplete="off">
        </form>
    <?php endif; ?>
    <div class="navbar-right">
        <?php if (!$isResidentNav): ?>
        <!-- Global Offline / Cloud Sync Status Pill (Approach 1: IndexedDB + Azure Sync) -->
        <button type="button" class="nav-sync-pill" id="navOfflineSyncBtn" data-sync-state="online" data-agap-no-lock="1" title="Local &amp; Cloud Sync Queue" data-tl-title="Talaan ng Lokal at Cloud Sync" aria-label="Open Local &amp; Cloud Sync Queue" data-tl-aria-label="Buksan ang talaan ng Lokal at Cloud Sync">
            <span class="sync-dot" aria-hidden="true"></span>
            <span class="sync-label-full" id="navOfflineSyncText" data-en="Cloud Synced" data-tl="Naka-sync sa Cloud">Cloud Synced</span>
        </button>
        <?php endif; ?>

        <!-- Global UI Language Switch Toggle (English / Tagalog) -->
        <div class="lang-switch-wrapper" id="langSwitchWrapper">
            <button type="button" class="lang-switch-btn" id="langSwitchToggle" onclick="toggleAppLanguage()" aria-label="Switch language between English and Tagalog" data-en-aria-label="Switch language between English and Tagalog" data-tl-aria-label="Palitan ang wika sa Tagalog o English" title="<?= $isResidentNav ? 'Kasalukuyang Wika: Tagalog (I-click para mag-English)' : 'Current Language: English (Click for Tagalog)' ?>" data-en-title="Current Language: English (Click for Tagalog)" data-tl-title="Kasalukuyang Wika: Tagalog (I-click para mag-English)">
                <?php if ($isResidentNav): ?>
                    <span class="lang-pill lang-tl active" id="langPillTl">TL</span>
                    <span class="lang-separator">|</span>
                    <span class="lang-pill lang-en" id="langPillEn">EN</span>
                <?php else: ?>
                    <span class="lang-pill lang-en active" id="langPillEn">EN</span>
                    <span class="lang-separator">|</span>
                    <span class="lang-pill lang-tl" id="langPillTl">TL</span>
                <?php endif; ?>
            </button>
        </div>


        <!-- Modern Notification Popover Trigger (Inspiration from Modern App Header) -->
        <div class="nav-notification-wrapper" id="navNotificationWrapper"<?= $isResidentNav ? ' data-resident="1"' : '' ?>>
            <button type="button" class="nav-bell-btn" id="navBellBtn" aria-label="<?= $isResidentNav ? 'Buksan ang mga abiso' : 'Open notifications' ?>" data-en-aria-label="Open notifications" data-tl-aria-label="Buksan ang mga abiso" aria-expanded="false" title="<?= $isResidentNav ? 'Mga Abiso' : 'Notifications' ?>" data-en-title="Notifications" data-tl-title="Mga Abiso" onclick="toggleNotificationPopover(event)">
                <svg class="nav-bell-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
                <span class="nav-bell-badge" id="navBellBadge" style="display: none;"></span>
            </button>

            <!-- Dropdown Popover Card -->
            <div class="nav-notification-popover" id="navNotificationPopover" style="display: none;" role="dialog" aria-label="<?= $isResidentNav ? 'Listahan ng mga Abiso' : 'Notifications Dropdown' ?>" data-en-aria-label="Notifications Dropdown" data-tl-aria-label="Listahan ng mga Abiso">
                <!-- Header -->
                <div class="nav-popover-header">
                    <div class="nav-popover-title-row">
                        <span class="nav-popover-title" data-en="Notifications" data-tl="Mga Abiso"><?= $isResidentNav ? 'Mga Abiso' : 'Notifications' ?></span>
                        <button type="button" class="nav-popover-markall" id="popoverMarkAllBtn" data-en="Mark all as read" data-tl="Markahan lahat bilang nabasa" onclick="markAllAsReadFromPopover(event)"><?= $isResidentNav ? 'Markahan lahat bilang nabasa' : 'Mark all as read' ?></button>
                    </div>
                    <!-- Tabs -->
                    <div class="nav-popover-tabs" role="tablist">
                        <button type="button" class="nav-tab-btn active" data-tab="all" onclick="setPopoverTab('all', event)">
                            <span data-en="All" data-tl="Lahat"><?= $isResidentNav ? 'Lahat' : 'All' ?></span> <span class="nav-tab-count" id="popoverCountAll">0</span>
                        </button>
                        <button type="button" class="nav-tab-btn" data-tab="urgent" onclick="setPopoverTab('urgent', event)">
                            <span data-en="Urgent" data-tl="Agaran"><?= $isResidentNav ? 'Agaran' : 'Urgent' ?></span> <span class="nav-tab-count" id="popoverCountUrgent">0</span>
                        </button>
                        <button type="button" class="nav-tab-btn" data-tab="warning" onclick="setPopoverTab('warning', event)">
                            <span data-en="<?= $isResidentNav ? 'Updates' : 'Deadlines' ?>" data-tl="<?= $isResidentNav ? 'Mga Update' : 'Mga Takdang Panahon' ?>"><?= $isResidentNav ? 'Mga Update' : 'Deadlines' ?></span> <span class="nav-tab-count" id="popoverCountWarning">0</span>
                        </button>
                        <?php if (!$isResidentNav): ?>
                            <a href="../notifications/inbox.php" class="nav-tab-icon-link" title="Full Notifications Center" data-tl-title="Kumpletong Sentro ng mga Abiso" aria-label="Full Notifications Center" data-tl-aria-label="Kumpletong Sentro ng mga Abiso">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Scrollable Item List -->
                <div class="nav-popover-list" id="navPopoverList">
                    <div class="nav-popover-loading" data-en="Loading notifications..." data-tl="Kinukuha ang mga abiso..."><?= $isResidentNav ? 'Kinukuha ang mga abiso...' : 'Loading notifications...' ?></div>
                </div>

                <!-- Footer -->
                <?php if (!$isResidentNav): ?>
                    <div class="nav-popover-footer">
                        <a href="../notifications/inbox.php" class="nav-popover-viewall">
                            <span data-en="View all in Notifications Inbox" data-tl="Tingnan lahat sa Inbox ng mga Abiso">View all in Notifications Inbox</span> &rarr;
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($isResidentNav): ?>
            <a href="<?php echo htmlspecialchars($navSettingsHref, ENT_QUOTES, 'UTF-8'); ?>" class="nav-bell-btn" title="Mga Setting ng Account" data-en-title="Account Settings" aria-label="Mga Setting ng Account" data-en-aria-label="Account Settings">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="3"></circle>
                    <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
                </svg>
            </a>
        <?php endif; ?>

        <?php
            $navDisplayUser = trim((string) ($_SESSION['full_name'] ?? $_SESSION['username'] ?? ($isResidentNav ? 'Residente' : 'User')));
            $navParts = preg_split('/\s+/', $navDisplayUser) ?: ['U'];
            $navInitials = strtoupper(substr($navParts[0] ?? 'U', 0, 1) . (isset($navParts[1]) ? substr($navParts[1], 0, 1) : ''));
        ?>
        <div class="navbar-user-chip">
            <span class="navbar-avatar" aria-hidden="true"><?php echo htmlspecialchars($navInitials, ENT_QUOTES, 'UTF-8'); ?></span>
            <div class="user-summary"><strong><?php echo htmlspecialchars($_SESSION['username'] ?? ($isResidentNav ? 'Residente' : 'User'), ENT_QUOTES, 'UTF-8'); ?></strong><?php if ($isResidentNav): ?><span data-en="Resident">Residente</span><?php else: ?><span><?php echo htmlspecialchars((string) $roleName, ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?></div>
        </div>
        <form id="globalLogoutForm" method="post" action="../../../backend/api/auth/logout.php" style="display: inline;">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(CsrfService::token(), ENT_QUOTES, 'UTF-8'); ?>">
            <button type="button" class="logout-btn" id="globalLogoutBtn" data-en="Sign out" data-tl="Mag-sign out"><?= $isResidentNav ? 'Mag-sign out' : 'Sign out' ?></button>
        </form>
    </div>
</nav>

<?php include __DIR__ . '/signout-modal.php'; ?>
