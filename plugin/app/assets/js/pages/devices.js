// Devices: LAN inventory, Wake-on-LAN, live status and browser VNC.
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

const TYPES = [
  ['pc', '电脑 / 工作站', 'monitor'],
  ['nas', 'NAS / 服务器', 'server'],
  ['tv', '电视 / 盒子', 'monitor'],
  ['phone', '手机 / 平板', 'user'],
  ['router', '路由 / 交换机', 'network'],
  ['other', '其他设备', 'system'],
];

const TYPE_META = Object.fromEntries(TYPES.map(([k, label, icon]) => [k, { label, icon }]));
const POWER_TYPE_LABELS = {
  none: '未配置', tasmota: 'Tasmota', shelly1: 'Shelly Gen1', shelly2: 'Shelly Gen2', esphome: 'ESPHome', generic: '通用 HTTP',
};

function powerTypeLabel(t) {
  return POWER_TYPE_LABELS[t] || t || '未配置';
}

function defaultPower() {
  return {
    type: 'none', scheme: 'http', host: '', port: 80, channel: 0, entity: '', user: '',
    pass_set: false, token_set: false, on_url: '', off_url: '', status_url: '', method: 'GET',
    off_delay: 6, wol_after: true, auto_cycle: false, cycle_after: 900, max_cycles: 1, tls_insecure: false,
  };
}

