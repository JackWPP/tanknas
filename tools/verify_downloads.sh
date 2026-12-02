#!/usr/bin/env bash
# TankNAS 下载中心 · 一键集成验收
#
# 前置：已执行 bash tools/deploy.sh 部署到 NAS（本脚本不部署）。
# 用法：bash tools/verify_downloads.sh
#
# 流程：
#   0. 记录测试前快照（下载中心条目 / ZIP 缓存目录），用于结束时残留检查
#   1. 起 SSH 隧道 127.0.0.1:18080 → NAS:80（已在跑则复用）
#   2. tools/test_downloads.py   —— downloads.* 全量 E2E
#   3. tools/test_api.py         —— 旧文件/任务 API 回归
#   4. 造一个 UI 冒烟用的小包（smoke），截三张图并 dump 两个页面的 DOM：
#        ?dl=1#/files   → dl-drawer.png + dl-dom.html     （顶栏按钮/徽标/抽屉/行）
#        ?#/downloads   → dl-page.png   + dl-dom-page.html（下载中心全页）
#   5. 清理本次运行产生的条目/孤儿 ZIP/沙箱，核对快照，输出汇总
#
# 产物默认写 .tmp/verify/（本机 /tmp 在工具调用之间不持久，故不用 /tmp 做主目录），
# 同时复制到 /tmp/dl-*.png / /tmp/dl-dom*.html 方便当次查看。
#
# 可选环境变量：
#   TN_HTTP_BASE     默认 http://127.0.0.1:18080/plugins/tanknas
#   TN_TUNNEL_PORT   默认 18080
#   TN_ARTIFACT_DIR  产物目录，默认 .tmp/verify
#   TN_SKIP_LEGACY=1 跳过旧 test_api.py 回归
#   TN_SKIP_UI=1     跳过截图与 DOM 断言（仅后端验收）
#   TN_KEEP_RUN=1    结束时不清理本次运行产物（排障用）
#   TN_DL_TIMEOUT    下载完成轮询超时秒数（默认 300，透传 test_downloads.py）
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

PORT="${TN_TUNNEL_PORT:-18080}"
HTTP_BASE="${TN_HTTP_BASE:-http://127.0.0.1:${PORT}/plugins/tanknas}"
API="${HTTP_BASE}/api.php"
ART="${TN_ARTIFACT_DIR:-.tmp/verify}"
LOG_DIR="${ART}/logs"
mkdir -p "$ART" "$LOG_DIR" /tmp

DRAWER="$ART/dl-drawer.png"
PAGE="$ART/dl-page.png"
DOM="$ART/dl-dom.html"
DOM_PAGE="$ART/dl-dom-page.html"
PRE_FILE="$ART/pre-state.json"
TUNNEL_LOG="$LOG_DIR/tunnel.log"
TUNNEL_PID=""
STARTED_TUNNEL=0
RUN_STARTED=0
FAILS=0
SKIPS=0
declare -a RESULTS=()

pass() { RESULTS+=("PASS  $1"); echo "  PASS  $1"; }
fail() { RESULTS+=("FAIL  $1"); FAILS=$((FAILS + 1)); echo "  FAIL  $1"; }
skip() { RESULTS+=("SKIP  $1"); SKIPS=$((SKIPS + 1)); echo "  SKIP  $1"; }
hdr()  { echo; echo "== $1 =="; }

