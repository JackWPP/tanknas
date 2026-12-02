// Dashboard: live metrics, health advisor, storage/docker/notification summaries.
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';
import { LineChart } from '../charts.js';

const C = { primary: '#5b93ff', green: '#34d399', cyan: '#38bdf8', pink: '#f472b6', amber: '#fbbf24', purple: '#a78bfa' };

export async function mount(root, ctx) {
  let data = null;
  let metrics = null;
  let chart = null;
  let tab = 'cpu';
  let metricsTimer = null;
  let dashTimer = null;
  let busy = false;
  const history = [];

  root.innerHTML = `
    <div class="grid g12">
      <div class="card col-12" id="hero" style="overflow:hidden">
        <div class="hero" id="hero-inner"><div class="skeleton" style="height:96px;width:100%"></div></div>
      </div>
      <div class="kpis" id="kpis" style="grid-column:span 12">
        ${Array.from({ length: 4 }, () => `<div class="stat"><div class="skeleton" style="height:86px"></div></div>`).join('')}
      </div>
      <div class="card col-8" id="chart-card">
        <div class="card-head">
          <div><div class="card-title">${ui.icon('activity')}实时性能</div><div class="card-sub">最近 3 分钟 · 每 3 秒刷新</div></div>
          <div class="card-actions">
            <div class="chart-tabs" id="chart-tabs">
              <button class="chart-tab active" data-tab="cpu">CPU</button>
              <button class="chart-tab" data-tab="mem">内存</button>
              <button class="chart-tab" data-tab="net">网络</button>
              <button class="chart-tab" data-tab="io">磁盘</button>
            </div>
          </div>
        </div>
        <div class="chart-legend mb-12" id="chart-legend"></div>
        <div class="chart-wrap" style="height:230px"><canvas class="chart-canvas" id="main-chart"></canvas></div>
      </div>
      <div class="card col-4" id="side-status"><div class="skeleton" style="height:260px"></div></div>
      <div class="card col-7" id="storage-card"><div class="skeleton" style="height:220px"></div></div>
      <div class="card col-5" id="docker-card"><div class="skeleton" style="height:220px"></div></div>
      <div class="card col-12" id="devices-card"><div class="skeleton" style="height:90px"></div></div>
      <div class="card col-6" id="notif-card"><div class="skeleton" style="height:150px"></div></div>
      <div class="card col-6" id="logs-card"><div class="skeleton" style="height:150px"></div></div>
    </div>`;

  const el = (id) => root.querySelector(`#${id}`);

  function levelPill(level) {
    return level === 'good' ? 'ok' : level === 'warning' ? 'warn' : 'bad';
  }

  function ring(score, level) {
    const color = level === 'good' ? C.green : level === 'warning' ? C.amber : '#f87171';
    const circ = 2 * Math.PI * 42;
    const off = circ * (1 - Math.max(0, Math.min(100, score)) / 100);
    return `<div class="health-score" role="img" aria-label="健康分 ${score}">
      <svg width="96" height="96" viewBox="0 0 96 96" aria-hidden="true">
        <circle cx="48" cy="48" r="42" fill="none" stroke="var(--surface-3)" stroke-width="8"/>
        <circle cx="48" cy="48" r="42" fill="none" stroke="${color}" stroke-width="8" stroke-linecap="round"
          stroke-dasharray="${circ.toFixed(1)}" stroke-dashoffset="${off.toFixed(1)}"/>
      </svg>
      <div class="num" style="color:${color}">${score}<small>健康分</small></div>
    </div>`;
  }

  function greeting() {
    const h = new Date().getHours();
    if (h < 6) return '夜深了';
    if (h < 11) return '早上好';
    if (h < 14) return '中午好';
    if (h < 18) return '下午好';
    return '晚上好';
  }

  function renderHero() {
    const h = data.health;
    const a = data.storage.array;
    const ts = data.tailscale;
    const issues = (h.issues || []).slice(0, 3);
    el('hero-inner').innerHTML = `
      <div class="health">
        ${ring(h.score, h.level)}
        <div class="health-main">
          <div class="hero-title">${greeting()}，${ui.esc(data.user || ctx.boot()?.user || 'root')}</div>
          <div class="hero-sub">${ui.esc(data.system.name || 'NAS')} · Unraid ${ui.esc(data.system.version)} · 已运行 ${fmt.fmtUptime(data.system.uptime)}</div>
          <div class="hero-pills">
            <span class="pill ${a.started ? 'ok' : 'bad'}"><span class="dot ${a.started ? 'ok' : 'bad'}"></span>${a.started ? '阵列运行中' : '阵列已停止'}</span>
            <span class="pill ${a.has_parity ? 'ok' : 'warn'}">${a.has_parity ? '校验盘正常' : '无校验盘'}</span>
            <span class="pill ${a.used_pct >= 85 ? 'warn' : 'muted'}">阵列 ${a.used_pct}%</span>
            <span class="pill ${ts.backend === 'Running' ? 'ok' : 'muted'}">Tailscale ${ts.backend === 'Running' ? '已连接' : '未连接'}</span>
            ${h.counts?.critical ? `<span class="pill bad">${h.counts.critical} 个严重问题</span>` : ''}
          </div>
        </div>
        <div class="quick-actions">
          <a class="quick" href="#/files">${ui.icon('folder')}文件管理</a>
          <a class="quick" href="#/apps">${ui.icon('apps')}应用</a>
          <a class="quick" href="#/system?tab=logs">${ui.icon('terminal')}日志</a>
          <button class="quick" id="health-more">${ui.icon('shield')}系统体检</button>
        </div>
      </div>
      ${issues.length ? `<div class="health-list">${issues.map((i) => `
        <div class="health-item"><span class="dot ${i.level === 'critical' ? 'bad' : i.level === 'warning' ? 'warn' : ''}"></span>
          <div><strong>${ui.esc(i.title)}</strong> <span>· ${ui.esc(i.detail)}</span></div>
        </div>`).join('')}</div>` : `<div class="health-list"><div class="health-item"><span class="dot ok"></span><div><strong>系统状态良好</strong> <span>· 所有关键检查项均已通过</span></div></div></div>`}`;
    root.querySelector('#health-more').addEventListener('click', () => showHealth(h));
  }

  function showHealth(h) {
    const rows = (h.issues || []);
    const m = ui.openModal({
      title: '系统体检', subtitle: `健康分 ${h.score} · ${rows.length} 项待关注`,
      body: rows.length ? `<div class="alert-list">${rows.map((i) => `
        <div class="alert-item ${i.level}">${ui.icon(i.level === 'critical' ? 'alert' : i.level === 'warning' ? 'alert-circle' : 'info')}
          <div><b>${ui.esc(i.title)}</b><p>${ui.esc(i.detail)}</p></div></div>`).join('')}</div>`
        : ui.emptyState('全部检查通过', '继续享受你的 NAS 吧', 'shield'),
      footer: `<a class="btn" href="#/storage">查看存储</a><button class="btn primary" data-close>知道了</button>`,
    });
    m.el.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', m.close));
  }

  function statCard({ iconName, label, value, unit, foot, pct, cls = '' }) {
    return `<div class="stat">
      <div class="stat-top">${ui.icon(iconName)}<span>${label}</span>${pct !== undefined ? `<span class="pill ${cls}" style="margin-left:auto">${pct}%</span>` : ''}</div>
      <div class="stat-value">${value}${unit ? `<small>${unit}</small>` : ''}</div>
      <div class="stat-foot">${foot || ''}</div>
    </div>`;
  }

  function renderKpis() {
    const m = metrics;
    const a = data.storage.array;
    const iface = (m.network.interfaces || []).find((i) => i.name === 'eth1') || (m.network.interfaces || [])[0] || { rx_rate: 0, tx_rate: 0, name: '-' };
    const cpuCls = m.cpu.usage >= 90 ? 'bad' : m.cpu.usage >= 70 ? 'warn' : 'ok';
    const memCls = m.memory.used_pct >= 90 ? 'bad' : m.memory.used_pct >= 75 ? 'warn' : 'ok';
    const arrCls = a.used_pct >= 90 ? 'bad' : a.used_pct >= 85 ? 'warn' : 'ok';
    el('kpis').innerHTML = [
      statCard({
        iconName: 'cpu', label: 'CPU 使用率', value: m.cpu.usage.toFixed(0), unit: '%', pct: m.cpu.usage.toFixed(0),
        cls: cpuCls,
        foot: `${ui.esc(m.cpu.model?.replace(/\(R\)|\(TM\)/g, '').trim() || '')} · ${m.cpu.core_count} 核 · 温度 ${m.temps.cpu ?? '—'}°C`,
      }),
      statCard({
        iconName: 'memory', label: '内存', value: (m.memory.used / (1024 ** 3)).toFixed(1), unit: 'GB', pct: m.memory.used_pct.toFixed(0),
        cls: memCls,
        foot: `共 ${fmt.fmtBytes(m.memory.total)} · 可用 ${fmt.fmtBytes(m.memory.available)}`,
      }),
      (() => {
        const parts = fmt.fmtBytes(m.network.rx_rate + m.network.tx_rate).split(' ');
        return statCard({
          iconName: 'network', label: '网络吞吐', value: parts[0], unit: (parts[1] || 'B') + '/s',
          foot: `<span class="mono">${ui.esc(iface.name)}</span> ↓ ${fmt.fmtRate(iface.rx_rate)} ↑ ${fmt.fmtRate(iface.tx_rate)}`,
        });
      })(),
      statCard({
        iconName: 'storage', label: '阵列容量', value: a.used_pct.toFixed(0), unit: '%', pct: a.used_pct, cls: arrCls,
        foot: `${fmt.fmtBytes(a.used)} 已用 · ${fmt.fmtBytes(a.free)} 可用`,
      }),
    ].join('');
  }

  function chartConfig(name) {
    switch (name) {
      case 'mem':
        return { series: [{ key: 'mem', color: C.green }], max: 100, legend: '内存使用率' };
      case 'net':
        return { series: [{ key: 'rx', color: C.cyan }, { key: 'tx', color: C.pink }], max: null, legend: '网络' };
      case 'io':
        return { series: [{ key: 'read', color: C.amber }, { key: 'write', color: C.purple }], max: null, legend: '磁盘' };
      default:
        return { series: [{ key: 'cpu', color: C.primary }], max: 100, legend: 'CPU' };
    }
  }

  function buildChart() {
    const cfg = chartConfig(tab);
    if (chart) chart.destroy();
    chart = new LineChart(el('main-chart'), { series: cfg.series, max: cfg.max, points: 70, pad: 8 });
    const rows = history.map((h) => ({
      cpu: h.cpu,
      mem: h.mem,
      rx: h.rx,
      tx: h.tx,
      read: h.read,
      write: h.write,
    }));
    chart.setData(rows);
    updateLegend();
  }

  function sample(m) {
    const row = {
      ts: Date.now(),
      cpu: Number(m.cpu.usage) || 0,
      mem: Number(m.memory.used_pct) || 0,
      rx: Number(m.network.rx_rate) || 0,
      tx: Number(m.network.tx_rate) || 0,
      read: Number(m.io.read_rate) || 0,
      write: Number(m.io.write_rate) || 0,
    };
    history.push(row);
    if (history.length > 70) history.shift();
    if (chart) {
      chart.push({ cpu: row.cpu, mem: row.mem, rx: row.rx, tx: row.tx, read: row.read, write: row.write });
    }
    updateLegend();
  }

  function updateLegend() {
    if (!metrics) return;
    const m = metrics;
    let html = '';
    if (tab === 'cpu') html = `<span class="legend-key"><i style="background:${C.primary}"></i>使用率 <b>${m.cpu.usage.toFixed(1)}%</b></span><span class="legend-key">温度 <b>${m.temps.cpu ?? '—'}°C</b></span><span class="legend-key">负载 <b>${m.load[0].toFixed(2)}</b></span>`;
    if (tab === 'mem') html = `<span class="legend-key"><i style="background:${C.green}"></i>已用 <b>${fmt.fmtBytes(m.memory.used)}</b></span><span class="legend-key">可用 <b>${fmt.fmtBytes(m.memory.available)}</b></span><span class="legend-key">缓存 <b>${fmt.fmtBytes(m.memory.cached)}</b></span>`;
    if (tab === 'net') html = `<span class="legend-key"><i style="background:${C.cyan}"></i>下载 <b>${fmt.fmtRate(m.network.rx_rate)}</b></span><span class="legend-key"><i style="background:${C.pink}"></i>上传 <b>${fmt.fmtRate(m.network.tx_rate)}</b></span>`;
    if (tab === 'io') html = `<span class="legend-key"><i style="background:${C.amber}"></i>读取 <b>${fmt.fmtRate(m.io.read_rate)}</b></span><span class="legend-key"><i style="background:${C.purple}"></i>写入 <b>${fmt.fmtRate(m.io.write_rate)}</b></span>`;
    el('chart-legend').innerHTML = html;
  }

  function renderSideStatus() {
    const m = metrics;
    const ts = data.tailscale;
    const disks = data.storage.disks || [];
    const maxTemp = Math.max(...disks.map((d) => d.temp || 0), 0);
    el('side-status').innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('gauge')}运行状态</div><div class="card-sub">负载与温度</div></div></div>
      <div class="split-3 mb-12">
        <div class="mini-tile"><small>1 分钟负载</small><b>${m.load[0].toFixed(2)}</b></div>
        <div class="mini-tile"><small>CPU 温度</small><b>${m.temps.cpu ?? '—'}°C</b></div>
        <div class="mini-tile"><small>磁盘温度</small><b>${maxTemp || '—'}°C</b></div>
      </div>
      <div class="kv">
        <dt>CPU 频率</dt><dd>${m.cpu.freq_mhz ? `${m.cpu.freq_mhz} MHz` : '—'}</dd>
        <dt>运行时间</dt><dd>${fmt.fmtUptime(data.system.uptime)}</dd>
        <dt>主板温度</dt><dd>${m.temps.board != null ? `${m.temps.board}°C` : '—'}</dd>
        <dt>Tailscale</dt><dd>${ts.backend === 'Running' ? `<span class="pill ok">在线</span> <span class="mono">${ui.esc(ts.ips?.[0] || '')}</span>` : `<span class="pill muted">未连接</span> <a href="#/system?tab=remote" class="small" style="color:var(--primary)">去连接</a>`}</dd>
      </div>
      <div class="divider"></div>
      <div class="row-flex">
        <span class="pill ${data.docker.available ? 'ok' : 'muted'}">${data.docker.available ? `Docker ${data.docker.running}/${data.docker.total} 运行` : 'Docker 未运行'}</span>
        <span class="pill ${data.notifications.count ? (data.notifications.alert_count ? 'bad' : 'warn') : 'muted'}">${data.notifications.count} 条通知</span>
      </div>`;
  }

  function renderStorage() {
    const s = data.storage;
    const a = s.array;
    const disks = (s.disks || []).filter((d) => d.type === 'Data' || d.type === 'Cache');
    const barCls = a.used_pct >= 90 ? 'bad' : a.used_pct >= 85 ? 'warn' : 'ok';
    el('storage-card').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('storage')}存储</div><div class="card-sub">${disks.length} 块磁盘 · ${(s.shares || []).length} 个共享</div></div>
        <div class="card-actions"><a class="btn sm ghost" href="#/storage">详情 ${ui.icon('chevron-right')}</a></div>
      </div>
      <div class="spread mb-12"><b style="font-size:13px">阵列 ${a.used_pct}%</b><span class="muted small">${fmt.fmtBytes(a.used)} / ${fmt.fmtBytes(a.total)}</span></div>
      <div class="bar ${barCls}"><i style="width:${a.used_pct}%"></i></div>
      <div class="disk-mini mt-16">
        ${disks.map((d) => {
          const pct = Math.min(100, d.used_pct || 0);
          const cls = pct >= 90 ? 'bad' : pct >= 85 ? 'warn' : '';
          return `<div class="disk-mini-row">
            <div class="disk-mini-top"><b>${ui.esc(d.name)} <span class="muted" style="font-weight:400">${ui.esc(d.fs_type || '')}</span></b><span>${fmt.fmtBytes(d.used)} / ${fmt.fmtBytes(d.size)}</span></div>
            <div class="bar sm ${cls}"><i style="width:${pct}%"></i></div>
          </div>`;
        }).join('') || '<div class="muted small">阵列未启动</div>'}
      </div>
      ${a.has_parity ? '' : `<div class="alert-item warning mt-16" style="background:var(--warn-weak);border-color:transparent">${ui.icon('alert')}<div><b>没有校验盘</b><p>磁盘故障时无法重建数据，建议尽快添加校验盘。</p></div></div>`}`;
  }

  function renderDocker() {
    const d = data.docker;
    el('docker-card').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('apps')}应用</div><div class="card-sub">${d.available ? `${d.running} 个运行中 · 共 ${d.total} 个` : 'Docker 服务未运行'}</div></div>
        <div class="card-actions"><a class="btn sm ghost" href="#/apps">管理 ${ui.icon('chevron-right')}</a></div>
      </div>
      ${d.available ? `<div class="list-clean">${(d.containers || []).slice(0, 6).map((c) => `
        <div class="list-row"><span class="dot ${c.running ? 'ok' : c.health === 'unhealthy' ? 'bad' : ''}"></span>
          <div class="grow"><b>${ui.esc(c.name)}</b><small>${ui.esc(c.image)}</small></div>
          <span class="pill ${c.running ? 'ok' : 'muted'}">${c.running ? '运行中' : '已停止'}</span>
        </div>`).join('') || ui.emptyState('没有容器', '', 'apps')}</div>` : ui.emptyState('Docker 未运行', '阵列启动后 Docker 才会可用', 'apps')}`;
  }

  function renderDevices() {
    const dv = data.devices || { total: 0, online: 0, offline: 0, unknown: 0, items: [] };
    const items = (dv.items || []).slice(0, 8);
    el('devices-card').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('monitor')}局域网设备</div>
          <div class="card-sub">${dv.total ? `${dv.online} 在线 · ${dv.offline} 离线${dv.unknown ? ` · ${dv.unknown} 未探测` : ''}` : '还没有添加设备'}</div></div>
        <div class="card-actions"><a class="btn sm ghost" href="#/devices">管理 ${ui.icon('chevron-right')}</a></div>
      </div>
      ${items.length ? `<div class="list-clean">${items.map((d) => `<a class="list-row" href="#/devices">
        <span class="dot ${d.online === true ? 'ok' : d.online === false ? 'bad' : ''}"></span>
        <div class="grow"><b>${ui.esc(d.name)}</b><small>${ui.esc(d.ip)}</small></div>
        ${d.vnc_open ? `<span class="pill ok">VNC</span>` : ''}
        ${d.power_configured ? `<span class="pill info">强控</span>` : ''}
        ${d.auto_wake ? `<span class="pill info">自动</span>` : ''}
        <span class="pill ${d.online === true ? 'ok' : d.online === false ? 'bad' : 'muted'}">${d.online === true ? '在线' : d.online === false ? '离线' : '未探测'}</span>
      </a>`).join('')}</div>` : `<div class="row-flex wrap"><span class="muted small">添加设备后可以远程开机、查看在线状态并打开 VNC。</span><a class="btn sm primary" href="#/devices">${ui.icon('plus')}添加设备</a></div>`}`;
  }

  function renderNotifications() {    const n = data.notifications;
    el('notif-card').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('bell')}通知</div><div class="card-sub">${n.count ? `${n.count} 条未读${n.alert_count ? ` · ${n.alert_count} 条告警` : ''}` : '暂无未读通知'}</div></div>
        <div class="card-actions"><button class="btn sm ghost" id="open-notif">查看全部</button></div>
      </div>
      ${(n.latest || []).length ? `<div class="alert-list">${n.latest.map((x) => `
        <div class="alert-item ${x.importance === 'alert' ? 'critical' : x.importance === 'warning' ? 'warning' : 'info'}">
          ${ui.icon(x.importance === 'alert' ? 'alert' : x.importance === 'warning' ? 'alert-circle' : 'info')}
          <div><b>${ui.esc(x.subject || x.event)}</b><p>${ui.esc(x.description || '')} · ${fmt.relTime(x.timestamp)}</p></div>
        </div>`).join('')}</div>` : ui.emptyState('全部已读', '没有需要处理的通知', 'check')}`;
    root.querySelector('#open-notif')?.addEventListener('click', () => ctx.openNotifications());
  }

  function renderLogs() {
    const lines = data.logs || [];
    el('logs-card').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('terminal')}系统日志</div><div class="card-sub">最近 ${lines.length} 条</div></div>
        <div class="card-actions"><a class="btn sm ghost" href="#/system?tab=logs">完整日志 ${ui.icon('chevron-right')}</a></div>
      </div>
      <div class="log-mini">${lines.length ? lines.map((l) => `<div title="${ui.esc(l)}">${ui.esc(l)}</div>`).join('') : '<div class="muted">暂无日志</div>'}</div>`;
  }

  function applyData(d) {
    data = d;
    ctx.setSidebarStorage(d.storage.array);
    metrics = d.metrics;
    if (!history.length) sample(d.metrics);
    renderHero();
    renderKpis();
    renderSideStatus();
    renderStorage();
    renderDocker();
    renderDevices();
    renderNotifications();
    renderLogs();
    updateLegend();
    if (!chart) buildChart();
    ctx.updateBell(d.notifications.count);
  }

  el('chart-tabs').addEventListener('click', (e) => {
    const b = e.target.closest('[data-tab]');
    if (!b) return;
    tab = b.dataset.tab;
    root.querySelectorAll('.chart-tab').forEach((x) => x.classList.toggle('active', x === b));
    buildChart();
  });

  async function loadDashboard(silent = false) {
    if (busy) return;
    busy = true;
    try {
      const d = await api.get('dashboard');
      applyData(d);
    } catch (e) {
      if (e?.name !== 'AuthError' && !silent) ui.toast(e.message || '加载失败', 'bad');
      if (!data) el('hero-inner').innerHTML = ui.emptyState('无法加载概览', e.message || '', 'alert-circle');
    } finally {
      busy = false;
    }
  }

  async function tickMetrics() {
    if (document.hidden) return;
    try {
      const m = await api.get('metrics');
      metrics = m;
      sample(m);
      renderKpis();
      renderSideStatus();
    } catch { /* ignore */ }
  }

  await loadDashboard();
  buildChart();
  await tickMetrics();
  metricsTimer = setInterval(tickMetrics, 3000);
  dashTimer = setInterval(() => { if (!document.hidden) loadDashboard(true); }, 25000);

  return {
    destroy() {
      clearInterval(metricsTimer);
      clearInterval(dashTimer);
      chart?.destroy();
    },
    async refresh() {
      await loadDashboard();
      await tickMetrics();
    },
  };
}
