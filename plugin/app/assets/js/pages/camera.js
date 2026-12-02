// 监控回放：小米摄像头录像的时间轴浏览与连播。
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';
import * as downloads from '../downloads.js';

const COLORS = ['var(--primary)', 'var(--ok)', 'var(--warn)', 'var(--info)', 'var(--bad)'];
const WEEK = ['日', '一', '二', '三', '四', '五', '六'];
const DAY = 86400;
const ZOOMS = [
  { s: DAY, label: '24h' },
  { s: 21600, label: '6h' },
  { s: 3600, label: '1h' },
  { s: 900, label: '15m' },
];

const pad = (n) => String(n).padStart(2, '0');
const clamp = (v, lo, hi) => Math.max(lo, Math.min(hi, v));
const dayStartOf = (date) => new Date(`${date}T00:00:00`).getTime() / 1000;
const localDate = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

// 摄像头 RTC 和 NAS 不一致时，时间轴会显示「过去」的日期，必须说明原因
function skewWarn(status) {
  const bad = ((status && status.cameras) || []).filter((c) => Math.abs(Number(c.skew) || 0) > 300);
  if (!bad.length) return '';
  const text = bad.map((c) => `${camLabel(c)} ${c.skew > 0 ? '慢' : '快'} ${fmt.fmtUptime(Math.abs(c.skew))}`).join('，');
  return `<div class="alert-item warning mt-12">${ui.icon('clock')}<div><b>摄像头时钟与 NAS 不一致</b>
    <p>${ui.esc(text)}。回放的日期时间以摄像头自己的时钟为准，所以会和你手机上的当前时间对不上；在米家 App 里重新同步一次摄像头时间即可。</p></div></div>`;
}

// 小米摄像头普遍是 HEVC(H.265)，很多浏览器解不了，提前说明比播放失败友好
let hevcOk = null;
function supportsHevc() {
  if (hevcOk !== null) return hevcOk;
  try {
    const v = document.createElement('video');
    hevcOk = !!(v.canPlayType('video/mp4; codecs="hvc1.1.6.L120.90"')
      || v.canPlayType('video/mp4; codecs="hev1.1.6.L120.90"'));
  } catch { hevcOk = false; }
  return hevcOk;
}

function hevcWarn() {
  if (supportsHevc()) return '';
  return `<div class="alert-item warning mt-12">${ui.icon('film')}<div><b>当前浏览器解不了 H.265/HEVC</b>
    <p>正常情况下播放会交给开发机转码成 H.264，任何浏览器都能看。
    如果出现黑屏或只有声音，说明转码服务（192.168.31.197:8091）不可用，此时会回退成原始 HEVC：
    Safari 可用，其余浏览器请点片段右侧的下载按钮，用 VLC / IINA 打开。</p></div></div>`;
}

/** XiaomiCamera_00_B888807C6760 -> B888807C6760，纯 ID 时显示得干净些 */
function camLabel(c) {
  if (c.name && c.name !== c.id) return c.name;
  const m = /^XiaomiCamera_\d+_([0-9A-Za-z]+)$/.exec(c.id);
  return m ? m[1] : c.id;
}

