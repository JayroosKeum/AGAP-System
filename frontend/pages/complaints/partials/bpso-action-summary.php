<?php
$isBpsoGrievanceRetained = strcasecmp((string) ($intakeScreeningMeta['concern_type'] ?? ''), 'Grievance') === 0
    && (($intakeScreeningMeta['assigned_queue'] ?? '') === 'BPSO_GRIEVANCE' || ($intakeScreeningMeta['status'] ?? '') === 'BPSO Grievance')
    && !empty($intakeScreeningMeta['bpso_reviewed_at']);
$bpsoDisplayPill = $isBpsoGrievanceRetained ? 'Grievance (BPSO Queue)' : $bpsoStatusVal;
$bpsoActionBadgeClass = match (true) {
    $bpsoStatusVal === 'Endorsed to LISO' => 'background:#dcfce7; color:#166534; border-color:#86efac;',
    $bpsoStatusVal === 'Rejected' => 'background:#ffe4e6; color:#9f1239; border-color:#fecdd3;',
    $isBpsoGrievanceRetained || $bpsoStatusVal === 'Needs Clarification' => 'background:#dbeafe; color:#1e40af; border-color:#bfdbfe;',
    default => 'background:#fef3c7; color:#92400e; border-color:#fde68a;',
};
$bpsoActionLabel = match (true) {
    $bpsoStatusVal === 'Endorsed to LISO' => !empty($intakeScreeningMeta['bpso_blotter_no'])
        ? 'Recorded in Blotter & Forwarded to LISO'
        : 'Validated & Endorsed to LISO',
    $bpsoStatusVal === 'Rejected' => 'Returned / Rejected by BPSO',
    $isBpsoGrievanceRetained => 'Retained in BPSO Grievance Queue',
    $bpsoStatusVal === 'Needs Clarification' => 'Hold / Notice Sent to Complainant (No Strike)',
    default => 'Pending BPSO Review',
};
$bpsoRefLabel = trim((string) ($intakeScreeningMeta['bpso_blotter_no'] ?? '')) ?: 'Not assigned';
$bpsoConcernType = trim((string) ($intakeScreeningMeta['concern_type'] ?? '')) ?: 'Unclassified';
$bpsoReviewer = trim((string) ($intakeScreeningMeta['bpso_reviewer_name'] ?? '')) ?: 'BPSO Officer';
$bpsoReviewedAt = !empty($intakeScreeningMeta['bpso_reviewed_at'])
    ? date('M j, Y · g:i A', strtotime((string) $intakeScreeningMeta['bpso_reviewed_at']))
    : '—';
