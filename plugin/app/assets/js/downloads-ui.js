// Download center UI: topbar button + badge, drawer panel, full page view.
import * as dl from './downloads.js';
import * as ui from './ui.js';
import * as fmt from './fmt.js';

const FILTERS = [['all', '全部'], ['active', '进行中'], ['done', '已完成'], ['error', '失败']];
const FILTER_KEYS = new Set(FILTERS.map((f) => f[0]));

let initialized = false;
let btn = null;
let badge = null;
let panel = null;
let listEl = null;
let chipsEl = null;
let footEl = null;
let subEl = null;
let filter = 'all';
const seen = new Map();

/* -------------------- helpers -------------------- */

function normalizeFilter(v) {
  const key = String(v || '').toLowerCase();
  return FILTER_KEYS.has(key) ? key : 'all';
}

function isActive(e) { return !!e && (e.status === 'queued' || e.status === 'running'); }
function isFailed(e) { return !!e && (e.status === 'error' || e.status === 'cancelled'); }

function filterEntries(f) {
  const entries = dl.state().entries;
  if (f === 'active') return entries.filter(isActive);
  if (f === 'done') return entries.filter((e) => e.status === 'done');
  if (f === 'error') return entries.filter(isFailed);
  return entries;
}

function counts() {
  const entries = dl.state().entries;
  return {
    all: entries.length,
    active: entries.filter(isActive).length,
    done: entries.filter((e) => e.status === 'done').length,
    error: entries.filter(isFailed).length,
  };
}

function shortName(name) {
  const s = String(name || '打包文件');
  return s.length > 26 ? `${s.slice(0, 25)}…` : s;
}

function rel(v) { return v ? fmt.relTime(v) : '刚刚'; }

function entrySize(e) { return e.size || e.bytes || 0; }

function ttlText(e) {
  if (e.status !== 'done') return '';
  if (e.available === false) return '已过期';
  const cfg = dl.state().config || {};
  const ttlHours = Number(cfg.ttl_hours) || 24;
  const base = e.finished || e.created;
  const expires = e.expires || (base ? base + ttlHours * 3600 : 0);
  if (!expires) return '';
  const left = expires - Date.now() / 1000;
  if (left <= 0) return '已过期';
  if (left < 3600) return `${Math.max(1, Math.round(left / 60))} 分钟后清理`;
  return `${Math.round(left / 3600)} 小时后清理`;
}

function statusPill(e) {
  if (e.status === 'done') return e.available === false ? '<span class="pill muted">已过期</span>' : '<span class="pill ok">已完成</span>';
  if (e.status === 'error') return '<span class="pill bad">失败</span>';
  if (e.status === 'cancelled') return '<span class="pill muted">已取消</span>';
  if (e.status === 'running') return '<span class="pill warn">打包中</span>';
  return '<span class="pill muted">排队中</span>';
}

function progressHtml(e) {
  const pct = Math.max(2, Math.min(100, Math.round(e.progress || 0)));
  return `<div class="dl-progress">
    <span class="bar dl-bar"><i style="width:${pct}%"></i></span>
    <em>${pct}%</em>
    <span class="dl-msg">${ui.esc(e.message || '正在打包…')}</span>
  </div>`;
}

function actionsHtml(e) {
  const id = ui.esc(e.id);
  const act = (name, label, iconName, cls = '') => `<button class="btn sm ${cls}" data-dl-act="${name}" data-id="${id}" title="${label}">${ui.icon(iconName)}<span>${label}</span></button>`;
  if (isActive(e)) return act('cancel', '取消', 'x', 'ghost');
  if (isFailed(e)) return act('retry', '重试', 'restart', 'ghost') + act('delete', '删除', 'trash', 'ghost');
  if (e.status === 'done' && e.available !== false) {
    return act('download', '下载', 'download', 'primary') + act('copy', '链接', 'link', 'ghost') + act('delete', '删除', 'trash', 'ghost');
  }
  return act('delete', '删除', 'trash', 'ghost');
}

