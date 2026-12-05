/**
 * AGAP - Katarungang Pambarangay Internationalization (i18n) Engine
 * Dedicated Tagalog Language Switch & Dynamic DOM Translation
 * Ensures 100% frontend UI accessibility without modifying backend payload values.
 */

(function () {
    'use strict';

    // Detect pages where Tagalog is the default (Resident Portal)
    const isTagalogDefaultPage = document.documentElement.getAttribute('data-default-lang') === 'tl'
        || document.documentElement.getAttribute('data-resident-portal') === '1';
    const STORAGE_KEY = isTagalogDefaultPage ? 'agap_resident_language' : 'agap_language';
    const DEFAULT_LANG = isTagalogDefaultPage ? 'tl' : 'en';

    // Comprehensive English to Tagalog dictionary
    const DICTIONARY = {
        // Specific Required Legal / KP Accessibility Terms
        "Complainant": "Nagsusumbong",
        "Respondent": "Inirereklamo",
        "Complaint Substance": "Pinag-ugatan ng Usapin",
        "Substance of Complaint": "Pinag-ugatan ng Usapin",
        "Complaint Details": "Pinag-ugatan ng Usapin",
        "Nature of Dispute": "Pinag-ugatan ng Usapin",
        "Punong Barangay Unavailable": "Punong Barangay Hindi Magagamit",

        // Main Navigation & Headers
        "Dashboard": "Talaan",
        "Complaints": "Mga Reklamo",
        "Paanyaya": "Paanyaya",
        "Cases": "Mga Kaso",
        "Hearings": "Mga Pagdinig",
        "Documents": "Mga Dokumento",
        "Reports": "Mga Ulat",
        "Settings": "Mga Setting",
        "Notifications": "Mga Abiso",
        "Sign out": "Mag-sign out",
        "Front-Desk & Docket Intake": "Tanggapan at Pagtanggap ng Reklamo",
        "Lupon Clerk Dashboard": "Talaan ng Lupon Clerk",
        "Administrator Dashboard": "Talaan ng Administrator",
        "Punong Barangay Dashboard": "Talaan ng Punong Barangay",
        "Total Disputes": "Kabuuang Alitan",
        "PB Mediation Docket": "Mediation ng Punong Barangay",
        "Needs Captain's Action": "Kailangan ng Aksyon ng Kapitan",
        "Amicable Resolutions": "Mapayapang Pag-aayos",
        "Most Active Days": "Mga Pinaka-aktibong Araw",
        "Amicable Settlement Rate": "Antas ng Mapayapang Pag-aayos",
        "Add widget": "Magdagdag ng Widget",
        "Export": "I-export",
        "Lupon Member Dashboard": "Talaan ng Lupon Member",
        "Summons Server Dashboard": "Talaan ng Tagapagdala ng Patawag",

        // Top Metrics & KPI Cards
        "Total Cases": "Kabuuang Kaso",
        "All recorded cases": "Lahat ng naitalang kaso",
        "Hearings Today": "Mga Pagdinig Ngayong Araw",
        "Scheduled sessions today": "Nakatakdang sesyon ngayong araw",
        "Active Mediation": "Aktibong Mediation",
        "Mediation or conciliation cases": "Mga kasong nasa mediation o conciliation",
        "Mediation cases": "Mga kasong nasa mediation",
        "Pangkat Conciliation": "Pangkat Conciliation",
        "Active panel cases": "Mga aktibong kaso sa pangkat",
        "Settled Cases": "Mga Naayos na Kaso",
        "Resolved through settlement": "Naayos sa pamamagitan ng kasunduan",
        "Active Users": "Aktibong Gumagamit",
        "Barangay staff & lupon": "Mga kawani at miyembro ng lupon",
        "Paanyaya Invitations": "Mga Imbitasyon sa Paanyaya",
        "Pre-docketed informal invitations": "Di-nakadaketang di-pormal na imbitasyon",
        "Undocketed complaints in Paanyaya": "Mga di-nakadaketang reklamo sa Paanyaya",
        "Pending Walk-ins": "Mga Naghihintay na Walk-in",
        "Pending Forms": "Mga Nakabinbing Dokumento",

        // Agenda Stream & Daily Docket
        "Today's Hearings & Paanyaya Agenda Stream": "Talaan ng mga Pagdinig at Paanyaya Ngayong Araw",
        "Today's Hearings": "Mga Pagdinig Ngayong Araw",
        "1-click attendance marking at outcome logging para sa mabilisang sesyon": "Mabilisang pagtatala ng pagdalo at resulta sa isang pindot",
        "Scheduled formal sessions": "Mga pormal na nakatakdang sesyon",
        "Queue Status": "Katayuan sa Queue",
        "Waiting": "Naghihintay",
        "Ready": "Handa Na",
        "In Session": "Kasalukuyang Dinirinig",
        "In_Session": "Kasalukuyang Dinirinig",
        "Standby": "Naka-standby",
        "Concluded": "Nakatapos Na",
        "Put on Standby": "Ilagay sa Standby",
        "Start Hearing Session": "Simulan ang Pagdinig",
        "Resume from Standby": "Ipagpatuloy mula sa Standby",
        "Conclude Hearing": "Tapusin ang Pagdinig",
        "Attendance": "Pagdalo",
        "Present": "Dumalo",
        "Absent": "Hindi Dumalo",
        "Late": "Huli",
        "Excused": "May Paumanhin",
        "Pending": "Nakabinbin",
        "Scheduled": "Nakatakda",
        "Completed": "Tapos Na",
        "Cancelled": "Kinansela",
        "Office Cancelled": "Kinansela ng Tanggapan",
        "Rescheduled": "Nai-reschedule",

        // Action Buttons & Links
        "Schedule New Paanyaya": "Magtakda ng Bagong Paanyaya",
        "Schedule Hearing": "Magtakda ng Pagdinig",
        "New Complaint": "Bagong Reklamo",
        "View Details": "Tingnan ang Detalye",
        "Manage Stage": "Pamahalaan ang Yugto",
        "Stage Details": "Detalye ng Yugto",
        "Record Attendance": "Itala ang Pagdalo",
        "Search": "Maghanap",
        "Filter": "Piliin",
        "All Time": "Lahat ng Panahon",
        "Weekly": "Lingguhan",
        "Monthly": "Buwanan",
        "Quarterly": "Kada Tatlong Buwan",
        "Annual": "Taunan",
        "Lahat": "Lahat",
        "Save": "I-save",
        "Cancel": "Kanselahin",
        "Confirm": "Kumpirmahin",
        "Close": "Isara",
        "Back": "Bumalik",
        "Next": "Susunod",
        "Submit": "Isumite",
        "Print": "I-print",
        "Download": "I-download",

        // Dialogues & Alerts
        "Are you sure you want to sign out?": "Sigurado ka bang nais mong mag-sign out?",
        "Drag & Drop Reorder Active": "Aktibo ang Drag & Drop Reordering",
        "Drag to reorder queue sequence": "I-drag para baguhin ang sequence ng queue",
        "Batch Reschedule": "Maramihang Pag-reschedule",
        "No hearings scheduled for this date.": "Walang nakatakdang pagdinig para sa petsang ito.",

        // Global Shell, Bento Analytics, Role Workflows & Always-On Tagalog Settings
        "Wika / Language": "Wika (Language)",
        "Tagalog / Wika": "Tagalog / Wika",
        "Wika": "Wika",
        "Quick Access": "Mabilisang Aksyon",
        "Clerk Quick Access": "Mabilisang Aksyon ng Klerk",
        "Complaints & Intake": "Mga Reklamo at Pagtatala",
        "Paanyaya Stage 0": "Paanyaya (Stage 0)",
        "Case Register": "Talaan ng Kaso",
        "LTIA & Transmittals": "LTIA at Transmittals",
        "Case Stage Breakdown": "Estado ng mga Kaso",
        "Case Stage Pipeline": "Daloy ng mga Kaso",
        "Peak Hearing Schedule": "Araw ng Maraming Pagdinig",
        "Amicable Settlement Rate": "Antas ng Pagkakasundo",
        "Settlement Completion Rate": "Antas ng Natapos na Kasunduan",
        "Transmittals & LTIA Queue": "Talaan ng Transmittals at LTIA",
        "Open LTIA & Transmittals": "Buksan ang LTIA at Transmittals",
        "Verify & Screen Complaints": "Suriin ang mga Reklamo",
        "Schedule Paanyaya": "I-schedule ang Paanyaya",
        "Court & DILG Transmittals": "Pagpasa sa Korte (MTC) at DILG",
        "LTIA Forms 6 & 8": "LTIA Forms 6 at 8",
        "Read-Only Conciliator View": "Tingnan Lamang (Lupon Member)",
        "Read-Only Lupon View": "Tingnan Lamang (Lupon Member)",
        "Jurisdiction Review": "Pagsusuri ng Saklaw (Jurisdiction)",
        "Minutes & KP Forms": "Mga Minutes at KP Forms",
        "Pending Resident Submissions — Jurisdiction Verification": "Mga Bagong Reklamo — Pagsusuri ng Saklaw (KP)",
        "Verify Jurisdiction → Pass to Clerk": "Aprubahan ang Saklaw → Ipasa sa Klerk",
        "Flag Outside KP": "Labas sa Saklaw ng KP",
        "Read Full Salaysay →": "Basahin ang Buong Salaysay →",
        "Preview KP Form": "Silipin ang KP Form",
        "Generate Form & Record Transmittal": "Gumawa ng Form at Itala ang Transmittal",
        "Language & Tagalog Settings": "Wika at Tagalog Settings",
        "System Interface Language": "Wika ng Sistema (Interface)",
        "KP Form & Printout Language": "Wika ng KP Forms at Printouts",
        "Reschedule Whole Afternoon Only (1:00–5:00 PM)": "Ilipat ang Pang-Hapon Lamang (1:00–5:00 PM)",
        "Reschedule Entire Day (All Today's Hearings)": "Ilipat ang Buong Araw (Lahat ng Pagdinig)",
        "Punong Barangay Unavailable": "Wala ang Punong Barangay",
        "Search Case #, Complaint, or Party...": "Hanapin ang Case #, Reklamo, o Partido...",
        "Resident Sign In": "Mag-sign In bilang Residente",
        "Create Resident Account": "Gumawa ng Account ng Residente",
        "File or Track Your Barangay Complaint Online": "Maghain o Subaybayan ang Reklamo sa Barangay Online",
        "Online Resident Complaint Portal": "Online na Portal ng Reklamo ng Residente",
        "Total cases": "Kabuuang mga Kaso",
        "Total Cases": "Kabuuang Kaso",
        "Pending screening": "Naghihintay ng Pagsusuri",
        "Pending Screening": "Naghihintay ng Pagsusuri",
        "Needs jurisdiction check": "Kailangang suriin ang saklaw",
        "Hearings": "Mga Pagdinig",
        "Hearings today": "Mga Pagdinig Ngayon",
        "Hearings Today": "Mga Pagdinig Ngayon",
        "Hearings in period": "Mga Pagdinig sa Panahong Ito",
        "Scheduled sessions": "Nakatakdang sesyon",
        "Next 7 calendar days": "Susunod na 7 araw",
        "Undocketed complaints": "Hindi pa naka-docket na reklamo",
        "All recorded cases": "Lahat ng naitalang kaso",
        "Active mediation": "Aktibong Medyasyon",
        "Active Mediation": "Aktibong Medyasyon",
        "Settled cases": "Mga Naayos na Kaso",
        "Settled Cases": "Mga Naayos na Kaso",
        "Mediation": "Medyasyon",
        "Conciliation": "Konsilyasyon",
        "Settled": "Naayos",
        "Archived / Other": "Naka-archive / Iba pa",
        "Complaint-bound pipeline from Mediation to Resolution": "Daloy ng kaso mula Medyasyon hanggang Kasunduan",
        "End-to-end complaint-bound docket stages": "Kumpletong daloy ng mga yugto ng kaso",
        "Tue (Mediation) & Wed (Pangkat)": "Mar (Medyasyon) at Miy (Pangkat)",
        "Live resolution tracking": "Aktwal na pagsubaybay ng pagkakasundo",
        "Ready for 10-day MTC/DILG transmittal cycle": "Handa sa 10-araw na siklo ng pagpasa sa MTC/DILG",
        "Generate Report": "Gumawa ng Ulat",
        "Today's hearings": "Mga Pagdinig Ngayong Araw",
        "Sessions scheduled for today": "Mga nakatakdang sesyon ngayon",
        "No active hearings are scheduled for today.": "Walang nakatakdang pagdinig para sa araw na ito.",
        "Calendar": "Kalendaryo",
        "Full calendar": "Buong kalendaryo",
        "Today": "Ngayon",
        "Announcements": "Mga Anunsyo",
        "Announcements & News": "Mga Balita at Anunsyo",
        "Barangay News & Advisories": "Mga Balita at Abiso ng Barangay",
        "Official updates, Lupon schedules, and community advisories from Barangay Tumana.": "Mga opisyal na balita, schedule ng Lupon, at paalala mula sa Barangay Tumana.",
        "Manage News": "Pamahalaan ang Balita",
        "Barangay Tumana bulletin": "Abiso ng Barangay Tumana",
        "Monthly Council Meeting": "Buwanang Pulong ng Sanggunian",
        "Lupon Duty Attendance": "Pagdalo ng Lupon sa Duty",
        "Most Complained Issues": "Pinakamadalas na Usapin",
        "Top recurring dispute categories in the barangay": "Nangungunang kategorya ng alitan sa barangay",
        "Purok Dispute Hotspots": "Mga Purok na may Pinakamaraming Alitan",
        "Areas with highest grievance volume": "Mga lugar na may pinakamataas na reklamo",
        "Gender Distribution": "Distribusyon ayon sa Kasarian",
        "Complainants and Respondents by gender": "Mga Nagsusumbong at Inirereklamo ayon sa kasarian",
        "Age Group Demographics": "Grupo ng Edad ng mga Kalahok",
        "Dispute participants by age bracket": "Bilang ng kalahok ayon sa edad",
        "Walk-ins / Today's Intakes": "Walk-in / Bagong Tala Ngayon",
        "Active Paanyaya Queue": "Talaan ng Aktibong Paanyaya",
        "Active Staff & Lupon": "Aktibong Staff at Lupon",
        "Loading dispute statistics...": "Kinukuha ang estadistika ng mga alitan...",
        "Loading area hotspots...": "Kinukuha ang datos ng mga purok...",
        "Loading gender data...": "Kinukuha ang datos ng kasarian...",
        "Loading age demographics...": "Kinukuha ang datos ng edad...",
        "Loading Paanyaya invitations...": "Kinukuha ang mga imbitasyon sa Paanyaya...",
        "Disable": "I-disable",
        "Enable": "I-enable",
        "Disabled": "Naka-disable",
        "Pending Verification": "Naghihintay ng Beripikasyon",
        "Create accounts, assign roles, and disable or re-enable account access.": "Gumawa ng mga account, magtalaga ng role, at mag-disable o mag-enable ng access.",
        "Font Size": "Laki ng Titik",
        "Compact": "Maliit",
        "Normal": "Normal",
        "Large": "Malaki",
        "Extra Large": "Pinakamalaki",

        // Shared staff shell and role navigation
        "Workspace": "Lugar ng Trabaho",
        "Case management": "Pamamahala ng Kaso",
        "Case Management": "Pamamahala ng Kaso",
        "Operations": "Mga Operasyon",
        "Administration": "Pangangasiwa",
        "Personal": "Personal",
        "Account Settings": "Mga Setting ng Account",
        "Blotter": "Talaan ng Blotter",
        "Cases and assignments": "Mga Kaso at Takdang Gawain",
        "Proof of service": "Patunay ng Paghahatid",
        "LTIA & Transmittals": "LTIA at mga Transmittal",
        "Resident Anti-Spam": "Proteksyon sa Spam ng Residente",
        "System Audit Trail": "Talaan ng Audit ng Sistema",
        "Users & Residents": "Mga User at Residente",
        "Resident Verification": "Beripikasyon ng Residente",
        "Administrator": "Administrator",
        "Super Administrator": "Pangunahing Administrator",
        "Lupon Clerk": "Klerk ng Lupon",
        "Lupon Member": "Miyembro ng Lupon",
        "Summons Server": "Tagapagdala ng Patawag",
        "Barangay Secretary": "Kalihim ng Barangay",
        "Secretary": "Kalihim",
        "Staff Member": "Kawani",
        "User": "Gumagamit",
        "Cloud Synced": "Naka-sync sa Cloud",
        "Open notifications": "Buksan ang mga abiso",
        "Notifications Dropdown": "Listahan ng mga Abiso",
        "Mark all as read": "Markahan lahat bilang nabasa",
        "All": "Lahat",
        "Urgent": "Agaran",
        "Deadlines": "Mga Takdang Panahon",
        "Updates": "Mga Update",
        "Loading notifications...": "Kinukuha ang mga abiso...",
        "View all in Notifications Inbox": "Tingnan lahat sa Inbox ng mga Abiso",
        "Toggle navigation": "Buksan o isara ang nabigasyon",

        // Reusable forms, tables, states, and account controls
        "Actions": "Mga Aksyon",
        "Status": "Katayuan",
        "Date": "Petsa",
        "Time": "Oras",
        "Name": "Pangalan",
        "Email": "Email",
        "Phone": "Telepono",
        "Address": "Tirahan",
        "Role": "Tungkulin",
        "Description": "Paglalarawan",
        "Category": "Kategorya",
        "Reference": "Sanggunian",
        "Created": "Ginawa",
        "Updated": "In-update",
        "Active": "Aktibo",
        "Inactive": "Hindi Aktibo",
        "Approved": "Inaprubahan",
        "Rejected": "Tinanggihan",
        "Draft": "Burador",
        "Open": "Bukas",
        "Closed": "Sarado",
        "View": "Tingnan",
        "Edit": "I-edit",
        "Delete": "Tanggalin",
        "Add": "Magdagdag",
        "Create": "Gumawa",
        "Update": "I-update",
        "Remove": "Alisin",
        "Clear": "I-clear",
        "Reset": "I-reset",
        "Apply": "Ilapat",
        "Refresh": "I-refresh",
        "Upload": "Mag-upload",
        "Choose file": "Pumili ng file",
        "No file chosen": "Walang napiling file",
        "Previous": "Nakaraan",
        "First": "Una",
        "Last": "Huli",
        "Yes": "Oo",
        "No": "Hindi",
        "None": "Wala",
        "Unknown": "Hindi Alam",
        "Loading...": "Kinukuha...",
        "No records found.": "Walang nakitang tala.",
        "Search...": "Maghanap...",
        "Select...": "Pumili...",
        "Select status": "Pumili ng katayuan",
        "Select role": "Pumili ng tungkulin",
        "Select category": "Pumili ng kategorya",
        "Start date": "Petsa ng simula",
        "End date": "Petsa ng pagtatapos",
        "From": "Mula",
        "To": "Hanggang",
        "Showing": "Ipinapakita",
        "of": "sa",
        "results": "mga resulta",
        "Required": "Kinakailangan",
        "Optional": "Opsyonal",
        "Save Changes": "I-save ang mga Pagbabago",
        "Discard Changes": "Huwag Ituloy ang mga Pagbabago",
        "Change Password": "Palitan ang Password",
        "Current Password": "Kasalukuyang Password",
        "New Password": "Bagong Password",
        "Confirm Password": "Kumpirmahin ang Password",
        "Personal Account Settings": "Mga Personal na Setting ng Account",
        "System & Account Settings": "Mga Setting ng Sistema at Account",
        "Operational Settings": "Mga Setting ng Operasyon",
        "Profile": "Profile",
        "Password & Security": "Password at Seguridad",
        "Language / Wika": "Wika / Language",

        // Staff dashboards and operational workspaces
        "BPSO Intake & Blotter Pipeline": "Daloy ng Intake at Blotter ng BPSO",
        "Incoming grievances needing verification, blotter recording, and LISO forwarding.": "Mga bagong reklamo na kailangang beripikahin, itala sa blotter, at ipasa sa LISO.",
        "Incoming complaints, anonymous reports, incomplete notices, and LISO forwards": "Mga bagong reklamo, anonymous na ulat, abiso sa kulang na detalye, at pagpasa sa LISO",
        "Quick BPSO Actions": "Mabilisang Aksyon ng BPSO",
        "+ Record BPSO Blotter": "+ Magtala ng BPSO Blotter",
        "+ Walk-in Intake": "+ Magtala ng Walk-in",
        "Open Complaints & Blotter Desk →": "Buksan ang Tanggapan ng Reklamo at Blotter →",
        "Forwarded to Lupon": "Naipasa sa Lupon",
        "Forwarding Rate": "Antas ng Pagpasa",
        "Needs BPSO Verification": "Kailangan ng Beripikasyon ng BPSO",
        "Incomplete (Notice)": "Kulang (May Abiso)",
        "Incomplete (Rejected)": "Kulang (Tinanggihan)",
        "Anonymous Filed": "Naihain nang Anonymous",
        "LISO Duty & Screening Overview": "Buod ng Duty at Pagsusuri ng LISO",
        "Awaiting Screening (Duty Day)": "Naghihintay ng Pagsusuri (Araw ng Duty)",
        "Blotters forwarded on your duty day & scheduled Paanyaya / Conciliation": "Mga blotter na ipinasa sa araw ng iyong duty at mga nakatakdang Paanyaya / Konsilyasyon",
        "Blotters forwarded to LISO on your assigned duty day, plus cases you approved for Paanyaya and scheduled hearings.": "Mga blotter na ipinasa sa LISO sa araw ng iyong duty, kasama ang mga kasong inaprubahan mo para sa Paanyaya at mga nakatakdang pagdinig.",
        "Approved for Paanyaya": "Inaprubahan para sa Paanyaya",
        "Open LISO Cases →": "Buksan ang mga Kaso ng LISO →",
        "My Duty Day Hearing Calendar": "Kalendaryo ng Pagdinig sa Araw ng Aking Duty",
        "Duty Day Action & Schedule Stream": "Daloy ng mga Aksyon at Iskedyul sa Araw ng Duty",
        "Assigned Duty Day": "Itinalagang Araw ng Duty",
        "Scheduled on Duty": "Nakatakda sa Duty",
        "Checking duty status…": "Sinusuri ang katayuan ng duty…",
        "Checking assigned schedule…": "Sinusuri ang nakatalagang iskedyul…",
        "Lupon Court Room": "Silid ng Pagdinig ng Lupon",
        "Lupon Court Session": "Sesyon ng Pagdinig ng Lupon",
        "Quick Attendance / Check-In": "Mabilisang Pagtala ng Pagdalo",
        "Pangkat Conciliation & Duty Hearings": "Konsilyasyon ng Pangkat at mga Pagdinig sa Duty",
        "My Assigned Pangkat Cases": "Mga Kaso ng Pangkat na Nakatalaga sa Akin",
        "Active cases assigned to you as Chairperson, Secretary, or Member with one-click Digital Case Dossier access.": "Mga aktibong kasong nakatalaga sa iyo bilang Tagapangulo, Kalihim, o Miyembro na may mabilis na access sa Digital Case Dossier.",
        "Open Cases & Assignments →": "Buksan ang mga Kaso at Takdang Gawain →",
        "Digital Case Dossier": "Digital na Dossier ng Kaso",
        "Print Dossier": "I-print ang Dossier",
        "Loading full case dossier...": "Kinukuha ang buong dossier ng kaso...",
        "Quick review of complaint details, parties, contact information, and prior agreements": "Mabilisang pagsusuri ng detalye ng reklamo, mga panig, impormasyon sa pakikipag-ugnayan, at mga naunang kasunduan",
        "Paanyaya next actions": "Mga susunod na aksyon sa Paanyaya",
        "Needs Paanyaya Setup": "Kailangang Ihanda ang Paanyaya",
        "Needs schedule & Summons Server assignment.": "Kailangan ng iskedyul at pagtatalaga ng Tagapagdala ng Patawag.",
        "Open Paanyaya Table →": "Buksan ang Talaan ng Paanyaya →",
        "Stage 0 · LISO-Approved Workflow": "Yugto 0 · Daloy na Inaprubahan ng LISO",
        "LISO-approved pre-mediation invitations, server deliveries, and dialogue follow-ups ordered newest to oldest.": "Mga imbitasyon bago ang medyasyon na inaprubahan ng LISO, paghahatid, at follow-up sa pag-uusap mula pinakabago hanggang pinakaluma.",
        "No LISO-approved complaints are currently waiting for Paanyaya preparation or follow-up.": "Walang reklamong inaprubahan ng LISO na naghihintay ng paghahanda o follow-up sa Paanyaya.",
        "Show Needs Paanyaya →": "Ipakita ang Kailangang Ihanda sa Paanyaya →",
        "Field Dispatch & Service Pipeline": "Daloy ng Dispatch at Paghahatid sa Field",
        "Pending field deliveries, Officer's Returns, and served notices.": "Mga nakabinbing paghahatid, Officer's Return, at mga naihatid na abiso.",
        "Pending Deliveries": "Mga Nakabinbing Paghahatid",
        "Awaiting Server": "Naghihintay ng Tagapagdala",
        "Delivery & Case Updates": "Mga Update sa Paghahatid at Kaso",
        "Delivery Rate": "Antas ng Paghahatid",
        "Open Field Dispatch →": "Buksan ang Field Dispatch →",
        "Open Proof of Service →": "Buksan ang Patunay ng Paghahatid →",
        "Attach Photo Proof": "Maglakip ng Larawang Patunay",
        "Log Officer's Return": "Itala ang Officer's Return",
        "Delivery Notes / Remarks": "Mga Tala / Puna sa Paghahatid",
        "Recipient / Receiving Party Name": "Pangalan ng Tumanggap",
        "Recipient Name (Role)": "Pangalan ng Tumanggap (Tungkulin)",
        "Served Personally": "Personal na Naihatid",
        "Served via Substituted Service (Adult Household Member)": "Naihatid sa Pamamagitan ng Kapalit na Serbisyo (Nasa Hustong Gulang na Kasambahay)",
        "Refused to Sign / Tendered": "Tumangging Lumagda / Inialok",
        "Unserved — Address Not Found": "Hindi Naihatid — Hindi Natagpuan ang Tirahan",
        "Unserved — No One Home": "Hindi Naihatid — Walang Tao sa Bahay",
        "Unserved — Party Moved Out": "Hindi Naihatid — Lumipat na ang Panig",
        "Unserved — Out of Town / Deceased": "Hindi Naihatid — Wala sa Bayan / Pumanaw",
        "Barangay Justice Summary & Oversight": "Buod at Pangangasiwa ng Katarungang Pambarangay",
        "Paanyaya invitations, Mediation & Pangkat Conciliation dockets, and KP Form records.": "Mga imbitasyon sa Paanyaya, docket ng Medyasyon at Konsilyasyon ng Pangkat, at mga tala ng KP Form.",
        "Documents, KP Forms & Hearing Minutes": "Mga Dokumento, KP Form, at Katitikan ng Pagdinig",
        "Barangay Justice records, generated KP Forms, hearing minutes, and LTIA reporting.": "Mga tala ng Katarungang Pambarangay, nabuong KP Form, katitikan ng pagdinig, at mga ulat ng LTIA.",
        "Create Reports": "Gumawa ng mga Ulat",
        "Monitor official records and generate Barangay Justice / LTIA reports": "Subaybayan ang mga opisyal na tala at gumawa ng mga ulat ng Katarungang Pambarangay / LTIA",
        "Secretary Reports & Tools": "Mga Ulat at Kasangkapan ng Kalihim",
        "Monthly Report": "Buwanang Ulat",
        "Quarterly Report": "Ulat Kada Tatlong Buwan",
        "LTIA & Settlement Rate": "LTIA at Antas ng Pagkakasundo",
        "Purok & Blocks": "Mga Purok at Block",
        "Hearing Calendar": "Kalendaryo ng Pagdinig",
        "Full calendar →": "Buong kalendaryo →",
        "Generate LTIA Report →": "Gumawa ng Ulat ng LTIA →",
        "Reports →": "Mga Ulat →",
        "All Upcoming Scheduled Sessions": "Lahat ng Paparating na Nakatakdang Sesyon",
        "Today's Schedule": "Iskedyul Ngayon",
        "Loading today's schedule...": "Kinukuha ang iskedyul ngayong araw...",
        "No blotter or intake records found yet.": "Wala pang nakitang tala ng blotter o intake.",
        "No complaint or case records found yet.": "Wala pang nakitang tala ng reklamo o kaso.",
        "No items match your current filter or search.": "Walang item na tumutugma sa kasalukuyang filter o paghahanap.",
        "No records match your current filter.": "Walang tala na tumutugma sa kasalukuyang filter.",
        "Action Needed": "Kailangang Aksyonan",
        "Follow-up Needed": "Kailangan ng Follow-up",
        "Formal Cases (Docketed)": "Mga Pormal na Kaso (Naka-docket)",
        "Paanyaya / Pre-Docket": "Paanyaya / Bago ang Docket",
        "CFA / Docketed": "CFA / Naka-docket",
        "Cases with Active Sessions": "Mga Kasong may Aktibong Sesyon",
        "With Recorded Minutes": "May Naitalang Katitikan",
        "Minutes Recorded": "Naitala ang Katitikan",
        "Save Draft": "I-save ang Burador",
        "Hide": "Itago",
        "See Progress →": "Tingnan ang Progreso →",
        "Back to Dispatch List": "Bumalik sa Listahan ng Dispatch",
        "Address not specified": "Hindi tinukoy ang tirahan",
        "All caught up": "Wala nang nakabinbing gawain",
        "All Concerns & Cases": "Lahat ng Reklamo at Kaso",
        "All Concerns & Routes": "Lahat ng Reklamo at Ruta",
        "Case #": "Kaso #",
        "Delay Remarks (Optional)": "Puna sa Pagkaantala (Opsyonal)",
        "KP Forms, hearing minutes, and case disposition status": "Mga KP Form, katitikan ng pagdinig, at katayuan ng disposisyon ng kaso",
        "LISO-approved blotter": "Blotter na inaprubahan ng LISO",
        "Loading updates...": "Kinukuha ang mga update...",
        "Mediation Hearing": "Pagdinig sa Medyasyon",
        "Needs Verification": "Kailangan ng Beripikasyon",
        "Next →": "Susunod →",
        "Open LTIA & Transmittals →": "Buksan ang LTIA at mga Transmittal →",
        "Paanyaya, KP 8/KP 9 Summons, and optional Settlement Certificates": "Paanyaya, Patawag na KP 8/KP 9, at opsyonal na Sertipiko ng Kasunduan",
        "Puroks": "Mga Purok",
        "Served": "Naihatid",
        "Set by Admin": "Itinakda ng Admin",
        "Settled (KP 16)": "Naayos (KP 16)",
        "Showing only Paanyaya, Mediation & Conciliation scheduled for today": "Ipinapakita lamang ang Paanyaya, Medyasyon, at Konsilyasyong nakatakda ngayong araw",
        "The Paanyaya queue is currently unavailable. Please refresh or check database connectivity.": "Kasalukuyang hindi magamit ang talaan ng Paanyaya. I-refresh ang pahina o suriin ang koneksyon sa database.",
        "Total Assigned": "Kabuuang Nakatalaga",
        "Total Visible": "Kabuuang Nakikita",
        "Documents & Minutes Overview": "Buod ng mga Dokumento at Katitikan",
        "LTIA Form 06 (Yearly / Quarterly / Monthly)": "LTIA Form 06 (Taunan / Kada Tatlong Buwan / Buwanan)",
        "Edit / Add Purok Blocks →": "I-edit / Magdagdag ng mga Block sa Purok →",
        "LISO Duty: OFF · Go ON": "Duty ng LISO: NAKA-OFF · I-ON",
        "LISO Duty: ON ✓ · Go OFF": "Duty ng LISO: NAKA-ON ✓ · I-OFF",
        "Submit Delivery Status": "Isumite ang Katayuan ng Paghahatid"
    };

    const PREFIX_DICTIONARY = {
        "BPSO Desk Dashboard —": "Talaan ng BPSO Desk —",
        "Lupon / LISO Dashboard —": "Talaan ng Lupon / LISO —",
        "Lupon Clerk Dashboard —": "Talaan ng Klerk ng Lupon —",
        "Summons Server Dashboard —": "Talaan ng Tagapagdala ng Patawag —",
        "Secretary Dashboard —": "Talaan ng Kalihim —",
        "Showing ": "Ipinapakita ",
        "Active (": "Aktibo (",
        "Pending (": "Nakabinbin (",
        "Served (": "Naihatid (",
        "Settled (": "Naayos (",
        "Awaiting (": "Naghihintay (",
        "Follow-up (": "Follow-up (",
        "Paanyaya (": "Paanyaya (",
        "Mediation (": "Medyasyon (",
        "Conciliation (": "Konsilyasyon (",
        "Today's Schedule (": "Iskedyul Ngayon ("
    };

    // State tracking
    let currentLang = DEFAULT_LANG;
    try {
        const savedLang = localStorage.getItem(STORAGE_KEY);
        if (savedLang === 'tl' || savedLang === 'en') {
            currentLang = savedLang;
        }
    } catch (e) {
        currentLang = DEFAULT_LANG;
    }

    // WeakMaps keep the original English UI intact when switching repeatedly.
    const originalTextMap = new WeakMap();
    const originalAttributeMap = new WeakMap();

    /**
     * Bidirectional attribute-based translation for Tagalog-default pages (Resident Portal).
     * Supports data-en, data-en-html, data-en-placeholder, data-en-title, data-en-aria-label, data-en-label, data-en-alt.
     */
    function applyAuthoredTranslations(root, lang) {
        if (!root) return;

        const attrPairs = [
            ['en', 'tl', 'text'],
            ['en-html', 'tl-html', 'html'],
            ['en-placeholder', 'tl-placeholder', 'placeholder'],
            ['en-title', 'tl-title', 'title'],
            ['en-aria-label', 'tl-aria-label', 'aria-label'],
            ['en-label', 'tl-label', 'label'],
            ['en-alt', 'tl-alt', 'alt']
        ];

        const processTarget = (el) => {
            if (!el || el.nodeType !== Node.ELEMENT_NODE) return;
            for (const [enKey, tlKey, targetKind] of attrPairs) {
                const enAttr = `data-${enKey}`;
                const tlAttr = `data-${tlKey}`;
                if (!el.hasAttribute(enAttr) && !el.hasAttribute(tlAttr)) continue;

                // Resident pages are authored in Tagalog and normally provide data-en.
                // Staff pages are authored in English and can provide data-tl. Capture the
                // authored side once so both directions always restore losslessly.
                if (!el.hasAttribute(enAttr) && el.hasAttribute(tlAttr)) {
                    const authoredEn = targetKind === 'text'
                        ? el.textContent
                        : (targetKind === 'html' ? el.innerHTML : (el.getAttribute(targetKind) ?? ''));
                    el.setAttribute(enAttr, authoredEn);
                }
                if (!el.hasAttribute(tlAttr) && el.hasAttribute(enAttr)) {
                    const authoredTl = targetKind === 'text'
                        ? el.textContent
                        : (targetKind === 'html' ? el.innerHTML : (el.getAttribute(targetKind) ?? ''));
                    const authoredEn = el.getAttribute(enAttr) ?? '';
                    const inferredTl = !isTagalogDefaultPage && authoredTl === authoredEn
                        ? translateString(authoredTl)
                        : authoredTl;
                    if (inferredTl !== authoredEn || isTagalogDefaultPage) {
                        el.setAttribute(tlAttr, inferredTl);
                    }
                }

                if (lang === 'en') {
                    const nextVal = el.getAttribute(enAttr) ?? '';
                    if (targetKind === 'text') {
                        if (el.textContent !== nextVal) el.textContent = nextVal;
                    } else if (targetKind === 'html') {
                        if (el.innerHTML !== nextVal) el.innerHTML = nextVal;
                    } else {
                        if (el.getAttribute(targetKind) !== nextVal) el.setAttribute(targetKind, nextVal);
                    }
                } else if (el.hasAttribute(tlAttr)) {
                    const prevVal = el.getAttribute(tlAttr) ?? '';
                    if (targetKind === 'text') {
                        if (el.textContent !== prevVal) el.textContent = prevVal;
                    } else if (targetKind === 'html') {
                        if (el.innerHTML !== prevVal) el.innerHTML = prevVal;
                    } else {
                        if (el.getAttribute(targetKind) !== prevVal) el.setAttribute(targetKind, prevVal);
                    }
                }
            }
        };

        if (root === document.body) {
            const titleEl = document.querySelector('head > title[data-en], head > title[data-tl]');
            if (titleEl) {
                processTarget(titleEl);
                document.title = titleEl.textContent;
            }
        }

        if (root.nodeType === Node.ELEMENT_NODE) {
            processTarget(root);
            const selector = '[data-en],[data-tl],[data-en-html],[data-tl-html],[data-en-placeholder],[data-tl-placeholder],[data-en-title],[data-tl-title],[data-en-aria-label],[data-tl-aria-label],[data-en-label],[data-tl-label],[data-en-alt],[data-tl-alt]';
            root.querySelectorAll(selector).forEach(processTarget);
        }
    }

    /**
     * Determines whether an element should be ignored from translation.
     * Prevents altering form values, inputs, code, or internal identifiers.
     */
    function shouldSkipElement(el) {
        if (!el || el.nodeType !== Node.ELEMENT_NODE) return true;
        const tag = el.tagName.toLowerCase();
        if (['script', 'style', 'code', 'pre'].includes(tag)) {
            return true;
        }
        if (el.hasAttribute('data-no-i18n') || el.classList.contains('no-translate')) {
            return true;
        }
        // Skip user-editable fields or contenteditable
        if (el.isContentEditable) return true;
        // Explicit bilingual copy is handled by applyAuthoredTranslations().
        const hasTextPair = el.hasAttribute('data-en') && el.hasAttribute('data-tl');
        const hasHtmlPair = el.hasAttribute('data-en-html') && el.hasAttribute('data-tl-html');
        if (hasTextPair || hasHtmlPair) {
            return true;
        }
        return false;
    }

    function translateElementAttributes(el, lang) {
        if (!el || el.nodeType !== Node.ELEMENT_NODE) return;
        const names = ['placeholder', 'title', 'aria-label', 'alt'];
        let originals = originalAttributeMap.get(el);
        if (!originals) {
            originals = {};
            originalAttributeMap.set(el, originals);
        }

        names.forEach((name) => {
            if (!el.hasAttribute(name)) return;
            if (el.hasAttribute(`data-en-${name}`) && el.hasAttribute(`data-tl-${name}`)) return;
            if (!(name in originals)) originals[name] = el.getAttribute(name) ?? '';
            el.setAttribute(name, lang === 'tl' ? translateString(originals[name]) : originals[name]);
        });

        if (el instanceof HTMLInputElement && ['button', 'submit', 'reset'].includes(el.type)) {
            if (!('value' in originals)) originals.value = el.value;
            el.value = lang === 'tl' ? translateString(originals.value) : originals.value;
        }
    }

    /**
     * Translates a single text string if a match exists.
     */
    function translateString(str) {
        if (!str || typeof str !== 'string') return str;
        const trimmed = str.trim();
        if (!trimmed) return str;

        if (DICTIONARY[trimmed]) {
            return str.replace(trimmed, DICTIONARY[trimmed]);
        }

        for (const [prefix, translatedPrefix] of Object.entries(PREFIX_DICTIONARY)) {
            if (trimmed.startsWith(prefix)) {
                return str.replace(trimmed, translatedPrefix + trimmed.slice(prefix.length));
            }
        }

        const countedCases = trimmed.match(/^(\d+)\s+Cases?(\s+\(Chairperson\))?$/i);
        if (countedCases) {
            return str.replace(trimmed, `${countedCases[1]} Kaso${countedCases[2] ? ' (Tagapangulo)' : ''}`);
        }
        const countedSchedules = trimmed.match(/^(\d+)\s+Schedules?$/i);
        if (countedSchedules) {
            return str.replace(trimmed, `${countedSchedules[1]} Iskedyul`);
        }
        const servedCount = trimmed.match(/^(\d+)\s+of\s+(\d+)\s+served$/i);
        if (servedCount) {
            return str.replace(trimmed, `${servedCount[1]} sa ${servedCount[2]} ang naihatid`);
        }
        const settledCount = trimmed.match(/^(\d+)\s+cases?\s+settled$/i);
        if (settledCount) {
            return str.replace(trimmed, `${settledCount[1]} kaso ang naayos`);
        }

        // Substring replacements for core terms if part of phrases
        let result = str;
        if (result.includes('Complainant') && !result.includes('Nagsusumbong')) {
            result = result.replace(/\bComplainant\b/g, 'Nagsusumbong');
        }
        if (result.includes('Respondent') && !result.includes('Inirereklamo')) {
            result = result.replace(/\bRespondent\b/g, 'Inirereklamo');
        }
        if (result.includes('Complaint Substance') && !result.includes('Pinag-ugatan ng Usapin')) {
            result = result.replace(/Complaint Substance/g, 'Pinag-ugatan ng Usapin');
        }
        return result;
    }

    /**
     * Walks the DOM starting from a root node and translates text nodes.
     */
    function applyTranslationsToNode(node, lang) {
        if (!node) return;

        if (node.nodeType === Node.TEXT_NODE) {
            const parent = node.parentElement;
            if (!parent || shouldSkipElement(parent)) return;

            const text = node.nodeValue;
            if (!text || !text.trim()) return;

            if (lang === 'tl') {
                if (!originalTextMap.has(node)) {
                    originalTextMap.set(node, text);
                }
                const translated = translateString(text);
                if (translated !== text) {
                    node.nodeValue = translated;
                }
            } else {
                // Restore English
                if (originalTextMap.has(node)) {
                    node.nodeValue = originalTextMap.get(node);
                }
            }
            return;
        }

        if (node.nodeType === Node.ELEMENT_NODE) {
            translateElementAttributes(node, lang);
            if (shouldSkipElement(node)) return;

            // Recurse children
            for (let i = 0; i < node.childNodes.length; i++) {
                applyTranslationsToNode(node.childNodes[i], lang);
            }
        }
    }

    /**
     * Updates the Navbar language pills UI.
     */
    function updateTogglePills(lang) {
        const pillEn = document.getElementById('langPillEn');
        const pillTl = document.getElementById('langPillTl');
        const toggleBtn = document.getElementById('langSwitchToggle');

        if (pillEn && pillTl) {
            if (lang === 'tl') {
                pillEn.classList.remove('active');
                pillTl.classList.add('active');
            } else {
                pillTl.classList.remove('active');
                pillEn.classList.add('active');
            }
        }

        // Keep Sidebar footer quick switcher and Settings Language buttons in sync
        const sbEn = document.getElementById('sidebarLangEnBtn');
        const sbTl = document.getElementById('sidebarLangTlBtn');
        if (sbEn && sbTl) {
            sbEn.classList.toggle('is-active', lang !== 'tl');
            sbTl.classList.toggle('is-active', lang === 'tl');
        }

        const setEn = document.getElementById('settingsLangEnBtn');
        const setTl = document.getElementById('settingsLangTlBtn');
        if (setEn && setTl) {
            setEn.classList.toggle('is-active', lang !== 'tl');
            setTl.classList.toggle('is-active', lang === 'tl');
        }

        const profSelect = document.getElementById('profileLangSelect');
        if (profSelect) {
            const wantVal = lang === 'tl' ? 'fil' : 'en';
            if (profSelect.value !== wantVal) {
                profSelect.value = wantVal;
            }
        }

        if (toggleBtn) {
            toggleBtn.setAttribute('data-active-lang', lang);
            toggleBtn.setAttribute('title', lang === 'tl' ? 'Kasalukuyang Wika: Tagalog (I-click para mag-English)' : 'Current Language: English (Click for Tagalog)');
        }

        document.documentElement.setAttribute('data-agap-lang', lang);
        document.documentElement.lang = (lang === 'tl' ? 'fil' : 'en');
    }

    /**
     * Applies the current language across the whole document.
     */
    function setLanguage(lang) {
        currentLang = (lang === 'tl') ? 'tl' : 'en';
        try {
            localStorage.setItem(STORAGE_KEY, currentLang);
        } catch (e) {}

        updateTogglePills(currentLang);
        applyAuthoredTranslations(document.body, currentLang);
        if (!isTagalogDefaultPage) {
            applyTranslationsToNode(document.body, currentLang);
        }

        window.dispatchEvent(new CustomEvent('agapLanguageChanged', { detail: { language: currentLang } }));
    }

    /**
     * Global Toggle Function triggered from Navbar.
     */
    window.toggleAppLanguage = function () {
        const nextLang = (currentLang === 'en') ? 'tl' : 'en';
        setLanguage(nextLang);
    };

    window.getAppLanguage = function () {
        return currentLang;
    };

    window.setAppLanguage = setLanguage;

    window.getKpFormLanguage = function () {
        try {
            return localStorage.getItem('agap_kp_form_lang') || 'fil';
        } catch (e) {
            return 'fil';
        }
    };

    window.setKpFormLanguage = function (formLang) {
        const clean = (formLang === 'en') ? 'en' : 'fil';
        try {
            localStorage.setItem('agap_kp_form_lang', clean);
        } catch (e) {}
        return clean;
    };

    /**
     * Translates a string for JS usage without touching payloads.
     */
    window.t = function (key) {
        if (currentLang === 'tl' && DICTIONARY[key]) {
            return DICTIONARY[key];
        }
        return key;
    };

    // Observe dynamic elements (e.g. AJAX rendered cards, tables, modals)
    let observer = null;
    function initObserver() {
        if (!window.MutationObserver) return;
        observer = new MutationObserver(mutations => {
            mutations.forEach(m => {
                m.addedNodes.forEach(addedNode => {
                    if (addedNode.nodeType === Node.ELEMENT_NODE) {
                        applyAuthoredTranslations(addedNode, currentLang);
                    }
                    if (!isTagalogDefaultPage && currentLang === 'tl' && (addedNode.nodeType === Node.ELEMENT_NODE || addedNode.nodeType === Node.TEXT_NODE)) {
                        applyTranslationsToNode(addedNode, currentLang);
                    }
                });
            });
        });

        observer.observe(document.body, {
            childList: true,
            subtree: true
        });
    }

    // Shared Stepped Font Size Slider with 4 discrete points (0..3)
    const FONT_SCALE_STEPS = {
        0: { px: '14px', label: '14px · Compact', large: false },
        1: { px: '16px', label: '16px · Normal', large: false },
        2: { px: '18px', label: '18px · Large', large: true },
        3: { px: '20px', label: '20px · XL', large: true }
    };

    const resolveSavedFontStep = () => {
        try {
            const raw = localStorage.getItem('agap_font_scale_step');
            if (raw !== null && FONT_SCALE_STEPS[Number(raw)]) return Number(raw);
            if (localStorage.getItem('agap_lupon_font_size') === 'large') return 2;
        } catch (e) {}
        return 1;
    };

    const syncFontSliderUI = (step) => {
        const meta = FONT_SCALE_STEPS[step] || FONT_SCALE_STEPS[1];
        document.documentElement.style.fontSize = meta.px;
        document.documentElement.setAttribute('data-agap-font-step', String(step));
        if (document.body) {
            document.body.classList.toggle('font-size-large', Boolean(meta.large));
        }
        document.querySelectorAll('.agap-font-range').forEach((input) => {
            if (String(input.value) !== String(step)) input.value = String(step);
        });
        document.querySelectorAll('.agap-slider-point[data-font-step]').forEach((btn) => {
            const btnStep = Number(btn.getAttribute('data-font-step'));
            btn.classList.toggle('is-active', btnStep === step);
            btn.classList.toggle('is-passed', btnStep < step);
        });
        document.querySelectorAll('[data-font-size-badge]').forEach((badge) => {
            badge.textContent = meta.label;
        });
    };

    window.getAgapFontStep = () => resolveSavedFontStep();

    window.setAgapFontStep = (nextStep) => {
        const clamped = Math.max(0, Math.min(3, parseInt(nextStep, 10) || 0));
        const meta = FONT_SCALE_STEPS[clamped] || FONT_SCALE_STEPS[1];
        try {
            localStorage.setItem('agap_font_scale_step', String(clamped));
            localStorage.setItem('agap_lupon_font_size', meta.large ? 'large' : 'normal');
        } catch (e) {}
        syncFontSliderUI(clamped);
        window.dispatchEvent(new CustomEvent('agapFontScaleChanged', { detail: { step: clamped, px: meta.px } }));
    };

    const bindFontSliders = () => {
        const initialStep = resolveSavedFontStep();
        syncFontSliderUI(initialStep);
        document.querySelectorAll('.agap-font-range').forEach((input) => {
            if (input.dataset.fontBound === '1') return;
            input.dataset.fontBound = '1';
            const onSlide = () => window.setAgapFontStep(input.value);
            input.addEventListener('input', onSlide);
            input.addEventListener('change', onSlide);
        });
        document.querySelectorAll('.agap-slider-point[data-font-step]').forEach((btn) => {
            if (btn.dataset.fontBound === '1') return;
            btn.dataset.fontBound = '1';
            btn.addEventListener('click', () => window.setAgapFontStep(btn.getAttribute('data-font-step')));
        });
    };

    // Initialize when DOM is ready
    const bootI18nAndFont = () => {
        updateTogglePills(currentLang);
        bindFontSliders();
        applyAuthoredTranslations(document.body, currentLang);
        if (!isTagalogDefaultPage && currentLang === 'tl') {
            applyTranslationsToNode(document.body, 'tl');
        }
        if (currentLang !== DEFAULT_LANG) {
            window.dispatchEvent(new CustomEvent('agapLanguageChanged', { detail: { language: currentLang } }));
        }
        initObserver();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootI18nAndFont);
    } else {
        bootI18nAndFont();
    }
})();
