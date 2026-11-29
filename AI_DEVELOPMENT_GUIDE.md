# AGAP AI Development Guide

Use this guide when changing AGAP. Start with the [project README](README.md) for local setup, the [database guide](database/README.md) for migrations, the [deployment checklist](DEPLOYMENT.md) for production, and the [Azure notes](azure/README.md) for cloud verification. (This guide consolidates the former `PROJECT_HANDOFF.md` and workflow enhancement docs.)

## Start with the existing workflow

- Identify the user action, the record that owns its state, and the endpoint that changes it. Follow that path before adding a page, table, or status.
- Keep staff actions on the original complaint when they can continue there. Use the existing role queues as entry points:
  - **BPSO Desk (`BPSO`)**: `frontend/pages/dashboard/bpso-dashboard.php` (online validation queue & walk-in blotter intake).
  - **LISO Screening (`Lupon Member`)**: `frontend/pages/dashboard/lupon-dashboard.php` (assigned or unassigned endorsed intakes awaiting screening).
  - **Front Desk (`Administrator` / `Lupon Clerk`)**: Merged **Complaints & Paanyaya** nav (`frontend/pages/complaints/complaint-list.php` + unified `complaint-details.php`), Clerk dashboard Paanyaya next-actions queue (`clerk-dashboard.php`), **Summons & Service Log** (`frontend/pages/gps/proof-service.php`), and **LTIA Reports & Court Transmittals** hub (`frontend/pages/reports/report-list.php`).
  - **Field Service (`Summons Server`)**: `frontend/pages/gps/proof-service.php` (**My Paanyaya Assignments** and formal summons returns).
- Preserve existing entry points and data. Note that `backend/api/complaints/save-complaint.php` is retired (returns HTTP `410`); use `create.php` and `update.php`.
- Keep changes scoped to the requested feature. Preserve local edits and push only when the user explicitly asks.

## Intake, BPSO gate, LISO screening, and Paanyaya

