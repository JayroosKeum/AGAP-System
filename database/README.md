# Database setup

`schema.sql` is the canonical schema for a new AGAP database. It includes the
current migration-defined tables, columns, indexes, and reference data used by
the PHP models; a fresh installation must import this file only, not each
historical migration afterward.

From the AGAP root, import it on an isolated local MySQL instance with:

```powershell
$testPort = 3307 # Use the port of your clean test instance.
mysql -h 127.0.0.1 -P $testPort -u root --execute="source database/schema.sql"
```

Do not import it over an existing populated database as a migration. The
strengthened constraints can expose duplicate or orphaned records that must be
resolved first. Back up the database, validate existing records, then apply a
reviewed migration in a maintenance window.

For an existing database that predates all four September 14–18 workflow
upgrades, run the consolidated upgrade for complaint review and incident
details, document service, case-team roles, and deadline uniqueness:

```powershell
mysql -u root agap_db < database/migrations/20260917_consolidated_workflow_upgrade.sql
```

If the database already has some of those four upgrades, check its columns,
indexes, and constraints against the original individual scripts in Git at
commit `98f8a08`. Apply only the missing changes from those scripts. The
consolidated upgrade requires all four changes to be pending.

For older databases that still lack home coordinates, use
[`20261021_006_add_home_coordinates_to_residents_and_parties.sql`](migrations/20261021_006_add_home_coordinates_to_residents_and_parties.sql).
Check both `residents` and `complaint_parties` first. If either table already
has the columns, apply only the missing additions. This SQL migration replaces
the duplicate PHP script.

## Complaint case-type upgrade

An existing database whose `complaints` table does not yet contain `case_type`
must apply `database/migrations/20260924_add_complaint_case_type.sql` once.
Back up the database first. The migration adds the column using the canonical
`Civil` default for existing complaints, then copies the stored type from each
linked case so docketed complaints retain their known type. Existing
undocketed complaints have no stored case type to recover and therefore keep
the canonical `Civil` default. Do not run this migration if `complaints.case_type`
already exists; fresh databases get it from `schema.sql`.

## Local staff accounts

`schema.sql` creates `agap_db` and seeds seven active staff users with the local test password `PassTumana2026!`. The accounts are `admin`, `clerk`, `pangkatchair`, `luponhead`, `luponsecretary`, `luponmember`, and `summonsserver`. It also seeds the Wednesday Pangkat panel. The schema import supplies all fresh-install accounts. Use these shared credentials only on a local test instance.

## User contact-number upgrade

For an existing populated database, apply
`database/migrations/20260919_add_user_contact_number.sql` once before using
the contact-number field in User Management. Fresh databases receive the field
from `schema.sql`.

`preflight_integrity.sql` is read-only and identifies the duplicates and
orphaned rows that must be resolved before that migration.

## Hearing attendance monitoring upgrade

For an existing populated database whose `hearing_attendance` table does not yet
contain justification tracking and user audit fields, apply
`database/migrations/20260929_hearing_attendance_monitoring.sql` once. Fresh
databases receive these fields and constraints directly from `schema.sql`.

## Mediation pause decisions upgrade

Existing installations must also apply
[`20261115_002_mediation_pause_decisions.sql`](migrations/20261115_002_mediation_pause_decisions.sql)
after `20261115_001_link_show_cause_recipients.sql` so pause decisions and
authorized deadline extensions are persisted consistently alongside `cases` and
`mediation_commencements`. Fresh databases receive this table directly from
`schema.sql`.

## Show-cause recipient and service upgrade

Existing installations must apply
[`20261115_001_link_show_cause_recipients.sql`](migrations/20261115_001_link_show_cause_recipients.sql)
before deploying recipient-specific show-cause evaluation, followed by
[`20261115_002_mediation_pause_decisions.sql`](migrations/20261115_002_mediation_pause_decisions.sql).
Existing determinations remain in history. New issuance based on a determination
requires verified evidence for the named recipient.

