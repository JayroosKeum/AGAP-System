<?php

declare(strict_types=1);

$initialToken = trim((string) ($_GET['token'] ?? ''));
$initialComplaintId = filter_var($_GET['complaint_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: '';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php require __DIR__ . '/../../layouts/connectivity.php'; ?>
    <title>Pending Close Verification · AGAP Barangay Tumana</title>
    <link rel="icon" type="image/jpeg" href="../../assets/images/tumana_logo.jpg">
    <link rel="stylesheet" href="../../assets/css/app.css?v=<?= file_exists(__DIR__ . '/../../assets/css/app.css') ? filemtime(__DIR__ . '/../../assets/css/app.css') : '1' ?>">
    <link rel="stylesheet" href="../../assets/css/landing.css?v=<?= file_exists(__DIR__ . '/../../assets/css/landing.css') ? filemtime(__DIR__ . '/../../assets/css/landing.css') : '1' ?>">
</head>
<body class="landing-page">
    <header>
        <nav class="landing-nav" aria-label="Closure verification navigation">
            <a class="landing-brand" href="index.php">
                <img src="../../assets/images/tumana_logo.jpg" alt="Barangay Tumana Seal">
                <span>
                    <strong>AGAP</strong>
                    <small>Barangay Tumana, Marikina City</small>
                </span>
            </a>
            <div class="landing-nav-actions">
                <a href="index.php" class="landing-login">&larr; Back to Home</a>
            </div>
        </nav>
    </header>

    <main style="max-width:760px; margin:36px auto; padding:0 16px; display:grid; gap:20px;">
        <section style="background:#fff; border:1px solid #d7e1db; border-radius:16px; padding:28px; box-shadow:0 8px 24px rgba(16,43,45,0.06);">
            <p class="landing-kicker" style="margin-bottom:6px;">Complainant Closure Verification · Katarungang Pambarangay</p>
            <h1 style="margin:0 0 8px; color:#102b2d; font-size:1.55rem;">Confirm or Object to Pending Case Closure</h1>
            <p style="margin:0 0 18px; color:#475569; font-size:0.93rem; line-height:1.55;">
                If Barangay Tumana staff marked your complaint or settlement as <strong>Pending Close</strong>, you can confirm final closure or submit a formal objection below using your one-time verification link token or 6-digit email OTP.
            </p>

            <?php if ($initialToken !== ''): ?>
                <div style="margin-bottom:16px; padding:12px 14px; border-radius:10px; background:#ecfdf5; border:1px solid #a7f3d0; color:#065f46; font-size:0.9rem;">
                    <strong>Verification Link Detected:</strong> Your one-time verification token has been loaded below. Review and choose Confirm or Object.
                </div>
            <?php endif; ?>

            <form id="closureVerifyForm" method="post" action="closure-verify.php" style="display:grid; gap:14px;">
                <div>
                    <label for="closureToken" style="display:block; font-weight:600; margin-bottom:4px; color:#1e293b;">One-Time Verification Token (from email link)</label>
                    <input id="closureToken" name="verification_token" type="text" value="<?= htmlspecialchars($initialToken, ENT_QUOTES, 'UTF-8') ?>" placeholder="AGAP-CLOSE-..." autocomplete="off" style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px; font-family:monospace;">
                </div>

                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(220px, 1fr)); gap:12px;">
                    <div>
                        <label for="closureOtp" style="display:block; font-weight:600; margin-bottom:4px; color:#1e293b;">6-Digit Email OTP (if using OTP instead of link)</label>
                        <input id="closureOtp" name="otp" type="text" inputmode="numeric" maxlength="6" placeholder="e.g., 123456" autocomplete="one-time-code" style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px;">
                    </div>
                    <div>
                        <label for="closureComplaintId" style="display:block; font-weight:600; margin-bottom:4px; color:#1e293b;">Complaint ID (required only when using OTP)</label>
                        <input id="closureComplaintId" name="complaint_id" type="number" min="1" value="<?= htmlspecialchars((string) $initialComplaintId, ENT_QUOTES, 'UTF-8') ?>" placeholder="e.g., 42" style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px;">
                    </div>
                </div>

                <div>
                    <label for="closureObjectionReason" style="display:block; font-weight:600; margin-bottom:4px; color:#1e293b;">Objection Reason <span style="font-weight:400; color:#64748b;">(required only if objecting / reopening)</span></label>
                    <textarea id="closureObjectionReason" name="objection_reason" rows="3" maxlength="1000" placeholder="Explain if obligations are still unpaid/unfulfilled or if the case should stay active..." style="width:100%; padding:10px 12px; border:1px solid #cbd5e1; border-radius:8px;"></textarea>
                </div>

                <div style="display:flex; flex-wrap:wrap; gap:12px; margin-top:4px;">
                    <button type="button" id="btnConfirmClosure" style="padding:11px 20px; background:#1b6553; color:#fff; border:none; border-radius:8px; font-weight:700; cursor:pointer;">Confirm Final Closure</button>
                    <button type="button" id="btnObjectClosure" style="padding:11px 20px; background:#b91c1c; color:#fff; border:none; border-radius:8px; font-weight:700; cursor:pointer;">Object &amp; Block Closure</button>
                </div>
            </form>

            <div id="closureVerifyResult" hidden style="margin-top:16px; padding:14px; border-radius:10px; font-size:0.92rem; line-height:1.5;"></div>
        </section>

        <section style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:14px; padding:18px 22px; font-size:0.88rem; color:#475569; line-height:1.5;">
            Already have a verified AGAP Resident Portal account? You can also review and confirm closure directly inside <a href="../resident/login.php" style="color:#2b6b5e; font-weight:700;">Resident Sign In</a>.
        </section>
    </main>

    <script>
        (function () {
            const tokenEl = document.getElementById('closureToken');
            const otpEl = document.getElementById('closureOtp');
            const complaintIdEl = document.getElementById('closureComplaintId');
            const reasonEl = document.getElementById('closureObjectionReason');
            const confirmBtn = document.getElementById('btnConfirmClosure');
            const objectBtn = document.getElementById('btnObjectClosure');
            const resultBox = document.getElementById('closureVerifyResult');
            let submitting = false;

            function showResult(ok, text) {
                resultBox.hidden = false;
                resultBox.style.background = ok ? '#ecfdf5' : '#fef2f2';
                resultBox.style.border = ok ? '1px solid #a7f3d0' : '1px solid #fecaca';
                resultBox.style.color = ok ? '#065f46' : '#991b1b';
                resultBox.textContent = text;
            }

            async function submitDecision(decision) {
                if (submitting) return;
                const token = tokenEl.value.trim();
                const otp = otpEl.value.trim();
                const complaintId = complaintIdEl.value.trim();
                const objectionReason = reasonEl.value.trim();

                if (!token && !otp) {
                    showResult(false, 'Enter your verification link token or 6-digit email OTP.');
                    return;
                }
                if (!token && otp && !complaintId) {
                    showResult(false, 'Complaint ID is required when verifying by 6-digit OTP alone.');
                    return;
                }
                if (decision === 'object' && objectionReason.length < 3) {
                    showResult(false, 'Please state why you object to closing this record.');
                    reasonEl.focus();
                    return;
                }

                submitting = true;
                confirmBtn.disabled = true;
                objectBtn.disabled = true;
                const activeBtn = decision === 'confirm' ? confirmBtn : objectBtn;
                const origText = activeBtn.textContent;
                activeBtn.textContent = 'Submitting...';

                try {
                    const payload = {
                        decision,
                        verification_token: token || undefined,
                        otp: otp || undefined,
                        complaint_id: complaintId ? Number(complaintId) : undefined,
                        objection_reason: decision === 'object' ? objectionReason : undefined
                    };
                    const resp = await fetch('../../../backend/api/public/closure-verify.php', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                        body: JSON.stringify(payload)
                    });
                    const data = await resp.json().catch(() => null);
                    if (resp.ok && data && data.success) {
                        showResult(true, data.message || (decision === 'confirm' ? 'Final closure confirmed.' : 'Objection recorded and case reopened.'));
                        confirmBtn.disabled = true;
                        objectBtn.disabled = true;
                        return;
                    }
                    showResult(false, (data && data.message) || 'Unable to process verification request.');
                } catch (_) {
                    showResult(false, 'Network error while verifying closure. Please check your connection and try again.');
                } finally {
                    submitting = false;
                    activeBtn.textContent = origText;
                    if (!resultBox || resultBox.style.color !== 'rgb(6, 95, 70)') {
                        confirmBtn.disabled = false;
                        objectBtn.disabled = false;
                    }
                }
            }

            confirmBtn.addEventListener('click', () => submitDecision('confirm'));
            objectBtn.addEventListener('click', () => submitDecision('object'));
        })();
    </script>
</body>
</html>
