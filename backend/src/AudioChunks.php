<?php
declare(strict_types=1);
namespace Recap;

require_once __DIR__.'/ProcessingCache.php';

function ffmpegBinary(): string
{
    $override = getenv('FFMPEG_BINARY');
    $candidates = $override ? [$override] : ['D:/Mobile/ffmpeg/bin/ffmpeg.exe'];
    if (!$override) {
        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $entry) {
            $candidates[] = rtrim(trim($entry, '"'), '/\\').DIRECTORY_SEPARATOR.(PHP_OS_FAMILY === 'Windows' ? 'ffmpeg.exe' : 'ffmpeg');
        }
    }
    foreach ($candidates as $candidate) { if (is_file($candidate)) { return $candidate; } }
    throw new HttpError(503, 'FFmpeg is required for safe audio chunking. Set FFMPEG_BINARY to ffmpeg.exe and restart the backend.');
}

/** Two-second overlap; merge a tiny final tail to avoid an extra 10s minimum. */
function audioChunkPlan(float $duration): array
{
    $chunks = [];
    for ($start = 0.0; $start < $duration; $start += 118.0) {
        $remaining = $duration - $start;
        if ($remaining < 10 && $chunks !== []) {
            $last = count($chunks) - 1;
            $chunks[$last]['duration'] = $duration - $chunks[$last]['start'];
            break;
        }
        $chunks[] = ['start' => $start, 'duration' => min(120.0, $remaining)];
        if ($remaining <= 120) { break; }
    }
    return $chunks;
}