| Step | Current behavior |
| --- | --- |
| Resident intake & auth | Residents register, verify email, or sign in with Google (`backend/api/auth/resident-google.php`, `GoogleResidentIdentity`, `users.google_subject`), accept the user agreement, and submit from the resident portal (`RES-TMN` resident profiles, Tagalog-default blotter intake, optional Gemini title suggestion). Incident dates/times cannot be in the future (client + server, MySQL session timezone `+08:00`). |
| Anonymous concerns (`A5`) | Public anonymous intake & CSPRNG hashed-token tracking (`anonymous_concerns`, `AnonymousConcernService`, `backend/api/public/anonymous-submit.php`, `anonymous-track.php`) are intentionally isolated from named KP complaints with no complainant identity or IP stored. |
| Phase 1: BPSO desk validation & blotter gate | Online submissions enter `bpso_status = 'Pending BPSO Review'` (`BpsoIntakeService`, `backend/api/complaints/bpso-review.php`). BPSO validates identity, details, and Barangay Tumana respondent residency (`bpso_respondent_in_tumana`), assigns a `BLT-YYYY-######` blotter number (`bpso_blotter_no`), and either endorses (`Endorsed to LISO`), requests clarification (`Needs Clarification` with bilingual `IntakeNoticeFormatter` notices), or rejects. Walk-in intake starts `Endorsed to LISO`. `bpso_private_notes` are stripped for non-BPSO/non-Admin viewers. |
| Routing & KP classification | `ComplaintRoutingService` evaluates narratives, categories, and monetary thresholds (`CIVIL_CLAIM_LIMIT = 200000`, `THEFT_KP_LIMIT = 5000`) into `APPROVED_QUEUES` (VAWC, BCPC, PNP/Prosecutor, Marikina Settlement Office, CENO, TMO, etc.) with staff override (`override-routing.php`). `ComplaintClassificationService` maps standardized KP categories and cues to `Civil` or `Criminal`, while allowing typeable categories during LISO screening. |
| Phase 3: LISO screening & endorsements | An assigned Lupon Member (`role_id = 3`; dashboard also surfaces `liso_assigned_to IS NULL` endorsed items) opens the compact screening view and records `Eligible` (single-click idempotent via `COALESCE(screening_decision, '') <> 'Eligible'`), `Needs Information` (resident clarification loop), external agency endorsement (`liso_endorsement_agency`, `liso_counseling_notes`, printable `backend/api/complaints/endorsement-slip.php`), or `Referred` / `Rejected`. |
| Resident reply | The resident opens the complaint from the dashboard and submits one response for the latest unanswered request (`complaint_information_requests`). The complaint returns to the review queue while keeping staff `review_notes` and `bpso_private_notes` private. Ownership, CSRF, duplicate-response, and stale-request checks are enforced server-side. |
| Paanyaya preparation | Eligible undocketed intakes enter **Paanyaya** (`paanyaya_max_attempts = 2` in `system_settings`). On the original complaint, the clerk/admin verifies parties, sets a Mon–Fri working-day appointment (validated against holidays), generates and reviews the PDF, and marks it Ready for Release. KP Form 7 stays on hold and post-docket tabs remain locked unless directly escalated via the formal track. |
| Release and service | The clerk/admin assigns an active summons server. The server records delivery in **Proof of Service → My Paanyaya Assignments**. Unsuccessful delivery requires a reason and allows retries against the same invitation. |
| Dialogue & direct track | Confirmed delivery enables attendance, actual dialogue date/time, minutes (`paanyaya_minutes`), and outcome (`Settled`, `Dismissed`, `Request_Paanyaya_2`, `Escalate_Mediation`). `Request_Paanyaya_2` enables a second linked invitation (`parent_paanyaya_id`). Formal docketing (`cases`), KP Form 7, and `Mediation` unlock on `Escalate_Mediation` (or via the direct Formal Complaint to Mediation track), inheriting Salaysay/parties/classification context. |
| Phase 4: Step 5 KP Form 7 filing fee gate | `FilingFeeService` (`backend/api/complaints/record-filing-fee.php`) records Barangay receipt payment (`Paid`, default `formal_kp_filing_fee_amount = 100.00`) or `Exempt / Indigent` waiver before formal KP Form 7 docketing (`docket.php`), with optional strict API gating (`require_filing_fee_before_docket`). |
| Resident timeline & tracker | `ResidentComplaintTimeline` renders resident-safe labels (hiding internal screening notes, dialogue minutes, and case-history remarks) and sorts same-minute Paanyaya appointment confirmations ahead of dialogue outcomes. Public status tracking uses `backend/api/public/track-complaint.php`. |

The clerk's Paanyaya next-action queue on `clerk-dashboard.php` covers eligible undocketed non-draft intakes (`Walk-in` or `Online`), identifies the next staff action, and links directly to the matching section of `complaint-details.php`. Completed settlements, dismissals, and docketed complaints leave the queue.

## Authoritative records

