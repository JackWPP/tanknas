// Upload queue panel rendered inside the global cart drawer.
import * as transfers from './transfers.js';
import * as ui from './ui.js';
import * as fmt from './fmt.js';

let container = null;
let subscribed = false;

function esc(s) { return ui.esc(String(s || '')); }
function rate(n) { return `${fmt.fmtBytes(Math.max(0, n || 0))}/s`; }

function statusText(t) {
  if (t.status === 'queued') return '等待中';
  if (t.status === 'running') return `${fmt.fmtBytes(t.done)} / ${fmt.fmtBytes(t.size)}${t.speed ? ` · ${rate(t.speed)}` : ''}`;
  if (t.status === 'paused') return '已暂停';
  if (t.status === 'done') return t.skipped ? '已跳过（同名文件）' : '已完成';
  if (t.status === 'canceled') return '已取消';
  return t.error || '失败';
}

function row(t) {
  const pct = t.size ? Math.min(100, Math.floor((t.done / t.size) * 100)) : (t.status === 'done' ? 100 : 0);
  const actions = [];
  if (t.status === 'running' || t.status === 'queued') actions.push(`<button class="btn sm ghost" data-transfer-act="pause" data-id="${t.id}">暂停</button>`);
  if (t.status === 'paused' || t.status === 'error') actions.push(`<button class="btn sm" data-transfer-act="resume" data-id="${t.id}">继续</button>`);
  if (t.status === 'error' || t.status === 'canceled') actions.push(`<button class="btn sm ghost" data-transfer-act="retry" data-id="${t.id}">重试</button>`);
  if (!['done', 'canceled'].includes(t.status)) actions.push(`<button class="btn sm ghost" data-transfer-act="cancel" data-id="${t.id}">取消</button>`);
  return `<div class="transfer-row ${t.status}">
    <div class="transfer-top"><b title="${esc(t.name)}">${esc(t.name)}</b><span>${fmt.fmtBytes(t.size)}</span></div>
    <div class="transfer-target mono" title="${esc(t.dir)}">${esc(t.dir)}</div>
    <div class="bar"><i style="width:${pct}%"></i></div>
    <div class="transfer-bottom"><span>${esc(statusText(t))}</span><span class="transfer-actions">${actions.join('')}</span></div>
  </div>`;
}

function render() {
  if (!container) return;
  const s = transfers.summary();
  const list = transfers.list();
  container.innerHTML = `<div class="transfer-head">
      <div><b>上传队列</b><small>${s.total ? `${s.done}/${s.total} 完成 · ${fmt.fmtBytes(s.received)}/${fmt.fmtBytes(s.bytes)}` : '暂无上传任务'}</small></div>
      <div class="transfer-head-actions">
        <button class="btn sm ghost" data-transfer-all="pause" ${list.some((t) => ['queued', 'running'].includes(t.status)) ? '' : 'disabled'}>全部暂停</button>
        <button class="btn sm ghost" data-transfer-all="resume" ${list.some((t) => t.status === 'paused') ? '' : 'disabled'}>全部继续</button>
      </div>
    </div>
    <div class="transfer-list">${list.length ? list.map(row).join('') : ui.emptyState('没有上传任务', '在文件页/媒体页选择文件，或拖拽文件到这里。', 'upload')}</div>
    ${list.some((t) => ['done', 'canceled'].includes(t.status)) ? '<button class="btn sm ghost transfer-clear" data-transfer-clear>清理已完成</button>' : ''}`;
}

function onClick(e) {
  const all = e.target.closest('[data-transfer-all]');
  if (all) { all.dataset.transferAll === 'pause' ? transfers.pauseAll() : transfers.resumeAll(); return; }
  if (e.target.closest('[data-transfer-clear]')) { transfers.clearDone(); return; }
  const b = e.target.closest('[data-transfer-act]');
  if (!b) return;
  const t = transfers.list().find((x) => x.id === b.dataset.id);
  if (!t) return;
  if (b.dataset.transferAct === 'pause') transfers.pause(t);
  else if (b.dataset.transferAct === 'resume') transfers.resume(t);
  else if (b.dataset.transferAct === 'cancel') transfers.cancel(t);
  else if (b.dataset.transferAct === 'retry') transfers.retry(t);
}

export function renderInto(el) {
  if (container !== el) {
    container = el;
    container.addEventListener('click', onClick);
  }
  if (!subscribed) {
    subscribed = true;
    transfers.subscribe(() => { if (container) render(); });
  }
  render();
}
