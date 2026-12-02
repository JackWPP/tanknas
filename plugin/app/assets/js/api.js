// Thin API client for the TankNAS PHP backend.

const BASE = 'api.php';

export class ApiError extends Error {
  constructor(message, code = 'error', status = 0) {
    super(message);
    this.name = 'ApiError';
    this.code = code;
    this.status = status;
  }
}

export class AuthError extends Error {
  constructor(message = '登录已过期') {
    super(message);
    this.name = 'AuthError';
  }
}

let csrf = '';
let boot = null;
let authLostHandler = null;

export const state = {
  get csrf() { return csrf; },
  get boot() { return boot; },
};

export function setAuthLostHandler(fn) { authLostHandler = fn; }

function authLost() {
  if (authLostHandler) authLostHandler();
  throw new AuthError();
}

function buildUrl(action, params = {}) {
  const q = new URLSearchParams({ action });
  for (const [k, v] of Object.entries(params || {})) {
    if (v === undefined || v === null) continue;
    q.set(k, String(v));
  }
  return `${BASE}?${q.toString()}`;
}

async function parseResponse(res) {
  if (res.redirected || /\/login(\?|$)/.test(res.url || '')) {
    authLost();
  }
  const ctype = (res.headers.get('content-type') || '').toLowerCase();
  const text = await res.text();
  if (ctype.includes('text/html')) {
    authLost();
  }
  if (!text.trim()) {
    throw new ApiError('请求被拒绝：登录会话或 CSRF 令牌已失效', 'empty', res.status);
  }
  let j;
  try {
    j = JSON.parse(text);
  } catch {
    throw new ApiError('服务器返回了无法解析的数据', 'bad_json', res.status);
  }
  if (!j.ok) {
    const err = j.error || {};
    if (res.status === 401) authLost();
    throw new ApiError(err.message || '请求失败', err.code || 'error', res.status);
  }
  return j.data;
}

async function timedFetch(url, init, ms) {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), ms);
  try {
    return await fetch(url, { ...init, signal: ctrl.signal, credentials: 'same-origin' });
  } catch (e) {
    if (e.name === 'AbortError') throw new ApiError('请求超时', 'timeout', 0);
    throw new ApiError('网络连接失败', 'network', 0);
  } finally {
    clearTimeout(timer);
  }
}

export async function loadBootstrap() {
  const data = await get('bootstrap');
  boot = data;
  csrf = data.csrf || '';
  return data;
}

export async function get(action, params = {}, timeout = 60000, opts = {}) {
  const res = await timedFetch(buildUrl(action, params), {
    method: 'GET',
    headers: { Accept: 'application/json', 'X-Requested-With': 'TankNAS' },
    // 'no-cache' 会让浏览器带上 If-None-Match 复验，命中 304 时用本地副本
    cache: opts.cache || 'no-store',
  }, timeout);
  return parseResponse(res);
}

export async function post(action, data = {}, timeout = 90000) {
  const attempt = async () => {
    const body = new URLSearchParams({ csrf_token: csrf });
    for (const [k, v] of Object.entries(data || {})) {
      if (v === undefined || v === null) continue;
      body.set(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
    }
    const res = await timedFetch(buildUrl(action), {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8',
        'X-TN-CSRF': csrf,
        'X-Requested-With': 'TankNAS',
      },
      body: body.toString(),
      cache: 'no-store',
    }, timeout);
    return parseResponse(res);
  };
  try {
    return await attempt();
  } catch (e) {
    if (e instanceof ApiError && e.code === 'empty') {
      await loadBootstrap().catch(() => {});
      return attempt();
    }
    throw e;
  }
}

export function apiUrl(action, params = {}) {
  return buildUrl(action, params);
}

const CHUNK_FALLBACK = 1536 * 1024;

async function chunkRequest(form, timeout = 300000) {
  const res = await timedFetch(buildUrl('files.upload'), {
    method: 'POST',
    headers: { 'X-TN-CSRF': csrf, 'X-Requested-With': 'TankNAS', Accept: 'application/json' },
    body: form,
  }, timeout);
  return parseResponse(res);
}

