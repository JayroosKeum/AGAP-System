/**
 * Shared client-side helpers for canonical Barangay Tumana Block / Area selects.
 * Reads its ordered canonical list from window.AGAP_BLOCK_OPTIONS (injected by BlockOptions::emitClientAssets()).
 */
(function (global) {
    'use strict';

    const getCanonical = () => (Array.isArray(global.AGAP_BLOCK_OPTIONS) ? global.AGAP_BLOCK_OPTIONS.slice() : []);

    function findMatchingCanonical(raw) {
        const clean = String(raw || '').trim();
        if (!clean) return '';
        const list = getCanonical();
        if (list.includes(clean)) return clean;
        const lower = clean.toLowerCase();
        const found = list.find((item) => item.toLowerCase() === lower);
        return found || '';
    }

    /**
     * Selects a value on a block/purok <select>, removing stale legacy options and
     * injecting a temporary "(Legacy value)" option if an older stored value is outside canonical options.
     */
    function setSelectValue(selectEl, rawValue, opts = {}) {
        if (!selectEl) return '';
        const allowLegacy = opts.allowLegacy !== false;
        const outsideValue = opts.outsideValue || null;

        // Prune previously injected temporary legacy options before evaluating the next record.
        Array.from(selectEl.querySelectorAll('option[data-legacy-option="1"]')).forEach((opt) => opt.remove());

        let val = String(rawValue ?? '').trim();
        if (!val) {
            selectEl.selectedIndex = 0;
            return '';
        }

        if (outsideValue && val === 'Non-Resident') {
            val = outsideValue;
        }

        // Exact or case-insensitive canonical/existing option match (never silently convert e.g. "Purok 2" -> "BLK 2")
        for (let i = 0; i < selectEl.options.length; i++) {
            const opt = selectEl.options[i];
            if (opt.disabled) continue;
            if (opt.value === val || opt.value.toLowerCase() === val.toLowerCase()) {
                selectEl.selectedIndex = i;
                return opt.value;
            }
        }

        if (!allowLegacy) {
            selectEl.selectedIndex = 0;
            return '';
        }

        const legacyOpt = document.createElement('option');
        legacyOpt.value = val;
        legacyOpt.textContent = `${val} (Legacy value)`;
        legacyOpt.setAttribute('data-legacy-option', '1');
        legacyOpt.selected = true;
        selectEl.appendChild(legacyOpt);
        selectEl.value = val;
        return val;
    }

    /**
     * Populates a filter dropdown (e.g. #purokRouteSelect or #filterPurok) with the canonical list
     * plus any additional stored legacy values without duplicates or blank entries.
     */
    function populateFilterOptions(selectEl, extraValues = [], opts = {}) {
        if (!selectEl) return;
        const allLabel = opts.allLabel || 'All Blocks / Areas';
        const allValue = opts.allValue ?? '';
        const selected = String(opts.selected ?? selectEl.value ?? allValue);
        const includeNonResident = Boolean(opts.includeNonResident);

        const canonical = getCanonical();
        const seen = new Set(canonical);
        if (includeNonResident) seen.add('Non-Resident');

        const legacyExtras = [];
        if (Array.isArray(extraValues)) {
            extraValues.forEach((raw) => {
                const v = String(raw || '').trim();
                if (v && v !== allValue && !seen.has(v)) {
                    seen.add(v);
                    legacyExtras.push(v);
                }
            });
        }

        selectEl.innerHTML = '';
        const allOpt = document.createElement('option');
        allOpt.value = allValue;
        allOpt.textContent = allLabel;
        selectEl.appendChild(allOpt);

        canonical.forEach((optVal) => {
            const o = document.createElement('option');
            o.value = optVal;
            o.textContent = optVal;
            selectEl.appendChild(o);
        });

        if (includeNonResident) {
            const nr = document.createElement('option');
            nr.value = 'Non-Resident';
            nr.textContent = 'Non-Resident / Outside Tumana';
            selectEl.appendChild(nr);
        }

        legacyExtras.forEach((legVal) => {
            const lo = document.createElement('option');
            lo.value = legVal;
            lo.textContent = `${legVal} (Legacy value)`;
            lo.setAttribute('data-legacy-option', '1');
            selectEl.appendChild(lo);
        });

        if (selected && Array.from(selectEl.options).some((o) => o.value === selected)) {
            selectEl.value = selected;
        } else {
            selectEl.value = allValue;
        }
    }

    /**
     * Detects a canonical Barangay Tumana Block / Area (or 'Non-Resident' outside Marikina/Tumana) from a street address.
     */
    function autoDetectFromAddress(address) {
        if (!address) return '';
        const lower = String(address).toLowerCase();

        const outsideKeywords = [
            'concepcion', 'malanday', 'nangka', 'parang', 'marikina heights', 'fortune',
            'sto. niño', 'sto nino', 'san roque', 'santa elena', 'sta. elena', 'barangka',
            'tañong', 'tanong', 'jesus dela peña', 'ivc', 'industrial valley', 'pasig',
            'quezon city', 'antipolo', 'san mateo', 'montalban', 'cainta', 'manila'
        ];
        for (const kw of outsideKeywords) {
            if (new RegExp('\\b' + kw.replace(/\./g, '\\.') + '\\b', 'i').test(lower)) {
                return 'Non-Resident';
            }
        }

        // Exact named areas first (longer/more specific phrases before generic numbers)
        const namedMatchers = [
            { re: /\btuason\s+ville\s*1\b|\btuason\s+ville\b/i, val: 'TUASON VILLE 1' },
            { re: /\bgacmai\b/i, val: 'GACMAI, ROAD 3' },
            { re: /\brivenai\b/i, val: 'RIVENAI, ROAD 3' },
            { re: /\bsamaka\b/i, val: 'SAMAKA JDR' },
            { re: /\bgreenfield\b/i, val: 'GREENFIELD' },
            { re: /\broad\s*1[\s\-–]*2\b|\broad\s*[12]\b/i, val: 'ROAD 1-2' },
            { re: /\biwahig\b/i, val: 'IWAHIG' },
            { re: /\bliwanag\b/i, val: 'LIWANAG' },
            { re: /\bdpnai\b|\bdoña\s+petra\b|\bdona\s+petra\b/i, val: 'DPNAI' },
            { re: /\btwinville\b/i, val: 'TWINVILLE' },
            { re: /\bdaisy\b/i, val: 'DAISY ST.' },
        ];
        for (const rule of namedMatchers) {
            if (rule.re.test(lower)) {
                return findMatchingCanonical(rule.val) || '';
            }
        }

        // Match Block / BLK number patterns (check combined ranges before single numbers)
        const canonical = getCanonical();
        for (const item of canonical) {
            if (!item.startsWith('BLK ')) continue;
            const suffix = item.slice(4);
            if (/^\d+[-\/]/.test(suffix)) {
                const esc = suffix.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                if (new RegExp(`\\b(?:blk|block)\\s*${esc}\\b`, 'i').test(lower)) {
                    return item;
                }
            }
        }

        const singleMatch = lower.match(/\b(?:blk|block)\.?\s*(\d{1,2})\b/i);
        if (singleMatch && singleMatch[1]) {
            const n = Number(singleMatch[1]);
            const exact = findMatchingCanonical(`BLK ${n}`);
            if (exact) return exact;
            // Fallback: check if number appears in any combined canonical BLK range/slash entry
            for (const item of canonical) {
                if (!item.startsWith('BLK ')) continue;
                const suffix = item.slice(4);
                if (suffix.includes('/')) {
                    if (suffix.split('/').map(Number).includes(n)) return item;
                } else if (suffix.includes('-')) {
                    const [a, b] = suffix.split('-').map(Number);
                    if (!Number.isNaN(a) && !Number.isNaN(b) && n >= a && n <= b) return item;
                }
            }
        }

        return '';
    }

    global.AgapBlockOptions = {
        get canonical() {
            return getCanonical();
        },
        findMatchingCanonical,
        setSelectValue,
        populateFilterOptions,
        autoDetectFromAddress,
    };
})(window);
