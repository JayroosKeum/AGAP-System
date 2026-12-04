<?php

declare(strict_types=1);

// Module 2: Landing Page & Public Accessibility
// Zero module dependencies: No session required, no database connection, no authenticated controllers.
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require __DIR__ . '/../../layouts/connectivity.php'; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>AGAP - Barangay Tumana | Katarungang Pambarangay</title>
    <meta name="description" content="Automated Grievance Assistance Platform (AGAP) for Katarungang Pambarangay of Barangay Tumana, Marikina City.">
    <link rel="icon" type="image/jpeg" href="../../assets/images/tumana_logo.jpg">
    <link rel="stylesheet" href="../../assets/css/app.css?v=<?= file_exists(__DIR__ . '/../../assets/css/app.css') ? filemtime(__DIR__ . '/../../assets/css/app.css') : '1' ?>">
    <link rel="stylesheet" href="../../assets/css/landing.css?v=<?= file_exists(__DIR__ . '/../../assets/css/landing.css') ? filemtime(__DIR__ . '/../../assets/css/landing.css') : '1' ?>">
    <style>
        .landing-nav-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .lang-switcher {
            display: inline-flex;
            align-items: center;
            background: #ffffff;
            border: 1px solid #d7e1db;
            border-radius: 9999px;
            padding: 3px;
        }

        .lang-btn {
            background: transparent;
            border: none;
            padding: 5px 12px;
            border-radius: 9999px;
            font-size: 0.82rem;
            font-weight: 700;
            color: #617475;
            cursor: pointer;
            transition: color 0.18s ease, background 0.18s ease;
            user-select: none;
        }

        .lang-btn:hover {
            color: #102b2d;
        }

        .lang-btn.active {
            background: #2b6b5e;
            color: #ffffff;
        }
    </style>
