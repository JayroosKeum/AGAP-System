<?php
session_start();

$roleId = (int) ($_SESSION['role_id'] ?? 0);
if ($roleId === 3) {
    header('Location: ../dashboard/lupon-dashboard.php#jurisdictionQueue');
    exit;
}
if (!in_array($roleId, [1, 2], true)) {
    header('Location: ' . ($roleId === 4 ? '../dashboard/server-dashboard.php' : '../auth/login.php'));
    exit;
}

$canIssueCfa = true;
$preselectedCaseId = filter_var($_GET['case_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;

include '../../layouts/header.php';
?>

<link rel="stylesheet" href="../../assets/css/dashboard.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/dashboard.css'); ?>">
<link rel="stylesheet" href="../../assets/css/documents.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/documents.css'); ?>">
<link rel="stylesheet" href="../../assets/css/cases.css?v=<?php echo filemtime(__DIR__ . '/../../assets/css/cases.css'); ?>">
<style>
.cfa-page-shell {
    max-width: 1120px;
    margin: 0 auto;
    padding: 4px 4px 32px;
    display: flex;
    flex-direction: column;
    gap: 20px;
}
.cfa-hero-header {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 16px;
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 20px 24px;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
}
.cfa-back-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 5px 12px;
    border-radius: 999px;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    color: #334155;
    font-size: 0.8rem;
    font-weight: 600;
    text-decoration: none;
    margin-bottom: 10px;
    transition: background-color 0.15s ease, border-color 0.15s ease;
}
.cfa-back-pill:hover {
    background: #f1f5f9;
    border-color: #cbd5e1;
}
.cfa-hero-header h1 {
    margin: 0 0 6px;
    font-size: 1.4rem;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: -0.01em;
}
.cfa-hero-header p {
    margin: 0;
    font-size: 0.88rem;
    color: #475569;
    line-height: 1.5;
    max-width: 720px;
}
.cfa-statute-pill {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 999px;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    color: #1d4ed8;
    font-size: 0.76rem;
    font-weight: 700;
    white-space: nowrap;
}
.cfa-card {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 24px;
    box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
}
.cfa-card-head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    padding-bottom: 16px;
    margin-bottom: 18px;
    border-bottom: 1px solid #f1f5f9;
}
.cfa-card-head h2 {
    margin: 0 0 4px;
    font-size: 1.05rem;
    font-weight: 700;
    color: #0f172a;
}
.cfa-card-head p {
    margin: 0;
    font-size: 0.84rem;
    color: #64748b;
    line-height: 1.5;
}
.cfa-form-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 16px;
}
.cfa-form-full {
    grid-column: 1 / -1;
}
.cfa-card .form-group {
    margin-bottom: 0;
}
.cfa-card .form-group label {
    display: block;
    font-size: 0.82rem;
    font-weight: 700;
    color: #1e293b;
    margin-bottom: 6px;
}
.cfa-card .form-group select,
.cfa-card .form-group textarea {
    width: 100%;
    max-width: 100%;
    box-sizing: border-box;
    border: 1px solid #cbd5e1;
    border-radius: 9px;
    padding: 10px 12px;
    font-size: 0.88rem;
    color: #0f172a;
    background: #ffffff;
    transition: border-color 0.15s ease, box-shadow 0.15s ease;
}
.cfa-card .form-group select:focus,
.cfa-card .form-group textarea:focus {
    outline: none;
    border-color: #2563eb;
    box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
}
.cfa-preview-box {
    border-radius: 10px;
    padding: 14px 16px;
    border: 1px solid #e2e8f0;
    background: #f8fafc;
    font-size: 0.85rem;
    line-height: 1.55;
    color: #334155;
}
.cfa-actions-bar {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    padding-top: 16px;
    margin-top: 4px;
    border-top: 1px solid #f1f5f9;
}
.cfa-actions-bar .btn-create {
    padding: 10px 20px;
    font-size: 0.88rem;
    font-weight: 700;
    border-radius: 9px;
}
.cfa-table-wrap {
    overflow-x: auto;
    border: 1px solid #e2e8f0;
    border-radius: 10px;
}
.cfa-table-wrap table {
    width: 100%;
    border-collapse: collapse;
    margin: 0;
}
.cfa-table-wrap thead th {
    background: #f8fafc;
    color: #475569;
    font-size: 0.74rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    padding: 11px 14px;
    border-bottom: 1px solid #e2e8f0;
    text-align: left;
}
.cfa-table-wrap tbody td {
    padding: 12px 14px;
    font-size: 0.84rem;
    color: #1e293b;
    border-bottom: 1px solid #f1f5f9;
    vertical-align: middle;
}
.cfa-table-wrap tbody tr:last-child td {
    border-bottom: none;
}
.cfa-table-wrap tbody tr:hover {
    background: #f8fafc;
}
@media (max-width: 768px) {
    .cfa-form-grid {
        grid-template-columns: 1fr;
    }
    .cfa-hero-header,
    .cfa-card {
        padding: 16px;
    }
}
</style>