function rowHtml(e, compact) {
  const active = isActive(e);
  const done = e.status === 'done';
  const failed = isFailed(e);
  const meta = [];
  if (e.source) meta.push(`<span class="dl-src" title="来源：${ui.esc(e.source)}">${ui.esc(e.source)}</span>`);
  meta.push(`<span>${rel(e.finished || e.created)}</span>`);
  if (entrySize(e)) meta.push(`<span>${fmt.fmtBytes(entrySize(e))}</span>`);
  if (e.count != null) meta.push(`<span>${e.count} 项</span>`);
  const ttl = ttlText(e);
  if (ttl) meta.push(`<span class="dl-ttl">${ttl}</span>`);
  const autoTag = (active || e.status === 'queued') && (e.auto || dl.isPending(e.id))
    ? `<span class="dl-auto">${ui.icon('download')}完成后自动下载</span>`
    : '';
  const extra = [];
  if (failed) extra.push(`<div class="dl-err">${ui.icon('alert-circle')}<span>${ui.esc(e.error || e.message || '打包失败')}</span></div>`);
  else if (done && e.available === false) extra.push(`<div class="dl-hint muted">${ui.icon('clock')}缓存文件已被清理，可重新发起打包</div>`);
  else if (done && e.downloaded) extra.push(`<div class="dl-hint">已下载 ${e.downloaded} 次${e.last_download ? ` · ${rel(e.last_download)}` : ''}</div>`);
  else if (done && compact && e.message) extra.push(`<div class="dl-hint">${ui.esc(e.message)}</div>`);
  return `<div class="dl-row${active ? ' active' : ''}${failed ? ' failed' : ''}${done ? ' done' : ''}" data-dl-id="${ui.esc(e.id)}">
    <div class="dl-icon ${e.kind === 'camera' ? 'camera' : ''}">${ui.icon(e.kind === 'camera' ? 'camera' : 'archive')}</div>
    <div class="dl-main">
      <div class="dl-top"><b title="${ui.esc(e.name)}">${ui.esc(e.name)}</b>${statusPill(e)}</div>
      <div class="dl-meta">${meta.join('<i class="dl-sep">·</i>')}${autoTag}</div>
      ${active ? progressHtml(e) : ''}
      ${extra.join('')}
    </div>
    <div class="dl-acts">${actionsHtml(e)}</div>
  </div>`;
}

function chipsHtml(activeFilter) {
  const c = counts();
  return FILTERS.map(([key, label]) => `<button class="dl-chip ${key === activeFilter ? 'active' : ''}" data-dl-filter="${key}">${label}<span>${c[key] || 0}</span></button>`).join('');
}

function statsHtml() {
  const s = dl.state();
  const st = s.stats || {};
  const count = st.count != null ? st.count : s.entries.length;
  const total = st.total_bytes != null ? st.total_bytes : s.entries.reduce((a, e) => a + entrySize(e), 0);
  const free = s.disk ? s.disk.free : null;
  const ttl = s.config ? s.config.ttl_hours : null;
  const maxGb = s.config ? s.config.max_gb : null;
  const parts = [`共 ${count} 个`, fmt.fmtBytes(total)];
  if (free != null) parts.push(`缓存盘剩余 ${fmt.fmtBytes(free)}`);
  if (ttl || maxGb) parts.push(`保留 ${ttl || 24} 小时 · 上限 ${maxGb || 20} GB`);
  return `<div class="dl-stats">${parts.map((p) => `<span>${ui.esc(p)}</span>`).join('<i class="dl-sep">·</i>')}</div>`;
}

function footerHtml() {
  const pending = dl.pendingCount();
  return `<div class="dl-foot-row">${statsHtml()}</div>
    ${pending ? `<div class="dl-pending-note"><span class="spinner"></span>${pending} 项完成后自动下载</div>` : ''}
    <div class="dl-foot-acts">
      <a class="btn sm ghost" href="#/downloads" data-dl-page>${ui.icon('list')}全部记录</a>
      <button class="btn sm ghost" data-dl-clear ${counts().done ? '' : 'disabled'}>${ui.icon('trash')}清理已完成</button>
    </div>`;
}

