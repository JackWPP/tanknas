#!/usr/bin/env python3
"""End-to-end API test for the TankNAS file backend (run through the SSH tunnel)."""
from __future__ import annotations

import hashlib
import io
import json
import os
import secrets
import struct
import sys
import time
import zlib

import requests

BASE = os.environ.get("TN_BASE", "http://127.0.0.1:18080/plugins/tanknas/api.php")
SANDBOX = "/mnt/user/appdata/tanknas-selftest"


def png_bytes(w: int = 8, h: int = 8) -> bytes:
    raw = b"".join(b"\x00" + b"\x20\x80\xff" * w for _ in range(h))

    def chunk(tag: bytes, data: bytes) -> bytes:
        return struct.pack(">I", len(data)) + tag + data + struct.pack(">I", zlib.crc32(tag + data) & 0xFFFFFFFF)

    return (
        b"\x89PNG\r\n\x1a\n"
        + chunk(b"IHDR", struct.pack(">IIBBBBB", w, h, 8, 2, 0, 0, 0))
        + chunk(b"IDAT", zlib.compress(raw, 9))
        + chunk(b"IEND", b"")
    )


class Api:
    def __init__(self) -> None:
        self.s = requests.Session()
        self.csrf = ""

    def get(self, action: str, **params):
        r = self.s.get(BASE, params={"action": action, **params}, timeout=60)
        return self._parse(r)

    def post(self, action: str, **data):
        data = {"csrf_token": self.csrf, **data}
        r = self.s.post(BASE, params={"action": action}, data=data, timeout=120)
        return self._parse(r)

    def post_files(self, action: str, files, **data):
        data = {"csrf_token": self.csrf, **data}
        r = self.s.post(BASE, params={"action": action}, data=data, files=files, timeout=300)
        return self._parse(r)

    def raw(self, action: str, **params):
        r = self.s.get(BASE, params={"action": action, **params}, timeout=120, stream=True)
        return r

    def _parse(self, r):
        ctype = r.headers.get("content-type", "")
        if "application/json" not in ctype:
            raise AssertionError(f"non-json response {r.status_code}: {ctype}: {r.text[:200]}")
        j = r.json()
        if not j.get("ok"):
            raise AssertionError(f"API error {r.status_code}: {j}")
        return j["data"]


def wait_job(api: Api, job_id: str, timeout: float = 90) -> dict:
    deadline = time.time() + timeout
    last = None
    while time.time() < deadline:
        job = api.get("jobs.status", id=job_id)["job"]
        last = job
        if job["status"] in ("done", "error", "cancelled"):
            return job
        time.sleep(0.4)
    raise AssertionError(f"job timeout: {last}")