cleanup() {
  if [[ "$RUN_STARTED" == "1" && "${TN_KEEP_RUN:-0}" != "1" ]]; then
    echo "[cleanup] 清理本次运行产生的条目/孤儿 ZIP/沙箱…"
    python3 - "$API" "$PRE_FILE" <<'PY' || echo "[cleanup] 清理脚本返回非零（见上）"
import json, sys, time
import requests

api, pre_path = sys.argv[1], sys.argv[2]
try:
    pre = json.load(open(pre_path, encoding="utf-8"))
except Exception:
    pre = {"ids": [], "zipdir": "", "zips": []}
s = requests.Session()
csrf = ""
def post(action, **data):
    global csrf
    if not csrf:
        csrf = s.get(api, params={"action": "bootstrap"}, timeout=30).json()["data"]["csrf"]
    data["csrf_token"] = csrf
    return s.post(api, data={"action": action, **data},
                  headers={"X-TN-CSRF": csrf}, timeout=180).json()
def wait_job(jid, timeout=120):
    end = time.time() + timeout
    while time.time() < end:
        try:
            r = s.get(api, params={"action": "jobs.status", "id": jid}, timeout=30).json()
            if r.get("ok") and r["data"]["job"].get("status") in ("done", "error", "cancelled"):
                return r["data"]["job"]
        except Exception:
            pass
        time.sleep(0.5)
    return {}
removed = []
try:
    entries = (s.get(api, params={"action": "downloads.list", "limit": "200"},
                     timeout=30).json().get("data") or {}).get("entries") or []
except Exception as exc:
    print("  cleanup: downloads.list 失败:", exc)
    entries = []
for e in entries:
    if e.get("id") in pre.get("ids", []):
        continue
    r = post("downloads.delete", id=e["id"])
    if r.get("ok"):
        removed.append(e.get("id"))
for d in ("/mnt/user/appdata/tanknas-selftest-dl",
          "/mnt/user/appdata/tanknas-selftest-dl-smoke"):
    try:
        parent, name = d.rsplit("/", 1)
        items = s.get(api, params={"action": "files.list", "path": parent, "hidden": "1"},
                      timeout=30).json()["data"]["items"]
        if any(i.get("name") == name and i.get("is_dir") for i in items):
            j = post("files.delete", paths=json.dumps([d]))
            if j.get("ok"):
                wait_job(j["data"]["job"]["id"])
    except Exception as exc:
        print("  cleanup: 沙箱", d, "失败:", exc)
left_zips = []
zd = pre.get("zipdir") or ""
if zd:
    try:
        items = s.get(api, params={"action": "files.list", "path": zd, "hidden": "1"},
                      timeout=30).json()["data"]["items"]
        for attempt in range(4):
            new = [i["path"] for i in items
                   if not i.get("is_dir") and i["name"] not in pre.get("zips", [])]
            if not new:
                break
            j = post("files.delete", paths=json.dumps(new))
            if j.get("ok"):
                wait_job(j["data"]["job"]["id"])
            time.sleep(1)
            items = s.get(api, params={"action": "files.list", "path": zd, "hidden": "1"},
                          timeout=30).json()["data"]["items"]
        left_zips = [i["name"] for i in items
                     if not i.get("is_dir") and i["name"] not in pre.get("zips", [])]
    except Exception as exc:
        print("  cleanup: ZIP 目录检查失败:", exc)
        left_zips = ["?"]
try:
    after = (s.get(api, params={"action": "downloads.list", "limit": "200"},
                   timeout=30).json().get("data") or {}).get("entries") or []
except Exception:
    after = []
left_entries = [e.get("id") for e in after if e.get("id") not in pre.get("ids", [])]
print("  cleanup: 删除条目 %d 个，残留 ZIP %s，残留条目 %s" % (
    len(removed), left_zips or "无", left_entries or "无"))
sys.exit(0 if not left_zips and not left_entries else 1)
PY
  fi
  if [[ "$STARTED_TUNNEL" == "1" && -n "$TUNNEL_PID" ]]; then
    kill "$TUNNEL_PID" 2>/dev/null || true
    wait "$TUNNEL_PID" 2>/dev/null || true
    echo "[cleanup] 已停止隧道 pid=$TUNNEL_PID"
  fi
}
trap cleanup EXIT INT TERM

api_up() { curl -fsS -m 3 "${API}?action=bootstrap" >/dev/null 2>&1; }
png_ok() { [[ -f "$1" ]] && [[ "$(stat -c %s "$1" 2>/dev/null || echo 0)" -gt "${2:-12000}" ]]; }

