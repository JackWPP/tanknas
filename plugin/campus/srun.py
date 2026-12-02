#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
srun.py — 深澜 Srun (SRBX1) 认证协议客户端
=========================================

适配北京化工大学校园网认证门户 tree.buct.edu.cn
（深澜 SRunCGIAuthIntfSvr V1.18 B20210610，srun_portal_pc 主题）

纯 Python 标准库实现，零第三方依赖。协议逆向自门户前端
Portal.js v2.00.20210610，加密细节逐行对照 JS 源码：

  * 密码参数  : "{MD5}" + md5(password + challenge) 小写 hex
  * info 参数 : "{SRBX1}" + 自定义 base64(XXTEA(json, challenge))
  * chksum    : sha1(challenge+user + challenge+hmd5 + challenge+ac_id
                       + challenge+ip + challenge+n + challenge+type
                       + challenge+info) 小写 hex
  * base64    : 自定义字母表 + "=" 填充（Yaffle jquery.base64 _encode）
  * XXTEA     : delta=0x9E3779B9，小端字序，末字追加原文长度（JS s/l 函数）

用法见 buct_auth.py（CLI + 断网自动重连守护）。
"""

import base64
import hashlib
import json
import urllib.parse
import urllib.request

# ---------------------------------------------------------------------------
# 常量（全部来自对门户前端的逆向）
# ---------------------------------------------------------------------------

PORTAL_BASE = "http://tree.buct.edu.cn"
AC_ID = "1"                      # 页面上 ?ac_id=1
N = "200"                        # 深澜固定参数 n
TYPE = "1"                       # 深澜固定参数 type（校园网认证）
ENC_VER = "srun_bx1"
UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36"

# 自定义 base64 字母表（Portal.js: base64.setAlpha(...)）
B64_ALPHA = "LVoJPiCN2R8G90yg+hmFHuacZ1OWMnrsSTXkYpUq/3dlbfKwv6xztjI7DeBE45QA"
B64_STD = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/"

_MASK32 = 0xFFFFFFFF


class SrunError(Exception):
    """认证/网络错误。message 为可读描述，raw 为服务端原始响应。"""

    def __init__(self, message, raw=None):
        super().__init__(message)
        self.raw = raw


# ---------------------------------------------------------------------------
# 加密原语（逐行对照 Portal.js）
# ---------------------------------------------------------------------------

def custom_b64encode(data: bytes) -> str:
    """深澜自定义 base64：标准算法 + 自定义字母表 + '=' 填充。

    对照 all.min.js 中 jquery.base64 的 _encode/_getbyte：
    直接把每个字符当字节处理（不做 UTF-8 预编码），padding 用 '='。
    """
    table = str.maketrans(B64_STD, B64_ALPHA)
    return base64.b64encode(data).decode("ascii").translate(table)


def _str2words(data: bytes, include_len: bool):
    """JS s(str, b)：小端 4 字节一组打包成 32 位字；b=True 时末位追加字节长度。"""
    words = []
    for i in range(0, len(data), 4):
        chunk = data[i:i + 4]
        w = 0
        for j, b in enumerate(chunk):
            w |= b << (8 * j)
        words.append(w)
    if include_len:
        words.append(len(data))
    return words


def _words2bytes(words) -> bytes:
    """JS l(v, false)：每个 32 位字按小端拆成 4 个字节。"""
    out = bytearray()
    for w in words:
        out += bytes((w & 0xFF, (w >> 8) & 0xFF, (w >> 16) & 0xFF, (w >> 24) & 0xFF))
    return bytes(out)


def xxtea_encrypt(data: bytes, key: bytes) -> bytes:
    """镜像 Portal.js _encodeUserInfo 中的 XXTEA 加密。

    注意 JS 里的位运算全部按 32 位有符号进行，最终 & 0xFFFFFFFF 取低 32 位；
    Python 侧全部用无符号 int 并逐项掩码，得到的比特模式与 JS 完全一致。
    """
    v = _str2words(data, True)
    if len(v) < 2:
        return b""
    k = _str2words(key, False)
    while len(k) < 4:
        k.append(0)

    n = len(v) - 1
    z = v[n]
    y = v[0]
    delta = 0x9E3779B9
    q = 6 + 52 // (n + 1)
    d = 0

    for _ in range(q):
        d = (d + delta) & _MASK32
        e = (d >> 2) & 3
        for p in range(n):
            y = v[p + 1]
            m = ((z >> 5) ^ ((y << 2) & _MASK32))
            m += ((y >> 3) ^ ((z << 4) & _MASK32) ^ (d ^ y))
            m += (k[(p & 3) ^ e] ^ z)
            v[p] = (v[p] + m) & _MASK32
            z = v[p]
        y = v[0]
        m = ((z >> 5) ^ ((y << 2) & _MASK32))
        m += ((y >> 3) ^ ((z << 4) & _MASK32) ^ (d ^ y))
        m += (k[(n & 3) ^ e] ^ z)
        v[n] = (v[n] + m) & _MASK32
        z = v[n]

    return _words2bytes(v)


def encode_info(username: str, password: str, ip: str, challenge: str) -> str:
    """构造 info 参数：'{SRBX1}' + 自定义base64(XXTEA(JSON, challenge))。

    字段顺序必须与 JS JSON.stringify 一致：username, password, ip, acid, enc_ver。
    """
    info_obj = {
        "username": username,
        "password": password,
        "ip": ip,
        "acid": AC_ID,
        "enc_ver": ENC_VER,
    }
    info_json = json.dumps(info_obj, separators=(",", ":"), ensure_ascii=False)
    enc = xxtea_encrypt(info_json.encode("utf-8"), challenge.encode("utf-8"))
    return "{SRBX1}" + custom_b64encode(enc)


def compute_chksum(username: str, hmd5: str, ip: str, challenge: str, info: str) -> str:
    """chksum = sha1(拼接串)，顺序对照 Portal.js loginAccount。"""
    parts = [
        challenge + username,
        challenge + hmd5,
        challenge + AC_ID,
        challenge + ip,
        challenge + N,
        challenge + TYPE,
        challenge + info,
    ]
    return hashlib.sha1("".join(parts).encode("utf-8")).hexdigest()


# ---------------------------------------------------------------------------
# HTTP 交互
# ---------------------------------------------------------------------------

def _http_get(path: str, params: dict, timeout: float = 8) -> str:
    url = PORTAL_BASE + path + "?" + urllib.parse.urlencode(params)
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        return resp.read().decode("utf-8", "replace")


def _parse_jsonp(text: str) -> dict:
    """剥掉 jsonp 包裹：callback({...}) -> dict"""
    s = text.strip()
    i, j = s.find("("), s.rfind(")")
    if i != -1 and j > i:
        s = s[i + 1:j]
    return json.loads(s)


def get_challenge(username: str, ip: str = "", timeout: float = 8) -> dict:
    """获取 challenge 令牌；同时返回服务端看到的客户端 IP（client_ip）。"""
    resp = _parse_jsonp(_http_get(
        "/cgi-bin/get_challenge",
        {"callback": "ajax", "username": username, "ip": ip},
        timeout,
    ))
    if resp.get("error") not in (None, "ok"):
        raise SrunError(f"get_challenge 失败: {resp.get('error')}", raw=resp)
    return resp


# ---------------------------------------------------------------------------
# 对外接口
# ---------------------------------------------------------------------------

def login(username: str, password: str, ip: str = "", timeout: float = 8,
          ac_id: str = AC_ID) -> dict:
    """执行完整登录流程，返回服务器响应 dict。

    流程（与 Portal.js 一致）:
      get_challenge -> hmd5 -> info(SRBX1+XXTEA+自定义base64) -> chksum -> srun_portal
    成功时 error == "ok"。
    """
    chal = get_challenge(username, ip, timeout=timeout)
    challenge = chal["challenge"]
    ip = ip or chal.get("client_ip", "")
    hmd5 = hashlib.md5((password + challenge).encode("utf-8")).hexdigest()
    info = encode_info(username, password, ip, challenge)
    chksum = compute_chksum(username, hmd5, ip, challenge, info)

    params = {
        "callback": "ajax",  # 必须带，否则服务器返回 HTML 回退页而非 JSONP
        "action": "login",
        "username": username,
        "password": "{MD5}" + hmd5,
        "os": "Linux",
        "name": "Linux",
        "double_stack": "0",
        "chksum": chksum,
        "info": info,
        "ac_id": ac_id,
        "ip": ip,
        "n": N,
        "type": TYPE,
    }
    text = _http_get("/cgi-bin/srun_portal", params, timeout)
    resp = _parse_jsonp(text)

    if resp.get("error") == "ok" and str(resp.get("ecode", "")).lower() in ("", "0"):
        return resp
    err = resp.get("error_msg") or resp.get("error") or "未知错误"
    raise SrunError(f"登录失败: {err} (ecode={resp.get('ecode')})", raw=resp)


def logout(username: str, ip: str = "", timeout: float = 8) -> dict:
    """注销当前 IP 上的指定账号会话。"""
    params = {
        "callback": "ajax",  # 同样需要 jsonp
        "action": "logout",
        "username": username,
        "ip": ip,
        "ac_id": AC_ID,
    }
    resp = _parse_jsonp(_http_get("/cgi-bin/srun_portal", params, timeout))
    if resp.get("error") not in (None, "ok"):
        raise SrunError(f"注销失败: {resp.get('error')}", raw=resp)
    return resp


def status(timeout: float = 8) -> dict:
    """查询当前 IP 的认证状态（rad_user_info）。

    返回 dict；error == 'ok' 且有 online_ip 表示已在线。
    """
    resp = _parse_jsonp(_http_get(
        "/cgi-bin/rad_user_info", {"callback": "ajax"}, timeout,
    ))
    online = resp.get("error") == "ok" and bool(resp.get("online_ip"))
    resp["online"] = online
    return resp


def bytes_to_human(n: float) -> str:
    """字节数 -> 人类可读（B/KB/MB/GB/TB）。"""
    n = float(n or 0)
    for unit in ("B", "KB", "MB", "GB", "TB"):
        if n < 1024 or unit == "TB":
            return f"{int(n)} B" if unit == "B" else f"{n:.2f} {unit}"
        n /= 1024
    return "0 B"


def summarize_usage(resp: dict) -> dict:
    """从 rad_user_info 响应提取面板/CLI 关心的字段（脱敏，不含口令）。"""
    return {
        "online": bool(resp.get("online")),
        "username": resp.get("user_name") or "",
        "ip": resp.get("online_ip") or "",
        "balance": float(resp.get("user_balance") or 0),
        "remain_bytes": int(resp.get("remain_bytes") or 0),
        "used_bytes": int(resp.get("all_bytes") or 0)
                      + int(resp.get("bytes_in") or 0)
                      + int(resp.get("bytes_out") or 0),
        "products": resp.get("products_name") or "",
        "billing": resp.get("billing_name") or "",
        "devices": str(resp.get("online_device_total") or "0"),
        "login_time": int(resp.get("add_time") or 0),
        "keepalive_time": int(resp.get("keepalive_time") or 0),
    }


def internet_ok(check_url: str = "http://www.gstatic.com/generate_204",
                timeout: float = 6) -> bool:
    """探测外网连通性：门户认证网络未认证时会 302 跳转，只有真正有网才返回 204。"""
    try:
        req = urllib.request.Request(check_url, headers={"User-Agent": UA})
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return resp.status == 204
    except Exception:
        return False


def portal_reachable(timeout: float = 6) -> bool:
    """门户是否可达（区分『网线断了』和『没认证』）。"""
    try:
        get_challenge("probe", "", timeout)
        return True
    except Exception:
        return False
