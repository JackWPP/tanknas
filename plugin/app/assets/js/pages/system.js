// System: hardware, network, remote access, logs, notifications, tasks, power.
import api, { apiUrl } from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

const TABS = [
  ['overview', '概览'], ['network', '网络'], ['remote', '远程访问'], ['logs', '日志'],
  ['notifications', '通知'], ['tasks', '任务计划'], ['power', '电源'],
];

export async function mount(root, ctx) {
  let tab = ctx.params.tab || 'overview';
  if (!TABS.some(([k]) => k === tab)) tab = 'overview';
  let seq = 0;
  let remoteTimer = null;
  let logTimer = null;
  let logKind = 'syslog';
  let logFilter = '';
  let logAuto = false;

  root.innerHTML = `
    <div class="tabs" id="sys-tabs">${TABS.map(([k, label]) => `<button data-tab="${k}" class="${k === tab ? 'active' : ''}">${label}</button>`).join('')}</div>
    <div id="sys-content"><div class="boot-loading"><span class="spinner"></span><p>正在加载…</p></div></div>`;

  const content = root.querySelector('#sys-content');

  function clearTimers() {
    clearInterval(remoteTimer); remoteTimer = null;
    clearInterval(logTimer); logTimer = null;
  }

  async function switchTab(name) {
    if (name === tab && content.dataset.loaded === '1') return;
    tab = name;
    content.dataset.loaded = '0';
    root.querySelectorAll('#sys-tabs [data-tab]').forEach((b) => b.classList.toggle('active', b.dataset.tab === name));
    try {
      history.replaceState(null, '', `#/system?tab=${encodeURIComponent(name)}`);
    } catch {
      /* file:// preview */
    }
    clearTimers();
    content.innerHTML = `<div class="boot-loading"><span class="spinner"></span><p>正在加载…</p></div>`;
    const my = ++seq;
    try {
      if (name === 'overview') await renderOverview(my);
      if (name === 'network') await renderNetwork(my);
      if (name === 'remote') await renderRemote(my);
      if (name === 'logs') await renderLogs(my);
      if (name === 'notifications') await renderNotifications(my);
      if (name === 'tasks') await renderTasks(my);
      if (name === 'power') await renderPower(my);
      if (my === seq) content.dataset.loaded = '1';
    } catch (e) {
      if (e?.name === 'AuthError') return;
      if (my !== seq) return;
      content.innerHTML = ui.emptyState('加载失败', e.message || '', 'alert-circle');
    }
  }

  /* ---------------- overview ---------------- */
  async function renderOverview(my) {
    const [info, net] = await Promise.all([api.get('system.info'), api.get('network')]);
    if (my !== seq) return;
    const mem = info.memory;
    content.innerHTML = `
      <div class="grid g12">
        <div class="card col-6">
          <div class="card-head"><div><div class="card-title">${ui.icon('system')}系统</div><div class="card-sub">Unraid OS</div></div></div>
          <dl class="kv">
            <dt>主机名</dt><dd>${ui.esc(info.hostname)} <span class="muted small">(${ui.esc(info.hostname)}.local)</span></dd>
            <dt>Unraid 版本</dt><dd>${ui.esc(info.unraid_version)}</dd>
            <dt>内核</dt><dd class="mono">${ui.esc(info.kernel)}</dd>
            <dt>架构</dt><dd>${ui.esc(info.arch)}</dd>
            <dt>运行时间</dt><dd>${fmt.fmtUptime(info.uptime)} <span class="muted small">启动于 ${fmt.fmtDateTime(info.boot_time)}</span></dd>
            <dt>时区</dt><dd>${ui.esc(info.timezone)}</dd>
          </dl>
        </div>
        <div class="card col-6">
          <div class="card-head"><div><div class="card-title">${ui.icon('cpu')}硬件</div><div class="card-sub">${info.board.vendor ? `${ui.esc(info.board.vendor)} · ` : ''}${ui.esc(info.board.name || '')}</div></div></div>
          <dl class="kv">
            <dt>处理器</dt><dd>${ui.esc(info.cpu.model)}</dd>
            <dt>核心 / 频率</dt><dd>${info.cpu.cores} 核${info.cpu.freq_mhz ? ` · ${info.cpu.freq_mhz} MHz` : ''}</dd>
            <dt>内存</dt><dd>${fmt.fmtBytes(mem.total)}（已用 ${fmt.fmtBytes(mem.used)} / 可用 ${fmt.fmtBytes(mem.available)}）</dd>
            <dt>内存条</dt><dd>${(info.memory_modules || []).map((m) => `${ui.esc(m.size)} ${ui.esc(m.speed)} ${ui.esc(m.manufacturer)} <span class="muted">(${ui.esc(m.locator)})</span>`).join('<br>') || '—'}</dd>
            <dt>主板</dt><dd>${ui.esc(info.board.name || '—')}</dd>
          </dl>
        </div>
        <div class="card col-4">
          <div class="card-head"><div><div class="card-title">${ui.icon('database')}组件版本</div></div></div>
          <dl class="kv">
            <dt>TankNAS</dt><dd>${ui.esc(info.versions.tanknas)}</dd>
            <dt>PHP</dt><dd>${ui.esc(info.versions.php)}</dd>
            <dt>nginx</dt><dd>${ui.esc(info.versions.nginx || '—')}</dd>
            <dt>Docker</dt><dd>${ui.esc(info.versions.docker || '未运行')}</dd>
            <dt>Tailscale</dt><dd>${ui.esc(info.versions.tailscale || '未安装')}</dd>
          </dl>
        </div>
        <div class="card col-4">
          <div class="card-head"><div><div class="card-title">${ui.icon('usb')}启动闪存</div></div></div>
          <div class="stat-value">${fmt.fmtBytes(info.flash.total - info.flash.free)}<small>/ ${fmt.fmtBytes(info.flash.total)}</small></div>
          <div class="bar ok mt-12"><i style="width:${info.flash.total ? ((info.flash.total - info.flash.free) / info.flash.total * 100).toFixed(1) : 0}%"></i></div>
          <div class="meter-row"><span>可用 ${fmt.fmtBytes(info.flash.free)}</span><span>/boot</span></div>
        </div>
        <div class="card col-4">
          <div class="card-head"><div><div class="card-title">${ui.icon('network')}网络</div></div></div>
          <dl class="kv">
            ${(net.network.interfaces || []).filter((i) => !i.virtual).map((i) => `<dt>${ui.esc(i.name)}</dt><dd class="mono">${ui.esc(i.ip)}/${i.prefix}</dd>`).join('')}
            <dt>网关</dt><dd class="mono">${ui.esc(net.network.gateway || '—')}</dd>
            <dt>DNS</dt><dd class="mono">${(net.network.dns || []).map(ui.esc).join(', ') || '<span class="muted">未配置</span>'}</dd>
            <dt>mDNS</dt><dd class="mono">${ui.esc(net.network.mdns)}</dd>
          </dl>
        </div>
        <div class="card col-12">
          <div class="card-head"><div><div class="card-title">${ui.icon('shield')}维护</div><div class="card-sub">诊断与系统工具</div></div></div>
          <div class="row-flex wrap">
            <button class="btn sm" id="diag-btn">${ui.icon('download')}下载诊断包</button>
            <a class="btn sm" href="/Main">${ui.icon('external')}Unraid 主界面</a>
            <a class="btn sm" href="/Tools">${ui.icon('terminal')}Unraid 工具</a>
            <span class="muted small" style="margin-left:auto">诊断包含系统信息、存储状态、SMART、日志（已脱敏）</span>
          </div>
        </div>
      </div>`;
    content.querySelector('#diag-btn').addEventListener('click', downloadDiagnostics);
  }

  async function downloadDiagnostics() {
    const btn = content.querySelector('#diag-btn');
    btn.disabled = true;
    ui.toast('正在生成诊断包…', 'info', { ttl: 3000 });
    try {
      const data = await api.get('diagnostics', {}, 120000);
      const blob = new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' });
      const a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = `tanknas-diagnostics-${new Date().toISOString().slice(0, 19).replace(/[:T]/g, '')}.json`;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(a.href), 20000);
      ui.toast('诊断包已开始下载', 'ok');
    } catch (e) { ui.toast(e.message || '生成失败', 'bad'); }
    finally { btn.disabled = false; }
  }

  /* ---------------- network ---------------- */
  async function renderNetwork(my) {
    const net = await api.get('network');
    if (my !== seq) return;
    const n = net.network;
    const ts = net.tailscale;
    content.innerHTML = `
      <div class="grid g12">
        <div class="card col-8">
          <div class="card-head"><div><div class="card-title">${ui.icon('network')}网络接口</div><div class="card-sub">${ui.esc(n.hostname)} · ${ui.esc(n.mdns)}</div></div></div>
          <div class="table-wrap"><table class="tbl">
            <thead><tr><th>接口</th><th>IPv4</th><th>MAC</th><th>状态</th><th class="num">速率</th></tr></thead>
            <tbody>${(n.interfaces || []).map((i) => `<tr>
              <td><b>${ui.esc(i.name)}</b>${i.virtual ? ' <span class="pill muted">虚拟</span>' : ''}</td>
              <td class="mono">${ui.esc(i.ip)}/${i.prefix}</td>
              <td class="mono small">${ui.esc(i.mac)}</td>
              <td>${i.state === 'up' ? '<span class="pill ok">已连接</span>' : `<span class="pill muted">${ui.esc(i.state)}</span>`}</td>
              <td class="num">${i.speed_mbps ? `${i.speed_mbps} Mbps` : '—'}</td>
            </tr>`).join('')}</tbody></table></div>
        </div>
        <div class="card col-4">
          <div class="card-head"><div><div class="card-title">${ui.icon('link')}连接信息</div></div></div>
          <dl class="kv">
            <dt>默认网关</dt><dd class="mono">${ui.esc(n.gateway || '—')}</dd>
            <dt>DNS</dt><dd class="mono">${(n.dns || []).map(ui.esc).join('<br>') || '未配置'}</dd>
            <dt>WebGUI</dt><dd><a class="mono" style="color:var(--primary)" href="http://${ui.esc(n.hostname)}.local:${n.ports.http}/">${ui.esc(n.hostname)}.local:${n.ports.http}</a></dd>
            <dt>SSH</dt><dd>${n.ports.ssh ? `端口 ${n.ports.ssh}` : '已关闭'}</dd>
            <dt>HTTPS</dt><dd>${n.ports.ssl ? '已启用' : '未启用'}</dd>
          </dl>
          <div class="divider"></div>
          <div class="spread"><span class="small muted">域名解析</span><span class="pill ${(n.dns || []).length ? 'ok' : 'bad'}">${(n.dns || []).length ? '正常' : '未配置'}</span></div>
          <button class="btn sm mt-12 block" id="dns-fix">${ui.icon('refresh')}修复 DNS（写入 192.168.31.1 / 223.5.5.5）</button>
        </div>
        <div class="card col-12">
          <div class="card-head"><div><div class="card-title">${ui.icon('network')}远程访问</div><div class="card-sub">Tailscale 状态摘要</div></div><div class="card-actions"><button class="btn sm ghost" id="goto-remote">管理 ${ui.icon('chevron-right')}</button></div></div>
          <div class="row-flex wrap">
            <span class="pill ${ts.backend === 'Running' ? 'ok' : 'muted'}"><span class="dot ${ts.backend === 'Running' ? 'ok' : ''}"></span>${ui.esc(ts.backend)}</span>
            ${(ts.ips || []).map((ip) => `<span class="mono small">${ui.esc(ip)}</span>`).join('')}
            ${ts.dns_name ? `<span class="mono small">${ui.esc(ts.dns_name)}</span>` : ''}
            ${!ts.installed ? '<span class="muted small">组件尚未安装</span>' : ''}
          </div>
        </div>
      </div>`;
    content.querySelector('#dns-fix').addEventListener('click', async () => {
      try {
        const r = await api.post('dns.repair');
        ui.toast(r.repaired ? 'DNS 已修复' : 'DNS 无需修复', 'ok');
        switchTab('network');
      } catch (e) { ui.toast(e.message || '修复失败', 'bad'); }
    });
    content.querySelector('#goto-remote').addEventListener('click', () => switchTab('remote'));
  }

  /* ---------------- remote access ---------------- */
  async function renderRemote(my) {
    const [ts, settings] = await Promise.all([api.get('tailscale.status'), api.get('settings.get')]);
    if (my !== seq) return;
    const cfg = settings.config;
    const running = ts.backend === 'Running';
    content.innerHTML = `
      <div class="grid g12">
        <div class="card col-8">
          <div class="card-head">
            <div><div class="card-title">${ui.icon('shield')}Tailscale 远程访问</div><div class="card-sub">无需公网端口，任何登录 tailnet 的设备都可访问 NAS</div></div>
            <div class="card-actions"><span class="pill ${running ? 'ok' : ts.installed ? 'warn' : 'muted'}">${running ? '已连接' : ts.installed ? '未连接' : '未安装'}</span></div>
          </div>
          ${running ? `
            <div class="split-3 mb-16">
              <div class="mini-tile"><small>节点 IP</small><b class="mono">${ui.esc(ts.ips?.[0] || '—')}</b></div>
              <div class="mini-tile"><small>MagicDNS</small><b class="mono ellipsis" style="font-size:12px">${ui.esc(ts.dns_name || '—')}</b></div>
              <div class="mini-tile"><small>客户端版本</small><b>${ui.esc((ts.version || '').split('-')[0] || '—')}</b></div>
            </div>
            <div class="field"><label>远程访问地址</label>
              ${(ts.urls || []).map((u) => `<div class="row-flex mb-8"><code class="code-inline" style="flex:1;overflow:auto">${ui.esc(u)}</code><button class="btn sm" data-copy="${ui.esc(u)}">${ui.icon('copy')}复制</button><a class="btn sm" href="${ui.esc(u)}" target="_blank">${ui.icon('external')}打开</a></div>`).join('') || '<span class="muted small">尚未取得地址</span>'}
            </div>
            <div class="row-flex">
              <button class="btn sm" id="ts-down">${ui.icon('power')}断开连接</button>
              <button class="btn sm ghost" id="ts-refresh">${ui.icon('refresh')}刷新状态</button>
              <a class="btn sm ghost" href="https://login.tailscale.com/admin/machines" target="_blank">Tailscale 管理台 ${ui.icon('external')}</a>
            </div>` : `
            <div class="alert-item warning mb-16" style="background:var(--warn-weak);border-color:transparent">${ui.icon('alert')}
              <div><b>${ts.installed ? 'Tailscale 尚未连接' : 'Tailscale 组件未找到'}</b>
                <p>${ts.installed ? '点击下方按钮启动并登录 NAS 节点。首次登录需要打开一次授权链接。' : '请确认插件已完整安装（包含 tailscale 二进制）。'}</p></div>
            </div>
            ${ts.auth_url ? `<div class="field"><label>授权链接（在任意设备打开并登录）</label>
              <div class="row-flex"><code class="code-inline" style="flex:1;overflow:auto">${ui.esc(ts.auth_url)}</code><button class="btn sm primary" data-copy="${ui.esc(ts.auth_url)}">复制</button><a class="btn sm" href="${ui.esc(ts.auth_url)}" target="_blank">打开</a></div></div>` : ''}
            <div class="row-flex"><button class="btn primary" id="ts-up" ${ts.installed ? '' : 'disabled'}>${ui.icon('link')}连接 Tailscale</button><span class="muted small" id="ts-msg"></span></div>
            ${!ts.installed ? `<div class="mt-12"><button class="btn sm" id="reinstall">${ui.icon('refresh')}重新安装插件组件</button></div>` : ''}`}
        </div>
        <div class="card col-4">
          <div class="card-head"><div><div class="card-title">${ui.icon('settings')}配置</div></div></div>
          <div class="field"><label>设备名称（MagicDNS）</label><input class="input" id="ts-host" value="${ui.esc(cfg.tailscale?.hostname || 'tanknas')}" ${running ? 'disabled' : ''}><span class="hint">将得到 http://名称.example-tailnet.ts.net</span></div>
          <div class="field"><label>开机自动启动</label><label class="check"><span class="switch"><input type="checkbox" id="ts-enable" ${cfg.tailscale?.enabled ? 'checked' : ''}><i></i></span><span>随 NAS 启动</span></label></div>
          <div class="field"><label>Auth Key（可选）</label><input class="input" id="ts-key" type="password" placeholder="${cfg.tailscale?.authkey_set ? '已保存，留空保持不变' : '可粘贴一次性 auth key 免交互'}" autocomplete="off"><span class="hint">留空则使用授权链接登录；保存后仅存放在 NAS 本地。</span></div>
          <button class="btn primary block" id="ts-save">${ui.icon('save')}保存配置</button>
          <div class="divider"></div>
          <div class="small muted">tailscaled 日志</div>
          <pre class="logbox mt-8" style="max-height:180px">${ui.esc((ts.log || []).slice(-12).join('\n') || '暂无日志')}</pre>
        </div>
      </div>`;

    content.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', () => ctx.copy(b.dataset.copy)));
    content.querySelector('#ts-refresh')?.addEventListener('click', () => switchTab('remote'));
    content.querySelector('#ts-up')?.addEventListener('click', async () => {
      const btn = content.querySelector('#ts-up');
      btn.disabled = true;
      content.querySelector('#ts-msg').textContent = '正在启动…';
      try {
        await api.post('tailscale.connect');
        ui.toast('已启动 Tailscale，正在等待授权…', 'ok');
        pollRemote();
      } catch (e) {
        ui.toast(e.message || '启动失败', 'bad');
        btn.disabled = false;
      }
    });
    content.querySelector('#ts-down')?.addEventListener('click', async () => {
      const ok = await ctx.confirm({ title: '断开 Tailscale', message: '断开后远程设备将无法访问 NAS，局域网不受影响。', confirmText: '断开', danger: true });
      if (!ok) return;
      try { await api.post('tailscale.disconnect'); ui.toast('已断开', 'ok'); switchTab('remote'); } catch (e) { ui.toast(e.message || '断开失败', 'bad'); }
    });
    content.querySelector('#ts-save')?.addEventListener('click', async () => {
      try {
        await api.post('settings.save', {
          tailscale_hostname: content.querySelector('#ts-host').value.trim(),
          tailscale_authkey: content.querySelector('#ts-key').value.trim() || '***',
        });
        ui.toast('配置已保存', 'ok');
        switchTab('remote');
      } catch (e) { ui.toast(e.message || '保存失败', 'bad'); }
    });
    content.querySelector('#ts-enable')?.addEventListener('change', async (e) => {
      try {
        await api.post('tailscale.enable', { enabled: e.target.checked ? 1 : 0 });
        ui.toast(e.target.checked ? '已开启开机自动连接' : '已关闭开机自动连接', 'ok');
      } catch (err) { ui.toast(err.message || '设置失败', 'bad'); e.target.checked = !e.target.checked; }
    });
    content.querySelector('#reinstall')?.addEventListener('click', () => ui.toast('请重新运行部署脚本以安装 Tailscale 组件', 'info'));

    function pollRemote() {
      clearInterval(remoteTimer);
      remoteTimer = setInterval(async () => {
        if (document.hidden || tab !== 'remote') return;
        try {
          const s = await api.get('tailscale.status');
          if (s.backend === 'Running' || (s.auth_url && s.auth_url !== ts.auth_url)) switchTab('remote');
        } catch { /* ignore */ }
      }, 3000);
    }
    if (!running) pollRemote();
  }

  /* ---------------- logs ---------------- */
  async function renderLogs(my) {
    content.innerHTML = `
      <div class="card">
        <div class="card-head">
          <div><div class="card-title">${ui.icon('terminal')}日志</div><div class="card-sub" id="log-sub">系统日志</div></div>
          <div class="card-actions">
            <div class="chart-tabs" id="log-kind"><button class="chart-tab ${logKind === 'syslog' ? 'active' : ''}" data-k="syslog">系统日志</button><button class="chart-tab ${logKind === 'audit' ? 'active' : ''}" data-k="audit">操作审计</button></div>
            <input class="input sm" id="log-filter" placeholder="过滤关键字" value="${ui.esc(logFilter)}" style="width:160px">
            <label class="check"><input type="checkbox" id="log-auto" ${logAuto ? 'checked' : ''}>自动刷新</label>
            <button class="btn sm" id="log-refresh">${ui.icon('refresh')}刷新</button>
            <a class="btn sm ghost" id="log-download" href="${apiUrl('files.download', { path: '/var/log/syslog' })}">${ui.icon('download')}下载</a>
          </div>
        </div>
        <pre class="logbox" id="logbox"><div class="boot-loading"><span class="spinner"></span></div></pre>
      </div>`;
    const load = async (silent = false) => {
      try {
        const d = logKind === 'syslog'
          ? await api.get('logs.syslog', { lines: 400, filter: logFilter })
          : await api.get('logs.audit', { lines: 400 });
        if (my !== seq) return;
        const box = content.querySelector('#logbox');
        if (!box) return;
        let lines = d.lines || [];
        if (logKind === 'audit') lines = lines.reverse();
        box.innerHTML = lines.map((l) => {
          const cls = /error|fail|crit|denied/i.test(l) ? 'lv-err' : /warn|invalid/i.test(l) ? 'lv-warn' : '';
          return `<div class="${cls}">${ui.esc(l)}</div>`;
        }).join('') || '<div class="muted">没有匹配的日志</div>';
        box.scrollTop = box.scrollHeight;
        content.querySelector('#log-sub').textContent = `${d.path || ''} · ${fmt.fmtBytes(d.size || 0)} · ${lines.length} 行`;
        content.querySelector('#log-download').style.display = logKind === 'syslog' ? '' : 'none';
      } catch (e) {
        if (!silent) ui.toast(e.message || '读取日志失败', 'bad');
      }
    };
    content.querySelectorAll('#log-kind [data-k]').forEach((b) => b.addEventListener('click', () => {
      logKind = b.dataset.k;
      content.querySelectorAll('#log-kind .chart-tab').forEach((x) => x.classList.toggle('active', x === b));
      load();
    }));
    content.querySelector('#log-filter').addEventListener('keydown', (e) => { if (e.key === 'Enter') { logFilter = e.target.value.trim(); load(); } });
    content.querySelector('#log-refresh').addEventListener('click', () => load());
    content.querySelector('#log-auto').addEventListener('change', (e) => {
      logAuto = e.target.checked;
      clearInterval(logTimer);
      logTimer = logAuto ? setInterval(() => { if (!document.hidden) load(true); }, 5000) : null;
    });
    await load();
    if (logAuto) logTimer = setInterval(() => { if (!document.hidden) load(true); }, 5000);
  }

  /* ---------------- notifications ---------------- */
  async function renderNotifications(my) {
    const d = await api.get('notifications');
    if (my !== seq) return;
    const render = (data) => {
      content.innerHTML = `<div class="card">
        <div class="card-head"><div><div class="card-title">${ui.icon('bell')}通知</div><div class="card-sub">${data.count} 条未读${data.alert_count ? ` · ${data.alert_count} 条告警` : ''}</div></div>
          <div class="card-actions">${data.unread.length ? '<button class="btn sm" id="read-all">全部标记已读</button>' : ''}</div></div>
        <div class="alert-list">${(data.unread || []).map((n) => `
          <div class="alert-item ${n.importance === 'alert' ? 'critical' : n.importance === 'warning' ? 'warning' : 'info'}">
            ${ui.icon(n.importance === 'alert' ? 'alert' : n.importance === 'warning' ? 'alert-circle' : 'info')}
            <div style="flex:1;min-width:0"><b>${ui.esc(n.subject || n.event)}</b><p>${ui.esc(n.description || '')}</p>
              <div class="row-flex mt-8"><small class="muted">${fmt.relTime(n.timestamp)}</small><button class="btn sm ghost" data-read="${ui.esc(n.file)}">标记已读</button></div></div>
          </div>`).join('') || ui.emptyState('没有未读通知', '一切正常', 'bell')}</div>
        <div class="section-title">历史</div>
        <div class="list-clean">${(data.archive || []).slice(0, 30).map((n) => `<div class="list-row"><span class="dot ${n.importance === 'alert' ? 'bad' : n.importance === 'warning' ? 'warn' : ''}"></span><div class="grow"><b>${ui.esc(n.subject || n.event)}</b><small>${ui.esc(n.description || '')} · ${fmt.relTime(n.timestamp)}</small></div></div>`).join('') || '<div class="muted small">暂无历史通知</div>'}</div>
      </div>`;
      content.querySelectorAll('[data-read]').forEach((b) => b.addEventListener('click', async () => {
        try { await api.post('notifications.read', { file: b.dataset.read }); const fresh = await api.get('notifications'); ctx.updateBell(fresh.count); render(fresh); ctx.refreshBell(); } catch (e) { ui.toast(e.message || '操作失败', 'bad'); }
      }));
      content.querySelector('#read-all')?.addEventListener('click', async () => {
        for (const n of data.unread) { try { await api.post('notifications.read', { file: n.file }); } catch { /* ignore */ } }
        const fresh = await api.get('notifications'); ctx.updateBell(fresh.count); render(fresh); ctx.refreshBell();
      });
    };
    render(d);
  }

  /* ---------------- tasks ---------------- */
  async function renderTasks(my) {
    const d = await api.get('tasks');
    if (my !== seq) return;
    content.innerHTML = `<div class="card">
      <div class="card-head"><div><div class="card-title">${ui.icon('clock')}计划任务</div><div class="card-sub">系统 crontab 与 user.scripts</div></div><div class="card-actions"><a class="btn sm ghost" href="/Settings/Scheduler">Unraid 任务设置 ${ui.icon('external')}</a></div></div>
      <div class="table-wrap"><table class="tbl"><thead><tr><th>计划</th><th>命令</th></tr></thead><tbody>
        ${(d.cron || []).map((c) => `<tr><td class="mono">${ui.esc(c.schedule)}</td><td class="mono small ellipsis" style="max-width:640px" title="${ui.esc(c.command)}">${ui.esc(c.command)}</td></tr>`).join('') || `<tr><td colspan="2">${ui.emptyState('没有计划任务', '', 'clock')}</td></tr>`}
      </tbody></table></div>
      <div class="section-title">User Scripts</div>
      <div class="table-wrap"><table class="tbl"><thead><tr><th>名称</th><th>描述</th><th>计划</th></tr></thead><tbody>
        ${(d.user_scripts || []).map((s) => `<tr><td><b>${ui.esc(s.name)}</b></td><td class="muted">${ui.esc(s.description || '—')}</td><td class="mono small">${ui.esc(s.schedule || '手动')}</td></tr>`).join('') || '<tr><td colspan="3" class="muted">没有 user scripts</td></tr>'}
      </tbody></table></div>
    </div>`;
  }

  /* ---------------- power ---------------- */
  async function renderPower(my) {
    if (my !== seq) return;
    content.innerHTML = `
      <div class="grid g12">
        <div class="card col-6">
          <div class="card-head"><div><div class="card-title">${ui.icon('restart')}重启 NAS</div><div class="card-sub">安全重启 Unraid，阵列会先停止</div></div></div>
          <p class="small muted" style="line-height:1.8">重启会中断所有共享、Docker 容器和远程访问。需要输入 <span class="code-inline">REBOOT</span> 确认。</p>
          <button class="btn danger mt-16" id="btn-reboot">${ui.icon('restart')}重启系统</button>
        </div>
        <div class="card col-6">
          <div class="card-head"><div><div class="card-title">${ui.icon('power')}关闭 NAS</div><div class="card-sub">优雅关机</div></div></div>
          <p class="small muted" style="line-height:1.8">关机后需要手动按电源键开机。需要输入 <span class="code-inline">SHUTDOWN</span> 确认。</p>
          <button class="btn danger mt-16" id="btn-shutdown">${ui.icon('power')}关闭系统</button>
        </div>
        <div class="card col-12">
          <div class="card-head"><div><div class="card-title">${ui.icon('info')}说明</div></div></div>
          <p class="small muted" style="line-height:1.8">控制台会在发送命令前检查阵列是否正在校验/重建；若正在进行，会拒绝电源操作。命令执行后页面会断开，属于正常现象。</p>
        </div>
      </div>`;
    const doPower = async (mode) => {
      const ok = await ctx.confirm({
        title: mode === 'reboot' ? '确认重启 NAS' : '确认关闭 NAS',
        message: mode === 'reboot' ? 'NAS 将在几秒后重启，所有服务会短暂中断。' : 'NAS 将在几秒后关机，之后需要手动开机。',
        confirmText: mode === 'reboot' ? '重启' : '关机', danger: true,
        requireText: mode === 'reboot' ? 'REBOOT' : 'SHUTDOWN',
      });
      if (!ok) return;
      try {
        await api.post(`power.${mode}`, { confirm: mode === 'reboot' ? 'REBOOT' : 'SHUTDOWN' });
        ui.toast('命令已发送，NAS 正在' + (mode === 'reboot' ? '重启' : '关机') + '…', 'warn', { ttl: 10000 });
        content.querySelector('#btn-reboot').disabled = true;
        content.querySelector('#btn-shutdown').disabled = true;
      } catch (e) { ui.toast(e.message || '操作失败', 'bad'); }
    };
    content.querySelector('#btn-reboot').addEventListener('click', () => doPower('reboot'));
    content.querySelector('#btn-shutdown').addEventListener('click', () => doPower('shutdown'));
  }

  root.querySelector('#sys-tabs').addEventListener('click', (e) => {
    const b = e.target.closest('[data-tab]');
    if (b) switchTab(b.dataset.tab);
  });

  await switchTab(tab);

  return {
    destroy() { clearTimers(); },
    async refresh() { content.dataset.loaded = '0'; await switchTab(tab); },
  };
}