Apply [`20261115_003_preserve_show_cause_and_cfa_decisions.sql`](migrations/20261115_003_preserve_show_cause_and_cfa_decisions.sql)
after `20261115_002`. It adds the `Excused` determination for cases with a saved
disposition and lets new bar certificates retain their issued recipient for PDF
recovery. The migration preserves existing findings and issuances and can be rerun.

## Relationship rules

- A complaint can be docketed into only one case.
- A resident can be attached to a complaint once per party type (Complainant or Respondent)
  recorded in `complaint_parties`.
- Incident map coordinates (`latitude`, `longitude`) and verified address are stored in
  `incident_locations`, linked via `complaint_id` (and synced to `case_id` upon docketing).
- Complaint case classification is recorded in `complaints.case_type` (`Civil` or `Criminal`)
  and synchronized to `cases.case_type`.
- Any active user with the `Lupon Member` role is eligible for the unified
  Head, Secretary, and Member case team.
- A case has one assignment per case-team role; the application saves the
  three distinct roles as one transaction.
- A case has at most one Pangkat group, settlement, arbitration record, CFA,
  and incident location.
- Pangkat and case assignments reference the eligible user's account directly.

## Hearing Progression and Docketing Lifecycle

- Hearing schedules are tracked in `hearings` and associated deadlines in `case_deadlines`.
- **Progression Sequence**:
  - **Preliminary Paanyaya Dialogue Stages**:
    - `Paanyaya 1` (First Preliminary Invitation, up to 6 delivery attempts).
    - `Paanyaya 2` (Second Preliminary Invitation, up to 6 delivery attempts, unlocked after Paanyaya 1 review/escalation).
    - Cases in this stage hold the `Pre-Docketed (Paanyaya)` state; formal summons and mediation scheduling remain locked until service or administrative escalation.
  - **Formal Mediation Sessions**:
    - Up to 3 Mediation hearings (`1st Mediation`, `2nd Mediation`, `3rd Mediation`).
  - **Pangkat Conciliation Proceedings**:
    - Followed by up to 3 Conciliation hearings (`1st Conciliation`, `2nd Conciliation`, `3rd Conciliation`).
  - Scheduling halts permanently once the 3rd Conciliation hearing is reached.
- **Automatic Docketing**:
  - Completing Paanyaya delivery requirements unlocks formal summons issuance. Issuing `1st Mediation` summons automatically transitions `cases.case_status` to `'Docketed'`
    and synchronizes `complaints.status` to `'Docketed'` in the same database transaction.

The schema keeps historical audit, log, document, and service records when a
user is removed by setting their actor reference to `NULL`. Core parent
records that would orphan legal case data are protected from deletion.

## Hearing service and explanation workflow

Fresh databases receive hearing-party service history, explanations, legal-action review, and linked rescheduled hearing events from database/schema.sql. Existing databases must apply database/migrations/20260930_hearing_service_explanation_workflow.sql once after the hearing, generated-document, party, and user tables exist. This migration adds workflow tables and rescheduling linkage; it does not migrate legacy nonappearance decisions into verified-service records.

## Summon deliveries repair and mediation commencement (October 2026)

For existing databases updating to the integrated summons preview and mediation workflow, apply:
- `database/migrations/20261013_001_repair_summon_deliveries.sql`: Verifies and repairs the `summon_deliveries` table columns (`case_id`, `document_id`, `party_id`, `resident_id`, `party_type`, `recipient_name`, `delivery_status`, `attempt_count`, `service_method`, `served_by_user_id`, `served_at`).
- `database/migrations/20261013_002_mediation_commencement.sql`: Adds first mediation commencement tracking columns (`first_mediation_commenced_at`, `mediation_commenced_by`, `mediation_commencement_notes`) to the `cases` table.
- `database/migrations/20261013_003_summon_three_attempts.sql`: Upgrades `summon_deliveries` to support the multi-attempt summons lifecycle (up to 3 documented delivery attempts per party/hearing). Replaces the legacy unique index `uq_hearing_party_form` with `uq_hearing_party_form_attempt (hearing_id, party_type, form_type, attempt_number)` and converts `delivery_status` and `unserved_reason` to `VARCHAR(50)`.

