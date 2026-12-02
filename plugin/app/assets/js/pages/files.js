// File Station: browse, preview, upload, download, operations, search.
import api, { apiUrl } from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';
import * as cart from '../cart.js';
import * as transfers from '../transfers.js';
import * as downloads from '../downloads.js';
import { openCart } from '../cart-ui.js';

const VIEW_KEY = 'tn-files-view';
const HIDDEN_KEY = 'tn-files-hidden';

export async function mount(root, ctx) {
  const boot = ctx.boot() || {};
  const roots = boot.roots || [];
  let path = ctx.params.path || '/mnt/user';
  let listing = null;
  let entries = [];
  let selection = new Set();
  let clipboard = null;
  let viewMode = localStorage.getItem(VIEW_KEY) || 'list';
  let showHidden = localStorage.getItem(HIDDEN_KEY) === '1';
  let sort = { key: 'name', dir: 1 };
  let shares = [];
  let search = null;
  let loadSeq = 0;
  let loading = false;
  let hasMore = false;
  let totalCount = 0;
  let loadingMore = false;
  const offJobs = [];

  root.innerHTML = `
    <div class="files-layout">
      <aside class="files-side" id="fs-side">
        <h4>用户共享</h4><div id="tree-shares"></div>
        <h4>存储池</h4><div id="tree-pools"></div>
        <h4>系统</h4><div id="tree-sys"></div>
      </aside>
      <section class="files-panel">
        <div class="files-toolbar">
          <div class="row-flex" style="min-width:0;flex:1">
            <button class="icon-btn mobile-only" id="fs-tree" title="共享列表">${ui.icon('list')}</button>
            <button class="icon-btn" id="fs-up" title="上级目录">${ui.icon('arrow-up')}</button>
            <nav class="breadcrumb" id="fs-crumb"></nav>
          </div>
          <div class="files-actions">
            <input class="input sm" id="fs-search" placeholder="在当前目录搜索，回车执行" style="width:200px">
            <button class="icon-btn" id="fs-hidden" title="显示隐藏文件">${ui.icon('eye')}</button>
            <button class="icon-btn" id="fs-view" title="切换视图">${ui.icon(viewMode === 'list' ? 'grid' : 'list')}</button>
            <button class="btn sm ghost" id="fs-paste" hidden>${ui.icon('clipboard')}粘贴</button>
            <button class="btn sm" id="fs-newdir">${ui.icon('folder-plus')}新建文件夹</button>
            <button class="btn sm ghost mobile-only" id="fs-upload-dir" title="上传文件夹">${ui.icon('upload')}文件夹</button>
            <button class="btn sm primary" id="fs-upload">${ui.icon('upload')}上传</button>
          </div>
        </div>
        <div class="selection-bar" id="fs-selbar" hidden></div>
        <div class="files-body" id="fs-body"><div class="boot-loading"><span class="spinner"></span><p>正在读取目录…</p></div></div>
        <div class="files-foot" id="fs-foot"></div>
      </section>
    </div>
    <input type="file" id="fs-file-input" multiple hidden>
    <input type="file" id="fs-dir-input" webkitdirectory directory multiple hidden>`;

  const el = (id) => root.querySelector(`#${id}`);
  const body = el('fs-body');

  /* -------------------- sidebar -------------------- */
  function treeItem(item, opts = {}) {
    const active = path === item.path || path.startsWith(item.path + '/');
    return `<div class="tree-item ${active ? 'active' : ''}" data-path="${ui.esc(item.path)}">
      ${ui.icon(item.icon || 'folder')}<span class="grow">${ui.esc(item.name)}</span>
      ${opts.sub ? `<small>${ui.esc(opts.sub)}</small>` : ''}
    </div>`;
  }

  function renderTree() {
    el('tree-shares').innerHTML = shares.map((s) => treeItem({ name: s.name, path: '/mnt/user/' + s.name, icon: 'folder' }, { sub: s.size ? fmt.fmtBytes(s.size) : '' })).join('') || '<div class="muted small" style="padding:8px 10px">阵列可能未启动</div>';
    const pools = roots.filter((r) => ['/mnt/cache', '/mnt/disk1', '/mnt/disk2'].includes(r.path));
    el('tree-pools').innerHTML = pools.map((r) => treeItem({ name: r.label.replace('缓存池', '缓存池').replace('磁盘 ', '磁盘 '), path: r.path, icon: 'hard-drive' })).join('');
    const sys = roots.filter((r) => ['/boot', '/var/log'].includes(r.path));
    el('tree-sys').innerHTML = sys.map((r) => treeItem({ name: r.label, path: r.path, icon: r.path === '/boot' ? 'usb' : 'file-text' })).join('');
    root.querySelectorAll('.tree-item').forEach((item) => item.addEventListener('click', () => {
      el('fs-side').classList.remove('show');
      loadDir(item.dataset.path);
    }));
  }

  /* -------------------- breadcrumb -------------------- */
  function rootOf(p) {
    let best = null;
    for (const r of roots) {
      if (p === r.path || p.startsWith(r.path + '/')) {
        if (!best || r.path.length > best.path.length) best = r;
      }
    }
    return best;
  }

  function crumbs() {
    const r = rootOf(path);
    const parts = [{ label: r ? r.label : path, path: r ? r.path : path }];
    if (r && path !== r.path) {
      let acc = r.path;
      for (const seg of path.slice(r.path.length + 1).split('/').filter(Boolean)) {
        acc += '/' + seg;
        parts.push({ label: seg, path: acc });
      }
    }
    return parts;
  }

  function renderCrumb() {
    const parts = crumbs();
    el('fs-crumb').innerHTML = parts.map((p, i) => {
      const last = i === parts.length - 1;
      return `${i ? '<span class="sep">/</span>' : ''}${last ? `<span class="cur" title="${ui.esc(p.path)}">${ui.esc(p.label)}</span>` : `<a href="#" data-go="${ui.esc(p.path)}" title="${ui.esc(p.path)}">${ui.esc(p.label)}</a>`}`;
    }).join('');
    el('fs-crumb').querySelectorAll('[data-go]').forEach((a) => a.addEventListener('click', (e) => { e.preventDefault(); loadDir(a.dataset.go); }));
    el('fs-up').disabled = !listing?.parent;
  }

  /* -------------------- sorting / rows -------------------- */
  function sortedEntries() {
    const list = [...entries];
    const { key, dir } = sort;
    list.sort((a, b) => {
      if (a.is_dir !== b.is_dir) return a.is_dir ? -1 : 1;
      let v = 0;
      if (key === 'size') v = (a.size || 0) - (b.size || 0);
      else if (key === 'mtime') v = (a.mtime || 0) - (b.mtime || 0);
      else v = a.name.localeCompare(b.name, 'zh-CN', { numeric: true });
      return v * dir;
    });
    return list;
  }

  function iconFor(e) {
    const k = fmt.fileKind(e.name, e.is_dir);
    return `<span class="file-icon ${k.cls}">${ui.icon(e.type === 'link' ? 'link' : k.icon)}</span>`;
  }

  function rowActions(e) {
    return `${e.is_dir ? `<button class="icon-btn" data-act="open" data-path="${ui.esc(e.path)}" title="打开">${ui.icon('folder')}</button>` : `<button class="icon-btn" data-act="preview" data-path="${ui.esc(e.path)}" title="预览">${ui.icon('eye')}</button>`}
      <button class="icon-btn" data-act="download" data-path="${ui.esc(e.path)}" title="下载">${ui.icon('download')}</button>
      <button class="icon-btn" data-act="menu" data-path="${ui.esc(e.path)}" title="更多">${ui.icon('more')}</button>`;
  }

  function renderList(rows) {
    const allChecked = rows.length > 0 && rows.every((e) => selection.has(e.path));
    body.innerHTML = `<table class="file-table">
      <thead><tr>
        <th style="width:36px"><input type="checkbox" class="cbox" id="check-all" ${allChecked ? 'checked' : ''}></th>
        <th data-sort="name">名称 ${sort.key === 'name' ? (sort.dir > 0 ? '↑' : '↓') : ''}</th>
        <th data-sort="size" style="width:110px">大小 ${sort.key === 'size' ? (sort.dir > 0 ? '↑' : '↓') : ''}</th>
        <th data-sort="mtime" style="width:170px">修改时间 ${sort.key === 'mtime' ? (sort.dir > 0 ? '↑' : '↓') : ''}</th>
        <th style="width:80px">类型</th>
        <th style="width:130px"></th>
      </tr></thead>
      <tbody>${rows.map((e) => `
        <tr data-path="${ui.esc(e.path)}" class="${selection.has(e.path) ? 'selected' : ''}">
          <td><input type="checkbox" class="cbox" data-check="${ui.esc(e.path)}" ${selection.has(e.path) ? 'checked' : ''}></td>
          <td><div class="fname">${iconFor(e)}<b title="${ui.esc(e.name)}">${ui.esc(e.name)}</b>${e.type === 'link' ? `<span class="link-mark" title="${ui.esc(e.link_target || '')}">${ui.icon('link')}</span>` : ''}</div></td>
          <td class="col-size">${e.is_dir ? '—' : fmt.fmtBytes(e.size)}</td>
          <td class="col-time">${fmt.fmtDateTime(e.mtime)}</td>
          <td class="small muted">${fmt.fileKind(e.name, e.is_dir).label}</td>
          <td><div class="row-actions">${rowActions(e)}</div></td>
        </tr>`).join('')}</tbody></table>`;
  }

  function renderGrid(rows) {
    body.innerHTML = `<div class="file-grid">${rows.map((e) => {
      const k = fmt.fileKind(e.name, e.is_dir);
      const thumbable = !e.is_dir && fmt.isThumbable(e.name);
      const tiny = apiUrl('files.thumb', { path: e.path, tier: 'tiny', v: e.mtime });
      const thumb = thumbable
        ? `<img loading="lazy" decoding="async" src="${tiny}" alt="">`
        : ui.icon(e.type === 'link' ? 'link' : k.icon, 'xl');
      return `<div class="file-card ${selection.has(e.path) ? 'selected' : ''}" data-path="${ui.esc(e.path)}" title="${ui.esc(e.name)}">
        <input type="checkbox" class="cbox" data-check="${ui.esc(e.path)}" ${selection.has(e.path) ? 'checked' : ''}>
        ${fmt.isRaw(e.name) ? '<span class="pill raw-badge">RAW</span>' : ''}
        <div class="file-thumb">${thumb}</div>
        <div class="cname">${ui.esc(e.name)}</div>
        <div class="cmeta"><span>${e.is_dir ? '文件夹' : fmt.fmtBytes(e.size)}</span><span>${fmt.relTime(e.mtime)}</span></div>
      </div>`;
    }).join('')}</div>`;
  }

  function renderFooter(rows) {
    const dirs = rows.filter((e) => e.is_dir).length;
    const files = rows.length - dirs;
    el('fs-foot').innerHTML = `
      <span>${rows.length}/${totalCount || rows.length} 项 · ${dirs} 个文件夹 · ${files} 个文件</span>
      ${listing?.truncated ? '<span class="pill warn">已截断显示</span>' : ''}
      ${hasMore ? `<button class="btn sm ghost" id="fs-loadmore" ${loadingMore ? 'disabled' : ''}>${loadingMore ? '加载中…' : '加载更多'}</button>` : ''}
      <span class="spacer" style="flex:1"></span>
      ${listing ? `<span>可用 ${fmt.fmtBytes(listing.free)} · 共 ${fmt.fmtBytes(listing.capacity || listing.total)}</span>` : ''}
      <span class="mono ellipsis" style="max-width:40vw" title="${ui.esc(path)}">${ui.esc(path)}</span>`;
    const more = el('fs-loadmore');
    if (more) more.addEventListener('click', () => loadMore());
  }

  function renderSelection() {
    const bar = el('fs-selbar');
    if (!selection.size) { bar.hidden = true; bar.innerHTML = ''; return; }
    bar.hidden = false;
    bar.innerHTML = `<span>已选择 ${selection.size} 项</span>
      <button class="btn sm" data-sel="download">${ui.icon('download')}下载</button>
      <button class="btn sm" data-sel="copy">${ui.icon('copy')}复制</button>
      <button class="btn sm" data-sel="cut">${ui.icon('cut')}移动</button>
      <button class="btn sm" data-sel="cart">${ui.icon('cart')}加入购物车</button>
      <button class="btn sm" data-sel="zip">${ui.icon('archive')}压缩</button>
      <button class="btn sm" data-sel="delete">${ui.icon('trash')}删除</button>
      <button class="btn sm ghost" data-sel="clear">取消选择</button>`;
    bar.querySelectorAll('[data-sel]').forEach((b) => b.addEventListener('click', () => selectionAction(b.dataset.sel)));
  }

  function render() {
    if (search) { renderSearch(); renderSelection(); return; }
    const rows = sortedEntries();
    if (viewMode === 'grid') {
      renderGrid(rows);
      body.querySelectorAll('.file-thumb img').forEach((img) => {
        img.addEventListener('error', () => {
          const box = img.parentElement;
          if (box) box.innerHTML = `<div class="muted">${ui.icon('image', 'xl')}</div>`;
        }, { once: true });
      });
    } else renderList(rows);
    renderCrumb();
    renderFooter(rows);
    renderSelection();
    el('fs-hidden').classList.toggle('active', showHidden);
    el('fs-view').innerHTML = ui.icon(viewMode === 'list' ? 'grid' : 'list');
    el('fs-paste').hidden = !clipboard;
    el('fs-paste').innerHTML = `${ui.icon('clipboard')}粘贴${clipboard ? ` (${clipboard.paths.length})` : ''}`;
    bindBodyEvents(rows);
  }

  function bindBodyEvents(rows) {
    body.querySelectorAll('[data-check]').forEach((cb) => cb.addEventListener('click', (e) => {
      e.stopPropagation();
      toggleSelect(cb.dataset.check, cb.checked);
    }));
    const all = body.querySelector('#check-all');
    if (all) all.addEventListener('change', () => {
      if (all.checked) rows.forEach((e) => selection.add(e.path));
      else rows.forEach((e) => selection.delete(e.path));
      render();
    });
    body.querySelectorAll('tr[data-path], .file-card').forEach((r) => {
      r.addEventListener('click', (e) => {
        if (e.target.closest('input, button, a')) return;
        const entry = entries.find((x) => x.path === r.dataset.path);
        if (entry) openEntry(entry);
      });
      r.addEventListener('contextmenu', (e) => {
        e.preventDefault();
        const entry = entries.find((x) => x.path === r.dataset.path);
        if (entry) entryMenu(entry, e.clientX, e.clientY);
      });
    });
    body.querySelectorAll('[data-act]').forEach((b) => b.addEventListener('click', (e) => {
      e.stopPropagation();
      const entry = entries.find((x) => x.path === b.dataset.path);
      if (!entry) return;
      const act = b.dataset.act;
      if (act === 'open') openEntry(entry);
      if (act === 'preview') openPreview(entry);
      if (act === 'download') downloadEntry(entry);
      if (act === 'menu') {
        const rect = b.getBoundingClientRect();
        entryMenu(entry, rect.left, rect.bottom + 4);
      }
    }));
    body.querySelectorAll('th[data-sort]').forEach((th) => th.addEventListener('click', () => {
      const key = th.dataset.sort;
      sort = { key, dir: sort.key === key ? -sort.dir : 1 };
      render();
    }));
  }

  body.addEventListener('contextmenu', (e) => {
    if (e.target.closest('tr[data-path], .file-card')) return;
    e.preventDefault();
    blankMenu(e.clientX, e.clientY);
  });

  function toggleSelect(p, on) {
    if (on) selection.add(p); else selection.delete(p);
    renderSelection();
    body.querySelectorAll(`tr[data-path]`).forEach((tr) => tr.classList.toggle('selected', tr.dataset.path === p && on));
    body.querySelectorAll('.file-card').forEach((c) => c.classList.toggle('selected', c.dataset.path === p && on));
  }

  /* -------------------- navigation -------------------- */
  async function loadDir(p, opts = {}) {
    const seq = ++loadSeq;
    loading = true;
    loadingMore = false;
    search = null;
    if (!opts.silent) body.innerHTML = `<div class="boot-loading"><span class="spinner"></span><p>正在读取目录…</p></div>`;
    try {
      const d = await api.get('files.list', { path: p, hidden: showHidden ? 1 : 0, limit: 200, offset: 0 });
      if (seq !== loadSeq) return;
      listing = d;
      entries = d.items || [];
      hasMore = !!d.has_more;
      totalCount = Number(d.total || entries.length);
      path = d.path;
      if (!opts.keepSelection) selection = new Set();
      try {
        history.replaceState(null, '', `#/files?path=${encodeURIComponent(path)}`);
      } catch {
        /* file:// preview: replaceState is not available, keep the hash as-is */
      }
      ctx.setTitle('文件', path);
      render();
      renderTree();
    } catch (e) {
      if (seq !== loadSeq) return;
      body.innerHTML = ui.emptyState('无法打开目录', e.message || '', 'folder', `<button class="btn mt-12" id="fs-retry">重试</button>`);
      body.querySelector('#fs-retry')?.addEventListener('click', () => loadDir(path));
    } finally {
      if (seq === loadSeq) loading = false;
    }
  }

  async function loadMore() {
    if (!hasMore || loadingMore || search) return;
    const seq = loadSeq;
    const at = path;
    const offset = entries.length;
    loadingMore = true;
    renderFooter(sortedEntries());
    try {
      const d = await api.get('files.list', {
        path: at,
        hidden: showHidden ? 1 : 0,
        limit: 200,
        offset,
      });
      if (seq !== loadSeq || at !== path) return;
      listing = { ...(listing || {}), ...d, items: entries };
      const existing = new Set(entries.map((e) => e.path));
      for (const item of d.items || []) {
        if (!existing.has(item.path)) entries.push(item);
      }
      hasMore = !!d.has_more;
      totalCount = Number(d.total || entries.length);
      render();
    } catch (e) {
      if (seq === loadSeq) {
        ui.toast(e.message || '加载失败', 'bad');
        renderFooter(sortedEntries());
      }
    } finally {
      if (seq === loadSeq) loadingMore = false;
    }
  }

  function blankMenu(x, y) {
    ui.contextMenu([
      { label: '上传文件', icon: 'upload', action: () => el('fs-file-input').click() },
      { label: '上传文件夹', icon: 'upload', action: () => el('fs-dir-input').click() },
      { label: '新建文件夹', icon: 'folder-plus', action: () => newFolder() },
      { divider: true },
      { label: '粘贴', icon: 'clipboard', disabled: !clipboard, action: () => paste() },
      { label: '全选', icon: 'check', action: () => { entries.forEach((e) => selection.add(e.path)); render(); } },
      { label: '刷新', icon: 'refresh', action: () => loadDir(path) },
    ], x, y);
  }

  function entryMenu(e, x, y) {
    const items = [];
    if (e.is_dir) items.push({ label: '打开', icon: 'folder', action: () => openEntry(e) });
    else items.push({ label: '预览', icon: 'eye', action: () => openPreview(e) });
    items.push({ label: e.is_dir ? '下载为压缩包' : '下载', icon: 'download', action: () => downloadEntry(e) });
    items.push({ divider: true });
    items.push({ label: '重命名', icon: 'pencil', action: () => renameEntry(e) });
    items.push({ label: '复制', icon: 'copy', action: () => setClipboard('copy', [e.path]) });
    items.push({ label: '移动', icon: 'cut', action: () => setClipboard('cut', [e.path]) });
    items.push({ divider: true });
    items.push({ label: '压缩', icon: 'archive', action: () => zipPaths([e.path]) });
    if (!e.is_dir && /\.zip$/i.test(e.name)) items.push({ label: '解压缩', icon: 'archive', action: () => unzipPath(e) });
    items.push({ label: '属性', icon: 'info', action: () => showProps(e) });
    items.push({ label: '复制路径', icon: 'link', action: () => ctx.copy(e.path) });
    items.push({ divider: true });
    items.push({ label: '删除', icon: 'trash', danger: true, action: () => deletePaths([e.path]) });
    ui.contextMenu(items, x, y);
  }

  function openEntry(e) {
    if (e.is_dir) loadDir(e.path);
    else openPreview(e);
  }

  /* -------------------- operations -------------------- */
  function setClipboard(mode, paths) {
    clipboard = { mode, paths };
    ui.toast(`${mode === 'copy' ? '已复制' : '已剪切'} ${paths.length} 项，进入目标目录后粘贴`, 'ok');
    render();
  }

  async function paste() {
    if (!clipboard) return;
    try {
      const { job } = await api.post(clipboard.mode === 'cut' ? 'files.move' : 'files.copy', {
        paths: JSON.stringify(clipboard.paths),
        dest: path,
      });
      ctx.trackJob(job);
      ui.toast('已开始' + (clipboard.mode === 'cut' ? '移动' : '复制'), 'ok');
      if (clipboard.mode === 'cut') clipboard = null;
      render();
    } catch (e) { ui.toast(e.message || '操作失败', 'bad'); }
  }

  function newFolder() {
    const m = ui.openModal({
      title: '新建文件夹', size: 'narrow',
      body: `<div class="field"><label>文件夹名称</label><input class="input" id="new-name" autocomplete="off" placeholder="例如：照片备份"></div>`,
      footer: `<button class="btn" data-cancel>取消</button><button class="btn primary" data-ok>创建</button>`,
    });
    const input = m.el.querySelector('#new-name');
    setTimeout(() => input.focus(), 50);
    const submit = async () => {
      if (!input.value.trim()) return;
      try {
        await api.post('files.mkdir', { path, name: input.value.trim() });
        m.close();
        ui.toast('文件夹已创建', 'ok');
        loadDir(path, { keepSelection: true });
      } catch (e) { ui.toast(e.message || '创建失败', 'bad'); }
    };
    m.el.querySelector('[data-ok]').addEventListener('click', submit);
    m.el.querySelector('[data-cancel]').addEventListener('click', m.close);
    input.addEventListener('keydown', (e) => { if (e.key === 'Enter') submit(); });
  }

  function renameEntry(e) {
    const m = ui.openModal({
      title: '重命名', size: 'narrow',
      body: `<div class="field"><label>新名称</label><input class="input" id="rn-name" value="${ui.esc(e.name)}" autocomplete="off"></div>`,
      footer: `<button class="btn" data-cancel>取消</button><button class="btn primary" data-ok>保存</button>`,
    });
    const input = m.el.querySelector('#rn-name');
    setTimeout(() => { input.focus(); input.select(); }, 50);
    const submit = async () => {
      if (!input.value.trim() || input.value === e.name) { m.close(); return; }
      try {
        await api.post('files.rename', { path: e.path, name: input.value.trim() });
        m.close();
        ui.toast('已重命名', 'ok');
        loadDir(path, { keepSelection: true });
      } catch (err) { ui.toast(err.message || '重命名失败', 'bad'); }
    };
    m.el.querySelector('[data-ok]').addEventListener('click', submit);
    m.el.querySelector('[data-cancel]').addEventListener('click', m.close);
    input.addEventListener('keydown', (ev) => { if (ev.key === 'Enter') submit(); });
  }

  async function deletePaths(paths) {
    const names = paths.map((p) => fmt.basename(p));
    const ok = await ctx.confirm({
      title: '删除确认', danger: true, confirmText: '永久删除',
      message: `即将永久删除 ${paths.length} 项：<br><span class="mono small">${names.slice(0, 6).map(ui.esc).join('<br>')}${names.length > 6 ? '<br>…' : ''}</span><br><br>此操作不可撤销。`,
    });
    if (!ok) return;
    try {
      const { job } = await api.post('files.delete', { paths: JSON.stringify(paths) });
      ctx.trackJob(job);
      ui.toast('删除任务已开始', 'ok');
      paths.forEach((p) => cart.remove(p));
      selection.clear();
    } catch (e) { ui.toast(e.message || '删除失败', 'bad'); }
  }

  function downloadEntry(e) {
    if (e.is_dir) { zipDownload([e.path], { name: `${e.name}.zip`, source: e.path }); return; }
    const a = document.createElement('a');
    a.href = apiUrl('files.download', { path: e.path });
    a.download = e.name;
    document.body.appendChild(a);
    a.click();
    a.remove();
  }

  // Folder / multi-selection download: always goes through the download center,
  // which starts the browser download as soon as the ZIP is ready.
  async function zipDownload(paths, { name = '', source = '' } = {}) {
    try {
      const res = await downloads.startZip(paths, { auto: true, name, source });
      if (res.reused) ui.toast('已复用已生成的压缩包，开始下载', 'ok');
      else ui.toast('已加入下载中心，完成后自动下载', 'ok', { action: { label: '下载中心', href: '#/downloads' } });
    } catch (err) { ui.toast(err.message || '打包失败', 'bad'); }
  }

  async function zipPaths(paths, downloadAfter = false, opts = {}) {
    if (downloadAfter) { await zipDownload(paths, opts); return; }
    try {
      await downloads.startZip(paths, { auto: false, source: opts.source || '压缩' });
      ui.toast('压缩任务已开始，完成后可在下载中心下载', 'ok', { action: { label: '下载中心', href: '#/downloads' } });
    } catch (e) { ui.toast(e.message || '压缩失败', 'bad'); }
  }

  async function unzipPath(e) {
    const ok = await ctx.confirm({ title: '解压缩', message: `将 ${ui.esc(e.name)} 解压到同级目录下的同名文件夹，是否继续？`, confirmText: '开始解压' });
    if (!ok) return;
    try {
      const { job } = await api.post('files.unzip', { path: e.path });
      ctx.trackJob(job);
      ui.toast('解压任务已开始', 'ok');
    } catch (err) { ui.toast(err.message || '解压失败', 'bad'); }
  }

  function selectionAction(act) {
    const paths = [...selection];
    if (act === 'clear') { selection.clear(); render(); return; }
    if (act === 'download') {
      if (paths.length === 1) {
        const e = entries.find((x) => x.path === paths[0]);
        if (e) downloadEntry(e);
      } else zipPaths(paths, true, { source: '多选' });
    }
    if (act === 'cart') {
      const selected = entries.filter((e) => paths.includes(e.path));
      const n = cart.addMany(selected);
      ui.toast(n ? `已加入购物车：${n} 项` : '没有可加入的项目', n ? 'ok' : 'warn');
      return;
    }
    if (act === 'delete') deletePaths(paths);
    if (act === 'copy') setClipboard('copy', paths);
    if (act === 'cut') setClipboard('cut', paths);
    if (act === 'zip') zipPaths(paths);
  }

  /* -------------------- upload -------------------- */
  function runPool(items, limit, worker) {
    let idx = 0;
    const runners = Array.from({ length: Math.min(limit, items.length) }, async () => {
      while (idx < items.length) {
        const my = idx++;
        await worker(items[my], my);
      }
    });
    return Promise.all(runners);
  }

  function promptUpload(files) {
    const list = Array.from(files || []).filter((f) => f && (f.file ? f.file.size >= 0 : f.size >= 0));
    if (!list.length) return;
    if (!listing?.writable) { ui.toast('当前目录不可写', 'bad'); return; }
    const total = list.reduce((s, f) => s + (f.file ? f.file.size : f.size), 0);
    const uploadTarget = path;
    const m = ui.openModal({
      title: '上传到 ' + fmt.basename(path),
      subtitle: `${list.length} 个文件 · ${fmt.fmtBytes(total)}`,
      size: 'narrow', closeOnBackdrop: false,
      body: `<div class="field"><label>同名文件</label>
        <select class="select" id="up-conflict">
          <option value="rename">自动重命名</option>
          <option value="overwrite">覆盖</option>
          <option value="skip">跳过</option>
        </select></div>
        <p class="hint">文件会加入全局上传队列。关闭窗口、切换页面都不会中断；可在右上角购物车/上传队列中查看进度。文件夹结构会保留。</p>`,
      footer: `<button class="btn" data-cancel>取消</button><button class="btn primary" data-ok>${ui.icon('upload')}加入上传队列</button>`,
    });
    m.el.querySelector('[data-cancel]').addEventListener('click', m.close);
    m.el.querySelector('[data-ok]').addEventListener('click', () => {
      const conflict = m.el.querySelector('#up-conflict')?.value || 'rename';
      m.close();
      const batch = transfers.add(uploadTarget, list, {
        conflict,
        onDone: (s) => {
          if (path === uploadTarget) loadDir(uploadTarget, { keepSelection: true, silent: true });
          ui.toast(`上传完成：成功 ${s.done} 个${s.error ? `，失败 ${s.error} 个` : ''}`, s.error ? 'warn' : 'ok', { ttl: 6000 });
        },
      });
      if (batch.tasks.length) openCart('upload');
    });
  }

  /* -------------------- preview -------------------- */
  function imageEntries() {
    return entries.filter((e) => !e.is_dir && (fmt.isPreviewableImage(e.name) || fmt.isRaw(e.name)));
  }

  async function openPreview(e) {
    const m = ui.openModal({ title: e.name, subtitle: fmt.fmtBytes(e.size), size: 'wide', body: `<div class="boot-loading"><span class="spinner"></span></div>`, footer: `<a class="btn sm ghost" href="${apiUrl('files.raw', { path: e.path })}" target="_blank">${ui.icon('external')}原文件</a><a class="btn sm" href="${apiUrl('files.download', { path: e.path })}">${ui.icon('download')}下载</a><button class="btn primary" data-close>关闭</button>` });
    m.el.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', m.close));
    let previewHTML = '';
    try {
      const p = await api.get('files.preview', { path: e.path }, 60000);
      const raw = apiUrl('files.raw', { path: e.path });
      const previewSrc = apiUrl('files.thumb', { path: e.path, tier: 'preview', v: e.mtime });
      m.el.querySelector('.card-sub').textContent = `${p.mime || ''} · ${fmt.fmtBytes(p.size)}`;
      if (p.kind === 'raw' && p.preview === false) {
        previewHTML = ui.emptyState('该 RAW 没有内嵌预览', '可以下载原文件，用相机厂商软件或 Lightroom 打开。', 'image');
      } else if (p.kind === 'image' || p.kind === 'raw') {
        const imgs = imageEntries();
        const idx = imgs.findIndex((x) => x.path === e.path);
        previewHTML = `<div style="display:grid;place-items:center;background:var(--surface-2);border-radius:12px;min-height:240px;position:relative">
          <img src="${previewSrc}" alt="${ui.esc(e.name)}" decoding="async" style="max-height:66vh;max-width:100%;border-radius:8px;display:block">
          ${idx > 0 ? `<button class="btn sm" data-prev style="position:absolute;left:10px;top:50%">${ui.icon('chevron-left')}</button>` : ''}
          ${idx >= 0 && idx < imgs.length - 1 ? `<button class="btn sm" data-next style="position:absolute;right:10px;top:50%">${ui.icon('chevron-right')}</button>` : ''}
        </div>${p.kind === 'raw' ? '<div class="mt-8 muted small">RAW 文件使用相机内嵌预览；原文件可下载。</div>' : ''}`;
      } else if (p.kind === 'video') {
        previewHTML = `<video controls preload="metadata" playsinline style="width:100%;max-height:66vh;border-radius:12px;background:#000" src="${raw}"></video>`;
      } else if (p.kind === 'audio') {
        previewHTML = `<div class="card flat" style="text-align:center;padding:40px"><div style="font-size:52px;margin-bottom:16px">${ui.icon('music', 'xl')}</div><audio controls preload="metadata" style="width:100%" src="${raw}"></audio></div>`;
      } else if (p.kind === 'pdf') {
        previewHTML = `<iframe src="${raw}" style="width:100%;height:66vh;border:0;border-radius:12px;background:#fff"></iframe>`;
      } else if (p.kind === 'text') {
        previewHTML = `<div class="row-flex mb-8"><span class="pill muted">${ui.esc(p.encoding || 'utf-8')}</span>${p.truncated ? '<span class="pill warn">已截断</span>' : ''}</div><pre class="logbox" style="max-height:58vh">${ui.esc(p.content || '')}</pre>`;
      } else if (p.kind === 'archive') {
        previewHTML = `<div class="muted small mb-8">压缩包内 ${p.entry_count} 个条目（最多显示 400 个）</div>
          <div class="table-wrap" style="max-height:56vh"><table class="tbl"><thead><tr><th>名称</th><th class="num">大小</th></tr></thead><tbody>
          ${(p.entries || []).map((x) => `<tr><td class="mono">${ui.esc(x.name)}</td><td class="num">${x.size === null ? '—' : fmt.fmtBytes(x.size)}</td></tr>`).join('') || '<tr><td colspan="2" class="muted">空压缩包</td></tr>'}
          </tbody></table></div>`;
      } else {
        previewHTML = ui.emptyState('该格式不支持预览', '可以下载后在本机打开', 'file');
      }
      m.setBody(previewHTML);
      if (p.kind === 'image' || p.kind === 'raw') {
        const imgs = imageEntries();
        const idx = imgs.findIndex((x) => x.path === e.path);
        m.el.querySelector('[data-prev]')?.addEventListener('click', () => { m.close(); openPreview(imgs[idx - 1]); });
        m.el.querySelector('[data-next]')?.addEventListener('click', () => { m.close(); openPreview(imgs[idx + 1]); });
      }
    } catch (err) {
      m.setBody(ui.emptyState('预览失败', err.message || '', 'alert-circle'));
    }
  }

  /* -------------------- properties -------------------- */
  async function showProps(e) {
    const m = ui.openModal({ title: '属性', subtitle: e.name, body: `<div class="skeleton" style="height:180px"></div>` });
    try {
      const s = await api.get('files.stat', { path: e.path });
      m.setBody(`
        <div class="name-cell mb-16">
          <span class="file-icon ${fmt.fileKind(s.name, s.is_dir).cls}">${ui.icon(fmt.fileKind(s.name, s.is_dir).icon)}</span>
          <div class="txt"><b>${ui.esc(s.name)}</b><small>${ui.esc(s.path)}</small></div>
        </div>
        <dl class="kv">
          <dt>类型</dt><dd>${s.is_dir ? '文件夹' : (fmt.fileKind(s.name, false).label + (s.mime ? ` · ${ui.esc(s.mime)}` : ''))}</dd>
          <dt>大小</dt><dd data-size>${s.is_dir ? '—' : fmt.fmtBytes(s.size)}</dd>
          <dt>修改时间</dt><dd>${fmt.fmtDateTime(s.mtime)}</dd>
          <dt>权限</dt><dd class="mono">${ui.esc(s.mode)} · ${s.uid}/${s.gid}</dd>
          <dt>路径</dt><dd class="mono">${ui.esc(s.realpath)}</dd>
          ${s.link_target ? `<dt>链接目标</dt><dd class="mono">${ui.esc(s.link_target)}</dd>` : ''}
        </dl>
        ${s.is_dir ? `<div class="row-flex mt-16"><button class="btn sm" id="calc-size">${ui.icon('activity')}计算目录大小</button><span class="muted small" id="calc-state"></span></div>` : ''}`);
      if (s.is_dir) {
        m.el.querySelector('#calc-size').addEventListener('click', async (ev) => {
          const btn = ev.currentTarget;
          btn.disabled = true;
          m.el.querySelector('#calc-state').textContent = '正在后台计算…';
          try {
            const { job } = await api.post('files.du', { path: s.path });
            ctx.trackJob(job);
            const un = ctx.onJobDone((done) => {
              if (done.id === job.id) {
                if (done.status === 'done') {
                  m.el.querySelector('[data-size]').textContent = fmt.fmtBytes(done.result?.bytes || 0);
                  m.el.querySelector('#calc-state').textContent = '';
                } else {
                  m.el.querySelector('#calc-state').textContent = '计算失败';
                }
                un?.();
              }
            });
          } catch (err) {
            m.el.querySelector('#calc-state').textContent = err.message || '失败';
          }
        });
      }
    } catch (err) {
      m.setBody(ui.emptyState('无法读取属性', err.message || '', 'alert-circle'));
    }
  }

  /* -------------------- search -------------------- */
  async function runSearch(q) {
    if (!q) { search = null; loadDir(path); return; }
    body.innerHTML = `<div class="boot-loading"><span class="spinner"></span><p>正在搜索…</p></div>`;
    try {
      const r = await api.get('files.search', { path, q, limit: 300 }, 30000);
      search = { q, ...r };
      renderSearch();
    } catch (e) {
      search = null;
      body.innerHTML = ui.emptyState('搜索失败', e.message || '', 'search');
    }
  }

  function renderSearch() {
    if (!search) return;
    const items = search.items || [];
    body.innerHTML = `
      <div class="selection-bar" style="background:var(--surface-2);color:var(--text-2)">${ui.icon('search')} “${ui.esc(search.q)}” 找到 ${items.length} 项 ${search.truncated ? '（已截断）' : ''}<span style="flex:1"></span><button class="btn sm" id="search-exit">返回当前目录</button></div>
      <table class="file-table"><thead><tr><th>名称</th><th style="width:120px">大小</th><th style="width:220px">所在位置</th></tr></thead><tbody>
      ${items.map((e) => `<tr data-path="${ui.esc(e.path)}" class="open"><td><div class="fname">${iconFor(e)}<b>${ui.esc(e.name)}</b></div></td><td class="col-size">${e.is_dir ? '—' : fmt.fmtBytes(e.size)}</td><td class="col-time ellipsis">${ui.esc(fmt.parentOf(e.path))}</td></tr>`).join('') || `<tr><td colspan="3">${ui.emptyState('没有匹配的文件', '', 'search')}</td></tr>`}
      </tbody></table>`;
    body.querySelector('#search-exit')?.addEventListener('click', () => { search = null; el('fs-search').value = ''; loadDir(path); });
    body.querySelectorAll('tr[data-path]').forEach((tr) => tr.addEventListener('click', () => {
      const item = items.find((x) => x.path === tr.dataset.path);
      if (!item) return;
      if (item.is_dir) { search = null; loadDir(item.path); }
      else openPreview(item);
    }));
  }

  /* -------------------- events -------------------- */
  el('fs-up').addEventListener('click', () => { if (listing?.parent) loadDir(listing.parent); });
  el('fs-upload').addEventListener('click', () => el('fs-file-input').click());
  el('fs-upload-dir').addEventListener('click', () => el('fs-dir-input').click());
  el('fs-tree').addEventListener('click', () => el('fs-side').classList.toggle('show'));
  el('fs-file-input').addEventListener('change', (e) => { promptUpload(e.target.files); e.target.value = ''; });
  el('fs-dir-input').addEventListener('change', (e) => { promptUpload(e.target.files); e.target.value = ''; });
  el('fs-newdir').addEventListener('click', newFolder);
  el('fs-hidden').addEventListener('click', () => {
    showHidden = !showHidden;
    localStorage.setItem(HIDDEN_KEY, showHidden ? '1' : '0');
    loadDir(path, { keepSelection: true });
  });
  el('fs-view').addEventListener('click', () => {
    viewMode = viewMode === 'list' ? 'grid' : 'list';
    localStorage.setItem(VIEW_KEY, viewMode);
    render();
  });
  el('fs-paste').addEventListener('click', paste);
  el('fs-search').addEventListener('keydown', (e) => {
    if (e.key === 'Enter') runSearch(e.target.value.trim());
    if (e.key === 'Escape') { e.target.value = ''; search = null; loadDir(path); }
  });
  root.addEventListener('keydown', (e) => {
    if (e.target.matches('input, textarea, select')) return;
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'a') {
      e.preventDefault();
      entries.forEach((x) => selection.add(x.path));
      renderSelection();
      body.querySelectorAll('tr[data-path], .file-card').forEach((r) => r.classList.add('selected'));
    }
    if (e.key === 'Escape' && selection.size) { selection.clear(); render(); }
    if (e.key === 'Delete' && selection.size) deletePaths([...selection]);
    if (e.key === 'F2' && selection.size === 1) {
      const e2 = entries.find((x) => x.path === [...selection][0]);
      if (e2) renameEntry(e2);
    }
  });

  // drag & drop
  const panel = root.querySelector('.files-panel');
  ['dragenter', 'dragover'].forEach((ev) => panel.addEventListener(ev, (e) => { e.preventDefault(); body.classList.add('dragover'); }));
  ['dragleave', 'drop'].forEach((ev) => panel.addEventListener(ev, (e) => { e.preventDefault(); if (ev === 'drop' || !panel.contains(e.relatedTarget)) body.classList.remove('dragover'); }));
  panel.addEventListener('drop', async (e) => {
    e.preventDefault();
    const dt = e.dataTransfer;
    if (!dt) return;
    try {
      const entries = await transfers.collectDataTransfer(dt);
      if (entries.length) promptUpload(entries);
    } catch { /* ignore */ }
  });

  const onPaste = (e) => {
    const target = e.target;
    if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable)) return;
    const files = Array.from(e.clipboardData?.files || []);
    if (files.length) { e.preventDefault(); promptUpload(files); }
  };
  document.addEventListener('paste', onPaste);

  offJobs.push(ctx.onJobDone((job) => {
    if (['delete', 'copy', 'move', 'zip', 'unzip'].includes(job.type)) {
      loadDir(path, { keepSelection: true, silent: true });
    }
  }));

  try {
    const s = await api.get('storage');
    shares = s.shares || [];
  } catch { shares = []; }

  if (!roots.length) {
    body.innerHTML = ui.emptyState('无法读取根目录', '请检查后端状态', 'alert-circle');
    return { destroy() { document.removeEventListener('paste', onPaste); offJobs.forEach((f) => f?.()); } };
  }

  renderTree();
  await loadDir(path);

  return {
    destroy() { document.removeEventListener('paste', onPaste); offJobs.forEach((f) => f?.()); ctx.setTitle('文件', '浏览与管理 NAS 文件'); },
    async refresh() { await loadDir(path, { keepSelection: true }); },
  };
}
