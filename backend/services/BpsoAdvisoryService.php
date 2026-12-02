<?php

declare(strict_types=1);

require_once __DIR__ . '/BpsoIntakeService.php';
require_once __DIR__ . '/GeminiService.php';
require_once __DIR__ . '/../models/Setting.php';

/**
 * Advisory-only analysis engine for BPSO Desk & Blotter Validation.
 * Combines narrative cues, Barangay Tumana residency/location signals,
 * submission completeness, and active/concurrent party disputes with
 * graceful local fallback whenever Gemini AI is offline or unavailable.
 */
final class BpsoAdvisoryService
{
    /**
     * @param array<string, mixed> $context
     * @return array{
     *   recommended_mode: string,
     *   recommended_headline: string,
     *   bullets: array<int, string>,
     *   suggested_notes: string,
     *   suggested_hold_action: string,
     *   suggested_hold_message: string,
     *   suggested_checks: array{identity: bool, details: bool, tumana: bool},
     *   source: string
     * }
     */
    public static function analyze(array $context, ?PDO $db = null): array
    {
        $narrative = trim((string) ($context['narrative'] ?? ''));
        $additional = trim((string) ($context['additional_details'] ?? ''));
        $combinedText = strtolower(trim($narrative . ' ' . $additional));
        $respondentName = trim((string) ($context['respondent_name'] ?? ''));
        $respondentAddr = trim((string) ($context['respondent_address'] ?? ''));
        $place = trim((string) ($context['place'] ?? ''));
        $incidentDt = trim((string) ($context['incident_datetime'] ?? ''));
        $tumanaHint = !empty($context['tumana_hint']);
        $isRegistered = !empty($context['has_resident_account']);
        $isAnonymous = !empty($context['is_anonymous']);
        $compVerified = !empty($context['complainant_verified']);
        $concurrentAlerts = is_array($context['concurrent_alerts'] ?? null) ? $context['concurrent_alerts'] : [];

        $bullets = [];
        $recommendedMode = 'complaint';
        $suggestedHoldAction = '';
        $suggestedHoldMessage = '';
        $suggestedNotes = '';

        // 1. Check severe incompleteness / gibberish / spam
        $alphaCount = preg_match_all('/[a-z]/i', $narrative);
        $wordCount = count(array_filter(preg_split('/\s+/u', $narrative) ?: []));
        $looksSpam = $narrative === ''
            || $alphaCount < 10
            || $wordCount < 3
            || preg_match('/^(asdf|qwer|test|testing|hello|wala|na|aaa+|xxx+)\b/i', $narrative) === 1;

        // 2. Check police / emergency keywords
        $isEmergency = preg_match('/\b(baril|gun|firearm|stabbing|saksak|murder|homicide|kill|patay|rape|kidnap|shabu|drugs|robbery with violence|holdap|carnapping|arson|sunog)\b/i', $combinedText) === 1;

        // 3. Check outside Barangay Tumana cues
        $addrLower = strtolower($respondentAddr . ' ' . $place);
        $explicitOutside = str_contains($addrLower, 'outside tumana')
            || str_contains($addrLower, 'non-resident')
            || preg_match('/\b(quezon city|antipolo|san mateo|pasig|makati|taguig|caloocan|manila|concepcion uno|concepcion dos|malanday|nangka|parang|fortune|marikina heights)\b/i', $addrLower) === 1;
        if ($explicitOutside && !$tumanaHint) {
            $tumanaHint = false;
        }

        // 4. Check respondent placeholder/unclear name
        $respLower = strtolower($respondentName);
        $respUnclear = $respondentName === ''
            || str_contains($respLower, 'not specified')
            || in_array($respLower, ['hello', 'test', 'unknown', 'n/a', 'na', 'none', 'anon', 'anonymous', 'wala'], true)
            || mb_strlen($respondentName) < 2;

        // 5. Check Grievance (non-KP community service/barangay concern) cues
        $hasGrievanceKeywords = preg_match('/\b(streetlight|street light|poste ng ilaw|busted lamp|drainage|canal|kanal|basura|garbage|stray dog|asong gala|pothole|lubak|barangay assistance|indigency|clearance|noise permit|curfew report|public facility)\b/i', $combinedText) === 1;
        $hasInterpersonalKpKeywords = preg_match('/\b(utang|debt|hiram|bayad|upa|rent|karaoke|videoke|ingay|noise|away|banta|threat|suntok|sampal|physical injur|paninirang|slander|defamation|trespass|boundary|bakod|fence|driveway|blocked|gate|contract|kontrata|estafa|damage|pinsala)\b/i', $combinedText) === 1;

        if ($looksSpam) {
            $recommendedMode = 'hold';
            $suggestedHoldAction = $wordCount <= 1 ? 'reject_unusable' : 'incomplete_story';
            $bullets[] = 'Narrative appears too brief or unclear to establish an actionable complaint statement.';
        } elseif ($isEmergency) {
            $recommendedMode = 'hold';
            $suggestedHoldAction = 'police_emergency';
            $bullets[] = 'Narrative indicates a potential police, criminal-emergency, or non-KP urgent matter requiring PNP/hotline coordination.';
        } elseif ($isAnonymous && $hasInterpersonalKpKeywords) {
            $recommendedMode = 'hold';
            $suggestedHoldAction = 'cannot_be_anonymous';
            $bullets[] = 'Katarungang Pambarangay complaints require an identified complainant; anonymous/withheld submissions cannot be docketed directly.';
        } elseif ($explicitOutside && !$tumanaHint) {
            $recommendedMode = 'hold';
            $suggestedHoldAction = 'outside_tumana';
            $bullets[] = 'Respondent or incident location cues indicate an address outside Barangay Tumana.';
        } elseif ($respUnclear) {
            $recommendedMode = 'hold';
            $suggestedHoldAction = 'unclear_respondent';
            $bullets[] = 'Respondent name or identifying details appear incomplete or placeholder-like ("' . ($respondentName !== '' ? $respondentName : 'blank') . '").';
        } elseif ($hasGrievanceKeywords && !$hasInterpersonalKpKeywords) {
            $recommendedMode = 'grievance';
            $bullets[] = 'Narrative points to a general barangay assistance/maintenance concern rather than an adversarial KP party dispute.';
            $suggestedNotes = 'Retained in BPSO Grievance Queue for barangay public safety / community assistance follow-up.';
        } else {
            $recommendedMode = 'complaint';
            $bullets[] = 'Dispute narrative and party roles align with Katarungang Pambarangay intake requirements for Barangay Tumana.';
            $suggestedNotes = 'Complainant profile, incident particulars, and Barangay Tumana venue verified for LISO screening.';
        }

        // Completeness / residency bullet
        $addrDisplay = $respondentAddr !== '' && $respondentAddr !== 'No address provided' ? $respondentAddr : ($place !== '' ? $place : 'location details');
        if ($tumanaHint) {
            $bullets[] = 'Respondent residency/location (' . $addrDisplay . ') matches Barangay Tumana cues' . ($incidentDt !== '' ? ' and incident date/time is complete.' : '.');
        } else {
            $bullets[] = 'Verify respondent Barangay Tumana residency before forwarding (' . $addrDisplay . ').';
        }

        // Concurrent active cases bullet
        if ($concurrentAlerts) {
            $first = $concurrentAlerts[0];
            $roleLabel = ucfirst(strtolower((string) ($first['current_role'] ?? 'Party')));
            $caseNum = (string) ($first['concurrent_display_number'] ?? ('#' . ($first['concurrent_complaint_id'] ?? '')));
            $extraCount = count($concurrentAlerts) - 1;
            $suffix = $extraCount > 0 ? " (+{$extraCount} more active record" . ($extraCount > 1 ? 's' : '') . ')' : '';
            $bullets[] = "Note: {$roleLabel} is already active in Case {$caseNum}{$suffix} — link or flag for LISO review.";
        }

        if ($recommendedMode === 'hold' && $suggestedHoldAction !== '') {
            $meta = BpsoIntakeService::HOLD_RETURN_ACTIONS[$suggestedHoldAction] ?? null;
            if ($meta) {
                $suggestedHoldMessage = $meta['default_message'];
            }
        }

        $headline = match ($recommendedMode) {
            'grievance' => 'Recommended: Retain as Grievance (BPSO)',
            'hold' => 'Recommended: Hold / Return Submission',
            default => 'Recommended: Forward as Complaint (KP / LISO)',
        };

        $result = [
            'recommended_mode' => $recommendedMode,
            'recommended_headline' => $headline,
            'bullets' => array_slice($bullets, 0, 4),
            'suggested_notes' => $suggestedNotes,
            'suggested_hold_action' => $suggestedHoldAction,
            'suggested_hold_message' => $suggestedHoldMessage,
            'suggested_checks' => [
                'identity' => $isRegistered && ($compVerified || !$isAnonymous),
                'details' => !$looksSpam && !$respUnclear && $place !== 'Not provided',
                'tumana' => $tumanaHint && !$explicitOutside,
            ],
            'source' => 'local_advisory',
        ];

        // Optional non-blocking Gemini AI enrichment when API key is present & online;
        // strictly falls back to the deterministic result above if unavailable or invalid.
        if ($db !== null && Setting::getSetting('ai_narrative_refinement_enabled', '1', $db) === '1' && mb_strlen($narrative) >= 20) {
            $aiReason = self::tryGeminiReasoning($context, $result);
            if ($aiReason !== null) {
                $result['bullets'][0] = $aiReason;
                $result['source'] = 'gemini_advisory';
            }
        }

        return $result;
    }