# 两个页面的 DOM 断言：无 JS 错误 + 必需标记（真实 class 见 assets/js/downloads-ui.js）
dom_check() { # $1=DOM 文件  $2=drawer|page
  MODE="$2" python3 - "$1" <<'PY'
import os, re, sys
mode = os.environ.get("MODE", "drawer")
path = sys.argv[1]
html = open(path, encoding="utf-8", errors="replace").read()
probs = []
if len(html) < 2000:
    probs.append("DOM 过小（%d 字节），页面可能渲染失败" % len(html))
m = re.search(r"data-js-errors\s*=\s*\"([^\"]*)\"", html)
if m and m.group(1).strip():
    probs.append("data-js-errors=" + m.group(1)[:500])
if mode == "page":
    req = ["dl-page", "下载中心", "dl-row"]
else:
    req = ['id="dl-btn"', 'id="dl-badge"', 'id="dl-panel"', "dl-row", "dl-chip"]
miss = [r for r in req if r not in html]
if miss:
    probs.append("缺少标记: " + ", ".join(miss))
ver = re.search(r"app\.js\?v=([0-9]+)", html)
if mode == "drawer":
    if not ver:
        probs.append("未找到 app.js 版本号（前端资源可能未更新）")
    elif ver.group(1) != "20261123":
        print("  WARN app.js?v=%s（期望 20261123）" % ver.group(1))
if probs:
    print("  DOM 断言失败：")
    for p in probs:
        print("   - " + p)
    sys.exit(1)
print("  DOM 断言通过：无 JS 错误，含标记 %s" % ", ".join(req))
PY
}

