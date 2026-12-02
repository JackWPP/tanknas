// Docker applications: list, stats, start/stop, logs, details, images.
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

export async function mount(root, ctx) {
  let data = null;
  let filter = 'all';
  let query = '';
  let timer = null;
  let busy = false;

  root.innerHTML = `
    <div class="page-bar">
      <div class="row-flex" id="app-summary"><div class="skeleton" style="height:34px;width:260px"></div></div>
      <div class="spacer"></div>
      <input class="input sm" id="app-search" placeholder="搜索容器" style="width:190px">
      <div class="chart-tabs" id="app-filter">
        <button class="chart-tab active" data-f="all">全部</button>
        <button class="chart-tab" data-f="running">运行中</button>
        <button class="chart-tab" data-f="stopped">已停止</button>
      </div>
      <button class="btn sm" id="app-refresh">${ui.icon('refresh')}刷新</button>
    </div>
    <div class="card" id="containers-card"><div class="skeleton" style="height:260px"></div></div>
    <div class="card mt-16" id="images-card"><div class="skeleton" style="height:140px"></div></div>`;

  const el = (id) => root.querySelector(`#${id}`);

  function renderSummary() {
    const d = data;
    el('app-summary').innerHTML = `
      <span class="pill ${d.running ? 'ok' : 'muted'}"><span class="dot ${d.running ? 'ok' : ''}"></span>${d.running} 个运行中</span>
      <span class="pill muted">${d.total} 个容器</span>
      <span class="pill muted">${(d.images || []).length} 个镜像</span>
      <a class="btn sm ghost" href="/Docker">Unraid Docker ${ui.icon('external')}</a>`;
  }

  function renderContainers() {
    if (!data.available) {
      el('containers-card').innerHTML = `<div class="card-body">${ui.emptyState('Docker 服务未运行', '阵列启动后 Docker 才会可用', 'apps')}</div>`;
      return;
    }
    const q = query.toLowerCase();
    const list = (data.containers || []).filter((c) => {
      if (filter === 'running' && !c.running) return false;
      if (filter === 'stopped' && c.running) return false;
      if (q && !(`${c.name} ${c.image}`.toLowerCase().includes(q))) return false;
      return true;
    });
    el('containers-card').innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('apps')}容器</div><div class="card-sub">${data.running}/${data.total} 运行中 · 每 8 秒更新状态与资源占用</div></div></div>
      ${list.length ? `<div class="table-wrap"><table class="tbl">
        <thead><tr><th>容器</th><th>状态</th><th>镜像</th><th>端口</th><th class="num">CPU</th><th class="num">内存</th><th>自启</th><th class="num">操作</th></tr></thead>
        <tbody>${list.map((c) => `
          <tr data-name="${ui.esc(c.name)}">
            <td><div class="name-cell"><span class="dot ${c.running ? 'ok' : c.health === 'unhealthy' ? 'bad' : ''}" style="width:8px;height:8px"></span>
              <div class="txt"><b>${ui.esc(c.name)}</b><small class="mono">${ui.esc(c.short_id)}</small></div></div></td>
            <td><span class="pill ${c.running ? 'ok' : c.paused ? 'warn' : 'muted'}">${ui.esc(c.status)}</span>${c.health === 'unhealthy' ? '<span class="pill bad" style="margin-left:4px">不健康</span>' : ''}</td>
            <td class="mono muted small ellipsis" style="max-width:220px" title="${ui.esc(c.image)}">${ui.esc(c.image)}</td>
            <td class="mono small muted ellipsis" style="max-width:190px" title="${ui.esc(c.ports_text)}">${ui.esc(c.ports_text || '—')}</td>
            <td class="num" data-stat="cpu">${c.stats?.cpu || (c.running ? '…' : '—')}</td>
            <td class="num" data-stat="mem">${c.stats?.mem_pct ? `${c.stats.mem_pct}` : (c.running ? '…' : '—')}</td>
            <td>${c.restart_policy && c.restart_policy !== 'no' ? `<span class="pill muted">${ui.esc(c.restart_policy)}</span>` : '<span class="muted small">—</span>'}</td>
            <td class="actions-cell">
              ${c.running ? `<button class="icon-btn" data-op="stop" title="停止">${ui.icon('stop')}</button><button class="icon-btn" data-op="restart" title="重启">${ui.icon('restart')}</button>` : `<button class="icon-btn" data-op="start" title="启动">${ui.icon('play')}</button>`}
              <button class="icon-btn" data-op="logs" title="日志">${ui.icon('terminal')}</button>
              <button class="icon-btn" data-op="detail" title="详情">${ui.icon('info')}</button>
            </td>
          </tr>`).join('')}</tbody></table></div>` : `<div class="card-body">${ui.emptyState('没有匹配的容器', '换个筛选条件试试', 'apps')}</div>`}`;
    el('containers-card').querySelectorAll('[data-op]').forEach((b) => b.addEventListener('click', () => {
      const c = list.find((x) => x.name === b.closest('tr').dataset.name);
      if (!c) return;
      const op = b.dataset.op;
      if (op === 'logs') openLogs(c);
      else if (op === 'detail') openDetail(c);
      else operate(c, op);
    }));
  }

  function updateStats(stats) {
    if (!data) return;
    for (const c of data.containers || []) {
      const s = stats[c.id] || stats[c.name];
      if (!s) continue;
      c.stats = s;
      const row = el('containers-card').querySelector(`tr[data-name="${CSS.escape(c.name)}"]`);
      if (!row) continue;
      const cpu = row.querySelector('[data-stat="cpu"]');
      const mem = row.querySelector('[data-stat="mem"]');
      if (cpu) cpu.textContent = s.cpu || '—';
      if (mem) mem.textContent = s.mem_pct ? s.mem_pct : (s.mem || '—');
    }
  }

  async function operate(c, op) {
    if (op !== 'start') {
      const ok = await ctx.confirm({
        title: op === 'stop' ? '停止容器' : '重启容器',
        message: `确定要${op === 'stop' ? '停止' : '重启'} <b>${ui.esc(c.name)}</b> 吗？${op === 'stop' ? '依赖它的服务会中断。' : ''}`,
        confirmText: op === 'stop' ? '停止' : '重启', danger: op === 'stop',
      });
      if (!ok) return;
    }
    try {
      await api.post(`docker.${op}`, { id: c.name }, 120000);
      ui.toast(`${c.name} ${op === 'start' ? '已启动' : op === 'stop' ? '已停止' : '已重启'}`, 'ok');
      await load(true);
    } catch (e) { ui.toast(e.message || '操作失败', 'bad'); }
  }

  async function openLogs(c) {
    const m = ui.openModal({
      title: `日志 · ${c.name}`, subtitle: '最近 200 行', size: 'wide',
      body: `<div class="row-flex mb-8"><label class="check"><input type="checkbox" id="log-follow"> 自动刷新（2 秒）</label><button class="btn sm" id="log-refresh">${ui.icon('refresh')}刷新</button><span class="muted small" id="log-time" style="margin-left:auto"></span></div><pre class="logbox" id="logbox">加载中…</pre>`,
      footer: `<button class="btn" data-close>关闭</button>`,
    });
    m.el.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', m.close));
    let t = null;
    const load = async () => {
      try {
        const box = m.el.querySelector('#logbox');
        if (!box || !document.body.contains(box)) { clearInterval(t); return; }
        const d = await api.get('docker.logs', { id: c.name, lines: 200 });
        box.textContent = (d.lines || []).join('\n') || '(没有日志)';
        box.scrollTop = box.scrollHeight;
        m.el.querySelector('#log-time').textContent = fmt.fmtTime(Date.now());
      } catch (e) {
        const box = m.el.querySelector('#logbox');
        if (box) box.textContent = e.message || '读取失败';
      }
    };
    const follow = () => {
      if (m.el.querySelector('#log-follow')?.checked) {
        clearInterval(t);
        t = setInterval(load, 2000);
      } else clearInterval(t);
    };
    m.el.querySelector('#log-follow').addEventListener('change', follow);
    m.el.querySelector('#log-refresh').addEventListener('click', load);
    m.wrap.addEventListener('click', (e) => { if (e.target === m.wrap) clearInterval(t); });
    await load();
  }

  async function openDetail(c) {
    const m = ui.openDrawer({ title: c.name, subtitle: c.image, body: `<div class="skeleton" style="height:220px"></div>` });
    try {
      const d = await api.get('docker.inspect', { id: c.name });
      const env = (d.Config?.Env || []);
      const mounts = d.Mounts || [];
      const ports = c.ports || [];
      const labels = d.Config?.Labels || {};
      m.body.innerHTML = `
        <div class="row-flex mb-12"><span class="pill ${c.running ? 'ok' : 'muted'}">${ui.esc(c.status)}</span><span class="pill muted">${ui.esc(c.restart_policy || 'no')} 重启策略</span>${c.health ? `<span class="pill ${c.health === 'healthy' ? 'ok' : 'warn'}">${ui.esc(c.health)}</span>` : ''}</div>
        <dl class="kv">
          <dt>镜像</dt><dd class="mono">${ui.esc(d.Config?.Image || c.image)}</dd>
          <dt>容器 ID</dt><dd class="mono">${ui.esc(d.Id || '')}</dd>
          <dt>创建时间</dt><dd>${fmt.fmtDateTime(d.Created)}</dd>
          <dt>启动时间</dt><dd>${d.State?.StartedAt ? fmt.fmtDateTime(d.State.StartedAt) : '—'}</dd>
          <dt>命令</dt><dd class="mono">${ui.esc([...(d.Config?.Entrypoint || []), ...(d.Config?.Cmd || [])].join(' ') || '—')}</dd>
          <dt>网络</dt><dd class="mono">${ui.esc(Object.keys(d.NetworkSettings?.Networks || {}).join(', ') || d.HostConfig?.NetworkMode || '—')}</dd>
        </dl>
        <div class="section-title">端口映射</div>
        ${ports.length ? `<div class="table-wrap"><table class="tbl"><thead><tr><th>容器端口</th><th>主机</th></tr></thead><tbody>${ports.map((p) => `<tr><td class="mono">${ui.esc(p.container)}</td><td class="mono">${ui.esc((p.host_ip || '') + (p.host_port ? `:${p.host_port}` : ''))}</td></tr>`).join('')}</tbody></table></div>` : '<div class="muted small">无端口映射</div>'}
        <div class="section-title">挂载</div>
        ${mounts.length ? `<div class="table-wrap"><table class="tbl"><thead><tr><th>主机路径</th><th>容器路径</th><th>模式</th></tr></thead><tbody>${mounts.map((x) => `<tr><td class="mono small ellipsis" style="max-width:180px" title="${ui.esc(x.source)}">${ui.esc(x.source)}</td><td class="mono small ellipsis" style="max-width:160px" title="${ui.esc(x.dest)}">${ui.esc(x.dest)}</td><td>${x.rw ? '读写' : '只读'}</td></tr>`).join('')}</tbody></table></div>` : '<div class="muted small">无挂载</div>'}
        <div class="section-title">环境变量 <span class="muted small">(${env.length})</span></div>
        <details><summary class="muted small" style="cursor:pointer">显示环境变量（可能包含密钥）</summary>
          <pre class="logbox mt-8" style="max-height:220px">${env.map((x) => ui.esc(x)).join('\n') || '(无)'}</pre>
        </details>
        ${Object.keys(labels).length ? `<div class="section-title">标签</div><pre class="logbox" style="max-height:160px">${Object.entries(labels).map(([k, v]) => `${ui.esc(k)}=${ui.esc(v)}`).join('\n')}</pre>` : ''}`;
    } catch (e) {
      m.body.innerHTML = ui.emptyState('无法读取详情', e.message || '', 'alert-circle');
    }
  }

  function renderImages() {
    const imgs = data.images || [];
    el('images-card').innerHTML = `
      <details ${imgs.length ? '' : 'open'}>
        <summary style="cursor:pointer;list-style:none;display:flex;align-items:center;gap:8px;font-weight:650;font-size:14px">${ui.icon('database')}镜像 <span class="pill muted">${imgs.length}</span><span class="muted small" style="margin-left:auto">共 ${imgs.length} 个</span></summary>
        <div class="table-wrap mt-12"><table class="tbl"><thead><tr><th>仓库</th><th>标签</th><th>ID</th><th class="num">大小</th><th>创建</th></tr></thead>
        <tbody>${imgs.map((i) => `<tr><td class="mono">${ui.esc(i.repository)}</td><td><span class="pill muted">${ui.esc(i.tag)}</span></td><td class="mono small">${ui.esc(i.id)}</td><td class="num">${ui.esc(i.size)}</td><td class="muted small">${ui.esc(i.created)}</td></tr>`).join('') || `<tr><td colspan="5">${ui.emptyState('没有镜像', '', 'database')}</td></tr>`}</tbody></table></div>
      </details>`;
  }

  async function load(silent = false) {
    if (busy) return;
    busy = true;
    try {
      data = await api.get('docker.list', { stats: 1 }, 60000);
      renderSummary();
      renderContainers();
      renderImages();
    } catch (e) {
      if (e?.name !== 'AuthError') {
        el('containers-card').innerHTML = `<div class="card-body">${ui.emptyState('无法读取 Docker', e.message || '', 'alert-circle')}</div>`;
        if (!silent) ui.toast(e.message || '加载失败', 'bad');
      }
    } finally {
      busy = false;
    }
  }

  el('app-filter').addEventListener('click', (e) => {
    const b = e.target.closest('[data-f]');
    if (!b) return;
    filter = b.dataset.f;
    root.querySelectorAll('#app-filter .chart-tab').forEach((x) => x.classList.toggle('active', x === b));
    renderContainers();
  });
  el('app-search').addEventListener('input', ui.debounce((e) => { query = e.target.value.trim(); renderContainers(); }, 150));
  el('app-refresh').addEventListener('click', () => load());

  await load();
  timer = setInterval(async () => {
    if (document.hidden || !data?.available) return;
    try { updateStats((await api.get('docker.stats')).stats); } catch { /* ignore */ }
  }, 5000);
  const t2 = setInterval(() => { if (!document.hidden) load(true); }, 30000);

  return {
    destroy() { clearInterval(timer); clearInterval(t2); },
    refresh: () => load(),
  };
}
