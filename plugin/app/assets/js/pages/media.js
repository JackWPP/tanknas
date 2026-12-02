// Media library: multi-level folder tree, date filters, folder cards, lightbox.
import api, { apiUrl } from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';
import * as cart from '../cart.js';
import * as transfers from '../transfers.js';
import { openCart } from '../cart-ui.js';

const ROOT = '/mnt/user';

export async function mount(root, ctx) {
  const p = ctx.params || {};
  const state = {
    kind: ['all', 'image', 'raw', 'video'].includes(p.kind) ? p.kind : 'all',
    dir: typeof p.dir === 'string' && p.dir.startsWith(ROOT + '/') ? p.dir : '',
    q: typeof p.q === 'string' ? p.q : '',
    from: Math.max(0, Number(p.from) || 0),
    to: Math.max(0, Number(p.to) || 0),
    sort: ['taken_desc', 'taken_asc', 'name_asc', 'size_desc'].includes(p.sort) ? p.sort : 'taken_desc',
  };
  let status = null;
  let treeRoot = [];
  const treeCache = new Map();
  const treePromises = new Map();
  let expanded = new Set();
  try {
    for (const x of JSON.parse(localStorage.getItem('tn-media-tree-open') || '[]')) {
      if (typeof x === 'string' && x.startsWith(ROOT)) expanded.add(x);
    }
  } catch { /* ignore */ }
  const dateYears = new Set();

  let folderInfo = null;
  let breadcrumb = [{ path: ROOT, name: '全部媒体', total: 0 }];
  let facets = null;
  let childFolders = [];
  let items = [];
  let total = 0;
  let hasMore = false;
  let cursor = '';
  let loading = false;
  let loadToken = 0;
  let facetsToken = 0;
  let scanTimer = null;
  let observer = null;
  let lightbox = null;
  let offCart = null;
  let offJob = null;
  let sideTab = 'folder';
  let selectMode = false;
  let ensureActiveVisible = true;

  let lastKey = '';
  let lastGrid = null;
  let lastGroupCountEl = null;
  let lastGroupCount = 0;
  let lastGroupTotal = 0;

  root.innerHTML = `
    <div class="page-bar media-toolbar">
      <div class="media-summary" id="media-summary"><div class="skeleton" style="height:30px;width:260px"></div></div>
      <div class="spacer"></div>
      <button class="icon-btn mobile-only" id="media-side-toggle" title="浏览">${ui.icon('list')}</button>
      <input class="input sm" id="media-search" placeholder="搜索文件名">
      <button class="btn sm ghost" id="media-select">选择</button>
      <button class="btn sm ghost" id="media-select-all" hidden>全选本页</button>
      <select class="select sm" id="media-sort" title="排序">
        <option value="taken_desc">最新拍摄</option>
        <option value="taken_asc">最早拍摄</option>
        <option value="name_asc">文件名</option>
        <option value="size_desc">大小</option>
      </select>
      <button class="btn sm" id="media-upload">${ui.icon('upload')}上传</button>
      <button class="btn sm" id="media-scan">${ui.icon('sync')}更新索引</button>
      <button class="btn sm ghost" id="media-rebuild">${ui.icon('refresh')}重建</button>
      <a class="btn sm ghost" href="#/files">${ui.icon('folder')}文件管理</a>
    </div>
    <input type="file" id="media-file-input" accept="image/*,video/*,audio/*" multiple hidden>
    <div id="media-banner"></div>
    <div class="media-crumbs" id="media-crumbs"></div>
    <div class="media-chips" id="media-chips"></div>
    <div class="media-layout">
      <aside class="media-side" id="media-side"></aside>
      <section class="media-main">
        <div id="media-folder-head"></div>
        <div id="media-datebar"></div>
        <div id="media-folder-cards"></div>
        <div id="media-groups"></div>
        <div id="media-empty"></div>
        <div id="media-sentinel" class="media-sentinel"></div>
        <div id="media-loading" class="media-loading" hidden><span class="spinner"></span>&nbsp;加载中…</div>
      </section>
    </div>`;

  const el = (id) => root.querySelector(`#${id}`);
  const groups = el('media-groups');

  /* -------------------- date helpers -------------------- */
  const dayStart = (y, m, d) => Math.floor(new Date(y, m, d, 0, 0, 0, 0).getTime() / 1000);
  const dayEnd = (y, m, d) => Math.floor(new Date(y, m, d, 23, 59, 59, 0).getTime() / 1000);
  const ymdInput = (ts) => {
    const d = new Date((Number(ts) || 0) * 1000);
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  };
  const makeRange = (from, to) => ({ from, to });
  const quickRange = (key) => {
    const now = new Date();
    const y = now.getFullYear();
    const m = now.getMonth();
    const d = now.getDate();
    if (key === 'today') return makeRange(dayStart(y, m, d), dayEnd(y, m, d));
    if (key === '7') return makeRange(dayStart(y, m, d - 6), dayEnd(y, m, d));
    if (key === '30') return makeRange(dayStart(y, m, d - 29), dayEnd(y, m, d));
    if (key === 'month') return makeRange(dayStart(y, m, 1), dayEnd(y, m, new Date(y, m + 1, 0).getDate()));
    if (key === 'year') return makeRange(dayStart(y, 0, 1), dayEnd(y, 11, 31));
    if (key === 'lastyear') return makeRange(dayStart(y - 1, 0, 1), dayEnd(y - 1, 11, 31));
    return makeRange(0, 0);
  };
  const dateSelection = () => {
    if (!state.from || !state.to) return null;
    const f = new Date(state.from * 1000);
    const t = new Date(state.to * 1000);
    const y = f.getFullYear();
    if (state.from === dayStart(y, 0, 1) && state.to === dayEnd(y, 11, 31)) return { type: 'year', year: y };
    const m = f.getMonth();
    if (f.getFullYear() === t.getFullYear() && m === t.getMonth()
      && state.from === dayStart(y, m, 1)
      && state.to === dayEnd(y, m, new Date(y, m + 1, 0).getDate())) {
      return { type: 'month', year: y, month: m + 1 };
    }
    const d = f.getDate();
    if (state.from === dayStart(y, m, d) && state.to === dayEnd(y, m, d)) {
      return { type: 'day', year: y, month: m + 1, day: d };
    }
    return null;
  };
  const dateRangeLabel = () => {
    const sel = dateSelection();
    if (!sel) {
      if (!state.from && !state.to) return '全部时间';
      return `${state.from ? fmt.fmtDate(state.from) : '…'} ~ ${state.to ? fmt.fmtDate(state.to) : '…'}`;
    }
    if (sel.type === 'year') return `${sel.year}年`;
    if (sel.type === 'month') return `${sel.year}年${sel.month}月`;
    return `${sel.year}-${String(sel.month).padStart(2, '0')}-${String(sel.day).padStart(2, '0')}`;
  };
  const groupMode = () => (state.from && state.to && state.to - state.from <= 62 * 86400 ? 'day' : 'month');
  const groupKey = (ts) => {
    const d = new Date((Number(ts) || 0) * 1000);
    return groupMode() === 'day'
      ? `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
      : `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
  };
  const groupLabel = (ts) => {
    const d = new Date((Number(ts) || 0) * 1000);
    const week = ['周日', '周一', '周二', '周三', '周四', '周五', '周六'][d.getDay()];
    return groupMode() === 'day'
      ? `${d.getFullYear()}年${d.getMonth() + 1}月${d.getDate()}日 · ${week}`
      : `${d.getFullYear()}年${d.getMonth() + 1}月`;
  };
  const groupFacetCount = (key) => {
    if (!facets) return 0;
    if (groupMode() === 'day') {
      const d = new Date(key + 'T00:00:00');
      const ymd = d.getFullYear() * 10000 + (d.getMonth() + 1) * 100 + d.getDate();
      const row = (facets.days || []).find((x) => x.date === ymd);
      return row ? Number(row.count) : 0;
    }
    const [y, m] = key.split('-').map(Number);
    const row = (facets.months || []).find((x) => x.year === y && x.month === m);
    return row ? Number(row.count) : 0;
  };

  /* -------------------- urls / covers -------------------- */
  const thumbUrl = (item, tier = 'tiny') => apiUrl('files.thumb', { path: item.path, tier, v: item.mtime });
  const posterUrl = (path, mtime) => apiUrl('media.poster', { path, v: mtime });
  const coverUrl = (node) => {
    if (!node || !node.cover) return '';
    return node.cover_kind === 'video'
      ? posterUrl(node.cover, node.cover_mtime)
      : apiUrl('files.thumb', { path: node.cover, tier: 'tiny', v: node.cover_mtime });
  };
  const syncUrl = () => {
    const q = new URLSearchParams();
    if (state.dir) q.set('dir', state.dir);
    if (state.kind !== 'all') q.set('kind', state.kind);
    if (state.q) q.set('q', state.q);
    if (state.from) q.set('from', String(state.from));
    if (state.to) q.set('to', String(state.to));
    if (state.sort !== 'taken_desc') q.set('sort', state.sort);
    const hash = `#/media${q.toString() ? '?' + q.toString() : ''}`;
    try { history.replaceState(null, '', hash); } catch { /* file:// preview */ }
  };
  const shortDuration = (sec) => {
    const n = Math.max(0, Math.round(Number(sec) || 0));
    const h = Math.floor(n / 3600);
    const m = Math.floor((n % 3600) / 60);
    const s = n % 60;
    return h > 0 ? `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}` : `${m}:${String(s).padStart(2, '0')}`;
  };

  /* -------------------- tree -------------------- */
  async function loadTree(parent) {
    if (treeCache.has(parent)) return treeCache.get(parent);
    if (treePromises.has(parent)) return treePromises.get(parent);
    const job = api.get('media.tree', { parent }, 60000)
      .then((d) => { treeCache.set(parent, d.nodes || []); return d.nodes || []; })
      .finally(() => treePromises.delete(parent));
    treePromises.set(parent, job);
    return job;
  }

  async function ensurePath(path) {
    treeRoot = await loadTree(ROOT);
    if (!path) return;
    const bc = await api.get('media.breadcrumb', { path });
    for (const n of (bc.nodes || [])) {
      if (n.path === ROOT) continue;
      await loadTree(n.path);
      expanded.add(n.path);
    }
    expanded.add(path);
    saveExpanded();
  }

  function saveExpanded() {
    try { localStorage.setItem('tn-media-tree-open', JSON.stringify([...expanded])); } catch { /* ignore */ }
  }

  /* -------------------- data -------------------- */
  async function loadStatus() {
    try {
      status = await api.get('media.status', {}, 60000);
      renderSummary();
      renderBanner();
      if (status.scanning) startPolling();
      if (!status.initialized) {
        groups.innerHTML = '';
        el('media-empty').innerHTML = ui.emptyState('媒体库未建立', '点击上方“更新索引”开始扫描；只读取元数据，不会修改照片。', 'image');
        return;
      }
    } catch (e) {
      el('media-banner').innerHTML = `<div class="media-banner warn">${ui.icon('alert')} ${ui.esc(e.message || '无法读取媒体状态')}</div>`;
    }
  }

  async function loadFacets() {
    const token = ++facetsToken;
    const sel = dateSelection();
    const q = { dir: state.dir, kind: state.kind, q: state.q };
    if (sel && sel.type !== 'year') { q.year = sel.year; q.month = sel.month; }
    try {
      const d = await api.get('media.facets', q, 60000);
      if (token !== facetsToken) return;
      facets = d;
      const cy = new Date().getFullYear();
      if (!sel && (d.years || []).some((x) => x.year === cy)) dateYears.add(cy);
      if (sel) dateYears.add(sel.year);
      renderSide();
      renderDateBar();
    } catch (e) {
      if (token === facetsToken) ui.toast(e.message || '日期统计失败', 'bad');
    }
  }

  async function loadSelection() {
    if (!status?.initialized) return;
    if (state.dir) {
      try {
        const [bc, fi] = await Promise.all([
          api.get('media.breadcrumb', { path: state.dir }, 60000),
          api.get('media.folder', { path: state.dir }, 60000),
        ]);
        breadcrumb = bc.nodes || [{ path: ROOT, name: '全部媒体', total: 0 }];
        folderInfo = fi;
        await ensurePath(state.dir);
        childFolders = fi.has_children ? await loadTree(state.dir) : [];
      } catch (e) {
        ui.toast(e.message || '文件夹不可用', 'bad');
        state.dir = '';
        breadcrumb = [{ path: ROOT, name: '全部媒体', total: status?.total || 0 }];
        folderInfo = null;
        treeRoot = await loadTree(ROOT);
        childFolders = treeRoot;
      }
    } else {
      breadcrumb = [{ path: ROOT, name: '全部媒体', total: status?.total || 0 }];
      folderInfo = null;
      treeRoot = await loadTree(ROOT);
      childFolders = treeRoot;
    }
    await loadFacets();
    renderAll();
    await loadItems(true);
    setupObserver();
  }

  async function loadItems(reset = false) {
    if (!status?.initialized) return;
    if (!reset && loading) return;
    if (!reset && !hasMore) return;
    const token = ++loadToken;
    loading = true;
    el('media-loading').hidden = false;
    if (reset) {
      items = [];
      total = 0;
      cursor = '';
      hasMore = false;
      el('media-empty').innerHTML = '';
      groups.innerHTML = '';
      lastKey = '';
      lastGrid = null;
      lastGroupCountEl = null;
      lastGroupCount = 0;
      lastGroupTotal = 0;
    }
    try {
      const d = await api.get('media.items', {
        kind: state.kind,
        dir: state.dir,
        q: state.q,
        from: state.from || '',
        to: state.to || '',
        sort: state.sort,
        cursor,
        limit: 120,
      }, 60000);
      if (token !== loadToken) return;
      total = Number(d.total || 0);
      hasMore = !!d.has_more;
      cursor = d.next || '';
      appendItems(d.items || []);
      if (reset && !(d.items || []).length) {
        el('media-empty').innerHTML = ui.emptyState('没有匹配的媒体', state.q ? '换个关键词，或清除日期筛选' : '当前文件夹/日期下没有照片或视频', 'image');
      }
    } catch (e) {
      if (token === loadToken) {
        ui.toast(e.message || '加载失败', 'bad');
        if (reset) el('media-empty').innerHTML = ui.emptyState('无法加载媒体', e.message || '', 'alert-circle');
      }
    } finally {
      if (token === loadToken) {
        loading = false;
        el('media-loading').hidden = true;
      }
    }
  }

  function appendItems(list) {
    for (const item of list) {
      const key = groupKey(item.taken_at || item.mtime);
      if (key !== lastKey) {
        const section = document.createElement('section');
        section.className = 'media-date-wrap';
        const head = document.createElement('div');
        head.className = 'media-date';
        const totalCount = groupFacetCount(key);
        lastGroupTotal = totalCount;
        head.innerHTML = `<b>${ui.esc(groupLabel(item.taken_at || item.mtime))}</b><span>${totalCount ? fmt.fmtNumber(totalCount) + ' 项' : '0 项'}</span>`;
        const grid = document.createElement('div');
        grid.className = 'media-grid';
        section.appendChild(head);
        section.appendChild(grid);
        groups.appendChild(section);
        lastKey = key;
        lastGrid = grid;
        lastGroupCountEl = head.querySelector('span');
        lastGroupCount = 0;
      }
      const idx = items.length;
      lastGrid.appendChild(makeCard(item, idx));
      items.push(item);
      lastGroupCount++;
      if (lastGroupTotal > 0) lastGroupCountEl.textContent = `${fmt.fmtNumber(lastGroupTotal)} 项`;
      else lastGroupCountEl.textContent = `${lastGroupCount} 项`;
    }
  }

  function makeCard(item, idx) {
    const card = document.createElement('div');
    card.className = 'media-card';
    card.dataset.index = String(idx);
    card.dataset.path = item.path;
    if (cart.has(item.path)) card.classList.add('selected');
    const badge = item.kind === 'video' ? 'VIDEO' : item.raw ? 'RAW' : '';
    const dur = item.duration ? `<span class="m-duration">${shortDuration(item.duration)}</span>` : '';
    const add = `<button class="m-cart-add" data-cart-add="${ui.esc(item.path)}" title="加入购物车">${ui.icon('plus')}</button>`;
    if (item.kind === 'video') {
      card.innerHTML = `${add}<div class="m-video-fallback">${ui.icon('film', 'xl')}</div>
        ${badge ? `<span class="m-badge">${badge}</span>` : ''}${dur}<span class="m-name">${ui.esc(item.name)}</span>`;
      const img = new Image();
      img.loading = 'lazy';
      img.decoding = 'async';
      img.alt = '';
      img.src = posterUrl(item.path, item.mtime);
      img.addEventListener('load', () => {
        const fallback = card.querySelector('.m-video-fallback');
        if (fallback) { fallback.replaceWith(img); }
      }, { once: true });
    } else {
      card.innerHTML = `${add}<img loading="lazy" decoding="async" src="${thumbUrl(item)}" alt="">
        ${badge ? `<span class="m-badge">${badge}</span>` : ''}<span class="m-name">${ui.esc(item.name)}</span>`;
      const img = card.querySelector('img');
      img.addEventListener('error', () => {
        card.innerHTML = `<div class="m-video-fallback">${ui.icon('image', 'xl')}</div><span class="m-name">${ui.esc(item.name)}</span>`;
      }, { once: true });
    }
    return card;
  }

  /* -------------------- rendering -------------------- */
  function renderSummary() {
    if (!status) return;
    el('media-summary').innerHTML = `
      <span class="pill muted">${fmt.fmtNumber(status.images)} 照片</span>
      <span class="pill muted">${fmt.fmtNumber(status.raw)} RAW</span>
      <span class="pill muted">${fmt.fmtNumber(status.videos)} 视频</span>
      <span class="pill muted">缓存 ${status.cache_mb || 0} MB</span>`;
  }

  function renderBanner() {
    if (!status) { el('media-banner').innerHTML = ''; return; }
    if (status.scanning) {
      const j = status.scanning;
      el('media-banner').innerHTML = `<div class="media-banner"><span class="spinner"></span>
        <div style="flex:1;min-width:0"><b>${ui.esc(j.title || '正在索引')}</b>
          <div class="small muted ellipsis">${ui.esc(j.message || '扫描中…')}${j.done ? ` · 已处理 ${fmt.fmtNumber(j.done)}` : ''}</div></div>
        <button class="btn sm" id="media-cancel">停止</button></div>`;
      el('media-cancel')?.addEventListener('click', async () => {
        try { await api.post('media.scan.cancel', { id: j.id }); ui.toast('已请求停止索引', 'warn'); } catch (e) { ui.toast(e.message || '取消失败', 'bad'); }
      });
      return;
    }
    if (!status.initialized) {
      el('media-banner').innerHTML = `<div class="media-banner warn">${ui.icon('info')}
        <div style="flex:1"><b>媒体库尚未建立</b><div class="small">首次索引只读取文件头，约 10–30 分钟；可随时停止。</div></div></div>`;
      return;
    }
    const last = status.last_scan?.ts ? `上次更新 ${fmt.relTime(status.last_scan.ts)}` : '';
    el('media-banner').innerHTML = `<div class="media-banner">${ui.icon('info')}
      <div style="flex:1"><b>媒体索引已就绪</b><div class="small muted">${ui.esc(last)} · ${fmt.fmtNumber(status.total)} 个媒体文件 · 数据库 ${status.db_mb || 0} MB</div></div></div>`;
  }

  function folderCount(node) {
    if (state.kind === 'image') return node.images;
    if (state.kind === 'raw') return node.raws;
    if (state.kind === 'video') return node.videos;
    return node.total;
  }

  function treeHtml(nodes, depth) {
    if (!nodes || !nodes.length) return '';
    return nodes.map((n) => {
      const open = expanded.has(n.path);
      const kids = treeCache.get(n.path);
      const count = n.total;
      const img = n.cover ? `<img class="m-tree-cover" loading="lazy" src="${coverUrl(n)}" alt="">` : ui.icon('folder');
      const caret = n.has_children
        ? `<button class="m-tree-caret ${open ? 'open' : ''}" data-tree-toggle="${ui.esc(n.path)}" aria-label="${open ? '收起' : '展开'}">${ui.icon('chevron-right')}</button>`
        : '<span class="m-tree-caret"></span>';
      return `<div class="m-tree-row" style="--depth:${depth}">
        ${caret}<button class="m-tree-main ${state.dir === n.path ? 'active' : ''}" data-tree-select="${ui.esc(n.path)}" title="${ui.esc(n.path)}">
          <span class="m-tree-ico">${img}</span><span class="m-tree-name">${ui.esc(n.name)}</span>
          <span class="m-tree-count">${fmt.fmtNumber(count)}</span></button></div>
        ${open && kids ? treeHtml(kids, depth + 1) : ''}`;
    }).join('');
  }

  function dateTreeHtml() {
    if (!facets) return '<div class="muted small" style="padding:8px 10px">日期统计加载中…</div>';
    const sel = dateSelection();
    let html = `<button class="m-date-row ${!state.from ? 'active' : ''}" data-date-all>${ui.icon('clock')}<span class="grow">全部时间</span><small>${fmt.fmtNumber(facets.total)}</small></button>`;
    for (const y of facets.years || []) {
      const open = dateYears.has(y.year);
      const activeY = sel?.type === 'year' && sel.year === y.year;
      html += `<div class="m-date-year">
        <button class="m-date-row ${activeY ? 'active' : ''}" data-date-year="${y.year}">
          <span class="m-date-caret ${open ? 'open' : ''}">${ui.icon('chevron-right')}</span>
          <span class="grow">${y.year}年</span><small>${fmt.fmtNumber(y.count)}</small>
        </button>`;
      if (open) {
        const months = (facets.months || []).filter((m) => m.year === y.year);
        for (const m of months) {
          const activeM = sel?.year === y.year && sel.month === m.month && sel.type !== 'year';
          html += `<button class="m-date-row m-date-month ${activeM ? 'active' : ''}" data-date-month="${m.key}">
            <span class="grow">${m.month}月</span><small>${fmt.fmtNumber(m.count)}</small></button>`;
          if (sel?.year === y.year && (sel.type === 'month' || sel.type === 'day') && sel.month === m.month && facets.days?.length) {
            for (const d of facets.days) {
              const dd = String(d.date % 100).padStart(2, '0');
              const activeD = sel.type === 'day' && sel.day === Number(dd);
              html += `<button class="m-date-row m-date-day ${activeD ? 'active' : ''}" data-date-day="${d.date}">
                <span class="grow">${Number(dd)}日</span><small>${fmt.fmtNumber(d.count)}</small></button>`;
            }
          }
        }
      }
      html += '</div>';
    }
    return html;
  }

  function renderSide() {
    if (!status) return;
    const active = (x) => (x ? 'active' : '');
    const sideEl = el('media-side');
    sideEl.dataset.tab = sideTab;
    let html = `<div class="m-side-tabs">
      <button class="${sideTab === 'folder' ? 'active' : ''}" data-side-tab="folder">${ui.icon('folder')}文件夹</button>
      <button class="${sideTab === 'date' ? 'active' : ''}" data-side-tab="date">${ui.icon('clock')}日期</button>
    </div><div class="m-side-block" data-block="media"><h4>媒体库</h4>
      <button class="m-side-row ${active(state.kind === 'all' && !state.dir)}" data-kind="all">${ui.icon('image')}<span class="grow">全部媒体</span><small>${fmt.fmtNumber(status.total)}</small></button>
      <button class="m-side-row ${active(state.kind === 'image')}" data-kind="image">${ui.icon('image')}<span class="grow">照片</span><small>${fmt.fmtNumber(status.images)}</small></button>
      <button class="m-side-row ${active(state.kind === 'raw')}" data-kind="raw">${ui.icon('image')}<span class="grow">RAW</span><small>${fmt.fmtNumber(status.raw)}</small></button>
      <button class="m-side-row ${active(state.kind === 'video')}" data-kind="video">${ui.icon('film')}<span class="grow">视频</span><small>${fmt.fmtNumber(status.videos)}</small></button>
    </div><div class="m-side-block" data-block="folder"><h4>文件夹</h4>
      <button class="m-side-row ${active(!state.dir)}" data-tree-select="${ROOT}">${ui.icon('folder')}<span class="grow">全部媒体</span><small>${fmt.fmtNumber(status.total)}</small></button>
      ${treeHtml(treeRoot, 0) || '<div class="muted small" style="padding:8px 10px">加载中…</div>'}
    </div><div class="m-side-block" data-block="date"><h4>日期</h4>${dateTreeHtml()}</div>
    <div class="m-side-foot">${(state.kind !== 'all' || state.q || state.from || state.to || state.dir) ? `<button class="btn sm ghost" data-clear-all>${ui.icon('x')}清除全部筛选</button>` : ''}</div>`;
    const prevScroll = sideEl.scrollTop;
    sideEl.innerHTML = html;
    sideEl.scrollTop = prevScroll;
    sideEl.querySelectorAll('.m-tree-cover').forEach((img) => {
      img.addEventListener('error', () => { img.style.display = 'none'; }, { once: true });
    });
    if (ensureActiveVisible) {
      ensureActiveVisible = false;
      requestAnimationFrame(() => {
        const activeNode = sideEl.querySelector('.m-tree-main.active');
        if (activeNode) activeNode.scrollIntoView({ block: 'nearest' });
      });
    }
  }

  function renderCrumbs() {
    const nodes = breadcrumb.length ? breadcrumb : [{ path: ROOT, name: '全部媒体' }];
    el('media-crumbs').innerHTML = nodes.map((n, i) => `
      ${i ? '<span class="crumb-sep">/</span>' : ''}
      <button class="media-crumb ${i === nodes.length - 1 ? 'current' : ''}" data-crumb="${ui.esc(n.path)}">${ui.esc(n.name)}</button>`).join('')
      + (state.dir ? `<button class="btn sm ghost media-up" data-up>${ui.icon('arrow-left')}上一级</button>` : '');
  }

  function renderFolderHead() {
    if (!state.dir || !folderInfo) { el('media-folder-head').innerHTML = ''; return; }
    const cover = coverUrl(folderInfo);
    const range = folderInfo.min_taken || folderInfo.max_taken
      ? `${fmt.fmtDate(folderInfo.min_taken)} ~ ${fmt.fmtDate(folderInfo.max_taken)}` : '—';
    el('media-folder-head').innerHTML = `<div class="folder-head">
      <div class="folder-head-cover">${cover ? `<img src="${cover}" alt="">` : ui.icon('folder', 'xl')}</div>
      <div class="folder-head-main">
        <h3>${ui.esc(folderInfo.name)}</h3>
        <div class="folder-head-path mono">${ui.esc(folderInfo.path)}</div>
        <div class="folder-head-stats">
          <span><b>${fmt.fmtNumber(folderInfo.total)}</b> 项（含子文件夹）</span>
          <span>${fmt.fmtNumber(folderInfo.images)} 照片</span>
          <span>${fmt.fmtNumber(folderInfo.raws)} RAW</span>
          <span>${fmt.fmtNumber(folderInfo.videos)} 视频</span>
          <span>${fmt.fmtBytes(folderInfo.bytes)}</span>
        </div>
        <div class="folder-head-date">${ui.esc(range)}</div>
      </div>
      <div class="folder-head-actions"><a class="btn sm" href="#/files?path=${encodeURIComponent(folderInfo.path)}">${ui.icon('folder')}文件管理</a></div>
    </div>`;
    const img = el('media-folder-head').querySelector('img');
    img?.addEventListener('error', () => { img.parentElement.innerHTML = ui.icon('folder', 'xl'); }, { once: true });
  }

  function renderFolderCards() {
    if (!status?.initialized || state.from || state.to || state.q) {
      el('media-folder-cards').innerHTML = '';
      return;
    }
    const nodes = state.dir ? (treeCache.get(state.dir) || []) : treeRoot;
    let list = nodes;
    if (state.kind !== 'all') list = nodes.filter((n) => folderCount(n) > 0);
    if (!list.length) { el('media-folder-cards').innerHTML = ''; return; }
    el('media-folder-cards').innerHTML = `<div class="folder-cards-head"><b>子文件夹</b><span>${fmt.fmtNumber(list.length)}</span></div>
      <div class="folder-cards">${list.slice(0, 120).map((n) => {
      const c = folderCount(n);
      const cover = coverUrl(n);
      return `<button class="folder-card" data-folder="${ui.esc(n.path)}" title="${ui.esc(n.path)}">
        <div class="folder-card-cover">${cover ? `<img loading="lazy" src="${cover}" alt="">` : ui.icon('folder', 'xl')}</div>
        <div class="folder-card-name">${ui.esc(n.name)}</div>
        <div class="folder-card-count">${fmt.fmtNumber(c)} 项${n.has_children ? ' · 含子文件夹' : ''}</div>
      </button>`;
    }).join('')}</div>`;
    el('media-folder-cards').querySelectorAll('img').forEach((img) => {
      img.addEventListener('error', () => { img.parentElement.innerHTML = ui.icon('folder', 'xl'); }, { once: true });
    });
  }

  function renderDateBar() {
    const sel = dateSelection();
    const quick = [
      ['all', '全部时间'], ['today', '今天'], ['7', '近7天'], ['30', '近30天'],
      ['month', '本月'], ['year', '今年'], ['lastyear', '去年'],
    ];
    const activeQuick = quick.find(([k]) => {
      if (k === 'all') return !state.from && !state.to;
      const r = quickRange(k);
      return state.from === r.from && state.to === r.to;
    })?.[0];
    el('media-datebar').innerHTML = `<div class="datebar">
      <span class="datebar-label">${ui.icon('clock')}日期</span>
      ${quick.map(([k, l]) => `<button class="date-chip ${activeQuick === k ? 'active' : ''}" data-quick="${k}">${l}</button>`).join('')}
      <span class="datebar-custom">
        <input class="input sm" type="date" id="date-from" value="${state.from ? ymdInput(state.from) : ''}">
        <span>~</span>
        <input class="input sm" type="date" id="date-to" value="${state.to ? ymdInput(state.to) : ''}">
        <button class="btn sm" data-date-apply>应用</button>
        ${state.from || state.to ? `<button class="btn sm ghost" data-date-clear>${ui.icon('x')}清除</button>` : ''}
      </span>
      ${state.from || state.to ? `<span class="date-active">${ui.esc(dateRangeLabel())}</span>` : ''}
    </div>`;
  }

  function renderChips() {
    const chips = [];
    if (state.kind !== 'all') chips.push(['kind', state.kind === 'image' ? '照片' : state.kind === 'raw' ? 'RAW' : '视频']);
    if (state.from || state.to) chips.push(['date', dateRangeLabel()]);
    if (state.q) chips.push(['q', `搜索：${state.q}`]);
    if (!chips.length) { el('media-chips').innerHTML = ''; return; }
    el('media-chips').innerHTML = `<span class="chips-label">筛选</span>${chips.map(([k, v]) => `<button class="filter-chip" data-chip-clear="${k}">${ui.esc(v)}<span>×</span></button>`).join('')}<button class="btn sm ghost" data-clear-all>清除全部</button>`;
  }

  function renderAll() {
    renderSummary();
    renderBanner();
    renderSide();
    renderCrumbs();
    renderFolderHead();
    renderFolderCards();
    renderDateBar();
    renderChips();
    el('media-search').value = state.q;
    el('media-sort').value = state.sort;
  }

  /* -------------------- filters -------------------- */
  function resetItems() {
    if (observer) observer.disconnect();
    loadItems(true).then(() => { if (hasMore) observer?.observe(el('media-sentinel')); });
  }

  async function setKind(kind) {
    if (state.kind === kind) return;
    state.kind = kind;
    syncUrl();
    await loadFacets();
    renderChips();
    renderFolderCards();
    resetItems();
  }

  async function setDate(from, to) {
    state.from = Math.max(0, from || 0);
    state.to = Math.max(0, to || 0);
    if (state.from && state.to && state.from > state.to) [state.from, state.to] = [state.to, state.from];
    const sel = dateSelection();
    if (sel) dateYears.add(sel.year);
    syncUrl();
    renderDateBar();
    renderChips();
    renderCrumbs();
    renderFolderCards();
    await loadFacets();
    resetItems();
  }

  async function chooseFolder(path) {
    state.dir = path === ROOT ? '' : path;
    state.q = '';
    ensureActiveVisible = true;
    syncUrl();
    el('media-side').classList.remove('show');
    await loadSelection();
  }

  async function clearAll() {
    state.kind = 'all';
    state.dir = '';
    state.q = '';
    state.from = 0;
    state.to = 0;
    syncUrl();
    el('media-search').value = '';
    await loadSelection();
  }

  /* -------------------- scan -------------------- */
  function startPolling() {
    if (scanTimer) return;
    scanTimer = setInterval(async () => {
      try {
        status = await api.get('media.status', {}, 30000);
        renderSummary();
        renderBanner();
        if (!status.scanning) {
          clearInterval(scanTimer);
          scanTimer = null;
          treeCache.clear();
          facets = null;
          await loadStatus();
          await loadSelection();
          ui.toast('媒体索引已更新', 'ok');
        }
      } catch { /* ignore */ }
    }, 2000);
  }

  async function startScan(full = false) {
    if (status?.scanning) { ui.toast('已有索引任务正在运行', 'warn'); return; }
    if (full) {
      const ok = await ctx.confirm({
        title: '重建媒体索引', danger: true, confirmText: '重建',
        message: '将清空现有索引并重新扫描；不会删除或修改照片/视频。',
      });
      if (!ok) return;
    }
    try {
      const d = await api.post('media.scan', { full: full ? 1 : 0 });
      ctx.trackJob(d.job);
      ui.toast(full ? '已开始重建索引' : '已开始更新索引', 'ok');
      await loadStatus();
      startPolling();
    } catch (e) {
      ui.toast(e.message || '无法启动索引', 'bad');
    }
  }

  /* -------------------- lightbox -------------------- */
  const previewSrc = (item) => thumbUrl(item, 'preview');

  function closeLightbox() {
    if (!lightbox) return;
    document.removeEventListener('keydown', lightbox.onKey);
    lightbox.el.remove();
    lightbox = null;
  }

  function preload(index) {
    for (const i of [index + 1, index - 1]) {
      const it = items[i];
      if (it && it.kind !== 'video') {
        const img = new Image();
        img.src = previewSrc(it);
      }
    }
  }

  function openLightbox(index) {
    const item = items[index];
    if (!item) return;
    closeLightbox();
    const box = document.createElement('div');
    box.className = 'media-lightbox';
    const isVideo = item.kind === 'video';
    const info = [
      ['类型', isVideo ? '视频' : item.raw ? 'RAW（内嵌预览）' : '照片'],
      ['拍摄时间', fmt.fmtDateTime(item.taken_at || item.mtime)],
      ['尺寸', item.width && item.height ? `${item.width} × ${item.height}` : '—'],
      ['大小', fmt.fmtBytes(item.size)],
      ['相机', item.camera || '—'],
      ['文件夹', item.dir],
    ];
    if (isVideo && item.duration) info.splice(2, 0, ['时长', shortDuration(item.duration)]);
    box.innerHTML = `
      <div class="lb-stage">
        <button class="lb-close" data-close>${ui.icon('x')}</button>
        <button class="lb-nav lb-prev" data-prev>${ui.icon('chevron-left')}</button>
        <button class="lb-nav lb-next" data-next>${ui.icon('chevron-right')}</button>
        <div class="lb-mobile-actions">
          <a class="btn sm" href="${apiUrl('files.download', { path: item.path })}">${ui.icon('download')}下载</a>
          <button class="btn sm primary" data-close>关闭</button>
        </div>
        ${isVideo
          ? `<video controls preload="metadata" playsinline src="${apiUrl('files.raw', { path: item.path })}"></video>`
          : `<img src="${previewSrc(item)}" alt="${ui.esc(item.name)}" decoding="async">`}
      </div>
      <aside class="lb-info">
        <div class="row-flex" style="align-items:flex-start"><div style="flex:1;min-width:0"><h3>${ui.esc(item.name)}</h3>
          <div class="lb-count">${index + 1} / ${fmt.fmtNumber(total)}</div></div><button class="icon-btn" data-close>${ui.icon('x')}</button></div>
        <div class="mt-16"><dl class="kv">${info.map(([k, v]) => `<dt>${ui.esc(k)}</dt><dd class="${k === '文件夹' ? 'mono small' : ''}" style="word-break:break-all">${ui.esc(v)}</dd>`).join('')}</dl></div>
        <div class="lb-actions">
          <a class="btn" href="${apiUrl('files.download', { path: item.path })}">${ui.icon('download')}${item.raw ? '下载原文件' : '下载'}</a>
          <a class="btn" href="#/files?path=${encodeURIComponent(item.dir)}" data-files>${ui.icon('folder')}在文件中打开</a>
          ${!isVideo ? `<a class="btn ghost" href="${apiUrl('files.raw', { path: item.path })}" target="_blank">${ui.icon('external')}原图</a>` : ''}
        </div>
      </aside>`;
    document.body.appendChild(box);
    const lbImg = box.querySelector('.lb-stage img');
    lbImg?.addEventListener('error', () => {
      const stage = box.querySelector('.lb-stage');
      stage.querySelector('img')?.remove();
      const note = document.createElement('div');
      note.className = 'muted';
      note.style.color = '#fff';
      note.textContent = '该文件没有可用的内嵌预览，请下载原文件查看';
      stage.appendChild(note);
    }, { once: true });
    const step = (delta) => {
      const next = index + delta;
      if (next >= 0 && next < items.length) openLightbox(next);
      else if (delta > 0 && hasMore) {
        loadItems(false).then(() => { if (index + 1 < items.length) openLightbox(index + 1); });
      }
    };
    const onKey = (e) => {
      if (e.key === 'Escape') closeLightbox();
      if (e.key === 'ArrowLeft') step(-1);
      if (e.key === 'ArrowRight') step(1);
    };
    let touchX = null;
    box.addEventListener('touchstart', (e) => { touchX = e.touches[0]?.clientX ?? null; }, { passive: true });
    box.addEventListener('touchend', (e) => {
      if (touchX === null) return;
      const dx = (e.changedTouches[0]?.clientX ?? touchX) - touchX;
      if (Math.abs(dx) > 50) step(dx < 0 ? 1 : -1);
      touchX = null;
    });
    box.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', closeLightbox));
    box.querySelector('[data-prev]').addEventListener('click', () => step(-1));
    box.querySelector('[data-next]').addEventListener('click', () => step(1));
    box.querySelectorAll('[data-files]').forEach((a) => a.addEventListener('click', () => setTimeout(closeLightbox, 0)));
    document.addEventListener('keydown', onKey);
    lightbox = { el: box, onKey };
    preload(index);
  }

  /* -------------------- events -------------------- */
  const side = el('media-side');
  side.addEventListener('click', async (e) => {
    const sideTabBtn = e.target.closest('[data-side-tab]');
    if (sideTabBtn) { sideTab = sideTabBtn.dataset.sideTab; renderSide(); return; }
    const kindBtn = e.target.closest('[data-kind]');
    if (kindBtn) { await setKind(kindBtn.dataset.kind); return; }
    const toggle = e.target.closest('[data-tree-toggle]');
    if (toggle) {
      const path = toggle.dataset.treeToggle;
      if (expanded.has(path)) expanded.delete(path);
      else {
        expanded.add(path);
        try { await loadTree(path); } catch (err) { ui.toast(err.message || '展开失败', 'bad'); }
      }
      saveExpanded();
      renderSide();
      return;
    }
    const sel = e.target.closest('[data-tree-select]');
    if (sel) { await chooseFolder(sel.dataset.treeSelect); return; }
    if (e.target.closest('[data-date-all]')) { await setDate(0, 0); return; }
    const y = e.target.closest('[data-date-year]');
    if (y) {
      const yy = Number(y.dataset.dateYear);
      dateYears.add(yy);
      await setDate(dayStart(yy, 0, 1), dayEnd(yy, 11, 31));
      return;
    }
    const m = e.target.closest('[data-date-month]');
    if (m) {
      const key = Number(m.dataset.dateMonth);
      const yy = Math.floor(key / 100);
      const mm = key % 100;
      dateYears.add(yy);
      await setDate(dayStart(yy, mm - 1, 1), dayEnd(yy, mm - 1, new Date(yy, mm, 0).getDate()));
      return;
    }
    const d = e.target.closest('[data-date-day]');
    if (d) {
      const ymd = Number(d.dataset.dateDay);
      const yy = Math.floor(ymd / 10000);
      const mm = Math.floor((ymd % 10000) / 100);
      const dd = ymd % 100;
      await setDate(dayStart(yy, mm - 1, dd), dayEnd(yy, mm - 1, dd));
      return;
    }
    if (e.target.closest('[data-clear-all]')) await clearAll();
  });

  el('media-folder-cards').addEventListener('click', (e) => {
    const b = e.target.closest('[data-folder]');
    if (b) chooseFolder(b.dataset.folder);
  });
  el('media-crumbs').addEventListener('click', (e) => {
    const b = e.target.closest('[data-crumb]');
    if (b) { chooseFolder(b.dataset.crumb); return; }
    if (e.target.closest('[data-up]')) {
      const parent = state.dir.includes('/') ? state.dir.slice(0, state.dir.lastIndexOf('/')) : ROOT;
      chooseFolder(parent === ROOT ? ROOT : parent);
    }
  });
  el('media-datebar').addEventListener('click', async (e) => {
    const q = e.target.closest('[data-quick]');
    if (q) {
      const r = quickRange(q.dataset.quick);
      await setDate(r.from, r.to);
      return;
    }
    if (e.target.closest('[data-date-clear]')) { await setDate(0, 0); return; }
    if (e.target.closest('[data-date-apply]')) {
      const f = el('date-from')?.value;
      const t = el('date-to')?.value;
      const from = f ? Math.floor(new Date(f + 'T00:00:00').getTime() / 1000) : 0;
      const to = t ? Math.floor(new Date(t + 'T23:59:59').getTime() / 1000) : 0;
      if (from && to && from > to) { ui.toast('开始日期不能晚于结束日期', 'warn'); return; }
      await setDate(from, to);
    }
  });
  el('media-chips').addEventListener('click', async (e) => {
    const b = e.target.closest('[data-chip-clear]');
    if (b) {
      const k = b.dataset.chipClear;
      if (k === 'kind') await setKind('all');
      else if (k === 'date') await setDate(0, 0);
      else if (k === 'q') { state.q = ''; el('media-search').value = ''; syncUrl(); await loadFacets(); renderChips(); renderSide(); resetItems(); }
      return;
    }
    if (e.target.closest('[data-clear-all]')) await clearAll();
  });
  el('media-upload').addEventListener('click', () => {
    if (!state.dir) { ui.toast('请先进入一个具体文件夹再上传', 'warn'); return; }
    el('media-file-input').click();
  });
  el('media-file-input').addEventListener('change', (e) => {
    addMediaUpload(e.target.files);
    e.target.value = '';
  });
  el('media-select').addEventListener('click', () => {
    selectMode = !selectMode;
    renderSelectUI();
    syncCardSelection();
  });
  el('media-select-all').addEventListener('click', () => {
    const n = cart.addMany(items);
    ui.toast(n ? `已加入购物车：${n} 项` : '本页已全部在购物车', n ? 'ok' : 'warn');
    syncCardSelection();
  });
  el('media-search').addEventListener('input', ui.debounce(async (e) => {
    state.q = e.target.value.trim();
    syncUrl();
    await loadFacets();
    renderChips();
    renderSide();
    resetItems();
  }, 300));
  el('media-sort').addEventListener('change', (e) => {
    state.sort = e.target.value;
    syncUrl();
    resetItems();
  });
  el('media-scan').addEventListener('click', () => startScan(false));
  el('media-rebuild').addEventListener('click', () => startScan(true));
  el('media-side-toggle').addEventListener('click', () => side.classList.toggle('show'));
  groups.addEventListener('click', (e) => {
    const plus = e.target.closest('[data-cart-add]');
    if (plus) {
      e.stopPropagation();
      const idx = items.findIndex((x) => x.path === plus.dataset.cartAdd);
      if (idx >= 0) {
        try {
          cart.add(items[idx]);
          ui.toast('已加入购物车', 'ok');
        } catch (err) { ui.toast(err.message || '加入购物车失败', 'warn'); }
        syncCardSelection();
      }
      return;
    }
    const card = e.target.closest('.media-card');
    if (!card) return;
    const idx = Number(card.dataset.index);
    if (selectMode) {
      const item = items[idx];
      if (item) { cart.toggle(item); syncCardSelection(); }
      return;
    }
    openLightbox(idx);
  });

  function addMediaUpload(files) {
    const list = Array.from(files || []).filter((f) => f && f.size >= 0);
    if (!list.length) return;
    if (!state.dir) {
      ui.toast('请先进入一个具体文件夹再上传', 'warn');
      return;
    }
    const target = state.dir;
    const batch = transfers.add(target, list, {
      conflict: 'rename',
      onDone: async (s) => {
        if (!s.done) return;
        try {
          const { job } = await api.post('media.refresh', { dir: target });
          ctx.trackJob(job);
          ui.toast('上传完成，正在刷新媒体索引', 'ok');
        } catch (e) {
          ui.toast(e.message || '媒体索引刷新失败', 'warn');
          loadSelection();
        }
      },
    });
    if (batch.tasks.length) openCart('upload');
  }

  function syncCardSelection() {
    root.querySelectorAll('.media-card[data-path]').forEach((card) => {
      card.classList.toggle('selected', cart.has(card.dataset.path));
    });
  }

  function renderSelectUI() {
    const b = el('media-select');
    if (b) {
      b.textContent = selectMode ? '完成' : '选择';
      b.classList.toggle('primary', selectMode);
      b.classList.toggle('ghost', !selectMode);
    }
    const all = el('media-select-all');
    if (all) all.hidden = !selectMode;
  }

  function setupObserver() {
    if (observer) observer.disconnect();
    observer = new IntersectionObserver((ents) => {
      if (ents.some((x) => x.isIntersecting) && hasMore && !loading) loadItems(false);
    }, { rootMargin: '600px' });
    observer.observe(el('media-sentinel'));
  }

  const onPaste = (e) => {
    const target = e.target;
    if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable)) return;
    const files = Array.from(e.clipboardData?.files || []);
    if (!files.length) return;
    e.preventDefault();
    addMediaUpload(files);
  };
  document.addEventListener('paste', onPaste);
  offCart = cart.subscribe(() => syncCardSelection());
  offJob = ctx.onJobDone?.((job) => {
    if (job.type === 'media_scan') {
      loadSelection();
      ui.toast('媒体索引已刷新', 'ok');
    }
  });
  if (ctx.params?.tab === 'date') sideTab = 'date';
  await loadStatus();
  if (status?.initialized) {
    await loadSelection();
    if (ctx.params?.preview === '1' && items.length) {
      const firstImage = items.findIndex((x) => x.kind !== 'video');
      setTimeout(() => openLightbox(firstImage >= 0 ? firstImage : 0), 250);
    }
  }
  if (ctx.params?.drawer === '1') side.classList.add('show');

  return {
    destroy() {
      clearInterval(scanTimer);
      observer?.disconnect();
      document.removeEventListener('paste', onPaste);
      offCart?.();
      offJob?.();
      closeLightbox();
    },
    async refresh() {
      treeCache.clear();
      facets = null;
      await loadStatus();
      if (status?.initialized) await loadSelection();
    },
  };
}