## Pangkat conciliation and hearing workspace compatibility (October 2026)

For existing databases updating to the modernized hearing workspace, apply:
- `database/migrations/20261014_001_pangkat_stage_enhancements.sql`: Adds Pangkat constitution tracking, officer role selection (`pangkat_officers`), challenge resolution records (`pangkat_challenges`), and statutory 15-day extension requests (`pangkat_extensions`).
- `database/migrations/20261014_002_hearing_workspace_compatibility.sql`: Adds hearing workspace compatibility fields to the `hearings` table:
  - `substitute_presider_id`: Foreign key referencing `users.user_id` when the Punong Barangay is unavailable.
  - `substitute_reason`: Free-text justification for presiding officer substitution.
  - `parties_consent_to_substitute`: Boolean indicator confirming mutual party consent.
  - `complainant_attendance`, `respondent_attendance`: Independent hearing-level appearance states (`Present`, `Absent`, `Excused`).
  - `attendance_recorded_at`, `attendance_notes`: Timestamp and audit summary of the hearing's recorded preliminaries.

## Second Mediation Summons Delivery Rules

- Under Katarungang Pambarangay rules (RA 7160 Sec. 410), summons issuance applies to the initial mediation hearing.
- Subsequent mediation hearings (`2nd Mediation`, `3rd Mediation`) do not insert new pending records into `summon_deliveries` and do not require re-issuance of summonses. Prior notice is recognized, and attendance tracking is unlocked.
- If a party is recorded absent in the 2nd Mediation, the non-appearance escalation path issues KP Form 18 (for absent complainant) or KP Form 19 (for absent respondent).

## File Complaint & KP Form 7 Enhancements (October 2026)

For existing databases updating to the enhanced File Complaint module and versioned KP Form 7 handwritten scans, apply:
- `database/migrations/20261016_001_enhance_file_complaint_kp7.sql`:
  - **`complaints` Table**:
    - Expands `status` ENUM to support `'Draft'` filing mode.
    - Adds `document_status` ENUM (`'No Scan Uploaded'`, `'Scan Uploaded'`, `'Updated Scan Uploaded'`) to track physical document intake state.
    - Adds `requested_resolution` (TEXT) for prayer for relief, settlement assistance, or restitution requests.
    - Adds `is_time_approximate` (TINYINT 1) and `is_time_unknown` (TINYINT 1) to support flexible incident time recording.
    - Adds `incident_location_details` (TEXT) and `is_draft` (TINYINT 1).
  - **`complaint_parties` Table**:
    - Adds minor complainant/respondent protection and legal guardian representation: `is_minor`, `guardian_name`, `guardian_relationship`, `guardian_contact`, `guardian_address`.
    - Adds detailed demographic and verification fields: `preferred_contact` (`SMS`, `Call`, `Email`, `In-Person`), `suffix`, `occupation`, `age`, `birth_date`, `gender`, `civil_status`.
    - Adds unavailable information flags: `contact_unknown`, `middle_name_unknown`, `birthdate_unknown`, `address_requires_verification`, `residency_verified`.
  - **`residents` Table**:
    - Adds `suffix`, `occupation`, `preferred_contact`, and `residency_verified`.
  - **`complaint_scanned_documents` Table**:
    - Dedicated versioned repository for pre-signed and handwritten physical KP Form 7 uploads with metadata (`doc_id`, `complaint_id`, `case_id`, `file_name`, `file_path`, `file_type`, `file_size`, `version_number`, `is_current`, `replacement_reason`, `uploaded_by`, `uploaded_at`).
  - **`document_templates` Table**:
    - Ensures official entry for `KP Form 7` (Sumbong / Complaint) is registered.

## Intake Screening, Scheduling Conflicts & Mediation Improvements (October 2026)

