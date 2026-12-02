<?php
$safeCaptainName = htmlspecialchars($captainName ?? 'Punong Barangay', ENT_QUOTES, 'UTF-8');
$safeBarangayName = htmlspecialchars($barangayName ?? 'Barangay Tumana', ENT_QUOTES, 'UTF-8');
?>
<section class="admin-brief" aria-label="Administrator executive dashboard">
    <header class="admin-brief__page-head">
        <div>
            <h1>Admin Dashboard — <?php echo $safeCaptainName; ?></h1>
            <p>System-wide overview of <?php echo $safeBarangayName; ?> complaints, staff accounts, and audit logs.</p>
        </div>
        <a class="admin-brief__button admin-brief__button--primary" href="../users/user-list.php" data-guard-nav>Open Users &amp; Residents <span aria-hidden="true">→</span></a>
    </header>

    <section class="admin-brief__hero" aria-labelledby="executiveBriefTitle">
        <div class="admin-brief__hero-copy">
            <span class="admin-brief__eyebrow">Punong Barangay · Executive Briefing</span>
            <h2 id="executiveBriefTitle"><?php echo $safeCaptainName; ?> — Barangay Captain</h2>
            <p id="adminBriefFocus">Loading current mediation, endorsement, and settlement priorities…</p>
        </div>
        <div class="admin-brief__hero-actions">
            <a class="admin-brief__button admin-brief__button--green" href="../complaints/complaint-list.php?stage=mediation" data-guard-nav>Open Mediation &amp; Complaints <span aria-hidden="true">→</span></a>
            <a class="admin-brief__button" href="../reports/report-list.php" data-guard-nav>LTIA &amp; Transmittals</a>
        </div>
    </section>

    <p id="adminBriefMessage" class="admin-brief__message" role="status" aria-live="polite"></p>

    <section class="admin-brief__metrics" aria-label="Katarungang Pambarangay metrics">
        <article class="admin-brief__metric admin-brief__metric--blue admin-brief__metric--focus">
            <span>PB Mediation (You Preside)</span>
            <strong id="adminMetricMediation">—</strong>
            <small>Stage 1 · 15-day KP period</small>
        </article>
        <article class="admin-brief__metric admin-brief__metric--indigo">
            <span>Pangkat Conciliation</span>
            <strong id="adminMetricConciliation">—</strong>
            <small>Stage 2 · 3-member council</small>
        </article>
        <article class="admin-brief__metric admin-brief__metric--green">
            <span>Settled (KP Form 16)</span>
            <strong id="adminMetricSettled">—</strong>
            <small id="adminSettlementRate">Overall settlement rate</small>
        </article>
        <article class="admin-brief__metric admin-brief__metric--amber">
            <span>CFA / Court Endorsements</span>
            <strong id="adminMetricCfa">—</strong>
            <small>KP Form 20 / 20-A / 20-B</small>
        </article>
    </section>

    <div class="admin-brief__filters">
        <label>
            <span class="sr-only">Filter concerns and cases</span>
            <select id="adminCaseFilter">
                <option value="all">All Concerns &amp; Cases</option>
                <option value="mediation">PB Mediation</option>
                <option value="conciliation">Pangkat Conciliation</option>
                <option value="settled">Settled Cases</option>
                <option value="cfa">CFA / Court Endorsements</option>
            </select>
        </label>
        <label class="admin-brief__search">
            <svg class="admin-brief__search-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="11" cy="11" r="8"></circle>
                <path d="m21 21-4.3-4.3"></path>
            </svg>
            <input id="adminCaseSearch" type="search" autocomplete="off" placeholder="Search ref #, party, narrative…" aria-label="Search cases">
        </label>
    </div>

    <div class="admin-brief__content-grid">
        <main class="admin-brief__queues">
            <section class="admin-brief__panel admin-brief__panel--priority" aria-labelledby="priorityOneTitle">
                <header class="admin-brief__panel-head admin-brief__panel-head--stacked">
                    <div>
                        <h2 id="priorityOneTitle">Priority 1 — Mediation Hearings Presided by Punong Barangay <span id="priorityOneCount">(0)</span></h2>
                        <p>Cases escalated from Paanyaya awaiting your mediation &amp; settlement</p>
                    </div>
                    <div class="admin-brief__panel-actions">
                        <button type="button" id="adminRescheduleMediationBtn" class="admin-brief__button admin-brief__button--warning">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="3" y="4" width="18" height="18" rx="2" ry="2"></rect>
                                <line x1="16" y1="2" x2="16" y2="6"></line>
                                <line x1="8" y1="2" x2="8" y2="6"></line>
                                <line x1="3" y1="10" x2="21" y2="10"></line>
                            </svg>
                            Reschedule Mediation
                        </button>
                        <a class="admin-brief__button" href="../complaints/complaint-list.php?stage=mediation" data-guard-nav>View All <span aria-hidden="true">→</span></a>
                    </div>
                </header>
                <div id="adminMediationQueue" class="admin-brief__case-list" aria-live="polite">
                    <div class="admin-brief__empty">Loading mediation queue…</div>
                </div>
            </section>

            <section class="admin-brief__panel" aria-labelledby="priorityTwoTitle">
                <header class="admin-brief__panel-head">
                    <div>
                        <h2 id="priorityTwoTitle">Priority 2 — Conciliation, CFAs &amp; Settled Cases <span id="priorityTwoCount">(0)</span></h2>
                    </div>
                </header>
                <div id="adminResolutionQueue" class="admin-brief__case-list" aria-live="polite">
                    <div class="admin-brief__empty">Loading case queue…</div>
                </div>
            </section>
        </main>

        <aside class="admin-brief__sidebar">
            <section class="admin-brief__panel" aria-labelledby="pipelineTitle">
                <header class="admin-brief__panel-head">
                    <h2 id="pipelineTitle">Barangay KP Pipeline <span id="adminPipelineTotal">(0 Total)</span></h2>
                </header>
                <div id="adminPipeline" class="admin-brief__pipeline"></div>
            </section>

            <section class="admin-brief__panel" aria-labelledby="controlsTitle">
                <header class="admin-brief__panel-head">
                    <h2 id="controlsTitle">Captain &amp; Admin Controls</h2>
                </header>
                <nav class="admin-brief__control-list" aria-label="Administrator controls">
                    <a href="../users/user-list.php" data-guard-nav>
                        <span class="admin-brief__control-label">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M22 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
                            Users, Staff &amp; Duty Days <span id="adminUsersCount"></span>
                        </span>
                    </a>
                    <a href="../users/resident-antispam.php" data-guard-nav>
                        <span class="admin-brief__control-label">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path><path d="m9 12 2 2 4-4"></path></svg>
                            Resident Anti-Spam Control
                        </span>
                    </a>
                    <a href="../reports/audit-trail.php" data-guard-nav>
                        <span class="admin-brief__control-label">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line></svg>
                            System Audit Trail <span id="adminAuditCount"></span>
                        </span>
                    </a>
                    <a href="../settings/index.php" data-guard-nav>
                        <span class="admin-brief__control-label">
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09a1.65 1.65 0 0 0-1-1.51 1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg>
                            Seals, Categories &amp; Session Hours
                        </span>
                    </a>
                </nav>
            </section>

            <section class="admin-brief__panel" aria-labelledby="recentActivityTitle">
                <header class="admin-brief__panel-head admin-brief__panel-head--inline">
                    <h2 id="recentActivityTitle">Recent Staff Activity</h2>
                    <a href="../reports/audit-trail.php" data-guard-nav>All <span aria-hidden="true">→</span></a>
                </header>
                <div id="adminRecentActivity" class="admin-brief__activity">
                    <div class="admin-brief__empty">Loading staff activity…</div>
                </div>
            </section>
        </aside>
    </div>
</section>