| Fact | Where to read it |
| --- | --- |
| Resident account link, Google SSO, and ownership | `resident_user_profiles`, `users.google_subject` (`GoogleResidentIdentity`), and `complaints.submitted_by` |
| Intake, BPSO blotter, routing, screening, and duty | `complaints` (`bpso_status`, `bpso_blotter_no`, `liso_endorsement_agency`, `filing_fee_status`, `assigned_queue`, `routing_rule_version`, `deleted_at`), `complaint_parties`, `residents`, `complaint_intake_screenings`, and `liso_duty_sessions` |
| Anonymous concerns (`A5`) | `anonymous_concerns` via `AnonymousConcernService` |
| Resident information requests and replies | `complaint_information_requests`, scoped to `complaint_id` and ordered by `request_id` |
| Prepared invitation and delivery result | `paanyaya_preparations`, `paanyaya_invitation_versions`, and `paanyaya_service_attempts`, linked by complaint, invitation number, and document version |
| Dialogue schedule, threads, attendance, and outcome | `paanyaya_stages`, `paanyaya_sessions`, `paanyaya_minutes`, and `paanyayas` (`parent_paanyaya_id`, `preliminary_category_id`, `preliminary_case_type`, `tracking_reference`) |
| Closure requests, evidence, and verification (`A9`/`A10`) | `closure_requests` via `ClosureWorkflowService` and `ClosureEvidenceService` |
| Formal case, stage, hearing, and service | `cases.case_status`, `case_stages`, `hearings`, `hearing_attendance`, `hearing_minutes`, and `summon_deliveries` |
| Mediation commencement and procedural deadline | `mediation_commencements.first_actual_meeting_at`, `mediation_deadline_at`, and `mediation_pause_decisions` via `MediationCommencementService` and `MediationDeadlineService` |
| Show-cause findings, CFA, settlements, arbitration, transmittals | `show_cause_evaluations`, `cfa_records` (`CFA::determineCfaEligibility()`), `settlements`, `arbitration_records`, `execution_proceedings`, and `case_transmittals` |
| Daily docket call order and schedule rules | `hearings.queue_order`, `paanyayas.queue_order`, `paanyaya_sessions.queue_order`, `system_settings`, `scheduling_holidays`, and `venue_unavailabilities` via `DocketScheduleService` and `OfficeLogisticsService` |
| Formal documents, audit chain, and idempotency | `document_templates`, `generated_documents`, `case_history`, `audit_trails` (`entry_hash`, `prev_hash` via `AuditService`), and `IdempotencyService` |

Use saved state for action availability and dashboard counts. Confirm service before opening dialogue for a prepared invitation. Use explicit authorized actions for formal transitions, Pangkat referral, closure, and CFA issuance. Verify scheduling rules, KP form wording, and statutory deadlines with the project's policy owner before changing them.

## Security, PII encryption, RBAC, and closure hardening (`A1–A10`)

- **Authenticated AES-256-GCM PII encryption (`PiiCryptoService`, `PiiNameStatement`, `ResidentNameLookup`)**:
  - Sensitive name and contact fields in `residents` and `users` are encrypted with the `enc:v1:` prefix on parameterized PDO writes and dynamically decrypted on authorized reads (including approved computed SQL captions in `PiiNameStatement::NAME_CAPTIONS`).
  - Free-text narratives, review/dialogue notes, audit JSON, and cryptographic hashes in `PiiCryptoService::NON_PII_SKIP_KEYS` are never transformed.
  - Name lookups (including `backend/api/complaints/check-duplicate.php` `reference_id` and party searches) compare decrypted values on the server via `ResidentNameLookup::matchingIds()`.
  - Configure `APP_PII_KEY` and `APP_AUDIT_HMAC_KEY` before serving requests; use `php backend/cli/pii_backfill_and_rotate.php` after plaintext imports or with `APP_PII_KEYS_LEGACY` + `--rotate`. Never expose `/* pii:raw */` to request input.
- **Append-only audit hash chain (`AuditService`)**:
  - `audit_trails` stores `before_state`, `after_state`, `ip_address`, `prev_hash`, and `entry_hash` (`database/grants_audit_append_only.sql`).
- **Role-based access & redirects (`backend/middleware/rbac.php`, `CsrfService`)**:
  - Use `agapHasRole()`, `agapRequireApiRoles()`, `agapCanAccessComplaint()`, `agapBuildComplaintVisibilitySql()`, `agapDashboardUrl()`, and `agapRedirectUnauthorizedPage()` so unauthorized page loads redirect cleanly to the user's own dashboard (`BPSO`, `Resident`, `Lupon Member`, `Lupon Clerk`, `Summons Server`, `Administrator`/`Super Administrator`).
  - `BPSO` is scoped to validation/blotter/resident verification; `Lupon Clerk` Proof of Service is narrowed to **Summons & Service Log**; `SMS Gateway` settings and the Lupon `Senior Mode` accessibility toolbar have been removed.
