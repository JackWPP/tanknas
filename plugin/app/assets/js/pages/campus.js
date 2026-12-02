// 校园网（深澜 Srun）认证管理：状态 / 登录注销 / 守护开关 / 号池 / 配置 / 日志。
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

export async function mount(root, ctx) {
  let data = null;
  let log = null;
  let logLines = 200;
  let accountsDraft = null;

  root.innerHTML = `
    <div class="grid g12">
      <div class="card col-12" id="cp-status"><div class="boot-loading"><span class="spinner"></span><p>正在查询认证状态…</p></div></div>
      <div class="card col-6" id="cp-accounts"></div>
      <div class="card col-6" id="cp-config"></div>
      <div class="card col-12" id="cp-log"></div>
    </div>`;
  const elStatus = root.querySelector('#cp-status');
  const elAccounts = root.querySelector('#cp-accounts');
  const elConfig = root.querySelector('#cp-config');
  const elLog = root.querySelector('#cp-log');

  function renderStatus() {
    const u = data.usage || {};
    const d = data.daemon || {};
    const c = data.config || {};
    const online = !!u.online;
    elStatus.innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('network')}校园网认证</div>
        <div class="card-sub">北化 tree.buct.edu.cn · 深澜 Srun · 断网自动重连</div></div>
        <div class="card-actions row-flex gap-8">
          <span class="pill ${online ? 'ok' : 'bad'}">${online ? '已认证在线' : '未认证'}</span>
          <span class="pill ${d.running ? 'ok' : 'muted'}">${d.running ? '守护运行中' : '守护已停止'}</span>
        </div>
      </div>
      <div class="split-3 mb-16">
        <div class="mini-tile"><small>在线账号</small><b>${ui.esc(u.username || '—')}</b></div>
        <div class="mini-tile"><small>在线 IP</small><b class="mono" style="font-size:13px">${ui.esc(u.ip || '—')}</b></div>
        <div class="mini-tile"><small>在线设备</small><b>${ui.esc(u.devices || '0')} 台</b></div>
      </div>
      <dl class="kv">
        <dt>剩余流量</dt><dd>${fmt.fmtBytes(u.remain_bytes || 0)}</dd>
        <dt>已用流量</dt><dd>${fmt.fmtBytes(u.used_bytes || 0)}</dd>
        <dt>余额</dt><dd>${(u.balance ?? 0).toFixed ? u.balance.toFixed(2) : ui.esc(String(u.balance ?? 0))}</dd>
        <dt>套餐</dt><dd>${ui.esc(u.products || '—')} / ${ui.esc(u.billing || '—')}</dd>
        <dt>连通性</dt><dd>
          <span class="pill ${u.internet ? 'ok' : 'bad'} sm">外网 ${u.internet ? '通' : '断'}</span>
          <span class="pill ${u.portal ? 'ok' : 'bad'} sm">门户 ${u.portal ? '可达' : '不可达'}</span>
          <span class="pill ${data.py ? 'ok' : 'bad'} sm">python ${data.py ? '就绪' : '缺失'}</span>
        </dd>
        ${u.error ? `<dt>提示</dt><dd class="small">${ui.esc(u.error)}</dd>` : ''}
      </dl>
      <div class="row-flex mt-16 wrap gap-8">
        <button class="btn primary" id="cp-login">${ui.icon('play')}立即登录</button>
        <button class="btn" id="cp-logout">${ui.icon('stop')}注销</button>
        <label class="check" style="cursor:pointer"><span class="switch"><input type="checkbox" id="cp-enabled" ${c.enabled ? 'checked' : ''}><i></i></span><span>断网自动重连守护</span></label>
      </div>`;
    elStatus.querySelector('#cp-login').addEventListener('click', async (e) => {
      e.target.disabled = true;
      try { const r = await api.post('campus.login', {}, 90000); ui.toast(r.ok ? '登录成功' : '登录失败', r.ok ? 'ok' : 'bad'); await reload(); }
      catch (err) { ui.toast(err.message || '登录失败', 'bad'); }
      e.target.disabled = false;
    });
    elStatus.querySelector('#cp-logout').addEventListener('click', async () => {
      const ok = await ctx.confirm({ title: '注销校园网', message: '将注销当前在线会话，整个局域网可能随即断网（守护开启时会自动重连）。', confirmText: '注销', danger: true });
      if (!ok) return;
      try { const r = await api.post('campus.logout'); ui.toast(r.ok ? '已注销' : '注销失败', r.ok ? 'ok' : 'bad'); await reload(); }
      catch (err) { ui.toast(err.message || '注销失败', 'bad'); }
    });
    elStatus.querySelector('#cp-enabled').addEventListener('change', async (e) => {
      try { await api.post('campus.config.save', { enabled: e.target.checked ? 1 : 0 }); ui.toast(e.target.checked ? '守护已开启' : '守护已停止', 'ok'); await reload(); }
      catch (err) { ui.toast(err.message || '操作失败', 'bad'); e.target.checked = !e.target.checked; }
    });
  }

  function renderAccounts() {
    if (!accountsDraft) accountsDraft = (data.accounts || []).map((a) => ({ ...a, password: '' }));
    elAccounts.innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('users')}账号池</div>
      <div class="card-sub">断网时按顺序轮换；密码留空表示保留原值</div></div>
      <div class="card-actions"><button class="btn sm" id="ac-add">${ui.icon('plus')}添加</button></div></div>
      <div id="ac-list"></div>
      <button class="btn primary mt-12" id="ac-save">${ui.icon('save')}保存账号池</button>`;
    const list = elAccounts.querySelector('#ac-list');
    const draw = () => {
      list.innerHTML = accountsDraft.map((a, i) => `
        <div class="card flat mb-8" style="padding:10px">
          <div class="row-flex gap-8 wrap">
            <input class="input mono grow" data-f="username" data-i="${i}" value="${ui.esc(a.username)}" placeholder="学号">
            <input class="input grow" data-f="remark" data-i="${i}" value="${ui.esc(a.remark)}" placeholder="备注">
            <label class="check"><span class="switch"><input type="checkbox" data-f="enabled" data-i="${i}" ${a.enabled ? 'checked' : ''}><i></i></span></label>
            <button class="icon-btn" data-del="${i}" title="移除">${ui.icon('trash')}</button>
          </div>
          <input class="input mono mt-8" type="password" data-f="password" data-i="${i}" value="${ui.esc(a.password)}" placeholder="${a.pass_set ? '留空保留原密码' : '密码'}">
        </div>`).join('') || '<div class="muted small" style="padding:8px">暂无账号</div>';
      list.querySelectorAll('[data-f]').forEach((inp) => inp.addEventListener('input', () => {
        const i = Number(inp.dataset.i); const f = inp.dataset.f;
        accountsDraft[i][f] = f === 'enabled' ? inp.checked : inp.value;
      }));
      list.querySelectorAll('[data-del]').forEach((b) => b.addEventListener('click', () => {
        accountsDraft.splice(Number(b.dataset.del), 1); draw();
      }));
    };
    draw();
    elAccounts.querySelector('#ac-add').addEventListener('click', () => {
      accountsDraft.push({ username: '', remark: '', enabled: true, pass_set: false, password: '' }); draw();
    });
    elAccounts.querySelector('#ac-save').addEventListener('click', async () => {
      try {
        const r = await api.post('campus.accounts.save', { accounts: JSON.stringify(accountsDraft) });
        accountsDraft = (r.accounts || []).map((a) => ({ ...a, password: '' }));
        data.accounts = r.accounts;
        ui.toast('账号池已保存（守护下一轮热重载）', 'ok');
        renderAccounts();
      } catch (e) { ui.toast(e.message || '保存失败', 'bad'); }
    });
  }

  function renderConfig() {
    const c = data.config || {};
    elConfig.innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('settings')}守护配置</div>
      <div class="card-sub">保存后守护热重载，无需重启</div></div></div>
      <div class="field"><label>轮询间隔（秒）</label>
        <input class="input" id="cf-interval" type="number" min="5" max="300" value="${c.interval || 15}">
        <span class="hint">断网探测频率；认证在线时按此间隔复查</span></div>
      <div class="field"><label>连通性探测 URL</label>
        <input class="input mono" id="cf-checkurl" value="${ui.esc(c.check_url || '')}">
        <span class="hint">需返回 204 才算有网（默认 gstatic generate_204）</span></div>
      <button class="btn primary" id="cf-save">${ui.icon('save')}保存配置</button>`;
    elConfig.querySelector('#cf-save').addEventListener('click', async () => {
      try {
        await api.post('campus.config.save', {
          interval: Number(elConfig.querySelector('#cf-interval').value) || 15,
          check_url: elConfig.querySelector('#cf-checkurl').value.trim(),
        });
        ui.toast('配置已保存', 'ok');
        await reload();
      } catch (e) { ui.toast(e.message || '保存失败', 'bad'); }
    });
  }

  function renderLogShell() {
    elLog.innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('file-text')}守护日志</div>
      <div class="card-sub">/var/log/tanknas/campus/monitor.log</div></div>
      <div class="card-actions row-flex gap-8">
        <select class="select sm" id="lg-lines">${[100, 200, 500, 1000].map((n) => `<option value="${n}" ${n === logLines ? 'selected' : ''}>${n} 行</option>`).join('')}</select>
        <button class="btn sm" id="lg-refresh">${ui.icon('refresh')}刷新</button>
      </div></div>
      <pre class="logbox" id="lg-body" style="max-height:380px">加载中…</pre>`;
    elLog.querySelector('#lg-refresh').addEventListener('click', loadLog);
    elLog.querySelector('#lg-lines').addEventListener('change', (e) => { logLines = Number(e.target.value); loadLog(); });
  }
  async function loadLog() {
    const body = elLog.querySelector('#lg-body');
    try { log = await api.get('campus.log', { lines: logLines }); body.textContent = (log.lines || []).join('\n') || '（暂无日志）'; body.scrollTop = body.scrollHeight; }
    catch (e) { body.textContent = '读取日志失败: ' + (e.message || ''); }
  }

  async function reload() {
    data = await api.get('campus.status', {}, 60000);
    renderStatus(); renderConfig();
    if (!accountsDraft) renderAccounts();
  }
  async function load() {
    data = await api.get('campus.status', {}, 60000);
    renderStatus(); renderAccounts(); renderConfig(); renderLogShell(); loadLog();
  }
  await load();
  return { destroy() {}, async refresh() { await reload(); loadLog(); } };
}