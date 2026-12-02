#!/usr/bin/env python3
"""
按需转码服务 —— 跑在开发机（192.168.31.197）

NAS 在播放录像时把「文件绝对路径」交给这里；本服务用 SFTP 把该片段取到本地，
再用 ffmpeg 转成 H.264 的 fragmented MP4 流给调用方，实现边转边播。

    GET /health                        -> {"ok":true,"active":N}
    GET /tc?path=/mnt/camera/...&t=0&q=1080  -> video/mp4 流

为什么用 SFTP 而不是 HTTP：
  Unraid 的 nginx 对 /plugins/ 一律走 auth_request，开发机没有登录态会被 302 到
  /login。要在 nginx 层开口子得改配置并 reload（需要 root）。而 SFTP 凭证本来就有，
  链路也验证过，改动面最小。

设计要点：
  - 只依赖标准库 + paramiko（仓库里已在用）
  - MP4 的 moov 在文件尾部，ffmpeg 需要可寻址输入，所以先落盘再转码
  - 最近用过的片段在本地缓存（最多 2 个），拖动进度条重转时不用重新下载
  - 并发上限 2：4K 单路要吃 5~6 核
"""
from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
import threading
import time
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT = int(os.environ.get("TC_PORT", "8091"))
FFMPEG = os.environ.get("TC_FFMPEG") or shutil.which("ffmpeg") or "/usr/bin/ffmpeg"
MAX_CONC = int(os.environ.get("TC_MAX_CONC", "2"))
CACHE_DIR = os.environ.get("TC_CACHE_DIR", "/tmp/tanknas-tc")
CACHE_MAX = int(os.environ.get("TC_CACHE_MAX", "2"))
CACHE_TTL = int(os.environ.get("TC_CACHE_TTL", "1800"))
PATH_PREFIX = os.environ.get("TC_PATH_PREFIX", "/mnt/camera/")
ENV_FILE = os.environ.get("TC_NAS_ENV", "/home/xgx/nass/tools/.nas.env")

_lock = threading.Lock()
_active = 0
_hw_ok: bool | None = None   # 硬件编解码是否可用（启动时探测一次）
_cache: list[tuple[str, float]] = []   # [(local_path, ts)]


def load_nas_env() -> dict[str, str]:
    env: dict[str, str] = {}
    try:
        with open(ENV_FILE, encoding="utf-8") as fh:
            for line in fh:
                line = line.strip()
                if line and not line.startswith("#") and "=" in line:
                    k, v = line.split("=", 1)
                    env[k.strip()] = v.strip()
    except OSError:
        pass
    return env


def hw_available() -> bool:
    """探测 hevc_cuvid + h264_nvenc 是否可用（V100 的 NVENC 实测可用）。"""
    global _hw_ok
    if _hw_ok is not None:
        return _hw_ok
    try:
        r = subprocess.run(
            [FFMPEG, "-hide_banner", "-loglevel", "error", "-f", "lavfi",
             "-i", "testsrc=size=320x240:rate=5", "-t", "1",
             "-c:v", "h264_nvenc", "-f", "null", "-"],
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=20,
        )
        _hw_ok = (r.returncode == 0)
    except Exception:  # noqa: BLE001
        _hw_ok = False
    sys.stderr.write(f"[tc] hardware encode: {'yes' if _hw_ok else 'no'}\n")
    return _hw_ok


def take_slot() -> bool:
    global _active
    with _lock:
        if _active >= MAX_CONC:
            return False
        _active += 1
        return True


def free_slot() -> None:
    global _active
    with _lock:
        _active = max(0, _active - 1)


def cache_lookup(remote: str) -> str | None:
    now = time.time()
    for i, (local, ts) in enumerate(_cache):
        if local.endswith(_cache_name(remote)) and now - ts < CACHE_TTL and os.path.isfile(local):
            _cache[i] = (local, now)
            return local
    return None


def _cache_name(remote: str) -> str:
    return str(abs(hash(remote)))


def cache_put(remote: str, local: str) -> None:
    _cache.append((local, time.time()))
    os.utime(local, None)
    # 只保留最近 N 个
    while len(_cache) > CACHE_MAX:
        old, _ = _cache.pop(0)
        try:
            if os.path.isfile(old) and old != local:
                os.unlink(old)
        except OSError:
            pass