/**
 * Chunked upload with per-chunk retry.
 * @returns {Promise<{skipped?:boolean,path?:string,size?:number,name?:string}>}
 */
export async function uploadFile(dir, file, opts = {}) {
  const conflict = opts.conflict || 'rename';
  const onProgress = opts.onProgress || (() => {});
  const signal = opts.signal;
  const keepOnAbort = !!opts.keepOnAbort;
  let start;
  let offset = 0;
  if (opts.uploadId) {
    const st = await get('files.upload.status', { upload_id: opts.uploadId });
    if (Number(st.size) !== Number(file.size)) throw new ApiError('文件大小已变化，无法续传', 'resume');
    start = { upload_id: opts.uploadId, target: st.target, name: st.name, size: st.size };
    offset = Math.max(0, Math.min(Number(st.received) || 0, file.size));
    opts.onStart?.(start);
  } else {
    start = await post('files.upload', {
      phase: 'start',
      dir,
      name: file.name,
      size: file.size,
      mtime: Math.floor((file.lastModified || Date.now()) / 1000),
      conflict,
    });
    if (start.skip) return { skipped: true, name: file.name };
    opts.onStart?.(start);
  }
  if (signal?.aborted) {
    if (!keepOnAbort) await post('files.upload', { phase: 'abort', upload_id: start.upload_id }).catch(() => {});
    throw new ApiError('已暂停', 'paused');
  }
  let chunk = Math.min(state.boot?.chunk_size || CHUNK_FALLBACK, 8 * 1024 * 1024);
  if (!chunk || chunk < 64 * 1024) chunk = CHUNK_FALLBACK;
  let speedStart = performance.now();
  const baseOffset = offset;
  try {
    if (offset > 0) onProgress(offset, file.size, 0);
    while (offset < file.size) {
      if (signal?.aborted) throw new ApiError('已暂停', 'paused');
      const end = Math.min(offset + chunk, file.size);
      const blob = file.slice(offset, end, 'application/octet-stream');
      let lastErr = null;
      for (let retry = 0; retry < 4; retry++) {
        const form = new FormData();
        form.append('csrf_token', csrf);
        form.append('phase', 'chunk');
        form.append('upload_id', start.upload_id);
        form.append('offset', String(offset));
        form.append('chunk', blob, 'chunk');
        try {
          const r = await chunkRequest(form, 300000);
          offset = r.received;
          lastErr = null;
          break;
        } catch (e) {
          lastErr = e;
          if (e.code === 'empty' || e.code === 'network' || e.code === 'timeout') {
            await new Promise((r) => setTimeout(r, 500 * (retry + 1)));
            continue;
          }
          throw e;
        }
      }
      if (lastErr) throw lastErr;
      const elapsed = Math.max(0.2, (performance.now() - speedStart) / 1000);
      const speed = (offset - baseOffset) / elapsed;
      onProgress(offset, file.size, speed);
    }
    const fin = await post('files.upload', { phase: 'finish', upload_id: start.upload_id });
    onProgress(file.size, file.size, 0, true);
    return fin;
  } catch (e) {
    if (!keepOnAbort || !signal?.aborted) {
      await post('files.upload', { phase: 'abort', upload_id: start.upload_id }).catch(() => {});
    }
    throw e;
  }
}

export async function abortUpload(uploadId) {
  return post('files.upload', { phase: 'abort', upload_id: uploadId });
}

export async function downloadBlob(action, params, filename) {
  const res = await timedFetch(buildUrl(action, params), { method: 'GET', headers: { Accept: '*/*' } }, 300000);
  if (!res.ok) throw new ApiError('下载失败', 'download', res.status);
  const blob = await res.blob();
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = filename || 'download';
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(a.href), 30000);
}

export default { get, post, uploadFile, apiUrl, loadBootstrap, state, setAuthLostHandler, downloadBlob, abortUpload };