- **Closure hardening & resolution separation (`ClosureWorkflowService`, `ClosureEvidenceService`)**:
  - Distinct resolution types (`Signed Settlement`, `Obligation Compliance`, `Administrative Closure`, `Dismissal`, `CFA Referral`). `Administrative Closure` and `Dismissal` require a saved supporting evidence record belonging to the complaint.
  - Pending Close sends a notice and waits for verified delivery (`20261126_003_closure_notice_delivery.sql`) before starting the response window. Complainants confirm or object via authenticated portal or one-time token/OTP (`backend/api/public/closure-verify.php`); uncontested verified windows close via `php backend/cli/process_closure_timeouts.php`.
- **Soft delete & duplicate submission protection**:
  - Complaints use `deleted_at` soft delete/restore (`delete.php`, `restore.php`, `deleted-list.php`) and `PrivacyGovernanceService`.
  - `IdempotencyService::run()` serializes concurrent mutations per actor/entity with MySQL advisory locks (`agap_idem_*`) and suppresses rapid duplicate submissions via `X-AGAP-Idempotency-Key` (`_agap_idempotency_key`) or short-window payload hashing across complaint, resident, user, and Paanyaya creation/scheduling endpoints, paired with frontend submit guards (`complaints.js`, `cases.js`, `users.js`, `residents.js`, `pangkat.js`).

## Daily docket ordering and rescheduling

The Administrator dashboard (`frontend/assets/js/dashboard.js`) and Clerk Agenda Stream (`frontend/assets/js/clerk-dashboard.js`) share one frontend controller (`frontend/assets/js/docket-drag-schedule.js`, `window.AgapDocketDragSchedule`) and one backend scheduling service (`backend/services/DocketScheduleService.php`, exposed through `backend/api/hearings/queue.php` and `backend/api/hearings/check-availability.php`). Queue reordering and formal appointment rescheduling are strictly separated:

- **Same-day queue reordering (`action = reorder_queue`)**:
  - Changes call sequence (`hearings.queue_order`, `paanyayas.queue_order`, and `paanyaya_sessions.queue_order`) **only**. Never recalculates or alters official appointment times or served notices.
  - Uses the active view's selected single docket date (`queue_date`); disabled in multi-day, filtered, or paginated views unless the complete affected day is loaded.
  - Cancelled drags and unchanged sequences (`no_op = true`) make no database or audit changes; failures restore pre-drag DOM order, badges, and time pills.
- **Formal appointment rescheduling (`action = reschedule_item`, `action = check_slots`)**:
  - Triggered by dropping a docket card onto another calendar date (`[data-date]` in `#dashboardCalendarGrid`) or activating **Reschedule**. Never saves silently; restores the card and opens the confirmation modal.
  - Fetches valid slots, venues, and presiding officers from `DocketScheduleService::getAvailableSlots` (`system_settings`, `scheduling_holidays`, `venue_unavailabilities`, `OfficeLogisticsService`, `Hearing::findConflict`), requiring `confirmed = true` and `reschedule_reason`.
  - For formal hearings, updates `hearings`, marks prior returns read-only as `Superseded`, issues pending per-recipient deliveries (`hearing_reschedule_notices`), and preserves saved Mediation deadlines after commencement.
  - For prepared Paanyaya invitations, archives the prior PDF and schedule and saves a new version for the same invitation number; staff review and release the revised PDF before dialogue.
- **Server-side eligibility and concurrency (`DocketScheduleService`)**:
  - Only active Administrators and Lupon Clerks may reorder or reschedule (`401`/`403` otherwise). Terminal, `In_Session`, attendance-recorded, minutes-recorded, or superseded records are locked (`422`).
  - `DocketScheduleService::validateStaleSnapshot()` checks expected timestamp, appointment, and queue order under `FOR UPDATE` row locks (`409 STALE_PAYLOAD` / `422 MISSING_CONCURRENCY_SNAPSHOT`). The UI preserves `originalSnapshot` across slot refreshes, restores original state on `409`, and offers **Reload docket**.

