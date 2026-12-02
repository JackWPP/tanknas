// Download center store: packaging records, auto-download and polling.
// Pure data layer (imports api.js only). UI lives in downloads-ui.js.
import api, { apiUrl } from './api.js';

const PENDING_KEY = 'tn-dl-pending-v1';
const ACTIVE_STATUS = new Set(['queued', 'running']);
const POLL_ACTIVE = 2000;
const POLL_IDLE = 15000;

const S = {
  entries: [],
  stats: null,
  config: { ttl_hours: 24, max_gb: 20 },
  disk: null,
  loading: false,
  error: null,
  loaded: false,
};

const listeners = new Set();
let started = false;
let timer = null;
let pollMs = 0;
let inflight = null;
let lastRefreshAt = 0;
let visibilityBound = false;
let pending = readPending();

/* -------------------- pending auto-download ids -------------------- */

function readPending() {
  try {
    const arr = JSON.parse(localStorage.getItem(PENDING_KEY) || '[]');
    return new Set(Array.isArray(arr) ? arr.map(String) : []);
  } catch { return new Set(); }
}

function writePending() {
  try {
    if (pending.size) localStorage.setItem(PENDING_KEY, JSON.stringify([...pending]));
    else localStorage.removeItem(PENDING_KEY);
  } catch { /* storage unavailable (private mode) — keep memory state */ }
}

function markPending(id) {
  if (!id) return;
  pending.add(String(id));
  writePending();
}

function unmarkPending(id) {
  if (pending.delete(String(id))) writePending();
}

/* -------------------- state helpers -------------------- */

const num = (v) => (Number.isFinite(Number(v)) ? Number(v) : 0);

function isActive(e) { return !!e && ACTIVE_STATUS.has(e.status); }

function normalize(e) {
  const src = e || {};
  const status = ['queued', 'running', 'done', 'error', 'cancelled'].includes(src.status) ? src.status : 'queued';
  const id = src.id != null ? String(src.id) : '';
  return {
    ...src,
    id,
    kind: src.kind === 'camera' ? 'camera' : 'files',
    name: src.name || src.title || '打包下载.zip',
    title: src.title || '',
    source: src.source || '',
    count: src.count == null || src.count === '' ? null : num(src.count),
    bytes: src.bytes == null ? null : num(src.bytes),
    size: num(src.size),
    status,
    progress: Math.max(0, Math.min(100, num(src.progress))),
    message: src.message || '',
    auto: src.auto ? 1 : 0,
    created: num(src.created),
    finished: src.finished ? num(src.finished) : null,
    expires: src.expires ? num(src.expires) : null,
    downloaded: num(src.downloaded),
    last_download: src.last_download ? num(src.last_download) : null,
    error: src.error || null,
    available: status === 'done' && src.available !== false,
  };
}

function notify(type, extra = {}) {
  const evt = { type, ...extra };
  listeners.forEach((fn) => {
    try { fn(evt); } catch (err) { console.error('[downloads] listener', err); }
  });
}

function findEntry(id) {
  const key = String(id);
  return S.entries.find((e) => String(e.id) === key) || null;
}

function upsert(entry) {
  if (!entry || !entry.id) return null;
  const idx = S.entries.findIndex((e) => String(e.id) === String(entry.id));
  if (idx >= 0) {
    const prev = S.entries[idx];
    S.entries[idx] = { ...prev, ...entry, downloaded: Math.max(prev.downloaded || 0, entry.downloaded || 0) };
  } else {
    S.entries.unshift(entry);
  }
  S.entries.sort((a, b) => (b.created || 0) - (a.created || 0));
  return findEntry(entry.id);
}

function applyList(data) {
  const d = data || {};
  if (Array.isArray(d.entries)) S.entries = d.entries.map(normalize);
  if (d.stats && typeof d.stats === 'object') S.stats = d.stats;
  if (d.config && typeof d.config === 'object') {
    S.config = { ...S.config, ...d.config };
    if (d.config.ttl_hours != null) S.config.ttl_hours = num(d.config.ttl_hours) || 24;
    if (d.config.max_gb != null) S.config.max_gb = num(d.config.max_gb) || 20;
  }
  if (d.disk && typeof d.disk === 'object') S.disk = d.disk;
  S.loading = false;
  S.loaded = true;
}