export async function mount(root, ctx) {
  let data = { items: [], state: {}, gateway: {}, watch: {}, lan: null, updated: 0, now: 0 };
  let seq = 0;
  let timer = null;
  let checking = false;
  let destroyed = false;
  const waking = new Set();
  const wakeTimers = new Set();
  let modal = null;

  root.innerHTML = `<div class="grid g12">
    <div class="card col-12"><div class="skeleton" style="height:88px"></div></div>
    <div class="col-12"><div class="grid g12">
      <div class="card col-6"><div class="skeleton" style="height:220px"></div></div>
      <div class="card col-6"><div class="skeleton" style="height:220px"></div></div>
    </div></div>
  </div>`;

  const el = (id) => root.querySelector(`#${id}`);

  function stateOf(id) {
    return data.state && data.state[id] ? data.state[id] : {};
  }

  function isOnline(s) {
    return s && s.online === true;
  }

  function render() {
    const items = data.items || [];
    const online = items.filter((d) => isOnline(stateOf(d.id))).length;
    const offline = items.filter((d) => stateOf(d.id).online === false).length;
    const unknown = Math.max(0, items.length - online - offline);
    const powerCount = items.filter((d) => d.power && d.power.type && d.power.type !== 'none').length;
    const gw = data.gateway || {};
    const watch = data.watch || {};
    const lan = data.lan;

    root.innerHTML = `<div class="grid g12">
      <div class="card col-12">
        <div class="card-head">
          <div><div class="card-title">${ui.icon('monitor')}局域网设备</div>
            <div class="card-sub">${lan ? `${ui.esc(lan.iface)} · ${ui.esc(lan.ip)}/${lan.prefix} · ${ui.esc(lan.broadcast)}` : '未找到局域网接口'}${data.updated ? ` · 状态更新于 ${fmt.relTime(data.updated)}` : ''}</div></div>
          <div class="card-actions">
            <button class="btn sm" id="dev-check">${ui.icon('refresh')}${checking ? '检测中…' : '刷新状态'}</button>
            <button class="btn sm" id="dev-scan">${ui.icon('search')}扫描局域网</button>
            <button class="btn sm primary" id="dev-add">${ui.icon('plus')}添加设备</button>
          </div>
        </div>
        <div class="dev-kpis">
          <div class="mini-tile"><small>设备</small><b>${items.length}</b></div>
          <div class="mini-tile"><small>在线</small><b class="ok-text">${online}</b></div>
          <div class="mini-tile"><small>离线</small><b class="${offline ? 'bad-text' : ''}">${offline}</b></div>
          <div class="mini-tile"><small>可强制重启</small><b>${powerCount}</b></div>
        </div>
        ${unknown && !watch.running ? `<div class="alert-item warning mt-16">${ui.icon('alert')}<div><b>设备守护未运行</b><p>点“刷新状态”可以现场探测；后台守護由插件脚本启动，可尝试重启 VNC 网关或检查日志。</p></div></div>` : ''}
      </div>
      <div class="col-12" id="dev-list">${items.length ? `<div class="grid g12">${items.map(deviceCard).join('')}</div>` : ui.emptyState('还没有设备', '先添加一台局域网设备，或扫描局域网自动发现。', 'monitor', '<button class="btn primary mt-12" id="dev-add-empty">添加第一台设备</button>')}</div>
      <div class="card col-8" id="dev-gateway">${gatewayCard(gw, watch)}</div>
      <div class="card col-4" id="dev-help">${helpCard()}</div>
    </div>`;

    el('dev-check')?.addEventListener('click', () => checkNow());
    el('dev-scan')?.addEventListener('click', openScan);
    el('dev-add')?.addEventListener('click', () => openForm());
    el('dev-add-empty')?.addEventListener('click', () => openForm());
    root.querySelectorAll('[data-wake]').forEach((b) => b.addEventListener('click', () => wake(b.dataset.wake)));
    root.querySelectorAll('[data-vnc]').forEach((b) => b.addEventListener('click', () => openVnc(b.dataset.vnc)));
    root.querySelectorAll('[data-edit]').forEach((b) => b.addEventListener('click', () => openForm(b.dataset.edit)));
    root.querySelectorAll('[data-force]').forEach((b) => b.addEventListener('click', () => forceRestart(b.dataset.force)));
    el('dev-gw-restart')?.addEventListener('click', restartGateway);
    el('dev-gw-health')?.addEventListener('click', (e) => {
      e.preventDefault();
      const url = gw.health_url || `/wsproxy/${gw.port || 6080}/health`;
      window.open(url, '_blank', 'noopener');
    });
  }

  function deviceCard(d) {
    const s = stateOf(d.id);
    const online = isOnline(s);
    const unknown = s.online === undefined || s.online === null;
    const meta = TYPE_META[d.type] || TYPE_META.other;
    const latency = s.latency !== null && s.latency !== undefined ? `${Number(s.latency).toFixed(Number(s.latency) < 10 ? 1 : 0)} ms` : (s.via === 'tcp' ? 'TCP' : '');
    const onlineSince = s.online_since && online ? `在线 ${fmt.fmtUptime(Math.max(0, Math.floor(Date.now() / 1000) - Number(s.online_since)))}` : '';
    const detail = online ? (onlineSince || '在线') : (s.checked_at ? '离线' : '尚未探测');
    const p = d.power || {};
    const powerConfigured = !!p.type && p.type !== 'none';
    const powerState = s.power_state || (powerConfigured ? 'unknown' : 'none');
    const powerLabel = powerState === 'on' ? '开' : powerState === 'off' ? '关' : '未知';
    return `<div class="card dev-card col-6" data-device="${ui.esc(d.id)}">
      <div class="card-head">
        <div class="dev-icon ${ui.esc(d.type || 'other')}">${ui.icon(meta.icon)}</div>
        <div class="dev-head-text">
          <div class="card-title">${ui.esc(d.name)}</div>
          <div class="card-sub mono">${ui.esc(d.ip)}${d.mac ? ` · ${ui.esc(d.mac)}` : ''}</div>
        </div>
        <span class="pill ${online ? 'ok' : (unknown ? 'muted' : 'bad')}"><span class="dot ${online ? 'ok' : (unknown ? '' : 'bad')}"></span>${online ? '在线' : (unknown ? '未探测' : '离线')}</span>
      </div>
      <div class="dev-tags">
        <span class="pill muted">${ui.icon(meta.icon)}${ui.esc(meta.label)}</span>
        ${d.vnc_enabled ? `<span class="pill ${s.vnc_open ? 'ok' : 'muted'}">VNC ${s.vnc_open ? '就绪' : '端口关闭'}</span>` : ''}
        ${d.auto_wake ? `<span class="pill info">${ui.icon('bolt')}自动唤醒</span>` : ''}
        ${powerConfigured ? `<span class="pill ${powerState === 'on' ? 'ok' : powerState === 'off' ? 'muted' : 'warn'}">${ui.icon('power')}电源 ${powerLabel}</span>` : ''}
        ${latency ? `<span class="pill muted">${latency}</span>` : ''}
        ${s.wake_count ? `<span class="pill muted">已唤醒 ${Number(s.wake_count)} 次</span>` : ''}
      </div>
      <dl class="kv dev-kv">
        <dt>当前状态</dt><dd>${detail}${s.last_wake_trigger === 'auto' && !online ? ' · 等待自动唤醒' : ''}</dd>
        <dt>最近在线</dt><dd>${s.last_seen ? fmt.relTime(s.last_seen) : '—'}</dd>
        <dt>VNC 地址</dt><dd class="mono">${ui.esc(d.vnc_host || d.ip)}:${Number(d.vnc_port) || 5900}</dd>
        <dt>最近唤醒</dt><dd>${s.last_wake ? `${fmt.relTime(s.last_wake)}${s.last_wake_trigger === 'auto' ? ' · 自动' : ''}${s.last_wake_trigger === 'auto_cycle' ? ' · 断电重启' : ''}` : '—'}</dd>
        <dt>电源控制</dt><dd>${powerConfigured ? `${ui.esc(powerTypeLabel(p.type))} · ${powerLabel}${p.auto_cycle ? ' · 卡死自动重启' : ''}` : '<span class="muted">未配置（死机时只能到现场）</span>'}</dd>
        ${d.notes ? `<dt>备注</dt><dd>${ui.esc(d.notes)}</dd>` : ''}
      </dl>
      <div class="card-foot dev-actions">
        <button class="btn sm" data-wake="${ui.esc(d.id)}" ${!d.mac || waking.has(d.id) ? 'disabled' : ''}>${ui.icon('power')}${waking.has(d.id) ? '发送中…' : '唤醒'}</button>
        <button class="btn sm primary" data-vnc="${ui.esc(d.id)}" ${!d.vnc_enabled ? 'disabled' : ''}>${ui.icon('monitor')}远程桌面</button>
        <button class="btn sm danger" data-force="${ui.esc(d.id)}" ${!powerConfigured ? 'disabled' : ''} title="智能插座断电后重新上电">${ui.icon('power')}强制重启</button>
        <button class="btn sm ghost" data-edit="${ui.esc(d.id)}">${ui.icon('pencil')}编辑</button>
      </div>
    </div>`;
  }

  function gatewayCard(gw, watch) {
    const running = !!gw.running;
    const log = (gw.log_tail || []).slice(-6).join('\n');
    return `<div class="card-head">
        <div><div class="card-title">${ui.icon('vnc')}VNC 网关</div>
          <div class="card-sub">noVNC + WebSocket → 设备 5900 端口，经 Unraid 登录保护</div></div>
        <div class="card-actions"><span class="pill ${running ? 'ok' : 'bad'}"><span class="dot ${running ? 'ok' : 'bad'}"></span>${running ? '运行中' : '未运行'}</span></div>
      </div>
      <div class="split-3">
        <div class="mini-tile"><small>监听</small><b class="mono">127.0.0.1:${Number(gw.port) || 6080}</b></div>
        <div class="mini-tile"><small>noVNC</small><b>${ui.esc(gw.version || '—')}</b></div>
        <div class="mini-tile"><small>设备守护</small><b>${watch.running ? `运行中 · ${watch.interval || 20}s` : '未运行'}</b></div>
      </div>
      <dl class="kv dev-kv mt-16">
        <dt>访问入口</dt><dd class="mono">/wsproxy/${Number(gw.port) || 6080}/vnc.html</dd>
        <dt>自检</dt><dd><a href="#" id="dev-gw-health" class="mono primary-text">/wsproxy/${Number(gw.port) || 6080}/health</a></dd>
        <dt>状态更新</dt><dd>${data.updated ? fmt.relTime(data.updated) : '—'}</dd>
      </dl>
      <div class="row-flex mt-16 wrap">
        <button class="btn sm" id="dev-gw-restart">${ui.icon('restart')}重启网关</button>
        <span class="muted small">网关只监听 127.0.0.1，不会直接暴露到局域网。</span>
      </div>
      ${!running && log ? `<details class="dev-log"><summary>网关日志</summary><pre>${ui.esc(log)}</pre></details>` : ''}
      ${!gw.novnc ? `<div class="alert-item warning mt-12">${ui.icon('alert')}<div><b>noVNC 资源缺失</b><p>重新部署插件会把 app/vnc 资源一起上传。</p></div></div>` : ''}`;
  }

  function helpCard() {
    return `<div class="card-head"><div><div class="card-title">${ui.icon('info')}使用说明</div><div class="card-sub">远程开机 · 强制重启 · 远程桌面</div></div></div>
      <div class="dev-help">
        <b>${ui.icon('bolt')}Wake-on-LAN</b>
        <p>目标机器需在 BIOS/网卡中启用 Wake-on-LAN，并使用有线网络。Windows 还需关闭“快速启动”。魔术包会同时发往全网广播、子网广播和设备 IP。</p>
        <b>${ui.icon('monitor')}VNC 远程桌面</b>
        <p>192.168.31.197 已在 5900 端口运行 x11vnc。点“远程桌面”会在弹窗里打开 noVNC，输入 VNC 密码即可；网关通过 NAS 的 Unraid 登录校验，不会把 5900 直接暴露到公网。</p>
        <b>${ui.icon('clock')}保持在线</b>
        <p>开启“自动唤醒”后，守护进程会在设备离线 60 秒后尝试唤醒；连续失败会逐步退避到 30 分钟，避免无限重启。可随时在编辑里关闭。</p>
        <b>${ui.icon('power')}死机强制重启</b>
        <p>WoL 不能复位死机。给目标机配 Tasmota / Shelly / ESPHome 智能插座（或 PiKVM / 继电器），在编辑里填“电源控制”，点设备卡的“强制重启”：断电 → 上电 → 魔术包。只在完全卡死时用，正在写盘时断电可能损坏数据。</p>
        <b>${ui.icon('shield')}安全</b>
        <p>VNC 本身不加密，局域网内也建议设置密码。远程访问请走 Tailscale，不要直接映射 5900 到公网。</p>
      </div>`;
  }

  async function load(silent = false) {
    const my = ++seq;
    try {
      const d = await api.get('devices.list');
      if (my !== seq || destroyed) return;
      data = d;
      render();
      if (!silent && (!data.updated || Date.now() / 1000 - Number(data.updated) > 90)) {
        checkNow(true);
      }
    } catch (e) {
      if (e?.name === 'AuthError' || destroyed) return;
      if (!silent) ui.toast(e.message || '加载设备失败', 'bad');
    }
  }

  async function checkNow(silent = false) {
    if (checking || destroyed) return;
    checking = true;
    render();
    try {
      const r = await api.post('devices.check', {}, 90000);
      if (destroyed) return;
      data.state = r.state || data.state;
      data.updated = r.updated || data.updated;
      data.watch = r.watch || data.watch;
      data.gateway = r.gateway || data.gateway;
      render();
      if (!silent) ui.toast(r.busy ? '后台正在检测，请稍后刷新' : '设备状态已更新', r.busy ? 'warn' : 'ok');
    } catch (e) {
      if (e?.name !== 'AuthError' && !destroyed) ui.toast(e.message || '检测失败', 'bad');
    } finally {
      checking = false;
      if (!destroyed) render();
    }
  }

  async function wake(id) {
    if (waking.has(id)) return;
    const d = (data.items || []).find((x) => x.id === id);
    if (!d) return;
    waking.add(id);
    render();
    try {
      const r = await api.post('devices.wake', { id });
      const sent = (r.sent || []).filter((x) => x.bytes > 0).length;
      ui.toast(`魔术包已发送到 ${d.name}（${sent} 个目标），等待上线…`, 'ok', { ttl: 5000 });
      // Poll a few times; the watcher will also pick it up.
      [3000, 9000, 18000].forEach((ms) => {
        const t = setTimeout(() => { wakeTimers.delete(t); if (!destroyed) checkNow(true); }, ms);
        wakeTimers.add(t);
      });
    } catch (e) {
      if (e?.name !== 'AuthError') ui.toast(e.message || '唤醒失败', 'bad');
    } finally {
      waking.delete(id);
      if (!destroyed) render();
    }
  }

  async function forceRestart(id) {
    const d = (data.items || []).find((x) => x.id === id);
    if (!d) return;
    const p = d.power || {};
    if (!p.type || p.type === 'none') {
      ui.toast('请先在编辑里配置智能插座/继电器', 'warn');
      openForm(id);
      return;
    }
    const offDelay = Number(p.off_delay) || 6;
    const ok = await ctx.confirm({
      title: '强制重启（切断电源）',
      message: `将对“${d.name}”执行：智能插座断电 ${offDelay} 秒 → 上电 → 发送魔术包。只能在设备死机、完全无响应时使用；如果系统还在写盘，突然断电可能损坏数据。`,
      confirmText: '强制重启',
      danger: true,
      requireText: 'FORCE',
    });
    if (!ok) return;
    ui.toast(`正在对 ${d.name} 断电重启…`, 'info', { ttl: 12000 });
    try {
      const r = await api.post('devices.power.cycle', { id, confirm: 'FORCE' }, 120000);
      const wol = r.cycle && r.cycle.wol && r.cycle.wol.ok ? '，魔术包已发送' : '';
      ui.toast(`${d.name} 已断电重启${wol}，等待上线…`, 'ok', { ttl: 7000 });
      [3000, 10000, 25000, 45000].forEach((ms) => {
        const t = setTimeout(() => { wakeTimers.delete(t); if (!destroyed) checkNow(true); }, ms);
        wakeTimers.add(t);
      });
    } catch (e) {
      if (e?.name !== 'AuthError') ui.toast(e.message || '强制重启失败', 'bad', { ttl: 8000 });
    }
  }

  function openVnc(id) {
    modal?.close();
    const d = (data.items || []).find((x) => x.id === id);
    if (!d) return;
    api.get('devices.vnc', { id }).then((info) => {
      if (destroyed) return;
      const params = new URLSearchParams({
        autoconnect: '1',
        resize: 'scale',
        reconnect: '1',
        reconnect_delay: '2000',
        show_dot: '1',
        host: location.hostname,
        port: location.port || (location.protocol === 'https:' ? '443' : '80'),
        path: info.ws_path,
        encrypt: location.protocol === 'https:' ? '1' : '0',
      });
      const url = `vnc/vnc.html?${params.toString()}`;
      const running = !!(data.gateway && data.gateway.running);
      modal = ui.openModal({
        title: `远程桌面 · ${d.name}`,
        subtitle: `${info.vnc_host}:${info.vnc_port} · 输入 VNC 密码后连接`,
        size: 'wide',
        body: `<div class="vnc-wrap">
          ${!running ? `<div class="alert-item warning mb-12">${ui.icon('alert')}<div><b>VNC 网关未运行</b><p>先在设备页重启网关，或检查 /var/log/tanknas/vnc-gateway.log。</p></div></div>` : ''}
          <iframe class="vnc-frame" src="${ui.esc(url)}" allow="clipboard-read; clipboard-write" referrerpolicy="no-referrer" title="VNC"></iframe>
        </div>`,
        footer: `<button class="btn" id="vnc-copy">${ui.icon('link')}复制 VNC 地址</button>
          <a class="btn" href="${ui.esc(url)}" target="_blank" rel="noopener">${ui.icon('external')}新标签打开</a>
          <button class="btn primary" data-close>关闭</button>`,
        onClose: () => { modal = null; },
        onMount: (m) => {
          m.el.querySelector('#vnc-copy')?.addEventListener('click', () => ctx.copy(info.simple_url));
        },
      });
    }).catch((e) => {
      if (e?.name !== 'AuthError') ui.toast(e.message || '无法打开远程桌面', 'bad');
    });
  }

  function powerFormFields(p) {
    const typeOptions = [
      ['none', '未配置'], ['tasmota', 'Tasmota 智能插座'], ['shelly1', 'Shelly Gen1'],
      ['shelly2', 'Shelly Gen2'], ['esphome', 'ESPHome'], ['generic', '通用 HTTP（HA / PiKVM / 继电器）'],
    ].map(([k, label]) => `<option value="${k}" ${p.type === k ? 'selected' : ''}>${label}</option>`).join('');
    const schemeOptions = ['http', 'https'].map((k) => `<option value="${k}" ${p.scheme === k ? 'selected' : ''}>${k}</option>`).join('');
    return `
      <div class="field full power-section">
        <div class="form-section-title">${ui.icon('bolt')}电源控制（死机强制重启）</div>
        <p class="hint">WoL 只能唤醒关机/睡眠，无法复位死机。配置智能插座或继电器后，设备卡会出现“强制重启”：断电 → 上电 → 发送魔术包。</p>
      </div>
      <div class="field"><label>电源控制类型</label><select class="select" id="dev-power-type">${typeOptions}</select></div>
      <div class="field" data-pw="host"><label>协议</label><select class="select" id="dev-power-scheme">${schemeOptions}</select></div>
      <div class="field" data-pw="host"><label>主机 / IP</label><input class="input mono" id="dev-power-host" value="${ui.esc(p.host)}" placeholder="192.168.31.60" autocomplete="off"></div>
      <div class="field" data-pw="host"><label>端口</label><input class="input" id="dev-power-port" type="number" min="1" max="65535" value="${Number(p.port) || 80}"></div>
      <div class="field" data-pw="channel"><label>通道（从 0 开始）</label><input class="input" id="dev-power-channel" type="number" min="0" max="32" value="${Number(p.channel) || 0}"></div>
      <div class="field" data-pw="entity"><label>ESPHome 实体 ID</label><input class="input mono" id="dev-power-entity" value="${ui.esc(p.entity)}" placeholder="relay_1" autocomplete="off"></div>
      <div class="field" data-pw="auth"><label>用户名（可选）</label><input class="input" id="dev-power-user" value="${ui.esc(p.user)}" autocomplete="off"></div>
      <div class="field" data-pw="auth"><label>密码（可选）</label><input class="input" id="dev-power-pass" type="password" value="" placeholder="${p.pass_set ? '已保存，留空保持' : 'HTTP Basic 密码'}" autocomplete="new-password"></div>
      <div class="field" data-pw="auth"><label>Bearer Token（可选）</label><input class="input" id="dev-power-token" type="password" value="" placeholder="${p.token_set ? '已保存，留空保持' : 'HA / PiKVM 等'}" autocomplete="new-password"></div>
      <div class="field full" data-pw="generic"><label>开电 URL</label><input class="input mono" id="dev-power-on-url" value="${ui.esc(p.on_url)}" placeholder="http://192.168.31.60/api/gpio/power?action=on" autocomplete="off"><span class="hint">支持 {base} {host} {port} {channel} {entity} 占位符</span></div>
      <div class="field full" data-pw="generic"><label>断电 URL</label><input class="input mono" id="dev-power-off-url" value="${ui.esc(p.off_url)}" placeholder="http://192.168.31.60/api/gpio/power?action=off" autocomplete="off"></div>
      <div class="field full" data-pw="generic"><label>状态 URL（可选，用于判断开/关）</label><input class="input mono" id="dev-power-status-url" value="${ui.esc(p.status_url)}" placeholder="http://192.168.31.60/api/gpio/power" autocomplete="off"></div>
      <div class="field" data-pw="generic"><label>请求方法</label><select class="select" id="dev-power-method">${['GET', 'POST'].map((k) => `<option value="${k}" ${p.method === k ? 'selected' : ''}>${k}</option>`).join('')}</select></div>
      <div class="field" data-pw="advanced"><label>断电时长（秒）</label><input class="input" id="dev-power-off-delay" type="number" min="3" max="60" value="${Number(p.off_delay) || 6}"></div>
      <div class="field" data-pw="advanced"><label>上电后自动发魔术包</label><label class="check"><span class="switch"><input type="checkbox" id="dev-power-wol" ${p.wol_after !== false ? 'checked' : ''}><i></i></span><span>唤醒 + 启动</span></label></div>
      <div class="field" data-pw="advanced"><label>卡死后自动断电重启</label><label class="check"><span class="switch"><input type="checkbox" id="dev-power-auto-cycle" ${p.auto_cycle ? 'checked' : ''}><i></i></span><span>离线且 WoL 两次失败后</span></label></div>
      <div class="field" data-pw="advanced"><label>离线多少秒后自动重启</label><input class="input" id="dev-power-cycle-after" type="number" min="120" max="86400" value="${Number(p.cycle_after) || 900}"></div>
      <div class="field" data-pw="advanced"><label>每个离线周期最多重启</label><input class="input" id="dev-power-max-cycles" type="number" min="0" max="10" value="${p.max_cycles === 0 ? 0 : (Number(p.max_cycles) || 1)}"><span class="hint">0 表示关闭</span></div>
      <div class="field full" data-pw="advanced"><label class="check"><span class="switch"><input type="checkbox" id="dev-power-tls-insecure" ${p.tls_insecure ? 'checked' : ''}><i></i></span><span>跳过 HTTPS 证书校验（自签名设备才需要）</span></label></div>`;
  }

  function openForm(id = '') {
    modal?.close();
    const existing = id ? (data.items || []).find((x) => x.id === id) : null;
    const d = existing || {
      id: '', name: '', type: 'pc', ip: '', mac: '', broadcast: '', wol_port: 9, check_port: 0,
      auto_wake: false, wake_cooldown: 600, vnc_enabled: true, vnc_host: '', vnc_port: 5900, notes: '',
    };
    const typeOptions = TYPES.map(([k, label]) => `<option value="${k}" ${d.type === k ? 'selected' : ''}>${label}</option>`).join('');
    const power = Object.assign(defaultPower(), existing && existing.power ? existing.power : {});
    const body = `<div class="form-grid">
      <div class="field full"><label>名称</label><input class="input" id="dev-name" value="${ui.esc(d.name)}" placeholder="例如：客厅小主机" autocomplete="off"></div>
      <div class="field"><label>类型</label><select class="select" id="dev-type">${typeOptions}</select></div>
      <div class="field"><label>IPv4</label><input class="input mono" id="dev-ip" value="${ui.esc(d.ip)}" placeholder="192.168.31.50" autocomplete="off"></div>
      <div class="field"><label>MAC 地址</label><input class="input mono" id="dev-mac" value="${ui.esc(d.mac)}" placeholder="AA:BB:CC:DD:EE:FF" autocomplete="off"></div>
      <div class="field"><label>广播地址（可选）</label><input class="input mono" id="dev-broadcast" value="${ui.esc(d.broadcast)}" placeholder="留空自动使用网段广播" autocomplete="off"></div>
      <div class="field"><label>WoL 端口</label><input class="input" id="dev-wol-port" type="number" min="1" max="65535" value="${Number(d.wol_port) || 9}"></div>
      <div class="field"><label>在线探测端口（可选）</label><input class="input" id="dev-check-port" type="number" min="0" max="65535" value="${Number(d.check_port) || 0}"><span class="hint">ping 不通时用这个端口判断在线，0 表示仅 ping</span></div>
      <div class="field"><label>自动唤醒</label><label class="check"><span class="switch"><input type="checkbox" id="dev-auto" ${d.auto_wake ? 'checked' : ''}><i></i></span><span>离线 60 秒后自动发魔术包</span></label></div>
      <div class="field"><label>唤醒冷却（秒）</label><input class="input" id="dev-cooldown" type="number" min="60" max="86400" value="${Number(d.wake_cooldown) || 600}"></div>
      <div class="field full"><label>VNC 远程桌面</label><label class="check"><span class="switch"><input type="checkbox" id="dev-vnc-enabled" ${d.vnc_enabled ? 'checked' : ''}><i></i></span><span>允许通过控制台 noVNC 连接</span></label></div>
      <div class="field"><label>VNC 主机</label><input class="input mono" id="dev-vnc-host" value="${ui.esc(d.vnc_host)}" placeholder="留空使用 IPv4" autocomplete="off"></div>
      <div class="field"><label>VNC 端口</label><input class="input" id="dev-vnc-port" type="number" min="1" max="65535" value="${Number(d.vnc_port) || 5900}"></div>
      ${powerFormFields(power)}
      <div class="field full"><label>备注</label><textarea class="input" id="dev-notes" rows="2" placeholder="系统、用途、VNC 密码提示…">${ui.esc(d.notes)}</textarea></div>
    </div>`;
    modal = ui.openModal({
      title: existing ? '编辑设备' : '添加设备',
      subtitle: existing ? `${existing.ip} · ${existing.mac || '未配置 MAC'}` : 'WoL 需要 MAC 地址',
      size: 'wide',
      body,
      footer: `${existing ? `<button class="btn danger" id="dev-delete">${ui.icon('trash')}删除</button><span class="spacer"></span>` : ''}
        <button class="btn" data-close>取消</button>
        <button class="btn primary" id="dev-save">${ui.icon('save')}保存</button>`,
      onClose: () => { modal = null; },
      onMount: (m) => {
        const powerTypeEl = m.el.querySelector('#dev-power-type');
        const updatePowerFields = () => {
          const t = powerTypeEl ? powerTypeEl.value : 'none';
          const on = t !== 'none';
          m.el.querySelectorAll('[data-pw]').forEach((el) => {
            const kind = el.dataset.pw;
            let show = on;
            if (kind === 'channel') show = ['tasmota', 'shelly1', 'shelly2'].includes(t);
            else if (kind === 'entity') show = t === 'esphome';
            else if (kind === 'generic') show = t === 'generic';
            el.hidden = !show;
          });
        };
        powerTypeEl?.addEventListener('change', updatePowerFields);
        updatePowerFields();
        m.el.querySelector('#dev-save')?.addEventListener('click', async (ev) => {
          const btn = ev.currentTarget;
          const payload = {
            id: existing ? existing.id : '',
            name: m.el.querySelector('#dev-name').value.trim(),
            type: m.el.querySelector('#dev-type').value,
            ip: m.el.querySelector('#dev-ip').value.trim(),
            mac: m.el.querySelector('#dev-mac').value.trim(),
            broadcast: m.el.querySelector('#dev-broadcast').value.trim(),
            wol_port: Number(m.el.querySelector('#dev-wol-port').value) || 9,
            check_port: Number(m.el.querySelector('#dev-check-port').value) || 0,
            auto_wake: m.el.querySelector('#dev-auto').checked,
            wake_cooldown: Number(m.el.querySelector('#dev-cooldown').value) || 600,
            vnc_enabled: m.el.querySelector('#dev-vnc-enabled').checked,
            vnc_host: m.el.querySelector('#dev-vnc-host').value.trim(),
            vnc_port: Number(m.el.querySelector('#dev-vnc-port').value) || 5900,
            power: {
              type: m.el.querySelector('#dev-power-type').value,
              scheme: m.el.querySelector('#dev-power-scheme').value,
              host: m.el.querySelector('#dev-power-host').value.trim(),
              port: Number(m.el.querySelector('#dev-power-port').value) || 80,
              channel: Number(m.el.querySelector('#dev-power-channel').value) || 0,
              entity: m.el.querySelector('#dev-power-entity').value.trim(),
              user: m.el.querySelector('#dev-power-user').value.trim(),
              pass: m.el.querySelector('#dev-power-pass').value || (power.pass_set ? '***' : ''),
              token: m.el.querySelector('#dev-power-token').value || (power.token_set ? '***' : ''),
              on_url: m.el.querySelector('#dev-power-on-url').value.trim(),
              off_url: m.el.querySelector('#dev-power-off-url').value.trim(),
              status_url: m.el.querySelector('#dev-power-status-url').value.trim(),
              method: m.el.querySelector('#dev-power-method').value,
              off_delay: Number(m.el.querySelector('#dev-power-off-delay').value) || 6,
              wol_after: m.el.querySelector('#dev-power-wol').checked,
              auto_cycle: m.el.querySelector('#dev-power-auto-cycle').checked,
              cycle_after: Number(m.el.querySelector('#dev-power-cycle-after').value) || 900,
              max_cycles: Number(m.el.querySelector('#dev-power-max-cycles').value) || 0,
              tls_insecure: m.el.querySelector('#dev-power-tls-insecure').checked,
            },
            notes: m.el.querySelector('#dev-notes').value.trim(),
          };
          if (!payload.name) { ui.toast('请填写设备名称', 'bad'); return; }
          if (!/^\d{1,3}(?:\.\d{1,3}){3}$/.test(payload.ip)) { ui.toast('IPv4 地址无效', 'bad'); return; }
          if (payload.mac && !/^([0-9a-f]{2}[:-]){5}[0-9a-f]{2}$/i.test(payload.mac.replace(/\s+/g, ''))) {
            ui.toast('MAC 地址格式应为 AA:BB:CC:DD:EE:FF', 'bad');
            return;
          }
          if (payload.power.type !== 'none' && payload.power.type !== 'generic' && !payload.power.host) {
            ui.toast('请填写智能插座主机/IP', 'bad');
            return;
          }
          if (payload.power.type === 'esphome' && !payload.power.entity) {
            ui.toast('请填写 ESPHome 实体 ID', 'bad');
            return;
          }
          if (payload.power.type === 'generic' && !payload.power.host && !payload.power.on_url && !payload.power.off_url) {
            ui.toast('通用 HTTP 至少填写主机或开/关 URL', 'bad');
            return;
          }
          btn.disabled = true;
          try {
            await api.post('devices.save', { device: JSON.stringify(payload) });
            ui.toast(existing ? '设备已更新' : '设备已添加', 'ok');
            modal?.close();
            await load(true);
          } catch (e) {
            if (e?.name !== 'AuthError') ui.toast(e.message || '保存失败', 'bad');
            btn.disabled = false;
          }
        });
        m.el.querySelector('#dev-delete')?.addEventListener('click', async () => {
          const ok = await ctx.confirm({
            title: '删除设备',
            message: `确定从列表删除“${existing.name}”？不会影响设备本身。`,
            confirmText: '删除',
            danger: true,
          });
          if (!ok) return;
          try {
            await api.post('devices.delete', { id: existing.id });
            ui.toast('设备已删除', 'ok');
            modal?.close();
            await load(true);
          } catch (e) {
            if (e?.name !== 'AuthError') ui.toast(e.message || '删除失败', 'bad');
          }
        });
      },
    });
  }

  async function openScan() {
    modal?.close();
    modal = ui.openModal({
      title: '扫描局域网',
      subtitle: '通过并行 ping 唤醒 ARP 表，仅用于发现设备',
      size: 'wide',
      body: `<div id="scan-body" class="boot-loading"><span class="spinner"></span><p>正在扫描，约需 5–10 秒…</p></div>`,
      footer: `<button class="btn" data-close>关闭</button>`,
      onClose: () => { modal = null; },
    });
    const body = modal.el.querySelector('#scan-body');
    try {
      const r = await api.post('devices.scan', {}, 45000);
      if (destroyed || !body) return;
      const hosts = r.hosts || [];
      body.innerHTML = `<div class="scan-summary">${ui.icon('search')}<span>${ui.esc(r.subnet)} · 发现 <b>${hosts.length}</b> 台主机</span></div>
        ${hosts.length ? `<div class="scan-list">
          <div class="scan-row scan-head"><span>地址</span><span>MAC</span><span>状态</span><span>操作</span></div>
          ${hosts.map((h) => `<div class="scan-row" data-ip="${ui.esc(h.ip)}">
            <span class="mono">${ui.esc(h.ip)}</span>
            <span class="mono small">${ui.esc(h.mac)}</span>
            <span>${h.known ? `<span class="pill ok">${ui.esc(h.name || '已添加')}</span>` : `<span class="pill muted">${h.state === 'REACHABLE' || h.state === 'DELAY' ? '在线' : h.state === 'STALE' ? '最近在线' : ui.esc(h.state)}</span>`}</span>
            <span><button class="btn sm" data-add="${ui.esc(h.ip)}" data-mac="${ui.esc(h.mac)}" ${h.known ? 'disabled' : ''}>${h.known ? '已添加' : '添加'}</button></span>
          </div>`).join('')}
        </div>` : ui.emptyState('没有发现新主机', '确认 NAS 和目标在同一二层网络，且防火墙允许 ICMP。', 'network')}`;
      body.querySelectorAll('[data-add]').forEach((b) => b.addEventListener('click', async () => {
        const ip = b.dataset.add;
        const mac = b.dataset.mac;
        b.disabled = true;
        try {
          await api.post('devices.save', { device: JSON.stringify({
            name: `设备 ${ip}`, type: 'pc', ip, mac,
            wol_port: 9, check_port: 0, auto_wake: false, wake_cooldown: 600,
            vnc_enabled: false, vnc_host: ip, vnc_port: 5900, notes: '',
          }) });
          b.textContent = '已添加';
          ui.toast(`已添加 ${ip}`, 'ok');
          await load(true);
        } catch (e) {
          b.disabled = false;
          if (e?.name !== 'AuthError') ui.toast(e.message || '添加失败', 'bad');
        }
      }));
    } catch (e) {
      if (body) body.innerHTML = ui.emptyState('扫描失败', e.message || '', 'alert-circle');
    }
  }

  async function restartGateway() {
    try {
      ui.toast('正在重启 VNC 网关…', 'info', { ttl: 2500 });
      const r = await api.post('devices.gateway.restart', {}, 30000);
      data.gateway = r.gateway || data.gateway;
      render();
      ui.toast(r.gateway?.running ? 'VNC 网关已重启' : '网关未运行，请查看日志', r.gateway?.running ? 'ok' : 'bad');
    } catch (e) {
      if (e?.name !== 'AuthError') ui.toast(e.message || '重启失败', 'bad');
    }
  }

  await load();
  timer = setInterval(() => {
    if (document.hidden || destroyed) return;
    load(true);
  }, 15000);

  return {
    destroy() {
      destroyed = true;
      clearInterval(timer);
      wakeTimers.forEach((t) => clearTimeout(t));
      wakeTimers.clear();
      modal?.close();
    },
    async refresh() {
      await load(true);
      await checkNow(true);
    },
  };
}
