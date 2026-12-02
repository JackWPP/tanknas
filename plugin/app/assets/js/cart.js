// Global persistent selection cart (per browser, single root user).
const KEY = 'tn-cart-v1';
const MAX = 5000;
let items = {};
let updated = 0;
const listeners = new Set();

function read() {
  try {
    const raw = JSON.parse(localStorage.getItem(KEY) || '{}');
    if (raw && raw.v === 1 && raw.items && typeof raw.items === 'object') {
      items = raw.items;
      updated = Number(raw.updated) || 0;
    }
  } catch { /* ignore */ }
}
read();

function persist() {
  updated = Date.now();
  try {
    localStorage.setItem(KEY, JSON.stringify({ v: 1, updated, items }));
  } catch { /* quota */ }
}

function detail() {
  const list = Object.values(items);
  return {
    count: list.length,
    size: list.reduce((n, x) => n + (Number.isFinite(x.size) ? x.size : 0), 0),
    unknownSize: list.some((x) => x.is_dir || !Number.isFinite(x.size)),
  };
}

function emit() {
  const d = detail();
  for (const fn of listeners) {
    try { fn(d); } catch { /* ignore */ }
  }
  window.dispatchEvent(new CustomEvent('tn:cart', { detail: d }));
}

function normalize(item) {
  if (!item || typeof item.path !== 'string' || !item.path.startsWith('/')) return null;
  const name = String(item.name || item.path.split('/').pop() || '');
  return {
    path: item.path,
    name,
    is_dir: !!item.is_dir,
    size: Number.isFinite(item.size) ? Math.max(0, Number(item.size)) : null,
    mtime: Number(item.mtime) || 0,
    kind: String(item.kind || (item.is_dir ? 'folder' : 'file')),
    raw: !!item.raw,
  };
}

export function list() {
  return Object.values(items).sort((a, b) => a.path.localeCompare(b.path));
}
export function count() { return Object.keys(items).length; }
export function summary() { return detail(); }
export function has(path) { return Object.prototype.hasOwnProperty.call(items, path); }
export function get(path) { return items[path] || null; }
export function paths() { return Object.keys(items); }

export function add(item) {
  const n = normalize(item);
  if (!n) return false;
  if (!items[n.path] && Object.keys(items).length >= MAX) {
    throw new Error(`购物车最多 ${MAX} 项`);
  }
  const existed = !!items[n.path];
  items[n.path] = { ...(items[n.path] || {}), ...n };
  persist();
  if (!existed) emit();
  return true;
}

export function addMany(list) {
  let added = 0;
  for (const item of list || []) {
    try { if (add(item)) added++; } catch { /* max */ break; }
  }
  return added;
}

export function remove(path) {
  if (!items[path]) return false;
  delete items[path];
  persist();
  emit();
  return true;
}

export function toggle(item) {
  const n = normalize(item);
  if (!n) return false;
  if (items[n.path]) return remove(n.path);
  return add(n);
}

export function clear() {
  items = {};
  persist();
  emit();
}

export function subscribe(fn) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

window.addEventListener('storage', (e) => {
  if (e.key !== KEY) return;
  read();
  emit();
});

export function formatSummary() {
  const d = detail();
  return `${d.count} 项${d.unknownSize ? ' · 含文件夹' : ` · ${d.size} B`}`;
}

export default { list, count, summary, has, get, paths, add, addMany, remove, toggle, clear, subscribe, formatSummary };