function derivedStats() {
  const total = S.entries.reduce((a, e) => a + (e.size || e.bytes || 0), 0);
  return {
    count: S.entries.length,
    total_bytes: total,
    active: S.entries.filter(isActive).length,
    done: S.entries.filter((e) => e.status === 'done').length,
    available_bytes: S.entries.filter((e) => e.status === 'done' && e.available).reduce((a, e) => a + (e.size || 0), 0),
  };
}

/* -------------------- auto download -------------------- */

function reconcilePending() {
  if (!pending.size) return;
  let changed = false;
  for (const id of [...pending]) {
    const e = findEntry(id);
    if (!e) {
      // A finished record that vanished was deleted elsewhere; stop waiting on it.
      if (S.loaded) { pending.delete(id); changed = true; }
      continue;
    }
    if (e.status === 'error' || e.status === 'cancelled') { pending.delete(id); changed = true; }
  }
  if (changed) writePending();
}

function reapAutoDownloads() {
  if (!pending.size) return;
  const ready = [];
  for (const e of S.entries) {
    if (e.status !== 'done' || !e.id) continue;
    if (!pending.has(String(e.id))) continue;
    pending.delete(String(e.id));
    ready.push(e);
  }
  if (!ready.length) return;
  writePending();
  ready.forEach((e) => {
    notify('auto', { entry: e });
    triggerDownload(e.id);
  });
}

/* -------------------- public: state -------------------- */

export function subscribe(fn) {
  if (typeof fn !== 'function') return () => {};
  listeners.add(fn);
  return () => listeners.delete(fn);
}

export function state() {
  return {
    entries: S.entries,
    stats: S.stats || derivedStats(),
    config: S.config,
    disk: S.disk,
    loading: S.loading,
    error: S.error,
    loaded: S.loaded,
  };
}

export function pendingCount() {
  return pending.size;
}

export function isPending(id) {
  return pending.has(String(id));
}

export function isActiveEntry(entry) {
  return isActive(entry);
}

export function downloadUrl(id) {
  return apiUrl('downloads.download', { id: String(id) });
}

/* -------------------- public: refresh + polling -------------------- */

export async function refresh(force = false) {
  if (inflight) return inflight;
  if (!force && Date.now() - lastRefreshAt < 300) return state();
  lastRefreshAt = Date.now();
  if (!S.loaded) {
    S.loading = true;
    notify('update');
  }
  const run = (async () => {
    try {
      const data = await api.get('downloads.list', { limit: 200 });
      applyList(data);
      S.error = null;
      reconcilePending();
      reapAutoDownloads();
      notify('update');
      return state();
    } catch (e) {
      // Keep the previous list; do not toast on every failed poll.
      S.error = e && e.message ? e.message : String(e);
      S.loading = false;
      notify('update');
      return state();
    } finally {
      inflight = null;
      if (started) schedule();
    }
  })();
  inflight = run;
  return run;
}

function schedule() {
  if (!started) return;
  clearTimeout(timer);
  timer = null;
  if (document.hidden) { pollMs = 0; return; }
  const busy = pending.size > 0 || S.entries.some(isActive);
  const ms = busy ? POLL_ACTIVE : POLL_IDLE;
  pollMs = ms;
  timer = setTimeout(() => {
    refresh(true).catch(() => {});
  }, ms);
}

function bindVisibility() {
  if (visibilityBound) return;
  visibilityBound = true;
  document.addEventListener('visibilitychange', () => {
    if (document.hidden) {
      clearTimeout(timer);
      timer = null;
      pollMs = 0;
      return;
    }
    refresh(true).catch(() => {});
  });
}

export function beginPolling() {
  started = true;
  bindVisibility();
  if (!S.loaded && !inflight) refresh().catch(() => {});
  else schedule();
}

export function stopPolling() {
  started = false;
  clearTimeout(timer);
  timer = null;
  pollMs = 0;
}

/* -------------------- public: trigger download -------------------- */

export function triggerDownload(id) {
  const entry = findEntry(id);
  const a = document.createElement('a');
  a.href = downloadUrl(id);
  a.download = (entry && entry.name) || 'download.zip';
  a.rel = 'noopener';
  a.style.display = 'none';
  document.body.appendChild(a);
  a.click();
  a.remove();
  if (entry) {
    entry.downloaded = (entry.downloaded || 0) + 1;
    entry.last_download = Math.floor(Date.now() / 1000);
    notify('update');
  }
  return true;
}

/* -------------------- public: start jobs -------------------- */

