#!/usr/bin/env python3
"""TankNAS 下载中心 E2E 验收（施工契约 .tmp/downloads-contract.md §7）。

覆盖：files.zip(auto=1) 后台打包 → downloads.list 轮询 → Entry 字段
      → downloads.download(PK/Range/HEAD) + python zipfile 结构校验
      → 去重(reused) → force=1 → downloads.delete(条目+文件)
      → downloads.cancel / downloads.retry → 活动项 delete
      → settings.save dl_ttl_hours 生效与 clamp → downloads.clear
      → camera.zip 参数校验 → jobs.download 旧接口兼容 → 清理沙箱

前置：
    bash tools/deploy.sh                       # 部署新版本到 NAS
    python3 tools/tunnel.py 18080              # 另开终端，保持隧道

用法：
    python3 tools/test_downloads.py
    TN_BASE=http://127.0.0.1:18080/plugins/tanknas/api.php python3 tools/test_downloads.py

环境变量：
    TN_BASE               API 入口（默认隧道 18080）
    TN_DL_TIMEOUT         打包任务轮询超时秒数（默认 300）
    TN_KEEP=1             失败时保留现场（成功仍会清理）
    TN_DL_CLEAN_ON_FAIL=1 失败时也清理现场

退出码：0 全部通过 / 1 断言失败 / 2 downloads API 未部署。
"""
from __future__ import annotations

import hashlib
import io
import json
import os
import re
import secrets
import sys
import time
import traceback
import zipfile

import requests

BASE = os.environ.get("TN_BASE", "http://127.0.0.1:18080/plugins/tanknas/api.php")
# 契约 §7：独立沙箱，不和旧 test_api.py 的 tanknas-selftest 冲突
SANDBOX = "/mnt/user/appdata/tanknas-selftest-dl"
SRC = SANDBOX + "/src"
SB_NAME = "tanknas-selftest-dl"
NAME_PREFIX = "selftest-dl-"
ZIP1_NAME = NAME_PREFIX + "folder.zip"
TIMEOUT = float(os.environ.get("TN_DL_TIMEOUT", "300"))
KEEP = os.environ.get("TN_KEEP", "") == "1"
CLEAN_ON_FAIL = os.environ.get("TN_DL_CLEAN_ON_FAIL", "") == "1"

TERMINAL = ("done", "error", "cancelled")

STEPS: list[str] = []
WARNINGS: list[str] = []
CLEANED = False
# 测试前快照：注册表已有条目 id 与 ZIP 缓存目录里已有文件，用于结束时残留/孤儿包检查
PRE_ENTRY_IDS: set[str] = set()
ZIP_DIR = ""
PRE_ZIPS: set[str] = set()


# --------------------------------------------------------------------------- #
# 断言 / 输出
# --------------------------------------------------------------------------- #
def check(cond, msg: str, **ctx) -> None:
    """断言失败时打印完整上下文（响应体、Entry、job 等），便于直接定位契约偏差。"""
    if cond:
        return
    text = msg
    if ctx:
        text += "\n--- 上下文 ---"
        for key, val in ctx.items():
            try:
                dumped = json.dumps(val, ensure_ascii=False, default=str, indent=2)
            except Exception:  # noqa: BLE001
                dumped = repr(val)
            text += f"\n[{key}] {dumped[:3000]}"
    raise AssertionError(text)


def step(title: str) -> None:
    STEPS.append(title)
    print(f"\n[{len(STEPS):02d}] {title}", flush=True)


def warn(msg: str) -> None:
    WARNINGS.append(msg)
    print("  WARN:", msg, flush=True)


def jdump(obj, limit: int = 1200) -> str:
    try:
        return json.dumps(obj, ensure_ascii=False, default=str)[:limit]
    except Exception:  # noqa: BLE001
        return repr(obj)[:limit]


def as_int(val, default: int = -1) -> int:
    try:
        return int(val)
    except (TypeError, ValueError):
        return default


# --------------------------------------------------------------------------- #
# API 客户端
# --------------------------------------------------------------------------- #
class ApiError(AssertionError):
    pass


class NotDeployed(RuntimeError):
    pass


class Api:
    """与 tools/test_api.py 同风格；POST 同时带 csrf_token 表单字段和 X-TN-CSRF 头。"""

    def __init__(self) -> None:
        self.s = requests.Session()
        self.csrf = ""
        self.version = ""

    def request(self, method: str, action: str, params=None, data=None, files=None,
                headers=None, timeout: float = 120, stream: bool = False):
        query = {"action": action}
        if params:
            query.update({k: str(v) for k, v in params.items()})
        hdrs = {"Accept": "application/json, */*"}
        hdrs.update(headers or {})
        body = None
        if data is not None:
            body = {k: (v if isinstance(v, str) else str(v)) for k, v in data.items()}
            if self.csrf:
                body["csrf_token"] = self.csrf
                hdrs["X-TN-CSRF"] = self.csrf
        return self.s.request(method, BASE, params=query, data=body, files=files,
                              headers=hdrs, timeout=timeout, stream=stream)

    # --- 便捷封装 -------------------------------------------------------- #
    def get(self, action: str, **params):
        return self._parse(self.request("GET", action, params=params))

    def post(self, action: str, **data):
        return self._parse(self.request("POST", action, data=data))

    def post_files(self, action: str, files, **data):
        return self._parse(self.request("POST", action, data=data, files=files, timeout=300))

    def open(self, action: str, headers=None, method: str = "GET", timeout: float = 180, **params):
        """流式响应（下载类接口），返回 requests.Response 由调用方消费。"""
        return self.request(method, action, params=params, headers=headers, timeout=timeout, stream=True)

    def get_response(self, action: str, **params):
        return self.request("GET", action, params=params)

    def post_response(self, action: str, **data):
        """POST 但返回原始 Response（用于断言错误路径）。"""
        return self.request("POST", action, data=data)

    def _parse(self, r):
        ctype = r.headers.get("content-type", "")
        if "application/json" not in ctype:
            raise ApiError(f"非 JSON 响应 HTTP {r.status_code} content-type={ctype!r} body={r.text[:400]!r}")
        try:
            j = r.json()
        except Exception as exc:  # noqa: BLE001
            raise ApiError(f"JSON 解析失败 HTTP {r.status_code}: {exc}: {r.text[:400]!r}") from exc
        if not j.get("ok"):
            raise ApiError(f"API 失败 HTTP {r.status_code}: {jdump(j, 800)}")
        return j.get("data")


