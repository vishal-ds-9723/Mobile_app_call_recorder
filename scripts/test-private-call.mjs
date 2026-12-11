import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdir, mkdtemp, readdir, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = fileURLToPath(new URL('../', import.meta.url));
await mkdir('D:/Mobile/recap-test-runtime', { recursive: true });
const runtime = await mkdtemp('D:/Mobile/recap-test-runtime/call-');
const output = path.join(root, 'previews');
await mkdir(output, { recursive: true });
const backend = spawn('php', ['-S', '127.0.0.1:18788', path.join(root, 'backend/router.php')], {
  env: { ...process.env, GROQ_API_KEY: '', RECAP_ACCESS_TOKEN: 'test-only-token',
    RECAP_ICE_SERVERS: '[]', RECAP_CALL_DIR: path.join(runtime, 'rooms'), RECAP_RATE_DIR: path.join(runtime, 'rates') },
  windowsHide: true, stdio: 'ignore',
});
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));

class Browser {
  constructor(port, label) {
    this.port = port; this.label = label; this.nextId = 0; this.pending = new Map();
    this.process = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
      '--headless=new', '--no-first-run', '--hide-scrollbars', '--use-fake-device-for-media-stream',
      '--use-fake-ui-for-media-stream', `--remote-debugging-port=${port}`, `--user-data-dir=${path.join(runtime, label)}`,
      'about:blank',
    ], { windowsHide: true, stdio: 'ignore' });
  }
  async connect() {
    let target;
    for (let i = 0; i < 80; i++) {
      try { target = (await (await fetch(`http://127.0.0.1:${this.port}/json`)).json()).find(p => p.type === 'page'); if (target) break; } catch {}
      await pause(100);
    }
    assert.ok(target, `${this.label}: browser started`);
    this.socket = new WebSocket(target.webSocketDebuggerUrl);
    await new Promise((resolve, reject) => { this.socket.onopen = resolve; this.socket.onerror = reject; });
    this.socket.onmessage = event => {
      const message = JSON.parse(event.data);
      if (message.id) {
        const job = this.pending.get(message.id);
        if (job) { this.pending.delete(message.id); clearTimeout(job.timer); message.error ? job.reject(message.error) : job.resolve(message.result); }
      }
    };
    await this.send('Page.enable'); await this.send('Accessibility.enable');
    await this.send('Emulation.setDeviceMetricsOverride', { width: 412, height: 915, deviceScaleFactor: 1, mobile: true });
    await this.send('Page.navigate', { url: 'http://127.0.0.1:5174/#/call' });
    await pause(5500);
    await this.send('Runtime.evaluate', { expression: `(() => {
      const find = root => { const p = root.querySelector('flt-semantics-placeholder'); if (p) return p;
        for (const e of root.querySelectorAll('*')) if (e.shadowRoot) { const v = find(e.shadowRoot); if (v) return v; } };
      const p = find(document); if (p) p.click(); return !!p;
    })()`, returnByValue: true });
    await pause(500);
  }
  send(method, params = {}) {
    return new Promise((resolve, reject) => {
      const id = ++this.nextId;
      const timer = setTimeout(() => { this.pending.delete(id); reject(new Error(`${this.label}: timeout ${method}`)); }, 20000);
      this.pending.set(id, { resolve, reject, timer }); this.socket.send(JSON.stringify({ id, method, params }));
    });
  }
  async nodes() { return (await this.send('Accessibility.getFullAXTree')).nodes.filter(n => !n.ignored); }
  async find(role, name, timeout = 12000) {
    const until = Date.now() + timeout;
    do {
      const nodes = await this.nodes();
      const found = nodes.find(n => (!role || n.role?.value === role) && (name.test(n.name?.value || '') || name.test(n.value?.value || '')));
      if (found) return found;
      await pause(300);
    } while (Date.now() < until);
    const nodes = await this.nodes();
    throw new Error(`${this.label}: could not find ${role} ${name}. UI: ${nodes.map(n => `${n.role?.value}:${n.name?.value}`).join(' | ').slice(0, 6000)}`);
  }
  async click(role, name) {
    const deadline = Date.now() + 15000;
    let node = await this.find(role, name);
    const disabled = n => n.properties?.some(p => p.name === 'disabled' && p.value?.value === true);
    const checked = n => n.properties?.some(p => p.name === 'checked' && [true, 'true'].includes(p.value?.value));
    while (disabled(node)) {
      if (Date.now() > deadline) throw new Error(`${this.label}: control stayed disabled: ${name}`);
      await pause(150); node = await this.find(role, name);
    }
    const wanted = !checked(node);
    const { object } = await this.send('DOM.resolveNode', { backendNodeId: node.backendDOMNodeId });
    await this.send('Runtime.callFunctionOn', { objectId: object.objectId, functionDeclaration: 'function(){this.click();}', returnByValue: true });
    if (role === 'checkbox') {
      do {
        await pause(150); node = await this.find(role, name);
        if (!disabled(node) && checked(node) === wanted) return;
      } while (Date.now() < deadline);
      throw new Error(`${this.label}: checkbox change was not acknowledged: ${name}`);
    }
    await pause(250);
  }
  async fill(name, text) {
    const node = await this.find('textbox', name);
    const { object } = await this.send('DOM.resolveNode', { backendNodeId: node.backendDOMNodeId });
    const position = await this.send('Runtime.callFunctionOn', { objectId: object.objectId,
      functionDeclaration: 'function(){const r=this.getBoundingClientRect();return {x:r.x+r.width/2,y:r.y+r.height/2};}', returnByValue: true });
    const { x, y } = position.result.value;
    await this.send('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
    await this.send('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
    await pause(150);
    await this.send('Input.dispatchKeyEvent', { type: 'rawKeyDown', key: 'a', code: 'KeyA', windowsVirtualKeyCode: 65, modifiers: 2 });
    await this.send('Input.dispatchKeyEvent', { type: 'keyUp', key: 'a', code: 'KeyA', windowsVirtualKeyCode: 65 });
    await this.send('Input.insertText', { text }); await pause(200);
  }
  async shot(filename) {
    const shot = await this.send('Page.captureScreenshot', { format: 'png' });
    await writeFile(path.join(output, filename), Buffer.from(shot.data, 'base64'));
  }
  close() { this.socket?.close(); this.process.kill(); }
}

const host = new Browser(19230, 'host');
const guest = new Browser(19231, 'guest');
try {
  await Promise.all([host.connect(), guest.connect()]);
  for (const browser of [host, guest]) {
    await browser.click('button', /Backend settings/);
    await browser.fill(/Backend URL/, 'http://127.0.0.1:18788');
    await browser.fill(/Server access token/, 'test-only-token');
    await browser.click('button', /Save preferences/);
    await browser.click('button', /^Back$/);
    await browser.fill(/Your display name/, browser.label === 'host' ? 'Host Test' : 'Guest Test');
  }
  await host.click('button', /Create private room/);
  await host.click('button', /Agree and continue/);
  await host.find('button', /Copy room code/);
  // Only inspect the keyless test backend's newly-created room filename.
  const roomFile = (await readdir(path.join(runtime, 'rooms'))).find(file => /^[a-f0-9]{16}\.json$/.test(file));
  assert.ok(roomFile, 'host created a test room');
  const room = roomFile.slice(0, 16);
  await guest.fill(/Room code/, room);
  await guest.click('button', /Join room/);
  await guest.click('button', /Agree and continue/);
  await Promise.all([host.find(null, /CONNECTED/), guest.find(null, /CONNECTED/)]);
  console.log('PASS: two isolated browser participants connected over WebRTC');
  for (const browser of [host, guest]) {
    await browser.click('checkbox', /I agree to record this call/);
    await browser.click('checkbox', /I agree to send the recording/);
  }
  await host.find(null, /Both devices have agreed/);
  await host.click('button', /Start recording for AI/);
  await guest.find('button', /^Stop recording$/);
  await pause(3500);
  await host.shot('private-call-recording.png');
  await guest.click('button', /^Stop recording$/);
  await pause(2500);
  await host.click('button', /^End call$/);
  const create = await host.find('button', /Create call recap/);
  assert.ok(!create.properties?.some(p => p.name === 'disabled' && p.value?.value === true), 'both audio tracks captured and ready');
  console.log('PASS: both audio tracks captured; guest stop reaches host');
  await guest.find(null, /CALL ENDED/);
  await guest.click('checkbox', /I agree to send the recording/);
  await pause(2200);
  const disabled = await host.find('button', /Create call recap/);
  assert.ok(disabled.properties?.some(p => p.name === 'disabled' && p.value?.value === true), 'guest withdrawal blocks AI');
  await host.shot('private-call-ended.png');
  console.log('PASS: guest withdrawal disables AI analysis on the host');
  console.log('Private-call browser test passed. Fake microphones used; no Groq request or user credential accessed.');
} catch (error) {
  await Promise.allSettled([host.shot('private-call-host-debug.png'), guest.shot('private-call-guest-debug.png')]);
  throw error;
} finally {
  host.close(); guest.close(); backend.kill();
}
