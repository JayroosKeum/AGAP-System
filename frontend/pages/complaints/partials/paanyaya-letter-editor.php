<?php
/**
 * Shared Editable Paanyaya Letter Editor & Live A4 Barangay Tumana Preview.
 *
 * Modes:
 *  - $pnyEditorInline = false (default): renders as the modal overlay inside complaint-details.php
 *  - $pnyEditorInline = true: renders directly full-page inside paanyaya-letter.php
 */
$pnyIsInline = !empty($pnyEditorInline);
$pnyComplaintId = (int) ($complaintId ?? 0);
$pnyCaptainName = (string) ($sysSettings['captain_name'] ?? 'HON. AKIKO LYNNE CENTENO');
$pnyCancelUrl = trim((string) ($pnyEditorCancelUrl ?? ''));
$pnyServersList = is_array($paanyayaServers ?? null) ? $paanyayaServers : [];
if (empty($pnyServersList) && isset($preparationDb) && $preparationDb instanceof PDO) {
    try {
        require_once __DIR__ . '/../../../../backend/services/PaanyayaServiceDelivery.php';
        $pnyServersList = (new PaanyayaServiceDelivery($preparationDb))->servers();
    } catch (Throwable $e) {
        $pnyServersList = [];
    }
}
$todayDow = (int) date('N');
$pnyMinApptDate = $todayDow === 6 ? date('Y-m-d', strtotime('+2 days')) : ($todayDow === 7 ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d'));
?>
<!-- Editable Paanyaya Print / Preview & Auto-Dispatch <?= $pnyIsInline ? 'Workspace' : 'Modal' ?> -->
<div id="paanyayaEditablePreviewModal"
     class="<?= $pnyIsInline ? 'pny-inline-editor-shell' : 'modal' ?>"
     style="<?= $pnyIsInline
         ? 'display: flex; flex-direction: column; background: #ffffff; border: 1px solid #cbd5e1; border-radius: 14px; overflow: hidden; box-shadow: 0 4px 18px rgba(15, 23, 42, 0.06); min-height: calc(100vh - 185px);'
         : 'display:none; z-index: 1080; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.65); align-items: center; justify-content: center; padding: 16px;' ?>">
    <div class="<?= $pnyIsInline ? '' : 'modal-content' ?>"
         style="<?= $pnyIsInline
             ? 'display: flex; flex-direction: column; flex: 1; min-height: 0; width: 100%;'
             : 'max-width: 1180px; width: 96vw; height: 90vh; max-height: 90vh; display: flex; flex-direction: column; padding: 0; overflow: hidden; border-radius: 14px;' ?>">
        <div class="modal-header" style="padding: 14px 22px; border-bottom: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center; flex-shrink: 0;">
            <div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <h2 id="pnyModalHeading" style="margin:0; font-size:1.1rem; font-weight:800; color:#0f172a;">Preview, Edit &amp; Print Paanyaya Letter</h2>
                    <span id="pnyModalInvBadge" style="font-size:0.72rem; font-weight:800; padding:2px 9px; border-radius:9999px; background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe;">1st Paanyaya</span>
                </div>
                <p id="pnyModalSub" style="margin:2px 0 0; font-size:0.8rem; color:#64748b;">
                    Suriin at ayusin ang wording kung kinakailangan. Pagkumpirma at pag-print, awtomatikong maipapadala ang Paanyaya sa Summons Server queue.
                </p>
            </div>
            <?php if (!$pnyIsInline): ?>
                <button type="button" class="close-btn" onclick="closePaanyayaPreviewModal()" aria-label="Close modal" style="font-size:1.6rem; color:#64748b; background:none; border:none; cursor:pointer; line-height:1;">&times;</button>
            <?php endif; ?>
        </div>

        <div class="pny-editor-split-grid" style="display: grid; grid-template-columns: minmax(320px, 420px) 1fr; flex: 1; min-height: 0; overflow: hidden;">
            <!-- Left Panel: Editable Letter Sections -->
            <div style="padding: 16px 18px; border-right: 1px solid #e2e8f0; overflow-y: auto; background: #ffffff; display: flex; flex-direction: column; gap: 12px;">
                <input type="hidden" id="pnyModalComplaintId" value="<?= $pnyComplaintId ?>">
                <input type="hidden" id="pnyModalInvNum" value="1">
                <input type="hidden" id="pnyModalPartyVersion" value="">
                <input type="hidden" id="pnyModalMode" value="dispatch">

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                    <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                        Appointment Date (Mon–Fri)
                        <input type="date" id="pnyEditDate" min="<?= $pnyMinApptDate ?>" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="const d=this.value?new Date(this.value+'T00:00:00').getDay():1;if(d===0||d===6){this.setCustomValidity('Paanyaya appointments can only be scheduled on weekdays (Monday to Friday).');this.reportValidity();window.agapNotify?.('Paanyaya appointments can only be scheduled on weekdays (Monday to Friday).','warning','Paanyaya Schedule');}else{this.setCustomValidity('');}syncPaanyayaModalBodyPreview()">
                    </label>
                    <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                        Appointment Time
                        <input type="time" id="pnyEditTime" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="syncPaanyayaModalBodyPreview()">
                    </label>
                </div>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Venue / Tanggapan
                    <input type="text" id="pnyEditVenue" maxlength="255" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="syncPaanyayaModalBodyPreview()">
                </label>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Letter Title Header
                    <input type="text" id="pnyEditDocTitle" maxlength="120" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="schedulePaanyayaModalRender()">
                </label>

                <div style="padding:10px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; display:flex; flex-direction:column; gap:8px;">
                    <div style="font-size:0.74rem; font-weight:800; color:#475569; text-transform:uppercase; letter-spacing:0.04em;">Mga Partido sa Liham</div>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Nagpaanyaya (Complainant)
                        <input type="text" id="pnyEditCompName" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="syncPaanyayaModalBodyPreview()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Address ng Nagpaanyaya
                        <input type="text" id="pnyEditCompAddr" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Inanyayahan (Respondent)
                        <input type="text" id="pnyEditRespName" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Address ng Inanyayahan
                        <input type="text" id="pnyEditRespAddr" maxlength="255" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                </div>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Salutation
                    <input type="text" id="pnyEditSalutation" maxlength="120" value="Mahal na G/Gng/Bb:" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.84rem;" oninput="schedulePaanyayaModalRender()">
                </label>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Buod ng Usapin / Salaysay
                    <textarea id="pnyEditSalaysay" rows="2" maxlength="1500" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="syncPaanyayaModalBodyPreview()"></textarea>
                </label>

                <div>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                        <label for="pnyEditBody1" style="font-size:0.78rem; font-weight:700; color:#334155;">Pangunahing Talata ng Paanyaya (Editable)</label>
                        <button type="button" onclick="resetPaanyayaModalBody1()" style="background:none; border:none; padding:0; font-size:0.74rem; color:#0284c7; font-weight:700; cursor:pointer;">Reset Wording</button>
                    </div>
                    <textarea id="pnyEditBody1" rows="5" maxlength="3500" style="width:100%; padding:8px 10px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem; line-height:1.45;" oninput="this.dataset.userEdited='1'; schedulePaanyayaModalRender();"></textarea>
                </div>

                <label style="font-size:0.78rem; font-weight:700; color:#334155; display:block;">
                    Ikalawang Talata (Mediation Role)
                    <textarea id="pnyEditBody2" rows="2" maxlength="1000" style="width:100%; margin-top:4px; padding:7px 9px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.82rem;" oninput="schedulePaanyayaModalRender()">Ang inyo pong lingkod ay para lamang mamagitan sa anumang inyong mapag-uusapan.</textarea>
                </label>

                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Pangatlong Talata
                        <input type="text" id="pnyEditBody3" maxlength="500" value="Kung Kaya't inaasahan ang inyong pagtalima sa inyong imbitasyon." style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.8rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                    <label style="font-size:0.76rem; font-weight:700; color:#334155; display:block;">
                        Signatory (Punong Barangay)
                        <input type="text" id="pnyEditCaptain" maxlength="160" value="<?= htmlspecialchars($pnyCaptainName, ENT_QUOTES, 'UTF-8') ?>" style="width:100%; margin-top:3px; padding:6px 8px; border:1px solid #cbd5e1; border-radius:6px; font-size:0.8rem;" oninput="schedulePaanyayaModalRender()">
                    </label>
                </div>

                <div id="pnyModalServerWrap" style="padding:10px 12px; background:#ecfdf5; border:1px solid #a7f3d0; border-radius:8px; font-size:0.78rem; color:#065f46; line-height:1.45; display:grid; gap:6px;">
                    <div><strong>Summons Server Dispatch:</strong> Pagkatapos kumpirmahin, awtomatikong mare-release at mapupunta sa Proof of Service queue ang Paanyaya na ito.</div>
                    <label style="font-weight:700; color:#065f46; display:block;">
                        Assign Summons Server
                        <select id="pnyEditAssignedTo" style="width:100%; margin-top:4px; padding:6px 8px; border:1px solid #6ee7b7; border-radius:6px; font-size:0.8rem; background:#ffffff; color:#0f172a;">
                            <option value="">Auto-assign (Active Summons Server)</option>
                            <?php foreach ($pnyServersList as $srvItem): ?>
                                <option value="<?= (int) $srvItem['user_id'] ?>">
                                    <?= htmlspecialchars((string) $srvItem['full_name'], ENT_QUOTES, 'UTF-8') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
            </div>

            <!-- Right Panel: Live Printable A4 Preview -->
            <div style="background:#475569; display:flex; flex-direction:column; min-height:540px; overflow:hidden;">
                <div style="padding:8px 14px; background:#334155; color:#e2e8f0; font-size:0.78rem; display:flex; justify-content:space-between; align-items:center;">
                    <span>Live Printable A4 Letter Preview (Barangay Tumana Format)</span>
                    <span id="pnyModalPreviewStatus" style="font-size:0.74rem; color:#93c5fd;">Ready</span>
                </div>
                <iframe id="paanyayaModalPreviewFrame" title="Editable Paanyaya Letter Preview" loading="lazy" style="width:100%; flex:1; border:none; background:#475569;"></iframe>
            </div>
        </div>

        <div style="padding: 12px 22px; border-top: 1px solid #e2e8f0; background: #f8fafc; display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; flex-shrink: 0;">
            <?php if ($pnyIsInline && $pnyCancelUrl !== ''): ?>
                <a href="<?= htmlspecialchars($pnyCancelUrl, ENT_QUOTES, 'UTF-8') ?>" class="cd-btn-soft" style="text-decoration:none;">Cancel</a>
            <?php else: ?>
                <button type="button" class="cd-btn-soft" onclick="closePaanyayaPreviewModal()">Cancel</button>
            <?php endif; ?>
            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <button type="button" id="pnyModalPrintOnlyBtn" class="cd-btn-soft" onclick="printPaanyayaModalFrameOnly()">Print Preview Only</button>
                <button type="button" id="pnyModalConfirmPrintBtn" class="cd-btn-green" onclick="confirmPrintAndDispatchPaanyaya()">
                    Confirm &amp; Dispatch to Summons Server
                </button>
            </div>
        </div>
    </div>
</div>
