<?php
/**
 * Official KP Forms Preview & Multi-Panel Pangkat Notices Modal
 * Includes:
 * 1. Tri-Panel Pangkat Notices Modal (KP Forms 10, 11, and 12) with Officer's Return link
 * 2. Fit-to-Document Single KP Form Preview Modal (Legal 8.5" x 14", Zoom-to-fit, Arial typography)
 */
?>

<!-- ======================================================================= -->
<!-- 1. PANGKAT NOTICES MODAL: 3-FORM SWITCHER + SIDE-BY-SIDE LIVE EDITOR    -->
<!--    (KP Form 10, KP Form 11, and KP Form 12 — Matching Paanyaya Format)  -->
<!-- ======================================================================= -->
<style>
.pangkat-switcher-bar {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 8px;
    padding: 10px 20px;
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    flex: 0 0 auto;
}
.pangkat-switch-btn {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    padding: 9px 12px;
    border-radius: 8px;
    border: 1.5px solid #cbd5e1;
    background: #ffffff;
    color: #334155;
    cursor: pointer;
    text-align: left;
    transition: all 0.15s ease;
    position: relative;
}
.pangkat-switch-btn:hover {
    border-color: #94a3b8;
    background: #f1f5f9;
}
.pangkat-switch-btn.is-active {
    border-color: #0f766e;
    background: #f0fdfa;
    color: #0f172a;
    box-shadow: 0 0 0 1px #0f766e inset;
}
.pangkat-switch-top {
    display: flex;
    align-items: center;
    gap: 6px;
    width: 100%;
    font-weight: 800;
    font-size: 0.84rem;
}
.pangkat-switch-badge {
    font-size: 0.68rem;
    font-weight: 700;
    padding: 1px 7px;
    border-radius: 999px;
    background: #e2e8f0;
    color: #334155;
}
.pangkat-switch-btn.is-active .pangkat-switch-badge {
    background: #0f766e;
    color: #ffffff;
}
.pangkat-switch-sub {
    font-size: 0.72rem;
    color: #64748b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 100%;
}
.pangkat-switch-dirty {
    display: none;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #d97706;
    margin-left: auto;
    flex-shrink: 0;
}
.pangkat-switch-btn.is-dirty .pangkat-switch-dirty {
    display: inline-block;
}
.pangkat-editor-split {
    display: grid;
    grid-template-columns: minmax(320px, 420px) 1fr;
    flex: 1 1 0;
    min-height: 0;
    overflow: hidden;
}
.pangkat-editor-sidebar {
    padding: 16px 18px;
    border-right: 1px solid #e2e8f0;
    overflow-y: auto;
    background: #ffffff;
    display: flex;
    flex-direction: column;
    gap: 12px;
}
.pangkat-editor-section {
    padding: 10px 12px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.pangkat-editor-section-title {
    font-size: 0.72rem;
    font-weight: 800;
    color: #475569;
    text-transform: uppercase;
    letter-spacing: 0.04em;
}
.pangkat-editor-field {
    font-size: 0.78rem;
    font-weight: 700;
    color: #334155;
    display: block;
}
.pangkat-editor-field input,
.pangkat-editor-field select,
.pangkat-editor-field textarea {
    width: 100%;
    margin-top: 4px;
    padding: 7px 9px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    font-size: 0.82rem;
    color: #0f172a;
    background: #ffffff;
    box-sizing: border-box;
    font-family: inherit;
}
.pangkat-editor-field input:focus,
.pangkat-editor-field select:focus,
.pangkat-editor-field textarea:focus {
    outline: none;
    border-color: #0f766e;
    box-shadow: 0 0 0 2px rgba(15, 118, 110, 0.14);
}
.pangkat-editor-row-2 {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}
.pangkat-preview-pane {
    background: #475569;
    display: flex;
    flex-direction: column;
    min-height: 0;
    overflow: hidden;
}
.pangkat-preview-toolbar {
    padding: 8px 14px;
    background: #334155;
    color: #e2e8f0;
    font-size: 0.78rem;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    flex: 0 0 auto;
}
@media (max-width: 960px) {
    .pangkat-switcher-bar { grid-template-columns: 1fr; }
    .pangkat-editor-split { grid-template-columns: 1fr; overflow-y: auto; }
    .pangkat-editor-sidebar { border-right: none; border-bottom: 1px solid #e2e8f0; max-height: 45vh; }
    .pangkat-preview-pane { min-height: 480px; }
}
</style>

<div id="pangkatNoticesModal" class="modal" style="display: none; padding: 12px; box-sizing: border-box; align-items: center; justify-content: center; z-index: 9999;">
    <div class="modal-content pangkat-modal-content" style="max-width: 1320px; width: 96vw; height: calc(100vh - 24px); max-height: calc(100vh - 24px); display: flex; flex-direction: column; padding: 0; border-radius: 14px; overflow: hidden; box-shadow: 0 25px 35px -5px rgba(15, 23, 42, 0.32), 0 10px 10px -5px rgba(15, 23, 42, 0.08); background: #fff; box-sizing: border-box;">

        <!-- Modal Header -->
        <div class="modal-header" style="padding: 13px 20px; margin-bottom: 0; border-bottom: 1px solid #e2e8f0; background: #ffffff; flex: 0 0 auto; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap;">
            <div>
                <h2 id="pangkatModalTitle" style="font-size: 1.12rem; font-weight: 800; color: #0f172a; margin: 0; line-height: 1.2;">
                    Pangkat ng Tagapagkasundo Official Notices &amp; Summons
                </h2>
                <p id="pangkatModalSubtitle" style="margin: 2px 0 0; font-size: 0.79rem; color: #64748b; line-height: 1.3;">
                    Select a KP form below to edit fields in real time, preview full-width, print, or download PDF.
                </p>
            </div>
            <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                <button type="button" id="btnPangkatActivePrint" class="btn-secondary" onclick="printActivePangkatForm()" style="font-size: 0.8rem; padding: 6px 12px; display: inline-flex; align-items: center; gap: 5px;" title="Print the currently selected KP Form">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
                    <span id="btnPangkatActivePrintLabel">Print KP Form 10</span>
                </button>
                <a href="#" id="btnPangkatActivePdf" class="btn-secondary" target="_blank" rel="noopener" style="font-size: 0.8rem; padding: 6px 12px; text-decoration: none; display: inline-flex; align-items: center; gap: 5px;" title="Open / Download active KP Form PDF">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
                    <span id="btnPangkatActivePdfLabel">PDF</span>
                </a>
                <button type="button" class="btn-create" onclick="printAllPangkatNotices()" style="font-size: 0.8rem; padding: 6px 12px; display: inline-flex; align-items: center; gap: 5px;" title="Print all 3 Pangkat notices in sequence with your edits">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
                    Print All 3 Forms
                </button>
                <button type="button" class="close-btn" onclick="closeTriPanelPangkatModal()" title="Close Preview" style="font-size: 26px; line-height: 1; border: none; background: transparent; cursor: pointer; color: #64748b; padding: 0 4px;">&times;</button>
            </div>
        </div>

        <!-- Success Context Notice -->
        <div id="pangkatSuccessBanner" style="padding: 7px 20px; background: #f0fdfa; border-bottom: 1px solid #ccfbf1; color: #115e59; font-size: 0.8rem; display: flex; align-items: center; gap: 8px; flex: 0 0 auto;">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#0f766e" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink: 0;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
            <span><strong>Case elevated to Pangkat Conciliation.</strong> Switch between KP Form 10, 11, and 12 below—any edits made in the side editor are preserved across tabs and applied to Print &amp; PDF.</span>
        </div>

        <!-- Top 3-Button KP Form Switcher -->
        <div class="pangkat-switcher-bar" role="tablist" aria-label="Pangkat KP Form Selector">
            <button type="button" class="pangkat-switch-btn is-active" id="pangkatTabBtnKp10" role="tab" aria-selected="true" data-pangkat-tab="kp10" onclick="switchPangkatNoticeForm('kp10')">
                <div class="pangkat-switch-top">
                    <span>KP Form 10</span>
                    <span class="pangkat-switch-badge">Pagtatag ng Pangkat</span>
                    <span class="pangkat-switch-dirty" title="Has unsaved session edits"></span>
                </div>
                <div class="pangkat-switch-sub">Notice of Constitution (Nagsusumbong &amp; Inirereklamo)</div>
            </button>

            <button type="button" class="pangkat-switch-btn" id="pangkatTabBtnKp11" role="tab" aria-selected="false" data-pangkat-tab="kp11" onclick="switchPangkatNoticeForm('kp11')">
                <div class="pangkat-switch-top">
                    <span>KP Form 11</span>
                    <span class="pangkat-switch-badge">Patalastas sa Miyembro</span>
                    <span class="pangkat-switch-dirty" title="Has unsaved session edits"></span>
                </div>
                <div class="pangkat-switch-sub">Notice to Chosen Pangkat Member (3 Lupon Members)</div>
            </button>

            <button type="button" class="pangkat-switch-btn" id="pangkatTabBtnKp12" role="tab" aria-selected="false" data-pangkat-tab="kp12" onclick="switchPangkatNoticeForm('kp12')">
                <div class="pangkat-switch-top">
                    <span>KP Form 12</span>
                    <span class="pangkat-switch-badge">Patawag ng Pangkat</span>
                    <span class="pangkat-switch-dirty" title="Has unsaved session edits"></span>
                </div>
                <div class="pangkat-switch-sub">Conciliation Hearing Notice &amp; Officer's Return</div>
            </button>
        </div>

        <!-- Side-by-Side Live Editor + Full-Width Preview (Matching Paanyaya Format) -->
        <div class="pangkat-editor-split">
            <!-- Left Pane: Editable Fields for Active KP Form -->
            <div class="pangkat-editor-sidebar" id="pangkatEditorSidebar">
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px; padding-bottom: 8px; border-bottom: 1px solid #e2e8f0;">
                    <div>
                        <div id="pangkatEditorFormLabel" style="font-size: 0.86rem; font-weight: 800; color: #0f172a;">KP Form 10 — Pagtatag ng Pangkat</div>
                        <div style="font-size: 0.72rem; color: #64748b;">Edits update the live document preview automatically.</div>
                    </div>
                    <button type="button" onclick="resetActivePangkatFormEdits()" style="background: none; border: none; padding: 2px 4px; font-size: 0.74rem; color: #0284c7; font-weight: 700; cursor: pointer; white-space: nowrap;">Reset Fields</button>
                </div>

                <!-- Case Details (KP 11 & KP 12) -->
                <div class="pangkat-editor-section" data-pangkat-for="kp11,kp12" style="display: none;">
                    <div class="pangkat-editor-section-title">Case Details</div>
                    <label class="pangkat-editor-field">
                        Usapin ng Barangay Blg. (Case Number)
                        <input type="text" id="pangkatEditCaseNumber" maxlength="80" oninput="onPangkatEditorFieldChange('case_number', this.value)">
                    </label>
                    <label class="pangkat-editor-field">
                        Para sa (Complaint Title / Subject)
                        <input type="text" id="pangkatEditComplaintTitle" maxlength="255" oninput="onPangkatEditorFieldChange('complaint_title', this.value)">
                    </label>
                </div>

                <!-- Parties (KP 10, KP 11, KP 12) -->
                <div class="pangkat-editor-section" data-pangkat-for="kp10,kp11,kp12">
                    <div class="pangkat-editor-section-title">Mga Panig (Parties)</div>
                    <label class="pangkat-editor-field">
                        (Mga) Nagrereklamo (Complainant/s)
                        <input type="text" id="pangkatEditComplainants" maxlength="300" placeholder="Comma-separated names" oninput="onPangkatEditorFieldChange('complainants_text', this.value)">
                    </label>
                    <label class="pangkat-editor-field">
                        (Mga) Inirereklamo (Respondent/s)
                        <input type="text" id="pangkatEditRespondents" maxlength="300" placeholder="Comma-separated names" oninput="onPangkatEditorFieldChange('respondents_text', this.value)">
                    </label>
                </div>

                <!-- KP 10: Constitution Schedule -->
                <div class="pangkat-editor-section" data-pangkat-for="kp10">
                    <div class="pangkat-editor-section-title">Constitution Schedule (KP Blg. 10)</div>
                    <div class="pangkat-editor-row-2">
                        <label class="pangkat-editor-field">
                            Constitution Date
                            <input type="date" id="pangkatEditConstDate" oninput="onPangkatDateTimeChange('constitution')">
                        </label>
                        <label class="pangkat-editor-field">
                            Constitution Time
                            <input type="time" id="pangkatEditConstTime" oninput="onPangkatDateTimeChange('constitution')">
                        </label>
                    </div>
                    <label class="pangkat-editor-field">
                        Time-of-Day Period (umaga / hapon / gabi)
                        <select id="pangkatEditTimePeriod" onchange="onPangkatEditorFieldChange('time_period', this.value)">
                            <option value="umaga/hapon/gabi">umaga/hapon/gabi (Default)</option>
                            <option value="umaga">umaga (Morning)</option>
                            <option value="hapon">hapon (Afternoon)</option>
                            <option value="gabi">gabi (Evening)</option>
                        </select>
                    </label>
                </div>

                <!-- KP 11: Chosen Pangkat Members -->
                <div class="pangkat-editor-section" data-pangkat-for="kp11" style="display: none;">
                    <div class="pangkat-editor-section-title">Chosen Pangkat Members (KP Blg. 11)</div>
                    <label class="pangkat-editor-field">
                        Para kay (Chosen Members &amp; Roles)
                        <textarea id="pangkatEditChosenMember" rows="3" maxlength="500" placeholder="e.g. Elena S. Bautista (Pangkat Chairman), ..." oninput="onPangkatEditorFieldChange('chosen_member', this.value)"></textarea>
                    </label>
                </div>

                <!-- KP 12: Conciliation Hearing Schedule & Venue -->
                <div class="pangkat-editor-section" data-pangkat-for="kp12" style="display: none;">
                    <div class="pangkat-editor-section-title">Conciliation Hearing Details (KP Blg. 12)</div>
                    <div class="pangkat-editor-row-2">
                        <label class="pangkat-editor-field">
                            Hearing Date
                            <input type="date" id="pangkatEditHearingDate" oninput="onPangkatDateTimeChange('hearing')">
                        </label>
                        <label class="pangkat-editor-field">
                            Hearing Time
                            <input type="time" id="pangkatEditHearingTime" oninput="onPangkatDateTimeChange('hearing')">
                        </label>
                    </div>
                    <label class="pangkat-editor-field">
                        Hearing Venue (Lugar ng Pagdinig)
                        <input type="text" id="pangkatEditVenue" maxlength="255" placeholder="Barangay Tumana Session Hall" oninput="onPangkatEditorFieldChange('venue', this.value)">
                    </label>
                </div>

                <!-- Notice / Issuance Date (All 3) -->
                <div class="pangkat-editor-section" data-pangkat-for="kp10,kp11,kp12">
                    <div class="pangkat-editor-section-title">Notice / Issuance Date</div>
                    <label class="pangkat-editor-field">
                        Date Issued (Petsa ng Paabiso)
                        <input type="date" id="pangkatEditNoticeDate" oninput="onPangkatEditorFieldChange('notice_date', this.value)">
                    </label>
                </div>

                <!-- Signatories: KP 10 -->
                <div class="pangkat-editor-section" data-pangkat-for="kp10">
                    <div class="pangkat-editor-section-title">Signatory (KP Blg. 10)</div>
                    <label class="pangkat-editor-field">
                        Punong Barangay Name
                        <input type="text" id="pangkatEditKp10OfficialName" maxlength="160" oninput="onPangkatEditorFieldChange('official_name', this.value)">
                    </label>
                    <label class="pangkat-editor-field">
                        Signatory Title
                        <input type="text" id="pangkatEditKp10OfficialTitle" maxlength="120" placeholder="Punong Barangay" oninput="onPangkatEditorFieldChange('official_title', this.value)">
                    </label>
                </div>

                <!-- Signatories: KP 11 -->
                <div class="pangkat-editor-section" data-pangkat-for="kp11" style="display: none;">
                    <div class="pangkat-editor-section-title">Signatories (KP Blg. 11)</div>
                    <div class="pangkat-editor-row-2">
                        <label class="pangkat-editor-field">
                            Lupon Secretary Name
                            <input type="text" id="pangkatEditKp11SecretaryName" maxlength="160" oninput="onPangkatEditorFieldChange('secretary_name', this.value)">
                        </label>
                        <label class="pangkat-editor-field">
                            Secretary Title
                            <input type="text" id="pangkatEditKp11SecretaryTitle" maxlength="120" placeholder="Kalihim ng Lupon" oninput="onPangkatEditorFieldChange('secretary_title', this.value)">
                        </label>
                    </div>
                    <div class="pangkat-editor-row-2">
                        <label class="pangkat-editor-field">
                            Punong Barangay Name
                            <input type="text" id="pangkatEditKp11OfficialName" maxlength="160" oninput="onPangkatEditorFieldChange('official_name', this.value)">
                        </label>
                        <label class="pangkat-editor-field">
                            Official Title
                            <input type="text" id="pangkatEditKp11OfficialTitle" maxlength="120" placeholder="Punong Barangay" oninput="onPangkatEditorFieldChange('official_title', this.value)">
                        </label>
                    </div>
                </div>

                <!-- Signatories: KP 12 -->
                <div class="pangkat-editor-section" data-pangkat-for="kp12" style="display: none;">
                    <div class="pangkat-editor-section-title">Signatory (KP Blg. 12)</div>
                    <label class="pangkat-editor-field">
                        Pangkat Chairperson Name
                        <input type="text" id="pangkatEditKp12ChairmanName" maxlength="160" oninput="onPangkatEditorFieldChange('chairman_name', this.value)">
                    </label>
                    <label class="pangkat-editor-field">
                        Signatory Title
                        <input type="text" id="pangkatEditKp12ChairmanTitle" maxlength="120" placeholder="Tagapangulo ng Pangkat" oninput="onPangkatEditorFieldChange('official_title', this.value)">
                    </label>
                </div>
            </div>

            <!-- Right Pane: Full-Width Live Printable Document Preview -->
            <div class="pangkat-preview-pane">
                <div class="pangkat-preview-toolbar">
                    <span id="pangkatLivePreviewTitle">Live Printable Preview &mdash; Pormularyo ng KP Blg. 10</span>
                    <span id="pangkatLivePreviewStatus" style="font-size: 0.74rem; color: #93c5fd;">Ready</span>
                </div>
                <iframe id="pangkatActivePreviewFrame" title="Pangkat KP Form Live Preview" style="width: 100%; flex: 1 1 0; min-height: 0; border: none; background: #475569; display: block;"></iframe>
            </div>
        </div>

        <!-- Action Footer -->
        <div class="modal-actions" style="padding: 10px 20px; border-top: 1px solid #e2e8f0; background: #f8fafc; margin-top: 0; flex: 0 0 auto; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
            <button type="button" class="btn-secondary" onclick="closeTriPanelPangkatModal()" style="font-size: 0.84rem; padding: 7px 14px;">
                Close
            </button>
            <?php if ((int) ($_SESSION['role_id'] ?? 0) !== 2): ?>
            <div style="display: flex; gap: 8px; align-items: center; flex-wrap: wrap;">
                <a href="#" id="btnPangkatOfficersReturnComp" class="btn-secondary" style="font-size: 0.84rem; padding: 7px 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; border-color: #cbd5e1; color: #0369a1;" title="Record Proof of Service for Complainant">
                    📋 Complainant Return
                </a>
                <a href="#" id="btnPangkatOfficersReturnResp" class="btn-secondary" style="font-size: 0.84rem; padding: 7px 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; border-color: #cbd5e1; color: #b45309;" title="Record Proof of Service for Respondent">
                    📋 Respondent Return
                </a>
                <a href="#" id="btnPangkatOfficerReturnFull" class="btn-create" style="font-size: 0.84rem; padding: 7px 16px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; background: #2563eb;" title="Open Officer's Return Tracking for KP Form 12">
                    Record Return / Proof of Service (KP Form 12) &rarr;
                </a>
            </div>
            <?php endif; ?>
        </div>

    </div>
</div>

<script>
(() => {
    if (window.__pangkatEditorController) return;

    const FORM_META = {
        kp10: {
            code: 'KP Form 10',
            label: 'KP Form 10 — Pagtatag ng Pangkat',
            previewTitle: 'Live Printable Preview — Pormularyo ng KP Blg. 10 (Notice of Constitution)',
            defaultOfficialTitle: 'Punong Barangay',
        },
        kp11: {
            code: 'KP Form 11',
            label: 'KP Form 11 — Patalastas sa Miyembro',
            previewTitle: 'Live Printable Preview — Pormularyo ng KP Blg. 11 (Notice to Chosen Pangkat Member)',
            defaultOfficialTitle: 'Punong Barangay',
            defaultSecretaryTitle: 'Kalihim ng Lupon',
        },
        kp12: {
            code: 'KP Form 12',
            label: 'KP Form 12 — Patawag ng Pangkat',
            previewTitle: 'Live Printable Preview — Pormularyo ng KP Blg. 12 (Conciliation Hearing Notice)',
            defaultOfficialTitle: 'Tagapangulo ng Pangkat',
        },
    };

    const createEmptyFormState = () => ({
        loaded: false,
        dirty: false,
        defaults: {},
        values: {},
    });

    const state = {
        caseId: null,
        complaintId: '',
        baseApi: '../../../backend/api/documents/kp-form.php',
        activeKey: 'kp10',
        renderTimer: null,
        forms: {
            kp10: createEmptyFormState(),
            kp11: createEmptyFormState(),
            kp12: createEmptyFormState(),
        },
    };

    const setStatus = (text, color) => {
        const el = document.getElementById('pangkatLivePreviewStatus');
        if (!el) return;
        el.textContent = text;
        el.style.color = color || '#93c5fd';
    };

    const splitDateTime = (raw) => {
        const s = String(raw || '').trim();
        if (!s) return { date: '', time: '' };
        const m = s.match(/^(\d{4}-\d{2}-\d{2})(?:[T ](\d{2}:\d{2}))?/);
        if (!m) return { date: '', time: '' };
        return { date: m[1] || '', time: m[2] || '' };
    };

    const buildFormQuery = (key, extra = {}) => {
        const meta = FORM_META[key] || FORM_META.kp10;
        const formState = state.forms[key];
        const params = new URLSearchParams();
        params.set('case_id', String(state.caseId || ''));
        params.set('form_code', meta.code);
        Object.entries(extra).forEach(([k, v]) => {
            if (v !== undefined && v !== null && v !== '') params.set(k, String(v));
        });
        if (formState && formState.values) {
            Object.entries(formState.values).forEach(([k, v]) => {
                if (v !== undefined && v !== null && String(v).trim() !== '') {
                    params.set(k, String(v));
                }
            });
        }
        return `${state.baseApi}?${params.toString()}`;
    };

    const updateHeaderActions = () => {
        const meta = FORM_META[state.activeKey] || FORM_META.kp10;
        const printLbl = document.getElementById('btnPangkatActivePrintLabel');
        const pdfLink = document.getElementById('btnPangkatActivePdf');
        const pdfLbl = document.getElementById('btnPangkatActivePdfLabel');
        if (printLbl) printLbl.textContent = `Print ${meta.code}`;
        if (pdfLbl) pdfLbl.textContent = `${meta.code} PDF`;
        if (pdfLink) pdfLink.href = buildFormQuery(state.activeKey, { pdf: 1 });
    };

    const updateTabButtons = () => {
        ['kp10', 'kp11', 'kp12'].forEach((k) => {
            const btn = document.querySelector(`[data-pangkat-tab="${k}"]`);
            if (!btn) return;
            const active = k === state.activeKey;
            btn.classList.toggle('is-active', active);
            btn.classList.toggle('is-dirty', Boolean(state.forms[k]?.dirty));
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
    };

    const updateVisibleSections = () => {
        const key = state.activeKey;
        const meta = FORM_META[key] || FORM_META.kp10;
        const formLabel = document.getElementById('pangkatEditorFormLabel');
        const previewTitle = document.getElementById('pangkatLivePreviewTitle');
        if (formLabel) formLabel.textContent = meta.label;
        if (previewTitle) previewTitle.textContent = meta.previewTitle;

        document.querySelectorAll('#pangkatEditorSidebar [data-pangkat-for]').forEach((el) => {
            const allowed = (el.getAttribute('data-pangkat-for') || '').split(',').map((s) => s.trim());
            el.style.display = allowed.includes(key) ? '' : 'none';
        });
    };

    const syncInputsFromState = (key) => {
        const vals = state.forms[key]?.values || {};
        const setVal = (id, val) => {
            const el = document.getElementById(id);
            if (el) el.value = val ?? '';
        };
        setVal('pangkatEditCaseNumber', vals.case_number || '');
        setVal('pangkatEditComplaintTitle', vals.complaint_title || '');
        setVal('pangkatEditComplainants', vals.complainants_text || '');
        setVal('pangkatEditRespondents', vals.respondents_text || '');
        setVal('pangkatEditNoticeDate', vals.notice_date || '');

        if (key === 'kp10') {
            const dt = splitDateTime(vals.constitution_date || '');
            setVal('pangkatEditConstDate', dt.date);
            setVal('pangkatEditConstTime', dt.time);
            setVal('pangkatEditTimePeriod', vals.time_period || 'umaga/hapon/gabi');
            setVal('pangkatEditKp10OfficialName', vals.official_name || '');
            setVal('pangkatEditKp10OfficialTitle', vals.official_title || FORM_META.kp10.defaultOfficialTitle);
        } else if (key === 'kp11') {
            setVal('pangkatEditChosenMember', vals.chosen_member || '');
            setVal('pangkatEditKp11SecretaryName', vals.secretary_name || '');
            setVal('pangkatEditKp11SecretaryTitle', vals.secretary_title || FORM_META.kp11.defaultSecretaryTitle);
            setVal('pangkatEditKp11OfficialName', vals.official_name || '');
            setVal('pangkatEditKp11OfficialTitle', vals.official_title || FORM_META.kp11.defaultOfficialTitle);
        } else if (key === 'kp12') {
            const dt = splitDateTime(vals.hearing_date || '');
            setVal('pangkatEditHearingDate', dt.date);
            setVal('pangkatEditHearingTime', dt.time);
            setVal('pangkatEditVenue', vals.venue || '');
            setVal('pangkatEditKp12ChairmanName', vals.chairman_name || '');
            setVal('pangkatEditKp12ChairmanTitle', vals.official_title || FORM_META.kp12.defaultOfficialTitle);
        }
    };

    const hydrateFromIframeMeta = (key, iframe) => {
        try {
            const doc = iframe?.contentDocument;
            const metaNode = doc?.getElementById('kpFormLiveMeta');
            if (!metaNode) return;
            const parsed = JSON.parse(metaNode.textContent || '{}');
            const f = parsed.fields || {};
            const formState = state.forms[key];
            if (!formState || formState.loaded) return;

            const defaults = {
                case_number: f.case_number || '',
                complaint_title: f.complaint_title || '',
                complainants_text: f.complainants_text || '',
                respondents_text: f.respondents_text || '',
                notice_date: f.notice_date || '',
            };
            if (key === 'kp10') {
                defaults.constitution_date = f.constitution_date || '';
                defaults.time_period = f.time_period || 'umaga/hapon/gabi';
                defaults.official_name = f.official_name || '';
                defaults.official_title = f.official_title || FORM_META.kp10.defaultOfficialTitle;
            } else if (key === 'kp11') {
                defaults.chosen_member = f.chosen_member || '';
                defaults.secretary_name = f.secretary_name || '';
                defaults.secretary_title = f.secretary_title || FORM_META.kp11.defaultSecretaryTitle;
                defaults.official_name = f.official_name || '';
                defaults.official_title = f.official_title || FORM_META.kp11.defaultOfficialTitle;
            } else if (key === 'kp12') {
                defaults.hearing_date = f.hearing_date || '';
                defaults.venue = f.venue || '';
                defaults.chairman_name = f.chairman_name || '';
                defaults.official_title = f.official_title || FORM_META.kp12.defaultOfficialTitle;
            }

            formState.defaults = { ...defaults };
            formState.values = { ...defaults, ...formState.values };
            formState.loaded = true;
            if (state.activeKey === key) {
                syncInputsFromState(key);
                updateHeaderActions();
            }
        } catch (err) {
            console.warn('Could not hydrate Pangkat form metadata:', err);
        }
    };

    const loadActiveFrame = (useCacheBust = true) => {
        const iframe = document.getElementById('pangkatActivePreviewFrame');
        if (!iframe || !state.caseId) return;
        const targetKey = state.activeKey;
        setStatus('Loading preview...', '#fbbf24');
        iframe.onload = () => {
            hydrateFromIframeMeta(targetKey, iframe);
            setStatus('Synced', '#86efac');
        };
        const extra = { preview: 1, bare: 1 };
        if (useCacheBust) extra._t = Date.now();
        iframe.src = buildFormQuery(targetKey, extra);
        updateHeaderActions();
    };

    const schedulePreviewReload = () => {
        setStatus('Updating preview...', '#fbbf24');
        updateHeaderActions();
        updateTabButtons();
        clearTimeout(state.renderTimer);
        state.renderTimer = setTimeout(() => {
            loadActiveFrame(true);
        }, 220);
    };

    const controller = {
        open(caseId, opts = {}) {
            const modal = document.getElementById('pangkatNoticesModal');
            if (!modal) return;
            const resolvedCaseId = Number(caseId || window.complaintData?.case_id || window.complaintData?.complaint?.case_id || (new URLSearchParams(window.location.search)).get('case_id') || 0);
            if (!resolvedCaseId) {
                if (typeof notifyUser === 'function') notifyUser('Case ID is required for Pangkat notices preview.', 'warning');
                else alert('Case ID is required for Pangkat notices preview.');
                return;
            }
            const resolvedComplaintId = opts.complaintId
                || window.complaintData?.complaint_id
                || window.complaintData?.complaint?.complaint_id
                || window.currentComplaintData?.complaint_id
                || (new URLSearchParams(window.location.search)).get('id')
                || '';

            if (opts.baseApi) {
                state.baseApi = opts.baseApi;
            } else if (typeof getStageApiUrl === 'function') {
                state.baseApi = getStageApiUrl('documents/kp-form.php');
            } else {
                state.baseApi = '../../../backend/api/documents/kp-form.php';
            }

            if (state.caseId !== resolvedCaseId) {
                state.caseId = resolvedCaseId;
                state.forms = {
                    kp10: createEmptyFormState(),
                    kp11: createEmptyFormState(),
                    kp12: createEmptyFormState(),
                };
            }
            state.complaintId = String(resolvedComplaintId || '');

            const retComp = document.getElementById('btnPangkatOfficersReturnComp');
            const retResp = document.getElementById('btnPangkatOfficersReturnResp');
            const retFull = document.getElementById('btnPangkatOfficerReturnFull');
            const gpsBase = opts.gpsBase || '../gps/proof-service.php';
            const gpsUrl = (party) => `${gpsBase}?case_id=${encodeURIComponent(state.caseId)}&complaint_id=${encodeURIComponent(state.complaintId)}&stage=Conciliation&form=KP12${party ? `&party=${encodeURIComponent(party)}` : ''}`;
            if (retComp) retComp.href = gpsUrl('Complainant');
            if (retResp) retResp.href = gpsUrl('Respondent');
            if (retFull) retFull.href = gpsUrl();

            modal.style.display = 'flex';
            controller.switchForm(opts.initialForm || state.activeKey || 'kp10');
        },

        close() {
            const modal = document.getElementById('pangkatNoticesModal');
            if (modal) modal.style.display = 'none';
        },

        switchForm(key) {
            if (!FORM_META[key]) key = 'kp10';
            clearTimeout(state.renderTimer);
            state.activeKey = key;
            updateTabButtons();
            updateVisibleSections();
            syncInputsFromState(key);
            updateHeaderActions();
            loadActiveFrame(true);
        },

        onFieldChange(field, value) {
            const formState = state.forms[state.activeKey];
            if (!formState) return;
            formState.values[field] = value;
            formState.dirty = true;
            schedulePreviewReload();
        },

        onDateTimeChange(kind) {
            if (kind === 'constitution') {
                const d = document.getElementById('pangkatEditConstDate')?.value || '';
                const t = document.getElementById('pangkatEditConstTime')?.value || '';
                const combined = d ? (t ? `${d} ${t}` : d) : '';
                controller.onFieldChange('constitution_date', combined);
            } else if (kind === 'hearing') {
                const d = document.getElementById('pangkatEditHearingDate')?.value || '';
                const t = document.getElementById('pangkatEditHearingTime')?.value || '';
                const combined = d ? (t ? `${d} ${t}` : d) : '';
                controller.onFieldChange('hearing_date', combined);
            }
        },

        resetActive() {
            const formState = state.forms[state.activeKey];
            if (!formState) return;
            formState.values = { ...formState.defaults };
            formState.dirty = false;
            syncInputsFromState(state.activeKey);
            updateTabButtons();
            updateHeaderActions();
            loadActiveFrame(true);
        },

        printActive() {
            const iframe = document.getElementById('pangkatActivePreviewFrame');
            if (iframe && iframe.contentWindow) {
                iframe.contentWindow.focus();
                iframe.contentWindow.print();
            }
        },

        async printAll() {
            if (!state.caseId) return;
            setStatus('Preparing all 3 forms for printing...', '#fbbf24');
            try {
                const keys = ['kp10', 'kp11', 'kp12'];
                const htmlDocs = await Promise.all(
                    keys.map(async (k) => {
                        const res = await fetch(buildFormQuery(k, { preview: 1, bare: 1, _t: Date.now() }));
                        if (!res.ok) throw new Error(`Failed to load ${FORM_META[k].code}`);
                        return res.text();
                    })
                );

                const parser = new DOMParser();
                const styleChunks = [];
                const bodyChunks = [];

                htmlDocs.forEach((html, idx) => {
                    const parsed = parser.parseFromString(html, 'text/html');
                    if (idx === 0) {
                        parsed.querySelectorAll('style').forEach((s) => styleChunks.push(s.textContent || ''));
                    }
                    const sheetHtml = parsed.body ? parsed.body.innerHTML : html;
                    bodyChunks.push(`<div class="pangkat-print-page">${sheetHtml}</div>`);
                });

                const printWin = window.open('', '_blank', 'width=960,height=1100');
                if (!printWin) {
                    if (typeof notifyUser === 'function') notifyUser('Please allow pop-ups to print all 3 KP forms together.', 'warning');
                    else alert('Please allow pop-ups to print all 3 KP forms together.');
                    setStatus('Synced', '#86efac');
                    return;
                }

                printWin.document.open();
                printWin.document.write(`<!DOCTYPE html>
<html lang="fil">
<head>
<meta charset="UTF-8">
<title>Pangkat Official Notices (KP Forms 10, 11, 12)</title>
<style>
${styleChunks.join('\n')}
@page { size: A4 portrait; margin: 12mm 14mm; }
body { margin: 0; padding: 0; background: #ffffff !important; }
.pangkat-print-page { page-break-after: always; break-after: page; }
.pangkat-print-page:last-child { page-break-after: auto; break-after: auto; }
.pangkat-print-page > div { background: #ffffff !important; padding: 0 !important; min-height: auto !important; box-shadow: none !important; }
.pangkat-print-page > div > div { box-shadow: none !important; margin: 0 auto !important; padding: 6mm 8mm !important; min-height: auto !important; }
</style>
</head>
<body>
${bodyChunks.join('\n')}
<script>window.addEventListener('load', () => { setTimeout(() => { window.focus(); window.print(); }, 250); });<\/script>
</body>
</html>`);
                printWin.document.close();
                setStatus('Synced', '#86efac');
            } catch (err) {
                console.error('printAllPangkatNotices error:', err);
                setStatus('Print failed', '#fca5a5');
                if (typeof notifyUser === 'function') notifyUser('Unable to prepare all 3 KP forms for printing.', 'error');
                else alert('Unable to prepare all 3 KP forms for printing.');
            }
        },
    };

    window.__pangkatEditorController = controller;
    window.switchPangkatNoticeForm = (key) => controller.switchForm(key);
    window.onPangkatEditorFieldChange = (field, val) => controller.onFieldChange(field, val);
    window.onPangkatDateTimeChange = (kind) => controller.onDateTimeChange(kind);
    window.resetActivePangkatFormEdits = () => controller.resetActive();
    window.printActivePangkatForm = () => controller.printActive();
    window.printPangkatFrame = (which) => {
        if (which && FORM_META[which] && state.activeKey !== which) {
            controller.switchForm(which);
            setTimeout(() => controller.printActive(), 450);
        } else {
            controller.printActive();
        }
    };
    window.printAllPangkatNotices = () => controller.printAll();
    window.closeTriPanelPangkatModal = () => controller.close();
})();
</script>

<!-- ======================================================================= -->
<!-- 2. UNIFIED 2-PANEL SPLIT-SCREEN LIVE KP DOCUMENT EDITOR & PREVIEW MODAL -->
<!--    (50% Left Panel: Live Form Inputs | 50% Right Panel: A4/Legal Sheet) -->
<!-- ======================================================================= -->
<div id="kpDocumentPreviewModal" class="modal" style="display: none; padding: 14px; box-sizing: border-box; align-items: center; justify-content: center; z-index: 9999;" role="dialog" aria-modal="true" aria-labelledby="kpDocModalHeading">
    <div class="modal-content fit-document-modal" style="max-width: 1480px; width: 96vw; height: 93vh; max-height: 93vh; display: flex; flex-direction: column; padding: 0; border-radius: 12px; overflow: hidden; box-shadow: 0 25px 45px rgba(0, 0, 0, 0.45); background: #1e293b; box-sizing: border-box;">
        
        <!-- Sticky Header Toolbar -->
        <div class="modal-header fit-document-toolbar" style="padding: 12px 20px; border-bottom: 1px solid #334155; background: #0f172a; color: #f8fafc; flex: 0 0 auto; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap;">
            <div style="display: flex; align-items: center; gap: 10px; min-width: 0;">
                <span id="kpDocModalBadge" class="status-pill" style="background: #2563eb; color: #fff; font-weight: 800; font-size: 0.75rem; padding: 4px 10px; border-radius: 5px; letter-spacing: 0.03em;">
                    KP FORM
                </span>
                <span style="display: inline-flex; align-items: center; gap: 5px; background: rgba(34, 197, 94, 0.15); border: 1px solid rgba(34, 197, 94, 0.4); color: #4ade80; font-size: 0.68rem; font-weight: 800; padding: 3px 8px; border-radius: 999px;">
                    <span style="width: 6px; height: 6px; border-radius: 50%; background: #22c55e;"></span>
                    LIVE 50/50 SPLIT EDITOR
                </span>
                <div style="min-width: 0;">
                    <h2 id="kpDocModalHeading" style="font-size: 1.05rem; font-weight: 700; color: #f8fafc; margin: 0; line-height: 1.2; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                        Official KP Form Live Editor &amp; Preview
                    </h2>
                    <p id="kpDocModalSub" style="margin: 2px 0 0; font-size: 0.75rem; color: #94a3b8; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                        Barangay Tumana Lupong Tagapamayapa &bull; Side-by-Side 50% Form Inputs + 50% Live A4/Legal Paper Preview
                    </p>
                </div>
            </div>

            <!-- Toolbar Controls: Split View Toggle, Zoom & Print/PDF Actions -->
            <div style="display: flex; align-items: center; gap: 8px; flex-shrink: 0; flex-wrap: wrap;">
                <button type="button" id="btnToggleKpSplitMode" onclick="toggleKpDocSplitEditor()" style="background: #1e293b; border: 1px solid #475569; color: #e2e8f0; font-size: 0.76rem; font-weight: 700; padding: 6px 11px; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;" title="Toggle 50/50 Split-Screen Live Editor">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><line x1="12" y1="3" x2="12" y2="21"></line></svg>
                    <span id="kpSplitModeLabel">50/50 Split Active</span>
                </button>

                <!-- Zoom Controls -->
                <div class="zoom-toolbar" style="display: inline-flex; align-items: center; background: #1e293b; border: 1px solid #475569; border-radius: 6px; padding: 2px;">
                    <button type="button" onclick="zoomDocModal('fit-page', 'kpDocPreviewIframe')" style="background: transparent; border: none; color: #cbd5e1; font-size: 0.73rem; font-weight: 600; padding: 4px 7px; cursor: pointer;" title="Fit Entire Page in View">
                        Fit Page
                    </button>
                    <button type="button" onclick="zoomDocModal('fit-width', 'kpDocPreviewIframe')" style="background: transparent; border: none; color: #cbd5e1; font-size: 0.73rem; font-weight: 600; padding: 4px 7px; cursor: pointer;" title="Fit Width">
                        Fit Width
                    </button>
                    <button type="button" onclick="zoomDocModal('100%', 'kpDocPreviewIframe')" style="background: transparent; border: none; color: #cbd5e1; font-size: 0.73rem; font-weight: 600; padding: 4px 7px; cursor: pointer;" title="Actual 100% Size">
                        100%
                    </button>
                    <button type="button" onclick="zoomDocModal('-', 'kpDocPreviewIframe')" style="background: transparent; border: none; color: #cbd5e1; font-size: 0.85rem; font-weight: 700; padding: 4px 7px; cursor: pointer;" title="Zoom Out">
                        &minus;
                    </button>
                    <button type="button" onclick="zoomDocModal('+', 'kpDocPreviewIframe')" style="background: transparent; border: none; color: #cbd5e1; font-size: 0.85rem; font-weight: 700; padding: 4px 7px; cursor: pointer;" title="Zoom In">
                        +
                    </button>
                </div>

                <!-- Print & PDF Action Buttons -->
                <button type="button" class="btn-create" onclick="printKpDocIframe()" style="font-size: 0.8rem; padding: 6px 13px; display: inline-flex; align-items: center; gap: 5px; background: #2563eb; border-color: #2563eb;">
                    Print Form
                </button>
                <a href="#" id="btnDownloadKpDocPdf" target="_blank" rel="noopener" class="btn-secondary" style="font-size: 0.8rem; padding: 6px 12px; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; background: #1e293b; color: #f8fafc; border-color: #475569;" download>
                    Download PDF
                </a>
                <?php if ((int) ($_SESSION['role_id'] ?? 0) !== 2): ?>
                <!-- Proceed to Officer's Log / Proof of Service -->
                <a href="../gps/proof-service.php" id="btnHeaderProceedOfficerLog" class="btn-create" style="display: none; font-size: 0.8rem; padding: 6px 13px; background: #059669; border-color: #059669; color: #fff; text-decoration: none; border-radius: 6px; font-weight: 600; align-items: center; gap: 5px;" title="Proceed to Officer's Return / Proof of Service to log delivery attempt">
                    Proceed to Officer's Log &rarr;
                </a>
                <?php endif; ?>
                <button type="button" class="close-btn" onclick="closeKpDocumentPreviewModal()" title="Close Preview" style="font-size: 26px; line-height: 1; border: none; background: transparent; cursor: pointer; color: #94a3b8; padding: 0 4px; margin-left: 4px;">&times;</button>
            </div>
        </div>

        <!-- 2-PANEL 50/50 SPLIT WORKSPACE -->
        <div id="kpDocSplitWorkspace" class="kp-doc-split-workspace">
            <!-- LEFT 50% PANEL: Live Document Form Inputs -->
            <div id="kpDocLiveEditorPanel" class="kp-doc-live-editor-panel">
                <div class="kp-live-editor-banner">
                    <div>
                        <strong>2-Panel Split-Screen Live Document Editor</strong>
                        <span>Edit form inputs on the left (50%) and watch the official KP paper sheet update in real time on the right (50%).</span>
                    </div>
                    <div style="display: flex; gap: 6px; flex-shrink: 0;">
                        <button type="button" class="kp-live-btn-sm" onclick="applyKpLiveFullServerRefresh()" title="Re-render full form HTML with current overrides">Sync Layout</button>
                        <button type="button" class="kp-live-btn-sm" onclick="resetKpLiveEditorToOriginal()" title="Restore original case database values">Reset</button>
                    </div>
                </div>

                <div class="kp-live-editor-scroll">
                    <!-- Paper Format & Direct Edit Controls -->
                    <div class="kp-live-section-box">
                        <div class="kp-live-section-title">Paper Sheet &amp; Inline Editing</div>
                        <div class="kp-live-grid-3">
                            <div>
                                <label class="kp-live-label">Paper Format</label>
                                <select id="kpLivePaperSize" class="kp-live-input" onchange="syncKpPaperFormat()">
                                    <option value="Legal">Legal (8.5" &times; 14")</option>
                                    <option value="A4">A4 (210mm &times; 297mm)</option>
                                </select>
                            </div>
                            <div>
                                <label class="kp-live-label">Margins Top/Bottom (mm)</label>
                                <input type="number" id="kpLiveMarginTB" class="kp-live-input" value="14" min="5" max="35" oninput="syncKpPaperFormat()">
                            </div>
                            <div>
                                <label class="kp-live-label">Margins Left/Right (mm)</label>
                                <input type="number" id="kpLiveMarginLR" class="kp-live-input" value="16" min="5" max="35" oninput="syncKpPaperFormat()">
                            </div>
                        </div>
                        <label class="kp-direct-edit-bar">
                            <input type="checkbox" id="chkKpDirectPaperEdit" onchange="toggleKpDirectPaperEdit(this.checked)">
                            <span><strong>Enable Direct Paper Editing (Inline ContentEditable)</strong> &mdash; Click any paragraph or line directly on the right-hand paper sheet to type or refine wording.</span>
                        </label>
                    </div>

                    <!-- Case & Party Metadata -->
                    <div class="kp-live-section-box">
                        <div class="kp-live-section-title">Case &amp; Party Metadata (Real-Time DOM Sync)</div>
                        <div class="kp-live-grid-2">
                            <div>
                                <label class="kp-live-label">Barangay Case No. (Usaping Brgy. Blg.)</label>
                                <input type="text" id="kpLiveInput_case_number" data-kp-live="case_number" class="kp-live-input" placeholder="Case number">
                            </div>
                            <div>
                                <label class="kp-live-label">Subject / For (Ukol sa)</label>
                                <input type="text" id="kpLiveInput_complaint_title" data-kp-live="complaint_title" class="kp-live-input" placeholder="Nature of dispute">
                            </div>
                        </div>
                        <div class="kp-live-grid-2" style="margin-top: 10px;">
                            <div>
                                <label class="kp-live-label">Complainant(s) (Mga May-Sumbong)</label>
                                <input type="text" id="kpLiveInput_complainants_text" data-kp-live="complainants_text" class="kp-live-input" placeholder="Complainant name(s)">
                            </div>
                            <div>
                                <label class="kp-live-label">Respondent(s) (Mga Ipinagsusumbong)</label>
                                <input type="text" id="kpLiveInput_respondents_text" data-kp-live="respondents_text" class="kp-live-input" placeholder="Respondent name(s)">
                            </div>
                        </div>
                    </div>

                    <!-- Primary Statement / Settlement Terms / Grounds -->
                    <div class="kp-live-section-box">
                        <div class="kp-live-section-title">Document Body, Narrative &amp; Statutory Terms</div>
                        <div>
                            <label class="kp-live-label" id="kpLivePrimaryLabel">Primary Statement / Narrative / Agreement Terms</label>
                            <textarea id="kpLiveInput_primary_body_text" data-kp-live="primary_body_text" class="kp-live-textarea" rows="4" placeholder="Type here to update the document body in real time..."></textarea>
                        </div>
                        <div style="margin-top: 10px;">
                            <label class="kp-live-label" id="kpLiveSecondaryLabel">Relief Sought / Secondary Details</label>
                            <textarea id="kpLiveInput_secondary_body_text" data-kp-live="secondary_body_text" class="kp-live-textarea" rows="2" placeholder="Additional conditions, relief sought, or party details..."></textarea>
                        </div>
                        <!-- Optional DB Save Button for KP Form 16 Settlement Terms -->
                        <div id="kpLiveSaveDbBar" style="display: none; margin-top: 10px; padding-top: 10px; border-top: 1px solid #e2e8f0; justify-content: space-between; align-items: center; gap: 10px;">
                            <span style="font-size: 0.75rem; color: #475569;">Persist edited terms directly to the Case Record database:</span>
                            <button type="button" id="btnKpLiveSaveToDb" onclick="saveKpLiveTermsToDatabase()" class="btn-create" style="font-size: 0.78rem; padding: 6px 14px; background: #0f766e; border-color: #0f766e;">
                                Save Terms to Case Record
                            </button>
                        </div>
                    </div>

                    <!-- Schedule, Venue & Signatories -->
                    <div class="kp-live-section-box">
                        <div class="kp-live-section-title">Schedule, Venue &amp; Authorized Signatories</div>
                        <div class="kp-live-grid-2">
                            <div>
                                <label class="kp-live-label">Hearing / Appearance Schedule</label>
                                <input type="datetime-local" id="kpLiveInput_hearing_date" data-kp-live="hearing_date" class="kp-live-input">
                            </div>
                            <div>
                                <label class="kp-live-label">Venue / Office</label>
                                <input type="text" id="kpLiveInput_venue" data-kp-live="venue" class="kp-live-input" placeholder="Tanggapan ng Lupong Tagapamayapa">
                            </div>
                        </div>
                        <div class="kp-live-grid-3" style="margin-top: 10px;">
                            <div>
                                <label class="kp-live-label">Issuance Date</label>
                                <input type="date" id="kpLiveInput_notice_date" data-kp-live="notice_date" class="kp-live-input">
                            </div>
                            <div>
                                <label class="kp-live-label">Presiding Official / Signatory</label>
                                <input type="text" id="kpLiveInput_official_name" data-kp-live="official_name" class="kp-live-input" placeholder="HON. AKIKO LYNNE CENTENO">
                            </div>
                            <div>
                                <label class="kp-live-label">Lupon / Pangkat Secretary</label>
                                <input type="text" id="kpLiveInput_secretary_name" data-kp-live="secretary_name" class="kp-live-input" placeholder="MARILOU P. CRUZ">
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- RIGHT 50% PANEL: Live A4/Legal Paper Preview -->
            <div id="kpDocPreviewCanvasPanel" class="fit-document-canvas" style="flex: 1 1 0; min-height: 0; background: #334155; padding: 20px; overflow-y: auto; overflow-x: auto; display: flex; justify-content: center; box-sizing: border-box;">
                <div id="kpPaperSheetContainer" class="document-paper-container" style="width: 100%; max-width: 820px; min-height: 1080px; background: #ffffff; border-radius: 4px; box-shadow: 0 12px 36px rgba(0, 0, 0, 0.45); overflow: hidden; display: flex; flex-direction: column;">
                    <iframe id="kpDocPreviewIframe" title="Official KP Document Preview" style="width: 100%; height: 100%; min-height: 1080px; flex: 1 1 auto; border: none; background: #ffffff;"></iframe>
                </div>
            </div>
        </div>

        <!-- Footer Info -->
        <div class="modal-actions" style="padding: 10px 20px; border-top: 1px solid #334155; background: #0f172a; margin-top: 0; flex: 0 0 auto; display: flex; justify-content: space-between; align-items: center; font-size: 0.78rem; color: #94a3b8;">
            <span id="kpDocFooterSpecLabel">2-Panel Split-Screen Live Editor (50% Inputs + 50% Legal/A4 Paper Preview) &bull; Real-Time DOM Sync</span>
            <div style="display: flex; gap: 8px; align-items: center;">
                <?php if ((int) ($_SESSION['role_id'] ?? 0) !== 2): ?>
                <a href="../gps/proof-service.php" id="btnKpDocProceedOfficerLog" class="btn-create" style="display: none; font-size: 0.8rem; padding: 6px 14px; background: #0284c7; border-color: #0284c7; color: #fff; text-decoration: none; border-radius: 6px; font-weight: 600; align-items: center; gap: 5px;">
                    Proceed to Officer's Log / Proof of Service &rarr;
                </a>
                <?php endif; ?>
                <button type="button" class="btn-secondary" onclick="closeKpDocumentPreviewModal()" style="font-size: 0.8rem; padding: 5px 14px; background: #334155; color: #f8fafc; border-color: #475569;">
                    Close Editor
                </button>
            </div>
        </div>

    </div>
</div>

<script>
let currentModalDocZoom = 1.0;
let currentKpLiveMeta = null;
let currentKpOriginalBaseUrl = '';

function toggleKpDocSplitEditor(forceState) {
    const ws = document.getElementById('kpDocSplitWorkspace');
    const lbl = document.getElementById('kpSplitModeLabel');
    if (!ws) return;
    const hideEditor = (typeof forceState === 'boolean') ? !forceState : !ws.classList.contains('kp-preview-only');
    ws.classList.toggle('kp-preview-only', hideEditor);
    if (lbl) {
        lbl.textContent = hideEditor ? 'Open 50/50 Live Editor' : '50/50 Split Active';
    }
}
window.toggleKpDocSplitEditor = toggleKpDocSplitEditor;

function hydrateKpLiveEditorFromIframe() {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (!iframe) return;
    try {
        const doc = iframe.contentDocument || iframe.contentWindow?.document;
        if (!doc) return;

        const srcUrl = iframe.getAttribute('src') || '';
        if (srcUrl && srcUrl !== 'about:blank' && !srcUrl.includes('case_number=')) {
            currentKpOriginalBaseUrl = srcUrl;
        }

        const metaScript = doc.getElementById('kpFormLiveMeta');
        if (metaScript) {
            currentKpLiveMeta = JSON.parse(metaScript.textContent || '{}');
            const f = currentKpLiveMeta.fields || {};
            const labels = currentKpLiveMeta.labels || {};

            const primLbl = document.getElementById('kpLivePrimaryLabel');
            if (primLbl && labels.primary_body_label) primLbl.textContent = labels.primary_body_label;
            const secLbl = document.getElementById('kpLiveSecondaryLabel');
            if (secLbl && labels.secondary_body_label) secLbl.textContent = labels.secondary_body_label;

            document.querySelectorAll('[data-kp-live]').forEach(el => {
                const k = el.getAttribute('data-kp-live');
                if (k && f[k] !== undefined) {
                    el.value = f[k];
                }
            });

            // Show "Save Terms to Case Record" bar if KP Form 16
            const saveBar = document.getElementById('kpLiveSaveDbBar');
            if (saveBar) {
                const fc = String(currentKpLiveMeta.form_code || '');
                saveBar.style.display = fc.includes('16') ? 'flex' : 'none';
            }
        }

        const canvasPanel = document.getElementById('kpDocPreviewCanvasPanel');
        if (canvasPanel && canvasPanel.clientWidth > 0 && canvasPanel.clientWidth < 840) {
            zoomDocModal('fit-width', 'kpDocPreviewIframe');
        }

        // Attach reverse two-way sync when user types directly on the paper sheet
        doc.querySelectorAll('.live-doc-field').forEach(span => {
            span.addEventListener('input', () => {
                const key = span.getAttribute('data-live-field');
                if (!key) return;
                const input = document.querySelector(`[data-kp-live="${key}"]`);
                if (input && document.activeElement !== input) {
                    input.value = span.innerText;
                    updateKpLivePdfDownloadLink();
                }
            });
        });

        const chkDirect = document.getElementById('chkKpDirectPaperEdit');
        if (chkDirect && chkDirect.checked) {
            toggleKpDirectPaperEdit(true);
        }
        syncKpPaperFormat();
        updateKpLivePdfDownloadLink();
    } catch (e) {
        console.warn('Could not hydrate KP live editor from iframe:', e);
    }
}

function syncKpFieldToIframe(fieldKey, value) {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (!iframe) return;
    try {
        const doc = iframe.contentDocument || iframe.contentWindow?.document;
        if (!doc) return;

        const nodes = doc.querySelectorAll(`[data-live-field="${fieldKey}"]`);
        if (nodes.length > 0) {
            nodes.forEach(node => {
                const div = document.createElement('div');
                div.textContent = value ?? '';
                node.innerHTML = div.innerHTML.replace(/\n/g, '<br>');
                node.classList.remove('live-field-flash');
                void node.offsetWidth;
                node.classList.add('live-field-flash');
                clearTimeout(node._flashTimer);
                node._flashTimer = setTimeout(() => node.classList.remove('live-field-flash'), 550);
            });
        } else if (fieldKey === 'hearing_date' || fieldKey === 'notice_date') {
            // Dates are formatted into Filipino day/month/year across the statutory template, trigger debounced refresh
            clearTimeout(window._kpDateSyncTimer);
            window._kpDateSyncTimer = setTimeout(() => applyKpLiveFullServerRefresh(), 450);
        }
        updateKpLivePdfDownloadLink();
    } catch (e) {
        console.warn('Live KP field sync error:', e);
    }
}

function syncKpPaperFormat() {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (!iframe) return;
    try {
        const doc = iframe.contentDocument || iframe.contentWindow?.document;
        if (!doc) return;
        const size = document.getElementById('kpLivePaperSize')?.value || 'Legal';
        const tb = parseInt(document.getElementById('kpLiveMarginTB')?.value || '14', 10);
        const lr = parseInt(document.getElementById('kpLiveMarginLR')?.value || '16', 10);

        const sheet = doc.querySelector('.preview-sheet') || doc.querySelector('.page-sheet') || doc.querySelector('.printable-document-sheet');
        if (sheet) {
            sheet.style.maxWidth = (size === 'A4') ? '210mm' : '215.9mm';
            sheet.style.minHeight = (size === 'A4') ? '297mm' : '355.6mm';
            sheet.style.padding = `${tb}mm ${lr}mm`;
        }
        const container = document.getElementById('kpPaperSheetContainer');
        if (container) {
            container.style.maxWidth = (size === 'A4') ? '794px' : '820px';
        }
    } catch (e) {
        console.warn('Paper format sync error:', e);
    }
}
window.syncKpPaperFormat = syncKpPaperFormat;

function toggleKpDirectPaperEdit(enabled) {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (!iframe) return;
    try {
        const doc = iframe.contentDocument || iframe.contentWindow?.document;
        if (!doc || !doc.body) return;
        doc.body.classList.toggle('direct-edit-active', !!enabled);
        const sheet = doc.querySelector('.preview-sheet') || doc.querySelector('.page-sheet') || doc.body;
        if (enabled) {
            sheet.setAttribute('contenteditable', 'true');
        } else {
            sheet.removeAttribute('contenteditable');
        }
    } catch (e) {
        console.warn('Direct edit toggle error:', e);
    }
}
window.toggleKpDirectPaperEdit = toggleKpDirectPaperEdit;

function buildKpLiveQueryParams() {
    const params = new URLSearchParams();
    document.querySelectorAll('[data-kp-live]').forEach(el => {
        const k = el.getAttribute('data-kp-live');
        if (k && el.value.trim() !== '') {
            params.set(k, el.value.trim());
        }
    });
    return params;
}

function updateKpLivePdfDownloadLink() {
    const pdfBtn = document.getElementById('btnDownloadKpDocPdf');
    if (!pdfBtn || !currentKpLiveMeta) return;
    const params = buildKpLiveQueryParams();
    params.set('case_id', currentKpLiveMeta.case_id || '');
    if (currentKpLiveMeta.hearing_id) params.set('hearing_id', currentKpLiveMeta.hearing_id);
    params.set('form_code', currentKpLiveMeta.form_code || 'KP Form 7');
    params.set('pdf', '1');
    params.set('download', '1');
    pdfBtn.href = `../../../backend/api/documents/kp-form.php?${params.toString()}`;
}

function applyKpLiveFullServerRefresh() {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (!iframe || !currentKpLiveMeta) return;
    const params = buildKpLiveQueryParams();
    params.set('case_id', currentKpLiveMeta.case_id || '');
    if (currentKpLiveMeta.hearing_id) params.set('hearing_id', currentKpLiveMeta.hearing_id);
    params.set('form_code', currentKpLiveMeta.form_code || 'KP Form 7');
    params.set('preview', '1');
    params.set('bare', '1');
    iframe.src = `../../../backend/api/documents/kp-form.php?${params.toString()}`;
}
window.applyKpLiveFullServerRefresh = applyKpLiveFullServerRefresh;

function resetKpLiveEditorToOriginal() {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (iframe && currentKpOriginalBaseUrl) {
        iframe.src = currentKpOriginalBaseUrl;
    }
}
window.resetKpLiveEditorToOriginal = resetKpLiveEditorToOriginal;

async function saveKpLiveTermsToDatabase() {
    if (!currentKpLiveMeta || !currentKpLiveMeta.case_id) return;
    const btn = document.getElementById('btnKpLiveSaveToDb');
    const terms = document.getElementById('kpLiveInput_primary_body_text')?.value.trim() || '';
    if (!terms) return;

    const origText = btn ? btn.textContent : '';
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Saving...';
    }
    try {
        const fd = new FormData();
        fd.append('action', 'update_settlement_terms');
        fd.append('case_id', String(currentKpLiveMeta.case_id));
        if (currentKpLiveMeta.complaint_id) fd.append('complaint_id', String(currentKpLiveMeta.complaint_id));
        const noticeDateVal = document.getElementById('kpLiveInput_notice_date')?.value?.trim() || '';
        if (noticeDateVal) fd.append('settlement_date', noticeDateVal);
        fd.append('agreement_details', terms);

        const res = await fetch('../../../backend/api/settlements/save.php', {
            method: 'POST',
            body: fd,
            credentials: 'same-origin'
        });
        const data = await res.json();
        if (data.success) {
            if (window.agapNotify) window.agapNotify(data.message || 'Settlement terms saved to case record!', 'success');
            applyKpLiveFullServerRefresh();
        } else {
            const errMsg = data.message || 'Unable to save terms.';
            if (window.agapNotify) window.agapNotify(errMsg, 'error');
            else alert(errMsg);
        }
    } catch (err) {
        console.error(err);
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.textContent = origText;
        }
    }
}
window.saveKpLiveTermsToDatabase = saveKpLiveTermsToDatabase;

document.addEventListener('DOMContentLoaded', () => {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (iframe) {
        iframe.addEventListener('load', () => {
            hydrateKpLiveEditorFromIframe();
        });
    }
    document.querySelectorAll('[data-kp-live]').forEach(input => {
        input.addEventListener('input', () => {
            const key = input.getAttribute('data-kp-live');
            if (key) syncKpFieldToIframe(key, input.value);
        });
    });
});

function zoomDocModal(action, iframeId) {
    const iframe = document.getElementById(iframeId);
    if (!iframe) return;
    try {
        const doc = iframe.contentDocument || iframe.contentWindow.document;
        if (!doc) return;
        const target = doc.querySelector('.printable-document-sheet') || doc.querySelector('.page-sheet') || doc.querySelector('.preview-sheet') || doc.body;
        if (!target) return;

        if (action === '100%') {
            currentModalDocZoom = 1.0;
        } else if (action === '+') {
            currentModalDocZoom = Math.min(2.0, currentModalDocZoom + 0.1);
        } else if (action === '-') {
            currentModalDocZoom = Math.max(0.4, currentModalDocZoom - 0.1);
        } else if (action === 'fit-width') {
            const containerW = iframe.parentElement ? iframe.parentElement.clientWidth : 800;
            currentModalDocZoom = Math.min(1.2, Math.max(0.6, (containerW - 60) / 820));
        } else if (action === 'fit-page') {
            const containerH = iframe.parentElement ? iframe.parentElement.clientHeight : 900;
            currentModalDocZoom = Math.min(1.0, Math.max(0.5, (containerH - 80) / 1150));
        }

        target.style.transformOrigin = 'top center';
        target.style.transform = `scale(${currentModalDocZoom})`;
        target.style.transition = 'transform 0.18s ease';
    } catch (e) {
        console.warn('Zoom error:', e);
    }
}
window.zoomDocModal = zoomDocModal;

function printKpDocIframe() {
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (!iframe) return;
    try {
        if (iframe.contentWindow) {
            iframe.contentWindow.focus();
            iframe.contentWindow.print();
        }
    } catch (e) {
        console.warn('Print iframe error:', e);
    }
}
window.printKpDocIframe = printKpDocIframe;

function closeKpDocumentPreviewModal() {
    const modal = document.getElementById('kpDocumentPreviewModal');
    const iframe = document.getElementById('kpDocPreviewIframe');
    if (iframe) iframe.src = 'about:blank';
    if (modal) modal.style.display = 'none';
    if (window._kpPreviewProceedUrl) {
        const dest = window._kpPreviewProceedUrl;
        window._kpPreviewProceedUrl = null;
        window.location.href = dest;
    }
}
window.closeKpDocumentPreviewModal = closeKpDocumentPreviewModal;
</script>

<style>
/* 2-Panel 50/50 Split-Screen Live Editor Layout for KP Document Modal */
.kp-doc-split-workspace {
    display: grid;
    grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
    grid-template-rows: minmax(0, 1fr);
    flex: 1 1 0;
    min-height: 0;
    min-width: 0;
    overflow: hidden;
    background: #f8fafc;
}

.kp-doc-split-workspace.kp-preview-only {
    grid-template-columns: 0px minmax(0, 1fr);
}

.kp-doc-split-workspace.kp-preview-only .kp-doc-live-editor-panel {
    display: none;
}

.kp-doc-live-editor-panel,
.fit-document-canvas {
    min-width: 0;
}

.kp-doc-live-editor-panel {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
    background: #ffffff;
    border-right: 1px solid #cbd5e1;
    color: #0f172a;
}

.kp-live-editor-banner {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 18px;
    background: #eff6ff;
    border-bottom: 1px solid #bfdbfe;
    flex-shrink: 0;
}

.kp-live-editor-banner strong {
    display: block;
    font-size: 0.84rem;
    color: #1e3a8a;
}

.kp-live-editor-banner span {
    display: block;
    font-size: 0.74rem;
    color: #2563eb;
    margin-top: 2px;
}

.kp-live-btn-sm {
    background: #ffffff;
    border: 1px solid #93c5fd;
    color: #1d4ed8;
    font-size: 0.74rem;
    font-weight: 700;
    padding: 5px 10px;
    border-radius: 6px;
    cursor: pointer;
}

.kp-live-btn-sm:hover {
    background: #dbeafe;
}

.kp-live-editor-scroll {
    flex: 1 1 0;
    min-height: 0;
    overflow-y: auto;
    padding: 16px 18px 24px;
    display: flex;
    flex-direction: column;
    gap: 14px;
}

.kp-live-section-box {
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
    padding: 14px;
}

.kp-live-section-title {
    font-size: 0.76rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    color: #475569;
    margin-bottom: 10px;
}

.kp-live-grid-2 {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
}

.kp-live-grid-3 {
    display: grid;
    grid-template-columns: 1.2fr 1fr 1fr;
    gap: 10px;
}

.kp-live-label {
    display: block;
    font-size: 0.76rem;
    font-weight: 700;
    color: #334155;
    margin-bottom: 4px;
}

.kp-live-input,
.kp-live-textarea {
    width: 100%;
    padding: 8px 10px;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    font-size: 0.84rem;
    color: #0f172a;
    background: #ffffff;
    box-sizing: border-box;
    font-family: inherit;
}

.kp-live-input:focus,
.kp-live-textarea:focus {
    outline: none;
    border-color: #2563eb;
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}

.kp-direct-edit-bar {
    display: flex;
    align-items: flex-start;
    gap: 8px;
    margin-top: 10px;
    padding: 8px 10px;
    background: #ffffff;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    font-size: 0.76rem;
    color: #334155;
    cursor: pointer;
}

.kp-direct-edit-bar input {
    margin-top: 2px;
}

@media (max-width: 900px) {
    .kp-doc-split-workspace {
        display: flex;
        flex-direction: column;
        overflow-y: auto;
    }
    .kp-doc-live-editor-panel {
        height: auto;
        flex: 0 0 auto;
        border-right: none;
        border-bottom: 1px solid #cbd5e1;
    }
    .kp-live-editor-scroll {
        flex: 0 0 auto;
        max-height: 38vh;
    }
    .fit-document-canvas {
        flex: 0 0 auto !important;
        min-height: 520px !important;
        overflow-y: auto !important;
    }
    .pangkat-tri-grid {
        grid-template-columns: 1fr !important;
        overflow-y: auto;
    }
}

@media (max-width: 640px) {
    .fit-document-modal,
    .pangkat-modal-content {
        width: 100vw !important;
        height: 100vh !important;
        max-height: 100vh !important;
        border-radius: 0 !important;
    }
    .fit-document-toolbar,
    .pangkat-modal-content .modal-header {
        padding: 10px 12px !important;
        flex-wrap: wrap !important;
        gap: 8px !important;
    }
    .kp-live-grid-2,
    .kp-live-grid-3 {
        grid-template-columns: 1fr !important;
    }
    .kp-live-editor-banner {
        flex-direction: column;
        align-items: flex-start;
    }
}

@media print {
    @page {
        size: 8.5in 14in;
        margin: 15mm;
    }
    body * {
        visibility: hidden !important;
    }
    .document-paper-container, .document-paper-container * {
        visibility: visible !important;
    }
    .document-paper-container {
        position: absolute !important;
        left: 0 !important;
        top: 0 !important;
        width: 100% !important;
        box-shadow: none !important;
        padding: 0 !important;
        margin: 0 !important;
    }
    .modal-header, .countdown-banner, .btn-action, .no-print, .fit-document-toolbar, .kp-doc-live-editor-panel {
        display: none !important;
    }
}
</style>