def expect_api_error(r, label: str, expect_status=None, expect_code=None, expect_msg=None) -> dict:
    """断言一个 JSON 错误响应（ok=false），返回 error 对象。"""
    ctype = r.headers.get("content-type", "")
    check("application/json" in ctype,
          f"{label}: 期望 JSON 错误响应，实际 HTTP {r.status_code} content-type={ctype!r} body={r.text[:400]!r}")
    try:
        j = r.json()
    except Exception as exc:  # noqa: BLE001
        raise AssertionError(f"{label}: 错误响应不是合法 JSON: {exc}: {r.text[:400]!r}") from exc
    check(j.get("ok") is False, f"{label}: 期望 ok=false，实际 {jdump(j, 600)}")
    err = j.get("error") or {}
    if expect_status is not None:
        check(r.status_code == expect_status,
              f"{label}: HTTP 状态期望 {expect_status}，实际 {r.status_code}，error={jdump(err, 400)}")
    if expect_code is not None:
        check(err.get("code") == expect_code,
              f"{label}: 错误码期望 {expect_code!r}，实际 {err.get('code')!r}，error={jdump(err, 400)}")
    if expect_msg is not None:
        check(expect_msg in str(err.get("message") or ""),
              f"{label}: 错误信息应包含 {expect_msg!r}，实际 {jdump(err, 400)}")
    return err


# --------------------------------------------------------------------------- #
# 注册表 / 任务辅助
# --------------------------------------------------------------------------- #
def list_downloads(api: Api, limit: int = 200) -> dict:
    data = api.get("downloads.list", limit=str(limit))
    check(isinstance(data, dict) and isinstance(data.get("entries"), list),
          "downloads.list 结构错误：缺少 entries 数组", resp=data)
    return data


def find_entry(entries, eid: str):
    for entry in entries:
        if entry.get("id") == eid:
            return entry
    return None


def job_of(api: Api, job_id: str):
    try:
        return api.get("jobs.status", id=job_id).get("job")
    except Exception:  # noqa: BLE001
        return None


def wait_job(api: Api, job_id: str, timeout: float = 180) -> dict:
    deadline = time.time() + timeout
    last = None
    while time.time() < deadline:
        job = job_of(api, job_id)
        if job:
            last = job
            if job.get("status") in TERMINAL:
                return job
        time.sleep(0.4)
    raise AssertionError(f"job {job_id} 超时（{timeout:.0f}s）: {jdump(last)}")


def wait_entry(api: Api, eid: str, timeout: float = TIMEOUT, label: str = "") -> dict:
    """轮询 downloads.list 直到条目进入终态（契约要求以 downloads.list 为观察窗口）。"""
    deadline = time.time() + timeout
    last = None
    last_job = None
    while time.time() < deadline:
        data = list_downloads(api, 200)
        last = find_entry(data["entries"], eid)
        if last and last.get("status") in TERMINAL:
            return last
        last_job = job_of(api, eid)
        time.sleep(0.4)
    raise AssertionError(
        f"{label or 'entry'} {eid} 未在 {timeout:.0f}s 内完成\n"
        f"最后 entry={jdump(last, 1500)}\n最后 job={jdump(last_job, 1200)}"
    )


def upload_bytes(api: Api, directory: str, name: str, payload: bytes, chunk_size: int) -> dict:
    start = api.post("files.upload", phase="start", dir=directory, name=name,
                     size=str(len(payload)), mtime="0", conflict="rename")
    uid = start["upload_id"]
    received = 0
    while received < len(payload):
        part = payload[received:received + chunk_size]
        res = api.post_files("files.upload",
                             files={"chunk": ("blob", part, "application/octet-stream")},
                             phase="chunk", upload_id=uid, offset=str(received))
        got = as_int(res.get("received"), -1)
        check(got > received, f"上传分片没有前进: {received} -> {got}", resp=res)
        received = got
    fin = api.post("files.upload", phase="finish", upload_id=uid)
    check(as_int(fin.get("size")) == len(payload),
          f"上传完成大小不符: {fin.get('size')} != {len(payload)}", resp=fin)
    return fin


def is_test_entry(entry) -> bool:
    name = str(entry.get("name") or "")
    source = str(entry.get("source") or "")
    return name.startswith(NAME_PREFIX) or source.startswith(SANDBOX) or SANDBOX in source


def snapshot_state(api: Api, listing: dict) -> None:
    """记录测试前注册表条目与 ZIP 缓存目录文件，供结束时残留检查/孤儿包清理。

    定位 ZIP 目录：优先取既有条目 file 的 dirname，其次探测约定路径。
    /var/tmp/tanknas/zips 不在 files.list 允许根内，探测失败时跳过孤儿检查（仅 WARN）。
    """
    global PRE_ENTRY_IDS, ZIP_DIR, PRE_ZIPS
    PRE_ENTRY_IDS = {str(e.get("id")) for e in listing.get("entries") or []}
    candidates: list[str] = []
    for entry in listing.get("entries") or []:
        fpath = str(entry.get("file") or "")
        if fpath.startswith("/") and "/" in fpath:
            candidates.append(os.path.dirname(fpath))
    candidates += ["/mnt/cache/.tanknas-media/zips", "/var/tmp/tanknas/zips"]
    for cand in candidates:
        try:
            probe = api.get("files.list", path=cand, hidden="1")
        except ApiError:
            continue
        if str(probe.get("path") or "") != cand:
            continue
        ZIP_DIR = cand
        PRE_ZIPS = {str(i.get("name")) for i in probe.get("items") or [] if not i.get("is_dir")}
        return
    warn("无法定位 ZIP 缓存目录，跳过孤儿 ZIP 检查")


