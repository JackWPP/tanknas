// TankNAS console shell: theme, router, page lifecycle, global chrome.
import api from './api.js';
import * as ui from './ui.js';
import { initCartUI } from './cart-ui.js';
import { initDownloadsUI } from './downloads-ui.js';
import * as fmt from './fmt.js';

const ROUTES = {
  dashboard: { title: '概览', sub: '系统状态与资源总览', load: () => import('./pages/dashboard.js') },
  storage: { title: '存储', sub: '阵列、磁盘与共享', load: () => import('./pages/storage.js') },
  files: { title: '文件', sub: '浏览与管理 NAS 文件', load: () => import('./pages/files.js') },
  downloads: { title: '下载', sub: '打包下载与传输记录', load: () => import('./pages/downloads.js') },
  cloud: { title: '网盘备份', sub: '照片增量备份到百度 / 夸克', load: () => import('./pages/cloud.js') },
  campus: { title: '校园网', sub: '深澜 Srun 认证与断网自动重连', load: () => import('./pages/campus.js') },
  media: { title: '媒体', sub: '照片、RAW 与视频', load: () => import('./pages/media.js') },
  camera: { title: '监控', sub: '摄像头录像时间轴与回放', load: () => import('./pages/camera.js') },
  apps: { title: '应用', sub: 'Docker 容器与应用', load: () => import('./pages/apps.js') },
  devices: { title: '设备', sub: '局域网设备 · 远程开机 · VNC', load: () => import('./pages/devices.js') },
  users: { title: '用户', sub: '账户与共享访问', load: () => import('./pages/users.js') },
  system: { title: '系统', sub: '硬件、网络、日志与电源', load: () => import('./pages/system.js') },
  settings: { title: '设置', sub: '控制台偏好与维护', load: () => import('./pages/settings.js') },
};

const THEME_KEY = 'tn-theme';
let boot = null;
let currentPage = null;
let currentRoute = null;
let routeSeq = 0;
let refreshFn = null;
let notificationsTimer = null;
let bellCount = 0;

const view = document.getElementById('view');

const ctx = {
  api,
  fmt,
  ui,
  icon: ui.icon,
  esc: ui.esc,
  toast: ui.toast,
  confirm: ui.confirmDialog,
  modal: ui.openModal,
  drawer: ui.openDrawer,
  trackJob: ui.trackJob,
  onJobDone: ui.onJobDone,
  navigate(path) { location.hash = path.startsWith('#') ? path : `#/${path}`; },
  reload: () => refreshPage(),
  setTitle(title, sub) {
    document.getElementById('page-title').textContent = title;
    document.getElementById('page-sub').textContent = sub || '';
    document.title = `${title} · TankNAS`;
  },
  setTopActions(html) {
    const el = document.getElementById('top-actions');
    el.innerHTML = html || '';
    return el;
  },
  setSidebarStorage: updateSidebarStorage,
  updateBell: setBellCount,
  refreshBell,
  openNotifications: openNotificationsDrawer,
  copy: ui.copyText,
  boot: () => boot,
  setTheme: (t) => applyTheme(t, true),
  getTheme: () => localStorage.getItem(THEME_KEY) || 'auto',
};

/* -------------------- theme -------------------- */
function preferredTheme() {
  const saved = localStorage.getItem(THEME_KEY);
  if (saved === 'light' || saved === 'dark') return saved;
  return window.matchMedia('(prefers-color-scheme: light)').matches ? 'light' : 'dark';
}

function applyTheme(theme, explicit = false) {
  const value = theme === 'auto' ? preferredTheme() : theme;
  document.body.dataset.theme = value;
  document.documentElement.style.colorScheme = value;
  localStorage.setItem(THEME_KEY, explicit ? theme : (localStorage.getItem(THEME_KEY) || 'auto'));
  const btn = document.getElementById('theme-btn');
  if (btn) {
    btn.innerHTML = ui.icon(value === 'dark' ? 'sun' : 'moon');
    btn.title = value === 'dark' ? '切换到浅色' : '切换到深色';
  }
  window.dispatchEvent(new CustomEvent('tn:theme', { detail: { theme: value } }));
}

