(() => {
    'use strict';

    function initDictationPanel(panel) {
        if (!panel || panel.dataset.dictationReady === '1') return;
        const targetId = (panel.dataset.targetTextarea || '').trim();
        const narrative = (targetId ? document.getElementById(targetId) : null)
            || panel.closest('.five-narrative-stack, .form-group')?.querySelector('textarea:not([data-dictation-text])')
            || document.getElementById('narrative');
        if (!narrative) return;
        panel.dataset.dictationReady = '1';

        const find = name => panel.querySelector(`[data-dictation-${name}]`);
        const start = find('start');
        const stop = find('stop');
        const discard = find('discard');
        const send = find('send');
        const apply = find('apply');
        const consent = find('consent');
        const audio = find('audio');
        const transcript = find('text');
        const transcriptCounter = find('char-count');
        const manualFallback = find('manual-fallback');
        const status = find('status');
        const clock = find('time');
        const review = find('review');
        const sendControls = find('send-controls');
        const preview = find('preview');
        const workspace = find('workspace');
        const helpBtn = find('help-btn');
        const helpPopover = find('help-popover');

        const parsedMaxSec = parseInt(panel.dataset.maxSeconds || '120', 10);
        const maxSeconds = Number.isFinite(parsedMaxSec) ? Math.min(180, Math.max(30, parsedMaxSec)) : 120;
        const parsedMaxChars = parseInt(panel.dataset.maxChars || narrative.getAttribute('maxlength') || '15000', 10);
        const maxChars = Number.isFinite(parsedMaxChars) ? Math.min(15000, Math.max(1000, parsedMaxChars)) : 15000;
        const maxCaptureBytes = 4 * 1024 * 1024;
        const maxWavBytes = 1792 * 1024;

        transcript.maxLength = maxChars;
        narrative.maxLength = maxChars;

        const isTl = () => (typeof window.getAppLanguage === 'function'
            ? window.getAppLanguage() === 'tl'
            : document.documentElement.getAttribute('data-agap-lang') === 'tl');
        const txt = (tl, en) => (isTl() ? tl : en);

        function formatCountdown(seconds) {
            const safe = Math.max(0, Math.ceil(seconds));
            const mins = Math.floor(safe / 60);
            const secs = safe % 60;
            const mm = String(mins).padStart(2, '0');
            const ss = String(secs).padStart(2, '0');
            return `${mm}:${ss} ${txt('natitira', 'remaining')}`;
        }

        function attachCharCounter(textareaEl, existingCounterEl) {
            if (!textareaEl) return () => {};
            let counterEl = existingCounterEl;
            if (!counterEl) {
                counterEl = textareaEl.parentElement?.querySelector(`[data-char-counter-for="${textareaEl.id}"]`);
            }
            if (!counterEl) {
                counterEl = document.createElement('div');
                counterEl.className = 'agap-char-counter';
                if (textareaEl.id) counterEl.setAttribute('data-char-counter-for', textareaEl.id);
                counterEl.setAttribute('aria-live', 'polite');
                textareaEl.insertAdjacentElement('afterend', counterEl);
            }

            const update = () => {
                if (textareaEl.value.length > maxChars) {
                    textareaEl.value = textareaEl.value.slice(0, maxChars);
                }
                const len = textareaEl.value.length;
                const remaining = Math.max(0, maxChars - len);
                counterEl.textContent = txt(
                    `${len.toLocaleString()} / ${maxChars.toLocaleString()} karakter (${remaining.toLocaleString()} natitira)`,
                    `${len.toLocaleString()} / ${maxChars.toLocaleString()} characters (${remaining.toLocaleString()} remaining)`
                );
                counterEl.classList.toggle('is-warning', len >= Math.floor(maxChars * 0.9) && len < maxChars);
                counterEl.classList.toggle('is-limit', len >= maxChars);
            };

            textareaEl.addEventListener('input', update);
            textareaEl.addEventListener('change', update);
            update();
            return update;
        }

        const updateTranscriptCounter = attachCharCounter(transcript, transcriptCounter);
        const updateNarrativeCounter = attachCharCounter(narrative, null);

        let state = 'idle';
        let capture = null;
        let recording = null;
        let recordingDurationSec = 0;
        let audioUrl = null;
        let request = null;

        function show(next, message = '', tone = 'info', showFallback = false) {
            state = next;
            status.textContent = message;
            status.style.color = tone === 'warning' ? '#b45309' : (tone === 'error' ? '#b91c1c' : '');
            status.style.fontWeight = tone === 'warning' || tone === 'error' ? '600' : '';
            if (workspace) {
                workspace.hidden = next === 'idle' && !message && !recording;
            }
            start.classList.toggle('is-recording', next === 'recording');
            start.classList.toggle('is-processing', next === 'requesting' || next === 'stopping' || next === 'uploading');
            start.disabled = next !== 'idle' && next !== 'recording';
            start.setAttribute('aria-pressed', next === 'recording' ? 'true' : 'false');
            stop.hidden = next !== 'recording';
            clock.hidden = next !== 'recording';
            if (next !== 'recording') {
                clock.classList.remove('is-warning');
            }
            discard.hidden = next === 'idle';
            if (manualFallback) {
                manualFallback.hidden = !(showFallback || tone === 'error' || tone === 'warning');
            }
            review.hidden = !recording;
            sendControls.hidden = next === 'transcript';
            send.disabled = next === 'uploading';
            consent.disabled = next === 'uploading';
            preview.hidden = next !== 'transcript';
        }

        if (helpBtn && helpPopover) {
            let helpPinned = false;
            const positionHelpPopover = () => {
                if (helpPopover.hidden) return;
                const rect = helpBtn.getBoundingClientRect();
                const popRect = helpPopover.getBoundingClientRect();
                const margin = 12;
                let left = rect.left;
                if (left + popRect.width > window.innerWidth - margin) {
                    left = Math.max(margin, window.innerWidth - popRect.width - margin);
                }
                let top = rect.bottom + 8;
                if (top + popRect.height > window.innerHeight - margin && rect.top - popRect.height - 8 >= margin) {
                    top = rect.top - popRect.height - 8;
                }
                helpPopover.style.left = `${Math.round(left)}px`;
                helpPopover.style.top = `${Math.round(top)}px`;
            };
            const openHelp = (pinned = false) => {
                if (pinned) helpPinned = true;
                helpPopover.hidden = false;
                helpBtn.setAttribute('aria-expanded', 'true');
                positionHelpPopover();
            };
            const closeHelp = () => {
                helpPinned = false;
                helpPopover.hidden = true;
                helpBtn.setAttribute('aria-expanded', 'false');
            };
            helpBtn.addEventListener('click', (event) => {
                event.stopPropagation();
                if (!helpPopover.hidden && helpPinned) {
                    closeHelp();
                } else {
                    openHelp(true);
                }
            });
            helpBtn.addEventListener('mouseenter', () => openHelp(false));
            helpBtn.addEventListener('focus', () => openHelp(false));
            helpBtn.addEventListener('mouseleave', () => {
                if (!helpPinned) closeHelp();
            });
            helpBtn.addEventListener('blur', () => {
                if (!helpPinned) closeHelp();
            });
            document.addEventListener('click', (event) => {
                if (helpPopover.hidden) return;
                if (!helpBtn.contains(event.target) && !helpPopover.contains(event.target)) {
                    closeHelp();
                }
            });
            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape' && !helpPopover.hidden) {
                    closeHelp();
                    helpBtn.focus();
                }
            });
            window.addEventListener('scroll', positionHelpPopover, true);
            window.addEventListener('resize', positionHelpPopover);
        }

        if (manualFallback) {
            manualFallback.addEventListener('click', () => {
                reset('');
                narrative.focus();
            });
        }

        function stopTracks(stream) {
            stream?.getTracks().forEach(track => track.stop());
        }

        function encodeMonoWav(audioBuffer, targetRate) {
            const sourceRate = audioBuffer.sampleRate || 48000;
            const rate = Math.min(targetRate, sourceRate);
            const channels = audioBuffer.numberOfChannels || 1;
            const totalFrames = audioBuffer.length || 0;
            const ratio = sourceRate / rate;
            const outLength = Math.max(1, Math.floor(totalFrames / ratio));
            const pcm = new Int16Array(outLength);

            for (let i = 0; i < outLength; i++) {
                const srcIndex = Math.min(totalFrames - 1, Math.floor(i * ratio));
                let sum = 0;
                for (let ch = 0; ch < channels; ch++) {
                    sum += audioBuffer.getChannelData(ch)[srcIndex] || 0;
                }
                const sample = Math.max(-1, Math.min(1, sum / channels));
                pcm[i] = sample < 0 ? Math.round(sample * 0x8000) : Math.round(sample * 0x7fff);
            }

            const buffer = new ArrayBuffer(44 + pcm.byteLength);
            const view = new DataView(buffer);
            const writeStr = (offset, str) => {
                for (let i = 0; i < str.length; i++) view.setUint8(offset + i, str.charCodeAt(i));
            };
            writeStr(0, 'RIFF');
            view.setUint32(4, 36 + pcm.byteLength, true);
            writeStr(8, 'WAVE');
            writeStr(12, 'fmt ');
            view.setUint32(16, 16, true);
            view.setUint16(20, 1, true);
            view.setUint16(22, 1, true);
            view.setUint32(24, rate, true);
            view.setUint32(28, rate * 2, true);
            view.setUint16(32, 2, true);
            view.setUint16(34, 16, true);
            writeStr(36, 'data');
            view.setUint32(40, pcm.byteLength, true);
            new Uint8Array(buffer, 44).set(new Uint8Array(pcm.buffer));
            return new Blob([buffer], { type: 'audio/wav' });
        }

        async function toCleanWavBlob(blob, fallbackDurationSec) {
            const AudioCtx = window.AudioContext || window.webkitAudioContext;
            if (!AudioCtx || !blob || !blob.size) {
                return { blob, durationSec: fallbackDurationSec };
            }
            const ctx = new AudioCtx();
            try {
                const raw = await blob.arrayBuffer();
                const decoded = await ctx.decodeAudioData(raw);
                if (!decoded || !decoded.length || decoded.duration <= 0.05) {
                    return { blob, durationSec: fallbackDurationSec };
                }
                const durationSec = Math.round(decoded.duration * 100) / 100;
                const targetRate = decoded.duration > 48 ? 8000 : (decoded.duration > 32 ? 12000 : 16000);
                const wavBlob = encodeMonoWav(decoded, targetRate);
                if (wavBlob.size <= maxWavBytes) {
                    return { blob: wavBlob, durationSec };
                }
                const lowRateWav = encodeMonoWav(decoded, 8000);
                if (lowRateWav.size <= maxWavBytes) {
                    return { blob: lowRateWav, durationSec };
                }
                // Keep compressed Opus/WebM/MP4 if WAV exceeds upload budget for longer 2-3m clips
                return { blob, durationSec };
            } catch (_) {
                return { blob, durationSec: fallbackDurationSec };
            } finally {
                ctx.close().catch(() => {});
            }
        }

        function clearCapture() {
            const previous = capture;
            capture = null;
            if (!previous) return;

            clearInterval(previous.timer);
            if (previous.recorder && previous.recorder.state !== 'inactive') {
                previous.recorder.stop();
            }
            stopTracks(previous.stream);
        }

        function reset(message = '', tone = 'info', showFallback = false) {
            clearCapture();
            request?.abort();
            request = null;
            recording = null;
            recordingDurationSec = 0;
            audio.pause();
            audio.removeAttribute('src');
            audio.load();
            if (audioUrl) URL.revokeObjectURL(audioUrl);
            audioUrl = null;
            consent.checked = false;
            transcript.value = '';
            updateTranscriptCounter();
            show('idle', message, tone, showFallback);
        }

        function stopRecording(message = txt('Huminto ang pagrekord. Pakinggan muna bago ipadala.', 'Recording stopped. Listen before sending it.')) {
            if (state !== 'recording' || !capture) return;
            capture.stopMessage = message;
            capture.elapsedSec = Math.min(maxSeconds, Math.max(0, (Date.now() - (capture.startedAt || Date.now())) / 1000));
            show('stopping', txt('Inihahanda ang iyong rekord…', 'Preparing your recording…'));
            clearInterval(capture.timer);
            if (capture.recorder.state !== 'inactive') capture.recorder.stop();
            stopTracks(capture.stream);
        }

        panel.hidden = false;
        if (!window.isSecureContext || !navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            show('idle', txt('Kailangan ng sinusuportahang browser sa HTTPS o localhost para sa pagrekord ng mikropono. Maaari mong i-type ang salaysay sa itaas.', 'Microphone recording requires a supported browser on HTTPS or localhost. You can type the narrative above.'), 'warning', true);
            start.hidden = true;
            return;
        }

        start.addEventListener('click', async () => {
            if (state === 'recording') {
                stopRecording();
                return;
            }
            if (state !== 'idle') return;
            const current = { chunks: [], bytes: 0, startedAt: Date.now(), elapsedSec: 0 };
            capture = current;
            show('requesting', txt('Payagan ang access sa mikropono upang simulan ang pagrekord.', 'Allow microphone access to start recording.'));
            discard.focus();

            try {
                const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
                if (capture !== current) {
                    stopTracks(stream);
                    return;
                }
                current.stream = stream;
                const mime = ['audio/webm;codecs=opus', 'audio/ogg;codecs=opus', 'audio/mp4']
                    .find(type => MediaRecorder.isTypeSupported(type));
                const options = { audioBitsPerSecond: 64000 };
                if (mime) options.mimeType = mime;
                const recorder = new MediaRecorder(stream, options);
                current.recorder = recorder;

                recorder.addEventListener('dataavailable', event => {
                    if (capture !== current || !event.data.size) return;
                    current.bytes += event.data.size;
                    if (current.bytes > maxCaptureBytes) {
                        reset(txt(
                            'Masyadong malaki ang audio file. Magrekord ng mas maikling clip o i-type na lang ang salaysay.',
                            'The audio recording exceeded the size limit. Try a shorter clip or type your complaint manually.'
                        ), 'warning', true);
                        start.focus();
                        return;
                    }
                    current.chunks.push(event.data);
                });
                recorder.addEventListener('error', () => {
                    if (capture === current) {
                        reset(txt(
                            'Huminto ang pagrekord dahil hindi magamit ang mikropono. Maaari mong i-type ang salaysay sa itaas.',
                            'Recording stopped because the microphone became unavailable. You can type your complaint manually above.'
                        ), 'error', true);
                        start.focus();
                    }
                });
                recorder.addEventListener('stop', async () => {
                    if (capture !== current) return;
                    const fallbackDuration = current.elapsedSec || Math.min(maxSeconds, Math.max(0, (Date.now() - current.startedAt) / 1000));
                    clearCapture();
                    if (!current.chunks.length) {
                        reset(txt(
                            'Walang narekord na audio. Subukang magsalita nang mas malapit sa mikropono o i-type ang salaysay.',
                            'No audio was recorded. Try speaking closer to the microphone or type your complaint manually.'
                        ), 'warning', true);
                        start.focus();
                        return;
                    }
                    const rawBlob = new Blob(current.chunks, { type: recorder.mimeType || current.chunks[0].type });
                    const converted = await toCleanWavBlob(rawBlob, fallbackDuration);
                    if (state === 'idle') return;
                    recording = converted.blob;
                    recordingDurationSec = Math.round((converted.durationSec || fallbackDuration) * 100) / 100;
                    audioUrl = URL.createObjectURL(recording);
                    audio.src = audioUrl;
                    show('review', current.stopMessage || txt('Huminto ang pagrekord. Pakinggan muna bago ipadala.', 'Recording stopped. Listen before sending it.'));
                    if (panel.open) consent.focus();
                });

                recorder.start();
                current.startedAt = Date.now();
                clock.textContent = formatCountdown(maxSeconds);
                clock.classList.remove('is-warning');
                current.timer = setInterval(() => {
                    const elapsed = Math.floor((Date.now() - current.startedAt) / 1000);
                    const remaining = Math.max(0, maxSeconds - elapsed);
                    clock.textContent = formatCountdown(remaining);
                    clock.classList.toggle('is-warning', remaining <= 15);
                    if (elapsed >= maxSeconds) {
                        stopRecording(txt(
                            `Naabot na ang ${maxSeconds}-segundong limitasyon. Pakinggan muna bago ipadala.`,
                            `The ${maxSeconds}-second recording limit was reached. Listen before sending the recording.`
                        ));
                    }
                }, 250);
                show('recording', txt('Nagre-rekord…', 'Recording…'));
                stop.focus();
            } catch (error) {
                if (capture !== current) return;
                const message = error.name === 'NotAllowedError'
                    ? txt('Tinanggihan ang access sa mikropono. Payagan ito sa iyong browser o i-type ang salaysay sa itaas.', 'Microphone access was denied. Allow it in your browser or type your complaint manually above.')
                    : txt('Hindi masimulan ang mikropono. Tiyaking nakakonekta ito o i-type na lang ang salaysay.', 'Couldn’t start the microphone. Check that it’s connected or type your complaint manually.');
                reset(message, 'error', true);
                start.focus();
            }
        });

        stop.addEventListener('click', () => stopRecording());
        discard.addEventListener('click', () => {
            reset(txt('Binura ang rekord.', 'Recording discarded.'));
            start.focus();
        });

        send.addEventListener('click', async () => {
            if (state !== 'review' || !recording) return;
            if (!consent.checked) {
                status.textContent = txt('Kumpirmahin na sumasang-ayon kang ipadala ang rekord na ito sa Google Gemini.', 'Confirm that you agree to send this recording to Google Gemini.');
                consent.focus();
                return;
            }

            const body = new FormData();
            const mime = (recording.type || '').split(';', 1)[0].toLowerCase();
            const extension = {
                'audio/wav': 'wav',
                'audio/x-wav': 'wav',
                'audio/mp4': 'm4a',
                'video/mp4': 'm4a',
                'audio/ogg': 'ogg',
                'application/ogg': 'ogg',
                'audio/webm': 'webm',
                'video/webm': 'webm',
                'audio/x-matroska': 'webm',
                'video/x-matroska': 'webm',
            }[mime] || 'webm';
            body.append('audio', recording, `narrative.${extension}`);
            body.append('external_ai_consent', '1');
            body.append('audio_duration_sec', String(recordingDurationSec || 0));

            const controller = new AbortController();
            request = controller;
            show('uploading', txt('Tina-transcribe ng Gemini ang iyong rekord…', 'Gemini is transcribing your recording…'));

            try {
                const response = await fetch('../../../backend/api/ai/transcribe-audio.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-Token': window.agapCsrfToken || document.querySelector('meta[name="agap-csrf-token"]')?.content || '',
                    },
                    body,
                    signal: controller.signal,
                });
                const rawBody = await response.text();
                let result = null;
                try {
                    result = rawBody ? JSON.parse(rawBody) : null;
                } catch (_) {
                    result = null;
                }
                if (request !== controller) return;
                if (!result || typeof result !== 'object') {
                    console.error('Transcription non-JSON response', response.status, rawBody.slice(0, 300));
                    throw new Error(txt(
                        `Nabigo ang transkripsyon (HTTP ${response.status}). Pakisubukan muli o i-type ang salaysay sa itaas.`,
                        `Transcription failed (HTTP ${response.status}). Please try again or type your complaint manually above.`
                    ));
                }
                if (!response.ok || !result.success || typeof result.text !== 'string' || !result.text.trim()) {
                    const warnCodes = new Set(['UNSUPPORTED_LANGUAGE', 'UNINTELLIGIBLE_SPEECH', 'AUDIO_TOO_LONG', 'AUDIO_TOO_LARGE', 'RATE_LIMIT_EXCEEDED']);
                    const isWarn = warnCodes.has(result.code);
                    let friendlyMsg = result.message || txt(
                        `Hindi ma-transcribe ang rekord na ito (HTTP ${response.status}). Pakisubukan muli o i-type ang salaysay.`,
                        `Unable to transcribe this recording (HTTP ${response.status}). Please try again or type your complaint manually.`
                    );
                    if (result.code === 'AUDIO_TOO_LONG') {
                        friendlyMsg = txt(
                            `Masyadong mahaba ang audio clip (limitasyon: ${maxSeconds}s). Magrekord ng mas maikling clip o i-type ang salaysay.`,
                            result.message || `Audio clip is too long (limit: ${maxSeconds}s). Record a shorter clip or type your complaint manually.`
                        );
                    }
                    const err = new Error(friendlyMsg);
                    err.tone = isWarn ? 'warning' : 'error';
                    throw err;
                }

                let cleanText = result.text.trim();
                let hasNonLatin = false;
                try {
                    hasNonLatin = new RegExp('(?!\\p{Script=Latin})\\p{L}', 'u').test(cleanText);
                } catch (_) {
                    hasNonLatin = /[\u1100-\u11FF\u3040-\u30FF\u3130-\u318F\u3400-\u4DBF\u4E00-\u9FFF\uAC00-\uD7AF\u0400-\u04FF\u0600-\u06FF\u0E00-\u0E7F]/.test(cleanText);
                }
                if (hasNonLatin || /[\[\(<]\s*(?:no\s+(?:intelligible\s+)?speech|inaudible|unintelligible|illegible|indistinct|unclear|silence|silent|music|noise|background\s+noise|foreign(?:\s+language)?|non[- ]?(?:english|tagalog|filipino)|garbled)\s*[\]\)>]/i.test(cleanText)) {
                    const err = new Error(hasNonLatin
                        ? txt('Babala: Tagalog o English lang ang tinatanggap sa Speech-to-Text. Hindi isinama ang rekord; maaari mong i-type ang salaysay.', 'Warning: Only Tagalog or English speech is accepted. This recording was rejected; you can type your complaint manually.')
                        : txt('Babala: Hindi malinaw o hindi mabasa ang sinabi sa rekord. Magsalita nang malinaw sa Tagalog o English, o i-type ang salaysay.', 'Warning: Speech was unclear or illegible. Speak clearly in Tagalog or English, or type your complaint manually.'));
                    err.tone = 'warning';
                    throw err;
                }

                if (cleanText.length > maxChars) {
                    cleanText = cleanText.slice(0, maxChars);
                }
                transcript.value = cleanText;
                updateTranscriptCounter();
                const readyMsg = result.truncated
                    ? txt(`Handa na ang transcript (pinaikli sa ${maxChars.toLocaleString()} karakter na limitasyon).`, `Transcript ready (trimmed to the ${maxChars.toLocaleString()}-character limit).`)
                    : txt('Handa na ang transcript para suriin.', 'Transcript ready for review.');
                show('transcript', readyMsg, result.truncated ? 'warning' : 'info');
                if (panel.open) transcript.focus();
            } catch (error) {
                if (request !== controller) return;
                const msg = error.message || txt(
                    'Hindi ma-transcribe ang rekord na ito. Subukan muli o i-type na lang ang salaysay sa itaas.',
                    'Unable to transcribe this recording. Please try again or type your complaint manually above.'
                );
                const tone = error.tone === 'warning' ? 'warning' : 'error';
                show('review', msg, tone, true);
                if (tone === 'warning') window.agapNotify?.(msg, 'warning', 'Speech-to-Text');
                if (panel.open) send.focus();
            } finally {
                if (request === controller) request = null;
            }
        });

        apply.addEventListener('click', () => {
            if (state !== 'transcript') return;
            const text = transcript.value.trim();
            if (!text) {
                status.textContent = txt('Ilagay o ibalik ang transcript bago ito idagdag.', 'Enter or restore the transcript before adding it.');
                transcript.focus();
                return;
            }
            const existing = narrative.value.trimEnd();
            const updated = existing ? `${existing}\n\n${text}` : text;
            if (updated.length > maxChars) {
                status.textContent = txt(
                    `Paikliin ang transcript upang magkasya ang salaysay sa ${maxChars.toLocaleString()} karakter.`,
                    `Shorten the transcript so the narrative fits within ${maxChars.toLocaleString()} characters.`
                );
                status.style.color = '#b45309';
                status.style.fontWeight = '600';
                transcript.focus();
                return;
            }

            narrative.value = updated;
            updateNarrativeCounter();
            narrative.dispatchEvent(new Event('input', { bubbles: true }));
            narrative.dispatchEvent(new Event('change', { bubbles: true }));
            reset(txt('Naidagdag ang transcript sa salaysay.', 'Transcript added to the narrative.'));
            narrative.focus();
        });

        window.addEventListener('pagehide', () => reset());
    }

    document.querySelectorAll('[data-narrative-dictation]').forEach(initDictationPanel);
})();
