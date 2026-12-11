<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Api.php';
require_once __DIR__.'/../src/AudioChunks.php';

$checks = 0;
function assertChunk(bool $condition, string $message): void {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAILED: '.$message); }
    $checks++; echo "PASS: $message\n";
}

assertChunk(count(Recap\audioChunkPlan(120)) === 1, 'two-minute file has one chunk');
assertChunk(count(Recap\audioChunkPlan(125)) === 1, 'tiny final tail merged instead of another minimum-billed request');
assertChunk(count(Recap\audioChunkPlan(240)) === 2, 'four-minute file avoids a four-second extra request');
$plan = Recap\audioChunkPlan(250);
assertChunk(count($plan) === 3 && $plan[1]['start'] === 118.0 && $plan[2]['start'] === 236.0, 'two-second overlap and absolute positions preserved');
assertChunk(count(Recap\audioChunkPlan(4)) === 1, 'very short audio still kept, never silently dropped');

$runtimeRoot = PHP_OS_FAMILY === 'Windows' ? 'D:/Mobile/recap-test-runtime' : sys_get_temp_dir();
if (!is_dir($runtimeRoot)) { mkdir($runtimeRoot, 0700, true); }
$root = $runtimeRoot.'/chunks-'.bin2hex(random_bytes(8)); mkdir($root, 0700);
$cacheDir = $root.'/cache'; $workDir = $root.'/work';
putenv('RECAP_CACHE_DIR='.$cacheDir); putenv('RECAP_AUDIO_DIR='.$workDir);
putenv('RECAP_ACCESS_TOKEN=isolated-chunk-test-token');
$audio = $root.'/synthetic.wav'; $silent = $root.'/silent.wav'; $invalid = $root.'/invalid.bin';
$m4a = $root.'/encoded.m4a'; $webm = $root.'/encoded.webm';
try {
    Recap\writeWav($audio, str_repeat(pack('v', 1024), 16000 * 250));
    $calls = 0;
    $first = function (string $route, array $payload, bool $multipart) use (&$calls): array {
        $calls++;
        if ($calls === 2) { throw new Recap\HttpError(429, 'Simulated limit; do not automatically retry.'); }
        assertChunk($route === 'audio/transcriptions' && $multipart && $payload['response_format'] === 'verbose_json', 'Whisper request uses timestamped transcription, no per-chunk summary');
        assertChunk($payload['timestamp_granularities[]'] === 'word', 'word timestamps encoded as a multipart scalar field');
        $wav = file_get_contents($payload['file']->getFilename());
        assertChunk(substr($wav, 0, 4) === 'RIFF' && unpack('V', substr($wav, 24, 4))[1] === 16000 && strlen($wav) < 4200000, 'actual decoded 16kHz mono WAV chunk, not sliced compressed bytes');
        return ['words' => [
            ['word' => 'Please start.', 'start' => .2, 'end' => .8],
            ['word' => 'send', 'start' => 118.4, 'end' => 118.8],
            ['word' => 'report', 'start' => 119.4, 'end' => 119.8],
        ]];
    };
    try { Recap\transcribeChunks($audio, $first); throw new RuntimeException('expected limit'); }
    catch (Recap\HttpError $error) { assertChunk($error->status === 429 && $calls === 2, 'rate limit pauses immediately without an automatic retry'); }
    assertChunk(count(glob($workDir.'/*') ?: []) === 0, 'decoded audio and temporary chunks removed after failure');
    $retryCalls = 0;
    $retry = function () use (&$retryCalls): array {
        $retryCalls++;
        return $retryCalls === 1 ? ['words' => [
            ['word' => 'send', 'start' => .4, 'end' => .8],
            ['word' => 'report', 'start' => 1.4, 'end' => 1.8],
            ['word' => 'now', 'start' => 118.4, 'end' => 118.8],
        ]] : ['words' => [
            ['word' => 'now', 'start' => .4, 'end' => .8],
            ['word' => 'Thanks', 'start' => 1.4, 'end' => 1.8],
        ]];
    };
    $result = Recap\transcribeChunks($audio, $retry);
    assertChunk($retryCalls === 2 && $result['audio_usage']['cached_chunks'] === 1, 'manual retry reuses the confirmed first chunk and resumes the rest');
    assertChunk($result['transcript'] === 'Please start. send report now Thanks', 'overlap words appear once with boundary speech retained');
    assertChunk(abs($result['segments'][1]['start'] - 118.4) < .001, 'chunk timestamps converted to continuous-track time');
    $cached = Recap\transcribeChunks($audio, function () { throw new RuntimeException('cache should avoid all calls'); });
    assertChunk($cached['audio_usage']['requests_this_attempt'] === 0 && $cached['audio_usage']['cached_chunks'] === 3, 'repeat successful request performs no new Groq transcription');
    putenv('RECAP_ACCESS_TOKEN=isolated-one-chunk-at-a-time-token');
    $stepCalls = 0;
    for ($step = 1; $step <= 3; $step++) {
        $one = Recap\transcribeChunks($audio, function () use (&$stepCalls): array {
            $stepCalls++; return ['words' => [['start' => 2, 'end' => 3, 'word' => 'Speech']]];
        }, 1);
        assertChunk($stepCalls === $step && $one['processed_chunks'] === $step && $one['complete'] === ($step === 3),
            'HTTP-style processing yields after one new chunk, step '.$step);
    }
    try { Recap\cleanSpeechResponse(['words' => 'bad']); throw new RuntimeException('expected invalid response'); }
    catch (Recap\HttpError $error) { assertChunk($error->status === 502, 'malformed provider timestamps rejected rather than silently cached as no speech'); }
    Recap\writeWav($silent, str_repeat("\0", 32000 * 240));
    $empty = Recap\transcribeChunks($silent, function () { throw new RuntimeException('digital silence must not be uploaded'); });
    assertChunk($empty['transcript'] === '' && $empty['audio_usage']['requests_this_attempt'] === 0, 'digital-zero chunks skip Groq, without claiming general voice detection');
    file_put_contents($invalid, 'this is not an audio file');
    try { Recap\transcribeChunks($invalid, function () { throw new RuntimeException('invalid audio must not be uploaded'); }); throw new RuntimeException('expected decode rejection'); }
    catch (Recap\HttpError $error) { assertChunk($error->status === 422, 'invalid media rejected before any Groq call'); }
    foreach ([[$m4a, 'aac'], [$webm, 'libopus']] as [$encodedPath, $codec]) {
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $encoder = proc_open([Recap\ffmpegBinary(), '-nostdin', '-v', 'error', '-y', '-i', $audio, '-t', '3', '-c:a', $codec, $encodedPath],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (proc_close($encoder) !== 0) { throw new RuntimeException('Could not encode synthetic test fixture'); }
        $decoded = Recap\transcribeChunks($encodedPath, fn () => ['words' => [['start' => .2, 'end' => .8, 'word' => 'Encoded audio.']]]);
        assertChunk($decoded['complete'] && $decoded['transcript'] === 'Encoded audio.', basename($encodedPath).' decoded and chunked successfully');
    }

    $summaries = 0;
    $summaryTransport = function () use (&$summaries): array {
        $summaries++;
        return ['choices' => [['message' => ['content' => json_encode(['title' => 'Test', 'overview' => 'A test overview.',
            'summary' => ['main_points' => ['A point'], 'decisions' => [], 'questions_or_risks' => []], 'todos' => []])]]],
            'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 50]];
    };
    $input = ['conversation' => 'Please send the report after the review.'];
    Recap\analyzeCached($input, $summaryTransport);
    $again = Recap\analyzeCached($input, $summaryTransport);
    assertChunk($summaries === 1 && $again['usage']['cached'] === true && $again['usage']['total_tokens'] === 150, 'identical final recap reused without another LLM request');
    assertChunk(count(glob($workDir.'/*') ?: []) === 0, 'no raw processing audio remains after success');
    echo "$checks chunk/economy checks passed. FFmpeg decoded real synthetic audio; Groq was mocked.\n";
} finally {
    // Only known generated fixtures in this unique test directory are removed.
    foreach ([$audio, $silent, $invalid, $m4a, $webm] as $path) { if (is_file($path)) { unlink($path); } }
    foreach (glob($cacheDir.'/*.json') ?: [] as $path) { if (preg_match('/^recap-[a-f0-9]{64}\.json$/', basename($path))) { unlink($path); } }
    if (is_dir($cacheDir)) { rmdir($cacheDir); }
    if (is_dir($workDir) && (glob($workDir.'/*') ?: []) === []) { rmdir($workDir); }
    if ((glob($root.'/*') ?: []) === []) { rmdir($root); }
}
