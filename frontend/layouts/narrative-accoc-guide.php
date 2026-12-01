<?php
$narrativeGuideId = isset($narrativeGuideId) && is_string($narrativeGuideId) && $narrativeGuideId !== ''
    ? $narrativeGuideId
    : 'agapNarrativeGuide';
$narrativeTargetSelector = isset($narrativeTargetSelector) && is_string($narrativeTargetSelector) && $narrativeTargetSelector !== ''
    ? $narrativeTargetSelector
    : '#narrative';
?>
<div class="rd-story-guide-card" id="<?php echo htmlspecialchars($narrativeGuideId, ENT_QUOTES, 'UTF-8'); ?>" data-narrative-target="<?php echo htmlspecialchars($narrativeTargetSelector, ENT_QUOTES, 'UTF-8'); ?>" aria-label="Incident narrative quality checklist">
    <div class="rd-story-guide-head">
        <div class="rd-story-guide-title">
            <strong data-en="Incident Narrative Standards">Gabay sa Kalidad ng Salaysay</strong>
            <small data-en="Write a clear, factual incident statement in your own words. Date, location, and party details belong in their dedicated fields.">Sumulat ng malinaw at totoong salaysay. Ang petsa, lugar, at mga sangkot ay ilalagay sa kani-kanilang nakalaang field.</small>
        </div>
        <span class="rd-story-guide-score" data-story-score>0 / 4 natugunan</span>
    </div>

    <div class="rd-story-guide" role="list" aria-label="Narrative quality checklist">
        <span class="rd-story-guide-label">Quality:</span>
        <span class="rd-story-chip" role="listitem" data-story-chip="accuracy" title="Accuracy (Tama): Gumamit ng totoong mga salita at malinaw na detalye." data-en-title="Accuracy: Use real words and clear statement details.">
            <span class="rd-story-chip-icon" aria-hidden="true"></span>
            <span data-en="Accuracy">Accuracy (Tama)</span>
        </span>
        <span class="rd-story-chip" role="listitem" data-story-chip="clarity" title="Clarity (Malinaw): Gumamit ng maayos na pangungusap at bantas; iwasan ang ALL CAPS." data-en-title="Clarity: Use clear sentences and punctuation; avoid ALL CAPS.">
            <span class="rd-story-chip-icon" aria-hidden="true"></span>
            <span data-en="Clarity">Clarity (Malinaw)</span>
        </span>
        <span class="rd-story-chip" role="listitem" data-story-chip="conciseness" title="Conciseness (Direkta): Direkta sa punto at hindi paulit-ulit." data-en-title="Conciseness: Keep it direct and avoid unnecessary repetition.">
            <span class="rd-story-chip-icon" aria-hidden="true"></span>
            <span data-en="Conciseness">Conciseness (Direkta)</span>
        </span>
        <span class="rd-story-chip" role="listitem" data-story-chip="objectivity" title="Objectivity (Walang Panghuhusga): Ilahad ang totoong pangyayari nang walang mura o pang-iinsulto." data-en-title="Objectivity: State facts fairly without profanity or insults.">
            <span class="rd-story-chip-icon" aria-hidden="true"></span>
            <span data-en="Objectivity">Objectivity (Walang Panghuhusga)</span>
        </span>
    </div>

    <p class="rd-story-guide-feedback" data-story-feedback data-en="Provide a clear, factual incident statement.">
        Maglagay ng malinaw at totoong salaysay ng pangyayari.
    </p>
</div>
