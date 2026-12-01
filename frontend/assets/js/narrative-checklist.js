(function (global) {
    'use strict';

    const ALL_KEYS = [
        'accuracy', 'clarity', 'conciseness', 'objectivity',
    ];

    const LABEL_MAP = {
        accuracy: 'Accuracy (Tama)',
        clarity: 'Clarity (Malinaw)',
        conciseness: 'Conciseness (Direkta)',
        objectivity: 'Objectivity (Walang Panghuhusga)',
    };

    const SHORT_VALID_TL = new Set(['ng', 'na', 'sa', 'si', 'ni', 'ko', 'mo', 'po', 'ba', 'ay', 'at', 'ka', 'pa', 'o', 'nang', 'daw', 'raw', 'din', 'rin']);

    function isGarbageWord(rawWord) {
        const w = String(rawWord || '').toLowerCase().replace(/^[^a-z0-9]+|[^a-z0-9]+$/g, '');
        if (!w) return true;
        if (/^(?:asdf+|qwer+|zxcv+|test+|sample|lorem|ipsum|xxx+|zzz+|blah+|none|n\/a)$/i.test(w)) {
            return true;
        }
        // Catch repeating keyboard-smash chunks like "asdsadasdasddasd"
        if (/([a-z]{2,4})\1{2,}/i.test(w) || /(.)\1{3,}/i.test(w)) {
            return true;
        }
        // Long pure-letter cluster without any vowel, or 5+ consecutive consonants
        if (/^[a-z]{4,}$/i.test(w) && (!/[aeiou]/i.test(w) || /[bcdfghjklmnpqrstvwxyz]{5,}/i.test(w))) {
            return true;
        }
        return false;
    }

    function isValidWord(rawWord) {
        const w = String(rawWord || '').toLowerCase().replace(/^[^a-z0-9]+|[^a-z0-9]+$/g, '');
        if (!w || isGarbageWord(w)) return false;
        if (SHORT_VALID_TL.has(w)) return true;
        if (/^\d+$/.test(w)) return true;
        return w.length >= 2 && /[aeiou]/i.test(w);
    }

    function evaluate(text, options = {}) {
        const val = String(text || '').trim();
        const extra = options.extraCoverage || {};
        const words = val ? val.split(/\s+/).filter(Boolean) : [];
        const validWords = words.filter(isValidWord);
        const garbageWords = words.filter((w) => /[a-z]{4,}/i.test(w) && isGarbageWord(w));

        const lettersOnly = val.replace(/[^A-Za-z]/g, '');
        const upperLetters = val.replace(/[^A-Z]/g, '');
        const isAllCaps = lettersOnly.length >= 16 && (upperLetters.length / lettersOnly.length) > 0.7;

        const hasProfanityOrInsult = /\b(?:puta|putangina|putang\s*ina|tangina|tang\s*ina|gago|gaga|tarantado|tarantada|ulol|bobo|tanga|bwisit|kupal|pakyu|hayop\s+ka|demonyo\s+ka|walanghiya|walang\s+hiya|fuck\w*|shit\w*|bitch\w*|asshole|idiot|stupid|moron)\b/i.test(val)
            || /!{3,}/.test(val);

        const uniqueValidRatio = validWords.length >= 12
            ? (new Set(validWords.map((w) => w.toLowerCase())).size / validWords.length)
            : 1;

        const accuracy = val.length >= 20
            && validWords.length >= 4
            && garbageWords.length === 0;

        const clarity = accuracy
            && val.length >= 35
            && validWords.length >= 6
            && !isAllCaps
            && (/[.,;!?\n]/.test(val) || words.length <= 22);

        const conciseness = accuracy
            && words.length <= 350
            && val.length <= 2500
            && uniqueValidRatio >= 0.34;

        const objectivity = accuracy && !hasProfanityOrInsult;

        const covered = {
            accuracy, clarity, conciseness, objectivity,
        };

        const warnings = {
            accuracy: val.length > 0 && !accuracy && (garbageWords.length > 0 || val.length >= 12),
            clarity: val.length > 0 && (isAllCaps || (words.length > 22 && !/[.,;!?\n]/.test(val))),
            conciseness: words.length > 350 || val.length > 2500 || (validWords.length >= 15 && uniqueValidRatio < 0.34),
            objectivity: hasProfanityOrInsult,
        };

        const metCount = ALL_KEYS.reduce((acc, k) => acc + (covered[k] ? 1 : 0), 0);

        const isTl = (typeof window !== 'undefined' && typeof window.getAppLanguage === 'function')
            ? window.getAppLanguage() === 'tl'
            : (typeof document !== 'undefined' && document.documentElement.getAttribute('data-agap-lang') === 'tl');

        let feedback = isTl
            ? 'Maglagay ng malinaw at totoong salaysay ng pangyayari.'
            : 'Provide a clear, factual incident statement.';
        let feedbackState = 'neutral';

        if (warnings.objectivity) {
            feedback = isTl
                ? 'Paalala sa Objectivity: Iwasan ang pagmumura o pang-iinsulto; ilahad lamang ang totoong pangyayari.'
                : 'Objectivity reminder: Avoid profanity or insults; state only the factual events.';
            feedbackState = 'warning';
        } else if (warnings.accuracy) {
            feedback = isTl
                ? 'Paalala sa Accuracy: Gumamit ng malinaw at totoong salita (iwasan ang random o dummy characters).'
                : 'Accuracy reminder: Use real, clear words (avoid random or placeholder characters).';
            feedbackState = 'warning';
        } else if (warnings.clarity) {
            feedback = isAllCaps
                ? (isTl ? 'Paalala sa Clarity: Iwasan ang pagsulat nang puro ALL CAPS.' : 'Clarity reminder: Avoid typing in all caps.')
                : (isTl ? 'Paalala sa Clarity: Hatiin ang mahabang salaysay gamit ang tuldok (.) o kuwit (,).' : 'Clarity reminder: Break long sentences with periods (.) or commas (,).');
            feedbackState = 'warning';
        } else if (warnings.conciseness) {
            feedback = isTl
                ? 'Paalala sa Conciseness: Panatilihing direkta sa punto at huwag paulit-ulit ang salaysay.'
                : 'Conciseness reminder: Keep the narrative direct and avoid unnecessary repetition.';
            feedbackState = 'warning';
        } else if (val.length > 0 && metCount === ALL_KEYS.length) {
            feedback = isTl
                ? 'Malinaw at direkta ang salaysay.'
                : 'Clear and factual incident statement.';
            feedbackState = 'complete';
        } else if (val.length > 0) {
            feedback = isTl
                ? 'Magdagdag pa ng kaunting detalye ng pangyayari.'
                : 'Add a bit more detail to the incident statement.';
        }

        return {
            covered,
            warnings,
            metCount,
            totalCount: ALL_KEYS.length,
            feedback,
            feedbackState,
        };
    }

    const boundInstances = [];

    function renderResult(container, result) {
        if (!container) return;
        container.querySelectorAll('[data-story-chip]').forEach((chip) => {
            const key = chip.getAttribute('data-story-chip');
            if (!key) return;
            const isCovered = Boolean(result.covered[key]);
            const isWarn = !isCovered && Boolean(result.warnings[key]);
            chip.classList.toggle('is-covered', isCovered);
            chip.classList.toggle('is-warning', isWarn);
        });

        const scoreEl = container.querySelector('[data-story-score]');
        if (scoreEl) {
            const isTl = (typeof window !== 'undefined' && typeof window.getAppLanguage === 'function')
                ? window.getAppLanguage() === 'tl'
                : (typeof document !== 'undefined' && document.documentElement.getAttribute('data-agap-lang') === 'tl');
            scoreEl.textContent = isTl
                ? `${result.metCount} / ${result.totalCount} natugunan`
                : `${result.metCount} / ${result.totalCount} met`;
            scoreEl.classList.toggle('is-complete', result.metCount === result.totalCount);
        }

        const feedbackEl = container.querySelector('[data-story-feedback]');
        if (feedbackEl) {
            feedbackEl.textContent = result.feedback;
            feedbackEl.classList.toggle('is-complete', result.feedbackState === 'complete');
            feedbackEl.classList.toggle('is-warning', result.feedbackState === 'warning');
        }
    }

    function bind(textareaInput, containerInput, options = {}) {
        const textarea = typeof textareaInput === 'string'
            ? document.querySelector(textareaInput)
            : textareaInput;
        const container = typeof containerInput === 'string'
            ? document.querySelector(containerInput)
            : containerInput;
        if (!textarea || !container) return null;

        let currentExtra = options.extraCoverage || null;
        const update = (overrideExtra) => {
            if (overrideExtra !== undefined) {
                currentExtra = overrideExtra;
            }
            const res = evaluate(textarea.value, { extraCoverage: currentExtra || {} });
            renderResult(container, res);
            return res;
        };

        textarea.addEventListener('input', () => {
            currentExtra = null;
            update();
        });
        textarea.addEventListener('change', () => update());
        textarea.addEventListener('blur', () => update());

        const instance = { textarea, container, update };
        boundInstances.push(instance);
        update();
        return instance;
    }

    function refresh(textareaSelector, extraCoverage) {
        const textarea = typeof textareaSelector === 'string'
            ? document.querySelector(textareaSelector)
            : textareaSelector;
        const inst = boundInstances.find((x) => x.textarea === textarea);
        if (inst) {
            return inst.update(extraCoverage);
        }
        return null;
    }

    function bindAll() {
        if (typeof document === 'undefined') return;
        document.querySelectorAll('[data-narrative-target]').forEach((container) => {
            const targetSelector = container.getAttribute('data-narrative-target');
            if (!targetSelector) return;
            const already = boundInstances.some((x) => x.container === container);
            if (!already) {
                bind(targetSelector, container);
            }
        });
    }

    if (typeof window !== 'undefined') {
        window.addEventListener('agapLanguageChanged', () => {
            boundInstances.forEach((inst) => inst.update());
        });
    }

    const exported = { evaluate, bind, refresh, bindAll, ALL_KEYS };
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = exported;
    } else {
        global.AgapNarrativeChecklist = exported;
        if (typeof document !== 'undefined') {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', bindAll);
            } else {
                bindAll();
            }
        }
    }
})(typeof window !== 'undefined' ? window : globalThis);