def cleanup_all(api: Api, label: str = "清理") -> None:
    """删除本测试产生的条目 + 沙箱目录（幂等，可重复执行）。"""
    global CLEANED
    removed = 0
    try:
        data = api.get("downloads.list", limit="200")
        for entry in data.get("entries", []):
            if not is_test_entry(entry):
                continue
            try:
                api.post("downloads.delete", id=entry["id"])
                removed += 1
            except ApiError as exc:
                warn(f"删除测试条目 {entry.get('id')} 失败: {exc}")
    except ApiError as exc:
        warn(f"列取下载注册表失败: {exc}")
    try:
        items = api.get("files.list", path="/mnt/user/appdata", hidden="1").get("items") or []
        if any(x.get("name") == SB_NAME for x in items):
            job = api.post("files.delete", paths=json.dumps([SANDBOX]))["job"]
            done = wait_job(api, job["id"], 180)
            check(done.get("status") == "done", "删除测试沙箱任务失败", job=done)
        items = api.get("files.list", path="/mnt/user/appdata", hidden="1").get("items") or []
        check(not any(x.get("name") == SB_NAME for x in items), "测试沙箱目录未清理干净")
    except ApiError as exc:
        warn(f"清理沙箱失败: {exc}")
    # ZIP 缓存目录残留检查：cancel/delete 与 worker 收尾的竞态可能在条目删除后仍落下一个 ZIP，
    # 这里按测试前快照清理「本次新增的 job-id 形态 .zip / .zip.*.part」，绝不碰用户原有 ZIP。
    if ZIP_DIR:
        def _new_zips() -> list[str]:
            items = api.get("files.list", path=ZIP_DIR, hidden="1").get("items") or []
            out: list[str] = []
            for item in items:
                if item.get("is_dir"):
                    continue
                name = str(item.get("name"))
                if name in PRE_ZIPS:
                    continue
                if (re.fullmatch(r"[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.zip", name)
                        or re.fullmatch(r"[0-9]{8}-[0-9]{6}-[a-f0-9]{8}\.zip\..+\.part", name)):
                    out.append(name)
            return out

        try:
            # worker 被取消/终止后，libzip 的临时 .part 文件可能延迟几秒才消失，重试几轮
            for attempt in range(4):
                leftover = _new_zips()
                if not leftover:
                    break
                paths = [ZIP_DIR.rstrip("/") + "/" + name for name in leftover]
                job = api.post("files.delete", paths=json.dumps(paths))["job"]
                done = wait_job(api, job["id"], 120)
                check(done.get("status") == "done", "清理孤儿 ZIP 任务失败", job=done)
                if attempt == 0:
                    warn(f"清理竞态孤儿/临时 ZIP {len(leftover)} 个: {', '.join(leftover)}")
                time.sleep(1.0)
            leftover = _new_zips()
            check(not leftover, f"缓存盘仍有测试 ZIP 残留: {leftover}")
        except ApiError as exc:
            warn(f"缓存盘 ZIP 残留检查失败: {exc}")
    print(f"  {label}：条目 {removed} 个，沙箱 {SANDBOX}", flush=True)
    CLEANED = True