$bpsoLisoTarget = trim((string) ($intakeScreeningMeta['liso_assigned_name'] ?? ''));
if ($bpsoLisoTarget === '' && $bpsoStatusVal === 'Endorsed to LISO') {
    $bpsoLisoTarget = 'LISO Screening Queue (Any Available On-Duty LISO)';
}
$bpsoAdditionalDetails = trim((string) ($intakeScreeningMeta['additional_details'] ?? ''));
?>
<style>
    .bpso-review-case { border-bottom:1px solid #e2e8f0; padding-bottom:14px; margin-bottom:16px; }
    .bpso-review-case-line { align-items:center; display:flex; flex-wrap:wrap; gap:10px; justify-content:space-between; }
    .bpso-review-channel-wrap { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
    .bpso-review-badge { background:#0f172a; border-radius:6px; color:#fff; font-size:.7rem; font-weight:800; letter-spacing:0.03em; padding:4px 9px; }
    .bpso-review-filed { color:#64748b; font-size:.8rem; font-weight:600; }
    .bpso-review-status { border:1px solid transparent; border-radius:999px; font-size:.74rem; font-weight:700; padding:4px 12px; }
    .bpso-party-grid { display:grid; gap:12px; grid-template-columns:repeat(2,minmax(0,1fr)); margin-bottom:12px; }
    .bpso-party-card { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:13px 15px; display:grid; gap:6px; }
    .bpso-party-head { display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; }
    .bpso-party-role { font-size:.7rem; font-weight:800; letter-spacing:0.05em; text-transform:uppercase; color:#64748b; }
    .bpso-party-pill { font-size:.7rem; font-weight:700; padding:2px 8px; border-radius:999px; border:1px solid transparent; }
    .bpso-party-pill.is-ok { background:#ecfdf5; color:#047857; border-color:#a7f3d0; }
    .bpso-party-pill.is-info { background:#eff6ff; color:#1d4ed8; border-color:#bfdbfe; }
    .bpso-party-pill.is-warn { background:#fffbeb; color:#b45309; border-color:#fde68a; }
    .bpso-party-name { font-size:.96rem; font-weight:800; color:#0f172a; margin:0; }
    .bpso-party-detail { font-size:.8rem; color:#475569; line-height:1.45; }
    .bpso-incident-grid { display:grid; gap:12px; grid-template-columns:repeat(2,minmax(0,1fr)); margin-bottom:12px; }
    .bpso-review-summary-card,.bpso-review-narrative { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:12px 15px; }
    .bpso-review-summary-card span,.bpso-review-narrative span { color:#64748b; display:block; font-size:.7rem; margin-bottom:4px; text-transform:uppercase; letter-spacing:0.04em; font-weight:700; }
    .bpso-review-summary-card strong { color:#0f172a; font-size:.86rem; font-weight:700; display:block; line-height:1.4; }
    .bpso-review-narrative strong { color:#0f172a; font-size:.86rem; font-weight:600; display:block; line-height:1.55; }
    .bpso-review-narrative { margin-bottom:16px; }
    .bpso-action-summary-grid { display:grid; gap:12px; grid-template-columns:repeat(3,minmax(0,1fr)); margin-top:12px; }
    .bpso-action-box { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:14px 16px; }
    @media(max-width:900px){.bpso-party-grid,.bpso-incident-grid,.bpso-action-summary-grid{grid-template-columns:1fr}}
</style>

<section id="bpso-action-record" class="liso-compact-card" style="margin-bottom:18px;" aria-labelledby="bpso-action-record-title">
    <div class="bpso-review-case">
        <div class="bpso-review-case-line">
            <div class="bpso-review-channel-wrap">
                <span class="bpso-review-badge"><?= (($intakeScreeningMeta['intake_source'] ?? 'Online') === 'Online') ? 'ONLINE GRIEVANCE SUBMISSION' : 'WALK-IN BLOTTER SUBMISSION' ?></span>
                <span class="bpso-review-filed">Submitted <?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) ($intakeScreeningMeta['created_at'] ?? 'now'))), ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <span class="bpso-review-status" style="<?= $bpsoActionBadgeClass ?>"><?= htmlspecialchars($bpsoDisplayPill, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    </div>

    <div class="bpso-party-grid">
        <div class="bpso-party-card">
            <div class="bpso-party-head">
                <span class="bpso-party-role" id="bpso-action-record-title">Complainant</span>
                <span class="bpso-party-pill <?= !empty($intakeScreeningMeta['submitted_by']) ? 'is-info' : 'is-warn' ?>">
                    <?= !empty($intakeScreeningMeta['submitted_by']) ? 'Registered Resident' : 'Walk-in / Direct Intake' ?>
                </span>
            </div>
            <h2 class="bpso-party-name"><?= htmlspecialchars($bpsoComplainantName, ENT_QUOTES, 'UTF-8') ?></h2>
            <div class="bpso-party-detail">
                <div><?= htmlspecialchars((string) ($bpsoComplainant['contact_no'] ?? 'No mobile number'), ENT_QUOTES, 'UTF-8') ?></div>
                <div><?= htmlspecialchars($bpsoComplainantAddress, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>
        <div class="bpso-party-card">
            <div class="bpso-party-head">
                <span class="bpso-party-role">Respondent</span>
            </div>
            <div class="bpso-party-name"><?= htmlspecialchars($bpsoRespondentName, ENT_QUOTES, 'UTF-8') ?></div>
            <div class="bpso-party-detail">
                <div><?= htmlspecialchars($bpsoRespondentAddress, ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>
    </div>

    <div class="bpso-incident-grid">
        <div class="bpso-review-summary-card"><span>Place of Incident</span><strong><?= htmlspecialchars($bpsoPlace, ENT_QUOTES, 'UTF-8') ?></strong></div>
        <div class="bpso-review-summary-card"><span>Date &amp; Time of Incident</span><strong><?= htmlspecialchars($bpsoIncidentDateTime ?: 'Not provided', ENT_QUOTES, 'UTF-8') ?></strong></div>
    </div>

    <div class="bpso-review-narrative">
        <span>Narrative</span>
        <strong><?= nl2br(htmlspecialchars((string) ($intakeScreeningMeta['narrative'] ?? 'No narrative provided'), ENT_QUOTES, 'UTF-8')) ?></strong>
        <?php if ($bpsoAdditionalDetails !== ''): ?>
            <div style="margin-top:10px;padding-top:8px;border-top:1px dashed #cbd5e1;font-size:0.8rem;color:#334155;">
                <strong>Additional Details:</strong> <?= nl2br(htmlspecialchars($bpsoAdditionalDetails, ENT_QUOTES, 'UTF-8')) ?>
            </div>
        <?php endif; ?>
    </div>

    <div class="bpso-action-box" style="<?= $bpsoStatusVal === 'Endorsed to LISO' ? 'background:#f0fdfa; border-color:#99f6e4;' : ($bpsoStatusVal === 'Rejected' ? 'background:#fff1f2; border-color:#fecdd3;' : '') ?>">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:10px;">
            <div>
                <span style="display:block;font-size:0.7rem;font-weight:800;letter-spacing:0.04em;text-transform:uppercase;color:#64748b;">Action Done by BPSO</span>
                <strong style="font-size:1rem;color:#0f172a;"><?= htmlspecialchars(($bpsoStatusVal === 'Pending BPSO Review' && !$isBpsoGrievanceRetained) ? 'Awaiting BPSO Screening & Blotter Entry' : $bpsoActionLabel, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <?php if ($bpsoStatusVal !== 'Pending BPSO Review' || $isBpsoGrievanceRetained): ?>
                <span class="bpso-review-status" style="<?= $bpsoActionBadgeClass ?>"><?= htmlspecialchars($bpsoDisplayPill, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
        </div>

        <div class="bpso-action-summary-grid">
            <div class="bpso-review-summary-card" style="background:#fff;">
                <span>Blotter Reference No.</span>
                <strong style="font-family:monospace;"><?= htmlspecialchars($bpsoRefLabel, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div class="bpso-review-summary-card" style="background:#fff;">
                <span>Concern Classification</span>
                <strong><?= htmlspecialchars($bpsoConcernType, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div class="bpso-review-summary-card" style="background:#fff;">
                <span>Reviewed By &amp; Date</span>
                <strong><?= htmlspecialchars($bpsoReviewer, ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars($bpsoReviewedAt, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div class="bpso-review-summary-card" style="background:#fff;">
                <span>Identity Verification</span>
                <strong><?= !empty($intakeScreeningMeta['bpso_identity_verified']) ? 'Confirmed' : 'Not Confirmed' ?></strong>
            </div>
            <div class="bpso-review-summary-card" style="background:#fff;">
                <span>Tumana Residency Check</span>
                <strong><?= !empty($intakeScreeningMeta['bpso_respondent_in_tumana']) ? 'Confirmed (Barangay Tumana)' : 'Not Confirmed' ?></strong>
            </div>
            <div class="bpso-review-summary-card" style="background:#fff;">
                <span>Forwarded / Next Queue</span>
                <strong><?= htmlspecialchars($bpsoLisoTarget ?: (string) ($intakeScreeningMeta['status'] ?? $bpsoStatusVal), ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
        </div>

        <?php if (!empty($intakeScreeningMeta['bpso_rejection_reason'])): ?>
            <div style="margin-top:12px;padding:10px 12px;border-radius:8px;background:#fff;border:1px solid #fecdd3;color:#9f1239;font-size:0.84rem;">
                <strong>Notice / Return Reason Sent to Complainant:</strong>
                <div style="margin-top:4px;"><?= nl2br(htmlspecialchars((string) $intakeScreeningMeta['bpso_rejection_reason'], ENT_QUOTES, 'UTF-8')) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($isBpsoGrievanceRetained && !empty($intakeScreeningMeta['resolution_notes'])): ?>
            <div style="margin-top:12px;padding:10px 12px;border-radius:8px;background:#fff;border:1px solid #bfdbfe;color:#1e3a8a;font-size:0.84rem;">
                <strong>BPSO Resolution / Handling Note:</strong>
                <div style="margin-top:4px;"><?= nl2br(htmlspecialchars((string) $intakeScreeningMeta['resolution_notes'], ENT_QUOTES, 'UTF-8')) ?></div>
            </div>
        <?php endif; ?>

        <?php if ($canValidateBpsoIntake && !empty($intakeScreeningMeta['bpso_private_notes'])): ?>
            <div style="margin-top:12px;padding:10px 12px;border-radius:8px;background:#fff;border:1px solid #cbd5e1;color:#334155;font-size:0.84rem;">
                <strong>Private BPSO Staff Notes (Internal Only):</strong>
                <div style="margin-top:4px;"><?= nl2br(htmlspecialchars((string) $intakeScreeningMeta['bpso_private_notes'], ENT_QUOTES, 'UTF-8')) ?></div>
            </div>
        <?php endif; ?>

        <?php if (!empty($informationRequests)): ?>
            <div style="margin-top:14px;padding-top:12px;border-top:1px dashed #cbd5e1;">
                <span style="display:block;font-size:0.72rem;font-weight:800;letter-spacing:0.04em;text-transform:uppercase;color:#475569;margin-bottom:8px;">BPSO Notices &amp; Clarification Requests</span>
                <div style="display:grid;gap:8px;">
                    <?php foreach ($informationRequests as $ir): ?>
                        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;font-size:0.82rem;">
                            <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;color:#64748b;font-size:0.74rem;margin-bottom:4px;">
                                <strong>Notice / Clarification Sent · <?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) $ir['requested_at'])), ENT_QUOTES, 'UTF-8') ?></strong>
                                <span><?= $ir['responded_at'] ? 'Complainant Replied' : 'Awaiting Complainant Reply' ?></span>
                            </div>
                            <div style="color:#0f172a;"><?= nl2br(htmlspecialchars((string) $ir['request_message'], ENT_QUOTES, 'UTF-8')) ?></div>
                            <?php if ($ir['responded_at']): ?>
                                <div style="margin-top:6px;padding-top:6px;border-top:1px dashed #e2e8f0;color:#065f46;">
                                    <strong>Complainant Reply (<?= htmlspecialchars(date('M j, Y · g:i A', strtotime((string) $ir['responded_at'])), ENT_QUOTES, 'UTF-8') ?>):</strong>
                                    <?= nl2br(htmlspecialchars((string) ($ir['response_message'] ?? ''), ENT_QUOTES, 'UTF-8')) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