function toggleTheme() {
  const cur = document.body.dataset.theme === 'dark' ? 'light' : 'dark';
  localStorage.setItem(THEME_KEY, cur);
  applyTheme(cur, true);
}

/* -------------------- sidebar / chrome -------------------- */
function setupChrome() {
  document.getElementById('menu-btn').addEventListener('click', () => {
    document.getElementById('sidebar').classList.add('open');
    document.getElementById('scrim').classList.add('show');
  });
  document.getElementById('scrim').addEventListener('click', closeSidebar);
  document.querySelectorAll('#nav a').forEach((a) => a.addEventListener('click', closeSidebar));

  document.getElementById('theme-btn').addEventListener('click', toggleTheme);

  const userBtn = document.getElementById('user-btn');
  const userMenu = document.getElementById('user-menu');
  userBtn.addEventListener('click', (e) => {
    e.stopPropagation();
    userMenu.hidden = !userMenu.hidden;
  });
  document.addEventListener('click', (e) => {
    if (!userMenu.hidden && !userMenu.contains(e.target)) userMenu.hidden = true;
  });

  document.getElementById('refresh-btn').addEventListener('click', () => refreshPage());
  document.getElementById('bell-btn').addEventListener('click', () => openNotificationsDrawer());

  // global keyboard shortcuts
  document.addEventListener('keydown', (e) => {
    if (e.target.matches('input, textarea, select')) return;
    if (e.key === 'r' && !e.metaKey && !e.ctrlKey && !e.altKey) { e.preventDefault(); refreshPage(); }
  });
}

function closeSidebar() {
  document.getElementById('sidebar').classList.remove('open');
  document.getElementById('scrim').classList.remove('show');
}

function setUser(user) {
  const name = user || 'root';
  document.getElementById('user-name').textContent = name;
  document.getElementById('user-btn').textContent = name.slice(0, 1).toUpperCase();
}

function updateSidebarStorage(array) {
  if (!array) return;
  const pct = Math.max(0, Math.min(100, Number(array.used_pct) || 0));
  const bar = document.getElementById('side-bar');
  const wrap = bar?.parentElement;
  document.getElementById('side-pct').textContent = `${pct.toFixed(1)}%`;
  bar.style.width = `${pct}%`;
  if (wrap) {
    wrap.classList.remove('ok', 'warn', 'bad');
    wrap.classList.add(pct >= 90 ? 'bad' : pct >= 85 ? 'warn' : 'ok');
  }
  document.getElementById('side-used').textContent = `${fmt.fmtBytes(array.used)} 已用`;
  document.getElementById('side-free').textContent = `${fmt.fmtBytes(array.free)} 可用`;
}

async function refreshSidebarStorage() {
  try {
    const data = await api.get('storage');
    updateSidebarStorage(data.array);
  } catch { /* ignore */ }
}

function setBellCount(n) {
  bellCount = Number(n) || 0;
  const badge = document.getElementById('bell-badge');
  if (!badge) return;
  if (bellCount > 0) { badge.hidden = false; badge.textContent = bellCount > 99 ? '99+' : String(bellCount); } else { badge.hidden = true; }
}

async function refreshBell() {
  try {
    const data = await api.get('notifications');
    setBellCount(data.count);
  } catch { /* ignore */ }
}