def fetch(remote: str) -> str | None:
    """SFTP 取文件到本地缓存，返回本地路径。"""
    hit = cache_lookup(remote)
    if hit:
        return hit
    env = load_nas_env()
    host = env.get("NAS_HOST", "192.168.31.99")
    user = env.get("NAS_USER", "root")
    pwd = env.get("NAS_PASS", "")
    port = int(env.get("NAS_PORT", "22"))
    os.makedirs(CACHE_DIR, exist_ok=True)
    local = os.path.join(CACHE_DIR, _cache_name(remote) + ".mp4")
    tmp = local + ".part"
    try:
        import paramiko
    except ImportError:
        sys.stderr.write("[tc] paramiko 缺失\n")
        return None
    try:
        cli = paramiko.SSHClient()
        cli.set_missing_host_key_policy(paramiko.AutoAddPolicy())
        cli.connect(host, port, user, pwd, timeout=10, banner_timeout=15, auth_timeout=15,
                    look_for_keys=False, allow_agent=False)
        sftp = cli.open_sftp()
        sftp.get(remote, tmp)
        sftp.close()
        cli.close()
        os.replace(tmp, local)
        cache_put(remote, local)
        return local
    except Exception as exc:  # noqa: BLE001
        sys.stderr.write(f"[tc] fetch failed {remote}: {exc}\n")
        try:
            os.unlink(tmp)
        except OSError:
            pass
        return None


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.0"
    server_version = "tanknas-tc/1.1"

    def log_message(self, fmt: str, *args) -> None:
        sys.stderr.write("[tc] " + (fmt % args) + "\n")

    def _json(self, obj: dict, code: int = 200) -> None:
        body = json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self) -> None:
        u = urllib.parse.urlparse(self.path)
        q = urllib.parse.parse_qs(u.query)

        if u.path == "/health":
            return self._json({"ok": True, "active": _active, "max": MAX_CONC})

        if u.path != "/tc":
            return self._json({"ok": False, "error": "not_found"}, 404)

        remote = (q.get("path") or [""])[0]
        if not remote.startswith(PATH_PREFIX):
            return self._json({"ok": False, "error": "bad_path"}, 400)

        try:
            offset = max(0.0, float((q.get("t") or ["0"])[0]))
        except ValueError:
            offset = 0.0
        try:
            height = int((q.get("q") or ["1080"])[0])
        except ValueError:
            height = 1080
        height = max(360, min(2160, height))

        if not take_slot():
            return self._json({"ok": False, "error": "busy", "max": MAX_CONC}, 503)

        proc = None
        try:
            local = fetch(remote)
            if not local:
                self._json({"ok": False, "error": "fetch_failed"}, 502)
                return

            cmd = [FFMPEG, "-nostdin", "-hide_banner", "-loglevel", "error"]
            if offset > 0:
                cmd += ["-ss", f"{offset:.3f}"]
            if hw_available():
                # 硬件解 HEVC + NVENC 编码：实测两路合计仅 0.21 核
                cmd += ["-c:v", "hevc_cuvid", "-i", local,
                        "-c:v", "h264_nvenc", "-preset", "p4", "-b:v", "2500k",
                        "-vf", f"scale=-2:{height}"]
            else:
                cmd += ["-i", local,
                        "-c:v", "libx264", "-preset", "veryfast", "-crf", "24",
                        "-vf", f"scale=-2:{height}"]
            cmd += [
                "-c:a", "aac", "-b:a", "64k",
                "-movflags", "frag_keyframe+empty_moov+default_base_moof",
                "-f", "mp4", "-",
            ]
            proc = subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
            self.send_response(200)
            self.send_header("Content-Type", "video/mp4")
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            assert proc.stdout is not None
            while True:
                chunk = proc.stdout.read(65536)
                if not chunk:
                    break
                self.wfile.write(chunk)
        except (BrokenPipeError, ConnectionResetError):
            pass
        finally:
            if proc and proc.poll() is None:
                proc.kill()
            free_slot()


def main() -> None:
    os.makedirs(CACHE_DIR, exist_ok=True)
    srv = ThreadingHTTPServer(("0.0.0.0", PORT), Handler)
    srv.daemon_threads = True
    print(f"tanknas transcode service on :{PORT}  ffmpeg={FFMPEG} max_conc={MAX_CONC} cache={CACHE_DIR}",
          flush=True)
    try:
        srv.serve_forever()
    except KeyboardInterrupt:
        pass


if __name__ == "__main__":
    main()