export async function mount(root, ctx) {
  let status = null;
  let activeCam = '';          // '' = 全部摄像头
  let activeDate = '';
  let days = [];
  let segs = [];
  let cur = -1;
  let dayStart = 0;
  let viewSpan = DAY;          // 时间轴可视跨度（秒）
  let viewStart = 0;           // 可视起点（当天秒偏移）
  let drag = null;
  let autoTimer = null;
  let listLimit = 120;
  const colorOf = new Map();

  const el = (id) => root.querySelector(`#${id}`);
  // 后端不再逐段下发 url/thumb，这里按 path 现拼，单日响应体小一半
  const streamUrl = (p) => `api.php?action=camera.stream&path=${encodeURIComponent(p)}`;
  const thumbUrl = (p) => `api.php?action=camera.thumb&path=${encodeURIComponent(p)}`;
  // 播放走 camera.play：开发机在线就转码成 H.264，离线自动回退原始 HEVC
  const playUrl = (p, t = 0) => `api.php?action=camera.play&path=${encodeURIComponent(p)}&q=1080${t ? `&t=${t}` : ''}`;
  ctx.setTopActions('');

  root.innerHTML = `
    <div class="grid g12">
      <div class="card col-12" id="cam-summary"><div class="skeleton" style="height:96px"></div></div>
      <div class="card col-12" id="cam-main"><div class="skeleton" style="height:320px"></div></div>
    </div>`;

  /* ------------------------------ 概览 ------------------------------ */
  function renderSummary() {
    const s = status || {};
    const pool = s.pool || {};
    const pct = clamp(Number(pool.used_pct) || 0, 0, 100);
    const cls = pct >= 90 ? 'bad' : pct >= 85 ? 'warn' : 'ok';
    const noRoot = !(s.roots || []).some((r) => r.exists);
    el('cam-summary').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('camera')}监控存储</div>
          <div class="card-sub">${(s.roots || []).map((r) => ui.esc(r.base)).join(' · ') || '未配置录像目录'}</div></div>
        <div class="card-actions"><button class="btn sm" id="cam-scan">${ui.icon('refresh')}重新扫描</button></div>
      </div>
      <div class="card-body">
        <div class="cam-kpis">
          <div class="mini-tile"><small>摄像头</small><b>${(s.cameras || []).length}</b></div>
          <div class="mini-tile"><small>录像片段</small><b>${s.segments ?? 0}</b></div>
          <div class="mini-tile"><small>占用</small><b>${fmt.fmtBytes(s.bytes || 0)}</b></div>
          <div class="mini-tile"><small>池子</small><b>${fmt.fmtBytes(pool.used || 0)} / ${fmt.fmtBytes(pool.total || 0)}</b></div>
        </div>
        <div class="bar ${cls} mt-12" style="height:8px"><i style="width:${pct}%"></i></div>
        <div class="meter-row"><span>已用 ${pct}%</span><span>可用 ${fmt.fmtBytes(pool.free || 0)}</span></div>
        ${noRoot ? `<div class="alert-item warning mt-16">${ui.icon('alert')}<div><b>录像目录尚未挂载</b><p>摄像头 500G 池（/mnt/camera）可能没挂上，先在 NAS 上运行 camera-pool.sh mount。</p></div></div>` : ''}
        ${skewWarn(s)}
        ${hevcWarn()}
        ${s.ffmpeg === false ? `<div class="alert-item warning mt-12">${ui.icon('alert')}<div><b>缺少 ffmpeg</b><p>封面缩略图无法生成，其余功能不受影响。</p></div></div>` : ''}
      </div>`;
    el('cam-scan')?.addEventListener('click', async (e) => {
      const btn = e.currentTarget;
      btn.disabled = true;
      try {
        await api.post('camera.scan');
        await loadStatus(true);
        ui.toast('已重新扫描录像目录', 'ok');
      } catch (err) {
        ui.toast(err.message || '扫描失败', 'bad');
        btn.disabled = false;
      }
    });
  }

  /* ---------------------------- 摄像头 chips ---------------------------- */
  function renderChips() {
    const box = el('cam-chips');
    if (!box) return;
    const cams = (status && status.cameras) || [];
    cams.forEach((c, i) => colorOf.set(c.id, COLORS[i % COLORS.length]));
    box.innerHTML = `<div class="cam-chips">
      <button class="cam-chip ${activeCam === '' ? 'active' : ''}" data-cam="">全部</button>
      ${cams.map((c) => `<button class="cam-chip ${activeCam === c.id ? 'active' : ''}" data-cam="${ui.esc(c.id)}">
        <span class="cam-dot" style="background:${colorOf.get(c.id)}"></span>
        <span class="cam-chip-name">${ui.esc(camLabel(c))}</span>
        <small>${c.days} 天 · ${fmt.fmtBytes(c.bytes)}</small>
        <span class="cam-chip-edit" data-edit="${ui.esc(c.id)}" title="重命名">${ui.icon('pencil')}</span>
      </button>`).join('')}
    </div>`;
    box.querySelectorAll('.cam-chip').forEach((b) => b.addEventListener('click', async () => {
      if (b.dataset.cam === activeCam) return;
      activeCam = b.dataset.cam;
      cur = -1;
      stopPlayback();
      renderChips();
      await loadDays();
    }));
    box.querySelectorAll('[data-edit]').forEach((e) => e.addEventListener('click', async (ev) => {
      ev.stopPropagation();
      const cam = cams.find((c) => c.id === e.dataset.edit);
      if (cam) await renameCamera(cam);
    }));
  }

  /** 给摄像头起个好记的名字，存进 config.json 的 camera.names */
  async function renameCamera(cam) {
    const m = ui.openModal({
      title: '重命名摄像头',
      size: 'narrow',
      body: `<div class="field"><label>显示名称</label>
          <input class="input" data-name value="${ui.esc(cam.name && cam.name !== cam.id ? cam.name : '')}"
                 placeholder="${ui.esc(camLabel(cam))}" maxlength="40" autocomplete="off"></div>
        <p class="muted small mt-8">设备 ID：<span class="mono">${ui.esc(cam.id)}</span>　留空则恢复显示 ID。</p>`,
      footer: '<button class="btn" data-cancel>取消</button><button class="btn primary" data-ok>保存</button>',
    });
    const input = m.el.querySelector('[data-name]');
    setTimeout(() => input?.focus(), 60);
    m.el.querySelector('[data-cancel]')?.addEventListener('click', () => m.close());
    m.el.querySelector('[data-ok]')?.addEventListener('click', async () => {
      try {
        await api.post('camera.rename', { camera: cam.id, name: (input?.value || '').trim() });
        m.close();
        ui.toast('已更新名称', 'ok');
        await loadStatus(true);
      } catch (e) {
        ui.toast(e.message || '保存失败', 'bad');
      }
    });
  }

  /* ---------------------------- 主体框架 ---------------------------- */
  function renderMain() {
    const cams = (status && status.cameras) || [];
    if (!cams.length) {
      el('cam-main').innerHTML = `
        <div class="card-head"><div><div class="card-title">${ui.icon('camera')}录像回放</div>
          <div class="card-sub">暂无录像</div></div></div>
        <div class="card-body">${ui.emptyState(
          '还没有摄像头录像',
          '先在米家 App 里把摄像头的 NAS 存储指向 \\\\192.168.31.99\\camera，录一段之后这里就会出现。',
          'camera',
        )}</div>`;
      return;
    }
    el('cam-main').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('film')}录像回放</div>
          <div class="card-sub" id="cam-sub">—</div></div>
        <div class="card-actions" id="cam-actions"></div>
      </div>
      <div class="card-body">
        <div id="cam-chips"></div>
        <div id="cam-days"></div>
        <div class="cam-player-wrap">
          <video class="cam-player" id="cam-video" controls playsinline preload="metadata"></video>
          <div class="cam-overlay" id="cam-clock">—</div>
        </div>
        <div class="cam-tl" id="cam-tl"><div class="cam-tl-track" id="cam-tl-track"></div></div>
        <div class="cam-ticks" id="cam-ticks"></div>
        <div class="cam-controls">
          <button class="btn sm" id="cam-prev" title="上一段 (←)">${ui.icon('chevron-left')}上一段</button>
          <button class="btn sm" id="cam-next" title="下一段 (→)">下一段${ui.icon('chevron-right')}</button>
          <select class="input sm" id="cam-speed" style="width:82px" title="倍速">
            <option value="1">1×</option><option value="1.5">1.5×</option>
            <option value="2">2×</option><option value="4">4×</option><option value="8">8×</option>
          </select>
          <span class="cam-sep"></span>
          <div class="cam-zoom" id="cam-zoom">${ZOOMS.map((z) => `<button class="cam-zbtn" data-zoom="${z.s}">${z.label}</button>`).join('')}</div>
          <input class="input sm" id="cam-jump" type="time" step="1" title="跳到指定时间" style="width:104px">
          <button class="btn sm ghost" id="cam-latest" title="跳到最新录像">${ui.icon('clock')}最新</button>
          <span style="flex:1"></span>
          <span class="muted small" id="cam-count">—</span>
        </div>
        <div id="cam-list"></div>
      </div>`;

    const video = el('cam-video');
    video.addEventListener('ended', () => advance(1));
    video.addEventListener('timeupdate', updateClock);
    video.addEventListener('playing', () => { video.dataset.warned = ''; updateClock(); });
    video.addEventListener('error', () => {
      if (video.dataset.warned === '1') return;
      video.dataset.warned = '1';
      ui.toast(supportsHevc()
        ? '这段视频无法播放（可能还在写入，或文件被截断）'
        : '浏览器不支持 HEVC/H.265，换 Safari 或带 HEVC 扩展的浏览器', 'warn', { ttl: 9000 });
    });

    el('cam-prev').addEventListener('click', () => advance(-1));
    el('cam-next').addEventListener('click', () => advance(1));
    el('cam-latest').addEventListener('click', goLatest);
    el('cam-speed').addEventListener('change', (e) => {
      const v = el('cam-video');
      if (v) v.playbackRate = Number(e.target.value) || 1;
    });
    el('cam-jump').addEventListener('change', (e) => {
      const m = /^(\d{1,2}):(\d{2})(?::(\d{2}))?$/.exec(e.target.value || '');
      if (!m) return;
      seekToTime(Number(m[1]) * 3600 + Number(m[2]) * 60 + Number(m[3] || 0));
    });

    // 时间轴：滚轮缩放、拖拽平移、单击定位
    const tl = el('cam-tl');
    tl.addEventListener('wheel', onWheel, { passive: false });
    tl.addEventListener('pointerdown', onPointerDown);
    tl.addEventListener('pointermove', onPointerMove);
    tl.addEventListener('pointerup', onPointerUp);
    tl.addEventListener('pointercancel', () => { drag = null; drawTimeline(); });

    el('cam-zoom').querySelectorAll('[data-zoom]').forEach((b) => b.addEventListener('click', () => {
      setZoom(Number(b.dataset.zoom));
    }));

    renderChips();
    renderZoomState();
  }

  /* ------------------------------ 日期条 ------------------------------ */
  function renderDays() {
    const box = el('cam-days');
    if (!box) return;
    if (!days.length) {
      box.innerHTML = ui.emptyState('这段时间没有录像', '换一个摄像头，或等摄像头开始录制', 'clock');
      return;
    }
    box.innerHTML = `<div class="cam-daystrip">${days.map((d) => {
      const dt = new Date(`${d.date}T00:00:00`);
      const on = d.date === activeDate;
      return `<button class="cam-day ${on ? 'active' : ''}" data-date="${d.date}">
        <b>${dt.getMonth() + 1}/${dt.getDate()}</b>
        <small>周${WEEK[dt.getDay()]}</small>
        <i class="cam-day-bar"><span style="width:${Math.max(6, d.coverage)}%"></span></i>
        <small class="muted">${d.count} 段</small>
      </button>`;
    }).join('')}</div>`;
    box.querySelectorAll('.cam-day').forEach((b) => b.addEventListener('click', async () => {
      if (b.dataset.date === activeDate) return;
      await switchDate(b.dataset.date);
    }));
  }

  /* ------------------------------ 时间轴 ------------------------------ */
  const pctOf = (ts) => ((ts - dayStart - viewStart) / viewSpan) * 100;

  function tickStep() {
    if (viewSpan >= 43200) return 21600;   // 6 小时
    if (viewSpan >= 21600) return 3600;
    if (viewSpan >= 7200) return 1800;
    if (viewSpan >= 2400) return 600;
    if (viewSpan >= 900) return 300;
    return 60;
  }

  function drawTimeline() {
    const track = el('cam-tl-track');
    if (!track) return;
    viewSpan = clamp(viewSpan, 300, DAY);
    viewStart = clamp(viewStart, 0, DAY - viewSpan);
    track.style.transform = '';

    if (!segs.length) {
      track.innerHTML = '<div class="cam-tl-empty">当天没有录像</div>';
      const c = el('cam-count');
      if (c) c.textContent = '0 段';
      drawTicks();
      return;
    }

    const lo = dayStart + viewStart;
    const hi = lo + viewSpan;
    // 同机位首尾相接的片段合并成一条，24h 视图下 600 段能压到十几条
    const runs = [];
    let run = null;
    for (const s of segs) {
      const st = s.start;
      const en = st + s.dur;
      if (en < lo || st > hi) continue;
      if (run && run.cam === s.cam && st - (run.start + run.dur) <= 2) {
        run.dur = en - run.start;
        run.count++;
        if (s.live) run.live = true;
      } else {
        run = { cam: s.cam, start: st, dur: s.dur, count: 1, live: !!s.live, name: s.name };
        runs.push(run);
      }
    }
    const clock = (ts) => fmt.fmtTime(ts);
    const blocks = runs.map((r) => {
      const left = pctOf(r.start);
      const w = Math.max(0.18, (r.dur / viewSpan) * 100);
      const on = cur >= 0 && segs[cur] && segs[cur].cam === r.cam
        && segs[cur].start >= r.start && segs[cur].start < r.start + r.dur;
      const color = on ? 'var(--ok)' : (colorOf.get(r.cam) || COLORS[0]);
      const label = r.count > 1
        ? `${r.name} ${clock(r.start)}–${clock(r.start + r.dur)} · ${r.count} 段`
        : `${r.name} ${clock(r.start)} · ${fmt.fmtDuration(r.dur)}`;
      return `<i class="cam-seg ${on ? 'active' : ''} ${r.live ? 'live' : ''}"
        data-start="${r.start}" data-end="${r.start + r.dur}" data-cam="${ui.esc(r.cam)}"
        style="left:${left.toFixed(4)}%;width:${w.toFixed(4)}%;background:${color}"
        title="${ui.esc(label)}${r.live ? ' · 录制中' : ''}"></i>`;
    });

    const step = tickStep();
    const first = Math.ceil(lo / step) * step;
    const grid = [];
    for (let t = first; t <= hi; t += step) {
      grid.push(`<i class="cam-tl-hour" style="left:${(((t - dayStart - viewStart) / viewSpan) * 100).toFixed(4)}%"></i>`);
    }

    track.innerHTML = `${grid.join('')}${blocks.join('')}<i class="cam-tl-head" id="cam-tl-head" hidden></i>`;

    const c = el('cam-count');
    if (c) c.textContent = `${segs.length} 段 · ${fmt.fmtDuration(segs.reduce((a, s) => a + s.dur, 0))}`;
    drawTicks();
    updateHead();
  }

  function drawTicks() {
    const box = el('cam-ticks');
    if (!box) return;
    const step = tickStep();
    const lo = viewStart;
    const hi = viewStart + viewSpan;
    const marks = [];
    for (let t = Math.ceil(lo / step) * step; t <= hi; t += step) {
      marks.push(`<span style="${t === lo ? 'text-align:left' : ''}">${pad(Math.floor(t / 3600) % 24)}:${pad(Math.floor((t % 3600) / 60))}</span>`);
    }
    box.innerHTML = marks.join('');
  }

  // 按钮缩放时挑一个「有意义」的锚点：正在播的片段 → 视窗里的录像 → 第一段录像
  function defaultAnchor() {
    if (cur >= 0 && segs[cur]) return (segs[cur].start - dayStart) + (segs[cur].dur || 0) / 2;
    const lo = dayStart + viewStart;
    const hi = lo + viewSpan;
    const center = viewStart + viewSpan / 2;
    // 视窗中间三分之一有录像才用中心，否则缩进去大概率是一片空白
    const nearCenter = segs.some((s) => {
      const st = s.start - dayStart;
      const en = st + s.dur;
      return en > center - viewSpan / 6 && st < center + viewSpan / 6;
    });
    if (nearCenter) return center;
    const inView = segs.filter((s) => s.start < hi && s.start + s.dur > lo);
    if (inView.length) return (inView[0].start - dayStart) + (inView[0].dur || 0) / 2;
    return segs.length ? (segs[0].start - dayStart) + (segs[0].dur || 0) / 2 : center;
  }

  function setZoom(span, anchorSec) {
    const anchor = anchorSec ?? defaultAnchor();
    const ratio = viewSpan > 0 ? clamp((anchor - viewStart) / viewSpan, 0, 1) : 0.5;
    viewSpan = clamp(span, 300, DAY);
    viewStart = clamp(anchor - ratio * viewSpan, 0, DAY - viewSpan);
    drawTimeline();
    renderZoomState();
  }

  function zoomBy(factor, anchorSec) {
    setZoom(viewSpan * factor, anchorSec);
  }

  function renderZoomState() {
    el('cam-zoom')?.querySelectorAll('[data-zoom]').forEach((b) => {
      b.classList.toggle('active', Math.abs(Number(b.dataset.zoom) - viewSpan) < 1);
    });
  }

  let wheelAt = 0;
  let wheelX = 0;
  let wheelDir = 0;
  function onWheel(e) {
    if (!segs.length) return;
    e.preventDefault();
    wheelX = e.clientX;
    wheelDir += e.deltaY > 0 ? 1 : -1;
    // 滚轮会连发几十个事件，合并到下一帧只重绘一次
    if (wheelAt) return;
    wheelAt = requestAnimationFrame(() => {
      wheelAt = 0;
      const steps = clamp(Math.abs(wheelDir), 1, 3);
      const rect = el('cam-tl').getBoundingClientRect();
      const ratio = clamp((wheelX - rect.left) / Math.max(1, rect.width), 0, 1);
      const anchor = viewStart + ratio * viewSpan;
      zoomBy(Math.pow(1.45, wheelDir > 0 ? steps : -steps), anchor);
      wheelDir = 0;
    });
  }

  function onPointerDown(e) {
    if (!segs.length) return;
    drag = { x: e.clientX, start: viewStart, moved: 0, id: e.pointerId };
    el('cam-tl').setPointerCapture?.(e.pointerId);
  }

  function onPointerMove(e) {
    if (!drag) return;
    const rect = el('cam-tl').getBoundingClientRect();
    const dx = e.clientX - drag.x;
    drag.moved = Math.max(drag.moved, Math.abs(dx));
    const shift = (dx / Math.max(1, rect.width)) * viewSpan;
    const next = clamp(drag.start - shift, 0, DAY - viewSpan);
    const track = el('cam-tl-track');
    if (track) track.style.transform = `translateX(${(next - viewStart) / viewSpan * 100}%)`;
  }

  function onPointerUp(e) {
    const d = drag;
    drag = null;
    if (!d) return;
    const rect = el('cam-tl').getBoundingClientRect();
    if (d.moved < 4) { seekAt(e.clientX, rect); return; }
    const dx = e.clientX - d.x;
    viewStart = clamp(d.start - (dx / Math.max(1, rect.width)) * viewSpan, 0, DAY - viewSpan);
    drawTimeline();
  }

  function seekAt(clientX, rect) {
    const ratio = clamp((clientX - rect.left) / Math.max(1, rect.width), 0, 1);
    seekToTime(viewStart + ratio * viewSpan);
  }

  function seekToTime(sec) {
    if (!segs.length) return;
    const target = dayStart + sec;
    let pick = -1;
    for (const s of segs) {
      if (s.start <= target) pick = s.i; else break;
    }
    if (pick < 0) { ui.toast('这个时间之前没有录像', 'info'); return; }
    focusTime(sec);
    play(pick, Math.max(0, target - segs[pick].start));
  }

  // 让某个时刻落在视窗中间
  function focusTime(sec) {
    if (sec < viewStart || sec > viewStart + viewSpan) {
      viewStart = clamp(sec - viewSpan / 2, 0, DAY - viewSpan);
      drawTimeline();
    }
  }

  function updateHead() {
    const head = el('cam-tl-head');
    const v = el('cam-video');
    if (!head) return;
    if (cur < 0 || !v || !segs[cur] || !isFinite(v.duration)) { head.hidden = true; return; }
    const sec = (segs[cur].start - dayStart) + (v.currentTime || 0);
    if (sec < viewStart || sec > viewStart + viewSpan) { head.hidden = true; return; }
    head.hidden = false;
    head.style.left = `${(((sec - viewStart) / viewSpan) * 100).toFixed(4)}%`;
  }

  function updateClock() {
    const v = el('cam-video');
    const clock = el('cam-clock');
    if (!v || !clock || cur < 0 || !segs[cur]) return;
    const t = segs[cur].start + (v.currentTime || 0);
    clock.textContent = `${segs[cur].name} · ${fmt.fmtTime(t)}${segs[cur].live ? ' · 录制中' : ''}`;
    updateHead();
  }

  /* ------------------------------ 播放 ------------------------------ */
  async function play(index, offset = 0) {
    const s = segs[index];
    if (!s) return;
    cur = index;
    const v = el('cam-video');
    if (!v) return;
    focusTime((s.start - dayStart) + (s.dur || 0) / 2);
    v.src = playUrl(s.path);
    v.playbackRate = Number(el('cam-speed')?.value || 1);
    try {
      if (offset > 0) {
        await new Promise((resolve) => {
          const once = () => { v.removeEventListener('loadedmetadata', once); resolve(); };
          v.addEventListener('loadedmetadata', once);
          setTimeout(resolve, 4000);
        });
        v.currentTime = offset;
      }
      await v.play();
    } catch { /* 自动播放可能被浏览器拦截，用户可手动点播放 */ }
    markCurrent();
    updateClock();
  }

  // 只在同一摄像头内连播；当天播完就顺着日期往后走
  async function advance(dir) {
    if (!segs.length) return;
    if (cur < 0) { play(0); return; }
    const cam = segs[cur].cam;
    for (let i = cur + dir; i >= 0 && i < segs.length; i += dir) {
      if (segs[i].cam === cam) { play(i, 0); return; }
    }
    const moved = await gotoAdjacentDay(dir, cam);
    if (!moved) {
      el('cam-video')?.pause();
      ui.toast(dir > 0 ? '这个摄像头已经没有更晚的录像了' : '已经是第一段', 'info');
    }
  }

  // days 是按新→旧排的，所以「下一个日期」是 index-1
  async function gotoAdjacentDay(dir, cam) {
    const idx = days.findIndex((d) => d.date === activeDate);
    if (idx < 0) return false;
    for (let i = idx + (dir > 0 ? -1 : 1); i >= 0 && i < days.length; i += (dir > 0 ? -1 : 1)) {
      await switchDate(days[i].date, true);
      const mine = segs.filter((s) => s.cam === cam);
      if (mine.length) {
        play(dir > 0 ? mine[0].i : mine[mine.length - 1].i, 0);
        return true;
      }
    }
    return false;
  }

  async function goLatest() {
    const latest = days[0]?.date;
    if (latest && latest !== activeDate) await switchDate(latest, true);
    if (segs.length) play(segs[segs.length - 1].i, 0);
  }

  function stopPlayback() {
    const v = el('cam-video');
    if (v) { v.pause(); v.removeAttribute('src'); v.load(); }
  }

  // 只改 class，不重建 DOM：以前这里会重建整张表，587 行要 350ms
  function markCurrent() {
    const now = cur >= 0 ? segs[cur] : null;
    el('cam-tl-track')?.querySelectorAll('.cam-seg').forEach((b) => {
      const on = !!now && b.dataset.cam === now.cam
        && now.start >= Number(b.dataset.start) && now.start < Number(b.dataset.end);
      b.classList.toggle('active', on);
      b.style.background = on ? 'var(--ok)' : (colorOf.get(b.dataset.cam) || COLORS[0]);
    });
    const box = el('cam-list');
    if (!box) return;
    let activeRow = null;
    box.querySelectorAll('tbody tr').forEach((tr) => {
      const on = Number(tr.dataset.i) === cur;
      tr.classList.toggle('active', on);
      if (on) activeRow = tr;
    });
    if (activeRow && typeof activeRow.scrollIntoView === 'function') {
      activeRow.scrollIntoView({ block: 'nearest' });
    }
  }

  /* ------------------------------ 片段列表 ------------------------------ */
  function renderSegmentList() {
    const box = el('cam-list');
    if (!box) return;
    if (!segs.length) { box.innerHTML = ''; return; }
    // 一天可能有上千段，先渲染一页，避免一次性铺几千行 DOM
    const rows = segs.slice(0, listLimit);
    box.innerHTML = `<div class="table-wrap"><table class="tbl">
      <thead><tr><th style="width:1%"></th><th>开始</th><th>时长</th><th>大小</th><th>摄像头</th><th style="width:1%"></th></tr></thead>
      <tbody>${rows.map((s) => `<tr class="${s.i === cur ? 'active' : ''}" data-i="${s.i}">
        <td class="cam-thumb"><img src="${thumbUrl(s.path)}" alt="" loading="lazy" decoding="async"></td>
        <td class="mono">${s.hhmm} ${s.live ? '<span class="pill bad">录制中</span>' : ''}</td>
        <td>${fmt.fmtDuration(s.dur)}</td>
        <td>${fmt.fmtBytes(s.size)}</td>
        <td>${ui.esc(s.name)}</td>
        <td class="actions-cell">
          <button class="btn sm ghost" data-play="${s.i}">${ui.icon('play')}播放</button>
          <a class="btn sm ghost" href="${streamUrl(s.path)}&download=1" title="下载">${ui.icon('download')}</a>
          <button class="btn sm ghost" data-del="${s.i}" title="删除该片段">${ui.icon('trash')}</button>
        </td>
      </tr>`).join('')}</tbody></table></div>
      ${segs.length > listLimit ? `<div class="cam-more"><button class="btn sm" id="cam-more">加载更多（还有 ${segs.length - listLimit} 段）</button></div>` : ''}`;

    el('cam-more')?.addEventListener('click', () => {
      listLimit += 120;
      renderSegmentList();
    });

    box.querySelectorAll('[data-play]').forEach((b) => b.addEventListener('click', (e) => {
      e.stopPropagation();
      play(Number(b.dataset.play));
    }));
    box.querySelectorAll('tbody tr').forEach((tr) => tr.addEventListener('click', () => play(Number(tr.dataset.i))));
    box.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', async (e) => {
      e.stopPropagation();
      const s = segs[Number(b.dataset.del)];
      if (s.live) { ui.toast('这段还在录制，先等它写完', 'warn'); return; }
      const ok = await ui.confirmDialog({
        title: '删除片段',
        message: `确定删除 ${s.hhmm} 的这段录像吗？删除后不可恢复。`,
        danger: true,
        confirmText: '删除',
      });
      if (!ok) return;
      try {
        await api.post('camera.delete', { path: s.path });
        ui.toast('已删除', 'ok');
        await loadStatus(true);
      } catch (err) { ui.toast(err.message || '删除失败', 'bad'); }
    }));
  }

  function updateActions() {
    const box = el('cam-actions');
    if (!box) return;
    if (!segs.length) { box.innerHTML = ''; return; }
    box.innerHTML = `
      <button class="btn sm ghost" id="cam-dl-day">${ui.icon('download')}下载整天</button>
      <button class="btn sm ghost" id="cam-del-day">${ui.icon('trash')}删除整天</button>`;

    el('cam-dl-day').addEventListener('click', async () => {
      const camIds = [...new Set(segs.map((s) => s.cam))];
      const cam = camIds.length === 1 ? camIds[0] : '';
      const bytes = segs.reduce((a, s) => a + s.size, 0);
      const ok = await ui.confirmDialog({
        title: '打包整天录像',
        message: `将把 ${activeDate} 的 ${segs.length} 段录像（${fmt.fmtBytes(bytes)}）打包成 ZIP，只打包不重压缩。完成后自动下载，可在下载中心查看进度。`,
        confirmText: '开始打包',
      });
      if (!ok) return;
      try {
        const res = await downloads.startCameraZip(cam, activeDate, { auto: true });
        const n = res.count != null ? res.count : (res.entry && res.entry.count);
        if (res.reused) ui.toast('已复用已生成的压缩包，开始下载', 'ok');
        else ui.toast(`已加入下载中心${n ? `（${n} 段）` : ''}，完成后自动下载`, 'ok', { action: { label: '下载中心', href: '#/downloads' } });
      } catch (e) { ui.toast(e.message || '打包失败', 'bad'); }
    });

    el('cam-del-day').addEventListener('click', async () => {
      const camIds = [...new Set(segs.map((s) => s.cam))];
      if (camIds.length > 1) { ui.toast('请先选定单个摄像头再删除', 'warn'); return; }
      const ok = await ui.confirmDialog({
        title: '删除整天录像',
        message: `将删除 ${activeDate} 的 ${segs.length} 段录像（${fmt.fmtBytes(segs.reduce((a, s) => a + s.size, 0))}），不可恢复。`,
        danger: true,
        confirmText: '删除',
      });
      if (!ok) return;
      try {
        await api.post('camera.delete', { camera: camIds[0], date: activeDate });
        ui.toast('已删除当天录像', 'ok');
        await loadStatus(true);
      } catch (err) { ui.toast(err.message || '删除失败', 'bad'); }
    });
  }

  /* ------------------------------ 数据流 ------------------------------ */
  async function loadStatus(force = false) {
    status = await api.get('camera.status', force ? { force: 1 } : {});
    if (activeCam && !(status.cameras || []).some((c) => c.id === activeCam)) activeCam = '';
    renderSummary();
    renderMain();
    await loadDays();
    startAuto();
  }

  async function loadDays() {
    if (!((status && status.cameras) || []).length) { days = []; renderDays(); return; }
    const res = await api.get('camera.days', { camera: activeCam });
    days = res.days || [];
    if (!days.some((d) => d.date === activeDate)) {
      activeDate = days.length ? days[0].date : '';
      viewStart = 0;
      viewSpan = DAY;
      renderZoomState();
    }
    renderDays();
    await loadSegments();
  }

  /** 切到某一天并重新加载；keepView 为 true 时保留当前缩放。 */
  async function switchDate(date, keepView = false) {
    const keepSpan = viewSpan;
    const keepStart = viewStart;
    activeDate = date;
    cur = -1;
    stopPlayback();
    if (!keepView) { viewSpan = DAY; viewStart = 0; renderZoomState(); }
    renderDays();
    await loadSegments();
    if (keepView) { viewSpan = keepSpan; viewStart = keepStart; drawTimeline(); renderZoomState(); }
  }

  async function loadSegments() {
    if (!activeDate) {
      segs = []; cur = -1;
      drawTimeline(); updateActions(); renderSegmentList();
      return;
    }
    const res = await api.get('camera.segments', { camera: activeCam, date: activeDate });
    segs = res.segments || [];
    dayStart = dayStartOf(activeDate);
    cur = -1;
    listLimit = 120;
    const sub = el('cam-sub');
    if (sub) {
      const d = days.find((x) => x.date === activeDate);
      sub.textContent = `${activeDate} · ${segs.length} 段 · ${fmt.fmtBytes(d?.bytes || 0)}`;
    }
    drawTimeline();
    updateActions();
    renderSegmentList();
  }

  /* ------------------------------ 自动刷新 ------------------------------ */
  function startAuto() {
    clearInterval(autoTimer);
    autoTimer = setInterval(autoRefresh, 30000);
  }

  async function autoRefresh() {
    if (document.visibilityState !== 'visible') return;
    if (drag || !days.length || !segs.length) return;
    if (activeDate !== days[0].date) return;   // 只在最新一天自动刷新
    const keep = cur >= 0 ? segs[cur]?.path : null;
    try {
      const res = await api.get('camera.segments', { camera: activeCam, date: activeDate }, 60000, { cache: 'no-cache' });
      const fresh = res.segments || [];
      const same = fresh.length === segs.length
        && fresh.every((s, i) => s.path === segs[i].path && s.size === segs[i].size);
      if (same) return;
      segs = fresh;
      if (keep) {
        const i = segs.findIndex((s) => s.path === keep);
        cur = i;   // 找不到说明这段被删了，清掉高亮
      }
      drawTimeline();
      renderSegmentList();
      updateActions();
    } catch { /* 静默失败，下次再试 */ }
  }

  /* ------------------------------ 键盘 ------------------------------ */
  function onKey(e) {
    const t = e.target;
    if (t && typeof t.matches === 'function' && t.matches('input, textarea, select')) return;
    if (e.metaKey || e.ctrlKey || e.altKey) return;
    if (e.key === 'ArrowLeft') { e.preventDefault(); advance(-1); }
    else if (e.key === 'ArrowRight') { e.preventDefault(); advance(1); }
    else if (e.key === ' ') {
      const v = el('cam-video');
      if (!v) return;
      e.preventDefault();
      if (v.paused) { if (cur < 0) play(0); else v.play().catch(() => {}); } else v.pause();
    } else if (e.key === '+' || e.key === '=') { e.preventDefault(); zoomBy(1 / 1.6); }
    else if (e.key === '-') { e.preventDefault(); zoomBy(1.6); }
  }
  document.addEventListener('keydown', onKey);

  try {
    await loadStatus();
  } catch (e) {
    el('cam-main').innerHTML = `<div class="card-body">${ui.emptyState('无法读取监控数据', e.message || '', 'alert-circle')}</div>`;
  }

  return {
    refresh: () => loadStatus(true),
    destroy() {
      document.removeEventListener('keydown', onKey);
      clearInterval(autoTimer);
      stopPlayback();
    },
  };
}
