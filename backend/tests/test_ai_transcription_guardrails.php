<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/AiTranscriptionUsageService.php';
require_once __DIR__ . '/../services/AiRequestRateLimit.php';
require_once __DIR__ . '/../controllers/AiServiceController.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$passed = 0;
$check = static function (bool $condition, string $message) use (&$passed): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$message}\n";
};

$buildWav = static function (float $durationSec, int $sampleRate = 8000): string {
    $byteRate = $sampleRate * 2;
    $dataSize = (int) round($durationSec * $byteRate);
    // Pad to even size for RIFF
    if ($dataSize % 2 !== 0) {
        $dataSize++;
    }
    $header = 'RIFF'
        . pack('V', 36 + $dataSize)
        . 'WAVE'
        . 'fmt '
        . pack('VvvVVvv', 16, 1, 1, $sampleRate, $byteRate, 2, 16)
        . 'data'
        . pack('V', $dataSize);
    return $header . str_repeat("\0", $dataSize);
};

// 1. WAV duration inspection
$wav25 = $buildWav(2.5, 8000);
$detectedDur = AiTranscriptionUsageService::inspectWavDurationSec($wav25);
$check($detectedDur !== null && abs($detectedDur - 2.5) < 0.05, 'inspectWavDurationSec detects 2.5s WAV duration accurately');
$check(AiTranscriptionUsageService::inspectWavDurationSec('not-a-wav') === null, 'inspectWavDurationSec returns null for non-WAV payloads');

// 2. Token estimation per minute of speech
$est = AiTranscriptionUsageService::estimateTokens(60.0, 1920, null);
$check($est['estimated_audio_tokens'] === 1920, 'estimateTokens calculates 1920 tokens for 60s at 1920 TPM');
$check($est['effective_tokens_per_min'] === 1920, 'estimateTokens falls back to configured TPM when promptTokens is null');

$estActual = AiTranscriptionUsageService::estimateTokens(30.0, 1920, 1050);
$check($estActual['effective_tokens_per_min'] === 2100, 'estimateTokens computes effective TPM from actual promptTokens');

// 3. Structured file logging
$tmpLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'agap_transcribe_test_' . uniqid('', true) . '.log';
AiTranscriptionUsageService::logRequest([
    'user_id' => 42,
    'role_name' => 'Resident',
    'audio_duration_sec' => 45.5,
    'audio_bytes' => 12345,
    'mime_type' => 'audio/wav',
    'estimated_tokens_per_min' => 1920,
    'estimated_audio_tokens' => 1456,
    'prompt_tokens' => 1500,
    'completion_tokens' => 120,
    'total_tokens' => 1620,
    'transcript_char_count' => 310,
    'status' => 'success',
    'model_used' => 'gemini-3.5-transcribe',
    'latency_ms' => 420,
], null, $tmpLog);

