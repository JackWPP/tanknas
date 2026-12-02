// Formatting helpers shared by all pages.

export function fmtBytes(n, digits = 1) {
  if (n === null || n === undefined || Number.isNaN(Number(n))) return '—';
  const v = Number(n);
  if (!v) return '0 B';
  const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
  let i = 0;
  let x = Math.abs(v);
  while (x >= 1024 && i < units.length - 1) { x /= 1024; i++; }
  const shown = i === 0 ? Math.round(x).toString() : x.toFixed(digits);
  return `${v < 0 ? '-' : ''}${shown} ${units[i]}`;
}

export const fmtRate = (n) => `${fmtBytes(n)}/s`;

export function fmtPct(n, digits = 0) {
  if (n === null || n === undefined || Number.isNaN(Number(n))) return '—';
  const v = Number(n);
  return `${v.toFixed(digits)}%`;
}

export function fmtUptime(sec) {
  sec = Math.max(0, Number(sec) || 0);
  const d = Math.floor(sec / 86400);
  const h = Math.floor((sec % 86400) / 3600);
  const m = Math.floor((sec % 3600) / 60);
  if (d > 0) return `${d} 天 ${h} 小时`;
  if (h > 0) return `${h} 小时 ${m} 分`;
  return `${m} 分钟`;
}

export function fmtDuration(sec) {
  sec = Math.max(0, Number(sec) || 0);
  if (sec < 60) return `${Math.round(sec)} 秒`;
  const m = Math.floor(sec / 60);
  if (m < 60) return `${m} 分 ${Math.round(sec % 60)} 秒`;
  return fmtUptime(sec);
}

const pad = (n) => String(n).padStart(2, '0');

export function toDate(v) {
  if (!v) return null;
  if (v instanceof Date) return v;
  if (typeof v === 'number') return new Date(v * (v < 1e12 ? 1000 : 1));
  const d = new Date(v);
  return Number.isNaN(d.getTime()) ? null : d;
}

export function fmtDateTime(v) {
  const d = toDate(v);
  if (!d) return '—';
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export function fmtTime(v) {
  const d = toDate(v);
  if (!d) return '—';
  return `${pad(d.getHours())}:${pad(d.getMinutes())}:${pad(d.getSeconds())}`;
}

export function fmtDate(v) {
  const d = toDate(v);
  if (!d) return '—';
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

export function relTime(v) {
  const d = toDate(v);
  if (!d) return '—';
  const diff = Date.now() - d.getTime();
  if (diff < 0) {
    const ahead = -diff;
    if (ahead < 60e3) return '即将';
    if (ahead < 3600e3) return `${Math.floor(ahead / 60e3)} 分钟后`;
    if (ahead < 86400e3) return `${Math.floor(ahead / 3600e3)} 小时后`;
    return fmtDateTime(d);
  }
  if (diff < 45e3) return '刚刚';
  if (diff < 3600e3) return `${Math.floor(diff / 60e3)} 分钟前`;
  if (diff < 86400e3) return `${Math.floor(diff / 3600e3)} 小时前`;
  if (diff < 7 * 86400e3) return `${Math.floor(diff / 86400e3)} 天前`;
  return fmtDate(d);
}

export function fmtNumber(n) {
  return Number(n || 0).toLocaleString('zh-CN');
}

export function clamp(n, min, max) {
  return Math.min(max, Math.max(min, n));
}

const IMAGE = new Set(['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp', 'avif', 'heic', 'heif', 'tiff', 'svg']);
const VIDEO = new Set(['mp4', 'm4v', 'mov', 'mkv', 'webm', 'avi', 'ts', 'flv', 'wmv', 'mpg', 'mpeg', 'rmvb']);
const AUDIO = new Set(['mp3', 'flac', 'wav', 'aac', 'm4a', 'ogg', 'opus', 'wma', 'ape', 'alac']);
const ARCHIVE = new Set(['zip', 'tar', 'gz', 'tgz', 'bz2', 'tbz', 'xz', 'txz', '7z', 'rar', 'iso']);
const TEXT = new Set(['txt', 'md', 'log', 'ini', 'cfg', 'conf', 'json', 'xml', 'csv', 'tsv', 'yml', 'yaml', 'nfo', 'srt', 'ass', 'vtt']);
const CODE = new Set(['php', 'js', 'mjs', 'ts', 'css', 'html', 'htm', 'sh', 'bash', 'py', 'c', 'h', 'cpp', 'go', 'rs', 'sql', 'toml', 'java', 'rb']);
const RAW = new Set(['nef', 'cr2', 'cr3', 'arw', 'dng', 'orf', 'rw2', 'raf', 'srw']);
const DOC = new Set(['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'epub', 'mobi']);

export function extOf(name) {
  const i = String(name).lastIndexOf('.');
  return i > 0 ? String(name).slice(i + 1).toLowerCase() : '';
}

export function fileKind(name, isDir = false) {
  if (isDir) return { cls: 'dir', icon: 'folder', label: '文件夹' };
  const e = extOf(name);
  if (RAW.has(e)) return { cls: 'raw', icon: 'image', label: 'RAW' };
  if (IMAGE.has(e)) return { cls: 'img', icon: 'image', label: '图片' };
  if (VIDEO.has(e)) return { cls: 'vid', icon: 'film', label: '视频' };
  if (AUDIO.has(e)) return { cls: 'aud', icon: 'music', label: '音频' };
  if (ARCHIVE.has(e)) return { cls: 'arc', icon: 'archive', label: '压缩包' };
  if (e === 'pdf') return { cls: 'pdf', icon: 'file-text', label: 'PDF' };
  if (CODE.has(e)) return { cls: 'txt', icon: 'code', label: '代码' };
  if (TEXT.has(e)) return { cls: 'txt', icon: 'file-text', label: '文本' };
  if (DOC.has(e)) return { cls: 'txt', icon: 'file-text', label: '文档' };
  return { cls: '', icon: 'file', label: '文件' };
}

export function isPreviewableImage(name) {
  return IMAGE.has(extOf(name)) && extOf(name) !== 'svg';
}

export function isRaw(name) {
  return RAW.has(extOf(name));
}

export function isThumbable(name, isDir = false) {
  if (isDir) return false;
  const e = extOf(name);
  return isPreviewableImage(name) || RAW.has(e);
}

export function joinPath(dir, name) {
  return `${String(dir).replace(/\/+$/, '')}/${name}`;
}

export function parentOf(path) {
  const p = String(path).replace(/\/+$/, '');
  const i = p.lastIndexOf('/');
  return i <= 0 ? '/' : p.slice(0, i);
}

export function basename(path) {
  const p = String(path).replace(/\/+$/, '');
  return p.slice(p.lastIndexOf('/') + 1) || '/';
}

export function bytesToGb(n) {
  return Number(n || 0) / (1024 ** 3);
}
