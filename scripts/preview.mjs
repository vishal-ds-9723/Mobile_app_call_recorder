import { createServer } from 'node:http';
import { readFile, writeFile, mkdir } from 'node:fs/promises';
import { spawn } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = 'D:/Mobile/projects/groq_conversation_organizer/build/web';
const output = fileURLToPath(new URL('../previews/', import.meta.url));
const types = { '.html': 'text/html', '.js': 'text/javascript', '.json': 'application/json', '.wasm': 'application/wasm', '.ttf': 'font/ttf', '.png': 'image/png' };
const server = createServer(async (request, response) => {
  try {
    const requested = decodeURIComponent(new URL(request.url, 'http://localhost').pathname);
    const target = path.resolve(root, `.${requested === '/' ? '/index.html' : requested}`);
    if (!target.startsWith(path.resolve(root) + path.sep)) { response.writeHead(403).end(); return; }
    response.setHeader('Content-Type', types[path.extname(target)] || 'application/octet-stream');
    response.end(await readFile(target));
  } catch { response.writeHead(404).end(); }
});
await new Promise(resolve => server.listen(5174, '127.0.0.1', resolve));
const browser = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
  '--headless=new', '--no-first-run', '--hide-scrollbars',
  '--remote-debugging-port=19229', '--user-data-dir=D:/Mobile/recap-preview-browser',
  'about:blank',
], { windowsHide: true, stdio: 'ignore' });
let socket;
try {
  let pages;
  for (let i = 0; i < 100; i++) {
    try { pages = await (await fetch('http://127.0.0.1:19229/json')).json(); if (pages.some(p => p.type === 'page')) break; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  const page = pages.find(p => p.type === 'page');
  socket = new WebSocket(page.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
  let id = 0;
  const pending = new Map();
  const errors = [];
  socket.onmessage = event => {
    const value = JSON.parse(event.data);
    if (value.id) { const job = pending.get(value.id); if (job) { pending.delete(value.id); value.error ? job.reject(value.error) : job.resolve(value.result); } }
    if (value.method === 'Runtime.exceptionThrown') errors.push(value.params.exceptionDetails.text);
  };
  const send = (method, params = {}) => new Promise((resolve, reject) => {
    const messageId = ++id; pending.set(messageId, { resolve, reject });
    socket.send(JSON.stringify({ id: messageId, method, params }));
  });
  const click = async (x, y) => {
    await send('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
    await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
    await new Promise(resolve => setTimeout(resolve, 600));
  };
  const capture = async filename => {
    const result = await send('Page.captureScreenshot', { format: 'png' });
    await writeFile(path.join(output, filename), Buffer.from(result.data, 'base64'));
  };
  await send('Runtime.enable'); await send('Page.enable');
  await send('Emulation.setDeviceMetricsOverride', { width: 412, height: 915, deviceScaleFactor: 1, mobile: true });
  await send('Page.navigate', { url: 'http://127.0.0.1:5174' });
  await new Promise(resolve => setTimeout(resolve, 6000));
  await mkdir(output, { recursive: true });
  const screenshot = await send('Page.captureScreenshot', { format: 'png' });
  await writeFile(path.join(output, 'home.png'), Buffer.from(screenshot.data, 'base64'));
  console.log(`Home preview: ${path.join(output, 'home.png')}`);
  console.log(`Browser exceptions: ${errors.length}`);
  // Scroll the real Flutter list, then open the labelled example recap.
  await send('Input.dispatchMouseEvent', { type: 'mouseWheel', x: 205, y: 650, deltaX: 0, deltaY: 620 });
  await new Promise(resolve => setTimeout(resolve, 600));
  const library = await send('Page.captureScreenshot', { format: 'png' });
  await writeFile(path.join(output, 'home-scrolled.png'), Buffer.from(library.data, 'base64'));
  await send('Input.dispatchMouseEvent', { type: 'mousePressed', x: 180, y: 720, button: 'left', clickCount: 1 });
  await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x: 180, y: 720, button: 'left', clickCount: 1 });
  await new Promise(resolve => setTimeout(resolve, 600));
  const result = await send('Page.captureScreenshot', { format: 'png' });
  await writeFile(path.join(output, 'overview.png'), Buffer.from(result.data, 'base64'));
  await click(205, 263); await capture('summary.png');
  await click(325, 263); await capture('todos.png');
  await click(28, 28);
  await click(190, 315); await capture('recording.png');
  if (errors.length) throw new Error(`${errors.length} browser exceptions`);
  console.log('Captured home, overview, summary, to-dos and recording screens.');
} finally {
  socket?.close(); browser.kill(); server.close();
}