/* -------------------- notifications drawer -------------------- */
async function openNotificationsDrawer() {
  const d = ui.openDrawer({ title: '通知中心', subtitle: '来自 Unraid 的系统通知', body: `<div class="skeleton" style="height:80px"></div>` });
  const render = (data) => {
    const items = [...(data.unread || [])];
    d.body.innerHTML = `
      <div class="spread mb-12">
        <div class="row-flex"><span class="pill ${data.alert_count ? 'bad' : 'muted'}">${data.count} 条未读</span>${data.alert_count ? `<span class="pill bad">${data.alert_count} 条告警</span>` : ''}</div>
        <div class="row-flex">${items.length ? `<button class="btn sm" data-readall>${ui.icon('check')}全部标记已读</button>` : ''}</div>
      </div>
      <div class="alert-list" data-list>${items.length ? items.map((n) => `
        <div class="alert-item ${n.importance === 'alert' ? 'critical' : n.importance === 'warning' ? 'warning' : 'info'}">
          ${ui.icon(n.importance === 'alert' ? 'alert' : n.importance === 'warning' ? 'alert-circle' : 'info')}
          <div style="flex:1;min-width:0">
            <b>${ui.esc(n.subject || n.event || '通知')}</b>
            <p>${ui.esc(n.description || '')}</p>
            <div class="row-flex mt-8"><small class="muted">${fmt.relTime(n.timestamp)}</small><button class="btn sm ghost" data-read="${ui.esc(n.file)}">标记已读</button></div>
          </div>
        </div>`).join('') : ui.emptyState('暂无未读通知', '系统通知会显示在这里', 'bell')}</div>
      <div class="section-title">历史通知</div>
      <div class="list-clean">${(data.archive || []).slice(0, 20).map((n) => `
        <div class="list-row"><span class="dot ${n.importance === 'alert' ? 'bad' : n.importance === 'warning' ? 'warn' : ''}"></span>
          <div class="grow"><b>${ui.esc(n.subject || n.event || '')}</b><small>${ui.esc(n.description || '')} · ${fmt.relTime(n.timestamp)}</small></div>
        </div>`).join('') || `<div class="muted small" style="padding:8px">暂无历史通知</div>`}</div>`;
    d.body.querySelectorAll('[data-read]').forEach((b) => b.addEventListener('click', async () => {
      try {
        await api.post('notifications.read', { file: b.dataset.read });
        ui.toast('已标记为已读', 'ok');
        const fresh = await api.get('notifications');
        setBellCount(fresh.count);
        render(fresh);
      } catch (e) { ui.toast(e.message || '操作失败', 'bad'); }
    }));
    const readAll = d.body.querySelector('[data-readall]');
    if (readAll) readAll.addEventListener('click', async () => {
      readAll.disabled = true;
      for (const n of items) {
        try { await api.post('notifications.read', { file: n.file }); } catch { /* ignore */ }
      }
      const fresh = await api.get('notifications');
      setBellCount(fresh.count);
      render(fresh);
      ui.toast('通知已全部标记为已读', 'ok');
    });
  };
  try {
    render(await api.get('notifications'));
  } catch (e) {
    d.body.innerHTML = ui.emptyState('无法读取通知', e.message || '', 'alert-circle');
  }
}

