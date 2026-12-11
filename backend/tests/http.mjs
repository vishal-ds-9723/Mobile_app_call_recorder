import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { mkdir, mkdtemp } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';

const port = 18787;
const base = `http://127.0.0.1:${port}`;
const router = fileURLToPath(new URL('../router.php', import.meta.url));
const runtimeRoot = process.platform === 'win32' ? 'D:/Mobile/recap-test-runtime' : tmpdir();
await mkdir(runtimeRoot, { recursive: true });
const runtime = await mkdtemp(path.join(runtimeRoot, 'http-economy-'));
const server = spawn('php', ['-S', `127.0.0.1:${port}`, router], {
  env: { ...process.env, GROQ_API_KEY: '', RECAP_ACCESS_TOKEN: 'test-only-token',
    RECAP_CACHE_DIR: path.join(runtime, 'cache'), RECAP_AUDIO_DIR: path.join(runtime, 'audio'), RECAP_RATE_DIR: path.join(runtime, 'rate') },
  stdio: 'ignore', windowsHide: true,
});
try {
  let ready = false;
  for (let attempt = 0; attempt < 40; attempt++) {
    try { if ((await fetch(`${base}/health`)).ok) { ready = true; break; } } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  assert.ok(ready, 'test server starts');
  const health = await (await fetch(`${base}/health`)).json();
  assert.equal(health.ready, false);
  assert.equal((await fetch(`${base}/unknown`)).status, 404);
  assert.equal((await fetch(`${base}/analyze`)).status, 405);
  assert.equal((await fetch(`${base}/analyze`, { method: 'POST' })).status, 401);
  assert.equal((await fetch(`${base}/health`, { headers: { Origin: 'https://untrusted.example' } })).status, 403);
  const invalid = await fetch(`${base}/analyze`, {
    method: 'POST', headers: { Authorization: 'Bearer test-only-token', 'Content-Type': 'application/json' },
    body: JSON.stringify({ conversation: 'short', processing_consent: true, consent_version: '2026-11-28-v2' }),
  });
  assert.equal(invalid.status, 422);
  const missingKey = await fetch(`${base}/analyze`, {
    method: 'POST', headers: { Authorization: 'Bearer test-only-token', 'Content-Type': 'application/json' },
    body: JSON.stringify({ conversation: 'Asha will review the mobile website by Thursday.', processing_consent: true, consent_version: '2026-11-28-v2' }),
  });
  assert.equal(missingKey.status, 503);
  assert.match((await missingKey.json()).error, /GROQ_API_KEY/);
  const withoutConsent = await fetch(`${base}/analyze`, {
    method: 'POST', headers: { Authorization: 'Bearer test-only-token', 'Content-Type': 'application/json' },
    body: JSON.stringify({ conversation: 'Asha will review the mobile website by Thursday.' }),
  });
  assert.equal(withoutConsent.status, 422);
  assert.match((await withoutConsent.json()).error, /Permission/);
  const audioWithoutConsent = await fetch(`${base}/transcribe`, {
    method: 'POST', headers: { Authorization: 'Bearer test-only-token' }, body: new FormData(),
  });
  assert.equal(audioWithoutConsent.status, 422);
  assert.match((await audioWithoutConsent.json()).error, /Permission/);
  const wav = Buffer.alloc(44 + 32000 * 4);
  wav.write('RIFF'); wav.writeUInt32LE(wav.length - 8, 4); wav.write('WAVEfmt ', 8);
  wav.writeUInt32LE(16, 16); wav.writeUInt16LE(1, 20); wav.writeUInt16LE(1, 22);
  wav.writeUInt32LE(16000, 24); wav.writeUInt32LE(32000, 28);
  wav.writeUInt16LE(2, 32); wav.writeUInt16LE(16, 34); wav.write('data', 36); wav.writeUInt32LE(wav.length - 44, 40);
  const form = new FormData();
  form.append('processing_consent', 'true'); form.append('consent_version', '2026-11-28-v2');
  form.append('audio', new Blob([wav], { type: 'audio/wav' }), 'synthetic-silence.wav');
  const silenceResponse = await fetch(`${base}/transcribe`, {
    method: 'POST', headers: { Authorization: 'Bearer test-only-token' }, body: form,
  });
  assert.equal(silenceResponse.status, 200);
  const silence = await silenceResponse.json();
  assert.equal(silence.complete, true);
  assert.equal(silence.transcript, '');
  assert.equal(silence.audio_usage.requests_this_attempt, 0);
  console.log('HTTP checks passed, including real silent-audio chunk processing and denied processing without consent. No external AI calls made.');
} finally {
  server.kill();
}