function entryFromJob(job, meta = {}) {
  const created = num(job && job.created) || Math.floor(Date.now() / 1000);
  const result = (job && job.result) || {};
  return normalize({
    id: job && job.id,
    kind: meta.kind || (job && job.type === 'camera' ? 'camera' : 'files'),
    name: meta.name || result.download_name || (job && job.title) || '打包下载.zip',
    title: (job && job.title) || '',
    source: meta.source || '',
    status: (job && job.status) || 'queued',
    progress: (job && job.progress) || 0,
    message: (job && job.message) || '排队中',
    created,
    finished: job && job.finished,
    size: result.size || 0,
    count: result.entries == null ? null : result.entries,
    auto: meta.auto ? 1 : 0,
  });
}

function acceptStart(res, meta) {
  const out = { job: (res && res.job) || null, entry: null, reused: !!(res && res.reused) };
  const raw = (res && res.entry) || null;
  let entry = raw ? normalize(raw) : null;
  if (!entry && out.job) entry = entryFromJob(out.job, meta);
  if (entry) {
    entry = upsert(entry) || entry;
    out.entry = entry;
    if (meta.auto) {
      markPending(entry.id);
      reapAutoDownloads();
    }
  } else if (meta.auto && out.job && out.job.id) {
    markPending(out.job.id);
  }
  notify('update');
  if (started) schedule();
  // Pull authoritative record/stats once the backend has registered it.
  refresh(true).catch(() => {});
  return out;
}

export async function startZip(paths, opts = {}) {
  const list = (Array.isArray(paths) ? paths : [paths]).filter(Boolean).map(String);
  if (!list.length) throw new Error('没有可打包的文件');
  const { name = '', mode = 'store', auto = true, source = '' } = opts;
  const res = await api.post('files.zip', {
    paths: JSON.stringify(list),
    mode,
    name,
    auto: auto ? 1 : 0,
    source,
  });
  return acceptStart(res, { auto, name, source, kind: 'files' });
}

export async function startCameraZip(camera, date, opts = {}) {
  const { auto = true } = opts;
  const res = await api.post('camera.zip', { camera: camera || '', date, auto: auto ? 1 : 0 });
  return acceptStart(res, { auto, name: `监控-${date || '录像'}.zip`, source: '监控回放', kind: 'camera' });
}

export function trackJob(job, opts = {}) {
  if (!job || !job.id) return null;
  const entry = upsert(entryFromJob(job, opts));
  if (opts.auto) {
    markPending(entry.id);
    reapAutoDownloads();
  }
  notify('update');
  if (started) schedule();
  return entry;
}

/* -------------------- public: record actions -------------------- */

export async function cancel(id) {
  const res = await api.post('downloads.cancel', { id: String(id) });
  unmarkPending(id);
  if (res && res.entry) upsert(normalize(res.entry));
  else { const e = findEntry(id); if (e) e.status = 'cancelled'; }
  notify('update');
  if (started) schedule();
  refresh(true).catch(() => {});
  return res || {};
}

export async function remove(id) {
  const res = await api.post('downloads.delete', { id: String(id) });
  unmarkPending(id);
  S.entries = S.entries.filter((e) => String(e.id) !== String(id));
  notify('update');
  refresh(true).catch(() => {});
  return res || {};
}

export async function clearFinished() {
  const res = await api.post('downloads.clear');
  const cleared = new Set(((res && res.cleared_ids) || []).map(String));
  if (cleared.size) S.entries = S.entries.filter((e) => !cleared.has(String(e.id)));
  notify('update');
  refresh(true).catch(() => {});
  return res || {};
}

export async function retry(id) {
  const res = await api.post('downloads.retry', { id: String(id) });
  const entry = res && res.entry ? normalize(res.entry) : null;
  S.entries = S.entries.filter((e) => String(e.id) !== String(id));
  unmarkPending(id);
  if (entry) {
    upsert(entry);
    if (entry.auto) markPending(entry.id);
  }
  notify('update');
  if (started) schedule();
  refresh(true).catch(() => {});
  return res || {};
}

export default {
  subscribe,
  state,
  refresh,
  trackJob,
  startZip,
  startCameraZip,
  cancel,
  remove,
  clearFinished,
  retry,
  triggerDownload,
  beginPolling,
  stopPolling,
  pendingCount,
  isPending,
  isActiveEntry,
  downloadUrl,
};