For existing databases updating to the intake preliminary screening and enhanced scheduling conflict features, apply:
- `database/migrations/20261017_001_intake_screening_and_duplicate_acknowledgement.sql`:
  - **`complaint_intake_screenings` Table**:
    - Stores preliminary Katarungang Pambarangay eligibility criteria (government/public officer party, LGU jurisdiction checks, detention/habeas corpus flags, statutory penalty thresholds, duplicate dispute acknowledgement).
- `database/migrations/20261017_002_scheduling_conflict_and_mediation_improvements.sql`:
  - **`system_settings` Table**:
    - Updates/ensures `daily_hearing_capacity` default limit is set to 8.
  - **`hearings` Table**:
    - Adds `mediation_attempt` (TINYINT UNSIGNED) and `attempt_exception_reason` (TEXT) to track mediation attempt numbering (1 to 3).
    - Adds `cancellation_category` (VARCHAR 100) to classify hearing cancellations.
    - Expands `complainant_attendance` and `respondent_attendance` ENUMs to include `'Pending'`, `'Present'`, `'Absent'`, `'Late'`, and `'Excused'`.
    - Backfills `mediation_attempt` for existing mediation hearings.
  - **`scheduling_holidays` Table**:
    - Stores statutory and declared non-working holidays to prevent invalid hearing bookings.
  - **`venue_unavailabilities` Table**:
    - Stores facility/venue blackout windows and maintenance schedules to avoid room booking conflicts.

## Preliminary Paanyaya Stages & Officer's Return Tracking (October 2026)

For existing databases updating to the mandatory preliminary Paanyaya process before mediation and summons issuance, apply:
- `database/migrations/20261020_001_create_paanyaya_stages_and_returns.sql`:
  - **`paanyaya_stages` Table**:
    - Tracks stage metadata and status for `Paanyaya 1` and `Paanyaya 2` (`Not Started`, `In Progress`, `Successfully Delivered`, `Attempts Exhausted – For Review`, `Completed`, `Cancelled`).
    - Stores invitation schedule details (`invitation_date`, `invitation_time`, `venue`), salaysay narrative, electronic signature flag, and generated PDF link.
    - Captures administrative review decisions when attempts are exhausted (`review_status`, `review_notes`, `reviewed_by`, `reviewed_at`).
    - Enforces uniqueness per complaint and stage via `uq_complaint_stage (complaint_id, stage_type)`.
  - **`paanyaya_officer_returns` Table**:
    - Dedicated audit repository for up to six (6) independent delivery attempts per Paanyaya stage.
    - Records service attempt number (1 to 6), service timestamp (`service_datetime`), serving officer (`serving_officer_id`), respondent/intended recipient name, and service address visited.
    - Stores granular delivery outcomes (`Successfully delivered`, `Recipient unavailable`, `Recipient refused to receive`, `Respondent not found at the address`, `Incorrect or incomplete address`, `Other reason`).
    - Stores failure reason (`unsuccessful_reason`), serving notes/witness info (`remarks`), proof attachments (`proof_file_path`), GPS coordinates (`latitude`, `longitude`, `service_location`), and audit actors (`recorded_by`, `submitted_at`).
    - Enforces sequential attempt numbering and duplicate prevention via unique constraint `uq_stage_attempt (paanyaya_stage_id, attempt_number)`.

## Voluntary Arbitration Outcomes & Session Enums (October 2026)

For existing databases updating to the Voluntary Arbitration end-to-end workflow (RA 7160 Sec. 413), apply:
- `database/migrations/20261029_001_voluntary_arbitration_outcomes.sql`:
  - **`case_stages` Table**:
    - Modifies `outcome` ENUM to include `'Arbitration'` and `'Arbitration Award'` alongside `'Settled'`, `'Unsuccessful'`, `'Repudiated'`, `'Dismissed'`, `'Referred to Pangkat'`, and `'Pending'`.
  - **`hearing_minutes` Table**:
    - Modifies `session_outcome` ENUM to include `'Arbitration'`, `'Arbitration Award'`, and `'Repudiated'` alongside existing session outcomes (`'Settled'`, `'Continue Mediation'`, `'Continue Conciliation'`, `'Continue Arbitration'`, `'Failed'`, `'Party Absent'`, `'Rescheduled'`, `'Elevate to Pangkat'`, `'Pending CFA'`, `'Pending'`).

