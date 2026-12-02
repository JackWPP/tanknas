// 网盘备份管理：状态 / 自动备份开关 / 手动运行 / 配置 / 远端浏览 / 日志。
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

export async function mount(root, ctx) {
  let data = null;
  let remote = null;
  let remotePath = '';
  let log = null;
  let logLines = 200;
  let pollTimer = null;
  let configDirty = false;

  root.innerHTML = `
    <div class="grid g12">
      <div class="card col-12" id="cloud-status"><div class="boot-loading"><span class="spinner"></span><p>正在加载…</p></div></div>
      <div class="card col-6" id="cloud-config"></div>
      <div class="card col-6" id="cloud-remote"></div>
      <div class="card col-12" id="cloud-log"></div>
    </div>`;
  const elStatus = root.querySelector('#cloud-status');
  const elConfig = root.querySelector('#cloud-config');
  const elRemote = root.querySelector('#cloud-remote');
  const elLog = root.querySelector('#cloud-log');

  /* -------------------- status -------------------- */
  function renderStatus() {
    const c = data.conf;
    const st = data.status || {};
    const running = data.running;
    const enabled = !!c.enabled;
    const ok = st.ok === true;
    const hasRun = !!st.ts;
    const resultPill = running
      ? `<span class="pill warn">${ui.icon('sync')}备份中</span>`
      : !hasRun ? `<span class="pill muted">尚未运行</span>`
      : ok ? `<span class="pill ok">${ui.icon('check')}成功</span>`
      : `<span class="pill bad">${ui.icon('alert-circle')}失败</span>`;
    elStatus.innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('upload')}网盘备份</div>
        <div class="card-sub">rclone → OpenList WebDAV → 百度 / 夸克 · 只增不删</div></div>
        <div class="card-actions row-flex gap-8">
          ${resultPill}
          <span class="pill ${enabled ? 'ok' : 'muted'}">${enabled ? '自动备份已启用' : '自动备份已停用'}</span>
        </div>
      </div>
      <div class="split-3 mb-16">
        <div class="mini-tile"><small>目标远端</small><b class="mono" style="font-size:13px">${ui.esc(c.remote || '—')}</b></div>
        <div class="mini-tile"><small>上次运行</small><b>${st.ts ? fmt.relTime(st.ts) : '—'}</b></div>
        <div class="mini-tile"><small>备份源</small><b>${(c.sources || []).length} 个目录</b></div>
      </div>
      <dl class="kv">
        <dt>最近结果</dt><dd>${ui.esc(st.message || '—')}${st.current ? ` · ${ui.esc(st.current)}` : ''}</dd>
        <dt>定时计划</dt><dd class="mono">每日 04:20（${enabled ? '生效' : '已停用，仅可手动'}）</dd>
        <dt>组件</dt><dd>
          <span class="pill ${data.rclone ? 'ok' : 'bad'} sm">rclone ${data.rclone ? '就绪' : '缺失'}</span>
          <span class="pill ${data.openlist ? 'ok' : 'bad'} sm">OpenList ${data.openlist ? '在线' : '离线'}</span>
          <span class="pill ${data.script ? 'ok' : 'bad'} sm">脚本 ${data.script ? '就绪' : '缺失'}</span>
        </dd>
      </dl>
      <div class="row-flex mt-16 wrap gap-8">
        <button class="btn primary" id="cloud-run" ${running ? 'disabled' : ''}>${ui.icon('play')}${running ? '备份进行中…' : '立即备份'}</button>
        <label class="check" style="cursor:pointer"><span class="switch"><input type="checkbox" id="cloud-enabled" ${enabled ? 'checked' : ''}><i></i></span><span>每日自动备份</span></label>
        <a class="btn ghost" href="http://192.168.31.99:5244" target="_blank">${ui.icon('external')}OpenList 后台</a>
      </div>
      ${running ? `<p class="muted small mt-12">${ui.icon('info')} 备份在 NAS 后台运行，关闭页面不影响；进度见下方日志。</p>` : ''}`;

    elStatus.querySelector('#cloud-run')?.addEventListener('click', async () => {
      try {
        const d = await api.post('cloud.run');
        ctx.trackJob(d.job);
        ui.toast('已开始备份', 'ok');
        await reloadStatus();
      } catch (e) { ui.toast(e.message || '启动失败', 'bad'); }
    });
    elStatus.querySelector('#cloud-enabled')?.addEventListener('change', async (e) => {
      try {
        await api.post('cloud.config.save', { enabled: e.target.checked ? 1 : 0 });
        ui.toast(e.target.checked ? '已启用每日自动备份' : '已停用自动备份', 'ok');
        await reloadStatus();
      } catch (err) { ui.toast(err.message || '保存失败', 'bad'); e.target.checked = !e.target.checked; }
    });
  }

  /* -------------------- config -------------------- */
  function renderConfig() {
    const c = data.conf;
    elConfig.innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('settings')}备份配置</div>
      <div class="card-sub">保存后写入 cloud-backup.conf，下次运行生效</div></div></div>
      <div class="field"><label>目标远端</label>
        <input class="input mono" id="cf-remote" value="${ui.esc(c.remote || '')}" placeholder="openlist:baidu/照片备份">
        <span class="hint">格式 remote:路径，需先在 OpenList 后台绑定网盘存储</span>
      </div>
      <div class="field"><label>备份源目录（每行一个绝对路径）</label>
        <textarea class="input mono" id="cf-sources" rows="5" style="resize:vertical">${ui.esc((c.sources || []).join('\n'))}</textarea>
      </div>
      <div class="field"><label>包含扩展名（空格分隔，只传这些类型）</label>
        <input class="input mono" id="cf-include" value="${ui.esc(c.include || '')}">
        <span class="hint">默认只传照片；加 mp4 mov mkv 等可备份视频（体量会大很多）</span>
      </div>
      <div class="row-flex gap-8">
        <div class="field grow"><label>并发传输</label><input class="input" id="cf-transfers" type="number" min="1" max="16" value="${c.transfers || 4}"></div>
        <div class="field grow"><label>并发检查</label><input class="input" id="cf-checkers" type="number" min="1" max="32" value="${c.checkers || 8}"></div>
        <div class="field grow"><label>限速</label><input class="input mono" id="cf-bwlimit" value="${ui.esc(c.bwlimit || '')}" placeholder="留空不限，如 8M"></div>
      </div>
      <button class="btn primary" id="cf-save">${ui.icon('save')}保存配置</button>`;

    elConfig.querySelectorAll('input,textarea').forEach((i) => i.addEventListener('input', () => { configDirty = true; }));
    elConfig.querySelector('#cf-save').addEventListener('click', async () => {
      const sources = elConfig.querySelector('#cf-sources').value.split('\n').map((s) => s.trim()).filter(Boolean);
      try {
        await api.post('cloud.config.save', {
          remote: elConfig.querySelector('#cf-remote').value.trim(),
          sources: JSON.stringify(sources),
          include: elConfig.querySelector('#cf-include').value.trim(),
          transfers: Number(elConfig.querySelector('#cf-transfers').value) || 4,
          checkers: Number(elConfig.querySelector('#cf-checkers').value) || 8,
          bwlimit: elConfig.querySelector('#cf-bwlimit').value.trim(),
        });
        configDirty = false;
        ui.toast('配置已保存', 'ok');
        data = await api.get('cloud.status');
        renderStatus(); renderConfig();
      } catch (e) { ui.toast(e.message || '保存失败', 'bad'); }
    });
  }

  /* -------------------- remote browser -------------------- */
  function renderRemoteShell() {
    elRemote.innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('database')}远端目录</div>
      <div class="card-sub" id="rm-path">—</div></div>
      <div class="card-actions"><button class="btn sm" id="rm-refresh">${ui.icon('refresh')}刷新</button></div></div>
      <div id="rm-list"><div class="muted small" style="padding:8px">点击「刷新」查看远端目录，确认网盘已绑定。</div></div>`;
    elRemote.querySelector('#rm-refresh').addEventListener('click', () => loadRemote(remotePath));
  }

  async function loadRemote(path) {
    const list = elRemote.querySelector('#rm-list');
    list.innerHTML = `<div class="boot-loading"><span class="spinner"></span></div>`;
    try {
      remote = await api.get('cloud.remote', path ? { path } : {});
      remotePath = remote.target;
      elRemote.querySelector('#rm-path').textContent = remote.target;
      renderRemote();
    } catch (e) {
      list.innerHTML = ui.emptyState('无法读取远端', e.message || '', 'alert-circle');
    }
  }

  function renderRemote() {
    const list = elRemote.querySelector('#rm-list');
    if (!remote) return;
    if (!remote.ok) {
      list.innerHTML = ui.emptyState('远端不可达', remote.error || 'OpenList 里可能还没绑定网盘存储', 'alert-circle');
      return;
    }
    const conf = data.conf;
    const root = (conf.remote || '').split('/')[0];
    const canUp = remotePath && remotePath !== conf.remote && remotePath !== root;
    const rows = (remote.dirs || []).map((d) => `
      <a class="list-row" data-dir="${ui.esc(d)}" style="cursor:pointer">
        <span class="file-icon dir">${ui.icon('folder')}</span>
        <div class="grow"><b>${ui.esc(d)}</b></div>${ui.icon('chevron-right')}
      </a>`).join('');
    list.innerHTML = `
      ${canUp ? `<button class="btn sm ghost mb-8" id="rm-up">${ui.icon('arrow-left')}上一级</button>` : ''}
      <div class="list-clean">${rows || '<div class="muted small" style="padding:8px">（空目录）</div>'}</div>`;
    list.querySelector('#rm-up')?.addEventListener('click', () => {
      const parent = remotePath.replace(/\/[^/]+$/, '');
      loadRemote(parent === root ? conf.remote : parent);
    });
    list.querySelectorAll('[data-dir]').forEach((a) => a.addEventListener('click', () => {
      loadRemote(remotePath.replace(/\/$/, '') + '/' + a.dataset.dir);
    }));
  }

  /* -------------------- log -------------------- */
  function renderLogShell() {
    elLog.innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('file-text')}备份日志</div>
      <div class="card-sub">/var/log/tanknas/cloud-backup.log</div></div>
      <div class="card-actions row-flex gap-8">
        <select class="select sm" id="log-lines">${[100, 200, 500, 1000].map((n) => `<option value="${n}" ${n === logLines ? 'selected' : ''}>${n} 行</option>`).join('')}</select>
        <button class="btn sm" id="log-refresh">${ui.icon('refresh')}刷新</button>
      </div></div>
      <pre class="logbox" id="log-body" style="max-height:420px">加载中…</pre>`;
    elLog.querySelector('#log-refresh').addEventListener('click', loadLog);
    elLog.querySelector('#log-lines').addEventListener('change', (e) => { logLines = Number(e.target.value); loadLog(); });
  }

  async function loadLog() {
    const body = elLog.querySelector('#log-body');
    try {
      log = await api.get('cloud.log', { lines: logLines });
      body.textContent = (log.lines || []).join('\n') || '（暂无日志）';
      body.scrollTop = body.scrollHeight;
    } catch (e) { body.textContent = '读取日志失败: ' + (e.message || ''); }
  }

  /* -------------------- polling -------------------- */
  async function reloadStatus() {
    data = await api.get('cloud.status');
    renderStatus();
    pollRunning();
  }

  function pollRunning() {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
    if (!data.running) return;
    pollTimer = setInterval(async () => {
      try {
        const j = await api.get('jobs.status', { id: data.running.id });
        const st = j.job?.status;
        if (st === 'done' || st === 'error' || st === 'cancelled') {
          clearInterval(pollTimer); pollTimer = null;
          ui.toast(st === 'done' ? '备份完成' : '备份结束: ' + (j.job?.message || st), st === 'done' ? 'ok' : 'bad');
          await reloadStatus();
          loadLog();
        }
      } catch { /* ignore */ }
    }, 4000);
  }

  async function load() {
    data = await api.get('cloud.status');
    renderStatus();
    renderConfig();
    renderRemoteShell();
    renderLogShell();
    loadLog();
    pollRunning();
  }

  await load();
  return {
    destroy() { if (pollTimer) clearInterval(pollTimer); },
    async refresh() {
      data = await api.get('cloud.status');
      renderStatus();
      if (!configDirty) renderConfig();
      loadLog();
      pollRunning();
    },
  };
}