$logLines = file($tmpLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
$check(is_array($logLines) && count($logLines) === 1, 'logRequest writes structured JSON line to log file');
$decodedLog = json_decode($logLines[0], true);
$check(
    is_array($decodedLog)
    && (float) $decodedLog['audio_duration_sec'] === 45.5
    && (int) $decodedLog['estimated_tokens_per_min'] === 1920
    && (int) $decodedLog['transcript_char_count'] === 310
    && (int) $decodedLog['total_tokens'] === 1620
    && $decodedLog['status'] === 'success',
    'logRequest records duration, tokens/min, token counts, and character count'
);

// 4. Controller guardrails with mocked GeminiService
class MockGeminiService extends GeminiService
{
    public array $responses = [];

    public function __construct()
    {
        parent::__construct('gemini-3.5-transcribe', 'test-dummy-key');
    }

    public function generate($contents, array $generationConfig = [], ?string $modelOverride = null, array $requestOptions = []): array
    {
        if (empty($this->responses)) {
            return ['success' => false, 'message' => 'No mock response queued', 'http_status' => 500];
        }
        return array_shift($this->responses);
    }
}

$mockGemini = new MockGeminiService();
$controller = new AiServiceController('gemini-3.5-transcribe', $mockGemini);

// 4a. Reject audio exceeding max_duration_sec
$longWavBase64 = base64_encode($buildWav(65.0, 8000));
$tooLongResult = $controller->transcribeAudio($longWavBase64, 'audio/wav', [
    'max_duration_sec' => 60,
    'max_chars' => 500,
    'allow_without_curl' => true,
    'log_file_path' => $tmpLog,
]);
$check(
    empty($tooLongResult['success']) && ($tooLongResult['code'] ?? '') === 'AUDIO_TOO_LONG',
    'transcribeAudio rejects audio exceeding max_duration_sec with AUDIO_TOO_LONG'
);

// 4a.1 Require duration metadata for browser formats that cannot be inspected natively.
$missingDurationResult = $controller->transcribeAudio(base64_encode('webm-test-audio'), 'audio/webm', [
    'max_duration_sec' => 60,
    'allow_without_curl' => true,
    'log_file_path' => $tmpLog,
]);
$check(
    empty($missingDurationResult['success']) && ($missingDurationResult['code'] ?? '') === 'AUDIO_DURATION_REQUIRED',
    'transcribeAudio rejects non-WAV audio when duration metadata is missing'
);

// 4b. Enforce strict max_chars truncation + return usage metrics
$longTranscript = str_repeat('Nagsimula ang pagtatalo sa harap ng tindahan kahapon ng hapon. ', 5); // > 300 chars
$mockGemini->responses = [
    [
        'success' => true,
        'model_used' => 'gemini-3.5-transcribe',
        'latency_ms' => 350,
        'data' => [
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => $longTranscript]]],
            ]],
            'usageMetadata' => [
                'promptTokenCount' => 640,
                'candidatesTokenCount' => 80,
                'totalTokenCount' => 720,
            ],
        ],
    ],
    [
        'success' => true,
        'model_used' => 'gemini-3.5-flash-lite',
        'data' => [
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => '{"status":"ok","language":"Tagalog"}']]],
            ]],
        ],
    ],
];

$shortWavBase64 = base64_encode($buildWav(20.0, 8000));
$okResult = $controller->transcribeAudio($shortWavBase64, 'audio/wav', [
    'max_duration_sec' => 120,
    'max_chars' => 100,
    'tokens_per_minute' => 1920,
    'allow_without_curl' => true,
    'log_file_path' => $tmpLog,
]);
$check(
    !empty($okResult['success'])
    && !empty($okResult['truncated'])
    && mb_strlen((string) $okResult['text'], 'UTF-8') <= 100
    && (int) ($okResult['usage']['char_count'] ?? 0) <= 100
    && (float) ($okResult['usage']['audio_duration_sec'] ?? 0) === 20.0
    && (int) ($okResult['usage']['prompt_tokens'] ?? 0) === 640
    && (int) ($okResult['usage']['total_tokens'] ?? 0) === 720,
    'transcribeAudio enforces strict max_chars cap and returns usage metrics'
);

// 4c. Reject unintelligible speech gracefully
$mockGemini->responses = [
    [
        'success' => true,
        'model_used' => 'gemini-3.5-transcribe',
        'latency_ms' => 200,
        'data' => [
            'candidates' => [[
                'finishReason' => 'STOP',
                'content' => ['parts' => [['text' => '[no intelligible speech]']]],
            ]],
        ],
    ],
];
$unclearResult = $controller->transcribeAudio($shortWavBase64, 'audio/wav', [
    'max_duration_sec' => 120,
    'allow_without_curl' => true,
    'log_file_path' => $tmpLog,
]);
$check(
    empty($unclearResult['success']) && ($unclearResult['code'] ?? '') === 'UNINTELLIGIBLE_SPEECH',
    'transcribeAudio rejects unintelligible speech with UNINTELLIGIBLE_SPEECH'
);

// 5. Rate limit enforcement
$_SESSION = [];
$check(AiRequestRateLimit::consume(2, 60) === true, 'AiRequestRateLimit allows first request');
$check(AiRequestRateLimit::consume(2, 60) === true, 'AiRequestRateLimit allows second request');
$check(AiRequestRateLimit::consume(2, 60) === false, 'AiRequestRateLimit blocks request exceeding cap');

@unlink($tmpLog);

echo "AI transcription guardrails: {$passed} checks passed.\n";