# shot.sh 退出码恒 0 且失败原因只打印在 it 自己的日志里；这里重试并留档，成功后返回 0
shot_retry() { # $1=URL $2=OUT（绝对或相对仓库根）
  local url="$1" out="$2" out_abs i
  out_abs="$out"
  [[ "$out_abs" != /* ]] && out_abs="$ROOT/$out_abs"
  for i in 1 2 3; do
    bash tools/shot.sh "$url" "$out_abs" >>"$LOG_DIR/chrome-shot.log" 2>&1
    if png_ok "$out" 12000; then return 0; fi
    echo "  shot 第 $i 次失败（$out，chrome 日志见 $LOG_DIR/chrome-shot.log）" >>"$LOG_DIR/chrome-shot.log"
    sleep 1
  done
  return 1
}

# --------------------------------------------------------------------------- #
hdr "0. 前置检查 + 测试前快照"
command -v python3 >/dev/null || { echo "缺少 python3"; exit 1; }
command -v curl >/dev/null || { echo "缺少 curl"; exit 1; }
[[ -f tools/test_downloads.py ]] || { echo "缺少 tools/test_downloads.py"; exit 1; }
[[ -f tools/tunnel.py ]] || { echo "缺少 tools/tunnel.py"; exit 1; }
if command -v google-chrome >/dev/null; then
  pass "python3 / 测试脚本 / google-chrome 就绪"
else
  skip "google-chrome 未安装：截图与 DOM 断言将跳过"
fi

# --------------------------------------------------------------------------- #
hdr "1. SSH 隧道 ${PORT} → NAS:80"
if api_up; then
  pass "隧道已就绪（复用现有连接）"
else
  : >"$TUNNEL_LOG"
  nohup python3 tools/tunnel.py "$PORT" >>"$TUNNEL_LOG" 2>&1 &
  TUNNEL_PID=$!
  STARTED_TUNNEL=1
  ready=0
  for _ in $(seq 1 60); do
    sleep 0.5
    if api_up; then ready=1; break; fi
    kill -0 "$TUNNEL_PID" 2>/dev/null || break
  done
  if [[ "$ready" == "1" ]]; then
    pass "隧道就绪 pid=$TUNNEL_PID（${HTTP_BASE}）"
  else
    fail "隧道未就绪，见 $TUNNEL_LOG"
    echo "----- tunnel log -----"; tail -20 "$TUNNEL_LOG" 2>/dev/null
    echo "提示：确认 NAS 在线、tools/.nas.env 凭据有效、18080 未被占用。"
    printf '\n验收中止：隧道不可用\n'; exit 1
  fi
fi

python3 - "$API" "$PRE_FILE" <<'PY'
import json, sys
import requests
api, out = sys.argv[1], sys.argv[2]
s = requests.Session()
data = s.get(api, params={"action": "downloads.list", "limit": "200"}, timeout=30).json()["data"]
zd = ""
for e in data.get("entries") or []:
    f = str(e.get("file") or "")
    if f.startswith("/") and "/" in f:
        zd = f.rsplit("/", 1)[0]
        break
cands = ([zd] if zd else []) + ["/mnt/cache/.tanknas-media/zips", "/var/tmp/tanknas/zips"]
zips = []
for cand in cands:
    try:
        r = s.get(api, params={"action": "files.list", "path": cand, "hidden": "1"}, timeout=30).json()
    except Exception:
        continue
    if r.get("ok") and (r.get("data") or {}).get("path") == cand:
        zd = cand
        zips = [i["name"] for i in r["data"]["items"] if not i.get("is_dir")]
        break
json.dump({"ids": [e["id"] for e in data.get("entries") or []], "zipdir": zd, "zips": zips},
          open(out, "w", encoding="utf-8"), ensure_ascii=False)
print("  测试前快照：条目 %d 个，ZIP 目录 %s，已有 ZIP %d 个" % (
    len(data.get("entries") or []), zd or "未知", len(zips)))
PY
pass "测试前快照已记录 → $PRE_FILE"
RUN_STARTED=1

# --------------------------------------------------------------------------- #
hdr "2. downloads.* 全量 E2E（tools/test_downloads.py）"
TN_BASE="$API" TN_DL_CLEAN_ON_FAIL=0 python3 tools/test_downloads.py
rc=$?
if [[ $rc -eq 0 ]]; then
  pass "downloads E2E 全部通过"
elif [[ $rc -eq 2 ]]; then
  fail "downloads API 未部署（先执行 bash tools/deploy.sh 再重跑）"
  echo "----- 汇总 -----"; printf '%s\n' "${RESULTS[@]}"
  exit 2
else
  fail "downloads E2E 失败（退出码 $rc，现场默认保留，可用 TN_DL_CLEAN_ON_FAIL=1 强制清理）"
fi

# --------------------------------------------------------------------------- #
hdr "3. 旧接口回归（tools/test_api.py）"
if [[ "${TN_SKIP_LEGACY:-0}" == "1" ]]; then
  skip "TN_SKIP_LEGACY=1，跳过旧 E2E 回归"
elif [[ ! -f tools/test_api.py ]]; then
  fail "缺少 tools/test_api.py"
else
  TN_BASE="$API" python3 tools/test_api.py
  rc=$?
  if [[ $rc -eq 0 ]]; then
    pass "旧文件/任务 API 回归通过"
  else
    fail "旧接口回归失败（退出码 $rc）"
  fi
fi

# --------------------------------------------------------------------------- #
hdr "4. UI 冒烟：smoke 小包 + 截图 + DOM 断言"
if [[ "${TN_SKIP_UI:-0}" == "1" ]]; then
  skip "TN_SKIP_UI=1，跳过截图与 DOM 断言"
elif ! command -v google-chrome >/dev/null; then
  skip "google-chrome 不可用，跳过截图与 DOM 断言"
else
  rm -f "$DRAWER" "$PAGE" "$DOM" "$DOM_PAGE"

  # 4.1 造一个冒烟包，保证抽屉/页面里有 .dl-row 可断言（结束由 cleanup 统一删除）
  SMOKE_ID="$(python3 - "$API" <<'PY'
import json, sys, time
import requests
api = sys.argv[1]
s = requests.Session()
boot = s.get(api, params={"action": "bootstrap"}, timeout=30).json()["data"]
csrf = boot["csrf"]
H = {"X-TN-CSRF": csrf}
def post(action, **data):
    data["csrf_token"] = csrf
    r = s.post(api, data={"action": action, **data}, headers=H, timeout=120).json()
    assert r.get("ok"), r
    return r["data"]
base = "/mnt/user/appdata/tanknas-selftest-dl-smoke"
post("files.mkdir", path="/mnt/user/appdata", name="tanknas-selftest-dl-smoke")
post("files.mkdir", path=base, name="empty")
res = post("files.zip", paths=json.dumps([base]), mode="store", auto="0",
           source=base, name="selftest-dl-smoke.zip")
eid = res["entry"]["id"]
for _ in range(120):
    data = s.get(api, params={"action": "downloads.list", "limit": "200"}, timeout=30).json()["data"]
    entry = next((x for x in data["entries"] if x["id"] == eid), None)
    if entry and entry.get("status") == "done":
        break
    time.sleep(0.5)
else:
    raise SystemExit("smoke 包未在 60s 内完成")
print(eid)
PY
)" || SMOKE_ID=""
  if [[ -n "${SMOKE_ID:-}" ]]; then
    pass "冒烟包已就绪 id=$SMOKE_ID（结束自动清理）"
  else
    fail "冒烟包创建失败（截图可能为空状态）"
  fi

  # 4.2 文件页 + 下载抽屉（?dl=1 自动展开）
  if shot_retry "${HTTP_BASE}/?dl=1#/files" "$DRAWER"; then
    pass "抽屉截图 $(stat -c %s "$DRAWER") 字节 → $DRAWER"
  else
    fail "抽屉截图缺失或过小（$(stat -c %s "$DRAWER" 2>/dev/null || echo 0) 字节，日志 $LOG_DIR/chrome-shot.log）"
  fi

  # 4.3 下载中心全页
  if shot_retry "${HTTP_BASE}/?#/downloads" "$PAGE"; then
    pass "下载中心截图 $(stat -c %s "$PAGE") 字节 → $PAGE"
  else
    fail "下载中心截图缺失或过小（$(stat -c %s "$PAGE" 2>/dev/null || echo 0) 字节，日志 $LOG_DIR/chrome-shot.log）"
  fi

  # 4.4 DOM dump：抽屉页
  google-chrome --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage \
    --virtual-time-budget=9000 --dump-dom "${HTTP_BASE}/?dl=1#/files" \
    >"$DOM" 2>"${LOG_DIR}/chrome-dom.log"
  rc=$?
  if [[ $rc -ne 0 || ! -s "$DOM" ]]; then
    fail "抽屉 DOM dump 失败（rc=$rc，日志 ${LOG_DIR}/chrome-dom.log）"
  elif dom_check "$DOM" drawer; then
    pass "抽屉 DOM：无 JS 错误，dl-btn/dl-badge/dl-panel/dl-row/dl-chip 齐全 → $DOM"
  else
    fail "抽屉 DOM 断言失败（文件 $DOM）"
  fi

  # 4.5 DOM dump：下载中心全页
  google-chrome --headless=new --no-sandbox --disable-gpu --disable-dev-shm-usage \
    --virtual-time-budget=9000 --dump-dom "${HTTP_BASE}/?#/downloads" \
    >"$DOM_PAGE" 2>"${LOG_DIR}/chrome-dom-page.log"
  rc=$?
  if [[ $rc -ne 0 || ! -s "$DOM_PAGE" ]]; then
    fail "下载中心 DOM dump 失败（rc=$rc，日志 ${LOG_DIR}/chrome-dom-page.log）"
  elif dom_check "$DOM_PAGE" page; then
    pass "下载中心 DOM：无 JS 错误，dl-page/下载中心/dl-row 齐全 → $DOM_PAGE"
  else
    fail "下载中心 DOM 断言失败（文件 $DOM_PAGE）"
  fi

  # 复制到 /tmp 方便当次查看（本环境 /tmp 不跨调用持久，以 $ART 为准）
  cp -f "$DRAWER" /tmp/dl-drawer.png 2>/dev/null || true
  cp -f "$PAGE"   /tmp/dl-page.png   2>/dev/null || true
  cp -f "$DOM"    /tmp/dl-dom.html   2>/dev/null || true
  cp -f "$DOM_PAGE" /tmp/dl-dom-page.html 2>/dev/null || true
fi

# --------------------------------------------------------------------------- #
hdr "5. 清理本次运行产物 + 收尾检查"
if [[ "${TN_KEEP_RUN:-0}" == "1" ]]; then
  skip "TN_KEEP_RUN=1，跳过清理（条目/沙箱/ZIP 请手动清理）"
else
  cleanup_summary="$(python3 - "$API" "$PRE_FILE" <<'PY'
import json, sys, time
import requests
api, pre_path = sys.argv[1], sys.argv[2]
pre = json.load(open(pre_path, encoding="utf-8"))
s = requests.Session()
csrf = ""
def post(action, **data):
    global csrf
    if not csrf:
        csrf = s.get(api, params={"action": "bootstrap"}, timeout=30).json()["data"]["csrf"]
    data["csrf_token"] = csrf
    return s.post(api, data={"action": action, **data},
                  headers={"X-TN-CSRF": csrf}, timeout=180).json()
def wait_job(jid, timeout=120):
    end = time.time() + timeout
    while time.time() < end:
        try:
            r = s.get(api, params={"action": "jobs.status", "id": jid}, timeout=30).json()
            if r.get("ok") and r["data"]["job"].get("status") in ("done", "error", "cancelled"):
                return r["data"]["job"]
        except Exception:
            pass
        time.sleep(0.5)
    return {}
try:
    entries = (s.get(api, params={"action": "downloads.list", "limit": "200"},
                     timeout=30).json().get("data") or {}).get("entries") or []
except Exception as exc:
    print("ERROR", exc); sys.exit(2)
removed = []
for e in entries:
    if e.get("id") in pre["ids"]:
        continue
    r = post("downloads.delete", id=e["id"])
    if r.get("ok"):
        removed.append(e["id"])
for d in ("/mnt/user/appdata/tanknas-selftest-dl",
          "/mnt/user/appdata/tanknas-selftest-dl-smoke"):
    try:
        parent, name = d.rsplit("/", 1)
        items = s.get(api, params={"action": "files.list", "path": parent, "hidden": "1"},
                      timeout=30).json()["data"]["items"]
        if any(i.get("name") == name and i.get("is_dir") for i in items):
            j = post("files.delete", paths=json.dumps([d]))
            if j.get("ok"):
                wait_job(j["data"]["job"]["id"])
    except Exception as exc:
        print("WARN 沙箱", d, exc)
left_zips, left_entries = [], []
zd = pre.get("zipdir") or ""
if zd:
    try:
        items = s.get(api, params={"action": "files.list", "path": zd, "hidden": "1"},
                      timeout=30).json()["data"]["items"]
        for attempt in range(4):
            new = [i["path"] for i in items
                   if not i.get("is_dir") and i["name"] not in pre["zips"]]
            if not new:
                break
            j = post("files.delete", paths=json.dumps(new))
            if j.get("ok"):
                wait_job(j["data"]["job"]["id"])
            time.sleep(1)
            items = s.get(api, params={"action": "files.list", "path": zd, "hidden": "1"},
                          timeout=30).json()["data"]["items"]
        left_zips = [i["name"] for i in items
                     if not i.get("is_dir") and i["name"] not in pre["zips"]]
    except Exception as exc:
        left_zips = ["?"]; print("WARN zipdir", exc)
after = (s.get(api, params={"action": "downloads.list", "limit": "200"},
               timeout=30).json().get("data") or {}).get("entries") or []
left_entries = [e.get("id") for e in after if e.get("id") not in pre["ids"]]
print("删除条目=%d 删除残留ZIP=%s 残留ZIP=%s 残留条目=%s" % (
    len(removed), "有" if left_zips else "无", left_zips or "无", left_entries or "无"))
sys.exit(0 if not left_zips and not left_entries else 1)
PY
)"
  rc=$?
  if [[ $rc -eq 0 ]]; then
    pass "运行产物已清理：$cleanup_summary"
  else
    fail "清理未彻底：$cleanup_summary"
  fi

  LEFT="$(curl -fsS -m 5 "${API}?action=downloads.list&limit=200" 2>/dev/null \
    | python3 -c 'import json,sys;d=json.load(sys.stdin).get("data",{});print(sum(1 for e in d.get("entries",[]) if str(e.get("name","")).startswith("selftest-dl-")))' 2>/dev/null || echo "?")"
  if [[ "$LEFT" == "0" ]]; then
    pass "无残留自测条目（selftest-dl-*）"
  elif [[ "$LEFT" == "?" ]]; then
    skip "无法查询残留条目（downloads.list 不可用）"
  else
    fail "残留 $LEFT 个自测条目，请手动清理下载中心"
  fi
fi

# --------------------------------------------------------------------------- #
hdr "验收汇总"
for r in "${RESULTS[@]}"; do echo "  $r"; done
echo
ART_ABS="$ART"
[[ "$ART_ABS" != /* ]] && ART_ABS="$ROOT/$ART"
echo "  产物目录：$ART_ABS"
echo "    抽屉截图：$ART_ABS/dl-drawer.png"
echo "    页面截图：$ART_ABS/dl-page.png"
echo "    抽屉 DOM：$ART_ABS/dl-dom.html"
echo "    页面 DOM：$ART_ABS/dl-dom-page.html"
TOTAL=$((FAILS))
if [[ $TOTAL -eq 0 ]]; then
  echo
  echo "ALL DOWNLOAD VERIFY PASSED（$(( ${#RESULTS[@]} - SKIPS )) 项通过，$SKIPS 项跳过）"
  exit 0
fi
echo
echo "DOWNLOAD VERIFY FAILED：$FAILS 项失败，$SKIPS 项跳过"
exit 1
