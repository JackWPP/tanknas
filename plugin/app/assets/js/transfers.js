// Global upload queue. Lives in the app shell so SPA navigation does not stop uploads.
import api from './api.js';

const CONCURRENCY = 2;
let seq = 0;
let running = 0;
const tasks = [];
const batches = new Map();
const ensured = new Set();
const listeners = new Set();

function emit() {
  for (const fn of listeners) { try { fn(); } catch { /* ignore */ } }
}

function basename(p) { return String(p || '').split('/').pop() || ''; }
function dirname(p) { const i = String(p || '').lastIndexOf('/'); return i > 0 ? p.slice(0, i) : ''; }

function stats() {
  const active = tasks.filter((t) => ['queued', 'running', 'paused', 'error'].includes(t.status));
  const done = tasks.filter((t) => t.status === 'done').length;
  const bytes = tasks.reduce((n, t) => n + (Number(t.size) || 0), 0);
  const received = tasks.reduce((n, t) => n + (Number(t.done) || 0), 0);
  return { total: tasks.length, active: active.length, done, bytes, received };
}

export function list() { return [...tasks]; }
export function summary() { return stats(); }
export function subscribe(fn) { listeners.add(fn); return () => listeners.delete(fn); }

function normalize(files, relativePaths) {
  const out = [];
  Array.from(files || []).forEach((entry, i) => {
    const file = entry && entry.file ? entry.file : entry;
    if (!file || typeof file.size !== 'number') return;
    const rel = String(entry && entry.relativePath ? entry.relativePath : (file.webkitRelativePath || relativePaths?.[i] || ''));
    const clean = rel.replace(/\\/g, '/').replace(/^\/+/, '').split('/').filter((x) => x && x !== '.' && x !== '..').join('/');
    out.push({ file, relativePath: clean, name: basename(clean) || file.name });
  });
  return out;
}

async function ensureDir(target, relativeDir) {
  const rel = String(relativeDir || '').replace(/\\/g, '/').replace(/^\/+|\/+$/g, '');
  if (!rel) return;
  let cur = target;
  for (const part of rel.split('/').filter(Boolean)) {
    cur = `${cur.replace(/\/+$/, '')}/${part}`;
    if (ensured.has(cur)) continue;
    try {
      await api.post('files.mkdir', { path: dirname(cur), name: part });
    } catch (e) {
      const msg = String(e?.message || '');
      if (!/存在|exist|already|已创建/i.test(msg)) throw e;
    }
    ensured.add(cur);
  }
}

function checkBatches() {
  for (const [id, b] of batches) {
    if (b.notified) continue;
    const ts = tasks.filter((t) => t.batchId === id);
    if (ts.some((t) => ['queued', 'running', 'paused'].includes(t.status))) continue;
    b.notified = true;
    const summary = {
      done: ts.filter((t) => t.status === 'done').length,
      error: ts.filter((t) => t.status === 'error').length,
      canceled: ts.filter((t) => t.status === 'canceled').length,
      total: ts.length,
      target: b.target,
    };
    try { b.onDone?.(summary); } catch { /* ignore */ }
    window.dispatchEvent(new CustomEvent('tn:upload-batch', { detail: { id, ...summary } }));
  }
}

function schedule() {
  while (running < CONCURRENCY) {
    const t = tasks.find((x) => x.status === 'queued' && !x.running);
    if (!t) break;
    run(t);
  }
}

async function run(task) {
  if (task.running) return;
  task.running = true;
  task.status = 'running';
  task.error = null;
  task.pauseRequested = false;
  running++;
  emit();
  const controller = new AbortController();
  task.controller = controller;
  try {
    await ensureDir(task.target, task.relativeDir);
    if (task.cancelRequested) throw new Error('已取消');
    if (task.pauseRequested) throw new Error('已暂停');
    const res = await api.uploadFile(task.dir, task.file, {
      conflict: task.conflict,
      signal: controller.signal,
      keepOnAbort: true,
      uploadId: task.uploadId || undefined,
      onStart: (s) => { task.uploadId = s.upload_id; emit(); },
      onProgress: (done, size, speed, finished) => {
        task.done = done;
        task.size = size;
        task.speed = speed || 0;
        if (finished) task.status = 'done';
        emit();
      },
    });
    if (res.skipped) {
      task.status = 'done';
      task.skipped = true;
      task.done = task.size;
    } else {
      task.status = 'done';
      task.done = task.size || task.done;
      task.uploadId = null;
    }
  } catch (e) {
    if (task.cancelRequested) {
      task.status = 'canceled';
      if (task.uploadId) api.abortUpload(task.uploadId).catch(() => {});
      task.uploadId = null;
    } else if (task.pauseRequested || e?.code === 'paused' || controller.signal.aborted) {
      task.status = 'paused';
    } else {
      task.status = 'error';
      task.error = e?.message || '上传失败';
    }
  } finally {
    task.running = false;
    task.controller = null;
    running--;
    emit();
    schedule();
    checkBatches();
  }
}