function decodeAudio(string $input, string $output): void
{
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $process = proc_open([ffmpegBinary(), '-nostdin', '-hide_banner', '-loglevel', 'error',
        '-protocol_whitelist', 'file,pipe', '-format_whitelist', 'mov,mp3,ogg,wav,flac,matroska,webm,mpeg,aac,amr',
        '-i', $input, '-t', '1801', '-map', '0:a:0', '-vn', '-sn', '-dn', '-ac', '1', '-ar', '16000',
        '-c:a', 'pcm_s16le', '-f', 's16le', '-y', $output],
        [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes,
        null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) { throw new HttpError(503, 'The audio decoder could not start.'); }
    $deadline = microtime(true) + 60;
    do {
        $state = proc_get_status($process);
        if (!$state['running']) { break; }
        if (microtime(true) > $deadline) {
            proc_terminate($process); proc_close($process);
            throw new HttpError(422, 'Audio decoding took too long. Use a shorter recording.');
        }
        usleep(20000);
    } while (true);
    $exit = $state['exitcode']; proc_close($process);
    if ($exit !== 0 || !is_file($output) || filesize($output) < 2) {
        throw new HttpError(422, 'Could not decode this audio file. Use a valid recording with an audio track.');
    }
}

function writeWav(string $path, string $pcm): void
{
    $size = strlen($pcm);
    $header = 'RIFF'.pack('V', $size + 36).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', $size);
    if (file_put_contents($path, $header.$pcm) !== $size + 44) { throw new HttpError(503, 'Could not prepare an audio chunk.'); }
}

/** Keep word timestamps absolute; assign overlap to the nearest chunk centre. */
function mergeAudioChunks(array $results, array $plan): array
{
    $segments = [];
    foreach ($plan as $index => $chunk) {
        $result = $results[$index];
        $lower = $index === 0 ? 0 : $chunk['start'] + 1;
        $upper = isset($plan[$index + 1]) ? $plan[$index + 1]['start'] + 1 : INF;
        $words = [];
        foreach ($result['words'] ?? [] as $word) {
            $start = $chunk['start'] + (float) $word['start'];
            $end = $chunk['start'] + (float) $word['end'];
            if (($start + $end) / 2 >= $lower && ($start + $end) / 2 < $upper && trim($word['word']) !== '') {
                $words[] = ['start' => $start, 'end' => $end, 'text' => trim($word['word'])];
            }
        }
        if (($result['words'] ?? []) !== []) {
            // Group short timed phrases, keeping call-speaker interleaving useful.
            foreach ($words as $word) {
                $last = count($segments) - 1;
                if ($last >= 0 && $word['start'] >= $segments[$last]['end'] - .1 &&
                    $word['end'] - $segments[$last]['start'] < 8) {
                    $segments[$last]['text'] .= ' '.$word['text']; $segments[$last]['end'] = $word['end'];
                } else { $segments[] = $word; }
            }
            continue;
        }
        // Providers may omit word timestamps. Keep speech rather than dropping
        // a boundary sentence; remove only identical, overlapping segments.
        foreach ($result['segments'] ?? [] as $segment) {
            $segment['start'] += $chunk['start']; $segment['end'] += $chunk['start'];
            $last = count($segments) - 1;
            if ($last >= 0 && $segment['start'] <= $segments[$last]['end'] &&
                mb_strtolower(trim($segment['text'])) === mb_strtolower(trim($segments[$last]['text']))) { continue; }
            $segments[] = $segment;
        }
    }
    usort($segments, static fn ($a, $b) => $a['start'] <=> $b['start']);
    return $segments;
}

function cleanSpeechResponse(array $response): array
{
    if ((isset($response['segments']) && !is_array($response['segments'])) ||
        (isset($response['words']) && !is_array($response['words'])) ||
        (!is_array($response['segments'] ?? null) && !is_array($response['words'] ?? null) && !is_string($response['text'] ?? null))) {
        throw new HttpError(502, 'Groq returned invalid transcription data. Completed earlier chunks remain cached; no automatic retry was made.');
    }
    $segments = [];
    foreach ($response['segments'] ?? [] as $item) {
        if (!is_array($item) || !is_numeric($item['start'] ?? null) || !is_numeric($item['end'] ?? null) || !is_string($item['text'] ?? null)) { continue; }
        if (trim($item['text']) !== '') { $segments[] = ['start' => max(0, (float) $item['start']), 'end' => max(0, (float) $item['end']), 'text' => trim($item['text'])]; }
    }
    $words = [];
    foreach ($response['words'] ?? [] as $item) {
        if (is_array($item) && is_numeric($item['start'] ?? null) && is_numeric($item['end'] ?? null) && is_string($item['word'] ?? null)) {
            $words[] = ['start' => max(0, (float) $item['start']), 'end' => max(0, (float) $item['end']), 'word' => $item['word']];
        }
    }
    if ($segments === [] && $words === [] && is_string($response['text'] ?? null) && trim($response['text']) !== '' && empty($response['segments'])) {
        $segments[] = ['start' => 0.0, 'end' => (float) ($response['duration'] ?? 0), 'text' => trim($response['text'])];
    }
    return ['segments' => $segments, 'words' => $words];
}

function transcribeChunks(string $input, ?callable $transport = null, int $maxNewChunks = PHP_INT_MAX): array
{
    $deadline = microtime(true) + 130;
    $model = getenv('GROQ_AUDIO_MODEL') ?: 'whisper-large-v3-turbo';
    $cache = new ProcessingCache('audio', $model.'|'.hash_file('sha256', $input));
    $root = getenv('RECAP_AUDIO_DIR') ?: (PHP_OS_FAMILY === 'Windows' ? 'D:/Mobile/recap-runtime/audio-work' : sys_get_temp_dir().'/recap-audio-work');
    if (!is_dir($root) && !mkdir($root, 0700, true) && !is_dir($root)) { throw new HttpError(503, 'Audio working directory is not writable.'); }
    $directory = $root.'/'.bin2hex(random_bytes(12));
    if (!mkdir($directory, 0700)) { throw new HttpError(503, 'Could not prepare audio processing.'); }
    $raw = $directory.'/decoded.pcm'; $wav = $directory.'/chunk.wav'; $stream = null;
    try {
        decodeAudio($input, $raw);
        $duration = filesize($raw) / 32000;
        if ($duration > 1800) { throw new HttpError(422, 'Economy audio processing supports recordings up to 30 minutes. Shorten this file; nothing was silently truncated.'); }
        $plan = audioChunkPlan($duration); $results = []; $cached = 0; $requests = 0; $silent = 0; $submitted = 0.0; $newChunks = 0;
        $stream = fopen($raw, 'rb');
        foreach ($plan as $index => $chunk) {
            if (isset($cache->data['chunks'][$index])) {
                $results[$index] = $cache->data['chunks'][$index]; $cached++; continue;
            }
            if ($newChunks >= $maxNewChunks) { break; }
            fseek($stream, (int) round($chunk['start'] * 16000) * 2);
            $pcm = stream_get_contents($stream, (int) round($chunk['duration'] * 16000) * 2);
            if ($pcm === false || strlen($pcm) < 2) { throw new HttpError(422, 'An audio chunk could not be read.'); }
            if (trim($pcm, "\0") === '') {
                $result = ['segments' => [], 'words' => []]; $silent++;
            } else {
                $remaining = (int) floor($deadline - microtime(true));
                if ($remaining < 5) { throw new HttpError(504, 'Audio processing paused at its time budget. Completed chunks are cached for one hour; retry manually to continue.'); }
                writeWav($wav, $pcm);
                $response = ($transport ?? __NAMESPACE__.'\\groqRequest')('audio/transcriptions', [
                    'file' => new \CURLFile($wav, 'audio/wav', 'chunk.wav'), 'model' => $model,
                    'response_format' => 'verbose_json', 'timestamp_granularities[]' => 'word', 'temperature' => '0',
                ], true, min(60, $remaining));
                $result = cleanSpeechResponse($response); $requests++; $submitted += max(10, $chunk['duration']);
            }
            $results[$index] = $result;
            $newChunks++;
            $cache->data['chunks'][$index] = $result; $cache->save();
        }
        $complete = count($results) === count($plan);
        $segments = $complete ? mergeAudioChunks($results, $plan) : [];
        return ['complete' => $complete, 'processed_chunks' => count($results),
            'transcript' => trim(implode(' ', array_column($segments, 'text'))), 'segments' => $segments,
            'audio_usage' => ['chunks' => count($plan), 'requests_this_attempt' => $requests, 'cached_chunks' => $cached,
                'silent_chunks_this_attempt' => $silent, 'audio_seconds' => round($duration, 2),
                'submitted_seconds_this_attempt' => round($submitted, 2), 'chunk_seconds' => 120, 'overlap_seconds' => 2]];
    } finally {
        if (is_resource($stream)) { fclose($stream); }
        foreach ([$wav, $raw] as $temporary) { if (is_file($temporary)) { unlink($temporary); } }
        rmdir($directory);
    }
}