## Multi-Party Summon Deliveries Unique Index Fix (October 2026)

For existing databases experiencing duplicate key collisions during summons or proof-of-service initialization for cases with multiple complainants, respondents, or witnesses, apply:
- `database/migrations/20261029_002_fix_multi_party_summon_deliveries_unique_index.sql`:
  - **`summon_deliveries` Table**:
    - Replaces `uq_hearing_party_form_attempt` on `(hearing_id, party_type, form_type, attempt_number)` with `(hearing_id, party_type, resident_id, form_type, attempt_number)`.
    - Eliminates SQLSTATE 23000 (error 1062) collisions when multiple individuals of the same party type (such as co-complainants or co-respondents) have notices or summons tracked for the same hearing attempt.

## Dismissed Outcome for Paanyaya Dialogue (October 2026)

For existing databases updating to support complaint dismissal upon complainant non-appearance during Paanyaya preliminary dialogue, apply:
- `database/migrations/20261029_003_add_dismissed_outcome_to_paanyaya.sql`:
  - **`paanyaya_minutes` Table**:
    - Expands `outcome` ENUM to include `'Dismissed'` alongside `'Settled'`, `'No_Agreement'`, and `'Party_Absent'`.
    - Expands `complainant_choice` ENUM to include `'Dismissed'` alongside `'Request_Paanyaya_2'`, `'Escalate_Mediation'`, and `'None'`.
  - **`paanyaya_sessions` Table**:
    - Expands `session_outcome` ENUM to include `'Dismissed'` alongside `'Settled'`, `'Absent_Retry'`, `'Continued_Dialogue'`, `'Impasse_Escalate'`, and `'Max_Failed_Escalate'`.







## Separation of Paanyaya and Mediation Entities & Officer's Return Removal (October 2026)

For databases implementing clean separation between informal pre-docketing Paanyaya invitations and formal Mediation proceedings:
- `database/migrations/20261031_001_separate_paanyaya_and_mediation.sql` & `20261031_002_clean_paanyaya_stages_officer_and_status.sql`:
  - **`paanyayas` Table (NEW Canonical Entity)**:
    - Stores strictly: `paanyaya_id`, `complaint_id`, `invitee_name`, `scheduled_date`, `scheduled_time`, `venue`, `status` (`'Scheduled'`, `'Completed'`, `'Cancelled'`, `'Resolved'`, `'Unresolved'`), `scheduled_by`, and timestamps.
    - No complaint narrative or salaysay duplicated; mediation records handle dispute specifics.
  - **Removal of Officer's Return from Paanyaya**:
    - Dropped the old `paanyaya_officer_returns` table. Formal Officer's Returns are recorded in the summons workflow. The later prepared Paanyaya workflow tracks invitation delivery in its own service table.
    - Removed `assigned_officer_id` and delivery tracking statuses from `paanyaya_stages`.
    - Removed `salaysay` column from `complaint_paanyaya`, `paanyaya_stages`, and `paanyaya_sessions`.

## Resident intake, LISO duty, and prepared Paanyaya

For an existing database, apply the missing migrations in this order. Check the target database and which migrations it already has before running them.

