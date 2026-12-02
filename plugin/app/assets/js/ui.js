// UI primitives: icons, toasts, modals, drawers, context menus, job tracker.
import api, { apiUrl } from './api.js';
import { fmtBytes, fmtDuration } from './fmt.js';

export const $ = (sel, root = document) => root.querySelector(sel);
export const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

export function esc(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function icon(name, cls = '') {
  return `<svg class="ic ${cls}" aria-hidden="true"><use href="#i-${name}"/></svg>`;
}

export function toast(message, type = 'info', opts = {}) {
  const root = $('#toast-root');
  if (!root) return null;
  const el = document.createElement('div');
  el.className = `toast ${type}`;
  const ic = type === 'ok' ? 'check' : type === 'bad' ? 'alert-circle' : type === 'warn' ? 'alert' : 'info';
  el.innerHTML = `${icon(ic)}<span class="msg">${esc(message)}</span>${opts.action ? `<a class="btn sm ghost" href="${esc(opts.action.href || '#')}">${esc(opts.action.label)}</a>` : ''}<button aria-label="关闭">${icon('x')}</button>`;
  const remove = () => { el.style.opacity = '0'; el.style.transform = 'translateY(4px)'; setTimeout(() => el.remove(), 180); };
  el.querySelector('button').addEventListener('click', remove);
  root.appendChild(el);
  const ttl = opts.ttl ?? 4200;
  if (ttl > 0) setTimeout(remove, ttl);
  return el;
}

let modalSeq = 0;
export function openModal(opts = {}) {
  const {
    title = '', subtitle = '', body = '', footer = '', size = '',
    onClose = null, onMount = null, closeOnBackdrop = true,
  } = opts;
  const root = document.getElementById('modal-root');
  const wrap = document.createElement('div');
  wrap.className = 'modal-backdrop';
  wrap.innerHTML = `
    <div class="modal ${size}" role="dialog" aria-modal="true">
      <div class="modal-head">
        <div>
          <h3>${esc(title)}</h3>
          ${subtitle ? `<div class="card-sub">${esc(subtitle)}</div>` : ''}
        </div>
        <button class="icon-btn" data-close aria-label="关闭">${icon('x')}</button>
      </div>
      <div class="modal-body">${body}</div>
      ${footer ? `<div class="modal-foot">${footer}</div>` : ''}
    </div>`;
  root.appendChild(wrap);
  const modalEl = wrap.querySelector('.modal');
  const prevFocus = document.activeElement;
  let closed = false;
  const close = () => {
    if (closed) return;
    closed = true;
    document.removeEventListener('keydown', onKey);
    wrap.style.opacity = '0';
    setTimeout(() => wrap.remove(), 120);
    if (prevFocus && prevFocus.focus) prevFocus.focus();
    if (onClose) onClose();
  };
  const onKey = (e) => {
    if (e.key === 'Escape') { e.stopPropagation(); close(); }
  };
  document.addEventListener('keydown', onKey);
  wrap.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', close));
  wrap.addEventListener('mousedown', (e) => { if (closeOnBackdrop && e.target === wrap) close(); });
  const api = {
    el: modalEl,
    wrap,
    body: wrap.querySelector('.modal-body'),
    footer: wrap.querySelector('.modal-foot'),
    close,
    setBody(html) { api.body.innerHTML = html; },
    setFooter(html) { if (api.footer) api.footer.innerHTML = html; },
  };
  const focusable = modalEl.querySelector('input, select, textarea, button.primary, button');
  if (focusable) setTimeout(() => focusable.focus(), 40);
  if (onMount) onMount(api);
  return api;
}

export function confirmDialog(opts = {}) {
  const {
    title = '确认操作', message = '', confirmText = '确定', cancelText = '取消',
    danger = false, requireText = null, extra = '',
  } = opts;
  return new Promise((resolve) => {
    let result = false;
    const body = `
      <p class="small" style="color:var(--text-2);line-height:1.7">${message}</p>
      ${extra}
      ${requireText ? `<div class="field" style="margin-top:14px"><label>请输入 <span class="code-inline">${esc(requireText)}</span> 以确认</label><input class="input" data-confirm-input autocomplete="off"></div>` : ''}
      <div class="field" style="margin-top:14px;color:var(--muted)" id="confirm-error"></div>`;
    const m = openModal({
      title,
      size: 'narrow',
      body,
      footer: `<button class="btn" data-cancel>${esc(cancelText)}</button><button class="btn ${danger ? 'danger' : 'primary'}" data-ok>${esc(confirmText)}</button>`,
      onClose: () => resolve(result),
    });
    const input = m.el.querySelector('[data-confirm-input]');
    const okBtn = m.el.querySelector('[data-ok]');
    const err = m.el.querySelector('#confirm-error');
    const check = () => {
      if (!requireText) return true;
      const ok = (input?.value || '').trim() === requireText;
      err.textContent = ok ? '' : `输入不匹配`;
      return ok;
    };
    m.el.querySelector('[data-cancel]').addEventListener('click', () => m.close());
    okBtn.addEventListener('click', () => {
      if (!check()) { input?.focus(); return; }
      result = true;
      m.close();
    });
    input?.addEventListener('input', check);
    setTimeout(() => input?.focus(), 50);
  });
}

export function openDrawer(opts = {}) {
  const { title = '', subtitle = '', body = '', footer = '', onClose = null, onMount = null } = opts;
  const wrap = document.createElement('div');
  wrap.className = 'drawer-backdrop';
  wrap.innerHTML = `
    <aside class="drawer" role="dialog" aria-modal="true">
      <div class="drawer-head">
        <div><h3>${esc(title)}</h3>${subtitle ? `<div class="card-sub">${esc(subtitle)}</div>` : ''}</div>
        <button class="icon-btn" data-close style="margin-left:auto">${icon('x')}</button>
      </div>
      <div class="drawer-body">${body}</div>
      ${footer ? `<div class="drawer-foot">${footer}</div>` : ''}
    </aside>`;
  document.getElementById('modal-root').appendChild(wrap);
  const close = () => {
    document.removeEventListener('keydown', onKey);
    wrap.style.opacity = '0';
    setTimeout(() => wrap.remove(), 120);
    if (onClose) onClose();
  };
  const onKey = (e) => { if (e.key === 'Escape') close(); };
  document.addEventListener('keydown', onKey);
  wrap.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', close));
  wrap.addEventListener('mousedown', (e) => { if (e.target === wrap) close(); });
  const d = { el: wrap.querySelector('.drawer'), body: wrap.querySelector('.drawer-body'), close };
  if (onMount) onMount(d);
  return d;
}

let menuEl = null;
export function contextMenu(items, x, y) {
  closeContextMenu();
  const el = document.createElement('div');
  el.className = 'dropdown';
  el.style.position = 'fixed';
  el.style.right = 'auto';
  el.style.zIndex = '300';
  el.style.minWidth = '190px';
  el.innerHTML = items.map((it, i) => {
    if (it.divider) return `<div style="height:1px;background:var(--border);margin:5px 6px"></div>`;
    return `<a href="#" data-i="${i}" class="${it.danger ? 'danger' : ''}" style="${it.disabled ? 'opacity:.45;pointer-events:none' : ''}${it.danger ? ';color:var(--bad)' : ''}">${it.icon ? icon(it.icon) : ''}<span>${esc(it.label)}</span></a>`;
  }).join('');
  document.body.appendChild(el);
  menuEl = el;
  const rect = el.getBoundingClientRect();
  const left = Math.min(x, window.innerWidth - rect.width - 10);
  const top = Math.min(y, window.innerHeight - rect.height - 10);
  el.style.left = `${Math.max(8, left)}px`;
  el.style.top = `${Math.max(8, top)}px`;
  el.addEventListener('click', (e) => {
    const a = e.target.closest('a[data-i]');
    if (!a) return;
    e.preventDefault();
    const it = items[Number(a.dataset.i)];
    closeContextMenu();
    if (it && it.action) it.action();
  });
  setTimeout(() => document.addEventListener('mousedown', onDoc), 0);
}
function onDoc(e) {
  if (menuEl && !menuEl.contains(e.target)) closeContextMenu();
}
export function closeContextMenu() {
  if (menuEl) { menuEl.remove(); menuEl = null; document.removeEventListener('mousedown', onDoc); }
}

export async function copyText(text) {
  try {
    await navigator.clipboard.writeText(text);
    toast('已复制到剪贴板', 'ok', { ttl: 1800 });
    return true;
  } catch {
    const ta = document.createElement('textarea');
    ta.value = text;
    document.body.appendChild(ta);
    ta.select();
    try { document.execCommand('copy'); toast('已复制到剪贴板', 'ok', { ttl: 1800 }); } catch { toast('复制失败', 'bad'); }
    ta.remove();
    return false;
  }
}

export function emptyState(title, desc = '', iconName = 'folder', actionHtml = '') {
  return `<div class="empty">${icon(iconName, 'xl')}<b>${esc(title)}</b>${desc ? `<p class="small">${esc(desc)}</p>` : ''}${actionHtml}</div>`;
}

export function skeletonRows(n = 4) {
  return Array.from({ length: n }, (_, i) => `<div class="skeleton" style="height:46px;margin-bottom:8px"></div>`).join('');
}

export function debounce(fn, ms = 250) {
  let t = null;
  return (...args) => {
    clearTimeout(t);
    t = setTimeout(() => fn(...args), ms);
  };
}

/* -------------------- background job tracker -------------------- */
const tracked = new Map();
let panelEl = null;
let pollTimer = null;
const doneListeners = new Set();

export function onJobDone(fn) {
  doneListeners.add(fn);
  return () => doneListeners.delete(fn);
}

export function trackJob(job) {
  if (!job || !job.id) return;
  tracked.set(job.id, { ...job, _notified: false });
  ensurePanel();
  renderJobs();
  schedulePoll(400);
}

export function trackJobs(jobs) {
  (jobs || []).forEach((j) => {
    if (!tracked.has(j.id)) tracked.set(j.id, { ...j, _notified: true });
  });
  ensurePanel();
  renderJobs();
}

function ensurePanel() {
  if (panelEl) return;
  const root = document.getElementById('jobs-panel');
  root.className = 'jobs-panel show';
  root.innerHTML = `
    <div class="jobs-head">${icon('activity')}<span>后台任务</span><button class="icon-btn" data-close>${icon('x')}</button></div>
    <div class="jobs-list" data-list></div>`;
  root.querySelector('[data-close]').addEventListener('click', () => { root.classList.remove('show'); });
  panelEl = root;
}

function renderJobs() {
  if (!panelEl) return;
  const list = panelEl.querySelector('[data-list]');
  const jobs = [...tracked.values()].sort((a, b) => (b.created || 0) - (a.created || 0)).slice(0, 8);
  if (!jobs.length) { panelEl.classList.remove('show'); return; }
  list.innerHTML = jobs.map((j) => {
    const pct = j.status === 'done' ? 100 : Math.max(0, Math.min(99, Math.floor((j.progress || 0))));
    const cls = j.status === 'error' ? 'bad' : j.status === 'done' ? 'ok' : '';
    const statusText = j.status === 'done' ? '完成' : j.status === 'error' ? '失败' : j.status === 'cancelled' ? '已取消' : (j.message || '处理中');
    return `<div class="job-row" data-id="${esc(j.id)}">
      <div class="jt"><span class="dot ${cls}"></span><b>${esc(j.title || j.type || '任务')}</b><span>${esc(statusText)}</span></div>
      <div class="jbar"><i style="width:${pct}%"></i></div>
      <div class="jm"><span>${j.total ? `${j.done || 0}/${j.total}` : ''}</span><span>${j.status === 'done' && j.finished && j.started ? fmtDuration(j.finished - j.started) : ''}</span></div>
      ${j.status === 'done' && j.type === 'zip' ? `<a class="btn sm" href="${esc(apiUrl('jobs.download', { id: j.id }))}">${icon('download')}下载压缩包</a>` : ''}
    </div>`;
  }).join('');
  panelEl.classList.add('show');
}

function schedulePoll(ms) {
  clearTimeout(pollTimer);
  pollTimer = setTimeout(pollJobs, ms);
}

async function pollJobs() {
  const pending = [...tracked.values()].filter((j) => !['done', 'error', 'cancelled'].includes(j.status));
  if (!pending.length) { renderJobs(); return; }
  await Promise.all(pending.map(async (j) => {
    try {
      const { job } = await api.get('jobs.status', { id: j.id });
      const prev = tracked.get(j.id) || {};
      tracked.set(j.id, { ...prev, ...job });
      if (['done', 'error', 'cancelled'].includes(job.status) && !prev._notified && !job._notified) {
        const cur = tracked.get(j.id);
        cur._notified = true;
        if (job.status === 'done') {
          const extra = job.type === 'zip' ? { action: { label: '下载', href: apiUrl('jobs.download', { id: job.id }) } } : {};
          toast(`${job.title || '任务'} 已完成`, 'ok', { ttl: 5000, ...extra });
        } else if (job.status === 'error') {
          toast(`${job.title || '任务'} 失败：${job.error || job.message || ''}`, 'bad', { ttl: 8000 });
        } else {
          toast(`${job.title || '任务'} 已取消`, 'warn');
        }
        doneListeners.forEach((fn) => { try { fn(job); } catch { /* ignore */ } });
      }
      renderJobs();
    } catch {
      /* keep polling */
    }
  }));
  const still = [...tracked.values()].some((j) => !['done', 'error', 'cancelled'].includes(j.status));
  schedulePoll(still ? 900 : 0);
}

export function refreshJobsPanel() {
  if (!panelEl) return;
  panelEl.classList.add('show');
  renderJobs();
  pollJobs();
}

export function bytesCell(n) { return n === null || n === undefined ? '—' : fmtBytes(n); }