/* -------------------- router -------------------- */
function parseHash() {
  let raw = location.hash.replace(/^#\/?/, '');
  if (!raw) raw = 'dashboard';
  const [path, query] = raw.split('?');
  const name = path || 'dashboard';
  const params = Object.fromEntries(new URLSearchParams(query || ''));
  return { name, params };
}

function setActiveNav(name) {
  document.querySelectorAll('#nav a').forEach((a) => a.classList.toggle('active', a.dataset.route === name));
}

async function handleRoute() {
  const seq = ++routeSeq;
  const route = parseHash();
  const def = ROUTES[route.name];
  if (!def) {
    location.hash = '#/dashboard';
    return;
  }
  if (currentPage?.destroy) {
    try { currentPage.destroy(); } catch { /* ignore */ }
  }
  currentPage = null;
  currentRoute = route.name;
  refreshFn = null;
  setActiveNav(route.name);
  ctx.setTitle(def.title, def.sub);
  ctx.setTopActions('');
  view.innerHTML = `<div class="boot-loading"><span class="spinner"></span><p>正在加载${def.title}…</p></div>`;
  window.scrollTo({ top: 0, behavior: 'instant' });
  try {
    const mod = await def.load();
    if (seq !== routeSeq) return;
    view.innerHTML = '';
    const page = await mod.mount(view, { ...ctx, params: route.params, route: route.name });
    if (seq !== routeSeq) { page?.destroy?.(); return; }
    currentPage = page || null;
  } catch (e) {
    if (e?.name === 'AuthError') return;
    console.error(e);
    if (seq !== routeSeq) return;
    view.innerHTML = `<div class="card"><div class="card-body">${ui.emptyState('页面加载失败', e?.message || String(e), 'alert-circle', `<button class="btn mt-12" onclick="location.reload()">重新加载</button>`)}</div></div>`;
  }
}

async function refreshPage() {
  const btn = document.getElementById('refresh-btn');
  btn?.classList.add('active');
  setTimeout(() => btn?.classList.remove('active'), 450);
  if (currentPage?.refresh) {
    try { await currentPage.refresh(); } catch (e) { if (e?.name !== 'AuthError') ui.toast(e.message || '刷新失败', 'bad'); }
  } else {
    await handleRoute();
  }
}

/* -------------------- boot -------------------- */
function showBootError(err) {
  view.innerHTML = `
    <div class="card" style="max-width:640px;margin:40px auto">
      <div class="card-body">
        ${ui.emptyState('控制台暂时不可用', err?.message || '无法连接到 TankNAS 后端', 'alert-circle', `
          <div class="row-flex mt-16">
            <button class="btn primary" onclick="location.reload()">重新加载</button>
            <a class="btn" href="/Main">返回 Unraid</a>
          </div>`)}
        <div class="banner" style="margin-top:16px;font-size:12px;color:var(--muted);text-align:center">如果问题持续，请检查 Unraid 日志中的 <span class="code-inline">tanknas</span> 相关记录。</div>
      </div>
    </div>`;
}

function showAuthOverlay() {
  const existing = document.getElementById('auth-overlay');
  if (existing) return;
  const el = document.createElement('div');
  el.id = 'auth-overlay';
  el.className = 'modal-backdrop';
  el.innerHTML = `
    <div class="modal narrow">
      <div class="modal-body" style="text-align:center;padding:34px 26px">
        <div style="width:52px;height:52px;border-radius:14px;background:var(--primary-weak);color:var(--primary);display:grid;place-items:center;margin:0 auto 14px">${ui.icon('lock', 'lg')}</div>
        <h3>登录已过期</h3>
        <p class="muted small mt-8">为保护 NAS，请重新登录 Unraid 后继续使用控制台。</p>
        <div class="row-flex mt-16" style="justify-content:center">
          <a class="btn primary" href="/login">重新登录</a>
          <a class="btn" href="/Main">返回 Unraid</a>
        </div>
      </div>
    </div>`;
  document.getElementById('modal-root').appendChild(el);
}

async function bootApp() {
  const qs = new URLSearchParams(location.search);
  const forcedTheme = qs.get('theme');
  applyTheme(forcedTheme === 'light' || forcedTheme === 'dark' ? forcedTheme : (localStorage.getItem(THEME_KEY) || 'auto'), !!forcedTheme);
  setupChrome();
  initCartUI();
  initDownloadsUI();
  api.setAuthLostHandler(showAuthOverlay);
  try {
    boot = await api.loadBootstrap();
  } catch (e) {
    showBootError(e);
    return;
  }
  setUser(boot.user);
  document.getElementById('brand-sub').textContent = `UNRAID ${boot.unraid?.version || ''}`.trim();
  document.getElementById('side-meta').textContent = `v${boot.version} · ${boot.hostname || ''}`;
  refreshSidebarStorage();
  refreshBell();
  notificationsTimer = setInterval(refreshBell, 60000);
  window.addEventListener('hashchange', handleRoute);
  if (!location.hash) location.hash = '#/dashboard';
  await handleRoute();
}

bootApp();