# --------------------------------------------------------------------------- #
# 验收主流程
# --------------------------------------------------------------------------- #
def main(api: Api) -> int:
    # ---- 1. bootstrap / csrf ------------------------------------------ #
    step("bootstrap / CSRF")
    boot = api.get("bootstrap")
    api.csrf = str(boot.get("csrf") or "")
    api.version = str(boot.get("version") or "")
    check(bool(api.csrf), "bootstrap 未返回 csrf", resp=boot)
    chunk = as_int(boot.get("chunk_size"), 0)
    chunk = min(chunk if chunk > 0 else 8 * 1024 * 1024, 4 * 1024 * 1024)
    print(f"  user={boot.get('user')} version={api.version} chunk={chunk}", flush=True)

    # ---- 2. downloads.list 就绪与形状 --------------------------------- #
    step("downloads.list 形状（entries/stats/config/disk）")
    try:
        listing = list_downloads(api, 200)
    except ApiError as exc:
        if "unknown_action" in str(exc) or "HTTP 404" in str(exc):
            raise NotDeployed(str(exc)) from exc
        raise
    stats = listing.get("stats") or {}
    for key in ("count", "total_bytes", "active", "done", "available_bytes"):
        check(key in stats and as_int(stats[key], -1) >= 0,
              f"downloads.list.stats 缺少或非法字段 {key}", stats=stats)
    cfg = listing.get("config") or {}
    check("ttl_hours" in cfg and "max_gb" in cfg,
          "downloads.list.config 缺少 ttl_hours/max_gb（契约 §2）", config=cfg)
    ttl0 = as_int(cfg.get("ttl_hours"), -1)
    maxgb0 = as_int(cfg.get("max_gb"), -1)
    check(ttl0 >= 1 and maxgb0 >= 1, "downloads.list.config ttl_hours/max_gb 非法", config=cfg)
    disk = listing.get("disk") or {}
    check(as_int(disk.get("free"), 0) > 0 and as_int(disk.get("total"), 0) > 0,
          "downloads.list.disk 缺少 free/total", disk=disk)
    print(f"  ttl0={ttl0}h maxgb0={maxgb0} 既有条目={len(listing['entries'])} "
          f"disk free={disk.get('free')} total={disk.get('total')}", flush=True)
    snapshot_state(api, listing)
    print(f"  测试前快照：注册表 {len(PRE_ENTRY_IDS)} 条，ZIP 目录 {ZIP_DIR or '未知'} "
          f"{len(PRE_ZIPS)} 个文件", flush=True)

    # ---- 3. 沙箱 ------------------------------------------------------- #
    step("准备沙箱（嵌套目录 / 空目录 / UTF-8 文件名 / 3 个文件）")
    cleanup_all(api, "清理上次残留")
    api.post("files.mkdir", path="/mnt/user/appdata", name=SB_NAME)
    api.post("files.mkdir", path=SANDBOX, name="src")
    api.post("files.mkdir", path=SRC, name="nested")
    api.post("files.mkdir", path=SRC, name="empty-dir")
    files = {
        "src/a.txt": b"tanknas downloads e2e\n",
        "src/\u4e2d\u6587\u6587\u4ef6.txt": "\u4e2d\u6587\u5185\u5bb9 UTF-8 \u2713\n".encode("utf-8"),
        "src/nested/inner.txt": b"nested inner file\n",
    }
    for rel, payload in files.items():
        directory = SANDBOX + "/" + os.path.dirname(rel)
        upload_bytes(api, directory, os.path.basename(rel), payload, chunk)
    items = api.get("files.list", path=SRC).get("items") or []
    names = {x.get("name") for x in items}
    for want in ("a.txt", "\u4e2d\u6587\u6587\u4ef6.txt", "nested", "empty-dir"):
        check(want in names, f"沙箱缺少 {want}", items=items)
    expected_bytes = sum(len(v) for v in files.values())
    print(f"  沙箱就绪：3 个文件 / {expected_bytes} 字节 / nested / empty-dir", flush=True)

    # 取消测试用的大一点的文件（拉长打包窗口，让 cancel 稳定命中）
    blob = secrets.token_bytes(2 * 1024 * 1024)
    upload_bytes(api, SANDBOX, "blob.bin", blob, chunk)

    expected_zip = {
        "src/": b"",
        "src/a.txt": files["src/a.txt"],
        "src/\u4e2d\u6587\u6587\u4ef6.txt": files["src/\u4e2d\u6587\u6587\u4ef6.txt"],
        "src/nested/": b"",
        "src/nested/inner.txt": files["src/nested/inner.txt"],
        "src/empty-dir/": b"",
    }

    # ---- 4. files.zip auto=1 ------------------------------------------ #
    step("files.zip(mode=store, auto=1) → 后台任务")
    res = api.post("files.zip", paths=json.dumps([SRC]), mode="store",
                   auto="1", source=SRC, name=ZIP1_NAME)
    check(isinstance(res, dict) and isinstance(res.get("job"), dict),
          "files.zip 未返回 job", resp=res)
    check(isinstance(res.get("entry"), dict),
          "files.zip 未返回 entry（契约 §2 改造缺失）", resp=res)
    check(res.get("reused") is not True, "首次创建不应返回 reused=true", resp=res)
    job = res["job"]
    entry = res["entry"]
    eid = str(entry.get("id") or "")
    check(bool(eid), "entry.id 为空", entry=entry)
    check(eid == job.get("id"), "entry.id 必须与 job.id 相同", entry=entry, job=job)
    check(job.get("type") == "zip", "job.type 应为 zip", job=job)
    check(job.get("status") in ("queued", "running"), "job 初始状态应为 queued/running", job=job)
    check(entry.get("status") in ("queued", "running"), "entry 初始状态应为 queued/running", entry=entry)
    check(entry.get("kind") == "files", "entry.kind 应为 files", entry=entry)
    check(entry.get("name") == ZIP1_NAME, f"entry.name 应为 {ZIP1_NAME}", entry=entry)
    check(entry.get("auto") in (1, True), "entry.auto 应为 1", entry=entry)
    check(str(entry.get("source") or "") == SRC, "entry.source 应保存请求里的 source", entry=entry)
    sig = str(entry.get("sig") or "")
    check(re.fullmatch(r"[0-9a-f]{40}", sig) is not None,
          "entry.sig 应为 sha1 hex（40 位）", sig=sig)
    check(as_int(entry.get("size"), -1) == 0, "未完成 entry.size 应为 0", entry=entry)
    check(0 <= as_int(entry.get("progress"), -1) <= 99,
          "未完成 entry.progress 应在 0-99", entry=entry)
    print(f"  job/entry id={eid} status={entry.get('status')}", flush=True)

    # ---- 5. 轮询 downloads.list 至 done ------------------------------- #
    step(f"轮询 downloads.list 至 done（超时 {TIMEOUT:.0f}s）")
    started = time.time()
    entry = wait_entry(api, eid, TIMEOUT, "files.zip")
    elapsed = time.time() - started
    check(entry.get("status") == "done",
          f"打包未成功：status={entry.get('status')} message={entry.get('message')} "
          f"error={entry.get('error')}", entry=entry, job=job_of(api, eid))
    print(f"  done in {elapsed:.2f}s", flush=True)

    # ---- 6. Entry 字段 ------------------------------------------------- #
    step("断言 Entry 字段（available/size/count/expires/auto/sig）")
    check(entry.get("available") is True, "done 条目 available 应为 true", entry=entry)
    check(isinstance(entry.get("file"), str) and str(entry["file"]).endswith(".zip"),
          "entry.file 应为 ZIP 绝对路径", entry=entry)
    size = as_int(entry.get("size"), 0)
    check(size > 0, "done 条目 size 应大于 0", entry=entry)
    check(as_int(entry.get("progress"), -1) == 100, "done 条目 progress 应为 100", entry=entry)
    finished = as_int(entry.get("finished"), 0)
    check(finished > 0, "done 条目 finished 应为时间戳", entry=entry)
    check(entry.get("expires") is not None, "done 条目 expires 不应为 null", entry=entry)
    check(as_int(entry.get("expires"), -1) == finished + ttl0 * 3600,
          f"expires 应 = finished + ttl({ttl0}h)*3600", entry=entry)
    if entry.get("count") is None:
        warn("entry.count 为 null（files.zip 注册时未知；ZIP 成员数由后续 zipfile 校验兜底）")
    else:
        check(as_int(entry.get("count"), -1) in (3, 6),
              f"count 应为 zip 条目数 6（或文件数 3），实际 {entry.get('count')}", entry=entry)
    if entry.get("bytes") is None:
        warn("entry.bytes 为 null（契约允许 int|null，跳过字节数断言）")
    else:
        check(as_int(entry.get("bytes"), -1) == expected_bytes,
              f"entry.bytes 应为源文件字节和 {expected_bytes}", entry=entry)
    check(as_int(entry.get("downloaded"), -1) == 0, "尚未下载时 downloaded 应为 0", entry=entry)
    check(entry.get("last_download") in (None, 0, ""), "尚未下载时 last_download 应为 null", entry=entry)
    check(as_int(entry.get("age"), -1) >= 0, "entry.age 应为非负秒数", entry=entry)
    if entry.get("job_status") is not None:
        check(entry.get("job_status") == "done", "entry.job_status 应为 done", entry=entry)
    print(f"  size={size} count={entry.get('count')} bytes={entry.get('bytes')} "
          f"file={entry.get('file')}", flush=True)

    after_list = list_downloads(api)
    after_stats = after_list.get("stats") or {}
    n_listed = len(after_list["entries"])
    n_stats = as_int(after_stats.get("count"), -1)
    check(n_stats >= n_listed and n_listed == min(n_stats, 200) or n_stats == n_listed,
          "stats.count 与 entries 数量不一致（entries 上限 200）", stats=after_stats, n=n_listed)
    check(as_int(after_stats.get("done"), -1) >= 1, "完成后 stats.done 应 >= 1", stats=after_stats)
    check(as_int(after_stats.get("available_bytes"), -1) >= size,
          "stats.available_bytes 应至少包含本包大小", stats=after_stats)

    step("downloads.status")
    status_res = api.get("downloads.status", id=eid)
    check((status_res.get("entry") or {}).get("id") == eid, "downloads.status 未返回对应条目", resp=status_res)
    check(as_int(status_res["entry"].get("size"), -1) == size, "downloads.status size 与 list 不一致", resp=status_res)
    err = expect_api_error(api.get_response("downloads.status", id="20000101-000000-deadbeef"),
                           "downloads.status 未知 id", expect_status=404, expect_code="download_not_found")
    print(f"  未知 id → 404 {err.get('code')}", flush=True)

    # ---- 7. downloads.download ---------------------------------------- #
    step("downloads.download（PK / Content-Disposition / HEAD / Range）")
    resp = api.open("downloads.download", id=eid)
    check(resp.status_code == 200,
          f"downloads.download HTTP {resp.status_code}: {resp.text[:400]!r}")
    zbytes = resp.content
    resp.close()
    check(zbytes[:2] == b"PK", f"下载内容不是 ZIP（前 4 字节 {zbytes[:4]!r}）")
    check(len(zbytes) == size, f"下载大小 {len(zbytes)} != entry.size {size}")
    disp = resp.headers.get("content-disposition", "")
    check("attachment" in disp.lower(), "Content-Disposition 应包含 attachment", disp=disp)
    check(ZIP1_NAME in disp or "folder.zip" in disp, "Content-Disposition 缺少文件名", disp=disp)
    print(f"  ZIP {len(zbytes)} 字节，attachment ok", flush=True)

    head = api.open("downloads.download", method="HEAD", id=eid)
    check(head.status_code == 200, f"HEAD downloads.download 应 200，实际 {head.status_code}")
    check(as_int(head.headers.get("content-length"), -1) == len(zbytes),
          "HEAD Content-Length 应等于 ZIP 大小", headers=dict(head.headers))
    check(str(head.headers.get("accept-ranges") or "").lower() == "bytes",
          "HEAD 应带 Accept-Ranges: bytes", headers=dict(head.headers))
    head.close()

    rng = api.open("downloads.download", headers={"Range": "bytes=0-99"}, id=eid)
    check(rng.status_code == 206, f"Range 请求应 206，实际 {rng.status_code}")
    part = rng.content
    rng.close()
    check(part == zbytes[:100], "Range 返回内容不符")
    check(str(rng.headers.get("content-range") or "").startswith("bytes 0-99/"),
          "Range 响应缺少正确的 Content-Range", headers=dict(rng.headers))

    bad = api.open("downloads.download", headers={"Range": f"bytes={len(zbytes) + 4096}-"}, id=eid)
    check(bad.status_code == 416, f"非法 Range 应 416，实际 {bad.status_code}")
    bad.content
    bad.close()

    # 下载计数副作用
    after = find_entry(list_downloads(api)["entries"], eid)
    check(after is not None and as_int(after.get("downloaded"), 0) >= 1,
          "downloads.download 后 downloaded 应自增", entry=after)
    check(after.get("last_download") is not None, "downloads.download 后 last_download 应更新", entry=after)
    print("  下载计数 ok", flush=True)

    # ---- 8. ZIP 结构校验 ---------------------------------------------- #
    step("ZIP 结构校验（根目录=basename 保留 / 空目录 / 内容 md5 / store）")
    try:
        zf = zipfile.ZipFile(io.BytesIO(zbytes))
    except zipfile.BadZipFile as exc:
        raise AssertionError(f"python zipfile 无法打开下载的 ZIP: {exc}") from exc
    broken = zf.testzip()
    check(broken is None, f"ZIP 成员 CRC 校验失败: {broken}")
    names = zf.namelist()
    actual = {n.rstrip("/"): n for n in names}
    expected_norm = {n.rstrip("/"): expected_zip[n] for n in expected_zip}
    check(set(actual) == set(expected_norm),
          "ZIP 成员结构与期望不符\n期望:\n  " + "\n  ".join(sorted(expected_norm)) +
          "\n实际:\n  " + "\n  ".join(sorted(actual)))
    for norm_name, payload in expected_norm.items():
        raw_name = actual[norm_name]
        info = zf.getinfo(raw_name)
        data = zf.read(raw_name)
        check(data == payload,
              f"ZIP 成员内容不一致: {raw_name} md5={hashlib.md5(data).hexdigest()} "
              f"期望 md5={hashlib.md5(payload).hexdigest()}")
        if payload:
            check(info.compress_type == zipfile.ZIP_STORED,
                  f"{raw_name} 应是 store 模式（未压缩）")
        else:
            check(info.is_dir(), f"{raw_name} 应是目录条目", info=str(info))
    check(actual.get("src", "").rstrip("/") == "src",
          "根目录条目不是 src（根目录名必须保留源 basename）", names=names)
    check(actual.get("src/empty-dir"), "空目录条目 src/empty-dir 缺失", names=names)
    print(f"  {len(names)} 个成员全部通过（含空目录、UTF-8 名、内容一致）", flush=True)

    # ---- 9. 去重复用 --------------------------------------------------- #
    step("去重：同 paths/mode 再 POST → reused=True、同 id、条目数不增")
    before = list_downloads(api)
    before_ids = {e.get("id") for e in before["entries"]}
    t0 = time.time()
    res2 = api.post("files.zip", paths=json.dumps([SRC]), mode="store",
                    auto="1", source=SRC, name=ZIP1_NAME)
    dedup_cost = time.time() - t0
    check(res2.get("reused") is True,
          f"同签名任务应复用（reused=true），实际 {jdump(res2, 1000)}")
    check((res2.get("entry") or {}).get("id") == eid, "复用应返回同一 entry id", resp=res2)
    check((res2.get("job") or {}).get("id") == eid, "复用应返回同一 job id", resp=res2)
    rjob = res2.get("job") or {}
    rresult = rjob.get("result") if isinstance(rjob.get("result"), dict) else {}
    check(bool(rresult.get("download_name")),
          "复用返回的旧 shape job 必须含 result.download_name（契约 §8）", job=rjob)
    after = list_downloads(api)
    after_ids = {e.get("id") for e in after["entries"]}
    check(len(after["entries"]) == len(before["entries"]),
          f"复用不应新增注册表条目：{len(before['entries'])} -> {len(after['entries'])}")
    check(after_ids == before_ids, "复用不应新增/删除注册表条目")
    print(f"  reused ok（{dedup_cost * 1000:.0f} ms 返回）", flush=True)

    # ---- 10. force=1 + delete ----------------------------------------- #
    step("force=1 → 新 id；downloads.delete 删除条目并释放文件")
    res3 = api.post("files.zip", paths=json.dumps([SRC]), mode="store",
                    auto="1", source=SRC, name=ZIP1_NAME, force="1")
    check(res3.get("reused") is not True, "force=1 不应复用", resp=res3)
    eid3 = str((res3.get("entry") or {}).get("id") or "")
    check(bool(eid3) and eid3 != eid, "force=1 应生成新 id", resp=res3)
    e3 = wait_entry(api, eid3, TIMEOUT, "force zip")
    check(e3.get("status") == "done" and e3.get("available") is True, "force=1 任务未完成", entry=e3)
    size3 = as_int(e3.get("size"), 0)
    check(size3 > 0, "force=1 条目 size 应为正", entry=e3)
    fpath3 = str(e3.get("file") or "")
    deleted = api.post("downloads.delete", id=eid3)
    check(deleted.get("deleted") is True, "downloads.delete 未返回 deleted=true", resp=deleted)
    check(as_int(deleted.get("freed"), -1) == size3,
          f"delete freed 应等于 ZIP 大小 {size3}", resp=deleted)
    check(find_entry(list_downloads(api)["entries"], eid3) is None, "删除后条目仍在注册表")
    gone = api.open("downloads.download", id=eid3)
    check(gone.status_code == 404, f"删除后 downloads.download 应 404，实际 {gone.status_code}")
    gone.content
    gone.close()
    expect_api_error(api.get_response("downloads.status", id=eid3),
                     "删除后 downloads.status", expect_status=404, expect_code="download_not_found")
    if fpath3.startswith("/mnt/cache/"):
        try:
            items = api.get("files.list", path=os.path.dirname(fpath3), hidden="1",
                            limit="200").get("items") or []
            check(os.path.basename(fpath3) not in {x.get("name") for x in items},
                  "删除后 ZIP 文件仍存在于缓存盘", path=fpath3)
            print("  缓存盘 ZIP 文件已删除", flush=True)
        except ApiError as exc:
            warn(f"无法通过 files API 校验 ZIP 文件删除: {exc}")
    else:
        print("  ZIP 位于 tmpfs 回退目录，文件删除以 404 为准", flush=True)

    # ---- 11. jobs.download 旧接口兼容 --------------------------------- #
    step("jobs.download 旧接口仍可下载同一 ZIP 包")
    old = api.open("jobs.download", id=eid)
    check(old.status_code == 200, f"jobs.download HTTP {old.status_code}: {old.text[:300]!r}")
    obytes = old.content
    old.close()
    check(obytes[:2] == b"PK", "jobs.download 返回内容不是 ZIP")
    check(len(obytes) == size, f"jobs.download 大小 {len(obytes)} != {size}")
    check(hashlib.md5(obytes).hexdigest() == hashlib.md5(zbytes).hexdigest(),
          "jobs.download 与 downloads.download 内容不一致")
    check("attachment" in str(old.headers.get("content-disposition") or "").lower(),
          "jobs.download 缺少 attachment 头", headers=dict(old.headers))
    print("  jobs.download 兼容 ok", flush=True)

    # ---- 12. cancel / retry ------------------------------------------- #
    step("downloads.cancel（活动任务）→ downloads.retry（新 job）")
    cancel_id = ""
    cancel_entry = None
    cancel_miss = 0
    for attempt in range(1, 6):
        res4 = api.post("files.zip", paths=json.dumps([SANDBOX]), mode="store",
                        auto="0", source=SRC, name=NAME_PREFIX + "cancel.zip")
        cand = str((res4.get("entry") or {}).get("id") or "")
        check(bool(cand), "取消测试：files.zip 未返回 entry", resp=res4)
        try:
            cres = api.post("downloads.cancel", id=cand)
            print(f"  attempt {attempt}: cancel resp={jdump(cres, 400)}", flush=True)
        except ApiError as exc:
            print(f"  attempt {attempt}: cancel 请求失败（任务可能已结束）: {exc}", flush=True)
        cand_entry = wait_entry(api, cand, 90, f"cancel attempt {attempt}")
        print(f"  attempt {attempt}: id={cand} status={cand_entry.get('status')}", flush=True)
        if cand_entry.get("status") == "cancelled":
            cancel_id, cancel_entry = cand, cand_entry
            break
        cancel_miss += 1
        try:
            api.post("downloads.delete", id=cand)
        except ApiError as exc:
            warn(f"清理取消测试残留 {cand} 失败: {exc}")
        if cand_entry.get("status") == "error":
            raise AssertionError(f"取消测试的打包任务异常: {jdump(cand_entry, 1000)}")
    check(bool(cancel_id),
          "连续 5 次打包都在 cancel 到达前完成，无法验证取消/重试正向路径；请重跑（任务启动窗口过短）")
    check(cancel_entry.get("available") is not True,
          "取消后条目不应可下载", entry=cancel_entry)
    cgone = api.open("downloads.download", id=cancel_id)
    check(cgone.status_code == 404, f"取消后下载应 404，实际 {cgone.status_code}")
    cgone.content
    cgone.close()

    retried = api.post("downloads.retry", id=cancel_id)
    check(isinstance(retried.get("entry"), dict) and isinstance(retried.get("job"), dict),
          "downloads.retry 应返回 entry+job", resp=retried)
    ne = retried["entry"]
    nj = retried["job"]
    new_id = str(ne.get("id") or "")
    check(bool(new_id) and new_id != cancel_id, "retry 应生成新 id", resp=retried)
    check(nj.get("id") == new_id, "retry 返回的 job.id 应与新 entry.id 一致", resp=retried)
    check(ne.get("status") in ("queued", "running"), "retry 新条目应为 queued/running", resp=retried)
    check(find_entry(list_downloads(api)["entries"], cancel_id) is None, "retry 后旧条目应被删除")
    ne = wait_entry(api, new_id, TIMEOUT, "retry zip")
    check(ne.get("status") == "done" and ne.get("available") is True, "retry 任务未完成", entry=ne)
    api.post("downloads.delete", id=new_id)
    print("  cancel + retry ok", flush=True)

    # ---- 13. 活动项 delete -------------------------------------------- #
    step("downloads.delete 活动项（先取消再删）")
    res5 = api.post("files.zip", paths=json.dumps([SANDBOX]), mode="store",
                    auto="0", source=SRC, name=NAME_PREFIX + "active.zip")
    check(res5.get("reused") is not True, "活动项测试不应复用", resp=res5)
    aid = str((res5.get("entry") or {}).get("id") or "")
    check(bool(aid), "活动项测试：files.zip 未返回 entry", resp=res5)
    dact = api.post("downloads.delete", id=aid)
    check(dact.get("deleted") is True, "活动项 delete 应返回 deleted=true", resp=dact)
    check(find_entry(list_downloads(api)["entries"], aid) is None, "活动项删除后条目仍在")
    act_job = job_of(api, aid)
    print(f"  活动项删除 ok（job={act_job.get('status') if act_job else '已不存在'}）", flush=True)

    # ---- 14. settings: dl_ttl_hours ----------------------------------- #
    step("settings.save dl_ttl_hours（12 生效 / clamp 1-168 / 恢复）")
    conf = api.get("settings.get").get("config") or {}
    dlconf = conf.get("downloads") or {}
    check(as_int(dlconf.get("ttl_hours"), -1) == ttl0,
          "settings.get 未带出 downloads.ttl_hours（应与 downloads.list.config 一致）",
          downloads=dlconf)
    ts = conf.get("tailscale") or {}
    fconf = conf.get("files") or {}
    common = {
        "tailscale_hostname": str(ts.get("hostname") or "tanknas"),
        "chunk_size": str(as_int(fconf.get("chunk_size"), 8388608)),
        "thumb_cache_mb": str(as_int(fconf.get("thumb_cache_mb"), 500)),
        "share_sizes_auto": "1" if (conf.get("share_sizes") or {}).get("auto_daily", True) else "0",
    }

    def ttl_now() -> int:
        return as_int(list_downloads(api, 1)["config"].get("ttl_hours"), -1)

    api.post("settings.save", dl_ttl_hours="12", **common)
    check(ttl_now() == 12, "settings.save dl_ttl_hours=12 后 downloads.list.config.ttl_hours 应为 12")
    api.post("settings.save", dl_ttl_hours="999", **common)
    check(ttl_now() == 168, "dl_ttl_hours 超过上限应 clamp 到 168")
    api.post("settings.save", dl_ttl_hours="0", **common)
    check(ttl_now() == 1, "dl_ttl_hours 低于下限应 clamp 到 1")
    api.post("settings.save", dl_ttl_hours=str(ttl0), **common)
    check(ttl_now() == ttl0, f"dl_ttl_hours 未恢复到 {ttl0}")
    # max_gb clamp 顺带校验
    api.post("settings.save", dl_max_gb="999", **common)
    max_now = as_int(list_downloads(api, 1)["config"].get("max_gb"), -1)
    check(max_now == 200, "dl_max_gb 超过上限应 clamp 到 200")
    api.post("settings.save", dl_max_gb=str(maxgb0), **common)
    check(as_int(list_downloads(api, 1)["config"].get("max_gb"), -1) == maxgb0,
          f"dl_max_gb 未恢复到 {maxgb0}")
    print(f"  ttl 12 / 1 / 168 / 恢复 {ttl0} 及 max_gb {maxgb0} 均 ok", flush=True)

    # ---- 15. clear ----------------------------------------------------- #
    step("downloads.clear（清理已完成条目，保留活动项）")
    res6 = api.post("files.zip", paths=json.dumps([SRC + "/a.txt"]), mode="store",
                    auto="0", source=SRC, name=NAME_PREFIX + "clear.zip")
    eid6 = str((res6.get("entry") or {}).get("id") or "")
    check(bool(eid6), "clear 测试：files.zip 未返回 entry", resp=res6)
    e6 = wait_entry(api, eid6, TIMEOUT, "clear zip")
    check(e6.get("status") == "done", "clear 测试任务未完成", entry=e6)
    pre = list_downloads(api)
    terminal_ids = {e.get("id") for e in pre["entries"] if e.get("status") in TERMINAL}
    check(eid in terminal_ids and eid6 in terminal_ids,
          "clear 前应存在 2 个已完成测试条目", ids=sorted(terminal_ids))
    # 安全闸：downloads.clear 是全局破坏性操作，只允许在注册表里没有「非本测试」条目时执行，
    # 避免清掉用户在下载中心里自己的包（含 13:50 生成的旧 ZIP）。
    foreign = [e for e in pre["entries"]
               if e.get("status") in TERMINAL and not is_test_entry(e)]
    if foreign:
        warn(f"下载中心存在 {len(foreign)} 个非本测试条目，跳过下载中心 clear 用例（避免误删用户文件）"
             f"：{[e.get('name') for e in foreign][:5]}")
        api.post("downloads.delete", id=eid6)
        cleared = None
    else:
        cleared = api.post("downloads.clear")
    if cleared is None:
        print("  clear 用例 SKIP（存在用户条目）", flush=True)
    else:
        cleared_n = as_int(cleared.get("cleared"), -1)
        check(cleared_n >= 2, f"clear 至少应清理 2 个条目，实际 {cleared_n}", resp=cleared)
        check(as_int(cleared.get("freed"), 0) >= size + as_int(e6.get("size"), 0),
              "clear freed 应至少覆盖两个测试 ZIP 的大小", resp=cleared)
        check("kept" in cleared, "clear 响应缺少 kept", resp=cleared)
        post = list_downloads(api)
        post_ids = {e.get("id") for e in post["entries"]}
        check(eid not in post_ids and eid6 not in post_ids, "clear 后已完成条目仍存在")
        check(all(e.get("status") in ("queued", "running") for e in post["entries"]),
              "clear 不应保留已结束条目", entries=post["entries"][:5])
        check(as_int(cleared.get("kept"), -1) == len(post["entries"]),
              "clear.kept 应等于保留下来的活动条目数", resp=cleared, entries=post["entries"][:5])
        for gone_id in (eid, eid6):
            r = api.open("downloads.download", id=gone_id)
            check(r.status_code == 404, f"clear 后 downloads.download({gone_id}) 应 404，实际 {r.status_code}")
            r.content
            r.close()
        print(f"  clear ok：cleared={cleared_n} freed={cleared.get('freed')} kept={cleared.get('kept')}", flush=True)

    # ---- 16. camera.zip 参数校验 -------------------------------------- #
    step("camera.zip 参数校验（日期格式 / 未知摄像头，无副作用）")
    before_cam = len(list_downloads(api)["entries"])
    rcam = api.post_response("camera.zip", camera="", date="not-a-date")
    cerr = expect_api_error(rcam, "camera.zip 非法日期", expect_status=400,
                            expect_msg="YYYY-MM-DD")
    print(f"  非法日期 → 400: {cerr.get('message')}", flush=True)
    rcam2 = api.post_response("camera.zip", camera="__tanknas_selftest_none__", date="2000-01-01")
    cerr2 = expect_api_error(rcam2, "camera.zip 未知摄像头", expect_status=400)
    msg2 = str(cerr2.get("message") or "")
    check("未找到该摄像头" in msg2 or "当天没有录像" in msg2,
          f"未知摄像头错误信息不符: {msg2!r}")
    check(len(list_downloads(api)["entries"]) == before_cam,
          "camera.zip 参数校验失败时不应创建注册表条目")
    print(f"  未知摄像头 → 400: {msg2}", flush=True)

    # ---- 17. 清理 ------------------------------------------------------ #
    step("清理沙箱与测试条目")
    cleanup_all(api, "最终清理")
    check(CLEANED, "清理未完成")

    print("\n" + "=" * 64)
    print(f"ALL DOWNLOAD TESTS PASSED（{len(STEPS)} 个验收段落）")
    print("覆盖："
          "files.zip auto=1 / downloads.list 轮询 / Entry 字段 / downloads.download+Range+HEAD / "
          "ZIP 结构+md5 / 去重 reused / force / delete / jobs.download 兼容 / "
          "cancel+retry / 活动项 delete / settings ttl clamp / clear / camera 校验 / 清理")
    if WARNINGS:
        print(f"警告 {len(WARNINGS)} 条：")
        for item in WARNINGS:
            print("  -", item)
    print("=" * 64)
    return 0