1. [Resident intake and profile links](migrations/20261110_001_resident_intake_workflow.sql) adds the Resident role, account-to-profile links, and intake screening fields. It also initializes screening metadata for existing numbered complaints.
2. [LISO duty sessions](migrations/20261111_002_liso_duty_sessions.sql) adds duty sessions for Lupon Members.
3. [Walk-in LISO assignment](migrations/20261111_003_assign_walkin_liso.sql) links the complaint to the assigned member and duty session.
4. [Paanyaya preparation](migrations/20261112_001_paanyaya_preparations.sql) adds the verified party snapshot, appointment, PDF, and Ready for Release record.
5. [Paanyaya service attempts](migrations/20261113_001_paanyaya_service_attempts.sql) adds release assignments, delivery results, and optional proof images.
6. [Paanyaya dialogue invitations](migrations/20261113_002_paanyaya_dialogue_invitations.sql) adds invitation numbering so the first and second notices have separate PDFs and service attempts. Existing notices and attempts become invitation 1.
7. [Complaint information requests](migrations/20261114_001_complaint_information_requests.sql) adds structured LISO information requests and resident replies.
8. [Version rescheduled notices](migrations/20261114_002_version_rescheduled_notices.sql) adds storage for prior Paanyaya PDFs and the issued details of each formal replacement notice. Existing service attempts retain their saved versions and evidence; earlier appointment details overwritten before this migration cannot be reconstructed.
9. [Link show-cause recipients](migrations/20261115_001_link_show_cause_recipients.sql) links show-cause evaluations cleanly to individual recipients and operative notices.
10. [Mediation pause decisions](migrations/20261115_002_mediation_pause_decisions.sql) creates `mediation_pause_decisions` to record authorized statutory mediation holds and extensions. This migration is idempotent (`CREATE TABLE IF NOT EXISTS`) and safe to apply cleanly after `20261115_001_link_show_cause_recipients.sql`.
11. [Show-cause and CFA decisions](migrations/20261115_003_preserve_show_cause_and_cfa_decisions.sql) adds the excused determination and records the recipient on new bar certificates.
12. [Signed settlement, arbitration award, and court packet](migrations/20261115_004_order4_settlement_arbitration_transmittal.sql) adds `settlement_status` and `document_id` to `settlements` (marking older incomplete rows `'Legacy Review Required'`), adds agreement signing, repudiation, award status, document links, and statutory deadlines to `arbitration_records`, adds source packet links and `superseded_at` / `'Cancelled'` status to `case_transmittals`, and adds `arbitration_id` to `execution_proceedings`.
13. [Paanyaya invitation threads](migrations/20261115_005_link_paanyaya_threads.sql) adds the parent invitation link. The migration backfills only later invitations with an unambiguous first invitation on the same complaint. Standalone invitations with no recorded link are kept separate.
14. [Resident Google identity](migrations/20261116_001_link_resident_google_identity.sql) adds a unique, nullable Google account identifier for Resident Portal registration and sign-in. Apply it before enabling Google Sign-In on an existing installation.
15. [Paanyaya preliminary classification and tracking](migrations/20261118_001_paanyaya_preliminary_classification_and_tracking.sql) adds `preliminary_category_id`, `preliminary_case_type`, and `tracking_reference` to `paanyayas` (idempotent; also present in `schema.sql`).
16. [BPSO concern classification](migrations/20261129_001_bpso_concern_classification.sql) adds Complaint/Grievance triage and the registered/withheld submission mode used by the five-field intake and BPSO queue filters (idempotent; also present in `schema.sql`).

For an existing installation that already has the earlier Paanyaya preparation and invitation-numbering migrations, the release script can apply and verify migrations `002` through `005` as needed. Verify a current backup first, set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, and `DB_SSL_CA` if required in the shell environment, then run `php .github/scripts/apply-release-migrations.php` from the repository root.

The [Barangay News migration](migrations/20261111_002_barangay_news.sql) is independent and enables the news widget.

## Capstone revision upgrade (November 26, 2026)

After the preceding migrations, apply `20261126_001_revision_a1_a10.sql`, `20261126_002_closure_hardening.sql`, `20261126_003_closure_notice_delivery.sql`, and `20261126_004_encrypt_names.sql` in order. Fresh installations use the updated `schema.sql` instead. The release migration script checks the required columns.

