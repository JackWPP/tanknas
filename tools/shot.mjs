#!/usr/bin/env node
// Headless Chrome screenshot + console capture via CDP (no external deps).
import { spawn } from 'node:child_process';
import fs from 'node:fs';

const target = process.argv[2] || 'http://127.0.0.1:18080/plugins/tanknas/#/dashboard';
const out = process.argv[3] || '/tmp/tanknas-shot.png';
const width = Number(process.argv[4] || 1440);
const height = Number(process.argv[5] || 960);
const fullPage = process.argv[6] === 'full';
const port = 9333 + Math.floor(Math.random() * 200);

const chrome = spawn('/usr/bin/google-chrome', [
  '--headless=new', '--single-process', '--disable-gpu', '--no-sandbox', '--disable-dev-shm-usage',
  '--hide-scrollbars', '--force-device-scale-factor=1',
  `--remote-debugging-port=${port}`, `--window-size=${width},${height}`,
  '--user-data-dir=/tmp/tn-chrome-' + port, 'about:blank',
], { stdio: 'ignore' });

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

async function waitDevtools() {
  for (let i = 0; i < 80; i++) {
    try {
      const r = await fetch(`http://127.0.0.1:${port}/json/version`);
      if (r.ok) return await r.json();
    } catch { /* retry */ }
    await sleep(150);
  }
  throw new Error('chrome devtools not ready');
}

function connect(wsUrl) {
  return new Promise((resolve, reject) => {
    const ws = new WebSocket(wsUrl);
    const pending = new Map();
    const events = [];
    let id = 0;
    ws.onopen = () => resolve({
      ws,
      events,
      send(method, params = {}) {
        return new Promise((res, rej) => {
          const mid = ++id;
          pending.set(mid, { res, rej });
          ws.send(JSON.stringify({ id: mid, method, params }));
        });
      },
    });
    ws.onerror = (e) => reject(e);
    ws.onmessage = (ev) => {
      const msg = JSON.parse(ev.data);
      if (msg.id && pending.has(msg.id)) {
        const { res, rej } = pending.get(msg.id);
        pending.delete(msg.id);
        if (msg.error) rej(new Error(msg.error.message)); else res(msg.result);
      } else if (msg.method) {
        events.push(msg);
      }
    };
  });
}

const errors = [];
const logs = [];

try {
  await waitDevtools();
  const list = await (await fetch(`http://127.0.0.1:${port}/json/list`)).json();
  const page = list.find((t) => t.type === 'page');
  const c = await connect(page.webSocketDebuggerUrl);

  await c.send('Page.enable');
  await c.send('Runtime.enable');
  await c.send('Log.enable');
  await c.send('Network.enable');
  await c.send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 600 });

  let loaded = false;
  const loadPromise = new Promise((res) => {
    const timer = setInterval(() => {
      if (c.events.some((e) => e.method === 'Page.loadEventFired')) { clearInterval(timer); loaded = true; res(); }
    }, 100);
    setTimeout(() => { clearInterval(timer); res(); }, 15000);
  });

  await c.send('Page.navigate', { url: target });
  await loadPromise;
  await sleep(3200);

  for (const e of c.events) {
    if (e.method === 'Runtime.consoleAPICalled') {
      const text = (e.params.args || []).map((a) => a.value ?? a.description ?? a.type).join(' ');
      logs.push(`${e.params.type}: ${text}`);
    }
    if (e.method === 'Runtime.exceptionThrown') {
      const d = e.params.exceptionDetails;
      errors.push(d.exception?.description || d.text);
    }
    if (e.method === 'Log.entryAdded') {
      const en = e.params.entry;
      if (en.level === 'error') errors.push(`${en.source}: ${en.text} ${en.url || ''}`);
      else logs.push(`${en.level}: ${en.text}`);
    }
    if (e.method === 'Network.loadingFailed') {
      errors.push(`network: ${e.params.errorText} ${e.params.requestId}`);
    }
  }

  let clip = undefined;
  if (fullPage) {
    const metrics = await c.send('Page.getLayoutMetrics');
    const size = metrics.cssContentSize || metrics.contentSize;
    clip = { x: 0, y: 0, width: size.width, height: Math.min(size.height, 4000), scale: 1 };
    await c.send('Emulation.setDeviceMetricsOverride', { width: size.width, height: Math.min(size.height, 4000), deviceScaleFactor: 1, mobile: width < 600 });
  }
  const shot = await c.send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: fullPage, clip });
  fs.writeFileSync(out, Buffer.from(shot.data, 'base64'));

  const title = await c.send('Runtime.evaluate', { expression: 'document.title', returnByValue: true });
  const body = await c.send('Runtime.evaluate', { expression: 'document.body.innerText.slice(0,600)', returnByValue: true });
  console.log('TITLE:', title.result?.value);
  console.log('BODY:', (body.result?.value || '').replace(/\n+/g, ' | '));
  console.log('ERRORS:', errors.length ? JSON.stringify(errors, null, 2) : 'none');
  const warn = logs.filter((l) => /warn|error/i.test(l)).slice(0, 12);
  console.log('LOGS:', warn.length ? JSON.stringify(warn, null, 2) : 'none');
  console.log('SHOT:', out);
  c.ws.close();
} catch (e) {
  console.error('SCRIPT ERROR', e);
  process.exitCode = 1;
} finally {
  chrome.kill('SIGKILL');
  setTimeout(() => process.exit(), 300);
}
