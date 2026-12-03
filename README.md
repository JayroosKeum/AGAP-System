# AGAP System (Automated Grievance Assistance Platform)

[![System](https://img.shields.io/badge/Platform-Barangay%20Tumana-blue.svg)](https://github.com/JayroosKeum/AGAP-System)
[![PHP](https://img.shields.io/badge/PHP-8.x-purple.svg)](https://www.php.net/)
[![Database](https://img.shields.io/badge/Database-MySQL-orange.svg)](https://www.mysql.com/)
[![Leaflet](https://img.shields.io/badge/Maps-Leaflet%20OpenStreetMap-green.svg)](https://leafletjs.com/)

The **Automated Grievance Assistance Platform (AGAP)** is a comprehensive web-based case management and dispute resolution platform tailored for the **Lupong Tagapamayapa of Barangay Tumana**. The platform digitizes and streamlines the statutory conciliation and mediation process under the **Katarungang Pambarangay (KP)** law (Republic Act No. 7160 / Local Government Code of 1991).

---

## Table of Contents

- [Key Features](#key-features)
  - [1. Complaint Intake, Management & Records Search](#1-complaint-intake-management--records-search)
  - [2. Preliminary Paanyaya Process & Pre-Docket Tracking](#2-preliminary-paanyaya-process--pre-docket-tracking)
  - [3. Mediation & Conciliation Progression Engine](#3-mediation--conciliation-progression-engine)
  - [4. Case Management & Unified Case Teams](#4-case-management--unified-case-teams)
  - [5. KP Document Generation & Proof of Service](#5-kp-document-generation--proof-of-service)
  - [6. Security, Audit Trails & Notifications](#6-security-audit-trails--notifications)
- [System Architecture](#system-architecture)
- [Directory Structure](#directory-structure)
- [Tech Stack](#tech-stack)
- [Installation & Local Setup](#installation--local-setup)
- [Local Test Credentials](#local-test-credentials)
- [Automated tests](#automated-tests)
- [Database & Migrations](#database--migrations)

---

## Key Features

#### 1. Complaint Intake, Management & Records Search

- **Resident portal** allows residents to register, accept the user agreement, submit concerns, and track their own submissions.

- **Dedicated File Complaint Page (`complaint-create.php`)**:
  - Full-page, compact two-column card intake layout replacing legacy modal popups.
  - **Dual Filing Architecture**:
    - **Digital Filing**:
      - Multiple parties support with `has_multiple_complainants` and `has_multiple_respondents` checkboxes.
      - **Demographic Modal (`#partyDetailsModal`)**: Capture comprehensive details without cluttering the main screen—minor status with mandatory legal guardian details (name, relationship, contact, address), demographics (birthdate, calculated age, gender, civil status, occupation, suffix), contact preferences (`SMS`, `Call`, `Email`, `In-Person`), and unknown info flags (`contact_unknown`, `middle_name_unknown`, `birthdate_unknown`).
      - **Streamlined Narrative**: Focused "Complaint Narrative" textarea without redundant instructional text or optional fields.
      - **Flexible Incident Date & Time**: "Exact Time Unknown" and "Approximate Time" toggles dynamically switching the input element between `date` and `datetime-local`.
      - **Relocated Primary Action**: Primary **Submit Complaint** button positioned directly beneath Section 5 (Evidence & Attachments), simplifying the header to **Cancel**.
      - **Pre-Submission Legal Preview**: Submitting triggers an interactive Legal-size modal preview of **Pormularyo ng KP Blg. 7 (Reklamo)** for review and printing before final database insertion.
    - **Pre-Signed Paper Form (Fast Intake Mode)**:
      - 2-panel split screen: Left panel (50%–60% width) in-browser document viewer for uploaded handwritten/scanned KP Form 7 with Zoom In/Out, 90° rotation, and fullscreen; Right panel fast indexing form (Category, Case Type, Incident Date & Time, and auto-filled narrative "See attached scanned KP Form 7").
      - Versioned scan storage in `storage/uploads/complaint-scans/` and `complaint_scanned_documents`.
- **Dedicated Edit Complaint Page (`complaint-edit.php`)**:
  - Full-page edit interface with complete structural parity with `complaint-create.php`.
  - Header actions featuring **Cancel** alongside top **Save Changes** button.
  - Preloads all existing facts, category, `case_type`, merged datetime (`YYYY-MM-DDTHH:MM`), parties, demographic details, and Leaflet pin coordinates.
  - Atomic server updates: synchronizes `complaints`, propagates `case_type` to linked `cases`, updates/inserts `complaint_parties`, and persists or clears coordinates in `incident_locations`.
- **Modern, Compact Complaints List (`complaint-list.php`)**:
  - **4 Top KPI Metric Cards**: "Total Complaints", "Under Review", "In Progress", and "Settled" with one-click filtering.
  - **8 Process-Based Status Navigation Tabs**: Horizontal quick-access tabs with live count pills for each stage and disposition: `All`, `Paanyaya`, `Pending`, `Under Review`, `Docketed`, `Mediation`, `Conciliation`, `CFA`, and `Resolution / Closed`.
  - **3-Dimensional Lifecycle Tracking**: Conforms to RA 7160 (Katarungang Pambarangay) by decoupling orthogonal attributes:
    1. **Intake Status**: `Under Review` (screening/pre-docketing) vs `Docketed` (assigned case number).
    2. **Progression / Dispute Stage**: `None / Pre-docketing`, `Mediation` (PB phase), `Conciliation` (Pangkat phase), or `Arbitration` (voluntary binding phase).
    3. **Case Disposition**: `Pending`, `Amicable Settlement` (mutual agreement), `Arbitration Award` (binding resolution), `Certificate to File Action (CFA)`, or `Dismissed / Dropped`.
  - **Interactive Column Header Sorting**: Clickable table headers on all 6 data columns (`Complaint`, `Case No.`, `Category`, `Parties`, `Incident Date`, `Status`) with toggleable ascending/descending sorting (`▲`/`▼`/`⇅`), zero-latency client-side instant sort, and backend database sort mapping.
  - **Compact Toolbar & Granular Drawer**: Debounced keyword search, clear button, Case Type dropdown (`All`, `Civil`, `Criminal`), Category filter dropdown, and a collapsible secondary drawer containing dedicated dropdowns for each lifecycle dimension (`#searchIntake`, `#searchStage`, `#searchDisposition`) alongside date range pickers and active filter chips with one-click removal.
  - **10 Items Per Page Pagination**: Clean, responsive pagination bar below the table displaying a dynamic range summary ("Showing 1–10 of 14 complaint records"), Previous/Next navigation controls, and direct numeric page selectors.
  - **7-Column Table Layout**:
    1. **Complaint** (Complaint Number, Title, Case Type badge)
    2. **Case No.** (Formatted Docket Case No. `MM-DD-YYYY` or "Undocketed" badge)
    3. **Category** (Badge)
    4. **Parties** (Complainant, Respondent, and Witness pills with role tags)
    5. **Incident Date** (Formatted date)
    6. **Status** (Clean color-coded badges for Intake, Dispute Stage, and Final Outcome without label prefixes; stage automatically tracks up to 2 mediations and up to 3 conciliations)
    7. **Actions** (View Details, Edit Page, and Archive modal trigger)
- **Complaint Workspace (`complaint-details.php`)**:
  - Multi-stage review gate: `Filed` $\rightarrow$ `Under Review` / `Needs Information` $\rightarrow$ `Accepted` / `Rejected`.
  - Secure evidence upload vault supporting images (JPG, PNG), videos (MP4, WebM), and PDF documents up to 25 MB with MIME verification.
  - **Official KP Forms Table**: Houses **KP Form 7 (Reklamo)** alongside other KP forms, supporting high-fidelity Legal-size modal preview, zero-watermark printing, and versioned scan replacements.

### 2. Preliminary Paanyaya Process & Pre-Docket Tracking

For an eligible LISO-assigned walk-in, the clerk opens **Paanyaya Preparation** from the clerk dashboard. On the original complaint, the clerk verifies the parties, sets the appointment, generates and prints the invitation, and assigns an active summons server after marking it **Ready for Release**.

The server records the result under **Proof of Service → My Paanyaya Assignments**. An unsuccessful delivery returns to the clerk for another attempt. Confirmed delivery opens attendance, minutes, and outcome recording on the complaint. A second invitation, when requested, has its own preparation and service history. A mediation outcome enables formal docketing from the same complaint.

### 3. Mediation & Conciliation Progression Engine

- **Standardized Case Docketing Numbering (`MM-DD-YYYY`)**:
  - Format: `MM-DD-YYYY` (e.g., `10-17-2026`).
  - Standardized across all complaint and case screens, eliminating non-standard alphanumeric prefixes.
  - Thread-safe atomic generation via `CaseModel::generateCaseNumber()`.
- **Statutory Hearing Progression & 2nd Mediation Summons Exemption**:
  - **Mediation Stage**: 1st Mediation $\rightarrow$ 2nd Mediation (up to 2 mediation sessions conducted by the Punong Barangay).
  - **Second Mediation Summons Exemption (RA 7160 Sec. 410)**: After the 1st Mediation, scheduling the 2nd Mediation does not require re-issuance of summonses. Prior notice is recognized, attendance gate is unlocked, and party service badges display `Served (Prior Notice)`.
  - **Presider Substitution Flow**: When the scheduled Punong Barangay presider is absent, selecting an active Lupon member as substitute presider, specifying the reason, and verifying mutual party consent is mandatory on the server before proceedings can proceed.
  - **Progression to Conciliation**: Unresolved cases advance to conciliation after 2 qualifying mediation sessions (or an authorized lapsed 15-day mediation period) via explicit referral to the Pangkat: 1st Conciliation $\rightarrow$ 2nd Conciliation $\rightarrow$ 3rd Conciliation (up to 3 conciliation sessions conducted by the Pangkat Tagapagkasundo). Progression remains locked until Pangkat referral is completed.
  - **Scheduling Ceiling**: Once the 3rd Conciliation hearing is scheduled, the scheduling engine permanently halts further hearing additions, enforcing KP statutory limits.
- **Dual Notice Auto-Generation & "Print summon" Side-by-Side Review**:
  - Triggering `Issue Summon 1st Attempt` atomically books the 1st Mediation session, updates complaint status, generates both **KP Form 8 (Notice of Hearing for Complainant)** and **KP Form 9 (Summons for Respondent)**, and immediately opens the dedicated **Print summon** preview modal.
  - Displays both official forms side by side in high-fidelity preview matching official Dompdf outputs with clean letterhead, docket number, parties, and Officer's Return block.
  - Provides isolated A4 printing (excluding AGAP sidebar/navbar chrome), standardized PDF downloading (`AGAP_[CASE]_KP-Form-[8/9]_[Notice/Summons].pdf`), and seamless handover to the Officer's Return proof-of-service interface.
  - **KP Form 8 Auto-Served on Print**: Printing KP Form 8 for the First Mediation stage automatically marks its service status as `Served` via the print workflow, recorded in the audit trail without requiring a manual Officer's Return.
  - **Strict 3-Attempt Summons Cycle & Progression**: Tracks up to three (3) documented delivery attempts for KP Form 9. Attempt 2 is enabled only after Attempt 1 is recorded as a delivery failure (`Unserved`); Attempt 3 is enabled only after Attempts 1 & 2 fail. Attempt 4 is strictly prevented. Successful service immediately halts failed progression.
  - **Conditional Certificate to File Action (CFA) Unlocking**: Unlocks **KP Form 20 (CFA)** for printing only when all three (3) summons delivery attempts have resulted in documented delivery failure, keeping CFA locked with real-time feedback (e.g., `CFA Locked — X of 3 summons attempts resulted in delivery failure`).
- **Attendance & Show-Cause Lifecycle (KP Forms 16, 18, 19, 21, 22)**:
  - Separate Complainant, Respondent, and Presider attendance tracking (`Present`, `Absent`, `Excused`).
  - **1st Mediation Absence Rule**: Non-appearance in 1st Mediation leads directly to booking the 2nd Mediation session; penalty notices are blocked with statutory guidance.
  - **2nd Mediation Absence Escalation**:
    - Unlocks **KP Form 18** (Notice of Hearing for Failure to Appear - Complainant) when complainant is absent.
    - Unlocks **KP Form 19** (Notice of Hearing for Failure to Appear - Respondent) when respondent is absent.
  - **Strict Consequence Gating**:
    - **KP Form 21 (Certificate to Bar Action)** is strictly locked until a show-cause evaluation ruling complainant non-appearance as unjustified (`is_justified = 0`) is recorded.
    - **KP Form 22 (Certificate to Bar Counterclaim)** is strictly locked until a show-cause evaluation ruling respondent non-appearance as unjustified (`is_justified = 0`) is recorded.
  - **KP Form 16 (Amicable Settlement)**: Generates Kasunduang Pag-aayos upon dispute resolution with automatic integration of agreed terms.
- **Office Logistics & Flexible Scheduling Constraints**:
  - Enforces working-day scheduling (**Monday to Friday, 8:00 AM to 5:00 PM**) within the statutory 15-working-day mediation limit.
  - Daily room capacity management (up to 8 mediation hearings per day) with Lupon Court Room overlap collision protection.
  - Rejects hearings scheduled on the same date/time as an existing hearing for the case or on any prior date.
  - Room collision and presider conflict detection powered by `OfficeLogisticsService` and `Summons::findMediationConflict()`.

### 4. Case Management & Unified Case Teams

- **Redesigned Case Workspace (`case-details.php`)**:
  - **Top Hero Section**: Case Number (`Case #MM-SS-YYYY`), Title, status badges (`MEDIATION`, `CONCILIATION`, `ARBITRATION`), Case Type badge (`Civil`/`Criminal`), Category, Date Filed, Incident Date/Time, and live statutory deadline countdown.
  - **Side-by-Side Context Grid**: Involved Parties Card (Complainant, Respondent) and Incident Location Card with interactive Leaflet map pin.
  - **Three Functional Tabs**:
    - **Mediation**: Punong Barangay Mediation hub, Full Narrative & Facts, mediator assignment, session metrics, and schedule.
    - **Conciliation**: Pangkat Tagapagkasundo conciliation hub, Pangkat constitution state (locked until mediation concludes), and conciliation hearings.
    - **Arbitration / CFA**: Voluntary binding arbitration proceedings or Court Referral / Certificate to File Action (CFA) issuance.
  - **Streamlined 3-Stage Minutes Flow**: Consolidated 3-step sequence:
    1. *Preliminaries* (Quorum, identity verification, presider/substitute confirmation, attendance check).
    2. *Proceedings & Discussion* (Complainant statement, respondent response, dispute issues, caucuses, proposals).
    3. *Agreed Terms & Outcome* (Session outcome, agreed settlement terms, and document generation).
- **Separated Hearing Session Minutes & Proceedings Cards (`stage-workspace.js`)**:
  - **Independent Multi-Card Architecture**: Replaced single-form in-place toggling with distinct, physically separated cards for each session in both Mediation (`1st Mediation` & `2nd Mediation`) and Conciliation (`1st`, `2nd`, and `3rd Conciliation`) workspaces.
  - **Simultaneous Cross-Session Review**: Clerks can review previous session notes, proposals, and agreements in Card 1 while taking live minutes in Card 2 without losing context or switching tabs.
  - **Session-Specific Outcome Logic**: Tailors available outcomes dynamically (1st Mediation offers `Unresolved / Book 2nd Mediation` with summons bypassed; 2nd Mediation unlocks `Failure of Mediation / Endorse to Pangkat (KP Form 10)`).
  - **Isolated Auto-Save Engine (`AgapDraftManager`)**: Client-side drafts are scoped strictly to `#inlineMinutesForm_${hId}` and keyed by `hearing_id`, completely preventing draft collisions or accidental overwrites across sessions.
  - **Quick Jump Navigation Bar**: Top navigation bar with status badges (`Draft`, `Finalized`, `Not Recorded`) that smooth-scrolls directly to the selected session card.
  - **Dynamic Next Session Booking Prompt**: Automatically displays a scheduling card beneath completed sessions allowing clerks to book the next hearing immediately under RA 7160 Sec. 410.
- **Consolidated Pangkat Formation & Team Assignment**:
  - Integrated 3-member Pangkat panel selection (Chairperson, Secretary, Member) directly into the **"Refer Case to Pangkat ng Tagapagkasundo"** modal (`#wsReferPangkatModal`) on 2nd Mediation, retiring the redundant standalone team assignment page.
  - Validates active Lupon membership, prevents duplicate selections, automatically transitions case status to `Conciliation`, sets the 3-day Pangkat convening deadline, and generates KP Forms 10, 11, and 12.
- **Dynamic Outcomes Tab Unlocking**:
  - The final disposition tab (`tab-arbitration`) is renamed **Outcomes**. Previewing or printing an Amicable Settlement (KP Form 16), CFA (KP Form 20), Arbitration Agreement (KP Form 14/15), or Transmittal Letter automatically unlocks the Outcomes tab immediately across sessions.
- **Court Transmittal Letter & 10-Business-Day Statutory Countdown Gating (RA 7160 Sec. 416/417)**:
  - **Official MTC Transmittal Letter (`transmittal-print.php`)**: Full-page printable transmittal with official Barangay Tumana letterhead, Metropolitan Trial Court (MTC) Marikina address, certified records checklist, and Secretary attestation.
  - **10-Business-Day Gating Engine (`backend/api/transmittals/status.php`)**: Calculates business working days (excluding weekends and statutory holidays) from settlement or CFA execution. Locks transmittal printing with a live countdown badge until 10 business days have passed, automatically triggering an alert notification once ready for court submission.
- **Printable Blank Ruled Minutes Sheet (`print-blank-minutes.php`)**:
  - Accessible across Mediation and Conciliation workspaces via `🖨️ Print Blank Minutes Sheet` and the Official KP Forms table.
  - Formatted with official Barangay Tumana header, case caption particulars, and 24 ruled writing lines for handwritten minutes during live hearings.

### 5. KP Document Generation & Master Document Center

- **Master Document Center & DOCX Template Engine (`document-center.php`)**:
  - **DOCX Master Template Upload (`DocxTemplateService.php`)**: Parses uploaded Microsoft Word (`.docx`) template files using OpenXML DOM parsing, preserving character formatting, tables, line heights, and paragraph alignment.
  - **Standardized Arial Typography**: Standardized font across all KP document bodies and previews to clean **Arial** (`font-family: Arial, Helvetica, sans-serif;`).
  - **Zero Browser Header/Footer Print Rules**: Print media styles (`@page { margin: 10mm; }`) suppress default browser print headers and footers (timestamps, page URLs, file paths).
  - **Automatic Paper Size Scaling**: Automatically adjusts and scales template layouts cleanly for Legal (`8.5in x 14in`) and A4 bond paper sizes.
  - **Customizable Official Letterheads**: Dynamic logo replacement for Barangay and City seals, with the obsolete Office Name Banner removed for a cleaner presentation.
  - **Standardized Modal Previews**: Clean modal titles displaying strictly the canonical form number (e.g. `KP FORM 7`, `KP FORM 8`, `KP FORM 20`) without clutter.
- **Tri-Panel Side-by-Side Pangkat Preview (`kp-form-preview-modal.php`)**:
  - **Tri-Panel Responsive Grid**: Displays **KP Form 10** (Notice for Constitution), **KP Form 11** (Notice to Chosen Members), and **KP Form 12** (Notice of Hearing) side-by-side in a wide 3-panel modal.
  - **Individual & Bulk Print Controls**: Individual `Print` and `Download PDF` actions per panel, plus `Print All 3 Forms` bulk printing with sequential iframe rendering.
  - **Officer's Return Service Tracking**: Direct integration under KP Form 12 linking to proof of service logging for both Complainant and Respondent (`proof-service.php`).
- **Dynamic Outcome-Driven KP Forms Unlocking**:
  - **Real-Time Table Unlocking**: The Official KP Forms card dynamically inspects recorded stage and hearing minutes outcomes to unlock corresponding forms:
    - *Amicably Settled* → **KP Form 16** (*Kasunduang Pag-aayos*) with immediate modal launcher `Open Amicable Settlement →`.
    - *Voluntary Arbitration* → **KP Form 14** (*Agreement for Arbitration*) & **KP Form 15** (*Arbitration Award*).
    - *Repudiated Settlement* → **KP Form 17** (*Pagtatwa*) & CFA (**KP Form 20 / 20-A / 20-B**).
    - *Endorse to Pangkat* → **KP Forms 10, 11, and 12** with Tri-Panel preview shortcuts.
- **Voluntary Arbitration End-to-End Workflow & 4-Step Progressive Timeline (RA 7160 Sec. 413)**:
  - **Hearing Minutes Outcome Action Transformation**: When selecting "Submit to Voluntary Arbitration (KP Form 14)" in Mediation or Conciliation session minutes, the banner displays a single direct action button: `Issue Arbitration →` (removing preliminary preview buttons to preserve sequential progression).
  - Clicking `Issue Arbitration →` atomically saves the stage outcome via `stages/outcome.php`, finalizes minutes, unlocks the Outcomes tab, and transitions directly to the 4-step progressive timeline interface (`#arbitrationProgressiveWorkspace`):
    1. **Step 1: Agreement to Arbitrate (KP Form 14)**: Highlights the recorded Day 0 agreement/signing date with accessible `Preview KP Form 14`, `Print KP Form 14`, and PDF export actions.
    2. **Step 2: 5-Day Statutory Repudiation / Withdrawal Window**: Live indicator tracking the 5-calendar-day withdrawal window under RA 7160 Sec. 413 (`Repudiation Window: Day [X] of 5 (Active)` vs `5-Day Repudiation Window Closed (Award Eligible)`), alongside accessible `Preview KP Form 17` and `Print KP Form 17 (Katibayan ng Pagsalungat)` actions.
    3. **Step 3: Segregated Arbitration Hearing Scheduler**: In-workspace interface allowing the Punong Barangay / Presider to schedule arbitration hearing sessions for the same day or succeeding days, strictly segregated from mediation/conciliation and labeled as `Arbitration Hearing` (e.g., `1st Arbitration Hearing`, `2nd Arbitration Hearing`) across logs, calendar, and session history.
    4. **Step 4: Statutory Day 6–15 Arbitration Award Modal & Issuance (KP Form 15)**: Integrated award issuance with statutory date validation (minimum Day 6 to enforce repudiation window expiration; maximum Day 15 from signing KP Form 14). Submitting enables `Preview KP Form 15` and `Print KP Form 15`.
- **Automated Amicable Settlement Persistence & Outcomes Transformation**:
  - In Mediation and Conciliation hearing minutes, selecting "Amicably Settled / Nagkasundo (KP Form 16)" provides `Open Amicable Settlement →` which automatically commits the stage outcome as `Settled`, finalizes minutes, marks `cases.case_status = 'Settled'`, unlocks the Outcomes tab, and transitions directly to `#amicableSettlementWorkspace`.
- **Reopen Settled Case for CFA Stabilization (RA 7160 Sec. 417)**:
  - Streamlined workflow allowing Lupon officers to reopen a settled case when a party fails or repudiates settlement compliance, validating authorization via `role_id` and cleanly transitioning to Certificate to File Action (CFA) issuance.
- **Official Katarungang Pambarangay (KP) Forms**:
  - **KP Form 7**: Pormularyo ng KP Blg. 7 (Reklamo / Formal Complaint) — formatted strictly for standard **Legal Size Bondpaper** (`8.5in x 14in`) with Barangay Tumana Seal (Left) and City of Marikina Seal (Right), generous signature clearances (`48px`), zero-watermark browser printing, and interactive modal preview.
  - **KP Form 8**: Notice of Hearing (Complainant).
  - **KP Form 9**: Summons for Respondent.
  - **KP Form 10**: Notice for Constitution of Pangkat.
  - **KP Form 12**: Notice of Hearing (Conciliation Proceedings).
  - **KP Form 16**: Kasunduang Pag-aayos (Amicable Settlement Agreement).
  - **KP Form 18**: Notice of Hearing for Failure to Appear (Complainant).
  - **KP Form 19**: Notice of Hearing for Failure to Appear (Respondent).
  - **KP Form 20**: Certificate to File Action (CFA - issued upon 3 failed summons delivery attempts or conciliation/mediation failure).
  - **KP Form 21**: Certificate to Bar Action (for Complainant default).
  - **KP Form 22**: Certificate to Bar Counterclaim (for Respondent default).
- **Proof of Service (`proof-service.php`)** displays formal summons service records and Officer's Returns. Summons servers also use **My Paanyaya Assignments** on that page to open assigned invitations and record delivery results and optional proof images.

### 6. Security, Audit Trails & Notifications

- **Granular Role-Based Access Control (RBAC)**: Administrator, Lupon Clerk, Lupon Member, Summons Server.
- **Account Security**: Session regeneration on authentication, 12-character complex password policies, and single-use SHA-256 hashed password reset tokens with 1-hour expiration.
- **Audit Trails**: Transaction-level logging via `AuditService` tracking user actions, entity mutations, and data exports.
- **Live Notifications & Toasts**: Shared `window.agapNotify()` toast notification system and authenticated background inbox polling every 45 seconds.

---

## System Architecture

AGAP follows a clean **Model-View-Controller (MVC)** architectural pattern:

```text
Browser UI (HTML5 / ES6 JavaScript)
       │
       ▼
RESTful API Endpoints (`backend/api/<module>/`)
       │
       ▼
Controllers (`backend/controllers/`)  ◄──►  Services (`AuditService`, `PDFService`, etc.)
       │
       ▼
Models (`backend/models/`)
       │
       ▼
Database (`MySQL PDO` via `backend/config/database.php`)
```

---

## Directory Structure

```text
AGAP-System/
├── backend/
│   ├── api/                   # Modular API endpoints (complaints, cases, hearings, etc.)
│   ├── config/                # Database and environment configurations
│   ├── controllers/           # Workflow controllers coordinating models and audits
│   ├── libs/                  # Third-party libraries (packaged Dompdf)
│   ├── middleware/            # Session, auth, and role verification
│   ├── models/                # PDO data models with prepared statements
│   └── services/              # Business logic (Audit, PDF, Validation, Notifications)
├── database/
│   ├── migrations/            # Incremental SQL migration scripts
│   ├── seeds/                 # Local development seed data
│   ├── schema.sql             # Canonical source-of-truth schema
│   └── README.md              # Database documentation and migration instructions
├── frontend/
│   ├── assets/
│   │   ├── css/               # Modular and utility stylesheets
│   │   └── js/                # Client-side JavaScript modules
│   ├── layouts/               # Shared layouts (header, navbar, sidebar, footer)
│   └── pages/                 # Full-page PHP views (complaints, cases, hearings, etc.)
├── storage/                   # Uploaded attachments, proof images, and generated PDFs
├── AI_DEVELOPMENT_GUIDE.md    # Development and AI pair-programming guide
└── README.md                  # System overview and getting started guide
```

---

## Tech Stack

- **Server Environment**: PHP 8.1+ / Apache (optimized for Laragon on Windows)
- **Database**: MySQL 8.0+ / MariaDB 10.4+
- **Frontend**: Vanilla JavaScript (ES6+), Modern Responsive CSS, HTML5
- **Mapping & Geospatial**: Leaflet.js & OpenStreetMap
- **PDF Engine**: Dompdf (packaged release, composer-free)

---

## Installation & Local Setup

### 1. Clone the Repository
Clone the project into your web root (e.g., `C:\laragon\www\AGAP-System`):
```powershell
git clone https://github.com/JayroosKeum/AGAP-System.git
```

### 2. Setup Database
From the project root, import the canonical schema on your clean local MySQL instance. The import creates `agap_db` and seeds the staff accounts.
```powershell
$testPort = 3307 # Use the port of your clean test instance.
mysql -h 127.0.0.1 -P $testPort -u root --execute="source database/schema.sql"
```

### 3. Verify Configuration

Copy `.env.example` to `.env` and set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, and `DB_PASS` for your local MySQL connection. Apache environment overrides take precedence, so check those if the web server connects to a different database.

For Gemini dictation, supply `GEMINI_API_KEY` through the server environment or the local `.env` file. See the [deployment checklist](DEPLOYMENT.md) for production configuration.

### 4. Access the Application
Start Apache and MySQL in Laragon, then open:
```text
http://localhost/AGAP-System/
```

---

## Local Test Credentials

For a clean local test database, import `database/schema.sql`. It creates all nine active staff accounts below. Sign in through the staff login page with the username and the shared local test password `PassTumana2026!`.

| Username | Role | Description |
| :--- | :--- | :--- |
| `admin` | Administrator | Full administrative privileges |
| `clerk` | Lupon Clerk | Intake, scheduling, and document generation |
| `pangkatchair` | Lupon Member | Chair of the seeded Wednesday Pangkat panel |
| `luponhead` | Lupon Member | Additional member for duty assignments and panel selection |
| `luponsecretary` | Lupon Member | Secretary of the seeded Wednesday Pangkat panel |
| `luponmember` | Lupon Member | Member of the seeded Wednesday Pangkat panel |
| `summonsserver` | Summons Server | Field delivery and proof-of-service recording |
| `bpso` | BPSO | Blotter intake and resident validation |
| `p.consulta` | Barangay Secretary | LTIA reporting, anti-spam controls, and operational settings |

> **Note**: These credentials are strictly for local development and testing. Passwords must be changed before deploying to staging or production.

---

## Automated tests

Import `database/schema.sql` into an isolated local MySQL database. The tests create complaints, service attempts, hearings, and documents with the seeded accounts. Point the runner at that test database by setting `DB_NAME` and the connection variables `DB_HOST`, `DB_PORT`, `DB_USER`, and `DB_PASS` as needed. Run `npm test` from the project root.

The runner uses `php` from PATH by default. Set `PHP_BINARY` to select another executable with `pdo_mysql` and `mbstring` enabled. The Paanyaya suite starts a temporary PHP HTTP server on localhost. Use `npm run test:paanyaya` to run that suite on its own.

## Database & Migrations

- Use `database/schema.sql` for a fresh database. For an existing database, use the applicable migrations in the [database guide](database/README.md).
- Follow the [AI development guide](AI_DEVELOPMENT_GUIDE.md) for workflow and verification guidance.
- See the [production checklist](DEPLOYMENT.md) and [Azure setup](azure/README.md) for hosting.