</head>
<body class="landing-page" id="top">

    <!-- ========================================================================= -->
    <!-- TOP UTILITY BAR                                                           -->
    <!-- ========================================================================= -->
    <div class="landing-utility-bar">
        <div class="landing-utility-inner">
            <div class="landing-utility-info">
                <span>
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>
                    Lupon Office Hotline: (02) 8942-0000
                </span>
                <span>
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                    <span data-i18n="utility.office_hours">Mon–Fri, 8:00 AM – 5:00 PM</span>
                </span>
            </div>
            <div class="landing-utility-links">
                <a href="#track-complaint" data-i18n="utility.track">Track Complaint</a>
                <a href="closure-verify.php" data-i18n="utility.verify_closure">Verify Closure</a>
                <a href="../auth/login.php" data-i18n="utility.staff_login">Staff Login</a>
            </div>
        </div>
    </div>

    <!-- ========================================================================= -->
    <!-- PRIMARY NAVIGATION HEADER                                                 -->
    <!-- ========================================================================= -->
    <header class="landing-header">
        <nav class="landing-nav" aria-label="Main public navigation">
            <a class="landing-brand" href="index.php" aria-label="AGAP Home">
                <img src="../../assets/images/tumana_logo.jpg" alt="Barangay Tumana Seal">
                <span>
                    <strong data-i18n="nav.brand_title">AGAP</strong>
                    <small data-i18n="nav.brand_sub">Barangay Tumana · Lupong Tagapamayapa</small>
                </span>
            </a>

            <div class="landing-nav-links">
                <a href="#top" data-i18n="nav.home">Home</a>
                <a href="#process" data-i18n="nav.process">KP Process</a>
                <a href="#services" data-i18n="nav.services">Services</a>
                <a href="#faq" data-i18n="nav.faq">FAQ / Jurisdictions</a>
                <a href="#contact" data-i18n="nav.contact">Contact</a>
            </div>

            <div class="landing-nav-actions">
                <div class="lang-switcher" role="group" aria-label="Pumili ng Wika / Select Language">
                    <button type="button" id="langToggleTl" class="lang-btn" aria-pressed="false" aria-label="Piliin ang Tagalog">Tagalog</button>
                    <button type="button" id="langToggleEn" class="lang-btn active" aria-pressed="true" aria-label="Select English">English</button>
                </div>

                <button type="button" class="landing-cta" style="padding: 9px 14px; font-size: 12px;" data-access-open aria-haspopup="dialog" aria-controls="landingAccessDialog">
                    <span data-i18n="nav.file_complaint">File a Complaint / Sign In</span>
                </button>
            </div>
        </nav>
    </header>

    <main>
        <!-- ========================================================================= -->
        <!-- FULL-WIDTH CIVIC HERO BANNER WITH BARANGAY TUMANA BACKGROUND              -->
        <!-- ========================================================================= -->
        <section class="landing-hero-banner" aria-labelledby="landing-title">
            <div class="hero-banner-inner">
                <div class="hero-banner-copy">
                    <div class="hero-identity-lockup">
                        <img src="../../assets/images/tumana_logo.jpg" alt="Official Seal of Barangay Tumana, Marikina City" class="hero-official-seal">
                        <div class="hero-identity-text">
                            <p class="hero-identity-kicker" data-i18n="hero.kicker">Katarungang Pambarangay · Republic Act No. 7160</p>
                            <p class="hero-official-title" data-i18n="hero.official_header">Barangay Tumana, Marikina City — Lupong Tagapamayapa</p>
                            <p class="hero-official-mandate" data-i18n="hero.official_sub">Automated Grievance Assistance Platform (AGAP)</p>
                        </div>
                    </div>

                    <h1 id="landing-title" data-i18n="hero.title_main">Barangay Tumana Katarungang Pambarangay Portal</h1>
                    <p class="hero-description" data-i18n="hero.description">
                        A transparent, orderly public portal for peaceful community dispute resolution, preliminary Paanyaya dialogue, Lupon mediation, and amicable settlements under Republic Act No. 7160.
                    </p>

                    <div class="hero-banner-actions">
                        <a href="../resident/login.php" class="hero-btn-primary" data-i18n="hero.cta_file_complaint">File a Complaint</a>
                        <a href="#track-complaint" class="hero-btn-outline" data-i18n="hero.cta_track_case">Track Case Status</a>
                    </div>
                </div>
            </div>
        </section>

        <!-- ========================================================================= -->
        <!-- OVERLAPPING QUICK-ACCESS SERVICE CARD STRIP                               -->
        <!-- ========================================================================= -->
        <section id="services" class="quick-services-wrap" aria-label="Quick-access resident services">
            <div class="quick-services-grid">
                <a href="../resident/login.php" class="quick-service-card">
                    <span class="quick-service-icon" aria-hidden="true">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                    </span>
                    <strong>File Online Complaint</strong>
                    <small>Requires BPSO-verified resident account</small>
                </a>

                <a href="#track-complaint" class="quick-service-card">
                    <span class="quick-service-icon" aria-hidden="true">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                    </span>
                    <strong>Track Complaint Status</strong>
                    <small>INT- / BLT- / Docket lookup</small>
                </a>

                <a href="anonymous-concern.php" class="quick-service-card">
                    <span class="quick-service-icon" aria-hidden="true">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                    </span>
                    <strong>Submit Anonymous Concern</strong>
                    <small>Non-KP community concern</small>
                </a>

                <a href="../resident/register.php" class="quick-service-card">
                    <span class="quick-service-icon" aria-hidden="true">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/><path d="m9 12 2 2 4-4"/></svg>
                    </span>
                    <strong>BPSO Resident Verification</strong>
                    <small>Verify residency &amp; resident account</small>
                </a>

                <a href="#process" class="quick-service-card">
                    <span class="quick-service-icon" aria-hidden="true">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/></svg>
                    </span>
                    <strong>KP Mediation &amp; Conciliation Guide</strong>
                    <small>R.A. 7160 workflow overview</small>
                </a>

                <a href="closure-verify.php" class="quick-service-card">
                    <span class="quick-service-icon" aria-hidden="true">
                        <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><path d="m9 12 2 2 4-4"/></svg>
                    </span>
                    <strong>Verify Closure / Document</strong>
                    <small>Public closure verification</small>
                </a>
            </div>
        </section>

        <!-- ========================================================================= -->
        <!-- COMPLAINT HANDLING PROCESS (FILING -> PAANYAYA -> MEDIATION -> RESOLUTION) -->
        <!-- ========================================================================= -->
        <section id="process" class="landing-section landing-process" aria-labelledby="process-heading">
            <div class="section-heading">
                <div>
                    <p class="landing-kicker" data-i18n="process.kicker">Katarungang Pambarangay Workflow · RA 7160</p>
                    <h2 id="process-heading" data-i18n="process.title">How Barangay Tumana Handles Complaints</h2>
                </div>
                <p data-i18n="process.subtitle">From submitting your grievance to final resolution, track every official stage transparently under Republic Act No. 7160.</p>
            </div>

            <div class="process-pipeline" aria-label="Complaint lifecycle stages">
                <span class="pipeline-pill"><span class="pipeline-pill-num">1</span> <span data-i18n="process.flow_1">Filing</span></span>
                <span class="pipeline-arrow" aria-hidden="true">&#8594;</span>
                <span class="pipeline-pill"><span class="pipeline-pill-num">2</span> <span data-i18n="process.flow_2">Review &amp; Approval</span></span>
                <span class="pipeline-arrow" aria-hidden="true">&#8594;</span>
                <span class="pipeline-pill"><span class="pipeline-pill-num">3</span> <span data-i18n="process.flow_3">Paanyaya</span></span>
                <span class="pipeline-arrow" aria-hidden="true">&#8594;</span>
                <span class="pipeline-pill"><span class="pipeline-pill-num">4</span> <span data-i18n="process.flow_4">Mediation</span></span>
                <span class="pipeline-arrow" aria-hidden="true">&#8594;</span>
                <span class="pipeline-pill"><span class="pipeline-pill-num">5</span> <span data-i18n="process.flow_5">Conciliation / Arbitration</span></span>
                <span class="pipeline-arrow" aria-hidden="true">&#8594;</span>
                <span class="pipeline-pill"><span class="pipeline-pill-num">6</span> <span data-i18n="process.flow_6">Resolution / Closure</span></span>
            </div>

            <div class="process-grid">
                <article class="process-card">
                    <div class="process-card-head">
                        <span class="process-step-tag" data-i18n="process.step1_badge">Step 01 · Filing</span>
                        <span class="process-status-pill" data-i18n="process.step1_status">For Review / Saved Draft</span>
                    </div>
                    <h3 data-i18n="process.step1_title">Online or Walk-In Filing</h3>
                    <p data-i18n="process.step1_desc">Create a resident account or visit Barangay Tumana Hall. Provide your narrative, incident details, the people involved, and any supporting files.</p>
                </article>

                <article class="process-card">
                    <div class="process-card-head">
                        <span class="process-step-tag" data-i18n="process.step2_badge">Step 02 · LISO Screening</span>
                        <span class="process-status-pill" data-i18n="process.step2_status">Approved / Needs Information</span>
                    </div>
                    <h3 data-i18n="process.step2_title">Jurisdiction Check &amp; Approval</h3>
                    <p data-i18n="process.step2_desc">The Lupon Intake &amp; Screening Officer (LISO) reviews whether the dispute falls under Barangay Tumana KP jurisdiction, verifies party information, confirms up to 2 complaint categories, and marks valid filings Approved (or asks for missing details).</p>
                </article>

                <article class="process-card">
                    <div class="process-card-head">
                        <span class="process-step-tag" data-i18n="process.step3_badge">Step 03 · Stage 0 Dialogue</span>
                        <span class="process-status-pill" data-i18n="process.step3_status">Paanyaya</span>
                    </div>
                    <h3 data-i18n="process.step3_title">Informal Paanyaya</h3>
                    <p data-i18n="process.step3_desc">Before formal docketing, the Barangay Secretary or Clerk schedules a polite informal invitation (Paanyaya) giving both parties a chance for private, constructive dialogue and early voluntary settlement.</p>
                </article>

                <article class="process-card">
                    <div class="process-card-head">
                        <span class="process-step-tag" data-i18n="process.step4_badge">Step 04 · Punong Barangay</span>
                        <span class="process-status-pill" data-i18n="process.step4_status">Mediation</span>
                    </div>
                    <h3 data-i18n="process.step4_title">Formal Mediation (KP Form 9)</h3>
                    <p data-i18n="process.step4_desc">If unresolved during Paanyaya or a party fails to appear, the case is officially docketed and formal Summons (KP Form 9) are served for Mediation presided over by the Punong Barangay within the statutory 15-day period.</p>
                </article>

                <article class="process-card">
                    <div class="process-card-head">
                        <span class="process-step-tag" data-i18n="process.step5_badge">Step 05 · Lupon Panel</span>
                        <span class="process-status-pill" data-i18n="process.step5_status">Conciliation / Arbitration</span>
                    </div>
                    <h3 data-i18n="process.step5_title">Pangkat Conciliation or Arbitration</h3>
                    <p data-i18n="process.step5_desc">If Mediation does not settle the dispute, a three-member Pangkat Tagapagkasundo is constituted from the Lupon to hold formal Conciliation hearings (15 days, extendible up to 15 more days), or conduct Arbitration upon written mutual agreement.</p>
                </article>

                <article class="process-card process-card-outcomes">
                    <div class="process-card-head">
                        <span class="process-step-tag" data-i18n="process.step6_badge">Step 06 · Final Outcomes</span>
                        <span class="process-status-pill" data-i18n="process.step6_status">Case Closure</span>
                    </div>
                    <h3 data-i18n="process.step6_title">Resolution, Repudiation, CFA, or Dismissal</h3>
                    <p data-i18n="process.step6_desc">Depending on hearing results and statutory rules, the case concludes under one of these official dispositions:</p>
                    <div class="process-outcomes-list">
                        <div class="process-outcome-item">
                            <strong data-i18n="process.outcome_settled_label">Settled (Amicable Settlement / Arbitration)</strong>
                            <span data-i18n="process.outcome_settled_desc">Signed KP Form 16 or Arbitration Award carrying the force of a final court judgment after 10 days.</span>
                        </div>
                        <div class="process-outcome-item">
                            <strong data-i18n="process.outcome_repudiated_label">Repudiation</strong>
                            <span data-i18n="process.outcome_repudiated_desc">Sworn statement filed within 10 days only when consent was vitiated by fraud, violence, or intimidation.</span>
                        </div>
                        <div class="process-outcome-item">
                            <strong data-i18n="process.outcome_cfa_label">CFA (Certificate to File Action)</strong>
                            <span data-i18n="process.outcome_cfa_desc">Issued if no settlement is reached after mandatory KP stages (or willful default), allowing filing in court.</span>
                        </div>
                        <div class="process-outcome-item">
                            <strong data-i18n="process.outcome_dismissed_label">Dismissed</strong>
                            <span data-i18n="process.outcome_dismissed_desc">Closed when outside KP jurisdiction, withdrawn, barred, or dismissed due to complainant non-appearance.</span>
                        </div>
                    </div>
                </article>
            </div>
        </section>

        <!-- ========================================================================= -->
        <!-- BARANGAY TUMANA LUPONG TAGAPAMAYAPA — VISION, MISSION & GOALS -->
        <!-- ========================================================================= -->
        <section id="mission-vision" class="landing-section landing-mv" aria-labelledby="mv-heading">
            <div class="section-heading">
                <div>
                    <p class="landing-kicker" data-i18n="mv.kicker">Barangay Tumana · Lupong Tagapamayapa</p>
                    <h2 id="mv-heading" data-i18n="mv.title">Vision, Mission &amp; Goals</h2>
                </div>
                <p data-i18n="mv.subtitle">Guided by the official charter of the Katarungang Pambarangay — Lupong Tagapamayapa of Barangay Tumana, Marikina City under RA 7160.</p>
            </div>

            <div class="mv-charter-layout">
                <div class="mv-statements">
                    <article class="mv-card">
                        <div class="mv-card-header">
                            <span class="mv-eyebrow" data-i18n="mv.vision_eyebrow">Vision · Bisyon</span>
                            <h3 data-i18n="mv.vision_heading">An Orderly, Peaceful, Joyful, and United Barangay Tumana</h3>
                        </div>
                        <p class="mv-body" data-i18n="mv.vision_body">Now and in the future, the Lupong Tagapamayapa, through resolving community matters with integrity and wisdom, strives to achieve an orderly, peaceful, joyful, and united Barangay Tumana.</p>
                        <div class="mv-official-quote">
                            <small data-i18n="mv.vision_official_label">Official Filipino Charter (Lupong Tagapamayapa):</small>
                            <p data-i18n="mv.vision_official_text">“Ngayon at sa hinaharap, ang Lupong Tagapamayapa, sa pamamagitan ng may integridad at talinong pagresolba sa mga usaping pang-komunidad; nagsusumikap na makamit ang isang maayos, mapayapa, masaya at nagkakaisang Barangay Tumana.”</p>
                        </div>
                    </article>

                    <article class="mv-card mv-card-mission">
                        <div class="mv-card-header">
                            <span class="mv-eyebrow" data-i18n="mv.mission_eyebrow">Mission · Misyon</span>
                            <h3 data-i18n="mv.mission_heading">Prompt, Fair, and Integrity-Driven Community Justice</h3>
                        </div>
                        <p class="mv-body" data-i18n="mv.mission_body">It is the mission of the Lupong Tagapamayapa of Barangay Tumana to provide prompt and peaceful settlement of community challenges through an open, fair, and integrity-driven service, and to be an effective partner of the Courts and Homeowners' Associations (HOA) in de-escalating cases in accordance with the mandate of Republic Act 7160, Local Government Code of 1991.</p>
                        <div class="mv-official-quote">
                            <small data-i18n="mv.mission_official_label">Official Filipino Charter (Lupong Tagapamayapa):</small>
                            <p data-i18n="mv.mission_official_text">“Misyon ng Lupong Tagapamayapa ng Barangay Tumana na makapagbigay ng isang maagap at mapayapang pag-aayos ng mga hamong pang-komunidad sa pamamagitan ng isang bukas, patas at may integridad na serbisyo at maging epektibong katuwang ng Korte at ng HOA sa pagpapababa ng kaso nang naaayon sa mandato ng Republic Act 7160, Local Government Code of 1991.”</p>
                        </div>
                    </article>
                </div>

                <aside class="mv-card-goals" aria-labelledby="mv-goals-heading">
                    <div class="mv-card-header">
                        <span class="mv-eyebrow" data-i18n="mv.goals_eyebrow">Goals · Mga Layunin</span>
                        <h3 id="mv-goals-heading" data-i18n="mv.goals_heading">Katarungang Pambarangay Objectives</h3>
                    </div>
                    <ol class="mv-goals-list">
                        <li>
                            <span class="mv-goal-num">01</span>
                            <div>
                                <strong data-i18n="mv.goal1_title">Accessible &amp; Timely Grievance Intake</strong>
                                <p data-i18n="mv.goal1_desc">Provide residents with an organized online and walk-in channel for submitting community concerns without unnecessary delay.</p>
                            </div>
                        </li>
                        <li>
                            <span class="mv-goal-num">02</span>
                            <div>
                                <strong data-i18n="mv.goal2_title">Amicable &amp; Impartial Settlement</strong>
                                <p data-i18n="mv.goal2_desc">Promote voluntary dialogue, mediation, and conciliation within statutory timelines under Republic Act No. 7160.</p>
                            </div>
                        </li>
                        <li>
                            <span class="mv-goal-num">03</span>
                            <div>
                                <strong data-i18n="mv.goal3_title">De-Escalation &amp; Court Partnership</strong>
                                <p data-i18n="mv.goal3_desc">Reduce formal court congestion by resolving neighborhood disputes peacefully in coordination with local HOAs and justice offices.</p>
                            </div>
                        </li>
                        <li>
                            <span class="mv-goal-num">04</span>
                            <div>
                                <strong data-i18n="mv.goal4_title">Transparent &amp; Accountable Records</strong>
                                <p data-i18n="mv.goal4_desc">Maintain accurate, verifiable Katarungang Pambarangay forms, hearing schedules, and settlement documentation.</p>
                            </div>
                        </li>
                    </ol>
                </aside>
            </div>
        </section>

        <!-- ========================================================================= -->
        <!-- FREQUENTLY ASKED QUESTIONS & JURISDICTIONS -->
        <!-- ========================================================================= -->
        <section id="faq" class="landing-section landing-faq" aria-labelledby="faq-heading">
            <div class="faq-layout">
                <div class="faq-sidebar">
                    <p class="landing-kicker" data-i18n="faq.kicker">Frequently Asked Questions</p>
                    <h2 id="faq-heading" data-i18n="faq.title">Answers About Filing &amp; Barangay Hearings</h2>
                    <p class="faq-intro" data-i18n="faq.subtitle">Helpful information for Barangay Tumana residents before submitting a complaint or attending a Lupon session.</p>
                </div>

                <div class="faq-list" role="region" aria-label="Frequently asked questions accordion">
                    <div class="faq-item is-open">
                        <button type="button" class="faq-trigger" aria-expanded="true" aria-controls="faq-panel-1">
                            <span data-i18n="faq.q1">How do I create an account and file a complaint online?</span>
                            <svg class="faq-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div class="faq-panel" id="faq-panel-1" data-i18n="faq.a1">
                            Create a resident account, verify your email via OTP and your residency at the BPSO desk, then select <strong>Submit a concern</strong> on your dashboard.
                        </div>
                    </div>

                    <div class="faq-item">
                        <button type="button" class="faq-trigger" aria-expanded="false" aria-controls="faq-panel-2">
                            <span data-i18n="faq.q2">What disputes are covered under Katarungang Pambarangay (RA 7160)?</span>
                            <svg class="faq-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div class="faq-panel" id="faq-panel-2" hidden data-i18n="faq.a2">
                            Generally, disputes between individuals residing in Marikina City (following Barangay Tumana territorial jurisdiction rules under Section 409 of RA 7160) involving civil matters or minor criminal offenses punishable by not more than one (1) year imprisonment or a fine not exceeding &#8369;5,000 are handled here. During review, LISO screens jurisdiction—disputes involving non-negotiable criminal cases, urgent court relief, or excluded parties may be referred or closed accordingly.
                        </div>
                    </div>

                    <div class="faq-item">
                        <button type="button" class="faq-trigger" aria-expanded="false" aria-controls="faq-panel-3">
                            <span data-i18n="faq.q3">What is the difference between Paanyaya, Mediation, and Conciliation?</span>
                            <svg class="faq-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div class="faq-panel" id="faq-panel-3" hidden data-i18n="faq.a3">
                            <strong>Paanyaya</strong> is an informal pre-docket dialogue scheduled by the Barangay Secretary/Clerk to help both parties settle early without formal summons. If unresolved, the case moves to <strong>Mediation</strong> presided over by the Punong Barangay with official Summons (KP Form 9) for up to 15 days. If still unsettled, a three-member <strong>Pangkat Tagapagkasundo</strong> leads formal <strong>Conciliation</strong> hearings for 15 days (extendible up to 15 more days), or <strong>Arbitration</strong> if both parties agree in writing.
                        </div>
                    </div>

                    <div class="faq-item">
                        <button type="button" class="faq-trigger" aria-expanded="false" aria-controls="faq-panel-4">
                            <span data-i18n="faq.q4">Can I dictate my complaint narrative?</span>
                            <svg class="faq-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div class="faq-panel" id="faq-panel-4" hidden data-i18n="faq.a4">
                            Yes. Open <strong>Dictate with Gemini</strong>, record your narrative, and review and edit the transcript before adding it to the complaint.
                        </div>
                    </div>

                    <div class="faq-item">
                        <button type="button" class="faq-trigger" aria-expanded="false" aria-controls="faq-panel-5">
                            <span data-i18n="faq.q5">How do I know my current complaint stage and hearing schedule?</span>
                            <svg class="faq-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div class="faq-panel" id="faq-panel-5" hidden data-i18n="faq.a5">
                            Sign in to your <strong>Resident Portal</strong> using your username or email address. Your dashboard and case record show your exact live stage along with your assigned Paanyaya or Lupon hearing schedules.
                        </div>
                    </div>

                    <div class="faq-item">
                        <button type="button" class="faq-trigger" aria-expanded="false" aria-controls="faq-panel-6">
                            <span data-i18n="faq.q6">What happens if the respondent ignores Paanyaya or if we still do not settle?</span>
                            <svg class="faq-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div class="faq-panel" id="faq-panel-6" hidden data-i18n="faq.a6">
                            If a party does not attend informal Paanyaya, the Lupon proceeds with formal docketing and official Summons (KP Form 9) for Punong Barangay Mediation. If no agreement is reached through Mediation and Pangkat Conciliation—or if a settlement is validly repudiated within 10 days—the Lupon issues a <strong>Certificate to File Action (CFA)</strong> so the complainant can bring the case to court or the prosecutor's office.
                        </div>
                    </div>

                    <div class="faq-item">
                        <button type="button" class="faq-trigger" aria-expanded="false" aria-controls="faq-panel-7">
                            <span data-i18n="faq.q7">Can I still file a complaint if I prefer walk-in assistance?</span>
                            <svg class="faq-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                        </button>
                        <div class="faq-panel" id="faq-panel-7" hidden data-i18n="faq.a7">
                            Yes. Residents without internet access or preferring personal assistance may file directly at the <strong>Office of the Punong Barangay / Lupon Secretariat in Barangay Tumana Hall</strong>. Walk-in complaints are also recorded in AGAP so your case details and hearing notices remain organized.
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Public Complaint Status Tracker (Zero-PII) -->
        <section id="track-complaint" style="max-width:860px; margin:48px auto; padding:28px; background:#ffffff; border:1px solid #d5e2db; border-radius:10px;">
            <h2 style="margin:0 0 8px; color:#102b2d; font-size:1.35rem;">Track Your Complaint Status</h2>
            <p style="margin:0 0 16px; color:#475569; font-size:0.92rem;">Enter your Intake Reference or Case Number along with the complainant's last name or last 4 digits of their contact number.</p>
            <form id="publicTrackerForm" style="display:flex; flex-wrap:wrap; gap:10px; align-items:center;">
                <input type="text" id="trackerReference" placeholder="Reference / Case No. (e.g. INT-2026-0001)" required style="flex:1 1 220px; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.92rem;">
                <input type="text" id="trackerVerifier" placeholder="Last name or last 4 digits" required style="flex:1 1 180px; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-size:0.92rem;">
                <button type="submit" style="padding:10px 20px; background:#2b6b5e; color:#fff; border:none; border-radius:8px; font-weight:700; cursor:pointer;">Check Status</button>
            </form>
            <div id="publicTrackerResult" hidden style="margin-top:14px; padding:12px 14px; border-radius:10px; font-size:0.9rem;"></div>
        </section>

        <!-- Bottom City of Marikina Seal Strip & Office Contact -->
        <section id="contact" class="landing-bottom">
            <div class="bottom-mark">
                <img src="../../assets/images/marikina_logo.jpg" alt="City of Marikina Seal">
            </div>
            <div>
                <p class="landing-kicker">Lungsod ng Marikina · Disiplina, Husay, at Katapatan</p>
                <h2>Naglilingkod para sa maayos at mapayapang pamayanan ng Tumana.</h2>
                <p style="margin:6px 0 0; font-size:0.86rem; color:#475569;">Barangay Tumana Hall, Marikina City &bull; Office Hours: Mon–Fri, 8:00 AM – 5:00 PM</p>
            </div>
        </section>
    </main>

    <!-- ========================================================================= -->
    <!-- PUBLIC FOOTER -->
    <!-- ========================================================================= -->
    <footer class="landing-footer">
        <span data-i18n="footer.platform_name">AGAP · Automated Grievance Assistance Platform</span>
        <span data-i18n="footer.address">Office of the Punong Barangay · Barangay Tumana, Marikina City</span>
        <span data-i18n="footer.rights">© <?= date('Y') ?> Barangay Tumana. All rights reserved.</span>
    </footer>

    <dialog id="landingAccessDialog" class="landing-access-dialog" aria-labelledby="landingAccessTitle">
        <div class="landing-access-header">
            <h2 id="landingAccessTitle" data-i18n="access.title">Access AGAP</h2>
            <button type="button" class="landing-access-close" data-access-close aria-label="Close" data-i18n-aria="access.close">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>
            </button>
        </div>
        <div class="landing-access-options">
            <a href="../resident/login.php" class="landing-access-option" data-i18n="hero.cta_sign_in">Resident Sign In</a>
            <a href="../auth/login.php" class="landing-access-option landing-access-option-primary" data-i18n="nav.sign_in">Staff Sign In</a>
        </div>
    </dialog>

    <script src="../../assets/js/landing-access.js?v=<?= filemtime(__DIR__ . '/../../assets/js/landing-access.js') ?>"></script>
    <script src="../../assets/js/modules/i18n.js?v=<?= file_exists(__DIR__ . '/../../assets/js/modules/i18n.js') ? filemtime(__DIR__ . '/../../assets/js/modules/i18n.js') : '1' ?>"></script>
    <script>
        document.addEventListener('DOMContentLoaded', () => {
            const trackerForm = document.getElementById('publicTrackerForm');
            const trackerResult = document.getElementById('publicTrackerResult');
            if (trackerForm && trackerResult) {
                trackerForm.addEventListener('submit', async (e) => {
                    e.preventDefault();
                    const reference = document.getElementById('trackerReference')?.value.trim() || '';
                    const verifier = document.getElementById('trackerVerifier')?.value.trim() || '';
                    trackerResult.hidden = false;
                    trackerResult.style.background = '#f1f5f9';
                    trackerResult.style.color = '#334155';
                    trackerResult.textContent = 'Checking status...';
                    try {
                        const res = await fetch('../../../backend/api/public/track-complaint.php', {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json' },
                            body: JSON.stringify({ reference, verifier })
                        });
                        const data = await res.json();
                        if (data.success && data.record) {
                            const r = data.record;
                            trackerResult.style.background = '#ecfdf5';
                            trackerResult.style.color = '#065f46';
                            trackerResult.textContent = `Ref: ${r.reference} | Stage: ${r.current_stage} | Status: ${r.status} (Filed ${r.filed_date})`;
                        } else {
                            trackerResult.style.background = '#fef2f2';
                            trackerResult.style.color = '#991b1b';
                            trackerResult.textContent = data.message || 'No matching complaint record was found.';
                        }
                    } catch {
                        trackerResult.style.background = '#fef2f2';
                        trackerResult.style.color = '#991b1b';
                        trackerResult.textContent = 'Unable to check status right now.';
                    }
                });
            }

            const items = document.querySelectorAll('.faq-item');
            items.forEach((item) => {
                const trigger = item.querySelector('.faq-trigger');
                const panel = item.querySelector('.faq-panel');
                if (!trigger || !panel) return;

                trigger.addEventListener('click', () => {
                    const willOpen = trigger.getAttribute('aria-expanded') !== 'true';
                    items.forEach((other) => {
                        const t = other.querySelector('.faq-trigger');
                        const p = other.querySelector('.faq-panel');
                        if (!t || !p) return;
                        other.classList.remove('is-open');
                        t.setAttribute('aria-expanded', 'false');
                        p.setAttribute('hidden', '');
                    });
                    if (willOpen) {
                        item.classList.add('is-open');
                        trigger.setAttribute('aria-expanded', 'true');
                        panel.removeAttribute('hidden');
                    }
                });
            });
        });
    </script>
</body>
</html>