## Implemented attendance, show cause, and CFA

- Formal attendance and docket check-in use service evidence for the exact recipient and operative hearing notice. Replacement-notice retries retain failed returns and proof, preserving `Not Served`, `Pending Verification`, `Excused`, and verified non-appearance.
- Show-cause evaluation requires a linked show-cause hearing and verifies service of both original and show-cause notices plus unexcused absence. Bar approvals (`KP Form 21` / `22`) verify recipient-specific evidence and commit approval, document, case history, and audit together.
- Outcomes, Proof of Service, preview, and standard CFA issuance (`KP Form 20`) share server-side `CFA::determineCfaEligibility()` under lock; document failure rolls back a new issuance, and duplicate submissions return the saved issuance and PDF.

## Implemented workflow orders (1–5) & recent workspace updates

- **Order 1 — Paanyaya to first formal summons**: Clerk Agenda shortcuts verify complaint, invitation version, session, and service; valid escalation unlocks docketing once on the original complaint; Proof of Service Stage 0 retains versioned invitation history.
- **Order 2 — Mediation through Pangkat Conciliation**: Shared readiness check on distinct completed Mediation hearings with finalized minutes (and deadline exceptions where applicable); explicit referral commits Pangkat panel, Conciliation hearing, and KP Forms 10/11/12 atomically; Mediation clock starts at first actual meeting (`mediation_commencements`, `mediation_pause_decisions`).
- **Order 3A & 3B — Staff show-cause decisions, CFA eligibility & PDF recovery**: Per-recipient show-cause notices and determinations; `Excused` support after disposition; impasse CFA requires finalized Conciliation minutes; valid repudiation enables KP Form 20; missing CFA PDFs can be recovered from saved issuances.
- **Order 4A & 4B — Signed settlement, arbitration award, finality, execution, and court transmittal**:
  - Minutes marked `Settled` set `case_stages.stage_status = 'Awaiting Outcome'` until a `Signed and Attested` `settlements` row exists (`Settlement::saveSettlement()` atomically renders KP Form 16, transitions status, and writes `case_deadlines`; incomplete backfilled rows are `Legacy Review Required`).
  - `Arbitration::recordAgreement()` stores signed KP Form 14 (`5` calendar days repudiation, Day `6–15` award window); `issueAward()` (`POST backend/api/documents/arbitration.php`) locks `cases` + `arbitration_records`, renders KP Form 15 atomically, and rejects out-of-window or repudiated agreements.
  - Finality & Barangay execution (RA 7160 Sec. 416/417/418): `10` working days (`MediationDeadlineService::calculateBusinessDays()`) for settlement repudiation and settlement/award finality/transmittal; `0`-day hold for PDF-backed CFAs; execution within `6` months for settlements and awards (`execution_proceedings.arbitration_id`) before MTC lapse.
  - `backend/api/cases/reopen.php` marks violated instruments and cancels active `case_transmittals`; `CaseTransmittal` enforces packet source linkage, `FOR UPDATE` checks, and superseded packet retention. The **LTIA Reports & Court Transmittals** hub (`frontend/pages/reports/report-list.php`) consolidates official LTIA reporting with the live transmittal queue.
- **Order 5 — Dashboard concurrency & gated Azure deployment**:
  - `5A`: Full snapshot validation (`validateStaleSnapshot`) and stale UI recovery across both dashboards.
  - `5B`: `.github/workflows/azure-webapp.yml` gates `deploy` on `test-and-package` (PHP 8.3, Node 20, `composer install --no-dev --optimize-autoloader`, disposable MySQL 8.0 fresh + upgrade-path tests, `npm test`, and `php tests/verify_release_package.php release`). Production schema checks remain read-only (`verify-azure-database.sh`); `apply-release-migrations.php` assists verified upgrades.