    private static function tryGeminiReasoning(array $context, array $fallback): ?string
    {
        try {
            $gemini = new GeminiService();
            if (empty($gemini->getApiKey()) || !function_exists('curl_init')) {
                return null;
            }
            $prompt = sprintf(
                "You are an advisory assistant for Barangay Tumana BPSO Desk screening. In ONE concise plain sentence (max 28 words, no markdown), explain why this intake fits '%s'. Narrative: %s | Respondent: %s (%s) | Place: %s",
                $fallback['recommended_headline'],
                mb_substr((string) ($context['narrative'] ?? ''), 0, 400),
                (string) ($context['respondent_name'] ?? 'Unknown'),
                (string) ($context['respondent_address'] ?? 'Unknown'),
                (string) ($context['place'] ?? 'Unknown')
            );
            $res = $gemini->generate(
                ['parts' => [['text' => $prompt]]],
                ['temperature' => 0.1, 'maxOutputTokens' => 96]
            );
            if (!empty($res['success'])) {
                $txt = trim((string) ($res['data']['candidates'][0]['content']['parts'][0]['text'] ?? ''));
                $txt = trim(preg_replace('/\s+/', ' ', strip_tags($txt)) ?? '');
                if (mb_strlen($txt) >= 15 && mb_strlen($txt) <= 240) {
                    return $txt;
                }
            }
        } catch (Throwable) {
            // Fall back silently to local deterministic advisory
        }
        return null;
    }
}
