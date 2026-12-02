#!/usr/bin/env python3
"""Build a file:// preview of the console with captured API data (for headless screenshots)."""
from __future__ import annotations

import json
import os
import shutil
import sys

import requests

BASE = os.environ.get("TN_BASE", "http://127.0.0.1:18080/plugins/tanknas/api.php")
APP = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), "plugin", "app")
OUT = "/tmp/tnpreview"

s = requests.Session()


def get(action, **params):
    r = s.get(BASE, params={"action": action, **params}, timeout=60)
    r.raise_for_status()
    return r.json()["data"]


def main() -> int:
    print("capturing API data …")
    data = {
        "bootstrap": get("bootstrap"),
        "dashboard": get("dashboard"),
        "metrics": get("metrics"),
        "storage": get("storage"),
        "users": get("users"),
        "docker.list": get("docker.list", stats=1),
        "docker.stats": get("docker.stats"),
        "system.info": get("system.info"),
        "network": get("network"),
        "settings.get": get("settings.get"),
        "logs.syslog": get("logs.syslog", lines=200),
        "tasks": get("tasks"),
        "smart": get("smart", disk="disk1"),
        "media.status": get("media.status"),
        "media.albums": get("media.albums"),
        "media.items": get("media.items", limit=120),
        "media.facets": get("media.facets"),
        "media.tree": get("media.tree", parent="/mnt/user"),
        "media.tree:/mnt/user/publicaccess": get("media.tree", parent="/mnt/user/publicaccess"),
        "media.tree:/mnt/user/publicaccess/wppbackup": get("media.tree", parent="/mnt/user/publicaccess/wppbackup"),
        "media.items.wppbackup": get("media.items", dir="/mnt/user/publicaccess/wppbackup", limit=120),
        "media.facets.wppbackup": get("media.facets", dir="/mnt/user/publicaccess/wppbackup"),
        "media.breadcrumb": get("media.breadcrumb", path="/mnt/user/publicaccess/wppbackup"),
        "media.folder": get("media.folder", path="/mnt/user/publicaccess/wppbackup"),
        "files": {},
    }
    for p in ["/mnt/user", "/mnt/user/publicaccess", "/mnt/user/appdata", "/mnt/user/video", "/mnt/user/domains"]:
        try:
            data["files"][p] = get("files.list", path=p)
        except Exception as exc:  # noqa: BLE001
            print("skip", p, exc)
    data["files.stat"] = {
        "name": "demo.jpg",
        "path": "/mnt/user/photos/2026/demo.jpg",
        "type": "file",
        "is_dir": False,
        "size": 4839201,
        "mtime": 1793400000,
        "mode": "-rw-rw-rw-",
        "uid": 99,
        "gid": 100,
        "hidden": False,
        "ext": "jpg",
        "link_target": None,
        "broken": False,
        "root": "/mnt/user",
        "mime": "image/jpeg",
        "realpath": "/mnt/user/photos/2026/demo.jpg",
    }
    # connected tailscale for the design preview
    data["tailscale.status"] = {
        "installed": True,
        "daemon": True,
        "enabled": True,
        "hostname": "tanknas",
        "backend": "Running",
        "ips": ["100.64.0.10", "fd7a:115c:a1e0::4a2b:1c3d"],
        "dns_name": "tanknas.example-tailnet.ts.net",
        "version": "1.102.2-t6cac91817",
        "online": True,
        "auth_url": "",
        "peers": 6,
        "key_expiry": "2027-05-01T00:00:00Z",
        "error": "",
        "urls": ["http://100.64.0.10/TankNAS", "http://tanknas.example-tailnet.ts.net/TankNAS"],
        "log": ["2026-11-01 09:00:00 start", "2026-11-01 09:00:03 tailscale state=Running"],
    }
    data["dashboard"]["tailscale"] = data["tailscale.status"]
    # keep the health score consistent with the connected mock tailscale
    health = data["dashboard"].get("health", {})
    if health:
        before = len(health.get("issues", []))
        health["issues"] = [i for i in health.get("issues", []) if i.get("id") != "tailscale"]
        if len(health["issues"]) != before:
            health["score"] = min(100, int(health.get("score", 80)) + 8)
        health["counts"] = {
            "critical": sum(1 for i in health["issues"] if i["level"] == "critical"),
            "warning": sum(1 for i in health["issues"] if i["level"] == "warning"),
            "info": sum(1 for i in health["issues"] if i["level"] == "info"),
        }
        health["level"] = "good" if health["score"] >= 90 else ("warning" if health["score"] >= 70 else "critical")
    data["dashboard"]["docker"] = data["docker.list"] if "docker.list" in data else data["dashboard"]["docker"]
    data["notifications"] = {
        "unread": [
            {
                "file": "disk-temp.notify",
                "timestamp": 1793496000,
                "event": "Disk temperature",
                "subject": "disk1 温度偏高",
                "description": "disk1 当前 46°C，建议检查机箱散热。",
                "importance": "warning",
                "link": "/Main",
                "message": "",
            },
            {
                "file": "smart-check.notify",
                "timestamp": 1793489000,
                "event": "SMART check",
                "subject": "每月 SMART 自检完成",
                "description": "所有磁盘健康检查通过。",
                "importance": "normal",
                "link": "",
                "message": "",
            },
        ],
        "archive": [],
        "count": 2,
        "alert_count": 0,
    }
    data["logs.audit"] = {
        "ok": True,
        "path": "/var/log/tanknas/audit.log",
        "size": 2048,
        "lines": [
            '{"ts":"2026-11-01T09:20:00+08:00","user":"root","ip":"192.168.31.197","action":"files.mkdir","ok":true,"params":{"path":"/mnt/user/appdata/test"}}',
            '{"ts":"2026-11-01T09:19:00+08:00","user":"root","ip":"192.168.31.197","action":"docker.start","ok":true,"params":{"container":"bambu-nginx"}}',
        ],
    }
    data["jobs.list"] = {"jobs": []}

    print("building preview …")
    if os.path.isdir(OUT):
        shutil.rmtree(OUT)
    shutil.copytree(APP, OUT)
    # base href must work from file://
    index_path = os.path.join(OUT, "index.html")
    html = open(index_path, encoding="utf-8").read()
    html = html.replace('<base href="/plugins/tanknas/">', '<base href="./">')
    debug = '''<script>
(function(){
  try {
    if (!location.search.includes('cartdemo=1')) return;
    var M = window.__TN_MOCK__ || {};
    var its = ((M['media.items.wppbackup'] || {}).items || []).slice(0, 5);
    var items = {};
    its.forEach(function(x){ items[x.path] = { path:x.path, name:x.name, is_dir:false, size:x.size, mtime:x.mtime, kind:x.kind, raw:!!x.raw }; });
    var folder = (((M['media.tree:/mnt/user/publicaccess/wppbackup'] || {}).nodes) || [])[0];
    if (folder) items[folder.path] = { path:folder.path, name:folder.name, is_dir:true, size:null, mtime:folder.cover_mtime||0, kind:'folder' };
    localStorage.setItem('tn-cart-v1', JSON.stringify({v:1, updated:Date.now(), items:items}));
  } catch (e) {}
})();
setTimeout(function(){
  try {
    if (!location.search.includes('uploaddemo=1')) return;
    import('./assets/js/transfers.js').then(function(m){
      var a = new File([new Uint8Array(2 * 1024 * 1024)], 'IMG_9101.jpg', { type: 'image/jpeg' });
      var b = new File([new Uint8Array(5 * 1024 * 1024)], 'clip-demo.mp4', { type: 'video/mp4' });
      m.add('/mnt/user/publicaccess/wppbackup', [a, b], { conflict: 'rename' });
    });
  } catch (e) {}
}, 700);
setTimeout(function(){
  var out=[];
  document.querySelectorAll('*').forEach(function(el){
    var r=el.getBoundingClientRect();
    if(r.right>window.innerWidth+1 || r.width>window.innerWidth+1){
      out.push((el.tagName+'.'+(el.className&&String(el.className).slice(0,40)||'')).replace(/\s+/g,'_')+' right='+Math.round(r.right)+' w='+Math.round(r.width));
    }
  });
  document.documentElement.setAttribute('data-wide', out.slice(0,25).join(' | '));
  document.documentElement.setAttribute('data-vw', window.innerWidth + 'x' + window.innerHeight + ' dpr=' + window.devicePixelRatio);
},1200);
</script>'''
    html = html.replace('<script type="module" src="assets/js/app.js"></script>',
                        '<script src="data.js"></script>\n' + debug + '\n<script type="module" src="assets/js/app.js"></script>')
    open(index_path, "w", encoding="utf-8").write(html)
    with open(os.path.join(OUT, "data.js"), "w", encoding="utf-8") as fh:
        fh.write("window.__TN_MOCK__ = " + json.dumps(data, ensure_ascii=False) + ";\n")
    shutil.copyfile(os.path.join(os.path.dirname(os.path.abspath(__file__)), "mock_api.js"), os.path.join(OUT, "assets", "js", "api.js"))
    print("preview at", OUT)
    return 0


if __name__ == "__main__":
    sys.exit(main())
