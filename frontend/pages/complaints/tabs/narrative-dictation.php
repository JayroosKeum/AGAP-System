<?php
$isResidentDictation = (($_SESSION['role_name'] ?? '') === 'Resident');
$dictationTargetId = isset($dictationTargetId) && is_string($dictationTargetId) && $dictationTargetId !== ''
    ? $dictationTargetId
    : 'narrative';
$dictationTranscriptId = 'narrativeTranscript_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $dictationTargetId);
static $narrativeDictationScriptEmitted = false;
static $dictationGuardrailConfig = null;
if ($dictationGuardrailConfig === null) {
    $dictationGuardrailConfig = ['max_duration_sec' => 120, 'max_chars' => 15000];
    try {
        $usageServicePath = __DIR__ . '/../../../../backend/services/AiTranscriptionUsageService.php';
        if (is_file($usageServicePath)) {
            require_once $usageServicePath;
            $loadedCfg = AiTranscriptionUsageService::getConfig();
            $dictationGuardrailConfig['max_duration_sec'] = (int) ($loadedCfg['max_duration_sec'] ?? 120);
            $dictationGuardrailConfig['max_chars'] = (int) ($loadedCfg['max_chars'] ?? 15000);
        }
    } catch (Throwable) {
        // Fallback to defaults
    }
}
$dictationMaxSec = (int) $dictationGuardrailConfig['max_duration_sec'];
$dictationMaxChars = (int) $dictationGuardrailConfig['max_chars'];
$dictationMins = intdiv($dictationMaxSec, 60);
$dictationRemSec = $dictationMaxSec % 60;
$dictationDurationEn = $dictationRemSec === 0
    ? ($dictationMins . ' ' . ($dictationMins === 1 ? 'minute' : 'minutes') . " ({$dictationMaxSec}s)")
    : ($dictationMaxSec . ' seconds');
$dictationDurationTl = $dictationRemSec === 0
    ? ($dictationMins . ' minuto' . " ({$dictationMaxSec}s)")
    : ($dictationMaxSec . ' segundo');
$dictationNoticeText = "Magrekord ng hanggang {$dictationDurationTl} sa Filipino, English, o pareho. Humingi ng pahintulot sa sinumang ire-rekord.";
$dictationHelpId = 'dictationHelp_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $dictationTargetId);
?>
<div class="narrative-dictation" data-narrative-dictation data-target-textarea="<?= htmlspecialchars($dictationTargetId, ENT_QUOTES, 'UTF-8') ?>" data-max-seconds="<?= $dictationMaxSec ?>" data-max-chars="<?= $dictationMaxChars ?>" hidden>
    <div class="narrative-dictation-bar">
        <button type="button" class="dictation-mic-btn" data-dictation-start title="<?= $isResidentDictation ? 'Magdikta' : 'Dictate' ?>" aria-label="<?= $isResidentDictation ? 'Magdikta' : 'Dictate' ?>"<?= $isResidentDictation ? ' data-en-title="Dictate" data-en-aria-label="Dictate"' : '' ?>>
            <img src="../../assets/images/mic-dictate.png" alt="Dictate" class="dictation-mic-img">
        </button>
        <div class="dictation-help-wrap">
            <button type="button" class="dictation-help-btn" data-dictation-help-btn aria-expanded="false" aria-controls="<?= htmlspecialchars($dictationHelpId, ENT_QUOTES, 'UTF-8') ?>" aria-label="Voice dictation help" title="Voice dictation help">?</button>
            <div id="<?= htmlspecialchars($dictationHelpId, ENT_QUOTES, 'UTF-8') ?>" class="dictation-help-popover" data-dictation-help-popover role="tooltip" hidden>
                <?= htmlspecialchars($dictationNoticeText, ENT_QUOTES, 'UTF-8') ?>
            </div>
        </div>
        <span class="dictation-countdown" data-dictation-time aria-live="off" hidden></span>
    </div>
    <div class="narrative-dictation-body" data-dictation-workspace hidden>
        <p data-dictation-status role="status"></p>
        <div class="ai-narrative-tools">
            <button type="button" class="btn-outline-sm" data-dictation-stop hidden<?= $isResidentDictation ? ' data-en="Stop recording"' : '' ?>>Ihinto ang pagrekord</button>
            <button type="button" class="btn-outline-sm" data-dictation-discard hidden<?= $isResidentDictation ? ' data-en="Discard"' : '' ?>>Burahin</button>
            <button type="button" class="btn-outline-sm" data-dictation-manual-fallback hidden<?= $isResidentDictation ? ' data-en="Type complaint manually"' : '' ?>>I-type na lang ang salaysay</button>
        </div>
        <div data-dictation-review hidden>
            <audio controls preload="metadata" aria-label="<?= $isResidentDictation ? 'Suriin ang nairekord na audio' : 'Review recorded audio' ?>"<?= $isResidentDictation ? ' data-en-aria-label="Review recorded audio"' : '' ?> data-dictation-audio></audio>
            <div data-dictation-send-controls>
                <label class="ai-consent-checkbox-label">
                    <input type="checkbox" data-dictation-consent>
                    <span<?= $isResidentDictation ? ' data-en="I agree to send this recording to an external transcription service."' : '' ?>>Sumasang-ayon akong ipadala ang rekord na ito sa panlabas na serbisyo para sa transkripsyon.</span>
                </label>
                <div class="ai-narrative-preview-actions">
                    <button type="button" class="btn-create btn-sm" data-dictation-send<?= $isResidentDictation ? ' data-en="Transcribe recording"' : '' ?>>I-transcribe ang rekord</button>
                </div>
            </div>
        </div>
        <div data-dictation-preview hidden>
            <label for="<?= htmlspecialchars($dictationTranscriptId, ENT_QUOTES, 'UTF-8') ?>"<?= $isResidentDictation ? ' data-en="Review and edit transcript"' : '' ?>>Suriin at i-edit ang transcript</label>
            <textarea id="<?= htmlspecialchars($dictationTranscriptId, ENT_QUOTES, 'UTF-8') ?>" data-dictation-text rows="4" maxlength="<?= $dictationMaxChars ?>"></textarea>
            <div class="agap-char-counter" data-dictation-char-count aria-live="polite"></div>
            <small class="field-hint"<?= $isResidentDictation ? ' data-en="Check names, dates, amounts, and any unclear words against the recording."' : '' ?>>Suriin ang mga pangalan, petsa, halaga, at anumang malabong salita laban sa rekord.</small>
            <div class="ai-narrative-preview-actions">
                <button type="button" class="btn-create btn-sm" data-dictation-apply<?= $isResidentDictation ? ' data-en="Add to narrative"' : '' ?>>Idagdag sa salaysay</button>
            </div>
        </div>
    </div>
</div>
<?php if (!$narrativeDictationScriptEmitted): $narrativeDictationScriptEmitted = true; ?>
<script defer src="../../assets/js/narrative-dictation.js?v=<?= filemtime(__DIR__ . '/../../../assets/js/narrative-dictation.js') ?>"></script>
<?php endif; ?>
