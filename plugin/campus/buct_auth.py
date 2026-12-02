#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
buct_auth.py — 北化校园网自动认证 CLI / 守护进程
================================================

功能：
  * status   查看当前 IP 认证状态
  * login    手动登录（号池按顺序尝试）
  * logout   注销当前账号
  * monitor  断网自动重连守护（号池轮换 + 退避 + 冷却）
  * check    校验号池里所有账号的凭据是否有效（仅在未认证时安全使用）

账号池配置：同目录 accounts.json（已 gitignore，不会提交），格式：

    {
      "accounts": [
        {"username": "2021000000", "password": "********", "remark": "main"},
        {"username": "2023000000", "password": "********", "remark": "backup", "enabled": false}
      ]
    }

也可用环境变量 SRUN_USERNAME / SRUN_PASSWORD 指定单一账号（优先于配置文件）。

退出码：0 成功 / 1 失败。
"""

import argparse
import json
import os
import sys
import time
from datetime import datetime

import srun

BASE_DIR = os.path.dirname(os.path.abspath(__file__))
# NAS 部署：凭据/运行时配置放闪存（持久），日志放 tmpfs（避免闪存磨损）。
CONFIG_FILE = os.environ.get("SRUN_ACCOUNTS") or os.path.join(BASE_DIR, "accounts.json")
DATA_DIR = os.environ.get("SRUN_DATA_DIR") or os.path.join(BASE_DIR, "data")
MONITOR_LOG = os.path.join(DATA_DIR, "monitor.log")
RUNTIME_CONFIG = os.environ.get("SRUN_RUNTIME_CONFIG") or os.path.join(DATA_DIR, "config.json")
DEFAULT_INTERVAL = 15          # 监控轮询间隔（秒）
DEFAULT_CHECK_URL = "http://www.gstatic.com/generate_204"
DEFAULT_WAVE_SLOW = 60         # 波动模式复查间隔（秒）

# 错误分类 -> 冷却时间（秒）。防止反复用坏账号/错密码轰炸服务器。
DEFAULT_COOLDOWNS = {
    "wrong_password": 1800,    # 密码错误：冷却 30 分钟
    "device_limit": 600,       # 在线设备数超限：冷却 10 分钟
    "quota": 1800,             # 流量/时长用尽类：冷却 30 分钟
    "other": 60,               # 其他错误：冷却 1 分钟
}

WRONG_PWD_MARKERS = ("password", "E2532", "E2555", "user_password")
DEVICE_LIMIT_MARKERS = ("E2620", "device", "在线数")
QUOTA_MARKERS = ("流量", "时长", "quota", "package", "用完", "E26", "E28")

LOG_TEE = None   # 日志同时写入的文件（monitor 模式）


def log(msg: str):
    line = f"[{datetime.now():%Y-%m-%d %H:%M:%S}] {msg}"
    print(line, flush=True)
    if LOG_TEE:
        try:
            with open(LOG_TEE, "a", encoding="utf-8") as f:
                f.write(line + "\n")
        except OSError:
            pass


# ---------------------------------------------------------------------------
# 配置加载
# ---------------------------------------------------------------------------

def load_runtime_config() -> dict:
    """读取 data/config.json（面板可改，monitor 热重载），缺失用默认。"""
    cfg = {
        "interval": DEFAULT_INTERVAL,
        "check_url": DEFAULT_CHECK_URL,
        "wave_slow_interval": DEFAULT_WAVE_SLOW,
        "cooldowns": dict(DEFAULT_COOLDOWNS),
    }
    try:
        if os.path.exists(RUNTIME_CONFIG):
            with open(RUNTIME_CONFIG, encoding="utf-8") as f:
                user = json.load(f)
            for k in ("interval", "check_url", "wave_slow_interval"):
                if k in user:
                    cfg[k] = user[k]
            cd = dict(cfg["cooldowns"])
            cd.update(user.get("cooldowns", {}))
            cfg["cooldowns"] = cd
    except (json.JSONDecodeError, OSError) as e:
        log(f"⚠️ 读取运行时配置失败（用默认）: {e}")
    return cfg

def load_accounts() -> list:
    """返回 [{"username","password","remark"}]，enabled=false 的跳过。"""
    accounts = []
    if os.environ.get("SRUN_USERNAME") and os.environ.get("SRUN_PASSWORD"):
        accounts.append({
            "username": os.environ["SRUN_USERNAME"],
            "password": os.environ["SRUN_PASSWORD"],
            "remark": "env",
        })
        return accounts

    if not os.path.exists(CONFIG_FILE):
        sys.exit(f"找不到账号配置 {CONFIG_FILE}\n"
                 f"请参考 accounts.example.json 创建，或用 SRUN_USERNAME/SRUN_PASSWORD 环境变量。")
    try:
        with open(CONFIG_FILE, encoding="utf-8") as f:
            data = json.load(f)
    except (json.JSONDecodeError, OSError) as e:
        sys.exit(f"读取账号配置失败: {e}")

    for acct in data.get("accounts", []):
        if not acct.get("enabled", True):
            continue
        if not acct.get("username") or not acct.get("password"):
            log(f"警告: 跳过空账号 {acct.get('remark', acct.get('username', '?'))}")
            continue
        accounts.append(acct)
    if not accounts:
        sys.exit("号池为空：accounts.json 里没有可用的账号")
    return accounts


def classify_error(err_msg: str) -> str:
    low = (err_msg or "").lower()
    if any(m in low for m in WRONG_PWD_MARKERS):
        return "wrong_password"
    if any(m in low for m in DEVICE_LIMIT_MARKERS):
        return "device_limit"
    if any(m in low for m in QUOTA_MARKERS):
        return "quota"
    return "other"


# ---------------------------------------------------------------------------
# 命令：status / login / logout / check
# ---------------------------------------------------------------------------

def cmd_status(args) -> int:
    try:
        st = srun.status()
    except Exception as e:
        log(f"查询失败: {e}")
        return 1
    if st.get("online"):
        print(f"✅ 已认证在线")
        print(f"   账号    : {st.get('user_name', '?')}")
        print(f"   在线 IP : {st.get('online_ip')}")
        print(f"   套餐    : {st.get('products_name', '?')} / {st.get('billing_name', '?')}")
        print(f"   在线设备: {st.get('online_device_total', '?')} 台")
        return 0
    print("❌ 当前未认证（或会话已失效）")
    return 1


def cmd_login(args) -> int:
    accounts = load_accounts()
    if args.account:
        accounts = [a for a in accounts if a.get("remark") == args.account] or accounts
    for acct in accounts:
        name = acct.get("remark") or acct["username"]
        log(f"尝试登录 {name} ({acct['username']}) ...")
        try:
            resp = srun.login(acct["username"], acct["password"])
            if resp.get("suc_msg") == "ip_already_online_error":
                log(f"ℹ️  [{name}] 该 IP 已有在线会话（网络正常），无需重复登录")
                return 0
            msg = resp.get("suc_msg") or resp.get("error") or "ok"
            log(f"✅ 登录成功 [{name}]: {msg}")
            return 0
        except srun.SrunError as e:
            log(f"❌ 登录失败 [{name}]: {e}")
            # ip_already_online_error 说明这个 IP 已有别人在线，网络其实是通的
            if "already_online" in str(e):
                log("   该 IP 已有在线会话（网络正常），无需重复登录")
                return 0
            if classify_error(str(e)) != "wrong_password":
                continue
            log("   密码错误，不再尝试后续账号")
            return 1
        except Exception as e:
            log(f"❌ 网络异常 [{name}]: {e}")
            continue
    log("❌ 号池全部尝试失败")
    return 1


def cmd_logout(args) -> int:
    try:
        st = srun.status()
    except Exception:
        st = {}
    ip = st.get("online_ip", "")
    user = st.get("user_name", "")
    if not user:
        log("当前未在线，无需注销")
        return 0
    try:
        srun.logout(user, ip)
        log(f"✅ 已注销 {user} ({ip})")
        return 0
    except Exception as e:
        log(f"注销失败: {e}")
        return 1


def cmd_check(args) -> int:
    """逐个账号 登录->立即注销，校验凭据。注意：仅在当前未认证时使用！"""
    st = srun.status()
    if st.get("online"):
        log("⚠️  当前 IP 已有在线会话，check 模式会挤掉它，拒绝执行。")
        log("   请先 logout 或等断网后再运行 check。")
        return 1
    accounts = load_accounts()
    ok_count = 0
    for acct in accounts:
        name = acct.get("remark") or acct["username"]
        try:
            srun.login(acct["username"], acct["password"])
            st2 = srun.status()
            cur = st2.get("user_name", "")
            srun.logout(acct["username"], st2.get("online_ip", ""))
            if cur == acct["username"]:
                log(f"✅ [{name}] {acct['username']} 凭据有效")
                ok_count += 1
            else:
                log(f"⚠️  [{name}] 登录响应异常，当前在线账号是 {cur}")
        except srun.SrunError as e:
            kind = classify_error(str(e))
            log(f"❌ [{name}] {acct['username']} 凭据无效: {e}")
        except Exception as e:
            log(f"⚠️  [{name}] 检测异常: {e}")
    log(f"检测完成: {ok_count}/{len(accounts)} 个账号有效")
    return 0 if ok_count == len(accounts) else 1


# ---------------------------------------------------------------------------
# 命令：monitor（断网自动重连，号池轮换）
# ---------------------------------------------------------------------------

def cmd_monitor(args) -> int:
    global LOG_TEE
    os.makedirs(DATA_DIR, exist_ok=True)
    LOG_TEE = MONITOR_LOG

    cfg = load_runtime_config()
    interval = args.interval if args.interval != DEFAULT_INTERVAL else cfg["interval"]
    check_url = args.check_url or cfg["check_url"]
    cooldowns = cfg["cooldowns"]
    wave_slow = cfg["wave_slow_interval"]
    try:
        config_mtime = os.path.getmtime(RUNTIME_CONFIG) if os.path.exists(RUNTIME_CONFIG) else 0
    except OSError:
        config_mtime = 0

    accounts = load_accounts()
    try:
        accounts_mtime = os.path.getmtime(CONFIG_FILE) if os.path.exists(CONFIG_FILE) else 0
    except OSError:
        accounts_mtime = 0

    cooldown_until = {}        # username -> 时间戳
    preferred = None           # 上次成功的账号
    active = None              # 当前在线用的账号

    state = "online"           # online / offline（状态机：日志只打变化）
    fail_streak = 0
    wave_quiet = False         # 波动静默：认证在线但探测失败，降频降噪
    down_since = 0.0

    def fmt_dur(ts: float) -> str:
        s = int(time.time() - ts)
        return f"{s // 60}m{s % 60:02d}s"

    log(f"监控启动：每 {interval}s 轮询一次，号池 {len(accounts)} 个账号，"
        f"连通性探测 {check_url}")
    if args.once:
        log("--once 模式：只检测并修复一次")

    while True:
        # ---- 运行时配置热重载（面板改了下一轮生效，无需重启）----
        try:
            mt = os.path.getmtime(RUNTIME_CONFIG) if os.path.exists(RUNTIME_CONFIG) else 0
        except OSError:
            mt = config_mtime
        if mt != config_mtime:
            cfg = load_runtime_config()
            interval = args.interval if args.interval != DEFAULT_INTERVAL else cfg["interval"]
            check_url = args.check_url or cfg["check_url"]
            cooldowns = cfg["cooldowns"]
            wave_slow = cfg["wave_slow_interval"]
            config_mtime = mt
            log(f"⚙️ 配置已热重载：interval={interval}s 探测={check_url}")

        # ---- 号池热重载（面板 / DSH 插件增删账号后下一轮生效，无需重启）----
        try:
            amt = os.path.getmtime(CONFIG_FILE) if os.path.exists(CONFIG_FILE) else 0
        except OSError:
            amt = accounts_mtime
        if amt != accounts_mtime:
            accounts_mtime = amt
            try:
                reloaded = load_accounts()
            except SystemExit as e:
                log(f"⚠️ 号池热重载失败，继续使用旧号池：{e}")
            else:
                accounts = reloaded
                usernames = {a["username"] for a in accounts}
                if preferred and preferred.get("username") not in usernames:
                    preferred = None
                log(f"👥 号池已热重载：{len(accounts)} 个可用账号")

        if srun.internet_ok(check_url):
            if state == "offline":
                log(f"✅ 网络已恢复（断网持续 {fmt_dur(down_since)}）")
            state = "online"
            fail_streak = 0
            wave_quiet = False
            if args.once:
                return 0
            time.sleep(interval)
            continue

        # ---- 探测失败 ----
        fail_streak += 1
        if state == "online":
            state = "offline"
            down_since = time.time()
            log("⚠️ 检测到断网，尝试认证...")
        elif not wave_quiet and fail_streak % 5 == 0:
            log(f"  …仍在断网（已持续 {fmt_dur(down_since)}，第 {fail_streak} 次探测失败）")
        elif wave_quiet and fail_streak % 60 == 0:
            log(f"  …探测波动持续中（已 {fmt_dur(down_since)}，认证在线，每 60s 复查一次）")

        # 区分物理断网与掉认证
        if not srun.portal_reachable():
            wait = min(30, interval * 2)
            if fail_streak % 5 in (1, 5):
                log(f"  门户也不可达，疑似物理断网/路由问题（已持续 {fmt_dur(down_since)}），{wait}s 后重试")
            time.sleep(wait)
            continue

        now = time.time()
        candidates = []
        if preferred:
            candidates.append(preferred)
        candidates += [a for a in accounts if a["username"] != (preferred or {}).get("username")]
        candidates = [a for a in candidates if now >= cooldown_until.get(a["username"], 0)]
        if not candidates:
            wait = min(60, interval)
            if fail_streak % 5 in (1, 5):
                log(f"  所有账号都在冷却中（已持续 {fmt_dur(down_since)}），{wait}s 后重试")
            time.sleep(wait)
            continue

        success = False
        for acct in candidates:
            name = acct.get("remark") or acct["username"]
            if not (wave_quiet and fail_streak > 1):
                log(f"  尝试账号 [{name}] {acct['username']} ...")
            try:
                resp = srun.login(acct["username"], acct["password"])
                if resp.get("suc_msg") == "ip_already_online_error":
                    # 认证其实还在，只是探测不稳——不折腾，降频
                    if not wave_quiet:
                        log("  ℹ️  IP 已有在线会话（网络实际可用），疑似探测波动，降为 60s 复查")
                    wave_quiet = True
                    success = True
                    break
                log(f"  ✅ 认证成功 [{name}]（断网持续 {fmt_dur(down_since)}）")
                preferred = acct
                active = acct
                success = True
                fail_streak = 0
                state = "online"
                break
            except srun.SrunError as e:
                kind = classify_error(str(e))
                cd = cooldowns.get(kind, cooldowns["other"])
                cooldown_until[acct["username"]] = now + cd
                if "already_online" in str(e):
                    if not wave_quiet:
                        log("  ℹ️  IP 已有在线会话（网络实际可用），疑似探测波动，降为 60s 复查")
                    wave_quiet = True
                    success = True
                    break
                log(f"  ❌ [{name}] {e}（{kind}，冷却 {cd}s）")
            except Exception as e:
                log(f"  ⚠️  [{name}] 网络异常: {e}")
                cooldown_until[acct["username"]] = now + 60

        if args.once:
            return 0 if success else 1
        time.sleep(interval if not wave_quiet else max(interval, wave_slow))


# ---------------------------------------------------------------------------
# main
# ---------------------------------------------------------------------------

def main():
    parser = argparse.ArgumentParser(
        prog="buct_auth.py",
        description="北化校园网(tree.buct.edu.cn) 深澜 Srun 自动认证工具",
    )
    sub = parser.add_subparsers(dest="cmd", required=True)

    p = sub.add_parser("status", help="查看当前认证状态")
    p.set_defaults(fn=cmd_status)

    p = sub.add_parser("login", help="手动登录（号池顺序尝试）")
    p.add_argument("--account", help="指定账号 remark，只尝试该账号")
    p.set_defaults(fn=cmd_login)

    p = sub.add_parser("logout", help="注销当前在线账号")
    p.set_defaults(fn=cmd_logout)

    p = sub.add_parser("check", help="校验号池凭据（仅未认证时使用！）")
    p.set_defaults(fn=cmd_check)

    p = sub.add_parser("monitor", help="断网自动重连守护（号池轮换）")
    p.add_argument("--interval", type=int, default=DEFAULT_INTERVAL,
                   help=f"轮询间隔秒数（默认 {DEFAULT_INTERVAL}）")
    p.add_argument("--check-url", default=DEFAULT_CHECK_URL,
                   help="连通性探测 URL（默认 gstatic generate_204）")
    p.add_argument("--once", action="store_true", help="只检测修复一次后退出（适合 cron）")
    p.set_defaults(fn=cmd_monitor)

    args = parser.parse_args()
    try:
        sys.exit(args.fn(args))
    except KeyboardInterrupt:
        log("已退出")
        sys.exit(130)


if __name__ == "__main__":
    main()
