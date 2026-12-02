// Console settings + maintenance + about.
import api from '../api.js';
import * as ui from '../ui.js';
import * as fmt from '../fmt.js';

const TABS = [['general', '通用'], ['media', '媒体库'], ['remote', '远程访问'], ['maintenance', '维护'], ['about', '关于']];

export async function mount(root, ctx) {
  let tab = 'general';
  let settings = null;
  let info = null;
  let ts = null;
  let mediaStatus = null;

  root.innerHTML = `
    <div class="settings-grid">
      <nav class="settings-nav" id="set-nav">${TABS.map(([k, l]) => `<button data-tab="${k}" class="${k === tab ? 'active' : ''}">${l}</button>`).join('')}</nav>
      <div id="set-content"><div class="boot-loading"><span class="spinner"></span><p>正在加载设置…</p></div></div>
    </div>`;

  const content = root.querySelector('#set-content');
  root.querySelector('#set-nav').addEventListener('click', (e) => {
    const b = e.target.closest('[data-tab]');
    if (b) switchTab(b.dataset.tab);
  });

  function switchTab(name) {
    tab = name;
    root.querySelectorAll('#set-nav button').forEach((b) => b.classList.toggle('active', b.dataset.tab === name));
    render();
  }

  async function load() {
    [settings, info, ts] = await Promise.all([api.get('settings.get'), api.get('system.info'), api.get('tailscale.status')]);
    mediaStatus = await api.get('media.status').catch(() => null);
    render();
  }

  function render() {
    if (!settings) return;
    if (tab === 'general') content.innerHTML = sectionGeneral();
    if (tab === 'media') content.innerHTML = sectionMedia();
    if (tab === 'remote') content.innerHTML = sectionRemote();
    if (tab === 'maintenance') content.innerHTML = sectionMaintenance();
    if (tab === 'about') content.innerHTML = sectionAbout();
    bind();
  }

  function sectionGeneral() {
    const c = settings.config;
    const theme = ctx.getTheme();
    const chunk = Math.round((settings.chunk_size || 8388608) / 1024 / 1024);
    const hidden = localStorage.getItem('tn-files-hidden') === '1';
    const dlCfg = settings.config.downloads || {};
    const dlTtl = Number(dlCfg.ttl_hours) || 24;
    const dlMax = Number(dlCfg.max_gb) || 20;
    return `<div class="grid g12">
      <div class="card col-6">
        <div class="card-head"><div><div class="card-title">${ui.icon('sun')}外观</div><div class="card-sub">主题会立即生效并保存在此浏览器</div></div></div>
        <div class="row-flex wrap gap-8" id="theme-group">
          ${[['auto', '跟随系统', 'monitor'], ['light', '浅色', 'sun'], ['dark', '深色', 'moon']].map(([k, l, ic]) => `
            <label class="btn ${theme === k ? 'primary' : ''}" style="cursor:pointer"><input type="radio" name="theme" value="${k}" ${theme === k ? 'checked' : ''} style="display:none">${ui.icon(ic)}${l}</label>`).join('')}
        </div>
        <p class="muted small mt-12">深色模式适合夜间使用；浅色模式在明亮环境下更清晰。</p>
      </div>
      <div class="card col-6">
        <div class="card-head"><div><div class="card-title">${ui.icon('folder')}文件管理</div><div class="card-sub">影响上传与文件浏览</div></div></div>
        <div class="field"><label>上传分片大小</label>
          <select class="select" id="chunk-size">
            ${[1, 2, 4, 6, 8].map((n) => `<option value="${n}" ${chunk === n ? 'selected' : ''}>${n} MB</option>`).join('')}
          </select>
          <span class="hint">当前生效 ${fmt.fmtBytes(settings.chunk_size || 8388608)}（受 PHP/Nginx 限制，默认 8 MB）</span>
        </div>
        <div class="field"><label>默认显示隐藏文件</label><label class="check"><span class="switch"><input type="checkbox" id="show-hidden" ${hidden ? 'checked' : ''}><i></i></span><span>文件页显示以 . 开头的文件</span></label></div>
        <div class="field"><label>打包下载缓存</label>
          <div class="row-flex gap-8">
            <select class="select" id="dl-ttl" title="保留时长">
              ${[1, 6, 12, 24, 48, 72, 168].map((n) => `<option value="${n}" ${dlTtl === n ? 'selected' : ''}>保留 ${n} 小时</option>`).join('')}
            </select>
            <select class="select" id="dl-max" title="缓存上限">
              ${[5, 10, 20, 50, 100, 200].map((n) => `<option value="${n}" ${dlMax === n ? 'selected' : ''}>上限 ${n} GB</option>`).join('')}
            </select>
          </div>
          <span class="hint">文件夹、多选与监控打包生成的 ZIP 存放在缓存池，完成后自动下载；超期或超额时清理最旧记录。</span>
        </div>
        <div class="field"><label>媒体缩略图缓存</label><span class="hint">由媒体库自动管理：SSD 持久缓存，20 GB 上限，按最久未访问清理。</span></div>
        <button class="btn primary" id="save-general">${ui.icon('save')}保存</button>
      </div>
      <div class="card col-12">
        <div class="card-head"><div><div class="card-title">${ui.icon('info')}上传说明</div></div></div>
        <p class="small muted" style="line-height:1.9">文件通过分片上传，每片默认 8 MB，失败会自动重试；超过 4 GB 的文件同样支持。上传过程中关闭窗口不会中断服务器端已接收的分片，但建议保持页面打开。<br>删除、复制、移动、压缩等操作会进入“后台任务”；文件夹与批量下载会打包后自动下载，可在右上角下载中心查看进度。</p>
      </div>
    </div>`;
  }

  function sectionMedia() {
    const st = mediaStatus;
    return `<div class="grid g12">
      <div class="card col-8">
        <div class="card-head"><div><div class="card-title">${ui.icon('image')}媒体库</div><div class="card-sub">照片、RAW、视频索引与缩略图缓存</div></div></div>
        <div class="split-3 mb-16">
          <div class="mini-tile"><small>照片 / RAW</small><b>${fmt.fmtNumber(st?.images || 0)} / ${fmt.fmtNumber(st?.raw || 0)}</b></div>
          <div class="mini-tile"><small>视频</small><b>${fmt.fmtNumber(st?.videos || 0)}</b></div>
          <div class="mini-tile"><small>缩略图缓存</small><b>${st?.cache_mb || 0} MB</b></div>
        </div>
        <dl class="kv">
          <dt>索引状态</dt><dd>${st?.initialized ? '已建立' : '尚未建立'}</dd>
          <dt>上次扫描</dt><dd>${st?.last_scan?.ts ? fmt.relTime(st.last_scan.ts) : '—'}</dd>
          <dt>数据库</dt><dd class="mono small">${ui.esc(st?.db || '—')} · ${st?.db_mb || 0} MB</dd>
          <dt>扫描中</dt><dd>${st?.scanning ? ui.esc(st.scanning.message || '进行中') : '否'}</dd>
        </dl>
        <div class="row-flex mt-16 wrap">
          <a class="btn primary" href="#/media">${ui.icon('image')}打开媒体库</a>
          <button class="btn" id="set-media-update">${ui.icon('sync')}更新索引</button>
          <button class="btn ghost" id="set-media-rebuild">${ui.icon('refresh')}重建索引</button>
          <button class="btn ghost" id="set-media-video">${ui.icon('film')}探测视频信息</button>
        </div>
      </div>
      <div class="card col-4">
        <div class="card-head"><div><div class="card-title">${ui.icon('info')}说明</div></div></div>
        <p class="small muted" style="line-height:1.9">索引只读取文件头与内嵌预览，不修改照片。缩略图存放在缓存池的隐藏目录，容量上限 20 GB，超过后自动清理最旧文件。<br><br>重建索引会扫描全部共享，建议在空闲时进行；可随时停止。</p>
      </div>
    </div>`;
  }

  function sectionRemote() {
    const running = ts?.backend === 'Running';
    return `<div class="grid g12">
      <div class="card col-8">
        <div class="card-head"><div><div class="card-title">${ui.icon('shield')}Tailscale</div><div class="card-sub">远程访问由 NAS 上的原生 tailscaled 提供</div></div>
          <div class="card-actions"><span class="pill ${running ? 'ok' : 'muted'}">${running ? '已连接' : '未连接'}</span></div></div>
        <dl class="kv">
          <dt>状态</dt><dd>${ui.esc(ts?.backend || 'unavailable')}</dd>
          <dt>节点地址</dt><dd class="mono">${(ts?.ips || []).map(ui.esc).join(', ') || '—'}</dd>
          <dt>MagicDNS</dt><dd class="mono">${ui.esc(ts?.dns_name || '—')}</dd>
          <dt>版本</dt><dd>${ui.esc((ts?.version || '').split('-')[0] || '—')}</dd>
          <dt>配置的主机名</dt><dd class="mono">${ui.esc(settings.config.tailscale?.hostname || 'tanknas')}</dd>
        </dl>
        <div class="row-flex mt-16"><a class="btn primary" href="#/system?tab=remote">${ui.icon('settings')}打开远程访问管理</a><button class="btn" id="dns-fix2">${ui.icon('refresh')}修复 DNS</button></div>
      </div>
      <div class="card col-4">
        <div class="card-head"><div><div class="card-title">${ui.icon('info')}工作方式</div></div></div>
        <p class="small muted" style="line-height:1.9">Tailscale 在 NAS 上运行，不开放公网端口。远程设备需登录同一 tailnet。<br><br>局域网仍通过 <span class="code-inline">192.168.31.99</span> 访问，两者互不影响。</p>
        <div class="divider"></div>
        <div class="spread"><span class="small muted">开机自启</span><span class="pill ${settings.config.tailscale?.enabled ? 'ok' : 'muted'}">${settings.config.tailscale?.enabled ? '已启用' : '未启用'}</span></div>
      </div>
    </div>`;
  }

  function sectionMaintenance() {
    return `<div class="grid g12">
      <div class="card col-8">
        <div class="card-head"><div><div class="card-title">${ui.icon('activity')}诊断与维护</div><div class="card-sub">收集运行信息用于排查问题</div></div></div>
        <div class="row-flex wrap">
          <button class="btn" id="diag2">${ui.icon('download')}下载诊断包</button>
          <button class="btn" id="reload-ui">${ui.icon('refresh')}重新加载界面</button>
          <button class="btn" id="dns-fix3">${ui.icon('network')}修复 DNS</button>
          <a class="btn ghost" href="/Tools">Unraid 工具 ${ui.icon('external')}</a>
        </div>
        <div class="divider"></div>
        <dl class="kv">
          <dt>控制台目录</dt><dd class="mono">/boot/config/plugins/tanknas/app</dd>
          <dt>运行期目录</dt><dd class="mono">/var/tmp/tanknas</dd>
          <dt>日志</dt><dd class="mono">/var/log/tanknas/</dd>
          <dt>插件</dt><dd class="mono">/boot/config/plugins/tanknas.plg</dd>
        </dl>
        <p class="muted small mt-12">更新：重新运行部署脚本，或在 Unraid 插件页移除后重装。卸载会保留一份数据备份到 <span class="code-inline">/boot/config/plugins-removed/</span>。</p>
      </div>
      <div class="card col-4">
        <div class="card-head"><div><div class="card-title">${ui.icon('lock')}安全提示</div></div></div>
        <ul class="small muted" style="line-height:1.9;padding-left:18px;margin:0">
          <li>控制台继承 Unraid 登录，仅 root 可访问。</li>
          <li>远程访问依赖 Tailscale 加密隧道，不暴露公网端口。</li>
          <li>删除操作不可撤销，请确认后再执行。</li>
          <li>Tailscale auth key 仅保存在 NAS 本地。</li>
        </ul>
      </div>
    </div>`;
  }

  function sectionAbout() {
    return `<div class="grid g12">
      <div class="card col-7">
        <div class="card-head"><div><div class="card-title">${ui.icon('info')}关于 TankNAS</div><div class="card-sub">类群晖的 Unraid 管理控制台</div></div></div>
        <dl class="kv">
          <dt>版本</dt><dd>${ui.esc(info?.versions.tanknas || '1.0.0')}</dd>
          <dt>Unraid</dt><dd>${ui.esc(info?.unraid_version || '')}</dd>
          <dt>PHP / nginx</dt><dd>${ui.esc(info?.versions.php || '')} · ${ui.esc(info?.versions.nginx || '')}</dd>
          <dt>Docker</dt><dd>${ui.esc(info?.versions.docker || '未运行')}</dd>
          <dt>Tailscale</dt><dd>${ui.esc(info?.versions.tailscale || '未安装')}</dd>
          <dt>主机</dt><dd>${ui.esc(info?.hostname || '')}</dd>
        </dl>
        <p class="muted small mt-16">前端零依赖、无外部 CDN；后端运行在 Unraid 自带的 PHP-FPM 中。所有服务均在 NAS 本地运行。</p>
      </div>
      <div class="card col-5">
        <div class="card-head"><div><div class="card-title">${ui.icon('external')}快捷入口</div></div></div>
        <div class="list-clean">
          <a class="list-row" href="/Main"><span class="file-icon dir">${ui.icon('dashboard')}</span><div class="grow"><b>Unraid 主界面</b><small>阵列与系统状态</small></div>${ui.icon('chevron-right')}</a>
          <a class="list-row" href="/Plugins"><span class="file-icon">${ui.icon('apps')}</span><div class="grow"><b>插件管理</b><small>查看 TankNAS 插件</small></div>${ui.icon('chevron-right')}</a>
          <a class="list-row" href="/Settings"><span class="file-icon">${ui.icon('settings')}</span><div class="grow"><b>Unraid 设置</b><small>网络、共享、用户</small></div>${ui.icon('chevron-right')}</a>
        </div>
      </div>
    </div>`;
  }

  function bind() {
    if (tab === 'general') {
      root.querySelectorAll('#theme-group input[name=theme]').forEach((r) => r.addEventListener('change', () => {
        ctx.setTheme(r.value);
        switchTab('general');
      }));
      root.querySelector('#show-hidden').addEventListener('change', (e) => {
        localStorage.setItem('tn-files-hidden', e.target.checked ? '1' : '0');
        ui.toast('已保存文件页默认设置', 'ok');
      });
      root.querySelector('#save-general').addEventListener('click', async () => {
        const mb = Number(root.querySelector('#chunk-size').value) * 1024 * 1024;
        const dlTtlVal = Number(root.querySelector('#dl-ttl').value) || 24;
        const dlMaxVal = Number(root.querySelector('#dl-max').value) || 20;
        try {
          const r = await api.post('settings.save', {
            chunk_size: mb,
            dl_ttl_hours: dlTtlVal,
            dl_max_gb: dlMaxVal,
            tailscale_hostname: settings.config.tailscale?.hostname || 'tanknas',
            tailscale_authkey: '***',
            share_sizes_auto: 1,
          });
          settings.config.files.chunk_size = r.chunk_size;
          settings.config.downloads = {
            ...(settings.config.downloads || {}),
            ttl_hours: r.dl_ttl_hours != null ? Number(r.dl_ttl_hours) : dlTtlVal,
            max_gb: r.dl_max_gb != null ? Number(r.dl_max_gb) : dlMaxVal,
          };
          if (api.state.boot) api.state.boot.chunk_size = r.chunk_size;
          ui.toast('设置已保存', 'ok');
          switchTab('general');
        } catch (e) { ui.toast(e.message || '保存失败', 'bad'); }
      });
    }
    if (tab === 'media') {
      root.querySelector('#set-media-update')?.addEventListener('click', () => {
        api.post('media.scan', { full: 0 }).then((d) => { ctx.trackJob(d.job); ui.toast('已开始更新索引', 'ok'); }).catch((e) => ui.toast(e.message || '启动失败', 'bad'));
      });
      root.querySelector('#set-media-video')?.addEventListener('click', () => {
        api.post('media.video_probe', { limit: 5000 }).then((d) => { ctx.trackJob(d.job); ui.toast('已开始探测视频信息', 'ok'); }).catch((e) => ui.toast(e.message || '启动失败', 'bad'));
      });
      root.querySelector('#set-media-rebuild')?.addEventListener('click', async () => {
        const ok = await ctx.confirm({ title: '重建媒体索引', message: '将重新扫描全部共享并重建索引，不会修改照片。', confirmText: '重建', danger: true });
        if (!ok) return;
        try { const d = await api.post('media.scan', { full: 1 }); ctx.trackJob(d.job); ui.toast('已开始重建索引', 'ok'); } catch (e) { ui.toast(e.message || '启动失败', 'bad'); }
      });
    }
    if (tab === 'remote') {
      root.querySelector('#dns-fix2')?.addEventListener('click', async () => {
        try { const r = await api.post('dns.repair'); ui.toast(r.repaired ? 'DNS 已修复' : 'DNS 正常', 'ok'); } catch (e) { ui.toast(e.message || '修复失败', 'bad'); }
      });
    }
    if (tab === 'maintenance') {
      root.querySelector('#reload-ui')?.addEventListener('click', () => location.reload());
      root.querySelector('#diag2')?.addEventListener('click', downloadDiagnostics);
      root.querySelector('#dns-fix3')?.addEventListener('click', async () => {
        try { const r = await api.post('dns.repair'); ui.toast(r.repaired ? 'DNS 已修复' : 'DNS 正常', 'ok'); } catch (e) { ui.toast(e.message || '修复失败', 'bad'); }
      });
    }
  }

  async function downloadDiagnostics() {
    ui.toast('正在生成诊断包…', 'info', { ttl: 2500 });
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
  }

  await load();
  return { destroy() {}, async refresh() { await load(); } };
}
