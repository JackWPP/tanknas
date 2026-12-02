// MOCK API for the file:// design preview (not shipped to the NAS).
const M = window.__TN_MOCK__ || {};

export class ApiError extends Error {
  constructor(message, code = 'error', status = 0) { super(message); this.code = code; this.status = status; }
}
export class AuthError extends Error {}

const NOW = Math.floor(Date.now() / 1000);

function thumbData(name) {
  const palette = ['#5b93ff', '#34d399', '#fbbf24', '#f472b6', '#38bdf8', '#a78bfa'];
  const c = palette[(name || '').length % palette.length];
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="320" height="240"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="${c}"/><stop offset="1" stop-color="#0f172a"/></linearGradient></defs><rect width="320" height="240" fill="url(#g)"/><circle cx="250" cy="50" r="36" fill="rgba(255,255,255,.16)"/><path d="M0 200 L90 120 L160 180 L220 130 L320 210 L320 240 L0 240Z" fill="rgba(255,255,255,.22)"/><text x="16" y="226" font-family="sans-serif" font-size="15" fill="rgba(255,255,255,.85)">${(name || '').slice(0, 22)}</text></svg>`;
  return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(svg);
}

function makeEntry(base, name, isDir, size = null, extOverride = '') {
  const ext = extOverride || (name.includes('.') ? name.split('.').pop().toLowerCase() : '');
  return {
    name, path: `${base.replace(/\/+$/, '')}/${name}`, type: isDir ? 'dir' : 'file', is_dir: isDir,
    size, mtime: NOW - ((name.length * 971) % 86400), mode: isDir ? 'drwxrwxrwx' : '-rw-rw-rw-',
    uid: 99, gid: 100, hidden: name.startsWith('.'), ext, link_target: null, broken: false,
  };
}

function sampleItems(base) {
  return [
    makeEntry(base, '2026 照片', true),
    makeEntry(base, '电影收藏', true),
    makeEntry(base, '备份', true),
    makeEntry(base, 'README.md', false, 2840),
    makeEntry(base, '旅行日记.txt', false, 128220),
    makeEntry(base, '海边日落.jpg', false, 4839201),
    makeEntry(base, 'family-photo.png', false, 2310021),
    makeEntry(base, '演示视频.mp4', false, 1288490188),
    makeEntry(base, '音乐合集.flac', false, 58392011),
    makeEntry(base, '数据归档.zip', false, 983920110),
    makeEntry(base, '2026-10-备份.tar.gz', false, 1983920110),
    makeEntry(base, '合同扫描.pdf', false, 1283920),
    makeEntry(base, 'notes.log', false, 92833),
  ];
}

function listingFor(path) {
  const real = (M.files || {})[path];
  if (real) return real;
  const base = path.replace(/\/+$/, '');
  const items = sampleItems(base);
  const storage = M.storage || {};
  return {
    path: base,
    parent: base.split('/').length > 3 ? base.replace(/\/[^/]+$/, '') : (base.includes('/mnt/') ? '/mnt/user' : null),
    root: base.startsWith('/mnt/user') ? '/mnt/user' : (base.startsWith('/boot') ? '/boot' : '/mnt/cache'),
    writable: !base.startsWith('/boot'),
    free: storage.array?.free || 1186316541952,
    total: storage.array?.total || 7997666942976,
    items,
    truncated: false,
    count: items.length,
  };
}

function statFor(path) {
  if (path === M['files.stat']?.path) return { ...M['files.stat'] };
  const name = path.split('/').pop();
  const isDir = !name.includes('.');
  return {
    name, path, type: isDir ? 'dir' : 'file', is_dir: isDir,
    size: isDir ? null : 4839201, mtime: NOW - 3600, mode: isDir ? 'drwxrwxrwx' : '-rw-rw-rw-',
    uid: 99, gid: 100, hidden: false, ext: isDir ? '' : name.split('.').pop(),
    link_target: null, broken: false, root: '/mnt/user', mime: isDir ? '' : 'application/octet-stream',
    realpath: path,
  };
}

function previewFor(path) {
  const ext = (path.split('.').pop() || '').toLowerCase();
  const base = {
    name: path.split('/').pop(), path, size: 4839201, mime: 'application/octet-stream', ext,
  };
  if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) {
    return { ...base, kind: 'image', mime: 'image/jpeg', width: 320, height: 240 };
  }
  if (['mp4', 'mkv', 'mov', 'webm'].includes(ext)) return { ...base, kind: 'video', mime: 'video/mp4' };
  if (['mp3', 'flac', 'wav'].includes(ext)) return { ...base, kind: 'audio', mime: 'audio/mpeg' };
  if (ext === 'pdf') return { ...base, kind: 'pdf', mime: 'application/pdf' };
  if (['zip', 'tar', 'gz'].includes(ext)) {
    return {
      ...base, kind: 'archive', mime: 'application/zip', entry_count: 4,
      entries: [
        { name: 'photos/', size: 0 },
        { name: 'photos/2026-01.jpg', size: 2938401 },
        { name: 'photos/2026-02.jpg', size: 1839201 },
        { name: 'readme.txt', size: 1200 },
      ],
    };
  }
  if (['txt', 'md', 'log', 'json', 'yml', 'yaml'].includes(ext)) {
    return {
      ...base, kind: 'text', encoding: 'UTF-8', truncated: false,
      content: '# TankNAS 示例文本\n\n这是一个用于界面预览的文本文件。\n\n- 支持 UTF-8 / GB18030\n- 支持行内预览\n- 大文件会截断显示\n\n> 文件管理、预览与上传都由 NAS 本地处理。\n',
    };
  }
  return { ...base, kind: 'binary' };
}

function mockJob(type) {
  const id = `mock-${type}`;
  return {
    id, type, title: type === 'zip' ? '压缩 1 项' : `${type} 任务`,
    status: 'running', progress: 10, total: 20, done: 2,
    created: NOW, updated: NOW, started: NOW - 2, finished: null,
    message: '处理中', error: null, result: null,
  };
}

// --- downloads center mock (preview only) ---
const DL_DIR = '/mnt/cache/tanknas/downloads';
let dlSeq = 0;
function mockDlEntry(over = {}) {
  dlSeq += 1;
  const base = {
    id: `mock-dl-${dlSeq}`,
    kind: 'files',
    name: `示例下载-${dlSeq}.zip`,
    title: '压缩包',
    source: '/mnt/user',
    count: 3,
    bytes: 12582912,
    size: 1048576 * 25,
    status: 'queued',
    progress: 0,
    message: '等待打包',
    file: null,
    sig: `sig-${dlSeq}`,
    auto: 1,
    params: { paths: ['/mnt/user/demo'] },
    created: NOW - dlSeq * 60,
    finished: null,
    expires: NOW + 86400,
    downloaded: 0,
    last_download: 0,
    error: null,
    available: false,
  };
  return { ...base, ...over };
}

function mockDownloadEntries() {
  return [
    mockDlEntry({ id: 'mock-dl-1', kind: 'camera', name: 'cam-2026-11-20.zip', title: '监控 2026-11-20', source: '监控录像', count: 12, bytes: 104857600, size: 0, status: 'running', progress: 42, message: '正在写入 42%', auto: 1, created: NOW - 120, expires: null }),
    mockDlEntry({ id: 'mock-dl-2', name: '2026照片.zip', title: '2026照片', source: '/mnt/user/照片', count: 128, bytes: 786432000, size: 734003200, status: 'done', progress: 100, message: '已完成', available: true, downloaded: 1, last_download: NOW - 300, created: NOW - 900, finished: NOW - 600, expires: NOW + 82400 }),
    mockDlEntry({ id: 'mock-dl-3', name: '旧备份.zip', title: '旧备份', source: '/mnt/user/备份', count: 7, bytes: 52428800, size: 52428800, status: 'done', progress: 100, message: '已完成', available: false, auto: 0, created: NOW - 90000, finished: NOW - 89900, expires: NOW - 1000 }),
    mockDlEntry({ id: 'mock-dl-4', name: '电影收藏.zip', title: '电影收藏', source: '/mnt/user/电影收藏', count: 42, bytes: 2147483648, size: 0, status: 'error', progress: 36, message: '磁盘空间不足', error: '写入 /mnt/cache 失败：No space left on device', auto: 1, created: NOW - 3600 }),
    mockDlEntry({ id: 'mock-dl-5', name: '多选压缩.zip', title: '多选压缩', source: '多选', count: 5, bytes: 41943040, size: 0, status: 'queued', progress: 0, message: '等待打包', auto: 1, created: NOW - 30 }),
  ];
}

function mockDownloadStats(entries) {
  return {
    count: entries.length,
    total_bytes: entries.reduce((n, e) => n + (e.size || 0), 0),
    active: entries.filter((e) => e.status === 'queued' || e.status === 'running').length,
    done: entries.filter((e) => e.status === 'done').length,
    available_bytes: entries.filter((e) => e.status === 'done' && e.available !== false).reduce((n, e) => n + (e.size || 0), 0),
  };
}

export async function get(action, params = {}) {
  switch (action) {
    case 'bootstrap': return M.bootstrap;
    case 'dashboard': return M.dashboard;
    case 'metrics': {
      const m = JSON.parse(JSON.stringify(M.metrics));
      const wobble = (Date.now() / 1000) % 20;
      m.cpu.usage = 18 + wobble * 0.9;
      m.cpu.per_core = [m.cpu.usage - 3, m.cpu.usage + 3];
      m.memory.used_pct = 41 + (wobble % 4);
      m.network.rx_rate = 240000 + wobble * 90000;
      m.network.tx_rate = 30000 + wobble * 12000;
      m.io.read_rate = 1200000 + wobble * 400000;
      m.io.write_rate = 380000 + wobble * 80000;
      return m;
    }
    case 'health': return M.dashboard.health;
    case 'storage': return M.storage;
    case 'users': return M.users;
    case 'system.info': return M['system.info'];
    case 'network': return M.network;
    case 'settings.get': return M['settings.get'];
    case 'notifications': return M.notifications;
    case 'tasks': return M.tasks;
    case 'tailscale.status': return M['tailscale.status'];
    case 'logs.syslog': return M['logs.syslog'];
    case 'logs.audit': return M['logs.audit'];
    case 'smart': return M.smart;
    case 'media.status': return M['media.status'];
    case 'media.albums': return M['media.albums'];
    case 'media.tree':
      return M['media.tree:' + params.parent] || M['media.tree'];
    case 'media.breadcrumb': return M['media.breadcrumb'];
    case 'media.folder': return M['media.folder'];
    case 'media.facets':
      return params.dir && String(params.dir).includes('wppbackup') ? M['media.facets.wppbackup'] : M['media.facets'];
    case 'media.items': {
      const key = params.dir && String(params.dir).includes('wppbackup') ? 'media.items.wppbackup' : 'media.items';
      const d = JSON.parse(JSON.stringify(M[key]));
      d.items = (d.items || []).slice(0, 120);
      return d;
    }
    case 'media.item': {
      const it = (M['media.items'].items || []).find((x) => x.path === params.path);
      return it || M['media.items'].items[0];
    }
    case 'docker.stats': return M['docker.stats'];
    case 'docker.list': {
      const d = JSON.parse(JSON.stringify(M['docker.list']));
      for (const c of d.containers || []) {
        c.stats = M['docker.stats'][c.id] || M['docker.stats'][c.name] || { cpu: '0.12%', mem_pct: '1.2%', mem: '48MiB / 3.7GiB' };
      }
      return d;
    }
    case 'docker.inspect': {
      const c = (M['docker.list'].containers || []).find((x) => x.name === params.id) || {};
      return {
        Id: c.id, Created: '2026-04-24T08:25:52Z', Config: { Image: c.image, Env: ['TZ=Asia/Shanghai', 'PATH=/usr/local/sbin:/usr/bin'], Labels: { 'net.unraid.docker.icon': '' }, Cmd: ['nginx', '-g', 'daemon off;'], Entrypoint: ['/docker-entrypoint.sh'] },
        State: { Status: c.state, StartedAt: '2026-10-31T20:00:00Z' },
        HostConfig: { RestartPolicy: { Name: c.restart_policy || 'no' }, NetworkMode: 'host' },
        NetworkSettings: { Networks: { host: {} } }, Mounts: [{ Type: 'bind', Source: '/mnt/user/appdata/bambu-nginx', Destination: '/etc/nginx/conf.d', RW: true }],
      };
    }
    case 'files.list': return listingFor(params.path);
    case 'files.roots': return { roots: M.bootstrap.roots };
    case 'files.preview': return previewFor(params.path);
    case 'files.stat': return statFor(params.path);
    case 'files.search': {
      const q = String(params.q || '').toLowerCase();
      const items = sampleItems((params.path || '/mnt/user').replace(/\/+$/, '')).filter((e) => e.name.toLowerCase().includes(q));
      return { path: params.path, query: q, items, truncated: false, count: items.length };
    }
    case 'downloads.list': {
      const entries = mockDownloadEntries();
      return { entries, stats: mockDownloadStats(entries), config: { ttl_hours: 24, max_gb: 20 }, disk: { free: 1186316541952, total: 7997666942976 } };
    }
    case 'downloads.status': return { entry: mockDownloadEntries().find((e) => e.id === params.id) || null };
    case 'downloads.download': return { ok: true, id: params.id };
    case 'jobs.status': {
      const j = { ...mockJob('zip'), id: params.id, status: 'done', progress: 100, done: 20, finished: NOW, message: '完成', result: { size: 1928374 } };
      return { job: j };
    }
    case 'jobs.list': return M['jobs.list'];
    default:
      if (M[action]) return M[action];
      throw new ApiError('mock: no data for ' + action, 'mock', 0);
  }
}

export async function post(action, data = {}) {
  if (action === 'files.upload') {
    if (data.phase === 'start') return { upload_id: 'mock-upload', target: `${data.dir}/${data.name}`, name: data.name, skip: false, chunk_size: 8388608 };
    if (data.phase === 'chunk') return { received: Number(data.offset || 0) + 1024, size: 1048576 };
    if (data.phase === 'finish') return { size: 1048576, name: 'mock.bin' };
    return { ok: true };
  }
  if (action === 'files.zip' || action === 'camera.zip') {
    const auto = String(data.auto) === '1' ? 1 : 0;
    const isCam = action === 'camera.zip';
    const name = isCam ? `cam-${data.date || 'today'}.zip` : (data.name || '打包下载.zip');
    const entry = mockDlEntry({
      name, title: name.replace(/\.zip$/, ''),
      source: isCam ? '监控录像' : (data.source || ''),
      kind: isCam ? 'camera' : 'files',
      auto, count: isCam ? 12 : 3, status: 'queued', message: '等待打包', progress: 0,
    });
    return {
      job: { ...mockJob('zip'), id: entry.id, result: { file: `${DL_DIR}/${name}`, size: entry.size, entries: entry.count, download_name: name, mode: data.mode || 'store' } },
      entry, reused: false,
      count: isCam ? entry.count : undefined,
      bytes: isCam ? entry.bytes : undefined,
    };
  }
  if (action === 'downloads.cancel') return { entry: mockDlEntry({ id: data.id, status: 'cancelled', message: '已取消', progress: 0 }), cancelled: true };
  if (action === 'downloads.delete') return { deleted: 1, freed: 734003200 };
  if (action === 'downloads.clear') return { cleared: 2, freed: 786432000, kept: 1 };
  if (action === 'downloads.retry') {
    const entry = mockDlEntry({ id: `mock-dl-retry-${Date.now().toString(36)}`, name: '重试打包.zip', status: 'queued', auto: 1 });
    return { entry, job: { ...mockJob('zip'), id: entry.id } };
  }
  if (['files.delete', 'files.copy', 'files.move', 'files.unzip', 'files.du', 'shares.refresh', 'media.scan', 'media.pregen'].includes(action)) {
    return { job: mockJob(action.replace('files.', '')) };
  }
  if (action === 'notifications.read') return { ok: true };
  if (action === 'settings.save') return { saved: true, chunk_size: Number(data.chunk_size) || 8388608, dl_ttl_hours: Number(data.dl_ttl_hours) || 24, dl_max_gb: Number(data.dl_max_gb) || 20 };
  if (action === 'dns.repair') return { repaired: false, resolvable: true, sample: '20.205.243.166 github.com' };
  if (action.startsWith('tailscale.')) return { ok: true, started: true, enabled: true };
  if (action.startsWith('docker.')) return { ok: true };
  if (action.startsWith('power.')) return { ok: true };
  return { ok: true };
}

export async function uploadFile(dir, file, opts = {}) {
  for (let p = 0; p <= 100; p += 20) {
    await new Promise((r) => setTimeout(r, 40));
    opts.onProgress?.((file.size * p) / 100, file.size, 1048576);
  }
  return { size: file.size, name: file.name };
}

export async function abortUpload() { return { ok: true }; }
export async function downloadBlob() { /* noop */ }
export function apiUrl(action, params = {}) {
  if (action === 'files.thumb') return thumbData(params.path ? params.path.split('/').pop() : 'image');
  if (action === 'media.poster') return thumbData(params.path ? params.path.split('/').pop() : 'video');
  if (action === 'files.raw') {
    const ext = String(params.path || '').split('.').pop().toLowerCase();
    if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) return thumbData('preview');
    return 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
  }
  return '#';
}
export const state = {
  get csrf() { return 'MOCK'; },
  get boot() { return M.bootstrap; },
};
export function setAuthLostHandler() { /* noop */ }
export async function loadBootstrap() { return M.bootstrap; }

export default { get, post, uploadFile, apiUrl, loadBootstrap, state, setAuthLostHandler, downloadBlob, abortUpload };