Set the application encryption/audit keys before serving requests, then run `php backend/cli/pii_backfill_and_rotate.php` against the intended database to encrypt existing names and contact fields. Preserve a verified backup and recovery keys. See [deployment notes](../DEPLOYMENT.md#november-26-closure-and-name-protection-upgrade) for notice reissue behavior, name search, and rotation. Migration 003 intentionally leaves historical notices unverified rather than claiming they were delivered.
## Core-record immutability and runtime database account

Fresh databases install `BEFORE DELETE` guards on `complaints` and `cases`, plus
`BEFORE UPDATE` and `BEFORE DELETE` guards on `audit_trails`. Existing databases
must apply [`20261205_001_core_record_immutability.sql`](migrations/20261205_001_core_record_immutability.sql)
with a migration account that has `TRIGGER` privilege. The migration is
idempotent and is included in `.github/scripts/apply-release-migrations.php`.

Do not run AGAP with `root`, a blank password, or the same account used for
migrations. On an older local Laragon installation that still uses root/blank,
first provision the runtime account without printing its password:

```powershell
$env:APP_ENV = 'test'
$env:AGAP_ALLOW_INSECURE_TEST_DB = '1'
php backend/cli/harden_database_access.php --generate-password --write-env
Remove-Item Env:AGAP_ALLOW_INSECURE_TEST_DB
Remove-Item Env:APP_ENV
```

After verifying that AGAP connects as `agap_app`, rotate the MySQL root password
interactively and keep it in a password manager. Do not copy the root password
into AGAP's `.env`; the application must continue using `agap_app`.

The one-time test override is CLI-only and exists solely to migrate an older
local installation that still uses root/blank. The command creates or rotates
`agap_app@localhost`, writes the generated secret to the ignored local `.env`,
and grants normal runtime privileges without `DROP`, `TRIGGER`, or database-wide
`DELETE`/`ALTER`/`INDEX`. Those table-level privileges are granted only on
non-core child/operational tables; they are not granted on `complaints`, `cases`,
or `audit_trails`. Because `TRUNCATE`
requires `DROP`, the runtime account cannot truncate tables.

For Azure, create the runtime account through an administrator session and save
its password in App Service settings/Key Vault. Keep the migration account in a
separate deployment-only secret. Never place either password in Git or SQL files.

Verify the installed controls with an administrative connection (expected
`SQLSTATE 45000`) and again with the runtime account (trigger or privilege
rejection):

```powershell
php backend/tests/test_database_immutability.php
```

### Blocked database attempts in the Admin Audit Trail

Apply `20261205_002_database_security_events.sql` after the core immutability
migration. It creates a separate append-only `database_security_events` stream
that the Admin Audit Trail reads alongside normal application audit entries.

Rejected statements made through phpMyAdmin, HeidiSQL, MySQL CLI, or Azure do
not pass through PHP. Enable MySQL Enterprise Audit or Azure Database for MySQL
audit logs and transform each rejected event to one JSON object per line. Feed
the normalized stream to the idempotent collector:

```powershell
php backend/cli/collect_database_security_events.php --file=C:\secure\agap-db-events.jsonl
```

Required JSON fields are `operation` and `target_table`; supported protected
tables are `complaints`, `cases`, `audit_trails`, and
`database_security_events`. Recommended fields are `detected_at`, `source`,
`database_account`, `source_host`, `sqlstate`, `mysql_errno`, `message`, and
`external_event_id`. If `sql_text` is supplied, AGAP retains only its SHA-256
hash. Full SQL is never stored because it can contain complaint PII.

Example normalized event:

```json
{"result":"blocked","detected_at":"2026-12-05T14:30:00+08:00","source":"MYSQL_AUDIT","database_account":"operator@localhost","source_host":"127.0.0.1","operation":"DELETE","target_table":"complaints","record_reference":"1803","sqlstate":"45000","mysql_errno":1644,"message":"Hard deletion is prohibited","external_event_id":"mysql-audit-12345"}
```
