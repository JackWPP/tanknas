#!/usr/bin/env python3
"""Read-only performance measurements for the media pipeline (through the SSH tunnel)."""
import os, time, json, statistics
import requests

BASE = os.environ.get('TN_BASE', 'http://127.0.0.1:18080/plugins/tanknas/api.php')
s = requests.Session()

def call(action, **params):
    t = time.perf_counter()
    r = s.get(BASE, params={'action': action, **params}, timeout=120)
    dt = time.perf_counter() - t
    return dt, r

def main():
    out = {}
    # 1) listing of a 1,286-image directory
    folder = '/mnt/user/publicaccess/wppbackup/OUTPUT/2024/2024-12-JPG/12.15-tl'
    times = []
    for _ in range(3):
        dt, r = call('files.list', path=folder, limit=120)
        times.append(round(dt, 4))
        out['list_bytes'] = len(r.content)
    out['files_list_1286'] = times
    out['files_list_total'] = r.json()['data']['total']
    # 2) media queries
    for action, params in [('media.status', {}), ('media.albums', {}), ('media.items', {'limit': 120}), ('media.items', {'kind': 'raw', 'limit': 120})]:
        dt, r = call(action, **params)
        key = action + ('_' + params.get('kind', '') if params.get('kind') else '')
        out[key] = round(dt, 4)
        if action == 'media.items':
            out[key + '_total'] = r.json()['data']['total']
    # 3) thumbnails on uncached-ish paths (first + warm)
    try:
        items = call('media.items', limit=12)[1].json()['data']['items']
    except Exception:
        items = []
    paths = [x['path'] for x in items if x.get('kind') != 'video'][:4]
    out['thumb'] = {}
    for tier in ('tiny', 'card', 'preview'):
        rows = []
        for p in paths:
            dt, r = call('files.thumb', path=p, tier=tier)
            dt2, r2 = call('files.thumb', path=p, tier=tier)
            rows.append({'cold': round(dt, 3), 'warm': round(dt2, 3), 'bytes': len(r.content), 'type': r.headers.get('content-type')})
        out['thumb'][tier] = rows
    print(json.dumps(out, ensure_ascii=False, indent=2))

if __name__ == '__main__':
    main()
