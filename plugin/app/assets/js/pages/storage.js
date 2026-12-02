// Storage: array, disks, SMART, shares.
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

const SECURITY = { public: '公开', secure: '安全', private: '私有', '-': '未启用' };
const CACHE = { no: '不使用', yes: '使用', only: '仅缓存', prefer: '优先缓存' };

export async function mount(root, ctx) {
  let data = null;
  let timer = null;

  root.innerHTML = `
    <div class="grid g12">
      <div class="card col-12" id="array-card"><div class="skeleton" style="height:120px"></div></div>
      <div class="card col-12" id="disks-card">
        <div class="card-head"><div><div class="card-title">${ui.icon('hard-drive')}磁盘</div><div class="card-sub">阵列与缓存池</div></div>
          <div class="card-actions"><a class="btn sm ghost" href="/Main">Unraid 主界面 ${ui.icon('external')}</a></div></div>
        <div id="disks-body"><div class="skeleton" style="height:160px"></div></div>
      </div>
      <div class="card col-12" id="shares-card">
        <div class="card-head">
          <div><div class="card-title">${ui.icon('folder')}共享</div><div class="card-sub" id="shares-sub">—</div></div>
          <div class="card-actions">
            <input class="input sm" id="share-search" placeholder="搜索共享" style="width:170px">
            <button class="btn sm" id="refresh-sizes">${ui.icon('refresh')}刷新容量</button>
            <a class="btn sm ghost" href="/Shares">Unraid 共享设置 ${ui.icon('external')}</a>
          </div>
        </div>
        <div class="table-wrap" id="shares-body"><div class="skeleton" style="height:220px"></div></div>
      </div>
    </div>`;

  const el = (id) => root.querySelector(`#${id}`);

  function renderArray() {
    const s = data;
    const a = s.array;
    const cls = a.used_pct >= 90 ? 'bad' : a.used_pct >= 85 ? 'warn' : 'ok';
    const cacheCls = a.cache_used_pct >= 90 ? 'bad' : a.cache_used_pct >= 85 ? 'warn' : 'ok';
    el('array-card').innerHTML = `
      <div class="card-head">
        <div><div class="card-title">${ui.icon('storage')}阵列状态</div><div class="card-sub">${ui.esc(s.var.name || '')} · ${a.num_data} 块数据盘${a.num_parity ? ` · ${a.num_parity} 块校验盘` : ' · 无校验盘'}</div></div>
        <div class="card-actions"><span class="pill ${a.started ? 'ok' : 'bad'}"><span class="dot ${a.started ? 'ok' : 'bad'}"></span>${a.started ? '已启动' : '已停止'}</span><span class="pill ${a.has_parity ? 'ok' : 'warn'}">${a.has_parity ? '校验盘正常' : '无校验'}</span></div>
      </div>
      <div class="array-body">
        <div class="array-main">
          <div class="spread" style="align-items:flex-end">
            <b class="array-pct">${a.used_pct}%</b>
            <span class="muted small">${fmt.fmtBytes(a.used)} / ${fmt.fmtBytes(a.total)}</span>
          </div>
          <div class="bar ${cls} mt-8" style="height:9px"><i style="width:${a.used_pct}%"></i></div>
          <div class="meter-row"><span>已用 ${fmt.fmtBytes(a.used)}</span><span>可用 ${fmt.fmtBytes(a.free)}</span></div>
          <div class="stat-row mt-16">
            <div class="mini-tile"><small>数据盘</small><b>${a.num_data}</b></div>
            <div class="mini-tile"><small>共享</small><b>${(s.shares || []).length}</b></div>
            <div class="mini-tile"><small>缓存使用</small><b>${a.cache_used_pct}%</b></div>
          </div>
        </div>
        <div class="array-side">
          <dl class="kv">
            <dt>阵列状态</dt><dd>${ui.esc(a.md_state)} / ${ui.esc(a.fs_state)}</dd>
            <dt>共享容量统计</dt><dd>${s.share_sizes?.ts ? fmt.relTime(s.share_sizes.ts) : '尚未统计'}</dd>
            <dt>缓存池</dt><dd>${fmt.fmtBytes(a.cache_used)} / ${fmt.fmtBytes(a.cache_total)}</dd>
          </dl>
          <div class="bar sm ${cacheCls} mt-8"><i style="width:${a.cache_used_pct}%"></i></div>
          ${a.resync ? `<div class="mt-16"><div class="spread mb-8"><b style="font-size:12px">${ui.esc(a.resync_action || '校验')}中 ${a.resync_pct}%</b><span class="muted small">${fmt.fmtBytes(a.resync_pos)} / ${fmt.fmtBytes(a.resync_size)}</span></div><div class="bar warn"><i style="width:${a.resync_pct}%"></i></div></div>` : ''}
        </div>
      </div>
      ${!a.has_parity && a.started ? `<div class="alert-item warning mt-16" style="background:var(--warn-weak);border-color:transparent">${ui.icon('alert')}<div><b>没有校验盘</b><p>任意数据盘损坏都会导致数据丢失。可在 Unraid 主界面添加校验盘。</p></div></div>` : ''}`;
  }

  function renderDisks() {
    const disks = data.disks || [];
    el('disks-body').innerHTML = disks.length ? `<div class="disk-cards">${disks.map((d) => {
      const pct = Math.min(100, d.used_pct || 0);
      const bar = pct >= 90 ? 'bad' : pct >= 85 ? 'warn' : '';
      const state = d.status === 'DISK_OK' ? 'ok' : 'bad';
      return `<div class="disk-card">
        <div class="spread"><h4>${ui.icon(d.type === 'Cache' ? 'storage' : 'hard-drive')} ${ui.esc(d.name)} <span class="pill ${d.type === 'Cache' ? 'info' : 'muted'}">${d.type === 'Cache' ? '缓存' : '数据'}</span></h4>
          <span class="pill ${state}">${d.spundown ? '休眠' : `${d.temp ?? '—'}°C`}</span></div>
        <div class="mono muted ellipsis" style="margin-top:4px" title="${ui.esc(d.id)}">${ui.esc(d.id || d.device)}</div>
        <div class="mt-12 spread small"><span>${fmt.fmtBytes(d.used)} / ${fmt.fmtBytes(d.size)}</span><span class="muted">${d.fs_type || '—'} · ${pct}%</span></div>
        <div class="bar sm ${bar} mt-8"><i style="width:${pct}%"></i></div>
        <div class="disk-stats">
          <div class="disk-stat"><small>温度</small><b>${d.temp ?? '—'}°C</b></div>
          <div class="disk-stat"><small>读取</small><b>${fmt.fmtNumber(d.num_reads)}</b></div>
          <div class="disk-stat"><small>写入</small><b>${fmt.fmtNumber(d.num_writes)}</b></div>
        </div>
        <div class="row-flex mt-12">
          <button class="btn sm" data-smart="${ui.esc(d.name)}">${ui.icon('activity')}SMART</button>
          <span class="muted small ellipsis">${ui.esc(d.fs_status || '')}${d.num_errors ? ` · ${d.num_errors} 错误` : ''}</span>
        </div>
      </div>`;
    }).join('')}</div>` : ui.emptyState('没有磁盘', '阵列可能未启动', 'hard-drive');
    el('disks-body').querySelectorAll('[data-smart]').forEach((b) => b.addEventListener('click', () => showSmart(b.dataset.smart, true)));
  }

  function renderShares() {
    const shares = data.shares || [];
    const q = (el('share-search').value || '').toLowerCase();
    const list = shares.filter((s) => !q || s.name.toLowerCase().includes(q) || (s.comment || '').toLowerCase().includes(q));
    const max = Math.max(...shares.map((s) => s.size || 0), 1);
    el('shares-sub').textContent = `${shares.length} 个共享 · 容量统计 ${data.share_sizes?.ts ? fmt.relTime(data.share_sizes.ts) : '尚未统计'}`;
    el('shares-body').innerHTML = list.length ? `
      <table class="tbl">
        <thead><tr><th>共享</th><th>容量</th><th>缓存策略</th><th>SMB</th><th>访问控制</th><th>包含 / 排除</th><th class="num">操作</th></tr></thead>
        <tbody>${list.map((s) => {
          const pct = s.size ? Math.max(1, Math.round((s.size / max) * 100)) : 0;
          const security = s.smb_export === '-' ? '-' : s.smb_security;
          const secCls = security === 'public' ? 'warn' : security === 'private' ? 'info' : security === '-' ? 'muted' : 'ok';
          const access = s.smb_security === 'private' ? `写: ${s.smb_write_list || '—'}${s.smb_read_list ? `<br>读: ${s.smb_read_list}` : ''}` : (s.smb_security === 'secure' ? '所有已认证用户' : '所有人');
          return `<tr>
            <td><div class="name-cell"><span class="file-icon dir">${ui.icon('folder')}</span><div class="txt"><b>${ui.esc(s.name)}</b><small>${ui.esc(s.comment || '/mnt/user/' + s.name)}</small></div></div></td>
            <td style="min-width:150px">
              ${s.size === null ? '<span class="muted small">未统计</span>' : `<div class="spread small"><span>${fmt.fmtBytes(s.size)}</span><span class="muted">${pct}%</span></div><div class="bar sm mt-8"><i style="width:${pct}%"></i></div>`}
            </td>
            <td><span class="pill muted">${ui.esc(CACHE[s.use_cache] || s.use_cache)}</span>${s.use_cache !== 'no' && s.cache_pool ? `<div class="small muted mt-8">${ui.esc(s.cache_pool)}</div>` : ''}</td>
            <td><span class="pill ${secCls}">${ui.esc(SECURITY[security] || security)}</span></td>
            <td class="small muted" style="max-width:220px;white-space:normal">${ui.esc(access)}</td>
            <td class="small muted" style="max-width:180px;white-space:normal">${[s.include ? `包含 ${s.include}` : '', s.exclude ? `排除 ${s.exclude}` : ''].filter(Boolean).map(ui.esc).join('<br>') || '—'}</td>
            <td class="actions-cell">
              <a class="btn sm ghost" href="#/files?path=${encodeURIComponent('/mnt/user/' + s.name)}">${ui.icon('folder')}打开</a>
              <a class="btn sm ghost" href="/Shares">设置</a>
            </td>
          </tr>`;
        }).join('')}</tbody>
      </table>` : ui.emptyState('没有匹配的共享', '', 'folder');
  }

  async function showSmart(name, force = false) {
    const m = ui.openModal({ title: `SMART · ${name}`, subtitle: '正在读取磁盘健康信息…', body: `<div class="skeleton" style="height:220px"></div>`, size: 'wide' });
    try {
      const d = await api.get('smart', { disk: name, force: force ? 1 : 0 }, 60000);
      if (!d.ok) {
        m.setBody(ui.emptyState('无法读取 SMART', d.error || '', 'alert-circle'));
        return;
      }
      m.el.querySelector('.card-sub').textContent = `${d.model || ''} · ${d.device} · ${d.cached ? '缓存于 ' + fmt.relTime(d.ts) : '刚刚读取'}`;
      const passed = d.passed === false ? '<span class="pill bad">检测失败</span>' : d.passed ? '<span class="pill ok">健康</span>' : '<span class="pill muted">未知</span>';
      const attrs = (d.attributes || []).map((a) => `<tr class="${a.failed ? 'selected' : ''}">
        <td class="mono">${a.id}</td><td>${ui.esc(a.name)}</td><td class="num">${a.value}</td><td class="num">${a.worst}</td><td class="num">${a.threshold}</td><td class="mono">${ui.esc(a.raw)}</td></tr>`).join('');
      m.setBody(`
        <div class="split-3 mb-16">
          <div class="mini-tile"><small>健康状态</small><div style="margin-top:4px">${passed}</div></div>
          <div class="mini-tile"><small>温度</small><b>${d.temp ?? '—'}°C</b></div>
          <div class="mini-tile"><small>通电时间</small><b>${d.power_on_hours != null ? d.power_on_hours.toLocaleString() + ' 小时' : '—'}</b></div>
        </div>
        <dl class="kv mb-16">
          <dt>型号</dt><dd>${ui.esc(d.model || '—')}</dd>
          <dt>序列号</dt><dd class="mono">${ui.esc(d.serial || '—')}</dd>
          <dt>固件</dt><dd class="mono">${ui.esc(d.firmware || '—')}</dd>
          <dt>设备</dt><dd class="mono">/dev/${ui.esc(d.device)}</dd>
          ${d.standby ? '<dt>电源状态</dt><dd>休眠（未唤醒）</dd>' : ''}
        </dl>
        ${d.nvme ? `<div class="split-3 mb-16"><div class="mini-tile"><small>寿命消耗</small><b>${d.nvme.percentage_used ?? '—'}%</b></div><div class="mini-tile"><small>媒体错误</small><b>${d.nvme.media_errors ?? '—'}</b></div><div class="mini-tile"><small>异常断电</small><b>${d.nvme.unsafe_shutdowns ?? '—'}</b></div></div>` : ''}
        <div class="section-title">关键属性</div>
        <div class="table-wrap"><table class="tbl"><thead><tr><th>ID</th><th>属性</th><th class="num">值</th><th class="num">最差</th><th class="num">阈值</th><th>原始值</th></tr></thead><tbody>
          ${(d.key_attributes || []).map((a) => `<tr><td class="mono">${a.id}</td><td>${ui.esc(a.name)}</td><td class="num">${a.value}</td><td class="num">${a.worst}</td><td class="num">${a.threshold}</td><td class="mono">${ui.esc(a.raw)}</td></tr>`).join('')}
        </tbody></table></div>
        <details class="mt-16"><summary class="muted small" style="cursor:pointer">显示全部 ${(d.attributes || []).length} 项属性</summary>
          <div class="table-wrap mt-12"><table class="tbl"><thead><tr><th>ID</th><th>属性</th><th class="num">值</th><th class="num">最差</th><th class="num">阈值</th><th>原始值</th></tr></thead><tbody>${attrs}</tbody></table></div>
        </details>`);
      m.setFooter(`<button class="btn" data-refresh>${ui.icon('refresh')}重新读取</button><button class="btn primary" data-close>关闭</button>`);
      m.el.querySelector('[data-refresh]').addEventListener('click', () => { m.close(); showSmart(name, true); });
      m.el.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', m.close));
    } catch (e) {
      m.setBody(ui.emptyState('读取失败', e.message || '', 'alert-circle'));
    }
  }

  async function load(silent = false) {
    try {
      data = await api.get('storage');
      ctx.setSidebarStorage(data.array);
      renderArray();
      renderDisks();
      renderShares();
    } catch (e) {
      if (e?.name !== 'AuthError' && !silent) ui.toast(e.message || '加载失败', 'bad');
    }
  }

  el('share-search').addEventListener('input', ui.debounce(() => renderShares(), 150));
  el('refresh-sizes').addEventListener('click', async () => {
    const btn = el('refresh-sizes');
    btn.disabled = true;
    try {
      const { job } = await api.post('shares.refresh');
      ctx.trackJob(job);
      ui.toast('已开始统计共享容量，完成后会自动刷新', 'ok');
    } catch (e) {
      ui.toast(e.message || '无法启动统计', 'bad');
    } finally {
      btn.disabled = false;
    }
  });

  const offJobs = ctx.onJobDone((job) => { if (job.type === 'share_sizes') load(true); });

  await load();
  timer = setInterval(() => { if (!document.hidden) load(true); }, 30000);

  return {
    destroy() { clearInterval(timer); offJobs?.(); },
    async refresh() { await load(); },
  };
}
