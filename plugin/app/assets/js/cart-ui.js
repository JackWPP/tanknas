// Global cart drawer: selection, thumbnails, batch ZIP download.
import { apiUrl } from './api.js';
import * as cart from './cart.js';
import * as ui from './ui.js';
import * as fmt from './fmt.js';
import * as downloads from './downloads.js';

let initialized = false;
let root = null;
let btn = null;
let badge = null;
let tab = 'cart';
let zipId = null;
let showAll = false;

function esc(s) { return ui.esc(String(s || '')); }

function itemThumb(item) {
  if (item.is_dir) return ui.icon('folder', 'lg');
  if (item.kind === 'video') {
    return `<img loading="lazy" src="${apiUrl('media.poster', { path: item.path, v: item.mtime })}" alt="">`;
  }
  const ext = String(item.name || '').split('.').pop().toLowerCase();
  if (['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'avif', 'heic', 'heif', 'nef', 'cr2', 'cr3', 'arw', 'dng', 'orf', 'rw2', 'raf', 'srw'].includes(ext)) {
    return `<img loading="lazy" src="${apiUrl('files.thumb', { path: item.path, tier: 'tiny', v: item.mtime })}" alt="">`;
  }
  return ui.icon(fmt.fileKind(item.name, false).icon, 'lg');
}

function row(item) {
  const parent = item.path.slice(0, item.path.lastIndexOf('/')) || '/';
  const size = item.is_dir ? '文件夹' : (Number.isFinite(item.size) ? fmt.fmtBytes(item.size) : '—');
  return `<div class="cart-row" data-path="${esc(item.path)}">
    <div class="cart-thumb">${itemThumb(item)}</div>
    <div class="cart-txt"><b title="${esc(item.name)}">${esc(item.name)}</b><small title="${esc(parent)}">${esc(parent)}</small></div>
    <span class="cart-size">${size}</span>
    <button class="icon-btn cart-remove" data-cart-remove="${esc(item.path)}" title="移出购物车">${ui.icon('x')}</button>
  </div>`;
}

function currentZipEntry() {
  if (!zipId) return null;
  return downloads.state().entries.find((e) => String(e.id) === String(zipId)) || null;
}

function zipStatus() {
  const e = currentZipEntry();
  if (!e) return '';
  if (e.status === 'done') {
    if (e.available === false) return '<div class="cart-ziperr">压缩包已过期，请重新打包</div>';
    return `<div class="cart-zipdone">ZIP 已生成（${fmt.fmtBytes(e.size || 0)}）<a class="btn sm primary" href="${downloads.downloadUrl(e.id)}" download>${ui.icon('download')}下载 ZIP</a></div>`;
  }
  if (e.status === 'error') {
    return `<div class="cart-ziperr">打包失败：${esc(e.error || e.message || '未知错误')} <button class="btn sm ghost" data-cart-retry>重试</button></div>`;
  }
  if (e.status === 'cancelled') return '<div class="cart-zipdone muted">已取消打包</div>';
  const pct = Math.max(0, Math.round(e.progress || 0));
  return `<div class="cart-zipstatus"><span class="spinner"></span><span>${e.status === 'queued' ? '排队中' : `正在打包 ${pct}%`} · ${esc(e.message || '')}</span></div>`;
}

function render() {
  if (!root) return;
  const items = cart.list();
  const d = cart.summary();
  const shown = showAll ? items : items.slice(0, 120);
  const zipEntry = currentZipEntry();
  const zipActive = !!zipEntry && ['queued', 'running'].includes(zipEntry.status);
  root.innerHTML = `<div class="cart-backdrop" data-cart-close></div>
    <aside class="cart-drawer" role="dialog" aria-label="购物车">
      <header class="cart-head">
        <div><h3>购物车</h3><sub>${d.count} 项 · ${d.unknownSize ? '含文件夹' : fmt.fmtBytes(d.size)}</sub></div>
        <button class="icon-btn" data-cart-close title="关闭">${ui.icon('x')}</button>
      </header>
      <div class="cart-tabs">
        <button class="${tab === 'cart' ? 'active' : ''}" data-cart-tab="cart">已选 <span>${d.count}</span></button>
        <button class="${tab === 'upload' ? 'active' : ''}" data-cart-tab="upload">上传队列</button>
      </div>
      ${tab === 'upload' ? '<div id="cart-upload-body"></div>' : `
      <div class="cart-body" id="cart-list">
        ${items.length ? shown.map(row).join('') : ui.emptyState('购物车是空的', '在文件页勾选后点“加入购物车”，或在媒体页点卡片上的 +', 'archive')}
        ${items.length > shown.length ? `<button class="btn sm ghost cart-more" data-cart-more>显示更多（${items.length - shown.length}）</button>` : ''}
      </div>
      <footer class="cart-foot">
        ${zipStatus()}
        <div class="cart-foot-main">
          <span class="cart-total">${d.count} 项${d.unknownSize ? '' : ` · ${fmt.fmtBytes(d.size)}`}</span>
          <button class="btn sm ghost" data-cart-clear ${items.length ? '' : 'disabled'}>清空</button>
          <button class="btn primary" data-cart-download ${items.length && !zipActive ? '' : 'disabled'}>${ui.icon('download')}打包下载</button>
        </div>
        <div class="hint small">媒体文件以“仅存储”方式打包；大文件在后台生成，完成后自动下载，可在${'<a href="#/downloads">下载中心</a>'}查看进度。</div>
      </footer>`}
    </aside>`;
  root.querySelectorAll('.cart-thumb img').forEach((img) => {
    img.addEventListener('error', () => { img.style.display = 'none'; }, { once: true });
  });
  if (tab === 'upload') {
    import('./transfers-ui.js').then((m) => m.renderInto(root.querySelector('#cart-upload-body'))).catch(() => {
      const b = root.querySelector('#cart-upload-body');
      if (b) b.innerHTML = ui.emptyState('上传队列不可用', '', 'alert-circle');
    });
  }
}

function updateBadge() {
  if (!badge) return;
  const n = cart.count();
  badge.textContent = String(n > 999 ? '999+' : n);
  badge.hidden = n === 0;
  if (btn) btn.classList.toggle('has-cart', n > 0);
}

function open() {
  if (!root) return;
  root.hidden = false;
  root.classList.add('show');
  render();
}

function close() {
  if (!root) return;
  root.classList.remove('show');
  root.hidden = true;
}

function zipName() {
  const d = new Date();
  const p = (n) => String(n).padStart(2, '0');
  return `TankNAS-${d.getFullYear()}${p(d.getMonth() + 1)}${p(d.getDate())}-${p(d.getHours())}${p(d.getMinutes())}.zip`;
}

async function startDownload() {
  const items = cart.list();
  if (!items.length) return;
  if (currentZipEntry() && ['queued', 'running'].includes(currentZipEntry().status)) return;
  zipId = null;
  if (items.length === 1 && !items[0].is_dir) {
    const a = document.createElement('a');
    a.href = apiUrl('files.download', { path: items[0].path });
    a.download = items[0].name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    ui.toast('开始下载', 'ok');
    return;
  }
  try {
    const res = await downloads.startZip(items.map((x) => x.path), {
      auto: true,
      name: zipName(),
      source: '购物车',
    });
    zipId = (res.entry && res.entry.id) || (res.job && res.job.id) || null;
    ui.toast(res.reused ? '已复用已生成的压缩包，开始下载' : '已加入下载中心，完成后自动下载', 'ok', { action: { label: '下载中心', href: '#/downloads' } });
    render();
  } catch (e) {
    ui.toast(e.message || '打包失败', 'bad');
  }
}

export function openCart(tabName = 'cart') {
  tab = tabName;
  open();
}

export function initCartUI() {
  if (initialized) return;
  initialized = true;
  btn = document.getElementById('cart-btn');
  badge = document.getElementById('cart-badge');
  root = document.getElementById('cart-panel');
  if (!root) {
    root = document.createElement('div');
    root.id = 'cart-panel';
    document.body.appendChild(root);
  }
  root.hidden = true;
  updateBadge();
  cart.subscribe(() => { updateBadge(); if (root?.classList.contains('show')) render(); });
  downloads.subscribe(() => { if (root && root.classList.contains('show')) render(); });
  btn?.addEventListener('click', () => { if (root.classList.contains('show')) close(); else open(); });
  root.addEventListener('click', async (e) => {
    if (e.target.closest('[data-cart-close]')) { close(); return; }
    const rm = e.target.closest('[data-cart-remove]');
    if (rm) { cart.remove(rm.dataset.cartRemove); render(); return; }
    if (e.target.closest('[data-cart-clear]')) { cart.clear(); zipId = null; render(); return; }
    if (e.target.closest('[data-cart-more]')) { showAll = true; render(); return; }
    if (e.target.closest('[data-cart-download]')) { startDownload(); return; }
    if (e.target.closest('[data-cart-retry]') && zipId) {
      try {
        const res = await downloads.retry(zipId);
        zipId = (res.entry && res.entry.id) || zipId;
        render();
      } catch (err) { ui.toast(err.message || '重试失败', 'bad'); }
      return;
    }
    const tb = e.target.closest('[data-cart-tab]');
    if (tb) { tab = tb.dataset.cartTab; render(); }
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && root.classList.contains('show')) close();
  });
  const q = new URLSearchParams(location.search);
  if (q.get('cart') === '1') {
    if (q.get('carttab') === 'upload') tab = 'upload';
    setTimeout(open, 450);
  }
}

export default { initCartUI, openCart };