- **3-step session minutes wizard & notice rendering**: Mediation/Conciliation workspaces (`stage-workspace.js`, `mediation-workspace.php`, `pangkat-workspace.php`) use a 3-step session wizard (`Preliminaries`, `Proceedings & Discussion`, `Agreed Terms & Outcome`) with Step 2 finalize lock scoping, normalized Purok addresses (`PDFService`), KP Form 8/9 preview fallback URLs (`summons/preview.php`), and `show_cause_evaluations` missed hearing date lookup for KP Forms 18/19 (`KpFormService`).
- **Remaining policy note**: Confirm whether `Legacy Review Required` settlements should also expose a dedicated inline button on `settlements.php` (currently handled via `save.php?action=confirm_legacy_review` and workspace badges).

## Implementation and verification

### Local integration test baseline

Use an isolated local MySQL database for `npm test`. `database/schema.sql` creates and selects `agap_db` (including seeded staff accounts `admin`, `clerk`, `pangkatchair`, `luponhead`, `luponsecretary`, `luponmember`, `summonsserver`, and `bpso`). To provision `agap_test`, copy `database/schema.sql` and replace `agap_db` with `agap_test` before importing. For existing databases, follow the [database guide](database/README.md) through migrations `20261126_004` and `20261128_001`–`20261128_003` (and run `php backend/cli/pii_backfill_and_rotate.php` when enabling PII encryption).

The verified Laragon setup uses PHP 8.3.36 and MySQL on `127.0.0.1:3306`:

```powershell
$env:DB_NAME = 'agap_test'
$env:DB_HOST = '127.0.0.1'
$env:DB_PORT = '3306'
$env:PHP_BINARY = 'C:\laragon\bin\php\php-8.3.36-Win32-vs16-x64\php.exe'
$env:APP_PII_KEY = 'base64:Y2ktZGlzcG9zYWJsZS1hZ2FwLXBpaS1rZXktMzItYnk='
$env:APP_AUDIT_HMAC_KEY = 'base64:Y2ktZGlzcG9zYWJsZS1hZ2FwLWF1ZGl0LWtleS0zMiE='
npm test
```

`tests/run_tests.js` runs preflight checks (`SELECT DATABASE()`, Order 4, Google SSO, Revision A1–A10 columns/tables) across **12 suites**: `paanyaya`, `scheduling`, `cfa`, `lupon`, `conciliation`, `show_cause`, `regressions`, `resident_google`, `new_features`, `workflow_bugs`, `revision_a1_a10`, and `routing_eval`. Standalone PHP suites in `backend/tests/` also cover Phases 1–4 and duplicate protection (`test_bpso_intake_gate.php`, `test_phase2_unified_resident.php`, `test_phase3_liso_endorsements.php`, `test_phase4_filing_fee.php`, and `test_duplicate_submission_protection.php`).

### Implementation checks

- Use prepared PDO statements and enforce session, role, record ownership, and CSRF checks on the server.
- Keep multi-record state changes and their `AuditService` entries consistent. Lock or recheck the current record before transitions so stale submissions and retries cannot overwrite outcomes.
- Follow endpoint conventions: JSON with appropriate HTTP status codes (`401`, `403`, `409`, `422`) for APIs; redirect + flash feedback on the original record for form posts.
- Make schema migrations idempotent where practical, preserve existing records, and keep `database/schema.sql` and `database/README.md` synchronized.
- Run `php -l` for modified PHP, `node --check` for modified JS, and `git diff --check`. Exercise the normal browser path, a blocked action, and a retry on an isolated test database.
- For Gemini dictation/title suggestion, keep `GEMINI_API_KEY` (and optional relay settings) server-side, convert recorded audio cleanly to PCM WAV before server transcription, require explicit user consent before sending audio/case text, and use synthetic fixtures/mocks in automated tests.