export function add(target, files, opts = {}) {
  const batchId = `b${++seq}`;
  const entries = normalize(files, opts.relativePaths);
  if (!entries.length) return { batchId, tasks: [] };
  batches.set(batchId, {
    target,
    onDone: opts.onDone,
    notified: false,
  });
  const out = [];
  for (const x of entries) {
    const relDir = dirname(x.relativePath);
    const dir = relDir ? `${target.replace(/\/+$/, '')}/${relDir}` : target;
    const task = {
      id: `u${++seq}`,
      batchId,
      target,
      dir,
      relativePath: x.relativePath,
      relativeDir: relDir,
      file: x.file,
      name: x.name,
      size: x.file.size,
      done: 0,
      speed: 0,
      status: 'queued',
      error: null,
      skipped: false,
      uploadId: null,
      conflict: opts.conflict || 'rename',
      controller: null,
      running: false,
      pauseRequested: false,
      cancelRequested: false,
    };
    tasks.push(task);
    out.push(task);
  }
  emit();
  schedule();
  return { batchId, tasks: out };
}

export function pause(task) {
  if (!task || task.status === 'done' || task.status === 'canceled') return;
  task.pauseRequested = true;
  if (task.status === 'running' && task.controller) task.controller.abort();
  else task.status = 'paused';
  emit();
}

export function resume(task) {
  if (!task || !['paused', 'error'].includes(task.status)) return;
  task.status = 'queued';
  task.pauseRequested = false;
  task.cancelRequested = false;
  task.error = null;
  emit();
  schedule();
}

export function cancel(task) {
  if (!task || task.status === 'done' || task.status === 'canceled') return;
  task.cancelRequested = true;
  if (task.status === 'running' && task.controller) task.controller.abort();
  else {
    if (task.uploadId) api.abortUpload(task.uploadId).catch(() => {});
    task.uploadId = null;
    task.status = 'canceled';
  }
  emit();
  checkBatches();
}

export function retry(task) {
  if (!task || !['error', 'canceled'].includes(task.status)) return;
  const wasCanceled = task.status === 'canceled';
  task.status = 'queued';
  task.error = null;
  task.pauseRequested = false;
  task.cancelRequested = false;
  if (wasCanceled) task.uploadId = null;
  emit();
  schedule();
}

export function clearDone() {
  for (let i = tasks.length - 1; i >= 0; i--) {
    if (tasks[i].status === 'done' || tasks[i].status === 'canceled') tasks.splice(i, 1);
  }
  emit();
}

export function pauseAll() {
  for (const t of tasks) if (['queued', 'running'].includes(t.status)) pause(t);
}
export function resumeAll() {
  for (const t of tasks) if (t.status === 'paused') resume(t);
}

export async function collectDataTransfer(dt) {
  const out = [];
  const readEntry = (entry, prefix) => new Promise((resolve) => {
    if (!entry) return resolve();
    if (entry.isFile) {
      entry.file((file) => { out.push({ file, relativePath: prefix + file.name }); resolve(); }, () => resolve());
      return;
    }
    if (entry.isDirectory) {
      const reader = entry.createReader();
      const read = () => reader.readEntries(async (ents) => {
        if (!ents || !ents.length) { resolve(); return; }
        for (const e of ents) await readEntry(e, `${prefix}${entry.name}/`);
        read();
      }, () => resolve());
      read();
      return;
    }
    resolve();
  });
  if (dt?.items?.length) {
    for (const item of dt.items) {
      if (item.kind !== 'file') continue;
      const entry = item.webkitGetAsEntry?.();
      if (entry) await readEntry(entry, '');
      else {
        const f = item.getAsFile?.();
        if (f) out.push({ file: f, relativePath: f.name });
      }
    }
  } else if (dt?.files?.length) {
    for (const f of dt.files) out.push({ file: f, relativePath: f.webkitRelativePath || f.name });
  }
  return out;
}

export default { add, list, summary, subscribe, pause, resume, cancel, retry, clearDone, pauseAll, resumeAll, collectDataTransfer };