def main() -> int:
    api = Api()
    boot = api.get("bootstrap")
    api.csrf = boot["csrf"]
    assert api.csrf, "no csrf token"
    print("bootstrap ok, user=", boot["user"], "chunk=", boot["chunk_size"])

    # cleanup previous sandbox
    try:
        old = api.get("files.list", path="/mnt/user/appdata")["items"]
        if any(x["name"] == "tanknas-selftest" for x in old):
            j = api.post("files.delete", paths=json.dumps([SANDBOX]))["job"]
            wait_job(api, j["id"])
    except AssertionError:
        pass

    api.post("files.mkdir", path="/mnt/user/appdata", name="tanknas-selftest")
    api.post("files.mkdir", path=SANDBOX, name="dst")
    print("mkdir ok")

    # ---- upload 3 MiB in 1 MiB chunks ------------------------------------
    payload = secrets.token_bytes(3 * 1024 * 1024 + 123)
    target_name = "big.bin"
    start = api.post("files.upload", phase="start", dir=SANDBOX, name=target_name,
                     size=str(len(payload)), mtime="0", conflict="rename")
    uid = start["upload_id"]
    chunk = api.get("bootstrap")["chunk_size"]
    chunk = min(chunk, 1024 * 1024)
    total = 0
    while total < len(payload):
        part = payload[total:total + chunk]
        r = api.post_files("files.upload",
                           files={"chunk": ("blob", part, "application/octet-stream")},
                           phase="chunk", upload_id=uid, offset=str(total))
        total = r["received"]
    fin = api.post("files.upload", phase="finish", upload_id=uid)
    print("upload ok:", fin["size"], fin["name"])
    assert fin["size"] == len(payload)

    # ---- download + range -------------------------------------------------
    r = api.raw("files.download", path=SANDBOX + "/big.bin")
    assert r.status_code == 200
    h = hashlib.sha256()
    got = 0
    for blk in r.iter_content(65536):
        h.update(blk)
        got += len(blk)
    assert got == len(payload) and h.hexdigest() == hashlib.sha256(payload).hexdigest(), "download mismatch"
    print("download hash ok")

    r = api.raw("files.raw", path=SANDBOX + "/big.bin")
    _ = r.content  # consume the stream; the SSH tunnel does not like an unread close
    r.close()
    rr = api.s.get(BASE, params={"action": "files.raw", "path": SANDBOX + "/big.bin"},
                   headers={"Range": "bytes=100-199"}, timeout=60)
    assert rr.status_code == 206 and len(rr.content) == 100 and rr.content == payload[100:200], "range failed"
    print("range ok")

    # ---- text preview -----------------------------------------------------
    text = "你好 TankNAS\nline2\n".encode()
    st = api.post("files.upload", phase="start", dir=SANDBOX, name="hello.txt",
                  size=str(len(text)), mtime="0", conflict="rename")
    api.post_files("files.upload", files={"chunk": ("blob", text, "text/plain")},
                   phase="chunk", upload_id=st["upload_id"], offset="0")
    api.post("files.upload", phase="finish", upload_id=st["upload_id"])
    pv = api.get("files.preview", path=SANDBOX + "/hello.txt")
    assert pv["kind"] == "text" and "TankNAS" in pv["content"], pv
    print("preview ok")

    # ---- image thumb ------------------------------------------------------
    png = png_bytes()
    st = api.post("files.upload", phase="start", dir=SANDBOX, name="tiny.png",
                  size=str(len(png)), mtime="0", conflict="rename")
    api.post_files("files.upload", files={"chunk": ("blob", png, "image/png")},
                   phase="chunk", upload_id=st["upload_id"], offset="0")
    api.post("files.upload", phase="finish", upload_id=st["upload_id"])
    th = api.raw("files.thumb", path=SANDBOX + "/tiny.png", w="128")
    assert th.status_code == 200 and th.headers["content-type"] in ("image/jpeg", "image/webp"), (th.status_code, th.headers)
    assert th.content[:2] == b"\xff\xd8" or th.content[:4] == b"RIFF", "not an image"
    print("thumb ok")

    # ---- rename -----------------------------------------------------------
    api.post("files.rename", path=SANDBOX + "/hello.txt", name="hello2.txt")
    assert any(x["name"] == "hello2.txt" for x in api.get("files.list", path=SANDBOX)["items"])
    print("rename ok")

    # ---- copy job ---------------------------------------------------------
    j = api.post("files.copy", paths=json.dumps([SANDBOX + "/big.bin"]), dest=SANDBOX + "/dst")["job"]
    j = wait_job(api, j["id"])
    assert j["status"] == "done", j
    assert any(x["name"] == "big.bin" for x in api.get("files.list", path=SANDBOX + "/dst")["items"])
    print("copy job ok in", round(j["finished"] - j["started"], 2), "s")

    # ---- zip job ----------------------------------------------------------
    j = api.post("files.zip", paths=json.dumps([SANDBOX + "/dst", SANDBOX + "/tiny.png"]))["job"]
    j = wait_job(api, j["id"], 120)
    assert j["status"] == "done", j
    z = api.s.get(BASE, params={"action": "jobs.download", "id": j["id"]}, timeout=120)
    assert z.status_code == 200 and z.content[:2] == b"PK", (z.status_code, z.content[:4])
    zip_bytes = z.content
    print("zip job ok:", len(zip_bytes), "bytes")

    # re-upload the zip and unzip it
    st = api.post("files.upload", phase="start", dir=SANDBOX, name="bundle.zip",
                  size=str(len(zip_bytes)), mtime="0", conflict="rename")
    api.post_files("files.upload", files={"chunk": ("blob", zip_bytes, "application/zip")},
                   phase="chunk", upload_id=st["upload_id"], offset="0")
    api.post("files.upload", phase="finish", upload_id=st["upload_id"])
    j = api.post("files.unzip", path=SANDBOX + "/bundle.zip")["job"]
    j = wait_job(api, j["id"], 120)
    assert j["status"] == "done", j
    print("unzip job ok:", j["result"])

    # ---- traversal / auth -------------------------------------------------
    for bad in ("/etc/passwd", "/mnt/user/../etc/passwd", "/boot/config/passwd"):
        try:
            api.get("files.list", path=bad)
            raise AssertionError(f"traversal not blocked: {bad}")
        except AssertionError as e:
            if "traversal not blocked" in str(e):
                raise
    print("path guard ok")

    r = api.s.post(BASE, params={"action": "files.mkdir"},
                   data={"path": SANDBOX, "name": "x"}, timeout=30)
    # Unraid's global CSRF check exits with an empty 200 body.
    assert (r.status_code != 200) or (r.text.strip() == ''), ("csrf not enforced", r.status_code, r.text[:200])
    print("csrf guard ok")

    # ---- delete sandbox ---------------------------------------------------
    j = api.post("files.delete", paths=json.dumps([SANDBOX]))["job"]
    j = wait_job(api, j["id"], 120)
    assert j["status"] == "done", j
    print("delete job ok")

    print("ALL FILE TESTS PASSED")
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except Exception as exc:  # noqa: BLE001
        print("TEST FAILED:", repr(exc))
        raise