/* -------------------- shared actions -------------------- */

async function clearFinished() {
  const n = counts().done;
  if (!n) { ui.toast('没有可清理的已完成记录', 'info'); return; }
  const ok = await ui.confirmDialog({
    title: '清理已完成',
    message: `将删除 ${n} 个已完成记录的缓存 ZIP 和注册信息，进行中的打包任务会保留。`,
    confirmText: '清理',
    danger: true,
  });
  if (!ok) return;
  try {
    const res = await dl.clearFinished();
    ui.toast(res && res.cleared ? `已清理 ${res.cleared} 个记录` : '已清理已完成记录', 'ok');
  } catch (e) { ui.toast(e.message || '清理失败', 'bad'); }
}

async function handleAction(e) {
  const button = e.target.closest('[data-dl-act]');
  if (!button) return false;
  e.preventDefault();
  const action = button.dataset.dlAct;
  const id = button.dataset.id;
  const entry = dl.state().entries.find((x) => String(x.id) === String(id));
  button.disabled = true;
  try {
    if (action === 'download') {
      dl.triggerDownload(id);
      ui.toast('已开始下载', 'ok');
    } else if (action === 'copy') {
      await ui.copyText(dl.downloadUrl(id));
    } else if (action === 'cancel') {
      await dl.cancel(id);
      ui.toast('已取消打包', 'ok');
    } else if (action === 'retry') {
      await dl.retry(id);
      ui.toast('已重新加入打包队列', 'ok');
    } else if (action === 'delete') {
      const ok = await ui.confirmDialog({
        title: '删除下载记录',
        message: `将删除「${ui.esc(entry ? entry.name : '该记录')}」的缓存 ZIP 与记录，是否继续？`,
        confirmText: '删除',
        danger: true,
      });
      if (!ok) return true;
      const res = await dl.remove(id);
      ui.toast(res && res.freed ? `已删除，释放 ${fmt.fmtBytes(res.freed)}` : '已删除记录', 'ok');
    }
  } catch (err) {
    ui.toast(err.message || '操作失败', 'bad');
  } finally {
    button.disabled = false;
  }
  return true;
}

/* -------------------- drawer panel -------------------- */

function shell() {
  return `<div class="cart-backdrop dl-backdrop" data-dl-close></div>
    <aside class="cart-drawer dl-drawer" role="dialog" aria-label="下载中心">
      <header class="cart-head">
        <div><h3>下载中心</h3><sub data-dl-sub>加载中…</sub></div>
        <div class="dl-head-acts">
          <button class="icon-btn" data-dl-refresh title="刷新列表">${ui.icon('refresh')}</button>
          <button class="icon-btn" data-dl-close title="关闭">${ui.icon('x')}</button>
        </div>
      </header>
      <div class="dl-chips" data-dl-chips></div>
      <div class="cart-body dl-body" data-dl-list></div>
      <footer class="cart-foot dl-foot" data-dl-foot></footer>
    </aside>`;
}

function panelOpen() { return !!(panel && !panel.hidden); }

function renderPanel() {
  if (!panel || !panelOpen()) return;
  const s = dl.state();
  const c = counts();
  if (subEl) {
    subEl.textContent = s.error
      ? '刷新失败，显示上次结果'
      : s.loaded
        ? (c.active ? `${c.active} 项正在打包 · 完成后自动下载` : '文件夹、购物车与监控打包统一管理')
        : '加载中…';
    subEl.classList.toggle('warn', !!s.error);
  }
  if (chipsEl) chipsEl.innerHTML = chipsHtml(filter);
  if (listEl) renderList(listEl, { filter, compact: true });
  if (footEl) footEl.innerHTML = footerHtml();
}

async function onPanelClick(e) {
  if (e.target.closest('[data-dl-close]')) { closeCenter(); return; }
  if (e.target.closest('[data-dl-page]')) { closeCenter(); return; }
  if (e.target.closest('[data-dl-refresh]')) { dl.refresh(true).catch(() => {}); return; }
  if (e.target.closest('[data-dl-clear]')) { await clearFinished(); return; }
  const chip = e.target.closest('[data-dl-filter]');
  if (chip) { filter = normalizeFilter(chip.dataset.dlFilter); renderPanel(); return; }
  await handleAction(e);
}