if __name__ == "__main__":
    # 保留现场策略：成功清理；失败默认保留（除非 TN_DL_CLEAN_ON_FAIL=1）
    try:
        api = Api()
        try:
            code = main(api)
        except NotDeployed as exc:
            print("\nFATAL: downloads.* 接口不可用（后端未部署或路由未生效）:", exc, flush=True)
            print("提示：先在 NAS 上执行 bash tools/deploy.sh，再起隧道 python3 tools/tunnel.py 18080。", flush=True)
            code = 2
        except Exception as exc:  # noqa: BLE001
            print("\n" + "=" * 64, flush=True)
            print("TEST FAILED:", repr(exc), flush=True)
            print("BASE =", BASE, flush=True)
            print("沙箱 =", SANDBOX, flush=True)
            print("=" * 64, flush=True)
            traceback.print_exc()
            code = 1
        finally:
            if not CLEANED:
                clean = (code == 0) or CLEAN_ON_FAIL
                if clean:
                    try:
                        cleanup_all(api, "失败后清理")
                    except Exception as exc:  # noqa: BLE001
                        print("  WARN 清理异常:", exc, flush=True)
                else:
                    print("失败现场保留（设 TN_DL_CLEAN_ON_FAIL=1 可强制清理）；重跑会先自动清理。", flush=True)
        sys.exit(code)
    except KeyboardInterrupt:
        print("\ninterrupted", flush=True)
        sys.exit(130)
