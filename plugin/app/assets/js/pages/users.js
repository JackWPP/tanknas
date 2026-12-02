// Users + SMB share access matrix (read-only).
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

export async function mount(root, ctx) {
  let data = null;
  let query = '';

  root.innerHTML = `
    <div class="page-bar">
      <div class="row-flex" id="user-summary"><div class="skeleton" style="height:34px;width:260px"></div></div>
      <div class="spacer"></div>
      <input class="input sm" id="user-search" placeholder="搜索用户或共享" style="width:200px">
      <a class="btn sm" href="/Users">Unraid 用户管理 ${ui.icon('external')}</a>
    </div>
    <div class="alert-item info mb-16" style="background:var(--info-weak);border-color:transparent">${ui.icon('info')}
      <div><b>账户来自 Unraid</b><p>Unraid 6.12 的 WebGUI 仅 root 可登录，控制台也继承这一认证。下面的用户用于 SMB / 文件访问。</p></div>
    </div>
    <div class="card" id="users-card"><div class="skeleton" style="height:220px"></div></div>
    <div class="card mt-16" id="matrix-card"><div class="skeleton" style="height:220px"></div></div>`;

  const el = (id) => root.querySelector(`#${id}`);

  const SEC = { public: '公开', secure: '安全', private: '私有', '-': '未启用' };
  const MODE = { rw: ['读写', 'ok'], ro: ['只读', 'info'], none: ['无', 'muted'] };

  function renderSummary() {
    el('user-summary').innerHTML = `
      <span class="pill muted">${(data.users || []).length} 个用户</span>
      <span class="pill muted">${(data.shares || []).length} 个共享</span>
      <span class="pill ${data.shares?.some((s) => s.security === 'public') ? 'warn' : 'ok'}">${data.shares?.filter((s) => s.security === 'public').length || 0} 个公开共享</span>`;
  }

  function renderUsers() {
    const q = query.toLowerCase();
    const users = (data.users || []).filter((u) => !q || u.name.toLowerCase().includes(q) || (u.desc || '').toLowerCase().includes(q));
    el('users-card').innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('users')}用户</div><div class="card-sub">点击用户查看共享访问明细</div></div></div>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>用户</th><th>描述</th><th>密码</th><th>最近登录</th><th class="num">可写共享</th><th class="num">操作</th></tr></thead>
        <tbody>${users.map((u) => `
          <tr data-user="${ui.esc(u.name)}" style="cursor:pointer">
            <td><div class="name-cell"><span class="avatar" style="width:30px;height:30px;font-size:12px">${ui.esc(u.name.slice(0, 1).toUpperCase())}</span>
              <div class="txt"><b>${ui.esc(u.name)}${u.is_root ? ' <span class="pill info" style="margin-left:6px">管理员</span>' : ''}</b><small>UID ${u.uid}</small></div></div></td>
            <td class="muted">${ui.esc(u.desc || '—')}</td>
            <td>${u.has_password ? '<span class="pill ok">已设置</span>' : '<span class="pill muted">无</span>'}</td>
            <td class="muted small">${u.last_login ? ui.esc(u.last_login) : '从未登录'}</td>
            <td class="num">${u.share_rw_count}</td>
            <td class="actions-cell"><button class="btn sm ghost" data-access="${ui.esc(u.name)}">访问明细 ${ui.icon('chevron-right')}</button></td>
          </tr>`).join('') || `<tr><td colspan="6">${ui.emptyState('没有匹配的用户', '', 'users')}</td></tr>`}</tbody>
      </table></div>`;
    el('users-card').querySelectorAll('[data-access]').forEach((b) => b.addEventListener('click', (e) => {
      e.stopPropagation();
      const u = data.users.find((x) => x.name === b.dataset.access);
      if (u) openUser(u);
    }));
    el('users-card').querySelectorAll('tr[data-user]').forEach((tr) => tr.addEventListener('click', () => {
      const u = data.users.find((x) => x.name === tr.dataset.user);
      if (u) openUser(u);
    }));
  }

  function openUser(u) {
    const m = ui.openDrawer({ title: u.name, subtitle: u.is_root ? 'Unraid 管理员' : (u.desc || '共享用户') });
    m.body.innerHTML = `
      <dl class="kv mb-16">
        <dt>UID</dt><dd>${u.uid}</dd>
        <dt>密码</dt><dd>${u.has_password ? '已设置' : '未设置'}</dd>
        <dt>最近登录</dt><dd>${u.last_login ? ui.esc(u.last_login) : '从未登录'}</dd>
        <dt>可写共享</dt><dd>${u.share_rw_count} 个</dd>
      </dl>
      <div class="section-title">共享访问</div>
      <div class="table-wrap"><table class="tbl"><thead><tr><th>共享</th><th>权限</th><th>安全级别</th></tr></thead><tbody>
        ${(u.access || []).map((a) => {
          const share = data.shares.find((s) => s.name === a.share) || {};
          const mode = MODE[a.mode] || MODE.none;
          return `<tr><td><div class="name-cell"><span class="file-icon dir">${ui.icon('folder')}</span><div class="txt"><b>${ui.esc(a.share)}</b></div></div></td>
            <td><span class="pill ${mode[1]}">${mode[0]}</span></td><td><span class="pill muted">${ui.esc(SEC[share.security] || share.security || '—')}</span></td></tr>`;
        }).join('') || '<tr><td colspan="3" class="muted">没有共享</td></tr>'}
      </tbody></table></div>`;
  }

  function renderMatrix() {
    const users = data.users || [];
    const shares = data.shares || [];
    el('matrix-card').innerHTML = `
      <div class="card-head"><div><div class="card-title">${ui.icon('lock')}共享访问矩阵</div><div class="card-sub">来自 Unraid 的 SMB 安全设置 · 人类可读的权限视图</div></div>
        <div class="card-actions"><a class="btn sm ghost" href="/Shares">修改共享设置 ${ui.icon('external')}</a></div></div>
      <div class="table-wrap"><table class="tbl">
        <thead><tr><th>共享</th><th>SMB 安全</th>${users.map((u) => `<th class="num">${ui.esc(u.name)}</th>`).join('')}<th>读写名单</th></tr></thead>
        <tbody>${shares.map((s) => {
          const sec = SEC[s.security] || s.security;
          return `<tr><td><div class="name-cell"><span class="file-icon dir">${ui.icon('folder')}</span><div class="txt"><b>${ui.esc(s.name)}</b></div></div></td>
            <td><span class="pill ${s.security === 'public' ? 'warn' : s.security === 'private' ? 'info' : 'ok'}">${ui.esc(sec)}</span>${s.export === '-' ? ' <span class="pill muted">SMB 关闭</span>' : ''}</td>
            ${users.map((u) => {
              const a = (u.access || []).find((x) => x.share === s.name);
              const mode = MODE[a?.mode] || MODE.none;
              return `<td class="num"><span class="tag ${mode[1]}" title="${mode[0]}">${a?.mode === 'rw' ? 'RW' : a?.mode === 'ro' ? 'R' : '—'}</span></td>`;
            }).join('')}
            <td class="small muted" style="white-space:normal;max-width:200px">${s.write_list ? `写: ${ui.esc(s.write_list)}` : '—'}${s.read_list ? `<br>读: ${ui.esc(s.read_list)}` : ''}</td>
          </tr>`;
        }).join('') || `<tr><td colspan="${users.length + 3}">${ui.emptyState('没有共享', '', 'folder')}</td></tr>`}
      </tbody></table></div>`;
  }

  async function load(silent = false) {
    try {
      data = await api.get('users');
      renderSummary();
      renderUsers();
      renderMatrix();
    } catch (e) {
      if (e?.name !== 'AuthError') {
        el('users-card').innerHTML = `<div class="card-body">${ui.emptyState('无法读取用户', e.message || '', 'alert-circle')}</div>`;
        if (!silent) ui.toast(e.message || '加载失败', 'bad');
      }
    }
  }

  el('user-search').addEventListener('input', ui.debounce((e) => { query = e.target.value.trim(); renderUsers(); }, 150));
  await load();
  return { destroy() {}, async refresh() { await load(); } };
}