<div class="dashboard-layout">
    <?php include '../../layouts/sidebar.php'; ?>

    <div class="main-content">
        <?php include '../../layouts/navbar.php'; ?>

        <div class="cfa-page-shell">
            <div class="cfa-hero-header">
                <div>
                    <a href="../cases/case-list.php" class="cfa-back-pill">
                        <svg class="back-icon" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <line x1="19" y1="12" x2="5" y2="12"></line>
                            <polyline points="12 19 5 12 12 5"></polyline>
                        </svg>
                        <span>Back to Cases</span>
                    </a>
                    <h1>Certificate to File Action (CFA) &amp; Bar Certification</h1>
                    <p>Issue official Certification to File Action (KP Form 20), Certificate to Bar Action (KP Form 20-A), or Certificate to Bar Counterclaim (KP Form 20-B) in accordance with RA 7160 Sec. 412.</p>
                </div>
                <span class="cfa-statute-pill">RA 7160 &middot; Sec. 412</span>
            </div>

            <div id="cfaMessage" role="alert" style="display: none;"></div>

            <?php if ($canIssueCfa): ?>
            <section class="cfa-card">
                <div class="cfa-card-head">
                    <div>
                        <h2>Issue Certificate to File Action / Bar Certification</h2>
                        <p>The backend automatically verifies eligibility and recommends the statutory form variant (KP Form 20, 20-A, or 20-B) based on party appearance, conciliation outcomes, and show-cause records.</p>
                    </div>
                </div>

                <form id="cfaIssueForm" class="cfa-form">
                    <div class="cfa-form-grid">
                        <div class="form-group cfa-form-full">
                            <label for="cfaCaseId">Select Case <span class="required-mark" aria-hidden="true">*</span></label>
                            <select id="cfaCaseId" name="case_id" required>
                                <option value="">Loading cases...</option>
                            </select>
                        </div>

                        <div id="cfaCasePreview" class="document-preview muted cfa-preview-box cfa-form-full">
                            Select a case above to review its current status, proceedings outcome, and eligibility.
                        </div>

                        <div class="form-group" id="cfaTypeGroup">
                            <label for="cfaType">CFA Form Variant <span class="required-mark" aria-hidden="true">*</span></label>
                            <select id="cfaType" name="cfa_type" required>
                                <option value="KP Form 20">KP Form 20 — Certificate to File Action (Katibayan Upang Makadulog sa Hukuman)</option>
                                <option value="KP Form 20-A">KP Form 20-A — Certificate to Bar Action (Katibayan Upang Hadlangan ang Paghahain ng Aksyon)</option>
                                <option value="KP Form 20-B">KP Form 20-B — Certificate to Bar Counterclaim (Katibayan Upang Hadlangan ang Ganting-Sakdal)</option>
                            </select>
                            <small id="cfaTypeHelp" style="color: #64748b; font-size: 0.78rem; display: block; margin-top: 5px;">Form variant is determined by case outcome and responsible party under RA 7160.</small>
                        </div>

                        <div class="form-group">
                            <label for="cfaPresetReason">Reason for Issuance <span class="required-mark" aria-hidden="true">*</span></label>
                            <select id="cfaPresetReason" required>
                                <option value="">Select a ground / reason</option>
                                <option value="Respondent summons unserved after documented delivery attempts (Delivery Failure).">Respondent summons unserved after documented delivery attempts (Delivery Failure)</option>
                                <option value="15-day statutory mediation period has lapsed without settlement or constitution of Pangkat Tagapagkasundo (RA 7160 Sec. 410(b)).">15-day statutory mediation period has lapsed (15-day limit reached)</option>
                                <option value="Respondent willfully failed or refused to appear for mediation after repeated summons without justifiable cause.">Respondent failed to appear after repeated summons</option>
                                <option value="Complainant willfully failed or refused to appear for hearing after summons without justifiable cause. Bar action issued pursuant to Sec. 412(b)(1).">Complainant failed to appear (Bar Action - KP Form 20-A)</option>
                                <option value="Conciliation proceedings before the Pangkat Tagapagkasundo failed to reach an amicable settlement within the statutory period.">Conciliation before Pangkat Tagapagkasundo failed</option>
                                <option value="Amicable settlement was formally repudiated by a party within the 10-day statutory period.">Settlement repudiated within 10 days</option>
                                <option value="custom">Other verified ground (specify below)</option>
                            </select>
                        </div>

                        <div class="form-group cfa-form-full">
                            <label for="cfaReasonText">Reason / Specific Findings <span class="required-mark" aria-hidden="true">*</span></label>
                            <textarea id="cfaReasonText" name="reason" rows="4" maxlength="2000" style="resize: vertical;" placeholder="Provide details justifying the issuance of the Certificate to File Action or Bar Certificate." required></textarea>
                        </div>
                    </div>

                    <div class="cfa-actions-bar">
                        <button type="submit" class="btn-create" id="btnSubmitCfa">
                            Issue Certificate to File Action
                        </button>
                    </div>
                </form>
            </section>
            <?php endif; ?>

            <section class="cfa-card">
                <div class="cfa-card-head" style="margin-bottom: 14px; padding-bottom: 12px;">
                    <div>
                        <h2>Recent CFA &amp; Bar Certification Records</h2>
                        <p>Issued certificates and bar actions recorded across active and concluded cases.</p>
                    </div>
                </div>
                <div class="cfa-table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Case No.</th>
                                <th>Complaint Title</th>
                                <th>Form Type</th>
                                <th>Date Issued</th>
                                <th>Reason / Findings</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody id="cfaRecordsTable">
                            <tr>
                                <td colspan="7" class="empty-state">Loading CFA records...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</div>

<script>
window.AGAP_CFA = Object.freeze({
    preselectedCaseId: <?php echo (int) $preselectedCaseId; ?>,
    canIssue: <?php echo $canIssueCfa ? 'true' : 'false'; ?>
});
</script>
<script src="../../assets/js/cfa.js?v=<?php echo filemtime(__DIR__ . '/../../assets/js/cfa.js'); ?>"></script>

<?php include '../../layouts/footer.php'; ?>
