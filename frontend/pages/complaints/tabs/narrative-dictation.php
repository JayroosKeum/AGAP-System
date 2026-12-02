<?php
$isResidentDictation = (($_SESSION['role_name'] ?? '') === 'Resident');
$dictationTargetId = isset($dictationTargetId) && is_string($dictationTargetId) && $dictationTargetId !== ''
    ? $dictationTargetId
    : 'narrative';
$dictationTranscriptId = 'narrativeTranscript_' . preg_replace('/[^a-zA-Z0-9_-]/', '', $dictationTargetId);
static $narrativeDictationScriptEmitted = false;
?>
<details class="narrative-dictation" data-narrative-dictation data-target-textarea="<?= htmlspecialchars($dictationTargetId, ENT_QUOTES, 'UTF-8') ?>" hidden>
    <summary<?= $isResidentDictation ? ' data-en="Dictate with Gemini"' : '' ?>>Idikta gamit ang Gemini</summary>
    <div class="narrative-dictation-body">
        <p class="field-hint"<?= $isResidentDictation ? ' data-en="Record up to 90 seconds in Filipino, English, or both. Get permission from anyone you record."' : '' ?>>Magrekord ng hanggang 90 segundo sa Filipino, English, o pareho. Humingi ng pahintulot sa sinumang ire-rekord.</p>
        <p data-dictation-status role="status"></p>
        <div class="ai-narrative-tools">
            <button type="button" class="btn-outline-sm" data-dictation-start<?= $isResidentDictation ? ' data-en="Start recording"' : '' ?>>Simulan ang pagrekord</button>
            <button type="button" class="btn-outline-sm" data-dictation-stop hidden<?= $isResidentDictation ? ' data-en="Stop recording"' : '' ?>>Ihinto ang pagrekord</button>
            <button type="button" class="btn-outline-sm" data-dictation-discard hidden<?= $isResidentDictation ? ' data-en="Discard"' : '' ?>>Burahin</button>
            <span data-dictation-time aria-hidden="true" hidden></span>
        </div>
        <div data-dictation-review hidden>
            <audio controls preload="metadata" aria-label="<?= $isResidentDictation ? 'Suriin ang nairekord na audio' : 'Review recorded audio' ?>"<?= $isResidentDictation ? ' data-en-aria-label="Review recorded audio"' : '' ?> data-dictation-audio></audio>
            <div data-dictation-send-controls>
                <label class="ai-consent-checkbox-label">
                    <input type="checkbox" data-dictation-consent>
                    <span<?= $isResidentDictation ? ' data-en="I agree to send this recording to Google Gemini for transcription."' : '' ?>>Sumasang-ayon akong ipadala ang rekord na ito sa Google Gemini para sa transkripsyon.</span>
                </label>
                <div class="ai-narrative-preview-actions">
                    <button type="button" class="btn-create btn-sm" data-dictation-send<?= $isResidentDictation ? ' data-en="Transcribe recording"' : '' ?>>I-transcribe ang rekord</button>
                </div>
            </div>
        </div>
        <div data-dictation-preview hidden>
            <label for="<?= htmlspecialchars($dictationTranscriptId, ENT_QUOTES, 'UTF-8') ?>"<?= $isResidentDictation ? ' data-en="Review and edit transcript"' : '' ?>>Suriin at i-edit ang transcript</label>
            <textarea id="<?= htmlspecialchars($dictationTranscriptId, ENT_QUOTES, 'UTF-8') ?>" data-dictation-text rows="4" maxlength="15000"></textarea>
            <small class="field-hint"<?= $isResidentDictation ? ' data-en="Check names, dates, amounts, and any unclear words against the recording."' : '' ?>>Suriin ang mga pangalan, petsa, halaga, at anumang malabong salita laban sa rekord.</small>
            <div class="ai-narrative-preview-actions">
                <button type="button" class="btn-create btn-sm" data-dictation-apply<?= $isResidentDictation ? ' data-en="Add to narrative"' : '' ?>>Idagdag sa salaysay</button>
            </div>
        </div>
    </div>
</details>
<?php if (!$narrativeDictationScriptEmitted): $narrativeDictationScriptEmitted = true; ?>
<script defer src="../../assets/js/narrative-dictation.js?v=<?= filemtime(__DIR__ . '/../../../assets/js/narrative-dictation.js') ?>"></script>
<?php endif; ?>
