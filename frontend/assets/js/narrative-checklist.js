(function (global) {
    'use strict';

    const ALL_KEYS = ['what', 'why', 'how'];

    const SHORT_VALID_TL = new Set([
        'ng', 'na', 'sa', 'si', 'ni', 'ko', 'mo', 'po', 'ba', 'ay', 'at', 'ka', 'pa', 'o',
        'nang', 'daw', 'raw', 'din', 'rin', 'may', 'mga', 'ito', 'iyan', 'iyon', 'ang', 'kay',
    ]);

    const COPY = {
        en: {
            title: 'Narrative Completeness Guide',
            advisory: 'Advisory guide — does not block short valid reports',
            score: (met, total) => (met === total ? `${met} / ${total} Complete` : `${met} / ${total} met`),
            emptyTip: 'Helpful details to include: What happened, Why it happened, and How it unfolded or affected you.',
            completeTip: 'Great — your narrative covers what happened, why it happened, and how it unfolded or affected you.',
            missingPrefix: 'Tip — consider adding: ',
            items: {
                what: {
                    title: 'What',
                    sub: 'Incident or act',
                    prompt: 'Describe the specific incident, act, or dispute (e.g., loud noise, obstruction, unpaid debt, threat, damage).',
                },
                why: {
                    title: 'Why',
                    sub: 'Context or reason',
                    prompt: 'Add the background, trigger, or reason it happened (e.g., because, refused to pay/comply, prior argument, unpaid balance).',
                },
                how: {
                    title: 'How',
                    sub: 'Action & impact',
                    prompt: 'Explain how it unfolded (time, sequence, manner) and its effect or harm caused (e.g., disturbed sleep, blocked access, damage).',
                },
            },
            warnings: {
                objectivity: 'Reminder: Avoid profanity or insults; state only the factual events.',
                accuracy: 'Reminder: Use clear, real words (avoid placeholder or random characters).',
                clarityCaps: 'Reminder: Avoid typing the entire narrative in ALL CAPS.',
                clarityPunct: 'Reminder: Break long statements with periods (.) or commas (,).',
                conciseness: 'Reminder: Keep the narrative direct and avoid unnecessary repetition.',
            },
        },
        tl: {
            title: 'Gabay sa Kumpletong Salaysay',
            advisory: 'Gabay lamang — hindi pipigil sa maikling totoong sumbong',
            score: (met, total) => (met === total ? `${met} / ${total} Kumpleto` : `${met} / ${total} natugunan`),
            emptyTip: 'Magandang isama: Ano ang nangyari, Bakit nangyari o dahilan, at Paano ito naganap o nakaapekto.',
            completeTip: 'Kumpleto — malinaw sa salaysay ang Ano, Bakit, at Paano ng pangyayari.',
            missingPrefix: 'Payo — maaari pang idagdag: ',
            items: {
                what: {
                    title: 'Ano (What)',
                    sub: 'Nangyari o kilos',
                    prompt: 'Ilahad ang tiyak na pangyayari o reklamo (hal. maingay na videoke, nakaharang na sasakyan, hindi nabayarang utang, banta, sira).',
                },
                why: {
                    title: 'Bakit (Why)',
                    sub: 'Dahilan o ugat',
                    prompt: 'Banggitin ang dahilan, konteksto, o pinagmulan (hal. dahil/kasi, hindi sumunod sa kasunduan, ayaw magbayad, naunang alitan).',
                },
                how: {
                    title: 'Paano (How)',
                    sub: 'Paraan at epekto',
                    prompt: 'Ipaliwanag kung paano ito naganap (oras, sunod-sunod na kilos) at ang naging epekto o pinsala (hal. hindi makatulog, hindi makadaan).',
                },
            },
            warnings: {
                objectivity: 'Paalala: Iwasan ang pagmumura o pang-iinsulto; ilahad lamang ang totoong pangyayari.',
                accuracy: 'Paalala: Gumamit ng malinaw at totoong salita (iwasan ang random o dummy characters).',
                clarityCaps: 'Paalala: Iwasan ang pagsulat nang puro ALL CAPS.',
                clarityPunct: 'Paalala: Hatiin ang mahabang salaysay gamit ang tuldok (.) o kuwit (,).',
                conciseness: 'Paalala: Panatilihing direkta sa punto at huwag paulit-ulit ang salaysay.',
            },
        },
    };

    const WHAT_INCIDENT_PATTERN = /\b(?:noise|karaoke|videoke|loud|shout(?:ing|ed)?|yell(?:ing|ed)?|bark(?:ing|ed)?|dog|animal|pet|stray|garbage|trash|dump(?:ing|ed)?|smell|odor|drainage|canal|clogged|street\s*light|streetlight|lamp|flood(?:ing|ed)?|water|leak|block(?:ed|ing)?|obstruct(?:ing|ion|ed)?|park(?:ed|ing)?|tricycle|vehicle|car|motorcycle|driveway|gate|alley|road|sidewalk|debt|owe[sd]?|unpaid|loan|borrow(?:ed)?|payment|money|cash|pesos|php|rent|rental|salary|wage|contract|refund|deposit|damage[sd]?|broken|broke|destroy(?:ed)?|vandal|crack(?:ed)?|scratch(?:ed)?|stole|stolen|theft|rob(?:bed)?|missing|taken|took|trespass(?:ing|ed)?|enter(?:ed)?|encroach(?:ing|ed|ment)?|fence|wall|boundary|lot|land|roof|threat(?:en(?:ed|ing)?)?|harass(?:ed|ing|ment)?|bully|intimidat|curse[sd]?|insult(?:ed|ing)?|slander|defam|gossip|rumor|hit|punch(?:ed)?|slap(?:ped)?|push(?:ed)?|kick(?:ed)?|hurt|injur(?:y|ed)|assault|fight|altercation|argument|dispute|quarrel|scam|fraud|cheat(?:ed)?|nuisance|hazard|unsafe|smoke|burning|fire|ingay|maingay|sigaw|nagsigawan|nagsisigaw|tahol|tumahol|aso|hayop|basura|nag-?tapon|mabaho|kanal|baha|barado|ilaw|poste|harang|hinarang|nakaharang|nakaparada|daan|daanan|tarangkahan|utang|pautang|hiram|nanghiram|bayad|hindi\s+nagbayad|pera|salapi|renta|upa|nasira|sinira|sira|basag|nabasag|nawala|kinuha|ninakaw|nakaw|pumasok|pinasok|bakod|pader|hangganan|lupa|banta|pinagbantaan|binantaan|binastos|minura|tsismis|paninira|sinuntok|sinampal|tinulak|sinipa|sinaktan|nasaktan|away|nag-away|alitan|gulo|abala|perwisyo|reklamo|pagnanakaw|pananakit)\b/i;

    const WHAT_VERB_PATTERN = /\b(?:refus(?:e[sd]?|ing)|continu(?:e[sd]?|ing)|occur(?:red)?|happen(?:ed)?|took|broke|caused|dumped|placed|built|parked|blocked|shouted|threatened|attacked|entered|stole|damaged|left|failed|nagpatuloy|naganap|nangyari|nagdulot|nagtapon|naglagay|nagtayo|pumarada|humarang|nagsumbong|nangyari)\b/i;

    const WHY_PATTERN = /\b(?:because|since|due\s+to|owing\s+to|as\s+a\s+result|triggered\s+by|stemming\s+from|prompted\s+by|following|despite|although|even\s+though|refus(?:e[sd]?|ing)\s+to|failed\s+to|would\s+not|won['’]t|didn['’]t|without\s+(?:permission|consent|notice|paying|authority)|overdue|missed\s+(?:the\s+)?deadline|promised\s+to|agreed\s+to|argument\s+over|dispute\s+over|conflict\s+over|reason|root\s+cause|out\s+of\s+anger|retaliat|revenge|drunk|intoxicated|unpaid|dahil|kasi|sapagkat|palibhasa|bunga\s+ng|sanhi\s+ng|dahilan|pinagmulan|rason|matapos|kahit|bagaman|ayaw|tumanggi|hindi\s+(?:nagbayad|sumunod|nakinig|pumayag|binalik|ibinalik|tinupad)|walang\s+(?:paalam|pahintulot|bayad|pasabi)|nangako|napagkasunduan|kasunduan|alitan\s+sa|pagtatalo\s+sa|hindi\s+pagkakaunawaan|lasing|galit|ganti|pagganti|utang\s+na\s+hindi)\b/i;

    const HOW_SEQUENCE_PATTERN = /\b(?:around|at\s+\d|past\s+\d|\d{1,2}(?::\d{2})?\s*(?:am|pm)|every\s+(?:night|day|morning|evening|week|weekend)|repeatedly|several\s+times|multiple\s+times|nearly\s+every|continued|continuing|still\s+going|until\s+now|suddenly|then|thereafter|meanwhile|while|when\s+(?:he|she|they|i|we)|by\s+(?:blocking|shouting|playing|dumping|building|hitting|threatening|taking|entering|parking|refusing|ignoring|insulting)|using\s+|with\s+(?:a|an|his|her|their)\s+|step\s+by\s+step|in\s+front\s+of|inside\s+(?:our|my|the)|tuwing|bandang|alas[-\s]?\d|noong|habang|pagkatapos|tapos|bigla|paulit-ulit|tuloy-tuloy|hanggang\s+ngayon|araw-araw|gabi-gabi|gamit\s+ang|sa\s+pamamagitan|pilit\s+na|harap-harapan)\b/i;

    const HOW_IMPACT_PATTERN = /\b(?:blocked|cannot\s+(?:sleep|pass|enter|exit|work|study|rest)|couldn['’]t\s+(?:sleep|pass|enter|exit)|unable\s+to|disturb(?:ed|ing|ance)?|disrupt(?:ed|ing|ion)?|afraid|scared|fear(?:ing|ful)?|frighten(?:ed|ing)?|unsafe|hazard(?:ous)?|danger(?:ous)?|injured|hurt|bleeding|bruise[sd]?|pain|damaged|destroyed|flood(?:ed|ing)?|pooling\s+water|foul\s+odor|bad\s+smell|stink|inconvenien(?:t|ce)|loss|lost|stress|anxiety|impact|effect|affected|asking\s+for|requesting|seek(?:ing)?\s+(?:help|assistance|action|mediation|inspection|resolution)|abala|naabala|perwisyo|naperwisyo|hindi\s+(?:makatulog|makadaan|makalabas|makapasok|makapagpahinga)|takot|natakot|nangamba|nasaktan|sugat|pasa|pinsala|napinsala|nasira|nawala|bumaha|baha|mabaho|masangsang|delikado|panganib|epekto|naapektuhan|humihingi\s+ng\s+(?:tulong|aksyon|pag-aayos)|nanghihingi\s+ng|hiling\s+na)\b/i;

    function getCurrentLang(container) {
        if (container && container.hasAttribute('data-narrative-lang')) {
            return container.getAttribute('data-narrative-lang') === 'tl' ? 'tl' : 'en';
        }
        if (typeof window !== 'undefined' && typeof window.getAppLanguage === 'function') {
            return window.getAppLanguage() === 'tl' ? 'tl' : 'en';
        }
        if (typeof document !== 'undefined') {
            if (document.documentElement.getAttribute('data-agap-lang') === 'tl') return 'tl';
            if (document.documentElement.lang === 'tl') return 'tl';
        }
        return 'en';
    }

    function isGarbageWord(rawWord) {
        const w = String(rawWord || '').toLowerCase().replace(/^[^a-z0-9]+|[^a-z0-9]+$/g, '');
        if (!w) return true;
        if (/^(?:asdf+|qwer+|zxcv+|test+|sample|lorem|ipsum|xxx+|zzz+|blah+|none|n\/a)$/i.test(w)) {
            return true;
        }
        if (/([a-z]{2,4})\1{2,}/i.test(w) || /(.)\1{3,}/i.test(w)) {
            return true;
        }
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

        const cleanCore = val.length >= 12 && validWords.length >= 3 && garbageWords.length === 0;
        const whatDetected = cleanCore && (
            WHAT_INCIDENT_PATTERN.test(val)
            || (WHAT_VERB_PATTERN.test(val) && validWords.length >= 5)
            || validWords.length >= 10
        );
        const whyDetected = cleanCore && (WHY_PATTERN.test(val) || Boolean(extra.why));
        const howDetected = cleanCore && (
            HOW_SEQUENCE_PATTERN.test(val)
            || HOW_IMPACT_PATTERN.test(val)
            || Boolean(extra.how)
        );

        const covered = {
            what: Boolean(whatDetected || extra.what),
            why: Boolean(whyDetected),
            how: Boolean(howDetected),
        };

        const warnings = {
            what: val.length > 0 && !covered.what && garbageWords.length > 0,
            why: false,
            how: false,
        };

        const metCount = ALL_KEYS.reduce((acc, k) => acc + (covered[k] ? 1 : 0), 0);
        const lang = options.lang || getCurrentLang(options.container || null);
        const copy = COPY[lang] || COPY.en;

        let feedback = copy.emptyTip;
        let feedbackState = 'neutral';

        if (hasProfanityOrInsult) {
            feedback = copy.warnings.objectivity;
            feedbackState = 'warning';
        } else if (garbageWords.length > 0 && val.length >= 6) {
            feedback = copy.warnings.accuracy;
            feedbackState = 'warning';
        } else if (isAllCaps) {
            feedback = copy.warnings.clarityCaps;
            feedbackState = 'warning';
        } else if (words.length > 35 && !/[.,;!?\n]/.test(val)) {
            feedback = copy.warnings.clarityPunct;
            feedbackState = 'warning';
        } else if (words.length > 350 || (validWords.length >= 18 && uniqueValidRatio < 0.34)) {
            feedback = copy.warnings.conciseness;
            feedbackState = 'warning';
        } else if (metCount === ALL_KEYS.length) {
            feedback = copy.completeTip;
            feedbackState = 'complete';
        } else if (val.length > 0) {
            const missingLabels = ALL_KEYS
                .filter((k) => !covered[k])
                .map((k) => `${copy.items[k].title} (${copy.items[k].sub.toLowerCase()})`);
            feedback = copy.missingPrefix + missingLabels.join(', ') + '.';
        }

        return {
            covered,
            warnings,
            metCount,
            totalCount: ALL_KEYS.length,
            feedback,
            feedbackState,
            lang,
        };
    }

    function ensureMarkup(container, lang) {
        if (!container) return;
        const copy = COPY[lang] || COPY.en;
        if (!container.querySelector('[data-story-chip="what"]')) {
            container.classList.add('agap-narrative-guide');
            container.innerHTML = `
                <div class="agap-ng-header">
                    <div class="agap-ng-title-wrap">
                        <span class="agap-ng-title" data-ng-title>${copy.title}</span>
                        <span class="agap-ng-advisory" data-ng-advisory>${copy.advisory}</span>
                    </div>
                    <span class="agap-ng-score" data-story-score>${copy.score(0, ALL_KEYS.length)}</span>
                </div>
                <div class="agap-ng-pills" role="list" aria-label="Narrative completeness checkpoints">
                    ${ALL_KEYS.map((key) => `
                        <button type="button" class="agap-ng-pill" role="listitem" data-story-chip="${key}" aria-pressed="false">
                            <span class="agap-ng-check" aria-hidden="true">○</span>
                            <span class="agap-ng-pill-text">
                                <strong data-ng-pill-title="${key}">${copy.items[key].title}</strong>
                                <small data-ng-pill-sub="${key}">${copy.items[key].sub}</small>
                            </span>
                        </button>
                    `).join('')}
                </div>
                <p class="agap-ng-feedback" data-story-feedback aria-live="polite">${copy.emptyTip}</p>
            `;
        } else {
            const titleEl = container.querySelector('[data-ng-title]');
            if (titleEl) titleEl.textContent = copy.title;
            const advEl = container.querySelector('[data-ng-advisory]');
            if (advEl) advEl.textContent = copy.advisory;
            ALL_KEYS.forEach((key) => {
                const pt = container.querySelector(`[data-ng-pill-title="${key}"]`);
                const ps = container.querySelector(`[data-ng-pill-sub="${key}"]`);
                if (pt) pt.textContent = copy.items[key].title;
                if (ps) ps.textContent = copy.items[key].sub;
            });
        }
    }

    function renderResult(container, result) {
        if (!container) return;
        const lang = result.lang || getCurrentLang(container);
        const copy = COPY[lang] || COPY.en;
        ensureMarkup(container, lang);

        container.querySelectorAll('[data-story-chip]').forEach((chip) => {
            const key = chip.getAttribute('data-story-chip');
            if (!key) return;
            const isCovered = Boolean(result.covered[key]);
            const isWarn = !isCovered && Boolean(result.warnings[key]);
            chip.classList.toggle('is-covered', isCovered);
            chip.classList.toggle('is-warning', isWarn);
            chip.setAttribute('aria-pressed', isCovered ? 'true' : 'false');
            const icon = chip.querySelector('.agap-ng-check');
            if (icon) {
                icon.textContent = isCovered ? '✓' : (isWarn ? '!' : '○');
            }
        });

        const scoreEl = container.querySelector('[data-story-score]');
        if (scoreEl) {
            scoreEl.textContent = copy.score(result.metCount, result.totalCount);
            scoreEl.classList.toggle('is-complete', result.metCount === result.totalCount);
        }

        const feedbackEl = container.querySelector('[data-story-feedback]');
        if (feedbackEl) {
            feedbackEl.textContent = result.feedback;
            feedbackEl.classList.toggle('is-complete', result.feedbackState === 'complete');
            feedbackEl.classList.toggle('is-warning', result.feedbackState === 'warning');
        }
    }

    const boundInstances = [];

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
            const lang = getCurrentLang(container);
            const res = evaluate(textarea.value, {
                extraCoverage: currentExtra || {},
                lang,
                container,
            });
            renderResult(container, res);
            return res;
        };

        ensureMarkup(container, getCurrentLang(container));

        container.addEventListener('click', (ev) => {
            const pill = ev.target.closest?.('[data-story-chip]');
            if (!pill) return;
            const key = pill.getAttribute('data-story-chip');
            const lang = getCurrentLang(container);
            const copy = COPY[lang] || COPY.en;
            const tip = copy.items[key]?.prompt;
            const feedbackEl = container.querySelector('[data-story-feedback]');
            if (feedbackEl && tip) {
                feedbackEl.textContent = `${copy.items[key].title}: ${tip}`;
                feedbackEl.classList.remove('is-complete', 'is-warning');
            }
            textarea.focus();
        });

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