function closeCenter() {
  if (!panel) return;
  panel.classList.remove('show');
  panel.hidden = true;
}

export function openCenter(f = 'all') {
  if (!initialized) initDownloadsUI();
  if (!panel) return;
  filter = normalizeFilter(f);
  panel.hidden = false;
  panel.classList.add('show');
  renderPanel();
  dl.refresh(true).catch(() => {});
}

/* -------------------- public: list rendering -------------------- */

function emptyFor(f) {
  if (f === 'active') return ['没有进行中的打包', '选择文件夹下载、购物车批量下载或监控“下载整天”后会在这里显示进度'];
  if (f === 'done') return ['没有已完成的下载', '打包完成后会自动下载，也可以在这里重新下载或复制链接'];
  if (f === 'error') return ['没有失败的记录', '打包失败的任务可以在这里重试'];
  return ['下载中心是空的', '文件夹、购物车与监控录像的打包任务都会出现在这里，完成后自动下载'];
}

export function renderList(container, opts = {}) {
  if (!container) return;
  const { filter: f = 'all', compact = false } = opts;
  const key = normalizeFilter(f);
  container.classList.toggle('compact', !!compact);
  container.classList.toggle('dl-list', !compact);
  const s = dl.state();
  if (!s.loaded && s.loading) {
    container.innerHTML = ui.skeletonRows(compact ? 3 : 5);
    return;
  }
  if (!s.loaded && s.error) {
    container.innerHTML = ui.emptyState('无法加载下载记录', s.error, 'alert-circle', `<button class="btn sm ghost" data-dl-refresh>${ui.icon('refresh')}重试</button>`);
    return;
  }
  const rows = filterEntries(key);
  if (!rows.length) {
    const [title, desc] = emptyFor(key);
    const action = key === 'all' && !compact ? `<a class="btn sm ghost" href="#/files">${ui.icon('folder')}前往文件</a>` : '';
    container.innerHTML = ui.emptyState(title, desc, 'download', action);
    return;
  }
  container.innerHTML = rows.map((e) => rowHtml(e, !!compact)).join('');
}

/* -------------------- public: page mount -------------------- */

function pageShell() {
  return `<div class="dl-page">
    <div class="card">
      <div class="card-head">
        <div><div class="card-title">${ui.icon('download')}下载中心</div><div class="card-sub">文件夹、购物车与监控录像的打包结果，完成后自动下载</div></div>
        <div class="card-actions">
          <button class="btn sm ghost" data-dl-refresh>${ui.icon('refresh')}刷新</button>
          <button class="btn sm ghost" data-dl-clear>${ui.icon('trash')}清理已完成</button>
        </div>
      </div>
      <div class="dl-chips" data-dl-chips></div>
      <div class="dl-list" data-dl-list></div>
      <div class="dl-foot dl-page-foot" data-dl-foot></div>
    </div>
    <div class="card mt-16">
      <div class="card-head"><div><div class="card-title">${ui.icon('info')}关于打包下载</div></div></div>
      <p class="small muted dl-about" data-dl-about>正在读取配置…</p>
    </div>
  </div>`;
}

