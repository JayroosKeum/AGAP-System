<section class="admin-brief" aria-label="Administrator executive dashboard">
    <header class="admin-brief__page-head">
        <div>
            <h1>Admin Dashboard — <?php echo htmlspecialchars($captainName, ENT_QUOTES, 'UTF-8'); ?></h1>
            <p>System-wide overview of Barangay Tumana complaints, staff accounts, and audit logs.</p>
        </div>
        <a class="admin-brief__button admin-brief__button--primary" href="../users/user-list.php" data-guard-nav>Open Users &amp; Residents</a>
    </header>

    <section class="admin-brief__hero" aria-labelledby="executiveBriefTitle">
        <div>
            <span class="admin-brief__eyebrow">Punong Barangay · Executive Briefing</span>
            <h2 id="executiveBriefTitle"><?php echo htmlspecialchars($captainName, ENT_QUOTES, 'UTF-8'); ?> — Barangay Captain</h2>
            <p id="adminBriefFocus">Loading current mediation, endorsement, and settlement priorities…</p>
        </div>
        <div class="admin-brief__hero-actions">
            <a class="admin-brief__button admin-brief__button--green" href="../complaints/complaint-list.php?stage=mediation" data-guard-nav>Open Mediation &amp; Complaints</a>
            <a class="admin-brief__button" href="../reports/report-list.php" data-guard-nav>LTIA &amp; Transmittals</a>
        </div>
    </section>

    <p id="adminBriefMessage" class="admin-brief__message" role="status" aria-live="polite"></p>

    <section class="admin-brief__metrics" aria-label="Katarungang Pambarangay metrics">
        <article class="admin-brief__metric admin-brief__metric--blue"><span>PB Mediation</span><strong id="adminMetricMediation">—</strong><small>Stage 1 · 15-day KP period</small></article>
        <article class="admin-brief__metric admin-brief__metric--indigo"><span>Pangkat Conciliation</span><strong id="adminMetricConciliation">—</strong><small>Stage 2 · 3-member council</small></article>
        <article class="admin-brief__metric admin-brief__metric--green"><span>Settled (KP Form 16)</span><strong id="adminMetricSettled">—</strong><small id="adminSettlementRate">Overall settlement rate</small></article>
        <article class="admin-brief__metric admin-brief__metric--amber"><span>CFA / Court Endorsements</span><strong id="adminMetricCfa">—</strong><small>KP Form 20 / 20-A / 20-B</small></article>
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
            <span aria-hidden="true">⌕</span>
            <input id="adminCaseSearch" type="search" autocomplete="off" placeholder="Search ref #, party, narrative…" aria-label="Search cases">
        </label>
    </div>

    <div class="admin-brief__content-grid">
        <main class="admin-brief__queues">
            <section class="admin-brief__panel admin-brief__panel--priority" aria-labelledby="priorityOneTitle">
                <header class="admin-brief__panel-head">
                    <div><h2 id="priorityOneTitle">Priority 1 — Mediation Hearings Presided by Punong Barangay <span id="priorityOneCount">(0)</span></h2><p>Cases escalated from Paanyaya awaiting your mediation and settlement.</p></div>
                    <div class="admin-brief__panel-actions">
                        <a class="admin-brief__button admin-brief__button--warning" href="../hearings/schedules.php" data-guard-nav>Reschedule Mediation</a>
                        <a class="admin-brief__button" href="../complaints/complaint-list.php?stage=mediation" data-guard-nav>View All</a>
                    </div>
                </header>
                <div id="adminMediationQueue" class="admin-brief__case-list" aria-live="polite"><div class="admin-brief__empty">Loading mediation queue…</div></div>
            </section>

            <section class="admin-brief__panel" aria-labelledby="priorityTwoTitle">
                <header class="admin-brief__panel-head"><div><h2 id="priorityTwoTitle">Priority 2 — Conciliation, CFAs &amp; Settled Cases <span id="priorityTwoCount">(0)</span></h2><p>Formal cases requiring Pangkat, court endorsement, or settlement oversight.</p></div></header>
                <div id="adminResolutionQueue" class="admin-brief__case-list" aria-live="polite"><div class="admin-brief__empty">Loading case queue…</div></div>
            </section>
        </main>

        <aside class="admin-brief__sidebar">
            <section class="admin-brief__panel"><header class="admin-brief__panel-head"><h2>Barangay KP Pipeline <span id="adminPipelineTotal">(0 total)</span></h2></header><div id="adminPipeline" class="admin-brief__pipeline"></div></section>
            <section class="admin-brief__panel"><header class="admin-brief__panel-head"><h2>Captain &amp; Admin Controls</h2></header><nav class="admin-brief__control-list" aria-label="Administrator controls"><a href="../users/user-list.php" data-guard-nav>Users, Staff &amp; Duty Days <b id="adminUsersCount">—</b></a><a href="../users/resident-verification.php" data-guard-nav>Resident Anti-Spam Control</a><a href="../reports/report-list.php" data-guard-nav>System Audit Trail</a><a href="../settings/index.php" data-guard-nav>Seals, Categories &amp; Session Hours</a></nav></section>
            <section class="admin-brief__panel"><header class="admin-brief__panel-head admin-brief__panel-head--inline"><h2>Recent Staff Activity</h2><a href="../reports/report-list.php" data-guard-nav>All</a></header><div id="adminRecentActivity" class="admin-brief__activity"><div class="admin-brief__empty">Loading staff activity…</div></div></section>
        </aside>
    </div>
</section>