export async function mountPage(view, ctx = {}) {
  view.innerHTML = pageShell();
  const chips = view.querySelector('[data-dl-chips]');
  const list = view.querySelector('[data-dl-list]');
  const foot = view.querySelector('[data-dl-foot]');
  const about = view.querySelector('[data-dl-about]');
  let f = normalizeFilter(new URLSearchParams(location.search).get('dlfilter') || 'all');

  const render = () => {
    const s = dl.state();
    if (chips) chips.innerHTML = chipsHtml(f);
    renderList(list, { filter: f, compact: false });
    if (foot) foot.innerHTML = footerHtml();
    if (about) {
      const ttl = s.config ? s.config.ttl_hours : 24;
      const maxGb = s.config ? s.config.max_gb : 20;
      const free = s.disk && s.disk.free != null ? `当前缓存盘剩余 ${fmt.fmtBytes(s.disk.free)}。` : '';
      about.innerHTML = `文件夹、多个选中项与监控“下载整天”会交给后台打包，完成后本页与右上角下载按钮会自动开始下载；同一内容重复点击会复用已生成的 ZIP，不会重复打包。<br><br>记录与缓存 ZIP 保留 ${ttl} 小时、占用上限 ${maxGb} GB，超期或超额时自动清理最旧文件。${free}打包中可取消，失败可重试，记录可删除。`;
    }
  };

  const onClick = async (e) => {
    if (e.target.closest('[data-dl-refresh]')) { dl.refresh(true).catch(() => {}); return; }
    if (e.target.closest('[data-dl-clear]')) { await clearFinished(); return; }
    const chip = e.target.closest('[data-dl-filter]');
    if (chip) { f = normalizeFilter(chip.dataset.dlFilter); render(); return; }
    await handleAction(e);
  };

  view.addEventListener('click', onClick);
  const unsub = dl.subscribe(render);
  render();
  dl.beginPolling();
  dl.refresh(true).catch(() => {});
  return {
    destroy() {
      unsub();
      view.removeEventListener('click', onClick);
    },
    refresh() { return dl.refresh(true); },
  };
}

/* -------------------- badge + events -------------------- */

function updateBadge() {
  if (!badge) return;
  const n = counts().active + dl.pendingCount();
  badge.textContent = String(n > 99 ? '99+' : n);
  badge.hidden = n === 0;
  if (btn) btn.classList.toggle('has-dl', n > 0);
}

function detectTransitions() {
  const entries = dl.state().entries;
  for (const e of entries) {
    const id = String(e.id);
    const prev = seen.get(id);
    seen.set(id, e.status);
    if (!prev || prev === e.status) continue;
    if (e.status === 'done' && !e.auto) {
      ui.toast(`「${shortName(e.name)}」打包完成`, 'ok', { ttl: 5500, action: { label: '下载中心', href: '#/downloads' } });
    } else if (e.status === 'error') {
      ui.toast(`「${shortName(e.name)}」打包失败`, 'bad');
    }
  }
  if (seen.size > 400) {
    const ids = new Set(entries.map((e) => String(e.id)));
    for (const key of seen.keys()) if (!ids.has(key)) seen.delete(key);
  }
}

function onStore(evt) {
  if (evt && evt.type === 'auto' && evt.entry) {
    seen.set(String(evt.entry.id), 'done');
    ui.toast(`「${shortName(evt.entry.name)}」已就绪，正在开始下载`, 'ok', {
      ttl: 7000,
      action: { label: '下载中心', href: '#/downloads' },
    });
  } else {
    detectTransitions();
  }
  updateBadge();
  renderPanel();
}

/* -------------------- init -------------------- */

export function initDownloadsUI() {
  if (initialized) return;
  initialized = true;
  btn = document.getElementById('dl-btn');
  badge = document.getElementById('dl-badge');
  panel = document.getElementById('dl-panel');
  if (!panel) {
    panel = document.createElement('div');
    panel.id = 'dl-panel';
    document.body.appendChild(panel);
  }
  panel.hidden = true;
  panel.innerHTML = shell();
  listEl = panel.querySelector('[data-dl-list]');
  chipsEl = panel.querySelector('[data-dl-chips]');
  footEl = panel.querySelector('[data-dl-foot]');
  subEl = panel.querySelector('[data-dl-sub]');
  panel.addEventListener('click', onPanelClick);
  if (btn) btn.addEventListener('click', () => { if (panelOpen()) closeCenter(); else openCenter(filter); });
  document.addEventListener('keydown', (e) => { if (e.key === 'Escape' && panelOpen()) closeCenter(); });
  dl.subscribe(onStore);
  updateBadge();
  dl.beginPolling();
  const q = new URLSearchParams(location.search);
  if (q.get('dl') === '1') openCenter(q.get('dlfilter') || 'all');
}

export default {
  initDownloadsUI,
  openCenter,
  renderList,
  mountPage,
};
